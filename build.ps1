# Build the Joomla-installable ZIP for the Site Vigil system plugin.
# Run from the site-vigil-joomla directory:
#   .\build.ps1

$source = Join-Path $PSScriptRoot "plg_system_sitevigil"
$distDir = Join-Path $PSScriptRoot "dist"
$dest = Join-Path $distDir "plg_system_sitevigil.zip"

New-Item -ItemType Directory -Force -Path $distDir | Out-Null

if (Test-Path $dest) {
    Remove-Item $dest -Force
}

Compress-Archive -Path "$source\*" -DestinationPath $dest

Write-Host "Package created: $dest"
