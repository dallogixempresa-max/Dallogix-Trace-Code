<?php

declare(strict_types=1);

namespace App\Persistencia;

use PDO;

/**
 * Confirmação da fila Central→PC por PC industrial.
 *
 * Cada PC confirma até onde recebeu (instalacoes_industriais.last_delivered_queue_id).
 * Um evento da fila do Central só passa a ENVIADO quando todos os PCs que
 * podem recebê-lo confirmaram. PC bloqueado, arquivado ou parado (sem sinal há
 * mais de SYNC_ACK_PC_STALE_SECONDS) não segura a fila nem o contador dos
 * outros; o atraso dele aparece separado, por PC, em pendenciasPorInstalacao().
 * O PC parado recebe tudo quando voltar, porque o instantâneo é completo.
 */
final class RepositorioConfirmacaoFilaCentral
{
    public const SEGUNDOS_PC_PARADO_PADRAO = 900;

    private readonly string $inicioJanelaAtivaSql;

    /**
     * @param string|null $inicioJanelaAtivaSql Expressão SQL do instante a partir do qual
     *   o último sinal do PC ainda conta como ativo (os testes usam a sintaxe do SQLite).
     */
    public function __construct(private readonly PDO $connection, ?string $inicioJanelaAtivaSql = null)
    {
        $seconds = self::segundosPcParado();
        $this->inicioJanelaAtivaSql = $inicioJanelaAtivaSql ?? "DATE_SUB(NOW(3), INTERVAL {$seconds} SECOND)";
    }

    public static function segundosPcParado(): int
    {
        $configured = (int) (getenv("SYNC_ACK_PC_STALE_SECONDS") ?: self::SEGUNDOS_PC_PARADO_PADRAO);
        return max(60, min(604800, $configured));
    }

    /**
     * Último evento da fila que o instantâneo já reflete, em qualquer situação
     * (inclusive ENVIADO), sem passar de um evento ainda em processamento.
     * Com só PENDENTE/ERRO, um PC que voltava depois que os outros já haviam
     * confirmado recebia cursor 0 e nunca mais conseguia confirmar.
     */
    public function cursor(int $companyId): int
    {
        $processing = $this->connection->prepare(
            "SELECT MIN(id) FROM fila_sincronizacao
             WHERE company_id = :company_id AND status = 'PROCESSANDO'",
        );
        $processing->execute(["company_id" => $companyId]);
        $firstProcessing = $processing->fetchColumn();
        if ($firstProcessing !== false && $firstProcessing !== null) {
            $statement = $this->connection->prepare(
                "SELECT id FROM fila_sincronizacao
                 WHERE company_id = :company_id AND id < :first_processing
                 ORDER BY id DESC LIMIT 1",
            );
            $statement->execute(["company_id" => $companyId, "first_processing" => (int) $firstProcessing]);
        } else {
            $statement = $this->connection->prepare(
                "SELECT id FROM fila_sincronizacao
                 WHERE company_id = :company_id
                 ORDER BY id DESC LIMIT 1",
            );
            $statement->execute(["company_id" => $companyId]);
        }
        return (int) ($statement->fetchColumn() ?: 0);
    }

    /** Registra a confirmação de um PC e devolve quantos eventos passaram a ENVIADO. */
    public function confirmar(int $companyId, int $installationId, int $equipmentId, int $deliveredQueueId): int
    {
        if ($deliveredQueueId < 1) {
            return 0;
        }
        $acknowledgedThrough = min($deliveredQueueId, $this->cursor($companyId));
        if ($acknowledgedThrough < 1) {
            return 0;
        }
        $acknowledgeInstallation = $this->connection->prepare(
            "UPDATE instalacoes_industriais
             SET last_delivered_queue_id = CASE
                 WHEN last_delivered_queue_id > :queue_id_current THEN last_delivered_queue_id
                 ELSE :queue_id END
             WHERE id = :installation_id AND company_id = :company_id
               AND equipment_id = :equipment_id AND sync_token_hash IS NOT NULL",
        );
        $acknowledgeInstallation->execute([
            "queue_id_current" => $acknowledgedThrough,
            "queue_id" => $acknowledgedThrough,
            "installation_id" => $installationId,
            "company_id" => $companyId,
            "equipment_id" => $equipmentId,
        ]);
        return $this->marcarEntregues($companyId, $installationId);
    }

    /**
     * Marca como ENVIADO o que todos os PCs ativos já confirmaram. O PC que
     * está confirmando agora sempre conta, mesmo sem sinal recente registrado.
     */
    public function marcarEntregues(int $companyId, ?int $installationIdConfirmando = null): int
    {
        $markDelivered = $this->connection->prepare(
            "UPDATE fila_sincronizacao
             SET status = 'ENVIADO', last_error = NULL, processing_started_at = NULL
             WHERE company_id = :queue_company_id
               AND status IN ('PENDENTE', 'ERRO')
               AND id <= (
                 SELECT MIN(i.last_delivered_queue_id)
                 FROM instalacoes_industriais i
                 WHERE i.company_id = :installation_company_id
                   AND i.sync_token_hash IS NOT NULL AND i.equipment_id IS NOT NULL
                   AND i.access_blocked_at IS NULL AND i.archived_at IS NULL
                   AND (i.id = :confirming_installation_id
                     OR i.last_seen_at >= {$this->inicioJanelaAtivaSql})
               )",
        );
        $markDelivered->execute([
            "queue_company_id" => $companyId,
            "installation_company_id" => $companyId,
            "confirming_installation_id" => $installationIdConfirmando ?? 0,
        ]);
        return $markDelivered->rowCount();
    }

    /**
     * Situação de cada PC da empresa: até onde confirmou a fila do Central,
     * quantos eventos ainda faltam para ele e o resumo da fila do próprio PC
     * enviado no heartbeat.
     *
     * @return list<array<string,mixed>>
     */
    public function pendenciasPorInstalacao(int $companyId): array
    {
        $statement = $this->connection->prepare(
            "SELECT i.id, i.name, i.equipment_id, e.equipment_code, e.name AS equipment_name,
                    i.status, i.last_seen_at, i.last_delivered_queue_id, i.details,
                    i.access_blocked_at,
                    CASE WHEN i.sync_token_hash IS NULL THEN 0 ELSE 1 END AS activated,
                    CASE WHEN i.last_seen_at >= {$this->inicioJanelaAtivaSql} THEN 1 ELSE 0 END AS recent
             FROM instalacoes_industriais i
             LEFT JOIN equipamentos e ON e.id = i.equipment_id AND e.company_id = i.company_id
             WHERE i.company_id = :company_id AND i.archived_at IS NULL
             ORDER BY i.id",
        );
        $statement->execute(["company_id" => $companyId]);
        $pendingAfter = $this->connection->prepare(
            "SELECT COUNT(*) FROM fila_sincronizacao
             WHERE company_id = :company_id AND id > :delivered_queue_id",
        );
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $activated = (int) $row["activated"] === 1;
            $blocked = $row["access_blocked_at"] !== null;
            $pending = null;
            if ($activated && !$blocked) {
                $pendingAfter->execute([
                    "company_id" => $companyId,
                    "delivered_queue_id" => (int) $row["last_delivered_queue_id"],
                ]);
                $pending = (int) $pendingAfter->fetchColumn();
            }
            $details = is_string($row["details"] ?? null) ? json_decode($row["details"], true) : null;
            $localQueue = is_array($details) && is_array($details["local_queue"] ?? null)
                ? $details["local_queue"]
                : null;
            $result[] = [
                "installation_id" => (int) $row["id"],
                "name" => (string) $row["name"],
                "equipment_id" => $row["equipment_id"] === null ? null : (int) $row["equipment_id"],
                "equipment_code" => $row["equipment_code"],
                "equipment_name" => $row["equipment_name"],
                "status" => $row["status"],
                "last_seen_at" => $row["last_seen_at"],
                "activated" => $activated,
                "access_blocked" => $blocked,
                // Parado: sem sinal recente. Não segura a fila dos outros PCs.
                "stale" => $activated && !$blocked && (int) $row["recent"] !== 1,
                "delivered_queue_id" => (int) $row["last_delivered_queue_id"],
                "central_pending" => $pending,
                "local_queue" => $localQueue,
            ];
        }
        return $result;
    }
}
