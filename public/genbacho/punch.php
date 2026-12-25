<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';

$u  = require_login();
$in = ajax_input();

$today = date('Y-m-d');
$now   = date('H:i:s');   // ★時刻は必ずサーバー側で決定
$pdo   = db();

$get = function () use ($pdo, $u, $today) {
    $st = $pdo->prepare('SELECT work_time_start, work_time_end FROM nippos WHERE user_id = ? AND `date` = ?');
    $st->execute([$u['id'], $today]);
    return $st->fetch() ?: null;
};

$action = $in['action'] ?? '';
$rec    = $get();

if ($action === 'in') {
    if ($rec) {
        fail('本日はすでに出勤済みです（' . hm($rec['work_time_start']) . '）。');
    }
    try {
        $pdo->prepare('INSERT INTO nippos (user_id, `date`, work_time_start) VALUES (?, ?, ?)')
            ->execute([$u['id'], $today, $now]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) === 1062) {   // ダブルクリック等の二重登録
            fail('本日はすでに出勤済みです。');
        }
        throw $e;
    }
    $msg = '出勤を記録しました（' . substr($now, 0, 5) . '）';
} elseif ($action === 'out') {
    if (!$rec) {
        fail('本日の出勤が記録されていません。');
    }
    if ($rec['work_time_end'] !== null) {
        fail('本日はすでに退勤済みです（' . hm($rec['work_time_end']) . '）。修正は一覧画面から行えます。');
    }
    $pdo->prepare('UPDATE nippos SET work_time_end = ? WHERE user_id = ? AND `date` = ?')
        ->execute([$now, $u['id'], $today]);
    $msg = '退勤を記録しました（' . substr($now, 0, 5) . '）';
} elseif ($action === 'status') {
    $msg = '';
} else {
    fail('不正なリクエストです。');
}

$rec = $get();
json_out([
    'ok'      => true,
    'message' => $msg,
    'start'   => $rec ? hm($rec['work_time_start']) : '',
    'end'     => $rec ? hm($rec['work_time_end']) : '',
]);
