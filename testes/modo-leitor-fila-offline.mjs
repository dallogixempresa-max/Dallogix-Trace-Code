import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

import { aguardandoPassagemM2052 } from "../interface/js/funcoes/leituras-sem-passagem.js";
import { ErroApi } from "../interface/js/api/ClienteApi.js";
import { createHidScannerCapture, isScannerNoReadMarker } from "../interface/js/controladores/captura-leitor-hid.js";
import { ServicoLeiturasOperacionais } from "../interface/js/servicos/ServicoLeiturasOperacionais.js";
import { ServicoSincronizacao } from "../interface/js/servicos/ServicoSincronizacao.js";
import { LIMITE_FALHAS_SERVIDOR_LEITURA, MAX_OFFLINE_OPERATIONS_PER_OWNER, OfflineOperationBuffer } from "../interface/js/classes/OfflineOperationBuffer.js";
import { ArmazenamentoTrace } from "../interface/js/classes/ArmazenamentoTrace.js";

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

test("modo leitor: com leitura ainda na fila, a próxima vai atrás dela (ordem das sacas) e a fila é enviada na hora", async () => {
  let chamadas = 0;
  const agendamentos = [];
  const { service, guardadas } = servico({ pendentes: true, fetch: async () => { chamadas++; return resposta(201, { data: { id: 1 } }); } });
  service.agendarEnvioPendencias = (opcoes) => agendamentos.push(opcoes);
  const result = await service.registerScannerReading("7898250782141");
  assert.equal(result.queued, true);
  assert.equal(chamadas, 0);
  assert.equal(guardadas[0].eventId, ID);
  assert.deepEqual(agendamentos, [{ imediato: true }], "a leitura atrás de outras não espera o ciclo de reenvio");
});

test("modo leitor: sessão vencida (401) ou CSRF inválido (419) no primeiro envio guarda a leitura na fila", async () => {
  for (const status of [401, 419]) {
    const { service, guardadas } = servico({ fetch: async () => resposta(status, { error: "Sessão expirada" }) });
    const result = await service.registerScannerReading("ERROR", 1_800_000_000_000);
    assert.equal(result.queued, true, `HTTP ${status}`);
    assert.equal(guardadas.length, 1);
    assert.equal(guardadas[0].eventId, ID);
  }
  const { service, guardadas } = servico({ mode: "sequencial", fetch: async () => resposta(401, { error: "Sessão expirada" }) });
  await assert.rejects(service.registerScannerReading("7898250782141"));
  assert.equal(guardadas.length, 0, "outros modos: como antes");
});

test("modo leitor: estado ou carga da tela mudou depois da captura, a leitura vai para a carga capturada", async () => {
  const corpos = [];
  for (const estado of [{ operationalState: "EMERGENCIA" }, { operationalState: "FINALIZADO" }, { loadingId: 52 }, { loadingId: null, operationalState: "AGUARDANDO" }]) {
    const { service } = servico({ estado, fetch: async (url, options) => { corpos.push(JSON.parse(options.body)); return resposta(201, { data: { id: 9, result: "ESTEIRA_PARADA", sem_passagem: true } }); } });
    const result = await service.registerScannerReading("7898250782141", 1_800_000_000_000, 51);
    assert.equal(result.sem_passagem, true, JSON.stringify(estado));
  }
  assert.deepEqual(corpos.map((corpo) => corpo.carregamento_id), [51, 51, 51, 51], "o servidor decide pela hora da captura");
  // Carga trocada durante as novas tentativas (503 de lock): continua na carga capturada.
  let tentativas = 0;
  const { service } = servico({ fetch: async () => {
    tentativas++;
    if (tentativas === 1) { service.state.loadingId = 52; return resposta(503, { retryable: true }); }
    return resposta(201, { data: { id: 10, result: "VALIDO" } });
  } });
  assert.equal((await service.registerScannerReading("7898250782141", Date.now(), 51)).result, "VALIDO");
  // Outros modos: igual a antes.
  const outro = servico({ mode: "sequencial", estado: { operationalState: "EMERGENCIA" }, fetch: async () => resposta(201, {}) });
  await assert.rejects(outro.service.registerScannerReading("7898250782141", Date.now(), 51), /Não há carregamento ativo/);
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

const LEITURA = (n) => `c0ffee00-0000-4000-8000-${String(n).padStart(12, "0")}`;
async function filaComLeituras(quantas) {
  const buffer = new OfflineOperationBuffer({ logger: { aviso() {} } });
  buffer.setOwner({ company_id: 3, id: 9 });
  for (let i = 1; i <= quantas; i++) {
    await buffer.enqueue({ url: "/api/leituras.php", method: "POST", body: JSON.stringify({ i }), eventId: LEITURA(i) });
  }
  return buffer;
}

test("fila offline: leitura guardada durante o envio vai no mesmo envio, em ordem", async (t) => {
  const buffer = await filaComLeituras(2);
  const enviados = [];
  t.mock.method(globalThis, "fetch", async (url, options) => {
    enviados.push(options.headers["X-Trace-Offline-Id"]);
    // A saca 3 é lida enquanto a 1 está sendo enviada.
    if (enviados.length === 1) {
      await buffer.enqueue({ url: "/api/leituras.php", method: "POST", body: "{}", eventId: LEITURA(3) });
    }
    // A saca 4 chega com o envio em andamento: o pedido de envio não se perde.
    if (enviados.length === 3) {
      await buffer.enqueue({ url: "/api/leituras.php", method: "POST", body: "{}", eventId: LEITURA(4) });
      assert.equal((await buffer.flush()).sent, 0, "já há um envio em andamento");
    }
    return new Response("{}", { status: 201 });
  });
  const fila = await buffer.flush();
  assert.deepEqual(enviados, [LEITURA(1), LEITURA(2), LEITURA(3), LEITURA(4)]);
  assert.deepEqual(fila, { sent: 4, pending: 0 });
});

test("fila offline: uma leitura com 5xx repetido não trava as seguintes (a contagem e a meta seguem)", async (t) => {
  const buffer = await filaComLeituras(3);
  const enviados = [];
  t.mock.method(globalThis, "fetch", async (url, options) => {
    const id = options.headers["X-Trace-Offline-Id"];
    enviados.push(id);
    return new Response("{}", { status: id === LEITURA(1) ? 500 : 201 });
  });
  for (let envio = 1; envio < LIMITE_FALHAS_SERVIDOR_LEITURA; envio++) {
    const fila = await buffer.flush();
    assert.deepEqual(fila, { sent: 0, pending: 3 }, `falha ${envio}: ainda espera a primeira (ordem)`);
  }
  const fila = await buffer.flush();
  assert.deepEqual(fila, { sent: 2, pending: 1 }, "depois do limite as seguintes passam");
  assert.deepEqual(enviados.slice(-3), [LEITURA(1), LEITURA(2), LEITURA(3)]);
  const restante = await buffer.pending();
  assert.equal(restante.length, 1, "a leitura com falha continua pendente (não vira ERRO)");
  assert.equal(restante[0].eventId, LEITURA(1));
  globalThis.fetch.mock.mockImplementation(async () => new Response("{}", { status: 201 }));
  assert.deepEqual(await buffer.flush(), { sent: 1, pending: 0 }, "e é enviada quando o servidor voltar");
});

test("fila offline: retornos (não leitura) com 5xx continuam parando o envio como antes", async (t) => {
  const buffer = new OfflineOperationBuffer({ logger: { aviso() {} } });
  buffer.setOwner({ company_id: 3, id: 9 });
  await buffer.enqueue({ url: "/api/retornos.php", method: "POST", body: "{}", eventId: LEITURA(1) });
  await buffer.enqueue({ url: "/api/leituras.php", method: "POST", body: "{}", eventId: LEITURA(2) });
  t.mock.method(globalThis, "fetch", async () => new Response("{}", { status: 500 }));
  for (let envio = 0; envio < LIMITE_FALHAS_SERVIDOR_LEITURA + 1; envio++) {
    assert.deepEqual(await buffer.flush(), { sent: 0, pending: 2 });
  }
  assert.equal(globalThis.fetch.mock.callCount(), LIMITE_FALHAS_SERVIDOR_LEITURA + 1);
});

test("reenvio da fila: intervalo curto enquanto há leitura do leitor, sem parar em 16 s; leitura nova envia na hora", async (t) => {
  t.mock.timers.enable({ apis: ["setTimeout"] });
  const envios = [];
  let resultado = { sent: 0, pending: 3 };
  let leiturasPendentes = true;
  const loja = {
    envioFilaOfflineTimer: null,
    flushOfflineOperations: async () => { envios.push(relogio); return resultado; },
    sincronizacao: { temLeiturasNaFila: async () => leiturasPendentes },
  };
  loja.agendarEnvioFilaOffline = ArmazenamentoTrace.prototype.agendarEnvioFilaOffline.bind(loja);
  loja.enviarFilaOfflineAgora = ArmazenamentoTrace.prototype.enviarFilaOfflineAgora.bind(loja);
  let relogio = 0;
  const avancar = async (ms) => {
    for (let passo = 0; passo < ms; passo += 100) {
      relogio += 100;
      t.mock.timers.tick(100);
      for (let i = 0; i < 10; i++) await new Promise((resolve) => setImmediate(resolve));
    }
  };
  loja.agendarEnvioFilaOffline();
  await avancar(500);
  assert.deepEqual(envios, [500], "primeira tentativa em 500 ms (antes 2 s)");
  await avancar(1000 + 2000 + 4000 + 8000 + 8000 + 8000);
  assert.deepEqual(envios, [500, 1500, 3500, 7500, 15500, 23500, 31500], "sem resposta dobra até 8 s e continua tentando");
  resultado = { sent: 2, pending: 1 };
  await avancar(8000);
  await avancar(500);
  assert.deepEqual(envios.slice(-2), [39500, 40000], "envio que andou volta ao intervalo curto");
  // Leitura nova atrás de outras: envia já, sem esperar o timer em curso.
  resultado = { sent: 0, pending: 3 };
  await avancar(100);
  const antes = envios.length;
  loja.enviarFilaOfflineAgora();
  await avancar(100);
  assert.equal(envios.length, antes + 1);
  assert.equal(envios.at(-1) - envios.at(-2) < 500, true, "não esperou o intervalo agendado");
  // Fila vazia (ou só recusadas): para.
  resultado = { sent: 1, pending: 0 };
  await avancar(10_000);
  const total = envios.length;
  await avancar(20_000);
  assert.equal(envios.length, total, "sem leitura pendente não agenda mais");
  leiturasPendentes = false;
  resultado = { sent: 0, pending: 1 };
  loja.agendarEnvioFilaOffline();
  await avancar(20_000);
  assert.equal(envios.length, total + 1, "pendência que não é leitura do leitor (recusada) não mantém o reenvio");
});

// Tela real (receptor HID + ida ao login) com a API simulada, no modo leitor.
function instalarTelaLeitor({ registerScannerReading, registrarLeituraSemPassagem = async () => ({}) }) {
  const handlers = new Map();
  const state = { loadingId: 51, operationalState: "CARREGANDO", stopReason: null, scannerUnmatchedCount: 0, scannerLinkMode: "leitor" };
  const notificacoes = [];
  const scans = [];
  const redirecionamentos = [];
  const document = {
    body: { dataset: {} },
    visibilityState: "visible",
    querySelector: (selector) => (selector === ".work-operation-screen" ? {} : null),
    addEventListener: (event, handler) => handlers.set(event, handler),
  };
  const sessao = application.slice(application.indexOf("let sessionRedirectStarted = false;"), application.indexOf("const servicoOperacao"));
  const install = application.slice(
    application.indexOf("function installScannerHidReceiver()"),
    application.indexOf("function installInteractionGuards()"),
  );
  let opcoesApi = null;
  class ClienteApi { constructor(opcoes) { opcoesApi = opcoes; } }
  new Function(
    "store", "document", "window", "currentPage", "createHidScannerCapture", "isScannerNoReadMarker", "logFrontend",
    "notificar", "renderScreen", "refreshWorkLiveView", "aguardandoPassagemM2052", "ClienteApi", "sessionStorage", "pagePath",
    `${sessao}\n${install}\ninstallScannerHidReceiver();`,
  )(
    { state, registerScannerReading, registrarLeituraSemPassagem },
    document,
    { addEventListener() {}, location: { replace: (url) => redirecionamentos.push(url) } },
    "work",
    (options) => createHidScannerCapture({ ...options, onBarcode: (...args) => { scans.push(options.onBarcode(...args)); } }),
    isScannerNoReadMarker,
    { info() {}, aviso() {}, erro(error) { throw error; } },
    (mensagem, tipo) => notificacoes.push([tipo, mensagem]),
    () => {},
    () => {},
    aguardandoPassagemM2052,
    ClienteApi,
    { setItem() {} },
    (page) => `/${page}`,
  );
  const digitar = (codigo) => {
    for (const digito of codigo) handlers.get("keydown")({ key: digito });
    handlers.get("keydown")({ key: "Enter" });
  };
  return { state, document, notificacoes, scans, redirecionamentos, digitar, sessaoVencida: () => opcoesApi.onUnauthorized() };
}

test("tela (modo leitor): captura na fila da tela segue para a carga capturada mesmo com a aba oculta ou a carga trocada", async () => {
  const enviadas = [];
  let liberarPrimeira;
  const primeira = new Promise((resolve) => { liberarPrimeira = resolve; });
  const tela = instalarTelaLeitor({
    registerScannerReading: async (barcode, capturedAt, loadingId) => {
      enviadas.push([barcode, loadingId]);
      if (enviadas.length === 1) await primeira; // rede lenta segura a fila da tela
      return { id: enviadas.length, result: "VALIDO" };
    },
  });
  tela.digitar("7898250782141");
  tela.digitar("ERROR");
  tela.digitar("7898250782479");
  // Enquanto a primeira espera, a aba fica oculta e a carga da tela troca.
  tela.document.visibilityState = "hidden";
  tela.state.loadingId = 52;
  tela.state.operationalState = "EMERGENCIA";
  liberarPrimeira();
  await Promise.all(tela.scans);
  assert.deepEqual(enviadas, [["7898250782141", 51], ["ERROR", 51], ["7898250782479", 51]], "nenhuma saca capturada some");
});

test("tela (modo leitor): leitura recusada pelo servidor fica em leituras sem passagem; reenvio duplicado (409) não", async () => {
  const semPassagem = [];
  let status = 404;
  const tela = instalarTelaLeitor({
    registerScannerReading: async () => { throw new ErroApi("Carregamento não encontrado para esta empresa.", { status }); },
    registrarLeituraSemPassagem: async (...args) => { semPassagem.push(args); return {}; },
  });
  tela.digitar("ERROR");
  await Promise.all(tela.scans);
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(semPassagem.length, 1, "o ERROR recusado (antes só no log) fica registrado");
  assert.equal(semPassagem[0][0], 51);
  assert.equal(semPassagem[0][1], "ERROR");
  assert.equal(semPassagem[0][3], "DESCARTADA_TELA");
  assert.deepEqual(semPassagem[0][4], { noRead: true });
  status = 409;
  tela.digitar("7898250782141");
  await Promise.all(tela.scans);
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(semPassagem.length, 1, "409 do modo leitor é leitura já registrada");
});

test("tela (modo leitor): sessão vencida espera as leituras em processamento irem para a fila antes do login", async () => {
  const pendentes = [];
  const tela = instalarTelaLeitor({
    registerScannerReading: (barcode) => new Promise((resolve) => pendentes.push(() => resolve({ queued: true, barcode }))),
  });
  tela.digitar("7898250782141");
  tela.digitar("ERROR");
  await new Promise((resolve) => setImmediate(resolve));
  tela.sessaoVencida();
  assert.deepEqual(tela.redirecionamentos, [], "ainda há leitura só na memória da tela");
  pendentes.shift()();
  await new Promise((resolve) => setImmediate(resolve));
  await new Promise((resolve) => setImmediate(resolve));
  assert.deepEqual(tela.redirecionamentos, []);
  pendentes.shift()();
  await Promise.all(tela.scans);
  await new Promise((resolve) => setImmediate(resolve));
  assert.deepEqual(tela.redirecionamentos, ["/login"], "todas guardadas: agora vai ao login");
  tela.sessaoVencida();
  assert.deepEqual(tela.redirecionamentos, ["/login"], "uma vez só");
});
