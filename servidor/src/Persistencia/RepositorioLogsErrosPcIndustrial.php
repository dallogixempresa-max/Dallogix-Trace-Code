<?php

declare(strict_types=1);

namespace App\Persistencia;

use PDO;
use Throwable;

/**
 * Central: guarda em logs_erros os erros que cada PC industrial envia no
 * heartbeat (quedas de CLP/sensor/leitor/scanner, romaneio central ignorado,
 * exceções), com a empresa e a instalação/Dala de origem, para o ADMIN_EMPRESA
 * ver tudo em Logs de erros. O cursor por instalação
 * (instalacoes_industriais.last_error_log_id) evita duplicar o que já chegou.
 */
final class RepositorioLogsErrosPcIndustrial
{
    /** Máximo de logs aceitos por heartbeat de um PC. */
    public const MAXIMO_POR_ENVIO = 20;
    /** Máximo de logs vindos dos PCs por empresa em uma hora; o excesso é descartado. */
    public const MAXIMO_POR_HORA_EMPRESA = 300;
    public const PREFIXO_ORIGEM = "pc.";
    public const ORIGEM_LIMITE = "pc.limite_logs";

    private readonly string $inicioUltimaHoraSql;

    public function __construct(private readonly PDO $connection, ?string $inicioUltimaHoraSql = null)
    {
        $this->inicioUltimaHoraSql = $inicioUltimaHoraSql ?? "DATE_SUB(NOW(), INTERVAL 1 HOUR)";
    }

    /** Último log deste PC já guardado; null quando a coluna ainda não existe (migration 100 pendente). */
    public function cursor(int $companyId, int $installationId): ?int
    {
        try {
            $statement = $this->connection->prepare(
                "SELECT last_error_log_id FROM instalacoes_industriais
                 WHERE id = :installation_id AND company_id = :company_id LIMIT 1",
            );
            $statement->execute(["installation_id" => $installationId, "company_id" => $companyId]);
            $value = $statement->fetchColumn();
            return $value === false ? null : max(0, (int) $value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array{company_id:int,installation_id:int,installation_name?:string,equipment_id:?int} $installation
     * O piso é o maior entre o "after" informado pelo PC e o cursor gravado:
     * heartbeat repetido com "after" antigo (resposta perdida, dois workers)
     * não reinsere logs. Só com $bancoRecriado (maior id local do PC abaixo
     * do cursor) o PC pode recomeçar abaixo do cursor gravado.
     *
     * @param array<mixed> $logs Logs do PC: id, origem, mensagem, contexto, criado_em.
     * @return array{accepted:int,dropped:int,cursor:?int}
     */
    public function receber(array $installation, int $after, array $logs, bool $bancoRecriado = false): array
    {
        $companyId = (int) $installation["company_id"];
        $installationId = (int) $installation["installation_id"];
        $equipmentId = $installation["equipment_id"] === null ? null : (int) $installation["equipment_id"];
        $after = max(0, $after);

        $valid = [];
        foreach ($logs as $log) {
            if (!is_array($log)) {
                continue;
            }
            $id = filter_var($log["id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
            if ($id === false || $id === null || (int) $id <= $after) {
                continue;
            }
            $valid[(int) $id] = $log;
        }
        ksort($valid);
        $valid = array_slice($valid, 0, self::MAXIMO_POR_ENVIO, true);
        if ($valid === []) {
            return ["accepted" => 0, "dropped" => 0, "cursor" => null];
        }

        $equipment = ["code" => null, "name" => null];
        if ($equipmentId !== null) {
            $equipmentQuery = $this->connection->prepare(
                "SELECT equipment_code, name FROM equipamentos WHERE id = :id AND company_id = :company_id LIMIT 1",
            );
            $equipmentQuery->execute(["id" => $equipmentId, "company_id" => $companyId]);
            $row = $equipmentQuery->fetch(PDO::FETCH_ASSOC) ?: [];
            $equipment = ["code" => $row["equipment_code"] ?? null, "name" => $row["name"] ?? null];
        }

        $ownsTransaction = !$this->connection->inTransaction();
        if ($ownsTransaction) {
            $this->connection->beginTransaction();
        }
        try {
            if (!$bancoRecriado) {
                $lock = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === "sqlite" ? "" : " FOR UPDATE";
                $stored = $this->connection->prepare(
                    "SELECT last_error_log_id FROM instalacoes_industriais
                     WHERE id = :installation_id AND company_id = :company_id LIMIT 1" . $lock,
                );
                $stored->execute(["installation_id" => $installationId, "company_id" => $companyId]);
                $floor = max($after, (int) ($stored->fetchColumn() ?: 0));
                $valid = array_filter($valid, static fn (int $id): bool => $id > $floor, ARRAY_FILTER_USE_KEY);
                if ($valid === []) {
                    if ($ownsTransaction) {
                        $this->connection->commit();
                    }
                    return ["accepted" => 0, "dropped" => 0, "cursor" => null];
                }
            }
            $recent = $this->connection->prepare(
                "SELECT COUNT(*) FROM logs_erros
                 WHERE company_id = :company_id AND origem LIKE 'pc.%'
                   AND criado_em >= {$this->inicioUltimaHoraSql}",
            );
            $recent->execute(["company_id" => $companyId]);
            $budget = max(0, self::MAXIMO_POR_HORA_EMPRESA - (int) $recent->fetchColumn());

            $insert = $this->connection->prepare(
                "INSERT INTO logs_erros (company_id, user_id, origem, mensagem, contexto)
                 VALUES (:company_id, NULL, :origem, :mensagem, :contexto)",
            );
            $accepted = 0;
            $dropped = 0;
            $lastId = 0;
            foreach ($valid as $id => $log) {
                $lastId = $id;
                if ($accepted >= $budget) {
                    $dropped++;
                    continue;
                }
                $insert->execute([
                    "company_id" => $companyId,
                    "origem" => self::origem((string) ($log["origem"] ?? "")),
                    "mensagem" => self::mensagem((string) ($log["mensagem"] ?? "")),
                    "contexto" => self::contexto($log, $installation, $equipment),
                ]);
                $accepted++;
            }

            if ($dropped > 0) {
                $notice = $this->connection->prepare(
                    "SELECT 1 FROM logs_erros
                     WHERE company_id = :company_id AND origem = :origem
                       AND criado_em >= {$this->inicioUltimaHoraSql}
                     LIMIT 1",
                );
                $notice->execute(["company_id" => $companyId, "origem" => self::ORIGEM_LIMITE]);
                if ($notice->fetchColumn() === false) {
                    $insert->execute([
                        "company_id" => $companyId,
                        "origem" => self::ORIGEM_LIMITE,
                        "mensagem" => "Limite de " . self::MAXIMO_POR_HORA_EMPRESA
                            . " logs por hora vindos dos PCs atingido; registros excedentes foram descartados.",
                        "contexto" => self::contexto(["id" => $lastId], $installation, $equipment),
                    ]);
                }
            }

            // Avança o cursor mesmo com descarte, para o PC não reenviar sem fim.
            // Sem GREATEST: quando o banco do PC foi recriado, os ids recomeçam.
            $cursor = $this->connection->prepare(
                "UPDATE instalacoes_industriais SET last_error_log_id = :last_id
                 WHERE id = :installation_id AND company_id = :company_id",
            );
            $cursor->execute([
                "last_id" => $lastId,
                "installation_id" => $installationId,
                "company_id" => $companyId,
            ]);
            if ($ownsTransaction) {
                $this->connection->commit();
            }
            return ["accepted" => $accepted, "dropped" => $dropped, "cursor" => $lastId];
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Resumo da fila do PC recebido no heartbeat, só com campos conhecidos.
     *
     * @return array<string,mixed>|null
     */
    public static function normalizarResumoFila(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $count = static function (mixed $value): ?int {
            $number = filter_var($value, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0]]);
            return $number === false || $number === null ? null : (int) $number;
        };
        $text = static function (mixed $value, int $limit): ?string {
            if (!is_scalar($value)) {
                return null;
            }
            $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', " ", (string) $value));
            if ($clean === "") {
                return null;
            }
            if (function_exists("trace_redigir_segredos")) {
                $clean = \trace_redigir_segredos($clean);
            }
            return mb_substr($clean, 0, $limit);
        };
        return [
            "pending" => $count($raw["pending"] ?? null) ?? 0,
            "errors" => $count($raw["errors"] ?? null) ?? 0,
            "dead_letter" => $count($raw["dead_letter"] ?? null) ?? 0,
            "oldest_at" => $text($raw["oldest_at"] ?? null, 40),
            "last_error" => $text($raw["last_error"] ?? null, 500),
            "last_sync_at" => $text($raw["last_sync_at"] ?? null, 40),
            "last_sync_error" => $text($raw["last_sync_error"] ?? null, 500),
        ];
    }

    private static function origem(string $origin): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_.:-]/', "_", trim($origin)) ?: "erro";
        return mb_substr(self::PREFIXO_ORIGEM . $clean, 0, 120);
    }

    private static function mensagem(string $message): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', " ", $message));
        if ($clean === "") {
            $clean = "Falha registrada no PC industrial.";
        }
        if (function_exists("trace_redigir_segredos")) {
            $clean = \trace_redigir_segredos($clean);
        }
        return mb_substr($clean, 0, 1000);
    }

    /**
     * @param array<string,mixed> $log
     * @param array<string,mixed> $installation
     * @param array{code:?string,name:?string} $equipment
     */
    private static function contexto(array $log, array $installation, array $equipment): string
    {
        $original = $log["contexto"] ?? null;
        if (is_string($original)) {
            $original = json_decode($original, true);
        }
        $context = [
            "pc" => [
                "installation_id" => (int) $installation["installation_id"],
                "installation_name" => mb_substr((string) ($installation["installation_name"] ?? ""), 0, 160),
                "equipment_id" => $installation["equipment_id"] === null ? null : (int) $installation["equipment_id"],
                "equipment_code" => $equipment["code"],
                "equipment_name" => $equipment["name"],
                "log_id" => (int) ($log["id"] ?? 0),
                "criado_em" => is_scalar($log["criado_em"] ?? null) ? mb_substr((string) $log["criado_em"], 0, 40) : null,
            ],
        ];
        if (is_array($original)) {
            foreach (["correlation_id", "upstream_correlation_id"] as $key) {
                if (is_scalar($original[$key] ?? null)) {
                    $context[$key] = mb_substr((string) $original[$key], 0, 120);
                }
            }
            $encodedOriginal = json_encode($original, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encodedOriginal !== false && strlen($encodedOriginal) <= 4000) {
                $context["contexto_pc"] = $original;
            }
        }
        return json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: "{}";
    }
}
