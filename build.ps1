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

# Not Compress-Archive: on Windows it writes backslashes as the path
# separator inside zip entries (e.g. "fields\connector.php"). The zip format
# requires forward slashes, so a Linux-hosted Joomla site's PHP ZipArchive
# extracts that as a literal filename containing a backslash instead of
# fields/connector.php, and the plugin's form field type fails to load.
# Adding file entries manually with normalized "/" paths sidesteps this.
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$zip = [System.IO.Compression.ZipFile]::Open($dest, [System.IO.Compression.ZipArchiveMode]::Create)
try {
    Get-ChildItem -Path $source -Recurse -File | ForEach-Object {
        $relativePath = $_.FullName.Substring($source.Length + 1) -replace '\\', '/'
        [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, $_.FullName, $relativePath) | Out-Null
    }
} finally {
    $zip.Dispose()
}

Write-Host "Package created: $dest"
