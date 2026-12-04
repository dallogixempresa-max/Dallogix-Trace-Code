<?php
declare(strict_types=1);

define("TRACE_SKIP_SESSION", true);

require_once __DIR__ . "/../configuracao/bootstrap.php";
require_once __DIR__ . "/../../scripts/image_storage_path.php";
require_once __DIR__ . "/operacoes/temporizacao_leitor.php";
require_once __DIR__ . "/operacoes/vinculo_leitor.php";
require_once __DIR__ . "/operacoes/janela_foto_keyence.php";

exigir_metodo_http(["POST"]);
$device = require_device_token(["SCANNER"]);
$isMultipart = str_starts_with(strtolower((string) ($_SERVER["CONTENT_TYPE"] ?? "")), "multipart/form-data");
$payload = $isMultipart ? $_POST : request_json();
$action = strtoupper(trim((string) ($payload["action"] ?? "")));
$pdo = db();

if ($action === "ARCHIVE_RECOVERY_TASKS") {
    $pending = $pdo->prepare(
        "SELECT r.id, r.sensor_event_id, c.id AS carregamento_id
         FROM solicitacoes_imagens_evidencia r
         JOIN carregamentos c ON c.id = r.carregamento_id AND c.equipment_id = r.equipment_id
         JOIN romaneios rm ON rm.id = c.romaneio_id AND rm.company_id = c.company_id
         WHERE r.equipment_id = ? AND c.company_id = ? AND r.reason = 'SEM_LEITURA'
           AND r.status IN ('PENDENTE', 'ERRO') AND r.archive_checked_at IS NULL
           AND c.state = 'FINALIZADO' AND c.finished_at < DATE_SUB(NOW(3), INTERVAL 2 SECOND)
           AND rm.status = 'FINALIZADO'
         ORDER BY r.id DESC LIMIT 25",
    );
    $pending->execute([(int) $device["equipment_id"], (int) $device["company_id"]]);
    $windows = [];
    $tasks = [];
    foreach ($pending->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $loadingId = (int) $row["carregamento_id"];
        $windows[$loadingId] ??= trace_janelas_recuperacao_keyence($pdo, $device, $loadingId);
        $eventId = (int) $row["sensor_event_id"];
        $tasks[] = [
            "id" => (int) $row["id"],
            "sensor_event_id" => $eventId,
            "window" => $windows[$loadingId][$eventId] ?? null,
        ];
    }
    json_response(["data" => $tasks]);
}

if ($action === "ARCHIVE_RECOVERY_CHECKED") {
    $ids = $payload["request_ids"] ?? null;
    if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > 25
        || array_filter($ids, static fn($id): bool => !is_int($id) || $id < 1) !== []) {
        json_response(["error" => "Informe as solicitações de evidência conferidas."], 422);
    }
    $placeholders = implode(",", array_fill(0, count($ids), "?"));
    $checked = $pdo->prepare(
        "UPDATE solicitacoes_imagens_evidencia r
         JOIN carregamentos c ON c.id = r.carregamento_id AND c.equipment_id = r.equipment_id
         JOIN romaneios rm ON rm.id = c.romaneio_id AND rm.company_id = c.company_id
         SET r.archive_checked_at = NOW(3)
         WHERE r.equipment_id = ? AND c.company_id = ? AND c.state = 'FINALIZADO' AND rm.status = 'FINALIZADO'
           AND r.reason = 'SEM_LEITURA' AND r.archive_checked_at IS NULL AND r.id IN ({$placeholders})",
    );
    $checked->execute([(int) $device["equipment_id"], (int) $device["company_id"], ...$ids]);
    json_response(["data" => ["checked" => $checked->rowCount()]]);
}

if ($action === "STATUS") {
    try {
        $scannerObservedAtMs = trace_scanner_observed_at_ms($payload["scanner_received_at_epoch_ms"] ?? null);
    } catch (InvalidArgumentException $exception) {
        json_response(["error" => $exception->getMessage()], 422);
    }
    $active = $pdo->prepare(
        "SELECT c.id FROM carregamentos c
         WHERE equipment_id = :equipment_id AND company_id = :company_id
           AND (state IN ('CARREGANDO', 'FINALIZANDO', 'PAUSADO')
             OR (state = 'FINALIZADO' AND EXISTS (
               SELECT 1 FROM eventos_sensor pending_event
               WHERE pending_event.carregamento_id = c.id
                 AND NOT EXISTS (SELECT 1 FROM leituras resolved WHERE resolved.sensor_event_id = pending_event.id)
             )))
           AND EXISTS (SELECT 1 FROM romaneios rm WHERE rm.id = c.romaneio_id AND rm.status <> 'CANCELADO')
         ORDER BY CASE WHEN state = 'FINALIZADO' THEN 0 ELSE 1 END,
                  CASE WHEN state = 'FINALIZADO' THEN c.id END ASC, c.id DESC LIMIT 1",
    );
    $active->execute([
        "equipment_id" => $device["equipment_id"],
        "company_id" => $device["company_id"],
    ]);
    $loadingId = (int) ($active->fetchColumn() ?: 0);
    $pendingSensorEventIds = [];
    // Modo "leitor" (PDV): o resultado do leitor é a saca e não espera pulso
    // M2052; o worker envia direto, sem passagem (leituras.php cria a passagem).
    $readerCounts = trace_scanner_link_mode() === "leitor";
    if ($loadingId > 0 && !$readerCounts) {
        $match = trace_scanner_event_match(
            $pdo,
            $loadingId,
            (int) $device["equipment_id"],
            $scannerObservedAtMs,
        );
        if ($match["best"] !== null) {
            $pendingSensorEventIds = [$match["best"]["sensor_event_id"]];
        }
    }
    json_response(["data" => [
        "equipment_id" => $device["equipment_id"],
        "active_loading_id" => $loadingId ?: null,
        "pending_sensor_event_id" => $pendingSensorEventIds[0] ?? null,
        "pending_sensor_event_ids" => $pendingSensorEventIds,
        "reader_counts" => $readerCounts,
    ]]);
}

/** Atraso máximo entre a passagem da saca e a foto de falha do leitor. */
const TRACE_FAILURE_PHOTO_MAX_DELAY_MS = 10000;

/**
 * Modo "leitor" (PDV): a passagem é registrada quando chega o ERROR do leitor,
 * e a foto de falha sai no mesmo disparo. O relógio do Keyence (horário do
 * arquivo) pode ficar alguns milissegundos antes do horário da passagem; sem
 * folga a foto era recusada (carregamento 184, 04/12/2026: foto 16 ms antes).
 * As sacas vêm com segundos de intervalo, então 500 ms não alcança a saca
 * anterior. Nos outros modos a regra continua estrita (0).
 */
const TRACE_FAILURE_PHOTO_BEFORE_PASSAGE_PDV_MS = 500;

function trace_failure_photo_before_passage_ms(): int
{
    return trace_scanner_link_mode() === "leitor" ? TRACE_FAILURE_PHOTO_BEFORE_PASSAGE_PDV_MS : 0;
}

$proximaPassagem = "(SELECT MIN(next_event.event_at_epoch_ms)
    FROM eventos_sensor next_event
    WHERE next_event.carregamento_id = s.carregamento_id
      AND next_event.equipment_id = s.equipment_id
      AND next_event.event_at_epoch_ms >= s.event_at_epoch_ms
      AND next_event.id <> s.id)";

if ($action === "PENDING_IMAGES") {
    $afterId = filter_var($payload["after_request_id"] ?? 0, FILTER_VALIDATE_INT);
    if ($afterId === false || $afterId < 0) {
        json_response(["error" => "Cursor de solicitações inválido."], 422);
    }
    expirar_solicitacoes_imagem_keyence($pdo, (int) $device["equipment_id"]);
    $statement = $pdo->prepare(
        "SELECT r.id, r.sensor_event_id, r.status, r.reason, r.image_sha256,
                (SELECT COUNT(*) FROM leituras lt
                   JOIN logs_auditoria a ON a.company_id = c.company_id AND a.entity_type = 'leitura'
                    AND a.entity_id = lt.id AND a.action = 'LEITURA_REGISTRADA'
                  WHERE lt.sensor_event_id = r.sensor_event_id
                    AND JSON_UNQUOTE(JSON_EXTRACT(a.metadata, '$.source')) = 'sensor_timeout') > 0 AS closed_by_timeout,
                CAST(ROUND(UNIX_TIMESTAMP(r.requested_at) * 1000) AS UNSIGNED) AS requested_at_epoch_ms,
                s.event_at_epoch_ms, s.device_detected_at,
                {$proximaPassagem} AS next_event_at_epoch_ms,
                CAST(ROUND(UNIX_TIMESTAMP(s.detected_at) * 1000) AS UNSIGNED) AS server_detected_at_epoch_ms
         FROM solicitacoes_imagens_evidencia r
         JOIN carregamentos c ON c.id = r.carregamento_id
         JOIN eventos_sensor s ON s.id = r.sensor_event_id AND s.carregamento_id = r.carregamento_id
         WHERE r.equipment_id = :equipment_id AND c.company_id = :company_id
           AND r.id > :after_request_id
           AND r.reason IN ('SEM_LEITURA', 'PRODUTO_INCORRETO', 'EXCESSO')
           AND r.status IN ('PENDENTE', 'ERRO', 'CAPTURADA')
         ORDER BY r.id LIMIT 100",
    );
    $statement->execute([
        "after_request_id" => $afterId,
        "equipment_id" => $device["equipment_id"],
        "company_id" => $device["company_id"],
    ]);
    $travelMs = trace_scanner_timing()["travel_ms"];
    $photoBeforePassageMs = trace_failure_photo_before_passage_ms();
    $requests = array_map(static function (array $row) use ($travelMs, $photoBeforePassageMs): array {
        $sensorDetectedAtMs = $row["device_detected_at"] !== null
            ? trace_sql_datetime_to_epoch_ms((string) $row["device_detected_at"])
            : (int) $row["server_detected_at_epoch_ms"];
        $eventAtMs = (int) ($row["event_at_epoch_ms"] ?? 0);
        $nextAtMs = (int) ($row["next_event_at_epoch_ms"] ?? 0);
        $imageHash = strtolower((string) ($row["image_sha256"] ?? ""));
        return [
            "id" => (int) $row["id"],
            "sensor_event_id" => (int) $row["sensor_event_id"],
            "status" => $row["status"],
            "reason" => (string) $row["reason"],
            // SEM_LEITURA fechada só pelo prazo, sem ERROR do leitor: o leitor
            // não tirou foto dela, então ela não deve receber a foto de outra falha.
            "closed_by_timeout" => (int) ($row["closed_by_timeout"] ?? 0) === 1,
            "passage_at_epoch_ms" => $eventAtMs > 0 ? $eventAtMs : $sensorDetectedAtMs,
            "image_sha256" => preg_match('/^[a-f0-9]{64}$/', $imageHash) === 1 ? $imageHash : null,
            "requested_at_epoch_ms" => (int) $row["requested_at_epoch_ms"],
            "sensor_detected_at_epoch_ms" => $sensorDetectedAtMs,
            "image_expected_at_epoch_ms" => ($eventAtMs ?: $sensorDetectedAtMs) + $travelMs,
            // A foto de falha vale do disparo desta saca até o da seguinte. O
            // leitor é disparado na passagem, então o intervalo começa nela.
            "image_valid_from_epoch_ms" => $eventAtMs > 0 ? $eventAtMs : null,
            "image_valid_until_epoch_ms" => $nextAtMs > 0 ? $nextAtMs : null,
            // Quanto a foto de falha pode vir antes da passagem (só no modo PDV).
            "photo_before_passage_tolerance_ms" => $photoBeforePassageMs,
        ];
    }, $statement->fetchAll(PDO::FETCH_ASSOC));
    json_response([
        "data" => $requests,
        "meta" => ["next_after_id" => count($requests) === 100 ? $requests[99]["id"] : null],
    ]);
}

$archiveRecovery = $action === "ARCHIVE_RECOVERY_UPLOAD";
if ($action !== "UPLOAD_IMAGE" && !$archiveRecovery) {
    json_response(["error" => "Ação Keyence inválida."], 422);
}

$requestId = filter_var($payload["request_id"] ?? null, FILTER_VALIDATE_INT);
$sourceFileName = trim((string) ($payload["source_file_name"] ?? ""));
if ($sourceFileName !== "" && !preg_match('/^[A-Za-z0-9._-]{1,120}$/', $sourceFileName)) {
    json_response(["error" => "Nome da imagem de origem inválido."], 422);
}
$upload = $_FILES["file"] ?? null;
if (!$requestId || $requestId < 1 || !is_array($upload)
    || ($upload["error"] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
    || !is_string($upload["tmp_name"] ?? null) || !is_uploaded_file($upload["tmp_name"])) {
    json_response(["error" => "Envie request_id e uma imagem JPEG válida."], 422);
}
$bytes = filesize($upload["tmp_name"]);
if ($bytes === false || $bytes < 100 || $bytes > 10 * 1024 * 1024) {
    json_response(["error" => "Imagem vazia ou acima de 10 MiB."], 413);
}
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($upload["tmp_name"]);
$imageInfo = getimagesize($upload["tmp_name"]);
if ($mime !== "image/jpeg" || !is_array($imageInfo) || $imageInfo["mime"] !== "image/jpeg"
    || $imageInfo[0] < 1 || $imageInfo[1] < 1
    || (int) $imageInfo[0] * (int) $imageInfo[1] > 40000000) {
    json_response(["error" => "A evidência deve ser uma imagem JPEG válida de até 40 megapixels."], 422);
}
$jpeg = file_get_contents($upload["tmp_name"]);
if (!is_string($jpeg) || strlen($jpeg) !== $bytes) {
    json_response(["error" => "Não foi possível ler a imagem JPEG recebida."], 422);
}
$sha256 = hash("sha256", $jpeg);
$capturedAtInput = $payload["captured_at_epoch_ms"] ?? null;
$capturedAtEpochMs = $capturedAtInput === null || $capturedAtInput === ""
    ? null
    : filter_var($capturedAtInput, FILTER_VALIDATE_INT);
if ($capturedAtInput !== null && $capturedAtInput !== "" && $capturedAtEpochMs === false) {
    json_response(["error" => "Horário de captura inválido."], 422);
}
if ($capturedAtEpochMs !== null) {
    $nowEpochMs = (int) round(microtime(true) * 1000);
    if ($capturedAtEpochMs < 946684800000 || $capturedAtEpochMs > $nowEpochMs + 30000) {
        json_response(["error" => "Horário de captura fora da janela aceita."], 422);
    }
}
$capturedAtExpression = $capturedAtEpochMs === null
    ? "NOW(3)"
    : "FROM_UNIXTIME(:captured_at_epoch_ms / 1000.0)";

$pdo->beginTransaction();
$createdFile = false;
$storedPath = "";
$storageRoot = realpath(__DIR__ . "/../../armazenamento");
try {
    $requestStatement = $pdo->prepare(
        "SELECT r.id, r.sensor_event_id, r.carregamento_id, r.equipment_id, r.reason, r.status,
                r.image_sha256, c.company_id
         FROM solicitacoes_imagens_evidencia r
         JOIN carregamentos c ON c.id = r.carregamento_id
         WHERE r.id = :id AND r.equipment_id = :equipment_id AND c.company_id = :company_id
         LIMIT 1 FOR UPDATE",
    );
    $requestStatement->execute([
        "id" => (int) $requestId,
        "equipment_id" => $device["equipment_id"],
        "company_id" => $device["company_id"],
    ]);
    $capture = $requestStatement->fetch(PDO::FETCH_ASSOC);
    if (!$capture || !in_array($capture["reason"], ["SEM_LEITURA", "PRODUTO_INCORRETO", "EXCESSO"], true)) {
        $pdo->rollBack();
        json_response(["error" => "Solicitação de evidência não encontrada para esta Dala."], 404);
    }
    if (!$archiveRecovery && ($payload["capture_clock"] ?? null) === "KEYENCE_ARCHIVE") {
        $timing = $pdo->prepare(
            "SELECT s.event_at_epoch_ms, {$proximaPassagem} AS next_event_at_epoch_ms
             FROM eventos_sensor s
             WHERE s.id = ? AND s.carregamento_id = ? AND s.equipment_id = ?",
        );
        $timing->execute([(int) $capture["sensor_event_id"], (int) $capture["carregamento_id"], (int) $capture["equipment_id"]]);
        $passage = $timing->fetch(PDO::FETCH_ASSOC) ?: [];
        $from = (int) ($passage["event_at_epoch_ms"] ?? 0);
        if ($from > 0) {
            $from -= trace_failure_photo_before_passage_ms();
        }
        // A foto de falha é tirada quando a saca termina de passar, e com sacas
        // próximas isso acontece depois da passagem seguinte. Vale qualquer foto
        // tirada depois desta passagem, até TRACE_FAILURE_PHOTO_MAX_DELAY_MS; a
        // escolha da saca é feita pela ordem no worker.
        if ($capturedAtEpochMs === null || ($from > 0 && $capturedAtEpochMs < $from)
            || ($from > 0 && $capturedAtEpochMs > $from + TRACE_FAILURE_PHOTO_MAX_DELAY_MS)) {
            $pdo->rollBack();
            json_response(["error" => "A foto do arquivo Keyence está fora do intervalo desta passagem."], 409);
        }
    }
    if ($archiveRecovery) {
        $windows = trace_janelas_recuperacao_keyence($pdo, $device, (int) $capture["carregamento_id"]);
        $window = $windows[(int) $capture["sensor_event_id"]] ?? null;
        if ($capture["reason"] !== "SEM_LEITURA" || $window === null || $capturedAtEpochMs === null
            || $capturedAtEpochMs < $window["from_ms"] || $capturedAtEpochMs >= $window["until_ms"]) {
            $pdo->rollBack();
            json_response(["error" => "A foto não está no intervalo desta falha em romaneio encerrado."], 409);
        }
        if ($capture["status"] === "CAPTURADA") {
            $pdo->commit();
            json_response(["data" => ["request_id" => (int) $requestId, "duplicate" => true]]);
        }
        $existing = $pdo->prepare(
            "SELECT 1 FROM imagens i
             LEFT JOIN leituras l ON l.id = i.reading_id AND l.carregamento_id = i.carregamento_id
             WHERE i.company_id = ? AND i.equipment_id = ? AND (
                 (i.carregamento_id = ? AND i.reason = 'SEM_LEITURA'
                  AND (l.sensor_event_id = ? OR i.path LIKE CONCAT('%keyence-', ?, '-%')))
                 OR (i.path LIKE CONCAT('%-', ?, '.jpg')
                     AND (i.carregamento_id = ? OR i.captured_at = FROM_UNIXTIME(? / 1000.0)))
             ) LIMIT 1",
        );
        $existing->execute([
            (int) $capture["company_id"], (int) $capture["equipment_id"], (int) $capture["carregamento_id"],
            (int) $capture["sensor_event_id"], (int) $requestId, $sha256,
            (int) $capture["carregamento_id"], $capturedAtEpochMs,
        ]);
        if ($existing->fetchColumn() !== false) {
            $pdo->commit();
            json_response(["data" => ["request_id" => (int) $requestId, "duplicate" => true]]);
        }
    }
    $additionalCapture = $capture["status"] === "CAPTURADA";
    if (!$additionalCapture && !in_array($capture["status"], ["PENDENTE", "ERRO"], true)) {
        $pdo->rollBack();
        json_response(["error" => "A solicitação não está mais disponível para a imagem Keyence."], 409);
    }
    $readingResults = match ($capture["reason"]) {
        "PRODUTO_INCORRETO" => ["PRODUTO_INCORRETO"],
        "EXCESSO" => ["EXCESSO", "SEM_LEITURA"],
        default => ["SEM_LEITURA"],
    };
    $readingPlaceholders = implode(",", array_fill(0, count($readingResults), "?"));
    $readingStatement = $pdo->prepare(
        "SELECT id FROM leituras
         WHERE sensor_event_id = ? AND carregamento_id = ?
           AND company_id = ? AND result IN ({$readingPlaceholders})
         LIMIT 1",
    );
    $readingStatement->execute([
        (int) $capture["sensor_event_id"],
        (int) $capture["carregamento_id"],
        (int) $capture["company_id"],
        ...$readingResults,
    ]);
    $readingIdValue = $readingStatement->fetchColumn();
    $readingId = $readingIdValue === false ? null : (int) $readingIdValue;
    if ($readingId === null && $capture["reason"] !== "EXCESSO") {
        $pdo->rollBack();
        json_response(["error" => "A passagem sem leitura ainda não está registrada no Trace."], 409);
    }
    if ($storageRoot === false) {
        $pdo->rollBack();
        json_response(["error" => "Armazenamento de evidências indisponível."], 503);
    }
    $relativeFolder = "company_" . (int) $device["company_id"] . "/equipment_" . (int) $device["equipment_id"];
    $resolvedFolder = trace_prepare_image_storage_directory($storageRoot, $relativeFolder);
    if ($resolvedFolder === null) {
        $pdo->rollBack();
        json_response(["error" => "Não foi possível preparar a pasta de evidências."], 503);
    }
    $storedPath = $relativeFolder . "/keyence-" . (int) $requestId . "-" . $sha256 . ".jpg";
    $destination = trace_image_storage_path($storageRoot, $storedPath);
    if ($destination === null && is_link($resolvedFolder . DIRECTORY_SEPARATOR . basename($storedPath))) {
        $pdo->rollBack();
        json_response(["error" => "Nome de evidência já ocupado por um link simbólico."], 409);
    }
    if ($destination !== null) {
        if (hash_file("sha256", $destination) !== $sha256) {
            $pdo->rollBack();
            json_response(["error" => "Nome de evidência já ocupado por outro arquivo."], 409);
        }
    } else {
        $destination = $resolvedFolder . DIRECTORY_SEPARATOR . basename($storedPath);
        $temporary = $destination . ".tmp-" . bin2hex(random_bytes(8));
        if (file_put_contents($temporary, $jpeg, LOCK_EX) !== strlen($jpeg)
            || !chmod($temporary, 0600) || !rename($temporary, $destination)) {
            if (is_file($temporary) && !unlink($temporary)) {
                error_log("Keyence image upload could not remove its incomplete temporary file.");
            }
            $pdo->rollBack();
            json_response(["error" => "Falha ao guardar a imagem de evidência."], 503);
        }
        $createdFile = true;
    }
    if (trace_evidence_image_path(
        $storageRoot,
        (int) $device["company_id"],
        (int) $device["equipment_id"],
        (int) $requestId,
        $storedPath,
    ) === null) {
        throw new RuntimeException("A imagem Keyence não passou pela validação do arquivo persistido.");
    }

    $duplicateImage = $pdo->prepare(
        "SELECT id FROM imagens WHERE carregamento_id = :carregamento_id AND path = :path LIMIT 1",
    );
    $duplicateImage->execute([
        "carregamento_id" => $capture["carregamento_id"],
        "path" => $storedPath,
    ]);
    if ($duplicateImage->fetchColumn() !== false) {
        $pdo->commit();
        json_response(["data" => ["request_id" => (int) $requestId, "duplicate" => true]]);
    }

    $image = $pdo->prepare(
        "INSERT INTO imagens (company_id, carregamento_id, equipment_id, reading_id, path, reason, captured_at)
         VALUES (:company_id, :carregamento_id, :equipment_id, :reading_id, :path, :reason, {$capturedAtExpression})",
    );
    $imageParameters = [
        "company_id" => $device["company_id"],
        "carregamento_id" => $capture["carregamento_id"],
        "equipment_id" => $device["equipment_id"],
        "reading_id" => $readingId,
        "path" => $storedPath,
        "reason" => $capture["reason"],
    ];
    if ($capturedAtEpochMs !== null) {
        $imageParameters["captured_at_epoch_ms"] = $capturedAtEpochMs;
    }
    $image->execute($imageParameters);
    $imageId = (int) $pdo->lastInsertId();
    if (!$additionalCapture) {
        $complete = $pdo->prepare(
            "UPDATE solicitacoes_imagens_evidencia
             SET status = 'CAPTURADA', captured_at = {$capturedAtExpression}, image_sha256 = :image_sha256,
                 claimed_by_device_id = :device_id,
                 error_message = NULL, updated_at = NOW(3)
             WHERE id = :id AND status IN ('PENDENTE', 'ERRO')",
        );
        $completeParameters = [
            "device_id" => $device["id"],
            "id" => (int) $requestId,
            "image_sha256" => $sha256,
        ];
        if ($capturedAtEpochMs !== null) {
            $completeParameters["captured_at_epoch_ms"] = $capturedAtEpochMs;
        }
        $complete->execute($completeParameters);
        if ($complete->rowCount() !== 1) {
            throw new RuntimeException("A solicitação de evidência mudou durante o recebimento.");
        }
    }
    record_operational_event(
        $pdo,
        ["id" => null, "company_id" => (int) $device["company_id"]],
        "KEYENCE_IMAGEM_EVIDENCIA_RECEBIDA",
        "evidence_request",
        (int) $requestId,
        [
            "image_id" => $imageId,
            "sensor_event_id" => (int) $capture["sensor_event_id"],
            "carregamento_id" => (int) $capture["carregamento_id"],
            "equipment_id" => (int) $device["equipment_id"],
            "device_id" => (int) $device["id"],
            "source" => "KEYENCE_SR_X100W",
            "reason" => (string) $capture["reason"],
            ...($sourceFileName !== "" ? ["source_file_name" => $sourceFileName] : []),
            ...($archiveRecovery ? ["archive_recovery" => true] : []),
            "sha256" => $sha256,
            "bytes" => $bytes,
            ...($capturedAtEpochMs !== null ? ["captured_at_epoch_ms" => $capturedAtEpochMs] : []),
        ],
    );
    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($createdFile && $storageRoot !== false && $storedPath !== "") {
        if (trace_remove_image_storage_file($storageRoot, $storedPath) !== true) {
            error_log("Keyence image upload could not remove an unlinked evidence file after a database error.");
        }
    }
    if ($exception instanceof RuntimeException) {
        json_response(["error" => "Não foi possível concluir o vínculo da imagem com a falha de leitura."], 409);
    }
    throw $exception;
}

json_response(["data" => [
    "request_id" => (int) $requestId,
    "sensor_event_id" => (int) $capture["sensor_event_id"],
    "path" => $storedPath,
    "sha256" => $sha256,
    "bytes" => $bytes,
    "additional" => $additionalCapture,
]], 201);
