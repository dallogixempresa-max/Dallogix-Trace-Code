<?php
declare(strict_types=1);

require_once __DIR__ . "/vinculo_leitor.php";
require_once __DIR__ . "/../../src/Aplicacao/ServicoPausasCarregamento.php";

/*
 * Modo "leitor" (PDV de mercado, TRACE_SCANNER_LINK_MODE=leitor): cada resultado
 * do leitor (código ou ERROR) é uma saca. O pulso M2052 do CLP é só conferência:
 * não entra em eventos_sensor, então nunca vira passagem, SEM_LEITURA, foto,
 * limite de janela de foto, "última leitura" do visor nem evento para o Central.
 * Ele fica em pulsos_conferencia (migração 087) só para o relatório comparar o
 * total de pulsos com o total de sacas.
 */

/**
 * Grava o pulso M2052 de conferência. Devolve false quando não gravou: reenvio
 * do mesmo event_uuid pela fila do Node-RED ou repique do bit dentro da
 * antiduplicação (TRACE_DEBOUNCE_MS; o contador do CLP passa 0).
 */
function trace_reader_conference_pulse_record(
    PDO $pdo,
    int $loadingId,
    int $equipmentId,
    string $eventUuid,
    int $eventAtMs,
    ?string $sensorSource,
    int $debounceMs,
): bool {
    $existing = $pdo->prepare("SELECT id FROM pulsos_conferencia WHERE event_uuid = :event_uuid LIMIT 1");
    $existing->execute(["event_uuid" => $eventUuid]);
    if ($existing->fetchColumn() !== false) {
        return false;
    }
    if ($debounceMs > 0) {
        $recent = $pdo->prepare(
            "SELECT id FROM pulsos_conferencia
             WHERE carregamento_id = :loading_id AND equipment_id = :equipment_id
               AND event_at_epoch_ms BETWEEN :start_ms AND :end_ms
             LIMIT 1",
        );
        $recent->execute([
            "loading_id" => $loadingId,
            "equipment_id" => $equipmentId,
            "start_ms" => $eventAtMs - $debounceMs,
            "end_ms" => $eventAtMs,
        ]);
        if ($recent->fetchColumn() !== false) {
            return false;
        }
    }
    try {
        $pdo->prepare(
            "INSERT INTO pulsos_conferencia (carregamento_id, equipment_id, event_uuid, event_at_epoch_ms, sensor_source)
             VALUES (:loading_id, :equipment_id, :event_uuid, :event_at_epoch_ms, :sensor_source)",
        )->execute([
            "loading_id" => $loadingId,
            "equipment_id" => $equipmentId,
            "event_uuid" => $eventUuid,
            "event_at_epoch_ms" => $eventAtMs,
            "sensor_source" => $sensorSource,
        ]);
    } catch (PDOException $exception) {
        // Mesmo event_uuid gravado em paralelo: já está registrado.
        if ((string) $exception->getCode() === "23000") {
            return false;
        }
        throw $exception;
    }
    return true;
}

/** Total de pulsos de conferência dos carregamentos; null se a migração 087 ainda não rodou. */
function trace_reader_conference_pulse_count(PDO $pdo, array $loadIds): ?int
{
    $loadIds = array_values(array_filter(array_map("intval", $loadIds), static fn(int $id): bool => $id > 0));
    if ($loadIds === []) {
        return 0;
    }
    $placeholders = implode(",", array_fill(0, count($loadIds), "?"));
    try {
        $statement = $pdo->prepare("SELECT COUNT(*) FROM pulsos_conferencia WHERE carregamento_id IN ({$placeholders})");
        $statement->execute($loadIds);
        return (int) $statement->fetchColumn();
    } catch (PDOException) {
        return null;
    }
}

/**
 * O resultado do leitor chegou de uma captura com a esteira parada: dentro de
 * uma pausa já confirmada pelo CLP (mesma regra de estaNaPausa) ou depois do
 * fim da carga. Não vira saca; vai para "Leituras sem passagem" (ESTEIRA_PARADA).
 * A carga PAUSADO com a parada ainda não confirmada (esteira andando) não entra
 * aqui: a saca que passou é registrada e, depois da meta, vira excesso.
 *
 * @param array{state:string,finished_at?:?string} $loading
 */
function trace_reader_capture_while_stopped(PDO $pdo, int $loadingId, array $loading, int $capturedAtMs): bool
{
    if (\App\Aplicacao\ServicoPausasCarregamento::estaNaPausa($pdo, $loadingId, $capturedAtMs)) {
        return true;
    }
    $finishedAt = $loading["finished_at"] ?? null;
    if (($loading["state"] ?? "") === "FINALIZADO" && $finishedAt !== null && $finishedAt !== "") {
        // finished_at vem de NOW() do MySQL, fixado em UTC.
        $finishedAtMs = (int) round(((float) (new DateTimeImmutable((string) $finishedAt, new DateTimeZone("UTC")))->format("U.u")) * 1000);
        return $capturedAtMs > $finishedAtMs;
    }
    return false;
}

/**
 * Guarda o resultado capturado com a esteira parada em leituras_sem_passagem
 * (motivo ESTEIRA_PARADA), com o identificador idempotente da leitura: o
 * reenvio da fila offline ou do keyence-worker devolve o mesmo registro.
 *
 * @return array{id:int,duplicate:bool}
 */
function trace_reader_register_stopped_capture(
    PDO $pdo,
    int $companyId,
    int $loadingId,
    string $barcode,
    bool $noRead,
    int $capturedAtMs,
    ?int $userId,
    string $eventUuid,
): array {
    $find = static function () use ($pdo, $eventUuid): ?int {
        if ($eventUuid === "") {
            return null;
        }
        $statement = $pdo->prepare("SELECT id FROM leituras_sem_passagem WHERE event_uuid = :event_uuid LIMIT 1");
        $statement->execute(["event_uuid" => $eventUuid]);
        $id = $statement->fetchColumn();
        return $id === false ? null : (int) $id;
    };
    $existingId = $find();
    if ($existingId !== null) {
        return ["id" => $existingId, "duplicate" => true];
    }
    $capturedAt = (new DateTimeImmutable("@" . intdiv($capturedAtMs, 1000)))
        ->setTimezone(new DateTimeZone("UTC"))
        ->format("Y-m-d H:i:s") . sprintf(".%03d", $capturedAtMs % 1000);
    try {
        $pdo->prepare(
            "INSERT INTO leituras_sem_passagem
                (company_id, carregamento_id, barcode, no_read, motivo, captured_at, user_id, event_uuid)
             VALUES (:company_id, :carregamento_id, :barcode, :no_read, 'ESTEIRA_PARADA', :captured_at, :user_id, :event_uuid)",
        )->execute([
            "company_id" => $companyId,
            "carregamento_id" => $loadingId,
            "barcode" => $noRead || $barcode === "" ? null : $barcode,
            "no_read" => $noRead ? 1 : 0,
            "captured_at" => $capturedAt,
            "user_id" => $userId,
            "event_uuid" => $eventUuid === "" ? null : $eventUuid,
        ]);
    } catch (PDOException $exception) {
        $existingId = (string) $exception->getCode() === "23000" ? $find() : null;
        if ($existingId === null) {
            throw $exception;
        }
        return ["id" => $existingId, "duplicate" => true];
    }
    return ["id" => (int) $pdo->lastInsertId(), "duplicate" => false];
}
