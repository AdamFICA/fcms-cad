<?php
/**
 * One-click hop from a signed-in FCMS user into SolidCraft CAD.
 * Shared HMAC secret only — not a shared user table.
 * Copy to ~/dev/fcms/public/config/cad_sso.php after approval. Not applied yet.
 *
 * FCMS must also have FCMS_CAD_SSO_SECRET in its environment, the same value
 * as FCMS_CAD_SSO_SECRET in ~/dev/fcms-cad/.env. Do not print the secret.
 */

function fcms_cad_sso_secret() {
    $s = (string)($_ENV['FCMS_CAD_SSO_SECRET'] ?? '');
    if ($s === '') {
        $got = getenv('FCMS_CAD_SSO_SECRET');
        $s = ($got === false) ? '' : (string)$got;
    }
    return trim($s);
}

function fcms_cad_sso_b64url($raw) {
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

/**
 * @return string token or empty if SSO is not configured
 */
function fcms_cad_sso_mint($employee_id, $login, $display_name) {
    $secret = fcms_cad_sso_secret();
    if ($secret === '') {
        return '';
    }
    $employee_id = (int)$employee_id;
    if ($employee_id <= 0) {
        return '';
    }
    $now = time();
    $payload = json_encode([
        'v' => 1,
        'sub' => $employee_id,
        'login' => (string)$login,
        'name' => (string)$display_name,
        'iat' => $now,
        'exp' => $now + 60,
        'n' => bin2hex(random_bytes(16)),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $body = fcms_cad_sso_b64url($payload);
    $sig = fcms_cad_sso_b64url(hash_hmac('sha256', $body, $secret, true));
    return $body . '.' . $sig;
}

function fcms_cad_sso_open_url() {
    return 'cad-open.php';
}

function fcms_cad_sso_redirect_url($token) {
    return '/cad/sso?t=' . rawurlencode($token);
}
