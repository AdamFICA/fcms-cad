<?php
/**
 * Project metadata (designs/<slug>/project.json), photos and Bambu print files.
 */

const CAD_PROJECT_STATUSES = ['Draft', 'Prototype', 'Production'];

function cad_project_defaults(string $slug): array {
    return [
        'title' => '',
        'part_number' => '',
        'status' => 'Draft',
        'printer' => '',
        'material' => '',
        'description' => '',
        'tags' => [],
        'notes' => '',
        'photos' => [],
    ];
}

function cad_tag_slug(string $tag): string {
    $tag = strtolower(trim($tag));
    $tag = preg_replace('/[^a-z0-9]+/', '-', $tag) ?? '';
    return trim($tag, '-');
}

/** @return list<string> */
function cad_parse_tags(string $raw): array {
    $out = [];
    foreach (preg_split('/[,\n]+/', $raw) ?: [] as $t) {
        $s = cad_tag_slug($t);
        if ($s !== '' && !in_array($s, $out, true) && strlen($s) <= 40) {
            $out[] = $s;
        }
    }
    return array_slice($out, 0, 30);
}

function cad_project_meta(string $slug): array {
    $meta = cad_project_defaults($slug);
    $path = CAD_DESIGNS . '/' . $slug . '/project.json';
    if (is_file($path)) {
        $doc = json_decode((string)file_get_contents($path), true);
        if (is_array($doc)) {
            foreach (['title', 'part_number', 'status', 'printer', 'material', 'description', 'notes'] as $k) {
                if (isset($doc[$k]) && is_scalar($doc[$k])) {
                    $meta[$k] = (string)$doc[$k];
                }
            }
            if (isset($doc['tags']) && is_array($doc['tags'])) {
                foreach ($doc['tags'] as $t) {
                    if (is_scalar($t)) {
                        $s = cad_tag_slug((string)$t);
                        if ($s !== '' && !in_array($s, $meta['tags'], true)) {
                            $meta['tags'][] = $s;
                        }
                    }
                }
            } elseif (isset($doc['tags']) && is_string($doc['tags'])) {
                $meta['tags'] = cad_parse_tags($doc['tags']);
            }
            if (isset($doc['photos']) && is_array($doc['photos'])) {
                foreach ($doc['photos'] as $p) {
                    if (is_array($p) && isset($p['file']) && is_string($p['file'])) {
                        $meta['photos'][] = ['file' => $p['file'], 'caption' => (string)($p['caption'] ?? '')];
                    } elseif (is_string($p)) {
                        $meta['photos'][] = ['file' => $p, 'caption' => ''];
                    }
                }
            }
            // Keep unknown keys so hand-edited metadata is not lost on save.
            foreach ($doc as $k => $v) {
                if (!array_key_exists($k, $meta)) {
                    $meta[$k] = $v;
                }
            }
        }
    }
    if (!in_array($meta['status'], CAD_PROJECT_STATUSES, true)) {
        $meta['status'] = $meta['status'] === '' ? 'Draft' : $meta['status'];
    }
    return $meta;
}

function cad_project_meta_write(string $slug, array $meta): bool {
    $dir = CAD_DESIGNS . '/' . $slug;
    if (!is_dir($dir)) {
        return false;
    }
    $json = json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return false;
    }
    return file_put_contents($dir . '/project.json', $json . "\n", LOCK_EX) !== false;
}

function cad_project_title(string $slug, array $meta): string {
    return trim($meta['title']) !== '' ? trim($meta['title']) : $slug;
}

function cad_photo_name_ok(string $name): bool {
    return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.(jpe?g|png|webp)$/i', $name);
}

/** Photos on disk, merged with captions from project.json, in project.json order first. */
function cad_project_photos(string $slug, ?array $meta = null): array {
    $meta = $meta ?? cad_project_meta($slug);
    $dir = CAD_DESIGNS . '/' . $slug . '/photos';
    $onDisk = [];
    if (is_dir($dir)) {
        foreach (scandir($dir) ?: [] as $f) {
            if (cad_photo_name_ok($f) && is_file($dir . '/' . $f)) {
                $onDisk[$f] = true;
            }
        }
    }
    $out = [];
    foreach ($meta['photos'] as $p) {
        $f = $p['file'];
        if (isset($onDisk[$f])) {
            $out[] = ['file' => $f, 'caption' => $p['caption'], 'size' => filesize($dir . '/' . $f)];
            unset($onDisk[$f]);
        }
    }
    $rest = array_keys($onDisk);
    sort($rest);
    foreach ($rest as $f) {
        $out[] = ['file' => $f, 'caption' => '', 'size' => filesize($dir . '/' . $f)];
    }
    return $out;
}

function cad_print_files(string $slug): array {
    $dir = CAD_DESIGNS . '/' . $slug . '/print-files';
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    foreach (scandir($dir) ?: [] as $f) {
        if (preg_match('/\.3mf$/i', $f) && cad_3mf_name_ok($f) && is_file($dir . '/' . $f)) {
            $out[] = ['name' => $f, 'size' => filesize($dir . '/' . $f), 'mtime' => filemtime($dir . '/' . $f)];
        }
    }
    usort($out, fn($a, $b) => strcmp($a['name'], $b['name']));
    return $out;
}

function cad_human_size(int $bytes): string {
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
}

/** Stage paths (including deletions) and commit them under the signed-in user's name. */
function cad_git_commit_paths(array $rels, string $message, array $user): array {
    $name = trim((string)($user['name'] ?? ''));
    if ($name === '') {
        $name = trim((string)($user['login'] ?? 'cad'));
    }
    $login = preg_replace('/[^A-Za-z0-9._-]+/', '', (string)($user['login'] ?? 'cad')) ?: 'cad';
    $add = cad_git(array_merge(['add', '-A', '--'], $rels));
    if ($add['code'] !== 0) {
        return $add;
    }
    return cad_git(array_merge([
        '-c', 'user.name=' . $name,
        '-c', 'user.email=' . $login . '@fcms.local',
        'commit', '-m', $message, '--',
    ], $rels));
}

function cad_commit_note(array $c, string $okMsg): array {
    if ($c['code'] !== 0 && !str_contains($c['stdout'] . $c['stderr'], 'nothing to commit')) {
        return [$okMsg . ' Git commit failed: ' . trim($c['stderr'] . ' ' . $c['stdout']), 'err'];
    }
    return [$okMsg, 'ok'];
}

function cad_status_class(string $status): string {
    return 'status-' . (cad_tag_slug($status) ?: 'draft');
}

function cad_nl(string $s): string {
    return nl2br(cad_h($s));
}
