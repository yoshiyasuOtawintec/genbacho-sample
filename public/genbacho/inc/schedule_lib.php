<?php
declare(strict_types=1);
require_once __DIR__ . '/invoice_lib.php';

/** 写真の保存先（ブラウザから直接見えない genbacho/data 配下） */
function photo_dir(): string
{
    $d = APP_DIR . '/data/photos';
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d;
}

function photo_unlink(?string $file): void
{
    if ($file && preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $file)) {
        @unlink(photo_dir() . '/' . $file);
    }
}

/**
 * 指定期間(from〜to)に「かかっている」スケジュールを担当者・作業内容付きで取得
 *   開始日〜終了日の期間が from〜to と重なるものを対象にする（複数日の予定は1件のまま返す）
 *   ※ 1日だけ見る場合は from = to を渡せば `? BETWEEN work_date AND work_date_end` と同じ条件になる
 * @return array<int,array>
 */
function schedules_between(string $from, string $to, ?array $viewer = null): array
{
    // $viewer：予定作成のみの人。担当者に「自分」または「自分と同じ所属の人」がいる予定だけに絞る
    $dept = $viewer['department_id'] ?? null;
    $scope = $viewer !== null
        ? ' AND EXISTS (SELECT 1 FROM schedule_users su JOIN users uu ON uu.id = su.user_id WHERE su.schedule_id = s.id AND (su.user_id = ? OR (? IS NOT NULL AND uu.department_id = ?)))'
        : '';
    $st = db()->prepare(
        'SELECT s.*, c.name AS customer_name, c.tel AS customer_tel, c.address_1, c.address_2
           FROM schedules s LEFT JOIN customers c ON c.id = s.customer_id
          WHERE s.work_date <= ? AND s.work_date_end >= ?' . $scope . '
          ORDER BY s.work_date, s.start_time IS NULL, s.start_time, s.id'
    );
    $st->execute($viewer !== null ? [$to, $from, (int) $viewer['id'], $dept, $dept] : [$to, $from]);
    return schedules_attach($st->fetchAll());
}

function schedules_attach(array $rows): array
{
    if (!$rows) {
        return [];
    }
    $ids = array_map(fn($r) => (int) $r['id'], $rows);
    $in  = implode(',', $ids);   // 整数のみ
    $works = $users = [];
    foreach (db()->query(
        "SELECT sw.schedule_id, w.id, w.name, w.color_code FROM schedule_works sw
           JOIN work_types w ON w.id = sw.work_id WHERE sw.schedule_id IN ($in) ORDER BY w.sort_order, w.id"
    ) as $r) {
        $works[(int) $r['schedule_id']][] = ['id' => (int) $r['id'], 'name' => $r['name'], 'color' => $r['color_code']];
    }
    foreach (db()->query(
        "SELECT su.schedule_id, u.id, u.name FROM schedule_users su
           JOIN users u ON u.id = su.user_id WHERE su.schedule_id IN ($in) ORDER BY u.id"
    ) as $r) {
        $users[(int) $r['schedule_id']][] = ['id' => (int) $r['id'], 'name' => $r['name']];
    }
    $out = [];
    foreach ($rows as $r) {
        $sid = (int) $r['id'];
        $pics = [];
        for ($i = 1; $i <= 5; $i++) {
            $pics[] = $r['pic_' . $i] ?: '';
        }
        $out[] = [
            'id'             => $sid,
            'customer_id'    => $r['customer_id'] === null ? null : (int) $r['customer_id'],
            'customer_name'  => $r['customer_name'] ?? '',
            'tel'            => $r['customer_tel'] ?? '',
            'address'        => trim(($r['address_1'] ?? '') . ' ' . ($r['address_2'] ?? '')),
            'recieve_date'   => $r['recieve_date'],
            'work_date'      => $r['work_date'],
            'work_date_end'  => $r['work_date_end'],
            'start_time'     => hm($r['start_time']),
            'end_time'       => hm($r['end_time']),
            'work_place'     => $r['work_place'],
            'weather_id'     => $r['weather_id'] === null ? null : (int) $r['weather_id'],
            'status'         => $r['status'],
            'memo'           => (string) $r['memo'],
            'amount'         => $r['amount'] === null ? null : (int) $r['amount'],
            'payment_method_id' => $r['payment_method_id'] === null ? null : (int) $r['payment_method_id'],
            'payment_status' => (int) $r['payment_status'],
            'pics'           => array_map(fn($p) => $p !== '' ? substr($p, 0, 8) : '', $pics),   // 有無＋キャッシュ更新用の短いトークンのみ（ファイル名は出さない）
            'works'          => $works[$sid] ?? [],
            'users'          => $users[$sid] ?? [],
        ];
    }
    return $out;
}

/** 1件取得（編集用） */
function schedule_find(int $id): ?array
{
    $st = db()->prepare(
        'SELECT s.*, c.name AS customer_name, c.tel AS customer_tel, c.address_1, c.address_2
           FROM schedules s LEFT JOIN customers c ON c.id = s.customer_id WHERE s.id = ?'
    );
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ? schedules_attach([$r])[0] : null;
}

/**
 * スケジュールの登録・更新（呼び出し側でトランザクションを張ること）
 * $in: customer_id | new_customer_*, work_date, work_date_end, start_time, end_time, work_place, weather_id, status,
 *      work_ids[], user_ids[], amount, payment_method_id, payment_status, recieve_date, memo
 */
function schedule_save(array $in, int $id = 0): int
{
    $pdo = db();
    $me  = me_id();

    // 顧客：既存選択 or 新規登録
    // 顧客なし（顧客を持たない単純な予定）：customer_id は NULL。金額・支払・入金は扱わない
    $noCust = !empty($in['no_customer']);
    $cid = $noCust ? 0 : (int) ($in['customer_id'] ?? 0);
    if ($noCust) {
        $cid = null;
    } elseif ($cid > 0) {
        $chk = $pdo->prepare('SELECT 1 FROM customers WHERE id = ?');
        $chk->execute([$cid]);
        if (!$chk->fetchColumn()) {
            fail('顧客が見つかりません。');
        }
    } else {
        $c = customer_fields($in, 'new_customer_', true);
        $cid = customer_insert($c);
    }

    $workDate = date_or_null($in['work_date'] ?? '', '作業日');
    if ($workDate === null) {
        fail('作業日を入力してください。');
    }
    // 終了日：未入力、または開始日より前なら開始日（＝単日）に補正する
    $workDateEnd = date_or_null($in['work_date_end'] ?? '', '終了日');
    if ($workDateEnd === null || $workDateEnd < $workDate) {
        $workDateEnd = $workDate;
    }
    $start = time_or_null($in['start_time'] ?? '', '開始時間');
    $end   = time_or_null($in['end_time'] ?? '', '終了時間');
    if ($start !== null && $end !== null && $end <= $start) {
        fail('終了時間は開始時間より後にしてください。');
    }
    $recieve = date_or_null($in['recieve_date'] ?? '', '受付日');
    $place   = str_in($in, 'work_place', 255, '作業場所');
    $memo    = str_in($in, 'memo', 5000, '備考');
    $weather = (int) ($in['weather_id'] ?? 0);
    if ($weather > 0) {
        $chk = $pdo->prepare('SELECT 1 FROM weathers WHERE id = ?');
        $chk->execute([$weather]);
        if (!$chk->fetchColumn()) {
            fail('天気が正しくありません。');
        }
    }
    $weatherVal = $weather > 0 ? $weather : null;
    $status  = (string) ($in['status'] ?? '0');
    if (!isset(SCHEDULE_STATUSES[$status])) {
        fail('進捗状況が正しくありません。');
    }
    // 金額・支払方法・入金は 管理者 だけが変更できる（管理者以外は、送られてきても無視し、既存の値を保つ）
    $cu = current_user();
    $canMoney = $cu !== null && is_admin($cu);
    $amount = $canMoney ? money_or_null($in['amount'] ?? null, '金額') : null;
    $pm = $canMoney ? (int) ($in['payment_method_id'] ?? 0) : 0;
    if ($pm > 0) {
        $chk = $pdo->prepare('SELECT 1 FROM payment_methods WHERE id = ?');
        $chk->execute([$pm]);
        if (!$chk->fetchColumn()) {
            fail('支払方法が正しくありません。');
        }
    }
    $pmVal = $pm > 0 ? $pm : null;
    $paid  = ($canMoney && ((int) ($in['payment_status'] ?? 0)) === 1) ? 1 : 0;
    if ($cid === null) {   // 顧客なしは金額関係を必ず空にする（請求・未入金の対象外）
        $amount = null; $pmVal = null; $paid = 0; $canMoney = true;
    }

    $workIds = int_list($in['work_ids'] ?? []);
    $userIds = int_list($in['user_ids'] ?? []);
    if (!$workIds) {
        fail('作業内容を1つ以上選択してください。');
    }
    if (!$userIds) {
        fail('担当者を1人以上選択してください。');
    }
    foreach ([['work_types', $workIds, '作業内容'], ['users', $userIds, '担当者']] as [$tbl, $ids, $label]) {
        $q = $pdo->query("SELECT COUNT(*) FROM $tbl WHERE id IN (" . implode(',', $ids) . ')');
        if ((int) $q->fetchColumn() !== count($ids)) {
            fail($label . 'が正しくありません。');
        }
    }

    if ($id > 0) {
        $chk = $pdo->prepare('SELECT customer_id, work_date, work_date_end, amount, payment_method_id, payment_status, invoice_id FROM schedules WHERE id = ? FOR UPDATE');
        $chk->execute([$id]);
        $cur = $chk->fetch();
        if (!$cur) {
            fail('スケジュールが見つかりません。');
        }
        // 顧客なしにすると金額・入金が消えるため、登録済みの予定では管理者だけに許可する
        if ($cid === null && !($cu !== null && is_admin($cu))
            && ($cur['amount'] !== null || $cur['payment_method_id'] !== null || (int) $cur['payment_status'] === 1)) {
            fail('金額・入金が登録されている予定を「顧客なし」に変更できるのは、管理者だけです。');
        }
        // 請求済み：請求書に載る項目は変更できない
        if ($cur['invoice_id'] !== null && ($cid !== (int) $cur['customer_id'] || $workDate !== $cur['work_date'] || $workDateEnd !== $cur['work_date_end']
            || $status !== '2' || ($canMoney && $amount !== (int) $cur['amount']))) {
            fail_invoiced((int) $cur['invoice_id']);
        }
        if ($canMoney) {
            $pdo->prepare(
                'UPDATE schedules SET customer_id=?, recieve_date=?, work_date=?, work_date_end=?, start_time=?, end_time=?, work_place=?, weather_id=?,
                        status=?, memo=?, amount=?, payment_method_id=?, payment_status=?, updated_by=? WHERE id=?'
            )->execute([$cid, $recieve, $workDate, $workDateEnd, $start, $end, $place, $weatherVal, $status, $memo, $amount, $pmVal, $paid, $me, $id]);
        } else {   // 金額関係の列は更新しない（既存の値のまま）
            $pdo->prepare(
                'UPDATE schedules SET customer_id=?, recieve_date=?, work_date=?, work_date_end=?, start_time=?, end_time=?, work_place=?, weather_id=?,
                        status=?, memo=?, updated_by=? WHERE id=?'
            )->execute([$cid, $recieve, $workDate, $workDateEnd, $start, $end, $place, $weatherVal, $status, $memo, $me, $id]);
        }
        $pdo->prepare('DELETE FROM schedule_users WHERE schedule_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM schedule_works WHERE schedule_id = ?')->execute([$id]);
    } else {
        $pdo->prepare(
            'INSERT INTO schedules (customer_id, recieve_date, work_date, work_date_end, start_time, end_time, work_place, weather_id,
                    status, memo, amount, payment_method_id, payment_status, create_by, updated_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([$cid, $recieve, $workDate, $workDateEnd, $start, $end, $place, $weatherVal, $status, $memo, $amount, $pmVal, $paid, $me, $me]);
        $id = (int) $pdo->lastInsertId();
    }
    $iu = $pdo->prepare('INSERT INTO schedule_users (schedule_id, user_id, create_by, updated_by) VALUES (?,?,?,?)');
    foreach ($userIds as $x) {
        $iu->execute([$id, $x, $me, $me]);
    }
    $iw = $pdo->prepare('INSERT INTO schedule_works (schedule_id, work_id, create_by, updated_by) VALUES (?,?,?,?)');
    foreach ($workIds as $x) {
        $iw->execute([$id, $x, $me, $me]);
    }
    return $id;
}
