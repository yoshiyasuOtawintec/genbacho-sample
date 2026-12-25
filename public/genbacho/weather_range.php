<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/weather_lib.php';

/**
 * 今日から2週間分の天気予報API（カレンダーのアイコン表示用・ログイン済みのみ）
 *   GET weather_range.php?lat=35.68&lon=139.69
 *   → { ok, days: { "2026-10-22": { icon, label, tmax, tmin }, ... } }
 */
require_login();

$lat = $_GET['lat'] ?? '';
$lon = $_GET['lon'] ?? '';
if (!is_numeric($lat) || !is_numeric($lon)
    || (float) $lat < -90 || (float) $lat > 90 || (float) $lon < -180 || (float) $lon > 180) {
    fail('位置情報が正しくありません。');
}

$from = date('Y-m-d');
$to   = date('Y-m-d', strtotime('+13 days'));   // 今日を含めて14日間
$w = weather_fetch_range((float) $lat, (float) $lon, $from, $to);
if ($w === null) {
    fail('天気予報を取得できませんでした。');
}

$days = [];
foreach ($w as $date => $v) {
    $name = weather_master_name($v['code']);
    $days[$date] = [
        'icon'  => weather_icon($v['code']),
        'label' => $name !== '' ? $name : '不明',
        'tmax'  => $v['tmax'],
        'tmin'  => $v['tmin'],
    ];
}
json_out(['ok' => true, 'days' => $days]);
