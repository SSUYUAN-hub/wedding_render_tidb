<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_lists.php';
require_once __DIR__ . '/../includes/webpush.php';
require_once __DIR__ . '/../includes/cakes.php';
requireLogin();
requirePermissionApi('checkin');
$db  = getDB();
$wid = currentWeddingId();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {

    // G10 list: status narrows rows; classified population remains the rate denominator.
    if (isset($_GET['list'])) {
        $options=admin_list_options($db); $filter=admin_list_input($options,false);
        $st=$db->prepare("SELECT g.id,g.name,g.rsvp_name,g.relation,g.relation_type_id,g.checked_in,g.checked_in_at,
            t.name AS table_name, ca.planned_boxes,ca.received_boxes,COALESCE(ca.version,0) AS cake_version, leaf.types AS leaf_types,leaf.main_id AS leaf_main,top.types AS top_types
            FROM guests g LEFT JOIN tables_setup t ON t.id=g.table_id AND t.wedding_id=g.wedding_id
            LEFT JOIN cake_allocations ca ON ca.wedding_id=g.wedding_id AND ca.guest_id=g.id
            LEFT JOIN whos leaf ON leaf.id=g.relation_type_id LEFT JOIN whos top ON top.id=leaf.main_id
            WHERE g.wedding_id=? ORDER BY g.checked_in_at DESC,g.id DESC");
        $st->execute([$wid]); $rows=[];
        foreach($st->fetchAll() as $r){
            [$r['_side'],$r['_relation']]=admin_list_classify($r);
            unset($r['leaf_types'],$r['leaf_main'],$r['top_types']);$rows[]=$r;
        }
        $matched=array_values(array_filter($rows,static fn($r)=>admin_list_matches($r,$filter)));
        $visible=array_values(array_filter($matched,static fn($r)=>$filter['status']==='' || (int)$r['checked_in']===($filter['status']==='checked'?1:0)));
        jsonOk(['rows'=>$visible,'overall'=>admin_checkin_stats($rows),'filtered'=>admin_checkin_stats($matched),'options'=>$options]);
    }
    // 報到記錄
    if (isset($_GET['log'])) {
        $stmt = $db->prepare("SELECT g.*, t.name AS table_name,ca.planned_boxes,ca.received_boxes,COALESCE(ca.version,0) AS cake_version
            FROM guests g LEFT JOIN tables_setup t ON t.id=g.table_id
            LEFT JOIN cake_allocations ca ON ca.wedding_id=g.wedding_id AND ca.guest_id=g.id
            WHERE g.wedding_id=? AND g.checked_in=1
            ORDER BY g.checked_in_at DESC");
        $stmt->execute([$wid]);
        jsonOk($stmt->fetchAll());
    }
    // 統計
    if (isset($_GET['stats'])) {
        $stmt = $db->prepare("SELECT COUNT(*) AS total, SUM(checked_in=1) AS ci FROM guests WHERE wedding_id=?");
        $stmt->execute([$wid]);
        $r = $stmt->fetch();
        jsonOk(['total'=>(int)$r['total'],'ci'=>(int)$r['ci']]);
    }
    // 用個人 QR code 的 token 查詢
    if (isset($_GET['token'])) {
        $token = trim($_GET['token']);
        $stmt = $db->prepare("SELECT g.*, t.name AS table_name,ca.planned_boxes,ca.received_boxes,COALESCE(ca.version,0) AS cake_version
            FROM guests g LEFT JOIN tables_setup t ON t.id=g.table_id
            LEFT JOIN cake_allocations ca ON ca.wedding_id=g.wedding_id AND ca.guest_id=g.id
            WHERE g.wedding_id=? AND g.checkin_token=? LIMIT 1");
        $stmt->execute([$wid, $token]);
        $guest = $stmt->fetch();
        if (!$guest) jsonErr('查無此 QR code 對應的賓客資料');
        jsonOk($guest);
    }

    // 搜尋
    $q = '%'.trim($_GET['q'] ?? '').'%';
    $stmt = $db->prepare("SELECT g.*, t.name AS table_name,ca.planned_boxes,ca.received_boxes,COALESCE(ca.version,0) AS cake_version
        FROM guests g LEFT JOIN tables_setup t ON t.id=g.table_id
            LEFT JOIN cake_allocations ca ON ca.wedding_id=g.wedding_id AND ca.guest_id=g.id
        WHERE g.wedding_id=? AND (g.name LIKE ? OR g.rsvp_name LIKE ?)
        ORDER BY g.name LIMIT 10");   // N2（2026-10-21）：也搜表單填寫的姓名
    $stmt->execute([$wid, $q, $q]);
    jsonOk($stmt->fetchAll());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $body['action'] ?? '';
    $id     = (int)($body['id'] ?? 0);
    if (!$id) jsonErr('缺少 ID');
    if (in_array($action, ['cake_checkin','cake_receive'], true)) {
        try {
            $result = cake_write($db, $wid, $body, $action === 'cake_checkin' ? 'receive_checkin' : 'receive');
            if ($result['notify'] !== null) wp_notify_seat_needed($db, $result['notify']);
            unset($result['notify']); jsonOk($result);
        } catch (CakeError $e) { if ($e->status === 401) wedding_reject_login(); jsonErr($e->getMessage(), $e->status); }
    }

    if ($action === 'checkin') {
        // 2026-10-19（D3-F2）：只有「尚未報到」才成立；重複或同時掃碼不覆蓋報到時間、不重複提醒
        $stmt = $db->prepare("UPDATE guests SET checked_in=1, checked_in_at=NOW() WHERE id=? AND wedding_id=? AND checked_in=0");
        $stmt->execute([$id, $wid]);
        if ($stmt->rowCount() !== 1) {
            $c = $db->prepare("SELECT checked_in FROM guests WHERE id=? AND wedding_id=?");
            $c->execute([$id, $wid]);
            $cur = $c->fetch();
            if (!$cur) jsonErr('查無此賓客資料');
            if ((int)$cur['checked_in'] === 1) {
                http_response_code(409);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'already' => true, 'error' => '此賓客已完成報到'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            jsonErr('系統忙碌，請稍後再試');
        }

        // 如果這位賓客報到時還沒分配座位，通知有座位安排權限、且開啟過提醒的人；
        // 要扣掉已經指定去主桌的人數，如果整組人都在主桌了就不算「還沒分配座位」
        $g = $db->prepare("SELECT name, table_id, headcount, head_table_count FROM guests WHERE id=? AND wedding_id=?");
        $g->execute([$id, $wid]);
        $guest = $g->fetch();
        if ($guest && $guest['table_id'] === null && ((int)$guest['headcount'] - (int)$guest['head_table_count']) > 0) {
            wp_notify_seat_needed($db, $guest['name']);
        }

        jsonOk();
    }
    if ($action === 'undo') {
        $stmt = $db->prepare("UPDATE guests SET checked_in=0, checked_in_at=NULL WHERE id=? AND wedding_id=?");
        $stmt->execute([$id, $wid]);
        jsonOk();
    }
    jsonErr('未知操作');
}
