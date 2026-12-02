import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

import { aguardandoPassagemM2052 } from "../interface/js/funcoes/leituras-sem-passagem.js";
import { ErroApi } from "../interface/js/api/ClienteApi.js";
import { createHidScannerCapture, isScannerNoReadMarker } from "../interface/js/controladores/captura-leitor-hid.js";
import { ServicoLeiturasOperacionais } from "../interface/js/servicos/ServicoLeiturasOperacionais.js";
import { ServicoSincronizacao } from "../interface/js/servicos/ServicoSincronizacao.js";
import { MAX_OFFLINE_OPERATIONS_PER_OWNER, OfflineOperationBuffer } from "../interface/js/classes/OfflineOperationBuffer.js";

// Modo leitor (PDV): o resultado do leitor é a saca e não há pulso M2052 que a
// conte depois. Falha de rede, timeout, 5xx e 429 esgotado não podem perder a
// leitura: ela vai para a fila offline com o MESMO X-Trace-Offline-ID.

const application = await readFile(new URL("../interface/js/aplicacao.js", import.meta.url), "utf8");
const ID = "c0ffee00-0000-4000-8000-000000000051";

function servico({ fetch, mode = "leitor", pendentes = false, estado = {} }) {
  const guardadas = [];
  const agendamentos = [];
  const headersEnviados = [];
  const service = new ServicoLeiturasOperacionais({
    api: { fetch: async (url, options) => { headersEnviados.push(options.headers); return fetch(url, options); } },
    state: { loadingId: 51, operationalState: "CARREGANDO", scannerLinkMode: mode, ...estado },
    jsonHeaders: () => ({ "Content-Type": "application/json", "X-CSRF-Token": "t" }),
    jsonResponse: async (response) => {
      if (response.status >= 400) throw new ErroApi("falhou", { status: response.status });
      return response.json();
    },
    loadActiveLoading: async () => {},
    createEventId: () => ID,
    guardarOperacaoOffline: async (operation) => { guardadas.push(operation); return 77; },
    agendarEnvioPendencias: () => agendamentos.push(Date.now()),
    temLeiturasNaFila: async () => pendentes,
  });
  return { service, guardadas, agendamentos, headersEnviados };
}

const resposta = (status, body = {}, headers = {}) => ({
  status,
  ok: status >= 200 && status < 300,
  headers: { get: (name) => headers[name] ?? null },
  clone() { return this; },
  json: async () => body,
});

test("modo leitor: o primeiro envio já leva o identificador idempotente", async () => {
  const { service, headersEnviados } = servico({ fetch: async () => resposta(201, { data: { id: 1, result: "VALIDO" } }) });
  const result = await service.registerScannerReading("7898250782141", Date.now());
  assert.equal(result.result, "VALIDO");
  assert.equal(headersEnviados[0]["X-Trace-Offline-ID"], ID);
});

test("modo leitor: falha de rede guarda a leitura na fila com o mesmo identificador", async () => {
  const capturadaEm = Date.now();
  const { service, guardadas, agendamentos } = servico({ fetch: async () => { throw new ErroApi("Sem conexão", { code: "API_NETWORK" }); } });
  const result = await service.registerScannerReading("ERROR", capturadaEm);
  assert.equal(result.queued, true);
  assert.equal(result.offline_event_id, ID);
  assert.equal(guardadas.length, 1);
  assert.equal(guardadas[0].eventId, ID);
  assert.equal(guardadas[0].url, "/api/leituras.php");
  assert.deepEqual(JSON.parse(guardadas[0].body), { carregamento_id: 51, barcode: "ERROR", scanner_received_at_epoch_ms: capturadaEm });
  assert.equal(agendamentos.length, 1, "o envio da fila é agendado logo");
});

test("modo leitor: 500 e 503 esgotado vão para a fila", async () => {
  for (const status of [500, 502, 504]) {
    const { service, guardadas } = servico({ fetch: async () => resposta(status, { error: "x" }) });
    assert.equal((await service.registerScannerReading("7898250782141")).queued, true, `HTTP ${status}`);
    assert.equal(guardadas.length, 1);
  }
  let tentativas = 0;
  const { service, guardadas } = servico({ fetch: async () => { tentativas++; return resposta(503, { retryable: true }); } });
  assert.equal((await service.registerScannerReading("7898250782141")).queued, true);
  assert.equal(tentativas, 3, "duas novas tentativas do deadlock e depois a fila");
  assert.equal(guardadas[0].eventId, ID);
});

test("modo leitor: 429 esgotado vai para a fila", async (t) => {
  t.mock.timers.enable({ apis: ["setTimeout"] });
  let tentativas = 0;
  const { service, guardadas } = servico({ fetch: async () => { tentativas++; return resposta(429); } });
  let resultado = null;
  const envio = service.registerScannerReading("7898250782141").then((r) => { resultado = r; });
  for (let i = 0; i < 200 && resultado === null; i++) {
    await new Promise((resolve) => setImmediate(resolve));
    t.mock.timers.tick(2000);
  }
  await envio;
  assert.equal(tentativas, 21);
  assert.equal(resultado.queued, true);
  assert.equal(guardadas.length, 1);
});

test("modo leitor: com leitura ainda na fila, a próxima vai atrás dela (ordem das sacas)", async () => {
  let chamadas = 0;
  const { service, guardadas } = servico({ pendentes: true, fetch: async () => { chamadas++; return resposta(201, { data: { id: 1 } }); } });
  const result = await service.registerScannerReading("7898250782141");
  assert.equal(result.queued, true);
  assert.equal(chamadas, 0);
  assert.equal(guardadas[0].eventId, ID);
});

test("outros modos: falha de rede continua como antes (sem fila)", async () => {
  for (const mode of ["sequencial", "leitura_antes_do_pulso", "janela", null]) {
    const { service, guardadas } = servico({ mode, pendentes: true, fetch: async () => { throw new ErroApi("Sem conexão"); } });
    await assert.rejects(service.registerScannerReading("7898250782141"), /Sem conexão/);
    assert.equal(guardadas.length, 0, `modo ${mode}`);
  }
  const { service, guardadas } = servico({ mode: "sequencial", fetch: async () => resposta(500, { error: "x" }) });
  await assert.rejects(service.registerScannerReading("7898250782141"));
  assert.equal(guardadas.length, 0);
});

test("fila offline: reenvia a leitura com o mesmo identificador e guarda mais de 20 leituras", async (t) => {
  const buffer = new OfflineOperationBuffer({ logger: { aviso() {} } });
  buffer.setOwner({ company_id: 3, id: 9 });
  const changes = [];
  const sync = new ServicoSincronizacao({ api: { fetch() {} }, offlineBuffer: buffer, createEventId: () => "x", onOfflineQueueChanged: (n) => changes.push(n) });
  for (let i = 0; i < MAX_OFFLINE_OPERATIONS_PER_OWNER + 5; i++) {
    await sync.guardarOperacaoOffline({ url: "/api/leituras.php", body: JSON.stringify({ i }), eventId: `c0ffee00-0000-4000-8000-${String(i).padStart(12, "0")}` });
  }
  assert.equal((await buffer.all()).length, MAX_OFFLINE_OPERATIONS_PER_OWNER + 5, "uma queda longa junta mais de 20 sacas");
  assert.equal(await sync.temLeiturasNaFila(), true);
  await assert.rejects(sync.guardarOperacaoOffline({ url: "/api/retornos.php", body: "{}" }), /fila offline atingiu 20/,
    "as demais operações mantêm o limite de 20");

  const enviados = [];
  let status = 401;
  t.mock.method(globalThis, "fetch", async (url, options) => {
    enviados.push(options.headers["X-Trace-Offline-Id"]);
    return new Response(JSON.stringify({ data: { id: 1 } }), { status });
  });
  let fila = await sync.enviarPendencias({ "X-CSRF-Token": "t" });
  assert.equal(fila.sent, 0);
  assert.equal(fila.pending, MAX_OFFLINE_OPERATIONS_PER_OWNER + 5, "sessão vencida (401) não descarta nem marca erro");
  assert.equal((await buffer.pending()).length, MAX_OFFLINE_OPERATIONS_PER_OWNER + 5);
  status = 201;
  fila = await sync.enviarPendencias({ "X-CSRF-Token": "t" });
  assert.equal(fila.sent, MAX_OFFLINE_OPERATIONS_PER_OWNER + 5);
  assert.equal(fila.pending, 0);
  assert.equal(enviados[1], "c0ffee00-0000-4000-8000-000000000000", "o reenvio usa o identificador do primeiro envio");
  assert.equal(enviados.at(-1), "c0ffee00-0000-4000-8000-000000000024");
  assert.equal(await sync.temLeiturasNaFila(), false);
  assert.equal(changes.at(-1), 0);
});

// Executa o receptor HID real da tela com a API simulada.
async function instalarLeitorHid(registerScannerReading) {
  const handlers = new Map();
  const state = { loadingId: 51, operationalState: "PAUSADO", stopReason: "COTA_ROMANEIO_ATINGIDA", scannerUnmatchedCount: 0 };
  const notificacoes = [];
  const scans = [];
  const document = {
    body: { dataset: {} },
    visibilityState: "visible",
    querySelector: (selector) => (selector === ".work-operation-screen" ? {} : null),
    addEventListener: (event, handler) => handlers.set(event, handler),
  };
  const install = application.slice(
    application.indexOf("function installScannerHidReceiver()"),
    application.indexOf("function installInteractionGuards()"),
  );
  new Function(
    "store", "document", "window", "currentPage", "createHidScannerCapture", "isScannerNoReadMarker", "logFrontend",
    "notificar", "renderScreen", "refreshWorkLiveView", "aguardandoPassagemM2052",
    `${install}\ninstallScannerHidReceiver();`,
  )(
    { state, registerScannerReading, registrarLeituraSemPassagem: async () => { throw new Error("não deve duplicar"); } },
    document,
    { addEventListener() {} },
    "work",
    (options) => createHidScannerCapture({ ...options, onBarcode: (...args) => { scans.push(options.onBarcode(...args)); } }),
    isScannerNoReadMarker,
    { info() {}, aviso() {}, erro(error) { throw error; } },
    (mensagem, tipo) => notificacoes.push([tipo, mensagem]),
    () => {},
    () => {},
    aguardandoPassagemM2052,
  );
  const ler = async (codigo) => {
    for (const digito of codigo) handlers.get("keydown")({ key: digito });
    handlers.get("keydown")({ key: "Enter" });
    await Promise.all(scans);
  };
  return { state, notificacoes, ler };
}

test("tela: saca 51 com a carga PAUSADO (meta pedida, esteira andando) aparece como excesso", async () => {
  const leitor = await instalarLeitorHid(async () => ({
    id: 51, result: "VALIDO", excesso: true, reader_counts: true,
    operator_alert: "Saca além da quantidade prevista: registrada como excesso e não contada. Retire a saca do caminhão e confirme a parada.",
  }));
  await leitor.ler("7898250782141");
  assert.equal(leitor.state.latestScannerReading.result, "EXCESSO");
  assert.equal(leitor.state.latestScannerReading.value, "Excesso, não contada: 7898250782141");
  assert.deepEqual(leitor.notificacoes, [["erro", "Saca além da quantidade prevista: registrada como excesso e não contada. Retire a saca do caminhão e confirme a parada."]]);
});

test("tela: leitura guardada na fila mostra o código e avisa uma vez", async () => {
  const leitor = await instalarLeitorHid(async (barcode) => ({ queued: true, offline_event_id: ID, barcode }));
  await leitor.ler("7898250782141");
  await leitor.ler("ERROR");
  assert.equal(leitor.state.latestScannerReading.result, "GUARDADA");
  assert.equal(leitor.state.latestScannerReading.value, "Falha na leitura (sem código)");
  assert.deepEqual(leitor.notificacoes, [["aviso", "Sem resposta do servidor: a leitura foi guardada neste PC e será enviada automaticamente."]]);
});

test("tela: captura na pausa confirmada fica registrada pelo servidor (sem segundo registro)", async () => {
  const leitor = await instalarLeitorHid(async () => ({ id: 4, result: "ESTEIRA_PARADA", sem_passagem: true, motivo: "ESTEIRA_PARADA" }));
  await leitor.ler("7898250782141");
  assert.equal(leitor.state.latestScannerReading.result, "DESCARTADA");
  assert.equal(leitor.state.scannerUnmatchedCount, 0);
  assert.deepEqual(leitor.notificacoes, []);
});

test("keyence-worker (TCP): no modo leitor envia na hora, sem esperar nem reservar pulso M2052", async () => {
  const { scanTargetFor } = await import("../integracoes/keyence-worker/keyence-core.mjs");
  const reservadas = new Set([101]);
  assert.deepEqual(scanTargetFor({ id: 51, sensorEventIds: [], readerCounts: true }, reservadas), { ready: true, sensorEventId: null },
    "primeira saca, sem pulso anterior: vai mesmo assim");
  assert.deepEqual(scanTargetFor({ id: 51, sensorEventIds: [101], readerCounts: true }, reservadas), { ready: true, sensorEventId: null },
    "pulso reservado por outra leitura não segura esta");
  // Outros modos: igual a antes, espera a próxima passagem livre.
  assert.deepEqual(scanTargetFor({ id: 51, sensorEventIds: [101, 102] }, reservadas), { ready: true, sensorEventId: 102 });
  assert.deepEqual(scanTargetFor({ id: 51, sensorEventIds: [101] }, reservadas), { ready: false, sensorEventId: null });
  assert.deepEqual(scanTargetFor(null, reservadas), { ready: false, sensorEventId: null });
  const worker = await readFile(new URL("../integracoes/keyence-worker/keyence-worker.mjs", import.meta.url), "utf8");
  assert.match(worker, /readerCounts: data\.reader_counts === true,/);
  assert.match(worker, /if \(activeLoading\?\.readerCounts === true\) \{\s*loading = activeLoading;/,
    "sem resposta do Trace a leitura vai para a fila em disco em vez de failed-scans");
});
