import assert from "node:assert/strict";
import test from "node:test";
import { errorLogs } from "../interface/telas/logs-erros/logs-erros.js";

// Central: o ADMIN_EMPRESA precisa ver, por Dala/PC, a fila Central→PC que
// falta, a fila de envio do próprio PC e os erros enviados por cada PC.

const store = (diagnostic, rows = []) => ({
  state: {
    errorLogs: rows,
    technicalDiagnostics: diagnostic,
    errorLogsPagination: { page: 1, per_page: 100, total: rows.length, pages: 1 },
    errorLogRetentionDays: 365,
  },
});

test("lista a situação de cada PC industrial por Dala", () => {
  const html = errorLogs(store({
    queue: {},
    disk: {},
    industrial_installations: [
      {
        installation_id: 1, name: "PC A", equipment_code: "DALA-A", equipment_name: "Dala A",
        status: "ONLINE", activated: true, access_blocked: false, stale: false, central_pending: 0,
        local_queue: { pending: 4, errors: 1, dead_letter: 2, last_error: "HTTP 422 <b>" },
      },
      {
        installation_id: 2, name: "PC B", equipment_code: "DALA-B", equipment_name: "Dala B",
        status: "ONLINE", activated: true, access_blocked: false, stale: true, central_pending: 7,
        local_queue: null,
      },
      { installation_id: 3, name: "PC C", equipment_code: "DALA-C", activated: true, access_blocked: true, central_pending: null },
    ],
  }));
  assert.match(html, /PCs industriais por Dala/);
  assert.match(html, /DALA-A · Dala A/);
  assert.match(html, /4 pendente\(s\) · 1 com erro · 2 na fila morta/);
  assert.match(html, /HTTP 422 &lt;b&gt;/, "último erro do PC é escapado");
  assert.match(html, /Parado \(sem sinal\)/);
  assert.match(html, /7 pendente\(s\)/);
  assert.match(html, /Bloqueado/);
});

test("sem PCs (instalação local) a seção não aparece", () => {
  const html = errorLogs(store({ queue: {}, disk: {} }));
  assert.doesNotMatch(html, /PCs industriais por Dala/);
});

test("log enviado por um PC mostra a Dala de origem", () => {
  const html = errorLogs(store({ queue: {}, disk: {} }, [
    {
      criado_em: "2026-12-01 10:00:00", origem: "pc.heartbeat.dispositivo", mensagem: "Sensor: sensor sem resposta Modbus.",
      contexto: JSON.stringify({ pc: { installation_name: "PC B", equipment_code: "DALA-B", equipment_name: "Dala B" } }),
      empresa: "Empresa", usuario: null,
    },
    { criado_em: "2026-12-01 10:00:00", origem: "api", mensagem: "x", contexto: "{}", empresa: "Empresa" },
  ]));
  assert.match(html, /<th>Dala \/ PC<\/th>/);
  assert.match(html, /DALA-B · Dala B<br>PC B/);
  assert.match(html, /<td>Central<\/td>/);
});

test("recusa de lote gravada no Central mostra o PC que a causou", () => {
  // Contexto como gravado por sincronizacao_eventos.php (recusa de lote) e por
  // sincronizacao_instalacao.php (falha ao guardar logs): dados no nível de cima.
  const html = errorLogs(store({ queue: {}, disk: {}, installation_mode: "central" }, [
    {
      criado_em: "2026-12-01 10:00:00", origem: "sincronizacao.eventos.rejeitado", mensagem: "Evento inválido.",
      contexto: JSON.stringify({ installation_id: 2, installation_name: "PC B", equipment_id: 9, equipment_code: "DALA-B", event_uuid: "u1", correlation_id: "c1" }),
      empresa: "Empresa", usuario: null,
    },
    {
      criado_em: "2026-12-01 10:00:00", origem: "sincronizacao.logs_pc", mensagem: "falha",
      contexto: JSON.stringify({ installation_id: 3, installation_name: "", equipment_id: null }),
      empresa: "Empresa", usuario: null,
    },
  ]));
  assert.match(html, /<td>DALA-B<br>PC B<\/td>/);
  assert.match(html, /<td>PC industrial #3<\/td>/);
  assert.doesNotMatch(html, /<td>Central<\/td>/);
});

test("no próprio PC industrial log local não aparece como Central", () => {
  const html = errorLogs(store({ queue: {}, disk: {}, installation_mode: "local" }, [
    { criado_em: "2026-12-01 10:00:00", origem: "api", mensagem: "x", contexto: "{}", empresa: "Empresa" },
  ]));
  assert.match(html, /<td>Este PC<\/td>/);
  assert.doesNotMatch(html, /<td>Central<\/td>/);
});
