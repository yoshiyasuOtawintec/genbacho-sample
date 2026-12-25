<?php
declare(strict_types=1);
// LINEの認証が終わると、LINEからここへ戻ってくる（LINE Developers に登録するコールバックURL）
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/line_lib.php';

start_session();
send_headers();
require_line('live');

$flow = line_session('line_flow');
$back = ($flow['mode'] ?? '') === 'link' && current_user() !== null ? 'line_account.php' : 'login.php';
$stop = function (string $message) use ($back): void {
    unset($_SESSION['line_flow']);
    line_flash($message);
    line_redirect($back);
};

// 自分のブラウザから始めたログインかどうかを、最初に確かめる
$state = $_GET['state'] ?? '';
if ($flow === null || !is_string($state) || $state === '' || !hash_equals((string) ($flow['state'] ?? ''), $state)) {
    $stop('LINEログインを確認できませんでした。ログインを始めたのと同じブラウザで、もう一度お試しください。');
}
if (isset($_GET['error'])) {
    if (strcasecmp((string) (is_string($_GET['error']) ? $_GET['error'] : ''), 'access_denied') === 0) {
        $stop('LINEログインをキャンセルしました。');
    }
    error_log('[nippo] LINE authorize error: ' . substr(json_encode($_GET['error']), 0, 100));
    $stop('LINEでエラーが発生しました。時間をおいて、もう一度お試しください。');
}
$code = $_GET['code'] ?? '';
if (!is_string($code) || $code === '') {
    $stop('LINEから正しい応答がありませんでした。もう一度お試しください。');
}

$profile = line_fetch_profile($code, $flow);
if ($profile === null) {
    $stop('LINEの確認に失敗しました。もう一度お試しください。');
}
line_finish($profile['id'], $profile['name']);
