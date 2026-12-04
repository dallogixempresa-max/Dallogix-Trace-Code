import { esc, button } from "../../js/funcoes/html.js";
import { dataHora } from "../../js/funcoes/formato.js?v=202612040101";
import { pageHeader } from "../../js/funcoes/view.js?v=202612040101";

const ORIGENS = [["", "Central e PCs"], ["central", "Central"], ["pc", "PCs industriais"]];
const ROTULOS_RESUMO = {
  equipment_code: "Dala",
  number: "Número",
  romaneio_number: "Romaneio",
  plate: "Placa",
  status: "Status",
  state: "Estado",
  reason: "Motivo",
  command: "Comando",
  stop_reason: "Parada",
  result: "Resultado",
  resolution_note: "Observação",
  pdf_search_field: "Busca do PDF",
};

/** Trilha de auditoria da empresa (ações do Central e eventos de todas as Dalas). */
export function auditTrail(store) {
  const rows = Array.isArray(store.state.auditTrail) ? store.state.auditTrail : [];
  const filters = store.state.auditFilters || {};
  const pagination = store.state.auditTrailPagination || { page: 1, pages: 1, total: rows.length };
  const page = Number(pagination.page) || 1;
  const pages = Number(pagination.pages) || 1;
  const total = `${Number(pagination.total) || 0}${pagination.truncated ? "+" : ""}`;
  const origem = ORIGENS.map(([value, label]) => `<option value="${value}"${(filters.origin || "") === value ? " selected" : ""}>${label}</option>`).join("");
  const resumo = (summary) => {
    const entries = Object.entries(summary || {});
    return entries.length
      ? entries.map(([key, value]) => `<span>${esc(ROTULOS_RESUMO[key] || key)}: <strong>${esc(value)}</strong></span>`).join("<br>")
      : "—";
  };
  const usuario = (row) => row.user_name || row.user_email
    ? `${esc(row.user_name || row.user_email)}${row.user_name && row.user_email ? `<small>${esc(row.user_email)}</small>` : ""}`
    : row.origin === "pc" ? "PC industrial" : "Sistema";
  const body = rows.length
    ? rows.map((row) => `<tr><td>${esc(dataHora(row.created_at))}</td><td><code>${esc(row.action)}</code></td><td>${esc(row.entity_type || "—")}${row.entity_id ? ` #${esc(row.entity_id)}` : ""}</td><td>${usuario(row)}</td><td>${row.origin === "pc" ? "PC industrial" : "Central"}</td><td>${resumo(row.summary)}</td></tr>`).join("")
    : '<tr><td colspan="6" class="empty-cell">Nenhum registro encontrado para os filtros informados.</td></tr>';
  const nav = `<nav class="table-pagination" aria-label="Paginação da auditoria"><span>${esc(total)} registro(s) · página ${page} de ${pages}</span>${pages > 1 ? `<div class="actions"><button class="button secondary small" data-action="audit-page" data-page="${page - 1}" type="button"${page <= 1 ? " disabled" : ""}>Anterior</button><button class="button secondary small" data-action="audit-page" data-page="${page + 1}" type="button"${page >= pages ? " disabled" : ""}>Próxima</button></div>` : ""}</nav>`;
  return `${pageHeader("Sistema / auditoria", "Auditoria", "Quem fez o quê e quando, no Central e em todas as Dalas da empresa.", button("Atualizar", "audit-reload", "secondary"))}
<section class="panel filters"><form id="audit-filters"><div class="filter-grid">
<label>Data inicial<input name="from" type="date" value="${esc(filters.from || "")}" /></label>
<label>Data final<input name="to" type="date" value="${esc(filters.to || "")}" /></label>
<label>Ação<input name="action" placeholder="ROMANEIO_CANCELADO" value="${esc(filters.action || "")}" /></label>
<label>Usuário<input name="user" placeholder="Nome ou e-mail" value="${esc(filters.user || "")}" /></label>
<label>Registro<input name="entity_type" placeholder="romaneio" value="${esc(filters.entity_type || "")}" /></label>
<label>Nº do registro<input name="entity_id" inputmode="numeric" value="${esc(filters.entity_id || "")}" /></label>
<label>Dala<input name="equipment_code" placeholder="Código da Dala" value="${esc(filters.equipment_code || "")}" /></label>
<label>Origem<select name="origin">${origem}</select></label>
</div><div class="actions"><button class="button primary" data-action="audit-filter" type="button">Filtrar</button><button class="button secondary" data-action="audit-clear" type="button">Limpar</button></div></form></section><br>
<section class="panel reference-table-panel" data-status-region="audit-trail">${nav}<div class="table-wrap"><table><thead><tr><th>Data</th><th>Ação</th><th>Registro</th><th>Usuário</th><th>Origem</th><th>Detalhes</th></tr></thead><tbody>${body}</tbody></table></div></section>`;
}
