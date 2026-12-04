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
 *
 * Conflitos são decididos pela revisão do Central (sync_revisao), não pelo
 * relógio do PC: o PC guarda a última revisão aplicada e a envia como
 * base_revisao; mudança do PC baseada em revisão anterior é descartada.
 */
final class RepositorioConfiguracoesEmpresaSincronizadas
{
    public const TIPO_AGREGADO = "configuracoes_empresa";

    /** Motivo do último descarte de alteração vinda do PC (para logs_erros). */
    private ?string $descarte = null;

    public function __construct(private readonly PDO $connection)
    {
    }

    public function consumirDescarte(): ?string
    {
        $descarte = $this->descarte;
        $this->descarte = null;
        return $descarte;
    }

    /** PC: revisão do Central em que a configuração local se baseia. */
    public function revisaoLocal(int $companyId): int
    {
        return (int) ($this->linha($companyId)["sync_revisao"] ?? 0);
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
        $normalized["revisao"] = (int) ($row["sync_revisao"] ?? 0);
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
        $changed = $this->gravar($companyId, $normalized);
        $revision = filter_var($config["revisao"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0]]);
        if ($revision !== false && $revision !== null) {
            $this->connection->prepare(
                "UPDATE configuracoes_empresa SET sync_revisao = :revisao
                 WHERE company_id = :company_id AND sync_revisao <> :revisao_atual",
            )->execute(["revisao" => (int) $revision, "revisao_atual" => (int) $revision, "company_id" => $companyId]);
        }
        return $changed;
    }

    /**
     * Central: aplica a alteração feita num PC (evento CONFIGURACAO_ATUALIZADA).
     * Eventos antigos, sem os valores, só ficam na auditoria. Uma alteração do
     * Central mais recente que a do PC prevalece.
     */
    public function aplicarDoPc(int $companyId, array $data): int
    {
        $this->descarte = null;
        $changedAt = filter_var($data["changed_at_epoch_ms"] ?? null, FILTER_VALIDATE_INT);
        if (!array_key_exists("pdf_field_mapping", $data) || $changedAt === false || $changedAt === null) {
            return 0;
        }
        $normalized = self::normalizar($data);
        if ($normalized === null) {
            return 0;
        }
        $row = $this->linha($companyId);
        $centralRevision = (int) ($row["sync_revisao"] ?? 0);
        $baseRevision = filter_var($data["base_revisao"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0]]);
        if ($baseRevision !== false && $baseRevision !== null) {
            if ($row !== null && $centralRevision > (int) $baseRevision) {
                $this->descarte = "Alteração das configurações da empresa feita no PC (revisão {$baseRevision}) "
                    . "descartada: o Central já tinha a revisão {$centralRevision}.";
                return 0;
            }
        } elseif ($row !== null && is_numeric($row["updated_at_epoch"] ?? null)
            && (int) $row["updated_at_epoch"] * 1000 > (int) $changedAt) {
            // PC sem revisão (versão anterior): só resta comparar horários.
            $this->descarte = "Alteração das configurações da empresa feita em PC sem revisão descartada: "
                . "o Central tem alteração mais recente.";
            return 0;
        }
        $changed = $this->gravar($companyId, $normalized, $row);
        if ($changed === 1) {
            $this->incrementarRevisao($companyId);
        }
        return $changed;
    }

    /** Central: conta uma mudança das configurações da empresa. */
    public function incrementarRevisao(int $companyId): void
    {
        $this->connection->prepare(
            "UPDATE configuracoes_empresa SET sync_revisao = sync_revisao + 1 WHERE company_id = :company_id",
        )->execute(["company_id" => $companyId]);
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
            "SELECT gateway_public_ip, pdf_field_mapping, pdf_search_field, updated_at, sync_revisao,
                    {$epoch} AS updated_at_epoch
             FROM configuracoes_empresa WHERE company_id = :company_id LIMIT 1",
        );
        $statement->execute(["company_id" => $companyId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }
}
