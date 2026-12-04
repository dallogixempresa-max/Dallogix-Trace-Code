<?php
declare(strict_types=1);

// Catálogo de produtos em sincronia entre os PCs (1 por Dala) e o Central:
// SKU automático sem colisão, instantâneo que não trava com SKU repetido,
// edição de SKU e de códigos de barras no PC aplicada ao mesmo produto do
// Central, SKU inválido recusado na origem e exclusão com romaneio ativo
// recusada igualmente no PC e no Central.

require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioFilaSincronizacao.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioProdutosRemotos.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioProdutosEventos.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioPayloadSincronizacao.php";

use App\Persistencia\RegrasCatalogoProdutos;
use App\Persistencia\RepositorioFilaSincronizacao;
use App\Persistencia\RepositorioPayloadSincronizacao;
use App\Persistencia\RepositorioProdutosEventos;
use App\Persistencia\RepositorioProdutosRemotos;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function novoBanco(): PDO
{
    $pdo = new PDO("sqlite::memory:", null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("CREATE TABLE produtos (
        id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, remote_product_id INTEGER,
        code TEXT NOT NULL, name TEXT NOT NULL, category TEXT, active INTEGER NOT NULL DEFAULT 1,
        central_romaneio_ativo INTEGER NOT NULL DEFAULT 0,
        UNIQUE(company_id, code), UNIQUE(company_id, remote_product_id))");
    $pdo->exec("CREATE TABLE codigos_produtos (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL,
        product_id INTEGER NOT NULL, barcode TEXT NOT NULL, UNIQUE(company_id, barcode))");
    $pdo->exec("CREATE TABLE fila_sincronizacao (company_id INTEGER, aggregate_type TEXT, aggregate_id INTEGER, status TEXT)");
    $pdo->exec("CREATE TABLE romaneios (id INTEGER PRIMARY KEY, company_id INTEGER, status TEXT)");
    $pdo->exec("CREATE TABLE romaneio_itens (id INTEGER PRIMARY KEY, company_id INTEGER, romaneio_id INTEGER, product_id INTEGER)");
    $pdo->exec("CREATE TABLE carregamentos (id INTEGER PRIMARY KEY, company_id INTEGER, romaneio_id INTEGER, state TEXT)");
    $pdo->exec("CREATE TABLE leituras (id INTEGER PRIMARY KEY, company_id INTEGER, product_id INTEGER)");
    $pdo->exec("CREATE TABLE ocorrencias (id INTEGER PRIMARY KEY, company_id INTEGER, product_id INTEGER)");
    return $pdo;
}

$produtosApi = (string) file_get_contents(__DIR__ . "/../servidor/api/produtos/produtos.php");
$instantaneoApi = (string) file_get_contents(__DIR__ . "/../servidor/api/sincronizacao/sincronizacao_instalacao.php");

// 1) SKU automático único entre instalações (antes: "SKU" + id local).
verificar(!str_contains($produtosApi, '"SKU" . $productId'), "SKU automático ainda usa o id local e colide entre PCs e Central.");
verificar(str_contains($produtosApi, "RegrasCatalogoProdutos::gerarCodigoAutomatico()"), "Cadastro deve gerar SKU automático global.");
$gerados = [];
for ($i = 0; $i < 200; $i++) {
    $gerados[RegrasCatalogoProdutos::gerarCodigoAutomatico()] = true;
}
verificar(count($gerados) === 200, "SKU automático repetiu.");
foreach (array_keys($gerados) as $gerado) {
    verificar(RegrasCatalogoProdutos::codigoValido($gerado), "SKU automático {$gerado} não seria aceito pelo Central.");
}
// No Central, dois PCs com produtos diferentes e SKUs automáticos não se fundem.
$central = novoBanco();
$eventos = new RepositorioProdutosEventos($central);
$a = $eventos->salvar(1, ["code" => array_keys($gerados)[0], "name" => "Ração Bovina 25kg", "barcode" => "789001"]);
$b = $eventos->salvar(1, ["code" => array_keys($gerados)[1], "name" => "Sal Mineral 30kg", "barcode" => "789002"]);
verificar($a !== $b, "Produtos de PCs diferentes foram fundidos no Central.");

// 2) Produto excluído e recriado no Central com o mesmo SKU não trava o instantâneo.
$pc = novoBanco();
$snapshot = new RepositorioProdutosRemotos($pc, new RepositorioFilaSincronizacao($pc));
$snapshot->sincronizar(1, [["id" => 10, "code" => "RAC25", "name" => "Ração", "active" => true, "barcodes" => ["789111"]]]);
$snapshot->sincronizar(1, []);
verificar((int) $pc->query("SELECT active FROM produtos WHERE remote_product_id = 10")->fetchColumn() === 0, "Produto excluído no Central deve ficar inativo no PC.");
$localId = (int) $pc->query("SELECT id FROM produtos WHERE remote_product_id = 10")->fetchColumn();
$snapshot->sincronizar(1, [["id" => 11, "code" => "RAC25", "name" => "Ração nova", "active" => true, "barcodes" => ["789111"]]]);
$linha = $pc->query("SELECT id, remote_product_id, active, name FROM produtos WHERE code = 'RAC25'")->fetch();
verificar((int) $linha["id"] === $localId && (int) $linha["remote_product_id"] === 11 && (int) $linha["active"] === 1, "Produto recriado no Central não foi revinculado no PC.");
verificar((int) $pc->query("SELECT COUNT(*) FROM produtos")->fetchColumn() === 1, "Produto recriado duplicou no PC.");

// SKUs trocados entre dois produtos no Central.
$snapshot->sincronizar(1, [
    ["id" => 11, "code" => "RAC25", "name" => "Ração nova", "active" => true, "barcodes" => ["789111"]],
    ["id" => 12, "code" => "SAL30", "name" => "Sal", "active" => true, "barcodes" => ["789333"]],
]);
$snapshot->sincronizar(1, [
    ["id" => 11, "code" => "SAL30", "name" => "Ração nova", "active" => true, "barcodes" => ["789111"]],
    ["id" => 12, "code" => "RAC25", "name" => "Sal", "active" => true, "barcodes" => ["789333"]],
]);
verificar($pc->query("SELECT code FROM produtos WHERE remote_product_id = 11")->fetchColumn() === "SAL30", "Troca de SKU não chegou ao produto 11.");
verificar($pc->query("SELECT code FROM produtos WHERE remote_product_id = 12")->fetchColumn() === "RAC25", "Troca de SKU não chegou ao produto 12.");

// SKU de produto que saiu do Central é liberado para o produto que passou a usá-lo.
$snapshot->sincronizar(1, [
    ["id" => 11, "code" => "SAL30", "name" => "Ração nova", "active" => true, "barcodes" => ["789111"]],
    ["id" => 12, "code" => "RAC25", "name" => "Sal", "active" => true, "barcodes" => ["789333"]],
    ["id" => 13, "code" => "MIN10", "name" => "Mineral", "active" => true, "barcodes" => ["789444"]],
]);
$snapshot->sincronizar(1, [
    ["id" => 11, "code" => "MIN10", "name" => "Ração nova", "active" => true, "barcodes" => ["789111"]],
    ["id" => 12, "code" => "RAC25", "name" => "Sal", "active" => true, "barcodes" => ["789333"]],
]);
verificar($pc->query("SELECT code FROM produtos WHERE remote_product_id = 11")->fetchColumn() === "MIN10", "SKU liberado não foi aplicado.");
verificar((int) $pc->query("SELECT active FROM produtos WHERE remote_product_id = 13")->fetchColumn() === 0, "Produto que saiu do Central deve ficar inativo.");

// Conflito com edição local pendente: pula o produto, não aborta o instantâneo.
$pc->exec("INSERT INTO produtos (company_id, code, name, active) VALUES (1, 'NOVO1', 'Local pendente', 1)");
$pendente = (int) $pc->lastInsertId();
$pc->exec("INSERT INTO fila_sincronizacao VALUES (1, 'produto', {$pendente}, 'ERRO')");
$snapshot->sincronizar(1, [
    ["id" => 11, "code" => "MIN10", "name" => "Ração nova", "active" => true, "barcodes" => ["789111"]],
    ["id" => 12, "code" => "NOVO1", "name" => "Sal", "active" => true, "barcodes" => ["789333"]],
    ["id" => 14, "code" => "OUTRO", "name" => "Outro", "active" => true, "barcodes" => ["789555"]],
]);
verificar($pc->query("SELECT name FROM produtos WHERE id = {$pendente}")->fetchColumn() === "Local pendente", "Edição local pendente foi sobrescrita.");
verificar((int) $pc->query("SELECT active FROM produtos WHERE remote_product_id = 12")->fetchColumn() === 1, "Produto em conflito não pode ser desativado.");
verificar((int) $pc->query("SELECT COUNT(*) FROM produtos WHERE remote_product_id = 14")->fetchColumn() === 1, "Demais produtos do instantâneo devem ser aplicados.");
$pc->exec("DELETE FROM fila_sincronizacao");

// 3) Edição de SKU e de código de barras no PC atualiza o mesmo produto no Central.
$central = novoBanco();
$eventos = new RepositorioProdutosEventos($central);
$x = $eventos->salvar(1, ["code" => "RAC-25", "name" => "Ração", "barcode" => "789111"]);
$outro = $eventos->salvar(1, ["code" => "OUTRO", "name" => "Outro", "barcode" => "789999"]);
$editado = $eventos->salvar(1, ["central_product_id" => $x, "code" => "RAC25", "name" => "Ração", "barcode" => "789222", "barcodes" => ["789222"]]);
verificar($editado === $x, "Edição de SKU no PC criou outro produto no Central.");
verificar((int) $central->query("SELECT COUNT(*) FROM produtos")->fetchColumn() === 2, "Edição de SKU duplicou o catálogo do Central.");
verificar($central->query("SELECT code FROM produtos WHERE id = {$x}")->fetchColumn() === "RAC25", "SKU novo não chegou ao Central.");
$codigos = $central->query("SELECT barcode FROM codigos_produtos WHERE product_id = {$x} ORDER BY barcode")->fetchAll(PDO::FETCH_COLUMN);
verificar($codigos === ["789222"], "Código de barras antigo continuou no Central: " . implode(",", $codigos));
// Produto ainda sem vínculo no PC: o SKU anterior identifica o produto.
$porSkuAnterior = $eventos->salvar(1, ["previous_code" => "RAC25", "code" => "RAC-26", "name" => "Ração", "barcode" => "789222"]);
verificar($porSkuAnterior === $x && (int) $central->query("SELECT COUNT(*) FROM produtos")->fetchColumn() === 2, "SKU anterior não identificou o produto.");
// Código de barras de outro produto: erro visível, sem trocar de dono.
try {
    $eventos->salvar(1, ["central_product_id" => $x, "code" => "RAC-26", "name" => "Ração", "barcode" => "789999", "barcodes" => ["789999"]]);
    throw new LogicException("Código de barras de outro produto foi aceito.");
} catch (RuntimeException $exception) {
    verificar(str_contains($exception->getMessage(), "789999"), "Erro do código de barras deve citar o código.");
}
verificar((int) $central->query("SELECT product_id FROM codigos_produtos WHERE barcode = '789999'")->fetchColumn() === $outro, "Código de barras mudou de dono.");
// PC antigo (sem os campos novos) continua aceito pelo código.
verificar($eventos->salvar(1, ["code" => "RAC-26", "name" => "Ração antiga", "barcode" => "789777"]) === $x, "Evento de PC antigo deixou de ser aceito.");

// O PC envia o id do Central e todos os códigos de barras do produto.
$pc = novoBanco();
$pc->exec("INSERT INTO produtos (id, company_id, remote_product_id, code, name, active) VALUES (5, 1, 77, 'RAC25', 'Ração', 1)");
$pc->exec("INSERT INTO codigos_produtos (company_id, product_id, barcode) VALUES (1, 5, '789222'), (1, 5, '789223')");
$payload = (new RepositorioPayloadSincronizacao($pc))->prepararEvento([
    "company_id" => 1,
    "aggregate_id" => 5,
    "payload" => json_encode(["action" => "PRODUTO_ATUALIZADO", "data" => ["name" => "Ração", "previous_code" => "RAC-25"]]),
]);
verificar($payload["data"]["central_product_id"] === 77, "Evento do PC deve levar o id do produto no Central.");
verificar($payload["data"]["barcodes"] === ["789222", "789223"], "Evento do PC deve levar todos os códigos de barras.");
verificar($payload["data"]["previous_code"] === "RAC-25", "Evento do PC deve manter o SKU anterior.");
verificar(str_contains($produtosApi, '"previous_code" => (string) $productBeforeUpdate["code"]'), "Edição de SKU no PC deve registrar o SKU anterior.");

// 4) SKU fora do formato do Central é recusado na origem (PC e Central).
verificar(!RegrasCatalogoProdutos::codigoValido("RAÇÃO (25KG)"), "SKU com parênteses deve ser recusado.");
verificar(!RegrasCatalogoProdutos::codigoValido("SAL+MIN"), "SKU com + deve ser recusado.");
verificar(!RegrasCatalogoProdutos::codigoValido(str_repeat("A", 81)), "SKU acima de 80 caracteres deve ser recusado.");
verificar(RegrasCatalogoProdutos::codigoValido("RAÇÃO 25KG"), "SKU válido foi recusado.");
verificar(substr_count($produtosApi, "RegrasCatalogoProdutos::codigoValido(\$code)") === 2, "Cadastro e edição de produto devem validar o SKU.");

// 5) Exclusão com romaneio ativo: recusada no PC e no Central.
$pc = novoBanco();
$pc->exec("INSERT INTO produtos (id, company_id, code, name) VALUES (1, 1, 'P1', 'Produto')");
$pc->exec("INSERT INTO romaneios VALUES (1, 1, 'AGUARDANDO'), (2, 1, 'FINALIZADO')");
$pc->exec("INSERT INTO romaneio_itens VALUES (1, 1, 1, 1)");
verificar(RegrasCatalogoProdutos::possuiRomaneioAtivo($pc, 1, 1), "Romaneio aguardando deve bloquear a exclusão.");
$pc->exec("UPDATE romaneio_itens SET romaneio_id = 2");
verificar(!RegrasCatalogoProdutos::possuiRomaneioAtivo($pc, 1, 1), "Romaneio finalizado não bloqueia a exclusão.");
$pc->exec("INSERT INTO carregamentos VALUES (1, 1, 2, 'CARREGANDO')");
verificar(RegrasCatalogoProdutos::possuiRomaneioAtivo($pc, 1, 1), "Carregamento ativo deve bloquear a exclusão.");
$checagem = strpos($produtosApi, "RegrasCatalogoProdutos::possuiRomaneioAtivo(");
$apagaItens = strpos($produtosApi, '"DELETE FROM romaneio_itens WHERE product_id = :id"');
verificar($checagem !== false && $apagaItens !== false && $checagem < $apagaItens, "Exclusão pela API deve conferir romaneio ativo antes de apagar itens.");
verificar(str_contains($produtosApi, '$productBeforeDelete["central_romaneio_ativo"]'), "PC deve recusar a exclusão de produto em romaneio ativo de outra Dala.");
verificar(str_contains($instantaneoApi, '"em_romaneio_ativo"'), "Instantâneo deve informar produto em romaneio ativo.");
// O instantâneo grava a marca do Central só quando muda; Central antigo não a envia.
$snapshot = new RepositorioProdutosRemotos($pc, new RepositorioFilaSincronizacao($pc));
$snapshot->sincronizar(1, [["id" => 50, "code" => "P1", "name" => "Produto", "active" => true, "barcodes" => [], "em_romaneio_ativo" => true]]);
verificar((int) $pc->query("SELECT central_romaneio_ativo FROM produtos WHERE id = 1")->fetchColumn() === 1, "Marca de romaneio ativo no Central não foi gravada.");
$snapshot->sincronizar(1, [["id" => 50, "code" => "P1", "name" => "Produto", "active" => true, "barcodes" => []]]);
verificar((int) $pc->query("SELECT central_romaneio_ativo FROM produtos WHERE id = 1")->fetchColumn() === 1, "Central antigo (sem o campo) não pode limpar a marca.");
$snapshot->sincronizar(1, [["id" => 50, "code" => "P1", "name" => "Produto", "active" => true, "barcodes" => [], "em_romaneio_ativo" => false]]);
verificar((int) $pc->query("SELECT central_romaneio_ativo FROM produtos WHERE id = 1")->fetchColumn() === 0, "Marca de romaneio ativo não foi limpa.");

echo "ok\n";
