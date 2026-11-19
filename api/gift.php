<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cakes.php';
require_once __DIR__ . '/../includes/admin_lists.php';
requireLogin();
requirePermissionApi('gift');
$db  = getDB();
$wid = currentWeddingId();

// ===== G2（2026-10-21）：禮金登記依男方／女方搜尋賓客、帶出詳細關係 =====
// 判斷哪一方：賓客分類的第一層（跟誰有關）名稱含「男方」或「女方」（不能兩者都含）；
// 沒有分類時，只認由禮金登記新增時存下的精確文字「男方親友」／「女方親友」。
const GIFT_SIDES = ['男方', '女方'];

// 共用查詢：賓客＋第一層與第二層分類名稱（只取禮金登記需要的欄位，不含電話、報到碼）
function gift_guest_sql(string $extraWhere): string {
    return "SELECT g.id, g.name, g.rsvp_name, g.relation, g.relation_type_id, g.rsvp_status, g.not_in_list,
                   leaf.types AS leaf_types, leaf.main_id AS leaf_main, top.types AS top_types
            FROM guests g
            LEFT JOIN whos leaf ON leaf.id = g.relation_type_id
            LEFT JOIN whos top  ON top.id = leaf.main_id
            WHERE g.wedding_id = ? $extraWhere";
}

// 這位賓客屬於哪一方（男方／女方／null）與詳細關係文字
function gift_guest_side(array $g): array {
    if (!empty($g['relation_type_id']) && $g['leaf_types'] !== null) {
        $topName = ((int)$g['leaf_main'] === 0) ? (string)$g['leaf_types'] : (string)($g['top_types'] ?? '');
        $hasM = str_contains($topName, '男方'); $hasF = str_contains($topName, '女方');
        $side = ($hasM xor $hasF) ? ($hasM ? '男方' : '女方') : null;
        $detail = ((int)$g['leaf_main'] === 0) ? (string)$g['leaf_types'] : ($topName . '的' . $g['leaf_types']);
        return [$side, $detail];
    }
    if (empty($g['relation_type_id'])) {
        if ($g['relation'] === '男方親友') return ['男方', '男方親友'];
        if ($g['relation'] === '女方親友') return ['女方', '女方親友'];
    }
    return [null, (string)($g['relation'] ?? '')];
}

// 某一方的候選（$q 空白＝全部；$exact＝姓名或表單填寫姓名完全相同）
function gift_side_guests(PDO $db, int $wid, string $side, string $q, bool $exact, int $limit): array {
    if ($exact) {
        $st = $db->prepare(gift_guest_sql("AND (g.name = ? OR g.rsvp_name = ?)") . " ORDER BY g.name, g.id");
        $st->execute([$wid, $q, $q]);
    } elseif ($q !== '') {
        $st = $db->prepare(gift_guest_sql("AND (g.name LIKE ? OR g.rsvp_name LIKE ?)") . " ORDER BY g.name, g.id");
        $st->execute([$wid, "%$q%", "%$q%"]);
    } else {
        $st = $db->prepare(gift_guest_sql("") . " ORDER BY g.name, g.id");
        $st->execute([$wid]);
    }
    $out = [];
    foreach ($st->fetchAll() as $g) {
        [$sd, $detail] = gift_guest_side($g);
        if ($sd !== $side) continue;
        $out[] = ['id' => (int)$g['id'], 'name' => $g['name'], 'rsvp_name' => $g['rsvp_name'], 'relation' => $detail,
                  'rsvp_status' => $g['rsvp_status'], 'not_in_list' => (int)$g['not_in_list']];
        if (count($out) >= $limit) break;
    }
    return $out;
}

function gift_abort(PDO $db, string $msg, int $code = 400, mixed $data = null): never {
    if ($db->inTransaction()) $db->rollBack();
    jsonErr($msg, $code, $data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // G2：依男方／女方搜尋賓客（所有狀態），最多 20 筆
    if (isset($_GET['guest_search'])) {
        $side = (string)($_GET['side'] ?? '');
        if (!in_array($side, GIFT_SIDES, true)) jsonErr('請先選擇男方或女方');
        $q = trim((string)($_GET['q'] ?? ''));
        if (mb_strlen($q, 'UTF-8') > 50) jsonErr('姓名太長');
        jsonOk(gift_side_guests($db, $wid, $side, $q, false, 20));
    }


    if (isset($_GET['summary'])) {
        $options = admin_list_options($db); $filter = admin_list_input($options, true);
        $st = $db->prepare("SELECT r.*, g.id AS linked_guest_id, g.relation_type_id, g.relation AS guest_relation,
            leaf.types AS leaf_types, leaf.main_id AS leaf_main, top.types AS top_types
            FROM gift_records r LEFT JOIN guests g ON g.id=r.guest_id AND g.wedding_id=r.wedding_id
            LEFT JOIN whos leaf ON leaf.id=g.relation_type_id LEFT JOIN whos top ON top.id=leaf.main_id
            WHERE r.wedding_id=? ORDER BY r.recorded_at DESC, r.id DESC");
        $st->execute([$wid]); $rows=[];
        foreach ($st->fetchAll() as $r) {
            [$r['_side'],$r['_relation']] = admin_list_classify($r);
            if ($r['linked_guest_id'] !== null) {
                [, $detail] = gift_guest_side(['relation_type_id'=>$r['relation_type_id'], 'relation'=>$r['guest_relation'],
                    'leaf_types'=>$r['leaf_types'], 'leaf_main'=>$r['leaf_main'], 'top_types'=>$r['top_types']]);
                if ($detail !== '') $r['relation']=$detail;
            }
            // G11-3：編輯視窗預選男方／女方（判斷規則同新增）
            [$gs] = $r['linked_guest_id'] !== null
                ? gift_guest_side(['relation_type_id'=>$r['relation_type_id'], 'relation'=>$r['guest_relation'],
                    'leaf_types'=>$r['leaf_types'], 'leaf_main'=>$r['leaf_main'], 'top_types'=>$r['top_types']])
                : gift_guest_side(['relation_type_id'=>null, 'relation'=>$r['relation']]);
            $r['gift_side'] = $gs ?? '';
            unset($r['linked_guest_id'],$r['guest_relation'],$r['leaf_types'],$r['leaf_main'],$r['top_types']);
            $rows[]=$r;
        }
        $matched=array_values(array_filter($rows,static fn($r)=>admin_list_matches($r,$filter)));
        jsonOk(['rows'=>$matched,'overall'=>admin_gift_stats($rows),'filtered'=>admin_gift_stats($matched),'options'=>$options]);
    }
    $q = '%'.trim($_GET['q'] ?? '').'%';
    // G2-1（2026-10-21）：有連結賓客的禮金，關係改為顯示賓客「目前」的詳細關係（規則同登記時）；
    // 沒有連結賓客（舊紀錄、賓客已刪除）照舊顯示登記當下存下的 relation。資料表內的 relation 不改寫。
    $stmt = $db->prepare("SELECT r.*, g.id AS g_id, g.relation AS g_relation, g.relation_type_id AS g_rtid,
               leaf.types AS leaf_types, leaf.main_id AS leaf_main, top.types AS top_types
        FROM gift_records r
        LEFT JOIN guests g ON g.id = r.guest_id AND g.wedding_id = r.wedding_id
        LEFT JOIN whos leaf ON leaf.id = g.relation_type_id
        LEFT JOIN whos top  ON top.id = leaf.main_id
        WHERE r.wedding_id=? AND r.guest_name LIKE ? ORDER BY r.recorded_at DESC");
    $stmt->execute([$wid, $q]);
    $rows = [];
    foreach ($stmt->fetchAll() as $r) {
        if ($r['g_id'] !== null) {
            [, $detail] = gift_guest_side(['relation_type_id' => $r['g_rtid'], 'relation' => $r['g_relation'],
                'leaf_types' => $r['leaf_types'], 'leaf_main' => $r['leaf_main'], 'top_types' => $r['top_types']]);
            if ($detail !== '') $r['relation'] = $detail;
        }
        unset($r['g_id'], $r['g_relation'], $r['g_rtid'], $r['leaf_types'], $r['leaf_main'], $r['top_types']);
        $rows[] = $r;
    }
    jsonOk($rows);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $body['action'] ?? '';

    // G2（2026-10-21）：選男方／女方＋姓名。選到名單中的賓客 → 連結 guest_id、存後端查得的詳細關係；
    // 找不到 → 同一交易新增一筆「不在名單中」的賓客（待確認、1 人、備註「由禮金登記新增」、無回覆時間）再登記禮金。
    // 同名（未點選）與重複登記：先回 409 讓操作者確認，確認旗標帶回後才寫入。
    if ($action === 'create') {
        $side    = (string)($body['side'] ?? '');
        $name    = trim((string)($body['guest_name'] ?? ''));
        $amt     = (int)($body['amount'] ?? 0);
        $method  = (string)($body['method'] ?? 'cash');
        $note    = trim((string)($body['note'] ?? ''));
        $gid     = (int)($body['guest_id'] ?? 0);
        $confirmNew = !empty($body['confirm_new']);
        $confirmDup = !empty($body['confirm_dup']);
        if (!in_array($side, GIFT_SIDES, true)) jsonErr('請選擇男方或女方');
        if ($name === '' || $amt <= 0) jsonErr('資料不完整');
        if (mb_strlen($name, 'UTF-8') > 50 || mb_strlen($note, 'UTF-8') > 200) jsonErr('姓名或備註太長');
        if (!in_array($method, ['cash', 'transfer', 'envelope', 'other'], true)) jsonErr('方式不正確');

        $db->beginTransaction();
        try {
            // 與其他寫入相同：先鎖婚禮列，讓同時送出的登記依序處理（避免同名賓客被重複新增）
            $lk = $db->prepare("SELECT id FROM weddings WHERE id=? FOR UPDATE");
            $lk->execute([$wid]);
            if (!$lk->fetch()) gift_abort($db, '無效請求');

            $createGuest = false;
            if ($gid) {
                $st = $db->prepare(gift_guest_sql("AND g.id = ?") . " FOR UPDATE");
                $st->execute([$wid, $gid]);
                $g = $st->fetch();
                if (!$g) gift_abort($db, '選擇的賓客資料已變動，請重新選擇', 409);
                [$gside, $relation] = gift_guest_side($g);
                if ($gside !== $side) gift_abort($db, '選擇的賓客不屬於' . $side . '，請重新選擇', 409);
                $name = $g['name'];
            } else {
                $same = gift_side_guests($db, $wid, $side, $name, true, 20);
                if ($same && !$confirmNew) gift_abort($db, $side . '名單中已有同名的賓客', 409, ['need' => 'same_name', 'candidates' => $same]);
                $createGuest = true;
                $relation = $side . '親友';
            }

            // 重複登記：同一位賓客（或同姓名）已有禮金
            if ($gid) {
                $dq = $db->prepare("SELECT COUNT(*) AS n FROM gift_records WHERE wedding_id=? AND (guest_id=? OR (guest_id IS NULL AND guest_name=?))");
                $dq->execute([$wid, $gid, $name]);
            } else {
                $dq = $db->prepare("SELECT COUNT(*) AS n FROM gift_records WHERE wedding_id=? AND guest_name=?");
                $dq->execute([$wid, $name]);
            }
            $dupN = (int)$dq->fetchColumn();
            if ($dupN > 0 && !$confirmDup) {
                $lq = $db->prepare("SELECT amount, method FROM gift_records WHERE wedding_id=? AND " . ($gid ? "(guest_id=? OR (guest_id IS NULL AND guest_name=?))" : "guest_name=?") . " ORDER BY recorded_at DESC, id DESC LIMIT 1");
                $lq->execute($gid ? [$wid, $gid, $name] : [$wid, $name]);
                gift_abort($db, '這位已登記過禮金', 409, ['need' => 'dup', 'count' => $dupN, 'last' => $lq->fetch() ?: null, 'name' => $name]);
            }

            if ($createGuest) {
                $ins = $db->prepare("INSERT INTO guests (wedding_id, checkin_token, name, phone, relation, rsvp_status, headcount, note, not_in_list)
                                     VALUES (?,?,?,?,?,'pending',1,?,1)");
                $ins->execute([$wid, bin2hex(random_bytes(10)), $name, '', $relation, '由禮金登記新增']);
                $gid = (int)$db->lastInsertId();
                cake_default_for_new_guest($db, $wid, $gid, currentUser());
            }
            $stmt = $db->prepare("INSERT INTO gift_records (wedding_id, guest_id, guest_name, relation, amount, method, note) VALUES (?,?,?,?,?,?,?)");
            $stmt->execute([$wid, $gid, $name, $relation, $amt, $method, $note]);
            $newId = (int)$db->lastInsertId();
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        jsonOk(['id' => $newId, 'guest_id' => $gid, 'created_guest' => $createGuest, 'relation' => $relation]);
    }

    // G10：編輯金額、方式、備註。
    // G11-3（2026-10-31 使用者同意）：另可改男方／女方與賓客，規則照新增：
    //   名單內賓客 → 改連結、關係跟該賓客分類；找不到的姓名 → 新增「不在名單中」賓客（同名先確認）；
    //   姓名不變且原本是禮金自動新增的賓客 → 直接改那位賓客與紀錄的「X方親友」，不另建；
    //   改連結後，原本自動新增、已無禮金／未報到／未排桌／未回覆／無修改紀錄的賓客一併刪除（使用者選 B）。
    //   未帶 side 時維持 G10 行為（只改三個欄位）。登記時間不變。
    if ($action === 'update') {
        requireEditApi();
        $id = filter_var($body['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $amount = filter_var($body['amount'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>2147483647]]);
        $method = $body['method'] ?? ''; $note = $body['note'] ?? '';
        if (!$id || !$amount || !is_string($method) || !in_array($method,['cash','envelope','transfer','other'],true)
            || !is_string($note) || mb_strlen($note)>200) jsonErr('請確認金額、方式及備註');
        $note = trim($note);
        $hasIdentity = array_key_exists('side', $body);
        if ($hasIdentity) {
            $side = (string)$body['side'];
            $name = trim((string)($body['guest_name'] ?? ''));
            $gid  = (int)($body['guest_id'] ?? 0);
            $confirmNew = !empty($body['confirm_new']);
            $confirmDup = !empty($body['confirm_dup']);
            if (!in_array($side, GIFT_SIDES, true)) jsonErr('請選擇男方或女方');
            if ($name === '' && !$gid) jsonErr('請輸入賓客姓名');
            if (mb_strlen($name, 'UTF-8') > 50) jsonErr('姓名太長');
        }
        $db->beginTransaction();
        try {
            $lk = $db->prepare("SELECT id FROM weddings WHERE id=? FOR UPDATE");
            $lk->execute([$wid]);
            if (!$lk->fetch()) gift_abort($db, '無效請求');
            $st=$db->prepare('SELECT id, guest_id, guest_name, relation FROM gift_records WHERE id=? AND wedding_id=? FOR UPDATE');
            $st->execute([$id,$wid]);
            $rec = $st->fetch();
            if (!$rec) gift_abort($db,'找不到這筆禮金登記',404);
            if (!$hasIdentity) {
                $db->prepare('UPDATE gift_records SET amount=?,method=?,note=? WHERE id=? AND wedding_id=?')->execute([$amount,$method,$note,$id,$wid]);
                $db->commit();
                jsonOk();
            }

            $oldGid = (int)($rec['guest_id'] ?? 0);
            $og = null;
            if ($oldGid) {
                $q = $db->prepare("SELECT id, name, relation, relation_type_id, not_in_list, note, rsvp_status, checked_in, table_id
                                   FROM guests WHERE id=? AND wedding_id=? FOR UPDATE");
                $q->execute([$oldGid, $wid]);
                $og = $q->fetch() ?: null;
            }
            // 原本連結的是禮金登記自動新增、尚未分類的賓客
            $ogAuto = $og && (int)$og['not_in_list'] === 1 && empty($og['relation_type_id'])
                      && in_array((string)$og['relation'], ['男方親友', '女方親友'], true);

            $createGuest = false; $inPlace = false;
            if ($gid) {
                $q = $db->prepare(gift_guest_sql("AND g.id = ?") . " FOR UPDATE");
                $q->execute([$wid, $gid]);
                $g = $q->fetch();
                if (!$g) gift_abort($db, '選擇的賓客資料已變動，請重新選擇', 409);
                [$gside, $relation] = gift_guest_side($g);
                if ($gside !== $side) gift_abort($db, '選擇的賓客不屬於' . $side . '，請重新選擇', 409);
                $name = $g['name'];
            } elseif ($ogAuto && $name === (string)$og['name']) {
                $inPlace = true; $gid = $oldGid; $relation = $side . '親友';
            } elseif (!$og && $name === (string)$rec['guest_name']) {
                $gid = 0; $relation = $side . '親友';          // 舊的未連結紀錄：只改存下的關係文字
            } else {
                $same = gift_side_guests($db, $wid, $side, $name, true, 20);
                if ($same && !$confirmNew) gift_abort($db, $side . '名單中已有同名的賓客', 409, ['need' => 'same_name', 'candidates' => $same]);
                $createGuest = true; $relation = $side . '親友';
            }

            // 換成另一位賓客／姓名時，照新增檢查重複登記（不含這一筆）
            $changed = $createGuest || ($gid !== $oldGid) || ($name !== (string)$rec['guest_name']);
            if ($changed && !$confirmDup) {
                if ($gid && !$createGuest) {
                    $dq = $db->prepare("SELECT COUNT(*) FROM gift_records WHERE wedding_id=? AND id<>? AND (guest_id=? OR (guest_id IS NULL AND guest_name=?))");
                    $dq->execute([$wid, $id, $gid, $name]);
                } else {
                    $dq = $db->prepare("SELECT COUNT(*) FROM gift_records WHERE wedding_id=? AND id<>? AND guest_name=?");
                    $dq->execute([$wid, $id, $name]);
                }
                $dupN = (int)$dq->fetchColumn();
                if ($dupN > 0) gift_abort($db, '這位已登記過禮金', 409, ['need' => 'dup', 'count' => $dupN, 'last' => null, 'name' => $name]);
            }

            if ($inPlace && (string)$og['relation'] !== $relation) {
                $db->prepare("UPDATE guests SET relation=? WHERE id=? AND wedding_id=?")->execute([$relation, $oldGid, $wid]);
            }
            if ($createGuest) {
                $ins = $db->prepare("INSERT INTO guests (wedding_id, checkin_token, name, phone, relation, rsvp_status, headcount, note, not_in_list)
                                     VALUES (?,?,?,?,?,'pending',1,?,1)");
                $ins->execute([$wid, bin2hex(random_bytes(10)), $name, '', $relation, '由禮金登記新增']);
                $gid = (int)$db->lastInsertId();
                cake_default_for_new_guest($db, $wid, $gid, currentUser());
            }
            $db->prepare('UPDATE gift_records SET guest_id=?, guest_name=?, relation=?, amount=?, method=?, note=? WHERE id=? AND wedding_id=?')
               ->execute([$gid ?: null, $name, $relation, $amount, $method, $note, $id, $wid]);

            // 使用者選 B：原本自動新增的賓客已沒有用途時一併刪除（保守條件，任何一項有資料就保留）
            $removedGuest = false;
            if ($ogAuto && $oldGid !== $gid && (string)$og['note'] === '由禮金登記新增'
                && $og['rsvp_status'] === 'pending' && (int)$og['checked_in'] === 0 && empty($og['table_id'])) {
                $c1 = $db->prepare("SELECT COUNT(*) FROM gift_records WHERE guest_id=? AND wedding_id=?");
                $c1->execute([$oldGid, $wid]);
                $c2 = $db->prepare("SELECT COUNT(*) FROM guest_logs WHERE guest_id=? AND wedding_id=?");
                $c2->execute([$oldGid, $wid]);
                if ((int)$c1->fetchColumn() === 0 && (int)$c2->fetchColumn() === 0) {
                    $db->prepare("DELETE FROM guests WHERE id=? AND wedding_id=?")->execute([$oldGid, $wid]);
                    $removedGuest = true;
                }
            }
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        jsonOk(['guest_id' => $gid ?: null, 'relation' => $relation, 'created_guest' => $createGuest, 'removed_guest' => $removedGuest]);
    }
    if ($action === 'delete') {
        requireEditApi();
        $id = (int)($body['id'] ?? 0);
        if (!$id) jsonErr('缺少 ID');
        $stmt = $db->prepare("DELETE FROM gift_records WHERE id=? AND wedding_id=?");
        $stmt->execute([$id, $wid]);
        jsonOk();
    }
    if ($action === 'bulk_delete') {
        requireEditApi();
        $ids = sanitizeIdList($body['ids'] ?? []);
        if (!$ids) jsonErr('沒有選取任何項目');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("DELETE FROM gift_records WHERE wedding_id=? AND id IN ($placeholders)");
        $stmt->execute([$wid, ...$ids]);
        jsonOk(['deleted' => $stmt->rowCount()]);
    }
    jsonErr('未知操作');
}
