<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/task_lib.php';

$u  = require_admin();
$me = (int) $u['id'];
$pdo = db();

$filters = [
    'open'    => ['未完了',     "t.status <> '3'", []],
    'mine'    => ['自分のタスク', "t.status <> '3' AND t.id IN (SELECT task_id FROM task_users WHERE user_id = ?)", [$me]],
    'overdue' => ['期限切れ',   "t.status <> '3' AND t.task_limit_date IS NOT NULL AND t.task_limit_date < CURDATE()", []],
    'done'    => ['完了',       "t.status = '3'", []],
];
$f = $_GET['f'] ?? 'open';
if (!isset($filters[$f])) {
    $f = 'open';
}

$counts = [];
foreach ($filters as $k => [$label, $where, $params]) {
    $q = $pdo->prepare('SELECT COUNT(*) FROM tasks t WHERE ' . $where);
    $q->execute($params);
    $counts[$k] = (int) $q->fetchColumn();
}

$tasks = tasks_fetch($filters[$f][1], $filters[$f][2]);
// 担当者の選択肢：予定管理フラグが「対象」のユーザーだけ（すでに担当に入っている人は、外れないよう残す）
$keepIds = [];
foreach ($tasks as $t) {
    foreach ($t['users'] as $tu) {
        $keepIds[] = (int) $tu['id'];
    }
}

$boot = [
    'filter'    => $f,
    'today'     => date('Y-m-d'),
    'me'        => $me,
    'tasks'     => $tasks,
    'customers' => master_customers(),
    'work_types' => master_work_types(),
    'users'     => master_schedule_users($keepIds),
    'statuses'  => TASK_STATUSES,
    'priorities' => PRIORITIES,
];

page_start('タスク管理', $u);
?>
<div class="toolbar">
  <h1 class="page-title">タスク管理</h1>
  <span class="spacer"></span>
  <button type="button" class="btn primary add-desktop" id="btnAdd">タスクを追加</button>
</div>

<nav class="tabs" aria-label="タスクの絞り込み">
  <?php foreach ($filters as $k => [$label]): ?>
    <a href="tasks.php?f=<?= h($k) ?>"<?= $k === $f ? ' class="on" aria-current="page"' : '' ?>><?= h($label) ?><b><?= $counts[$k] ?></b></a>
  <?php endforeach; ?>
</nav>

<div id="taskList"></div>
<button type="button" class="fab" id="fabAdd" aria-label="タスクを追加">＋</button>

<!-- 登録・編集 -->
<dialog id="taskDlg" class="big" aria-labelledby="tdTitle" data-backdrop="off">
  <form id="taskForm" autocomplete="off">
    <h2 id="tdTitle">タスクの登録</h2>
    <label>タスク名 <input type="text" id="tName" maxlength="100" required></label>

    <label>顧客
      <select id="tCust"></select>
    </label>
    <div id="tNewCust" hidden>
      <label>顧客名 <input type="text" id="tcName" maxlength="100"></label>
      <label>電話番号 <input type="tel" id="tcTel" maxlength="20" inputmode="tel"></label>
      <div class="row2">
        <label>郵便番号 <input type="text" id="tcZip" maxlength="10" inputmode="numeric"></label>
        <label>メール <input type="email" id="tcMail" maxlength="255"></label>
      </div>
      <label>住所1 <input type="text" id="tcAddr1" maxlength="255"></label>
      <label>住所2（建物名など） <input type="text" id="tcAddr2" maxlength="255"></label>
      <p class="hint">新規のお客様は、スケジュールへ展開するときに顧客マスタへ登録されます。</p>
    </div>
    <p class="hint" id="tCustInfo" hidden></p>

    <!-- <div class="row2">
      <label>対応期限 <input type="date" id="tLimit"></label>
      <label>優先度 <select id="tPrio"></select></label>
    </div> -->
    <label>対応期限 <input type="date" id="tLimit" style="max-width: 200px;"></label>
    <label>優先度 <select id="tPrio"></select></label>
    <label>進捗状況 <select id="tStatus"></select></label>

    <label>担当者（複数選択可）</label>
    <div class="pick" id="tUsers"></div>

    <label>社外担当者名 <input type="text" id="tExt" maxlength="100"></label>
    <label>メモ <textarea id="tMemo" maxlength="5000"></textarea></label>

    <div id="tLinked" hidden></div>
    <p class="alert" id="tdErr" role="alert" hidden></p>
    <div class="dlg-btns sticky">
      <button type="button" class="btn danger" id="tDelete">削除</button>
      <span class="spacer"></span>
      <button type="button" class="btn" id="tCancel">キャンセル</button>
      <button type="submit" class="btn primary" id="tSave">保存</button>
    </div>
  </form>
</dialog>

<!-- スケジュールへ展開 -->
<dialog id="expDlg" class="big" aria-labelledby="exTitle" data-backdrop="off">
  <form id="expForm" autocomplete="off">
    <h2 id="exTitle">スケジュールに展開</h2>
    <p class="hint" id="exTask"></p>
    <label>作業日 <input type="date" id="xDate" required></label>
    <div class="row2">
      <label>開始時間 <input type="time" id="xStart"></label>
      <label>終了時間 <input type="time" id="xEnd"></label>
    </div>
    <label>作業場所 <input type="text" id="xPlace" maxlength="255" placeholder="空欄なら顧客の住所"></label>
    <label>作業内容（複数選択可）</label>
    <div class="pick" id="xWorks"></div>
    <label>担当者（複数選択可）</label>
    <div class="pick" id="xUsers"></div>
    <label>金額（円） <input type="number" id="xAmount" min="0" max="99999999" inputmode="numeric"></label>
    <p class="hint" id="xHint" hidden></p>
    <p class="alert" id="exErr" role="alert" hidden></p>
    <div class="dlg-btns sticky">
      <button type="button" class="btn" id="xCancel">戻る</button>
      <span class="spacer"></span>
      <button type="submit" class="btn primary" id="xSave">展開する</button>
    </div>
  </form>
</dialog>

<script type="application/json" id="boot"><?= json_embed($boot) ?></script>
<?php page_end('tasks.js'); ?>