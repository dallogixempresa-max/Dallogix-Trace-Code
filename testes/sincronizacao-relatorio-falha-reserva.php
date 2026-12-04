<?php
declare(strict_types=1);

// PC (04/12/2026): a cada finalização de carregamento o sync-worker registrava
// "Evento de sincronização não está mais reservado para falha." como
// erro_nao_tratado. O PDF do romaneio era enviado e marcado ENVIADO; em
// seguida a limpeza do snapshot falhava (armazenamento montado somente leitura
// no sync-worker, e o aviso do unlink vira ErrorException) dentro do mesmo try
// que marcava falha. A falha tentava voltar para ERRO um evento já ENVIADO,
// rowCount 0, RuntimeException e o worker morria com o resto do lote reservado.
// Este teste confere que:
// - a limpeza do snapshot que falha não marca falha nem derruba o worker;
// - marcar falha em evento já ENVIADO ou re-reservado por outra tentativa é
//   corrida benigna (não lança, não altera a linha) e não impede os demais;
// - falha real de um evento ainda reservado por esta tentativa continua ERRO.

require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioPayloadSincronizacao.php";
require_once __DIR__ . "/../servidor/src/Aplicacao/ServicoSincronizacao.php";

use App\Aplicacao\ClienteHttpSincronizacao;
use App\Aplicacao\ServicoSincronizacao;
use App\Persistencia\RepositorioFilaSincronizacao;
use App\Persistencia\RepositorioInstalacaoLocal;
use App\Persistencia\RepositorioPayloadSincronizacao;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// Igual a servidor/configuracao/ambiente.php: avisos viram exceção.
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (in_array($severity, [E_DEPRECATED, E_USER_DEPRECATED], true) || !(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
ini_set("error_log", sys_get_temp_dir() . "/trace-teste-fila-" . getmypid() . ".log");

// SQLite não entende o backoff nem o bloqueio do MySQL; o resto do SQL é o real.
final class PdoTesteFila extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = (string) preg_replace('/DATE_ADD\(NOW\(\), INTERVAL .*? SECOND\)/s', 'NOW()', $query);
        $query = str_replace(" FOR UPDATE SKIP LOCKED", "", $query);
        return parent::prepare($query, $options);
    }
}

$pdo = new PdoTesteFila("sqlite::memory:", null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$registerFunction = method_exists($pdo, "createFunction") ? [$pdo, "createFunction"] : [$pdo, "sqliteCreateFunction"];
$registerFunction("NOW", static fn (...$args): string => date("Y-m-d H:i:s") . (($args[0] ?? 0) > 0 ? ".123" : ""));
$pdo->exec("CREATE TABLE logs_auditoria (id INTEGER PRIMARY KEY AUTOINCREMENT, event_uuid TEXT, company_id INTEGER, delivered_at TEXT)");
$pdo->exec("CREATE TABLE fila_sincronizacao (id INTEGER PRIMARY KEY, company_id INTEGER, status TEXT, attempts INTEGER DEFAULT 0,
    transient_attempts INTEGER DEFAULT 0, last_error TEXT, available_at TEXT, processing_started_at TEXT)");
$pdo->exec("CREATE TABLE romaneios (id INTEGER PRIMARY KEY, company_id INTEGER, remote_romaneio_id INTEGER)");
$pdo->exec("CREATE TABLE empresas (id INTEGER PRIMARY KEY, remote_company_id INTEGER)");
$pdo->exec("CREATE TABLE instalacoes_locais (id INTEGER PRIMARY KEY, company_id INTEGER, sync_token TEXT)");

$companyId = 800000 + random_int(1, 99999);
$pdo->prepare("INSERT INTO instalacoes_locais VALUES (1, ?, ?)")->execute([$companyId, str_repeat("a", 64)]);
$pdo->exec("INSERT INTO romaneios VALUES (7, {$companyId}, 70)");

$pdf = "%PDF-1.4\n% relatorio de teste\n%%EOF\n";
$sha = hash("sha256", $pdf);
$storageRoot = dirname(__DIR__) . "/armazenamento";
$createdStorageRoot = !is_dir($storageRoot);
if ($createdStorageRoot) {
    mkdir($storageRoot, 0700);
}
$relativeFolder = "relatorios_teste_{$companyId}";
$storedPath = "{$relativeFolder}/romaneio-7-{$sha}.pdf";
mkdir($storageRoot . "/" . $relativeFolder, 0700, true);
file_put_contents($storageRoot . "/" . $storedPath, $pdf);
// Pasta sem escrita: o unlink falha como no volume :ro do sync-worker.
chmod($storageRoot . "/" . $relativeFolder, 0500);
$cleanup = static function () use ($storageRoot, $relativeFolder, $storedPath, $createdStorageRoot): void {
    @chmod($storageRoot . "/" . $relativeFolder, 0700);
    @unlink($storageRoot . "/" . $storedPath);
    @rmdir($storageRoot . "/" . $relativeFolder);
    if ($createdStorageRoot) {
        @rmdir($storageRoot);
    }
};

try {
    $calls = 0;
    $client = new ClienteHttpSincronizacao(static function (string $url, string $body, array $headers) use (&$calls): array {
        $calls++;
        return ["body" => '{"data":{"processed":1}}', "error" => "", "http_code" => 200];
    });
    $service = new ServicoSincronizacao($pdo, $client, new RepositorioPayloadSincronizacao($pdo), new RepositorioInstalacaoLocal($pdo));
    $reflection = new ReflectionClass($service);

    // 1) PDF enviado; limpeza do snapshot falha. Antes: RuntimeException.
    $pdo->exec("INSERT INTO fila_sincronizacao (id, company_id, status, processing_started_at) VALUES (21, {$companyId}, 'PROCESSANDO', '2026-12-04 10:00:00.000')");
    $pdo->exec("INSERT INTO logs_auditoria (event_uuid, company_id) VALUES ('eeeeeeee-0000-4000-8000-000000000021', {$companyId})");
    $report = [
        "id" => 21,
        "company_id" => $companyId,
        "event_uuid" => "eeeeeeee-0000-4000-8000-000000000021",
        "aggregate_type" => "romaneio",
        "aggregate_id" => 7,
        "processing_started_at" => "2026-12-04 10:00:00.000",
        "payload" => json_encode(["action" => "RELATORIO_AUDITORIA_PUBLICADO", "entity_type" => "romaneio", "entity_id" => 7, "data" => [
            "source_romaneio_id" => 7, "remote_romaneio_id" => 70, "report_path" => $storedPath,
            "sha256" => $sha, "size_bytes" => strlen($pdf),
        ]]),
    ];
    try {
        $result = $reflection->getMethod("entregarEvento")->invoke($service, $report, "https://central.test/api/sincronizacao/sincronizacao_eventos.php");
    } catch (Throwable $exception) {
        throw new RuntimeException("Limpeza do snapshot não pode derrubar o envio: " . $exception->getMessage());
    }
    $row = $pdo->query("SELECT status, last_error FROM fila_sincronizacao WHERE id = 21")->fetch();
    verificar($calls === 1 && ($result["status"] ?? "") === "ENVIADO" && $row["status"] === "ENVIADO" && $row["last_error"] === null,
        "PDF entregue fica ENVIADO mesmo se o snapshot não puder ser removido.");
    verificar(is_file($storageRoot . "/" . $storedPath), "O snapshot continua no disco quando não pode ser removido.");

    // 2) Marcar falha em lote misto: um já ENVIADO, um re-reservado por outra
    //    tentativa e um ainda reservado por esta tentativa.
    $repository = new RepositorioFilaSincronizacao($pdo);
    $pdo->exec("INSERT INTO fila_sincronizacao (id, company_id, status, processing_started_at) VALUES
        (31, {$companyId}, 'ENVIADO', NULL),
        (32, {$companyId}, 'PROCESSANDO', '2026-12-04 10:06:00.000'),
        (33, {$companyId}, 'PROCESSANDO', '2026-12-04 10:00:00.000')");
    $event = static fn (int $id): array => ["id" => $id, "company_id" => $companyId, "processing_started_at" => "2026-12-04 10:00:00.000"];
    try {
        $repository->marcarComoFalha([$event(31), $event(32), $event(33)], "HTTP 503", false);
    } catch (Throwable $exception) {
        throw new RuntimeException("Corrida benigna não pode virar erro não tratado: " . $exception->getMessage());
    }
    $status = static fn (int $id): array => $pdo->query("SELECT status, last_error, processing_started_at FROM fila_sincronizacao WHERE id = {$id}")->fetch();
    verificar($status(31)["status"] === "ENVIADO" && $status(31)["last_error"] === null, "Evento já ENVIADO não volta para ERRO.");
    verificar($status(32)["status"] === "PROCESSANDO" && $status(32)["processing_started_at"] === "2026-12-04 10:06:00.000",
        "Reserva de outra tentativa não é marcada como falha por esta.");
    verificar($status(33)["status"] === "ERRO" && $status(33)["last_error"] === "HTTP 503",
        "Falha real de evento ainda reservado por esta tentativa continua ERRO.");

    // 3) Compatibilidade: evento sem a marca da reserva (chamador antigo).
    $pdo->exec("INSERT INTO fila_sincronizacao (id, company_id, status, processing_started_at) VALUES (34, {$companyId}, 'PROCESSANDO', '2026-12-04 10:00:00.000')");
    $repository->marcarComoFalha([["id" => 34, "company_id" => $companyId]], "HTTP 500", false);
    verificar($status(34)["status"] === "ERRO", "Sem a marca da reserva, marca falha pelo status como antes.");

    // 4) A reserva devolve a marca usada para conferir a própria tentativa.
    $pdo->exec("DELETE FROM fila_sincronizacao");
    $pdo->exec("ALTER TABLE fila_sincronizacao ADD COLUMN event_uuid TEXT");
    foreach (["aggregate_type", "aggregate_id", "payload", "created_at"] as $column) {
        $pdo->exec("ALTER TABLE fila_sincronizacao ADD COLUMN {$column} TEXT");
    }
    $pdo->exec("INSERT INTO fila_sincronizacao (id, company_id, status, aggregate_type, aggregate_id, payload) VALUES (40, {$companyId}, 'PENDENTE', 'romaneio', 7, '{}')");
    $reserved = $repository->reservarLote(10, $companyId);
    $stored = $status(40);
    verificar(count($reserved) === 1 && $stored["status"] === "PROCESSANDO"
        && ($reserved[0]["processing_started_at"] ?? null) === $stored["processing_started_at"],
        "reservarLote devolve a marca processing_started_at da própria reserva.");
    $pdo->exec("UPDATE fila_sincronizacao SET processing_started_at = '2026-12-04 11:00:00.000' WHERE id = 40");
    $repository->marcarComoFalha($reserved, "HTTP 503", false);
    verificar($status(40)["status"] === "PROCESSANDO", "Reserva vencida e reapanhada não é marcada como falha pela tentativa antiga.");
} finally {
    $cleanup();
}

echo "ok\n";
