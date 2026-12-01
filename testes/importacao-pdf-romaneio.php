<?php
declare(strict_types=1);

require_once __DIR__ . "/../servidor/src/Aplicacao/ImportadorRomaneioPdf.php";

use function App\Aplicacao\pdf_extract_text;
use function App\Aplicacao\pdf_field_value;
use function App\Aplicacao\pdf_normalize;
use function App\Aplicacao\pdf_parse_items;
use function App\Aplicacao\pdf_quantity_line;

function verificarImportacaoPdf(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$fixture = <<<'PDFTEXT'
PEDIDO DE ENTREGA AGRUPADO
Empresa:
Nutridani Alimentos Pet
Ordem de Carga.: 3978
PRODUTOS
DESCRIÇÃO
QTD
REFERÊNCIA
ANOTAÇÃO
6
R. CAES ADULTO BILLY DOG 15 KG
90,00
101L1
7890000000001
7890000000002
R. GATOS QUARTZ 15 KG
3
4
R. CAES ADULTO BILLY DOG 15 KG
7890000000001
5
R. PRODUTO SEM CADASTRO
7890000000999
TOTAL
18
PDFTEXT;

$catalog = [
    pdf_normalize("7890000000001") => ["id" => 11, "name" => "Billy Dog"],
    pdf_normalize("7890000000002") => ["id" => 12, "name" => "Quartz Gatos"],
];
$fields = [
    "codigo" => pdf_field_value($fixture, "Ordem de Carga"),
    "expedidor" => pdf_field_value($fixture, "Empresa"),
];
verificarImportacaoPdf($fields["codigo"] === "3978", "Não extraiu o número do pedido no mesmo rótulo.");
verificarImportacaoPdf($fields["expedidor"] === "Nutridani Alimentos Pet", "Não extraiu o valor na linha após o rótulo.");
verificarImportacaoPdf(pdf_normalize("NÃO É DOCUMENTO FISCAL") === "NAO E DOCUMENTO FISCAL", "Não normalizou acentos portugueses para reconhecer o rodapé.");
verificarImportacaoPdf(pdf_quantity_line("15 KG", []) === null, "Interpretou o peso da embalagem como quantidade de sacas.");

$items = pdf_parse_items($fixture, "Referência", "Quantidade", "Descrição", $catalog, "barcode");
verificarImportacaoPdf(count($items) === 3, "Não consolidou os itens em três produtos.");
verificarImportacaoPdf($items[0]["product_id"] === 11 && $items[0]["quantity"] === 10, "Não somou linhas repetidas do mesmo produto.");
verificarImportacaoPdf($items[1]["product_id"] === 12 && $items[1]["quantity"] === 3, "Não associou quantidade que aparece depois do código.");
verificarImportacaoPdf($items[2]["product_id"] === null && $items[2]["identifier"] === "7890000000999" && $items[2]["quantity"] === 5, "Não preservou produto sem cadastro para revisão manual.");
verificarImportacaoPdf(array_sum(array_column($items, "quantity")) === 18, "O total do pedido não corresponde às linhas importadas.");
// PDFs fora do layout configurado devem voltar com a mensagem orientativa,
// e não como "Class App\\Aplicacao\\RuntimeException not found".
foreach ([
    ["Documento sem colunas configuradas", "cabeçalhos das colunas"],
    ["Referência\nQuantidade\nTotal geral", "linhas de produtos"],
] as [$conteudoInvalido, $trechoEsperado]) {
    try {
        pdf_parse_items($conteudoInvalido, "Referência", "Quantidade", "Descrição", $catalog, "barcode");
        verificarImportacaoPdf(false, "PDF sem itens foi aceito.");
    } catch (RuntimeException $erro) {
        verificarImportacaoPdf(get_class($erro) === "RuntimeException", "Exceção do importador não é a RuntimeException global.");
        verificarImportacaoPdf(str_contains($erro->getMessage(), $trechoEsperado), "Mensagem inesperada: " . $erro->getMessage());
    }
}
echo "ok — fixture de importação PDF\n";

// Modelo "código - descrição" (Romaneio de Pedido V4): sem coluna REFERÊNCIA,
// código de barras truncado e várias entregas no mesmo PDF.
$fixtureV4 = <<<'PDFTEXT'
VENDEDOR:
7549 -
25223150
MOTORISTA.:
DOCUMENTO:
288702
25/11/2026
PRODUTOS
DESCRIÇÃO
QTD
LOTE
LT. ALTER.
QTD.
CÓD. BARRAS
ANOTAÇÃO
PESO
199 - R. CAES ADULTO OSSINHO
CARNE 15 KG
105
673L2
78982507800
1.575,00
5368 - R. GATOS CARNE 15 KG
10
1203L3
78982507818
150,00
1ª ENTREGA
115
NÃO É DOCUMENTO FISCAL - NÃO COMPROVA PAGAMENTO
Assinatura
PESOBRUTO
VENDEDOR:
11390 -
23026225
DOCUMENTO:
289484
PRODUTOS
DESCRIÇÃO
QTD
CÓD. BARRAS
199 - R. CAES ADULTO OSSINHO
CARNE 15 KG
20
673L2
78982507800
300,00
2ª ENTREGA
20
NÃO É DOCUMENTO FISCAL - NÃO COMPROVA PAGAMENTO
PDFTEXT;
$porCodigo = [pdf_normalize("199") => ["id" => 7, "name" => "R. CAES ADULTO OSSINHO CARNE 15 KG", "code" => "199"]];
$itensV4 = pdf_parse_items($fixtureV4, "Referência", "QTD", "Descrição", [], "barcode", $porCodigo);
verificarImportacaoPdf(count($itensV4) === 2, "O modelo V4 deveria gerar 2 produtos distintos.");
verificarImportacaoPdf($itensV4[0]["product_id"] === 7 && $itensV4[0]["quantity"] === 125, "O produto 199 deveria somar 125 sacas nas duas entregas.");
verificarImportacaoPdf($itensV4[0]["description"] === "R. CAES ADULTO OSSINHO CARNE 15 KG", "A descrição em duas linhas não foi unida.");
verificarImportacaoPdf(
    $itensV4[1]["product_id"] === null && $itensV4[1]["identifier"] === "5368" && $itensV4[1]["quantity"] === 10,
    "O produto 5368 não cadastrado deveria voltar sem product_id, com código e quantidade.",
);
try {
    pdf_parse_items(str_replace("1ª ENTREGA\n115", "1ª ENTREGA\n116", $fixtureV4), "Referência", "QTD", "Descrição", [], "barcode", $porCodigo);
    verificarImportacaoPdf(false, "Total das entregas divergente deveria impedir a importação.");
} catch (RuntimeException $exception) {
    verificarImportacaoPdf(str_contains($exception->getMessage(), "não confere"), "Mensagem de total divergente inesperada.");
}
// Cabeçalho do pedido seguinte com campos "número - texto" não vira item.
$fixtureV4Cabecalho = str_replace(
    "VENDEDOR:\n11390 -\n23026225",
    "VENDEDOR:\n11390 - FULANO DE TAL\n23026225\nCOND. PGTO:\n28 - 28 DIAS",
    $fixtureV4,
);
verificarImportacaoPdf($fixtureV4Cabecalho !== $fixtureV4, "A fixture do cabeçalho não foi alterada.");
$itensCabecalho = pdf_parse_items($fixtureV4Cabecalho, "Referência", "QTD", "Descrição", [], "barcode", $porCodigo);
verificarImportacaoPdf(
    array_column($itensCabecalho, "identifier") === ["199", "5368"],
    "Campos do cabeçalho do 2º pedido viraram itens.",
);

// Quebra de página entre a descrição e a quantidade: rótulos não entram na descrição.
$fixtureQuebra = str_replace(
    "5368 - R. GATOS CARNE 15 KG\n10",
    "5368 - R. GATOS CARNE 15 KG\nPRODUTOS\nDESCRIÇÃO\nQTD\nLOTE\nLT. ALTER.\nQTD.\nCÓD. BARRAS\n10",
    $fixtureV4,
);
$itensQuebra = pdf_parse_items($fixtureQuebra, "Referência", "QTD", "Descrição", [], "barcode", $porCodigo);
verificarImportacaoPdf(
    $itensQuebra[1]["description"] === "R. GATOS CARNE 15 KG" && $itensQuebra[1]["quantity"] === 10,
    "Rótulos do cabeçalho repetido entraram na descrição ou a quantidade se perdeu.",
);

// Sem a assinatura do V4 (CÓD. BARRAS ou total da entrega), lista numerada de outro
// fornecedor não é lida como "código - descrição".
try {
    pdf_parse_items("PEDIDO 123\nPRODUTOS\nItem\nQuantidade\n1 - RACAO CAES 15KG\n10\n2 - RACAO GATOS\n5", "Referência", "QTD", "Descrição", [], "barcode", [pdf_normalize("1") => ["id" => 99, "name" => "Outro", "code" => "1"]]);
    verificarImportacaoPdf(false, "Lista numerada sem assinatura do V4 deveria continuar recusada.");
} catch (RuntimeException $exception) {
    verificarImportacaoPdf(str_contains($exception->getMessage(), "Não localizei os cabeçalhos"), "Mensagem inesperada para PDF sem assinatura do V4.");
}
echo "ok — modelo código - descrição (V4)\n";

if (isset($argv[1])) {
    $path = $argv[1];
    $binary = is_file($path) ? file_get_contents($path) : false;
    if (!is_string($binary) || !str_starts_with($binary, "%PDF-")) {
        throw new RuntimeException("O arquivo PDF informado não pôde ser lido.");
    }
    $text = pdf_extract_text($binary);
    $orderNumber = pdf_field_value($text, "Ordem de Carga");
    $company = pdf_field_value($text, "Empresa");
    preg_match_all('/(?<!\d)\d{8,14}(?!\d)/u', $text, $matches);
    $catalog = [];
    foreach (array_values(array_unique($matches[0])) as $index => $barcode) {
        $catalog[pdf_normalize($barcode)] = ["id" => $index + 1, "name" => "Produto de teste {$index}"];
    }
    $items = pdf_parse_items($text, "Referência", "Quantidade", "Descrição", $catalog, "barcode");
    $quantityTotal = array_sum(array_column($items, "quantity"));
    verificarImportacaoPdf($orderNumber === "3978", "O PDF real não retornou o pedido 3978.");
    verificarImportacaoPdf($company === "Nutridani Alimentos Pet", "O PDF real não retornou a empresa esperada.");
    verificarImportacaoPdf(count($items) >= 10, "O PDF real retornou poucos itens.");
    verificarImportacaoPdf($quantityTotal === 1421, "O total de sacas extraído do PDF real não é 1.421.");
    echo "ok — PDF 3978: " . count($items) . " itens consolidados, {$quantityTotal} sacas\n";
}
