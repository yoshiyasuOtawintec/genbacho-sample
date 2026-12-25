<?php
declare(strict_types=1);
// ログイン中の人が、自分のLINEを紐付ける・解除する画面
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/line_lib.php';

$u = require_login();
require_line();
$row = line_find_by_user((int) $u['id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!line_csrf_ok()) {
        line_flash('画面の有効期限が切れました。もう一度お試しください。');
    } elseif ($row && (int) $row['line_only'] === 1) {
        line_flash('パスワードが未設定のため、解除するとログインできなくなります。先に管理者へパスワードの設定を依頼してください。');
    } elseif ($row) {
        db()->prepare('DELETE FROM line_accounts WHERE id = ?')->execute([$row['id']]);
        line_flash('LINEとの紐付けを解除しました。次回からはIDとパスワードでログインしてください。', true);
    }
    line_redirect('line_account.php');
}

$flash = line_flash();
page_start('LINE連携', $u);
?>
<h1>LINE連携</h1>
<div class="card narrow">
  <?php if ($flash): ?><p class="<?= $flash['ok'] ? 'okmsg' : 'alert' ?>" role="status" style="margin-top:0"><?= h($flash['text']) ?></p><?php endif; ?>
  <?php if ($row): ?>
    <div class="line-who"><i class="ava" style="font-style:normal" aria-hidden="true"><?= h(line_initial($row['line_name'])) ?></i>
      <div><small>紐付け中のLINE（<?= h(substr((string) $row['linked_at'], 0, 10)) ?>から）</small><?= h($row['line_name']) ?></div></div>
    <?php if ((int) $row['line_only'] === 1): ?>
      <p class="hint" style="margin-top:.9rem">パスワードが未設定のため、解除はできません。解除したいときは、管理者にパスワードの設定を依頼してください。</p>
    <?php else: ?>
      <form method="post" action="line_account.php" onsubmit="return confirm('LINEとの紐付けを解除します。よろしいですか？')">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <button type="submit" class="btn danger" style="margin-top:1rem">紐付けを解除する</button>
      </form>
    <?php endif; ?>
  <?php else: ?>
    <p style="margin:.6rem 0 0">LINEと紐付けると、次回からIDとパスワードを入れずにログインできます。</p>
    <form method="post" action="line_login.php">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="mode" value="link">
      <button type="submit" class="btn line wide" style="margin-top:1rem;font-weight:700">LINEと紐付ける</button>
    </form>
  <?php endif; ?>
</div>
<p style="margin-top:1rem"><a href="index.php">スケジュールに戻る</a></p>
<?php page_end(); ?>
