<?php
declare(strict_types=1);

require_once __DIR__ . "/temporizacao_leitor.php";

/**
 * Regra que liga o resultado do leitor (código ou ERROR) à passagem do M2052.
 *
 * - "sequencial": ligação pela ORDEM, sem tempo. O resultado vai na
 *   hora para a passagem mais antiga do carregamento que ainda não tem
 *   resultado, pela hora em que o sensor viu cada saca. Não há distância,
 *   velocidade, tolerância nem janela: o leitor é disparado pelo sensor e
 *   responde a cada disparo com um resultado, que a tela envia um por vez, então
 *   o 1º resultado é da 1ª saca em aberto, o 2º da 2ª, e assim por diante.
 *   A única condição é de causa: a saca precisa ter passado pelo sensor antes
 *   do resultado chegar (passagem ainda não registrada não recebe código; a tela
 *   espera ela chegar). Uma passagem que nunca recebe resultado é fechada como
 *   SEM_LEITURA pelo prazo de segurança de sensor_eventos.php (FINALIZE_EXPIRED).
 * - "janela": regra até a v1.0.284. Liga pela janela de horário e recusa como
 *   ambígua a leitura que cabe em duas passagens.
 *
 * - "leitura_antes_do_pulso": para o CLP que dá o pulso do M2052 só DEPOIS que
 *   a saca saiu da área de leitura (o leitor já respondeu com código ou ERROR).
 *   O resultado fica esperando e vai para a passagem mais antiga ainda sem
 *   resultado cujo pulso começou DEPOIS da captura. Passagem com pulso anterior
 *   à captura nunca recebe esse resultado (é de uma saca que já saiu sem
 *   resultado e o prazo de segurança a fecha como SEM_LEITURA). Não usa
 *   distância, velocidade, janela nem calibração do disparo. O único limite é o
 *   de segurança: um pulso que chega depois do prazo do FINALIZE_EXPIRED não
 *   recebe mais aquele resultado.
 *
 * Requisito da fila: um resultado do leitor por saca (código ou ERROR). Um
 * resultado que se perde, ou uma passagem a mais, desloca os códigos seguintes
 * de uma saca até a sequência ter uma pausa maior que o prazo de segurança;
 * a contagem por produto não muda, porque cada código continua registrado.
 */
function trace_scanner_link_mode(): string
{
    $raw = strtolower(trim((string) (getenv("TRACE_SCANNER_LINK_MODE") ?: "")));
    $raw = str_replace("-", "_", $raw);
    if ($raw === "janela") {
        return "janela";
    }
    // "leitor": cada resultado do leitor é uma saca (PDV); o M2052 é só conferência.
    if (in_array($raw, ["leitor", "contar_pelo_leitor", "pdv"], true)) {
        return "leitor";
    }
    if ($raw === "leitura_antes_do_pulso") {
        return "leitura_antes_do_pulso";
    }
    // Sem valor (ou valor desconhecido) vale o padrão PDV; "sequencial" só quando pedido.
    return $raw === "sequencial" ? "sequencial" : "leitor";
}

/**
 * Quanto a tela espera, contado da captura, pela passagem do resultado.
 * No modo leitura_antes_do_pulso o pulso vem depois da saca sair da área de
 * leitura, então a espera precisa cobrir a saca inteira passando.
 */
function trace_scanner_association_wait_ms(): int
{
    if (trace_scanner_link_mode() !== "leitura_antes_do_pulso") {
        return 3000;
    }
    return trace_scanner_timing()["no_read_deadline_ms"] + 3000;
}

/**
 * Mesmo contrato de trace_pending_scanner_event_match(): candidates, best e
 * ambiguous, mais "link_rule" (SEQUENCIAL ou JANELA) para auditoria.
 *
 * @return array{candidates:list<array>,best:?array,ambiguous:bool,link_rule:string}
 */
function trace_scanner_event_match(
    PDO $pdo,
    int $loadingId,
    int $equipmentId,
    int $scanObservedAtMs,
    bool $forUpdate = false,
    bool $includeFinalizedNoRead = false,
    ?int $readTimeMs = null,
): array {
    if (trace_scanner_link_mode() === "janela") {
        $match = trace_pending_scanner_event_match(
            $pdo,
            $loadingId,
            $equipmentId,
            $scanObservedAtMs,
            $forUpdate,
            $includeFinalizedNoRead,
        );
        $match["link_rule"] = "JANELA";
        return $match;
    }
    if (trace_scanner_link_mode() === "leitura_antes_do_pulso") {
        // O resultado pertence ao PRIMEIRO pulso depois da captura ("recebe o
        // pulso, apaga e espera o outro"). Se esse pulso já fechou com outro
        // resultado da mesma saca, este é absorvido por ele (ERROR repetido ou
        // código repetido); um código ainda pode substituir o ERROR dele. Nunca
        // pula para um pulso seguinte (que é de outra saca ou um pulso extra).
        $queue = trace_pulse_after_read_open_passages($pdo, $loadingId, $equipmentId, $scanObservedAtMs, $forUpdate, true);
        $first = $queue[0] ?? null;
        $open = $first !== null && empty($first["has_reading"]);
        return [
            "candidates" => $open ? [$first] : [],
            // Sem pulso depois da captura: a saca ainda não saiu da área de
            // leitura; a tela espera o pulso chegar.
            "best" => $open ? $first : null,
            "ambiguous" => false,
            "link_rule" => "LEITURA_ANTES_DO_PULSO",
            "absorbed_by" => (!$open && $first !== null) ? $first : null,
        ];
    }

    $queue = trace_sequential_open_passages($pdo, $loadingId, $equipmentId, $scanObservedAtMs, $forUpdate);
    $calibration = $readTimeMs !== null ? trace_trigger_offset_calibration($pdo, $loadingId) : null;
    if ($readTimeMs !== null && $calibration !== null) {
        // Ligação pelo disparo: a hora do disparo é a captura menos o tempo de
        // leitura informado pelo Keyence. A passagem certa é a cujo pulso M2052
        // tem o mesmo afastamento já medido neste carregamento. Não depende da
        // ordem: se o resultado de B se perdeu, o código de C vai para C.
        $best = null;
        $bestError = null;
        foreach ($queue as $passage) {
            $offsetMs = $scanObservedAtMs - $readTimeMs - $passage["pulse_start_epoch_ms"];
            $error = abs($offsetMs - $calibration);
            if ($bestError === null || $error < $bestError) {
                $best = $passage + ["trigger_offset_ms" => $offsetMs];
                $bestError = $error;
            }
        }
        $matched = $best !== null && $bestError <= trace_trigger_tolerance_ms();
        return [
            "candidates" => $queue,
            // Sem passagem com esse disparo: ela ainda não chegou ao Trace; a
            // tela espera. Nunca liga a uma passagem de outro disparo.
            "best" => $matched ? $best : null,
            "ambiguous" => false,
            "link_rule" => "DISPARO",
        ];
    }

    $best = $queue[0] ?? null;
    if ($best !== null && $readTimeMs !== null) {
        $best["trigger_offset_ms"] = $scanObservedAtMs - $readTimeMs - $best["pulse_start_epoch_ms"];
    }
    return [
        "candidates" => $queue,
        "best" => $best,
        "ambiguous" => false,
        "link_rule" => "SEQUENCIAL",
    ];
}

/** Tolerância entre o afastamento medido e o calibrado (metade do menor intervalo realista entre sacas). */
function trace_trigger_tolerance_ms(): int
{
    $raw = filter_var(getenv("TRACE_SCANNER_TRIGGER_TOLERANCE_MS") ?: 300, FILTER_VALIDATE_INT);
    return max(50, min(1000, $raw === false ? 300 : (int) $raw));
}

/** Quantos vínculos recentes do carregamento formam a calibração. */
const TRACE_TRIGGER_CALIBRATION_SAMPLES = 5;

/**
 * Mediana do afastamento disparo→pulso dos últimos vínculos deste carregamento
 * (captura − tempo de leitura − início do pulso M2052). É constante na linha:
 * soma o atraso do CLP até o IN1 do leitor e o do Wedge até a tela. Sem
 * vínculos ainda (início do carregamento), devolve null e vale a ordem.
 */
function trace_trigger_offset_calibration(PDO $pdo, int $loadingId): ?int
{
    try {
        $statement = $pdo->prepare(
            "SELECT offset_ms FROM vinculos_disparo_leitor
             WHERE carregamento_id = :loading_id
             ORDER BY id DESC LIMIT " . TRACE_TRIGGER_CALIBRATION_SAMPLES,
        );
        $statement->execute(["loading_id" => $loadingId]);
        $offsets = array_map("intval", $statement->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException) {
        return null;
    }
    // Só calibra com pelo menos 3 vínculos; a mediana absorve até 2 errados.
    if (count($offsets) < 3) {
        return null;
    }
    sort($offsets);
    return $offsets[intdiv(count($offsets), 2)];
}

/** Guarda o afastamento do vínculo feito, para calibrar os próximos do carregamento. */
function trace_record_trigger_link(PDO $pdo, int $loadingId, int $sensorEventId, int $offsetMs): void
{
    if (abs($offsetMs) > 10000) {
        return;
    }
    // A calibração nunca pode impedir o registro da leitura (ex.: migração 083
    // ainda não aplicada): sem ela, o próximo resultado só volta à ordem.
    try {
        $pdo->prepare(
            "INSERT INTO vinculos_disparo_leitor (carregamento_id, sensor_event_id, offset_ms)
             VALUES (:loading_id, :sensor_event_id, :offset_ms)",
        )->execute([
            "loading_id" => $loadingId,
            "sensor_event_id" => $sensorEventId,
            "offset_ms" => $offsetMs,
        ]);
    } catch (PDOException) {
        return;
    }
}

/** Tempo de leitura (ms do disparo até a leitura) anexado pelo Keyence, ou null. */
function trace_scanner_read_time_ms(mixed $value): ?int
{
    if ($value === null || $value === "") {
        return null;
    }
    // O Keyence manda com zeros à esquerda ("0420"), que FILTER_VALIDATE_INT recusa.
    if (is_int($value)) {
        $parsed = $value;
    } elseif (is_string($value) && preg_match('/^\d{1,5}$/', $value) === 1) {
        $parsed = (int) $value;
    } else {
        return null;
    }
    return $parsed < 0 || $parsed > 10000 ? null : $parsed;
}

/**
 * Separa o tempo de leitura que o Keyence anexa ao resultado
 * ("7898250782479,0420" ou "ERROR,1000"). Sem sufixo, devolve o texto como veio.
 *
 * @return array{0:string,1:?int}
 */
function trace_split_scanner_read_time(string $raw): array
{
    if (preg_match('/^(.+?)[,;](\d{1,5})$/', trim($raw), $parts) === 1) {
        $readTime = trace_scanner_read_time_ms($parts[2]);
        if ($readTime !== null) {
            return [trim($parts[1]), $readTime];
        }
    }
    return [$raw, null];
}

/** Quantas passagens em aberto a fila examina (o prazo de segurança fecha as antigas). */
const TRACE_SEQUENTIAL_QUEUE_LIMIT = 500;

/**
 * Passagens do carregamento ainda sem resultado, já vistas pelo sensor antes
 * do resultado, da mais antiga para a mais nova.
 *
 * - Só entram passagens sem nenhuma leitura: uma passagem já fechada como
 *   SEM_LEITURA não recebe o resultado da saca seguinte (vale também para o ERROR).
 * - Ordem pela hora em que o sensor viu a saca (device_detected_at, ou a hora
 *   do servidor quando o gateway não informou), com desempate pelo id: um
 *   reenvio do Node-RED pode inserir uma passagem depois da seguinte.
 * - A hora vem de dois relógios (device_detected_at no fuso do PHP e
 *   detected_at em UTC no MySQL), então a ordenação é feita aqui em epoch ms.
 *
 * @return list<array{sensor_event_id:int,detected_at_epoch_ms:int}>
 */
function trace_sequential_open_passages(
    PDO $pdo,
    int $loadingId,
    int $equipmentId,
    int $scanObservedAtMs,
    bool $forUpdate = false,
): array {
    $lockSql = $forUpdate ? " FOR UPDATE" : "";
    $limit = TRACE_SEQUENTIAL_QUEUE_LIMIT;
    // A condição de causa entra no WHERE, antes do LIMIT: passagens posteriores
    // ao resultado não podem ocupar o limite e esconder uma passagem anterior
    // que o Node-RED entregou com atraso (id maior). O pulso Modbus começa até
    // TRACE_MODBUS_PASSAGE_WINDOW_MAX_MS antes da detecção; a conferência exata
    // continua abaixo.
    $statement = $pdo->prepare(
        "SELECT s.id, s.device_detected_at, s.modbus_passage_from_epoch_ms,
                CAST(ROUND(UNIX_TIMESTAMP(s.detected_at) * 1000) AS UNSIGNED) AS server_detected_at_epoch_ms
         FROM eventos_sensor s
         WHERE s.carregamento_id = :loading_id
           AND s.equipment_id = :equipment_id
           AND (
             (s.device_detected_at IS NOT NULL AND s.device_detected_at <= :device_scan_limit)
             OR (s.device_detected_at IS NULL AND s.detected_at <= FROM_UNIXTIME(:server_scan_ms / 1000.0))
           )
           AND NOT EXISTS (SELECT 1 FROM leituras l WHERE l.sensor_event_id = s.id)
         ORDER BY s.id ASC
         LIMIT {$limit}{$lockSql}",
    );
    $statement->execute([
        "loading_id" => $loadingId,
        "equipment_id" => $equipmentId,
        "device_scan_limit" => trace_epoch_ms_to_sql_datetime($scanObservedAtMs + TRACE_MODBUS_PASSAGE_WINDOW_MAX_MS),
        "server_scan_ms" => $scanObservedAtMs,
    ]);

    $open = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $detectedAtMs = $row["device_detected_at"] !== null
            ? trace_sql_datetime_to_epoch_ms((string) $row["device_detected_at"])
            : (int) $row["server_detected_at_epoch_ms"];
        if ($detectedAtMs < 1) {
            continue;
        }
        // Causa, não tempo: o início do pulso Modbus (ou a detecção) precisa
        // ser anterior ao resultado. Sem tolerância, sem janela.
        $fromMs = $row["device_detected_at"] !== null
            ? trace_modbus_passage_from_ms($row["modbus_passage_from_epoch_ms"], $detectedAtMs)
            : null;
        if (($fromMs ?? $detectedAtMs) > $scanObservedAtMs) {
            continue;
        }
        // Passagem que já venceu o prazo de segurança (o mesmo do
        // FINALIZE_EXPIRED) não recebe código só porque a varredura ainda não
        // rodou (heartbeat falhou, emergência, reenvio antigo).
        if ($detectedAtMs <= $scanObservedAtMs - (trace_scanner_timing()["no_read_deadline_ms"] + 3000)) {
            continue;
        }
        $open[] = [
            "sensor_event_id" => (int) $row["id"],
            "detected_at_epoch_ms" => $detectedAtMs,
            "pulse_start_epoch_ms" => $fromMs ?? $detectedAtMs,
        ];
    }
    usort(
        $open,
        static fn (array $left, array $right): int => [$left["detected_at_epoch_ms"], $left["sensor_event_id"]]
            <=> [$right["detected_at_epoch_ms"], $right["sensor_event_id"]],
    );
    return $open;
}

/**
 * Modo leitura_antes_do_pulso: quanto o pulso M2052 pode ter começado ANTES da
 * captura do código e ainda receber esse código (atraso do Wedge até a tela).
 * Precisa ficar abaixo do intervalo entre duas sacas reais. Padrão 150 ms: não é
 * espera, só cobre a diferença de relógio entre a tela (Wedge) e o CLP/Node-RED
 * (na bancada o código chegou 10–25 ms depois do início do pulso). 0 = regra estrita.
 */
function trace_pulse_before_read_tolerance_ms(): int
{
    $raw = getenv("TRACE_SCANNER_PULSE_BEFORE_READ_TOLERANCE_MS");
    $parsed = filter_var($raw === false || trim((string) $raw) === "" ? 150 : trim((string) $raw), FILTER_VALIDATE_INT);
    return max(0, min(1000, $parsed === false ? 150 : (int) $parsed));
}

/**
 * Modo leitura_antes_do_pulso: passagens do carregamento ainda sem resultado
 * cujo pulso M2052 começou DEPOIS da captura, do pulso mais antigo para o mais
 * novo. O teto é o prazo de segurança do FINALIZE_EXPIRED (contado da captura):
 * um pulso que chega depois dele já não pode receber este resultado.
 *
 * @return list<array{sensor_event_id:int,detected_at_epoch_ms:int,pulse_start_epoch_ms:int}>
 */
function trace_pulse_after_read_open_passages(
    PDO $pdo,
    int $loadingId,
    int $equipmentId,
    int $scanObservedAtMs,
    bool $forUpdate = false,
    bool $includeClosed = false,
): array {
    $lockSql = $forUpdate ? " FOR UPDATE" : "";
    $limit = TRACE_SEQUENTIAL_QUEUE_LIMIT;
    $deadlineMs = trace_scanner_timing()["no_read_deadline_ms"] + 3000;
    $toleranceMs = trace_pulse_before_read_tolerance_ms();
    $openSql = $includeClosed ? "" : "AND NOT EXISTS (SELECT 1 FROM leituras l WHERE l.sensor_event_id = s.id)";
    // O início do pulso fica até TRACE_MODBUS_PASSAGE_WINDOW_MAX_MS antes da
    // detecção: a busca começa nessa folga e a conferência exata vem abaixo.
    $statement = $pdo->prepare(
        "SELECT s.id, s.device_detected_at, s.modbus_passage_from_epoch_ms,
                CAST(ROUND(UNIX_TIMESTAMP(s.detected_at) * 1000) AS UNSIGNED) AS server_detected_at_epoch_ms,
                (SELECT COUNT(*) FROM leituras l2 WHERE l2.sensor_event_id = s.id) AS reading_count
         FROM eventos_sensor s
         WHERE s.carregamento_id = :loading_id
           AND s.equipment_id = :equipment_id
           AND (
             (s.device_detected_at IS NOT NULL AND s.device_detected_at >= :device_scan_from)
             OR (s.device_detected_at IS NULL AND s.detected_at >= FROM_UNIXTIME(:server_scan_ms / 1000.0))
           )
           {$openSql}
         ORDER BY s.id ASC
         LIMIT {$limit}{$lockSql}",
    );
    $statement->execute([
        "loading_id" => $loadingId,
        "equipment_id" => $equipmentId,
        "device_scan_from" => trace_epoch_ms_to_sql_datetime($scanObservedAtMs - $toleranceMs),
        "server_scan_ms" => $scanObservedAtMs - $toleranceMs,
    ]);

    $open = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $detectedAtMs = $row["device_detected_at"] !== null
            ? trace_sql_datetime_to_epoch_ms((string) $row["device_detected_at"])
            : (int) $row["server_detected_at_epoch_ms"];
        if ($detectedAtMs < 1) {
            continue;
        }
        $fromMs = $row["device_detected_at"] !== null
            ? trace_modbus_passage_from_ms($row["modbus_passage_from_epoch_ms"], $detectedAtMs)
            : null;
        $pulseStartMs = $fromMs ?? $detectedAtMs;
        // Causa invertida: o pulso precisa começar depois da captura. O CLP dá
        // o pulso no mesmo instante em que o leitor envia o resultado ao PC e o
        // Wedge entrega o código alguns ms depois (10–25 ms medidos na bancada):
        // por isso um pulso iniciado até a tolerância ANTES da captura vale.
        if ($pulseStartMs <= $scanObservedAtMs - $toleranceMs) {
            continue;
        }
        if ($pulseStartMs > $scanObservedAtMs + $deadlineMs) {
            continue;
        }
        $open[] = [
            "sensor_event_id" => (int) $row["id"],
            "detected_at_epoch_ms" => $detectedAtMs,
            "pulse_start_epoch_ms" => $pulseStartMs,
            "has_reading" => (int) ($row["reading_count"] ?? 0) > 0,
        ];
    }
    usort(
        $open,
        static fn (array $left, array $right): int => [$left["pulse_start_epoch_ms"], $left["sensor_event_id"]]
            <=> [$right["pulse_start_epoch_ms"], $right["sensor_event_id"]],
    );
    return $open;
}

/**
 * "Código válido prevalece sobre ERROR na mesma saca" (padrão ligado; "0"
 * desliga). O leitor às vezes redispara na mesma saca e manda ERROR e, alguns
 * centésimos depois, o código. Sem esta regra o ERROR fecha a passagem como
 * SEM_LEITURA e o código vira "leitura sem passagem".
 */
function trace_scanner_valid_replaces_error_enabled(): bool
{
    $raw = getenv("TRACE_SCANNER_VALID_REPLACES_ERROR");
    if ($raw === false || trim((string) $raw) === "") {
        return true;
    }
    return !in_array(strtolower(trim((string) $raw)), ["0", "false", "nao", "não", "off", "no"], true);
}

/**
 * A leitura SEM_LEITURA veio de um ERROR do leitor (e não do prazo de
 * segurança do FINALIZE_EXPIRED)? As duas ficam iguais em `leituras` (barcode e
 * produto nulos); a diferença está no LEITURA_REGISTRADA de logs_auditoria: o
 * ERROR grava "no_read": true e o prazo grava "source": "sensor_timeout".
 */
function trace_scanner_reading_came_from_reader_error(mixed $auditMetadata): bool
{
    $metadata = is_string($auditMetadata) ? json_decode($auditMetadata, true) : $auditMetadata;
    if (!is_array($metadata)) {
        return false;
    }
    return ($metadata["no_read"] ?? false) === true
        && ($metadata["source"] ?? null) !== "sensor_timeout"
        && trim((string) ($metadata["barcode"] ?? "")) === "";
}

/**
 * Decisão pura: o código válido que não achou passagem em aberto pode
 * substituir o ERROR da passagem mais recente?
 *
 * $latestPassage: passagem mais recente do carregamento/Dala (pela hora do
 * sensor, desempate pelo id), com sensor_event_id, detected_at_epoch_ms e
 * pulse_start_epoch_ms. $reading: a leitura dessa passagem (result, barcode,
 * product_id) ou null. $readerError: trace_scanner_reading_came_from_reader_error().
 *
 * @return array{upgrade:bool,reason:string}
 */
function trace_scanner_error_upgrade_decision(
    string $mode,
    bool $enabled,
    bool $barcodePresent,
    bool $openPassageFound,
    ?array $latestPassage,
    ?array $reading,
    bool $readerError,
    int $scanObservedAtMs,
    int $windowMs,
    int $pulseBeforeReadToleranceMs = 300,
): array {
    $no = static fn (string $reason): array => ["upgrade" => false, "reason" => $reason];
    if (!$enabled) {
        return $no("desligado");
    }
    if (!in_array($mode, ["sequencial", "leitura_antes_do_pulso"], true)) {
        return $no("modo_janela");
    }
    if (!$barcodePresent) {
        return $no("sem_codigo");
    }
    if ($openPassageFound) {
        // Há passagem em aberto: o código vai para ela pela regra normal.
        return $no("passagem_em_aberto");
    }
    if ($latestPassage === null || $reading === null) {
        return $no("sem_passagem_com_leitura");
    }
    if ((string) ($reading["result"] ?? "") !== "SEM_LEITURA"
        || trim((string) ($reading["barcode"] ?? "")) !== ""
        || ($reading["product_id"] ?? null) !== null) {
        // Código já registrado (inclusive o mesmo código lido duas vezes) ou
        // PRODUTO_INCORRETO: nunca é sobrescrito.
        return $no("passagem_sem_error");
    }
    if (!$readerError) {
        return $no("sem_leitura_pelo_prazo");
    }
    $detectedAtMs = (int) $latestPassage["detected_at_epoch_ms"];
    $pulseStartMs = (int) ($latestPassage["pulse_start_epoch_ms"] ?? $detectedAtMs);
    // A passagem precisa ser a que a própria regra do modo daria a este código
    // se ela ainda estivesse em aberto; senão o código é de outra saca.
    if ($mode === "sequencial" && $pulseStartMs > $scanObservedAtMs) {
        // Causa: o código não pode ser de uma saca que ainda não passou.
        return $no("codigo_antes_da_passagem");
    }
    if ($mode === "leitura_antes_do_pulso" && $pulseStartMs <= $scanObservedAtMs - $pulseBeforeReadToleranceMs) {
        // Pulso bem antes da captura: o código é da saca seguinte, cujo pulso
        // ainda não chegou (neste modo o código vem sempre antes do pulso).
        return $no("codigo_de_outra_saca");
    }
    if (abs($scanObservedAtMs - $detectedAtMs) > $windowMs) {
        return $no("fora_do_prazo");
    }
    return ["upgrade" => true, "reason" => "error_substituido"];
}

/**
 * Busca a passagem mais recente do carregamento/Dala e, se ela guarda um ERROR
 * do leitor que o código válido pode substituir, devolve os dados da leitura.
 * Só é chamada quando o código não achou passagem em aberto.
 *
 * @return ?array{sensor_event_id:int,reading_id:int,conta_na_meta:int,detected_at_epoch_ms:int}
 */
function trace_scanner_error_upgrade_candidate(
    PDO $pdo,
    int $companyId,
    int $loadingId,
    int $equipmentId,
    int $scanObservedAtMs,
    bool $barcodePresent,
    ?int $targetSensorEventId = null,
): ?array {
    $mode = trace_scanner_link_mode();
    $enabled = trace_scanner_valid_replaces_error_enabled();
    if (!$enabled || $mode === "janela" || !$barcodePresent) {
        return null;
    }
    // As últimas passagens pelo id; a mais recente é escolhida pela hora do
    // sensor (um reenvio do Node-RED pode inserir uma passagem fora da ordem).
    $passages = $pdo->prepare(
        "SELECT s.id, s.device_detected_at, s.modbus_passage_from_epoch_ms,
                CAST(ROUND(UNIX_TIMESTAMP(s.detected_at) * 1000) AS UNSIGNED) AS server_detected_at_epoch_ms
         FROM eventos_sensor s
         WHERE s.carregamento_id = :loading_id AND s.equipment_id = :equipment_id
         ORDER BY s.id DESC LIMIT 20",
    );
    $passages->execute(["loading_id" => $loadingId, "equipment_id" => $equipmentId]);
    $latest = null;
    foreach ($passages->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $detectedAtMs = $row["device_detected_at"] !== null
            ? trace_sql_datetime_to_epoch_ms((string) $row["device_detected_at"])
            : (int) $row["server_detected_at_epoch_ms"];
        $fromMs = $row["device_detected_at"] !== null
            ? trace_modbus_passage_from_ms($row["modbus_passage_from_epoch_ms"], $detectedAtMs)
            : null;
        $passage = [
            "sensor_event_id" => (int) $row["id"],
            "detected_at_epoch_ms" => $detectedAtMs,
            "pulse_start_epoch_ms" => $fromMs ?? $detectedAtMs,
        ];
        if ($targetSensorEventId !== null) {
            // leitura_antes_do_pulso: a saca do código é o primeiro pulso
            // depois da captura, que pode não ser o mais recente.
            if ($passage["sensor_event_id"] === $targetSensorEventId) {
                $latest = $passage;
            }
            continue;
        }
        if ($latest === null
            || [$passage["detected_at_epoch_ms"], $passage["sensor_event_id"]]
                > [$latest["detected_at_epoch_ms"], $latest["sensor_event_id"]]) {
            $latest = $passage;
        }
    }
    if ($latest === null) {
        return null;
    }
    $readingStatement = $pdo->prepare(
        "SELECT id, result, barcode, product_id, conta_na_meta FROM leituras
         WHERE sensor_event_id = :sensor_event_id AND company_id = :company_id
           AND carregamento_id = :loading_id LIMIT 1",
    );
    $readingStatement->execute([
        "sensor_event_id" => $latest["sensor_event_id"],
        "company_id" => $companyId,
        "loading_id" => $loadingId,
    ]);
    $reading = $readingStatement->fetch(PDO::FETCH_ASSOC) ?: null;
    $readerError = false;
    if ($reading !== null) {
        $audit = $pdo->prepare(
            "SELECT metadata FROM logs_auditoria
             WHERE company_id = :company_id AND action = 'LEITURA_REGISTRADA'
               AND entity_type = 'leitura' AND entity_id = :reading_id
             ORDER BY id ASC LIMIT 1",
        );
        $audit->execute(["company_id" => $companyId, "reading_id" => (int) $reading["id"]]);
        $readerError = trace_scanner_reading_came_from_reader_error($audit->fetchColumn());
    }
    $decision = trace_scanner_error_upgrade_decision(
        $mode,
        $enabled,
        $barcodePresent,
        false,
        $latest,
        $reading === null ? null : [
            "result" => $reading["result"],
            "barcode" => $reading["barcode"],
            "product_id" => $reading["product_id"] === null ? null : (int) $reading["product_id"],
        ],
        $readerError,
        $scanObservedAtMs,
        trace_scanner_timing()["no_read_deadline_ms"] + 3000,
        trace_pulse_before_read_tolerance_ms(),
    );
    if (!$decision["upgrade"]) {
        return null;
    }
    return [
        "sensor_event_id" => $latest["sensor_event_id"],
        "reading_id" => (int) $reading["id"],
        "conta_na_meta" => (int) $reading["conta_na_meta"],
        "detected_at_epoch_ms" => $latest["detected_at_epoch_ms"],
    ];
}

/**
 * O ERROR que será substituído não ocupa a meta na classificação do código:
 * o código é classificado como se tivesse chegado antes do ERROR (o ERROR não
 * tem produto, então só a contagem SEM_LEITURA do carregamento muda).
 */
function trace_scanner_sem_leitura_count_without_replaced_error(int $loadingSemLeituraCount, ?array $errorUpgrade): int
{
    if ($errorUpgrade === null || (int) ($errorUpgrade["conta_na_meta"] ?? 0) !== 1) {
        return $loadingSemLeituraCount;
    }
    return max(0, $loadingSemLeituraCount - 1);
}

/**
 * Troca o ERROR (SEM_LEITURA) pelo código válido na mesma linha de `leituras`
 * (mesmo id e mesma passagem), descarta a foto de evidência ainda pendente do
 * ERROR e tira o alarme FALHA_SEM_LEITURA criado para ele. Nada é apagado: a
 * solicitação de foto vira DESCARTADA e a ocorrência muda de tipo com a nota.
 * A guarda do UPDATE garante que só um SEM_LEITURA sem código é trocado.
 *
 * @return array{replaced:bool,discarded_evidence_requests:int,neutralized_occurrence_ids:list<int>}
 */
function trace_scanner_apply_error_upgrade(
    PDO $pdo,
    int $companyId,
    int $loadingId,
    int $readingId,
    int $sensorEventId,
    ?int $productId,
    string $barcode,
    string $result,
    bool $countsTowardPlan,
    bool $discardEvidence,
): array {
    $update = $pdo->prepare(
        "UPDATE leituras
         SET barcode = :barcode, product_id = :product_id, result = :result, conta_na_meta = :conta_na_meta
         WHERE id = :id AND company_id = :company_id AND carregamento_id = :loading_id
           AND sensor_event_id = :sensor_event_id
           AND result = 'SEM_LEITURA' AND barcode IS NULL AND product_id IS NULL",
    );
    $update->execute([
        "barcode" => $barcode,
        "product_id" => $productId,
        "result" => $result,
        "conta_na_meta" => $countsTowardPlan ? 1 : 0,
        "id" => $readingId,
        "company_id" => $companyId,
        "loading_id" => $loadingId,
        "sensor_event_id" => $sensorEventId,
    ]);
    if ($update->rowCount() !== 1) {
        return ["replaced" => false, "discarded_evidence_requests" => 0, "neutralized_occurrence_ids" => []];
    }
    $note = "ERROR substituído por código válido na mesma saca (leitura {$readingId}).";
    $discarded = 0;
    if ($discardEvidence) {
        // Inclui a foto já CAPTURADA (a pasta da Keyence é lida a cada 1 s e o
        // código pode chegar depois): a saca agora é VALIDO e a foto do ERROR
        // fica guardada, mas fora do relatório (relatorio_auditoria.php).
        $discard = $pdo->prepare(
            "UPDATE solicitacoes_imagens_evidencia
             SET status = 'DESCARTADA', error_message = :note
             WHERE sensor_event_id = :sensor_event_id AND carregamento_id = :loading_id
               AND reason = 'SEM_LEITURA' AND status IN ('PENDENTE', 'CAPTURANDO', 'ERRO', 'CAPTURADA')",
        );
        $discard->execute(["note" => $note, "sensor_event_id" => $sensorEventId, "loading_id" => $loadingId]);
        $discarded = $discard->rowCount();
    }
    $occurrences = $pdo->prepare(
        "SELECT a.entity_id, a.metadata FROM logs_auditoria a
         WHERE a.company_id = :company_id AND a.action = 'FALHA_SEM_LEITURA' AND a.entity_type = 'ocorrencia'
           AND a.entity_id IN (
             SELECT o.id FROM ocorrencias o
             WHERE o.carregamento_id = :loading_id AND o.company_id = :occurrence_company_id
               AND o.type = 'FALHA_SEM_LEITURA'
           )",
    );
    $occurrences->execute([
        "company_id" => $companyId,
        "loading_id" => $loadingId,
        "occurrence_company_id" => $companyId,
    ]);
    $neutralized = [];
    $neutralize = $pdo->prepare(
        "UPDATE ocorrencias SET type = 'LEITURA_ERRO_SUBSTITUIDA', description = :note
         WHERE id = :id AND company_id = :company_id AND type = 'FALHA_SEM_LEITURA'",
    );
    foreach ($occurrences->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $metadata = json_decode((string) $row["metadata"], true);
        if (!is_array($metadata) || (int) ($metadata["leitura_id"] ?? 0) !== $readingId) {
            continue;
        }
        $neutralize->execute(["note" => $note, "id" => (int) $row["entity_id"], "company_id" => $companyId]);
        if ($neutralize->rowCount() === 1) {
            $neutralized[] = (int) $row["entity_id"];
        }
    }
    return ["replaced" => true, "discarded_evidence_requests" => $discarded, "neutralized_occurrence_ids" => $neutralized];
}
