// Scripts de homologação: travas antes de qualquer mudança no host, origem com
// HTTPS restrita ao Cloudflare e cópia do banco da produção anonimizada por
// padrão. Usa diretórios temporários e comandos simulados (sem docker, sem
// servidor, sem rede).
import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { chmodSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import test from "node:test";

const repo = new URL("..", import.meta.url).pathname;
const instalador = readFileSync(join(repo, "homologacao/instalar-servidor-teste.sh"), "utf8");
const atualizarPc = readFileSync(join(repo, "homologacao/windows/Atualizar-PC-Teste.ps1"), "utf8");

function tempDir(prefix) {
  return mkdtempSync(join(tmpdir(), prefix));
}

function writeExec(path, body) {
  writeFileSync(path, `#!/usr/bin/env bash\n${body}\n`);
  chmodSync(path, 0o755);
}

// ---------- instalar-servidor-teste.sh ----------

const guardStart = instalador.indexOf("# --- Travas antes de qualquer mudança no host (início) ---");
const guardCall = instalador.indexOf('homolog_verificar_host_de_teste "$root_dir"');
const guardFunctions = instalador.slice(guardStart, guardCall);

function runGuard(setup) {
  const dir = tempDir("trace-homolog-host-");
  const gitRoot = join(dir, "dallogix-trace-git");
  const appRoot = join(dir, "dallogix-trace");
  const caddyfile = join(dir, "Caddyfile");
  setup({ dir, gitRoot, appRoot, caddyfile });
  const result = spawnSync("bash", ["-c", `set -euo pipefail\n${guardFunctions}\nhomolog_verificar_host_de_teste "$1" "$2" "$3"`, "guard", gitRoot, appRoot, caddyfile], { encoding: "utf8" });
  rmSync(dir, { recursive: true, force: true });
  return result;
}

const envHomolog = "TRACE_AMBIENTE=homologacao\nAPP_URL=https://trace.santocloud.com.br\n";

test("instalador: VM nova (sem nada instalado) passa pela trava", () => {
  assert.ok(guardStart > 0 && guardCall > guardStart);
  const result = runGuard(() => {});
  assert.equal(result.status, 0, result.stderr);
});

test("instalador: .env da produção (sem TRACE_AMBIENTE) bloqueia", () => {
  for (const where of ["gitRoot", "appRoot"]) {
    const result = runGuard((p) => {
      mkdirSync(p[where], { recursive: true });
      writeFileSync(join(p[where], ".env"), "APP_URL=https://trace.dallogix.com\n");
    });
    assert.equal(result.status, 3, where);
    assert.match(result.stderr, /TRACE_AMBIENTE=homologacao/);
  }
});

test("instalador: APP_URL da produção bloqueia mesmo com TRACE_AMBIENTE", () => {
  const result = runGuard((p) => {
    mkdirSync(p.gitRoot, { recursive: true });
    writeFileSync(join(p.gitRoot, ".env"), "TRACE_AMBIENTE=homologacao\nAPP_URL=https://TRACE.dallogix.com/\n");
  });
  assert.equal(result.status, 3);
  assert.match(result.stderr, /APP_URL da produção/);
});

test("instalador: clone de outro repositório bloqueia; o de homologação passa", () => {
  const clone = (url) => (p) => {
    mkdirSync(p.gitRoot, { recursive: true });
    spawnSync("git", ["init", "-q", p.gitRoot]);
    spawnSync("git", ["-C", p.gitRoot, "remote", "add", "origin", url]);
    writeFileSync(join(p.gitRoot, ".env"), envHomolog);
  };
  const prod = runGuard(clone("git@github.com:dallogixempresa-max/Dallogix-Trace-Code.git"));
  assert.equal(prod.status, 3);
  assert.match(prod.stderr, /clone de outro repositório/);
  const homolog = runGuard(clone("git@github.com:dallogixempresa-max/Dallogix-Trace-Homologacao.git"));
  assert.equal(homolog.status, 0, homolog.stderr);
});

test("instalador: Caddyfile que serve trace.dallogix.com bloqueia", () => {
  const result = runGuard((p) => writeFileSync(p.caddyfile, "trace.dallogix.com {\n\treverse_proxy 127.0.0.1:8080\n}\n"));
  assert.equal(result.status, 3);
  const ok = runGuard((p) => writeFileSync(p.caddyfile, "trace.santocloud.com.br {\n}\n"));
  assert.equal(ok.status, 0);
});

test("instalador: travas rodam antes de qualquer comando que muda o host", () => {
  const firstChange = Math.min(
    ...["dd if=", "dnf -y", "cat > /etc/caddy", "systemctl ", "firewall-cmd ", "install -d", "ssh-keygen", "mkswap"]
      .map((cmd) => instalador.indexOf(cmd, guardStart))
      .filter((i) => i >= 0),
  );
  const certCheck = instalador.indexOf("atrás do Cloudflare a origem precisa de HTTPS");
  assert.ok(guardCall < firstChange, "trava do host depois de uma mudança");
  assert.ok(certCheck > 0 && certCheck < firstChange, "certificado de origem conferido tarde demais");
  // Nada de dd/dnf antes do bloco de travas.
  const beforeGuard = instalador.slice(0, guardStart);
  assert.doesNotMatch(beforeGuard, /\n(dd |dnf |systemctl |firewall-cmd |cat > \/etc)/);
});

test("instalador: atrás do Cloudflare usa HTTPS na origem e libera só as faixas do Cloudflare", () => {
  const block = instalador.slice(instalador.indexOf("# --- HTTPS na origem e acesso restrito ao Cloudflare (início) ---"), instalador.indexOf("# --- HTTPS na origem e acesso restrito ao Cloudflare (fim) ---"));
  assert.ok(block.length > 0);
  assert.doesNotMatch(instalador, /site_caddy="http:\/\//, "a origem não pode servir HTTP puro");
  assert.match(block, /tls \$origem_cert \$origem_key/);
  assert.match(block, /https:\/\/www\.cloudflare\.com\/ips-v4/);
  assert.match(block, /--zone=trace-cloudflare --add-source="\$faixa"/);
  assert.match(block, /--zone=trace-cloudflare --add-service=https/);
  assert.match(block, /--remove-service=http\b/);
  // O Caddyfile só é escrito depois de as faixas serem obtidas e validadas.
  assert.ok(block.indexOf("faixas_validas=") < block.indexOf("cat > /etc/caddy/Caddyfile"));
});

test("instalador: known_hosts é trocado só depois de o download dar certo", () => {
  assert.doesNotMatch(instalador, /> "\$known_hosts"\n/);
  assert.match(instalador, /mv -f "\$known_hosts_novo" "\$known_hosts"/);
});

// ---------- Atualizar-PC-Teste.ps1 ----------

test("PC de teste: exige TRACE_AMBIENTE=homologacao e confere o Central antes de qualquer mudança", () => {
  const ambiente = atualizarPc.indexOf("if ($ambiente -ne 'homologacao')");
  const central = atualizarPc.indexOf("aponta para a PRODUÇÃO");
  assert.ok(ambiente > 0 && central > 0);
  for (const change of ["git.exe clone", "Disable-ScheduledTask", "robocopy.exe", "docker.exe compose"]) {
    const index = atualizarPc.indexOf(change);
    assert.ok(index > ambiente && index > central, `${change} antes da trava`);
  }
});

// ---------- copiar-banco-producao.sh ----------

function setupCopia({ phpFails = false } = {}) {
  const root = tempDir("trace-homolog-copia-");
  const bin = join(root, "bin");
  const log = join(root, "calls.log");
  mkdirSync(join(root, "scripts"), { recursive: true });
  mkdirSync(join(root, "homologacao"), { recursive: true });
  mkdirSync(bin);
  for (const f of ["comum.sh", "copiar-banco-producao.sh"]) {
    writeFileSync(join(root, "homologacao", f), readFileSync(join(repo, "homologacao", f)));
  }
  writeFileSync(join(root, ".env"), envHomolog + "WEB_PORT=8080\n");
  writeFileSync(join(root, "dump.sql"), "-- dump\n");
  writeExec(join(root, "scripts", "verify_backup.sh"), `echo verify_backup >> "${log}"`);
  writeExec(join(root, "scripts", "backup_db.sh"), `echo backup_db >> "${log}"`);
  writeExec(join(root, "scripts", "migrate.sh"), `echo migrate >> "${log}"`);
  writeExec(
    join(root, "scripts", "docker_compose.sh"),
    `args="$*"
     if [[ "$args" == *"exec -T php php"* ]]; then
       cat > /dev/null; echo php_hash >> "${log}"
       ${phpFails ? "exit 1" : "printf '%s' '$2y$10$abcdefghijklmnopqrstuuJ0x8z6R0Zb3cVhK5xXz1o5c1Cq2bY9W'"}; exit 0
     fi
     if [[ "$args" == *information_schema.columns* ]]; then
       printf 'usuarios\\tpassword_hash\\tNO\\ndispositivos\\ttoken_hash\\tNO\\ninstalacoes_industriais\\tsync_token_hash\\tYES\\nempresas\\tactivation_code\\tYES\\n'
       echo colunas >> "${log}"; exit 0
     fi
     if [[ "$args" == *DROP\\ DATABASE* || "$args" == *"DROP DATABASE"* ]]; then echo drop >> "${log}"; exit 0; fi
     input="$(cat)"
     if [[ "$input" == *UPDATE* ]]; then printf '%s\\n' "$input" > "${root}/anon.sql"; echo anonimiza >> "${log}";
     elif [[ "$input" == *dump* ]]; then echo importa >> "${log}"; fi
     exit 0`,
  );
  writeExec(join(bin, "flock"), "exit 0");
  writeExec(join(bin, "curl"), "exit 0");
  return { root, bin, log };
}

function runCopia(ctx, args, env = {}) {
  const result = spawnSync("bash", [join(ctx.root, "homologacao", "copiar-banco-producao.sh"), join(ctx.root, "dump.sql"), ...args], {
    env: {
      ...process.env,
      PATH: `${ctx.bin}:${process.env.PATH}`,
      TRACE_HOMOLOG_ROOT: ctx.root,
      TRACE_GIT_DEPLOY_LOCK: join(ctx.root, "deploy.lock"),
      TRACE_SENHA_TESTE: "",
      ...env,
    },
    encoding: "utf8",
  });
  const calls = existsSync(ctx.log) ? readFileSync(ctx.log, "utf8").trim().split("\n").filter(Boolean) : [];
  const anon = existsSync(join(ctx.root, "anon.sql")) ? readFileSync(join(ctx.root, "anon.sql"), "utf8") : "";
  return { ...result, calls, anon };
}

test("cópia do banco: sem TRACE_SENHA_TESTE para antes de qualquer mudança", () => {
  const ctx = setupCopia();
  const result = runCopia(ctx, ["--confirmar"]);
  rmSync(ctx.root, { recursive: true, force: true });
  assert.equal(result.status, 2);
  assert.match(result.stderr, /TRACE_SENHA_TESTE/);
  assert.deepEqual(result.calls, []);
});

test("cópia do banco: argumento desconhecido não é aceito", () => {
  const ctx = setupCopia();
  const result = runCopia(ctx, ["--confirmar", "--outra-coisa"], { TRACE_SENHA_TESTE: "senha-de-teste" });
  rmSync(ctx.root, { recursive: true, force: true });
  assert.equal(result.status, 2);
  assert.deepEqual(result.calls, []);
});

test("cópia do banco: anonimiza senhas e tokens antes das migrations e de sair da manutenção", () => {
  const ctx = setupCopia();
  const result = runCopia(ctx, ["--confirmar"], { TRACE_SENHA_TESTE: "senha-de-teste" });
  rmSync(ctx.root, { recursive: true, force: true });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  assert.deepEqual(result.calls, ["verify_backup", "backup_db", "drop", "importa", "php_hash", "colunas", "anonimiza", "migrate"]);
  assert.match(result.anon, /UPDATE `usuarios` SET `password_hash` = '\$2y\$10\$abcdefghijklmnopqrstuuJ0x8z6R0Zb3cVhK5xXz1o5c1Cq2bY9W';/);
  assert.match(result.anon, /UPDATE `dispositivos` SET `token_hash` = SHA2\(CONCAT\(UUID\(\), RAND\(\)\), 256\)/);
  assert.match(result.anon, /UPDATE `instalacoes_industriais` SET `sync_token_hash` = NULL/);
  assert.match(result.anon, /UPDATE `empresas` SET `activation_code` = NULL/);
  assert.doesNotMatch(result.stdout, /mesmos da produção/);
  assert.doesNotMatch(result.stdout + result.stderr, /senha-de-teste/, "a senha não pode aparecer na saída");
});

test("cópia do banco: falha na anonimização descarta a cópia e não segue", () => {
  const ctx = setupCopia({ phpFails: true });
  const result = runCopia(ctx, ["--confirmar"], { TRACE_SENHA_TESTE: "senha-de-teste" });
  rmSync(ctx.root, { recursive: true, force: true });
  assert.equal(result.status, 13);
  assert.equal(result.calls.filter((c) => c === "drop").length, 2, "a cópia não anonimizada tem que ser descartada");
  assert.ok(!result.calls.includes("migrate"));
  assert.ok(!result.calls.includes("anonimiza"));
});

test("cópia do banco: --manter-senhas-producao é explícita e dispensa a senha de teste", () => {
  const ctx = setupCopia();
  const result = runCopia(ctx, ["--confirmar", "--manter-senhas-producao"]);
  rmSync(ctx.root, { recursive: true, force: true });
  assert.equal(result.status, 0, result.stderr);
  assert.deepEqual(result.calls, ["verify_backup", "backup_db", "drop", "importa", "migrate"]);
  assert.match(result.stderr, /--manter-senhas-producao/);
});

test("anonimização: recusa hash inválido e nomes inesperados", () => {
  const comum = join(repo, "homologacao/comum.sh");
  const bad = spawnSync("bash", ["-c", `. "${comum}"; printf 'usuarios\\tpassword_hash\\tNO\\n' | homolog_sql_anonimizacao 'senha-em-texto'`], { encoding: "utf8" });
  assert.notEqual(bad.status, 0);
  const inject = spawnSync("bash", ["-c", `. "${comum}"; printf 'x;DROP\\ttoken_hash\\tNO\\n' | homolog_sql_anonimizacao '$2y$10$abcdefghijklmnopqrstuuJ0x8z6R0Zb3cVhK5xXz1o5c1Cq2bY9W'`], { encoding: "utf8" });
  assert.notEqual(inject.status, 0);
  assert.doesNotMatch(inject.stdout, /DROP/);
});
