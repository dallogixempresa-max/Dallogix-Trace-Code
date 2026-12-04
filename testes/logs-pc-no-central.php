<?php
declare(strict_types=1);

// PC → Central: os logs_erros do PC (queda de CLP/sensor/leitor/scanner,
// "romaneio central ignorado", exceções) e o resumo da fila local nunca
// chegavam ao Central; o ADMIN_EMPRESA não via nada das Dalas em Logs de
// erros. Agora o heartbeat leva os logs novos (com limite) e o resumo da fila,
// e o Central grava com company_id e a instalação/Dala de origem.

require_once __DIR__ . "/../servidor/src/Aplicacao/DiagnosticoLocalPcIndustrial.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioLogsErrosPcIndustrial.php";

use App\Aplicacao\DiagnosticoLocalPcIndustrial;
use App\Persistencia\RepositorioLogsErrosPcIndustrial;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$logsTable = "CREATE TABLE logs_erros (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NULL, user_id INTEGER NULL, origem TEXT NOT NULL, mensagem TEXT NOT NULL, contexto TEXT NULL, criado_em TEXT DEFAULT CURRENT_TIMESTAMP)";

// ---------------- PC ----------------
$pc = new PDO("sqlite::memory:", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pc->exec($logsTable);
$pc->exec("CREATE TABLE fila_sincronizacao (id INTEGER PRIMARY KEY, company_id INTEGER, status TEXT, last_error TEXT NULL, created_at TEXT)");
$pc->exec("CREATE TABLE sync_dead_letter_queue (id INTEGER PRIMARY KEY, last_error TEXT, resolved_at TEXT NULL)");
$pc->exec("CREATE TABLE instalacoes_locais (id INTEGER PRIMARY KEY, last_remote_sync_at TEXT NULL, last_remote_sync_error TEXT NULL)");
$pc->exec("INSERT INTO fila_sincronizacao VALUES
    (1, 1, 'ENVIADO', NULL, '2026-12-01 10:00:00'),
    (2, 1, 'PENDENTE', NULL, '2026-12-01 10:01:00'),
    (3, 1, 'ERRO', 'HTTP 503', '2026-12-01 10:02:00'),
    (4, 1, 'PROCESSANDO', NULL, '2026-12-01 10:03:00')");
$pc->exec("INSERT INTO sync_dead_letter_queue VALUES (1, 'HTTP 422: Produto inválido', NULL), (2, 'resolvido', '2026-12-01')");
$pc->exec("INSERT INTO instalacoes_locais VALUES (1, '2026-12-01 10:05:00', 'Central indisponível')");

$summary = DiagnosticoLocalPcIndustrial::resumoFila($pc);
verificar($summary["pending"] === 2, "Pendentes = PENDENTE + PROCESSANDO.");
verificar($summary["processing"] === 1, "PROCESSANDO separado.");
// Um único resumo alimenta os dois campos do heartbeat com os mesmos números.
require_once __DIR__ . "/../servidor/src/Aplicacao/ResumoFilaSincronizacaoPc.php";
$syncQueue = \App\Aplicacao\ResumoFilaSincronizacaoPc::doResumoLocal($summary);
verificar($syncQueue["pending"] + $syncQueue["processing"] === $summary["pending"] && $syncQueue["errors"] === $summary["errors"]
    && $syncQueue["dead_letter"] === $summary["dead_letter"] && $syncQueue["last_error"] === $summary["last_error"]
    && $syncQueue["last_remote_sync_error"] === $summary["last_sync_error"], "sync_queue e local_queue têm os mesmos números.");
// Heartbeat a cada ~1 s: o resumo é reaproveitado dentro do intervalo.
$cacheFile = sys_get_temp_dir() . "/trace-resumo-fila-teste-" . bin2hex(random_bytes(4)) . ".json";
$first = DiagnosticoLocalPcIndustrial::resumoFilaEmCache($pc, $cacheFile, 1000);
$pc->exec("INSERT INTO fila_sincronizacao VALUES (5, 1, 'PENDENTE', NULL, '2026-12-01 10:04:00')");
verificar(DiagnosticoLocalPcIndustrial::resumoFilaEmCache($pc, $cacheFile, 1005) === $first, "Resumo reaproveitado dentro do intervalo.");
verificar(DiagnosticoLocalPcIndustrial::resumoFilaEmCache($pc, $cacheFile, 1000 + DiagnosticoLocalPcIndustrial::INTERVALO_RESUMO_FILA_SEGUNDOS)["pending"] === 3,
    "Resumo recalculado depois do intervalo.");
@unlink($cacheFile);
$pc->exec("DELETE FROM fila_sincronizacao WHERE id = 5");
verificar($summary["errors"] === 1, "Erros da fila local.");
verificar($summary["dead_letter"] === 1, "Fila morta sem resolução.");
verificar($summary["oldest_at"] === "2026-12-01 10:01:00", "Mais antigo pendente.");
verificar($summary["last_error"] === "HTTP 503", "Último erro da fila.");
verificar($summary["last_sync_error"] === "Central indisponível", "Último erro da sincronização com o Central.");

for ($i = 1; $i <= 30; $i++) {
    $origem = $i === 30 ? "sincronizacao_central" : "heartbeat.dispositivo";
    $pc->prepare("INSERT INTO logs_erros (company_id, origem, mensagem, contexto) VALUES (1, ?, ?, ?)")
        ->execute([$origem, "Erro {$i}", json_encode(["reason_code" => "sensor_modbus_unavailable", "correlation_id" => "c{$i}"])]);
}
// Primeira vez (cursor 0): só o histórico recente, sem inundar.
$first = DiagnosticoLocalPcIndustrial::logsParaEnvio($pc, 0);
verificar($first["after"] === 10, "Primeiro envio começa nos últimos " . DiagnosticoLocalPcIndustrial::HISTORICO_INICIAL . " logs.");
verificar(count($first["logs"]) === 20 && $first["logs"][0]["id"] === 11, "Envia em ordem, a partir do id 11.");
// Cursor normal.
$next = DiagnosticoLocalPcIndustrial::logsParaEnvio($pc, 25);
verificar($next["after"] === 25 && array_column($next["logs"], "id") === [26, 27, 28, 29, 30], "Envia só os novos.");
// Banco do PC recriado (cursor do Central acima do maior id local).
$reset = DiagnosticoLocalPcIndustrial::logsParaEnvio($pc, 500);
verificar($reset["after"] === 10, "Com o banco recriado, recomeça pelo histórico recente.");

// ---------------- Central ----------------
$central = new PDO("sqlite::memory:", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$central->exec($logsTable);
$central->exec("CREATE TABLE instalacoes_industriais (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, last_error_log_id INTEGER NOT NULL DEFAULT 0)");
$central->exec("CREATE TABLE equipamentos (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, equipment_code TEXT, name TEXT)");
$central->exec("INSERT INTO instalacoes_industriais VALUES (3, 7, 0)");
$central->exec("INSERT INTO equipamentos VALUES (11, 7, 'DALA-B', 'Dala B')");
$repo = new RepositorioLogsErrosPcIndustrial($central, "datetime('now', '-1 hour')");
$installation = ["company_id" => 7, "installation_id" => 3, "installation_name" => "PC B", "equipment_id" => 11];

verificar($repo->cursor(7, 3) === 0, "Cursor inicial 0.");
$result = $repo->receber($installation, $next["after"], $next["logs"]);
verificar($result["accepted"] === 5 && $result["dropped"] === 0, "Cinco logs aceitos.");
verificar($repo->cursor(7, 3) === 30, "Cursor avança até o último id recebido.");
$rows = $central->query("SELECT company_id, origem, mensagem, contexto FROM logs_erros ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
verificar(count($rows) === 5, "Logs gravados no Central.");
verificar((int) $rows[0]["company_id"] === 7, "Log do PC fica com a empresa (visível ao ADMIN_EMPRESA).");
verificar($rows[0]["origem"] === "pc.heartbeat.dispositivo", "Origem identifica que veio do PC.");
verificar($rows[4]["origem"] === "pc.sincronizacao_central", "Romaneio central ignorado também sobe.");
$context = json_decode((string) $rows[0]["contexto"], true);
verificar(($context["pc"]["installation_id"] ?? null) === 3, "Contexto identifica a instalação.");
verificar(($context["pc"]["equipment_code"] ?? null) === "DALA-B", "Contexto identifica a Dala.");
verificar(($context["contexto_pc"]["reason_code"] ?? null) === "sensor_modbus_unavailable", "Motivo da queda preservado.");
verificar(($context["correlation_id"] ?? null) === "c26", "Rastreamento do PC preservado.");

// Reenvio do mesmo lote (resposta perdida): o PC usa o cursor novo e não duplica.
$again = DiagnosticoLocalPcIndustrial::logsParaEnvio($pc, (int) $repo->cursor(7, 3));
verificar($again["logs"] === [], "Nada a reenviar depois do cursor.");
$result = $repo->receber($installation, 30, $next["logs"]);
verificar($result["accepted"] === 0, "Logs já guardados não duplicam.");
// Heartbeat repetido com "after" antigo (dois workers, resposta perdida).
$result = $repo->receber($installation, 25, $next["logs"]);
verificar($result["accepted"] === 0 && $repo->cursor(7, 3) === 30, "Heartbeat com after antigo não duplica logs nem recua o cursor.");
verificar(count($central->query("SELECT id FROM logs_erros")->fetchAll()) === 5, "Logs exibidos ao ADMIN_EMPRESA não duplicam.");

// Limite por envio.
$many = [];
for ($i = 100; $i < 150; $i++) {
    $many[] = ["id" => $i, "origem" => "x", "mensagem" => "m{$i}", "contexto" => null, "criado_em" => null];
}
$result = $repo->receber($installation, 30, $many);
verificar($result["accepted"] === RepositorioLogsErrosPcIndustrial::MAXIMO_POR_ENVIO, "No máximo " . RepositorioLogsErrosPcIndustrial::MAXIMO_POR_ENVIO . " por heartbeat.");
verificar($repo->cursor(7, 3) === 119, "Cursor avança só até o que foi processado.");

// Banco do PC recriado: o PC sinaliza e recomeça abaixo do cursor.
verificar($reset["reset"] === true && $next["reset"] === false, "O PC sinaliza banco recriado.");
$result = $repo->receber($installation, 0, [["id" => 3, "origem" => "x", "mensagem" => "novo banco"]], true);
verificar($result["accepted"] === 1 && $repo->cursor(7, 3) === 3, "Com banco recriado, ids abaixo do cursor são aceitos.");
$central->exec("UPDATE instalacoes_industriais SET last_error_log_id = 119 WHERE id = 3");

// Limite por hora da empresa: excesso descartado com um aviso único.
$central->exec("DELETE FROM logs_erros");
$insert = $central->prepare("INSERT INTO logs_erros (company_id, origem, mensagem) VALUES (7, 'pc.x', 'y')");
for ($i = 0; $i < RepositorioLogsErrosPcIndustrial::MAXIMO_POR_HORA_EMPRESA - 2; $i++) {
    $insert->execute();
}
$batch = array_map(static fn (int $id): array => ["id" => $id, "origem" => "x", "mensagem" => "m"], range(200, 209));
$result = $repo->receber($installation, 119, $batch);
verificar($result["accepted"] === 2 && $result["dropped"] === 8, "Excede o limite por hora: aceita 2 e descarta 8.");
verificar((int) $central->query("SELECT COUNT(*) FROM logs_erros WHERE origem = 'pc.limite_logs'")->fetchColumn() === 1, "Aviso de limite registrado uma vez.");
verificar($repo->cursor(7, 3) === 209, "Mesmo descartando, o cursor avança para não reenviar sem fim.");
$repo->receber($installation, 209, [["id" => 210, "origem" => "x", "mensagem" => "m"]]);
verificar((int) $central->query("SELECT COUNT(*) FROM logs_erros WHERE origem = 'pc.limite_logs'")->fetchColumn() === 1, "Aviso de limite não se repete na mesma hora.");

// Resumo da fila recebido no heartbeat: só campos conhecidos.
$normalized = RepositorioLogsErrosPcIndustrial::normalizarResumoFila(["pending" => "3", "errors" => -1, "dead_letter" => 2, "last_error" => "x\ny", "extra" => "ignorado"]);
verificar($normalized["pending"] === 3 && $normalized["errors"] === 0 && $normalized["dead_letter"] === 2, "Contadores normalizados.");
verificar($normalized["last_error"] === "x y" && !isset($normalized["extra"]), "Texto limpo e campos desconhecidos descartados.");
verificar(RepositorioLogsErrosPcIndustrial::normalizarResumoFila(null) === null, "PC antigo sem resumo: nada muda.");

// Central sem a coluna (migration pendente): cursor null => PC não envia logs.
$old = new PDO("sqlite::memory:", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$old->exec("CREATE TABLE instalacoes_industriais (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL)");
verificar((new RepositorioLogsErrosPcIndustrial($old))->cursor(7, 3) === null, "Sem a coluna, o cursor fica ausente.");

// ---------------- Ligação nos endpoints ----------------
$endpoint = (string) file_get_contents(__DIR__ . "/../servidor/api/sincronizacao/sincronizacao_instalacao.php");
verificar(str_contains($endpoint, 'RepositorioLogsErrosPcIndustrial::normalizarResumoFila('), "Heartbeat precisa guardar o resumo da fila do PC.");
verificar(str_contains($endpoint, '$pcDetails["local_queue"]'), "Resumo fica nos detalhes da instalação.");
verificar(str_contains($endpoint, '->receber('), "Heartbeat precisa receber os logs do PC.");
verificar(str_contains($endpoint, '"error_log_cursor" => $errorLogCursor'), "Instantâneo precisa informar o cursor de logs.");
$service = (string) file_get_contents(__DIR__ . "/../servidor/src/Aplicacao/ServicoSincronizacaoRemota.php");
verificar(str_contains($service, 'DiagnosticoLocalPcIndustrial::resumoFilaEmCache('), "PC precisa enviar o resumo da fila.");
verificar(str_contains($service, 'DiagnosticoLocalPcIndustrial::logsParaEnvio('), "PC precisa enviar os logs.");
verificar(str_contains($service, 'array_key_exists("error_log_cursor", $snapshot)'), "Central antigo (sem cursor) não recebe logs.");
verificar(str_contains($service, '$this->enviarSinalDeVidaAposFalha('), "Falha de sincronização precisa chegar ao Central.");
$migration = (string) file_get_contents(__DIR__ . "/../banco-de-dados/migrations/100_logs_erros_pc_industrial.sql");
verificar(str_contains($migration, "information_schema.columns") && str_contains($migration, "last_error_log_id"), "Migration 100 idempotente cria o cursor.");

echo "ok\n";
