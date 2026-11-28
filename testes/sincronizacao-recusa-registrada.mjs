import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

test("lote de sincronização recusado (422) fica registrado em logs_erros", async () => {
  const fonte = await readFile(new URL("../servidor/api/sincronizacao/sincronizacao_eventos.php", import.meta.url), "utf8");
  const captura = fonte.slice(fonte.lastIndexOf("} catch (Throwable $exception) {"));
  const registro = captura.indexOf('registrar_log_erro($exception, "sincronizacao.eventos.rejeitado")');
  const resposta = captura.indexOf('responder_json(["error" => $exception->getMessage()], 422)');
  assert.ok(registro > 0, "a recusa do lote precisa ir para logs_erros");
  assert.ok(resposta > registro, "o registro precisa acontecer antes de responder 422 ao PC");
  assert.ok(captura.indexOf("$pdo->rollBack()") < registro, "o log é gravado depois do rollback, fora da transação desfeita");
});

test("limite de memória do MySQL é configurável e mantém 512m por padrão", async () => {
  const compose = await readFile(new URL("../docker-compose.yml", import.meta.url), "utf8");
  const mysql = compose.slice(compose.indexOf("\n  mysql:"), compose.indexOf("\n  mysql:") + 600);
  assert.match(mysql, /mem_limit: \$\{TRACE_MYSQL_MEM_LIMIT:-512m\}/);
});
