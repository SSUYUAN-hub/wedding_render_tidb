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
$st = $db->prepare("SELECT title, groom, bride, wedding_date, venue, venue_county, venue_district, venue_address, venue_phone, maps_url, driving_note, rsvp_enabled FROM weddings WHERE id=?");
$st->execute([$wid]);
$W = $st->fetch() ?: [];
$W['lunar'] = wedding_lunar($W['wedding_date'] ?? null);
$J = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
require_once __DIR__ . '/../includes/layout.php';
?>
<div class="topbar"><h2>婚禮資料</h2></div>
<div class="content w1-content">
  <div class="card w1-panel">
    <div class="w1-columns">
      <section class="w1-basic" aria-labelledby="w1-basic-heading">
        <h3 id="w1-basic-heading" class="w1-sec">新人與日期</h3>
        <div class="w1-names">
          <div class="form-group"><label for="w-groom">新郎姓名</label><input type="text" id="w-groom" maxlength="50"></div>
          <div class="form-group"><label for="w-bride">新娘姓名</label><input type="text" id="w-bride" maxlength="50"></div>
        </div>
        <div class="form-group"><label for="w-title">婚禮名稱 *</label><input type="text" id="w-title" maxlength="100"></div>
        <div class="form-group w1-date"><label for="w-date">婚禮日期</label><input type="date" id="w-date" oninput="w1Lunar()"></div>
        <div class="w1-lunar"><span id="w-lunar" aria-live="polite">—</span></div>
        <section class="w1-replies" aria-labelledby="w1-rsvp-heading">
          <div class="w1-switch-row">
            <h3 id="w1-rsvp-heading" class="w1-reply-title">出席回覆問卷</h3>
            <label class="w1-switch"><input type="checkbox" id="w-rsvp" role="switch" aria-label="接受問卷回覆" onchange="w1GatePreview()"><span id="w-rsvp-state" aria-live="polite">接受回覆</span></label>
          </div>
          <p class="w1-help">關閉後停止收件，既有回覆與報到功能保留。</p>
          <p class="w1-help" id="w-rsvp-pending" hidden>尚未儲存</p>
        </section>
      </section>
      <section class="w1-venue" aria-labelledby="w1-venue-heading">
        <h3 id="w1-venue-heading" class="w1-sec">場地與交通</h3>
        <div class="w1-venue-row">
          <div class="form-group"><label for="w-venue">婚宴場地名稱</label><input type="text" id="w-venue" maxlength="200"></div>
          <div class="form-group"><label for="w-phone">場地電話</label><input type="tel" id="w-phone" maxlength="30"></div>
        </div>
        <div class="form-group"><label for="w-address">場地地址</label>
          <div class="w1-addr">
            <div class="w1-addr-top"><select id="w-county" aria-label="縣市" onchange="w1CountyChange()"></select>
            <select id="w-district" aria-label="鄉鎮市區" onchange="w1Preview()" disabled></select></div>
            <input type="text" id="w-address" placeholder="路名、門牌" maxlength="200" oninput="w1Preview()">
          </div>
        </div>
        <div class="w1-navigation"><span id="w-maps-mode"></span><a id="w-maps-test" href="#" target="_blank" rel="noopener">測試導航 →</a></div>
        <div class="form-group w1-driving"><label for="w-drive">開車交通說明</label><textarea id="w-drive" rows="3" maxlength="1000"></textarea></div>
      </section>
    </div>
    <details class="w1-custom" id="w1-custom"><summary>自訂導航設定</summary>
      <div class="form-group"><label for="w-maps">自訂 Google 導航連結（選填）</label><input type="url" id="w-maps" maxlength="500" placeholder="留空則依場地地址產生" oninput="w1Preview()"></div>
    </details>
    <div class="w1-actions"><button class="btn" onclick="w1Fill(W1_SAVED)">還原</button><button class="btn btn-primary" id="w-save" onclick="w1Ask()">儲存變更</button></div>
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
.w1-content { min-width:0; }
.w1-panel { margin:0; }
.w1-columns { display:grid; grid-template-columns:minmax(0,2fr) minmax(0,3fr); gap:30px; padding:26px; align-items:start; }
.w1-columns > *, .w1-content .form-group { min-width:0; }
.w1-basic { border-right:1px solid #E9DFCE; padding-right:28px; }
.w1-sec { font:500 15px/1.6 'Noto Serif TC',serif; margin:0 0 22px; }
.w1-content .form-group { margin-bottom:17px; }
.w1-content .form-group input,.w1-content .form-group select,.w1-content .form-group textarea { padding:9px 11px; border-radius:7px; }
.w1-names { display:grid; grid-template-columns:repeat(2,minmax(0,220px)); gap:12px; }
.w1-content .w1-date { max-width:208px; margin-bottom:7px; }
.w1-lunar { font-size:12px; color:#817565; line-height:1.8; }
.w1-replies { border-top:1px solid #E9DFCE; padding-top:22px; margin-top:30px; }
.w1-switch-row { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:11px; }
.w1-reply-title { font-size:13px; font-weight:500; margin:0; }
.w1-switch { display:flex; align-items:center; gap:8px; font-size:12px; white-space:nowrap; cursor:pointer; min-height:32px; }
.w1-switch input { appearance:none; margin:0; width:34px; height:20px; background:#C9C0B2; border-radius:14px; position:relative; cursor:pointer; flex-shrink:0; }
.w1-switch input::after { content:''; position:absolute; top:3px; left:3px; width:14px; height:14px; background:#fff; border-radius:50%; transition:transform .15s; }
.w1-switch input:checked { background:#9C7F52; }
.w1-switch input:checked::after { transform:translateX(14px); }
.w1-switch input:focus-visible { outline:2px solid #7A6547; outline-offset:3px; }
.w1-help { font-size:12px; color:#817565; line-height:1.8; margin:0; }
.w1-venue-row { display:grid; grid-template-columns:minmax(0,1.4fr) minmax(130px,1fr); gap:12px; }
.w1-addr { display:grid; gap:10px; }
.w1-addr-top { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; max-width:300px; }
.w1-addr input { width:100%; }
.w1-addr select:disabled { background:#F1EEEA; color:#8A8178; }
.w1-navigation { display:flex; flex-wrap:wrap; gap:8px 15px; align-items:center; font-size:12px; color:#817565; margin:-3px 0 18px; }
.w1-navigation a { color:#9C7F52; text-decoration:underline; text-underline-offset:3px; }
.w1-custom { border-top:1px solid #E9DFCE; padding:0 26px; }
.w1-custom summary { cursor:pointer; font-size:12px; color:#817565; padding:15px 0; list-style:none; }
.w1-custom summary::-webkit-details-marker { display:none; }
.w1-custom summary::before { content:'＋'; color:#9C7F52; margin-right:9px; }
.w1-custom[open] summary::before { content:'－'; }
.w1-custom summary:focus-visible { outline:2px solid #9C7F52; outline-offset:2px; }
.w1-custom .form-group { padding:5px 0 2px; }
.w1-content .w1-driving { margin-bottom:0; }
.w1-driving textarea { min-height:88px; }
.w1-actions { display:flex; flex-wrap:wrap; justify-content:flex-end; gap:10px; padding:17px 26px; border-top:1px solid #E9DFCE; }
.w1-actions .btn { border-radius:7px; padding:8px 17px; }
.w1-warn { font-size:12px; line-height:1.6; color:#854F0B; background:#FAEEDA; border-radius:8px; padding:8px 12px; }
.w1-note { font-size:12px; line-height:1.6; color:#5E544A; background:#F6F4F1; border-radius:8px; padding:8px 12px; margin-top:8px; }
.w1-diff { width:100%; border-collapse:collapse; font-size:12px; }
.w1-diff th, .w1-diff td { border-bottom:0.5px solid #E6DCC8; padding:7px 8px; text-align:left; vertical-align:top; word-break:break-all; }
.w1-diff th { background:#F3E9D4; color:#74695C; font-weight:500; }
.w1-diff td:last-child { font-weight:500; }


@media (max-width:950px) { .w1-columns { gap:22px; padding:22px; } .w1-basic { padding-right:20px; } .w1-names,.w1-venue-row { grid-template-columns:1fr; gap:0; } .w1-switch-row { flex-wrap:wrap; } }
@media (max-width:768px) {
  .w1-columns { grid-template-columns:1fr; gap:25px; padding:22px 18px; }
  .w1-basic { border-right:0; border-bottom:1px solid #E9DFCE; padding:0 0 24px; }
  .w1-names { grid-template-columns:repeat(2,minmax(0,1fr)); gap:12px; }
  .w1-content .form-group input,.w1-content .form-group select,.w1-content .form-group textarea { font-size:16px; min-height:44px; }
  .w1-custom { padding:0 18px; } .w1-actions { padding:16px 18px; }
  .w1-switch,.w1-custom summary { min-height:44px; }
}
@media (prefers-reduced-motion:reduce) { .w1-switch input::after { transition:none; } }
</style>

<script>
const CSRF = <?= json_encode(csrfToken()) ?>;
const TW = <?= json_encode(TW_DISTRICTS, $J) ?>;
let W1_SAVED = <?= json_encode($W, $J) ?>;
const W1_LABEL = {groom:'新郎姓名', bride:'新娘姓名', wedding_date:'婚禮日期', title:'婚禮名稱', venue:'婚宴場地名稱',
  venue_county:'縣市', venue_district:'鄉鎮市區', venue_address:'其餘地址', venue_phone:'場地電話', maps_url:'Google 導航連結', driving_note:'開車交通說明', rsvp_enabled:'出席回覆問卷'};
const W1_WHERE = {groom:['後台左上角','首頁','RSVP 表單','報到查詢頁'], bride:['後台左上角','首頁','RSVP 表單','報到查詢頁'],
  wedding_date:['首頁','RSVP 表單'], venue:['首頁','RSVP 表單'], venue_county:['首頁'], venue_district:['首頁'], venue_address:['首頁'],
  venue_phone:['首頁'], maps_url:['首頁'], driving_note:['首頁'], title:['後台左上角','各頁瀏覽器標題'], rsvp_enabled:['出席回覆問卷']};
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
  $('w-rsvp').checked = String(w.rsvp_enabled) === '1';
  $('w1-custom').open = !!w.maps_url;
  w1GatePreview();
  w1Preview();
}
function w1GatePreview() {
  $('w-rsvp-state').textContent = $('w-rsvp').checked ? '接受回覆' : '停止收件';
  $('w-rsvp-pending').hidden = ($('w-rsvp').checked ? '1' : '0') === String(W1_SAVED.rsvp_enabled);
}
function w1Display(key, value) { return key === 'rsvp_enabled' ? (String(value) === '1' ? '開啟' : '關閉') : (esc(value) || '（空白）'); }
function w1Collect() {
  return {title:$('w-title').value.trim(), groom:$('w-groom').value.trim(), bride:$('w-bride').value.trim(), wedding_date:$('w-date').value,
    venue:$('w-venue').value.trim(), venue_county:$('w-county').value, venue_district:$('w-district').value, venue_address:$('w-address').value.trim(),
    venue_phone:$('w-phone').value.trim(), maps_url:$('w-maps').value.trim(), driving_note:$('w-drive').value.trim(), rsvp_enabled:$('w-rsvp').checked ? '1' : '0'};
}
function w1Preview() {
  const v = w1Collect();
  const full = v.venue_county + v.venue_district + v.venue_address;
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
  if (!v.title) { $('w-title').focus(); alert('請填寫婚禮名稱'); return; }
  if (v.venue_county && !v.venue_district) { alert('請選擇鄉鎮市區'); return; }
  const changed = Object.keys(W1_LABEL).filter(k => String(v[k] ?? '') !== String(W1_SAVED[k] ?? ''));
  if (!changed.length) { alert('沒有任何修改'); return; }
  const rows = changed.map(k => `<tr><td>${W1_LABEL[k]}</td><td style="color:#74695C">${w1Display(k,W1_SAVED[k])}</td><td>${w1Display(k,v[k])}</td></tr>`);
  if (changed.includes('wedding_date')) rows.push(`<tr><td>農曆（自動）</td><td style="color:#74695C">${esc(W1_SAVED.lunar) || '—'}</td><td>${esc($('w-lunar').textContent)}</td></tr>`);
  $('w1-diff').innerHTML = '<table class="w1-diff"><thead><tr><th>欄位</th><th>原本</th><th>修改後</th></tr></thead><tbody>' + rows.join('') + '</tbody></table>';
  const pages = [...new Set(changed.flatMap(k => W1_WHERE[k]))];
  $('w1-affect').textContent = pages.length ? '會立刻更新：' + pages.join('、') : '這些欄位目前沒有頁面顯示';
  if (changed.includes('rsvp_enabled')) $('w1-affect').textContent += v.rsvp_enabled === '0' ? '。儲存後停止接受公開回覆，既有資料及報到功能不受影響。' : '。儲存後重新開放賓客填寫。';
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
    alert('婚禮設定已儲存');
    location.reload(); // W1-1：重新載入整頁，左上角新人姓名才會同步更新
  } finally { btn.disabled = false; }
}
function openModal(id){ $(id).classList.add('open'); }
function closeModal(id){ $(id).classList.remove('open'); }
w1Fill(W1_SAVED);
</script>
</div></div>
</body></html>
