<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/schedule_lib.php';

$u = require_login();
$me = (int)$u['id'];

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$copy_id = $id > 0 ? 0 : (isset($_GET['copy']) ? (int)$_GET['copy'] : 0);   // コピー元（新規登録として開く）
$src_id = $id > 0 ? $id : $copy_id;

// 権限：予定確認のみ=開けない／予定作成のみ=自分が担当の予定だけ（新規作成は可）／管理者=すべて
if (!can_create_schedule($u) || ($src_id > 0 && !can_edit_schedule($u, $src_id))) {
    header('Location: index.php');
    exit;
}
$preset_date = $_GET['date'] ?? '';
if (!valid_date($preset_date)) {
    $preset_date = date('Y-m-d');
}

// 編集対象のデータを取得（ID指定がある場合）
$editing_event = null;
if ($src_id > 0) {
    // 該当IDのスケジュールを取得
    $st = db()->prepare("SELECT * FROM schedules WHERE id = ?");
    $st->execute([$src_id]);
    $row =$st->fetch();
    if ($row) {$editing_event = [
            'id' => (int)$row['id'],
            'customer_id' => $row['customer_id'] !== null ? (int)$row['customer_id'] : null,
            'work_date' => $row['work_date'],
            'work_date_end' => $row['work_date_end'] ?: $row['work_date'],
            'recieve_date' => $row['recieve_date'],
            'start_time' => $row['start_time'] ? substr($row['start_time'], 0, 5) : '', 'end_time' =>$row['end_time'] ? substr($row['end_time'], 0, 5) : '', 'work_place' =>$row['work_place'], 'weather_id' => $row['weather_id'] !== null ? (int)$row['weather_id'] : null,
            'status' => $row['status'],
            'amount' => $row['amount'] !== null ? (int)$row['amount'] : null,
            'payment_method_id' => $row['payment_method_id'] ? (int)$row['payment_method_id'] : null,
            'payment_status' => (int)$row['payment_status'],
            'invoice_id' => $row['invoice_id'] !== null ? (int)$row['invoice_id'] : null,
            'memo' => $row['memo'],
            'works' => [],
            'users' => [],
            'pics' => [$row['pic_1'], $row['pic_2'],$row['pic_3'], $row['pic_4'],$row['pic_5']],
        ];
        // 作業内容
        $st_w = db()->prepare("SELECT work_id FROM schedule_works WHERE schedule_id = ?");
        $st_w->execute([$src_id]);
        foreach ($st_w->fetchAll() as$sw) {
            $editing_event['works'][] = ['id' => (int)$sw['work_id']];
        }
        // 担当者
        $st_u = db()->prepare("SELECT user_id FROM schedule_users WHERE schedule_id = ?");
        $st_u->execute([$src_id]);
        foreach ($st_u->fetchAll() as$su) {
            $editing_event['users'][] = ['id' => (int)$su['user_id']];
        }
    }
}

// コピー：コピー元の内容を「新規登録」の初期値にする（保存するまでDBには何も追加されない）
$copy_event = null;
if ($copy_id > 0 && $editing_event) {
    $span = (int) (new DateTimeImmutable($editing_event['work_date']))->diff(new DateTimeImmutable($editing_event['work_date_end']))->format('%r%a');
    $copy_event = $editing_event;
    $copy_event['id'] = 0;
    $copy_event['status'] = '0';                      // 進捗は初期状態（予定）
    $copy_event['payment_status'] = 0;                // 入金は未入金
    $copy_event['invoice_id'] = null;                 // 請求は未請求
    $copy_event['recieve_date'] = date('Y-m-d');      // 受付日は今日
    $copy_event['weather_id'] = null;                 // 天気は日付ごとに違うので、新しい日付の予報で自動設定
    $copy_event['pics'] = [];                         // 現場写真はコピーしない
    $copy_event['src_date'] = $editing_event['work_date'];
    $copy_event['span'] = max(0, $span);              // 期間予定の日数（開始日を選ぶと同じ長さで終了日が入る）
    $copy_event['work_date'] = '';                    // 日付は必ず選び直してもらう
    $copy_event['work_date_end'] = '';
    $preset_date = $editing_event['work_date'];
    $editing_event = null;
}

// 金額・支払方法・入金は 管理者 だけ。管理者以外にはデータも画面も渡さない
$showMoney = is_admin($u);
if (!$showMoney) {
    foreach (['amount', 'payment_method_id', 'payment_status'] as $k) {
        if ($editing_event) unset($editing_event[$k]);
        if ($copy_event) unset($copy_event[$k]);
    }
}

$boot = [
    'show_money'      => $showMoney,
    'id'              => $id,
    'preset_date'     => $preset_date,
    'me'              => $me,
    'event'           => $editing_event,
    'copy'            => $copy_event,
    'customers'       => master_customers(),
    'work_types'      => $showMoney ? master_work_types() : array_map(fn($w) => array_diff_key($w, ['unit_price' => 1]), master_work_types()),
    'payment_methods' => $showMoney ? master_payment_methods() : [],
    'weathers'        => master_weathers(),
    'users'           => master_schedule_users(
        array_merge(array_column($editing_event['users'] ?? [], 'id'), array_column($copy_event['users'] ?? [], 'id')),
        auth_role($u) === AUTH_CREATE ? $me : null   // 予定作成のみの本人は必ず選べる（自分を含める必要があるため）
    ),
    'statuses'        => SCHEDULE_STATUSES,
    'today'           => date('Y-m-d'),
];

page_start($id > 0 ? '予定の編集' : ($copy_event ? '予定のコピー' : '予定の登録'), $u);
?>
<div class="wrap" style="max-width: 700px; margin: 0 auto;">
  <div style="margin-bottom: 1rem; display: flex; align-items: center; justify-content: space-between; gap: .6rem;">
    <a href="index.php?ym=<?= h(substr($preset_date, 0, 7)) ?>&d=<?= h($preset_date) ?>" class="btn">‹ カレンダーに戻る</a>
    <?php if ($id > 0): ?>
      <a href="schedule_edit.php?copy=<?= $id ?>" class="btn" id="btnCopy">コピーして新規登録</a>
    <?php endif; ?>
  </div>

  <div class="card">
    <h1 id="pageTitle"><?= $id > 0 ? '予定の編集' : ($copy_event ? '予定のコピー' : '予定の登録') ?></h1>
    <?php if ($copy_event): ?>
      <p class="hint" style="margin:.4rem 0 0">コピー元：<?= h($copy_event['src_date']) ?> の予定。作業日を選んで保存すると、新しい予定として追加されます（進捗は「予定」、入金は「未入金」から始まります）。</p>
    <?php endif; ?>
    
    <?php if (!empty($editing_event['invoice_id'])): ?>
      <p class="notice line">請求書 <?= h(invoice_no($editing_event['invoice_id'])) ?> を発行済みです。顧客・日程・進捗・金額は変更できません。</p>
    <?php endif; ?>
    <form id="editForm" autocomplete="off" style="margin-top: 1rem;">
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

      <p class="sec" style="margin-bottom:0">日程</p>
      <div class="pick" role="radiogroup" aria-label="日程の種類">
        <label><input type="radio" name="dateMode" id="rdSingle" value="single" checked><span>単日</span></label>
        <label><input type="radio" name="dateMode" id="rdRange" value="range"><span>期間指定</span></label>
      </div>

      <label><span id="lblDate">作業日</span> <input type="date" id="fDate" style="max-width: 200px;" required></label>
      <div id="dateEndWrap" hidden>
        <label>終了日 <input type="date" id="fDateEnd" style="max-width: 200px;"></label>
        <p class="hint">複数日にわたる作業です。金額・入金は1件分のまま、期間内のすべての日に表示されます。</p>
      </div>
      
      <label>開始時間 <input type="time" id="fStart" style="max-width: 200px;"></label>
      <label>終了時間 <input type="time" id="fEnd" style="max-width: 200px;"></label>
      
      <label>作業場所 <input type="text" id="fPlace" maxlength="255" placeholder="顧客の住所が自動で入ります"></label>

      <label>天気予報 <select id="fWeather" style="max-width: 200px;"></select></label>
      <p class="hint" id="wxHint" hidden></p>

      <label>作業内容（複数選択可）</label>
      <div class="pick" id="fWorks"></div>

      <label>担当者（複数選択可）</label>
      <div class="pick" id="fUsers"></div>

      <label>進捗状況 <select id="fStatus"></select></label>

      <?php if ($showMoney): ?>
      <div id="moneySec">
      <p class="sec">金額・入金</p>
      <label>金額（円） <input type="number" id="fAmount" min="0" max="99999999" inputmode="numeric"></label>
      <p class="hint" id="amountHint" hidden></p>
      
      <div class="row2">
        <label>支払方法 <select id="fPay"></select></label>
        <label>入金状況
          <select id="fPaid"><option value="0">未入金</option><option value="1">入金済</option></select>
        </label>
      </div>
      </div>
      <?php endif; ?>

      <label>備考 <textarea id="fMemo" maxlength="5000"></textarea></label>

      <div id="photoSec" hidden>
        <p class="sec">現場写真（最大5枚）</p>
        <div class="photos" id="photos"></div>
        <input type="file" id="photoInput" accept="image/*" hidden>
      </div>

      <p class="alert" id="edErr" role="alert" hidden></p>
      
      <div style="margin-top: 2rem; display: flex; gap: 1rem;">
        <a href="index.php?ym=<?= h(substr($preset_date, 0, 7)) ?>&d=<?= h($preset_date) ?>" class="btn" style="text-align: center; flex: 1; text-decoration: none;">キャンセル</a>
        <button type="submit" class="btn primary" id="edSave" style="flex: 1;">保存する</button>
      </div>
    </form>
  </div>
</div>

<script type="application/json" id="boot"><?= json_embed($boot) ?></script>
<?php page_end('schedule_edit.js'); ?>