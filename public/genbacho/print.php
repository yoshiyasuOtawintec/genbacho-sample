<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';

$u  = require_login();
$ym = $_GET['ym'] ?? date('Y-m');
if (!valid_ym($ym)) {
    $ym = date('Y-m');
}
$target = target_user($u, $_GET['uid'] ?? null);
$users  = attendance_viewable_users($u);   // 管理者=全員 ／ それ以外=同じ所属の人

page_start('出勤簿印刷', $u);
?>
<section class="card narrow">
  <h1>出勤簿印刷</h1>
  <p class="lead">対象の月を選んでPDFを出力します。</p>
  <form method="get" action="pdf.php" target="_blank" class="stack">
    <label>対象月
      <input type="month" name="ym" value="<?= h($ym) ?>" required>
    </label>
    <?php if (count($users) > 1): ?>
    <label>対象者
      <select name="uid">
        <?php foreach ($users as $x): ?>
          <option value="<?= (int) $x['id'] ?>"<?= (int) $x['id'] === (int) $target['id'] ? ' selected' : '' ?>><?= h($x['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php else: ?>
      <p>対象者：<strong><?= h($target['name']) ?></strong></p>
    <?php endif; ?>
    <button type="submit" class="btn primary">PDFを開く</button>
  </form>
</section>
<?php page_end(); ?>
