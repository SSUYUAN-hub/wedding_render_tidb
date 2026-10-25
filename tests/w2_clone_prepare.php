<?php
// 只供本機隔離還原副本：建立測試網站帳號及遷移前資料指紋。
// 不可對原示範庫或正式庫執行；本工具假設隔離容器 root 為空密碼、無資料庫對外連接埠。
if (PHP_SAPI !== 'cli') exit(2);
require '/var/www/html/wedding/includes/env.php';
if (APP_ENV !== 'testing' || env_raw('DB_HOST') !== 'wedding-demo-db' || env_raw('DB_NAME') !== 'wedding_demo' || env_bool('PUSH_ENABLED', true)) exit(3);
try {
    $db = new PDO('mysql:host=wedding-demo-db;dbname=wedding_demo;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $user = env_required('DB_USER'); $pass = env_required('DB_PASS');
    if ($user === 'root') exit(4);
    $account = $db->quote($user) . "@'%'";
    $db->exec('CREATE USER ' . $account . ' IDENTIFIED BY ' . $db->quote($pass));
    $db->exec('GRANT SELECT,INSERT,UPDATE,DELETE ON wedding_demo.* TO ' . $account);
    $hashes = [];
    foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if (!preg_match('/^[a-z_]+$/', $table)) exit(5);
        $hashes[$table] = hash('sha256', json_encode($db->query("SELECT * FROM `$table` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC)));
    }
    file_put_contents('/tmp/w2-baseline-hashes.json', json_encode($hashes));
    echo 'Isolated demo user provisioned; baseline recorded for ' . count($hashes) . " tables. No credentials displayed.\n";
} catch (Throwable $e) { fwrite(STDERR,"Isolated clone preparation failed; details suppressed\n"); exit(6); }
