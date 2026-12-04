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

# --- Anonimização da cópia da produção (início) ---
# Colunas com segredos que não podem sair da produção para o servidor de teste:
# códigos de ativação, tokens de dispositivo, de sincronização e de integração.
# A senha de todos os usuários vira a senha de teste (password_hash).
homolog_colunas_segredo_sql() {
  printf '%s' "'password_hash','token_hash','token_lookup_hash','sync_token','sync_token_hash','installation_token_hash','activation_code','activation_code_hash','code_hash'"
}

# Lê "tabela<TAB>coluna<TAB>YES|NO" (is_nullable) da entrada e escreve o SQL que
# troca as senhas pelo hash de teste e invalida os demais segredos.
homolog_sql_anonimizacao() {
  local senha_hash="$1" tabela coluna nulavel
  [[ "$senha_hash" =~ ^\$2[aby]\$[0-9]{2}\$[./A-Za-z0-9]{53}$ ]] || {
    echo "ERRO: hash bcrypt da senha de teste inválido." >&2
    return 1
  }
  while IFS=$'\t' read -r tabela coluna nulavel; do
    [[ -n "$tabela" ]] || continue
    [[ "$tabela" =~ ^[A-Za-z0-9_]+$ && "$coluna" =~ ^[A-Za-z0-9_]+$ ]] || {
      echo "ERRO: nome de tabela/coluna inesperado: $tabela.$coluna" >&2
      return 1
    }
    if [[ "$coluna" == "password_hash" ]]; then
      printf "UPDATE \`%s\` SET \`password_hash\` = '%s';\n" "$tabela" "$senha_hash"
    elif [[ "$nulavel" == "YES" ]]; then
      printf 'UPDATE `%s` SET `%s` = NULL WHERE `%s` IS NOT NULL;\n' "$tabela" "$coluna" "$coluna"
    else
      # Valor aleatório e único por linha: nenhum token da produção continua válido.
      printf 'UPDATE `%s` SET `%s` = SHA2(CONCAT(UUID(), RAND()), 256) WHERE `%s` IS NOT NULL;\n' "$tabela" "$coluna" "$coluna"
    fi
  done
}
# --- Anonimização da cópia da produção (fim) ---
