<?php
// W1（2026-10-23）：婚禮基本資料的共用格式化（首頁、RSVP 表單、婚禮資料頁共用；資料只存在 weddings 表一份）。
// 日期格式與星期都由 wedding_date 產生；農曆由 PHP intl（ICU 農曆曆法）依婚禮日期自動換算，不另存。

// 婚禮名稱供瀏覽器標題與後台識別使用；回傳純文字，由輸出端跳脫。
function wedding_site_title(array $w): string {
    $title = trim((string)($w['title'] ?? ''));
    return $title !== '' ? $title : '婚禮邀請';
}

const WEDDING_MAPS_HOSTS = ['google.com', 'www.google.com', 'maps.google.com', 'maps.app.goo.gl', 'goo.gl'];

// 農曆：例「農曆十月廿八」「農曆閏六月初一」；日期空白或 intl 無法使用時回傳空字串
function wedding_lunar(?string $date): string {
    if (!$date || !class_exists('IntlCalendar')) return '';
    $ts = strtotime($date . ' 12:00:00 Asia/Taipei');
    if ($ts === false) return '';
    $cal = IntlCalendar::createInstance('Asia/Taipei', 'zh_TW@calendar=chinese');
    if (!$cal) return '';
    $cal->setTime($ts * 1000);
    $m = $cal->get(IntlCalendar::FIELD_MONTH) + 1;
    $d = $cal->get(IntlCalendar::FIELD_DAY_OF_MONTH);
    $leap = $cal->get(IntlCalendar::FIELD_IS_LEAP_MONTH) ? '閏' : '';
    $months = [1 => '正', '二', '三', '四', '五', '六', '七', '八', '九', '十', '十一', '十二'];
    $n = ['', '一', '二', '三', '四', '五', '六', '七', '八', '九', '十'];
    if ($d <= 10)      $day = '初' . $n[$d];
    elseif ($d < 20)   $day = '十' . $n[$d - 10];
    elseif ($d === 20) $day = '二十';
    elseif ($d < 30)   $day = '廿' . $n[$d - 20];
    else               $day = '三十';
    return '農曆' . $leap . ($months[$m] ?? '') . '月' . $day;
}

// 縣市前兩個字（宜蘭縣→宜蘭、新北市→新北）
function wedding_city_short(?string $county): string {
    $c = trim((string)$county);
    return $c === '' ? '' : mb_substr($c, 0, 2, 'UTF-8');
}

// 完整地址＝縣市＋鄉鎮市區＋其餘地址
function wedding_full_address(array $w): string {
    return trim(($w['venue_county'] ?? '') . ($w['venue_district'] ?? '') . ($w['venue_address'] ?? ''));
}

// 自訂導航連結檢查：只接受 https 且主機在允許清單（goo.gl 只限 /maps 開頭）；不連外驗證
function wedding_maps_url_ok(string $url): bool {
    if ($url === '' || strlen($url) > 500 || preg_match('/[\s<>"\']/', $url)) return false;
    $p = parse_url($url);
    if (!$p || strtolower($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass']) || isset($p['port'])) return false;
    $host = strtolower($p['host'] ?? '');
    if (!in_array($host, WEDDING_MAPS_HOSTS, true)) return false;
    $path = $p['path'] ?? '';
    if (in_array($host, ['google.com', 'www.google.com'], true) && !str_starts_with($path, '/maps')) return false;
    if ($host === 'goo.gl' && !str_starts_with($path, '/maps')) return false;
    return true;
}

// 首頁導航按鈕用的連結：有自訂就用自訂，否則依完整地址產生
function wedding_maps_url(array $w): string {
    $custom = trim((string)($w['maps_url'] ?? ''));
    if ($custom !== '' && wedding_maps_url_ok($custom)) return $custom;
    $addr = wedding_full_address($w);
    return $addr === '' ? '' : 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($addr) . '&travelmode=driving';
}
