import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

import { ServicoRomaneios } from "../interface/js/servicos/ServicoRomaneios.js";
import { destinoSelecionado, preencherSelectInstalacoes } from "../interface/js/controladores/formulario-romaneio.js?v=202612040102";
import { manifestsTable } from "../interface/js/funcoes/view.js?v=202612040102";
import { importScreen } from "../interface/telas/importar-romaneio/importar-romaneio.js";
import { manifestEdit } from "../interface/telas/editar-romaneio/editar-romaneio.js";
import { manifests } from "../interface/telas/romaneios/romaneios.js";
import { erroRespostaHttp } from "../interface/js/api/ClienteApi.js";

const PCS = [
  { id: 1, name: "PC A", equipment_name: "Dala A" },
  { id: 2, name: "PC B", equipment_name: "Dala B" },
  { id: 3, name: "PC arquivado", archived: true },
];

function selectFalso(current = "") {
  const field = { hidden: true };
  const select = {
    value: "",
    dataset: { current },
    options: [{ value: "", textContent: "Sem PC fixo" }],
    ownerDocument: { createElement: () => ({ value: "", textContent: "" }) },
    remove(index) { this.options.splice(index, 1); },
    appendChild(option) { this.options.push(option); },
    closest: () => field,
  };
  return { select, field };
}

test("loadInstallations guarda a lista de PCs (a API devolve {installations, equipment_options})", async () => {
  const state = {};
  const servico = new ServicoRomaneios({
    api: { fetch: async () => ({}) },
    state,
    jsonResponse: async () => ({ data: { installations: PCS, equipment_options: [] } }),
  });
  await servico.loadInstallations();
  assert.ok(Array.isArray(state.installations));
  assert.equal(state.installations.length, 3);
});

test("seletor de Dala/PC: opcional, só aparece com 2+ PCs ativos e marca o destino atual", () => {
  const { select, field } = selectFalso("2");
  preencherSelectInstalacoes(select, PCS);
  assert.equal(field.hidden, false);
  assert.deepEqual(select.options.map((o) => o.textContent), ["Sem PC fixo", "PC A — Dala A", "PC B — Dala B"]);
  assert.equal(select.value, "2");

  const unico = selectFalso();
  preencherSelectInstalacoes(unico.select, [PCS[0]]);
  assert.equal(unico.field.hidden, true, "com um só PC o central já destina a ele");

  const orfao = selectFalso("3");
  preencherSelectInstalacoes(orfao.select, [PCS[0], PCS[2]]);
  assert.equal(orfao.field.hidden, false, "romaneio preso a PC arquivado pode ser redirecionado");
});

test("PC com acesso bloqueado (não arquivado) continua como destino na edição e salvar não o remove", () => {
  const bloqueado = { id: 4, name: "PC bloqueado", equipment_name: "Dala C", access_blocked_at: "2026-12-01 10:00:00" };
  const { select, field } = selectFalso("4");
  preencherSelectInstalacoes(select, [...PCS, bloqueado]);
  assert.equal(select.value, "4", "o destino atual continua selecionado");
  assert.deepEqual(select.options.map((o) => o.textContent), ["Sem PC fixo", "PC A — Dala A", "PC B — Dala B", "PC bloqueado — Dala C (acesso bloqueado)"]);
  assert.equal(field.hidden, false);

  const form = {
    querySelector: (seletor) => (seletor === "[data-installation-field]" ? field : select),
  };
  assert.equal(destinoSelecionado(form, { installation_id: "4" }), undefined, "destino inalterado não vai no PATCH");
  assert.equal(destinoSelecionado(form, { installation_id: "2" }), 2, "troca explícita vai no PATCH");
  assert.equal(destinoSelecionado(form, { installation_id: "" }), null, "tirar o PC fixo é explícito");

  // Arquivado continua tratado como órfão: não vira destino escolhível, mas o
  // seletor marca "manter destino atual" e pode ser redirecionado.
  const orfao = selectFalso("3");
  preencherSelectInstalacoes(orfao.select, PCS);
  assert.deepEqual(orfao.select.options.map((o) => o.textContent), ["Sem PC fixo", "PC A — Dala A", "PC B — Dala B", "Manter destino atual (PC arquivado — PC arquivado)"]);
  assert.equal(orfao.select.value, "3");
});

test("romaneio órfão: salvar sem mexer no seletor não apaga o destino arquivado", () => {
  const { select, field } = selectFalso("3");
  preencherSelectInstalacoes(select, PCS);
  assert.equal(field.hidden, false, "órfão mostra o seletor para redirecionar");
  const form = {
    querySelector: (seletor) => (seletor === "[data-installation-field]" ? field : select),
  };
  // O que o FormData leria do seletor sem o usuário tocar nele.
  assert.equal(destinoSelecionado(form, { installation_id: select.value }), undefined, "sem escolha explícita o PATCH não leva installation_id");
  assert.equal(destinoSelecionado(form, { installation_id: "2" }), 2, "redirecionar para outro PC continua possível");
  assert.equal(destinoSelecionado(form, { installation_id: "" }), null, "tirar o destino continua explícito");
  // Recarregar a lista não perde a opção nem a duplica.
  preencherSelectInstalacoes(select, PCS);
  assert.equal(select.options.filter((o) => o.value === "3").length, 1);
  assert.equal(select.value, "3");
});

test("lista marca o romaneio preso a PC arquivado", () => {
  const html = manifestsTable([
    { id: 9, number: "R9", status: "AGUARDANDO", destination_installation_id: 3, destination_installation_name: "PC velho", destination_installation_archived: 1 },
    { id: 10, number: "R10", status: "AGUARDANDO", destination_installation_id: 2, destination_installation_name: "PC B", destination_installation_archived: 0 },
  ]);
  assert.match(html, /PC velho \(PC arquivado/);
  assert.doesNotMatch(html, /PC B \(PC arquivado/);
});

test("telas de criar (manual/PDF), importar CSV e editar têm o seletor de destino", () => {
  const html = importScreen({ state: { products: [] } });
  const novo = html.slice(html.indexOf('<form id="new-manifest-form">'), html.indexOf("</form>", html.indexOf('<form id="new-manifest-form">')));
  const csv = html.slice(html.indexOf('<form id="csv-form">'));
  assert.match(novo, /data-installation-field hidden>Dala\/PC de destino<select name="installation_id">/);
  assert.match(csv, /name="installation_id"/);
  const edit = manifestEdit({ state: { products: [], manifestDetail: { id: 5, number: "R1", status: "AGUARDANDO", scheduled_date: "2099-01-01", items: [], assigned_installation_id: 2, origin_installation_name: "PC A" } } });
  assert.match(edit, /<select name="installation_id" data-current="2">/);
  assert.match(edit, /PC de origem: PC A/);
});

test("lista de romaneios mostra Dala/PC de destino e origem no central e filtra por PC", () => {
  const html = manifestsTable([
    { id: 1, number: "R1", status: "AGUARDANDO", destination_installation_id: 2, destination_installation_name: "PC B", destination_equipment_name: "Dala B", origin_installation_id: 1, origin_installation_name: "PC A" },
    { id: 2, number: "R2", status: "AGUARDANDO", destination_installation_id: null },
  ]);
  assert.match(html, /<th>Dala\/PC de destino<\/th>/);
  assert.match(html, /PC B — Dala B<br><small>Criado no PC PC A<\/small>/);
  assert.match(html, /Sem PC fixo/);
  const mesmoPc = manifestsTable([
    { id: 3, number: "R3", status: "AGUARDANDO", destination_installation_id: 1, destination_installation_name: "PC A", origin_installation_id: 1, origin_installation_name: "PC A" },
  ]);
  assert.match(mesmoPc, /PC A<br><small>Criado no PC PC A<\/small>/, "no central a origem igual ao destino continua nomeada");
  assert.doesNotMatch(mesmoPc, /Criado neste PC/);
  const pc = manifestsTable([{ id: 1, number: "R1", status: "AGUARDANDO" }]);
  assert.doesNotMatch(pc, /Dala\/PC de destino/, "no PC industrial a tabela continua igual");

  const tela = manifests({ manifests: [], state: { userRole: "ADMIN_EMPRESA", manifestFilters: { installation_id: "2" }, installations: PCS } });
  assert.match(tela, /<select name="installation_id">/);
  assert.match(tela, /<option value="2" selected>PC B — Dala B<\/option>/);
  assert.match(tela, /<option value="none">Sem PC fixo<\/option>/);
});

test("preparar numa Dala de outro PC pede confirmação e reenvia com reassign_installation", async () => {
  const erro = await erroRespostaHttp({
    ok: false,
    status: 409,
    url: "/api/carregamentos.php",
    clone() { return this; },
    json: async () => ({ error: "Confirme para transferi-lo ao PC B", code: "REASSIGN_REQUIRED" }),
  });
  assert.equal(erro.serverCode, "REASSIGN_REQUIRED");
  const fonte = await readFile(new URL("../interface/js/controladores/formularios-operacionais.js", import.meta.url), "utf8");
  assert.match(fonte, /error\?\.serverCode !== "REASSIGN_REQUIRED" \|\| !confirmar\(error\.message\)/);
  assert.match(fonte, /prepareLoading\(\{ \.\.\.payload, reassign_installation: true \}\)/);
});

// Cascata mínima (só width de th:nth-child na tabela de romaneios) para
// conferir as larguras do layout fixo em cada largura de tela.
function regrasLarguraRomaneios(css, origem) {
  const regras = [];
  const semComentarios = css.replace(/\/\*[\s\S]*?\*\//g, "");
  const bloco = /(@media[^{]*)\{((?:[^{}]*\{[^{}]*\})*)\s*\}|([^{}@]+)\{([^{}]*)\}/g;
  let ordem = 0;
  const registrar = (media, seletores, corpo) => {
    const largura = corpo.match(/(?:^|;|\s)width:\s*([\d.]+)%\s*(!important)?/);
    if (!largura) return;
    for (const seletor of seletores.split(",").map((s) => s.trim())) {
      const m = seletor.match(/^(html body )?\.manifests-table(\.has-destination)? th:nth-child\(([^)]+)\)$/);
      if (!m) continue;
      regras.push({
        origem, ordem: ordem++, media,
        destino: Boolean(m[2]), nth: m[3],
        largura: Number(largura[1]), importante: Boolean(largura[2]),
        especificidade: (m[2] ? 3 : 2) * 100 + (m[1] ? 3 : 1),
      });
    }
  };
  for (const m of semComentarios.matchAll(bloco)) {
    if (m[1]) {
      const media = m[1];
      for (const r of m[2].matchAll(/([^{}]+)\{([^{}]*)\}/g)) registrar(media, r[1], r[2]);
    } else {
      registrar("", m[3], m[4]);
    }
  }
  return regras;
}

function mediaAtende(media, largura) {
  const min = media.match(/min-width:\s*(\d+)px/);
  const max = media.match(/max-width:\s*(\d+)px/);
  return (!min || largura >= Number(min[1])) && (!max || largura <= Number(max[1]));
}

function nthAtende(nth, coluna) {
  const n = nth.match(/^n\+(\d+)$/);
  return n ? coluna >= Number(n[1]) : Number(nth) === coluna;
}

function largurasColunas(regras, larguraTela, colunas, comDestino) {
  return Array.from({ length: colunas }, (_, i) => {
    const candidatas = regras.filter((r) => mediaAtende(r.media, larguraTela)
      && nthAtende(r.nth, i + 1) && (!r.destino || comDestino));
    candidatas.sort((a, b) => (a.importante - b.importante) || (a.especificidade - b.especificidade)
      || (a.origem - b.origem) || (a.ordem - b.ordem));
    return candidatas.at(-1)?.largura;
  });
}

test("lista de romaneios do central (7 colunas) tem larguras que somam 100% sem mudar a do PC", async () => {
  const central = manifestsTable([
    { id: 1, number: "R1", status: "AGUARDANDO", destination_installation_id: 2, destination_installation_name: "PC B", origin_installation_id: 1, origin_installation_name: "PC A" },
  ]);
  assert.match(central, /<table class="manifests-table has-destination mobile-card-table">/);
  assert.equal((central.match(/<th>/g) || []).length, 7);
  const pc = manifestsTable([{ id: 1, number: "R1", status: "AGUARDANDO" }]);
  assert.match(pc, /<table class="manifests-table mobile-card-table">/);

  const regras = [
    ...regrasLarguraRomaneios(await readFile(new URL("../interface/css/responsive.css", import.meta.url), "utf8"), 0),
    ...regrasLarguraRomaneios(await readFile(new URL("../interface/css/consistencia.css", import.meta.url), "utf8"), 1),
  ];
  for (const tela of [1024, 1280, 1366, 1920]) {
    const sete = largurasColunas(regras, tela, 7, true);
    assert.ok(sete.every((w) => typeof w === "number" && w > 0), `${tela}px: coluna sem largura ${JSON.stringify(sete)}`);
    const soma = sete.reduce((a, b) => a + b, 0);
    assert.ok(Math.abs(soma - 100) < 0.5, `${tela}px: 7 colunas somam ${soma}% ${JSON.stringify(sete)}`);
    const seis = largurasColunas(regras, tela, 6, false);
    assert.ok(Math.abs(seis.reduce((a, b) => a + b, 0) - 100) < 0.5, `${tela}px: 6 colunas somam 100%`);
  }
  assert.deepEqual(largurasColunas(regras, 1366, 6, false), [16, 18, 19, 18, 14, 15], "tabela do PC inalterada");
  assert.deepEqual(largurasColunas(regras, 1024, 6, false), [15, 16, 15, 16, 19, 19], "tabela do PC inalterada em tela média");
});
