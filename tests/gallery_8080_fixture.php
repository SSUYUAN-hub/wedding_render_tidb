<?php
// Gallery browser-test fixture for the user's own local test site (8080, wedding_demo).
// It only adds rows it can find again, and teardown removes exactly those rows. It never drops, resets or edits
// existing users, groups, weddings or albums. Run inside the wedding-app container through tests/gallery_8080_run.ps1.
//   php gallery_8080_fixture.php setup <manifest.jsonl> <fixture.json>
//   php gallery_8080_fixture.php teardown <fixture.json>
// Never prints passwords, keys or signed URLs.
if (PHP_SAPI !== 'cli' || getenv('GALLERY_8080_FIXTURE') !== 'yes') exit(2);
require '/var/www/html/wedding/includes/gallery/worker.php';
if (env_raw('APP_ENV') === 'production') { fwrite(STDERR, "正式環境，拒絕建立測試資料\n"); exit(2); }
$db = getDB();
if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'wedding_demo') { fwrite(STDERR, "不是本機示範庫，停止\n"); exit(2); }
$action = $argv[1] ?? '';

function fixture_count(PDO $db): int {
    return (int)$db->query("SELECT (SELECT COUNT(*) FROM users WHERE account LIKE 'gtest\\_%')+(SELECT COUNT(*) FROM gallery_members WHERE account LIKE 'gtest\\_%')")->fetchColumn();
}

if ($action === 'setup') {
    [$manifest, $out] = [$argv[2] ?? '', $argv[3] ?? ''];
    if (!is_file($manifest) || $out === '') { fwrite(STDERR, "用法：setup <manifest> <fixture.json>\n"); exit(2); }
    if (fixture_count($db) > 0) { fwrite(STDERR, "上次的測試資料尚未清除，先執行 teardown\n"); exit(3); }
    $rows = gallery_manifest($manifest);
    $albumIds = array_values(array_unique(array_column($rows, 'album_id')));
    $in = implode(',', array_fill(0, count($albumIds), '?'));
    $exists = $db->prepare("SELECT COUNT(*) FROM gallery_albums WHERE id IN ($in)"); $exists->execute($albumIds);
    if ((int)$exists->fetchColumn() > 0) { fwrite(STDERR, "測試相簿編號已存在於示範庫，停止以免動到既有資料\n"); exit(3); }
    $adminGroup = $db->query('SELECT id FROM `groups` WHERE is_locked=1 ORDER BY id LIMIT 1')->fetchColumn();
    $staffGroup = $db->query('SELECT id FROM `groups` WHERE is_locked=0 ORDER BY id LIMIT 1')->fetchColumn();
    if (!$adminGroup || !$staffGroup) { fwrite(STDERR, "示範庫缺少最高權限或一般組別\n"); exit(3); }
    // Same clock as the created_at column default, so the leftover check compares like with like.
    $tag = bin2hex(random_bytes(4)); $started = $db->query('SELECT NOW()')->fetchColumn();
    $accounts = []; $fixture = ['users' => [], 'members' => [], 'albums' => $albumIds, 'started_at' => $started];
    // Saved after every step, so the runner can tear down whatever a failed setup already created.
    $save = function () use (&$accounts, &$fixture, $out) { umask(077); file_put_contents($out, json_encode($accounts + ['_fixture' => $fixture], JSON_UNESCAPED_UNICODE)); };
    $save();
    $db->beginTransaction();
    try {
        foreach (['admin' => [$adminGroup, 'admin', '相簿測試管理員'], 'staff' => [$staffGroup, 'staff', '相簿測試工作人員']] as $name => [$group, $role, $display]) {
            $account = "gtest_{$name}_$tag"; $password = bin2hex(random_bytes(16));
            $db->prepare("INSERT INTO users(name,account,email,password,group_id,role,status) VALUES(?,?,?,?,?,?,'active')")
               ->execute([$display, $account, "$account@example.test", password_hash($password, PASSWORD_DEFAULT), $group, $role]);
            $id = (int)$db->lastInsertId(); $fixture['users'][] = $id;
            $accounts[$name] = ['account' => $account, 'password' => $password, 'id' => $id];
        }
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    $save();
    // Photo rows point at the existing private R2 sample objects; teardown removes only the rows, never these objects.
    $result = gallery_import($db, $rows, [new GalleryR2(gallery_config()), 'verify'], true);
    if ($result['added'] !== count($rows) || $result['albums'] !== count($albumIds)) throw new RuntimeException('unexpected sample import');
    // The 2048px grid images of these sample photos already exist in R2 (bin/gallery_medium_backfill.php made them);
    // read each one back and record it, instead of generating and uploading again.
    $writer = new GalleryR2(gallery_writer_config());
    foreach ($rows as $row) {
        $key = gallery_medium_key($row['album_id'], $row['photo_id']); $temp = tempnam(sys_get_temp_dir(), 'gtest');
        try {
            try { $writer->fetchFile($key, $temp); } catch (Throwable $e) { throw new RuntimeException('R2 缺少樣本照片的中尺寸圖，先在 8080 執行 php bin/gallery_medium_backfill.php --apply'); }
            $size = getimagesize($temp);
            if (!$size || max($size[0], $size[1]) > GALLERY_MEDIUM_EDGE) throw new RuntimeException('樣本中尺寸圖格式不符');
            $db->prepare('UPDATE gallery_photos SET medium_key=?,medium_sha256=?,medium_width=?,medium_height=? WHERE id=? AND medium_key IS NULL')
               ->execute([$key, hash_file('sha256', $temp), $size[0], $size[1], $row['photo_id']]);
        } finally { @unlink($temp); }
    }
    $db->prepare("UPDATE gallery_albums SET status='published' WHERE id IN ($in)")->execute($albumIds);
    foreach (['dad' => '家人（可下載）', 'viewer' => '家人（只限瀏覽）', 'denied' => '未授權家人'] as $name => $display) {
        $id = gallery_new_id(); $account = "gtest_{$name}_$tag"; $password = bin2hex(random_bytes(16));
        $db->prepare("INSERT INTO gallery_members(id,wedding_id,account,display_name,password_hash,status) VALUES(?,?,?,?,?,'active')")
           ->execute([$id, (int)$rows[0]['wedding_id'], $account, $display, password_hash($password, PASSWORD_DEFAULT)]);
        $fixture['members'][] = $id; $accounts[$name] = ['account' => $account, 'password' => $password, 'id' => $id]; $save();
    }
    foreach ($albumIds as $id) $db->prepare('INSERT INTO gallery_album_acl(album_id,member_id,can_download) VALUES(?,?,1)')->execute([$id, $accounts['dad']['id']]);
    foreach ($rows as $row) if ($row['album_title'] === '文定') { $db->prepare('INSERT INTO gallery_album_acl(album_id,member_id,can_download) VALUES(?,?,0)')->execute([$row['album_id'], $accounts['viewer']['id']]); break; }
    $save();
    echo 'PASS 8080 fixture: 2 staff accounts, 3 family members, ' . count($rows) . ' sample photos / ' . count($albumIds) . " published test albums\n";
    exit(0);
}

if ($action === 'teardown') {
    $file = $argv[2] ?? '';
    if (!is_file($file)) { fwrite(STDERR, "找不到測試資料紀錄，無法安全清除\n"); exit(2); }
    $fixture = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR)['_fixture'];
    $users = array_map('intval', $fixture['users']); $members = $fixture['members']; $albums = $fixture['albums'];
    // An empty list becomes one value that matches nothing, so placeholders and parameters always line up.
    $pad = fn(array $v) => $v ?: ['__none__'];
    [$users, $members, $albums] = [$pad($users), $pad($members), $pad($albums)];
    $list = fn(array $v) => implode(',', array_fill(0, count($v), '?'));
    // The admin tests create albums under these exact titles and delete them at the end; after a crash one can remain.
    // Only those titles created during this run go through the normal background delete (photos and R2 objects included).
    // The job runs as the temporary administrator, so wait for it before that account is removed.
    $testTitles = ['GA2流程驗證相簿', 'GA41自動更新測試'];
    $pending = $db->prepare("SELECT id,wedding_id,status FROM gallery_albums WHERE created_at >= ? AND title IN (?,?)");
    $queued = 0;
    for ($wait = 0; ; $wait++) {
        $pending->execute(array_merge([$fixture['started_at']], $testTitles)); $rows = $pending->fetchAll();
        if (!$rows) break;
        if ($wait >= 60) { fwrite(STDERR, "測試相簿仍在背景刪除，稍後再清除\n"); exit(4); }
        foreach ($rows as $album) {
            if ($album['status'] === 'deleting') continue;
            $db->prepare("UPDATE gallery_albums SET status='deleting' WHERE id=?")->execute([$album['id']]);
            $db->prepare("UPDATE gallery_photos SET status='deleting' WHERE album_id=?")->execute([$album['id']]);
            $db->prepare("INSERT INTO gallery_jobs(id,wedding_id,album_id,kind,payload,created_by) VALUES(?,?,?,'delete_album','[]',?)")->execute([gallery_new_id(), $album['wedding_id'], $album['id'], $users[0]]);
            $queued++;
        }
        sleep(1);
    }
    $writer = new GalleryR2(gallery_writer_config());
    // ZIPs built during the test: remove their private objects first, otherwise deleting the job row would orphan them.
    $query = $db->prepare("SELECT id,payload,status FROM gallery_jobs WHERE kind='archive' AND album_id IN (" . $list($albums) . ')'); $query->execute($albums);
    foreach ($query->fetchAll() as $job) {
        if (in_array($job['status'], ['queued', 'running'], true)) { fwrite(STDERR, "仍有 ZIP 在打包，稍後再清除\n"); exit(4); }
        $payload = json_decode($job['payload'], true) ?: [];
        if (!empty($payload['upload_id'])) { try { $writer->archiveAbort(gallery_archive_key($job['id']), $payload['upload_id']); } catch (Throwable $e) {} }
        $writer->remove(gallery_archive_key($job['id']));
    }
    $db->beginTransaction();
    try {
        $counts = [];
        $run = function (string $label, string $sql, array $params) use ($db, &$counts) { $s = $db->prepare($sql); $s->execute($params); $counts[$label] = $s->rowCount(); };
        $run('download_logs', 'DELETE FROM gallery_download_logs WHERE member_id IN (' . $list($members) . ')', $members);
        $run('acl', 'DELETE FROM gallery_album_acl WHERE member_id IN (' . $list($members) . ') OR album_id IN (' . $list($albums) . ')', array_merge($members, $albums));
        $run('jobs', 'DELETE FROM gallery_jobs WHERE album_id IN (' . $list($albums) . ') OR created_by IN (' . $list($users) . ')', array_merge($albums, $users));
        $run('photos', 'DELETE FROM gallery_photos WHERE album_id IN (' . $list($albums) . ')', $albums);
        $run('albums', 'DELETE FROM gallery_albums WHERE id IN (' . $list($albums) . ')', $albums);
        $run('members', 'DELETE FROM gallery_members WHERE id IN (' . $list($members) . ')', $members);
        $run('users', 'DELETE FROM users WHERE id IN (' . $list($users) . ") AND account LIKE 'gtest\\_%'", $users);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    if (fixture_count($db) > 0) { fwrite(STDERR, "仍有測試帳號未清除\n"); exit(5); }
    // Anything else created during the run is reported only, never guessed at: it may be yours.
    $left = $db->prepare('SELECT COUNT(*) FROM gallery_albums WHERE created_at >= ?'); $left->execute([$fixture['started_at']]);
    $leftover = (int)$left->fetchColumn();
    echo 'PASS 8080 fixture removed: ' . json_encode($counts) . ($queued ? "；另刪除測試留下的 $queued 本相簿" : '') . ($leftover ? "；注意：測試期間另有 $leftover 本新相簿，請在管理頁確認" : '') . "\n";
    exit(0);
}
fwrite(STDERR, "用法：setup 或 teardown\n"); exit(2);
