<?php

declare(strict_types=1);

namespace App\Persistencia;

use PDO;

final class RepositorioCarregamentosEventos
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function localizarPorIdRemoto(int $companyId, int $remoteId, int $equipmentId): ?int
    {
        $statement = $this->connection->prepare(
            "SELECT id FROM carregamentos WHERE company_id = :company_id
             AND id = :remote_id AND equipment_id = :equipment_id LIMIT 1",
        );
        $statement->execute([
            "company_id" => $companyId,
            "remote_id" => $remoteId,
            "equipment_id" => $equipmentId,
        ]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public function localizarPorOrigem(int $companyId, int $installationId, int $sourceId): ?int
    {
        $statement = $this->connection->prepare(
            "SELECT id FROM carregamentos WHERE company_id = :company_id
             AND remote_installation_id = :installation_id
             AND remote_carregamento_id = :source_id LIMIT 1",
        );
        $statement->execute([
            "company_id" => $companyId,
            "installation_id" => $installationId,
            "source_id" => $sourceId,
        ]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public function localizar(
        int $companyId,
        int $installationId,
        ?int $equipmentId,
        int $candidateId,
        int $sourceId,
    ): ?int {
        if (($candidateId <= 0 && $sourceId <= 0) || $equipmentId === null) {
            return null;
        }
        if ($candidateId > 0) {
            $remoteId = $this->localizarPorIdRemoto($companyId, $candidateId, $equipmentId);
            if ($remoteId !== null) {
                return $remoteId;
            }
        }

        return $sourceId > 0
            ? $this->localizarPorOrigem($companyId, $installationId, $sourceId)
            : null;
    }

    /**
     * Insere um carregamento novo ou atualiza o registro associado à origem.
     * A transação pertence ao chamador.
     *
     * @param array{company_id:int,installation_id:int,source_id:int,equipment_id:int,manifest_id:int,truck_id:int,state:string,started_at:string} $data
     */
    public function salvar(array $data, ?int $loadingId): int
    {
        $values = [
            "remote_id" => $data["source_id"],
            "installation_id" => $data["installation_id"],
            "equipment_id" => $data["equipment_id"],
            "romaneio_id" => $data["manifest_id"],
            "truck_id" => $data["truck_id"],
            "state" => $data["state"],
            "started_at" => $data["started_at"],
            "company_id" => $data["company_id"],
        ];
        if ($loadingId !== null && $loadingId > 0) {
            $this->connection->prepare(
                "UPDATE carregamentos SET remote_installation_id = :installation_id,
                 remote_carregamento_id = :remote_id, equipment_id = :equipment_id,
                 romaneio_id = :romaneio_id, truck_id = :truck_id, state = :state,
                 -- A sincronização registra um início quando conhece um, nunca apaga o
                 -- que já está gravado: quem zera started_at é desvincularDala().
                 started_at = COALESCE(:started_at, started_at)
                 WHERE id = :id AND company_id = :company_id",
            )->execute([...$values, "id" => $loadingId]);
            return $loadingId;
        }

        $this->connection->prepare(
            "INSERT INTO carregamentos
             (company_id, remote_installation_id, remote_carregamento_id, equipment_id,
              romaneio_id, truck_id, state, started_at)
             VALUES (:company_id, :installation_id, :remote_id, :equipment_id,
                     :romaneio_id, :truck_id, :state, :started_at)",
        )->execute($values);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * [romaneios] Evento atrasado do PC não reabre carregamento que o central
     * já encerrou ou cancelou.
     *
     * @return bool false quando o carregamento já estava FINALIZADO no central
     */
    public function desvincularDala(int $companyId, int $loadingId): bool
    {
        $this->connection->prepare(
            "UPDATE carregamentos
             SET equipment_id = NULL, state = 'AGUARDANDO', started_at = NULL
             WHERE id = :id AND company_id = :company_id AND state <> 'FINALIZADO'",
        )->execute(["id" => $loadingId, "company_id" => $companyId]);

        return $this->obterEstado($companyId, $loadingId) !== "FINALIZADO";
    }

    /**
     * @return bool false quando o carregamento já estava FINALIZADO no central
     */
    public function vincularDala(int $companyId, int $loadingId, int $equipmentId): bool
    {
        $this->connection->prepare(
            "UPDATE carregamentos
             SET equipment_id = :equipment_id, state = 'AGUARDANDO', started_at = NULL
             WHERE id = :id AND company_id = :company_id AND state <> 'FINALIZADO'",
        )->execute([
            "equipment_id" => $equipmentId,
            "id" => $loadingId,
            "company_id" => $companyId,
        ]);

        return $this->obterEstado($companyId, $loadingId) !== "FINALIZADO";
    }

    /**
     * Estado vindo do PC. Um evento atrasado (fila parada por falta de rede)
     * não reabre um carregamento que o central já encerrou ou cancelou.
     *
     * @return bool false quando o carregamento já estava FINALIZADO no central
     */
    public function atualizarEstado(int $companyId, int $loadingId, string $state): bool
    {
        $statement = $this->connection->prepare(
            "UPDATE carregamentos SET state = :state
             WHERE id = :id AND company_id = :company_id AND state <> 'FINALIZADO'",
        );
        $statement->execute(["state" => $state, "id" => $loadingId, "company_id" => $companyId]);
        if ($statement->rowCount() > 0) {
            return true;
        }
        // rowCount() do MySQL conta só linhas alteradas: o mesmo estado repetido
        // também dá 0 e não é um evento ignorado.
        return $this->obterEstado($companyId, $loadingId) !== "FINALIZADO";
    }

    public function obterEstado(int $companyId, int $loadingId): ?string
    {
        $statement = $this->connection->prepare(
            "SELECT state FROM carregamentos WHERE id = :id AND company_id = :company_id LIMIT 1",
        );
        $statement->execute(["id" => $loadingId, "company_id" => $companyId]);
        $state = $statement->fetchColumn();

        return $state === false ? null : strtoupper((string) $state);
    }

    /**
     * Outro carregamento ainda ativo para o mesmo romaneio e caminhão. O mesmo
     * caminhão não pode estar em operação em duas Dalas ao mesmo tempo.
     */
    public function localizarOutroAtivoDoCaminhao(int $companyId, int $manifestId, int $truckId, ?int $exceptLoadingId): ?int
    {
        $statement = $this->connection->prepare(
            "SELECT id FROM carregamentos
             WHERE company_id = :company_id AND romaneio_id = :romaneio_id AND truck_id = :truck_id
               AND state <> 'FINALIZADO' AND id <> :except_id
             ORDER BY id LIMIT 1",
        );
        $statement->execute([
            "company_id" => $companyId,
            "romaneio_id" => $manifestId,
            "truck_id" => $truckId,
            "except_id" => $exceptLoadingId ?? 0,
        ]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * Pausa pedida pelo central e aplicada num PC que já estava pausado: só
     * corrige um central que ficou em operação. O evento pode chegar depois de
     * o central encerrar a carga e não pode reabri-la.
     */
    public function pausarSeEmOperacao(int $companyId, int $loadingId): bool
    {
        $statement = $this->connection->prepare(
            "UPDATE carregamentos SET state = 'PAUSADO'
             WHERE id = :id AND company_id = :company_id AND state IN ('CARREGANDO', 'FINALIZANDO')",
        );
        $statement->execute(["id" => $loadingId, "company_id" => $companyId]);

        return $statement->rowCount() > 0;
    }

    public function finalizar(int $companyId, int $loadingId): void
    {
        $this->connection->prepare(
            "UPDATE carregamentos SET state = 'FINALIZADO', finished_at = COALESCE(finished_at, NOW())
             WHERE id = :id AND company_id = :company_id",
        )->execute(["id" => $loadingId, "company_id" => $companyId]);
    }

    /** Carregamento do PC recusado porque o caminhão já opera em outra Dala. */
    public function registrarConflito(
        int $companyId,
        int $loadingId,
        string $justification = "RECUSADO: CAMINHÃO JÁ EM CARREGAMENTO EM OUTRA DALA",
    ): void {
        $this->connection->prepare(
            "UPDATE carregamentos
             SET state = 'FINALIZADO', finished_at = COALESCE(finished_at, NOW()),
                 finish_justification = COALESCE(finish_justification, :justification)
             WHERE id = :id AND company_id = :company_id",
        )->execute(["id" => $loadingId, "company_id" => $companyId, "justification" => $justification]);
    }

    public function finalizarPorRomaneio(int $companyId, int $manifestId): void
    {
        $this->connection->prepare(
            "UPDATE carregamentos
             SET state = 'FINALIZADO', finished_at = COALESCE(finished_at, NOW()),
                 finish_justification = COALESCE(finish_justification, 'ROMANEIO CANCELADO POR SINCRONIZAÇÃO')
             WHERE company_id = :company_id AND romaneio_id = :romaneio_id
               AND state <> 'FINALIZADO'",
        )->execute(["company_id" => $companyId, "romaneio_id" => $manifestId]);
    }
}
