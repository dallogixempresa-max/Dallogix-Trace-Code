import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";
import { NAV_GROUPS, PAGE_LABELS, PAGE_PATHS, ROLE_PAGES } from "../interface/js/configuracaoAplicacao.js";
import { auditTrail } from "../interface/telas/auditoria/auditoria.js";
import { criarTratadorAcoesDiagnostico } from "../interface/js/controladores/acoes-diagnostico.js";

test("ADMIN_EMPRESA tem a tela de auditoria; os demais perfis não", () => {
  assert.ok(ROLE_PAGES.ADMIN_EMPRESA.includes("audit"));
  for (const role of ["SUPERVISOR", "USUARIO", "ADMIN_DALLOGIX"]) assert.ok(!ROLE_PAGES[role].includes("audit"), role);
  assert.equal(PAGE_PATHS.audit, "/telas/auditoria/auditoria.html");
  assert.equal(PAGE_LABELS.audit, "Auditoria");
  assert.ok(NAV_GROUPS.some(([, items]) => items.some(([page]) => page === "audit")));
});

test("tela, rota, ícone, carregador e cache da auditoria estão registrados", async () => {
  const ler = (caminho) => readFile(new URL(`../interface/${caminho}`, import.meta.url), "utf8");
  const html = await ler("telas/auditoria/auditoria.html");
  assert.match(html, /data-page="audit"/);
  const app = await ler("js/aplicacao.js");
  assert.match(app, /audit: \(\) =>\s*import\("\.\.\/telas\/auditoria\/auditoria\.js/);
  assert.match(app, /audit:\s*'<svg/);
  assert.match(await ler("js/controladores/carregador-paginas.js"), /audit: \(\) => \[store\.loadAuditTrail\(\)\]/);
  assert.match(await ler("service-worker.js"), /"\/telas\/auditoria\/auditoria\.js"/);
});

test("tela lista a trilha com escape, origem e paginação", () => {
  const html = auditTrail({
    state: {
      auditFilters: { action: "ROMANEIO_CANCELADO", origin: "pc" },
      auditTrailPagination: { page: 2, pages: 3, total: 120 },
      auditTrail: [
        { id: 1, created_at: "2026-12-01 10:00:00", action: "ROMANEIO_CANCELADO", entity_type: "romaneio", entity_id: 50, user_name: "Ana <b>", user_email: "ana@empresa.test", origin: "central", summary: { number: "R-50" } },
        { id: 2, created_at: "2026-12-02 10:00:00", action: "CARREGAMENTO_DALA_DESVINCULADO", entity_type: "carregamento", entity_id: 12, origin: "pc", summary: { equipment_code: "DALA-B" } },
      ],
    },
  });
  assert.match(html, /Ana &lt;b&gt;/);
  assert.match(html, /romaneio #50/);
  assert.match(html, /<td>PC industrial<\/td><td>PC industrial<\/td>/);
  assert.match(html, /Dala: <strong>DALA-B<\/strong>/);
  assert.match(html, /value="ROMANEIO_CANCELADO"/);
  assert.match(html, /<option value="pc" selected>/);
  assert.match(html, /120 registro\(s\) · página 2 de 3/);
  assert.match(html, /data-action="audit-page" data-page="3"/);
  assert.match(html, /data-action="audit-filter"/);
});

test("filtrar e paginar consultam a trilha com os filtros do formulário", async () => {
  const chamadas = [];
  const store = {
    state: { auditFilters: { user: "ana" }, auditTrailPagination: { page: 1 } },
    loadAuditTrail: async (...args) => { chamadas.push(args); },
  };
  const tratar = criarTratadorAcoesDiagnostico({ store, render: () => {}, notificar: () => {} });
  const valores = { from: "2026-12-01", action: " ROMANEIO_CANCELADO ", user: "", origin: "pc" };
  const form = { elements: { namedItem: (name) => (name in valores ? { value: valores[name] } : null) } };
  await tratar("audit-filter", { closest: () => form, dataset: {} });
  await tratar("audit-page", { dataset: { page: "2" } });
  await tratar("audit-clear", { dataset: {} });
  assert.deepEqual(chamadas, [
    [{ from: "2026-12-01", action: "ROMANEIO_CANCELADO", origin: "pc" }, 1],
    [{ user: "ana" }, 2],
    [{}, 1],
  ]);
});
