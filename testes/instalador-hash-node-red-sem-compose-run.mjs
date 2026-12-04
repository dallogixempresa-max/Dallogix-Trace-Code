// Instalação limpa do PC industrial: a geração do hash bcrypt do Node-RED roda
// antes da proteção do volume MySQL (Initialize-TraceMySqlVolumeForInstall).
// Ela não pode usar "docker compose run", que cria os volumes nomeados do
// projeto (inclusive o do MySQL) e faz a proteção recusar o volume em seguida.
// Sem PowerShell no ambiente de teste, confere o texto do instalador.
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";
import { spawnSync } from "node:child_process";
import { mkdtemp, writeFile, rm } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";

const ps1 = await readFile(new URL("../implantacao/windows/Instalar-TraceLocal.ps1", import.meta.url), "utf8");

function functionBody(name) {
  const start = ps1.indexOf(`function ${name}(`);
  assert.ok(start >= 0, `função ${name} não encontrada`);
  const next = ps1.indexOf("\nfunction ", start + 1);
  return ps1.slice(start, next < 0 ? undefined : next);
}

const body = functionBody("Ensure-NodeRedAdminAuth");

test("hash do Node-RED não usa docker compose run", () => {
  const composeCalls = [...body.matchAll(/Invoke-TraceCompose[^\n]*/g)].map((m) => m[0]);
  for (const call of composeCalls) {
    assert.doesNotMatch(call, /"run"|\$hashArguments/, `chamada ao compose com run: ${call}`);
  }
  // Nenhum vetor de argumentos com "run" é entregue ao compose.
  assert.doesNotMatch(body, /"--profile",\s*"industrial",\s*"run"/);
});

test("hash do Node-RED usa docker run --rm direto na imagem construída", () => {
  assert.match(body, /Invoke-TraceCompose -Arguments @\("--profile", "industrial", "build", "node-red"\)/);
  assert.match(body, /"--profile", "industrial", "config", "--format", "json"\)/);
  assert.match(body, /\$nodeRedImage = Select-ComposeServiceImage \$configOutput "node-red"/);
  // "config --images" lista também as dependências em ordem variável.
  assert.doesNotMatch(body, /"--images"/);
  assert.match(body, /\$hashArguments = @\(\s*"run", "--rm",[^)]*"--entrypoint", "node", \$nodeRedImage,/);
  assert.match(body, /& docker\.exe @hashArguments 2>&1/);
  // A senha continua indo só por variável de ambiente, nunca na linha de comando.
  assert.match(body, /"-e", "NODE_RED_ADMIN_PASSWORD",/);
  assert.match(body, /Remove-Item Env:NODE_RED_ADMIN_PASSWORD/);
});

test("geração do hash continua antes da proteção do volume MySQL", () => {
  const main = ps1.slice(ps1.lastIndexOf("Ensure-NodeRedAdminAuth $envPath $values"));
  assert.ok(main.indexOf("Initialize-TraceMySqlVolumeForInstall") > 0);
});

// Saída simulada de "docker compose --profile industrial config --format json":
// o node-red vem junto com as dependências, em ordens diferentes.
const IMAGENS = {
  "armazenamento-init": "trace-industrial-pc-php:1.0",
  mysql: "trace-industrial-pc-mysql:8.4.13-community",
  php: "trace-industrial-pc-php:1.0",
  nginx: "cgr.dev/chainguard/nginx:latest@sha256:f5bfac85024ea2d7c16a28ac21e985c6d19a20a60ae74838f056297d44467525",
  "node-red-init": "trace-industrial-pc-node-red:5.0.7-24-minimal-patched1",
  "node-red": "trace-industrial-pc-node-red:5.0.7-24-minimal-patched1",
};
const ORDENS = [
  Object.keys(IMAGENS),
  Object.keys(IMAGENS).reverse(),
  Object.keys(IMAGENS).sort(),
  ["node-red", "php", "mysql", "nginx", "node-red-init", "armazenamento-init"],
];
function configJson(ordem) {
  const services = {};
  for (const nome of ordem) services[nome] = { image: IMAGENS[nome], depends_on: {} };
  return JSON.stringify({ name: "trace", services }, null, 2);
}

test("Select-ComposeServiceImage escolhe pelo nome do serviço, não pela posição", () => {
  const fn = functionBody("Select-ComposeServiceImage");
  assert.match(fn, /ConvertFrom-Json/);
  assert.match(fn, /\$config\.services\.PSObject\.Properties\[\$ServiceName\]/);
  assert.match(fn, /\$service\.image/);
  assert.doesNotMatch(fn, /Select-Object\s+-(Last|First)/);
  assert.match(fn, /throw "Não foi possível identificar a imagem do serviço/);
});

const pwsh = ["pwsh", "powershell"].find((cmd) => spawnSync(cmd, ["-NoProfile", "-Command", "exit 0"]).status === 0);

test("simulação: imagem do node-red em qualquer ordem dos serviços", { skip: pwsh ? false : "PowerShell indisponível" }, async () => {
  const dir = await mkdtemp(join(tmpdir(), "trace-compose-img-"));
  try {
    const fnFile = join(dir, "fn.ps1");
    await writeFile(fnFile, functionBody("Select-ComposeServiceImage"));
    for (const [i, ordem] of ORDENS.entries()) {
      const jsonFile = join(dir, `config-${i}.json`);
      await writeFile(jsonFile, configJson(ordem));
      const r = spawnSync(pwsh, ["-NoProfile", "-Command",
        `. '${fnFile}'; $l = Get-Content -LiteralPath '${jsonFile}'; Select-ComposeServiceImage $l "node-red"`], { encoding: "utf8" });
      assert.equal(r.status, 0, r.stderr);
      assert.equal(r.stdout.trim(), IMAGENS["node-red"], `ordem ${ordem.join(",")}`);
    }
    const semNodeRed = join(dir, "sem.json");
    await writeFile(semNodeRed, configJson(["php", "mysql"]));
    const r = spawnSync(pwsh, ["-NoProfile", "-Command",
      `. '${fnFile}'; Select-ComposeServiceImage (Get-Content -LiteralPath '${semNodeRed}') "node-red"`], { encoding: "utf8" });
    assert.notEqual(r.status, 0);
  } finally {
    await rm(dir, { recursive: true, force: true });
  }
});

test("a regra antiga (última linha de config --images) falharia nessas ordens", () => {
  // Documenta a regressão: pegar a última imagem listada não dá o node-red.
  const errados = ORDENS.filter((ordem) => IMAGENS[ordem[ordem.length - 1]] !== IMAGENS["node-red"]);
  assert.ok(errados.length > 0);
  // E a escolha pelo nome sempre acerta, independente da ordem.
  for (const ordem of ORDENS) {
    assert.equal(JSON.parse(configJson(ordem)).services["node-red"].image, IMAGENS["node-red"]);
  }
});
