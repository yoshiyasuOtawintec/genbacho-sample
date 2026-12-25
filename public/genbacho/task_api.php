<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/schedule_lib.php';
require __DIR__ . '/inc/task_lib.php';

$u  = require_admin();
$in = ajax_input();
$action = $in['action'] ?? '';
$id  = (int) ($in['id'] ?? 0);
$pdo = db();
$me  = (int) $u['id'];

function task_row(int $id): array
{
    $st = db()->prepare('SELECT * FROM tasks WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) {
        fail('タスクが見つかりません。', 404);
    }
    return $row;
}

if ($action === 'save') {
    $name = str_in($in, 'name', 100, 'タスク名', true);
    $limit = date_or_null($in['task_limit_date'] ?? '', '対応期限');
    $priority = (int) ($in['priority'] ?? 2);
    if (!isset(PRIORITIES[$priority])) {
        fail('優先度が正しくありません。');
    }
    $status = (string) ($in['status'] ?? '0');
    if (!isset(TASK_STATUSES[$status])) {
        fail('進捗状況が正しくありません。');
    }
    $memo = str_in($in, 'memo', 5000, 'メモ');
    $ext  = str_in($in, 'external_staff_name', 100, '社外担当者名');
    $userIds = int_list($in['user_ids'] ?? []);

    // 顧客：リピート＝マスタから複写 / 新規＝手入力
    $cid = (int) ($in['customer_id'] ?? 0);
    if ($cid > 0) {
        $st = $pdo->prepare('SELECT name, zip_code, address_1, address_2, tel, mail FROM customers WHERE id = ?');
        $st->execute([$cid]);
        $m = $st->fetch();
        if (!$m) {
            fail('顧客が見つかりません。');
        }
        $c = $m;
    } else {
        $cid = null;
        $c = customer_fields($in, 'customer_', false);
    }

    $pdo->beginTransaction();
    try {
        if ($id > 0) {
            task_row($id);
            $pdo->prepare(
                'UPDATE tasks SET name=?, customer_id=?, customer_name=?, customer_zip_code=?, customer_address_1=?,
                        customer_address_2=?, customer_tel=?, customer_mail=?, task_limit_date=?, priority=?, status=?,
                        memo=?, external_staff_name=?, updated_by=? WHERE id=?'
            )->execute([$name, $cid, $c['name'], $c['zip_code'], $c['address_1'], $c['address_2'], $c['tel'], $c['mail'],
                        $limit, $priority, $status, $memo, $ext, $me, $id]);
        } else {
            $pdo->prepare(
                'INSERT INTO tasks (name, customer_id, customer_name, customer_zip_code, customer_address_1,
                        customer_address_2, customer_tel, customer_mail, task_limit_date, priority, status, memo,
                        external_staff_name, create_by, updated_by)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([$name, $cid, $c['name'], $c['zip_code'], $c['address_1'], $c['address_2'], $c['tel'], $c['mail'],
                        $limit, $priority, $status, $memo, $ext, $me, $me]);
            $id = (int) $pdo->lastInsertId();
        }
        task_set_users($id, $userIds);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    json_out(['ok' => true, 'message' => '保存しました。', 'id' => $id]);
}

if ($action === 'status') {
    $status = (string) ($in['status'] ?? '');
    if (!isset(TASK_STATUSES[$status])) {
        fail('進捗状況が正しくありません。');
    }
    task_row($id);
    $pdo->prepare('UPDATE tasks SET status = ?, updated_by = ? WHERE id = ?')->execute([$status, $me, $id]);
    json_out(['ok' => true, 'message' => '更新しました。']);
}

if ($action === 'delete') {
    $pdo->prepare('DELETE FROM tasks WHERE id = ?')->execute([$id]);
    json_out(['ok' => true, 'message' => '削除しました。']);
}

/* タスク → スケジュール展開（顧客マスタ登録・スケジュール・担当・作業を作成） */
if ($action === 'to_schedule') {
    $pdo->beginTransaction();
    try {
        $t = task_row($id);
        if ($t['schedule_id'] !== null) {
            fail('このタスクはすでにスケジュールへ展開済みです。');
        }
        $cid = $t['customer_id'] === null ? 0 : (int) $t['customer_id'];
        if ($cid === 0) {
            if (trim((string) $t['customer_name']) === '') {
                fail('顧客名が未入力です。タスクを編集して顧客名を入力してから展開してください。');
            }
            $cid = customer_insert([
                'name'      => $t['customer_name'], 
                'zip_code'  => $t['customer_zip_code'],
                'address_1' => $t['customer_address_1'], 
                'address_2' => $t['customer_address_2'],
                'tel'       => $t['customer_tel'], 
                'mail'      => $t['customer_mail'],
            ]);
        }
        $place = trim((string) ($in['work_place'] ?? ''));
        if ($place === '') {
            $place = trim($t['customer_address_1'] . ' ' . $t['customer_address_2']);
        }
        $memo = '【タスク】' . $t['name'] . ($t['memo'] !== null && $t['memo'] !== '' ? "\n" . $t['memo'] : '');
        $sid = schedule_save([
            'customer_id'    => $cid,
            'recieve_date'   => substr((string) $t['created_at'], 0, 10),
            'work_date'      => $in['work_date'] ?? '',
            'work_date_end'  => $in['work_date'] ?? '',
            'start_time'     => $in['start_time'] ?? '',
            'end_time'       => $in['end_time'] ?? '',
            'work_place'     => $place,
            'status'         => '0',
            'memo'           => $memo,
            'amount'         => $in['amount'] ?? null,
            'payment_status' => 0,
            'work_ids'       => $in['work_ids'] ?? [],
            'user_ids'       => $in['user_ids'] ?? [],
        ]);
        $pdo->prepare('UPDATE tasks SET customer_id = ?, schedule_id = ?, status = ?, updated_by = ? WHERE id = ?')
            ->execute([$cid, $sid, '3', $me, $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    json_out(['ok' => true, 'message' => 'スケジュールに展開しました。', 'work_date' => (string) ($in['work_date'] ?? '')]);
}

fail('不正なリクエストです。');
