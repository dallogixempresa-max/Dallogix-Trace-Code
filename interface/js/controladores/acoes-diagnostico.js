/**
 * Encaminha ações de sincronização e diagnóstico sem misturar essas rotas
 * com navegação ou comandos operacionais da Dala.
 */
export function criarTratadorAcoesDiagnostico({
  store,
  render,
  notificar,
  solicitarTexto,
}) {
  async function recarregarPainelMaster() {
    try {
      await Promise.all([store.loadCompanies(), store.loadErrorLogs()]);
      render();
    } catch (error) {
      notificar(error.message || "Não foi possível atualizar a visão geral.");
    }
  }

  async function recarregarHistoricoComandos(node) {
    try {
      await store.loadDalaCommandHistory(node.dataset.id);
      render();
    } catch (error) {
      notificar(error.message);
    }
  }

  async function selecionarPaginaHistoricoComandos(node) {
    try {
      await store.loadDalaCommandHistory(node.dataset.id, node.dataset.page);
      render();
    } catch (error) {
      notificar(error.message);
    }
  }

  async function selecionarPaginaLogs(node) {
    try {
      await store.loadErrorLogs(node.dataset.page);
      render();
    } catch (error) {
      notificar(error.message);
    }
  }

  async function recarregarDiagnosticos() {
    try {
      await Promise.all([
        store.loadErrorLogs(1),
        store.loadTechnicalDiagnostics(),
      ]);
      render();
    } catch (error) {
      notificar(error.message);
    }
  }

  async function tratarFilaMorta(node, acao) {
    const id = node.dataset.id;
    if (!id || typeof solicitarTexto !== "function") return;
    const observacao = await solicitarTexto(
      acao === "requeue"
        ? "O evento volta para a fila de sincronização. Descreva o motivo."
        : "O evento sai da fila morta sem ser reenviado. Descreva a resolução.",
      {
        titulo: acao === "requeue" ? "Reenfileirar evento" : "Marcar evento como resolvido",
        confirmar: acao === "requeue" ? "Reenfileirar" : "Marcar resolvido",
        multilinha: true,
        obrigatorio: true,
      },
    );
    if (!observacao || !String(observacao).trim()) return;
    try {
      await store.obterServicoObservabilidade().tratarFilaMorta(id, acao, String(observacao).trim().slice(0, 1000));
      await store.loadTechnicalDiagnostics();
      render();
      notificar(acao === "requeue" ? "Evento reenfileirado." : "Evento marcado como resolvido.");
    } catch (error) {
      notificar(error.message);
    }
  }

  const CAMPOS_FILTRO_AUDITORIA = ["from", "to", "action", "user", "entity_type", "entity_id", "equipment_code", "origin"];

  async function carregarAuditoria(filtros, pagina = 1) {
    try {
      await store.loadAuditTrail(filtros, pagina);
      render();
    } catch (error) {
      notificar(error.message);
    }
  }

  function filtrosDoFormulario(node) {
    const form = node.closest?.("form") || node.ownerDocument?.getElementById?.("audit-filters");
    const filtros = {};
    for (const campo of CAMPOS_FILTRO_AUDITORIA) {
      const valor = form?.elements?.namedItem?.(campo)?.value;
      if (valor !== undefined && String(valor).trim() !== "") filtros[campo] = String(valor).trim();
    }
    return filtros;
  }

  return function tratarAcaoDiagnostico(action, node) {
    switch (action) {
      case "audit-filter":
        return carregarAuditoria(filtrosDoFormulario(node), 1);
      case "audit-clear":
        return carregarAuditoria({}, 1);
      case "audit-page":
        return carregarAuditoria(store.state.auditFilters || {}, Number(node.dataset.page) || 1);
      case "audit-reload":
        return carregarAuditoria(store.state.auditFilters || {}, store.state.auditTrailPagination?.page || 1);
      case "dead-letter-requeue":
        return tratarFilaMorta(node, "requeue");
      case "dead-letter-resolve":
        return tratarFilaMorta(node, "resolve");
      case "reload-master-home":
        return recarregarPainelMaster();
      case "reload-dala-diagnostics":
        return recarregarHistoricoComandos(node);
      case "dala-command-page":
        return selecionarPaginaHistoricoComandos(node);
      case "error-logs-page":
        return selecionarPaginaLogs(node);
      case "reload-error-logs":
        return recarregarDiagnosticos();
      default:
        return false;
    }
  };
}
