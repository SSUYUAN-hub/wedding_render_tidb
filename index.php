<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/wedding_info.php';

// G7: allow signed-in staff to view the invitation without logging out.
// A return-to-management link still passes through the existing login checks.
$showManagementReturn = !empty($_SESSION['user_id']);

$db = getDB();
$stmt = $db->prepare("SELECT * FROM weddings WHERE id = ?");
$stmt->execute([currentWeddingId()]);
$wedding = $stmt->fetch();

$bride = htmlspecialchars($wedding['bride'] ?? '');
$groom = htmlspecialchars($wedding['groom'] ?? '');
$venue = htmlspecialchars($wedding['venue'] ?? '');
$brideChar = '';
if ($bride !== '' && preg_match('/.$/u', $bride, $m)) { $brideChar = $m[0]; }
$groomChar = '';
if ($groom !== '' && preg_match('/.$/u', $groom, $m)) { $groomChar = $m[0]; }
$monogram = $groomChar . ' ♡ ' . $brideChar;

$weddingDateRaw = $wedding['wedding_date'] ?? null;
$ts = $weddingDateRaw ? strtotime($weddingDateRaw) : false;
$weekdayEn  = ['SUN','MON','TUE','WED','THU','FRI','SAT'];
$weekdayZh  = ['日','一','二','三','四','五','六'];
$dateDisplayEn = $ts ? date('Y.m.d', $ts) . ' ' . $weekdayEn[date('w', $ts)] : '';
$dateDisplayZh = $ts ? date('Y.m.d', $ts) . '（' . $weekdayZh[date('w', $ts)] . '）' : '';
$dateDisplayShort = $ts ? date('Y.m.d', $ts) : '';

// W1（2026-10-23）：以下改由後台「婚禮資料」頁管理（農曆依婚禮日期自動換算）
$w1 = $wedding ?: [];
$lunarDisplay = wedding_lunar($weddingDateRaw);
$venueAddress = wedding_full_address($w1);
$venuePhone   = trim((string)($w1['venue_phone'] ?? ''));
$mapsUrl      = wedding_maps_url($w1);
$drivingNote  = trim((string)($w1['driving_note'] ?? ''));
$cityShort    = wedding_city_short($w1['venue_county'] ?? null);
$heroLocation = ($cityShort !== '' && $venue !== '' ? htmlspecialchars($cityShort) . '・' : '') . $venue;
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars(wedding_site_title($wedding ?: []), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></title>

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,500;0,600;1,400;1,500&family=Great+Vibes&family=Noto+Serif+TC:wght@400;500;600&family=Noto+Sans+TC:wght@300;400;500&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@2.44.0/tabler-icons.min.css">

  <link rel="manifest" href="/wedding/manifest.json">
  <link rel="apple-touch-icon" href="/wedding/assets/icons/icon-180.png">
  <meta name="theme-color" content="#9C7F52">

  <style>
    :root {
      --cream: #f8f4ec;
      --cream-light: #fbf8f2;
      --panel: #f2ebdd;
      --champagne: #a6875a;
      --champagne-light: #d9c6a5;
      --brown: #3d362e;
      --brown-soft: #74695c;
      --button: #9c7f52;
      --line: rgba(166, 135, 90, .35);
      --shadow: 0 18px 45px rgba(77, 65, 50, .12);
      --max-width: 1180px;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    html { scroll-behavior: smooth; }
    body { background: var(--cream); color: var(--brown); font-family: "Noto Sans TC", sans-serif; line-height: 1.8; overflow-x: hidden; }
    a { color: inherit; text-decoration: none; }
    img { display: block; width: 100%; }
    .container { width: min(calc(100% - 48px), var(--max-width)); margin-inline: auto; }
    .eyebrow { font-family: "Cormorant Garamond", serif; font-size: 13px; letter-spacing: .42em; text-transform: uppercase; color: var(--champagne); margin-bottom: 10px; }
    .section-title { font-family: "Noto Serif TC", serif; font-size: clamp(28px, 3vw, 42px); font-weight: 500; letter-spacing: .14em; line-height: 1.35; }
    .section-line { width: 54px; height: 1px; background: var(--champagne); margin-top: 18px; }
    .btn { min-width: 150px; height: 46px; padding: 0 28px; border: 1px solid var(--button); border-radius: 999px; display: inline-flex; align-items: center; justify-content: center; gap: 8px; transition: .25s ease; letter-spacing: .06em; font-size: 14px; }
    .btn-primary { background: var(--button); color: #fff; }
    .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 10px 25px rgba(156, 127, 82, .28); }
    .btn-outline { background: transparent; color: var(--button); }
    .btn-outline:hover { background: var(--button); color: #fff; }
    .btn-sm { min-width: auto; height: 38px; padding: 0 18px; font-size: 12.5px; }

    .floral { position: absolute; width: 170px; height: auto; opacity: .9; pointer-events: none; z-index: 0; mix-blend-mode: multiply; }
    .floral.tl { top: 76px; left: 0; }
    .floral.tr { top: 76px; right: 0; }
    .floral.bl { bottom: 0; left: 12px; width: 130px; opacity: .75; }

    .nav { position: fixed; inset: 0 0 auto 0; z-index: 1000; height: 76px; background: rgba(251, 248, 243, .9); backdrop-filter: blur(14px); border-bottom: 1px solid rgba(166, 135, 90, .14); }
    .nav-inner { width: min(calc(100% - 48px), 1320px); height: 100%; margin: auto; display: flex; align-items: center; justify-content: space-between; }
    .brand { display: flex; align-items: baseline; gap: 16px; white-space: nowrap; }
    .brand-mark { font-family: "Cormorant Garamond", serif; color: var(--champagne); font-size: 20px; letter-spacing: .16em; }
    .brand-sub { font-family: "Cormorant Garamond", serif; font-size: 12px; letter-spacing: .35em; color: var(--brown-soft); }
    .nav-links { display: flex; align-items: center; gap: 30px; font-size: 13px; letter-spacing: .08em; }
    .nav-links a { position: relative; }
    .nav-links a:not(.admin-link)::after { content: ""; position: absolute; left: 50%; bottom: -10px; width: 0; height: 1px; background: var(--champagne); transform: translateX(-50%); transition: .2s ease; }
    .nav-links a:hover::after { width: 22px; }
    .admin-link { border: 1px solid var(--champagne-light); border-radius: 999px; padding: 9px 20px; display: inline-flex; align-items: center; gap: 6px; }
    .admin-link:hover { background: var(--button); color: #fff; border-color: var(--button); }
    .menu-button { display: none; border: 0; background: none; cursor: pointer; font-size: 24px; color: var(--brown); }

    .hero { min-height: 100vh; padding-top: 76px; display: grid; grid-template-columns: 46% 54%; position: relative; overflow: hidden; background: var(--cream-light); }
    .hero-copy { position: relative; display: flex; align-items: center; justify-content: center; padding: 80px 7vw; overflow: hidden; z-index: 1; }
    .hero-content { width: 100%; max-width: 560px; min-width: 0; position: relative; z-index: 1; }
    .hero-pretitle { font-family: "Cormorant Garamond", serif; letter-spacing: .42em; color: var(--champagne); font-size: 14px; text-transform: uppercase; margin-bottom: 20px; }
    .hero-names { font-family: "Noto Serif TC", serif; font-size: clamp(28px, 3.2vw, 48px); font-weight: 500; letter-spacing: .02em; line-height: 1.4; margin-bottom: 6px; white-space: nowrap; }
    .hero-english { font-family: "Cormorant Garamond", serif; color: var(--champagne); letter-spacing: .36em; font-size: 17px; text-transform: uppercase; margin-bottom: 14px; }
    .hero-script { font-family: "Great Vibes", cursive; font-size: clamp(38px, 4.4vw, 58px); line-height: 1; color: var(--champagne); margin: 4px 0 26px; }
    .hero-date { font-family: "Cormorant Garamond", serif; letter-spacing: .22em; font-size: 22px; margin-bottom: 16px; font-weight: 500; }
    .hero-location { font-family: "Noto Serif TC", serif; letter-spacing: .08em; font-size: 15px; margin-bottom: 26px; color: var(--brown-soft); }
    .hero-description { max-width: 430px; font-family: "Noto Serif TC", serif; color: var(--brown-soft); font-size: 14.5px; line-height: 2.1; text-align: center; margin: 0 auto; }
    .scroll-note { margin-top: 46px; display: flex; align-items: center; justify-content: center; gap: 12px; color: var(--champagne); font-family: "Cormorant Garamond", serif; letter-spacing: .32em; font-size: 11px; }
    .scroll-icon { width: 26px; height: 40px; border: 1px solid var(--champagne); border-radius: 20px; position: relative; flex-shrink: 0; }
    .scroll-icon::after { content: ""; width: 3px; height: 6px; border-radius: 3px; background: var(--champagne); position: absolute; top: 7px; left: 50%; transform: translateX(-50%); animation: scrollDot 1.7s infinite; }
    @keyframes scrollDot { 0% { opacity: 0; transform: translate(-50%, 0);} 30% { opacity: 1;} 100% { opacity: 0; transform: translate(-50%, 14px);} }

    .hero-photo { min-height: calc(100vh - 76px); position: relative; overflow: hidden; }
    .hero-photo img { height: 100%; min-height: calc(100vh - 76px); object-fit: cover; }
    .hero-photo::before { content: ""; position: absolute; inset: 0; background: linear-gradient(100deg, rgba(248,244,236,.30), transparent 26%), linear-gradient(0deg, rgba(61,54,46,.22), transparent 34%); }
    .hero-photo-note { position: absolute; right: 7%; bottom: 8%; color: rgba(255,255,255,.95); text-align: right; text-shadow: 0 2px 20px rgba(0,0,0,.25); }
    .hero-photo-note .big { font-family: "Great Vibes", cursive; font-size: 46px; line-height: 1.05; }
    .hero-photo-note .small { display: block; margin-top: 14px; font-size: 10px; letter-spacing: .38em; text-transform: uppercase; }

    .story { padding: 72px 0 80px; background: var(--cream); position: relative; overflow: hidden; }
    .story-grid { display: grid; grid-template-columns: minmax(0, 1.12fr) minmax(0, .88fr); gap: 44px; align-items: start; position: relative; z-index: 1; }
    .story-column { min-width: 0; }
    .story-photo { margin: 0; position: relative; }
    .story-photo img { width: 100%; height: auto; }
    .story-photo-sea { margin-top: 52px; }
    .story-photo-life { width: 88%; margin-top: 100px; margin-left: auto; }
    .story-photo-shadow { margin-top: 100px; }
    .story-copy { text-align: left; padding-top: 22px; }
    .story-copy .section-line { margin-inline: 0; }
    .story-copy p { margin-top: 28px; font-family: "Noto Serif TC", serif; color: var(--brown-soft); font-size: 15px; line-height: 2.2; }
    .story-tag { margin: 62px 24px 0; font-family: "Great Vibes", cursive; color: var(--champagne); font-size: 27px; text-align: center; line-height: 1.5; }
    .wedding-info { padding: 90px 0; background: var(--panel); border-top: 1px solid var(--line); border-bottom: 1px solid var(--line); position: relative; }
    .wedding-info-grid { display: grid; grid-template-columns: .85fr 1.3fr 1fr; gap: 0; align-items: stretch; }
    .info-block { display: flex; align-items: center; justify-content: center; padding: 34px 42px; text-align: center; }
    .info-block + .info-block { border-left: 1px solid var(--line); }
    .info-icon-ring { width: 56px; height: 56px; margin: 0 auto 16px; border: 1px solid var(--champagne-light); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: var(--champagne); font-size: 22px; background: var(--cream-light); }
    .info-main { font-family: "Noto Serif TC", serif; font-size: 18px; letter-spacing: .06em; margin-bottom: 7px; }
    .info-sub { color: var(--brown-soft); font-size: 13px; line-height: 1.8; }
    .info-illustration { width: 168px; height: auto; margin: 0 auto 16px; }
    .info-script { font-family: "Great Vibes", cursive; font-size: 24px; color: var(--champagne); margin-bottom: 6px; }
    .info-caps { font-family: "Cormorant Garamond", serif; letter-spacing: .22em; font-size: 12px; color: var(--brown-soft); text-transform: uppercase; line-height: 1.9; }

    .timeline-section { padding: 120px 0; background: var(--cream-light); }
    .timeline-header { margin-bottom: 60px; }
    .timeline { display: grid; grid-template-columns: repeat(4, 1fr); position: relative; gap: 24px; }
    .timeline::before { content: ""; position: absolute; top: 39px; left: 12.5%; right: 12.5%; border-top: 1px dashed var(--champagne-light); }
    .timeline-item { position: relative; text-align: center; z-index: 1; }
    .timeline-icon { width: 80px; height: 80px; margin: 0 auto 18px; background: var(--cream-light); border: 1px solid var(--champagne-light); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: var(--champagne); font-size: 26px; }
    .timeline-time { font-family: "Cormorant Garamond", serif; font-size: 16px; letter-spacing: .16em; margin-bottom: 5px; color: var(--champagne); }
    .timeline-name { font-family: "Noto Serif TC", serif; font-size: 20px; letter-spacing: .08em; margin-bottom: 8px; }
    .timeline-desc { color: var(--brown-soft); font-size: 13px; }

    .rsvp { min-height: 360px; position: relative; isolation: isolate; display: flex; align-items: center; justify-content: center; text-align: center; overflow: hidden; }
    .rsvp img { position: absolute; inset: 0; height: 100%; object-fit: cover; z-index: 0; }
    .rsvp::before { content: ""; position: absolute; inset: 0; z-index: 1; pointer-events: none; background: radial-gradient(ellipse at center, rgba(35,26,21,.76) 0%, rgba(35,26,21,.67) 55%, rgba(35,26,21,.47) 100%); }
    .rsvp-content { position: relative; z-index: 2; padding: 80px 24px; }
    .rsvp .eyebrow { color: #e8d6b9; }
    .rsvp h2 { font-family: "Noto Serif TC", serif; font-size: clamp(28px, 3vw, 40px); font-weight: 500; letter-spacing: .08em; margin: 10px 0 12px; color: #fffaf2; }
    .rsvp p { color: #f4ebdf; margin-bottom: 28px; }
    .rsvp .btn-primary { background: #f5ead8; color: #493726; border-color: #f5ead8; font-weight: 500; }
    .rsvp .btn-primary:hover { box-shadow: 0 10px 25px rgba(35,26,21,.28); }
    .rsvp .btn-outline { background: transparent; color: #f5ead8; border-color: #f5ead8; font-weight: 500; }
    .rsvp .btn-outline:hover { background: #f5ead8; color: #493726; }
    .rsvp-actions { display: flex; gap: 14px; justify-content: center; flex-wrap: wrap; }

    .transport { padding: 105px 0; background: var(--cream); }
    .transport-grid { display: grid; grid-template-columns: 1.1fr 1fr; gap: 60px; align-items: center; }
    .venue-photo { box-shadow: var(--shadow); }
    .venue-photo img { aspect-ratio: 16/11; object-fit: cover; }
    .venue-copy h3 { font-family: "Noto Serif TC", serif; font-size: 22px; letter-spacing: .08em; margin-bottom: 10px; }
    .venue-copy p { color: var(--brown-soft); font-size: 14px; margin-bottom: 8px; }
    .venue-copy .phone { color: var(--brown-soft); font-size: 13px; margin-bottom: 26px; }
    .transport-item { display: grid; grid-template-columns: 44px 1fr; gap: 16px; align-items: start; border-top: 1px solid var(--line); padding-top: 26px; margin-top: 4px; }
    .transport-icon { width: 40px; height: 40px; border: 1px solid var(--champagne-light); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: var(--champagne); font-size: 17px; background: var(--cream-light); }
    .transport-item strong { display: block; font-family: "Noto Serif TC", serif; margin-bottom: 4px; font-size: 15px; }
    .transport-item span { color: var(--brown-soft); font-size: 13px; line-height: 1.9; }
    .maps-btn { margin-top: 12px; }

    .footer { padding: 74px 24px 60px; text-align: center; background: var(--panel); border-top: 1px solid var(--line); position: relative; overflow: hidden; }
    .footer-names { font-family: "Noto Serif TC", serif; font-size: 18px; letter-spacing: .12em; position: relative; z-index: 1; }
    .footer-date { margin: 9px 0; font-family: "Cormorant Garamond", serif; letter-spacing: .24em; color: var(--brown-soft); position: relative; z-index: 1; }
    .footer-text { font-family: "Great Vibes", cursive; color: var(--champagne); font-size: 20px; position: relative; z-index: 1; }

    @media (max-width: 980px) {
      .nav-links { display: none; position: absolute; top: 76px; left: 0; right: 0; padding: 22px 28px 28px; background: rgba(251,248,243,.98); border-bottom: 1px solid var(--line); flex-direction: column; gap: 18px; }
      .nav-links.open { display: flex; }
      .menu-button { display: block; }
      .hero { grid-template-columns: 1fr; }
      .hero-copy { min-height: 72vh; padding: 110px 10vw 70px; text-align: center; }
      .hero-content { margin: auto; }
      .hero-photo { min-height: 60vh; }
      .hero-photo img { min-height: 60vh; }




      .wedding-info-grid { grid-template-columns: 1fr; }
      .info-block + .info-block { border-left: 0; border-top: 1px solid var(--line); }
      .timeline { grid-template-columns: 1fr 1fr; gap: 45px 24px; }
      .timeline::before { display: none; }
      .transport-grid { grid-template-columns: 1fr; }
      .floral { width: 110px; }
    }
    @media (max-width: 640px) {
      .rsvp-content { width: 100%; min-width: 0; }
      .rsvp h2 { font-size: clamp(18px, 6vw, 28px); letter-spacing: .02em; white-space: nowrap; }
      .container { width: min(calc(100% - 32px), var(--max-width)); }
      .brand-sub { display: none; }
      .hero-copy { padding-inline: 24px; }
      .hero-photo { min-height: 52vh; }
      .hero-photo img { min-height: 52vh; }
      .hero-photo-note .big { font-size: 34px; }
      .story, .timeline-section, .transport { padding-block: 78px; }
      .story-grid { grid-template-columns: minmax(0, 1fr); gap: 0; }
      .story-column { display: contents; }
      .story-copy { order: 0; padding: 0 0 34px; }
      .story-photo-tower { order: 1; }
      .story-photo-sea { order: 2; margin-top: 36px; }
      .story-photo-life { order: 3; margin-top: 36px; width: 100%; }
      .story-photo-shadow { order: 4; margin-top: 36px; }
      .story-tag { margin-top: 40px; }


      .timeline { grid-template-columns: 1fr; }
      .timeline-item { display: grid; grid-template-columns: 68px 1fr; column-gap: 18px; text-align: left; align-items: center; }
      .timeline-icon { width: 64px; height: 64px; margin: 0; grid-row: 1 / 5; }
      .timeline-time, .timeline-name, .timeline-desc { grid-column: 2; }
      .timeline-time { margin: 0; }
      .timeline-name { margin: 0; }
      .floral { display: none; }
    }
    /* Reveal each section once as it enters the viewport. */
    .wedding-reveal {
      opacity: 0;
      transform: translateY(12px);
      transition: opacity 1.1s cubic-bezier(.37, 0, .63, 1),
                  transform 1.1s cubic-bezier(.37, 0, .63, 1);
    }
    .wedding-reveal.wedding-reveal-photo {
      transform: translateY(8px);
      transition-duration: 1.8s;
    }
    .wedding-reveal.is-revealed { opacity: 1; transform: none; }
    @media (max-width: 640px) {
      .wedding-reveal { transform: translateY(8px); }
      .wedding-reveal.wedding-reveal-photo { transform: translateY(6px); }
      .wedding-reveal.is-revealed { transform: none; }
    }
    @media (prefers-reduced-motion: reduce) {
      .wedding-reveal { opacity: 1; transform: none; transition: none; }
    }
    @media print {
      .wedding-reveal { opacity: 1; transform: none; transition: none; }
    }
    .transport-item > div:last-child { min-width: 0; }
    .parking-guide { margin-top: 26px; }
    .parking-map-link { display: block; margin-top: 12px; border: 1px solid var(--line); }
    .parking-map-link img { width: 100%; height: auto; }
    .venue-copy .parking-hint { margin-top: 8px; font-size: 12px; }
    .parking-dialog { width: min(1100px, calc(100% - 24px)); max-width: none; max-height: calc(100dvh - 32px); margin: auto; padding: 20px; border: 1px solid var(--champagne-light); border-radius: 12px; background: var(--cream-light); color: var(--brown); }
    .parking-dialog { overscroll-behavior: contain; }
    .parking-dialog::backdrop { background: rgba(35,26,21,.75); }
    .parking-dialog-header { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 16px; }
    .parking-dialog h2 { font-family: "Noto Serif TC", serif; font-size: 20px; font-weight: 500; }
    .parking-dialog .btn { cursor: pointer; font-family: inherit; }
    .parking-map-view { overflow: auto; max-height: 65dvh; background: #fff; overscroll-behavior: contain; touch-action: pan-x pan-y pinch-zoom; -webkit-overflow-scrolling: touch; }
    .parking-map-view img { width: 100%; height: auto; max-width: none; }
    .parking-map-view.is-zoomed img { width: max(100%, 1074px); }
    .parking-dialog-tools { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; margin-top: 16px; }
    .parking-dialog-tools p { font-size: 13px; color: var(--brown-soft); }
  </style>
</head>
<body>

  <header class="nav">
    <div class="nav-inner">
      <a class="brand" href="#top">
        <span class="brand-mark">OUR WEDDING</span>
      </a>
      <nav class="nav-links" id="navLinks">
        <a href="#top">首頁</a>
        <a href="#story">我們的故事</a>
        <a href="#wedding">婚禮資訊</a>
        <a href="#timeline">婚禮流程</a>
        <a href="#rsvp">問卷回覆</a>
        <a href="#transport">交通資訊</a>
        <a class="admin-link" href="/wedding/<?= $showManagementReturn ? 'pages/guests.php' : 'login.php' ?>"><i class="ti ti-user-circle"></i> <?= $showManagementReturn ? '返回管理' : '管理登入' ?></a>
      </nav>
      <button class="menu-button" id="menuButton" aria-label="開啟選單">☰</button>
    </div>
  </header>

  <main id="top">
    <section class="hero">
      <img class="floral tl" src="/wedding/assets/images/floral-left.png" alt="">
      <img class="floral tr" src="/wedding/assets/images/floral-right.png" alt="">
      <div class="hero-copy">
        <div class="hero-content">
          <div class="hero-pretitle">To Our Special People</div>
          <h1 class="hero-names"><?= $groom ?> <span class="name-amp">&amp;</span> <?= $bride ?></h1>
          <div class="hero-english">Our Wedding</div>
          <div class="hero-script">Better Together</div>
          <div class="hero-date"><?= $dateDisplayEn ?></div>
          <div class="hero-location"><?= $heroLocation ?></div>
          <p class="hero-description">
            一段旅程，兩個人，從相遇到相伴。<br>
            這一次，我們想邀請你，一起見證這個重要的時刻。
          </p>
          <a class="scroll-note" href="#story">
            <span class="scroll-icon"></span>
            <span>SCROLL DOWN</span>
          </a>
        </div>
      </div>
      <div class="hero-photo">
        <img src="/wedding/assets/images/water.webp" alt="婚禮意象照">
        <div class="hero-photo-note">
          <div class="big">Our Wedding Day</div>
          <span class="small">A new chapter begins</span>
        </div>
      </div>
    </section>

    <section class="story" id="story">
      <div class="container story-grid">
        <div class="story-column story-column-left">
          <figure class="story-photo story-photo-tower">
            <img src="/wedding/assets/images/people-1.webp" alt="教堂前的婚紗合照" width="4340" height="6510" loading="lazy">
          </figure>
          <figure class="story-photo story-photo-life">
            <img src="/wedding/assets/images/people-3.webp" alt="日常生活合照" width="984" height="1664" loading="lazy">
          </figure>
        </div>
        <div class="story-column story-column-right">
        <div class="story-copy">
          <div class="eyebrow">Our Story</div>
          <h2 class="section-title">我們的故事</h2>
          <div class="section-line"></div>
          <p>
            從相遇開始，<br>
            我們慢慢走進彼此的生活。<br><br>
            有過歡笑，也有許多挑戰，<br>
            一路走來，我們始終相信，<br>
            愛，是彼此相知、相惜。<br><br>
            每一段回憶，都是我們愛的故事，<br>
            步入禮堂是一種結果，<br>
            也是一段新的旅程。<br><br>
            我們的旅程開始了，<br>
            希望您也能一起感受，<br>
            這份屬於我們獨一無二的喜悅。
          </p>
        </div>
          <figure class="story-photo story-photo-sea">
            <img src="/wedding/assets/images/people-2.webp" alt="海邊婚紗合照" width="1021" height="1540" loading="lazy">
          </figure>
          <figure class="story-photo story-photo-shadow">
            <img src="/wedding/assets/images/people-4.webp" alt="兩人相伴的影子" width="1108" height="1477" loading="lazy">
          </figure>
        </div>
      </div>
      <div class="story-tag">Thank you for being part of our story</div>
    </section>

    <section class="wedding-info" id="wedding">
      <img class="floral bl" src="/wedding/assets/images/floral-left.png" alt="">
      <div class="container">
        <div class="timeline-header">
          <div class="eyebrow">The Wedding</div>
          <h2 class="section-title">婚禮資訊</h2>
          <div class="section-line"></div>
        </div>
        <div class="wedding-info-grid">
          <div class="info-block">
            <div>
              <div class="info-icon-ring"><i class="ti ti-calendar-heart"></i></div>
              <div class="info-main"><?= $dateDisplayZh ?></div>
              <div class="info-sub"><?= $lunarDisplay ?></div>
            </div>
          </div>
          <div class="info-block">
            <div>
              <div class="info-icon-ring"><i class="ti ti-map-pin"></i></div>
              <div class="info-main"><?= $venue ?></div>
              <div class="info-sub"><?= htmlspecialchars($venueAddress) ?></div>
              <div style="margin-top:18px">
                <?php if ($mapsUrl !== ''): ?><a href="<?= htmlspecialchars($mapsUrl) ?>" target="_blank" rel="noopener" class="btn btn-outline btn-sm">查看地圖 →</a><?php endif; ?>
              </div>
            </div>
          </div>
          <div class="info-block">
            <div>
              <img class="info-illustration" src="/wedding/assets/images/chapel-illustration.png" alt="永恆水教堂 插畫">
              <div class="info-script">Location</div>
              <div class="info-caps">永恆水教堂<br>YILAN, TAIWAN</div>
            </div>
          </div>
        </div>
      </div>
    </section>

    <section class="timeline-section" id="timeline">
      <div class="container">
        <div class="timeline-header">
          <div class="eyebrow">The Wedding Day</div>
          <h2 class="section-title">婚禮流程</h2>
          <div class="section-line"></div>
        </div>
        <div class="timeline">
          <div class="timeline-item">
            <div class="timeline-icon"><i class="ti ti-diamond"></i></div>
            <div class="timeline-time">09:00</div>
            <div class="timeline-name">文定</div>
            <div class="timeline-desc">家人見證，訂下彼此的承諾</div>
          </div>
          <div class="timeline-item">
            <div class="timeline-icon"><i class="ti ti-car"></i></div>
            <div class="timeline-time">10:00</div>
            <div class="timeline-name">迎娶</div>
            <div class="timeline-desc">帶著滿滿的祝福，迎接新的旅程</div>
          </div>
          <div class="timeline-item">
            <div class="timeline-icon"><i class="ti ti-building-church"></i></div>
            <div class="timeline-time">15:30</div>
            <div class="timeline-name">水教堂證婚</div>
            <div class="timeline-desc">在湖光水色中，許下永恆的誓言</div>
          </div>
          <div class="timeline-item">
            <div class="timeline-icon"><i class="ti ti-glass-full"></i></div>
            <div class="timeline-time">17:30</div>
            <div class="timeline-name">晚宴</div>
            <div class="timeline-desc">與親友共享，這份幸福的喜悅</div>
          </div>
        </div>
      </div>
    </section>

    <section class="rsvp" id="rsvp">
      <img src="/wedding/assets/images/hall.webp" alt="婚禮會場">
      <div class="rsvp-content">
        <div class="eyebrow">問卷回覆</div>
        <h2>誠摯邀請您參與我們的婚禮</h2>
        <p>您的出席，將是我們最大的幸福。</p>
        <div class="rsvp-actions">
          <a href="/wedding/rsvp-form.php" class="btn btn-primary">回覆出席 →</a>
          <a href="/wedding/checkin_lookup.php" class="btn btn-outline">查詢回覆 →</a>
        </div>
      </div>
    </section>

    <section class="transport" id="transport">
      <div class="container transport-grid">
        <figure class="venue-photo">
          <img src="/wedding/assets/images/hall.webp" alt="<?= $venue ?>">
        </figure>
        <div class="venue-copy">
          <div class="eyebrow">Getting There</div>
          <h2 class="section-title">交通資訊</h2>
          <div class="section-line"></div>
          <h3 style="margin-top:26px"><?= $venue ?></h3>
          <p><?= htmlspecialchars($venueAddress) ?></p>
          <?php if ($venuePhone !== ''): ?><p class="phone">Tel. <?= htmlspecialchars($venuePhone) ?></p><?php endif; ?>
          <?php if ($mapsUrl !== ''): ?><a class="btn btn-outline" href="<?= htmlspecialchars($mapsUrl) ?>" target="_blank" rel="noopener">查看地圖 →</a><?php endif; ?>

          <div class="transport-item">
            <div class="transport-icon"><i class="ti ti-car"></i></div>
            <div>
              <strong>開車</strong>
              <?php if ($drivingNote !== ''): ?><span><?= nl2br(htmlspecialchars($drivingNote)) ?></span><?php endif; ?>
              <?php if ($mapsUrl !== ''): ?>
              <div class="maps-btn">
                <a class="btn btn-outline btn-sm" href="<?= htmlspecialchars($mapsUrl) ?>" target="_blank" rel="noopener">
                  <i class="ti ti-navigation"></i> 開啟導航
                </a>
              </div>
              <?php endif; ?>
              <div class="parking-guide">
                <strong>停車場指引</strong>
                <p>可參考下圖查看飯店入口與各停車場位置。</p>
                <a class="parking-map-link" id="parkingMapLink" href="/wedding/assets/images/parking.webp" target="_blank" rel="noopener" aria-label="放大查看停車場指引圖">
                  <img src="/wedding/assets/images/parking.webp" alt="飯店入口與第一、第二、第三停車場位置圖" width="1074" height="759" loading="lazy">
                </a>
                <p class="parking-hint">點選圖片放大查看</p>
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>
  </main>

  <footer class="footer">
    <div class="footer-names">謝謝你，成為我們故事的一部分</div>
    <div class="footer-date"><?= $dateDisplayShort ?></div>
    <div class="footer-text">Thank you for being part of our story.</div>
  </footer>

  <dialog class="parking-dialog" id="parkingDialog" aria-labelledby="parkingDialogTitle">
    <div class="parking-dialog-header">
      <h2 id="parkingDialogTitle">停車場指引</h2>
      <form method="dialog"><button class="btn btn-outline btn-sm" autofocus>關閉 ×</button></form>
    </div>
    <div class="parking-map-view" id="parkingMapView">
      <img src="/wedding/assets/images/parking.webp" alt="飯店入口與第一、第二、第三停車場位置圖" width="1074" height="759" loading="lazy">
    </div>
    <div class="parking-dialog-tools">
      <button class="btn btn-outline btn-sm" id="parkingZoomButton" type="button" aria-pressed="false">放大查看</button>
      <p>放大後可滑動查看；按關閉返回頁面。</p>
    </div>
  </dialog>
  <script>
    const menuButton = document.getElementById("menuButton");
    const navLinks = document.getElementById("navLinks");
    menuButton.addEventListener("click", () => navLinks.classList.toggle("open"));
    navLinks.querySelectorAll("a").forEach(link => link.addEventListener("click", () => navLinks.classList.remove("open")));
    (() => {
      const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
      if (reducedMotion.matches || !('IntersectionObserver' in window)) return;

      const targets = document.querySelectorAll([
        '.hero-content > *', '.hero-photo',
        '.story-photo', '.story-copy', '.story-tag',
        '.wedding-info .timeline-header', '.info-block',
        '.timeline-section .timeline-header', '.timeline-item',
        '.rsvp-content', '.venue-photo', '.venue-copy',
        '.footer-names', '.footer-date', '.footer-text'
      ].join(', '));
      const reveal = (element) => {
        element.classList.add('is-revealed');
        observer.unobserve(element);
      };
      const observer = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
          if (entry.isIntersecting) reveal(entry.target);
        });
      }, { threshold: 0.08, rootMargin: '0px 0px -24px 0px' });

      targets.forEach((element) => {
        element.classList.add('wedding-reveal');
        if (element.matches('.hero-photo, .story-photo, .venue-photo')) {
          element.classList.add('wedding-reveal-photo');
        }
      });
      // Let the browser paint the initial state before observing visible content.
      requestAnimationFrame(() => requestAnimationFrame(() => {
        targets.forEach((element) => observer.observe(element));
      }));
      // Keyboard navigation should never land on an invisible link.
      document.addEventListener('focusin', (event) => {
        const element = event.target.closest('.wedding-reveal');
        if (element) reveal(element);
      });
      reducedMotion.addEventListener('change', (event) => {
        if (event.matches) {
          targets.forEach(reveal);
          observer.disconnect();
        }
      });
    })();
    (() => {
      const link = document.getElementById('parkingMapLink');
      const dialog = document.getElementById('parkingDialog');
      const view = document.getElementById('parkingMapView');
      const zoomButton = document.getElementById('parkingZoomButton');
      if (typeof dialog.showModal !== 'function') return;
      let scrollLock = null;
      const bodyProperties = ['position', 'top', 'left', 'width', 'overflow'];
      const lockBackground = () => {
        if (scrollLock) return;
        const root = document.documentElement;
        const body = document.body;
        scrollLock = {
          x: window.scrollX,
          y: window.scrollY,
          bodyStyles: bodyProperties.map((property) => [property, body.style.getPropertyValue(property), body.style.getPropertyPriority(property)]),
          rootOverflow: root.style.getPropertyValue('overflow'),
          rootOverflowPriority: root.style.getPropertyPriority('overflow')
        };
        root.style.setProperty('overflow', 'hidden');
        body.style.setProperty('position', 'fixed');
        body.style.setProperty('top', `-${scrollLock.y}px`);
        body.style.setProperty('left', `-${scrollLock.x}px`);
        body.style.setProperty('width', '100%');
        body.style.setProperty('overflow', 'hidden');
      };
      const unlockBackground = () => {
        if (!scrollLock) return;
        const saved = scrollLock;
        scrollLock = null;
        const root = document.documentElement;
        const body = document.body;
        saved.bodyStyles.forEach(([property, value, priority]) => {
          if (value) body.style.setProperty(property, value, priority);
          else body.style.removeProperty(property);
        });
        if (saved.rootOverflow) root.style.setProperty('overflow', saved.rootOverflow, saved.rootOverflowPriority);
        else root.style.removeProperty('overflow');
        const behavior = root.style.getPropertyValue('scroll-behavior');
        const behaviorPriority = root.style.getPropertyPriority('scroll-behavior');
        root.style.setProperty('scroll-behavior', 'auto', 'important');
        window.scrollTo(saved.x, saved.y);
        if (behavior) root.style.setProperty('scroll-behavior', behavior, behaviorPriority);
        else root.style.removeProperty('scroll-behavior');
      };
      link.setAttribute('aria-haspopup', 'dialog');
      link.addEventListener('click', (event) => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        lockBackground();
        try {
          dialog.showModal();
        } catch (error) {
          unlockBackground();
          throw error;
        }
      });
      zoomButton.addEventListener('click', () => {
        const zoomed = view.classList.toggle('is-zoomed');
        zoomButton.textContent = zoomed ? '顯示全圖' : '放大查看';
        zoomButton.setAttribute('aria-pressed', String(zoomed));
      });
      dialog.addEventListener('click', (event) => {
        if (event.target !== dialog) return;
        const bounds = dialog.getBoundingClientRect();
        if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) dialog.close();
      });
      dialog.addEventListener('close', () => {
        unlockBackground();
        view.classList.remove('is-zoomed');
        view.scrollTop = 0;
        view.scrollLeft = 0;
        zoomButton.textContent = '放大查看';
        zoomButton.setAttribute('aria-pressed', 'false');
      });
    })();
  </script>
</body>
</html>
