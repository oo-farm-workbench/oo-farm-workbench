$ErrorActionPreference = 'Stop'
$models = Join-Path (Split-Path $PSScriptRoot -Parent) '.speech-models'
New-Item -ItemType Directory -Path $models -Force | Out-Null
$model = Join-Path $models 'ggml-small-q5_1.bin'
$sha = '6fe57ddcfdd1c6b07cdcc73aaf620810ce5fc771'
if ((Test-Path -LiteralPath $model) -and (Get-FileHash -Algorithm SHA1 -LiteralPath $model).Hash -eq $sha) { return }
$download = "$model.download"
Write-Output 'Downloading the local Whisper speech model (181 MiB).'
curl.exe --fail --location --retry 2 --silent --show-error 'https://huggingface.co/ggerganov/whisper.cpp/resolve/main/ggml-small-q5_1.bin' --output $download
if ($LASTEXITCODE -or (Get-FileHash -Algorithm SHA1 -LiteralPath $download).Hash -ne $sha) {
    throw 'The Whisper model did not download correctly.'
}
Move-Item -LiteralPath $download -Destination $model -Force
