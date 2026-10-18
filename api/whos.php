<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requireAdminApi(); // 關係分類（跟誰有關／關係類別）是結構設定，跟桌次一樣只有最高權限能新增／改名／刪除；
                    // 一般有編輯權限的人只能在既有分類裡幫賓客「選用」，不能動分類結構本身，
                    // 所以這個 API 包含讀取都一律限最高權限，避免有人直接打網址繞過頁面
$db  = getDB();
$wid = currentWeddingId();

// GET：讀取整棵分類樹，每個項目附上目前有幾位賓客使用中（給畫面上的小灰底數字，以及刪除前判斷用）
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = $db->query("SELECT id, types, main_id FROM whos ORDER BY main_id, sort_order")->fetchAll();
    $byParent = [];
    foreach ($rows as $r) {
        $parent = (int)($r['main_id'] ?? 0);
        $byParent[$parent][] = $r;
    }

    $countStmt = $db->prepare("SELECT relation_type_id, COUNT(*) AS c FROM guests WHERE wedding_id = ? AND relation_type_id IS NOT NULL GROUP BY relation_type_id");
    $countStmt->execute([$wid]);
    $usageByLeaf = [];
    foreach ($countStmt->fetchAll() as $row) {
        $usageByLeaf[(int)$row['relation_type_id']] = (int)$row['c'];
    }

    $tree = [];
    foreach (($byParent[0] ?? []) as $top) {
        $topId = (int)$top['id'];
        $children = [];
        $topUsage = 0;
        foreach (($byParent[$topId] ?? []) as $child) {
            $childId = (int)$child['id'];
            $childUsage = $usageByLeaf[$childId] ?? 0;
            $topUsage += $childUsage;
            $children[] = ['id' => $childId, 'label' => $child['types'], 'usage' => $childUsage];
        }
        $tree[] = ['id' => $topId, 'label' => $top['types'], 'usage' => $topUsage, 'children' => $children];
    }
    jsonOk($tree);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $body['action'] ?? '';

    if ($action === 'reorder_top') {
        $ids = sanitizeIdList($body['ids'] ?? []);
        if (!$ids) jsonErr('沒有順序資料');

        $existing = $db->query("SELECT id FROM whos WHERE main_id=0")->fetchAll(PDO::FETCH_COLUMN);
        $existingIds = array_map('intval', $existing);
        sort($existingIds);
        $sortedIds = $ids;
        sort($sortedIds);
        if ($existingIds !== $sortedIds) jsonErr('分類清單不一致，請重新整理頁面後再試一次');

        $stmt = $db->prepare("UPDATE whos SET sort_order=? WHERE id=?");
        $order = 10;
        foreach ($ids as $id) {
            $stmt->execute([$order, $id]);
            $order += 10;
        }
        jsonOk();
    }

    if ($action === 'reorder_child') {
        $parentId = (int)($body['parent_id'] ?? 0);
        $ids = sanitizeIdList($body['ids'] ?? []);
        if (!$parentId) jsonErr('缺少上層分類');
        if (!$ids) jsonErr('沒有順序資料');

        $p = $db->prepare("SELECT id FROM whos WHERE id=? AND main_id=0");
        $p->execute([$parentId]);
        if (!$p->fetchColumn()) jsonErr('找不到這個上層分類', 404);

        $existing = $db->prepare("SELECT id FROM whos WHERE main_id=?");
        $existing->execute([$parentId]);
        $existingIds = array_map('intval', $existing->fetchAll(PDO::FETCH_COLUMN));
        sort($existingIds);
        $sortedIds = $ids;
        sort($sortedIds);
        if ($existingIds !== $sortedIds) jsonErr('分類清單不一致，請重新整理頁面後再試一次');

        $stmt = $db->prepare("UPDATE whos SET sort_order=? WHERE id=?");
        $order = 10;
        foreach ($ids as $id) {
            $stmt->execute([$order, $id]);
            $order += 10;
        }
        jsonOk();
    }

    if ($action === 'create_top') {
        $name = trim($body['name'] ?? '');
        if (!$name) jsonErr('名稱不得為空');
        // 新分類排在最後面（目前最大 sort_order + 10），不會因為欄位預設值 0 而跑到最前面
        $maxOrder = (int)$db->query("SELECT COALESCE(MAX(sort_order),0) FROM whos WHERE main_id=0")->fetchColumn();
        $stmt = $db->prepare("INSERT INTO whos (types, main_id, sort_order) VALUES (?, 0, ?)");
        $stmt->execute([$name, $maxOrder + 10]);
        jsonOk(['id' => (int)$db->lastInsertId()]);
    }

    if ($action === 'create_child') {
        $parentId = (int)($body['parent_id'] ?? 0);
        $name     = trim($body['name'] ?? '');
        if (!$parentId) jsonErr('缺少上層分類');
        if (!$name) jsonErr('名稱不得為空');

        $p = $db->prepare("SELECT id FROM whos WHERE id=? AND main_id=0");
        $p->execute([$parentId]);
        if (!$p->fetchColumn()) jsonErr('找不到這個上層分類', 404);

        // 新子分類排在最後面（目前最大 sort_order + 10）
        $mo = $db->prepare("SELECT COALESCE(MAX(sort_order),0) FROM whos WHERE main_id=?");
        $mo->execute([$parentId]);
        $maxOrder = (int)$mo->fetchColumn();
        $stmt = $db->prepare("INSERT INTO whos (types, main_id, sort_order) VALUES (?, ?, ?)");
        $stmt->execute([$name, $parentId, $maxOrder + 10]);
        jsonOk(['id' => (int)$db->lastInsertId()]);
    }

    if ($action === 'rename') {
        $id   = (int)($body['id'] ?? 0);
        $name = trim($body['name'] ?? '');
        if (!$id) jsonErr('缺少 ID');
        if (!$name) jsonErr('名稱不得為空');
        $db->prepare("UPDATE whos SET types=? WHERE id=?")->execute([$name, $id]);
        jsonOk();
    }

    if ($action === 'delete') {
        $id = (int)($body['id'] ?? 0);
        if (!$id) jsonErr('缺少 ID');

        $row = $db->prepare("SELECT id, types, main_id FROM whos WHERE id=?");
        $row->execute([$id]);
        $row = $row->fetch();
        if (!$row) jsonErr('找不到這個分類', 404);

        if ((int)$row['main_id'] === 0) {
            // 頂層分類：連同底下所有子項一起檢查有沒有賓客在用，沒有就整組（頂層＋子項）一起刪除
            $kids = $db->prepare("SELECT id, types FROM whos WHERE main_id=?");
            $kids->execute([$id]);
            $kids = $kids->fetchAll();
            $kidIds = array_map(fn($k) => (int)$k['id'], $kids);
            $checkIds = array_merge([$id], $kidIds);

            $placeholders = implode(',', array_fill(0, count($checkIds), '?'));
            $g = $db->prepare("SELECT id, name, relation_type_id FROM guests WHERE wedding_id=? AND relation_type_id IN ($placeholders) ORDER BY name");
            $g->execute(array_merge([$wid], $checkIds));
            $usedGuests = $g->fetchAll();

            if ($usedGuests) {
                $labelMap = [$id => $row['types']];
                foreach ($kids as $k) $labelMap[(int)$k['id']] = $k['types'];
                $byChild = [];
                foreach ($usedGuests as $gu) {
                    $cid = (int)$gu['relation_type_id'];
                    $byChild[$cid][] = ['id' => (int)$gu['id'], 'name' => $gu['name']];
                }
                $blocked = [];
                foreach ($byChild as $cid => $guestList) {
                    $blocked[] = ['id' => $cid, 'label' => $labelMap[$cid] ?? '（未知分類）', 'guests' => $guestList];
                }
                jsonErr('還有賓客使用這個分類，請先修改後再刪除', 409, ['blocked' => $blocked]);
            }

            if ($kidIds) {
                $db->prepare("DELETE FROM whos WHERE main_id=?")->execute([$id]);
            }
            $db->prepare("DELETE FROM whos WHERE id=?")->execute([$id]);
            jsonOk(['cascaded' => count($kidIds)]);
        } else {
            // 子分類（關係類別）：只檢查自己有沒有賓客在用
            $g = $db->prepare("SELECT id, name FROM guests WHERE wedding_id=? AND relation_type_id=? ORDER BY name");
            $g->execute([$wid, $id]);
            $usedGuests = $g->fetchAll();

            if ($usedGuests) {
                $guestList = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], $usedGuests);
                jsonErr('還有賓客使用這個分類，請先修改後再刪除', 409, ['blocked' => [
                    ['id' => $id, 'label' => $row['types'], 'guests' => $guestList]
                ]]);
            }

            $db->prepare("DELETE FROM whos WHERE id=?")->execute([$id]);
            jsonOk();
        }
    }

    jsonErr('未知操作');
}
