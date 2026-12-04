import { createHash, randomUUID } from "node:crypto";

/** Carrega todas as páginas antes de decidir se um horário tem vínculo único. */
export async function loadPendingImagePages(fetchPage) {
  let afterId = 0;
  const requests = new Map();
  for (;;) {
    const result = await fetchPage(afterId);
    if (!Array.isArray(result?.data)) throw new Error("Página de evidências inválida.");
    for (const request of result.data) {
      const id = Number(request.id);
      if (!Number.isSafeInteger(id) || id <= afterId) throw new Error("Identificação de evidência inválida na página.");
      requests.set(id, request);
    }
    const next = result.meta?.next_after_id;
    if (next === null || next === undefined) return [...requests.values()];
    if (!Number.isSafeInteger(next) || next <= afterId || !requests.has(next)) {
      throw new Error("Cursor de evidências sem avanço; associação interrompida.");
    }
    afterId = next;
  }
}

export function parseBarcodeFrame(value, maxLength = 128) {
  const barcode = String(value ?? "").replace(/[\r\n]+$/g, "").trim();
  if (!barcode || Buffer.byteLength(barcode, "utf8") > maxLength) return null;
  // GS is a valid separator in GS1 data; other control bytes usually mean the
  // reader's output format was not configured as a plain decoded result.
  if (/[\x00-\x08\x0B-\x1F\x7F]/.test(barcode.replaceAll("\x1D", ""))) return null;
  return barcode;
}

export function isKeyenceNoReadFrame(value) {
  const frame = String(value ?? "").trim();
  // Alguns perfis do leitor deixam o marcador ERROR colado ao conteúdo numérico.
  return /^ERROR(?:[\s:_-]?[0-9]{8,14})?$/i.test(frame);
}

export function nextUnreservedSensorEventId(pendingEventIds, reservedEventIds = new Set()) {
  for (const candidate of Array.isArray(pendingEventIds) ? pendingEventIds : []) {
    const eventId = Number(candidate);
    if (Number.isSafeInteger(eventId) && eventId > 0 && !reservedEventIds.has(eventId)) {
      return eventId;
    }
  }
  return null;
}

/**
 * Para onde vai o resultado do leitor. No modo "leitor" (PDV, STATUS devolve
 * reader_counts) o resultado é a própria saca: vai na hora, sem pulso M2052 e
 * sem reserva (o Trace cria a passagem). Nos outros modos, espera a próxima
 * passagem pendente ainda não reservada.
 */
export function scanTargetFor(loading, reservedEventIds = new Set()) {
  if (!loading) return { ready: false, sensorEventId: null };
  if (loading.readerCounts === true) return { ready: true, sensorEventId: null };
  const sensorEventId = nextUnreservedSensorEventId(loading.sensorEventIds, reservedEventIds);
  return { ready: sensorEventId !== null, sensorEventId };
}

export function isAllowedSourceAddress(remoteAddress, allowedAddresses) {
  const normalize = (address) => String(address ?? "").replace(/^::ffff:/, "");
  const remote = normalize(remoteAddress);
  if (!remote) return false;
  const allowed = Array.isArray(allowedAddresses) ? allowedAddresses : [allowedAddresses];
  return allowed.some((address) => normalize(address) === remote);
}

export function parseLinuxDefaultGateway(routeTable) {
  for (const line of String(routeTable ?? "").split(/\r?\n/).slice(1)) {
    const [interfaceName, destination, gateway, flags] = line.trim().split(/\s+/);
    if (!interfaceName || destination !== "00000000" || !/^[a-f0-9]{8}$/i.test(gateway || "")) continue;
    const parsedFlags = Number.parseInt(flags || "0", 16);
    if (!Number.isInteger(parsedFlags) || (parsedFlags & 1) === 0 || gateway === "00000000") continue;
    const octets = gateway.match(/../g).reverse().map((octet) => Number.parseInt(octet, 16));
    if (octets.length === 4 && octets.every((octet) => octet >= 0 && octet <= 255)
      && octets[0] === 172 && octets[1] >= 16 && octets[1] <= 31) return octets.join(".");
  }
  return null;
}

export function matchPendingImage(receivedAt, requests, windowMs, timestampField = "requested_at_epoch_ms", ambiguityMarginMs = 250) {
  const candidates = (Array.isArray(requests) ? requests : [])
    .map((request) => ({
      request,
      distance: Math.abs(Number(receivedAt) - Number(request[timestampField])),
    }))
    .filter((candidate) => Number.isFinite(candidate.distance) && candidate.distance <= windowMs)
    .sort((left, right) => left.distance - right.distance);

  if (candidates.length === 0) return { request: null, reason: "sem_solicitacao_compativel" };
  if (candidates.length > 1 && candidates[1].distance - candidates[0].distance <= ambiguityMarginMs) {
    return { request: null, reason: "solicitacoes_ambiguas" };
  }
  return { request: candidates[0].request, reason: null };
}

/**
 * Match an image only when exactly one pending evidence request fits its time
 * window. FTP filenames do not carry a Trace passage ID, so choosing the
 * nearest of multiple candidates can attach the photo to the wrong sack.
 */
/** Atraso máximo entre a passagem de uma saca e a foto de falha tirada pelo leitor. */
export const FAILURE_PHOTO_MAX_DELAY_MS = 10000;

/**
 * Foto de falha do Keyence ligada pela ORDEM, conferida pelo horário.
 *
 * O leitor tira exatamente uma foto por falha, em sequência, quando a saca
 * termina de passar; com sacas próximas isso acontece depois da passagem da
 * saca seguinte, então "a saca mais próxima do horário" erra. A foto vai para
 * a saca sem leitura MAIS ANTIGA que ainda não tem foto e que passou antes da
 * foto (até FAILURE_PHOTO_MAX_DELAY_MS antes). Saca com foto sai da fila.
 * Sacas fechadas só pelo prazo (sem ERROR do leitor, sem foto a esperar) só
 * entram se não houver falha com ERROR elegível.
 */
export function matchFailurePhotoInOrder(capturedAt, requests, reserved = new Set()) {
  const elegiveis = (Array.isArray(requests) ? requests : []).filter((request) => {
    if (request?.reason !== "SEM_LEITURA") return false;
    if (request.status === "CAPTURADA" || request.image_sha256) return false;
    if (reserved.has(Number(request.id))) return false;
    const passagem = Number(request.passage_at_epoch_ms);
    // Modo PDV: o servidor informa quanto a foto pode vir antes da passagem
    // (diferença de relógio entre o Keyence e o registro do ERROR). Sem o
    // campo (servidor antigo ou outro modo), a regra continua estrita.
    const folga = Math.max(0, Number(request.photo_before_passage_tolerance_ms) || 0);
    return Number.isFinite(passagem) && passagem > 0
      && Number(capturedAt) >= passagem - folga
      && Number(capturedAt) - passagem <= FAILURE_PHOTO_MAX_DELAY_MS;
  });
  const ordenar = (lista) => lista.slice().sort((a, b) =>
    Number(a.passage_at_epoch_ms) - Number(b.passage_at_epoch_ms) || Number(a.id) - Number(b.id));
  const comErro = ordenar(elegiveis.filter((request) => !request.closed_by_timeout));
  const escolhida = comErro[0] ?? ordenar(elegiveis)[0] ?? null;
  return escolhida
    ? { request: escolhida, reason: null, candidateCount: elegiveis.length }
    : { request: null, reason: "sem_falha_sem_foto", candidateCount: 0 };
}

/**
 * Foto na fila de entrada sem nenhuma solicitação candidata: depois deste
 * prazo sai da fila (vai para "descartadas", não é apagada). Usa
 * KEYENCE_IMAGE_MAX_AGE_MS, nunca menos de 24 h: o padrão de importação
 * (5 min) não pode tirar da fila uma foto que ainda espera a falha chegar.
 */
export const UNMATCHED_IMAGE_DISCARD_MIN_MS = 86400000;

export function unmatchedImageDiscardAfterMs(maxAgeMs) {
  const configured = Number(maxAgeMs);
  return Number.isFinite(configured) && configured > UNMATCHED_IMAGE_DISCARD_MIN_MS
    ? Math.floor(configured)
    : UNMATCHED_IMAGE_DISCARD_MIN_MS;
}

/**
 * Só descarta quando nenhuma solicitação pendente poderia receber a foto.
 * Foto ambígua (mais de uma candidata) continua na fila para revisão. A
 * recuperação de romaneio encerrado (ARCHIVE_RECOVERY_UPLOAD) lê a pasta do
 * Keyence, não esta fila, e continua achando a foto original.
 */
export function shouldDiscardUnmatchedImage({ ageMs, match, discardAfterMs }) {
  if (!match || match.request) return false;
  if (!["sem_falha_sem_foto", "sem_solicitacao_compativel"].includes(match.reason)) return false;
  if (Number(match.candidateCount ?? 0) !== 0) return false;
  return Number(ageMs) >= Number(discardAfterMs);
}

/** Última saca do carregamento (sem passagem seguinte): foto aceita até este tempo depois dela. */
export const ARCHIVE_IMAGE_OPEN_INTERVAL_MAX_MS = 10000;

export function matchUniquePendingImage(receivedAt, requests, windowMs, timestampField) {
  const candidates = (Array.isArray(requests) ? requests : [])
    .map((request) => ({
      request,
      distance: Math.abs(Number(receivedAt) - Number(request[timestampField])),
    }))
    .filter(({ request, distance }) => {
      if (!Number.isFinite(distance)) return false;
      if (timestampField !== "image_expected_at_epoch_ms") return distance <= windowMs;
      const from = request.image_valid_from_epoch_ms;
      const until = request.image_valid_until_epoch_ms;
      // Foto do arquivo do Keyence: vale o intervalo entre a passagem desta
      // saca e a da seguinte (a mesma regra que o servidor confere). Os
      // intervalos de passagens seguidas não se sobrepõem, então a foto cabe
      // numa única saca, mesmo que o leitor demore para desistir e a tire
      // segundos depois da passagem. Sem passagem seguinte, limita a distância.
      if (from != null && until != null) {
        return receivedAt >= Number(from) && receivedAt < Number(until);
      }
      return distance <= Math.max(windowMs, ARCHIVE_IMAGE_OPEN_INTERVAL_MAX_MS)
        && (from == null || receivedAt >= Number(from))
        && (until == null || receivedAt < Number(until));
    });

  if (candidates.length === 0) return { request: null, reason: "sem_solicitacao_compativel", candidateCount: 0 };
  if (candidates.length !== 1) return { request: null, reason: "solicitacoes_ambiguas", candidateCount: candidates.length };
  // Uma solicitação capturada continua elegível quando a imagem nova tem uma
  // única passagem compatível; o servidor deduplica o mesmo arquivo e guarda
  // cada foto diferente sob a identidade da mesma passagem.
  return { request: candidates[0].request, reason: null, candidateCount: 1 };
}

export function groupImageFrames(frames, burstWindowMs) {
  const ordered = (Array.isArray(frames) ? frames : [])
    .filter((frame) => Number.isFinite(Number(frame.receivedAt)) && Number(frame.receivedAt) >= 0)
    .slice()
    .sort((left, right) => Number(left.receivedAt) - Number(right.receivedAt));
  const groups = [];

  for (const frame of ordered) {
    const group = groups.at(-1);
    if (group && Number(frame.receivedAt) - group.lastReceivedAt <= burstWindowMs) {
      group.frames.push(frame);
      group.lastReceivedAt = Number(frame.receivedAt);
      group.representative = frame;
      continue;
    }
    groups.push({
      firstReceivedAt: Number(frame.receivedAt),
      lastReceivedAt: Number(frame.receivedAt),
      frames: [frame],
      representative: frame,
    });
  }

  return groups;
}

export function scanEventId() {
  return randomUUID();
}

export function sha256(value) {
  return createHash("sha256").update(value).digest("hex");
}
