<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';

$u = require_login();

$st = db()->prepare('SELECT work_time_start, work_time_end FROM nippos WHERE user_id = ? AND `date` = ?');
$st->execute([$u['id'], date('Y-m-d')]);
$rec = $st->fetch() ?: null;

page_start('出退勤', $u);
$w = WEEKDAYS[(int) date('w')];
?>
<p class="back"><a href="list.php">‹ 日報へ戻る</a></p>
<section class="punch" data-server-now="<?= time() * 1000 ?>"
         data-start="<?= h($rec ? hm($rec['work_time_start']) : '') ?>"
         data-end="<?= h($rec ? hm($rec['work_time_end']) : '') ?>">
  <p class="today"><?= date('Y年n月j日') ?>（<?= $w ?>）</p>
  <p class="clock" id="clock" aria-live="off">--:--:--</p>

  <div class="punch-btns">
    <button type="button" class="btn punch in"  id="btnIn">出勤</button>
    <button type="button" class="btn punch out" id="btnOut">退勤</button>
  </div>

  <p class="msg" id="msg" role="status"></p>

  <dl class="today-status">
    <div><dt>出勤</dt><dd id="stStart">--:--</dd></div>
    <div><dt>退勤</dt><dd id="stEnd">--:--</dd></div>
  </dl>
</section>
<?php page_end('punch.js'); ?>
