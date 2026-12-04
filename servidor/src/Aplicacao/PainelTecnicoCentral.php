<?php

declare(strict_types=1);

namespace App\Aplicacao;

/**
 * Regras puras do Painel técnico e do indicador de sincronização do Central.
 *
 * Cada Dala tem um PC industrial próprio. O Central recebe heartbeat de cada
 * PC em instalacoes_industriais e o status dos dispositivos em
 * status_dispositivos; aqui esses dados são resumidos por PC/Dala, sem que um
 * PC esconda o estado do outro.
 */
final class PainelTecnicoCentral
{
    private const GRAVIDADE_STATUS = [
        "ONLINE" => 0,
        "DESCONHECIDO" => 1,
        "OFFLINE" => 2,
        "ERRO" => 3,
    ];

    /** Detalhes opcionais enviados por PCs novos; PCs antigos não os mandam. */
    public static function complementarDetalhesPc(array $details, array $industrialPc): array
    {
        $version = trim((string) ($industrialPc["version"] ?? ""));
        if ($version !== "" && preg_match('/^[\w.\-+]{1,64}$/u', $version) === 1) {
            $details["version"] = $version;
        }
        // Causa enviada pelo PC quando o instantâneo falha (status ERRO).
        $syncError = trim((string) ($industrialPc["sync_error"] ?? ""));
        if ($syncError !== "") {
            $details["sync_error"] = mb_substr($syncError, 0, 300);
        }
        $queue = $industrialPc["sync_queue"] ?? null;
        if (is_array($queue)) {
            $pending = filter_var($queue["pending"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0]]);
            $errors = filter_var($queue["errors"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0]]);
            if ($pending !== false && $errors !== false) {
                $lastError = trim((string) ($queue["last_error"] ?? ""));
                $details["sync_queue"] = [
                    "pending" => (int) $pending,
                    "errors" => (int) $errors,
                    "last_error" => $lastError === "" ? null : mb_substr($lastError, 0, 300),
                ];
            }
        }
        return $details;
    }

    /** Status de um PC pelo frescor do último heartbeat recebido. */
    public static function statusPc(mixed $reportedStatus, mixed $lastSeenAt, mixed $ageSeconds, int $signalLimitSeconds): string
    {
        $status = strtoupper(trim((string) ($reportedStatus ?? "")));
        $age = is_numeric($ageSeconds) ? (int) $ageSeconds : null;
        if ($status === "ERRO") {
            // ERRO vale enquanto o PC continua falando; se ele parou de
            // mandar heartbeat, a informação real é "sem comunicação".
            $semData = $lastSeenAt === null || trim((string) $lastSeenAt) === "";
            return $semData || $age === null || $age <= $signalLimitSeconds ? "ERRO" : "OFFLINE";
        }
        if ($lastSeenAt === null || trim((string) $lastSeenAt) === "") {
            return "DESCONHECIDO";
        }
        if ($status === "ONLINE" && $age !== null && $age <= $signalLimitSeconds) {
            return "ONLINE";
        }
        return "OFFLINE";
    }

    /**
     * Resume os PCs industriais da empresa, um por instalação/Dala.
     *
     * @param list<array<string,mixed>> $rows linhas de instalacoes_industriais com age_seconds
     * @return array{pcs:list<array<string,mixed>>,status:string,online:bool,last_seen_at:?string,age_seconds:?int,last_error:?string,disk:?array<string,mixed>}
     */
    public static function resumirPcs(array $rows, int $signalLimitSeconds): array
    {
        $pcs = [];
        foreach ($rows as $row) {
            $details = $row["details"] ?? null;
            if (is_string($details)) {
                $details = json_decode($details, true);
            }
            $details = is_array($details) ? $details : [];
            $disk = is_array($details["disk"] ?? null) ? $details["disk"] : [];
            $freeBytes = isset($disk["free_bytes"]) && is_numeric($disk["free_bytes"]) ? (int) $disk["free_bytes"] : null;
            $totalBytes = isset($disk["total_bytes"]) && is_numeric($disk["total_bytes"]) ? (int) $disk["total_bytes"] : null;
            $queue = is_array($details["sync_queue"] ?? null) ? $details["sync_queue"] : null;
            $status = self::statusPc($row["status"] ?? null, $row["last_seen_at"] ?? null, $row["age_seconds"] ?? null, $signalLimitSeconds);
            $pcs[] = [
                "installation_id" => (int) ($row["id"] ?? 0),
                "name" => (string) ($row["name"] ?? ""),
                "equipment_id" => isset($row["equipment_id"]) ? (int) $row["equipment_id"] : null,
                "equipment_name" => $row["equipment_name"] ?? null,
                "equipment_code" => $row["equipment_code"] ?? null,
                "status" => $status,
                "online" => $status === "ONLINE",
                "last_seen_at" => $row["last_seen_at"] ?? null,
                "age_seconds" => is_numeric($row["age_seconds"] ?? null) ? max(0, (int) $row["age_seconds"]) : null,
                "version" => isset($details["version"]) ? (string) $details["version"] : null,
                "disk" => [
                    "free_bytes" => $freeBytes,
                    "total_bytes" => $totalBytes,
                    "used_bytes" => $freeBytes !== null && $totalBytes !== null ? max(0, $totalBytes - $freeBytes) : null,
                    "free_percent" => isset($disk["free_percent"]) && is_numeric($disk["free_percent"]) ? (float) $disk["free_percent"] : null,
                ],
                "sync_queue" => $queue,
                "sync_error" => isset($details["sync_error"]) ? (string) $details["sync_error"] : null,
            ];
        }

        $status = $pcs === [] ? "DESCONHECIDO" : "ONLINE";
        $oldestSeenAt = null;
        $oldestAge = null;
        $errors = [];
        $worstDisk = null;
        foreach ($pcs as $pc) {
            if (self::GRAVIDADE_STATUS[$pc["status"]] > self::GRAVIDADE_STATUS[$status]) {
                $status = $pc["status"];
            }
            if ($pc["age_seconds"] !== null && ($oldestAge === null || $pc["age_seconds"] > $oldestAge)) {
                $oldestAge = $pc["age_seconds"];
                $oldestSeenAt = $pc["last_seen_at"];
            }
            $label = self::rotuloPc($pc);
            if ($pc["status"] === "ERRO") {
                $errors[] = "{$label}: PC informou erro"
                    . ($pc["sync_error"] !== null ? " ({$pc["sync_error"]})." : ".");
            } elseif ($pc["status"] === "OFFLINE") {
                $errors[] = $pc["age_seconds"] === null
                    ? "{$label}: PC sem comunicação com o Central."
                    : "{$label}: PC sem comunicação com o Central há {$pc["age_seconds"]} segundos.";
            } elseif ($pc["status"] === "DESCONHECIDO") {
                $errors[] = "{$label}: PC ativado, mas ainda sem sinal no Central.";
            }
            if (is_array($pc["sync_queue"]) && (int) ($pc["sync_queue"]["errors"] ?? 0) > 0) {
                $detail = trim((string) ($pc["sync_queue"]["last_error"] ?? ""));
                $errors[] = "{$label}: {$pc["sync_queue"]["errors"]} evento(s) com falha na fila do PC"
                    . ($detail !== "" ? " ({$detail})." : ".");
            }
            if ($pc["disk"]["free_percent"] !== null
                && ($worstDisk === null || $pc["disk"]["free_percent"] < $worstDisk["free_percent"])) {
                $worstDisk = $pc["disk"] + [
                    "installation_id" => $pc["installation_id"],
                    "equipment_name" => $pc["equipment_name"],
                ];
            }
        }

        return [
            "pcs" => $pcs,
            "status" => $status,
            "online" => $status === "ONLINE",
            "last_seen_at" => $oldestSeenAt,
            "age_seconds" => $oldestAge,
            "last_error" => $errors === [] ? null : implode(" ", $errors),
            "disk" => $worstDisk,
        ];
    }

    /**
     * Dispositivos do Painel técnico do Central, por Dala e tipo, a partir de
     * status_dispositivos (dados sincronizados dos PCs).
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function dispositivosPorDala(array $rows, int $signalLimitSeconds): array
    {
        $devices = [];
        foreach ($rows as $row) {
            $age = is_numeric($row["age_seconds"] ?? null) ? max(0, (int) $row["age_seconds"]) : null;
            $reported = strtoupper(trim((string) ($row["status"] ?? "")));
            $fresh = $age !== null && $age <= $signalLimitSeconds;
            $status = match (true) {
                $reported === "ERRO" => "ERRO",
                $reported === "ONLINE" && $fresh => "ONLINE",
                $reported === "DESCONHECIDO" => "DESCONHECIDO",
                default => "OFFLINE",
            };
            $devices[] = [
                "equipment_id" => (int) ($row["equipment_id"] ?? 0),
                "equipment_name" => $row["equipment_name"] ?? null,
                "equipment_code" => $row["equipment_code"] ?? null,
                "device_type" => strtoupper((string) ($row["device_type"] ?? "")),
                "status" => $status,
                "total" => 1,
                "active" => 1,
                "stale" => $status === "ONLINE" ? 0 : 1,
                "last_seen_at" => $row["last_seen_at"] ?? null,
                "age_seconds" => $age,
            ];
        }
        return $devices;
    }

    /**
     * Converte eventos COMANDO_CLP_* recebidos dos PCs (logs_auditoria) em
     * linhas de comando. Os originados no Central (remote_command_id) já estão
     * em solicitacoes_comandos_clp e são ignorados aqui.
     *
     * @param list<array<string,mixed>> $auditRows id, action, created_at, metadata
     * @param array<int,array<string,mixed>> $equipmentsById
     * @return list<array<string,mixed>>
     */
    public static function comandosDosPcs(array $auditRows, array $equipmentsById): array
    {
        $byCode = [];
        foreach ($equipmentsById as $id => $equipment) {
            $code = trim((string) ($equipment["equipment_code"] ?? ""));
            if ($code !== "") {
                $byCode[$code] = (int) $id;
            }
        }
        $commands = [];
        foreach ($auditRows as $row) {
            $metadata = $row["metadata"] ?? null;
            if (is_string($metadata)) {
                $metadata = json_decode($metadata, true);
            }
            $data = is_array($metadata) && is_array($metadata["payload"]["data"] ?? null)
                ? $metadata["payload"]["data"]
                : [];
            $remoteCommandId = filter_var($data["remote_command_id"] ?? null, FILTER_VALIDATE_INT);
            if ($remoteCommandId !== false && $remoteCommandId > 0) {
                continue;
            }
            $command = strtoupper(trim((string) ($data["command"] ?? "")));
            if ($command === "") {
                continue;
            }
            $action = (string) ($row["action"] ?? "");
            $status = $action === "COMANDO_CLP_EXPIRADO" ? "ERRO" : strtoupper((string) ($data["status"] ?? "ERRO"));
            if (!in_array($status, ["APLICADO", "REJEITADO", "ERRO"], true)) {
                $status = "ERRO";
            }
            $equipmentId = filter_var($data["remote_equipment_id"] ?? null, FILTER_VALIDATE_INT);
            if ($equipmentId === false || !isset($equipmentsById[(int) $equipmentId])) {
                $equipmentId = $byCode[trim((string) ($data["equipment_code"] ?? ""))] ?? null;
            }
            $equipment = $equipmentId !== null ? ($equipmentsById[(int) $equipmentId] ?? null) : null;
            $message = $data["message"] ?? null;
            $commands[] = [
                "id" => "pc-" . (int) ($row["id"] ?? 0),
                "origin" => "PC",
                "command" => $command,
                "status" => $status,
                "requested_at" => $row["created_at"] ?? null,
                "completed_at" => $row["created_at"] ?? null,
                "response_message" => $message === null ? null : mb_substr((string) $message, 0, 500),
                "equipment_id" => $equipment !== null ? (int) $equipmentId : null,
                "equipment_name" => $equipment["name"] ?? null,
                "equipment_code" => $equipment["equipment_code"] ?? ($data["equipment_code"] ?? null),
            ];
        }
        return $commands;
    }

    /**
     * @param list<array<string,mixed>> $central
     * @param list<array<string,mixed>> $pc
     * @return list<array<string,mixed>>
     */
    /**
     * Lê os eventos COMANDO_CLP_* (comandos dados nos PCs) de uma empresa em
     * logs_auditoria, numa janela limitada (índice company_id, created_at).
     *
     * @param array<int,array<string,mixed>> $equipmentsById
     * @return list<array<string,mixed>>
     */
    public static function carregarComandosDosPcs(
        \PDO $pdo,
        int $companyId,
        array $equipmentsById,
        int $limit = 30,
        int $windowDays = 7,
    ): array {
        $statement = $pdo->prepare(
            "SELECT a.id, a.company_id, a.action, a.created_at, a.metadata
             FROM logs_auditoria a
             WHERE a.company_id = :company_id AND a.created_at >= :since
               AND a.action IN ('COMANDO_CLP_CONCLUIDO', 'COMANDO_CLP_EXPIRADO')
             ORDER BY a.created_at DESC, a.id DESC LIMIT " . max(1, min(5000, $limit)),
        );
        $statement->execute([
            "company_id" => $companyId,
            "since" => gmdate("Y-m-d H:i:s", time() - max(1, $windowDays) * 86400),
        ]);
        return self::comandosDosPcs($statement->fetchAll(\PDO::FETCH_ASSOC), $equipmentsById);
    }

    /**
     * Página do histórico de uma Dala juntando comandos do Central (já em
     * ordem decrescente, os primeiros $offset + $perPage) e do PC.
     *
     * @param list<array<string,mixed>> $centralRows
     * @param list<array<string,mixed>> $pcRows
     * @return list<array<string,mixed>>
     */
    public static function paginaHistoricoDala(array $centralRows, array $pcRows, int $offset, int $perPage): array
    {
        if ($centralRows === [] && $pcRows === []) {
            return [];
        }
        $merged = self::mesclarComandos($centralRows, $pcRows, $offset + $perPage);
        return array_slice($merged, $offset, $perPage);
    }

    public static function mesclarComandos(array $central, array $pc, int $limit = 10): array
    {
        $all = array_merge($central, $pc);
        usort($all, static fn (array $a, array $b): int => strcmp(
            (string) ($b["requested_at"] ?? ""),
            (string) ($a["requested_at"] ?? ""),
        ));
        return array_slice($all, 0, max(1, $limit));
    }

    /** @param array<string,mixed> $pc */
    private static function rotuloPc(array $pc): string
    {
        foreach (["equipment_name", "equipment_code", "name"] as $field) {
            $value = trim((string) ($pc[$field] ?? ""));
            if ($value !== "") {
                return match ($field) {
                    "equipment_name" => $value,
                    "equipment_code" => "Dala {$value}",
                    default => "PC {$value}",
                };
            }
        }
        return "PC #" . (int) $pc["installation_id"];
    }
}
