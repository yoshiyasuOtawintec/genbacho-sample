<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/weather_lib.php';

/**
 * 天気予報API（ログイン済みのみ）
 *   GET weather_api.php?date=YYYY-MM-DD&lat=35.68&lon=139.69
 *   → { ok, date, code, icon, label, tmax, tmin, weather_id }
 *   weather_id は天気マスタ(weathers)の対応するID。マスタに該当が無ければ null。
 */
require_login();

$date = (string) ($_GET['date'] ?? '');
$lat  = $_GET['lat'] ?? '';
$lon  = $_GET['lon'] ?? '';
if (!valid_date($date) || !is_numeric($lat) || !is_numeric($lon)
    || (float) $lat < -90 || (float) $lat > 90 || (float) $lon < -180 || (float) $lon > 180) {
    fail('日付または位置情報が正しくありません。');
}

$w = weather_fetch((float) $lat, (float) $lon, $date);
if ($w === null) {
    fail('この日付の天気予報を取得できませんでした（予報は約16日先までです）。');
}

$code = weather_master_code($w['code']);
$name = weather_master_name($w['code']);
$id = null;
if ($name !== '') {
    $st = db()->prepare('SELECT id FROM weathers WHERE id = ? ORDER BY sort_order, id LIMIT 1');
    $st->execute([$code]);
    $found = $st->fetchColumn();
    $id = $found === false ? null : (int) $found;
}

json_out([
    'ok'         => true,
    'date'       => $date,
    'code'       => $w['code'],
    'icon'       => weather_icon($w['code']),
    'label'      => $name !== '' ? $name : '不明',
    'tmax'       => $w['tmax'],
    'tmin'       => $w['tmin'],
    'weather_id' => $id,
]);
