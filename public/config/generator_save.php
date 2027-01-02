<?php
/**
 * Save a generator result as the next revision of the project it was opened from.
 *
 * "Open in Generator" loads /generator?from_project=<slug>. When the signed-in
 * user can edit that project, the save area offers "Save as Rev <next> of <slug>"
 * in addition to "Save as new project". A revision save lets the generator build
 * into a temporary project folder, then moves the generated files into the
 * existing project, commits only that project, and records the next revision.
 */

/** Project slug captured from ?from_project= before the saved parameters replace $_GET. */
function cad_gensave_remember_source(string $slug): void {
    $GLOBALS['cad_gensave_source'] = $slug;
}

/** Source project of this request, or '' when the generator was not opened from a project. */
function cad_gensave_source(): string {
    $slug = '';
    if (is_string($_POST['from_project'] ?? null)) {
        $slug = strtolower(trim($_POST['from_project']));
    }
    if ($slug === '' && isset($GLOBALS['cad_gensave_source']) && is_string($GLOBALS['cad_gensave_source'])) {
        $slug = $GLOBALS['cad_gensave_source'];
    }
    if ($slug === '' || !cad_slug_ok($slug) || !is_dir(CAD_DESIGNS . '/' . $slug)) {
        return '';
    }
    return $slug;
}

function cad_gensave_can_edit(string $slug, array $user): bool {
    return $slug !== '' && cad_can_view_project($slug, $user) && (cad_is_admin($user) || cad_is_project_owner($slug, $user));
}

function cad_gensave_current_label(string $slug): string {
    $revs = cad_revisions($slug);
    if (!$revs) {
        return 'A';
    }
    return (string)$revs[count($revs) - 1]['label'];
}

function cad_gensave_next_label(string $slug): string {
    $revs = cad_revisions($slug);
    return $revs ? cad_revision_next_label($revs) : 'A';
}

/** Banner shown above the generator when it was opened from a project. */
function cad_gensave_banner(array $user): string {
    $slug = cad_gensave_source();
    if ($slug === '') {
        return '';
    }
    $meta = cad_project_meta($slug);
    $title = trim((string)($meta['title'] ?? '')) !== '' ? trim((string)$meta['title']) : $slug;
    $cur = cad_gensave_current_label($slug);
    $h = '<div class="panel gensave-banner" id="gensave-banner"><strong>Editing ' . cad_h($title) . ' (Rev ' . cad_h($cur) . ')</strong>';
    if (cad_gensave_can_edit($slug, $user)) {
        $h .= '<span class="muted"> Save your changes as Rev ' . cad_h(cad_gensave_next_label($slug)) . ' of ' . cad_h($slug) . ', or save them as a new project.</span>';
    } else {
        $h .= '<span class="muted"> You can view this project but not change it. Save your changes as a new project.</span>';
    }
    return $h . '</div>';
}

/**
 * Replace the single "Save to CAD Repo as Project" button with the revision controls
 * when the generator was opened from a project. Otherwise return the button unchanged.
 */
function cad_gensave_buttons(string $original, array $user): string {
    $slug = cad_gensave_source();
    if ($slug === '') {
        return $original;
    }
    $hidden = '<input type="hidden" name="from_project" value="' . cad_h($slug) . '">';
    if (!cad_gensave_can_edit($slug, $user)) {
        $copy = cad_gensave_copy_slug($slug);
        $js = '<script>(function(){var el=document.getElementById("project_slug");if(el){el.value=' . json_encode($copy) . ';el.setAttribute("data-auto","0");}})();</script>';
        return $hidden . '<button class="btn" type="submit" name="action" value="save">Save as new project</button>' . $js;
    }
    $next = cad_gensave_next_label($slug);
    $summary = is_string($_POST['revision_summary'] ?? null) ? (string)$_POST['revision_summary'] : '';
    $notes = is_string($_POST['revision_notes'] ?? null) ? (string)$_POST['revision_notes'] : '';
    $h = $hidden;
    $h .= '<div class="gensave-revision">';
    $h .= '<label>Revision summary<input type="text" name="revision_summary" id="revision_summary" maxlength="200" value="' . cad_h($summary) . '" placeholder="Filled from the commit message when left blank" autocomplete="off"></label>';
    $h .= '<label>Revision notes (optional)<textarea name="revision_notes" id="revision_notes" rows="2" maxlength="2000">' . cad_h($notes) . '</textarea></label>';
    $h .= '<button class="btn" type="submit" name="action" value="save-revision">Save as Rev ' . cad_h($next) . ' of ' . cad_h($slug) . '</button>';
    $h .= '</div>';
    $h .= '<div class="gensave-new"><button class="btn secondary" type="submit" name="action" value="save">Save as new project</button></div>';
    $h .= '<script>(function(){var s=document.getElementById("revision_summary");var m=document.getElementById("commit_message");if(s&&m&&!s.value){s.value=m.value;s.placeholder=m.value;}})();</script>';
    return $h;
}

function cad_gensave_copy_slug(string $slug): string {
    $base = substr($slug, 0, 58) . '-copy';
    $cand = $base;
    for ($i = 2; file_exists(CAD_DESIGNS . '/' . $cand) && $i < 100; $i++) {
        $cand = $base . '-' . $i;
    }
    return $cand;
}

/** True when this POST asks to save a revision of the source project. */
function cad_gensave_revision_requested(): bool {
    return (string)($_POST['action'] ?? '') === 'save' && (string)($_POST['save_as'] ?? '') === 'revision';
}

/**
 * Called from cad_autoname_for_save. When a revision save is requested, build into
 * a temporary project folder instead of the typed project name.
 * Returns null when this is an ordinary new-project save.
 * @return array{ok:bool,error:string,slug:string,title:string,message:string,auto:bool}|null
 */
function cad_gensave_autoname_override(array $auto, array $post): ?array {
    if (!cad_gensave_revision_requested()) {
        return null;
    }
    $user = cad_user() ?? (is_array($GLOBALS['cad_gensave_user'] ?? null) ? $GLOBALS['cad_gensave_user'] : []);
    $slug = cad_gensave_source();
    if ($slug === '' || !cad_gensave_can_edit($slug, $user)) {
        return ['ok' => false, 'error' => 'You cannot save a revision of that project. Use Save as new project.', 'slug' => '', 'title' => '', 'message' => '', 'auto' => false];
    }
    $tmp = 'gensave-tmp-' . bin2hex(random_bytes(5));
    $GLOBALS['cad_gensave'] = ['target' => $slug, 'tmp' => $tmp, 'user' => $user];
    register_shutdown_function(static function () use ($tmp): void {
        $dir = CAD_DESIGNS . '/' . $tmp;
        if (is_dir($dir)) {
            cad_rmdir_tree($dir);
        }
    });
    $msg = is_string($post['revision_summary'] ?? null) ? trim($post['revision_summary']) : '';
    if ($msg === '') {
        $msg = is_string($post['commit_message'] ?? null) ? trim($post['commit_message']) : '';
    }
    if ($msg === '') {
        $msg = (string)($auto['message'] ?? '');
    }
    return ['ok' => true, 'error' => '', 'slug' => $tmp, 'title' => (string)($auto['title'] ?? $slug), 'message' => mb_substr($msg, 0, 200), 'auto' => true];
}

function cad_gensave_is_generated(string $rel): bool {
    if ($rel === 'project.json' || str_starts_with($rel, 'photos/')) {
        return false;
    }
    if (in_array($rel, ['generator-params.json', 'README.md', 'outline-top-view.svg', 'outline-photo.jpg', 'outline-photo.png', 'tool_outline_multi.php', 'tool_outline_magnets.php', 'size_labels.php'], true)) {
        return true;
    }
    if (preg_match('#^generate_[a-z0-9_]+\.php$#', $rel)) {
        return true;
    }
    if (!str_contains($rel, '/') && preg_match('/\.(json|sc|step|stl)$/i', $rel)) {
        return true;
    }
    if (preg_match('#^print-files/[^/]+\.3mf$#i', $rel)) {
        return true;
    }
    return false;
}

/** @return list<string> */
function cad_gensave_files(string $dir): array {
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) {
            continue;
        }
        $rel = substr($f->getPathname(), strlen($dir) + 1);
        $out[] = str_replace('\\', '/', $rel);
    }
    sort($out);
    return $out;
}

/**
 * Move a finished temporary generator project into the existing project and record the revision.
 * Returns the git commit result for the project.
 */
function cad_gensave_apply(string $tmp, string $message, array $user): array {
    $ctx = $GLOBALS['cad_gensave'] ?? null;
    $target = is_array($ctx) ? (string)$ctx['target'] : '';
    $fail = static fn(string $why): array => ['code' => 1, 'stdout' => '', 'stderr' => $why];
    if ($target === '' || !cad_slug_ok($target) || !is_dir(CAD_DESIGNS . '/' . $target)) {
        return $fail('The project to revise was not found.');
    }
    if (!cad_gensave_can_edit($target, $user)) {
        return $fail('You cannot save a revision of that project.');
    }
    $lockDir = CAD_DESIGNS . '/.cad-locks';
    if (!is_dir($lockDir)) {
        @mkdir($lockDir, 0775, true);
    }
    $lock = @fopen($lockDir . '/' . $target . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        return $fail('Could not lock the project for saving.');
    }
    try {
        $src = CAD_DESIGNS . '/' . $tmp;
        $dst = CAD_DESIGNS . '/' . $target;
        if (!is_dir($src)) {
            return $fail('The generated files were not found.');
        }
        $newFiles = cad_gensave_files($src);
        $newSet = array_fill_keys($newFiles, true);
        foreach (cad_gensave_files($dst) as $rel) {
            if (!cad_gensave_is_generated($rel) || isset($newSet[$rel])) {
                continue;
            }
            @unlink($dst . '/' . $rel);
        }
        foreach ($newFiles as $rel) {
            $relsrc = $rel;
            if ($rel === 'project.json') {
                continue;
            }
            $generatedThumb = str_starts_with($rel, 'photos/') && str_contains(basename($rel), '-cad-thumbnail');
            if (str_starts_with($rel, 'photos/') && !$generatedThumb) {
                continue;
            }
            $to = $dst . '/' . $rel;
            $parent = dirname($to);
            if (!is_dir($parent) && !mkdir($parent, 0775, true)) {
                return $fail('Could not write ' . $rel . '.');
            }
            if ($generatedThumb) {
                // Store the new thumbnail under the real project name.
                $rel = 'photos/' . $target . '-cad-thumbnail.png';
                $to = $dst . '/' . $rel;
                foreach (glob($dst . '/photos/*-cad-thumbnail*.png') ?: [] as $oldThumb) {
                    if (basename($oldThumb) !== basename($rel)) {
                        @unlink($oldThumb);
                    }
                }
            }
            if (!copy($src . '/' . $relsrc, $to)) {
                return $fail('Could not write ' . $rel . '.');
            }
        }
        $old = cad_sc_raw_meta($target);
        $fresh = cad_sc_raw_meta($tmp);
        if (!is_array($old) || !is_array($fresh)) {
            return $fail('Could not read the project metadata.');
        }
        foreach (['generator', 'material', 'description', 'file_settings', 'bom', 'printer'] as $k) {
            if (array_key_exists($k, $fresh)) {
                $old[$k] = $fresh[$k];
            }
        }
        if (!cad_sc_raw_meta_write($target, $old)) {
            return $fail('Could not update the project metadata.');
        }
        cad_stamp_solidcraft_version($target);
        $label = cad_gensave_next_label($target);
        $summary = $message !== '' ? $message : 'Rev ' . $label;
        $notes = is_string($_POST['revision_notes'] ?? null) ? cad_rev_clean_text($_POST['revision_notes'], 2000) : '';
        $c = cad_git_commit_paths([$target], mb_substr('Rev ' . $label . ' of ' . $target . ': ' . $summary, 0, 200), $user);
        if ($c['code'] !== 0 && !str_contains($c['stdout'] . $c['stderr'], 'nothing to commit') && !str_contains($c['stdout'] . $c['stderr'], 'nothing added to commit')) {
            return $c;
        }
        [$ok, $revMsg] = cad_revision_create($target, $user, $label, $summary, $notes, '', false, true);
        if (!$ok) {
            return $fail($revMsg);
        }
        $GLOBALS['cad_gensave_done'] = ['slug' => $target, 'label' => $label];
        cad_rmdir_tree($src);
        return ['code' => 0, 'stdout' => '', 'stderr' => ''];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Intercept the generator's commit of a temporary revision build. */
function cad_gensave_commit(array $rels, string $message, array $user): ?array {
    $ctx = $GLOBALS['cad_gensave'] ?? null;
    if (!is_array($ctx) || count($rels) !== 1 || $rels[0] !== ($ctx['tmp'] ?? '')) {
        return null;
    }
    return cad_gensave_apply((string)$ctx['tmp'], $message, $user);
}

function cad_gensave_redirect(string $to): string {
    $done = $GLOBALS['cad_gensave_done'] ?? null;
    if (!is_array($done)) {
        return $to;
    }
    return '/project/' . rawurlencode((string)$done['slug']) . '/revision/' . rawurlencode((string)$done['label']);
}
