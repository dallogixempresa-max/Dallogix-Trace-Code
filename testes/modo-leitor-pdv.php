<?php
declare(strict_types=1);

// Modo "leitor" (PDV de mercado, pedido do Thiago em 02/12): cada resultado do
// leitor é uma saca. Código soma 1 com produto; ERROR soma 1 como SEM_LEITURA.
// O pulso M2052 fica só como conferência: gravado, mas sem contar.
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

foreach (['leitor', 'LEITOR', 'contar-pelo-leitor', 'pdv'] as $valor) {
    putenv("TRACE_SCANNER_LINK_MODE=$valor");
    confere(trace_scanner_link_mode() === 'leitor', "\"$valor\" liga o modo leitor.");
}
putenv('TRACE_SCANNER_LINK_MODE=leitura_antes_do_pulso');
confere(trace_scanner_link_mode() === 'leitura_antes_do_pulso', 'O modo do pulso continua disponível.');
putenv('TRACE_SCANNER_LINK_MODE');
confere(trace_scanner_link_mode() === 'sequencial', 'Sem configuração continua sequencial.');

// Contagem: passagens do leitor contam; pulsos do CLP (conta_na_meta 0) não.
$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE eventos_sensor (id INTEGER PRIMARY KEY, carregamento_id INTEGER, equipment_id INTEGER, conta_na_meta INTEGER)');
$db->exec('CREATE TABLE leituras (id INTEGER PRIMARY KEY AUTOINCREMENT, sensor_event_id INTEGER UNIQUE, conta_na_meta INTEGER)');
// 1, 2, 3: resultados do leitor (código, ERROR, código). 4 a 9: pulsos M2052 (2 por saca).
foreach ([[1, 1], [2, 1], [3, 1], [4, 0], [5, 0], [6, 0], [7, 0], [8, 0], [9, 0]] as [$id, $conta]) {
    $db->prepare('INSERT INTO eventos_sensor VALUES (?, 7, 1, ?)')->execute([$id, $conta]);
}
$db->exec('INSERT INTO leituras (sensor_event_id, conta_na_meta) VALUES (1, 1), (2, 1), (3, 1)');
putenv('TRACE_SCANNER_LINK_MODE=leitor');
confere(trace_loading_detected_bags($db, 7, 1) === 3, 'Três resultados do leitor = três sacas, com seis pulsos do CLP.');

// Ligações no código.
$raiz = __DIR__ . '/../servidor/api/operacoes';
$leitura = (string) file_get_contents("$raiz/leituras.php");
$sensor = (string) file_get_contents("$raiz/sensor_eventos.php");
confere(str_contains($leitura, '$readerCountsMode = trace_scanner_link_mode() === "leitor"'), 'A leitura reconhece o modo leitor.');
confere(preg_match('/if \(\$readerCountsMode\) \{.*?INSERT INTO eventos_sensor.*?"SENSOR_EVENTO_RECEBIDO"/s', $leitura) === 1,
    'Cada resultado do leitor cria a própria passagem e a envia ao Central antes da leitura.');
confere(str_contains($leitura, 'if (!$readerCountsMode && ($barcode !== "" || $noRead)'), 'No modo leitor não há espera nem vínculo com pulso.');
confere(str_contains($leitura, '$errorUpgrade === null && !$readerCountsMode) {'), 'A conferência de janela do pulso não vale no modo leitor.');
confere(str_contains($leitura, 'in_array(trace_scanner_link_mode(), ["leitura_antes_do_pulso", "leitor"], true)) {'), 'Meta e parada são avaliadas quando o resultado do leitor entra.');
confere(str_contains($sensor, '$countsTowardPlan = trace_scanner_link_mode() !== "leitor" && '), 'No modo leitor o pulso M2052 é gravado sem contar.');
confere(str_contains($sensor, 'in_array(trace_scanner_link_mode(), ["leitura_antes_do_pulso", "leitor"], true)'), 'Pulso sem leitura no modo leitor não vira falha nem pede foto.');

// Parada imediata: depois do commit o PHP acorda o Node-RED, que busca o
// comando de parada na hora em vez de esperar a consulta a cada 2 s.
$fluxo = json_decode((string) file_get_contents(__DIR__ . '/../integracoes/node-red/trace-clp-bridge.flow.json'), true);
$porId = [];
foreach ($fluxo as $no) {
    $porId[$no['id']] = $no;
}
$acordar = $porId['command-wake-http-in'] ?? null;
confere($acordar !== null && $acordar['type'] === 'http in' && $acordar['url'] === '/trace/comandos/agora' && $acordar['method'] === 'post',
    'O Node-RED tem a rota POST /trace/comandos/agora.');
confere(in_array('command-claim-build', $acordar['wires'][0] ?? [], true) && in_array('command-wake-response', $acordar['wires'][0] ?? [], true),
    'A rota responde e dispara a mesma consulta de comandos da Dala.');
confere(($porId['command-wake-response']['type'] ?? '') === 'http response', 'A rota devolve resposta HTTP.');
confere(preg_match('/\$pdo->commit\(\);\s*\/\/[^\n]*\n\/\/[^\n]*\nif \(\(\$stopDetails\["command_request_id"\] \?\? null\) !== null\) \{\s*trace_wake_plc_gateway\(\);/', $leitura) === 1,
    'A leitura acorda o Node-RED só depois do commit e só quando pediu parada.');
putenv('TRACE_NODE_RED_WAKE_URL');
confere(trace_wake_plc_gateway() === false, 'Sem URL configurada (Central) não chama nada.');
putenv('TRACE_NODE_RED_WAKE_URL=ftp://x');
confere(trace_wake_plc_gateway() === false, 'URL que não é http é ignorada.');
$compose = (string) file_get_contents(__DIR__ . '/../docker-compose.yml');
confere(str_contains($compose, 'TRACE_NODE_RED_WAKE_URL: ${TRACE_NODE_RED_WAKE_URL:-http://node-red:1880/trace/comandos/agora}'), 'O PHP do PC recebe a URL do Node-RED.');

if ($falhas > 0) {
    exit(1);
}
echo "Modo leitor (PDV): cada resultado do leitor é uma saca; o M2052 é só conferência.\n";
