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

    /**
     * Um PC já ativado guarda a sua Dala na base local e só aceita, no
     * instantâneo e nos eventos, a Dala do Central de mesmo identificador.
     * Vinculá-lo a uma Dala de outro identificador trava a sincronização dele
     * (e do PC dono daquela Dala). Retorna o motivo da recusa ou null.
     */
    public static function motivoRecusaVinculoDala(
        bool $pcAtivado,
        ?string $codigoDalaLocalDoPc,
        string $codigoDalaEscolhida,
    ): ?string {
        $local = trim((string) $codigoDalaLocalDoPc);
        if (!$pcAtivado || $local === "" || $local === trim($codigoDalaEscolhida)) {
            return null;
        }
        return "Este PC já foi ativado e mantém a Dala local \"{$local}\". Vincule-o de novo à Dala de "
            . "identificador \"{$local}\": uma Dala de outro identificador travaria a sincronização do PC.";
    }
}
