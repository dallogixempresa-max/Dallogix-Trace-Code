<?php
declare(strict_types=1);

// Saca a mais ou fora do romaneio não soma na contagem nem por um instante.
// Executa as consultas reais de "sacas detectadas" (finalização por meta,
// resumo do carregamento e detalhe do romaneio) num banco em memória com:
// passagem válida, passagem de excesso já classificada, produto incorreto e um
// pulso M2052 ainda à espera do resultado do leitor (pode ser saca a mais).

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
    $db->exec('CREATE TABLE carregamentos (id INTEGER PRIMARY KEY, romaneio_id INTEGER, company_id INTEGER, equipment_id INTEGER)');
    $db->exec('CREATE TABLE romaneios (id INTEGER PRIMARY KEY, company_id INTEGER)');
    $db->exec('CREATE TABLE eventos_sensor (id INTEGER PRIMARY KEY, carregamento_id INTEGER, equipment_id INTEGER, conta_na_meta INTEGER)');
    $db->exec('CREATE TABLE leituras (id INTEGER PRIMARY KEY AUTOINCREMENT, sensor_event_id INTEGER UNIQUE, result TEXT, conta_na_meta INTEGER)');
    $db->exec('INSERT INTO romaneios VALUES (3, 9)');
    $db->exec('INSERT INTO carregamentos VALUES (7, 3, 9, 1)');
    // 1 e 2: sacas válidas. 3: saca a mais (VALIDO, não conta). 4: fora do
    // romaneio (PRODUTO_INCORRETO). 5: pulso M2052 de saca ainda sem resultado.
    foreach ([[1, 1], [2, 1], [3, 0], [4, 0], [5, 1]] as [$id, $conta]) {
        $db->prepare('INSERT INTO eventos_sensor VALUES (?, 7, 1, ?)')->execute([$id, $conta]);
    }
    $db->exec("INSERT INTO leituras (sensor_event_id, result, conta_na_meta) VALUES
        (1, 'VALIDO', 1), (2, 'SEM_LEITURA', 1), (3, 'VALIDO', 0), (4, 'PRODUTO_INCORRETO', 0)");
    return $db;
}

function sql_de(string $arquivo, string $padrao): string
{
    $fonte = (string) file_get_contents(__DIR__ . '/../servidor/' . $arquivo);
    if (preg_match($padrao, $fonte, $m) !== 1) {
        fwrite(STDERR, "FALHOU: consulta não encontrada em $arquivo\n");
        exit(1);
    }
    return $m[1];
}

$db = banco();

$encerrar = sql_de(
    'api/operacoes/encerrar_carregamento.php',
    '/\$loadingDetectedQuantityStatement = \$pdo->prepare\(\s*"([\s\S]*?)",\s*\);/',
);
$stmt = $db->prepare($encerrar);
$stmt->execute(['loading_id' => 7, 'equipment_id' => 1]);
confere((int) $stmt->fetchColumn() === 2, 'Finalização por meta: só as 2 sacas classificadas como carga contam.');

$resumo = sql_de(
    'api/operacoes/resumo_carregamento.php',
    '/(\(SELECT COUNT\(\*\) FROM eventos_sensor s[\s\S]*?\)) AS sacas_detectadas/',
);
$valor = (int) $db->query("SELECT $resumo FROM carregamentos c WHERE c.id = 7")->fetchColumn();
confere($valor === 2, "Resumo do carregamento: sacas detectadas = 2 (veio $valor).");

$romaneio = sql_de(
    'api/romaneios/romaneios.php',
    '/(COALESCE\(\(SELECT COUNT\(\*\) FROM eventos_sensor s [^\n]*?\), 0\)) AS detected_quantity/',
);
$valor = (int) $db->query("SELECT $romaneio FROM romaneios r WHERE r.id = 3")->fetchColumn();
confere($valor === 2, "Detalhe do romaneio: sacas detectadas = 2 (veio $valor).");

// Quando o leitor classifica o pulso 5 como válido, ele passa a contar.
$db->exec("INSERT INTO leituras (sensor_event_id, result, conta_na_meta) VALUES (5, 'VALIDO', 1)");
$stmt->execute(['loading_id' => 7, 'equipment_id' => 1]);
confere((int) $stmt->fetchColumn() === 3, 'Pulso classificado como carga entra na contagem.');

if ($falhas > 0) {
    exit(1);
}
echo "ok excesso-fora-da-contagem\n";
