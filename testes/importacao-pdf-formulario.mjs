import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

const controllerSource = await readFile(
  new URL("../interface/js/controladores/formulario-importacao-romaneio.js", import.meta.url),
  "utf8",
);
const { bindPdfManifestImportForm } = await import(
  `data:text/javascript;base64,${Buffer.from(controllerSource).toString("base64")}`
);

function montarCenario(importedItems, extraResponse = {}) {
  const handlers = {};
  const renderedRows = [];
  const fields = {
    number: { value: "" },
    scheduled_date: { value: "2026-11-05" },
    expedidor: { value: "" },
  };
  const feedback = {
    className: "",
    textContent: "",
    children: [],
    append(...nodes) {
      this.children.push(...nodes);
    },
  };
  const tableBody = {
    innerHTML: "linha inicial",
    insertAdjacentHTML(_position, markup) {
      renderedRows.push(markup);
    },
  };
  const button = { disabled: false };
  const manualTitle = { textContent: "ou cadastre manualmente" };
  const manualHint = { textContent: "Preencha os dados do romaneio e adicione os itens com produto e quantidade." };
  const fileInput = { addEventListener() {} };
  const fileName = { textContent: "" };
  const form = {
    querySelector(selector) {
      if (selector === ".file-input") return fileInput;
      if (selector === "[data-file-name]") return fileName;
      if (selector === "button.button") return button;
      return null;
    },
    addEventListener(type, handler) {
      handlers[type] = handler;
    },
  };
  const documentRef = {
    querySelector(selector) {
      if (selector === "#pdf-import-feedback") return feedback;
      if (selector === "#manifest-items tbody") return tableBody;
      if (selector === "[data-import-manual-title]") return manualTitle;
      if (selector === "[data-import-manual-hint]") return manualHint;
      const match = selector.match(/^#new-manifest-form \[name="([^"]+)"\]$/);
      return match ? fields[match[1]] || null : null;
    },
    createElement(tag) {
      return {
        tag,
        className: "",
        textContent: "",
        children: [],
        append(...nodes) {
          this.children.push(...nodes);
        },
      };
    },
  };
  let itensAtuais = importedItems;
  const store = {
    async importPdf() {
      return {
        fields: { codigo: "3978", data_iso: "2026-11-06", expedidor: "Nutridani" },
        missing: [],
        items: itensAtuais,
        ...extraResponse,
      };
    },
  };
  const rendererCalls = [];
  const bound = bindPdfManifestImportForm({
    form,
    store,
    documentRef,
    renderManifestItem: (...args) => {
      rendererCalls.push(args.slice(1));
      return `<tr>${args[2] ?? ""}</tr>`;
    },
    formDataFactory: () => ({}),
  });
  const trocarItens = (itens) => { itensAtuais = itens; };
  return { bound, handlers, fields, feedback, tableBody, renderedRows, rendererCalls, button, manualTitle, manualHint, trocarItens };
}

// Texto visível do aviso, juntando os blocos e as linhas da tabela.
function textoDe(node) {
  return [node.textContent, ...(node.children || []).map(textoDe)].filter(Boolean).join(" | ");
}

function linhasDaTabela(feedback) {
  const bloco = feedback.children.find((child) => child.className === "pdf-import-block is-unregistered");
  const rolagem = bloco?.children.find((child) => child.className === "pdf-import-table-wrap");
  const tabela = rolagem?.children.find((child) => child.className === "pdf-import-unregistered");
  return (tabela?.children || []).slice(1).map((linha) => linha.children.map((celula) => celula.textContent));
}

test("a prévia do PDF importa só os itens da base e lista os que não estão cadastrados", async () => {
  const importedItems = [
    { product_id: 11, quantity: 10, identifier: "7890000000001", description: "Billy Dog" },
    { product_id: null, quantity: 1200, identifier: "5368", description: "Produto sem cadastro" },
  ];
  const cenario = montarCenario(importedItems, { missing: ["placa"], unmatched_items: 1, quantity_total: 1210 });
  assert.equal(cenario.bound, true);

  await cenario.handlers.submit({ preventDefault() {} });

  assert.deepEqual(cenario.fields, {
    number: { value: "3978" },
    scheduled_date: { value: "2026-11-06" },
    expedidor: { value: "Nutridani" },
  });
  assert.equal(cenario.tableBody.innerHTML, "");
  assert.deepEqual(cenario.rendererCalls, [[11, 10, importedItems[0]]]);
  const texto = textoDe(cenario.feedback);
  assert.match(texto, /1 de 2 produtos entraram no romaneio · 10 de 1\.210 sacas/);
  assert.match(texto, /1 produto não cadastrado — ficou fora do romaneio/);
  assert.match(texto, /Cadastre em Produtos e importe o PDF de novo/);
  assert.match(texto, /Preencha à mão — não encontrados no PDF \| Placa do caminhão/);
  assert.match(texto, /clique em Cadastrar/);
  assert.equal(cenario.feedback.className, "import-feedback is-warning");
  assert.deepEqual(linhasDaTabela(cenario.feedback), [["5368", "Produto sem cadastro", "1.200"]]);
  assert.equal(cenario.manualTitle.textContent, "Confira os dados importados do PDF");
  assert.equal(cenario.manualHint.textContent, "Revise os campos e os itens abaixo antes de clicar em Cadastrar.");
  assert.equal(cenario.button.disabled, false);
});

test("sem nenhum item da base, a prévia não importa itens e mostra erro com a lista", async () => {
  const importedItems = [
    { product_id: null, quantity: 1, identifier: "111", description: "" },
    { product_id: null, quantity: 3, identifier: "222", description: "Ração X" },
  ];
  const cenario = montarCenario(importedItems);

  await cenario.handlers.submit({ preventDefault() {} });

  assert.equal(cenario.tableBody.innerHTML, "");
  assert.deepEqual(cenario.rendererCalls, [[]]);
  const texto = textoDe(cenario.feedback);
  assert.match(texto, /0 de 2 produtos entraram no romaneio · 0 de 4 sacas/);
  assert.match(texto, /2 produtos não cadastrados — ficaram fora do romaneio/);
  assert.match(texto, /Nenhum produto do PDF está cadastrado/);
  assert.equal(cenario.feedback.className, "import-feedback is-error");
  assert.deepEqual(linhasDaTabela(cenario.feedback), [["111", "Sem descrição", "1"], ["222", "Ração X", "3"]]);
  assert.equal(cenario.manualTitle.textContent, "ou cadastre manualmente", "sem itens importados, a seção continua de cadastro manual");
});

test("segunda importação sem itens da base devolve os textos do cadastro manual", async () => {
  const cenario = montarCenario([
    { product_id: 11, quantity: 10, identifier: "7890000000001", description: "Billy Dog" },
  ]);
  await cenario.handlers.submit({ preventDefault() {} });
  assert.equal(cenario.manualTitle.textContent, "Confira os dados importados do PDF");

  cenario.trocarItens([{ product_id: null, quantity: 3, identifier: "222", description: "Ração X" }]);
  await cenario.handlers.submit({ preventDefault() {} });

  assert.equal(cenario.manualTitle.textContent, "ou cadastre manualmente");
  assert.equal(cenario.manualHint.textContent, "Preencha os dados do romaneio e adicione os itens com produto e quantidade.");
});

test("com todos os itens na base, a prévia termina em sucesso sem lista", async () => {
  const cenario = montarCenario([
    { product_id: 11, quantity: 10, identifier: "7890000000001", description: "Billy Dog" },
  ]);

  await cenario.handlers.submit({ preventDefault() {} });

  assert.equal(cenario.rendererCalls.length, 1);
  assert.equal(cenario.feedback.className, "import-feedback is-success");
  const texto = textoDe(cenario.feedback);
  assert.match(texto, /1 produto entrou no romaneio · 10 sacas/);
  assert.doesNotMatch(texto, /não cadastrad|Preencha à mão/);
});
