<?php
declare(strict_types=1);

// Revisão do Painel técnico do Central com várias Dalas:
// - heartbeat de dispositivo não desloca last_seen_at (comandos pelo Central);
// - resumo da fila do PC conta só PENDENTE/ERRO;
// - instantâneo com falha ainda manda heartbeat ERRO com a causa;
// - comandos dos PCs: só por empresa e em janela limitada;
// - histórico paginado da Dala inclui comandos dados no PC;
// - lista de empresas fica degradada se qualquer PC estiver fora.

require_once __DIR__ . "/../servidor/src/Aplicacao/PainelTecnicoCentral.php";
require_once __DIR__ . "/../servidor/src/Aplicacao/ServicoSincronizacaoRemota.php";

use App\Aplicacao\PainelTecnicoCentral;
use App\Aplicacao\ServicoSincronizacaoRemota;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$raiz = dirname(__DIR__);
$fonte = static fn (string $path): string => (string) file_get_contents($raiz . "/" . $path);

// 1) Central: last_seen_at do dispositivo = NOW(3); idade só nos detalhes.
$heartbeat = $fonte("servidor/api/sincronizacao/sincronizacao_instalacao.php");
verificar(!str_contains($heartbeat, "age_micros"), "O Central não pode deslocar last_seen_at pela idade do sinal.");
verificar(str_contains($heartbeat, '$normalizedDetails["device_age_ms"]'), "A idade informada pelo PC deve ir para os detalhes.");
verificar(!str_contains($fonte("servidor/src/Aplicacao/ServicoDisponibilidadeClp.php"), "limite_sinal_monitoramento_segundos"),
    "A liberação de comandos continua com o limite local do CLP.");

// 2) Resumo da fila do PC: só PENDENTE/ERRO, contagem certa, erro redigido.
$pdo = new PDO("sqlite::memory:");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec("CREATE TABLE fila_sincronizacao (id INTEGER PRIMARY KEY, company_id INTEGER, status TEXT, last_error TEXT)");
$insert = $pdo->prepare("INSERT INTO fila_sincronizacao (company_id, status, last_error) VALUES (?, ?, ?)");
foreach ([[1, "ENVIADO", null], [1, "ENVIADO", null], [1, "PENDENTE", null], [1, "PENDENTE", null],
          [1, "ERRO", "antigo"], [1, "ERRO", "timeout no central"], [2, "ERRO", "outra empresa"], [1, "PROCESSANDO", null]] as $row) {
    $insert->execute($row);
}
$servico = new ServicoSincronizacaoRemota($pdo);
$resumoFila = (new ReflectionMethod(ServicoSincronizacaoRemota::class, "resumoFilaParaHeartbeat"))->invoke($servico, 1);
verificar($resumoFila === ["pending" => 2, "errors" => 2, "last_error" => "timeout no central"], "Resumo da fila incorreto: " . json_encode($resumoFila));
$semErro = (new ReflectionMethod(ServicoSincronizacaoRemota::class, "resumoFilaParaHeartbeat"))->invoke($servico, 3);
verificar($semErro === ["pending" => 0, "errors" => 0, "last_error" => null], "Empresa sem fila deve zerar.");
$servicoSync = $fonte("servidor/src/Aplicacao/ServicoSincronizacaoRemota.php");
verificar(!str_contains($servicoSync, "SUM(status = 'PENDENTE')")
    && str_contains($servicoSync, "WHERE status IN ('PENDENTE', 'ERRO') AND company_id = :company_id"),
    "O resumo a cada ciclo não pode varrer a fila inteira (ENVIADO retido 30 dias).");

// 3) Instantâneo com falha: heartbeat ERRO, sem confirmar entrega, com a causa.
verificar(str_contains($servicoSync, "enviarSinalDeVidaComErro(") && str_contains($servicoSync, '"ERRO",')
    && str_contains($servicoSync, '"sync_error" => self::erroRedigidoParaHeartbeat($pcError)'),
    "Falha no instantâneo deve mandar heartbeat ERRO com a causa.");
$metodoErro = substr($servicoSync, (int) strpos($servicoSync, "private function enviarSinalDeVidaComErro("), 1400);
verificar(preg_match('/\$remoteEquipmentId,\s*0,\s*"ERRO"/', $metodoErro) === 1, "Heartbeat de erro não pode confirmar entrega (delivered_queue_id 0).");
$detalhesErro = PainelTecnicoCentral::complementarDetalhesPc([], ["status" => "ERRO", "sync_error" => "Instantâneo inválido: romaneio sem Dala"]);
verificar(($detalhesErro["sync_error"] ?? null) === "Instantâneo inválido: romaneio sem Dala", "Central deve gravar a causa do erro do PC.");
$resumoErro = PainelTecnicoCentral::resumirPcs([[
    "id" => 3, "name" => "PC C", "equipment_id" => 12, "equipment_name" => "Dala C", "equipment_code" => "C",
    "status" => "ERRO", "last_seen_at" => "2026-12-04 10:00:00", "age_seconds" => 2,
    "details" => json_encode($detalhesErro),
]], 30);
verificar($resumoErro["status"] === "ERRO" && str_contains((string) $resumoErro["last_error"], "romaneio sem Dala")
    && str_contains((string) $resumoErro["last_error"], "Dala C"),
    "O Central deve mostrar a causa real do erro do PC.");
verificar(PainelTecnicoCentral::statusPc("ERRO", "2026-12-04 08:00:00", 7200, 30) === "OFFLINE",
    "ERRO antigo de um PC que parou de falar vira sem comunicação.");
verificar(PainelTecnicoCentral::statusPc("ERRO", "2026-12-04 10:00:00", 5, 30) === "ERRO", "ERRO recente prevalece.");
$antigo = PainelTecnicoCentral::complementarDetalhesPc(["source" => "instalacao_local"], ["status" => "ONLINE"]);
verificar($antigo === ["source" => "instalacao_local"], "PC antigo sem sync_error continua aceito.");

// 4) Comandos dos PCs: por empresa e em janela limitada.
$pdo->exec("CREATE TABLE logs_auditoria (id INTEGER PRIMARY KEY, company_id INTEGER, action TEXT, created_at TEXT, metadata TEXT)");
$audit = $pdo->prepare("INSERT INTO logs_auditoria (id, company_id, action, created_at, metadata) VALUES (?, ?, ?, ?, ?)");
$meta = static fn (string $command, int $equipmentId): string => json_encode(["payload" => ["data" => [
    "command" => $command, "status" => "APLICADO", "remote_equipment_id" => $equipmentId,
]]]);
$agora = gmdate("Y-m-d H:i:s");
$audit->execute([1, 1, "COMANDO_CLP_CONCLUIDO", $agora, $meta("PAUSAR_CARREGAMENTO", 10)]);
$audit->execute([2, 1, "COMANDO_CLP_CONCLUIDO", gmdate("Y-m-d H:i:s", time() - 20 * 86400), $meta("INICIAR_CARREGAMENTO", 10)]);
$audit->execute([3, 2, "COMANDO_CLP_CONCLUIDO", $agora, $meta("INICIAR_CARREGAMENTO", 20)]);
$audit->execute([4, 1, "LOGIN", $agora, "{}"]);
$audit->execute([5, 1, "COMANDO_CLP_CONCLUIDO", gmdate("Y-m-d H:i:s", time() - 60), $meta("INICIAR_CARREGAMENTO", 11)]);
$equipamentos = [10 => ["id" => 10, "name" => "Dala A", "equipment_code" => "A"], 11 => ["id" => 11, "name" => "Dala B", "equipment_code" => "B"]];
$recentes = PainelTecnicoCentral::carregarComandosDosPcs($pdo, 1, $equipamentos, 30, 7);
verificar(array_column($recentes, "id") === ["pc-1", "pc-5"], "Janela de 7 dias e só a empresa: " . json_encode(array_column($recentes, "id")));
$historico = PainelTecnicoCentral::carregarComandosDosPcs($pdo, 1, $equipamentos, 5000, 90);
verificar(array_column($historico, "id") === ["pc-1", "pc-5", "pc-2"], "Histórico de 90 dias da empresa.");
$diagnostico = $fonte("servidor/api/sistema/diagnostico.php");
verificar(!str_contains($diagnostico, "FROM logs_auditoria"), "Diagnóstico não consulta logs_auditoria sem empresa.");
verificar(str_contains($diagnostico, '$centralInstallation && $companyId !== null'), "Master não mescla comandos dos PCs.");

// 5) Histórico paginado da Dala: comandos do Central + do PC, em ordem.
$central = [
    ["id" => 30, "command" => "DESBLOQUEAR_MAQUINA", "requested_at" => "2026-12-04 10:00:04"],
    ["id" => 29, "command" => "PAUSAR_CARREGAMENTO", "requested_at" => "2026-12-04 10:00:01"],
];
$pc = [
    ["id" => "pc-8", "command" => "INICIAR_CARREGAMENTO", "requested_at" => "2026-12-04 10:00:05"],
    ["id" => "pc-7", "command" => "PAUSAR_CARREGAMENTO", "requested_at" => "2026-12-04 10:00:02"],
];
verificar(array_column(PainelTecnicoCentral::paginaHistoricoDala($central, $pc, 0, 2), "id") === ["pc-8", 30], "Página 1 do histórico mesclado.");
verificar(array_column(PainelTecnicoCentral::paginaHistoricoDala($central, $pc, 2, 2), "id") === ["pc-7", 29], "Página 2 do histórico mesclado.");
verificar(PainelTecnicoCentral::paginaHistoricoDala([], [], 0, 30) === [], "Sem comandos a página fica vazia.");
$comandosIndustriais = $fonte("servidor/api/operacoes/comandos_industriais.php");
verificar(str_contains($comandosIndustriais, "PainelTecnicoCentral::carregarComandosDosPcs(")
    && str_contains($comandosIndustriais, "PainelTecnicoCentral::paginaHistoricoDala(")
    && str_contains($comandosIndustriais, '$total += count($pcCommands)'),
    "Histórico da Dala no Central deve incluir os comandos dados no PC.");
verificar(str_contains($fonte("interface/telas/visualizar-dala/visualizar-dala.js"), '#${esc(command.id)}'), "ID do comando deve ser escapado.");

// 6) Lista de empresas: degradada se qualquer PC ativo estiver fora.
$empresas = $fonte("servidor/api/empresas/empresas.php");
verificar(str_contains($empresas, "AND {\$active} AND NOT (p.status = 'ONLINE' AND {\$fresh})) THEN 'OFFLINE'")
    && substr_count($empresas, '$industrialPcRollupSql(') === 2,
    "Empresa com um PC fora do ar não pode aparecer ONLINE.");
verificar(strpos($empresas, "THEN 'OFFLINE'", (int) strpos($empresas, '$industrialPcRollupSql = '))
    < strpos($empresas, "THEN 'ONLINE'", (int) strpos($empresas, '$industrialPcRollupSql = ')),
    "OFFLINE de qualquer PC ativo deve ser avaliado antes do ONLINE.");

echo "painel-tecnico-central-revisao: ok\n";
