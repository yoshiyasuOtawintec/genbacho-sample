<?php
declare(strict_types=1);

// genbacho フォルダ本体（このファイルは genbacho/inc/ にある）
define('APP_DIR', dirname(__DIR__));

// DB接続情報など（genbacho/inc/config.php）
require __DIR__ . '/config.php';

date_default_timezone_set('Asia/Tokyo');
mb_internal_encoding('UTF-8');
ini_set('display_errors', '0');

// Cookieの有効パス（設置フォルダに合わせて自動。/genbacho/ でも /demo/genbacho/ でも動く）
define('COOKIE_PATH', rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/genbacho/index.php')), '/') . '/');

// 製品名（画面タイトルなど）
const APP_NAME = 'げんば帳';
// 無操作30分で自動ログアウト
const SESSION_LIFETIME = 1800;
// ログインしたままにする(30日間)
const SESSION_KEEP_LIFETIME = 86400 * 30;
const WEEKDAYS = ['日', '月', '火', '水', '木', '金', '土'];

/* ---------- エラー処理 ---------- */
set_exception_handler(function (Throwable $e) {
    error_log('[nippo] ' . $e->getMessage());
    http_response_code(500);
    if (is_ajax()) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'サーバーエラーが発生しました'], JSON_UNESCAPED_UNICODE);
    } else {
        echo 'サーバーエラーが発生しました。';
    }
    exit;
});

function is_ajax(): bool
{
    return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
}

/* ---------- DB ---------- */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
    }
    return $pdo;
}

/* ---------- セッション ---------- */
function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    // さくらの共有セッション領域だと30分保持されないことがあるため、genbacho/data/sessions を使う（.htaccessで外部アクセス禁止）
    $dir = APP_DIR . '/data/sessions';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    if (is_dir($dir) && is_writable($dir)) {
        session_save_path($dir);
    }
    // 「ログインしたままにする」を選んだ人は保持クッキー(NIPPO_KEEP)があり、有効期間が30日になる
    $keep = ($_COOKIE['NIPPO_KEEP'] ?? '') === '1';
    $life = $keep ? SESSION_KEEP_LIFETIME : SESSION_LIFETIME;
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

    // 保存先は全員共通なので、常に長い方に合わせる（短くすると、保持を選んだ人のセッションまで消える）。30分の期限は下の last_active で判定
    ini_set('session.gc_maxlifetime', (string) SESSION_KEEP_LIFETIME);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('NIPPOSESSID');
    session_set_cookie_params([
        'lifetime' => $keep ? $life : 0,   // 保持：30日 ／ 通常：ブラウザを閉じると消える
        'path'     => COOKIE_PATH,
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    if (isset($_SESSION['last_active']) && time() - $_SESSION['last_active'] > $life) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_active'] = time();

    // 保持のときは、使うたびにクッキーの期限を延ばす（これがないと30日後に固定で切れる）
    if ($keep) {
        setcookie(session_name(), session_id(), [
            'expires'  => time() + $life,
            'path'     => COOKIE_PATH,
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}

function send_headers(): void
{
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function check_csrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? '');
    if (!is_string($sent) || !hash_equals($_SESSION['csrf'] ?? '', $sent)) {
        fail('不正なリクエストです。画面を再読み込みしてください。', 403);
    }
}

/* ---------- 認証 ---------- */
function current_user(): ?array
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    static $user = false;
    if ($user === false) {
        $st = db()->prepare('SELECT id, name, auth_flg, department_id FROM users WHERE id = ?');
        $st->execute([$_SESSION['uid']]);
        $user = $st->fetch() ?: null;
    }
    return $user;
}

/** ログイン状態にする（ID・パスワード／LINE 共通） */
function login_user(int $uid, bool $keep): void
{
    // 「ログインしたままにする」：保持クッキーを出す／消す
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    if ($keep) {
        setcookie('NIPPO_KEEP', '1', [
            'expires' => time() + SESSION_KEEP_LIFETIME, 'path' => COOKIE_PATH,
            'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax',
        ]);
        $_COOKIE['NIPPO_KEEP'] = '1';
    } else {
        setcookie('NIPPO_KEEP', '', ['expires' => time() - 3600, 'path' => COOKIE_PATH]);
        unset($_COOKIE['NIPPO_KEEP']);
    }
    session_regenerate_id(true);          // セッション固定攻撃対策
    $_SESSION = ['uid' => $uid, 'last_active' => time()];
}

/** LINEログインを使うか（inc/config.php の LINE_LOGIN_MODE） */
function line_enabled(): bool
{
    return LINE_LOGIN_MODE === 'demo'
        || (LINE_LOGIN_MODE === 'live' && LINE_CHANNEL_ID !== '' && LINE_CHANNEL_SECRET !== '');
}

/** ログイン必須。未ログインならログイン画面へ（Ajaxなら401） */
function require_login(): array
{
    start_session();
    send_headers();
    $u = current_user();
    if ($u === null) {
        if (is_ajax()) {
            fail('ログインの有効期限が切れました。再度ログインしてください。', 401);
        }
        header('Location: login.php');
        exit;
    }
    return $u;
}

/* ---------- 権限 ----------
   users.auth_flg : 1 = 管理者（全権限） / 2 = 予定確認のみ / 3 = 予定作成のみ
   ・管理者         … すべての画面・操作
   ・予定確認のみ … スケジュールを閲覧のみ（全員の予定）。日報・勤怠は自分の分
   ・予定作成のみ … 自分が担当者の予定だけ参照・作成・編集・削除。日報・勤怠は自分の分
   ※ 画面を隠すだけでなく、サーバー側（各PHP）で必ず判定する */
const AUTH_ADMIN    = 1;
const AUTH_VIEW   = 2;
const AUTH_CREATE = 3;
const AUTH_LABELS = [AUTH_ADMIN => '管理者（全権限）', AUTH_VIEW => '予定確認のみ', AUTH_CREATE => '予定作成のみ'];

/** 権限の種別（想定外の値は、いちばん権限の弱い「予定確認のみ」として扱う） */
function auth_role(array $u): int
{
    $a = (int) ($u['auth_flg'] ?? 0);
    return isset(AUTH_LABELS[$a]) ? $a : AUTH_VIEW;
}

function is_admin(array $u): bool
{
    return auth_role($u) === AUTH_ADMIN;
}

function can_create_schedule(array $u): bool
{
    return in_array(auth_role($u), [AUTH_ADMIN, AUTH_CREATE], true);
}

/** 予定の担当者に自分が入っているか */
function is_schedule_member(array $u, int $scheduleId): bool
{
    $st = db()->prepare('SELECT 1 FROM schedule_users WHERE schedule_id = ? AND user_id = ?');
    $st->execute([$scheduleId, (int) $u['id']]);
    return (bool) $st->fetchColumn();
}

/** その予定を編集・削除・移動できるか（管理者=全部 / 予定作成のみ=自分が担当の予定 / 確認のみ=不可） */
function can_edit_schedule(array $u, int $scheduleId): bool
{
    $r = auth_role($u);
    if ($r === AUTH_ADMIN) {
        return true;
    }
    return $r === AUTH_CREATE && $scheduleId > 0 && is_schedule_member($u, $scheduleId);
}

/** その予定を見られるか（予定作成のみ=担当者に、自分または自分と同じ所属の人がいる予定） */
function can_view_schedule(array $u, int $scheduleId): bool
{
    if (auth_role($u) !== AUTH_CREATE) {
        return true;
    }
    $dept = $u['department_id'] ?? null;
    $st = db()->prepare(
        'SELECT 1 FROM schedule_users su JOIN users uu ON uu.id = su.user_id
          WHERE su.schedule_id = ? AND (su.user_id = ? OR (? IS NOT NULL AND uu.department_id = ?)) LIMIT 1'
    );
    $st->execute([$scheduleId, (int) $u['id'], $dept, $dept]);
    return (bool) $st->fetchColumn();
}

/** 予定一覧の絞り込み用：予定作成のみの人はその人の情報、それ以外は null（全員分を表示） */
function schedule_scope(array $u): ?array
{
    return auth_role($u) === AUTH_CREATE ? $u : null;
}

/** 権限がないときの応答（Ajaxは403のJSON、画面は403のメッセージ） */
function deny(string $message = 'この操作を行う権限がありません。'): void
{
    http_response_code(403);
    if (is_ajax()) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => $message], JSON_UNESCAPED_UNICODE);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<p style="font-family:sans-serif;padding:2rem">' . h($message) . '<br><br><a href="index.php">スケジュールに戻る</a></p>';
    }
    exit;
}

/** 管理者専用の画面・APIの入口（require_login の代わりに使う） */
function require_admin(): array
{
    $u = require_login();
    if (!is_admin($u)) {
        deny();
    }
    return $u;
}

/* ---------- 入出力 ---------- */
function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function json_out(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $message, int $status = 400): void
{
    json_out(['ok' => false, 'message' => $message], $status);
}

/** Ajax(POST/JSON)の入口。メソッド・CSRFを検証して入力を返す */
function ajax_input(): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        fail('不正なリクエストです。', 405);
    }
    check_csrf();
    $in = json_decode(file_get_contents('php://input') ?: '', true);
    return is_array($in) ? $in : [];
}

/* ---------- 日付・勤怠 ---------- */
function valid_ym(?string $ym): bool
{
    return is_string($ym)
        && preg_match('/^(\d{4})-(\d{2})$/', $ym, $m) === 1
        && checkdate((int) $m[2], 1, (int) $m[1]);
}

function valid_date(?string $d): bool
{
    return is_string($d)
        && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1
        && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

function valid_time(?string $t): bool
{
    return is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) === 1;
}

function hm(?string $t): string
{
    return $t === null || $t === '' ? '' : substr($t, 0, 5);
}

function work_minutes(?string $start, ?string $end): ?int
{
    if (!$start || !$end) {
        return null;
    }
    $m = (int) ((strtotime($end) - strtotime($start)) / 60);
    return $m >= 0 ? $m : null;
}

function fmt_minutes(?int $m): string
{
    return $m === null ? '' : sprintf('%d:%02d', intdiv($m, 60), $m % 60);
}

/** 指定月の全日分の行（記録がない日は record=null） */
function month_rows(int $userId, string $ym): array
{
    $first = new DateTimeImmutable($ym . '-01');
    $days  = (int) $first->format('t');
    $st = db()->prepare(
        'SELECT `date`, work_time_start, work_time_end, remark
           FROM nippos WHERE user_id = ? AND `date` BETWEEN ? AND ?'
    );
    $st->execute([$userId, $ym . '-01', $ym . '-' . sprintf('%02d', $days)]);
    $map = [];
    foreach ($st->fetchAll() as $r) {
        $map[$r['date']] = $r;
    }
    $rows = [];
    for ($d = 1; $d <= $days; $d++) {
        $date = sprintf('%s-%02d', $ym, $d);
        $rows[] = [
            'date'   => $date,
            'day'    => $d,
            'wday'   => (int) (new DateTimeImmutable($date))->format('w'),
            'record' => $map[$date] ?? null,
        ];
    }
    return $rows;
}

/** 閲覧対象ユーザーIDを決定（一般は自分のみ、管理者は選択可） */
function target_user(array $u, $requested): array
{
    if ($requested !== null && $requested !== '') {
        foreach (attendance_viewable_users($u) as $row) {   // 見てよい人の中にいる場合だけ
            if ((int) $row['id'] === (int) $requested) {
                return $row;
            }
        }
    }
    return ['id' => (int) $u['id'], 'name' => $u['name']];
}

/**
 * 日報・勤怠を閲覧できるユーザー：管理者=全員 ／ それ以外=自分＋自分と同じ所属の人
 * （所属が未設定の人は自分だけ）。閲覧のみで、修正できるのは 管理者 か本人だけ。
 */
function attendance_viewable_users(array $u): array
{
    if (is_admin($u)) {
        return db()->query('SELECT id, name FROM users ORDER BY id')->fetchAll();
    }
    $dept = $u['department_id'] ?? null;
    $st = db()->prepare('SELECT id, name FROM users WHERE id = ? OR (? IS NOT NULL AND department_id = ?) ORDER BY id');
    $st->execute([(int) $u['id'], $dept, $dept]);
    return $st->fetchAll();
}

/* ---------- 業務データ共通 ---------- */
const TASK_STATUSES = [
    '0' => '未着手',
    '1' => '対応中',
    '2' => '返答待ち',
    '3' => '完了',
];
const SCHEDULE_STATUSES = [
    '0' => '予定',
    '1' => '作業中',
    '2' => '完了',
];
const PRIORITIES        = [1 => '高', 2 => '中', 3 => '低'];

/** 監査カラム用：ログイン中ユーザーID */
function me_id(): ?int
{
    $u = current_user();
    return $u ? (int) $u['id'] : null;
}

/** 重複を除いた正の整数配列にする（チェックボックス群の入力用） */
function int_list($v): array
{
    if (!is_array($v)) {
        return [];
    }
    return array_values(array_unique(array_filter(array_map('intval', $v), fn($x) => $x > 0)));
}

/** 文字列の長さチェック付き取得 */
function str_in(array $in, string $key, int $max, string $label, bool $required = false): string
{
    $v = trim((string) ($in[$key] ?? ''));
    if ($required && $v === '') {
        fail($label . 'を入力してください。');
    }
    if (mb_strlen($v) > $max) {
        fail($label . 'は' . $max . '文字以内で入力してください。');
    }
    return $v;
}

function date_or_null($v, string $label): ?string
{
    $v = trim((string) $v);
    if ($v === '') {
        return null;
    }
    if (!valid_date($v)) {
        fail($label . 'が正しくありません。');
    }
    return $v;
}

function time_or_null($v, string $label): ?string
{
    $v = trim((string) $v);
    if ($v === '') {
        return null;
    }
    if (!valid_time($v)) {
        fail($label . 'が正しくありません。');
    }
    return $v . ':00';
}

function money_or_null($v, string $label): ?int
{
    if ($v === null || $v === '') {
        return null;
    }
    if (!is_numeric($v) || (float) $v < 0 || (float) $v > 99999999) {
        fail($label . 'が正しくありません。');
    }
    return (int) $v;
}

/** マスタ一覧（画面の選択肢用） */
function master_customers(bool $withBank = false): array
{
    // 銀行口座は仕入請求（管理者専用）でだけ必要。スケジュール画面などには渡さない
    $cols = 'id, name, zip_code, address_1, address_2, tel, mail' . ($withBank ? ', bank_name, bank_branch, bank_account_type, bank_account_no' : '');
    return db()->query("SELECT $cols FROM customers ORDER BY name, id")->fetchAll();
}

function master_work_types(): array
{
    return db()->query('SELECT id, name, color_code, unit_price FROM work_types ORDER BY sort_order, id')->fetchAll();
}

function master_payment_methods(): array
{
    return db()->query('SELECT id, name FROM payment_methods ORDER BY sort_order, id')->fetchAll();
}

function master_weathers(): array
{
    return db()->query('SELECT id, name FROM weathers ORDER BY sort_order, id')->fetchAll();
}

function master_users(): array
{
    return db()->query('SELECT id, name FROM users ORDER BY id')->fetchAll();
}

/** 所属マスタ（ユーザーマスタのプルダウン用） */
function master_departments(): array
{
    return db()->query('SELECT id, name FROM departments ORDER BY sort_order, id')->fetchAll();
}

/**
 * スケジュールの作業者の選択肢：予定管理フラグがオンのユーザーだけ。
 * ただし、すでに担当に入っている人（$keepIds）と、予定作成のみの本人は、外れてしまわないよう残す。
 */
function master_schedule_users(array $keepIds = [], ?int $selfId = null): array
{
    $keep = array_values(array_unique(array_map('intval', array_merge($keepIds, $selfId ? [$selfId] : []))));
    $or = $keep ? ' OR id IN (' . implode(',', $keep) . ')' : '';   // 整数のみ
    return db()->query("SELECT id, name FROM users WHERE schedule_flg = 1$or ORDER BY id")->fetchAll();
}

/** <script type="application/json"> に安全に埋め込む */
function json_embed($data): string
{
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

/** 顧客情報を1件追加してIDを返す */
function customer_insert(array $c): int
{
    db()->prepare(
        'INSERT INTO customers (name, zip_code, address_1, address_2, tel, mail,
                                bank_name, bank_branch, bank_account_type, bank_account_no, create_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$c['name'], $c['zip_code'], $c['address_1'], $c['address_2'], $c['tel'], $c['mail'],
                $c['bank_name'] ?? '', $c['bank_branch'] ?? '', $c['bank_account_type'] ?? '', $c['bank_account_no'] ?? '', me_id(), me_id()]);
    return (int) db()->lastInsertId();
}

/** 入力から顧客情報(name, zip_code, ...)を取り出す。prefix付きキーにも対応 */
function customer_fields(array $in, string $prefix = '', bool $nameRequired = true): array
{
    $g = fn(string $k, int $max, string $label, bool $req = false) => str_in($in, $prefix . $k, $max, $label, $req);
    $c = [
        'name'      => $g('name', 100, '顧客名', $nameRequired),
        'zip_code'  => $g('zip_code', 10, '郵便番号'),
        'address_1' => $g('address_1', 255, '住所1'),
        'address_2' => $g('address_2', 255, '住所2'),
        'tel'       => $g('tel', 20, '電話番号'),
        'mail'      => $g('mail', 255, 'メールアドレス'),
        'bank_name'         => $g('bank_name', 100, '銀行名'),
        'bank_branch'       => $g('bank_branch', 100, '銀行支店'),
        'bank_account_type' => $g('bank_account_type', 10, '口座種類'),
        'bank_account_no'   => $g('bank_account_no', 20, '口座番号'),
    ];
    if ($c['mail'] !== '' && !filter_var($c['mail'], FILTER_VALIDATE_EMAIL)) {
        fail('メールアドレスが正しくありません。');
    }
    return $c;
}

/* ---------- 画面共通 ---------- */
const NAV_ICONS = [
    'schedule' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
    'task'     => '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
    'nippo'    => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M16 13H8M16 17H8M10 9H8"/>',
    'report'   => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
    'master'   => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>',
];

function nav_icon(string $key): string
{
    return '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . NAV_ICONS[$key] . '</svg>';
}

/** 全画面共通：アイコン・スタイルシート */
function head_assets(): void
{
    ?>
<link rel="icon" href="img/favicon.ico" sizes="any">
<link rel="icon" href="img/icon-192.png" type="image/png" sizes="192x192">
<link rel="apple-touch-icon" href="img/apple-touch-icon.png">
<link rel="manifest" href="manifest.webmanifest">
<meta name="theme-color" content="#023773">
<meta name="apple-mobile-web-app-title" content="<?= h(APP_NAME) ?>">
<link rel="stylesheet" href="style.css?v=<?= (int) @filemtime(APP_DIR . '/style.css') ?>">
<?php
}

function page_start(string $title, array $u): void
{
    $self = basename($_SERVER['SCRIPT_NAME']);
    // [ファイル => ラベル] のメイン項目（active判定は pages に含まれるファイル）
    $menu = [
        ['icon' => 'schedule', 'label' => 'スケジュール', 'short' => 'スケジュール', 'href' => 'index.php', 'pages' => ['index.php']],
        ['icon' => 'task',     'label' => 'タスク',       'short' => 'タスク',       'href' => 'tasks.php', 'pages' => ['tasks.php']],
        ['icon' => 'nippo',    'label' => '日報',             'short' => '日報',         'href' => 'list.php', 'pages' => ['list.php', 'kintai.php', 'print.php']],
    ];
    $admin = is_admin($u);
    if (!$admin) {   // 管理者以外：タスク・帳票・マスタは出さない（サーバー側でも拒否している）
        $menu = array_values(array_filter($menu, fn($m) => $m['href'] !== 'tasks.php'));
    }
    $masters = [
        'customers.php'       => '顧客マスタ',
        'work_types.php'      => '作業内容マスタ',
        'payment_methods.php' => '入金方法マスタ',
        // 'weathers.php'        => '天気マスタ',
        'departments.php'     => '所属マスタ',
        'users.php'           => 'ユーザーマスタ',
    ];
    $masterOn = isset($masters[$self]);
    $reports = [
        'billing_check.php'      => '請求漏れチェック',
        'unpaid.php'             => '未入金管理',
        'nippo_report.php'       => '作業日報管理',
        'task_report.php'        => 'タスク一覧表',
        'worker_performance.php' => '作業者別実績',
        'invoice.php'            => '請求書・領収書発行',
        'invoices.php'           => '発行済み請求書',
        'pays.php'              => '仕入請求管理',
    ];
    $reportOn = isset($reports[$self]);
    ?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<meta name="csrf" content="<?= h(csrf_token()) ?>">
<title><?= h($title) ?> | <?= h(APP_NAME) ?></title>
<?php head_assets(); ?>
</head>
<body>
<header class="top">
  <div class="top-in">
    <a class="brand" href="index.php"><img src="img/logo.png" alt="げんば帳" width="125" height="44"></a>
    <div class="wx" id="hdrWx" aria-live="polite" hidden></div>
    <nav class="mainnav" aria-label="メインメニュー">
      <?php foreach ($menu as $m): ?>
        <a href="<?= h($m['href']) ?>"<?= in_array($self, $m['pages'], true) ? ' class="on" aria-current="page"' : '' ?>>
          <?= nav_icon($m['icon']) ?><span class="lbl-long"><?= h($m['label']) ?></span><span class="lbl-short"><?= h($m['short']) ?></span>
        </a>
      <?php endforeach; ?>
      <?php if ($admin): ?>
      <details class="dd<?= $reportOn ? ' on' : '' ?>">
        <summary><?= nav_icon('report') ?><span>帳票</span></summary>
        <div class="dd-menu">
          <?php foreach ($reports as $file => $label): ?>
            <a href="<?= $file ?>"<?= $file === $self ? ' class="on"' : '' ?>><?= h($label) ?></a>
          <?php endforeach; ?>
        </div>
      </details>
      <?php endif; ?>
      <?php if ($admin): ?>
      <details class="dd<?= $masterOn ? ' on' : '' ?>">
        <summary><?= nav_icon('master') ?><span>マスタ</span></summary>
        <div class="dd-menu">
          <?php foreach ($masters as $file => $label): ?>
            <a href="<?= $file ?>"<?= $file === $self ? ' class="on"' : '' ?>><?= h($label) ?></a>
          <?php endforeach; ?>
        </div>
      </details>
      <?php endif; ?>
    </nav>
    <div class="who">
      <?php if (line_enabled()): ?><a class="who-name" href="line_account.php" title="LINE連携の設定"><?= h($u['name']) ?></a><?php else: ?><span class="who-name"><?= h($u['name']) ?></span><?php endif; ?>
      <a href="logout.php" class="ibtn logout" title="ログアウト" aria-label="ログアウト">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/></svg>
      </a>
    </div>
  </div>
</header>
<main>
<?php
}

function page_end(string $script = ''): void
{
    $v = fn(string $f) => $f . '?v=' . (int) @filemtime(APP_DIR . '/' . $f);
    ?>
</main>
<script src="<?= h($v('app.js')) ?>"></script>
<?php if ($script !== ''): ?><script src="<?= h($v($script)) ?>"></script><?php endif; ?>
</body>
</html>
<?php
}
