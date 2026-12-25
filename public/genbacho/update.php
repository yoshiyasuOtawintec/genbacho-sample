<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';

$u  = require_login();
$in = ajax_input();

$action = $in['action'] ?? '';
$date   = $in['date'] ?? '';
if (!valid_date($date)) {
    fail('日付が正しくありません。');
}

// 管理者以外は自分の分だけ修正できる（同じ所属の人の日報は閲覧のみ）。管理者は対象ユーザーを指定可能
$uid = (int) $u['id'];
if (!is_admin($u) && isset($in['user_id']) && (int) $in['user_id'] !== $uid) {
    deny('他の人の勤怠を修正する権限がありません。');
}
if (is_admin($u) && isset($in['user_id'])) {
    $uid = (int) $in['user_id'];
    $chk = db()->prepare('SELECT 1 FROM users WHERE id = ?');
    $chk->execute([$uid]);
    if (!$chk->fetchColumn()) {
        fail('対象ユーザーが見つかりません。');
    }
}

$pdo = db();

if ($action === 'save') {
    $start  = (string) ($in['start'] ?? '');
    $end    = (string) ($in['end'] ?? '');
    $remark = trim((string) ($in['remark'] ?? ''));

    if (!valid_time($start)) {
        fail('出勤時刻を入力してください。');
    }
    if ($end !== '') {
        if (!valid_time($end)) {
            fail('退勤時刻が正しくありません。');
        }
        if ($end <= $start) {
            fail('退勤時刻は出勤時刻より後にしてください。');
        }
    }
    if (mb_strlen($remark) > 255) {
        fail('備考は255文字以内で入力してください。');
    }
    $endVal = $end === '' ? null : $end . ':00';

    $ex = $pdo->prepare('SELECT id FROM nippos WHERE user_id = ? AND `date` = ?');
    $ex->execute([$uid, $date]);
    if ($id = $ex->fetchColumn()) {
        $pdo->prepare('UPDATE nippos SET work_time_start = ?, work_time_end = ?, remark = ? WHERE id = ?')
            ->execute([$start . ':00', $endVal, $remark, $id]);
    } else {
        $pdo->prepare('INSERT INTO nippos (user_id, `date`, work_time_start, work_time_end, remark) VALUES (?, ?, ?, ?, ?)')
            ->execute([$uid, $date, $start . ':00', $endVal, $remark]);
    }
    json_out(['ok' => true, 'message' => '保存しました。']);
}

if ($action === 'delete') {
    $pdo->prepare('DELETE FROM nippos WHERE user_id = ? AND `date` = ?')->execute([$uid, $date]);
    json_out(['ok' => true, 'message' => '削除しました。']);
}

fail('不正なリクエストです。');
