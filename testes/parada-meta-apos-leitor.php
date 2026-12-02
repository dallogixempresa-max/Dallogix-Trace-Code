<?php
declare(strict_types=1);

// Na meta do romaneio a esteira parava 83 ms depois do sensor, antes de a última
// saca chegar ao leitor (~180 ms), e ela ficava sem código (romaneio "3 sacas",
// 26/11/2026). A parada agora espera o trajeto até o leitor + 250 ms, contado da
// passagem no sensor, e TRACE_GOAL_STOP_DELAY_MS=0 volta à parada imediata.
// O servidor segura a parada: o fluxo do Node-RED não muda.

require_once __DIR__ . "/../servidor/src/Aplicacao/ServicoComandoClp.php";
require_once __DIR__ . "/../servidor/src/Aplicacao/ServicoGatewayClp.php";
require_once __DIR__ . "/../servidor/src/Aplicacao/ServicoPausasCarregamento.php";

use App\Aplicacao\ServicoComandoClp;
use App\Aplicacao\ServicoGatewayClp;
use App\Aplicacao\ServicoPausasCarregamento;

function record_operational_event(PDO $connection, array $user, string $action, string $entityType, int $entityId, array $payload = []): void
{
}

function registrar_log_erro(Throwable $exception, string $origem = "api"): void
{
}

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** Roda em processo limpo: trace_scanner_timing() guarda a configuração. */
function em_processo(array $env, string $expression): mixed
{
    $code = 'require ' . var_export(__DIR__ . '/../servidor/api/operacoes/temporizacao_leitor.php', true) . ';'
        . 'try { echo json_encode(' . $expression . '); } catch (Throwable $e) { echo json_encode(["error" => $e->getMessage()]); }';
    $vars = '';
    foreach ($env as $key => $value) {
        $vars .= escapeshellarg("$key=$value") . ' ';
    }
    $output = shell_exec('env -i ' . $vars . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code));
    return json_decode((string) $output, true);
}

// ---------------------------------------------------------------- 1) prazo
// Padrão: 0,125 m a 0,7 m/s = 179 ms até o leitor, + 250 ms.
$timing = em_processo([], 'trace_scanner_timing()');
verificar(($timing["goal_stop_delay_ms"] ?? null) === 429, "O atraso padrão deve ser 179 + 250 ms: " . json_encode($timing));
$timing = em_processo(["TRACE_SENSOR_TO_READER_DISTANCE_M" => "0.5", "TRACE_BELT_SPEED_M_S" => "0.5"], 'trace_scanner_timing()');
verificar(($timing["goal_stop_delay_ms"] ?? null) === 1250, "1 s de trajeto + 250 ms: " . json_encode($timing));
verificar(em_processo(["TRACE_GOAL_STOP_DELAY_MS" => "600"], 'trace_scanner_timing()["goal_stop_delay_ms"]') === 600, "Valor configurado deve ser usado.");
verificar(em_processo(["TRACE_GOAL_STOP_DELAY_MS" => "0"], 'trace_scanner_timing()["goal_stop_delay_ms"]') === 0, "0 desliga o atraso.");
verificar(em_processo(["TRACE_GOAL_STOP_DELAY_MS" => "99999"], 'trace_scanner_timing()["goal_stop_delay_ms"]') === 3000, "O atraso é limitado a 3 s.");
verificar(em_processo(["TRACE_GOAL_STOP_DELAY_MS" => "abc"], 'trace_scanner_timing()["goal_stop_delay_ms"]') === 429, "Valor inválido volta ao padrão.");

$agora = 1_800_000_000_000;
verificar(em_processo([], "trace_goal_stop_release_in_ms($agora, $agora)") === 429, "Passagem agora: espera o atraso inteiro.");
verificar(em_processo([], "trace_goal_stop_release_in_ms($agora - 100, $agora)") === 329, "Passagem há 100 ms: faltam 329 ms.");
verificar(em_processo([], "trace_goal_stop_release_in_ms($agora - 5000, $agora)") === 0, "Passagem reenviada atrasada: para na hora.");
verificar(em_processo([], "trace_goal_stop_release_in_ms($agora + 60000, $agora)") === 429, "Relógio adiantado nunca passa do atraso configurado.");
verificar(em_processo(["TRACE_GOAL_STOP_DELAY_MS" => "0"], "trace_goal_stop_release_in_ms($agora, $agora)") === 0, "Desligado: parada imediata.");

// ------------------------------------------------- banco (SQLite, dialeto MySQL)
final class PdoMeta extends PDO
{
    public function __construct()
    {
        parent::__construct("sqlite::memory:", null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $ms = "strftime('%Y-%m-%d %H:%M:%f', 'now')";
        $query = str_replace(
            [
                "DATE_ADD(NOW(3), INTERVAL :release_us MICROSECOND)",
                "DATE_ADD(NOW(3), INTERVAL 2 MINUTE)",
                "TIMESTAMPDIFF(SECOND, d.last_seen_at, NOW())",
                " FOR UPDATE SKIP LOCKED",
                " FOR UPDATE",
                "NOW(3)",
            ],
            [
                "strftime('%Y-%m-%d %H:%M:%f', 'now', '+' || (:release_us / 1000000.0) || ' seconds')",
                "strftime('%Y-%m-%d %H:%M:%f', 'now', '+2 minutes')",
                "0",
                "",
                "",
                $ms,
            ],
            $query,
        );
        return parent::prepare($query, $options);
    }
}

$pdo = new PdoMeta();
$pdo->exec("CREATE TABLE carregamentos (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, equipment_id INTEGER NOT NULL, remote_carregamento_id INTEGER, state TEXT NOT NULL, stop_reason TEXT, operator_alert TEXT)");
$pdo->exec("CREATE TABLE solicitacoes_comandos_clp (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, equipment_id INTEGER NOT NULL, carregamento_id INTEGER NOT NULL, command TEXT NOT NULL, requested_by INTEGER, status TEXT NOT NULL DEFAULT 'PENDENTE', requested_at TEXT DEFAULT CURRENT_TIMESTAMP, liberar_apos TEXT, claimed_at TEXT, claimed_by_device_id INTEGER, expires_at TEXT, completed_at TEXT, response_message TEXT, remote_command_id INTEGER)");
$pdo->exec("CREATE TABLE equipamentos (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, remote_equipment_id INTEGER, equipment_code TEXT)");
$pdo->exec("CREATE TABLE status_dispositivos (equipment_id INTEGER NOT NULL, device_type TEXT NOT NULL, status TEXT NOT NULL, last_seen_at TEXT)");
$pdo->exec("CREATE TABLE leituras (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, carregamento_id INTEGER NOT NULL, offline_event_id TEXT, result TEXT NOT NULL, conta_na_meta INTEGER NOT NULL DEFAULT 1)");
$pdo->exec("CREATE TABLE romaneio_itens (id INTEGER PRIMARY KEY AUTOINCREMENT, romaneio_id INTEGER NOT NULL, truck_id INTEGER, planned_quantity INTEGER NOT NULL)");
$pdo->exec("CREATE TABLE eventos_sensor (id INTEGER PRIMARY KEY AUTOINCREMENT, carregamento_id INTEGER NOT NULL, equipment_id INTEGER NOT NULL, conta_na_meta INTEGER NOT NULL DEFAULT 1, event_at_epoch_ms INTEGER)");
$pdo->exec("INSERT INTO equipamentos (id, company_id, remote_equipment_id, equipment_code) VALUES (1, 1, 11, 'DALA-01')");
$pdo->exec("INSERT INTO status_dispositivos (equipment_id, device_type, status, last_seen_at) VALUES (1, 'CLP', 'ONLINE', CURRENT_TIMESTAMP)");
$pdo->exec("INSERT INTO carregamentos (id, company_id, equipment_id, remote_carregamento_id, state) VALUES (135, 1, 1, 121, 'CARREGANDO')");

// ------------------------------- 2) instante da última passagem contada
$passagem = static function (int $eventAt, int $counts = 1) use ($pdo): void {
    $pdo->prepare("INSERT INTO eventos_sensor (carregamento_id, equipment_id, conta_na_meta, event_at_epoch_ms) VALUES (135, 1, ?, ?)")
        ->execute([$counts, $eventAt]);
};
$passagem(1000);
$passagem(2000);
verificar(ServicoPausasCarregamento::ultimaPassagemContadaEm($pdo, 135, 1) === 2000, "A última contada é a de 2000.");
$passagem(3400, 0);
verificar(ServicoPausasCarregamento::ultimaPassagemContadaEm($pdo, 135, 1) === 2000, "Passagem fora da quantidade não muda a última contada.");
verificar(ServicoPausasCarregamento::ultimaPassagemContadaEm($pdo, 999, 1) === 0, "Carregamento sem passagens: 0.");

// --------------------------------------- 3) a pausa da meta nasce segurada
$servico = new ServicoComandoClp($pdo);
$gateway = new ServicoGatewayClp($pdo);
$ator = ["id" => null, "company_id" => 1];
$comando = static fn (int $id): array => $pdo->query("SELECT * FROM solicitacoes_comandos_clp WHERE id = $id")->fetch();
$reiniciar = static function () use ($pdo): void {
    $pdo->exec("DELETE FROM solicitacoes_comandos_clp");
    $pdo->exec("UPDATE carregamentos SET state = 'CARREGANDO', stop_reason = NULL, operator_alert = NULL WHERE id = 135");
};

$reiniciar();
$parada = $servico->solicitarParadaAoAtingirMetaRomaneio($ator, 135, 429);
verificar($parada["stop_release_in_ms"] === 429 && $parada["physical_stop_request_status"] === "PENDENTE", "A parada da meta informa o prazo ao node-red: " . json_encode($parada));
$id = (int) $parada["command_request_id"];
$faltaMs = (float) $pdo->query("SELECT (julianday(liberar_apos) - julianday('now')) * 86400000 FROM solicitacoes_comandos_clp WHERE id = $id")->fetchColumn();
verificar($faltaMs > 0 && $faltaMs <= 440, "A pausa nova da meta fica segurada por até 429 ms (faltam " . round($faltaMs) . " ms).");
verificar($gateway->reservarComando(1, 7) === null, "O ciclo de 2 s não entrega a parada antes do prazo.");
verificar($comando($id)["status"] === "PENDENTE", "A parada segurada continua PENDENTE.");

// A reserva prioritária adiantada (fluxo antigo do node-red, que não espera)
// aguarda o que falta e entrega, em vez de devolver vazio.
$inicio = microtime(true);
$reservada = $gateway->reservarComando(1, 7, $id);
$esperouMs = (microtime(true) - $inicio) * 1000;
verificar($reservada !== null && (int) $reservada["id"] === $id, "A reserva prioritária adiantada espera e entrega a parada.");
verificar($esperouMs < 3000, "A espera é limitada ao prazo (levou " . round($esperouMs) . " ms).");
verificar($comando($id)["status"] !== "PENDENTE", "Depois da espera a parada foi entregue ao gateway.");

// Sem prazo (parada imediata configurada): nada é segurado.
$reiniciar();
$parada = $servico->solicitarParadaAoAtingirMetaRomaneio($ator, 135, 0);
$id = (int) $parada["command_request_id"];
verificar($parada["stop_release_in_ms"] === 0 && $comando($id)["liberar_apos"] === null, "Com atraso 0 a pausa não é segurada.");
$reservada = $gateway->reservarComando(1, 7);
verificar($reservada !== null && (int) $reservada["id"] === $id, "Sem prazo, o ciclo normal entrega a parada.");

// Um prazo que não é da meta (longe demais) não prende a requisição do gateway.
$reiniciar();
$parada = $servico->solicitarParadaAoAtingirMetaRomaneio($ator, 135, 429);
$id = (int) $parada["command_request_id"];
$pdo->exec("UPDATE solicitacoes_comandos_clp SET liberar_apos = strftime('%Y-%m-%d %H:%M:%f', 'now', '+1 hour') WHERE id = $id");
$inicio = microtime(true);
verificar($gateway->reservarComando(1, 7, $id) === null, "Prazo fora do limite: a reserva devolve vazio.");
verificar((microtime(true) - $inicio) * 1000 < 500, "E não fica esperando.");

// ----------------- 4) parada urgente na mesma pausa deixa de esperar o leitor
$reiniciar();
$parada = $servico->solicitarParadaAoAtingirMetaRomaneio($ator, 135, 3000);
$id = (int) $parada["command_request_id"];
$incorreto = $servico->solicitarParadaPorProdutoIncorreto($ator, 135, "Produto fora do romaneio ou da quantidade prevista");
verificar((int) $incorreto["command_request_id"] === $id, "O produto incorreto reaproveita a pausa pendente da meta.");
verificar($comando($id)["liberar_apos"] === null, "A parada por produto incorreto não herda a espera da meta.");
$reservada = $gateway->reservarComando(1, 7);
verificar($reservada !== null && (int) $reservada["id"] === $id, "A parada urgente sai no primeiro CLAIM.");

// O mesmo vale para o excesso que reaproveita a pausa da meta.
$reiniciar();
$parada = $servico->solicitarParadaAoAtingirMetaRomaneio($ator, 135, 3000);
$id = (int) $parada["command_request_id"];
$excesso = $servico->solicitarParadaPorExcesso($ator, 135);
verificar((int) $excesso["command_request_id"] === $id, "O excesso reaproveita a pausa pendente da meta: " . json_encode($excesso));
verificar($comando($id)["liberar_apos"] === null, "A parada por excesso não herda a espera da meta.");

// --------------------------------------- 5) ligações no código que usa as regras
$root = __DIR__ . "/..";
// A regra da meta foi para meta_carregamento.php (usada pelo registro do pulso e pela leitura).
$eventApi = (string) file_get_contents("$root/servidor/api/operacoes/sensor_eventos.php")
    . (string) file_get_contents("$root/servidor/api/operacoes/meta_carregamento.php");
$migracao = (string) file_get_contents("$root/banco-de-dados/migrations/086_parada_meta_apos_leitor.sql");
verificar(preg_match('/\$countsTowardPlan\s*\?\s*trace_goal_stop_release_in_ms\(max\(\s*\$eventAtEpochMs,\s*ServicoPausasCarregamento::ultimaPassagemContadaEm\(.*?\),\s*\)\)\s*:\s*0,/s', $eventApi) === 1, "O prazo conta da passagem contada mais recente e só vale para a saca que fecha a meta.");
verificar(str_contains($eventApi, '"stop_release_in_ms" => $targetStop["stop_release_in_ms"] ?? 0'), "A resposta informa ao node-red quanto falta.");
verificar(!str_contains($eventApi, "passagemAposMeta"), "A contagem de sacas não muda nesta correção.");
verificar(str_contains($migracao, "ADD COLUMN liberar_apos DATETIME(3) NULL") && str_contains($migracao, "information_schema.columns"), "A migração cria liberar_apos e pode ser repetida.");

echo "Parada da meta: espera a última saca passar pelo leitor (padrão 429 ms), a reserva adiantada espera o prazo e a parada urgente não herda a espera.\n";
