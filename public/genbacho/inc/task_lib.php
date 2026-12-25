<?php
declare(strict_types=1);

/** タスク一覧（担当者・展開先日付付き）。$where は固定のSQL断片のみ渡すこと */
function tasks_fetch(string $where, array $params = []): array
{
    $st = db()->prepare(
        "SELECT t.*, s.work_date AS schedule_date,
                (t.status <> '3' AND t.task_limit_date IS NOT NULL AND t.task_limit_date < CURDATE()) AS is_overdue
           FROM tasks t LEFT JOIN schedules s ON s.id = t.schedule_id
          WHERE $where
          ORDER BY t.task_limit_date IS NULL, t.task_limit_date, t.priority, t.id"
    );
    $st->execute($params);
    $rows = $st->fetchAll();
    if (!$rows) {
        return [];
    }
    $in = implode(',', array_map(fn($r) => (int) $r['id'], $rows));
    $users = [];
    foreach (db()->query(
        "SELECT tu.task_id, u.id, u.name FROM task_users tu JOIN users u ON u.id = tu.user_id
          WHERE tu.task_id IN ($in) ORDER BY u.id"
    ) as $r) {
        $users[(int) $r['task_id']][] = ['id' => (int) $r['id'], 'name' => $r['name']];
    }
    return array_map(fn($r) => [
        'id'            => (int) $r['id'],
        'name'          => $r['name'],
        'customer_id'   => $r['customer_id'] === null ? null : (int) $r['customer_id'],
        'customer_name' => $r['customer_name'],
        'customer_zip_code'  => $r['customer_zip_code'],
        'customer_address_1' => $r['customer_address_1'],
        'customer_address_2' => $r['customer_address_2'],
        'customer_tel'  => $r['customer_tel'],
        'customer_mail' => $r['customer_mail'],
        'limit'         => $r['task_limit_date'],
        'priority'      => (int) $r['priority'],
        'status'        => $r['status'],
        'memo'          => (string) $r['memo'],
        'external'      => $r['external_staff_name'],
        'schedule_id'   => $r['schedule_id'] === null ? null : (int) $r['schedule_id'],
        'schedule_date' => $r['schedule_date'],
        'overdue'       => (bool) $r['is_overdue'],
        'users'         => $users[(int) $r['id']] ?? [],
    ], $rows);
}

function task_set_users(int $taskId, array $userIds): void
{
    $pdo = db();
    $me  = me_id();
    if ($userIds) {
        $q = $pdo->query('SELECT COUNT(*) FROM users WHERE id IN (' . implode(',', $userIds) . ')');
        if ((int) $q->fetchColumn() !== count($userIds)) {
            fail('担当者が正しくありません。');
        }
    }
    $pdo->prepare('DELETE FROM task_users WHERE task_id = ?')->execute([$taskId]);
    $ins = $pdo->prepare('INSERT INTO task_users (task_id, user_id, create_by, updated_by) VALUES (?,?,?,?)');
    foreach ($userIds as $x) {
        $ins->execute([$taskId, $x, $me, $me]);
    }
}
