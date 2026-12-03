#!/usr/bin/env bash
# Traz para o repositório de teste tudo o que já está na main da produção.
#
# Rode num clone do Dallogix-Trace-Homologacao (não no servidor):
#   bash homologacao/sincronizar-com-producao.sh
#
# Use depois que um pull request "homologado/..." for aceito na produção, ou
# quando alguém mudar a produção direto. O servidor de teste se atualiza
# sozinho em até 5 minutos depois do push.
set -euo pipefail

repo_producao="${TRACE_REPO_PRODUCAO:-https://github.com/dallogixempresa-max/Dallogix-Trace-Code.git}"

git diff --quiet && git diff --cached --quiet || {
  echo "ERRO: há alterações não commitadas neste clone." >&2
  exit 2
}

git remote get-url producao >/dev/null 2>&1 || git remote add producao "$repo_producao"
git fetch --quiet origin main
git fetch --quiet producao main

if git merge-base --is-ancestor producao/main origin/main; then
  echo "O teste já tem tudo o que está na produção."
  exit 0
fi

git checkout --quiet -B main origin/main
if git merge-base --is-ancestor origin/main producao/main; then
  git merge --quiet --ff-only producao/main
else
  git merge --no-edit producao/main -m "Sincroniza com a produção (Dallogix-Trace-Code main)" || {
    echo "ERRO: conflito ao juntar a produção com o teste. Resolva, faça commit e rode git push origin main." >&2
    exit 4
  }
fi
git push origin main
echo "Teste sincronizado com a produção ($(git rev-parse --short HEAD))."
