<?php

declare(strict_types=1);

namespace App\Aplicacao;

use PDO;
use Throwable;

/**
 * PC industrial: monta o que o heartbeat leva ao Central para o ADMIN_EMPRESA
 * acompanhar cada Dala sem ir ao PC — o resumo da fila local de envio
 * (pendentes, erros, fila morta, último erro) e os logs_erros novos.
 */
final class DiagnosticoLocalPcIndustrial
{
    /** Logs enviados por heartbeat. */
    public const LOGS_POR_ENVIO = 20;
    /** Na primeira vez (ou com o banco do PC recriado) só os logs mais recentes sobem. */
    public const HISTORICO_INICIAL = 20;

    /** @return array<string,mixed> */
    public static function resumoFila(PDO $connection): array
    {
        $summary = [
            "pending" => 0,
            "errors" => 0,
            "dead_letter" => 0,
            "oldest_at" => null,
            "last_error" => null,
            "last_sync_at" => null,
            "last_sync_error" => null,
        ];
        try {
            $queue = $connection->query(
                "SELECT
                    SUM(CASE WHEN status IN ('PENDENTE', 'PROCESSANDO') THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN status = 'ERRO' THEN 1 ELSE 0 END) AS errors,
                    MIN(created_at) AS oldest_at
                 FROM fila_sincronizacao
                 WHERE status IN ('PENDENTE', 'PROCESSANDO', 'ERRO')",
            )->fetch(PDO::FETCH_ASSOC) ?: [];
            $summary["pending"] = (int) ($queue["pending"] ?? 0);
            $summary["errors"] = (int) ($queue["errors"] ?? 0);
            $summary["oldest_at"] = $queue["oldest_at"] ?? null;
            $lastError = $connection->query(
                "SELECT last_error FROM fila_sincronizacao
                 WHERE status = 'ERRO' AND last_error IS NOT NULL
                 ORDER BY id DESC LIMIT 1",
            )->fetchColumn();
            $summary["last_error"] = $lastError === false ? null : (string) $lastError;
        } catch (Throwable) {
            // Sem a fila local o heartbeat segue com o restante.
        }
        try {
            $dead = $connection->query(
                "SELECT COUNT(*) FROM sync_dead_letter_queue WHERE resolved_at IS NULL",
            )->fetchColumn();
            $summary["dead_letter"] = (int) $dead;
            if ($summary["last_error"] === null && $summary["dead_letter"] > 0) {
                $deadError = $connection->query(
                    "SELECT last_error FROM sync_dead_letter_queue
                     WHERE resolved_at IS NULL ORDER BY id DESC LIMIT 1",
                )->fetchColumn();
                $summary["last_error"] = $deadError === false ? null : (string) $deadError;
            }
        } catch (Throwable) {
            // Instalação sem a tabela da fila morta.
        }
        try {
            $installation = $connection->query(
                "SELECT last_remote_sync_at, last_remote_sync_error FROM instalacoes_locais WHERE id = 1 LIMIT 1",
            )->fetch(PDO::FETCH_ASSOC) ?: [];
            $summary["last_sync_at"] = $installation["last_remote_sync_at"] ?? null;
            $syncError = trim((string) ($installation["last_remote_sync_error"] ?? ""));
            $summary["last_sync_error"] = $syncError === "" ? null : $syncError;
        } catch (Throwable) {
        }
        foreach (["last_error", "last_sync_error"] as $key) {
            if ($summary[$key] !== null) {
                $summary[$key] = mb_substr($summary[$key], 0, 500);
            }
        }
        return $summary;
    }

    /**
     * Logs_erros locais com id acima do que o Central já guardou.
     *
     * @return array{after:int,logs:list<array<string,mixed>>}
     */
    public static function logsParaEnvio(PDO $connection, int $centralCursor): array
    {
        $maxId = (int) ($connection->query("SELECT COALESCE(MAX(id), 0) FROM logs_erros")->fetchColumn() ?: 0);
        $after = max(0, $centralCursor);
        // Banco do PC recriado: o Central precisa saber para aceitar ids
        // abaixo do cursor gravado (senão trata como reenvio e ignora).
        $reset = $after > $maxId;
        if ($after === 0 || $after > $maxId) {
            // Primeira vez ou banco do PC recriado (ids recomeçaram): não
            // inunda o Central com todo o histórico antigo.
            $after = max(0, $maxId - self::HISTORICO_INICIAL);
        }
        $statement = $connection->prepare(
            "SELECT id, origem, mensagem, contexto, criado_em
             FROM logs_erros WHERE id > :after ORDER BY id LIMIT " . self::LOGS_POR_ENVIO,
        );
        $statement->execute(["after" => $after]);
        $logs = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $logs[] = [
                "id" => (int) $row["id"],
                "origem" => (string) $row["origem"],
                "mensagem" => (string) $row["mensagem"],
                "contexto" => $row["contexto"],
                "criado_em" => $row["criado_em"] === null ? null : (string) $row["criado_em"],
            ];
        }
        return ["after" => $after, "logs" => $logs, "reset" => $reset];
    }
}
