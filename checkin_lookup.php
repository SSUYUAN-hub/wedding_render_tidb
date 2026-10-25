<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/wedding_info.php';
$wid = 1;
$db = getDB();
$w = $db->prepare("SELECT title, groom, bride FROM weddings WHERE id = ?");
$w->execute([$wid]);
$w = $w->fetch();
$groom = htmlspecialchars($w['groom'] ?? '新郎');
$bride = htmlspecialchars($w['bride'] ?? '新娘');
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>報到查詢｜<?= htmlspecialchars(wedding_site_title($w ?: []), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Noto+Serif+TC:wght@400;500&family=Cormorant+Garamond:ital,wght@0,400;1,400&family=Noto+Sans+TC:wght@400;500&display=swap" rel="stylesheet">
<style>
:root{--paper:#f8f4ec;--white:#fffdf9;--ink:#3d362e;--soft:#74695c;--gold:#9c7f52;--line:#e5d9c5;}
*{box-sizing:border-box;margin:0;padding:0;}
body{min-height:100vh;min-height:100dvh;background:var(--paper);color:var(--ink);padding:42px 22px 32px;font-family:"Noto Sans TC",-apple-system,BlinkMacSystemFont,"Microsoft JhengHei",sans-serif;position:relative;}
.floral{position:absolute;top:18px;left:0;width:108px;opacity:.65;pointer-events:none;mix-blend-mode:multiply;}
.box{width:100%;max-width:410px;margin:auto;position:relative;}
.header{text-align:center;margin-bottom:28px;}
.eyebrow{font-family:"Cormorant Garamond",serif;font-size:12px;letter-spacing:.25em;color:var(--gold);margin-bottom:15px;}
.names{font-family:"Noto Serif TC",serif;font-size:24px;font-weight:500;letter-spacing:.04em;line-height:1.5;overflow-wrap:anywhere;}
.names span{font-family:"Cormorant Garamond",serif;font-style:italic;color:var(--gold);margin:0 7px;}
.header-line{width:38px;height:1px;background:var(--gold);margin:18px auto;}
.sub{font-family:"Cormorant Garamond",serif;font-size:20px;color:var(--gold);font-style:italic;}
.panel{background:var(--white);border:1px solid var(--line);border-radius:18px;padding:30px 28px;box-shadow:0 12px 34px rgba(77,65,50,.06);}
.title{font-family:"Noto Serif TC",serif;text-align:center;font-size:22px;font-weight:500;letter-spacing:.03em;line-height:1.6;margin-bottom:8px;}
.welcome{text-align:center;font-size:13px;color:var(--soft);line-height:1.8;margin-bottom:26px;}
.g{margin-bottom:20px;}
.g label{display:block;font-size:14px;margin-bottom:8px;}
.g input{width:100%;min-width:0;background:#fbf8f2;border:1px solid #d9c6a5;border-radius:9px;padding:14px;font-family:inherit;font-size:16px;color:var(--ink);min-height:52px;}
.g input::placeholder{color:#877a69;font-size:14px;}
.g input:focus-visible{outline:2px solid var(--gold);outline-offset:2px;}
.btn{display:block;width:100%;border:1px solid var(--gold);border-radius:999px;background:var(--gold);color:#fff;font:500 15px "Noto Sans TC",sans-serif;letter-spacing:.08em;padding:13px 18px;min-height:48px;cursor:pointer;}
.btn:disabled{opacity:.65;cursor:wait;}
.help{text-align:center;font-size:12px;color:var(--soft);line-height:1.9;margin-top:18px;}
.err{font-size:14px;color:#a33d35;margin-top:14px;line-height:1.8;text-align:center;display:none;overflow-wrap:anywhere;}
.card{display:none;}
.ticket-head{text-align:center;padding-bottom:22px;border-bottom:1px dashed var(--line);}
.name{font-family:"Noto Serif TC",serif;font-size:20px;line-height:1.5;font-weight:500;margin-bottom:12px;overflow-wrap:anywhere;}
.status{display:inline-block;border-radius:999px;padding:5px 12px;background:#f2ebdd;color:#80643e;font-size:12px;}
.status.checked{background:#edf3eb;color:#50694b;}
.flow{text-align:center;padding:22px 0 20px;}
.flow h3{font-family:"Noto Serif TC",serif;font-size:22px;line-height:1.6;font-weight:500;margin-bottom:10px;text-wrap:balance;}
.flow p{font-size:14px;line-height:1.9;color:var(--soft);}
.flow p span{display:block;text-wrap:balance;}
.qr-wrap{display:none;justify-content:center;background:#fff;padding:10px;margin:0 auto 18px;width:190px;max-width:100%;}
#c-qr img,#c-qr canvas{display:block;width:170px;height:170px;max-width:100%;}
.row{display:flex;justify-content:space-between;gap:16px;padding:12px 0;border-top:1px solid var(--line);font-size:14px;}
.row span:first-child{color:var(--soft);flex-shrink:0;}
.row span:last-child{font-weight:500;text-align:right;overflow-wrap:anywhere;}
.again{display:none;margin:16px auto 0;background:transparent;border:0;text-decoration:underline;text-underline-offset:5px;color:var(--gold);font:14px "Noto Sans TC",sans-serif;padding:12px;min-height:44px;cursor:pointer;}
.home-nav{display:flex;justify-content:center;margin-top:6px;}
.back-home{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:10px 14px;color:var(--gold);font-size:13px;letter-spacing:.06em;text-decoration:underline;text-decoration-thickness:1px;text-underline-offset:6px;}
.back-home:hover{color:var(--ink);}
.footer{text-align:center;font:italic 19px "Cormorant Garamond",serif;color:var(--gold);margin-top:26px;}
@media(max-width:380px){body{padding:34px 16px 28px;}.panel{padding:26px 20px;}.names{font-size:22px;}.title{font-size:20px;}.floral{width:80px;}}
</style>
</head>
<body>
<img class="floral" src="/wedding/assets/images/floral-left.png" alt="">
<div class="box">
  <header class="header">
    <p class="eyebrow">WELCOME TO OUR WEDDING</p>
    <h1 class="names"><?= $groom ?><span>&amp;</span><?= $bride ?></h1>
    <div class="header-line"></div>
    <p class="sub">Better Together</p>
  </header>
  <form class="panel" id="view-form" onsubmit="event.preventDefault();doLookup();">
    <h2 class="title">查詢您的報到資訊</h2>
    <p class="welcome">很高興與您分享這一天</p>
    <div class="g">
      <label for="q-name">姓名</label>
      <input type="text" id="q-name" placeholder="請輸入填寫問卷時的姓名" autocomplete="name">
    </div>
    <div class="g">
      <label for="q-phone">電話（後四碼即可）</label>
      <input type="tel" id="q-phone" inputmode="numeric" placeholder="例：1234" maxlength="10" autocomplete="off">
    </div>
    <button class="btn" id="q-btn" type="submit">查詢報到資訊</button>
    <div class="err" id="q-err" role="alert"></div>
    <p class="help">查無資料時，請洽現場工作人員協助。</p>
  </form>
  <section class="panel card" id="view-card" aria-label="賓客報到資訊">
    <div class="ticket-head">
      <h2 class="name" id="c-name"></h2>
      <span class="status" id="c-status"></span>
    </div>
    <div class="flow">
      <h3 id="c-flow-title"></h3>
      <p id="c-flow-copy"></p>
    </div>
    <div class="qr-wrap" id="c-qr-wrap"><div id="c-qr" aria-label="出示此報到碼供工作人員掃描"></div></div>
    <div class="row"><span>出席人數</span><span id="c-count"></span></div>
    <div class="row"><span>活動類型</span><span id="c-event"></span></div>
    <div class="row"><span>餐點</span><span id="c-meal"></span></div>
    <div class="row" id="c-baby-row"><span>嬰兒座椅</span><span id="c-baby"></span></div>
    <div class="row"><span>紙本喜帖</span><span id="c-mail"></span></div>
    <div class="row" id="c-note-row"><span>備註</span><span id="c-note"></span></div>
  </section>
  <button class="again" id="c-again" type="button" onclick="resetLookup()">查詢其他人</button>
  <p class="footer">Thank you for being part of our story</p>
  <nav class="home-nav" aria-label="婚禮首頁"><a class="back-home" href="/wedding/index.php">返回婚禮首頁</a></nav>
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
function setFlowCopy(lines) {
  var copy = document.getElementById('c-flow-copy');
  copy.textContent = '';
  lines.forEach(function (text) {
    var line = document.createElement('span');
    line.textContent = text;
    copy.appendChild(line);
  });
}

async function doLookup() {
  var name = document.getElementById('q-name').value.trim();
  var phone = document.getElementById('q-phone').value.trim();
  var err = document.getElementById('q-err');
  var btn = document.getElementById('q-btn');
  if (btn.disabled) return;
  err.style.display = 'none';
  if (!name || !phone) {
    err.textContent = '請輸入姓名與電話';
    err.style.display = 'block';
    return;
  }
  btn.disabled = true;
  btn.textContent = '查詢中...';
  try {
    var res = await fetch('/wedding/checkin_lookup_submit.php', {
      method: 'POST',
      headers: {'Content-Type': 'application/x-www-form-urlencoded'},
      body: 'name=' + encodeURIComponent(name) + '&phone=' + encodeURIComponent(phone)
    });
    var data = await res.json();
    if (!data.ok) {
      err.textContent = data.error || '查詢失敗，請重試';
      err.style.display = 'block';
      return;
    }
    var g = data.data;
    document.getElementById('c-name').textContent = g.name + '，歡迎您';
    document.getElementById('c-count').textContent = g.headcount + ' 人';
    document.getElementById('c-event').textContent = g.event_type;
    document.getElementById('c-meal').textContent = g.meal;
    document.getElementById('c-baby-row').style.display = g.baby_seat > 0 ? 'flex' : 'none';
    document.getElementById('c-baby').textContent = g.baby_seat > 0 ? g.baby_seat + ' 張' : '';
    document.getElementById('c-mail').textContent = g.mail_invite ? '需要寄送' : '不需要';
    document.getElementById('c-note-row').style.display = g.note ? 'flex' : 'none';
    document.getElementById('c-note').textContent = g.note || '';
    var checked = !!g.checked_in;
    var status = document.getElementById('c-status');
    status.textContent = checked ? '報到完成' : '尚未報到';
    status.className = checked ? 'status checked' : 'status';
    document.getElementById('c-flow-title').textContent = checked ? '請等候專人引導入席' : '請先完成報到';
    setFlowCopy(checked
      ? ['您已完成報到，請於報到區稍候', '由工作人員協助帶往座位。']
      : ['請出示下方 QR Code，由工作人員掃描完成報到', '再由專人引導入席。']);
    var qrWrap = document.getElementById('c-qr-wrap');
    var qrBox = document.getElementById('c-qr');
    qrBox.textContent = '';
    qrWrap.style.display = 'none';
    if (!checked) {
      if (g.checkin_token && typeof QRCode !== 'undefined') {
        try {
          new QRCode(qrBox, {text: g.checkin_token, width: 170, height: 170, correctLevel: QRCode.CorrectLevel.H});
          qrWrap.style.display = 'flex';
        } catch (error) {
          qrBox.textContent = '';
        }
      }
      if (qrWrap.style.display === 'none') {
        setFlowCopy(['暫時無法顯示報到碼，', '請洽現場工作人員協助報到，', '再由專人引導入席。']);
      }
    }
    document.getElementById('view-form').style.display = 'none';
    document.getElementById('view-card').style.display = 'block';
    document.getElementById('c-again').style.display = 'block';
  } catch (error) {
    err.textContent = '網路錯誤，請重試，或直接洽現場工作人員協助';
    err.style.display = 'block';
  } finally {
    btn.disabled = false;
    btn.textContent = '查詢報到資訊';
  }
}

function resetLookup() {
  document.getElementById('view-form').style.display = 'block';
  document.getElementById('view-card').style.display = 'none';
  document.getElementById('c-again').style.display = 'none';
  document.getElementById('q-name').value = '';
  document.getElementById('q-phone').value = '';
  document.getElementById('q-err').style.display = 'none';
  document.getElementById('c-qr').textContent = '';
  document.getElementById('q-name').focus();
}
</script>
</body>
</html>
