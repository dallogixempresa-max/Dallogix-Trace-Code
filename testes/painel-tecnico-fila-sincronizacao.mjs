import assert from "node:assert/strict";
import test from "node:test";
import { errorLogs } from "../interface/telas/logs-erros/logs-erros.js";
import { criarTratadorAcoesDiagnostico } from "../interface/js/controladores/acoes-diagnostico.js";

const diagnostico = {
  queue: { pending: 0, errors: 0 },
  disk: {},
  devices: [],
  commands: [],
  queue_recent: [{ id: 3, aggregate_type: "leitura", aggregate_id: 9, status: "ERRO", attempts: 2, last_error: "HTTP 422", created_at: "2026-12-01 09:00:00" }],
  dead_letter: [{ id: 41, event_type: "leitura", aggregate_id: 77, failed_attempts: 10, last_error: "<b>recusado</b>", moved_at: "2026-12-01 10:00:00" }],
  industrial_pcs: [
    { id: 1, name: "PC A", equipment_code: "DALA-A", equipment_name: "Dala A", status: "ONLINE", last_seen_at: "2026-12-01 10:00:00", sync_queue: { pending: 4, processing: 1, errors: 2, dead_letter: 1, oldest_at: "2026-12-01 08:00:00", last_error: "HTTP 422: Evento inválido" } },
    { id: 2, name: "PC B", equipment_code: "DALA-B", equipment_name: "Dala B", status: "ONLINE", last_seen_at: null, sync_queue: null },
  ],
};

test("Painel técnico mostra a fila de cada PC, a fila local e a fila morta com ações", () => {
  const html = errorLogs({ state: { errorLogs: [], technicalDiagnostics: diagnostico } });
  assert.match(html, /Sincronização dos PCs industriais/);
  assert.match(html, /Dala A[\s\S]*4 \/ 1[\s\S]*2 · morta: 1[\s\S]*HTTP 422: Evento inválido/);
  assert.match(html, /Versão do PC sem resumo da fila/);
  assert.match(html, /<th>Dala<\/th><th>Status do PC<\/th><th>Último sinal<\/th>/, "A coluna de status do PC deve ter o cabeçalho certo.");
  // No Central, a métrica soma a fila dos PCs em vez da fila Central→PC.
  assert.match(html, /Sincronização dos PCs<\/small><strong>5 pendente\(s\)<\/strong><span>2 falha\(s\) · 2 na fila morta/);
  assert.match(html, /data-action="dead-letter-requeue" data-id="41"/);
  assert.match(html, /data-action="dead-letter-resolve" data-id="41"/);
  assert.match(html, /&lt;b&gt;recusado&lt;\/b&gt;/);
  assert.match(html, /<code>leitura<\/code> #9/);
});

test("PC sem lista de PCs mantém a métrica da própria fila", () => {
  const html = errorLogs({ state: { errorLogs: [], technicalDiagnostics: { ...diagnostico, industrial_pcs: [], dead_letter: [], queue: { pending: 3, errors: 1 } } } });
  assert.doesNotMatch(html, /Sincronização dos PCs industriais/);
  assert.match(html, /Sincronização<\/small><strong>3 pendente\(s\)<\/strong>/);
  assert.match(html, /Nenhum evento na fila morta/);
});

test("reenfileirar evento da fila morta exige observação e recarrega o diagnóstico", async () => {
  const chamadas = [];
  const store = {
    obterServicoObservabilidade: () => ({
      tratarFilaMorta: async (...args) => { chamadas.push(args); return { resolved: true }; },
    }),
    loadTechnicalDiagnostics: async () => { chamadas.push(["reload"]); },
  };
  let renders = 0;
  const tratar = criarTratadorAcoesDiagnostico({
    store,
    render: () => { renders += 1; },
    notificar: () => {},
    solicitarTexto: async () => "  reenviar após correção  ",
  });
  await tratar("dead-letter-requeue", { dataset: { id: "41" } });
  assert.deepEqual(chamadas, [["41", "requeue", "reenviar após correção"], ["reload"]]);
  assert.equal(renders, 1);

  const semObservacao = criarTratadorAcoesDiagnostico({ store, render: () => {}, notificar: () => {}, solicitarTexto: async () => null });
  chamadas.length = 0;
  await semObservacao("dead-letter-resolve", { dataset: { id: "41" } });
  assert.deepEqual(chamadas, []);
});
