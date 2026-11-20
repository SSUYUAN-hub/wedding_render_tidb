<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermission('guests');
$pageTitle = '匯入賓客名單';
require_once __DIR__ . '/../includes/layout.php';
?>

<div class="topbar">
  <h2>匯入賓客名單</h2>
  <a class="btn" href="/wedding/pages/guests.php"><i class="ti ti-arrow-left"></i> 返回賓客管理</a>
</div>

<div class="content">
  <style>.col-cake .cake-src{font-size:11px;color:#8A7D6A}.col-cake .cake-bad{color:#B23A22;font-size:12px}</style>
  <div class="hint-box">
    欄位：<b>姓名、電話、人數、跟誰有關、關係類別、備註、喜餅盒數</b>（電話、備註可留空，由賓客填問卷時自己補；人數留空預設為 1；<b>喜餅盒數留白＝依喜餅管理的「關係預設盒數」</b>，填 0＝不發放，有填數字需要喜餅管理的編輯權限）。舊範本沒有喜餅盒數欄也能照常匯入。
    範本是 Excel 檔，欄寬已經調整過、電話欄也設定好文字格式（不會變成科學記號）；<b>填好後可以直接把 .xlsx 檔案上傳，不需要再轉存成 CSV</b>（CSV 檔也一樣能上傳）。
    上傳後「跟誰有關」「關係類別」會變成下拉選單，選項直接讀自資料庫，文字對得上就自動幫你選好，對不上的會標紅、手動選一次即可，不會有打錯字存錯分類的情況。
  </div>

  <div class="card">
    <div class="card-header"><h3>第一步：上傳賓客名單</h3></div>
    <div style="padding:16px">
      <div class="upload-box">
        <i class="ti ti-file-upload"></i>
        <div id="upload-label">尚未選擇檔案</div>
      </div>
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <label class="btn btn-primary" style="cursor:pointer">
          <i class="ti ti-upload"></i> 選擇 Excel 或 CSV 檔案
          <input type="file" accept=".csv,.xlsx,.xls" id="csv-file" style="display:none" onchange="handleFile(this)">
        </label>
        <a class="btn" href="/wedding/api/guests_template.php"><i class="ti ti-download"></i> 下載範本（Excel）</a>
      </div>
    </div>
  </div>

  <div class="card" id="preview-card" style="display:none">
    <div class="card-header"><h3>第二步：確認比對結果</h3></div>
    <div style="padding:16px">
      <div class="import-summary">
        <div class="sum-card"><div class="n" id="sum-ok" style="color:#3B6D11">0</div><div class="l">欄位確認成功</div></div>
        <div class="sum-card"><div class="n" id="sum-need" style="color:#B23A22">0</div><div class="l">需要手動選擇</div></div>
        <div class="sum-card"><div class="n" id="sum-total">0</div><div class="l">總筆數</div></div>
      </div>
      <div style="overflow-x:auto">
      <table>
        <thead><tr><th>姓名</th><th>電話</th><th style="text-align:center">人數</th><th style="min-width:140px">跟誰有關</th><th style="min-width:140px">關係類別</th><th>備註</th><th style="text-align:center;min-width:110px">喜餅盒數</th></tr></thead>
        <tbody id="import-tbody"></tbody>
      </table>
      </div>
      <div style="margin-top:16px;display:flex;gap:10px;justify-content:flex-end">
        <a class="btn" href="/wedding/pages/guests.php">取消</a>
        <button class="btn btn-primary" id="btn-confirm" onclick="confirmImport()" disabled>確認匯入</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.sheetjs.com/xlsx-0.20.3/package/dist/xlsx.full.min.js"></script><!-- 2026-10-19（D3-F4）：0.18.5 → 官方 CDN 0.20.3（修正 CVE-2023-30533、CVE-2024-22363） -->
<script>
const CSRF = <?= json_encode(csrfToken()) ?>;
var whosTree = [];
var importRows = []; // {name, phone, headcount, note, lv1Text, lv2Text}

fetch('/wedding/api/guests_import.php?whos_tree=1')
  .then(r => r.json())
  .then(d => { if (d.ok) whosTree = d.data; });
// G22：各關係新增時的預設喜餅盒數（'0'＝未分類），供預覽顯示「留白＝依規則」的實際盒數
var cakeRules = null, cakeCanEdit = false;
fetch('/wedding/api/guests_import.php?cake_rules=1')
  .then(r => r.json())
  .then(d => { if (d.ok) { cakeRules = d.data.effective; cakeCanEdit = d.data.can_edit; } });
function cakeCellHtml(i, row, leafId) {
  var raw = row.cakeText;
  if (raw === '') {
    var rule = (cakeRules && cakeRules[String(leafId || '0')]) || {boxes: 1, from: '系統預設'};
    return '<span>' + rule.boxes + ' 盒</span><div class="cake-src">依規則：' + esc(rule.from) + '</div>';
  }
  if (!/^(0|[1-9][0-9]*)$/.test(raw)) return '<span class="cake-bad">「' + esc(raw) + '」不是整數</span>';
  if (!cakeCanEdit) return '<span class="cake-bad">' + esc(raw) + ' 盒（需喜餅編輯權限，請留白）</span>';
  return '<span>' + Number(raw) + ' 盒</span><div class="cake-src">範本指定</div>';
}
function cakeRowOk(row) { return row.cakeText === '' || (/^(0|[1-9][0-9]*)$/.test(row.cakeText) && cakeCanEdit); }

function parseCSV(text) {
  text = text.replace(/^﻿/, '');
  var lines = text.split(/\r\n|\n|\r/).filter(l => l.length > 0);
  return lines.map(function(line) {
    var cells = [];
    var cur = '', inQuotes = false;
    for (var i = 0; i < line.length; i++) {
      var ch = line[i];
      if (inQuotes) {
        if (ch === '"') {
          if (line[i+1] === '"') { cur += '"'; i++; }
          else inQuotes = false;
        } else cur += ch;
      } else {
        if (ch === '"') inQuotes = true;
        else if (ch === ',') { cells.push(cur); cur = ''; }
        else cur += ch;
      }
    }
    cells.push(cur);
    return cells.map(c => c.trim());
  });
}

function handleFile(input) {
  var file = input.files[0];
  if (!file) return;
  document.getElementById('upload-label').textContent = '已選擇檔案：' + file.name;
  var isExcel = /\.xlsx?$/i.test(file.name);
  var reader = new FileReader();
  reader.onload = function(e) {
    var rows;
    try {
      if (isExcel) {
        var wb = XLSX.read(e.target.result, {type: 'array'});
        var ws = wb.Sheets[wb.SheetNames[0]];
        rows = XLSX.utils.sheet_to_json(ws, {header: 1, raw: false, defval: ''});
      } else {
        rows = parseCSV(e.target.result);
      }
    } catch (err) {
      alert('檔案讀取失敗，請確認是有效的 Excel 或 CSV 檔案');
      return;
    }
    applyRows(rows);
  };
  if (isExcel) reader.readAsArrayBuffer(file);
  else reader.readAsText(file, 'UTF-8');
}

function applyRows(rows) {
  if (!rows.length) { alert('檔案是空的'); return; }
  rows.shift(); // 第一行是標題，略過
  importRows = rows.filter(r => r[0] && String(r[0]).trim()).map(function(r) {
    return {
      name: String(r[0] || '').trim(),
      phone: String(r[1] || '').trim(),
      headcount: parseInt(r[2]) > 0 ? parseInt(r[2]) : 1,
      lv1Text: String(r[3] || '').trim(),
      lv2Text: String(r[4] || '').trim(),
      note: String(r[5] || '').trim(),
      cakeText: String(r[6] == null ? '' : r[6]).trim(),   // G22：第 7 欄喜餅盒數，留白＝依規則
    };
  });
  if (!importRows.length) { alert('沒有可匯入的資料列'); return; }
  checkDuplicatesAndRender();
}

var dupStatusLabel = {confirmed:'已確認', pending:'待確認', declined:'婉拒'};

async function checkDuplicatesAndRender() {
  var names = importRows.map(r => r.name).filter((v, i, a) => a.indexOf(v) === i);
  var dupMatches = {};
  try {
    var res = await fetch('/wedding/api/guests_import.php', {
      method: 'POST',
      headers: {'Content-Type':'application/json', 'X-CSRF-Token': CSRF},
      body: JSON.stringify({csrf: CSRF, action: 'check_duplicates', names: names})
    });
    var data = await res.json();
    if (data.ok && data.data) dupMatches = data.data;
  } catch (e) {}
  importRows.forEach(function(r) {
    var matches = dupMatches[r.name] || [];
    r.dupMatches = matches;
    r.dupResolution = matches.length ? 'apply' : 'new';
    r.dupTargetId = matches.length ? matches[0].id : null;
  });
  renderPreview();
}

function fmtDT(s) {
  if (!s) return '—';
  var d = new Date(String(s).replace(' ', 'T'));
  if (isNaN(d.getTime())) return esc(s);
  var p = function(n){ return String(n).padStart(2,'0'); };
  return (d.getMonth()+1) + '/' + d.getDate() + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
}

function toggleDupCompare(i) {
  var el = document.getElementById('cmp-' + i);
  if (el) el.classList.toggle('open');
}

function setDupResolution(i, mode, targetId) {
  importRows[i].dupResolution = mode;
  if (mode === 'apply') importRows[i].dupTargetId = targetId;
  var box = document.getElementById('cmp-' + i);
  if (box) {
    box.querySelectorAll('.opt').forEach(function(o){ o.classList.remove('picked'); });
    box.querySelector('[data-mode="' + mode + (targetId ? '-' + targetId : '') + '"]').classList.add('picked');
  }
  // G22：套用既有資料不改喜餅；改回新增時依喜餅盒數欄重新顯示
  var tr = document.querySelector('#import-tbody tr[data-i="' + i + '"]'), cell = tr && tr.querySelector('.col-cake');
  if (cell) { if (mode === 'apply') cell.innerHTML = '<span class="cake-src">套用既有資料，不改喜餅</span>'; else refreshCakeCell(tr); updateSummary(); }
}

function dupFlagHtml(i, row) {
  if (!row.dupMatches || !row.dupMatches.length) return '';
  return '<div class="dup-flag" onclick="toggleDupCompare(' + i + ')"><i class="ti ti-alert-triangle"></i> 已有相同姓名，點我比較</div>';
}

function compareRowHtml(i, row) {
  if (!row.dupMatches || !row.dupMatches.length) return '';
  var existingHtml = row.dupMatches.map(function(m) {
    return '<div class="compare-col">' +
      '<h4>現有資料庫裡的這筆（' + esc(row.name) + '）</h4>' +
      '<div class="r"><span>RSVP 狀態</span><span>' + (dupStatusLabel[m.rsvp_status] || m.rsvp_status) + '</span></div>' +
      (m.not_in_list == 1 ? '<div class="r"><span>標記</span><span style="color:#B23A22">不在名單中</span></div>' : '') +
      '<div class="r"><span>桌次</span><span>' + esc(m.table_name || '待分配') + '</span></div>' +
      '<div class="r"><span>電話</span><span>' + esc(m.phone || '—') + '</span></div>' +
      '<div class="r"><span>人數</span><span>' + (m.headcount || 1) + ' 人</span></div>' +
      '<div class="r"><span>報到</span><span>' + (m.checked_in == 1 ? '已報到　' + fmtDT(m.checked_in_at) : '未到') + '</span></div>' +
      '<div class="r"><span>備註</span><span>' + esc(m.note || '—') + '</span></div>' +
      '<div class="r"><span>建立時間</span><span>' + fmtDT(m.created_at) + '</span></div>' +
      '<label class="opt' + (row.dupResolution==='apply' && row.dupTargetId==m.id ? ' picked' : '') + '" data-mode="apply-' + m.id + '" style="margin-top:10px">' +
      '<input type="radio" name="dup' + i + '" ' + (row.dupResolution==='apply' && row.dupTargetId==m.id ? 'checked' : '') + ' onclick="setDupResolution(' + i + ',\'apply\',' + m.id + ')">' +
      '<div><div class="t">套用到這筆（建議）</div><div class="d">不新增，把這次匯入的分類補進這筆既有資料，並取消「不在名單中」標記；電話／人數／備註等既有資料維持不變</div></div>' +
      '</label>' +
      '</div>';
  }).join('');
  return '<tr class="compare-row"><td colspan="7"><div class="compare-box" id="cmp-' + i + '">' +
    '<div class="compare-grid">' + existingHtml +
    '<div class="compare-col"><h4>這次匯入的這筆（' + esc(row.name) + '）</h4>' +
    '<div class="r"><span>電話</span><span>' + esc(row.phone || '—') + '</span></div>' +
    '<div class="r"><span>人數</span><span>' + row.headcount + ' 人</span></div>' +
    '<div class="r"><span>跟誰有關</span><span>' + esc(row.lv1Text || '—') + '</span></div>' +
    '<div class="r"><span>關係類別</span><span>' + esc(row.lv2Text || '—') + '</span></div>' +
    '<div class="r"><span>備註</span><span>' + esc(row.note || '—') + '</span></div>' +
    '<label class="opt' + (row.dupResolution==='new' ? ' picked' : '') + '" data-mode="new" style="margin-top:10px">' +
    '<input type="radio" name="dup' + i + '" ' + (row.dupResolution==='new' ? 'checked' : '') + ' onclick="setDupResolution(' + i + ',\'new\')">' +
    '<div><div class="t">當作不同人，仍然新增</div><div class="d">如果只是剛好同名、其實是不同人，選這個會照原本流程新增一筆全新的賓客資料</div></div>' +
    '</label>' +
    '</div></div></div></td></tr>';
}

function findTop(label) {
  return whosTree.find(t => t.label === label);
}

function renderPreview() {
  document.getElementById('preview-card').style.display = 'block';
  var tbody = document.getElementById('import-tbody');
  tbody.innerHTML = importRows.map(function(row, i) {
    var top = findTop(row.lv1Text);
    var topId = top ? top.id : '';
    var children = top ? top.children : [];
    var leaf = children.find(c => c.label === row.lv2Text);
    var leafId = leaf ? leaf.id : '';
    var dataRow = '<tr data-i="' + i + '">' +
      '<td>' + esc(row.name) + dupFlagHtml(i, row) + '</td>' +
      '<td>' + esc(row.phone || '—') + '</td>' +
      '<td style="text-align:center">' + row.headcount + '</td>' +
      '<td>' + lv1SelectHtml(i, topId) + '</td>' +
      '<td>' + lv2SelectHtml(i, children, leafId) + '</td>' +
      '<td class="col-note" title="' + esc(row.note || '') + '">' + esc(row.note || '—') + '</td>' +
      '<td class="col-cake" style="text-align:center">' + (row.dupResolution === 'apply' ? '<span class="cake-src">套用既有資料，不改喜餅</span>' : cakeCellHtml(i, row, leafId)) + '</td>' +
      '</tr>';
    return dataRow + compareRowHtml(i, row);
  }).join('');
  updateSummary();
}

function lv1SelectHtml(i, selectedId) {
  var opts = '<option value="">請選擇</option>' + whosTree.map(function(t) {
    return '<option value="' + t.id + '"' + (String(t.id) === String(selectedId) ? ' selected' : '') + '>' + esc(t.label) + '</option>';
  }).join('');
  return '<select class="cat-select' + (selectedId ? '' : ' need') + '" onchange="onLv1Change(' + i + ', this)">' + opts + '</select>';
}

function lv2SelectHtml(i, children, selectedId) {
  var opts = '<option value="">請選擇</option>' + children.map(function(c) {
    return '<option value="' + c.id + '"' + (String(c.id) === String(selectedId) ? ' selected' : '') + '>' + esc(c.label) + '</option>';
  }).join('');
  return '<select class="cat-select' + (selectedId ? '' : ' need') + '" onchange="refreshCakeCell(this.closest(\'tr\'));updateSummary()">' + opts + '</select>';
}

function onLv1Change(i, sel) {
  var top = whosTree.find(t => String(t.id) === String(sel.value));
  var td = sel.closest('tr').querySelectorAll('td')[4];
  td.innerHTML = lv2SelectHtml(i, top ? top.children : [], '');
  refreshCakeCell(sel.closest('tr'));
  sel.className = 'cat-select' + (sel.value ? '' : ' need');
  updateSummary();
}

function refreshCakeCell(tr) {
  var i = parseInt(tr.getAttribute('data-i')), row = importRows[i], cell = tr.querySelector('.col-cake');
  if (!cell || row.dupResolution === 'apply') return;
  cell.innerHTML = cakeCellHtml(i, row, tr.querySelectorAll('select')[1].value);
}

function updateSummary() {
  var rows = document.querySelectorAll('#import-tbody tr[data-i]');
  var ok = 0, need = 0;
  rows.forEach(function(tr) {
    var selects = tr.querySelectorAll('select');
    var allPicked = Array.prototype.every.call(selects, function(s) { return s.value; });
    selects.forEach(function(s) { s.classList.toggle('need', !s.value); });
    var row = importRows[parseInt(tr.getAttribute('data-i'))];
    if (row.dupResolution !== 'apply' && !cakeRowOk(row)) allPicked = false;   // G22：喜餅盒數有誤也要先修正
    if (allPicked) ok++; else need++;
  });
  document.getElementById('sum-ok').textContent = ok;
  document.getElementById('sum-need').textContent = need;
  document.getElementById('sum-total').textContent = rows.length;
  document.getElementById('btn-confirm').disabled = need > 0;
}

async function confirmImport() {
  var btn = document.getElementById('btn-confirm');
  btn.disabled = true; btn.textContent = '匯入中...';
  var rows = document.querySelectorAll('#import-tbody tr[data-i]');
  var payload = Array.prototype.map.call(rows, function(tr) {
    var i = parseInt(tr.getAttribute('data-i'));
    var selects = tr.querySelectorAll('select');
    var leafId = selects[1].value;
    var row = importRows[i];
    if (row.dupResolution === 'apply' && row.dupTargetId) {
      return { apply_to_id: row.dupTargetId, relation_type_id: leafId || null };
    }
    return {
      name: row.name,
      phone: row.phone,
      headcount: row.headcount,
      note: row.note,
      relation_type_id: leafId || null,
      cake_boxes: row.cakeText,
    };
  });
  try {
    var res = await fetch('/wedding/api/guests_import.php', {
      method: 'POST',
      headers: {'Content-Type':'application/json', 'X-CSRF-Token': CSRF},
      body: JSON.stringify({csrf: CSRF, action: 'import', rows: payload})
    });
    var data = await res.json();
    if (data.ok) {
      var msg = '成功匯入 ' + data.data.inserted + ' 筆新賓客資料';
      if (data.data.applied > 0) msg += '，套用到 ' + data.data.applied + ' 筆既有資料';
      alert(msg);
      location.href = '/wedding/pages/guests.php';
    } else {
      alert(data.error || '匯入失敗');
      btn.disabled = false; btn.textContent = '確認匯入';
    }
  } catch (e) {
    alert('網路錯誤，請重試');
    btn.disabled = false; btn.textContent = '確認匯入';
  }
}

function esc(s) {
  return String(s ?? '').replace(/[&<>"']/g, function(c) {
    return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
  });
}
</script>
</div></div>
</body></html>
