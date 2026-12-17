# Ablauf
# - Du setzt in bildnachweis.xml <version> und <creationDate> hoch und ergänzt den Eintrag in changelog.xml.
# - Alle anderen Änderungen committest du wie gewohnt vorher. Das Skript bricht ab, wenn außer Manifest und Changelog noch etwas offen ist.
# - Du führst Release: Commit, Tag & Push aus. Das Skript legt den Commit „Release vX.X.X“ an, setzt den Tag und pusht beides.
# - Nach dem grünen Workflow führst du Release: update.xml holen aus, weil der Workflow update.xml selbst in main committet.
# Hinweise
# - Reihenfolge der Version: Die Version musst du nicht im Skript ändern, nur beim Task eintippen. Stimmt sie nicht mit dem Manifest überein, bricht das Skript ab.
# - Fehlgeschlagener Workflow: Schlägt er nach dem Push fehl, existiert der Tag schon. Dann musst du ihn lokal und remote löschen (git tag -d vX.X.X und git push origin :refs/tags/vX.X.X), bevor du es erneut versuchst.

param(
    # Release-Version ohne "v" (z. B. 1.0.10)
    [Parameter(Mandatory = $true)]
    [string]$Version,
    # Nur pruefen, nichts committen, taggen oder pushen
    [switch]$CheckOnly
)

$ErrorActionPreference = 'Stop'

# Im Projektroot arbeiten (Ordner oberhalb von .vscode)
$root = Resolve-Path (Join-Path $PSScriptRoot '..')
Set-Location $root

function Invoke-Git {
    & git @args
    if ($LASTEXITCODE -ne 0) { throw "git $($args -join ' ') ist fehlgeschlagen." }
}

try {
    $Version = $Version.Trim().TrimStart('v')
    $tag     = "v$Version"

    # 1. Version im Manifest pruefen (wie im Workflow)
    [xml]$manifest = Get-Content -Path 'bildnachweis.xml' -Encoding UTF8
    $manifestVersion = $manifest.extension.version.Trim()
    if ($manifestVersion -ne $Version) {
        throw "Version im Manifest ($manifestVersion) passt nicht zur Release-Version ($Version)."
    }

    # 2. Changelog-Eintrag pruefen (wie im Workflow)
    [xml]$changelog = Get-Content -Path 'changelog.xml' -Encoding UTF8
    $entry = $changelog.SelectNodes('//changelog') | Where-Object {
        $_.element.Trim() -eq 'bildnachweis' -and $_.version.Trim() -eq $Version
    } | Select-Object -First 1
    if (-not $entry) {
        throw "changelog.xml enthaelt keinen Eintrag fuer Version $Version."
    }
    $itemCount = @($entry.SelectNodes('.//item') | Where-Object { $_.InnerText.Trim() }).Count
    if ($itemCount -eq 0) {
        throw "Der Eintrag fuer Version $Version in changelog.xml hat keine Punkte."
    }

    # 3. Git-Zustand pruefen
    $branch = (& git rev-parse --abbrev-ref HEAD).Trim()
    if ($branch -ne 'main') {
        throw "Aktueller Branch ist '$branch', Releases werden von 'main' erstellt."
    }

    Invoke-Git fetch origin --tags

    $behind = [int](& git rev-list --count 'HEAD..origin/main')
    if ($behind -gt 0) {
        throw "Lokaler main liegt $behind Commit(s) hinter origin/main. Erst 'git pull' ausfuehren."
    }

    & git rev-parse -q --verify "refs/tags/$tag" | Out-Null
    if ($LASTEXITCODE -eq 0) {
        throw "Tag $tag existiert bereits."
    }

    # Nur Manifest und Changelog duerfen noch offen sein, alles andere muss vorher committet sein
    $allowed = 'bildnachweis.xml', 'changelog.xml'
    $others  = @(& git status --porcelain | ForEach-Object { $_.Substring(3).Trim('"') } |
                 Where-Object { $allowed -notcontains $_ })
    if ($others.Count -gt 0) {
        throw "Es gibt uncommittete Aenderungen ausser Manifest und Changelog:`n  " + ($others -join "`n  ")
    }

    Write-Host "Alle Pruefungen fuer $tag bestanden (Changelog mit $itemCount Punkten)." -ForegroundColor Green

    if ($CheckOnly) {
        exit 0
    }

    # 4. Release-Commit (nur falls Manifest/Changelog noch offen sind), Tag und Push
    Invoke-Git add bildnachweis.xml changelog.xml
    & git diff --staged --quiet
    if ($LASTEXITCODE -ne 0) {
        Invoke-Git commit -m "Release $tag"
    }

    Invoke-Git tag $tag
    Invoke-Git push origin main $tag

    Write-Host "Release $tag gepusht. Der GitHub-Workflow baut jetzt ZIP und Release." -ForegroundColor Green
    Write-Host "Danach den Task 'Release: update.xml holen' ausfuehren." -ForegroundColor Cyan
}
catch {
    Write-Host "FEHLER: $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}