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
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioMapeamentosSincronizacao.php";

use App\Persistencia\RegrasCatalogoProdutos;
use App\Persistencia\RepositorioFilaSincronizacao;
use App\Persistencia\RepositorioMapeamentosSincronizacao;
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

final class RespostaApiProdutos extends RuntimeException
{
    /** @param array<string,mixed> $body */
    public function __construct(public readonly int $status, public readonly array $body)
    {
        parent::__construct("HTTP {$status}");
    }
}

// Executa servidor/api/produtos/produtos.php de verdade (sem o bootstrap),
// com sessão, CSRF, JSON e fila de eventos substituídos por dublês.
$GLOBALS["apiProdutosPdo"] = null;
$GLOBALS["apiProdutosPayload"] = [];
$GLOBALS["apiProdutosEventos"] = [];
function exigir_sessao_usuario(): array
{
    return ["id" => 3, "company_id" => 1, "role" => "SUPERVISOR"];
}
function obter_conexao_banco(): PDO
{
    return $GLOBALS["apiProdutosPdo"];
}
function require_csrf(): void
{
}
function request_json(): array
{
    return $GLOBALS["apiProdutosPayload"];
}
function json_response(array $body, int $status = 200): never
{
    throw new RespostaApiProdutos($status, $body);
}
function responder_json(array $body, int $status = 200): never
{
    throw new RespostaApiProdutos($status, $body);
}
function record_operational_event(PDO $pdo, array $user, string $action, string $type, int $id, array $payload = []): void
{
    $GLOBALS["apiProdutosEventos"][] = ["action" => $action, "id" => $id, "data" => $payload];
}
/** @return array{status:int,body:array<string,mixed>} */
function chamarApiProdutos(PDO $pdo, string $method, array $payload = [], array $query = []): array
{
    static $codigo = null;
    if ($codigo === null) {
        $dir = realpath(__DIR__ . "/../servidor/api/produtos");
        $fonte = (string) file_get_contents($dir . "/produtos.php");
        $fonte = str_replace('require_once __DIR__ . "/../../configuracao/bootstrap.php";', "", $fonte);
        $fonte = str_replace("__DIR__", var_export($dir, true), $fonte);
        $codigo = preg_replace('/^<\?php\s*/', "", $fonte);
    }
    $GLOBALS["apiProdutosPdo"] = $pdo;
    $GLOBALS["apiProdutosPayload"] = $payload;
    $_SERVER["REQUEST_METHOD"] = $method;
    $_GET = $query;
    try {
        eval($codigo);
    } catch (RespostaApiProdutos $resposta) {
        return ["status" => $resposta->status, "body" => $resposta->body];
    }
    throw new LogicException("produtos.php terminou sem resposta.");
}

$produtosApi = (string) file_get_contents(__DIR__ . "/../servidor/api/produtos/produtos.php");
$instantaneoApi = (string) file_get_contents(__DIR__ . "/../servidor/api/sincronizacao/sincronizacao_instalacao.php");
$codigosDe = static fn (PDO $db, int $id): array => $db->query("SELECT barcode FROM codigos_produtos WHERE product_id = {$id} ORDER BY barcode")->fetchAll(PDO::FETCH_COLUMN);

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
// O SKU que o produto 13 recebeu ao ceder o dele continua aceito pela edição
// (produtos.php) e pelo Central; antes era "MIN10~id".
$skuLiberado = (string) $pc->query("SELECT code FROM produtos WHERE remote_product_id = 13")->fetchColumn();
verificar(RegrasCatalogoProdutos::codigoValido($skuLiberado), "SKU liberado {$skuLiberado} seria recusado ao editar ou reativar o produto.");
verificar(strlen(RegrasCatalogoProdutos::liberarCodigo(str_repeat("A", 80), 123456)) <= 80, "SKU liberado passou de 80 caracteres.");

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
$editado = $eventos->salvar(1, ["central_product_id" => $x, "code" => "RAC25", "name" => "Ração", "barcode" => "789222", "previous_barcode" => "789111"]);
verificar($editado === $x, "Edição de SKU no PC criou outro produto no Central.");
verificar((int) $central->query("SELECT COUNT(*) FROM produtos")->fetchColumn() === 2, "Edição de SKU duplicou o catálogo do Central.");
verificar($central->query("SELECT code FROM produtos WHERE id = {$x}")->fetchColumn() === "RAC25", "SKU novo não chegou ao Central.");
verificar($codigosDe($central, $x) === ["789222"], "Código de barras antigo continuou no Central: " . implode(",", $codigosDe($central, $x)));
// Produto ainda sem vínculo no PC: o SKU anterior identifica o produto.
$porSkuAnterior = $eventos->salvar(1, ["previous_code" => "RAC25", "code" => "RAC-26", "name" => "Ração", "barcode" => "789222"]);
verificar($porSkuAnterior === $x && (int) $central->query("SELECT COUNT(*) FROM produtos")->fetchColumn() === 2, "SKU anterior não identificou o produto.");
// Troca de código de barras de produto sem vínculo (caminho pelo código).
$semVinculo = $eventos->salvar(1, ["code" => "SEMV", "name" => "Sem vínculo", "barcode" => "789500"]);
$eventos->salvar(1, ["code" => "SEMV", "name" => "Sem vínculo", "barcode" => "789501", "previous_barcode" => "789500"]);
verificar($codigosDe($central, $semVinculo) === ["789501"], "Troca de código de barras de produto sem vínculo não removeu o antigo.");
// Produto que não tinha código de barras no Central recebe o primeiro.
$central->exec("DELETE FROM codigos_produtos WHERE product_id = {$semVinculo}");
$eventos->salvar(1, ["code" => "SEMV", "name" => "Sem vínculo", "barcode" => "789502", "previous_barcode" => ""]);
verificar($codigosDe($central, $semVinculo) === ["789502"], "Primeiro código de barras do produto não chegou ao Central.");

// Lista do PC desatualizada: edição só de nome não apaga nem reverte códigos
// trocados por outra Dala ou incluídos pelo admin no Central.
$central->exec("INSERT INTO codigos_produtos (company_id, product_id, barcode) VALUES (1, {$x}, '789230')");
$eventos->salvar(1, ["central_product_id" => $x, "code" => "RAC-26", "name" => "Ração Premium", "barcode" => "789111"]);
verificar($codigosDe($central, $x) === ["789222", "789230"], "Edição só de nome com lista desatualizada mexeu nos códigos: " . implode(",", $codigosDe($central, $x)));
verificar($central->query("SELECT name FROM produtos WHERE id = {$x}")->fetchColumn() === "Ração Premium", "Nome editado no PC não chegou ao Central.");
verificar($eventos->consumirAvisos() === [], "Edição sem conflito não deve gerar aviso.");

// Conflitos que só o Central enxerga: o evento é aceito (não fica preso em
// ERRO no PC), o valor em conflito não muda de dono e há aviso.
$aceito = $eventos->salvar(1, ["central_product_id" => $x, "code" => "OUTRO", "name" => "Ração Plus", "category" => "Bovinos", "barcode" => "789222"]);
verificar($aceito === $x, "Conflito de SKU deve aplicar o restante no mesmo produto.");
$linhaX = $central->query("SELECT code, name, category FROM produtos WHERE id = {$x}")->fetch();
verificar($linhaX["code"] === "RAC-26" && $linhaX["name"] === "Ração Plus" && $linhaX["category"] === "Bovinos", "Conflito de SKU deve manter o SKU e aplicar nome e categoria.");
$avisos = $eventos->consumirAvisos();
verificar(count($avisos) === 1 && str_contains($avisos[0], "OUTRO"), "Conflito de SKU deve gerar aviso citando o SKU.");
// Pelo SKU anterior (produto ainda sem vínculo no PC) também.
verificar($eventos->salvar(1, ["previous_code" => "RAC-26", "code" => "OUTRO", "name" => "Ração Plus"]) === $x, "Conflito de SKU pelo SKU anterior deve ser aceito.");
verificar(count($eventos->consumirAvisos()) === 1, "Conflito de SKU pelo SKU anterior deve gerar aviso.");
$eventos->salvar(1, ["central_product_id" => $x, "code" => "RAC-26", "name" => "Ração Plus", "barcode" => "789999", "previous_barcode" => "789222"]);
verificar((int) $central->query("SELECT product_id FROM codigos_produtos WHERE barcode = '789999'")->fetchColumn() === $outro, "Código de barras mudou de dono.");
verificar($codigosDe($central, $x) === ["789222", "789230"], "Conflito de código de barras não pode remover o código anterior.");
$avisos = $eventos->consumirAvisos();
verificar(count($avisos) === 1 && str_contains($avisos[0], "789999"), "Conflito de código de barras deve gerar aviso citando o código.");
// Depois do aviso, o instantâneo devolve ao PC o SKU e o código de barras
// que ficaram no Central (X), e o produto da outra Dala (Y) entra inteiro.
$pcA = novoBanco();
$pcA->exec("INSERT INTO produtos (id, company_id, remote_product_id, code, name) VALUES (1, 1, 100, 'RAC30', 'Ração X')");
$pcA->exec("INSERT INTO codigos_produtos (company_id, product_id, barcode) VALUES (1, 1, '789999')");
(new RepositorioProdutosRemotos($pcA, new RepositorioFilaSincronizacao($pcA)))->sincronizar(1, [
    ["id" => 200, "code" => "RAC30", "name" => "Ração Y", "active" => true, "barcodes" => ["789999"]],
    ["id" => 100, "code" => "RAC10", "name" => "Ração X", "active" => true, "barcodes" => ["789111"]],
]);
verificar($pcA->query("SELECT code FROM produtos WHERE remote_product_id = 100")->fetchColumn() === "RAC10", "SKU recusado no Central não voltou ao PC.");
verificar($pcA->query("SELECT code FROM produtos WHERE remote_product_id = 200")->fetchColumn() === "RAC30", "Produto da outra Dala não entrou no PC.");
verificar($codigosDe($pcA, 1) === ["789111"], "Código de barras recusado no Central não voltou ao PC.");
verificar((int) $pcA->query("SELECT COUNT(*) FROM produtos")->fetchColumn() === 2, "Conflito duplicou produto no PC.");

// PC antigo (sem os campos novos) continua aceito pelo código.
verificar($eventos->salvar(1, ["code" => "RAC-26", "name" => "Ração antiga", "barcode" => "789777"]) === $x, "Evento de PC antigo deixou de ser aceito.");

// Endpoint de eventos: conflito vira aviso (logs da empresa) e o produto
// local é vinculado ao do Central pelo mapeamento.
$eventosApi = (string) file_get_contents(__DIR__ . "/../servidor/api/sincronizacao/sincronizacao_eventos.php");
verificar(str_contains($eventosApi, '$productEventsRepository->consumirAvisos()') && str_contains($eventosApi, "'sincronizacao.produtos.conflito'"), "Aviso de conflito de produto deve ir para os logs do Central.");
verificar(str_contains($eventosApi, '"local" => ["product_id" =>'), "Central deve devolver o vínculo do produto ao PC.");
$pc = novoBanco();
$pc->exec("INSERT INTO produtos (id, company_id, code, name) VALUES (7, 1, 'LOCAL7', 'Local'), (8, 1, 'LOCAL8', 'Outro local')");
$mapeamentos = new RepositorioMapeamentosSincronizacao($pc);
$mapeamentos->aplicar([["event_uuid" => "aaaaaaaa-bbbb-cccc", "company_id" => 1], ["event_uuid" => "aaaaaaaa-bbbb-dddd", "company_id" => 1]], ["data" => ["mappings" => [
    ["event_uuid" => "aaaaaaaa-bbbb-cccc", "local" => ["product_id" => 7], "remote" => ["product_id" => 900]],
    // Outro produto local já tem esse id do Central: não derruba o lote.
    ["event_uuid" => "aaaaaaaa-bbbb-dddd", "local" => ["product_id" => 8], "remote" => ["product_id" => 900]],
]]]);
verificar((int) $pc->query("SELECT remote_product_id FROM produtos WHERE id = 7")->fetchColumn() === 900, "Produto local não foi vinculado ao do Central.");
verificar($pc->query("SELECT remote_product_id FROM produtos WHERE id = 8")->fetchColumn() === null, "Vínculo repetido não pode ir para outro produto.");

// O PC envia o id do Central, o SKU e o código de barras anteriores, e não
// a lista inteira de códigos (que pode estar desatualizada).
$pc = novoBanco();
$pc->exec("INSERT INTO produtos (id, company_id, remote_product_id, code, name, active) VALUES (5, 1, 77, 'RAC25', 'Ração', 1)");
$pc->exec("INSERT INTO codigos_produtos (company_id, product_id, barcode) VALUES (1, 5, '789222'), (1, 5, '789223')");
$payloadRepo = new RepositorioPayloadSincronizacao($pc);
$payload = $payloadRepo->prepararEvento([
    "company_id" => 1,
    "aggregate_id" => 5,
    "payload" => json_encode(["action" => "PRODUTO_ATUALIZADO", "data" => ["name" => "Ração", "previous_code" => "RAC-25", "previous_barcode" => "789111"]]),
]);
verificar($payload["data"]["central_product_id"] === 77, "Evento do PC deve levar o id do produto no Central.");
verificar(!array_key_exists("barcodes", $payload["data"]), "Evento do PC não deve mandar a lista inteira de códigos.");
verificar($payload["data"]["barcode"] === "789222" && $payload["data"]["previous_barcode"] === "789111", "Evento do PC deve levar o código atual e o anterior.");
verificar($payload["data"]["previous_code"] === "RAC-25", "Evento do PC deve manter o SKU anterior.");
// Produto gravado antes da validação com SKU recusado pelo Central: o evento
// segue com SKU aceito (o mesmo a cada reenvio) e não fica preso em ERRO.
$pc->exec("INSERT INTO produtos (id, company_id, code, name, active) VALUES (6, 1, 'RAÇÃO (25KG)+', 'Ração', 1)");
$cadastro = ["company_id" => 1, "aggregate_id" => 6, "payload" => json_encode(["action" => "PRODUTO_CADASTRADO", "data" => ["code" => "RAÇÃO (25KG)+"]])];
$codigoCorrigido = $payloadRepo->prepararEvento($cadastro)["data"]["code"];
verificar(RegrasCatalogoProdutos::codigoValido($codigoCorrigido), "SKU corrigido {$codigoCorrigido} ainda seria recusado pelo Central.");
verificar($payloadRepo->prepararEvento($cadastro)["data"]["code"] === $codigoCorrigido, "SKU corrigido deve ser o mesmo a cada reenvio.");
$centralCorrigido = novoBanco();
verificar((new RepositorioProdutosEventos($centralCorrigido))->salvar(1, $payloadRepo->prepararEvento($cadastro)["data"]) > 0, "Central deve aceitar o produto com SKU corrigido.");
verificar(RegrasCatalogoProdutos::codigoValido(RegrasCatalogoProdutos::corrigirCodigo("\xC3(", 9)), "SKU com bytes inválidos também deve ser corrigido.");

// 4) SKU fora do formato do Central é recusado na origem (PC e Central).
verificar(!RegrasCatalogoProdutos::codigoValido("RAÇÃO (25KG)"), "SKU com parênteses deve ser recusado.");
verificar(!RegrasCatalogoProdutos::codigoValido("SAL+MIN"), "SKU com + deve ser recusado.");
verificar(!RegrasCatalogoProdutos::codigoValido(str_repeat("A", 81)), "SKU acima de 80 caracteres deve ser recusado.");
verificar(RegrasCatalogoProdutos::codigoValido("RAÇÃO 25KG"), "SKU válido foi recusado.");
$api = novoBanco();
$r = chamarApiProdutos($api, "POST", ["name" => "Ração", "barcode" => "789100", "code" => "SAL+MIN"]);
verificar($r["status"] === 422 && $r["body"]["error"] === RegrasCatalogoProdutos::ERRO_CODIGO_INVALIDO, "Cadastro com SKU inválido deve ser recusado com o motivo.");
verificar((int) $api->query("SELECT COUNT(*) FROM produtos")->fetchColumn() === 0, "Cadastro recusado não pode gravar o produto.");
$r = chamarApiProdutos($api, "POST", ["name" => "Ração", "barcode" => "789100"]);
verificar($r["status"] === 201 && RegrasCatalogoProdutos::codigoValido($r["body"]["data"]["code"]) && str_starts_with($r["body"]["data"]["code"], "SKU-"), "Cadastro sem SKU deve gerar SKU automático global.");
$pid = (int) $r["body"]["data"]["id"];
$r = chamarApiProdutos($api, "PUT", ["id" => $pid, "name" => "Ração", "code" => "RAÇÃO (25KG)", "barcode" => "789100"]);
verificar($r["status"] === 422, "Edição com SKU inválido deve ser recusada.");
// Edição de SKU e de código de barras: o evento leva os valores anteriores.
$GLOBALS["apiProdutosEventos"] = [];
$skuAntes = (string) $api->query("SELECT code FROM produtos WHERE id = {$pid}")->fetchColumn();
$r = chamarApiProdutos($api, "PUT", ["id" => $pid, "name" => "Ração", "code" => "RAC25", "barcode" => "789101"]);
verificar($r["status"] === 200, "Edição válida foi recusada.");
$evento = $GLOBALS["apiProdutosEventos"][0]["data"] ?? [];
verificar(($evento["previous_code"] ?? null) === $skuAntes && ($evento["previous_barcode"] ?? null) === "789100", "Edição deve registrar o SKU e o código de barras anteriores.");
verificar($codigosDe($api, $pid) === ["789101"], "Edição deve trocar o código de barras no PC.");
// Edição só de nome: o evento não pede troca de códigos ao Central.
$GLOBALS["apiProdutosEventos"] = [];
chamarApiProdutos($api, "PUT", ["id" => $pid, "name" => "Ração Premium", "code" => "RAC25", "barcode" => "789101"]);
$evento = $GLOBALS["apiProdutosEventos"][0]["data"] ?? [];
verificar(!array_key_exists("previous_barcode", $evento) && !array_key_exists("previous_code", $evento), "Edição só de nome não pode pedir troca de SKU ou de código de barras.");
// Produto com SKU liberado pelo instantâneo pode ser reativado e salvo.
$api->exec("UPDATE produtos SET code = '" . RegrasCatalogoProdutos::liberarCodigo("RAC25", $pid) . "', active = 0 WHERE id = {$pid}");
$skuLiberado = (string) $api->query("SELECT code FROM produtos WHERE id = {$pid}")->fetchColumn();
$r = chamarApiProdutos($api, "PUT", ["id" => $pid, "name" => "Ração Premium", "code" => $skuLiberado, "barcode" => "789101", "active" => 1]);
verificar($r["status"] === 200 && (int) $api->query("SELECT active FROM produtos WHERE id = {$pid}")->fetchColumn() === 1, "Produto com SKU liberado não pôde ser reativado.");

// 5) Exclusão com romaneio ativo: recusada no PC e no Central.
$pc = novoBanco();
$pc->exec("INSERT INTO produtos (id, company_id, code, name) VALUES (1, 1, 'P1', 'Produto')");
$pc->exec("INSERT INTO romaneios VALUES (1, 1, 'AGUARDANDO'), (2, 1, 'FINALIZADO')");
$pc->exec("INSERT INTO romaneio_itens VALUES (1, 1, 1, 1)");
verificar(RegrasCatalogoProdutos::possuiRomaneioAtivo($pc, 1, 1), "Romaneio aguardando deve bloquear a exclusão.");
$r = chamarApiProdutos($pc, "DELETE", [], ["id" => "1"]);
verificar($r["status"] === 409 && $r["body"]["error"] === RegrasCatalogoProdutos::ERRO_ROMANEIO_ATIVO, "Exclusão pela API com romaneio ativo deve ser recusada.");
verificar((int) $pc->query("SELECT COUNT(*) FROM romaneio_itens")->fetchColumn() === 1 && (int) $pc->query("SELECT COUNT(*) FROM produtos")->fetchColumn() === 1, "Exclusão recusada não pode apagar o produto nem o item do romaneio.");
$pc->exec("UPDATE romaneio_itens SET romaneio_id = 2");
verificar(!RegrasCatalogoProdutos::possuiRomaneioAtivo($pc, 1, 1), "Romaneio finalizado não bloqueia a exclusão.");
$pc->exec("INSERT INTO carregamentos VALUES (1, 1, 2, 'CARREGANDO')");
verificar(RegrasCatalogoProdutos::possuiRomaneioAtivo($pc, 1, 1), "Carregamento ativo deve bloquear a exclusão.");
verificar(chamarApiProdutos($pc, "DELETE", [], ["id" => "1"])["status"] === 409, "Exclusão pela API com carregamento ativo deve ser recusada.");
$pc->exec("DELETE FROM carregamentos");
// Romaneio ativo de outra Dala (marca vinda do instantâneo do Central).
$pc->exec("UPDATE produtos SET central_romaneio_ativo = 1 WHERE id = 1");
verificar(chamarApiProdutos($pc, "DELETE", [], ["id" => "1"])["status"] === 409, "PC deve recusar a exclusão de produto em romaneio ativo de outra Dala.");
$pc->exec("UPDATE produtos SET central_romaneio_ativo = 0 WHERE id = 1");
$r = chamarApiProdutos($pc, "DELETE", [], ["id" => "1"]);
verificar($r["status"] === 200 && (int) $pc->query("SELECT COUNT(*) FROM produtos")->fetchColumn() === 0, "Produto sem romaneio ativo deve ser excluído.");
$pc->exec("INSERT INTO produtos (id, company_id, code, name) VALUES (1, 1, 'P1', 'Produto')");
// Central: o evento do PC não exclui produto em romaneio ativo, mas também
// não derruba o lote (a marca do PC pode estar velha): avisa e segue.
$pc->exec("INSERT INTO romaneios VALUES (3, 1, 'EM_CARREGAMENTO')");
$pc->exec("INSERT INTO romaneio_itens VALUES (2, 1, 3, 1)");
$eventosProduto = new RepositorioProdutosEventos($pc);
verificar($eventosProduto->excluir(1, ["code" => "P1"], 1) === 1
    && (int) $pc->query("SELECT COUNT(*) FROM produtos WHERE id = 1")->fetchColumn() === 1,
    "Central não exclui produto em romaneio ativo e não lança exceção no lote do PC.");
$avisosExclusao = $eventosProduto->consumirAvisos();
verificar(count($avisosExclusao) === 1 && str_contains($avisosExclusao[0], "romaneio ativo"), "A exclusão recusada vira aviso.");
$pc->exec("DELETE FROM romaneio_itens WHERE id = 2");
$pc->exec("DELETE FROM romaneios WHERE id = 3");

// Instantâneo: produtos em romaneio não encerrado ou com carregamento ativo,
// por UNION (sem OR sobre o histórico inteiro de romaneios).
verificar(str_contains($instantaneoApi, '"em_romaneio_ativo"'), "Instantâneo deve informar produto em romaneio ativo.");
verificar(preg_match('/\$activeManifestProductsStatement = \$pdo->prepare\(\s*"(.*?)",\s*\);/s', $instantaneoApi, $consulta) === 1, "Consulta de romaneio ativo do instantâneo não encontrada.");
verificar(str_contains($consulta[1], "UNION") && !preg_match('/\bOR\b/', $consulta[1]), "Consulta do instantâneo não pode usar OR sobre todo o histórico.");
$db = novoBanco();
$db->exec("INSERT INTO romaneios VALUES (1, 1, 'AGUARDANDO'), (2, 1, 'FINALIZADO'), (3, 1, 'FINALIZADO'), (4, 2, 'AGUARDANDO')");
$db->exec("INSERT INTO romaneio_itens VALUES (1, 1, 1, 10), (2, 1, 2, 20), (3, 1, 3, 30), (4, 1, 1, 10), (5, 2, 4, 40)");
$db->exec("INSERT INTO carregamentos VALUES (1, 1, 2, 'PAUSADO'), (2, 1, 3, 'FINALIZADO')");
$stmt = $db->prepare($consulta[1]);
$stmt->execute(["company_id_romaneio" => 1, "company_id_carregamento" => 1]);
$ativos = array_map("intval", $stmt->fetchAll(PDO::FETCH_COLUMN));
sort($ativos);
verificar($ativos === [10, 20], "Produtos em romaneio ativo do instantâneo errados: " . implode(",", $ativos));

// Migration 092 reexecutável depois de uma execução interrompida.
$migration = (string) file_get_contents(__DIR__ . "/../banco-de-dados/migrations/092_produto_em_romaneio_ativo_central.sql");
$drop = strpos($migration, "DROP PROCEDURE IF EXISTS trace_produto_em_romaneio_ativo_central;");
verificar($drop !== false && $drop < strpos($migration, "CREATE PROCEDURE"), "Migration 092 deve remover o procedimento antes de criá-lo.");

// O instantâneo grava a marca do Central só quando muda; Central antigo não a envia.
$snapshot = new RepositorioProdutosRemotos($pc, new RepositorioFilaSincronizacao($pc));
$snapshot->sincronizar(1, [["id" => 50, "code" => "P1", "name" => "Produto", "active" => true, "barcodes" => [], "em_romaneio_ativo" => true]]);
verificar((int) $pc->query("SELECT central_romaneio_ativo FROM produtos WHERE id = 1")->fetchColumn() === 1, "Marca de romaneio ativo no Central não foi gravada.");
$snapshot->sincronizar(1, [["id" => 50, "code" => "P1", "name" => "Produto", "active" => true, "barcodes" => []]]);
verificar((int) $pc->query("SELECT central_romaneio_ativo FROM produtos WHERE id = 1")->fetchColumn() === 1, "Central antigo (sem o campo) não pode limpar a marca.");
$snapshot->sincronizar(1, [["id" => 50, "code" => "P1", "name" => "Produto", "active" => true, "barcodes" => [], "em_romaneio_ativo" => false]]);
verificar((int) $pc->query("SELECT central_romaneio_ativo FROM produtos WHERE id = 1")->fetchColumn() === 0, "Marca de romaneio ativo não foi limpa.");

echo "ok\n";
