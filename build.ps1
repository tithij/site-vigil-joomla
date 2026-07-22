# Build the Joomla-installable ZIP for the Site Vigil system plugin.
# Run from the site-vigil-joomla directory:
#   .\build.ps1

$source = Join-Path $PSScriptRoot "plg_system_sitevigil"
$distDir = Join-Path $PSScriptRoot "dist"

$xml = [xml](Get-Content (Join-Path $source "sitevigil.xml"))
$version = $xml.extension.version
if (-not $version) {
    Write-Error "Could not read <version> from sitevigil.xml"
    exit 1
}

$dest = Join-Path $distDir "site-vigil-joomla-$version.zip"

New-Item -ItemType Directory -Force -Path $distDir | Out-Null

if (Test-Path $dest) {
    Remove-Item $dest -Force
}

Compress-Archive -Path "$source\*" -DestinationPath $dest

Write-Host "Package created: $dest"
