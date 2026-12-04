<?php

declare(strict_types=1);

namespace App\Persistencia;

use PDO;

/**
 * Consulta paginada da trilha de auditoria (logs_auditoria) de uma empresa.
 *
 * No Central a trilha reúne as ações feitas no próprio Central e os eventos
 * recebidos de todos os PCs industriais. O metadata nunca é devolvido bruto:
 * eventos de usuário trazem hash de senha. Só campos conhecidos e inofensivos
 * vão para o resumo.
 */
final class RepositorioTrilhaAuditoria
{
    public const POR_PAGINA = 50;
    /** A trilha cresce com cada leitura: a contagem para neste limite. */
    public const LIMITE_CONTAGEM = 10000;

    private const CAMPOS_RESUMO = [
        "equipment_code", "number", "romaneio_number", "plate", "status", "state",
        "reason", "command", "stop_reason", "result", "resolution_note", "pdf_search_field",
    ];

    /**
     * @param bool $instalacaoLocal true no PC industrial: lá todo registro da
     *                              trilha nasceu no próprio PC (origem "pc").
     */
    public function __construct(private readonly PDO $connection, private readonly bool $instalacaoLocal = false)
    {
    }

    /** @return array<string,mixed> */
    public static function normalizarFiltros(array $query): array
    {
        $text = static function (string $key, int $limit) use ($query): string {
            $value = trim((string) ($query[$key] ?? ""));
            return mb_substr($value, 0, $limit);
        };
        $date = static function (string $key) use ($query): ?string {
            $value = trim((string) ($query[$key] ?? ""));
            return preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1 && strtotime($value) !== false ? $value : null;
        };
        $action = strtoupper($text("action", 100));
        $entityType = strtolower($text("entity_type", 100));
        $entityId = filter_var($query["entity_id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
        $origin = strtolower($text("origin", 16));
        $page = filter_var($query["page"] ?? 1, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1, "max_range" => 100000]]);
        return [
            "action" => preg_match('/\A[A-Z0-9_]{1,100}\z/', $action) === 1 ? $action : "",
            "entity_type" => preg_match('/\A[a-z0-9_]{1,100}\z/', $entityType) === 1 ? $entityType : "",
            "entity_id" => $entityId === false ? null : (int) $entityId,
            "user" => $text("user", 120),
            "equipment_code" => $text("equipment_code", 80),
            "origin" => in_array($origin, ["central", "pc"], true) ? $origin : "",
            "from" => $date("from"),
            "to" => $date("to"),
            "page" => $page === false ? 1 : (int) $page,
        ];
    }

    /** @return array{data:list<array<string,mixed>>,pagination:array<string,int|bool>} */
    public function listar(int $companyId, array $filtros): array
    {
        $where = ["a.company_id = :company_id"];
        $params = ["company_id" => $companyId];
        $syncedEvent = "(" . $this->json("a.metadata", '$.payload.action') . " IS NOT NULL OR a.action = 'RELATORIO_AUDITORIA_PUBLICADO')";
        if ($filtros["action"] !== "") {
            $where[] = "a.action = :action";
            $params["action"] = $filtros["action"];
        }
        if ($filtros["entity_type"] !== "") {
            $where[] = "LOWER(a.entity_type) = :entity_type";
            $params["entity_type"] = $filtros["entity_type"];
        }
        if ($filtros["entity_id"] !== null) {
            $where[] = "a.entity_id = :entity_id";
            $params["entity_id"] = $filtros["entity_id"];
        }
        if ($filtros["user"] !== "") {
            $where[] = "(u.name LIKE :user_name OR u.email LIKE :user_email)";
            $like = "%" . addcslashes($filtros["user"], "%_\\") . "%";
            $params["user_name"] = $like;
            $params["user_email"] = $like;
        }
        if ($filtros["equipment_code"] !== "") {
            $where[] = "(" . $this->json("a.metadata", '$.payload.data.equipment_code') . " = :equipment_code_a OR "
                . $this->json("a.metadata", '$.equipment_code') . " = :equipment_code_b)";
            $params["equipment_code_a"] = $filtros["equipment_code"];
            $params["equipment_code_b"] = $filtros["equipment_code"];
        }
        if ($this->instalacaoLocal) {
            // No PC industrial não há ações do Central na trilha local.
            if ($filtros["origin"] === "central") {
                $where[] = "1 = 0";
            }
        } elseif ($filtros["origin"] === "pc") {
            $where[] = $syncedEvent;
        } elseif ($filtros["origin"] === "central") {
            $where[] = "NOT " . $syncedEvent;
        }
        // created_at é gravado/lido em UTC; o período é escolhido no fuso da operação.
        if ($filtros["from"] !== null) {
            $where[] = "a.created_at >= :from_date";
            $params["from_date"] = self::limiteUtc($filtros["from"] . " 00:00:00");
        }
        if ($filtros["to"] !== null) {
            $where[] = "a.created_at <= :to_date";
            $params["to_date"] = self::limiteUtc($filtros["to"] . " 23:59:59");
        }
        $whereSql = implode(" AND ", $where);
        $from = "FROM logs_auditoria a LEFT JOIN usuarios u ON u.id = a.user_id AND u.company_id = a.company_id";

        $count = $this->connection->prepare(
            "SELECT COUNT(*) FROM (SELECT 1 {$from} WHERE {$whereSql} LIMIT " . (self::LIMITE_CONTAGEM + 1) . ") limitada",
        );
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $truncated = $total > self::LIMITE_CONTAGEM;
        $total = min($total, self::LIMITE_CONTAGEM);
        $pages = max(1, (int) ceil($total / self::POR_PAGINA));
        $page = min($filtros["page"], $pages);
        $offset = ($page - 1) * self::POR_PAGINA;

        $statement = $this->connection->prepare(
            "SELECT a.id, a.created_at, a.action, a.entity_type, a.entity_id, a.metadata,
                    u.name AS user_name, u.email AS user_email
             {$from} WHERE {$whereSql}
             ORDER BY a.created_at DESC, a.id DESC
             LIMIT " . self::POR_PAGINA . " OFFSET {$offset}",
        );
        $statement->execute($params);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $metadata = is_string($row["metadata"] ?? null) ? json_decode($row["metadata"], true) : null;
            $metadata = is_array($metadata) ? $metadata : [];
            $synced = is_array($metadata["payload"] ?? null) || $row["action"] === "RELATORIO_AUDITORIA_PUBLICADO";
            $data = $synced && is_array($metadata["payload"]["data"] ?? null) ? $metadata["payload"]["data"] : $metadata;
            $summary = [];
            foreach (self::CAMPOS_RESUMO as $key) {
                $value = $data[$key] ?? null;
                if (is_scalar($value) && trim((string) $value) !== "") {
                    $summary[$key] = mb_substr((string) $value, 0, 120);
                }
            }
            $rows[] = [
                "id" => (int) $row["id"],
                "created_at" => $row["created_at"],
                "action" => $row["action"],
                "entity_type" => $row["entity_type"],
                "entity_id" => $row["entity_id"] === null ? null : (int) $row["entity_id"],
                "user_name" => $row["user_name"],
                "user_email" => $row["user_email"],
                "origin" => $this->instalacaoLocal || $synced ? "pc" : "central",
                "summary" => $summary,
            ];
        }

        return [
            "data" => $rows,
            "pagination" => [
                "page" => $page,
                "per_page" => self::POR_PAGINA,
                "total" => $total,
                "pages" => $pages,
                "truncated" => $truncated,
            ],
        ];
    }

    private static function limiteUtc(string $localDateTime): string
    {
        return (new \DateTimeImmutable($localDateTime, new \DateTimeZone(date_default_timezone_get())))
            ->setTimezone(new \DateTimeZone("UTC"))
            ->format("Y-m-d H:i:s");
    }

    private function json(string $column, string $path): string
    {
        return $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === "sqlite"
            ? "json_extract({$column}, '{$path}')"
            : "JSON_UNQUOTE(JSON_EXTRACT({$column}, '{$path}'))";
    }
}
