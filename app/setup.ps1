$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
try { [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12 } catch { }

$here = $PSScriptRoot
$work = Join-Path $here 'tmp'
$dest = Join-Path $here 'php'
$stage = Join-Path $work 'php-new'

function Fail([string]$m) {
    Write-Host ('  setup  ' + $m) -ForegroundColor Red
    exit 1
}

try {
    New-Item -ItemType Directory -Force -Path $work | Out-Null
    $base = 'https://windows.php.net/downloads/releases/'
    Write-Host '  setup  reading the PHP release list from windows.php.net'
    $rel = Invoke-RestMethod -Uri ($base + 'releases.json') -UseBasicParsing
    $best = $null
    foreach ($p in $rel.PSObject.Properties) {
        $v = $p.Value
        if (-not $v.version) { continue }
        try { $ver = [version]$v.version } catch { continue }
        if ($ver.Major -lt 8) { continue }
        $key = $v.PSObject.Properties.Name | Where-Object { $_ -match '^nts-vs\d+-x64$' } | Select-Object -First 1
        if (-not $key) { continue }
        $zip = $v.PSObject.Properties[$key].Value.zip
        if (-not $zip) { continue }
        if (-not $best -or $ver -gt $best.ver) { $best = @{ ver = $ver; zip = $zip } }
    }
    if (-not $best) { Fail 'no PHP 8 x64 build was found in the release list' }

    $file = Join-Path $work ('php-' + $best.zip.path)
    Write-Host ('  setup  downloading PHP ' + $best.ver + ' (about 30 MB)')
    Invoke-WebRequest -Uri ($base + $best.zip.path) -OutFile $file -UseBasicParsing

    $got = (Get-FileHash -Algorithm SHA256 -Path $file).Hash.ToLower()
    if ($got -ne ([string]$best.zip.sha256).ToLower()) {
        Remove-Item $file -Force
        Fail 'the download is corrupted (SHA256 does not match), run again'
    }

    if (Test-Path $stage) { Remove-Item $stage -Recurse -Force }
    Expand-Archive -Path $file -DestinationPath $stage -Force
    Remove-Item $file -Force

    $keep = @('php.exe', 'php8.dll', 'license.txt')
    Get-ChildItem -LiteralPath $stage -File | Where-Object { $keep -notcontains $_.Name } | Remove-Item -Force
    Get-ChildItem -LiteralPath $stage -Directory | Where-Object { $_.Name -ne 'ext' } | Remove-Item -Recurse -Force
    Get-ChildItem -LiteralPath (Join-Path $stage 'ext') -File | Where-Object { $_.Name -ne 'php_zip.dll' } | Remove-Item -Force

    $nl = [Environment]::NewLine
    $ini = 'extension_dir="ext"' + $nl + 'extension=zip' + $nl + 'disable_functions=' + $nl
    [IO.File]::WriteAllText((Join-Path $stage 'php.ini'), $ini, (New-Object Text.UTF8Encoding $false))

    foreach ($n in 'vcruntime140.dll', 'vcruntime140_1.dll', 'msvcp140.dll') {
        $old = Join-Path $dest $n
        if (Test-Path -LiteralPath $old) { Copy-Item -LiteralPath $old -Destination $stage -Force }
    }

    if (Test-Path $dest) { Remove-Item $dest -Recurse -Force }
    Move-Item -LiteralPath $stage -Destination $dest

    Write-Host '  setup  PHP is ready in the php folder' -ForegroundColor Green
    if (-not (Test-Path -LiteralPath (Join-Path $dest 'vcruntime140.dll'))) {
        Write-Host '  setup  if PHP does not start, install the Microsoft Visual C++ Redistributable (x64) from https://aka.ms/vs/17/release/vc_redist.x64.exe' -ForegroundColor Yellow
    }
    exit 0
}
catch {
    Fail $_.Exception.Message
}
