<?php
declare(strict_types=1);

// Dala do Central com PC industrial vinculado:
// - excluir no Central é recusado enquanto houver PC ativo (a FK zerava o
//   vínculo e o PC recebia 409 INSTALLATION_DALA_REQUIRED para sempre) ou
//   carregamento operando na Dala;
// - trocar o identificador no Central é recusado (snapshot e eventos do PC
//   passavam a ser rejeitados), igual à tela, que já o mostra somente leitura.

require_once __DIR__ . "/../servidor/src/Aplicacao/PoliticaDalaCentral.php";

use App\Aplicacao\PoliticaDalaCentral;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$endpoint = file_get_contents(__DIR__ . "/../servidor/api/dalas/equipamentos.php");
verificar(
    str_contains($endpoint, "PoliticaDalaCentral::motivoRecusaExclusao("),
    "O DELETE de Dala do Central não consulta os PCs industriais vinculados.",
);
verificar(
    str_contains($endpoint, "PoliticaDalaCentral::motivoRecusaTrocaIdentificador("),
    "O PUT de Dala do Central ainda permite trocar o identificador.",
);

$pdo = new PDO("sqlite::memory:", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE instalacoes_industriais (id INTEGER PRIMARY KEY, company_id INTEGER, equipment_id INTEGER, name TEXT, archived_at TEXT NULL)");
$pdo->exec("CREATE TABLE carregamentos (id INTEGER PRIMARY KEY, company_id INTEGER, equipment_id INTEGER, state TEXT)");
$pdo->exec("INSERT INTO instalacoes_industriais VALUES (1, 7, 3, 'PC-A', NULL), (2, 7, 4, 'PC-B antigo', '2026-11-01 10:00:00')");

$refusal = PoliticaDalaCentral::motivoRecusaExclusao($pdo, 7, 3);
verificar($refusal !== null && str_contains($refusal, "PC-A"), "Dala com PC ativo vinculado foi liberada para exclusão.");
verificar(PoliticaDalaCentral::motivoRecusaExclusao($pdo, 8, 3) === null, "PC de outra empresa bloqueou a exclusão.");
verificar(PoliticaDalaCentral::motivoRecusaExclusao($pdo, 7, 4) === null, "PC arquivado não deve impedir a exclusão.");
verificar(PoliticaDalaCentral::motivoRecusaExclusao($pdo, 7, 5) === null, "Dala sem PC e sem carga foi recusada.");

foreach (["CARREGANDO", "PAUSADO", "FINALIZANDO", "EMERGENCIA"] as $index => $state) {
    $pdo->exec("DELETE FROM carregamentos");
    $pdo->prepare("INSERT INTO carregamentos VALUES (?, 7, 5, ?)")->execute([$index + 1, $state]);
    verificar(
        PoliticaDalaCentral::motivoRecusaExclusao($pdo, 7, 5) !== null,
        "Dala com carregamento {$state} foi liberada para exclusão.",
    );
}
foreach (["AGUARDANDO", "PREPARANDO", "FINALIZADO"] as $state) {
    $pdo->exec("DELETE FROM carregamentos");
    $pdo->prepare("INSERT INTO carregamentos VALUES (1, 7, 5, ?)")->execute([$state]);
    verificar(
        PoliticaDalaCentral::motivoRecusaExclusao($pdo, 7, 5) === null,
        "Carregamento {$state} não deve impedir a exclusão (o Central o devolve para AGUARDANDO).",
    );
}

verificar(
    PoliticaDalaCentral::motivoRecusaTrocaIdentificador(false, "dala_a", "dala_a1") !== null,
    "O Central aceitou trocar o identificador da Dala.",
);
verificar(
    PoliticaDalaCentral::motivoRecusaTrocaIdentificador(false, "dala_a", "dala_a") === null,
    "Editar nome/IP sem trocar o identificador foi recusado.",
);
verificar(
    PoliticaDalaCentral::motivoRecusaTrocaIdentificador(true, "dala_a", "dala_a1") === null,
    "No PC a troca continua permitida (o evento leva o código anterior).",
);

echo "Exclusão e troca de identificador de Dala com PC vinculado protegidas no Central.\n";
