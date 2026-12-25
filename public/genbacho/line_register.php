<?php
declare(strict_types=1);
// LINEでログインした人が、まだどのユーザーとも紐付いていないときの画面
//   step=（なし）どちらか選ぶ ／ new 仮登録 ／ link 登録済みIDと紐付け ／ done 仮登録の受付済み
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/line_lib.php';

start_session();
send_headers();
require_line();

if (current_user() !== null) {
    line_redirect('index.php');
}
$p = line_session('line_profile');
if ($p === null) {
    line_flash('時間が経ったため、もう一度「LINEでログイン」からお試しください。');
    line_redirect('login.php');
}
$row = line_find($p['id']);
if ($row && $row['user_id'] !== null) {   // 待っている間に承認された
    login_user((int) $row['user_id'], !empty($p['keep']));
    line_redirect('index.php');
}

$step  = (string) ($_GET['step'] ?? '');
$error = '';
$name = $tel = $memo = $user_id = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!line_csrf_ok()) {
        $error = '画面の有効期限が切れました。もう一度お試しください。';
    } elseif ($step === 'new' && !$row) {
        $name = trim((string) ($_POST['name'] ?? ''));
        $tel  = trim((string) ($_POST['tel'] ?? ''));
        $memo = trim((string) ($_POST['memo'] ?? ''));
        if ($name === '' || mb_strlen($name) > 50) {
            $error = 'お名前は1〜50文字で入力してください。';
        } elseif ($tel !== '' && !preg_match('/^[0-9+() -]{1,20}$/', $tel)) {
            $error = '電話番号は半角の数字とハイフンで入力してください。';
        } elseif (mb_strlen($memo) > 200) {
            $error = '管理者への連絡は200文字以内で入力してください。';
        } else {
            db()->prepare('INSERT IGNORE INTO line_accounts (line_user_id, line_name, req_name, req_tel, req_memo) VALUES (?, ?, ?, ?, ?)')
                ->execute([$p['id'], $p['name'], $name, $tel, $memo]);
            line_redirect('line_register.php?step=done');
        }
    } elseif ($step === 'link') {
        $user_id = trim((string) ($_POST['user_id'] ?? ''));
        $st = db()->prepare('SELECT id, password FROM users WHERE user_id = ?');
        $st->execute([$user_id]);
        $user = $st->fetch();
        if ($user && password_verify((string) ($_POST['password'] ?? ''), $user['password'])) {
            $error = line_link($p['id'], $p['name'], (int) $user['id']) ?? '';
            if ($error === '') {
                login_user((int) $user['id'], !empty($p['keep']));
                line_flash('LINEと紐付けました。次回から「LINEでログイン」が使えます。', true);
                line_redirect('line_account.php');
            }
        } else {
            usleep(600000); // 総当たり対策の簡易ウェイト
            $error = 'ログインIDまたはパスワードが違います。';
        }
    }
}

// 仮登録済みの人には、選択画面・仮登録の入力画面を出さない
if ($row && $step !== 'link') {
    $step = 'done';
}
if (!$row && $step === 'done') {
    $step = '';
}

$titles = ['new' => '仮登録', 'link' => '登録済みIDとの紐付け', 'done' => '仮登録の受付'];
line_page_start($titles[$step] ?? 'LINEではじめる');
?>
  <div class="line-who"><i class="ava" style="font-style:normal" aria-hidden="true"><?= h(line_initial($p['name'])) ?></i><div><small>LINEのアカウント</small><?= h($p['name']) ?> さん</div></div>
  <?php if ($error !== ''): ?><p class="alert" role="alert"><?= h($error) ?></p><?php endif; ?>

<?php if ($step === 'new'): ?>
  <h2>仮登録</h2>
  <p style="margin:0">管理者が確認すると、使えるようになります。</p>
  <form method="post" action="line_register.php?step=new">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <label>お名前（必須）<input type="text" name="name" value="<?= h($name) ?>" maxlength="50" required autocomplete="name"></label>
    <label>電話番号<input type="tel" name="tel" value="<?= h($tel) ?>" maxlength="20" inputmode="tel" autocomplete="tel"></label>
    <label>管理者への連絡<textarea name="memo" maxlength="200" rows="2" placeholder="例：12月から現場に入ります"><?= h($memo) ?></textarea></label>
    <button type="submit" class="btn primary wide">この内容で仮登録する</button>
  </form>
  <p class="backlink"><a href="line_register.php">戻る</a></p>

<?php elseif ($step === 'link'): ?>
  <h2>登録済みIDとの紐付け</h2>
  <p style="margin:0">いつものIDとパスワードを1回だけ入力してください。次回からはLINEだけでログインできます。</p>
  <form method="post" action="line_register.php?step=link">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <label>ログインID<input type="text" name="user_id" value="<?= h($user_id) ?>" required autocomplete="username"></label>
    <label>パスワード<input type="password" name="password" required autocomplete="current-password"></label>
    <button type="submit" class="btn primary wide">LINEと紐付けてログイン</button>
  </form>
  <p class="backlink"><a href="line_register.php">戻る</a></p>

<?php elseif ($step === 'done'): ?>
  <h2>仮登録を受け付けました</h2>
  <p style="margin:0"><?= h($row['req_name']) ?> さんの登録を、管理者が確認しています。</p>
  <ul class="done-list">
    <li>承認されたら「LINEでログイン」を押すだけで使えます。</li>
    <li>お急ぎのときは、管理者に直接ご連絡ください。</li>
  </ul>
  <a class="btn primary wide" href="line_register.php?step=done">承認されたか確認する</a>
  <a class="btn wide" href="login.php">ログイン画面へ戻る</a>
  <p class="backlink"><a href="line_register.php?step=link">すでにログインIDを持っている方</a></p>

<?php else: ?>
  <h2>まだ登録されていないLINEです</h2>
  <p style="margin:0">あてはまる方を選んでください。</p>
  <a class="choice" href="line_register.php?step=new"><b>はじめて使う</b><span>名前を入れて仮登録します</span></a>
  <a class="choice" href="line_register.php?step=link"><b>ログインIDを持っている</b><span>今のIDとLINEを紐付けます</span></a>
  <p class="backlink"><a href="login.php">ログイン画面へ戻る</a></p>
<?php endif; ?>
<?php line_page_end(); ?>
