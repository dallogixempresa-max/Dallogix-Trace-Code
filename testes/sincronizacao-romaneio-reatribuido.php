<?php
declare(strict_types=1);

// Romaneios com 2 ou mais PCs (uma Dala por PC):
// - romaneio criado no PC A e editado no central volta ao PC A (romaneios_disponiveis);
// - romaneio destinado a outro PC sai da lista do PC antigo (romaneios_reatribuidos)
//   e o PC antigo remove a cópia ainda não carregada;
// - PC antigo / central antigo continuam funcionando sem a lista nova.

require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioFilaSincronizacao.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioRomaneiosRemotos.php";

use App\Persistencia\RepositorioFilaSincronizacao;
use App\Persistencia\RepositorioRomaneiosRemotos;

if (!function_exists("placa_caminhao_valida")) {
    function placa_caminhao_valida(string $placa): bool
    {
        return preg_match('/^[A-Z]{3}[0-9][A-Z0-9][0-9]{2}$/', $placa) === 1;
    }
}

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function novoPdo(): PDO
{
    $pdo = new PDO("sqlite::memory:", null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->{method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction'}('NOW', static fn($p = null): string => gmdate('Y-m-d H:i:s'));
    // JSON_EXTRACT do SQLite já devolve texto sem aspas.
    $pdo->{method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction'}('JSON_UNQUOTE', static fn($v = null) => $v);
    return $pdo;
}

/** SQL da consulta preparada em $variavel no endpoint do instantâneo. */
function sqlDoInstantaneo(string $variavel): string
{
    $source = (string) file_get_contents(__DIR__ . "/../servidor/api/sincronizacao/sincronizacao_instalacao.php");
    if (!preg_match('/\$' . $variavel . ' = \$pdo->prepare\(\s*"([\s\S]*?)",\s*\);/', $source, $match)) {
        throw new RuntimeException("Consulta {$variavel} não encontrada.");
    }
    // Comentários SQL "--" ficam no texto; o SQLite aceita. A janela de dias do
    // MySQL vira a equivalente do SQLite.
    return str_replace(
        "DATE_SUB(NOW(), INTERVAL 7 DAY)",
        "datetime('now', '-7 days')",
        $match[1],
    );
}

// ---------------------------------------------------------------------------
// 1) Central: quais romaneios cada PC recebe e quais deixam de ser dele.
$central = novoPdo();
$central->exec("CREATE TABLE instalacoes_industriais (id INTEGER PRIMARY KEY, company_id INTEGER, name TEXT, equipment_id INTEGER, archived_at TEXT, access_blocked_at TEXT)");
$central->exec("CREATE TABLE romaneios (id INTEGER PRIMARY KEY, company_id INTEGER, number TEXT, scheduled_date TEXT, status TEXT, expedidor TEXT, assigned_installation_id INTEGER, remote_installation_id INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$central->exec("CREATE TABLE romaneio_caminhoes (id INTEGER PRIMARY KEY, romaneio_id INTEGER, plate TEXT, driver_name TEXT)");
$central->exec("CREATE TABLE carregamentos (id INTEGER PRIMARY KEY, company_id INTEGER, romaneio_id INTEGER, equipment_id INTEGER, state TEXT)");
$central->exec("CREATE TABLE logs_auditoria (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, metadata TEXT)");
$central->exec("INSERT INTO instalacoes_industriais VALUES (1, 7, 'PC A', 11, NULL, NULL), (2, 7, 'PC B', 12, NULL, NULL), (3, 7, 'PC velho', 13, '2026-11-01', NULL)");
$central->exec("INSERT INTO romaneios (id, company_id, number, scheduled_date, status, expedidor, assigned_installation_id, remote_installation_id) VALUES
    (101, 7, 'CRIADO-NO-A', '2026-12-05', 'AGUARDANDO', NULL, NULL, 1),
    (102, 7, 'DESTINO-A', '2026-12-05', 'AGUARDANDO', NULL, 1, NULL),
    (103, 7, 'REATRIBUIDO-A-PARA-B', '2026-12-05', 'AGUARDANDO', NULL, 2, 1),
    (104, 7, 'SEM-PC-FIXO', '2026-12-05', 'AGUARDANDO', NULL, NULL, NULL),
    (105, 7, 'PREPARADO-NA-B', '2026-12-05', 'EM_ANDAMENTO', NULL, 2, NULL),
    (106, 7, 'CRIADO-NO-B', '2026-12-05', 'AGUARDANDO', NULL, NULL, 2),
    (107, 7, 'CRIADO-NO-PC-VELHO', '2026-12-05', 'AGUARDANDO', NULL, NULL, 3),
    (108, 7, 'DIVISAO-A-E-B', '2026-12-05', 'EM_ANDAMENTO', NULL, 2, NULL),
    (109, 7, 'REATRIBUIDO-E-FINALIZADO-NA-B', '2026-12-05', 'FINALIZADO', NULL, 2, 1),
    (110, 7, 'FINALIZADO-NA-B-HA-MUITO', '2026-11-01', 'FINALIZADO', NULL, 2, 1),
    (111, 7, 'CRIADO-NO-A-SEM-EDICAO', '2026-12-05', 'AGUARDANDO', NULL, NULL, 1),
    (112, 7, 'CRIADO-NO-A-EDITADO-NO-PC', '2026-12-05', 'AGUARDANDO', NULL, NULL, 1)");
// Só a edição feita no central (edited_in = CENTRAL) devolve ao PC de origem o
// romaneio criado nele; a edição que veio do próprio PC não conta.
$central->exec("INSERT INTO logs_auditoria (company_id, action, entity_type, entity_id, metadata) VALUES
    (7, 'ROMANEIO_ATUALIZADO', 'romaneio', 101, '{\"items\":1,\"edited_in\":\"CENTRAL\"}'),
    (8, 'ROMANEIO_ATUALIZADO', 'romaneio', 111, '{\"items\":1,\"edited_in\":\"CENTRAL\"}'),
    (7, 'ROMANEIO_CRIADO', 'romaneio', 111, '{\"items\":1,\"edited_in\":\"CENTRAL\"}'),
    (7, 'ROMANEIO_ATUALIZADO', 'romaneio', 112, '{\"payload\":{\"action\":\"ROMANEIO_ATUALIZADO\"}}')");
$central->exec("UPDATE romaneios SET updated_at = datetime('now', '-30 days') WHERE id = 110");
foreach ([101, 102, 103, 104, 105, 106, 107, 108, 109, 110, 111, 112] as $id) {
    $central->exec("INSERT INTO romaneio_caminhoes (romaneio_id, plate, driver_name) VALUES ({$id}, 'ABC1D23', NULL)");
}
$central->exec("INSERT INTO carregamentos VALUES (1, 7, 105, 12, 'PREPARANDO'), (2, 7, 108, 11, 'FINALIZADO'), (3, 7, 109, 12, 'FINALIZADO'), (4, 7, 110, 12, 'FINALIZADO')");

$disponiveis = static function (int $installationId) use ($central): array {
    $statement = $central->prepare(sqlDoInstantaneo("availableManifestsStatement"));
    $statement->execute(["company_id" => 7, "installation_id" => $installationId, "origin_installation_id" => $installationId, "other_installation_id" => $installationId]);
    return array_values(array_unique(array_map(static fn (array $r): string => (string) $r["number"], $statement->fetchAll())));
};
$reatribuidos = static function (int $installationId, int $equipmentId) use ($central): array {
    $statement = $central->prepare(sqlDoInstantaneo("reassignedManifestsStatement"));
    $statement->execute(["company_id" => 7, "installation_id" => $installationId, "origin_installation_id" => $installationId, "equipment_id" => $equipmentId]);
    return array_map(static fn (array $r): string => (string) $r["number"], $statement->fetchAll());
};

verificar($disponiveis(1) === ["CRIADO-NO-A", "DESTINO-A"], "PC A recebe o que é dele, inclusive o romaneio criado nele e editado no central: " . json_encode($disponiveis(1)));
verificar(!in_array("CRIADO-NO-A-SEM-EDICAO", $disponiveis(1), true) && !in_array("CRIADO-NO-A-EDITADO-NO-PC", $disponiveis(1), true), "Romaneio criado no PC A sem edição no central não volta a ele a cada instantâneo (PC antigo regredia o status de um romaneio já preparado).");
$romaneiosSource = (string) file_get_contents(__DIR__ . "/../servidor/api/romaneios/romaneios.php");
verificar(str_contains($romaneiosSource, '["items" => count($normalizedItems), "edited_in" => "CENTRAL"]'), "A edição no central grava o marcador edited_in usado pelo instantâneo.");
verificar($disponiveis(2) === ["REATRIBUIDO-A-PARA-B"], "PC B recebe o romaneio reatribuído; o criado nele sem edição no central ele já tem: " . json_encode($disponiveis(2)));
verificar(!in_array("SEM-PC-FIXO", $disponiveis(1), true) && !in_array("SEM-PC-FIXO", $disponiveis(2), true), "Sem PC fixo com 2 PCs não vai a nenhum PC (destino na preparação).");

verificar($reatribuidos(1, 11) === ["REATRIBUIDO-A-PARA-B", "PREPARADO-NA-B", "CRIADO-NO-B", "REATRIBUIDO-E-FINALIZADO-NA-B"], "PC A é avisado dos romaneios que agora são de outro PC: " . json_encode($reatribuidos(1, 11)));
verificar(!in_array("FINALIZADO-NA-B-HA-MUITO", $reatribuidos(1, 11), true), "Romaneio finalizado fora da janela de 7 dias não pesa no instantâneo.");
verificar(!in_array("DIVISAO-A-E-B", $reatribuidos(1, 11), true), "Romaneio que já passou por esta Dala (divisão de carga) não é retirado.");
verificar(!in_array("SEM-PC-FIXO", $reatribuidos(1, 11), true), "Romaneio sem destino não é retirado de nenhum PC.");
verificar(!in_array("CRIADO-NO-PC-VELHO", $reatribuidos(1, 11), true), "Origem num PC arquivado não retira cópias (PC trocado).");
verificar(!in_array("CRIADO-NO-A", $reatribuidos(1, 11), true) && !in_array("DESTINO-A", $reatribuidos(1, 11), true), "O que é do PC A não sai dele.");
verificar(in_array("CRIADO-NO-A", $reatribuidos(2, 12), true), "Para o PC B, o romaneio criado no A é de outro PC.");

$endpoint = (string) file_get_contents(__DIR__ . "/../servidor/api/sincronizacao/sincronizacao_instalacao.php");
verificar(str_contains($endpoint, '"romaneios_reatribuidos" => $reassignedManifests'), "O instantâneo leva a lista de romaneios reatribuídos.");

// ---------------------------------------------------------------------------
// 2) PC: aplica o aviso e remove só a cópia ainda não carregada.
$pc = novoPdo();
$pc->exec("CREATE TABLE romaneios (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, remote_romaneio_id INTEGER, number TEXT NOT NULL, scheduled_date TEXT, expedidor TEXT, status TEXT NOT NULL)");
$pc->exec("CREATE TABLE romaneio_caminhoes (id INTEGER PRIMARY KEY, romaneio_id INTEGER NOT NULL, remote_truck_id INTEGER, plate TEXT, driver_name TEXT)");
$pc->exec("CREATE TABLE romaneio_itens (id INTEGER PRIMARY KEY, company_id INTEGER, romaneio_id INTEGER, truck_id INTEGER, product_id INTEGER, planned_quantity INTEGER)");
$pc->exec("CREATE TABLE carregamentos (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, romaneio_id INTEGER, state TEXT NOT NULL)");
$pc->exec("CREATE TABLE fila_sincronizacao (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, aggregate_type TEXT NOT NULL, aggregate_id INTEGER NOT NULL, status TEXT NOT NULL, payload TEXT NOT NULL DEFAULT '{}')");
$pc->exec("CREATE TABLE logs_auditoria (id INTEGER PRIMARY KEY AUTOINCREMENT, event_uuid TEXT NOT NULL, company_id INTEGER, user_id INTEGER, action TEXT NOT NULL, entity_type TEXT NOT NULL, entity_id INTEGER NOT NULL, metadata TEXT, delivered_at TEXT)");
$pc->exec("INSERT INTO romaneios (id, company_id, remote_romaneio_id, number, status) VALUES
    (1, 7, 103, 'REATRIBUIDO-A-PARA-B', 'AGUARDANDO'),
    (2, 7, 105, 'PREPARADO-NA-B', 'AGUARDANDO'),
    (3, 7, 150, 'JA-CARREGADO-AQUI', 'EM_ANDAMENTO'),
    (4, 7, 151, 'COM-EVENTO-PENDENTE', 'AGUARDANDO'),
    (5, 7, 102, 'DESTINO-A', 'AGUARDANDO'),
    (6, 8, 103, 'OUTRA-EMPRESA', 'AGUARDANDO'),
    (7, 7, 152, 'CARREGAMENTO-LOCAL', 'AGUARDANDO'),
    (8, 7, 109, 'REATRIBUIDO-E-FINALIZADO-NA-B', 'AGUARDANDO')");
$pc->exec("INSERT INTO romaneio_caminhoes (id, romaneio_id, remote_truck_id, plate) VALUES (1, 1, 1, 'ABC1D23'), (2, 2, 2, 'ABC1D23')");
$pc->exec("INSERT INTO romaneio_itens (company_id, romaneio_id, truck_id, product_id, planned_quantity) VALUES (7, 1, 1, 9, 10), (7, 2, 2, 9, 5)");
$pc->exec("INSERT INTO carregamentos VALUES (1, 7, 3, 'CARREGANDO'), (2, 7, 7, 'FINALIZADO')");
$pc->exec("INSERT INTO fila_sincronizacao (company_id, aggregate_type, aggregate_id, status) VALUES (7, 'romaneio', 4, 'PENDENTE')");

$repo = new RepositorioRomaneiosRemotos($pc, new RepositorioFilaSincronizacao($pc));
$aviso = [
    ["id" => 103, "number" => "REATRIBUIDO-A-PARA-B"],
    ["id" => 105, "number" => "PREPARADO-NA-B"],
    ["id" => 150, "number" => "JA-CARREGADO-AQUI"],
    ["id" => 151, "number" => "COM-EVENTO-PENDENTE"],
    ["id" => 152, "number" => "CARREGAMENTO-LOCAL"],
    ["id" => 109, "number" => "REATRIBUIDO-E-FINALIZADO-NA-B"],
    ["id" => 0, "number" => "inválido"],
    "lixo",
];
$removidos = $repo->removerRomaneiosReatribuidos(7, $aviso);
sort($removidos);
verificar($removidos === [1, 2, 8], "Só as cópias AGUARDANDO sem carregamento e sem evento pendente saem: " . json_encode($removidos));
$restantes = $pc->query("SELECT id FROM romaneios ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
verificar(array_map('intval', $restantes) === [3, 4, 5, 6, 7], "Carregado aqui, pendente, próprio, outra empresa e com carregamento local ficam.");
verificar((int) $pc->query("SELECT COUNT(*) FROM romaneio_caminhoes")->fetchColumn() === 0, "Caminhões da cópia removida saem junto.");
verificar((int) $pc->query("SELECT COUNT(*) FROM romaneio_itens")->fetchColumn() === 0, "Itens da cópia removida saem junto.");
$audit = $pc->query("SELECT action, entity_id, delivered_at FROM logs_auditoria ORDER BY entity_id")->fetchAll();
verificar(count($audit) === 3 && $audit[0]["action"] === "ROMANEIO_REATRIBUIDO" && $audit[0]["delivered_at"] !== null, "A remoção fica auditada no PC e não volta ao central.");
verificar((int) $pc->query("SELECT COUNT(*) FROM fila_sincronizacao")->fetchColumn() === 1, "Nada novo vai para a fila do PC.");

// Aviso repetido e central antigo (sem a lista) não fazem nada.
verificar($repo->removerRomaneiosReatribuidos(7, $aviso) === [], "Aviso repetido não remove de novo.");
verificar($repo->removerRomaneiosReatribuidos(7, null) === [] && $repo->removerRomaneiosReatribuidos(7, "x") === [], "Central antigo (sem lista) ou lista inválida não derrubam o instantâneo.");

$service = (string) file_get_contents(__DIR__ . "/../servidor/src/Aplicacao/ServicoSincronizacaoRemota.php");
verificar(str_contains($service, '$snapshot["romaneios_reatribuidos"] ?? []'), "O PC aplica a lista do instantâneo e tolera central antigo.");

// ---------------------------------------------------------------------------
// 3) PC: romaneio já preparado aqui e que o central ainda lista como disponível
// (CARREGAMENTO_PREPARADO na fila, agregado 'carregamento'). O instantâneo não
// pode regredir o status para AGUARDANDO nem trocar caminhão e itens da carga.
$pc->exec("INSERT INTO romaneios (id, company_id, remote_romaneio_id, number, scheduled_date, status) VALUES
    (20, 7, 120, 'PREPARADO-AQUI', '2026-12-05', 'EM_ANDAMENTO'),
    (21, 7, 121, 'CARREGAMENTO-LOCAL-AGUARDANDO', '2026-12-05', 'AGUARDANDO'),
    (22, 7, 122, 'LIVRE', '2026-12-04', 'AGUARDANDO')");
$pc->exec("INSERT INTO romaneio_caminhoes (id, romaneio_id, remote_truck_id, plate) VALUES (20, 20, 220, 'ABC1D23'), (21, 21, 221, 'ABC1D23')");
$pc->exec("INSERT INTO romaneio_itens (company_id, romaneio_id, truck_id, product_id, planned_quantity) VALUES (7, 20, 20, 9, 10), (7, 21, 21, 9, 10)");
$pc->exec("INSERT INTO carregamentos VALUES (20, 7, 20, 'CARREGANDO'), (21, 7, 21, 'PREPARANDO')");
$pc->exec("INSERT INTO fila_sincronizacao (company_id, aggregate_type, aggregate_id, status) VALUES (7, 'carregamento', 20, 'PENDENTE')");
$disponivelNoCentral = static fn (int $id, string $number): array => [
    "id" => $id, "number" => $number, "status" => "AGUARDANDO", "scheduled_date" => "2026-12-06", "expedidor" => null,
    "trucks" => [["id" => 900 + $id, "plate" => "XYZ9Z99", "items" => [["code" => "OUTRO", "planned_quantity" => 1]]]],
];
$semCaminhoes = static fn (array $manifest): array => array_merge($manifest, ["trucks" => []]);
$repo->sincronizarRomaneiosDisponiveis(7, [
    $semCaminhoes($disponivelNoCentral(120, "PREPARADO-AQUI")),
    $semCaminhoes($disponivelNoCentral(121, "CARREGAMENTO-LOCAL-AGUARDANDO")),
]);
$estado = $pc->query("SELECT id, status, scheduled_date FROM romaneios WHERE id IN (20, 21) ORDER BY id")->fetchAll();
verificar($estado[0]["status"] === "EM_ANDAMENTO" && $estado[0]["scheduled_date"] === "2026-12-05", "Romaneio em carga no PC não volta para AGUARDANDO: " . json_encode($estado[0]));
verificar($estado[1]["status"] === "AGUARDANDO" && $estado[1]["scheduled_date"] === "2026-12-05", "Romaneio com carregamento local não é regravado pelo central: " . json_encode($estado[1]));
$repo->sincronizarRomaneiosDisponiveis(7, [
    $disponivelNoCentral(120, "PREPARADO-AQUI"),
    $disponivelNoCentral(121, "CARREGAMENTO-LOCAL-AGUARDANDO"),
]);
verificar((int) $pc->query("SELECT COUNT(*) FROM romaneio_caminhoes WHERE romaneio_id IN (20, 21)")->fetchColumn() === 2
    && (int) $pc->query("SELECT COUNT(*) FROM romaneio_caminhoes WHERE plate = 'XYZ9Z99'")->fetchColumn() === 0, "Caminhão da carga ativa não é trocado.");
verificar((int) $pc->query("SELECT COUNT(*) FROM romaneio_itens WHERE romaneio_id IN (20, 21) AND product_id = 9 AND planned_quantity = 10")->fetchColumn() === 2, "Itens da carga ativa não são trocados.");
// Romaneio ainda não preparado continua recebendo a edição do central.
$pc->exec("UPDATE romaneios SET status = 'IMPORTADO' WHERE id = 22");
$repo->sincronizarRomaneiosDisponiveis(7, [array_merge($disponivelNoCentral(122, "LIVRE"), ["trucks" => []])]);
$livre = $pc->query("SELECT status, scheduled_date FROM romaneios WHERE id = 22")->fetch();
verificar($livre["status"] === "AGUARDANDO" && $livre["scheduled_date"] === "2026-12-06", "Romaneio livre segue recebendo a edição do central: " . json_encode($livre));

echo "Romaneio criado no PC volta a ele com a edição do central; romaneio destinado a outro PC sai do PC antigo sem tocar no que já foi carregado.\n";
