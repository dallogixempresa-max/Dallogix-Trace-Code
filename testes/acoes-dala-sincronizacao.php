<?php
declare(strict_types=1);

// Ações e gatilhos da Dala sincronizam nos dois sentidos (Central <-> PC):
// - Central ainda sem a configuração (revisão 0): o PC envia a dele;
// - mudança do administrador no Central chega ao PC pelo instantâneo;
// - mudança do PC chega ao Central, salvo se o admin mudou depois (o PC
//   então recebe a do admin) — os dois lados terminam iguais;
// - o gatilho da meta continua só avisando (nunca ativo).

require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioFilaSincronizacao.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioConfiguracaoAcoesDala.php";

use App\Persistencia\RepositorioConfiguracaoAcoesDala;
use App\Persistencia\RepositorioFilaSincronizacao;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function banco(int $equipmentId, string $code): PDO
{
    $pdo = new PDO("sqlite::memory:", null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_STRINGIFY_FETCHES => true,
    ]);
    $pdo->exec("CREATE TABLE equipamentos (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, equipment_code TEXT NOT NULL, acoes_revisao INTEGER NOT NULL DEFAULT 0, acoes_revisao_admin INTEGER NOT NULL DEFAULT 0)");
    $pdo->exec("CREATE TABLE acoes_dala (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, equipment_id INTEGER NOT NULL, comando TEXT NOT NULL, rotulo TEXT NOT NULL, cor TEXT NOT NULL, visivel INTEGER NOT NULL DEFAULT 1, modo TEXT NOT NULL, ordem INTEGER NOT NULL DEFAULT 1, UNIQUE (equipment_id, comando))");
    $pdo->exec("CREATE TABLE gatilhos_dala (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, equipment_id INTEGER NOT NULL, evento TEXT NOT NULL, acao_id INTEGER NULL, ativo INTEGER NOT NULL DEFAULT 1, UNIQUE (equipment_id, evento))");
    $pdo->exec("CREATE TABLE fila_sincronizacao (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, event_uuid TEXT NOT NULL, aggregate_type TEXT NOT NULL, aggregate_id INTEGER NOT NULL, payload TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'PENDENTE')");
    $pdo->prepare("INSERT INTO equipamentos (id, company_id, equipment_code) VALUES (?, 7, ?)")->execute([$equipmentId, $code]);
    $insert = $pdo->prepare("INSERT INTO acoes_dala (company_id, equipment_id, comando, rotulo, cor, modo, ordem) VALUES (7, ?, ?, ?, ?, ?, ?)");
    foreach ([["INICIAR_CARREGAMENTO", "LIGAR", "VERDE", "INCREMENTAL"], ["PAUSAR_CARREGAMENTO", "PARAR", "VERMELHO", "INCREMENTAL"], ["REVERSAO_ATIVAR", "REVERSO", "CINZA", "DECREMENTAL"]] as $index => [$command, $label, $color, $mode]) {
        $insert->execute([$equipmentId, $command, $label, $color, $mode, $index + 1]);
    }
    $pdo->prepare(
        "INSERT INTO gatilhos_dala (company_id, equipment_id, evento, acao_id, ativo)
         SELECT 7, ?, 'QUANTIDADE_PLANEJADA_ATINGIDA', id, 0 FROM acoes_dala WHERE equipment_id = ? AND comando = 'PAUSAR_CARREGAMENTO'",
    )->execute([$equipmentId, $equipmentId]);
    return $pdo;
}

function rotulo(PDO $pdo, int $equipmentId, string $command): ?string
{
    $statement = $pdo->prepare("SELECT rotulo FROM acoes_dala WHERE equipment_id = ? AND comando = ?");
    $statement->execute([$equipmentId, $command]);
    $value = $statement->fetchColumn();
    return $value === false ? null : (string) $value;
}

/** Entrega os eventos pendentes do PC ao Central, como o sincronizador faria. */
function entregarEventosDoPc(PDO $pc, RepositorioConfiguracaoAcoesDala $central, int $centralEquipmentId): array
{
    $results = [];
    foreach ($pc->query("SELECT id, aggregate_type, payload FROM fila_sincronizacao WHERE status <> 'ENVIADO' ORDER BY id")->fetchAll() as $event) {
        $payload = json_decode((string) $event["payload"], true, 512, JSON_THROW_ON_ERROR);
        verificar($event["aggregate_type"] === RepositorioConfiguracaoAcoesDala::TIPO_AGREGADO, "Evento de ações com agregado inesperado.");
        verificar($payload["action"] === RepositorioConfiguracaoAcoesDala::EVENTO_PC, "Evento de ações com ação inesperada.");
        verificar($payload["data"]["equipment_code"] === "dala_a", "Evento de ações sem o identificador da Dala.");
        $results[] = $central->aplicarDoPc(7, $centralEquipmentId, $payload["data"]);
        $pc->prepare("UPDATE fila_sincronizacao SET status = 'ENVIADO' WHERE id = ?")->execute([$event["id"]]);
    }
    return $results;
}

$centralPdo = banco(30, "dala_a");
$pcPdo = banco(3, "dala_a");
$central = new RepositorioConfiguracaoAcoesDala($centralPdo);
$pc = new RepositorioConfiguracaoAcoesDala($pcPdo);
$pcQueue = new RepositorioFilaSincronizacao($pcPdo);

// Configuração real do PC, que o Central (padrões) não conhecia.
$pcPdo->exec("UPDATE acoes_dala SET rotulo = 'LIGAR ESTEIRA', visivel = 0 WHERE comando = 'INICIAR_CARREGAMENTO'");
$pcPdo->exec("DELETE FROM acoes_dala WHERE comando = 'REVERSAO_ATIVAR'");

// 1) Central novo (revisão 0): o PC envia a configuração dele, uma vez.
verificar($pc->sincronizarNoPc(7, 3, "dala_a", $central->paraInstantaneo(7, 30), $pcQueue) === "enviada", "O PC não enviou a configuração que o Central não conhecia.");
verificar(rotulo($pcPdo, 3, "INICIAR_CARREGAMENTO") === "LIGAR ESTEIRA", "A configuração do PC foi sobrescrita pelos padrões do Central.");
verificar($pc->sincronizarNoPc(7, 3, "dala_a", $central->paraInstantaneo(7, 30), $pcQueue) === "pendente", "Evento pendente não segurou o instantâneo.");
verificar((int) $pcPdo->query("SELECT COUNT(*) FROM fila_sincronizacao")->fetchColumn() === 1, "O PC enfileirou a configuração mais de uma vez.");
verificar(entregarEventosDoPc($pcPdo, $central, 30) === [true], "O Central recusou a configuração inicial do PC.");
verificar(rotulo($centralPdo, 30, "INICIAR_CARREGAMENTO") === "LIGAR ESTEIRA", "A configuração do PC não chegou ao Central.");
verificar(rotulo($centralPdo, 30, "REVERSAO_ATIVAR") === null, "Ação excluída no PC continuou no Central.");
verificar($pc->sincronizarNoPc(7, 3, "dala_a", $central->paraInstantaneo(7, 30), $pcQueue) === "aplicada", "O PC não registrou a revisão do Central.");
verificar($pc->sincronizarNoPc(7, 3, "dala_a", $central->paraInstantaneo(7, 30), $pcQueue) === "atual", "O PC reaplicou a mesma revisão a cada instantâneo.");

// 2) O administrador muda no Central: chega ao PC.
$centralPdo->exec("UPDATE acoes_dala SET rotulo = 'PARAR ESTEIRA', cor = 'AMBAR' WHERE comando = 'PAUSAR_CARREGAMENTO'");
$centralPdo->exec("INSERT INTO acoes_dala (company_id, equipment_id, comando, rotulo, cor, modo, ordem) VALUES (7, 30, 'REVERSAO_DESATIVAR', 'FIM REVERSO', 'AZUL', 'DIRETO', 4)");
$centralPdo->exec("UPDATE gatilhos_dala SET ativo = 1"); // tentativa de ativar a parada pela meta
$central->registrarMudancaDoAdministrador(7, 30);
$revisions = $central->revisoes(7, 30);
verificar($revisions["revisao"] === 2 && $revisions["revisao_admin"] === 2, "Revisão do admin calculada errado.");
verificar($pc->sincronizarNoPc(7, 3, "dala_a", $central->paraInstantaneo(7, 30), $pcQueue) === "aplicada", "Mudança do admin não chegou ao PC.");
verificar(rotulo($pcPdo, 3, "PAUSAR_CARREGAMENTO") === "PARAR ESTEIRA", "Rótulo alterado no Central não chegou ao PC.");
verificar(rotulo($pcPdo, 3, "REVERSAO_DESATIVAR") === "FIM REVERSO", "Ação criada no Central não chegou ao PC.");
verificar((int) $pcPdo->query("SELECT ativo FROM gatilhos_dala WHERE evento = 'QUANTIDADE_PLANEJADA_ATINGIDA'")->fetchColumn() === 0, "A meta passou a parar a esteira automaticamente.");
verificar(
    (string) $pcPdo->query("SELECT a.comando FROM gatilhos_dala g JOIN acoes_dala a ON a.id = g.acao_id WHERE g.evento = 'QUANTIDADE_PLANEJADA_ATINGIDA'")->fetchColumn() === "PAUSAR_CARREGAMENTO",
    "Gatilho perdeu a ação ao sincronizar.",
);

// 3) O operador/admin do PC muda localmente: chega ao Central.
$pcPdo->exec("UPDATE acoes_dala SET ordem = 9 WHERE comando = 'INICIAR_CARREGAMENTO'");
$pc->enfileirarConfiguracaoDoPc(7, 3, "dala_a");
$pcPdo->exec("UPDATE acoes_dala SET rotulo = 'LIGA' WHERE comando = 'INICIAR_CARREGAMENTO'");
$pc->enfileirarConfiguracaoDoPc(7, 3, "dala_a");
verificar($pc->sincronizarNoPc(7, 3, "dala_a", $central->paraInstantaneo(7, 30), $pcQueue) === "pendente", "Instantâneo sobrescreveu mudança local pendente.");
verificar(entregarEventosDoPc($pcPdo, $central, 30) === [true, true], "Mudanças seguidas do PC foram descartadas.");
verificar(rotulo($centralPdo, 30, "INICIAR_CARREGAMENTO") === "LIGA", "Mudança do PC não chegou ao Central.");

// 4) Conflito: o admin muda depois da revisão em que o PC se baseou.
$pc->sincronizarNoPc(7, 3, "dala_a", $central->paraInstantaneo(7, 30), $pcQueue);
$centralPdo->exec("UPDATE acoes_dala SET rotulo = 'DO ADMIN' WHERE comando = 'INICIAR_CARREGAMENTO'");
$central->registrarMudancaDoAdministrador(7, 30);
$pcPdo->exec("UPDATE acoes_dala SET rotulo = 'DO PC' WHERE comando = 'INICIAR_CARREGAMENTO'");
$pc->enfileirarConfiguracaoDoPc(7, 3, "dala_a");
verificar(entregarEventosDoPc($pcPdo, $central, 30) === [false], "Mudança antiga do PC sobrescreveu a do admin.");
verificar($pc->sincronizarNoPc(7, 3, "dala_a", $central->paraInstantaneo(7, 30), $pcQueue) === "aplicada", "O PC não recebeu a mudança do admin.");
verificar(rotulo($pcPdo, 3, "INICIAR_CARREGAMENTO") === "DO ADMIN" && rotulo($centralPdo, 30, "INICIAR_CARREGAMENTO") === "DO ADMIN", "PC e Central terminaram divergentes.");

// 4b) Dala excluída e recriada no Central (mesmo identificador, novo id):
// a revisão do Central recomeça abaixo da última aplicada no PC.
verificar((int) $pc->revisoes(7, 3)["revisao"] >= 3, "Pré-condição: revisão local alta.");
$recreatedPdo = banco(31, "dala_a");
$recreated = new RepositorioConfiguracaoAcoesDala($recreatedPdo);
verificar($pc->sincronizarNoPc(7, 3, "dala_a", $recreated->paraInstantaneo(7, 31), $pcQueue) === "enviada", "O PC não enviou a configuração à Dala recriada.");
verificar((int) $pc->revisoes(7, 3)["revisao"] === 0, "A revisão local da Dala antiga não foi zerada.");
verificar(entregarEventosDoPc($pcPdo, $recreated, 31) === [true], "A Dala recriada não recebeu a configuração do PC.");
verificar($pc->sincronizarNoPc(7, 3, "dala_a", $recreated->paraInstantaneo(7, 31), $pcQueue) === "aplicada", "O PC não registrou a revisão da Dala recriada.");
$recreatedPdo->exec("UPDATE acoes_dala SET rotulo = 'ADMIN NOVA DALA' WHERE comando = 'INICIAR_CARREGAMENTO'");
$recreated->registrarMudancaDoAdministrador(7, 31);
verificar($pc->sincronizarNoPc(7, 3, "dala_a", $recreated->paraInstantaneo(7, 31), $pcQueue) === "aplicada"
    && rotulo($pcPdo, 3, "INICIAR_CARREGAMENTO") === "ADMIN NOVA DALA", "Mudança do admin na Dala recriada não chegou ao PC.");
// Revisão do Central menor que a local (PC revinculado sem passar pela revisão 0).
$pcPdo->exec("UPDATE equipamentos SET acoes_revisao = 9 WHERE id = 3");
$recreatedPdo->exec("UPDATE acoes_dala SET rotulo = 'ADMIN DE NOVO' WHERE comando = 'INICIAR_CARREGAMENTO'");
$recreated->registrarMudancaDoAdministrador(7, 31);
verificar($pc->sincronizarNoPc(7, 3, "dala_a", $recreated->paraInstantaneo(7, 31), $pcQueue) === "aplicada"
    && rotulo($pcPdo, 3, "INICIAR_CARREGAMENTO") === "ADMIN DE NOVO", "Revisão do Central menor que a local foi ignorada.");
$pcPdo->exec("UPDATE acoes_dala SET rotulo = 'DO ADMIN' WHERE comando = 'INICIAR_CARREGAMENTO'");

// 5) Configuração inválida é recusada sem escrever nada.
try {
    $central->aplicar(7, 30, ["acoes" => [["comando" => "APAGAR_TUDO", "rotulo" => "X"]], "gatilhos" => []]);
    throw new LogicException("Configuração inválida foi aceita.");
} catch (RuntimeException) {
}
verificar(rotulo($centralPdo, 30, "INICIAR_CARREGAMENTO") === "DO ADMIN", "Configuração inválida alterou o Central.");

// 6) Os pontos de integração existem.
$root = __DIR__ . "/../servidor";
$snapshot = file_get_contents("{$root}/api/sincronizacao/sincronizacao_instalacao.php");
verificar(str_contains($snapshot, '"acoes_dala" => $dalaActions'), "O instantâneo não leva ações e gatilhos da Dala.");
$events = file_get_contents("{$root}/api/sincronizacao/sincronizacao_eventos.php");
verificar(str_contains($events, "RepositorioConfiguracaoAcoesDala::EVENTO_PC") && str_contains($events, "->aplicarDoPc("), "O Central não trata as ações vindas do PC.");
$api = file_get_contents("{$root}/api/dalas/acoes_dala.php");
verificar(substr_count($api, "sincronizar_configuracao_acoes(\$pdo") >= 5, "Alguma alteração de ação/gatilho não é sincronizada (POST, reordenar, gatilho, editar, excluir).");
$service = file_get_contents("{$root}/src/Aplicacao/ServicoSincronizacaoRemota.php");
verificar(str_contains($service, '$this->sincronizarAcoesDaDala($companyId, $snapshot, $equipmentIds)'), "O PC não aplica as ações recebidas do Central.");

echo "Ações e gatilhos da Dala sincronizados nos dois sentidos.\n";
