import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

const css = await readFile(new URL("../interface/telas/operacao/operacao.css", import.meta.url), "utf8");

test("cabeçalho da operação não encolhe e não sobrepõe o painel de acompanhamento", () => {
  assert.match(css, /\.work-screen-header \{\s*flex: 0 0 auto;\s*\}/);
});

test("botão Finalizar romaneio fica na própria coluna, sem posicionamento por cima do título", () => {
  assert.match(css, /\.work-header-finish-actions \{\s*position: static;\s*grid-column: 3;/);
});

test("ícones não encolhem em contêiner apertado", async () => {
  const tema = await readFile(new URL("../interface/css/light-theme.css", import.meta.url), "utf8");
  assert.match(tema, /\.nav-icon,\s*\.nav-icon svg,[\s\S]*?flex-shrink: 0;/);
  assert.match(tema, /\.nav-icon svg,\s*\.button svg,\s*button svg,\s*\.badge svg \{\s*max-width: none;/);
});

test("tela de operação ocupa a altura da janela e os botões de comando têm formato fixo", () => {
  const bloco = css.slice(css.lastIndexOf("@media (min-width: 960px) and (min-height: 680px) {"));
  assert.match(bloco, /\.content \{ display: flex; flex: 1 1 auto; min-height: 0; overflow: hidden; \}/);
  assert.match(bloco, /\.work-operation-layout \{ flex: 1 1 auto; min-height: 0; grid-template-rows: minmax\(0, 1fr\); \}/);
  assert.match(bloco, /\.work-routine-controls \{ grid-template-rows: none; grid-auto-rows: minmax\(0, clamp\(110px, 24dvh, 320px\)\); align-content: start; min-height: 0; \}/);
  assert.match(bloco, /\.work-item-progress-list \{ flex: 1 1 auto; min-height: 0; max-height: none; overflow-y: auto; \}/);
});
