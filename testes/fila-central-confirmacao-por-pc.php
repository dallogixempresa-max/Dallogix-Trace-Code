<?php
declare(strict_types=1);

// Central: a fila Central→PC só passava a ENVIADO quando TODOS os PCs com
// token confirmavam (MIN de last_delivered_queue_id), inclusive o PC bloqueado
// (que não consegue mais autenticar) e o PC desligado. A fila da empresa
// ficava PENDENTE para sempre e o diagnóstico do admin acusava atraso sem
// dizer qual PC. Agora a confirmação é por PC: bloqueado, arquivado ou parado
// não segura os outros, e o atraso aparece por PC.

require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioConfirmacaoFilaCentral.php";

use App\Persistencia\RepositorioConfirmacaoFilaCentral;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO("sqlite::memory:", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE fila_sincronizacao (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, status TEXT NOT NULL, last_error TEXT NULL, processing_started_at TEXT NULL)");
$pdo->exec("CREATE TABLE instalacoes_industriais (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, equipment_id INTEGER NULL, name TEXT NOT NULL, sync_token_hash TEXT NULL, status TEXT NOT NULL DEFAULT 'DESCONHECIDO', last_seen_at TEXT NULL, last_delivered_queue_id INTEGER NOT NULL DEFAULT 0, details TEXT NULL, access_blocked_at TEXT NULL, archived_at TEXT NULL)");
$pdo->exec("CREATE TABLE equipamentos (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, equipment_code TEXT NOT NULL, name TEXT NOT NULL)");
$pdo->exec("INSERT INTO equipamentos VALUES (10, 1, 'DALA-A', 'Dala A'), (11, 1, 'DALA-B', 'Dala B'), (12, 1, 'DALA-C', 'Dala C')");

$agora = "datetime('now')";
$repo = new RepositorioConfirmacaoFilaCentral($pdo, "datetime('now', '-900 seconds')");

$reset = static function () use ($pdo, $agora): void {
    $pdo->exec("DELETE FROM fila_sincronizacao");
    $pdo->exec("DELETE FROM instalacoes_industriais");
    for ($id = 1; $id <= 5; $id++) {
        $pdo->exec("INSERT INTO fila_sincronizacao (id, company_id, status) VALUES ({$id}, 1, 'PENDENTE')");
    }
    // Outra empresa não interfere.
    $pdo->exec("INSERT INTO fila_sincronizacao (id, company_id, status) VALUES (6, 2, 'PENDENTE')");
    $pdo->exec("INSERT INTO instalacoes_industriais (id, company_id, equipment_id, name, sync_token_hash, status, last_seen_at) VALUES
        (1, 1, 10, 'PC A', 'tokA', 'ONLINE', {$agora}),
        (2, 1, 11, 'PC B', 'tokB', 'ONLINE', {$agora})");
};
$status = static fn (int $id): string => (string) $pdo->query("SELECT status FROM fila_sincronizacao WHERE id = {$id}")->fetchColumn();

// 1) Dois PCs ativos: só passa a ENVIADO o que os dois confirmaram.
$reset();
verificar($repo->cursor(1) === 5, "Cursor da empresa deve ser o último evento.");
verificar($repo->confirmar(1, 1, 10, 5) === 0, "Com PC B ainda sem confirmar, nada vira ENVIADO.");
verificar($repo->confirmar(1, 2, 11, 3) === 3, "PC B confirmou até 3: eventos 1..3 viram ENVIADO.");
verificar($status(4) === "PENDENTE" && $status(3) === "ENVIADO", "Evento 4 ainda falta para o PC B.");

// 2) PC B bloqueado (token mantido): não segura mais a fila.
$reset();
$pdo->exec("UPDATE instalacoes_industriais SET access_blocked_at = {$agora}, last_seen_at = NULL WHERE id = 2");
verificar($repo->confirmar(1, 1, 10, 5) === 5, "PC bloqueado não pode segurar a confirmação do PC A.");
verificar($status(6) === "PENDENTE", "Fila de outra empresa não é tocada.");

// 3) PC B arquivado.
$reset();
$pdo->exec("UPDATE instalacoes_industriais SET archived_at = {$agora} WHERE id = 2");
verificar($repo->confirmar(1, 1, 10, 5) === 5, "PC arquivado não segura a fila.");

// 4) PC B parado (sem sinal há mais que o limite) não segura; volta a contar quando reaparece.
$reset();
$pdo->exec("UPDATE instalacoes_industriais SET last_seen_at = datetime('now', '-2 hours') WHERE id = 2");
verificar($repo->confirmar(1, 1, 10, 5) === 5, "PC parado não segura a fila do PC A.");
$porPc = $repo->pendenciasPorInstalacao(1);
$pcB = array_values(array_filter($porPc, static fn (array $row): bool => $row["installation_id"] === 2))[0];
verificar($pcB["stale"] === true, "PC B deve aparecer como parado.");
verificar($pcB["central_pending"] === 5, "O atraso do PC B aparece só nele: 5 eventos.");
verificar($pcB["equipment_code"] === "DALA-B", "Linha identifica a Dala.");
$pcA = array_values(array_filter($porPc, static fn (array $row): bool => $row["installation_id"] === 1))[0];
verificar($pcA["central_pending"] === 0 && $pcA["stale"] === false, "PC A em dia.");

// 5) PC B volta: o cursor inclui eventos já ENVIADO, então ele consegue confirmar.
$pdo->exec("UPDATE instalacoes_industriais SET last_seen_at = {$agora} WHERE id = 2");
verificar($repo->cursor(1) === 5, "Cursor não pode cair para 0 quando tudo já está ENVIADO.");
$repo->confirmar(1, 2, 11, 5);
$pcB = array_values(array_filter($repo->pendenciasPorInstalacao(1), static fn (array $row): bool => $row["installation_id"] === 2))[0];
verificar($pcB["central_pending"] === 0, "Depois de confirmar, o PC B fica em dia.");

// 6) Evento em processamento limita o cursor.
$reset();
$pdo->exec("UPDATE fila_sincronizacao SET status = 'PROCESSANDO' WHERE id = 3");
verificar($repo->cursor(1) === 2, "Cursor não passa de um evento em processamento.");

// 7) PC bloqueado: marcarEntregues() sozinho (ação do Master) libera a fila.
$reset();
$repo->confirmar(1, 1, 10, 5);
$pdo->exec("UPDATE instalacoes_industriais SET access_blocked_at = {$agora} WHERE id = 2");
verificar($repo->marcarEntregues(1) === 5, "Ao bloquear o PC B, o que o PC A já confirmou vira ENVIADO.");

// 8) Resumo da fila do PC (details.local_queue) é exposto por PC.
$pdo->exec("UPDATE instalacoes_industriais SET details = '{\"local_queue\":{\"pending\":4,\"errors\":1,\"dead_letter\":2,\"last_error\":\"HTTP 422\"}}' WHERE id = 1");
$pcA = array_values(array_filter($repo->pendenciasPorInstalacao(1), static fn (array $row): bool => $row["installation_id"] === 1))[0];
verificar(($pcA["local_queue"]["dead_letter"] ?? null) === 2, "Resumo da fila local do PC deve aparecer por PC.");

// 9) Os endpoints usam a regra por PC (sem o MIN antigo inline).
$instalacao = (string) file_get_contents(__DIR__ . "/../servidor/api/sincronizacao/sincronizacao_instalacao.php");
$gestao = (string) file_get_contents(__DIR__ . "/../servidor/api/instalacoes_industriais.php");
verificar(!str_contains($instalacao, "MIN(last_delivered_queue_id)"), "sincronizacao_instalacao.php ainda tem o MIN antigo.");
verificar(str_contains($instalacao, '$queueConfirmation->confirmar('), "Heartbeat precisa usar a confirmação por PC.");
verificar(!str_contains($gestao, "MIN(last_delivered_queue_id)"), "instalacoes_industriais.php ainda tem o MIN antigo.");
verificar(substr_count($gestao, "RepositorioConfirmacaoFilaCentral(\$pdo))->marcarEntregues(") >= 3, "Bloquear, arquivar e revogar precisam liberar a fila.");

echo "ok\n";
