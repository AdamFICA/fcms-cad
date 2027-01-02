<?php
/**
 * Delete a project with a Git commit. Earlier commits and revision tags are kept.
 */

function cad_delete_remove_tree(string $path): bool {
    clearstatcache(true, $path);
    if (is_link($path)) {
        return @unlink($path);
    }
    if (!file_exists($path)) {
        return true;
    }
    if (!is_dir($path)) {
        return @unlink($path);
    }
    $items = @scandir($path);
    if ($items === false) {
        return false;
    }
    $ok = true;
    foreach ($items as $item) {
        $item = (string)$item;
        if ($item === '.' || $item === '..') {
            continue;
        }
        if (!cad_delete_remove_tree($path . '/' . $item)) {
            $ok = false;
        }
    }
    return @rmdir($path) && $ok;
}

/** Refuse before changing anything when part of the project cannot be removed. */
function cad_delete_preflight(string $dir): string {
    if (is_link($dir) || !is_dir($dir)) {
        return 'The project folder is not a normal directory.';
    }
    clearstatcache(true, $dir);
    if (!is_writable($dir) || !is_readable($dir) || !is_executable($dir)) {
        return 'The server does not have permission to remove ' . substr($dir, strlen(CAD_DESIGNS) + 1) . '. Ask an administrator to fix its file permissions.';
    }
    foreach (scandir($dir) ?: [] as $item) {
        $item = (string)$item;
        if ($item === '.' || $item === '..') {
            continue;
        }
        if ($item === '.git') {
            return 'This project contains another Git repository. It was not deleted.';
        }
        $path = $dir . '/' . $item;
        if (!is_link($path) && is_dir($path)) {
            $err = cad_delete_preflight($path);
            if ($err !== '') {
                return $err;
            }
        }
    }
    return '';
}

/** Background jobs that belong to this project. */
function cad_delete_project_jobs(string $slug): array {
    $out = [];
    if (!is_dir(CAD_JOBS_DIR) || is_link(CAD_JOBS_DIR)) {
        return $out;
    }
    foreach (scandir(CAD_JOBS_DIR) ?: [] as $id) {
        $id = (string)$id;
        if (!cad_job_id_ok($id) || is_link(cad_job_dir($id))) {
            continue;
        }
        $job = cad_job_read($id);
        if ($job === null) {
            continue;
        }
        $req = json_decode((string)@file_get_contents(cad_job_dir($id) . '/request.json'), true);
        $post = is_array($req) && is_array($req['post'] ?? null) ? $req['post'] : [];
        $redirect = (string)($job['redirect'] ?? '');
        $redirectPath = (string)parse_url($redirect, PHP_URL_PATH);
        $match = $redirectPath === '/project/' . rawurlencode($slug) || $redirectPath === '/project/' . $slug;
        $generator = (string)($job['generator'] ?? '');
        $action = (string)($job['action'] ?? '');
        if ($generator === 'thumbnail' && is_string($post['project'] ?? null)) {
            $match = $match || strtolower(trim($post['project'])) === $slug;
        } elseif ($action === 'save') {
            $typed = is_string($post['project_slug'] ?? null) ? trim($post['project_slug']) : '';
            if ($typed !== '' && cad_autoname_slugify($typed) === $slug) {
                $match = true;
            } elseif (in_array($job['state'] ?? '', ['queued', 'running'], true)) {
                $resolve = [
                    'gridfinity-base' => 'cad_gbase_resolve',
                    'tool-holder' => 'cad_th_resolve',
                    'drill-index' => 'cad_di_resolve',
                    'loto-placard' => 'cad_loto_resolve',
                    'gridfinity-plate' => 'cad_gp_resolve',
                    'tool-outline' => 'cad_to_resolve',
                    'bin' => 'cad_bin_resolve',
                    'bit-holder' => 'cad_bit_resolve',
                    'brackets' => 'cad_bracket_resolve',
                ][$generator] ?? null;
                if ($resolve !== null && function_exists($resolve)) {
                    $r = $resolve($post);
                    if (is_array($r) && !empty($r['ok']) && is_array($r['spec'] ?? null)) {
                        $autoFn = [
                            'gridfinity-base' => 'cad_gbase_autoname',
                            'tool-holder' => 'cad_th_names',
                            'drill-index' => 'cad_di_names',
                            'loto-placard' => 'cad_loto_names',
                            'gridfinity-plate' => 'cad_gp_names',
                            'tool-outline' => 'cad_to_names',
                            'bin' => 'cad_bin_autoname',
                            'bit-holder' => 'cad_bit_autoname',
                            'brackets' => 'cad_bracket_autoname',
                        ][$generator];
                        if (function_exists($autoFn)) {
                            $auto = $autoFn($r['spec']);
                            $n = cad_autoname_for_save($auto, $post);
                            $match = $match || ($n['slug'] ?? '') === $slug;
                        }
                    }
                }
            }
        }
        if ($match) {
            $out[$id] = $job;
        }
    }
    return $out;
}

function cad_delete_project(string $slug, array $user): array {
    if (!cad_slug_ok($slug) || !preg_match('/\A[a-z0-9][a-z0-9_-]{0,62}\z/', $slug)) {
        return [false, 'Invalid project name.'];
    }
    $lock = @fopen(CAD_JOBS_DIR . '/start.lock', 'c');
    if ($lock === false) {
        cad_jobs_init();
        $lock = @fopen(CAD_JOBS_DIR . '/start.lock', 'c');
    }
    if ($lock === false || !flock($lock, LOCK_EX)) {
        return [false, 'Could not lock the designs repository. The project was not deleted.'];
    }
    try {
        clearstatcache();
        if (!cad_can_manage_visibility($slug, $user)) {
            return [false, 'Only the project owner or an admin can delete this project.'];
        }
        $dir = CAD_DESIGNS . '/' . $slug;
        if (!is_writable(CAD_DESIGNS)) {
            return [false, 'The server cannot write to the designs folder. The project was not deleted.'];
        }
        $err = cad_delete_preflight($dir);
        if ($err !== '') {
            return [false, $err];
        }
        $jobs = cad_delete_project_jobs($slug);
        foreach ($jobs as $job) {
            $generator = (string)($job['generator'] ?? '');
            $writes = $generator === 'thumbnail' || ($job['action'] ?? '') === 'save';
            if ($writes && in_array($job['state'] ?? '', ['queued', 'running'], true)) {
                $age = microtime(true) - (float)($job['created'] ?? 0);
                $pid = (int)($job['pid'] ?? 0);
                $dead = $pid > 0 ? !cad_pid_alive($pid) : $age > 20;
                if (!$dead && $age <= 3 * CAD_BUILD_TIMEOUT + 120) {
                    return [false, 'A build is still running for this project. Wait for it to finish, then delete the project.'];
                }
            }
        }

        // Save any pending changes first so every project file can be restored from history.
        $status = cad_git(['status', '--porcelain', '-z', '--ignored', '--untracked-files=all', '--', $slug]);
        if ($status['code'] !== 0) {
            return [false, 'Could not read the Git status. The project was not deleted.'];
        }
        if ($status['stdout'] !== '') {
            $add = cad_git(['add', '-A', '-f', '--', $slug]);
            $snapshot = $add;
            if ($add['code'] === 0) {
                $snapshot = cad_git(array_merge(cad_rev_identity($user), ['commit', '-m', 'Snapshot ' . $slug . ' before deletion', '--', $slug]));
            }
            if ($snapshot['code'] !== 0 && !str_contains($snapshot['stdout'] . $snapshot['stderr'], 'nothing to commit')) {
                return [false, 'Could not save the latest changes to Git. The project was not deleted. ' . trim($snapshot['stderr'])];
            }
        }
        $before = cad_git(['rev-parse', '--verify', 'HEAD']);
        $head = trim($before['stdout']);
        if ($before['code'] !== 0 || !preg_match('/^[a-f0-9]{40,64}$/', $head)) {
            return [false, 'Could not read the Git history. The project was not deleted.'];
        }

        $rm = cad_git(['rm', '-r', '-q', '--', $slug]);
        $commit = $rm;
        if ($rm['code'] === 0 && !file_exists($dir)) {
            // cad_git_commit_paths() runs git add, which fails once the folder is gone.
            $commit = cad_git(array_merge(cad_rev_identity($user), ['commit', '-m', 'Delete project ' . $slug, '--', $slug]));
        } elseif ($rm['code'] === 0) {
            $commit = ['code' => 1, 'stdout' => '', 'stderr' => 'Files remain in the project folder.'];
        }
        if ($commit['code'] !== 0) {
            $restore = cad_git(['restore', '--source=' . $head, '--staged', '--worktree', '--', $slug]);
            error_log('CAD Repo delete ' . $slug . ': ' . trim($commit['stderr'] . ' ' . $commit['stdout']));
            if ($restore['code'] === 0) {
                return [false, 'Git could not delete the project. Its files were restored.'];
            }
            return [false, 'Git could not delete the project. It can be restored from designs commit ' . substr($head, 0, 7) . '.'];
        }

        $clean = true;
        $caches = [CAD_EXPORTS . '/' . $slug];
        foreach (scandir(CAD_EXPORTS) ?: [] as $name) {
            $name = (string)$name;
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = CAD_EXPORTS . '/' . $name;
            // Shared hidden caches, such as exports/.revisions/<slug>.
            if ($name[0] === '.' && $name !== '.cad-jobs' && !is_link($path) && is_dir($path)) {
                $caches[] = $path . '/' . $slug;
                foreach (['.png', '.jpg', '.webp', '.json', '.stl'] as $ext) {
                    $caches[] = $path . '/' . $slug . $ext;
                }
            } elseif ($name[0] !== '.') {
                foreach (['.png', '.jpg', '.webp', '.json'] as $ext) {
                    if ($name === $slug . $ext) {
                        $caches[] = $path;
                    }
                }
            }
        }
        foreach ($caches as $cache) {
            if (!cad_delete_remove_tree($cache)) {
                $clean = false;
            }
        }
        foreach ($jobs as $id => $job) {
            if (in_array($job['state'] ?? '', ['queued', 'running'], true)) {
                continue;
            }
            if (!cad_delete_remove_tree(cad_job_dir((string)$id))) {
                $clean = false;
            }
        }
        $message = 'Deleted ' . $slug . '. It can be restored from the designs history.';
        if (!$clean) {
            $message .= ' Some cached files could not be removed.';
        }
        return [true, $message, $clean];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cad_delete_project_panel(string $slug): string {
    if (!cad_can_manage_visibility($slug)) {
        return '';
    }
    $title = cad_project_title($slug, cad_project_meta($slug));
    $h = '<section class="panel danger-zone" id="danger-zone"><h2>Danger zone</h2>';
    $h .= '<p class="muted">Remove this project, its photos and its cached exports from CAD Repo. Its Git history and revision tags are kept.</p>';
    $h .= '<button type="button" class="danger" id="delete-project-open" aria-expanded="false" aria-controls="delete-project-form">Delete project</button>';
    $h .= '<form method="post" id="delete-project-form" action="' . cad_h(cad_url('/project/' . rawurlencode($slug) . '/delete')) . '" hidden>';
    $h .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
    $h .= '<p>Delete <strong>' . cad_h($title) . '</strong>?</p>';
    $h .= '<label>Type <code>' . cad_h($slug) . '</code> to confirm <input type="text" name="confirm_slug" id="delete-project-confirm" required autocomplete="off" autocapitalize="none" spellcheck="false"></label>';
    $h .= '<div class="danger-zone-actions"><button type="submit">Delete this project</button> <button type="button" class="quiet-btn" id="delete-project-cancel">Cancel</button></div>';
    $h .= '</form><noscript><style>#delete-project-form[hidden]{display:grid !important}</style></noscript></section>';
    $h .= '<script>(function(){var o=document.getElementById("delete-project-open"),f=document.getElementById("delete-project-form"),c=document.getElementById("delete-project-cancel"),i=document.getElementById("delete-project-confirm");'
        . 'o.addEventListener("click",function(){f.hidden=false;o.hidden=true;o.setAttribute("aria-expanded","true");i.focus();});'
        . 'c.addEventListener("click",function(){i.value="";f.hidden=true;o.hidden=false;o.setAttribute("aria-expanded","false");o.focus();});'
        . '})();</script>';
    return $h;
}
