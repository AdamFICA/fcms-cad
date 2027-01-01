<?php
/**
 * Design revisions.
 *
 * Each project keeps a "revisions" array in project.json. Every entry records a
 * named revision (Rev A, Rev B, ...) and the designs-repo commit that holds that
 * revision's files. Each revision is also marked with an annotated Git tag
 * "<slug>/rev-<label>" pointing at that commit, so a revision can be fetched
 * with e.g.  git show milwaukee-2235-20-gridfinity/rev-A:<path>.
 *
 * Files of a revision are read with "git show <commit>:<path>" (or served from
 * the working tree when the revision is the current state). STL files are not
 * stored in the designs repo, so a revision's STL is exported on demand from the
 * revision's source with solidcraft-cli and cached under exports/.revisions/.
 */

const CAD_REV_LABEL_RE = '/^[A-Z]{1,3}$/';
const CAD_REV_PATH_RE = '#^[A-Za-z0-9_][A-Za-z0-9._ -]*(/[A-Za-z0-9_][A-Za-z0-9._ -]*)*$#';

/** Run git in the designs repo, retrying briefly when another process holds the index lock. */
function cad_rev_git(array $args): array {
    $r = ['code' => 1, 'stdout' => '', 'stderr' => ''];
    for ($i = 0; $i < 12; $i++) {
        $r = cad_git($args);
        if ($r['code'] === 0 || !str_contains($r['stderr'], '.lock')) {
            return $r;
        }
        usleep(400000);
    }
    return $r;
}

function cad_rev_label_ok(string $label): bool {
    return (bool)preg_match(CAD_REV_LABEL_RE, $label);
}

function cad_rev_path_ok(string $path): bool {
    return $path !== '' && strlen($path) <= 300 && !str_contains($path, '..') && (bool)preg_match(CAD_REV_PATH_RE, $path);
}

function cad_rev_norm_label(mixed $v): string {
    if (!is_string($v)) {
        return '';
    }
    $v = strtoupper(trim($v));
    $v = preg_replace('/^(REV|REVISION)\s*\.?\s*/', '', $v) ?? $v;
    return cad_rev_label_ok($v) ? $v : '';
}

/** Letters A..Z, AA.. like spreadsheet columns. */
function cad_rev_label_index(string $label): int {
    $n = 0;
    foreach (str_split($label) as $c) {
        $n = $n * 26 + (ord($c) - 64);
    }
    return $n;
}

function cad_rev_index_label(int $n): string {
    $s = '';
    while ($n > 0) {
        $n--;
        $s = chr(65 + ($n % 26)) . $s;
        $n = intdiv($n, 26);
    }
    return $s;
}

function cad_rev_can_manage(string $slug, ?array $user = null): bool {
    return cad_can_manage_visibility($slug, $user);
}

/** Stored revisions, validated and sorted oldest first. */
function cad_revisions(string $slug, ?array $meta = null): array {
    $meta ??= cad_project_meta($slug);
    $raw = $meta['revisions'] ?? [];
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    $seen = [];
    foreach ($raw as $r) {
        if (!is_array($r)) {
            continue;
        }
        $label = cad_rev_norm_label($r['label'] ?? '');
        $commit = strtolower(trim((string)($r['commit'] ?? '')));
        if ($label === '' || isset($seen[$label]) || !preg_match('/^[0-9a-f]{7,40}$/', $commit)) {
            continue;
        }
        $seen[$label] = true;
        $out[] = [
            'label' => $label,
            'commit' => $commit,
            'date' => is_scalar($r['date'] ?? null) ? (string)$r['date'] : '',
            'author' => is_scalar($r['author'] ?? null) ? (string)$r['author'] : '',
            'summary' => is_scalar($r['summary'] ?? null) ? (string)$r['summary'] : '',
            'notes' => is_scalar($r['notes'] ?? null) ? (string)$r['notes'] : '',
            'print_status' => is_scalar($r['print_status'] ?? null) ? (string)$r['print_status'] : '',
            'auto' => !empty($r['auto']),
            'notes_updated_at' => is_scalar($r['notes_updated_at'] ?? null) ? (string)$r['notes_updated_at'] : '',
            'notes_updated_by' => is_scalar($r['notes_updated_by'] ?? null) ? (string)$r['notes_updated_by'] : '',
        ];
    }
    usort($out, fn($a, $b) => cad_rev_label_index($a['label']) <=> cad_rev_label_index($b['label']));
    return $out;
}

function cad_revision_find(string $slug, string $label, ?array $revs = null): ?array {
    $label = cad_rev_norm_label($label);
    if ($label === '') {
        return null;
    }
    foreach ($revs ?? cad_revisions($slug) as $r) {
        if ($r['label'] === $label) {
            return $r;
        }
    }
    return null;
}

function cad_revision_next_label(array $revs): string {
    $max = 0;
    foreach ($revs as $r) {
        $max = max($max, cad_rev_label_index($r['label']));
    }
    return cad_rev_index_label($max + 1);
}

/** Full hash of a commit that exists in the designs repo, or ''. */
function cad_rev_full_commit(string $commit): string {
    if (!preg_match('/^[0-9a-f]{7,40}$/', $commit)) {
        return '';
    }
    $r = cad_git(['rev-parse', '--verify', '--quiet', $commit . '^{commit}']);
    $h = trim($r['stdout']);
    return $r['code'] === 0 && preg_match('/^[0-9a-f]{40}$/', $h) ? $h : '';
}

function cad_rev_head(): string {
    $r = cad_git(['rev-parse', '--verify', '--quiet', 'HEAD']);
    $h = trim($r['stdout']);
    return preg_match('/^[0-9a-f]{40}$/', $h) ? $h : '';
}

function cad_rev_short(string $commit): string {
    $r = cad_git(['rev-parse', '--short', $commit]);
    $h = trim($r['stdout']);
    return preg_match('/^[0-9a-f]{4,40}$/', $h) ? $h : substr($commit, 0, 7);
}

function cad_rev_commit_date(string $commit): string {
    $r = cad_git(['show', '-s', '--format=%cI', $commit]);
    $d = trim($r['stdout']);
    $t = $d !== '' ? strtotime($d) : false;
    return $t !== false ? gmdate('Y-m-d\TH:i:s\Z', $t) : gmdate('Y-m-d\TH:i:s\Z');
}

/** Latest commit that touched the project folder. */
function cad_rev_project_head(string $slug): string {
    $r = cad_git(['log', '-1', '--format=%H', '--', $slug]);
    $h = trim($r['stdout']);
    return preg_match('/^[0-9a-f]{40}$/', $h) ? $h : '';
}

function cad_rev_dirty(string $slug): bool {
    $r = cad_git(['status', '--porcelain', '--untracked-files=all', '--', $slug]);
    return trim($r['stdout']) !== '';
}

function cad_rev_identity(array $user): array {
    $name = trim((string)($user['name'] ?? ''));
    if ($name === '') {
        $name = trim((string)($user['login'] ?? 'cad'));
    }
    $login = preg_replace('/[^A-Za-z0-9._-]+/', '', (string)($user['login'] ?? 'cad')) ?: 'cad';
    return ['-c', 'user.name=' . $name, '-c', 'user.email=' . $login . '@fcms.local'];
}

function cad_rev_commit_paths(array $rels, string $message, array $user): array {
    $add = cad_rev_git(array_merge(['add', '-A', '--'], $rels));
    if ($add['code'] !== 0) {
        return $add;
    }
    return cad_rev_git(array_merge(cad_rev_identity($user), ['commit', '-m', $message, '--'], $rels));
}

function cad_rev_tag_name(string $slug, string $label): string {
    return $slug . '/rev-' . $label;
}

/** Create or move the annotated tag for a revision. */
function cad_rev_tag(string $slug, string $label, string $commit, array $user, string $summary, bool $force = false): bool {
    $tag = cad_rev_tag_name($slug, $label);
    $msg = 'Rev ' . $label . ' of ' . $slug . ($summary !== '' ? ': ' . $summary : '');
    $args = array_merge(cad_rev_identity($user), ['tag', '-a']);
    if ($force) {
        $args[] = '-f';
    }
    $args = array_merge($args, ['-m', $msg, $tag, $commit]);
    $r = cad_rev_git($args);
    return $r['code'] === 0;
}

function cad_rev_tag_commit(string $slug, string $label): string {
    $r = cad_git(['rev-parse', '--verify', '--quiet', 'refs/tags/' . cad_rev_tag_name($slug, $label) . '^{commit}']);
    $h = trim($r['stdout']);
    return preg_match('/^[0-9a-f]{40}$/', $h) ? $h : '';
}

function cad_rev_write(string $slug, array $revs): bool {
    $meta = cad_project_meta($slug);
    usort($revs, fn($a, $b) => cad_rev_label_index($a['label']) <=> cad_rev_label_index($b['label']));
    // cad_revisions() normalizes entries; keep extra per-revision keys (e.g. solidcraft_version)
    // from the stored document so rewriting revisions does not drop them.
    $stored = [];
    $rawDoc = cad_sc_raw_meta($slug);
    foreach ((array)($rawDoc['revisions'] ?? []) as $r) {
        if (is_array($r)) {
            $stored[cad_rev_norm_label($r['label'] ?? '')] = $r;
        }
    }
    $out = [];
    foreach (array_values($revs) as $r) {
        $extra = $stored[$r['label'] ?? ''] ?? [];
        foreach ($extra as $k => $v) {
            if (!array_key_exists($k, $r)) {
                $r[$k] = $v;
            }
        }
        $out[] = $r;
    }
    $meta['revisions'] = $out;
    return cad_project_meta_write($slug, $meta);
}

/** Record the running SolidCraft version on one revision entry (raw document write). */
function cad_rev_stamp_solidcraft(string $slug, string $label): void {
    try {
        $v = cad_solidcraft_version();
        $doc = cad_sc_raw_meta($slug);
        if ($v === '' || $doc === null || !is_array($doc['revisions'] ?? null)) {
            return;
        }
        $changed = false;
        foreach ($doc['revisions'] as &$r) {
            if (is_array($r) && cad_rev_norm_label($r['label'] ?? '') === $label && !isset($r['solidcraft_version'])) {
                $r['solidcraft_version'] = $v;
                $changed = true;
            }
        }
        unset($r);
        if ($changed) {
            cad_sc_raw_meta_write($slug, $doc);
        }
    } catch (Throwable $e) {
    }
}

function cad_rev_clean_text(mixed $v, int $max): string {
    if (!is_string($v)) {
        return '';
    }
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    $v = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', '', $v) ?? '';
    return mb_substr(trim($v), 0, $max);
}

/**
 * Record a revision of the project's current state.
 * Returns [ok, message].
 */
function cad_revision_create(string $slug, array $user, string $label, string $summary, string $notes, string $printStatus = '', bool $auto = false, bool $generatorSave = false): array {
    if (!cad_slug_ok($slug) || !is_dir(CAD_DESIGNS . '/' . $slug)) {
        return [false, 'Project not found.'];
    }
    $revs = cad_revisions($slug);
    if ($label === '' || !$revs) {
        // The first revision of a project is always Rev A.
        $label = $revs ? cad_revision_next_label($revs) : 'A';
    }
    if (!cad_rev_label_ok($label)) {
        return [false, 'Revision label must be one to three letters, such as A, B or C.'];
    }
    foreach ($revs as $r) {
        if ($r['label'] === $label) {
            return [false, 'Rev ' . $label . ' already exists.'];
        }
        if (cad_rev_label_index($r['label']) > cad_rev_label_index($label)) {
            return [false, 'Rev ' . $label . ' comes before the existing Rev ' . $r['label'] . '. Use ' . cad_revision_next_label($revs) . ' or a later label.'];
        }
    }
    if ($summary === '') {
        $summary = $revs ? 'Rev ' . $label : 'Initial revision';
    }
    // Uncommitted changes in this project become part of the revision snapshot.
    if (cad_rev_dirty($slug)) {
        $c = cad_rev_commit_paths([$slug], 'Snapshot ' . $slug . ' for Rev ' . $label, $user);
        if ($c['code'] !== 0 && !str_contains($c['stdout'] . $c['stderr'], 'nothing to commit')) {
            return [false, 'Could not commit the current project state: ' . trim($c['stderr'] . ' ' . $c['stdout'])];
        }
    }
    $commit = cad_rev_project_head($slug);
    if ($commit === '') {
        $commit = cad_rev_head();
    }
    if ($commit === '') {
        return [false, 'The project has no Git commit to record.'];
    }
    $entry = [
        'label' => $label,
        'commit' => $commit,
        'date' => gmdate('Y-m-d\TH:i:s\Z'),
        'author' => cad_user_display_name($user),
        'summary' => $summary,
        'notes' => $notes,
        'print_status' => $printStatus,
        'auto' => $auto,
        'generator_save' => $generatorSave,
    ];
    $revs[] = $entry;
    if (!cad_rev_write($slug, $revs)) {
        return [false, 'Could not write project.json.'];
    }
    cad_rev_stamp_solidcraft($slug, $label);
    $c = cad_rev_commit_paths([$slug . '/project.json'], 'Record Rev ' . $label . ' of ' . $slug . ': ' . $summary, $user);
    if ($c['code'] !== 0 && !str_contains($c['stdout'] . $c['stderr'], 'nothing to commit')) {
        return [false, 'Rev ' . $label . ' was written, but the Git commit failed: ' . trim($c['stderr'] . ' ' . $c['stdout'])];
    }
    cad_rev_tag($slug, $label, $commit, $user, $summary, true);
    return [true, 'Saved Rev ' . $label . ' of ' . $slug . '.'];
}

/**
 * New projects start as Rev A. Called after the creating commit (and thumbnail).
 * Never throws and never blocks the save.
 */
function cad_revision_auto_initial(string $slug, array $user): void {
    try {
        if (!cad_slug_ok($slug) || !is_dir(CAD_DESIGNS . '/' . $slug)) {
            return;
        }
        if (cad_revisions($slug)) {
            return;
        }
        cad_revision_create($slug, $user, 'A', 'Initial revision', '', '', true);
    } catch (Throwable $e) {
        // Revision bookkeeping must not break project creation.
    }
}

/**
 * After the automatic thumbnail commit of a freshly created project, move its
 * automatic Rev A forward so the revision includes the thumbnail.
 */
function cad_revision_absorb_thumbnail(string $slug, array $user): void {
    try {
        $revs = cad_revisions($slug);
        if (count($revs) !== 1 || $revs[0]['label'] !== 'A' || empty($revs[0]['auto'])) {
            return;
        }
        $from = cad_rev_full_commit($revs[0]['commit']);
        $to = cad_rev_project_head($slug);
        if ($from === '' || $to === '' || $from === $to || cad_rev_dirty($slug)) {
            return;
        }
        $anc = cad_git(['merge-base', '--is-ancestor', $from, $to]);
        if ($anc['code'] !== 0) {
            return;
        }
        $d = cad_git(['diff', '--name-only', $from, $to]);
        foreach (explode("\n", trim($d['stdout'])) as $f) {
            $f = trim($f);
            if ($f === '') {
                continue;
            }
            if (!str_starts_with($f, $slug . '/')) {
                continue; // other projects
            }
            $rel = substr($f, strlen($slug) + 1);
            if ($rel !== 'project.json' && !str_starts_with($rel, 'photos/')) {
                return; // a real design change happened: keep Rev A where it is
            }
        }
        // Only the thumbnail (and revision metadata) changed: Rev A is the state with its thumbnail.
        $revs[0]['commit'] = $to;
        if (!cad_rev_write($slug, $revs)) {
            return;
        }
        cad_rev_commit_paths([$slug . '/project.json'], 'Point Rev A of ' . $slug . ' at its thumbnail commit', $user);
        cad_rev_tag($slug, 'A', $to, $user, $revs[0]['summary'], true);
    } catch (Throwable $e) {
    }
}

/** Edit summary, notes and print/test status of an existing revision. */
function cad_revision_edit(string $slug, array $user, string $label, string $summary, string $notes, string $printStatus): array {
    $revs = cad_revisions($slug);
    $label = cad_rev_norm_label($label);
    $found = false;
    foreach ($revs as &$r) {
        if ($r['label'] === $label) {
            $r['summary'] = $summary !== '' ? $summary : $r['summary'];
            $r['notes'] = $notes;
            $r['print_status'] = $printStatus;
            $r['notes_updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
            $r['notes_updated_by'] = cad_user_display_name($user);
            $found = true;
        }
    }
    unset($r);
    if (!$found) {
        return [false, 'Revision not found.'];
    }
    if (!cad_rev_write($slug, $revs)) {
        return [false, 'Could not write project.json.'];
    }
    $c = cad_rev_commit_paths([$slug . '/project.json'], 'Update notes for Rev ' . $label . ' of ' . $slug, $user);
    if ($c['code'] !== 0 && !str_contains($c['stdout'] . $c['stderr'], 'nothing to commit')) {
        return [false, 'Notes saved, but the Git commit failed: ' . trim($c['stderr'] . ' ' . $c['stdout'])];
    }
    return [true, 'Updated notes for Rev ' . $label . '.'];
}

// ---------------------------------------------------------------- files

/** Files of the project at a commit: [relpath => size]. relpath is relative to the project folder. */
function cad_rev_tree(string $slug, string $commit): array {
    $full = cad_rev_full_commit($commit);
    if ($full === '') {
        return [];
    }
    $r = cad_git(['ls-tree', '-r', '-l', '-z', '--full-tree', $full, '--', $slug . '/']);
    if ($r['code'] !== 0) {
        return [];
    }
    $out = [];
    foreach (explode("\0", $r['stdout']) as $line) {
        if ($line === '' || !preg_match('/^(\d+) (\w+) ([0-9a-f]+)\s+(-|\d+)\t(.*)$/s', $line, $m)) {
            continue;
        }
        if ($m[2] !== 'blob') {
            continue;
        }
        $path = cad_git_unquote_path($m[5]);
        if (!str_starts_with($path, $slug . '/')) {
            continue;
        }
        $rel = substr($path, strlen($slug) + 1);
        $out[$rel] = $m[4] === '-' ? 0 : (int)$m[4];
    }
    ksort($out);
    return $out;
}

/** True when the working tree of the project is identical to the commit (revision is the current state). */
function cad_rev_is_current_tree(string $slug, string $commit): bool {
    $full = cad_rev_full_commit($commit);
    if ($full === '' || cad_rev_dirty($slug)) {
        return false;
    }
    $r = cad_git(['diff', '--quiet', $full, '--', $slug]);
    return $r['code'] === 0;
}

/** Read one file of the project at a commit. Returns null when missing. */
function cad_rev_read(string $slug, string $commit, string $rel): ?string {
    if (!cad_slug_ok($slug) || !cad_rev_path_ok($rel)) {
        return null;
    }
    $tree = cad_rev_tree($slug, $commit);
    if (!array_key_exists($rel, $tree)) {
        return null;
    }
    $full = cad_rev_full_commit($commit);
    $r = cad_git(['show', $full . ':' . $slug . '/' . $rel]);
    return $r['code'] === 0 ? $r['stdout'] : null;
}

function cad_rev_kind(string $rel): string {
    $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
    if (str_starts_with($rel, 'photos/')) {
        return 'photo';
    }
    if (str_starts_with($rel, 'print-files/')) {
        return 'print';
    }
    return match ($ext) {
        'json' => strtolower($rel) === 'project.json' ? 'metadata' : 'source',
        'sc' => 'source',
        'stl' => 'stl',
        'step', 'stp' => 'step',
        '3mf' => 'print',
        'py', 'sh' => 'script',
        'md', 'txt' => 'document',
        'pdf' => 'pdf',
        'png', 'jpg', 'jpeg', 'webp' => 'image',
        default => 'other',
    };
}

/**
 * True when a root file of a revision snapshot is a SolidCraft design. Every .sc counts;
 * a .json counts only when its content at that commit is a design document (cad_json_is_design),
 * so generator-params.json and similar settings files are left out.
 * $commit '' means the current working copy (used when only the file names matter).
 */
function cad_rev_source_is_design(string $slug, string $commit, string $rel): bool {
    $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
    if ($ext === 'sc') {
        return true;
    }
    if ($ext !== 'json' || strtolower($rel) === 'project.json') {
        return false;
    }
    if ($commit === '' || $slug === '') {
        // No snapshot given: fall back to the working copy when the file is still there.
        $path = $slug !== '' ? CAD_DESIGNS . '/' . $slug . '/' . $rel : '';
        if ($path !== '' && is_file($path)) {
            return cad_path_is_design($path);
        }
        return !preg_match('/(^|[-_])params\.json$/', strtolower($rel));
    }
    $full = cad_rev_full_commit($commit);
    if ($full === '') {
        return false;
    }
    $r = cad_git(['show', $full . ':' . $slug . '/' . $rel]);
    return $r['code'] === 0 && cad_json_is_design($r['stdout']);
}

/** Design sources (root .json/.sc that are real SolidCraft designs) at a revision. */
function cad_rev_sources(string $slug, array $tree, string $commit = ''): array {
    $out = [];
    foreach ($tree as $rel => $size) {
        if (!str_contains($rel, '/') && preg_match('/\.(json|sc)$/i', $rel) && strtolower($rel) !== 'project.json'
            && cad_rev_source_is_design($slug, $commit, $rel)) {
            $out[] = $rel;
        }
    }
    return $out;
}

function cad_rev_cache_dir(string $slug, string $commit): string {
    return CAD_EXPORTS . '/.revisions/' . $slug . '/' . substr($commit, 0, 12);
}

/**
 * STL files available for a revision: stored ones plus one generated per design source.
 * @return list<array{name:string, rel:string, generated:bool, source:string}>
 */
function cad_rev_stls(string $slug, array $tree, string $commit = ''): array {
    $out = [];
    $have = [];
    foreach ($tree as $rel => $size) {
        if (str_ends_with(strtolower($rel), '.stl') && cad_rev_path_ok($rel)) {
            $out[] = ['name' => $rel, 'rel' => $rel, 'generated' => false, 'source' => ''];
            $have[strtolower(pathinfo($rel, PATHINFO_FILENAME))] = true;
        }
    }
    $bases = [];
    foreach (cad_rev_sources($slug, $tree, $commit) as $src) {
        $base = pathinfo($src, PATHINFO_FILENAME);
        $ext = strtolower(pathinfo($src, PATHINFO_EXTENSION));
        // Prefer the .json source when both .json and .sc exist.
        if (!isset($bases[$base]) || $ext === 'json') {
            $bases[$base] = $src;
        }
    }
    ksort($bases);
    foreach ($bases as $base => $src) {
        if (isset($have[strtolower($base)])) {
            continue;
        }
        $out[] = ['name' => $base . '.stl', 'rel' => $base . '.stl', 'generated' => true, 'source' => $src];
    }
    return $out;
}

/** Build (or reuse) the STL of a design source at a revision. Returns the cached path or null. */
function cad_rev_build_stl(string $slug, string $commit, string $stlName): ?string {
    $full = cad_rev_full_commit($commit);
    if ($full === '' || !cad_rev_path_ok($stlName) || str_contains($stlName, '/') || !str_ends_with(strtolower($stlName), '.stl')) {
        return null;
    }
    $tree = cad_rev_tree($slug, $full);
    $source = '';
    foreach (cad_rev_stls($slug, $tree, $full) as $s) {
        if ($s['generated'] && $s['rel'] === $stlName) {
            $source = $s['source'];
        }
    }
    if ($source === '') {
        return null;
    }
    $dir = cad_rev_cache_dir($slug, $full);
    $stl = $dir . '/' . $stlName;
    if (is_file($stl) && filesize($stl) > 84) {
        return $stl;
    }
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return null;
    }
    $srcDir = $dir . '/src';
    if (!is_dir($srcDir) && !@mkdir($srcDir, 0775, true) && !is_dir($srcDir)) {
        return null;
    }
    // Restore every root-level file of the revision so generators/scripts next to the source are present.
    foreach ($tree as $rel => $size) {
        if (str_contains($rel, '/') || $size > 50 * 1048576) {
            continue;
        }
        $data = cad_rev_read($slug, $full, $rel);
        if ($data !== null) {
            file_put_contents($srcDir . '/' . $rel, $data);
        }
    }
    $src = $srcDir . '/' . $source;
    if (!is_file($src)) {
        return null;
    }
    $tmp = $dir . '/.' . $stlName . '.' . bin2hex(random_bytes(4)) . '.stl';
    $run = cad_proc([CAD_CLI, 'run', $src, '--out', $tmp], $srcDir, CAD_BUILD_TIMEOUT);
    if ($run['code'] !== 0 || !is_file($tmp) || filesize($tmp) <= 84) {
        @unlink($tmp);
        return null;
    }
    rename($tmp, $stl);
    return $stl;
}

/** Thumbnail image for a revision: generated CAD thumbnail first, then the first photo. */
function cad_rev_thumb(string $slug, array $tree): string {
    $photos = [];
    foreach ($tree as $rel => $size) {
        if (str_starts_with($rel, 'photos/') && preg_match('/\.(png|jpe?g|webp)$/i', $rel)) {
            $photos[] = $rel;
        }
    }
    foreach ($photos as $p) {
        if (str_contains(strtolower($p), 'thumbnail')) {
            return $p;
        }
    }
    foreach ($photos as $p) {
        if (str_contains(strtolower($p), 'preview')) {
            return $p;
        }
    }
    return $photos[0] ?? '';
}

function cad_rev_file_url(string $slug, string $label, string $rel, bool $inline = false): string {
    $u = '/download?kind=revision&project=' . rawurlencode($slug) . '&rev=' . rawurlencode($label) . '&path=' . rawurlencode($rel);
    if ($inline) {
        $u .= '&inline=1';
    }
    return cad_url($u);
}

// ---------------------------------------------------------------- HTTP

function cad_rev_not_found(string $msg = 'Not found'): never {
    http_response_code(404);
    header('Cache-Control: private, no-store');
    echo $msg;
    exit;
}

/** GET /download?kind=revision&project=<slug>&rev=<label>&path=<rel> */
function cad_revision_download(): void {
    $slug = $_GET['project'] ?? '';
    $label = $_GET['rev'] ?? '';
    $rel = $_GET['path'] ?? '';
    if (!is_string($slug) || !is_string($label) || !is_string($rel) || !cad_slug_ok($slug)) {
        cad_rev_not_found();
    }
    if (!is_dir(CAD_DESIGNS . '/' . $slug) || !cad_can_view_project($slug)) {
        cad_access_not_found();
    }
    $rev = cad_revision_find($slug, $label);
    if ($rev === null) {
        cad_rev_not_found();
    }
    // Optional commit= must name this revision's commit.
    if (isset($_GET['commit'])) {
        $c = $_GET['commit'];
        if (!is_string($c) || !preg_match('/^[0-9a-f]{7,40}$/', $c) || !str_starts_with($rev['commit'], $c) && !str_starts_with(cad_rev_full_commit($rev['commit']), $c)) {
            cad_rev_not_found();
        }
    }
    if (!cad_rev_path_ok($rel)) {
        cad_rev_not_found();
    }
    $commit = cad_rev_full_commit($rev['commit']);
    if ($commit === '') {
        cad_rev_not_found();
    }
    $inline = isset($_GET['inline']) && $_GET['inline'] === '1';
    $tree = cad_rev_tree($slug, $commit);
    $name = basename($rel);
    $prefix = $slug . '-rev-' . $rev['label'] . '-';
    if (($_GET['as'] ?? '') === 'sc') {
        if (str_contains($rel, '/') || !preg_match('/\.json$/i', $rel) || !array_key_exists($rel, $tree)
            || !cad_rev_source_is_design($slug, $commit, $rel)) {
            cad_rev_not_found();
        }
        cad_session_release();
        $built = cad_rev_build_sc($slug, $commit, $tree, $rel);
        cad_session_resume();
        if ($built === null) {
            cad_rev_not_found();
        }
        header('Cache-Control: private, no-store');
        cad_send_sc($built, $prefix . pathinfo($rel, PATHINFO_FILENAME) . '.sc', true);
        exit;
    }
    if (array_key_exists($rel, $tree)) {
        if (str_starts_with($rel, 'photos/') && !preg_match('/\.(png|jpe?g|webp)$/i', $rel)) {
            cad_rev_not_found();
        }
        $data = cad_rev_read($slug, $commit, $rel);
        if ($data === null) {
            cad_rev_not_found();
        }
        $nozzle = cad_nozzle_request($_GET['nozzle'] ?? null);
        $nozzleName = null;
        $convertNozzle = !cad_nozzle_is_default($nozzle);
        if (cad_nozzle_explicit_conversion() && cad_rev_kind($rel) === 'print' && preg_match('/\.3mf$/i', $rel)) {
            if (cad_nozzle_valid($_GET['nozzle'] ?? null) === '') {
                http_response_code(400);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Unknown nozzle setup.';
                exit;
            }
            $actualInfo = cad_print_info_format(cad_print_info_extract(null, $data));
            $convertNozzle = $actualInfo['setup'] !== $nozzle;
        }
        if ($convertNozzle && cad_rev_kind($rel) === 'print' && preg_match('/\.3mf$/i', $rel)) {
            $conv = cad_nozzle_cached_bytes($data, $nozzle);
            if (!$conv['ok']) {
                http_response_code(422);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Could not prepare this print file for that nozzle setup: ' . ($conv['error'] ?? 'unknown error');
                exit;
            }
            $data = (string)file_get_contents($conv['path']);
            $nozzleName = cad_nozzle_explicit_conversion() ? cad_nozzle_conversion_name($name, $nozzle) : cad_nozzle_download_name($name, $nozzle);
        }
        $mime = cad_mime($name);
        if ($inline && !in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            $inline = false;
        }
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (string)strlen($data));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace(['"', '\\'], '', $inline ? $name : $prefix . ($nozzleName ?? $name)) . '"');
        echo $data;
        exit;
    }
    // Generated STL from the revision's source.
    if (!str_contains($rel, '/') && str_ends_with(strtolower($rel), '.stl')) {
        cad_session_release();
        $stl = cad_rev_build_stl($slug, $commit, $rel);
        cad_session_resume();
        if ($stl === null) {
            cad_rev_not_found();
        }
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . (string)filesize($stl));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header('Content-Disposition: attachment; filename="' . $prefix . $name . '"');
        readfile($stl);
        exit;
    }
    cad_rev_not_found();
}

function cad_rev_status_badge(array $rev, bool $isCurrent): string {
    $h = $isCurrent ? '<span class="badge rev-current">Current</span>' : '<span class="badge rev-superseded">Superseded</span>';
    if (trim($rev['print_status']) !== '') {
        $h .= ' <span class="badge rev-print">' . cad_h($rev['print_status']) . '</span>';
    }
    return $h;
}

function cad_rev_commit_link(string $slug, string $commit): string {
    $short = cad_rev_short($commit);
    return '<a class="commit-link" href="' . cad_h(cad_url('/project/' . rawurlencode($slug) . '#commit-' . $short)) . '"><code>' . cad_h($short) . '</code></a>';
}

/** Revisions panel for the project page. */
function cad_revisions_panel(string $slug): string {
    $revs = cad_revisions($slug);
    $manage = cad_rev_can_manage($slug);
    $csrf = cad_h(cad_csrf());
    $newest = $revs ? $revs[count($revs) - 1]['label'] : '';
    $h = '<section class="panel" id="revisions"><div class="panel-head"><h2>Revisions</h2>';
    if ($newest !== '') {
        $h .= '<span class="badge rev-current">Rev ' . cad_h($newest) . '</span>';
    }
    $h .= '</div>';
    if (!$revs) {
        $h .= '<p class="muted">No revisions recorded yet.' . ($manage ? ' Save the current state as Rev A below.' : '') . '</p>';
    } else {
        $h .= '<ol class="rev-list">';
        foreach (array_reverse($revs) as $rev) {
            $label = $rev['label'];
            $isCurrent = $label === $newest;
            $commit = cad_rev_full_commit($rev['commit']);
            $tree = $commit !== '' ? cad_rev_tree($slug, $commit) : [];
            $filesUrl = cad_url('/project/' . rawurlencode($slug) . '/revision/' . rawurlencode($label));
            $h .= '<li class="rev-item' . ($isCurrent ? ' is-current' : '') . '" id="rev-' . cad_h($label) . '">';
            $thumb = $tree ? cad_rev_thumb($slug, $tree) : '';
            if ($thumb !== '') {
                $h .= '<a class="rev-thumb" href="' . cad_h($filesUrl) . '"><img src="' . cad_h(cad_rev_file_url($slug, $label, $thumb, true)) . '" alt="Rev ' . cad_h($label) . ' thumbnail" loading="lazy"></a>';
            }
            $h .= '<div class="rev-body"><div class="rev-head"><strong class="rev-label">Rev ' . cad_h($label) . '</strong> ' . cad_rev_status_badge($rev, $isCurrent) . '</div>';
            $bits = [];
            if ($rev['date'] !== '') {
                $bits[] = cad_time($rev['date']);
            }
            if ($rev['author'] !== '') {
                $bits[] = cad_h(cad_repo_display_name($rev['author']));
            }
            if ($commit !== '') {
                $bits[] = 'commit ' . cad_rev_commit_link($slug, $commit);
            }
            $h .= '<div class="muted small">' . implode(' · ', $bits) . '</div>';
            if (trim($rev['summary']) !== '') {
                $h .= '<p class="rev-summary">' . cad_h($rev['summary']) . '</p>';
            }
            if (trim($rev['notes']) !== '') {
                $h .= '<details class="rev-notes"><summary>Change notes</summary><div>' . cad_nl($rev['notes']) . '</div></details>';
            }
            if ($rev['notes_updated_at'] !== '') {
                $h .= '<div class="muted small">Notes updated ' . cad_time($rev['notes_updated_at']) . ($rev['notes_updated_by'] !== '' ? ' by ' . cad_h($rev['notes_updated_by']) : '') . '</div>';
            }
            $h .= '<div class="rev-actions"><a class="link-pill" href="' . cad_h($filesUrl) . '">Files at this revision</a>';
            if (count($revs) > 1) {
                $other = $isCurrent ? $revs[count($revs) - 2]['label'] : $newest;
                $h .= ' <a class="link-pill" href="' . cad_h(cad_url('/project/' . rawurlencode($slug) . '/revisions/compare?a=' . rawurlencode($other) . '&b=' . rawurlencode($label))) . '">Compare with Rev ' . cad_h($other) . '</a>';
            }
            $h .= '</div>';
            if ($manage) {
                $h .= '<details class="rev-edit"><summary>Edit notes</summary>';
                $h .= '<form class="card wide" method="post" action="' . cad_h(cad_url('/project/' . rawurlencode($slug) . '/revisions/edit')) . '">';
                $h .= '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="label" value="' . cad_h($label) . '">';
                $h .= '<label>Summary <input name="summary" maxlength="200" value="' . cad_h($rev['summary']) . '"></label>';
                $h .= '<label>Change notes <textarea name="notes" rows="5" maxlength="8000">' . cad_h($rev['notes']) . '</textarea></label>';
                $h .= '<label>Print / test status <input name="print_status" maxlength="120" value="' . cad_h($rev['print_status']) . '" placeholder="e.g. Printed and tested, fit OK"></label>';
                $h .= '<div><button type="submit" class="small">Save notes</button></div></form></details>';
            }
            $h .= '</div></li>';
        }
        $h .= '</ol>';
    }
    if ($manage) {
        $next = cad_revision_next_label($revs);
        $h .= '<details class="rev-new"' . (isset($_GET['new-revision']) ? ' open' : '') . '><summary>' . ($revs ? 'New revision' : 'Save as Rev A') . '</summary>';
        $h .= '<p class="muted small">Records the current project files as a named revision, with a summary and change notes. Later edits to the design do not change a saved revision.</p>';
        $h .= '<form class="card wide" method="post" action="' . cad_h(cad_url('/project/' . rawurlencode($slug) . '/revisions/new')) . '">';
        $h .= '<input type="hidden" name="csrf" value="' . $csrf . '">';
        $h .= '<label>Revision <input name="label" maxlength="8" value="' . cad_h($next) . '" required pattern="([Rr]ev\\.? ?)?[A-Za-z]{1,3}"></label>';
        $h .= '<label>Summary <input name="summary" maxlength="200" placeholder="What changed, in a few words"></label>';
        $h .= '<label>Change notes <textarea name="notes" rows="5" maxlength="8000" placeholder="Why it changed, feedback from prints, measurements..."></textarea></label>';
        $h .= '<label>Print / test status <input name="print_status" maxlength="120" placeholder="optional"></label>';
        $h .= '<div><button type="submit">Save revision</button></div></form></details>';
    }
    return $h . '</section>';
}

function cad_rev_files_table(string $slug, array $rev, array $tree, string $commit = ''): string {
    $label = $rev['label'];
    $h = '';
    $groups = [
        'stl' => 'STL',
        'print' => 'Print files (.3mf)',
        'source' => 'Design sources (.json / .sc)',
        'photo' => 'Photos',
        'step' => 'STEP',
        'script' => 'Generator scripts',
        'document' => 'Documents',
        'pdf' => 'PDF',
        'image' => 'Images',
        'metadata' => 'Project info (project.json)',
        'other' => 'Other files',
    ];
    $by = [];
    foreach (cad_rev_stls($slug, $tree, $commit) as $s) {
        $by['stl'][] = $s;
    }
    foreach ($tree as $rel => $size) {
        $k = cad_rev_kind($rel);
        // A root .json that is not a SolidCraft design (generator settings, ...) is listed as another file, without a Web Editor link.
        if ($k === 'source' && !str_contains($rel, '/') && !cad_rev_source_is_design($slug, $commit, $rel)) {
            $k = 'other';
        }
        if ($k === 'stl' || !cad_rev_path_ok($rel)) {
            continue;
        }
        $by[$k][] = ['name' => $rel, 'rel' => $rel, 'generated' => false, 'source' => '', 'size' => $size];
    }
    if (!empty($by['source'])) {
        $grouped = [];
        foreach (cad_group_design_files($by['source']) as $group) {
            $scFile = $group['sc'];
            $jsonFile = $group['json'];
            $f = $scFile ?? $jsonFile;
            $f['source_json'] = $jsonFile;
            $f['grouped'] = true;
            $f['can_sc'] = $scFile !== null;
            if ($scFile === null && $jsonFile !== null) {
                if ($commit !== '') {
                    $full = cad_rev_full_commit($commit);
                    $r = $full !== '' ? cad_git(['show', $full . ':' . $slug . '/' . $jsonFile['rel']]) : ['code' => 1, 'stdout' => ''];
                    $text = $r['code'] === 0 ? (string)$r['stdout'] : null;
                } else {
                    $text = @file_get_contents(CAD_DESIGNS . '/' . $slug . '/' . $jsonFile['rel']);
                }
                $f['can_sc'] = cad_json_can_build_sc(is_string($text) ? $text : null);
            }
            $grouped[] = $f;
        }
        $by['source'] = $grouped;
    }
    foreach ($groups as $k => $title) {
        if (empty($by[$k])) {
            continue;
        }
        $h .= '<h3>' . cad_h($title) . '</h3><ul class="files">';
        foreach ($by[$k] as $f) {
            $size = isset($f['size']) ? ' <span class="muted">' . cad_h(cad_human_size((int)$f['size'])) . '</span>' : '';
            $extra = !empty($f['generated']) ? ' <span class="muted small">(exported from ' . cad_h($f['source']) . ' at this revision)</span>' : '';
            $h .= '<li><a href="' . cad_h(cad_rev_file_url($slug, $label, $f['rel'])) . '">' . cad_h($f['name']) . '</a>' . $size . $extra;
            if ($k === 'source' && !empty($f['grouped']) && !empty($f['source_json']) && $f['source_json']['rel'] === $f['rel']) {
                $h .= ' <span class="muted small">(source only)</span>';
            }
            if ($k === 'print' && preg_match('/\.3mf$/i', $f['rel'])) {
                $printInfo = cad_print_info_revision($slug, $commit, $f['rel']);
                $h .= '<br>' . cad_print_info_html($printInfo);
                if (!isset($revPrintFallback)) {
                    $revPrintMeta = null;
                    if ($commit !== '') {
                        $revPrintText = array_key_exists('project.json', $tree) ? cad_rev_read($slug, $commit, 'project.json') : null;
                        $revPrintMeta = $revPrintText !== null ? json_decode($revPrintText, true) : [];
                        if (!is_array($revPrintMeta)) $revPrintMeta = [];
                    }
                    $revPrintFallback = cad_nozzle_project($slug, $revPrintMeta);
                }
                $revPrintHidden = ['kind' => 'revision', 'project' => $slug, 'rev' => $label, 'path' => $f['rel']];
                if ($commit !== '') $revPrintHidden['commit'] = $commit;
                $h .= ' ' . cad_nozzle_selector($revPrintHidden, 'nozzle-rev-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $f['rel']), cad_nozzle_file_selection($printInfo, $revPrintFallback));
            }
            if ($k === 'source' && !empty($f['can_sc']) && ($editorLink = cad_rev_editor_link($slug, $label, $f['name'])) !== '') {
                if (str_ends_with(strtolower($f['rel']), '.sc')) {
                    $h .= ' <a class="small" href="' . cad_h(cad_rev_file_url($slug, $label, $f['rel'])) . '">Download .sc</a>';
                } else {
                    $base = pathinfo($f['rel'], PATHINFO_FILENAME);
                    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}$/', $base)) {
                        $h .= ' <a class="small" href="' . cad_h(cad_url('/download?kind=revision&project=' . rawurlencode($slug) . '&rev=' . rawurlencode($label) . '&path=' . rawurlencode($f['rel']) . '&as=sc')) . '">Download .sc</a>';
                    }
                }
                $h .= ' ' . $editorLink;
            }
            if ($k === 'source' && !empty($f['grouped']) && !empty($f['source_json'])) {
                $h .= ' <a class="quiet small" href="' . cad_h(cad_rev_file_url($slug, $label, $f['source_json']['rel'])) . '">Download source (.json)</a>';
            }
            if (($k === 'photo' || $k === 'image') && preg_match('/\.(png|jpe?g|webp)$/i', $f['rel'])) {
                $h .= ' <a class="muted small" href="' . cad_h(cad_rev_file_url($slug, $label, $f['rel'], true)) . '">view</a>';
            }
            $h .= '</li>';
        }
        $h .= '</ul>';
    }
    return $h !== '' ? $h : '<p class="muted">No files at this revision.</p>';
}

/** GET /project/<slug>/revision/<label> */
function cad_revision_page(array $user, string $slug, string $label): void {
    $dir = CAD_DESIGNS . '/' . $slug;
    if (!is_dir($dir)) {
        cad_access_not_found();
    }
    $rev = cad_revision_find($slug, $label);
    if ($rev === null) {
        http_response_code(404);
        cad_layout('Not found', '<h1>Revision not found</h1><p><a href="' . cad_h(cad_url('/project/' . rawurlencode($slug))) . '">Back to project</a></p>', $user);
        exit;
    }
    $revs = cad_revisions($slug);
    $newest = $revs[count($revs) - 1]['label'];
    $meta = cad_project_meta($slug);
    $commit = cad_rev_full_commit($rev['commit']);
    $tree = $commit !== '' ? cad_rev_tree($slug, $commit) : [];
    $back = cad_url('/project/' . rawurlencode($slug) . '#revisions');
    $body = '<p><a href="' . cad_h($back) . '">' . cad_h(cad_project_title($slug, $meta)) . '</a></p>';
    $body .= '<h1>Rev ' . cad_h($rev['label']) . ' ' . cad_rev_status_badge($rev, $rev['label'] === $newest) . '</h1>';
    $body .= '<p class="muted">' . ($rev['date'] !== '' ? cad_time($rev['date']) : '') . ($rev['author'] !== '' ? ' · ' . cad_h(cad_repo_display_name($rev['author'])) : '') . ($commit !== '' ? ' · commit ' . cad_rev_commit_link($slug, $commit) : '') . '</p>';
    if ($rev['summary'] !== '') {
        $body .= '<p class="rev-summary">' . cad_h($rev['summary']) . '</p>';
    }
    if (trim($rev['notes']) !== '') {
        $body .= '<section class="panel"><h2>Change notes</h2>' . cad_nl($rev['notes']) . '</section>';
    }
    $thumb = $tree ? cad_rev_thumb($slug, $tree) : '';
    if ($thumb !== '') {
        $body .= '<p><img class="rev-hero" src="' . cad_h(cad_rev_file_url($slug, $rev['label'], $thumb, true)) . '" alt="Rev ' . cad_h($rev['label']) . ' thumbnail"></p>';
    }
    $same = $commit !== '' && cad_rev_is_current_tree($slug, $commit);
    $body .= '<p class="muted small">' . ($same ? 'These files are the same as the current project files.' : 'These files are the saved snapshot of this revision and may differ from the current project files.') . '</p>';
    if (cad_rev_editor_href($slug, $rev['label'], $tree, $commit) !== null) {
        $body .= '<p class="note">Open in Web Editor loads the design exactly as it was saved at Rev ' . cad_h($rev['label']) . ', not the current project files. The Web Editor cannot save back into CAD Repo, so nothing you do there changes this revision or the project.</p>';
    }
    // Bill of Materials, only when this revision's snapshot had a bom.json or BOM.md.
    $revBom = cad_revision_bom_file($slug, $commit, $tree);
    if ($revBom !== null) {
        $body .= cad_bom_file_section($revBom, cad_rev_file_url($slug, $rev['label'], $revBom['file']), 'As saved at Rev ' . $rev['label']);
    }
    $body .= '<section class="panel" id="revision-files"><h2>Files at Rev ' . cad_h($rev['label']) . '</h2>' . cad_rev_files_table($slug, $rev, $tree, $commit) . '</section>';
    cad_layout('Rev ' . $rev['label'] . ' · ' . cad_project_title($slug, $meta), $body, $user, '/', cad_rev_editor_href($slug, $rev['label'], $tree, $commit));
    exit;
}

function cad_rev_flatten(mixed $v, string $prefix, array &$out): void {
    if (is_array($v)) {
        foreach ($v as $k => $x) {
            cad_rev_flatten($x, $prefix === '' ? (string)$k : $prefix . '.' . $k, $out);
        }
        return;
    }
    if (is_bool($v)) {
        $v = $v ? 'true' : 'false';
    }
    $out[$prefix] = is_scalar($v) || $v === null ? (string)$v : json_encode($v);
}

/** GET /project/<slug>/revisions/compare?a=A&b=B */
function cad_revision_compare_page(array $user, string $slug): void {
    if (!is_dir(CAD_DESIGNS . '/' . $slug)) {
        cad_access_not_found();
    }
    $revs = cad_revisions($slug);
    $a = cad_revision_find($slug, (string)(is_string($_GET['a'] ?? null) ? $_GET['a'] : ''), $revs);
    $b = cad_revision_find($slug, (string)(is_string($_GET['b'] ?? null) ? $_GET['b'] : ''), $revs);
    if (!$revs || $a === null || $b === null) {
        http_response_code(404);
        cad_layout('Not found', '<h1>Revision not found</h1><p><a href="' . cad_h(cad_url('/project/' . rawurlencode($slug))) . '">Back to project</a></p>', $user);
        exit;
    }
    $meta = cad_project_meta($slug);
    $body = '<p><a href="' . cad_h(cad_url('/project/' . rawurlencode($slug) . '#revisions')) . '">' . cad_h(cad_project_title($slug, $meta)) . '</a></p>';
    $body .= '<h1>Compare revisions</h1>';
    $body .= '<form class="inline rev-compare-pick" method="get" action="' . cad_h(cad_url('/project/' . rawurlencode($slug) . '/revisions/compare')) . '">';
    foreach (['a' => $a, 'b' => $b] as $k => $sel) {
        $body .= '<label>' . strtoupper($k) . ' <select name="' . $k . '">';
        foreach ($revs as $r) {
            $body .= '<option value="' . cad_h($r['label']) . '"' . ($r['label'] === $sel['label'] ? ' selected' : '') . '>Rev ' . cad_h($r['label']) . '</option>';
        }
        $body .= '</select></label> ';
    }
    $body .= '<button type="submit" class="small">Compare</button></form>';
    $body .= '<div class="rev-compare">';
    $trees = [];
    foreach ([$a, $b] as $rev) {
        $commit = cad_rev_full_commit($rev['commit']);
        $tree = $commit !== '' ? cad_rev_tree($slug, $commit) : [];
        $trees[] = $tree;
        $body .= '<div class="rev-compare-col"><h2>Rev ' . cad_h($rev['label']) . '</h2>';
        $thumb = $tree ? cad_rev_thumb($slug, $tree) : '';
        if ($thumb !== '') {
            $body .= '<a href="' . cad_h(cad_url('/project/' . rawurlencode($slug) . '/revision/' . rawurlencode($rev['label']))) . '"><img src="' . cad_h(cad_rev_file_url($slug, $rev['label'], $thumb, true)) . '" alt="Rev ' . cad_h($rev['label']) . ' thumbnail"></a>';
        }
        $body .= '<p class="rev-summary">' . cad_h($rev['summary']) . '</p>';
        $body .= '<p class="muted small">' . ($rev['date'] !== '' ? cad_time($rev['date']) : '') . ($commit !== '' ? ' · commit ' . cad_rev_commit_link($slug, $commit) : '') . '</p>';
        if (trim($rev['notes']) !== '') {
            $body .= '<details class="rev-notes"><summary>Change notes</summary><div>' . cad_nl($rev['notes']) . '</div></details>';
        }
        $body .= '</div>';
    }
    $body .= '</div>';
    $ca = cad_rev_full_commit($a['commit']);
    $cb = cad_rev_full_commit($b['commit']);
    $body .= '<section class="panel"><h2>Changed files</h2>';
    if ($ca !== '' && $cb !== '') {
        $d = cad_git(['diff', '--name-status', '--no-renames', $ca, $cb, '--', $slug . '/']);
        $rows = [];
        foreach (explode("\n", trim($d['stdout'])) as $line) {
            if (preg_match('/^([A-Z])\d*\t(.+)$/', $line, $m)) {
                $p = cad_git_unquote_path($m[2]);
                if (str_starts_with($p, $slug . '/')) {
                    $rows[] = [$m[1], substr($p, strlen($slug) + 1)];
                }
            }
        }
        if (!$rows) {
            $body .= '<p class="muted">No file differences between these revisions.</p>';
        } else {
            $names = ['A' => 'Added', 'D' => 'Removed', 'M' => 'Modified'];
            $body .= '<table class="commit-table"><thead><tr><th>Change</th><th>File</th><th>Rev ' . cad_h($a['label']) . '</th><th>Rev ' . cad_h($b['label']) . '</th></tr></thead><tbody>';
            foreach ($rows as [$st, $rel]) {
                $la = ($st !== 'A' && cad_rev_path_ok($rel)) ? '<a href="' . cad_h(cad_rev_file_url($slug, $a['label'], $rel)) . '">download</a>' : '';
                $lb = ($st !== 'D' && cad_rev_path_ok($rel)) ? '<a href="' . cad_h(cad_rev_file_url($slug, $b['label'], $rel)) . '">download</a>' : '';
                $body .= '<tr><td>' . cad_h($names[$st] ?? $st) . '</td><td>' . cad_h($rel) . '</td><td>' . $la . '</td><td>' . $lb . '</td></tr>';
            }
            $body .= '</tbody></table>';
        }
    }
    $body .= '</section>';

    // Parameter / metadata differences from project.json and generator parameters.
    $pa = [];
    $pb = [];
    foreach ([[$a, &$pa], [$b, &$pb]] as [$rev, &$dst]) {
        $raw = cad_rev_read($slug, $rev['commit'], 'project.json');
        $doc = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($doc)) {
            unset($doc['revisions']);
            cad_rev_flatten($doc, '', $dst);
        }
    }
    unset($dst);
    $keys = array_unique(array_merge(array_keys($pa), array_keys($pb)));
    sort($keys);
    $diff = [];
    foreach ($keys as $k) {
        $va = $pa[$k] ?? null;
        $vb = $pb[$k] ?? null;
        if ($va !== $vb) {
            $diff[] = [$k, $va, $vb];
        }
    }
    $body .= '<section class="panel"><h2>Changed project info and parameters</h2>';
    if (!$diff) {
        $body .= '<p class="muted">No differences in project.json.</p>';
    } else {
        $body .= '<table class="commit-table rev-params"><thead><tr><th>Field</th><th>Rev ' . cad_h($a['label']) . '</th><th>Rev ' . cad_h($b['label']) . '</th></tr></thead><tbody>';
        foreach ($diff as [$k, $va, $vb]) {
            $fmt = fn($v) => $v === null ? '<span class="muted">&mdash;</span>' : cad_nl(mb_substr($v, 0, 1500));
            $body .= '<tr><td>' . cad_h($k) . '</td><td>' . $fmt($va) . '</td><td>' . $fmt($vb) . '</td></tr>';
        }
        $body .= '</tbody></table>';
    }
    $body .= '</section>';
    cad_layout('Compare revisions · ' . cad_project_title($slug, $meta), $body, $user, '/');
    exit;
}

function cad_rev_forbidden(): never {
    http_response_code(403);
    cad_layout('Not allowed', '<h1>Only the project owner or an admin can change revisions.</h1>', cad_user());
    exit;
}

/** POST /project/<slug>/revisions/new and /revisions/edit */
function cad_revision_post(array $user, string $slug, string $action): void {
    $back = '/project/' . rawurlencode($slug) . '#revisions';
    if (!is_dir(CAD_DESIGNS . '/' . $slug)) {
        cad_access_not_found();
    }
    if (!cad_rev_can_manage($slug, $user)) {
        cad_rev_forbidden();
    }
    if (!cad_csrf_ok()) {
        cad_flash('The form expired. Try again.', 'err');
        cad_redirect($back);
    }
    if ($action === 'new') {
        $rawLabel = $_POST['label'] ?? '';
        $label = cad_rev_norm_label($rawLabel);
        if ($label === '' && !(is_string($rawLabel) && trim($rawLabel) === '')) {
            cad_flash('Revision label must be one to three letters, such as A, B or C.', 'err');
            cad_redirect($back);
        }
        [$ok, $msg] = cad_revision_create(
            $slug,
            $user,
            $label,
            cad_rev_clean_text($_POST['summary'] ?? '', 200),
            cad_rev_clean_text($_POST['notes'] ?? '', 8000),
            cad_rev_clean_text($_POST['print_status'] ?? '', 120)
        );
    } else {
        [$ok, $msg] = cad_revision_edit(
            $slug,
            $user,
            is_string($_POST['label'] ?? null) ? $_POST['label'] : '',
            cad_rev_clean_text($_POST['summary'] ?? '', 200),
            cad_rev_clean_text($_POST['notes'] ?? '', 8000),
            cad_rev_clean_text($_POST['print_status'] ?? '', 120)
        );
    }
    cad_flash($msg, $ok ? 'ok' : 'err');
    cad_redirect($back);
}

// ---------------------------------------------------------------- web editor

/** Design sources of a revision in the cad_design_files() shape, for cad_pick_editor_file(). */
function cad_rev_design_files(array $tree, string $slug = '', string $commit = ''): array {
    $out = [];
    foreach (cad_rev_sources($slug, $tree, $commit) as $rel) {
        $out[] = ['rel' => $rel, 'name' => $rel, 'size' => (int)$tree[$rel], 'mtime' => 0];
    }
    return $out;
}

/** Web Editor URL that opens one design source as saved at a revision, or '' when the name cannot be served. */
function cad_rev_editor_open_url(string $slug, string $label, string $name): string {
    $baseName = pathinfo($name, PATHINFO_FILENAME);
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}$/', $baseName) || !preg_match('/^[A-Za-z]{1,12}$/', $label)) {
        return '';
    }
    $scPath = cad_url('/sc/' . rawurlencode($slug) . '/revision/' . rawurlencode($label) . '/' . rawurlencode($baseName) . '.sc');
    return cad_url('/editor/?open=' . rawurlencode($scPath));
}

/** "Web Editor" button for one design source row of a revision page. */
function cad_rev_editor_link(string $slug, string $label, string $name): string {
    $url = cad_rev_editor_open_url($slug, $label, $name);
    if ($url === '') {
        return '';
    }
    return '<a class="btn secondary small" href="' . cad_h($url) . '" target="_blank" rel="noopener" title="Open this design as saved at Rev ' . cad_h($label) . ' in the SolidCraft Web Editor">Web Editor</a>';
}

/** Nav "Open in Web Editor" target for a revision page: same pick as the project page, from the revision snapshot. */
function cad_rev_editor_href(string $slug, string $label, array $tree, string $commit = ''): ?string {
    $file = cad_pick_editor_file(cad_rev_design_files($tree, $slug, $commit));
    if ($file === null) {
        return null;
    }
    $url = cad_rev_editor_open_url($slug, $label, $file['name']);
    return $url !== '' ? $url : null;
}

/**
 * GET /sc/<slug>/revision/<label>/<base>.sc
 * Serves the design <base> as it was committed at that revision (the revision's recorded commit,
 * which the <slug>/rev-<label> tag points at), never the working copy.
 * A .sc source at the revision is served as stored. Otherwise the .json source is built with
 * solidcraft-cli into the revision cache, with the revision's other root files beside it.
 */
function cad_revision_send_sc(string $slug, string $label, string $base): void {
    if (!is_dir(CAD_DESIGNS . '/' . $slug) || !cad_can_view_project($slug)) {
        cad_access_not_found();
    }
    $rev = cad_revision_find($slug, $label);
    if ($rev === null) {
        cad_rev_not_found();
    }
    $commit = cad_rev_full_commit($rev['commit']);
    if ($commit === '') {
        cad_rev_not_found();
    }
    $tree = cad_rev_tree($slug, $commit);
    $scName = null;
    $jsonName = null;
    foreach (cad_rev_sources($slug, $tree, $commit) as $rel) {
        if (pathinfo($rel, PATHINFO_FILENAME) !== $base || !cad_rev_path_ok($rel)) {
            continue;
        }
        if (str_ends_with(strtolower($rel), '.sc')) {
            $scName = $rel;
        } else {
            $jsonName = $rel;
        }
    }
    if ($scName === null && $jsonName === null) {
        foreach (array_keys($tree) as $rel) {
            if (!str_contains($rel, '/') && strtolower(pathinfo($rel, PATHINFO_FILENAME)) === strtolower($base)
                && preg_match('/\.json$/i', $rel) && cad_rev_path_ok($rel)) {
                cad_not_a_design($rel);
            }
        }
        cad_rev_not_found();
    }
    cad_session_release();
    if ($scName !== null) {
        $data = cad_rev_read($slug, $commit, $scName);
        if ($data === null) {
            cad_rev_not_found();
        }
        cad_send_sc_bytes($data, $base . '.sc');
        exit;
    }
    $built = cad_rev_build_sc($slug, $commit, $tree, $jsonName);
    if ($built === null) {
        http_response_code(500);
        echo 'Could not build the .sc file for this revision.';
        exit;
    }
    cad_send_sc($built, $base . '.sc', false);
    exit;
}

/** Send .sc bytes inline (same headers as cad_send_sc). */
function cad_send_sc_bytes(string $data, string $downloadName): void {
    header('Content-Type: application/x-solidcraft');
    header('Content-Length: ' . (string)strlen($data));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Content-Disposition: inline; filename="' . str_replace(['"', '\\', "\r", "\n"], '', $downloadName) . '"');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $data;
    }
}

/** Build (or reuse) the .sc of a .json design source at a revision. Returns the cached path or null. */
function cad_rev_build_sc(string $slug, string $commit, array $tree, string $source): ?string {
    $base = pathinfo($source, PATHINFO_FILENAME);
    $dir = cad_rev_cache_dir($slug, $commit);
    $sc = $dir . '/sc/' . $base . '.sc';
    if (is_file($sc) && filesize($sc) > 0) {
        return $sc;
    }
    $srcDir = $dir . '/src';
    if (!is_dir($srcDir) && !@mkdir($srcDir, 0775, true) && !is_dir($srcDir)) {
        return null;
    }
    if (!is_dir(dirname($sc)) && !@mkdir(dirname($sc), 0775, true) && !is_dir(dirname($sc))) {
        return null;
    }
    foreach ($tree as $rel => $size) {
        if (str_contains($rel, '/') || $size > 50 * 1048576) {
            continue;
        }
        $data = cad_rev_read($slug, $commit, $rel);
        if ($data !== null) {
            file_put_contents($srcDir . '/' . $rel, $data);
        }
    }
    $src = $srcDir . '/' . $source;
    if (!is_file($src)) {
        return null;
    }
    $tmp = dirname($sc) . '/.' . $base . '.' . bin2hex(random_bytes(4)) . '.sc';
    $run = cad_proc([CAD_CLI, 'run', $src, '--save', $tmp], $srcDir, CAD_BUILD_TIMEOUT);
    if ($run['code'] !== 0 || !is_file($tmp) || filesize($tmp) === 0) {
        @unlink($tmp);
        return null;
    }
    rename($tmp, $sc);
    return $sc;
}
