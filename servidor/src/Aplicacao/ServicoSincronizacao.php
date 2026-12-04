<?php

declare(strict_types=1);

namespace App\Aplicacao;

use PDO;
use App\Persistencia\RepositorioFilaSincronizacao;
use App\Persistencia\RepositorioMapeamentosSincronizacao;
use App\Persistencia\RepositorioPayloadSincronizacao;
use App\Persistencia\RepositorioInstalacaoLocal;

require_once __DIR__ . "/ClienteHttpSincronizacao.php";
require_once __DIR__ . "/../Persistencia/RepositorioFilaSincronizacao.php";
require_once __DIR__ . "/../Persistencia/RepositorioMapeamentosSincronizacao.php";
require_once __DIR__ . "/../Persistencia/RepositorioPayloadSincronizacao.php";
require_once __DIR__ . "/../Persistencia/RepositorioInstalacaoLocal.php";
require_once __DIR__ . "/../../../scripts/image_storage_path.php";

final class ServicoSincronizacao
{
    private const RESERVA_EXPIRADA_APOS_MINUTOS = 5;
    private const TAMANHO_MAXIMO_RELATORIO = 24 * 1024 * 1024;
    private readonly PDO $connection;
    private readonly ClienteHttpSincronizacao $clienteHttp;
    private readonly RepositorioFilaSincronizacao $repositorioFila;
    private readonly RepositorioPayloadSincronizacao $payloadSincronizacao;
    private readonly RepositorioMapeamentosSincronizacao $repositorioMapeamentos;
    private readonly RepositorioInstalacaoLocal $repositorioInstalacaoLocal;
    /** Janela do reenvio único de ocorrências e retornos já entregues. */
    public const DIAS_REENVIO_OCORRENCIAS_RETORNOS = 30;

    private bool $configuracaoInstalacaoCarregada = false;
    /** @var array{company_id:?int,sync_token:?string}|null */
    private ?array $configuracaoInstalacao = null;

    public function __construct(
        PDO $connection,
        ?ClienteHttpSincronizacao $clienteHttp = null,
        ?RepositorioPayloadSincronizacao $payloadSincronizacao = null,
        ?RepositorioInstalacaoLocal $repositorioInstalacaoLocal = null,
        ?RepositorioFilaSincronizacao $repositorioFila = null,
        ?RepositorioMapeamentosSincronizacao $repositorioMapeamentos = null,
    )
    {
        $this->connection = $connection;
        $this->clienteHttp = $clienteHttp ?? new ClienteHttpSincronizacao();
        $this->repositorioFila = $repositorioFila ?? new RepositorioFilaSincronizacao($connection);
        $this->payloadSincronizacao = $payloadSincronizacao ?? new RepositorioPayloadSincronizacao($connection);
        $this->repositorioInstalacaoLocal = $repositorioInstalacaoLocal ?? new RepositorioInstalacaoLocal($connection);
        $this->repositorioMapeamentos = $repositorioMapeamentos ?? new RepositorioMapeamentosSincronizacao($connection);
    }

    /**
     * Reenvia uma vez leituras que a instalação local já marcou como enviadas.
     * O servidor central usa o UUID do evento para inserir ou reconhecer cada leitura.
     */
    public function reenfileirarLeiturasEnviadasUmaVez(): int
    {
        if (!function_exists("\\trace_e_instalacao_local") || !\trace_e_instalacao_local()) {
            return 0;
        }

        $this->connection->beginTransaction();
        try {
            $marker = $this->connection->prepare(
                "INSERT IGNORE INTO sync_backfill_runs (backfill_key)
                 VALUES ('replay_leitura_registrada_202611')",
            );
            $marker->execute();
            if ($marker->rowCount() !== 1) {
                $this->connection->commit();
                return 0;
            }

            $requeue = $this->connection->prepare(
                "UPDATE fila_sincronizacao
                 SET status = 'PENDENTE', attempts = 0, transient_attempts = 0,
                     last_error = NULL, available_at = NOW(), processing_started_at = NULL
                 WHERE aggregate_type = 'leitura' AND status = 'ENVIADO'
                   AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.action')) = 'LEITURA_REGISTRADA'",
            );
            $requeue->execute();
            $affected = $requeue->rowCount();

            $saveCount = $this->connection->prepare(
                "UPDATE sync_backfill_runs SET affected_events = :affected_events
                 WHERE backfill_key = 'replay_leitura_registrada_202611'",
            );
            $saveCount->execute(["affected_events" => $affected]);
            $this->connection->commit();

            return $affected;
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Reprocessa passagens do sensor e leituras já entregues para preencher
     * a contagem central e associar cada leitura à sua passagem de origem.
     */
    public function reenfileirarPassagensSensorELeiturasEnviadasUmaVez(): int
    {
        if (!function_exists("\\trace_e_instalacao_local") || !\trace_e_instalacao_local()) {
            return 0;
        }

        $this->connection->beginTransaction();
        try {
            $marker = $this->connection->prepare(
                "INSERT IGNORE INTO sync_backfill_runs (backfill_key)
                 VALUES ('replay_sensor_read_link_202611')",
            );
            $marker->execute();
            if ($marker->rowCount() !== 1) {
                $this->connection->commit();
                return 0;
            }

            $requeue = $this->connection->prepare(
                "UPDATE fila_sincronizacao
                 SET status = 'PENDENTE', attempts = 0, transient_attempts = 0,
                     last_error = NULL, available_at = NOW(), processing_started_at = NULL
                 WHERE status = 'ENVIADO'
                   AND ((aggregate_type = 'sensor_event'
                         AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.action')) = 'SENSOR_EVENTO_RECEBIDO')
                     OR (aggregate_type = 'leitura'
                         AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.action')) = 'LEITURA_REGISTRADA'))",
            );
            $requeue->execute();
            $affected = $requeue->rowCount();

            $saveCount = $this->connection->prepare(
                "UPDATE sync_backfill_runs SET affected_events = :affected_events
                 WHERE backfill_key = 'replay_sensor_read_link_202611'",
            );
            $saveCount->execute(["affected_events" => $affected]);
            $this->connection->commit();

            return $affected;
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Frente operacional: reenvia uma vez as ocorrências e os retornos já
     * entregues. O Central antigo só os auditava; o Central atual grava a
     * ocorrência e o retorno de forma idempotente pelo event_uuid.
     *
     * Só é chamado por ServicoSincronizacaoRemota depois que o instantâneo do
     * Central anuncia a capacidade "ocorrencias_retornos": com Central antigo
     * o marcador não é gravado e o reenvio fica para quando ele for atualizado.
     * Limita-se aos últimos DIAS_REENVIO_OCORRENCIAS_RETORNOS dias para o
     * histórico não atrasar a leitura e a contagem depois do deploy.
     */
    public function reenfileirarOcorrenciasERetornosEnviadosUmaVez(): int
    {
        if (!function_exists("\\trace_e_instalacao_local") || !\trace_e_instalacao_local()) {
            return 0;
        }

        $this->connection->beginTransaction();
        try {
            $marker = $this->connection->prepare(
                "INSERT IGNORE INTO sync_backfill_runs (backfill_key)
                 VALUES ('replay_ocorrencias_retornos_202612')",
            );
            $marker->execute();
            if ($marker->rowCount() !== 1) {
                $this->connection->commit();
                return 0;
            }

            $requeue = $this->connection->prepare(
                "UPDATE fila_sincronizacao
                 SET status = 'PENDENTE', attempts = 0, transient_attempts = 0,
                     last_error = NULL, available_at = NOW(), processing_started_at = NULL
                 WHERE status = 'ENVIADO'
                   AND created_at >= NOW() - INTERVAL " . self::DIAS_REENVIO_OCORRENCIAS_RETORNOS . " DAY
                   AND ((aggregate_type = 'ocorrencia'
                         AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.action'))
                             IN ('OCORRENCIA_REGISTRADA', 'FALHA_SEM_LEITURA', 'PRODUTO_INCORRETO'))
                     OR (aggregate_type = 'retorno'
                         AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.action')) = 'RETORNO_REGISTRADO'))",
            );
            $requeue->execute();
            $affected = $requeue->rowCount();

            $saveCount = $this->connection->prepare(
                "UPDATE sync_backfill_runs SET affected_events = :affected_events
                 WHERE backfill_key = 'replay_ocorrencias_retornos_202612'",
            );
            $saveCount->execute(["affected_events" => $affected]);
            $this->connection->commit();

            return $affected;
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    /** Recupera uma vez todos os eventos arquivados para a fila de envio automático. */
    public function reenfileirarEventosArquivadosUmaVez(): int
    {
        if (!function_exists("\\trace_e_instalacao_local") || !\trace_e_instalacao_local()) {
            return 0;
        }

        $this->connection->beginTransaction();
        try {
            $marker = $this->connection->prepare(
                "INSERT IGNORE INTO sync_backfill_runs (backfill_key)
                 VALUES ('replay_dead_letter_queue_202611')",
            );
            $marker->execute();
            if ($marker->rowCount() !== 1) {
                $this->connection->commit();
                return 0;
            }

            $entries = $this->connection->query(
                "SELECT id, company_id, event_uuid, event_type, aggregate_id, payload
                 FROM sync_dead_letter_queue
                 WHERE resolved_at IS NULL AND company_id IS NOT NULL
                 ORDER BY id ASC FOR UPDATE",
            );
            $rows = $entries->fetchAll(PDO::FETCH_ASSOC);
            $exists = $this->connection->prepare(
                "SELECT id FROM fila_sincronizacao
                 WHERE company_id = :company_id AND event_uuid = :event_uuid LIMIT 1",
            );
            $requeue = $this->connection->prepare(
                "INSERT INTO fila_sincronizacao
                    (company_id, event_uuid, aggregate_type, aggregate_id, payload, status, attempts, last_error, available_at)
                 VALUES (:company_id, :event_uuid, :event_type, :aggregate_id, :payload, 'PENDENTE', 0, NULL, NOW())",
            );
            $resolve = $this->connection->prepare(
                "UPDATE sync_dead_letter_queue
                 SET resolved_at = NOW(3), resolved_by = NULL,
                     resolution_note = 'Recuperado automaticamente para nova tentativa de sincronização.'
                 WHERE id = :id AND resolved_at IS NULL",
            );
            $requeued = 0;
            foreach ($rows as $entry) {
                $companyId = (int) $entry["company_id"];
                $exists->execute([
                    "company_id" => $companyId,
                    "event_uuid" => $entry["event_uuid"],
                ]);
                if ($exists->fetchColumn() === false) {
                    $requeue->execute([
                        "company_id" => $companyId,
                        "event_uuid" => $entry["event_uuid"],
                        "event_type" => $entry["event_type"],
                        "aggregate_id" => (int) $entry["aggregate_id"],
                        "payload" => $entry["payload"],
                    ]);
                    $requeued++;
                }
                $resolve->execute(["id" => (int) $entry["id"]]);
                if ($resolve->rowCount() !== 1) {
                    throw new \RuntimeException("Evento arquivado mudou durante a recuperação automática.");
                }
            }

            $saveCount = $this->connection->prepare(
                "UPDATE sync_backfill_runs SET affected_events = :affected_events
                 WHERE backfill_key = 'replay_dead_letter_queue_202611'",
            );
            $saveCount->execute(["affected_events" => $requeued]);
            $this->connection->commit();

            return $requeued;
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Reprocessa uma vez leituras arquivadas por não encontrarem o carregamento
     * remoto, desde que o carregamento local já possua esse mapeamento.
     */
    public function reenfileirarLeiturasComMapeamentoRemotoUmaVez(): int
    {
        if (!function_exists("\\trace_e_instalacao_local") || !\trace_e_instalacao_local()) {
            return 0;
        }

        $this->connection->beginTransaction();
        try {
            $marker = $this->connection->prepare(
                "INSERT IGNORE INTO sync_backfill_runs (backfill_key)
                 VALUES ('replay_dead_letter_read_mapping_202611')",
            );
            $marker->execute();
            if ($marker->rowCount() !== 1) {
                $this->connection->commit();
                return 0;
            }

            $entries = $this->connection->prepare(
                "SELECT d.id, d.company_id, d.event_uuid, d.event_type, d.aggregate_id, d.payload
                 FROM sync_dead_letter_queue d
                 JOIN carregamentos c
                   ON c.id = CAST(JSON_UNQUOTE(JSON_EXTRACT(d.payload, '$.data.carregamento_id')) AS UNSIGNED)
                  AND c.company_id = d.company_id
                 WHERE d.resolved_at IS NULL AND d.company_id IS NOT NULL
                   AND d.event_type = 'leitura'
                   AND JSON_UNQUOTE(JSON_EXTRACT(d.payload, '$.action')) = 'LEITURA_REGISTRADA'
                   AND c.remote_carregamento_id IS NOT NULL
                   AND d.last_error LIKE 'Endpoint remoto respondeu HTTP 422: Não foi possível localizar o carregamento da leitura sincronizada.%'
                 ORDER BY d.id ASC FOR UPDATE",
            );
            $entries->execute();
            $rows = $entries->fetchAll(PDO::FETCH_ASSOC);
            $requeue = $this->connection->prepare(
                "INSERT INTO fila_sincronizacao
                    (company_id, event_uuid, aggregate_type, aggregate_id, payload, status, attempts, last_error, available_at)
                 VALUES (:company_id, :event_uuid, :event_type, :aggregate_id, :payload, 'PENDENTE', 0, NULL, NOW())",
            );
            $resolve = $this->connection->prepare(
                "UPDATE sync_dead_letter_queue
                 SET resolved_at = NOW(3), resolved_by = NULL,
                     resolution_note = 'Reenfileirado após corrigir o mapeamento remoto do carregamento.'
                 WHERE id = :id AND resolved_at IS NULL",
            );
            foreach ($rows as $entry) {
                $requeue->execute([
                    "company_id" => (int) $entry["company_id"],
                    "event_uuid" => $entry["event_uuid"],
                    "event_type" => $entry["event_type"],
                    "aggregate_id" => (int) $entry["aggregate_id"],
                    "payload" => $entry["payload"],
                ]);
                $resolve->execute(["id" => (int) $entry["id"]]);
                if ($resolve->rowCount() !== 1) {
                    throw new \RuntimeException("Evento da fila morta mudou durante o reenvio.");
                }
            }

            $saveCount = $this->connection->prepare(
                "UPDATE sync_backfill_runs SET affected_events = :affected_events
                 WHERE backfill_key = 'replay_dead_letter_read_mapping_202611'",
            );
            $saveCount->execute(["affected_events" => count($rows)]);
            $this->connection->commit();

            return count($rows);
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    /** @return array{processed:bool,status:string,id:int,reason?:string,error?:string,http_code?:int} */
    public function processarUm(int $queueId, int $companyId): array
    {
        // Recupera reservas vencidas antes de consultar o evento; isso evita que
        // um retry individual fique preso em PROCESSANDO para sempre.
        $this->recuperarReservasVencidas();
        $event = $this->repositorioFila->localizarEvento($queueId, $companyId);
        if ($event === null) {
            return [
                "processed" => false,
                "status" => "NAO_ENCONTRADO",
                "id" => $queueId,
                "reason" => "Evento não encontrado ou não disponível para retry.",
            ];
        }

        $batchUrl = $this->obterUrlRemotaEmLote();
        $remoteUrl = $batchUrl !== "" ? $batchUrl : $this->obterUrlRemota($companyId);
        if ($remoteUrl === "") {
            return [
                "processed" => false,
                "status" => (string) $event["status"],
                "id" => $queueId,
                "reason" => "Nenhum endpoint de sincronização remota configurado",
            ];
        }

        $reserved = $this->repositorioFila->reservarLote(1, $companyId, $queueId);
        if ($reserved === []) {
            return [
                "processed" => false,
                "status" => "CONCORRENTE",
                "id" => $queueId,
                "reason" => "Evento já reservado ou aguardando o próximo horário de tentativa.",
            ];
        }

        return $batchUrl !== ""
            ? $this->entregarLote($reserved, $remoteUrl)
            : $this->entregarEvento($reserved[0], $remoteUrl);
    }

    /** @return array{reserved:int,sent:int,failed:int,skipped:int} */
    public function processarLote(int $limit = 50): array
    {
        $limit = max(1, min(500, $limit));
        // Recupera reservas expiradas antes de descobrir quais empresas ainda
        // possuem eventos disponíveis para sincronização.
        $this->recuperarReservasVencidas();
        $installedCompanyId = $this->obterIdEmpresaInstalada();
        $installedRemoteUrl = $installedCompanyId !== null
            ? $this->obterUrlRemota($installedCompanyId)
            : "";
        $usesInstalledSync = $installedCompanyId !== null && $installedRemoteUrl !== "";
        $batchUrl = $usesInstalledSync ? "" : $this->obterUrlRemotaEmLote();
        $globalRemoteUrl = $usesInstalledSync ? "" : $this->obterUrlRemota();
        if ($usesInstalledSync) {
            $destinations = [["company_id" => $installedCompanyId, "url" => $installedRemoteUrl]];
        } elseif ($batchUrl !== "") {
            $destinations = [["company_id" => null, "url" => $batchUrl]];
        } elseif ($globalRemoteUrl !== "") {
            $destinations = [["company_id" => null, "url" => $globalRemoteUrl]];
        } else {
            // Carrega empresa e URL na mesma consulta para evitar uma ida ao
            // banco por empresa quando existem várias filas pendentes.
            $destinations = array_map(
                static fn (array $destination): array => [
                    "company_id" => $destination["company_id"],
                    "url" => \url_remota_segura(trim($destination["sync_remote_url"])),
                ],
                $this->repositorioFila->destinosRemotosDisponiveis(),
            );
        }
        $summary = ["reserved" => 0, "sent" => 0, "failed" => 0, "skipped" => 0];

        foreach ($destinations as $destination) {
            $companyId = $destination["company_id"];
            $remoteUrl = $destination["url"];
            if ($remoteUrl === "") {
                continue;
            }
            $events = $this->repositorioFila->reservarLote($limit, $companyId);
            $summary["reserved"] += count($events);
            if ($events === []) {
                continue;
            }
            if ($batchUrl !== "") {
                $result = $this->loteContemRelatorio($events)
                    ? $this->entregarLoteSeparandoArquivos($events, $remoteUrl)
                    : $this->entregarLote($events, $remoteUrl);
                $summary["sent"] += (int) ($result["sent"] ?? 0);
                $summary["failed"] += (int) ($result["failed"] ?? 0);
                continue;
            }
            foreach ($events as $event) {
                $result = $this->entregarEvento($event, $remoteUrl);
                if ($result["processed"] === true && $result["status"] === "ENVIADO") {
                    $summary["sent"]++;
                } elseif ($result["status"] === "ERRO") {
                    $summary["failed"]++;
                } else {
                    $summary["skipped"]++;
                }
            }
        }

        return $summary;
    }

    /** @return list<array<string,mixed>> */
    public function reservarLote(int $limit = 50, ?int $companyId = null, ?int $queueId = null): array
    {
        $this->recuperarReservasVencidas();
        return $this->repositorioFila->reservarLote($limit, $companyId, $queueId);
    }

    /** @return array{processed:bool,status:string,id:int,sent?:int,failed?:int,error?:string,http_code?:int} */
    private function entregarEvento(array $event, string $remoteUrl): array
    {
        try {
            $result = $this->enviarEventoRemoto($event, $remoteUrl);
        } catch (\Throwable $exception) {
            $result = [
                "ok" => false,
                "error" => "Payload de sincronização inválido: " . $exception->getMessage(),
                "http_code" => 0,
            ];
        }
        $id = (int) $event["id"];
        if ($result["ok"] === true) {
            try {
                $this->repositorioMapeamentos->aplicar([$event], (array) ($result["response"] ?? []));
                $this->marcarComoEnviados([$event]);
            } catch (\Throwable $exception) {
                $this->marcarComoFalha(
                    [$event],
                    "Mapeamento remoto inválido: " . $exception->getMessage(),
                    0,
                    true,
                );
                return [
                    "processed" => false,
                    "status" => "ERRO",
                    "id" => $id,
                    "error" => "Mapeamento remoto inválido: " . $exception->getMessage(),
                    "http_code" => (int) ($result["http_code"] ?? 0),
                ];
            }
            // Fora do try acima: o evento já está ENVIADO. A limpeza do
            // snapshot é só arrumação e não pode marcar falha nele.
            $this->limparSnapshotRelatorio($event);
            return ["processed" => true, "status" => "ENVIADO", "id" => $id];
        }

        $error = $result["error"];
        $this->marcarComoFalha([$event], $error, (int) ($result["http_code"] ?? 0));
        return [
            "processed" => false,
            "status" => "ERRO",
            "id" => $id,
            "error" => $error,
            "http_code" => $result["http_code"],
        ];
    }

    /** @return array{processed:bool,status:string,id:int,sent:int,failed:int,error?:string,http_code?:int} */
    private function entregarLote(array $events, string $remoteUrl): array
    {
        $firstId = (int) ($events[0]["id"] ?? 0);
        try {
            $result = $this->enviarLote($events, $remoteUrl);
        } catch (\Throwable $exception) {
            $result = [
                "ok" => false,
                "error" => "Payload de sincronização inválido: " . $exception->getMessage(),
                "http_code" => 0,
            ];
        }
        if ($result["ok"] === true) {
            try {
                $this->repositorioMapeamentos->aplicar($events, (array) ($result["response"] ?? []));
                $this->marcarComoEnviados($events);
                return [
                    "processed" => true,
                    "status" => "ENVIADO",
                    "id" => $firstId,
                    "sent" => count($events),
                    "failed" => 0,
                ];
            } catch (\Throwable $exception) {
                $error = "Mapeamento remoto inválido: " . $exception->getMessage();
                if (count($events) > 1) {
                    return $this->entregarLotePorEvento($events, $remoteUrl, $error, true);
                }
                $this->marcarComoFalha($events, $error, 0, true);
                return [
                    "processed" => false,
                    "status" => "ERRO",
                    "id" => $firstId,
                    "sent" => 0,
                    "failed" => count($events),
                    "error" => $error,
                    "http_code" => (int) ($result["http_code"] ?? 0),
                ];
            }
        }

        $httpCode = (int) ($result["http_code"] ?? 0);
        // Respostas 4xx normalmente apontam para um único payload inválido.
        // Tente os eventos separadamente para que os válidos avancem. Falhas
        // de rede, 5xx e 429 continuam usando uma única reserva do lote.
        if ($httpCode >= 400 && $httpCode < 500 && !in_array($httpCode, [408, 429], true) && count($events) > 1) {
            return $this->entregarLotePorEvento($events, $remoteUrl, $result["error"], false);
        }
        $this->marcarComoFalha($events, $result["error"], $httpCode);
        return [
            "processed" => false,
            "status" => "ERRO",
            "id" => $firstId,
            "sent" => 0,
            "failed" => count($events),
            "error" => $result["error"],
            "http_code" => $httpCode,
        ];
    }

    /** @param list<array<string,mixed>> $events */
    private function entregarLotePorEvento(
        array $events,
        string $remoteUrl,
        string $fallbackError,
        bool $mappingFailure,
    ): array {
        $sent = 0;
        $failed = 0;
        $firstId = (int) ($events[0]["id"] ?? 0);
        foreach ($events as $event) {
            if ($mappingFailure) {
                $this->marcarComoFalha([$event], $fallbackError, 0, true);
                $failed++;
                continue;
            }
            $result = $this->entregarEvento($event, $remoteUrl);
            if (($result["status"] ?? "") === "ENVIADO") {
                $sent++;
            } else {
                $failed++;
            }
        }
        return [
            "processed" => $failed === 0,
            "status" => $failed === 0 ? "ENVIADO" : "ERRO",
            "id" => $firstId,
            "sent" => $sent,
            "failed" => $failed,
            "error" => $failed > 0 ? $fallbackError : null,
        ];
    }

    /** @return array{ok:bool,error:string,http_code:int,response?:array<string,mixed>} */
    private function enviarEventoRemoto(array $event, string $remoteUrl): array
    {
        $payload = $this->decodificarCarga($event);
        if (is_array($payload) && ($payload["action"] ?? "") === "RELATORIO_AUDITORIA_PUBLICADO") {
            return $this->enviarRelatorioRemoto($event, $remoteUrl, $payload);
        }
        // Frente operacional: a foto de falha sobe ao Central junto com o evento.
        if (is_array($payload) && ($payload["action"] ?? "") === "KEYENCE_IMAGEM_EVIDENCIA_RECEBIDA") {
            $imageResult = $this->enviarImagemEvidenciaRemota($event, $remoteUrl, $payload);
            if ($imageResult !== null) {
                return $imageResult;
            }
        }

        $body = json_encode([
            "event_uuid" => $event["event_uuid"],
            "company_id" => $this->idEmpresaRemota($event),
            "aggregate_type" => $event["aggregate_type"],
            "aggregate_id" => (int) $event["aggregate_id"],
            "payload" => $payload,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->postarJson($remoteUrl, $body, (int) $event["company_id"]);
    }

    /** @param array<string,mixed> $payload @return array{ok:bool,error:string,http_code:int,response?:array<string,mixed>} */
    private function enviarRelatorioRemoto(array $event, string $remoteUrl, array $payload): array
    {
        $data = is_array($payload["data"] ?? null) ? $payload["data"] : [];
        $remoteManifestId = filter_var($data["remote_romaneio_id"] ?? null, FILTER_VALIDATE_INT);
        $sourceManifestId = filter_var($data["source_romaneio_id"] ?? null, FILTER_VALIDATE_INT);
        $relativePath = trim((string) ($data["report_path"] ?? ""));
        $expectedHash = strtolower(trim((string) ($data["sha256"] ?? "")));
        $expectedSize = filter_var($data["size_bytes"] ?? null, FILTER_VALIDATE_INT);
        $evidenceNoReadCount = filter_var($data["evidence_no_read_count"] ?? 0, FILTER_VALIDATE_INT);
        $evidenceCount = filter_var($data["evidence_count"] ?? 0, FILTER_VALIDATE_INT);
        $evidenceExcessCount = filter_var($data["evidence_excess_count"] ?? 0, FILTER_VALIDATE_INT);
        $evidenceExcessEvidenceCount = filter_var($data["evidence_excess_evidence_count"] ?? 0, FILTER_VALIDATE_INT);
        $evidenceWrongProductCount = filter_var($data["evidence_wrong_product_count"] ?? 0, FILTER_VALIDATE_INT);
        $evidenceWrongProductEvidenceCount = filter_var($data["evidence_wrong_product_evidence_count"] ?? 0, FILTER_VALIDATE_INT);
        if ($sourceManifestId === false || (int) $sourceManifestId <= 0
            || preg_match('/\A[a-f0-9]{64}\z/', $expectedHash) !== 1
            || $expectedSize === false || (int) $expectedSize < 5
            || (int) $expectedSize > self::TAMANHO_MAXIMO_RELATORIO
            || $evidenceNoReadCount === false || (int) $evidenceNoReadCount < 0
            || $evidenceCount === false || (int) $evidenceCount < 0 || (int) $evidenceCount > (int) $evidenceNoReadCount
            || $evidenceExcessCount === false || (int) $evidenceExcessCount < 0
            || $evidenceExcessEvidenceCount === false || (int) $evidenceExcessEvidenceCount < 0 || (int) $evidenceExcessEvidenceCount > (int) $evidenceExcessCount
            || $evidenceWrongProductCount === false || (int) $evidenceWrongProductCount < 0
            || $evidenceWrongProductEvidenceCount === false || (int) $evidenceWrongProductEvidenceCount < 0 || (int) $evidenceWrongProductEvidenceCount > (int) $evidenceWrongProductCount) {
            return ["ok" => false, "error" => "Metadados do PDF do romaneio inválidos.", "http_code" => 422];
        }
        if ($remoteManifestId === false || (int) $remoteManifestId <= 0) {
            return ["ok" => false, "error" => "Romaneio ainda sem mapeamento remoto; a sincronização será tentada novamente.", "http_code" => 503];
        }

        $storageRoot = dirname(__DIR__, 3) . "/armazenamento";
        $path = trace_image_storage_path($storageRoot, $relativePath);
        if ($path === null) {
            return ["ok" => false, "error" => "Snapshot do PDF do romaneio ausente.", "http_code" => 503];
        }
        $size = filesize($path);
        if ($size === false || (int) $size !== (int) $expectedSize || $size > self::TAMANHO_MAXIMO_RELATORIO) {
            return ["ok" => false, "error" => "Integridade do PDF do romaneio inválida.", "http_code" => 422];
        }
        $body = file_get_contents($path);
        if (!is_string($body) || strlen($body) !== (int) $size
            || !str_starts_with($body, "%PDF-")
            || !hash_equals($expectedHash, hash("sha256", $body))) {
            return ["ok" => false, "error" => "Integridade do PDF do romaneio inválida.", "http_code" => 422];
        }

        return $this->clienteHttp->postarArquivo(
            $remoteUrl,
            $body,
            $this->obterTokenRemoto((int) $event["company_id"]),
            [
                "X-Trace-Event-UUID" => (string) ($event["event_uuid"] ?? ""),
                "X-Trace-Source-Romaneio-Id" => (string) (int) $sourceManifestId,
                "X-Trace-Remote-Romaneio-Id" => (string) (int) $remoteManifestId,
                "X-Trace-Report-SHA256" => $expectedHash,
                "X-Trace-Report-Evidence-Identity" => (string) ($data["evidence_identity_sha256"] ?? ""),
                "X-Trace-Report-No-Read-Count" => (string) (int) $evidenceNoReadCount,
                "X-Trace-Report-Evidence-Count" => (string) (int) $evidenceCount,
                "X-Trace-Report-Excess-Count" => (string) (int) $evidenceExcessCount,
                "X-Trace-Report-Excess-Evidence-Count" => (string) (int) $evidenceExcessEvidenceCount,
                "X-Trace-Report-Wrong-Product-Count" => (string) (int) $evidenceWrongProductCount,
                "X-Trace-Report-Wrong-Product-Evidence-Count" => (string) (int) $evidenceWrongProductEvidenceCount,
            ],
        );
    }

    /**
     * Frente operacional: envia o JPEG da foto de falha com o evento no
     * cabeçalho X-Trace-Event. Retorna null para seguir com o JSON comum quando
     * o arquivo não está disponível ou íntegro no PC, ou quando o Central ainda
     * não aceita a foto (HTTP 415): o evento chega e a foto continua no PC.
     *
     * @param array<string,mixed> $payload
     * @return array{ok:bool,error:string,http_code:int,response?:array<string,mixed>}|null
     */
    private function enviarImagemEvidenciaRemota(array $event, string $remoteUrl, array $payload): ?array
    {
        $data = is_array($payload["data"] ?? null) ? $payload["data"] : [];
        $image = is_array($data["image"] ?? null) ? $data["image"] : [];
        $expectedHash = strtolower(trim((string) ($image["sha256"] ?? "")));
        $relativePath = trim((string) ($image["path"] ?? ""));
        if (preg_match('/\A[a-f0-9]{64}\z/', $expectedHash) !== 1 || $relativePath === "") {
            return null;
        }
        $path = trace_image_storage_path(dirname(__DIR__, 3) . "/armazenamento", $relativePath);
        $size = $path === null ? false : filesize($path);
        if ($path === null || $size === false || $size < 1 || $size > 10 * 1024 * 1024) {
            return null;
        }
        $body = file_get_contents($path);
        if (!is_string($body) || strlen($body) !== (int) $size || !hash_equals($expectedHash, hash("sha256", $body))) {
            return null;
        }
        $eventJson = json_encode([
            "event_uuid" => $event["event_uuid"],
            "company_id" => $this->idEmpresaRemota($event),
            "aggregate_type" => $event["aggregate_type"],
            "aggregate_id" => (int) $event["aggregate_id"],
            "payload" => $payload,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $result = $this->clienteHttp->postarArquivo(
            $remoteUrl,
            $body,
            $this->obterTokenRemoto((int) $event["company_id"]),
            ["X-Trace-Event" => base64_encode($eventJson)],
            "image/jpeg",
        );
        if ($result["ok"] !== true && (int) ($result["http_code"] ?? 0) === 415) {
            return null;
        }

        return $result;
    }

    /** @param list<array<string,mixed>> $events */
    private function loteContemRelatorio(array $events): bool
    {
        foreach ($events as $event) {
            if ($this->eventoEnviaArquivo($event)) {
                return true;
            }
        }
        return false;
    }

    /**
     * PDF do romaneio e foto de falha vão em requisição própria
     * (enviarEventoRemoto). Os demais eventos do lote seguem juntos em um único
     * POST, na mesma ordem da reserva, para a leitura e a contagem não
     * esperarem dezenas de requisições quando há foto no lote.
     *
     * @param list<array<string,mixed>> $events
     * @return array{processed:bool,status:string,id:int,sent:int,failed:int,error?:string|null}
     */
    private function entregarLoteSeparandoArquivos(array $events, string $remoteUrl): array
    {
        $sent = 0;
        $failed = 0;
        $errors = [];
        $segment = [];
        $flush = function () use (&$segment, &$sent, &$failed, &$errors, $remoteUrl): void {
            if ($segment === []) {
                return;
            }
            $result = $this->entregarLote($segment, $remoteUrl);
            $sent += (int) ($result["sent"] ?? 0);
            $failed += (int) ($result["failed"] ?? 0);
            if (($result["error"] ?? null) !== null) {
                $errors[] = (string) $result["error"];
            }
            $segment = [];
        };
        foreach ($events as $event) {
            if (!$this->eventoEnviaArquivo($event)) {
                $segment[] = $event;
                continue;
            }
            $flush();
            $result = $this->entregarEvento($event, $remoteUrl);
            if (($result["status"] ?? "") === "ENVIADO") {
                $sent++;
            } else {
                $failed++;
                if (($result["error"] ?? null) !== null) {
                    $errors[] = (string) $result["error"];
                }
            }
        }
        $flush();
        return [
            "processed" => $failed === 0,
            "status" => $failed === 0 ? "ENVIADO" : "ERRO",
            "id" => (int) ($events[0]["id"] ?? 0),
            "sent" => $sent,
            "failed" => $failed,
            "error" => $errors === [] ? null : $errors[0],
        ];
    }

    /** @param array<string,mixed> $event */
    private function eventoEnviaArquivo(array $event): bool
    {
        $payload = json_decode((string) ($event["payload"] ?? ""), true);
        return is_array($payload)
            && in_array($payload["action"] ?? "", ["RELATORIO_AUDITORIA_PUBLICADO", "KEYENCE_IMAGEM_EVIDENCIA_RECEBIDA"], true);
    }

    /** @param array<string,mixed> $event */
    private function limparSnapshotRelatorio(array $event): void
    {
        $payload = json_decode((string) ($event["payload"] ?? ""), true);
        $relativePath = is_array($payload) && is_array($payload["data"] ?? null)
            ? trim((string) ($payload["data"]["report_path"] ?? ""))
            : "";
        if ($relativePath === "") {
            return;
        }
        // No sync-worker o armazenamento é montado somente leitura: o unlink
        // falha e, com o handler de avisos, vira ErrorException. Não propaga.
        try {
            $removed = trace_remove_image_storage_file(
                dirname(__DIR__, 3) . "/armazenamento",
                $relativePath,
            );
        } catch (\Throwable $exception) {
            $removed = false;
        }
        if ($removed === false) {
            error_log("Não foi possível remover o snapshot do PDF de romaneio já sincronizado.");
        }
    }

    /** @return array{ok:bool,error:string,http_code:int,response?:array<string,mixed>} */
    private function enviarLote(array $events, string $remoteUrl): array
    {
        $items = [];
        foreach ($events as $event) {
            $items[] = [
                "event_uuid" => $event["event_uuid"],
                "company_id" => $this->idEmpresaRemota($event),
                "aggregate_type" => $event["aggregate_type"],
                "aggregate_id" => (int) $event["aggregate_id"],
                "payload" => $this->decodificarCarga($event),
            ];
        }
        $body = json_encode(["events" => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $companyId = (int) ($events[0]["company_id"] ?? 0);
        return $this->postarJson($remoteUrl, $body, $companyId > 0 ? $companyId : null);
    }

    private function idEmpresaRemota(array $event): int
    {
        $remoteCompanyId = filter_var($event["remote_company_id"] ?? null, FILTER_VALIDATE_INT);
        return $remoteCompanyId !== false && (int) $remoteCompanyId > 0
            ? (int) $remoteCompanyId
            : (int) $event["company_id"];
    }

    /** @return array{ok:bool,error:string,http_code:int,response?:array<string,mixed>} */
    private function postarJson(string $remoteUrl, string $body, ?int $companyId = null): array
    {
        return $this->clienteHttp->postarJson($remoteUrl, $body, $this->obterTokenRemoto($companyId));
    }

    /** @return mixed */
    private function decodificarCarga(array $event): mixed
    {
        return $this->payloadSincronizacao->prepararEvento($event);
    }

    /** @param list<array<string,mixed>> $events */
    private function marcarComoEnviados(array $events): void
    {
        $this->repositorioFila->marcarComoEnviados($events);
    }

    /** @param list<array<string,mixed>> $events */
    private function marcarComoFalha(
        array $events,
        string $error,
        int $httpCode = 0,
        bool $permanentOverride = false,
    ): void
    {
        $permanent = $permanentOverride || (
            $httpCode >= 400 &&
            $httpCode < 500 &&
            !in_array($httpCode, [408, 429], true)
        );
        $this->repositorioFila->marcarComoFalha($events, $error, $permanent);
    }

    private function recuperarReservasVencidas(): void
    {
        $this->repositorioFila->recuperarReservasVencidas(self::RESERVA_EXPIRADA_APOS_MINUTOS);
    }

    private function obterUrlRemota(?int $companyId = null): string
    {
        if ($companyId !== null) {
            $configured = $this->repositorioFila->urlRemotaDaEmpresa($companyId);
            if ($configured !== "") {
                return \url_remota_segura($configured);
            }
        }
        return \url_remota_segura(trim((string) (getenv("SYNC_REMOTE_URL") ?: "")));
    }

    private function obterTokenRemoto(?int $companyId = null): string
    {
        $installation = $this->configuracaoInstalacaoLocal();
        if ($installation) {
            $installedCompanyId = (int) ($installation["company_id"] ?? 0);
            if ($companyId === null || $installedCompanyId === $companyId) {
                $normalized = strtolower(trim((string) ($installation["sync_token"] ?? "")));
                return preg_match('/\A[a-f0-9]{64}\z/', $normalized) === 1 ? $normalized : "";
            }
            // Nunca use um token global para enviar eventos de outra empresa
            // quando esta instalação já está vinculada a uma empresa.
            return "";
        }
        return trim((string) (getenv("SYNC_REMOTE_TOKEN") ?: ""));
    }

    private function obterIdEmpresaInstalada(): ?int
    {
        $installation = $this->configuracaoInstalacaoLocal();
        if ($installation === null || trim((string) ($installation["sync_token"] ?? "")) === "") {
            return null;
        }
        return (int) ($installation["company_id"] ?? 0);
    }

    /**
     * O worker cria este serviço para processar um lote; reutilizar a leitura
     * da instalação evita consultar a mesma credencial uma vez por evento.
     *
     * @return array{company_id:?int,sync_token:?string}|null
     */
    private function configuracaoInstalacaoLocal(): ?array
    {
        if (!$this->configuracaoInstalacaoCarregada) {
            $this->configuracaoInstalacao = $this->repositorioInstalacaoLocal->buscarConfiguracaoSincronizacao();
            $this->configuracaoInstalacaoCarregada = true;
        }
        return $this->configuracaoInstalacao;
    }

    private function obterUrlRemotaEmLote(): string
    {
        return \url_remota_segura(trim((string) (getenv("SYNC_REMOTE_BATCH_URL") ?: "")));
    }
}
