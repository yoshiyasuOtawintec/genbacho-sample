<?php
declare(strict_types=1);

require_once __DIR__ . '/inc/common.php';
require_once __DIR__ . '/inc/task_lib.php';
$u = require_admin();

// ── 絞り込み条件 ──
$status = $_GET['status'] ?? 'open';              // open=未完了 / all=すべて / 0〜3
if ($status !== 'open' && $status !== 'all' && !isset(TASK_STATUSES[$status])) {
    $status = 'open';
}
$uid = (int) ($_GET['uid'] ?? 0);                 // 担当者（0=全員）
$from = $_GET['from'] ?? '';                      // 期限 開始
$to   = $_GET['to'] ?? '';                        // 期限 終了
$valid_date = fn(string $d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
if (!$valid_date($from)) $from = '';
if (!$valid_date($to))   $to = '';

$where = ['1=1'];
$params = [];
if ($status === 'open') {
    $where[] = "t.status <> '3'";
} elseif ($status !== 'all') {
    $where[] = 't.status = ?';
    $params[] = $status;
}
if ($uid > 0) {
    $where[] = 't.id IN (SELECT task_id FROM task_users WHERE user_id = ?)';
    $params[] = $uid;
}
if ($from !== '') { $where[] = 't.task_limit_date >= ?'; $params[] = $from; }
if ($to !== '')   { $where[] = 't.task_limit_date <= ?'; $params[] = $to; }

$tasks = tasks_fetch(implode(' AND ', $where), $params);

/** 担当者名（社内＋外部）を「、」区切りで返す */
function task_staff(array $t): string
{
    $names = array_column($t['users'], 'name');
    if (!empty($t['external'])) {
        $names[] = $t['external'] . '(外部)';
    }
    return implode('、', $names);
}

// ── PDF出力 ──
if (($_GET['action'] ?? '') === 'pdf') {
    require_once __DIR__ . '/lib/tcpdf/tcpdf.php';

    $pdf = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);   // 横向きA4
    $pdf->SetCreator('Genbacho');
    $pdf->SetAuthor('げんば帳');
    $pdf->SetTitle('タスク一覧表');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(10, 10, 10);
    $pdf->SetAutoPageBreak(true, 12);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->AddPage();
    $font = 'kozgopromedium';

    // 列幅（合計 277mm）
    $cols = [
        ['No',       10, 'C'],
        ['タスク名',   62, 'L'],
        ['顧客',      45, 'L'],
        ['担当者',     36, 'L'],
        ['期限',      22, 'C'],
        ['優先度',     14, 'C'],
        ['進捗',      20, 'C'],
        ['作業予定日',  22, 'C'],
        ['メモ',      46, 'L'],
    ];
    $drawHead = function () use ($pdf, $cols, $font) {
        $pdf->SetFont($font, '', 9);
        $pdf->SetFillColor(225, 232, 229);
        foreach ($cols as $i => [$label, $w]) {
            $pdf->Cell($w, 7, $label, 1, $i === count($cols) - 1 ? 1 : 0, 'C', true);
        }
    };

    // タイトル・条件
    $pdf->SetFont($font, 'B', 15);
    $pdf->Cell(0, 9, 'タスク一覧表', 0, 1, 'C');
    $cond = ['進捗：' . ($status === 'open' ? '未完了' : ($status === 'all' ? 'すべて' : TASK_STATUSES[$status]))];
    if ($uid > 0) {
        foreach (master_users() as $mu) {
            if ((int) $mu['id'] === $uid) $cond[] = '担当：' . $mu['name'];
        }
    }
    if ($from !== '' || $to !== '') $cond[] = '期限：' . ($from ?: '') . ' ～ ' . ($to ?: '');
    $pdf->SetFont($font, '', 9);
    $pdf->Cell(190, 6, implode('　', $cond) . '　　件数：' . count($tasks) . ' 件', 0, 0, 'L');
    $pdf->Cell(87, 6, '出力日：' . date('Y年n月j日'), 0, 1, 'R');
    $drawHead();

    $lineH = 5;
    $no = 0;
    foreach ($tasks as $t) {
        $no++;
        $cells = [
            (string) $no,
            $t['name'],
            (string) $t['customer_name'],
            task_staff($t),
            $t['limit'] ? date('Y/m/d', strtotime($t['limit'])) : '',
            PRIORITIES[$t['priority']] ?? '',
            TASK_STATUSES[$t['status']] ?? '',
            $t['schedule_date'] ? date('Y/m/d', strtotime($t['schedule_date'])) : '',
            str_replace(["\r\n", "\r", "\n"], ' ', $t['memo']),
        ];

        // 行の高さ＝最も行数の多いセルに合わせる（折り返し対応）
        $pdf->SetFont($font, '', 8.5);
        $lines = 1;
        foreach ($cells as $i => $txt) {
            $lines = max($lines, $pdf->getNumLines($txt, $cols[$i][1] - 1.4));
        }
        $rowH = max(7, $lines * $lineH + 1.5);

        if ($pdf->GetY() + $rowH > $pdf->getPageHeight() - 12) {
            $pdf->AddPage();
            $drawHead();
            $pdf->SetFont($font, '', 8.5);
        }

        $overdue = $t['overdue'];
        $x = $pdf->GetX();
        $y = $pdf->GetY();
        foreach ($cells as $i => $txt) {
            $w = $cols[$i][1];
            $isDone = $t['status'] === '3';
            $pdf->SetTextColor($overdue && $i === 4 ? 200 : 0, 0, 0);
            if ($isDone) $pdf->SetTextColor(120, 120, 120);
            $pdf->MultiCell($w, $rowH, $txt, 1, $cols[$i][2], false, 0, $x, $y, true, 0, false, true, $rowH, 'M');
            $x += $w;
        }
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetXY(10, $y + $rowH);
    }

    if (!$tasks) {
        $pdf->Cell(277, 10, '該当するタスクはありません。', 1, 1, 'C');
    }

    if (ob_get_length()) ob_end_clean();
    $pdf->Output('task_list_' . date('Ymd') . '.pdf', 'I');
    exit;
}

// ── 画面 ──
page_start('タスク一覧表', $u);
$pdfQuery = http_build_query(['status' => $status, 'uid' => $uid ?: '', 'from' => $from, 'to' => $to, 'action' => 'pdf']);
?>
<div class="wrap" style="max-width: 1400px; margin: 0 auto; padding: 0;">
  <h1 class="page-title" style="margin-bottom: 20px;">タスク一覧表</h1>

  <form method="get" class="filter-form" style="margin-bottom: 20px; display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
    <select name="status" style="height: 36px; width: 160px;">
      <option value="open"<?= $status === 'open' ? ' selected' : '' ?>>未完了</option>
      <option value="all"<?= $status === 'all' ? ' selected' : '' ?>>すべて</option>
      <?php foreach (TASK_STATUSES as $k => $label): ?>
        <option value="<?= h((string) $k) ?>"<?= (string) $k === $status ? ' selected' : '' ?>><?= h($label) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="uid" style="height: 36px; width: 160px;">
      <option value="0">担当者：全員</option>
      <?php foreach (master_users() as $mu): ?>
        <option value="<?= (int) $mu['id'] ?>"<?= (int) $mu['id'] === $uid ? ' selected' : '' ?>><?= h($mu['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <input type="date" name="from" value="<?= h($from) ?>" style="height: 36px; width: 160px;">
    <span>～</span>
    <input type="date" name="to" value="<?= h($to) ?>" style="height: 36px; width: 160px;">
    <button type="submit" class="btn" style="height: 36px; padding: 0 15px; cursor: pointer;">表示</button>
    <a href="task_report.php?<?= h($pdfQuery) ?>" class="btn btn-secondary" target="_blank" style="display: inline-flex; align-items: center; height: 36px; padding: 0 15px; box-sizing: border-box; background: var(--navy); color: #fff; text-decoration: none; border-radius: 4px;">PDF出力</a>
  </form>

  <div class="summary-box" style="background: #f8f9fa; padding: 15px; border: 1px solid #dee2e6; border-radius: 4px; margin-bottom: 20px; font-weight: bold; color: #555;">
    該当件数：<strong><?= count($tasks) ?></strong> 件
  </div>

  <div class="table-responsive" style="overflow-x: auto;">
    <table class="table" style="width: 100%; border-collapse: collapse; background: #fff; border: 1px solid #bbb;">
      <thead>
        <tr style="background: #f1f3f5; text-align: left;">
          <?php foreach (['No', 'タスク名', '顧客', '担当者', '期限', '優先度', '進捗', '作業予定日', 'メモ'] as $label): ?>
            <th style="padding: 10px; border: 1px solid #bbb; white-space: nowrap;"><?= h($label) ?></th>
          <?php endforeach; ?>
        </tr>
      </thead>
      <tbody>
      <?php if (!$tasks): ?>
        <tr><td colspan="9" style="padding: 20px; text-align: center; border: 1px solid #bbb; color: #666;">該当するタスクはありません。</td></tr>
      <?php endif; ?>
      <?php foreach ($tasks as $i => $t): ?>
        <tr<?= $t['status'] === '3' ? ' style="color:#888"' : '' ?>>
          <td style="padding: 8px; border: 1px solid #bbb; text-align: center;"><?= $i + 1 ?></td>
          <td style="padding: 8px; border: 1px solid #bbb;"><?= h($t['name']) ?></td>
          <td style="padding: 8px; border: 1px solid #bbb;"><?= h((string) $t['customer_name']) ?></td>
          <td style="padding: 8px; border: 1px solid #bbb;"><?= h(task_staff($t)) ?></td>
          <td style="padding: 8px; border: 1px solid #bbb; white-space: nowrap;<?= $t['overdue'] ? ' color:#c00;font-weight:700;' : '' ?>"><?= h((string) $t['limit']) ?></td>
          <td style="padding: 8px; border: 1px solid #bbb; text-align: center;"><?= h(PRIORITIES[$t['priority']] ?? '') ?></td>
          <td style="padding: 8px; border: 1px solid #bbb; text-align: center;"><?= h(TASK_STATUSES[$t['status']] ?? '') ?></td>
          <td style="padding: 8px; border: 1px solid #bbb; white-space: nowrap;"><?= h((string) $t['schedule_date']) ?></td>
          <td style="padding: 8px; border: 1px solid #bbb;"><?= nl2br(h($t['memo'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php page_end(); ?>
