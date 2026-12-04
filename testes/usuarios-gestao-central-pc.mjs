import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

const ler = (caminho) => readFile(new URL(`../${caminho}`, import.meta.url), "utf8");
const usuarios = await ler("servidor/api/usuarios/usuarios.php");
const login = await ler("servidor/api/autenticacao/login.php");
const trocarSenha = await ler("servidor/api/autenticacao/trocar_senha.php");
const instantaneo = await ler("servidor/api/sincronizacao/sincronizacao_instalacao.php");
const remota = await ler("servidor/src/Aplicacao/ServicoSincronizacaoRemota.php");
const mapeamentos = await ler("servidor/src/Persistencia/RepositorioMapeamentosSincronizacao.php");
const tela = await ler("interface/telas/usuarios/usuarios.js");
const migration = await ler("banco-de-dados/migrations/094_usuarios_sincronizacao_pc.sql");

test("ADMIN_EMPRESA cria e edita administradores da própria empresa só no Central", () => {
  assert.match(usuarios, /\$perfisGerenciaveis = \$eAdministradorPlataforma \|\| !trace_e_instalacao_local\(\)\s*\? \["ADMIN_EMPRESA", "SUPERVISOR", "USUARIO"\]\s*: \["SUPERVISOR", "USUARIO"\];/);
  assert.equal((usuarios.match(/\$perfisPermitidos = \$perfisGerenciaveis;/g) || []).length, 2, "criação e edição");
  assert.match(usuarios, /!in_array\(\$usuarioExistente\["role"\], \$perfisGerenciaveis, true\)/);
  assert.doesNotMatch(usuarios, /ADMIN_DALLOGIX", "ADMIN_EMPRESA", "SUPERVISOR/);
  // Continua impedindo desativar o próprio acesso.
  assert.match(usuarios, /\(int\) \$id === \(int\) \$ator\["id"\] && \(!\$ativo \|\| \$perfil !== \$usuarioExistente\["role"\]\)/);
  assert.match(tela, /const roleOptions = platform \|\| centralInstallation/);
});

test("tela de usuários decide Central/PC pelo installation_mode do health, não pelo endereço", async () => {
  // PC industrial aberto pelo IP da rede local (tablet, outro micro).
  globalThis.window = { location: { hostname: "192.168.0.10", search: "" } };
  const { users } = await import("../interface/telas/usuarios/usuarios.js");
  const render = (installationMode) => users({
    state: { userRole: "ADMIN_EMPRESA", installationMode, users: [], companies: [] },
  });
  assert.doesNotMatch(render("local"), /value="ADMIN_EMPRESA"/, "PC pelo IP não oferece Administrador");
  assert.doesNotMatch(render("local"), /Crie administradores/);
  assert.doesNotMatch(render(null), /value="ADMIN_EMPRESA"/, "antes do health, perfil restrito");
  assert.match(render("central"), /value="ADMIN_EMPRESA"/, "Central oferece Administrador");
  assert.match(render("central"), /Crie administradores, supervisores e usuários para sua empresa\./);
  assert.doesNotMatch(tela, /window\.location\.hostname/);
  const aplicacao = await ler("interface/js/aplicacao.js");
  assert.match(aplicacao, /store\.state\.installationMode = mode;/);
  assert.match(aplicacao, /if \(previousMode !== mode && currentPage === "users"\) render\(\);/);
});

test("edição no PC registra só o que mudou e a versão do Central de partida", () => {
  for (const campo of ["name_changed", "role_changed", "active_changed", "base_auth_version", "password_reset"]) {
    assert.match(usuarios, new RegExp(`"${campo}" =>`), campo);
  }
  assert.match(usuarios, /remote_auth_version = remote_auth_version \+ 1/);
  assert.match(usuarios, /"remote_auth_version" => trace_e_instalacao_local\(\) \? 1 : null/);
  assert.match(trocarSenha, /"base_auth_version" => \$stored\["remote_auth_version"\] === null/);
  assert.match(trocarSenha, /remote_auth_version = remote_auth_version \+ 1/);
});

test("login de conta da empresa criada no PC também consulta o Central", () => {
  assert.match(login, /\$contaEmpresa = is_array\(\$usuario\) && \$usuario\["company_id"\] !== null;/);
  assert.match(login, /\(\$identidadeCentral \|\| \$contaEmpresa \|\| !\$usuario/);
  assert.match(login, /temEventoPendente/);
});

test("instantâneo Central -> PC leva e aplica os logins da empresa", () => {
  assert.match(instantaneo, /"usuarios" => \(new App\\Persistencia\\RepositorioUsuariosSincronizacao\(\$pdo\)\)->listarParaInstantaneo\(\$companyId\)/);
  assert.match(remota, /if \(is_array\(\$snapshot\["usuarios"\] \?\? null\)\) \{/, "Central antigo sem a chave é tolerado");
  assert.match(remota, /->aplicarInstantaneo\(\$companyId, \$snapshot\["usuarios"\]\)/);
  assert.match(remota, /->reenviarCriadosSomenteNoPc\(\$companyId\)/);
  assert.match(mapeamentos, /->aplicarMapeamento\(/);
});

test("migration 094 é idempotente", () => {
  assert.equal((migration.match(/information_schema\.columns/g) || []).length, 2);
  assert.match(migration, /ADD COLUMN source_installation_id BIGINT UNSIGNED NULL/);
  assert.match(migration, /ADD COLUMN remote_auth_version INT UNSIGNED NULL/);
});
