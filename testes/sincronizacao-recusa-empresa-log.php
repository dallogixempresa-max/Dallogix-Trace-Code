<?php
declare(strict_types=1);

// Central: a recusa de um lote de sincronização do PC era gravada em
// logs_erros com company_id NULL (o endpoint roda sem sessão), e o
// ADMIN_EMPRESA, que só vê os logs da própria empresa, nunca via a causa.
// O teste executa registrar_log_erro() real com SQLite e confere que o
// endpoint passa a empresa e o PC da credencial da instalação.

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO("sqlite::memory:", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE logs_erros (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NULL, user_id INTEGER NULL, origem TEXT NOT NULL, mensagem TEXT NOT NULL, contexto TEXT NULL, criado_em TEXT DEFAULT CURRENT_TIMESTAMP)");

function db(): PDO
{
    return $GLOBALS["pdo"];
}
function obter_usuario_sessao(): ?array
{
    return $GLOBALS["sessao"] ?? null;
}
function trace_redigir_segredos(string $value): string
{
    return $value;
}
function trace_correlation_id(): string
{
    return "corr-teste";
}
function responder_json(array $payload, int $status = 200): void
{
}

require __DIR__ . "/../servidor/configuracao/eventos.php";
restore_exception_handler();
ini_set("error_log", "/dev/null");

// 1) Sem sessão e sem escopo: comportamento antigo (company_id NULL).
$GLOBALS["sessao"] = null;
registrar_log_erro(new RuntimeException("falha sem escopo"), "teste");
$row = $pdo->query("SELECT company_id FROM logs_erros ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
verificar($row["company_id"] === null, "Sem escopo o log continua sem empresa.");

// 2) Sem sessão, com escopo da instalação: empresa e PC gravados.
registrar_log_erro(new RuntimeException("Produto inválido"), "sincronizacao.eventos.rejeitado", [
    "company_id" => 7,
    "contexto" => ["installation_id" => 3, "equipment_code" => "DALA-02", "event_uuid" => "abc"],
]);
$row = $pdo->query("SELECT company_id, origem, contexto FROM logs_erros ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
verificar((int) $row["company_id"] === 7, "A recusa precisa ficar com a empresa do PC.");
$context = json_decode((string) $row["contexto"], true);
verificar(($context["installation_id"] ?? null) === 3, "O contexto precisa identificar a instalação.");
verificar(($context["equipment_code"] ?? null) === "DALA-02", "O contexto precisa identificar a Dala.");
verificar(($context["correlation_id"] ?? null) === "corr-teste", "O rastreamento continua no contexto.");

// 3) Sessão comum continua valendo quando não há escopo.
$GLOBALS["sessao"] = ["id" => null, "company_id" => 9];
registrar_log_erro(new RuntimeException("falha com sessão"), "teste");
verificar((int) $pdo->query("SELECT company_id FROM logs_erros ORDER BY id DESC LIMIT 1")->fetchColumn() === 9, "Sessão continua definindo a empresa.");

// 4) O endpoint de eventos passa a empresa e a instalação autenticada.
$source = (string) file_get_contents(__DIR__ . "/../servidor/api/sincronizacao/sincronizacao_eventos.php");
$catch = substr($source, (int) strrpos($source, "} catch (Throwable \$exception) {"));
verificar(
    preg_match('/registrar_log_erro\(\$exception, "sincronizacao\.eventos\.rejeitado", \[\s*"company_id" => \$companyId,/', $catch) === 1,
    "sincronizacao_eventos.php precisa gravar a recusa com o company_id da instalação.",
);
verificar(str_contains($catch, '"installation_id" => $installationId'), "A recusa precisa levar a instalação.");

echo "ok\n";
