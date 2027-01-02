<?php
/**
 * Project visibility. Public projects are visible to every signed-in user;
 * private projects only to their owner and CAD Repo admins.
 */

const CAD_DEFAULT_VISIBILITY = 'public';

function cad_is_admin(?array $user = null): bool {
    $user ??= cad_user();
    if ($user === null || $user === []) {
        return false;
    }
    $via = (string)($user['via'] ?? '');
    $login = trim((string)($user['login'] ?? ''));
    if ($via === 'local') {
        $admin = cad_env('CAD_BOOTSTRAP_ADMIN');
        return $admin !== '' && hash_equals($admin, $login);
    }
    if ($via === 'fcms') {
        // Howie's FCMS account is the administrator, as in Tism-steps.
        if ((int)($user['sub'] ?? 0) === 1 && strcasecmp($login, 'Howie') === 0) {
            return true;
        }
        return ($user['role'] ?? '') === 'admin';
    }
    return false;
}

/** Raw access-control metadata. Unreadable or corrupt metadata fails closed. */
function cad_access_meta(string $slug): ?array {
    if (!cad_slug_ok($slug)) {
        return null;
    }
    $path = CAD_DESIGNS . '/' . $slug . '/project.json';
    if (!file_exists($path) && !is_link($path)) {
        return [];
    }
    if (is_link($path) || is_link(CAD_DESIGNS . '/' . $slug)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw)) {
        return null;
    }
    $doc = json_decode($raw, true);
    return is_array($doc) ? $doc : null;
}

function cad_project_visibility(string $slug): string {
    $doc = cad_access_meta($slug);
    if ($doc === null) {
        return 'private';
    }
    if (!array_key_exists('visibility', $doc)) {
        // Projects created before visibility existed were shared with everyone.
        return 'public';
    }
    return $doc['visibility'] === 'public' ? 'public' : 'private';
}

function cad_owner_identity(array $user): array {
    return [
        'via' => (string)($user['via'] ?? ''),
        'sub' => (int)($user['sub'] ?? 0),
        'login' => (string)($user['login'] ?? ''),
    ];
}

function cad_is_project_owner(string $slug, ?array $user = null): bool {
    $user ??= cad_user();
    if ($user === null || $user === []) {
        return false;
    }
    $doc = cad_access_meta($slug);
    if ($doc === null) {
        return false;
    }
    $creator = $doc['created_by'] ?? '';
    $creator = is_scalar($creator) ? trim((string)$creator) : '';
    // An empty created_by means the project belongs to the admins.
    if ($creator === '') {
        return false;
    }
    if (isset($doc['owner']) && is_array($doc['owner'])) {
        $o = $doc['owner'];
        $via = (string)($user['via'] ?? '');
        if ((string)($o['via'] ?? '') !== $via) {
            return false;
        }
        if ($via === 'fcms') {
            return (int)($o['sub'] ?? 0) > 0 && (int)$o['sub'] === (int)($user['sub'] ?? 0);
        }
        $login = (string)($o['login'] ?? '');
        return $login !== '' && strcasecmp($login, (string)($user['login'] ?? '')) === 0;
    }
    // Hand-written or older metadata: match the stored creator to the account.
    foreach ([(string)($user['login'] ?? ''), cad_user_display_name($user)] as $name) {
        $name = trim($name);
        if ($name !== '' && mb_strtolower($name) === mb_strtolower($creator)) {
            return true;
        }
    }
    return false;
}

function cad_can_manage_visibility(string $slug, ?array $user = null): bool {
    $user ??= cad_user();
    if ($user === null || !is_dir(CAD_DESIGNS . '/' . $slug) || !cad_slug_ok($slug)) {
        return false;
    }
    return cad_is_admin($user) || cad_is_project_owner($slug, $user);
}

function cad_can_view_project(string $slug, ?array $user = null): bool {
    $user ??= cad_user();
    if ($user === null || !cad_slug_ok($slug) || !is_dir(CAD_DESIGNS . '/' . $slug)) {
        return false;
    }
    if (cad_is_admin($user) || cad_project_visibility($slug) === 'public') {
        return true;
    }
    return cad_is_project_owner($slug, $user);
}

/** @return list<string> */
function cad_visible_projects(?array $user = null): array {
    $user ??= cad_user();
    return array_values(array_filter(cad_projects(), fn(string $slug) => cad_can_view_project($slug, $user)));
}

function cad_access_not_found(): never {
    $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    http_response_code(404);
    header('Cache-Control: private, no-store');
    if (str_contains($path, '/api/') || ((string)($_POST['ajax'] ?? '') === '1')) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Project not found.']);
        exit;
    }
    cad_layout('Not found', '<h1>Project not found</h1><p><a href="' . cad_h(cad_url('/')) . '">Back to projects</a></p>', cad_user());
    exit;
}

function cad_require_project_view(string $slug): void {
    if (!cad_can_view_project($slug)) {
        cad_access_not_found();
    }
}

function cad_guard_file_path(string $root, mixed $rel): void {
    if (!is_string($rel)) {
        cad_access_not_found();
    }
    $norm = str_replace('\\', '/', $rel);
    if ($norm === '' || str_contains($norm, "\0") || str_starts_with($norm, '/') || preg_match('#(^|/)\.\.(/|$)#', $norm)) {
        cad_access_not_found();
    }
    $parts = array_values(array_filter(explode('/', $norm), fn($p) => $p !== '' && $p !== '.'));
    $slug = $parts[0] ?? '';
    cad_require_project_view($slug);
    $real = cad_under($root, $norm);
    $rootReal = realpath($root);
    if ($real !== null && $rootReal !== false) {
        $actual = ltrim(substr($real, strlen($rootReal)), '/');
        if (explode('/', $actual)[0] !== $slug) {
            cad_access_not_found();
        }
    }
}

/** Central guard for every route that reads or changes a particular project. */
function cad_guard_project_request(string $path, string $method): void {
    if (preg_match('#^/(?:project|sc|photo|api/project)/([a-z0-9][a-z0-9_-]{0,62})(?:/|$)#', $path, $m)) {
        if (!($path === '/photo/upload' || $path === '/photo/delete')) {
            cad_require_project_view($m[1]);
        }
    }
    $postRoutes = ['/new', '/upload', '/photo/upload', '/photo/delete', '/print-file/upload', '/print-file/delete', '/print-file/generate'];
    if ($method === 'POST' && in_array($path, $postRoutes, true)) {
        $p = $_POST['project'] ?? '';
        if (is_string($p)) {
            $slug = strtolower(trim($p));
            if (cad_slug_ok($slug) && (file_exists(CAD_DESIGNS . '/' . $slug) || is_link(CAD_DESIGNS . '/' . $slug))) {
                cad_require_project_view($slug);
            } elseif (cad_slug_ok($slug) && !in_array($path, ['/new', '/upload'], true)) {
                cad_access_not_found();
            }
        } else {
            cad_access_not_found();
        }
    }
    if ($path === '/build' && $method === 'POST') {
        cad_guard_file_path(CAD_DESIGNS, $_POST['path'] ?? '');
    }
    if ($path === '/download') {
        $kind = $_GET['kind'] ?? '';
        if ($kind === 'revision') {
            $rp = $_GET['project'] ?? '';
            if (!is_string($rp) || !cad_slug_ok($rp)) {
                cad_access_not_found();
            }
            cad_require_project_view($rp);
        }
        if (in_array($kind, ['sc', 'design', 'print', 'export'], true)) {
            cad_guard_file_path($kind === 'export' ? CAD_EXPORTS : CAD_DESIGNS, $_GET['path'] ?? '');
        }
    }
    if (($path === '/brackets' || $path === '/bit-holder' || $path === '/bin' || $path === '/tool-holder' || $path === '/tool-outline' || $path === '/gridfinity-base' || $path === '/drill-index' || $path === '/loto-placard') && $method === 'POST' && ($_POST['action'] ?? '') === 'save') {
        $p = $_POST['project_slug'] ?? '';
        if (is_string($p)) {
            $slug = strtolower(trim($p));
            if (cad_slug_ok($slug) && file_exists(CAD_DESIGNS . '/' . $slug)) {
                cad_require_project_view($slug);
            }
        }
    }
}

function cad_guard_editor_open(): void {
    if (!isset($_GET['open'])) {
        return;
    }
    $open = $_GET['open'];
    if (!is_string($open)) {
        cad_access_not_found();
    }
    $p = parse_url($open, PHP_URL_PATH);
    if (!is_string($p)) {
        return;
    }
    $p = rawurldecode($p);
    if (preg_match('#(?:^|/)sc/([^/]+)(?:/|$)#', $p, $m)) {
        cad_require_project_view($m[1]);
    }
    if (preg_match('#(?:^|/)download/?$#', $p)) {
        parse_str((string)parse_url($open, PHP_URL_QUERY), $q);
        cad_guard_file_path(($q['kind'] ?? '') === 'export' ? CAD_EXPORTS : CAD_DESIGNS, $q['path'] ?? '');
    }
}

/** Visibility submitted when creating a project, or null when invalid. */
function cad_requested_visibility(array $post): ?string {
    if (!array_key_exists('visibility', $post)) {
        return CAD_DEFAULT_VISIBILITY;
    }
    $v = $post['visibility'];
    return ($v === 'public' || $v === 'private') ? $v : null;
}

/** Write ownership and visibility as soon as a new project directory exists. */
function cad_initialize_project_access(string $slug, array $user, string $visibility): bool {
    $meta = cad_project_meta($slug);
    $meta['visibility'] = $visibility;
    $meta['created_by'] = cad_user_display_name($user);
    $meta['owner'] = cad_owner_identity($user);
    return cad_project_meta_write($slug, $meta);
}

function cad_visibility_badge(string $slug): string {
    $v = cad_project_visibility($slug);
    return '<span class="badge visibility visibility-' . $v . '" title="'
        . ($v === 'private' ? 'Only the owner and admins can open this project.' : 'Anyone signed in can open this project.')
        . '">' . ($v === 'private' ? 'Private' : 'Public') . '</span>';
}

function cad_visibility_select(string $selected, bool $existing = false): string {
    if (!in_array($selected, ['public', 'private'], true)) {
        $selected = CAD_DEFAULT_VISIBILITY;
    }
    $h = '<label>' . ($existing ? 'Visibility' : 'Visibility for a new project') . ' <select name="visibility">';
    $h .= '<option value="public"' . ($selected === 'public' ? ' selected' : '') . '>Public — anyone signed in</option>';
    $h .= '<option value="private"' . ($selected === 'private' ? ' selected' : '') . '>Private — only me and admins</option>';
    $h .= '</select></label>';
    if ($existing) {
        $h .= '<input type="hidden" name="visibility_original" value="' . $selected . '">';
    }
    return $h;
}

function cad_visibility_panel(string $slug): string {
    $v = cad_project_visibility($slug);
    $next = $v === 'private' ? 'public' : 'private';
    $h = '<section class="panel visibility-panel" id="visibility">' . cad_visibility_badge($slug);
    $h .= '<span class="muted">' . ($v === 'private'
        ? 'Only the owner and admins can see this project, its files and its history.'
        : 'Anyone signed in to CAD Repo can see this project, its files and its history.') . '</span>';
    if (cad_can_manage_visibility($slug)) {
        $h .= '<form class="inline" method="post" action="' . cad_h(cad_url('/project/' . rawurlencode($slug) . '/visibility')) . '">';
        $h .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
        $h .= '<input type="hidden" name="visibility" value="' . $next . '">';
        $h .= '<button type="submit" class="secondary small">Make ' . $next . '</button></form>';
    }
    return $h . '</section>';
}
