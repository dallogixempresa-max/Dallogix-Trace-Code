<?php

declare(strict_types=1);

namespace App\Persistencia;

use PDO;

final class RepositorioMonitoramento
{
    public function __construct(private readonly PDO $connection)
    {
    }

    /** @return list<array<string,mixed>> */
    public function listarStatusDispositivos(int $companyId): array
    {
        return $this->consultar(
            "SELECT d.equipment_id, d.device_type, d.status, d.last_seen_at, d.details,
                    CASE WHEN d.last_seen_at IS NULL THEN NULL
                         ELSE TIMESTAMPDIFF(SECOND, d.last_seen_at, NOW(3))
                    END AS segundos_sem_sinal,
                    CASE WHEN d.last_seen_at IS NULL THEN NULL
                         ELSE TIMESTAMPDIFF(MICROSECOND, d.last_seen_at, NOW(3))
                    END AS micros_sem_sinal,
                    e.equipment_code
             FROM status_dispositivos d
             JOIN equipamentos e ON e.id = d.equipment_id
             WHERE e.company_id = :company_id
               AND d.device_type IN ('CLP', 'SENSOR', 'SCANNER')
             ORDER BY e.equipment_code, d.device_type",
            ["company_id" => $companyId],
        );
    }

    /** @return list<array<string,mixed>> */
    public function contarRomaneios(int $companyId, int $periodDays): array
    {
        return $this->consultar(
            "SELECT status, COUNT(*) AS total
             FROM romaneios
             WHERE company_id = :company_id
               AND created_at >= DATE_SUB(NOW(), INTERVAL {$periodDays} DAY)
             GROUP BY status",
            ["company_id" => $companyId],
        );
    }

    /** @return list<array<string,mixed>> */
    public function contarLeituras(int $companyId, int $periodDays): array
    {
        return $this->consultar(
            // Saca a mais com produto do romaneio fica VALIDO, mas não conta na
            // carga: sai de "Leituras válidas registradas" e fica separada.
            "SELECT CASE WHEN l.result = 'VALIDO' AND l.conta_na_meta <> 1
                         THEN 'VALIDO_NAO_CONTADO' ELSE l.result END AS result,
                    COUNT(*) AS total
             FROM leituras l
             JOIN carregamentos c ON c.id = l.carregamento_id
             WHERE l.company_id = :reading_company_id
               AND c.company_id = :loading_company_id
               AND l.read_at >= DATE_SUB(NOW(), INTERVAL {$periodDays} DAY)
             GROUP BY 1",
            [
                "reading_company_id" => $companyId,
                "loading_company_id" => $companyId,
            ],
        );
    }

    /** @return list<array<string,mixed>> */
    public function obterUltimaLeitura(int $companyId): array
    {
        return $this->consultar(
            "SELECT l.barcode, l.result, l.read_at
             FROM leituras l
             WHERE l.company_id = :company_id
             ORDER BY l.id DESC
             LIMIT 1",
            ["company_id" => $companyId],
        );
    }

    /** @return list<array<string,mixed>> */
    public function listarOcorrenciasRecentes(int $companyId): array
    {
        return $this->consultar(
            "SELECT o.id, o.type, o.quantity, o.description, o.created_at
             FROM ocorrencias o
             WHERE o.company_id = :company_id
             ORDER BY o.id DESC
             LIMIT 10",
            ["company_id" => $companyId],
        );
    }

    /** @return list<array<string,mixed>> */
    public function listarAuditoriaRecente(int $companyId): array
    {
        return $this->consultar(
            "SELECT action, entity_type, entity_id, created_at
             FROM logs_auditoria
             WHERE company_id = :company_id
             ORDER BY id DESC
             LIMIT 10",
            ["company_id" => $companyId],
        );
    }

    public function contarSincronizacoesPendentes(int $companyId): int
    {
        $rows = $this->consultar(
            "SELECT COUNT(*) AS total
             FROM fila_sincronizacao q
             WHERE q.company_id = :company_id
               AND q.status IN ('PENDENTE', 'ERRO', 'PROCESSANDO')",
            ["company_id" => $companyId],
        );

        return (int) ($rows[0]["total"] ?? 0);
    }

    /** @return list<array<string,mixed>> */
    public function listarMaquinas(int $companyId, int $clpSignalLimit): array
    {
        return $this->consultar(
            "WITH carregamento_candidato AS (
                SELECT c.id, c.equipment_id, c.state, c.romaneio_id, c.truck_id, c.leituras_validas,
                       ROW_NUMBER() OVER (PARTITION BY c.equipment_id ORDER BY c.id DESC) AS numero
                FROM carregamentos c
                JOIN romaneios r2 ON r2.id = c.romaneio_id
                WHERE c.state <> 'FINALIZADO'
                  AND c.company_id = :company_id_carregamentos
                  AND r2.status NOT IN ('FINALIZADO', 'CANCELADO')
            ), romaneios_ativos AS (
                SELECT DISTINCT cc.romaneio_id
                FROM carregamento_candidato cc
                WHERE cc.numero = 1
            ), quantidades_romaneio AS (
                SELECT ri.romaneio_id, ri.truck_id, SUM(ri.planned_quantity) AS planned_quantity
                FROM romaneio_itens ri
                JOIN romaneios_ativos ra ON ra.romaneio_id = ri.romaneio_id
                GROUP BY ri.romaneio_id, ri.truck_id
            )
            SELECT e.id, e.equipment_code, e.name,
                   CASE
                       WHEN d.status = 'ONLINE' AND d.last_seen_at >= DATE_SUB(NOW(3), INTERVAL {$clpSignalLimit} SECOND) THEN 'ONLINE'
                       WHEN d.status = 'ERRO' THEN 'ERRO'
                       ELSE 'OFFLINE'
                   END AS clp_status,
                   d.last_seen_at,
                   CASE WHEN d.last_seen_at IS NULL THEN NULL
                        ELSE TIMESTAMPDIFF(SECOND, d.last_seen_at, NOW(3))
                   END AS segundos_sem_sinal,
                   d.details AS clp_details,
                   c.id AS carregamento_id, c.state AS carregamento_state,
                   r.id AS romaneio_id, r.number AS romaneio_number, rt.plate,
                   COALESCE(qe.planned_quantity, 0) + COALESCE(qg.planned_quantity, 0) AS planned_quantity,
                   COALESCE(c.leituras_validas, 0) AS valid_readings
            FROM equipamentos e
            LEFT JOIN status_dispositivos d
              ON d.equipment_id = e.id AND d.device_type = 'CLP'
            LEFT JOIN carregamento_candidato c
              ON c.equipment_id = e.id AND c.numero = 1
            LEFT JOIN romaneios r ON r.id = c.romaneio_id
            LEFT JOIN romaneio_caminhoes rt ON rt.id = c.truck_id
            LEFT JOIN quantidades_romaneio qe
              ON qe.romaneio_id = c.romaneio_id AND qe.truck_id = c.truck_id
            LEFT JOIN quantidades_romaneio qg
              ON qg.romaneio_id = c.romaneio_id AND qg.truck_id IS NULL
            WHERE e.company_id = :company_id
            ORDER BY e.equipment_code",
            [
                "company_id_carregamentos" => $companyId,
                "company_id" => $companyId,
            ],
        );
    }

    /** @return list<array<string,mixed>> */
    public function listarCarregamentosAtivos(int $companyId): array
    {
        $rows = $this->consultar(
            "WITH carregamentos_ativos AS (
                SELECT c.id, c.company_id, c.romaneio_id, c.truck_id,
                       c.equipment_id, c.state, c.started_at, c.finished_at,
                       c.leituras_validas, c.stop_reason, c.operator_alert
                FROM carregamentos c
                JOIN romaneios r ON r.id = c.romaneio_id
                WHERE c.company_id = :company_id_ativos
                  AND c.state <> 'FINALIZADO'
                  AND r.status NOT IN ('FINALIZADO', 'CANCELADO')
            ), quantidades_romaneio AS (
                SELECT ca.id AS carregamento_id,
                       SUM(ri.planned_quantity) AS planned_quantity
                FROM carregamentos_ativos ca
                JOIN romaneio_itens ri
                  ON ri.romaneio_id = ca.romaneio_id
                 AND (ri.truck_id = ca.truck_id OR ri.truck_id IS NULL)
                GROUP BY ca.id
            ), eventos_detectados AS (
                -- O índice idx_sensor_loading_equipment cobre este vínculo e a contagem.
                -- Só conta a passagem já classificada (leitura que conta na meta):
                -- saca a mais ou fora do romaneio nunca aparece, nem por um instante,
                -- enquanto o pulso M2052 espera o resultado do leitor.
                SELECT se.carregamento_id, se.equipment_id, COUNT(*) AS detected_bags
                FROM eventos_sensor se
                JOIN carregamentos_ativos ca
                  ON ca.id = se.carregamento_id AND ca.equipment_id = se.equipment_id
                WHERE se.conta_na_meta = 1
                  AND EXISTS (SELECT 1 FROM leituras lc WHERE lc.sensor_event_id = se.id AND lc.conta_na_meta = 1)
                GROUP BY se.carregamento_id, se.equipment_id
            ), leituras_scanner AS (
                -- Produto incorreto (fora do romaneio ou código não cadastrado)
                -- e saca a mais são retirados da carga: aparecem só no relatório,
                -- não na tela.
                SELECT l.carregamento_id, COUNT(*) AS scanner_readings
                FROM leituras l
                JOIN carregamentos_ativos ca
                  ON ca.id = l.carregamento_id AND ca.company_id = l.company_id
                WHERE l.barcode IS NOT NULL
                  AND l.result = 'VALIDO' AND l.conta_na_meta = 1
                GROUP BY l.carregamento_id
            ), evidencias_excesso AS (
                SELECT r.carregamento_id,
                       COUNT(*) AS excess_evidence_requests,
                       SUM(CASE WHEN r.status = 'CAPTURADA' THEN 1 ELSE 0 END) AS excess_evidence_captured,
                       SUM(CASE WHEN r.status IN ('PENDENTE', 'CAPTURANDO') THEN 1 ELSE 0 END) AS excess_evidence_pending,
                       SUM(CASE WHEN r.status = 'ERRO' THEN 1 ELSE 0 END) AS excess_evidence_failed
                FROM solicitacoes_imagens_evidencia r
                JOIN carregamentos_ativos ca ON ca.id = r.carregamento_id
                WHERE r.reason = 'EXCESSO'
                GROUP BY r.carregamento_id
            ), leituras_recentes AS (
                SELECT l.carregamento_id, l.barcode, l.product_id, l.result, l.read_at,
                       ROW_NUMBER() OVER (
                           PARTITION BY l.carregamento_id
                           ORDER BY l.read_at DESC, l.id DESC
                       ) AS rn
                FROM leituras l
                JOIN carregamentos_ativos ca
                  ON ca.id = l.carregamento_id AND ca.company_id = l.company_id
            ), alertas_fim_carga AS (
                SELECT la.entity_id AS carregamento_id,
                       JSON_UNQUOTE(JSON_EXTRACT(la.metadata, '$.message')) AS end_product_alert,
                       ROW_NUMBER() OVER (PARTITION BY la.entity_id ORDER BY la.id DESC) AS rn
                FROM logs_auditoria la
                JOIN carregamentos_ativos ca ON ca.id = la.entity_id
                WHERE la.company_id = :company_id_alertas
                  AND la.action IN ('ALERTA_FIM_CARGA', 'ALERTA_FIM_PRODUTO')
                  AND la.entity_type = 'carregamento'
            )
            SELECT ca.id, ca.state, ca.equipment_id, ca.started_at, ca.finished_at,
                   r.number AS romaneio_number, rt.plate, e.equipment_code,
                   COALESCE(qr.planned_quantity, 0) AS planned_quantity,
                   COALESCE(ca.leituras_validas, 0) AS valid_readings,
                   COALESCE(ed.detected_bags, 0) AS detected_bags,
                   COALESCE(lsr.scanner_readings, 0) AS scanner_readings,
                   COALESCE(ee.excess_evidence_requests, 0) AS excess_evidence_requests,
                   COALESCE(ee.excess_evidence_captured, 0) AS excess_evidence_captured,
                   COALESCE(ee.excess_evidence_pending, 0) AS excess_evidence_pending,
                   COALESCE(ee.excess_evidence_failed, 0) AS excess_evidence_failed,
                   lr.barcode AS last_scanner_barcode,
                   lr.product_id AS last_scanner_product_id,
                   lr.result AS last_scanner_result,
                   lr.read_at AS last_scanner_read_at,
                   -- Produto do catálogo fora do romaneio é gravado sem product_id; o
                   -- visor não pode chamá-lo de código não cadastrado.
                   CASE WHEN lr.result = 'PRODUTO_INCORRETO' AND lr.product_id IS NULL AND EXISTS (
                       SELECT 1 FROM codigos_produtos cp
                       JOIN produtos cpp ON cpp.id = cp.product_id AND cpp.company_id = cp.company_id
                       WHERE cp.barcode = lr.barcode AND cp.company_id = ca.company_id AND cpp.active = 1
                   ) THEN 1 ELSE 0 END AS last_scanner_catalog_product,
                   ca.stop_reason, ca.operator_alert,
                   afp.end_product_alert
            FROM carregamentos_ativos ca
            JOIN romaneios r ON r.id = ca.romaneio_id
            JOIN romaneio_caminhoes rt ON rt.id = ca.truck_id
            LEFT JOIN equipamentos e ON e.id = ca.equipment_id
            LEFT JOIN quantidades_romaneio qr ON qr.carregamento_id = ca.id
            LEFT JOIN eventos_detectados ed
              ON ed.carregamento_id = ca.id AND ed.equipment_id = ca.equipment_id
            LEFT JOIN leituras_scanner lsr ON lsr.carregamento_id = ca.id
            LEFT JOIN evidencias_excesso ee ON ee.carregamento_id = ca.id
            LEFT JOIN leituras_recentes lr
              ON lr.carregamento_id = ca.id AND lr.rn = 1
            LEFT JOIN alertas_fim_carga afp
              ON afp.carregamento_id = ca.id AND afp.rn = 1
            ORDER BY ca.id DESC",
            [
                "company_id_ativos" => $companyId,
                "company_id_alertas" => $companyId,
            ],
        );
        foreach ($rows as &$row) {
            $row["items"] = [];
        }
        unset($row);
        if ($rows === []) {
            return $rows;
        }

        return $this->anexarItensCarregados($rows, $companyId);
    }

    /** @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
    private function anexarItensCarregados(array $rows, int $companyId): array
    {
        $loadingIds = array_values(array_unique(array_map(
            static fn (array $row): int => (int) $row["id"],
            $rows,
        )));
        $loadingPlaceholders = [];
        $readingPlaceholders = [];
        $returnReadingPlaceholders = [];
        $noReadPlaceholders = [];
        $productNoReadPlaceholders = [];
        $plannedItemPlaceholders = [];
        $params = [
            "company_id" => $companyId,
            "reading_company_id" => $companyId,
            "no_read_company_id" => $companyId,
            "product_no_read_company_id" => $companyId,
            "planned_items_company_id" => $companyId,
        ];
        foreach ($loadingIds as $index => $loadingId) {
            $name = "loading_id_{$index}";
            $loadingPlaceholders[] = ":{$name}";
            $params[$name] = $loadingId;
            $readingName = "reading_loading_id_{$index}";
            $readingPlaceholders[] = ":{$readingName}";
            $params[$readingName] = $loadingId;
            $returnReadingName = "return_reading_loading_id_{$index}";
            $returnReadingPlaceholders[] = ":{$returnReadingName}";
            $params[$returnReadingName] = $loadingId;
            $noReadName = "no_read_loading_id_{$index}";
            $noReadPlaceholders[] = ":{$noReadName}";
            $productNoReadName = "product_no_read_loading_id_{$index}";
            $productNoReadPlaceholders[] = ":{$productNoReadName}";
            $params[$productNoReadName] = $loadingId;
            $params[$noReadName] = $loadingId;
            $plannedItemName = "planned_item_loading_id_{$index}";
            $plannedItemPlaceholders[] = ":{$plannedItemName}";
            $params[$plannedItemName] = $loadingId;
        }

        $items = $this->consultar(
            "WITH leituras_validas AS (
                SELECT l.carregamento_id, l.product_id, COUNT(*) AS loaded_quantity
                FROM leituras l
                WHERE l.company_id = :reading_company_id
                  AND l.result = 'VALIDO' AND l.conta_na_meta = 1
                  AND l.carregamento_id IN (" . implode(", ", $readingPlaceholders) . ")
                GROUP BY l.carregamento_id, l.product_id
            ), leituras_sem_leitura AS (
                -- Passagens do sensor sem código decodificado, já vinculadas ao produto.
                SELECT l.carregamento_id, l.product_id, COUNT(*) AS quantity
                FROM leituras l
                WHERE l.company_id = :product_no_read_company_id
                  AND l.result = 'SEM_LEITURA' AND l.conta_na_meta = 1 AND l.product_id IS NOT NULL
                  AND NOT EXISTS (SELECT 1 FROM retornos r WHERE r.leitura_id = l.id)
                  AND l.carregamento_id IN (" . implode(", ", $productNoReadPlaceholders) . ")
                GROUP BY l.carregamento_id, l.product_id
            ), leituras_sem_produto AS (
                SELECT l.carregamento_id, COUNT(*) AS quantity
                FROM leituras l
                WHERE l.company_id = :no_read_company_id
                  AND l.result = 'SEM_LEITURA' AND l.conta_na_meta = 1 AND l.product_id IS NULL
                  AND NOT EXISTS (SELECT 1 FROM retornos r WHERE r.leitura_id = l.id)
                  AND l.carregamento_id IN (" . implode(", ", $noReadPlaceholders) . ")
                GROUP BY l.carregamento_id
            ), produtos_planejados AS (
                SELECT c.id AS carregamento_id, COUNT(DISTINCT ri.product_id) AS quantity
                FROM carregamentos c
                JOIN romaneio_itens ri
                  ON ri.romaneio_id = c.romaneio_id
                 AND (ri.truck_id = c.truck_id OR ri.truck_id IS NULL)
                WHERE c.company_id = :planned_items_company_id
                  AND c.id IN (" . implode(", ", $plannedItemPlaceholders) . ")
                GROUP BY c.id
            ), retornos_por_item AS (
                SELECT r.carregamento_id, l.product_id, SUM(r.quantity) AS returned_quantity
                FROM retornos r
                JOIN leituras l ON l.id = r.leitura_id
                WHERE r.carregamento_id IN (" . implode(", ", $returnReadingPlaceholders) . ")
                  AND l.conta_na_meta = 1
                GROUP BY r.carregamento_id, l.product_id
            )
            SELECT c.id AS loading_id, ri.product_id, p.name, p.code,
                   SUM(ri.planned_quantity) AS planned_quantity,
                   GREATEST(0,
                     COALESCE(lv.loaded_quantity, 0)
                     - COALESCE(ret.returned_quantity, 0)
                   ) AS loaded_quantity,
                   COALESCE(lsl.quantity, 0)
                     + CASE WHEN pp.quantity = 1 THEN COALESCE(lsp.quantity, 0) ELSE 0 END AS no_read_quantity
            FROM carregamentos c
            JOIN romaneio_itens ri
              ON ri.romaneio_id = c.romaneio_id
             AND (ri.truck_id = c.truck_id OR ri.truck_id IS NULL)
            JOIN produtos p ON p.id = ri.product_id
            LEFT JOIN leituras_validas lv
              ON lv.carregamento_id = c.id AND lv.product_id = ri.product_id
            LEFT JOIN leituras_sem_leitura lsl
              ON lsl.carregamento_id = c.id AND lsl.product_id = ri.product_id
            LEFT JOIN retornos_por_item ret
              ON ret.carregamento_id = c.id AND ret.product_id = ri.product_id
            LEFT JOIN leituras_sem_produto lsp ON lsp.carregamento_id = c.id
            LEFT JOIN produtos_planejados pp ON pp.carregamento_id = c.id
            WHERE c.company_id = :company_id
              AND c.id IN (" . implode(", ", $loadingPlaceholders) . ")
            GROUP BY c.id, ri.product_id, p.name, p.code, lv.loaded_quantity, ret.returned_quantity,
                     lsl.quantity, lsp.quantity, pp.quantity
            ORDER BY c.id DESC, ri.product_id",
            $params,
        );

        $itemsByLoading = [];
        foreach ($items as $item) {
            $planned = (int) $item["planned_quantity"];
            $loaded = (int) $item["loaded_quantity"];
            $itemsByLoading[(int) $item["loading_id"]][] = [
                "product_id" => (int) $item["product_id"],
                "name" => $item["name"],
                "code" => $item["code"],
                "planned_quantity" => $planned,
                "loaded_quantity" => $loaded,
                "no_read_quantity" => (int) $item["no_read_quantity"],
                "remaining_quantity" => max(0, $planned - $loaded),
            ];
        }

        foreach ($rows as &$row) {
            $row["items"] = $itemsByLoading[(int) $row["id"]] ?? [];
        }
        unset($row);

        return $rows;
    }

    /** @param array<string,mixed> $params @return list<array<string,mixed>> */
    private function consultar(string $sql, array $params): array
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll();
    }
}
