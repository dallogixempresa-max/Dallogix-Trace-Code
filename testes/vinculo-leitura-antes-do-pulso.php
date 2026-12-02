<?php
declare(strict_types=1);

// Modo leitura_antes_do_pulso: o CLP dá o pulso do M2052 só depois que a saca
// sai da área de leitura. O resultado (código ou ERROR) chega ANTES do pulso.
require __DIR__ . '/../servidor/api/operacoes/vinculo_leitor.php';
date_default_timezone_set('America/Sao_Paulo');
putenv('TRACE_SENSOR_TO_READER_DISTANCE_M=0.125');
putenv('TRACE_SCANNER_NO_READ_TIMEOUT_MS=1500');

function banco(): PDO
{
    $db = class_exists(PDO\Sqlite::class) ? new PDO\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
    $fn = method_exists($db, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
    $db->$fn('UNIX_TIMESTAMP', static fn(string $date): float => (float) (new DateTimeImmutable($date, new DateTimeZone('UTC')))->format('U.u'));
    $db->$fn('FROM_UNIXTIME', static fn(float $seconds): string => (new DateTimeImmutable('@' . sprintf('%.3F', $seconds)))->format('Y-m-d H:i:s.v'));
    $db->exec('CREATE TABLE eventos_sensor (id INTEGER, carregamento_id INTEGER, equipment_id INTEGER, device_detected_at TEXT, detected_at TEXT, modbus_passage_from_epoch_ms INTEGER)');
    $db->exec('CREATE TABLE leituras (sensor_event_id INTEGER UNIQUE, result TEXT)');
    $db->exec('CREATE TABLE vinculos_disparo_leitor (id INTEGER PRIMARY KEY AUTOINCREMENT, carregamento_id INTEGER, sensor_event_id INTEGER UNIQUE, offset_ms INTEGER)');
    return $db;
}

/** Pulso M2052 que começa em $pulsoMs; o gateway detecta 20 ms depois e o servidor recebe 30 ms depois. */
function pulso(PDO $db, int $id, int $pulsoMs): void
{
    $detectado = $pulsoMs + 20;
    $servidor = (new DateTimeImmutable('@' . sprintf('%.3F', ($detectado + 30) / 1000)))->format('Y-m-d H:i:s.v');
    $db->prepare('INSERT INTO eventos_sensor VALUES (?, 1, 1, ?, ?, ?)')->execute([
        $id,
        trace_epoch_ms_to_sql_datetime($detectado),
        $servidor,
        $pulsoMs,
    ]);
}

/** O resultado ligado à passagem é gravado (como leituras.php faz). */
function registra(PDO $db, int $passagem, string $resultado = 'VALIDO'): void
{
    $db->prepare('INSERT INTO leituras VALUES (?, ?)')->execute([$passagem, $resultado]);
}

/** Tenta ligar o resultado capturado em $capturaMs; liga e grava quando acha a passagem. */
function liga(PDO $db, int $capturaMs, bool $erro = false, ?int $tempoLeituraMs = null): ?int
{
    $match = trace_scanner_event_match($db, 1, 1, $capturaMs, false, $erro, $tempoLeituraMs);
    if ($match['ambiguous'] || $match['link_rule'] !== 'LEITURA_ANTES_DO_PULSO') {
        throw new RuntimeException('O modo leitura_antes_do_pulso nunca recusa como ambígua.');
    }
    $id = $match['best']['sensor_event_id'] ?? null;
    if ($id !== null) {
        registra($db, $id, $erro ? 'ERRO' : 'VALIDO');
    }
    return $id;
}

$verificacoes = 0;
function confere(bool $ok, string $mensagem): void
{
    global $verificacoes;
    if (!$ok) {
        throw new RuntimeException($mensagem);
    }
    $verificacoes++;
}

$base = 1795116546000;

// Configuração: aceita hífen e maiúsculas; sem a chave continua a fila sequencial.
putenv('TRACE_SCANNER_LINK_MODE');
confere(trace_scanner_link_mode() === 'sequencial', 'Sem configuração o padrão continua sequencial.');
confere(trace_scanner_association_wait_ms() === 3000, 'Fora do modo novo a tela continua esperando 3 s.');
putenv('TRACE_SCANNER_LINK_MODE=Leitura-Antes-Do-Pulso');
confere(trace_scanner_link_mode() === 'leitura_antes_do_pulso', 'O modo novo aceita hífen e maiúsculas.');
confere(trace_scanner_association_wait_ms() > 3000, 'No modo novo a tela espera mais que 3 s pelo pulso.');

// 1) Ordem normal: o código chega antes do pulso da própria saca.
$db = banco();
confere(liga($db, $base) === null, 'Antes do pulso o resultado espera (a tela tenta de novo).');
pulso($db, 1, $base + 800);
confere(liga($db, $base) === 1, 'Quando o pulso chega, o código vai para a passagem com pulso depois da captura.');

// 2) Pulso anterior à captura nunca recebe o resultado (saca que saiu sem resultado).
$db = banco();
pulso($db, 1, $base - 800);
confere(liga($db, $base) === null, 'Pulso anterior à captura não recebe o código da saca seguinte.');
pulso($db, 2, $base + 700);
confere(liga($db, $base) === 2, 'O código vai para o pulso da própria saca, não para a anterior em aberto.');

// 3) ERROR: falha de leitura também é ligada ao pulso seguinte e conta como resultado.
$db = banco();
pulso($db, 1, $base + 600);
confere(liga($db, $base, true) === 1, 'O ERROR é ligado ao pulso da própria saca.');
pulso($db, 2, $base + 1600);
confere(liga($db, $base + 1000) === 2, 'Depois de um ERROR a saca seguinte recebe o próprio código.');

// 4) Vários resultados antes de um pulso (leitor redisparando na mesma saca):
//    o pulso fecha a saca com o 1º; os seguintes são absorvidos por ela e nunca
//    pulam para o pulso seguinte ("recebe o pulso, apaga e espera o outro").
$db = banco();
pulso($db, 1, $base + 900);
pulso($db, 2, $base + 1500);
confere(liga($db, $base) === 1, 'O 1º resultado fica com o 1º pulso.');
$m = trace_scanner_event_match($db, 1, 1, $base + 400);
confere($m['best'] === null && ($m['absorbed_by']['sensor_event_id'] ?? null) === 1, 'O 2º resultado da mesma saca é absorvido pelo 1º pulso e não vai para o 2º.');
$m = trace_scanner_event_match($db, 1, 1, $base + 1250);
confere(($m['best']['sensor_event_id'] ?? null) === 2, 'Resultado capturado mais de 300 ms depois do 1º pulso vai para o 2º.');

// 5) Pulso sem leitura (pulso extra do CLP, ex.: 2 pulsos por saca): fica sem
//    resultado (o FINALIZE_EXPIRED o registra como pulso extra, sem contar) e
//    não rouba o código da saca seguinte.
$db = banco();
pulso($db, 1, $base + 500);
pulso($db, 2, $base + 1500);
confere(liga($db, $base + 1000) === 2, 'A leitura da 2ª saca não vai para o pulso anterior à captura.');
$aberto = $db->query('SELECT COUNT(*) FROM eventos_sensor s WHERE NOT EXISTS (SELECT 1 FROM leituras l WHERE l.sensor_event_id = s.id)')->fetchColumn();
confere((int) $aberto === 1, 'O pulso sem leitura continua em aberto para virar pulso extra.');

// 5b) Bancada 16:21:57: pulso A antes da leitura, código, pulso B depois.
//     Com o código 504 ms antes de B e 0 ms de tolerância extra além da padrão,
//     o código fica com B; A vira pulso extra (não conta) -> 1 saca.
$db = banco();
pulso($db, 1, $base);            // pulso A (antes do código, fora da tolerância)
pulso($db, 2, $base + 504);      // pulso B
confere(liga($db, $base + 400) === 2, '2 pulsos por saca: o código fica com o pulso depois dele.');
$db = banco();
pulso($db, 1, $base);
pulso($db, 2, $base + 525);
// Bancada 16:22:00: pulso A 00,711, código 00,946, pulso B 01,236 (B recebeu um ERROR).
confere(liga($db, $base + 235) === 2, 'Sem tolerância, o código 235 ms depois do pulso A fica com o pulso B (depois dele); A vira extra.');
$m = trace_scanner_event_match($db, 1, 1, $base + 480, false, true);
confere($m['best'] === null && ($m['absorbed_by']['sensor_event_id'] ?? null) === 2, 'ERROR da mesma saca, antes do pulso B, é absorvido por B (já fechado com o código).');

// 5c) Mão parada na frente: ERROR a cada 0,1 s e pulso a cada 0,3 s. Cada pulso
//     que recebe um ERROR conta; os ERROR entre pulsos são absorvidos. (O CLP
//     precisa parar de pulsar enquanto o sensor está bloqueado para contar 1.)
$db = banco();
foreach ([1 => 300, 2 => 600, 3 => 900] as $id => $t) { pulso($db, $id, $base + $t); }
$ligadas = [];
foreach ([0, 100, 200, 400, 500, 700, 800] as $t) { $ligadas[] = liga($db, $base + $t, true); }
confere(array_values(array_filter($ligadas)) === [1, 2, 3], 'Rajada: cada pulso fica com no máximo 1 ERROR; os demais são absorvidos.');

// 6) Sacas de 30 cm e 60 cm a 0,7 m/s: o tempo da leitura ao pulso muda com o
//    tamanho da saca (o pulso vem 0,4 s depois do fim da saca), sem janela.
$db = banco();
$velocidade = 0.7;
$cursor = $base;
$sacas = [1 => 0.30, 2 => 0.60, 3 => 0.30, 4 => 0.60, 5 => 0.60, 6 => 0.30];
$capturas = [];
foreach ($sacas as $saca => $comprimento) {
    $passaMs = (int) round($comprimento / $velocidade * 1000);
    $capturas[$saca] = $cursor + 150;
    pulso($db, $saca, $cursor + $passaMs + 400);
    // Requisito desta regra: a leitura da saca seguinte vem depois do pulso desta.
    $cursor += $passaMs + 400 + 300;
}
foreach ($capturas as $saca => $captura) {
    confere(liga($db, $captura) === $saca, "Saca {$saca} ({$sacas[$saca]} m) recebe o próprio código.");
}

// 7) O tempo de leitura do Keyence ("código,0420") não muda o vínculo nesse modo.
$db = banco();
pulso($db, 1, $base + 900);
confere(liga($db, $base, false, 420) === 1, 'O tempo de leitura anexado continua aceito e não exige calibração.');
[$codigo, $tempo] = trace_split_scanner_read_time('7898250782479,0420');
confere($codigo === '7898250782479' && $tempo === 420, 'O sufixo de tempo de leitura continua separado do código.');

// 8) Pulso que chega depois do prazo de segurança não recebe aquele resultado.
$db = banco();
$prazo = trace_scanner_timing()['no_read_deadline_ms'] + 3000;
pulso($db, 1, $base + $prazo + 500);
confere(liga($db, $base) === null, 'Pulso além do prazo de segurança não recebe o resultado antigo.');

// 9) Bancada 02/12: o CLP pulsa junto com o resultado e o Wedge entrega o
//    código 10–25 ms DEPOIS do início do pulso. Com a tolerância ligada (300 ms) liga.
putenv('TRACE_SCANNER_PULSE_BEFORE_READ_TOLERANCE_MS=300');
$db = banco();
pulso($db, 1, $base - 19);
confere(liga($db, $base) === 1, 'Código 19 ms depois do início do pulso é ligado a ele.');
$db = banco();
pulso($db, 1, $base - 23);
confere(liga($db, $base) === 1, 'Código 23 ms depois do início do pulso é ligado a ele.');
putenv('TRACE_SCANNER_PULSE_BEFORE_READ_TOLERANCE_MS');
confere(trace_pulse_before_read_tolerance_ms() === 150, 'Sem configuração a tolerância é 150 ms (diferença de relógio tela x CLP).');
putenv('TRACE_SCANNER_PULSE_BEFORE_READ_TOLERANCE_MS=0');
$db = banco();
pulso($db, 1, $base - 19);
confere(liga($db, $base) === null, 'Com tolerância 0 vale a regra estrita (pulso depois da captura).');
putenv('TRACE_SCANNER_PULSE_BEFORE_READ_TOLERANCE_MS=300');

// 10) Dois sacos reais em sequência (~1 s), cada código chegando 10–25 ms
//     depois do próprio pulso: nenhum rouba o pulso do saco anterior.
$db = banco();
foreach ([1 => 0, 2 => 1000, 3 => 2050] as $saca => $offset) {
    pulso($db, $saca, $base + $offset);
}
confere(liga($db, $base + 15) === 1, 'Saco 1 (código 15 ms depois do pulso) fica com o próprio pulso.');
confere(liga($db, $base + 1000 + 22) === 2, 'Saco 2 fica com o próprio pulso, sem pegar o do saco 1.');
confere(liga($db, $base + 2050 + 10) === 3, 'Saco 3 fica com o próprio pulso.');
// Código antes do pulso (caso normal) continua valendo junto com a tolerância.
$db = banco();
pulso($db, 1, $base - 15);
pulso($db, 2, $base + 1000);
confere(liga($db, $base) === 1 && liga($db, $base + 600) === 2, 'Código antes do pulso e código logo depois do pulso convivem na ordem.');

putenv('TRACE_SCANNER_PULSE_BEFORE_READ_TOLERANCE_MS');

// 11) O modo sequencial não mudou: lá o código vai para o pulso ANTERIOR.
putenv('TRACE_SCANNER_LINK_MODE');
$db = banco();
pulso($db, 1, $base - 300);
pulso($db, 2, $base + 700);
$match = trace_scanner_event_match($db, 1, 1, $base);
confere($match['link_rule'] === 'SEQUENCIAL' && ($match['best']['sensor_event_id'] ?? null) === 1, 'No modo sequencial o código continua indo para a passagem anterior em aberto.');

echo "OK: vinculo-leitura-antes-do-pulso ({$verificacoes} verificações)" . PHP_EOL;
