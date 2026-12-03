#!/usr/bin/env bash
# Substitui o banco do SERVIDOR DE HOMOLOGAÇÃO por uma cópia da produção.
#
# Uso (no servidor de teste, como root, dentro de /opt/dallogix-trace-git):
#   bash homologacao/copiar-banco-producao.sh /caminho/trace_local_XXXX.sql --confirmar
#
# O arquivo .sql precisa estar acompanhado do .sql.sha256 gerado por
# scripts/backup_db.sh na produção. O banco atual do teste é salvo antes em
# armazenamento/backups/antes-copia-producao/.
set -euo pipefail
# O sudo não inclui /usr/local/bin, onde algumas VMs têm o Docker.
export PATH="/usr/local/sbin:/usr/local/bin:$PATH"

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=homologacao/comum.sh
. "$script_dir/comum.sh"
root_dir="$(homolog_root_dir)"
env_file="$root_dir/.env"

backup="${1:-}"
[[ -n "$backup" && -f "$backup" && "${2:-}" == "--confirmar" ]] || {
  echo "Uso: $0 /caminho/backup-da-producao.sql --confirmar" >&2
  echo "Apaga o banco do servidor de teste e coloca a cópia da produção no lugar." >&2
  exit 2
}
backup="$(cd "$(dirname "$backup")" && pwd)/$(basename "$backup")"

homolog_exigir_servidor_de_teste "$env_file"
bash "$root_dir/scripts/verify_backup.sh" "$backup"

lock_file="${TRACE_GIT_DEPLOY_LOCK:-/run/lock/dallogix-trace-git-deploy.lock}"
mkdir -p "$(dirname "$lock_file")"
exec 9>"$lock_file"
flock -n 9 || {
  echo "Um deploy está em andamento; tente de novo em alguns minutos." >&2
  exit 75
}

maintenance_file="$root_dir/armazenamento/.maintenance"
mkdir -p "$root_dir/armazenamento"
if [[ -e "$maintenance_file" ]]; then
  echo "O servidor de teste já está em manutenção; remova $maintenance_file se nada estiver rodando." >&2
  exit 75
fi
: > "$maintenance_file"
trap 'rm -f -- "$maintenance_file"' EXIT

compose() {
  bash "$root_dir/scripts/docker_compose.sh" \
    --project-directory "$root_dir" --env-file "$env_file" \
    -f "$root_dir/docker-compose.yml" -f "$root_dir/docker-compose.production.yml" "$@"
}

echo "1/5 Salvando o banco atual do servidor de teste..."
TRACE_COMPOSE_ENV_FILE="$env_file" TRACE_COMPOSE_PRODUCTION=1 \
  bash "$root_dir/scripts/backup_db.sh" "$root_dir/armazenamento/backups/antes-copia-producao"

echo "2/5 Recriando o banco vazio..."
compose exec -T mysql sh -lc '
  MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -e "
    DROP DATABASE IF EXISTS \`$MYSQL_DATABASE\`;
    CREATE DATABASE \`$MYSQL_DATABASE\`;
    GRANT ALL PRIVILEGES ON \`$MYSQL_DATABASE\`.* TO \`$MYSQL_USER\`@\`%\`;
    FLUSH PRIVILEGES;"'

echo "3/5 Importando a cópia da produção..."
compose exec -T mysql sh -lc 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u"$MYSQL_USER" "$MYSQL_DATABASE"' < "$backup"

echo "4/5 Aplicando as migrations da versão em teste..."
bash "$root_dir/scripts/migrate.sh"

echo "5/5 Conferindo a saúde do servidor de teste..."
rm -f -- "$maintenance_file"
trap - EXIT
web_port="$(homolog_env_value "$env_file" WEB_PORT)"
for _ in {1..30}; do
  if curl --fail --silent --max-time 5 "http://127.0.0.1:${web_port:-8080}/api/health.php" >/dev/null; then
    echo "Pronto: o servidor de teste está com os dados da produção de $(basename "$backup")."
    echo "Os usuários e senhas são os mesmos da produção."
    exit 0
  fi
  sleep 2
done
echo "ERRO: o health check não respondeu depois da cópia. Backup anterior em armazenamento/backups/antes-copia-producao/." >&2
exit 12
