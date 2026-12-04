<?php

declare(strict_types=1);

namespace App\Aplicacao;

use PDO;
use Throwable;

/**
 * Resumo da fila PC→Central enviado no heartbeat do PC industrial.
 *
 * Sem ele o Central só via a própria fila (Central→PC): eventos recusados ou
 * presos no PC ficavam invisíveis para o administrador da empresa.
 */
final class ResumoFilaSincronizacaoPc
{
    private const LIMITE_TEXTO = 300;

    /** PC: coleta o resumo da fila local de uma empresa. */
    public static function coletar(PDO $connection, int $companyId): array
    {
        $statement = $connection->prepare(
            "SELECT SUM(CASE WHEN status = 'PENDENTE' THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN status = 'PROCESSANDO' THEN 1 ELSE 0 END) AS processing,
                    SUM(CASE WHEN status = 'ERRO' THEN 1 ELSE 0 END) AS errors,
                    MIN(CASE WHEN status IN ('PENDENTE', 'PROCESSANDO', 'ERRO') THEN created_at END) AS oldest_at
             FROM fila_sincronizacao WHERE company_id = :company_id",
        );
        $statement->execute(["company_id" => $companyId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC) ?: [];

        $lastError = $connection->prepare(
            "SELECT last_error FROM fila_sincronizacao
             WHERE company_id = :company_id AND status = 'ERRO' AND last_error IS NOT NULL
             ORDER BY id DESC LIMIT 1",
        );
        $lastError->execute(["company_id" => $companyId]);

        $deadLetter = 0;
        try {
            $dead = $connection->prepare(
                "SELECT COUNT(*) FROM sync_dead_letter_queue
                 WHERE company_id = :company_id AND resolved_at IS NULL",
            );
            $dead->execute(["company_id" => $companyId]);
            $deadLetter = (int) $dead->fetchColumn();
        } catch (Throwable) {
            // Instalação sem a tabela legada: segue sem a contagem.
        }

        $remoteError = null;
        try {
            $remote = $connection->query(
                "SELECT last_remote_sync_error FROM instalacoes_locais WHERE id = 1 LIMIT 1",
            );
            $remoteError = $remote === false ? null : $remote->fetchColumn();
        } catch (Throwable) {
            $remoteError = null;
        }

        return self::normalizar([
            "pending" => (int) ($row["pending"] ?? 0),
            "processing" => (int) ($row["processing"] ?? 0),
            "errors" => (int) ($row["errors"] ?? 0),
            "dead_letter" => $deadLetter,
            "oldest_at" => $row["oldest_at"] ?? null,
            "last_error" => $lastError->fetchColumn() ?: null,
            "last_remote_sync_error" => $remoteError ?: null,
        ]) ?? [];
    }

    /** Central: valida o resumo recebido; null quando ausente (PC antigo) ou inválido. */
    public static function normalizar(mixed $summary): ?array
    {
        if (!is_array($summary)) {
            return null;
        }
        $normalized = [];
        foreach (["pending", "processing", "errors", "dead_letter"] as $key) {
            $value = filter_var($summary[$key] ?? 0, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0]]);
            if ($value === false) {
                return null;
            }
            $normalized[$key] = (int) $value;
        }
        foreach (["oldest_at" => 64, "last_error" => self::LIMITE_TEXTO, "last_remote_sync_error" => self::LIMITE_TEXTO] as $key => $limit) {
            $text = trim((string) ($summary[$key] ?? ""));
            $normalized[$key] = $text === "" ? null : mb_substr($text, 0, $limit);
        }
        return $normalized;
    }

    /**
     * Central: PCs industriais da empresa com o último resumo recebido.
     *
     * @return list<array<string,mixed>>
     */
    public static function listarPorInstalacao(PDO $connection, int $companyId): array
    {
        $statement = $connection->prepare(
            "SELECT i.id, i.name, i.status, i.last_seen_at, i.details,
                    e.equipment_code, e.name AS equipment_name
             FROM instalacoes_industriais i
             LEFT JOIN equipamentos e ON e.id = i.equipment_id
             WHERE i.company_id = :company_id AND i.sync_token_hash IS NOT NULL
               AND i.archived_at IS NULL
             ORDER BY e.equipment_code, i.id",
        );
        $statement->execute(["company_id" => $companyId]);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $details = is_string($row["details"] ?? null) ? json_decode($row["details"], true) : null;
            $rows[] = [
                "id" => (int) $row["id"],
                "name" => $row["name"],
                "equipment_code" => $row["equipment_code"],
                "equipment_name" => $row["equipment_name"],
                "status" => $row["status"],
                "last_seen_at" => $row["last_seen_at"],
                // null: PC antigo, que ainda não informa a fila no heartbeat.
                "sync_queue" => is_array($details) ? self::normalizar($details["sync_queue"] ?? null) : null,
            ];
        }
        return $rows;
    }
}
