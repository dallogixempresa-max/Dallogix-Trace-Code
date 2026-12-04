<?php

declare(strict_types=1);

namespace App\Persistencia;

use PDO;
use PDOException;

require_once __DIR__ . "/RegrasCatalogoProdutos.php";

/** Aplica snapshots de produtos e protege alterações locais ainda pendentes. */
final class RepositorioProdutosRemotos
{
    /** Usa a mesma conexão para manter os dados dentro da transação do snapshot. */
    public function __construct(
        private readonly PDO $connection,
        private readonly RepositorioFilaSincronizacao $fila,
    ) {
    }

    /** @param list<array<string,mixed>> $products */
    public function sincronizar(int $companyId, array $products): int
    {
        $findByRemoteId = $this->connection->prepare(
            "SELECT id, remote_product_id, code, name, category, active FROM produtos
             WHERE company_id = :company_id AND remote_product_id = :remote_product_id LIMIT 1",
        );
        $findUnlinkedByCode = $this->connection->prepare(
            "SELECT id, remote_product_id, code, name, category, active FROM produtos
             WHERE company_id = :company_id AND code = :code
               AND remote_product_id IS NULL LIMIT 1",
        );
        $update = $this->connection->prepare(
            "UPDATE produtos
             SET remote_product_id = :remote_product_id, code = :code, name = :name,
                 category = :category, active = :active
             WHERE id = :id AND company_id = :company_id",
        );
        $insert = $this->connection->prepare(
            "INSERT INTO produtos (company_id, remote_product_id, code, name, category, active)
             VALUES (:company_id, :remote_product_id, :code, :name, :category, :active)",
        );
        $deleteProductBarcodes = $this->connection->prepare(
            "DELETE FROM codigos_produtos WHERE company_id = :company_id AND product_id = :product_id",
        );
        $deleteBarcodeOwner = $this->connection->prepare(
            "DELETE FROM codigos_produtos WHERE company_id = :company_id AND barcode = :barcode
               AND NOT EXISTS (SELECT 1 FROM fila_sincronizacao q
                   WHERE q.company_id = codigos_produtos.company_id
                     AND q.aggregate_type = 'produto'
                     AND q.aggregate_id = codigos_produtos.product_id
                     AND q.status <> 'ENVIADO')",
        );
        $findBarcodeOwner = $this->connection->prepare(
            "SELECT product_id FROM codigos_produtos WHERE company_id = :company_id AND barcode = :barcode LIMIT 1",
        );
        $insertBarcode = $this->connection->prepare(
            "INSERT INTO codigos_produtos (company_id, product_id, barcode)
             VALUES (:company_id, :product_id, :barcode)",
        );
        $findProductBarcodes = $this->connection->prepare(
            "SELECT barcode FROM codigos_produtos
             WHERE company_id = :company_id AND product_id = :product_id ORDER BY barcode",
        );
        // Outro produto local com o mesmo SKU (vinculado a um produto que o
        // Central excluiu, ou trocado de SKU com outro no Central).
        $findCodeOwner = $this->connection->prepare(
            "SELECT id, remote_product_id, code, name, category, active FROM produtos
             WHERE company_id = :company_id AND code = :code AND id <> :id LIMIT 1",
        );
        $releaseCode = $this->connection->prepare(
            "UPDATE produtos SET code = :code, active = :active
             WHERE id = :id AND company_id = :company_id",
        );
        $snapshotRemoteIds = [];
        foreach ($products as $remoteProduct) {
            if (is_array($remoteProduct) && (int) ($remoteProduct["id"] ?? 0) > 0) {
                $snapshotRemoteIds[(int) $remoteProduct["id"]] = true;
            }
        }
        /** @var array<int,int> $activeManifestFlags id local => em romaneio ativo no Central */
        $activeManifestFlags = [];
        $remoteIds = [];
        $updated = 0;

        foreach ($products as $remoteProduct) {
            if (!is_array($remoteProduct)) {
                continue;
            }
            try {
                $remoteId = (int) ($remoteProduct["id"] ?? 0);
                $code = trim((string) ($remoteProduct["code"] ?? ""));
                $name = trim((string) ($remoteProduct["name"] ?? ""));
                if ($remoteId < 1 || $code === "" || $name === "") {
                    continue;
                }
                $category = trim((string) ($remoteProduct["category"] ?? ""));
                $active = (int) (bool) ($remoteProduct["active"] ?? false);
                $barcodes = array_values(array_unique(array_filter(
                    array_map(static fn (mixed $barcode): string => trim((string) $barcode), (array) ($remoteProduct["barcodes"] ?? [])),
                    static fn (string $barcode): bool => $barcode !== "",
                )));

                $findByRemoteId->execute([
                    "company_id" => $companyId,
                    "remote_product_id" => $remoteId,
                ]);
                $localProduct = $findByRemoteId->fetch(PDO::FETCH_ASSOC) ?: null;
                $localId = (int) ($localProduct["id"] ?? 0);
                if (!$localId) {
                    $findUnlinkedByCode->execute(["company_id" => $companyId, "code" => $code]);
                    $localProduct = $findUnlinkedByCode->fetch(PDO::FETCH_ASSOC) ?: null;
                    $localId = (int) ($localProduct["id"] ?? 0);
                }
                $codeNeedsOwner = !$localId || (
                    (string) $localProduct["code"] !== $code
                    && !$this->fila->possuiEventoPendente($companyId, "produto", $localId)
                );
                if ($codeNeedsOwner) {
                    $findCodeOwner->execute(["company_id" => $companyId, "code" => $code, "id" => $localId]);
                    $codeOwner = $findCodeOwner->fetch(PDO::FETCH_ASSOC) ?: null;
                    if ($codeOwner !== null) {
                        $ownerId = (int) $codeOwner["id"];
                        $ownerRemoteId = (int) ($codeOwner["remote_product_id"] ?? 0);
                        if ($this->fila->possuiEventoPendente($companyId, "produto", $ownerId)) {
                            // Edição local ainda não entregue usa este SKU: o
                            // próximo instantâneo resolve, sem abortar este.
                            if ($localId) {
                                $remoteIds[] = $remoteId;
                            }
                            continue;
                        }
                        $ownerInSnapshot = $ownerRemoteId > 0 && isset($snapshotRemoteIds[$ownerRemoteId]);
                        if (!$localId && !$ownerInSnapshot) {
                            // Produto excluído e recriado no Central com o mesmo
                            // SKU: reaproveita o produto local, agora com o novo id.
                            $localProduct = $codeOwner;
                            $localId = $ownerId;
                        } else {
                            // Libera o SKU. O dono recebe o próprio SKU quando o
                            // produto dele for aplicado, ou fica inativo por ter
                            // saído do Central.
                            // Sufixo "_" + id: o SKU liberado continua aceito
                            // pela validação de produtos.php e pelo Central.
                            $releaseCode->execute([
                                "code" => RegrasCatalogoProdutos::liberarCodigo((string) $codeOwner["code"], $ownerId),
                                "active" => $ownerInSnapshot ? (int) $codeOwner["active"] : 0,
                                "id" => $ownerId,
                                "company_id" => $companyId,
                            ]);
                        }
                    }
                }
                if ($localId && array_key_exists("em_romaneio_ativo", $remoteProduct)) {
                    $activeManifestFlags[$localId] = (int) (bool) $remoteProduct["em_romaneio_ativo"];
                }
                $params = [
                    "company_id" => $companyId,
                    "remote_product_id" => $remoteId,
                    "code" => $code,
                    "name" => $name,
                    "category" => $category !== "" ? $category : null,
                    "active" => $active,
                ];
                if ($localId) {
                    if ($this->fila->possuiEventoPendente($companyId, "produto", $localId)) {
                        // Vincule a identidade remota, mas preserve as edições e
                        // códigos locais até a entrega dos eventos pendentes.
                        if ((int) ($localProduct["remote_product_id"] ?? 0) !== $remoteId) {
                            $this->connection->prepare(
                                "UPDATE produtos SET remote_product_id = :remote_id
                                 WHERE id = :id AND company_id = :company_id",
                            )->execute(["remote_id" => $remoteId, "id" => $localId, "company_id" => $companyId]);
                        }
                        $remoteIds[] = $remoteId;
                        continue;
                    }
                    $metadataChanged = (int) ($localProduct["remote_product_id"] ?? 0) !== $remoteId
                        || (string) $localProduct["code"] !== $code
                        || (string) $localProduct["name"] !== $name
                        || $localProduct["category"] !== $params["category"]
                        || (int) $localProduct["active"] !== $active;
                    $findProductBarcodes->execute(["company_id" => $companyId, "product_id" => $localId]);
                    $localBarcodes = $findProductBarcodes->fetchAll(PDO::FETCH_COLUMN);
                    sort($localBarcodes, SORT_STRING);
                    $snapshotBarcodes = $barcodes;
                    sort($snapshotBarcodes, SORT_STRING);
                    $barcodesChanged = $localBarcodes !== $snapshotBarcodes;
                    if ($metadataChanged) {
                        $update->execute([...$params, "id" => $localId]);
                    }
                } else {
                    $insert->execute($params);
                    $localId = (int) $this->connection->lastInsertId();
                    $barcodesChanged = true;
                    if (array_key_exists("em_romaneio_ativo", $remoteProduct)) {
                        $activeManifestFlags[$localId] = (int) (bool) $remoteProduct["em_romaneio_ativo"];
                    }
                }
                if ($barcodesChanged) {
                    // A lista recebida é a fonte de verdade; preserve linhas idênticas.
                    $deleteProductBarcodes->execute(["company_id" => $companyId, "product_id" => $localId]);
                    foreach ($barcodes as $barcode) {
                        $deleteBarcodeOwner->execute(["company_id" => $companyId, "barcode" => $barcode]);
                        $findBarcodeOwner->execute(["company_id" => $companyId, "barcode" => $barcode]);
                        if ($findBarcodeOwner->fetchColumn() !== false) {
                            // Uma edição local ainda não sincronizada tem precedência.
                            continue;
                        }
                        $insertBarcode->execute([
                            "company_id" => $companyId,
                            "product_id" => $localId,
                            "barcode" => $barcode,
                        ]);
                    }
                }
                $remoteIds[] = $remoteId;
                $updated++;
            } catch (PDOException $exception) {
                // Conflito de chave de um produto não pode desfazer o
                // instantâneo inteiro (romaneios, comandos, licença).
                if ((string) $exception->getCode() !== "23000") {
                    throw $exception;
                }
                error_log("Instantâneo: produto remoto {$remoteId} ignorado: " . $exception->getMessage());
                $remoteIds[] = $remoteId;
            }
        }
        $updated += $this->aplicarRomaneioAtivoCentral($companyId, $activeManifestFlags);

        // Primeiro uma leitura sem trava; depois o UPDATE só nos produtos que
        // realmente saíram do central. Um UPDATE com NOT IN varria e travava
        // todos os produtos da empresa até o fim do instantâneo, e a gravação
        // de leituras (que confere o produto pela chave estrangeira) entrava em
        // deadlock com o instantâneo ao travar o carregamento na ordem inversa.
        $staleSql = "SELECT id FROM produtos
                     WHERE company_id = :company_id AND remote_product_id IS NOT NULL
                       AND active <> 0
                       AND NOT EXISTS (SELECT 1 FROM fila_sincronizacao q
                           WHERE q.company_id = produtos.company_id
                             AND q.aggregate_type = 'produto'
                             AND q.aggregate_id = produtos.id
                             AND q.status <> 'ENVIADO')";
        $staleParams = ["company_id" => $companyId];
        if ($remoteIds !== []) {
            $placeholders = [];
            foreach (array_values(array_unique($remoteIds)) as $index => $remoteId) {
                $key = "remote_product_id_{$index}";
                $placeholders[] = ":{$key}";
                $staleParams[$key] = $remoteId;
            }
            $staleSql .= " AND remote_product_id NOT IN (" . implode(",", $placeholders) . ")";
        }
        $staleQuery = $this->connection->prepare($staleSql);
        $staleQuery->execute($staleParams);
        $staleIds = array_map("intval", $staleQuery->fetchAll(PDO::FETCH_COLUMN));
        $deactivated = 0;
        if ($staleIds !== []) {
            $deactivate = $this->connection->prepare(
                "UPDATE produtos SET active = 0
                 WHERE id = :id AND company_id = :company_id AND active <> 0
                   AND NOT EXISTS (SELECT 1 FROM fila_sincronizacao q
                       WHERE q.company_id = produtos.company_id
                         AND q.aggregate_type = 'produto'
                         AND q.aggregate_id = produtos.id
                         AND q.status <> 'ENVIADO')",
            );
            foreach ($staleIds as $staleId) {
                $deactivate->execute(["id" => $staleId, "company_id" => $companyId]);
                $deactivated += $deactivate->rowCount();
            }
        }

        return $updated + $deactivated;
    }

    /**
     * Guarda se o produto está em romaneio ativo de qualquer Dala no Central,
     * para o PC recusar a exclusão como o Central. Só grava o que mudou.
     *
     * @param array<int,int> $flags
     */
    private function aplicarRomaneioAtivoCentral(int $companyId, array $flags): int
    {
        if ($flags === []) {
            // Central antigo não envia o campo: nada muda.
            return 0;
        }
        $current = $this->connection->prepare(
            "SELECT id FROM produtos WHERE company_id = :company_id AND central_romaneio_ativo = 1",
        );
        $current->execute(["company_id" => $companyId]);
        $flagged = array_fill_keys(array_map("intval", $current->fetchAll(PDO::FETCH_COLUMN)), 1);
        $update = $this->connection->prepare(
            "UPDATE produtos SET central_romaneio_ativo = :flag WHERE id = :id AND company_id = :company_id",
        );
        $changed = 0;
        foreach ($flags as $id => $flag) {
            if ($flag === 1 && !isset($flagged[$id])) {
                $update->execute(["flag" => 1, "id" => $id, "company_id" => $companyId]);
                $changed++;
            }
        }
        foreach (array_keys($flagged) as $id) {
            if (($flags[$id] ?? 0) === 0) {
                $update->execute(["flag" => 0, "id" => $id, "company_id" => $companyId]);
                $changed++;
            }
        }

        return $changed;
    }
}
