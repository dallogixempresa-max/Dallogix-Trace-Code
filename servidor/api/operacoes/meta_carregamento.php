<?php
declare(strict_types=1);

require_once __DIR__ . "/vinculo_leitor.php";
require_once __DIR__ . "/temporizacao_leitor.php";
require_once __DIR__ . "/../../src/Aplicacao/ServicoComandoClp.php";
require_once __DIR__ . "/../../src/Aplicacao/ServicoPausasCarregamento.php";

use App\Aplicacao\ServicoComandoClp;
use App\Aplicacao\ServicoPausasCarregamento;

/**
 * Sacas que contam na meta do carregamento. No modo leitura_antes_do_pulso só
 * conta o pulso que fechou um resultado do leitor (código ou ERROR): o pulso
 * ainda sem resultado pode ser pulso extra do CLP (2 a 3 por saca) e não pode
 * antecipar a parada da meta nem empurrar sacas válidas para excesso.
 */
function trace_loading_detected_bags(PDO $pdo, int $loadingId, int $equipmentId): int
{
    $claimedOnly = trace_scanner_link_mode() === "leitura_antes_do_pulso";
    $detected = $pdo->prepare(
        "SELECT COUNT(*) FROM eventos_sensor s
         WHERE s.carregamento_id = :loading_id AND s.equipment_id = :equipment_id
           AND s.conta_na_meta = 1"
        . ($claimedOnly
            ? " AND EXISTS (SELECT 1 FROM leituras l WHERE l.sensor_event_id = s.id AND l.conta_na_meta = 1)"
            : ""),
    );
    $detected->execute(["loading_id" => $loadingId, "equipment_id" => $equipmentId]);
    return (int) $detected->fetchColumn();
}

/**
 * Posição física da passagem entre as que contam na meta, pela hora da captura
 * (conserva a posição quando eventos pré-pausa chegam depois de eventos já
 * sincronizados). Acima da quantidade prevista é excesso. No modo leitor as
 * passagens são os resultados do leitor; o pulso M2052 não entra em eventos_sensor.
 */
function trace_loading_physical_position(
    PDO $pdo,
    int $loadingId,
    int $equipmentId,
    int $sensorEventId,
    int $sensorEventAtEpochMs,
): int {
    $sensorPosition = $pdo->prepare(
        "SELECT COUNT(*) FROM eventos_sensor
         WHERE carregamento_id = :loading_id AND equipment_id = :equipment_id
           AND conta_na_meta = 1"
        // leitura_antes_do_pulso: pulso ainda sem resultado (talvez extra) não
        // ocupa posição; só os que já fecharam um resultado e este próprio pulso.
        . (trace_scanner_link_mode() === "leitura_antes_do_pulso"
            ? " AND (id = :claimed_sensor_event_id OR EXISTS (
                 SELECT 1 FROM leituras lp WHERE lp.sensor_event_id = eventos_sensor.id AND lp.conta_na_meta = 1))"
            : "")
        . " AND (
             (event_at_epoch_ms IS NULL AND id <= :legacy_sensor_event_id)
             OR event_at_epoch_ms < :event_at_before
             OR (event_at_epoch_ms = :event_at_equal AND id <= :sensor_event_id)
           )",
    );
    $sensorPosition->execute([
        "loading_id" => $loadingId,
        "equipment_id" => $equipmentId,
        "legacy_sensor_event_id" => $sensorEventId,
        "event_at_before" => $sensorEventAtEpochMs,
        "event_at_equal" => $sensorEventAtEpochMs,
        "sensor_event_id" => $sensorEventId,
        ...(trace_scanner_link_mode() === "leitura_antes_do_pulso" ? ["claimed_sensor_event_id" => $sensorEventId] : []),
    ]);
    return (int) $sensorPosition->fetchColumn();
}

/**
 * Aviso de fim de carga e parada ao atingir a meta do romaneio. Chamada quando
 * uma passagem entra (modo sequencial) ou quando um resultado do leitor se liga
 * ao pulso (modo leitura_antes_do_pulso).
 *
 * @param array{romaneio_id:mixed,truck_id:mixed,state:string} $loading
 * @return array{planned_quantity:int,detected_bags:int,near_end_warning:?string,target_stop:?array,automatic_stop:bool}
 */
function trace_loading_goal_check(
    PDO $pdo,
    int $companyId,
    array $loading,
    int $loadingId,
    int $equipmentId,
    bool $countsTowardPlan,
    int $eventAtEpochMs,
): array {
    $planned = $pdo->prepare(
        "SELECT COALESCE(SUM(ri.planned_quantity), 0)
         FROM romaneio_itens ri
         WHERE ri.romaneio_id = :romaneio_id
           AND (ri.truck_id = :truck_id OR ri.truck_id IS NULL)",
    );
    $planned->execute([
        "romaneio_id" => $loading["romaneio_id"],
        "truck_id" => $loading["truck_id"],
    ]);
    $plannedQuantity = (int) $planned->fetchColumn();
    $detectedBags = trace_loading_detected_bags($pdo, $loadingId, $equipmentId);
    $nearEndWarning = null;
    $remainingQuantity = $plannedQuantity - $detectedBags;
    $warningThreshold = $plannedQuantity > 0
        ? max(1, (int) ceil($plannedQuantity * 0.1))
        : 0;
    if ($remainingQuantity > 0 && $remainingQuantity <= $warningThreshold) {
        $existingWarning = $pdo->prepare(
            "SELECT 1 FROM logs_auditoria
             WHERE company_id = :company_id AND action = 'ALERTA_FIM_CARGA'
               AND entity_type = 'carregamento' AND entity_id = :loading_id LIMIT 1",
        );
        $existingWarning->execute([
            "company_id" => $companyId,
            "loading_id" => $loadingId,
        ]);
        if (!$existingWarning->fetchColumn()) {
            $nearEndWarning = sprintf(
                "A carga está próxima do fim: faltam %d sacas para a quantidade prevista.",
                $remainingQuantity,
            );
            record_operational_event(
                $pdo,
                ["id" => null, "company_id" => $companyId],
                "ALERTA_FIM_CARGA",
                "carregamento",
                (int) $loadingId,
                [
                    "planned_quantity" => $plannedQuantity,
                    "detected_bags" => $detectedBags,
                    "remaining_quantity" => $remainingQuantity,
                    "threshold" => $warningThreshold,
                    "message" => $nearEndWarning,
                ],
            );
        }
    }
    $targetStop = null;
    $automaticStop = false;
    if (
        in_array($loading["state"], ["CARREGANDO", "FINALIZANDO"], true)
        && $plannedQuantity > 0
        && $detectedBags >= $plannedQuantity
    ) {
        // A parada só é liberada ao CLP depois que a última saca passa pelo
        // leitor (TRACE_GOAL_STOP_DELAY_MS); antes disso o CLAIM não a entrega
        // (ServicoGatewayClp). Parar na hora deixava a última saca sem código.
        $targetStop = (new ServicoComandoClp($pdo))->solicitarParadaAoAtingirMetaRomaneio(
            ["id" => null, "company_id" => (int) $companyId],
            (int) $loadingId,
            // Só a passagem contada que fecha a meta segura a parada; passagem
            // que não conta (excesso, após a retomada) para na hora. O prazo conta
            // da passagem contada mais recente: no modo contador, duas sacas na
            // mesma consulta podem chegar numa só requisição.
            $countsTowardPlan
                ? trace_goal_stop_release_in_ms(max(
                    $eventAtEpochMs,
                    ServicoPausasCarregamento::ultimaPassagemContadaEm($pdo, (int) $loadingId, (int) $equipmentId),
                ))
                : 0,
        );
        $automaticStop = ($targetStop["command_request_id"] ?? null) !== null;
        $nearEndWarning = $targetStop["operator_alert"];
        $targetAlreadyRecorded = $pdo->prepare(
            "SELECT id FROM logs_auditoria
             WHERE company_id = :company_id AND action = 'QUANTIDADE_PLANEJADA_ATINGIDA'
               AND entity_type = 'carregamento' AND entity_id = :loading_id
             ORDER BY id DESC LIMIT 1",
        );
        $targetAlreadyRecorded->execute([
            "company_id" => $companyId,
            "loading_id" => $loadingId,
        ]);
        $targetAuditId = (int) ($targetAlreadyRecorded->fetchColumn() ?: 0);
        if ($targetAuditId < 1) {
            record_operational_event(
                $pdo,
                ["id" => null, "company_id" => $companyId],
                "QUANTIDADE_PLANEJADA_ATINGIDA",
                "carregamento",
                (int) $loadingId,
                [
                    "planned_quantity" => $plannedQuantity,
                    "detected_bags" => $detectedBags,
                    "valid_readings" => null,
                    "automatic_stop" => $automaticStop,
                    "stop_reason" => $targetStop["stop_reason"],
                    "physical_stop_request_status" => $targetStop["physical_stop_request_status"],
                    "command_request_id" => $targetStop["command_request_id"],
                    "operator_action" => "CONFIRMAR_PARADA_E_CONFERIR_LEITURAS",
                ],
            );
        } elseif ($targetStop["command_request_id"] !== null) {
            // Associa a solicitação de parada ao evento existente quando uma
            // tentativa posterior conseguir enfileirar o comando no gateway.
            $updateTargetAudit = $pdo->prepare(
                "UPDATE logs_auditoria
                 SET metadata = JSON_SET(
                   COALESCE(metadata, JSON_OBJECT()),
                   '$.automatic_stop', :automatic_stop,
                   '$.physical_stop_request_status', :physical_stop_request_status,
                   '$.command_request_id', :command_request_id,
                   '$.detected_bags', :detected_bags,
                   '$.updated_at', DATE_FORMAT(NOW(3), '%Y-%m-%d %H:%i:%s.%f')
                 )
                 WHERE id = :id AND company_id = :company_id
                   AND action = 'QUANTIDADE_PLANEJADA_ATINGIDA'
                   AND entity_type = 'carregamento' AND entity_id = :loading_id",
            );
            $updateTargetAudit->execute([
                "automatic_stop" => $automaticStop ? 1 : 0,
                "physical_stop_request_status" => $targetStop["physical_stop_request_status"],
                "command_request_id" => (int) $targetStop["command_request_id"],
                "detected_bags" => $detectedBags,
                "id" => $targetAuditId,
                "company_id" => (int) $companyId,
                "loading_id" => (int) $loadingId,
            ]);
        }
    }
    return [
        "planned_quantity" => $plannedQuantity,
        "detected_bags" => $detectedBags,
        "near_end_warning" => $nearEndWarning,
        "target_stop" => $targetStop,
        "automatic_stop" => $automaticStop,
    ];
}

/**
 * Acorda o Node-RED para buscar já o comando de parada que acabou de ser
 * gravado (sem esperar a consulta a cada 2 s). Chamar só depois do commit.
 * Sem TRACE_NODE_RED_WAKE_URL (ou sem Node-RED, como no Central) não faz nada;
 * o Node-RED continua buscando os comandos sozinho a cada 2 s.
 */
function trace_wake_plc_gateway(): bool
{
    $url = trim((string) (getenv("TRACE_NODE_RED_WAKE_URL") ?: ""));
    if ($url === "" || preg_match('#^https?://[^\s]+$#', $url) !== 1) {
        return false;
    }
    // allow_url_fopen fica desligado no PHP do Trace: a chamada usa cURL.
    if (!function_exists("curl_init")) {
        return false;
    }
    $curl = curl_init($url);
    if ($curl === false) {
        return false;
    }
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => "",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => 300,
        CURLOPT_TIMEOUT_MS => 500,
        CURLOPT_NOSIGNAL => true,
    ]);
    $ok = curl_exec($curl) !== false && (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE) < 400;
    curl_close($curl);
    return $ok;
}
