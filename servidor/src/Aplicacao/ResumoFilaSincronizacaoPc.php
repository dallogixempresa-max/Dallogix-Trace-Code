<?php

declare(strict_types=1);

namespace App\Aplicacao;

use PDO;

/**
 * Resumo da fila PC→Central enviado no heartbeat do PC industrial.
 *
 * Sem ele o Central só via a própria fila (Central→PC): eventos recusados ou
 * presos no PC ficavam invisíveis para o administrador da empresa.
 */
final class ResumoFilaSincronizacaoPc
{
    private const LIMITE_TEXTO = 300;

    /**
     * PC: o mesmo resumo enviado em industrial_pc.sync (DiagnosticoLocalPcIndustrial),
     * no formato de sync_queue. Um só cálculo por heartbeat: as telas do Central
     * não mostram números diferentes para a mesma fila.
     *
     * @param array<string,mixed> $local
     */
    public static function doResumoLocal(array $local): array
    {
        $processing = (int) ($local["processing"] ?? 0);
        return self::normalizar([
            "pending" => max(0, (int) ($local["pending"] ?? 0) - $processing),
            "processing" => $processing,
            "errors" => (int) ($local["errors"] ?? 0),
            "dead_letter" => (int) ($local["dead_letter"] ?? 0),
            "oldest_at" => $local["oldest_at"] ?? null,
            "last_error" => $local["last_error"] ?? null,
            "last_remote_sync_error" => $local["last_sync_error"] ?? null,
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
            // Erros da fila podem citar URL/token: redigidos antes de sair do
            // PC (doResumoLocal) e de serem gravados no Central.
            if ($text !== "" && $key !== "oldest_at" && function_exists("trace_redigir_segredos")) {
                $text = trim((string) \trace_redigir_segredos($text));
            }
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
