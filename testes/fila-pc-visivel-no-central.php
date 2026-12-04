<?php
declare(strict_types=1);

// A fila PC→Central (pendentes, falhas, fila morta, último erro) chega ao
// Central no heartbeat e aparece por Dala no Painel técnico do admin. As APIs
// de fila seguem o mesmo público da tela (sem SUPERVISOR).

require_once __DIR__ . "/../servidor/src/Aplicacao/ResumoFilaSincronizacaoPc.php";
require_once __DIR__ . "/../servidor/src/Aplicacao/DiagnosticoLocalPcIndustrial.php";

use App\Aplicacao\ResumoFilaSincronizacaoPc as Resumo;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// 1) PC coleta o resumo da própria fila.
$pc = new PDO("sqlite::memory:", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pc->exec("CREATE TABLE fila_sincronizacao (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, status TEXT NOT NULL, last_error TEXT, created_at TEXT NOT NULL)");
$pc->exec("CREATE TABLE sync_dead_letter_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, resolved_at TEXT)");
$pc->exec("CREATE TABLE instalacoes_locais (id INTEGER PRIMARY KEY, last_remote_sync_error TEXT)");
$pc->exec("INSERT INTO fila_sincronizacao (company_id, status, last_error, created_at) VALUES
    (7, 'ENVIADO', NULL, '2026-12-01 08:00:00'),
    (7, 'PENDENTE', NULL, '2026-12-01 09:00:00'),
    (7, 'ERRO', 'HTTP 422: Evento de sincronização inválido.', '2026-12-01 09:30:00'),
    (7, 'PROCESSANDO', NULL, '2026-12-01 10:00:00')");
$pc->exec("INSERT INTO sync_dead_letter_queue (company_id, resolved_at) VALUES (7, NULL), (7, '2026-12-01')");
$pc->exec("INSERT INTO instalacoes_locais (id, last_remote_sync_error) VALUES (1, NULL)");
// Mesmo cálculo do heartbeat (1 PC = 1 empresa): resumo único da fila local.
$summary = Resumo::doResumoLocal(\App\Aplicacao\DiagnosticoLocalPcIndustrial::resumoFila($pc));
verificar($summary["pending"] === 1 && $summary["processing"] === 1 && $summary["errors"] === 1, "Contagens da fila do PC incorretas.");
verificar($summary["dead_letter"] === 1, "A fila morta não resolvida da empresa deve ser contada.");
verificar($summary["oldest_at"] === "2026-12-01 09:00:00", "O evento mais antigo pendente deve ser informado.");
verificar(str_contains((string) $summary["last_error"], "422"), "O último erro de envio deve ser informado.");

// 2) Central valida o resumo; PC antigo (sem o campo) segue aceito sem resumo.
verificar(Resumo::normalizar(null) === null, "Heartbeat de PC antigo não tem resumo e não pode falhar.");
verificar(Resumo::normalizar(["pending" => -1]) === null, "Contagem negativa deve ser descartada.");
$long = Resumo::normalizar(["pending" => 2, "last_error" => str_repeat("x", 900)]);
verificar($long["pending"] === 2 && mb_strlen($long["last_error"]) === 300, "Texto do erro deve ser limitado.");

// 3) Central lista os PCs da empresa com o último resumo recebido.
$central = new PDO("sqlite::memory:", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$central->exec("CREATE TABLE instalacoes_industriais (id INTEGER PRIMARY KEY, company_id INTEGER, equipment_id INTEGER, name TEXT, status TEXT, last_seen_at TEXT, details TEXT, sync_token_hash TEXT, archived_at TEXT)");
$central->exec("CREATE TABLE equipamentos (id INTEGER PRIMARY KEY, equipment_code TEXT, name TEXT)");
$central->exec("INSERT INTO equipamentos VALUES (1, 'DALA-A', 'Dala A'), (2, 'DALA-B', 'Dala B')");
$details = json_encode(["source" => "instalacao_local", "sync_queue" => $summary]);
$central->prepare("INSERT INTO instalacoes_industriais VALUES (1, 7, 1, 'PC A', 'ONLINE', '2026-12-01 10:00:00', ?, 'h', NULL)")->execute([$details]);
$central->exec("INSERT INTO instalacoes_industriais VALUES (2, 7, 2, 'PC B', 'ONLINE', '2026-12-01 10:00:00', '{\"source\":\"instalacao_local\"}', 'h', NULL)");
$central->exec("INSERT INTO instalacoes_industriais VALUES (3, 8, NULL, 'Outra', 'ONLINE', NULL, NULL, 'h', NULL)");
$pcs = Resumo::listarPorInstalacao($central, 7);
verificar(count($pcs) === 2, "Somente os PCs da empresa devem ser listados.");
verificar($pcs[0]["equipment_code"] === "DALA-A" && $pcs[0]["sync_queue"]["errors"] === 1, "A fila do PC A deve aparecer no Central.");
verificar($pcs[1]["sync_queue"] === null, "PC antigo aparece sem resumo, sem falhar.");

// 4) Integração: PC envia, Central grava, Painel técnico exibe, APIs alinhadas à tela.
$root = __DIR__ . "/..";
$remota = file_get_contents("{$root}/servidor/src/Aplicacao/ServicoSincronizacaoRemota.php");
verificar(str_contains($remota, '$syncQueue = ResumoFilaSincronizacaoPc::doResumoLocal($diagnostic["sync"]);') && str_contains($remota, '"sync_queue" => $syncQueue'), "O heartbeat do PC deve levar o resumo da fila.");
verificar(!str_contains($remota, "ResumoFilaSincronizacaoPc::coletar("), "O heartbeat não agrega a fila duas vezes.");
$instalacao = file_get_contents("{$root}/servidor/api/sincronizacao/sincronizacao_instalacao.php");
verificar(preg_match('/ResumoFilaSincronizacaoPc::normalizar\(\$industrialPc\["sync_queue"\] \?\? null\);\s*if \(\$pcSyncQueue !== null\) \{\s*\$pcDetails\["sync_queue"\] = \$pcSyncQueue;/', $instalacao) === 1, "O Central deve gravar o resumo nos detalhes do PC.");
$diagnostico = file_get_contents("{$root}/servidor/api/sistema/diagnostico.php");
verificar(str_contains($diagnostico, '"industrial_pcs" => $industrialPcs') && str_contains($diagnostico, '"dead_letter" => $deadLetter'), "O diagnóstico deve expor a fila dos PCs e a fila morta.");
verificar(str_contains($diagnostico, 'exigir_perfil(["ADMIN_DALLOGIX", "ADMIN_EMPRESA"])'), "Diagnóstico deve seguir o público da tela.");
$queue = file_get_contents("{$root}/servidor/api/sincronizacao/sync_queue.php");
verificar(str_contains($queue, 'exigir_perfil(["ADMIN_EMPRESA"])'), "Reprocessar a fila não pode ficar com o supervisor sem tela.");
$dead = file_get_contents("{$root}/servidor/api/sincronizacao/sync_dead_letter.php");
verificar(str_contains($dead, '["ADMIN_DALLOGIX", "ADMIN_EMPRESA"], true)') && !str_contains($dead, '"SUPERVISOR"'), "Fila morta segue o público da tela.");

echo "ok\n";
