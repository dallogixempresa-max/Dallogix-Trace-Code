#!/usr/bin/env bash
# APAGA uma instalação anterior do Trace nesta VM, para reinstalar do zero
# como servidor de homologação. Use SOMENTE na VM de teste.
#
#   sudo bash limpar-instalacao-antiga.sh --confirmar
#
# Remove: todos os contêineres, volumes e imagens Docker; as pastas
# /opt/dallogix-trace*; as unidades systemd dallogix-*. Mantém o Docker, o
# sistema operacional, o acesso SSH e um inventário do que existia em
# /root/inventario-antes-da-limpeza-*.txt.
set -euo pipefail

[[ "$EUID" -eq 0 ]] || { echo "Execute como root." >&2; exit 2; }
[[ "${1:-}" == "--confirmar" ]] || {
  echo "Uso: $0 --confirmar   (apaga a instalação antiga desta VM)" >&2
  exit 2
}
for env_file in /opt/dallogix-trace-git/.env /opt/dallogix-trace/.env; do
  if [[ -f "$env_file" ]] && grep -Eq '^APP_URL=.*://trace\.dallogix\.com' "$env_file"; then
    echo "ERRO: $env_file aponta para trace.dallogix.com (produção). Nada foi apagado." >&2
    exit 3
  fi
done

inventario="/root/inventario-antes-da-limpeza-$(date +%Y%m%d-%H%M%S).txt"
{
  echo "# $(hostname) $(date -Is)"
  docker ps -a 2>&1 || true
  docker volume ls 2>&1 || true
  docker images 2>&1 || true
  ls -la /opt 2>&1 || true
  systemctl list-unit-files 'dallogix-*' 2>&1 || true
} > "$inventario"
echo "Inventário salvo em $inventario"

for unit in $(systemctl list-unit-files 'dallogix-*' --no-legend 2>/dev/null | awk '{print $1}'); do
  systemctl disable --now "$unit" 2>/dev/null || true
  rm -f "/etc/systemd/system/$unit"
done
rm -rf /etc/systemd/system/dallogix-*.d
systemctl daemon-reload

if command -v docker >/dev/null 2>&1; then
  ids="$(docker ps -aq)"
  [[ -z "$ids" ]] || docker rm -f $ids >/dev/null
  docker system prune -af --volumes >/dev/null
  vols="$(docker volume ls -q)"
  [[ -z "$vols" ]] || docker volume rm $vols >/dev/null
fi
rm -rf /opt/dallogix-trace /opt/dallogix-trace-git /opt/dallogix-trace-*
echo "Instalação antiga removida. Agora rode instalar-servidor-teste.sh."
