<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';

$user = current_user();
if ($user !== null) {
    audit_log('logout', 'Session terminated', $user['username'], (int) $user['id']);
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 42000,
        'path'     => $params['path'],
        'domain'   => $params['domain'],
        'secure'   => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => 'Strict',
    ]);
}
session_destroy();

redirect('./login.php');
