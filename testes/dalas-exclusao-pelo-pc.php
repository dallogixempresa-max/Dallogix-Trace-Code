<?php
declare(strict_types=1);

// Exclusão da Dala vinda do PC (DALA_EXCLUIDA):
// 1) carregamentos FINALIZADOS também são desvinculados, senão a FK impedia o
//    DELETE e a Dala ficava "fantasma" no Central (erro 1451 engolido);
// 2) o PC volta a poder vincular a próxima Dala que cadastrar
//    (auto_link_first_dala = 1), mesmo se a Master tinha vinculado a anterior.

require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioDalasEventos.php";

use App\Persistencia\RepositorioDalasEventos;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class PdoSqliteMysql extends PDO
{
    public function __construct()
    {
        parent::__construct("sqlite::memory:", null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->exec("PRAGMA foreign_keys = ON");
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace("NOW(3)", "CURRENT_TIMESTAMP", $query), $options);
    }
}

$pdo = new PdoSqliteMysql();
$pdo->exec("CREATE TABLE equipamentos (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, equipment_code TEXT NOT NULL)");
$pdo->exec("CREATE TABLE carregamentos (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, equipment_id INTEGER NULL REFERENCES equipamentos(id), state TEXT NOT NULL, started_at TEXT NULL)");
$pdo->exec("CREATE TABLE solicitacoes_comandos_clp (id INTEGER PRIMARY KEY, company_id INTEGER, equipment_id INTEGER, status TEXT, completed_at TEXT, response_message TEXT)");
$pdo->exec("CREATE TABLE solicitacoes_imagens_evidencia (id INTEGER PRIMARY KEY, equipment_id INTEGER, status TEXT, error_message TEXT)");
$pdo->exec("CREATE TABLE eventos_sensor (id INTEGER PRIMARY KEY, equipment_id INTEGER)");
$pdo->exec("CREATE TABLE imagens (id INTEGER PRIMARY KEY, equipment_id INTEGER)");
$pdo->exec("CREATE TABLE dispositivos (id INTEGER PRIMARY KEY, company_id INTEGER, equipment_id INTEGER)");
$pdo->exec("CREATE TABLE gatilhos_dala (id INTEGER PRIMARY KEY, equipment_id INTEGER)");
$pdo->exec("CREATE TABLE acoes_dala (id INTEGER PRIMARY KEY, equipment_id INTEGER)");
$pdo->exec("CREATE TABLE status_dispositivos (id INTEGER PRIMARY KEY, equipment_id INTEGER)");
$pdo->exec("CREATE TABLE instalacoes_industriais (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, equipment_id INTEGER NULL, auto_link_first_dala INTEGER NOT NULL DEFAULT 1, last_equipment_code TEXT NULL)");

$pdo->exec("INSERT INTO equipamentos (id, company_id, equipment_code) VALUES (3, 7, 'dala_a')");
$pdo->exec("INSERT INTO carregamentos (id, company_id, equipment_id, state) VALUES (10, 7, 3, 'FINALIZADO'), (11, 7, 3, 'AGUARDANDO')");
// Vínculo feito pela Master: auto_link_first_dala = 0.
$pdo->exec("INSERT INTO instalacoes_industriais (id, company_id, equipment_id, auto_link_first_dala, last_equipment_code) VALUES (2, 7, 3, 0, 'dala_antiga')");

(new RepositorioDalasEventos($pdo))->excluirDalaVinculada(7, 2, 3);

verificar(
    (int) $pdo->query("SELECT COUNT(*) FROM equipamentos WHERE id = 3")->fetchColumn() === 0,
    "A Dala excluída no PC continuou no Central (Dala fantasma).",
);
verificar(
    (int) $pdo->query("SELECT COUNT(*) FROM carregamentos WHERE equipment_id IS NOT NULL")->fetchColumn() === 0,
    "Carregamento continuou apontando para a Dala excluída.",
);
verificar(
    (string) $pdo->query("SELECT state FROM carregamentos WHERE id = 10")->fetchColumn() === "FINALIZADO",
    "O histórico finalizado não pode mudar de estado.",
);
$installation = $pdo->query("SELECT equipment_id, auto_link_first_dala, last_equipment_code FROM instalacoes_industriais WHERE id = 2")->fetch();
verificar(
    $installation["last_equipment_code"] === null,
    "PC sem Dala local continuou preso ao identificador da Dala excluída.",
);
verificar($installation["equipment_id"] === null, "O PC continuou vinculado à Dala excluída.");
verificar(
    (int) $installation["auto_link_first_dala"] === 1,
    "PC vinculado pela Master não conseguiria vincular a Dala recriada (auto_link_first_dala continuou 0).",
);

echo "Exclusão da Dala pelo PC sem Dala fantasma e com revínculo liberado.\n";
