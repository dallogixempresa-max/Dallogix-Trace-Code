<?php

declare(strict_types=1);

require_once __DIR__ . "/../../configuracao/bootstrap.php";
require_once __DIR__ . "/../../src/Persistencia/RepositorioTrilhaAuditoria.php";

use App\Persistencia\RepositorioTrilhaAuditoria;

// Trilha de auditoria da empresa (ações do Central e eventos de todos os PCs).
exigir_metodo_http(["GET"]);
$usuario = exigir_perfil(["ADMIN_EMPRESA"]);
if ($usuario["company_id"] === null) {
    responder_json(["error" => "Usuário sem empresa vinculada."], 403);
}
session_write_close();

$repositorio = new RepositorioTrilhaAuditoria(obter_conexao_banco(), trace_e_instalacao_local());
$resultado = $repositorio->listar(
    (int) $usuario["company_id"],
    RepositorioTrilhaAuditoria::normalizarFiltros($_GET),
);
responder_json($resultado);
