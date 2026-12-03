import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

const sync = await readFile(new URL("../servidor/api/sincronizacao/sincronizacao_eventos.php", import.meta.url), "utf8");
const payload = await readFile(new URL("../servidor/src/Persistencia/RepositorioPayloadSincronizacao.php", import.meta.url), "utf8");
const bloco = (inicio) => sync.slice(sync.indexOf(inicio), sync.indexOf("\n        if (", sync.indexOf(inicio) + inicio.length));

test("usuário criado ou alterado no PC vai ao Central com o hash da senha, nunca a senha", () => {
  assert.match(payload, /in_array\(\$action, \["USUARIO_CRIADO", "USUARIO_ATUALIZADO"\], true\)/);
  assert.match(payload, /SELECT email, name, role, active, password_hash, must_change_password\s+FROM usuarios WHERE id = :id AND company_id = :company_id/);
  assert.doesNotMatch(payload, /"password"\s*=>/);
});

test("Central cria ou atualiza o login só da própria empresa e só perfis da empresa", () => {
  const b = bloco('if (in_array($action, ["USUARIO_CRIADO", "USUARIO_ATUALIZADO"], true)) {');
  assert.match(b, /in_array\(\$userRole, \["ADMIN_EMPRESA", "USUARIO"\], true\)/);
  assert.match(b, /INSERT INTO usuarios \(company_id, name, email, password_hash, role, active, must_change_password\)/);
  assert.match(b, /elseif \(\(int\) \(\$existingUser\["company_id"\] \?\? 0\) === \$companyId\)/);
  assert.match(b, /WHERE id = :id AND company_id = :company_id/);
  assert.match(b, /\\\$2\[aby\]/, "só aceita hash bcrypt");
});

test("carregamento cancelado no PC é finalizado no Central", () => {
  const b = bloco('if ($action === "CARREGAMENTO_CANCELADO") {');
  assert.match(b, /\$loadingEventsRepository->finalizar\(\$companyId, \$loadingId\)/);
  assert.match(payload, /"CARREGAMENTO_FINALIZADO",\s*"CARREGAMENTO_CANCELADO",/);
});

test("reenvio desses eventos é seguro", () => {
  assert.match(sync, /"CARREGAMENTO_CANCELADO",\s*"USUARIO_CRIADO",\s*"USUARIO_ATUALIZADO",/);
});
