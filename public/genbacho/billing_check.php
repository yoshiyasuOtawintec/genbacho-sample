<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/invoice_lib.php';

/** 請求漏れチェック：終わったのに請求していない仕事を、過去の月の分も含めて出す */
$u  = require_admin();
$ym = valid_ym($_GET['ym'] ?? null) ? $_GET['ym'] : date('Y-m');
$start = $ym . '-01';
$end   = date('Y-m-t', strtotime($start));

/** 未請求の予定を条件で絞って取り出す（顧客なしは対象外） */
$jobs = function (string $where, array $args = []) use ($end): array {
    $st = db()->prepare("SELECT s.id, s.work_date, s.work_date_end, s.amount, s.customer_id, c.name AS customer,
            (SELECT GROUP_CONCAT(w.name SEPARATOR '、') FROM schedule_works sw JOIN work_types w ON w.id = sw.work_id WHERE sw.schedule_id = s.id) AS works,
            (SELECT GROUP_CONCAT(x.name SEPARATOR '、') FROM schedule_users su JOIN users x ON x.id = su.user_id WHERE su.schedule_id = s.id) AS members
        FROM schedules s JOIN customers c ON c.id = s.customer_id
        WHERE s.invoice_id IS NULL AND s.work_date_end BETWEEN ? AND ? AND $where
        ORDER BY s.work_date_end, s.id");
    $st->execute([billing_start(), $end, ...$args]);
    return $st->fetchAll();
};
$noAmount = $jobs("s.status = '2' AND s.amount IS NULL");
$notDone  = $jobs("s.status <> '2' AND s.work_date_end < ?", [date('Y-m-d')]);
$zero     = $jobs("s.status = '2' AND s.amount = 0");
$unbilled = $jobs("s.status = '2' AND s.amount > 0 AND s.payment_status = 0");

$byCust = [];
foreach ($unbilled as $r) {
    $b = &$byCust[(int) $r['customer_id']];
    $b ??= ['name' => $r['customer'], 'count' => 0, 'total' => 0, 'old' => 0];
    $b['count']++;
    $b['total'] += (int) $r['amount'];
    $b['old']   += $r['work_date_end'] < $start ? 1 : 0;
    unset($b);
}

$table = function (array $rows, string $button): void { ?>
  <div class="table-wrap"><table class="grid">
    <thead><tr><th>作業日</th><th>お客様</th><th>作業内容</th><th>担当</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><?= h($r['work_date']) ?><?= $r['work_date'] !== $r['work_date_end'] ? ' 〜 ' . h($r['work_date_end']) : '' ?></td>
        <td><?= h($r['customer']) ?></td><td><?= h($r['works']) ?></td><td><?= h($r['members']) ?></td>
        <td><a class="btn small" href="schedule_edit.php?id=<?= (int) $r['id'] ?>"><?= h($button) ?></a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
<?php };

page_start('請求漏れチェック', $u);
?>
<div class="toolbar">
  <h1 class="page-title">請求漏れチェック</h1>
  <span class="spacer"></span>
  <form method="get" class="toolbar" style="margin:0">
    <input type="month" name="ym" value="<?= h($ym) ?>" aria-label="対象の月" style="width:auto;margin:0">
    <button type="submit" class="btn">この月まで表示</button>
  </form>
</div>
<p class="summary">
  未請求 <strong><?= count($unbilled) ?></strong>件 <strong>¥<?= number_format(array_sum(array_column($byCust, 'total'))) ?></strong>
  ／ 金額未入力 <strong><?= count($noAmount) ?></strong>件 ／ 完了し忘れ <strong><?= count($notDone) ?></strong>件 ／ 請求しない <?= count($zero) ?>件
</p>
<?php if (!$unbilled && !$noAmount && !$notDone): ?>
  <p class="okmsg">請求漏れはありません。</p>
<?php endif; ?>

<?php if ($noAmount): ?>
  <h2>金額未入力（<?= count($noAmount) ?>件）</h2>
  <p class="hint" style="margin-bottom:.5rem">完了していますが、金額が入っていないため請求できません。</p>
  <?php $table($noAmount, '金額を入れる'); ?>
<?php endif; ?>

<?php if ($notDone): ?>
  <h2>完了し忘れ（<?= count($notDone) ?>件）</h2>
  <p class="hint" style="margin-bottom:.5rem">作業日を過ぎていますが、進捗が「完了」になっていません。</p>
  <?php $table($notDone, '予定を開く'); ?>
<?php endif; ?>

<?php if ($byCust): ?>
  <h2>未請求（<?= count($unbilled) ?>件）</h2>
  <div class="table-wrap"><table class="grid">
    <thead><tr><th>お客様</th><th style="text-align:right">件数</th><th style="text-align:right">金額（税込）</th><th></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($byCust as $cid => $b): ?>
      <tr>
        <td><?= h($b['name']) ?></td>
        <td class="num" style="text-align:right"><?= $b['count'] ?>件</td>
        <td class="num" style="text-align:right">¥<?= number_format($b['total']) ?></td>
        <td><?php if ($b['old']): ?><span class="badge amber">うち先月以前 <?= $b['old'] ?>件</span><?php endif; ?></td>
        <td><a class="btn small primary" href="invoice.php?ym=<?= h($ym) ?>&customer_id=<?= $cid ?>">請求書を発行へ</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
<?php endif; ?>

<?php if ($zero): ?>
  <details style="margin-top:1.4rem">
    <summary>請求しない（0円）<?= count($zero) ?>件</summary>
    <p class="hint" style="margin-bottom:.5rem">金額が0円の仕事です。間違って0円になっていないか、確認してください。</p>
    <?php $table($zero, '予定を開く'); ?>
  </details>
<?php endif; ?>
<?php page_end();
