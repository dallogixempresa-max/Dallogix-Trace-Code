import { dataHora, numero } from "../../js/funcoes/formato.js?v=202612040101";
import { button, esc } from "../../js/funcoes/html.js";
import { rotuloComando, rotuloEstado, rotuloEvento, rotuloStatusComando } from "../../js/funcoes/rotulos.js";
import { pageHeader, physicalStateBadge } from "../../js/funcoes/view.js?v=202612040101";
import { estadoCarregando, estadoErro } from "../../js/componentes/estados.js?v=202612040101";

function dalaStatusCell(equipment) {
  return `<div class="dala-status" data-equipment-id="${equipment.id}"><span class="status-dot unknown" aria-hidden="true"></span><span class="dala-status-label unknown" role="status" aria-label="Verificando comunicação do CLP" title="Verificando comunicação do CLP">—</span></div>`;
}

function dalaReferenceActions(equipment, canManage, canDelete) {
  const actions = [
    `<button data-action="view-dala" data-id="${equipment.id}" type="button">Visualizar</button>`,
    canManage ? `<button data-action="edit-dala" data-id="${equipment.id}" type="button">Editar</button>` : "",
  ].filter(Boolean);
  const deleteAction = canDelete
    ? `<button class="dala-action-v2 danger dala-delete-action" data-action="delete-dala" data-id="${equipment.id}" data-name="${esc(equipment.name)}" type="button" aria-label="Excluir Dala ${esc(equipment.name)}" title="Excluir Dala"><svg aria-hidden="true" viewBox="0 0 16 16" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M3 4h10M6 4V2.75A.75.75 0 0 1 6.75 2h2.5a.75.75 0 0 1 .75.75V4M4.5 4.5l.55 8.1a1 1 0 0 0 1 .93h3.9a1 1 0 0 0 1-.93l.55-8.1M6.5 7v4M9.5 7v4" /></svg>Excluir</button>`
    : "";
  return `<div class="dala-actions-v2">${actions.map((item) => item.replace("<button ", '<button class="dala-action-v2" ')).join("")}${deleteAction}</div>`;
}

// Dalas/PCs: PCs industriais da empresa para o administrador (Central).
// Criar PC e gerar código de ativação continuam com a Master.
function industrialPcStatus(installation) {
  if (installation.archived) return ["Arquivado", "archived"];
  const activated = Boolean(installation.activated || installation.activated_at);
  if (installation.access_blocked) return [activated ? "Acesso bloqueado" : "Ativação bloqueada", "blocked"];
  if (!activated) return ["Pendente de ativação", "pending"];
  const statuses = { ONLINE: ["Online", "online"], OFFLINE: ["Offline", "offline"], ERRO: ["Com erro", "error"] };
  return statuses[String(installation.status || "").toUpperCase()] || ["Sem sinal", "unknown"];
}

function industrialPcDisk(installation) {
  const disk = installation.pc_details?.disk || {};
  const percent = Number(disk.free_percent);
  return Number.isFinite(percent) && percent >= 0 && percent <= 100
    ? `${percent.toLocaleString("pt-BR", { maximumFractionDigits: 1 })}% livre`
    : "Sem leitura";
}

export function industrialPcsSection(store) {
  const installations = store.state.industrialInstallations || [];
  const equipmentOptions = store.state.industrialEquipmentOptions || [];
  const error = store.state.industrialInstallationsError || "";
  const row = (installation) => {
    const id = Number(installation.id);
    const name = esc(installation.name);
    const [status, statusClass] = industrialPcStatus(installation);
    const activated = Boolean(installation.activated || installation.activated_at);
    const blocked = Boolean(installation.access_blocked);
    const archived = Boolean(installation.archived);
    const hasDala = Boolean(installation.equipment_id);
    // PC ativado mantém a Dala local: só pode voltar para a Dala de mesmo
    // identificador (outra travaria a sincronização dele).
    const localCode = activated && !hasDala ? String(installation.local_equipment_code || "") : "";
    const freeDalas = equipmentOptions.filter((equipment) => !equipment.industrial_pc_id
      && (!localCode || String(equipment.equipment_code) === localCode));
    const localNote = localCode && !archived
      ? `<small class="industrial-pc-local-dala">Dala local do PC: <code>${esc(localCode)}</code>. Ele só pode ser vinculado à Dala com esse identificador.</small>`
      : "";
    const dala = hasDala
      ? `<strong>${esc(installation.equipment_name || "Dala")}</strong>${installation.equipment_code ? ` <code>${esc(installation.equipment_code)}</code>` : ""}`
      : `<span>Sem Dala</span>${localNote}`;
    const linkControl = !hasDala && !archived && !blocked && freeDalas.length
      ? `<form class="industrial-pc-link-form" data-installation-id="${id}"><select name="equipment_id" aria-label="Dala do PC ${name}" required><option value="">Selecione uma Dala</option>${freeDalas.map((equipment) => `<option value="${Number(equipment.id)}">${esc(equipment.name)} · ${esc(equipment.equipment_code)}</option>`).join("")}</select><button class="dala-action-v2" data-action="link-industrial-pc-dala" type="button">Vincular Dala</button></form>`
      : "";
    const actions = [
      `<button class="dala-action-v2" data-action="rename-industrial-pc" data-id="${id}" data-name="${name}" type="button">Renomear</button>`,
      hasDala ? `<button class="dala-action-v2" data-action="unlink-industrial-pc-dala" data-id="${id}" data-name="${name}" type="button">Desvincular Dala</button>` : "",
      archived ? "" : `<button class="dala-action-v2" data-action="toggle-industrial-pc-access" data-id="${id}" data-name="${name}" data-activated="${activated}" data-blocked="${!blocked}" type="button">${blocked ? "Liberar acesso" : "Bloquear acesso"}</button>`,
    ].filter(Boolean).join("");
    return `<div class="dala-grid-row-v2 industrial-pc-row" role="row" data-installation-id="${id}">
<div class="dala-grid-cell-v2" data-label="PC industrial" role="cell"><strong>${name}</strong></div>
<div class="dala-grid-cell-v2" data-label="Status" role="cell"><span class="industrial-pc-status is-${statusClass}" data-installation-status="${id}">${esc(status)}</span></div>
<div class="dala-grid-cell-v2" data-label="Última comunicação" role="cell">${esc(installation.last_seen_at ? dataHora(installation.last_seen_at) : "Ainda não se conectou")}</div>
<div class="dala-grid-cell-v2" data-label="Dala" role="cell">${dala}${linkControl}</div>
<div class="dala-grid-cell-v2" data-label="Armazenamento" role="cell">${esc(industrialPcDisk(installation))}</div>
<div class="dala-grid-cell-v2" data-label="Ações" role="cell"><div class="dala-actions-v2">${actions}</div></div>
</div>`;
  };
  const body = error && !installations.length
    ? `<p class="form-feedback" role="status">${esc(error)}</p>`
    : `<div class="dalas-grid-v2 industrial-pcs-grid" role="table"><div class="dala-grid-head-v2" role="row">${["PC industrial", "Status", "Última comunicação", "Dala", "Armazenamento", "Ações"].map((label) => `<div role="columnheader">${label}</div>`).join("")}</div>${installations.length ? installations.map(row).join("") : '<div class="dala-empty-v2" role="row"><div role="cell">Nenhum PC industrial cadastrado. A Master cadastra o PC e gera o código de ativação.</div></div>'}</div>`;
  return `<section class="dalas-screen-v2 industrial-pcs-section" aria-labelledby="industrial-pcs-title"><div class="dalas-header-v2"><h2 id="industrial-pcs-title">PCs industriais</h2></div><div data-status-region="industrial-pcs">${body}</div></section>`;
}

export function dalas(store) {
  const rows = store.state.equipments || [];
  const loadError = store.state.equipmentsError && rows.length === 0
    ? store.state.equipmentsError
    : "";
  const loading = !store.state.equipmentsLoaded || store.state.equipmentsLoading;
  const open = store.state.dalaFormOpen;
  const hasIndustrialPc = rows.some((equipment) => "industrial_pc_name" in equipment);
  const canDelete = store.state.userRole === "ADMIN_EMPRESA";
  const canManage = store.state.userRole === "ADMIN_EMPRESA";
  if (open) {
    return `<div class="dala-create-screen"><div class="title-row has-back"><button class="button secondary page-back" data-action="toggle-dala-form" type="button">← Voltar</button><div><h2>Nova Dala</h2><p>Cadastre a comunicação da Dala com o CLP e o gateway.</p></div></div>
<section class="panel dala-create-panel"><form id="dala-create-form"><div class="grid one">
<label>Nome da Dala<input name="name" autocomplete="off" required /></label>
<label>Identificador<input name="equipment_code" autocomplete="off" required pattern="[A-Za-z0-9_-]{1,30}" title="Letras, números, hífen ou underscore (máx. 30)" /><small>Use letras, números, hífen ou underscore. Máximo de 30 caracteres.</small></label>
<label>Endereço do CLP (IP ou nome)<input name="plc_ip" autocomplete="off" required /></label>
<label>Porta do CLP<input name="plc_port" type="number" min="1" max="65535" required /></label>
</div><p class="form-feedback" data-form-feedback role="status" aria-live="polite" hidden></p><div class="actions">${button("Cadastrar Dala", "submit-dala")}</div></form></section></div>`;
  }
  const cells = (equipment) => `<div class="dala-grid-row-v2 ${hasIndustrialPc ? "has-industrial-pc" : ""}" role="row">
<div class="dala-grid-cell-v2" data-label="Nome" role="cell"><strong>${esc(equipment.name)}</strong></div>
<div class="dala-grid-cell-v2" data-label="Identificador" role="cell"><code>${esc(equipment.equipment_code)}</code></div>
${hasIndustrialPc ? `<div class="dala-grid-cell-v2" data-label="PC industrial" role="cell">${equipment.industrial_pc_name ? `<div class="dala-industrial-pc-info"><strong>${esc(equipment.industrial_pc_name)}</strong>${equipment.industrial_pc_status ? `<small>${esc(equipment.industrial_pc_status)}${equipment.industrial_pc_last_seen_at ? ` · ${esc(dataHora(equipment.industrial_pc_last_seen_at))}` : ""}</small>` : ""}</div>` : "<span>Não vinculado</span>"}</div>` : ""}
<div class="dala-grid-cell-v2" data-label="IP do CLP" role="cell">${esc(equipment.plc_ip || "—")}</div>
<div class="dala-grid-cell-v2" data-label="Porta do CLP" role="cell">${esc(equipment.plc_port || "—")}</div>
<div class="dala-grid-cell-v2" data-label="Status" role="cell">${dalaStatusCell(equipment)}</div>
<div class="dala-grid-cell-v2" data-label="Ações" role="cell">${dalaReferenceActions(equipment, canManage, canDelete)}</div>
</div>`;
  const content = loading
    ? estadoCarregando("Carregando Dalas…", { className: "dala-loading" })
    : loadError
    ? estadoErro("Não foi possível carregar as Dalas", loadError, { label: "Tentar novamente", acao: "reload-dalas" }, { className: "dala-load-error" })
    : `<div class="dalas-grid-v2 ${hasIndustrialPc ? "has-industrial-pc" : ""}" role="table"><div class="dala-grid-head-v2 ${hasIndustrialPc ? "has-industrial-pc" : ""}" role="row">${["Nome", "Identificador", ...(hasIndustrialPc ? ["PC industrial"] : []), "IP do CLP", "Porta do CLP", "Status", "Ações"].map((label) => `<div role="columnheader">${label}</div>`).join("")}</div>${rows.length ? rows.map(cells).join("") : '<div class="dala-empty-v2" role="row"><div role="cell">Nenhuma Dala cadastrada.</div></div>'}</div>`;
  // A coluna "PC industrial" só vem na lista do Central (e o PC local não tem
  // PCs industriais cadastrados): a seção de PCs fica fora do PC local.
  const hasCompanyPcs = (store.state.industrialInstallations || []).length > 0;
  const pcsSection = canManage && (hasIndustrialPc || hasCompanyPcs) && !loading && !loadError
    ? industrialPcsSection(store)
    : "";
  return `<section class="dalas-screen-v2" aria-labelledby="dalas-title"><div class="dalas-header-v2"><h2 id="dalas-title">Dalas</h2>${canManage ? button("Nova dala", "toggle-dala-form", "primary") : ""}</div><div data-status-region="dala-list">${content}</div></section>${pcsSection}`;
}

// Tela Visualizar Dala: cartões com dados cadastrais e status de comunicação.
