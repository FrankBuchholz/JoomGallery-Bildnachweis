$ErrorActionPreference = 'Stop'

# Im Projektroot arbeiten (Ordner oberhalb von .vscode)
$root = Resolve-Path (Join-Path $PSScriptRoot '..')
Set-Location $root

# Inhalt identisch zum zip-Befehl in release.yml
$items = 'bildnachweis.xml', 'script.php', 'forms', 'language', 'services', 'src', 'LICENSE'

try {
    # Version aus bildnachweis.xml fuer den Dateinamen
    [xml]$manifest = Get-Content -Path 'bildnachweis.xml' -Encoding UTF8
    $version = $manifest.extension.version.Trim()

    $distDir = Join-Path $root 'dist'
    $zipName = "plg_task_bildnachweis_v$version.zip"
    $zipFile = Join-Path $distDir $zipName

    foreach ($item in $items) {
        if (-not (Test-Path $item)) {
            throw "'$item' fehlt, ist aber im Release-ZIP vorgesehen (siehe release.yml)."
        }
    }

    New-Item -ItemType Directory -Path $distDir -Force | Out-Null
    if (Test-Path $zipFile) {
        Remove-Item $zipFile -Force
    }

    Write-Host "Erstelle $zipName ..." -ForegroundColor Cyan
    # tar.exe schreibt Pfade mit Schraegstrichen (Compress-Archive in PS 5.1 nutzt Backslashes -> Joomla-Problem)
    tar.exe -a -c -f "$zipFile" @items
    if ($LASTEXITCODE -ne 0) { throw 'Erstellen des ZIP-Archivs fehlgeschlagen!' }

    Write-Host "Fertig! dist/$zipName wurde erstellt." -ForegroundColor Green
}
catch {
    Write-Host "FEHLER: $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}