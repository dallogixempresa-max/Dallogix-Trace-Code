#!/usr/bin/env bash
# Funções compartilhadas pelos scripts de homologação. Não execute diretamente.

homolog_root_dir() {
  local here
  here="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
  printf '%s\n' "${TRACE_HOMOLOG_ROOT:-$here}"
}

homolog_env_value() {
  # Lê uma chave do .env sem executar o arquivo.
  local file="$1" key="$2"
  awk -F= -v k="$key" '$1 == k { sub(/^[^=]*=/, ""); gsub(/^[[:space:]"\047]+|[[:space:]"\047]+$/, ""); print; exit }' "$file"
}

# Interrompe se este servidor não estiver marcado como homologação.
# Protege a produção contra a execução acidental destes scripts.
homolog_exigir_servidor_de_teste() {
  local env_file="$1" ambiente app_url host
  [[ -f "$env_file" ]] || {
    echo "ERRO: $env_file não encontrado." >&2
    exit 2
  }
  ambiente="$(homolog_env_value "$env_file" TRACE_AMBIENTE)"
  [[ "$ambiente" == "homologacao" ]] || {
    echo "ERRO: este servidor não está marcado com TRACE_AMBIENTE=homologacao no .env; nada foi alterado." >&2
    exit 3
  }
  app_url="$(homolog_env_value "$env_file" APP_URL)"
  host="${app_url#*://}"
  host="${host%%/*}"
  host="${host%%:*}"
  host="$(printf '%s' "$host" | tr '[:upper:]' '[:lower:]')"
  if [[ -z "$host" || "$host" == "trace.dallogix.com" ]]; then
    echo "ERRO: APP_URL aponta para a produção ($app_url); nada foi alterado." >&2
    exit 3
  fi
}
