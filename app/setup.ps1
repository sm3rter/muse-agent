# Muse Agent dependency installer. Called by run.bat, no need to run it by hand.
#   setup.ps1 php        downloads portable PHP 8 into the php folder next to this file
#   setup.ps1 vcredist   installs the Microsoft Visual C++ runtime that PHP needs
param([Parameter(Mandatory = $true)][string]$Mode)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
try { [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12 } catch { }
$here = Split-Path -Parent $MyInvocation.MyCommand.Path

function Fail([string]$m) { Write-Host ("  setup  " + $m) -ForegroundColor Red; exit 1 }

try {
    if ($Mode -eq 'php') {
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

        $file = Join-Path $env:TEMP ('muse-' + $best.zip.path)
        Write-Host ('  setup  downloading PHP ' + $best.ver + ' (about 30 MB)')
        Invoke-WebRequest -Uri ($base + $best.zip.path) -OutFile $file -UseBasicParsing

        $got = (Get-FileHash -Algorithm SHA256 -Path $file).Hash.ToLower()
        if ($got -ne ([string]$best.zip.sha256).ToLower()) { Remove-Item $file -Force; Fail 'the download is corrupted (SHA256 does not match), run again' }

        $dest = Join-Path $here 'php'
        if (Test-Path $dest) { Remove-Item $dest -Recurse -Force }
        Expand-Archive -Path $file -DestinationPath $dest -Force
        Remove-Item $file -Force

        # Keep only what Muse Agent runs: php.exe, php8.dll and the zip extension (the only one php.ini enables below).
        # Development files, debugger, CGI binary, sample configs and every other extension are not used.
        foreach ($d in 'dev', 'extras', 'lib') { Remove-Item -LiteralPath (Join-Path $dest $d) -Recurse -Force -ErrorAction SilentlyContinue }
        foreach ($f in 'php-cgi.exe', 'php-win.exe', 'phpdbg.exe', 'php8phpdbg.dll', 'deplister.exe', 'phar.phar.bat', 'pharcommand.phar', 'news.txt', 'snapshot.txt', 'README.md', 'readme-redist-bins.txt', 'php.ini-production') {
            Remove-Item -LiteralPath (Join-Path $dest $f) -Force -ErrorAction SilentlyContinue
        }
        Get-ChildItem -LiteralPath $dest -Filter '*.lib' -File -ErrorAction SilentlyContinue | Remove-Item -Force -ErrorAction SilentlyContinue
        Get-ChildItem -LiteralPath (Join-Path $dest 'ext') -Filter '*.dll' -File -ErrorAction SilentlyContinue | Where-Object { $_.Name -ne 'php_zip.dll' } | Remove-Item -Force -ErrorAction SilentlyContinue

        $dev = Join-Path $dest 'php.ini-development'
        $ini = Join-Path $dest 'php.ini'
        $text = [IO.File]::ReadAllText($dev)
        $text = [regex]::Replace($text, '(?m)^;\s*extension_dir\s*=\s*"ext"', 'extension_dir = "ext"')
        $text = [regex]::Replace($text, '(?m)^;\s*extension\s*=\s*zip\s*$', 'extension=zip')
        [IO.File]::WriteAllText($ini, $text, (New-Object Text.UTF8Encoding $false))
        Remove-Item -LiteralPath $dev -Force -ErrorAction SilentlyContinue
        Write-Host '  setup  PHP is ready in the php folder' -ForegroundColor Green
        exit 0
    }

    if ($Mode -eq 'vcredist') {
        $file = Join-Path $env:TEMP 'muse-vc_redist.x64.exe'
        Write-Host '  setup  downloading the Microsoft Visual C++ runtime'
        Invoke-WebRequest -Uri 'https://aka.ms/vs/17/release/vc_redist.x64.exe' -OutFile $file -UseBasicParsing
        $pr = Start-Process -FilePath $file -ArgumentList '/install', '/quiet', '/norestart' -Verb RunAs -Wait -PassThru
        Remove-Item $file -Force -ErrorAction SilentlyContinue
        # 0 = installed, 3010 = installed (restart suggested), 1638 = a newer version is already installed
        if (@(0, 3010, 1638) -notcontains $pr.ExitCode) { Fail ('the runtime installer ended with code ' + $pr.ExitCode) }
        Write-Host '  setup  runtime installed' -ForegroundColor Green
        exit 0
    }

    Fail ('unknown mode ' + $Mode)
}
catch {
    Fail $_.Exception.Message
}
