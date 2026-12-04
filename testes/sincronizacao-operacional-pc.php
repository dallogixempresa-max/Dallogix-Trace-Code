<?php
declare(strict_types=1);

// PC: os eventos de ocorrência, retorno, foto de falha, alerta de fim de carga
// e comando saíam só com ids locais (ou sem o estado atual), e a foto de falha
// nunca subia. Este teste confere o que o PC passa a enviar ao Central e que a
// foto sobe em JPEG, voltando ao JSON comum quando o Central ainda é antigo.

require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioPayloadSincronizacao.php";
require_once __DIR__ . "/../servidor/src/Aplicacao/ServicoSincronizacao.php";

use App\Aplicacao\ClienteHttpSincronizacao;
use App\Aplicacao\ServicoSincronizacao;
use App\Persistencia\RepositorioInstalacaoLocal;
use App\Persistencia\RepositorioPayloadSincronizacao;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = (method_exists(PDO::class, "connect") ? [PDO::class, "connect"] : static fn (string $dsn, ...$rest) => new PDO($dsn, ...$rest))("sqlite::memory:", null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec("CREATE TABLE carregamentos (id INTEGER PRIMARY KEY, company_id INTEGER, remote_carregamento_id INTEGER)");
$pdo->exec("CREATE TABLE ocorrencias (id INTEGER PRIMARY KEY, company_id INTEGER, carregamento_id INTEGER, type TEXT, quantity INTEGER, description TEXT, created_at TEXT)");
$pdo->exec("CREATE TABLE retornos (id INTEGER PRIMARY KEY, carregamento_id INTEGER, leitura_id INTEGER, created_at TEXT)");
$pdo->exec("CREATE TABLE leituras (id INTEGER PRIMARY KEY, company_id INTEGER, product_id INTEGER, barcode TEXT)");
$pdo->exec("CREATE TABLE logs_auditoria (id INTEGER PRIMARY KEY AUTOINCREMENT, event_uuid TEXT, company_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER)");
$pdo->exec("CREATE TABLE eventos_sensor (id INTEGER PRIMARY KEY, event_uuid TEXT)");
$pdo->exec("CREATE TABLE solicitacoes_imagens_evidencia (id INTEGER PRIMARY KEY, sensor_event_id INTEGER, carregamento_id INTEGER, reason TEXT, status TEXT, requested_at TEXT, captured_at TEXT, image_sha256 TEXT, error_message TEXT)");
$pdo->exec("CREATE TABLE imagens (id INTEGER PRIMARY KEY, company_id INTEGER, reason TEXT, captured_at TEXT, reading_id INTEGER, path TEXT)");
$pdo->exec("CREATE TABLE solicitacoes_comandos_clp (id INTEGER PRIMARY KEY, company_id INTEGER, remote_command_id INTEGER, requested_at TEXT, completed_at TEXT)");
$pdo->exec("CREATE TABLE instalacoes_locais (id INTEGER PRIMARY KEY, company_id INTEGER, sync_token TEXT)");

$companyId = 900000 + random_int(1, 99999);
$pdo->exec("INSERT INTO carregamentos VALUES (12, {$companyId}, 50)");
$pdo->exec("INSERT INTO ocorrencias VALUES (901, {$companyId}, 12, 'FALHA_SEM_LEITURA', 1, 'Saco sem código', '2026-12-01 10:00:00')");
$pdo->exec("INSERT INTO leituras VALUES (77, {$companyId}, 15, '7890000000017'), (79, {$companyId}, NULL, NULL)");
$pdo->exec("INSERT INTO logs_auditoria (event_uuid, company_id, action, entity_type, entity_id) VALUES
    ('bbbbbbbb-0000-4000-8000-000000000077', {$companyId}, 'LEITURA_REGISTRADA', 'leitura', 77),
    ('bbbbbbbb-0000-4000-8000-000000000079', {$companyId}, 'LEITURA_REGISTRADA', 'leitura', 79)");
$pdo->exec("INSERT INTO retornos VALUES (5, 12, 77, '2026-12-01 10:10:00')");
$pdo->exec("INSERT INTO eventos_sensor VALUES (40, 'dddddddd-0000-4000-8000-000000000040')");
$pdo->exec("INSERT INTO solicitacoes_comandos_clp VALUES (555, {$companyId}, NULL, '2026-12-01 10:05:00.000', '2026-12-01 10:05:01.000'), (556, {$companyId}, 88, '2026-12-01 10:06:00.000', NULL)");
$pdo->prepare("INSERT INTO instalacoes_locais VALUES (1, ?, ?)")->execute([$companyId, str_repeat("a", 64)]);

$repository = new RepositorioPayloadSincronizacao($pdo);
$prepare = static function (string $type, int $id, string $action, array $data) use ($repository, $companyId): array {
    $event = [
        "company_id" => $companyId,
        "aggregate_type" => $type,
        "aggregate_id" => $id,
        "payload" => json_encode(["action" => $action, "entity_type" => $type, "entity_id" => $id, "data" => $data]),
    ];
    return $repository->prepararEvento($event)["data"];
};

// Ocorrência automática: leva tipo, descrição, horário e o carregamento central.
$occurrence = $prepare("ocorrencia", 901, "FALHA_SEM_LEITURA", ["carregamento_id" => 12, "leitura_id" => 79]);
verificar($occurrence["occurrence_type"] === "FALHA_SEM_LEITURA" && $occurrence["description"] === "Saco sem código"
    && $occurrence["created_at"] === "2026-12-01 10:00:00" && $occurrence["remote_carregamento_id"] === 50,
    "A ocorrência deve sair com o estado atual e o carregamento central.");

// Retorno: leva o UUID da leitura retornada, produto e código.
$return = $prepare("retorno", 5, "RETORNO_REGISTRADO", ["carregamento_id" => 12, "leitura_id" => 77, "reason" => "Saca rasgada"]);
verificar($return["leitura_sync_event_uuid"] === "bbbbbbbb-0000-4000-8000-000000000077" && $return["product_id"] === 15
    && $return["barcode"] === "7890000000017" && $return["remote_carregamento_id"] === 50 && $return["created_at"] === "2026-12-01 10:10:00",
    "O retorno deve identificar a leitura pelo UUID que o Central conhece.");

// Alerta de fim de carga: id local vira carregamento central.
$alert = $prepare("carregamento", 12, "ALERTA_FIM_CARGA", ["message" => "faltam 2 sacas"]);
verificar($alert["remote_carregamento_id"] === 50 && $alert["message"] === "faltam 2 sacas", "O alerta deve levar o carregamento central.");

// Comando: horários do PC e o id central de comando substituído que o evento não levava.
$local = $prepare("solicitacao_comando_clp", 555, "COMANDO_CLP_CONCLUIDO", ["carregamento_id" => 12, "command" => "REVERSAO_ATIVAR", "status" => "APLICADO", "remote_command_id" => null]);
verificar($local["command_requested_at"] === "2026-12-01 10:05:00.000" && $local["remote_carregamento_id"] === 50
    && $local["remote_command_id"] === null, "Comando do PC leva horários e o carregamento central.");
$replaced = $prepare("solicitacao_comando_clp", 556, "COMANDO_CLP_CONCLUIDO", ["carregamento_id" => 12, "command" => "PAUSAR_CARREGAMENTO", "status" => "REJEITADO"]);
verificar($replaced["remote_command_id"] === 88, "Comando do Central substituído no PC leva o id central.");

// Foto de falha: a solicitação e a imagem vão com o estado atual.
$jpeg = base64_decode("/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gNTAK/9sAQwAQCwwODAoQDg0OEhEQExgoGhgWFhgxIyUdKDozPTw5Mzg3QEhcTkBEV0U3OFBtUVdfYmdoZz5NcXlwZHhcZWdj/9sAQwEREhIYFRgvGhovY0I4QmNjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2Nj/8AAEQgAAgACAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A8/ooooA//9k=", true);
$sha = hash("sha256", (string) $jpeg);
$relativeFolder = "company_{$companyId}/equipment_3";
$storedPath = "{$relativeFolder}/keyence-31-{$sha}.jpg";
$storageRoot = dirname(__DIR__) . "/armazenamento";
$createdStorageRoot = !is_dir($storageRoot);
if ($createdStorageRoot) {
    mkdir($storageRoot, 0700);
}
mkdir($storageRoot . "/" . $relativeFolder, 0700, true);
file_put_contents($storageRoot . "/" . $storedPath, $jpeg);
$pdo->exec("INSERT INTO solicitacoes_imagens_evidencia VALUES (31, 40, 12, 'SEM_LEITURA', 'CAPTURADA', '2026-12-01 10:00:00.000', '2026-12-01 10:00:01.000', '{$sha}', NULL)");
$pdo->prepare("INSERT INTO imagens VALUES (61, ?, 'SEM_LEITURA', '2026-12-01 10:00:01.000', 79, ?)")->execute([$companyId, $storedPath]);
$cleanup = static function () use ($storageRoot, $relativeFolder, $storedPath, $companyId, $createdStorageRoot): void {
    @unlink($storageRoot . "/" . $storedPath);
    @rmdir($storageRoot . "/" . $relativeFolder);
    @rmdir($storageRoot . "/company_{$companyId}");
    if ($createdStorageRoot) {
        @rmdir($storageRoot);
    }
};

try {
    $evidenceData = ["image_id" => 61, "sensor_event_id" => 40, "carregamento_id" => 12, "reason" => "SEM_LEITURA", "sha256" => $sha, "bytes" => strlen((string) $jpeg)];
    $evidence = $prepare("evidence_request", 31, "KEYENCE_IMAGEM_EVIDENCIA_RECEBIDA", $evidenceData);
    verificar($evidence["evidence_request"]["sensor_event_uuid"] === "dddddddd-0000-4000-8000-000000000040"
        && $evidence["evidence_request"]["status"] === "CAPTURADA" && $evidence["remote_carregamento_id"] === 50,
        "A evidência leva a passagem, o estado e o carregamento central.");
    verificar($evidence["image"]["reading_sync_event_uuid"] === "bbbbbbbb-0000-4000-8000-000000000079" && $evidence["image"]["path"] === $storedPath,
        "A imagem leva a leitura e o caminho local do arquivo.");
    $request = $prepare("evidence_request", 31, "IMAGEM_EVIDENCIA_SOLICITADA", ["sensor_event_id" => 40, "reason" => "SEM_LEITURA"]);
    verificar($request["carregamento_id"] === 12 && !isset($request["image"]), "A solicitação leva o carregamento que o evento não tinha.");

    // Envio: Central novo recebe o JPEG; Central antigo (415) recebe o JSON comum.
    $calls = [];
    $responses = [];
    $client = new ClienteHttpSincronizacao(static function (string $url, string $body, array $headers) use (&$calls, &$responses): array {
        $calls[] = ["body" => $body, "headers" => $headers];
        return array_shift($responses);
    });
    $service = new ServicoSincronizacao($pdo, $client, $repository, new RepositorioInstalacaoLocal($pdo));
    $send = (new ReflectionClass($service))->getMethod("enviarEventoRemoto");
    $queued = [
        "id" => 1,
        "company_id" => $companyId,
        "event_uuid" => "ffffffff-0000-4000-8000-000000000001",
        "aggregate_type" => "evidence_request",
        "aggregate_id" => 31,
        "payload" => json_encode(["action" => "KEYENCE_IMAGEM_EVIDENCIA_RECEBIDA", "entity_type" => "evidence_request", "entity_id" => 31, "data" => $evidenceData]),
    ];
    $ok = ["body" => '{"data":{"processed":1}}', "error" => "", "http_code" => 200];
    $responses = [$ok];
    $result = $send->invoke($service, $queued, "https://central.test/api/sincronizacao/sincronizacao_eventos.php");
    verificar($result["ok"] === true && count($calls) === 1, "Central novo recebe a foto em uma requisição.");
    verificar(in_array("Content-Type: image/jpeg", $calls[0]["headers"], true) && $calls[0]["body"] === $jpeg, "O corpo é o JPEG original.");
    $eventHeader = array_values(array_filter($calls[0]["headers"], static fn (string $h): bool => str_starts_with($h, "X-Trace-Event: ")))[0] ?? "";
    $sentEvent = json_decode((string) base64_decode(substr($eventHeader, strlen("X-Trace-Event: ")), true), true);
    verificar(($sentEvent["event_uuid"] ?? "") === "ffffffff-0000-4000-8000-000000000001"
        && ($sentEvent["payload"]["data"]["image"]["sha256"] ?? "") === $sha, "O evento vai no cabeçalho X-Trace-Event.");

    $calls = [];
    $responses = [["body" => '{"error":"Content-Type inválido. Envie JSON."}', "error" => "", "http_code" => 415], $ok];
    $result = $send->invoke($service, $queued, "https://central.test/api/sincronizacao/sincronizacao_eventos.php");
    verificar($result["ok"] === true && count($calls) === 2 && in_array("Content-Type: application/json", $calls[1]["headers"], true),
        "Central antigo (415): o mesmo evento segue como JSON e a fila não trava.");

    unlink($storageRoot . "/" . $storedPath);
    $calls = [];
    $responses = [$ok];
    $send->invoke($service, $queued, "https://central.test/api/sincronizacao/sincronizacao_eventos.php");
    verificar(count($calls) === 1 && in_array("Content-Type: application/json", $calls[0]["headers"], true),
        "Sem o arquivo no PC o evento segue como JSON.");

    // Lote com foto de falha: só a foto vai sozinha; os demais seguem em um
    // único POST, na ordem da reserva (antes cada evento ia em uma requisição).
    $registerFunction = method_exists($pdo, "createFunction") ? [$pdo, "createFunction"] : [$pdo, "sqliteCreateFunction"];
    $registerFunction("NOW", static fn (...$args): string => date("Y-m-d H:i:s"));
    $pdo->exec("ALTER TABLE logs_auditoria ADD COLUMN delivered_at TEXT");
    $pdo->exec("CREATE TABLE fila_sincronizacao (id INTEGER PRIMARY KEY, company_id INTEGER, status TEXT, last_error TEXT, processing_started_at TEXT)");
    $lot = [];
    foreach ([11 => "ALERTA_FIM_CARGA", 12 => "ALERTA_FIM_CARGA", 13 => "KEYENCE_IMAGEM_EVIDENCIA_RECEBIDA", 14 => "ALERTA_FIM_CARGA"] as $queueId => $action) {
        $pdo->exec("INSERT INTO fila_sincronizacao VALUES ({$queueId}, {$companyId}, 'PROCESSANDO', NULL, NULL)");
        $lot[] = $action === "KEYENCE_IMAGEM_EVIDENCIA_RECEBIDA"
            ? ["id" => $queueId] + $queued
            : ["id" => $queueId, "company_id" => $companyId, "event_uuid" => sprintf("ffffffff-0000-4000-8000-%012d", $queueId),
                "aggregate_type" => "carregamento", "aggregate_id" => 12,
                "payload" => json_encode(["action" => $action, "entity_type" => "carregamento", "entity_id" => 12, "data" => ["message" => "faltam 2 sacas"]])];
    }
    $calls = [];
    $responses = [$ok, $ok, $ok];
    $split = (new ReflectionClass($service))->getMethod("entregarLoteSeparandoArquivos");
    $lotResult = $split->invoke($service, $lot, "https://central.test/api/sincronizacao/sincronizacao_eventos.php");
    $sentUuids = array_map(static function (array $call): array {
        $decoded = json_decode($call["body"], true);
        return isset($decoded["events"]) ? array_column($decoded["events"], "event_uuid") : [$decoded["event_uuid"] ?? ""];
    }, $calls);
    verificar(count($calls) === 3 && $lotResult["sent"] === 4 && $lotResult["failed"] === 0,
        "Foto no lote não faz cada leitura ir em uma requisição própria.");
    verificar($sentUuids === [
        ["ffffffff-0000-4000-8000-000000000011", "ffffffff-0000-4000-8000-000000000012"],
        ["ffffffff-0000-4000-8000-000000000001"],
        ["ffffffff-0000-4000-8000-000000000014"],
    ], "A ordem da reserva é mantida entre o lote e a foto.");
    verificar((int) $pdo->query("SELECT COUNT(*) FROM fila_sincronizacao WHERE status = 'ENVIADO'")->fetchColumn() === 4,
        "Todos os eventos do lote ficam ENVIADO.");
} finally {
    $cleanup();
}

verificar(
    !str_contains((string) file_get_contents(__DIR__ . "/../scripts/sync_worker.php"), '$sincronizacao->reenfileirarOcorrenciasERetornosEnviadosUmaVez()'),
    "O worker não reenvia o histórico antes de saber se o Central grava ocorrências e retornos.",
);
$remoteSource = (string) file_get_contents(__DIR__ . "/../servidor/src/Aplicacao/ServicoSincronizacaoRemota.php");
verificar(
    preg_match('/aplicarInstantaneo\(\$installation, \$snapshot, \$warnings\);\s*\$this->reenviarHistoricoOperacionalSeSuportado\(\$snapshot\);/', $remoteSource) === 1
        && str_contains($remoteSource, 'in_array("ocorrencias_retornos", $capabilities, true)'),
    "O reenvio único só roda depois do instantâneo validado e com a capacidade anunciada pelo Central.",
);
verificar(
    str_contains((string) file_get_contents(__DIR__ . "/../servidor/api/sincronizacao/sincronizacao_instalacao.php"), '"capacidades" => ["ocorrencias_retornos"]'),
    "O Central anuncia que grava ocorrências e retornos.",
);
verificar(
    str_contains((string) file_get_contents(__DIR__ . "/../servidor/src/Aplicacao/ServicoSincronizacao.php"), 'AND created_at >= NOW() - INTERVAL " . self::DIAS_REENVIO_OCORRENCIAS_RETORNOS . " DAY'),
    "O reenvio único se limita ao histórico recente.",
);

echo "PC: ocorrências, retornos, fotos de falha, alerta e comandos saem com o que o Central precisa; a foto sobe durante a operação.\n";
