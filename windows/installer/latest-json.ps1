# latest.json üretir: {version, sha256 (küçük hex), notes}
# Hazırlayan: Mehmet BALKAY
param(
    [Parameter(Mandatory = $true)][string]$Version,
    [Parameter(Mandatory = $true)][string]$Installer,
    [Parameter(Mandatory = $true)][string]$Out,
    [string]$Notes = ""
)
$ErrorActionPreference = 'Stop'
$sha = (Get-FileHash -Algorithm SHA256 -LiteralPath $Installer).Hash.ToLowerInvariant()
$obj = [ordered]@{ version = $Version; sha256 = $sha; notes = $Notes }
$json = $obj | ConvertTo-Json -Compress
[System.IO.File]::WriteAllText($Out, $json, (New-Object System.Text.UTF8Encoding($false)))
Write-Host "latest.json: $json"
