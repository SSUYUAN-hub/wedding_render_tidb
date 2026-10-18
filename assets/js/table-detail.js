// 共用：表格「詳細資料」彈出視窗（手機版把次要欄位收進這裡，避免左右滑動）
function escAttr(s) {
  return String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

function showDetailModal(btn) {
  var pairs = {};
  try { pairs = JSON.parse(btn.dataset.detail || '{}'); } catch (e) {}
  var title = btn.dataset.title || '詳細資料';
  var body = document.getElementById('row-detail-body');
  var html = '';
  Object.keys(pairs).forEach(function (k) {
    html += '<div class="detail-row"><span class="detail-label">' + k + '</span><span class="detail-value">' + pairs[k] + '</span></div>';
  });
  body.innerHTML = html || '<div style="color:#8A7D6A;text-align:center;padding:12px">無資料</div>';
  document.getElementById('row-detail-title').textContent = title;
  document.getElementById('modal-row-detail').classList.add('open');
}

function closeDetailModal() {
  document.getElementById('modal-row-detail').classList.remove('open');
}
