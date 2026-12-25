<?php
declare(strict_types=1);

require_once __DIR__ . '/inc/common.php';
$u = require_admin();
$in = ajax_input();

$action = $in['action'] ?? '';
$id = (int)($in['id'] ?? 0);

if ($id <= 0) {
    fail('対象データが指定されていません。');
}

$pdo = db();

if ($action === 'update') {
    $amount = (int)($in['amount'] ?? 0);
    $paymentMethodId = (int)($in['payment_method_id'] ?? 0);
    $paymentStatus = (string)($in['payment_status'] ?? '0'); // '0':未入金, '1':入金済 など

    try {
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
        json_out(['ok' => true, 'message' => '更新しました。']);
    } catch (Throwable $e) {
        fail('データベースの更新に失敗しました: ' . $e->getMessage());
    }
}

fail('不正なリクエストです。');