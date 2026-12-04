<?php

declare(strict_types=1);

namespace App\Aplicacao;

use PDO;

/**
 * Destino (Dala/PC) de um romaneio no central. O destino efetivo é o PC
 * atribuído pelo admin ou, sem atribuição, o PC onde o romaneio foi criado.
 * Sem nenhum dos dois o romaneio fica sem PC fixo e o destino é definido ao
 * preparar o carregamento escolhendo a Dala.
 */
final class ReatribuicaoDestinoRomaneio
{
    /** @return array{id:int,name:string}|null PC ativo que opera a Dala */
    public static function instalacaoDaDala(PDO $pdo, int $companyId, int $equipmentId): ?array
    {
        $statement = $pdo->prepare(
            "SELECT id, name FROM instalacoes_industriais
             WHERE company_id = :company_id AND equipment_id = :equipment_id AND archived_at IS NULL
             ORDER BY id LIMIT 1",
        );
        $statement->execute(["company_id" => $companyId, "equipment_id" => $equipmentId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row ? ["id" => (int) $row["id"], "name" => (string) $row["name"]] : null;
    }

    /** @return array{assigned:?int,origin:?int,effective:?int,has_loading:bool}|null */
    public static function destinoAtual(PDO $pdo, int $companyId, int $manifestId): ?array
    {
        $statement = $pdo->prepare(
            "SELECT r.assigned_installation_id, r.remote_installation_id,
                    EXISTS(SELECT 1 FROM carregamentos c WHERE c.company_id = r.company_id AND c.romaneio_id = r.id) AS has_loading
             FROM romaneios r WHERE r.id = :id AND r.company_id = :company_id LIMIT 1",
        );
        $statement->execute(["id" => $manifestId, "company_id" => $companyId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $assigned = $row["assigned_installation_id"] === null ? null : (int) $row["assigned_installation_id"];
        $origin = $row["remote_installation_id"] === null ? null : (int) $row["remote_installation_id"];

        return [
            "assigned" => $assigned,
            "origin" => $origin,
            "effective" => $assigned ?? $origin,
            "has_loading" => (bool) $row["has_loading"],
        ];
    }

    public static function atribuir(PDO $pdo, int $companyId, int $manifestId, ?int $installationId): void
    {
        $pdo->prepare(
            "UPDATE romaneios
             SET assigned_installation_id = :installation_id,
                 assigned_installation_company_id = :installation_company_id
             WHERE id = :id AND company_id = :company_id",
        )->execute([
            "installation_id" => $installationId,
            "installation_company_id" => $installationId === null ? null : $companyId,
            "id" => $manifestId,
            "company_id" => $companyId,
        ]);
    }

    /**
     * Preparação pelo central numa Dala. Antes do primeiro carregamento o
     * romaneio passa a ser do PC dessa Dala; se ele já tinha outro destino, só
     * com confirmação explícita. O PC antigo deixa de oferecê-lo pelo aviso
     * romaneios_reatribuidos do instantâneo.
     *
     * @return array{action:string,from:?int,to:?int,to_name:?string}
     *   action: none (nada muda), assign (gravar destino) ou confirm (pedir confirmação)
     */
    public static function paraPreparacao(PDO $pdo, int $companyId, int $manifestId, int $equipmentId, bool $confirmed): array
    {
        $none = ["action" => "none", "from" => null, "to" => null, "to_name" => null];
        $target = self::instalacaoDaDala($pdo, $companyId, $equipmentId);
        $current = self::destinoAtual($pdo, $companyId, $manifestId);
        if ($target === null || $current === null || $current["has_loading"]) {
            return $none;
        }
        if ($current["effective"] === $target["id"]) {
            return $none;
        }
        $action = ($current["effective"] === null || $confirmed) ? "assign" : "confirm";

        return ["action" => $action, "from" => $current["effective"], "to" => $target["id"], "to_name" => $target["name"]];
    }

    /**
     * Tirar o romaneio do PC a que ele já estava destinado é decisão da gestão
     * (mesma regra da troca de destino no PATCH de romaneios). Definir o destino
     * de um romaneio sem PC fixo continua livre para quem prepara o carregamento.
     *
     * @param array{action:string,from:?int} $reassignment resultado de paraPreparacao
     */
    public static function perfilPodeAplicar(string $role, array $reassignment): bool
    {
        if (!in_array($reassignment["action"] ?? "none", ["assign", "confirm"], true)
            || ($reassignment["from"] ?? null) === null) {
            return true;
        }

        return in_array($role, ["ADMIN_EMPRESA", "SUPERVISOR"], true);
    }

    public static function nomeInstalacao(PDO $pdo, int $companyId, ?int $installationId): ?string
    {
        if ($installationId === null) {
            return null;
        }
        $statement = $pdo->prepare(
            "SELECT name FROM instalacoes_industriais WHERE id = :id AND company_id = :company_id LIMIT 1",
        );
        $statement->execute(["id" => $installationId, "company_id" => $companyId]);
        $name = $statement->fetchColumn();

        return $name === false ? null : (string) $name;
    }
}
