<?php
declare(strict_types=1);

namespace App\Aplicacao;

use PDO;

/**
 * Regras de edição e exclusão de Dala feitas pelo administrador no Central.
 *
 * A Dala do Central é a mesma que o PC industrial vinculado usa. Excluir a
 * Dala de um PC ativo (a FK zera o vínculo) ou trocar o identificador dela
 * deixava o PC recebendo 409/422 em toda sincronização, sem caminho de volta.
 */
final class PoliticaDalaCentral
{
    /** Estados em que a esteira está de fato operando a carga. */
    private const ESTADOS_EM_OPERACAO = ["CARREGANDO", "PAUSADO", "FINALIZANDO", "EMERGENCIA"];

    public static function motivoRecusaExclusao(PDO $pdo, int $companyId, int $equipmentId): ?string
    {
        $pc = $pdo->prepare(
            "SELECT name FROM instalacoes_industriais
             WHERE company_id = :company_id AND equipment_id = :equipment_id
               AND archived_at IS NULL
             LIMIT 1",
        );
        $pc->execute(["company_id" => $companyId, "equipment_id" => $equipmentId]);
        $pcName = $pc->fetchColumn();
        if ($pcName !== false) {
            return "Esta Dala está vinculada ao PC industrial \"" . (string) $pcName . "\". "
                . "Desvincule o PC na lista de PCs industriais antes de excluir a Dala; "
                . "caso contrário, o PC deixaria de sincronizar com o servidor central.";
        }

        $placeholders = implode(",", array_map(
            static fn (int $index): string => ":estado_{$index}",
            array_keys(self::ESTADOS_EM_OPERACAO),
        ));
        $loading = $pdo->prepare(
            "SELECT 1 FROM carregamentos
             WHERE company_id = :company_id AND equipment_id = :equipment_id
               AND state IN ({$placeholders})
             LIMIT 1",
        );
        $parameters = ["company_id" => $companyId, "equipment_id" => $equipmentId];
        foreach (self::ESTADOS_EM_OPERACAO as $index => $state) {
            $parameters["estado_{$index}"] = $state;
        }
        $loading->execute($parameters);
        if ($loading->fetchColumn() !== false) {
            return "Não é possível excluir a Dala enquanto houver carregamento em andamento nela.";
        }

        return null;
    }

    /**
     * O identificador amarra a Dala do Central à Dala local do PC (snapshot e
     * eventos). No Central ele é somente leitura, como já é na tela; a troca
     * continua possível pelo próprio PC, que envia o código anterior.
     */
    public static function motivoRecusaTrocaIdentificador(
        bool $instalacaoLocal,
        string $codigoAtual,
        string $codigoNovo,
    ): ?string {
        if ($instalacaoLocal || $codigoAtual === $codigoNovo) {
            return null;
        }
        return "O identificador da Dala não pode ser alterado no servidor central: "
            . "ele vincula a Dala ao PC industrial. Altere os demais dados ou cadastre uma nova Dala.";
    }
}
