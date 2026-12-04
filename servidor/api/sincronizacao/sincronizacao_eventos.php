<?php

declare(strict_types=1);

define("TRACE_SKIP_SESSION", true);

require_once __DIR__ . "/../../configuracao/bootstrap.php";
// trace_sql_datetime_to_epoch_ms() converte passagens antigas sem event_at_epoch_ms.
require_once __DIR__ . "/../operacoes/temporizacao_leitor.php";
require_once __DIR__ . "/../../src/Aplicacao/InicializadorAcoesDala.php";
require_once __DIR__ . "/../../src/Aplicacao/ValidadorCodigoBarras.php";
require_once __DIR__ . "/../../src/Aplicacao/ServicoPreparacaoCarregamentoSincronizado.php";
require_once __DIR__ . "/../../src/Aplicacao/ServicoPausasCarregamento.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioItensRomaneioSincronizacao.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioAuditoriaEventosSincronizacao.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioCarregamentosEventos.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioComandosEventos.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioDalasEventos.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioConfiguracaoAcoesDala.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioProdutosEventos.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioRomaneiosEventos.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioStatusDispositivosEventos.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioUsuariosSincronizacao.php";

require_once __DIR__ . "/../../src/Persistencia/RepositorioEventosOperacionaisSincronizados.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioConfiguracoesEmpresaSincronizadas.php";

use App\Aplicacao\InicializadorAcoesDala;
use App\Aplicacao\ValidadorCodigoBarras;
use App\Aplicacao\ServicoPreparacaoCarregamentoSincronizado;
use App\Aplicacao\ServicoPausasCarregamento;
use App\Persistencia\RepositorioAuditoriaEventosSincronizacao;
use App\Persistencia\RepositorioCarregamentosEventos;
use App\Persistencia\RepositorioComandosEventos;
use App\Persistencia\RepositorioDalasEventos;
use App\Persistencia\RepositorioEventosOperacionaisSincronizados;
use App\Persistencia\RepositorioItensRomaneioSincronizacao;
use App\Persistencia\RepositorioProdutosEventos;
use App\Persistencia\RepositorioRomaneiosEventos;
use App\Persistencia\RepositorioStatusDispositivosEventos;
use App\Persistencia\RepositorioUsuariosSincronizacao;
use App\Persistencia\RepositorioConfiguracoesEmpresaSincronizadas;

if (trace_e_instalacao_local()) {
    responder_json(["error" => "Endpoint disponível somente no servidor central."], 403);
}
exigir_metodo_http(["POST"]);
$company = exigir_instalacao_remota(true);
$companyId = (int) $company["id"];
$installationId = (int) $company["installation_id"];
$installationEquipmentId = $company["equipment_id"] === null ? null : (int) $company["equipment_id"];
$allowFirstDalaLink = (bool) ($company["auto_link_first_dala"] ?? false);
$assignedEquipmentCode = "";
$pdo = obter_conexao_banco();
$requestContentType = strtolower(trim(explode(";", (string) ($_SERVER["CONTENT_TYPE"] ?? ""))[0]));
if ($requestContentType === "application/pdf") {
    require __DIR__ . "/receber_relatorio_auditoria.php";
    exit();
}
// ===== Frente operacional (início): foto de falha enviada durante a operação =====
// O PC envia a foto Keyence como JPEG, com o evento KEYENCE_IMAGEM_EVIDENCIA_RECEBIDA
// no cabeçalho X-Trace-Event (JSON em base64). O evento segue o fluxo normal
// abaixo e o tratador da evidência usa estes bytes. Central antigo responde 415
// a este Content-Type e o PC reenvia o mesmo evento como JSON, sem a foto.
$evidenceImageUpload = null;
if ($requestContentType === "image/jpeg") {
    $uploadedEvent = json_decode(
        (string) base64_decode((string) ($_SERVER["HTTP_X_TRACE_EVENT"] ?? ""), true),
        true,
    );
    $uploadedBytes = file_get_contents("php://input", false, null, 0, 10 * 1024 * 1024 + 1);
    $uploadedPayload = is_array($uploadedEvent["payload"] ?? null) ? $uploadedEvent["payload"] : [];
    if (
        !is_array($uploadedEvent)
        || ($uploadedPayload["action"] ?? "") !== "KEYENCE_IMAGEM_EVIDENCIA_RECEBIDA"
        || !is_string($uploadedBytes) || $uploadedBytes === "" || strlen($uploadedBytes) > 10 * 1024 * 1024
    ) {
        responder_json(["error" => "Foto de evidência sincronizada inválida."], 422);
    }
    $evidenceImageUpload = [
        "event" => $uploadedEvent,
        "event_uuid" => strtolower(trim((string) ($uploadedEvent["event_uuid"] ?? ""))),
        "bytes" => $uploadedBytes,
    ];
}
$operationalEventsRepository = new RepositorioEventosOperacionaisSincronizados($pdo);
$evidenceStorageRoot = dirname(__DIR__, 3) . "/armazenamento";
// ===== Frente operacional (fim) =====
$manifestItemsRepository = new RepositorioItensRomaneioSincronizacao($pdo);
$auditEventsRepository = new RepositorioAuditoriaEventosSincronizacao($pdo);
$loadingEventsRepository = new RepositorioCarregamentosEventos($pdo);
$commandEventsRepository = new RepositorioComandosEventos($pdo);
$dalaEventsRepository = new RepositorioDalasEventos($pdo);
$productEventsRepository = new RepositorioProdutosEventos($pdo);
$manifestEventsRepository = new RepositorioRomaneiosEventos($pdo, $installationId);
$deviceStatusEventsRepository = new RepositorioStatusDispositivosEventos($pdo);
$userSyncRepository = new RepositorioUsuariosSincronizacao($pdo);
$loadingPreparationService = new ServicoPreparacaoCarregamentoSincronizado(
    $loadingEventsRepository,
    $dalaEventsRepository,
    $manifestEventsRepository,
    $manifestItemsRepository,
    $productEventsRepository,
);
if ($installationEquipmentId !== null) {
    $assignedEquipmentStatement = $pdo->prepare(
        "SELECT equipment_code FROM equipamentos
         WHERE id = :equipment_id AND company_id = :company_id LIMIT 1",
    );
    $assignedEquipmentStatement->execute([
        "equipment_id" => $installationEquipmentId,
        "company_id" => $companyId,
    ]);
    $assignedEquipmentCode = trim((string) ($assignedEquipmentStatement->fetchColumn() ?: ""));
    if ($assignedEquipmentCode === "") {
        responder_json([
            "error" => "A Dala vinculada a este PC não está cadastrada na empresa no servidor central.",
            "error_code" => "INSTALLATION_DALA_REQUIRED",
        ], 409);
    }
}
$payload = $evidenceImageUpload !== null ? $evidenceImageUpload["event"] : ler_json_da_requisicao();
$events = isset($payload["events"]) && is_array($payload["events"])
    ? $payload["events"]
    : [$payload];
$processed = 0;
$ignored = 0;
$mappings = [];
// [produtos] Conflitos de SKU/código de barras aceitos com aviso (não prendem a fila).
$productWarnings = [];
if ($events === []) {
    responder_json(["error" => "Nenhum evento de sincronização foi informado."], 422);
}
foreach ($events as $event) {
    if (!is_array($event)) {
        responder_json(["error" => "Evento de sincronização inválido."], 422);
    }
}
if ($installationEquipmentId === null) {
    // Uma exclusão aplicada limpa o vínculo do PC. Se a resposta se perder,
    // aceite o reenvio já auditado antes de exigir novamente uma Dala ativa.
    $remainingEvents = [];
    $existingActions = $auditEventsRepository->buscarAcoesPorUuid(
        $companyId,
        array_map(static fn (array $event): string => trim((string) ($event["event_uuid"] ?? "")), $events),
    );
    foreach ($events as $event) {
        $eventUuid = trim((string) ($event["event_uuid"] ?? ""));
        $eventCompanyId = filter_var($event["company_id"] ?? null, FILTER_VALIDATE_INT);
        $eventPayload = is_array($event["payload"] ?? null) ? $event["payload"] : [];
        if (
            ($eventPayload["action"] ?? "") === "DALA_EXCLUIDA"
            && preg_match('/^[a-f0-9-]{16,80}$/i', $eventUuid)
            && $eventCompanyId !== false
            && (int) $eventCompanyId === $companyId
        ) {
            if (($existingActions[strtolower($eventUuid)] ?? null) === "DALA_EXCLUIDA") {
                $ignored++;
                continue;
            }
        }
        $remainingEvents[] = $event;
    }
    $events = $remainingEvents;
    if ($events === []) {
        responder_json(["data" => ["processed" => 0, "ignored" => $ignored, "mappings" => []]]);
    }
    if (!$allowFirstDalaLink) {
        responder_json([
            "error" => "Esta instalação antiga tem várias Dalas possíveis. A Master deve vincular a Dala correta ao PC antes da sincronização.",
            "error_code" => "INSTALLATION_DALA_REQUIRED",
        ], 409);
    }
    $registrationIndex = null;
    foreach ($events as $index => $event) {
        $eventPayload = is_array($event["payload"] ?? null) ? $event["payload"] : [];
        if (($eventPayload["action"] ?? "") === "DALA_CADASTRADA") {
            $registrationIndex = $index;
            break;
        }
    }
    if ($registrationIndex === null) {
        responder_json([
            "error" => "Este PC aguarda o primeiro cadastro de sua Dala local.",
            "error_code" => "INSTALLATION_DALA_REQUIRED",
        ], 409);
    }
    if ($registrationIndex > 0) {
        $registrationEvent = $events[$registrationIndex];
        array_splice($events, $registrationIndex, 1);
        array_unshift($events, $registrationEvent);
    }
}
$upsertEquipment = static function (int $companyId, array $data) use (&$installationEquipmentId, &$assignedEquipmentCode, $installationId, $dalaEventsRepository, $pdo): int {
    $equipment = $dalaEventsRepository->salvarDalaVinculada(
        $companyId,
        $installationId,
        $installationEquipmentId,
        $assignedEquipmentCode,
        $data,
    );
    $installationEquipmentId = $equipment["id"];
    $assignedEquipmentCode = $equipment["code"];
    InicializadorAcoesDala::garantir($pdo, $companyId, $installationEquipmentId);
    return $installationEquipmentId;
};

$deleteEquipment = static function (int $companyId, array $data) use (&$installationEquipmentId, &$assignedEquipmentCode, $installationId, $dalaEventsRepository): int {
    $code = trim((string) ($data["equipment_code"] ?? ""));
    $previousCode = trim((string) ($data["previous_equipment_code"] ?? ""));
    if ($code !== $assignedEquipmentCode && $previousCode !== $assignedEquipmentCode) {
        throw new RuntimeException("O PC industrial tentou excluir uma Dala que não está vinculada a ele.");
    }
    if ($installationEquipmentId === null) {
        return 0;
    }
    $equipmentId = $installationEquipmentId;
    $dalaEventsRepository->excluirDalaVinculada($companyId, $installationId, $equipmentId);
    $installationEquipmentId = null;
    $assignedEquipmentCode = "";
    return $equipmentId;
};

$findEquipment = static function (int $companyId, array $data) use (&$installationEquipmentId, &$assignedEquipmentCode, $dalaEventsRepository): int {
    return $dalaEventsRepository->obterIdDalaVinculada(
        $companyId,
        $installationEquipmentId,
        $assignedEquipmentCode,
        $data,
    );
};

$resolveLoadingId = static function (int $companyId, int $candidateId, int $sourceId = 0) use ($installationId, &$installationEquipmentId, $loadingEventsRepository): ?int {
    return $loadingEventsRepository->localizar(
        $companyId,
        $installationId,
        $installationEquipmentId,
        $candidateId,
        $sourceId,
    );
};
// Frente operacional: carregamento central do evento pelo id remoto (PC novo)
// ou pelo id local do PC (PC antigo, que não envia remote_carregamento_id).
$resolveEventLoadingId = static function (int $companyId, array $data, int $fallbackSourceId = 0) use ($resolveLoadingId): ?int {
    $remoteId = filter_var($data["remote_carregamento_id"] ?? null, FILTER_VALIDATE_INT);
    $sourceId = filter_var($data["carregamento_id"] ?? $data["source_carregamento_id"] ?? null, FILTER_VALIDATE_INT);
    $remoteId = $remoteId !== false && $remoteId > 0 ? (int) $remoteId : 0;
    $sourceId = $sourceId !== false && $sourceId > 0 ? (int) $sourceId : $fallbackSourceId;
    return $remoteId > 0 || $sourceId > 0 ? $resolveLoadingId($companyId, $remoteId, $sourceId) : null;
};

$pdo->beginTransaction();
try {
    $knownEventActions = $auditEventsRepository->buscarAcoesPorUuid(
        $companyId,
        array_map(static fn (array $event): string => trim((string) ($event["event_uuid"] ?? "")), $events),
    );
    foreach ($events as $event) {
        $eventUuid = trim((string) ($event["event_uuid"] ?? ""));
        $eventCompanyId = filter_var($event["company_id"] ?? null, FILTER_VALIDATE_INT);
        if (!preg_match('/^[a-f0-9-]{16,80}$/i', $eventUuid) || $eventCompanyId === false || (int) $eventCompanyId !== $companyId) {
            throw new RuntimeException("Evento de sincronização inválido.");
        }
        $eventPayload = is_array($event["payload"] ?? null) ? $event["payload"] : [];
        $action = trim((string) ($eventPayload["action"] ?? ""));
        $data = is_array($eventPayload["data"] ?? null) ? $eventPayload["data"] : [];
        $entityType = trim((string) ($event["aggregate_type"] ?? $eventPayload["entity_type"] ?? "sincronizacao"));
        $entityId = (int) ($event["aggregate_id"] ?? $eventPayload["entity_id"] ?? 0);
        if ($installationEquipmentId === null && $action !== "DALA_CADASTRADA") {
            throw new RuntimeException("O PC precisa sincronizar primeiro o cadastro de sua Dala.");
        }
        $isReplaySafeEvent = in_array($action, [
            "DALA_CADASTRADA",
            "DALA_ATUALIZADA",
            "DALA_EXCLUIDA",
            "PRODUTO_CADASTRADO",
            "PRODUTO_ATUALIZADO",
            "PRODUTO_EXCLUIDO",
            "ROMANEIO_CRIADO",
            "ROMANEIO_ATUALIZADO",
            "ROMANEIO_CANCELADO",
            "ROMANEIO_FINALIZADO",
            "CARREGAMENTO_PREPARADO",
            "CARREGAMENTO_DALA_DESVINCULADO",
            "CARREGAMENTO_DALA_VINCULADO",
            "ESTADO_CARREGAMENTO_ALTERADO",
            "CARREGAMENTO_FINALIZADO",
            "CARREGAMENTO_CANCELADO",
            "USUARIO_CRIADO",
            "USUARIO_ATUALIZADO",
            "SENSOR_EVENTO_RECEBIDO",
            "LEITURA_REGISTRADA",
            "LEITURA_ERRO_SUBSTITUIDA",
            "PULSO_EXTRA_IGNORADO",
            "EXCESSO_DETECTADO",
            "PARADA_PRODUTO_INCORRETO",
            "REMOCAO_UNIDADE_E_PARADA_FISICA_CONFIRMADAS",
            "COTA_PRODUTO_ATINGIDA",
            "PARADA_FISICA_META_PRODUTO_CONFIRMADA",
            "QUANTIDADE_PLANEJADA_ATINGIDA",
            "PARADA_FISICA_META_ROMANEIO_CONFIRMADA",
        ], true);
        // Frente operacional: tratadores idempotentes por event_uuid, aplicados
        // também no reenvio de um evento que um Central antigo só auditou.
        $isReplaySafeEvent = $isReplaySafeEvent || in_array($action, [
            "OCORRENCIA_REGISTRADA",
            "FALHA_SEM_LEITURA",
            "PRODUTO_INCORRETO",
            "RETORNO_REGISTRADO",
            "ALERTA_FIM_CARGA",
            "IMAGEM_EVIDENCIA_SOLICITADA",
            "EVIDENCIA_SEM_LEITURA_SOLICITADA",
            "PRODUTO_INCORRETO_EVIDENCIA_SOLICITADA",
            "KEYENCE_IMAGEM_EVIDENCIA_RECEBIDA",
            "IMAGEM_EVIDENCIA_EXPIRADA",
        ], true);
        $eventKey = strtolower($eventUuid);
        $replay = array_key_exists($eventKey, $knownEventActions);
        if ($replay && $action === "DALA_EXCLUIDA") {
            $ignored++;
            continue;
        }
        if ($replay && !$isReplaySafeEvent) {
            $ignored++;
            continue;
        }

        if (in_array($action, ["DALA_CADASTRADA", "DALA_ATUALIZADA"], true)) {
            $entityId = $upsertEquipment($companyId, $data);
        }

        if ($action === "DALA_EXCLUIDA") {
            $entityId = $deleteEquipment($companyId, $data);
        }

        if (in_array($action, ["PRODUTO_CADASTRADO", "PRODUTO_ATUALIZADO"], true)) {
            $entityId = $productEventsRepository->salvar($companyId, $data);
            // [produtos] O PC grava o id do Central no produto local e deixa de
            // depender do SKU para casar o produto no instantâneo. PC antigo
            // ignora a chave product_id.
            $mappings[] = [
                "event_uuid" => $eventUuid,
                "aggregate_type" => $entityType,
                "aggregate_id" => (int) ($event["aggregate_id"] ?? 0),
                "local" => ["product_id" => (int) ($event["aggregate_id"] ?? 0)],
                "remote" => ["product_id" => $entityId],
            ];
            foreach ($productEventsRepository->consumirAvisos() as $productWarning) {
                $productWarnings[] = $productWarning;
            }
        }

        if ($action === "PRODUTO_EXCLUIDO") {
            $entityId = $productEventsRepository->excluir($companyId, $data, $entityId);
            foreach ($productEventsRepository->consumirAvisos() as $productWarning) {
                $productWarnings[] = $productWarning;
            }
        }

        if (in_array($action, ["ROMANEIO_CRIADO", "ROMANEIO_ATUALIZADO", "ROMANEIO_CANCELADO"], true)) {
            $manifest = $manifestEventsRepository->salvarRomaneio($companyId, $entityId, $data);
            $truck = null;
            if (!empty($manifest["locked"])) {
                // [romaneios] Romaneio reatribuído a outro PC: a cópia antiga deste
                // PC não altera caminhão, itens nem cancela a operação do novo PC.
                $event["central_ignored"] = "ROMANEIO_REATRIBUIDO_A_OUTRO_PC";
            } elseif (is_array($data["truck"] ?? null)) {
                $truck = $manifestEventsRepository->salvarCaminhao((int) $manifest["id"], $data["truck"]);
            }
            if ($truck !== null && isset($data["items"]) && is_array($data["items"])) {
                $manifestItemsRepository->substituirItens(
                    $companyId,
                    (int) $manifest["id"],
                    (int) $truck["id"],
                    $data["items"],
                    [$productEventsRepository, "salvarVarios"],
                );
            }
            $entityId = (int) $manifest["id"];
            if ($action === "ROMANEIO_CANCELADO" && empty($manifest["locked"])) {
                $loadingEventsRepository->finalizarPorRomaneio($companyId, (int) $manifest["id"]);
            }
            $mappings[] = [
                "event_uuid" => $eventUuid,
                "aggregate_type" => $entityType,
                "aggregate_id" => (int) ($event["aggregate_id"] ?? 0),
                "local" => [
                    "romaneio_id" => (int) ($event["aggregate_id"] ?? 0),
                    "truck_id" => is_array($data["truck"] ?? null) ? (int) ($data["truck"]["source_truck_id"] ?? 0) : 0,
                ],
                "remote" => [
                    "romaneio_id" => (int) $manifest["id"],
                    "truck_id" => $truck === null ? 0 : (int) $truck["id"],
                ],
            ];
        }

        if ($action === "CARREGAMENTO_PREPARADO") {
            $loading = $loadingPreparationService->preparar(
                $companyId,
                $installationId,
                $installationEquipmentId,
                $assignedEquipmentCode,
                $entityId,
                $data,
            );
            $entityId = (int) $loading["id"];
            if (!empty($loading["conflict"])) {
                // [romaneios] Mesmo romaneio/caminhão já ativo em outra Dala: o
                // carregamento deste PC nasce encerrado e a recusa fica auditada.
                $event["central_ignored"] = (string) ($loading["ignored_reason"] ?? "CAMINHAO_JA_EM_CARREGAMENTO_EM_OUTRA_DALA");
            }
            // O PC pode reenviar CARREGAMENTO_PREPARADO depois do ROMANEIO_CANCELADO
            // (fila fora de ordem). Sem isto o carregamento ficava "PREPARANDO" para
            // sempre na central, contando como ativo e travando o deploy.
            $cancelledManifest = $pdo->prepare(
                "SELECT 1 FROM romaneios WHERE id = :id AND company_id = :company_id AND status = 'CANCELADO' LIMIT 1",
            );
            $cancelledManifest->execute(["id" => (int) $loading["manifest_id"], "company_id" => $companyId]);
            if ($cancelledManifest->fetchColumn()) {
                $loadingEventsRepository->finalizarPorRomaneio($companyId, (int) $loading["manifest_id"]);
            }
            $mappings[] = [
                "event_uuid" => $eventUuid,
                "aggregate_type" => $entityType,
                "aggregate_id" => (int) ($event["aggregate_id"] ?? 0),
                "local" => [
                    "carregamento_id" => (int) ($event["aggregate_id"] ?? 0),
                    "romaneio_id" => (int) ($data["romaneio_id"] ?? 0),
                    "truck_id" => (int) ($data["truck_id"] ?? ($data["truck"]["source_truck_id"] ?? 0)),
                    "equipment_id" => (int) ($data["equipment_id"] ?? 0),
                ],
                "remote" => [
                    "carregamento_id" => (int) $loading["id"],
                    "romaneio_id" => (int) $loading["manifest_id"],
                    "truck_id" => (int) $loading["truck_id"],
                    "equipment_id" => (int) $loading["equipment_id"],
                ],
            ];
        }

        if (in_array($action, ["CARREGAMENTO_DALA_DESVINCULADO", "CARREGAMENTO_DALA_VINCULADO"], true)) {
            $remoteLoadingId = filter_var($data["remote_carregamento_id"] ?? null, FILTER_VALIDATE_INT);
            $candidateLoadingId = $remoteLoadingId !== false && $remoteLoadingId > 0
                ? (int) $remoteLoadingId
                : 0;
            $loadingId = $resolveLoadingId(
                $companyId,
                $candidateLoadingId,
                (int) ($data["source_carregamento_id"] ?? $entityId),
            );
            if ($loadingId > 0) {
                // [romaneios] Evento atrasado não reabre carregamento encerrado no central.
                $applied = true;
                if ($action === "CARREGAMENTO_DALA_DESVINCULADO") {
                    $applied = $loadingEventsRepository->desvincularDala($companyId, $loadingId);
                } else {
                    $equipmentId = $findEquipment($companyId, $data);
                    if ($equipmentId) {
                        $applied = $loadingEventsRepository->vincularDala($companyId, $loadingId, $equipmentId);
                    }
                }
                if (!$applied) {
                    $event["central_ignored"] = "CARREGAMENTO_JA_FINALIZADO_NO_CENTRAL";
                }
                $entityId = $loadingId;
            }
        }

        if ($action === "ROMANEIO_FINALIZADO") {
            $sourceManifestId = filter_var($data["source_romaneio_id"] ?? $entityId, FILTER_VALIDATE_INT);
            $remoteManifestId = filter_var($data["remote_romaneio_id"] ?? null, FILTER_VALIDATE_INT);
            if ($sourceManifestId === false || (int) $sourceManifestId < 1) {
                throw new RuntimeException("Identificador do romaneio finalizado é inválido.");
            }
            $manifestEventsRepository->finalizarRomaneio(
                $companyId,
                (int) $sourceManifestId,
                $remoteManifestId !== false && $remoteManifestId !== null && (int) $remoteManifestId > 0
                    ? (int) $remoteManifestId : null,
            );
        }

        if ($action === "ESTADO_CARREGAMENTO_ALTERADO") {
            $remoteLoadingId = filter_var($data["remote_carregamento_id"] ?? null, FILTER_VALIDATE_INT);
            $state = strtoupper(trim((string) ($data["state"] ?? "")));
            if (in_array($state, ["AGUARDANDO", "PREPARANDO", "CARREGANDO", "PAUSADO", "FINALIZANDO", "EMERGENCIA"], true)) {
                $loadingId = $resolveLoadingId(
                    $companyId,
                    $remoteLoadingId !== false && $remoteLoadingId > 0 ? (int) $remoteLoadingId : 0,
                    (int) ($data["source_carregamento_id"] ?? $entityId),
                );
                if ($loadingId !== null) {
                    if (filter_var($data["local_state_unchanged"] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                        // Pausa remota sobre PC já pausado (ServicoGatewayClp):
                        // só tira o central de CARREGANDO; não reabre carga encerrada.
                        if ($state === "PAUSADO" && $loadingEventsRepository->pausarSeEmOperacao($companyId, $loadingId)) {
                            $manifestEventsRepository->sincronizarStatusCarregamento($companyId, $loadingId, $state);
                        }
                    } else {
                        $loadingEventsRepository->atualizarEstado($companyId, $loadingId, $state)
                            ? $manifestEventsRepository->sincronizarStatusCarregamento($companyId, $loadingId, $state)
                            // [romaneios] Evento atrasado do PC sobre carregamento que o
                            // central já encerrou ou cancelou: não reabre e fica auditado.
                            : ($event["central_ignored"] = "CARREGAMENTO_JA_FINALIZADO_NO_CENTRAL");
                    }
                    $entityId = $loadingId;
                }
            }
        }

        if ($action === "CARREGAMENTO_FINALIZADO") {
            $remoteLoadingId = filter_var($data["remote_carregamento_id"] ?? null, FILTER_VALIDATE_INT);
            $loadingId = $resolveLoadingId(
                $companyId,
                $remoteLoadingId !== false && $remoteLoadingId > 0 ? (int) $remoteLoadingId : 0,
                (int) ($data["source_carregamento_id"] ?? $entityId),
            );
            if ($loadingId !== null) {
                $loadingEventsRepository->finalizar($companyId, $loadingId);
                $manifestFinalized = array_key_exists("romaneio_finalizado", $data)
                    ? filter_var($data["romaneio_finalizado"], FILTER_VALIDATE_BOOLEAN)
                    : (array_key_exists("romaneio_pronto_para_encerrar", $data)
                        ? filter_var($data["romaneio_pronto_para_encerrar"], FILTER_VALIDATE_BOOLEAN)
                        : null);
                $manifestEventsRepository->sincronizarStatusCarregamento(
                    $companyId,
                    $loadingId,
                    "FINALIZADO",
                    $manifestFinalized,
                );
                $entityId = $loadingId;
            }
        }

        if ($action === "CARREGAMENTO_CANCELADO") {
            // Carregamento cancelado no PC (romaneio cancelado com carga em
            // andamento): fecha também no Central, senão fica ativo para sempre.
            $remoteLoadingId = filter_var($data["remote_carregamento_id"] ?? null, FILTER_VALIDATE_INT);
            $loadingId = $resolveLoadingId(
                $companyId,
                $remoteLoadingId !== false && $remoteLoadingId > 0 ? (int) $remoteLoadingId : 0,
                (int) ($data["source_carregamento_id"] ?? $entityId),
            );
            if ($loadingId !== null) {
                $loadingEventsRepository->finalizar($companyId, $loadingId);
                $entityId = $loadingId;
            }
        }

        // --- Usuários (PC -> Central) -------------------------------------
        if (in_array($action, ["USUARIO_CRIADO", "USUARIO_ATUALIZADO", "SENHA_ATUALIZADA"], true)) {
            // CRIADO nunca altera conta existente; ATUALIZADO/SENHA só em conta
            // ligada a este PC, só nos campos alterados e só a partir da versão
            // atual. Nunca administrador nem outra empresa. Payload de PC
            // antigo (sem e-mail/hash/versão) é aceito sem aplicar nada.
            $userSync = $userSyncRepository->aplicarEventoDoPc(
                $companyId,
                $installationId,
                $action,
                $data,
                (int) ($event["aggregate_id"] ?? 0),
                $replay,
            );
            if ($userSync["entity_id"] > 0) {
                $entityId = $userSync["entity_id"];
            }
            if ($userSync["mapping"] !== null) {
                $mappings[] = array_merge([
                    "event_uuid" => $eventUuid,
                    "aggregate_type" => $entityType,
                    "aggregate_id" => (int) ($event["aggregate_id"] ?? 0),
                ], $userSync["mapping"]);
            }
            $event["sync_result"] = $userSync["resultado"];
            if (str_starts_with($userSync["resultado"], "conflito") || str_starts_with($userSync["resultado"], "recusado")) {
                error_log("Dallogix Trace [sincronizacao.usuarios]: evento {$eventUuid} {$action} {$userSync["resultado"]}.");
            }
            if (is_array($event["payload"]["data"] ?? null) && array_key_exists("password_hash", $event["payload"]["data"])) {
                // A auditoria não guarda o hash da senha.
                $event["payload"]["data"]["password_hash"] = "[redigido]";
            }
        }
        // --- fim Usuários ---------------------------------------------------

        if (in_array($action, ["REMOCAO_UNIDADE_E_PARADA_FISICA_CONFIRMADAS", "PARADA_FISICA_META_PRODUTO_CONFIRMADA", "PARADA_FISICA_META_ROMANEIO_CONFIRMADA"], true)) {
            $sourceLoadingId = (int) ($data["carregamento_id"] ?? $entityId);
            $remoteLoadingId = filter_var($data["remote_carregamento_id"] ?? null, FILTER_VALIDATE_INT);
            $loadingId = $resolveLoadingId(
                $companyId,
                $remoteLoadingId !== false && $remoteLoadingId > 0 ? (int) $remoteLoadingId : 0,
                $sourceLoadingId,
            );
            if ($loadingId === null) {
                throw new RuntimeException("Não foi possível localizar o carregamento da confirmação da parada.");
            }
            $stopReason = strtoupper(trim((string) ($data["stop_reason"] ?? "")));
            if (in_array($stopReason, ["PRODUTO_INCORRETO", "EXCESSO", "COTA_PRODUTO_ATINGIDA", "COTA_ROMANEIO_ATINGIDA"], true)) {
                // No PC, produto incorreto substitui cota e excesso e a
                // confirmação limpa o único motivo guardado. Se o central ainda
                // tiver o motivo substituído, ele também foi confirmado.
                $supersededReasons = $stopReason === "PRODUTO_INCORRETO"
                    ? " OR stop_reason IN ('EXCESSO', 'COTA_PRODUTO_ATINGIDA', 'COTA_ROMANEIO_ATINGIDA')"
                    : "";
                $clearStop = $pdo->prepare(
                    "UPDATE carregamentos SET stop_reason = NULL, operator_alert = NULL
                     WHERE id = :id AND company_id = :company_id AND state = 'PAUSADO'
                       AND (stop_reason = :stop_reason{$supersededReasons})",
                );
                $clearStop->execute([
                    "id" => $loadingId,
                    "company_id" => $companyId,
                    "stop_reason" => $stopReason,
                ]);
            }
            $entityId = $loadingId;
        }

        if (in_array($action, ["EXCESSO_DETECTADO", "PARADA_PRODUTO_INCORRETO", "COTA_PRODUTO_ATINGIDA", "QUANTIDADE_PLANEJADA_ATINGIDA"], true)
            && ($action !== "QUANTIDADE_PLANEJADA_ATINGIDA" || ($data["stop_reason"] ?? null) === "COTA_ROMANEIO_ATINGIDA")) {
            $sourceLoadingId = (int) ($data["carregamento_id"] ?? $data["source_carregamento_id"] ?? $entityId);
            $remoteLoadingId = filter_var($data["remote_carregamento_id"] ?? null, FILTER_VALIDATE_INT);
            $loadingId = $resolveLoadingId(
                $companyId,
                $remoteLoadingId !== false && $remoteLoadingId > 0 ? (int) $remoteLoadingId : 0,
                $sourceLoadingId,
            );
            if ($loadingId === null) {
                throw new RuntimeException("Não foi possível localizar o carregamento da parada por divergência.");
            }

            $defaultReason = match ($action) {
                "PARADA_PRODUTO_INCORRETO" => "PRODUTO_INCORRETO",
                "COTA_PRODUTO_ATINGIDA" => "COTA_PRODUTO_ATINGIDA",
                "QUANTIDADE_PLANEJADA_ATINGIDA" => "COTA_ROMANEIO_ATINGIDA",
                default => "EXCESSO",
            };
            $stopReason = strtoupper(trim((string) ($data["stop_reason"] ?? $defaultReason)));
            if (!in_array($stopReason, ["PRODUTO_INCORRETO", "EXCESSO", "COTA_PRODUTO_ATINGIDA", "COTA_ROMANEIO_ATINGIDA"], true)) {
                $stopReason = $defaultReason;
            }
            $operatorAlert = trim((string) ($data["operator_alert"] ?? ""));
            if ($operatorAlert === "") {
                $operatorAlert = match ($stopReason) {
                    "PRODUTO_INCORRETO" => "Produto fora do romaneio. Verifique a parada física no PC industrial, remova a unidade e confirme antes de retomar.",
                    "COTA_PRODUTO_ATINGIDA" => "Meta do produto atingida. Confirme a parada física antes de continuar com outro produto.",
                    "COTA_ROMANEIO_ATINGIDA" => "Quantidade prevista atingida. Confirme a parada física e confira as leituras e fotos antes de finalizar.",
                    default => "Quantidade excedida detectada pelo sensor. Verifique a parada física no PC industrial, remova a unidade excedente e confirme antes de retomar.",
                };
            }
            // Mesma prioridade do PC (ServicoComandoClp::solicitarParadaPorDivergencia):
            // produto incorreto substitui cota e excesso. Sem ela o central
            // guardava a cota antiga, recusava a parada seguinte e o instantâneo
            // devolvia CARREGANDO ao PC com a esteira parada.
            $supersededReasons = $stopReason === "PRODUTO_INCORRETO"
                ? " OR stop_reason IN ('EXCESSO', 'COTA_PRODUTO_ATINGIDA', 'COTA_ROMANEIO_ATINGIDA')"
                : "";
            $pauseLoading = $pdo->prepare(
                "UPDATE carregamentos
                 SET state = 'PAUSADO', stop_reason = :stop_reason_set, operator_alert = :operator_alert
                 WHERE id = :id AND company_id = :company_id
                   AND state IN ('CARREGANDO', 'FINALIZANDO', 'PAUSADO')
                   AND (stop_reason IS NULL OR stop_reason = :stop_reason_match{$supersededReasons})",
            );
            $pauseLoading->execute([
                "stop_reason_set" => $stopReason,
                "stop_reason_match" => $stopReason,
                "operator_alert" => $operatorAlert,
                "id" => $loadingId,
                "company_id" => $companyId,
            ]);
            if ($pauseLoading->rowCount() > 0) {
                $manifestEventsRepository->sincronizarStatusCarregamento($companyId, $loadingId, "PAUSADO");
            }
            $entityId = $loadingId;
        }

        if ($action === "SENSOR_EVENTO_RECEBIDO") {
            $sourceLoadingId = (int) ($data["carregamento_id"] ?? $entityId);
            $remoteLoadingId = filter_var($data["remote_carregamento_id"] ?? null, FILTER_VALIDATE_INT);
            $loadingId = $resolveLoadingId(
                $companyId,
                $remoteLoadingId !== false && $remoteLoadingId > 0 ? (int) $remoteLoadingId : 0,
                $sourceLoadingId,
            );
            if ($loadingId === null) {
                throw new RuntimeException("Não foi possível localizar o carregamento do evento de sensor sincronizado.");
            }
            $lockLoading = $pdo->prepare(
                "SELECT id FROM carregamentos WHERE id = :loading_id AND company_id = :company_id LIMIT 1 FOR UPDATE",
            );
            $lockLoading->execute(["loading_id" => $loadingId, "company_id" => $companyId]);
            if ($lockLoading->fetchColumn() === false) {
                throw new RuntimeException("O carregamento do evento de sensor não pertence à empresa sincronizada.");
            }

            $equipmentId = $findEquipment($companyId, $data);
            $sensorEventUuid = trim((string) ($data["event_uuid"] ?? ""));
            if (!preg_match('/^[a-f0-9-]{36}$/i', $sensorEventUuid)) {
                throw new RuntimeException("O evento de sensor contém um identificador inválido.");
            }

            $detectedAtInput = trim((string) ($data["detected_at"] ?? ""));
            $detectedAt = preg_match(
                '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/',
                $detectedAtInput,
            ) === 1 ? str_replace("T", " ", $detectedAtInput) : null;
            if ($detectedAtInput !== "" && $detectedAt === null) {
                throw new RuntimeException("O horário de detecção do sensor é inválido.");
            }

            $deviceDetectedAtInput = trim((string) ($data["device_detected_at"] ?? ""));
            $deviceDetectedAt = null;
            if ($deviceDetectedAtInput !== "") {
                if (preg_match(
                    '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/',
                    $deviceDetectedAtInput,
                ) !== 1) {
                    throw new RuntimeException("O horário informado pelo dispositivo é inválido.");
                }
                $deviceDetectedAt = str_replace("T", " ", $deviceDetectedAtInput);
            }

            $eventAtEpochMs = filter_var($data["event_at_epoch_ms"] ?? null, FILTER_VALIDATE_INT);
            if ($eventAtEpochMs === false || $eventAtEpochMs === null || (int) $eventAtEpochMs < 1) {
                if ($deviceDetectedAt !== null) {
                    $eventAtEpochMs = trace_sql_datetime_to_epoch_ms($deviceDetectedAt);
                } elseif ($detectedAt !== null) {
                    $serverDetectedAt = new DateTimeImmutable($detectedAt, new DateTimeZone("UTC"));
                    $eventAtEpochMs = (int) round((float) $serverDetectedAt->format("U.u") * 1000);
                } else {
                    $eventAtEpochMs = (int) round(microtime(true) * 1000);
                }
            } else {
                $eventAtEpochMs = (int) $eventAtEpochMs;
            }
            $sourceCountsTowardPlan = array_key_exists("conta_na_meta", $data)
                ? filter_var($data["conta_na_meta"], FILTER_VALIDATE_BOOLEAN)
                : true;
            $countsTowardPlan = $sourceCountsTowardPlan
                && !ServicoPausasCarregamento::estaNaPausa($pdo, $loadingId, $eventAtEpochMs);

            $debounceMs = filter_var($data["debounce_ms"] ?? 400, FILTER_VALIDATE_INT);
            if ($debounceMs === false || (int) $debounceMs < 0 || (int) $debounceMs > 5000) {
                throw new RuntimeException("O intervalo de debounce do sensor é inválido.");
            }

            $findSensorEvent = $pdo->prepare(
                "SELECT id, carregamento_id, equipment_id, conta_na_meta FROM eventos_sensor
                 WHERE event_uuid = :event_uuid LIMIT 1",
            );
            $findSensorEvent->execute(["event_uuid" => $sensorEventUuid]);
            $existingSensorEvent = $findSensorEvent->fetch(PDO::FETCH_ASSOC);
            if ($existingSensorEvent === false) {
                try {
                    $insertSensorEvent = $pdo->prepare(
                        "INSERT INTO eventos_sensor
                         (carregamento_id, equipment_id, event_uuid, detected_at, device_detected_at,
                          event_at_epoch_ms, conta_na_meta_origem, conta_na_meta, debounce_ms)
                         VALUES (:loading_id, :equipment_id, :event_uuid, COALESCE(:detected_at, NOW(3)),
                                 :device_detected_at, :event_at_epoch_ms, :conta_na_meta_origem,
                                 :conta_na_meta, :debounce_ms)",
                    );
                    $insertSensorEvent->execute([
                        "loading_id" => $loadingId,
                        "equipment_id" => $equipmentId,
                        "event_uuid" => $sensorEventUuid,
                        "detected_at" => $detectedAt,
                        "device_detected_at" => $deviceDetectedAt,
                        "event_at_epoch_ms" => $eventAtEpochMs,
                        "conta_na_meta_origem" => $sourceCountsTowardPlan ? 1 : 0,
                        "conta_na_meta" => $countsTowardPlan ? 1 : 0,
                        "debounce_ms" => (int) $debounceMs,
                    ]);
                    $sensorEventId = (int) $pdo->lastInsertId();
                    $existingSensorEvent = [
                        "id" => $sensorEventId,
                        "carregamento_id" => $loadingId,
                        "equipment_id" => $equipmentId,
                        "conta_na_meta" => $countsTowardPlan ? 1 : 0,
                    ];
                } catch (PDOException $exception) {
                    if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                        throw $exception;
                    }
                    $reloadSensorEvent = $pdo->prepare(
                        "SELECT id, carregamento_id, equipment_id, conta_na_meta FROM eventos_sensor
                         WHERE event_uuid = :event_uuid LIMIT 1 FOR UPDATE",
                    );
                    $reloadSensorEvent->execute(["event_uuid" => $sensorEventUuid]);
                    $existingSensorEvent = $reloadSensorEvent->fetch(PDO::FETCH_ASSOC);
                    if ($existingSensorEvent === false) {
                        throw $exception;
                    }
                    $sensorEventId = (int) $existingSensorEvent["id"];
                }
            } else {
                $sensorEventId = (int) $existingSensorEvent["id"];
            }
            if (
                (int) $existingSensorEvent["carregamento_id"] !== $loadingId
                || (int) $existingSensorEvent["equipment_id"] !== $equipmentId
            ) {
                throw new RuntimeException("O identificador do evento de sensor já pertence a outra operação.");
            }
            if (!$countsTowardPlan && (int) $existingSensorEvent["conta_na_meta"] === 1) {
                $markUncounted = $pdo->prepare(
                    "UPDATE eventos_sensor SET conta_na_meta_origem = :origin, conta_na_meta = 0 WHERE id = :id",
                );
                $markUncounted->execute([
                    "origin" => $sourceCountsTowardPlan ? 1 : 0,
                    "id" => $sensorEventId,
                ]);
                ServicoPausasCarregamento::reclassificarPassagens($pdo, $loadingId);
            }

            // Corrige também leituras recebidas antes da passagem quando a fila
            // local precisou reenviar eventos fora da ordem original.
            $linkReadings = $pdo->prepare(
                "UPDATE leituras l
                 JOIN logs_auditoria a
                   ON a.company_id = l.company_id AND a.action = 'LEITURA_REGISTRADA'
                  AND a.entity_type = 'leitura' AND a.entity_id = l.id
                 SET l.sensor_event_id = :sensor_event_id,
                     l.conta_na_meta = :conta_na_meta
                 WHERE l.company_id = :company_id AND l.carregamento_id = :loading_id
                   AND l.sensor_event_id IS NULL
                   AND JSON_UNQUOTE(JSON_EXTRACT(a.metadata, '$.payload.data.sensor_event_uuid')) = :sensor_event_uuid",
            );
            $linkReadings->execute([
                "sensor_event_id" => $sensorEventId,
                "company_id" => $companyId,
                "loading_id" => $loadingId,
                "sensor_event_uuid" => $sensorEventUuid,
                "conta_na_meta" => $countsTowardPlan ? 1 : 0,
            ]);
            // Leitura recebida antes da passagem que já disse que a origem tirou
            // esta passagem da meta (saca a mais): vale mesmo se a passagem veio
            // com a projeção anterior, ainda contando.
            $excludeBySourceReading = $pdo->prepare(
                "UPDATE eventos_sensor s
                 SET s.conta_na_meta_origem = 0, s.conta_na_meta = 0
                 WHERE s.id = :sensor_event_id AND EXISTS (
                     SELECT 1 FROM leituras l
                     JOIN logs_auditoria a
                       ON a.company_id = l.company_id
                      AND a.action IN ('LEITURA_REGISTRADA', 'LEITURA_ERRO_SUBSTITUIDA')
                      AND a.entity_type = 'leitura' AND a.entity_id = l.id
                     WHERE l.sensor_event_id = s.id AND l.company_id = :company_id
                       AND (JSON_UNQUOTE(JSON_EXTRACT(a.metadata, '$.payload.data.physical_excess')) IN ('true', '1')
                         OR JSON_UNQUOTE(JSON_EXTRACT(a.metadata, '$.payload.data.sensor_conta_na_meta_origem')) IN ('false', '0'))
                 )",
            );
            $excludeBySourceReading->execute([
                "sensor_event_id" => $sensorEventId,
                "company_id" => $companyId,
            ]);
            ServicoPausasCarregamento::reclassificarPassagens($pdo, $loadingId);
            $entityId = $sensorEventId;
        }

        if ($action === "LEITURA_REGISTRADA") {
            $readingResult = strtoupper(trim((string) ($data["result"] ?? "")));
            $validResults = ["VALIDO", "PRODUTO_INCORRETO", "SEM_LEITURA", "RETORNO", "EXCESSO"];
            if (!in_array($readingResult, $validResults, true)) {
                throw new RuntimeException("O evento de leitura contém um resultado inválido.");
            }

            $sourceLoadingId = (int) ($data["carregamento_id"] ?? $entityId);
            $remoteLoadingId = filter_var($data["remote_carregamento_id"] ?? null, FILTER_VALIDATE_INT);
            $loadingId = $resolveLoadingId(
                $companyId,
                $remoteLoadingId !== false && $remoteLoadingId > 0 ? (int) $remoteLoadingId : 0,
                $sourceLoadingId,
            );
            if ($loadingId === null) {
                throw new RuntimeException("Não foi possível localizar o carregamento da leitura sincronizada.");
            }

            $readingCompanyStmt = $pdo->prepare(
                "SELECT company_id FROM carregamentos WHERE id = :id AND company_id = :company_id LIMIT 1",
            );
            $readingCompanyStmt->execute(["id" => $loadingId, "company_id" => $companyId]);
            $readingCompanyId = (int) ($readingCompanyStmt->fetchColumn() ?: 0);
            if ($readingCompanyId !== $companyId) {
                throw new RuntimeException("O carregamento da leitura não pertence à empresa sincronizada.");
            }

            $readingBarcode = isset($data["barcode"]) && $data["barcode"] !== ""
                ? (string) $data["barcode"] : null;
            $readingBarcodeForLookup = $readingBarcode === null
                ? null
                : ValidadorCodigoBarras::normalizarDuplicacaoGtin($readingBarcode);
            $sourceProductId = filter_var($data["product_id"] ?? null, FILTER_VALIDATE_INT);
            $readingProductId = null;
            if ($sourceProductId !== false && $sourceProductId > 0) {
                $productStmt = $pdo->prepare(
                    "SELECT id FROM produtos
                     WHERE company_id = :company_id AND remote_product_id = :source_product_id
                     LIMIT 1",
                );
                $productStmt->execute([
                    "company_id" => $readingCompanyId,
                    "source_product_id" => (int) $sourceProductId,
                ]);
                $resolvedProductId = $productStmt->fetchColumn();
                $readingProductId = $resolvedProductId !== false ? (int) $resolvedProductId : null;
            }
            if ($readingProductId === null && $readingBarcodeForLookup !== null) {
                $barcodeProduct = $pdo->prepare(
                    "SELECT product_id FROM codigos_produtos
                     WHERE company_id = :company_id AND barcode = :barcode LIMIT 1",
                );
                $barcodeProduct->execute([
                    "company_id" => $readingCompanyId,
                    "barcode" => $readingBarcodeForLookup,
                ]);
                $resolvedProductId = $barcodeProduct->fetchColumn();
                $readingProductId = $resolvedProductId !== false ? (int) $resolvedProductId : null;
            }

            // A instalação local pode ter identificado o produto, mas a busca
            // central pode falhar com HID que envia o mesmo GTIN duas vezes.
            // Nunca aceite VALIDO sem produto central associado: isso divergia
            // o total agregado do relatório do resumo por produto.
            if ($readingResult === "VALIDO" && $readingProductId === null) {
                $readingResult = $readingBarcodeForLookup !== null
                    && ValidadorCodigoBarras::codigoDecodificadoConfiavel($readingBarcodeForLookup)
                    ? "PRODUTO_INCORRETO"
                    : "SEM_LEITURA";
            }

            $readingAtInput = trim((string) ($data["read_at"] ?? ""));
            $readingAt = preg_match(
                '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/',
                $readingAtInput,
            ) === 1 ? str_replace("T", " ", $readingAtInput) : null;
            $readingAttempt = max(1, (int) ($data["attempt_number"] ?? 1));
            $sensorEventId = null;
            $readingCountsTowardPlan = in_array($readingResult, ["VALIDO", "SEM_LEITURA"], true);
            $sensorEventUuid = trim((string) ($data["sensor_event_uuid"] ?? ""));
            if ($sensorEventUuid !== "") {
                if (!preg_match('/^[a-f0-9-]{36}$/i', $sensorEventUuid)) {
                    throw new RuntimeException("A leitura contém um identificador de sensor inválido.");
                }
                $findSensorEvent = $pdo->prepare(
                    "SELECT s.id, s.conta_na_meta FROM eventos_sensor s
                     JOIN carregamentos c ON c.id = s.carregamento_id
                     WHERE s.event_uuid = :event_uuid AND s.carregamento_id = :loading_id
                       AND s.equipment_id = :equipment_id AND c.company_id = :company_id LIMIT 1",
                );
                $findSensorEvent->execute([
                    "event_uuid" => $sensorEventUuid,
                    "loading_id" => $loadingId,
                    "equipment_id" => (int) $installationEquipmentId,
                    "company_id" => $readingCompanyId,
                ]);
                $resolvedSensorEvent = $findSensorEvent->fetch(PDO::FETCH_ASSOC);
                $sensorEventId = $resolvedSensorEvent === false ? null : (int) $resolvedSensorEvent["id"];
                // Passagem ainda não recebida (fila fora de ordem): a leitura não
                // conta até a passagem chegar e decidir. Sem isso a saca a mais
                // entrava +1 e só depois saía da contagem do Central.
                $readingCountsTowardPlan = $resolvedSensorEvent !== false
                    && in_array($readingResult, ["VALIDO", "SEM_LEITURA"], true)
                    && (int) $resolvedSensorEvent["conta_na_meta"] === 1;
            }
            // Saca a mais (excesso físico) ou passagem que a origem já tirou da
            // meta: a origem decide isso depois de enviar a passagem, então a
            // passagem pode ter chegado aqui contando. Ela sai da meta antes de a
            // leitura ser gravada, para nunca somar no Central.
            $passageExcludedAtSource = ($data["physical_excess"] ?? false) === true
                || (array_key_exists("sensor_conta_na_meta_origem", $data)
                    && !filter_var($data["sensor_conta_na_meta_origem"], FILTER_VALIDATE_BOOLEAN));
            if ($passageExcludedAtSource) {
                $readingCountsTowardPlan = false;
                if ($sensorEventId !== null) {
                    $pdo->prepare(
                        "UPDATE eventos_sensor SET conta_na_meta_origem = 0, conta_na_meta = 0 WHERE id = :id",
                    )->execute(["id" => $sensorEventId]);
                }
            }
            $findSyncedReading = $pdo->prepare(
                "SELECT id, carregamento_id, sensor_event_id, result, barcode, conta_na_meta FROM leituras
                 WHERE company_id = :company_id AND sync_event_uuid = :event_uuid
                 LIMIT 1 FOR UPDATE",
            );
            $findSyncedReading->execute([
                "company_id" => $readingCompanyId,
                "event_uuid" => $eventUuid,
            ]);
            $existingSyncedReading = $findSyncedReading->fetch(PDO::FETCH_ASSOC);
            $readingInserted = false;
            // Reenvio do ERROR original depois de LEITURA_ERRO_SUBSTITUIDA: a
            // leitura central já tem o código válido e continua sendo a mesma.
            $replayOfReplacedError = $existingSyncedReading !== false
                && $readingResult === "SEM_LEITURA" && $readingBarcode === null
                && ($data["no_read"] ?? false) === true
                && in_array((string) $existingSyncedReading["result"], ["VALIDO", "PRODUTO_INCORRETO"], true)
                && (string) ($existingSyncedReading["barcode"] ?? "") !== "";
            if ($replayOfReplacedError) {
                $readingResult = (string) $existingSyncedReading["result"];
                $readingBarcode = (string) $existingSyncedReading["barcode"];
            }
            if ($existingSyncedReading !== false) {
                if (
                    (int) $existingSyncedReading["carregamento_id"] !== $loadingId
                    || (string) $existingSyncedReading["result"] !== $readingResult
                    || (string) ($existingSyncedReading["barcode"] ?? "") !== (string) ($readingBarcode ?? "")
                    || ($sensorEventId !== null && $existingSyncedReading["sensor_event_id"] !== null
                        && (int) $existingSyncedReading["sensor_event_id"] !== $sensorEventId)
                ) {
                    throw new RuntimeException("O identificador do evento já está associado a outra leitura.");
                }
                $entityId = (int) $existingSyncedReading["id"];
                if ($sensorEventId !== null && $existingSyncedReading["sensor_event_id"] === null) {
                    $linkReading = $pdo->prepare(
                        "UPDATE leituras SET sensor_event_id = :sensor_event_id, conta_na_meta = :conta_na_meta
                         WHERE id = :id AND company_id = :company_id AND sensor_event_id IS NULL",
                    );
                    $linkReading->execute([
                        "sensor_event_id" => $sensorEventId,
                        "conta_na_meta" => $readingCountsTowardPlan ? 1 : 0,
                        "id" => $entityId,
                        "company_id" => $readingCompanyId,
                    ]);
                }
            } else {
                $insertReading = $pdo->prepare(
                    "INSERT INTO leituras
                     (company_id, carregamento_id, sensor_event_id, sync_event_uuid, product_id, barcode, attempt_number, result, conta_na_meta, read_at)
                     VALUES (:company_id, :carregamento_id, :sensor_event_id, :event_uuid, :product_id, :barcode, :attempt_number, :result, :conta_na_meta, COALESCE(:read_at, NOW(3)))",
                );
                try {
                    $insertReading->execute([
                        "company_id" => $readingCompanyId,
                        "carregamento_id" => $loadingId,
                        "sensor_event_id" => $sensorEventId,
                        "event_uuid" => $eventUuid,
                        "product_id" => $readingProductId,
                        "barcode" => $readingBarcode,
                        "attempt_number" => $readingAttempt,
                        "result" => $readingResult,
                        "conta_na_meta" => $readingCountsTowardPlan ? 1 : 0,
                        "read_at" => $readingAt,
                    ]);
                    $entityId = (int) $pdo->lastInsertId();
                    $readingInserted = true;
                } catch (PDOException $exception) {
                    if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                        throw $exception;
                    }
                    $findSyncedReading->execute([
                        "company_id" => $readingCompanyId,
                        "event_uuid" => $eventUuid,
                    ]);
                    $existingSyncedReading = $findSyncedReading->fetch(PDO::FETCH_ASSOC);
                    if (
                        $existingSyncedReading === false
                        || (int) $existingSyncedReading["carregamento_id"] !== $loadingId
                        || (string) $existingSyncedReading["result"] !== $readingResult
                        || (string) ($existingSyncedReading["barcode"] ?? "") !== (string) ($readingBarcode ?? "")
                        || ($sensorEventId !== null && $existingSyncedReading["sensor_event_id"] !== null
                            && (int) $existingSyncedReading["sensor_event_id"] !== $sensorEventId)
                    ) {
                        throw $exception;
                    }
                    $entityId = (int) $existingSyncedReading["id"];
                    if ($sensorEventId !== null && $existingSyncedReading["sensor_event_id"] === null) {
                        $linkReading = $pdo->prepare(
                            "UPDATE leituras SET sensor_event_id = :sensor_event_id, conta_na_meta = :conta_na_meta
                             WHERE id = :id AND company_id = :company_id AND sensor_event_id IS NULL",
                        );
                        $linkReading->execute([
                            "sensor_event_id" => $sensorEventId,
                            "conta_na_meta" => $readingCountsTowardPlan ? 1 : 0,
                            "id" => $entityId,
                            "company_id" => $readingCompanyId,
                        ]);
                    }
                }
            }

            if (!$readingCountsTowardPlan) {
                // Produto incorreto, excesso e retorno permanecem auditados,
                // mas não ocupam a meta após reenvio ou vínculo tardio.
                $excludeWrongProduct = $pdo->prepare(
                    "UPDATE leituras SET conta_na_meta = 0
                     WHERE id = :id AND company_id = :company_id
                       AND result NOT IN ('VALIDO', 'SEM_LEITURA')",
                );
                $excludeWrongProduct->execute([
                    "id" => $entityId,
                    "company_id" => $readingCompanyId,
                ]);
            }

            if ($sensorEventId !== null) {
                $syncReadingCount = $pdo->prepare(
                    "UPDATE leituras l
                     JOIN eventos_sensor s ON s.id = l.sensor_event_id
                     SET l.conta_na_meta = s.conta_na_meta
                     WHERE l.id = :id AND l.company_id = :company_id",
                );
                $syncReadingCount->execute([
                    "id" => $entityId,
                    "company_id" => $readingCompanyId,
                ]);
                ServicoPausasCarregamento::reclassificarPassagens($pdo, $loadingId);
            }

            if ($readingInserted && $readingResult === "VALIDO" && $readingCountsTowardPlan && $sensorEventId === null) {
                $updateValidCount = $pdo->prepare(
                    "UPDATE carregamentos SET leituras_validas = leituras_validas + 1
                     WHERE id = :id AND company_id = :company_id",
                );
                $updateValidCount->execute(["id" => $loadingId, "company_id" => $readingCompanyId]);
            }
            if ($readingResult === "EXCESSO" && $readingCountsTowardPlan) {
                $excessAlert = "Quantidade excedida recebida da instalação industrial. Confirme a parada física e a remoção da unidade no PC industrial antes de retomar.";
                $pauseLoading = $pdo->prepare(
                    "UPDATE carregamentos
                     SET state = 'PAUSADO', stop_reason = 'EXCESSO', operator_alert = :operator_alert
                     WHERE id = :id AND company_id = :company_id
                       AND state IN ('CARREGANDO', 'FINALIZANDO', 'PAUSADO')
                       AND (stop_reason IS NULL OR stop_reason = 'EXCESSO')",
                );
                $pauseLoading->execute([
                    "operator_alert" => $excessAlert,
                    "id" => $loadingId,
                    "company_id" => $readingCompanyId,
                ]);
            }
        }

        if ($action === "LEITURA_ERRO_SUBSTITUIDA") {
            // O PC trocou na mesma leitura o ERROR (SEM_LEITURA) pelo código
            // válido da mesma saca. A central aplica a troca na leitura da mesma
            // passagem; sem essa leitura (ou já trocada) só registra a auditoria.
            $replacementResult = strtoupper(trim((string) ($data["result"] ?? "")));
            $replacementBarcode = trim((string) ($data["barcode"] ?? ""));
            $replacementSensorUuid = trim((string) ($data["sensor_event_uuid"] ?? ""));
            $sourceLoadingId = (int) ($data["carregamento_id"] ?? 0);
            $remoteLoadingId = filter_var($data["remote_carregamento_id"] ?? null, FILTER_VALIDATE_INT);
            $replacementLoadingId = in_array($replacementResult, ["VALIDO", "PRODUTO_INCORRETO"], true)
                && $replacementBarcode !== ""
                && preg_match('/^[a-f0-9-]{36}$/i', $replacementSensorUuid) === 1
                ? $resolveLoadingId(
                    $companyId,
                    $remoteLoadingId !== false && $remoteLoadingId > 0 ? (int) $remoteLoadingId : 0,
                    $sourceLoadingId,
                )
                : null;
            if ($replacementLoadingId !== null) {
                $findReplacedReading = $pdo->prepare(
                    "SELECT l.id FROM leituras l
                     JOIN eventos_sensor s ON s.id = l.sensor_event_id
                     JOIN carregamentos c ON c.id = l.carregamento_id
                     WHERE s.event_uuid = :event_uuid AND l.carregamento_id = :loading_id
                       AND s.equipment_id = :equipment_id AND c.company_id = :company_id
                       AND l.result = 'SEM_LEITURA' AND l.barcode IS NULL
                     LIMIT 1 FOR UPDATE",
                );
                $findReplacedReading->execute([
                    "event_uuid" => $replacementSensorUuid,
                    "loading_id" => $replacementLoadingId,
                    "equipment_id" => (int) $installationEquipmentId,
                    "company_id" => $companyId,
                ]);
                $replacedReadingId = $findReplacedReading->fetchColumn();
                if ($replacedReadingId !== false) {
                    $replacementLookup = ValidadorCodigoBarras::normalizarDuplicacaoGtin($replacementBarcode);
                    $replacementProductId = null;
                    $sourceProductId = filter_var($data["product_id"] ?? null, FILTER_VALIDATE_INT);
                    if ($sourceProductId !== false && $sourceProductId > 0) {
                        $productStmt = $pdo->prepare(
                            "SELECT id FROM produtos WHERE company_id = :company_id AND remote_product_id = :source_product_id LIMIT 1",
                        );
                        $productStmt->execute(["company_id" => $companyId, "source_product_id" => (int) $sourceProductId]);
                        $resolvedProductId = $productStmt->fetchColumn();
                        $replacementProductId = $resolvedProductId !== false ? (int) $resolvedProductId : null;
                    }
                    if ($replacementProductId === null) {
                        $barcodeProduct = $pdo->prepare(
                            "SELECT product_id FROM codigos_produtos WHERE company_id = :company_id AND barcode = :barcode LIMIT 1",
                        );
                        $barcodeProduct->execute(["company_id" => $companyId, "barcode" => $replacementLookup]);
                        $resolvedProductId = $barcodeProduct->fetchColumn();
                        $replacementProductId = $resolvedProductId !== false ? (int) $resolvedProductId : null;
                    }
                    // Mesma regra do LEITURA_REGISTRADA: VALIDO sem produto central não existe.
                    if ($replacementResult === "VALIDO" && $replacementProductId === null) {
                        $replacementResult = ValidadorCodigoBarras::codigoDecodificadoConfiavel($replacementLookup)
                            ? "PRODUTO_INCORRETO"
                            : "SEM_LEITURA";
                    }
                    // Mesma regra do LEITURA_REGISTRADA: a saca a mais que a origem
                    // tirou da meta também fica fora dela aqui.
                    if (($data["physical_excess"] ?? false) === true
                        || (array_key_exists("sensor_conta_na_meta_origem", $data)
                            && !filter_var($data["sensor_conta_na_meta_origem"], FILTER_VALIDATE_BOOLEAN))) {
                        $pdo->prepare(
                            "UPDATE eventos_sensor s JOIN leituras l ON l.sensor_event_id = s.id
                             SET s.conta_na_meta_origem = 0, s.conta_na_meta = 0
                             WHERE l.id = :id AND l.company_id = :company_id",
                        )->execute(["id" => (int) $replacedReadingId, "company_id" => $companyId]);
                        ServicoPausasCarregamento::reclassificarPassagens($pdo, $replacementLoadingId);
                    }
                    if ($replacementResult !== "SEM_LEITURA") {
                        $pdo->prepare(
                            "UPDATE leituras SET result = :result, barcode = :barcode, product_id = :product_id
                             WHERE id = :id AND company_id = :company_id
                               AND result = 'SEM_LEITURA' AND barcode IS NULL",
                        )->execute([
                            "result" => $replacementResult,
                            "barcode" => $replacementBarcode,
                            "product_id" => $replacementProductId,
                            "id" => (int) $replacedReadingId,
                            "company_id" => $companyId,
                        ]);
                        // Recalcula conta_na_meta das passagens e leituras e o contador de válidas.
                        ServicoPausasCarregamento::reclassificarPassagens($pdo, $replacementLoadingId);
                        $entityId = (int) $replacedReadingId;
                    }
                }
            }
        }

        if ($action === "PULSO_EXTRA_IGNORADO") {
            // Modo leitura_antes_do_pulso: o PC concluiu que esta passagem foi
            // pulso extra do CLP (nenhum resultado do leitor). Ela sai da meta no
            // Central; a linha fica para auditoria. Sem passagem, só registra.
            $extraUuid = trim((string) ($data["event_uuid"] ?? ""));
            $sourceLoadingId = (int) ($data["carregamento_id"] ?? 0);
            $remoteLoadingId = filter_var($data["remote_carregamento_id"] ?? null, FILTER_VALIDATE_INT);
            $extraLoadingId = preg_match('/^[a-f0-9-]{36}$/i', $extraUuid) === 1
                ? $resolveLoadingId(
                    $companyId,
                    $remoteLoadingId !== false && $remoteLoadingId > 0 ? (int) $remoteLoadingId : 0,
                    $sourceLoadingId,
                )
                : null;
            if ($extraLoadingId !== null) {
                $markExtra = $pdo->prepare(
                    "UPDATE eventos_sensor s
                     JOIN carregamentos c ON c.id = s.carregamento_id
                     SET s.conta_na_meta_origem = 0, s.conta_na_meta = 0
                     WHERE s.event_uuid = :event_uuid AND s.carregamento_id = :loading_id
                       AND s.equipment_id = :equipment_id AND c.company_id = :company_id
                       AND NOT EXISTS (
                         SELECT 1 FROM leituras l
                         WHERE l.sensor_event_id = s.id AND l.result IN ('VALIDO', 'PRODUTO_INCORRETO')
                       )",
                );
                $markExtra->execute([
                    "event_uuid" => $extraUuid,
                    "loading_id" => $extraLoadingId,
                    "equipment_id" => (int) $installationEquipmentId,
                    "company_id" => $companyId,
                ]);
                if ($markExtra->rowCount() > 0) {
                    ServicoPausasCarregamento::reclassificarPassagens($pdo, $extraLoadingId);
                }
            }
        }

        if (in_array($action, ["COMANDO_CLP_CONCLUIDO", "COMANDO_CLP_EXPIRADO"], true)) {
            $remoteCommandId = filter_var($data["remote_command_id"] ?? null, FILTER_VALIDATE_INT);
            $status = $action === "COMANDO_CLP_EXPIRADO" ? "ERRO" : strtoupper((string) ($data["status"] ?? "ERRO"));
            if (!in_array($status, ["APLICADO", "REJEITADO", "ERRO"], true)) {
                $status = "ERRO";
            }
            if ($remoteCommandId !== false && $remoteCommandId > 0) {
                $commandEquipmentId = $findEquipment($companyId, $data);
                $commandEventsRepository->registrarRetorno(
                    $companyId,
                    $commandEquipmentId,
                    (int) $remoteCommandId,
                    $status,
                    $data["message"] ?? null,
                );
                $entityId = (int) $remoteCommandId;
            }
            $command = strtoupper(trim((string) ($data["command"] ?? "")));
            if (
                $action === "COMANDO_CLP_CONCLUIDO"
                && $status === "APLICADO"
                && in_array($command, ["INICIAR_CARREGAMENTO", "PAUSAR_CARREGAMENTO"], true)
            ) {
                $sourceLoadingId = filter_var($data["carregamento_id"] ?? $entityId, FILTER_VALIDATE_INT);
                $remoteLoadingId = filter_var($data["remote_carregamento_id"] ?? null, FILTER_VALIDATE_INT);
                $loadingId = $resolveLoadingId(
                    $companyId,
                    $remoteLoadingId !== false && $remoteLoadingId > 0 ? (int) $remoteLoadingId : 0,
                    $sourceLoadingId !== false && $sourceLoadingId > 0 ? (int) $sourceLoadingId : 0,
                );
                $appliedAtEpochMs = filter_var($data["applied_at_epoch_ms"] ?? null, FILTER_VALIDATE_INT);
                if ($loadingId !== null && $appliedAtEpochMs !== false && $appliedAtEpochMs !== null && $appliedAtEpochMs > 0) {
                    $pauseStartedAtEpochMs = filter_var($data["pause_started_at_epoch_ms"] ?? null, FILTER_VALIDATE_INT);
                    ServicoPausasCarregamento::registrarComandoAplicado(
                        $pdo,
                        $companyId,
                        $loadingId,
                        $command,
                        (int) $appliedAtEpochMs,
                        $pauseStartedAtEpochMs !== false && $pauseStartedAtEpochMs !== null
                            ? (int) $pauseStartedAtEpochMs : null,
                    );
                }
            }
        }

        if ($action === "STATUS_DISPOSITIVO_ALTERADO") {
            $equipmentId = $findEquipment($companyId, $data);
            $status = strtoupper((string) ($data["status"] ?? "DESCONHECIDO"));
            $deviceType = strtoupper((string) ($data["device_type"] ?? "CLP"));
            if ($equipmentId && in_array($status, ["ONLINE", "OFFLINE", "ERRO", "DESCONHECIDO"], true)) {
                $deviceStatusEventsRepository->registrar(
                    $equipmentId,
                    $deviceType,
                    $status,
                    json_encode(["source" => "instalacao_local"], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                );
                $entityId = (int) $equipmentId;
            }
        }

        // Dalas/PCs: ações e gatilhos configurados no PC (estado completo).
        // Uma configuração inválida não derruba o lote: fica só na auditoria.
        if ($action === App\Persistencia\RepositorioConfiguracaoAcoesDala::EVENTO_PC) {
            $actionsEquipmentId = $findEquipment($companyId, $data);
            try {
                (new App\Persistencia\RepositorioConfiguracaoAcoesDala($pdo))
                    ->aplicarDoPc($companyId, $actionsEquipmentId, $data);
            } catch (RuntimeException $actionsException) {
                registrar_log_erro($actionsException, "sincronizacao.eventos.acoes_dala");
            }
            $entityId = $actionsEquipmentId;
        }

        // ===== Frente operacional (início) =====
        // O que o PC registra durante a operação passa a existir também no
        // Central (antes só ia para logs_auditoria): ocorrências, retornos,
        // fotos de falha, alerta de fim de carga e comandos dados no PC.
        $operationalSourceId = (int) ($event["aggregate_id"] ?? $eventPayload["entity_id"] ?? 0);
        if ($entityType === "ocorrencia" && in_array($action, RepositorioEventosOperacionaisSincronizados::ACOES_OCORRENCIA, true)) {
            $entityId = $operationalEventsRepository->registrarOcorrencia(
                $companyId,
                $installationId,
                $resolveEventLoadingId($companyId, $data),
                $operationalSourceId,
                $eventUuid,
                $action,
                $data,
            );
        }
        if ($action === "LEITURA_ERRO_SUBSTITUIDA") {
            $replacementNote = trim((string) ($data["note"] ?? "")) !== ""
                ? (string) $data["note"]
                : "ERROR substituído por código válido na mesma saca.";
            if (is_array($data["neutralized_occurrence_ids"] ?? null)) {
                $operationalEventsRepository->neutralizarOcorrencias(
                    $companyId,
                    $installationId,
                    $data["neutralized_occurrence_ids"],
                    $replacementNote,
                );
            }
            $replacementEvidenceLoadingId = (int) ($data["discarded_evidence_requests"] ?? 0) > 0 && $installationEquipmentId !== null
                ? $resolveEventLoadingId($companyId, $data) : null;
            if ($replacementEvidenceLoadingId !== null) {
                $operationalEventsRepository->descartarEvidenciaSemLeitura(
                    $replacementEvidenceLoadingId,
                    (int) $installationEquipmentId,
                    trim((string) ($data["sensor_event_uuid"] ?? "")),
                    $replacementNote,
                );
            }
        }
        if ($action === "RETORNO_REGISTRADO" && $entityType === "retorno") {
            // Carregamento ou leitura de origem não localizados (Dala excluída
            // ou revinculada, histórico anterior ao revínculo): o retorno fica
            // só na auditoria, com aviso, e o lote segue. Nunca descontar às
            // cegas uma saca sem a leitura de origem no Central.
            $returnLoadingId = $resolveEventLoadingId($companyId, $data);
            $returnReading = $returnLoadingId === null ? null : $operationalEventsRepository->localizarLeituraDeOrigem(
                $companyId,
                $returnLoadingId,
                trim((string) ($data["leitura_sync_event_uuid"] ?? "")),
                (int) ($data["leitura_id"] ?? 0),
            );
            $returnId = $returnLoadingId === null || $returnReading === null ? null : $operationalEventsRepository->registrarRetorno(
                $companyId,
                $returnLoadingId,
                $eventUuid,
                $data,
                $returnReading,
            );
            if ($returnId !== null) {
                $entityId = $returnId;
            } else {
                $entityType = "retorno_origem";
                registrar_log_erro(
                    new RuntimeException($returnLoadingId === null
                        ? "Retorno sincronizado sem carregamento no Central; mantido só na auditoria."
                        : "Retorno sincronizado sem a leitura de origem no Central; a saca não foi descontada."),
                    "sincronizacao.eventos.retorno",
                    [
                        "company_id" => $companyId,
                        "contexto" => [
                            "installation_id" => $installationId,
                            "event_uuid" => $eventUuid,
                            "source_retorno_id" => $operationalSourceId,
                        ],
                    ],
                );
            }
        }
        if ($entityType === "evidence_request" && is_array($data["evidence_request"] ?? null) && $installationEquipmentId !== null) {
            $evidenceLoadingId = $resolveEventLoadingId($companyId, $data);
            if ($evidenceLoadingId !== null) {
                $evidenceRequestId = $operationalEventsRepository->registrarEvidencia(
                    $companyId,
                    (int) $installationEquipmentId,
                    $evidenceLoadingId,
                    $data["evidence_request"],
                    is_array($data["image"] ?? null) ? $data["image"] : null,
                    $evidenceImageUpload !== null && $evidenceImageUpload["event_uuid"] === $eventKey
                        ? $evidenceImageUpload["bytes"] : null,
                    $evidenceStorageRoot,
                );
                if ($evidenceRequestId !== null) {
                    $entityId = $evidenceRequestId;
                }
            }
        }
        if ($action === "ALERTA_FIM_CARGA" && $entityType === "carregamento") {
            // A auditoria passa a apontar o carregamento central e a guardar a
            // mensagem em $.message, que é onde o monitoramento a lê.
            $alertLoadingId = $resolveEventLoadingId($companyId, $data, $operationalSourceId);
            if ($alertLoadingId !== null) {
                $entityId = $alertLoadingId;
            } else {
                // Nunca ligar o aviso ao carregamento central de mesmo id de outra Dala.
                $entityType = "carregamento_origem";
            }
            if (trim((string) ($data["message"] ?? "")) !== "") {
                $event["message"] = trim((string) $data["message"]);
            }
        }
        if (in_array($action, ["COMANDO_CLP_CONCLUIDO", "COMANDO_CLP_EXPIRADO"], true)
            && $entityType === "solicitacao_comando_clp" && $installationEquipmentId !== null) {
            $pcRemoteCommandId = filter_var($data["remote_command_id"] ?? null, FILTER_VALIDATE_INT);
            $pcCommandLoadingId = $pcRemoteCommandId !== false && $pcRemoteCommandId > 0
                ? null : $resolveEventLoadingId($companyId, $data);
            if ($pcCommandLoadingId !== null) {
                // Comando dado no PC: o Central guarda uma cópia já concluída para
                // o histórico e o sentido da reversão. A auditoria não muda.
                $operationalEventsRepository->registrarComandoDoPc(
                    $companyId,
                    $installationId,
                    (int) $installationEquipmentId,
                    $pcCommandLoadingId,
                    $operationalSourceId,
                    (string) ($data["command"] ?? ""),
                    $action === "COMANDO_CLP_EXPIRADO" ? "ERRO" : strtoupper(trim((string) ($data["status"] ?? "ERRO"))),
                    $data["message"] ?? ($action === "COMANDO_CLP_EXPIRADO" ? "Tempo de confirmação do gateway expirado." : null),
                    $data["command_requested_at"] ?? null,
                    $data["command_completed_at"] ?? null,
                );
            }
        }
        // ===== Frente operacional (fim) =====

        // --- relatorios-config: configurações da empresa alteradas num PC ---
        // Evento antigo (sem os valores) ou inválido fica só na auditoria;
        // nunca rejeita o lote.
        if ($action === "CONFIGURACAO_ATUALIZADA") {
            $companySettingsRepository = new RepositorioConfiguracoesEmpresaSincronizadas($pdo);
            $companySettingsRepository->aplicarDoPc($companyId, $data);
            $companySettingsDiscard = $companySettingsRepository->consumirDescarte();
            if ($companySettingsDiscard !== null) {
                registrar_log_erro(
                    new RuntimeException($companySettingsDiscard),
                    "sincronizacao.eventos.configuracoes_empresa",
                    ["company_id" => $companyId, "contexto" => ["installation_id" => $installationId, "event_uuid" => $eventUuid]],
                );
            }
            $entityId = $companyId;
        }
        // --- fim relatorios-config ---

        if ($action === "DALA_CADASTRADA" || $action === "DALA_ATUALIZADA") {
            $mappings[] = [
                "event_uuid" => $eventUuid,
                "aggregate_type" => $entityType,
                "aggregate_id" => (int) ($event["aggregate_id"] ?? 0),
                "local" => ["equipment_id" => (int) ($event["aggregate_id"] ?? 0)],
                "remote" => ["equipment_id" => $entityId],
            ];
        }

        $auditData = [
            "event_uuid" => $eventUuid,
            "company_id" => $companyId,
            "action" => $action !== "" ? $action : "SINCRONIZACAO_RECEBIDA",
            "entity_type" => $entityType,
            "entity_id" => max(1, $entityId),
            "metadata" => json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ];
        $auditEventsRepository->registrar($auditData, $replay);
        $knownEventActions[$eventKey] = $auditData["action"];
        $processed++;
    }
    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // O lote inteiro volta para o PC e é reenviado. Sem este registro, a causa
    // da recusa só existia na resposta HTTP e não dava para auditar depois.
    // [filas-logs] O endpoint roda sem sessão: a empresa e o PC vêm da
    // credencial da instalação, para a recusa aparecer ao ADMIN_EMPRESA.
    registrar_log_erro($exception, "sincronizacao.eventos.rejeitado", [
        "company_id" => $companyId,
        "contexto" => [
            "installation_id" => $installationId,
            "installation_name" => (string) ($company["installation_name"] ?? ""),
            "equipment_id" => $installationEquipmentId,
            "equipment_code" => $assignedEquipmentCode,
            "event_uuid" => isset($eventUuid) ? (string) $eventUuid : null,
            "action" => isset($action) ? (string) $action : null,
        ],
    ]);
    responder_json(["error" => $exception->getMessage()], 422);
}

// [produtos] Aviso visível no Central (logs de erro da empresa) e na resposta.
foreach ($productWarnings as $productWarning) {
    try {
        $pdo->prepare(
            "INSERT INTO logs_erros (company_id, user_id, origem, mensagem, contexto)
             VALUES (:company_id, NULL, 'sincronizacao.produtos.conflito', :mensagem, :contexto)",
        )->execute([
            "company_id" => $companyId,
            "mensagem" => mb_substr($productWarning, 0, 1000),
            "contexto" => json_encode(["installation_id" => $installationId], JSON_UNESCAPED_UNICODE),
        ]);
    } catch (Throwable $loggingException) {
        error_log("Dallogix Trace [sincronizacao.produtos.conflito]: {$productWarning}");
    }
}
$responseData = ["processed" => $processed, "ignored" => $ignored, "mappings" => $mappings];
if ($productWarnings !== []) {
    $responseData["warnings"] = $productWarnings;
}
responder_json(["data" => $responseData]);
