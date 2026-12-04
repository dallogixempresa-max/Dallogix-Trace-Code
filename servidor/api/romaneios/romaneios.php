<?php

declare(strict_types=1);

require_once __DIR__ . "/../../configuracao/bootstrap.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioFilaSensor.php";
require_once __DIR__ . "/../../src/Aplicacao/ValidadorFilaSensor.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioRomaneiosLista.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioItensRomaneio.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioProdutosRomaneio.php";
require_once __DIR__ . "/../../src/Aplicacao/ResolvedorInstalacaoDestinatariaRomaneio.php";
require_once __DIR__ . "/../../src/Aplicacao/ReatribuicaoDestinoRomaneio.php";
require_once __DIR__ . "/../../src/Aplicacao/ValidadorEvidenciasOperacionais.php";

use App\Aplicacao\ReatribuicaoDestinoRomaneio;
use App\Aplicacao\ResolvedorInstalacaoDestinatariaRomaneio;
use App\Aplicacao\ValidadorEvidenciasOperacionais;
use App\Persistencia\RepositorioRomaneiosLista;
use App\Persistencia\RepositorioItensRomaneio;
use App\Persistencia\RepositorioProdutosRomaneio;

exigir_metodo_http(["GET", "PATCH", "POST"]);

$usuarioAtor = exigir_sessao_usuario();
$empresaId = $usuarioAtor["company_id"];
if ($empresaId === null) {
    responder_json(["error" => "Usuário sem empresa vinculada."], 403);
}

$companyId = (int) $empresaId;
if ($_SERVER["REQUEST_METHOD"] === "GET") {
    session_write_close();
}
$pdo = obter_conexao_banco();
$evidenceValidator = new ValidadorEvidenciasOperacionais(
    $pdo,
    realpath(__DIR__ . "/../../../armazenamento") ?: "",
);

if ($_SERVER["REQUEST_METHOD"] === "GET") {
    $detailId = filter_var($_GET["id"] ?? null, FILTER_VALIDATE_INT);
    if ($detailId) {
        $header = $pdo->prepare(
            "SELECT r.id, r.number, r.scheduled_date, r.status, r.expedidor, r.created_at, r.updated_at,
                    (SELECT rt.plate FROM romaneio_caminhoes rt WHERE rt.romaneio_id = r.id ORDER BY rt.id LIMIT 1) AS plate,
                    (SELECT rt.driver_name FROM romaneio_caminhoes rt WHERE rt.romaneio_id = r.id ORDER BY rt.id LIMIT 1) AS driver_name,
                    COALESCE((SELECT SUM(ri.planned_quantity) FROM romaneio_itens ri WHERE ri.romaneio_id = r.id), 0) AS planned_quantity,
                    COALESCE((SELECT SUM(ret.quantity) FROM retornos ret
                              JOIN carregamentos c3 ON c3.id = ret.carregamento_id
                              LEFT JOIN leituras lr ON lr.id = ret.leitura_id
                              WHERE c3.romaneio_id = r.id AND c3.company_id = r.company_id
                                AND (ret.leitura_id IS NULL OR lr.conta_na_meta = 1)), 0) AS returned_quantity,
                    COALESCE((SELECT SUM(GREATEST(0,
                      (SELECT COUNT(*) FROM leituras l JOIN carregamentos c2 ON c2.id = l.carregamento_id
                        WHERE c2.romaneio_id = r.id AND c2.company_id = r.company_id
                          AND l.result = 'VALIDO' AND l.conta_na_meta = 1 AND l.product_id = ri.product_id)
                      - COALESCE((SELECT SUM(ret.quantity) FROM retornos ret
                                  JOIN carregamentos c4 ON c4.id = ret.carregamento_id
                                  JOIN leituras lr ON lr.id = ret.leitura_id
                                  WHERE c4.romaneio_id = r.id AND c4.company_id = r.company_id
                                    AND lr.product_id = ri.product_id AND lr.conta_na_meta = 1), 0)
                    ))
                      FROM romaneio_itens ri
                      WHERE ri.romaneio_id = r.id AND ri.company_id = r.company_id
                        AND ri.id = (SELECT MIN(ri4.id) FROM romaneio_itens ri4
                                     WHERE ri4.romaneio_id = r.id AND ri4.product_id = ri.product_id)), 0) AS loaded_quantity,
                    COALESCE((SELECT COUNT(*) FROM eventos_sensor s JOIN carregamentos c5 ON c5.id = s.carregamento_id WHERE c5.romaneio_id = r.id AND c5.company_id = r.company_id AND s.conta_na_meta = 1 AND EXISTS (SELECT 1 FROM leituras lc WHERE lc.sensor_event_id = s.id AND lc.conta_na_meta = 1)), 0) AS detected_quantity,
                    (SELECT COUNT(*) FROM carregamentos c6 WHERE c6.romaneio_id = r.id AND c6.company_id = r.company_id) AS loading_count,
                    (SELECT COUNT(*) FROM solicitacoes_imagens_evidencia i JOIN carregamentos c7 ON c7.id = i.carregamento_id WHERE c7.romaneio_id = r.id AND c7.company_id = r.company_id AND i.status IN ('PENDENTE','CAPTURANDO')) AS pending_evidence_count,
                    (SELECT c8.id FROM carregamentos c8 WHERE c8.romaneio_id = r.id AND c8.company_id = r.company_id AND c8.state <> 'FINALIZADO' AND r.status NOT IN ('FINALIZADO', 'CANCELADO') ORDER BY c8.id DESC LIMIT 1) AS active_loading_id,
                    -- [romaneios] Destino (PC atribuído ou PC de origem) e origem.
                    r.assigned_installation_id,
                    COALESCE(r.assigned_installation_id, r.remote_installation_id) AS destination_installation_id,
                    COALESCE(di.name, oi.name) AS destination_installation_name,
                    COALESCE(de.name, oe.name) AS destination_equipment_name,
                    r.remote_installation_id AS origin_installation_id,
                    oi.name AS origin_installation_name,
                    oe.name AS origin_equipment_name
             FROM romaneios r
             LEFT JOIN instalacoes_industriais di ON di.id = r.assigned_installation_id AND di.company_id = r.company_id
             LEFT JOIN equipamentos de ON de.id = di.equipment_id
             LEFT JOIN instalacoes_industriais oi ON oi.id = r.remote_installation_id AND oi.company_id = r.company_id
             LEFT JOIN equipamentos oe ON oe.id = oi.equipment_id
             WHERE r.id = :id AND r.company_id = :company_id LIMIT 1",
        );
        $header->execute(["id" => $detailId, "company_id" => $companyId]);
        $romaneio = $header->fetch();
        if (!$romaneio) {
            responder_json(["error" => "Romaneio não encontrado."], 404);
        }
        if (trace_e_instalacao_local()) {
            // [romaneios] Destino/origem por PC só fazem sentido no central.
            foreach (["assigned_installation_id", "destination_installation_id", "destination_installation_name", "destination_equipment_name", "origin_installation_id", "origin_installation_name", "origin_equipment_name"] as $centralOnlyField) {
                unset($romaneio[$centralOnlyField]);
            }
        }

        $items = $pdo->prepare(
            'SELECT ri.id, ri.product_id, ri.truck_id, ri.planned_quantity, p.code, p.name, p.category,
                    -- MIN(pc.barcode) para casar com a escolha do relatório de auditoria.
                    -- Com vários códigos por produto, ORDER BY pc.id pegava o primeiro
                    -- cadastrado e o PDF o menor lexicográfico, exibindo códigos
                    -- diferentes para o mesmo item na tela e no documento.
                    COALESCE((SELECT MIN(pc.barcode) FROM codigos_produtos pc
                              WHERE pc.company_id = p.company_id AND pc.product_id = p.id), "") AS barcode
             FROM romaneio_itens ri JOIN produtos p ON p.id = ri.product_id
             WHERE ri.romaneio_id = :id AND p.company_id = :company_id ORDER BY ri.id',
        );
        $items->execute(["id" => $detailId, "company_id" => $companyId]);
        $romaneio["items"] = $items->fetchAll();

        $trucks = $pdo->prepare(
            "SELECT id, plate, driver_name FROM romaneio_caminhoes WHERE romaneio_id = :id ORDER BY id",
        );
        $trucks->execute(["id" => $detailId]);
        $romaneio["trucks"] = $trucks->fetchAll();
        responder_json(["data" => $romaneio]);
    }

    $parseDate = static function (string $value, string $label): ?string {
        $value = trim($value);
        if ($value === "") {
            return null;
        }
        $date = DateTime::createFromFormat("Y-m-d", $value);
        if (!$date || $date->format("Y-m-d") !== $value) {
            responder_json(["error" => "{$label} inválida."], 422);
        }
        return $value;
    };

    $dateFrom = $parseDate((string) ($_GET["date_from"] ?? ""), "Data inicial");
    $dateTo = $parseDate((string) ($_GET["date_to"] ?? ""), "Data final");
    $number = trim((string) ($_GET["number"] ?? ""));
    $expedidor = trim((string) ($_GET["expedidor"] ?? ""));
    $status = strtoupper(trim((string) ($_GET["status"] ?? "")));
    $page = filter_var(
        $_GET["page"] ?? 1,
        FILTER_VALIDATE_INT,
        ["options" => ["min_range" => 1, "max_range" => 1000000]],
    );
    $perPage = filter_var(
        $_GET["per_page"] ?? 50,
        FILTER_VALIDATE_INT,
        ["options" => ["min_range" => 10, "max_range" => 100]],
    );
    if ($page === false || $perPage === false) {
        responder_json(["error" => "Paginação inválida."], 422);
    }
    $offset = ($page - 1) * $perPage;
    $allowedStatuses = ["IMPORTADO", "AGUARDANDO", "EM_ANDAMENTO", "FINALIZADO", "CANCELADO"];

    // [romaneios] Filtro por Dala/PC de destino: id do PC ou "none" (sem PC fixo).
    $rawInstallationFilter = trim((string) ($_GET["installation_id"] ?? ""));
    $installationFilter = null;
    if ($rawInstallationFilter === "none") {
        $installationFilter = "none";
    } elseif ($rawInstallationFilter !== "") {
        $installationFilter = filter_var($rawInstallationFilter, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
        if ($installationFilter === false) {
            responder_json(["error" => "Dala/PC inválido."], 422);
        }
    }
    if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
        responder_json(["error" => "Data inicial não pode ser posterior à data final."], 422);
    }
    if ($status !== "" && !in_array($status, $allowedStatuses, true)) {
        responder_json(["error" => "Status inválido."], 422);
    }

    if ($number !== "") {
        if (mb_strlen($number, "UTF-8") > 80) {
            responder_json(["error" => "O número pode ter no máximo 80 caracteres."], 422);
        }
    }
    if ($expedidor !== "") {
        if (mb_strlen($expedidor, "UTF-8") > 160) {
            responder_json(["error" => "O expedidor pode ter no máximo 160 caracteres."], 422);
        }
    }

    $filters = [
        "date_from" => $dateFrom,
        "date_to" => $dateTo,
        "number" => $number,
        "expedidor" => $expedidor,
        "status" => $status !== "" ? $status : null,
        "installation" => $installationFilter,
    ];
    $repository = new RepositorioRomaneiosLista($pdo);
    $total = $repository->contar($companyId, $filters);
    $rows = $repository->listar($companyId, $filters, $perPage, $offset);

    foreach ($rows as &$row) {
        $finalizado = $row["status"] === "FINALIZADO";
        $row["has_divergence"] =
            $finalizado && (
                ((int) $row["loaded_quantity"] !== (int) $row["planned_quantity"]) ||
                (int) $row["ocorrencias_count"] > 0
            )
            ? 1
            : 0;
    }
    unset($row);
    responder_json([
        "data" => $rows,
        "meta" => [
            "page" => $page,
            "per_page" => $perPage,
            "total" => $total,
            "pages" => $total > 0 ? (int) ceil($total / $perPage) : 0,
        ],
    ]);
}

if ($_SERVER["REQUEST_METHOD"] === "PATCH") {
    exigir_csrf();
    $payload = ler_json_da_requisicao();
    $action = strtolower(trim((string) ($payload["action"] ?? "")));
    if (!in_array($action, ["cancel", "finish", "update"], true)) {
        responder_json(
            ["error" => "Ação inválida. Use cancel, finish ou update."],
            422,
        );
    }
    $allowedRoles = $action === "finish"
        ? ["ADMIN_EMPRESA", "SUPERVISOR", "USUARIO"]
        : ["ADMIN_EMPRESA", "SUPERVISOR"];
    if (!in_array($usuarioAtor["role"], $allowedRoles, true)) {
        responder_json(["error" => "Seu perfil não pode executar esta ação no romaneio."], 403);
    }

    if ($action === "finish") {
        $romaneioId = filter_var($payload["romaneio_id"] ?? null, FILTER_VALIDATE_INT);
        if (!$romaneioId) {
            responder_json(["error" => "Romaneio obrigatório."], 422);
        }
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare(
                "SELECT id, number, status FROM romaneios
                 WHERE id = :id AND company_id = :company_id LIMIT 1 FOR UPDATE",
            );
            $lock->execute(["id" => $romaneioId, "company_id" => $companyId]);
            $current = $lock->fetch();
            if (!$current) {
                $pdo->rollBack();
                responder_json(["error" => "Romaneio não encontrado."], 404);
            }
            if ($current["status"] === "FINALIZADO") {
                $pdo->rollBack();
                responder_json(["data" => ["id" => (int) $romaneioId, "status" => "FINALIZADO", "duplicate" => true]]);
            }
            if ($current["status"] !== "EM_ANDAMENTO") {
                $pdo->rollBack();
                responder_json(["error" => "Somente um romaneio em andamento pode ser encerrado."], 409);
            }

            $loadings = $pdo->prepare(
                "SELECT id, state FROM carregamentos
                 WHERE romaneio_id = :romaneio_id AND company_id = :company_id
                 ORDER BY id FOR UPDATE",
            );
            $loadings->execute(["romaneio_id" => $romaneioId, "company_id" => $companyId]);
            $loadingRows = $loadings->fetchAll();
            if ($loadingRows === []) {
                $pdo->rollBack();
                responder_json(["error" => "O romaneio ainda não possui carregamentos finalizados."], 409);
            }
            foreach ($loadingRows as $loadingRow) {
                if ($loadingRow["state"] !== "FINALIZADO") {
                    $pdo->rollBack();
                    responder_json(["error" => "Finalize todos os carregamentos antes de encerrar o romaneio."], 409);
                }
            }
            // Divergências de produto, quantidade e evidência são preservadas
            // para o relatório; não impedem o encerramento operacional.
            $finish = $pdo->prepare(
                "UPDATE romaneios SET status = 'FINALIZADO'
                 WHERE id = :id AND company_id = :company_id AND status = 'EM_ANDAMENTO'",
            );
            $finish->execute(["id" => $romaneioId, "company_id" => $companyId]);
            if ($finish->rowCount() !== 1) {
                throw new RuntimeException("O romaneio mudou de estado durante o encerramento.");
            }
            record_operational_event(
                $pdo,
                $usuarioAtor,
                "ROMANEIO_FINALIZADO",
                "romaneio",
                (int) $romaneioId,
                ["loading_count" => count($loadingRows), "number" => (string) $current["number"]],
            );
            $pdo->commit();
            responder_json(["data" => ["id" => (int) $romaneioId, "status" => "FINALIZADO"]]);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("Manifest finish failed: " . $exception->getMessage());
            responder_json(["error" => "Não foi possível encerrar o romaneio."], 500);
        }
    }

    if ($action === "cancel") {
        $romaneioId = filter_var($payload["romaneio_id"] ?? null, FILTER_VALIDATE_INT);
        $reason = trim((string) ($payload["justification"] ?? ""));
        if (!$romaneioId || $reason === "") {
            responder_json(["error" => "Romaneio e justificativa são obrigatórios para cancelar uma operação."], 422);
        }
        // Cancelamento forçado: as travas abaixo continuam avisando o usuário,
        // mas ele pode decidir sobrepô-las. O que foi sobreposto fica na
        // auditoria do romaneio e de cada carregamento.
        $force = ($payload["force"] ?? false) === true;
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare("SELECT r.id, r.status FROM romaneios r WHERE r.id = :id AND r.company_id = :company_id LIMIT 1 FOR UPDATE");
            $lock->execute(["id" => $romaneioId, "company_id" => $companyId]);
            $current = $lock->fetch();
            if (!$current) { $pdo->rollBack(); responder_json(["error" => "Romaneio não encontrado."], 404); }
            if (in_array($current["status"], ["FINALIZADO", "CANCELADO"], true)) { $pdo->rollBack(); responder_json(["error" => "Este romaneio já foi encerrado."], 409); }
            $activeLoadingsStatement = $pdo->prepare("SELECT id, equipment_id, state FROM carregamentos WHERE romaneio_id = :romaneio_id AND company_id = :company_id AND state <> 'FINALIZADO' ORDER BY id DESC FOR UPDATE");
            $activeLoadingsStatement->execute(["romaneio_id" => $romaneioId, "company_id" => $companyId]);
            $activeLoadings = $activeLoadingsStatement->fetchAll();
            // Cada trava não atendida vira um aviso. Sem "force", o primeiro
            // aviso bloqueia o cancelamento como antes; com "force", todos são
            // sobrepostos e registrados.
            $blockMessage = null;
            $bypassedByLoading = [];
            foreach ($activeLoadings as $activeLoading) {
                if (!in_array($activeLoading["state"], ["PREPARANDO", "PAUSADO", "EMERGENCIA"], true)) {
                    $blockMessage ??= "Antes de cancelar, coloque todas as Dalas em pausa ou emergência.";
                    $bypassedByLoading[(int) $activeLoading["id"]][] = ["check" => "DALA_EM_OPERACAO", "state" => (string) $activeLoading["state"]];
                }
            }
            if ($activeLoadings !== []) {
                $pendingSensorEvents = $pdo->prepare(
                    "SELECT COUNT(*) FROM eventos_sensor s
                     WHERE s.carregamento_id = :loading_id
                       AND NOT EXISTS (SELECT 1 FROM leituras l WHERE l.sensor_event_id = s.id)",
                );
                $sensorOutbox = new \App\Persistencia\RepositorioFilaSensor($pdo);
                foreach ($activeLoadings as $activeLoading) {
                    $activeLoadingId = (int) $activeLoading["id"];
                    $pendingSensorEvents->execute(["loading_id" => $activeLoadingId]);
                    $unregisteredCount = (int) $pendingSensorEvents->fetchColumn();
                    if ($unregisteredCount > 0) {
                        $blockMessage ??= "Aguarde o registro de cada passagem do sensor antes de cancelar.";
                        $bypassedByLoading[$activeLoadingId][] = ["check" => "PASSAGEM_SEM_REGISTRO", "count" => $unregisteredCount];
                    }

                    $sensorState = $sensorOutbox->consultar((int) $activeLoading["equipment_id"], true);
                    $pendingCount = \App\Aplicacao\ValidadorFilaSensor::pendentes($sensorState, $activeLoadingId);
                    if ($pendingCount === null || $pendingCount > 0) {
                        $blockMessage ??= "Aguarde o sensor confirmar o envio de todas as passagens antes de cancelar.";
                        $bypassedByLoading[$activeLoadingId][] = $pendingCount === null
                            ? ["check" => "SENSOR_SEM_CONFIRMACAO"]
                            : ["check" => "FILA_SENSOR_PENDENTE", "count" => $pendingCount];
                    }
                }
            }
            if ($blockMessage !== null && !$force) {
                $pdo->rollBack();
                responder_json(["error" => $blockMessage, "can_force" => true], 409);
            }
            $forced = $bypassedByLoading !== [];
            if ($activeLoadings !== []) {
                $updateLoading = $pdo->prepare("UPDATE carregamentos SET state = 'FINALIZADO', finished_at = NOW(), finish_justification = :reason WHERE romaneio_id = :romaneio_id AND company_id = :company_id AND state <> 'FINALIZADO'");
                $updateLoading->execute(["romaneio_id" => $romaneioId, "company_id" => $companyId, "reason" => ($forced ? "ROMANEIO CANCELADO (FORÇADO): " : "ROMANEIO CANCELADO: ") . $reason]);
                foreach ($activeLoadings as $activeLoading) {
                    $loadingEvent = ["romaneio_id" => (int) $romaneioId, "justification" => $reason];
                    if (isset($bypassedByLoading[(int) $activeLoading["id"]])) {
                        $loadingEvent["forced"] = true;
                        $loadingEvent["bypassed_checks"] = $bypassedByLoading[(int) $activeLoading["id"]];
                    }
                    record_operational_event($pdo, $usuarioAtor, "CARREGAMENTO_CANCELADO", "carregamento", (int) $activeLoading["id"], $loadingEvent);
                }
            }
            $pdo->prepare("UPDATE romaneios SET status = 'CANCELADO' WHERE id = :id AND company_id = :company_id")->execute(["id" => $romaneioId, "company_id" => $companyId]);
            $manifestEvent = ["justification" => $reason, "in_progress" => $activeLoadings !== []];
            if ($forced) {
                $manifestEvent["forced"] = true;
                $manifestEvent["bypassed_checks"] = array_map(
                    static fn (int $loadingId, array $checks): array => ["carregamento_id" => $loadingId, "checks" => $checks],
                    array_keys($bypassedByLoading),
                    array_values($bypassedByLoading),
                );
            }
            record_operational_event($pdo, $usuarioAtor, "ROMANEIO_CANCELADO", "romaneio", (int) $romaneioId, $manifestEvent);
            $pdo->commit();
            responder_json(["data" => ["id" => (int) $romaneioId, "status" => "CANCELADO"]]);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log("Manifest cancellation failed: " . $exception->getMessage());
            responder_json(["error" => "Não foi possível cancelar o romaneio."], 500);
        }
    }

    // O ramo cancel retorna via responder_json(); portanto, neste ponto a
    // validação anterior garante que a única ação restante é update.
        $romaneioId = filter_var($payload["romaneio_id"] ?? null, FILTER_VALIDATE_INT);
        $number = trim((string) ($payload["number"] ?? ""));
        $scheduledDate = trim((string) ($payload["scheduled_date"] ?? ""));
        $plate = strtoupper(trim((string) ($payload["plate"] ?? "")));
        $driverName = trim((string) ($payload["driver_name"] ?? ""));
        $expedidor = trim((string) ($payload["expedidor"] ?? ""));

        if (!$romaneioId || $number === "" || !placa_caminhao_valida($plate) || mb_strlen($number) > 80 || !preg_match('/^[A-Za-z0-9À-ÿ _.,\/-]{1,80}$/u', $number)) {
            responder_json(["error" => "Romaneio, código e placa são obrigatórios."], 422);
        }

        $date = DateTime::createFromFormat("Y-m-d", $scheduledDate);
        if (!$date || $date->format("Y-m-d") !== $scheduledDate) {
            responder_json(["error" => "Data do carregamento inválida."], 422);
        }
        if ($scheduledDate < date("Y-m-d")) {
            responder_json(["error" => "A data do carregamento não pode ser anterior ao dia atual do PC industrial."], 422);
        }

        $items = $payload["items"] ?? [];
        if (!is_array($items) || $items === [] || count($items) > 100) {
            responder_json(["error" => "Informe entre 1 e 100 itens com produto e quantidade."], 422);
        }

        $normalizedItems = [];
        foreach (array_values($items) as $index => $item) {
            if (!is_array($item)) {
                responder_json(["error" => "Item " . ($index + 1) . " inválido."], 422);
            }
            $productId = filter_var($item["product_id"] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($item["quantity"] ?? null, FILTER_VALIDATE_INT);
            if (!$productId || $quantity === false || $quantity < 1) {
                responder_json(["error" => "Item " . ($index + 1) . " inválido."], 422);
            }
            $normalizedItems[] = ["product_id" => $productId, "quantity" => $quantity];
        }

        try {
            $pdo->beginTransaction();
            $statement = $pdo->prepare(
                "SELECT r.id, r.status, EXISTS(SELECT 1 FROM carregamentos c WHERE c.romaneio_id = r.id) AS has_loading
                 FROM romaneios r WHERE r.id = :id AND r.company_id = :company_id LIMIT 1 FOR UPDATE",
            );
            $statement->execute(["id" => $romaneioId, "company_id" => $companyId]);
            $romaneio = $statement->fetch();
            if (!$romaneio) {
                $pdo->rollBack();
                responder_json(["error" => "Romaneio não encontrado."], 404);
            }
            if (!in_array($romaneio["status"], ["IMPORTADO", "AGUARDANDO"], true) || (int) $romaneio["has_loading"] === 1) {
                $pdo->rollBack();
                responder_json(["error" => "Só é possível editar um romaneio antes de iniciar o carregamento."], 409);
            }

            // [romaneios] Troca da Dala/PC de destino pelo admin no central, antes
            // do carregamento. null = sem PC fixo. Ausente mantém o destino atual
            // (PC e telas antigas). O PC anterior deixa de oferecer o romaneio
            // pelo aviso romaneios_reatribuidos do instantâneo.
            $destinationChange = null;
            if (array_key_exists("installation_id", $payload) && !trace_e_instalacao_local()) {
                $rawDestination = $payload["installation_id"];
                if ($rawDestination !== null && $rawDestination !== ""
                    && filter_var($rawDestination, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]) === false) {
                    $pdo->rollBack();
                    responder_json(["error" => "Instalação industrial não encontrada ou inacessível."], 422);
                }
                try {
                    $newDestination = ($rawDestination === null || $rawDestination === "")
                        ? null
                        : ResolvedorInstalacaoDestinatariaRomaneio::resolver($pdo, $companyId, (int) $usuarioAtor["id"], $rawDestination);
                } catch (DomainException $exception) {
                    $pdo->rollBack();
                    responder_json(["error" => $exception->getMessage()], 422);
                }
                if ($rawDestination !== null && $rawDestination !== "" && $newDestination === null) {
                    $pdo->rollBack();
                    responder_json(["error" => "Instalação industrial não encontrada ou inacessível."], 422);
                }
                $currentDestination = ReatribuicaoDestinoRomaneio::destinoAtual($pdo, $companyId, (int) $romaneioId);
                if ($currentDestination !== null && $currentDestination["assigned"] !== $newDestination) {
                    ReatribuicaoDestinoRomaneio::atribuir($pdo, $companyId, (int) $romaneioId, $newDestination);
                    $destinationChange = [
                        "from_installation_id" => $currentDestination["effective"],
                        "to_installation_id" => $newDestination,
                        "origin" => "EDICAO_ROMANEIO",
                    ];
                }
            }

            $productIds = array_values(array_unique(array_map(
                static fn (array $item): int => (int) $item["product_id"],
                $normalizedItems,
            )));
            $activeProducts = (new RepositorioProdutosRomaneio($pdo))
                ->buscarAtivosPorIds($companyId, $productIds);
            if (count($activeProducts) !== count($productIds)) {
                $pdo->rollBack();
                responder_json(["error" => "Produto não encontrado ou inativo."], 422);
            }

            $truckStatement = $pdo->prepare(
                "SELECT id FROM romaneio_caminhoes WHERE romaneio_id = :romaneio_id ORDER BY id LIMIT 1 FOR UPDATE",
            );
            $truckStatement->execute(["romaneio_id" => $romaneioId]);
            $truck = $truckStatement->fetch();
            if (!$truck) {
                $pdo->rollBack();
                responder_json(["error" => "Caminhão do romaneio não encontrado."], 409);
            }

            $pdo->prepare(
                "UPDATE romaneios SET number = :number, scheduled_date = :scheduled_date, expedidor = :expedidor WHERE id = :id AND company_id = :company_id",
            )->execute([
                "number" => $number,
                "scheduled_date" => $scheduledDate,
                "expedidor" => $expedidor !== "" ? $expedidor : null,
                "id" => $romaneioId,
                "company_id" => $companyId,
            ]);

            $pdo->prepare(
                "UPDATE romaneio_caminhoes SET plate = :plate, driver_name = :driver_name WHERE id = :id",
            )->execute([
                "plate" => $plate,
                "driver_name" => $driverName !== "" ? $driverName : null,
                "id" => $truck["id"],
            ]);

            $pdo->prepare("DELETE FROM romaneio_itens WHERE romaneio_id = :romaneio_id")
                ->execute(["romaneio_id" => $romaneioId]);

            (new RepositorioItensRomaneio($pdo))->inserirLinhas(
                $companyId,
                array_map(
                    static fn (array $item): array => [
                        "romaneio_id" => (int) $romaneioId,
                        "product_id" => (int) $item["product_id"],
                        "truck_id" => (int) $truck["id"],
                        "quantity" => (int) $item["quantity"],
                    ],
                    $normalizedItems,
                ),
            );

            record_operational_event(
                $pdo,
                $usuarioAtor,
                "ROMANEIO_ATUALIZADO",
                "romaneio",
                (int) $romaneioId,
                // edited_in marca a edição feita no central: só ela faz o
                // instantâneo devolver ao PC de origem o romaneio criado nele.
                trace_e_instalacao_local()
                    ? ["items" => count($normalizedItems)]
                    : ["items" => count($normalizedItems), "edited_in" => "CENTRAL"],
            );
            if ($destinationChange !== null) {
                record_operational_event($pdo, $usuarioAtor, "ROMANEIO_REATRIBUIDO", "romaneio", (int) $romaneioId, $destinationChange);
            }
            $pdo->commit();
            responder_json(["data" => ["id" => (int) $romaneioId, "status" => $romaneio["status"]]]);
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((int) $exception->errorInfo[1] === 1062) {
                responder_json(["error" => "Já existe um romaneio com este número."], 409);
            }
            responder_json(["error" => "Não foi possível atualizar o romaneio."], 500);
        }
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    responder_json(["error" => "Método não permitido."], 405);
}

exigir_csrf();
if (!in_array($usuarioAtor["role"], ["ADMIN_EMPRESA", "SUPERVISOR"], true)) {
    responder_json(["error" => "Perfil sem permissão para cadastrar romaneio."], 403);
}

$payload = ler_json_da_requisicao();
$number = trim((string) ($payload["number"] ?? ""));
$scheduledDate = trim((string) ($payload["scheduled_date"] ?? date("Y-m-d")));
$plate = strtoupper(trim((string) ($payload["plate"] ?? "")));
$driverName = trim((string) ($payload["driver_name"] ?? ""));
$expedidor = trim((string) ($payload["expedidor"] ?? ""));
$installationId = $payload["installation_id"] ?? null;

if ($number === "" || !placa_caminhao_valida($plate) || mb_strlen($number) > 80 || !preg_match('/^[A-Za-z0-9À-ÿ _.,\/-]{1,80}$/u', $number)) {
    responder_json(["error" => "Número e placa do caminhão são obrigatórios."], 422);
}

$date = DateTime::createFromFormat("Y-m-d", $scheduledDate);
if (!$date || $date->format("Y-m-d") !== $scheduledDate) {
    responder_json(["error" => "Data do carregamento inválida."], 422);
}
if ($scheduledDate < date("Y-m-d")) {
    responder_json(["error" => "A data do carregamento não pode ser anterior ao dia atual do PC industrial."], 422);
}

$items = $payload["items"] ?? null;
if (!is_array($items) || $items === []) {
    $legacyCode = trim((string) ($payload["product_code"] ?? ""));
    $legacyQuantity = filter_var($payload["planned_quantity"] ?? null, FILTER_VALIDATE_INT);
    if ($legacyCode !== "" && $legacyQuantity !== false && $legacyQuantity >= 1) {
        $items = [["product_code" => $legacyCode, "quantity" => $legacyQuantity]];
    }
}
if (!is_array($items) || $items === []) {
    responder_json(["error" => "Informe ao menos um item com produto e quantidade."], 422);
}
if (count($items) > 100) {
    responder_json(["error" => "Um romaneio pode conter no máximo 100 itens."], 422);
}

$normalizedItems = [];
foreach (array_values($items) as $index => $item) {
    if (!is_array($item)) {
        responder_json(["error" => "Item " . ($index + 1) . " inválido."], 422);
    }

    $quantity = filter_var($item["quantity"] ?? ($item["planned_quantity"] ?? null), FILTER_VALIDATE_INT);
    if ($quantity === false || $quantity < 1) {
        responder_json(["error" => "Item " . ($index + 1) . ": quantidade inválida."], 422);
    }

    $productId = filter_var($item["product_id"] ?? null, FILTER_VALIDATE_INT);
    $rawCode = trim((string) ($item["product_code"] ?? ($item["code"] ?? ($item["barcode"] ?? ""))));
    if (!$productId && $rawCode === "") {
        responder_json(["error" => "Item " . ($index + 1) . ": produto não informado."], 422);
    }

    $productKey = $productId ? "id:" . $productId : "code:" . $rawCode;
    $normalizedItems[] = [
        "product_id" => $productId,
        "key" => $productKey,
        "quantity" => $quantity,
    ];
}

try {
    $pdo->beginTransaction();

    $productRepository = new RepositorioProdutosRomaneio($pdo);
    $productIds = [];
    $productIdentifiers = [];
    foreach ($normalizedItems as $item) {
        if ($item["product_id"]) {
            $productIds[] = (int) $item["product_id"];
        } else {
            $productIdentifiers[] = substr((string) $item["key"], 5);
        }
    }
    $productsById = $productRepository->buscarAtivosPorIds($companyId, $productIds);
    $productsByIdentifier = $productRepository->buscarAtivosPorCodigoOuBarras(
        $companyId,
        $productIdentifiers,
    );
    $resolvedItems = [];
    foreach ($normalizedItems as $item) {
        $identifier = substr((string) $item["key"], 5);
        $product = $item["product_id"]
            ? ($productsById[(int) $item["product_id"]] ?? null)
            : ($productsByIdentifier[mb_strtolower($identifier, "UTF-8")] ?? null);
        if (!$product) {
            $pdo->rollBack();
            responder_json(
                ["error" => "Produto não encontrado ou inativo: " . substr((string) $item["key"], 5)],
                422,
            );
        }

        $resolvedItems[] = [
            "product" => $product,
            "quantity" => $item["quantity"],
        ];
    }

    try {
        $resolvedInstallationId = ResolvedorInstalacaoDestinatariaRomaneio::resolver(
            $pdo,
            $companyId,
            (int) $usuarioAtor["id"],
            $installationId,
        );
    } catch (DomainException $exception) {
        $pdo->rollBack();
        responder_json(["error" => $exception->getMessage()], 422);
    }

    $romaneioStatement = $pdo->prepare(
        'INSERT INTO romaneios (company_id, assigned_installation_id, assigned_installation_company_id, number, scheduled_date, status, expedidor)
         VALUES (:company_id, :installation_id, :installation_company_id, :number, :scheduled_date, \'AGUARDANDO\', :expedidor)',
    );
    $romaneioStatement->execute([
        "company_id" => $companyId,
        "installation_id" => $resolvedInstallationId,
        "installation_company_id" => $resolvedInstallationId !== null ? $companyId : null,
        "number" => $number,
        "scheduled_date" => $scheduledDate,
        "expedidor" => $expedidor !== "" ? $expedidor : null,
    ]);
    $romaneioId = (int) $pdo->lastInsertId();

    $truckStatement = $pdo->prepare(
        "INSERT INTO romaneio_caminhoes (romaneio_id, plate, driver_name) VALUES (:romaneio_id, :plate, :driver_name)",
    );
    $truckStatement->execute([
        "romaneio_id" => $romaneioId,
        "plate" => $plate,
        "driver_name" => $driverName !== "" ? $driverName : null,
    ]);
    $truckId = (int) $pdo->lastInsertId();

    (new RepositorioItensRomaneio($pdo))->inserirLinhas(
        $companyId,
        array_map(
            static fn (array $entry): array => [
                "romaneio_id" => $romaneioId,
                "product_id" => (int) $entry["product"]["id"],
                "truck_id" => $truckId,
                "quantity" => (int) $entry["quantity"],
            ],
            $resolvedItems,
        ),
    );

    record_operational_event(
        $pdo,
        $usuarioAtor,
        "ROMANEIO_CRIADO",
        "romaneio",
        $romaneioId,
        [
            "number" => $number,
            "truck_id" => $truckId,
                "items" => count($resolvedItems),
        ],
    );
    $pdo->commit();

    responder_json(
        [
            "data" => [
                "id" => $romaneioId,
                "number" => $number,
                "truck_id" => $truckId,
                "items" => count($resolvedItems),
                "status" => "AGUARDANDO",
            ],
        ],
        201,
    );
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ((int) $exception->errorInfo[1] === 1062) {
        responder_json(["error" => "Já existe um romaneio com este número."], 409);
    }
    responder_json(["error" => "Não foi possível salvar o romaneio."], 500);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $exception;
}
