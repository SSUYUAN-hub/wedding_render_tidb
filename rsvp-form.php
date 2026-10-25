<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/wedding_info.php';
require_once __DIR__ . '/includes/rsvp_gate.php';
header('Cache-Control: no-store');
if (session_status() === PHP_SESSION_NONE) session_start();

$wid = 1;
$db  = getDB();

$w = $db->prepare("SELECT * FROM weddings WHERE id = ?");
$w->execute([$wid]);
$w = $w->fetch();
if (!rsvp_is_open($w ?: [])) {
    require __DIR__ . '/includes/rsvp_closed.php';
    exit;
}

$groom = htmlspecialchars($w['groom'] ?? '新郎');
$bride = htmlspecialchars($w['bride'] ?? '新娘');
$venue = htmlspecialchars($w['venue'] ?? '');
$date  = $w['wedding_date'] ? date('Y 年 m 月 d 日', strtotime($w['wedding_date'])) : '';

$error     = '';
$submitted = false;

// 資料由 rsvp_submit.php 透過 AJAX 處理
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<title>出席回覆｜<?= htmlspecialchars(wedding_site_title($w ?: []), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></title>
<link rel="preload" as="image" href="/wedding/assets/images/hall.webp">
<link rel="preload" as="image" href="/wedding/assets/images/water.webp">
<link rel="preload" as="image" href="/wedding/assets/images/people-1.webp">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Noto+Serif+TC:wght@300;400&display=swap">
<style>
*{box-sizing:border-box;margin:0;padding:0;}
html,body{width:100%;min-height:100%;background:#1A1710;font-family:'Georgia','Times New Roman','Noto Serif TC','細明體',serif;}
html::-webkit-scrollbar,body::-webkit-scrollbar{display:none;}
html,body{-ms-overflow-style:none;scrollbar-width:none;}
.wi{width:100%;min-height:100vh;position:relative;display:flex;align-items:center;justify-content:center;}

/* 燙金裝飾 SVG 層 */
.deco-layer{
  position:fixed;inset:0;z-index:2;
  pointer-events:none;
  opacity:0;
  transition:opacity .8s ease;
}
.deco-layer.show{opacity:1;}

/* 英文短句 */
.tagline-en{
  font-size:clamp(14px,4.5vw,26px);letter-spacing:2px;
  color:#5A4A20;margin-bottom:10px;
  font-style:italic;
}
.tagline-en-lg{
  font-size:15px;letter-spacing:3px;
  color:#6A5A30;margin-top:45px;
  margin-bottom: 14px;
  font-style:italic;line-height:2;
  text-align:center;
}

/* 角落裝飾 */
.corner{position:absolute;width:40px;height:40px;}
.corner-tl{top:16px;left:16px;border-top:.5px solid #5A4A20;border-left:.5px solid #5A4A20;}
.corner-tr{top:16px;right:16px;border-top:.5px solid #5A4A20;border-right:.5px solid #5A4A20;}
.corner-bl{bottom:16px;left:16px;border-bottom:.5px solid #5A4A20;border-left:.5px solid #5A4A20;}
.corner-br{bottom:16px;right:16px;border-bottom:.5px solid #5A4A20;border-right:.5px solid #5A4A20;}

/* 封面 */
#page-cover{
  position:fixed;inset:0;z-index:30;width:100%;height:100vh;
  display:flex;flex-direction:column;align-items:center;justify-content:center;
  padding:20px 24px;text-align:center;
  animation:fadeUp 1.6s ease forwards;
}
@keyframes fadeUp{0%{opacity:0;transform:translateY(20px);}100%{opacity:1;transform:none;}}
#page-cover.hiding{animation:fadeOut .4s ease forwards;pointer-events:none;}
@keyframes fadeOut{to{opacity:0;}}
#cover-fx{position:absolute;inset:0;width:100%;height:100%;pointer-events:none;z-index:0;}
#page-cover > *:not(#cover-fx){position:relative;z-index:1;}

.pre{font-size:clamp(13px,4vw,22px);letter-spacing:3px;color:#9D9987;margin-bottom:16px;}
.names{font-size:clamp(30px,10vw,44px);font-weight:400;color:#C9A84C;letter-spacing:4px;line-height:1.6;white-space:nowrap;}
.amp{display:block;font-size:clamp(13px,3vw,18px);color:#7A6030;letter-spacing:3px;margin:6px 0;}
.div-row{display:flex;align-items:center;gap:10px;width:180px;margin:16px auto;}
.div-line{flex:1;height:.5px;background:#3A3520;}
.div-dia{width:5px;height:5px;background:#7A6030;transform:rotate(45deg);flex-shrink:0;}
.tagline{font-size:clamp(14px,3.8vw,20px);color:#8A8060;letter-spacing:2px;line-height:2.2;margin-bottom:28px;}
.tagline strong{color:#C9A84C;font-weight:400;font-size:clamp(16px,4.2vw,22px);display:block;margin-bottom:8px;letter-spacing:2px;}
.join-btn{padding:12px 32px;border:1px solid #8B6F3A;color:#C9A84C;font-family:inherit;font-size:clamp(11px,2.5vw,13px);letter-spacing:4px;background:transparent;cursor:pointer;transition:all .3s;}
.join-btn:hover,.join-btn:active{background:#8B6F3A;color:#1A1710;}

/* 揭幕 */
.curtain{position:fixed;top:0;bottom:0;width:50%;z-index:20;background:#0A0900;pointer-events:none;transition:transform 1.4s cubic-bezier(.77,0,.18,1);}
.cl{left:0;}
.cr{right:0;}
.cl.open{transform:translateX(-100%);}
.cr.open{transform:translateX(100%);}

/* 活動選擇頁 */
#page-event{
  position:fixed;inset:0;z-index:10;
  display:none;flex-direction:column;align-items:center;justify-content:center;
  padding:16px 32px;
  overflow-y:auto;
}

.ev-title{font-size:15px;letter-spacing:5px;color:#C9A84C;margin-bottom:20px;text-align:center;flex-shrink:0;}

.ev-cards{
  display:grid;
  grid-template-columns:minmax(0,1fr) minmax(0,1fr);
  gap:10px;
  width:100%;max-width:560px;
  margin-bottom:16px;
  flex-shrink:0;
}
@media(max-width:600px){
  .ev-cards{grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:8px;width:100%;}
  .ev-card{padding:12px 16px;}
  .ev-card-name{font-size:13px;letter-spacing:1px;min-height:auto;}
  .ev-time{font-size:11px;min-width:44px;}
  .ev-desc{font-size:12px;}
  .ev-note{font-size:11px;}
  .ev-cards{max-width:100%;}
}

.ev-card{
  background:#252318;
  border:1px solid #3A3520;
  padding:20px 16px;
  cursor:pointer;
  transition:all .25s;
  position:relative;
  text-align:center;
  box-sizing:border-box;
  min-width:0;
}
.ev-card:hover{border-color:#8B6F3A;}
.ev-card.selected{border-color:#C9A84C;background:#2A2518;}
.ev-card.selected::after{
  content:'✓';
  position:absolute;top:10px;right:12px;
  font-size:14px;color:#C9A84C;
}

.name-mobile{display:none;}
.name-desktop{display:inline;}
@media(max-width:600px){
  .name-mobile{display:inline;}
  .name-desktop{display:none;}
}
.ev-card-name{
  font-size:clamp(12px,2.5vw,18px);
  color:#C9A84C;letter-spacing:2px;
  line-height:1.6;margin-bottom:14px;
  min-height:48px;display:flex;align-items:center;justify-content:center;
}

.ev-divider{height:.5px;background:#3A3520;margin-bottom:14px;}

.ev-schedule{}
.ev-row{
  display:flex;align-items:flex-start;gap:10px;
  margin-bottom:10px;font-size:clamp(11px,2vw,18px);
  text-align:left;
  min-width:0;
}
.ev-time{
  color:#8B6F3A;letter-spacing:1px;
  white-space:nowrap;flex-shrink:0;
  min-width:48px;
}
.ev-desc{color:#8A8060;letter-spacing:1px;line-height:1.6;min-width:0;flex:1;}

.ev-note{
  font-size:15px;color:#5A5030;
  letter-spacing:1px;margin-top:10px;
  line-height:1.8;text-align:left;
}

.ev-detail-btn{
  display:inline-flex;align-items:center;justify-content:center;gap:6px;
  width:100%;min-width:0;margin-top:14px;padding:12px 18px;
  border:1px solid #6A5A30;color:#8B7D55;
  font-family:inherit;font-size:18px;letter-spacing:1px;line-height:1;
  background:rgba(139,111,58,0.08);cursor:pointer;transition:all .25s;
  white-space:nowrap;
  -webkit-appearance:none;appearance:none;border-radius:0;box-sizing:border-box;
}
.ev-detail-text{min-width:0;}
.ev-detail-icon{flex-shrink:0;display:inline-flex;align-items:center;justify-content:center;width:16px;height:16px;overflow:hidden;} .ev-detail-icon svg{width:100%;height:100%;display:block;}
.ev-detail-btn:hover{border-color:#8B6F3A;color:#C9A84C;}
@media(max-width:600px){
  .ev-detail-btn{font-size:14px;letter-spacing:0;gap:4px;padding:10px 6px;white-space:nowrap;}
  .ev-detail-icon{width:14px;height:14px;}
}

/* 儀程頁 */
#page-schedule{
  position:fixed;inset:0;z-index:10;
  display:none;flex-direction:column;align-items:center;
  padding:16px;
  overflow-y:auto;
  background-image:url('/wedding/assets/images/water.webp');
  background-size:cover;
  background-position:center;
}
#page-schedule::before{
  content:'';
  position:fixed;inset:0;
  background:rgba(5,10,15,0.80);
  z-index:0;
  pointer-events:none;
}
#page-schedule > *{position:relative;z-index:1;}
.sch-header{
  width:100%;max-width:min(540px, calc(100vw - 32px));
  display:flex;align-items:center;justify-content:space-between;
  margin-top:16px;margin-bottom:20px;flex-shrink:0;
}
.sch-title{font-size:22px;letter-spacing:5px;color:#C9A84C;text-shadow:0 0 20px rgba(201,168,76,0.5);white-space:nowrap;}
.sch-back{
  font-family:inherit;font-size:16px;letter-spacing:2px;
  color:#A89060;background:rgba(20,16,8,0.6);border:.5px solid #5A4A20;
  padding:8px 16px;cursor:pointer;transition:all .2s;backdrop-filter:blur(4px);
  white-space:nowrap;flex-shrink:0;
}
.sch-back:hover{border-color:#C9A84C;color:#C9A84C;}
@media(max-width:600px){
  .sch-title{font-size:15px;letter-spacing:1px;}
  .sch-back{font-size:13px;padding:7px 10px;letter-spacing:1px;}
}

.sch-table{width:100%;max-width:min(540px, calc(100vw - 32px));flex-shrink:0;}
.sch-row{
  display:grid;grid-template-columns:clamp(90px,25vw,120px) 1fr;
  border-bottom:.5px solid rgba(90,74,32,0.4);
  padding:14px 0;
}
.sch-row:last-child{border-bottom:none;}
.sch-time{
  font-size:14px;color:#C9A84C;letter-spacing:0px;
  padding-right:10px;line-height:1.8;
  text-shadow:0 0 8px rgba(201,168,76,0.4);
  white-space:nowrap;
}
.sch-items{font-size:14px;color:#C8B888;letter-spacing:0px;line-height:1.8;text-shadow:0 1px 4px rgba(0,0,0,0.9);}
.sch-sub{
  margin-top:6px;padding-left:14px;
  border-left:.5px solid #5A4A20;
}
.sch-sub-item{
  font-size:14px;color:#A89870;letter-spacing:1px;
  line-height:2.2;text-shadow:0 1px 4px rgba(0,0,0,0.9);
}
.sch-sub-item::before{content:'· ';color:#8B6F3A;}

.sch-footer{
  width:100%;max-width:min(540px, calc(100vw - 32px));margin-top:16px;flex-shrink:0;
}
.sch-confirm-btn{
  width:100%;padding:14px;
  border:.5px solid #8B6F3A;color:#C9A84C;
  font-family:inherit;font-size:14px;letter-spacing:4px;
  background:rgba(20,16,8,0.6);cursor:pointer;transition:all .2s;
  backdrop-filter:blur(4px);
}
.sch-confirm-btn:hover,.sch-confirm-btn:active{background:#8B6F3A;color:#1A1710;}

.next-btn{
  width:100%;max-width:560px;padding:13px;
  border:.5px solid #3A3520;color:#5A5030;
  font-family:inherit;font-size:20px;letter-spacing:4px;
  background:transparent;cursor:not-allowed;transition:all .3s;
  flex-shrink:0;
}
.next-btn.active{border-color:#8B6F3A;color:#C9A84C;cursor:pointer;}
.next-btn.active:hover,.next-btn.active:active{background:#8B6F3A;color:#1A1710;}

/* 問卷頁
   背景圖不要放在 #page-form 本身用 background-attachment:fixed 做，
   這個屬性在 iOS Safari 上內容捲動超過一個螢幕高時常常會算錯範圍，
   捲到某個位置畫面會突然斷層變色。改成放在本來就有的 ::before
   這層「永遠貼齊螢幕」的遮罩圖層上（跟感謝頁 #page-thanks 同樣做法），
   用疊加漸層的方式把暗色調跟背景圖合成在同一層，不受內容捲動影響 */
#page-form, #page-match{
  position:relative;z-index:50;width:100%;
  display:none;flex-direction:column;align-items:center;
  min-height:100vh;
  padding:24px 16px 48px;
}
#page-form::before, #page-match::before{
  content:'';
  position:fixed;inset:0;
  background-image:linear-gradient(rgba(10,8,2,0.78),rgba(10,8,2,0.78)),url('/wedding/assets/images/hall.webp');
  background-size:cover;
  background-position:center;
  z-index:0;
}
#page-form > *, #page-match > *{position:relative;z-index:1;}
#page-form.show, #page-match.show{display:flex;animation:fadeUp .6s ease forwards;}

.match-card{width:100%;max-width:min(400px, calc(100vw - 32px));background:rgba(37,35,24,0.85);border:.5px solid #5A4A20;backdrop-filter:blur(4px);padding:14px 16px;margin-bottom:10px;display:flex;justify-content:space-between;align-items:center;cursor:pointer;transition:all .2s;flex-shrink:0;}
.match-card.picked{border-color:#C9A84C;background:rgba(42,37,24,0.95);box-shadow:0 0 8px rgba(201,168,76,0.2);}
.match-card .mname{font-size:17px;letter-spacing:1px;color:#E8D898;}
.match-card.none .mname{color:#8A8060;}
.match-card .mtag{font-size:12.5px;letter-spacing:.5px;color:#8B6F3A;margin-top:4px;}
.match-pick{width:18px;height:18px;border-radius:999px;border:1.5px solid #5A4A20;flex-shrink:0;margin-left:10px;}
.match-card.picked .match-pick{border-color:#C9A84C;background:#C9A84C;}

.f-title{font-size:22px;letter-spacing:4px;color:#C9A84C;margin-bottom:16px;margin-top:16px;flex-shrink:0;text-align:center;text-shadow:0 0 20px rgba(201,168,76,0.5);}
.f-selected{font-size:18px;color:#C9A84C;letter-spacing:2px;margin-bottom:16px;text-align:center;flex-shrink:0;background:rgba(139,111,58,0.2);padding:8px 16px;border:.5px solid #8B6F3A;line-height:1.6;}
.f-g{width:100%;max-width:min(400px, calc(100vw - 32px));margin-bottom:14px;flex-shrink:0;}
.f-g label{display:block;font-size:16px;letter-spacing:2px;color:#A89060;margin-bottom:7px;text-shadow:0 1px 4px rgba(0,0,0,0.8);}
.f-g input,.f-g select{width:100%;background:rgba(37,35,24,0.85);border:.5px solid #5A4A20;padding:13px 14px;color:#E8D898;font-family:inherit;font-size:16px;outline:none;transition:border-color .2s;-webkit-appearance:none;border-radius:0;backdrop-filter:blur(4px);}
.f-g input:focus,.f-g select:focus{border-color:#C9A84C;box-shadow:0 0 0 1px rgba(201,168,76,0.3);}
.f-g input::placeholder{color:#5A5030;}
.r-row{display:grid;grid-template-columns:1fr 1fr;gap:8px;}
.r-item{position:relative;}
.r-item input[type=radio]{position:absolute;opacity:0;width:0;height:0;}
.r-item label{display:flex;align-items:center;justify-content:center;padding:13px 6px;background:rgba(37,35,24,0.85);border:.5px solid #5A4A20;font-size:15px;letter-spacing:1px;color:#8A8060;cursor:pointer;transition:all .2s;margin-bottom:0;text-align:center;backdrop-filter:blur(4px);}
.r-item input:checked+label{border-color:#C9A84C;color:#C9A84C;background:rgba(42,37,24,0.95);box-shadow:0 0 8px rgba(201,168,76,0.2);}
.err{font-size:13px;color:#E05050;letter-spacing:1px;min-height:20px;margin-top:4px;text-shadow:0 1px 4px rgba(0,0,0,0.8);}
.sub-btn{width:100%;max-width:min(400px, calc(100vw - 32px));padding:14px;border:.5px solid #8B6F3A;color:#C9A84C;font-family:inherit;font-size:18px;letter-spacing:4px;background:rgba(20,16,8,0.6);cursor:pointer;margin-top:8px;transition:all .2s;flex-shrink:0;-webkit-appearance:none;border-radius:0;backdrop-filter:blur(4px);}
.sub-btn:hover,.sub-btn:active{background:#8B6F3A;color:#1A1710;}

/* 確認頁 */
#page-confirm{
  position:fixed;inset:0;z-index:50;
  display:none;flex-direction:column;align-items:center;
  padding:32px 48px 32px;
  overflow-y:auto;
}
.confirm-title{font-size:22px;letter-spacing:5px;color:#C9A84C;margin-bottom:16px;margin-top:32px;text-align:center;text-shadow:0 0 20px rgba(201,168,76,0.4);}
.confirm-box{
  width:100%;max-width:min(400px,calc(100vw - 32px));
  background:rgba(37,35,24,0.85);
  border:.5px solid #5A4A20;
  backdrop-filter:blur(4px);
  margin-bottom:10px;
}
.confirm-box-title{
  font-size:18px;letter-spacing:3px;color:#8B6F3A;
  padding:10px 16px;border-bottom:.5px solid #3A3520;
}
.confirm-row{
  display:flex;justify-content:space-between;align-items:center;
  padding:9px 16px;border-bottom:.5px solid #2A2518;
  font-size:16px;
}
.confirm-row:last-child{border-bottom:none;}
.confirm-label{color:#6A6040;letter-spacing:1px;font-size:16px;}
.confirm-value{color:#D8C898;letter-spacing:1px;text-align:right;}
.confirm-event{
  width:100%;max-width:min(400px,calc(100vw - 32px));
  background:rgba(42,37,20,0.9);
  border:.5px solid #8B6F3A;
  padding:10px 16px;
  font-size:18px;color:#C9A84C;letter-spacing:2px;
  text-align:center;margin-bottom:12px;
  backdrop-filter:blur(4px);
  line-height:1.6;
}
.confirm-btns{width:100%;max-width:min(400px,calc(100vw - 32px));margin-bottom:16px;}
@media(max-width:600px){
  .confirm-event{font-size:14px;letter-spacing:0.5px;}
  .f-selected{font-size:14px;letter-spacing:0.5px;}
}

/* 感謝 */
#page-thanks{
  position:fixed;inset:0;z-index:10;
  display:none;flex-direction:column;align-items:center;justify-content:center;
  padding:40px 24px;text-align:center;
  background-image:url('/wedding/assets/images/people-1.webp');
  background-size:cover;
  background-position:center 71%;
  overflow:hidden;
}
#page-thanks::before{
  content:'';
  position:absolute;inset:0;
  background:rgba(10,8,2,0.70);
  z-index:0;
}
#page-thanks > *{position:relative;z-index:1;}
#page-thanks.show{display:flex;animation:fadeUp .8s ease forwards;}
#t-qr-block{margin-top:28px;}
.t-ring{width:56px;height:56px;border:.5px solid #8B6F3A;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:22px;margin-bottom:18px;}
.t-h{font-size:clamp(16px,4vw,22px);color:#C9A84C;letter-spacing:4px;margin-bottom:80px;font-weight:300;}
.t-p{font-size:clamp(14px,3.5vw,18px);color:#9D9987;letter-spacing:2px;line-height:2.2;}
.t-p strong{color:#C9A84C;font-weight:400;font-size:clamp(16px,4vw,20px);letter-spacing:2px;}
.t-qr-title{font-size:clamp(15px,4.5vw,20px);letter-spacing:2px;color:#E0BB66;margin-bottom:12px;font-weight:500;}
.t-qr-hint{font-size:clamp(14px,4vw,20px);letter-spacing:1px;color:#F2E8CC;margin-top:14px;line-height:1.9;}
@media(max-width:768px){
  /* 感謝頁手機版改成「上方問候文字靠上、QR Code 區塊靠下」，不再整塊置中：
     #t-qr-block 用 margin-top:auto 把它推到容器最下面（flexbox 自動留白技巧），
     會自動吃掉中間所有多出來的空間，不用猜固定數字，也不會讓畫面需要捲動
     （真的完全沒有多餘空間時，margin:auto 會自動變成 0，退回原本緊貼的樣子，不會把內容擠出畫面） */
  #page-thanks{background-position:center 75%;padding:18px 24px;justify-content:flex-start;}
  #page-schedule{background-position:center;}
  /* 以下僅手機版縮小間距，避免感謝頁內容超出畫面需要捲動 */
  .t-ring{width:40px;height:40px;font-size:16px;margin-bottom:8px;}
  .t-h{margin-bottom:6px;}
  .tagline-en-lg{margin-top:6px;margin-bottom:6px;line-height:1.5;}
  .t-p{line-height:1.7;}
  .thx-br2{display:none;}
  .t-p strong{display:inline-block;margin-top:6px;}
  #t-qr-block{margin-top:auto;padding-top:24px;}
  .t-qr-title{margin-bottom:6px;}
  #t-qr-canvas{padding:6px;}
  #t-qr-canvas canvas,#t-qr-canvas img{width:128px!important;height:128px!important;}
  .t-qr-hint{margin-top:6px;line-height:1.5;}
}
/* 紙本喜帖 */
.mail-toggle-label{display:flex;align-items:center;gap:8px;}
.mail-badge{font-size:10px;letter-spacing:1px;color:#1A1710;background:#C9A84C;padding:2px 6px;}
.mail-summary{background:rgba(139,111,58,0.15);border:.5px solid #8B6F3A;padding:12px 14px;margin-top:10px;}
.mail-summary-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;}
.mail-summary-title{font-size:14px;letter-spacing:1px;color:#C9A84C;}
.mail-summary-edit{font-size:13px;letter-spacing:1px;color:#A89060;text-decoration:underline;cursor:pointer;background:none;border:none;font-family:inherit;padding:0;}
.mail-summary-body{font-size:14px;letter-spacing:1px;color:#D8C898;line-height:1.8;}

.modal-overlay{position:fixed;inset:0;z-index:100;background:rgba(8,6,2,0.72);display:none;align-items:center;justify-content:center;padding:24px;}
.modal-overlay.show{display:flex;}
.modal-box{width:100%;max-width:340px;background:#211D12;border:.5px solid #8B6F3A;box-shadow:0 12px 40px rgba(0,0,0,0.6);padding:24px 22px;}
.modal-title{font-size:19px;letter-spacing:3px;color:#C9A84C;text-align:center;margin-bottom:4px;text-shadow:0 0 16px rgba(201,168,76,0.4);}
.modal-sub{font-size:13px;letter-spacing:1px;color:#6A6040;text-align:center;margin-bottom:20px;}
.modal-g{margin-bottom:14px;}
.modal-g label{display:block;font-size:15px;letter-spacing:2px;color:#A89060;margin-bottom:7px;}
.modal-g input,.modal-g textarea{width:100%;background:rgba(37,35,24,0.85);border:.5px solid #5A4A20;padding:12px 13px;color:#E8D898;font-family:inherit;font-size:15px;outline:none;resize:none;-webkit-appearance:none;border-radius:0;}
.modal-g input:focus,.modal-g textarea:focus{border-color:#C9A84C;box-shadow:0 0 0 1px rgba(201,168,76,0.3);}
.modal-g textarea{min-height:66px;line-height:1.7;}
.modal-err{font-size:13px;color:#E05050;letter-spacing:1px;min-height:18px;margin-top:-6px;margin-bottom:8px;}
.modal-btns{display:grid;grid-template-columns:1fr 1fr;gap:10px;}
.modal-btn{padding:12px;border:.5px solid #3A3520;color:#6A6040;font-size:15px;letter-spacing:2px;background:rgba(20,16,8,0.6);text-align:center;cursor:pointer;font-family:inherit;-webkit-appearance:none;border-radius:0;}
.modal-btn.primary{border-color:#8B6F3A;background:#8B6F3A;color:#1A1710;}
</style>
</head>
<body>
<div class="wi">

  <!-- 燙金裝飾層 -->
  <div class="deco-layer" id="deco-layer">
  <svg width="100%" height="100%" viewBox="0 0 100 100" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg">
    <line x1="8" y1="4" x2="92" y2="4" stroke="#5A4A20" stroke-width="0.08" opacity="0.6"/>
    <line x1="8" y1="4.6" x2="92" y2="4.6" stroke="#8B6F3A" stroke-width="0.03" opacity="0.4"/>
    <line x1="8" y1="96" x2="92" y2="96" stroke="#5A4A20" stroke-width="0.08" opacity="0.6"/>
    <line x1="8" y1="96.6" x2="92" y2="96.6" stroke="#8B6F3A" stroke-width="0.03" opacity="0.4"/>
    <polygon points="50,2.2 51.2,4 50,5.8 48.8,4" fill="#7A6030" opacity="0.7"/>
    <polygon points="50,2.8 50.8,4 50,5.2 49.2,4" fill="#C9A84C" opacity="0.5"/>
    <polygon points="50,94.2 51.2,96 50,97.8 48.8,96" fill="#7A6030" opacity="0.7"/>
    <polygon points="50,94.8 50.8,96 50,97.2 49.2,96" fill="#C9A84C" opacity="0.5"/>
    <line x1="4" y1="8" x2="4" y2="92" stroke="#5A4A20" stroke-width="0.08" opacity="0.6"/>
    <line x1="97" y1="8" x2="97" y2="92" stroke="#5A4A20" stroke-width="0.08" opacity="0.6"/>
    <polygon points="2.2,50 4,51.2 5.8,50 4,48.8" fill="#7A6030" opacity="0.7"/>
    <polygon points="95.2,50 97,51.2 98.8,50 97,48.8" fill="#7A6030" opacity="0.7"/>
    <path d="M8,4 Q8,8 4,8" fill="none" stroke="#7A6030" stroke-width="0.1" opacity="0.7"/>
    <path d="M12,4 Q12,12 4,12" fill="none" stroke="#5A4A20" stroke-width="0.06" opacity="0.4"/>
    <circle cx="8" cy="4" r="0.3" fill="#C9A84C" opacity="0.8"/>
    <path d="M92,4 Q92,8 97,8" fill="none" stroke="#7A6030" stroke-width="0.1" opacity="0.7"/>
    <path d="M88,4 Q88,12 97,12" fill="none" stroke="#5A4A20" stroke-width="0.06" opacity="0.4"/>
    <circle cx="92" cy="4" r="0.3" fill="#C9A84C" opacity="0.8"/>
    <path d="M8,96 Q8,92 4,92" fill="none" stroke="#7A6030" stroke-width="0.1" opacity="0.7"/>
    <path d="M12,96 Q12,88 4,88" fill="none" stroke="#5A4A20" stroke-width="0.06" opacity="0.4"/>
    <circle cx="8" cy="96" r="0.3" fill="#C9A84C" opacity="0.8"/>
    <path d="M92,96 Q92,92 97,92" fill="none" stroke="#7A6030" stroke-width="0.1" opacity="0.7"/>
    <path d="M88,96 Q88,88 97,88" fill="none" stroke="#5A4A20" stroke-width="0.06" opacity="0.4"/>
    <circle cx="92" cy="96" r="0.3" fill="#C9A84C" opacity="0.8"/>
    <line x1="8" y1="4" x2="20" y2="4" stroke="#C9A84C" stroke-width="0.05" opacity="0.5"/>
    <line x1="80" y1="4" x2="92" y2="4" stroke="#C9A84C" stroke-width="0.05" opacity="0.5"/>
    <line x1="8" y1="96" x2="20" y2="96" stroke="#C9A84C" stroke-width="0.05" opacity="0.5"/>
    <line x1="80" y1="96" x2="92" y2="96" stroke="#C9A84C" stroke-width="0.05" opacity="0.5"/>
  </svg>
  </div>

  <!-- 第一頁：封面 -->
  
  <div id="page-cover">
    <canvas id="cover-fx"></canvas>
    <div class="tagline-en">Two souls, one heart · one love, forever</div>
    <div class="pre">Wedding Invitation</div>
    <div class="names"><?= $groom ?> <span class="amp">&amp;</span> <?= $bride ?></div>
    <div class="div-row"><div class="div-line"></div><div class="div-dia"></div><div class="div-line"></div></div>
    <div class="tagline">
      <strong>敬邀您一同參與我們的幸福瞬間</strong>
      <?= $date ?>・<?= $venue ?>
    </div>
    <button class="join-btn" onclick="startReveal()">我 要 參 加</button>
    <div class="tagline-en" style="margin-top:16px;margin-bottom:0;">Forever begins today</div>
  </div>

  <!-- 揭幕 -->
  <div class="curtain cl" id="cl"></div>
  <div class="curtain cr" id="cr"></div>

  <!-- 第二頁：活動選擇 -->

  <div id="page-event">
    <div class="tagline-en" style="margin-bottom:8px;">Join us as we celebrate our love</div>
    <div class="ev-title">— 請選擇您要參加的活動 —</div>
    <div class="ev-cards">
      <div class="ev-card" id="card-full" onclick="selectEvent('full')">
        <div class="ev-card-name">
          <span class="name-desktop">永恆水教堂<br>證婚儀式及婚禮晚宴</span>
          <span class="name-mobile">永恆水教堂<br>證婚儀式<br>及婚禮晚宴</span>
        </div>
        <div class="ev-divider"></div>
        <div class="ev-schedule">
          <div class="ev-row"><div class="ev-time">15:30</div><div class="ev-desc">證婚儀式</div></div>
          <div class="ev-row"><div class="ev-time">17:30</div><div class="ev-desc">晚宴會場報到</div></div>
          <div class="ev-row"><div class="ev-time">18:00</div><div class="ev-desc">晚宴開始</div></div>
        </div>
        <div class="ev-note">＊包含證婚儀式及婚禮晚宴</div>
        <button class="ev-detail-btn" onclick="showSchedule(event)"><span class="ev-detail-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><rect x="6" y="4" width="12" height="17" rx="1"/><rect x="9" y="2.3" width="6" height="3" rx="1"/><line x1="8.5" y1="10" x2="15.5" y2="10"/><line x1="8.5" y1="13.5" x2="15.5" y2="13.5"/><line x1="8.5" y1="17" x2="12.5" y2="17"/></svg></span><span class="ev-detail-text">查看詳細儀程</span></button>
      </div>
      <div class="ev-card" id="card-dinner" onclick="selectEvent('dinner')">
        <div class="ev-card-name">婚禮晚宴</div>
        <div class="ev-divider"></div>
        <div class="ev-schedule">
          <div class="ev-row"><div class="ev-time">17:30</div><div class="ev-desc">晚宴會場報到</div></div>
          <div class="ev-row"><div class="ev-time">18:00</div><div class="ev-desc">晚宴開始</div></div>
        </div>
        <div class="ev-note">＊僅參加婚禮晚宴</div>
      </div>
    </div>
    <button class="next-btn" id="next-btn" onclick="goToForm()">我 要 參 加 此 活 動</button>
  </div>

  <!-- 儀程頁 -->
  <div id="page-schedule">
    <div class="sch-header">
      <div class="sch-title">— 永恆水教堂證婚儀式 —</div>
      <button class="sch-back" onclick="showPage('page-event')">← 返回</button>
    </div>
    <div class="sch-table">
      <div class="sch-row"><div class="sch-time">15:20–15:30</div><div class="sch-items">觀禮來賓報到及就座</div></div>
      <div class="sch-row"><div class="sch-time">15:30–15:35</div><div class="sch-items">花童、伴娘、伴郎入場</div></div>
      <div class="sch-row">
        <div class="sch-time">15:35–16:05</div>
        <div class="sch-items">儀式進行
          <div class="sch-sub">
            <div class="sch-sub-item">新郎進場</div>
            <div class="sch-sub-item">新娘由父親牽手進場</div>
            <div class="sch-sub-item">證婚人宣讀誓詞</div>
            <div class="sch-sub-item">新郎及新娘宣誓</div>
            <div class="sch-sub-item">交換信物</div>
            <div class="sch-sub-item">簽署證書</div>
            <div class="sch-sub-item">男女方家屬及新人共同點燃同心燭</div>
            <div class="sch-sub-item">感恩獻花</div>
          </div>
        </div>
      </div>
      <div class="sch-row"><div class="sch-time">16:05</div><div class="sch-items">親友移動至水教堂外方等待</div></div>
      <div class="sch-row"><div class="sch-time">16:05–16:10</div><div class="sch-items">新人步出禮堂，親友灑花迎接</div></div>
      <div class="sch-row"><div class="sch-time">16:10–16:30</div><div class="sch-items">親友及新人合影留念</div></div>
    </div>
    <div class="sch-footer">
      <button class="sch-confirm-btn" onclick="selectEventAndProceed()">✓ 我要參加此活動</button>
    </div>
  </div>

  <!-- 第三頁：問卷 -->
  <div id="page-form" <?= $error ? 'style="display:flex;opacity:1;"' : '' ?>>
    <div class="f-title">— 出席回覆 —</div>
    <div class="f-selected" id="f-selected"><?= $error ? htmlspecialchars($_POST['event_label'] ?? '') : '' ?></div>
    <form id="rsvp-form" style="width:100%;max-width:380px;display:flex;flex-direction:column;align-items:center;flex-wrap:wrap;">
      <input type="hidden" name="event_type" id="h-event-type" value="<?= htmlspecialchars($_POST['event_type'] ?? 'dinner') ?>">
      <input type="hidden" name="event_label" id="h-event-label" value="<?= htmlspecialchars($_POST['event_label'] ?? '') ?>">
      <input type="hidden" name="matched_guest_id" id="h-matched-id" value="">
      <input type="hidden" name="matched_ticket" id="h-matched-ticket" value="">
      <div class="f-g">
        <label>您的姓名</label>
        <input type="text" name="name" id="f-name" value="<?= htmlspecialchars($_POST['name'] ?? '') ?>" placeholder="請輸入姓名" autocomplete="name">
        <div class="err" id="e-msg"><?= htmlspecialchars($error) ?></div>
      </div>
      <div class="f-g">
        <label>聯絡電話</label>
        <input type="tel" name="phone" id="f-phone" value="<?= htmlspecialchars($_POST['phone'] ?? '') ?>" placeholder="09xxxxxxxx" autocomplete="tel" maxlength="10">
        <div class="err" id="e-phone"></div>
      </div>
      <div class="f-g">
        <label>出席人數（含本人）</label>
        <select name="count" id="f-count" onchange="toggleOther(this.value)">
          <?php for($i=1;$i<=6;$i++): ?>
          <option value="<?= $i ?>" <?= (($_POST['count']??1)==$i)?'selected':'' ?>><?= $i ?> 人</option>
          <?php endfor; ?>
          <option value="7" <?= (($_POST['count']??1)==7)?'selected':'' ?>>其他</option>
        </select>
      </div>
      <div class="f-g" id="g-other" style="display:none">
        <label>請輸入實際人數</label>
        <input type="number" name="count_other" id="f-count-other" min="7" max="99" placeholder="請輸入人數" value="<?= htmlspecialchars($_POST['count_other']??'') ?>">
        <div class="err" id="e-count-other"></div>
      </div>
      <div class="f-g">
        <label>嬰兒座椅(一張就佔1位，請酌量取用唷)</label>
        <div class="r-row">
          <div class="r-item"><input type="radio" name="baby_seat" id="bs-no" value="" <?= !isset($_POST['baby_seat'])?'checked':'' ?>><label for="bs-no">不需要</label></div>
          <div class="r-item"><input type="radio" name="baby_seat" id="bs-yes" value="1" <?= isset($_POST['baby_seat'])?'checked':'' ?>><label for="bs-yes">需要</label></div>
        </div>
      </div>
      <div class="f-g">
        <label class="mail-toggle-label">紙本喜帖</label>
        <div class="r-row">
          <div class="r-item"><input type="radio" name="mail_invite" id="mi-no" value="" <?= !isset($_POST['mail_invite'])?'checked':'' ?> onchange="toggleMailInvite(false)"><label for="mi-no">不需要</label></div>
          <div class="r-item"><input type="radio" name="mail_invite" id="mi-yes" value="1" <?= isset($_POST['mail_invite'])?'checked':'' ?> onchange="toggleMailInvite(true)"><label for="mi-yes">需要</label></div>
        </div>
        <input type="hidden" name="mail_recipient" id="f-mail-recipient" value="<?= htmlspecialchars($_POST['mail_recipient'] ?? '') ?>">
        <input type="hidden" name="mail_address" id="f-mail-address" value="<?= htmlspecialchars($_POST['mail_address'] ?? '') ?>">
        <div class="mail-summary" id="g-mail-summary" style="display:none">
          <div class="mail-summary-head">
            <div class="mail-summary-title">✓ 已填寫收件資訊</div>
            <button type="button" class="mail-summary-edit" onclick="openMailModal()">重新填寫</button>
          </div>
          <div class="mail-summary-body" id="mail-summary-text"></div>
        </div>
      </div>
      <div class="f-g">
        <label>餐點偏好</label>
        <div class="r-row" style="grid-template-columns:1fr 1fr 1fr;">
          <div class="r-item"><input type="radio" name="meal" id="mn" value="normal" <?= (($_POST['meal']??'normal')==='normal')?'checked':'' ?> onchange="toggleMixedMeal(this.value)"><label for="mn">葷食</label></div>
          <div class="r-item"><input type="radio" name="meal" id="mv" value="vegetarian" <?= (($_POST['meal']??'')==='vegetarian')?'checked':'' ?> onchange="toggleMixedMeal(this.value)"><label for="mv">素食</label></div>
          <div class="r-item"><input type="radio" name="meal" id="mm" value="mixed" <?= (($_POST['meal']??'')==='mixed')?'checked':'' ?> onchange="toggleMixedMeal(this.value)"><label for="mm">葷素皆有</label></div>
        </div>
      </div>
      <div class="f-g" id="g-mixed" style="display:none">
        <label>請填寫葷食及素食人數</label>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
          <div>
            <div style="font-size:14px;color:#6A6040;letter-spacing:1px;margin-bottom:6px;">葷食人數</div>
            <input type="number" name="meat_count" id="f-meat" min="0" max="99" placeholder="0" value="<?= htmlspecialchars($_POST['meat_count']??'') ?>" style="text-align:center;">
          </div>
          <div>
            <div style="font-size:14px;color:#6A6040;letter-spacing:1px;margin-bottom:6px;">素食人數</div>
            <input type="number" name="veg_count" id="f-veg" min="0" max="99" placeholder="0" value="<?= htmlspecialchars($_POST['veg_count']??'') ?>" style="text-align:center;">
          </div>
        </div>
        <div class="err" id="e-meal"></div>
      </div>
      <button type="button" class="sub-btn" onclick="backToEvent()" style="border-color:#3A3520;color:#6A6040;margin-bottom:8px;order:1;">← 重 新 選 擇 活 動</button>
      <button type="button" class="sub-btn" onclick="submitForm()" style="margin-top:0;order:2;">確 認 出 席</button>
    </form>
  </div>

  <!-- 同名確認頁 -->
  <div id="page-match">
    <div class="f-title">— 確認是哪一位 —</div>
    <div class="f-selected" id="match-sub"></div>
    <div id="match-list" style="width:100%;max-width:min(400px, calc(100vw - 32px));"></div>
    <button type="button" class="sub-btn" onclick="showPage('page-form')" style="border-color:#3A3520;color:#6A6040;margin-bottom:8px;order:1;">← 返 回 修 改</button>
    <button type="button" class="sub-btn" onclick="confirmMatchAndContinue()" style="margin-top:0;order:2;">確 認 並 繼 續 填 寫</button>
  </div>

  <!-- 確認頁 -->
  <div id="page-confirm">
    <div class="confirm-title">— 確認出席資料 —</div>
    <div class="confirm-event" id="confirm-event"></div>
    <div class="confirm-box">
      <div class="confirm-box-title">出席資料</div>
      <div class="confirm-row"><span class="confirm-label">姓名</span><span class="confirm-value" id="c-name"></span></div>
      <div class="confirm-row"><span class="confirm-label">電話</span><span class="confirm-value" id="c-phone"></span></div>
      <div class="confirm-row"><span class="confirm-label">出席人數</span><span class="confirm-value" id="c-count"></span></div>
      <div class="confirm-row"><span class="confirm-label">餐點偏好</span><span class="confirm-value" id="c-meal"></span></div>
      <div class="confirm-row"><span class="confirm-label">嬰兒座椅</span><span class="confirm-value" id="c-baby"></span></div>
      <div class="confirm-row" id="c-mail-row" style="display:block;">
        <div style="display:flex;justify-content:space-between;align-items:center;">
          <span class="confirm-label">紙本喜帖</span>
          <span class="confirm-value" id="c-mail"></span>
        </div>
        <div id="c-mail-sub" style="display:none;margin-top:6px;padding-top:6px;border-top:.5px solid #2A2518;">
          <div style="display:flex;justify-content:space-between;gap:12px;font-size:13px;letter-spacing:1px;margin-bottom:4px;">
            <span style="color:#6A6040;flex-shrink:0;">收件人</span>
            <span id="c-mail-recipient" style="color:#8B6F3A;text-align:right;"></span>
          </div>
          <div style="display:flex;justify-content:space-between;gap:12px;font-size:13px;letter-spacing:1px;">
            <span style="color:#6A6040;flex-shrink:0;">收件地址</span>
            <span id="c-mail-addr" style="color:#8B6F3A;text-align:right;line-height:1.6;"></span>
          </div>
        </div>
      </div>
      <div class="confirm-row" id="c-match-row" style="display:none"><span class="confirm-label">邀請名單比對</span><span class="confirm-value" id="c-match-label"></span></div>
    </div>
    <div class="confirm-note-box" style="width:100%;max-width:min(400px,calc(100vw - 32px));margin-bottom:16px;">
      <label style="display:block;font-size:14px;letter-spacing:1px;color:#A89060;margin-bottom:7px;text-shadow:0 1px 4px rgba(0,0,0,0.8);">如有其他需求，請告訴我們</label>
      <textarea id="f-note-confirm" rows="3" maxlength="500" placeholder="選填" style="width:100%;background:rgba(37,35,24,0.85);border:.5px solid #5A4A20;padding:12px 14px;color:#E8D898;font-family:inherit;font-size:15px;outline:none;resize:vertical;backdrop-filter:blur(4px);"></textarea>
      <div id="note-count" style="text-align:right;font-size:12px;margin-top:4px;color:#A89060;text-shadow:0 1px 4px rgba(0,0,0,0.8);">0/500</div>
    </div>
    <div class="confirm-btns">
      <button class="sub-btn" onclick="showPage('page-form')" style="border-color:#3A3520;color:#6A6040;margin-bottom:10px;">← 返回修改</button>
      <button class="sub-btn" onclick="finalSubmit()">✓ 確認送出</button>
    </div>
  </div>

  <!-- 感謝頁 -->
  <div id="page-thanks">
    <div class="t-ring">🥂</div>
    <div class="t-h">感謝您的回覆</div>
    <div class="tagline-en-lg" style="color:#8B6F3A;">"Thank you for being part of our story"</div>
    <div class="t-p">
      我們已收到您的出席確認<br>
      期待與您共享這美好的一天<br><br class="thx-br2">
      <strong><?= $date ?><br><?= $venue ?></strong>
    </div>
    <div id="t-qr-block" style="display:none;text-align:center;">
      <div class="t-qr-title">您的專屬報到 QR Code</div>
      <div id="t-qr-canvas" style="display:inline-block;padding:12px;background:#fff;border-radius:4px;"></div>
      <div class="t-qr-hint">
        請截圖保存這組 QR Code<br>婚禮當天報到時請出示給工作人員掃描
      </div>
    </div>
  </div>

</div>

<!-- 紙本喜帖收件資訊 彈窗 -->
<div class="modal-overlay" id="mail-modal">
  <div class="modal-box">
    <div class="modal-title">寄送紙本喜帖</div>
    <div class="modal-sub">請填寫收件人與寄送地址</div>
    <div class="modal-g">
      <label>收件人姓名</label>
      <input type="text" id="modal-mail-recipient" placeholder="請輸入收件人姓名">
    </div>
    <div class="modal-g">
      <label>寄送地址</label>
      <textarea id="modal-mail-address" placeholder="請輸入完整寄送地址"></textarea>
    </div>
    <div class="modal-err" id="modal-mail-err"></div>
    <div class="modal-btns">
      <button type="button" class="modal-btn" onclick="closeMailModal(true)">取消</button>
      <button type="button" class="modal-btn primary" onclick="confirmMailModal()">確認</button>
    </div>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
var selectedEvent = <?= $submitted ? 'null' : 'null' ?>;
document.body.style.overflow = 'hidden';
setTimeout(function(){ document.getElementById('deco-layer').classList.add('show'); }, 1500);

// 封面金粉飄落特效
var coverFxFrame = null;
(function(){
  var canvas = document.getElementById('cover-fx');
  if (!canvas) return;
  var ctx = canvas.getContext('2d');
  var W, H, particles = [];

  function resize(){
    W = canvas.width = canvas.offsetWidth;
    H = canvas.height = canvas.offsetHeight;
  }
  function rand(min, max){ return Math.random() * (max - min) + min; }

  function makeParticle(){
    return {
      x: rand(0, W),
      y: rand(-H, 0),
      drift: rand(-0.4, 0.4),
      sway: rand(0.5, 2),
      swayPhase: rand(0, Math.PI * 2),
      size: rand(1.5, 3.5),
      speed: rand(0.45, 1.2) // 原速 0.3~0.8，加快 0.5 倍
    };
  }

  function init(){
    resize();
    var count = Math.min(60, Math.round((W * H) / 12000));
    particles = [];
    for (var i = 0; i < count; i++) particles.push(makeParticle());
  }

  function tick(){
    ctx.clearRect(0, 0, W, H);
    for (var i = 0; i < particles.length; i++){
      var p = particles[i];
      p.y += p.speed;
      p.swayPhase += 0.02;
      p.x += p.drift + Math.sin(p.swayPhase) * p.sway * 0.05;
      if (p.y > H + 10) { p.y = -10; p.x = rand(0, W); }
      if (p.x < -10) p.x = W + 10;
      if (p.x > W + 10) p.x = -10;

      var g = ctx.createRadialGradient(p.x, p.y, 0, p.x, p.y, p.size * 3);
      g.addColorStop(0, 'rgba(201,168,76,0.9)');
      g.addColorStop(1, 'rgba(201,168,76,0)');
      ctx.fillStyle = g;
      ctx.beginPath();
      ctx.arc(p.x, p.y, p.size * 3, 0, Math.PI * 2);
      ctx.fill();
    }
    coverFxFrame = requestAnimationFrame(tick);
  }

  init();
  tick();
  window.addEventListener('resize', init);
})();
function stopCoverFx(){
  if (coverFxFrame) { cancelAnimationFrame(coverFxFrame); coverFxFrame = null; }
}

<?php if ($submitted): ?>
document.body.style.overflow = 'hidden';
<?php elseif ($error): ?>
document.getElementById('cl').classList.add('open');
document.getElementById('cr').classList.add('open');
document.getElementById('deco-layer').classList.add('show');
selectedEvent = '<?= htmlspecialchars($_POST['event_type'] ?? 'dinner') ?>';
<?php endif; ?>

function showPage(id) {
  var pages = ['page-event','page-form','page-match','page-schedule','page-confirm','page-thanks'];
  var scrollPages = ['page-form','page-match'];
  var decoPages   = ['page-event','page-schedule','page-confirm','page-thanks'];
  pages.forEach(function(p){
    var el = document.getElementById(p);
    if(el){ el.style.display = 'none'; el.classList.remove('show'); }
  });
  var target = document.getElementById(id);
  if(!target) return;
  target.style.display = 'flex';
  target.style.opacity = '0';
  var decoEl = document.getElementById('deco-layer');
  if (decoPages.indexOf(id) !== -1) { decoEl.classList.add('show'); }
  else { decoEl.classList.remove('show'); }
  if (scrollPages.indexOf(id) !== -1) {
    document.body.style.overflow = '';
    window.scrollTo({top:0, behavior:'smooth'});
  } else {
    document.body.style.overflow = 'hidden';
  }
  setTimeout(function(){
    target.style.transition = 'opacity .5s ease';
    target.style.opacity = '1';
  }, 20);
}

function startReveal() {
  var cover = document.getElementById('page-cover');
  cover.classList.add('hiding');
  setTimeout(function(){
    cover.style.display = 'none';
    document.getElementById('cl').classList.add('open');
    document.getElementById('cr').classList.add('open');
    document.getElementById('deco-layer').classList.add('show');
    showPage('page-event');
    stopCoverFx();
  }, 400);
}

function selectEvent(type) {
  selectedEvent = type;
  document.getElementById('card-full').classList.toggle('selected', type==='full');
  document.getElementById('card-dinner').classList.toggle('selected', type==='dinner');
  document.getElementById('next-btn').classList.add('active');
}

function goToForm() {
  if (!selectedEvent) return;
  var label = selectedEvent === 'full' ? '已選擇：永恆水教堂證婚儀式及婚禮晚宴' : '已選擇：婚禮晚宴';
  var displayLabel = selectedEvent === 'full' ? '已選擇：<br>永恆水教堂證婚儀式及婚禮晚宴' : '已選擇：婚禮晚宴';
  document.getElementById('f-selected').innerHTML = displayLabel;
  document.getElementById('h-event-type').value  = selectedEvent;
  document.getElementById('h-event-label').value = label;
  showPage('page-form');
}

function backToEvent() { showPage('page-event'); }

function showSchedule(e) {
  e.stopPropagation();
  selectEvent('full');
  showPage('page-schedule');
}

function selectEventAndProceed() {
  selectedEvent = 'full';
  goToForm();
}

var currentMatches = [];
var pickedMatchId  = null;
var currentTicket  = '';   // 第 4b 批：伺服器比對憑證，隨 matched_guest_id 一起送出

async function submitForm() {
  var name  = document.getElementById('f-name').value.trim();
  var phone = document.getElementById('f-phone').value.trim();
  var count = document.getElementById('f-count').value;
  var countOther = document.getElementById('f-count-other') ? document.getElementById('f-count-other').value : '';
  var err   = document.getElementById('e-msg');
  var errPhone = document.getElementById('e-phone');
  var errCountOther = document.getElementById('e-count-other');
  err.textContent = ''; errPhone.textContent = ''; errCountOther.textContent = '';
  if (!name)  { err.textContent='請填寫您的姓名';   document.getElementById('f-name').focus();  return; }
  if (!/^09\d{8}$/.test(phone)) { errPhone.textContent='請輸入正確的手機號碼（09開頭，共10碼數字）'; document.getElementById('f-phone').focus(); return; }
  if (count==='7' && !countOther) { errCountOther.textContent='請填寫實際人數'; document.getElementById('f-count-other').focus(); return; }

  var btn = event.target;
  var btnOldText = btn.textContent;
  btn.disabled = true;

  var matches = [];
  var matchFailed = false;   // 問題 1（2026-10-18）：查詢失敗時停在本頁、保留已填資料，不再當作 0 筆
  var matchErrMsg = '';
  try {
    var mfd = new FormData();   // 2026-10-19：改 POST 並帶電話（先擋已填寫、再對應姓名＋電話精確相符者）
    mfd.append('name', name);
    mfd.append('phone', phone);
    var mres = await fetch('/wedding/api/rsvp_match.php', { method: 'POST', body: mfd });
    var mdata = await mres.json();
    if (mdata.reload) { alert(mdata.error); location.reload(); return; }
    if (!mdata.ok && mdata.error) matchErrMsg = mdata.error;   // 已填寫／請聯繫新人／格式錯誤／限速／忙碌：顯示伺服器訊息，不當成查無此人
    if (!mres.ok || !mdata.ok) throw new Error('match');
    matches = mdata.data || [];
    currentTicket = mdata.ticket || '';
  } catch(e) { matchFailed = true; }

  btn.disabled = false;
  btn.textContent = btnOldText;
  if (matchFailed) { err.textContent = matchErrMsg || '目前無法連線，請稍後再按一次'; return; }

  if (matches.length >= 2) {
    currentMatches = matches;
    pickedMatchId = matches[0].id;
    renderMatchPage(matches);
    showPage('page-match');
    return;
  }

  document.getElementById('h-matched-id').value = matches.length === 1 ? matches[0].id : '';
  document.getElementById('h-matched-ticket').value = matches.length === 1 ? currentTicket : '';
  fillConfirmPage(name, phone, count, countOther, '');   // 2026-10-19：1 筆自動對應，賓客沒有選擇，確認頁不顯示分類（對應與憑證照常保留）
}

function renderMatchPage(matches) {
  var name = document.getElementById('f-name').value.trim();
  document.getElementById('match-sub').innerHTML = '名單裡有 ' + matches.length + ' 位「' + escapeHtml(name) + '」，請選擇是您本人';
  var html = matches.map(function(m, i){
    return '<div class="match-card' + (i===0?' picked':'') + '" data-id="' + m.id + '" onclick="selectMatchCard(this)">' +
      '<div><div class="mname">' + escapeHtml(name) + '</div><div class="mtag">' + escapeHtml(m.relation_label || '') + '</div></div>' +
      '<div class="match-pick"></div></div>';
  }).join('');
  html += '<div class="match-card none" data-id="" onclick="selectMatchCard(this)">' +
    '<div><div class="mname">以上都不是我</div><div class="mtag">我不在原本的邀請名單中</div></div>' +
    '<div class="match-pick"></div></div>';
  document.getElementById('match-list').innerHTML = html;
}

function selectMatchCard(el) {
  el.parentElement.querySelectorAll('.match-card').forEach(function(c){ c.classList.remove('picked'); });
  el.classList.add('picked');
  pickedMatchId = el.getAttribute('data-id') || null;
}

function confirmMatchAndContinue() {
  var name  = document.getElementById('f-name').value.trim();
  var phone = document.getElementById('f-phone').value.trim();
  var count = document.getElementById('f-count').value;
  var countOther = document.getElementById('f-count-other') ? document.getElementById('f-count-other').value : '';
  var matched = pickedMatchId ? currentMatches.find(function(m){ return String(m.id) === String(pickedMatchId); }) : null;
  document.getElementById('h-matched-id').value = matched ? matched.id : '';
  document.getElementById('h-matched-ticket').value = matched ? currentTicket : '';
  fillConfirmPage(name, phone, count, countOther, matched ? matched.relation_label : '');
}

function fillConfirmPage(name, phone, count, countOther, matchedLabel) {
  var err = document.getElementById('e-msg');
  var eventLabel = selectedEvent==='full' ? '已選擇：<br>永恆水教堂證婚儀式及婚禮晚宴' : '已選擇：婚禮晚宴';
  document.getElementById('confirm-event').innerHTML = eventLabel;
  document.getElementById('c-name').textContent  = name;
  document.getElementById('c-phone').textContent = phone;
  document.getElementById('c-count').textContent = (count==='7' ? countOther : count) + ' 人';

  var meal = document.querySelector('input[name="meal"]:checked');
  var mealVal = meal ? meal.value : 'normal';
  var mealLabel = '';
  if (mealVal==='vegetarian') { mealLabel='素食'; }
  else if (mealVal==='mixed') {
    var meat = document.getElementById('f-meat').value||'0';
    var veg  = document.getElementById('f-veg').value||'0';
    var total = count==='7' ? parseInt(countOther||0) : parseInt(count);
    if (parseInt(meat)+parseInt(veg) !== total) {
      document.getElementById('e-meal').textContent='葷食和素食人數合計須等於出席人數（'+total+' 人）';
      document.getElementById('f-meat').focus(); return;
    }
    document.getElementById('e-meal').textContent='';
    mealLabel='葷食 '+meat+' 人 / 素食 '+veg+' 人';
  } else { mealLabel='葷食'; }
  document.getElementById('c-meal').textContent = mealLabel;

  var babyYes = document.getElementById('bs-yes') && document.getElementById('bs-yes').checked;
  document.getElementById('c-baby').textContent = babyYes ? '需要' : '不需要';

  var mailYes = document.getElementById('mi-yes') && document.getElementById('mi-yes').checked;
  if (mailYes) {
    var mr = document.getElementById('f-mail-recipient').value.trim();
    var ma = document.getElementById('f-mail-address').value.trim();
    if (!mr || !ma) {
      err.textContent = '請先填寫紙本喜帖的收件資訊';
      document.getElementById('mi-yes').focus();
      return;
    }
    document.getElementById('c-mail').textContent = '需要寄送';
    document.getElementById('c-mail-recipient').textContent = mr;
    document.getElementById('c-mail-addr').textContent = ma;
    document.getElementById('c-mail-sub').style.display = 'block';
  } else {
    document.getElementById('c-mail').textContent = '不需要';
    document.getElementById('c-mail-sub').style.display = 'none';
  }

  if (matchedLabel) {
    document.getElementById('c-match-row').style.display = 'flex';
    document.getElementById('c-match-label').textContent = matchedLabel;
  } else {
    document.getElementById('c-match-row').style.display = 'none';
  }

  if (window.updNoteCount) window.updNoteCount();
  showPage('page-confirm');
}

async function finalSubmit() {
  var btn = event.target;
  btn.disabled = true;
  btn.textContent = '送出中...';

  var formData = new FormData(document.getElementById('rsvp-form'));
  formData.set('note', document.getElementById('f-note-confirm').value.trim());

  try {
    var res = await fetch('/wedding/rsvp_submit.php', {
      method: 'POST',
      body: formData
    });
    var data = await res.json();
    if (data.reload) { alert(data.error); location.reload(); return; }
    if (data.ok) {
      showPage('page-thanks');
      if (data.checkin_token && window.QRCode) {
        document.getElementById('t-qr-canvas').innerHTML = '';
        new QRCode(document.getElementById('t-qr-canvas'), {
          text: data.checkin_token,
          width: 160,
          height: 160,
          colorDark: '#1A1710',
          colorLight: '#ffffff',
          correctLevel: QRCode.CorrectLevel.H
        });
        document.getElementById('t-qr-block').style.display = 'block';
      }
    } else {
      alert(data.error || '送出失敗，請重試');
      btn.disabled = false;
      btn.textContent = '✓ 確認送出';
    }
  } catch(e) {
    alert('網路錯誤，請重試');
    btn.disabled = false;
    btn.textContent = '✓ 確認送出';
  }
}

function toggleOther(v) { document.getElementById('g-other').style.display = v==='7'?'block':'none'; }
function toggleMailInvite(show) {
  if (show) {
    openMailModal();
  } else {
    document.getElementById('f-mail-recipient').value = '';
    document.getElementById('f-mail-address').value = '';
    document.getElementById('g-mail-summary').style.display = 'none';
  }
}
function openMailModal() {
  document.getElementById('modal-mail-recipient').value = document.getElementById('f-mail-recipient').value;
  document.getElementById('modal-mail-address').value = document.getElementById('f-mail-address').value;
  document.getElementById('modal-mail-err').textContent = '';
  document.getElementById('mail-modal').classList.add('show');
}
function closeMailModal(cancelled) {
  document.getElementById('mail-modal').classList.remove('show');
  if (cancelled && !document.getElementById('f-mail-address').value) {
    document.getElementById('mi-no').checked = true;
    document.getElementById('g-mail-summary').style.display = 'none';
  }
}
function confirmMailModal() {
  var r = document.getElementById('modal-mail-recipient').value.trim();
  var a = document.getElementById('modal-mail-address').value.trim();
  if (!r || !a) {
    document.getElementById('modal-mail-err').textContent = '請填寫收件人與寄送地址';
    return;
  }
  document.getElementById('f-mail-recipient').value = r;
  document.getElementById('f-mail-address').value = a;
  document.getElementById('mail-summary-text').innerHTML = '收件人：'+escapeHtml(r)+'<br>地　址：'+escapeHtml(a);
  document.getElementById('g-mail-summary').style.display = 'block';
  document.getElementById('mail-modal').classList.remove('show');
}
// 備註 500 字（E3，2026-10-18）：與 maxlength 相同以 UTF-16 單位計數（多數 emoji 算 2）；
// 達 500 反紅；輸入法組字中不截斷；保險截斷不切開 emoji 的兩個半邊
(function(){
  var ta = document.getElementById('f-note-confirm');
  var c  = document.getElementById('note-count');
  if (!ta || !c) return;
  function upd(e){
    if (!(e && e.isComposing) && ta.value.length > 500) {
      var cut = 500, code = ta.value.charCodeAt(cut - 1);
      if (code >= 0xD800 && code <= 0xDBFF) cut--;
      ta.value = ta.value.slice(0, cut);
    }
    c.textContent = ta.value.length + '/500';
    c.style.color = ta.value.length >= 500 ? '#E05A3A' : '#A89060';
  }
  ta.addEventListener('input', upd);
  ta.addEventListener('compositionend', upd);
  // 瀏覽器重新整理／返回時會自動還原上次輸入的備註（不觸發 input 事件），因此頁面顯示與進入確認頁時再更新一次
  window.addEventListener('pageshow', function(){ upd(); });
  window.updNoteCount = upd;
  upd();
})();

function escapeHtml(s) {
  var d = document.createElement('div');
  d.textContent = s;
  return d.innerHTML;
}
function toggleMixedMeal(val) {
  document.getElementById('g-mixed').style.display = val==='mixed'?'block':'none';
  document.getElementById('e-meal').textContent='';
  if (val!=='mixed') { document.getElementById('f-meat').value=''; document.getElementById('f-veg').value=''; }
}

// 初始化
(function(){
  var cv = document.getElementById('f-count');
  if(cv) toggleOther(cv.value);
  var mm = document.getElementById('mm');
  if(mm && mm.checked) toggleMixedMeal('mixed');
  var my = document.getElementById('mi-yes');
  if (my && my.checked && document.getElementById('f-mail-address').value) {
    document.getElementById('mail-summary-text').innerHTML = '收件人：'+escapeHtml(document.getElementById('f-mail-recipient').value)+'<br>地　址：'+escapeHtml(document.getElementById('f-mail-address').value);
    document.getElementById('g-mail-summary').style.display = 'block';
  }
})();
</script>
</body>
</html>
