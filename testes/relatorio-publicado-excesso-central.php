<?php
declare(strict_types=1);

// PDF de auditoria publicado pelo PC com saca a mais (EXCESSO): o Central não
// replica as solicitações de captura, aceita a contagem do PC e nunca grava um
// PDF sem fotos por cima do publicado.

require_once __DIR__ . "/../servidor/src/Aplicacao/ValidadorRelatorioPublicado.php";

use App\Aplicacao\ValidadorRelatorioPublicado as Validador;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$publicado = [
    "version" => 3,
    "source" => "instalacao_local",
    "pdf_sha256" => str_repeat("a", 64),
    "no_read_count" => 1,
    "evidence_count" => 1,
    "excess_count" => 2,
    "excess_evidence_count" => 2,
    "wrong_product_count" => 0,
    "wrong_product_evidence_count" => 0,
];

// Central: 0 solicitações EXCESSO replicadas. Antes era recusado (2 !== 0).
verificar(
    Validador::contagensConferem($publicado, 1, 0, 0, false),
    "O PDF publicado pelo PC com EXCESSO deve ser aceito no Central.",
);
// Fotos de excesso acima dos excessos informados continuam recusadas.
$incoerente = $publicado;
$incoerente["excess_evidence_count"] = 3;
verificar(!Validador::contagensConferem($incoerente, 1, 0, 0, false), "Manifesto incoerente não pode ser aceito.");
// Contagens que o Central verifica pelas leituras continuam obrigatórias.
verificar(!Validador::contagensConferem($publicado, 2, 0, 0, false), "SEM_LEITURA divergente deve recusar o PDF.");
verificar(!Validador::contagensConferem($publicado, 1, 0, 1, false), "PRODUTO_INCORRETO divergente deve recusar o PDF.");
// Onde as solicitações existem (verificável), a contagem precisa bater.
verificar(Validador::contagensConferem($publicado, 1, 2, 0, true), "Contagem verificável igual deve ser aceita.");
verificar(!Validador::contagensConferem($publicado, 1, 1, 0, true), "Contagem verificável divergente deve ser recusada.");
// Romaneio aberto durante o deploy: o Central tem só parte dos EXCESSO do PC.
verificar(Validador::contagensConferem($publicado, 1, 1, 0, false), "EXCESSO espelhado em parte não descarta o PDF do PC.");
verificar(!Validador::contagensConferem($publicado, 1, 3, 0, false), "Central com mais EXCESSO que o PDF do PC indica PDF desatualizado.");
// Versões antigas mantêm a regra anterior.
verificar(Validador::contagensConferem(["version" => 1, "no_read_count" => 0, "evidence_count" => 0], 0, 0, 0, false), "Manifesto v1 sem incidentes deve continuar aceito.");

// Origem: recebido do PC (novo ou antigo) x gerado localmente.
verificar(Validador::publicadoPelaInstalacao($publicado), "Manifesto recebido do PC deve ser reconhecido.");
$antigo = $publicado;
unset($antigo["source"]);
verificar(Validador::publicadoPelaInstalacao($antigo), "Manifesto antigo recebido do PC (sem source_images) deve ser reconhecido.");
$gerado = $antigo + ["source_images" => []];
verificar(!Validador::publicadoPelaInstalacao($gerado), "PDF gerado no Central não é publicado pelo PC.");
verificar(!Validador::publicadoPelaInstalacao(null), "Sem manifesto não há PDF publicado.");

$report = file_get_contents(__DIR__ . "/../servidor/api/relatorios/relatorio_auditoria.php");
verificar(
    preg_match('/if \(!\$isLocalReport && \$publishedByInstallation\) \{[^}]*-auditoria-central\.pdf/', $report) === 1,
    "O Central deve gravar o PDF gerado em outro caminho quando há PDF publicado pelo PC.",
);
verificar(
    preg_match('/if \(\$isLocalReport\) \{\s*\$incidentsWithoutRequest/', $report) === 1,
    "A pendência 'foto não solicitada' só pode ser registrada no PC.",
);
verificar(
    str_contains($report, 'ValidadorRelatorioPublicado::contagensConferem(') && str_contains($report, '!$publishedByInstallation && $publishedExcessCount > 0,'),
    "O Central deve validar o PDF publicado sem recontar EXCESSO que não replica.",
);
verificar(!str_contains($report, '$publishedVersion'), "A versão do manifesto publicado é lida só pelo validador.");
$receiver = file_get_contents(__DIR__ . "/../servidor/api/sincronizacao/receber_relatorio_auditoria.php");
verificar(str_contains($receiver, '"source" => "instalacao_local"'), "O manifesto recebido deve marcar a origem PC.");

echo "ok\n";
