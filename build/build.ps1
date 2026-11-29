<#
.SYNOPSIS
    Packs the module folder into artifacts/deployseal-<version>.zip, ready for the back office's
    Module Manager (Upload a module) and for the PrestaShop Addons marketplace.

.DESCRIPTION
    Portable: runs on Windows PowerShell 5.1 and PowerShell 7 on Linux and macOS.

      1. reads the version from $this->version in deployseal/deployseal.php and checks that
         CHANGELOG.md has a section for it,
      2. checks the Addons rules this repository can check by itself: an index.php in every folder,
         the _PS_VERSION_ guard in every PHP file except those index.php files, and the licence
         header in every PHP and template file,
      3. zips deployseal/ so the archive root holds one folder, "deployseal/", with entry names in
         forward slashes (Compress-Archive on Windows PowerShell writes backslashes, which unzip on
         Linux turns into flat files), and adds LICENSE as deployseal/LICENSE,
      4. prints the SHA-256 of the zip.

.EXAMPLE
    ./build/build.ps1
#>
[CmdletBinding()]
param(
    [string]$OutDir
)

$ErrorActionPreference = "Stop"
$repo = (Resolve-Path (Join-Path $PSScriptRoot "..")).Path
$moduleDir = Join-Path $repo "deployseal"
if (-not $OutDir) { $OutDir = Join-Path $repo "artifacts" }

# --- 1. Version -------------------------------------------------------------------------------------
$main = Get-Content (Join-Path $moduleDir "deployseal.php") -Raw
$version = [regex]::Match($main, "\`$this->version\s*=\s*'([^']+)'").Groups[1].Value
if (-not $version) { throw "No `$this->version in deployseal/deployseal.php." }
$changelog = Get-Content (Join-Path $repo "CHANGELOG.md") -Raw
if ($changelog -notmatch "(?m)^## \[?$([regex]::Escape($version))\]?") { throw "CHANGELOG.md has no section for $version." }
Write-Host "DeploySeal for PrestaShop $version"

# --- 2. Addons rules ----------------------------------------------------------------------------------
$problems = @()
$dirs = @(Get-Item $moduleDir) + @(Get-ChildItem -Path $moduleDir -Recurse -Directory)
foreach ($dir in $dirs) {
    if (-not (Test-Path (Join-Path $dir.FullName "index.php"))) { $problems += "no index.php in $($dir.FullName)" }
}
$sources = Get-ChildItem -Path $moduleDir -Recurse -File -Include *.php, *.tpl
foreach ($file in $sources) {
    $text = Get-Content $file.FullName -Raw -Encoding UTF8
    if ($text -notmatch "@license\s+https://opensource\.org/licenses/MIT") { $problems += "no licence header in $($file.FullName)" }
    if ($file.Extension -eq ".php" -and $file.Name -ne "index.php" -and $text -notmatch "if \(!defined\('_PS_VERSION_'\)\) \{\s*exit;") {
        $problems += "no _PS_VERSION_ guard in $($file.FullName)"
    }
    if ($text.IndexOf([char]0x2013) -ge 0 -or $text.IndexOf([char]0x2014) -ge 0) { $problems += "an en or em dash in $($file.FullName)" }
}
# config.xml is what PrestaShop reads for the module's name before it has instantiated the module
# (Module::getModuleName, used by the module list and by this module's own inventory item). It is
# shipped so a fresh upload names itself "DeploySeal" at once; it must agree with deployseal.php.
$configXml = Join-Path $moduleDir "config.xml"
if (-not (Test-Path $configXml)) { $problems += "no config.xml in $moduleDir" } else {
    [xml]$config = Get-Content $configXml -Raw -Encoding UTF8
    $displayName = [regex]::Match($main, "\`$this->displayName\s*=\s*\`$this->trans\('([^']+)'").Groups[1].Value
    $tab = [regex]::Match($main, "\`$this->tab\s*=\s*'([^']+)'").Groups[1].Value
    if ($config.module.name -ne "deployseal") { $problems += "config.xml: name is '$($config.module.name)', want 'deployseal'" }
    if ($config.module.version.InnerText -ne $version) { $problems += "config.xml: version is '$($config.module.version.InnerText)', deployseal.php says '$version'" }
    if ($config.module.displayName.InnerText -ne $displayName) { $problems += "config.xml: displayName is '$($config.module.displayName.InnerText)', deployseal.php says '$displayName'" }
    if ($config.module.tab.InnerText -ne $tab) { $problems += "config.xml: tab is '$($config.module.tab.InnerText)', deployseal.php says '$tab'" }
}
if ($problems.Count -gt 0) { $problems | ForEach-Object { Write-Error $_ -ErrorAction Continue }; throw "Addons checks failed." }
Write-Host "Addons checks passed: index.php in $($dirs.Count) folders, header and guard in $($sources.Count) files"

# --- 3. Zip with forward slashes, module folder at the root ---------------------------------------
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null
$zipPath = Join-Path $OutDir "deployseal-$version.zip"
if (Test-Path $zipPath) { Remove-Item $zipPath -Force }

$entries = @()
foreach ($file in (Get-ChildItem -Path $moduleDir -Recurse -File | Where-Object { $_.Name -notmatch '^(\.DS_Store|\.gitkeep|config_[a-z]{2}\.xml)$' } | Sort-Object FullName)) {
    $relative = $file.FullName.Substring($moduleDir.Length).TrimStart('\', '/') -replace '\\', '/'
    $entries += [pscustomobject]@{ Name = "deployseal/$relative"; File = $file }
}
$entries += [pscustomobject]@{ Name = "deployseal/LICENSE"; File = (Get-Item (Join-Path $repo "LICENSE")) }

$stream = [System.IO.File]::Open($zipPath, [System.IO.FileMode]::CreateNew)
try {
    $zip = New-Object System.IO.Compression.ZipArchive($stream, [System.IO.Compression.ZipArchiveMode]::Create)
    try {
        foreach ($e in $entries) {
            $entry = $zip.CreateEntry($e.Name, [System.IO.Compression.CompressionLevel]::Optimal)
            $entry.LastWriteTime = [DateTimeOffset]$e.File.LastWriteTimeUtc
            $in = [System.IO.File]::OpenRead($e.File.FullName)
            $out = $entry.Open()
            try { $in.CopyTo($out) } finally { $out.Dispose(); $in.Dispose() }
        }
    } finally { $zip.Dispose() }
} finally { $stream.Dispose() }

# --- 4. Report -------------------------------------------------------------------------------------
$hash = (Get-FileHash -Algorithm SHA256 $zipPath).Hash.ToLowerInvariant()
Write-Host "Wrote $zipPath ($($entries.Count) files)"
Write-Host "SHA-256 $hash"
