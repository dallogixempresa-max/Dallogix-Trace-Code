import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

const sync = await readFile(new URL("../servidor/api/sincronizacao/sincronizacao_eventos.php", import.meta.url), "utf8");

test("CARREGAMENTO_PREPARADO que chega depois do ROMANEIO_CANCELADO já nasce finalizado na central", () => {
  const bloco = sync.slice(sync.indexOf('if ($action === "CARREGAMENTO_PREPARADO") {'), sync.indexOf('if (in_array($action, ["CARREGAMENTO_DALA_DESVINCULADO"'));
  assert.match(bloco, /status = 'CANCELADO'/);
  assert.match(bloco, /\$loadingEventsRepository->finalizarPorRomaneio\(\$companyId, \(int\) \$loading\["manifest_id"\]\)/);
});
