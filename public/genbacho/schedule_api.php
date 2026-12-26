<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/schedule_lib.php';

$u  = require_login();
$in = ajax_input();
$action = $in['action'] ?? '';
$id = (int) ($in['id'] ?? 0);
$pdo = db();

/* ---------- 権限チェック（画面で隠すだけでなく、ここで必ず止める） ---------- */
if ($action === 'save') {
    if ($id > 0 ? !can_edit_schedule($u, $id) : !can_create_schedule($u)) {
        deny('この予定を保存する権限がありません。');
    }
    // 予定作成のみ：担当者に自分が入っていない予定は、保存後に自分から見えなくなるため禁止
    if (auth_role($u) === AUTH_CREATE && !in_array((int) $u['id'], int_list($in['user_ids'] ?? []), true)) {
        fail('担当者に自分を含めてください。');
    }
} elseif (in_array($action, ['status', 'paid', 'move', 'delete'], true)) {
    if ($action === 'paid' && !is_admin($u)) {
        deny('入金状況を変更する権限がありません。');
    }
    if (!can_edit_schedule($u, $id)) {
        deny('この予定を変更する権限がありません。');
    }
}

if ($action === 'save') {
    $pdo->beginTransaction();
    try {
        $newId = schedule_save($in, $id);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $row = $pdo->prepare('SELECT work_date FROM schedules WHERE id = ?');
    $row->execute([$newId]);
    json_out(['ok' => true, 'message' => '保存しました。', 'id' => $newId, 'work_date' => $row->fetchColumn()]);
}

if ($action === 'status') {            // 完了チェック・進捗変更
    $status = (string) ($in['status'] ?? '');
    if (!isset(SCHEDULE_STATUSES[$status])) {
        fail('進捗状況が正しくありません。');
    }
    $pdo->beginTransaction();
    if ($status !== '2') {
        deny_if_invoiced($id);
    }
    $pdo->prepare('UPDATE schedules SET status = ?, updated_by = ? WHERE id = ?')->execute([$status, $u['id'], $id]);
    $pdo->commit();
    json_out(['ok' => true, 'message' => '更新しました。']);
}

if ($action === 'paid') {              // 入金状況の切り替え
    $paid = ((int) ($in['paid'] ?? 0)) === 1 ? 1 : 0;
    $pdo->prepare('UPDATE schedules SET payment_status = ?, updated_by = ? WHERE id = ?')->execute([$paid, $u['id'], $id]);
    json_out(['ok' => true, 'message' => '更新しました。']);
}

if ($action === 'move') {              // ドラッグ＆ドロップで作業日を移動（期間予定は日数を保ったまま全体をずらす）
    $newStart = (string) ($in['date'] ?? '');
    if (!valid_date($newStart)) {
        fail('日付が正しくありません。');
    }
    $pdo->beginTransaction();
    deny_if_invoiced($id);
    $st = $pdo->prepare('SELECT work_date, work_date_end FROM schedules WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) {
        fail('スケジュールが見つかりません。');
    }
    $start = new DateTimeImmutable($row['work_date']);
    $end   = new DateTimeImmutable($row['work_date_end'] ?: $row['work_date']);
    $span  = max(0, (int) $start->diff($end)->format('%r%a'));          // 期間の長さ（単日は0）
    $newEnd = (new DateTimeImmutable($newStart))->modify("+$span days")->format('Y-m-d');
    $pdo->prepare('UPDATE schedules SET work_date = ?, work_date_end = ?, updated_by = ? WHERE id = ?')
        ->execute([$newStart, $newEnd, $u['id'], $id]);
    $pdo->commit();
    json_out(['ok' => true, 'message' => '移動しました。', 'work_date' => $newStart, 'work_date_end' => $newEnd]);
}

if ($action === 'delete') {
    $pdo->beginTransaction();
    deny_if_invoiced($id);
    $st = $pdo->prepare('SELECT pic_1, pic_2, pic_3, pic_4, pic_5 FROM schedules WHERE id = ?');
    $st->execute([$id]);
    $pics = $st->fetch() ?: [];
    $pdo->prepare('DELETE FROM schedules WHERE id = ?')->execute([$id]);   // 担当・作業は連動削除
    $pdo->prepare('UPDATE tasks SET schedule_id = NULL WHERE schedule_id = ?')->execute([$id]);
    $pdo->commit();
    foreach ($pics as $f) {
        photo_unlink($f);
    }
    json_out(['ok' => true, 'message' => '削除しました。']);
}

fail('不正なリクエストです。');
