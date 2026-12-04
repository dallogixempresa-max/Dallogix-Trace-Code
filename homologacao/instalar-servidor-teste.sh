#!/usr/bin/env bash
# Prepara uma VM Oracle Linux 9 como SERVIDOR DE HOMOLOGAÇÃO do Dallogix Trace.
#
# Uso (na VM de teste, como root):
#   curl -fsSLO <este arquivo>   # ou copie pelo scp
#   bash instalar-servidor-teste.sh homolog.trace.dallogix.com
#   TRACE_ATRAS_CLOUDFLARE=1 bash instalar-servidor-teste.sh trace.santocloud.com.br
#
# Atrás do Cloudflare (TRACE_ATRAS_CLOUDFLARE=1) o Cloudflare deve usar SSL
# "Full (strict)": a VM serve HTTPS com o certificado de origem do Cloudflare
# (TRACE_CLOUDFLARE_ORIGIN_CERT / TRACE_CLOUDFLARE_ORIGIN_KEY, padrão
# /etc/caddy/cloudflare-origem.pem e .key) e as portas 80/443 só aceitam as
# faixas de IP do Cloudflare.
#
# Pode ser executado de novo sem perder nada: cada etapa pula o que já existe.
# Ele NUNCA toca a produção: antes de qualquer mudança no host confere que esta
# VM não tem instalação, .env ou Caddyfile da produção.
set -euo pipefail
# O sudo não inclui /usr/local/bin, onde algumas VMs têm o Docker.
export PATH="/usr/local/sbin:/usr/local/bin:$PATH"

dominio="${1:-}"
repo_ssh="${TRACE_HOMOLOG_REPO_SSH:-git@github.com:dallogixempresa-max/Dallogix-Trace-Homologacao.git}"
repo_web="https://github.com/dallogixempresa-max/Dallogix-Trace-Homologacao"
root_dir=/opt/dallogix-trace-git
key_dir=/etc/dallogix-trace
key_file="$key_dir/github_deploy_ed25519"
known_hosts="$key_dir/github_known_hosts"

[[ "$EUID" -eq 0 ]] || { echo "Execute como root (sudo -i)." >&2; exit 2; }
[[ "$dominio" =~ ^[a-z0-9.-]+\.[a-z]{2,}$ && "$dominio" != "trace.dallogix.com" ]] || {
  echo "Uso: $0 <endereco-do-teste>   ex.: $0 homolog.trace.dallogix.com" >&2
  echo "O endereço não pode ser o da produção." >&2
  exit 2
}

# --- Travas antes de qualquer mudança no host (início) ---
# Recusa a VM se houver sinal de produção: .env sem TRACE_AMBIENTE=homologacao
# ou com APP_URL da produção, clone de outro repositório ou Caddyfile da
# produção. Nada no host é alterado antes desta conferência.
homolog_env_valor() {
  awk -F= -v k="$2" '$1 == k { sub(/^[^=]*=/, ""); gsub(/^[[:space:]"\047]+|[[:space:]"\047]+$/, ""); print; exit }' "$1"
}
homolog_verificar_host_de_teste() {
  local git_root="$1" app_root="$2" caddyfile="$3" env_file ambiente app_url origem
  for env_file in "$git_root/.env" "$app_root/.env"; do
    [[ -f "$env_file" ]] || continue
    ambiente="$(homolog_env_valor "$env_file" TRACE_AMBIENTE)"
    app_url="$(homolog_env_valor "$env_file" APP_URL | tr '[:upper:]' '[:lower:]')"
    if [[ "$ambiente" != "homologacao" ]]; then
      echo "ERRO: $env_file existe sem TRACE_AMBIENTE=homologacao; esta VM parece ser a produção. Nada foi alterado." >&2
      return 3
    fi
    if [[ "$app_url" =~ ://trace\.dallogix\.com(/|:|$) ]]; then
      echo "ERRO: $env_file tem APP_URL da produção ($app_url). Nada foi alterado." >&2
      return 3
    fi
  done
  if [[ -d "$git_root/.git" ]]; then
    origem="$(git -C "$git_root" config --get remote.origin.url 2>/dev/null || true)"
    if [[ "$origem" != *Dallogix-Trace-Homologacao* ]]; then
      echo "ERRO: $git_root é um clone de outro repositório ($origem); esta VM não é a de teste. Nada foi alterado." >&2
      return 3
    fi
  fi
  if [[ -f "$caddyfile" ]] && grep -Eiq '(^|[^a-z0-9.-])trace\.dallogix\.com([^a-z0-9.-]|$)' "$caddyfile"; then
    echo "ERRO: $caddyfile serve trace.dallogix.com (produção). Nada foi alterado." >&2
    return 3
  fi
  return 0
}
homolog_verificar_host_de_teste "$root_dir" /opt/dallogix-trace /etc/caddy/Caddyfile || exit 3

atras_cloudflare="${TRACE_ATRAS_CLOUDFLARE:-0}"
origem_cert="${TRACE_CLOUDFLARE_ORIGIN_CERT:-/etc/caddy/cloudflare-origem.pem}"
origem_key="${TRACE_CLOUDFLARE_ORIGIN_KEY:-/etc/caddy/cloudflare-origem.key}"
if [[ "$atras_cloudflare" == "1" && ( ! -s "$origem_cert" || ! -s "$origem_key" ) ]]; then
  echo "ERRO: atrás do Cloudflare a origem precisa de HTTPS (SSL Full strict)." >&2
  echo "Gere um Origin Certificate no Cloudflare e grave em $origem_cert e $origem_key. Nada foi alterado." >&2
  exit 2
fi
# --- Travas antes de qualquer mudança no host (fim) ---

echo "== 0/7 Memória de troca (VMs pequenas) =="
mem_mb="$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)"
if [[ "$mem_mb" -lt 4000 && -z "$(swapon --show --noheadings)" ]]; then
  # VM.Standard.E2.1.Micro tem 1 GB: sem swap o build e o MySQL ficam sem memória.
  dd if=/dev/zero of=/swapfile bs=1M count=4096 status=none
  chmod 600 /swapfile
  mkswap /swapfile >/dev/null
  swapon /swapfile
  grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
  echo "Swap de 4 GB criado (RAM: ${mem_mb} MB)."
fi

echo "== 1/7 Pacotes básicos e Docker =="
dnf -y -q install git curl jq python3 openssl dnf-plugins-core firewalld
if ! command -v docker >/dev/null 2>&1; then
  dnf config-manager --add-repo https://download.docker.com/linux/rhel/docker-ce.repo
  dnf -y -q install docker-ce docker-ce-cli containerd.io docker-compose-plugin
fi
systemctl enable --now docker

echo "== 2/7 Caddy (HTTPS automático) =="
if ! command -v caddy >/dev/null 2>&1; then
  dnf -y -q install 'dnf-command(copr)'
  dnf -y -q copr enable @caddy/caddy epel-9-"$(uname -m)" || dnf -y -q copr enable @caddy/caddy
  dnf -y -q install caddy
fi
# --- HTTPS na origem e acesso restrito ao Cloudflare (início) ---
# Atrás do Cloudflare: SSL "Full (strict)" com o certificado de origem; as
# portas 80/443 só aceitam as faixas de IP publicadas pelo Cloudflare, então
# ninguém chega à origem direto pelo IP da VM. Sem Cloudflare o Caddy emite o
# certificado sozinho (Let's Encrypt), o que exige a porta 80 aberta.
site_caddy="$dominio"
tls_caddy=""
if [[ "$atras_cloudflare" == "1" ]]; then
  faixas_cloudflare="$(curl -fsSL https://www.cloudflare.com/ips-v4; echo; curl -fsSL https://www.cloudflare.com/ips-v6)"
  faixas_validas="$(grep -E '^([0-9]{1,3}\.){3}[0-9]{1,3}/[0-9]{1,2}$|^[0-9a-fA-F:]+:[0-9a-fA-F:]*/[0-9]{1,3}$' <<< "$faixas_cloudflare" || true)"
  [[ "$(grep -c . <<< "$faixas_validas")" -ge 5 ]] || {
    echo "ERRO: não foi possível obter as faixas de IP do Cloudflare; Caddy e firewall não foram alterados." >&2
    exit 2
  }
  chown root:caddy "$origem_key" 2>/dev/null || true
  chmod 640 "$origem_key"
  tls_caddy="	tls $origem_cert $origem_key"
fi
cat > /etc/caddy/Caddyfile <<EOF
$site_caddy {
$tls_caddy
	encode gzip
	reverse_proxy 127.0.0.1:8080
}
EOF
systemctl enable --now firewalld
if [[ "$atras_cloudflare" == "1" ]]; then
  firewall-cmd --quiet --permanent --remove-service=http || true
  firewall-cmd --quiet --permanent --remove-service=https || true
  zonas_firewall=" $(firewall-cmd --permanent --get-zones) "
  [[ "$zonas_firewall" == *" trace-cloudflare "* ]] || firewall-cmd --quiet --permanent --new-zone=trace-cloudflare
  for faixa in $(firewall-cmd --permanent --zone=trace-cloudflare --list-sources); do
    firewall-cmd --quiet --permanent --zone=trace-cloudflare --remove-source="$faixa"
  done
  while read -r faixa; do
    firewall-cmd --quiet --permanent --zone=trace-cloudflare --add-source="$faixa"
  done <<< "$faixas_validas"
  firewall-cmd --quiet --permanent --zone=trace-cloudflare --add-service=https
else
  firewall-cmd --quiet --permanent --add-service=http
  firewall-cmd --quiet --permanent --add-service=https
fi
firewall-cmd --quiet --reload
# --- HTTPS na origem e acesso restrito ao Cloudflare (fim) ---

echo "== 3/7 Chave de leitura do repositório de teste =="
install -d -m 700 "$key_dir"
[[ -f "$key_file" ]] || ssh-keygen -q -t ed25519 -N '' -C "homologacao-trace" -f "$key_file"
# Grava num temporário e só troca se o download der certo: um known_hosts
# vazio pararia o deploy automático.
known_hosts_novo="$(mktemp "$key_dir/github_known_hosts.XXXXXX")"
if curl -fsSL https://api.github.com/meta | jq -r '.ssh_keys[] | "github.com " + .' > "$known_hosts_novo" && [[ -s "$known_hosts_novo" ]]; then
  chmod 644 "$known_hosts_novo"
  mv -f "$known_hosts_novo" "$known_hosts"
else
  rm -f "$known_hosts_novo"
  [[ -s "$known_hosts" ]] || { echo "ERRO: não foi possível obter as chaves SSH do GitHub." >&2; exit 2; }
fi
export GIT_SSH_COMMAND="ssh -i $key_file -o IdentitiesOnly=yes -o UserKnownHostsFile=$known_hosts -o StrictHostKeyChecking=yes"
if ! git ls-remote --quiet "$repo_ssh" HEAD >/dev/null 2>&1; then
  echo
  echo "AÇÃO NECESSÁRIA: cadastre esta chave em $repo_web/settings/keys/new"
  echo "(título: servidor de homologação; NÃO marque 'Allow write access')"
  echo
  cat "$key_file.pub"
  echo
  echo "Depois rode este script de novo."
  exit 10
fi

echo "== 4/7 Código =="
if [[ ! -d "$root_dir/.git" ]]; then
  git clone --quiet "$repo_ssh" "$root_dir"
fi
git -C "$root_dir" config core.sshCommand "$GIT_SSH_COMMAND"
install -d /opt/dallogix-trace
mkdir -p "$root_dir/armazenamento"
[[ -e /opt/dallogix-trace/armazenamento ]] || ln -s "$root_dir/armazenamento" /opt/dallogix-trace/armazenamento

echo "== 5/7 Configuração (.env) =="
env_file="$root_dir/.env"
if [[ ! -f "$env_file" ]]; then
  umask 077
  sed \
    -e "s#^APP_URL=.*#APP_URL=https://$dominio#" \
    -e "s#^MYSQL_PASSWORD=.*#MYSQL_PASSWORD=$(openssl rand -hex 24)#" \
    -e "s#^MYSQL_ROOT_PASSWORD=.*#MYSQL_ROOT_PASSWORD=$(openssl rand -hex 24)#" \
    -e "s#^TRACE_DEVICE_TOKEN=.*#TRACE_DEVICE_TOKEN=$(openssl rand -hex 32)#" \
    -e "s#^TRACE_READINESS_TOKEN=.*#TRACE_READINESS_TOKEN=$(openssl rand -hex 32)#" \
    "$root_dir/homologacao/env.homologacao.example" > "$env_file"
  if [[ "$mem_mb" -lt 4000 ]]; then
    sed -i 's#^TRACE_MYSQL_MEM_LIMIT=.*#TRACE_MYSQL_MEM_LIMIT=512m#' "$env_file"
  fi
  chmod 600 "$env_file"
  echo "Criado $env_file com senhas novas (diferentes da produção)."
else
  echo "Mantido o $env_file existente."
fi
grep -q '^COMPOSE_PROFILES=' "$env_file" || echo 'COMPOSE_PROFILES=' >> "$env_file"
. "$root_dir/homologacao/comum.sh"
homolog_exigir_servidor_de_teste "$env_file"

echo "== 6/7 Subindo o Trace =="
cd "$root_dir"
TRACE_DEPLOY_COMMIT="$(git rev-parse HEAD)" TRACE_ENV_CHECK_SKIP_DATABASE=1 \
  bash scripts/deploy_production.sh "$env_file" up -d --build --remove-orphans
bash scripts/migrate.sh
systemctl enable --now caddy
systemctl reload caddy || true

echo "== 7/7 Deploy automático (main do repositório de teste, a cada 5 min) =="
install -m 644 deploy/systemd/dallogix-trace-git-deploy.service /etc/systemd/system/
install -m 644 deploy/systemd/dallogix-trace-git-deploy.timer /etc/systemd/system/
install -d /etc/systemd/system/dallogix-trace-git-deploy.service.d
install -m 644 homologacao/systemd/homologacao.conf /etc/systemd/system/dallogix-trace-git-deploy.service.d/
systemctl daemon-reload
systemctl enable --now dallogix-trace-git-deploy.timer

for _ in {1..30}; do
  if curl -fsS --max-time 5 http://127.0.0.1:8080/api/health.php; then
    echo
    echo "Servidor de teste no ar. Endereço: https://$dominio"
    echo "Próximos passos: copiar o banco da produção (homologacao/README.md) ou criar a conta mestre."
    exit 0
  fi
  sleep 3
done
echo "ERRO: o Trace subiu mas o health check não respondeu. Veja: docker compose ps" >&2
exit 12
