import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";
import { ServicoLeiturasOperacionais } from "../interface/js/servicos/ServicoLeiturasOperacionais.js";
import { createHidScannerCapture, isScannerNoReadMarker } from "../interface/js/controladores/captura-leitor-hid.js";
import { aguardandoPassagemM2052 } from "../interface/js/funcoes/leituras-sem-passagem.js";

const operation = await readFile(new URL("../interface/telas/operacao/operacao.js", import.meta.url), "utf8");
const liveView = await readFile(new URL("../interface/js/controladores/estado-visualizacao.js", import.meta.url), "utf8");
const operationalForms = await readFile(new URL("../interface/js/controladores/formularios-operacionais.js", import.meta.url), "utf8");
const activeLoading = await readFile(new URL("../interface/js/servicos/ServicoCarregamentoAtivo.js", import.meta.url), "utf8");
const monitoringRepository = await readFile(new URL("../servidor/src/Persistencia/RepositorioMonitoramento.php", import.meta.url), "utf8");
const application = await readFile(new URL("../interface/js/aplicacao.js", import.meta.url), "utf8");
const keyenceWorkerApi = await readFile(new URL("../servidor/api/keyence_worker.php", import.meta.url), "utf8");
const equipmentGatewayApi = await readFile(new URL("../servidor/api/dalas/equipamentos_gateway.php", import.meta.url), "utf8");
const sensorEventsApi = await readFile(new URL("../servidor/api/operacoes/sensor_eventos.php", import.meta.url), "utf8")
  // A meta foi para meta_carregamento.php (usada pelo pulso e pela leitura).
  + await readFile(new URL("../servidor/api/operacoes/meta_carregamento.php", import.meta.url), "utf8");
const readingsEndpoint = await readFile(new URL("../servidor/api/operacoes/leituras.php", import.meta.url), "utf8");
const sensorQueueRepository = await readFile(new URL("../servidor/src/Persistencia/RepositorioFilaSensor.php", import.meta.url), "utf8");
const finishLoadingApi = await readFile(new URL("../servidor/api/operacoes/encerrar_carregamento.php", import.meta.url), "utf8");
const loadingSummaryApi = await readFile(new URL("../servidor/api/operacoes/resumo_carregamento.php", import.meta.url), "utf8");
const installationHeartbeatDetails = await readFile(new URL("../servidor/src/Aplicacao/DetalhesHeartbeatInstalacao.php", import.meta.url), "utf8");
const remoteSyncService = await readFile(new URL("../servidor/src/Aplicacao/ServicoSincronizacaoRemota.php", import.meta.url), "utf8");
const observabilityService = await readFile(new URL("../interface/js/servicos/ServicoObservabilidade.js", import.meta.url), "utf8");
const operationalRealtime = await readFile(new URL("../interface/js/controladores/tempo-real.js", import.meta.url), "utf8");
const loadingFinishRules = await readFile(new URL("../interface/js/funcoes/regras-carregamento.js", import.meta.url), "utf8");
const machineCommandService = await readFile(new URL("../servidor/src/Aplicacao/ServicoComandoClp.php", import.meta.url), "utf8");
const clpFlow = JSON.parse(await readFile(new URL("../integracoes/node-red/trace-clp-bridge.flow.json", import.meta.url), "utf8"));
const desktopHost = await readFile(new URL("../desktop/DallogixTrace/Program.cs", import.meta.url), "utf8");
const operationalReadingService = await readFile(new URL("../interface/js/servicos/ServicoLeiturasOperacionais.js", import.meta.url), "utf8");

test("visor do leitor não cria campo editável nem caminho de envio manual", () => {
  assert.match(operation, /<output id="automatic-scanner-barcode"[^>]*data-live="scanner-value"/);
  assert.doesNotMatch(operation, /<input[^>]+id="automatic-scanner-barcode"/);
  assert.doesNotMatch(operation, /manual-operation-reading-form/);
  assert.doesNotMatch(operationalForms, /registrarLeituraDaOperacao|registerScannerReading/);
  assert.doesNotMatch(application, /focusOperationScanner|updateOperationScannerFocus/);
});

test("última leitura do serviço Keyence alimenta o visor em atualizações ao vivo", () => {
  assert.match(monitoringRepository, /ROW_NUMBER\(\) OVER\s*\(\s*PARTITION BY l\.carregamento_id\s*ORDER BY l\.read_at DESC, l\.id DESC/s);
  assert.match(monitoringRepository, /lr\.barcode AS last_scanner_barcode/);
  assert.match(monitoringRepository, /lr\.result AS last_scanner_result/);
  assert.match(activeLoading, /latestScannerReading = loading\.last_scanner_read_at/);
  assert.match(activeLoading, /Código válido não cadastrado: \$\{barcode/);
  assert.match(activeLoading, /Falha na leitura \(sem código\)/);
  assert.match(activeLoading, /Produto fora do romaneio: \$\{barcode/);
  assert.match(liveView, /leitorPodeConcluirPassagens = Boolean\(store\.state\.loadingId\)\s*&& \["CARREGANDO", "FINALIZANDO", "PAUSADO"\]\.includes\(operationalState\)/);
  assert.match(liveView, /values\["scanner-value"\] = leitorPodeConcluirPassagens/);
});

test("visor chama o dispositivo de leitor e início não exige comando de desligamento inexistente", () => {
  assert.match(operation, /Aguardando leitura…/);
  assert.match(operation, /recebido automaticamente do leitor/);
  assert.doesNotMatch(operation, /Keyence/i);
  assert.match(operation, /reversalCommand === "REVERSAO_ATIVAR"/);
  assert.match(machineCommandService, /if \(\$reversalCommand === "REVERSAO_ATIVAR"\)/);
  assert.doesNotMatch(machineCommandService, /\$reversalCommand !== "REVERSAO_DESATIVAR"/);
  const commandGate = clpFlow.find((node) => node.id === "command-safe-gate")?.func || "";
  assert.match(commandGate, /response\.reversal_command === 'REVERSAO_ATIVAR'/);
  assert.match(commandGate, /if \(command === 'REVERSAO_ATIVAR'\) simulated\.reversal_active = true;/);
});

test("leitor continua recebendo evento pendente durante finalização do carregamento", () => {
  assert.match(keyenceWorkerApi, /state IN \('CARREGANDO', 'FINALIZANDO', 'PAUSADO'\)/);
});

test("passagens em trânsito continuam vinculadas durante PAUSADO e falhas sem leitura são finalizadas", () => {
  assert.match(equipmentGatewayApi, /state IN \('CARREGANDO', 'FINALIZANDO', 'PAUSADO'\)/);
  assert.match(keyenceWorkerApi, /state IN \('CARREGANDO', 'FINALIZANDO', 'PAUSADO'\)/);
  assert.match(sensorEventsApi, /state IN \('CARREGANDO', 'FINALIZANDO', 'PAUSADO'\)/);
  assert.match(sensorEventsApi, /["']SEM_LEITURA["']/);
  assert.match(readingsEndpoint, /\$loading\["state"\] === "PAUSADO" && !\$sensorEventId/);
});

test("fila durável do M2052 é reprocessada após reinício e fechamento aguarda as confirmações", () => {
  const sensorResult = clpFlow.find((node) => node.id === "modbus-result");
  const enqueue = clpFlow.find((node) => node.id === "sensor-event-outbox-enqueue")?.func || "";
  const replay = clpFlow.find((node) => node.id === "sensor-event-outbox-replay")?.func || "";
  const retry = clpFlow.find((node) => node.id === "sensor-event-retry")?.func || "";
  const heartbeat = clpFlow.find((node) => node.id === "sensor-heartbeat-outbox")?.func || "";
  assert.equal(sensorResult?.wires?.[2]?.[0], "sensor-event-outbox-enqueue");
  assert.match(enqueue, /outbox\.enqueue\(event\)/);
  assert.match(replay, /outbox\.list\(\)/);
  assert.match(retry, /outbox\.acknowledge\(eventUuid\)/);
  assert.match(retry, /retryMessage\.headers = \{ 'X-Device-Token': String\(source\.traceToken \|\| ''\)/);
  assert.doesNotMatch(retry, /attempt >= 3/);
  assert.match(heartbeat, /sensor_event_outbox_pending = events\.length/);
  assert.match(heartbeat, /sensor_event_outbox_pending_by_loading = outbox\.countEventsByLoading\(events\)/);
  assert.doesNotMatch(finishLoadingApi, /\$pendingSensorEvents =/);
  assert.match(finishLoadingApi, /\$loadingDetectedQuantity < \$loadingPlannedQuantity/);
  assert.match(loadingSummaryApi, /leituras_pendentes_sensor/);
  assert.match(loadingSummaryApi, /RepositorioFilaSensor/);
  assert.match(observabilityService, /resumo_carregamento\.php\?carregamento_id=/);
  assert.match(operationalRealtime, /store\.loadSummaryMonitoring\(\)/);
  assert.match(loadingFinishRules, /detected < planned/);
  assert.match(loadingFinishRules, /pendingNonPauseCommand/);
});

test("heartbeat SENSOR preserva a fila agregada para liberar a finalização no Central", () => {
  const sensorBranch = installationHeartbeatDetails.match(/if \(\$deviceType === "SENSOR"\) \{([\s\S]*?)\n        \}/)?.[1] || "";
  assert.match(sensorBranch, /sensor_event_outbox_pending/);
  assert.match(sensorBranch, /FILTER_VALIDATE_INT/);
  assert.match(sensorBranch, /min_range[^\n]*0/);
  assert.match(sensorBranch, /sensor_event_outbox_pending_by_loading/);
  assert.match(sensorBranch, /count\(\$pendingByLoading\) <= 1000/);
  assert.match(sensorBranch, /\$normalized\["sensor_event_outbox_pending_by_loading"\] = \$normalizedMap/);
  assert.match(remoteSyncService, /SELECT id, remote_carregamento_id FROM carregamentos/);
  assert.match(remoteSyncService, /\$translated\[\$key\] = \(\$translated\[\$key\] \?\? 0\) \+ \$count/);
  assert.match(loadingSummaryApi, /ValidadorFilaSensor::pendentes/);
  assert.match(loadingSummaryApi, /ValidadorFilaSensor::pendentes\([\s\S]*\(int\) \$loadingId/);
});

test("a meta do romaneio solicita parada sem criar uma ocorrência de excesso", () => {
  assert.match(sensorEventsApi, /\$detectedBags >= \$plannedQuantity[\s\S]*?solicitarParadaAoAtingirMetaRomaneio/);
  assert.doesNotMatch(sensorEventsApi, /solicitarParadaPorExcesso|EXCESSO_DETECTADO|EXCESSO_EVIDENCIA_SOLICITADA/);
  assert.doesNotMatch(sensorEventsApi, /\$excessStop/);
});

test("AutoID HID entrega sequências de teclado ao Trace sem tornar o visor editável", () => {
  assert.doesNotMatch(desktopHost, /GetClipboardSequenceNumber|ForwardScannerClipboardUpdate|trace-scanner-clipboard/);
  assert.match(application, /createHidScannerCapture/);
  assert.match(application, /document\.addEventListener\("keydown", capture\.handleKeyDown, \{ capture: true \}\)/);
  assert.match(application, /store\.registerScannerReading\(barcode, capturedAtEpochMs, loadingId\)/);
  assert.match(application, /\["CARREGANDO", "FINALIZANDO", "PAUSADO"\]\.includes\(store\.state\.operationalState\)/);
  assert.match(operationalReadingService, /\["CARREGANDO", "FINALIZANDO", "PAUSADO"\]\.includes\(this\.state\.operationalState\)/);
  assert.match(operationalReadingService, /X-Trace-Offline-ID/);
  assert.match(operationalReadingService, /Leitura aguardando o evento de passagem do sensor M2052\./);
  assert.doesNotMatch(operation, /<input[^>]+id="automatic-scanner-barcode"/);
});

test("HID registra o código no Enter automático sem acionar um botão da tela", () => {
  let timestamp = 1000;
  const readings = [];
  const timers = new Map();
  let timerId = 0;
  const capture = createHidScannerCapture({
    isEnabled: () => true,
    now: () => timestamp,
    setTimer: (callback) => { const id = ++timerId; timers.set(id, callback); return id; },
    clearTimer: (id) => timers.delete(id),
    onBarcode: (barcode, capturedAtEpochMs) => readings.push({ barcode, capturedAtEpochMs }),
  });

  for (const character of "7898538751531") {
    timestamp += 5;
    const event = keyboardEvent(character);
    assert.equal(capture.handleKeyDown(event), true);
    assert.equal(event.defaultPrevented, true);
  }
  timestamp += 5;
  const enter = keyboardEvent("Enter");
  assert.equal(capture.handleKeyDown(enter), true);
  assert.equal(enter.defaultPrevented, true);
  assert.equal(enter.stopped, true);
  assert.deepEqual(readings, [{ barcode: "7898538751531", capturedAtEpochMs: 1005 }]);
  assert.equal(timers.size, 0);
});

test("HID recebe injeção Unicode do Windows sem duplicar teclas normais", () => {
  const readings = [];
  const capture = createHidScannerCapture({
    isEnabled: () => true,
    onBarcode: (barcode) => readings.push(barcode),
    setTimer: () => 1,
    clearTimer: () => {},
  });
  for (const character of "7898250782141") {
    assert.equal(capture.handleKeyDown(keyboardEvent("Unidentified")), false);
    assert.equal(capture.handleKeyPress(keyboardEvent(character)), true);
  }
  capture.handleKeyDown(keyboardEvent("Enter"));
  for (const character of "7898250782141") {
    capture.handleKeyDown(keyboardEvent(character));
    assert.equal(capture.handleKeyPress(keyboardEvent(character)), false);
  }
  capture.handleKeyDown(keyboardEvent("Enter"));
  assert.deepEqual(readings, ["7898250782141", "7898250782141"]);
});

test("HID Unicode respeita campos editáveis e desativação da captura", () => {
  let enabled = true;
  const readings = [];
  const capture = createHidScannerCapture({
    isEnabled: () => enabled,
    onBarcode: (value) => readings.push(value),
  });
  capture.handleKeyDown(keyboardEvent("Unidentified"));
  const editable = keyboardEvent("7", { target: { closest: () => ({}) } });
  assert.equal(capture.handleKeyPress(editable), false);
  assert.equal(editable.defaultPrevented, false);
  capture.handleKeyDown(keyboardEvent("Unidentified"));
  enabled = false;
  assert.equal(capture.handleKeyPress(keyboardEvent("7")), false);
  assert.deepEqual(readings, []);
});

test("HID envia automaticamente após silêncio quando o Wedge não acrescenta Enter", () => {
  let timestamp = 2000;
  const readings = [];
  const timers = new Map();
  let timerId = 0;
  const capture = createHidScannerCapture({
    isEnabled: () => true,
    now: () => timestamp,
    setTimer: (callback) => { const id = ++timerId; timers.set(id, callback); return id; },
    clearTimer: (id) => timers.delete(id),
    onBarcode: (barcode, capturedAtEpochMs) => readings.push({ barcode, capturedAtEpochMs }),
  });
  for (const character of "7898538751531") {
    timestamp += 5;
    capture.handleKeyDown(keyboardEvent(character));
  }

  const idleCallback = [...timers.values()].at(-1);
  idleCallback();
  assert.deepEqual(readings, [{ barcode: "7898538751531", capturedAtEpochMs: 2005 }]);
});

test("HID separa dois sacos consecutivos com o mesmo código de produto", () => {
  let timestamp = 3000;
  const readings = [];
  const capture = createHidScannerCapture({
    isEnabled: () => true,
    now: () => timestamp,
    setTimer: () => 1,
    clearTimer: () => {},
    onBarcode: (barcode, capturedAtEpochMs) => readings.push({ barcode, capturedAtEpochMs }),
  });
  for (let bag = 0; bag < 2; bag++) {
    for (const character of "7898538751531") {
      timestamp += 5;
      capture.handleKeyDown(keyboardEvent(character));
    }
    capture.handleKeyDown(keyboardEvent("Enter"));
    timestamp += 350;
  }
  assert.deepEqual(readings, [
    { barcode: "7898538751531", capturedAtEpochMs: 3005 },
    { barcode: "7898538751531", capturedAtEpochMs: 3420 },
  ]);
});

test("marcador ERROR do AutoID é tratado como falha, não como código de produto", () => {
  assert.equal(isScannerNoReadMarker("ERROR"), true);
  assert.equal(isScannerNoReadMarker("ERROR7898538751531"), true);
  assert.equal(isScannerNoReadMarker("7898538751531"), false);
  assert.equal(isScannerNoReadMarker("ERRORABC"), false);
  assert.match(application, /isScannerNoReadMarker\(barcode\)/);
  assert.match(application, /noRead \? "Falha na leitura \(sem código\)" : barcode/);
});

test("HID ignora teclas fora da operação e não captura campos editáveis", () => {
  let enabled = false;
  const readings = [];
  const capture = createHidScannerCapture({ isEnabled: () => enabled, onBarcode: (barcode) => readings.push(barcode) });
  const inactive = keyboardEvent("7");
  assert.equal(capture.handleKeyDown(inactive), false);
  assert.equal(inactive.defaultPrevented, false);

  enabled = true;
  const editable = keyboardEvent("7", { target: { closest: () => ({}) } });
  assert.equal(capture.handleKeyDown(editable), false);
  assert.equal(editable.defaultPrevented, false);
  assert.deepEqual(readings, []);
});

function keyboardEvent(key, { target = null } = {}) {
  return {
    key,
    target,
    ctrlKey: false,
    altKey: false,
    metaKey: false,
    defaultPrevented: false,
    stopped: false,
    preventDefault() { this.defaultPrevented = true; },
    stopImmediatePropagation() { this.stopped = true; },
  };
}

test("leitura automática aguarda o pulso M2052 e atualiza o carregamento", async () => {
  const requests = [];
  const refreshedLoadings = [];
  const successfulResponse = {
    status: 201,
    ok: true,
    json: async () => ({ data: { id: 41, result: "VALIDO" } }),
  };
  const service = new ServicoLeiturasOperacionais({
    api: {
      fetch: async (url, options) => {
        requests.push({ url, options });
        if (requests.length === 1) {
          return {
            status: 409,
            ok: false,
            clone: () => ({ json: async () => ({ error: "Leitura aguardando o evento de passagem do sensor M2052." }) }),
          };
        }
        return successfulResponse;
      },
    },
    state: { loadingId: 7, operationalState: "CARREGANDO" },
    jsonHeaders: () => ({ "Content-Type": "application/json", "X-CSRF-Token": "csrf" }),
    jsonResponse: async (response) => response.json(),
    loadActiveLoading: async (loadingId) => { refreshedLoadings.push(loadingId); },
    createEventId: () => "d4a00000-0000-4000-8000-000000000041",
  });

  const scannerReceivedAtEpochMs = 1793314343923;
  const result = await service.registerScannerReading("7898538751531", scannerReceivedAtEpochMs);

  assert.equal(result.id, 41);
  assert.equal(requests.length, 2);
  assert.equal(requests[0].url, "/api/leituras.php");
  assert.deepEqual(JSON.parse(requests[0].options.body), {
    carregamento_id: 7,
    barcode: "7898538751531",
    scanner_received_at_epoch_ms: scannerReceivedAtEpochMs,
  });
  assert.equal(requests[0].options.headers["X-Trace-Offline-ID"], "d4a00000-0000-4000-8000-000000000041");
  assert.equal(requests[1].options.headers["X-Trace-Offline-ID"], requests[0].options.headers["X-Trace-Offline-ID"]);
  assert.deepEqual(refreshedLoadings, [7]);
});

test("conflito temporário do banco repete a leitura com o mesmo identificador offline", async () => {
  const requests = [];
  const refreshedLoadings = [];
  const service = new ServicoLeiturasOperacionais({
    api: {
      fetch: async (url, options) => {
        requests.push({ url, options });
        if (requests.length === 1) {
          return {
            status: 503,
            ok: false,
            clone: () => ({ json: async () => ({ retryable: true }) }),
          };
        }
        return { status: 201, ok: true, json: async () => ({ data: { id: 49, result: "VALIDO" } }) };
      },
    },
    state: { loadingId: 11, operationalState: "CARREGANDO" },
    jsonHeaders: () => ({ "Content-Type": "application/json", "X-CSRF-Token": "csrf" }),
    jsonResponse: async (response) => response.json(),
    loadActiveLoading: async (loadingId) => { refreshedLoadings.push(loadingId); },
    createEventId: () => "d4a00000-0000-4000-8000-000000000049",
  });

  const result = await service.registerScannerReading("7898538751531", 1793387000000);

  assert.equal(result.id, 49);
  assert.equal(requests.length, 2);
  assert.equal(requests[0].options.headers["X-Trace-Offline-ID"], "d4a00000-0000-4000-8000-000000000049");
  assert.equal(requests[1].options.headers["X-Trace-Offline-ID"], requests[0].options.headers["X-Trace-Offline-ID"]);
  assert.equal(requests[1].options.body, requests[0].options.body);
  assert.deepEqual(refreshedLoadings, [11]);
});

test("deadlock ainda é repetido quando a janela de associação já venceu", async (t) => {
  const requests = [];
  const originalNow = Date.now;
  let currentTime = 100000;
  t.after(() => { Date.now = originalNow; });
  Date.now = () => currentTime;

  const service = new ServicoLeiturasOperacionais({
    api: {
      fetch: async (url, options) => {
        requests.push({ url, options });
        if (requests.length === 1) {
          currentTime += 3100;
          return {
            status: 503,
            ok: false,
            clone: () => ({ json: async () => ({ retryable: true }) }),
          };
        }
        return { status: 201, ok: true, json: async () => ({ data: { id: 51, result: "VALIDO" } }) };
      },
    },
    state: { loadingId: 11, operationalState: "CARREGANDO" },
    jsonHeaders: () => ({ "Content-Type": "application/json", "X-CSRF-Token": "csrf" }),
    jsonResponse: async (response) => response.json(),
    loadActiveLoading: async () => {},
    createEventId: () => "d4a00000-0000-4000-8000-000000000051",
  });

  const result = await service.registerScannerReading("7898538751531", 1793387000000);

  assert.equal(result.id, 51);
  assert.equal(requests.length, 2);
  assert.equal(requests[1].options.headers["X-Trace-Offline-ID"], requests[0].options.headers["X-Trace-Offline-ID"]);
  assert.equal(requests[1].options.body, requests[0].options.body);
});

test("segundo saco repete o conflito sem reutilizar a identidade do primeiro", async () => {
  const requests = [];
  let nextId = 48;
  const service = new ServicoLeiturasOperacionais({
    api: {
      fetch: async (_url, options) => {
        requests.push(options);
        if (requests.length === 2) {
          return { status: 503, clone: () => ({ json: async () => ({ retryable: true }) }) };
        }
        return { status: 201, json: async () => ({ data: { id: requests.length === 1 ? 1 : 2, result: "VALIDO" } }) };
      },
    },
    state: { loadingId: 11, operationalState: "CARREGANDO" },
    jsonHeaders: () => ({ "Content-Type": "application/json" }),
    jsonResponse: async (response) => response.json(),
    loadActiveLoading: async () => {},
    createEventId: () => `d4a00000-0000-4000-8000-${String(++nextId).padStart(12, "0")}`,
  });

  assert.equal((await service.registerScannerReading("7898538751531", 1793387000000)).id, 1);
  assert.equal((await service.registerScannerReading("7898538751531", 1793387000500)).id, 2);
  assert.equal(requests.length, 3);
  assert.notEqual(requests[0].headers["X-Trace-Offline-ID"], requests[1].headers["X-Trace-Offline-ID"]);
  assert.equal(requests[1].headers["X-Trace-Offline-ID"], requests[2].headers["X-Trace-Offline-ID"]);
  assert.equal(requests[1].body, requests[2].body);
});

test("leitura para após duas novas tentativas de conflito temporário", async () => {
  const requests = [];
  const service = new ServicoLeiturasOperacionais({
    api: {
      fetch: async (url, options) => {
        requests.push({ url, options });
        return {
          status: 503,
          ok: false,
          clone: () => ({ json: async () => ({ retryable: true }) }),
        };
      },
    },
    state: { loadingId: 11, operationalState: "CARREGANDO" },
    jsonHeaders: () => ({ "Content-Type": "application/json", "X-CSRF-Token": "csrf" }),
    jsonResponse: async () => { throw new Error("Conflito temporário não resolvido."); },
    loadActiveLoading: async () => {},
    createEventId: () => "d4a00000-0000-4000-8000-000000000050",
  });

  await assert.rejects(service.registerScannerReading("7898538751531", 1793387000000), /Conflito temporário/);
  assert.equal(requests.length, 3);
  assert.equal(new Set(requests.map(({ options }) => options.headers["X-Trace-Offline-ID"])).size, 1);
  assert.equal(new Set(requests.map(({ options }) => options.body)).size, 1);
});

test("endpoint de leitura devolve conflito temporário repetível para deadlock e timeout de lock", () => {
  assert.match(readingsEndpoint, /\$exception->getCode\(\) !== "40001"/);
  assert.match(readingsEndpoint, /!in_array\(\$driverErrorCode, \[1205, 1213\], true\)/);
  assert.match(readingsEndpoint, /if \(\$pdo->inTransaction\(\)\) \{\s*\$pdo->rollBack\(\);/);
  assert.match(readingsEndpoint, /header\("Retry-After: 0"\)/);
  assert.match(readingsEndpoint, /"retryable"\s*=>\s*true/);
  assert.match(readingsEndpoint, /registrar_log_erro\(\$exception, "conflito_transitorio_leitura"\)/);
  assert.match(readingsEndpoint, /if \(\(string\) \(\$reading\["barcode"\] \?\? ""\) !== \$barcode\)/);
});

test("leitura já vinculada ao M2052 ainda é registrada após ACK de parada", async () => {
  const requests = [];
  const service = new ServicoLeiturasOperacionais({
    api: {
      fetch: async (url, options) => {
        requests.push({ url, options });
        return { status: 201, ok: true, json: async () => ({ data: { id: 42, result: "VALIDO" } }) };
      },
    },
    state: { loadingId: 7, operationalState: "PAUSADO" },
    jsonHeaders: () => ({ "Content-Type": "application/json", "X-CSRF-Token": "csrf" }),
    jsonResponse: async (response) => response.json(),
    loadActiveLoading: async () => {},
    createEventId: () => "d4a00000-0000-4000-8000-000000000042",
  });

  const result = await service.registerScannerReading("7898538751531", 1793314343924);
  assert.equal(result.id, 42);
  assert.equal(requests.length, 1);
});


test("HID preserva a carga da primeira tecla durante a captura e na espera da fila", async () => {
  const handlers = new Map();
  const submitted = [];
  const state = { loadingId: 41, operationalState: "CARREGANDO" };
  let releaseFirst;
  const blocked = new Promise(resolve => { releaseFirst = resolve; });
  const store = { state, registerScannerReading: async barcode => {
    submitted.push([barcode, state.loadingId]);
    if (submitted.length === 1) await blocked;
  } };
  const document = {
    body: { dataset: {} }, visibilityState: "visible",
    querySelector: selector => selector === ".work-operation-screen" ? {} : null,
    addEventListener: (event, handler) => handlers.set(event, handler),
  };
  const scans = [];
  const install = application.slice(application.indexOf("function installScannerHidReceiver()"), application.indexOf("function installInteractionGuards()"));
  new Function("store", "document", "window", "currentPage", "createHidScannerCapture", "isScannerNoReadMarker", "logFrontend",
    "aguardandoPassagemM2052",
    install + "\ninstallScannerHidReceiver();")(store, document, { addEventListener() {} }, "work", options => createHidScannerCapture({
      ...options, onBarcode: (...args) => { scans.push(options.onBarcode(...args)); },
    }), isScannerNoReadMarker, { aviso() {}, erro(error) { throw error; } },
    aguardandoPassagemM2052);

  const key = key => handlers.get("keydown")({ key });
  const scan = code => { for (const digit of code) key(digit); key("Enter"); };
  scan("111");
  await Promise.resolve();
  scan("222"); // Captura completa, aguardando a primeira requisição.
  key("3"); // Troca de carga enquanto o leitor ainda transmite o terceiro código.
  state.loadingId = 42;
  key("3"); key("3"); key("Enter");
  scan("444");
  releaseFirst();
  await Promise.all(scans);
  assert.deepEqual(submitted, [["111", 41], ["444", 42]]);
});

test("o HID serializa as capturas e mantém o horário original nos reenvios", async () => {
  assert.match(application, /let queue = Promise\.resolve\(\);[\s\S]*?onBarcode: \(barcode, capturedAtEpochMs, loadingId\) => \{[\s\S]*?queue = queue\.then/);
  assert.doesNotMatch(application, /let latestScan = 0;/);
  assert.doesNotMatch(readingsEndpoint, /trace_oldest_pending_passage/);
  const matcher = (await readFile(new URL("../servidor/api/operacoes/temporizacao_leitor.php", import.meta.url), "utf8"))
    .split("function trace_pending_scanner_event_match(")[1] || "";
  assert.match(matcher, /trace_modbus_passage_from_ms/);
  assert.match(operationalReadingService, /associationDeadline = Math\.max\(startedAt \+ 200, Math\.min\(receivedAt, startedAt\) \+ 3000\);/);
  assert.doesNotMatch(operationalReadingService, /return \{ result: "SEM_PASSAGEM" \}/);

  const firstTime = Date.now();
  const requests = [];
  let attempts = 0;
  const service = new ServicoLeiturasOperacionais({
    api: { fetch: async (_url, options) => {
      requests.push(options);
      attempts++;
      if (attempts < 3) {
        return {
          status: 409,
          clone: () => ({ json: async () => ({ error: "Leitura aguardando o evento de passagem do sensor M2052." }) }),
        };
      }
      return { status: 201, json: async () => ({ data: { result: "VALIDO" } }) };
    } },
    state: { loadingId: 7, operationalState: "CARREGANDO" },
    jsonHeaders: () => ({}),
    jsonResponse: response => response.json(),
    loadActiveLoading: async () => {},
  });

  const result = await service.registerScannerReading("7898538751531", firstTime);
  assert.equal(result.result, "VALIDO");
  assert.equal(requests.length, 3);
  assert.ok(requests.every(request => request.body === requests[0].body &&
    request.headers["X-Trace-Offline-ID"] === requests[0].headers["X-Trace-Offline-ID"]));
});

test("ao vencer a espera de 3 s, a resposta original do servidor é propagada", async () => {
  let attempts = 0;
  const service = new ServicoLeiturasOperacionais({
    api: { fetch: async () => {
      attempts++;
      return {
        status: 409,
        clone: () => ({ json: async () => ({ error: "Leitura aguardando o evento de passagem do sensor M2052." }) }),
      };
    } },
    state: { loadingId: 7, operationalState: "CARREGANDO" },
    jsonHeaders: () => ({}),
    jsonResponse: async (_response, fallback) => { throw new Error(fallback); },
    loadActiveLoading: async () => {},
  });

  await assert.rejects(
    service.registerScannerReading("7898538751531", Date.now()),
    /Não foi possível registrar a leitura do leitor\./,
  );
  assert.ok(attempts > 1);
});

test("erro ao atualizar a tela preserva o resultado já registrado pelo leitor", async () => {
  const refreshError = new Error("Falha ao consultar o carregamento.");
  const reported = [];
  const service = new ServicoLeiturasOperacionais({
    api: { fetch: async () => ({ status: 201, json: async () => ({ data: { result: "PRODUTO_INCORRETO" } }) }) },
    state: { loadingId: 7, operationalState: "CARREGANDO" },
    jsonHeaders: () => ({}),
    jsonResponse: async (response) => response.json(),
    loadActiveLoading: async () => { throw refreshError; },
    onScannerRefreshError: (error) => reported.push(error),
  });

  assert.equal((await service.registerScannerReading("7898538751531")).result, "PRODUTO_INCORRETO");
  assert.deepEqual(reported, [refreshError]);
});
