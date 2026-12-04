<?php
$app = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app';
$WIN = DIRECTORY_SEPARATOR === '\\';
$ok = 0;
$bad = 0;
$procs = [];
$dirs = [];

function check(string $name, bool $cond, string $info = ''): void
{
    global $ok, $bad;
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok    ' : '  FAIL  ') . $name . ($cond || $info === '' ? '' : "   -> $info") . "\n";
}

function tmpdir(): string
{
    global $dirs;
    $base = __DIR__ . DIRECTORY_SEPARATOR . 'tmp';
    if (!is_dir($base)) mkdir($base, 0775, true);
    $d = $base . DIRECTORY_SEPARATOR . 'run-' . bin2hex(random_bytes(4));
    mkdir($d, 0775, true);
    return $dirs[] = realpath($d);
}

function rrm(string $d): void
{
    if (is_link($d) || is_file($d)) { @unlink($d) || @rmdir($d); return; }
    foreach (scandir($d) as $n) if ($n !== '.' && $n !== '..') rrm($d . DIRECTORY_SEPARATOR . $n);
    @rmdir($d);
}

function freePort(): int
{
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $p = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
    fclose($s);
    return $p;
}

function startServer(string $appDir, ?string $root): int
{
    global $procs, $WIN;
    $port = freePort();
    $env = array_merge(getenv(), ['MUSE_PORT' => (string)$port]);
    if ($root === null) unset($env['MUSE_ROOT']);
    else $env['MUSE_ROOT'] = $root;
    $cmd = [PHP_BINARY, '-d', 'display_errors=0', '-d', 'post_max_size=0', '-d', 'upload_max_filesize=100M', '-d', 'max_file_uploads=1000', '-S', "127.0.0.1:$port", 'server.php'];
    $null = ['file', $WIN ? 'NUL' : '/dev/null', 'w'];
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => $null, 2 => $null], $pipes, $appDir, $env);
    if (!is_resource($p)) { echo "cannot start php\n"; exit(2); }
    $procs[] = $p;
    for ($i = 0; $i < 100; $i++) {
        $c = @fsockopen('127.0.0.1', $port, $e, $m, 0.2);
        if ($c) { fclose($c); return $port; }
        usleep(100000);
    }
    echo "server did not start\n";
    exit(2);
}

function http(int $port, string $method, string $path, array $h = [], string $body = ''): array
{
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $h), 'content' => $body, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60]]);
    $res = @file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
    $status = 0;
    $rh = [];
    foreach ($http_response_header ?? [] as $l) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $l, $m)) $status = (int)$m[1];
        elseif (strpos($l, ':') !== false) { [$k, $v] = explode(':', $l, 2); $rh[strtolower(trim($k))] = trim($v); }
    }
    return [$status, (string)$res, $rh];
}

$X = ['X-Requested-With: local-files'];
function get(int $p, string $path, array $h = []): array { return http($p, 'GET', $path, $h); }
function post(int $p, string $path, string $body = '', array $h = []): array { global $X; return http($p, 'POST', $path, array_merge($X, $h), $body); }
function j(array $r) { return json_decode($r[1], true); }
$q = fn(string $s) => rawurlencode($s);

$root = tmpdir();
$outside = tmpdir();
file_put_contents("$outside/secret.txt", 'TOP SECRET');
$port = startServer($app, $root);
echo "server on :$port, root $root\n";

echo "static and headers\n";
[$s, $b, $h] = get($port, '/');
check('GET / serves the UI', $s === 200 && stripos($b, '<html') !== false, "status $s");
check('UI cannot be framed by other sites', strpos($h['content-security-policy'] ?? '', "frame-ancestors 'self'") !== false);
check('GET /app.js', get($port, '/app.js')[0] === 200);
check('unknown path is 404', get($port, '/nope')[0] === 404);
check('wrong Host is refused', get($port, '/api/info', ['Host: evil.test'])[0] === 403);
check('cross-site request is refused', get($port, '/api/info', ['Sec-Fetch-Site: cross-site'])[0] === 403);
check('POST without the custom header is refused', http($port, 'POST', '/api/write?path=x.txt', [], 'x')[0] === 403);
[$s, $b, $h] = get($port, '/api/info');
check('info works and is not cached', $s === 200 && ($h['cache-control'] ?? '') === 'no-store' && isset(j([$s, $b])['root']));

echo "files\n";
$ar = "\u{0645}\u{0644}\u{0641}.txt";
check('write', post($port, '/api/write?path=a.txt', "hello\n")[0] === 200);
check('read', (j(get($port, '/api/read?path=a.txt'))['content'] ?? '') === "hello\n");
check('write creates parent folders', post($port, '/api/write?path=d1/d2/n.txt', 'nested')[0] === 200 && is_file("$root/d1/d2/n.txt"));
check('non-ASCII name', post($port, '/api/write?path=' . $q($ar), 'x')[0] === 200 && is_file("$root/$ar"));
$names = array_column(j(get($port, '/api/list?path='))['items'], 'name');
check('list shows the files', in_array('a.txt', $names, true) && in_array('d1', $names, true));
check('mkdir', post($port, '/api/mkdir?path=newdir')[0] === 200 && is_dir("$root/newdir"));
check('rename and move', post($port, '/api/rename?path=a.txt&to=newdir/b.txt')[0] === 200 && is_file("$root/newdir/b.txt") && !is_file("$root/a.txt"));
$r = post($port, '/api/copy?path=newdir/b.txt&to=newdir/b.txt');
check('copy never overwrites', $r[0] === 200 && is_file("$root/newdir/b (1).txt"), $r[1]);
check('delete file', post($port, '/api/delete?path=newdir/b.txt')[0] === 200 && !is_file("$root/newdir/b.txt"));
check('delete folder', post($port, '/api/delete?path=newdir')[0] === 200 && !is_dir("$root/newdir"));
check('the controlled folder itself cannot be deleted', post($port, '/api/delete?path=')[0] === 403);

echo "path protection\n";
check('.. is refused', get($port, '/api/read?path=' . $q('../x'))[0] === 400);
check('.. in the middle is refused', get($port, '/api/read?path=' . $q('d1/../../x'))[0] === 400);
check('write with .. is refused', post($port, '/api/write?path=' . $q('../evil.txt'), 'x')[0] === 400 && !is_file(dirname($root) . '/evil.txt'));
check('missing file is 404', get($port, '/api/read?path=nothing.txt')[0] === 404);
$linked = @symlink($outside, "$root/lnk");
if ($linked) {
    check('read through a link to outside is refused', get($port, '/api/read?path=lnk/secret.txt')[0] === 403);
    check('write through a link to outside is refused', post($port, '/api/write?path=lnk/pwn.txt', 'x')[0] === 403 && !is_file("$outside/pwn.txt"));
    @symlink("$outside/newfile.txt", "$root/dangling");
    check('write through a broken link to outside is refused', post($port, '/api/write?path=dangling', 'x')[0] === 403 && !is_file("$outside/newfile.txt"));
} else {
    echo "  skip  link tests (no permission to create links)\n";
}

echo "upload, zip\n";
$bd = 'B' . bin2hex(random_bytes(6));
$dd = str_repeat('-', 2);
$mp = "{$dd}{$bd}\r\nContent-Disposition: form-data; name=\"files[]\"; filename=\"up.txt\"\r\nContent-Type: text/plain\r\n\r\nUPLOADED\r\n{$dd}{$bd}{$dd}\r\n";
$hdr = ['Content-Type: multipart/form-data; boundary=' . $bd];
check('upload', post($port, '/api/upload?path=', $mp, $hdr)[0] === 200 && file_get_contents("$root/up.txt") === 'UPLOADED');
post($port, '/api/upload?path=', $mp, $hdr);
check('upload keeps the old file and numbers the new one', is_file("$root/up (1).txt"));
if (class_exists('ZipArchive')) {
    [$s, $b, $h] = get($port, '/api/zip?path=d1');
    check('zip download', $s === 200 && substr($b, 0, 2) === 'PK');
    $r = post($port, '/api/compress?path=d1&to=out.zip');
    check('compress to a zip file', $r[0] === 200 && is_file("$root/out.zip"), $r[1]);
    $r = post($port, '/api/unzip?path=out.zip&to=unz');
    check('unzip', $r[0] === 200 && file_get_contents("$root/unz/d1/d2/n.txt") === 'nested', $r[1]);
    $z = new ZipArchive;
    $z->open("$root/evil.zip", ZipArchive::CREATE);
    $z->addFromString('../../escaped.txt', 'x');
    $z->addFromString('fine.txt', 'ok');
    $z->close();
    post($port, '/api/unzip?path=evil.zip&to=evil');
    check('unzip ignores entries that climb out (zip slip)', !is_file(dirname($root) . '/escaped.txt') && !is_file("$root/escaped.txt") && is_file("$root/evil/fine.txt"));
} else {
    echo "  skip  zip tests (zip extension missing)\n";
}

echo "media ranges\n";
file_put_contents("$root/big.mp4", str_repeat('0', 6 * 1024 * 1024));
[$s, $b, $h] = get($port, '/api/raw?path=big.mp4', ['Range: bytes=0-']);
check('open ended video range is capped at 4 MB', $s === 206 && ($h['content-range'] ?? '') === 'bytes 0-4194303/6291456' && strlen($b) === 4194304, "status $s " . ($h['content-range'] ?? ''));
[$s, $b, $h] = get($port, '/api/raw?path=big.mp4', ['Range: bytes=4194304-']);
check('last range reaches the end', $s === 206 && ($h['content-range'] ?? '') === 'bytes 4194304-6291455/6291456');
check('range past the end is 416', get($port, '/api/raw?path=big.mp4', ['Range: bytes=9999999-'])[0] === 416);
[$s, $b, $h] = get($port, '/api/raw?path=up.txt', ['Range: bytes=0-3']);
check('small text range', $s === 206 && $b === 'UPLO');
check('download sends an attachment header', strpos(get($port, '/api/download?path=up.txt')[2]['content-disposition'] ?? '', 'attachment') === 0);

echo "terminal\n";
$shell = $WIN ? 'powershell' : 'sh';
$echo = $WIN ? 'Write-Output hi' : 'echo hi';
$r = post($port, '/api/exec?path=&shell=' . $shell, $echo);
check('command runs', $r[0] === 200 && (j($r)['code'] ?? -1) === 0 && trim(j($r)['out'] ?? '') === 'hi', $r[1]);
check('command runs in the given folder', $r[0] === 200 && post($port, '/api/exec?path=d1&shell=' . $shell, $WIN ? 'Get-ChildItem -Name' : 'ls')[1] !== '' );
$outsideCmd = $WIN ? 'Get-Content "' . $outside . '\\secret.txt"' : 'cat ' . $outside . '/secret.txt';
check('path outside the folder is blocked', post($port, '/api/exec?path=&shell=' . $shell, $outsideCmd)[0] === 403);
check('parent folder is blocked', post($port, '/api/exec?path=&shell=' . $shell, $WIN ? 'Get-Content ..\\x' : 'cat ../x')[0] === 403);
check('empty command is 400', post($port, '/api/exec?path=&shell=' . $shell, '  ')[0] === 400);
check('unknown shell is 400', post($port, '/api/exec?path=&shell=zsh', $echo)[0] === 400);

echo "log\n";
$items = j(get($port, '/api/log?n=5'))['items'] ?? [];
check('log has entries', count($items) > 0 && isset($items[0]['action']));
check('unknown action is 404', get($port, '/api/nothing')[0] === 404);

echo "application folder protection\n";
$top = tmpdir();
mkdir("$top/proj/app", 0775, true);
copy("$app/server.php", "$top/proj/app/server.php");
$p2 = startServer("$top/proj/app", $top);
check('files outside the app folder can be written', post($p2, '/api/write?path=free.txt', 'x')[0] === 200);
check('server.php cannot be overwritten', post($p2, '/api/write?path=proj/app/server.php', 'x')[0] === 403);
check('app folder cannot be deleted', post($p2, '/api/delete?path=proj/app')[0] === 403);
check('parent of the app folder cannot be deleted', post($p2, '/api/delete?path=proj')[0] === 403);
check('terminal cannot run inside the app folder', post($p2, '/api/exec?path=proj/app&shell=' . $shell, $echo)[0] === 403);
check('server.php is still intact', filesize("$top/proj/app/server.php") === filesize("$app/server.php"));

echo "config file\n";
$cfgTop = tmpdir();
mkdir("$cfgTop/proj/app", 0775, true);
mkdir("$cfgTop/proj/files", 0775, true);
copy("$app/server.php", "$cfgTop/proj/app/server.php");
file_put_contents("$cfgTop/proj/config.txt", "folder=files\r\nnetwork=on\r\n");
$p4 = startServer("$cfgTop/proj/app", null);
$i4 = j(get($p4, '/api/info'));
check('relative folder from config.txt', ($i4['root'] ?? '') === 'files', json_encode($i4));
check('network on from config.txt', ($i4['network'] ?? null) === true);
file_put_contents("$cfgTop/proj/config.txt", "folder=files\r\nnetwork=off\r\n");
check('network change applies without restart', (j(get($p4, '/api/info'))['network'] ?? null) === false);

$cfgTop2 = tmpdir();
mkdir("$cfgTop2/proj/app", 0775, true);
copy("$app/server.php", "$cfgTop2/proj/app/server.php");
file_put_contents("$cfgTop2/proj/config.txt", "folder=\r\n");
$p5 = startServer("$cfgTop2/proj/app", null);
check('empty folder uses the workspace folder', (j(get($p5, '/api/info'))['root'] ?? '') === 'workspace' && is_dir("$cfgTop2/proj/workspace"));

$p3 = startServer($app, dirname($app));
check('the application folder cannot be the controlled folder', get($p3, '/api/list?path=')[0] === 500);

foreach ($procs as $p) { @proc_terminate($p); @proc_close($p); }
foreach ($dirs as $d) rrm($d);
@rmdir(__DIR__ . DIRECTORY_SEPARATOR . 'tmp');
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
