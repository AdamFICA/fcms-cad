<?php
declare(strict_types=1);

require_once __DIR__ . '/config/bootstrap.php';

session_start();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH);
if (!is_string($path) || $path === '') {
    $path = '/';
}
$path = rawurldecode($path);
$base = cad_base();
if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
    $path = substr($path, strlen($base)) ?: '/';
}
if ($path !== '/' && str_ends_with($path, '/') && $path !== '/editor/') {
    $path = rtrim($path, '/') ?: '/';
}

function cad_layout(string $title, string $body, ?array $user, string $current = ''): void {
    $ver = cad_version();
    $nav = [
        '/' => 'Projects',
        '/new' => 'New design',
    ];
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . cad_h($title) . ' · SolidCraft CAD</title>';
    echo '<link rel="stylesheet" href="' . cad_h(cad_url('/css/cad.css')) . '">';
    echo '</head><body>';
    echo '<header class="top"><div class="top-inner">';
    echo '<a class="brand" href="' . cad_h(cad_url('/')) . '">Full Circle <span>CAD</span></a>';
    echo '<nav>';
    if ($user) {
        foreach ($nav as $href => $label) {
            $cls = ($current === $href) ? ' class="current"' : '';
            echo '<a' . $cls . ' href="' . cad_h(cad_url($href)) . '">' . cad_h($label) . '</a>';
        }
        $ed = ($current === '/editor') ? ' class="current"' : '';
        echo '<a class="btn secondary"' . ($current === '/editor' ? ' aria-current="page"' : '') . ' href="' . cad_h(cad_url('/editor/')) . '" target="_blank" rel="noopener">Open in Web Editor</a>';
        if (($user['via'] ?? '') === 'fcms') {
            echo '<a class="btn-back" href="/dashboard.php">Back to FCMS</a>';
        } else {
            echo '<form class="inline" method="post" action="' . cad_h(cad_url('/logout')) . '">';
            echo '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
            echo '<button class="btn-back" type="submit">Log out</button></form>';
        }
    }
    echo '</nav></div></header>';
    echo '<main class="wrap">';
    $flash = cad_flash();
    if ($flash) {
        $kind = ($flash['kind'] ?? '') === 'err' ? 'err' : 'ok';
        echo '<p class="flash ' . $kind . '">' . cad_h((string)($flash['msg'] ?? '')) . '</p>';
    }
    echo $body;
    echo '</main>';
    echo '<footer class="ver">SolidCraft CAD ' . cad_h($ver) . '</footer>';
    echo '</body></html>';
}

function cad_redirect(string $to): void {
    header('Location: ' . cad_url($to), true, 303);
    exit;
}

// ---- editor static files (signed in) ----
if ($path === '/editor' || str_starts_with($path, '/editor/')) {
    if (cad_user() === null) {
        cad_redirect('/login');
    }
    $rel = $path === '/editor' ? '' : substr($path, strlen('/editor/'));
    if ($rel === '' || str_ends_with($path, '/')) {
        $rel = 'index.html';
    }
    if ($path === '/editor') {
        header('Location: ' . cad_url('/editor/'), true, 302);
        exit;
    }
    $file = cad_under(CAD_EDITOR, $rel);
    if ($file === null || !is_file($file)) {
        http_response_code(404);
        echo 'Not found';
        exit;
    }
    cad_send_file($file, basename($file), false);
    exit;
}

// ---- SSO ----
if ($path === '/sso') {
    $token = isset($_GET['t']) && is_string($_GET['t']) ? $_GET['t'] : '';
    $res = cad_sso_verify($token);
    if (!$res['ok']) {
        http_response_code(403);
        cad_layout('Sign-in failed', '<h1>Could not sign in from FCMS</h1><p>' . cad_h($res['error']) . '</p><p><a href="' . cad_h(cad_url('/login')) . '">Use the CAD login</a></p>', null);
        exit;
    }
    session_regenerate_id(true);
    $_SESSION['cad_user'] = $res['user'];
    cad_redirect('/');
}

// ---- login ----
if ($path === '/login') {
    if (cad_user() !== null && $method === 'GET') {
        cad_redirect('/');
    }
    $error = '';
    if ($method === 'POST') {
        if (!cad_csrf_ok()) {
            $error = 'The form expired. Try again.';
        } else {
            $login = trim((string)($_POST['login'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            $fails = (int)($_SESSION['login_fails'] ?? 0);
            $until = (int)($_SESSION['login_until'] ?? 0);
            if ($until > time()) {
                $error = 'Too many attempts. Wait a minute and try again.';
            } elseif (cad_login_local($login, $password)) {
                session_regenerate_id(true);
                $_SESSION['cad_user'] = ['sub' => 0, 'login' => $login, 'name' => $login, 'via' => 'local'];
                $_SESSION['login_fails'] = 0;
                cad_redirect('/');
            } else {
                $fails++;
                $_SESSION['login_fails'] = $fails;
                if ($fails >= 8) {
                    $_SESSION['login_until'] = time() + 60;
                    $_SESSION['login_fails'] = 0;
                }
                $error = 'Login or password is not correct.';
            }
        }
    }
    $body = '<h1>SolidCraft CAD</h1><p class="muted">Sign in from the FCMS dashboard, or use the local CAD login.</p>';
    if ($error !== '') {
        $body .= '<p class="flash err">' . cad_h($error) . '</p>';
    }
    $body .= '<form class="card" method="post" action="' . cad_h(cad_url('/login')) . '">';
    $body .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
    $body .= '<label>Login <input name="login" autocomplete="username" required></label>';
    $body .= '<label>Password <input name="password" type="password" autocomplete="current-password" required></label>';
    $body .= '<button type="submit">Sign in</button></form>';
    cad_layout('Sign in', $body, null);
    exit;
}

if ($path === '/logout') {
    if ($method === 'POST' && cad_csrf_ok()) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }
    cad_redirect('/login');
}

$user = cad_require_user();

// ---- projects ----
if ($path === '/' || $path === '/projects') {
    $projects = cad_projects();
    $body = '<h1>Projects</h1>';
    $body .= '<p class="note">Desktop first: open a project and click <strong>Download .sc</strong> to edit in SolidCraft Desktop, save, then upload the file here to commit it. Or use <strong>Web Editor</strong> in the browser.</p>';
    $body .= '<p><a class="btn" href="' . cad_h(cad_url('/new')) . '">New design</a> ';
    $body .= '<a class="btn secondary" href="' . cad_h(cad_url('/editor/')) . '" target="_blank" rel="noopener">Open in Web Editor</a></p>';
    if (!$projects) {
        $body .= '<p>No projects yet.</p>';
    } else {
        $body .= '<ul class="cards">';
        foreach ($projects as $slug) {
            $n = count(cad_design_files($slug));
            $body .= '<li><a href="' . cad_h(cad_url('/project/' . rawurlencode($slug))) . '"><strong>' . cad_h($slug) . '</strong></a>';
            $body .= '<span class="muted">' . $n . ' design' . ($n === 1 ? '' : 's') . '</span></li>';
        }
        $body .= '</ul>';
    }
    $log = cad_log('', 12);
    $body .= '<h2>Recent commits</h2>' . cad_log_table($log);
    cad_layout('Projects', $body, $user, '/');
    exit;
}

if ($path === '/new') {
    $error = '';
    if ($method === 'POST') {
        if (!cad_csrf_ok()) {
            $error = 'The form expired. Try again.';
        } else {
            $slug = strtolower(trim((string)($_POST['project'] ?? '')));
            $name = trim((string)($_POST['filename'] ?? ''));
            $message = trim((string)($_POST['message'] ?? ''));
            if (!str_ends_with(strtolower($name), '.json')) {
                $name .= '.json';
            }
            if (!cad_slug_ok($slug)) {
                $error = 'Project name must be lowercase letters, numbers, dash or underscore.';
            } elseif (!cad_file_ok($name) || !str_ends_with(strtolower($name), '.json')) {
                $error = 'File name must be a simple .json name.';
            } else {
                $dir = CAD_DESIGNS . '/' . $slug;
                if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                    $error = 'Could not create the project folder.';
                } else {
                    $dest = $dir . '/' . $name;
                    if (file_exists($dest)) {
                        $error = 'That file already exists.';
                    } elseif (file_put_contents($dest, cad_starter_json()) === false) {
                        $error = 'Could not write the design.';
                    } else {
                        if ($message === '') {
                            $message = 'Add ' . $slug . '/' . $name;
                        }
                        $c = cad_git_commit($slug . '/' . $name, $message, $user);
                        if ($c['code'] !== 0) {
                            cad_flash('Design saved, but Git commit failed: ' . trim($c['stderr'] . ' ' . $c['stdout']), 'err');
                        } else {
                            cad_flash('Created ' . $slug . '/' . $name . ' and committed it.');
                        }
                        cad_redirect('/project/' . rawurlencode($slug));
                    }
                }
            }
        }
    }
    $opts = '';
    foreach (cad_projects() as $slug) {
        $opts .= '<option value="' . cad_h($slug) . '">';
    }
    $body = '<h1>New design</h1><p class="muted">Creates a starter parametric L-bracket JSON and commits it.</p>';
    if ($error !== '') {
        $body .= '<p class="flash err">' . cad_h($error) . '</p>';
    }
    $body .= '<form class="card" method="post" action="' . cad_h(cad_url('/new')) . '">';
    $body .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
    $body .= '<label>Project <input name="project" list="projects" required pattern="[a-z0-9][a-z0-9_-]{0,62}"></label>';
    $body .= '<datalist id="projects">' . $opts . '</datalist>';
    $body .= '<label>File name <input name="filename" value="bracket.json" required></label>';
    $body .= '<label>Commit message <input name="message" placeholder="Add bracket"></label>';
    $body .= '<button type="submit">Create and commit</button></form>';
    cad_layout('New design', $body, $user, '/new');
    exit;
}

if (preg_match('#^/project/([a-z0-9][a-z0-9_-]{0,62})$#', $path, $m)) {
    $slug = $m[1];
    $dir = cad_under(CAD_DESIGNS, $slug);
    if ($dir === null || !is_dir($dir)) {
        http_response_code(404);
        cad_layout('Not found', '<h1>Project not found</h1>', $user, '/');
        exit;
    }
    $files = cad_design_files($slug);
    $body = '<p><a href="' . cad_h(cad_url('/')) . '">Projects</a></p>';
    $body .= '<h1>' . cad_h($slug) . '</h1>';
    $body .= '<p><a class="btn secondary" href="' . cad_h(cad_url('/editor/')) . '" target="_blank" rel="noopener">Open in Web Editor</a></p>';
    $body .= '<p class="note">Desktop first: click <strong>Download .sc</strong> to edit in SolidCraft Desktop, save, then upload the file here to commit it. Or open <strong>Web Editor</strong> on that row to load the same design in the browser.</p>';
    if (!$files) {
        $body .= '<p>No design files in this project.</p>';
    } else {
        $body .= '<table><thead><tr><th>File</th><th>Size</th><th></th></tr></thead><tbody>';
        foreach ($files as $f) {
            $rel = $slug . '/' . $f['rel'];
            $q = rawurlencode($rel);
            $baseName = pathinfo($f['name'], PATHINFO_FILENAME);
            $scPath = cad_url('/sc/' . rawurlencode($slug) . '/' . rawurlencode($baseName) . '.sc');
            $editorOpen = cad_url('/editor/?open=' . rawurlencode($scPath));
            $body .= '<tr><td>' . cad_h($f['rel']) . '</td><td>' . cad_h((string)$f['size']) . ' B</td><td class="actions">';
            $body .= '<a class="btn" href="' . cad_h(cad_url('/download?kind=sc&path=' . $q)) . '">Download .sc</a>';
            $body .= '<a class="btn secondary" href="' . cad_h($editorOpen) . '" target="_blank" rel="noopener">Web Editor</a>';
            if (str_ends_with(strtolower($f['name']), '.json')) {
                $body .= '<a class="quiet" href="' . cad_h(cad_url('/download?kind=design&path=' . $q)) . '">Download source</a>';
            }
            $body .= '<form class="inline" method="post" action="' . cad_h(cad_url('/build')) . '">';
            $body .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
            $body .= '<input type="hidden" name="path" value="' . cad_h($rel) . '">';
            $body .= '<button class="secondary" type="submit">Build &amp; Export</button></form>';
            $body .= '</td></tr>';
        }
        $body .= '</tbody></table>';
    }

    $body .= '<h2>Upload a design</h2>';
    $body .= '<form class="card" method="post" action="' . cad_h(cad_url('/upload')) . '" enctype="multipart/form-data">';
    $body .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
    $body .= '<input type="hidden" name="project" value="' . cad_h($slug) . '">';
    $body .= '<label>File (.json or .sc) <input type="file" name="design" accept=".json,.sc" required></label>';
    $body .= '<label>Commit message <input name="message" placeholder="Update from SolidCraft"></label>';
    $body .= '<button type="submit">Upload and commit</button></form>';

    $exports = cad_list_exports($slug);
    $body .= '<h2>Exports</h2>';
    if (!$exports) {
        $body .= '<p class="muted">No exports yet. Use Build &amp; Export on a design.</p>';
    } else {
        $body .= '<ul class="files">';
        foreach ($exports as $ex) {
            $body .= '<li><a href="' . cad_h(cad_url('/download?kind=export&path=' . rawurlencode($slug . '/' . $ex))) . '">' . cad_h($ex) . '</a></li>';
        }
        $body .= '</ul>';
    }

    $body .= '<h2>History</h2>' . cad_log_table(cad_log($slug, 40));
    cad_layout($slug, $body, $user, '/');
    exit;
}

if ($path === '/upload' && $method === 'POST') {
    if (!cad_csrf_ok()) {
        cad_flash('The form expired. Try again.', 'err');
        cad_redirect('/');
    }
    $slug = strtolower(trim((string)($_POST['project'] ?? '')));
    if (!cad_slug_ok($slug)) {
        cad_flash('Project name is not valid.', 'err');
        cad_redirect('/');
    }
    $dir = CAD_DESIGNS . '/' . $slug;
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        cad_flash('Could not create the project folder.', 'err');
        cad_redirect('/');
    }
    $up = $_FILES['design'] ?? null;
    if (!is_array($up) || (int)($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        cad_flash('Upload failed.', 'err');
        cad_redirect('/project/' . rawurlencode($slug));
    }
    $orig = basename((string)($up['name'] ?? ''));
    if (!cad_file_ok($orig)) {
        cad_flash('Only simple .json or .sc file names are accepted.', 'err');
        cad_redirect('/project/' . rawurlencode($slug));
    }
    $tmp = (string)($up['tmp_name'] ?? '');
    $raw = is_uploaded_file($tmp) ? file_get_contents($tmp) : false;
    if ($raw === false) {
        cad_flash('Could not read the upload.', 'err');
        cad_redirect('/project/' . rawurlencode($slug));
    }
    if (str_ends_with(strtolower($orig), '.json')) {
        json_decode($raw);
        if (json_last_error() !== JSON_ERROR_NONE) {
            cad_flash('That .json file is not valid JSON.', 'err');
            cad_redirect('/project/' . rawurlencode($slug));
        }
    } else {
        if (!str_starts_with($raw, "PK")) {
            cad_flash('That .sc file is not a SolidCraft archive.', 'err');
            cad_redirect('/project/' . rawurlencode($slug));
        }
    }
    $dest = $dir . '/' . $orig;
    if (file_put_contents($dest, $raw) === false) {
        cad_flash('Could not save the upload.', 'err');
        cad_redirect('/project/' . rawurlencode($slug));
    }
    $message = trim((string)($_POST['message'] ?? ''));
    if ($message === '') {
        $message = 'Upload ' . $slug . '/' . $orig;
    }
    $c = cad_git_commit($slug . '/' . $orig, $message, $user);
    if ($c['code'] !== 0 && !str_contains($c['stdout'] . $c['stderr'], 'nothing to commit')) {
        cad_flash('Saved, but Git commit failed: ' . trim($c['stderr'] . ' ' . $c['stdout']), 'err');
    } else {
        cad_flash('Uploaded and committed ' . $slug . '/' . $orig . '.');
    }
    cad_redirect('/project/' . rawurlencode($slug));
}

if ($path === '/build' && $method === 'POST') {
    if (!cad_csrf_ok()) {
        cad_flash('The form expired. Try again.', 'err');
        cad_redirect('/');
    }
    $rel = (string)($_POST['path'] ?? '');
    $src = cad_under(CAD_DESIGNS, $rel);
    if ($src === null || !is_file($src) || !preg_match('/\.(json|sc)$/i', $src)) {
        cad_flash('Design file was not found.', 'err');
        cad_redirect('/');
    }
    $parts = explode('/', str_replace('\\', '/', $rel));
    $slug = $parts[0] ?? '';
    if (!cad_slug_ok($slug)) {
        cad_flash('Project name is not valid.', 'err');
        cad_redirect('/');
    }
    $baseName = pathinfo($src, PATHINFO_FILENAME);
    $outDir = CAD_EXPORTS . '/' . $slug . '/' . $baseName;
    if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
        cad_flash('Could not create the export folder.', 'err');
        cad_redirect('/project/' . rawurlencode($slug));
    }
    $step = $outDir . '/' . $baseName . '.step';
    $stl = $outDir . '/' . $baseName . '.stl';
    $sc = $outDir . '/' . $baseName . '.sc';
    $meas = $outDir . '/' . $baseName . '.measure.json';

    $run = cad_proc([CAD_CLI, 'run', $src, '--out', $step, '--out', $stl, '--save', $sc], $outDir, 180);
    $eval = cad_proc([CAD_CLI, 'eval', $src, '--json-out', $meas], $outDir, 180);
    if ($run['code'] !== 0) {
        cad_flash('Build failed: ' . trim($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']), 'err');
    } elseif ($eval['code'] !== 0) {
        cad_flash('Exported, but measurement failed: ' . trim($eval['stderr'] !== '' ? $eval['stderr'] : $eval['stdout']), 'err');
    } else {
        cad_flash('Built ' . $rel . '. STEP, STL, SC and measurements are ready to download.');
    }
    cad_redirect('/project/' . rawurlencode($slug));
}


// Inline .sc for the web editor ?open= path. Same-origin, signed-in only.
if (preg_match('#^/sc/([a-z0-9][a-z0-9_-]{0,62})/([A-Za-z0-9][A-Za-z0-9._-]{0,120})\.sc$#', $path, $m)) {
    $rel = cad_find_design_by_base($m[1], $m[2]);
    if ($rel === null) {
        http_response_code(404);
        echo 'Not found';
        exit;
    }
    $sc = cad_resolve_sc($rel);
    if (!$sc['ok']) {
        http_response_code(500);
        echo cad_h($sc['error'] ?? 'Could not prepare the design.');
        exit;
    }
    cad_send_sc($sc['path'], $sc['name'], false);
    exit;
}

if ($path === '/download') {
    $kind = (string)($_GET['kind'] ?? '');
    $rel = (string)($_GET['path'] ?? '');
    if ($kind === 'sc') {
        $sc = cad_resolve_sc($rel);
        if (!$sc['ok']) {
            http_response_code(404);
            echo cad_h($sc['error'] ?? 'Not found');
            exit;
        }
        $inline = isset($_GET['inline']) && (string)$_GET['inline'] === '1';
        cad_send_sc($sc['path'], $sc['name'], !$inline);
        exit;
    }
    if ($kind === 'design') {
        $file = cad_under(CAD_DESIGNS, $rel);
        if ($file === null || !is_file($file) || !preg_match('/\.(json|sc)$/i', $file)) {
            http_response_code(404);
            echo 'Not found';
            exit;
        }
        cad_send_file($file, basename($file), true);
        exit;
    }
    if ($kind === 'export') {
        $file = cad_under(CAD_EXPORTS, $rel);
        if ($file === null || !is_file($file) || !cad_export_name_ok(basename($file))) {
            http_response_code(404);
            echo 'Not found';
            exit;
        }
        cad_send_file($file, basename($file), true);
        exit;
    }
    http_response_code(404);
    echo 'Not found';
    exit;
}

if ($path === '/api/projects') {
    header('Content-Type: application/json');
    echo json_encode(['projects' => cad_projects()], JSON_UNESCAPED_SLASHES);
    exit;
}

if (preg_match('#^/api/project/([a-z0-9][a-z0-9_-]{0,62})$#', $path, $m)) {
    header('Content-Type: application/json');
    echo json_encode(['project' => $m[1], 'files' => cad_design_files($m[1]), 'log' => cad_log($m[1], 40)], JSON_UNESCAPED_SLASHES);
    exit;
}

http_response_code(404);
cad_layout('Not found', '<h1>Not found</h1><p><a href="' . cad_h(cad_url('/')) . '">Back to projects</a></p>', $user);
exit;

function cad_log_table(array $log): string {
    if (!$log) {
        return '<p class="muted">No commits yet.</p>';
    }
    $html = '<table><thead><tr><th>Commit</th><th>Author</th><th>Date</th><th>Message</th></tr></thead><tbody>';
    foreach ($log as $row) {
        $html .= '<tr><td><code>' . cad_h($row['hash']) . '</code></td><td>' . cad_h($row['author']) . '</td><td>' . cad_h($row['date']) . '</td><td>' . cad_h($row['message']) . '</td></tr>';
    }
    $html .= '</tbody></table>';
    return $html;
}

function cad_list_exports(string $slug): array {
    $dir = CAD_EXPORTS . '/' . $slug;
    if (!is_dir($dir)) {
        return [];
    }
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) {
            continue;
        }
        $rel = substr($f->getPathname(), strlen($dir) + 1);
        if (cad_export_name_ok(basename($rel))) {
            $out[] = $rel;
        }
    }
    sort($out);
    return $out;
}
