<?php
// W1（2026-10-23）：婚禮資料（只限最高權限）。修改後首頁、RSVP 表單、報到查詢頁與後台左上角立即套用。
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/wedding_info.php';
require_once __DIR__ . '/../includes/tw_districts.php';
requireLogin();
requireAdmin();
$pageTitle = '婚禮資料';
$db  = getDB();
$wid = currentWeddingId();
$st = $db->prepare("SELECT title, groom, bride, wedding_date, venue, venue_county, venue_district, venue_address, venue_phone, maps_url, driving_note FROM weddings WHERE id=?");
$st->execute([$wid]);
$W = $st->fetch() ?: [];
$W['lunar'] = wedding_lunar($W['wedding_date'] ?? null);
$J = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
require_once __DIR__ . '/../includes/layout.php';
?>
<div class="topbar">
  <h2>婚禮資料</h2>
  <span style="font-size:12px;color:#74695C">只有最高權限可以修改</span>
</div>

<div class="content">
  <div class="card" style="padding:20px 24px;margin-bottom:14px">
    <div class="w1-sec">新人與日期</div>
    <div class="w1-grid">
      <div class="form-group"><label for="w-groom">新郎姓名</label><input type="text" id="w-groom" maxlength="50"></div>
      <div class="form-group"><label for="w-bride">新娘姓名</label><input type="text" id="w-bride" maxlength="50"></div>
    </div>
    <div class="w1-where" style="margin:-6px 0 14px">會出現在：後台左上角、首頁大標題與分頁標題、RSVP 表單封面、報到查詢頁</div>
    <div class="w1-grid">
      <div class="form-group"><label for="w-date">婚禮日期</label><input type="date" id="w-date" oninput="w1Lunar()">
        <div class="w1-where">會出現在：首頁（大標題、婚禮資訊、頁尾）、RSVP 封面與確認畫面</div></div>
      <div class="form-group"><label>農曆日期（自動換算）</label><div class="w1-auto" id="w-lunar">—</div>
        <div class="w1-where">依婚禮日期自動算出，不用填；會出現在首頁婚禮資訊</div></div>
    </div>
    <div class="form-group"><label for="w-title">婚禮名稱 *</label><input type="text" id="w-title" maxlength="100">
      <div class="w1-where">目前沒有頁面顯示</div></div>
  </div>

  <div class="card" style="padding:20px 24px;margin-bottom:14px">
    <div class="w1-sec">場地與交通</div>
    <div class="form-group"><label for="w-venue">婚宴場地名稱</label><input type="text" id="w-venue" maxlength="200">
      <div class="w1-where">首頁大標題下方顯示為「<span id="w-hero-preview"></span>」：前面的城市自動取地址縣市的前兩個字；場地名稱另外出現在首頁婚禮資訊、交通資訊，以及 RSVP 封面與確認畫面</div></div>
    <div class="form-group"><label>場地地址</label>
      <div class="w1-addr">
        <select id="w-county" aria-label="縣市" onchange="w1CountyChange()"></select>
        <select id="w-district" aria-label="鄉鎮市區" onchange="w1Preview()" disabled></select>
        <input type="text" id="w-address" aria-label="其餘地址" placeholder="路名、門牌" maxlength="200" oninput="w1Preview()">
      </div>
      <div class="w1-where">縣市、鄉鎮用選單選；路名門牌自行輸入。完整地址「<span id="w-full-preview"></span>」會出現在首頁婚禮資訊、交通資訊，並用來產生導航</div></div>
    <div class="form-group" style="max-width:50%"><label for="w-phone">場地電話</label><input type="text" id="w-phone" maxlength="30">
      <div class="w1-where">會出現在首頁交通資訊；留空就不顯示</div></div>
    <div class="form-group"><label for="w-maps">Google 導航連結（選填）</label>
      <input type="text" id="w-maps" maxlength="500" placeholder="留空＝依地址自動產生；或貼上 Google 地圖分享連結" oninput="w1Preview()">
      <div class="w1-where"><span id="w-maps-mode"></span>・首頁 3 個「查看地圖／開啟導航」按鈕都用這個連結</div>
      <a id="w-maps-test" href="#" target="_blank" rel="noopener" style="font-size:12px;color:#7A6547">測試開啟導航 →</a></div>
    <div class="form-group"><label for="w-drive">開車交通說明</label><textarea id="w-drive" rows="3" maxlength="1000" style="resize:vertical"></textarea>
      <div class="w1-where">會出現在首頁交通資訊「開車」</div></div>
  </div>

  <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px">
    <button class="btn" onclick="w1Fill(W1_SAVED)">還原</button>
    <button class="btn btn-primary" id="w-save" onclick="w1Ask()">儲存</button>
  </div>
</div>

<div class="modal-overlay" id="modal-w1">
  <div class="modal" style="width:560px">
    <h3>確定要儲存這些修改嗎？</h3>
    <div id="w1-diff"></div>
    <div class="w1-warn" id="w1-affect" style="margin-top:12px"></div>
    <div class="w1-note" id="w1-mapsnote" style="display:none">您有貼自訂導航連結：改了地址，自訂連結不會跟著變，請一併確認連結是否正確。</div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-w1')">取消</button>
      <button class="btn btn-primary" id="w1-ok" onclick="w1Save()">確定儲存</button>
    </div>
  </div>
</div>

<style>
.w1-sec { font-size:14px; font-weight:500; margin-bottom:12px; }
.w1-grid { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:14px; }
.w1-where { font-size:11px; color:#74695C; margin-top:5px; line-height:1.6; }
.w1-auto { padding:9px 12px; border:1px dashed #D9C6A5; border-radius:8px; background:#FBF8F2; color:#5E544A; font-size:13px; }
.w1-addr { display:grid; grid-template-columns:repeat(4, minmax(0,1fr)); gap:10px; }
.w1-addr input { grid-column:span 2; }
.w1-addr select:disabled { background:#F1EEEA; color:#8A8178; }
.w1-warn { font-size:12px; line-height:1.6; color:#854F0B; background:#FAEEDA; border-radius:8px; padding:8px 12px; }
.w1-note { font-size:12px; line-height:1.6; color:#5E544A; background:#F6F4F1; border-radius:8px; padding:8px 12px; margin-top:8px; }
.w1-diff { width:100%; border-collapse:collapse; font-size:12px; }
.w1-diff th, .w1-diff td { border-bottom:0.5px solid #E6DCC8; padding:7px 8px; text-align:left; vertical-align:top; word-break:break-all; }
.w1-diff th { background:#F3E9D4; color:#74695C; font-weight:500; }
.w1-diff td:last-child { font-weight:500; }
@media (max-width: 600px) {
  .w1-grid { grid-template-columns:1fr; }
  .w1-addr { grid-template-columns:repeat(2, minmax(0,1fr)); }
  .w1-addr input { grid-column:span 2; }
  .form-group[style*="max-width:50%"] { max-width:none !important; }
}
</style>

<script>
const CSRF = <?= json_encode(csrfToken()) ?>;
const TW = <?= json_encode(TW_DISTRICTS, $J) ?>;
let W1_SAVED = <?= json_encode($W, $J) ?>;
const W1_LABEL = {groom:'新郎姓名', bride:'新娘姓名', wedding_date:'婚禮日期', title:'婚禮名稱', venue:'婚宴場地名稱',
  venue_county:'縣市', venue_district:'鄉鎮市區', venue_address:'其餘地址', venue_phone:'場地電話', maps_url:'Google 導航連結', driving_note:'開車交通說明'};
const W1_WHERE = {groom:['後台左上角','首頁','RSVP 表單','報到查詢頁'], bride:['後台左上角','首頁','RSVP 表單','報到查詢頁'],
  wedding_date:['首頁','RSVP 表單'], venue:['首頁','RSVP 表單'], venue_county:['首頁'], venue_district:['首頁'], venue_address:['首頁'],
  venue_phone:['首頁'], maps_url:['首頁'], driving_note:['首頁'], title:[]};
const $ = id => document.getElementById(id);
function esc(s){ return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
let w1Pending = null;

function w1FillCounty(sel) {
  const c = $('w-county');
  c.innerHTML = '<option value="">請選擇縣市</option>' + Object.keys(TW).map(k => `<option value="${esc(k)}">${esc(k)}</option>`).join('');
  c.value = sel || '';
}
function w1FillDistrict(county, sel) {
  const d = $('w-district');
  if (!county || !TW[county]) { d.innerHTML = '<option value="">請先選縣市</option>'; d.disabled = true; return; }
  d.innerHTML = '<option value="">請選擇鄉鎮市區</option>' + TW[county].map(k => `<option value="${esc(k)}">${esc(k)}</option>`).join('');
  d.disabled = false; d.value = sel && TW[county].includes(sel) ? sel : '';
}
function w1CountyChange() { w1FillDistrict($('w-county').value, ''); w1Preview(); }
function w1Fill(w) {
  $('w-groom').value = w.groom || ''; $('w-bride').value = w.bride || ''; $('w-date').value = w.wedding_date || '';
  $('w-title').value = w.title || ''; $('w-venue').value = w.venue || ''; $('w-phone').value = w.venue_phone || '';
  $('w-address').value = w.venue_address || ''; $('w-maps').value = w.maps_url || ''; $('w-drive').value = w.driving_note || '';
  w1FillCounty(w.venue_county); w1FillDistrict(w.venue_county, w.venue_district);
  $('w-lunar').textContent = w.lunar || '—';
  w1Preview();
}
function w1Collect() {
  return {title:$('w-title').value.trim(), groom:$('w-groom').value.trim(), bride:$('w-bride').value.trim(), wedding_date:$('w-date').value,
    venue:$('w-venue').value.trim(), venue_county:$('w-county').value, venue_district:$('w-district').value, venue_address:$('w-address').value.trim(),
    venue_phone:$('w-phone').value.trim(), maps_url:$('w-maps').value.trim(), driving_note:$('w-drive').value.trim()};
}
function w1Preview() {
  const v = w1Collect();
  const city = v.venue_county ? v.venue_county.slice(0, 2) : '';
  $('w-hero-preview').textContent = (city && v.venue ? city + '・' : '') + (v.venue || '（未填場地）');
  const full = v.venue_county + v.venue_district + v.venue_address;
  $('w-full-preview').textContent = full || '（未填）';
  const custom = v.maps_url !== '';
  $('w-maps-mode').textContent = custom ? '目前使用：自訂連結' : '目前使用：依地址自動產生';
  const href = custom ? v.maps_url : (full ? 'https://www.google.com/maps/dir/?api=1&destination=' + encodeURIComponent(full) + '&travelmode=driving' : '');
  const a = $('w-maps-test');
  if (href && /^https:\/\//.test(href)) { a.href = href; a.style.display = ''; } else { a.removeAttribute('href'); a.style.display = 'none'; }
}
let w1LunarTimer = null;
function w1Lunar() {
  clearTimeout(w1LunarTimer);
  w1LunarTimer = setTimeout(async () => {
    const d = $('w-date').value;
    if (!d) { $('w-lunar').textContent = '—'; return; }
    const r = await (await fetch('/wedding/api/wedding.php?lunar=' + encodeURIComponent(d))).json();
    $('w-lunar').textContent = (r.ok && r.data.lunar) || '—';
  }, 200);
}
function w1Ask() {
  const v = w1Collect();
  if (!v.title) { alert('請填寫婚禮名稱'); return; }
  if (v.venue_county && !v.venue_district) { alert('請選擇鄉鎮市區'); return; }
  const changed = Object.keys(W1_LABEL).filter(k => (v[k] || '') !== (W1_SAVED[k] || ''));
  if (!changed.length) { alert('沒有任何修改'); return; }
  const rows = changed.map(k => `<tr><td>${W1_LABEL[k]}</td><td style="color:#74695C">${esc(W1_SAVED[k]) || '（空白）'}</td><td>${esc(v[k]) || '（空白）'}</td></tr>`);
  if (changed.includes('wedding_date')) rows.push(`<tr><td>農曆（自動）</td><td style="color:#74695C">${esc(W1_SAVED.lunar) || '—'}</td><td>${esc($('w-lunar').textContent)}</td></tr>`);
  $('w1-diff').innerHTML = '<table class="w1-diff"><thead><tr><th>欄位</th><th>原本</th><th>修改後</th></tr></thead><tbody>' + rows.join('') + '</tbody></table>';
  const pages = [...new Set(changed.flatMap(k => W1_WHERE[k]))];
  $('w1-affect').textContent = pages.length ? '會立刻更新：' + pages.join('、') : '這些欄位目前沒有頁面顯示';
  const addrChanged = ['venue_county','venue_district','venue_address'].some(k => changed.includes(k));
  $('w1-mapsnote').style.display = (addrChanged && v.maps_url) ? 'block' : 'none';
  w1Pending = v;
  openModal('modal-w1');
}
async function w1Save() {
  if (!w1Pending) return;
  const btn = $('w1-ok'); btn.disabled = true;
  try {
    const res = await fetch('/wedding/api/wedding.php', {method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
      body: JSON.stringify({csrf: CSRF, action: 'save', ...w1Pending})});
    const r = await res.json();
    if (!r.ok) { alert(r.error || '儲存失敗'); return; }
    closeModal('modal-w1');
    alert('已儲存，首頁等頁面已套用新的婚禮資料');
    location.reload(); // W1-1：重新載入整頁，左上角新人姓名才會同步更新
  } finally { btn.disabled = false; }
}
function openModal(id){ $(id).classList.add('open'); }
function closeModal(id){ $(id).classList.remove('open'); }
w1Fill(W1_SAVED);
</script>
</div></div>
</body></html>
