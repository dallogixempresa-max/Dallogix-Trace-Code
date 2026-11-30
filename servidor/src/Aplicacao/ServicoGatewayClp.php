<?php
declare(strict_types=1);

namespace App\Aplicacao;

use App\Persistencia\RepositorioComandosClp;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . "/../Persistencia/RepositorioComandosClp.php";
require_once __DIR__ . "/ServicoPausasCarregamento.php";

final class ExcecaoGatewayClp extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus,
    ) {
        parent::__construct($message);
    }
}

final class ServicoGatewayClp
{
    private const ESTADOS_FINAIS = ["APLICADO", "REJEITADO", "ERRO"];

    private readonly RepositorioComandosClp $repositorio;

    public function __construct(private readonly PDO $connection)
    {
        $this->repositorio = new RepositorioComandosClp($connection);
    }

    public function reservarComando(
        int $equipmentId,
        int $deviceId,
        ?int $priorityStopRequestId = null,
    ): ?array
    {
        $request = $this->reservarComandoUmaVez($equipmentId, $deviceId, $priorityStopRequestId);
        // A reserva usa SKIP LOCKED sobre o carregamento: se a leitura da última
        // saca estiver gravando nesse instante, a parada prioritária some da
        // consulta e o node-red só pediria de novo no ciclo de 2 s. Como a
        // parada da meta agora sai perto da hora da leitura, repete por pouco
        // tempo enquanto ela seguir pendente e liberada.
        for ($attempt = 0; $request === null && $priorityStopRequestId !== null && $attempt < 5; $attempt++) {
            if (!$this->paradaPrioritariaDisponivel($equipmentId, $priorityStopRequestId)) {
                break;
            }
            usleep(40_000);
            $request = $this->reservarComandoUmaVez($equipmentId, $deviceId, $priorityStopRequestId);
        }
        return $request;
    }

    private function paradaPrioritariaDisponivel(int $equipmentId, int $requestId): bool
    {
        if ($equipmentId <= 0 || $requestId <= 0) {
            return false;
        }
        $statement = $this->connection->prepare(
            "SELECT 1 FROM solicitacoes_comandos_clp r
             WHERE r.id = :id AND r.equipment_id = :equipment_id
               AND r.status = 'PENDENTE' AND r.command = 'PAUSAR_CARREGAMENTO'
               AND (r.liberar_apos IS NULL OR r.liberar_apos <= NOW(3))
               AND NOT EXISTS (
                   SELECT 1 FROM solicitacoes_comandos_clp processing
                   WHERE processing.equipment_id = r.equipment_id
                     AND processing.status = 'PROCESSANDO'
               )",
        );
        $statement->execute(["id" => $requestId, "equipment_id" => $equipmentId]);
        $available = $statement->fetchColumn() !== false;
        $statement->closeCursor();
        return $available;
    }

    private function reservarComandoUmaVez(
        int $equipmentId,
        int $deviceId,
        ?int $priorityStopRequestId = null,
    ): ?array
    {
        if (
            $equipmentId <= 0 ||
            $deviceId <= 0 ||
            ($priorityStopRequestId !== null && $priorityStopRequestId <= 0)
        ) {
            throw new ExcecaoGatewayClp("Equipamento e dispositivo são obrigatórios.", 422);
        }

        if ($priorityStopRequestId !== null) {
            $this->aguardarLiberacaoDaParada($equipmentId, $priorityStopRequestId);
        }

        $this->connection->beginTransaction();
        try {
            // Serializa os CLAIMs da mesma Dala. A emergência pode ultrapassar
            // outro comando em andamento, mas comandos comuns não são enviados
            // em paralelo pela mesma máquina.
            $equipmentLock = $this->connection->prepare(
                "SELECT id FROM equipamentos WHERE id = :equipment_id LIMIT 1 FOR UPDATE",
            );
            $equipmentLock->execute(["equipment_id" => $equipmentId]);
            if (!$equipmentLock->fetchColumn()) {
                $this->connection->commit();
                return null;
            }

            // Compatibilidade com instalações antigas: comandos removidos não
            // podem reaparecer na fila após uma reconexão. Preserve a solicitação.
            $retired = $this->connection->prepare(
                "UPDATE solicitacoes_comandos_clp
                 SET status = 'REJEITADO', completed_at = NOW(3),
                     response_message = 'Comando removido do Trace; controle exclusivo do painel físico.'
                 WHERE equipment_id = :equipment_id AND status = 'PENDENTE'
                   AND command IN ('EMERGENCIA', 'DESBLOQUEAR_MAQUINA')",
            );
            $retired->execute(["equipment_id" => $equipmentId]);

            $expired = $this->connection->prepare(
                "SELECT r.id, r.company_id, r.equipment_id, r.carregamento_id, r.command,
                        r.remote_command_id, c.remote_carregamento_id,
                        e.remote_equipment_id, e.equipment_code
                 FROM solicitacoes_comandos_clp r
                 JOIN carregamentos c ON c.id = r.carregamento_id
                 JOIN equipamentos e ON e.id = r.equipment_id
                 WHERE r.equipment_id = :equipment_id AND r.status = 'PROCESSANDO'
                   AND expires_at < NOW(3)
                 ORDER BY r.id FOR UPDATE",
            );
            $expired->execute(["equipment_id" => $equipmentId]);
            $expire = $this->connection->prepare(
                "UPDATE solicitacoes_comandos_clp
                 SET status = 'ERRO', completed_at = NOW(3),
                     response_message = 'Tempo de confirmação do gateway expirado.'
                 WHERE id = :id AND status = 'PROCESSANDO' AND expires_at < NOW(3)",
            );
            foreach ($expired->fetchAll() as $request) {
                $expire->execute(["id" => $request["id"]]);
                \record_operational_event(
                    $this->connection,
                    $this->atorDoDispositivo((int) $request["company_id"]),
                    "COMANDO_CLP_EXPIRADO",
                    "solicitacao_comando_clp",
                    (int) $request["id"],
                    [
                        "equipment_id" => (int) $request["equipment_id"],
                        "carregamento_id" => (int) $request["carregamento_id"],
                        "command" => $request["command"],
                        "device_id" => $deviceId,
                        "remote_command_id" => $request["remote_command_id"] === null
                            ? null : (int) $request["remote_command_id"],
                        "remote_carregamento_id" => $request["remote_carregamento_id"] === null
                            ? null : (int) $request["remote_carregamento_id"],
                        "remote_equipment_id" => $request["remote_equipment_id"] === null
                            ? null : (int) $request["remote_equipment_id"],
                        "equipment_code" => $request["equipment_code"],
                    ],
                );
            }

            // liberar_apos: a parada da meta só sai depois que a última saca
            // passa pelo leitor (sensor_eventos.php); até lá ela fica na fila.
            // Prioriza a pausa gerada pelo sensor sobre outros comandos ainda
            // pendentes, sem concorrer com uma escrita que já está PROCESSANDO.
            // O ID só pode apontar para uma pausa de segurança do carregamento
            // que o servidor já marcou como PAUSADO.
            $priorityStopFilter = $priorityStopRequestId === null
                ? ""
                : " AND (
                       r.command = 'EMERGENCIA'
                       OR (r.id = :priority_stop_request_id
                           AND r.command = 'PAUSAR_CARREGAMENTO'
                           AND c.state IN ('PAUSADO', 'FINALIZADO')
                           AND c.stop_reason IN (
                               'EXCESSO', 'PRODUTO_INCORRETO',
                               'COTA_PRODUTO_ATINGIDA', 'COTA_ROMANEIO_ATINGIDA'
                           ))
                   )";
            $statement = $this->connection->prepare(
                "SELECT r.id, r.company_id, r.equipment_id, r.carregamento_id, r.command, r.requested_at,
                        r.remote_command_id, c.remote_carregamento_id, c.state AS loading_state,
                        c.stop_reason,
                        (SELECT direction.command FROM solicitacoes_comandos_clp direction
                         WHERE direction.equipment_id = r.equipment_id
                           AND direction.company_id = r.company_id
                           AND direction.command IN ('REVERSAO_ATIVAR', 'REVERSAO_DESATIVAR')
                           AND direction.status = 'APLICADO'
                         ORDER BY direction.id DESC LIMIT 1) AS reversal_command,
                        e.remote_equipment_id, e.equipment_code
                 FROM solicitacoes_comandos_clp r
                 JOIN carregamentos c ON c.id = r.carregamento_id
                 JOIN equipamentos e ON e.id = r.equipment_id
                 WHERE r.equipment_id = :equipment_id AND r.status = 'PENDENTE'
                   AND r.command IN ('INICIAR_CARREGAMENTO', 'PAUSAR_CARREGAMENTO', 'REVERSAO_ATIVAR', 'REVERSAO_DESATIVAR')
                   AND (r.liberar_apos IS NULL OR r.liberar_apos <= NOW(3))
                   AND (
                       (r.command = 'EMERGENCIA' AND NOT EXISTS (
                           SELECT 1 FROM solicitacoes_comandos_clp processing
                           WHERE processing.equipment_id = r.equipment_id
                             AND processing.command = 'EMERGENCIA'
                             AND processing.status = 'PROCESSANDO'
                       ))
                       OR (r.command <> 'EMERGENCIA' AND NOT EXISTS (
                           SELECT 1 FROM solicitacoes_comandos_clp processing
                           WHERE processing.equipment_id = r.equipment_id
                             AND processing.status = 'PROCESSANDO'
                       ))
                   )
                   {$priorityStopFilter}
                 ORDER BY CASE WHEN r.command = 'EMERGENCIA' THEN 0 ELSE 1 END,
                          r.requested_at, r.id
                 LIMIT 1 FOR UPDATE SKIP LOCKED",
            );
            $parameters = ["equipment_id" => $equipmentId];
            if ($priorityStopRequestId !== null) {
                $parameters["priority_stop_request_id"] = $priorityStopRequestId;
            }
            // Ligar a esteira com uma parada por divergência ainda não
            // confirmada no PC (ex.: produto incorreto com a saca na esteira)
            // é recusado aqui, antes de chegar ao node-red. O central
            // pode ter liberado a própria linha sem o PC confirmar; adiar o
            // comando o faria disparar sozinho logo após a confirmação, então
            // ele termina REJEITADO e o próximo da fila segue na mesma reserva.
            while (true) {
                $statement->execute($parameters);
                $request = $statement->fetch();
                $statement->closeCursor();
                if (!$request) {
                    $this->connection->commit();
                    return null;
                }
                if (!self::bloqueadoPorParadaPendente($request)) {
                    break;
                }
                $this->rejeitarPorParadaPendente($request, $deviceId);
            }
            $update = $this->connection->prepare(
                "UPDATE solicitacoes_comandos_clp
                 SET status = 'PROCESSANDO', claimed_at = NOW(3),
                     expires_at = DATE_ADD(NOW(3), INTERVAL 2 MINUTE),
                     claimed_by_device_id = :device_id
                 WHERE id = :id AND status = 'PENDENTE'",
            );
            $update->execute(["id" => $request["id"], "device_id" => $deviceId]);
            if ($update->rowCount() !== 1) {
                throw new ExcecaoGatewayClp("Comando já foi reservado por outro gateway.", 409);
            }
            $this->connection->commit();
            $request["claimed_by_device_id"] = $deviceId;
            return $request;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            if ($exception instanceof ExcecaoGatewayClp) {
                throw $exception;
            }
            error_log("PLC gateway could not claim command: " . $exception->getMessage());
            throw new ExcecaoGatewayClp("Não foi possível reservar o comando industrial.", 500);
        }
    }

    /** Espera máxima por uma parada segurada (o limite de TRACE_GOAL_STOP_DELAY_MS mais folga). */
    private const ESPERA_MAXIMA_PARADA_SEGURADA_MS = 3200;

    /**
     * A reserva prioritária chegou antes de a parada da meta ser liberada
     * (liberar_apos): espera o que falta, fora da transação, em vez de devolver
     * vazio. Sem isso, um node-red com o fluxo anterior (que reserva na hora) ou
     * um pedido alguns milissegundos adiantado deixaria a parada para o ciclo
     * de 2 s. As duas datas vêm do mesmo relógio do banco.
     */
    private function aguardarLiberacaoDaParada(int $equipmentId, int $requestId): void
    {
        $statement = $this->connection->prepare(
            "SELECT liberar_apos, NOW(3) AS agora FROM solicitacoes_comandos_clp
             WHERE id = :id AND equipment_id = :equipment_id
               AND status = 'PENDENTE' AND command = 'PAUSAR_CARREGAMENTO'
               AND liberar_apos IS NOT NULL",
        );
        $statement->execute(["id" => $requestId, "equipment_id" => $equipmentId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        if (!is_array($row)) {
            return;
        }
        try {
            $utc = new \DateTimeZone("UTC");
            $release = new \DateTimeImmutable((string) $row["liberar_apos"], $utc);
            $now = new \DateTimeImmutable((string) $row["agora"], $utc);
        } catch (Throwable) {
            return;
        }
        $waitMs = (int) ceil(((float) $release->format("U.u") - (float) $now->format("U.u")) * 1000);
        if ($waitMs < 1 || $waitMs > self::ESPERA_MAXIMA_PARADA_SEGURADA_MS) {
            return;
        }
        usleep(($waitMs + 5) * 1000);
    }

    public function concluirComando(
        int $requestId,
        int $deviceId,
        string $status,
        string $message,
    ): array {
        if ($requestId <= 0 || $deviceId <= 0 || !in_array($status, self::ESTADOS_FINAIS, true)) {
            throw new ExcecaoGatewayClp(
                "request_id, dispositivo e status final válido são obrigatórios.",
                422,
            );
        }
        if (mb_strlen($message) > 1000) {
            throw new ExcecaoGatewayClp("message excede 1000 caracteres.", 422);
        }

        $this->connection->beginTransaction();
        try {
            // A API de comando bloqueia primeiro o carregamento e depois a
            // solicitação. Preserve a mesma ordem no ACK: inverter esses locks
            // permitia um deadlock quando o operador enviava outro comando.
            $lockedLoadingState = null;
            $lockedStopReason = "";
            if ($status === "APLICADO") {
                $candidate = $this->connection->prepare(
                    "SELECT command, carregamento_id, company_id
                     FROM solicitacoes_comandos_clp
                     WHERE id = :id AND claimed_by_device_id = :device_id
                       AND status = 'PROCESSANDO'
                       AND (expires_at IS NULL OR expires_at >= NOW(3))
                     LIMIT 1",
                );
                $candidate->execute(["id" => $requestId, "device_id" => $deviceId]);
                $candidateRequest = $candidate->fetch();
                $commandsThatChangeLoading = [
                    "INICIAR_CARREGAMENTO",
                    "PAUSAR_CARREGAMENTO",
                    "DESBLOQUEAR_MAQUINA",
                ];
                if ($candidateRequest && in_array($candidateRequest["command"], $commandsThatChangeLoading, true)) {
                    $loadingLock = $this->connection->prepare(
                        "SELECT state, stop_reason FROM carregamentos
                         WHERE id = :id AND company_id = :company_id LIMIT 1 FOR UPDATE",
                    );
                    $loadingLock->execute([
                        "id" => $candidateRequest["carregamento_id"],
                        "company_id" => $candidateRequest["company_id"],
                    ]);
                    $lockedLoading = $loadingLock->fetch();
                    if ($lockedLoading) {
                        $lockedLoadingState = $lockedLoading["state"];
                        $lockedStopReason = trim((string) ($lockedLoading["stop_reason"] ?? ""));
                    }
                }
            }

            $statement = $this->connection->prepare(
                "SELECT r.id, r.company_id, r.equipment_id, r.command, r.carregamento_id,
                        r.remote_command_id, c.remote_carregamento_id,
                        e.remote_equipment_id, e.equipment_code
                 FROM solicitacoes_comandos_clp r
                 JOIN carregamentos c ON c.id = r.carregamento_id
                 JOIN equipamentos e ON e.id = r.equipment_id
                 WHERE r.id = :id AND r.claimed_by_device_id = :device_id
                   AND r.status = 'PROCESSANDO'
                   AND (r.expires_at IS NULL OR r.expires_at >= NOW(3))
                 LIMIT 1 FOR UPDATE",
            );
            $statement->execute(["id" => $requestId, "device_id" => $deviceId]);
            $request = $statement->fetch();
            if (!$request) {
                throw new ExcecaoGatewayClp(
                    "Comando não está reservado por este dispositivo.",
                    404,
                );
            }

            $staleUnlock = false;
            $stateChanged = false;
            $stateTransition = null;
            if ($status === "APLICADO" && $request["command"] === "DESBLOQUEAR_MAQUINA") {
                $staleUnlock = $this->repositorio->ultimaSolicitacaoDeSeguranca(
                    (int) $request["carregamento_id"],
                ) !== $requestId;
                if ($staleUnlock) {
                    $status = "REJEITADO";
                    $message = "ACK de desbloqueio obsoleto após outra solicitação de segurança.";
                }
            }

            if ($status === "APLICADO" && in_array($request["command"], ["INICIAR_CARREGAMENTO", "PAUSAR_CARREGAMENTO"], true)) {
                $previousState = (string) $lockedLoadingState;
                $targetState = $request["command"] === "INICIAR_CARREGAMENTO"
                    ? "CARREGANDO"
                    : "PAUSADO";
                $allowedStates = $request["command"] === "INICIAR_CARREGAMENTO"
                    ? ["PREPARANDO", "PAUSADO"]
                    : ["PREPARANDO", "CARREGANDO", "PAUSADO", "FINALIZANDO", "FINALIZADO"];
                if (!in_array($previousState, $allowedStates, true)) {
                    $status = "ERRO";
                    $message = "O estado do carregamento mudou antes da confirmação física; o comando não foi aplicado ao estado local.";
                } elseif ($request["command"] === "INICIAR_CARREGAMENTO" && $lockedStopReason !== "") {
                    // Uma parada por divergência entrou durante a escrita (ou o
                    // início escapou da reserva). Ir para CARREGANDO deixaria o
                    // aviso sem confirmação possível: o estado local não muda e
                    // a parada já solicitada desliga a esteira.
                    $status = "ERRO";
                    $message = "Parada por divergência ({$lockedStopReason}) registrada antes da confirmação física; o carregamento não passou para CARREGANDO e aguarda a confirmação do operador no PC.";
                } elseif ($previousState !== "FINALIZADO") {
                    $stateUpdate = $this->connection->prepare(
                        "UPDATE carregamentos SET state = :state
                         WHERE id = :id AND company_id = :company_id AND state = :previous_state",
                    );
                    $stateUpdate->execute([
                        "state" => $targetState,
                        "id" => $request["carregamento_id"],
                        "company_id" => $request["company_id"],
                        "previous_state" => $previousState,
                    ]);
                    $stateChanged = $stateUpdate->rowCount() === 1;
                    if ($stateChanged) {
                        $stateTransition = [
                            "previous_state" => $previousState,
                            "state" => $targetState,
                            "command" => $request["command"],
                        ];
                    }
                }
            }

            $update = $this->connection->prepare(
                "UPDATE solicitacoes_comandos_clp
                 SET status = :status, completed_at = NOW(3), response_message = :message
                 WHERE id = :id AND claimed_by_device_id = :device_id
                   AND status = 'PROCESSANDO'
                   AND (expires_at IS NULL OR expires_at >= NOW(3))",
            );
            $update->execute([
                "status" => $status,
                "message" => $message === "" ? null : $message,
                "id" => $requestId,
                "device_id" => $deviceId,
            ]);
            if ($update->rowCount() !== 1) {
                throw new ExcecaoGatewayClp(
                    "Comando já concluído ou com prazo de confirmação expirado.",
                    409,
                );
            }

            $pauseAppliedAtEpochMs = null;
            $pauseStartedAtEpochMs = null;
            if (
                $status === "APLICADO"
                && in_array($request["command"], ["INICIAR_CARREGAMENTO", "PAUSAR_CARREGAMENTO"], true)
            ) {
                $pauseAppliedAtEpochMs = (int) round(microtime(true) * 1000);
                $pauseStartedAtEpochMs = ServicoPausasCarregamento::registrarComandoAplicado(
                    $this->connection,
                    (int) $request["company_id"],
                    (int) $request["carregamento_id"],
                    (string) $request["command"],
                    $pauseAppliedAtEpochMs,
                );
            }

            $actor = $this->atorDoDispositivo((int) $request["company_id"]);
            \record_operational_event(
                $this->connection,
                $actor,
                "COMANDO_CLP_CONCLUIDO",
                "solicitacao_comando_clp",
                $requestId,
                [
                    "equipment_id" => (int) $request["equipment_id"],
                    "carregamento_id" => (int) $request["carregamento_id"],
                    "command" => $request["command"],
                    "status" => $status,
                    "applied_at_epoch_ms" => $pauseAppliedAtEpochMs,
                    "pause_started_at_epoch_ms" => $pauseStartedAtEpochMs,
                    "message" => $message,
                    "device_id" => $deviceId,
                    "remote_command_id" => $request["remote_command_id"] === null
                        ? null : (int) $request["remote_command_id"],
                    "remote_carregamento_id" => $request["remote_carregamento_id"] === null
                        ? null : (int) $request["remote_carregamento_id"],
                    "remote_equipment_id" => $request["remote_equipment_id"] === null
                        ? null : (int) $request["remote_equipment_id"],
                    "equipment_code" => $request["equipment_code"],
                ],
            );

            if ($status === "APLICADO" && $request["command"] === "DESBLOQUEAR_MAQUINA") {
                $loading = $this->connection->prepare(
                    "UPDATE carregamentos SET state = 'PREPARANDO'
                     WHERE id = :id AND company_id = :company_id AND state = 'EMERGENCIA'",
                );
                $loading->execute([
                    "id" => $request["carregamento_id"],
                    "company_id" => $request["company_id"],
                ]);
                $stateChanged = $loading->rowCount() === 1;
                if ($stateChanged) {
                    \record_operational_event(
                        $this->connection,
                        $actor,
                        "ESTADO_CARREGAMENTO_ALTERADO",
                        "carregamento",
                        (int) $request["carregamento_id"],
                        [
                            "previous_state" => "EMERGENCIA",
                            "state" => "PREPARANDO",
                            "command_request_id" => $requestId,
                            "command" => $request["command"],
                            "device_id" => $deviceId,
                            "remote_carregamento_id" => $request["remote_carregamento_id"] === null
                                ? null : (int) $request["remote_carregamento_id"],
                        ],
                    );
                }
            }
            if (self::pausaRemotaSemMudancaLocal($status, $request, (string) $lockedLoadingState, $stateChanged)) {
                // O central pediu a pausa de um carregamento que o PC já tinha
                // pausado (parada automática). O UPDATE não muda linha e nenhum
                // ESTADO sairia; como o instantâneo não rebaixa mais o estado do
                // PC, o central ficaria em CARREGANDO sem conseguir encerrar.
                // Só sincroniza: localmente nada mudou e não há o que auditar.
                \enfileirar_evento_sincronizacao(
                    $this->connection,
                    $actor,
                    "ESTADO_CARREGAMENTO_ALTERADO",
                    "carregamento",
                    (int) $request["carregamento_id"],
                    [
                        "previous_state" => "PAUSADO",
                        "state" => "PAUSADO",
                        "local_state_unchanged" => true,
                        "command_request_id" => $requestId,
                        "command" => $request["command"],
                        "device_id" => $deviceId,
                        "remote_carregamento_id" => $request["remote_carregamento_id"] === null
                            ? null : (int) $request["remote_carregamento_id"],
                    ],
                );
            }
            if ($stateChanged && $stateTransition !== null) {
                \record_operational_event(
                    $this->connection,
                    $actor,
                    "ESTADO_CARREGAMENTO_ALTERADO",
                    "carregamento",
                    (int) $request["carregamento_id"],
                    [
                        "previous_state" => $stateTransition["previous_state"],
                        "state" => $stateTransition["state"],
                        "command_request_id" => $requestId,
                        "command" => $stateTransition["command"],
                        "device_id" => $deviceId,
                        "remote_carregamento_id" => $request["remote_carregamento_id"] === null
                            ? null : (int) $request["remote_carregamento_id"],
                    ],
                );
            }
            $this->connection->commit();
            return [
                "request_id" => $requestId,
                "command" => $request["command"],
                "status" => $status,
                "state_changed" => $stateChanged,
                "stale" => $staleUnlock,
            ];
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            if ($exception instanceof ExcecaoGatewayClp) {
                throw $exception;
            }
            error_log("PLC gateway could not complete command: " . $exception->getMessage());
            throw new ExcecaoGatewayClp("Não foi possível concluir o comando industrial.", 500);
        }
    }

    /**
     * Só a pausa vinda do central (remote_command_id) e aplicada sobre um
     * carregamento já PAUSADO no PC. Pausas automáticas locais seguem como
     * antes: o central recebe o evento da própria divergência.
     *
     * @param array<string,mixed> $request
     */
    private static function pausaRemotaSemMudancaLocal(
        string $status,
        array $request,
        string $previousState,
        bool $stateChanged,
    ): bool {
        return $status === "APLICADO"
            && $request["command"] === "PAUSAR_CARREGAMENTO"
            && $request["remote_command_id"] !== null
            && $previousState === "PAUSADO"
            && !$stateChanged;
    }

    /**
     * O PC recusa ligar a esteira enquanto houver um stop_reason
     * (ServicoComandoClp). O gateway aplica a mesma regra ao INICIAR que
     * chegou por outra via, como o "Ligar" do central.
     *
     * @param array<string,mixed> $request
     */
    private static function bloqueadoPorParadaPendente(array $request): bool
    {
        return $request["command"] === "INICIAR_CARREGAMENTO"
            && trim((string) ($request["stop_reason"] ?? "")) !== "";
    }

    /** @param array<string,mixed> $request */
    private function rejeitarPorParadaPendente(array $request, int $deviceId): void
    {
        $stopReason = trim((string) $request["stop_reason"]);
        $message = "Comando recusado pelo PC da máquina: o carregamento está parado por divergência ({$stopReason}) "
            . "e a remoção da unidade e a parada física ainda não foram confirmadas no PC; a esteira não foi ligada. "
            . "Confirme no PC e envie o comando novamente.";
        $reject = $this->connection->prepare(
            "UPDATE solicitacoes_comandos_clp
             SET status = 'REJEITADO', completed_at = NOW(3), response_message = :message
             WHERE id = :id AND status = 'PENDENTE'",
        );
        $reject->execute(["message" => $message, "id" => $request["id"]]);
        if ($reject->rowCount() !== 1) {
            throw new ExcecaoGatewayClp("Comando já foi reservado por outro gateway.", 409);
        }
        // Mesmo evento do ACK do node-red: o central marca o próprio comando
        // como REJEITADO e mostra o motivo a quem pediu.
        \record_operational_event(
            $this->connection,
            $this->atorDoDispositivo((int) $request["company_id"]),
            "COMANDO_CLP_CONCLUIDO",
            "solicitacao_comando_clp",
            (int) $request["id"],
            [
                "equipment_id" => (int) $request["equipment_id"],
                "carregamento_id" => (int) $request["carregamento_id"],
                "command" => $request["command"],
                "status" => "REJEITADO",
                "applied_at_epoch_ms" => null,
                "pause_started_at_epoch_ms" => null,
                "message" => $message,
                "device_id" => $deviceId,
                "blocked_by_stop_reason" => $stopReason,
                "remote_command_id" => $request["remote_command_id"] === null
                    ? null : (int) $request["remote_command_id"],
                "remote_carregamento_id" => $request["remote_carregamento_id"] === null
                    ? null : (int) $request["remote_carregamento_id"],
                "remote_equipment_id" => $request["remote_equipment_id"] === null
                    ? null : (int) $request["remote_equipment_id"],
                "equipment_code" => $request["equipment_code"],
            ],
        );
    }

    /** @return array{id:null, company_id:int} */
    private function atorDoDispositivo(int $companyId): array
    {
        return ["id" => null, "company_id" => $companyId];
    }
}
