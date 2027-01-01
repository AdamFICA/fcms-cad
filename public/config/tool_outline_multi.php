<?php
/**
 * Tool Outline Generator: tool library and multi-tool bin layouts (0.26.0).
 *
 * Loaded by tool_outline.php. The library keeps traced tool shapes per user in
 * designs/.tool-outline-library (a hidden folder, so it is never listed as a
 * project). Each tool is one JSON file with the owner identity and a
 * public/private visibility, following the project ownership rules.
 *
 * A multi-tool layout is posted as JSON in the "layout" field:
 *   {"grid_x":3,"grid_y":4,"gap":2.5,"items":[
 *      {"uid":"a1","tool_id":"t-...","name":"Wrench","outline":[[x,y],...],
 *       "scoops":[{"x":..,"y":..,"r":..}],"clearance":1.5,"depth":10,
 *       "x":0,"y":0,"rot":0,"flip":false,"pinned":false}, ...]}
 * outline and scoops are the tool's own coordinates in mm (paper orientation,
 * y down). x, y is where the centre of the tool outline's bounding box goes in
 * the bin (bin centre origin, y up); rot is counter-clockwise degrees as seen
 * from above; flip mirrors the tool left-right before rotating.
 */

function cad_to_library_dir(): string {
    return CAD_DESIGNS . '/.tool-outline-library';
}

function cad_to_owner_key(array $owner): string {
    $via = (string)($owner['via'] ?? '');
    if ($via === 'fcms') {
        return 'fcms-' . (int)($owner['sub'] ?? 0);
    }
    $login = strtolower(trim((string)($owner['login'] ?? '')));
    return ($via !== '' ? $via : 'user') . '-' . substr(sha1($login), 0, 12);
}

function cad_to_same_owner(array $owner, array $user): bool {
    $via = (string)($user['via'] ?? '');
    if ((string)($owner['via'] ?? '') !== $via) {
        return false;
    }
    if ($via === 'fcms') {
        return (int)($owner['sub'] ?? 0) > 0 && (int)$owner['sub'] === (int)($user['sub'] ?? 0);
    }
    $login = (string)($owner['login'] ?? '');
    return $login !== '' && strcasecmp($login, (string)($user['login'] ?? '')) === 0;
}

function cad_to_library_id_ok(string $id): bool {
    return (bool)preg_match('/^t-[a-f0-9]{12}$/', $id);
}

function cad_to_library_read(string $id): ?array {
    if (!cad_to_library_id_ok($id)) {
        return null;
    }
    $path = cad_to_library_dir() . '/' . $id . '.json';
    if (!is_file($path) || is_link($path)) {
        return null;
    }
    $doc = json_decode((string)@file_get_contents($path), true);
    return is_array($doc) ? $doc : null;
}

function cad_to_library_can_view(array $doc, array $user): bool {
    if (cad_is_admin($user)) {
        return true;
    }
    if (($doc['visibility'] ?? 'private') === 'public') {
        return true;
    }
    return is_array($doc['owner'] ?? null) && cad_to_same_owner($doc['owner'], $user);
}

function cad_to_library_can_edit(array $doc, array $user): bool {
    return cad_is_admin($user) || (is_array($doc['owner'] ?? null) && cad_to_same_owner($doc['owner'], $user));
}

function cad_to_library_all(): array {
    $out = [];
    foreach (glob(cad_to_library_dir() . '/t-*.json') ?: [] as $path) {
        $id = basename($path, '.json');
        $doc = cad_to_library_read($id);
        if ($doc !== null) {
            $out[] = $doc;
        }
    }
    usort($out, static fn($a, $b) => strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
    return $out;
}

function cad_to_library_public(array $doc, array $user, bool $withShape = true): array {
    $o = [
        'id' => (string)$doc['id'],
        'name' => (string)($doc['name'] ?? ''),
        'clearance' => (float)($doc['clearance'] ?? 1.5),
        'fill_gaps' => (float)($doc['fill_gaps'] ?? 0),
        'pocket_depth' => (float)($doc['pocket_depth'] ?? 10),
        'pocket_top_radius' => isset($doc['pocket_top_radius']) ? (float)$doc['pocket_top_radius'] : null,
        'pocket_floor_radius' => isset($doc['pocket_floor_radius']) ? (float)$doc['pocket_floor_radius'] : null,
        'visibility' => ($doc['visibility'] ?? 'private') === 'public' ? 'public' : 'private',
        'owner_name' => (string)($doc['owner_name'] ?? ''),
        'mine' => is_array($doc['owner'] ?? null) && cad_to_same_owner($doc['owner'], $user),
        'can_edit' => cad_to_library_can_edit($doc, $user),
        'updated' => (string)($doc['updated'] ?? ''),
        'thumb' => (string)($doc['thumb'] ?? ''),
        'size' => $doc['size'] ?? null,
        'points' => is_array($doc['outline'] ?? null) ? count($doc['outline']) : 0,
        'scoops_count' => is_array($doc['scoops'] ?? null) ? count($doc['scoops']) : 0,
        'magnets_count' => is_array($doc['magnets'] ?? null) ? count($doc['magnets']) : 0,
    ];
    if ($withShape) {
        $o['outline'] = $doc['outline'] ?? [];
        $o['scoops'] = $doc['scoops'] ?? [];
        $o['magnets'] = $doc['magnets'] ?? [];
    }
    return $o;
}

/** Clean an outline in mm: numeric pairs, no consecutive duplicates. */
function cad_to_clean_outline(mixed $v): ?array {
    $pts = cad_to_points($v, 400);
    if ($pts === null) {
        return null;
    }
    $clean = [];
    foreach ($pts as $p) {
        $last = end($clean);
        if ($last !== false && hypot($last[0] - $p[0], $last[1] - $p[1]) < 0.01) {
            continue;
        }
        $clean[] = $p;
    }
    if (count($clean) > 1 && hypot($clean[0][0] - $clean[count($clean) - 1][0], $clean[0][1] - $clean[count($clean) - 1][1]) < 0.01) {
        array_pop($clean);
    }
    return $clean;
}

function cad_to_clean_scoops(mixed $v, array &$errors): array {
    $scoops = [];
    foreach (cad_to_json_field($v) ?? [] as $c) {
        if (!is_array($c) || !is_numeric($c['x'] ?? null) || !is_numeric($c['y'] ?? null) || !is_numeric($c['r'] ?? null)) {
            $errors[] = 'A finger scoop could not be read.';
            continue;
        }
        $r = (float)$c['r'];
        if ($r < 2.0 || $r > 30.0) {
            $errors[] = 'Finger scoop radius must be 2 to 30 mm.';
            $r = max(2.0, min(30.0, $r));
        }
        $scoops[] = ['x' => round((float)$c['x'], 3), 'y' => round((float)$c['y'], 3), 'r' => round($r, 3)];
    }
    if (count($scoops) > 12) {
        $errors[] = 'Use at most 12 finger scoops per tool.';
        $scoops = array_slice($scoops, 0, 12);
    }
    return $scoops;
}

function cad_to_library_write(array $doc): bool {
    $dir = cad_to_library_dir();
    if (!is_dir($dir) && !@mkdir($dir, 02775, true) && !is_dir($dir)) {
        return false;
    }
    $path = $dir . '/' . $doc['id'] . '.json';
    $tmp = $path . '.tmp' . bin2hex(random_bytes(3));
    if (file_put_contents($tmp, json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0664);
    return rename($tmp, $path);
}

/** JSON API for the tool library. Actions: library-list, library-get, library-save, library-rename, library-delete. */
function cad_to_library_api(array $user): never {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $reply = static function (array $o, int $code = 200): never {
        http_response_code($code);
        echo json_encode($o, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    };
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $action = (string)(($method === 'POST' ? $_POST['action'] : $_GET['action']) ?? '');
    if ($method === 'POST' && !cad_csrf_ok()) {
        cad_session_release();
        $reply(['ok' => false, 'error' => 'The form expired. Reload the page and try again.'], 400);
    }
    cad_session_release();
    if ($action === 'library-list') {
        $tools = [];
        foreach (cad_to_library_all() as $doc) {
            if (cad_to_library_can_view($doc, $user)) {
                $tools[] = cad_to_library_public($doc, $user);
            }
        }
        $reply(['ok' => true, 'tools' => $tools, 'admin' => cad_is_admin($user)]);
    }
    $id = (string)((($method === 'POST' ? $_POST['id'] : $_GET['id']) ?? ''));
    if ($action === 'library-get') {
        $doc = cad_to_library_read($id);
        if ($doc === null || !cad_to_library_can_view($doc, $user)) {
            $reply(['ok' => false, 'error' => 'That tool was not found.'], 404);
        }
        $reply(['ok' => true, 'tool' => cad_to_library_public($doc, $user)]);
    }
    if ($method !== 'POST') {
        $reply(['ok' => false, 'error' => 'Use POST.'], 405);
    }
    if ($action === 'library-save') {
        $errors = [];
        $outline = cad_to_clean_outline($_POST['outline'] ?? null);
        if ($outline === null || count($outline) < 3) {
            $reply(['ok' => false, 'error' => 'Trace a tool outline before saving it to the library.']);
        }
        if (abs(cad_to_area($outline)) < 4.0) {
            $errors[] = 'The outline is too small (under 4 mm²).';
        }
        if (cad_to_self_intersects($outline)) {
            $errors[] = 'The outline crosses itself.';
        }
        $scoops = cad_to_clean_scoops($_POST['scoops'] ?? null, $errors);
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 60);
        if ($name === '') {
            $errors[] = 'Give the tool a name.';
        }
        $clear = cad_to_num($_POST['clearance'] ?? null, 1.5);
        $depth = cad_to_num($_POST['pocket_depth'] ?? null, 10.0);
        if ($clear < 0 || $clear > 10) $errors[] = 'Clearance offset must be 0 to 10 mm.';
        if ($depth < 1 || $depth > 200) $errors[] = 'Pocket depth must be 1 to 200 mm.';
        $vis = (string)($_POST['visibility'] ?? 'private');
        if (!in_array($vis, ['public', 'private'], true)) $vis = 'private';
        if ($errors) {
            $reply(['ok' => false, 'error' => implode(' ', array_unique($errors))]);
        }
        // Store the shape centred on its bounding box, so scoops are relative to the tool.
        [$x0, $y0, $x1, $y1] = cad_to_bbox($outline);
        $cx = ($x0 + $x1) / 2; $cy = ($y0 + $y1) / 2;
        $outline = array_map(static fn($p) => [round($p[0] - $cx, 3), round($p[1] - $cy, 3)], $outline);
        $scoops = array_map(static fn($c) => ['x' => round($c['x'] - $cx, 3), 'y' => round($c['y'] - $cy, 3), 'r' => $c['r']], $scoops);
        $libMags = cad_to_clean_magnets($_POST['magnets'] ?? [], $errors);
        $libMags = array_map(static fn($m) => array_merge($m, ['x' => round($m['x'] - $cx, 3), 'y' => round($m['y'] - $cy, 3)]), $libMags);
        $thumb = (string)($_POST['thumb'] ?? '');
        if (!preg_match('#^data:image/(jpeg|png);base64,[A-Za-z0-9+/=]+$#', $thumb) || strlen($thumb) > 400000) {
            $thumb = '';
        }
        $now = gmdate('c');
        if ($id !== '') {
            $doc = cad_to_library_read($id);
            if ($doc === null || !cad_to_library_can_edit($doc, $user)) {
                $reply(['ok' => false, 'error' => 'You can only change your own tools.'], 403);
            }
            if ($thumb === '') {
                $thumb = (string)($doc['thumb'] ?? '');
            }
        } else {
            $doc = [
                'id' => 't-' . bin2hex(random_bytes(6)),
                'owner' => cad_owner_identity($user),
                'owner_key' => cad_to_owner_key(cad_owner_identity($user)),
                'owner_name' => cad_user_display_name($user),
                'created' => $now,
            ];
        }
        $doc['name'] = $name;
        $doc['outline'] = $outline;
        $doc['scoops'] = $scoops;
        $doc['magnets'] = $libMags;
        $doc['clearance'] = round($clear, 3);
        $doc['fill_gaps'] = round(max(0.0, min(40.0, cad_to_num($_POST['fill_gaps'] ?? null, (float)($doc['fill_gaps'] ?? 0)))), 3);
        $doc['pocket_depth'] = round($depth, 3);
        // Library defaults for the pocket fillets (0.29.0). Older clients that do not send them keep the stored values.
        foreach (['pocket_top_radius' => 5.0, 'pocket_floor_radius' => 4.0] as $fk => $fmax) {
            if (isset($_POST[$fk]) && is_numeric($_POST[$fk])) {
                $doc[$fk] = round(max(0.0, min($fmax, (float)$_POST[$fk])), 3);
            }
        }
        $doc['visibility'] = $vis;
        $doc['thumb'] = $thumb;
        $doc['size'] = [round($x1 - $x0, 2), round($y1 - $y0, 2)];
        $doc['updated'] = $now;
        if (!cad_to_library_write($doc)) {
            $reply(['ok' => false, 'error' => 'Could not write the tool library.'], 500);
        }
        $reply(['ok' => true, 'tool' => cad_to_library_public($doc, $user)]);
    }
    if ($action === 'library-rename') {
        $doc = cad_to_library_read($id);
        if ($doc === null || !cad_to_library_can_edit($doc, $user)) {
            $reply(['ok' => false, 'error' => 'You can only change your own tools.'], 403);
        }
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 60);
        if ($name === '') {
            $reply(['ok' => false, 'error' => 'Give the tool a name.']);
        }
        $doc['name'] = $name;
        if (isset($_POST['visibility']) && in_array($_POST['visibility'], ['public', 'private'], true)) {
            $doc['visibility'] = $_POST['visibility'];
        }
        if (isset($_POST['pocket_depth']) && is_numeric($_POST['pocket_depth'])) {
            $doc['pocket_depth'] = round(max(1.0, min(200.0, (float)$_POST['pocket_depth'])), 3);
        }
        if (isset($_POST['clearance']) && is_numeric($_POST['clearance'])) {
            $doc['clearance'] = round(max(0.0, min(10.0, (float)$_POST['clearance'])), 3);
        }
        $doc['updated'] = gmdate('c');
        if (!cad_to_library_write($doc)) {
            $reply(['ok' => false, 'error' => 'Could not write the tool library.'], 500);
        }
        $reply(['ok' => true, 'tool' => cad_to_library_public($doc, $user)]);
    }
    if ($action === 'library-delete') {
        $doc = cad_to_library_read($id);
        if ($doc === null || !cad_to_library_can_edit($doc, $user)) {
            $reply(['ok' => false, 'error' => 'You can only delete your own tools.'], 403);
        }
        @unlink(cad_to_library_dir() . '/' . $id . '.json');
        $reply(['ok' => true]);
    }
    $reply(['ok' => false, 'error' => 'Unknown library action.'], 400);
}

// ---------------------------------------------------------------- multi-tool layout

function cad_to_is_multi(array $in): bool {
    return (string)($in['layout_mode'] ?? '') === 'multi';
}

function cad_to_seg_dist(array $p, array $a, array $b): float {
    $dx = $b[0] - $a[0]; $dy = $b[1] - $a[1];
    $l2 = $dx * $dx + $dy * $dy;
    $t = $l2 < 1e-12 ? 0.0 : max(0.0, min(1.0, (($p[0] - $a[0]) * $dx + ($p[1] - $a[1]) * $dy) / $l2));
    return hypot($p[0] - ($a[0] + $t * $dx), $p[1] - ($a[1] + $t * $dy));
}

function cad_to_poly_distance(array $A, array $B): float {
    if (cad_to_point_in($B, $A[0][0], $A[0][1]) || cad_to_point_in($A, $B[0][0], $B[0][1])) {
        return 0.0;
    }
    $best = INF;
    $na = count($A); $nb = count($B);
    for ($i = 0; $i < $na; $i++) {
        $a1 = $A[$i]; $a2 = $A[($i + 1) % $na];
        for ($j = 0; $j < $nb; $j++) {
            $b1 = $B[$j]; $b2 = $B[($j + 1) % $nb];
            if (cad_to_segments_cross($a1, $a2, $b1, $b2)) {
                return 0.0;
            }
            $best = min($best, cad_to_seg_dist($a1, $b1, $b2), cad_to_seg_dist($a2, $b1, $b2), cad_to_seg_dist($b1, $a1, $a2), cad_to_seg_dist($b2, $a1, $a2));
        }
    }
    return $best;
}

/** Smallest distance from the polygon edges to the bin's outer rounded rectangle boundary (negative when outside). */
function cad_to_edge_clearance(array $poly, float $W, float $D): float {
    $best = INF;
    $n = count($poly);
    for ($i = 0; $i < $n; $i++) {
        [$x1, $y1] = $poly[$i];
        [$x2, $y2] = $poly[($i + 1) % $n];
        $len = hypot($x2 - $x1, $y2 - $y1);
        $steps = max(1, (int)ceil($len / 0.5));
        for ($k = 0; $k <= $steps; $k++) {
            $t = $k / $steps;
            $sd = cad_to_rrect_sd($x1 + ($x2 - $x1) * $t, $y1 + ($y2 - $y1) * $t, $W / 2, $D / 2, 3.75);
            $best = min($best, -$sd);
        }
    }
    return $best;
}

/** Place a tool-local shape (paper orientation, y down) into bin coordinates. */
function cad_to_place_point(array $p, array $it): array {
    $x = (float)$p[0];
    $y = -(float)$p[1];
    if (!empty($it['flip'])) {
        $x = -$x;
    }
    $r = deg2rad((float)$it['rot']);
    $c = cos($r); $s = sin($r);
    return [$x * $c - $y * $s + (float)$it['x'], $x * $s + $y * $c + (float)$it['y']];
}

function cad_to_resolve_multi(array $in): array {
    cad_to_require_bins();
    $d = cad_to_defaults();
    $errors = [];
    $warnings = [];
    $s = $d;
    $s['layout_mode'] = 'multi';
    $paper = cad_to_str($in, 'paper', 'letter');
    $s['paper'] = isset(cad_to_papers()[$paper]) ? $paper : 'letter';
    $s['tool_name'] = '';
    $s['detail'] = (int)round(cad_to_num($in['detail'] ?? null, 50));
    $s['paper_corners'] = [];
    $s['image'] = '';
    $img = $in['image'] ?? '';
    if (is_string($img) && preg_match('#^data:image/(jpeg|png);base64,[A-Za-z0-9+/=]+$#', $img) && strlen($img) < 6000000) {
        $s['image'] = $img;
    }
    $layoutRaw = $in['layout'] ?? null;
    $layout = cad_to_json_field($layoutRaw);
    $items = [];
    if ($layout === null || !is_array($layout['items'] ?? null)) {
        $errors[] = 'Add tools from the library and pack them before building a multi-tool bin.';
        $layout = ['items' => []];
    }
    $gap = cad_to_num($in['pocket_gap'] ?? ($layout['gap'] ?? null), 2.5);
    if ($gap < 1.2 || $gap > 20.0) {
        $errors[] = 'Minimum wall between pockets must be 1.2 to 20 mm.';
        $gap = max(1.2, min(20.0, $gap));
    }
    $s['pocket_gap'] = $gap;
    $margin = cad_to_num($in['wall_margin'] ?? null, $d['wall_margin']);
    if ($margin < 1.6 || $margin > 20.0) {
        $errors[] = 'Minimum wall around the pockets must be 1.6 to 20 mm.';
        $margin = max(1.6, min(20.0, $margin));
    }
    $s['wall_margin'] = $margin;
    $clear = cad_to_num($in['clearance'] ?? null, $d['clearance']);
    $s['clearance'] = max(0.0, min(10.0, $clear));
    cad_to_fillet_inputs($in, $s, $errors);
    $s['scoop_shape'] = cad_to_scoop_shape_input($in, $errors);

    $count = 0;
    foreach ($layout['items'] as $raw) {
        if (!is_array($raw)) continue;
        $count++;
        if ($count > 40) {
            $errors[] = 'Use at most 40 tool pockets in one bin.';
            break;
        }
        $label = trim((string)($raw['name'] ?? '')) !== '' ? trim((string)$raw['name']) : ('Tool ' . $count);
        $outline = cad_to_clean_outline($raw['outline'] ?? null);
        if ($outline === null || count($outline) < 3 || abs(cad_to_area($outline)) < 4.0 || cad_to_self_intersects($outline)) {
            $errors[] = 'The outline of ' . $label . ' could not be read.';
            continue;
        }
        $serr = [];
        $scoops = cad_to_clean_scoops($raw['scoops'] ?? [], $serr);
        $ic = cad_to_num($raw['clearance'] ?? null, $s['clearance']);
        $ic = max(0.0, min(10.0, $ic));
        $depth = cad_to_num($raw['depth'] ?? null, 10.0);
        if ($depth < 1.0 || $depth > 200.0) {
            $errors[] = 'Pocket depth for ' . $label . ' must be 1 to 200 mm.';
            $depth = max(1.0, min(200.0, $depth));
        }
        $it = [
            'uid' => substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string)($raw['uid'] ?? ('i' . $count))), 0, 24),
            'tool_id' => cad_to_library_id_ok((string)($raw['tool_id'] ?? '')) ? (string)$raw['tool_id'] : '',
            'name' => mb_substr($label, 0, 60),
            'outline' => $outline,
            'scoops' => $scoops,
            'clearance' => round($ic, 3),
            'fill_gaps' => round(max(0.0, min(40.0, cad_to_num($raw['fill_gaps'] ?? null, 0.0))), 3),
            'depth' => round($depth, 3),
            'x' => round(cad_to_num($raw['x'] ?? null, 0.0), 3),
            'y' => round(cad_to_num($raw['y'] ?? null, 0.0), 3),
            'rot' => round(cad_to_num($raw['rot'] ?? null, 0.0), 3),
            'flip' => !empty($raw['flip']) && $raw['flip'] !== '0' && $raw['flip'] !== 'false',
            'pinned' => !empty($raw['pinned']) && $raw['pinned'] !== '0' && $raw['pinned'] !== 'false',
        ];
        // Centre the local shape on its bounding box (library tools already are).
        [$bx0, $by0, $bx1, $by1] = cad_to_bbox($it['outline']);
        $cx = ($bx0 + $bx1) / 2; $cy = ($by0 + $by1) / 2;
        $local = array_map(static fn($p) => [$p[0] - $cx, $p[1] - $cy], $it['outline']);
        $localScoops = array_map(static fn($c) => ['x' => $c['x'] - $cx, 'y' => $c['y'] - $cy, 'r' => $c['r']], $it['scoops']);
        $it['outline'] = array_map(static fn($p) => [round($p[0], 3), round($p[1], 3)], $local);
        $it['scoops'] = array_map(static fn($c) => ['x' => round($c['x'], 3), 'y' => round($c['y'], 3), 'r' => $c['r']], $localScoops);
        $merr = [];
        $magSrc = $raw['magnets'] ?? null;
        if ($magSrc === null && !empty($raw['tool_id']) && cad_to_library_id_ok((string)$raw['tool_id'])) {
            $libDoc = cad_to_library_read((string)$raw['tool_id']);
            if (is_array($libDoc) && isset($libDoc['magnets'])) $magSrc = $libDoc['magnets'];
        }
        $rawMags = cad_to_clean_magnets($magSrc ?? [], $merr, $label);
        foreach ($merr as $me) $errors[] = $me;
        $it['magnets'] = array_map(static fn($m) => array_merge($m, ['x' => round($m['x'] - $cx, 3), 'y' => round($m['y'] - $cy, 3)]), $rawMags);
        $flip = array_map(static fn($p) => [$p[0], -$p[1]], $local);
        $flipScoops = array_map(static fn($c) => ['x' => $c['x'], 'y' => -$c['y'], 'r' => $c['r']], $localScoops);
        $pk = cad_to_pocket_polygon($flip, $ic, $flipScoops, (float)($raw['fill_gaps'] ?? 0));
        if ($pk === null) {
            $errors[] = 'The pocket for ' . $label . ' could not be computed.';
            continue;
        }
        // cad_to_place_point flips y itself, so feed it paper-orientation points.
        $pocketPaper = array_map(static fn($p) => [$p[0], -$p[1]], $pk['poly']);
        $it['pocket'] = array_map(static fn($p) => cad_to_place_point($p, $it), $pocketPaper);
        $it['outline_placed'] = array_map(static fn($p) => cad_to_place_point($p, $it), $local);
        $it['scoops_placed'] = array_map(static function ($c) use ($it) {
            $p = cad_to_place_point([$c['x'], $c['y']], $it);
            return ['x' => $p[0], 'y' => $p[1], 'r' => $c['r']];
        }, $localScoops);
        $it['pocket_noscoop'] = [];
        if ($localScoops) {
            $pk0 = cad_to_pocket_polygon($flip, $ic, [], (float)($raw['fill_gaps'] ?? 0));
            if ($pk0 !== null) {
                $pp0 = array_map(static fn($p) => [$p[0], -$p[1]], $pk0['poly']);
                $it['pocket_noscoop'] = array_map(static fn($p) => cad_to_place_point($p, $it), $pp0);
            }
        }
        $items[] = $it;
    }
    if (!$items && !$errors) {
        $errors[] = 'Add tools from the library and pack them before building a multi-tool bin.';
    }

    $gridMode = cad_to_str($in, 'grid_mode', 'auto');
    if (!in_array($gridMode, ['auto', 'manual'], true)) $gridMode = 'auto';
    $s['grid_mode'] = $gridMode;
    $gx = (int)round(cad_to_num($in['grid_x'] ?? ($layout['grid_x'] ?? null), 2));
    $gy = (int)round(cad_to_num($in['grid_y'] ?? ($layout['grid_y'] ?? null), 3));
    if ($gx < 1 || $gx > 6 || $gy < 1 || $gy > 6) {
        $errors[] = 'Grid width and depth must be 1 to 6 units.';
    }
    $s['grid_x'] = max(1, min(6, $gx));
    $s['grid_y'] = max(1, min(6, $gy));
    $s['W'] = $s['grid_x'] * 42.0 - 0.5;
    $s['D'] = $s['grid_y'] * 42.0 - 0.5;
    $s['rotation_mode'] = 'manual';
    $s['rotation'] = 0.0;
    $s['rotation_used'] = 0.0;

    // Collisions and edge walls.
    $s['violations'] = [];
    $minGap = INF; $minEdge = INF;
    $n = count($items);
    for ($i = 0; $i < $n; $i++) {
        $e = cad_to_edge_clearance($items[$i]['pocket'], $s['W'], $s['D']);
        $items[$i]['edge'] = round($e, 2);
        $minEdge = min($minEdge, $e);
        if ($e < $margin - 0.05) {
            $s['violations'][] = $items[$i]['name'] . ' is ' . cad_to_fmt($e, 2) . ' mm from the bin edge (minimum ' . cad_to_fmt($margin) . ' mm).';
        }
        for ($j = $i + 1; $j < $n; $j++) {
            $dist = cad_to_poly_distance($items[$i]['pocket'], $items[$j]['pocket']);
            $minGap = min($minGap, $dist);
            if ($dist < $gap - 0.05) {
                $s['violations'][] = $items[$i]['name'] . ' and ' . $items[$j]['name'] . ' are ' . cad_to_fmt($dist, 2) . ' mm apart (minimum ' . cad_to_fmt($gap) . ' mm).';
            }
        }
    }
    foreach ($s['violations'] as $v) {
        $errors[] = $v;
    }
    $s['min_gap_found'] = is_finite($minGap) ? round($minGap, 2) : null;
    $s['min_edge_found'] = is_finite($minEdge) ? round($minEdge, 2) : null;

    // Height: cover the deepest pocket plus 2 mm of floor above the feet.
    $deepest = 0.0;
    foreach ($items as $it) $deepest = max($deepest, (float)$it['depth']);
    $s['pocket_depth'] = $deepest > 0 ? $deepest : 10.0;
    $mode = cad_to_str($in, 'height_mode', 'u');
    if (!in_array($mode, ['u', 'mm'], true)) $mode = 'u';
    $hu = cad_to_num($in['height_u'] ?? null, $d['height_u']);
    $hmm = cad_to_num($in['height_mm'] ?? null, $d['height_mm']);
    $H = $mode === 'mm' ? $hmm : $hu * 7.0;
    if ($H < 7.0 || $H > 210.0) {
        $errors[] = 'Height must be between 7 mm (1U) and 210 mm (30U).';
        $H = max(7.0, min(210.0, $H));
    }
    $need = $deepest + 4.75 + 2.0;
    if ($deepest > 0 && $H < $need - 1e-6) {
        $raised = $mode === 'mm' ? ceil($need * 2) / 2 : ceil($need / 7.0 * 2 - 1e-9) / 2 * 7.0;
        if ($raised > 210.0) {
            $errors[] = 'A ' . cad_to_fmt($deepest) . ' mm deep pocket needs more than the maximum bin height.';
        } else {
            $warnings[] = 'The bin height was raised from ' . cad_to_fmt($H) . ' mm to ' . cad_to_fmt($raised) . ' mm so the deepest pocket (' . cad_to_fmt($deepest) . ' mm) keeps 2 mm of material under it.';
            $H = $raised;
        }
    }
    $s['height_mode'] = $mode;
    $s['height_u'] = $H / 7.0;
    $s['height_mm'] = $H;
    $s['H'] = $H;
    $s['lip'] = cad_to_bool($in, 'lip', true);
    $s['lip_h'] = $s['lip'] ? 4.4 : 0.0;
    $s['top'] = $H + $s['lip_h'];
    $s['foot'] = 4.75;
    $s['floor_under'] = $H - $deepest - 4.75;
    $s['pocket_bottom_z'] = $H - $deepest;

    $s['items'] = $items;
    $s['tool_count'] = count($items);
    $s['outline'] = [];
    $s['scoops'] = [];
    $s['pocket'] = [];
    $s['outline_placed'] = [];
    $s['scoops_placed'] = [];
    $s['fits'] = !$s['violations'];
    $area = 0.0;
    foreach ($items as $it) $area += abs(cad_to_area($it['pocket']));
    $s['pocket_area'] = $area;
    $s['pocket_w'] = $s['pocket_d'] = 0.0;
    $s['outline_w'] = $s['outline_h'] = 0.0;
    $s['density'] = $area / max(1.0, $s['W'] * $s['D']);
    $s['layout'] = [
        'grid_x' => $s['grid_x'], 'grid_y' => $s['grid_y'], 'gap' => $gap,
        'items' => array_map(static function ($it) {
            $o = $it;
            unset($o['pocket'], $o['outline_placed'], $o['scoops_placed'], $o['edge'], $o['pocket_noscoop']);
            return $o;
        }, $items),
    ];
    cad_to_fillet_clamp_multi($s, $warnings);
    cad_to_magnets_multi($in, $s, $errors, $warnings);
    cad_to_magnet_display_multi($s);
    return ['ok' => !$errors, 'errors' => array_values(array_unique($errors)), 'warnings' => $warnings, 'spec' => $s];
}

function cad_to_multi_params(array $s): array {
    return [
        'layout_mode' => 'multi',
        'layout' => $s['layout'],
        'paper' => $s['paper'],
        'pocket_gap' => $s['pocket_gap'],
        'wall_margin' => $s['wall_margin'],
        'clearance' => $s['clearance'],
        'grid_mode' => $s['grid_mode'],
        'grid_x' => $s['grid_x'],
        'grid_y' => $s['grid_y'],
        'height_mode' => $s['height_mode'],
        'height_u' => $s['height_u'],
        'height_mm' => $s['height_mm'],
        'lip' => $s['lip'],
        'image' => $s['image'],
        'detail' => $s['detail'],
        'pocket_top_radius' => $s['pocket_top_radius'] ?? 0.0,
        'pocket_floor_radius' => $s['pocket_floor_radius'] ?? 0.0,
        'scoop_shape' => $s['scoop_shape'] ?? 'straight',
        'magnet_mode' => $s['magnet_mode'] ?? 'glue',
        'magnet_clearance' => $s['magnet_clearance'] ?? 0.25,
    ];
}

function cad_to_multi_script(array $s): array {
    $bin = cad_to_bin_spec($s);
    $cmds = cad_bin_script($bin);
    $mm = 'cad_bin_mm';
    $body = 'Bin';
    $add = static function (string $c, array|stdClass $p) use (&$cmds): void {
        $cmds[] = ['command' => $c, 'params' => ($p === [] ? new stdClass() : $p)];
    };
    $add('parameters.add', ['name' => 'pocket_gap', 'expression' => $mm((float)$s['pocket_gap']), 'unit' => 'mm']);
    $add('parameters.add', ['name' => 'tool_count', 'expression' => (string)count($s['items']), 'unit' => '']);
    if ((float)($s['pocket_top_radius_used'] ?? 0) > 0.01 || (float)($s['pocket_floor_radius_used'] ?? 0) > 0.01) {
        $add('parameters.add', ['name' => 'pocket_top_radius', 'expression' => $mm((float)($s['pocket_top_radius_used'] ?? 0)), 'unit' => 'mm']);
        $add('parameters.add', ['name' => 'pocket_floor_radius', 'expression' => $mm((float)($s['pocket_floor_radius_used'] ?? 0)), 'unit' => 'mm']);
    }
    $wall = (float)$bin['wall'];
    $floorZ = (float)$bin['floor_z'];
    $W = (float)$bin['W'];
    $D = (float)$bin['D'];
    $H = (float)$s['H'];
    $add('sketch.create', ['plane' => 'XY', 'name' => 'OutlineFill', 'offset' => $mm($floorZ - 0.01)]);
    $add('sketch.rectangle.rounded', [
        'p0' => [$mm(-$W / 2 + $wall - 0.01), $mm(-$D / 2 + $wall - 0.01)],
        'p1' => [$mm($W / 2 - $wall + 0.01), $mm($D / 2 - $wall + 0.01)],
        'radius' => $mm(max(0.4, 3.75 - $wall)),
    ]);
    $add('sketch.finish', new stdClass());
    $add('solid.extrude', ['distance' => $mm($H - $floorZ + 0.01), 'operation' => 'join', 'targets' => [$body], 'name' => 'OutlineFill']);
    foreach ($s['items'] as $k => $it) {
        $zb = $H - (float)$it['depth'];
        $name = 'ToolPocket' . ($k + 1);
        // Top fillet of a shallow pocket is limited by its own depth minus the floor fillet.
        $rf = (float)($s['pocket_floor_radius_used'] ?? 0.0);
        $rt = min((float)($s['pocket_top_radius_used'] ?? 0.0), max(0.0, (float)$it['depth'] - $rf));
        cad_to_scoop_pocket($s, $it['pocket_noscoop'] ?? [], $it['pocket'], $it['scoops_placed'] ?? [], $zb, (float)$it['depth'], $rt, $rf, $name, $add);
    }
    cad_to_magnet_cuts($s, $add);
    return $cmds;
}

function cad_to_multi_names(array $s): array {
    $grid = $s['grid_x'] . 'x' . $s['grid_y'];
    $n = count($s['items']);
    $slug = 'tool-outline-bin-' . $grid . '-' . $n . 'tools';
    $title = 'Tool Outline Bin ' . $grid . ' ' . $n . ' tools';
    $list = implode(', ', array_map(static fn($it) => $it['name'], $s['items']));
    $msg = 'Generate multi-tool outline bin: ' . $grid . ' grid, ' . $n . ' pockets, ' . cad_to_fmt((float)$s['height_u']) . 'U (' . cad_to_fmt((float)$s['H']) . ' mm), '
        . 'deepest pocket ' . cad_to_fmt((float)$s['pocket_depth']) . ' mm, ' . cad_to_fmt((float)$s['pocket_gap']) . ' mm between pockets, '
        . ($s['lip'] ? 'stacking lip' : 'no stacking lip') . ($list !== '' ? '; ' . $list : '');
    return ['slug' => $slug, 'title' => $title, 'message' => mb_substr($msg, 0, 200)];
}

function cad_to_multi_description(array $s): string {
    $list = implode(', ', array_map(static fn($it) => $it['name'] . ' (' . cad_to_fmt((float)$it['depth']) . ' mm deep)', $s['items']));
    return 'Gridfinity ' . $s['grid_x'] . ' × ' . $s['grid_y'] . ' bin with ' . count($s['items']) . ' pockets traced from tool photos, generated by the CAD Repo Tool Outline Generator. '
        . 'Tools: ' . $list . '. Minimum wall ' . cad_to_fmt((float)$s['pocket_gap']) . ' mm between pockets and ' . cad_to_fmt((float)$s['wall_margin']) . ' mm to the bin edge. '
        . 'Bin height ' . cad_to_fmt((float)$s['height_u']) . 'U (' . cad_to_fmt((float)$s['H']) . ' mm), ' . cad_to_fmt((float)$s['floor_under']) . ' mm of material under the deepest pocket above the feet. '
        . ($s['lip'] ? 'Stacking lip.' : 'No stacking lip.');
}

function cad_to_multi_rows(array $s): array {
    $rows = [];
    $rows[] = ['Layout', 'Multi-tool, ' . count($s['items']) . ' pocket' . (count($s['items']) === 1 ? '' : 's')];
    $rows[] = ['Grid', $s['grid_x'] . ' × ' . $s['grid_y'] . ' (' . cad_to_fmt((float)$s['W']) . ' × ' . cad_to_fmt((float)$s['D']) . ' mm)' . ($s['grid_mode'] === 'manual' ? ', locked' : ', auto')];
    foreach ($s['items'] as $it) {
        $rows[] = [$it['name'], cad_to_fmt((float)$it['depth']) . ' mm deep, ' . cad_to_fmt((float)$it['clearance'], 2) . ' mm clearance, at (' . cad_to_fmt((float)$it['x']) . ', ' . cad_to_fmt((float)$it['y']) . ') mm, ' . cad_to_fmt((float)$it['rot'], 1) . '°' . ($it['flip'] ? ', flipped' : '') . ($it['pinned'] ? ', pinned' : '')];
    }
    $rows[] = ['Wall between pockets', cad_to_fmt((float)$s['pocket_gap']) . ' mm minimum' . ($s['min_gap_found'] !== null ? '; smallest ' . cad_to_fmt((float)$s['min_gap_found'], 2) . ' mm' : '')];
    $rows[] = ['Wall to bin edge', cad_to_fmt((float)$s['wall_margin']) . ' mm minimum' . ($s['min_edge_found'] !== null ? '; smallest ' . cad_to_fmt((float)$s['min_edge_found'], 2) . ' mm' : '')];
    $rows[] = ['Deepest pocket', cad_to_fmt((float)$s['pocket_depth']) . ' mm'];
    $rows[] = ['Pocket top edge radius', cad_to_fillet_row((float)($s['pocket_top_radius'] ?? 0), (float)($s['pocket_top_radius_used'] ?? 0))];
    $rows[] = ['Pocket floor fillet radius', (float)($s['pocket_floor_radius'] ?? 0) > 0 ? cad_to_fmt((float)$s['pocket_floor_radius'], 2) . ' mm' : 'off'];
    $rows[] = ['Scoop shape', cad_to_scoop_shape_row($s)];
    $rows[] = ['Pocket area share', cad_to_fmt(100 * (float)$s['density']) . ' % of the bin footprint'];
    $rows[] = ['Height', cad_to_fmt((float)$s['height_u']) . 'U (' . cad_to_fmt((float)$s['H']) . ' mm)' . ($s['lip'] ? ' + 4.4 mm stacking lip' : ', no stacking lip')];
    $rows[] = ['Material under deepest pocket', cad_to_fmt((float)$s['floor_under']) . ' mm above the feet'];
    foreach (cad_to_magnet_rows($s) as $row) $rows[] = $row;
    return $rows;
}

function cad_to_multi_svg(array $s): string {
    $W = (float)$s['W']; $D = (float)$s['D'];
    $pad = 6;
    $vb = (-$W / 2 - $pad) . ' ' . (-$D / 2 - $pad) . ' ' . ($W + 2 * $pad) . ' ' . ($D + 2 * $pad);
    $h = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="' . $vb . '" style="width:100%;height:auto;background:#fff;border:1px solid #ddd" role="img" aria-label="Top view of the multi-tool outline bin">';
    $h .= '<g transform="scale(1,-1)">';
    $r = 3.75;
    $x0 = -$W / 2; $y0 = -$D / 2; $x1 = $W / 2; $y1 = $D / 2;
    $h .= '<path d="M' . ($x0 + $r) . ',' . $y0 . ' H' . ($x1 - $r) . ' A' . $r . ',' . $r . ' 0 0 0 ' . $x1 . ',' . ($y0 + $r) . ' V' . ($y1 - $r) . ' A' . $r . ',' . $r . ' 0 0 0 ' . ($x1 - $r) . ',' . $y1 . ' H' . ($x0 + $r) . ' A' . $r . ',' . $r . ' 0 0 0 ' . $x0 . ',' . ($y1 - $r) . ' V' . ($y0 + $r) . ' A' . $r . ',' . $r . ' 0 0 0 ' . ($x0 + $r) . ',' . $y0 . ' Z" fill="#e5e7eb" stroke="#374151" stroke-width="0.5"/>';
    $path = static function (array $pts): string {
        if (!$pts) return '';
        $d = '';
        foreach ($pts as $i => $p) $d .= ($i ? ' L' : 'M') . round($p[0], 3) . ',' . round($p[1], 3);
        return $d . ' Z';
    };
    if (empty($s['items'])) {
        $h .= '<text x="0" y="0" transform="scale(1,-1)" font-size="5" text-anchor="middle" fill="#6b7280">No tools placed yet</text>';
    }
    foreach ($s['items'] ?? [] as $it) {
        $bad = ($it['edge'] ?? 99) < $s['wall_margin'] - 0.05;
        $h .= '<path d="' . $path($it['pocket']) . '" fill="' . ($bad ? '#fecaca' : '#bfdbfe') . '" stroke="' . ($bad ? '#dc2626' : '#1d4ed8') . '" stroke-width="0.5"/>';
        $h .= '<path d="' . $path($it['outline_placed']) . '" fill="none" stroke="#111827" stroke-width="0.4" stroke-dasharray="1.5 1"/>';
        $h .= '<text x="' . round((float)$it['x'], 2) . '" y="' . round(-(float)$it['y'], 2) . '" transform="scale(1,-1)" font-size="4" text-anchor="middle" fill="#1f2937">' . cad_h((string)$it['name']) . '</text>';
    }
    $h .= cad_to_svg_magnets($s['magnets_placed'] ?? []);
    $h .= cad_to_svg_magnets($s['magnets_display'] ?? []);
    $h .= '</g></svg>';
    return $h;
}

/** Library magnets for layout items whose saved magnet list is empty. Shown in the top view only; they are not cut. */
function cad_to_magnet_display_multi(array &$s): void {
    $out = [];
    foreach ($s['items'] ?? [] as $it) {
        if (!empty($it['magnets']) || empty($it['tool_id']) || !cad_to_library_id_ok((string)$it['tool_id'])) continue;
        $libDoc = cad_to_library_read((string)$it['tool_id']);
        if (!is_array($libDoc) || empty($libDoc['magnets']) || !is_array($libDoc['magnets'])) continue;
        $errs = [];
        $mags = cad_to_clean_magnets($libDoc['magnets'], $errs, (string)$it['name']);
        $outline = $libDoc['outline'] ?? [];
        if (is_string($outline)) $outline = json_decode($outline, true) ?: [];
        $cx = 0.0; $cy = 0.0;
        if (count($outline) >= 3) {
            [$bx0, $by0, $bx1, $by1] = cad_to_bbox($outline);
            $cx = ($bx0 + $bx1) / 2; $cy = ($by0 + $by1) / 2;
        }
        foreach ($mags as $m) {
            $m['x'] = (float)$m['x'] - $cx;
            $m['y'] = (float)$m['y'] - $cy;
            $q = cad_to_place_point([$m['x'], $m['y']], $it);
            $rot = (float)($m['rot'] ?? 0);
            $ang = !empty($it['flip']) ? $rot : -$rot;
            $m['x'] = $q[0];
            $m['y'] = $q[1];
            $m['rot'] = round($ang + (float)$it['rot'], 2);
            $m['display_only'] = true;
            $out[] = $m;
        }
    }
    $s['magnets_display'] = $out;
}
