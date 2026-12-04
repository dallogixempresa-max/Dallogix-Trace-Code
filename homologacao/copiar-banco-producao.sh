#!/usr/bin/env bash
# Substitui o banco do SERVIDOR DE HOMOLOGAÇÃO por uma cópia da produção.
#
# Uso (no servidor de teste, como root, dentro de /opt/dallogix-trace-git):
#   TRACE_SENHA_TESTE='senha-de-teste' \
#     bash homologacao/copiar-banco-producao.sh /caminho/trace_local_XXXX.sql --confirmar
#
# Por padrão a cópia é ANONIMIZADA: todos os usuários passam a entrar com a
# senha TRACE_SENHA_TESTE (obrigatória) e os códigos de ativação e tokens de
# dispositivo, sincronização e integração da produção são invalidados. Só com
# a flag explícita --manter-senhas-producao as senhas e tokens ficam iguais aos
# da produção (não recomendado).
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
manter_senhas_producao=0
if [[ "${3:-}" == "--manter-senhas-producao" && $# -eq 3 ]]; then
  manter_senhas_producao=1
fi
[[ -n "$backup" && -f "$backup" && "${2:-}" == "--confirmar" && ( $# -eq 2 || "$manter_senhas_producao" == "1" ) ]] || {
  echo "Uso: TRACE_SENHA_TESTE='...' $0 /caminho/backup-da-producao.sql --confirmar [--manter-senhas-producao]" >&2
  echo "Apaga o banco do servidor de teste e coloca a cópia da produção (anonimizada) no lugar." >&2
  exit 2
}
backup="$(cd "$(dirname "$backup")" && pwd)/$(basename "$backup")"
senha_teste="${TRACE_SENHA_TESTE:-}"
if [[ "$manter_senhas_producao" != "1" && ${#senha_teste} -lt 8 ]]; then
  echo "ERRO: defina TRACE_SENHA_TESTE (mínimo 8 caracteres); ela substitui a senha de todos os usuários da cópia." >&2
  echo "Para manter as senhas e tokens da produção use --manter-senhas-producao (não recomendado). Nada foi alterado." >&2
  exit 2
fi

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

# --- Anonimização da cópia (início) ---
descartar_copia_nao_anonimizada() {
  echo "ERRO: a anonimização falhou; a cópia da produção foi descartada do servidor de teste." >&2
  echo "O banco anterior do teste está em armazenamento/backups/antes-copia-producao/." >&2
  compose exec -T mysql sh -lc 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -e "DROP DATABASE IF EXISTS \`$MYSQL_DATABASE\`; CREATE DATABASE \`$MYSQL_DATABASE\`;"' || true
  exit 13
}
if [[ "$manter_senhas_producao" == "1" ]]; then
  echo "AVISO: --manter-senhas-producao: senhas e tokens ficam iguais aos da produção." >&2
else
  echo "3b/5 Anonimizando senhas e tokens da cópia..."
  senha_hash="$(printf '%s' "$senha_teste" | compose exec -T php php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);')" \
    || descartar_copia_nao_anonimizada
  colunas="$(compose exec -T mysql sh -lc 'MYSQL_PWD="$MYSQL_PASSWORD" mysql --batch --skip-column-names -u"$MYSQL_USER" "$MYSQL_DATABASE" -e "$1"' trace-homolog \
    "SELECT table_name, column_name, is_nullable FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name IN ($(homolog_colunas_segredo_sql)) ORDER BY table_name, column_name")" \
    || descartar_copia_nao_anonimizada
  grep -q $'\tpassword_hash\t' <<< "$colunas" || descartar_copia_nao_anonimizada
  sql_anonimizacao="$(homolog_sql_anonimizacao "$senha_hash" <<< "$colunas")" || descartar_copia_nao_anonimizada
  compose exec -T mysql sh -lc 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u"$MYSQL_USER" "$MYSQL_DATABASE"' <<< "$sql_anonimizacao" \
    || descartar_copia_nao_anonimizada
  senha_teste=""
fi
# --- Anonimização da cópia (fim) ---

echo "4/5 Aplicando as migrations da versão em teste..."
bash "$root_dir/scripts/migrate.sh"

echo "5/5 Conferindo a saúde do servidor de teste..."
rm -f -- "$maintenance_file"
trap - EXIT
web_port="$(homolog_env_value "$env_file" WEB_PORT)"
for _ in {1..30}; do
  if curl --fail --silent --max-time 5 "http://127.0.0.1:${web_port:-8080}/api/health.php" >/dev/null; then
    echo "Pronto: o servidor de teste está com os dados da produção de $(basename "$backup")."
    if [[ "$manter_senhas_producao" == "1" ]]; then
      echo "Os usuários e senhas são os mesmos da produção (--manter-senhas-producao)."
    else
      echo "Todos os usuários entram com a senha de teste (TRACE_SENHA_TESTE); tokens e códigos de ativação da produção foram invalidados."
    fi
    exit 0
  fi
  sleep 2
done
echo "ERRO: o health check não respondeu depois da cópia. Backup anterior em armazenamento/backups/antes-copia-producao/." >&2
exit 12
