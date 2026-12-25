<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/schedule_lib.php';
require __DIR__ . '/inc/line_lib.php';

$u  = require_login();
$ym = $_GET['ym'] ?? date('Y-m');
if (!valid_ym($ym)) {
    $ym = date('Y-m');
}
$first = new DateTimeImmutable($ym . '-01');
$last  = $first->modify('last day of this month');
$from  = $first->modify('-' . (int) $first->format('w') . ' days');
$to    = $last->modify('+' . (6 - (int) $last->format('w')) . ' days');
$prev  = $first->modify('-1 month')->format('Y-m');
$next  = $first->modify('+1 month')->format('Y-m');

$today = date('Y-m-d');
$sel   = $_GET['d'] ?? '';
if (!valid_date($sel) || substr($sel, 0, 7) !== $ym) {
    $sel = substr($today, 0, 7) === $ym ? $today : $ym . '-01';
}

$overdue = !is_admin($u) ? 0 : (int) db()->query(
    "SELECT COUNT(*) FROM tasks WHERE status <> '3' AND task_limit_date IS NOT NULL AND task_limit_date < CURDATE()"
)->fetchColumn();

$linePending = is_admin($u) && line_enabled() && line_ready()
    ? (int) db()->query('SELECT COUNT(*) FROM line_accounts WHERE user_id IS NULL')->fetchColumn() : 0;

$events = schedules_between($from->format('Y-m-d'), $to->format('Y-m-d'), schedule_scope($u));   // 予定作成のみは自分の担当分だけ
// 予定確認のみ：金額・支払方法・入金状況はデータ自体を渡さない（画面で隠すだけにしない）
$showMoney = is_admin($u);   // 管理者以外（予定確認のみ・予定作成のみ）には金額関係を一切渡さない
if (!$showMoney) {
    foreach ($events as &$ev) {
        unset($ev['amount'], $ev['payment_method_id'], $ev['payment_status']);
    }
    unset($ev);
}

$boot = [
    'ym'       => $ym,
    'from'     => $from->format('Y-m-d'),
    'to'       => $to->format('Y-m-d'),
    'today'    => $today,
    'selected' => $sel,
    'me'       => (int) $u['id'],
    'role'       => auth_role($u),                       // 1=管理者 2=予定確認のみ 3=予定作成のみ
    'can_create' => can_create_schedule($u),
    'show_money' => $showMoney,
    'events'   => $events,
    'customers'       => master_customers(),
    'work_types'      => $showMoney ? master_work_types() : array_map(fn($w) => array_diff_key($w, ['unit_price' => 1]), master_work_types()),
    'payment_methods' => $showMoney ? master_payment_methods() : [],
    'weathers'        => master_weathers(),
    'users'           => master_users(),
    'statuses'        => SCHEDULE_STATUSES,
];

page_start('スケジュール管理', $u);
?>
<?php if ($overdue > 0): ?>
  <a class="notice" href="tasks.php?f=overdue">期限を過ぎたタスクが <?= $overdue ?> 件あります ›</a>
<?php endif; ?>

<?php if ($linePending > 0): ?>
  <a class="notice line" href="users.php">LINEの仮登録が <?= $linePending ?> 件、承認待ちです ›</a>
<?php endif; ?>

<div class="cal-head">
  <div class="month-nav">
    <a class="btn" href="index.php?ym=<?= h($prev) ?>" aria-label="前月">‹</a>
    <strong class="ym"><?= (int) $first->format('Y') ?>年<?= (int) $first->format('n') ?>月</strong>
    <a class="btn" href="index.php?ym=<?= h($next) ?>" aria-label="翌月">›</a>
  </div>
  <a class="btn today" href="index.php">今日</a>
  <label class="cal-filter">
    <select id="memberFilter" aria-label="表示する担当者">
      <option value="all">全員の予定</option>
      <option value="me">自分の予定のみ</option>
    </select>
  </label>
  <button type="button" class="btn primary add-desktop" id="btnAdd">予定を追加</button>
</div>

<div class="cal" id="cal">
  <div class="cal-dow"><div class="sun">日</div><div>月</div><div>火</div><div>水</div><div>木</div><div>金</div><div class="sat">土</div></div>
  <div class="cal-grid" id="calGrid"></div>
</div>

<section class="day-panel" aria-live="polite">
  <h2><span id="dayTitle"></span><span class="spacer"></span></h2>
  <div id="dayList"></div>
</section>

<button type="button" class="fab" id="fabAdd" aria-label="予定を追加">＋</button>

<!-- 詳細 -->
<dialog id="detailDlg" class="big" aria-labelledby="dtTitle">
  <h2 id="dtTitle"></h2>
  <div id="dtBody"></div>
  <div class="dlg-btns sticky">
    <button type="button" class="btn danger" id="dtDelete">削除</button>
    <span class="spacer"></span>
    <button type="button" class="btn" id="dtClose">閉じる</button>
    <button type="button" class="btn primary" id="dtEdit">編集</button>
  </div>
</dialog>

<!-- 登録・編集 -->
<!-- <dialog id="editDlg" class="big" aria-labelledby="edTitle" data-backdrop="off">
  <form id="editForm" autocomplete="off">
    <h2 id="edTitle">予定の登録</h2>
    <input type="text" tabindex="-1" style="opacity:0; position:absolute; pointer-events:none;">
    <label>受付日 <input type="date" id="fRecv" style="max-width: 200px;"></label>
    <label>顧客
      <select id="fCust" required></select>
    </label>
    <div id="newCust" hidden>
      <label>顧客名 <input type="text" id="ncName" maxlength="100"></label>
      <label>電話番号 <input type="tel" id="ncTel" maxlength="20" inputmode="tel"></label>
      <div class="row2">
        <label>郵便番号 <input type="text" id="ncZip" maxlength="10" inputmode="numeric"></label>
        <label>メール <input type="email" id="ncMail" maxlength="255"></label>
      </div>
      <label>住所1 <input type="text" id="ncAddr1" maxlength="255"></label>
      <label>住所2（建物名など） <input type="text" id="ncAddr2" maxlength="255"></label>
      <p class="hint">新規のお客様は、保存と同時に顧客マスタへ登録されます。</p>
    </div>

    <label>作業日 <input type="date" id="fDate" style="max-width: 200px;" required></label>
    <label>開始時間 <input type="time" id="fStart" style="max-width: 200px;"></label>
    <label>終了時間 <input type="time" id="fEnd" style="max-width: 200px;"></label>
    <label>作業場所 <input type="text" id="fPlace" maxlength="255" placeholder="顧客の住所が自動で入ります"></label>

    <label>作業内容（複数選択可）</label>
    <div class="pick" id="fWorks"></div>

    <label>担当者（複数選択可）</label>
    <div class="pick" id="fUsers"></div>

    <label>進捗状況 <select id="fStatus"></select></label>

    <p class="sec">金額・入金</p>
    <label>金額（円） <input type="number" id="fAmount" min="0" max="99999999" inputmode="numeric"></label>
    <p class="hint" id="amountHint" hidden></p>
    <div class="row2">
      <label>支払方法 <select id="fPay"></select></label>
      <label>入金状況
        <select id="fPaid"><option value="0">未入金</option><option value="1">入金済</option></select>
      </label>
    </div>

    <label>備考 <textarea id="fMemo" maxlength="5000"></textarea></label>

    <div id="photoSec" hidden>
      <p class="sec">現場写真（最大5枚）</p>
      <div class="photos" id="photos"></div>
      <input type="file" id="photoInput" accept="image/*" hidden>
    </div>

    <p class="alert" id="edErr" role="alert" hidden></p>
    <div class="dlg-btns sticky">
      <button type="button" class="btn" id="edCancel">キャンセル</button>
      <span class="spacer"></span>
      <button type="submit" class="btn primary" id="edSave">保存</button>
    </div>
  </form>
</dialog> -->

<script type="application/json" id="boot"><?= json_embed($boot) ?></script>
<?php page_end('index.js'); ?>