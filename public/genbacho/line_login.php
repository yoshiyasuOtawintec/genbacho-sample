<?php
declare(strict_types=1);
// 「LINEでログイン」「LINEと紐付ける」の受け口（POSTのみ）
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/line_lib.php';

start_session();
send_headers();
require_line();

$link = ($_POST['mode'] ?? '') === 'link';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !line_csrf_ok()) {
    line_redirect($link ? 'line_account.php' : 'login.php');
}
if ($link) {
    require_login();
} elseif (current_user() !== null) {
    line_redirect('index.php');
}

unset($_SESSION['line_profile']);
$flow = [
    'mode' => $link ? 'link' : 'login',
    'keep' => !empty($_POST['keep']),
    'at'   => time(),
];
if (LINE_LOGIN_MODE === 'live') {
    // state＝なりすまし防止、nonce＝使い回し防止、verifier＝認可コードの横取り防止（PKCE）
    $flow += ['state' => line_random(), 'nonce' => line_random(), 'verifier' => line_random(), 'redirect' => line_callback_url()];
}
$_SESSION['line_flow'] = $flow;
line_redirect(LINE_LOGIN_MODE === 'live' ? line_authorize_url($flow) : 'line_demo.php');
