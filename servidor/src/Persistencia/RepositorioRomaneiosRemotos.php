<?php

declare(strict_types=1);

namespace App\Persistencia;

use PDO;
use RuntimeException;

require_once __DIR__ . "/RepositorioFilaSincronizacao.php";

/** Persiste romaneios importados sem sobrescrever operações locais pendentes. */
final class RepositorioRomaneiosRemotos
{
    public function __construct(
        private readonly PDO $connection,
        private readonly RepositorioFilaSincronizacao $fila,
    ) {
    }

    /** @param array<string,mixed> $remote */
    public function salvarOuAtualizarRomaneio(int $companyId, int $remoteId, array $remote): ?int
    {
        $number = trim((string) ($remote["romaneio_number"] ?? ""));
        if ($remoteId < 1 || $number === "") {
            throw new RuntimeException("Romaneio remoto sem identificador válido.");
        }
        // A importação do snapshot e o encerramento disputam a mesma linha.
        $lock = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === "sqlite" ? "" : " FOR UPDATE";
        $find = $this->connection->prepare(
            "SELECT id, status FROM romaneios WHERE company_id = :company_id
             AND remote_romaneio_id = :remote_id LIMIT 1" . $lock,
        );
        $find->execute(["company_id" => $companyId, "remote_id" => $remoteId]);
        $local = $find->fetch(PDO::FETCH_ASSOC);
        if (!$local) {
            $find = $this->connection->prepare(
                "SELECT id, status FROM romaneios WHERE company_id = :company_id
                 AND number = :number LIMIT 1" . $lock,
            );
            $find->execute(["company_id" => $companyId, "number" => $number]);
            $local = $find->fetch(PDO::FETCH_ASSOC);
        }
        $localId = (int) ($local["id"] ?? 0);
        $localEncerrado = in_array($local["status"] ?? null, ["FINALIZADO", "CANCELADO"], true);

        $remoteStatus = strtoupper(trim((string) (
            $remote["romaneio_status"]
                ?? (is_array($remote["romaneio"] ?? null) ? ($remote["romaneio"]["status"] ?? "") : "")
        )));
        $allowedStatuses = ["IMPORTADO", "AGUARDANDO", "EM_ANDAMENTO", "FINALIZADO", "CANCELADO"];
        $status = in_array($remoteStatus, $allowedStatuses, true)
            ? $remoteStatus
            : ((string) ($remote["state"] ?? "PREPARANDO") === "FINALIZADO" ? "FINALIZADO" : "EM_ANDAMENTO");
        $remotoEncerrado = in_array($status, ["FINALIZADO", "CANCELADO"], true);
        if ($localId) {
            if ($localEncerrado || $this->fila->possuiEventoPendente($companyId, "romaneio", $localId)) {
                $this->connection->prepare(
                    "UPDATE romaneios SET remote_romaneio_id = :remote_id
                     WHERE id = :id AND company_id = :company_id AND remote_romaneio_id IS NULL",
                )->execute(["remote_id" => $remoteId, "id" => $localId, "company_id" => $companyId]);
                return $localEncerrado ? null : $localId;
            }
            $update = $this->connection->prepare(
                "UPDATE romaneios SET remote_romaneio_id = :remote_id, number = :number,
                 expedidor = :expedidor, scheduled_date = :scheduled_date, status = :status
                 WHERE id = :id AND company_id = :company_id",
            );
            $update->execute([
                "remote_id" => $remoteId,
                "number" => $number,
                "expedidor" => $remote["expedidor"] ?? null,
                "scheduled_date" => $remote["scheduled_date"] ?? date("Y-m-d"),
                "status" => $status,
                "id" => $localId,
                "company_id" => $companyId,
            ]);
            return $remotoEncerrado ? null : $localId;
        }
        $insert = $this->connection->prepare(
            "INSERT INTO romaneios
             (company_id, remote_romaneio_id, number, expedidor, scheduled_date, status)
             VALUES (:company_id, :remote_id, :number, :expedidor, :scheduled_date, :status)",
        );
        $insert->execute([
            "company_id" => $companyId,
            "remote_id" => $remoteId,
            "number" => $number,
            "expedidor" => $remote["expedidor"] ?? null,
            "scheduled_date" => $remote["scheduled_date"] ?? date("Y-m-d"),
            "status" => $status,
        ]);
        return $remotoEncerrado ? null : (int) $this->connection->lastInsertId();
    }

    /** @param list<array<string,mixed>> $cancelledManifests */
    public function sincronizarRomaneiosCancelados(int $companyId, array $cancelledManifests): int
    {
        $updated = 0;
        $findByRemoteId = $this->connection->prepare(
            "SELECT id FROM romaneios
             WHERE company_id = :company_id AND remote_romaneio_id = :remote_id LIMIT 1",
        );
        $findUnmappedByNumber = $this->connection->prepare(
            "SELECT id FROM romaneios
             WHERE company_id = :company_id AND number = :number
               AND remote_romaneio_id IS NULL ORDER BY id LIMIT 2",
        );
        $cancel = $this->connection->prepare(
            "UPDATE romaneios SET remote_romaneio_id = :remote_id,
                 status = CASE WHEN status = 'FINALIZADO' THEN status ELSE 'CANCELADO' END
             WHERE id = :id AND company_id = :company_id",
        );

        foreach ($cancelledManifests as $manifest) {
            $remoteId = (int) ($manifest["id"] ?? 0);
            $number = trim((string) ($manifest["number"] ?? ""));
            if ($remoteId < 1 || $number === "") {
                throw new RuntimeException("Cancelamento remoto de romaneio sem identificador válido.");
            }

            $findByRemoteId->execute(["company_id" => $companyId, "remote_id" => $remoteId]);
            $localId = (int) ($findByRemoteId->fetchColumn() ?: 0);
            if ($localId < 1) {
                $findUnmappedByNumber->execute(["company_id" => $companyId, "number" => $number]);
                $matches = $findUnmappedByNumber->fetchAll(PDO::FETCH_COLUMN);
                // A numeração só pode vincular registros quando é única no PC.
                if (count($matches) === 1) {
                    $localId = (int) $matches[0];
                }
            }
            if ($localId < 1) {
                continue;
            }

            // Mantenha o vínculo remoto, mas nunca rebaixe um romaneio
            // finalizado localmente para CANCELADO.
            $cancel->execute([
                "remote_id" => $remoteId,
                "id" => $localId,
                "company_id" => $companyId,
            ]);
            $updated += $cancel->rowCount();
        }

        return $updated;
    }

    /**
     * Romaneios que o central encerrou depois de passar por esta Dala. O
     * carregamento encerrado no central é finalizado aqui por ausência, mas só o
     * central sabe se o romaneio inteiro acabou (pode haver caminhões em outras
     * Dalas). Sem aplicar este aviso o romaneio ficava EM_ANDAMENTO no PC e o
     * relatório com as fotos do Keyence não podia ser gerado (romaneio
     * "teste novo ms", 25/11/2026). Não reenvia ao central, que é quem encerrou.
     *
     * @param list<array<string,mixed>> $finishedManifests
     * @return list<int> romaneios locais encerrados nesta chamada
     */
    public function sincronizarRomaneiosFinalizados(int $companyId, array $finishedManifests): array
    {
        $remoteIds = [];
        foreach ($finishedManifests as $manifest) {
            // Só encerramentos válidos: id, número e status FINALIZADO. Os
            // inválidos são ignorados sem derrubar o instantâneo.
            if (!is_array($manifest)
                || trim((string) ($manifest["number"] ?? "")) === ""
                || strtoupper(trim((string) ($manifest["status"] ?? ""))) !== "FINALIZADO") {
                continue;
            }
            $remoteId = (int) ($manifest["id"] ?? 0);
            if ($remoteId > 0) {
                $remoteIds[$remoteId] = true;
            }
        }
        if ($remoteIds === []) {
            return [];
        }

        // Leitura sem trava; a gravação é pela chave e repete as condições.
        $findOpen = $this->connection->prepare(
            "SELECT r.id FROM romaneios r
             WHERE r.company_id = :company_id AND r.remote_romaneio_id = :remote_id
               AND r.status = 'EM_ANDAMENTO'
               AND NOT EXISTS (
                 SELECT 1 FROM carregamentos c
                 WHERE c.company_id = r.company_id AND c.romaneio_id = r.id AND c.state <> 'FINALIZADO'
               )
             LIMIT 1",
        );
        $finish = $this->connection->prepare(
            "UPDATE romaneios SET status = 'FINALIZADO'
             WHERE id = :id AND company_id = :company_id AND status = 'EM_ANDAMENTO'
               AND NOT EXISTS (
                 SELECT 1 FROM carregamentos c
                 WHERE c.company_id = :loading_company_id AND c.romaneio_id = :loading_romaneio_id
                   AND c.state <> 'FINALIZADO'
               )",
        );
        $audit = $this->connection->prepare(
            // Veio da central, não vai para a fila: já nasce entregue, para a
            // limpeza de dados operacionais poder removê-lo no prazo normal.
            "INSERT INTO logs_auditoria (event_uuid, company_id, user_id, action, entity_type, entity_id, metadata, delivered_at)
             VALUES (:event_uuid, :company_id, NULL, 'ROMANEIO_FINALIZADO', 'romaneio', :entity_id, :metadata, NOW(3))",
        );

        $closed = [];
        foreach (array_keys($remoteIds) as $remoteId) {
            $findOpen->execute(["company_id" => $companyId, "remote_id" => $remoteId]);
            $localId = (int) ($findOpen->fetchColumn() ?: 0);
            if ($localId < 1 || $this->fila->possuiEventoPendente($companyId, "romaneio", $localId)) {
                continue;
            }
            $finish->execute([
                "id" => $localId,
                "company_id" => $companyId,
                "loading_company_id" => $companyId,
                "loading_romaneio_id" => $localId,
            ]);
            if ($finish->rowCount() !== 1) {
                continue;
            }
            $audit->execute([
                "event_uuid" => self::uuidV4(),
                "company_id" => $companyId,
                "entity_id" => $localId,
                "metadata" => json_encode(
                    ["automatic" => true, "origin" => "CENTRAL", "remote_romaneio_id" => $remoteId],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                ),
            ]);
            $closed[] = $localId;
        }
        return $closed;
    }

    /**
     * [romaneios] Romaneios que o central destinou a outro PC. A cópia local só
     * sai enquanto não foi carregada aqui: sem carregamento local, ainda
     * IMPORTADO/AGUARDANDO e sem evento local pendente. Se o romaneio voltar a
     * ser deste PC, chega de novo em romaneios_disponiveis.
     *
     * @param mixed $reassignedManifests lista recebida do central (inválidos são ignorados)
     * @return list<int> romaneios locais removidos
     */
    public function removerRomaneiosReatribuidos(int $companyId, mixed $reassignedManifests): array
    {
        if (!is_array($reassignedManifests)) {
            return [];
        }
        $find = $this->connection->prepare(
            "SELECT r.id, r.number FROM romaneios r
             WHERE r.company_id = :company_id AND r.remote_romaneio_id = :remote_id
               AND r.status IN ('IMPORTADO', 'AGUARDANDO')
               AND NOT EXISTS (SELECT 1 FROM carregamentos c WHERE c.romaneio_id = r.id)
             LIMIT 1",
        );
        $deleteItems = $this->connection->prepare(
            "DELETE FROM romaneio_itens WHERE romaneio_id = :romaneio_id AND company_id = :company_id",
        );
        $deleteTrucks = $this->connection->prepare("DELETE FROM romaneio_caminhoes WHERE romaneio_id = :romaneio_id");
        $deleteManifest = $this->connection->prepare(
            "DELETE FROM romaneios WHERE id = :id AND company_id = :company_id
               AND status IN ('IMPORTADO', 'AGUARDANDO')
               AND NOT EXISTS (SELECT 1 FROM carregamentos c WHERE c.romaneio_id = :loading_romaneio_id)",
        );
        $audit = $this->connection->prepare(
            "INSERT INTO logs_auditoria (event_uuid, company_id, user_id, action, entity_type, entity_id, metadata, delivered_at)
             VALUES (:event_uuid, :company_id, NULL, 'ROMANEIO_REATRIBUIDO', 'romaneio', :entity_id, :metadata, NOW(3))",
        );

        $removed = [];
        foreach ($reassignedManifests as $manifest) {
            $remoteId = is_array($manifest) ? (int) ($manifest["id"] ?? 0) : 0;
            if ($remoteId < 1) {
                continue;
            }
            $find->execute(["company_id" => $companyId, "remote_id" => $remoteId]);
            $local = $find->fetch(PDO::FETCH_ASSOC);
            $localId = (int) ($local["id"] ?? 0);
            if ($localId < 1 || $this->fila->possuiEventoPendente($companyId, "romaneio", $localId)) {
                continue;
            }
            $deleteItems->execute(["romaneio_id" => $localId, "company_id" => $companyId]);
            $deleteTrucks->execute(["romaneio_id" => $localId]);
            $deleteManifest->execute(["id" => $localId, "company_id" => $companyId, "loading_romaneio_id" => $localId]);
            if ($deleteManifest->rowCount() !== 1) {
                continue;
            }
            $audit->execute([
                "event_uuid" => self::uuidV4(),
                "company_id" => $companyId,
                "entity_id" => $localId,
                "metadata" => json_encode(
                    ["automatic" => true, "origin" => "CENTRAL", "remote_romaneio_id" => $remoteId, "number" => (string) ($local["number"] ?? "")],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                ),
            ]);
            $removed[] = $localId;
        }
        return $removed;
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf("%s%s-%s-%s-%s-%s%s%s", str_split(bin2hex($bytes), 4));
    }

    /** @param list<array<string,mixed>> $manifests */
    /** @param list<string> $avisos recebe um aviso por romaneio ignorado */
    public function sincronizarRomaneiosDisponiveis(int $companyId, array $manifests, array &$avisos = []): int
    {
        $lock = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === "sqlite" ? "" : " FOR UPDATE";
        $findByRemoteId = $this->connection->prepare(
            "SELECT id FROM romaneios
             WHERE company_id = :company_id AND remote_romaneio_id = :remote_id LIMIT 1",
        );
        $findByNumber = $this->connection->prepare(
            "SELECT id, remote_romaneio_id FROM romaneios
             WHERE company_id = :company_id AND number = :number ORDER BY id LIMIT 2",
        );
        $insert = $this->connection->prepare(
            "INSERT INTO romaneios
             (company_id, remote_romaneio_id, number, scheduled_date, expedidor, status)
             VALUES (:company_id, :remote_id, :number, :scheduled_date, :expedidor, :status)",
        );
        $update = $this->connection->prepare(
            "UPDATE romaneios SET remote_romaneio_id = :remote_id, number = :number,
             scheduled_date = :scheduled_date, expedidor = :expedidor, status = :status
             WHERE id = :id AND company_id = :company_id",
        );
        $linkRemoteId = $this->connection->prepare(
            "UPDATE romaneios SET remote_romaneio_id = :remote_id
             WHERE id = :id AND company_id = :company_id",
        );

        $updated = 0;
        foreach ($manifests as $manifest) {
            $remoteId = (int) ($manifest["id"] ?? 0);
            $number = trim((string) ($manifest["number"] ?? ""));
            $status = strtoupper(trim((string) ($manifest["status"] ?? "")));
            if ($remoteId < 1 || $number === "" || !in_array($status, ["IMPORTADO", "AGUARDANDO"], true)) {
                throw new RuntimeException("Romaneio disponível recebido do Central é inválido.");
            }

            $findByRemoteId->execute(["company_id" => $companyId, "remote_id" => $remoteId]);
            $localId = (int) ($findByRemoteId->fetchColumn() ?: 0);
            if ($localId < 1) {
                $findByNumber->execute(["company_id" => $companyId, "number" => $number]);
                $sameNumber = $findByNumber->fetchAll(PDO::FETCH_ASSOC);
                if ($sameNumber !== []) {
                    // Números podem se repetir (migration 064). Não vincule
                    // automaticamente, mas não aborte o snapshot inteiro: os
                    // demais dados do central precisam continuar chegando.
                    $avisos[] = "Romaneio central {$number} conflita com um registro local; a sincronização não o vinculou automaticamente.";
                    continue;
                }
                $insert->execute([
                    "company_id" => $companyId,
                    "remote_id" => $remoteId,
                    "number" => $number,
                    "scheduled_date" => $manifest["scheduled_date"],
                    "expedidor" => $manifest["expedidor"] ?? null,
                    "status" => $status,
                ]);
                $localId = (int) $this->connection->lastInsertId();
                $updated++;
            } elseif ($this->fila->possuiEventoPendente($companyId, "romaneio", $localId)) {
                $linkRemoteId->execute([
                    "remote_id" => $remoteId,
                    "id" => $localId,
                    "company_id" => $companyId,
                ]);
            } else {
                $current = $this->connection->prepare(
                    "SELECT r.status,
                            EXISTS(SELECT 1 FROM carregamentos c WHERE c.romaneio_id = r.id) AS has_loading
                     FROM romaneios r WHERE r.id = :id AND r.company_id = :company_id LIMIT 1" . $lock,
                );
                $current->execute(["id" => $localId, "company_id" => $companyId]);
                $currentRow = $current->fetch(PDO::FETCH_ASSOC) ?: [];
                $currentStatus = strtoupper(trim((string) ($currentRow["status"] ?? "")));
                // Romaneio já em operação (ou encerrado) neste PC: o central ainda
                // não recebeu o CARREGAMENTO_PREPARADO (fila atrasada, lote parcial
                // ou POST recusado) e o lista como disponível. Não regride o status
                // para AGUARDANDO nem troca caminhão e itens no meio da carga; sem
                // isso o encerramento (que exige EM_ANDAMENTO) deixava de funcionar.
                if (!in_array($currentStatus, ["IMPORTADO", "AGUARDANDO"], true)
                    || (int) ($currentRow["has_loading"] ?? 0) === 1) {
                    continue;
                }
                $update->execute([
                    "remote_id" => $remoteId,
                    "number" => $number,
                    "scheduled_date" => $manifest["scheduled_date"],
                    "expedidor" => $manifest["expedidor"] ?? null,
                    "status" => $status,
                    "id" => $localId,
                    "company_id" => $companyId,
                ]);
                $updated++;
            }

            if ($this->fila->possuiEventoPendente($companyId, "romaneio", $localId)) {
                continue;
            }
            foreach (($manifest["trucks"] ?? []) as $remoteTruck) {
                $truckId = $this->salvarOuAtualizarCaminhao(
                    $companyId,
                    $localId,
                    (int) ($remoteTruck["id"] ?? 0),
                    $remoteTruck,
                );
                $this->sincronizarItens($localId, $companyId, $truckId, $remoteTruck["items"] ?? []);
            }
        }
        return $updated;
    }

    /** @param array<string,mixed> $remote */
    public function salvarOuAtualizarCaminhao(int $companyId, int $romaneioId, int $remoteId, array $remote): int
    {
        $plate = strtoupper(trim((string) ($remote["plate"] ?? "")));
        if (!placa_caminhao_valida($plate)) {
            throw new RuntimeException("Caminhão recebido pela sincronização é inválido.");
        }
        if ($remoteId < 1) {
            throw new RuntimeException("Caminhão remoto sem identificador válido.");
        }
        $find = $this->connection->prepare(
            "SELECT id FROM romaneio_caminhoes WHERE romaneio_id = :romaneio_id
             AND remote_truck_id = :remote_id LIMIT 1",
        );
        $find->execute(["romaneio_id" => $romaneioId, "remote_id" => $remoteId]);
        $localId = (int) ($find->fetchColumn() ?: 0);
        if ($localId === 0) {
            $find = $this->connection->prepare(
                "SELECT id FROM romaneio_caminhoes WHERE romaneio_id = :romaneio_id
                 AND plate = :plate LIMIT 1",
            );
            $find->execute(["romaneio_id" => $romaneioId, "plate" => $plate]);
            $localId = (int) ($find->fetchColumn() ?: 0);
        }
        if ($localId) {
            if ($this->fila->possuiEventoPendente($companyId, "romaneio", $romaneioId)) {
                $this->connection->prepare(
                    "UPDATE romaneio_caminhoes SET remote_truck_id = :remote_id WHERE id = :id",
                )->execute(["remote_id" => $remoteId, "id" => $localId]);
                return $localId;
            }
            $update = $this->connection->prepare(
                "UPDATE romaneio_caminhoes SET remote_truck_id = :remote_id,
                 plate = :plate, driver_name = :driver_name WHERE id = :id",
            );
            $update->execute([
                "remote_id" => $remoteId,
                "plate" => $plate,
                "driver_name" => $remote["driver_name"] ?? null,
                "id" => $localId,
            ]);
            return $localId;
        }
        $insert = $this->connection->prepare(
            "INSERT INTO romaneio_caminhoes (romaneio_id, remote_truck_id, plate, driver_name)
             VALUES (:romaneio_id, :remote_id, :plate, :driver_name)",
        );
        $insert->execute([
            "romaneio_id" => $romaneioId,
            "remote_id" => $remoteId,
            "plate" => $plate,
            "driver_name" => $remote["driver_name"] ?? null,
        ]);
        return (int) $this->connection->lastInsertId();
    }

    /** @param list<array<string,mixed>> $items */
    public function sincronizarItens(int $romaneioId, int $companyId, int $truckId, array $items): void
    {
        $itemsByCode = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $code = trim((string) ($item["code"] ?? ""));
            if ($code === "") {
                continue;
            }
            $itemsByCode[mb_strtolower($code, "UTF-8")][] = $item;
        }

        $product = $this->connection->prepare(
            "SELECT id FROM produtos WHERE company_id = :company_id AND code = :code LIMIT 1",
        );
        $existing = $this->connection->prepare(
            "SELECT id, truck_id FROM romaneio_itens
             WHERE romaneio_id = :romaneio_id AND product_id = :product_id
               AND (truck_id = :truck_id_match OR truck_id IS NULL)
             ORDER BY CASE WHEN truck_id = :truck_id_order THEN 0 ELSE 1 END, id",
        );
        $update = $this->connection->prepare(
            "UPDATE romaneio_itens SET truck_id = :truck_id, planned_quantity = :quantity
             WHERE id = :id AND romaneio_id = :romaneio_id",
        );
        $deleteDuplicate = $this->connection->prepare(
            "DELETE FROM romaneio_itens
             WHERE id = :id AND romaneio_id = :romaneio_id",
        );
        $insert = $this->connection->prepare(
            "INSERT INTO romaneio_itens (company_id, romaneio_id, product_id, truck_id, planned_quantity)
             VALUES (:company_id, :romaneio_id, :product_id, :truck_id, :quantity)",
        );

        foreach ($itemsByCode as $codeItems) {
            $code = trim((string) ($codeItems[0]["code"] ?? ""));
            if ($code === "") {
                continue;
            }
            $product->execute(["company_id" => $companyId, "code" => $code]);
            $productId = (int) ($product->fetchColumn() ?: 0);
            if (!$productId) {
                $insertProduct = $this->connection->prepare(
                    "INSERT INTO produtos (company_id, code, name, active) VALUES (:company_id, :code, :name, 1)",
                );
                $insertProduct->execute([
                    "company_id" => $companyId,
                    "code" => $code,
                    "name" => trim((string) ($codeItems[0]["name"] ?? $code)),
                ]);
                $productId = (int) $this->connection->lastInsertId();
            }
            $existing->execute([
                "romaneio_id" => $romaneioId,
                "product_id" => $productId,
                "truck_id_match" => $truckId > 0 ? $truckId : 0,
                "truck_id_order" => $truckId > 0 ? $truckId : 0,
            ]);
            $existingRows = $existing->fetchAll();
            foreach ($codeItems as $index => $item) {
                $quantity = max(1, (int) ($item["planned_quantity"] ?? 1));
                if (isset($existingRows[$index])) {
                    $update->execute([
                        "truck_id" => $truckId > 0 ? $truckId : null,
                        "quantity" => $quantity,
                        "id" => (int) $existingRows[$index]["id"],
                        "romaneio_id" => $romaneioId,
                    ]);
                } else {
                    $insert->execute([
                        "company_id" => $companyId,
                        "romaneio_id" => $romaneioId,
                        "product_id" => $productId,
                        "truck_id" => $truckId > 0 ? $truckId : null,
                        "quantity" => $quantity,
                    ]);
                }
            }
            foreach (array_slice($existingRows, count($codeItems)) as $staleItem) {
                $deleteDuplicate->execute([
                    "id" => (int) $staleItem["id"],
                    "romaneio_id" => $romaneioId,
                ]);
            }
        }
    }

}
