<?php
declare(strict_types=1);

// Configurações da empresa (mapeamento do PDF, campo de busca, gateway):
// o Central é a fonte e chega a todos os PCs no instantâneo; a alteração
// feita num PC sobe ao Central. sync_remote_url nunca sincroniza.

require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioFilaSincronizacao.php";
require_once __DIR__ . "/../servidor/src/Persistencia/RepositorioConfiguracoesEmpresaSincronizadas.php";

use App\Persistencia\RepositorioConfiguracoesEmpresaSincronizadas as Repositorio;
use App\Persistencia\RepositorioFilaSincronizacao;

function verificar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function banco(): PDO
{
    $pdo = new PDO("sqlite::memory:", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE configuracoes_empresa (company_id INTEGER PRIMARY KEY, gateway_public_ip TEXT, sync_remote_url TEXT, pdf_field_mapping TEXT, pdf_search_field TEXT NOT NULL DEFAULT 'barcode', updated_by INTEGER, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, sync_revisao INTEGER NOT NULL DEFAULT 0)");
    $pdo->exec("CREATE TABLE fila_sincronizacao (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, aggregate_type TEXT NOT NULL, aggregate_id INTEGER NOT NULL, status TEXT NOT NULL, payload TEXT NOT NULL DEFAULT '{}')");
    return $pdo;
}

// 1) Central monta o instantâneo com as configurações da empresa.
$central = banco();
$central->exec("INSERT INTO configuracoes_empresa (company_id, gateway_public_ip, sync_remote_url, pdf_field_mapping, pdf_search_field, updated_at, sync_revisao) VALUES (7, 'gw.example.com', NULL, '{\"sku\":\"Código\",\"quantity\":\"Qtd\"}', 'sku', '2026-12-01 10:00:00', 4)");
$snapshot = (new Repositorio($central))->paraInstantaneo(7);
verificar(is_array($snapshot), "O instantâneo deve levar as configurações da empresa.");
verificar($snapshot["pdf_search_field"] === "sku", "Campo de busca não foi enviado.");
verificar((array) $snapshot["pdf_field_mapping"] === ["quantity" => "Qtd", "sku" => "Código"], "Mapeamento do PDF não foi enviado.");
verificar(!array_key_exists("sync_remote_url", $snapshot), "sync_remote_url é por instalação e não pode ir no instantâneo.");
verificar($snapshot["revisao"] === 4, "O instantâneo deve levar a revisão do Central.");
verificar((new Repositorio($central))->paraInstantaneo(99) === null, "Empresa sem configuração não envia bloco.");
$snapshot = json_decode(json_encode($snapshot), true);

// 2) PC aplica o instantâneo sem tocar na URL do Central.
$pc = banco();
$pc->exec("INSERT INTO configuracoes_empresa (company_id, sync_remote_url, pdf_field_mapping, pdf_search_field) VALUES (7, 'https://central.example.com', NULL, 'barcode')");
$fila = new RepositorioFilaSincronizacao($pc);
$repoPc = new Repositorio($pc);
verificar($repoPc->aplicarDoCentral(7, $snapshot, $fila) === 1, "O PC deve aplicar a configuração do Central.");
$row = $pc->query("SELECT * FROM configuracoes_empresa WHERE company_id = 7")->fetch(PDO::FETCH_ASSOC);
verificar($row["pdf_search_field"] === "sku" && json_decode($row["pdf_field_mapping"], true) === ["quantity" => "Qtd", "sku" => "Código"], "Configuração do Central não chegou ao PC.");
verificar($row["sync_remote_url"] === "https://central.example.com", "A URL do Central no PC não pode ser alterada.");
verificar($row["gateway_public_ip"] === "gw.example.com", "Gateway da empresa não chegou ao PC.");
verificar($repoPc->revisaoLocal(7) === 4, "O PC deve guardar a revisão do Central aplicada.");
verificar($repoPc->aplicarDoCentral(7, $snapshot, $fila) === 0, "Reaplicar a mesma configuração não deve gravar.");
// PC sem linha local: cria.
verificar($repoPc->aplicarDoCentral(8, $snapshot, $fila) === 1, "PC sem configuração local deve recebê-la.");
// Central antigo (sem a chave) ou conteúdo inválido: mantém a local.
verificar($repoPc->aplicarDoCentral(7, null, $fila) === 0, "Central antigo não pode apagar a configuração local.");
verificar($repoPc->aplicarDoCentral(7, ["pdf_search_field" => "nome"], $fila) === 0, "Configuração inválida deve ser ignorada.");

// 3) Alteração local ainda não enviada é preservada até subir ao Central.
$pc->exec("UPDATE configuracoes_empresa SET pdf_search_field = 'barcode' WHERE company_id = 7");
$pc->exec("INSERT INTO fila_sincronizacao (company_id, aggregate_type, aggregate_id, status) VALUES (7, 'configuracoes_empresa', 7, 'PENDENTE')");
verificar($repoPc->aplicarDoCentral(7, $snapshot, $fila) === 0, "Alteração local pendente não pode ser sobrescrita.");
$pc->exec("UPDATE fila_sincronizacao SET status = 'ENVIADO'");
verificar($repoPc->aplicarDoCentral(7, $snapshot, $fila) === 1, "Depois de enviada, o Central volta a prevalecer.");

// 4) Central aplica a alteração feita no PC.
$repoCentral = new Repositorio($central);
$depois = (int) (strtotime("2026-12-02 10:00:00 UTC") * 1000);
$antes = (int) (strtotime("2026-11-30 10:00:00 UTC") * 1000);
verificar($repoCentral->aplicarDoPc(7, [
    "gateway_public_ip" => "", "pdf_search_field" => "barcode",
    "pdf_field_mapping" => ["sku" => "Cód. barras"], "changed_at_epoch_ms" => $depois,
]) === 1, "O Central deve aplicar CONFIGURACAO_ATUALIZADA vinda do PC.");
$row = $central->query("SELECT * FROM configuracoes_empresa WHERE company_id = 7")->fetch(PDO::FETCH_ASSOC);
verificar($row["pdf_search_field"] === "barcode" && json_decode($row["pdf_field_mapping"], true) === ["sku" => "Cód. barras"], "A alteração do PC não chegou ao Central.");
// Evento antigo (sem valores) só fica na auditoria.
verificar($repoCentral->aplicarDoPc(7, ["pdf_fields" => ["sku"], "pdf_search_field" => "sku"]) === 0, "Evento antigo do PC não pode alterar o Central.");
// Alteração do Central mais recente que a do PC prevalece.
$central->exec("UPDATE configuracoes_empresa SET pdf_search_field = 'sku', updated_at = '2026-12-01 10:00:00' WHERE company_id = 7");
verificar($repoCentral->aplicarDoPc(7, [
    "pdf_search_field" => "barcode", "pdf_field_mapping" => [], "changed_at_epoch_ms" => $antes,
]) === 0, "Alteração do PC mais antiga que a do Central não pode sobrescrevê-la.");

// 4b) Revisão em vez de relógio: PC com relógio adiantado não sobrescreve
// mudança posterior do admin; PC atrasado baseado na revisão atual é aplicado.
$central->exec("UPDATE configuracoes_empresa SET pdf_search_field = 'sku', sync_revisao = 7, updated_at = '2026-12-01 10:00:00' WHERE company_id = 7");
$futuro = (int) (strtotime("2030-01-01 00:00:00 UTC") * 1000);
verificar($repoCentral->aplicarDoPc(7, [
    "pdf_search_field" => "barcode", "pdf_field_mapping" => [], "changed_at_epoch_ms" => $futuro, "base_revisao" => 6,
]) === 0, "PC com relógio adiantado e revisão velha não pode sobrescrever o admin.");
verificar(str_contains((string) $repoCentral->consumirDescarte(), "descartada"), "O descarte da alteração do PC deve ser informado.");
verificar($repoCentral->consumirDescarte() === null, "O aviso de descarte é consumido uma vez.");
verificar($repoCentral->aplicarDoPc(7, [
    "pdf_search_field" => "barcode", "pdf_field_mapping" => [], "changed_at_epoch_ms" => $antes, "base_revisao" => 7,
]) === 1, "PC com relógio atrasado, mas na revisão atual, deve ser aplicado.");
verificar((int) $central->query("SELECT sync_revisao FROM configuracoes_empresa WHERE company_id = 7")->fetchColumn() === 8,
    "Alteração do PC aplicada conta uma revisão no Central.");

// 5) Integração nos pontos de sincronização.
$root = __DIR__ . "/..";
$eventos = file_get_contents("{$root}/servidor/api/sincronizacao/sincronizacao_eventos.php");
verificar(preg_match('/\$action === "CONFIGURACAO_ATUALIZADA"\) \{\s*\$companySettingsRepository = new RepositorioConfiguracoesEmpresaSincronizadas\(\$pdo\);\s*\$companySettingsRepository->aplicarDoPc/', $eventos) === 1
    && str_contains($eventos, '"sincronizacao.eventos.configuracoes_empresa"'), "O Central deve tratar CONFIGURACAO_ATUALIZADA e registrar o descarte.");
verificar(str_contains((string) file_get_contents("{$root}/banco-de-dados/migrations/101_revisao_configuracoes_empresa.sql"), "ADD COLUMN sync_revisao"), "Migração da revisão das configurações.");
$instalacao = file_get_contents("{$root}/servidor/api/sincronizacao/sincronizacao_instalacao.php");
verificar(str_contains($instalacao, '"configuracoes_empresa" => (new App\Persistencia\RepositorioConfiguracoesEmpresaSincronizadas($pdo))'), "O instantâneo deve levar configuracoes_empresa.");
$remota = file_get_contents("{$root}/servidor/src/Aplicacao/ServicoSincronizacaoRemota.php");
verificar(str_contains($remota, '$snapshot["configuracoes_empresa"] ?? null'), "O PC deve aplicar configuracoes_empresa do instantâneo.");
$config = file_get_contents("{$root}/servidor/api/sistema/configuracoes.php");
verificar(str_contains($config, '"pdf_field_mapping" => (object) $mappingNormalizado') && str_contains($config, '"changed_at_epoch_ms"')
    && str_contains($config, '"base_revisao" => $baseRevision'), "O evento do PC deve levar os valores da configuração.");

echo "ok\n";
