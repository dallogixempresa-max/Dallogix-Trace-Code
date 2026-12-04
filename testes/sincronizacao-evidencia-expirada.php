<?php
declare(strict_types=1);

// Foto de falha que vence o prazo no PC (expirar_solicitacoes_imagem_keyence,
// chamada pelo keyence_worker) virava ERRO só no PC: nenhum evento subia e o
// Central mantinha a solicitação PENDENTE, com imagens_com_falha = 0. Este
// teste roda a função real do PC (SQLite com as expressões de data do MySQL
// traduzidas), prepara o evento como o sync_worker e aplica no Central o
// trecho real de sincronizacao_eventos.php.

putenv("TRACE_INSTALLATION_MODE=local");
require_once __DIR__ . "/../servidor/configuracao/observabilidade.php";
require_once __DIR__ . "/../servidor/configuracao/ambiente.php";
require_once __DIR__ . "/../servidor/configuracao/eventos.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioPayloadSincronizacao.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioEventosOperacionaisSincronizados.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioCarregamentosEventos.php";

use App\Persistencia\RepositorioCarregamentosEventos;
use App\Persistencia\RepositorioEventosOperacionaisSincronizados;
use App\Persistencia\RepositorioPayloadSincronizacao;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** SQLite com NOW(3) e INTERVAL ... MICROSECOND do MySQL. */
final class PdoDataMysql extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = preg_replace_callback(
            '/NOW\(3\) - INTERVAL (\d+) MICROSECOND/',
            static fn(array $m): string => "strftime('%Y-%m-%d %H:%M:%f', 'now', '-" . ((int) $m[1] / 1000000) . " seconds')",
            $query,
        );
        return parent::prepare(str_replace("NOW(3)", "strftime('%Y-%m-%d %H:%M:%f', 'now')", $query), $options);
    }
}

/** Trecho do endpoint a partir de $start até a chave que fecha o bloco. */
function trechoDoEndpoint(string $source, string $start): string
{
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
}

$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];

// ---------- PC ----------
$pc = new PdoDataMysql("sqlite::memory:", null, null, $options);
$pc->exec("CREATE TABLE carregamentos (id INTEGER PRIMARY KEY, company_id INTEGER, remote_carregamento_id INTEGER)");
$pc->exec("CREATE TABLE eventos_sensor (id INTEGER PRIMARY KEY, event_uuid TEXT)");
$pc->exec("CREATE TABLE solicitacoes_imagens_evidencia (id INTEGER PRIMARY KEY, sensor_event_id INTEGER, carregamento_id INTEGER, equipment_id INTEGER, reason TEXT, status TEXT, requested_at TEXT, captured_at TEXT, image_sha256 TEXT, error_message TEXT, updated_at TEXT)");
$pc->exec("CREATE TABLE logs_auditoria (id INTEGER PRIMARY KEY AUTOINCREMENT, event_uuid TEXT, company_id INTEGER, user_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, metadata TEXT)");
$pc->exec("CREATE TABLE fila_sincronizacao (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, event_uuid TEXT, aggregate_type TEXT, aggregate_id INTEGER, payload TEXT)");
$pc->exec("INSERT INTO carregamentos VALUES (12, 1, 50)");
$pc->exec("INSERT INTO eventos_sensor VALUES (40, 'dddddddd-0000-4000-8000-000000000040'), (42, 'dddddddd-0000-4000-8000-000000000042'), (43, 'dddddddd-0000-4000-8000-000000000043')");
$pc->exec("INSERT INTO solicitacoes_imagens_evidencia (id, sensor_event_id, carregamento_id, equipment_id, reason, status, requested_at) VALUES
    (31, 40, 12, 3, 'SEM_LEITURA', 'PENDENTE', '2000-01-01 10:00:00.000'),
    (32, 42, 12, 3, 'PRODUTO_INCORRETO', 'CAPTURADA', '2000-01-01 10:00:00.000'),
    (33, 43, 12, 3, 'SEM_LEITURA', 'PENDENTE', strftime('%Y-%m-%d %H:%M:%f', 'now'))");

verificar(expirar_solicitacoes_imagem_keyence($pc, 3) === 1, "Só a foto vencida expira (mesma regra de antes).");
verificar($pc->query("SELECT status FROM solicitacoes_imagens_evidencia ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) === ["ERRO", "CAPTURADA", "PENDENTE"],
    "Estados no PC continuam os mesmos de antes da correção.");
$queued = $pc->query("SELECT * FROM fila_sincronizacao")->fetchAll();
verificar(count($queued) === 1 && $queued[0]["aggregate_type"] === "evidence_request" && (int) $queued[0]["aggregate_id"] === 31,
    "A foto expirada gera um evento evidence_request para o Central.");
verificar(json_decode($queued[0]["payload"], true)["action"] === "IMAGEM_EVIDENCIA_EXPIRADA", "Ação do evento de prazo.");
verificar(expirar_solicitacoes_imagem_keyence($pc, 3) === 0 && (int) $pc->query("SELECT COUNT(*) FROM fila_sincronizacao")->fetchColumn() === 1,
    "Nova passagem do worker não repete o evento.");

// No Central a mesma função (chamada pelo relatório) não cria eventos.
putenv("TRACE_INSTALLATION_MODE=central");
$pc->exec("UPDATE solicitacoes_imagens_evidencia SET status = 'PENDENTE', requested_at = '2000-01-01 10:00:00.000' WHERE id = 33");
verificar(expirar_solicitacoes_imagem_keyence($pc, null, [12]) === 1, "O Central continua expirando como antes.");
verificar((int) $pc->query("SELECT COUNT(*) FROM fila_sincronizacao")->fetchColumn() === 1, "O Central não enfileira eventos de prazo.");
putenv("TRACE_INSTALLATION_MODE=local");

// O sync_worker completa o evento com o estado atual da solicitação.
$prepared = (new RepositorioPayloadSincronizacao($pc))->prepararEvento($queued[0]);
verificar($prepared["data"]["evidence_request"]["status"] === "ERRO"
    && $prepared["data"]["evidence_request"]["sensor_event_uuid"] === "dddddddd-0000-4000-8000-000000000040"
    && $prepared["data"]["remote_carregamento_id"] === 50,
    "O evento leva ERRO, a passagem e o carregamento central.");

// ---------- Central ----------
$central = new PDO("sqlite::memory:", null, null, $options);
$central->exec("CREATE TABLE carregamentos (id INTEGER PRIMARY KEY, company_id INTEGER, equipment_id INTEGER, remote_installation_id INTEGER, remote_carregamento_id INTEGER)");
$central->exec("CREATE TABLE eventos_sensor (id INTEGER PRIMARY KEY, carregamento_id INTEGER, equipment_id INTEGER, event_uuid TEXT UNIQUE, conta_na_meta INTEGER DEFAULT 1)");
$central->exec("CREATE TABLE solicitacoes_imagens_evidencia (id INTEGER PRIMARY KEY AUTOINCREMENT, sensor_event_id INTEGER NOT NULL UNIQUE, carregamento_id INTEGER NOT NULL, equipment_id INTEGER, reason TEXT NOT NULL DEFAULT 'SEM_LEITURA', status TEXT NOT NULL DEFAULT 'PENDENTE', requested_at TEXT NOT NULL, captured_at TEXT, image_sha256 TEXT, error_message TEXT)");
$central->exec("CREATE TABLE imagens (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, carregamento_id INTEGER, equipment_id INTEGER, reading_id INTEGER, path TEXT NOT NULL, reason TEXT NOT NULL, captured_at TEXT NOT NULL)");
$central->exec("CREATE TABLE leituras (id INTEGER PRIMARY KEY, company_id INTEGER, carregamento_id INTEGER, sensor_event_id INTEGER, sync_event_uuid TEXT, result TEXT, conta_na_meta INTEGER DEFAULT 1)");
$central->exec("INSERT INTO carregamentos VALUES (50, 1, 3, 7, 12)");
$central->exec("INSERT INTO eventos_sensor (id, carregamento_id, equipment_id, event_uuid) VALUES (400, 50, 3, 'dddddddd-0000-4000-8000-000000000040')");
$central->exec("INSERT INTO solicitacoes_imagens_evidencia (sensor_event_id, carregamento_id, equipment_id, reason, status, requested_at) VALUES (400, 50, 3, 'SEM_LEITURA', 'PENDENTE', '2026-12-01 10:00:00.000')");
$summary = static fn(string $status): int => (int) $central->query(
    "SELECT COUNT(*) FROM solicitacoes_imagens_evidencia i WHERE i.carregamento_id = 50 AND i.status " . $status,
)->fetchColumn();
verificar($summary("IN ('PENDENTE','CAPTURANDO')") === 1 && $summary("= 'ERRO'") === 0, "Antes do evento: Central mostra a foto pendente.");

$source = (string) file_get_contents(__DIR__ . "/../servidor/api/sincronizacao/sincronizacao_eventos.php");
verificar(str_contains($source, '"IMAGEM_EVIDENCIA_EXPIRADA",'), "O reenvio do evento de prazo também é aplicado no Central.");
$code = trechoDoEndpoint($source, '$resolveLoadingId = static function') . ";\n"
    . trechoDoEndpoint($source, '$resolveEventLoadingId = static function') . ";\n"
    . trechoDoEndpoint($source, 'if ($entityType === "evidence_request" && is_array($data["evidence_request"] ?? null)');
$applyCentral = static function (array $vars) use ($code): ?int {
    extract($vars);
    $entityId = 0;
    eval($code . ";");
    return $entityId;
};
$applied = $applyCentral([
    "companyId" => 1,
    "installationId" => 7,
    "installationEquipmentId" => 3,
    "loadingEventsRepository" => new RepositorioCarregamentosEventos($central),
    "operationalEventsRepository" => new RepositorioEventosOperacionaisSincronizados($central),
    "entityType" => "evidence_request",
    "action" => "IMAGEM_EVIDENCIA_EXPIRADA",
    "data" => $prepared["data"],
    "evidenceImageUpload" => null,
    "eventKey" => strtolower((string) $queued[0]["event_uuid"]),
    "evidenceStorageRoot" => sys_get_temp_dir(),
]);
verificar($applied > 0, "O Central aplica o evento na solicitação espelhada.");
verificar($summary("IN ('PENDENTE','CAPTURANDO')") === 0 && $summary("= 'ERRO'") === 1,
    "Depois: imagens_com_falha = 1 e imagens_pendentes = 0 no Central (mesma consulta do resumo).");
verificar($central->query("SELECT error_message FROM solicitacoes_imagens_evidencia")->fetchColumn() === "Imagem do Keyence não recebida no prazo configurado.",
    "O motivo da falha chega ao Central.");

// Migrations novas reexecutáveis após falha no meio (padrão da 067).
foreach (["096_ocorrencias_retornos_sincronizados.sql", "097_comandos_clp_origem_pc.sql"] as $migration) {
    $sql = (string) file_get_contents(__DIR__ . "/../banco-de-dados/migrations/" . $migration);
    preg_match_all('/CREATE PROCEDURE (\w+)/', $sql, $procedures);
    verificar($procedures[1] !== [], "{$migration} sem procedimento.");
    foreach ($procedures[1] as $procedure) {
        $drop = strpos($sql, "DROP PROCEDURE IF EXISTS {$procedure};");
        verificar($drop !== false && $drop < strpos($sql, "CREATE PROCEDURE {$procedure}"), "{$migration} precisa remover {$procedure} antes de criar.");
    }
}

echo "PC envia a foto vencida no prazo e o Central passa a mostrar a falha da câmera.\n";
