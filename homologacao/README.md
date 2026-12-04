# Homologação do Dallogix Trace

Este repositório (**Dallogix-Trace-Homologacao**) é a cópia de teste do
**Dallogix-Trace-Code**. Tudo o que é novo entra aqui primeiro, roda num
servidor Oracle e num PC industrial de teste, e só depois de aprovado vai para
o repositório de produção e para `trace.dallogix.com`.

```
 nova funcionalidade ──PR──► main (teste) ──5 min──► servidor de teste  (trace.santocloud.com.br)
                                   │                       ▲
                                   │                       └── PC industrial de teste
                                   │
                      aprovado ────┴──► enviar-para-producao.sh ──PR──► Dallogix-Trace-Code main
                                                                          │
                                                                tag vX.Y.Z (release atual)
                                                                          ▼
                                                                  trace.dallogix.com
```

## Regras

1. Toda mudança nova vira um pull request **neste** repositório, para a `main`.
   O GitHub gera o instalador de revisão do PC (`TraceSetup-review-N`) em cada PR.
2. O que entra na `main` daqui sobe sozinho no servidor de teste em até 5 minutos.
3. Só junte na `main` daqui o que você pretende levar para a produção. Se algo
   reprovar no teste, reverta (`git revert`) antes de enviar.
4. Aprovado no servidor e no PC de teste: rode `homologacao/enviar-para-producao.sh`
   e aceite o pull request no Dallogix-Trace-Code. A produção continua mudando só
   pelo processo de release já existente (tag `vX.Y.Z`).
5. Depois que a produção aceitar, rode `homologacao/sincronizar-com-producao.sh`
   para o teste ficar igual à produção.

A produção e o teste nunca compartilham senhas, tokens, banco ou endereço. Os
workflows de release só rodam no repositório de produção (guarda
`github.repository` em `.github/workflows/windows-installer.yml`): criar uma tag
aqui não publica nada.

## Servidor de teste (VM Oracle)

Pré-requisitos, feitos uma vez por você:

- VM Oracle Linux 9 (pode ser Ampere A1 com 1 OCPU e 6 GB dentro da franquia).
- Lista de segurança/NSG da OCI liberando entrada TCP 443 (de preferência só
  das [faixas do Cloudflare](https://www.cloudflare.com/ips/)) e SSH só do seu IP.
- Registro DNS A `trace.santocloud.com.br` apontando para o IP público da VM,
  com o proxy do Cloudflare ligado e SSL/TLS em **Full (strict)** (nunca
  "Flexível": nele a senha trafega sem criptografia entre o Cloudflare e a VM).
- Um **Origin Certificate** gerado no Cloudflare (SSL/TLS → Origin Server),
  gravado na VM em `/etc/caddy/cloudflare-origem.pem` e
  `/etc/caddy/cloudflare-origem.key` (ou informe outros caminhos em
  `TRACE_CLOUDFLARE_ORIGIN_CERT` e `TRACE_CLOUDFLARE_ORIGIN_KEY`).

Instalação (na VM, como root):

```bash
curl -fsSL -o instalar-servidor-teste.sh \
  https://raw.githubusercontent.com/dallogixempresa-max/Dallogix-Trace-Homologacao/main/homologacao/instalar-servidor-teste.sh
# repositório privado: copie o arquivo pelo scp se o curl pedir login
TRACE_ATRAS_CLOUDFLARE=1 bash instalar-servidor-teste.sh trace.santocloud.com.br
```

Antes de mudar qualquer coisa na VM o script confere que ela não é a produção:
recusa se já existir `.env` sem `TRACE_AMBIENTE=homologacao` ou com `APP_URL`
da produção, clone de outro repositório em `/opt/dallogix-trace-git` ou um
Caddyfile que sirva `trace.dallogix.com`. Com `TRACE_ATRAS_CLOUDFLARE=1` ele
também exige o certificado de origem, configura o Caddy com HTTPS na origem e
fecha as portas 80/443 no firewalld para tudo que não seja do Cloudflare.

Na primeira execução o script mostra uma chave pública: cadastre em
**Settings → Deploy keys** deste repositório (sem permissão de escrita) e rode
o script de novo. Ele instala Docker, Caddy (HTTPS na origem), o código em
`/opt/dallogix-trace-git`, gera um `.env` com senhas novas a partir de
`homologacao/env.homologacao.example` e liga o deploy automático da `main`
(`homologacao/systemd/homologacao.conf`).

### Dados: cópia da produção

Na **produção** (só leitura do banco, não para nada):

```bash
cd /opt/dallogix-trace-git
sudo TRACE_COMPOSE_ENV_FILE=.env TRACE_COMPOSE_PRODUCTION=1 \
  bash scripts/backup_db.sh /root/para-homologacao
```

Copie o `.sql` e o `.sql.sha256` gerados para o servidor de teste e rode lá:

```bash
cd /opt/dallogix-trace-git
read -rs -p 'Senha de teste: ' TRACE_SENHA_TESTE; export TRACE_SENHA_TESTE
sudo --preserve-env=TRACE_SENHA_TESTE \
  bash homologacao/copiar-banco-producao.sh /root/trace_local_XXXX.sql --confirmar
```

O script se recusa a rodar se o `.env` não tiver `TRACE_AMBIENTE=homologacao`
ou se o `APP_URL` for o da produção. Ele salva o banco de teste anterior,
importa a cópia, **anonimiza** as credenciais, aplica as migrations da versão
em teste e confere a saúde.

A anonimização é o padrão e `TRACE_SENHA_TESTE` (mínimo 8 caracteres) é
obrigatória: todos os usuários da cópia passam a entrar com essa senha, e os
códigos de ativação e os tokens de dispositivo, de sincronização dos PCs e de
integração da produção são invalidados (um PC de produção não consegue falar
com o teste; vincule o PC de teste com um código novo gerado no Central de
teste). Se a anonimização falhar, a cópia é descartada e o banco fica vazio
(o anterior está em `armazenamento/backups/antes-copia-producao/`).

Só com a flag explícita `--manter-senhas-producao` (depois de `--confirmar`) as
senhas e tokens ficam iguais aos da produção; evite. Sem cópia, crie a conta
mestre com `scripts/provision_first_admin.php` como descrito em
`deploy/oracle/README.md`.

## PC industrial de teste (Windows)

1. Instale com o `TraceSetup.exe` (release atual ou o de revisão de um PR daqui).
   Na etapa do Central informe `https://trace.santocloud.com.br`, nunca o da produção.
2. Marque o PC como de teste: em `C:\DallogixTrace\.env` acrescente a linha
   `TRACE_AMBIENTE=homologacao`. Sem ela o script de atualização abaixo para
   sem mudar nada.
3. Vincule o PC a uma Dala no Central de **teste**.
4. Para receber cada nova versão de teste, rode como Administrador:

   ```powershell
   powershell -ExecutionPolicy Bypass -File C:\DallogixTrace\homologacao\windows\Atualizar-PC-Teste.ps1
   ```

   Na primeira vez, copie o script deste repositório para o PC. Antes de mudar
   qualquer coisa ele confere `TRACE_AMBIENTE=homologacao` e que o `.env` não
   aponta para `trace.dallogix.com`; depois baixa a `main` daqui, desativa a
   atualização automática de produção do PC, copia o código preservando `.env`,
   `config` e `armazenamento`, reconstrói os contêineres e aplica as migrations.

Sem CLP ligado, use o simulador Modbus (perfil `simulation`). Com CLP real, as
escritas continuam bloqueadas até vincular a Dala e habilitar explicitamente.

## Enviar para a produção

```bash
git clone https://github.com/dallogixempresa-max/Dallogix-Trace-Homologacao.git
cd Dallogix-Trace-Homologacao
bash homologacao/enviar-para-producao.sh      # cria a branch homologado/AAAAMMDD-HHMM no Dallogix-Trace-Code
# abra e aceite o PR no link mostrado; depois faça a release normal (tag vX.Y.Z)
bash homologacao/sincronizar-com-producao.sh  # deixa o teste igual à produção
```
