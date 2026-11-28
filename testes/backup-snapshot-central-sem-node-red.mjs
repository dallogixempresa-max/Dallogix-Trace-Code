import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { chmodSync, copyFileSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import test from "node:test";

const repo = new URL("..", import.meta.url).pathname;

// Monta uma instalação falsa com os scripts reais de backup e um Docker
// simulado. `semVolume` reproduz o Central na Oracle, que nunca criou o volume
// do Node-RED: o snapshot precisa sair completo mesmo assim.
function rodarSnapshot({ semVolume }) {
  const raiz = mkdtempSync(join(tmpdir(), "trace-snapshot-"));
  try {
    mkdirSync(join(raiz, "scripts"));
    mkdirSync(join(raiz, "armazenamento", "company_2", "reports"), { recursive: true });
    writeFileSync(join(raiz, "armazenamento", "company_2", "reports", "romaneio.pdf"), "%PDF-1.4 teste");
    for (const nome of ["backup_snapshot.sh", "backup_db.sh", "verify_backup.sh", "verify_snapshot.sh"]) {
      copyFileSync(join(repo, "scripts", nome), join(raiz, "scripts", nome));
    }
    writeFileSync(join(raiz, "scripts", "docker_compose.sh"), `#!/usr/bin/env bash
args="$*"
case "$args" in
  *"exec -T mysql"*) printf -- '-- MySQL dump 10.13\\nCREATE TABLE romaneios (id int);\\n-- Dump completed on 2026-11-28\\n' ;;
  *"ps -q node-red"*) printf '' ;;
  *"config --format json"*) printf '{"volumes":{"node_red_data":{"name":"trace_node_red_data"}}}' ;;
  *) echo "docker compose inesperado: $args" >&2; exit 9 ;;
esac
`);
    const volume = join(raiz, "volume-node-red");
    mkdirSync(volume);
    writeFileSync(join(volume, "flows.json"), "[]");
    const docker = join(raiz, "docker-falso");
    writeFileSync(docker, `#!/usr/bin/env bash
if [[ "$1 $2" == "volume inspect" ]]; then
  ${semVolume ? 'echo "Error: No such volume: $3" >&2; exit 1' : `echo "${volume}"; exit 0`}
fi
[[ "$1" == "info" ]] && exit 0
exit 9
`);
    chmodSync(docker, 0o755);
    const destino = join(raiz, "armazenamento", "backups", "snapshots");
    const saida = execFileSync("bash", [join(raiz, "scripts", "backup_snapshot.sh"), destino], {
      env: { ...process.env, TRACE_DOCKER_BIN: docker, PATH: `/usr/bin:/bin:/usr/sbin:/sbin:${process.env.PATH}` },
      encoding: "utf8",
      stdio: ["ignore", "pipe", "pipe"],
    });
    const snapshots = readdirSync(destino).filter((nome) => nome.startsWith("trace_snapshot_"));
    assert.equal(snapshots.length, 1, "um snapshot completo deve ser gravado");
    const pasta = join(destino, snapshots[0]);
    const conteudoNodeRed = execFileSync("tar", ["-tzf", join(pasta, "node-red-data.tar.gz")], { encoding: "utf8" });
    const dump = readFileSync(join(pasta, "database.sql"), "utf8");
    return { saida, conteudoNodeRed, dump };
  } finally {
    rmSync(raiz, { recursive: true, force: true });
  }
}

test("Central sem volume do Node-RED ainda grava o snapshot do banco", () => {
  const { conteudoNodeRed, dump } = rodarSnapshot({ semVolume: true });
  assert.match(dump, /CREATE TABLE romaneios/);
  assert.equal(conteudoNodeRed.trim(), "", "sem volume, o arquivo do Node-RED sai vazio");
});

test("PC com volume do Node-RED continua copiando os fluxos", () => {
  const { conteudoNodeRed } = rodarSnapshot({ semVolume: false });
  assert.match(conteudoNodeRed, /flows\.json/);
});
