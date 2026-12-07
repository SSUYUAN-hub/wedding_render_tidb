<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermissionApi('seats');
$db  = getDB();
$wid = currentWeddingId();

// ---- N4（2026-10-20）：座位指派共用的鎖定與容量計算 ----
// 鎖定順序一律「先桌次、再賓客」，同類依 id 由小到大，避免兩個交易互相等待。
// 容量規則與原本相同：佔位＝SUM(headcount − head_table_count)；嬰兒座椅以整桌合計計算懲罰（第一張不佔位，第二張起每張多佔 1 位）。

// 鎖定這場婚禮的指定桌次，回傳 id => row（不存在的不會出現在結果裡）
function seats_lock_tables(PDO $db, int $wid, array $tids): array {
    $tids = array_values(array_unique(array_map('intval', $tids)));
    sort($tids);
    if (!$tids) return [];
    $in = implode(',', array_fill(0, count($tids), '?'));
    $st = $db->prepare("SELECT id, name, capacity, is_head_table FROM tables_setup WHERE wedding_id=? AND id IN ($in) ORDER BY id FOR UPDATE");
    $st->execute([$wid, ...$tids]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[(int)$r['id']] = $r;
    return $out;
}

// 鎖定這場婚禮的指定賓客，回傳 id => row
function seats_lock_guests(PDO $db, int $wid, array $gids): array {
    $gids = array_values(array_unique(array_map('intval', $gids)));
    sort($gids);
    if (!$gids) return [];
    $in = implode(',', array_fill(0, count($gids), '?'));
    $st = $db->prepare("SELECT id, name, table_id, rsvp_status, headcount, head_table_count, baby_seat, baby_seat_count
        FROM guests WHERE wedding_id=? AND id IN ($in) ORDER BY id FOR UPDATE");
    $st->execute([$wid, ...$gids]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[(int)$r['id']] = $r;
    return $out;
}

function seats_guest_seatable(array $g): int { return max(0, (int)$g['headcount'] - (int)$g['head_table_count']); }
function seats_guest_baby(array $g): int { return ((int)$g['baby_seat'] === 1) ? (int)$g['baby_seat_count'] : 0; }   // 與桌位合計（SUM baby_seat_count）同一算法

// 某桌目前的佔位人數與嬰兒座椅張數（可排除指定賓客，例如重新指派的本人）
function seats_table_load(PDO $db, int $wid, int $tid, array $excludeIds = []): array {
    $sql = "SELECT COALESCE(SUM(headcount - head_table_count),0) AS filled,
                   COALESCE(SUM(CASE WHEN baby_seat=1 THEN baby_seat_count ELSE 0 END),0) AS baby
            FROM guests WHERE wedding_id=? AND table_id=?";
    $params = [$wid, $tid];
    if ($excludeIds) {
        $sql .= " AND id NOT IN (" . implode(',', array_fill(0, count($excludeIds), '?')) . ")";
        array_push($params, ...array_map('intval', $excludeIds));
    }
    $st = $db->prepare($sql);
    $st->execute($params);
    $r = $st->fetch();
    return ['filled' => (int)$r['filled'], 'baby' => (int)$r['baby']];
}

// 交易中途結束：先回復交易再回傳錯誤
function seats_abort(PDO $db, string $msg, int $code = 400, mixed $data = null): never {
    if ($db->inTransaction()) $db->rollBack();
    jsonErr($msg, $code, $data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // G26：GET 只讀資料、不寫 Session；登入與權限檢查完成後立即釋放 Session 鎖，
    // 讓同一瀏覽器同時送出的查詢不必排隊（$_SESSION 仍可讀取）。
    session_write_close();

    // G26：一次回傳所有一般桌的賓客（依桌 id 分組），條件與 table_id 查詢相同，給座位頁背景預載
    if (isset($_GET['all_table_guests'])) {
        $stmt = $db->prepare("SELECT g.*, g.headcount, (g.headcount - g.head_table_count) AS seatable_headcount
            FROM guests g JOIN tables_setup t ON t.id = g.table_id AND t.wedding_id = g.wedding_id
            WHERE g.wedding_id=? AND t.is_head_table=0 AND (g.headcount - g.head_table_count) > 0 ORDER BY g.table_id, g.name");
        $stmt->execute([$wid]);
        $by = [];
        foreach ($stmt->fetchAll() as $r) $by[(string)$r['table_id']][] = $r;
        jsonOk((object)$by);
    }

    // G18（2026-11-04 使用者選 A）：座位安排統計（唯讀）。只算已確認出席賓客：
    // 已安排＝已排一般桌的人數（出席－主桌人數）＋指定主桌人數（每位不超過出席人數）；新郎新娘固定 2 位不算。
    // 預計出席＝已確認 headcount 合計（與賓客管理相同）；未安排＝預計出席－已安排（不小於 0）。
    if (isset($_GET['summary'])) {
        // Main table already has the couple's fixed seats; normal tables count only actual guest occupancy.
        $t = $db->prepare("SELECT COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN t.is_head_table=1 OR EXISTS (
                SELECT 1 FROM guests g WHERE g.wedding_id=t.wedding_id AND g.table_id=t.id
                    AND (g.headcount-g.head_table_count)>0
            ) THEN 1 ELSE 0 END),0) AS seated_tables
            FROM tables_setup t WHERE t.wedding_id=?");
        $t->execute([$wid]);
        $tableStats = $t->fetch();
        $g = $db->prepare("SELECT COALESCE(SUM(headcount),0) AS expected,
                COALESCE(SUM(LEAST(headcount, GREATEST(head_table_count,0)
                    + CASE WHEN table_id IS NOT NULL THEN GREATEST(headcount - head_table_count, 0) ELSE 0 END)),0) AS seated
            FROM guests WHERE wedding_id=? AND rsvp_status='confirmed'");
        $g->execute([$wid]);
        $r = $g->fetch();
        $expected = (int)$r['expected']; $seated = (int)$r['seated'];
        jsonOk(['tables' => (int)$tableStats['total'],
            'seated_tables' => (int)$tableStats['seated_tables'],
            'unseated_tables' => max(0, (int)$tableStats['total'] - (int)$tableStats['seated_tables']),
            'seated' => $seated, 'unseated' => max(0, $expected - $seated), 'expected' => $expected]);
    }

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
            WHERE g.wedding_id=? AND g.head_table_count = 0 AND (g.name LIKE ? OR g.rsvp_name LIKE ?) ORDER BY g.name LIMIT 20");
        $stmt->execute([$wid, $q, $q]);
        jsonOk($stmt->fetchAll());
    }

    // N4：關係分類樹（跟誰有關／關係類別），給指派視窗的下拉選單用；座位權限即可讀，不需賓客管理權限
    if (isset($_GET['whos_tree'])) {
        $rows = $db->query("SELECT id, types, main_id FROM whos ORDER BY main_id, sort_order, id")->fetchAll();
        $byParent = [];
        foreach ($rows as $r) $byParent[(int)$r['main_id']][] = $r;
        $tree = [];
        foreach (($byParent[0] ?? []) as $top) {
            $children = [];
            foreach (($byParent[(int)$top['id']] ?? []) as $c) $children[] = ['id' => (int)$c['id'], 'label' => $c['types']];
            $tree[] = ['id' => (int)$top['id'], 'label' => $top['types'], 'children' => $children];
        }
        jsonOk($tree);
    }

    // N4：指派視窗的候選名單（只用在新的多選視窗；舊的 unassigned 查詢保留不動）
    // 固定條件：同婚禮、尚未排桌、扣掉主桌人數後仍有人數；預設只列已確認，include_pending=1 加列待確認；婉拒一律不列
    // 有輸入姓名（q）時不限關係；否則依 rel_top（空白＝所有關係、跟誰有關 id，或 none＝未分類）＋ rel_sub（關係類別 id，空＝全部）篩選
    // N5（2026-10-21）：mode=head＝指定主桌的候選名單（只限最高權限）：條件改為 head_table_count=0，
    // 不限是否已排在別桌（同一筆可一部分坐主桌、其餘留原桌），並回傳目前所在桌名；狀態篩選與一般桌相同
    if (isset($_GET['candidates'])) {
        $headMode = ($_GET['mode'] ?? '') === 'head';
        if ($headMode) requireAdminApi();
        $q      = trim((string)($_GET['q'] ?? ''));
        $relTop = (string)($_GET['rel_top'] ?? '');
        $relSub = (string)($_GET['rel_sub'] ?? '');
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $limit  = 30;
        $statuses = !empty($_GET['include_pending']) ? ['confirmed', 'pending'] : ['confirmed'];

        $where  = ($headMode
                    ? "g.wedding_id=? AND g.head_table_count = 0 AND g.headcount > 0"
                    : "g.wedding_id=? AND g.table_id IS NULL AND (g.headcount - g.head_table_count) > 0")
                . " AND g.rsvp_status IN (" . implode(',', array_fill(0, count($statuses), '?')) . ")";
        $params = [$wid, ...$statuses];
        if ($q !== '') {
            $where .= " AND (g.name LIKE ? OR g.rsvp_name LIKE ?)";   // N2：也搜表單填寫的姓名
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
        } elseif ($relTop === 'none') {
            $where .= " AND g.relation_type_id IS NULL";
        } elseif (ctype_digit($relTop)) {
            if (ctype_digit($relSub)) {
                $where .= " AND g.relation_type_id = ?";
                $params[] = (int)$relSub;
            } else {
                $where .= " AND g.relation_type_id IN (SELECT id FROM whos WHERE main_id = ?)";
                $params[] = (int)$relTop;
            }
        } elseif ($relTop !== '') {
            jsonOk(['total' => 0, 'rows' => []]);   // 不認得的關係參數：不列
        }   // rel_top 空白＝所有關係（使用者 2026-10-21 決定：一開視窗就列出全部尚未排桌者）

        $cnt = $db->prepare("SELECT COUNT(*) FROM guests g WHERE $where");
        $cnt->execute($params);
        $total = (int)$cnt->fetchColumn();

        $st = $db->prepare("SELECT g.id, g.name, g.rsvp_name, g.relation, g.rsvp_status, g.headcount, g.head_table_count,
                   (g.headcount - g.head_table_count) AS seatable_headcount, g.baby_seat, g.baby_seat_count,
                   t.name AS table_name
            FROM guests g LEFT JOIN tables_setup t ON t.id = g.table_id AND t.wedding_id = g.wedding_id
            WHERE $where ORDER BY g.name, g.id LIMIT $limit OFFSET $offset");
        $st->execute($params);
        jsonOk(['total' => $total, 'rows' => $st->fetchAll()]);
    }

    // 未分配座位的賓客（搜尋）：扣掉主桌人數後還有剩餘才列出
    if (isset($_GET['unassigned'])) {
        $q = '%'.trim($_GET['q'] ?? '').'%';
        $stmt = $db->prepare("SELECT *, headcount, (headcount - head_table_count) AS seatable_headcount FROM guests WHERE wedding_id=? AND table_id IS NULL AND (headcount - head_table_count) > 0 AND (name LIKE ? OR rsvp_name LIKE ?) ORDER BY name LIMIT 20");
        $stmt->execute([$wid, $q, $q]);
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
    requireSeatEditApi(); // G37：所有座位變更都需座位安排＋編輯權限；查詢（GET）不受影響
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
                // G20（2026-11-09）：與畫面、排座位相同，套用嬰兒座椅專用位調整（G5 當時漏改這裡）
                $load = seats_table_load($db, $wid, $tid);
                $occupied = max(0, $load['filled'] + babySeatPenalty($load['baby']));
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

    // 單筆指派（座位頁單筆、待分配名單、報到後指派共用）：
    // 保留原本能力——可以把已排在別桌的賓客直接改排到這一桌（容量計算排除本人）。
    // N4（2026-10-20）：改為交易＋鎖定（先鎖原桌與新桌，再鎖賓客），避免與多選加入或另一位管理者同時搶同一桌剩位。
    if ($action === 'assign') {
        $gid = (int)($body['guest_id'] ?? 0);
        $tid = (int)($body['table_id'] ?? 0);
        if (!$gid || !$tid) jsonErr('資料不完整');

        // 先不鎖讀一次目前所在桌次，才能決定要鎖哪幾桌
        $pre = $db->prepare("SELECT table_id FROM guests WHERE id=? AND wedding_id=?");
        $pre->execute([$gid, $wid]);
        $preRow = $pre->fetch();
        if (!$preRow) jsonErr('找不到這位賓客', 404);
        $oldTid = $preRow['table_id'] !== null ? (int)$preRow['table_id'] : null;

        try {
            $db->beginTransaction();
            $tables = seats_lock_tables($db, $wid, $oldTid ? [$tid, $oldTid] : [$tid]);
            $tableRow = $tables[$tid] ?? null;
            if (!$tableRow) seats_abort($db, '找不到這個桌次', 404);
            // 主桌完全鎖死，不能透過一般指派功能加人
            if ((int)$tableRow['is_head_table'] === 1) {
                seats_abort($db, '主桌只能透過「指定主桌賓客」功能安排，請改用主桌的指定功能');
            }
            $guests = seats_lock_guests($db, $wid, [$gid]);
            $guestRow = $guests[$gid] ?? null;
            if (!$guestRow) seats_abort($db, '找不到這位賓客', 404);
            $nowTid = $guestRow['table_id'] !== null ? (int)$guestRow['table_id'] : null;
            if ($nowTid !== $oldTid) seats_abort($db, '這位賓客的座位剛被變更，請重新整理後再試', 409);

            // headcount 要扣掉已經指定去主桌的人數，剩下才是這次要安排進一般桌次的人數
            $capacity  = (int)$tableRow['capacity'];
            $headcount = seats_guest_seatable($guestRow);
            // 目前桌位已佔位數與已有的嬰兒座椅數（排除這位賓客本身，避免重新指派時重複計算）
            $load = seats_table_load($db, $wid, $tid, [$gid]);
            $totalBabySeats = $load['baby'] + seats_guest_baby($guestRow);
            // 容量本身不變，嬰兒座椅的佔位懲罰算進「已占用」那一邊
            $effectiveFilled = $load['filled'] + babySeatPenalty($totalBabySeats);
            if ($effectiveFilled + $headcount > $capacity) {
                seats_abort($db, "此桌剩餘 " . ($capacity - $effectiveFilled) . " 個位置，該賓客需要 {$headcount} 個位置，座位不足");
            }

            $stmt = $db->prepare("UPDATE guests SET table_id=? WHERE id=? AND wedding_id=?");
            $stmt->execute([$tid, $gid, $wid]);
            $db->commit();
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            wedding_log('SEATS_ASSIGN', $e);
            jsonErr('座位資料剛被變更，請重新整理後再試', 409);
        }
        jsonOk();
    }

    // N4：多選一次加入同一桌（已選名單確認後送出）。整批成功或整批不做：
    // 任一位已被安排、狀態不符、人數為 0，或全部加總超過容量，就整批不寫並回傳原因（problems 列出有問題的賓客）。
    if ($action === 'bulk_assign') {
        $tid = (int)($body['table_id'] ?? 0);
        $ids = sanitizeIdList($body['guest_ids'] ?? []);
        if (!$tid) jsonErr('資料不完整');
        if (!$ids) jsonErr('沒有選取任何賓客');
        if (count($ids) > 200) jsonErr('一次最多加入 200 組');

        try {
            $db->beginTransaction();
            $tables = seats_lock_tables($db, $wid, [$tid]);
            $tableRow = $tables[$tid] ?? null;
            if (!$tableRow) seats_abort($db, '找不到這個桌次', 404);
            if ((int)$tableRow['is_head_table'] === 1) {
                seats_abort($db, '主桌只能透過「指定主桌賓客」功能安排，請改用主桌的指定功能');
            }
            $guests = seats_lock_guests($db, $wid, $ids);

            $problems = [];
            $need = 0; $baby = 0;
            foreach ($ids as $gid) {
                $g = $guests[$gid] ?? null;
                if (!$g) { $problems[] = ['id' => $gid, 'name' => '', 'reason' => '找不到這位賓客']; continue; }
                $reason = null;
                if ($g['table_id'] !== null)                                   $reason = '已被安排到其他桌';
                elseif (!in_array($g['rsvp_status'], ['confirmed', 'pending'], true)) $reason = '回覆狀態不能安排';
                elseif (seats_guest_seatable($g) <= 0)                         $reason = '已全部安排在主桌';
                if ($reason) { $problems[] = ['id' => $gid, 'name' => $g['name'], 'reason' => $reason]; continue; }
                $need += seats_guest_seatable($g);
                $baby += seats_guest_baby($g);
            }
            if ($problems) seats_abort($db, '已選名單中有賓客目前不能加入，請移出後再確認', 409, ['problems' => $problems]);

            $capacity = (int)$tableRow['capacity'];
            $load = seats_table_load($db, $wid, $tid);
            $effectiveFilled = $load['filled'] + babySeatPenalty($load['baby'] + $baby);
            if ($effectiveFilled + $need > $capacity) {
                $remainNow = $capacity - $load['filled'] - babySeatPenalty($load['baby']);
                $required  = $need + babySeatPenalty($load['baby'] + $baby) - babySeatPenalty($load['baby']);
                seats_abort($db, "此桌目前剩 {$remainNow} 位，已選名單需要 {$required} 位，座位不足", 409,
                    ['remaining' => $remainNow, 'required' => $required]);
            }

            $in = implode(',', array_fill(0, count($ids), '?'));
            $up = $db->prepare("UPDATE guests SET table_id=? WHERE wedding_id=? AND table_id IS NULL AND id IN ($in)");
            $up->execute([$tid, $wid, ...$ids]);
            if ($up->rowCount() !== count($ids)) seats_abort($db, '座位資料剛被變更，請重新整理後再試', 409);
            $db->commit();
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            wedding_log('SEATS_BULK_ASSIGN', $e);
            jsonErr('座位資料剛被變更，請重新整理後再試', 409);
        }
        jsonOk(['assigned' => count($ids)]);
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

        // N5（2026-10-21）：改為交易＋先鎖主桌、再鎖賓客，避免與多選指定同時超過主桌容量；規則不變
        try {
            $db->beginTransaction();
            $headTable = $db->prepare("SELECT id, capacity FROM tables_setup WHERE wedding_id=? AND is_head_table=1 FOR UPDATE");
            $headTable->execute([$wid]);
            $headTableRow = $headTable->fetch();
            if (!$headTableRow) seats_abort($db, '尚未設定主桌');

            $guests = seats_lock_guests($db, $wid, [$gid]);
            $guestRow = $guests[$gid] ?? null;
            if (!$guestRow) seats_abort($db, '找不到這位賓客', 404);
            $headcount = (int)$guestRow['headcount'];
            if ($count > $headcount) seats_abort($db, "這筆賓客人數只有 {$headcount} 人，不能指定 {$count} 人坐主桌");

            // 主桌目前已用的人數（不含這筆賓客自己原本的指定，待會用新的 count 取代，避免算兩次）
            $used = $db->prepare("SELECT COALESCE(SUM(head_table_count),0) FROM guests WHERE wedding_id=? AND id<>?");
            $used->execute([$wid, $gid]);
            $usedOthers = (int)$used->fetchColumn();

            if (2 + $usedOthers + $count > (int)$headTableRow['capacity']) {
                $remaining = max(0, (int)$headTableRow['capacity'] - 2 - $usedOthers);
                seats_abort($db, "主桌剩餘位置不足（還可容納 {$remaining} 人）");
            }

            $db->prepare("UPDATE guests SET head_table_count=? WHERE id=? AND wedding_id=?")->execute([$count, $gid, $wid]);
            $db->commit();
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            wedding_log('SEATS_HEAD_ASSIGN', $e);
            jsonErr('座位資料剛被變更，請重新整理後再試', 409);
        }
        jsonOk(['head_table_count' => $count, 'seatable_headcount' => $headcount - $count]);
    }

    // N5（2026-10-21）：多選一次指定主桌（只限最高權限）。items＝[{guest_id, count}]，count 為這筆坐主桌的人數（1～該筆人數）。
    // 整批成功或整批不做：任一位已指定過主桌、狀態不符、人數不合，或合計超過主桌容量（新郎新娘固定 2 位＋所有主桌人數），就整批不寫。
    if ($action === 'bulk_head_assign') {
        requireAdminApi();
        $items = $body['items'] ?? [];
        if (!is_array($items) || !$items) jsonErr('沒有選取任何賓客');
        if (count($items) > 200) jsonErr('一次最多指定 200 組');
        $counts = [];
        foreach ($items as $it) {
            $gid = (int)($it['guest_id'] ?? 0);
            $cnt = (int)($it['count'] ?? 0);
            if ($gid <= 0) jsonErr('資料不完整');
            if (isset($counts[$gid])) jsonErr('同一位賓客重複出現');
            $counts[$gid] = $cnt;
        }
        $ids = array_keys($counts);

        try {
            $db->beginTransaction();
            $headTable = $db->prepare("SELECT id, capacity FROM tables_setup WHERE wedding_id=? AND is_head_table=1 FOR UPDATE");
            $headTable->execute([$wid]);
            $headTableRow = $headTable->fetch();
            if (!$headTableRow) seats_abort($db, '尚未設定主桌');
            $guests = seats_lock_guests($db, $wid, $ids);

            $problems = [];
            $need = 0;
            foreach ($ids as $gid) {
                $g = $guests[$gid] ?? null;
                if (!$g) { $problems[] = ['id' => $gid, 'name' => '', 'reason' => '找不到這位賓客']; continue; }
                $cnt = $counts[$gid];
                $reason = null;
                if ((int)$g['head_table_count'] !== 0)                         $reason = '已經指定過主桌';
                elseif (!in_array($g['rsvp_status'], ['confirmed', 'pending'], true)) $reason = '回覆狀態不能安排';
                elseif ($cnt < 1 || $cnt > (int)$g['headcount'])               $reason = '坐主桌人數需在 1～' . (int)$g['headcount'] . ' 人之間';
                if ($reason) { $problems[] = ['id' => $gid, 'name' => $g['name'], 'reason' => $reason]; continue; }
                $need += $cnt;
            }
            if ($problems) seats_abort($db, '已選名單中有賓客目前不能指定，請修正或移出後再確認', 409, ['problems' => $problems]);

            $used = $db->prepare("SELECT COALESCE(SUM(head_table_count),0) FROM guests WHERE wedding_id=?");
            $used->execute([$wid]);
            $remainNow = (int)$headTableRow['capacity'] - 2 - (int)$used->fetchColumn();
            if ($need > $remainNow) {
                seats_abort($db, "主桌目前剩 " . max(0, $remainNow) . " 位，已選名單需要 {$need} 位，座位不足", 409,
                    ['remaining' => max(0, $remainNow), 'required' => $need]);
            }

            $up = $db->prepare("UPDATE guests SET head_table_count=? WHERE id=? AND wedding_id=? AND head_table_count=0");
            foreach ($ids as $gid) {
                $up->execute([$counts[$gid], $gid, $wid]);
                if ($up->rowCount() !== 1) seats_abort($db, '座位資料剛被變更，請重新整理後再試', 409);
            }
            $db->commit();
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            wedding_log('SEATS_BULK_HEAD', $e);
            jsonErr('座位資料剛被變更，請重新整理後再試', 409);
        }
        jsonOk(['assigned' => count($ids)]);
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
