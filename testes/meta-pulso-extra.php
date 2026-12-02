<?php
declare(strict_types=1);

// Modo leitura_antes_do_pulso: o CLP dá 2 a 3 pulsos M2052 por saca. Enquanto
// um pulso não fecha um resultado do leitor ele pode ser pulso extra, então não
// pode antecipar a parada da meta nem empurrar sacas válidas para excesso.
require __DIR__ . '/../servidor/api/operacoes/meta_carregamento.php';

$falhas = 0;
function confere(bool $ok, string $mensagem): void
{
    global $falhas;
    if (!$ok) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $mensagem\n");
    }
}

function banco(): PDO
{
    $db = new PDO('sqlite::memory:');
    $db->exec('CREATE TABLE eventos_sensor (id INTEGER PRIMARY KEY, carregamento_id INTEGER, equipment_id INTEGER, conta_na_meta INTEGER)');
    $db->exec('CREATE TABLE leituras (id INTEGER PRIMARY KEY AUTOINCREMENT, sensor_event_id INTEGER UNIQUE, conta_na_meta INTEGER)');
    return $db;
}

$db = banco();
// Saca 1: pulso 1 fecha o código, pulsos 2 e 3 são extras ainda no prazo.
// Saca 2: pulso 4 fecha o ERROR, pulso 5 extra já finalizado (conta_na_meta 0).
// Saca 3: pulso 6 recém-chegado, o código ainda vai se ligar a ele.
foreach ([[1, 1], [2, 1], [3, 1], [4, 1], [5, 0], [6, 1]] as [$id, $conta]) {
    $db->prepare('INSERT INTO eventos_sensor VALUES (?, 7, 1, ?)')->execute([$id, $conta]);
}
$db->exec('INSERT INTO leituras (sensor_event_id, conta_na_meta) VALUES (1, 1), (4, 1), (5, 0)');

putenv('TRACE_SCANNER_LINK_MODE=sequencial');
confere(trace_loading_detected_bags($db, 7, 1) === 5, 'Modo sequencial: toda passagem que conta entra na meta (sem mudança).');

putenv('TRACE_SCANNER_LINK_MODE=leitura_antes_do_pulso');
confere(trace_loading_detected_bags($db, 7, 1) === 2, 'Pulso a pulso: só contam os pulsos que já fecharam um resultado.');
$db->exec('INSERT INTO leituras (sensor_event_id, conta_na_meta) VALUES (6, 1)');
confere(trace_loading_detected_bags($db, 7, 1) === 3, 'Quando o código se liga ao pulso a saca passa a contar.');
confere(trace_loading_detected_bags($db, 8, 1) === 0, 'Outro carregamento não entra na contagem.');

// Ligações no código que usa a regra.
$raiz = __DIR__ . '/../servidor/api/operacoes';
$sensor = (string) file_get_contents("$raiz/sensor_eventos.php");
$leitura = (string) file_get_contents("$raiz/leituras.php");
$meta = (string) file_get_contents("$raiz/meta_carregamento.php");
confere(str_contains($meta, '$detectedBags = trace_loading_detected_bags($pdo, $loadingId, $equipmentId);'), 'A meta usa a contagem que ignora pulsos sem resultado.');
confere(str_contains($sensor, '$goal = trace_loading_goal_check('), 'O registro do pulso avalia a meta pela função comum.');
confere(preg_match('/trace_scanner_link_mode\(\) === "leitura_antes_do_pulso"\) \{\s*\$goalEventAtMs/', $leitura) === 1
    && str_contains($leitura, '$goalCheck = trace_loading_goal_check('), 'A leitura que se liga ao pulso avalia a meta nesse momento.');
confere(str_contains($leitura, 'id = :claimed_sensor_event_id OR EXISTS'), 'A posição para excesso ignora pulsos ainda sem resultado.');

if ($falhas > 0) {
    exit(1);
}
echo "Meta no modo leitura_antes_do_pulso: pulso extra não antecipa a parada nem gera excesso.\n";
