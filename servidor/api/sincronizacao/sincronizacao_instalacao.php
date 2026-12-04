<?php

declare(strict_types=1);

define("TRACE_SKIP_SESSION", true);

require_once __DIR__ . "/../../configuracao/bootstrap.php";
require_once __DIR__ . "/../../src/Aplicacao/DetalhesHeartbeatInstalacao.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioConfiguracaoAcoesDala.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioUsuariosSincronizacao.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioConfirmacaoFilaCentral.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioLogsErrosPcIndustrial.php";
require_once __DIR__ . "/../../src/Aplicacao/ResumoFilaSincronizacaoPc.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioConfiguracoesEmpresaSincronizadas.php";
require_once __DIR__ . "/../../src/Aplicacao/PainelTecnicoCentral.php";

if (trace_e_instalacao_local()) {
    responder_json(["error" => "Endpoint disponível somente no servidor central."], 403);
}

exigir_metodo_http(["GET", "POST"]);
// Dalas/PCs: o heartbeat (POST) também é aceito de PC ativado ainda sem
// Dala, para que o Central mostre que ele está ligado. O snapshot (GET)
// continua exigindo a Dala vinculada.
$company = exigir_instalacao_remota(($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST");
$pdo = obter_conexao_banco();
$companyId = (int) $company["id"];
$installationId = (int) $company["installation_id"];
$equipmentId = (int) ($company["equipment_id"] ?? 0);
// [filas-logs] Confirmação da fila Central→PC por PC (ver RepositorioConfirmacaoFilaCentral).
$queueConfirmation = new App\Persistencia\RepositorioConfirmacaoFilaCentral($pdo);
$snapshotQueueCursor = static fn (PDO $connection, int $companyId): int => $queueConfirmation->cursor($companyId);
// [/filas-logs]

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $payload = ler_json_da_requisicao();
    if (($payload["action"] ?? "") !== "heartbeat") {
        responder_json(["error" => "Ação de sincronização inválida."], 422);
    }
    $industrialPcReceived = false;
    $industrialPc = $payload["industrial_pc"] ?? null;
    if (is_array($industrialPc)) {
        $pcStatus = strtoupper(trim((string) ($industrialPc["status"] ?? "")));
        if (in_array($pcStatus, ["ONLINE", "OFFLINE", "ERRO", "DESCONHECIDO"], true)) {
            $reportedAt = trim((string) ($industrialPc["reported_at"] ?? ""));
            $pcDetails = ["source" => "instalacao_local"];
            if ($reportedAt !== "") {
                $pcDetails["reported_at"] = mb_substr($reportedAt, 0, 64);
            }
            $disk = $industrialPc["disk"] ?? null;
            if (is_array($disk)) {
                $freeBytes = filter_var($disk["free_bytes"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0]]);
                $totalBytes = filter_var($disk["total_bytes"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
                $freePercent = is_numeric($disk["free_percent"] ?? null) ? (float) $disk["free_percent"] : null;
                if ($freeBytes !== false && $totalBytes !== false && $freePercent !== null && $freePercent >= 0 && $freePercent <= 100) {
                    $pcDetails["disk"] = [
                        "free_bytes" => (int) $freeBytes,
                        "total_bytes" => (int) $totalBytes,
                        "free_percent" => round($freePercent, 2),
                    ];
                }
            }
            // Versão do PC e causa do heartbeat ERRO (campos opcionais de PCs
            // novos; PC antigo não envia). A fila do PC fica no bloco abaixo.
            $pcDetails = App\Aplicacao\PainelTecnicoCentral::complementarDetalhesPc($pcDetails, $industrialPc);
            // relatorios-config: resumo da fila PC→Central (PC antigo não envia).
            $pcSyncQueue = App\Aplicacao\ResumoFilaSincronizacaoPc::normalizar($industrialPc["sync_queue"] ?? null);
            if ($pcSyncQueue !== null) {
                $pcDetails["sync_queue"] = $pcSyncQueue;
            }
            // [filas-logs] Resumo da fila do próprio PC (pendentes, erros, fila
            // morta, último erro). Opcional: PC antigo não envia.
            $localQueue = App\Persistencia\RepositorioLogsErrosPcIndustrial::normalizarResumoFila(
                $industrialPc["sync"] ?? null,
            );
            if ($localQueue !== null) {
                $pcDetails["local_queue"] = $localQueue;
            }
            // [/filas-logs]
            $pcParameters = [
                "status" => $pcStatus,
                "details" => json_encode($pcDetails, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                "installation_id" => $installationId,
                "company_id" => $companyId,
            ];
            if ($equipmentId > 0) {
                $pcParameters["equipment_id"] = $equipmentId;
            }
            $pcUpsert = $pdo->prepare(
                "UPDATE instalacoes_industriais
                 SET status = :status, last_seen_at = NOW(3), details = :details
                 WHERE id = :installation_id AND company_id = :company_id
                   AND " . ($equipmentId > 0 ? "equipment_id = :equipment_id" : "equipment_id IS NULL") . "
                   AND sync_token_hash IS NOT NULL",
            );
            $pcUpsert->execute($pcParameters);
            $industrialPcReceived = $pcUpsert->rowCount() === 1;

            // Compatibilidade com instalações que ainda expõem o contrato
            // legado de status do PC industrial. A tabela é verificada antes
            // para que o heartbeat continue funcionando após a migração para
            // instalacoes_industriais.
            $legacyTableExists = (bool) $pdo->query(
                "SELECT 1
                 FROM information_schema.tables
                 WHERE table_schema = DATABASE()
                   AND table_name = 'status_pc_industrial'
                 LIMIT 1",
            )->fetchColumn();
            if ($legacyTableExists) {
                $legacyPcUpsert = $pdo->prepare(
                    "INSERT INTO status_pc_industrial
                         (company_id, status, last_seen_at, details)
                     VALUES (:company_id, :status, NOW(3), :details)
                     ON DUPLICATE KEY UPDATE
                         status = VALUES(status),
                         last_seen_at = VALUES(last_seen_at),
                         details = VALUES(details)",
                );
                $legacyPcUpsert->execute([
                    "company_id" => $companyId,
                    "status" => $pcStatus,
                    "details" => json_encode($pcDetails, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                ]);
                $industrialPcReceived = true;
            }
        }
    }
    $upsert = $pdo->prepare(
        "INSERT INTO status_dispositivos
         (equipment_id, device_type, status, last_seen_at, details)
         SELECT e.id, :device_type, :status, NOW(3), :details
         FROM equipamentos e
         WHERE e.company_id = :company_id
           AND e.id = :installation_equipment_id
           AND ((:remote_equipment_id_a IS NOT NULL AND e.id = :remote_equipment_id_b)
             OR (:equipment_code_a <> '' AND e.equipment_code = :equipment_code_b))
         LIMIT 1
         ON DUPLICATE KEY UPDATE status = VALUES(status), last_seen_at = VALUES(last_seen_at), details = VALUES(details)",
    );
    $received = 0;
    foreach (($payload["heartbeats"] ?? []) as $heartbeat) {
        $deviceType = strtoupper(trim((string) ($heartbeat["device_type"] ?? "")));
        $status = strtoupper(trim((string) ($heartbeat["status"] ?? "")));
        if (!in_array($deviceType, ["CLP", "SCANNER", "SENSOR", "SERVER"], true)) {
            continue;
        }
        if (!in_array($status, ["ONLINE", "OFFLINE", "ERRO", "DESCONHECIDO"], true)) {
            continue;
        }
        $remoteEquipmentId = filter_var($heartbeat["remote_equipment_id"] ?? null, FILTER_VALIDATE_INT);
        // Frescor informado pelo PC: idade do último sinal do dispositivo no
        // relógio do próprio PC. Fica só nos detalhes (informativo); o PC já
        // rebaixa ONLINE vencido para OFFLINE. last_seen_at continua NOW(3)
        // para não mudar a disponibilidade usada pelos comandos da operação.
        $ageMs = filter_var(
            $heartbeat["age_ms"] ?? null,
            FILTER_VALIDATE_INT,
            ["options" => ["min_range" => 0]],
        );
        $equipmentCode = trim((string) ($heartbeat["equipment_code"] ?? ""));
        $normalizedDetails = App\Aplicacao\DetalhesHeartbeatInstalacao::normalizar(
            $deviceType,
            $status,
            $heartbeat["details"] ?? null,
        );
        if ($ageMs !== false && $ageMs !== null) {
            $normalizedDetails["device_age_ms"] = min((int) $ageMs, 2_592_000_000);
        }
        $details = json_encode(
            $normalizedDetails,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
        $upsert->execute([
            "device_type" => $deviceType,
            "status" => $status,
            "details" => $details,
            "company_id" => $companyId,
            "remote_equipment_id_a" => $remoteEquipmentId === false ? null : (int) $remoteEquipmentId,
            "remote_equipment_id_b" => $remoteEquipmentId === false ? null : (int) $remoteEquipmentId,
            "equipment_code_a" => $equipmentCode,
            "equipment_code_b" => $equipmentCode,
            "installation_equipment_id" => $equipmentId,
        ]);
        // MySQL pode retornar rowCount() = 0 quando o heartbeat repete
        // exatamente os mesmos valores. A requisição ainda foi aceita e deve
        // ser contabilizada como recebida.
        $received++;
    }
    $deliveredQueueId = filter_var($payload["delivered_queue_id"] ?? null, FILTER_VALIDATE_INT);
    $deliveredEvents = 0;
    if ($deliveredQueueId !== false && $deliveredQueueId !== null && (int) $deliveredQueueId > 0) {
        // [filas-logs] Confirmação por PC: bloqueado, arquivado ou parado não segura a fila.
        $deliveredEvents = $queueConfirmation->confirmar($companyId, $installationId, $equipmentId, (int) $deliveredQueueId);
    }
    // [filas-logs] Logs de erro do PC (opcional: PC antigo não envia o campo).
    $errorLogsResult = null;
    if (is_array($payload["error_logs"] ?? null)) {
        try {
            $errorLogsResult = (new App\Persistencia\RepositorioLogsErrosPcIndustrial($pdo))->receber(
                [
                    "company_id" => $companyId,
                    "installation_id" => $installationId,
                    "installation_name" => (string) ($company["installation_name"] ?? ""),
                    "equipment_id" => $equipmentId,
                ],
                (int) (filter_var($payload["error_logs_after"] ?? 0, FILTER_VALIDATE_INT) ?: 0),
                $payload["error_logs"],
                ($payload["error_logs_reset"] ?? false) === true,
            );
        } catch (Throwable $exception) {
            // Falha ao guardar logs não pode derrubar o heartbeat nem a confirmação da fila.
            registrar_log_erro($exception, "sincronizacao.logs_pc", [
                "company_id" => $companyId,
                "contexto" => [
                    "installation_id" => $installationId,
                    "installation_name" => (string) ($company["installation_name"] ?? ""),
                    "equipment_id" => $equipmentId,
                ],
            ]);
        }
    }
    // [/filas-logs]
    responder_json(["data" => [
        "received" => $received,
        "industrial_pc_received" => $industrialPcReceived,
        "delivered_events" => $deliveredEvents,
        "error_logs_received" => $errorLogsResult["accepted"] ?? 0,
        "error_logs_dropped" => $errorLogsResult["dropped"] ?? 0,
    ]]);
}

$syncCursorValue = $snapshotQueueCursor($pdo, $companyId);

$equipmentStatement = $pdo->prepare(
    "SELECT id, equipment_code, name, plc_ip, plc_port, external_port, plc_protocol
     FROM equipamentos WHERE company_id = :company_id AND id = :equipment_id ORDER BY id",
);
$equipmentStatement->execute(["company_id" => $companyId, "equipment_id" => $equipmentId]);
$equipamentos = $equipmentStatement->fetchAll();

$loadingStatement = $pdo->prepare(
    "SELECT c.id, c.remote_carregamento_id, c.equipment_id, c.romaneio_id, c.truck_id,
            c.state, c.started_at, r.status AS romaneio_status, r.number AS romaneio_number, r.expedidor,
            r.scheduled_date, t.plate, t.driver_name, e.equipment_code,
            e.name AS equipment_name
     FROM carregamentos c
     JOIN romaneios r ON r.id = c.romaneio_id
     JOIN romaneio_caminhoes t ON t.id = c.truck_id
     LEFT JOIN equipamentos e ON e.id = c.equipment_id
     WHERE c.company_id = :company_id AND c.equipment_id = :equipment_id
       AND c.state <> 'FINALIZADO'
       AND r.status NOT IN ('FINALIZADO', 'CANCELADO')
     ORDER BY c.id",
);
$loadingStatement->execute(["company_id" => $companyId, "equipment_id" => $equipmentId]);
$carregamentos = $loadingStatement->fetchAll();
$cancelledManifestsStatement = $pdo->prepare(
    "SELECT id, number, scheduled_date, status, expedidor
     FROM romaneios
     WHERE company_id = :company_id AND status = 'CANCELADO'
     ORDER BY id",
);
$cancelledManifestsStatement->execute(["company_id" => $companyId]);
$cancelledManifests = $cancelledManifestsStatement->fetchAll();
// Romaneios encerrados no central nos últimos dias que passaram por esta Dala.
// Um carregamento encerrado aqui sai do instantâneo e o PC o finaliza por
// ausência, mas sem saber se o romaneio também foi encerrado (outra Dala pode
// continuar). Sem este aviso o romaneio ficava EM_ANDAMENTO no PC e o
// relatório com as fotos do Keyence não podia ser gerado lá. A janela conta a
// partir da mudança do romaneio (updated_at, gravado no encerramento), não do
// fim do carregamento desta Dala: numa divisão de carga a outra Dala pode
// terminar dias depois. Um PC sem sincronizar por mais tempo que a janela
// depende do encerramento manual.
$finishedManifestsStatement = $pdo->prepare(
    "SELECT r.id, r.number, r.status
     FROM romaneios r
     WHERE r.company_id = :company_id AND r.status = 'FINALIZADO'
       AND r.updated_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
       AND EXISTS (
         SELECT 1 FROM carregamentos c
         WHERE c.company_id = r.company_id AND c.romaneio_id = r.id
           AND c.equipment_id = :equipment_id
       )
     ORDER BY r.id",
);
$finishedManifestsStatement->execute(["company_id" => $companyId, "equipment_id" => $equipmentId]);
$finishedManifests = $finishedManifestsStatement->fetchAll();
$availableManifestsStatement = $pdo->prepare(
    "SELECT r.id, r.number, r.scheduled_date, r.status, r.expedidor,
            t.id AS truck_id, t.plate, t.driver_name
     FROM romaneios r
     JOIN romaneio_caminhoes t ON t.romaneio_id = r.id
     WHERE r.company_id = :company_id
       AND (
         r.assigned_installation_id = :installation_id
         -- [romaneios] Criado neste PC, sem destino trocado e editado pelo admin
         -- no central: a edição volta para o PC de origem. Sem edição no central
         -- o PC já tem o romaneio; devolvê-lo a cada instantâneo deixava um PC
         -- antigo regredir para AGUARDANDO um romaneio já preparado nele enquanto
         -- o CARREGAMENTO_PREPARADO ainda estava na fila.
         OR (
           r.assigned_installation_id IS NULL
           AND r.remote_installation_id = :origin_installation_id
           AND EXISTS (
             SELECT 1 FROM logs_auditoria central_edit
             WHERE central_edit.company_id = r.company_id
               AND central_edit.entity_type = 'romaneio'
               AND central_edit.entity_id = r.id
               AND central_edit.action = 'ROMANEIO_ATUALIZADO'
               AND JSON_UNQUOTE(JSON_EXTRACT(central_edit.metadata, '$.edited_in')) = 'CENTRAL'
           )
         )
         OR (
           r.assigned_installation_id IS NULL
           AND r.remote_installation_id IS NULL
           AND NOT EXISTS (
             SELECT 1 FROM instalacoes_industriais other_installation
             WHERE other_installation.company_id = r.company_id
               AND other_installation.id <> :other_installation_id
               AND other_installation.archived_at IS NULL
               AND other_installation.access_blocked_at IS NULL
           )
         )
       )
       AND r.status IN ('IMPORTADO', 'AGUARDANDO')
       AND NOT EXISTS (
         SELECT 1 FROM carregamentos c
         WHERE c.company_id = r.company_id AND c.romaneio_id = r.id
       )
     ORDER BY r.id, t.id",
);
$availableManifestsStatement->execute([
    "company_id" => $companyId,
    "installation_id" => $installationId,
    "origin_installation_id" => $installationId,
    "other_installation_id" => $installationId,
]);
// [romaneios] Romaneios ainda não carregados que o admin destinou a outro PC
// (reatribuição ou preparação em Dala de outro PC). Sem este aviso a cópia que
// ficou aqui continuava AGUARDANDO e o mesmo caminhão podia ser carregado em
// duas Dalas. Romaneios sem destino (NULL) não entram: com um único PC eles são
// deste PC e com vários continuam como estavam. PC antigo ignora a lista.
// Romaneio já FINALIZADO no outro PC (na mesma janela de romaneios_finalizados)
// também entra: o PC que estava offline durante a reatribuição não fica com a
// cópia AGUARDANDO para sempre.
$reassignedManifestsStatement = $pdo->prepare(
    "SELECT r.id, r.number
     FROM romaneios r
     WHERE r.company_id = :company_id
       AND (
         r.status IN ('IMPORTADO', 'AGUARDANDO', 'EM_ANDAMENTO')
         OR (r.status = 'FINALIZADO' AND r.updated_at >= DATE_SUB(NOW(), INTERVAL 7 DAY))
       )
       AND (
         (r.assigned_installation_id IS NOT NULL AND r.assigned_installation_id <> :installation_id)
         OR (r.assigned_installation_id IS NULL AND r.remote_installation_id IS NOT NULL
             AND r.remote_installation_id <> :origin_installation_id
             AND EXISTS (
               SELECT 1 FROM instalacoes_industriais origin_installation
               WHERE origin_installation.id = r.remote_installation_id
                 AND origin_installation.company_id = r.company_id
                 AND origin_installation.archived_at IS NULL
             ))
       )
       AND NOT EXISTS (
         SELECT 1 FROM carregamentos c
         WHERE c.company_id = r.company_id AND c.romaneio_id = r.id AND c.equipment_id = :equipment_id
       )
     ORDER BY r.id",
);
$reassignedManifestsStatement->execute([
    "company_id" => $companyId,
    "installation_id" => $installationId,
    "origin_installation_id" => $installationId,
    "equipment_id" => $equipmentId,
]);
$reassignedManifests = array_map(
    static fn (array $row): array => ["id" => (int) $row["id"], "number" => (string) $row["number"]],
    $reassignedManifestsStatement->fetchAll(),
);
$manifestsById = [];
$availableManifestTruckIds = [];
foreach ($availableManifestsStatement->fetchAll() as $row) {
    $manifestId = (int) $row["id"];
    $truckId = (int) $row["truck_id"];
    if (!isset($manifestsById[$manifestId])) {
        $manifestsById[$manifestId] = [
            "id" => $manifestId,
            "number" => $row["number"],
            "scheduled_date" => $row["scheduled_date"],
            "status" => $row["status"],
            "expedidor" => $row["expedidor"],
            "trucks" => [],
        ];
    }
    $manifestsById[$manifestId]["trucks"][] = [
        "id" => $truckId,
        "plate" => $row["plate"],
        "driver_name" => $row["driver_name"],
        "items" => [],
    ];
    $availableManifestTruckIds[$truckId] = ["manifest_id" => $manifestId, "truck_index" => count($manifestsById[$manifestId]["trucks"]) - 1];
}
$availableTruckIds = array_keys($availableManifestTruckIds);
if ($availableTruckIds !== []) {
    $placeholders = implode(",", array_fill(0, count($availableTruckIds), "?"));
    $availableItems = $pdo->prepare(
        "SELECT ri.romaneio_id, ri.truck_id, p.code, p.name, ri.planned_quantity
         FROM romaneio_itens ri
         JOIN produtos p ON p.id = ri.product_id
         WHERE ri.truck_id IN ({$placeholders})
            OR (ri.truck_id IS NULL AND ri.romaneio_id IN (
                SELECT t.romaneio_id FROM romaneio_caminhoes t WHERE t.id IN ({$placeholders})
            ))
         ORDER BY ri.romaneio_id, ri.truck_id, ri.id",
    );
    $availableItems->execute([...$availableTruckIds, ...$availableTruckIds]);
    foreach ($availableItems->fetchAll() as $item) {
        $manifestId = (int) $item["romaneio_id"];
        $truckId = $item["truck_id"] === null ? null : (int) $item["truck_id"];
        $targetTrucks = $truckId === null
            ? array_filter($availableManifestTruckIds, static fn (array $truckRef): bool => $truckRef["manifest_id"] === $manifestId)
            : (isset($availableManifestTruckIds[$truckId]) ? [$truckId => $availableManifestTruckIds[$truckId]] : []);
        foreach ($targetTrucks as $truckRef) {
            $manifestsById[$truckRef["manifest_id"]]["trucks"][$truckRef["truck_index"]]["items"][] = [
                "code" => $item["code"],
                "name" => $item["name"],
                "planned_quantity" => (int) $item["planned_quantity"],
            ];
        }
    }
}
$availableManifests = array_values($manifestsById);
$loadingIds = array_map(static fn (array $row): int => (int) $row["id"], $carregamentos);
foreach ($carregamentos as &$loading) {
    $loading["id"] = (int) $loading["id"];
    $loading["equipment_id"] = $loading["equipment_id"] === null ? null : (int) $loading["equipment_id"];
    $loading["romaneio_id"] = (int) $loading["romaneio_id"];
    $loading["truck_id"] = (int) $loading["truck_id"];
    $loading["items"] = [];
}
unset($loading);

if ($loadingIds !== []) {
    $placeholders = implode(",", array_fill(0, count($loadingIds), "?"));
    $items = $pdo->prepare(
        "SELECT c.id AS loading_id, p.code, p.name, SUM(ri.planned_quantity) AS planned_quantity
         FROM carregamentos c
         JOIN romaneio_itens ri ON ri.romaneio_id = c.romaneio_id
           AND (ri.truck_id = c.truck_id OR ri.truck_id IS NULL)
         JOIN produtos p ON p.id = ri.product_id
         WHERE c.id IN ({$placeholders})
         GROUP BY c.id, p.code, p.name
         ORDER BY c.id, p.code",
    );
    $items->execute($loadingIds);
    $itemsByLoading = [];
    foreach ($items->fetchAll() as $item) {
        $itemsByLoading[(int) $item["loading_id"]][] = [
            "code" => $item["code"],
            "name" => $item["name"],
            "planned_quantity" => (int) $item["planned_quantity"],
        ];
    }
    foreach ($carregamentos as &$loading) {
        $loading["items"] = $itemsByLoading[(int) $loading["id"]] ?? [];
    }
    unset($loading);
}

$productStatement = $pdo->prepare(
    "SELECT p.id, p.code, p.name, p.category, p.active, cp.barcode
     FROM produtos p
     LEFT JOIN codigos_produtos cp
       ON cp.product_id = p.id AND cp.company_id = p.company_id
     WHERE p.company_id = :company_id
     ORDER BY p.id, cp.id",
);
$productStatement->execute(["company_id" => $companyId]);
$productsById = [];
foreach ($productStatement->fetchAll() as $productRow) {
    $productId = (int) $productRow["id"];
    if (!isset($productsById[$productId])) {
        $productsById[$productId] = [
            "id" => $productId,
            "code" => $productRow["code"],
            "name" => $productRow["name"],
            "category" => $productRow["category"],
            "active" => (int) $productRow["active"],
            "barcodes" => [],
        ];
    }
    $barcode = trim((string) ($productRow["barcode"] ?? ""));
    if ($barcode !== "") {
        $productsById[$productId]["barcodes"][] = $barcode;
    }
}
// [produtos] Produto em romaneio ativo de qualquer Dala: o PC recusa a
// exclusão como o Central, mesmo sem ter o romaneio da outra Dala.
// Campo opcional: o PC antigo o ignora.
// Só os romaneios não encerrados e os com carregamento ativo (UNION), sem
// varrer o histórico inteiro de romaneios a cada pull de cada PC.
$activeManifestProductsStatement = $pdo->prepare(
    "SELECT ri.product_id
     FROM romaneios r
     JOIN romaneio_itens ri ON ri.romaneio_id = r.id AND ri.company_id = r.company_id
     WHERE r.company_id = :company_id_romaneio AND r.status NOT IN ('FINALIZADO', 'CANCELADO')
     UNION
     SELECT ri.product_id
     FROM carregamentos c
     JOIN romaneio_itens ri ON ri.romaneio_id = c.romaneio_id AND ri.company_id = c.company_id
     WHERE c.company_id = :company_id_carregamento
       AND c.state IN ('PREPARANDO', 'CARREGANDO', 'PAUSADO', 'FINALIZANDO', 'EMERGENCIA')",
);
$activeManifestProductsStatement->execute([
    "company_id_romaneio" => $companyId,
    "company_id_carregamento" => $companyId,
]);
foreach ($productsById as $productId => $product) {
    $productsById[$productId]["em_romaneio_ativo"] = false;
}
foreach ($activeManifestProductsStatement->fetchAll(PDO::FETCH_COLUMN) as $activeProductId) {
    if (isset($productsById[(int) $activeProductId])) {
        $productsById[(int) $activeProductId]["em_romaneio_ativo"] = true;
    }
}
$produtos = array_values($productsById);

$commandStatement = $pdo->prepare(
    "SELECT r.id, r.remote_command_id, r.equipment_id, r.carregamento_id, r.command,
            r.status, r.requested_at, r.claimed_at, r.completed_at, r.response_message,
            c.remote_carregamento_id, e.equipment_code
     FROM solicitacoes_comandos_clp r
     JOIN carregamentos c ON c.id = r.carregamento_id
     JOIN equipamentos e ON e.id = r.equipment_id
     WHERE r.company_id = :company_id AND r.equipment_id = :equipment_id
       AND r.status IN ('PENDENTE','PROCESSANDO')
     ORDER BY r.id",
);
$commandStatement->execute(["company_id" => $companyId, "equipment_id" => $equipmentId]);

// Dalas/PCs: ações e gatilhos da Dala vinculada, com a revisão do Central.
// Campo novo e opcional: PC antigo ignora, PC novo tolera Central sem ele.
$dalaActions = (new App\Persistencia\RepositorioConfiguracaoAcoesDala($pdo))
    ->paraInstantaneo($companyId, $equipmentId);

// [filas-logs] Até qual log de erro deste PC o Central já guardou. Campo
// opcional: sem ele (Central antigo) o PC não envia logs.
$errorLogCursor = (new App\Persistencia\RepositorioLogsErrosPcIndustrial($pdo))->cursor($companyId, $installationId);
// [/filas-logs]

responder_json([
    "data" => [
        "empresa" => [
            "id" => $companyId,
            "name" => $company["name"],
            "login_domain" => $company["login_domain"],
            "license_status" => $company["license_status"],
            "license_reason" => $company["license_reason"],
        ],
        "instalacao" => [
            "id" => $installationId,
            "name" => $company["installation_name"],
            "equipment_id" => $equipmentId,
        ],
        "equipamentos" => $equipamentos,
        "produtos" => $produtos,
        "romaneios_disponiveis" => $availableManifests,
        "romaneios_cancelados" => $cancelledManifests,
        "romaneios_finalizados" => $finishedManifests,
        "romaneios_reatribuidos" => $reassignedManifests,
        "carregamentos_ativos" => $carregamentos,
        "comandos" => $commandStatement->fetchAll(),
        "acoes_dala" => $dalaActions,
        // Usuários: logins da empresa (criação, desativação, perfil, senha e
        // auth_version) chegam a todas as Dalas sem esperar novo login.
        "usuarios" => (new App\Persistencia\RepositorioUsuariosSincronizacao($pdo))->listarParaInstantaneo($companyId),
        // relatorios-config: o Central é a fonte das configurações da empresa.
        "configuracoes_empresa" => (new App\Persistencia\RepositorioConfiguracoesEmpresaSincronizadas($pdo))
            ->paraInstantaneo($companyId),
        // Frente operacional: anuncia que este Central grava ocorrências e
        // retornos do PC. Só então o PC reenvia o histórico já entregue.
        "capacidades" => ["ocorrencias_retornos"],
        "sync_cursor" => $syncCursorValue,
        ...($errorLogCursor === null ? [] : ["error_log_cursor" => $errorLogCursor]),
        "sent_at" => date("c"),
    ],
]);
