<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cakes.php';
require_once __DIR__ . '/../includes/guest_log.php';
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


// ===== N2 匹配名單（2026-10-21）=====
// 回覆那筆（不在名單中）合併到預建那筆：預建的姓名／桌次／關係（有的話）／寄送狀態／建立時間為主，
// 回覆內容（報到碼、電話、出席資料、回覆時間、報到狀態）採用回覆那筆；表單填寫的姓名另存 rsvp_name。

// 兩筆資料的版本碼：開啟對照時回傳，確認匹配時重算比對，避免用舊畫面覆蓋期間的修改
function merge_version(array $reply, array $list): string {
    return hash('sha256', json_encode([$reply, $list], JSON_UNESCAPED_UNICODE));
}

// 讀取兩筆（依 id 由小到大；$lock=true 時 FOR UPDATE）
function merge_load(PDO $db, int $wid, int $replyId, int $listId, bool $lock): array {
    $ids = [$replyId, $listId];
    sort($ids);
    $st = $db->prepare("SELECT * FROM guests WHERE wedding_id=? AND id IN (?,?) ORDER BY id" . ($lock ? " FOR UPDATE" : ""));
    $st->execute([$wid, $ids[0], $ids[1]]);
    $rows = [];
    foreach ($st->fetchAll() as $r) $rows[(int)$r['id']] = $r;
    return [$rows[$replyId] ?? null, $rows[$listId] ?? null];
}

// 檢查能否匹配；可以回傳 null，不行回傳錯誤訊息
function merge_check(?array $reply, ?array $list): ?string {
    if (!$reply || !$list) return '找不到賓客資料（可能已被刪除），請重新開啟匹配';
    if ((int)$reply['id'] === (int)$list['id']) return '不能和自己匹配';
    if ((int)$reply['not_in_list'] !== 1) return '這筆回覆已經不是「不在名單中」，不能匹配';
    // G2（2026-10-21）：沒有表單回覆時間的來源（例如由禮金登記新增）不能匹配，避免用預設值覆蓋預建資料
    if (empty($reply['rsvp_replied_at'])) return '這筆不是表單回覆（例如由禮金登記新增），不能匹配；確認後請在編輯視窗移除「不在名單中」標籤';
    if ((int)$list['not_in_list'] !== 0) return '選擇的對象不是預建名單的賓客';
    if ($list['rsvp_status'] !== 'pending') return '選擇的預建賓客已經回覆過，不能匹配';
    if ((int)$list['checked_in'] === 1) return '選擇的預建賓客已經報到，不能匹配';
    if ((int)$list['head_table_count'] > (int)$reply['headcount']) {
        return '預建名單已指定主桌 ' . (int)$list['head_table_count'] . ' 人，超過回覆人數 ' . (int)$reply['headcount'] . ' 人，請先到座位安排調整主桌人數';
    }
    return null;
}

function merge_has_note(?string $n): bool { return trim((string)$n) !== ''; }

// 依規則組出匹配後預建那筆的新內容（對照畫面與實際寫入共用同一套規則）
function merge_build(array $reply, array $list, ?string $noteFinal): array {
    $rn = merge_has_note($reply['note']); $ln = merge_has_note($list['note']);
    if ($rn && $ln)      { $note = (string)$noteFinal; $noteRule = 'admin'; }
    elseif ($rn)         { $note = (string)$reply['note']; $noteRule = 'reply'; }
    elseif ($ln)         { $note = (string)$list['note']; $noteRule = 'list'; }
    else                 { $note = ''; $noteRule = 'empty'; }
    $useReplyRel = empty($list['relation_type_id']) && !empty($reply['relation_type_id']);
    $new = [
        'checkin_token'   => $reply['checkin_token'],
        'rsvp_name'       => $reply['name'] !== $list['name'] ? $reply['name'] : null,
        'phone'           => $reply['phone'],
        'rsvp_status'     => $reply['rsvp_status'],
        'event_type'      => $reply['event_type'],
        'meal_pref'       => $reply['meal_pref'],
        'meat_count'      => $reply['meat_count'],
        'veg_count'       => $reply['veg_count'],
        'headcount'       => $reply['headcount'],
        'baby_seat'       => $reply['baby_seat'],
        'baby_seat_count' => $reply['baby_seat_count'],
        'mail_invite'     => $reply['mail_invite'],
        'mail_recipient'  => $reply['mail_recipient'],
        'mail_address'    => $reply['mail_address'],
        'note'            => $note,
        'relation'        => $useReplyRel ? $reply['relation'] : $list['relation'],
        'relation_type_id'=> $useReplyRel ? $reply['relation_type_id'] : $list['relation_type_id'],
        'rsvp_replied_at' => $reply['rsvp_replied_at'] ?: $reply['created_at'],
        'checked_in'      => $reply['checked_in'],
        'checked_in_at'   => $reply['checked_in_at'],
        'not_in_list'     => 0,
    ];
    return [$new, ['note' => $noteRule, 'relation' => $useReplyRel ? 'reply' : 'list', 'table' => 'list']];
}

// 匹配後桌次人數提醒（只提醒、不阻擋；桌次一律保留預建那筆）
function merge_table_warning(PDO $db, int $wid, array $list, array $new): ?string {
    if (empty($list['table_id'])) return null;
    $st = $db->prepare("SELECT name, capacity FROM tables_setup WHERE id=? AND wedding_id=?");
    $st->execute([(int)$list['table_id'], $wid]);
    $t = $st->fetch();
    if (!$t) return null;
    $ld = $db->prepare("SELECT COALESCE(SUM(headcount - head_table_count),0) AS filled,
            COALESCE(SUM(CASE WHEN baby_seat=1 THEN baby_seat_count ELSE 0 END),0) AS baby
        FROM guests WHERE wedding_id=? AND table_id=? AND id<>?");
    $ld->execute([$wid, (int)$list['table_id'], (int)$list['id']]);
    $r = $ld->fetch();
    $filled = (int)$r['filled'] + (int)$new['headcount'] - (int)$list['head_table_count'];
    $baby   = (int)$r['baby'] + ((int)$new['baby_seat'] === 1 ? (int)$new['baby_seat_count'] : 0);
    $need   = $filled + babySeatPenalty($baby);
    if ($need <= (int)$t['capacity']) return null;
    return '匹配後「' . $t['name'] . '」需 ' . $need . ' 位，超過容量 ' . (int)$t['capacity'] . ' 位，請到座位安排調整';
}

// 對照畫面用的欄位（不含報到碼）
function merge_view(array $g): array {
    $keys = ['id','name','rsvp_name','phone','relation','relation_type_id','table_id','rsvp_status','event_type','meal_pref',
             'meat_count','veg_count','headcount','baby_seat','baby_seat_count','mail_invite','mail_recipient','mail_address',
             'note','created_at','rsvp_replied_at','checked_in','checked_in_at','head_table_count'];
    return array_intersect_key($g, array_flip($keys));
}

// GET：查詢列表
if ($_SERVER['REQUEST_METHOD'] === 'GET') {

    // N3 L1：單一賓客的修改紀錄（只限最高權限；同婚禮）
    if (isset($_GET['logs'])) {
        requireAdminApi();
        $gid = (int)($_GET['guest_id'] ?? 0);
        if (!$gid) jsonErr('缺少 ID');
        $st = $db->prepare("SELECT l.id, l.guest_name, l.source, l.action, l.detail, l.created_at, u.name AS user_name
            FROM guest_logs l LEFT JOIN users u ON u.id = l.user_id
            WHERE l.wedding_id=? AND l.guest_id=? ORDER BY l.created_at DESC, l.id DESC LIMIT 200");
        $st->execute([$wid, $gid]);
        $rows = $st->fetchAll();
        foreach ($rows as &$r) { $r['detail'] = $r['detail'] !== null ? json_decode($r['detail'], true) : null; }
        unset($r);
        jsonOk($rows);
    }

    // N2：匹配名單的候選（預建、待回覆、未報到；可搜姓名／電話／表單填寫姓名）
    if (isset($_GET['merge_candidates'])) {
        requireEditApi();
        $q = trim((string)($_GET['q'] ?? ''));
        $sql = "SELECT g.id, g.name, g.rsvp_name, g.phone, g.relation, g.headcount, g.note, t.name AS table_name
            FROM guests g LEFT JOIN tables_setup t ON t.id = g.table_id AND t.wedding_id = g.wedding_id
            WHERE g.wedding_id=? AND g.not_in_list=0 AND g.rsvp_status='pending' AND g.checked_in=0";
        $params = [$wid];
        if ($q !== '') {
            $sql .= " AND (g.name LIKE ? OR g.phone LIKE ? OR g.rsvp_name LIKE ?)";
            array_push($params, "%$q%", "%$q%", "%$q%");
        }
        $sql .= " ORDER BY g.name, g.id LIMIT 20";
        $st = $db->prepare($sql);
        $st->execute($params);
        jsonOk($st->fetchAll());
    }

    // N2：匹配對照（兩筆資料、規則套用後的結果與版本碼）
    if (isset($_GET['merge_preview'])) {
        requireEditApi();
        $replyId = (int)($_GET['reply_id'] ?? 0);
        $listId  = (int)($_GET['list_id'] ?? 0);
        [$reply, $list] = merge_load($db, $wid, $replyId, $listId, false);
        if ($err = merge_check($reply, $list)) jsonErr($err, 409);
        [$new, $rules] = merge_build($reply, $list, null);
        $tn = null;
        if (!empty($list['table_id'])) {
            $st = $db->prepare("SELECT name FROM tables_setup WHERE id=? AND wedding_id=?");
            $st->execute([(int)$list['table_id'], $wid]);
            $tn = $st->fetchColumn() ?: null;
        }
        jsonOk([
            'reply'      => merge_view($reply),
            'list'       => merge_view($list) + ['table_name' => $tn],
            'result'     => array_diff_key($new, ['checkin_token' => 1]),
            'rules'      => $rules,
            'need_note'  => $rules['note'] === 'admin',
            'warning'    => merge_table_warning($db, $wid, $list, $new),
            'version'    => merge_version($reply, $list),
        ]);
    }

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
              AND (g.name LIKE ? OR g.rsvp_name LIKE ? OR t.name LIKE ?)";   // N2（2026-10-21）：也搜表單填寫的姓名
    $params = [$wid, $q, $q, $q];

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

    // G7 additive AND filters. Legacy main/sub callers above continue to work.
    $filterStatus = (string)($_GET['filter_status'] ?? '');
    $filterTable = (string)($_GET['filter_table'] ?? '');
    $filterTop = (int)($_GET['filter_top'] ?? 0);
    $filterRelation = (int)($_GET['filter_relation'] ?? 0);
    $filterHeadcount = (string)($_GET['filter_headcount'] ?? '');
    if ($filterStatus !== '') { $sql .= ' AND g.rsvp_status = ?'; $params[] = $filterStatus; }
    if ($filterTable === 'none') { $sql .= ' AND g.table_id IS NULL'; }
    elseif ($filterTable !== '') { $sql .= ' AND g.table_id = ?'; $params[] = (int)$filterTable; }
    if ($filterTop > 0) { $sql .= ' AND leaf.main_id = ?'; $params[] = $filterTop; }
    if ($filterRelation > 0) { $sql .= ' AND g.relation_type_id = ?'; $params[] = $filterRelation; }
    if ($filterHeadcount !== '') { $sql .= ' AND g.headcount = ?'; $params[] = (int)$filterHeadcount; }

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
        // G22：新增時指定喜餅盒數（只接受有喜餅編輯權限者；留白或沒有權限＝依關係預設盒數）
        $cakeBoxes = null;
        if (isset($body['cake_boxes']) && $body['cake_boxes'] !== '' && cake_can_edit()) {
            try { $cakeBoxes = cake_number(is_int($body['cake_boxes']) ? $body['cake_boxes'] : (string)$body['cake_boxes']); }
            catch (CakeError $e) { jsonErr('喜餅盒數請輸入 0 以上的整數'); }
        }

        $db->beginTransaction();
        try {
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
        $newId = (int)$db->lastInsertId();
        cake_default_for_new_guest($db, $wid, $newId, currentUser(), $cakeBoxes);
        $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        jsonOk(['id' => $newId]);
    }

    if ($action === 'update') {
        requireEditApi();
        $id   = (int)($body['id'] ?? 0);
        if (!$id) jsonErr('缺少 ID');

        $uid = (int)($_SESSION['user_id'] ?? 0) ?: null;

        // 若只傳 rsvp_status（RSVP 頁面快速更新）
        // N3（2026-10-21）：改在交易內更新；狀態真的有變才寫一筆「改狀態」紀錄。不改回覆時間
        if (($body['name'] ?? '') === '__keep__') {
            $newStatus = $body['rsvp_status'] ?? 'pending';
            if (!in_array($newStatus, ['pending','confirmed','declined'], true)) jsonErr('狀態不正確');
            $db->beginTransaction();
            try {
                $o = $db->prepare("SELECT id, name, rsvp_status FROM guests WHERE id=? AND wedding_id=? FOR UPDATE");
                $o->execute([$id, $wid]);
                $old = $o->fetch();
                if ($old) {
                    $db->prepare("UPDATE guests SET rsvp_status=? WHERE id=? AND wedding_id=?")->execute([$newStatus, $id, $wid]);
                    if ($old['rsvp_status'] !== $newStatus) {
                        guest_log($db, $wid, $id, $old['name'], 'admin', $uid, 'status',
                            ['changes' => ['rsvp_status' => [$old['rsvp_status'], $newStatus]]]);
                    }
                }
                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                throw $e;
            }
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

        $newStatus = $body['rsvp_status'] ?? 'pending';
        if (!in_array($newStatus, ['pending','confirmed','declined'], true)) jsonErr('狀態不正確');
        $confirmInList = !empty($body['confirm_in_list']);   // N1：勾選「已確認為名單內賓客」才移除標籤

        // N1／N3（2026-10-21）：改在交易內更新；狀態有變寫「改狀態」紀錄、勾選移除標籤寫「移除標籤」紀錄，
        // 兩者與資料一起成功或失敗。不改回覆時間。更新欄位與原本相同（另加 not_in_list 只在勾選時改為 0）
        $db->beginTransaction();
        try {
            $o = $db->prepare("SELECT id, name, rsvp_status, not_in_list FROM guests WHERE id=? AND wedding_id=? FOR UPDATE");
            $o->execute([$id, $wid]);
            $old = $o->fetch();
            if (!$old) { $db->rollBack(); jsonErr('找不到這位賓客', 404); }
            $unflag = $confirmInList && (int)$old['not_in_list'] === 1;

            $stmt = $db->prepare("UPDATE guests
                SET name=?, table_id=?, relation=?, relation_type_id=?, rsvp_status=?, phone=?, note=?, headcount=?, event_type=?, meal_pref=?, meat_count=?, veg_count=?, baby_seat=?, baby_seat_count=?, mail_invite=?, mail_recipient=?, mail_address=?"
                . ($unflag ? ", not_in_list=0" : "") . "
                WHERE id=? AND wedding_id=?");
            $stmt->execute([
                $name,
                $body['table_id'] ?: null,
                $relationText,
                $relationTypeId,
                $newStatus,
                $body['phone'] ?? '',
                $body['note']  ?? '',
                $headcount, $eventType, $meal, $meatCount, $vegCount,
                $babySeat, $babySeatCount, $mailInvite, $mailRecipient, $mailAddress,
                $id, $wid,
            ]);
            if ($old['rsvp_status'] !== $newStatus) {
                guest_log($db, $wid, $id, $name, 'admin', $uid, 'status',
                    ['changes' => ['rsvp_status' => [$old['rsvp_status'], $newStatus]]]);
            }
            if ($unflag) {
                guest_log($db, $wid, $id, $name, 'admin', $uid, 'unflag', ['changes' => ['not_in_list' => [1, 0]]]);
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        jsonOk();
    }

    // N2：匹配名單（回覆那筆合併到預建那筆）
    if ($action === 'merge') {
        requireEditApi();
        $replyId = (int)($body['reply_id'] ?? 0);
        $listId  = (int)($body['list_id'] ?? 0);
        $version = (string)($body['version'] ?? '');
        $noteFinal = $body['note_final'] ?? null;
        if (!$replyId || !$listId || $version === '') jsonErr('缺少資料，請重新開啟匹配');
        if ($noteFinal !== null && (!is_string($noteFinal) || mb_strlen($noteFinal, 'UTF-8') > 1000)) jsonErr('最終備註格式不正確（上限 1000 字）');
        $uid = (int)($_SESSION['user_id'] ?? 0) ?: null;

        $abort = function (string $msg, int $code = 400) use ($db) {
            if ($db->inTransaction()) $db->rollBack();
            jsonErr($msg, $code);
        };
        $db->beginTransaction();
        try {
            // 鎖定順序與表單送出相同：先鎖婚禮列，再依 id 由小到大鎖兩筆賓客
            $lk = $db->prepare("SELECT id FROM weddings WHERE id=? FOR UPDATE");
            $lk->execute([$wid]);
            if (!$lk->fetch()) $abort('無效請求');
            [$reply, $list] = merge_load($db, $wid, $replyId, $listId, true);
            if ($err = merge_check($reply, $list)) $abort($err, 409);
            if (!hash_equals(merge_version($reply, $list), $version)) $abort('資料已變動，請重新開啟匹配', 409);
            [$new, $rules] = merge_build($reply, $list, $noteFinal);
            if ($rules['note'] === 'admin' && $noteFinal === null) $abort('兩邊都有備註，請先確認最終備註');

            // 1) 禮金與修改紀錄轉到預建那筆（舊紀錄的姓名／來源／時間不改）
            $db->prepare("UPDATE gift_records SET guest_id=? WHERE guest_id=? AND wedding_id=?")->execute([$listId, $replyId, $wid]);
            $db->prepare("UPDATE guest_logs SET guest_id=? WHERE guest_id=? AND wedding_id=?")->execute([$listId, $replyId, $wid]);
            // 2) 刪除回覆那筆（釋放報到碼唯一鍵）
            $del = $db->prepare("DELETE FROM guests WHERE id=? AND wedding_id=?");
            $del->execute([$replyId, $wid]);
            if ($del->rowCount() !== 1) $abort('資料已變動，請重新開啟匹配', 409);
            // 3) 更新預建那筆
            $cols = array_keys($new);
            $set  = implode(', ', array_map(fn ($c) => "`$c`=?", $cols));
            $up = $db->prepare("UPDATE guests SET $set WHERE id=? AND wedding_id=?");
            $up->execute([...array_values($new), $listId, $wid]);
            // 4) 匹配紀錄（保留兩筆原 ID）
            guest_log($db, $wid, $listId, $list['name'], 'admin', $uid, 'merge', [
                'reply_id' => $replyId, 'list_id' => $listId,
                'reply_name' => $reply['name'], 'list_name' => $list['name'],
                'rules' => $rules,
                'changes' => guest_log_diff($list, $new),
            ]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        jsonOk(['id' => $listId]);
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
