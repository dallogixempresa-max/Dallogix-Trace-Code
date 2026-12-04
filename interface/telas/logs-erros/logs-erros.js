import { esc, button } from "../../js/funcoes/html.js";
import { dataHora } from "../../js/funcoes/formato.js?v=202612030101";
import { pageHeader } from "../../js/funcoes/view.js?v=202612030101";

export function errorLogs(store) {
  const rows = store.state.errorLogs || [];
  const diagnostic = store.state.technicalDiagnostics || {};
  const queue = diagnostic.queue || {};
  const disk = diagnostic.disk || {};
  const devices = Array.isArray(diagnostic.devices)
    ? diagnostic.devices.filter((item) => String(item?.device_type || "").trim().toUpperCase() !== "CAMERA")
    : [];
  const commands = Array.isArray(diagnostic.commands) ? diagnostic.commands : [];
  const pagination = store.state.errorLogsPagination || { page: 1, per_page: 100, total: rows.length, pages: 1 };
  const retentionDays = Number.isInteger(Number(store.state.errorLogRetentionDays))
    ? Math.max(0, Number(store.state.errorLogRetentionDays))
    : 365;
  const format = (value) => value ? dataHora(value) : "—";
  const rastreamento = (value) => {
    try {
      const context = JSON.parse(String(value || "{}"));
      const ids = [context.correlation_id, context.upstream_correlation_id].filter(Boolean);
      return ids.length ? ids.map((id) => `<code>${esc(id)}</code>`).join("<br>") : "—";
    } catch {
      return "—";
    }
  };
  // Log enviado por um PC industrial: identifica a Dala/PC de origem.
  // Logs enviados pelo PC trazem `pc`; recusas de lote e falhas registradas no
  // Central por causa de um PC trazem os dados da instalação no nível de cima.
  // No próprio PC industrial, log local é "Este PC" (não "Central").
  const semOrigemPc = diagnostic.installation_mode === "local" ? "Este PC" : "Central";
  const origemPc = (value) => {
    try {
      const context = JSON.parse(String(value || "{}"));
      const nested = context?.pc && typeof context.pc === "object" ? context.pc : null;
      const pc = nested || (context && typeof context === "object"
        && (context.installation_id || context.installation_name || context.equipment_code) ? context : null);
      if (!pc) return semOrigemPc;
      const dala = [pc.equipment_code, pc.equipment_name].filter(Boolean).join(" · ");
      return [dala, pc.installation_name].filter(Boolean).map(esc).join("<br>")
        || (pc.installation_id ? `PC industrial #${esc(pc.installation_id)}` : "PC industrial");
    } catch {
      return semOrigemPc;
    }
  };
  const installations = Array.isArray(diagnostic.industrial_installations) ? diagnostic.industrial_installations : [];
  const count = (value) => Number.isFinite(Number(value)) ? Number(value) : 0;
  const installationRows = installations.map((item) => {
    const local = item.local_queue && typeof item.local_queue === "object" ? item.local_queue : null;
    const situacao = item.access_blocked ? "Bloqueado" : !item.activated ? "Não ativado" : item.stale ? "Parado (sem sinal)" : (item.status || "—");
    const central = item.central_pending == null ? "—" : `${count(item.central_pending)} pendente(s)`;
    const pcQueue = local
      ? `${count(local.pending)} pendente(s) · ${count(local.errors)} com erro · ${count(local.dead_letter)} na fila morta`
      : "Sem resumo enviado";
    const lastError = local ? (local.last_sync_error || local.last_error || "—") : "—";
    const dala = [item.equipment_code, item.equipment_name].filter(Boolean).join(" · ") || "Sem Dala";
    return `<tr><td>${esc(dala)}<br><small>${esc(item.name || "")}</small></td><td>${esc(situacao)}<br><small>${esc(format(item.last_seen_at))}</small></td><td>${esc(central)}</td><td>${esc(pcQueue)}${local?.oldest_at ? `<br><small>mais antigo: ${esc(format(local.oldest_at))}</small>` : ""}</td><td class="error-message-cell">${esc(lastError)}</td></tr>`;
  }).join("");
  const installationsSection = installations.length
    ? `<section class="panel reference-table-panel" data-status-region="technical-installations"><h3>PCs industriais por Dala</h3><p class="muted">Fila do Central ainda não recebida por cada PC e a fila de envio do próprio PC. PC bloqueado ou parado não segura a fila dos demais.</p><div class="table-wrap"><table><thead><tr><th>Dala / PC</th><th>Situação</th><th>Central → PC</th><th>Fila do PC → Central</th><th>Último erro</th></tr></thead><tbody>${installationRows}</tbody></table></div></section><br>`
    : "";
  const bytes = (value) => {
    const amount = Number(value);
    if (!Number.isFinite(amount) || amount < 0) return "—";
    const units = ["B", "KB", "MB", "GB", "TB"];
    const unit = Math.min(Math.floor(Math.log(Math.max(amount, 1)) / Math.log(1024)), units.length - 1);
    const scaled = amount / (1024 ** unit);
    return `${scaled >= 10 || unit === 0 ? Math.round(scaled) : scaled.toFixed(1)} ${units[unit]}`;
  };
  const diskTitle = disk.scope === "pc_industrial" ? "Disco do PC industrial" : "Disco do servidor";
  const diskUsage = disk.used_bytes == null || disk.total_bytes == null
    ? "Dados de capacidade indisponíveis"
    : `${bytes(disk.used_bytes)} ocupados de ${bytes(disk.total_bytes)}`;
  const deviceRows = devices.length ? devices.map((item) => `<tr><td>${esc(item.device_type)}</td><td>${item.active || 0} / ${item.total || 0}</td><td>${item.stale || 0}</td><td>${esc(format(item.last_seen_at))}</td></tr>`).join("") : '<tr><td colspan="4" class="empty-cell">Nenhum dispositivo registrado.</td></tr>';
  const commandRows = commands.length ? commands.map((item) => `<tr><td>${esc(format(item.requested_at))}</td><td><code>${esc(item.command)}</code></td><td>${esc(item.status)}</td><td>${esc(item.response_message || "—")}</td></tr>`).join("") : '<tr><td colspan="4" class="empty-cell">Nenhum comando recente.</td></tr>';
  const errorPagination = Number(pagination.pages) > 1
    ? `<nav class="table-pagination" aria-label="Paginação dos logs de erro"><span>${Number(pagination.total) || 0} registro(s) · página ${pagination.page} de ${pagination.pages}</span><div class="actions"><button class="button secondary small" data-action="error-logs-page" data-page="${Number(pagination.page) - 1}" type="button"${Number(pagination.page) <= 1 ? " disabled" : ""}>Anterior</button><button class="button secondary small" data-action="error-logs-page" data-page="${Number(pagination.page) + 1}" type="button"${Number(pagination.page) >= Number(pagination.pages) ? " disabled" : ""}>Próxima</button></div></nav>`
    : `<nav class="table-pagination" aria-label="Resumo dos logs de erro"><span>${Number(pagination.total) || 0} registro(s) · retenção automática: ${retentionDays} dias.</span></nav>`;
  const errorLogLimit = `<p class="muted">Esta lista mostra até 100 registros por página.</p>`;
  return `${pageHeader("Sistema / diagnóstico", "Painel técnico", "Visão operacional para investigar banco, sincronização, dispositivos, comandos e espaço em disco.", button("Atualizar", "reload-error-logs", "secondary"))}
  <section class="grid three dashboard-metrics" data-status-region="technical-metrics"><div class="panel metric"><small>Banco</small><strong>${esc(diagnostic.database?.status || "—")}</strong></div><div class="panel metric"><small>Sincronização</small><strong>${queue.pending || 0} pendente(s)</strong><span>${queue.errors || 0} falha(s) · nova tentativa automática</span></div><div class="panel metric"><small>${diskTitle}</small><strong>${disk.free_percent == null ? "—" : `${disk.free_percent}% livre`}</strong><span>${diskUsage}</span></div></section><br>
  ${installationsSection}<section class="panel reference-table-panel" data-status-region="technical-devices"><h3>Dispositivos e comunicação</h3><div class="table-wrap"><table><thead><tr><th>Tipo</th><th>Ativos</th><th>Sem sinal</th><th>Último heartbeat</th></tr></thead><tbody>${deviceRows}</tbody></table></div></section><br>
  <section class="panel reference-table-panel" data-status-region="technical-commands"><h3>Últimos comandos ao gateway</h3><p class="muted">Este resumo mostra os 10 mais recentes. O histórico completo, paginado e preservado pela rotina de retenção, fica no diagnóstico da Dala.</p><div class="table-wrap"><table><thead><tr><th>Solicitado</th><th>Comando</th><th>Status</th><th>Retorno</th></tr></thead><tbody>${commandRows}</tbody></table></div></section><br>
  <section class="panel compact-help"><strong>Proteção de dados</strong><p>Senhas, tokens, sessões e conteúdo de formulários não são armazenados neste histórico.</p></section><br>
  <section class="panel reference-table-panel" data-status-region="technical-errors"><div class="panel-heading"><div><h3>Erros registrados</h3><p class="muted">Inclui falhas do navegador, exceções PHP registradas, recusas de sincronização e transições OFFLINE/ERRO dos dispositivos. No servidor central também aparecem os erros enviados pelos PCs industriais de cada Dala (coluna Dala / PC). Os logs brutos do Docker, Nginx, MySQL e falhas ocorridas antes da resposta do Trace continuam nos próprios serviços.</p></div></div>${errorLogLimit}${errorPagination}<div class="table-wrap"><table class="error-logs-table"><thead><tr><th>Data</th><th>Origem</th><th>Rastreamento</th><th>Mensagem</th><th>Dala / PC</th><th>Empresa</th><th>Usuário</th></tr></thead><tbody>${rows.length ? rows.map((item) => `<tr><td>${esc(format(item.criado_em))}</td><td><code>${esc(item.origem)}</code></td><td>${rastreamento(item.contexto)}</td><td class="error-message-cell">${esc(item.mensagem)}</td><td>${origemPc(item.contexto)}</td><td>${esc(item.empresa || "Sistema")}</td><td>${esc(item.usuario || "—")}</td></tr>`).join("") : '<tr><td colspan="7" class="empty-cell">Nenhum registro encontrado neste histórico.</td></tr>'}</tbody></table></div></section>`;
}
