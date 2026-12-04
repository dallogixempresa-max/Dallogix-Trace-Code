<?php
declare(strict_types=1);

// Ações da Dala: uma configuração que um dos lados não aceita não pode
// - fazer o PC reenviar a configuração inteira a cada instantâneo (laço), nem
// - derrubar o instantâneo inteiro no PC (produtos, romaneios, licença).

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

function banco(int $equipmentId): PDO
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
    $pdo->prepare("INSERT INTO equipamentos (id, company_id, equipment_code) VALUES (?, 7, 'dala_a')")->execute([$equipmentId]);
    $pdo->prepare("INSERT INTO acoes_dala (company_id, equipment_id, comando, rotulo, cor, modo, ordem) VALUES (7, ?, 'INICIAR_CARREGAMENTO', 'LIGAR', 'VERDE', 'INCREMENTAL', 1)")
        ->execute([$equipmentId]);
    return $pdo;
}

function rotulo(PDO $pdo, string $command): ?string
{
    $statement = $pdo->prepare("SELECT rotulo FROM acoes_dala WHERE comando = ?");
    $statement->execute([$command]);
    $value = $statement->fetchColumn();
    return $value === false ? null : (string) $value;
}

// 1) Central recusa a configuração do PC: o PC não reenvia sem fim.
$centralPdo = banco(30);
$pcPdo = banco(3);
$central = new RepositorioConfiguracaoAcoesDala($centralPdo);
$pc = new RepositorioConfiguracaoAcoesDala($pcPdo);
$pcQueue = new RepositorioFilaSincronizacao($pcPdo);
$pcPdo->exec("UPDATE acoes_dala SET cor = 'ROXO' WHERE comando = 'INICIAR_CARREGAMENTO'"); // o Central não aceita

verificar($pc->sincronizarNoPc(7, 3, "dala_a", $central->paraInstantaneo(7, 30), $pcQueue) === "enviada", "O PC não enviou a configuração inicial.");
foreach ($pcPdo->query("SELECT id, payload FROM fila_sincronizacao WHERE status = 'PENDENTE'")->fetchAll() as $event) {
    $data = json_decode((string) $event["payload"], true, 512, JSON_THROW_ON_ERROR)["data"];
    try {
        $central->aplicarDoPc(7, 30, $data);
        throw new LogicException("O Central aceitou uma configuração inválida.");
    } catch (RuntimeException) {
        // sincronizacao_eventos.php só registra no log e confirma o evento.
    }
    $pcPdo->prepare("UPDATE fila_sincronizacao SET status = 'ENVIADO' WHERE id = ?")->execute([$event["id"]]);
}
verificar(rotulo($centralPdo, "INICIAR_CARREGAMENTO") === "LIGAR", "Configuração inválida alterou o Central.");
verificar($central->revisoes(7, 30)["revisao"] > 0, "Central continuou na revisão 0 e o PC reenviaria a configuração a cada instantâneo.");
for ($i = 0; $i < 3; $i++) {
    verificar(
        $pc->sincronizarNoPc(7, 3, "dala_a", $central->paraInstantaneo(7, 30), $pcQueue) !== "enviada",
        "O PC reenviou a configuração recusada (laço de reenvio).",
    );
}
verificar((int) $pcPdo->query("SELECT COUNT(*) FROM fila_sincronizacao")->fetchColumn() === 1, "A fila do PC cresceu com reenvios.");
verificar((string) $pcPdo->query("SELECT cor FROM acoes_dala WHERE comando = 'INICIAR_CARREGAMENTO'")->fetchColumn() === "VERDE", "O PC não recebeu a configuração do Central.");

// 2) PC recebe do Central uma configuração que ele não aceita (Central mais novo).
$pcPdo = banco(3);
$pc = new RepositorioConfiguracaoAcoesDala($pcPdo);
$pcQueue = new RepositorioFilaSincronizacao($pcPdo);
$futureBlock = [
    "equipment_id" => 30,
    "revisao" => 5,
    "acoes" => [["comando" => "COMANDO_FUTURO", "rotulo" => "NOVO", "cor" => "VERDE", "modo" => "DIRETO", "ordem" => 1, "visivel" => 1]],
    "gatilhos" => [],
];
$pcPdo->beginTransaction(); // como dentro do aplicarInstantaneo
try {
    $pc->sincronizarNoPc(7, 3, "dala_a", $futureBlock, $pcQueue);
    throw new LogicException("O PC aceitou um comando que não conhece.");
} catch (RuntimeException) {
}
$pcPdo->commit();
verificar(rotulo($pcPdo, "INICIAR_CARREGAMENTO") === "LIGAR", "Configuração inválida alterou as ações do PC.");
verificar($pc->sincronizarNoPc(7, 3, "dala_a", $futureBlock, $pcQueue) === "atual", "O PC tenta a mesma revisão inválida a cada instantâneo.");

// 3) O instantâneo do PC isola as ações da Dala (o resto continua sendo aplicado).
$service = (string) file_get_contents(__DIR__ . "/../servidor/src/Aplicacao/ServicoSincronizacaoRemota.php");
verificar(
    (bool) preg_match('/function sincronizarAcoesDaDala\(.*?try \{.*?->sincronizarNoPc\(.*?\} catch \(RuntimeException \$exception\) \{.*?return 0;/s', $service),
    "Ação da Dala inválida derruba o instantâneo inteiro no PC.",
);

echo "Configuração de ações inválida não causa laço nem derruba o instantâneo.\n";
