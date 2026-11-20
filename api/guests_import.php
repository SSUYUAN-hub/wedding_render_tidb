<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cakes.php';
requireLogin();
requirePermissionApi('guests');
$db  = getDB();
$wid = currentWeddingId();

// GET：讀取跟誰有關／關係類別 分類樹（給匯入預覽頁的下拉選單用）
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['whos_tree'])) {
    $rows = $db->query("SELECT id, types, main_id FROM whos ORDER BY main_id, id")->fetchAll();
    $byParent = [];
    foreach ($rows as $r) {
        $parent = (int)($r['main_id'] ?? 0);
        $byParent[$parent][] = $r;
    }
    $tree = [];
    foreach (($byParent[0] ?? []) as $top) {
        $children = [];
        foreach (($byParent[(int)$top['id']] ?? []) as $child) {
            $children[] = ['id' => (int)$child['id'], 'label' => $child['types']];
        }
        $tree[] = ['id' => (int)$top['id'], 'label' => $top['types'], 'children' => $children];
    }
    jsonOk($tree);
}

// G22：匯入預覽用，各關係新增時的預設喜餅盒數（'0'＝未分類）
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['cake_rules'])) {
    jsonOk(['effective' => cake_rule_effective($db, $wid), 'can_edit' => cake_can_edit()]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $body['action'] ?? 'import';

    // 比對姓名是否已經存在賓客資料庫（匯入預覽階段用，避免重複建立同一個人）
    if ($action === 'check_duplicates') {
        $names = array_values(array_filter(array_map('trim', $body['names'] ?? [])));
        $result = [];
        if ($names) {
            $in = implode(',', array_fill(0, count($names), '?'));
            $stmt = $db->prepare("SELECT g.id, g.name, g.phone, g.headcount, g.rsvp_status, g.checked_in, g.checked_in_at, g.note, g.not_in_list, g.created_at, t.name AS table_name
                FROM guests g LEFT JOIN tables_setup t ON t.id = g.table_id
                WHERE g.wedding_id = ? AND g.name IN ($in)");
            $stmt->execute(array_merge([$wid], $names));
            foreach ($stmt->fetchAll() as $r) {
                $result[$r['name']][] = [
                    'id'            => (int)$r['id'],
                    'phone'         => $r['phone'],
                    'headcount'     => (int)$r['headcount'],
                    'rsvp_status'   => $r['rsvp_status'],
                    'checked_in'    => (int)$r['checked_in'],
                    'checked_in_at' => $r['checked_in_at'],
                    'note'          => $r['note'],
                    'not_in_list'   => (int)$r['not_in_list'],
                    'created_at'    => $r['created_at'],
                    'table_name'    => $r['table_name'],
                ];
            }
        }
        jsonOk($result);
    }

    // 確認匯入
    if ($action === 'import') {
        $rows = $body['rows'] ?? [];
        if (!is_array($rows) || !count($rows)) jsonErr('沒有要匯入的資料');

        // 驗證 relation_type_id 是否存在，並取出對應的顯示文字
        $leafIds = array_filter(array_unique(array_map(fn($r) => (int)($r['relation_type_id'] ?? 0), $rows)));
        $labelMap = [];
        if ($leafIds) {
            $in = implode(',', array_fill(0, count($leafIds), '?'));
            $stmt = $db->prepare("SELECT w2.id, w1.types AS parent_label, w2.types AS leaf_label
                FROM whos w2 LEFT JOIN whos w1 ON w1.id = w2.main_id
                WHERE w2.id IN ($in)");
            $stmt->execute(array_values($leafIds));
            foreach ($stmt->fetchAll() as $r) {
                $labelMap[(int)$r['id']] = ($r['parent_label'] ? $r['parent_label'] . '的' : '') . $r['leaf_label'];
            }
        }

        // G22：第 7 欄「喜餅盒數」。留白＝依關係預設盒數；有填值需喜餅管理編輯權限，全部先驗證再寫入
        $cakeByRow = [];
        foreach ($rows as $i => $r) {
            if ((int)($r['apply_to_id'] ?? 0)) continue;   // 套用到既有賓客不改喜餅設定
            $raw = $r['cake_boxes'] ?? '';
            if ($raw === null || $raw === '') continue;
            $raw = is_int($raw) ? $raw : trim((string)$raw);
            if ($raw === '') continue;
            if (!cake_can_edit()) jsonErr('匯入檔有填「喜餅盒數」，需要喜餅管理的編輯權限；請把該欄留白後再匯入（會依關係預設盒數設定）', 403);
            try { $cakeByRow[$i] = cake_number($raw); }
            catch (CakeError $e) { jsonErr('第 ' . ($i + 1) . ' 筆「' . trim((string)($r['name'] ?? '')) . '」的喜餅盒數不是 0 以上的整數'); }
        }

        $ins = $db->prepare("INSERT INTO guests
            (wedding_id, checkin_token, name, phone, headcount, note, relation, relation_type_id, rsvp_status)
            VALUES (?,?,?,?,?,?,?,?,'pending')");
        // 套用到既有資料：只補分類，不動既有的電話／人數／備註等已填寫過的欄位
        $upd = $db->prepare("UPDATE guests SET relation_type_id=?, relation=?, not_in_list=0 WHERE id=? AND wedding_id=?");

        $inserted = 0;
        $applied  = 0;
        $db->beginTransaction();
        try {
        foreach ($rows as $i => $r) {
            $relTypeId = (int)($r['relation_type_id'] ?? 0) ?: null;
            $relText   = $relTypeId && isset($labelMap[$relTypeId]) ? $labelMap[$relTypeId] : '';

            $applyToId = (int)($r['apply_to_id'] ?? 0);
            if ($applyToId) {
                $upd->execute([$relTypeId, $relText, $applyToId, $wid]);
                $applied++;
                continue;
            }

            $name = trim($r['name'] ?? '');
            if (!$name) continue;
            $phone     = trim($r['phone'] ?? '');
            $headcount = max(1, (int)($r['headcount'] ?? 1));
            $note      = trim($r['note'] ?? '');
            $checkinToken = bin2hex(random_bytes(10));
            $ins->execute([$wid, $checkinToken, $name, $phone, $headcount, $note, $relText, $relTypeId]);
            cake_default_for_new_guest($db, $wid, (int)$db->lastInsertId(), currentUser(), $cakeByRow[$i] ?? null, 'import');
            $inserted++;
        }
        $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        jsonOk(['inserted' => $inserted, 'applied' => $applied]);
    }

    jsonErr('未知操作');
}

jsonErr('未知操作');
