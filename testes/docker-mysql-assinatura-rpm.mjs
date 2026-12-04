// O fallback por .rpm do docker/mysql/Dockerfile tem que interromper o build
// quando algum pacote vem sem assinatura GPG. Roda o trecho real do RUN em bash
// com set -eux e comandos simulados (sem docker, sem rede).
import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { chmodSync, existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import test from "node:test";

const dockerfile = readFileSync(new URL("../docker/mysql/Dockerfile", import.meta.url), "utf8");

function fallbackScript() {
  // Junta as linhas do RUN como o Docker faz: comentários saem, "\" continua.
  const run = dockerfile.slice(dockerfile.indexOf("RUN "), dockerfile.indexOf("USER mysql"));
  const shell = run
    .replace(/^RUN /, "")
    .split("\n")
    .filter((line) => !/^\s*#/.test(line))
    .map((line) => line.replace(/\\\s*$/, ""))
    .join("\n");
  const start = shell.indexOf("if ! microdnf install");
  const end = shell.indexOf("microdnf clean all");
  assert.ok(start > 0 && end > start, "trecho do fallback por .rpm não encontrado");
  const vLine = shell.match(/v=[^;]+;/)[0];
  return `set -eux; ${vLine}\n${shell.slice(start, end)}\necho FIM_DO_FALLBACK`;
}

function runFallback(unsignedPackage) {
  const dir = mkdtempSync(join(tmpdir(), "trace-mysql-rpm-"));
  const bin = join(dir, "bin");
  const log = join(dir, "rpm-install.log");
  spawnSync("mkdir", ["-p", bin]);
  const write = (name, body) => {
    writeFileSync(join(bin, name), `#!/usr/bin/env bash\n${body}\n`);
    chmodSync(join(bin, name), 0o755);
  };
  write("microdnf", `for a in "$@"; do [[ "$a" == mysql-community-server-* ]] && exit 1; done; exit 0`);
  write("uname", `echo x86_64`);
  write("curl", `while [[ $# -gt 0 ]]; do if [[ "$1" == -o ]]; then : > "$2"; shift; fi; shift; done`);
  write(
    "rpm",
    `if [[ "$1" == -K ]]; then shift; for f in "$@"; do
       if [[ -n "${unsignedPackage}" && "$f" == *${unsignedPackage || "__nenhum__"}* ]]; then echo "$f: digests OK"; else echo "$f: digests signatures OK"; fi
     done; exit 0; fi
     if [[ " $* " == *" -Uvh "* ]]; then echo "$*" >> "${log}"; fi
     exit 0`,
  );
  const result = spawnSync("bash", ["-c", fallbackScript()], {
    env: { ...process.env, PATH: `${bin}:${process.env.PATH}` },
    encoding: "utf8",
  });
  const installed = existsSync(log) ? readFileSync(log, "utf8") : "";
  rmSync(dir, { recursive: true, force: true });
  return { status: result.status, stdout: result.stdout, stderr: result.stderr, installed };
}

test("pacote sem assinatura GPG interrompe o build antes do rpm -Uvh", () => {
  const result = runFallback("mysql-community-server-");
  assert.notEqual(result.status, 0, result.stdout + result.stderr);
  assert.equal(result.installed, "", "rpm -Uvh não pode rodar com pacote sem assinatura");
  assert.doesNotMatch(result.stdout, /FIM_DO_FALLBACK/);
});

test("todos assinados: instala exigindo assinatura também no rpm -Uvh", () => {
  const result = runFallback("");
  assert.equal(result.status, 0, result.stdout + result.stderr);
  assert.match(result.installed, /_pkgverify_level all/);
  assert.match(result.installed, /-Uvh/);
});
