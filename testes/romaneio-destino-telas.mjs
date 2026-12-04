import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

import { ServicoRomaneios } from "../interface/js/servicos/ServicoRomaneios.js";
import { destinoSelecionado, preencherSelectInstalacoes } from "../interface/js/controladores/formulario-romaneio.js?v=202612030101";
import { manifestsTable } from "../interface/js/funcoes/view.js?v=202612030101";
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

  // Arquivado continua tratado como órfão: some do seletor e pode ser redirecionado.
  const orfao = selectFalso("3");
  preencherSelectInstalacoes(orfao.select, PCS);
  assert.equal(orfao.select.options.length, 3);
  assert.equal(orfao.select.value, "");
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
