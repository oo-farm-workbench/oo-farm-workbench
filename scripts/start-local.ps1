param([switch]$WithSql, [switch]$WithVoice)
$ErrorActionPreference = 'Stop'
Push-Location (Split-Path $PSScriptRoot -Parent)
try {
    if (!$env:OO_FARM_DB_PASSWORD -and !(Test-Path -LiteralPath '.env')) {
        $bytes = New-Object byte[] 24
        $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
        try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
        $password = [BitConverter]::ToString($bytes).Replace('-', '')
        Set-Content -LiteralPath '.env' -Value ('OO_FARM_DB_PASSWORD=' + $password) -Encoding ascii
    }
    $profile = @()
    if ($WithSql) { $profile += @('--profile', 'db-tools') }
    if ($WithVoice) {
        & (Join-Path $PSScriptRoot 'setup-voice-model.ps1')
        $env:OO_FARM_WHISPER_URL = 'http://speech:8080/inference'
        $profile += @('--profile', 'voice')
    }
    docker compose @profile up -d --build --wait
    if ($LASTEXITCODE) { throw 'Docker Compose could not start the workbench. Check the Docker Desktop status and the output above.' }
    docker compose port web 8080
    if ($WithSql) { docker compose --profile db-tools port phpmyadmin 80 }
} finally {
    Pop-Location
}
