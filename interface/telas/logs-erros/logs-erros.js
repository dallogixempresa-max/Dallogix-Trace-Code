import { esc, button } from "../../js/funcoes/html.js";
import { dataHora } from "../../js/funcoes/formato.js?v=202612040102";
import { pageHeader } from "../../js/funcoes/view.js?v=202612040102";

export function errorLogs(store) {
  const rows = store.state.errorLogs || [];
  const diagnostic = store.state.technicalDiagnostics || {};
  const queue = diagnostic.queue || {};
  const disk = diagnostic.disk || {};
  const devices = Array.isArray(diagnostic.devices)
    ? diagnostic.devices.filter((item) => String(item?.device_type || "").trim().toUpperCase() !== "CAMERA")
    : [];
  const commands = Array.isArray(diagnostic.commands) ? diagnostic.commands : [];
  const industrialPcs = Array.isArray(diagnostic.industrial_pcs) ? diagnostic.industrial_pcs : [];
  const dala = (item) => item?.equipment_name || item?.equipment_code || "";
  const withDala = (label, item) => dala(item) ? `${esc(label)}<br><small class="muted">${esc(dala(item))}</small>` : esc(label);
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
  const diskTitle = disk.scope !== "pc_industrial"
    ? "Disco do servidor"
    : Number(disk.pc_count) > 1
      ? `Menor disco livre entre ${Number(disk.pc_count)} PCs${disk.equipment_name ? ` (${esc(disk.equipment_name)})` : ""}`
      : "Disco do PC industrial";
  const pcStatusLabel = { ONLINE: "Online", OFFLINE: "Sem comunicação", ERRO: "Erro", DESCONHECIDO: "Sem sinal" };
  const industrialPcRows = industrialPcs.map((pc) => {
    const pcDisk = pc.disk || {};
    // A fila de cada PC fica só na seção "Sincronização dos PCs industriais".
    return `<tr><td>${esc(dala(pc) || "—")}<br><small class="muted">${esc(pc.name || "")}</small></td><td>${esc(pcStatusLabel[pc.status] || pc.status || "—")}</td><td>${esc(format(pc.last_seen_at))}</td><td>${pcDisk.free_percent == null ? "—" : `${esc(pcDisk.free_percent)}% livre`}</td><td>${esc(pc.version || "—")}</td></tr>`;
  }).join("");
  const industrialPcsSection = industrialPcs.length
    ? `<section class="panel reference-table-panel" data-status-region="technical-industrial-pcs"><h3>PCs industriais</h3><div class="table-wrap"><table><thead><tr><th>Dala / PC</th><th>Status</th><th>Último contato</th><th>Disco</th><th>Versão</th></tr></thead><tbody>${industrialPcRows}</tbody></table></div></section><br>`
    : "";
  const diskUsage = disk.used_bytes == null || disk.total_bytes == null
    ? "Dados de capacidade indisponíveis"
    : `${bytes(disk.used_bytes)} ocupados de ${bytes(disk.total_bytes)}`;
  const deviceRows = devices.length ? devices.map((item) => `<tr><td>${withDala(item.device_type, item)}</td><td>${item.active || 0} / ${item.total || 0}</td><td>${item.stale || 0}</td><td>${esc(format(item.last_seen_at))}</td></tr>`).join("") : '<tr><td colspan="4" class="empty-cell">Nenhum dispositivo registrado.</td></tr>';
  const commandRows = commands.length ? commands.map((item) => `<tr><td>${esc(format(item.requested_at))}</td><td><code>${esc(item.command)}</code>${dala(item) ? `<br><small class="muted">${esc(dala(item))}${item.origin === "PC" ? " · PC" : ""}</small>` : ""}</td><td>${esc(item.status)}</td><td>${esc(item.response_message || "—")}</td></tr>`).join("") : '<tr><td colspan="4" class="empty-cell">Nenhum comando recente.</td></tr>';
  const errorPagination = Number(pagination.pages) > 1
    ? `<nav class="table-pagination" aria-label="Paginação dos logs de erro"><span>${Number(pagination.total) || 0} registro(s) · página ${pagination.page} de ${pagination.pages}</span><div class="actions"><button class="button secondary small" data-action="error-logs-page" data-page="${Number(pagination.page) - 1}" type="button"${Number(pagination.page) <= 1 ? " disabled" : ""}>Anterior</button><button class="button secondary small" data-action="error-logs-page" data-page="${Number(pagination.page) + 1}" type="button"${Number(pagination.page) >= Number(pagination.pages) ? " disabled" : ""}>Próxima</button></div></nav>`
    : `<nav class="table-pagination" aria-label="Resumo dos logs de erro"><span>${Number(pagination.total) || 0} registro(s) · retenção automática: ${retentionDays} dias.</span></nav>`;
  const errorLogLimit = `<p class="muted">Esta lista mostra até 100 registros por página.</p>`;
  // Fila de sincronização: no Central, a fila de cada Dala vem do heartbeat do PC.
  const queueRecent = Array.isArray(diagnostic.queue_recent) ? diagnostic.queue_recent : [];
  const deadLetter = Array.isArray(diagnostic.dead_letter) ? diagnostic.dead_letter : [];
  const pcQueues = industrialPcs.map((pc) => pc.sync_queue).filter(Boolean);
  const syncPending = pcQueues.length ? pcQueues.reduce((total, item) => total + (Number(item.pending) || 0) + (Number(item.processing) || 0), 0) : (queue.pending || 0);
  const syncErrors = pcQueues.length ? pcQueues.reduce((total, item) => total + (Number(item.errors) || 0), 0) : (queue.errors || 0);
  const syncDead = pcQueues.reduce((total, item) => total + (Number(item.dead_letter) || 0), 0) + deadLetter.length;
  const pcRows = industrialPcs.map((pc) => {
    const item = pc.sync_queue;
    const dala = `<span class="dala-identidade"><strong>${esc(pc.equipment_name || pc.name || "PC industrial")}</strong><small>${esc(pc.equipment_code || pc.name || "")}</small></span>`;
    if (!item) return `<tr><td>${dala}</td><td>${esc(pc.status || "—")}</td><td>${esc(format(pc.last_seen_at))}</td><td colspan="4" class="muted">Versão do PC sem resumo da fila.</td></tr>`;
    const erro = item.last_remote_sync_error || item.last_error || "—";
    return `<tr><td>${dala}</td><td>${esc(pc.status || "—")}</td><td>${esc(format(pc.last_seen_at))}</td><td>${Number(item.pending) || 0} / ${Number(item.processing) || 0}</td><td>${Number(item.errors) || 0} · morta: ${Number(item.dead_letter) || 0}</td><td>${esc(format(item.oldest_at))}</td><td class="error-message-cell">${esc(erro)}</td></tr>`;
  }).join("");
  const pcSection = industrialPcs.length
    ? `<section class="panel reference-table-panel" data-status-region="technical-pc-sync"><h3>Sincronização dos PCs industriais</h3><p class="muted">Eventos de cada Dala aguardando envio ao Central, informados pelo PC a cada sinal de vida.</p><div class="table-wrap"><table><thead><tr><th>Dala</th><th>Status do PC</th><th>Último sinal</th><th>Pendentes / enviando</th><th>Falhas</th><th>Mais antigo</th><th>Último erro</th></tr></thead><tbody>${pcRows}</tbody></table></div></section><br>`
    : "";
  const queueRows = queueRecent.length
    ? queueRecent.map((item) => `<tr><td>${esc(format(item.created_at))}</td><td><code>${esc(item.aggregate_type)}</code> #${esc(item.aggregate_id)}</td><td>${esc(item.status)}</td><td>${Number(item.attempts) || 0}</td><td class="error-message-cell">${esc(item.last_error || "—")}</td></tr>`).join("")
    : '<tr><td colspan="5" class="empty-cell">Nenhum evento aguardando envio.</td></tr>';
  const deadRows = deadLetter.length
    ? deadLetter.map((item) => `<tr><td>${esc(format(item.moved_at))}</td><td><code>${esc(item.event_type)}</code> #${esc(item.aggregate_id)}</td><td>${Number(item.failed_attempts) || 0}</td><td class="error-message-cell">${esc(item.last_error || "—")}</td><td><div class="actions"><button class="button secondary small" data-action="dead-letter-requeue" data-id="${esc(item.id)}" type="button">Reenfileirar</button><button class="button secondary small" data-action="dead-letter-resolve" data-id="${esc(item.id)}" type="button">Marcar resolvido</button></div></td></tr>`).join("")
    : '<tr><td colspan="5" class="empty-cell">Nenhum evento na fila morta.</td></tr>';
  const queueSection = `<section class="panel reference-table-panel" data-status-region="technical-sync-queue"><h3>Fila de sincronização desta instalação</h3><p class="muted">Eventos mais antigos ainda não confirmados (até 20). Novas tentativas são automáticas.</p><div class="table-wrap"><table><thead><tr><th>Criado</th><th>Registro</th><th>Situação</th><th>Tentativas</th><th>Último erro</th></tr></thead><tbody>${queueRows}</tbody></table></div></section><br>
  <section class="panel reference-table-panel" data-status-region="technical-dead-letter"><h3>Fila morta</h3><p class="muted">Eventos que esgotaram as tentativas. Reenfileire para enviar de novo ou marque como resolvido informando o motivo.</p><div class="table-wrap"><table><thead><tr><th>Movido</th><th>Evento</th><th>Tentativas</th><th>Último erro</th><th>Ações</th></tr></thead><tbody>${deadRows}</tbody></table></div></section><br>`;
  return `${pageHeader("Sistema / diagnóstico", "Painel técnico", "Visão operacional para investigar banco, sincronização, dispositivos, comandos e espaço em disco.", button("Atualizar", "reload-error-logs", "secondary"))}
  <section class="grid three dashboard-metrics" data-status-region="technical-metrics"><div class="panel metric"><small>Banco</small><strong>${esc(diagnostic.database?.status || "—")}</strong></div><div class="panel metric"><small>Sincronização${pcQueues.length ? " dos PCs" : ""}</small><strong>${syncPending} pendente(s)</strong><span>${syncErrors} falha(s)${syncDead ? ` · ${syncDead} na fila morta` : ""} · nova tentativa automática</span></div><div class="panel metric"><small>${diskTitle}</small><strong>${disk.free_percent == null ? "—" : `${disk.free_percent}% livre`}</strong><span>${diskUsage}</span></div></section><br>
  ${installationsSection}${industrialPcsSection}${pcSection}${queueSection}
  <section class="panel reference-table-panel" data-status-region="technical-devices"><h3>Dispositivos e comunicação</h3><div class="table-wrap"><table><thead><tr><th>Tipo</th><th>Ativos</th><th>Sem sinal</th><th>Último heartbeat</th></tr></thead><tbody>${deviceRows}</tbody></table></div></section><br>
  <section class="panel reference-table-panel" data-status-region="technical-commands"><h3>Últimos comandos ao gateway</h3><p class="muted">Este resumo mostra os 10 mais recentes. O histórico completo, paginado e preservado pela rotina de retenção, fica no diagnóstico da Dala.</p><div class="table-wrap"><table><thead><tr><th>Solicitado</th><th>Comando</th><th>Status</th><th>Retorno</th></tr></thead><tbody>${commandRows}</tbody></table></div></section><br>
  <section class="panel compact-help"><strong>Proteção de dados</strong><p>Senhas, tokens, sessões e conteúdo de formulários não são armazenados neste histórico.</p></section><br>
  <section class="panel reference-table-panel" data-status-region="technical-errors"><div class="panel-heading"><div><h3>Erros registrados</h3><p class="muted">Inclui falhas do navegador, exceções PHP registradas, recusas de sincronização e transições OFFLINE/ERRO dos dispositivos. No servidor central também aparecem os erros enviados pelos PCs industriais de cada Dala (coluna Dala / PC). Os logs brutos do Docker, Nginx, MySQL e falhas ocorridas antes da resposta do Trace continuam nos próprios serviços.</p></div></div>${errorLogLimit}${errorPagination}<div class="table-wrap"><table class="error-logs-table"><thead><tr><th>Data</th><th>Origem</th><th>Rastreamento</th><th>Mensagem</th><th>Dala / PC</th><th>Empresa</th><th>Usuário</th></tr></thead><tbody>${rows.length ? rows.map((item) => `<tr><td>${esc(format(item.criado_em))}</td><td><code>${esc(item.origem)}</code></td><td>${rastreamento(item.contexto)}</td><td class="error-message-cell">${esc(item.mensagem)}</td><td>${origemPc(item.contexto)}</td><td>${esc(item.empresa || "Sistema")}</td><td>${esc(item.usuario || "—")}</td></tr>`).join("") : '<tr><td colspan="7" class="empty-cell">Nenhum registro encontrado neste histórico.</td></tr>'}</tbody></table></div></section>`;
}
