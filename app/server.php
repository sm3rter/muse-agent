<?php
declare(strict_types=1);
set_time_limit(0);

const DEFAULT_TZ = 'UTC';
const SEP = DIRECTORY_SEPARATOR;
const CHUNK = 4 * 1024 * 1024;
const MIME = [
    'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
    'svg' => 'image/svg+xml', 'bmp' => 'image/bmp', 'ico' => 'image/x-icon', 'avif' => 'image/avif',
    'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime', 'mkv' => 'video/x-matroska', 'ogv' => 'video/ogg',
    'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4', 'flac' => 'audio/flac', 'aac' => 'audio/aac',
    'pdf' => 'application/pdf', 'zip' => 'application/zip', 'json' => 'application/json',
    'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8',
    'txt' => 'text/plain; charset=utf-8', 'md' => 'text/plain; charset=utf-8', 'css' => 'text/css; charset=utf-8',
    'js' => 'text/javascript; charset=utf-8', 'xml' => 'application/xml',
];
const STORED = ['zip', 'mp4', 'm4v', 'mov', 'mkv', 'webm', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'mp3', 'm4a', 'aac', 'ogg', 'flac', '7z', 'rar', 'gz'];
const ENV_OK = ['cd', 'errorlevel', 'date', 'time', 'random', 'computername', 'username', 'os', 'processor_architecture', 'number_of_processors'];

date_default_timezone_set(getenv('MUSE_TZ') ?: (ini_get('date.timezone') ?: DEFAULT_TZ));
$WIN = SEP === '\\';
$L = null;

function cfgValues(): array
{
    static $c = null;
    if ($c !== null) return $c;
    $c = [];
    $f = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config.txt';
    $t = is_file($f) ? (string)file_get_contents($f) : '';
    if (substr($t, 0, 2) === "\xFF\xFE") $t = str_replace("\0", '', substr($t, 2));
    if (substr($t, 0, 3) === "\xEF\xBB\xBF") $t = substr($t, 3);
    foreach (preg_split('/\r\n|\n|\r/', $t) as $ln) {
        $ln = trim($ln);
        if ($ln === '' || $ln[0] === '#' || $ln[0] === ';') continue;
        $p = strpos($ln, '=');
        if ($p === false) {
            if (!isset($c['folder'])) $c['folder'] = trim($ln, " \t\"");
            continue;
        }
        $k = strtolower(trim(substr($ln, 0, $p)));
        $v = trim(substr($ln, $p + 1));
        if (strlen($v) >= 2 && $v[0] === '"' && substr($v, -1) === '"') $v = substr($v, 1, -1);
        if ($k === 'path' || $k === 'root') $k = 'folder';
        $c[$k] = $v;
    }
    return $c;
}

function configuredRoot(): string
{
    $home = dirname(__DIR__);
    $v = cfgValues()['folder'] ?? '';
    if ($v === '') {
        $d = $home . DIRECTORY_SEPARATOR . 'workspace';
        if (!is_dir($d)) @mkdir($d, 0775, true);
        return $d;
    }
    $v = (string)preg_replace_callback('/%([^%]+)%/', function ($m) {
        $e = getenv($m[1]);
        return $e === false ? $m[0] : $e;
    }, $v);
    $abs = preg_match('#^([A-Za-z]:[\\\\/]|[\\\\/]{2}|/)#', $v) === 1;
    return $abs ? $v : $home . DIRECTORY_SEPARATOR . $v;
}

function tmpDir(): string
{
    $d = __DIR__ . DIRECTORY_SEPARATOR . 'tmp';
    if (!is_dir($d)) @mkdir($d, 0775, true);
    return $d;
}

function fail(int $code, string $msg)
{
    global $L;
    if ($L !== null) $L['error'] = $msg;
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function out($d)
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function writeLog(): void
{
    global $L;
    if ($L === null || isset($L['skip'])) return;
    $t0 = $L['t0'];
    $e = [
        'ts' => (int)round($t0 * 1000),
        'time' => date('Y-m-d H:i:s', (int)$t0),
        'actor' => $L['actor'],
        'action' => $L['action'],
        'path' => $L['path'],
        'ok' => !isset($L['error']) && http_response_code() < 400,
        'ms' => (int)round((microtime(true) - $t0) * 1000),
    ];
    unset($L['t0'], $L['actor'], $L['action'], $L['path']);
    $e += $L;
    $dir = __DIR__ . '/logs';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    @file_put_contents($dir . '/' . date('Y-m-d') . '.log', json_encode($e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
}

function sendStatic(string $f, bool $csp): void
{
    $types = ['html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'md' => 'text/markdown; charset=utf-8', 'ico' => 'image/x-icon'];
    $st = stat($f);
    $etag = '"' . dechex($st['mtime']) . '-' . dechex($st['size']) . '"';
    header("ETag: $etag");
    header('Cache-Control: no-cache');
    header('X-Content-Type-Options: nosniff');
    if ($csp) header('Permissions-Policy: geolocation=(), camera=(), microphone=(), notifications=(), clipboard-read=(), payment=(), usb=(), serial=(), midi=(), display-capture=()');
    if ($csp) header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; media-src 'self' blob:; frame-src 'self'; style-src 'self' 'unsafe-inline'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'");
    if ($csp) header('Referrer-Policy: no-referrer');
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    header('Content-Type: ' . $types[pathinfo($f, PATHINFO_EXTENSION)]);
    header('Content-Length: ' . $st['size']);
    readfile($f);
    exit;
}

$port = getenv('MUSE_PORT') ?: '8080';
if (!in_array($_SERVER['HTTP_HOST'] ?? '', ["localhost:$port", "127.0.0.1:$port"], true)) {
    http_response_code(403);
    exit('forbidden host');
}

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$static = ['/' => 'ui/index.html', '/index.html' => 'ui/index.html', '/app.css' => 'ui/app.css', '/app.js' => 'ui/app.js', '/favicon.ico' => 'ui/muse.ico', '/MUSE.md' => 'MUSE.md'];
if (isset($static[$uri])) sendStatic(__DIR__ . '/' . $static[$uri], $static[$uri] === 'ui/index.html');
if (!str_starts_with($uri, '/api/')) {
    http_response_code(404);
    exit;
}

$actor = preg_replace('/[^a-z]/', '', strtolower($_SERVER['HTTP_X_ACTOR'] ?? 'ui')) ?: 'ui';
$action = substr($uri, 5);
$path = (string)($_GET['path'] ?? '');
$L = ['t0' => microtime(true), 'actor' => $actor, 'action' => $action, 'path' => $path];
register_shutdown_function('writeLog');

if (!in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin', ['same-origin', 'none'], true)) fail(403, 'cross-site request');
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'local-files') fail(403, 'forbidden');

$want = getenv('MUSE_ROOT');
if (!$want) $want = configuredRoot();
$root = $want ? realpath($want) : false;
if ($root === false || !is_dir($root)) fail(500, 'controlled folder is missing, set folder in config.txt');
$appReal = realpath(dirname(__DIR__));

function same(string $a, string $b): bool
{
    global $WIN;
    return $WIN ? strcasecmp($a, $b) === 0 : $a === $b;
}

function inside(string $base, string $p): bool
{
    if (same($p, $base)) return true;
    $pre = rtrim($base, '\\/') . SEP;
    return same(substr($p, 0, strlen($pre)), $pre);
}

if ($appReal !== false && same($appReal, $root)) fail(500, 'the controlled folder cannot be the application folder');
$appInRoot = $appReal !== false && inside($root, $appReal);

function rel(string $p): string
{
    global $root;
    return str_replace('\\', '/', ltrim(substr($p, strlen($root)), '/\\'));
}

function rp(string $r, bool $mustExist = true, bool $deep = false): string
{
    global $root, $WIN;
    $r = str_replace('\\', '/', trim($r, '/\\'));
    if ($r === '') return $root;
    if (strpos($r, "\0") !== false) fail(400, 'invalid path');
    foreach (explode('/', $r) as $s) {
        if ($s === '' || $s === '.' || $s === '..' || preg_match('/[<>:"|?*\x00-\x1f]/', $s)) fail(400, 'invalid path');
        if ($WIN && preg_match('/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(\..*)?$/i', $s)) fail(400, 'reserved name');
    }
    $base = $root . SEP . str_replace('/', SEP, $r);
    $tail = [];
    while (($real = realpath($base)) === false) {
        $tail[] = basename($base);
        $up = dirname($base);
        if ($up === $base) fail(404, 'not found');
        $base = $up;
    }
    if (!inside($root, $real)) fail(403, 'outside the controlled folder');
    if ($tail) {
        if ($mustExist) fail(404, 'not found');
        if (!$deep && count($tail) > 1) fail(404, 'parent folder is missing');
        if (is_link($real . SEP . end($tail))) fail(403, 'broken link');
        $real .= SEP . implode(SEP, array_reverse($tail));
    }
    return $real;
}

function protectWrite(string $p): void
{
    global $appInRoot, $appReal;
    if ($appInRoot && inside($appReal, $p)) fail(403, 'the application folder is protected');
}

function protectRemove(string $p): void
{
    global $appInRoot, $appReal, $root;
    if (same($p, $root)) fail(403, 'the controlled folder itself cannot be changed');
    if ($appInRoot && (inside($appReal, $p) || inside($p, $appReal))) fail(403, 'the application folder is protected');
}

function cleanName(string $n): string
{
    $n = basename(str_replace('\\', '/', $n));
    $n = trim(preg_replace('/[<>:"|?*\x00-\x1f]/', '_', $n), ' .');
    return $n === '' ? 'file' : $n;
}

function uniquePath(string $p): string
{
    if (!file_exists($p)) return $p;
    $i = pathinfo($p);
    $dir = $i['dirname'] . SEP;
    $ext = isset($i['extension']) ? '.' . $i['extension'] : '';
    for ($k = 1;; $k++) {
        $t = $dir . $i['filename'] . " ($k)" . $ext;
        if (!file_exists($t)) return $t;
    }
}

function rrmdir(string $d): void
{
    global $root;
    foreach (scandir($d, SCANDIR_SORT_NONE) as $n) {
        if ($n === '.' || $n === '..') continue;
        $f = $d . SEP . $n;
        if (is_link($f)) {
            @unlink($f) || @rmdir($f);
            continue;
        }
        if (is_dir($f)) {
            $r = realpath($f);
            if ($r === false || !inside($root, $r)) {
                @rmdir($f);
                continue;
            }
            rrmdir($f);
            continue;
        }
        if (!@unlink($f)) {
            @chmod($f, 0666);
            @unlink($f);
        }
    }
    if (!@rmdir($d)) {
        @chmod($d, 0777);
        @rmdir($d);
    }
}

function serve(string $f, bool $dl): void
{
    $size = filesize($f);
    $mt = filemtime($f);
    $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
    $mime = MIME[$ext] ?? 'application/octet-stream';
    $etag = '"' . dechex($mt) . '-' . dechex($size) . '"';
    $range = $_SERVER['HTTP_RANGE'] ?? '';
    if (!$dl && $range === '' && ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    $start = 0;
    $end = max(0, $size - 1);
    $code = 200;
    if (!$dl && $size > 0 && $range !== '' && preg_match('/bytes=(\d*)-(\d*)/', $range, $m)) {
        if ($m[1] === '') $start = max(0, $size - (int)$m[2]);
        else {
            $start = (int)$m[1];
            if ($m[2] !== '') $end = min($end, (int)$m[2]);
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        if (str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/')) $end = min($end, $start + CHUNK - 1);
        $code = 206;
    }
    http_response_code($code);
    header("Content-Type: $mime");
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . ($size ? $end - $start + 1 : 0));
    header('X-Content-Type-Options: nosniff');
    header("ETag: $etag");
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mt) . ' GMT');
    header('Cache-Control: no-cache');
    if (in_array($ext, ['html', 'htm', 'svg', 'xml'], true)) header('Content-Security-Policy: sandbox');
    if ($code === 206) header("Content-Range: bytes $start-$end/$size");
    if ($dl) header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode(basename($f)));
    while (ob_get_level()) ob_end_clean();
    $h = fopen($f, 'rb');
    fseek($h, $start);
    $left = $size ? $end - $start + 1 : 0;
    while ($left > 0 && !feof($h)) {
        $b = fread($h, min(262144, $left));
        echo $b;
        $left -= strlen($b);
        flush();
        if (connection_aborted()) break;
    }
    fclose($h);
    exit;
}

function needZip(): void
{
    if (!class_exists('ZipArchive')) fail(500, 'enable extension=zip in php.ini');
}

function isHeavy(string $p): bool
{
    $n = basename($p);
    if ($n === 'node_modules') return true;
    return $n === 'out' && is_dir(dirname($p) . SEP . 'node_modules');
}

function flagAll(): bool
{
    return isset($_GET['all']) && $_GET['all'] !== '0' && $_GET['all'] !== '';
}

function jsonPaths(): ?array
{
    $raw = trim((string)file_get_contents('php://input'));
    if ($raw === '' || $raw[0] !== '[') return null;
    $j = json_decode($raw, true);
    if (!is_array($j)) fail(400, 'invalid paths');
    return array_values(array_map('strval', $j));
}

function sources(string $path): array
{
    $list = jsonPaths() ?? [$path];
    $s = [];
    foreach ($list as $q) $s[] = rp($q);
    $s = array_values(array_unique($s));
    if (!$s) fail(400, 'nothing selected');
    return array_values(array_filter($s, function ($p) use ($s) {
        foreach ($s as $q) if ($q !== $p && inside($q, $p)) return false;
        return true;
    }));
}

function buildZip(string $dest, array $srcs, ?string $skip = null, bool $all = false, array &$excluded = []): int
{
    needZip();
    $z = new ZipArchive;
    if ($z->open($dest, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) fail(500, 'cannot create zip');
    $add = function (string $real, string $name) use ($z): void {
        $z->addFile($real, $name);
        if (in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), STORED, true)) $z->setCompressionName($name, ZipArchive::CM_STORE);
    };
    $n = 0;
    $used = [];
    foreach ($srcs as $src) {
        $base = basename($src);
        $top = $base;
        for ($k = 1; isset($used[strtolower($top)]); $k++) $top = $base . " ($k)";
        $used[strtolower($top)] = true;
        if (is_file($src)) {
            $add($src, $top);
            $n++;
            continue;
        }
        $z->addEmptyDir($top);
        $noEx = $all || isHeavy($src);
        $filter = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
            function ($f) use ($noEx, &$excluded): bool {
                if ($f->isLink()) return false;
                if (!$noEx && $f->isDir() && isHeavy($f->getPathname())) {
                    $excluded[] = rel($f->getPathname());
                    return false;
                }
                return true;
            }
        );
        foreach (new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::SELF_FIRST) as $f) {
            $r = $f->getPathname();
            if ($skip !== null && same($r, $skip)) continue;
            $name = $top . '/' . str_replace('\\', '/', substr($r, strlen($src) + 1));
            if ($f->isDir()) $z->addEmptyDir($name);
            else {
                $add($r, $name);
                $n++;
            }
        }
    }
    $z->close();
    return $n;
}

function rcopy(string $a, string $b): void
{
    if (is_link($a)) return;
    if (is_file($a)) {
        if (!copy($a, $b)) fail(500, 'copy failed');
        return;
    }
    if (!is_dir($b) && !mkdir($b, 0775, true)) fail(500, 'copy failed');
    foreach (scandir($a, SCANDIR_SORT_NONE) as $n) {
        if ($n === '.' || $n === '..') continue;
        rcopy($a . SEP . $n, $b . SEP . $n);
    }
}

function norm(string $p): string
{
    global $WIN;
    $pre = '';
    $unc = false;
    if ($WIN) {
        $p = str_replace('/', '\\', $p);
        if (preg_match('/^([A-Za-z]:)(.*)$/s', $p, $m)) {
            $pre = strtoupper($m[1]);
            $p = $m[2];
        } elseif (str_starts_with($p, '\\\\')) {
            $pre = '\\\\';
            $unc = true;
            $p = substr($p, 2);
        }
    }
    $stack = [];
    foreach (explode(SEP, $p) as $s) {
        if ($s === '' || $s === '.') continue;
        if ($s === '..') {
            array_pop($stack);
            continue;
        }
        $stack[] = $s;
    }
    return $unc ? $pre . implode(SEP, $stack) : $pre . SEP . implode(SEP, $stack);
}

function pathProblem(string $cwd, string $t): ?string
{
    global $root, $WIN, $appReal, $appInRoot;
    if (preg_match('/[*?]/', $t, $m, PREG_OFFSET_CAPTURE)) {
        $head = substr($t, 0, $m[0][1]);
        $a = strrpos($head, '/');
        $b = strrpos($head, '\\');
        $cut = max($a === false ? -1 : $a, $b === false ? -1 : $b);
        $t = $cut < 0 ? '.' : substr($t, 0, $cut + 1);
    }
    $abs = $WIN ? (bool)preg_match('/^([A-Za-z]:[\\\\\/]|[\\\\\/])/', $t) : ($t !== '' && $t[0] === '/');
    $n = norm($abs ? $t : $cwd . SEP . $t);
    if (!inside($root, $n)) return 'path is outside the controlled folder: ' . $t;
    $b = $n;
    while (($r = realpath($b)) === false) {
        $u = dirname($b);
        if ($u === $b) break;
        $b = $u;
    }
    if ($r !== false && !inside($root, $r)) return 'path leaves the controlled folder through a link: ' . $t;
    if ($appInRoot && (inside($appReal, $n) || ($r !== false && inside($appReal, $r)))) return 'the application folder is protected';
    return null;
}

function netOn(): bool
{
    return in_array(strtolower(cfgValues()['network'] ?? 'off'), ['on', '1', 'true', 'yes'], true);
}

function hasChainOps(string $c): bool
{
    $q = '';
    $n = strlen($c);
    for ($i = 0; $i < $n; $i++) {
        $ch = $c[$i];
        if ($q !== '') {
            if ($q === '"' && $ch === '`') {
                $i++;
                continue;
            }
            if ($ch === $q) $q = '';
            continue;
        }
        if ($ch === '`') {
            $i++;
            continue;
        }
        if ($ch === "'" || $ch === '"') {
            $q = $ch;
            continue;
        }
        if (($ch === '&' || $ch === '|') && ($c[$i + 1] ?? '') === $ch) return true;
    }
    return false;
}

function guard(string $cmd, string $cwd): ?string
{
    global $WIN, $root, $appInRoot, $appReal;
    if (strpos($cmd, "\0") !== false) return 'invalid characters';

    $B = '(?<![\w.\-\\\\\/$])';
    $E = '(?:\.exe)?(?![\w\-])';
    $deny = [
        '/' . $B . '(?:shutdown|restart-computer|stop-computer|logoff|bcdedit|bcdboot|diskpart|regedit|regini|setx|netsh|schtasks|wmic|taskkill|stop-process|cipher|vssadmin|wevtutil|runas|mklink|subst|mountvol|msiexec|winget|choco|sudo|set-executionpolicy)' . $E . '/i' => 'system level command',
        '/' . $B . '(?:new|set|remove|add|enable|disable|clear|start|stop|restart|suspend|resume|register|unregister|rename|checkpoint|restore|format|initialize|mount|dismount)-(?:local\w*|net\w+|dns\w*|smb\w*|windows\w+|appx\w*|computer\w*|eventlog|service|scheduledtask\w*|mppreference|psdrive|psremoting|volume|disk|partition|diskimage)(?![\w\-])/i' => 'system level command',
        '/' . $B . '(?:invoke-expression|iex|invoke-command|icm|add-type|invoke-wmimethod|invoke-cimmethod)' . $E . '/i' => 'dynamic code execution cannot be checked',
        '/(?<![\w])-(?:enc|encodedcommand|ec)(?![\w])|frombase64string|\[scriptblock\]::create|reflection\.|activator\]|-comobject|dllimport|interopservices/i' => 'encoded or dynamic code cannot be checked',
        '/(?<![\w.\-])kill\s+[-\d$%]/i' => 'process control outside the folder',
        '/(?<![\w.\-\\\\\/$])reg(?:\.exe)?\s+(?:add|delete|import|load|unload|restore|copy|save|export|flags)\b/i' => 'registry access',
        '/(?<![\w.\-\\\\\/$])sc(?:\.exe)?\s+(?:\\\\\\\\\S+\s+)?(?:config|create|delete|stop|start|pause|continue|failure|sdset)\b/i' => 'service control',
        '/(?<![\w.\-\\\\\/$])net1?(?:\.exe)?\s+(?:user|localgroup|group|share|use|stop|start|accounts|session|config|view|send|time|computer|pause|continue|print|file|name|statistics)\b/i' => 'network and account control',
        '/-verb\s+[\'"]?runas/i' => 'elevation is not allowed',
        '/\bHK(?:LM|CU|CR|U|CC|EY_\w+)[:\\\\]|registry::|(?<![\w])(?:cert|wsman):/i' => 'registry or system store access',
        '/\$\{?(?:home|pshome|profile|psscriptroot|pscommandpath|myinvocation|executioncontext)\b/i' => 'script or home location variables are not allowed',
        '/\[(?:system\.)?environment\]::(?:getfolderpath|getenvironmentvariable|setenvironmentvariable|currentdirectory|systemdirectory|expandenvironmentvariables)|setcurrentdirectory/i' => 'environment folders are not allowed',
        '/%~/' => 'script location variables are not allowed',
        '/(?<![\w])split-path\b|\.(?:parent|pspath|psparentpath)\b/i' => 'parent folder lookup is not allowed',
        '/-itemtype\s+[\'"]?(?:junction|symboliclink|hardlink)/i' => 'links are not allowed',
    ];
    foreach ($deny as $re => $why) {
        if (preg_match($re, $cmd)) return $why;
    }

    if (!netOn()) {
        $net = '/' . $B . '(?:invoke-webrequest|iwr|invoke-restmethod|irm|start-bitstransfer|bitsadmin|curl|wget|ftp|tftp|scp|sftp|ssh|telnet)' . $E . '/i';
        if (preg_match($net, $cmd) || preg_match('/net\.webclient|system\.net\.|certutil(?:\.exe)?\s[^\r\n]*-urlcache/i', $cmd)) {
            return 'network downloads and uploads are off. Do not look for another way, tell the user to set network=on in config.txt';
        }
    }

    if (preg_match_all('/%([A-Za-z_][A-Za-z0-9_()]*)(?::[^%]*)?%/', $cmd, $m)) {
        foreach ($m[1] as $v) if (!in_array(strtolower($v), ENV_OK, true)) return 'environment variable %' . $v . '% is not allowed';
    }
    if (preg_match_all('/(?<![\w])env:([A-Za-z_]*)/i', $cmd, $m)) {
        foreach ($m[1] as $v) if (!in_array(strtolower($v), ENV_OK, true)) return 'environment variable ' . $v . ' is not allowed';
    }

    if (preg_match('/(?<![\w\-.\\\\\/])(?:cd|chdir|pushd|sl|set-location|push-location)(?![\w\-])/i', $cmd)) {
        $depth = $cwd === $root ? 0 : count(explode('/', rel($cwd)));
        $ups = preg_match_all('/(?<!\.)\.\.(?!\.)/', $cmd);
        if ($ups > $depth) return 'moving above the current folder is not allowed';
    }

    if ($WIN && preg_match_all('/(?<![A-Za-z0-9])[A-Za-z]:[\\\\\/][^\s"\'`<>|&;,()=*?\[\]{}]*/', $cmd, $m)) {
        foreach ($m[0] as $t) if ($why = pathProblem($cwd, $t)) return $why;
    }

    $tokens = preg_split('/[\s"\'`<>|&;(),=\[\]{}]+/', $cmd, -1, PREG_SPLIT_NO_EMPTY);
    $driveRoot = $WIN ? substr($root, 0, 2) : '';
    foreach ($tokens as $t) {
        if ($t[0] === '-' || preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*://#', $t)) continue;
        if ($t[0] === '~') return 'home folder paths are not allowed';
        if ($WIN) {
            if (preg_match('/^[A-Za-z]:(?![\\\\\/])/', $t)) return 'drive references are not allowed: ' . $t;
            if (preg_match('#^/(?!/)#', $t)) {
                $flag = preg_match('#^(?:/[A-Za-z?]{1,12}(?:[:=][^\\\\/]*)?)+$#', $t);
                if ($flag && !file_exists($driveRoot . $t)) continue;
            }
        }
        $isPath = preg_match('#[\\\\/]#', $t) || preg_match('/(?<!\.)\.\.(?!\.)/', $t);
        if (!$isPath && !preg_match('/[*?]/', $t) && !file_exists($cwd . SEP . $t)) continue;
        if ($why = pathProblem($cwd, $t)) return $why;
    }
    return null;
}

function runShell(string $shell, string $cmd, string $cwd, int $timeout): array
{
    global $WIN;
    $tmp = tempnam(tmpDir(), 'muse');
    $so = $tmp . '.out';
    $se = $tmp . '.err';
    if ($WIN && $shell === 'cmd') {
        $file = $tmp . '.cmd';
        file_put_contents($file, "@echo off\r\nchcp 65001>nul\r\n" . $cmd . "\r\n");
        $line = 'cmd.exe /d /s /c ""' . $file . '""';
    } elseif ($WIN) {
        $file = $tmp . '.ps1';
        $pre = "\$ProgressPreference='SilentlyContinue';[Console]::OutputEncoding=[Text.Encoding]::UTF8;\$OutputEncoding=[Text.Encoding]::UTF8\r\n";
        $post = "\r\n\$__ok=\$?\r\nif (\$LASTEXITCODE) { exit \$LASTEXITCODE }\r\nif (-not \$__ok) { exit 1 }\r\n";
        file_put_contents($file, "\xEF\xBB\xBF" . $pre . $cmd . $post);
        $line = 'powershell.exe -NoLogo -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' . $file . '"';
    } else {
        $file = $tmp . '.sh';
        file_put_contents($file, $cmd . "\n");
        $line = 'sh "' . $file . '"';
    }
    $t0 = microtime(true);
    $p = proc_open($line, [0 => ['pipe', 'r'], 1 => ['file', $so, 'w'], 2 => ['file', $se, 'w']], $pipes, $cwd, null, ['bypass_shell' => true]);
    if (!is_resource($p)) {
        foreach ([$tmp, $so, $se, $file] as $f) @unlink($f);
        fail(500, 'cannot start the shell');
    }
    fclose($pipes[0]);
    $code = -1;
    $timedOut = false;
    while (true) {
        $st = proc_get_status($p);
        if (!$st['running']) {
            $code = $st['exitcode'];
            break;
        }
        if ($timeout > 0 && microtime(true) - $t0 > $timeout) {
            $timedOut = true;
            if ($WIN) @exec('taskkill /F /T /PID ' . (int)$st['pid'] . ' >nul 2>&1');
            proc_terminate($p, 9);
            break;
        }
        usleep(25000);
    }
    proc_close($p);
    $read = fn(string $f) => (string)@file_get_contents($f);
    $res = [
        'code' => $timedOut ? -1 : $code,
        'out' => preg_replace('/^\xEF\xBB\xBF/', '', $read($so)),
        'err' => $read($se),
        'ms' => (int)round((microtime(true) - $t0) * 1000),
        'timedOut' => $timedOut,
        'truncated' => false,
    ];
    foreach ([$tmp, $so, $se, $file] as $f) @unlink($f);
    return $res;
}

switch ($action) {
    case 'info':
        $L['skip'] = true;
        out([
            'root' => basename($root),
            'abs' => $root,
            'os' => $WIN ? 'windows' : 'posix',
            'shells' => $WIN ? ['powershell', 'cmd'] : ['sh'],
            'shellNotes' => $WIN
                ? ['powershell' => 'Windows PowerShell 5.1 (not 7): no && or ||, chain with ; or send one command per call', 'cmd' => 'Command Prompt: && and || work']
                : ['sh' => 'POSIX sh'],
            'network' => netOn(),
            'zip' => class_exists('ZipArchive'),
        ]);

    case 'list':
        $d = rp($path);
        if (!is_dir($d)) fail(400, 'not a folder');
        $items = [];
        foreach (scandir($d, SCANDIR_SORT_NONE) as $n) {
            if ($n === '.' || $n === '..') continue;
            $s = @stat($d . SEP . $n);
            if (!$s) continue;
            $isd = ($s['mode'] & 0170000) === 0040000;
            $items[] = ['name' => $n, 'dir' => $isd, 'size' => $isd ? 0 : $s['size'], 'mtime' => $s['mtime']];
        }
        usort($items, fn($a, $b) => ($b['dir'] <=> $a['dir']) ?: strnatcasecmp($a['name'], $b['name']));
        $L['count'] = count($items);
        out(['root' => basename($root), 'path' => rel($d), 'items' => $items]);

    case 'raw':
    case 'download':
        $f = rp($path);
        if (!is_file($f)) fail(404, 'not a file');
        $rg = $_SERVER['HTTP_RANGE'] ?? '';
        if ($rg !== '' && !preg_match('/bytes=0-/', $rg)) $L['skip'] = true;
        $L['bytes'] = filesize($f);
        serve($f, $action === 'download');

    case 'read':
        $f = rp($path);
        if (!is_file($f)) fail(404, 'not a file');
        $sz = filesize($f);
        $L['bytes'] = $sz;
        out(['content' => file_get_contents($f)]);

    case 'write':
        if (!$isPost) fail(405, 'POST only');
        $p = rp($path, false, true);
        if (is_dir($p)) fail(400, 'path is a folder');
        protectWrite($p);
        $dir = dirname($p);
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $n = file_put_contents($p, file_get_contents('php://input'));
        if ($n === false) fail(500, 'write failed');
        $L['bytes'] = $n;
        out(['ok' => true, 'bytes' => $n]);

    case 'mkdir':
        if (!$isPost) fail(405, 'POST only');
        $p = rp($path, false, true);
        protectWrite($p);
        if (file_exists($p)) fail(409, 'already exists');
        mkdir($p, 0775, true);
        out(['ok' => true]);

    case 'delete':
        if (!$isPost) fail(405, 'POST only');
        $p = rp($path);
        protectRemove($p);
        is_dir($p) && !is_link($p) ? rrmdir($p) : unlink($p);
        out(['ok' => true]);

    case 'rename':
        if (!$isPost) fail(405, 'POST only');
        $from = rp($path);
        protectRemove($from);
        $to = rp((string)($_GET['to'] ?? ''), false, true);
        $L['to'] = rel($to);
        protectWrite($to);
        if (same($to, $root)) fail(400, 'invalid target');
        if (file_exists($to) && !same($from, $to)) fail(409, 'target already exists');
        if (is_dir($from) && inside($from, $to) && !same($from, $to)) fail(400, 'cannot move a folder into itself');
        $td = dirname($to);
        if (!is_dir($td)) mkdir($td, 0775, true);
        rename($from, $to);
        out(['ok' => true]);

    case 'upload':
        if (!$isPost) fail(405, 'POST only');
        $d = rp($path);
        if (!is_dir($d)) fail(400, 'not a folder');
        protectWrite($d);
        if (empty($_FILES['files'])) fail(413, 'no files received, check the PHP upload settings');
        $saved = [];
        $F = $_FILES['files'];
        foreach ((array)$F['name'] as $i => $name) {
            if ($F['error'][$i] !== UPLOAD_ERR_OK) fail(400, "upload failed for $name, code {$F['error'][$i]}");
            $t = uniquePath($d . SEP . cleanName($name));
            if (!move_uploaded_file($F['tmp_name'][$i], $t)) fail(500, "could not save $name");
            $saved[] = basename($t);
        }
        $L['files'] = $saved;
        out(['ok' => true, 'files' => $saved]);

    case 'zip':
        $srcs = sources($path);
        $tmp = tempnam(tmpDir(), 'zip');
        $ex = [];
        $n = buildZip($tmp, $srcs, null, flagAll(), $ex);
        $L['entries'] = $n;
        $L['excluded'] = $ex;
        $name = (count($srcs) > 1 ? basename(dirname($srcs[0])) : basename($srcs[0])) . '.zip';
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/zip');
        header('Content-Length: ' . filesize($tmp));
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name));
        readfile($tmp);
        unlink($tmp);
        exit;

    case 'ziptmp':
        if (!$isPost) fail(405, 'POST only');
        $srcs = sources($path);
        foreach (glob(tmpDir() . SEP . 'muse-*.zip') ?: [] as $old) if (@filemtime($old) < time() - 3600) @unlink($old);
        $tok = bin2hex(random_bytes(16));
        $ex = [];
        $n = buildZip(tmpDir() . SEP . 'muse-' . $tok . '.zip', $srcs, null, flagAll(), $ex);
        $L['entries'] = $n;
        $L['excluded'] = $ex;
        $name = (count($srcs) > 1 ? basename(dirname($srcs[0])) : basename($srcs[0])) . '.zip';
        out(['ok' => true, 'token' => $tok, 'name' => $name, 'entries' => $n, 'excluded' => $ex]);

    case 'zipget':
        $tok = (string)($_GET['token'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $tok)) fail(400, 'invalid token');
        $tmp = tmpDir() . SEP . 'muse-' . $tok . '.zip';
        if (!is_file($tmp)) fail(404, 'download expired');
        $name = cleanName((string)($_GET['name'] ?? 'download.zip'));
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/zip');
        header('Content-Length: ' . filesize($tmp));
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name));
        readfile($tmp);
        unlink($tmp);
        exit;

    case 'compress':
        if (!$isPost) fail(405, 'POST only');
        $srcs = sources($path);
        $first = $srcs[0];
        $to = (string)($_GET['to'] ?? '');
        if ($to === '') {
            if (count($srcs) === 1) $dest = uniquePath(($first === $root ? $root . SEP . basename($root) : $first) . '.zip');
            else {
                $dir = dirname($first);
                $dest = uniquePath($dir . SEP . basename($dir) . '.zip');
            }
        } else {
            if (!preg_match('/\.zip$/i', $to)) $to .= '.zip';
            $dest = rp($to, false, true);
            if (file_exists($dest)) fail(409, 'target already exists');
            $dd = dirname($dest);
            if (!is_dir($dd)) mkdir($dd, 0775, true);
        }
        protectWrite($dest);
        $ex = [];
        $n = buildZip($dest, $srcs, $dest, flagAll(), $ex);
        $L['to'] = rel($dest);
        $L['entries'] = $n;
        $L['excluded'] = $ex;
        out(['ok' => true, 'file' => rel($dest), 'entries' => $n, 'bytes' => filesize($dest), 'excluded' => $ex]);

    case 'copy':
        if (!$isPost) fail(405, 'POST only');
        $from = rp($path);
        $to = rp((string)($_GET['to'] ?? ''), false, true);
        if (same($to, $root)) fail(400, 'invalid target');
        protectWrite($to);
        if (is_dir($from) && inside($from, $to)) fail(400, 'cannot copy a folder into itself');
        $to = uniquePath($to);
        $td = dirname($to);
        if (!is_dir($td)) mkdir($td, 0775, true);
        rcopy($from, $to);
        $L['to'] = rel($to);
        out(['ok' => true, 'path' => rel($to)]);

    case 'unzip':
        if (!$isPost) fail(405, 'POST only');
        needZip();
        $f = rp($path);
        $z = new ZipArchive;
        if (!is_file($f) || $z->open($f) !== true) fail(400, 'invalid zip');
        $to = (string)($_GET['to'] ?? '');
        $dest = $to === '' ? uniquePath(dirname($f) . SEP . pathinfo($f, PATHINFO_FILENAME)) : rp($to, false, true);
        protectWrite($dest);
        if (file_exists($dest) && !is_dir($dest)) fail(409, 'target is a file');
        $total = 0;
        for ($i = 0; $i < $z->numFiles; $i++) $total += $z->statIndex($i)['size'];
        if (!is_dir($dest)) mkdir($dest, 0775, true);
        $destReal = realpath($dest);
        $okDirs = [];
        $count = 0;
        for ($i = 0; $i < $z->numFiles; $i++) {
            $st = $z->statIndex($i);
            $n = str_replace('\\', '/', $st['name']);
            if ($n === '' || $n[0] === '/') continue;
            $segs = array_values(array_filter(explode('/', $n), fn($s) => $s !== ''));
            if (!$segs) continue;
            foreach ($segs as $s) {
                if ($s === '.' || $s === '..' || preg_match('/[<>:"|?*\x00-\x1f]/', $s)) continue 2;
            }
            $t = $destReal . SEP . implode(SEP, $segs);
            $isDir = substr($n, -1) === '/';
            $dir = $isDir ? $t : dirname($t);
            if (!isset($okDirs[$dir])) {
                if (!is_dir($dir)) @mkdir($dir, 0775, true);
                $rd = realpath($dir);
                if ($rd === false || !inside($root, $rd)) continue;
                $okDirs[$dir] = true;
            }
            if ($isDir) continue;
            $in = $z->getStream($st['name']);
            if (!$in) continue;
            $o = fopen($t, 'wb');
            stream_copy_to_stream($in, $o);
            fclose($in);
            fclose($o);
            $count++;
        }
        $z->close();
        $L['to'] = rel($destReal);
        $L['entries'] = $count;
        out(['ok' => true, 'folder' => basename($destReal), 'path' => rel($destReal), 'entries' => $count]);

    case 'exec':
        if (!$isPost) fail(405, 'POST only');
        $cwd = rp($path);
        if (!is_dir($cwd)) fail(400, 'not a folder');
        $shell = strtolower((string)($_GET['shell'] ?? ($WIN ? 'powershell' : 'sh')));
        if (!in_array($shell, $WIN ? ['powershell', 'cmd'] : ['sh'], true)) fail(400, 'unknown shell');
        $cmd = trim((string)file_get_contents('php://input'));
        $L['shell'] = $shell;
        $L['cmd'] = $cmd;
        if ($cmd === '') fail(400, 'empty command');
        if ($shell === 'powershell' && hasChainOps($cmd)) fail(400, 'PowerShell 5.1 does not support && or ||. Chain with ; or if ($?) { ... }, send the command with shell cmd, or send one command per call');
        if ($appInRoot && inside($appReal, $cwd)) fail(403, 'blocked: the application folder is protected');
        if ($why = guard($cmd, $cwd)) fail(403, 'blocked: ' . $why);
        $timeout = max(0, (int)($_GET['timeout'] ?? 0));
        $r = runShell($shell, $cmd, $cwd, $timeout);
        $L['code'] = $r['code'];
        if ($r['timedOut']) $L['error'] = 'timed out after ' . $timeout . ' seconds';
        $r['cwd'] = rel($cwd);
        out($r);

    case 'log':
        $L['skip'] = true;
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['day'] ?? '')) ? $_GET['day'] : date('Y-m-d');
        $f = __DIR__ . '/logs/' . $day . '.log';
        if (isset($_GET['raw'])) {
            if (!is_file($f)) fail(404, 'no log for that day');
            serve($f, true);
        }
        $n = (int)($_GET['n'] ?? 0);
        $items = [];
        if (is_file($f)) {
            $lines = file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            if ($n > 0) $lines = array_slice($lines, -$n);
            foreach ($lines as $ln) {
                $j = json_decode($ln, true);
                if (is_array($j)) $items[] = $j;
            }
        }
        out(['day' => $day, 'items' => $items]);

    default:
        fail(404, 'unknown action');
}
