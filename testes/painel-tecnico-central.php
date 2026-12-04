<?php
declare(strict_types=1);

// Painel técnico e status do Central com várias Dalas (1 PC por Dala):
// status/disco/versão por PC, dispositivos e comandos vindos dos dados
// sincronizados, frescor informado pelo PC e janela do CLP compatível com o
// ciclo do heartbeat.

require_once __DIR__ . "/../servidor/src/Aplicacao/PainelTecnicoCentral.php";
require_once __DIR__ . "/../servidor/src/Aplicacao/FrescorHeartbeatDispositivo.php";

use App\Aplicacao\FrescorHeartbeatDispositivo;
use App\Aplicacao\PainelTecnicoCentral;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$raiz = dirname(__DIR__);
$fonte = static fn (string $path): string => (string) file_get_contents($raiz . "/" . $path);

// 1) Status/disco por PC: PC-B desligado com disco cheio não some atrás do PC-A.
$rows = [
    [
        "id" => 1, "name" => "PC A", "equipment_id" => 10, "equipment_name" => "Dala A", "equipment_code" => "A",
        "status" => "ONLINE", "last_seen_at" => "2026-12-04 10:00:00", "age_seconds" => 2,
        "details" => json_encode(["disk" => ["free_bytes" => 800, "total_bytes" => 1000, "free_percent" => 80], "version" => "1.0.280"]),
    ],
    [
        "id" => 2, "name" => "PC B", "equipment_id" => 11, "equipment_name" => "Dala B", "equipment_code" => "B",
        "status" => "ONLINE", "last_seen_at" => "2026-12-04 08:00:00", "age_seconds" => 7200,
        "details" => json_encode([
            "disk" => ["free_bytes" => 30, "total_bytes" => 1000, "free_percent" => 3],
            "sync_queue" => ["pending" => 4, "errors" => 2, "last_error" => "timeout"],
        ]),
    ],
];
$resumo = PainelTecnicoCentral::resumirPcs($rows, 30);
verificar(count($resumo["pcs"]) === 2, "Cada PC deve aparecer separadamente.");
verificar($resumo["pcs"][0]["status"] === "ONLINE", "PC-A com sinal recente deve ficar ONLINE.");
verificar($resumo["pcs"][1]["status"] === "OFFLINE", "PC-B sem sinal há 2 h deve ficar OFFLINE.");
verificar($resumo["status"] === "OFFLINE" && $resumo["online"] === false, "O agregado deve seguir o pior PC.");
verificar($resumo["disk"]["free_percent"] === 3.0 && $resumo["disk"]["equipment_name"] === "Dala B", "O disco do cartão deve ser o pior caso (PC-B).");
verificar($resumo["pcs"][0]["version"] === "1.0.280", "A versão do PC deve ser exposta por instalação.");
verificar(is_string($resumo["last_error"]) && str_contains($resumo["last_error"], "Dala B")
    && str_contains($resumo["last_error"], "7200") && str_contains($resumo["last_error"], "timeout"),
    "O Central deve mostrar erro nomeando o PC fora do ar e as falhas da fila.");
verificar($resumo["age_seconds"] === 7200, "A idade agregada deve ser a do PC mais atrasado.");

$todosOnline = PainelTecnicoCentral::resumirPcs([$rows[0]], 30);
verificar($todosOnline["status"] === "ONLINE" && $todosOnline["last_error"] === null, "Um PC saudável não gera erro.");
verificar(PainelTecnicoCentral::resumirPcs([], 30)["status"] === "DESCONHECIDO", "Sem PCs o status é desconhecido.");
verificar(PainelTecnicoCentral::statusPc("ONLINE", null, null, 30) === "DESCONHECIDO", "PC sem heartbeat é desconhecido.");
verificar(PainelTecnicoCentral::statusPc("ERRO", "2026-12-04", 1, 30) === "ERRO", "ERRO informado prevalece.");

// 2) Detalhes novos do heartbeat são opcionais (PC antigo continua aceito).
$antigo = PainelTecnicoCentral::complementarDetalhesPc(["source" => "instalacao_local"], ["status" => "ONLINE"]);
verificar($antigo === ["source" => "instalacao_local"], "Heartbeat de PC antigo não deve ganhar campos.");
$novo = PainelTecnicoCentral::complementarDetalhesPc([], [
    "version" => "1.0.281",
    "sync_queue" => ["pending" => 1, "errors" => 0, "last_error" => ""],
]);
// A fila (sync_queue) é gravada só por ResumoFilaSincronizacaoPc::normalizar no heartbeat.
verificar($novo === ["version" => "1.0.281"], "Versão do PC deve ser gravada; a fila não é normalizada aqui.");
$fila = \App\Aplicacao\ResumoFilaSincronizacaoPc::normalizar(["pending" => 1, "errors" => 0, "last_error" => ""]);
verificar($fila["pending"] === 1 && $fila["last_error"] === null, "Fila do PC deve ser normalizada pelo resumo único.");
$invalido = PainelTecnicoCentral::complementarDetalhesPc([], ["version" => "<script>", "sync_queue" => ["pending" => -1, "errors" => 0]]);
verificar($invalido === [], "Valores inválidos devem ser descartados sem rejeitar o heartbeat.");

// 3) Dispositivos por Dala, a partir de status_dispositivos.
$devices = PainelTecnicoCentral::dispositivosPorDala([
    ["equipment_id" => 10, "equipment_name" => "Dala A", "device_type" => "CLP", "status" => "ONLINE", "last_seen_at" => "x", "age_seconds" => 4],
    ["equipment_id" => 11, "equipment_name" => "Dala B", "device_type" => "CLP", "status" => "ONLINE", "last_seen_at" => "x", "age_seconds" => 120],
    ["equipment_id" => 11, "equipment_name" => "Dala B", "device_type" => "SENSOR", "status" => "ERRO", "last_seen_at" => "x", "age_seconds" => 1],
], 30);
verificar(count($devices) === 3, "Cada dispositivo de cada Dala deve aparecer.");
verificar($devices[0]["status"] === "ONLINE" && $devices[0]["stale"] === 0, "CLP recente fica ONLINE.");
verificar($devices[1]["status"] === "OFFLINE" && $devices[1]["stale"] === 1, "CLP sem sinal recente não fica ONLINE.");
verificar($devices[2]["status"] === "ERRO" && $devices[2]["equipment_name"] === "Dala B", "Erro do sensor aparece na Dala certa.");

// 4) Comandos dados no PC chegam por logs_auditoria; os do Central não duplicam.
$equipamentos = [10 => ["id" => 10, "name" => "Dala A", "equipment_code" => "A"], 11 => ["id" => 11, "name" => "Dala B", "equipment_code" => "B"]];
$evento = static fn (int $id, string $action, array $data, string $at): array => [
    "id" => $id, "action" => $action, "created_at" => $at,
    "metadata" => json_encode(["event_uuid" => "u{$id}", "payload" => ["action" => $action, "data" => $data]]),
];
$pcCommands = PainelTecnicoCentral::comandosDosPcs([
    $evento(1, "COMANDO_CLP_CONCLUIDO", ["command" => "PAUSAR_CARREGAMENTO", "status" => "APLICADO", "remote_equipment_id" => 10, "equipment_code" => "A"], "2026-12-04 10:00:05"),
    $evento(2, "COMANDO_CLP_CONCLUIDO", ["command" => "INICIAR_CARREGAMENTO", "status" => "APLICADO", "remote_command_id" => 77, "remote_equipment_id" => 10], "2026-12-04 10:00:06"),
    $evento(3, "COMANDO_CLP_EXPIRADO", ["command" => "INICIAR_CARREGAMENTO", "remote_equipment_id" => null, "equipment_code" => "B", "message" => "sem resposta"], "2026-12-04 10:00:07"),
], $equipamentos);
verificar(count($pcCommands) === 2, "Comando com remote_command_id já está em solicitacoes_comandos_clp e não deve duplicar.");
verificar($pcCommands[0]["equipment_name"] === "Dala A" && $pcCommands[0]["status"] === "APLICADO", "Comando do PC-A deve aparecer com a Dala.");
verificar($pcCommands[1]["equipment_name"] === "Dala B" && $pcCommands[1]["status"] === "ERRO" && $pcCommands[1]["response_message"] === "sem resposta", "Comando expirado do PC-B deve aparecer como erro, pela Dala do código.");
$merged = PainelTecnicoCentral::mesclarComandos(
    [["id" => 9, "command" => "DESBLOQUEAR_MAQUINA", "status" => "APLICADO", "requested_at" => "2026-12-04 10:00:06"]],
    $pcCommands,
    2,
);
verificar(count($merged) === 2 && $merged[0]["id"] === "pc-3" && $merged[1]["id"] === 9, "A lista mesclada deve vir do mais recente e respeitar o limite.");

// 5) Frescor no PC: dispositivo ONLINE com sinal vencido vai como OFFLINE.
verificar(FrescorHeartbeatDispositivo::statusParaEnvio("ONLINE", 1500, 30) === "ONLINE", "Sinal recente continua ONLINE.");
verificar(FrescorHeartbeatDispositivo::statusParaEnvio("ONLINE", 31000, 30) === "OFFLINE", "Sinal vencido vira OFFLINE.");
verificar(FrescorHeartbeatDispositivo::statusParaEnvio("ONLINE", null, 30) === "OFFLINE", "Sem último sinal vira OFFLINE.");
verificar(FrescorHeartbeatDispositivo::statusParaEnvio("ERRO", 999999, 30) === "ERRO", "Outros status passam inalterados.");

// 6) Janela de monitoramento: 3 s no PC, ciclo do heartbeat no Central.
require_once $raiz . "/servidor/configuracao/ambiente.php";
putenv("CLP_SIGNAL_LIMIT_SECONDS");
putenv("HEALTH_DEVICE_STALE_SECONDS");
putenv("TRACE_INSTALLATION_MODE=local");
verificar(limite_sinal_monitoramento_segundos(limite_sinal_clp_segundos()) === 3, "No PC a janela do CLP continua 3 s.");
putenv("TRACE_INSTALLATION_MODE=central");
verificar(limite_sinal_monitoramento_segundos(limite_sinal_clp_segundos()) === 30, "No Central a janela do CLP deve cobrir o ciclo do heartbeat.");
verificar(limite_sinal_clp_segundos() === 3, "O limite usado nos comandos da operação não muda.");
putenv("TRACE_INSTALLATION_MODE");

// 7) Endpoints usam as regras acima (e não as fontes que escondiam PCs).
$diagnostico = $fonte("servidor/api/sistema/diagnostico.php");
verificar(!str_contains($diagnostico, "FROM status_pc_industrial"), "Diagnóstico não pode ler a linha única por empresa.");
verificar(str_contains($diagnostico, "PainelTecnicoCentral::resumirPcs(") && str_contains($diagnostico, "FROM instalacoes_industriais p"), "Diagnóstico deve listar os PCs por instalação.");
verificar(str_contains($diagnostico, "FROM status_dispositivos s") && str_contains($diagnostico, "PainelTecnicoCentral::dispositivosPorDala("), "Diagnóstico do Central deve ler status_dispositivos.");
verificar(str_contains($diagnostico, "PainelTecnicoCentral::carregarComandosDosPcs("), "Diagnóstico do Central deve incluir os comandos dados nos PCs.");
verificar(str_contains($diagnostico, '$centralInstallation && $companyId !== null'), "No escopo Master (sem empresa) não deve varrer logs_auditoria.");
verificar(str_contains($diagnostico, '"industrial_pcs" =>'), "Diagnóstico deve devolver a lista de PCs.");

$syncStatus = $fonte("servidor/api/sincronizacao/sync_status.php");
verificar(!str_contains($syncStatus, "ORDER BY last_seen_at DESC, id DESC LIMIT 1"), "Status de sync não pode considerar só o PC mais recente.");
verificar(str_contains($syncStatus, "PainelTecnicoCentral::resumirPcs(") && str_contains($syncStatus, '"pcs" =>'), "Status de sync deve resumir por PC.");
verificar(str_contains($syncStatus, '$centralPcs["last_error"]'), "Status de sync do Central deve expor erro.");

$heartbeat = $fonte("servidor/api/sincronizacao/sincronizacao_instalacao.php");
verificar(!str_contains($heartbeat, "DATE_SUB(NOW(3), INTERVAL :age_micros MICROSECOND)")
    && str_contains($heartbeat, "SELECT e.id, :device_type, :status, NOW(3), :details"),
    "last_seen_at do dispositivo no Central continua NOW(3): a liberação de comandos (3 s) não pode somar a idade do sinal no PC.");
verificar(str_contains($heartbeat, '$normalizedDetails["device_age_ms"]'), "A idade informada pelo PC fica só nos detalhes.");
verificar(str_contains($heartbeat, '$heartbeat["age_ms"] ?? null'), "age_ms deve ser opcional (PC antigo).");
verificar(str_contains($heartbeat, "PainelTecnicoCentral::complementarDetalhesPc("), "Heartbeat deve gravar versão e causa do erro por PC.");

$servicoSync = $fonte("servidor/src/Aplicacao/ServicoSincronizacaoRemota.php");
verificar(str_contains($servicoSync, '"age_ms" => $ageMs') && str_contains($servicoSync, "FrescorHeartbeatDispositivo::statusParaEnvio("), "PC deve enviar o frescor de cada dispositivo.");

foreach (["servidor/api/monitoramento/monitoramento.php", "servidor/api/dalas/status_dalas.php", "servidor/api/status_dispositivos.php"] as $endpoint) {
    verificar(str_contains($fonte($endpoint), "limite_sinal_monitoramento_segundos(limite_sinal_clp_segundos())"), "{$endpoint} deve usar a janela de monitoramento.");
}
verificar(str_contains($fonte("servidor/src/Aplicacao/ServicoDisponibilidadeClp.php"), "\\limite_sinal_clp_segundos()")
    && !str_contains($fonte("servidor/src/Aplicacao/ServicoDisponibilidadeClp.php"), "limite_sinal_monitoramento_segundos"),
    "A liberação de comandos continua com o limite local do CLP.");

echo "painel-tecnico-central: ok\n";
