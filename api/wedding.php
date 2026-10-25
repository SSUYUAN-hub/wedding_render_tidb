<?php
// W1（2026-10-23）：婚禮基本資料（只限最高權限）。只讀寫本婚禮的固定欄位，不接受其他欄位（owner_id、total_budget 等）。
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/wedding_info.php';
require_once __DIR__ . '/../includes/tw_districts.php';
requireLogin();
requireAdminApi();
$db  = getDB();
$wid = currentWeddingId();

const WEDDING_FIELDS = ['title', 'groom', 'bride', 'wedding_date', 'venue', 'venue_county', 'venue_district',
                        'venue_address', 'venue_phone', 'maps_url', 'driving_note', 'rsvp_enabled'];

function wedding_load(PDO $db, int $wid): array {
    $st = $db->prepare("SELECT " . implode(',', array_map(fn ($f) => "`$f`", WEDDING_FIELDS)) . " FROM weddings WHERE id=?");
    $st->execute([$wid]);
    $w = $st->fetch();
    if (!$w) jsonErr('找不到婚禮資料', 404);
    return $w;
}
function wedding_out(array $w): array {
    return $w + ['lunar' => wedding_lunar($w['wedding_date']), 'maps_effective' => wedding_maps_url($w),
                 'maps_auto' => trim((string)$w['maps_url']) === ''];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['lunar'])) {   // 畫面上改日期時即時顯示農曆
        $d = (string)$_GET['lunar'];
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) jsonOk(['lunar' => '']);
        jsonOk(['lunar' => wedding_lunar($d)]);
    }
    jsonOk(wedding_out(wedding_load($db, $wid)));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    if (($body['action'] ?? '') !== 'save') jsonErr('未知操作');
    $v = [];
    foreach (WEDDING_FIELDS as $f) {
        $x = $body[$f] ?? '';
        if (!is_string($x)) jsonErr('資料格式不正確');
        $v[$f] = trim($x);
    }
    if (!in_array($v['rsvp_enabled'], ['0', '1'], true)) jsonErr('請選擇問卷開啟或關閉');
    $len = fn ($s) => mb_strlen($s, 'UTF-8');
    if ($v['title'] === '') jsonErr('婚禮名稱不得為空');
    $limits = ['title' => 100, 'groom' => 50, 'bride' => 50, 'venue' => 200, 'venue_address' => 200, 'venue_phone' => 30, 'maps_url' => 500, 'driving_note' => 1000];
    foreach ($limits as $f => $n) if ($len($v[$f]) > $n) jsonErr("欄位太長（上限 {$n} 字）");
    if ($v['wedding_date'] !== '') {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v['wedding_date'], $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) jsonErr('婚禮日期不正確');
    }
    if ($v['venue_county'] === '' ) {
        if ($v['venue_district'] !== '') jsonErr('請先選擇縣市');
    } elseif (!isset(TW_DISTRICTS[$v['venue_county']])) {
        jsonErr('縣市不正確');
    } elseif ($v['venue_district'] !== '' && !tw_is_valid($v['venue_county'], $v['venue_district'])) {
        jsonErr('鄉鎮市區與縣市不符');
    }
    if ($v['maps_url'] !== '' && !wedding_maps_url_ok($v['maps_url'])) jsonErr('導航連結必須是 https 開頭的 Google 地圖連結');
    if ($v['venue_phone'] !== '' && !preg_match('/^[0-9+\-\s()#]+$/', $v['venue_phone'])) jsonErr('電話只能包含數字、空格與 + - ( ) #');

    $null = fn ($s) => $s === '' ? null : $s;
    $st = $db->prepare("UPDATE weddings SET title=?, groom=?, bride=?, wedding_date=?, venue=?, venue_county=?, venue_district=?,
                        venue_address=?, venue_phone=?, maps_url=?, driving_note=?, rsvp_enabled=? WHERE id=?");
    $st->execute([$v['title'], $null($v['groom']), $null($v['bride']), $null($v['wedding_date']), $null($v['venue']),
                  $null($v['venue_county']), $null($v['venue_district']), $null($v['venue_address']), $null($v['venue_phone']),
                  $null($v['maps_url']), $null($v['driving_note']), (int)$v['rsvp_enabled'], $wid]);
    jsonOk(wedding_out(wedding_load($db, $wid)));
}
jsonErr('無效請求', 405);
