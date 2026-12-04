<#
.SYNOPSIS
  Atualiza o PC INDUSTRIAL DE TESTE com a versão em homologação.

.DESCRIPTION
  Use somente no PC de teste, nunca num PC de produção.
  O PC precisa ter sido instalado antes com o TraceSetup.exe (pasta C:\DallogixTrace)
  e estar com o Git for Windows logado na conta do GitHub da empresa.

  O script:
    1. antes de qualquer mudança, confere que o .env tem TRACE_AMBIENTE=homologacao
       e não aponta para trace.dallogix.com (senão para sem alterar nada);
    2. baixa (ou atualiza) o repositório Dallogix-Trace-Homologacao em C:\DallogixTrace-homologacao;
    3. desliga a atualização automática de produção neste PC, para a versão de teste não ser trocada;
    4. copia o código para C:\DallogixTrace preservando .env, config e armazenamento;
    5. reconstrói os contêineres, aplica migrations e confere a saúde.

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File .\Atualizar-PC-Teste.ps1
#>
param(
    [string]$InstallRoot = 'C:\DallogixTrace',
    [string]$SourceRoot = 'C:\DallogixTrace-homologacao',
    [string]$Branch = 'main',
    [string]$Repository = 'https://github.com/dallogixempresa-max/Dallogix-Trace-Homologacao.git'
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$principal = [Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Abra o PowerShell como Administrador.'
}
$envFile = Join-Path $InstallRoot '.env'
if (-not (Test-Path -LiteralPath $envFile -PathType Leaf)) {
    throw "Instalação não encontrada em $InstallRoot. Instale primeiro com o TraceSetup.exe."
}

function Get-EnvValue([string]$Name) {
    foreach ($line in Get-Content -LiteralPath $envFile) {
        if ($line -match "^\s*$([regex]::Escape($Name))=(.*)$") { return $Matches[1].Trim().Trim('"').Trim("'") }
    }
    return ''
}

# Trava antes de qualquer mudança neste PC: só segue em PC marcado como
# homologação e sem Central de produção no .env. Assim um PC de produção não
# fica com a atualização automática desligada nem recebe a versão de teste.
Write-Host '== 1/5 Conferindo que este é o PC de teste =='
$ambiente = Get-EnvValue 'TRACE_AMBIENTE'
if ($ambiente -ne 'homologacao') {
    throw "Este PC não está marcado com TRACE_AMBIENTE=homologacao em $envFile. Nada foi alterado. Use este script só no PC de teste."
}
$central = Get-EnvValue 'TRACE_CENTRAL_URL'
foreach ($key in @('TRACE_CENTRAL_URL', 'SYNC_REMOTE_URL', 'SYNC_REMOTE_BATCH_URL')) {
    if ((Get-EnvValue $key) -match '://trace\.dallogix\.com') {
        throw "$key aponta para a PRODUÇÃO. Nada foi alterado. Troque para o endereço do Central de teste antes de continuar."
    }
}
Write-Host "Central de teste: $central"

Write-Host '== 2/5 Código de homologação =='
$git = (Get-Command git.exe -ErrorAction SilentlyContinue)
if (-not $git) { throw 'Git for Windows não encontrado.' }
if (-not (Test-Path -LiteralPath (Join-Path $SourceRoot '.git'))) {
    & git.exe clone --quiet $Repository $SourceRoot
    if ($LASTEXITCODE -ne 0) { throw 'Não foi possível clonar o repositório de teste (login do GitHub no Git?).' }
}
& git.exe -C $SourceRoot fetch --quiet origin $Branch
if ($LASTEXITCODE -ne 0) { throw 'Falha ao buscar a versão de teste.' }
& git.exe -C $SourceRoot checkout --quiet --force --detach FETCH_HEAD
$commit = (& git.exe -C $SourceRoot rev-parse HEAD).Trim()
Write-Host "Versão de teste: $commit"

Write-Host '== 3/5 Desligando a atualização automática de produção neste PC =='
foreach ($task in @('Dallogix Trace Atualizacao Estavel', 'Dallogix Trace Atualizacao')) {
    if (Get-ScheduledTask -TaskName $task -ErrorAction SilentlyContinue) {
        Disable-ScheduledTask -TaskName $task | Out-Null
        Write-Host "Tarefa desativada: $task"
    }
}

Write-Host '== 4/5 Copiando o código (preservando .env, config e armazenamento) =='
& robocopy.exe $SourceRoot $InstallRoot /E /NFL /NDL /NJH /NJS /NP `
    /XD (Join-Path $SourceRoot '.git') (Join-Path $SourceRoot 'armazenamento') (Join-Path $SourceRoot 'config') `
    /XF '.env' | Out-Null
if ($LASTEXITCODE -ge 8) { throw "robocopy falhou com código $LASTEXITCODE." }
Set-Content -LiteralPath (Join-Path $InstallRoot 'trace-build-commit.txt') -Value $commit -Encoding ascii

Write-Host '== 5/5 Reconstruindo e conferindo =='
$dockerBin = Join-Path $env:ProgramFiles 'Docker\Docker\resources\bin'
if (Test-Path -LiteralPath $dockerBin) { $env:PATH = "$dockerBin;$env:PATH" }
$env:TRACE_COMMIT = $commit
$env:TRACE_VERSION = "homologacao-$($commit.Substring(0, 7))"
& docker.exe compose --project-directory $InstallRoot --env-file $envFile --profile industrial up -d --build --remove-orphans
if ($LASTEXITCODE -ne 0) { throw 'docker compose falhou.' }
$gitBash = Join-Path $env:ProgramFiles 'Git\bin\bash.exe'
Push-Location $InstallRoot
try {
    & $gitBash scripts/migrate.sh
    if ($LASTEXITCODE -ne 0) { throw 'Migrations falharam.' }
} finally { Pop-Location }

$port = Get-EnvValue 'WEB_PORT'
if (-not $port) { $port = '8080' }
for ($i = 0; $i -lt 30; $i++) {
    try {
        $health = Invoke-RestMethod -Uri "http://127.0.0.1:$port/api/health.php" -TimeoutSec 5
        if ($health.status -eq 'ok') {
            Write-Host "PC de teste atualizado para $commit e saudável."
            exit 0
        }
    } catch { }
    Start-Sleep -Seconds 2
}
throw 'O Trace subiu, mas o health check não ficou ok. Veja docker compose ps e armazenamento\logs.'
