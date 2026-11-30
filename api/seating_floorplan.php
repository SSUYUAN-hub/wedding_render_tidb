<?php
// G24: floorplan mapping is separate from seat allocation and capacity rules.
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermissionApi('seats');
$db = getDB();
$wid = currentWeddingId();
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    session_write_close(); // G26：唯讀查詢不寫 Session，提早釋放鎖避免與其他請求排隊
    if (isset($_GET['catalog'])) {
        requireAdminApi();
        // Only the fields needed to identify a regular table; never return contact details.
        $st = $db->prepare('SELECT g.table_id,g.name,g.rsvp_name,g.relation,
                GREATEST(g.headcount-g.head_table_count,0) AS seatable_headcount
            FROM guests g JOIN tables_setup t ON t.id=g.table_id AND t.wedding_id=g.wedding_id
            WHERE g.wedding_id=? AND t.is_head_table=0 AND g.headcount>g.head_table_count
            ORDER BY g.name,g.id');
        $st->execute([$wid]);
        jsonOk($st->fetchAll());
    }
    if (isset($_GET['q'])) {
        if (!is_string($_GET['q'])) jsonErr('搜尋格式不正確');
        $q = trim((string)$_GET['q']);
        if ($q === '' || strlen($q) > 400) jsonOk([]);
        $st = $db->prepare('SELECT id,name,rsvp_name,relation,table_id,head_table_count,headcount FROM guests WHERE wedding_id=? AND (name LIKE ? OR rsvp_name LIKE ?) ORDER BY name,id LIMIT 40');
        $st->execute([$wid, '%' . $q . '%', '%' . $q . '%']);
        jsonOk($st->fetchAll());
    }
    $st = $db->prepare('SELECT mapping_json,version FROM seating_floorplans WHERE wedding_id=?');
    $st->execute([$wid]);
    $row = $st->fetch();
    jsonOk(['mapping' => $row ? (json_decode($row['mapping_json'], true) ?: []) : [], 'version' => $row ? (int)$row['version'] : 0]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('無效請求', 405);
verifyCsrf();
requireAdminApi();
$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body) || ($body['action'] ?? '') !== 'save_mapping') jsonErr('無效操作');
$raw = $body['mapping'] ?? null;
$version = $body['version'] ?? null;
if (!is_array($raw) || count($raw) > 22 || !is_int($version) || $version < 0) jsonErr('配置格式不正確');
$mapping = []; $used = [];
foreach ($raw as $slot => $tid) {
    if (!preg_match('/^(?:[1-9]|1[0-9]|2[0-2])$/', (string)$slot) || !is_int($tid) || $tid < 1) jsonErr('桌位對應格式不正確');
    if (isset($used[$tid])) jsonErr('同一張系統桌位不能對應兩個位置');
    $mapping[(int)$slot] = $tid; $used[$tid] = true;
}
ksort($mapping);
try {
    $db->beginTransaction();
    // Serializes first insert as well as subsequent saves for this wedding.
    $st = $db->prepare('SELECT id FROM weddings WHERE id=? FOR UPDATE');
    $st->execute([$wid]);
    if (!$st->fetchColumn()) { $db->rollBack(); jsonErr('找不到婚禮資料', 404); }
    $st = $db->prepare('SELECT version FROM seating_floorplans WHERE wedding_id=? FOR UPDATE');
    $st->execute([$wid]); $current = $st->fetchColumn();
    if (($current === false ? 0 : (int)$current) !== $version) { $db->rollBack(); jsonErr('配置已由其他人更新，請重新開啟設定後再試', 409); }
    $st = $db->prepare('SELECT id,is_head_table FROM tables_setup WHERE wedding_id=? ORDER BY id FOR UPDATE');
    $st->execute([$wid]); $available = [];
    foreach ($st->fetchAll() as $t) $available[(int)$t['id']] = (int)$t['is_head_table'];
    foreach ($mapping as $slot => $tid) {
        if (!array_key_exists($tid, $available) || ($slot === 1 ? $available[$tid] !== 1 : $available[$tid] === 1)) {
            $db->rollBack(); jsonErr('桌位已變更，或主桌對應不正確，請重新設定');
        }
    }
    $json = json_encode((object)$mapping, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if ($current === false) {
        $st = $db->prepare('INSERT INTO seating_floorplans(wedding_id,mapping_json,version) VALUES(?,?,1)'); $st->execute([$wid,$json]);
    } else {
        $st = $db->prepare('UPDATE seating_floorplans SET mapping_json=?,version=version+1 WHERE wedding_id=?'); $st->execute([$json,$wid]);
    }
    $db->commit();
    jsonOk(['mapping' => (object)$mapping, 'version' => $version + 1]);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    jsonErr('儲存失敗，請重新整理後再試', 500);
}
