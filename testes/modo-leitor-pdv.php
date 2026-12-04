<?php
declare(strict_types=1);

// Modo "leitor" (PDV de mercado, pedido do Thiago em 02/12): cada resultado do
// leitor é uma saca. Código soma 1 com produto; ERROR soma 1 como SEM_LEITURA.
// O pulso M2052 fica só como conferência: não entra em eventos_sensor (não vira
// passagem, falha, foto, visor nem Central), só em pulsos_conferencia.
require __DIR__ . '/../servidor/api/operacoes/meta_carregamento.php';
require __DIR__ . '/../servidor/api/operacoes/modo_leitor.php';
date_default_timezone_set('America/Sao_Paulo');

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
    $db = class_exists(PDO\Sqlite::class) ? new PDO\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $db;
}

foreach (['leitor', 'LEITOR', 'contar-pelo-leitor', 'pdv'] as $valor) {
    putenv("TRACE_SCANNER_LINK_MODE=$valor");
    confere(trace_scanner_link_mode() === 'leitor', "\"$valor\" liga o modo leitor.");
}
putenv('TRACE_SCANNER_LINK_MODE=leitura_antes_do_pulso');
confere(trace_scanner_link_mode() === 'leitura_antes_do_pulso', 'O modo do pulso continua disponível.');
putenv('TRACE_SCANNER_LINK_MODE');
confere(trace_scanner_link_mode() === 'leitor', 'Sem configuração o padrão é o PDV (leitor).');
putenv('TRACE_SCANNER_LINK_MODE=sequencial');
confere(trace_scanner_link_mode() === 'sequencial', 'Sequencial continua disponível quando configurado.');
putenv('TRACE_SCANNER_LINK_MODE=qualquer-coisa');
confere(trace_scanner_link_mode() === 'leitor', 'Valor desconhecido cai no padrão PDV.');
putenv('TRACE_SCANNER_LINK_MODE');

// Contagem: só as passagens (resultados do leitor) contam.
$db = banco();
$db->exec('CREATE TABLE eventos_sensor (id INTEGER PRIMARY KEY, carregamento_id INTEGER, equipment_id INTEGER, conta_na_meta INTEGER, event_at_epoch_ms INTEGER)');
$db->exec('CREATE TABLE leituras (id INTEGER PRIMARY KEY AUTOINCREMENT, sensor_event_id INTEGER UNIQUE, conta_na_meta INTEGER)');
foreach ([[1, 1], [2, 1], [3, 1]] as [$id, $conta]) {
    $db->prepare('INSERT INTO eventos_sensor VALUES (?, 7, 1, ?, ?)')->execute([$id, $conta, 1_000 * $id]);
}
$db->exec('INSERT INTO leituras (sensor_event_id, conta_na_meta) VALUES (1, 1), (2, 1), (3, 1)');
putenv('TRACE_SCANNER_LINK_MODE=leitor');
confere(trace_loading_detected_bags($db, 7, 1) === 3, 'Três resultados do leitor = três sacas.');

// Pulso M2052 de conferência: gravado uma vez por event_uuid, sem tocar em eventos_sensor.
$db->exec('CREATE TABLE pulsos_conferencia (id INTEGER PRIMARY KEY AUTOINCREMENT, carregamento_id INTEGER, equipment_id INTEGER,
    event_uuid TEXT NOT NULL UNIQUE, event_at_epoch_ms INTEGER, sensor_source TEXT, created_at TEXT)');
$uuid = fn(int $n): string => sprintf('00000000-0000-4000-8000-%012d', $n);
confere(trace_reader_conference_pulse_record($db, 7, 1, $uuid(1), 10_000, null, 150) === true, 'O pulso de conferência é gravado.');
confere(trace_reader_conference_pulse_record($db, 7, 1, $uuid(1), 10_000, null, 150) === false, 'O reenvio do mesmo pulso (fila do Node-RED) não conta de novo.');
confere(trace_reader_conference_pulse_record($db, 7, 1, $uuid(2), 10_100, null, 150) === false, 'O repique do bit dentro da antiduplicação não conta de novo.');
confere(trace_reader_conference_pulse_record($db, 7, 1, $uuid(3), 10_100, 'COUNTER', 0) === true, 'O contador do CLP não usa antiduplicação.');
confere(trace_reader_conference_pulse_record($db, 7, 1, $uuid(4), 11_200, null, 150) === true, 'O pulso da saca seguinte é gravado.');
confere(trace_reader_conference_pulse_record($db, 8, 1, $uuid(5), 11_200, null, 150) === true, 'Outro carregamento tem a própria conferência.');
confere(trace_reader_conference_pulse_count($db, [7]) === 3, 'A conferência soma os pulsos do carregamento.');
confere(trace_reader_conference_pulse_count($db, [7, 8]) === 4, 'A conferência soma as cargas do romaneio.');
confere((int) $db->query('SELECT COUNT(*) FROM eventos_sensor')->fetchColumn() === 3, 'O pulso não cria passagem em eventos_sensor.');
confere((int) $db->query('SELECT COUNT(*) FROM leituras')->fetchColumn() === 3, 'O pulso não cria leitura (nem SEM_LEITURA).');
confere(trace_loading_detected_bags($db, 7, 1) === 3, 'Os pulsos não mudam a contagem de sacas.');
confere(trace_reader_conference_pulse_count(banco(), [7]) === null, 'Sem a migração 087 o relatório sai sem a linha de conferência.');

// Excesso: a saca 51 lida depois de a meta (50) pedir a parada vira excesso pela posição física.
$db = banco();
$db->exec('CREATE TABLE eventos_sensor (id INTEGER PRIMARY KEY, carregamento_id INTEGER, equipment_id INTEGER, conta_na_meta INTEGER, event_at_epoch_ms INTEGER)');
for ($i = 1; $i <= 51; $i++) {
    $db->prepare('INSERT INTO eventos_sensor VALUES (?, 7, 1, 1, ?)')->execute([$i, 100_000 + $i * 1_000]);
}
// Produto incorreto no meio (passagem fora da meta) não ocupa posição.
$db->exec('INSERT INTO eventos_sensor VALUES (99, 7, 1, 0, 120500)');
confere(trace_loading_physical_position($db, 7, 1, 50, 150_000) === 50, 'A saca 50 é a última da meta.');
confere(trace_loading_physical_position($db, 7, 1, 51, 151_000) === 51, 'A saca 51 fica em posição acima da meta (excesso registrado, não some).');
confere(trace_loading_physical_position($db, 7, 1, 51, 151_000) > 50, 'Posição acima da quantidade prevista é excesso.');

// Captura com a esteira parada: decide pela hora da captura, não pelo estado atual.
$db = banco();
$db->exec('CREATE TABLE pausas_carregamento (id INTEGER PRIMARY KEY AUTOINCREMENT, carregamento_id INTEGER, paused_at_epoch_ms INTEGER, resumed_at_epoch_ms INTEGER)');
$db->exec('INSERT INTO pausas_carregamento (carregamento_id, paused_at_epoch_ms, resumed_at_epoch_ms) VALUES (7, 200000, 260000)');
confere(trace_reader_capture_while_stopped($db, 7, ['state' => 'PAUSADO'], 199_999) === false,
    'Carga PAUSADO com a parada ainda não confirmada (esteira andando): a saca é registrada.');
confere(trace_reader_capture_while_stopped($db, 7, ['state' => 'CARREGANDO'], 230_000) === true,
    'Captura dentro de uma pausa já confirmada vai para leituras sem passagem, mesmo chegando depois da retomada.');
confere(trace_reader_capture_while_stopped($db, 7, ['state' => 'CARREGANDO'], 260_000) === false, 'Depois da retomada volta a contar.');
confere(trace_reader_capture_while_stopped($db, 7, ['state' => 'FINALIZANDO'], 270_000) === false, 'FINALIZANDO registra a saca.');
$fimUtc = (new DateTimeImmutable('@300'))->format('Y-m-d H:i:s.v');
confere(trace_reader_capture_while_stopped($db, 7, ['state' => 'FINALIZADO', 'finished_at' => $fimUtc], 299_000) === false,
    'Leitura da fila offline capturada antes do fim da carga ainda vira saca.');
confere(trace_reader_capture_while_stopped($db, 7, ['state' => 'FINALIZADO', 'finished_at' => $fimUtc], 301_000) === true,
    'Captura depois do fim da carga não vira saca.');

// O resultado com a esteira parada é guardado (ESTEIRA_PARADA) e o reenvio devolve o mesmo registro.
$db->exec('CREATE TABLE leituras_sem_passagem (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, carregamento_id INTEGER,
    barcode TEXT, no_read INTEGER, motivo TEXT, captured_at TEXT, user_id INTEGER, event_uuid TEXT UNIQUE)');
$primeira = trace_reader_register_stopped_capture($db, 3, 7, '', true, 230_000, null, 'aaaaaaaa-0000-4000-8000-000000000001');
$reenvio = trace_reader_register_stopped_capture($db, 3, 7, '', true, 230_000, null, 'aaaaaaaa-0000-4000-8000-000000000001');
$codigo = trace_reader_register_stopped_capture($db, 3, 7, '7898250782141', false, 231_000, 5, 'aaaaaaaa-0000-4000-8000-000000000002');
confere($primeira['duplicate'] === false && $primeira['id'] > 0, 'O ERROR com a esteira parada é guardado.');
confere($reenvio === ['id' => $primeira['id'], 'duplicate' => true], 'O reenvio com o mesmo identificador não duplica.');
$linhas = $db->query('SELECT barcode, no_read, motivo, captured_at FROM leituras_sem_passagem ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
confere(count($linhas) === 2 && $codigo['duplicate'] === false, 'Cada captura fica uma vez em leituras sem passagem.');
confere($linhas[0]['barcode'] === null && (int) $linhas[0]['no_read'] === 1 && $linhas[0]['motivo'] === 'ESTEIRA_PARADA', 'ERROR fica sem código, como falha.');
confere($linhas[1]['barcode'] === '7898250782141' && $linhas[1]['captured_at'] === '1970-01-01 00:03:51.000', 'O código e a hora da captura (UTC) ficam registrados.');

// Parada da meta sem atraso no modo leitor; os outros modos mantêm o atraso.
$agora = (int) round(microtime(true) * 1000);
confere(trace_goal_stop_release_in_ms($agora, $agora) === 0, 'Modo leitor: a parada da meta vai ao CLP na hora.');
putenv('TRACE_SCANNER_LINK_MODE=sequencial');
confere(trace_goal_stop_release_in_ms($agora, $agora) === trace_scanner_timing()['goal_stop_delay_ms']
    && trace_scanner_timing()['goal_stop_delay_ms'] > 0, 'Modo sequencial: a parada continua esperando a saca chegar ao leitor.');
putenv('TRACE_SCANNER_LINK_MODE=leitor');

// Ligações no código dos endpoints.
$raiz = __DIR__ . '/../servidor/api/operacoes';
$leitura = (string) file_get_contents("$raiz/leituras.php");
$sensor = (string) file_get_contents("$raiz/sensor_eventos.php");
$relatorio = (string) file_get_contents(__DIR__ . '/../servidor/api/relatorios/relatorio_auditoria.php');
$keyence = (string) file_get_contents(__DIR__ . '/../servidor/api/keyence_worker.php');
confere(str_contains($leitura, '$readerCountsMode = trace_scanner_link_mode() === "leitor"'), 'A leitura reconhece o modo leitor.');
confere(preg_match('/if \(\$readerCountsMode && \(\$readerOutsideOperation\s*\|\| trace_reader_capture_while_stopped\(.*?trace_reader_register_stopped_capture\(.*?"sem_passagem" => true/s', $leitura) === 1,
    'Captura com a esteira parada vai para leituras sem passagem com o identificador da leitura.');
// Emergência (ou carga fora da operação): no modo leitor o resultado fica em
// leituras sem passagem em vez de 423/409 sem registro; os outros modos não mudam.
$parada = (int) strpos($leitura, '$readerOutsideOperation = $readerCountsMode');
confere($parada > 0 && $parada < (int) strpos($leitura, 'if ($loading["state"] === "EMERGENCIA") {')
    && $parada < (int) strpos($leitura, 'Leitura ignorada: a esteira está em')
    && str_contains($leitura, '&& !in_array($loading["state"], ["CARREGANDO", "FINALIZANDO", "PAUSADO", "FINALIZADO"], true);'),
    'Modo leitor: captura com a carga em emergência é registrada como esteira parada antes do 423.');
confere(str_contains($leitura, "Contagem bloqueada: a máquina está em emergência.") && str_contains($leitura, "423,"),
    'Os outros modos continuam recusando a leitura na emergência (423).');
confere(!str_contains($leitura, 'A esteira está parada; só é aceita a leitura que corresponde a uma passagem já detectada pelo sensor."],
            409,
        );
    }
    $readerEventUuid'), 'O modo leitor não recusa mais a saca lida com a carga PAUSADO.');
confere(preg_match('/if \(\$readerCountsMode\) \{.*?INSERT INTO eventos_sensor.*?"SENSOR_EVENTO_RECEBIDO"/s', $leitura) === 1,
    'Cada resultado do leitor cria a própria passagem e a envia ao Central antes da leitura.');
confere(str_contains($leitura, 'if (!$readerCountsMode && ($barcode !== "" || $noRead)'), 'No modo leitor não há espera nem vínculo com pulso.');
confere(str_contains($leitura, '$errorUpgrade === null && !$readerCountsMode) {'), 'A conferência de janela do pulso não vale no modo leitor.');
confere(str_contains($leitura, '|| $readerCountsMode)) {') && str_contains($leitura, '"excesso" => $readerExcess,'),
    'Meta avaliada a cada saca do leitor (também a excedente) e excesso avisado na resposta.');
$registro = substr($sensor, (int) strpos($sensor, 'if ($action !== "REGISTER_EVENT")'));
$ramoLeitor = (int) strpos($registro, 'if (trace_scanner_link_mode() === "leitor") {');
confere($ramoLeitor > 0 && $ramoLeitor < (int) strpos($registro, 'INSERT INTO eventos_sensor')
    && $ramoLeitor < (int) strpos($registro, '$goal = trace_loading_goal_check(')
    && str_contains($registro, 'trace_reader_conference_pulse_record('),
    'No modo leitor o pulso M2052 vai só para a conferência, antes de virar passagem ou avaliar a meta.');
confere(str_contains($relatorio, 'Pulsos do CLP (conferência): {$conferencePulses} · Sacas do leitor: {$readerBags}'),
    'O relatório mostra a linha de conferência pulsos x sacas.');
confere(str_contains($keyence, '"reader_counts" => $readerCounts,'), 'O STATUS avisa o keyence-worker para não esperar pulso.');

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
