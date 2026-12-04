import { button, esc } from "../../js/funcoes/html.js";
import { data, numero } from "../../js/funcoes/formato.js?v=202612040101";
import { agora } from "../../js/funcoes/relogio.js?v=202612040101";
import { rotuloComando, rotuloEstado, rotuloStatusComando, rotuloStatusRomaneio } from "../../js/funcoes/rotulos.js?v=202612040101";
import {
  pageHeader,
  manifestsTable,
  statuses,
} from "../../js/funcoes/view.js?v=202612040101";

const STATUS_OPTIONS = [
  ["", "Todos os status"],
  ["IMPORTADO", "Importado"],
  ["AGUARDANDO", "Aguardando"],
  ["EM_ANDAMENTO", "Em andamento"],
  ["FINALIZADO", "Finalizado"],
  ["CANCELADO", "Cancelado"],
];

function equipmentLabel(store) {
  return store.state.equipmentCode && store.state.equipmentCode !== "—"
    ? store.state.equipmentCode
    : store.state.equipments?.[0]?.equipment_code || "Esteira";
}

/** [romaneios] Filtro por Dala/PC de destino, só com 2 ou mais PCs (central). */
function installationFilter(store, filters) {
  const installations = (Array.isArray(store.state.installations) ? store.state.installations : [])
    .filter((inst) => inst && !inst.archived);
  if (installations.length < 2) return "";
  const current = String(filters.installation_id || "");
  const option = (value, label) => `<option value="${esc(value)}"${current === String(value) ? " selected" : ""}>${esc(label)}</option>`;
  return `<label>Dala/PC de destino<select name="installation_id">${option("", "Todos")}${option("none", "Sem PC fixo")}${installations
    .map((inst) => option(inst.id, `${inst.name || `PC ${inst.id}`}${inst.equipment_name ? ` — ${inst.equipment_name}` : ""}`))
    .join("")}</select></label>`;
}

export function manifests(store) {
  const filters = store.state.manifestFilters || {};
  const options = STATUS_OPTIONS.map(
    ([value, label]) =>
      `<option value="${value}"${filters.status === value ? " selected" : ""}>${label}</option>`,
  ).join("");
  const canCreate = ["ADMIN_EMPRESA", "SUPERVISOR"].includes(store.state.userRole);
  const meta = store.state.manifestMeta || {};
  const currentPage = Number(meta.page || 1);
  const pages = Number(meta.pages || 0);
  const pagination = pages > 1
    ? `<nav class="table-pagination" aria-label="Paginação de romaneios"><span>${numero(meta.total)} romaneio(s) · página ${currentPage} de ${pages}</span><div class="actions"><button class="button secondary small" data-action="manifest-page" data-page="${currentPage - 1}" type="button" ${currentPage <= 1 ? "disabled" : ""}>Anterior</button><button class="button secondary small" data-action="manifest-page" data-page="${currentPage + 1}" type="button" ${currentPage >= pages ? "disabled" : ""}>Próxima</button></div></nav>`
    : "";
  const actionFeedback = store.state.manifestActionFeedback;
  const actionFeedbackRole = actionFeedback?.type === "error" ? "alert" : "status";
  const actionFeedbackHtml = actionFeedback?.message
    ? `<p class="form-feedback manifest-action-feedback${actionFeedbackRole === "alert" ? " is-error" : ""}" data-manifest-action-feedback role="${actionFeedbackRole}" aria-live="${actionFeedbackRole === "alert" ? "assertive" : "polite"}">${esc(actionFeedback.message)}</p>`
    : "";
  return `${pageHeader("Operação", "Romaneios", "Consulte os carregamentos e abra uma operação.", canCreate ? button("Novo romaneio", "new-manifest") : "")}
${actionFeedbackHtml}
<div class="filter-toolbar"><button class="button secondary filter-toggle" data-action="toggle-manifest-filters" aria-expanded="true" aria-controls="manifest-filters-panel" type="button">Filtros de pesquisa</button></div>
<section class="panel filters" id="manifest-filters-panel"><form id="manifest-filters"><div class="filter-grid">
<label>Data inicial<input name="date_from" type="date" value="${esc(filters.date_from || "")}" /></label>
<label>Data final<input name="date_to" type="date" value="${esc(filters.date_to || "")}" /></label>
<label>Código do romaneio<input name="number" value="${esc(filters.number || "")}" /></label>
<label>Expedidor<input name="expedidor" value="${esc(filters.expedidor || "")}" /></label>
<label>Status<select name="status">${options}</select></label>${installationFilter(store, filters)}
</div></form></section><br><div data-status-region="manifest-list">${manifestsTable(store.manifests)}${pagination}</div>`;
}

// Detalhe do romaneio (tela Visualizar).
