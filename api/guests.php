<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermissionApi('guests');
$db  = getDB();
$wid = currentWeddingId();

// 依 relation_type_id（whos 表分類 leaf id）組出顯示文字，例如「女方-媽媽的親友」
function buildRelationText(PDO $db, ?int $relationTypeId): string {
    if (!$relationTypeId) return '';
    $stmt = $db->prepare("SELECT w2.types AS leaf, w1.types AS parent FROM whos w2 LEFT JOIN whos w1 ON w1.id = w2.main_id WHERE w2.id = ?");
    $stmt->execute([$relationTypeId]);
    $row = $stmt->fetch();
    if (!$row) return '';
    return ($row['parent'] ?? '') . '的' . ($row['leaf'] ?? '');
}

// 賓客名單排序：依「關係」欄位的讀音排序，跟「關係分類管理」頁面拖曳出來的順序是分開的
// 兩套邏輯——那邊是方便使用者檢查分類有沒有漏填/打錯用的，這邊才是賓客總覽預設要用的順序。
// 關係欄位格式是「跟誰有關的關係類別」，「跟誰有關」如果有用「-」命名（例如「男方-新郎」），
// 會再拆成前後兩段；不管使用者怎麼命名分類，一律拆成三段依序比對第一個字的讀音：
// 第一段開頭字 → 第二段開頭字（沒有「-」就當空的）→ 關係類別開頭字。
// 讀音順序本身沒辦法用純 PHP 算，借用資料庫內建的中文讀音排序規則（gbk_chinese_ci，
// 實測結果等同拼音字母順序）查出每個字的先後順序，排序賓客陣列這個動作則是在 PHP 這邊做，
// 不是整個丟給 SQL 的 ORDER BY。沒有填關係分類的賓客統一排到最後面。
function sortGuestsByRelationPhonetic(PDO $db, array $rows): array {
    $firstChar = function (?string $s): string {
        $s = trim((string)$s);
        if ($s === '') return '';
        return mb_substr($s, 0, 1, 'UTF-8');
    };

    // 先把每一筆賓客拆成三段文字，蒐集所有出現過的「開頭字」
    $segs = [];
    $charsNeeded = [];
    foreach ($rows as $i => $row) {
        $leafTypes = $row['leaf_types'] ?? null;
        if ($leafTypes === null || $leafTypes === '') {
            $segs[$i] = null; // 沒有關係分類，之後排最後面
            continue;
        }
        $topTypes = (string)($row['top_types'] ?? '');
        $dashPos  = strpos($topTypes, '-');
        if ($dashPos === false) {
            $seg1 = $topTypes;
            $seg2 = '';
        } else {
            $seg1 = substr($topTypes, 0, $dashPos);
            $seg2 = substr($topTypes, $dashPos + 1);
        }
        $c1 = $firstChar($seg1);
        $c2 = $firstChar($seg2);
        $c3 = $firstChar($leafTypes);
        $segs[$i] = [$c1, $c2, $c3];
        foreach ([$c1, $c2, $c3] as $c) {
            if ($c !== '') $charsNeeded[$c] = true;
        }
    }

    // 查出這些字依讀音排序後的先後順序，建立「字 → 排名」對照表
    $charRank = [];
    $chars = array_keys($charsNeeded);
    if ($chars) {
        $selects = [];
        $params  = [];
        foreach ($chars as $c) {
            $selects[] = 'SELECT ? AS ch';
            $params[]  = $c;
        }
        $sql = 'SELECT ch FROM (' . implode(' UNION ALL ', $selects) . ') t
                ORDER BY (CONVERT(ch USING gbk) IS NULL), CONVERT(ch USING gbk) COLLATE gbk_chinese_ci, ch';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rank = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ch) {
            $charRank[$ch] = $rank++;
        }
    }

    $rankOf = function (string $c) use ($charRank): int {
        if ($c === '') return -1; // 這一段是空的（分類名稱沒有「-」），排在有字的前面
        return $charRank[$c] ?? PHP_INT_MAX - 1;
    };

    // 把每一筆資料跟它的排序鍵綁在一起再排序，排序完再拆開還原成原本的賓客陣列，
    // 避免 usort 的比對函式裡沒辦法直接知道是原本陣列中的哪一筆
    $paired = [];
    foreach ($rows as $i => $row) {
        $seg = $segs[$i];
        $key = $seg === null
            ? [1, 0, 0, 0] // 沒有關係分類，排最後
            : [0, $rankOf($seg[0]), $rankOf($seg[1]), $rankOf($seg[2])];
        $paired[] = ['key' => $key, 'row' => $row];
    }

    // usort 從 PHP 8 起是穩定排序，比對結果相同的話會維持原本（依回覆時間新到舊）的順序
    usort($paired, function ($a, $b) {
        return $a['key'] <=> $b['key'];
    });

    return array_map(function ($p) { return $p['row']; }, $paired);
}

// GET：查詢列表
if ($_SERVER['REQUEST_METHOD'] === 'GET') {

    // 統計數字（總邀請／確認出席／待回覆／預計出席人數），給前端在新增・編輯・刪除・多選刪除後即時刷新用
    // 一律算「整場婚禮全部賓客」，不受目前畫面上的搜尋/篩選影響
    if (isset($_GET['stats'])) {
        $stats = $db->prepare("
            SELECT COUNT(*) AS total,
                   SUM(rsvp_status='confirmed') AS confirmed,
                   SUM(rsvp_status='pending')   AS pending
            FROM guests WHERE wedding_id = ?
        ");
        $stats->execute([$wid]);
        $s = $stats->fetch();

        $headStmt = $db->prepare("SELECT COALESCE(SUM(headcount),0) FROM guests WHERE wedding_id=? AND rsvp_status='confirmed'");
        $headStmt->execute([$wid]);
        $headcount = (int)$headStmt->fetchColumn();

        jsonOk([
            'total'     => (int)($s['total'] ?? 0),
            'confirmed' => (int)($s['confirmed'] ?? 0),
            'pending'   => (int)($s['pending'] ?? 0),
            'headcount' => $headcount,
        ]);
    }

    // 目前這場婚禮的賓客「人數」欄位實際出現過的數字（給篩選選單用，不會列出沒人填的人數）
    if (isset($_GET['headcounts'])) {
        $stmt = $db->prepare("SELECT DISTINCT headcount FROM guests WHERE wedding_id = ? ORDER BY headcount");
        $stmt->execute([$wid]);
        jsonOk(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    // 依 ID 查單一賓客（供座位安排頁「加入桌位」確認視窗使用）
    if (isset($_GET['id'])) {
        $gid = (int)$_GET['id'];
        $stmt = $db->prepare("SELECT g.*, t.name AS table_name, (g.headcount - g.head_table_count) AS seatable_headcount
            FROM guests g
            LEFT JOIN tables_setup t ON t.id = g.table_id
            WHERE g.id = ? AND g.wedding_id = ?");
        $stmt->execute([$gid, $wid]);
        $row = $stmt->fetch();
        if (!$row) jsonErr('找不到這位賓客', 404);
        jsonOk($row);
    }

    $q    = '%' . trim($_GET['q'] ?? '') . '%';
    $main = $_GET['main'] ?? '';   // 篩選主分類：status／table／relation／headcount（空字串＝不篩選）
    $sub  = $_GET['sub']  ?? '';   // 次分類的值
    $sub2 = $_GET['sub2'] ?? '';   // 關係專用的第三層（關係類別），留空代表「這個跟誰有關底下全部」

    // 排序統一依「關係」分類排序：先依「跟誰有關」建立的順序，再依底下「關係類別」建立的順序
    // （跟分類管理頁面、下拉選單用的 ORDER BY main_id, sort_order 是同一套順序，使用者可以拖曳調整），沒有分類的賓客排最後；
    // 同一個關係類別裡維持原本的新增時間排序
    $sql = "SELECT g.*, t.name AS table_name, leaf.types AS leaf_types, top.types AS top_types
            FROM guests g
            LEFT JOIN tables_setup t ON t.id = g.table_id
            LEFT JOIN whos leaf ON leaf.id = g.relation_type_id
            LEFT JOIN whos top  ON top.id = leaf.main_id
            WHERE g.wedding_id = ?
              AND g.name LIKE ?";
    $params = [$wid, $q];

    if ($main === 'status' && $sub !== '') {
        $sql .= " AND g.rsvp_status = ?";
        $params[] = $sub;
    } elseif ($main === 'table' && $sub !== '') {
        if ($sub === 'none') {
            $sql .= " AND g.table_id IS NULL";
        } else {
            $sql .= " AND g.table_id = ?";
            $params[] = (int)$sub;
        }
    } elseif ($main === 'relation' && $sub !== '') {
        if ($sub2 !== '') {
            $sql .= " AND g.relation_type_id = ?";
            $params[] = (int)$sub2;
        } else {
            $sql .= " AND g.relation_type_id IN (SELECT id FROM whos WHERE main_id = ?)";
            $params[] = (int)$sub;
        }
    } elseif ($main === 'headcount' && $sub !== '') {
        $sql .= " AND g.headcount = ?";
        $params[] = (int)$sub;
    }

    // 排序改成依「關係」欄位讀音排序（見 sortGuestsByRelationPhonetic），
    // 這裡先依回覆時間排一個基準順序，同一組關係的賓客會維持「新到舊」
    $sql .= " ORDER BY g.created_at DESC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = sortGuestsByRelationPhonetic($db, $stmt->fetchAll());
    foreach ($rows as &$r) { unset($r['leaf_types'], $r['top_types']); }
    unset($r);
    jsonOk($rows);
}

// POST：建立 / 更新 / 刪除
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $body['action'] ?? '';

    if ($action === 'create') {
        $name = trim($body['name'] ?? '');
        if (!$name) jsonErr('姓名不得為空');

        $headcount = max(1, (int)($body['headcount'] ?? 1));
        $meal      = in_array($body['meal_pref'] ?? 'normal', ['normal','vegetarian','mixed'], true) ? $body['meal_pref'] : 'normal';
        $meatCount = $meal === 'mixed' ? (int)($body['meat_count'] ?? 0) : 0;
        $vegCount  = $meal === 'mixed' ? (int)($body['veg_count']  ?? 0) : 0;
        if ($meal === 'mixed' && ($meatCount + $vegCount) !== $headcount) {
            jsonErr('葷食和素食人數合計須等於出席人數（'.$headcount.' 人）');
        }
        $babySeat      = !empty($body['baby_seat']) ? 1 : 0;
        $babySeatCount = $babySeat ? max(1, (int)($body['baby_seat_count'] ?? 1)) : 0;
        $mailInvite    = !empty($body['mail_invite']) ? 1 : 0;
        $mailRecipient = $mailInvite ? trim($body['mail_recipient'] ?? '') : '';
        $mailAddress   = $mailInvite ? trim($body['mail_address']   ?? '') : '';
        if ($mailInvite && (!$mailRecipient || !$mailAddress)) {
            jsonErr('請填寫紙本喜帖的收件人與寄送地址');
        }
        $eventType = in_array($body['event_type'] ?? 'dinner', ['full','dinner'], true) ? $body['event_type'] : 'dinner';
        $checkinToken = bin2hex(random_bytes(10));
        $relationTypeId = !empty($body['relation_type_id']) ? (int)$body['relation_type_id'] : null;
        $relationText   = buildRelationText($db, $relationTypeId);

        $stmt = $db->prepare("INSERT INTO guests
            (wedding_id, checkin_token, name, table_id, relation, relation_type_id, rsvp_status, phone, note, headcount, event_type, meal_pref, meat_count, veg_count, baby_seat, baby_seat_count, mail_invite, mail_recipient, mail_address)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->execute([
            $wid, $checkinToken, $name,
            $body['table_id'] ?: null,
            $relationText,
            $relationTypeId,
            $body['rsvp_status'] ?? 'pending',
            $body['phone'] ?? '',
            $body['note']  ?? '',
            $headcount, $eventType, $meal, $meatCount, $vegCount,
            $babySeat, $babySeatCount, $mailInvite, $mailRecipient, $mailAddress,
        ]);
        jsonOk(['id' => $db->lastInsertId()]);
    }

    if ($action === 'update') {
        requireEditApi();
        $id   = (int)($body['id'] ?? 0);
        if (!$id) jsonErr('缺少 ID');

        // 若只傳 rsvp_status（RSVP 頁面快速更新）
        if (($body['name'] ?? '') === '__keep__') {
            $stmt = $db->prepare("UPDATE guests SET rsvp_status=? WHERE id=? AND wedding_id=?");
            $stmt->execute([$body['rsvp_status'] ?? 'pending', $id, $wid]);
            jsonOk();
        }

        $name = trim($body['name'] ?? '');
        if (!$name) jsonErr('姓名不得為空');

        $headcount = max(1, (int)($body['headcount'] ?? 1));
        $meal      = in_array($body['meal_pref'] ?? 'normal', ['normal','vegetarian','mixed'], true) ? $body['meal_pref'] : 'normal';
        $meatCount = $meal === 'mixed' ? (int)($body['meat_count'] ?? 0) : 0;
        $vegCount  = $meal === 'mixed' ? (int)($body['veg_count']  ?? 0) : 0;
        if ($meal === 'mixed' && ($meatCount + $vegCount) !== $headcount) {
            jsonErr('葷食和素食人數合計須等於出席人數（'.$headcount.' 人）');
        }
        $babySeat      = !empty($body['baby_seat']) ? 1 : 0;
        $babySeatCount = $babySeat ? max(1, (int)($body['baby_seat_count'] ?? 1)) : 0;
        $mailInvite    = !empty($body['mail_invite']) ? 1 : 0;
        $mailRecipient = $mailInvite ? trim($body['mail_recipient'] ?? '') : '';
        $mailAddress   = $mailInvite ? trim($body['mail_address']   ?? '') : '';
        if ($mailInvite && (!$mailRecipient || !$mailAddress)) {
            jsonErr('請填寫紙本喜帖的收件人與寄送地址');
        }
        $eventType = in_array($body['event_type'] ?? 'dinner', ['full','dinner'], true) ? $body['event_type'] : 'dinner';
        $relationTypeId = !empty($body['relation_type_id']) ? (int)$body['relation_type_id'] : null;
        $relationText   = buildRelationText($db, $relationTypeId);

        $stmt = $db->prepare("UPDATE guests
            SET name=?, table_id=?, relation=?, relation_type_id=?, rsvp_status=?, phone=?, note=?, headcount=?, event_type=?, meal_pref=?, meat_count=?, veg_count=?, baby_seat=?, baby_seat_count=?, mail_invite=?, mail_recipient=?, mail_address=?
            WHERE id=? AND wedding_id=?");
        $stmt->execute([
            $name,
            $body['table_id'] ?: null,
            $relationText,
            $relationTypeId,
            $body['rsvp_status'] ?? 'pending',
            $body['phone'] ?? '',
            $body['note']  ?? '',
            $headcount, $eventType, $meal, $meatCount, $vegCount,
            $babySeat, $babySeatCount, $mailInvite, $mailRecipient, $mailAddress,
            $id, $wid,
        ]);
        jsonOk();
    }

    if ($action === 'update_mail_status') {
        requireEditApi();
        $id = (int)($body['id'] ?? 0);
        if (!$id) jsonErr('缺少 ID');
        $status = $body['mail_status'] ?? '';
        if (!in_array($status, ['none','sent','hand'], true)) jsonErr('狀態不正確');

        $stmt = $db->prepare("UPDATE guests SET mail_status=?, mail_status_updated_at=NOW() WHERE id=? AND wedding_id=?");
        $stmt->execute([$status, $id, $wid]);

        $stmt2 = $db->prepare("SELECT mail_status_updated_at FROM guests WHERE id=? AND wedding_id=?");
        $stmt2->execute([$id, $wid]);
        $row = $stmt2->fetch();
        jsonOk(['updated_at' => $row ? date('m/d H:i', strtotime($row['mail_status_updated_at'])) : '']);
    }

    // 局部更新：只改「關係」欄位（跟誰有關／關係類別），其他賓客資料完全不動，
    // 給「關係分類管理」頁面裡點賓客姓名快速修改用，避免動到 update 那個全欄位覆蓋的動作
    if ($action === 'update_relation') {
        requireEditApi();
        $id = (int)($body['id'] ?? 0);
        if (!$id) jsonErr('缺少 ID');
        $relationTypeId = !empty($body['relation_type_id']) ? (int)$body['relation_type_id'] : null;
        $relationText   = buildRelationText($db, $relationTypeId);

        $stmt = $db->prepare("UPDATE guests SET relation=?, relation_type_id=? WHERE id=? AND wedding_id=?");
        $stmt->execute([$relationText, $relationTypeId, $id, $wid]);
        if ($stmt->rowCount() === 0) jsonErr('找不到這位賓客', 404);

        jsonOk(['relation' => $relationText, 'relation_type_id' => $relationTypeId]);
    }

    if ($action === 'delete') {
        requireEditApi();
        $id = (int)($body['id'] ?? 0);
        if (!$id) jsonErr('缺少 ID');
        $stmt = $db->prepare("DELETE FROM guests WHERE id=? AND wedding_id=?");
        $stmt->execute([$id, $wid]);
        jsonOk();
    }

    if ($action === 'bulk_delete') {
        requireEditApi();
        $ids = sanitizeIdList($body['ids'] ?? []);
        if (!$ids) jsonErr('沒有選取任何賓客');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("DELETE FROM guests WHERE wedding_id=? AND id IN ($placeholders)");
        $stmt->execute([$wid, ...$ids]);
        jsonOk(['deleted' => $stmt->rowCount()]);
    }

    jsonErr('未知操作');
}
