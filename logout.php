<?php
// 登出：清空 Session、讓 Cookie 過期。維持 GET 連結（可被跨站誘導登出，影響僅為需重新登入；POST＋CSRF 登出列為低優先待辦）
require_once __DIR__ . '/includes/auth.php';
wedding_clear_session();
header('Location: /wedding/index.php');
exit;
