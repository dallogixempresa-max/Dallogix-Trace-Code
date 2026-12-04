function definirFeedback(element, message, tone = "") {
  if (!element) return;
  element.className = `import-feedback${tone ? ` is-${tone}` : ""}`;
  element.textContent = message;
}

function nomeDoArquivo(form) {
  const file = form.querySelector(".file-input");
  const fileName = form.querySelector("[data-file-name]");
  file?.addEventListener("change", () => {
    if (fileName) fileName.textContent = file.files?.[0]?.name || "Nenhum arquivo escolhido";
  });
}

function plural(quantidade, singular, pluralTexto) {
  return `${quantidade} ${quantidade === 1 ? singular : pluralTexto}`;
}

/**
 * Relatório por romaneio da importação CSV: importados (verde, ou âmbar com
 * pendências do que não veio), rejeitados (vermelho, com linha e motivo) e
 * ignorados (cinza). Usa textContent para não interpretar dados do arquivo.
 */
export function renderizarRelatorioCsv(element, resumo, documentRef = document) {
  if (!element) return;
  const importados = Array.isArray(resumo?.importados) ? resumo.importados : [];
  const rejeitados = Array.isArray(resumo?.rejeitados) ? resumo.rejeitados : [];
  const ignorados = Array.isArray(resumo?.ignorados) ? resumo.ignorados : [];
  const comPendencia = importados.filter((item) => (item.pendencias || []).length > 0);

  const rejeitadosPorRomaneio = new Map();
  for (const rejeitado of rejeitados) {
    const chave = rejeitado.romaneio || "";
    if (!rejeitadosPorRomaneio.has(chave)) rejeitadosPorRomaneio.set(chave, []);
    rejeitadosPorRomaneio.get(chave).push(rejeitado);
  }

  const tom = importados.length === 0
    ? "error"
    : comPendencia.length || rejeitados.length || ignorados.length
      ? "warning"
      : "success";
  definirFeedback(element, "", tom);

  const resumoTexto = documentRef.createElement("p");
  resumoTexto.className = "csv-import-summary";
  const partes = [`${plural(importados.length, "romaneio importado", "romaneios importados")}`];
  if (comPendencia.length) partes.push(`${comPendencia.length} com pendências`);
  if (rejeitadosPorRomaneio.size) {
    partes.push(plural(rejeitadosPorRomaneio.size, "rejeitado", "rejeitados"));
  }
  if (ignorados.length) partes.push(plural(ignorados.length, "ignorado", "ignorados"));
  resumoTexto.textContent = `${partes.join(", ")}.`;
  element.append(resumoTexto);

  const lista = documentRef.createElement("ul");
  lista.className = "csv-import-report";
  const adicionar = (classe, titulo, detalhes) => {
    const linha = documentRef.createElement("li");
    linha.className = `csv-import-report-item ${classe}`;
    const nome = documentRef.createElement("strong");
    nome.textContent = titulo;
    linha.append(nome);
    if (detalhes.length === 1) {
      linha.append(` — ${detalhes[0]}`);
    } else if (detalhes.length > 1) {
      const sublista = documentRef.createElement("ul");
      for (const detalhe of detalhes) {
        const item = documentRef.createElement("li");
        item.textContent = detalhe;
        sublista.append(item);
      }
      linha.append(sublista);
    }
    lista.append(linha);
  };

  for (const item of importados) {
    const pendencias = item.pendencias || [];
    const itens = plural(Number(item.itens || 0), "item", "itens");
    adicionar(
      pendencias.length ? "is-pending" : "is-imported",
      `${item.romaneio}: importado (${itens})${pendencias.length ? " com pendências" : ""}`,
      pendencias,
    );
  }
  for (const [romaneio, motivos] of rejeitadosPorRomaneio) {
    adicionar(
      "is-rejected",
      `${romaneio || "Sem número"}: rejeitado`,
      motivos.map((motivo) => `linha ${motivo.linha}: ${motivo.motivo}`),
    );
  }
  for (const item of ignorados) {
    adicionar("is-ignored", `${item.romaneio}: ignorado`, [item.motivo || "já cadastrado"]);
  }
  if (lista.children.length) element.append(lista);
}

const ROTULOS_CAMPOS_PDF = {
  codigo: "Número do romaneio",
  data: "Data de carregamento",
  expedidor: "Expedidor",
  placa: "Placa do caminhão",
  motorista: "Motorista",
};

const sacas = (quantidade) =>
  `${Number(quantidade || 0).toLocaleString("pt-BR")} ${Number(quantidade) === 1 ? "saca" : "sacas"}`;

/**
 * Resumo da leitura do PDF em blocos: o que entrou no romaneio, os produtos
 * que ficaram de fora por não estarem cadastrados (código, nome e sacas) e os
 * campos que o operador precisa preencher. Usa textContent para não
 * interpretar dados do arquivo.
 */
export function renderizarResumoPdf(element, { itensImportados, itensForaDaBase, camposAusentes }, documentRef = document) {
  if (!element) return;
  const criar = (tag, classe, texto) => {
    const node = documentRef.createElement(tag);
    if (classe) node.className = classe;
    if (texto !== undefined) node.textContent = texto;
    return node;
  };
  const somar = (itens) => itens.reduce((total, item) => total + (Number(item.quantity) || 0), 0);
  const totalProdutos = itensImportados.length + itensForaDaBase.length;
  const sacasImportadas = somar(itensImportados);
  const sacasTotais = sacasImportadas + somar(itensForaDaBase);

  element.append(criar(
    "p",
    "pdf-import-title",
    itensForaDaBase.length
      ? `${itensImportados.length} de ${plural(totalProdutos, "produto entrou", "produtos entraram")} no romaneio · ${sacasImportadas.toLocaleString("pt-BR")} de ${sacas(sacasTotais)}`
      : `${plural(itensImportados.length, "produto entrou", "produtos entraram")} no romaneio · ${sacas(sacasImportadas)}`,
  ));

  if (itensForaDaBase.length) {
    const bloco = criar("section", "pdf-import-block is-unregistered");
    bloco.append(criar(
      "p",
      "pdf-import-block-title",
      `${plural(itensForaDaBase.length, "produto não cadastrado", "produtos não cadastrados")} — ${itensForaDaBase.length === 1 ? "ficou" : "ficaram"} fora do romaneio`,
    ));
    const tabela = criar("table", "pdf-import-unregistered");
    const cabecalho = criar("tr");
    for (const titulo of ["Código", "Produto", "Sacas"]) cabecalho.append(criar("th", "", titulo));
    tabela.append(cabecalho);
    for (const item of itensForaDaBase) {
      const linha = criar("tr");
      linha.append(
        criar("td", "", item.identifier || "—"),
        criar("td", "", item.description || "Sem descrição"),
        criar("td", "is-number", Number(item.quantity || 0).toLocaleString("pt-BR")),
      );
      tabela.append(linha);
    }
    // A lista rola dentro do aviso: muitos produtos fora da base não empurram
    // o formulário do romaneio para baixo.
    const rolagem = criar("div", "pdf-import-table-wrap");
    rolagem.append(tabela);
    bloco.append(rolagem);
    bloco.append(criar(
      "p",
      "pdf-import-hint",
      "Cadastre em Produtos e importe o PDF de novo, ou adicione o item à mão antes de cadastrar o romaneio.",
    ));
    element.append(bloco);
  }

  if (camposAusentes.length) {
    const bloco = criar("section", "pdf-import-block");
    bloco.append(criar("p", "pdf-import-block-title", "Preencha à mão — não encontrados no PDF"));
    bloco.append(criar("p", "", camposAusentes.join(" · ")));
    element.append(bloco);
  }

  element.append(criar(
    "p",
    "pdf-import-next",
    itensImportados.length
      ? "Confira os dados e clique em Cadastrar para criar o romaneio."
      : "Nenhum produto do PDF está cadastrado. Cadastre os produtos e importe o PDF de novo.",
  ));
}

export function bindPdfManifestImportForm({
  form,
  store,
  documentRef = document,
  renderManifestItem,
  formDataFactory = (target) => new FormData(target),
} = {}) {
  if (!form) return false;

  const feedback = documentRef.querySelector("#pdf-import-feedback");
  const showFeedback = (message, tone = "") => definirFeedback(feedback, message, tone);
  const titulo = documentRef.querySelector("[data-import-manual-title]");
  const dica = documentRef.querySelector("[data-import-manual-hint]");
  const tituloOriginal = titulo?.textContent || "";
  const dicaOriginal = dica?.textContent || "";
  nomeDoArquivo(form);

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    const button = form.querySelector("button.button");
    if (button) button.disabled = true;
    showFeedback("Lendo o PDF…");
    try {
      const respostaPdf = await store.importPdf(formDataFactory(form));
      const camposPdf = respostaPdf.fields || {};
      for (const [name, value] of Object.entries({
        number: camposPdf.codigo,
        scheduled_date: camposPdf.data_iso,
        plate: camposPdf.placa,
        expedidor: camposPdf.expedidor,
        driver_name: camposPdf.motorista,
      })) {
        const input = documentRef.querySelector(`#new-manifest-form [name="${name}"]`);
        if (input && value) input.value = value;
      }

      // Só entram no romaneio os itens que existem na base de produtos; os
      // demais são listados no aviso como não importados.
      const itensLidos = Array.isArray(respostaPdf.items) ? respostaPdf.items : [];
      const itensImportados = itensLidos.filter((item) => item.product_id);
      const itensForaDaBase = itensLidos.filter((item) => !item.product_id);
      const itensRomaneio = documentRef.querySelector("#manifest-items tbody");
      if (itensRomaneio && itensLidos.length > 0) {
        itensRomaneio.innerHTML = "";
        for (const item of itensImportados) {
          itensRomaneio.insertAdjacentHTML(
            "beforeend",
            renderManifestItem(store, item.product_id, item.quantity, item),
          );
        }
        if (itensImportados.length === 0) {
          itensRomaneio.insertAdjacentHTML("beforeend", renderManifestItem(store));
        }
      }

      const camposAusentes = (respostaPdf.missing || []).map((key) => ROTULOS_CAMPOS_PDF[key] || key);
      const tom = itensImportados.length === 0 && itensForaDaBase.length > 0
        ? "error"
        : itensForaDaBase.length || camposAusentes.length
          ? "warning"
          : "success";
      showFeedback("", tom);
      renderizarResumoPdf(feedback, { itensImportados, itensForaDaBase, camposAusentes }, documentRef);
      // Com itens do PDF já no formulário, a seção de baixo deixa de ser
      // "cadastro manual" e passa a ser a conferência do que foi importado; sem
      // itens (inclusive numa segunda importação), volta ao texto original.
      if (titulo) {
        titulo.textContent = itensImportados.length > 0 ? "Confira os dados importados do PDF" : tituloOriginal;
      }
      if (dica) {
        dica.textContent = itensImportados.length > 0
          ? "Revise os campos e os itens abaixo antes de clicar em Cadastrar."
          : dicaOriginal;
      }
    } catch (error) {
      showFeedback(error.message || "Não foi possível importar o PDF.", "error");
    } finally {
      if (button) button.disabled = false;
    }
  });

  return true;
}

export function bindCsvManifestImportForm({
  form,
  api,
  store,
  documentRef = document,
  formDataFactory = (target) => new FormData(target),
  carregarInstalacoes = () => {},
} = {}) {
  if (!form) return false;

  const feedback = documentRef.querySelector("#csv-import-feedback");
  const showFeedback = (message, tone = "") => definirFeedback(feedback, message, tone);
  nomeDoArquivo(form);
  // Dala/PC de destino opcional (2+ PCs); vai no FormData como installation_id.
  carregarInstalacoes(form, store);

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    const button = form.querySelector("button.button");
    if (button) button.disabled = true;
    showFeedback("Validando o CSV…");
    try {
      const response = await api.fetch("/api/importar_csv.php", {
        method: "POST",
        headers: store.csrfToken ? { "X-CSRF-Token": store.csrfToken } : {},
        body: formDataFactory(form),
      });
      const respostaCsv = await response.json();
      const resumo = respostaCsv?.data;
      const temResumo = resumo && Array.isArray(resumo.importados);
      if (!temResumo) {
        throw new Error(respostaCsv?.error || "Falha ao importar CSV.");
      }
      if (resumo.importados.length > 0) await store.loadManifests();
      renderizarRelatorioCsv(feedback, resumo, documentRef);
    } catch (error) {
      showFeedback(error.message || "Falha ao importar CSV.", "error");
    } finally {
      if (button) button.disabled = false;
    }
  });

  return true;
}
