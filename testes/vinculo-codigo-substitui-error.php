<?php
declare(strict_types=1);

// "Código válido prevalece sobre ERROR na mesma saca": o leitor redispara na
// mesma saca e manda ERROR e, centenas de ms depois, o código. Sem passagem em
// aberto, o código troca o ERROR da passagem mais recente na mesma leitura.
// Também cobre: mesmo código lido duas vezes, código antes da passagem,
// mesmo código em duas sacas seguidas e ERROR depois do código.
require __DIR__ . '/../servidor/api/operacoes/vinculo_leitor.php';
require __DIR__ . '/../servidor/src/Aplicacao/ClassificadorLeitura.php';
date_default_timezone_set('America/Sao_Paulo');
putenv('TRACE_SENSOR_TO_READER_DISTANCE_M=0.125');
putenv('TRACE_SCANNER_NO_READ_TIMEOUT_MS=1500');
putenv('TRACE_SCANNER_LINK_MODE=sequencial'); // este teste cobre o modo sequencial (o padrão agora é o PDV)
putenv('TRACE_SCANNER_VALID_REPLACES_ERROR');
putenv('TRACE_SCANNER_PULSE_BEFORE_READ_TOLERANCE_MS');

const EMPRESA = 7;
const CARREGAMENTO = 1;
const DALA = 1;

function banco(): PDO
{
    $db = class_exists(PDO\Sqlite::class) ? new PDO\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $fn = method_exists($db, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
    $db->$fn('UNIX_TIMESTAMP', static fn(string $date): float => (float) (new DateTimeImmutable($date, new DateTimeZone('UTC')))->format('U.u'));
    $db->$fn('FROM_UNIXTIME', static fn(float $seconds): string => (new DateTimeImmutable('@' . sprintf('%.3F', $seconds)))->format('Y-m-d H:i:s.v'));
    $db->exec('CREATE TABLE eventos_sensor (id INTEGER, carregamento_id INTEGER, equipment_id INTEGER, device_detected_at TEXT, detected_at TEXT, modbus_passage_from_epoch_ms INTEGER)');
    $db->exec('CREATE TABLE leituras (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, carregamento_id INTEGER, sensor_event_id INTEGER UNIQUE, product_id INTEGER, barcode TEXT, result TEXT, conta_na_meta INTEGER)');
    $db->exec('CREATE TABLE vinculos_disparo_leitor (id INTEGER PRIMARY KEY AUTOINCREMENT, carregamento_id INTEGER, sensor_event_id INTEGER UNIQUE, offset_ms INTEGER)');
    $db->exec('CREATE TABLE logs_auditoria (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, metadata TEXT)');
    $db->exec('CREATE TABLE ocorrencias (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, carregamento_id INTEGER, type TEXT, quantity INTEGER DEFAULT 1, description TEXT)');
    $db->exec('CREATE TABLE solicitacoes_imagens_evidencia (id INTEGER PRIMARY KEY AUTOINCREMENT, sensor_event_id INTEGER UNIQUE, carregamento_id INTEGER, reason TEXT, status TEXT, error_message TEXT)');
    return $db;
}

/** Passagem vista pelo sensor em $epochMs (fuso do PHP); pulso 20 ms antes; servidor recebe 30 ms depois (UTC). */
function passagem(PDO $db, int $id, int $epochMs, int $carregamento = CARREGAMENTO): void
{
    $servidor = (new DateTimeImmutable('@' . sprintf('%.3F', ($epochMs + 30) / 1000)))->format('Y-m-d H:i:s.v');
    $db->prepare('INSERT INTO eventos_sensor VALUES (?, ?, ?, ?, ?, ?)')->execute([
        $id, $carregamento, DALA, trace_epoch_ms_to_sql_datetime($epochMs), $servidor, $epochMs - 20,
    ]);
}

/** Grava a leitura como leituras.php (ERROR) ou sensor_eventos.php FINALIZE_EXPIRED (prazo) gravam. */
function grava(PDO $db, int $passagem, string $origem, ?string $codigo = null, ?int $produto = null): int
{
    $resultado = $origem === 'codigo' ? 'VALIDO' : 'SEM_LEITURA';
    $db->prepare('INSERT INTO leituras (company_id, carregamento_id, sensor_event_id, product_id, barcode, result, conta_na_meta) VALUES (?, ?, ?, ?, ?, ?, 1)')
        ->execute([EMPRESA, CARREGAMENTO, $passagem, $produto, $codigo, $resultado]);
    $leitura = (int) $db->lastInsertId();
    $metadata = match ($origem) {
        'error' => ['carregamento_id' => CARREGAMENTO, 'result' => 'SEM_LEITURA', 'barcode' => '', 'no_read' => true, 'correlation_id' => 'x'],
        'prazo' => ['carregamento_id' => CARREGAMENTO, 'sensor_event_id' => $passagem, 'result' => 'SEM_LEITURA', 'source' => 'sensor_timeout'],
        default => ['carregamento_id' => CARREGAMENTO, 'result' => 'VALIDO', 'barcode' => $codigo, 'no_read' => false],
    };
    $db->prepare("INSERT INTO logs_auditoria (company_id, action, entity_type, entity_id, metadata) VALUES (?, 'LEITURA_REGISTRADA', 'leitura', ?, ?)")
        ->execute([EMPRESA, $leitura, json_encode($metadata)]);
    if ($origem !== 'codigo') {
        $db->prepare("INSERT INTO ocorrencias (company_id, carregamento_id, type, description) VALUES (?, ?, 'FALHA_SEM_LEITURA', 'Saco detectado pelo sensor sem código de barras válido.')")
            ->execute([EMPRESA, CARREGAMENTO]);
        $ocorrencia = (int) $db->lastInsertId();
        $db->prepare("INSERT INTO logs_auditoria (company_id, action, entity_type, entity_id, metadata) VALUES (?, 'FALHA_SEM_LEITURA', 'ocorrencia', ?, ?)")
            ->execute([EMPRESA, $ocorrencia, json_encode(['carregamento_id' => CARREGAMENTO, 'leitura_id' => $leitura])]);
        $db->prepare("INSERT INTO solicitacoes_imagens_evidencia (sensor_event_id, carregamento_id, reason, status) VALUES (?, ?, 'SEM_LEITURA', 'PENDENTE')")
            ->execute([$passagem, CARREGAMENTO]);
    }
    return $leitura;
}

/** Fluxo do leituras.php para um código: passagem em aberto, senão substituição do ERROR, senão 409. */
function codigo(PDO $db, int $capturaMs): array
{
    $match = trace_scanner_event_match($db, CARREGAMENTO, DALA, $capturaMs);
    if ($match['best'] !== null) {
        return ['passagem', $match['best']['sensor_event_id']];
    }
    if ($match['candidates'] === []) {
        $troca = trace_scanner_error_upgrade_candidate($db, EMPRESA, CARREGAMENTO, DALA, $capturaMs, true);
        if ($troca !== null) {
            return ['substitui', $troca['sensor_event_id'], $troca];
        }
    }
    return ['sem_passagem', null];
}

function linha(PDO $db, string $sql, array $params = []): array|false
{
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->fetch(PDO::FETCH_ASSOC);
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
$janela = trace_scanner_timing()['no_read_deadline_ms'] + 3000;

// --- Chave de ambiente e origem do SEM_LEITURA --------------------------------
confere(trace_scanner_valid_replaces_error_enabled(), 'Sem configuração a substituição fica ligada.');
putenv('TRACE_SCANNER_VALID_REPLACES_ERROR=0');
confere(!trace_scanner_valid_replaces_error_enabled(), 'TRACE_SCANNER_VALID_REPLACES_ERROR=0 desliga.');
putenv('TRACE_SCANNER_VALID_REPLACES_ERROR=1');
confere(trace_scanner_valid_replaces_error_enabled(), 'TRACE_SCANNER_VALID_REPLACES_ERROR=1 liga.');
putenv('TRACE_SCANNER_VALID_REPLACES_ERROR');

confere(trace_scanner_reading_came_from_reader_error('{"result":"SEM_LEITURA","barcode":"","no_read":true}'), 'LEITURA_REGISTRADA com no_read=true é ERROR do leitor.');
confere(!trace_scanner_reading_came_from_reader_error('{"result":"SEM_LEITURA","source":"sensor_timeout"}'), 'SEM_LEITURA do prazo de segurança não é ERROR do leitor.');
confere(!trace_scanner_reading_came_from_reader_error('{"result":"SEM_LEITURA","barcode":"123","no_read":false}'), 'Código sem catálogo gravado como SEM_LEITURA não é ERROR.');
confere(!trace_scanner_reading_came_from_reader_error(false), 'Sem auditoria não se presume ERROR.');

// --- Decisão pura -----------------------------------------------------------
$ultima = ['sensor_event_id' => 9, 'detected_at_epoch_ms' => $base, 'pulse_start_epoch_ms' => $base - 20];
$erro = ['result' => 'SEM_LEITURA', 'barcode' => null, 'product_id' => null];
$decide = static fn (array $mudancas = []): array => trace_scanner_error_upgrade_decision(...array_merge([
    'mode' => 'sequencial', 'enabled' => true, 'barcodePresent' => true, 'openPassageFound' => false,
    'latestPassage' => $ultima, 'reading' => $erro, 'readerError' => true,
    'scanObservedAtMs' => $base + 300, 'windowMs' => $janela, 'pulseBeforeReadToleranceMs' => 300,
], $mudancas));
confere($decide()['upgrade'], 'ERROR + código 300 ms depois, sem passagem em aberto: substitui.');
confere($decide(['mode' => 'leitura_antes_do_pulso', 'scanObservedAtMs' => $base + 200])['upgrade'], 'No modo leitura_antes_do_pulso também substitui (pulso dentro da tolerância).');
confere($decide(['mode' => 'janela'])['reason'] === 'modo_janela', 'Modo janela não muda.');
confere($decide(['enabled' => false])['reason'] === 'desligado', 'Chave desligada não substitui.');
confere($decide(['openPassageFound' => true])['reason'] === 'passagem_em_aberto', 'Com passagem em aberto vale a regra normal.');
confere($decide(['barcodePresent' => false])['reason'] === 'sem_codigo', 'ERROR nunca substitui nada.');
confere($decide(['readerError' => false])['reason'] === 'sem_leitura_pelo_prazo', 'SEM_LEITURA do prazo não é substituído.');
confere($decide(['reading' => ['result' => 'VALIDO', 'barcode' => '789', 'product_id' => 3]])['reason'] === 'passagem_sem_error', 'Código já gravado nunca é sobrescrito.');
confere($decide(['reading' => ['result' => 'PRODUTO_INCORRETO', 'barcode' => '789', 'product_id' => null]])['reason'] === 'passagem_sem_error', 'PRODUTO_INCORRETO nunca é sobrescrito.');
confere($decide(['reading' => null])['reason'] === 'sem_passagem_com_leitura', 'Passagem sem leitura não é substituição.');
confere($decide(['scanObservedAtMs' => $base + $janela + 1])['reason'] === 'fora_do_prazo', 'Fora do prazo de segurança não substitui.');
confere($decide(['scanObservedAtMs' => $base + $janela])['upgrade'], 'No limite do prazo ainda substitui.');
confere($decide(['scanObservedAtMs' => $base - 100])['reason'] === 'codigo_antes_da_passagem', 'Sequencial: código anterior ao pulso não é daquela saca.');
confere($decide(['mode' => 'leitura_antes_do_pulso', 'scanObservedAtMs' => $base - 100])['upgrade'], 'Antes do pulso: código capturado antes do pulso é da própria saca.');
confere($decide(['mode' => 'leitura_antes_do_pulso', 'scanObservedAtMs' => $base - 20 + 300])['reason'] === 'codigo_de_outra_saca', 'Antes do pulso: pulso 300 ms antes da captura já é da saca anterior.');

// --- Classificação: o ERROR substituído não ocupa a meta --------------------
confere(trace_scanner_sem_leitura_count_without_replaced_error(1, ['conta_na_meta' => 1]) === 0, 'O ERROR substituído sai da contagem SEM_LEITURA.');
confere(trace_scanner_sem_leitura_count_without_replaced_error(1, ['conta_na_meta' => 0]) === 1, 'ERROR fora da meta não mexe na contagem.');
confere(trace_scanner_sem_leitura_count_without_replaced_error(2, null) === 2, 'Sem substituição a contagem não muda.');
$classificador = new App\Aplicacao\ClassificadorLeitura();
// Romaneio de 1 saca; o ERROR da própria saca ocupou a vaga. Sem o ajuste, o
// código dela viraria PRODUTO_INCORRETO (meta já atingida) e pararia a esteira.
$semAjuste = $classificador->classificar(true, 5, 1, 0, 1, 0, false, 0, 1);
$comAjuste = $classificador->classificar(true, 5, 1, 0, 1, 0, false, 0, trace_scanner_sem_leitura_count_without_replaced_error(1, ['conta_na_meta' => 1]));
confere($semAjuste['result'] === 'PRODUTO_INCORRETO' && $comAjuste['result'] === 'VALIDO', 'O código que substitui o ERROR é classificado como se tivesse chegado antes dele.');
confere($classificador->classificar(true, 5, 0, 0, 1, 0, false, 0, 0)['result'] === 'PRODUTO_INCORRETO', 'Produto fora do romaneio continua PRODUTO_INCORRETO na substituição.');

// --- Banco: ERROR e código da mesma saca (sequencial) -----------------------
$db = banco();
passagem($db, 1, $base);
$sacaAnterior = grava($db, 1, 'codigo', '7898250782479', 5);
passagem($db, 2, $base + 1000);
confere(trace_scanner_event_match($db, CARREGAMENTO, DALA, $base + 1000 + 900, false, true)['best']['sensor_event_id'] === 2, 'O ERROR (1º disparo) vai para a passagem em aberto.');
$erroId = grava($db, 2, 'error');
$resultado = codigo($db, $base + 1000 + 900 + 300);
confere($resultado[0] === 'substitui' && $resultado[1] === 2, 'O código 300 ms depois do ERROR vai para a mesma passagem.');
confere($resultado[2]['reading_id'] === $erroId && $resultado[2]['conta_na_meta'] === 1, 'A substituição aponta a leitura do ERROR.');
$aplicado = trace_scanner_apply_error_upgrade($db, EMPRESA, CARREGAMENTO, $erroId, 2, 5, '7898250782479', 'VALIDO', true, true);
confere($aplicado['replaced'] && $aplicado['discarded_evidence_requests'] === 1, 'A leitura é trocada e a foto pendente descartada.');
$leitura = linha($db, 'SELECT * FROM leituras WHERE id = ?', [$erroId]);
confere($leitura['sensor_event_id'] === 2 && $leitura['result'] === 'VALIDO' && $leitura['barcode'] === '7898250782479'
    && $leitura['product_id'] === 5 && $leitura['conta_na_meta'] === 1, 'Mesma leitura, mesma passagem, agora VALIDO com produto.');
confere((int) linha($db, 'SELECT COUNT(*) AS n FROM leituras')['n'] === 2, 'Nenhuma leitura nova é criada: duas sacas, duas leituras.');
$foto = linha($db, 'SELECT status, error_message FROM solicitacoes_imagens_evidencia WHERE sensor_event_id = 2');
confere($foto['status'] === 'DESCARTADA' && str_contains($foto['error_message'], 'ERROR substituído por código válido'), 'Pedido de foto do ERROR fica DESCARTADA com a nota.');
$ocorrencia = linha($db, 'SELECT type, description FROM ocorrencias');
confere($ocorrencia['type'] === 'LEITURA_ERRO_SUBSTITUIDA' && str_contains($ocorrencia['description'], 'ERROR substituído'), 'A ocorrência FALHA_SEM_LEITURA do ERROR perde o alarme e guarda a nota.');
confere($aplicado['neutralized_occurrence_ids'] === [1], 'A ocorrência neutralizada é informada para a auditoria.');
// (d) ERROR repetido depois do código: não há passagem em aberto e não sobrescreve.
confere(codigo($db, $base + 1000 + 900 + 500)[0] === 'sem_passagem', 'Um código repetido depois da troca não conta de novo.');
$repetido = trace_scanner_apply_error_upgrade($db, EMPRESA, CARREGAMENTO, $erroId, 2, 5, '7898250782479', 'VALIDO', true, true);
confere(!$repetido['replaced'], 'A guarda do UPDATE impede trocar uma leitura que já tem código.');
$match = trace_scanner_event_match($db, CARREGAMENTO, DALA, $base + 1000 + 900 + 600, false, true);
confere($match['best'] === null, 'ERROR depois do código da mesma saca não acha passagem (vai para leituras sem passagem).');
confere(linha($db, 'SELECT result FROM leituras WHERE id = ?', [$erroId])['result'] === 'VALIDO', 'O código continua lá.');
confere(linha($db, 'SELECT result FROM leituras WHERE id = ?', [$sacaAnterior])['result'] === 'VALIDO', 'A saca anterior não é tocada.');

// PRODUTO_INCORRETO na troca: a foto não é descartada (vira evidência de produto incorreto).
$db = banco();
passagem($db, 1, $base);
$erroId = grava($db, 1, 'error');
$aplicado = trace_scanner_apply_error_upgrade($db, EMPRESA, CARREGAMENTO, $erroId, 1, null, '7891234567895', 'PRODUTO_INCORRETO', false, false);
confere($aplicado['replaced'] && $aplicado['discarded_evidence_requests'] === 0, 'PRODUTO_INCORRETO mantém o pedido de foto.');
confere(linha($db, 'SELECT status FROM solicitacoes_imagens_evidencia')['status'] === 'PENDENTE', 'O pedido segue pendente para a foto do produto incorreto.');
confere(linha($db, 'SELECT conta_na_meta FROM leituras')['conta_na_meta'] === 0, 'PRODUTO_INCORRETO sai da meta como numa leitura normal.');

// Foto já capturada (a pasta da Keyence é lida a cada 1 s e o código chegou
// depois): a solicitação também vira DESCARTADA. A foto fica no arquivo, mas
// sai do relatório; antes ela ficava SEM_LEITURA numa saca VALIDO e o PDF falhava.
$db = banco();
passagem($db, 1, $base);
$erroId = grava($db, 1, 'error');
$db->exec("UPDATE solicitacoes_imagens_evidencia SET status = 'CAPTURADA'");
$aplicado = trace_scanner_apply_error_upgrade($db, EMPRESA, CARREGAMENTO, $erroId, 1, 5, '7898250782479', 'VALIDO', true, true);
confere($aplicado['replaced'] && $aplicado['discarded_evidence_requests'] === 1
    && linha($db, 'SELECT status FROM solicitacoes_imagens_evidencia')['status'] === 'DESCARTADA', 'Foto já capturada do ERROR substituído é descartada.');
$relatorio = (string) file_get_contents(__DIR__ . '/../servidor/api/relatorios/relatorio_auditoria.php');
confere(str_contains($relatorio, "AND (r.id IS NULL OR r.status <> 'DESCARTADA')"), 'O relatório não anexa foto de solicitação descartada.');

// Código primeiro e depois ERROR (ordem inversa do redisparo).
$db = banco();
passagem($db, 1, $base);
confere(codigo($db, $base + 900) === ['passagem', 1], 'O código vai para a passagem em aberto.');
grava($db, 1, 'codigo', '7898250782479', 5);
$match = trace_scanner_event_match($db, CARREGAMENTO, DALA, $base + 1200, false, true);
confere($match['best'] === null, 'O ERROR que vem depois do código da mesma saca não acha passagem e não sobrescreve.');

// SEM_LEITURA pelo prazo de segurança não é substituído.
$db = banco();
passagem($db, 1, $base);
grava($db, 1, 'prazo');
confere(codigo($db, $base + 4000)[0] === 'sem_passagem', 'O SEM_LEITURA do FINALIZE_EXPIRED não recebe código atrasado.');

// Passagem mais nova já entrou: sem troca (o código vai para ela pela fila).
$db = banco();
passagem($db, 1, $base);
grava($db, 1, 'error');
passagem($db, 2, $base + 700);
confere(codigo($db, $base + 1000) === ['passagem', 2], 'Com passagem nova em aberto vale a fila; o ERROR anterior não é trocado.');
grava($db, 2, 'codigo', '7898250782479', 5);
confere(codigo($db, $base + 1200)[0] === 'sem_passagem', 'O ERROR que não é da passagem mais recente nunca é trocado.');

// Fora do prazo de segurança da passagem.
$db = banco();
passagem($db, 1, $base);
grava($db, 1, 'error');
confere(codigo($db, $base + $janela + 50)[0] === 'sem_passagem', 'Código depois do prazo não troca o ERROR.');

// Chave desligada: volta ao comportamento anterior.
$db = banco();
passagem($db, 1, $base);
grava($db, 1, 'error');
putenv('TRACE_SCANNER_VALID_REPLACES_ERROR=0');
confere(codigo($db, $base + 1200)[0] === 'sem_passagem', 'TRACE_SCANNER_VALID_REPLACES_ERROR=0: o código vira leitura sem passagem como antes.');
putenv('TRACE_SCANNER_VALID_REPLACES_ERROR');
putenv('TRACE_SCANNER_LINK_MODE=janela');
confere(trace_scanner_error_upgrade_candidate($db, EMPRESA, CARREGAMENTO, DALA, $base + 1200, true) === null, 'Modo janela não substitui.');
putenv('TRACE_SCANNER_LINK_MODE=sequencial'); // este teste cobre o modo sequencial (o padrão agora é o PDV)
confere(codigo($db, $base + 1200)[0] === 'substitui', 'Religada, a mesma situação substitui.');
confere(trace_scanner_error_upgrade_candidate($db, EMPRESA, 2, DALA, $base + 1200, true) === null, 'Outro carregamento não enxerga a passagem.');
confere(trace_scanner_error_upgrade_candidate($db, 99, CARREGAMENTO, DALA, $base + 1200, true) === null, 'Outra empresa não enxerga a leitura.');

// (a) Mesmo código lido duas vezes na mesma saca: a 2ª não conta.
$db = banco();
passagem($db, 1, $base);
confere(codigo($db, $base + 900) === ['passagem', 1], '1ª leitura do código vai para a saca.');
grava($db, 1, 'codigo', '7898250782479', 5);
confere(codigo($db, $base + 1150)[0] === 'sem_passagem', '2ª leitura do mesmo código na mesma saca vira leitura sem passagem (não conta).');

// (b) Código antes de a passagem chegar ao Trace: espera e depois liga.
$db = banco();
confere(codigo($db, $base + 900)[0] === 'sem_passagem', 'Sem passagem registrada o código espera (409).');
passagem($db, 1, $base);
confere(codigo($db, $base + 900) === ['passagem', 1], 'Quando a passagem chega, a nova tentativa liga o código.');

// (c) Mesmo código em duas sacas seguidas: duas passagens, duas leituras.
$db = banco();
passagem($db, 1, $base);
passagem($db, 2, $base + 1000);
confere(codigo($db, $base + 900) === ['passagem', 1], 'Saca 1 recebe o código.');
grava($db, 1, 'codigo', '7898250782479', 5);
confere(codigo($db, $base + 1900) === ['passagem', 2], 'Saca 2 com o mesmo código recebe a própria passagem (não é fundida).');
grava($db, 2, 'codigo', '7898250782479', 5);
confere((int) linha($db, "SELECT COUNT(*) AS n FROM leituras WHERE result = 'VALIDO'")['n'] === 2, 'Duas sacas com o mesmo código contam duas.');

// --- Modo leitura_antes_do_pulso -------------------------------------------
putenv('TRACE_SCANNER_LINK_MODE=leitura_antes_do_pulso');
// Redisparo na bancada: ERROR, código 250 ms depois, pulso depois dos dois.
$db = banco();
$errorCaptura = $base;
passagem($db, 1, $base + 400);
confere(trace_scanner_event_match($db, CARREGAMENTO, DALA, $errorCaptura, false, true)['best']['sensor_event_id'] === 1, 'O ERROR vai para o pulso seguinte.');
$erroId = grava($db, 1, 'error');
$resultado = codigo($db, $base + 250);
confere($resultado[0] === 'substitui' && $resultado[1] === 1, 'Antes do pulso: o código do redisparo troca o ERROR da mesma saca.');
// Saca seguinte: o código chega antes do próprio pulso e NÃO pode tomar o ERROR anterior.
$db = banco();
passagem($db, 1, $base + 400);
grava($db, 1, 'error');
confere(codigo($db, $base + 1000)[0] === 'sem_passagem', 'Antes do pulso: o código da saca seguinte espera o próprio pulso, não troca o ERROR anterior.');
passagem($db, 2, $base + 1400);
confere(codigo($db, $base + 1000) === ['passagem', 2], 'Antes do pulso: com o pulso dela, o código liga à saca seguinte.');
putenv('TRACE_SCANNER_LINK_MODE=sequencial'); // este teste cobre o modo sequencial (o padrão agora é o PDV)

echo "OK vinculo-codigo-substitui-error ({$verificacoes} verificações)\n";
