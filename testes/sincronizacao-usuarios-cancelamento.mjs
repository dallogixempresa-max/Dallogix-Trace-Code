import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

const sync = await readFile(new URL("../servidor/api/sincronizacao/sincronizacao_eventos.php", import.meta.url), "utf8");
const payload = await readFile(new URL("../servidor/src/Persistencia/RepositorioPayloadSincronizacao.php", import.meta.url), "utf8");
const bloco = (inicio) => sync.slice(sync.indexOf(inicio), sync.indexOf("\n        if (", sync.indexOf(inicio) + inicio.length));

test("usuário criado ou alterado no PC vai ao Central com o hash da senha, nunca a senha", () => {
  assert.match(payload, /in_array\(\$action, \["USUARIO_CRIADO", "USUARIO_ATUALIZADO", "SENHA_ATUALIZADA"\], true\)/);
  assert.match(payload, /SELECT email, name, role, active, password_hash, must_change_password, remote_user_id\s+FROM usuarios WHERE id = :id AND company_id = :company_id/);
  assert.doesNotMatch(payload, /"password"\s*=>/);
});

test("Central aplica o login vindo do PC pelo repositório de usuários (só empresa, sem administrador)", () => {
  const b = bloco('if (in_array($action, ["USUARIO_CRIADO", "USUARIO_ATUALIZADO", "SENHA_ATUALIZADA"], true)) {');
  assert.match(b, /\$userSyncRepository->aplicarEventoDoPc\(\s*\$companyId,\s*\$installationId,/);
  assert.match(b, /\$replay,/);
  assert.match(b, /"\[redigido\]"/, "a auditoria não guarda o hash");
  assert.doesNotMatch(b, /UPDATE usuarios/);
});

test("carregamento cancelado no PC é finalizado no Central", () => {
  const b = bloco('if ($action === "CARREGAMENTO_CANCELADO") {');
  assert.match(b, /\$loadingEventsRepository->finalizar\(\$companyId, \$loadingId\)/);
  assert.match(payload, /"CARREGAMENTO_FINALIZADO",\s*"CARREGAMENTO_CANCELADO",/);
});

test("reenvio desses eventos é seguro", () => {
  assert.match(sync, /"CARREGAMENTO_CANCELADO",\s*"USUARIO_CRIADO",\s*"USUARIO_ATUALIZADO",/);
});
