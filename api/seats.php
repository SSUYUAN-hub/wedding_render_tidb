<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermissionApi('seats');
$db  = getDB();
$wid = currentWeddingId();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {

    // 已報到但尚未分配座位的賓客（座位安排頁的到場通知用）；
    // 扣掉已經指定去主桌的人數，如果整組人都被指定到主桌了就不會出現在這裡
    if (isset($_GET['need_seat'])) {
        $stmt = $db->prepare("SELECT id, name, relation, (headcount - head_table_count) AS headcount, head_table_count, note, checked_in_at, baby_seat, baby_seat_count
            FROM guests WHERE wedding_id=? AND checked_in=1 AND table_id IS NULL AND (headcount - head_table_count) > 0 ORDER BY checked_in_at DESC");
        $stmt->execute([$wid]);
        jsonOk($stmt->fetchAll());
    }

    // 查指定桌位的賓客（含 headcount、seatable_headcount＝扣掉主桌人數後的實際佔位人數）；
    // 如果整組人都已經被指定去主桌（seatable=0），這桌就不會再顯示這個人，跟搜尋/待分配清單的邏輯一致，
    // 之後如果主桌人數被調低、seatable 又變回大於 0，這裡會自動重新顯示，不需要再手動指派一次
    if (isset($_GET['table_id'])) {
        $tid  = (int)$_GET['table_id'];
        $stmt = $db->prepare("SELECT *, headcount, (headcount - head_table_count) AS seatable_headcount FROM guests WHERE wedding_id=? AND table_id=? AND (headcount - head_table_count) > 0 ORDER BY name");
        $stmt->execute([$wid, $tid]);
        jsonOk($stmt->fetchAll());
    }

    // 主桌目前已指定的賓客清單（給主桌展開列表用）
    if (isset($_GET['head_table_guests'])) {
        $stmt = $db->prepare("SELECT id, name, relation, headcount, head_table_count FROM guests WHERE wedding_id=? AND head_table_count > 0 ORDER BY name");
        $stmt->execute([$wid]);
        jsonOk($stmt->fetchAll());
    }

    // 「指定主桌賓客」搜尋：只列出還沒有被指定過主桌人數的賓客（head_table_count=0），
    // 不限制是否已經安排在其他桌（同一筆資料可以同時一部分在別桌、一部分在主桌）
    if (isset($_GET['head_table_search'])) {
        $q = '%'.trim($_GET['q'] ?? '').'%';
        $stmt = $db->prepare("SELECT g.*, t.name AS table_name FROM guests g
            LEFT JOIN tables_setup t ON t.id = g.table_id
            WHERE g.wedding_id=? AND g.head_table_count = 0 AND g.name LIKE ? ORDER BY g.name LIMIT 20");
        $stmt->execute([$wid, $q]);
        jsonOk($stmt->fetchAll());
    }

    // 未分配座位的賓客（搜尋）：扣掉主桌人數後還有剩餘才列出
    if (isset($_GET['unassigned'])) {
        $q = '%'.trim($_GET['q'] ?? '').'%';
        $stmt = $db->prepare("SELECT *, headcount, (headcount - head_table_count) AS seatable_headcount FROM guests WHERE wedding_id=? AND table_id IS NULL AND (headcount - head_table_count) > 0 AND name LIKE ? ORDER BY name LIMIT 20");
        $stmt->execute([$wid, $q]);
        jsonOk($stmt->fetchAll());
    }

    // 桌位列表（用 SUM(headcount - head_table_count) 計算實際佔位數，已指定去主桌的人數不算進原桌；
    // baby_seats 為該桌嬰兒座椅總數，供前端換算有效容量）
    $stmt = $db->prepare("
        SELECT t.*,
               COALESCE(SUM(g.headcount - g.head_table_count), 0) AS filled,
               COALESCE(SUM(CASE WHEN g.baby_seat = 1 THEN g.baby_seat_count ELSE 0 END), 0) AS baby_seats,
               COUNT(g.id) AS guest_count
        FROM tables_setup t
        LEFT JOIN guests g ON g.table_id = t.id
        WHERE t.wedding_id = ?
        GROUP BY t.id
        ORDER BY t.sort_order
    ");
    $stmt->execute([$wid]);
    $tables = $stmt->fetchAll();

    // 主桌的已占用人數不是用上面那組 JOIN 算（主桌本身鎖死不能用一般指派），
    // 而是「新郎新娘固定 2 位」＋「全部賓客裡被指定去主桌的人數總和」
    $headSum = $db->prepare("SELECT COALESCE(SUM(head_table_count),0) AS total, COUNT(*) AS rows_count FROM guests WHERE wedding_id=? AND head_table_count > 0");
    $headSum->execute([$wid]);
    $headInfo = $headSum->fetch();
    $headTotal = 2 + (int)$headInfo['total'];
    $headRows  = 2 + (int)$headInfo['rows_count'];
    foreach ($tables as &$t) {
        if ((int)$t['is_head_table'] === 1) {
            $t['filled']      = $headTotal;
            $t['guest_count'] = $headRows;
        }
    }
    unset($t);

    jsonOk($tables);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $body['action'] ?? '';

    if ($action === 'create_table') {
        requireAdminApi();
        $name = trim($body['name'] ?? '');
        if (!$name) jsonErr('桌位名稱不得為空');

        // 先加在最後面（之後再視「新增位置」選擇重新編號）
        $maxOrder = $db->prepare("SELECT COALESCE(MAX(sort_order),0) FROM tables_setup WHERE wedding_id=?");
        $maxOrder->execute([$wid]);
        $nextOrder = (int)$maxOrder->fetchColumn() + 10;

        $stmt = $db->prepare("INSERT INTO tables_setup (wedding_id, name, capacity, sort_order) VALUES (?,?,?,?)");
        $stmt->execute([$wid, $name, (int)($body['capacity'] ?? 10), $nextOrder]);
        $newId = (int)$db->lastInsertId();

        // 新增位置：null/不傳＝最後面（不用額外處理）；0＝最前面；其他＝插入在該桌次之後
        if (array_key_exists('after_table_id', $body) && $body['after_table_id'] !== null && $body['after_table_id'] !== '') {
            $afterId = (int)$body['after_table_id'];
            $ids = $db->prepare("SELECT id FROM tables_setup WHERE wedding_id=? ORDER BY sort_order");
            $ids->execute([$wid]);
            $orderedIds = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
            $orderedIds = array_values(array_diff($orderedIds, [$newId]));

            if ($afterId === 0) {
                array_unshift($orderedIds, $newId);
            } else {
                $pos = array_search($afterId, $orderedIds, true);
                if ($pos === false) {
                    $orderedIds[] = $newId;
                } else {
                    array_splice($orderedIds, $pos + 1, 0, [$newId]);
                }
            }
            reorderTables($db, $wid, $orderedIds);
        }

        jsonOk(['id' => $newId]);
    }

    if ($action === 'reorder_tables') {
        requireAdminApi();
        $ids = sanitizeIdList($body['ids'] ?? []);
        if (!$ids) jsonErr('沒有順序資料');

        // 主桌固定排最前面，不參與一般桌次的拖曳排序；就算前端不小心把主桌 id 傳進來，這裡也一律濾掉
        $headIds = $db->prepare("SELECT id FROM tables_setup WHERE wedding_id=? AND is_head_table=1");
        $headIds->execute([$wid]);
        $headIdSet = array_map('intval', $headIds->fetchAll(PDO::FETCH_COLUMN));
        $ids = array_values(array_diff($ids, $headIdSet));
        if (!$ids) jsonErr('沒有順序資料');

        // 確認傳來的 id 清單剛好就是目前這場婚禮「除了主桌以外」的全部桌次，避免漏掉或夾帶其他場次的桌次
        $existing = $db->prepare("SELECT id FROM tables_setup WHERE wedding_id=? AND is_head_table=0");
        $existing->execute([$wid]);
        $existingIds = array_map('intval', $existing->fetchAll(PDO::FETCH_COLUMN));
        sort($existingIds);
        $sortedIds = $ids;
        sort($sortedIds);
        if ($existingIds !== $sortedIds) jsonErr('桌次清單不一致，請重新整理頁面後再試一次');

        reorderTables($db, $wid, $ids);
        jsonOk();
    }

    if ($action === 'delete_table') {
        requireAdminApi();
        $tid = (int)($body['table_id'] ?? 0);
        if (!$tid) jsonErr('缺少 ID');

        $t = $db->prepare("SELECT name, is_head_table FROM tables_setup WHERE id=? AND wedding_id=?");
        $t->execute([$tid, $wid]);
        $tableRow = $t->fetch();
        if (!$tableRow) jsonErr('找不到這個桌次', 404);

        // 主桌是固定配置，不能被刪除（也不能被換到別桌，只能改名字）
        if ((int)$tableRow['is_head_table'] === 1) jsonErr('主桌是固定配置，不能刪除');

        // 刪除桌次前先把這桌賓客全部移出（回到待分配座位池，之後可以再安排），
        // 不再擋下刪除——刪桌次本來就代表這桌的人都要移走
        $unassign = $db->prepare("UPDATE guests SET table_id=NULL WHERE table_id=? AND wedding_id=?");
        $unassign->execute([$tid, $wid]);
        $unassignedCount = $unassign->rowCount();

        $del = $db->prepare("DELETE FROM tables_setup WHERE id=? AND wedding_id=?");
        $del->execute([$tid, $wid]);
        jsonOk(['unassigned' => $unassignedCount]);
    }

    if ($action === 'bulk_delete_tables') {
        requireAdminApi();
        $ids = sanitizeIdList($body['ids'] ?? []);
        if (!$ids) jsonErr('沒有選取任何桌次');

        $deleted = [];
        $totalUnassigned = 0;
        foreach ($ids as $tid) {
            $t = $db->prepare("SELECT name, is_head_table FROM tables_setup WHERE id=? AND wedding_id=?");
            $t->execute([$tid, $wid]);
            $tableRow = $t->fetch();
            if (!$tableRow) continue;
            if ((int)$tableRow['is_head_table'] === 1) continue; // 主桌是固定配置，批次刪除時直接跳過不處理

            $unassign = $db->prepare("UPDATE guests SET table_id=NULL WHERE table_id=? AND wedding_id=?");
            $unassign->execute([$tid, $wid]);
            $totalUnassigned += $unassign->rowCount();

            $del = $db->prepare("DELETE FROM tables_setup WHERE id=? AND wedding_id=?");
            $del->execute([$tid, $wid]);
            $deleted[] = ['id' => $tid, 'name' => $tableRow['name']];
        }

        jsonOk(['deleted' => $deleted, 'unassigned' => $totalUnassigned]);
    }

    if ($action === 'rename_table') {
        requireAdminApi();
        $tid  = (int)($body['table_id'] ?? 0);
        $name = trim($body['name'] ?? '');
        if (!$tid || !$name) jsonErr('資料不完整');

        // 容量是選填：如果這次有一併傳容量過來，就連同容量一起更新，
        // 但要先檢查新容量不能小於這桌「目前實際坐的人數」，不然會把已經坐進去的人憑空裝不下
        $capacityProvided = array_key_exists('capacity', $body) && $body['capacity'] !== '' && $body['capacity'] !== null;
        if ($capacityProvided) {
            $capacity = (int)$body['capacity'];
            if ($capacity < 1) jsonErr('容量至少要 1 人');

            $tableRow = $db->prepare("SELECT is_head_table FROM tables_setup WHERE id=? AND wedding_id=?");
            $tableRow->execute([$tid, $wid]);
            $tableRow = $tableRow->fetch();
            if (!$tableRow) jsonErr('找不到這個桌次', 404);

            if ((int)$tableRow['is_head_table'] === 1) {
                // 主桌：固定 2 人（新郎新娘）+ 目前指定到主桌的人數總和
                $headSum = $db->prepare("SELECT COALESCE(SUM(head_table_count),0) FROM guests WHERE wedding_id=? AND head_table_count > 0");
                $headSum->execute([$wid]);
                $occupied = 2 + (int)$headSum->fetchColumn();
            } else {
                $occ = $db->prepare("SELECT COALESCE(SUM(headcount - head_table_count),0) FROM guests WHERE wedding_id=? AND table_id=?");
                $occ->execute([$wid, $tid]);
                $occupied = (int)$occ->fetchColumn();
            }

            if ($capacity < $occupied) {
                jsonErr("容量不能小於目前已坐的 {$occupied} 人");
            }

            $stmt = $db->prepare("UPDATE tables_setup SET name=?, capacity=? WHERE id=? AND wedding_id=?");
            $stmt->execute([$name, $capacity, $tid, $wid]);
        } else {
            $stmt = $db->prepare("UPDATE tables_setup SET name=? WHERE id=? AND wedding_id=?");
            $stmt->execute([$name, $tid, $wid]);
        }
        jsonOk();
    }

    if ($action === 'assign') {
        $gid = (int)($body['guest_id'] ?? 0);
        $tid = (int)($body['table_id'] ?? 0);
        if (!$gid || !$tid) jsonErr('資料不完整');

        // 取得桌位容量，主桌完全鎖死，不能透過一般指派功能加人
        $cap = $db->prepare("SELECT capacity, is_head_table FROM tables_setup WHERE id=? AND wedding_id=?");
        $cap->execute([$tid, $wid]);
        $tableRow = $cap->fetch();
        if (!$tableRow) jsonErr('找不到這個桌次', 404);
        if ((int)$tableRow['is_head_table'] === 1) {
            jsonErr('主桌只能透過「指定主桌賓客」功能安排，請改用主桌的指定功能');
        }
        $capacity = (int)$tableRow['capacity'];

        // 取得賓客 headcount 與嬰兒座椅資訊；headcount 要扣掉已經指定去主桌的人數，
        // 剩下才是這次要安排進一般桌次的人數
        $gc = $db->prepare("SELECT headcount, head_table_count, baby_seat, baby_seat_count FROM guests WHERE id=? AND wedding_id=?");
        $gc->execute([$gid, $wid]);
        $guestRow  = $gc->fetch();
        $headcount = max(0, (int)($guestRow['headcount'] ?? 0) - (int)($guestRow['head_table_count'] ?? 0));
        $guestBabySeats = ((int)($guestRow['baby_seat'] ?? 0) === 1) ? (int)($guestRow['baby_seat_count'] ?? 1) : 0;

        // 目前桌位已佔位數（SUM headcount - head_table_count）與已有的嬰兒座椅數（排除這位賓客本身，避免重新指派時重複計算）
        $filled = $db->prepare("SELECT COALESCE(SUM(headcount - head_table_count),0) FROM guests WHERE table_id=? AND id<>?");
        $filled->execute([$tid, $gid]);
        $filledCount = (int)$filled->fetchColumn();

        $existingBaby = $db->prepare("SELECT COALESCE(SUM(CASE WHEN baby_seat=1 THEN baby_seat_count ELSE 0 END),0) FROM guests WHERE table_id=? AND id<>?");
        $existingBaby->execute([$tid, $gid]);
        $totalBabySeats = (int)$existingBaby->fetchColumn() + $guestBabySeats;

        // 容量本身不變，嬰兒座椅的佔位懲罰算進「已占用」那一邊
        $effectiveFilled = $filledCount + babySeatPenalty($totalBabySeats);

        if ($effectiveFilled + $headcount > $capacity) {
            jsonErr("此桌剩餘 " . ($capacity - $effectiveFilled) . " 個位置，該賓客需要 {$headcount} 個位置，座位不足");
        }

        $stmt = $db->prepare("UPDATE guests SET table_id=? WHERE id=? AND wedding_id=?");
        $stmt->execute([$tid, $gid, $wid]);
        jsonOk();
    }

    // ---- 主桌相關（以下動作都限最高權限；主桌本身是固定配置，由資料庫 migration 自動建立，
    // 不能被刪除、也不會換到別的桌次，只有名稱可以透過 rename_table 修改） ----

    // 指定（或調整）某位賓客去主桌的人數：count 是「這筆賓客資料裡要坐主桌的人數」，
    // 範圍 1 ~ 這筆賓客的 headcount，同一位賓客可以之後再呼叫這個動作調整人數
    if ($action === 'assign_head_table_guest') {
        requireAdminApi();
        $gid   = (int)($body['guest_id'] ?? 0);
        $count = (int)($body['count'] ?? 0);
        if (!$gid) jsonErr('缺少賓客 ID');
        if ($count < 1) jsonErr('人數至少 1 人');

        $headTable = $db->prepare("SELECT id, capacity FROM tables_setup WHERE wedding_id=? AND is_head_table=1");
        $headTable->execute([$wid]);
        $headTableRow = $headTable->fetch();
        if (!$headTableRow) jsonErr('尚未設定主桌');

        $g = $db->prepare("SELECT headcount, head_table_count FROM guests WHERE id=? AND wedding_id=?");
        $g->execute([$gid, $wid]);
        $guestRow = $g->fetch();
        if (!$guestRow) jsonErr('找不到這位賓客', 404);
        $headcount = (int)$guestRow['headcount'];
        if ($count > $headcount) jsonErr("這筆賓客人數只有 {$headcount} 人，不能指定 {$count} 人坐主桌");

        // 主桌目前已用的人數（不含這筆賓客自己原本的指定，待會用新的 count 取代，避免算兩次）
        $used = $db->prepare("SELECT COALESCE(SUM(head_table_count),0) FROM guests WHERE wedding_id=? AND id<>?");
        $used->execute([$wid, $gid]);
        $usedOthers = (int)$used->fetchColumn();

        if (2 + $usedOthers + $count > (int)$headTableRow['capacity']) {
            $remaining = max(0, (int)$headTableRow['capacity'] - 2 - $usedOthers);
            jsonErr("主桌剩餘位置不足（還可容納 {$remaining} 人）");
        }

        $db->prepare("UPDATE guests SET head_table_count=? WHERE id=? AND wedding_id=?")->execute([$count, $gid, $wid]);
        jsonOk(['head_table_count' => $count, 'seatable_headcount' => $headcount - $count]);
    }

    // 把某位賓客從主桌移除（人數歸零，回到一般的待分配/原桌狀態）
    if ($action === 'remove_head_table_guest') {
        requireAdminApi();
        $gid = (int)($body['guest_id'] ?? 0);
        if (!$gid) jsonErr('缺少賓客 ID');
        $db->prepare("UPDATE guests SET head_table_count=0 WHERE id=? AND wedding_id=?")->execute([$gid, $wid]);
        jsonOk();
    }

    if ($action === 'unassign') {
        $gid = (int)($body['guest_id'] ?? 0);
        if (!$gid) jsonErr('缺少 ID');
        $stmt = $db->prepare("UPDATE guests SET table_id=NULL WHERE id=? AND wedding_id=?");
        $stmt->execute([$gid, $wid]);
        jsonOk();
    }
    if ($action === 'bulk_unassign') {
        $ids = sanitizeIdList($body['ids'] ?? []);
        if (!$ids) jsonErr('沒有選取任何賓客');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("UPDATE guests SET table_id=NULL WHERE wedding_id=? AND id IN ($placeholders)");
        $stmt->execute([$wid, ...$ids]);
        jsonOk(['updated' => $stmt->rowCount()]);
    }

    jsonErr('未知操作');
}
