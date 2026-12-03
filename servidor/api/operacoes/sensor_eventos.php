<?php
declare(strict_types=1);

define("TRACE_SKIP_SESSION", true);

require_once __DIR__ . "/../../configuracao/bootstrap.php";
require_once __DIR__ . "/temporizacao_leitor.php";
require_once __DIR__ . "/vinculo_leitor.php";
require_once __DIR__ . "/meta_carregamento.php";
require_once __DIR__ . "/modo_leitor.php";
require_once __DIR__ . "/../../src/Aplicacao/ServicoComandoClp.php";
require_once __DIR__ . "/../../src/Aplicacao/ServicoPausasCarregamento.php";

use App\Aplicacao\ServicoComandoClp;
use App\Aplicacao\ServicoPausasCarregamento;

exigir_metodo_http(["POST"]);
$device = require_device_token(["CLP", "SENSOR"]);

$payload = request_json();
$action = strtoupper(trim((string) ($payload["action"] ?? "REGISTER_EVENT")));
if ($action === "FINALIZE_EXPIRED") {
    if ($device["device_type"] !== "CLP") {
        json_response(["error" => "Somente o gateway do CLP pode finalizar eventos sem leitura."], 403);
    }
    $timeoutMs = trace_scanner_timing()["no_read_deadline_ms"] + 3000;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // O mesmo lock do carregamento usado pela leitura do scanner serializa
        // a associação do código e o timeout, evitando dois resultados no saco.
        $loadingStatement = $pdo->prepare(
            "SELECT c.id, c.romaneio_id, c.truck_id FROM carregamentos c
             WHERE equipment_id = :equipment_id AND company_id = :company_id
               AND (state IN ('CARREGANDO', 'FINALIZANDO', 'PAUSADO')
             OR (state = 'FINALIZADO' AND EXISTS (
               SELECT 1 FROM eventos_sensor pending_event
               WHERE pending_event.carregamento_id = c.id
                 AND NOT EXISTS (SELECT 1 FROM leituras resolved WHERE resolved.sensor_event_id = pending_event.id)
             )))
           AND EXISTS (SELECT 1 FROM romaneios rm WHERE rm.id = c.romaneio_id AND rm.status <> 'CANCELADO')
             ORDER BY CASE WHEN state = 'FINALIZADO' THEN 0 ELSE 1 END,
                  CASE WHEN state = 'FINALIZADO' THEN c.id END ASC, c.id DESC LIMIT 1 FOR UPDATE",
        );
        $loadingStatement->execute([
            "equipment_id" => $device["equipment_id"],
            "company_id" => $device["company_id"],
        ]);
        $loading = $loadingStatement->fetch(PDO::FETCH_ASSOC);
        if ($loading === false) {
            $pdo->commit();
            json_response(["data" => ["finalized" => 0, "reason" => "no_active_loading"]]);
        }
        $loadingId = (int) $loading["id"];

        $plannedStatement = $pdo->prepare(
            "SELECT COALESCE(SUM(ri.planned_quantity), 0)
             FROM romaneio_itens ri
             WHERE ri.romaneio_id = :romaneio_id
               AND (ri.truck_id = :truck_id OR ri.truck_id IS NULL)",
        );
        $plannedStatement->execute([
            "romaneio_id" => (int) $loading["romaneio_id"],
            "truck_id" => $loading["truck_id"],
        ]);
        $plannedQuantity = (int) $plannedStatement->fetchColumn();

        $deviceDeadlineMs = (int) round(microtime(true) * 1000) - $timeoutMs;
        $timeoutMicroseconds = $timeoutMs * 1000;
        $events = $pdo->prepare(
            "SELECT s.id, s.event_at_epoch_ms, s.device_detected_at, s.conta_na_meta,
                    CAST(ROUND(UNIX_TIMESTAMP(s.detected_at) * 1000) AS UNSIGNED) AS server_detected_at_epoch_ms
             FROM eventos_sensor s
             WHERE s.carregamento_id = :loading_id
               AND s.equipment_id = :equipment_id
               AND (
                 (s.device_detected_at IS NOT NULL AND s.device_detected_at <= :device_deadline)
                 OR (s.device_detected_at IS NULL
                   AND s.detected_at <= DATE_SUB(NOW(3), INTERVAL {$timeoutMicroseconds} MICROSECOND))
               )
               AND NOT EXISTS (SELECT 1 FROM leituras l WHERE l.sensor_event_id = s.id)
            ORDER BY s.event_at_epoch_ms, s.id ASC LIMIT 20 FOR UPDATE SKIP LOCKED",
        );
        $events->execute([
            "loading_id" => (int) $loadingId,
            "equipment_id" => $device["equipment_id"],
            "device_deadline" => trace_epoch_ms_to_sql_datetime($deviceDeadlineMs),
        ]);

        $finalized = [];
        foreach ($events->fetchAll(PDO::FETCH_ASSOC) as $pendingSensorEvent) {
            $sensorEventId = (int) $pendingSensorEvent["id"];
            // Modo leitura_antes_do_pulso: o pulso só conta quando fecha um
            // resultado do leitor (código ou ERROR) que chegou antes dele. Pulso
            // que ninguém reclamou é "pulso extra" do CLP: fica registrado para
            // auditoria, não conta na meta, não vira falha e não pede foto.
            // Modo "leitor": o pulso nem entra em eventos_sensor (vai para
            // pulsos_conferencia) e a passagem do leitor já nasce com a leitura.
            // Aqui só chega passagem gravada antes da troca de modo: mesmo
            // tratamento, sem contar, sem falha e sem foto.
            if (in_array(trace_scanner_link_mode(), ["leitura_antes_do_pulso", "leitor"], true)) {
                $pdo->prepare(
                    "UPDATE eventos_sensor SET conta_na_meta_origem = 0, conta_na_meta = 0
                     WHERE id = :sensor_event_id AND carregamento_id = :loading_id",
                )->execute(["sensor_event_id" => $sensorEventId, "loading_id" => (int) $loadingId]);
                $pdo->prepare(
                    "INSERT INTO leituras
                     (company_id, carregamento_id, sensor_event_id, product_id, barcode, attempt_number, result, conta_na_meta, read_at)
                     VALUES (:company_id, :loading_id, :sensor_event_id, NULL, NULL, 1, 'SEM_LEITURA', 0, NOW(3))",
                )->execute([
                    "company_id" => $device["company_id"],
                    "loading_id" => (int) $loadingId,
                    "sensor_event_id" => $sensorEventId,
                ]);
                $extraReadingId = (int) $pdo->lastInsertId();
                // Auditoria local; o Central recebe o evento da fila logo abaixo.
                $pdo->prepare(
                    "INSERT INTO logs_auditoria (event_uuid, company_id, user_id, action, entity_type, entity_id, metadata)
                     VALUES (:event_uuid, :company_id, NULL, 'PULSO_EXTRA_IGNORADO', 'leitura', :entity_id, :metadata)",
                )->execute([
                    "event_uuid" => trace_uuid_v4(),
                    "company_id" => (int) $device["company_id"],
                    "entity_id" => $extraReadingId,
                    "metadata" => json_encode(
                        ["sensor_event_id" => $sensorEventId, "source" => "pulso_sem_resultado_do_leitor"],
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                    ),
                ]);
                // Leva ao Central: lá a passagem chegou contando (SENSOR_EVENTO_RECEBIDO)
                // e precisa sair da contagem, senão o site e o relatório do Central
                // mostram 2 a 3 sacas por saca. Ação própria, sem nova leitura.
                record_operational_event(
                    $pdo,
                    ["id" => null, "company_id" => (int) $device["company_id"]],
                    "PULSO_EXTRA_IGNORADO",
                    "sensor_event",
                    $sensorEventId,
                    ["carregamento_id" => (int) $loadingId, "source" => "pulso_sem_resultado_do_leitor"],
                );
                $finalized[] = ["sensor_event_id" => $sensorEventId, "result" => "PULSO_EXTRA"];
                continue;
            }
            $eventAtEpochMs = (int) ($pendingSensorEvent["event_at_epoch_ms"] ?? 0);
            if ($eventAtEpochMs < 1) {
                $eventAtEpochMs = $pendingSensorEvent["device_detected_at"] !== null
                    ? trace_sql_datetime_to_epoch_ms((string) $pendingSensorEvent["device_detected_at"])
                    : (int) $pendingSensorEvent["server_detected_at_epoch_ms"];
            }
            $positionStatement = $pdo->prepare(
                "SELECT COUNT(*) FROM eventos_sensor
                 WHERE carregamento_id = :loading_id AND equipment_id = :equipment_id
                   AND conta_na_meta = 1 AND (
                     (event_at_epoch_ms IS NULL AND id <= :legacy_sensor_event_id)
                     OR event_at_epoch_ms < :event_at_before
                     OR (event_at_epoch_ms = :event_at_equal AND id <= :sensor_event_id)
                   )",
            );
            $positionStatement->execute([
                "loading_id" => (int) $loadingId,
                "equipment_id" => $device["equipment_id"],
                "legacy_sensor_event_id" => $sensorEventId,
                "event_at_before" => $eventAtEpochMs,
                "event_at_equal" => $eventAtEpochMs,
                "sensor_event_id" => $sensorEventId,
            ]);
            $physicalExcess = $plannedQuantity > 0
                && (int) $positionStatement->fetchColumn() > $plannedQuantity;
            $readingResult = "SEM_LEITURA";
            $evidenceReason = "SEM_LEITURA";
            $countsTowardPlan = (int) $pendingSensorEvent["conta_na_meta"] === 1 && !$physicalExcess;
            if ($physicalExcess) {
                $excludeLatePassage = $pdo->prepare(
                    "UPDATE eventos_sensor SET conta_na_meta_origem = 0, conta_na_meta = 0
                     WHERE id = :sensor_event_id AND carregamento_id = :loading_id",
                );
                $excludeLatePassage->execute([
                    "sensor_event_id" => $sensorEventId,
                    "loading_id" => (int) $loadingId,
                ]);
            }
            $reading = $pdo->prepare(
                "INSERT INTO leituras
                 (company_id, carregamento_id, sensor_event_id, product_id, barcode, attempt_number, result, conta_na_meta, read_at)
                 VALUES (:company_id, :loading_id, :sensor_event_id, NULL, NULL, 1, :result, :conta_na_meta, NOW(3))",
            );
            $reading->execute([
                "company_id" => $device["company_id"],
                "loading_id" => (int) $loadingId,
                "sensor_event_id" => (int) $sensorEventId,
                "result" => $readingResult,
                "conta_na_meta" => $countsTowardPlan ? 1 : 0,
            ]);
            $readingId = (int) $pdo->lastInsertId();

            $occurrence = $pdo->prepare(
                "INSERT INTO ocorrencias
                 (company_id, carregamento_id, type, quantity, description, created_by)
                 VALUES (:company_id, :loading_id, 'FALHA_SEM_LEITURA', 1, :description, NULL)",
            );
            $occurrence->execute([
                "company_id" => $device["company_id"],
                "loading_id" => (int) $loadingId,
                "description" => $physicalExcess
                    ? "Passagem sem código de barras após a quantidade prevista; não considerada na quantidade planejada."
                    : ((int) $pendingSensorEvent["conta_na_meta"] !== 1
                        ? "Passagem sem código de barras capturada durante a pausa; não considerada na quantidade planejada."
                        : "Saco detectado pelo sensor sem código de barras válido após o tempo de leitura."),
            ]);
            $occurrenceId = (int) $pdo->lastInsertId();
            $actor = ["id" => null, "company_id" => $device["company_id"]];
            record_operational_event(
                $pdo,
                $actor,
                "LEITURA_REGISTRADA",
                "leitura",
                $readingId,
                [
                    "carregamento_id" => (int) $loadingId,
                    "sensor_event_id" => (int) $sensorEventId,
                    "result" => $readingResult,
                    "source" => "sensor_timeout",
                    ...($physicalExcess ? ["physical_excess" => true] : []),
                    // A central grava read_at como DATETIME em UTC (mesmo relógio do NOW()).
                    "read_at" => (new DateTimeImmutable("now", new DateTimeZone("UTC")))->format("Y-m-d H:i:s.v"),
                ],
            );
            if (!$countsTowardPlan) {
                // A passagem permanece auditada e fotografada como sem leitura,
                // mas eventos após a pausa ou a meta ficam fora da quantidade planejada.
                ServicoPausasCarregamento::reclassificarPassagens($pdo, (int) $loadingId);
            }
            record_operational_event(
                $pdo,
                $actor,
                "FALHA_SEM_LEITURA",
                "ocorrencia",
                $occurrenceId,
                [
                    "carregamento_id" => (int) $loadingId,
                    "leitura_id" => $readingId,
                    "sensor_event_id" => (int) $sensorEventId,
                ],
            );

            $evidenceRequest = $pdo->prepare(
                "INSERT INTO solicitacoes_imagens_evidencia
                 (sensor_event_id, carregamento_id, equipment_id, reason, requested_at)
                 VALUES (:sensor_event_id, :loading_id, :equipment_id, :reason, NOW(3))
                 ON DUPLICATE KEY UPDATE
                   reason = VALUES(reason),
                   status = IF(status = 'ERRO', 'PENDENTE', status),
                   requested_at = VALUES(requested_at)",
            );
            $evidenceRequest->execute([
                "sensor_event_id" => (int) $sensorEventId,
                "loading_id" => (int) $loadingId,
                "equipment_id" => $device["equipment_id"],
                "reason" => $evidenceReason,
            ]);
            $evidenceId = $pdo->prepare(
                "SELECT id FROM solicitacoes_imagens_evidencia WHERE sensor_event_id = :sensor_event_id LIMIT 1",
            );
            $evidenceId->execute(["sensor_event_id" => (int) $sensorEventId]);
            $evidenceRequestId = (int) $evidenceId->fetchColumn();
            if ($evidenceRequestId < 1) {
                throw new RuntimeException("Solicitação de imagem não foi criada para a passagem sem leitura.");
            }
            record_operational_event(
                $pdo,
                $actor,
                "EVIDENCIA_SEM_LEITURA_SOLICITADA",
                "evidence_request",
                $evidenceRequestId,
                ["sensor_event_id" => (int) $sensorEventId, "reason" => $evidenceReason],
            );
            $finalized[] = [
                "sensor_event_id" => (int) $sensorEventId,
                "reading_id" => $readingId,
                "evidence_request_id" => $evidenceRequestId,
                "result" => $readingResult,
            ];
        }
        $pdo->commit();
        json_response(["data" => ["finalized" => count($finalized), "events" => $finalized]]);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
if ($action !== "REGISTER_EVENT") {
    json_response(["error" => "Ação de evento do sensor inválida."], 422);
}

$loadingId = filter_var(
    $payload["carregamento_id"] ?? null,
    FILTER_VALIDATE_INT,
);
$equipmentId = filter_var(
    $payload["equipment_id"] ?? ($payload["esteira_id"] ?? null),
    FILTER_VALIDATE_INT,
);
$eventUuid = trim((string) ($payload["event_uuid"] ?? ""));
$detectedAt = trim((string) ($payload["detected_at"] ?? ""));
$detectedAtEpochMs = $payload["detected_at_epoch_ms"] ?? null;
if (!$loadingId || !$equipmentId || !preg_match('/^[a-f0-9-]{36}$/i', $eventUuid)) {
    json_response(
        ["error" => "Carregamento, esteira e event_uuid válido são obrigatórios."],
        422,
    );
}
if ((int) $equipmentId !== (int) $device["equipment_id"]) {
    json_response(["error" => "O dispositivo só pode registrar eventos da própria Dala."], 403);
}

$deviceDetectedAt = null;
$parsedDeviceDate = null;
if ($detectedAtEpochMs !== null && $detectedAtEpochMs !== "") {
    $parsedEpochMs = filter_var($detectedAtEpochMs, FILTER_VALIDATE_INT);
    if ($parsedEpochMs === false || (int) $parsedEpochMs < 1) {
        json_response(["error" => "Data do evento inválida."], 422);
    }
    try {
        $parsedDeviceDate = new DateTimeImmutable(trace_epoch_ms_to_sql_datetime((int) $parsedEpochMs));
    } catch (InvalidArgumentException $exception) {
        json_response(["error" => "Data do evento inválida."], 422);
    }
} elseif ($detectedAt !== "") {
    $parsedDeviceDate = DateTime::createFromFormat("!Y-m-d H:i:s.v", $detectedAt);
    $dateErrors = DateTime::getLastErrors();
    if (
        !$parsedDeviceDate ||
        ($dateErrors !== false && ($dateErrors["warning_count"] > 0 || $dateErrors["error_count"] > 0)) ||
        $parsedDeviceDate->format("Y-m-d H:i:s.v") !== $detectedAt
    ) {
        json_response(["error" => "Data do evento inválida."], 422);
    }
}
if ($parsedDeviceDate !== null) {
    // Keep gateway event time for debounce, scan correlation and evidence timing.
    $now = new DateTimeImmutable("now");
    $oldestAccepted = $now->modify("-7 days");
    $latestAccepted = $now->modify("+5 minutes");
    if ($parsedDeviceDate >= $oldestAccepted && $parsedDeviceDate <= $latestAccepted) {
        $deviceDetectedAt = $parsedDeviceDate->format("Y-m-d H:i:s.v");
    }
}

$rawDebounce = getenv("TRACE_DEBOUNCE_MS");
$configuredDebounce = filter_var(
    $rawDebounce === false || $rawDebounce === "" ? 150 : $rawDebounce,
    FILTER_VALIDATE_INT,
);
$debounceMs = max(0, min(5000, $configuredDebounce === false ? 150 : (int) $configuredDebounce));
// O contador do CLP já conta uma vez por saca. Passagens recuperadas de uma
// mesma consulta chegam próximas no tempo e não podem ser descartadas por debounce;
// a duplicidade continua bloqueada pelo event_uuid.
$counterPassage = ($payload["sensor_source"] ?? null) === "COUNTER";
if ($counterPassage) {
    $debounceMs = 0;
}
$pdo = db();
$pdo->beginTransaction();
try {
    // Lock the loading so simultaneous sensor events use one authoritative
    // debounce window. Quando o dispositivo informa o horário, a janela usa
    // esse horário e continua correta após uma reconexão offline.
    $loadingStatement = $pdo->prepare(
        'SELECT c.id, c.state, c.romaneio_id, c.truck_id, c.started_at, c.finished_at FROM carregamentos c
         JOIN equipamentos e ON e.id = c.equipment_id AND e.id = :equipment_id
         WHERE c.id = :loading_id AND c.company_id = :company_id LIMIT 1 FOR UPDATE',
    );
    $loadingStatement->execute([
        "equipment_id" => $equipmentId,
        "loading_id" => $loadingId,
        "company_id" => $device["company_id"],
    ]);
    $loading = $loadingStatement->fetch();
    $historicalEventWithinLoading = false;
    if (
        $loading && $deviceDetectedAt !== null &&
        $loading["started_at"] !== null && $loading["finished_at"] !== null
    ) {
        // Dois relógios: device_detected_at está no fuso da aplicação
        // (trace_epoch_ms_to_sql_datetime), enquanto started_at/finished_at
        // vêm de NOW() do MySQL, fixado em UTC. Compare instantes absolutos.
        $utc = new DateTimeZone("UTC");
        $eventTime = new DateTimeImmutable($deviceDetectedAt, new DateTimeZone(date_default_timezone_get()));
        $loadingStart = new DateTimeImmutable((string) $loading["started_at"], $utc);
        $loadingFinish = new DateTimeImmutable((string) $loading["finished_at"], $utc);
        $historicalEventWithinLoading = $eventTime >= $loadingStart && $eventTime <= $loadingFinish;
    }
    if (
        !$loading ||
        (!in_array($loading["state"], ["CARREGANDO", "FINALIZANDO", "PAUSADO"], true) && !$historicalEventWithinLoading)
    ) {
        $pdo->rollBack();
        json_response(
            ["error" => "O evento só pode ser registrado durante o carregamento informado."],
            422,
        );
    }

    // ATENÇÃO: eventos_sensor guarda dois relógios diferentes na mesma linha.
    // detected_at vem de NOW(3), no fuso da sessão MySQL, fixado em UTC pelo compose.
    // device_detected_at vem de trace_epoch_ms_to_sql_datetime(), que converte para
    // o fuso da aplicação. Cada ramo das comparações abaixo precisa continuar usando
    // a referência do seu próprio relógio: comparar as duas colunas entre si, ou medir
    // latência entre elas, dá um erro silencioso do tamanho do deslocamento do fuso.
    $eventAtEpochMs = $deviceDetectedAt !== null
        ? (int) round(((float) $parsedDeviceDate->format("U.u")) * 1000)
        : (int) round(microtime(true) * 1000);
    $modbusPassageFromMs = $deviceDetectedAt !== null && $detectedAtEpochMs !== null
        ? trace_modbus_passage_from_ms($payload["modbus_passage_from_epoch_ms"] ?? null, $eventAtEpochMs)
        : null;
    // Modo "leitor" (PDV): a saca é o resultado do leitor (leituras.php). O pulso
    // M2052 é só conferência: não entra em eventos_sensor, então não vira
    // passagem, SEM_LEITURA, foto, janela de foto, "última leitura" do visor nem
    // evento para o Central. Fica em pulsos_conferencia para o relatório
    // comparar pulsos x sacas. Sem meta e sem parada aqui: quem conta é o leitor.
    if (trace_scanner_link_mode() === "leitor") {
        $conferenceRecorded = trace_reader_conference_pulse_record(
            $pdo,
            (int) $loadingId,
            (int) $equipmentId,
            $eventUuid,
            $eventAtEpochMs,
            $counterPassage ? "COUNTER" : null,
            $debounceMs,
        );
        $pdo->commit();
        json_response(
            [
                "data" => [
                    "id" => null,
                    "duplicate" => !$conferenceRecorded,
                    "conference_only" => true,
                    "counted_toward_plan" => false,
                    "image_action" => "NENHUMA",
                    "scanner_correlated" => false,
                ],
            ],
            $conferenceRecorded ? 201 : 200,
        );
    }
    $countsTowardPlan = !ServicoPausasCarregamento::estaNaPausa(
        $pdo,
        (int) $loadingId,
        $eventAtEpochMs,
    );
    $debounceReferenceMs = $eventAtEpochMs;
    $debounceStartMs = $debounceReferenceMs - $debounceMs;
    $debounce = $pdo->prepare(
        "SELECT id FROM eventos_sensor
         WHERE carregamento_id = :carregamento_id
           AND equipment_id = :equipment_id
           AND conta_na_meta = :counts_toward_plan
           AND (
             (device_detected_at IS NOT NULL AND device_detected_at BETWEEN :device_debounce_start AND :device_debounce_end)
             OR (device_detected_at IS NULL
               AND detected_at BETWEEN FROM_UNIXTIME(:server_debounce_start_ms / 1000.0)
                                   AND FROM_UNIXTIME(:server_debounce_end_ms / 1000.0))
           )
         ORDER BY id DESC LIMIT 1",
    );
    $debounce->execute([
        "carregamento_id" => $loadingId,
        "equipment_id" => $equipmentId,
        "counts_toward_plan" => $countsTowardPlan ? 1 : 0,
        "device_debounce_start" => trace_epoch_ms_to_sql_datetime($debounceStartMs),
        "device_debounce_end" => trace_epoch_ms_to_sql_datetime($debounceReferenceMs),
        "server_debounce_start_ms" => $debounceStartMs,
        "server_debounce_end_ms" => $debounceReferenceMs,
    ]);
    $debouncedId = $counterPassage ? false : $debounce->fetchColumn();
    if ($debouncedId !== false) {
        $pdo->rollBack();
        // Passagem descartada pela antiduplicação: não some sem rastro. Se for
        // uma saca real muito colada na anterior, o log mostra.
        try {
            $pdo->prepare(
                "INSERT INTO logs_erros (company_id, user_id, origem, mensagem, contexto)
                 VALUES (:company_id, NULL, 'sensor.passagem.antiduplicacao', :mensagem, :contexto)",
            )->execute([
                "company_id" => $device["company_id"],
                "mensagem" => "Passagem descartada pela antiduplicação ({$debounceMs} ms) no carregamento {$loadingId}.",
                "contexto" => json_encode([
                    "carregamento_id" => (int) $loadingId,
                    "passagem_anterior_id" => (int) $debouncedId,
                    "event_at_epoch_ms" => $eventAtEpochMs,
                    "debounce_ms" => $debounceMs,
                ], JSON_UNESCAPED_UNICODE) ?: "{}",
            ]);
        } catch (Throwable) {
            // O log nunca pode impedir a resposta ao gateway.
        }
        json_response([
            "data" => [
                "id" => (int) $debouncedId,
                "duplicate" => true,
                "debounced" => true,
                "debounce_ms" => $debounceMs,
            ],
        ]);
    }
    $insert = $pdo->prepare(
        "INSERT INTO eventos_sensor
            (carregamento_id, equipment_id, event_uuid, detected_at, device_detected_at,
             event_at_epoch_ms, modbus_passage_from_epoch_ms, conta_na_meta_origem, conta_na_meta, debounce_ms)
         VALUES (:carregamento_id, :equipment_id, :event_uuid, NOW(3), :device_detected_at,
                 :event_at_epoch_ms, :modbus_passage_from_epoch_ms, :conta_na_meta_origem, :conta_na_meta, :debounce_ms)",
    );
    $insert->execute([
        "carregamento_id" => $loadingId,
        "equipment_id" => $equipmentId,
        "event_uuid" => $eventUuid,
        "device_detected_at" => $deviceDetectedAt,
        "event_at_epoch_ms" => $eventAtEpochMs,
        "modbus_passage_from_epoch_ms" => $modbusPassageFromMs,
        "conta_na_meta_origem" => $countsTowardPlan ? 1 : 0,
        "conta_na_meta" => $countsTowardPlan ? 1 : 0,
        "debounce_ms" => $debounceMs,
    ]);
    $eventId = (int) $pdo->lastInsertId();
    record_operational_event(
        $pdo,
        ["id" => null, "company_id" => $device["company_id"]],
        "SENSOR_EVENTO_RECEBIDO",
        "sensor_event",
        $eventId,
        [
            "carregamento_id" => (int) $loadingId,
            "event_uuid" => $eventUuid,
            "device_id" => $device["id"],
            "device_code" => $device["device_code"],
            "event_at_epoch_ms" => $eventAtEpochMs,
            ...($modbusPassageFromMs !== null ? ["modbus_passage_from_epoch_ms" => $modbusPassageFromMs] : []),
            "conta_na_meta" => $countsTowardPlan,
            "scanner_correlated_reading_id" => null,
        ],
    );
    $goal = trace_loading_goal_check(
        $pdo,
        (int) $device["company_id"],
        $loading,
        (int) $loadingId,
        (int) $equipmentId,
        $countsTowardPlan,
        $eventAtEpochMs,
    );
    $plannedQuantity = $goal["planned_quantity"];
    $detectedBags = $goal["detected_bags"];
    $nearEndWarning = $goal["near_end_warning"];
    $targetStop = $goal["target_stop"];
    $automaticStop = $goal["automatic_stop"];
    $pdo->commit();
    // A evidência será solicitada somente se a leitura indicar falta de código
    // ou produto fora do romaneio.
    json_response(
        [
            "data" => [
                "id" => $eventId,
                "duplicate" => false,
                "detected_bags" => $detectedBags,
                "counted_toward_plan" => $countsTowardPlan,
                "planned_quantity" => $plannedQuantity,
                "operator_warning" => $nearEndWarning,
                "automatic_stop" => $automaticStop,
                "stop_reason" => $targetStop["stop_reason"] ?? null,
                "physical_stop_request_status" => $targetStop["physical_stop_request_status"] ?? null,
                "command_request_id" => $targetStop["command_request_id"] ?? null,
                "stop_release_in_ms" => $targetStop["stop_release_in_ms"] ?? 0,
                "operator_alert" => $targetStop["operator_alert"] ?? $nearEndWarning,
                "load_status" => ($targetStop["stop_reason"] ?? null) === "COTA_ROMANEIO_ATINGIDA"
                    ? "EM_ANDAMENTO"
                    : ($loading["state"] === "FINALIZANDO"
                        ? "COMPLETO" : "EM_ANDAMENTO"),
                "image_action" => "AGUARDANDO_RESULTADO_LEITURA",
                "scanner_correlated" => false,
            ],
        ],
        201,
    );
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (
        isset($exception->errorInfo[1]) &&
        (int) $exception->errorInfo[1] === 1062
    ) {
        $existing = $pdo->prepare(
            "SELECT s.id FROM eventos_sensor s
             JOIN carregamentos c ON c.id = s.carregamento_id
             WHERE s.event_uuid = :event_uuid AND s.equipment_id = :equipment_id
               AND s.carregamento_id = :carregamento_id AND c.company_id = :company_id LIMIT 1",
        );
        $existing->execute([
            "event_uuid" => $eventUuid,
            "equipment_id" => $equipmentId,
            "carregamento_id" => $loadingId,
            "company_id" => $device["company_id"],
        ]);
        $existingId = $existing->fetchColumn();
        if ($existingId === false) {
            json_response(["error" => "Identificador do evento já pertence a outro contexto."], 409);
        }
        json_response(
            [
                "data" => [
                    "id" => (int) $existingId,
                    "duplicate" => true,
                ],
            ],
            200,
        );
    }
    // Já fora da transação: deadlock com a sincronização (inclusive o da
    // parada por meta) fica em logs_erros. O node-red mantém a passagem na
    // fila local e reenvia qualquer resposta que não seja 2xx.
    registrar_log_erro($exception, "evento_sensor");
    json_response(
        ["error" => "Não foi possível registrar o evento do sensor."],
        500,
    );
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $exception;
}
