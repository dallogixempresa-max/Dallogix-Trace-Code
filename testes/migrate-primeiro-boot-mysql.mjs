// scripts/migrate.sh no primeiro boot do MySQL: o entrypoint sobe um servidor
// temporário (skip_networking=1), reinicia e o socket some (ERROR 2002). O
// script tem que esperar o servidor definitivo e repetir a obtenção da trava
// por erro de conexão, sem mascarar trava ocupada. Usa um docker_compose.sh
// simulado em diretório temporário (sem docker de verdade).
import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { chmodSync, copyFileSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import test from "node:test";

const migrateSource = new URL("../scripts/migrate.sh", import.meta.url).pathname;

// "@{" vira "${" para não conflitar com a interpolação do template.
const fakeCompose = String.raw`#!/usr/bin/env bash
state="$FAKE_STATE"
args=("$@")
sql="@{args[9]:-}"
next() { local f="$state/$1" v=0; [[ -f "$f" ]] && v="$(cat "$f")"; echo $((v + 1)) > "$f"; echo $((v + 1)); }
lock_alive() { [[ -f "$state/lockpid" ]] && kill -0 "$(cat "$state/lockpid")" 2>/dev/null; }
echo "$sql" >> "$state/calls.log"
if [[ -z "$sql" ]]; then
  cat > /dev/null
  echo applied >> "$state/files.log"
  exit 0
fi
case "$sql" in
  "SELECT @@skip_networking")
    n="$(next skipcalls)"
    plan="$(sed -n "$n"p "$state/skip_plan" 2>/dev/null)"
    [[ -n "$plan" ]] || plan="$(cat "$state/skip_default")"
    if [[ "$plan" == "2002" ]]; then
      echo "ERROR 2002 (HY000): Can't connect to local MySQL server through socket '/var/run/mysqld/mysqld.sock' (2)" >&2
      exit 1
    fi
    echo "$plan" ;;
  *GET_LOCK*)
    n="$(next lockcalls)"
    if [[ "$n" -le "$(cat "$state/lock_failures")" ]]; then
      echo "ERROR 2002 (HY000): Can't connect to local MySQL server through socket '/var/run/mysqld/mysqld.sock' (2)" >&2
      exit 1
    fi
    echo $$ > "$state/lockpid"
    printf '%s\t42\n' "$(cat "$state/lock_result")"
    exec sleep 600 ;;
  "KILL CONNECTION"*) lock_alive && kill "$(cat "$state/lockpid")" ; exit 0 ;;
  *"COALESCE(IS_USED_LOCK"*) if lock_alive; then echo 0; else echo 1; fi ;;
  *IS_USED_LOCK*) if lock_alive; then echo 42; else echo NULL; fi ;;
  *processlist*) if lock_alive; then echo 1; else echo 0; fi ;;
  *"table_name = 'status_pc_industrial'"*) echo 1 ;;
  *"table_name = 'empresas'"*) echo 0 ;;
  "SELECT COUNT(*) FROM schema_migrations") echo 0 ;;
  "SELECT version FROM schema_migrations") : ;;
  *) : ;;
esac
exit 0
`.replaceAll("@{", "${");

function runMigrate({ skipPlan = [], skipDefault = "0", lockFailures = 0, lockResult = "1", env = {} }) {
  const root = mkdtempSync(join(tmpdir(), "trace-migrate-"));
  const state = join(root, "state");
  mkdirSync(join(root, "scripts"), { recursive: true });
  mkdirSync(join(root, "banco-de-dados", "migrations"), { recursive: true });
  mkdirSync(state);
  copyFileSync(migrateSource, join(root, "scripts", "migrate.sh"));
  writeFileSync(join(root, "scripts", "docker_compose.sh"), fakeCompose);
  chmodSync(join(root, "scripts", "docker_compose.sh"), 0o755);
  writeFileSync(join(root, "banco-de-dados", "migrations", "001_teste.sql"), "SELECT 1;\n");
  writeFileSync(join(state, "skip_plan"), skipPlan.join("\n") + (skipPlan.length ? "\n" : ""));
  writeFileSync(join(state, "skip_default"), skipDefault);
  writeFileSync(join(state, "lock_failures"), String(lockFailures));
  writeFileSync(join(state, "lock_result"), lockResult);
  const result = spawnSync("bash", [join(root, "scripts", "migrate.sh")], {
    env: {
      ...process.env,
      FAKE_STATE: state,
      TRACE_MIGRATE_RETRY_INTERVAL_SECONDS: "0",
      TRACE_MIGRATE_MYSQL_WAIT_SECONDS: "20",
      ...env,
    },
    encoding: "utf8",
    timeout: 120000,
  });
  const read = (name) => (existsSync(join(state, name)) ? readFileSync(join(state, name), "utf8") : "");
  const out = {
    status: result.status,
    output: `${result.stdout}\n${result.stderr}`,
    lockCalls: Number(read("lockcalls") || 0),
    applied: read("files.log"),
    lockStillAlive: (() => {
      const pid = read("lockpid").trim();
      if (!pid) return false;
      try {
        process.kill(Number(pid), 0);
        process.kill(Number(pid));
        return true;
      } catch {
        return false;
      }
    })(),
  };
  rmSync(root, { recursive: true, force: true });
  return out;
}

test("primeiro boot: espera o servidor definitivo e repete a trava após ERROR 2002", () => {
  const result = runMigrate({ skipPlan: ["1", "1", "2002", "2002", "0", "1", "0", "0"], lockFailures: 1 });
  assert.equal(result.status, 0, result.output);
  assert.equal(result.lockCalls, 2, result.output);
  assert.match(result.output, /tentativa 1\/5/);
  assert.match(result.applied, /applied/);
  assert.match(result.output, /OK: migrations controladas e atualizadas\./);
  assert.equal(result.lockStillAlive, false, "a sessão da trava tem que ser encerrada");
});

test("MySQL que nunca estabiliza: desiste com mensagem clara e sem aplicar migrations", () => {
  const result = runMigrate({ skipDefault: "2002", env: { TRACE_MIGRATE_MYSQL_WAIT_SECONDS: "1" } });
  assert.notEqual(result.status, 0);
  assert.match(result.output, /ERROR 2002/);
  assert.match(result.output, /o MySQL não ficou estável/);
  assert.equal(result.lockCalls, 0);
  assert.equal(result.applied, "");
});

test("trava ocupada por outro processo continua sendo erro, sem retentativa", () => {
  const result = runMigrate({ lockResult: "0" });
  assert.notEqual(result.status, 0);
  assert.equal(result.lockCalls, 1);
  assert.match(result.output, /não foi possível obter a trava de migrations/);
  assert.equal(result.applied, "");
  assert.equal(result.lockStillAlive, false);
});

test("erros de conexão repetidos param no limite de tentativas", () => {
  const result = runMigrate({ lockFailures: 99, env: { TRACE_MIGRATE_LOCK_ATTEMPTS: "3" } });
  assert.notEqual(result.status, 0);
  assert.equal(result.lockCalls, 3);
  assert.match(result.output, /não foi possível obter a trava de migrations/);
});
