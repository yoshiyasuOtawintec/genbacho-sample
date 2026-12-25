<?php
declare(strict_types=1);
// テスト用：LINEの認証画面の代わり（LINEには接続しない）
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/line_lib.php';

start_session();
send_headers();
require_line('demo');

$flow = line_session('line_flow');
if ($flow === null) {
    line_redirect('login.php');
}
$back = $flow['mode'] === 'link' ? 'line_account.php' : 'login.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && line_csrf_ok()) {
    $id = (string) ($_POST['account'] ?? '');
    if (isset(LINE_TEST_ACCOUNTS[$id])) {
        line_finish($id, LINE_TEST_ACCOUNTS[$id]);
    }
}

$state = [];
foreach (array_keys(LINE_TEST_ACCOUNTS) as $id) {
    $row = line_find($id);
    $state[$id] = !$row ? '未登録' : ($row['user_id'] === null ? '仮登録（承認待ち）' : '紐付け済み');
}

line_page_start('LINE認証（テスト）');
?>
  <p class="testbar"><strong>テスト用の画面です。</strong><br>本番ではLINEの画面が開きます。</p>
  <h2>テストに使うLINEを選ぶ</h2>
  <form method="post" action="line_demo.php">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <?php foreach (LINE_TEST_ACCOUNTS as $id => $name): ?>
      <button type="submit" class="choice acct" name="account" value="<?= h($id) ?>">
        <i class="ava" style="font-style:normal" aria-hidden="true"><?= h(line_initial($name)) ?></i>
        <span><b><?= h($name) ?></b><?= h($state[$id]) ?></span>
      </button>
    <?php endforeach; ?>
  </form>
  <p class="backlink"><a href="<?= h($back) ?>">やめて戻る</a></p>
<?php line_page_end(); ?>
