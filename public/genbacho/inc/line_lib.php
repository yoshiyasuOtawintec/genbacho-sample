<?php
declare(strict_types=1);

/* LINEログイン（仮登録・紐付け）の共通処理
 *
 * 画面の流れ
 *   login.php →(LINEでログイン)→ line_login.php → [LINEの認証] → line_finish()
 *     ・紐付け済み         … そのままログイン
 *     ・初めてのLINE       … line_register.php（仮登録 または 登録済みIDとの紐付け）
 *     ・仮登録（承認待ち） … line_register.php?step=done
 *   管理者は users.php で仮登録を承認する。ログイン中の人は line_account.php で紐付け・解除ができる。
 *
 * [LINEの認証] の部分だけが、LINE_LOGIN_MODE で変わる。
 *   demo … line_demo.php でテスト用アカウントを選ぶ（LINEには接続しない）
 *   live … LINEの画面へ移動し、line_callback.php に戻る
 */

const LINE_TEST_ACCOUNTS = [
    'Utest0001' => 'テスト 一郎',
    'Utest0002' => 'テスト 花子',
    'Utest0003' => 'テスト 三郎',
];
// 接続先（LINE Login v2.1）
defined('LINE_AUTHORIZE_URL') || define('LINE_AUTHORIZE_URL', 'https://access.line.me/oauth2/v2.1/authorize');
defined('LINE_API_BASE') || define('LINE_API_BASE', 'https://api.line.me/oauth2/v2.1');

const LINE_FLOW_LIFETIME = 600;   // LINEの認証〜登録完了までの有効時間（10分）

/** 12_line_login.sql が実行済みか */
function line_ready(): bool
{
    static $ok = null;
    return $ok ??= (bool) db()->query("SHOW TABLES LIKE 'line_accounts'")->fetchColumn();
}

/** LINE関係の画面の入口。使わない設定ならログイン画面へ戻す（$mode を渡すと、そのモードのときだけ通す） */
function require_line(?string $mode = null): void
{
    if (!line_enabled() || ($mode !== null && LINE_LOGIN_MODE !== $mode)) {
        header('Location: login.php');
        exit;
    }
    if (!line_ready()) {
        http_response_code(503);
        exit('LINE連携用のテーブルがありません。db/init/12_line_login.sql を実行してください。');
    }
}

function line_redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

function line_csrf_ok(): bool
{
    $sent = $_POST['csrf'] ?? '';
    return is_string($sent) && $sent !== '' && hash_equals($_SESSION['csrf'] ?? '', $sent);
}

/** 次の画面で1回だけ出すメッセージ */
function line_flash(?string $text = null, bool $ok = false): ?array
{
    if ($text !== null) {
        $_SESSION['line_flash'] = ['text' => $text, 'ok' => $ok];
        return null;
    }
    $f = $_SESSION['line_flash'] ?? null;
    unset($_SESSION['line_flash']);
    return $f;
}

/** セッションに置いた認証の途中情報（line_flow / line_profile）。期限切れなら null */
function line_session(string $key): ?array
{
    $v = $_SESSION[$key] ?? null;
    if (!is_array($v) || time() - (int) ($v['at'] ?? 0) > LINE_FLOW_LIFETIME) {
        unset($_SESSION[$key]);
        return null;
    }
    return $v;
}

function line_find(string $lineUserId): ?array
{
    $st = db()->prepare('SELECT * FROM line_accounts WHERE line_user_id = ?');
    $st->execute([$lineUserId]);
    return $st->fetch() ?: null;
}

function line_find_by_user(int $uid): ?array
{
    $st = db()->prepare('SELECT * FROM line_accounts WHERE user_id = ?');
    $st->execute([$uid]);
    return $st->fetch() ?: null;
}

/** 既存ユーザーとLINEを紐付ける。できたら null、できなければ理由を返す */
function line_link(string $lineUserId, string $lineName, int $uid): ?string
{
    $row = line_find($lineUserId);
    if ($row && $row['user_id'] !== null) {
        return (int) $row['user_id'] === $uid ? null : 'このLINEは、すでに別のユーザーと紐付いています。';
    }
    if (line_find_by_user($uid)) {
        return 'このユーザーは、すでに別のLINEと紐付いています。先に解除してください。';
    }
    try {
        // 仮登録中のLINEなら、その行をそのまま紐付け済みにする
        db()->prepare(
            'INSERT INTO line_accounts (line_user_id, line_name, user_id, linked_at) VALUES (?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE line_name = VALUES(line_name),
               linked_at = IF(user_id IS NULL, NOW(), linked_at), user_id = COALESCE(user_id, VALUES(user_id))'
        )->execute([$lineUserId, $lineName, $uid]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) !== 1062) {
            throw $e;
        }
    }
    // ほぼ同時に別の操作で紐付いた場合に備えて、結果を確かめる
    $row = line_find($lineUserId);
    return $row && (int) $row['user_id'] === $uid ? null : '紐付けできませんでした。もう一度お試しください。';
}

/* ---------- LINEとの通信（live のときだけ使う） ---------- */

/** コールバックURL。認証とトークン取得の両方で、登録したものと完全に同じ文字列を送る必要がある */
function line_callback_url(): string
{
    if (LINE_CALLBACK_URL !== '') {
        return LINE_CALLBACK_URL;
    }
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    return ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . COOKIE_PATH . 'line_callback.php';
}

function line_random(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

/** LINEの認証画面のURL（$flow は state・nonce・verifier・redirect を持つ） */
function line_authorize_url(array $flow): string
{
    return LINE_AUTHORIZE_URL . '?' . http_build_query([
        'response_type'         => 'code',
        'client_id'             => LINE_CHANNEL_ID,
        'redirect_uri'          => $flow['redirect'],
        'state'                 => $flow['state'],
        'scope'                 => 'profile openid',
        'nonce'                 => $flow['nonce'],
        'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $flow['verifier'], true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
    ], '', '&', PHP_QUERY_RFC3986);
}

/** LINEのAPIへPOSTする。失敗したら null（理由はサーバーのエラーログに残す。トークン類は書かない） */
function line_api(string $path, array $params): ?array
{
    $ch = curl_init(LINE_API_BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($params),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $body   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $json   = is_string($body) ? json_decode($body, true) : null;
    if ($status !== 200 || !is_array($json)) {
        error_log(sprintf('[nippo] LINE %s failed: HTTP %d %s %s', $path, $status, curl_error($ch),
            is_array($json) ? substr((string) ($json['error_description'] ?? ''), 0, 200) : ''));
        return null;
    }
    return $json;
}

/** 認可コードから、LINEのユーザーIDと表示名を取り出す。確認できなければ null */
function line_fetch_profile(string $code, array $flow): ?array
{
    $token = line_api('/token', [
        'grant_type'    => 'authorization_code',
        'code'          => $code,
        'redirect_uri'  => $flow['redirect'],
        'client_id'     => LINE_CHANNEL_ID,
        'client_secret' => LINE_CHANNEL_SECRET,
        'code_verifier' => $flow['verifier'],
    ]);
    if ($token === null || !is_string($token['id_token'] ?? null)) {
        return null;
    }
    // 署名・発行元・期限・nonce の検証はLINEのAPIに任せ、宛先と nonce はこちらでも確かめる
    $id = line_api('/verify', [
        'id_token'  => $token['id_token'],
        'client_id' => LINE_CHANNEL_ID,
        'nonce'     => $flow['nonce'],
    ]);
    if ($id === null || (string) ($id['aud'] ?? '') !== LINE_CHANNEL_ID
        || !hash_equals($flow['nonce'], (string) ($id['nonce'] ?? ''))
        || !is_string($id['sub'] ?? null) || $id['sub'] === '' || strlen($id['sub']) > 64) {
        return null;
    }
    $name = trim((string) ($id['name'] ?? ''));
    return ['id' => $id['sub'], 'name' => $name === '' ? 'LINEユーザー' : mb_substr($name, 0, 100)];
}

/** 丸いアイコンに出す1文字 */
function line_initial(string $name): string
{
    return mb_substr(str_replace('テスト ', '', $name), 0, 1);
}

/** LINEの認証が終わったあとの共通処理（テスト用・本番用とも、ここに来る） */
function line_finish(string $lineUserId, string $lineName): void
{
    $flow = line_session('line_flow');
    unset($_SESSION['line_flow']);
    if ($flow === null) {
        line_redirect('login.php');
    }

    if ($flow['mode'] === 'link') {
        $u = require_login();
        $err = line_link($lineUserId, $lineName, (int) $u['id']);
        line_flash($err ?? 'LINEと紐付けました。次回から「LINEでログイン」が使えます。', $err === null);
        line_redirect('line_account.php');
    }

    $row = line_find($lineUserId);
    if ($row && $row['user_id'] !== null) {
        login_user((int) $row['user_id'], !empty($flow['keep']));
        line_redirect('index.php');
    }
    session_regenerate_id(true);
    $_SESSION['line_profile'] = ['id' => $lineUserId, 'name' => $lineName, 'keep' => !empty($flow['keep']), 'at' => time()];
    line_redirect($row ? 'line_register.php?step=done' : 'line_register.php');
}

/* ---------- 画面（ログイン前の画面の枠） ---------- */
function line_page_start(string $title): void
{
    ?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= h($title) ?> | <?= h(APP_NAME) ?></title>
<?php head_assets(); ?>
</head>
<body class="login-body">
<main class="login-card">
  <h1><img src="img/logo.png" alt="げんば帳" class="login-logo sm" width="903" height="318"></h1>
<?php
}

function line_page_end(): void
{
    echo "</main>\n</body>\n</html>\n";
}
