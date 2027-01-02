<?php
/**
 * Background build jobs for the CAD Repo generators (Bit Holder, Bracket Generator).
 *
 * A generator POST validates the form, writes a job folder under
 * exports/.cad-jobs/<id>/ and starts job_worker.php detached (setsid). The
 * worker builds under the hard CLI timeout and writes status.json (stage,
 * percent). The page polls /generator-job/status (session lock released) and
 * then fetches /generator-job/download once.
 *
 * One build per user at a time: a per-user lock file names the running job.
 */

const CAD_JOBS_DIR = CAD_EXPORTS . '/.cad-jobs';
const CAD_JOB_TTL = 3600;

function cad_job_id_ok(string $id): bool {
    return (bool)preg_match('/^[a-f0-9]{20}$/', $id);
}

function cad_job_dir(string $id): string {
    return CAD_JOBS_DIR . '/' . $id;
}

function cad_job_user_key(array $user): string {
    return sha1((string)($user['sub'] ?? '') . '|' . (string)($user['login'] ?? ''));
}

function cad_jobs_init(): bool {
    if (!is_dir(CAD_JOBS_DIR) && !@mkdir(CAD_JOBS_DIR, 0775, true) && !is_dir(CAD_JOBS_DIR)) {
        return false;
    }
    return true;
}

function cad_job_read(string $id): ?array {
    if (!cad_job_id_ok($id)) {
        return null;
    }
    $raw = @file_get_contents(cad_job_dir($id) . '/status.json');
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $j = json_decode($raw, true);
    return is_array($j) ? $j : null;
}

function cad_job_write(string $id, array $job): void {
    $dir = cad_job_dir($id);
    $tmp = $dir . '/status.' . bin2hex(random_bytes(3)) . '.tmp';
    $job['updated'] = microtime(true);
    if (@file_put_contents($tmp, json_encode($job, JSON_UNESCAPED_SLASHES)) !== false) {
        @rename($tmp, $dir . '/status.json');
    }
}

function cad_job_update(string $id, array $fields): void {
    $job = cad_job_read($id);
    if ($job === null) {
        return;
    }
    if (($job['generator'] ?? '') === 'sc-update' && array_key_exists('stage', $fields) && $fields['stage'] !== ($job['stage'] ?? null)) {
        $fields['sc_stage_started'] = microtime(true);
    }
    cad_job_write($id, array_merge($job, $fields));
}

function cad_job_stage(string $id, string $stage, int $percent, array $extra = []): void {
    cad_job_update($id, array_merge(['stage' => $stage, 'percent' => $percent], $extra));
}

function cad_pid_alive(int $pid): bool {
    if ($pid <= 1) {
        return false;
    }
    // /proc is outside open_basedir, so ask the kernel via signal 0 instead.
    if (function_exists('posix_kill')) {
        if (@posix_kill($pid, 0)) {
            return true;
        }
        return posix_get_last_error() === 1; // EPERM: exists but not ours
    }
    return true;
}

/** Running job id for this user, or null. Clears stale locks. */
function cad_job_active_for_user(array $user): ?string {
    $lock = CAD_JOBS_DIR . '/user-' . cad_job_user_key($user) . '.lock';
    $id = @file_get_contents($lock);
    if (!is_string($id) || !cad_job_id_ok(trim($id))) {
        return null;
    }
    $id = trim($id);
    $job = cad_job_read($id);
    if ($job === null || !in_array($job['state'] ?? '', ['queued', 'running'], true)) {
        @unlink($lock);
        return null;
    }
    $age = microtime(true) - (float)($job['created'] ?? 0);
    $pid = (int)($job['pid'] ?? 0);
    $dead = $pid > 0 ? !cad_pid_alive($pid) : $age > 20;
    if ($dead || $age > 3 * CAD_BUILD_TIMEOUT + 120) {
        cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => 'The build stopped unexpectedly. Please try again.']);
        @unlink($lock);
        return null;
    }
    return $id;
}

function cad_job_release_user_lock(array $user, string $id): void {
    $lock = CAD_JOBS_DIR . '/user-' . cad_job_user_key($user) . '.lock';
    $cur = @file_get_contents($lock);
    if (is_string($cur) && trim($cur) === $id) {
        @unlink($lock);
    }
}

/** Remove generator staging folders older than one hour, and expired jobs. */
function cad_gen_sweep(int $maxAge = 3600): void {
    if (function_exists('cad_bin_cache_sweep')) {
        cad_bin_cache_sweep($maxAge);
    }
    $now = time();
    foreach ([CAD_DESIGNS, CAD_EXPORTS] as $root) {
        foreach (['.bit-gen-*', '.bracket-gen-*', '.bin-gen-*', '.tool-gen-*', '.gbase-gen-*', '.drill-gen-*', '.loto-gen-*', '.gplate-gen-*'] as $pat) {
            foreach (glob($root . '/' . $pat, GLOB_ONLYDIR) ?: [] as $d) {
                $name = basename($d);
                if (!preg_match('/^\.(bit|bracket|bin|tool|gbase|drill|loto|gplate)-gen-[a-f0-9]{10}$/', $name)) {
                    continue;
                }
                $m = @filemtime($d);
                if ($m !== false && $now - $m > $maxAge) {
                    cad_rmdir_tree($d);
                }
            }
        }
    }
    foreach (glob(CAD_JOBS_DIR . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        $id = basename($d);
        if (!cad_job_id_ok($id)) {
            continue;
        }
        $job = cad_job_read($id);
        $stamp = $job !== null ? (float)($job['updated'] ?? $job['created'] ?? 0) : (float)@filemtime($d);
        $state = $job['state'] ?? '';
        if (in_array($state, ['queued', 'running'], true) && $now - $stamp < 3 * CAD_BUILD_TIMEOUT + 120) {
            continue;
        }
        if ($now - $stamp > $maxAge) {
            cad_rmdir_tree($d);
        }
    }
}

/**
 * Create a job and launch its worker.
 * @return array{ok:bool, id?:string, attached?:bool, error?:string}
 */
function cad_job_start(string $generator, array $user, array $post): array {
    if (!cad_jobs_init()) {
        return ['ok' => false, 'error' => 'Could not create the build job folder.'];
    }
    cad_gen_sweep();
    $lock = CAD_JOBS_DIR . '/user-' . cad_job_user_key($user) . '.lock';
    $guard = @fopen(CAD_JOBS_DIR . '/start.lock', 'c');
    if ($guard !== false) {
        flock($guard, LOCK_EX);
    }
    $active = cad_job_active_for_user($user);
    if ($active !== null) {
        if ($guard !== false) {
            flock($guard, LOCK_UN);
            fclose($guard);
        }
        return ['ok' => true, 'id' => $active, 'attached' => true];
    }
    $id = bin2hex(random_bytes(10));
    $dir = cad_job_dir($id);
    if (!@mkdir($dir, 0775, true)) {
        if ($guard !== false) {
            flock($guard, LOCK_UN);
            fclose($guard);
        }
        return ['ok' => false, 'error' => 'Could not create the build job.'];
    }
    unset($post['csrf']);
    @file_put_contents($dir . '/request.json', json_encode([
        'generator' => $generator,
        'user' => $user,
        'post' => $post,
    ], JSON_UNESCAPED_SLASHES));
    cad_job_write($id, [
        'id' => $id,
        'generator' => $generator,
        'user_key' => cad_job_user_key($user),
        'action' => (string)($post['action'] ?? ''),
        'state' => 'queued',
        'stage' => 'Queued',
        'percent' => 1,
        'created' => microtime(true),
        'pid' => 0,
        'estimate' => 0,
    ]);
    @file_put_contents($lock, $id);
    if ($guard !== false) {
        flock($guard, LOCK_UN);
        fclose($guard);
    }
    $log = $dir . '/worker.log';
    // Pipes, not file descriptors: under Apache mod_php, proc_open fails when a
    // descriptor is a file (e.g. /dev/null). setsid -f detaches the worker.
    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $proc = @proc_open(['/usr/bin/setsid', '-f', '/usr/local/bin/php', '-f', __DIR__ . '/job_worker.php', $id], $desc, $pipes, '/tmp');
    if (is_resource($proc)) {
        foreach ($pipes as $pp) {
            if (is_resource($pp)) {
                fclose($pp);
            }
        }
    }
    if (!is_resource($proc)) {
        cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => 'Could not start the background build.']);
        @unlink($lock);
        return ['ok' => false, 'error' => 'Could not start the background build.'];
    }
    proc_close($proc);
    return ['ok' => true, 'id' => $id, 'attached' => false];
}

/** Progress shown to the browser, interpolating within long stages by elapsed time. */
function cad_job_public(array $job): array {
    $state = (string)($job['state'] ?? 'queued');
    $percent = (int)($job['percent'] ?? 0);
    $now = microtime(true);
    if ($state === 'running' && isset($job['stage_started'], $job['stage_from'], $job['stage_to'], $job['stage_estimate'])) {
        $el = $now - (float)$job['stage_started'];
        $est = max(1.0, (float)$job['stage_estimate']);
        $f = min(0.95, $el / $est);
        $percent = (int)round((float)$job['stage_from'] + $f * ((float)$job['stage_to'] - (float)$job['stage_from']));
    }
    $out = [
        'ok' => true,
        'id' => $job['id'],
        'state' => $state,
        'stage' => (string)($job['stage'] ?? ''),
        'percent' => max(0, min(100, $percent)),
        'elapsed' => round($now - (float)($job['created'] ?? $now), 1),
        'created_at' => gmdate('Y-m-d\TH:i:s\Z', (int)floor((float)($job['created'] ?? $now))),
        'action' => (string)($job['action'] ?? ''),
    ];
    if ($state === 'failed') {
        $out['error'] = (string)($job['error'] ?? 'The build failed.');
    }
    if ($state === 'done') {
        $out['percent'] = 100;
        if (!empty($job['redirect'])) {
            $redir = (string)$job['redirect'];
            $base = cad_base();
            if ($base !== '' && str_starts_with($redir, '/') && !str_starts_with($redir, $base . '/')) {
                $redir = $base . $redir;
            }
            $out['redirect'] = $redir;
            $out['message'] = (string)($job['message'] ?? '');
        } elseif (!empty($job['preview'])) {
            $out['preview'] = cad_url('/generator-job/preview?id=' . $job['id']);
        } else {
            $out['download'] = cad_url('/generator-job/download?id=' . $job['id']);
            $out['filename'] = (string)($job['download_name'] ?? 'download');
        }
    }
    return $out;
}

function cad_job_owned(array $job, array $user): bool {
    return hash_equals((string)($job['user_key'] ?? ''), cad_job_user_key($user));
}

/** GET /generator-job/status?id= */
function cad_job_status_endpoint(array $user): void {
    cad_session_release();
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
    $job = cad_job_read($id);
    if ($job === null || !cad_job_owned($job, $user)) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Build job not found.']);
        return;
    }
    if (in_array($job['state'] ?? '', ['queued', 'running'], true)) {
        $pid = (int)($job['pid'] ?? 0);
        $age = microtime(true) - (float)($job['updated'] ?? $job['created'] ?? 0);
        if (($pid > 0 && !cad_pid_alive($pid) && $age > 5) || $age > 3 * CAD_BUILD_TIMEOUT + 120) {
            cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => 'The build stopped unexpectedly. Please try again.']);
            $job = cad_job_read($id) ?? $job;
        }
    }
    echo json_encode(cad_job_public($job), JSON_UNESCAPED_SLASHES);
}

/** GET /generator-job/preview?id= : inline PNG from a finished bin preview job. */
function cad_job_preview_endpoint(array $user): void {
    cad_session_release();
    $id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
    $job = cad_job_read($id);
    if ($job === null || !cad_job_owned($job, $user) || ($job['state'] ?? '') !== 'done' || empty($job['preview'])) {
        http_response_code(404);
        echo 'Not found';
        return;
    }
    $path = cad_job_dir($id) . '/preview.png';
    if (!is_file($path)) {
        http_response_code(410);
        echo 'This preview has expired. Preview it again.';
        return;
    }
    header('Content-Type: image/png');
    header('Content-Length: ' . (string)filesize($path));
    header('Content-Disposition: inline; filename="preview.png"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($path);
}

/** GET /generator-job/download?id= : one-time download of a finished job. */
function cad_job_download_endpoint(array $user): void {
    cad_session_release();
    $id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
    $job = cad_job_read($id);
    if ($job === null || !cad_job_owned($job, $user) || ($job['state'] ?? '') !== 'done' || empty($job['file'])) {
        http_response_code(404);
        echo 'Not found';
        return;
    }
    $path = cad_job_dir($id) . '/' . basename((string)$job['file']);
    if (!is_file($path)) {
        http_response_code(410);
        echo 'This download has already been used or has expired. Build it again.';
        return;
    }
    // Claim the one-time download.
    if (!@rename($path, $path . '.claimed')) {
        http_response_code(410);
        echo 'This download has already been used. Build it again.';
        return;
    }
    $path .= '.claimed';
    header('Content-Type: ' . (string)($job['mime'] ?? 'application/octet-stream'));
    header('Content-Length: ' . (string)filesize($path));
    header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', (string)($job['download_name'] ?? 'download')) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    readfile($path);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    cad_rmdir_tree(cad_job_dir($id));
}

/**
 * Handle a generator POST that starts a build. Returns an error string to show
 * on the page, or never returns (JSON reply or redirect to the job page).
 */
function cad_job_handle_generator_post(string $generator, array $user): ?string {
    if ((string)($_POST['action'] ?? '') === 'save-revision') {
        $_POST['action'] = 'save';
        $_POST['save_as'] = 'revision';
    }
    if (!cad_csrf_ok()) {
        return 'The form expired. Reload the page and try again.';
    }
    $action = (string)($_POST['action'] ?? '');
    $allowed = in_array($generator, ['bin', 'tool-holder', 'tool-outline', 'drill-index', 'loto-placard', 'gridfinity-plate'], true) ? ['3mf', 'sc', 'stl', 'save', 'render'] : ['3mf', 'sc', 'stl', 'save'];
    if ($generator === 'gridfinity-base') {
        $allowed = ['step', 'stl', '3mf', 'json', 'sc', 'zip', 'save', 'render'];
    }
    if (!in_array($action, $allowed, true)) {
        return 'Unknown action.';
    }
    if ($action === 'save' && cad_requested_visibility($_POST) === null) {
        return 'Visibility must be public or private.';
    }
    cad_session_release();
    $resolve = $generator === 'gridfinity-plate' ? cad_gp_resolve($_POST) : ($generator === 'loto-placard' ? cad_loto_resolve($_POST) : ($generator === 'drill-index' ? cad_di_resolve($_POST) : ($generator === 'gridfinity-base' ? cad_gbase_resolve($_POST) : ($generator === 'tool-outline' ? cad_to_resolve($_POST) : ($generator === 'tool-holder' ? cad_th_resolve($_POST) : ($generator === 'bin' ? cad_bin_resolve($_POST) : ($generator === 'bit-holder' ? cad_bit_resolve($_POST) : cad_bracket_resolve($_POST))))))));
    if (!$resolve['ok']) {
        return implode(' ', $resolve['errors']);
    }
    $res = cad_job_start($generator, $user, $_POST);
    $wantsJson = str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
        || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'fetch';
    if (!$res['ok']) {
        if ($wantsJson) {
            header('Content-Type: application/json');
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => $res['error']]);
            exit;
        }
        return (string)$res['error'];
    }
    if ($wantsJson) {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => true, 'id' => $res['id'], 'attached' => !empty($res['attached']),
            'status_url' => cad_url('/generator-job/status?id=' . $res['id'])], JSON_UNESCAPED_SLASHES);
        exit;
    }
    cad_redirect('/generator-job?id=' . $res['id']);
}

/** GET /generator-job?id= : progress page for browsers without JavaScript. */
function cad_job_page(array $user): void {
    $id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
    $job = cad_job_read($id);
    cad_session_release();
    if ($job === null || !cad_job_owned($job, $user)) {
        http_response_code(404);
        cad_layout('Build not found', '<h1>Build not found</h1><p><a href="' . cad_h(cad_url('/')) . '">Back to CAD Repo</a></p>', $user);
        return;
    }
    $isThumb = ($job['generator'] ?? '') === 'thumbnail';
    $back = ($job['generator'] ?? '') === 'gridfinity-plate' ? '/gridfinity-plate' : (($job['generator'] ?? '') === 'loto-placard' ? '/loto-placard' : (($job['generator'] ?? '') === 'drill-index' ? '/drill-index' : (($job['generator'] ?? '') === 'gridfinity-base' ? '/gridfinity-base' : (($job['generator'] ?? '') === 'tool-outline' ? '/tool-outline' : (($job['generator'] ?? '') === 'tool-holder' ? '/tool-holder' : (($job['generator'] ?? '') === 'brackets' ? '/brackets' : ((($job['generator'] ?? '') === 'bin') ? '/bin' : '/bit-holder')))))));
    $isScUpdate = ($job['generator'] ?? '') === 'sc-update';
    if ($isThumb || $isScUpdate) {
        $req = json_decode((string)@file_get_contents(cad_job_dir($id) . '/request.json'), true);
        $tslug = is_array($req) ? strtolower(trim((string)($req['post']['project'] ?? ''))) : '';
        $back = cad_slug_ok($tslug) && cad_can_view_project($tslug, $user) ? '/project/' . rawurlencode($tslug) : '/';
    }
    $h = $isScUpdate ? '<h1>Updating files to SolidCraft ' . cad_h(cad_solidcraft_version()) . '</h1>' : ($isThumb ? '<h1>Rendering thumbnail</h1>' : '<h1>Building your model</h1>');
    if (!empty($job['created'])) {
        $h .= '<p class="muted">Started ' . cad_time((float)$job['created']) . '</p>';
    }
    $h .= '<div id="cad-job-progress" class="panel cad-progress"></div>';
    $h .= '<p><a href="' . cad_h(cad_url($back)) . '">' . (($isThumb || $isScUpdate) ? 'Back to the project' : 'Back to the generator') . '</a></p>';
    $h .= cad_job_progress_js($id, true);
    cad_layout('Building', $h, $user, $back);
}

/** Shared progress-bar script. */
function cad_job_progress_js(?string $jobId = null, bool $standalone = false): string {
    $cfg = json_encode([
        'jobId' => $jobId,
        'standalone' => $standalone,
        'status' => cad_url('/generator-job/status?id='),
    ], JSON_UNESCAPED_SLASHES);
    return '<script>window.CAD_JOB_CFG = ' . $cfg . ';</script>' . <<<'JS'
<script>
(function () {
  var cfg = window.CAD_JOB_CFG || {};
  var forms = [document.getElementById('bit-form'), document.getElementById('bracket-form'), document.getElementById('bin-form'), document.getElementById('tool-holder-form'), document.getElementById('tool-outline-form'), document.getElementById('gbase-form'), document.getElementById('drill-index-form'), document.getElementById('loto-placard-form'), document.getElementById('gridfinity-plate-form')].filter(Boolean);
  var form = forms[0] || null;
  var busy = false;
  var box = null;

  function ensureBox() {
    if (box) return box;
    box = document.getElementById('cad-job-progress');
    if (!box) {
      box = document.createElement('div');
      box.id = 'cad-job-progress';
      var anchor = form ? (form.querySelector('.actions') || form) : document.body;
      var panel = anchor.closest ? (anchor.closest('section') || anchor) : anchor;
      panel.appendChild(box);
    }
    box.className = 'panel cad-progress';
    box.innerHTML = '<div class="cad-progress-head"><strong class="cad-progress-stage">Starting…</strong><span class="cad-progress-elapsed muted"></span></div>'
      + '<div class="cad-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><div class="cad-progress-fill"></div></div>'
      + '<div class="cad-progress-pct small muted"></div><div class="cad-progress-started small muted"></div><div class="cad-progress-msg"></div>'
      + '<iframe name="cad-job-dl" class="cad-job-dl" hidden title="download"></iframe>';
    box.hidden = false;
    return box;
  }
  function buttons() {
    return form ? Array.prototype.slice.call(form.querySelectorAll('button[type=submit], input[type=submit]')) : [];
  }
  function lock(on) {
    buttons().forEach(function (b) { b.disabled = on; });
    if (form) form.classList.toggle('is-building', on);
  }
  function fmtTime(s) {
    s = Math.max(0, Math.round(s));
    var m = Math.floor(s / 60);
    return m > 0 ? m + ' min ' + (s % 60) + ' s' : s + ' s';
  }
  function render(st) {
    var b = ensureBox();
    b.hidden = false;
    var pct = Math.max(0, Math.min(100, Number(st.percent) || 0));
    b.querySelector('.cad-progress-stage').textContent = st.stage || '';
    b.querySelector('.cad-progress-elapsed').textContent = 'Elapsed ' + fmtTime(st.elapsed || 0);
    b.querySelector('.cad-progress-fill').style.width = pct + '%';
    b.querySelector('.cad-progress-track').setAttribute('aria-valuenow', String(pct));
    b.querySelector('.cad-progress-pct').textContent = pct + '%';
    var started = b.querySelector('.cad-progress-started');
    if (started && st.created_at && window.cadTimeElement) {
      started.textContent = 'Started ';
      started.appendChild(window.cadTimeElement(st.created_at));
    }
  }
  function fail(msg) {
    var b = ensureBox();
    b.querySelector('.cad-progress-stage').textContent = 'Build failed';
    b.querySelector('.cad-progress-fill').style.width = '0%';
    b.querySelector('.cad-progress-msg').innerHTML = '';
    var p = document.createElement('p');
    p.className = 'flash err';
    p.textContent = msg;
    b.querySelector('.cad-progress-msg').appendChild(p);
    busy = false;
    lock(false);
  }
  function done(st) {
    render(st);
    var b = ensureBox();
    if (st.redirect) {
      b.querySelector('.cad-progress-stage').textContent = st.message || 'Saved to CAD Repo';
      window.location.href = st.redirect;
      return;
    }
    if (st.preview) {
      b.querySelector('.cad-progress-stage').textContent = 'Preview ready.';
      window.dispatchEvent(new CustomEvent('cad-bin-preview', { detail: st }));
      busy = false;
      lock(false);
      return;
    }
    b.querySelector('.cad-progress-stage').textContent = 'Done. Your download is starting.';
    var f = b.querySelector('iframe.cad-job-dl');
    f.src = st.download;
    busy = false;
    setTimeout(function () { lock(false); }, 1500);
  }
  function poll(id) {
    fetch(cfg.status + encodeURIComponent(id), { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
      .then(function (res) {
        var st = res.j || {};
        if (!res.ok || st.ok === false) { fail(st.error || 'Could not read the build status.'); return; }
        if (st.state === 'done') { done(st); return; }
        if (st.state === 'failed') { fail(st.error || 'The build failed.'); return; }
        render(st);
        setTimeout(function () { poll(id); }, 1000);
      })
      .catch(function () { setTimeout(function () { poll(id); }, 2000); });
  }

  if (cfg.standalone && cfg.jobId) {
    busy = true;
    poll(cfg.jobId);
    return;
  }
  if (!form || !window.fetch || !window.FormData) return;
  var clicked = null;
  buttons().forEach(function (b) { b.addEventListener('click', function () { clicked = b; }); });
  form.addEventListener('submit', function (e) {
    var submitter = e.submitter || clicked;
    var action = submitter && submitter.name === 'action' ? submitter.value : '';
    if (['3mf', 'sc', 'stl', 'save', 'render', 'step', 'zip', 'json'].indexOf(action) < 0) return;
    e.preventDefault();
    if (busy) return;
    busy = true;
    lock(true);
    var b = ensureBox();
    b.querySelector('.cad-progress-msg').innerHTML = '';
    render({ stage: 'Starting build…', percent: 1, elapsed: 0 });
    var fd = new FormData(form);
    fd.set('action', action);
    fetch(form.getAttribute('action') || window.location.href, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' } })
      .then(function (r) {
        var ct = r.headers.get('Content-Type') || '';
        if (ct.indexOf('application/json') < 0) {
          // Validation error: the generator re-rendered the page with the message.
          return r.text().then(function (html) {
            var doc = new DOMParser().parseFromString(html, 'text/html');
            var err = doc.querySelector('.flash.err');
            fail(err ? err.textContent : 'The build could not be started.');
          });
        }
        return r.json().then(function (j) {
          if (!j.ok || !j.id) { fail(j.error || 'The build could not be started.'); return; }
          if (j.attached) {
            var m = document.createElement('p');
            m.className = 'flash warn';
            m.textContent = 'A build is already running for you, so this shows that build instead of starting another.';
            ensureBox().querySelector('.cad-progress-msg').appendChild(m);
          }
          poll(j.id);
        });
      })
      .catch(function () { fail('Could not reach CAD Repo to start the build.'); });
  });
})();
</script>
JS;
}

/** Current job id when running inside the background worker, else null. */
function cad_job_current(): ?string {
    $id = $GLOBALS['cad_current_job'] ?? null;
    return is_string($id) ? $id : null;
}

function cad_job_timeout_message(string $gen, ?float $elapsed = null): string {
    $limit = CAD_BUILD_TIMEOUT;
    $prefix = ($elapsed !== null && $elapsed > 0)
        ? 'The build stopped after ' . (int)round($elapsed) . ' seconds (limit ' . $limit . ' s).'
        : 'The build took longer than ' . $limit . ' seconds and was stopped.';
    if ($gen === 'bit-holder') {
        return $prefix . ' Try a smaller grid, fewer columns or rows, or turn off the Gridfinity foot magnet holes.';
    }
    if ($gen === 'bin') {
        return $prefix . ' Try a smaller grid, fewer compartments, or turn off magnet holes.';
    }
    if ($gen === 'drill-index') {
        return $prefix . ' Try fewer drill bits or turn off the crush ribs.';
    }
    if ($gen === 'tool-outline') {
        return $prefix . ' Try a smaller grid, fewer tools in one bin, Straight finger scoops, or smaller pocket fillets.';
    }
    if ($gen === 'brackets') {
        return $prefix . ' Try fewer brackets per plate.';
    }
    return $prefix;
}

/**
 * Record a stage. $phases lists the phases this stage covers so the status
 * endpoint can interpolate progress from elapsed time against an estimate.
 */
function cad_job_stage_safe(string $stage, int $percent, array $phases = []): void {
    $id = cad_job_current();
    if ($id === null) {
        return;
    }
    $job = cad_job_read($id);
    if ($job === null) {
        return;
    }
    $fields = ['stage' => $stage, 'percent' => $percent, 'state' => 'running'];
    $est = (array)($job['phase_estimates'] ?? []);
    if ($phases !== [] && $est !== []) {
        $total = 0.0;
        foreach ($phases as $p) {
            $total += (float)($est[$p] ?? 0);
        }
        $to = $percent + 70;
        if (in_array('pack', $phases, true) && !in_array('save', $phases, true)) {
            $to = 85;
        } elseif (in_array('save', $phases, true)) {
            $to = 80;
        } else {
            $to = 90;
        }
        $fields['stage_started'] = microtime(true);
        $fields['stage_from'] = $percent;
        $fields['stage_to'] = $to;
        $fields['stage_estimate'] = max(1.0, $total);
    } else {
        unset($job['stage_started'], $job['stage_from'], $job['stage_to'], $job['stage_estimate']);
        cad_job_write($id, $job);
    }
    cad_job_update($id, $fields);
}

/** Deliver a built file: send it (legacy direct request) or store it for the job download. */
function cad_job_deliver(string $path, string $name, string $type): void {
    if ($type === 'model/3mf' && str_ends_with(strtolower($name), '.3mf')) {
        $name = cad_nozzle_apply_generated($path, $name);
    }
    $id = cad_job_current();
    if ($id === null) {
        header('Content-Type: ' . $type);
        header('Content-Length: ' . (string)filesize($path));
        header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $name) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        readfile($path);
        return;
    }
    $ext = pathinfo($name, PATHINFO_EXTENSION);
    $file = 'result.' . preg_replace('/[^a-z0-9]/', '', strtolower($ext));
    if (!@copy($path, cad_job_dir($id) . '/' . $file)) {
        cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => 'Could not store the built file.']);
        return;
    }
    cad_job_update($id, [
        'state' => 'done', 'stage' => 'Done', 'percent' => 100,
        'file' => $file, 'download_name' => $name, 'mime' => $type,
        'finished' => microtime(true),
    ]);
}

function cad_job_finish_redirect(string $to, string $msg): void {
    if (function_exists('cad_gensave_redirect')) {
        $to = cad_gensave_redirect($to);
    }
    $id = cad_job_current();
    if ($id === null) {
        header('Location: ' . cad_url($to), true, 303);
        exit;
    }
    // Store the app-relative path; cad_job_public() prefixes it with cad_base()
    // during the HTTP status request (CLI workers have no X-Forwarded-Prefix).
    $rel = ($to === '' || $to[0] !== '/') ? '/' . $to : $to;
    cad_job_update($id, [
        'state' => 'done', 'stage' => 'Saved', 'percent' => 100,
        'redirect' => $rel, 'message' => $msg, 'finished' => microtime(true),
    ]);
}

/** Estimate phase durations (seconds) from the generated design size. */
function cad_job_estimate(string $generator, array $spec, string $action): array {
    if ($generator === 'bit-holder') {
        $count = (int)($spec['count'] ?? 20);
        $rows = (int)($spec['rows_used'] ?? 4);
        $build = 2.0 + 0.12 * $count + 0.9 * $rows + 0.00002 * $count * $count * $rows;
    } else {
        $n = (int)($spec['count'] ?? 1);
        $build = 1.5 + 0.25 * $n;
    }
    $est = ['build' => $build, 'pack' => 1.0 + 0.02 * ($generator === 'bit-holder' ? (int)($spec['count'] ?? 20) : 1), 'save' => $build + 2.0];
    return $est;
}

function cad_job_cleanup_staging(): void {
    foreach ((array)($GLOBALS['cad_staged_ids'] ?? []) as $kind => $id) {
        if (!is_string($id)) {
            continue;
        }
        if ($kind === 'bit') {
            cad_bit_unstage($id);
        } elseif ($kind === 'bin') {
            cad_bin_unstage($id);
        } elseif ($kind === 'tool') {
            cad_th_unstage($id);
        } elseif ($kind === 'outline') {
            cad_to_unstage($id);
        } elseif ($kind === 'loto') {
            cad_loto_unstage($id);
        } elseif ($kind === 'gplate') {
            cad_gp_unstage($id);
        } elseif ($kind === 'drill') {
            cad_di_unstage($id);
        } elseif ($kind === 'gbase') {
            cad_gbase_unstage($id);
        } else {
            cad_bracket_unstage($id);
        }
    }
}
