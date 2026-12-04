// PC Nutridani (04/12/2026): fotos antigas sem falha correspondente ficavam
// para sempre na fila de entrada do worker Keyence, com o aviso "Imagem
// Keyence mantida na fila" (reason sem_falha_sem_foto, age_ms de dias).
// KEYENCE_IMAGE_MAX_AGE_MS só limitava a importação da pasta de falhas; nada
// tirava da fila a foto já importada. Passado o prazo (mínimo 24 h), a foto
// sem nenhuma solicitação candidata vai para "descartadas" com manifesto e
// log único; foto ambígua ou dentro do prazo continua na fila. A recuperação
// de romaneio encerrado (ARCHIVE_RECOVERY_UPLOAD) lê a pasta do Keyence, não
// a fila, então não depende da cópia descartada.
import test from "node:test";
import assert from "node:assert/strict";
import { mkdtemp, readFile, readdir, rm, writeFile, mkdir } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";
import {
  UNMATCHED_IMAGE_DISCARD_MIN_MS,
  matchFailurePhotoInOrder,
  shouldDiscardUnmatchedImage,
  unmatchedImageDiscardAfterMs,
} from "../integracoes/keyence-worker/keyence-core.mjs";
import { discardUnmatchedImage } from "../integracoes/keyence-worker/image-archive.mjs";

const DAY = 86400000;
const worker = await readFile(new URL("../integracoes/keyence-worker/keyence-worker.mjs", import.meta.url), "utf8");

test("prazo: usa KEYENCE_IMAGE_MAX_AGE_MS, nunca menos de 24 h", () => {
  assert.equal(UNMATCHED_IMAGE_DISCARD_MIN_MS, DAY);
  assert.equal(unmatchedImageDiscardAfterMs(86400000), DAY);
  assert.equal(unmatchedImageDiscardAfterMs(300000), DAY, "o padrão de importação (5 min) não descarta cedo");
  assert.equal(unmatchedImageDiscardAfterMs(undefined), DAY);
  assert.equal(unmatchedImageDiscardAfterMs(3 * DAY), 3 * DAY);
});

test("descarta só foto antiga sem nenhuma solicitação candidata", () => {
  const semFalha = matchFailurePhotoInOrder(Date.now() - 8 * DAY, []);
  assert.equal(semFalha.reason, "sem_falha_sem_foto");
  assert.equal(shouldDiscardUnmatchedImage({ ageMs: 657300767, match: semFalha, discardAfterMs: DAY }), true);
  assert.equal(shouldDiscardUnmatchedImage({ ageMs: DAY - 1, match: semFalha, discardAfterMs: DAY }), false, "dentro do prazo fica");
  assert.equal(shouldDiscardUnmatchedImage({
    ageMs: 2 * DAY, match: { request: null, reason: "sem_solicitacao_compativel", candidateCount: 0 }, discardAfterMs: DAY,
  }), true);
  assert.equal(shouldDiscardUnmatchedImage({
    ageMs: 2 * DAY, match: { request: null, reason: "solicitacoes_ambiguas", candidateCount: 2 }, discardAfterMs: DAY,
  }), false, "ambígua continua para revisão");
  assert.equal(shouldDiscardUnmatchedImage({
    ageMs: 2 * DAY, match: { request: { id: 1 }, reason: null, candidateCount: 1 }, discardAfterMs: DAY,
  }), false, "foto com falha correspondente nunca é descartada");
});

test("descarte move para descartadas com manifesto, sem apagar", async () => {
  const inbox = await mkdtemp(join(tmpdir(), "keyence-descarte-"));
  try {
    const name = `${String(Date.now() - 8 * DAY).padStart(13, "0")}--${"a".repeat(64)}-abcdef01-archive-190_E_02.JPG.jpg`;
    await writeFile(join(inbox, name), "jpeg");
    assert.equal(await discardUnmatchedImage({ inboxDirectory: inbox, name, reason: "sem_falha_sem_foto", details: { age_ms: 657300767 } }), true);
    assert.deepEqual((await readdir(inbox)).filter((entry) => entry.endsWith(".jpg")), [], "sai da fila de entrada");
    const discarded = join(inbox, "descartadas");
    assert.equal(await readFile(join(discarded, name), "utf8"), "jpeg", "a foto é preservada");
    const manifest = JSON.parse(await readFile(join(discarded, `${name}.json`), "utf8"));
    assert.equal(manifest.reason, "sem_correspondencia_apos_prazo");
    assert.equal(manifest.match_reason, "sem_falha_sem_foto");
    assert.equal(manifest.age_ms, 657300767);
    assert.equal(await discardUnmatchedImage({ inboxDirectory: inbox, name, reason: "sem_falha_sem_foto" }), false, "já movida");

    // Mesmo nome já descartado com outro conteúdo: preserva os dois.
    await writeFile(join(inbox, name), "outro");
    await assert.rejects(discardUnmatchedImage({ inboxDirectory: inbox, name, reason: "sem_falha_sem_foto" }));
    assert.equal(await readFile(join(inbox, name), "utf8"), "outro");
    assert.equal(await readFile(join(discarded, name), "utf8"), "jpeg");
  } finally {
    await rm(inbox, { recursive: true, force: true });
  }
});

test("worker: aplica o descarte na fila e não recoloca as descartadas", () => {
  const branch = worker.slice(worker.indexOf("if (!match.request) {"), worker.indexOf("if (reserved.has(Number(match.request.id)))"));
  assert.match(branch, /shouldDiscardUnmatchedImage\(/);
  assert.match(branch, /discardUnmatchedImage\(/);
  assert.match(worker, /unmatchedImageDiscardAfterMs\(IMAGE_MAX_AGE_MS\)/);
  const restore = worker.slice(worker.indexOf("async function restoreRetryableQuarantine"), worker.indexOf("async function processImageQueue"));
  assert.doesNotMatch(restore, /descartadas|sem_correspondencia_apos_prazo/);
});
