<?php

declare(strict_types=1);

namespace App\Persistencia;

use PDO;

/**
 * Configurações da empresa que valem em todas as Dalas (mapeamento do PDF,
 * campo de busca e gateway). O Central é a fonte da verdade e as envia no
 * instantâneo a todos os PCs; uma alteração feita num PC sobe ao Central pelo
 * evento CONFIGURACAO_ATUALIZADA. sync_remote_url é por instalação e nunca
 * sincroniza.
 */
final class RepositorioConfiguracoesEmpresaSincronizadas
{
    public const TIPO_AGREGADO = "configuracoes_empresa";

    public function __construct(private readonly PDO $connection)
    {
    }

    /**
     * Valida e normaliza os campos sincronizados. Devolve null quando o
     * conteúdo é inválido: quem chama ignora a configuração sem rejeitar o
     * restante da sincronização.
     *
     * @return array{gateway_public_ip:?string,pdf_field_mapping:array<string,string>,pdf_search_field:string}|null
     */
    public static function normalizar(array $config): ?array
    {
        $gateway = trim((string) ($config["gateway_public_ip"] ?? ""));
        if ($gateway !== "" && (strlen($gateway) > 255
            || (filter_var($gateway, FILTER_VALIDATE_IP) === false
                && preg_match(
                    '/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i',
                    $gateway,
                ) !== 1))) {
            return null;
        }
        $searchField = (string) ($config["pdf_search_field"] ?? "barcode");
        if (!in_array($searchField, ["barcode", "sku"], true)) {
            return null;
        }
        $mapping = $config["pdf_field_mapping"] ?? [];
        if (is_string($mapping)) {
            $mapping = json_decode($mapping, true);
        }
        if ($mapping === null) {
            $mapping = [];
        }
        if (!is_array($mapping) || count($mapping) > 32) {
            return null;
        }
        $normalized = [];
        foreach ($mapping as $key => $label) {
            if (!is_string($key) || preg_match('/\A[a-zA-Z0-9_-]{1,32}\z/', $key) !== 1 || !is_string($label)) {
                return null;
            }
            $label = trim($label);
            if (mb_strlen($label, "UTF-8") > 80) {
                return null;
            }
            if ($label !== "") {
                $normalized[$key] = $label;
            }
        }
        ksort($normalized);
        return [
            "gateway_public_ip" => $gateway !== "" ? $gateway : null,
            "pdf_field_mapping" => $normalized,
            "pdf_search_field" => $searchField,
        ];
    }

    /** Central: bloco "configuracoes_empresa" do instantâneo (null sem configuração). */
    public function paraInstantaneo(int $companyId): ?array
    {
        $row = $this->linha($companyId);
        if ($row === null) {
            return null;
        }
        $normalized = self::normalizar($row);
        if ($normalized === null) {
            return null;
        }
        // Objeto JSON mesmo vazio, para o PC não confundir com lista.
        $normalized["pdf_field_mapping"] = (object) $normalized["pdf_field_mapping"];
        $normalized["updated_at"] = $row["updated_at"] ?? null;
        return $normalized;
    }

    /**
     * PC: aplica a configuração recebida do Central. Uma alteração local
     * ainda não enviada ao Central é preservada até subir.
     */
    public function aplicarDoCentral(int $companyId, mixed $config, RepositorioFilaSincronizacao $fila): int
    {
        if (!is_array($config)) {
            return 0;
        }
        $normalized = self::normalizar($config);
        if ($normalized === null
            || $fila->possuiEventoPendente($companyId, self::TIPO_AGREGADO, $companyId)) {
            return 0;
        }
        return $this->gravar($companyId, $normalized);
    }

    /**
     * Central: aplica a alteração feita num PC (evento CONFIGURACAO_ATUALIZADA).
     * Eventos antigos, sem os valores, só ficam na auditoria. Uma alteração do
     * Central mais recente que a do PC prevalece.
     */
    public function aplicarDoPc(int $companyId, array $data): int
    {
        $changedAt = filter_var($data["changed_at_epoch_ms"] ?? null, FILTER_VALIDATE_INT);
        if (!array_key_exists("pdf_field_mapping", $data) || $changedAt === false || $changedAt === null) {
            return 0;
        }
        $normalized = self::normalizar($data);
        if ($normalized === null) {
            return 0;
        }
        $row = $this->linha($companyId);
        if ($row !== null && is_numeric($row["updated_at_epoch"] ?? null)
            && (int) $row["updated_at_epoch"] * 1000 > (int) $changedAt) {
            return 0;
        }
        return $this->gravar($companyId, $normalized, $row);
    }

    private function gravar(int $companyId, array $normalized, ?array $row = null): int
    {
        $row ??= $this->linha($companyId);
        $mappingJson = json_encode(
            (object) $normalized["pdf_field_mapping"],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
        if ($row !== null) {
            $current = self::normalizar($row);
            if ($current === $normalized) {
                return 0;
            }
            $statement = $this->connection->prepare(
                "UPDATE configuracoes_empresa
                 SET gateway_public_ip = :gateway_public_ip, pdf_field_mapping = :pdf_field_mapping,
                     pdf_search_field = :pdf_search_field
                 WHERE company_id = :company_id",
            );
        } else {
            $statement = $this->connection->prepare(
                "INSERT INTO configuracoes_empresa (company_id, gateway_public_ip, pdf_field_mapping, pdf_search_field)
                 VALUES (:company_id, :gateway_public_ip, :pdf_field_mapping, :pdf_search_field)",
            );
        }
        $statement->execute([
            "company_id" => $companyId,
            "gateway_public_ip" => $normalized["gateway_public_ip"],
            "pdf_field_mapping" => $mappingJson,
            "pdf_search_field" => $normalized["pdf_search_field"],
        ]);
        return 1;
    }

    /** @return array<string,mixed>|null */
    private function linha(int $companyId): ?array
    {
        $epoch = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === "sqlite"
            ? "CAST(strftime('%s', updated_at) AS INTEGER)"
            : "UNIX_TIMESTAMP(updated_at)";
        $statement = $this->connection->prepare(
            "SELECT gateway_public_ip, pdf_field_mapping, pdf_search_field, updated_at,
                    {$epoch} AS updated_at_epoch
             FROM configuracoes_empresa WHERE company_id = :company_id LIMIT 1",
        );
        $statement->execute(["company_id" => $companyId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }
}
