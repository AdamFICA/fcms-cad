<?php
/**
 * CAD Repo helpers. Not a public URL (Apache denies /config).
 */

const CAD_DESIGNS = '/var/www/designs';
const CAD_EXPORTS = '/var/www/exports';
const CAD_SESSIONS = '/var/www/sessions';
const CAD_EDITOR = '/opt/solidcraft-editor';
const CAD_CLI = '/usr/local/bin/solidcraft-cli';
const CAD_GIT = '/usr/bin/git';

function cad_env_load(): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $path = '/var/www/cad.env';
    if (!is_readable($path)) {
        return;
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return;
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v);
        if ($v !== '' && ($v[0] === '"' || $v[0] === "'") && str_ends_with($v, $v[0])) {
            $v = substr($v, 1, -1);
        }
        if ($k === '') {
            continue;
        }
        if (getenv($k) === false) {
            putenv($k . '=' . $v);
        }
        $_ENV[$k] = $v;
    }
}

function cad_env(string $key, string $default = ''): string {
    cad_env_load();
    if (isset($_ENV[$key]) && (string)$_ENV[$key] !== '') {
        return trim((string)$_ENV[$key]);
    }
    $got = getenv($key);
    if ($got === false || $got === '') {
        return $default;
    }
    return trim((string)$got);
}

function cad_base(): string {
    $fwd = $_SERVER['HTTP_X_FORWARDED_PREFIX'] ?? '';
    if (is_string($fwd) && $fwd !== '') {
        $fwd = '/' . trim($fwd, '/');
        return $fwd === '/' ? '' : $fwd;
    }
    // Direct loopback (127.0.0.1:8083) has no prefix. Public traffic always sends X-Forwarded-Prefix.
    return '';
}

function cad_url(string $path = '/'): string {
    if ($path === '' || $path[0] !== '/') {
        $path = '/' . $path;
    }
    return cad_base() . $path;
}

function cad_h(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cad_version(): string {
    // Git replaces VERSION on pull, which can leave its single-file bind mount stale.
    // The directory-mounted copy is refreshed automatically by the Git hooks.
    $v = @file_get_contents('/var/www/build-info/VERSION');
    if ($v === false || trim($v) === '') {
        $v = @file_get_contents('/var/www/VERSION');
    }
    return $v === false ? '' : trim($v);
}

function cad_commit(): string {
    $path = '/var/www/build-info/VERSION_COMMIT';
    if (!@is_file($path)) {
        return '';
    }
    $c = @file_get_contents($path);
    $c = $c === false ? '' : trim($c);
    return preg_match('/\A[0-9a-f]{7,40}\z/', $c) === 1 ? $c : '';
}

function cad_footer_version(): string {
    $html = 'CAD Repo ' . cad_h(cad_version());
    $commit = cad_commit();
    if ($commit !== '') {
        $url = 'https://github.com/AdamFICA/fcms-cad/commit/' . $commit;
        $html .= ' · <a href="' . cad_h($url) . '" title="View this commit on GitHub">' . cad_h($commit) . '</a>';
    }
    return $html;
}

function cad_user(): ?array {
    if (empty($_SESSION['cad_user']) || !is_array($_SESSION['cad_user'])) {
        return null;
    }
    return $_SESSION['cad_user'];
}

function cad_require_user(): array {
    $u = cad_user();
    if ($u === null) {
        header('Location: ' . cad_url('/login'), true, 303);
        exit;
    }
    return $u;
}

function cad_csrf(): string {
    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function cad_csrf_ok(): bool {
    $sent = $_POST['csrf'] ?? '';
    $have = $_SESSION['csrf'] ?? '';
    return is_string($sent) && is_string($have) && $have !== '' && hash_equals($have, $sent);
}

function cad_flash(?string $msg = null, string $kind = 'ok'): ?array {
    if ($msg !== null) {
        $_SESSION['flash'] = ['msg' => $msg, 'kind' => $kind];
        return null;
    }
    if (empty($_SESSION['flash']) || !is_array($_SESSION['flash'])) {
        return null;
    }
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

function cad_b64url_decode(string $s) {
    $s = strtr($s, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) {
        $s .= str_repeat('=', 4 - $pad);
    }
    return base64_decode($s, true);
}

function cad_slug_ok(string $slug): bool {
    return (bool)preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/', $slug);
}

function cad_file_ok(string $name): bool {
    return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.(json|sc)$/', $name);
}

function cad_export_name_ok(string $name): bool {
    return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,160}\.(json|sc|step|stp|stl|png|pdf)$/', $name);
}

/** Resolve a path under $root. Returns real path or null. */
function cad_under(string $root, string $rel): ?string {
    $rel = str_replace('\\', '/', $rel);
    if ($rel === '' || str_contains($rel, "\0") || str_starts_with($rel, '/') || preg_match('#(^|/)\.\.(/|$)#', $rel)) {
        return null;
    }
    $rootReal = realpath($root);
    if ($rootReal === false) {
        return null;
    }
    $full = $rootReal . '/' . $rel;
    $real = realpath($full);
    if ($real === false) {
        return null;
    }
    if ($real !== $rootReal && !str_starts_with($real, $rootReal . '/')) {
        return null;
    }
    return $real;
}

/**
 * Hard limit for one solidcraft-cli run, in seconds. The largest supported
 * generator design (6x6 bit holder, dense spacing) measured about 165 s.
 */
const CAD_BUILD_TIMEOUT = 600;

/** Kill a process and every descendant (depth first). */
function cad_kill_tree(int $pid, int $signal = 9): void {
    if ($pid <= 1) {
        return;
    }
    $children = [];
    foreach (glob('/proc/' . $pid . '/task/*/children') ?: [] as $f) {
        $txt = @file_get_contents($f);
        if (is_string($txt)) {
            foreach (preg_split('/\s+/', trim($txt)) ?: [] as $c) {
                if ($c !== '' && ctype_digit($c)) {
                    $children[] = (int)$c;
                }
            }
        }
    }
    foreach ($children as $c) {
        cad_kill_tree($c, $signal);
    }
    if (function_exists('posix_kill')) {
        @posix_kill($pid, $signal);
    }
}

/**
 * Run a program with an argv array. Never passes a shell string.
 * The process is always killed (SIGTERM, then SIGKILL, whole tree) when it
 * runs longer than $timeout seconds, so a runaway build cannot linger.
 *
 * @param list<string> $argv
 * @return array{code:int, stdout:string, stderr:string, timed_out:bool}
 */
function cad_proc(array $argv, ?string $cwd = null, int $timeout = CAD_BUILD_TIMEOUT): array {
    $allowed = [CAD_CLI, CAD_GIT];
    if ($argv === [] || !in_array($argv[0], $allowed, true)) {
        return ['code' => 127, 'stdout' => '', 'stderr' => 'refused: program is not allowed', 'timed_out' => false];
    }
    $desc = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $env = [
        'PATH' => '/usr/local/bin:/usr/bin:/bin',
        'HOME' => '/tmp',
        'LANG' => 'C.UTF-8',
        'GIT_CONFIG_NOSYSTEM' => '0',
        'GIT_TERMINAL_PROMPT' => '0',
    ];
    $proc = proc_open($argv, $desc, $pipes, $cwd, $env);
    if (!is_resource($proc)) {
        return ['code' => 127, 'stdout' => '', 'stderr' => 'could not start ' . basename($argv[0]), 'timed_out' => false];
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $timedOut = false;
    $start = microtime(true);
    $status = proc_get_status($proc);
    $pid = (int)($status['pid'] ?? 0);
    while (true) {
        $stdout .= stream_get_contents($pipes[1]) ?: '';
        $stderr .= stream_get_contents($pipes[2]) ?: '';
        $status = proc_get_status($proc);
        if (!$status['running']) {
            break;
        }
        if ((microtime(true) - $start) > $timeout) {
            $timedOut = true;
            proc_terminate($proc, 15);
            $grace = microtime(true) + 3;
            while (microtime(true) < $grace) {
                usleep(100000);
                $st = proc_get_status($proc);
                if (!$st['running']) {
                    break;
                }
            }
            cad_kill_tree($pid, 9);
            proc_terminate($proc, 9);
            $stderr .= "\ntimed out after " . $timeout . " s";
            // Give the kernel a moment to reap, but never wait forever.
            $hard = microtime(true) + 5;
            while (microtime(true) < $hard) {
                $st = proc_get_status($proc);
                if (!$st['running']) {
                    break;
                }
                usleep(100000);
            }
            break;
        }
        usleep(50000);
    }
    $stdout .= stream_get_contents($pipes[1]) ?: '';
    $stderr .= stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if (!$timedOut && isset($status['exitcode']) && $status['exitcode'] >= 0) {
        $code = $status['exitcode'];
    }
    if ($timedOut) {
        $code = 124;
    }
    return ['code' => (int)$code, 'stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => $timedOut];
}

/** Release the session lock so a slow build never blocks this user's other pages. */
function cad_session_release(): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

/** Re-open the session for writing (for flash messages after a build). */
function cad_session_resume(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
}

function cad_git(array $args, ?string $cwd = null): array {
    $argv = array_merge([CAD_GIT, '-c', 'safe.directory=/var/www/designs', '-c', 'safe.directory=*'], $args);
    return cad_proc($argv, $cwd ?? CAD_DESIGNS);
}

function cad_git_commit(string $rel, string $message, array $user): array {
    $name = trim((string)($user['name'] ?? ''));
    if ($name === '') {
        $name = trim((string)($user['login'] ?? 'cad'));
    }
    $login = preg_replace('/[^A-Za-z0-9._-]+/', '', (string)($user['login'] ?? 'cad')) ?: 'cad';
    $email = $login . '@fcms.local';
    $add = cad_git(['add', '--', $rel]);
    if ($add['code'] !== 0) {
        return $add;
    }
    return cad_git([
        '-c', 'user.name=' . $name,
        '-c', 'user.email=' . $email,
        'commit', '-m', $message, '--', $rel,
    ]);
}

function cad_projects(): array {
    $out = [];
    if (!is_dir(CAD_DESIGNS)) {
        return $out;
    }
    foreach (scandir(CAD_DESIGNS) ?: [] as $name) {
        if ($name === '.' || $name === '..' || $name === '.git') {
            continue;
        }
        $path = CAD_DESIGNS . '/' . $name;
        if (is_dir($path) && cad_slug_ok($name)) {
            $out[] = $name;
        }
    }
    sort($out);
    return $out;
}

/**
 * True when JSON text is a SolidCraft design document: a non-empty list of commands
 * ([{"command": ...}, ...]) or an object with a "commands" list.
 * Generator settings (generator-params.json, *-params.json), project.json and other
 * metadata are plain objects without commands, so they are not designs.
 */
function cad_json_is_design(string $text): bool {
    if (str_starts_with($text, "\xEF\xBB\xBF")) {
        $text = substr($text, 3);
    }
    try {
        $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return false;
    }
    if (!is_array($data)) {
        return false;
    }
    if (array_is_list($data)) {
        if ($data === []) {
            return false;
        }
        foreach ($data as $item) {
            if (!is_array($item) || !isset($item['command']) || !is_string($item['command'])) {
                return false;
            }
        }
        return true;
    }
    return isset($data['commands']) && is_array($data['commands']) && array_is_list($data['commands']);
}

/**
 * True when a project file is a SolidCraft design that can be built, downloaded as .sc
 * and opened in the Web Editor. Every .sc file counts; a .json file counts only when its
 * content is a SolidCraft design document (see cad_json_is_design).
 */
function cad_path_is_design(string $path): bool {
    $name = strtolower(basename($path));
    if (str_ends_with($name, '.sc')) {
        return is_file($path);
    }
    if (!str_ends_with($name, '.json') || $name === 'project.json' || !is_file($path)) {
        return false;
    }
    $text = @file_get_contents($path);
    return is_string($text) && cad_json_is_design($text);
}

/**
 * 422 reply for a file that exists in a project but is not a SolidCraft design
 * (for example generator-params.json). Plain text, so the Web Editor and curl show the reason.
 */
function cad_not_a_design(string $name): void {
    http_response_code(422);
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo $name . " is not a SolidCraft design, so it cannot be opened in the Web Editor. Open the project's design file instead.\n";
    exit;
}

/** Name of a root .json/.sc file of the project whose basename is $base but which is not a design, or null. */
function cad_non_design_by_base(string $slug, string $base): ?string {
    $dir = cad_slug_ok($slug) ? cad_under(CAD_DESIGNS, $slug) : null;
    if ($dir === null || !is_dir($dir)) {
        return null;
    }
    foreach (['json', 'sc'] as $ext) {
        foreach (glob($dir . '/*.' . $ext) ?: [] as $path) {
            if (strcasecmp(pathinfo($path, PATHINFO_FILENAME), $base) === 0 && !cad_path_is_design($path)) {
                return basename($path);
            }
        }
    }
    return null;
}

function cad_design_files(string $slug): array {
    $dir = cad_under(CAD_DESIGNS, $slug);
    $files = [];
    if ($dir === null || !is_dir($dir)) {
        return $files;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) {
            continue;
        }
        $name = $f->getFilename();
        if (!preg_match('/\.(json|sc)$/i', $name)) {
            continue;
        }
        $rel = substr($f->getPathname(), strlen($dir) + 1);
        // Only CAD sources at the project root. project.json is metadata, not a design,
        // and photos/ and print-files/ hold other project assets.
        if (str_contains($rel, '/') || strtolower($name) === 'project.json') {
            continue;
        }
        // Settings and other non-design JSON (generator-params.json, ...) are not CAD sources.
        if (!cad_path_is_design($f->getPathname())) {
            continue;
        }
        $files[] = [
            'rel' => $rel,
            'name' => $name,
            'size' => $f->getSize(),
            'mtime' => $f->getMTime(),
        ];
    }
    usort($files, fn($a, $b) => strcmp($a['rel'], $b['rel']));
    return $files;
}

/** Group CAD design files into one entry per directory and basename. */
function cad_group_design_files(array $files): array {
    $groups = [];
    foreach ($files as $f) {
        $rel = str_replace('\\', '/', (string)$f['rel']);
        $dot = strrpos($rel, '.');
        $ext = $dot === false ? '' : strtolower(substr($rel, $dot + 1));
        $key = $dot === false ? $rel : substr($rel, 0, $dot);
        if ($ext !== 'json' && $ext !== 'sc') {
            $key = $rel;
        }
        // Prefix keeps numeric basenames from being cast to integer keys.
        $key = '_' . $key;
        if (!isset($groups[$key])) {
            $groups[$key] = ['sc' => null, 'json' => null];
        }
        if ($ext === 'sc' || $ext === 'json') {
            $groups[$key][$ext] = $f;
        }
    }
    return array_values($groups);
}

/** An object-form CAD source can have an empty commands list, which cannot produce a .sc file. */
function cad_json_can_build_sc(?string $text): bool {
    if ($text === null || !cad_json_is_design($text)) {
        return false;
    }
    if (str_starts_with($text, "\xEF\xBB\xBF")) {
        $text = substr($text, 3);
    }
    $data = json_decode($text, true);
    $commands = array_is_list($data) ? $data : $data['commands'];
    return $commands !== [];
}

function cad_log(string $pathspec = '', int $limit = 30): array {
    // One git invocation: each commit starts with RS (\x1e), header fields are split by US (\x1f),
    // followed by the --name-only file list. Control separators cannot appear in subjects or paths
    // unquoted, so empty commits and root-level files parse cleanly.
    $viewer = cad_user();
    $filter = $viewer === null || !cad_is_admin($viewer);
    if ($filter && $pathspec !== '' && !cad_can_view_project($pathspec, $viewer)) {
        return [];
    }
    $args = ['-c', 'core.quotepath=false', 'log', '--date=iso-strict', '--name-only',
        '--pretty=format:%x1e%h%x1f%an%x1f%ad%x1f%s'];
    if ($filter) {
        // Inspect the full file list before limiting, including mixed commits.
        $args[] = '--no-renames';
        $args[] = '--diff-merges=separate';
    } else {
        $args[] = '-n';
        $args[] = (string)$limit;
    }
    if ($pathspec !== '' && !$filter) {
        $args[] = '--';
        $args[] = $pathspec;
    }
    $r = cad_git($args);
    $rows = [];
    if ($r['code'] !== 0 || trim($r['stdout']) === '') {
        return $rows;
    }
    $existing = array_fill_keys(cad_projects(), true);
    $visibilityCache = [];
    foreach (explode("\x1e", $r['stdout']) as $record) {
        if (trim($record) === '') {
            continue;
        }
        $lines = explode("\n", $record);
        $parts = explode("\x1f", array_shift($lines), 4);
        if (count($parts) < 4) {
            continue;
        }
        $projects = [];
        $hidden = false;
        $matchesPath = $pathspec === '' || !$filter;
        foreach ($lines as $file) {
            $file = rtrim($file, "\r");
            if ($file === '') {
                continue;
            }
            $file = cad_git_unquote_path($file);
            $slash = strpos($file, '/');
            if ($filter) {
                if ($file === $pathspec || ($pathspec !== '' && str_starts_with($file, $pathspec . '/'))) {
                    $matchesPath = true;
                }
                if ($slash !== false) {
                    $touched = substr($file, 0, $slash);
                    $visibilityCache[$touched] ??= cad_can_view_project($touched, $viewer);
                    if (!$visibilityCache[$touched]) {
                        $hidden = true;
                    }
                }
            }
            if ($slash === false || $slash === 0) {
                continue; // Root-level file such as .gitkeep: no project.
            }
            $slug = substr($file, 0, $slash);
            if (!cad_slug_ok($slug) || !isset($existing[$slug]) || in_array($slug, $projects, true)) {
                continue; // Deleted or invalid folder: never link to a 404.
            }
            if (!is_dir(CAD_DESIGNS . '/' . $slug)) {
                continue;
            }
            $projects[] = $slug;
        }
        if ($filter && ($hidden || !$matchesPath)) {
            continue;
        }
        $rows[] = [
            'hash' => trim($parts[0]),
            'author' => $parts[1],
            'date' => $parts[2],
            'message' => rtrim($parts[3], "\r"),
            'projects' => $projects,
        ];
        if ($filter && count($rows) >= $limit) {
            break;
        }
    }
    return $rows;
}

/** Decode a C-style quoted path from git (e.g. "dir/with space\t.json"). Unquoted paths pass through. */
function cad_git_unquote_path(string $path): string {
    if (strlen($path) < 2 || $path[0] !== '"' || substr($path, -1) !== '"') {
        return $path;
    }
    $inner = substr($path, 1, -1);
    $out = '';
    $len = strlen($inner);
    for ($i = 0; $i < $len; $i++) {
        $c = $inner[$i];
        if ($c !== '\\' || $i + 1 >= $len) {
            $out .= $c;
            continue;
        }
        $n = $inner[++$i];
        $map = ['a' => "\x07", 'b' => "\x08", 't' => "\t", 'n' => "\n", 'v' => "\x0b", 'f' => "\x0c", 'r' => "\r", '"' => '"', '\\' => '\\'];
        if (isset($map[$n])) {
            $out .= $map[$n];
        } elseif ($n >= '0' && $n <= '7' && $i + 2 < $len) {
            $oct = $n . $inner[$i + 1] . $inner[$i + 2];
            if (preg_match('/^[0-7]{3}$/', $oct)) {
                $out .= chr(octdec($oct));
                $i += 2;
            } else {
                $out .= $n;
            }
        } else {
            $out .= $n;
        }
    }
    return $out;
}

function cad_nonce_consume(string $nonce, int $exp): bool {
    if (!preg_match('/^[a-f0-9]{32}$/', $nonce)) {
        return false;
    }
    $dir = CAD_SESSIONS . '/nonces';
    if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
        return false;
    }
    // Drop expired nonce files.
    foreach (glob($dir . '/*') ?: [] as $f) {
        $stamp = (int)@file_get_contents($f);
        if ($stamp > 0 && $stamp < time() - 120) {
            @unlink($f);
        }
    }
    $path = $dir . '/' . $nonce;
    $fh = @fopen($path, 'x');
    if ($fh === false) {
        return false;
    }
    fwrite($fh, (string)$exp);
    fclose($fh);
    return true;
}

function cad_sso_verify(string $token): array {
    $secret = cad_env('FCMS_CAD_SSO_SECRET');
    if ($secret === '') {
        return ['ok' => false, 'error' => 'FCMS sign-in is not configured.'];
    }
    $parts = explode('.', $token);
    if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
        return ['ok' => false, 'error' => 'Sign-in ticket is malformed.'];
    }
    [$body, $sig] = $parts;
    $expect = rtrim(strtr(base64_encode(hash_hmac('sha256', $body, $secret, true)), '+/', '-_'), '=');
    if (!hash_equals($expect, $sig)) {
        return ['ok' => false, 'error' => 'Sign-in ticket signature is not valid.'];
    }
    $json = cad_b64url_decode($body);
    if ($json === false) {
        return ['ok' => false, 'error' => 'Sign-in ticket payload is not valid.'];
    }
    $payload = json_decode($json, true);
    if (!is_array($payload)) {
        return ['ok' => false, 'error' => 'Sign-in ticket payload is not valid.'];
    }
    if ((int)($payload['v'] ?? 0) !== 1) {
        return ['ok' => false, 'error' => 'Sign-in ticket version is not supported.'];
    }
    $sub = (int)($payload['sub'] ?? 0);
    $iat = (int)($payload['iat'] ?? 0);
    $exp = (int)($payload['exp'] ?? 0);
    $nonce = (string)($payload['n'] ?? '');
    $now = time();
    if ($sub <= 0 || $iat <= 0 || $exp <= 0) {
        return ['ok' => false, 'error' => 'Sign-in ticket is incomplete.'];
    }
    if ($exp < $now - 5 || $iat > $now + 30) {
        return ['ok' => false, 'error' => 'Sign-in ticket has expired. Open CAD again from FCMS.'];
    }
    if ($exp - $iat > 120) {
        return ['ok' => false, 'error' => 'Sign-in ticket lifetime is not valid.'];
    }
    if (!cad_nonce_consume($nonce, $exp)) {
        return ['ok' => false, 'error' => 'Sign-in ticket was already used or is not valid.'];
    }
    $login = (string)($payload['login'] ?? '');
    $name = (string)($payload['name'] ?? '');
    if ($name === '') {
        $name = $login !== '' ? $login : ('Employee ' . $sub);
    }
    return ['ok' => true, 'user' => [
        'sub' => $sub,
        'login' => $login,
        'name' => $name,
        'via' => 'fcms',
    ]];
}

function cad_login_local(string $login, string $password): bool {
    $admin = cad_env('CAD_BOOTSTRAP_ADMIN');
    if ($admin === '' || !hash_equals($admin, $login)) {
        return false;
    }
    $hash = cad_env('CAD_BOOTSTRAP_PASSWORD_HASH');
    if ($hash !== '') {
        return password_verify($password, $hash);
    }
    $plain = cad_env('CAD_BOOTSTRAP_PASSWORD');
    if ($plain === '') {
        return false;
    }
    return hash_equals($plain, $password);
}

function cad_starter_json(): string {
    $doc = [
        'commands' => [
            ['command' => 'parameters.add', 'params' => ['name' => 'L', 'expression' => '60 mm']],
            ['command' => 'parameters.add', 'params' => ['name' => 'W', 'expression' => '40 mm']],
            ['command' => 'parameters.add', 'params' => ['name' => 'T', 'expression' => '6 mm']],
            ['command' => 'parameters.add', 'params' => ['name' => 'H', 'expression' => '40 mm']],
            ['command' => 'solid.box', 'params' => ['length' => 'L', 'width' => 'W', 'height' => 'T', 'body_name' => 'Bracket']],
            ['command' => 'solid.box', 'params' => ['length' => 'L', 'width' => 'T', 'height' => 'H', 'operation' => 'join', 'targets' => ['Bracket'], 'name' => 'Upright']],
        ],
    ];
    return json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

function cad_mime(string $file): string {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    return match ($ext) {
        'html' => 'text/html; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'wasm' => 'application/wasm',
        'json' => 'application/json',
        'webmanifest' => 'application/manifest+json',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'pdf' => 'application/pdf',
        '3mf' => 'model/3mf',
        'webp' => 'image/webp',
        'jpg', 'jpeg' => 'image/jpeg',
        'ico' => 'image/x-icon',
        'otf' => 'font/otf',
        'ttf' => 'font/ttf',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'txt' => 'text/plain; charset=utf-8',
        'map' => 'application/json',
        default => 'application/octet-stream',
    };
}

function cad_send_file(string $path, string $downloadName, bool $attachment): void {
    if (!is_file($path) || !is_readable($path)) {
        http_response_code(404);
        echo 'Not found';
        return;
    }
    $mime = cad_mime($downloadName);
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($path));
    header('X-Content-Type-Options: nosniff');
    if ($attachment) {
        $safe = str_replace(['"', '\\', "\r", "\n"], '', $downloadName);
        header('Content-Disposition: attachment; filename="' . $safe . '"');
    }
    readfile($path);
}

/**
 * Resolve a design path to a .sc file.
 * A .sc source is served as-is. A .json source uses the cached export
 * exports/<slug>/<base>/<base>.sc when it is at least as new as the source;
 * otherwise solidcraft-cli run --save regenerates it.
 *
 * @return array{ok:bool, path?:string, name?:string, error?:string}
 */
function cad_resolve_sc(string $rel): array {
    $src = cad_under(CAD_DESIGNS, $rel);
    if ($src === null || !is_file($src) || !preg_match('/\.(json|sc)$/i', $src)) {
        return ['ok' => false, 'error' => 'Design file was not found.'];
    }
    if (!cad_path_is_design($src)) {
        return ['ok' => false, 'error' => basename($src) . ' is not a SolidCraft design.'];
    }
    $baseName = pathinfo($src, PATHINFO_FILENAME);
    if (str_ends_with(strtolower($src), '.sc')) {
        return ['ok' => true, 'path' => $src, 'name' => $baseName . '.sc'];
    }
    $parts = explode('/', str_replace('\\', '/', $rel));
    $slug = $parts[0] ?? '';
    if (!cad_slug_ok($slug)) {
        return ['ok' => false, 'error' => 'Project name is not valid.'];
    }
    $outDir = CAD_EXPORTS . '/' . $slug . '/' . $baseName;
    $sc = $outDir . '/' . $baseName . '.sc';
    $fresh = is_file($sc) && filemtime($sc) >= filemtime($src);
    if (!$fresh) {
        if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
            return ['ok' => false, 'error' => 'Could not create the export folder.'];
        }
        $run = cad_proc([CAD_CLI, 'run', $src, '--save', $sc], $outDir, CAD_BUILD_TIMEOUT);
        if ($run['code'] !== 0 || !is_file($sc)) {
            $msg = trim($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']);
            return ['ok' => false, 'error' => 'Could not build the .sc file.' . ($msg !== '' ? ' ' . $msg : '')];
        }
    }
    return ['ok' => true, 'path' => $sc, 'name' => $baseName . '.sc'];
}

function cad_send_sc(string $path, string $downloadName, bool $attachment): void {
    if (!is_file($path) || !is_readable($path)) {
        http_response_code(404);
        echo 'Not found';
        return;
    }
    header('Content-Type: application/x-solidcraft');
    header('Content-Length: ' . (string)filesize($path));
    header('X-Content-Type-Options: nosniff');
    $safe = str_replace(['"', '\\', "\r", "\n"], '', $downloadName);
    $disp = $attachment ? 'attachment' : 'inline';
    header('Content-Disposition: ' . $disp . '; filename="' . $safe . '"');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        readfile($path);
    }
}

/** Find a design in a project whose basename matches <name>. Prefers a .sc source. */
function cad_find_design_by_base(string $slug, string $base): ?string {
    if (!cad_slug_ok($slug) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}$/', $base)) {
        return null;
    }
    $sc = null;
    $json = null;
    foreach (cad_design_files($slug) as $f) {
        $bn = pathinfo($f['name'], PATHINFO_FILENAME);
        if ($bn !== $base) {
            continue;
        }
        $rel = $slug . '/' . $f['rel'];
        if (str_ends_with(strtolower($f['name']), '.sc')) {
            $sc = $rel;
        } elseif (str_ends_with(strtolower($f['name']), '.json')) {
            $json = $rel;
        }
    }
    return $sc ?? $json;
}

require_once __DIR__ . '/time.php';
require_once __DIR__ . '/zip.php';
require_once __DIR__ . '/threemf.php';
require_once __DIR__ . '/project.php';
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/thumbnails.php';
require_once __DIR__ . '/revisions.php';
require_once __DIR__ . '/nozzle.php';
require_once __DIR__ . '/solidcraft_updates.php';
require_once __DIR__ . '/autoname.php';
require_once __DIR__ . '/generator_save.php';
