import assert from "node:assert/strict";
import { readFile, readdir } from "node:fs/promises";
import test from "node:test";

const raiz = new URL("../interface/", import.meta.url);
const ler = (caminho) => readFile(new URL(caminho, raiz), "utf8");

test("todas as telas carregam a camada final de consistência visual", async () => {
  const telas = await readdir(new URL("telas/", raiz));
  for (const tela of telas) {
    const css = await ler(`telas/${tela}/${tela}.css`).catch(() => null);
    if (css === null) continue;
    assert.match(css, /@import url\("\/css\/consistencia\.css(\?v=\d+)?"\);/, `${tela}.css sem consistencia.css`);
    assert.ok(css.indexOf("consistencia.css") > css.indexOf("responsive.css"), `${tela}.css importa consistencia antes de responsive`);
  }
});

test("menu lateral: Dalas usa ícone de traço (sem PNG achatado) e Logs de erros tem ícone próprio", async () => {
  const tema = await ler("css/light-theme.css");
  assert.doesNotMatch(tema, /data-page="dalas"\] \.nav-icon \{\s*background: url/);
  const app = await ler("js/aplicacao.js");
  assert.match(app, /"error-logs":\s*'<svg/);
});
