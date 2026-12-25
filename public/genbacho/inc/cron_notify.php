<?php
declare(strict_types=1);

// cron実行時のエラーログ出力設定
ini_set('display_errors', '1');
error_reporting(E_ALL);

// require_once __DIR__ . '/inc/common.php';
require_once __DIR__ . '/common.php';

// --------------------------------------------------
// 設定情報（ご提示いただいた実際のトークンとグループID）
// --------------------------------------------------
define('LINE_ACCESS_TOKEN', getenv('NIPPO_LINE_TOKEN') ?: '');   // 未設定ならLINE通知は送らない
define('LINE_GROUP_ID',     getenv('NIPPO_LINE_GROUP') ?: '');

/**
 * LINE Messaging API (Push Message) へメッセージを送信する関数
 */
function send_line_push(string $messageText): bool {
    if (LINE_ACCESS_TOKEN === '' || LINE_GROUP_ID === '') {
        return false;   // LINE未設定
    }
    $postData = [
        'to' => LINE_GROUP_ID,
        'messages' => [
            [
                'type' => 'text',
                'text' => $messageText
            ]
        ]
    ];

    $ch = curl_init('https://api.line.me/v2/bot/message/push');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($postData, JSON_UNESCAPED_UNICODE));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json; charset=UTF-8',
        'Authorization: Bearer ' . LINE_ACCESS_TOKEN
    ]);

    $result = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200) {
        error_log('[LINE Push Error] HTTP Code: ' . $httpCode . ' Response: ' . $result);
        return false;
    }
    return true;
}

$today = date('Y-m-d');
$messages_to_send = [];

try {
    $pdo = db();

    // ==========================================
    // 1. タスクチェック（毎日実行）
    // ==========================================
    // task_limit_date が今日であり、status <> '3'（完了以外）のデータ
    $st_task = $pdo->prepare(
        "SELECT t.name, t.customer_name 
         FROM tasks t 
         WHERE t.task_limit_date <= ? AND t.status <> '3'
         ORDER BY t.priority ASC, t.id ASC"
    );
    $st_task->execute([$today]);
    $tasks = $st_task->fetchAll();

    if (!empty($tasks)) {
        $task_msg = "【本日期限のタスク通知】\n";
        $task_msg .= "━━━━━━━━━━━━\n";
        foreach ($tasks as $t) {
            $cust = !empty($t['customer_name']) ? '（顧客: ' . $t['customer_name'] . '）' : '';
            $task_msg .= "・ " . $t['name'] . $cust . "\n";
        }
        $task_msg .= "━━━━━━━━━━━━";
        $messages_to_send[] = trim($task_msg);
    }
    
    // ==========================================
    // 2. スケジュール未入金チェック（月末のみ判断）
    // ==========================================
    $is_end_of_month = ($today === date('Y-m-t')); // 今日が当月末日かどうか

    if ($is_end_of_month) {
        // work_date が前月まで（当月初日より前）であり、payment_status = 0（未入金）のデータ
        $st_sched = $pdo->prepare(
            "SELECT s.work_date, c.name AS customer_name,
                    (SELECT GROUP_CONCAT(wt.name SEPARATOR '、') 
                     FROM schedule_works swt 
                     JOIN work_types wt ON swt.work_id = wt.id 
                     WHERE swt.schedule_id = s.id) AS work_types_str
             FROM schedules s
             JOIN customers c ON s.customer_id = c.id
             WHERE s.work_date < DATE_FORMAT(?, '%Y-%m-01') 
               AND s.payment_status = 0
               AND s.amount > 0
             ORDER BY s.work_date ASC, s.id ASC"
        );
        $st_sched->execute([$today]);
        $unpaid_schedules = $st_sched->fetchAll();

        if (!empty($unpaid_schedules)) {
            $sched_msg = "【前月までの未入金一覧（月末通知）】\n";
            $sched_msg .= "━━━━━━━━━━━━\n";
            foreach ($unpaid_schedules as $us) {
                $works = !empty($us['work_types_str']) ? $us['work_types_str'] : '作業費用';
                $sched_msg .= sprintf(
                    "・ [%s] %s様\n 内容：%s\n",
                    $us['work_date'],
                    $us['customer_name'],
                    $works
                );
            }
            $sched_msg .= "━━━━━━━━━━━━";
            $messages_to_send[] = trim($sched_msg);
        }
    }

    // ==========================================
    // 3. まとめてLINEへ送信
    // ==========================================
    if (!empty($messages_to_send)) {
        $full_message = implode("\n\n", $messages_to_send);
        send_line_push($full_message);
    }

    echo "Cron notification check completed successfully.\n";

} catch (Throwable $e) {
    error_log('[Cron Error] ' . $e->getMessage());
    echo "Error: " . $e->getMessage() . "\n";
}