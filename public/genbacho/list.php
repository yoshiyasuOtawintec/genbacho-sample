<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';

$u  = require_login();
$ym = $_GET['ym'] ?? date('Y-m');
if (!valid_ym($ym)) {
    $ym = date('Y-m');
}
$target = target_user($u, $_GET['uid'] ?? null);
$rows   = month_rows((int) $target['id'], $ym);

$prev = (new DateTimeImmutable($ym . '-01'))->modify('-1 month')->format('Y-m');
$next = (new DateTimeImmutable($ym . '-01'))->modify('+1 month')->format('Y-m');
$q    = fn(string $m) => 'list.php?' . http_build_query(['ym' => $m, 'uid' => $target['id']]);

$users = attendance_viewable_users($u);                       // 管理者=全員 ／ それ以外=同じ所属の人
$canEditTarget = is_admin($u) || (int) $target['id'] === (int) $u['id'];   // 修正できるのは 管理者 か本人だけ

$days = 0;
$total = 0;
foreach ($rows as $r) {
    if ($r['record']) {
        $days++;
        $total += work_minutes($r['record']['work_time_start'], $r['record']['work_time_end']) ?? 0;
    }
}

page_start('日報', $u);
?>
<div class="toolbar">
  <h1 class="page-title">日報</h1>
  <span class="spacer"></span>
  <a class="btn" href="kintai.php">出退勤の打刻</a>
  <a class="btn" href="print.php">出勤簿印刷</a>
</div>
<div class="toolbar">
  <div class="month-nav">
    <a class="btn" href="<?= h($q($prev)) ?>" aria-label="前月">‹</a>
    <strong class="ym"><?= (int) substr($ym, 0, 4) ?>年<?= (int) substr($ym, 5, 2) ?>月</strong>
    <a class="btn" href="<?= h($q($next)) ?>" aria-label="翌月">›</a>
  </div>
  <?php if (count($users) > 1): ?>
  <form method="get" class="user-pick">
    <input type="hidden" name="ym" value="<?= h($ym) ?>">
    <label>対象者
      <select name="uid" onchange="this.form.submit()">
        <?php foreach ($users as $x): ?>
          <option value="<?= (int) $x['id'] ?>"<?= (int) $x['id'] === (int) $target['id'] ? ' selected' : '' ?>><?= h($x['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  </form>
  <?php else: ?>
    <span class="user-name"><?= h($target['name']) ?></span>
  <?php endif; ?>
  <a class="btn" target="_blank" rel="noopener"
     href="pdf.php?<?= h(http_build_query(['ym' => $ym, 'uid' => $target['id']])) ?>">この月をPDF出力</a>
</div>

<p class="summary">出勤 <strong><?= $days ?></strong> 日 ／ 合計 <strong><?= fmt_minutes($total) ?></strong> 時間</p>

<div class="table-wrap">
<table class="grid" id="grid" data-uid="<?= (int) $target['id'] ?>">
  <thead>
    <tr><th>日</th><th>曜</th><th>出勤</th><th>退勤</th><th>勤務時間</th><th>備考</th><th></th></tr>
  </thead>
  <tbody>
  <?php foreach ($rows as $r):
      $rec = $r['record'];
      $cls = $r['wday'] === 0 ? 'sun' : ($r['wday'] === 6 ? 'sat' : '');
      $s = $rec ? hm($rec['work_time_start']) : '';
      $e = $rec ? hm($rec['work_time_end']) : '';
  ?>
    <tr class="<?= $cls ?>"
        data-date="<?= h($r['date']) ?>" data-label="<?= (int) substr($r['date'], 5, 2) ?>月<?= $r['day'] ?>日（<?= WEEKDAYS[$r['wday']] ?>）"
        data-start="<?= h($s) ?>" data-end="<?= h($e) ?>" data-remark="<?= h($rec['remark'] ?? '') ?>">
      <td class="num"><?= $r['day'] ?></td>
      <td><?= WEEKDAYS[$r['wday']] ?></td>
      <td class="num"><?= h($s) ?></td>
      <td class="num"><?= h($e) ?></td>
      <td class="num"><?= h(fmt_minutes($rec ? work_minutes($rec['work_time_start'], $rec['work_time_end']) : null)) ?></td>
      <td class="remark"><?= h($rec['remark'] ?? '') ?></td>
      <td><?php if ($canEditTarget): ?><button type="button" class="btn small edit"><?= $rec ? '修正' : '入力' ?></button><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<dialog id="editDlg" aria-labelledby="dlgTitle">
  <form method="dialog" id="editForm">
    <h2 id="dlgTitle">勤怠の修正</h2>
    <p class="dlg-date" id="dlgDate"></p>
    <label>出勤 <input type="time" id="fStart" required></label>
    <label>退勤 <input type="time" id="fEnd"></label>
    <label>備考 <input type="text" id="fRemark" maxlength="255"></label>
    <p class="alert" id="dlgErr" role="alert" hidden></p>
    <div class="dlg-btns">
      <button type="button" class="btn danger" id="btnDelete">削除</button>
      <span class="spacer"></span>
      <button type="button" class="btn" id="btnCancel">キャンセル</button>
      <button type="submit" class="btn primary" id="btnSave">保存</button>
    </div>
  </form>
</dialog>
<?php page_end('list.js'); ?>
