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
$GLOBALS['cad_staged_ids'] = [];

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
    $_POST = $post;
    $action = (string)($post['action'] ?? '');
    $resolve = $generator === 'bit-holder' ? cad_bit_resolve($post) : cad_bracket_resolve($post);
    if (!$resolve['ok']) {
        cad_job_update($id, ['state' => 'failed', 'stage' => 'Failed', 'error' => implode(' ', $resolve['errors'])]);
        exit(0);
    }
    cad_job_update($id, ['phase_estimates' => cad_job_estimate($generator, $resolve['spec'], $action)]);
    $error = $generator === 'bit-holder' ? cad_bit_handle_post($user) : cad_bracket_handle_post($user);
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
