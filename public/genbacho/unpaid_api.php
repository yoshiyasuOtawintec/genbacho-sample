<?php
declare(strict_types=1);

require_once __DIR__ . '/inc/common.php';
require_once __DIR__ . '/inc/invoice_lib.php';
$u = require_admin();
$in = ajax_input();

$action = $in['action'] ?? '';
$id = (int)($in['id'] ?? 0);

if ($id <= 0) {
    fail('対象データが指定されていません。');
}

$pdo = db();

if ($action === 'update') {
    $amount = money_or_null($in['amount'] ?? null, '金額');   // 空欄は「未入力」のまま残す（0円＝請求しない、と区別する）
    $paymentMethodId = (int)($in['payment_method_id'] ?? 0);
    $paymentStatus = (string)($in['payment_status'] ?? '0'); // '0':未入金, '1':入金済 など

    try {
        $pdo->beginTransaction();
        $chk = $pdo->prepare('SELECT amount, invoice_id FROM schedules WHERE id = ? FOR UPDATE');
        $chk->execute([$id]);
        $cur = $chk->fetch();
        if (!$cur) {
            fail('スケジュールが見つかりません。', 404);
        }
        if ($cur['invoice_id'] !== null && $amount !== (int) $cur['amount']) {
            fail_invoiced((int) $cur['invoice_id']);
        }
        $st = $pdo->prepare(
            "UPDATE schedules 
               SET amount = ?, 
                   payment_method_id = ?, 
                   payment_status = ?, 
                   updated_by = ? 
             WHERE id = ?"
        );
        $st->execute([
            $amount,
            $paymentMethodId > 0 ? $paymentMethodId : null,
            $paymentStatus,
            (int)$u['id'],
            $id
        ]);
        $pdo->commit();
        json_out(['ok' => true, 'message' => '更新しました。']);
    } catch (Throwable $e) {
        fail('データベースの更新に失敗しました: ' . $e->getMessage());
    }
}

fail('不正なリクエストです。');