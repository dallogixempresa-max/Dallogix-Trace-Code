<?php
declare(strict_types=1);

// Modo leitor: a saca 50 pede a parada da meta e a carga vai para PAUSADO. Se o
// PAUSAR falha no Node-RED (ERRO na escrita Modbus ou prazo expirado) a esteira
// segue andando, e a meta não pede parada de novo com a carga PAUSADO. A saca
// excedente (51, 52...) passa a pedir a parada por excesso: reaproveita a pausa
// pendente ou envia um PAUSAR novo; com a parada já confirmada não reenvia nada.

putenv("TRACE_SCANNER_LINK_MODE=leitor");
require_once __DIR__ . "/../servidor/api/operacoes/meta_carregamento.php";
require_once __DIR__ . "/../servidor/api/operacoes/modo_leitor.php";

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

final class PdoLeitorExcesso extends PDO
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
                "strftime('%Y-%m-%d %H:%M:%f', 'now')",
            ],
            $query,
        );
        return parent::prepare($query, $options);
    }
}

$pdo = new PdoLeitorExcesso();
$pdo->exec("CREATE TABLE carregamentos (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, equipment_id INTEGER NOT NULL, remote_carregamento_id INTEGER, state TEXT NOT NULL, stop_reason TEXT, operator_alert TEXT)");
$pdo->exec("CREATE TABLE solicitacoes_comandos_clp (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, equipment_id INTEGER NOT NULL, carregamento_id INTEGER NOT NULL, command TEXT NOT NULL, requested_by INTEGER, status TEXT NOT NULL DEFAULT 'PENDENTE', requested_at TEXT DEFAULT CURRENT_TIMESTAMP, liberar_apos TEXT, claimed_at TEXT, claimed_by_device_id INTEGER, expires_at TEXT, completed_at TEXT, response_message TEXT, remote_command_id INTEGER)");
$pdo->exec("CREATE TABLE equipamentos (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, remote_equipment_id INTEGER, equipment_code TEXT)");
$pdo->exec("CREATE TABLE status_dispositivos (equipment_id INTEGER NOT NULL, device_type TEXT NOT NULL, status TEXT NOT NULL, last_seen_at TEXT)");
$pdo->exec("CREATE TABLE romaneio_itens (id INTEGER PRIMARY KEY AUTOINCREMENT, romaneio_id INTEGER NOT NULL, truck_id INTEGER, planned_quantity INTEGER NOT NULL)");
$pdo->exec("CREATE TABLE eventos_sensor (id INTEGER PRIMARY KEY AUTOINCREMENT, carregamento_id INTEGER NOT NULL, equipment_id INTEGER NOT NULL, conta_na_meta INTEGER NOT NULL DEFAULT 1, event_at_epoch_ms INTEGER)");
$pdo->exec("CREATE TABLE leituras (id INTEGER PRIMARY KEY AUTOINCREMENT, sensor_event_id INTEGER, conta_na_meta INTEGER)");
$pdo->exec("CREATE TABLE logs_auditoria (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, metadata TEXT)");
$pdo->exec("INSERT INTO equipamentos (id, company_id, remote_equipment_id, equipment_code) VALUES (1, 1, 11, 'DALA-01')");
$pdo->exec("INSERT INTO status_dispositivos (equipment_id, device_type, status, last_seen_at) VALUES (1, 'CLP', 'ONLINE', CURRENT_TIMESTAMP)");
$pdo->exec("INSERT INTO carregamentos (id, company_id, equipment_id, remote_carregamento_id, state) VALUES (135, 1, 1, 121, 'CARREGANDO')");
// Carga com 2 produtos, 50 sacas no total.
$pdo->exec("INSERT INTO romaneio_itens (romaneio_id, truck_id, planned_quantity) VALUES (9, NULL, 30), (9, NULL, 20)");

$ator = ["id" => null, "company_id" => 1];
$carga = static fn (): array => $pdo->query("SELECT * FROM carregamentos WHERE id = 135")->fetch();
$pausas = static fn (): array => $pdo->query("SELECT id, status FROM solicitacoes_comandos_clp WHERE command = 'PAUSAR_CARREGAMENTO' ORDER BY id")->fetchAll();
$passagens = static function (int $quantas) use ($pdo): void {
    $base = (int) $pdo->query("SELECT COUNT(*) FROM eventos_sensor")->fetchColumn();
    for ($i = 1; $i <= $quantas; $i++) {
        $pdo->prepare("INSERT INTO eventos_sensor (carregamento_id, equipment_id, conta_na_meta, event_at_epoch_ms) VALUES (135, 1, 1, ?)")
            ->execute([1_000_000 + ($base + $i) * 1000]);
    }
};
$metaDaSaca = static function () use ($pdo, $carga): array {
    return trace_loading_goal_check($pdo, 1, ["romaneio_id" => 9, "truck_id" => null] + $carga(), 135, 1, true, 2_000_000);
};

// Saca 50: a meta pede a parada e a carga vai para PAUSADO.
$passagens(50);
$meta = $metaDaSaca();
verificar(($meta["target_stop"]["command_request_id"] ?? null) !== null, "A saca 50 pede a parada da meta: " . json_encode($meta));
verificar($carga()["state"] === "PAUSADO" && $carga()["stop_reason"] === "COTA_ROMANEIO_ATINGIDA", "A carga fica PAUSADO pela meta.");
$pausaDaMeta = (int) $meta["target_stop"]["command_request_id"];

// O PAUSAR falha no Node-RED: a esteira continua andando.
$pdo->exec("UPDATE solicitacoes_comandos_clp SET status = 'ERRO', response_message = 'Falha na escrita Modbus' WHERE id = $pausaDaMeta");

// Saca 51 (código válido de um produto que ainda tem cota, ou ERROR): excesso.
// A meta não pede parada com a carga PAUSADO...
$meta = $metaDaSaca();
verificar($meta["target_stop"] === null, "Com a carga PAUSADO a meta não pede parada (por isso a saca excedente precisa pedir).");
// ...então a saca excedente pede a parada por excesso, que envia um PAUSAR novo.
$parada = trace_reader_excess_stop($pdo, $ator, 135, $carga());
verificar($parada !== null && ($parada["command_request_id"] ?? null) !== null, "A saca 51 pede a parada de novo: " . json_encode($parada));
$lista = $pausas();
verificar(count($lista) === 2 && $lista[1]["status"] === "PENDENTE" && (int) $lista[1]["id"] === (int) $parada["command_request_id"],
    "Um PAUSAR novo fica pendente para o Node-RED: " . json_encode($lista));
verificar($carga()["state"] === "PAUSADO" && $carga()["stop_reason"] === "COTA_ROMANEIO_ATINGIDA",
    "A parada continua sendo a da meta (o motivo não muda).");

// Saca 52 com esse PAUSAR ainda pendente: reaproveita, não duplica.
$parada52 = trace_reader_excess_stop($pdo, $ator, 135, $carga());
verificar((int) ($parada52["command_request_id"] ?? 0) === (int) $parada["command_request_id"] && count($pausas()) === 2,
    "A saca 52 reaproveita o PAUSAR pendente.");

// O CLP confirma a parada: saca excedente que chegar depois (fila offline,
// capturada antes da parada) não reenvia PAUSAR para a esteira já parada.
$pdo->exec("UPDATE solicitacoes_comandos_clp SET status = 'APLICADO' WHERE id = " . (int) $parada["command_request_id"]);
verificar(trace_reader_excess_stop($pdo, $ator, 135, $carga()) === null && count($pausas()) === 2,
    "Com a parada confirmada pelo CLP não há reenvio.");

// Carga ainda CARREGANDO/FINALIZANDO: quem pede a parada é a meta.
$pdo->exec("UPDATE carregamentos SET state = 'CARREGANDO', stop_reason = NULL WHERE id = 135");
verificar(trace_reader_excess_stop($pdo, $ator, 135, $carga()) === null && count($pausas()) === 2,
    "Em CARREGANDO a saca excedente não pede parada por aqui (a meta pede).");

// Ligação no endpoint: só no modo leitor, depois da meta, quando nem a meta nem
// o produto incorreto pediram parada; o resultado acorda o Node-RED.
$leitura = (string) file_get_contents(__DIR__ . "/../servidor/api/operacoes/leituras.php");
$readerExcess = (int) strpos($leitura, '$readerExcess = $readerCountsMode && $physicalExcess;');
$chamada = (int) strpos($leitura, 'if ($readerExcess && $wrongProductStop === null && ($goalCheck["target_stop"] ?? null) === null) {');
verificar($readerExcess > 0 && $chamada > $readerExcess
    && $chamada > (int) strpos($leitura, '$goalCheck = trace_loading_goal_check(')
    && $chamada < (int) strpos($leitura, '$pdo->commit();' . "\n// Parada pedida agora"),
    "A saca excedente do modo leitor pede a parada antes do commit.");
verificar(preg_match('/trace_reader_excess_stop\(\$pdo, \$usuarioAtor, \(int\) \$loadingId, \$loading\);\s*if \(\$readerExcessStop !== null\) \{\s*\$stopDetails = \$readerExcessStop;/', $leitura) === 1,
    "O PAUSAR pedido pela saca excedente acorda o Node-RED (stopDetails).");

echo "Modo leitor: saca excedente com a parada da meta falha pede o PAUSAR de novo; com a parada confirmada não reenvia.\n";
