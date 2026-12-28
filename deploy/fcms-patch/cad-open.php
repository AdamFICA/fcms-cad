<?php
/**
 * Signed-in FCMS users: mint a one-time hop token and send the browser to SolidCraft CAD.
 * Copy to ~/dev/fcms/public/cad-open.php after approval. Not applied yet.
 */
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/cad_sso.php';

if (!is_logged_in()) {
    header('Location: login.php');
    exit;
}

$secret = fcms_cad_sso_secret();
if ($secret === '') {
    $_SESSION['error'] = 'SolidCraft CAD sign-in is not configured on this server.';
    header('Location: dashboard.php');
    exit;
}

$employee_id = current_user_id();
$display = current_user_name();
$login = '';
try {
    $st = $pdo->prepare('SELECT user_id FROM Employee WHERE id = ? LIMIT 1');
    $st->execute([$employee_id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $login = (string)($row['user_id'] ?? '');
    }
} catch (PDOException $e) {
    $login = '';
}

$token = fcms_cad_sso_mint($employee_id, $login, $display);
if ($token === '') {
    $_SESSION['error'] = 'Could not start SolidCraft CAD sign-in.';
    header('Location: dashboard.php');
    exit;
}

header('Location: ' . fcms_cad_sso_redirect_url($token), true, 303);
exit;
