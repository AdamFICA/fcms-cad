<?php
declare(strict_types=1);

require_once __DIR__ . '/config/bootstrap.php';
require_once __DIR__ . '/config/shipping_brackets.php';
require_once __DIR__ . '/config/bit_holders.php';
require_once __DIR__ . '/config/bins.php';
require_once __DIR__ . '/config/gridfinity_bases.php';
require_once __DIR__ . '/config/tool_holders.php';
require_once __DIR__ . '/config/drill_index.php';
require_once __DIR__ . '/config/loto_placard.php';
require_once __DIR__ . '/config/gridfinity_plate.php';
require_once __DIR__ . '/config/tool_outline.php';
require_once __DIR__ . '/config/delete_project.php';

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

function cad_layout(string $title, string $body, ?array $user, string $current = '', ?string $editorHref = null): void {
    $nav = [
        '/' => 'Projects',
        '/new' => 'New design',
    ];
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . cad_h($title) . ' · CAD Repo</title>';
    echo '<link rel="stylesheet" href="' . cad_h(cad_url('/css/cad.css')) . '">';
    echo '</head><body>';
    echo '<header class="top"><div class="top-inner">';
    echo '<a class="brand" href="' . cad_h(cad_url('/')) . '">CAD <span>Repo</span></a>';
    echo '<nav>';
    if ($user) {
        foreach ($nav as $href => $label) {
            $cls = ($current === $href) ? ' class="current"' : '';
            echo '<a' . $cls . ' href="' . cad_h(cad_url($href)) . '">' . cad_h($label) . '</a>';
        }
        $genCurrent = in_array($current, ['/brackets', '/bit-holder', '/bin', '/tool-holder', '/tool-outline', '/gridfinity-base', '/drill-index', '/loto-placard', '/gridfinity-plate'], true);
        echo '<details class="nav-menu"><summary' . ($genCurrent ? ' class="current"' : '') . '>Generators</summary><div class="nav-menu-list">';
        echo '<a' . ($current === '/brackets' ? ' class="current"' : '') . ' href="' . cad_h(cad_url('/brackets')) . '">Shipping Brackets Generator</a>';
        echo '<a' . ($current === '/bit-holder' ? ' class="current"' : '') . ' href="' . cad_h(cad_url('/bit-holder')) . '">Bit Holder</a>';
        echo '<a' . ($current === '/bin' ? ' class="current"' : '') . ' href="' . cad_h(cad_url('/bin')) . '">Gridfinity Bin Generator</a>';
        echo '<a' . ($current === '/gridfinity-base' ? ' class="current"' : '') . ' href="' . cad_h(cad_url('/gridfinity-base')) . '">Gridfinity Base Creator</a>';
        echo '<a' . ($current === '/tool-holder' ? ' class="current"' : '') . ' href="' . cad_h(cad_url('/tool-holder')) . '">Tool Holder Generator</a>';
        echo '<a' . ($current === '/drill-index' ? ' class="current"' : '') . ' href="' . cad_h(cad_url('/drill-index')) . '">Drill Bit Index Generator</a>';
        echo '<a' . ($current === '/loto-placard' ? ' class="current"' : '') . ' href="' . cad_h(cad_url('/loto-placard')) . '">LOTO Placard Generator</a>';
        echo '<a' . ($current === '/gridfinity-plate' ? ' class="current"' : '') . ' href="' . cad_h(cad_url('/gridfinity-plate')) . '">Gridfinity Baseplate Generator</a>';
        echo '<a' . ($current === '/tool-outline' ? ' class="current"' : '') . ' href="' . cad_h(cad_url('/tool-outline')) . '">Tool Outline Generator</a>';
        echo '</div></details>';
        // Only project pages pass an editor link (the project's assembly or primary design).
        if ($editorHref !== null && $editorHref !== '') {
            echo '<a class="btn secondary" href="' . cad_h($editorHref) . '" target="_blank" rel="noopener" title="Open this project in the SolidCraft Web Editor">Open in Web Editor</a>';
        }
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
    echo '<footer class="ver">' . cad_footer_version() . cad_sc_footer_status() . '</footer>';
    echo cad_time_js();
    echo '</body></html>';
}

/**
 * The design a project's "Open in Web Editor" nav button loads, from cad_design_files($slug).
 * Priority: a file whose name contains "assembly" (preferring .sc over .json), then one whose
 * name contains "base" or "master" (preferring .sc), then the first design file.
 * Returns null when the project has no .sc/.json design files.
 *
 * @return array{rel:string, name:string, size:int, mtime:int}|null
 */
function cad_project_editor_file(string $slug): ?array {
    return cad_pick_editor_file(cad_design_files($slug));
}

/**
 * Pick the design an "Open in Web Editor" button loads from a list of design files
 * (cad_design_files shape). Also used for the design sources of a past revision.
 *
 * @param list<array{rel:string, name:string, size:int, mtime:int}> $files
 * @return array{rel:string, name:string, size:int, mtime:int}|null
 */
function cad_pick_editor_file(array $files): ?array {
    if (!$files) {
        return null;
    }
    $preferSc = static function (array $cands): ?array {
        foreach ($cands as $f) {
            if (str_ends_with(strtolower($f['name']), '.sc')) {
                return $f;
            }
        }
        return $cands[0] ?? null;
    };
    $assembly = array_values(array_filter($files, fn($f) => stripos($f['name'], 'assembly') !== false));
    if ($assembly) {
        return $preferSc($assembly);
    }
    $base = array_values(array_filter($files, fn($f) => stripos($f['name'], 'base') !== false || stripos($f['name'], 'master') !== false));
    if ($base) {
        return $preferSc($base);
    }
    return $files[0];
}

/** Web Editor URL that opens the given project design (same ?open= form as the per-file links). */
function cad_editor_open_url(string $slug, array $file): string {
    $baseName = pathinfo($file['name'], PATHINFO_FILENAME);
    $scPath = cad_url('/sc/' . rawurlencode($slug) . '/' . rawurlencode($baseName) . '.sc');
    return cad_url('/editor/?open=' . rawurlencode($scPath));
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
    cad_guard_editor_open();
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
    $body = '<h1>CAD Repo</h1><p class="muted">Sign in from the FCMS dashboard, or use the local CAD login.</p>';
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
header('Cache-Control: private, no-store');
cad_guard_project_request($path, $method);

// ---- projects ----
if ($path === '/' || $path === '/projects') {
    $projects = cad_visible_projects($user);
    $visibilityFilter = isset($_GET['visibility']) && in_array($_GET['visibility'], ['public', 'private'], true) ? $_GET['visibility'] : '';
    $tagFilter = isset($_GET['tag']) && is_string($_GET['tag']) ? cad_tag_slug($_GET['tag']) : '';
    $q = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
    $cards = [];
    $allTags = [];
    foreach ($projects as $slug) {
        $meta = cad_project_meta($slug);
        foreach ($meta['tags'] as $t) {
            $allTags[$t] = ($allTags[$t] ?? 0) + 1;
        }
        if ($visibilityFilter !== '' && cad_project_visibility($slug) !== $visibilityFilter) {
            continue;
        }
        if ($tagFilter !== '' && !in_array($tagFilter, $meta['tags'], true)) {
            continue;
        }
        if ($q !== '') {
            $hay = strtolower(implode(' ', [$slug, $meta['title'], $meta['part_number'], implode(' ', $meta['tags']), $meta['description'], $meta['material'], $meta['printer'], cad_project_created_by($slug, $meta)['name']]));
            if (!str_contains($hay, strtolower($q))) {
                continue;
            }
        }
        $cards[] = ['slug' => $slug, 'meta' => $meta, 'created_by' => cad_project_created_by($slug, $meta)['name']];
    }
    ksort($allTags);
    $body = '<h1>Projects</h1>';
    $body .= '<p class="note">Desktop first: open a project and click <strong>Download .sc</strong> to edit in SolidCraft Desktop, save, then upload the file here to commit it. Or open a project and use <strong>Open in Web Editor</strong> to load its design in the browser.</p>';
    $body .= '<p><a class="btn" href="' . cad_h(cad_url('/new')) . '">New design</a></p>';

    $body .= '<form class="filters" method="get" action="' . cad_h(cad_url('/')) . '">';
    $body .= '<input type="search" name="q" value="' . cad_h($q) . '" placeholder="Search title, part number, tags, description, creator" aria-label="Search projects">';
    if ($tagFilter !== '') {
        $body .= '<input type="hidden" name="tag" value="' . cad_h($tagFilter) . '">';
    }
    $body .= '<select name="visibility" aria-label="Filter by visibility"><option value="">All visibility</option>';
    foreach (['public' => 'Public', 'private' => 'Private'] as $vk => $vl) {
        $body .= '<option value="' . $vk . '"' . ($visibilityFilter === $vk ? ' selected' : '') . '>' . $vl . '</option>';
    }
    $body .= '</select>';
    $body .= '<button type="submit">Search</button>';
    if ($q !== '' || $tagFilter !== '' || $visibilityFilter !== '') {
        $body .= ' <a class="quiet" href="' . cad_h(cad_url('/')) . '">Clear filters</a>';
    }
    $body .= '</form>';
    if ($allTags) {
        $body .= '<div class="tagbar"><span class="muted">Tags:</span> ';
        $qs = $q !== '' ? '&q=' . rawurlencode($q) : '';
        $body .= '<a class="tag' . ($tagFilter === '' ? ' active' : '') . '" href="' . cad_h(cad_url('/' . ($q !== '' ? '?q=' . rawurlencode($q) : ''))) . '">All</a> ';
        foreach ($allTags as $t => $cnt) {
            $body .= '<a class="tag' . ($tagFilter === $t ? ' active' : '') . '" href="' . cad_h(cad_url('/?tag=' . rawurlencode($t) . $qs)) . '">' . cad_h($t) . ' <span class="count">' . $cnt . '</span></a> ';
        }
        $body .= '</div>';
    }

    if (!$projects) {
        $body .= '<p>No projects yet.</p>';
    } elseif (!$cards) {
        $body .= '<p>No projects match this filter.</p>';
    } else {
        $body .= '<ul class="cards project-cards">';
        foreach ($cards as $c) {
            $slug = $c['slug'];
            $meta = $c['meta'];
            $href = cad_url('/project/' . rawurlencode($slug));
            $n = count(cad_design_files($slug));
            $np = count(cad_print_files($slug));
            $photos = cad_project_photos($slug, $meta);
            $body .= '<li class="project-card">';
            if ($photos) {
                $body .= '<a class="thumb" href="' . cad_h($href) . '"><img src="' . cad_h(cad_url('/photo/' . rawurlencode($slug) . '/' . rawurlencode($photos[0]['file']))) . '" alt="' . cad_h($photos[0]['caption'] !== '' ? $photos[0]['caption'] : cad_project_title($slug, $meta)) . '" loading="lazy"></a>';
            }
            $body .= '<div class="project-card-body">';
            $body .= '<div class="project-card-head"><a href="' . cad_h($href) . '"><strong>' . cad_h(cad_project_title($slug, $meta)) . '</strong></a>';
            if ($meta['part_number'] !== '') {
                $body .= ' <span class="badge part">' . cad_h($meta['part_number']) . '</span>';
            }
            $body .= ' <span class="badge status ' . cad_h(cad_status_class($meta['status'])) . '">' . cad_h($meta['status']) . '</span> ' . cad_visibility_badge($slug) . '</div>';
            if (cad_project_title($slug, $meta) !== $slug) {
                $body .= '<div class="muted slug">' . cad_h($slug) . '</div>';
            }
            if ($c['created_by'] !== '') {
                $body .= '<div class="muted byline">by ' . cad_h($c['created_by']) . '</div>';
            }
            $desc = trim($meta['description']);
            if ($desc !== '') {
                if (mb_strlen($desc) > 180) {
                    $desc = rtrim(mb_substr($desc, 0, 177)) . '...';
                }
                $body .= '<p class="snippet">' . cad_h($desc) . '</p>';
            }
            if ($meta['tags']) {
                $body .= '<div class="tags">';
                foreach ($meta['tags'] as $t) {
                    $body .= '<a class="tag' . ($tagFilter === $t ? ' active' : '') . '" href="' . cad_h(cad_url('/?tag=' . rawurlencode($t))) . '">' . cad_h($t) . '</a> ';
                }
                $body .= '</div>';
            }
            $listTimes = cad_project_commit_times()[$slug] ?? null;
            if (!empty($listTimes['updated'])) {
                $body .= '<div class="muted small project-updated">Last commit: ' . cad_time($listTimes['updated']) . '</div>';
            }
            $body .= '<div class="muted counts">' . $n . ' design' . ($n === 1 ? '' : 's') . ' · ' . $np . ' .3mf print file' . ($np === 1 ? '' : 's') . ' · ' . count($photos) . ' photo' . (count($photos) === 1 ? '' : 's') . '</div>';
            $body .= '</div></li>';
        }
        $body .= '</ul>';
    }
    $log = cad_log('', 12);
    $body .= '<h2>Recent commits</h2>' . cad_log_table($log, true);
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
            $newVisibility = cad_requested_visibility($_POST);
            if (!str_ends_with(strtolower($name), '.json')) {
                $name .= '.json';
            }
            if (!cad_slug_ok($slug)) {
                $error = 'Project name must be lowercase letters, numbers, dash or underscore.';
            } elseif (!cad_file_ok($name) || !str_ends_with(strtolower($name), '.json') || strtolower($name) === 'project.json') {
                $error = 'File name must be a simple .json name other than project.json.';
            } elseif ($newVisibility === null) {
                $error = 'Visibility must be public or private.';
            } else {
                $dir = CAD_DESIGNS . '/' . $slug;
                $isNewProject = !is_dir($dir);
                $created = $isNewProject && mkdir($dir, 0775, true);
                if ($isNewProject && !$created && !is_dir($dir)) {
                    $error = 'Could not create the project folder.';
                } elseif ($isNewProject && !$created) {
                    cad_access_not_found();
                } elseif ($isNewProject && !cad_initialize_project_access($slug, $user, $newVisibility)) {
                    cad_rmdir_tree($dir);
                    $error = 'Could not write the project info.';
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
                        if ($isNewProject) {
                            cad_project_stamp_creator($slug, $user);
                            cad_stamp_solidcraft_version($slug);
                        }
                        if ($isNewProject) {
                            $c = cad_git_commit_paths([$slug . '/' . $name, $slug . '/project.json'], $message, $user);
                        } else {
                            $c = cad_git_commit($slug . '/' . $name, $message, $user);
                        }
                        if ($c['code'] !== 0) {
                            cad_flash('Design saved, but Git commit failed: ' . trim($c['stderr'] . ' ' . $c['stdout']), 'err');
                        } else {
                            cad_flash('Created ' . $slug . '/' . $name . ' and committed it.');
                        }
                        if ($isNewProject) {
                            cad_revision_auto_initial($slug, $user);
                        }
                        $thumbJob = cad_thumb_after_design_saved($slug, $user);
                        cad_redirect($thumbJob !== null ? '/generator-job?id=' . $thumbJob : '/project/' . rawurlencode($slug));
                    }
                }
            }
        }
    }
    $opts = '';
    foreach (cad_visible_projects($user) as $slug) {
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
    $body .= cad_visibility_select((string)(is_string($_POST['visibility'] ?? null) ? $_POST['visibility'] : CAD_DEFAULT_VISIBILITY));
    $body .= '<p class="small muted">Adding a design to an existing project keeps that project\'s visibility.</p>';
    $body .= '<button type="submit">Create and commit</button></form>';
    $body .= '<form class="card visibility-upload" method="post" action="' . cad_h(cad_url('/upload')) . '" enctype="multipart/form-data">';
    $body .= '<h2>Upload a design as a new project</h2>';
    $body .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
    $body .= '<input type="hidden" name="create_only" value="1">';
    $body .= '<label>Project <input name="project" required pattern="[a-z0-9][a-z0-9_-]{0,62}"></label>';
    $body .= '<label>File (.json or .sc) <input type="file" name="design" accept=".json,.sc" required></label>';
    $body .= cad_visibility_select(CAD_DEFAULT_VISIBILITY);
    $body .= '<div><button type="submit">Upload and create</button></div></form>';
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
    $meta = cad_project_meta($slug);
    $title = cad_project_title($slug, $meta);
    $csrf = cad_h(cad_csrf());
    $files = cad_design_files($slug);
    $body = '<p><a href="' . cad_h(cad_url('/')) . '">Projects</a></p>';
    $body .= '<h1>' . cad_h($title) . '</h1>';
    if ($title !== $slug) {
        $body .= '<p class="muted slug">Project folder: ' . cad_h($slug) . '</p>';
    }
    $createdBy = cad_project_created_by($slug, $meta);
    $createdAt = cad_project_created_at($meta);
    $commitTimes = cad_project_commit_times()[$slug] ?? null;
    $createdTimeHtml = cad_created_time($createdAt, $commitTimes);
    if ($createdBy['name'] !== '' || $createdAt !== '') {
        $bits = [];
        if ($createdBy['name'] !== '') {
            $bits[] = 'Created by ' . cad_h($createdBy['name']);
        }
        if ($createdAt !== '') {
            $bits[] = $createdTimeHtml;
        }
        $body .= '<p class="muted created-by">' . implode(' · ', $bits) . '</p>';
    }

    $reopenUrl = cad_print_generator_url($slug, $meta);
    if ($reopenUrl !== null) {
        $body .= '<p class="project-actions"><a class="btn" href="' . cad_h($reopenUrl) . '">Open in Generator</a></p>';
    }

    $body .= cad_visibility_panel($slug);

    // ---- SolidCraft version record and "Update files" ----
    $body .= cad_sc_version_panel($slug, $user);

    // ---- Project Info ----
    $body .= '<section class="panel" id="project-info"><div class="panel-head"><h2>Project Info</h2>';
    if ($meta['part_number'] !== '') {
        $body .= '<span class="badge part">' . cad_h($meta['part_number']) . '</span>';
    }
    $body .= '<span class="badge status ' . cad_h(cad_status_class($meta['status'])) . '">' . cad_h($meta['status']) . '</span></div>';
    $rows = [
        'Part number' => $meta['part_number'],
        'Printer' => $meta['printer'],
        'Material' => $meta['material'],
    ];
    $body .= '<dl class="info">';
    if ($createdBy['name'] !== '') {
        $body .= '<dt>Created by</dt><dd>' . cad_h($createdBy['name']);
        if ($createdBy['source'] === 'git') {
            $body .= ' <span class="muted small-note">(from Git history)</span>';
        }
        $body .= '</dd>';
    }
    if ($createdAt !== '') {
        $body .= '<dt>Created</dt><dd>' . $createdTimeHtml . '</dd>';
    }
    foreach (['updated_at' => 'Updated', 'modified_at' => 'Modified'] as $timeKey => $timeLabel) {
        if (isset($meta[$timeKey]) && is_scalar($meta[$timeKey]) && (string)$meta[$timeKey] !== '') {
            $body .= '<dt>' . $timeLabel . '</dt><dd>' . cad_time($meta[$timeKey]) . '</dd>';
        }
    }
    if (!empty($commitTimes['updated'])) {
        $body .= '<dt>Last commit</dt><dd>' . cad_time($commitTimes['updated']) . '</dd>';
    }
    foreach ($rows as $k => $v) {
        if (trim($v) !== '') {
            $body .= '<dt>' . cad_h($k) . '</dt><dd>' . cad_h($v) . '</dd>';
        }
    }
    if (trim($meta['description']) !== '') {
        $body .= '<dt>Description</dt><dd>' . cad_nl($meta['description']) . '</dd>';
    }
    if ($meta['tags']) {
        $body .= '<dt>Tags</dt><dd class="tags">';
        foreach ($meta['tags'] as $t) {
            $body .= '<a class="tag" href="' . cad_h(cad_url('/?tag=' . rawurlencode($t))) . '">' . cad_h($t) . '</a> ';
        }
        $body .= '</dd>';
    }
    if (trim($meta['notes']) !== '') {
        $body .= '<dt>Notes</dt><dd>' . cad_nl($meta['notes']) . '</dd>';
    }
    $body .= '</dl>';
    $open = isset($_GET['edit']) ? ' open' : '';
    $body .= '<details class="edit-meta"' . $open . '><summary>Edit Project Info</summary>';
    $body .= '<form class="card wide" method="post" action="' . cad_h(cad_url('/project/' . rawurlencode($slug) . '/meta')) . '">';
    $body .= '<input type="hidden" name="csrf" value="' . $csrf . '">';
    $body .= '<label>Title <input name="title" maxlength="160" value="' . cad_h($meta['title']) . '" placeholder="' . cad_h($slug) . '"></label>';
    $body .= '<div class="grid2"><label>Part number <input name="part_number" maxlength="80" value="' . cad_h($meta['part_number']) . '"></label>';
    $body .= '<label>Status <select name="status">';
    $statuses = CAD_PROJECT_STATUSES;
    if (!in_array($meta['status'], $statuses, true)) {
        $statuses[] = $meta['status'];
    }
    foreach ($statuses as $st) {
        $body .= '<option value="' . cad_h($st) . '"' . ($st === $meta['status'] ? ' selected' : '') . '>' . cad_h($st) . '</option>';
    }
    $body .= '</select></label>';
    $body .= '<label>Printer <input name="printer" maxlength="80" value="' . cad_h($meta['printer']) . '"></label>';
    $body .= '<label>Material <input name="material" maxlength="80" value="' . cad_h($meta['material']) . '"></label></div>';
    $body .= '<label>Description <textarea name="description" rows="4" maxlength="4000">' . cad_h($meta['description']) . '</textarea></label>';
    $body .= '<label>Tags <input name="tags" maxlength="600" value="' . cad_h(implode(', ', $meta['tags'])) . '" placeholder="comma separated, e.g. milwaukee, packout, gridfinity"></label>';
    $body .= '<label>Notes <textarea name="notes" rows="4" maxlength="4000" placeholder="Print and fit notes">' . cad_h($meta['notes']) . '</textarea></label>';
    if (cad_can_manage_visibility($slug, $user)) {
        $body .= '<label>Created by <input name="created_by" maxlength="120" value="' . cad_h($createdBy['name']) . '" placeholder="Who created this project"></label>';
        $body .= cad_visibility_select(cad_project_visibility($slug), true);
    }
    $body .= '<div><button type="submit">Save Project Info</button></div></form></details>';
    $bom = cad_project_bom($meta);
    if (!$bom) {
        $body .= '<p class="bom-add-line"><button type="button" class="quiet-btn small" data-open-bom>+ Add Hardware BOM</button> <span class="muted small">List screws, nuts, inserts or other purchased hardware with supplier links.</span></p>';
    }
    $body .= '</section>';

    // ---- Revisions ----
    $body .= cad_revisions_panel($slug);

    // ---- Bill of Materials (Hardware) ---- only when the project lists hardware
    if ($bom) {
        $body .= cad_bom_section($slug, $bom);
    }

    // ---- Bill of Materials ---- from bom.json (or BOM.md) in the project folder
    $bomFile = cad_project_bom_file($slug);
    if ($bomFile !== null) {
        $body .= cad_bom_file_section($bomFile);
    }

    // ---- Photos ----
    $photos = cad_project_photos($slug, $meta);
    $body .= '<section class="panel" id="photos"><h2>Photos</h2>';
    if (!$photos) {
        $body .= '<p class="muted">No photos yet. Add pictures of the print or the installed part.</p>';
    } else {
        $body .= '<div class="gallery">';
        foreach ($photos as $p) {
            $src = cad_url('/photo/' . rawurlencode($slug) . '/' . rawurlencode($p['file']));
            $body .= '<figure class="photo"><a href="' . cad_h($src) . '" target="_blank" rel="noopener"><img src="' . cad_h($src) . '" alt="' . cad_h($p['caption'] !== '' ? $p['caption'] : $p['file']) . '" loading="lazy"></a>';
            $body .= '<figcaption>' . ($p['caption'] !== '' ? cad_h($p['caption']) : '<span class="muted">' . cad_h($p['file']) . '</span>') . '</figcaption>';
            $body .= '<form method="post" action="' . cad_h(cad_url('/photo/delete')) . '" onsubmit="return confirm(\'Delete this photo?\');">';
            $body .= '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="project" value="' . cad_h($slug) . '"><input type="hidden" name="file" value="' . cad_h($p['file']) . '">';
            $body .= '<button class="danger small" type="submit">Delete</button></form></figure>';
        }
        $body .= '</div>';
    }
    if (cad_can_manage_visibility($slug, $user) && cad_thumb_source($slug) !== null) {
        $thumbSrc = cad_thumb_source($slug);
        $thumbGen = cad_thumb_generated($slug, $meta);
        $thumbHand = cad_thumb_handmade($slug, $meta);
        $body .= '<form class="thumb-generate" method="post" action="' . cad_h(cad_url('/project/' . rawurlencode($slug) . '/thumbnail')) . '">';
        $body .= '<input type="hidden" name="csrf" value="' . $csrf . '">';
        if ($thumbHand && !$thumbGen) {
            $body .= '<label class="small">This project already has pictures. <select name="placement">';
            $body .= '<option value="additional" selected>Add the render as an additional picture</option>';
            $body .= '<option value="main">Make the render the main picture (keeps the others)</option>';
            $body .= '</select></label> ';
        } elseif ($thumbHand && $thumbGen && ($photos[0]['file'] ?? '') !== $thumbGen[0]) {
            $body .= '<label class="small"><input type="checkbox" name="placement" value="main"> Make the thumbnail the main picture</label> ';
        }
        $label = $thumbGen ? 'Regenerate thumbnail' : 'Generate thumbnail';
        $body .= '<button type="submit" class="secondary">' . $label . '</button>';
        $body .= ' <span class="muted small">Renders an isometric picture of ' . cad_h($thumbSrc['label']) . '.</span></form>';
    }
    $body .= '<details class="edit-meta"><summary>Upload a photo</summary>';
    $body .= '<form class="card wide" method="post" action="' . cad_h(cad_url('/photo/upload')) . '" enctype="multipart/form-data">';
    $body .= '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="project" value="' . cad_h($slug) . '">';
    $body .= '<label>Photo (.jpg, .png or .webp, up to 15 MB) <input type="file" name="photo" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" required></label>';
    $body .= '<label>Caption <input name="caption" maxlength="300"></label>';
    $body .= '<div><button type="submit">Upload photo</button></div></form></details></section>';

    // ---- 1. CAD Sources ----
    $body .= '<section class="panel" id="cad-sources"><h2>CAD Sources <span class="muted">(.sc / .json)</span></h2>';
    $body .= '<p class="note">Desktop first: click <strong>Download .sc</strong> to edit in SolidCraft Desktop, save, then upload the file here to commit it. Or open <strong>Web Editor</strong> on that row to load the same design in the browser. Each design has one row. If only a source .json has been saved, Download .sc builds the SolidCraft file from it. <strong>Download source (.json)</strong> downloads the original source, when there is one.</p>';
    if (!$files) {
        $body .= '<p>No design files in this project.</p>';
    } else {
        $body .= '<table><thead><tr><th>File</th><th>Size</th><th>Modified</th><th></th></tr></thead><tbody>';
        foreach (cad_group_design_files($files) as $group) {
            $scFile = $group['sc'];
            $jsonFile = $group['json'];
            $f = $scFile ?? $jsonFile;
            $rel = $slug . '/' . $f['rel'];
            $qq = rawurlencode($rel);
            $baseName = pathinfo($f['name'], PATHINFO_FILENAME);
            $scPath = cad_url('/sc/' . rawurlencode($slug) . '/' . rawurlencode($baseName) . '.sc');
            $editorOpen = cad_url('/editor/?open=' . rawurlencode($scPath));
            $canSc = $scFile !== null;
            if (!$canSc && $jsonFile !== null) {
                $jsonText = @file_get_contents(CAD_DESIGNS . '/' . $slug . '/' . $jsonFile['rel']);
                $canSc = cad_json_can_build_sc(is_string($jsonText) ? $jsonText : null);
            }
            $note = '';
            if ($scFile === null) {
                $note = $canSc ? ' <span class="muted small">(source only; downloading .sc builds it)</span>' : ' <span class="muted small">(source only; no .sc file can be built from it)</span>';
            }
            $body .= '<tr><td>' . cad_h($f['rel']) . $note . '</td><td>' . cad_h(cad_human_size((int)$f['size'])) . '</td><td>' . cad_time((int)$f['mtime']) . '</td><td class="actions">';
            if ($canSc) {
                $body .= '<a class="btn" href="' . cad_h(cad_url('/download?kind=sc&path=' . $qq)) . '">Download .sc</a>';
                $body .= '<a class="btn secondary" href="' . cad_h($editorOpen) . '" target="_blank" rel="noopener">Web Editor</a>';
                $body .= '<form class="inline" method="post" action="' . cad_h(cad_url('/build')) . '">';
                $body .= '<input type="hidden" name="csrf" value="' . $csrf . '">';
                $body .= '<input type="hidden" name="path" value="' . cad_h($rel) . '">';
                $body .= '<button class="secondary" type="submit">Build &amp; Export</button></form>';
            }
            if ($jsonFile !== null) {
                $jq = rawurlencode($slug . '/' . $jsonFile['rel']);
                $body .= ' <a class="quiet small" href="' . cad_h(cad_url('/download?kind=design&path=' . $jq)) . '">Download source (.json)</a>';
            }
            $body .= '</td></tr>';
        }
        $body .= '</tbody></table>';
    }
    $body .= '<h3>Upload CAD design</h3>';
    $body .= '<form class="card" method="post" action="' . cad_h(cad_url('/upload')) . '" enctype="multipart/form-data">';
    $body .= '<input type="hidden" name="csrf" value="' . $csrf . '">';
    $body .= '<input type="hidden" name="project" value="' . cad_h($slug) . '">';
    $body .= '<label>File (.json or .sc) <input type="file" name="design" accept=".json,.sc" required></label>';
    $body .= '<label>Commit message <input name="message" placeholder="Update from SolidCraft"></label>';
    $body .= '<button type="submit">Upload and commit</button></form></section>';

    // ---- 2. Bambu Studio Print Files ----
    $prints = cad_print_files($slug);
    $body .= '<section class="panel" id="print-files"><h2>Bambu Studio Print Files <span class="muted">(.3mf)</span></h2>';
    if (!$prints) {
        $body .= '<p class="muted">No .3mf print files yet. Generate a multi-plate project below or upload one saved from Bambu Studio.</p>';
    } else {
        $body .= '<table><thead><tr><th>File</th><th>Size</th><th>Modified</th><th></th></tr></thead><tbody>';
        foreach ($prints as $pf) {
            $rel = $slug . '/print-files/' . $pf['name'];
            $printInfo = cad_print_info(CAD_DESIGNS . '/' . $rel);
            $printFallback = cad_nozzle_project($slug);
            $body .= '<tr><td>' . cad_h($pf['name']) . cad_print_info_html($printInfo) . '</td><td>' . cad_h(cad_human_size((int)$pf['size'])) . '</td><td>' . cad_time((int)$pf['mtime']) . '</td><td class="actions">';
            $body .= '<a class="btn" href="' . cad_h(cad_url('/download?kind=print&path=' . rawurlencode($rel))) . '">Download .3mf</a>';
            $body .= cad_nozzle_selector(['kind' => 'print', 'path' => $rel], 'nozzle-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $pf['name']), cad_nozzle_file_selection($printInfo, $printFallback));
            $body .= '<form class="inline" method="post" action="' . cad_h(cad_url('/print-file/delete')) . '" onsubmit="return confirm(\'Delete this .3mf file?\');">';
            $body .= '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="project" value="' . cad_h($slug) . '"><input type="hidden" name="file" value="' . cad_h($pf['name']) . '">';
            $body .= '<button class="danger" type="submit">Delete</button></form></td></tr>';
        }
        $body .= '</tbody></table>';
    }
    $body .= '<div class="print-toolbar">';
    if ($files) {
        $body .= '<button type="button" id="open-3mf-dialog">Generate .3MF</button>';
        if ($reopenUrl !== null) {
            $body .= ' <a class="btn secondary" href="' . cad_h($reopenUrl) . '">Open in Generator</a>';
        }
    } else {
        $body .= '<button type="button" disabled title="Add a CAD design first">Generate .3MF</button> <span class="muted">Add a CAD design first.</span>';
    }
    $body .= '</div>';
    $body .= '<div class="grid-forms">';
    $body .= '<div><h3>Generate with presets</h3>';
    $body .= '<p class="muted">Pick the designs for each plate, choose a Bambu Studio preset (X2D 0.6 mm, 0.8 mm or 0.4 mm; ASA or PETG), adjust slicer settings if needed, then save the .3mf to this project or download it for a one-off test slice. Missing or outdated STL exports are rebuilt automatically.</p>';
    $body .= '</div><div><h3>Upload .3mf</h3>';
    $body .= '<form class="card wide" method="post" action="' . cad_h(cad_url('/print-file/upload')) . '" enctype="multipart/form-data">';
    $body .= '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="project" value="' . cad_h($slug) . '">';
    $body .= '<label>Bambu Studio project (.3mf) <input type="file" name="print_file" accept=".3mf" required></label>';
    $body .= '<label>Commit message <input name="message" placeholder="Add Bambu Studio project"></label>';
    $body .= '<div><button type="submit">Upload and commit</button></div></form></div></div></section>';

    // ---- 3. Generated Exports ----
    $exports = cad_list_exports($slug);
    $body .= '<section class="panel" id="exports"><h2>Generated Exports <span class="muted">(.step, .stl, .sc, .measure.json, .pdf)</span></h2>';
    if (!$exports) {
        $body .= '<p class="muted">No exports yet. Use Build &amp; Export on a design.</p>';
    } else {
        $body .= '<ul class="files">';
        foreach ($exports as $ex) {
            $full = CAD_EXPORTS . '/' . $slug . '/' . $ex;
            $sz = is_file($full) ? ' <span class="muted">' . cad_h(cad_human_size((int)filesize($full))) . ' · ' . cad_time((int)filemtime($full)) . '</span>' : '';
            $body .= '<li><a href="' . cad_h(cad_url('/download?kind=export&path=' . rawurlencode($slug . '/' . $ex))) . '">' . cad_h($ex) . '</a>' . $sz . '</li>';
        }
        $body .= '</ul>';
    }
    $body .= '</section>';

    if ($files) {
        $body .= cad_3mf_dialog($slug, $files, $prints, cad_csrf());
    }
    $body .= cad_bom_dialog($slug, $bom, cad_csrf());
    $body .= '<h2>History</h2>' . cad_log_table(cad_log($slug, 300), false, true);
    $body .= cad_delete_project_panel($slug);
    $editorFile = cad_project_editor_file($slug);
    $editorHref = $editorFile !== null ? cad_editor_open_url($slug, $editorFile) : null;
    cad_layout($title, $body, $user, '/', $editorHref);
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
    $newVisibility = cad_requested_visibility($_POST);
    if ($newVisibility === null) {
        http_response_code(400);
        cad_layout('Invalid visibility', '<h1>Visibility must be public or private.</h1>', $user);
        exit;
    }
    $uploadName = isset($_FILES['design']['name']) && is_string($_FILES['design']['name']) ? basename($_FILES['design']['name']) : '';
    if (strtolower($uploadName) === 'project.json') {
        http_response_code(400);
        cad_layout('Upload rejected', '<h1>project.json is managed through Edit Project Info.</h1><p><a href="' . cad_h(cad_url('/project/' . rawurlencode($slug))) . '">Back to project</a></p>', $user);
        exit;
    }
    $dir = CAD_DESIGNS . '/' . $slug;
    $isNewProject = !is_dir($dir);
    if (!$isNewProject && ($_POST['create_only'] ?? '') === '1') {
        http_response_code(409);
        cad_layout('Project name unavailable', '<h1>That project name is not available.</h1><p><a href="' . cad_h(cad_url('/new')) . '">Back to new design</a></p>', $user);
        exit;
    }
    if ($isNewProject && !mkdir($dir, 0775, true)) {
        if (is_dir($dir)) {
            cad_access_not_found();
        }
        cad_flash('Could not create the project folder.', 'err');
        cad_redirect('/');
    }
    if ($isNewProject && !cad_initialize_project_access($slug, $user, $newVisibility)) {
        cad_rmdir_tree($dir);
        cad_flash('Could not write the project info.', 'err');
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
    if ($isNewProject) {
        cad_project_stamp_creator($slug, $user);
        cad_stamp_solidcraft_version($slug);
    }
    if ($isNewProject) {
        $c = cad_git_commit_paths([$slug . '/' . $orig, $slug . '/project.json'], $message, $user);
    } else {
        $c = cad_git_commit($slug . '/' . $orig, $message, $user);
    }
    if ($c['code'] !== 0 && !str_contains($c['stdout'] . $c['stderr'], 'nothing to commit')) {
        cad_flash('Saved, but Git commit failed: ' . trim($c['stderr'] . ' ' . $c['stdout']), 'err');
    } else {
        cad_flash('Uploaded and committed ' . $slug . '/' . $orig . '.');
    }
    if ($isNewProject) {
        cad_revision_auto_initial($slug, $user);
    }
    $thumbJob = cad_thumb_after_design_saved($slug, $user);
    cad_redirect($thumbJob !== null ? '/generator-job?id=' . $thumbJob : '/project/' . rawurlencode($slug));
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

    cad_session_release();
    // Single pass: solidcraft-cli run writes STEP, STL, SC and body measurements together.
    $run = cad_proc([CAD_CLI, 'run', $src, '--out', $step, '--out', $stl, '--save', $sc, '--json-out', $meas], $outDir, CAD_BUILD_TIMEOUT);
    $eval = null;
    if ($run['code'] === 0 && !cad_sc_run_measurement_ok($meas)) {
        @unlink($meas);
        $eval = cad_proc([CAD_CLI, 'eval', $src, '--json-out', $meas], $outDir, CAD_BUILD_TIMEOUT);
    }
    cad_session_resume();
    if ($run['code'] !== 0) {
        if ($run['timed_out']) {
            cad_flash('Build failed for ' . $rel . ': exporting STEP, STL and SC timed out after ' . CAD_BUILD_TIMEOUT . ' s.', 'err');
        } else {
            $detail = trim($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']);
            cad_flash('Build failed for ' . $rel . ' while exporting STEP, STL and SC: ' . $detail, 'err');
        }
    } elseif ($eval !== null && $eval['code'] !== 0) {
        if ($eval['timed_out']) {
            cad_flash('Exported ' . $rel . ', but measuring the model timed out after ' . CAD_BUILD_TIMEOUT . ' s.', 'err');
        } else {
            $detail = trim($eval['stderr'] !== '' ? $eval['stderr'] : $eval['stdout']);
            cad_flash('Exported ' . $rel . ', but measurement failed: ' . $detail, 'err');
        }
    } else {
        cad_flash('Built ' . $rel . '. STEP, STL, SC and measurements are ready to download.');
        if (cad_stamp_solidcraft_version($slug)) {
            cad_git_commit_paths([$slug . '/project.json'], 'Record SolidCraft ' . cad_solidcraft_version() . ' build of ' . $rel, $user);
        }
    }
    cad_redirect('/project/' . rawurlencode($slug));
}


// Inline .sc of one design as it was saved at a revision (git snapshot), for the web editor ?open= path.
if (preg_match('#^/sc/([a-z0-9][a-z0-9_-]{0,62})/revision/([A-Za-z]{1,12})/([A-Za-z0-9][A-Za-z0-9._-]{0,120})\.sc$#', $path, $m)) {
    cad_revision_send_sc($m[1], $m[2], $m[3]);
}

// Inline .sc for the web editor ?open= path. Same-origin, signed-in only.
if (preg_match('#^/sc/([a-z0-9][a-z0-9_-]{0,62})/([A-Za-z0-9][A-Za-z0-9._-]{0,120})\.sc$#', $path, $m)) {
    $rel = cad_find_design_by_base($m[1], $m[2]);
    if ($rel === null) {
        if (is_dir(CAD_DESIGNS . '/' . $m[1]) && cad_can_view_project($m[1]) && ($nd = cad_non_design_by_base($m[1], $m[2])) !== null) {
            cad_not_a_design($nd);
        }
        http_response_code(404);
        echo 'Not found';
        exit;
    }
    cad_session_release();
    $sc = cad_resolve_sc($rel);
    if (!$sc['ok']) {
        http_response_code(500);
        echo cad_h($sc['error'] ?? 'Could not prepare the design.');
        exit;
    }
    cad_send_sc($sc['path'], $sc['name'], false);
    exit;
}

// ---- project metadata ----
if (preg_match('#^/project/([a-z0-9][a-z0-9_-]{0,62})/meta$#', $path, $m) && $method === 'POST') {
    $slug = $m[1];
    $back = '/project/' . rawurlencode($slug);
    if (!cad_csrf_ok()) {
        cad_flash('The form expired. Try again.', 'err');
        cad_redirect($back);
    }
    $dir = cad_under(CAD_DESIGNS, $slug);
    if ($dir === null || !is_dir($dir)) {
        cad_flash('Project not found.', 'err');
        cad_redirect('/');
    }
    $meta = cad_project_meta($slug);
    $manageVisibility = cad_can_manage_visibility($slug, $user);
    $visibility = cad_project_visibility($slug);
    $visibilityChanged = false;
    if (array_key_exists('visibility', $_POST)) {
        $wantVisibility = $_POST['visibility'];
        $originalVisibility = $_POST['visibility_original'] ?? null;
        if ($originalVisibility === null || $wantVisibility !== $originalVisibility) {
            if ($wantVisibility !== $visibility) {
                if ($wantVisibility !== 'public' && $wantVisibility !== 'private') {
                    http_response_code(400);
                    cad_layout('Invalid visibility', '<h1>Visibility must be public or private.</h1>', $user);
                    exit;
                }
                if (!$manageVisibility) {
                    http_response_code(403);
                    cad_layout('Not allowed', '<h1>Only the project owner or an admin can change visibility.</h1>', $user);
                    exit;
                }
                $meta['visibility'] = $wantVisibility;
                $visibilityChanged = true;
            }
        }
    }
    $field = fn(string $k, int $max) => mb_substr(trim(str_replace("\r\n", "\n", (string)(is_string($_POST[$k] ?? null) ? $_POST[$k] : ''))), 0, $max);
    $meta['title'] = $field('title', 160);
    $meta['part_number'] = $field('part_number', 80);
    $status = $field('status', 40);
    $meta['status'] = in_array($status, CAD_PROJECT_STATUSES, true) ? $status : 'Draft';
    $meta['printer'] = $field('printer', 80);
    $meta['material'] = $field('material', 80);
    $meta['description'] = $field('description', 4000);
    $meta['tags'] = cad_parse_tags($field('tags', 600));
    $meta['notes'] = $field('notes', 4000);
    if (!$manageVisibility && isset($_POST['created_by']) && is_string($_POST['created_by'])) {
        $submittedCreator = $field('created_by', 120);
        $storedCreator = is_scalar($meta['created_by'] ?? '') ? trim((string)($meta['created_by'] ?? '')) : '';
        if ($submittedCreator !== '' && $submittedCreator !== $storedCreator && $submittedCreator !== cad_project_created_by($slug, $meta)['name']) {
            http_response_code(403);
            cad_layout('Not allowed', '<h1>Only the project owner or an admin can change the creator.</h1>', $user);
            exit;
        }
    }
    if ($manageVisibility && isset($_POST['created_by']) && is_string($_POST['created_by'])) {
        $createdBy = $field('created_by', 120);
        $savedBy = $meta['created_by'] ?? '';
        $savedBy = is_scalar($savedBy) ? trim((string)$savedBy) : '';
        if ($createdBy !== '') {
            // Store the entered name. Leaving the pre-filled Git fallback unchanged
            // records that fallback explicitly; an empty box keeps what was saved.
            $meta['created_by'] = $createdBy;
        } elseif ($savedBy !== '') {
            $meta['created_by'] = $savedBy;
        } else {
            unset($meta['created_by']);
        }
    }
    $previousCreator = cad_access_meta($slug)['created_by'] ?? '';
    $previousCreator = is_scalar($previousCreator) ? trim((string)$previousCreator) : '';
    $currentCreator = is_scalar($meta['created_by'] ?? '') ? trim((string)($meta['created_by'] ?? '')) : '';
    if ($manageVisibility && cad_is_admin($user) && $currentCreator !== $previousCreator) {
        // An admin who reassigns the creator gives ownership to that account.
        unset($meta['owner']);
    } elseif ($manageVisibility && $currentCreator === '') {
        unset($meta['owner']);
    }
    if (!cad_project_meta_write($slug, $meta)) {
        cad_flash('Could not save project.json.', 'err');
        cad_redirect($back);
    }
    $commitMessage = 'Update project info for ' . $slug;
    if ($visibilityChanged) {
        $commitMessage .= ' (make ' . $meta['visibility'] . ')';
    }
    [$msg, $kind] = cad_commit_note(cad_git_commit_paths([$slug . '/project.json'], $commitMessage, $user), 'Saved project info for ' . $slug . '.');
    cad_flash($msg, $kind);
    cad_redirect($back);
}

// ---- project visibility ----
if (preg_match('#^/project/([a-z0-9][a-z0-9_-]{0,62})/thumbnail$#', $path, $m)) {
    $slug = $m[1];
    $back = '/project/' . rawurlencode($slug);
    if ($method !== 'POST') {
        cad_redirect($back);
    }
    // The central guard already hides private projects from anyone who cannot view them.
    if (!is_dir(CAD_DESIGNS . '/' . $slug)) {
        cad_access_not_found();
    }
    if (!cad_can_manage_visibility($slug, $user)) {
        http_response_code(403);
        cad_layout('Not allowed', '<h1>Not allowed</h1><p>Only the project owner or an admin can generate its thumbnail.</p><p><a href="' . cad_h(cad_url($back)) . '">Back to project</a></p>', $user);
        exit;
    }
    if (!cad_csrf_ok()) {
        cad_flash('The form expired. Try again.', 'err');
        cad_redirect($back . '#photos');
    }
    if (cad_thumb_source($slug) === null) {
        cad_flash('No design, STL or .3mf file to render.', 'err');
        cad_redirect($back . '#photos');
    }
    $placement = (string)($_POST['placement'] ?? 'additional');
    if (!in_array($placement, ['additional', 'main'], true)) {
        $placement = 'additional';
    }
    if (!cad_thumb_handmade($slug) && !cad_thumb_generated($slug)) {
        $placement = 'main';
    }
    cad_session_release();
    $start = cad_job_start('thumbnail', $user, ['project' => $slug, 'mode' => $placement, 'action' => 'thumbnail']);
    if (!$start['ok']) {
        cad_flash((string)$start['error'], 'err');
        cad_redirect($back . '#photos');
    }
    if (!empty($start['attached'])) {
        cad_flash('Another build is already running for you. Wait for it to finish, then generate the thumbnail.', 'err');
        cad_redirect($back . '#photos');
    }
    cad_redirect('/generator-job?id=' . $start['id']);
}

if (preg_match('#^/project/([a-z0-9][a-z0-9_-]{0,62})/delete\z#', $path, $m)) {
    $slug = $m[1];
    $back = '/project/' . rawurlencode($slug);
    if ($method !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        echo 'Method not allowed';
        exit;
    }
    if (!cad_csrf_ok()) {
        http_response_code(403);
        cad_layout('Not allowed', '<h1>The form expired. Try again.</h1><p><a href="' . cad_h(cad_url($back)) . '">Back to project</a></p>', $user);
        exit;
    }
    if (!cad_can_manage_visibility($slug, $user)) {
        http_response_code(403);
        cad_layout('Not allowed', '<h1>Only the project owner or an admin can delete this project.</h1><p><a href="' . cad_h(cad_url($back)) . '">Back to project</a></p>', $user);
        exit;
    }
    $confirm = $_POST['confirm_slug'] ?? '';
    if (!is_string($confirm) || trim($confirm) !== $slug) {
        http_response_code(400);
        cad_layout('Confirmation required', '<h1>The project was not deleted.</h1><p>Type <code>' . cad_h($slug) . '</code> to confirm deletion.</p><p><a href="' . cad_h(cad_url($back)) . '#danger-zone">Back to project</a></p>', $user);
        exit;
    }
    $deleted = cad_delete_project($slug, $user);
    if (!$deleted[0]) {
        cad_flash($deleted[1], 'err');
        cad_redirect($back);
    }
    cad_flash($deleted[1], ($deleted[2] ?? true) ? 'ok' : 'err');
    cad_redirect('/');
}

if (preg_match('#^/project/([a-z0-9][a-z0-9_-]{0,62})/visibility$#', $path, $m)) {
    $slug = $m[1];
    $back = '/project/' . rawurlencode($slug);
    if ($method !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        echo 'Method not allowed';
        exit;
    }
    if (!cad_csrf_ok()) {
        http_response_code(403);
        cad_layout('Not allowed', '<h1>The form expired. Try again.</h1>', $user);
        exit;
    }
    if (!cad_can_manage_visibility($slug, $user)) {
        http_response_code(403);
        cad_layout('Not allowed', '<h1>Only the project owner or an admin can change visibility.</h1>', $user);
        exit;
    }
    $want = $_POST['visibility'] ?? '';
    if ($want !== 'public' && $want !== 'private') {
        http_response_code(400);
        cad_layout('Invalid visibility', '<h1>Visibility must be public or private.</h1>', $user);
        exit;
    }
    $doc = cad_access_meta($slug);
    if ($doc === null) {
        cad_flash('Could not read project.json. Visibility was not changed.', 'err');
        cad_redirect($back);
    }
    if (($doc['visibility'] ?? null) !== $want) {
        $doc['visibility'] = $want;
        if (!cad_project_meta_write($slug, $doc)) {
            cad_flash('Could not save project.json.', 'err');
            cad_redirect($back);
        }
    }
    $c = cad_git_commit_paths([$slug . '/project.json'], 'Make ' . $slug . ' ' . $want, $user);
    $text = $want === 'private' ? 'Project is now private. Only the owner and admins can open it.' : 'Project is now public. Anyone signed in can open it.';
    [$msg, $kind] = cad_commit_note($c, $text);
    cad_flash($msg, $kind);
    cad_redirect($back);
}

// ---- hardware bill of materials ----
if (preg_match('#^/project/([a-z0-9][a-z0-9_-]{0,62})/bom$#', $path, $m) && $method === 'POST') {
    $slug = $m[1];
    $back = '/project/' . rawurlencode($slug);
    if (!cad_csrf_ok()) {
        cad_flash('The form expired. Try again.', 'err');
        cad_redirect($back);
    }
    $dir = cad_under(CAD_DESIGNS, $slug);
    if ($dir === null || !is_dir($dir)) {
        cad_flash('Project not found.', 'err');
        cad_redirect('/');
    }
    $previous = cad_project_bom(cad_project_meta($slug));
    [$rows, $errors] = cad_bom_from_post($_POST, $previous);
    if ($errors) {
        cad_flash('BOM not saved. ' . implode(' ', array_slice($errors, 0, 5)), 'err');
        cad_redirect($back);
    }
    if (!cad_project_bom_write($slug, $rows)) {
        cad_flash('Could not save project.json.', 'err');
        cad_redirect($back);
    }
    $n = count($rows);
    $ok = $n === 0
        ? 'Cleared the hardware BOM for ' . $slug . '.'
        : 'Saved the hardware BOM for ' . $slug . ' (' . $n . ' item' . ($n === 1 ? '' : 's') . ').';
    [$msg, $kind] = cad_commit_note(cad_git_commit_paths([$slug . '/project.json'], 'Update hardware BOM for ' . $slug, $user), $ok);
    cad_flash($msg, $kind);
    cad_redirect($back . ($n ? '#bom' : ''));
}

// ---- photos ----
if (preg_match('#^/photo/([a-z0-9][a-z0-9_-]{0,62})/([^/]+)$#', $path, $m)) {
    $slug = $m[1];
    $name = $m[2];
    if (!cad_photo_name_ok($name)) {
        http_response_code(404);
        echo 'Not found';
        exit;
    }
    $file = cad_under(CAD_DESIGNS, $slug . '/photos/' . $name);
    $photoDir = realpath(CAD_DESIGNS . '/' . $slug . '/photos');
    if ($file === null || !is_file($file) || $photoDir === false || dirname($file) !== $photoDir) {
        http_response_code(404);
        echo 'Not found';
        exit;
    }
    $info = @getimagesize($file);
    $mime = is_array($info) ? (string)($info['mime'] ?? '') : '';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(404);
        echo 'Not found';
        exit;
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($file));
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="' . str_replace(['"', '\\'], '', $name) . '"');
    header('Cache-Control: private, no-cache, must-revalidate');
    if ($method !== 'HEAD') {
        readfile($file);
    }
    exit;
}

if ($path === '/photo/upload' && $method === 'POST') {
    $slug = strtolower(trim((string)($_POST['project'] ?? '')));
    $back = cad_slug_ok($slug) ? '/project/' . rawurlencode($slug) : '/';
    if (!cad_csrf_ok()) {
        cad_flash('The form expired. Try again.', 'err');
        cad_redirect($back);
    }
    $dir = cad_slug_ok($slug) ? cad_under(CAD_DESIGNS, $slug) : null;
    if ($dir === null || !is_dir($dir)) {
        cad_flash('Project not found.', 'err');
        cad_redirect('/');
    }
    $up = $_FILES['photo'] ?? null;
    if (!is_array($up)) {
        cad_flash('Upload failed.', 'err');
        cad_redirect($back);
    }
    $err = (int)($up['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || (int)($up['size'] ?? 0) > 15 * 1024 * 1024) {
        cad_flash('Photos must be 15 MB or smaller.', 'err');
        cad_redirect($back);
    }
    if ($err !== UPLOAD_ERR_OK) {
        cad_flash('Upload failed.', 'err');
        cad_redirect($back);
    }
    $tmp = (string)($up['tmp_name'] ?? '');
    if (!is_uploaded_file($tmp) || filesize($tmp) > 15 * 1024 * 1024) {
        cad_flash('Photos must be 15 MB or smaller.', 'err');
        cad_redirect($back);
    }
    $orig = basename(str_replace('\\', '/', (string)($up['name'] ?? '')));
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    $info = @getimagesize($tmp);
    $mime = is_array($info) ? (string)($info['mime'] ?? '') : '';
    $magic = (string)file_get_contents($tmp, false, null, 0, 12);
    $magicOk = match ($mime) {
        'image/jpeg' => str_starts_with($magic, "\xFF\xD8\xFF"),
        'image/png' => str_starts_with($magic, "\x89PNG\r\n\x1a\n"),
        'image/webp' => str_starts_with($magic, 'RIFF') && substr($magic, 8, 4) === 'WEBP',
        default => false,
    };
    $extOk = match ($mime) {
        'image/jpeg' => in_array($ext, ['jpg', 'jpeg'], true),
        'image/png' => $ext === 'png',
        'image/webp' => $ext === 'webp',
        default => false,
    };
    if (!$magicOk || !$extOk) {
        cad_flash('Only real .jpg, .png or .webp images are accepted.', 'err');
        cad_redirect($back);
    }
    $stem = pathinfo($orig, PATHINFO_FILENAME);
    $stem = preg_replace('/[^A-Za-z0-9._-]+/', '-', $stem) ?? '';
    $stem = trim($stem, '.-_');
    if ($stem === '') {
        $stem = 'photo';
    }
    $stem = substr($stem, 0, 100);
    $photosDir = $dir . '/photos';
    if (!is_dir($photosDir) && !mkdir($photosDir, 0775, true) && !is_dir($photosDir)) {
        cad_flash('Could not create the photos folder.', 'err');
        cad_redirect($back);
    }
    $name = $stem . '.' . $ext;
    $i = 2;
    while (file_exists($photosDir . '/' . $name)) {
        $name = $stem . '-' . $i . '.' . $ext;
        $i++;
    }
    if (!cad_photo_name_ok($name) || !move_uploaded_file($tmp, $photosDir . '/' . $name)) {
        cad_flash('Could not save the photo.', 'err');
        cad_redirect($back);
    }
    @chmod($photosDir . '/' . $name, 0664);
    $caption = mb_substr(trim((string)(is_string($_POST['caption'] ?? null) ? $_POST['caption'] : '')), 0, 300);
    $meta = cad_project_meta($slug);
    $meta['photos'] = array_values(array_filter($meta['photos'], fn($p) => $p['file'] !== $name));
    $meta['photos'][] = ['file' => $name, 'caption' => $caption];
    cad_project_meta_write($slug, $meta);
    [$msg, $kind] = cad_commit_note(cad_git_commit_paths([$slug . '/photos/' . $name, $slug . '/project.json'], 'Add photo ' . $name . ' to ' . $slug, $user), 'Uploaded photo ' . $name . '.');
    cad_flash($msg, $kind);
    cad_redirect($back . '#photos');
}

if ($path === '/photo/delete' && $method === 'POST') {
    $slug = strtolower(trim((string)($_POST['project'] ?? '')));
    $back = cad_slug_ok($slug) ? '/project/' . rawurlencode($slug) : '/';
    if (!cad_csrf_ok()) {
        cad_flash('The form expired. Try again.', 'err');
        cad_redirect($back);
    }
    $name = (string)($_POST['file'] ?? '');
    $file = (cad_slug_ok($slug) && cad_photo_name_ok($name)) ? cad_under(CAD_DESIGNS, $slug . '/photos/' . $name) : null;
    if ($file === null || !is_file($file)) {
        cad_flash('Photo not found.', 'err');
        cad_redirect($back);
    }
    if (!@unlink($file)) {
        cad_flash('Could not delete the photo.', 'err');
        cad_redirect($back);
    }
    $meta = cad_project_meta($slug);
    $meta['photos'] = array_values(array_filter($meta['photos'], fn($p) => $p['file'] !== $name));
    cad_project_meta_write($slug, $meta);
    [$msg, $kind] = cad_commit_note(cad_git_commit_paths([$slug . '/photos/' . $name, $slug . '/project.json'], 'Delete photo ' . $name . ' from ' . $slug, $user), 'Deleted photo ' . $name . '.');
    cad_flash($msg, $kind);
    cad_redirect($back . '#photos');
}

// ---- Bambu Studio print files (.3mf) ----
if ($path === '/print-file/upload' && $method === 'POST') {
    $slug = strtolower(trim((string)($_POST['project'] ?? '')));
    $back = cad_slug_ok($slug) ? '/project/' . rawurlencode($slug) : '/';
    if (!cad_csrf_ok()) {
        cad_flash('The form expired. Try again.', 'err');
        cad_redirect($back);
    }
    $dir = cad_slug_ok($slug) ? cad_under(CAD_DESIGNS, $slug) : null;
    if ($dir === null || !is_dir($dir)) {
        cad_flash('Project not found.', 'err');
        cad_redirect('/');
    }
    $up = $_FILES['print_file'] ?? null;
    if (!is_array($up) || (int)($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($up['tmp_name'] ?? ''))) {
        cad_flash('Upload failed.', 'err');
        cad_redirect($back);
    }
    $orig = basename(str_replace('\\', '/', (string)($up['name'] ?? '')));
    $orig = preg_replace('/[^A-Za-z0-9._-]+/', '-', $orig) ?? '';
    if (!cad_3mf_name_ok($orig)) {
        cad_flash('Only simple .3mf file names are accepted.', 'err');
        cad_redirect($back);
    }
    $tmp = (string)$up['tmp_name'];
    if ((string)file_get_contents($tmp, false, null, 0, 2) !== 'PK') {
        cad_flash('That file is not a .3mf archive.', 'err');
        cad_redirect($back);
    }
    try {
        $entries = cad_zip_read($tmp);
        if (!isset($entries['3D/3dmodel.model'])) {
            throw new RuntimeException('no 3D model');
        }
    } catch (Throwable $e) {
        cad_flash('That .3mf file is not a valid 3MF package.', 'err');
        cad_redirect($back);
    }
    $pdir = $dir . '/print-files';
    if (!is_dir($pdir) && !mkdir($pdir, 0775, true) && !is_dir($pdir)) {
        cad_flash('Could not create the print-files folder.', 'err');
        cad_redirect($back);
    }
    if (!move_uploaded_file($tmp, $pdir . '/' . $orig)) {
        cad_flash('Could not save the upload.', 'err');
        cad_redirect($back);
    }
    @chmod($pdir . '/' . $orig, 0664);
    $message = trim((string)($_POST['message'] ?? ''));
    if ($message === '') {
        $message = 'Upload print file ' . $slug . '/print-files/' . $orig;
    }
    [$msg, $kind] = cad_commit_note(cad_git_commit_paths([$slug . '/print-files/' . $orig], $message, $user), 'Uploaded and committed ' . $orig . '.');
    cad_flash($msg, $kind);
    cad_redirect($back . '#print-files');
}

if ($path === '/print-file/delete' && $method === 'POST') {
    $slug = strtolower(trim((string)($_POST['project'] ?? '')));
    $back = cad_slug_ok($slug) ? '/project/' . rawurlencode($slug) : '/';
    if (!cad_csrf_ok()) {
        cad_flash('The form expired. Try again.', 'err');
        cad_redirect($back);
    }
    $name = (string)($_POST['file'] ?? '');
    $file = (cad_slug_ok($slug) && cad_3mf_name_ok($name)) ? cad_under(CAD_DESIGNS, $slug . '/print-files/' . $name) : null;
    if ($file === null || !is_file($file)) {
        cad_flash('Print file not found.', 'err');
        cad_redirect($back);
    }
    if (!@unlink($file)) {
        cad_flash('Could not delete the print file.', 'err');
        cad_redirect($back);
    }
    [$msg, $kind] = cad_commit_note(cad_git_commit_paths([$slug . '/print-files/' . $name], 'Delete print file ' . $name . ' from ' . $slug, $user), 'Deleted ' . $name . '.');
    cad_flash($msg, $kind);
    cad_redirect($back . '#print-files');
}

if ($path === '/print-file/generate' && $method === 'POST') {
    $slug = strtolower(trim((string)($_POST['project'] ?? '')));
    $back = cad_slug_ok($slug) ? '/project/' . rawurlencode($slug) : '/';
    $wantsJson = (string)($_POST['ajax'] ?? '') === '1';
    $fail = function (string $msg, int $code = 400) use ($wantsJson, $back): void {
        cad_session_resume();
        if ($wantsJson) {
            cad_json_response(['ok' => false, 'error' => $msg], $code);
        }
        cad_flash($msg, 'err');
        cad_redirect($back . '#print-files');
    };
    if (!cad_csrf_ok()) {
        $fail('The form expired. Reload the page and try again.', 403);
    }
    $dir = cad_slug_ok($slug) ? cad_under(CAD_DESIGNS, $slug) : null;
    if ($dir === null || !is_dir($dir)) {
        if ($wantsJson) {
            cad_json_response(['ok' => false, 'error' => 'Project not found.'], 404);
        }
        cad_flash('Project not found.', 'err');
        cad_redirect('/');
    }
    $mode = (string)($_POST['mode'] ?? 'save');
    if (!in_array($mode, ['save', 'download'], true)) {
        $fail('Unknown action. Use Save to Project or Download Only.');
    }

    // Designs: keep the project listing order so plates follow the table order.
    $known = [];
    foreach (cad_design_files($slug) as $f) {
        $known[$f['rel']] = true;
    }
    $picked = $_POST['designs'] ?? [];
    // Plate labels arrive as parallel arrays (plate_for[] = design rel, plate_label[] = label),
    // because PHP rewrites dots in POST field names to underscores.
    $labels = [];
    $labelFor = $_POST['plate_for'] ?? [];
    $labelText = $_POST['plate_label'] ?? [];
    if (is_array($labelFor) && is_array($labelText)) {
        foreach (array_values($labelFor) as $i => $relKey) {
            $vals = array_values($labelText);
            if (is_string($relKey) && isset($vals[$i]) && is_string($vals[$i])) {
                $labels[$relKey] = $vals[$i];
            }
        }
    }
    $designs = [];
    if (is_array($picked)) {
        foreach (array_keys($known) as $rel) {
            if (!in_array($rel, $picked, true)) {
                continue;
            }
            $d = ['rel' => $slug . '/' . $rel];
            if (isset($labels[$rel])) {
                $label = cad_3mf_clean_label($labels[$rel]);
                if ($label !== '') {
                    $d['name'] = $label;
                }
            }
            $designs[] = $d;
        }
    }
    if (!$designs) {
        $fail('Select at least one design to put on a plate.');
    }
    if (count($designs) > 36) {
        $fail('Bambu Studio supports at most 36 plates.');
    }

    // Preset and overrides.
    $presetId = is_string($_POST['preset'] ?? null) ? (string)$_POST['preset'] : '';
    $overrides = [];
    $posted = $_POST['overrides'] ?? [];
    if (is_array($posted)) {
        foreach ($posted as $k => $v) {
            $overrides[(string)$k] = $v;
        }
    }
    // Also accept flat fields (layer_height=...) for scripted callers.
    foreach (array_keys(cad_3mf_setting_specs()) as $k) {
        if (!array_key_exists($k, $overrides) && isset($_POST[$k]) && is_string($_POST[$k])) {
            $overrides[$k] = $_POST[$k];
        }
    }
    $dialogInput = $_POST;
    if (!array_key_exists('nozzle', $dialogInput)) {
        $dialogInput['nozzle'] = cad_nozzle_project($slug);
    }
    [$presetId, $overrides] = cad_print_nozzle_dialog($dialogInput, $presetId, $overrides);
    $brimOverride = cad_3mf_dialog_brim_override($_POST);
    $resolved = cad_3mf_resolve_settings($presetId, $overrides);
    if (!$resolved['ok']) {
        $fail($resolved['error']);
    }

    $output = is_string($_POST['output'] ?? null) ? (string)$_POST['output'] : '';
    $output = cad_3mf_sanitize_output($output, $slug);
    if (!cad_3mf_name_ok($output)) {
        $fail('Output name must be a simple .3mf file name (letters, numbers, dot, dash, underscore).');
    }

    @set_time_limit(0);
    $tmpDownload = null;
    if ($mode === 'download') {
        $tmpDownload = tempnam(sys_get_temp_dir(), 'cad3mf-dl-');
        if ($tmpDownload === false) {
            $fail('Could not create a temporary file.', 500);
        }
        $dest = $tmpDownload;
    } else {
        $dest = $dir . '/print-files/' . $output;
    }
    cad_session_release();
    $res = cad_build_multiplate_3mf($slug, $designs, $dest, ['preset' => $resolved['preset'], 'overrides' => $overrides] + ($brimOverride === true ? ['brim' => true] : []));
    if (!$res['ok']) {
        if ($tmpDownload !== null) {
            @unlink($tmpDownload);
        }
        $fail('Could not generate the .3mf: ' . ($res['error'] ?? 'unknown error'), 500);
    }
    $n = count($res['parts']);
    $plates = $n . ' plate' . ($n === 1 ? '' : 's');

    if ($mode === 'download') {
        $output = cad_nozzle_apply_generated($dest, $output, true);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . (string)filesize($dest));
        header('Content-Disposition: attachment; filename="' . $output . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        header('X-Cad-Preset: ' . $resolved['preset']);
        readfile($dest);
        @unlink($dest);
        exit;
    }

    // Save to project. Commit unless the dialog's "Commit to Git" box was unticked.
    $commit = true;
    if (array_key_exists('commit_present', $_POST)) {
        $commit = (string)($_POST['commit'] ?? '') === '1';
    }
    $ok = 'Generated ' . $output . ' with ' . $plates . ' using ' . $resolved['label'] . '.';
    if (!empty($resolved['overridden'])) {
        $ok .= ' Custom: ' . implode(', ', $resolved['overridden']) . '.';
    }
    if (!empty($res['warnings'])) {
        $ok .= ' Note: ' . implode(' ', $res['warnings']);
    }
    $kind = 'ok';
    $committed = false;
    cad_stamp_solidcraft_version($slug);
    if ($commit) {
        $msgText = 'Generate multi-plate ' . $output . ' (' . $plates . ', ' . $resolved['preset'] . ')';
        [$ok, $kind] = cad_commit_note(cad_git_commit_paths([$slug . '/print-files/' . $output, $slug . '/project.json'], $msgText, $user), $ok);
        $committed = $kind === 'ok';
    } else {
        $ok .= ' Not committed to Git.';
    }
    $download = cad_url('/download?kind=print&path=' . rawurlencode($slug . '/print-files/' . $output));
    cad_session_resume();
    if ($wantsJson) {
        if ($kind === 'ok') {
            cad_flash($ok, 'ok');
        }
        cad_json_response([
            'ok' => $kind === 'ok',
            'message' => $ok,
            'file' => $output,
            'plates' => $n,
            'preset' => $resolved['preset'],
            'settings' => $resolved['settings'],
            'committed' => $committed,
            'download' => $download,
            'warnings' => $res['warnings'] ?? [],
        ], $kind === 'ok' ? 200 : 500);
    }
    cad_flash($ok, $kind);
    cad_redirect($back . '#print-files');
}


if (preg_match('#^/project/([a-z0-9][a-z0-9_-]{0,62})/update-files$#', $path, $m) && $method === 'POST') {
    cad_sc_update_post($user, $m[1]);
    exit;
}
if (preg_match('#^/project/([a-z0-9][a-z0-9_-]{0,62})/update-files/status$#', $path, $m) && $method === 'GET') {
    cad_sc_update_status($user, $m[1]);
    exit;
}

if (preg_match('#^/project/([a-z0-9][a-z0-9_-]{0,62})/revision/([A-Za-z]{1,12})$#', $path, $m) && $method === 'GET') {
    cad_revision_page($user, $m[1], $m[2]);
}

if (preg_match('#^/project/([a-z0-9][a-z0-9_-]{0,62})/revisions/compare$#', $path, $m) && $method === 'GET') {
    cad_revision_compare_page($user, $m[1]);
}

if (preg_match('#^/project/([a-z0-9][a-z0-9_-]{0,62})/revisions/(new|edit)$#', $path, $m) && $method === 'POST') {
    cad_revision_post($user, $m[1], $m[2]);
}

if ($path === '/download') {
    $kind = (string)($_GET['kind'] ?? '');
    if ($kind === 'revision') {
        cad_revision_download();
    }
    $rel = (string)($_GET['path'] ?? '');
    if ($kind === 'sc') {
        cad_session_release();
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
    if ($kind === 'print') {
        $parts = explode('/', str_replace('\\', '/', $rel));
        $file = cad_under(CAD_DESIGNS, $rel);
        if (count($parts) !== 3 || $parts[1] !== 'print-files' || !cad_slug_ok($parts[0]) || !cad_3mf_name_ok($parts[2]) || $file === null || !is_file($file)) {
            http_response_code(404);
            echo 'Not found';
            exit;
        }
        cad_nozzle_send($file, basename($file), cad_nozzle_request($_GET['nozzle'] ?? null));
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

if ($path === '/generator-job/status' && $method === 'GET') {
    cad_job_status_endpoint($user);
    exit;
}

if ($path === '/generator-job/preview' && $method === 'GET') {
    cad_job_preview_endpoint($user);
    exit;
}

if ($path === '/generator-job/download' && $method === 'GET') {
    cad_job_download_endpoint($user);
    exit;
}

if ($path === '/generator-job' && $method === 'GET') {
    cad_job_page($user);
    exit;
}

if (in_array($path, cad_print_generator_routes(), true) && isset($_GET['from_project'])) {
    cad_print_restore_project($path, $user);
}

if ($path === '/brackets') {
    cad_bracket_page($user);
    exit;
}

if ($path === '/bit-holder') {
    cad_bit_page($user);
    exit;
}

if ($path === '/bin') {
    cad_bin_page($user);
    exit;
}

if ($path === '/gridfinity-base') {
    cad_gbase_page($user);
    exit;
}

if ($path === '/loto-placard') {
    cad_loto_page($user);
    exit;
}

if ($path === '/drill-index') {
    cad_di_page($user);
    exit;
}

if ($path === '/gridfinity-plate') {
    cad_gp_page($user);
    exit;
}

if ($path === '/tool-holder') {
    cad_th_page($user);
    exit;
}

if ($path === '/tool-outline') {
    cad_to_page($user);
    exit;
}

if ($path === '/api/projects') {
    header('Content-Type: application/json');
    echo json_encode(['projects' => cad_visible_projects($user)], JSON_UNESCAPED_SLASHES);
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

function cad_log_table(array $log, bool $linkProjects = false, bool $anchorRows = false): string {
    if (!$log) {
        return '<p class="muted">No commits yet.</p>';
    }
    $html = '<table class="commit-table' . ($linkProjects ? ' recent-commits' : '') . '"><thead><tr><th>Commit</th><th>Author</th><th>Date</th><th>Message</th>';
    if ($linkProjects) {
        $html .= '<th>Project</th>';
    }
    $html .= '</tr></thead><tbody>';
    $titles = [];
    foreach ($log as $row) {
        $hash = (string)$row['hash'];
        $hashHtml = '<code>' . cad_h($hash) . '</code>';
        $msgHtml = cad_h($row['message']);
        $projectsHtml = '';
        if ($linkProjects) {
            $projects = [];
            foreach ((array)($row['projects'] ?? []) as $slug) {
                $slug = (string)$slug;
                // Re-check on disk so a folder removed between listing and render never becomes a dead link.
                if (cad_slug_ok($slug) && is_dir(CAD_DESIGNS . '/' . $slug)) {
                    $projects[] = $slug;
                }
            }
            if ($projects && preg_match('/^[0-9a-f]{4,64}$/', $hash)) {
                $primary = cad_url('/project/' . rawurlencode($projects[0]) . '#commit-' . $hash);
                $hashHtml = '<a class="commit-link" href="' . cad_h($primary) . '">' . $hashHtml . '</a>';
                $msgHtml = '<a class="commit-link" href="' . cad_h($primary) . '">' . $msgHtml . '</a>';
            }
            foreach ($projects as $slug) {
                if (!isset($titles[$slug])) {
                    $titles[$slug] = cad_project_title($slug, cad_project_meta($slug));
                }
                $href = cad_url('/project/' . rawurlencode($slug) . '#commit-' . $hash);
                $projectsHtml .= '<a class="link-pill commit-project" href="' . cad_h($href) . '" title="' . cad_h($slug) . '">' . cad_h($titles[$slug]) . '</a> ';
            }
            if ($projectsHtml === '') {
                $projectsHtml = '<span class="muted">&mdash;</span>';
            }
        }
        $idAttr = '';
        if ($anchorRows && preg_match('/^[0-9a-f]{4,64}$/', $hash)) {
            $idAttr = ' id="commit-' . cad_h($hash) . '"';
        }
        $html .= '<tr' . $idAttr . '><td>' . $hashHtml . '</td><td>' . cad_h(cad_repo_display_name($row['author'])) . '</td><td>' . cad_time($row['date']) . '</td><td>' . $msgHtml . '</td>';
        if ($linkProjects) {
            $html .= '<td class="commit-projects">' . $projectsHtml . '</td>';
        }
        $html .= '</tr>';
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

function cad_json_response(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/** Trim a custom plate label and drop control characters. */
function cad_3mf_clean_label(string $label): string {
    $label = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $label) ?? '';
    $label = trim(preg_replace('/\s+/u', ' ', $label) ?? '');
    return function_exists('mb_substr') ? mb_substr($label, 0, 80) : substr($label, 0, 80);
}

/** Sanitise an output name to [A-Za-z0-9._-]+.3mf. */
function cad_3mf_sanitize_output(string $output, string $slug): string {
    $output = trim(basename(str_replace('\\', '/', trim($output))));
    if ($output === '') {
        $output = $slug . '-x2d-asa.3mf';
    }
    $output = preg_replace('/\.3mf$/i', '', $output) ?? '';
    $output = preg_replace('/[^A-Za-z0-9._-]+/', '-', $output) ?? '';
    $output = ltrim($output, '.-_');
    if ($output === '') {
        $output = $slug . '-x2d-asa';
    }
    $output = substr($output, 0, 116);
    return $output . '.3mf';
}

/**
 * "Generate .3MF" modal: model/plate picker, preset selector, slicer overrides,
 * output name, and Save to Project / Download Only actions.
 * Works as a plain form without JavaScript (Save posts and redirects); the inline
 * script adds preset population, modified highlighting, busy state and blob downloads.
 */
function cad_3mf_dialog(string $slug, array $files, array $prints, string $csrf): string {
    $presets = cad_3mf_presets_for_ui();
    $noBrimFiles = cad_3mf_no_brim_files($slug);
    $default = null;
    $dialogNozzle = cad_nozzle_project($slug);
    $dialogDiameter = cad_nozzle_setups()[$dialogNozzle]['diameter'];
    $dialogDefaultPreset = match ($dialogDiameter) {
        '0.8' => 'x2d-08-asa-fast',
        '0.4' => 'x2d-04-asa-detail',
        default => 'x2d-06-asa-fast',
    };
    foreach ($presets as $p) {
        if ($p['id'] === $dialogDefaultPreset) {
            $default = $p;
        }
    }
    $savedGenerator = cad_project_meta($slug)['generator'] ?? null;
    $savedPetg = '';
    if (is_array($savedGenerator) && ($savedGenerator['print_material'] ?? '') === 'petg'
        && is_string($savedGenerator['print_preset'] ?? null)) {
        foreach ($presets as $p) {
            if ($p['id'] === $savedGenerator['print_preset']) {
                $default = $p;
                $savedPetg = $p['id'];
            }
        }
    }
    if ($savedPetg !== '') {
        $petgPreset = cad_print_nozzle_preset(['nozzle' => $dialogNozzle], $savedPetg);
        if ($petgPreset !== $savedPetg) {
            foreach ($presets as $p) {
                if ($p['id'] === $petgPreset) $default = $p;
            }
        }
    }
    $default = $default ?? $presets[0];

    $hasTiles = false;
    foreach ($files as $f) {
        if (str_contains(pathinfo($f['name'], PATHINFO_FILENAME), '-tile-')) {
            $hasTiles = true;
        }
    }
    $outName = $savedPetg !== '' ? $slug . '-x2d-petg.3mf' : $slug . '-x2d-asa.3mf';
    if ($prints) {
        $names = array_column($prints, 'name');
        if (!in_array($outName, $names, true)) {
            $outName = $names[0];
        }
    }

    $h = '<dialog class="modal" id="dlg-3mf" aria-labelledby="dlg-3mf-title">';
    $h .= '<form method="post" action="' . cad_h(cad_url('/print-file/generate')) . '" id="form-3mf" class="modal-form">';
    $h .= '<div class="modal-head"><h2 id="dlg-3mf-title">Generate .3MF</h2><button type="button" class="modal-close" data-close-3mf aria-label="Close">&times;</button></div>';
    $h .= '<input type="hidden" name="csrf" value="' . cad_h($csrf) . '"><input type="hidden" name="project" value="' . cad_h($slug) . '">';
    $h .= '<input type="hidden" name="commit_present" value="1">';

    // Models / plates
    $jsonStems = [];
    foreach ($files as $f) {
        if (strtolower((string)pathinfo($f['rel'], PATHINFO_EXTENSION)) === 'json') {
            $dir = pathinfo($f['rel'], PATHINFO_DIRNAME);
            $stem = strtolower(($dir === '.' ? '' : $dir . '/') . pathinfo($f['rel'], PATHINFO_FILENAME));
            $jsonStems[$stem] = true;
        }
    }
    $hasDuplicateSc = false;
    foreach ($files as $f) {
        if (strtolower((string)pathinfo($f['rel'], PATHINFO_EXTENSION)) === 'sc') {
            $dir = pathinfo($f['rel'], PATHINFO_DIRNAME);
            $stem = strtolower(($dir === '.' ? '' : $dir . '/') . pathinfo($f['rel'], PATHINFO_FILENAME));
            if (isset($jsonStems[$stem])) {
                $hasDuplicateSc = true;
                break;
            }
        }
    }
    $h .= '<fieldset class="checks plates"><legend>Models / Plates</legend>';
    $h .= '<p class="muted small">Each checked design becomes one plate, in the order listed.'
        . ($hasTiles ? ' Tile files are pre-selected; the master is left out.' : '')
        . ($hasDuplicateSc ? ' Matching .sc copies of a .json design are left unchecked.' : '')
        . '</p>';
    foreach ($files as $f) {
        $bn = pathinfo($f['name'], PATHINFO_FILENAME);
        $isTile = str_contains($bn, '-tile-');
        $checked = $hasTiles ? $isTile : true;
        // Assemblies combine other designs; leave them out by default but allow manual selection.
        if (count($files) > 1 && stripos($f['name'], 'assembly') !== false) {
            $checked = false;
        }
        // When both foo.json and foo.sc exist in the same folder, they are two copies of the same
        // design; pre-select only the .json so clicking Generate doesn't create duplicate plates.
        if (strtolower((string)pathinfo($f['rel'], PATHINFO_EXTENSION)) === 'sc') {
            $dir = pathinfo($f['rel'], PATHINFO_DIRNAME);
            $stem = strtolower(($dir === '.' ? '' : $dir . '/') . pathinfo($f['rel'], PATHINFO_FILENAME));
            if (isset($jsonStems[$stem])) {
                $checked = false;
            }
        }
        $id = 'plate-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $f['rel']);
        $h .= '<div class="plate-row"><label class="check" for="' . cad_h($id) . '"><input type="checkbox" id="' . cad_h($id) . '" name="designs[]" value="' . cad_h($f['rel']) . '"' . ($checked ? ' checked' : '') . '> <span>' . cad_h($f['rel']) . '</span></label>';
        $h .= '<input type="hidden" name="plate_for[]" value="' . cad_h($f['rel']) . '">';
        $h .= '<input class="plate-label" type="text" name="plate_label[]" maxlength="80" value="' . cad_h(cad_plate_label($bn, $slug)) . '" aria-label="Plate name for ' . cad_h($f['rel']) . '"></div>';
    }
    $h .= '</fieldset>';

    // Preset
    $h .= '<fieldset class="preset-box"><legend>Preset</legend>';
    $h .= '<label>Bambu Studio preset <select name="preset" id="preset-3mf">';
    foreach ($presets as $p) {
        $h .= '<option value="' . cad_h($p['id']) . '"' . ($p['id'] === $default['id'] ? ' selected' : '') . '>' . cad_h($p['label']) . '</option>';
    }
    $h .= '</select></label>';
    $h .= '<p class="preset-summary" id="preset-summary">' . cad_h($default['summary']) . ' <span class="muted">Template: ' . cad_h($default['template']) . '</span></p></fieldset>';

    // Overrides
    $specs = cad_3mf_setting_specs();
    $ui = [
        'layer_height' => ['Layer Height (mm)', '0.01'],
        'wall_loops' => ['Wall Loops', '1'],
        'top_shell_layers' => ['Top Shell Layers', '1'],
        'bottom_shell_layers' => ['Bottom Shell Layers', '1'],
        'sparse_infill_pattern' => ['Infill Pattern', null],
        'sparse_infill_density' => ['Infill Density (%)', '0.5'],
        'wall_generator' => ['Wall Generator', null],
        'brim_type' => ['Brim Type', null],
        'brim_width' => ['Brim Width (mm)', '0.5'],
        'brim_object_gap' => ['Brim Gap (mm)', '0.05'],
        'chamber_temperature' => ['Chamber Temp (°C)', '1'],
        'filament_shrink' => ['Filament Shrinkage (%)', '0.1'],
    ];
    $enumLabels = [
        'gyroid' => 'Gyroid', 'grid' => 'Grid', 'cubic' => 'Cubic', 'adaptive_cubic' => 'Adaptive Cubic', 'rectilinear' => 'Rectilinear', 'lightning' => 'Lightning',
        'arachne' => 'Arachne', 'classic' => 'Classic',
        'outer_only' => 'Outer only', 'no_brim' => 'No brim', 'auto_brim' => 'Auto', 'outer_and_inner' => 'Outer and inner',
    ];
    $h .= '<fieldset class="overrides"><legend>Slicer Overrides <button type="button" class="linkbtn" id="reset-3mf">Reset to Preset</button> <span class="modified-count" id="modified-count"></span></legend>';
    $h .= '<div class="override-grid">';
    foreach ($ui as $key => [$label, $step]) {
        $spec = $specs[$key];
        $val = (string)($default['settings'][$key] ?? '');
        $h .= '<label class="ov" data-key="' . cad_h($key) . '">' . cad_h($label);
        if ($spec['kind'] === 'enum') {
            $h .= '<select name="overrides[' . cad_h($key) . ']" data-setting="' . cad_h($key) . '">';
            foreach ($spec['values'] as $v) {
                $h .= '<option value="' . cad_h($v) . '"' . ($v === $val ? ' selected' : '') . '>' . cad_h($enumLabels[$v] ?? $v) . '</option>';
            }
            $h .= '</select>';
        } else {
            $shown = $spec['kind'] === 'percent' ? rtrim($val, '%') : $val;
            $h .= '<input type="number" name="overrides[' . cad_h($key) . ']" data-setting="' . cad_h($key) . '" value="' . cad_h($shown) . '" step="' . cad_h((string)$step) . '" min="' . cad_h((string)$spec['min']) . '" max="' . cad_h((string)$spec['max']) . '"' . ($spec['kind'] === 'int' ? ' inputmode="numeric"' : ' inputmode="decimal"') . '>';
        }
        $h .= '</label>';
    }
    $h .= '</div></fieldset>';

    if ($noBrimFiles) {
        $h .= '<fieldset class="preset-box"><legend>Gridfinity Brim</legend>';
        $h .= '<input type="hidden" name="brim_mode" value="per-object">';
        $h .= '<p class="muted small">No brim by default on parts with a Gridfinity base: ' . cad_h(implode(', ', $noBrimFiles)) . '. Other parts use the brim settings above.</p>';
        $h .= '<label class="check"><input type="hidden" name="print_brim" value="0"><input type="checkbox" name="print_brim" value="1" id="print-brim-3mf"> Add brim to Gridfinity parts too</label></fieldset>';
    }

    // Output
    $h .= '<div class="output-row"><label>Output file name <input type="text" name="output" id="output-3mf" maxlength="120" value="' . cad_h($outName) . '" required pattern="[A-Za-z0-9][A-Za-z0-9._\-]*(\.[3MFmf]{3})?"></label>';
    $h .= '<label class="check commit-check"><input type="checkbox" name="commit" value="1" checked id="commit-3mf"> Commit to Git when saving</label></div>';

    $h .= '<p class="modal-status" id="status-3mf" role="status" aria-live="polite"></p>';
    $h .= '<div class="modal-actions">';
    $h .= '<button type="submit" name="mode" value="save" id="save-3mf">Save to Project</button>';
    $h .= cad_nozzle_generator_field(['nozzle' => $dialogNozzle], true);
    $h .= '<button type="submit" name="mode" value="download" id="download-3mf" class="secondary">Download Only</button>';
    $h .= '<button type="button" class="quiet-btn" data-close-3mf>Cancel</button>';
    $h .= '<span class="busy" id="busy-3mf" hidden><span class="spinner" aria-hidden="true"></span> Generating… exporting meshes with solidcraft-cli and packing the .3mf.</span>';
    $h .= '</div></form></dialog>';

    $json = json_encode(['presets' => $presets, 'default' => $default['id']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $h .= '<script type="application/json" id="presets-3mf">' . $json . '</script>';
    $h .= '<script>' . cad_3mf_dialog_js() . '</script>';
    return $h;
}

function cad_3mf_dialog_js(): string {
    return <<<'JS'
(function () {
  var dlg = document.getElementById('dlg-3mf');
  var openBtn = document.getElementById('open-3mf-dialog');
  if (!dlg || !openBtn) return;
  var form = document.getElementById('form-3mf');
  var data = JSON.parse(document.getElementById('presets-3mf').textContent);
  var presets = {};
  data.presets.forEach(function (p) { presets[p.id] = p; });
  var sel = document.getElementById('preset-3mf');
  var summary = document.getElementById('preset-summary');
  var status = document.getElementById('status-3mf');
  var busy = document.getElementById('busy-3mf');
  var count = document.getElementById('modified-count');
  var fields = Array.prototype.slice.call(form.querySelectorAll('[data-setting]'));
  var supportsDialog = typeof dlg.showModal === 'function';

  function display(key, v) {
    v = String(v == null ? '' : v);
    return /_density$|shrink$/.test(key) ? v.replace(/%$/, '') : v;
  }
  function current(p) { return presets[p] || presets[data.default]; }
  function applyPreset(id) {
    var p = current(id);
    fields.forEach(function (el) { el.value = display(el.getAttribute('data-setting'), p.settings[el.getAttribute('data-setting')]); });
    summary.innerHTML = '';
    summary.appendChild(document.createTextNode(p.summary + ' '));
    var t = document.createElement('span'); t.className = 'muted'; t.textContent = 'Template: ' + p.template;
    summary.appendChild(t);
    markModified();
  }
  function markModified() {
    var p = current(sel.value), n = 0;
    fields.forEach(function (el) {
      var key = el.getAttribute('data-setting');
      var a = String(el.value).trim().replace(/%$/, '').replace(',', '.');
      var b = display(key, p.settings[key]);
      var same = (a !== '' && !isNaN(parseFloat(a)) && !isNaN(parseFloat(b)) && el.tagName !== 'SELECT') ? Math.abs(parseFloat(a) - parseFloat(b)) < 1e-9 : a === b;
      el.parentNode.classList.toggle('modified', !same);
      if (!same) n++;
    });
    count.textContent = n ? (n + ' modified') : '';
  }
  function setStatus(msg, kind) {
    status.textContent = msg || '';
    status.className = 'modal-status' + (kind ? ' ' + kind : '');
  }
  function setBusy(on) {
    busy.hidden = !on;
    Array.prototype.forEach.call(form.querySelectorAll('button'), function (b) { if (!b.hasAttribute('data-close-3mf')) b.disabled = on; });
    form.classList.toggle('is-busy', on);
  }
  function open() {
    setStatus('');
    if (supportsDialog) dlg.showModal(); else { dlg.setAttribute('open', ''); dlg.classList.add('fallback'); }
  }
  function close() {
    if (supportsDialog) dlg.close(); else { dlg.removeAttribute('open'); dlg.classList.remove('fallback'); }
  }
  openBtn.addEventListener('click', open);
  Array.prototype.forEach.call(dlg.querySelectorAll('[data-close-3mf]'), function (b) { b.addEventListener('click', close); });
  dlg.addEventListener('click', function (e) { if (e.target === dlg && !form.classList.contains('is-busy')) close(); });
  sel.addEventListener('change', function () { applyPreset(sel.value); });
  document.getElementById('reset-3mf').addEventListener('click', function () {
    var gridBrim = document.getElementById('print-brim-3mf');
    if (gridBrim) gridBrim.checked = false;
  });
  fields.forEach(function (el) { el.addEventListener('input', markModified); el.addEventListener('change', markModified); });
  document.getElementById('reset-3mf').addEventListener('click', function () { applyPreset(sel.value); });
  markModified();

  var mode = 'save';
  Array.prototype.forEach.call(form.querySelectorAll('button[type=submit]'), function (b) {
    b.addEventListener('click', function () { mode = b.value; });
  });
  form.addEventListener('submit', function (e) {
    if (!window.fetch || !window.FormData) return; // plain submit fallback
    e.preventDefault();
    var submitter = e.submitter;
    var m = submitter && submitter.value ? submitter.value : mode;
    if (!form.querySelectorAll('input[name="designs[]"]:checked').length) { setStatus('Select at least one design to put on a plate.', 'err'); return; }
    if (!form.reportValidity()) return;
    var fd = new FormData(form);
    fd.set('mode', m);
    fd.set('ajax', '1');
    setBusy(true);
    setStatus('');
    fetch(form.action, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) {
      var ct = r.headers.get('Content-Type') || '';
      if (ct.indexOf('application/json') !== -1) {
        return r.json().then(function (j) {
          if (j.ok && m === 'save') {
            setStatus(j.message + ' Reloading…', 'ok');
            window.location.hash = '#print-files';
            window.location.reload();
            return;
          }
          setBusy(false);
          setStatus(j.error || j.message || 'Could not generate the .3mf.', 'err');
        });
      }
      if (!r.ok) { setBusy(false); setStatus('Could not generate the .3mf (HTTP ' + r.status + ').', 'err'); return; }
      return r.blob().then(function (blob) {
        var name = fd.get('output') || 'project.3mf';
        var cd = r.headers.get('Content-Disposition') || '';
        var mm = /filename="([^"]+)"/.exec(cd);
        if (mm) name = mm[1];
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url; a.download = name;
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 10000);
        setBusy(false);
        setStatus('Downloaded ' + name + '. Nothing was saved to the project.', 'ok');
      });
    }).catch(function (err) {
      setBusy(false);
      setStatus('Request failed: ' + (err && err.message ? err.message : err), 'err');
    });
  });
})();
JS;
}
