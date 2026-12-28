<?php
// Mark the request HTTPS when Caddy terminated TLS.
$proto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
if (is_string($proto) && strtolower($proto) === 'https') {
    $_SERVER['HTTPS'] = 'on';
}
