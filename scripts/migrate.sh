#!/usr/bin/env bash
set -euo pipefail

root_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
migrations_dir="$root_dir/banco-de-dados/migrations"

mysql_query() {
  local sql="$1"
  local owner=""
  if [[ "${lock_held:-0}" == "1" ]]; then
    owner="$(mysql_query_raw "SELECT IS_USED_LOCK('${migration_lock}')" | tr -d '[:space:]')" || owner=""
    if [[ "$owner" != "$lock_connection_id" ]]; then
      echo "ERRO: a trava de migrations foi perdida antes da próxima operação." >&2
      return 1
    fi
  fi
  mysql_query_raw "$sql"
}

mysql_query_raw() {
  local sql="$1"
  bash "$root_dir/scripts/docker_compose.sh" --project-directory "$root_dir" exec -T mysql sh -lc \
    'export MYSQL_PWD="$MYSQL_PASSWORD"; mysql --connect-timeout=5 --batch --skip-column-names -u"$MYSQL_USER" "$MYSQL_DATABASE" -e "$1"' \
    trace-migrate "$sql"
}

mysql_file() {
  local owner=""
  if [[ "${lock_held:-0}" == "1" ]]; then
    owner="$(mysql_query_raw "SELECT IS_USED_LOCK('${migration_lock}')" | tr -d '[:space:]')" || owner=""
    if [[ "$owner" != "$lock_connection_id" ]]; then
      echo "ERRO: a trava de migrations foi perdida antes de aplicar o arquivo $1." >&2
      return 1
    fi
  fi
  bash "$root_dir/scripts/docker_compose.sh" --project-directory "$root_dir" exec -T mysql sh -lc \
    'export MYSQL_PWD="$MYSQL_PASSWORD"; mysql --connect-timeout=5 -u"$MYSQL_USER" "$MYSQL_DATABASE"' < "$1"
  if [[ "${lock_held:-0}" == "1" ]]; then
    owner="$(mysql_query_raw "SELECT IS_USED_LOCK('${migration_lock}')" | tr -d '[:space:]')" || owner=""
    if [[ "$owner" != "$lock_connection_id" ]]; then
      echo "ERRO: a trava de migrations foi perdida durante a aplicação do arquivo $1." >&2
      return 1
    fi
  fi
}

migration_lock="dallogix-trace-migrations"
lock_directory="$(mktemp -d)"
lock_output="$lock_directory/mysql-output"
lock_error="$lock_directory/mysql-error"
lock_pid=""
lock_connection_id=""
lock_held=0

cleanup_migration_lock() {
  local exit_code="$?"
  local release_result=""
  local session_result=""
  local kill_output=""
  local kill_error=""
  local process_result=0
  local kill_sent=0
  trap - EXIT

  if [[ -n "$lock_pid" ]]; then
    if [[ "$lock_connection_id" =~ ^[0-9]+$ ]]; then
      # O processo docker exec local pode encerrar sem fechar o processo MySQL
      # dentro do contêiner; KILL CONNECTION garante a liberação no servidor.
      if ! kill_output="$(mysql_query_raw "KILL CONNECTION ${lock_connection_id}" 2>&1)"; then
        kill_error="A tentativa KILL CONNECTION falhou: ${kill_output}"
      fi
    fi
    if kill -0 "$lock_pid" 2>/dev/null; then
      if kill "$lock_pid" 2>/dev/null; then
        kill_sent=1
      elif [[ "$exit_code" == "0" ]]; then
        process_result=1
      fi
    fi
    if wait "$lock_pid"; then
      release_result="0"
    else
      local wait_status="$?"
      if [[ "$kill_sent" != "1" ]]; then
        process_result="$wait_status"
      fi
    fi
    if [[ "$exit_code" == "0" && "$lock_held" == "1" ]]; then
      release_result="$(mysql_query_raw "SELECT COALESCE(IS_USED_LOCK('${migration_lock}') <> ${lock_connection_id}, 1)" | tr -d '[:space:]')" || release_result=""
      if [[ "$release_result" != "1" ]]; then
        echo "ERRO: a conexão que mantinha a trava das migrations não confirmou a liberação." >&2
        exit_code=1
      fi
    elif [[ "$exit_code" == "0" && "$process_result" != "0" ]]; then
      echo "ERRO: a sessão que mantinha a trava das migrations terminou com erro." >&2
      exit_code=1
    fi
    if [[ "$lock_connection_id" =~ ^[0-9]+$ ]]; then
      session_result="$(mysql_query_raw "SELECT COUNT(*) FROM information_schema.processlist WHERE id = ${lock_connection_id}" | tr -d '[:space:]')" || session_result=""
      if [[ "$session_result" != "0" ]]; then
        echo "ERRO: não foi possível confirmar o encerramento da sessão MySQL da trava." >&2
        [[ -z "$kill_error" ]] || echo "$kill_error" >&2
        exit_code=1
      fi
    fi
  fi

  rm -rf "$lock_directory"
  exit "$exit_code"
}
trap cleanup_migration_lock EXIT

# --- Espera do MySQL estável no primeiro boot (início) ---
# No primeiro boot o entrypoint do MySQL sobe um servidor temporário (com
# --skip-networking, mas já "healthy" pelo socket), cria o banco e o reinicia.
# Nesse intervalo o socket some e o mysql responde ERROR 2002. Só segue quando
# o servidor definitivo (skip_networking=0) responde várias vezes seguidas, e
# repete a obtenção da trava quando ela falha por erro de conexão.
mysql_wait_seconds="${TRACE_MIGRATE_MYSQL_WAIT_SECONDS:-300}"
mysql_stable_checks="${TRACE_MIGRATE_MYSQL_STABLE_CHECKS:-3}"
mysql_retry_interval="${TRACE_MIGRATE_RETRY_INTERVAL_SECONDS:-2}"
lock_attempts_max="${TRACE_MIGRATE_LOCK_ATTEMPTS:-5}"

wait_mysql_stable() {
  local deadline=$((SECONDS + mysql_wait_seconds))
  local consecutive=0
  local result=""
  while true; do
    result="$(mysql_query_raw 'SELECT @@skip_networking' 2>"$lock_directory/wait-error" | tr -d '[:space:]')" || result=""
    if [[ "$result" == "0" ]]; then
      consecutive=$((consecutive + 1))
      if [[ "$consecutive" -ge "$mysql_stable_checks" ]]; then
        return 0
      fi
    else
      consecutive=0
    fi
    if [[ "$SECONDS" -ge "$deadline" ]]; then
      cat "$lock_directory/wait-error" >&2 2>/dev/null || true
      echo "ERRO: o MySQL não ficou estável em ${mysql_wait_seconds} segundos." >&2
      return 1
    fi
    sleep "$mysql_retry_interval"
  done
}
# --- Espera do MySQL estável no primeiro boot (fim) ---

# Mantém GET_LOCK na mesma sessão MySQL durante as migrations. O trap encerra
# explicitamente essa sessão no servidor em toda saída normal do script.
lock_attempt=1
while true; do
  wait_mysql_stable || exit 1
  : > "$lock_output"
  : > "$lock_error"
  bash "$root_dir/scripts/docker_compose.sh" --project-directory "$root_dir" exec -T mysql sh -lc \
    'export MYSQL_PWD="$MYSQL_PASSWORD"; exec mysql --connect-timeout=5 --batch --skip-column-names --unbuffered -u"$MYSQL_USER" "$MYSQL_DATABASE" -e "$1"' \
    trace-migrate "SELECT GET_LOCK('${migration_lock}', 30), CONNECTION_ID(); SELECT SLEEP(86400)" \
    > "$lock_output" 2> "$lock_error" &
  lock_pid="$!"
  lock_acquired=""
  lock_connection_id=""
  lock_wait_seconds=0
  while [[ "$lock_wait_seconds" -lt 35 ]]; do
    if [[ -s "$lock_output" ]]; then
      IFS=$'\t' read -r lock_acquired lock_connection_id < "$lock_output" || {
        lock_acquired=""
        lock_connection_id=""
      }
      if [[ -n "$lock_acquired" ]]; then
        break
      fi
    fi
    if ! kill -0 "$lock_pid" 2>/dev/null; then
      break
    fi
    sleep 1
    lock_wait_seconds=$((lock_wait_seconds + 1))
  done
  if [[ "$lock_acquired" == "1" && "$lock_connection_id" =~ ^[0-9]+$ ]]; then
    break
  fi
  # Repete só quando a sessão da trava terminou por queda de conexão (o
  # MySQL reiniciou); trava ocupada por outro processo continua sendo erro.
  if ! kill -0 "$lock_pid" 2>/dev/null \
    && [[ "$lock_attempt" -lt "$lock_attempts_max" ]] \
    && grep -Eq 'ERROR (2002|2003|2006|2013)|Can.t connect to local MySQL server' "$lock_error"; then
    wait "$lock_pid" 2>/dev/null || true
    lock_pid=""
    echo "Aviso: o MySQL ficou indisponível ao obter a trava de migrations (tentativa ${lock_attempt}/${lock_attempts_max}); aguardando o servidor estabilizar." >&2
    lock_attempt=$((lock_attempt + 1))
    sleep "$mysql_retry_interval"
    continue
  fi
  cat "$lock_error" >&2
  echo "ERRO: não foi possível obter a trava de migrations em 30 segundos." >&2
  exit 1
done
lock_held=1

mysql_query "CREATE TABLE IF NOT EXISTS schema_migrations (
  version VARCHAR(120) PRIMARY KEY,
  applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
)"

applied_count="$(mysql_query 'SELECT COUNT(*) FROM schema_migrations' | tr -d '[:space:]')"
has_trace_schema="$(mysql_query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'empresas'" | tr -d '[:space:]')"
if [[ "$has_trace_schema" == "1" ]]; then
  status_pc_table="$(mysql_query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'status_pc_industrial'" | tr -d '[:space:]')"
  if [[ "$status_pc_table" != "1" ]]; then
    status_pc_migration="$migrations_dir/051_status_pc_industrial.sql"
    [[ -f "$status_pc_migration" ]] || {
      echo "ERRO: migration 051_status_pc_industrial.sql não encontrada." >&2
      exit 1
    }
    echo "Reparando tabela status_pc_industrial antes das migrations"
    mysql_file "$status_pc_migration"
    mysql_query "INSERT IGNORE INTO schema_migrations (version) VALUES ('051_status_pc_industrial')"
  fi
fi
if [[ "$applied_count" == "0" && "$has_trace_schema" == "1" ]]; then
  # Instalações anteriores não tinham controle de versão. O schema atual já
  # contém as 23 migrations históricas; registra-as sem reaplicar ALTERs.
  for migration in "$migrations_dir"/[0-9][0-9][0-9]_*.sql; do
    version="$(basename "$migration" .sql)"
    [[ "$version" < "024_" ]] || continue
    mysql_query "INSERT IGNORE INTO schema_migrations (version) VALUES ('$version')"
  done
fi

# Uma consulta só para saber o que já foi aplicado: conferir migration por
# migration abria um "docker compose exec" por arquivo (~90) e, na VM pequena,
# deixava o servidor uns 15 minutos em manutenção a cada deploy.
applied_versions="$(mysql_query 'SELECT version FROM schema_migrations' | tr -d '\r')"
for migration in "$migrations_dir"/[0-9][0-9][0-9]_*.sql; do
  version="$(basename "$migration" .sql)"
  if grep -Fxq -- "$version" <<< "$applied_versions"; then
    continue
  fi
  echo "Aplicando migration $version"
  mysql_file "$migration"
  mysql_query "INSERT INTO schema_migrations (version) VALUES ('$version')"
done

# A tabela do heartbeat do PC industrial é necessária para o diagnóstico e
# pode estar ausente em instalações antigas mesmo quando a migration já foi
# registrada no controle de versão. Revalida a estrutura real para que um
# deploy consiga se autocorrigir sem depender de intervenção manual.
status_pc_table="$(mysql_query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'status_pc_industrial'" | tr -d '[:space:]')"
if [[ "$status_pc_table" != "1" ]]; then
  status_pc_migration="$migrations_dir/051_status_pc_industrial.sql"
  [[ -f "$status_pc_migration" ]] || {
    echo "ERRO: migration 051_status_pc_industrial.sql não encontrada." >&2
    exit 1
  }
  echo "Reparando tabela status_pc_industrial"
  mysql_file "$status_pc_migration"
  mysql_query "INSERT IGNORE INTO schema_migrations (version) VALUES ('051_status_pc_industrial')"
fi

echo "OK: migrations controladas e atualizadas."
