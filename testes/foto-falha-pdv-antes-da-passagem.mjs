import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { matchFailurePhotoInOrder } from "../integracoes/keyence-worker/keyence-core.mjs";

// Carregamento 184 da Nutridani (04/12/2026, modo PDV): a foto da saca 15
// (001_E_07.JPG) tem horário 16 ms ANTES da passagem 3752, que é registrada
// quando chega o ERROR do leitor. Sem folga ela ficava sem vínculo.
const falha = (id, passagem, extra = {}) => ({
  id, sensor_event_id: id, reason: "SEM_LEITURA", status: "PENDENTE", image_sha256: null,
  closed_by_timeout: false, passage_at_epoch_ms: passagem, ...extra,
});
const PDV = { photo_before_passage_tolerance_ms: 500 };

test("PDV: foto 16 ms antes da passagem vai para a própria saca", () => {
  const pedidos = [falha(871, 1796389408030, PDV)];
  assert.equal(matchFailurePhotoInOrder(1796389408014, pedidos).request?.id, 871);
});

test("PDV: foto que deu certo (8 ms depois) continua ligada", () => {
  const pedidos = [falha(870, 1796389395763, PDV)];
  assert.equal(matchFailurePhotoInOrder(1796389395771, pedidos).request?.id, 870);
});

test("PDV: foto bem antes da passagem (acima da folga) não é ligada", () => {
  const pedidos = [falha(871, 1796389408030, PDV)];
  assert.equal(matchFailurePhotoInOrder(1796389408030 - 600, pedidos).request, null);
});

test("PDV: duas falhas seguidas, cada foto vai para a sua saca", () => {
  const pedidos = [falha(870, 1796389395763, PDV), falha(871, 1796389408030, PDV)];
  const primeira = matchFailurePhotoInOrder(1796389395771, pedidos);
  assert.equal(primeira.request?.id, 870);
  const segunda = matchFailurePhotoInOrder(1796389408014, pedidos, new Set([870]));
  assert.equal(segunda.request?.id, 871);
});

test("sem o campo (servidor antigo ou modo sequencial) a regra continua estrita", () => {
  const pedidos = [falha(871, 1796389408030)];
  assert.equal(matchFailurePhotoInOrder(1796389408014, pedidos).request, null);
});

test("servidor: folga só no modo leitor, no PENDING_IMAGES e na conferência do arquivo", () => {
  const php = readFileSync(new URL("../servidor/api/keyence_worker.php", import.meta.url), "utf8");
  assert.match(php, /trace_scanner_link_mode\(\) === "leitor" \? TRACE_FAILURE_PHOTO_BEFORE_PASSAGE_PDV_MS : 0/);
  assert.match(php, /"photo_before_passage_tolerance_ms" => \$photoBeforePassageMs/);
  assert.match(php, /\$from -= trace_failure_photo_before_passage_ms\(\);/);
});
