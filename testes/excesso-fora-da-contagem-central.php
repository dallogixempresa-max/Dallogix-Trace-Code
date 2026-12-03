<?php
declare(strict_types=1);

// Saca a mais que passou depois da meta: a passagem M2052 pode ir ao Central
// ainda contando (a fila sai antes do resultado do leitor). O PC tira a passagem
// da meta na transação da leitura; o envio da leitura precisa levar isso, senão
// o Central guardaria a saca 11 de um romaneio de 10 para sempre.

require_once __DIR__ . '/../servidor/src/Persistencia/RepositorioPayloadSincronizacao.php';

use App\Persistencia\RepositorioPayloadSincronizacao;

$falhas = 0;
function confere(bool $ok, string $mensagem): void
{
    global $falhas;
    if (!$ok) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $mensagem\n");
    }
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE carregamentos (id INTEGER PRIMARY KEY, company_id INTEGER, remote_carregamento_id INTEGER)');
$db->exec('CREATE TABLE eventos_sensor (id INTEGER PRIMARY KEY, carregamento_id INTEGER, event_uuid TEXT,
    detected_at TEXT, device_detected_at TEXT, event_at_epoch_ms INTEGER, conta_na_meta_origem INTEGER,
    conta_na_meta INTEGER, debounce_ms INTEGER)');
$db->exec('CREATE TABLE leituras (id INTEGER PRIMARY KEY, company_id INTEGER, carregamento_id INTEGER, sensor_event_id INTEGER)');
$db->exec('INSERT INTO carregamentos VALUES (7, 9, 70)');
$db->exec("INSERT INTO eventos_sensor VALUES
    (10, 7, '00000000-0000-0000-0000-00000000000a', '2026-12-03 10:00:00', NULL, 1, 1, 1, 400),
    (11, 7, '00000000-0000-0000-0000-00000000000b', '2026-12-03 10:00:01', NULL, 2, 1, 1, 400)");
$db->exec('INSERT INTO leituras VALUES (100, 9, 7, 10), (101, 9, 7, 11)');

$repositorio = new RepositorioPayloadSincronizacao($db);
$evento = static fn(string $acao, int $id, array $dados): array => [
    'company_id' => 9,
    'aggregate_id' => $id,
    'payload' => json_encode(['action' => $acao, 'data' => $dados]),
];

// 1. A passagem 11 vai ao Central contando, antes do resultado do leitor.
$passagem = $repositorio->prepararEvento($evento('SENSOR_EVENTO_RECEBIDO', 11, ['carregamento_id' => 7]));
confere(($passagem['data']['conta_na_meta'] ?? null) === true, 'A passagem ainda sem resultado sai contando (é o cenário do problema).');

// 2. O leitor classifica: saca a mais. O PC tira a passagem da meta.
$db->exec('UPDATE eventos_sensor SET conta_na_meta_origem = 0, conta_na_meta = 0 WHERE id = 11');
$leitura = $repositorio->prepararEvento($evento('LEITURA_REGISTRADA', 101, [
    'carregamento_id' => 7, 'result' => 'VALIDO', 'physical_excess' => true,
]));
confere(($leitura['data']['sensor_event_uuid'] ?? '') === '00000000-0000-0000-0000-00000000000b', 'A leitura leva a passagem.');
confere(($leitura['data']['sensor_conta_na_meta_origem'] ?? null) === false, 'A leitura leva que a origem tirou a passagem da meta.');
confere(($leitura['data']['physical_excess'] ?? null) === true, 'A leitura leva a marca de excesso físico.');

$normal = $repositorio->prepararEvento($evento('LEITURA_REGISTRADA', 100, ['carregamento_id' => 7, 'result' => 'VALIDO']));
confere(($normal['data']['sensor_conta_na_meta_origem'] ?? null) === true, 'A saca da carga continua contando.');
confere(!array_key_exists('physical_excess', $normal['data']), 'Saca da carga não leva marca de excesso.');

// 3. O Central obedece à origem antes de gravar a leitura (consulta real).
$sync = (string) file_get_contents(__DIR__ . '/../servidor/api/sincronizacao/sincronizacao_eventos.php');
$bloco = substr($sync, (int) strpos($sync, 'if ($action === "LEITURA_REGISTRADA") {'));
$antesDaGravacao = substr($bloco, 0, (int) strpos($bloco, '$findSyncedReading = $pdo->prepare('));
confere(str_contains($antesDaGravacao, '$passageExcludedAtSource = ($data["physical_excess"] ?? false) === true')
    && str_contains($antesDaGravacao, '"sensor_conta_na_meta_origem"')
    && str_contains($antesDaGravacao, '$readingCountsTowardPlan = false;')
    && str_contains($antesDaGravacao, 'UPDATE eventos_sensor SET conta_na_meta_origem = 0, conta_na_meta = 0 WHERE id = :id'),
    'O Central tira a passagem da meta antes de gravar a leitura da saca a mais.');
$passagemCentral = substr($sync, (int) strpos($sync, 'if ($action === "SENSOR_EVENTO_RECEBIDO") {'));
$passagemCentral = substr($passagemCentral, 0, (int) strpos($passagemCentral, 'if ($action === "LEITURA_REGISTRADA") {'));
confere(str_contains($passagemCentral, "'\$.payload.data.physical_excess')) IN ('true', '1')")
    && str_contains($passagemCentral, "'\$.payload.data.sensor_conta_na_meta_origem')) IN ('false', '0')"),
    'Passagem que chega depois da leitura da saca a mais também fica fora da meta.');
$troca = substr($sync, (int) strpos($sync, 'if ($action === "LEITURA_ERRO_SUBSTITUIDA") {'), 6000);
confere(str_contains($troca, '"sensor_conta_na_meta_origem"') && str_contains($troca, '"physical_excess"'),
    'Troca de ERROR por código na saca a mais também fica fora da meta.');

// 4. O PC grava a marca no evento, na mesma transação que tira a passagem da meta.
$leituras = (string) file_get_contents(__DIR__ . '/../servidor/api/operacoes/leituras.php');
$sensor = (string) file_get_contents(__DIR__ . '/../servidor/api/operacoes/sensor_eventos.php');
confere(substr_count($leituras, '...($physicalExcess ? ["physical_excess" => true] : []),') === 2,
    'LEITURA_REGISTRADA e LEITURA_ERRO_SUBSTITUIDA levam physical_excess.');
confere(str_contains($sensor, '...($physicalExcess ? ["physical_excess" => true] : []),'),
    'SEM_LEITURA por tempo esgotado depois da meta leva physical_excess.');

if ($falhas > 0) {
    exit(1);
}
echo "ok excesso-fora-da-contagem-central\n";
