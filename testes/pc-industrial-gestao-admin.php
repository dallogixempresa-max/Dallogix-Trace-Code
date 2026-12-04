<?php
declare(strict_types=1);

// O administrador da empresa gerencia os PCs industriais da própria empresa
// (renomear, vincular/desvincular Dala, bloquear/liberar acesso). Criar PC,
// gerar código de ativação, revogar, arquivar e excluir continuam da Master.

require_once __DIR__ . "/../servidor/src/Aplicacao/PoliticaGestaoPcIndustrial.php";

use App\Aplicacao\PoliticaGestaoPcIndustrial;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

foreach (["rename", "assign_equipment", "unassign_equipment", "block_access", "unblock_access"] as $action) {
    verificar(PoliticaGestaoPcIndustrial::podeExecutar("ADMIN_EMPRESA", $action), "Admin da empresa sem permissão para {$action}.");
    verificar(PoliticaGestaoPcIndustrial::podeExecutar("ADMIN_DALLOGIX", $action), "Master perdeu {$action}.");
    verificar(!PoliticaGestaoPcIndustrial::podeExecutar("SUPERVISOR", $action), "Supervisor ganhou {$action}.");
    verificar(!PoliticaGestaoPcIndustrial::podeExecutar("USUARIO", $action), "Operador ganhou {$action}.");
}
foreach (["create", "generate_activation_code", "revoke_access", "archive", "restore_archive", "delete_archived"] as $action) {
    verificar(!PoliticaGestaoPcIndustrial::podeExecutar("ADMIN_EMPRESA", $action), "Admin da empresa ganhou a ação comercial {$action}.");
    verificar(PoliticaGestaoPcIndustrial::podeExecutar("ADMIN_DALLOGIX", $action), "Master perdeu {$action}.");
}
verificar(PoliticaGestaoPcIndustrial::empresaPermitida(false, 7, 7), "Admin não alcança PC da própria empresa.");
verificar(!PoliticaGestaoPcIndustrial::empresaPermitida(false, 7, 8), "Admin alcança PC de outra empresa.");
verificar(!PoliticaGestaoPcIndustrial::empresaPermitida(false, null, 8), "Usuário sem empresa alcança PC.");
verificar(PoliticaGestaoPcIndustrial::empresaPermitida(true, null, 8), "Master não alcança PC das empresas.");

$endpoint = file_get_contents(__DIR__ . "/../servidor/api/instalacoes_industriais.php");
verificar(
    !str_contains($endpoint, "Somente o perfil Master pode gerenciar acessos de PCs industriais."),
    "A API ainda barra todo POST de quem não é Master.",
);
verificar(str_contains($endpoint, "PoliticaGestaoPcIndustrial::podeExecutar("), "A API não usa a política de gestão de PCs.");
verificar(substr_count($endpoint, '$requireInstallationCompany($row["company_id"])') >= 3, "Ação do admin sem checagem da empresa do PC.");
verificar(str_contains($endpoint, "OR company_id = :company_id"), "Renomear não está limitado à empresa do administrador.");
verificar(
    (bool) preg_match('/\$action === "unassign_equipment".*?equipment_id = NULL, auto_link_first_dala = 1/s', $endpoint),
    "Desvincular a Dala não libera o PC a vincular a próxima Dala dele.",
);
verificar(
    (bool) preg_match('/\$includeArchived = \(\$isMaster \|\| \(\$actor\["role"\] \?\? ""\) === "ADMIN_EMPRESA"\)/', $endpoint),
    "O administrador da empresa não vê os PCs arquivados.",
);

echo "Gestão diária dos PCs industriais liberada ao administrador da empresa.\n";
