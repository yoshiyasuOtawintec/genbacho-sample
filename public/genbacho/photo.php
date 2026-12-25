<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/schedule_lib.php';

$u   = require_login();
$pdo = db();

/* ---------- 表示（GET）：ログイン済みの人だけ。ファイルは data/ 配下で直接は見えない ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $id = (int) ($_GET['id'] ?? 0);
    $n  = (int) ($_GET['n'] ?? 0);
    if (!can_view_schedule($u, $id)) {   // 予定作成のみは、自分が担当の予定の写真だけ
        http_response_code(404);
        exit;
    }
    if ($n < 1 || $n > 5) {
        http_response_code(404);
        exit;
    }
    $st = $pdo->prepare("SELECT pic_$n FROM schedules WHERE id = ?");
    $st->execute([$id]);
    $f = (string) $st->fetchColumn();
    $path = photo_dir() . '/' . $f;
    if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $f) || !is_file($path)) {
        http_response_code(404);
        exit;
    }
    $types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    header('Content-Type: ' . $types[pathinfo($f, PATHINFO_EXTENSION)]);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, max-age=86400');
    readfile($path);
    exit;
}

/* ---------- 登録・削除（POST / multipart） ---------- */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('不正なリクエストです。', 405);
}
check_csrf();
$action = (string) ($_POST['action'] ?? '');
$id = (int) ($_POST['id'] ?? 0);
if (!can_edit_schedule($u, $id)) {
    deny('この予定の写真を変更する権限がありません。');
}
$n  = (int) ($_POST['n'] ?? 0);
if ($n < 1 || $n > 5) {
    fail('写真の位置が正しくありません。');
}
$st = $pdo->prepare("SELECT pic_$n FROM schedules WHERE id = ?");
$st->execute([$id]);
$row = $st->fetch(PDO::FETCH_NUM);
if (!$row) {
    fail('スケジュールが見つかりません。');
}
$old = (string) $row[0];

if ($action === 'delete') {
    $pdo->prepare("UPDATE schedules SET pic_$n = NULL, updated_by = ? WHERE id = ?")->execute([$u['id'], $id]);
    photo_unlink($old);
    json_out(['ok' => true, 'message' => '写真を削除しました。']);
}

if ($action === 'upload') {
    $f = $_FILES['file'] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        fail('写真をアップロードできませんでした。サイズが大きすぎる可能性があります。');
    }
    if ($f['size'] > 8 * 1024 * 1024) {
        fail('写真は8MB以内にしてください。');
    }
    $info = @getimagesize($f['tmp_name']);
    $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$info['mime'] ?? ''] ?? null;
    if (!$ext) {
        fail('JPEG / PNG / WebP の画像を選択してください。');
    }
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], photo_dir() . '/' . $name)) {
        fail('写真を保存できませんでした。');
    }
    $pdo->prepare("UPDATE schedules SET pic_$n = ?, updated_by = ? WHERE id = ?")->execute([$name, $u['id'], $id]);
    photo_unlink($old);
    json_out(['ok' => true, 'message' => '写真を保存しました。']);
}

fail('不正なリクエストです。');
