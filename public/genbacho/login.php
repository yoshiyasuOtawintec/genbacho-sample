<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/line_lib.php';

start_session();
send_headers();

if (current_user() !== null) {
    header('Location: index.php');
    exit;
}

$error = '';
$user_id = '';
$flash = line_flash();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sent = $_POST['csrf'] ?? '';
    $user_id = trim((string) ($_POST['user_id'] ?? ''));
    $pass = (string) ($_POST['password'] ?? '');

    if (!is_string($sent) || !hash_equals($_SESSION['csrf'] ?? '', $sent)) {
        $error = '画面の有効期限が切れました。もう一度お試しください。';
    } else {
        $st = db()->prepare('SELECT id, password FROM users WHERE user_id = ?');
        $st->execute([$user_id]);
        $row = $st->fetch();

        if ($row && password_verify($pass, $row['password'])) {
            login_user((int) $row['id'], !empty($_POST['keep']));
            if (password_needs_rehash($row['password'], PASSWORD_DEFAULT)) {
                db()->prepare('UPDATE users SET password = ? WHERE id = ?')
                    ->execute([password_hash($pass, PASSWORD_DEFAULT), $row['id']]);
            }
            header('Location: index.php');
            exit;
        }
        usleep(600000); // 総当たり対策の簡易ウェイト
        $error = 'ログインIDまたはパスワードが違います。';
    }
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>ログイン | <?= h(APP_NAME) ?></title>
<?php head_assets(); ?>
</head>
<body class="login-body">
<form class="login-card" method="post" action="login.php" autocomplete="on">
    <h1><img src="img/logo.png" alt="げんば帳" class="login-logo" width="903" height="318"></h1>
    <p class="sub">現場の予定から入金まで これ1つで管理</p>
    <?php if ($flash): ?><p class="alert" role="alert"><?= h($flash['text']) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="alert" role="alert"><?= h($error) ?></p><?php endif; ?>
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <label>ログインID
    <input type="text" name="user_id" value="<?= h($user_id) ?>" required autocomplete="username">
    </label>
    <label>パスワード
    <input type="password" name="password" required autocomplete="current-password">
    </label>
    <label class="keep">
    <input type="checkbox" name="keep" value="1"> ログインしたままにする
    </label>
    <button type="submit" class="btn primary wide">ログイン</button>
    <?php if (line_enabled()): ?>
    <p class="or">または</p>
    <button type="submit" class="btn line wide" formaction="line_login.php" formnovalidate>LINEでログイン</button>
    <p class="hint" style="text-align:center;margin-top:.6rem">はじめての方の仮登録もこちらから</p>
    <?php endif; ?>
</form>
</body>
</html>
