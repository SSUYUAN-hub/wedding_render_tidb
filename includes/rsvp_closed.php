<?php
require_once __DIR__ . '/wedding_info.php';
// 由 rsvp-form.php 在關閉時載入，既有報到連結與 QR Code 不受影響。
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>出席回覆已截止｜<?= htmlspecialchars(wedding_site_title($w ?? []), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#F8F4EC;color:#3D362E;font-family:Georgia,"Noto Serif TC","PingFang TC",serif;min-height:100vh;min-height:100svh;display:grid;place-items:center;padding:32px 24px;text-align:center}
main{width:100%;max-width:520px}small{color:#9C7F52;letter-spacing:.25em}h1{font-size:clamp(24px,6vw,32px);font-weight:500;line-height:1.5;margin:28px 0 16px}p{color:#74695C;line-height:1.8}a{display:inline-block;margin-top:24px;padding:12px 28px;border:1px solid #D9C6A5;border-radius:30px;text-decoration:none;color:inherit}a:focus-visible{outline:2px solid #9C7F52;outline-offset:4px}
</style>
</head>
<body><main>
<small>THANK YOU</small>
<h1>出席回覆已截止</h1>
<p>謝謝您的關心與祝福。</p>
<a href="/wedding/">回到首頁</a>
</main></body></html>
