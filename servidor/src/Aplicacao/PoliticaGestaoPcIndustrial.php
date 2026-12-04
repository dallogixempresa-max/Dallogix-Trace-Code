<?php
declare(strict_types=1);

namespace App\Aplicacao;

/**
 * Quem pode executar cada ação sobre PCs industriais.
 *
 * Criar PC, gerar código de ativação, revogar ativação, arquivar e excluir
 * continuam decisões comerciais da Master. A gestão do dia a dia dos PCs da
 * própria empresa (renomear, vincular/desvincular a Dala e bloquear ou liberar
 * o acesso) é do administrador da empresa.
 */
final class PoliticaGestaoPcIndustrial
{
    public const ACOES_DO_ADMINISTRADOR_DA_EMPRESA = [
        "rename",
        "assign_equipment",
        "unassign_equipment",
        "block_access",
        "unblock_access",
    ];

    public static function podeExecutar(string $role, string $action): bool
    {
        if ($role === "ADMIN_DALLOGIX") {
            return true;
        }
        return $role === "ADMIN_EMPRESA"
            && in_array($action, self::ACOES_DO_ADMINISTRADOR_DA_EMPRESA, true);
    }

    /** O administrador da empresa só enxerga e altera PCs da própria empresa. */
    public static function empresaPermitida(bool $master, ?int $actorCompanyId, int $installationCompanyId): bool
    {
        return $master || ($actorCompanyId !== null && $actorCompanyId > 0 && $actorCompanyId === $installationCompanyId);
    }
}
