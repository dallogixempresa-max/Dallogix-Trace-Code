<?php
declare(strict_types=1);

// O ADMIN_EMPRESA consulta a trilha de auditoria da empresa (Central e todos
// os PCs), com filtros, sem vazar metadata sensível e sem ver outra empresa.

require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioTrilhaAuditoria.php";

use App\Persistencia\RepositorioTrilhaAuditoria as Repositorio;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

date_default_timezone_set("America/Sao_Paulo");
$pdo = new PDO("sqlite::memory:", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE usuarios (id INTEGER PRIMARY KEY, company_id INTEGER, name TEXT, email TEXT)");
$pdo->exec("CREATE TABLE logs_auditoria (id INTEGER PRIMARY KEY AUTOINCREMENT, event_uuid TEXT, company_id INTEGER, user_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, metadata TEXT, created_at TEXT, delivered_at TEXT)");
$pdo->exec("INSERT INTO usuarios VALUES (1, 7, 'Ana Admin', 'ana@empresa.test'), (2, 8, 'Outro', 'outro@x.test')");
$insert = $pdo->prepare("INSERT INTO logs_auditoria (company_id, user_id, action, entity_type, entity_id, metadata, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
// Ação feita no Central por usuário da empresa.
$insert->execute([7, 1, "ROMANEIO_CANCELADO", "romaneio", 50, json_encode(["number" => "R-50", "correlation_id" => "abc"]), "2026-12-01 10:00:00"]);
// Evento recebido de um PC (metadata = evento completo), com hash de senha.
$insert->execute([7, null, "USUARIO_CRIADO", "usuario", 9, json_encode([
    "event_uuid" => "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa",
    "payload" => ["action" => "USUARIO_CRIADO", "data" => ["email" => "op@empresa.test", "password_hash" => '$2y$10$segredo', "status" => "ATIVO"]],
]), "2026-12-02 11:00:00"]);
$insert->execute([7, null, "CARREGAMENTO_DALA_DESVINCULADO", "carregamento", 12, json_encode([
    "payload" => ["action" => "CARREGAMENTO_DALA_DESVINCULADO", "data" => ["equipment_code" => "DALA-B"]],
]), "2026-12-03 12:00:00"]);
// Outra empresa.
$insert->execute([8, 2, "ROMANEIO_CANCELADO", "romaneio", 99, "{}", "2026-12-01 10:00:00"]);

$repo = new Repositorio($pdo);
$todos = $repo->listar(7, Repositorio::normalizarFiltros([]));
verificar($todos["pagination"]["total"] === 3, "A trilha deve trazer todos os registros da empresa, e só dela.");
verificar($todos["data"][0]["action"] === "CARREGAMENTO_DALA_DESVINCULADO", "Mais recentes primeiro.");
verificar($todos["data"][0]["origin"] === "pc" && $todos["data"][0]["summary"]["equipment_code"] === "DALA-B", "Evento do PC deve indicar origem e Dala.");
$json = json_encode($todos);
verificar(!str_contains($json, "segredo") && !str_contains($json, "password_hash"), "Metadata sensível não pode ser exposta.");
$central = $todos["data"][2];
verificar($central["origin"] === "central" && $central["user_name"] === "Ana Admin" && $central["summary"]["number"] === "R-50", "Ação do Central deve trazer o usuário e o resumo.");

$filtro = fn (array $q): array => $repo->listar(7, Repositorio::normalizarFiltros($q));
verificar($filtro(["action" => "romaneio_cancelado"])["pagination"]["total"] === 1, "Filtro por ação.");
verificar($filtro(["user" => "ana"])["pagination"]["total"] === 1, "Filtro por usuário.");
verificar($filtro(["entity_type" => "romaneio", "entity_id" => "50"])["pagination"]["total"] === 1, "Filtro por registro.");
verificar($filtro(["equipment_code" => "DALA-B"])["pagination"]["total"] === 1, "Filtro por Dala.");
verificar($filtro(["origin" => "pc"])["pagination"]["total"] === 2, "Filtro por origem PC.");
verificar($filtro(["origin" => "central"])["pagination"]["total"] === 1, "Filtro por origem Central.");
verificar($filtro(["from" => "2026-12-02", "to" => "2026-12-02"])["pagination"]["total"] === 1, "Filtro por período.");
// created_at em UTC: 01:30 UTC de 04/12 é 22:30 de 03/12 em Brasília.
$insert->execute([7, 1, "ROMANEIO_REABERTO", "romaneio", 51, "{}", "2026-12-04 01:30:00"]);
verificar($filtro(["action" => "ROMANEIO_REABERTO", "to" => "2026-12-03"])["pagination"]["total"] === 1, "Ação às 22:30 BRT de 03/12 entra na data final 03/12.");
verificar($filtro(["action" => "ROMANEIO_REABERTO", "from" => "2026-12-04"])["pagination"]["total"] === 0, "Ação às 22:30 BRT de 03/12 não entra na data inicial 04/12.");
verificar($filtro(["action" => "ROMANEIO_REABERTO", "from" => "2026-12-03", "to" => "2026-12-03"])["pagination"]["total"] === 1, "Período de um dia usa o fuso da operação.");
$pdo->exec("DELETE FROM logs_auditoria WHERE action = 'ROMANEIO_REABERTO'");

// No PC industrial todo registro local nasceu no PC.
$repoPc = new Repositorio($pdo, true);
$noPc = $repoPc->listar(7, Repositorio::normalizarFiltros([]));
verificar(array_unique(array_column($noPc["data"], "origin")) === ["pc"], "No PC as ações locais devem aparecer como origem PC.");
verificar($repoPc->listar(7, Repositorio::normalizarFiltros(["origin" => "pc"]))["pagination"]["total"] === 3, "No PC o filtro origem PC traz tudo.");
verificar($repoPc->listar(7, Repositorio::normalizarFiltros(["origin" => "central"]))["pagination"]["total"] === 0, "No PC não há ações do Central.");

verificar($filtro(["action" => "X'; DROP TABLE logs_auditoria; --"])["pagination"]["total"] === 3, "Filtro inválido é ignorado.");
verificar($filtro(["page" => "99"])["pagination"]["page"] === 1, "Página além do fim volta para a última.");

$root = __DIR__ . "/..";
$api = file_get_contents("{$root}/servidor/api/sistema/auditoria.php");
verificar(str_contains($api, 'exigir_perfil(["ADMIN_EMPRESA"])') && str_contains($api, 'exigir_metodo_http(["GET"])') && str_contains($api, "trace_e_instalacao_local()"), "Endpoint somente leitura do ADMIN_EMPRESA.");
verificar(str_contains((string) file_get_contents("{$root}/servidor/api/auditoria.php"), "/sistema/auditoria.php"), "Alias /api/auditoria.php ausente.");

echo "ok\n";
