import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

const css = await readFile(new URL("../interface/telas/operacao/operacao.css", import.meta.url), "utf8");

test("cabeçalho da operação não encolhe e não sobrepõe o painel de acompanhamento", () => {
  assert.match(css, /\.work-screen-header \{\s*flex: 0 0 auto;\s*\}/);
});
