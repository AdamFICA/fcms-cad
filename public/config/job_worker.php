<?php
/**
 * Background worker for generator build jobs. Started detached by cad_job_start().
 * Usage: php job_worker.php <job id>
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc < 2 || !preg_match('/^[a-f0-9]{20}$/', (string)$argv[1])) {
    exit(1);
}
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/shipping_brackets.php';
require_once __DIR__ . '/bit_holders.php';
require_once __DIR__ . '/bins.php';
require_once __DIR__ . '/gridfinity_bases.php';
require_once __DIR__ . '/tool_holders.php';
require_once __DIR__ . '/drill_index.php';
require_once __DIR__ . '/loto_placard.php';
require_once __DIR__ . '/gridfinity_plate.php';
require_once __DIR__ . '/tool_outline.php';
require_once __DIR__ . '/jobs.php';

$id = (string)$argv[1];
$req = json_decode((string)@file_get_contents(cad_job_dir($id) . '/request.json'), true);
$job = cad_job_read($id);
if (!is_array($req) || $job === null) {
    exit(1);
}
$generator = (string)($req['generator'] ?? '');
$user = is_array($req['user'] ?? null) ? $req['user'] : [];
$post = is_array($req['post'] ?? null) ? $req['post'] : [];
$GLOBALS['cad_current_job'] = $id;
$GLOBALS['cad_gensave_user'] = $user;
$GLOBALS['cad_staged_ids'] = [];

if ($generator === 'sc-update') {
    cad_sc_update_worker($id, $req);
    exit(0);
}

if ($generator === 'thumbnail') {
    cad_job_update($id, ['state' => 'running', 'stage' => 'Rendering thumbnail', 'percent' => 10, 'pid' => getmypid(), 'started' => microtime(true)]);
    register_shutdown_function(static function () use ($id, $user): void {
        $job = cad_job_read($id);
        if ($job !== null && in_array($job['state'] ?? '', ['queued', 'running'], true)) {
            cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => 'The thumbnail render stopped unexpectedly. Please try again.']);
        }
        cad_job_release_user_lock($user, $id);
    });
    $slug = strtolower(trim((string)($post['project'] ?? '')));
    $mode = (string)($post['mode'] ?? 'auto');
    if (!in_array($mode, ['auto', 'additional', 'main'], true)) {
        $mode = 'auto';
    }
    $back = '/project/' . rawurlencode($slug);
    try {
        if (!cad_slug_ok($slug) || !is_dir(CAD_DESIGNS . '/' . $slug) || !cad_can_view_project($slug, $user)) {
            cad_job_finish_redirect($back, '');
            exit(0);
        }
        if ($mode !== 'auto' && !cad_can_manage_visibility($slug, $user)) {
            cad_job_finish_redirect($back, '');
            exit(0);
        }
        $t = cad_thumb_update($slug, $mode);
        if (!$t['ok']) {
            cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => 'Thumbnail not generated. ' . $t['message'], 'back' => $back]);
            exit(0);
        }
        $msg = $t['message'];
        if ($t['changed']) {
            cad_job_stage_safe('Committing thumbnail', 96);
            $verb = $mode === 'auto' ? 'Add' : 'Generate';
            $c = cad_git_commit_paths([$slug . '/photos', $slug . '/project.json'], $verb . ' CAD thumbnail for ' . $slug . ' (from ' . $t['source'] . ')', $user);
            [$msg, $kind] = cad_commit_note($c, 'Generated thumbnail ' . $t['file'] . ' from ' . $t['source'] . ' in ' . $t['seconds'] . ' s and committed it.');
            cad_revision_absorb_thumbnail($slug, $user);
            cad_flash($msg, $kind);
        }
        cad_job_finish_redirect($back . '#photos', $t['changed'] ? 'Thumbnail ready.' : 'Thumbnail unchanged.');
    } catch (Throwable $e) {
        cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => 'The thumbnail render failed: ' . $e->getMessage()]);
    }
    exit(0);
}

cad_job_update($id, ['state' => 'running', 'stage' => 'Generating design', 'percent' => 3, 'pid' => getmypid(), 'started' => microtime(true)]);

register_shutdown_function(static function () use ($id, $user): void {
    cad_job_cleanup_staging();
    $job = cad_job_read($id);
    if ($job !== null && in_array($job['state'] ?? '', ['queued', 'running'], true)) {
        $err = error_get_last();
        $msg = 'The build failed unexpectedly. Please try again.';
        if (is_array($err) && in_array($err['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            $msg = 'The build ran out of resources or hit an internal error. Try a smaller grid.';
        }
        cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => $msg]);
    }
    cad_job_release_user_lock($user, $id);
});

try {
    if ((string)($post['action'] ?? '') === 'save-revision') {
        $post['action'] = 'save';
        $post['save_as'] = 'revision';
    }
    $_POST = $post;
    $action = (string)($post['action'] ?? '');
    $resolve = $generator === 'gridfinity-plate' ? cad_gp_resolve($post) : ($generator === 'loto-placard' ? cad_loto_resolve($post) : ($generator === 'drill-index' ? cad_di_resolve($post) : ($generator === 'gridfinity-base' ? cad_gbase_resolve($post) : ($generator === 'tool-outline' ? cad_to_resolve($post) : ($generator === 'tool-holder' ? cad_th_resolve($post) : ($generator === 'bin' ? cad_bin_resolve($post) : ($generator === 'bit-holder' ? cad_bit_resolve($post) : cad_bracket_resolve($post))))))));
    if (!$resolve['ok']) {
        cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => implode(' ', $resolve['errors'])]);
        exit(0);
    }
    cad_job_update($id, ['phase_estimates' => cad_job_estimate($generator, $resolve['spec'], $action)]);
    $error = $generator === 'gridfinity-plate' ? cad_gp_handle_post($user) : ($generator === 'loto-placard' ? cad_loto_handle_post($user) : ($generator === 'drill-index' ? cad_di_handle_post($user) : ($generator === 'gridfinity-base' ? cad_gbase_handle_post($user) : ($generator === 'tool-outline' ? cad_to_handle_post($user) : ($generator === 'tool-holder' ? cad_th_handle_post($user) : ($generator === 'bin' ? cad_bin_handle_post($user) : ($generator === 'bit-holder' ? cad_bit_handle_post($user) : cad_bracket_handle_post($user))))))));
    cad_job_cleanup_staging();
    $job = cad_job_read($id);
    if ($job !== null && in_array($job['state'] ?? '', ['queued', 'running'], true)) {
        cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => $error !== '' ? $error : 'The build did not produce a file.']);
    }
} catch (Throwable $e) {
    cad_job_cleanup_staging();
    cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => 'The build failed: ' . $e->getMessage()]);
}
exit(0);
