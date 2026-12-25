<?php
declare(strict_types=1);

/**
 * 天気予報の取得（Open-Meteo）。同じ地点・日付は30分キャッシュして外部APIへの問い合わせを減らす。
 * ※ Open-Meteo の無料枠は非商用向けです。商用で使う場合は利用条件をご確認ください。
 */

/** WMO天気コード → 天気マスタの名前（マスタに無い名前なら未設定扱い） */
function weather_master_name(int $code): string
{
    if ($code <= 1) return '晴れ';
    if ($code === 2) return '晴れ時々曇り';
    if ($code === 3 || $code === 45 || $code === 48) return '曇り';
    if (in_array($code, [51, 61, 80, 56, 66], true)) return '曇り時々雨';
    if (in_array($code, [53, 55, 63, 65, 81, 82, 57, 67], true)) return '雨';
    if (($code >= 71 && $code <= 77) || $code === 85 || $code === 86) return '雪';
    if ($code >= 95) return '雷雨';
    return '';
}
function weather_master_code(int $code): string
{
    if ($code <= 1) return '1';
    if ($code === 2) return '2';
    if ($code === 3 || $code === 45 || $code === 48) return '3';
    if (in_array($code, [51, 61, 80, 56, 66], true)) return '4';
    if (in_array($code, [53, 55, 63, 65, 81, 82, 57, 67], true)) return '5';
    if (($code >= 71 && $code <= 77) || $code === 85 || $code === 86) return '8';
    if ($code >= 95) return '7';
    return '';
}

function weather_icon(int $code): string
{
    if ($code === 0) return '☀️';
    if ($code === 1) return '🌤️';
    if ($code === 2) return '⛅';
    if ($code === 3) return '☁️';
    if ($code === 45 || $code === 48) return '🌫️';
    if (($code >= 51 && $code <= 67) || ($code >= 80 && $code <= 82)) return '☔️';
    if (($code >= 71 && $code <= 77) || $code === 85 || $code === 86) return '❄️';
    if ($code >= 95) return '⚡️';
    return '🌡️';
}

function weather_http_get(string $url): ?string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_USERAGENT => 'Nippo-Weather',
        ]);
        $r = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($r !== false && $status === 200) ? (string) $r : null;
    }
    $r = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 6, 'header' => "User-Agent: Nippo-Weather\r\n"]]));
    return $r === false ? null : $r;
}

/**
 * @return array{code:int,tmax:?float,tmin:?float}|null  取得できない（範囲外・通信失敗）ときは null
 */
function weather_fetch(float $lat, float $lon, string $date): ?array
{
    $lat = round($lat, 2);
    $lon = round($lon, 2);
    // キャッシュはログイン中のセッション内にだけ持つ（ファイルは作らない。30分で自動的に使われなくなり、ログアウトで消える）
    $key = "$lat,$lon,$date";
    $hit = $_SESSION['wx'][$key] ?? null;
    if (is_array($hit) && time() - $hit['t'] < 1800) {
        return $hit['v'];
    }
    $url = sprintf(
        'https://api.open-meteo.com/v1/forecast?latitude=%s&longitude=%s&daily=weather_code,temperature_2m_max,temperature_2m_min&start_date=%s&end_date=%s&timezone=Asia%%2FTokyo',
        $lat, $lon, $date, $date
    );
    $json = weather_http_get($url);
    $d = $json ? json_decode($json, true) : null;
    if (!isset($d['daily']['weather_code'][0])) {
        return null;
    }
    $r = [
        'code' => (int) $d['daily']['weather_code'][0],
        'tmax' => isset($d['daily']['temperature_2m_max'][0]) ? (float) $d['daily']['temperature_2m_max'][0] : null,
        'tmin' => isset($d['daily']['temperature_2m_min'][0]) ? (float) $d['daily']['temperature_2m_min'][0] : null,
    ];
    $_SESSION['wx'][$key] = ['t' => time(), 'v' => $r];
    if (count($_SESSION['wx']) > 10) {                       // 溜まりすぎないよう古いものから捨てる
        uasort($_SESSION['wx'], fn($x, $y) => $y['t'] <=> $x['t']);
        $_SESSION['wx'] = array_slice($_SESSION['wx'], 0, 10, true);
    }
    return $r;
}

/**
 * 日付範囲の予報を1回のAPI呼び出しでまとめて取得する（カレンダーの天気アイコン用）。
 * @return array<string,array{code:int,tmax:?float,tmin:?float}>|null  日付(Y-m-d) => 予報。取得できなければ null
 */
function weather_fetch_range(float $lat, float $lon, string $from, string $to): ?array
{
    $lat = round($lat, 2);
    $lon = round($lon, 2);
    $key = "range:$lat,$lon,$from,$to";
    $hit = $_SESSION['wx'][$key] ?? null;
    if (is_array($hit) && time() - $hit['t'] < 1800) {
        return $hit['v'];
    }
    $url = sprintf(
        'https://api.open-meteo.com/v1/forecast?latitude=%s&longitude=%s&daily=weather_code,temperature_2m_max,temperature_2m_min&start_date=%s&end_date=%s&timezone=Asia%%2FTokyo',
        $lat, $lon, $from, $to
    );
    $json = weather_http_get($url);
    $d = $json ? json_decode($json, true) : null;
    if (!isset($d['daily']['time'], $d['daily']['weather_code'])) {
        return null;
    }
    $out = [];
    foreach ($d['daily']['time'] as $i => $day) {
        if (!isset($d['daily']['weather_code'][$i])) {
            continue;
        }
        $out[(string) $day] = [
            'code' => (int) $d['daily']['weather_code'][$i],
            'tmax' => isset($d['daily']['temperature_2m_max'][$i]) ? (float) $d['daily']['temperature_2m_max'][$i] : null,
            'tmin' => isset($d['daily']['temperature_2m_min'][$i]) ? (float) $d['daily']['temperature_2m_min'][$i] : null,
        ];
    }
    $_SESSION['wx'][$key] = ['t' => time(), 'v' => $out];
    if (count($_SESSION['wx']) > 10) {
        uasort($_SESSION['wx'], fn($x, $y) => $y['t'] <=> $x['t']);
        $_SESSION['wx'] = array_slice($_SESSION['wx'], 0, 10, true);
    }
    return $out;
}
