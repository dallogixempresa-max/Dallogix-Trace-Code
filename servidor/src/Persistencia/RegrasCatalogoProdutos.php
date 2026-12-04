<?php

declare(strict_types=1);

namespace App\Persistencia;

use PDO;

/**
 * Regras de catálogo usadas igualmente no PC industrial e no Central, para
 * que um produto aceito na origem também seja aceito na sincronização.
 */
final class RegrasCatalogoProdutos
{
    /** Mesmo formato que o Central exige ao receber o produto do PC. */
    public const PADRAO_CODIGO = '/^[A-Za-z0-9À-ÿ _.,\/-]{1,80}$/u';

    public const ERRO_CODIGO_INVALIDO =
        "SKU inválido. Use até 80 caracteres: letras, números, espaço e . , / _ -";

    public const ERRO_ROMANEIO_ATIVO =
        "Não é possível excluir o produto enquanto ele estiver vinculado a um romaneio ativo.";

    public static function codigoValido(string $code): bool
    {
        return $code !== "" && preg_match(self::PADRAO_CODIGO, $code) === 1;
    }

    /**
     * SKU aceito pelo Central para um produto local gravado antes da validação
     * na origem. Determinístico (mesmo SKU a cada reenvio do evento): troca os
     * caracteres recusados por "-" e acrescenta "_" + id local.
     */
    public static function corrigirCodigo(string $code, int $localId): string
    {
        if (self::codigoValido($code)) {
            return $code;
        }
        $suffix = "_" . $localId;
        $base = trim((string) preg_replace('/[^A-Za-z0-9À-ÿ _.,\/-]+/u', "-", $code), " -");
        $base = mb_substr($base, 0, 80 - strlen($suffix));
        $fixed = $base . $suffix;
        if ($base === "" || !self::codigoValido($fixed)) {
            $fixed = "SKU-" . strtoupper(substr(sha1($code), 0, 10)) . $suffix;
        }

        return $fixed;
    }

    /** SKU de um produto local que cedeu o próprio SKU no instantâneo. */
    public static function liberarCodigo(string $code, int $localId): string
    {
        $suffix = "_" . $localId;
        $fixed = mb_substr($code, 0, 80 - strlen($suffix)) . $suffix;

        return self::codigoValido($fixed) ? $fixed : self::corrigirCodigo($fixed, $localId);
    }

    /**
     * SKU automático único entre todas as instalações. O antigo "SKU" + id
     * local repetia o mesmo código em PCs diferentes e no Central, e o Central
     * juntava produtos distintos num só.
     */
    public static function gerarCodigoAutomatico(): string
    {
        return "SKU-" . strtoupper(bin2hex(random_bytes(5)));
    }

    /** Produto em romaneio não encerrado ou em carregamento ainda ativo. */
    public static function possuiRomaneioAtivo(PDO $connection, int $companyId, int $productId): bool
    {
        $statement = $connection->prepare(
            "SELECT 1
             FROM romaneio_itens ri
             JOIN romaneios r ON r.id = ri.romaneio_id AND r.company_id = :company_id
             WHERE ri.product_id = :product_id
               AND (r.status NOT IN ('FINALIZADO', 'CANCELADO')
                    OR EXISTS (
                        SELECT 1 FROM carregamentos c
                        WHERE c.company_id = r.company_id AND c.romaneio_id = r.id
                          AND c.state IN ('PREPARANDO', 'CARREGANDO', 'PAUSADO', 'FINALIZANDO', 'EMERGENCIA')
                    ))
             LIMIT 1",
        );
        $statement->execute(["company_id" => $companyId, "product_id" => $productId]);

        return $statement->fetchColumn() !== false;
    }
}
