<?php
/**
 * SolidCraft version records and the per-project "Update files to SolidCraft X" rebuild.
 *
 * Every project records in project.json which SolidCraft version its generated files were
 * built with:
 *   "solidcraft_version": "0.77.0",              top level: the current files
 *   "solidcraft_built_at": "2026-12-29T22:40:00Z" top level: when they were built/stamped (UTC)
 *   "revisions": [ { "label": "A", ..., "solidcraft_version": "0.77.0" }, ... ]
 * A missing value means "unknown" (built before version records existed, or by hand).
 *
 * "Update files to SolidCraft X" regenerates one project's outputs with the running CLI as a
 * background job (exports/.cad-jobs, like the generators), compares the geometry with the
 * previous build and commits the result to the designs repo as a record update: no new
 * revision label and no app version change.
 */

const CAD_SC_STATUS_FILE = CAD_EXPORTS . '/.solidcraft-upgrade/status.json';
const CAD_SC_RESULT_DIR = CAD_EXPORTS . '/.solidcraft-updates';
const CAD_SC_UPDATE_TIMEOUT = 900;

/** Version of the running solidcraft-cli, e.g. "0.77.0", or '' when it cannot be read. */
function cad_solidcraft_version(): string {
    static $v = null;
    if ($v !== null) {
        return $v;
    }
    $v = '';
    $r = cad_proc([CAD_CLI, '--version'], '/tmp', 20);
    if ($r['code'] === 0 && preg_match('/(\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?)/', $r['stdout'] . ' ' . $r['stderr'], $m)) {
        $v = $m[1];
    }
    return $v;
}

function cad_sc_version_ok(mixed $v): bool {
    return is_string($v) && preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $v) === 1;
}

/** Recorded SolidCraft version of a project's current files, or '' when unknown. */
function cad_project_solidcraft_version(string $slug, ?array $meta = null): string {
    $meta ??= cad_project_meta($slug);
    $v = $meta['solidcraft_version'] ?? '';
    return cad_sc_version_ok($v) ? $v : '';
}

/**
 * Write project.json from its raw document so keys the metadata reader normalizes
 * (revision entries, hand-written fields) and the file's indentation are kept.
 */
function cad_sc_raw_meta(string $slug): ?array {
    $path = CAD_DESIGNS . '/' . $slug . '/project.json';
    if (!is_file($path)) {
        return [];
    }
    $doc = json_decode((string)file_get_contents($path), true);
    return is_array($doc) ? $doc : null;
}

function cad_sc_raw_meta_write(string $slug, array $doc): bool {
    $path = CAD_DESIGNS . '/' . $slug . '/project.json';
    $indent = 4;
    if (is_file($path) && preg_match("/^\{\n( +)\"/", (string)file_get_contents($path), $m)) {
        $indent = strlen($m[1]);
    }
    $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return false;
    }
    if ($indent !== 4) {
        $json = preg_replace_callback('/^( {4})+/m', static fn($m) => str_repeat(' ', intdiv(strlen($m[0]), 4) * $indent), $json) ?? $json;
    }
    $tmp = $path . '.sc-' . bin2hex(random_bytes(3)) . '.tmp';
    if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, 0664);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Stamp the running SolidCraft version on a project's current files. Never throws.
 * Returns true when project.json changed.
 */
function cad_stamp_solidcraft_version(string $slug): bool {
    try {
        $v = cad_solidcraft_version();
        if ($v === '' || !cad_slug_ok($slug)) {
            return false;
        }
        $doc = cad_sc_raw_meta($slug);
        if ($doc === null || !is_dir(CAD_DESIGNS . '/' . $slug)) {
            return false;
        }
        if (($doc['solidcraft_version'] ?? null) === $v) {
            return false;
        }
        $doc['solidcraft_version'] = $v;
        $doc['solidcraft_built_at'] = gmdate('Y-m-d\TH:i:s\Z');
        return cad_sc_raw_meta_write($slug, $doc);
    } catch (Throwable $e) {
        return false;
    }
}

/** True when a revision entry has no recorded version yet (used by the backfill). */
function cad_sc_revision_versions_missing(array $doc): bool {
    foreach ((array)($doc['revisions'] ?? []) as $r) {
        if (is_array($r) && !cad_sc_version_ok($r['solidcraft_version'] ?? null)) {
            return true;
        }
    }
    return false;
}

/** Last auto-upgrade status written by scripts/upgrade-solidcraft.sh, or null. */
function cad_sc_upgrade_status(): ?array {
    $raw = @file_get_contents(CAD_SC_STATUS_FILE);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $j = json_decode($raw, true);
    return is_array($j) ? $j : null;
}

/** Footer note: "SolidCraft 0.77.0 · checked <local time>". */
function cad_sc_footer_status(): string {
    $cur = cad_solidcraft_version();
    $st = cad_sc_upgrade_status();
    if ($cur === '' && $st === null) {
        return '';
    }
    $h = 'SolidCraft ' . cad_h($cur !== '' ? $cur : (string)($st['running_version'] ?? '?'));
    if ($st !== null) {
        $when = (string)($st['checked_at'] ?? '');
        $result = (string)($st['result'] ?? '');
        if ($when !== '') {
            $h .= ' · checked ' . cad_time($when);
        }
        if (in_array($result, ['failed', 'rolled-back', 'rollback-failed'], true)) {
            $h .= ' · <span class="sc-bad">auto-upgrade ' . cad_h($result) . '</span>';
        } elseif ($result === 'upgraded') {
            $h .= ' · auto-upgraded';
        }
    }
    return ' · ' . $h;
}

/** Whether the recorded version is older than the running one (unknown counts as older). */
function cad_sc_needs_update(string $built, string $current): bool {
    if ($current === '') {
        return false;
    }
    if ($built === '') {
        return true;
    }
    return version_compare($built, $current, '<');
}

function cad_sc_result_path(string $slug): string {
    return CAD_SC_RESULT_DIR . '/' . $slug . '.json';
}

function cad_sc_last_result(string $slug): ?array {
    $raw = @file_get_contents(cad_sc_result_path($slug));
    $j = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($j) ? $j : null;
}

/** Running update job for a project, or null. */
function cad_sc_active_job(string $slug): ?string {
    foreach (glob(CAD_JOBS_DIR . '/*/status.json') ?: [] as $f) {
        $id = basename(dirname($f));
        $job = cad_job_read($id);
        if ($job !== null && ($job['generator'] ?? '') === 'sc-update' && ($job['project'] ?? '') === $slug
            && in_array($job['state'] ?? '', ['queued', 'running'], true)) {
            $pid = (int)($job['pid'] ?? 0);
            $age = microtime(true) - (float)($job['updated'] ?? $job['created'] ?? 0);
            if (($pid > 0 && !cad_pid_alive($pid) && $age > 5) || $age > CAD_SC_UPDATE_TIMEOUT + 300) {
                continue;
            }
            return $id;
        }
    }
    return null;
}

/** "Built with SolidCraft X · current Y" panel with the update button for editors. */
function cad_sc_version_panel(string $slug, array $user): string {
    $meta = cad_project_meta($slug);
    $built = cad_project_solidcraft_version($slug, $meta);
    $cur = cad_solidcraft_version();
    $needs = cad_sc_needs_update($built, $cur);
    $canEdit = cad_can_manage_visibility($slug, $user);
    $h = '<section class="panel sc-version' . ($needs ? ' sc-outdated' : '') . '" id="solidcraft-version">';
    $h .= '<div class="panel-head"><h2>SolidCraft version</h2></div>';
    $h .= '<p class="sc-version-line">Built with SolidCraft <strong>' . ($built !== '' ? cad_h($built) : 'unknown') . '</strong> · current <strong>' . cad_h($cur !== '' ? $cur : 'unknown') . '</strong>';
    $at = $meta['solidcraft_built_at'] ?? '';
    if (is_string($at) && $at !== '') {
        $h .= ' <span class="muted small">(recorded ' . cad_time($at) . ')</span>';
    }
    $h .= '</p>';
    if (!$needs && $built !== '') {
        $h .= '<p class="muted small">The generated files were built with the current SolidCraft version.</p>';
    } elseif ($needs) {
        $h .= '<p class="muted small">' . ($built === '' ? 'The SolidCraft version these files were built with is not recorded.' : 'A newer SolidCraft is installed.') . ' Updating rebuilds this project\'s exports, saved .sc/.stl files, print files and thumbnail with SolidCraft ' . cad_h($cur) . ' and records the result. It does not create a new revision.</p>';
    }
    $active = cad_sc_active_job($slug);
    if ($canEdit && ($needs || $active !== null)) {
        $h .= '<form class="sc-update-form" method="post" action="' . cad_h(cad_url('/project/' . rawurlencode($slug) . '/update-files')) . '" data-status="' . cad_h(cad_url('/project/' . rawurlencode($slug) . '/update-files/status?id=')) . '">';
        $h .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
        $h .= '<button type="submit"' . ($active !== null ? ' disabled' : '') . '>Update files to SolidCraft ' . cad_h($cur) . '</button></form>';
    }
    $h .= '<div class="sc-update-progress" id="sc-update-progress"' . ($active !== null ? ' data-job="' . cad_h($active) . '"' : '') . ' hidden></div>';
    $last = cad_sc_last_result($slug);
    if ($last !== null) {
        $h .= cad_sc_result_html($last);
    }
    $h .= '</section>';
    $h .= cad_sc_update_js();
    return $h;
}

function cad_sc_fmt_num(mixed $v, int $d = 2): string {
    return is_numeric($v) ? number_format((float)$v, $d, '.', '') : '?';
}

function cad_sc_geom_text(?array $g): string {
    if ($g === null) {
        return 'no previous measurement';
    }
    $bb = is_array($g['bbox'] ?? null) ? implode(' × ', array_map(fn($x) => cad_sc_fmt_num($x), $g['bbox'])) : '?';
    return (int)($g['bodies'] ?? 0) . ' ' . ((int)($g['bodies'] ?? 0) === 1 ? 'body' : 'bodies') . ', ' . cad_sc_fmt_num($g['volume'] ?? null) . ' mm³, ' . $bb . ' mm';
}

/** Result of the last update, rendered on the project page. */
function cad_sc_result_html(array $res): string {
    $ok = !empty($res['ok']);
    $h = '<div class="sc-update-result ' . ($ok ? 'ok' : 'err') . '">';
    $h .= '<p><strong>' . ($ok ? 'Last update' : 'Last update failed') . '</strong>';
    if (!empty($res['finished_at'])) {
        $h .= ' · ' . cad_time((string)$res['finished_at']);
    }
    if (!empty($res['by'])) {
        $h .= ' · ' . cad_h((string)$res['by']);
    }
    $h .= '</p>';
    if (!empty($res['message'])) {
        $h .= '<p>' . cad_h((string)$res['message']) . '</p>';
    }
    if (!empty($res['designs']) && is_array($res['designs'])) {
        $h .= '<table class="sc-compare"><thead><tr><th>Design</th><th>Previous build</th><th>New build</th><th>Geometry</th></tr></thead><tbody>';
        foreach ($res['designs'] as $d) {
            if (!is_array($d)) {
                continue;
            }
            $same = $d['same'] ?? null;
            $verdict = $same === true ? 'unchanged' : ($same === false ? 'CHANGED' : 'no previous build to compare');
            $h .= '<tr><td>' . cad_h((string)($d['name'] ?? '')) . '</td><td>' . cad_h(cad_sc_geom_text(is_array($d['before'] ?? null) ? $d['before'] : null)) . '</td><td>' . cad_h(cad_sc_geom_text(is_array($d['after'] ?? null) ? $d['after'] : null)) . '</td><td class="' . ($same === false ? 'sc-bad' : '') . '">' . $verdict . '</td></tr>';
        }
        $h .= '</tbody></table>';
    }
    if (!empty($res['steps']) && is_array($res['steps'])) {
        $h .= '<details class="sc-steps"><summary>Details</summary><ul>';
        foreach ($res['steps'] as $s) {
            $h .= '<li>' . cad_h((string)$s) . '</li>';
        }
        $h .= '</ul></details>';
    }
    $h .= '</div>';
    return $h;
}

function cad_sc_update_js(): string {
    return <<<'JS'
<script>
(function () {
  var form = document.querySelector('form.sc-update-form');
  var box = document.getElementById('sc-update-progress');
  if (!box) return;
  var statusBase = form ? form.getAttribute('data-status') : null;
  var timerEl = null;
  var timerId = null;
  var timeState = null;
  var localStart = null;
  var localStage = null;
  var localStageStart = 0;
  function now() { return (window.performance && window.performance.now) ? window.performance.now() : Date.now(); }
  function fmt(sec) {
    sec = Math.max(0, Math.floor(sec));
    var h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
    return (h ? h + 'h ' : '') + (h || m ? m + 'm ' : '') + s + 's';
  }
  function tick() {
    if (!timerEl || !timeState) return;
    var delta = timeState.running ? Math.max(0, (now() - timeState.at) / 1000) : 0;
    timerEl.textContent = 'Elapsed: ' + fmt(timeState.total + delta) +
      (timeState.running ? ' \u00b7 Current step: ' + fmt(timeState.step + delta) : '');
  }
  function stopTimer() {
    if (timerId !== null) {
      clearInterval(timerId);
      timerId = null;
    }
  }
  function render(job) {
    var t = now();
    if (localStart === null) localStart = t;
    var stageKey = (job.stage || job.state || '') + '|' + (job.percent || 0);
    if (localStage !== stageKey) {
      localStage = stageKey;
      localStageStart = t;
    }
    box.hidden = false;
    var pct = Math.max(0, Math.min(100, parseInt(job.percent || 0, 10)));
    box.innerHTML = '';
    var line = document.createElement('p');
    line.textContent = (job.stage || job.state || '') + ' (' + pct + '%)';
    box.appendChild(line);
    var bar = document.createElement('div');
    bar.className = 'sc-bar';
    var fill = document.createElement('div');
    fill.className = 'sc-bar-fill';
    fill.style.width = pct + '%';
    bar.appendChild(fill);
    box.appendChild(bar);
    var active = job.state !== 'done' && job.state !== 'failed';
    timerEl = document.createElement('p');
    timerEl.className = 'muted small sc-elapsed';
    box.appendChild(timerEl);
    timeState = {
      at: t,
      running: active,
      total: typeof job.elapsed === 'number' ? job.elapsed : (t - localStart) / 1000,
      step: typeof job.stage_elapsed === 'number' ? job.stage_elapsed : (t - localStageStart) / 1000
    };
    tick();
    if (active) {
      if (timerId === null) timerId = setInterval(tick, 1000);
    } else {
      stopTimer();
    }
    if (job.state === 'failed') {
      var e = document.createElement('p');
      e.className = 'flash err';
      e.textContent = job.error || 'The update failed.';
      box.appendChild(e);
    }
  }
  function poll(id) {
    if (!statusBase) return;
    fetch(statusBase + encodeURIComponent(id), {credentials: 'same-origin', headers: {'Accept': 'application/json'}, cache: 'no-store'})
      .then(function (r) { return r.json(); })
      .then(function (job) {
        render(job);
        if (job.state === 'done') {
          window.location.reload();
        } else if (job.state !== 'failed') {
          setTimeout(function () { poll(id); }, 1500);
        } else if (form) {
          var b = form.querySelector('button');
          if (b) b.disabled = false;
        }
      })
      .catch(function () { setTimeout(function () { poll(id); }, 3000); });
  }
  var running = box.getAttribute('data-job');
  if (running) poll(running);
  if (form) {
    form.addEventListener('submit', function (ev) {
      if (!window.fetch) return;
      ev.preventDefault();
      var btn = form.querySelector('button');
      if (btn) btn.disabled = true;
      var data = new FormData(form);
      data.append('ajax', '1');
      localStart = null;
      localStage = null;
      render({state: 'running', stage: 'Starting update', percent: 1});
      fetch(form.getAttribute('action'), {method: 'POST', body: data, credentials: 'same-origin', headers: {'Accept': 'application/json'}})
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (!res.ok || !res.id) {
            render({state: 'failed', stage: 'Failed', percent: 0, error: res.error || 'Could not start the update.'});
            if (btn) btn.disabled = false;
            return;
          }
          poll(res.id);
        })
        .catch(function () { form.submit(); });
    });
  }
})();
</script>
JS;
}

// ------------------------------------------------------------------ rebuild

/** Run php or python3 (project generator scripts) with an argv array and a timeout. */
function cad_sc_proc(array $argv, string $cwd, int $timeout = 300): array {
    if ($argv === [] || !in_array($argv[0], ['/usr/local/bin/php', '/usr/bin/python3'], true)) {
        return ['code' => 127, 'stdout' => '', 'stderr' => 'refused', 'timed_out' => false];
    }
    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $env = ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'HOME' => '/tmp', 'LANG' => 'C.UTF-8'];
    $proc = @proc_open($argv, $desc, $pipes, $cwd, $env);
    if (!is_resource($proc)) {
        return ['code' => 127, 'stdout' => '', 'stderr' => 'could not start ' . basename($argv[0]), 'timed_out' => false];
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $err = '';
    $timedOut = false;
    $start = microtime(true);
    while (true) {
        $out .= stream_get_contents($pipes[1]) ?: '';
        $err .= stream_get_contents($pipes[2]) ?: '';
        $st = proc_get_status($proc);
        if (!$st['running']) {
            break;
        }
        if (microtime(true) - $start > $timeout) {
            $timedOut = true;
            cad_kill_tree((int)$st['pid'], 9);
            break;
        }
        usleep(50000);
    }
    $out .= stream_get_contents($pipes[1]) ?: '';
    $err .= stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($timedOut) {
        $code = 124;
    }
    return ['code' => (int)$code, 'stdout' => $out, 'stderr' => $err, 'timed_out' => $timedOut];
}

function cad_sc_mkdir(string $dir): bool {
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }
    return true;
}

/** Copy a rebuilt file over its destination (the destination may be read-only but in a writable folder). */
function cad_sc_install(string $from, string $to): bool {
    $dir = dirname($to);
    if (!cad_sc_mkdir($dir)) {
        return false;
    }
    $tmp = $dir . '/.sc-upd-' . bin2hex(random_bytes(4)) . '.tmp';
    if (!@copy($from, $tmp)) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, is_file($to) ? ((fileperms($to) & 0777) | 0640) : 0664);
    if (is_file($to) && !is_writable($to) && is_writable($dir)) {
        @unlink($to);
    }
    if (!@rename($tmp, $to)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/** Whether the build command wrote a complete measurement, so a separate eval is unnecessary. */
function cad_sc_run_measurement_ok(string $path): bool {
    if (!is_file($path)) {
        return false;
    }
    $m = json_decode((string)file_get_contents($path), true);
    if (!is_array($m) || !isset($m['bodies']) || !is_array($m['bodies']) || !array_is_list($m['bodies']) || !empty($m['error'])) {
        return false;
    }
    if (isset($m['body_count']) && (int)$m['body_count'] !== count($m['bodies'])) {
        return false;
    }
    if (!empty($m['total']['open_bodies_skipped'])) {
        return false;
    }
    foreach ($m['bodies'] as $b) {
        if (!is_array($b) || !isset($b['volume_mm3']) || !is_numeric($b['volume_mm3']) || !is_finite((float)$b['volume_mm3'])) {
            return false;
        }
        foreach (['min', 'max'] as $side) {
            $v = $b['bbox'][$side] ?? null;
            if (!is_array($v)) {
                return false;
            }
            for ($k = 0; $k < 3; $k++) {
                if (!isset($v[$k]) || !is_numeric($v[$k]) || !is_finite((float)$v[$k])) {
                    return false;
                }
            }
        }
    }
    return true;
}

/** Summarize a measure.json: body count, total volume, overall bbox size. */
function cad_sc_measure_summary(?string $path): ?array {
    if ($path === null || !is_file($path)) {
        return null;
    }
    $m = json_decode((string)file_get_contents($path), true);
    if (!is_array($m) || !is_array($m['bodies'] ?? null)) {
        return null;
    }
    $vol = 0.0;
    $min = [INF, INF, INF];
    $max = [-INF, -INF, -INF];
    $n = 0;
    foreach ($m['bodies'] as $b) {
        if (!is_array($b)) {
            continue;
        }
        $n++;
        $vol += (float)($b['volume_mm3'] ?? 0);
        $bb = $b['bbox'] ?? null;
        if (is_array($bb) && is_array($bb['min'] ?? null) && is_array($bb['max'] ?? null)) {
            for ($k = 0; $k < 3; $k++) {
                $min[$k] = min($min[$k], (float)$bb['min'][$k]);
                $max[$k] = max($max[$k], (float)$bb['max'][$k]);
            }
        }
    }
    $bbox = [];
    for ($k = 0; $k < 3; $k++) {
        $bbox[] = is_finite($min[$k]) && is_finite($max[$k]) ? round($max[$k] - $min[$k], 3) : null;
    }
    return ['bodies' => $n, 'volume' => round($vol, 3), 'bbox' => $bbox];
}

function cad_sc_geom_same(?array $a, ?array $b): ?bool {
    if ($a === null || $b === null) {
        return null;
    }
    if ((int)$a['bodies'] !== (int)$b['bodies']) {
        return false;
    }
    $va = (float)$a['volume'];
    $vb = (float)$b['volume'];
    if (abs($va - $vb) > max(0.01, 1e-5 * max(abs($va), abs($vb)))) {
        return false;
    }
    for ($k = 0; $k < 3; $k++) {
        $x = $a['bbox'][$k] ?? null;
        $y = $b['bbox'][$k] ?? null;
        if ($x === null || $y === null) {
            continue;
        }
        if (abs((float)$x - (float)$y) > 0.01) {
            return false;
        }
    }
    return true;
}

/** Design sources to rebuild: one per basename, preferring the .json recipe over its saved .sc. */
function cad_sc_design_sources(string $slug): array {
    $byBase = [];
    foreach (cad_design_files($slug) as $f) {
        $base = pathinfo($f['name'], PATHINFO_FILENAME);
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
        if (!isset($byBase[$base]) || $ext === 'json') {
            $byBase[$base] = $f['rel'];
        }
    }
    ksort($byBase);
    return $byBase;
}

function cad_sc_validation_off(string $slug): bool {
    $g = cad_project_meta($slug)['generator'] ?? null;
    $name = is_array($g) ? (string)($g['name'] ?? '') : '';
    return in_array($name, ['bit-holder', 'gridfinity-bin'], true);
}

/**
 * Regenerate design sources with the project's own generator script into $work.
 * Returns ['ran' => bool, 'changed' => [rel...], 'notes' => [...] , 'files' => [rel => temp path]].
 */
function cad_sc_run_project_generator(string $slug, string $work, array &$notes): array {
    $dir = CAD_DESIGNS . '/' . $slug;
    $out = ['ran' => false, 'files' => []];
    $gen = $work . '/gen';
    cad_sc_mkdir($gen);
    $scripts = [];
    foreach (glob($dir . '/*.py') ?: [] as $p) {
        if (preg_match('/^(generate|gen)_.*\.py$/', basename($p))) {
            $scripts[] = $p;
        }
    }
    foreach (glob($dir . '/generate_*.php') ?: [] as $p) {
        $scripts[] = $p;
    }
    foreach ($scripts as $script) {
        $name = basename($script);
        cad_job_stage_safe('Running project generator ' . $name, 7);
        $src = (string)file_get_contents($script);
        $stage = $gen . '/' . pathinfo($name, PATHINFO_FILENAME);
        cad_sc_mkdir($stage);
        $r = null;
        if (str_ends_with($name, '.py')) {
            // No is_file() check here: open_basedir does not list /usr/bin/python3. cad_sc_proc reports a failure to start.
            if (str_contains($src, "'--out-dir'") || str_contains($src, '"--out-dir"')) {
                $r = cad_sc_proc(['/usr/bin/python3', $script, '--out-dir', $stage], $dir, 300);
            } elseif (preg_match('/add_argument\(\s*[\'"]--out[\'"]/', $src)) {
                $target = null;
                foreach (cad_sc_design_sources($slug) as $base => $rel) {
                    if (str_ends_with($rel, '.json')) {
                        $target = $base . '.json';
                        break;
                    }
                }
                if ($target === null) {
                    continue;
                }
                $r = cad_sc_proc(['/usr/bin/python3', $script, '--out', $stage . '/' . $target], $dir, 300);
            } else {
                $notes[] = 'Skipped ' . $name . ': no --out/--out-dir option, so it cannot write to a scratch folder.';
                continue;
            }
        } else {
            if (!preg_match('/Usage:\s*php\s+' . preg_quote($name, '/') . '\s+generator-params\.json\s+output\.json/', $src)) {
                $notes[] = 'Skipped ' . $name . ': it has no standalone command-line mode; the saved design JSON is rebuilt instead.';
                continue;
            }
            $params = $dir . '/generator-params.json';
            if (!is_file($params)) {
                $notes[] = 'Skipped ' . $name . ': generator-params.json is missing.';
                continue;
            }
            $target = null;
            foreach (cad_sc_design_sources($slug) as $base => $rel) {
                if (str_ends_with($rel, '.json')) {
                    $target = $base . '.json';
                    break;
                }
            }
            if ($target === null) {
                continue;
            }
            $r = cad_sc_proc(['/usr/local/bin/php', $script, $params, $stage . '/' . $target], $dir, 300);
        }
        if ($r === null) {
            continue;
        }
        if ($r['code'] !== 0) {
            $notes[] = 'Generator ' . $name . ' failed: ' . mb_substr(trim($r['stderr'] !== '' ? $r['stderr'] : $r['stdout']), 0, 300) . '. The saved design JSON is rebuilt instead.';
            continue;
        }
        $out['ran'] = true;
        $produced = 0;
        foreach (glob($stage . '/*.json') ?: [] as $f) {
            $rel = basename($f);
            if (!is_file($dir . '/' . $rel) || !cad_path_is_design($f)) {
                continue;
            }
            $out['files'][$rel] = $f;
            $produced++;
        }
        $notes[] = 'Ran project generator ' . $name . ' (' . $produced . ' design file' . ($produced === 1 ? '' : 's') . ').';
    }
    return $out;
}

/** Plate layout of an existing .3mf: list of [base, label] in plate order, or null. */
function cad_sc_3mf_plates(string $path): ?array {
    try {
        $z = cad_zip_read($path);
    } catch (Throwable $e) {
        return null;
    }
    $ms = $z['Metadata/model_settings.config'] ?? '';
    if ($ms === '') {
        return null;
    }
    $objects = [];
    if (preg_match_all('/<object id="(\d+)">(.*?)<\/object>/s', $ms, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            $name = preg_match('/<metadata key="name" value="([^"]*)"/', $m[2], $n) ? html_entity_decode($n[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : '';
            $src = preg_match('/<metadata key="source_file" value="([^"]*)"/', $m[2], $s) ? html_entity_decode($s[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : '';
            $objects[$m[1]] = ['name' => $name, 'src' => $src];
        }
    }
    $plates = [];
    if (preg_match_all('/<plate>(.*?)<\/plate>/s', $ms, $pm, PREG_SET_ORDER)) {
        foreach ($pm as $p) {
            $ids = [];
            preg_match_all('/<metadata key="object_id" value="(\d+)"/', $p[1], $om);
            foreach ($om[1] as $oid) {
                $ids[] = $oid;
            }
            if (count($ids) !== 1 || !isset($objects[$ids[0]]) || $objects[$ids[0]]['src'] === '') {
                return null; // multi-object plates or unknown sources: leave this file alone
            }
            $plates[] = ['base' => pathinfo($objects[$ids[0]]['src'], PATHINFO_FILENAME), 'label' => $objects[$ids[0]]['name']];
        }
    }
    return $plates ?: null;
}


/** Vertex coordinates of a 3MF object model, as a comparable multiset signature. */
function cad_sc_model_signature(string $xml): string {
    if (!preg_match_all('/<vertex x="([^"]*)" y="([^"]*)" z="([^"]*)"/', $xml, $m, PREG_SET_ORDER)) {
        return '';
    }
    $v = [];
    foreach ($m as $r) {
        $v[] = sprintf('%.3f,%.3f,%.3f', (float)$r[1] + 0.0, (float)$r[2] + 0.0, (float)$r[3] + 0.0);
    }
    sort($v, SORT_STRING);
    return count($v) . ':' . md5(implode(';', $v));
}

/**
 * Rebuild the meshes inside an existing project .3mf from freshly built STLs, keeping the
 * file's own print settings, plate layout, placements, UUIDs and per-object settings.
 * Each mesh keeps the orientation (flip / rotation) it already had in the file.
 * $designs: list of ['base' => ..., 'stl' => path].
 * @return array{ok:bool, error:string}
 */
function cad_sc_rebuild_3mf(string $slug, array $designs, string $dest, string $original): array {
    try {
        $z = cad_zip_read($original);
        $stlByBase = [];
        foreach ($designs as $d) {
            $stlByBase[$d['base']] = $d['stl'];
        }
        $ms = $z['Metadata/model_settings.config'] ?? '';
        $model = $z['3D/3dmodel.model'] ?? '';
        if ($ms === '' || $model === '') {
            return ['ok' => false, 'error' => 'not a Bambu Studio project'];
        }
        $tmpDir = sys_get_temp_dir() . '/cad-sc3mf-' . bin2hex(random_bytes(6));
        if (!@mkdir($tmpDir, 0700, true)) {
            return ['ok' => false, 'error' => 'could not create a temporary folder'];
        }
        try {
            if (!preg_match_all('/<object id="(\d+)">(.*?)<\/object>/s', $ms, $objs, PREG_SET_ORDER)) {
                return ['ok' => false, 'error' => 'no objects in model settings'];
            }
            foreach ($objs as $o) {
                $oid = $o[1];
                if (preg_match_all('/<part\b/', $o[2]) !== 1) {
                    return ['ok' => false, 'error' => 'object ' . $oid . ' has several parts'];
                }
                if (!preg_match('/<part id="(\d+)"/', $o[2], $pm) || !preg_match('/<metadata key="source_file" value="([^"]*)"/', $o[2], $sm)) {
                    return ['ok' => false, 'error' => 'object ' . $oid . ' has no source file'];
                }
                $meshId = (int)$pm[1];
                $base = pathinfo(html_entity_decode($sm[1], ENT_QUOTES | ENT_XML1, 'UTF-8'), PATHINFO_FILENAME);
                if (!isset($stlByBase[$base])) {
                    return ['ok' => false, 'error' => 'no rebuilt STL for ' . $base];
                }
                // Component that places this mesh: <component p:path="/3D/Objects/object_N.model" objectid="meshId" .../>
                $path = '';
                if (preg_match_all('/<component\b[^>]*>/', $model, $cm)) {
                    foreach ($cm[0] as $c) {
                        if (preg_match('/objectid="' . $meshId . '"/', $c) && preg_match('/p:path="([^"]+)"/', $c, $pp)) {
                            $path = ltrim($pp[1], '/');
                            break;
                        }
                    }
                }
                if ($path === '' || !isset($z[$path])) {
                    return ['ok' => false, 'error' => 'mesh file for object ' . $oid . ' not found'];
                }
                $existing = $z[$path];
                $stl = $stlByBase[$base];
                $bb = cad_stl_bbox($stl);
                $ruleRotate = ($bb['width'] > CAD_3MF_BED && $bb['depth'] <= CAD_3MF_BED);
                $ruleFlip = cad_3mf_project_flip_z($slug);
                $combos = [[$ruleFlip, $ruleRotate], [!$ruleFlip, $ruleRotate], [$ruleFlip, !$ruleRotate], [!$ruleFlip, !$ruleRotate]];
                $want = cad_sc_model_signature($existing);
                $chosen = null;
                $fallback = null;
                $i = 0;
                foreach ($combos as [$flip, $rot]) {
                    $cand = $tmpDir . '/cand-' . $meshId . '-' . ($i++) . '.model';
                    $info = cad_stl_to_object_model($stl, $cand, $meshId, $rot, $flip);
                    if ($fallback === null) {
                        $fallback = [$cand, $info];
                    }
                    if ($want !== '' && cad_sc_model_signature((string)file_get_contents($cand)) === $want) {
                        $chosen = [$cand, $info];
                        break;
                    }
                }
                if ($chosen === null) {
                    $chosen = $fallback; // geometry changed: use the project's normal orientation
                }
                [$cand, $info] = $chosen;
                $new = (string)file_get_contents($cand);
                // Keep the mesh object's UUID from the existing file.
                if (preg_match('/<object id="\d+" p:UUID="([^"]+)"/', $existing, $eu)) {
                    $new = preg_replace('/(<object id="\d+" p:UUID=")[^"]+(")/', '${1}' . $eu[1] . '${2}', $new, 1) ?? $new;
                }
                if (cad_sc_model_signature($new) === $want) {
                    continue; // same mesh: keep the stored entry byte for byte
                }
                $z[$path] = $new;
                $fc = (string)$info['triangles'];
                $ms = preg_replace_callback('/(<object id="' . $oid . '">)(.*?)(<\/object>)/s', static function ($mm) use ($fc) {
                    return $mm[1] . (preg_replace('/face_count="\d+"/', 'face_count="' . $fc . '"', $mm[2]) ?? $mm[2]) . $mm[3];
                }, $ms) ?? $ms;
            }
            $z['Metadata/model_settings.config'] = $ms;
            cad_zip_write($dest, $z);
        } finally {
            cad_rmdir_tree($tmpDir);
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
    return ['ok' => true, 'error' => ''];
}

/**
 * Rebuild one project with the running SolidCraft. Runs inside the job worker.
 * @return array result record
 */
function cad_sc_update_project(string $slug, array $user): array {
    $res = ['ok' => false, 'slug' => $slug, 'from' => '', 'to' => cad_solidcraft_version(), 'designs' => [], 'steps' => [], 'message' => '',
        'started_at' => gmdate('Y-m-d\TH:i:s\Z'), 'finished_at' => '', 'by' => cad_user_display_name($user)];
    $dir = CAD_DESIGNS . '/' . $slug;
    $res['from'] = cad_project_solidcraft_version($slug);
    $fail = static function (string $msg) use (&$res, $slug): array {
        $res['ok'] = false;
        $res['message'] = $msg;
        $res['finished_at'] = gmdate('Y-m-d\TH:i:s\Z');
        return $res;
    };
    if (!cad_slug_ok($slug) || !is_dir($dir)) {
        return $fail('Project not found.');
    }
    if (cad_rev_dirty($slug)) {
        return $fail('The project has uncommitted changes. Commit or discard them before updating its files.');
    }
    $work = sys_get_temp_dir() . '/cad-scupd-' . bin2hex(random_bytes(6));
    if (!cad_sc_mkdir($work)) {
        return $fail('Could not create a temporary folder.');
    }
    $backup = $work . '/backup';
    cad_sc_mkdir($backup);
    $installs = []; // list of [from, to, existed]
    $thumbBuilds = [];
    $notes = &$res['steps'];
    $validation = cad_sc_validation_off($slug) ? ['--validation', 'off'] : [];

    try {
        // 1. Project generator scripts.
        cad_job_stage_safe('Checking project generator scripts', 5);
        $gen = cad_sc_run_project_generator($slug, $work, $notes);
        $sources = cad_sc_design_sources($slug);
        if (!$sources) {
            throw new RuntimeException('The project has no design files to rebuild.');
        }

        // 2. Build every design into the scratch folder.
        $built = $work . '/built';
        cad_sc_mkdir($built);
        $i = 0;
        $count = count($sources);
        foreach ($sources as $base => $rel) {
            $i++;
            $suffix = ' (' . $i . '/' . $count . ')';
            $sub = static function (string $text, float $fraction) use ($i, $count, $suffix): void {
                $pct = 10 + (int)floor(60 * (($i - 1) + $fraction) / max(1, $count));
                cad_job_stage_safe($text . $suffix, $pct);
            };
            $sub('Building STEP, STL and SC and measuring ' . $base, 0.0);
            $src = $dir . '/' . $rel;
            if (isset($gen['files'][$base . '.json']) && str_ends_with($rel, '.json')) {
                $src = $gen['files'][$base . '.json'];
            }
            $od = $built . '/' . $base;
            cad_sc_mkdir($od);
            $measure = $od . '/' . $base . '.measure.json';
            // The build writes the same body measurements as eval, so one pass does both.
            $run = cad_proc(array_merge([CAD_CLI, 'run', $src, '--out', $od . '/' . $base . '.step', '--out', $od . '/' . $base . '.stl', '--save', $od . '/' . $base . '.sc', '--json-out', $measure], $validation), dirname($src), CAD_BUILD_TIMEOUT);
            if ($run['code'] !== 0 || !is_file($od . '/' . $base . '.stl')) {
                throw new RuntimeException('Building ' . $rel . ' failed: ' . mb_substr(trim($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']), 0, 400));
            }
            if (cad_sc_run_measurement_ok($measure)) {
                $sub('Reading measurements for ' . $base, 0.75);
            } else {
                // Older or incomplete build reports: measure separately, as before.
                $sub('Measuring ' . $base, 0.75);
                @unlink($measure);
                $ev = cad_proc(array_merge([CAD_CLI, 'eval', $src, '--json-out', $measure], $validation), dirname($src), CAD_BUILD_TIMEOUT);
                if ($ev['code'] !== 0 || !is_file($measure)) {
                    throw new RuntimeException('Measuring ' . $rel . ' failed: ' . mb_substr(trim($ev['stderr'] !== '' ? $ev['stderr'] : $ev['stdout']), 0, 400));
                }
            }
            $sub('Comparing ' . $base . ' to the previous geometry', 0.82);
            // Previous geometry: committed export measurement, else measure the previous saved .sc/.stl source.
            $prevPath = CAD_EXPORTS . '/' . $slug . '/' . $base . '/' . $base . '.measure.json';
            $before = cad_sc_measure_summary($prevPath);
            if ($before === null) {
                $prevSrc = is_file($dir . '/' . $base . '.sc') ? $dir . '/' . $base . '.sc' : $dir . '/' . $rel;
                // Reuse the last successful update's measurement only if the previous file is exactly the same.
                $lastUpdate = cad_sc_last_result($slug);
                if ($lastUpdate !== null && !empty($lastUpdate['ok']) && is_file($prevSrc)) {
                    $prevHash = hash_file('sha256', $prevSrc);
                    foreach ((array)($lastUpdate['designs'] ?? []) as $lastDesign) {
                        $cached = $lastDesign['after'] ?? null;
                        if (($lastDesign['name'] ?? null) === (string)$base
                            && ($lastDesign['cache_file'] ?? null) === basename($prevSrc)
                            && is_string($prevHash) && ($lastDesign['cache_sha256'] ?? null) === $prevHash
                            && is_array($cached) && isset($cached['bodies'], $cached['volume'], $cached['bbox'])
                            && is_array($cached['bbox']) && count($cached['bbox']) === 3) {
                            $before = $cached;
                            break;
                        }
                    }
                }
                if ($before === null) {
                    $pm = $work . '/prev-' . $base . '.measure.json';
                    $sub('Measuring previous geometry of ' . $base, 0.83);
                    $pe = cad_proc(array_merge([CAD_CLI, 'eval', $prevSrc, '--json-out', $pm], $validation), dirname($prevSrc), CAD_BUILD_TIMEOUT);
                    if ($pe['code'] === 0) {
                        $before = cad_sc_measure_summary($pm);
                    }
                    $sub('Comparing ' . $base . ' to the previous geometry', 0.95);
                }
            }
            $after = cad_sc_measure_summary($measure);

            $res['designs'][] = ['name' => (string)$base, 'before' => $before, 'after' => $after, 'same' => cad_sc_geom_same($before, $after)];

            $thumbBuilds['_' . $base] = ['rel' => $rel, 'src' => $src];

            // Regenerated source JSON, only when the generator changed it.
            if ($src !== $dir . '/' . $rel && md5_file($src) !== md5_file($dir . '/' . $rel)) {
                $installs[] = [$src, $dir . '/' . $rel];
                $notes[] = 'Generator output ' . $rel . ' differs from the saved file and was updated.';
            }
            // Exports: refresh files that exist, and create the standard set when the folder is missing.
            $exDir = CAD_EXPORTS . '/' . $slug . '/' . $base;
            $any = false;
            foreach (['step', 'stl', 'sc', 'measure.json'] as $ext) {
                if (is_file($exDir . '/' . $base . '.' . $ext)) {
                    $installs[] = [$od . '/' . $base . '.' . $ext, $exDir . '/' . $base . '.' . $ext];
                    $any = true;
                }
            }
            if (!$any && !is_file($dir . '/' . $base . '.stl')) {
                foreach (['step', 'stl', 'sc', 'measure.json'] as $ext) {
                    $installs[] = [$od . '/' . $base . '.' . $ext, $exDir . '/' . $base . '.' . $ext];
                }
            }
            // Saved copies in the project folder.
            foreach (['sc', 'stl'] as $ext) {
                if (is_file($dir . '/' . $base . '.' . $ext)) {
                    $installs[] = [$od . '/' . $base . '.' . $ext, $dir . '/' . $base . '.' . $ext];
                }
            }
            if (is_file($dir . '/' . $base . '.sc') && !str_ends_with($rel, '.sc')) {
                // nothing else
            }
        }

        // 3. Install rebuilt design files and exports, keeping backups for rollback.
        cad_job_stage_safe('Saving rebuilt files', 72);
        $backups = []; // [to, backup path or null]
        $restore = static function () use (&$backups): void {
            foreach (array_reverse($backups) as [$to, $bk]) {
                if ($bk !== null) {
                    @copy($bk, $to);
                } else {
                    @unlink($to);
                }
            }
        };
        $put = static function (string $from, string $to) use (&$backups, $backup): bool {
            $bk = null;
            if (is_file($to)) {
                $bk = $backup . '/' . count($backups);
                if (!@copy($to, $bk)) {
                    return false;
                }
            }
            if (!cad_sc_install($from, $to)) {
                return false;
            }
            $backups[] = [$to, $bk];
            return true;
        };
        $short = static fn(string $p): string => str_replace([CAD_DESIGNS . '/', CAD_EXPORTS . '/'], ['designs/', 'exports/'], $p);
        try {
            foreach ($installs as [$from, $to]) {
                if (!is_file($from)) {
                    throw new RuntimeException('A rebuilt file is missing: ' . basename($from));
                }
                if (is_file($to) && md5_file($from) === md5_file($to)) {
                    continue;
                }
                if (!$put($from, $to)) {
                    throw new RuntimeException('Could not write ' . $short($to) . ' (permission denied?). No files were changed.');
                }
            }

            // 4. Print files (they are rebuilt from the freshly installed designs/exports).
            cad_job_stage_safe('Rebuilding print files', 78);
            $printDir = $dir . '/print-files';
            $make = $dir . '/make_3mf.php';
            $madeByScript = [];
            if (is_file($make)) {
                $stagePrint = $work . '/print';
                cad_sc_mkdir($stagePrint);
                $beforePrint = [];
                foreach (glob($printDir . '/*') ?: [] as $f) {
                    if (is_file($f)) {
                        $beforePrint[$f] = true;
                        copy($f, $stagePrint . '/' . basename($f));
                    }
                }
                $r = cad_sc_proc(['/usr/local/bin/php', $make], $dir, 900);
                $after = [];
                foreach (glob($printDir . '/*.3mf') ?: [] as $f) {
                    $madeByScript[basename($f)] = true;
                    $new = $stagePrint . '/new-' . basename($f);
                    copy($f, $new);
                    $after[$f] = $new;
                }
                // Put the originals back; the rebuilt files are installed below with backups.
                foreach ($beforePrint as $f => $_) {
                    copy($stagePrint . '/' . basename($f), $f);
                }
                foreach ($after as $f => $new) {
                    if (!isset($beforePrint[$f])) {
                        @unlink($f);
                    }
                }
                if ($r['code'] !== 0) {
                    throw new RuntimeException('make_3mf.php failed: ' . mb_substr(trim($r['stderr'] !== '' ? $r['stderr'] : $r['stdout']), 0, 400));
                }
                foreach ($after as $f => $new) {
                    if (!is_file($f) || md5_file($new) !== md5_file($f)) {
                        if (!$put($new, $f)) {
                            throw new RuntimeException('Could not write ' . $short($f) . '.');
                        }
                    }
                }
                $notes[] = 'Ran make_3mf.php for the print files.';
            }
            foreach (glob($printDir . '/*.3mf') ?: [] as $f) {
                $name = basename($f);
                if (isset($madeByScript[$name])) {
                    continue;
                }
                $plates = cad_sc_3mf_plates($f);
                if ($plates === null) {
                    $notes[] = 'Left ' . $name . ' unchanged: its plate layout could not be read.';
                    continue;
                }
                $designs = [];
                $missing = false;
                foreach ($plates as $p) {
                    if (!isset($sources[$p['base']]) || !is_file($built . '/' . $p['base'] . '/' . $p['base'] . '.stl')) {
                        $missing = true;
                        break;
                    }
                    $designs[] = ['base' => $p['base'], 'stl' => $built . '/' . $p['base'] . '/' . $p['base'] . '.stl'];
                }
                if ($missing || !$designs) {
                    $notes[] = 'Left ' . $name . ' unchanged: its plates do not match the project design files.';
                    continue;
                }
                $thumbPrintCount = count(glob($printDir . '/*.3mf') ?: []);
                $printDone = $printDone ?? 0;
                cad_job_stage_safe('Rebuilding print file ' . $name, 80 + (int)floor(7 * $printDone / max(1, $thumbPrintCount)));
                $printDone++;
                $tmp3 = $work . '/3mf-' . $name;
                $b = cad_sc_rebuild_3mf($slug, $designs, $tmp3, $f);
                if (!$b['ok']) {
                    throw new RuntimeException('Rebuilding ' . $name . ' failed: ' . $b['error']);
                }
                if (md5_file($tmp3) !== md5_file($f)) {
                    // Compare contents rather than zip bytes (timestamps differ): compare entries below.
                    $same = false;
                    try {
                        $za = cad_zip_read($tmp3);
                        $zb = cad_zip_read($f);
                        $same = count($za) === count($zb);
                        foreach ($za as $k => $v) {
                            if (!isset($zb[$k]) || $zb[$k] !== $v) {
                                $same = false;
                                break;
                            }
                        }
                    } catch (Throwable $e) {
                        $same = false;
                    }
                    if (!$same && !$put($tmp3, $f)) {
                        throw new RuntimeException('Could not write ' . $short($f) . '.');
                    }
                }
                $notes[] = 'Rebuilt ' . $name . ' (' . count($designs) . ' plate' . (count($designs) === 1 ? '' : 's') . ') with its existing print settings.';
            }

            // 5. Thumbnail.
            cad_job_stage_safe('Rendering thumbnail', 88);
            // Reuse the STLs from this build when the thumbnail source is still the file we saved.
            $thumbStls = [];
            $sameFile = static fn(string $x, string $y): bool => is_file($x) && is_file($y) && filesize($x) === filesize($y) && hash_file('sha256', $x) === hash_file('sha256', $y);
            $designFiles = cad_design_files($slug);
            foreach ($sources as $base => $rel) {
                $od = $built . '/' . $base;
                $stl = $od . '/' . $base . '.stl';
                if (!is_file($stl) || filesize($stl) < 84 || !isset($thumbBuilds['_' . $base])) {
                    continue;
                }
                foreach ($designFiles as $df) {
                    $ext = strtolower(pathinfo($df['name'], PATHINFO_EXTENSION));
                    $path = $dir . '/' . $df['rel'];
                    $matches = false;
                    if ($df['rel'] === $rel) {
                        $matches = $sameFile($path, $thumbBuilds['_' . $base]['src']);
                    } elseif ($ext === 'sc' && pathinfo($df['name'], PATHINFO_FILENAME) === (string)$base) {
                        $matches = $sameFile($path, $od . '/' . $base . '.sc');
                    }
                    if ($matches) {
                        $thumbStls['_path_' . $path] = $stl;
                    }
                }
            }
            $meta = cad_project_meta($slug);
            if (cad_thumb_generated($slug, $meta)) {
                foreach (cad_thumb_generated($slug, $meta) as $tf) {
                    $tp = $dir . '/photos/' . $tf;
                    if (is_file($tp)) {
                        $bk = $backup . '/thumb-' . $tf;
                        copy($tp, $bk);
                        $backups[] = [$tp, $bk];
                    }
                }
                $t = cad_thumb_update($slug, 'auto', $thumbStls);
                $notes[] = $t['ok'] ? ('Thumbnail: ' . ($t['changed'] ? 're-rendered' : 'unchanged') . '.') : ('Thumbnail not re-rendered: ' . $t['message']);
            } else {
                $notes[] = 'No generated thumbnail to refresh.';
            }

            // 6. Stamp and commit as a record update (no new revision label).
            cad_job_stage_safe('Recording SolidCraft version', 94);
            $pj = $dir . '/project.json';
            if (is_file($pj)) {
                $bk = $backup . '/project.json';
                copy($pj, $bk);
                $backups[] = [$pj, $bk];
            }
            $to = cad_solidcraft_version();
            $doc = cad_sc_raw_meta($slug);
            if ($doc === null) {
                throw new RuntimeException('Could not read project.json.');
            }
            $doc['solidcraft_version'] = $to;
            $doc['solidcraft_built_at'] = gmdate('Y-m-d\TH:i:s\Z');
            if (!cad_sc_raw_meta_write($slug, $doc)) {
                throw new RuntimeException('Could not write project.json (permission denied?).');
            }
            cad_job_stage_safe('Committing updated files', 97);
            $changed = [];
            $st = cad_git(['status', '--porcelain', '--untracked-files=all', '--', $slug]);
            foreach (explode("\n", $st['stdout']) as $line) {
                if (trim($line) !== '') {
                    $changed[] = substr($line, 3);
                }
            }
            $fromTxt = $res['from'] !== '' ? $res['from'] : 'unknown';
            if ($changed) {
                $c = cad_git_commit_paths([$slug], 'Update ' . $slug . ' files to SolidCraft ' . $to . ' (built with ' . $fromTxt . ')', $user);
                if ($c['code'] !== 0 && !str_contains($c['stdout'] . $c['stderr'], 'nothing to commit')) {
                    throw new RuntimeException('Files were rebuilt, but the Git commit failed: ' . trim($c['stderr'] . ' ' . $c['stdout']));
                }
                $notes[] = 'Committed ' . count($changed) . ' changed file' . (count($changed) === 1 ? '' : 's') . ' to the designs repo as a record update.';
            } else {
                $notes[] = 'No project files changed.';
            }
            $diffs = array_filter($res['designs'], static fn($d) => ($d['same'] ?? null) === false);
            // Remember measurements for the next update, tied to the exact saved file.
            foreach ($res['designs'] as $di => $design) {
                $cb = (string)$design['name'];
                if (!isset($thumbBuilds['_' . $cb]) || !is_array($design['after'] ?? null)) {
                    continue;
                }
                $currentFile = is_file($dir . '/' . $cb . '.sc') ? $dir . '/' . $cb . '.sc' : $dir . '/' . $thumbBuilds['_' . $cb]['rel'];
                $expectedFile = is_file($dir . '/' . $cb . '.sc') ? $built . '/' . $cb . '/' . $cb . '.sc' : $thumbBuilds['_' . $cb]['src'];
                if (is_file($currentFile) && is_file($expectedFile)) {
                    $hash = hash_file('sha256', $currentFile);
                    if (is_string($hash) && $hash === hash_file('sha256', $expectedFile)) {
                        $res['designs'][$di]['cache_file'] = basename($currentFile);
                        $res['designs'][$di]['cache_sha256'] = $hash;
                    }
                }
            }
            $res['ok'] = true;
            $res['message'] = 'Updated ' . $slug . ' from SolidCraft ' . $fromTxt . ' to ' . $to . '. '
                . ($diffs ? count($diffs) . ' design' . (count($diffs) === 1 ? '' : 's') . ' changed geometry; check the comparison below.' : 'Geometry matches the previous build (body count, volume and bounding box).');
            $res['changed_files'] = $changed;
        } catch (Throwable $e) {
            $restore();
            $res['ok'] = false;
            $res['message'] = $e->getMessage();
            if ($backups) {
                $res['message'] .= ' The previous files were restored.';
            }
        }
    } catch (Throwable $e) {
        $res['ok'] = false;
        $res['message'] = $e->getMessage();
    }
    cad_rmdir_tree($work);
    $res['finished_at'] = gmdate('Y-m-d\TH:i:s\Z');
    if (cad_sc_mkdir(CAD_SC_RESULT_DIR)) {
        @file_put_contents(cad_sc_result_path($slug), json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    return $res;
}

// ------------------------------------------------------------------ HTTP

/** POST /project/<slug>/update-files */
function cad_sc_update_post(array $user, string $slug): void {
    $back = '/project/' . rawurlencode($slug) . '#solidcraft-version';
    $ajax = (string)($_POST['ajax'] ?? '') === '1';
    $reply = static function (array $data, int $code = 200) use ($ajax, $back): void {
        if ($ajax) {
            cad_json_response($data, $code);
        }
        cad_flash((string)($data['error'] ?? $data['message'] ?? ''), !empty($data['ok']) ? 'ok' : 'err');
        cad_redirect($back);
    };
    if (!is_dir(CAD_DESIGNS . '/' . $slug) || !cad_can_view_project($slug, $user)) {
        cad_access_not_found();
    }
    if (!cad_can_manage_visibility($slug, $user)) {
        $reply(['ok' => false, 'error' => 'Only the project owner or a CAD Repo admin can update its files.'], 403);
    }
    if (!cad_csrf_ok()) {
        $reply(['ok' => false, 'error' => 'The form expired. Reload the page and try again.'], 403);
    }
    $active = cad_sc_active_job($slug);
    if ($active !== null) {
        $reply(['ok' => true, 'id' => $active, 'attached' => true]);
    }
    if (!cad_jobs_init()) {
        $reply(['ok' => false, 'error' => 'Could not create the job folder.'], 500);
    }
    $id = bin2hex(random_bytes(10));
    if (!@mkdir(cad_job_dir($id), 0775, true)) {
        $reply(['ok' => false, 'error' => 'Could not create the update job.'], 500);
    }
    @file_put_contents(cad_job_dir($id) . '/request.json', json_encode(['generator' => 'sc-update', 'user' => $user, 'post' => ['project' => $slug]], JSON_UNESCAPED_SLASHES));
    cad_job_write($id, ['id' => $id, 'generator' => 'sc-update', 'project' => $slug, 'user_key' => cad_job_user_key($user),
        'action' => 'update-files', 'state' => 'queued', 'stage' => 'Queued', 'percent' => 1, 'created' => microtime(true), 'pid' => 0]);
    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open(['/usr/bin/setsid', '-f', '/usr/local/bin/php', '-f', __DIR__ . '/job_worker.php', $id], $desc, $pipes, '/tmp');
    if (is_resource($proc)) {
        foreach ($pipes as $pp) {
            if (is_resource($pp)) {
                fclose($pp);
            }
        }
        proc_close($proc);
    } else {
        cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => 'Could not start the background update.']);
        $reply(['ok' => false, 'error' => 'Could not start the background update.'], 500);
    }
    if ($ajax) {
        cad_json_response(['ok' => true, 'id' => $id]);
    }
    cad_redirect('/generator-job?id=' . $id);
}

/** GET /project/<slug>/update-files/status?id= */
function cad_sc_update_status(array $user, string $slug): void {
    cad_session_release();
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
    $job = cad_job_read($id);
    if ($job === null || ($job['generator'] ?? '') !== 'sc-update' || ($job['project'] ?? '') !== $slug || !cad_can_view_project($slug, $user)) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Update job not found.']);
        return;
    }
    if (in_array($job['state'] ?? '', ['queued', 'running'], true)) {
        $pid = (int)($job['pid'] ?? 0);
        $age = microtime(true) - (float)($job['updated'] ?? $job['created'] ?? 0);
        if (($pid > 0 && !cad_pid_alive($pid) && $age > 5) || $age > CAD_SC_UPDATE_TIMEOUT + 300) {
            cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => 'The update stopped unexpectedly.']);
            $job = cad_job_read($id) ?? $job;
        }
    }
    $now = microtime(true);
    $startAt = (float)($job['created'] ?? $job['started'] ?? $now);
    $endAt = isset($job['finished']) ? (float)$job['finished'] : (!in_array($job['state'] ?? '', ['queued', 'running'], true) ? (float)($job['updated'] ?? $now) : $now);
    $stageAt = (float)($job['sc_stage_started'] ?? $startAt);
    $out = ['ok' => true, 'id' => $id, 'elapsed' => round(max(0.0, $endAt - $startAt), 3), 'stage_elapsed' => round(max(0.0, $endAt - $stageAt), 3), 'state' => (string)($job['state'] ?? ''), 'stage' => (string)($job['stage'] ?? ''), 'percent' => (int)($job['percent'] ?? 0)];
    if (($job['state'] ?? '') === 'failed') {
        $out['error'] = (string)($job['error'] ?? 'The update failed.');
    }
    echo json_encode($out, JSON_UNESCAPED_SLASHES);
}

/** Worker entry for generator "sc-update". */
function cad_sc_update_worker(string $id, array $req): void {
    $user = is_array($req['user'] ?? null) ? $req['user'] : [];
    $slug = strtolower(trim((string)($req['post']['project'] ?? '')));
    $GLOBALS['cad_current_job'] = $id;
    cad_job_update($id, ['state' => 'running', 'stage' => 'Starting', 'percent' => 2, 'pid' => getmypid(), 'started' => microtime(true)]);
    register_shutdown_function(static function () use ($id): void {
        $job = cad_job_read($id);
        if ($job !== null && in_array($job['state'] ?? '', ['queued', 'running'], true)) {
            cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => 'The update stopped unexpectedly.']);
        }
    });
    $lockFile = CAD_EXPORTS . '/.cad-jobs/sc-update.lock';
    $lock = @fopen($lockFile, 'c');
    if ($lock !== false) {
        cad_job_stage_safe('Waiting for other updates to finish', 3);
        flock($lock, LOCK_EX);
    }
    try {
        if (!cad_slug_ok($slug) || !cad_can_manage_visibility($slug, $user)) {
            cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => 'Not allowed to update this project.']);
            return;
        }
        $res = cad_sc_update_project($slug, $user);
        if (!empty($res['ok'])) {
            cad_job_update($id, ['state' => 'done', 'stage' => 'Done', 'percent' => 100, 'finished' => microtime(true), 'message' => $res['message']]);
        } else {
            cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => (string)$res['message'], 'finished' => microtime(true)]);
        }
    } catch (Throwable $e) {
        cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => 'The update failed: ' . $e->getMessage()]);
    } finally {
        if ($lock !== false) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
