<?php

declare(strict_types=1);

namespace App\Persistencia;

use PDO;
use PDOStatement;
use RuntimeException;

final class RepositorioMapeamentosSincronizacao
{
    public function __construct(private readonly PDO $connection)
    {
    }

    /**
     * @param list<array<string,mixed>> $events
     * @param array<string,mixed> $response
     */
    public function aplicar(array $events, array $response): void
    {
        $mappings = $response["data"]["mappings"] ?? [];
        if (!is_array($mappings) || $mappings === []) {
            return;
        }

        $eventsByUuid = [];
        foreach ($events as $event) {
            $eventUuid = trim((string) ($event["event_uuid"] ?? ""));
            $eventCompanyId = (int) ($event["company_id"] ?? 0);
            if ($eventUuid !== "" && $eventCompanyId > 0) {
                $eventsByUuid[$eventUuid] = $eventCompanyId;
            }
        }

        $this->connection->beginTransaction();
        try {
            // Prepara cada SQL só quando necessário e o reutiliza no restante do lote.
            $updateEquipment = null;
            $updateManifest = null;
            $updateTruck = null;
            $updateLoading = null;
            $findProductLink = null;
            $updateProduct = null;

            foreach ($mappings as $mapping) {
                if (!is_array($mapping)) {
                    throw new RuntimeException("Mapeamento remoto inválido.");
                }

                $eventUuid = trim((string) ($mapping["event_uuid"] ?? ""));
                if ($eventUuid === "" || !isset($eventsByUuid[$eventUuid])) {
                    throw new RuntimeException("Mapeamento remoto não corresponde ao lote enviado.");
                }

                $local = is_array($mapping["local"] ?? null) ? $mapping["local"] : [];
                $remote = is_array($mapping["remote"] ?? null) ? $mapping["remote"] : [];
                $companyId = $eventsByUuid[$eventUuid];

                $updateEquipment = $this->atualizarIdentificador(
                    $updateEquipment,
                    "UPDATE equipamentos SET remote_equipment_id = :remote_id
                     WHERE id = :id AND company_id = :company_id",
                    (int) ($local["equipment_id"] ?? 0),
                    (int) ($remote["equipment_id"] ?? 0),
                    $companyId,
                );
                $updateManifest = $this->atualizarIdentificador(
                    $updateManifest,
                    "UPDATE romaneios SET remote_romaneio_id = :remote_id
                     WHERE id = :id AND company_id = :company_id",
                    (int) ($local["romaneio_id"] ?? 0),
                    (int) ($remote["romaneio_id"] ?? 0),
                    $companyId,
                );

                $localTruckId = (int) ($local["truck_id"] ?? 0);
                $remoteTruckId = (int) ($remote["truck_id"] ?? 0);
                $localManifestId = (int) ($local["romaneio_id"] ?? 0);
                if ($localTruckId > 0 && $remoteTruckId > 0) {
                    $updateTruck = $this->prepararStatement(
                        $updateTruck,
                        "UPDATE romaneio_caminhoes SET remote_truck_id = :remote_id
                         WHERE id = :id AND romaneio_id = :romaneio_id
                           AND EXISTS (SELECT 1 FROM romaneios r
                                       WHERE r.id = romaneio_caminhoes.romaneio_id AND r.company_id = :company_id)",
                    );
                    $updateTruck->execute([
                        "remote_id" => $remoteTruckId,
                        "id" => $localTruckId,
                        "romaneio_id" => $localManifestId,
                        "company_id" => $companyId,
                    ]);
                }

                $updateLoading = $this->atualizarIdentificador(
                    $updateLoading,
                    "UPDATE carregamentos SET remote_carregamento_id = :remote_id
                     WHERE id = :id AND company_id = :company_id",
                    (int) ($local["carregamento_id"] ?? 0),
                    (int) ($remote["carregamento_id"] ?? 0),
                    $companyId,
                );

                // [produtos] Vincula o produto local ao do Central. Se outro
                // produto local já tem esse id, o instantâneo resolve: não
                // derruba o lote por violar a chave única.
                $localProductId = (int) ($local["product_id"] ?? 0);
                $remoteProductId = (int) ($remote["product_id"] ?? 0);
                if ($localProductId > 0 && $remoteProductId > 0) {
                    $findProductLink ??= $this->connection->prepare(
                        "SELECT id FROM produtos
                         WHERE company_id = :company_id AND remote_product_id = :remote_id LIMIT 1",
                    );
                    $findProductLink->execute(["company_id" => $companyId, "remote_id" => $remoteProductId]);
                    $linkedId = $findProductLink->fetchColumn();
                    if ($linkedId === false) {
                        $updateProduct = $this->atualizarIdentificador(
                            $updateProduct,
                            "UPDATE produtos SET remote_product_id = :remote_id
                             WHERE id = :id AND company_id = :company_id",
                            $localProductId,
                            $remoteProductId,
                            $companyId,
                        );
                    }
                }

                // Usuários: login criado/alterado no PC recebe o id central e a
                // auth_version do Central (o login passa a consultar o Central).
                if ((int) ($local["user_id"] ?? 0) > 0 && (int) ($remote["user_id"] ?? 0) > 0) {
                    require_once __DIR__ . "/RepositorioUsuariosSincronizacao.php";
                    $remoteAuthVersion = filter_var($remote["auth_version"] ?? null, FILTER_VALIDATE_INT);
                    (new RepositorioUsuariosSincronizacao($this->connection))->aplicarMapeamento(
                        $companyId,
                        (int) $local["user_id"],
                        (int) $remote["user_id"],
                        $remoteAuthVersion === false || $remoteAuthVersion === null ? null : (int) $remoteAuthVersion,
                    );
                }
            }
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    private function atualizarIdentificador(
        ?PDOStatement $statement,
        string $sql,
        int $localId,
        int $remoteId,
        int $companyId,
    ): ?PDOStatement {
        if ($localId <= 0 || $remoteId <= 0) {
            return $statement;
        }

        $statement = $this->prepararStatement($statement, $sql);
        $statement->execute([
            "remote_id" => $remoteId,
            "id" => $localId,
            "company_id" => $companyId,
        ]);
        return $statement;
    }

    private function prepararStatement(?PDOStatement $statement, string $sql): PDOStatement
    {
        $prepared = $statement ?? $this->connection->prepare($sql);
        if (!$prepared instanceof PDOStatement) {
            throw new RuntimeException("Não foi possível preparar o mapeamento remoto.");
        }
        return $prepared;
    }
}
