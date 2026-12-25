<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';

start_session();
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 3600,
        'path'     => $p['path'],
        'secure'   => $p['secure'],
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
setcookie('NIPPO_KEEP', '', ['expires' => time() - 3600, 'path' => COOKIE_PATH]);   // 保持クッキーも消す
session_destroy();
header('Location: login.php');
exit;
