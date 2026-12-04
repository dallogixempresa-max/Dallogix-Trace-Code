import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";
import { dalas } from "../interface/telas/dalas/dalas.js";
import { criarCarregadorPaginas } from "../interface/js/controladores/carregador-paginas.js";
import { criarTratadorAcoesAdministracao } from "../interface/js/controladores/acoes-administracao.js";

const equipments = [
  { id: 1, name: "Dala A", equipment_code: "dala_a", plc_ip: "10.0.0.2", plc_port: 502, industrial_pc_name: "PC-A", industrial_pc_id: 11, industrial_pc_status: "ONLINE" },
];
const installations = [
  { id: 11, name: "PC-A", equipment_id: 1, equipment_name: "Dala A", equipment_code: "dala_a", activated: true, status: "ONLINE", last_seen_at: null, access_blocked: false, archived: false, pc_details: { disk: { free_bytes: 1, total_bytes: 2, free_percent: 3.5 } } },
  { id: 12, name: "PC-B <sem Dala>", equipment_id: null, activated: true, status: "DESCONHECIDO", access_blocked: false, archived: false },
  { id: 13, name: "PC-C", equipment_id: null, activated: true, status: "DESCONHECIDO", access_blocked: true, archived: false },
  { id: 14, name: "PC-D", equipment_id: null, activated: false, status: "DESCONHECIDO", access_blocked: false, archived: true },
];

function store(overrides = {}) {
  return {
    state: {
      userRole: "ADMIN_EMPRESA",
      equipments,
      equipmentsLoaded: true,
      industrialInstallations: installations,
      industrialEquipmentOptions: [{ id: 1, name: "Dala A", equipment_code: "dala_a", industrial_pc_id: 11 }, { id: 2, name: "Dala B", equipment_code: "dala_b", industrial_pc_id: null }],
      ...overrides,
    },
  };
}

test("o admin da empresa vê todos os PCs industriais na tela de Dalas", () => {
  const html = dalas(store());
  assert.match(html, /PCs industriais/);
  for (const name of ["PC-A", "PC-C", "PC-D"]) assert.match(html, new RegExp(name));
  assert.match(html, /PC-B &lt;sem Dala&gt;/, "nome do PC precisa ser escapado");
  assert.match(html, /Sem Dala/);
  assert.match(html, /Acesso bloqueado/);
  assert.match(html, /Arquivado/);
  assert.match(html, /3,5% livre/);
  assert.match(html, /data-action="rename-industrial-pc" data-id="11"/);
  assert.match(html, /data-action="unlink-industrial-pc-dala" data-id="11"/);
  assert.match(html, /data-installation-id="12"[\s\S]*data-action="link-industrial-pc-dala"/);
  assert.match(html, /<option value="2">Dala B · dala_b<\/option>/);
  assert.doesNotMatch(html, /<option value="1">/, "Dala já vinculada não pode ser oferecida a outro PC");
  assert.match(html, /data-action="toggle-industrial-pc-access" data-id="13"[^>]*data-blocked="false"/);
  assert.doesNotMatch(html, /generate-industrial-pc-code|archive-industrial-pc|delete-industrial-pc/, "ações comerciais continuam da Master");
});

test("PC ativado desvinculado só recebe a Dala de mesmo identificador da sua Dala local", () => {
  const html = dalas(store({
    industrialInstallations: [
      { id: 21, name: "PC-A", equipment_id: null, activated: true, local_equipment_code: "dala_a", status: "ONLINE", access_blocked: false, archived: false },
    ],
    industrialEquipmentOptions: [
      { id: 1, name: "Dala A", equipment_code: "dala_a", industrial_pc_id: null },
      { id: 2, name: "Dala B", equipment_code: "dala_b", industrial_pc_id: null },
    ],
  }));
  assert.match(html, /<option value="1">Dala A · dala_a<\/option>/);
  assert.doesNotMatch(html, /<option value="2">/, "trocar o PC da Dala A pela Dala B trava a sincronização");
  assert.match(html, /Dala local do PC: <code>dala_a<\/code>/);
});

test("PC sem Dala aparece mesmo se a empresa ainda não tem Dala", () => {
  const html = dalas(store({ equipments: [] }));
  assert.match(html, /PCs industriais/);
});

test("supervisor e o PC local não recebem a seção de PCs", () => {
  assert.doesNotMatch(dalas(store({ userRole: "SUPERVISOR" })), /PCs industriais/);
  const local = dalas(store({
    equipments: [{ id: 1, name: "Dala A", equipment_code: "dala_a", plc_ip: "10.0.0.2", plc_port: 502 }],
    industrialInstallations: [],
  }));
  assert.doesNotMatch(local, /PCs industriais/);
});

test("a tela de Dalas do admin no Central carrega os PCs; no PC local não", async () => {
  const chamadas = [];
  const fakeStore = {
    state: {},
    loadEquipments: async () => chamadas.push("equipments"),
    loadDalaStatuses: async () => chamadas.push("statuses"),
    loadIndustrialInstallations: async () => chamadas.push("pcs"),
  };
  let modo = "central";
  const carregador = criarCarregadorPaginas({
    store: fakeStore,
    obterPerfil: () => "ADMIN_EMPRESA",
    obterModoInstalacao: () => modo,
    idDaConsulta: () => null,
    registrarAviso: () => {},
  });
  await carregador.carregarDadosIniciais("dalas");
  assert.ok(chamadas.includes("pcs"));
  chamadas.length = 0;
  modo = "local";
  await carregador.carregarDadosIniciais("dalas");
  assert.ok(!chamadas.includes("pcs"));
});

test("PC ativado sem Dala continua mandando sinal de vida ao Central", async () => {
  const endpoint = await readFile(new URL("../servidor/api/sincronizacao/sincronizacao_instalacao.php", import.meta.url), "utf8");
  assert.match(endpoint, /exigir_instalacao_remota\(\(\$_SERVER\["REQUEST_METHOD"\] \?\? "GET"\) === "POST"\)/);
  assert.match(endpoint, /"equipment_id IS NULL"/);
  const service = await readFile(new URL("../servidor/src/Aplicacao/ServicoSincronizacaoRemota.php", import.meta.url), "utf8");
  assert.match(service, /ultimoCodigoErroCentral === "INSTALLATION_DALA_REQUIRED"/);
  assert.match(service, /enviarSinalDeVidaSemDala\(\$centralUrl, \$installationToken\)/);
});

test("admin desvincula, vincula e renomeia PC sem depender da tela da Master", async () => {
  const chamadas = [];
  const fakeStore = {
    state: { userRole: "ADMIN_EMPRESA" },
    unassignIndustrialEquipment: async (id) => chamadas.push(["unassign", id]),
    assignIndustrialEquipment: async (id, equipmentId) => chamadas.push(["assign", id, equipmentId]),
    renameIndustrialInstallation: async (id, name) => chamadas.push(["rename", id, name]),
    loadEquipments: async () => chamadas.push(["equipments"]),
    loadCompanyDetail: async () => { throw new Error("Nenhuma empresa selecionada."); },
  };
  const avisos = [];
  const tratar = criarTratadorAcoesAdministracao({
    store: fakeStore,
    confirmarAcao: async () => true,
    solicitarTexto: async () => "  PC da Dala B  ",
    notificar: (mensagem) => avisos.push(mensagem),
    render: () => {},
    copiarTexto: () => {},
  });
  const node = (dataset, form = null) => ({ dataset, closest: (selector) => (selector === ".industrial-pc-link-form" ? form : null) });
  await tratar("unlink-industrial-pc-dala", node({ id: "11", name: "PC-A" }));
  const form = { dataset: { installationId: "12" }, elements: { namedItem: () => ({ value: "2" }) } };
  await tratar("link-industrial-pc-dala", node({}, form));
  await tratar("rename-industrial-pc", node({ id: "12", name: "PC-B" }));
  assert.deepEqual(chamadas, [
    ["unassign", "11"], ["equipments"],
    ["assign", "12", "2"], ["equipments"],
    ["rename", "12", "PC da Dala B"],
  ]);
  assert.ok(!avisos.some((aviso) => /Nenhuma empresa/.test(aviso)), avisos.join(" | "));
});
