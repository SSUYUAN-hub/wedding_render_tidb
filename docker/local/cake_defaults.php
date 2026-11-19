<?php
// Local one-time repair. No web endpoint, credentials or production connection.
if (PHP_SAPI !== 'cli') exit(2);
require '/var/www/html/wedding/includes/db.php';
require '/var/www/html/wedding/includes/cakes.php';
if (APP_ENV !== 'testing' || DB_HOST !== 'wedding-demo-db' || DB_NAME !== 'wedding_demo'
    || env_bool('PUSH_ENABLED', true) || (posix_getpwuid(posix_geteuid())['name'] ?? '') !== 'www-data') exit(2);
$db = getDB();
$mode = $argv[1] ?? 'check';
if (!in_array($mode, ['check', 'apply'], true)) exit(2);
$sql = 'SELECT g.id,g.wedding_id,g.name,g.relation,a.planned_boxes,a.received_boxes,a.note AS cake_note
 FROM guests g LEFT JOIN cake_allocations a ON a.wedding_id=g.wedding_id AND a.guest_id=g.id
 WHERE a.planned_boxes IS NULL ORDER BY g.wedding_id,g.id';
if ($mode === 'check') { echo 'Unconfigured groups: '.count($db->query($sql)->fetchAll())."\n"; exit; }
$db->beginTransaction();
try {
    // Match normal cake writes: lock the stock rows before guest/allocation rows.
    $db->query('SELECT wedding_id FROM cake_settings ORDER BY wedding_id FOR UPDATE')->fetchAll();
    $rows = $db->query($sql.' FOR UPDATE')->fetchAll();
    foreach ($rows as $g) {
        $wid = (int)$g['wedding_id'];
        cake_store($db, $wid, $g, CAKE_DEFAULT_PLANNED_BOXES,
            $g['received_boxes'] === null ? null : (int)$g['received_boxes'], $g['cake_note'] ?? '');
        cake_audit($db, $wid, $g, ['id'=>0,'name'=>'系統預設'], 'plan', null,
            CAKE_DEFAULT_PLANNED_BOXES, 'default', '依每組預設 1 盒補齊既有未設定名單');
    }
    $db->commit();
    echo 'PASS existing unset groups defaulted: '.count($rows)."\n";
} catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
