import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import test from "node:test";
import { errorLogs } from "../interface/telas/logs-erros/logs-erros.js";
import { apresentacaoConectividadePc } from "../interface/telas/configuracoes/configuracoes.js";

const pcs = [
  { installation_id: 1, name: "PC A", equipment_name: "Dala A", status: "ONLINE", last_seen_at: "2026-12-04T10:00:00Z", version: "1.0.280", disk: { free_percent: 80 }, sync_queue: { pending: 0, errors: 0 } },
  { installation_id: 2, name: "PC B", equipment_name: "Dala <B>", status: "OFFLINE", last_seen_at: "2026-12-04T08:00:00Z", version: null, disk: { free_percent: 3 }, sync_queue: null },
];

test("regras do Central (PHP) passam", () => {
  const result = spawnSync("php", [new URL("./painel-tecnico-central.php", import.meta.url).pathname], { encoding: "utf8" });
  assert.equal(result.status, 0, result.stderr || result.stdout || String(result.error));
});

test("Painel técnico mostra cada PC, dispositivos e comandos por Dala", () => {
  const html = errorLogs({
    state: {
      errorLogs: [],
      technicalDiagnostics: {
        database: { status: "ok" },
        queue: {},
        disk: { scope: "pc_industrial", free_percent: 3, used_bytes: 970, total_bytes: 1000, pc_count: 2, equipment_name: "Dala <B>" },
        industrial_pcs: pcs,
        devices: [{ device_type: "CLP", equipment_name: "Dala A", total: 1, active: 1, stale: 0, last_seen_at: null }],
        commands: [{ id: "pc-1", origin: "PC", command: "PAUSAR_CARREGAMENTO", status: "APLICADO", requested_at: null, equipment_name: "Dala A" }],
      },
    },
  });
  assert.match(html, /data-status-region="technical-industrial-pcs"/);
  assert.match(html, /Menor disco livre entre 2 PCs/);
  assert.match(html, /Dala &lt;B&gt;/);
  assert.doesNotMatch(html, /Dala <B>/);
  assert.match(html, /Sem comunicação/);
  assert.match(html, /1\.0\.280/);
  assert.doesNotMatch(html, /Nenhum dispositivo registrado/);
  assert.doesNotMatch(html, /Nenhum comando recente/);
  assert.match(html, /PAUSAR_CARREGAMENTO<\/code><br><small class="muted">Dala A · PC/);
});

test("Painel técnico do PC continua sem a seção de PCs", () => {
  const html = errorLogs({ state: { errorLogs: [], technicalDiagnostics: { disk: { scope: "pc_industrial" }, devices: [], commands: [] } } });
  assert.doesNotMatch(html, /technical-industrial-pcs/);
  assert.match(html, /Disco do PC industrial/);
});

test("indicador de conectividade nomeia o PC fora do ar", () => {
  const sync = { central_sync: { configured: true, installation_registered: true, pc_status: "OFFLINE", pcs } };
  const [tone, label] = apresentacaoConectividadePc(sync);
  assert.equal(tone, "offline");
  assert.match(label, /Dala <B>/);
  assert.doesNotMatch(label, /Dala A/);
  const [onlineTone, onlineLabel] = apresentacaoConectividadePc({
    central_sync: { configured: true, installation_registered: true, pc_status: "ONLINE", pcs: pcs.map((pc) => ({ ...pc, status: "ONLINE" })) },
  });
  assert.equal(onlineTone, "online");
  assert.match(onlineLabel, /Todos os 2 PCs/);
  const [single] = apresentacaoConectividadePc({ central_sync: { configured: true, installation_registered: true, pc_status: "ONLINE" } });
  assert.equal(single, "online");
});
