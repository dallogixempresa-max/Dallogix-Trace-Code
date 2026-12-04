<?php
declare(strict_types=1);

// Central: ocorrências, retornos, fotos de falha, alerta de fim de carga e
// comandos dados no PC só iam para logs_auditoria. O admin via ocorrências
// zeradas, sacas retornadas a mais, "0 com foto", nenhum aviso de fim de carga
// e um histórico de comandos sem o que o operador fez no PC. Este teste roda o
// SQL real do repositório central no SQLite e confere as consultas das telas.

require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioEventosOperacionaisSincronizados.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioComandosClp.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioCarregamentosEventos.php";
require_once __DIR__ . "/../servidor/src/Aplicacao/ValidadorEvidenciasOperacionais.php";
require_once __DIR__ . "/../servidor/src/Aplicacao/ConferidorEvidenciasRelatorio.php";

use App\Aplicacao\ConferidorEvidenciasRelatorio;
use App\Aplicacao\ValidadorEvidenciasOperacionais;
use App\Persistencia\RepositorioComandosClp;
use App\Persistencia\RepositorioEventosOperacionaisSincronizados;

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
$pdo->{method_exists($pdo, "createFunction") ? "createFunction" : "sqliteCreateFunction"}("JSON_UNQUOTE", static fn ($value) => $value, 1);
$pdo->exec("CREATE TABLE carregamentos (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, equipment_id INTEGER, leituras_validas INTEGER DEFAULT 0)");
$pdo->exec("CREATE TABLE produtos (id INTEGER PRIMARY KEY, company_id INTEGER, remote_product_id INTEGER)");
$pdo->exec("CREATE TABLE ocorrencias (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, carregamento_id INTEGER, type TEXT NOT NULL, quantity INTEGER NOT NULL DEFAULT 1, description TEXT, created_by INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP, sync_event_uuid TEXT, source_installation_id INTEGER, source_ocorrencia_id INTEGER, UNIQUE (company_id, sync_event_uuid))");
$pdo->exec("CREATE TABLE retornos (id INTEGER PRIMARY KEY AUTOINCREMENT, carregamento_id INTEGER NOT NULL, leitura_id INTEGER, quantity INTEGER NOT NULL DEFAULT 1, reason TEXT, created_by INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP, sync_event_uuid TEXT UNIQUE)");
$pdo->exec("CREATE TABLE leituras (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, carregamento_id INTEGER NOT NULL, sensor_event_id INTEGER, sync_event_uuid TEXT, product_id INTEGER, barcode TEXT, attempt_number INTEGER DEFAULT 1, result TEXT NOT NULL, conta_na_meta INTEGER NOT NULL DEFAULT 1, read_at TEXT, UNIQUE (company_id, sync_event_uuid))");
$pdo->exec("CREATE TABLE logs_auditoria (id INTEGER PRIMARY KEY AUTOINCREMENT, event_uuid TEXT, company_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, metadata TEXT)");
$pdo->exec("CREATE TABLE eventos_sensor (id INTEGER PRIMARY KEY, carregamento_id INTEGER, equipment_id INTEGER, event_uuid TEXT UNIQUE, conta_na_meta INTEGER DEFAULT 1)");
$pdo->exec("CREATE TABLE solicitacoes_imagens_evidencia (id INTEGER PRIMARY KEY AUTOINCREMENT, sensor_event_id INTEGER NOT NULL UNIQUE, carregamento_id INTEGER NOT NULL, equipment_id INTEGER, reason TEXT NOT NULL DEFAULT 'SEM_LEITURA', status TEXT NOT NULL DEFAULT 'PENDENTE', requested_at TEXT NOT NULL, captured_at TEXT, image_sha256 TEXT, error_message TEXT)");
$pdo->exec("CREATE TABLE imagens (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, carregamento_id INTEGER, equipment_id INTEGER, reading_id INTEGER, path TEXT NOT NULL, reason TEXT NOT NULL, captured_at TEXT NOT NULL)");
$pdo->exec("CREATE TABLE solicitacoes_comandos_clp (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, equipment_id INTEGER, carregamento_id INTEGER NOT NULL, command TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'PENDENTE', requested_by INTEGER, requested_at TEXT, completed_at TEXT, response_message TEXT, remote_command_id INTEGER, source_installation_id INTEGER, source_command_id INTEGER, UNIQUE (company_id, source_installation_id, source_command_id))");

// Empresa 1, PC (instalação 7) da Dala 3. Carregamento central 50 = local 12.
$pdo->exec("INSERT INTO carregamentos (id, company_id, equipment_id, leituras_validas) VALUES (50, 1, 3, 2), (12, 1, 9, 0)");
$pdo->exec("INSERT INTO produtos (id, company_id, remote_product_id) VALUES (5, 1, 15)");
$repository = new RepositorioEventosOperacionaisSincronizados($pdo);
$count = static function (string $sql, array $params = []) use ($pdo): int {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return (int) $statement->fetchColumn();
};

// 1) Ocorrências manuais e automáticas, de PC antigo e novo.
$manual = $repository->registrarOcorrencia(1, 7, 50, 900, "aaaaaaaa-0000-4000-8000-000000000001", "OCORRENCIA_REGISTRADA", [
    "type" => "AVARIA", "quantity" => 2, "carregamento_id" => 12,
]);
$replay = $repository->registrarOcorrencia(1, 7, 50, 900, "aaaaaaaa-0000-4000-8000-000000000001", "OCORRENCIA_REGISTRADA", [
    "type" => "AVARIA", "quantity" => 2, "carregamento_id" => 12,
]);
verificar($manual === $replay, "O reenvio da ocorrência manual deve devolver a mesma linha.");
$repository->registrarOcorrencia(1, 7, 50, 901, "aaaaaaaa-0000-4000-8000-000000000002", "FALHA_SEM_LEITURA", [
    "carregamento_id" => 12, "leitura_id" => 77, "occurrence_type" => "FALHA_SEM_LEITURA",
    "description" => "Saco detectado pelo sensor sem código de barras válido após o tempo de leitura.",
    "quantity" => 1, "created_at" => "2026-12-01 10:00:00",
]);
$repository->registrarOcorrencia(1, 7, 50, 902, "aaaaaaaa-0000-4000-8000-000000000003", "PRODUTO_INCORRETO", [
    "carregamento_id" => 12, "leitura_id" => 78,
]);
verificar($count("SELECT COUNT(*) FROM ocorrencias WHERE carregamento_id = :id", ["id" => 50]) === 3, "O resumo do Central deve contar as 3 ocorrências do PC.");
$manualRow = $pdo->query("SELECT type, quantity, carregamento_id, created_by FROM ocorrencias WHERE id = {$manual}")->fetch();
verificar($manualRow === ["type" => "AVARIA", "quantity" => 2, "carregamento_id" => 50, "created_by" => null], "Ocorrência manual deve manter tipo, quantidade e ir para o carregamento central.");
verificar($pdo->query("SELECT created_at FROM ocorrencias WHERE source_ocorrencia_id = 901")->fetchColumn() === "2026-12-01 10:00:00", "A ocorrência automática guarda o horário do PC.");
verificar(str_starts_with((string) $pdo->query("SELECT description FROM ocorrencias WHERE source_ocorrencia_id = 902")->fetchColumn(), "Produto lido"), "PC antigo sem descrição recebe a descrição padrão do PC.");
verificar($repository->neutralizarOcorrencias(1, 8, [901], "x") === 0, "Outra instalação não troca a ocorrência deste PC.");
verificar($repository->neutralizarOcorrencias(1, 7, [901], "ERROR substituído") === 1, "LEITURA_ERRO_SUBSTITUIDA deve trocar a falha da mesma saca.");
verificar($pdo->query("SELECT type FROM ocorrencias WHERE source_ocorrencia_id = 901")->fetchColumn() === "LEITURA_ERRO_SUBSTITUIDA", "A falha trocada fica como no PC.");
$repository->registrarOcorrencia(1, 7, 50, 901, "aaaaaaaa-0000-4000-8000-000000000002", "FALHA_SEM_LEITURA", ["occurrence_type" => "FALHA_SEM_LEITURA"]);
verificar($pdo->query("SELECT type FROM ocorrencias WHERE source_ocorrencia_id = 901")->fetchColumn() === "LEITURA_ERRO_SUBSTITUIDA", "Reenvio não desfaz a troca.");

// 2) Retorno: a leitura central é localizada pelo UUID (PC novo) ou pelo id local auditado (PC antigo).
$pdo->exec("INSERT INTO leituras (id, company_id, carregamento_id, sync_event_uuid, product_id, barcode, result, conta_na_meta) VALUES
    (300, 1, 50, 'bbbbbbbb-0000-4000-8000-000000000300', 5, '7890000000017', 'VALIDO', 1),
    (299, 1, 50, 'bbbbbbbb-0000-4000-8000-000000000299', 5, '7890000000017', 'VALIDO', 1)");
$pdo->exec("INSERT INTO logs_auditoria (event_uuid, company_id, action, entity_type, entity_id, metadata) VALUES
    ('bbbbbbbb-0000-4000-8000-000000000300', 1, 'LEITURA_REGISTRADA', 'leitura', 300, '{\"aggregate_type\":\"leitura\",\"aggregate_id\":77}'),
    ('bbbbbbbb-0000-4000-8000-000000000299', 1, 'LEITURA_REGISTRADA', 'leitura', 299, '{\"aggregate_type\":\"leitura\",\"aggregate_id\":76}')");
verificar(($repository->localizarLeituraDeOrigem(1, 50, "bbbbbbbb-0000-4000-8000-000000000300", 0)["id"] ?? 0) === 300, "PC novo: leitura pelo UUID do evento.");
verificar(($repository->localizarLeituraDeOrigem(1, 50, "", 77)["id"] ?? 0) === 300, "PC antigo: leitura pelo id local gravado na auditoria.");
verificar($repository->localizarLeituraDeOrigem(1, 12, "", 77) === null, "A leitura de outro carregamento não é usada.");
$returnedBags = static fn (): int => $count(
    "SELECT COALESCE(SUM(ret.quantity), 0) FROM retornos ret
     LEFT JOIN leituras lr ON lr.id = ret.leitura_id
     WHERE ret.carregamento_id = :id AND (lr.id IS NULL OR lr.conta_na_meta = 1)",
    ["id" => 50],
);
verificar($returnedBags() === 0, "Antes do retorno sincronizado o Central não desconta nada.");
$reading = $repository->localizarLeituraDeOrigem(1, 50, "", 77);
$returnId = $repository->registrarRetorno(1, 50, "cccccccc-0000-4000-8000-000000000001", ["carregamento_id" => 12, "leitura_id" => 77, "reason" => "Saca rasgada"], $reading);
verificar($returnId === $repository->registrarRetorno(1, 50, "cccccccc-0000-4000-8000-000000000001", ["reason" => "Saca rasgada"], $reading), "Reenvio do retorno não duplica.");
verificar($returnedBags() === 1, "O Central desconta a saca retornada no PC (mesma consulta do resumo).");
verificar(
    $pdo->query("SELECT product_id, barcode, result FROM leituras WHERE result = 'RETORNO'")->fetchAll() === [["product_id" => 5, "barcode" => "7890000000017", "result" => "RETORNO"]],
    "O Central grava a leitura RETORNO como o PC.",
);
verificar($repository->registrarRetorno(1, 50, "cccccccc-0000-4000-8000-000000000009", ["reason" => "duplicado"], $reading) === $returnId, "A mesma leitura não é retornada duas vezes.");
verificar($repository->registrarRetorno(1, 50, "cccccccc-0000-4000-8000-000000000002", ["reason" => "sem leitura central", "product_id" => 15, "barcode" => "789"], null) === null,
    "Sem a leitura de origem no Central o retorno não é gravado.");
verificar($pdo->query("SELECT COUNT(*) FROM leituras WHERE sync_event_uuid = 'cccccccc-0000-4000-8000-000000000002'")->fetchColumn() == 0,
    "Sem a leitura de origem não há leitura RETORNO no Central.");
verificar($returnedBags() === 1, "Retorno sem leitura de origem não desconta a contagem válida às cegas.");

// 3) Foto de falha: solicitação, estado e arquivo chegam durante a operação.
$storage = sys_get_temp_dir() . "/trace-evidencias-" . bin2hex(random_bytes(4));
mkdir($storage, 0700);
$jpeg = base64_decode("/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gNTAK/9sAQwAQCwwODAoQDg0OEhEQExgoGhgWFhgxIyUdKDozPTw5Mzg3QEhcTkBEV0U3OFBtUVdfYmdoZz5NcXlwZHhcZWdj/9sAQwEREhIYFRgvGhovY0I4QmNjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2Nj/8AAEQgAAgACAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A8/ooooA//9k=", true);
$sha = hash("sha256", (string) $jpeg);
$pdo->exec("INSERT INTO eventos_sensor (id, carregamento_id, equipment_id, event_uuid) VALUES (40, 50, 3, 'dddddddd-0000-4000-8000-000000000040')");
$pdo->exec("INSERT INTO leituras (id, company_id, carregamento_id, sensor_event_id, sync_event_uuid, result, conta_na_meta) VALUES (401, 1, 50, 40, 'bbbbbbbb-0000-4000-8000-000000000401', 'SEM_LEITURA', 1)");
$withPhoto = static fn (): int => $count(
    "SELECT COUNT(*) FROM leituras l
     WHERE l.carregamento_id = :id AND l.result = 'SEM_LEITURA' AND l.conta_na_meta = 1
       AND l.sensor_event_id IS NOT NULL
       AND EXISTS (
         SELECT 1 FROM solicitacoes_imagens_evidencia e
         WHERE e.carregamento_id = l.carregamento_id
           AND e.sensor_event_id = l.sensor_event_id
           AND e.reason = 'SEM_LEITURA' AND e.status = 'CAPTURADA'
           AND EXISTS (SELECT 1 FROM eventos_sensor s WHERE s.id = e.sensor_event_id AND s.conta_na_meta = 1)
           AND EXISTS (
             SELECT 1 FROM imagens i
             WHERE i.company_id = l.company_id AND i.carregamento_id = l.carregamento_id
               AND i.reason = 'SEM_LEITURA'
               AND (i.reading_id = l.id OR (
                 i.reading_id IS NULL AND i.path LIKE ('%keyence-' || e.id || '-%')
               ))
           )
       )",
    ["id" => 50],
);
verificar($withPhoto() === 0, "Antes da sincronização o Central mostra 0 com foto.");
$requestId = $repository->registrarEvidencia(1, 3, 50, [
    "sensor_event_uuid" => "dddddddd-0000-4000-8000-000000000040", "reason" => "SEM_LEITURA",
    "status" => "PENDENTE", "requested_at" => "2026-12-01 10:00:00.000",
], null, null, $storage);
verificar($requestId !== null && $count("SELECT COUNT(*) FROM solicitacoes_imagens_evidencia WHERE carregamento_id = 50 AND status IN ('PENDENTE','CAPTURANDO')") === 1, "A foto pendente aparece no Central.");
$image = ["reason" => "SEM_LEITURA", "captured_at" => "2026-12-01 10:00:01.000", "reading_id" => 79,
    "reading_sync_event_uuid" => "bbbbbbbb-0000-4000-8000-000000000401", "sha256" => $sha];
$captured = [
    "sensor_event_uuid" => "dddddddd-0000-4000-8000-000000000040", "reason" => "SEM_LEITURA",
    "status" => "CAPTURADA", "captured_at" => "2026-12-01 10:00:01.000", "image_sha256" => $sha,
];
verificar($repository->registrarEvidencia(1, 3, 50, $captured, $image, $jpeg, $storage) === $requestId, "A captura atualiza a mesma solicitação.");
$repository->registrarEvidencia(1, 3, 50, $captured, $image, $jpeg, $storage);
verificar($count("SELECT COUNT(*) FROM imagens") === 1, "Reenvio da foto não duplica a imagem.");
$storedPath = (string) $pdo->query("SELECT path FROM imagens")->fetchColumn();
verificar($storedPath === "company_1/equipment_3/keyence-{$requestId}-{$sha}.jpg", "A foto fica no padrão de nome do PC com o id central da solicitação.");
verificar(hash_file("sha256", $storage . "/" . $storedPath) === $sha, "O arquivo guardado no Central é o mesmo do PC.");
verificar((int) $pdo->query("SELECT reading_id FROM imagens")->fetchColumn() === 401, "A foto fica ligada à leitura central da mesma saca.");
verificar($withPhoto() === 1, "O Central passa a mostrar 1 sem leitura com foto (mesma consulta do resumo).");
verificar((new ValidadorEvidenciasOperacionais($pdo, $storage))->contarLeiturasSemImagemValida(1, 50, 3, "SEM_LEITURA") === 0, "O validador do Central não acusa falta de foto.");
$rejected = false;
try {
    $repository->registrarEvidencia(1, 3, 50, $captured, ["sha256" => str_repeat("0", 64)] + $image, $jpeg, $storage);
} catch (RuntimeException) {
    $rejected = true;
}
verificar($rejected, "Foto que não confere com o hash do PC é recusada (o PC reenvia).");
verificar($repository->registrarEvidencia(1, 3, 50, ["sensor_event_uuid" => "dddddddd-0000-4000-8000-000000000099"] + $captured, null, null, $storage) === null, "Passagem desconhecida não cria solicitação.");
$pdo->exec("INSERT INTO leituras (id, company_id, carregamento_id, sensor_event_id, result, conta_na_meta) VALUES (402, 1, 50, 40, 'PRODUTO_INCORRETO', 0)");
$repository->registrarEvidencia(1, 3, 50, ["reason" => "PRODUTO_INCORRETO"] + $captured, null, null, $storage);
verificar($pdo->query("SELECT reason, reading_id FROM imagens")->fetch() === ["reason" => "PRODUTO_INCORRETO", "reading_id" => 402], "Produto incorreto reclassifica a foto como no PC.");
// ERROR trocado por código válido no PC: a foto de sem leitura é descartada
// também no Central, e a identidade das capturas fica igual à do PDF do PC.
$pdo->exec("INSERT INTO eventos_sensor (id, carregamento_id, equipment_id, event_uuid) VALUES (41, 50, 3, 'dddddddd-0000-4000-8000-000000000041')");
$repository->registrarEvidencia(1, 3, 50, ["sensor_event_uuid" => "dddddddd-0000-4000-8000-000000000041", "reason" => "SEM_LEITURA", "status" => "CAPTURADA", "image_sha256" => str_repeat("b", 64)], null, null, $storage);
verificar($repository->descartarEvidenciaSemLeitura(50, 3, "dddddddd-0000-4000-8000-000000000041", "ERROR substituído") === 1, "O descarte do PC chega ao Central.");
$centralCaptures = $pdo->query("SELECT e.reason, e.image_sha256, s.event_uuid AS sensor_event_uuid FROM solicitacoes_imagens_evidencia e
    JOIN eventos_sensor s ON s.id = e.sensor_event_id AND s.carregamento_id = e.carregamento_id
    WHERE e.status = 'CAPTURADA' ORDER BY e.id")->fetchAll();
// Manifesto como relatorio_auditoria.php grava no PC: versão 3, identidade e
// source_images com os ids locais do PC (request_id 31), que o Central não tem.
$pcRequests = [["request_id" => 31, "reason" => "PRODUTO_INCORRETO", "image_sha256" => $sha, "sensor_event_uuid" => "dddddddd-0000-4000-8000-000000000040"]];
$pcManifest = [
    "version" => 3,
    "pdf_sha256" => str_repeat("c", 64),
    "evidence_identity_sha256" => ConferidorEvidenciasRelatorio::assinaturaSolicitacoes($pcRequests),
    "source_images" => [[
        "image_id" => 61, "request_id" => 31, "sha256" => $sha, "carregamento_id" => 12, "reading_id" => 402,
        "sensor_event_uuid" => "dddddddd-0000-4000-8000-000000000040", "reason" => "PRODUTO_INCORRETO",
        "captured_at" => "2026-12-01 10:00:01.000", "sensor_event_id" => 40,
    ]],
];
verificar(!ConferidorEvidenciasRelatorio::manifestoCorresponde($pcManifest, $centralCaptures),
    "Regressão reproduzida: a conferência por request_id recusa o PDF real do PC no Central.");
verificar(ConferidorEvidenciasRelatorio::manifestoCorrespondeNoCentral($pcManifest, $centralCaptures),
    "As capturas espelhadas conferem com o PDF real publicado pelo PC.");
$laterPcManifest = $pcManifest;
$laterPcManifest["source_images"][] = ["request_id" => 35, "sha256" => str_repeat("e", 64), "sensor_event_uuid" => "dddddddd-0000-4000-8000-000000000045", "reason" => "SEM_LEITURA"];
$laterPcManifest["evidence_identity_sha256"] = ConferidorEvidenciasRelatorio::assinaturaSolicitacoes([
    ...$pcRequests,
    ["reason" => "SEM_LEITURA", "image_sha256" => str_repeat("e", 64), "sensor_event_uuid" => "dddddddd-0000-4000-8000-000000000045"],
]);
verificar(ConferidorEvidenciasRelatorio::manifestoCorrespondeNoCentral($laterPcManifest, $centralCaptures),
    "Foto do PC que ainda não chegou ao Central não faz o Central descartar o PDF do PC.");
$swapped = $pcManifest;
$swapped["source_images"][0]["sha256"] = str_repeat("f", 64);
$swapped["evidence_identity_sha256"] = str_repeat("f", 64);
verificar(!ConferidorEvidenciasRelatorio::manifestoCorrespondeNoCentral($swapped, $centralCaptures), "Foto trocada no PDF é recusada.");
verificar(!ConferidorEvidenciasRelatorio::manifestoCorrespondeNoCentral(["source_images" => []], $centralCaptures), "Manifesto sem identidade é recusado.");
verificar(ConferidorEvidenciasRelatorio::manifestoCorrespondeNoCentral($pcManifest, []), "Central sem capturas espelhadas aceita a identidade como antes.");
// Manifesto gravado por receber_relatorio_auditoria.php (sem source_images):
// Central com só parte das capturas do PC continua servindo o PDF do PC.
$receivedManifest = $laterPcManifest;
unset($receivedManifest["source_images"]);
$receivedManifest["source"] = "instalacao_local";
verificar(ConferidorEvidenciasRelatorio::manifestoCorrespondeNoCentral($receivedManifest, $centralCaptures),
    "PDF recebido do PC sem source_images não é descartado quando o Central tem só parte das capturas.");
$reportSource = (string) file_get_contents(__DIR__ . "/../servidor/api/relatorios/relatorio_auditoria.php");
verificar(str_contains($reportSource, 'ConferidorEvidenciasRelatorio::manifestoCorrespondeNoCentral($data, $manifestCaptures)'),
    "O relatório do Central usa a conferência sem ids do PC.");
$source = (string) file_get_contents(__DIR__ . "/../servidor/api/sincronizacao/sincronizacao_eventos.php");
verificar(str_contains($source, '$operationalEventsRepository->descartarEvidenciaSemLeitura('), "LEITURA_ERRO_SUBSTITUIDA deve descartar a foto também no Central.");
foreach (array_reverse(glob($storage . "/company_1/equipment_3/*") ?: []) as $file) {
    unlink($file);
}
rmdir($storage . "/company_1/equipment_3");
rmdir($storage . "/company_1");
rmdir($storage);

// 4) Comandos dados no PC entram no histórico e no sentido da reversão.
$pdo->exec("INSERT INTO solicitacoes_comandos_clp (company_id, equipment_id, carregamento_id, command, status) VALUES (1, 3, 50, 'REVERSAO_ATIVAR', 'APLICADO')");
$reversal = new RepositorioComandosClp($pdo);
verificar($reversal->ultimaReversaoConfirmada(3, 1) === "REVERSAO_ATIVAR", "Antes: o Central só conhece a reversão pedida por ele.");
$mirror = $repository->registrarComandoDoPc(1, 7, 3, 50, 555, "REVERSAO_DESATIVAR", "APLICADO", null, "2026-12-01 10:05:00.000", "2026-12-01 10:05:01.000");
verificar($mirror !== null && $mirror === $repository->registrarComandoDoPc(1, 7, 3, 50, 555, "REVERSAO_DESATIVAR", "APLICADO", null, null, null), "Reenvio do comando do PC não duplica.");
verificar($reversal->ultimaReversaoConfirmada(3, 1) === "REVERSAO_DESATIVAR", "O sentido da reversão no Central acompanha a reversão feita no PC.");
$repository->registrarComandoDoPc(1, 7, 3, 50, 556, "EMERGENCIA", "INVALIDO", "Botão no PC", null, null);
verificar($pdo->query("SELECT status, response_message, requested_by FROM solicitacoes_comandos_clp WHERE source_command_id = 556")->fetch() === ["status" => "ERRO", "response_message" => "Botão no PC", "requested_by" => null], "Status inválido vira ERRO e o comando fica sem usuário.");
verificar($count("SELECT COUNT(*) FROM solicitacoes_comandos_clp WHERE source_command_id IS NOT NULL AND status IN ('PENDENTE','PROCESSANDO')") === 0, "A cópia nunca fica pendente, então nunca volta ao PC pelo instantâneo.");
verificar($repository->registrarComandoDoPc(1, 7, 3, 50, 0, "EMERGENCIA", "APLICADO", null, null, null) === null, "Sem id de origem não há cópia.");

// 5) Alerta de fim de carga: o monitoramento lê $.message do carregamento central.
$alertSql = "SELECT JSON_UNQUOTE(JSON_EXTRACT(la.metadata, '$.message')) FROM logs_auditoria la
    WHERE la.company_id = 1 AND la.action IN ('ALERTA_FIM_CARGA', 'ALERTA_FIM_PRODUTO')
      AND la.entity_type = 'carregamento' AND la.entity_id = 50 ORDER BY la.id DESC LIMIT 1";
$syncedEvent = ["event_uuid" => "eeeeeeee-0000-4000-8000-000000000001", "aggregate_type" => "carregamento", "aggregate_id" => 12,
    "payload" => ["action" => "ALERTA_FIM_CARGA", "data" => ["message" => "A carga está próxima do fim: faltam 2 sacas para a quantidade prevista."]]];
$pdo->prepare("INSERT INTO logs_auditoria (event_uuid, company_id, action, entity_type, entity_id, metadata) VALUES ('x1', 1, 'ALERTA_FIM_CARGA', 'carregamento', 12, ?)")
    ->execute([json_encode($syncedEvent)]);
verificar($pdo->query($alertSql)->fetchColumn() === false, "Antes: auditoria no id local, o carregamento central não tem aviso.");
// Executa o trecho real do endpoint (resolução do carregamento + tratador do
// alerta) com o evento como o PC envia, e grava a auditoria como o endpoint.
$source = (string) file_get_contents(__DIR__ . "/../servidor/api/sincronizacao/sincronizacao_eventos.php");
$endpointBlock = static function (string $start) use ($source): string {
    $offset = strpos($source, $start);
    verificar($offset !== false, "Trecho não encontrado em sincronizacao_eventos.php: {$start}");
    $depth = 0;
    for ($i = strpos($source, "{", $offset); $i < strlen($source); $i++) {
        if ($source[$i] === "{") {
            $depth++;
        } elseif ($source[$i] === "}" && --$depth === 0) {
            return substr($source, $offset, $i - $offset + 1);
        }
    }
    throw new RuntimeException("Bloco sem fechamento: {$start}");
};
$alertCode = $endpointBlock('$resolveLoadingId = static function') . ";\n"
    . $endpointBlock('$resolveEventLoadingId = static function') . ";\n"
    . $endpointBlock('if ($action === "ALERTA_FIM_CARGA" && $entityType === "carregamento")') . "\n";
$alertPdo = new PDO("sqlite::memory:", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$alertPdo->exec("CREATE TABLE carregamentos (id INTEGER PRIMARY KEY, company_id INTEGER, equipment_id INTEGER, remote_installation_id INTEGER, remote_carregamento_id INTEGER)");
// Central 50 = carregamento 12 do PC (instalação 7, Dala 3); o Central 12 é de outra Dala.
$alertPdo->exec("INSERT INTO carregamentos VALUES (50, 1, 3, 7, 12), (12, 1, 9, NULL, NULL)");
$runAlert = static function (array $event) use ($alertCode, $alertPdo, $pdo): array {
    $companyId = 1;
    $installationId = 7;
    $installationEquipmentId = 3;
    $loadingEventsRepository = new \App\Persistencia\RepositorioCarregamentosEventos($alertPdo);
    $action = (string) $event["payload"]["action"];
    $entityType = (string) $event["aggregate_type"];
    $entityId = (int) $event["aggregate_id"];
    $operationalSourceId = (int) $event["aggregate_id"];
    $data = $event["payload"]["data"];
    eval($alertCode);
    $pdo->prepare("INSERT INTO logs_auditoria (event_uuid, company_id, action, entity_type, entity_id, metadata) VALUES (?, 1, ?, ?, ?, ?)")
        ->execute([$event["event_uuid"], $action, $entityType, max(1, $entityId), json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    return [$entityType, $entityId];
};
// PC antigo: só o id local 12 no evento.
$oldPcEvent = ["event_uuid" => "eeeeeeee-0000-4000-8000-000000000002", "aggregate_type" => "carregamento", "aggregate_id" => 12,
    "payload" => ["action" => "ALERTA_FIM_CARGA", "data" => ["message" => "A carga está próxima do fim: faltam 2 sacas para a quantidade prevista."]]];
verificar($runAlert($oldPcEvent) === ["carregamento", 50], "PC antigo: o alerta fica no carregamento central 50, não no 12 de outra Dala.");
verificar(str_starts_with((string) $pdo->query($alertSql)->fetchColumn(), "A carga está próxima do fim"), "Depois: o aviso aparece no carregamento central.");
// PC novo: remote_carregamento_id do evento preparado no PC.
$newPcEvent = ["event_uuid" => "eeeeeeee-0000-4000-8000-000000000003", "aggregate_type" => "carregamento", "aggregate_id" => 12,
    "payload" => ["action" => "ALERTA_FIM_CARGA", "data" => ["message" => "faltam 1 sacas", "remote_carregamento_id" => 50]]];
verificar($runAlert($newPcEvent) === ["carregamento", 50] && $pdo->query($alertSql)->fetchColumn() === "faltam 1 sacas", "PC novo: alerta no carregamento central.");
// Carregamento desconhecido: nunca cai no id central igual ao local.
$unknown = ["event_uuid" => "eeeeeeee-0000-4000-8000-000000000004", "aggregate_type" => "carregamento", "aggregate_id" => 99,
    "payload" => ["action" => "ALERTA_FIM_CARGA", "data" => ["message" => "sem vínculo"]]];
verificar($runAlert($unknown)[0] === "carregamento_origem" && $pdo->query($alertSql)->fetchColumn() === "faltam 1 sacas", "Alerta sem carregamento central não aparece em outra carga.");

// Retorno sem carregamento ou sem leitura de origem no Central: fica na
// auditoria com aviso e o lote segue (antes lançava exceção e travava a fila).
$returnCode = $endpointBlock('$resolveLoadingId = static function') . ";\n"
    . $endpointBlock('$resolveEventLoadingId = static function') . ";\n"
    . $endpointBlock('if ($action === "RETORNO_REGISTRADO" && $entityType === "retorno")') . "\n";
$GLOBALS["avisosRetorno"] = [];
if (!function_exists("registrar_log_erro")) {
    function registrar_log_erro(Throwable $exception, string $origem = "api", array $escopo = []): void
    {
        $GLOBALS["avisosRetorno"][] = [$origem, $exception->getMessage(), $escopo];
    }
}
$runReturn = static function (array $data) use ($returnCode, $alertPdo, $repository): array {
    $companyId = 1;
    $installationId = 7;
    $installationEquipmentId = 3;
    $loadingEventsRepository = new \App\Persistencia\RepositorioCarregamentosEventos($alertPdo);
    $operationalEventsRepository = $repository;
    $action = "RETORNO_REGISTRADO";
    $entityType = "retorno";
    $entityId = 99;
    $operationalSourceId = 99;
    $eventUuid = "cccccccc-0000-4000-8000-0000000000" . random_int(10, 99);
    eval($returnCode);
    return [$entityType, $entityId];
};
verificar($runReturn(["carregamento_id" => 777, "leitura_id" => 77]) === ["retorno_origem", 99],
    "Retorno de carregamento não localizado não derruba o lote.");
verificar(count($GLOBALS["avisosRetorno"]) === 1 && $GLOBALS["avisosRetorno"][0][2]["company_id"] === 1
    && $GLOBALS["avisosRetorno"][0][2]["contexto"]["installation_id"] === 7,
    "O aviso do retorno sem carregamento leva empresa e PC.");
verificar($runReturn(["remote_carregamento_id" => 50, "leitura_id" => 123456])[0] === "retorno_origem" && count($GLOBALS["avisosRetorno"]) === 2,
    "Retorno sem leitura de origem fica só na auditoria, com aviso.");
verificar($returnedBags() === 1, "Nenhum dos dois retornos desconta saca no Central.");

// 6) O endpoint chama cada tratador, aceita a foto em JPEG e trata os eventos no reenvio.
foreach ([
    '$operationalEventsRepository->registrarOcorrencia(',
    '$operationalEventsRepository->neutralizarOcorrencias(',
    '$operationalEventsRepository->registrarRetorno(',
    '$operationalEventsRepository->registrarEvidencia(',
    '$operationalEventsRepository->registrarComandoDoPc(',
    'if ($requestContentType === "image/jpeg") {',
    '"RETORNO_REGISTRADO",',
    '"KEYENCE_IMAGEM_EVIDENCIA_RECEBIDA",',
] as $needle) {
    verificar(str_contains($source, $needle), "sincronizacao_eventos.php deve conter {$needle}");
}

echo "Central: ocorrências, retornos, fotos de falha, alerta de fim de carga e comandos do PC chegam com os mesmos números do PC.\n";
