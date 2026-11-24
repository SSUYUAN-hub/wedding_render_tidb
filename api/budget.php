<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermissionApi('budget');
$db  = getDB();
$wid = currentWeddingId();

// G30（2026-11-24 使用者同意）：預算細項。細項金額＝單價×數量；有細項時主項目預算金額＝細項金額合計（由伺服器計算）。
// 主項目已付（paid_amount）有填寫（大於 0）即為該項目總已付；未填寫時以細項已付合計為總已付；
// 兩者都有填寫時以主項目為準，細項已付合計不同則標示 paid_mismatch 供核對（不擋儲存）。
const BUDGET_MAX_DETAILS = 100;
const BUDGET_MAX_VALUE   = 2000000000;

// 整理前端送來的細項；格式錯誤直接回錯誤訊息，不寫入任何資料
function budget_clean_details(mixed $raw): array {
    if ($raw === null) return [];
    if (!is_array($raw)) jsonErr('細項格式不正確');
    if (count($raw) > BUDGET_MAX_DETAILS) jsonErr('細項最多 ' . BUDGET_MAX_DETAILS . ' 筆');
    $out = []; $sum = 0;
    foreach (array_values($raw) as $i => $d) {
        if (!is_array($d)) jsonErr('細項格式不正確');
        $name = trim((string)($d['name'] ?? ''));
        $no = $i + 1;
        if ($name === '') jsonErr("第 {$no} 筆細項缺少名稱");
        if (mb_strlen($name) > 100) jsonErr("第 {$no} 筆細項名稱過長（最多 100 字）");
        $price = budget_int($d['unit_price'] ?? 0, "第 {$no} 筆細項單價");
        $qty   = budget_int($d['quantity'] ?? 1, "第 {$no} 筆細項數量");
        $paid  = budget_int($d['paid_amount'] ?? 0, "第 {$no} 筆細項已付");
        if ($qty < 1) jsonErr("第 {$no} 筆細項數量至少為 1");
        $amount = $price * $qty;
        if ($amount > BUDGET_MAX_VALUE) jsonErr("第 {$no} 筆細項金額過大");
        $sum += $amount;
        if ($sum > BUDGET_MAX_VALUE) jsonErr('細項金額合計過大');
        $out[] = ['name' => $name, 'unit_price' => $price, 'quantity' => $qty, 'paid_amount' => $paid];
    }
    return $out;
}
function budget_int(mixed $v, string $label): int {
    if ($v === '' || $v === null) return 0;
    if (is_string($v)) $v = trim($v);
    if (!is_numeric($v) || (int)$v != $v || (int)$v < 0 || (int)$v > BUDGET_MAX_VALUE) jsonErr($label . '需為 0 以上的整數');
    return (int)$v;
}
// 以交易整批取代某主項目的細項，並回傳細項金額合計
function budget_save_details(PDO $db, int $wid, int $itemId, array $details): int {
    $db->prepare('DELETE FROM budget_details WHERE wedding_id=? AND item_id=?')->execute([$wid, $itemId]);
    $ins = $db->prepare('INSERT INTO budget_details (wedding_id, item_id, name, unit_price, quantity, paid_amount, sort_order) VALUES (?,?,?,?,?,?,?)');
    $sum = 0;
    foreach ($details as $i => $d) {
        $ins->execute([$wid, $itemId, $d['name'], $d['unit_price'], $d['quantity'], $d['paid_amount'], $i + 1]);
        $sum += $d['unit_price'] * $d['quantity'];
    }
    return $sum;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $db->prepare("SELECT * FROM budget_items WHERE wedding_id=? ORDER BY id ASC");
    $stmt->execute([$wid]);
    $items = $stmt->fetchAll();
    $ds = $db->prepare('SELECT id, item_id, name, unit_price, quantity, paid_amount FROM budget_details WHERE wedding_id=? ORDER BY item_id, sort_order, id');
    $ds->execute([$wid]);
    $byItem = [];
    foreach ($ds->fetchAll() as $d) $byItem[(int)$d['item_id']][] = $d;
    foreach ($items as &$b) {
        $details = $byItem[(int)$b['id']] ?? [];
        $dTotal = 0; $dPaid = 0;
        foreach ($details as $d) { $dTotal += (int)$d['unit_price'] * (int)$d['quantity']; $dPaid += (int)$d['paid_amount']; }
        $own = (int)$b['paid_amount'];
        $b['details']        = $details;
        $b['details_total']  = $dTotal;
        $b['details_paid']   = $dPaid;
        $b['paid_total']     = $own > 0 ? $own : $dPaid;             // 主項目已付優先，未填才用細項已付合計
        $b['paid_mismatch']  = ($own > 0 && $dPaid > 0 && $own !== $dPaid);
    }
    unset($b);
    jsonOk($items);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $body['action'] ?? '';
    $colors = ['#9C7F52','#1D9E75','#EF9F27','#D4537E','#378ADD','#8A7D6A','#E24B4A','#BA7517'];

    if ($action === 'create') {
        $cat = trim($body['category'] ?? '');
        if (!$cat) jsonErr('類別不得為空');
        // 隨機顏色
        $cnt = $db->prepare("SELECT COUNT(*) FROM budget_items WHERE wedding_id=?");
        $cnt->execute([$wid]);
        $color = $colors[$cnt->fetchColumn() % count($colors)];
        $details = budget_clean_details($body['details'] ?? null);
        $db->beginTransaction();
        try {
            $stmt = $db->prepare("INSERT INTO budget_items (wedding_id, category, total_amount, paid_amount, vendor, note, color) VALUES (?,?,?,?,?,?,?)");
            $stmt->execute([$wid, $cat, (int)($body['total_amount']??0), (int)($body['paid_amount']??0), $body['vendor']??'', $body['note']??'', $color]);
            $id = (int)$db->lastInsertId();
            if ($details) {
                $sum = budget_save_details($db, $wid, $id, $details);
                $db->prepare('UPDATE budget_items SET total_amount=? WHERE id=? AND wedding_id=?')->execute([$sum, $id, $wid]);
            }
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        jsonOk(['id' => $id]);
    }
    if ($action === 'update') {
        requireEditApi();
        $id  = (int)($body['id'] ?? 0);
        $cat = trim($body['category'] ?? '');
        if (!$id || !$cat) jsonErr('資料不完整');
        // 未帶 details 欄位（舊版頁面）時不動細項；帶空陣列表示清除全部細項
        $hasDetails = array_key_exists('details', $body);
        $details = $hasDetails ? budget_clean_details($body['details']) : [];
        $db->beginTransaction();
        try {
            $chk = $db->prepare('SELECT id FROM budget_items WHERE id=? AND wedding_id=? FOR UPDATE');
            $chk->execute([$id, $wid]);
            if (!$chk->fetch()) { $db->rollBack(); jsonErr('找不到此預算項目，請重新整理', 404); }
            $total = (int)($body['total_amount']??0);
            if ($hasDetails) {
                $sum = budget_save_details($db, $wid, $id, $details);
                if ($details) $total = $sum;
            } else {
                $cnt = $db->prepare('SELECT COUNT(*) FROM budget_details WHERE wedding_id=? AND item_id=?');
                $cnt->execute([$wid, $id]);
                if ((int)$cnt->fetchColumn() > 0) {
                    $sumSt = $db->prepare('SELECT COALESCE(SUM(unit_price*quantity),0) FROM budget_details WHERE wedding_id=? AND item_id=?');
                    $sumSt->execute([$wid, $id]);
                    $total = (int)$sumSt->fetchColumn();
                }
            }
            $stmt = $db->prepare("UPDATE budget_items SET category=?, total_amount=?, paid_amount=?, vendor=?, note=? WHERE id=? AND wedding_id=?");
            $stmt->execute([$cat, $total, (int)($body['paid_amount']??0), $body['vendor']??'', $body['note']??'', $id, $wid]);
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        jsonOk();
    }
    if ($action === 'delete') {
        requireEditApi();
        $id = (int)($body['id'] ?? 0);
        if (!$id) jsonErr('缺少 ID');
        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM budget_details WHERE wedding_id=? AND item_id=?')->execute([$wid, $id]);
            $stmt = $db->prepare("DELETE FROM budget_items WHERE id=? AND wedding_id=?");
            $stmt->execute([$id, $wid]);
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        jsonOk();
    }
    if ($action === 'bulk_delete') {
        requireEditApi();
        $ids = sanitizeIdList($body['ids'] ?? []);
        if (!$ids) jsonErr('沒有選取任何項目');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $db->beginTransaction();
        try {
            $db->prepare("DELETE FROM budget_details WHERE wedding_id=? AND item_id IN ($placeholders)")->execute([$wid, ...$ids]);
            $stmt = $db->prepare("DELETE FROM budget_items WHERE wedding_id=? AND id IN ($placeholders)");
            $stmt->execute([$wid, ...$ids]);
            $deleted = $stmt->rowCount();
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        jsonOk(['deleted' => $deleted]);
    }
    if ($action === 'update_total') {
        requireEditApi();
        $total = (int)($body['total_budget'] ?? -1);
        if ($total < 0) jsonErr('請輸入有效的總預算金額');
        $stmt = $db->prepare("UPDATE weddings SET total_budget=? WHERE id=?");
        $stmt->execute([$total, $wid]);
        jsonOk();
    }
    jsonErr('未知操作');
}
