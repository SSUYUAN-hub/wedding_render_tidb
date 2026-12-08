<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_lists.php';
require_once __DIR__ . '/../includes/webpush.php';
require_once __DIR__ . '/../includes/cakes.php';
require_once __DIR__ . '/../includes/seat_label.php';
requireLogin();
requirePermissionApi('checkin');
$db  = getDB();
$wid = currentWeddingId();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {

    // G10 list: status narrows rows; classified population remains the rate denominator.
    if (isset($_GET['list'])) {
        $options=admin_list_options($db); $filter=admin_list_input($options,false);
        $st=$db->prepare("SELECT g.id,g.name,g.rsvp_name,g.relation,g.relation_type_id,g.rsvp_status,g.checked_in,g.checked_in_at,g.table_id,g.headcount,g.head_table_count,
            t.name AS table_name, ca.planned_boxes,ca.received_boxes,COALESCE(ca.version,0) AS cake_version, leaf.types AS leaf_types,leaf.main_id AS leaf_main,top.types AS top_types
            FROM guests g LEFT JOIN tables_setup t ON t.id=g.table_id AND t.wedding_id=g.wedding_id
            LEFT JOIN cake_allocations ca ON ca.wedding_id=g.wedding_id AND ca.guest_id=g.id
            LEFT JOIN whos leaf ON leaf.id=g.relation_type_id LEFT JOIN whos top ON top.id=leaf.main_id
            WHERE g.wedding_id=? ORDER BY g.checked_in_at DESC,g.id DESC");
        $st->execute([$wid]); $rows=[]; $slots=seat_label_lookup($db,$wid);
        foreach($st->fetchAll() as $r){
            $r=seat_label_apply($r,$slots);
            [$r['_side'],$r['_relation']]=admin_list_classify($r);
            unset($r['leaf_types'],$r['leaf_main'],$r['top_types']);$rows[]=$r;
        }
        $matched=array_values(array_filter($rows,static fn($r)=>admin_list_matches($r,$filter)));
        // G39：篩選「未報到」不列婉拒者（名單全部時仍列出，以防到場）
        $visible=array_values(array_filter($matched,static fn($r)=>$filter['status']==='' || ($filter['status']==='checked' ? (int)$r['checked_in']===1 : ((int)$r['checked_in']===0 && admin_checkin_expected($r)))));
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
        $slots=seat_label_lookup($db,$wid);
        jsonOk(array_map(static fn($r)=>seat_label_apply($r,$slots),$stmt->fetchAll()));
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
        jsonOk(seat_label_apply($guest,seat_label_lookup($db,$wid)));
    }

    // 搜尋
    $q = '%'.trim($_GET['q'] ?? '').'%';
    $stmt = $db->prepare("SELECT g.*, t.name AS table_name,ca.planned_boxes,ca.received_boxes,COALESCE(ca.version,0) AS cake_version
        FROM guests g LEFT JOIN tables_setup t ON t.id=g.table_id
            LEFT JOIN cake_allocations ca ON ca.wedding_id=g.wedding_id AND ca.guest_id=g.id
        WHERE g.wedding_id=? AND (g.name LIKE ? OR g.rsvp_name LIKE ?)
        ORDER BY g.name LIMIT 10");   // N2（2026-10-21）：也搜表單填寫的姓名
    $stmt->execute([$wid, $q, $q]);
    $slots=seat_label_lookup($db,$wid);
    jsonOk(array_map(static fn($r)=>seat_label_apply($r,$slots),$stmt->fetchAll()));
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

    // G22R2：報到即領取喜餅。單純報到（不登記喜餅）停用，避免出現「已報到但未登記領取」
    if ($action === 'checkin') {
        jsonErr('報到需要同時確認喜餅領取盒數，請重新整理頁面後再報到', 400);
    }
    // G22R2：取消報到時一併清除已登記的喜餅領取（同一交易、留下修改紀錄）
    if ($action === 'undo') {
        try { jsonOk(cake_write($db, $wid, $body, 'undo_checkin')); }
        catch (CakeError $e) { if ($e->status === 401) wedding_reject_login(); jsonErr($e->getMessage(), $e->status); }
    }
    jsonErr('未知操作');
}
