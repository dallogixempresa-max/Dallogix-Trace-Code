<?php
declare(strict_types=1);

// Gestão de romaneios no central com 2 ou mais PCs (uma Dala por PC):
// 1) o admin cria/importa sem escolher PC (fica sem PC fixo) ou escolhendo um;
// 2) preparar numa Dala de outro PC reatribui só com confirmação explícita;
// 3) evento do PC antigo não sobrescreve romaneio reatribuído nem deixa o mesmo
//    caminhão ativo em duas Dalas;
// 4) evento atrasado não reabre carregamento encerrado/cancelado no central;
// 5) lista mostra Dala/PC de destino e origem e filtra por PC.

require_once __DIR__ . "/../servidor/src/Aplicacao/ResolvedorInstalacaoDestinatariaRomaneio.php";
require_once __DIR__ . "/../servidor/src/Aplicacao/ReatribuicaoDestinoRomaneio.php";
require_once __DIR__ . "/../servidor/src/Aplicacao/ServicoPreparacaoCarregamentoSincronizado.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioCarregamentosEventos.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioDalasEventos.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioRomaneiosEventos.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioItensRomaneioSincronizacao.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioProdutosEventos.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioRomaneiosLista.php";

use App\Aplicacao\ReatribuicaoDestinoRomaneio;
use App\Aplicacao\ResolvedorInstalacaoDestinatariaRomaneio;
use App\Aplicacao\ServicoPreparacaoCarregamentoSincronizado;
use App\Persistencia\RepositorioCarregamentosEventos;
use App\Persistencia\RepositorioDalasEventos;
use App\Persistencia\RepositorioItensRomaneioSincronizacao;
use App\Persistencia\RepositorioProdutosEventos;
use App\Persistencia\RepositorioRomaneiosEventos;
use App\Persistencia\RepositorioRomaneiosLista;

if (!function_exists("placa_caminhao_valida")) {
    function placa_caminhao_valida(string $placa): bool
    {
        return preg_match('/^[A-Z]{3}[0-9][A-Z0-9][0-9]{2}$/', $placa) === 1;
    }
}

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO("sqlite::memory:", null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$fn = method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
@$pdo->{$fn}('NOW', static fn($p = null): string => gmdate('Y-m-d H:i:s'));
@$pdo->{$fn}('GREATEST', static fn(...$v) => max($v));
$pdo->exec("CREATE TABLE instalacoes_industriais (id INTEGER PRIMARY KEY, company_id INTEGER, name TEXT, equipment_id INTEGER, created_by INTEGER, archived_at TEXT, access_blocked_at TEXT)");
$pdo->exec("CREATE TABLE equipamentos (id INTEGER PRIMARY KEY, company_id INTEGER, name TEXT, equipment_code TEXT)");
$pdo->exec("CREATE TABLE romaneios (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, number TEXT, scheduled_date TEXT, status TEXT, expedidor TEXT,
    assigned_installation_id INTEGER, assigned_installation_company_id INTEGER, remote_installation_id INTEGER, remote_romaneio_id INTEGER)");
$pdo->exec("CREATE TABLE romaneio_caminhoes (id INTEGER PRIMARY KEY AUTOINCREMENT, romaneio_id INTEGER, remote_truck_id INTEGER, plate TEXT, driver_name TEXT)");
$pdo->exec("CREATE TABLE romaneio_itens (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, romaneio_id INTEGER, truck_id INTEGER, product_id INTEGER, planned_quantity INTEGER)");
$pdo->exec("CREATE TABLE carregamentos (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, remote_installation_id INTEGER, remote_carregamento_id INTEGER,
    equipment_id INTEGER, romaneio_id INTEGER, truck_id INTEGER, state TEXT, started_at TEXT, finished_at TEXT, finish_justification TEXT)");
$pdo->exec("CREATE TABLE leituras (id INTEGER PRIMARY KEY, carregamento_id INTEGER, result TEXT, conta_na_meta INTEGER, product_id INTEGER)");
$pdo->exec("CREATE TABLE retornos (id INTEGER PRIMARY KEY, carregamento_id INTEGER, leitura_id INTEGER, quantity INTEGER)");
$pdo->exec("CREATE TABLE ocorrencias (id INTEGER PRIMARY KEY, carregamento_id INTEGER)");
$pdo->exec("INSERT INTO equipamentos VALUES (11, 7, 'Dala A', 'DALA-A'), (12, 7, 'Dala B', 'DALA-B')");
// Os PCs são criados pelo Master (created_by = 1); o admin da empresa é o usuário 50.
$pdo->exec("INSERT INTO instalacoes_industriais VALUES (1, 7, 'PC A', 11, 1, NULL, NULL), (2, 7, 'PC B', 12, 1, NULL, NULL), (3, 7, 'PC arquivado', NULL, 1, '2026-11-01', NULL)");

// ---------------------------------------------------------------------------
// 1) Resolvedor: com 2 PCs e nenhum escolhido o romaneio fica sem PC fixo.
verificar(ResolvedorInstalacaoDestinatariaRomaneio::resolver($pdo, 7, 50) === null, "Sem escolha e com 2 PCs: sem PC fixo, sem erro 422.");
verificar(ResolvedorInstalacaoDestinatariaRomaneio::resolver($pdo, 7, 50, "") === null, "installation_id vazio (seletor em branco) também é sem PC fixo.");
verificar(ResolvedorInstalacaoDestinatariaRomaneio::resolver($pdo, 7, 50, "2") === 2, "PC escolhido no seletor é o destino.");
$recusado = false;
try {
    ResolvedorInstalacaoDestinatariaRomaneio::resolver($pdo, 7, 50, 3);
} catch (DomainException) {
    $recusado = true;
}
verificar($recusado, "PC arquivado não pode ser destino.");
$pdo->exec("UPDATE instalacoes_industriais SET archived_at = '2026-11-01' WHERE id = 2");
verificar(ResolvedorInstalacaoDestinatariaRomaneio::resolver($pdo, 7, 50) === 1, "Com um único PC ativo o destino continua automático.");
$pdo->exec("UPDATE instalacoes_industriais SET archived_at = NULL WHERE id = 2");

// ---------------------------------------------------------------------------
// 2) Preparar no central numa Dala de outro PC.
$romaneio = static function (string $number, ?int $assigned, ?int $origin, string $status = "AGUARDANDO") use ($pdo): int {
    $pdo->prepare("INSERT INTO romaneios (company_id, number, scheduled_date, status, assigned_installation_id, assigned_installation_company_id, remote_installation_id)
                   VALUES (7, :n, '2026-12-05', :s, :a, :ac, :o)")
        ->execute(["n" => $number, "s" => $status, "a" => $assigned, "ac" => $assigned === null ? null : 7, "o" => $origin]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO romaneio_caminhoes (romaneio_id, plate) VALUES (:id, 'ABC1D23')")->execute(["id" => $id]);
    return $id;
};
$rA = $romaneio("R-A", 1, null);
$plan = ReatribuicaoDestinoRomaneio::paraPreparacao($pdo, 7, $rA, 12, false);
verificar($plan["action"] === "confirm" && $plan["from"] === 1 && $plan["to"] === 2 && $plan["to_name"] === "PC B", "Romaneio do PC A preparado na Dala B pede confirmação explícita.");
$plan = ReatribuicaoDestinoRomaneio::paraPreparacao($pdo, 7, $rA, 12, true);
verificar($plan["action"] === "assign" && $plan["to"] === 2, "Confirmado, o romaneio é reatribuído ao PC B.");
ReatribuicaoDestinoRomaneio::atribuir($pdo, 7, $rA, $plan["to"]);
$row = $pdo->query("SELECT assigned_installation_id, assigned_installation_company_id FROM romaneios WHERE id = {$rA}")->fetch();
verificar((int) $row["assigned_installation_id"] === 2 && (int) $row["assigned_installation_company_id"] === 7, "Destino gravado no romaneio.");
verificar(ReatribuicaoDestinoRomaneio::paraPreparacao($pdo, 7, $rA, 12, false)["action"] === "none", "Mesmo PC: nada muda.");
$rSemPc = $romaneio("R-SEM-PC", null, null);
verificar(ReatribuicaoDestinoRomaneio::paraPreparacao($pdo, 7, $rSemPc, 11, false)["action"] === "assign", "Sem PC fixo: o destino é definido ao preparar, sem confirmação.");
$rOrigemA = $romaneio("R-ORIGEM-A", null, 1);
verificar(ReatribuicaoDestinoRomaneio::paraPreparacao($pdo, 7, $rOrigemA, 11, false)["action"] === "none", "Criado no PC A e preparado na Dala A: nada muda.");
verificar(ReatribuicaoDestinoRomaneio::paraPreparacao($pdo, 7, $rOrigemA, 12, false)["action"] === "confirm", "Criado no PC A e preparado na Dala B: confirmação.");
$rDivisao = $romaneio("R-DIVISAO", 1, null, "EM_ANDAMENTO");
$pdo->exec("INSERT INTO carregamentos (company_id, equipment_id, romaneio_id, truck_id, state) VALUES (7, 11, {$rDivisao}, 1, 'CARREGANDO')");
verificar(ReatribuicaoDestinoRomaneio::paraPreparacao($pdo, 7, $rDivisao, 12, false)["action"] === "none", "Divisão de carga (já há carregamento) não reatribui.");
// Quem tira o romaneio de um PC que já era o destino é a gestão; o operador
// (USUARIO) só define destino de romaneio sem PC fixo.
$transferir = ["action" => "confirm", "from" => 11, "to" => 12, "to_name" => "PC B"];
$transferirConfirmado = ["action" => "assign", "from" => 11, "to" => 12, "to_name" => "PC B"];
$definirSemPc = ["action" => "assign", "from" => null, "to" => 12, "to_name" => "PC B"];
verificar(!ReatribuicaoDestinoRomaneio::perfilPodeAplicar("USUARIO", $transferir), "USUARIO não recebe a confirmação de transferência.");
verificar(!ReatribuicaoDestinoRomaneio::perfilPodeAplicar("USUARIO", $transferirConfirmado), "USUARIO não transfere o romaneio mesmo reenviando com reassign_installation.");
verificar(ReatribuicaoDestinoRomaneio::perfilPodeAplicar("USUARIO", $definirSemPc), "USUARIO define o destino de romaneio sem PC fixo ao preparar.");
verificar(ReatribuicaoDestinoRomaneio::perfilPodeAplicar("USUARIO", ["action" => "none", "from" => 11, "to" => null, "to_name" => null]), "Sem mudança de destino o USUARIO prepara normalmente.");
foreach (["ADMIN_EMPRESA", "SUPERVISOR"] as $gestao) {
    verificar(ReatribuicaoDestinoRomaneio::perfilPodeAplicar($gestao, $transferir) && ReatribuicaoDestinoRomaneio::perfilPodeAplicar($gestao, $transferirConfirmado), "{$gestao} transfere o romaneio com confirmação.");
}
$endpoint = (string) file_get_contents(__DIR__ . "/../servidor/api/operacoes/carregamentos.php");
$guardaPerfil = strpos($endpoint, 'ReatribuicaoDestinoRomaneio::perfilPodeAplicar((string) $usuarioAtor["role"], $reassignment)');
$pedeConfirmacao = strpos($endpoint, 'if ($reassignment["action"] === "confirm")');
$gravaDestino = strpos($endpoint, 'if ($reassignment["action"] === "assign")');
verificar($guardaPerfil !== false && $pedeConfirmacao !== false && $gravaDestino !== false
    && $guardaPerfil < $pedeConfirmacao && $pedeConfirmacao < $gravaDestino
    && str_contains(substr($endpoint, $guardaPerfil, $pedeConfirmacao - $guardaPerfil), "403"), "A preparação recusa (403) a transferência por perfil operacional antes de pedir confirmação ou gravar o destino.");
verificar(str_contains($endpoint, '"code" => "REASSIGN_REQUIRED"') && str_contains($endpoint, 'ReatribuicaoDestinoRomaneio::paraPreparacao('), "A preparação no central usa a reatribuição explícita.");
$update = (string) file_get_contents(__DIR__ . "/../servidor/api/romaneios/romaneios.php");
verificar(str_contains($update, 'array_key_exists("installation_id", $payload) && !trace_e_instalacao_local()')
    && str_contains($update, 'ReatribuicaoDestinoRomaneio::atribuir($pdo, $companyId, (int) $romaneioId, $newDestination)'), "A edição do romaneio no central troca o destino antes do carregamento.");

// ---------------------------------------------------------------------------
// 3) Eventos do PC antigo (A) sobre romaneio reatribuído ao PC B.
$eventosA = new RepositorioRomaneiosEventos($pdo, 1);
$salvo = $eventosA->salvarRomaneio(7, 900, ["remote_romaneio_id" => $rA, "number" => "R-A-ALTERADO-NO-PC", "scheduled_date" => "2026-12-06", "status" => "AGUARDANDO"]);
verificar($salvo["id"] === $rA && $salvo["locked"] === true, "ROMANEIO_ATUALIZADO do PC antigo é reconhecido como cópia de romaneio reatribuído.");
verificar((string) $pdo->query("SELECT number FROM romaneios WHERE id = {$rA}")->fetchColumn() === "R-A", "A cópia antiga não sobrescreve o romaneio do central.");
$eventosB = new RepositorioRomaneiosEventos($pdo, 2);
verificar($eventosB->salvarRomaneio(7, 901, ["remote_romaneio_id" => $rA, "number" => "R-A", "scheduled_date" => "2026-12-05", "status" => "AGUARDANDO"])["locked"] === false, "O PC de destino atualiza normalmente.");
$sync = (string) file_get_contents(__DIR__ . "/../servidor/api/sincronizacao/sincronizacao_eventos.php");
verificar(str_contains($sync, 'if ($action === "ROMANEIO_CANCELADO" && empty($manifest["locked"]))'), "Cancelamento vindo do PC antigo não encerra a operação do novo PC.");

$carregamentos = new RepositorioCarregamentosEventos($pdo);
$servico = static fn (int $installationId) => new ServicoPreparacaoCarregamentoSincronizado(
    $carregamentos,
    new RepositorioDalasEventos($pdo),
    new RepositorioRomaneiosEventos($pdo, $installationId),
    new RepositorioItensRomaneioSincronizacao($pdo),
    new RepositorioProdutosEventos($pdo),
);
$truckA = (int) $pdo->query("SELECT id FROM romaneio_caminhoes WHERE romaneio_id = {$rA}")->fetchColumn();
// O PC B já carrega o romaneio/caminhão.
$pdo->exec("INSERT INTO carregamentos (company_id, equipment_id, romaneio_id, truck_id, state) VALUES (7, 12, {$rA}, {$truckA}, 'CARREGANDO')");
$ativoB = (int) $pdo->lastInsertId();
// Depois da reatribuição o admin corrige placa e motorista no central.
$pdo->exec("UPDATE romaneio_caminhoes SET plate = 'XYZ9Z99', driver_name = 'MOTORISTA DO CENTRAL' WHERE id = {$truckA}");
// O PC A, com a cópia antiga, inicia o mesmo caminhão e envia CARREGAMENTO_PREPARADO.
$dadosA = [
    "source_carregamento_id" => 77,
    "state" => "CARREGANDO",
    "romaneio" => ["remote_romaneio_id" => $rA, "source_romaneio_id" => 900, "number" => "R-A", "scheduled_date" => "2026-12-05", "status" => "EM_ANDAMENTO"],
    "truck" => ["remote_truck_id" => $truckA, "plate" => "ABC1D23"],
];
$resultado = $servico(1)->preparar(7, 1, 11, "DALA-A", 77, $dadosA);
verificar($resultado["conflict"] === true, "O mesmo caminhão ativo em outra Dala é conflito.");
verificar($resultado["ignored_reason"] === "CAMINHAO_JA_EM_CARREGAMENTO_EM_OUTRA_DALA", "Motivo do conflito vai para a auditoria do evento.");
$caminhaoCentral = $pdo->query("SELECT id, plate, driver_name FROM romaneio_caminhoes WHERE romaneio_id = {$rA}")->fetchAll();
verificar(count($caminhaoCentral) === 1 && $caminhaoCentral[0]["plate"] === "XYZ9Z99" && $caminhaoCentral[0]["driver_name"] === "MOTORISTA DO CENTRAL"
    && $resultado["truck_id"] === $truckA, "CARREGAMENTO_PREPARADO do PC antigo não desfaz placa/motorista do central nem duplica o caminhão.");
// Sem remote_truck_id e com a placa antiga: localiza o caminhão do romaneio, sem inserir outro.
$semIdRemoto = $servico(1)->preparar(7, 1, 11, "DALA-A", 78, [...$dadosA, "source_carregamento_id" => 78, "truck" => ["plate" => "ABC1D23"]]);
verificar($semIdRemoto["truck_id"] === $truckA
    && (int) $pdo->query("SELECT COUNT(*) FROM romaneio_caminhoes WHERE romaneio_id = {$rA}")->fetchColumn() === 1
    && (string) $pdo->query("SELECT plate FROM romaneio_caminhoes WHERE id = {$truckA}")->fetchColumn() === "XYZ9Z99", "Placa antiga do PC antigo não cria caminhão duplicado.");
$conflito = $pdo->query("SELECT state, finish_justification FROM carregamentos WHERE id = {$resultado['id']}")->fetch();
verificar($conflito["state"] === "FINALIZADO" && str_contains((string) $conflito["finish_justification"], "OUTRA DALA"), "O carregamento do PC A fica registrado, mas encerrado (sai do instantâneo do PC A).");
verificar((int) $pdo->query("SELECT COUNT(*) FROM carregamentos WHERE romaneio_id = {$rA} AND state <> 'FINALIZADO'")->fetchColumn() === 1, "Nunca dois carregamentos ativos para o mesmo romaneio/caminhão.");
// Reenvio do mesmo evento não reabre o carregamento recusado.
$servico(1)->preparar(7, 1, 11, "DALA-A", 77, $dadosA);
verificar((string) $pdo->query("SELECT state FROM carregamentos WHERE id = {$resultado['id']}")->fetchColumn() === "FINALIZADO", "Reenvio não reabre o carregamento recusado.");
verificar((string) $pdo->query("SELECT state FROM carregamentos WHERE id = {$ativoB}")->fetchColumn() === "CARREGANDO", "A operação da Dala B segue intacta.");

// PC A ficou offline: o romaneio foi reatribuído ao PC B, carregado e finalizado
// lá. A cópia antiga de A não abre uma segunda carga sobre ele.
foreach (["FINALIZADO", "CANCELADO"] as $statusEncerrado) {
    $rEncerrado = $romaneio("R-REATRIBUIDO-{$statusEncerrado}", 2, 1, $statusEncerrado);
    $truckEncerrado = (int) $pdo->query("SELECT id FROM romaneio_caminhoes WHERE romaneio_id = {$rEncerrado}")->fetchColumn();
    $pdo->exec("INSERT INTO carregamentos (company_id, equipment_id, romaneio_id, truck_id, state) VALUES (7, 12, {$rEncerrado}, {$truckEncerrado}, 'FINALIZADO')");
    $source = $statusEncerrado === "FINALIZADO" ? 90 : 91;
    $atrasado = $servico(1)->preparar(7, 1, 11, "DALA-A", $source, [
        "source_carregamento_id" => $source,
        "state" => "PREPARANDO",
        "romaneio" => ["remote_romaneio_id" => $rEncerrado, "source_romaneio_id" => 900 + $source, "number" => "R-COPIA", "scheduled_date" => "2026-12-05", "status" => "EM_ANDAMENTO"],
        "truck" => ["remote_truck_id" => $truckEncerrado, "plate" => "ABC1D23"],
    ]);
    verificar($atrasado["conflict"] === true && $atrasado["ignored_reason"] === "ROMANEIO_REATRIBUIDO_JA_ENCERRADO", "Romaneio reatribuído e {$statusEncerrado}: CARREGAMENTO_PREPARADO do PC antigo é recusado.");
    verificar((string) $pdo->query("SELECT state FROM carregamentos WHERE id = {$atrasado['id']}")->fetchColumn() === "FINALIZADO", "A carga recusada nasce encerrada ({$statusEncerrado}).");
    verificar((string) $pdo->query("SELECT status FROM romaneios WHERE id = {$rEncerrado}")->fetchColumn() === $statusEncerrado, "O romaneio continua {$statusEncerrado}.");
    verificar((int) $pdo->query("SELECT COUNT(*) FROM carregamentos WHERE romaneio_id = {$rEncerrado} AND state <> 'FINALIZADO'")->fetchColumn() === 0, "Nenhuma carga ativa sobre romaneio encerrado.");
}

// ---------------------------------------------------------------------------
// 4) Evento atrasado não reabre carregamento encerrado/cancelado no central.
$pdo->exec("UPDATE carregamentos SET state = 'FINALIZADO' WHERE id = {$ativoB}");
verificar($carregamentos->atualizarEstado(7, $ativoB, "PAUSADO") === false, "ESTADO_CARREGAMENTO_ALTERADO atrasado é ignorado.");
verificar((string) $pdo->query("SELECT state FROM carregamentos WHERE id = {$ativoB}")->fetchColumn() === "FINALIZADO", "O carregamento encerrado continua FINALIZADO.");
$pdo->exec("INSERT INTO carregamentos (company_id, equipment_id, romaneio_id, truck_id, state) VALUES (7, 11, {$rOrigemA}, 1, 'CARREGANDO')");
$emOperacao = (int) $pdo->lastInsertId();
verificar($carregamentos->atualizarEstado(7, $emOperacao, "PAUSADO") === true
    && (string) $pdo->query("SELECT state FROM carregamentos WHERE id = {$emOperacao}")->fetchColumn() === "PAUSADO", "Carregamento em operação segue recebendo o estado do PC.");
verificar($carregamentos->atualizarEstado(7, $emOperacao, "PAUSADO") === true, "Estado repetido não é tratado como evento ignorado.");
verificar(str_contains($sync, '"CARREGAMENTO_JA_FINALIZADO_NO_CENTRAL"'), "O evento ignorado fica marcado na auditoria.");
// CARREGAMENTO_DALA_VINCULADO / DESVINCULADO atrasados também não reabrem.
verificar($carregamentos->vincularDala(7, $ativoB, 11) === false && $carregamentos->desvincularDala(7, $ativoB) === false, "Vínculo/desvínculo de Dala atrasado é ignorado.");
$depois = $pdo->query("SELECT state, equipment_id FROM carregamentos WHERE id = {$ativoB}")->fetch();
verificar($depois["state"] === "FINALIZADO" && (int) $depois["equipment_id"] === 12, "O carregamento encerrado continua FINALIZADO e na mesma Dala.");
verificar($carregamentos->desvincularDala(7, $emOperacao) === true
    && $pdo->query("SELECT state, equipment_id FROM carregamentos WHERE id = {$emOperacao}")->fetch() == ["state" => "AGUARDANDO", "equipment_id" => null], "Desvínculo de carregamento ativo segue funcionando.");
verificar($carregamentos->vincularDala(7, $emOperacao, 12) === true
    && (int) $pdo->query("SELECT equipment_id FROM carregamentos WHERE id = {$emOperacao}")->fetchColumn() === 12, "Vínculo de carregamento ativo segue funcionando.");
verificar(str_contains($sync, '$applied = $loadingEventsRepository->desvincularDala(') && str_contains($sync, '$applied = $loadingEventsRepository->vincularDala('), "O endpoint marca o vínculo/desvínculo ignorado.");

// ---------------------------------------------------------------------------
// 5) Lista: destino, origem e filtro por PC.
$romaneio("R-ORFAO", 3, null);
$lista = new RepositorioRomaneiosLista($pdo);
$filtros = ["date_from" => null, "date_to" => null, "number" => "", "expedidor" => "", "status" => null];
$porNumero = [];
foreach ($lista->listar(7, $filtros, 50, 0) as $linha) {
    $porNumero[$linha["number"]] = $linha;
}
verificar($porNumero["R-A"]["destination_installation_name"] === "PC B" && $porNumero["R-A"]["destination_equipment_name"] === "Dala B", "Lista mostra o PC/Dala de destino.");
verificar($porNumero["R-ORIGEM-A"]["destination_installation_name"] === "PC A" && $porNumero["R-ORIGEM-A"]["origin_installation_name"] === "PC A", "Romaneio criado no PC A mostra destino e origem.");
verificar($porNumero["R-SEM-PC"]["destination_installation_id"] === null, "Romaneio sem PC fixo aparece sem destino.");
verificar((int) $porNumero["R-A"]["destination_installation_archived"] === 0 && (int) $porNumero["R-ORIGEM-A"]["destination_installation_archived"] === 0, "PC ativo não é marcado como arquivado.");
verificar((int) $porNumero["R-ORFAO"]["destination_installation_archived"] === 1 && $porNumero["R-ORFAO"]["destination_installation_name"] === "PC arquivado", "Romaneio preso a PC arquivado aparece marcado na lista.");
$soB = array_column($lista->listar(7, [...$filtros, "installation" => 2], 50, 0), "number");
sort($soB);
verificar($soB === ["R-A", "R-REATRIBUIDO-CANCELADO", "R-REATRIBUIDO-FINALIZADO"], "Filtro pelo PC B: " . json_encode($soB));
verificar(array_column($lista->listar(7, [...$filtros, "installation" => "none"], 50, 0), "number") === ["R-SEM-PC"], "Filtro sem PC fixo.");
verificar($lista->contar(7, [...$filtros, "installation" => 1]) === 2, "Contagem respeita o filtro por PC.");

echo "Central: romaneio sem PC fixo com 2 PCs, reatribuição explícita, cópia antiga sem efeito, sem caminhão em duas Dalas, sem reabrir carga encerrada e lista com Dala/PC.\n";
