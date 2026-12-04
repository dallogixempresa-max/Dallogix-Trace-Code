<?php

declare(strict_types=1);

require_once __DIR__ . "/../../configuracao/bootstrap.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioConfirmacaoFilaCentral.php";
require_once __DIR__ . "/../../src/Aplicacao/PainelTecnicoCentral.php";

use App\Aplicacao\PainelTecnicoCentral;

exigir_metodo_http(["GET"]);
// Mesmo público da tela (Painel técnico): Master e administrador da empresa.
$user = exigir_perfil(["ADMIN_DALLOGIX", "ADMIN_EMPRESA"]);
$pdo = obter_conexao_banco();
$companyId = $user["role"] === "ADMIN_DALLOGIX" ? null : (int) $user["company_id"];

$companyWhere = $companyId === null ? "" : " WHERE company_id = :company_id";
$companyParams = $companyId === null ? [] : ["company_id" => $companyId];

$queue = $pdo->prepare(
    "SELECT COUNT(*) AS total,
            SUM(status = 'PENDENTE') AS pending,
            SUM(status = 'PROCESSANDO') AS processing,
            SUM(status = 'ERRO') AS errors,
            MIN(CASE WHEN status IN ('PENDENTE', 'PROCESSANDO', 'ERRO') THEN created_at END) AS oldest_at
     FROM fila_sincronizacao{$companyWhere}",
);
$queue->execute($companyParams);
$queueRow = $queue->fetch() ?: [];

$deviceWhere = $companyId === null ? "" : " AND d.company_id = :company_id";
$devices = $pdo->prepare(
    "SELECT d.device_type, COUNT(*) AS total,
            SUM(d.active = 1) AS active,
            MAX(d.last_seen_at) AS last_seen_at,
            SUM(d.active = 1 AND (d.last_seen_at IS NULL OR d.last_seen_at < DATE_SUB(NOW(), INTERVAL 30 SECOND))) AS stale
     FROM dispositivos d
     WHERE 1 = 1{$deviceWhere}
     GROUP BY d.device_type
     ORDER BY d.device_type",
);
$devices->execute($companyParams);
$deviceRows = $devices->fetchAll();
$centralInstallation = !trace_e_instalacao_local();
$deviceSignalLimit = limite_sinal_monitoramento_segundos(
    max(limite_sinal_clp_segundos(), limite_sinal_scanner_segundos()),
);
if ($centralInstallation) {
    // No Central a tabela dispositivos fica vazia: o estado de CLP, leitor e
    // sensor de cada Dala chega pelo heartbeat dos PCs em status_dispositivos.
    $centralDeviceWhere = $companyId === null ? "" : " WHERE e.company_id = :company_id";
    $centralDevices = $pdo->prepare(
        "SELECT e.id AS equipment_id, e.name AS equipment_name, e.equipment_code,
                s.device_type, s.status, s.last_seen_at,
                CASE WHEN s.last_seen_at IS NULL THEN NULL
                     ELSE TIMESTAMPDIFF(SECOND, s.last_seen_at, NOW(3)) END AS age_seconds
         FROM status_dispositivos s
         JOIN equipamentos e ON e.id = s.equipment_id{$centralDeviceWhere}
         ORDER BY e.equipment_code, e.id, s.device_type LIMIT 500",
    );
    $centralDevices->execute($companyParams);
    $deviceRows = PainelTecnicoCentral::dispositivosPorDala($centralDevices->fetchAll(), $deviceSignalLimit);
}

$equipmentWhere = $companyId === null ? "" : " WHERE e.company_id = :company_id";
$commands = $pdo->prepare(
    "SELECT c.id, c.command, c.status, c.requested_at, c.completed_at, c.response_message,
            c.equipment_id, e.name AS equipment_name, e.equipment_code
     FROM solicitacoes_comandos_clp c
     JOIN equipamentos e ON e.id = c.equipment_id{$equipmentWhere}
     ORDER BY c.id DESC LIMIT 10",
);
$commands->execute($companyParams);
$commandRows = $commands->fetchAll();
if ($centralInstallation && $companyId !== null) {
    // Comandos dados no PC (caminho normal da operação) chegam ao Central só
    // como eventos COMANDO_CLP_* em logs_auditoria; entram no resumo junto
    // com os comandos que nasceram no Central. Só no escopo de uma empresa e
    // numa janela de 7 dias (índice company_id, created_at): no escopo Master
    // a consulta varreria logs_auditoria inteira.
    $equipmentList = $pdo->prepare(
        "SELECT e.id, e.company_id, e.name, e.equipment_code FROM equipamentos e WHERE e.company_id = :company_id",
    );
    $equipmentList->execute($companyParams);
    $equipmentsById = [];
    foreach ($equipmentList->fetchAll() as $equipment) {
        $equipmentsById[(int) $equipment["id"]] = $equipment;
    }
    $commandRows = PainelTecnicoCentral::mesclarComandos(
        $commandRows,
        PainelTecnicoCentral::carregarComandosDosPcs($pdo, $companyId, $equipmentsById, 30, 7),
        10,
    );
}

$errorWhere = $companyId === null ? "1=1" : "l.company_id = :company_id";
$errors = $pdo->prepare(
    "SELECT l.id, l.origem, l.mensagem, l.criado_em
     FROM logs_erros l WHERE {$errorWhere}
     ORDER BY l.id DESC LIMIT 10",
);
$errors->execute($companyParams);

$installation = null;
if ($companyId !== null) {
    $installationQuery = $pdo->prepare(
        "SELECT last_remote_sync_at, last_remote_sync_error
         FROM instalacoes_locais WHERE id = 1 AND company_id = :company_id LIMIT 1",
    );
    $installationQuery->execute(["company_id" => $companyId]);
    $installation = $installationQuery->fetch() ?: null;
}

// Lista única de PCs do Central: status, disco, versão e fila (sync_queue do
// heartbeat) por PC/Dala. Alimenta o cartão de disco e a fila de cada PC.
$industrialPcSummary = null;
if ($companyId !== null && !trace_e_instalacao_local()) {
    // Status, disco e versão por PC/Dala (instalacoes_industriais). A tabela
    // legada status_pc_industrial tem uma linha por empresa e é sobrescrita
    // pelo heartbeat de qualquer PC; não serve com 2 ou mais Dalas.
    $pcSignalLimitSeconds = max(5, min(300, (int) (getenv("HEALTH_DEVICE_STALE_SECONDS") ?: 30)));
    $industrialPcsQuery = $pdo->prepare(
        "SELECT p.id, p.name, p.equipment_id, e.name AS equipment_name, e.equipment_code,
                p.status, p.last_seen_at, p.details,
                CASE WHEN p.last_seen_at IS NULL THEN NULL
                     ELSE TIMESTAMPDIFF(SECOND, p.last_seen_at, NOW(3)) END AS age_seconds
         FROM instalacoes_industriais p
         LEFT JOIN equipamentos e ON e.id = p.equipment_id AND e.company_id = p.company_id
         WHERE p.company_id = :company_id AND p.sync_token_hash IS NOT NULL AND p.archived_at IS NULL
         ORDER BY e.equipment_code, p.id",
    );
    $industrialPcsQuery->execute(["company_id" => $companyId]);
    $industrialPcSummary = PainelTecnicoCentral::resumirPcs($industrialPcsQuery->fetchAll(), $pcSignalLimitSeconds);
}

// [filas-logs] Situação de cada PC/Dala da empresa no Central: fila
// Central→PC ainda não confirmada por ele e o resumo da fila do próprio PC
// (pendentes, erros, fila morta, último erro) recebido no heartbeat.
$industrialInstallations = [];
if ($companyId !== null && !trace_e_instalacao_local()) {
    try {
        $industrialInstallations = (new App\Persistencia\RepositorioConfirmacaoFilaCentral($pdo))
            ->pendenciasPorInstalacao($companyId);
    } catch (Throwable $exception) {
        $industrialInstallations = [];
    }
}
// [/filas-logs]

// --- relatorios-config: fila de sincronização e fila morta no Painel técnico ---
$queueRecent = [];
$deadLetter = [];
$industrialPcs = $industrialPcSummary["pcs"] ?? [];
if ($companyId !== null) {
    $queueRecentQuery = $pdo->prepare(
        "SELECT id, aggregate_type, aggregate_id, status, attempts, last_error, available_at, created_at
         FROM fila_sincronizacao
         WHERE company_id = :company_id AND status IN ('PENDENTE', 'PROCESSANDO', 'ERRO')
         ORDER BY id ASC LIMIT 20",
    );
    $queueRecentQuery->execute(["company_id" => $companyId]);
    $queueRecent = $queueRecentQuery->fetchAll();
    try {
        $deadLetterQuery = $pdo->prepare(
            "SELECT id, original_event_id, event_uuid, event_type, aggregate_id, last_error,
                    failed_attempts, moved_at
             FROM sync_dead_letter_queue
             WHERE company_id = :company_id AND resolved_at IS NULL
             ORDER BY moved_at DESC, id DESC LIMIT 100",
        );
        $deadLetterQuery->execute(["company_id" => $companyId]);
        $deadLetter = $deadLetterQuery->fetchAll();
    } catch (Throwable $exception) {
        $deadLetter = [];
    }
    // No Central, a fila local é Central→PC; a fila PC→Central de cada Dala
    // chega no heartbeat do PC e já vem em $industrialPcs (resumirPcs).
}
// --- fim relatorios-config ---

$storagePath = dirname(__DIR__, 3) . "/armazenamento";
$diskFree = is_dir($storagePath) ? disk_free_space($storagePath) : false;
$diskTotal = is_dir($storagePath) ? disk_total_space($storagePath) : false;
$diskFreePercent = is_numeric($diskFree) && is_numeric($diskTotal) && (float) $diskTotal > 0
    ? round(((float) $diskFree / (float) $diskTotal) * 100, 2)
    : null;
$diskFreeBytes = is_numeric($diskFree) ? (int) $diskFree : null;
$diskTotalBytes = is_numeric($diskTotal) ? (int) $diskTotal : null;
$diskUsedBytes = $diskFreeBytes !== null && $diskTotalBytes !== null
    ? max(0, $diskTotalBytes - $diskFreeBytes)
    : null;
$localInstallation = trace_e_instalacao_local();
$companyUsesRemotePc = $companyId !== null && !$localInstallation;
$disk = [
    "scope" => $localInstallation || $companyUsesRemotePc ? "pc_industrial" : "servidor_central",
    "free_bytes" => $companyUsesRemotePc ? null : $diskFreeBytes,
    "total_bytes" => $companyUsesRemotePc ? null : $diskTotalBytes,
    "used_bytes" => $companyUsesRemotePc ? null : $diskUsedBytes,
    "free_percent" => $companyUsesRemotePc ? null : $diskFreePercent,
    "online" => !$companyUsesRemotePc,
    "last_seen_at" => null,
];
if ($industrialPcSummary !== null) {
    // O cartão de disco mostra o pior caso (menor espaço livre) entre os PCs;
    // a lista industrial_pcs traz cada PC/Dala separadamente.
    $worstDisk = $industrialPcSummary["disk"] ?? null;
    $disk = [
        "scope" => "pc_industrial",
        "free_bytes" => $worstDisk["free_bytes"] ?? null,
        "total_bytes" => $worstDisk["total_bytes"] ?? null,
        "used_bytes" => $worstDisk["used_bytes"] ?? null,
        "free_percent" => $worstDisk["free_percent"] ?? null,
        "online" => $industrialPcSummary["online"],
        "status" => $industrialPcSummary["status"],
        "last_seen_at" => $industrialPcSummary["last_seen_at"],
        "equipment_name" => $worstDisk["equipment_name"] ?? null,
        "pc_count" => count($industrialPcSummary["pcs"]),
    ];
}

json_response([
    "data" => [
        "release" => metadados_release(),
        "database" => ["status" => "ok"],
        "queue" => [
            "total" => (int) ($queueRow["total"] ?? 0),
            "pending" => (int) ($queueRow["pending"] ?? 0),
            "processing" => (int) ($queueRow["processing"] ?? 0),
            "errors" => (int) ($queueRow["errors"] ?? 0),
            "oldest_at" => $queueRow["oldest_at"] ?? null,
        ],
        "devices" => $deviceRows,
        "commands" => $commandRows,
        "errors" => $errors->fetchAll(),
        "installation" => $installation,
        // [filas-logs] A tela de logs distingue log do próprio PC de log do Central.
        "installation_mode" => $localInstallation ? "local" : "central",
        "industrial_installations" => $industrialInstallations,
        "queue_recent" => $queueRecent,
        "dead_letter" => $deadLetter,
        "industrial_pcs" => $industrialPcs,
        "disk" => $disk,
        "checked_at" => date("c"),
    ],
]);
