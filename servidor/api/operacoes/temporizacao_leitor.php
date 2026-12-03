<?php
declare(strict_types=1);

const TRACE_MODBUS_PASSAGE_WINDOW_MAX_MS = 2000;

/**
 * Timing for a line where M2052 is upstream of the barcode reader.
 * The configured distance is measured from the sensor detection point to the
 * beginning of the reader's capture area. Belt speed comes from
 * TRACE_BELT_SPEED_M_S (default: the measured 0.7 m/s).
 */
function trace_scanner_timing(): array
{
    static $timing = null;
    if ($timing !== null) {
        return $timing;
    }

    $rawGrace = getenv("TRACE_SCANNER_NO_READ_TIMEOUT_MS");
    $configuredGrace = filter_var(
        $rawGrace === false || $rawGrace === "" ? 1500 : $rawGrace,
        FILTER_VALIDATE_INT,
    );
    $graceMs = max(500, min(10000, $configuredGrace === false ? 1500 : (int) $configuredGrace));

    $rawDistance = getenv("TRACE_SENSOR_TO_READER_DISTANCE_M");
    $rawDistance = $rawDistance === false || trim($rawDistance) === "" ? "0.125" : trim($rawDistance);
    if (!is_numeric($rawDistance)) {
        throw new RuntimeException("TRACE_SENSOR_TO_READER_DISTANCE_M deve ser uma distância em metros.");
    }
    $distanceM = (float) $rawDistance;
    if (!is_finite($distanceM) || $distanceM < 0 || $distanceM > 20) {
        throw new RuntimeException("TRACE_SENSOR_TO_READER_DISTANCE_M deve estar entre 0 e 20 metros.");
    }

    // Velocidade da esteira do cliente. O padrão é a esteira medida (0,7 m/s).
    $rawSpeed = getenv("TRACE_BELT_SPEED_M_S");
    $rawSpeed = $rawSpeed === false || trim($rawSpeed) === "" ? "0.7" : str_replace(",", ".", trim($rawSpeed));
    if (!is_numeric($rawSpeed)) {
        throw new RuntimeException("TRACE_BELT_SPEED_M_S deve ser uma velocidade em metros por segundo.");
    }
    $speedMs = (float) $rawSpeed;
    if (!is_finite($speedMs) || $speedMs < 0.05 || $speedMs > 5) {
        throw new RuntimeException("TRACE_BELT_SPEED_M_S deve estar entre 0,05 e 5 m/s.");
    }

    $rawEarly = getenv("TRACE_SCANNER_EARLY_TOLERANCE_MS");
    $configuredEarly = filter_var(
        $rawEarly === false || $rawEarly === "" ? 250 : $rawEarly,
        FILTER_VALIDATE_INT,
    );
    $earlyMs = max(0, min(2000, $configuredEarly === false ? 250 : (int) $configuredEarly));

    $travelMs = (int) ceil(($distanceM / $speedMs) * 1000);

    // Parada na meta: a última saca passa no sensor e ainda precisa chegar ao
    // leitor. Parar na hora deixava essa saca sem código (romaneio "3 sacas",
    // 26/11/2026: o CLP parou 83 ms depois do sensor, antes dos ~180 ms até o
    // leitor). O padrão é o trajeto até o leitor + 250 ms (~430 ms a 0,7 m/s):
    // a etiqueta pode estar a ~20 cm da frente da saca e ainda passa pelo leitor.
    // A saca seguinte não chega: de uma passagem à próxima há ~1 s (sacas de
    // 0,60–0,70 m com 10 cm livres). 0 volta à parada imediata.
    $rawGoalStop = getenv("TRACE_GOAL_STOP_DELAY_MS");
    $configuredGoalStop = filter_var(
        $rawGoalStop === false || trim($rawGoalStop) === "" ? $travelMs + 250 : trim($rawGoalStop),
        FILTER_VALIDATE_INT,
    );
    $goalStopDelayMs = max(0, min(3000, $configuredGoalStop === false ? $travelMs + 250 : (int) $configuredGoalStop));

    $timing = [
        "distance_m" => $distanceM,
        "belt_speed_m_s" => $speedMs,
        "travel_ms" => $travelMs,
        "grace_ms" => $graceMs,
        "no_read_deadline_ms" => $travelMs + $graceMs,
        "early_tolerance_ms" => $earlyMs,
        "goal_stop_delay_ms" => $goalStopDelayMs,
    ];
    return $timing;
}

/**
 * Quanto falta, a partir de agora, para liberar a parada da meta ao CLP: o
 * atraso conta da passagem da última saca no sensor (relógio do gateway, o
 * mesmo do PC). Uma passagem que chegou atrasada (reenvio) já cumpriu o prazo
 * e para na hora.
 */
function trace_goal_stop_release_in_ms(int $lastBagDetectedAtMs, ?int $nowMs = null): int
{
    // Modo "leitor" (PDV): a meta fecha quando o leitor já leu a saca N, então
    // não há saca a esperar chegar ao leitor; o atraso só deixaria passar sacas a mais.
    if (function_exists("trace_scanner_link_mode") && trace_scanner_link_mode() === "leitor") {
        return 0;
    }
    $delayMs = trace_scanner_timing()["goal_stop_delay_ms"];
    if ($delayMs < 1 || $lastBagDetectedAtMs < 1) {
        return 0;
    }
    $nowMs ??= (int) round(microtime(true) * 1000);
    return max(0, min($delayMs, $lastBagDetectedAtMs + $delayMs - $nowMs));
}

function trace_epoch_ms_to_sql_datetime(int $epochMs): string
{
    if ($epochMs < 1) {
        throw new InvalidArgumentException("Horário do evento deve ser um epoch em milissegundos positivo.");
    }
    $seconds = intdiv($epochMs, 1000);
    $microseconds = ($epochMs % 1000) * 1000;
    $instant = DateTimeImmutable::createFromFormat(
        "U.u",
        sprintf("%d.%06d", $seconds, $microseconds),
        new DateTimeZone("UTC"),
    );
    if (!$instant) {
        throw new InvalidArgumentException("Horário do evento inválido.");
    }
    return $instant
        ->setTimezone(new DateTimeZone(date_default_timezone_get()))
        ->format("Y-m-d H:i:s.v");
}

/** Convert a DATETIME written by PHP in its configured timezone back to epoch ms. */
function trace_sql_datetime_to_epoch_ms(string $dateTime): int
{
    try {
        $instant = new DateTimeImmutable($dateTime, new DateTimeZone(date_default_timezone_get()));
    } catch (Throwable $exception) {
        throw new InvalidArgumentException("Data local do evento inválida.", 0, $exception);
    }
    return (int) round(((float) $instant->format("U.u")) * 1000);
}

function trace_scanner_observed_at_ms(mixed $value): int
{
    $nowMs = (int) round(microtime(true) * 1000);
    if ($value === null || $value === "") {
        return $nowMs;
    }
    $parsed = filter_var($value, FILTER_VALIDATE_INT);
    if ($parsed === false || (int) $parsed < $nowMs - 604800000 || (int) $parsed > $nowMs + 300000) {
        throw new InvalidArgumentException("Horário de recebimento do leitor inválido ou fora do período aceito.");
    }
    return (int) $parsed;
}

/** Valida o início do intervalo Modbus sem rejeitar o evento quando o dado opcional falta. */
function trace_modbus_passage_from_ms(mixed $from, int $observedAtMs): ?int
{
    $start = filter_var($from, FILTER_VALIDATE_INT);
    return $start !== false && $start > 0 && $start <= $observedAtMs
        && $observedAtMs - $start <= TRACE_MODBUS_PASSAGE_WINDOW_MAX_MS
        ? $start
        : null;
}

/**
 * Return pending M2052 events whose predicted reader-arrival window contains
 * the scan time. Candidates are ordered by distance from the predicted arrival;
 * only a single compatible passage may be linked automatically.
 *
 * @return array{candidates:list<array{sensor_event_id:int,expected_read_at_epoch_ms:int,delta_ms:int}>,best:?array,ambiguous:bool}
 */
function trace_pending_scanner_event_match(
    PDO $pdo,
    int $loadingId,
    int $equipmentId,
    int $scanObservedAtMs,
    bool $forUpdate = false,
    bool $includeFinalizedNoRead = false,
): array {
    $timing = trace_scanner_timing();
    $lookbackMs = $timing["no_read_deadline_ms"] + $timing["early_tolerance_ms"];
    $lookaheadMs = $timing["early_tolerance_ms"];
    $scanStartMs = $scanObservedAtMs - $lookbackMs;
    $scanEndMs = $scanObservedAtMs + $lookaheadMs;
    $lockSql = $forUpdate ? " FOR UPDATE" : "";
    $readingFilterSql = $includeFinalizedNoRead
        ? "(NOT EXISTS (SELECT 1 FROM leituras l WHERE l.sensor_event_id = s.id)
           OR EXISTS (SELECT 1 FROM leituras l WHERE l.sensor_event_id = s.id AND l.result = 'SEM_LEITURA'))"
        : "NOT EXISTS (SELECT 1 FROM leituras l WHERE l.sensor_event_id = s.id)";
    $statement = $pdo->prepare(
        "SELECT s.id,
                s.device_detected_at, s.modbus_passage_from_epoch_ms,
                CAST(ROUND(UNIX_TIMESTAMP(s.detected_at) * 1000) AS UNSIGNED) AS server_detected_at_epoch_ms
         FROM eventos_sensor s
         WHERE s.carregamento_id = :loading_id
           AND s.equipment_id = :equipment_id
           AND (
             (s.device_detected_at IS NOT NULL AND s.device_detected_at BETWEEN :device_scan_start AND :device_scan_end)
             OR (s.device_detected_at IS NULL
               AND s.detected_at BETWEEN FROM_UNIXTIME(:server_scan_start_ms / 1000.0)
                                     AND FROM_UNIXTIME(:server_scan_end_ms / 1000.0))
           )
           AND {$readingFilterSql}
         ORDER BY s.id ASC{$lockSql}",
    );
    $statement->execute([
        "loading_id" => $loadingId,
        "equipment_id" => $equipmentId,
        "device_scan_start" => trace_epoch_ms_to_sql_datetime($scanStartMs),
        "device_scan_end" => trace_epoch_ms_to_sql_datetime($scanEndMs + TRACE_MODBUS_PASSAGE_WINDOW_MAX_MS),
        "server_scan_start_ms" => $scanStartMs,
        "server_scan_end_ms" => $scanEndMs,
    ]);

    $candidates = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $detectedAtMs = $row["device_detected_at"] !== null
            ? trace_sql_datetime_to_epoch_ms((string) $row["device_detected_at"])
            : (int) $row["server_detected_at_epoch_ms"];
        if ($detectedAtMs < 1) {
            continue;
        }
        $expectedAtMs = $detectedAtMs + $timing["travel_ms"];
        $deltaMs = $scanObservedAtMs - $expectedAtMs;
        // O limite inferior vem do relógio do gateway, assim como device_detected_at.
        $fromMs = $row["device_detected_at"] !== null
            ? trace_modbus_passage_from_ms($row["modbus_passage_from_epoch_ms"], $detectedAtMs)
            : null;
        $earliestReadMs = ($fromMs ?? $detectedAtMs) + $timing["travel_ms"] - $timing["early_tolerance_ms"];
        if ($scanObservedAtMs < $earliestReadMs || $deltaMs > $timing["grace_ms"]) {
            continue;
        }
        $candidates[] = [
            "sensor_event_id" => (int) $row["id"],
            "expected_read_at_epoch_ms" => $expectedAtMs,
            "delta_ms" => $deltaMs,
        ];
    }

    usort($candidates, static function (array $left, array $right): int {
        $distanceOrder = abs($left["delta_ms"]) <=> abs($right["delta_ms"]);
        return $distanceOrder !== 0
            ? $distanceOrder
            : ($left["sensor_event_id"] <=> $right["sensor_event_id"]);
    });
    $ambiguous = count($candidates) > 1;

    return [
        "candidates" => $candidates,
        "best" => !$ambiguous && $candidates !== [] ? $candidates[0] : null,
        "ambiguous" => $ambiguous,
    ];
}
