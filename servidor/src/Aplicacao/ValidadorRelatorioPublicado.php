<?php
declare(strict_types=1);
namespace App\Aplicacao;

/**
 * Confere, no Central, o manifesto do PDF de auditoria publicado pelo PC.
 *
 * As solicitações de captura de EXCESSO são espelhadas do PC, mas podem chegar
 * só em parte (romaneio aberto durante o deploy, evento na fila morta). Para o
 * PDF publicado pelo PC vale a contagem informada por ele, desde que seja
 * coerente (fotos de excesso <= excessos) e não menor que a espelhada no
 * Central. A regra estrita (igualdade) fica para PDF gerado no Central. As contagens que o
 * Central consegue verificar (SEM_LEITURA e PRODUTO_INCORRETO, pelas leituras)
 * continuam obrigatórias.
 */
final class ValidadorRelatorioPublicado
{
    public static function contagensConferem(
        array $manifest,
        int $noReadCount,
        int $excessCount,
        int $wrongProductCount,
        bool $excessoVerificavel,
    ): bool {
        $evidenceCount = (int) ($manifest["evidence_count"] ?? -1);
        $countsMatch = (int) ($manifest["no_read_count"] ?? -1) === $noReadCount
            && $evidenceCount >= 0 && $evidenceCount <= $noReadCount;

        $publishedExcess = (int) ($manifest["excess_count"] ?? 0);
        $excessEvidence = (int) ($manifest["excess_evidence_count"] ?? -1);
        $excessMatches = $excessoVerificavel
            ? $publishedExcess === $excessCount && $excessEvidence >= 0 && $excessEvidence <= $excessCount
            : $publishedExcess >= 0 && $excessCount <= $publishedExcess
                && $excessEvidence >= 0 && $excessEvidence <= $publishedExcess;

        $wrongEvidence = (int) ($manifest["wrong_product_evidence_count"] ?? -1);
        $wrongMatches = (int) ($manifest["wrong_product_count"] ?? -1) === $wrongProductCount
            && $wrongEvidence >= 0 && $wrongEvidence <= $wrongProductCount;

        $version = $manifest["version"] ?? null;
        return $countsMatch
            && (($version === 3 && $excessMatches && $wrongMatches)
                // Versões anteriores não registravam fotos de produtos fora do romaneio.
                || ($version === 2 && $excessMatches && $wrongProductCount === 0)
                || ($version === 1 && $excessCount === 0 && $wrongProductCount === 0));
    }

    /**
     * O manifesto gravado por receber_relatorio_auditoria.php identifica o PC
     * como origem. Manifestos antigos recebidos do PC não têm a lista
     * source_images, que só o gerador local grava.
     */
    public static function publicadoPelaInstalacao(?array $manifest): bool
    {
        if (!is_array($manifest) || !isset($manifest["pdf_sha256"])) {
            return false;
        }
        if (($manifest["source"] ?? null) === "instalacao_local") {
            return true;
        }
        return !array_key_exists("source", $manifest) && !array_key_exists("source_images", $manifest);
    }
}
