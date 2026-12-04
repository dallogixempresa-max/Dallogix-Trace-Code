// A lista "Itens do romaneio" tem que rolar por dentro na tela de operação em
// computador (>= 960x680). Este teste resolve a cascata do operacao.css
// (ordem + especificidade + media queries) para os elementos reais da tela e
// confere o valor que vence, em vez de só procurar o texto da regra.
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

const css = await readFile(new URL("../interface/telas/operacao/operacao.css", import.meta.url), "utf8");

function stripComments(text) {
  return text.replace(/\/\*[\s\S]*?\*\//g, "");
}

// Lê regras de primeiro nível e regras dentro de @media (um nível).
function parseRules(text) {
  const rules = [];
  let i = 0;
  let order = 0;
  const src = stripComments(text);
  function readBlock(start) {
    let depth = 0;
    for (let j = start; j < src.length; j += 1) {
      if (src[j] === "{") depth += 1;
      else if (src[j] === "}") {
        depth -= 1;
        if (depth === 0) return j;
      }
    }
    return src.length;
  }
  function parseInner(chunk, media) {
    let k = 0;
    while (k < chunk.length) {
      const open = chunk.indexOf("{", k);
      if (open < 0) break;
      const close = chunk.indexOf("}", open);
      const selector = chunk.slice(k, open).trim();
      const body = chunk.slice(open + 1, close);
      if (selector && !selector.startsWith("@")) {
        rules.push({ selector, body, media, order: order++ });
      }
      k = close + 1;
    }
  }
  while (i < src.length) {
    const open = src.indexOf("{", i);
    if (open < 0) break;
    const head = src.slice(i, open).trim();
    if (head.startsWith("@media")) {
      const end = readBlock(open);
      parseInner(src.slice(open + 1, end), head.slice(6).trim());
      i = end + 1;
    } else if (head.startsWith("@")) {
      i = readBlock(open) + 1;
    } else {
      const close = src.indexOf("}", open);
      rules.push({ selector: head, body: src.slice(open + 1, close), media: null, order: order++ });
      i = close + 1;
    }
  }
  return rules;
}

function mediaMatches(media, viewport) {
  if (!media) return true;
  return media.split(",").some((alternative) => {
    const conditions = [...alternative.matchAll(/\(\s*(min|max)-(width|height)\s*:\s*(\d+)px\s*\)/g)];
    const leftover = alternative.replace(/\(\s*(min|max)-(width|height)\s*:\s*\d+px\s*\)/g, "").replace(/\band\b|screen|all/g, "").trim();
    if (leftover) return false;
    return conditions.every(([, kind, axis, value]) => {
      const size = axis === "width" ? viewport.width : viewport.height;
      return kind === "min" ? size >= Number(value) : size <= Number(value);
    });
  });
}

function splitCompounds(selector) {
  // Remove os argumentos de :has(...) para não confundir com combinadores.
  const hasArgs = [];
  const clean = selector.replace(/:has\(([^)]*)\)/g, (_, arg) => {
    hasArgs.push(arg);
    return ":has";
  });
  const tokens = clean.replace(/\s*>\s*/g, " > ").trim().split(/\s+/);
  const compounds = [];
  let combinator = " ";
  for (const token of tokens) {
    if (token === ">") {
      combinator = ">";
      continue;
    }
    compounds.push({ text: token, combinator });
    combinator = " ";
  }
  return { compounds, hasArgs };
}

function parseCompound(text) {
  if (/:(?!has\b)[a-z-]+/.test(text) || /\[/.test(text)) return null;
  const tag = (text.match(/^[a-z][a-z0-9]*/) || [""])[0];
  const classes = [...text.matchAll(/\.([\w-]+)/g)].map((m) => m[1]);
  const ids = [...text.matchAll(/#([\w-]+)/g)].map((m) => m[1]);
  return { tag, classes, ids };
}

function compoundMatches(compound, element) {
  if (compound.tag && compound.tag !== element.tag) return false;
  if (!compound.classes.every((c) => element.classes.includes(c))) return false;
  return compound.ids.every((id) => element.id === id);
}

function specificity(selector) {
  const { compounds, hasArgs } = splitCompounds(selector);
  let ids = 0;
  let classes = 0;
  let tags = 0;
  for (const { text } of compounds) {
    ids += (text.match(/#[\w-]+/g) || []).length;
    classes += (text.match(/\.[\w-]+/g) || []).length;
    if (/^[a-z]/.test(text)) tags += 1;
  }
  for (const arg of hasArgs) {
    ids += (arg.match(/#[\w-]+/g) || []).length;
    classes += (arg.match(/\.[\w-]+/g) || []).length;
  }
  return ids * 10000 + classes * 100 + tags;
}

// Casa o seletor com o caminho [raiz ... alvo]; :has(...) é tratado como
// verdadeiro, pois a tela de operação está sempre presente nesses testes.
function selectorMatches(selector, path) {
  const { compounds } = splitCompounds(selector);
  const parsed = compounds.map((c) => ({ ...parseCompound(c.text), combinator: c.combinator, ok: parseCompound(c.text) !== null }));
  if (parsed.some((c) => !c.ok)) return false;
  const target = path.length - 1;
  if (!compoundMatches(parsed[parsed.length - 1], path[target])) return false;
  function walk(ci, ei) {
    if (ci < 0) return true;
    const childCombinator = parsed[ci + 1].combinator;
    if (childCombinator === ">") {
      return ei >= 0 && compoundMatches(parsed[ci], path[ei]) && walk(ci - 1, ei - 1);
    }
    for (let e = ei; e >= 0; e -= 1) {
      if (compoundMatches(parsed[ci], path[e]) && walk(ci - 1, e - 1)) return true;
    }
    return false;
  }
  return walk(parsed.length - 2, target - 1);
}

const rules = parseRules(css);

function computed(path, property, viewport) {
  let winner = null;
  for (const rule of rules) {
    if (!mediaMatches(rule.media, viewport)) continue;
    const declarations = rule.body.split(";").map((d) => d.trim()).filter(Boolean);
    const values = [];
    for (const declaration of declarations) {
      const colon = declaration.indexOf(":");
      const name = declaration.slice(0, colon).trim();
      const value = declaration.slice(colon + 1).trim();
      if (name === property) values.push(value);
      if (property === "overflow-y" && name === "overflow") values.push(value.split(/\s+/).pop());
    }
    if (!values.length) continue;
    for (const selector of rule.selector.split(",").map((s) => s.trim())) {
      if (!selectorMatches(selector, path)) continue;
      const spec = specificity(selector);
      if (!winner || spec > winner.spec || (spec === winner.spec && rule.order >= winner.order)) {
        winner = { spec, order: rule.order, value: values[values.length - 1], selector };
      }
    }
  }
  return winner ? winner.value : undefined;
}

const el = (tag, classes = [], id = "") => ({ tag, classes, id });
const base = [
  el("body", ["work-page"]),
  el("div", ["shell"]),
  el("main", ["main"]),
  el("div", ["content"]),
  el("div", [], "screen-root"),
  el("section", ["work-operation-screen"]),
];

for (const monitoring of [false, true]) {
  const layout = el("div", ["work-operation-layout", monitoring ? "is-monitoring" : "has-machine-controls"]);
  const column = el("section", ["work-status-column"]);
  const panel = el("section", ["panel", "work-items-panel"]);
  const list = el("div", ["work-item-progress-list"]);
  const summary = el("section", ["work-live-summary"]);
  const label = monitoring ? "monitoramento" : "operação";

  for (const viewport of [{ width: 1024, height: 768 }, { width: 1366, height: 768 }, { width: 1920, height: 1080 }]) {
    test(`${label} ${viewport.width}x${viewport.height}: painel de itens encolhe e a lista rola por dentro`, () => {
      const panelPath = [...base, layout, column, panel];
      const listPath = [...panelPath, list];
      assert.equal(computed(panelPath, "flex", viewport), "1 1 auto");
      assert.equal(computed(panelPath, "min-height", viewport), "0");
      assert.notEqual(computed(panelPath, "overflow", viewport), "visible");
      assert.equal(computed(listPath, "flex", viewport), "1 1 auto");
      assert.equal(computed(listPath, "min-height", viewport), "0");
      assert.equal(computed(listPath, "overflow-y", viewport), "auto");
      assert.equal(computed([...base, layout, column, summary], "flex", viewport), "0 0 auto");
      // A coluna não corta o conteúdo sem rolagem.
      assert.equal(computed([...base, layout, column], "overflow-y", viewport), "auto");
    });
  }
}

test("telas pequenas mantêm o limite de altura da lista (sem mudança)", () => {
  const viewport = { width: 800, height: 600 };
  const listPath = [...base, el("div", ["work-operation-layout"]), el("section", ["work-status-column"]), el("section", ["panel", "work-items-panel"]), el("div", ["work-item-progress-list"])];
  assert.notEqual(computed(listPath, "max-height", viewport), "none");
});
