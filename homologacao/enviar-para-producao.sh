#!/usr/bin/env bash
# Envia o que foi aprovado no teste para o repositório de produção.
#
# Rode num clone do Dallogix-Trace-Homologacao (não no servidor):
#   bash homologacao/enviar-para-producao.sh
#
# Publica a main do repositório de teste como uma branch nova no
# Dallogix-Trace-Code e mostra o link para abrir o pull request. Nada vai para
# o ar sozinho: a produção continua mudando só pelo processo de release (tag).
set -euo pipefail

repo_producao="${TRACE_REPO_PRODUCAO:-https://github.com/dallogixempresa-max/Dallogix-Trace-Code.git}"
repo_producao_web="https://github.com/dallogixempresa-max/Dallogix-Trace-Code"

git diff --quiet && git diff --cached --quiet || {
  echo "ERRO: há alterações não commitadas neste clone." >&2
  exit 2
}

git remote get-url producao >/dev/null 2>&1 || git remote add producao "$repo_producao"
git fetch --quiet origin main
git fetch --quiet producao main

teste="$(git rev-parse origin/main)"
prod="$(git rev-parse producao/main)"

if [[ "$teste" == "$prod" ]]; then
  echo "Nada a enviar: a main do teste é igual à da produção."
  exit 0
fi
git merge-base --is-ancestor "$prod" "$teste" || {
  echo "ERRO: a produção tem mudanças que o teste ainda não recebeu." >&2
  echo "Rode antes: bash homologacao/sincronizar-com-producao.sh" >&2
  exit 3
}

echo "Mudanças testadas que vão para a produção:"
git log --oneline --no-merges "$prod..$teste"

branch="homologado/$(date +%Y%m%d-%H%M)"
git push producao "$teste:refs/heads/$branch"
echo
echo "Branch $branch criada no repositório de produção."
echo "Abra o pull request: $repo_producao_web/compare/main...$branch?expand=1"
