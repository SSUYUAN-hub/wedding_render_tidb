<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermission('guests');
$pageTitle = '賓客管理';
$pageStyles = ['guests-ui.css'];
$canCakeView = isAdmin() || hasPermission('cakes');            // G22：喜餅欄位只給喜餅管理權限
$canCakeEdit = $canCakeView && hasEditPermission();
$db = getDB();
$wid = currentWeddingId();

// 統計
$stats = $db->prepare("
  SELECT
    COUNT(*) AS total,
    SUM(rsvp_status='confirmed') AS confirmed,
    SUM(rsvp_status='pending')   AS pending
  FROM guests WHERE wedding_id = ?
");
$stats->execute([$wid]);
$s = $stats->fetch();

$headStmt = $db->prepare("SELECT COALESCE(SUM(headcount),0) AS total FROM guests WHERE wedding_id=? AND rsvp_status='confirmed'");
$headStmt->execute([$wid]);
$totalHeadcount = (int)$headStmt->fetchColumn();

// 桌位選單
$tableOpts = $db->prepare("SELECT id, name FROM tables_setup WHERE wedding_id = ? ORDER BY name");
$tableOpts->execute([$wid]);
$tableOpts = $tableOpts->fetchAll();

require_once __DIR__ . '/../includes/layout.php';
?>

<div class="topbar guests-topbar">
  <h2>賓客管理</h2><div class="topbar-actions">
    <!-- G27：固定的新增鈕在左、收折選單在右（全系統一致） -->
    <button class="btn btn-primary" onclick="openAddGuestModal()"><i class="ti ti-plus" aria-hidden="true"></i><span class="guest-add-long">新增賓客</span><span class="guest-add-short">新增</span></button>
    <details class="guest-tools"><summary class="btn" aria-label="管理工具"><i class="ti ti-adjustments-horizontal" aria-hidden="true"></i><span class="guest-tools-label">管理工具</span></summary>
      <div class="guest-tools-menu"><?php if (isAdmin()): ?><a href="/wedding/pages/guests_relations.php">關係分類管理</a><?php endif; ?><a href="/wedding/pages/guests_import.php">匯入賓客名單</a></div>
    </details>
  </div>
</div>

<div class="content guests-content">
  <!-- 統計 -->
  <div class="stats-row">
    <div class="stat-card"><div class="stat-label">總邀請</div><div class="stat-value" id="stat-total"><?= $s['total'] ?></div><div class="stat-sub">人</div></div>
    <div class="stat-card"><div class="stat-label">確認出席</div><div class="stat-value" id="stat-confirmed" style="color:#3B6D11"><?= $s['confirmed'] ?></div></div>
    <div class="stat-card"><div class="stat-label">待回覆</div><div class="stat-value" id="stat-pending" style="color:#854F0B"><?= $s['pending'] ?></div></div>
    <div class="stat-card"><div class="stat-label">預計出席人數</div><div class="stat-value" id="stat-headcount" style="color:#7A6547"><?= $totalHeadcount ?></div><div class="stat-sub">含同行</div></div>
  </div>

  <div class="card guests-card">
    <div class="guest-search-row"><label class="guest-search"><i class="ti ti-search" aria-hidden="true"></i><input type="text" id="q" aria-label="搜尋姓名、桌次" placeholder="搜尋姓名、桌次..." oninput="loadGuests()"></label>
      <button type="button" class="btn guest-filter-open" onclick="openGuestFilters()"><i class="ti ti-adjustments-horizontal" aria-hidden="true"></i><span id="guest-filter-label">篩選</span></button>
      <div class="guest-result-tools"><span id="guest-result-count" aria-live="polite"></span><?php if (hasEditPermission()): ?><button class="select-toggle" id="select-toggle-btn" onclick="toggleSelectMode()"><i class="ti ti-checklist"></i> 多選</button><?php endif; ?></div>
    </div>
    <div class="guest-filter-fields guest-filter-desktop" id="guest-filter-desktop"></div>
    <div class="guest-select-all" id="guest-select-all" hidden><button type="button" onclick="toggleSelectAll()">全選本頁／取消全選</button></div>
    <table class="guests-table">
      <thead>
        <tr id="guest-thead-row"><th class="guest-name-col">姓名</th><th class="col-secondary guest-table-col">桌次</th><th class="col-secondary guest-relation-col">關係</th><th class="guest-count-col">人數</th><th class="guest-rsvp-col">RSVP</th><th class="col-secondary guest-checkin-col">報到</th><th class="col-secondary guest-note-col">備註</th><th class="guest-action-col">操作</th></tr>
      </thead>
      <tbody id="guest-tbody"><tr><td colspan="8" style="text-align:center;color:#8A7D6A;padding:24px">載入中...</td></tr></tbody>
    </table>
  </div>
</div>

<div class="bulkbar" id="bulk-bar" style="display:none">
  <span>已選取 <b id="bulk-count">0</b> 筆</span>
  <button class="btn-link" onclick="toggleSelectAll()">全選本頁</button>
  <button class="btn-del" onclick="bulkDeleteGuests()"><i class="ti ti-trash"></i> 刪除已選取</button>
  <button class="btn-link" onclick="exitSelectMode()">取消</button>
</div>


<dialog class="guest-dialog" id="guest-filter-dialog" aria-labelledby="guest-filter-title"><h3 id="guest-filter-title">篩選賓客</h3><div class="guest-filter-fields" id="guest-filter-draft"></div><div class="guest-dialog-actions"><button class="btn" onclick="clearGuestDraft()">清除</button><button class="btn" onclick="closeGuestDialog('guest-filter-dialog')">取消</button><button class="btn btn-primary" onclick="applyGuestDraft()">套用篩選</button></div></dialog>
<dialog class="guest-dialog" id="guest-more-dialog" aria-labelledby="guest-more-title"><h3 id="guest-more-title"></h3><div id="guest-more-body"></div><div class="guest-dialog-actions"><button class="btn" onclick="closeGuestDialog('guest-more-dialog')">取消</button></div></dialog>

<!-- 新增 Modal -->
<div class="modal-overlay" id="modal-add">
  <div class="modal">
    <h3>新增賓客</h3>
    <div class="form-group"><label>姓名 *</label><input type="text" id="a-name" placeholder="請輸入姓名"></div>
    <div class="form-group"><label>桌次</label>
      <select id="a-table">
        <option value="">待分配</option>
        <?php foreach ($tableOpts as $t): ?>
        <option value="<?= $t['id'] ?>"><?= htmlspecialchars($t['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group"><label>關係</label>
      <div style="display:flex;gap:8px">
        <select id="a-relation-top" onchange="onRelationTopChange('a')" style="flex:1"></select>
        <select id="a-relation-sub" style="flex:1"></select>
      </div>
    </div>
    <?php if ($canCakeEdit): ?>
    <style>.guest-cake-box{border:1px dashed #C9A24A;border-radius:10px;padding:10px 12px;background:#FFFBF0}.guest-cake-hint{font-size:12px;color:#8A7D6A;margin-top:6px;line-height:1.6}.guest-cake-hint a{color:#9C7F52;margin-left:4px}.guest-cake-tag{display:inline-block;font-size:11px;border-radius:4px;padding:1px 6px;margin-right:4px;background:#F2E9D5;color:#74695C}.guest-cake-tag.is-manual{background:#FFE9C7;color:#8A5A10}</style>
    <!-- G22：新增時同步設定喜餅盒數（依關係預設盒數帶入，可手動改；只對喜餅管理＋編輯權限顯示） -->
    <div class="form-group guest-cake-box"><label for="a-cake">喜餅盒數</label>
      <input type="number" id="a-cake" min="0" max="2147483647" step="1" inputmode="numeric" value="1" style="width:100px">
      <div class="guest-cake-hint" id="a-cake-hint"></div>
    </div>
    <?php endif; ?>
    <div class="form-group"><label>出席人數</label><input type="number" id="a-count" min="1" max="20" value="1" style="width:100px"></div>
    <div class="form-group"><label>活動類型</label>
      <select id="a-event-type">
        <option value="full">證婚＋晚宴</option>
        <option value="dinner" selected>僅晚宴</option>
      </select>
    </div>
    <div class="form-group"><label>餐點偏好</label>
      <select id="a-meal" onchange="toggleMixedMeal('a', this.value)">
        <option value="normal" selected>葷食</option>
        <option value="vegetarian">素食</option>
        <option value="mixed">葷素皆有</option>
      </select>
    </div>
    <div class="form-group" id="a-meal-mix" style="display:none">
      <label>葷素人數分配</label>
      <div style="display:flex;gap:8px;align-items:center">
        <input type="number" id="a-meat" min="0" max="20" value="0" placeholder="葷" style="width:80px;text-align:center">
        <span style="color:#8A7D6A;font-size:12px">葷／素</span>
        <input type="number" id="a-veg" min="0" max="20" value="0" placeholder="素" style="width:80px;text-align:center">
      </div>
    </div>
    <div class="form-group">
      <label style="display:flex;align-items:center;gap:6px;cursor:pointer"><input type="checkbox" id="a-baby-seat" onchange="toggleBabySeat('a', this.checked)" style="width:auto">需要嬰兒座椅</label>
      <div id="a-baby-seat-wrap" style="display:none;margin-top:8px">
        <input type="number" id="a-baby-seat-count" min="1" max="10" value="1" style="width:100px" placeholder="座椅張數">
      </div>
    </div>
    <div class="form-group">
      <label style="display:flex;align-items:center;gap:6px;cursor:pointer"><input type="checkbox" id="a-mail-invite" onchange="toggleMailInvite('a', this.checked)" style="width:auto">需要寄送紙本喜帖</label>
      <div id="a-mail-wrap" style="display:none;margin-top:8px">
        <input type="text" id="a-mail-recipient" placeholder="收件人姓名" style="margin-bottom:8px">
        <input type="text" id="a-mail-address" placeholder="寄送地址">
      </div>
    </div>
    <div class="form-group"><label>RSVP 狀態</label>
      <select id="a-status">
        <option value="pending">待確認</option>
        <option value="confirmed">已確認</option>
        <option value="declined">婉拒</option>
      </select>
    </div>
    <div class="form-group"><label>電話</label><input type="text" id="a-phone" placeholder="選填"></div>
    <div class="form-group"><label>備註</label><input type="text" id="a-note" placeholder="選填"></div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-add')">取消</button>
      <button class="btn btn-primary" onclick="saveGuest()">儲存</button>
    </div>
  </div>
</div>

<!-- 編輯 Modal -->
<div class="modal-overlay" id="modal-edit">
  <div class="modal">
    <h3>編輯賓客</h3>
    <input type="hidden" id="e-id">
    <div class="form-group"><label>姓名 *</label><input type="text" id="e-name">
      <div id="e-rsvp-name" style="display:none;font-size:12px;color:#8A7D6A;margin-top:4px"></div></div>
    <div class="form-group"><div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap"><label>桌次</label><span id="e-head-tag" class="badge badge-purple" style="display:none;margin-bottom:6px"></span></div>
      <select id="e-table">
        <option value="">待分配</option>
        <?php foreach ($tableOpts as $t): ?>
        <option value="<?= $t['id'] ?>"><?= htmlspecialchars($t['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group"><label>關係</label>
      <div style="display:flex;gap:8px">
        <select id="e-relation-top" onchange="onRelationTopChange('e')" style="flex:1"></select>
        <select id="e-relation-sub" style="flex:1"></select>
      </div>
    </div>
    <div class="form-group"><label>出席人數</label><input type="number" id="e-count" min="1" max="20" value="1" style="width:100px"></div>
    <div class="form-group"><label>活動類型</label>
      <select id="e-event-type">
        <option value="full">證婚＋晚宴</option>
        <option value="dinner" selected>僅晚宴</option>
      </select>
    </div>
    <div class="form-group"><label>餐點偏好</label>
      <select id="e-meal" onchange="toggleMixedMeal('e', this.value)">
        <option value="normal" selected>葷食</option>
        <option value="vegetarian">素食</option>
        <option value="mixed">葷素皆有</option>
      </select>
    </div>
    <div class="form-group" id="e-meal-mix" style="display:none">
      <label>葷素人數分配</label>
      <div style="display:flex;gap:8px;align-items:center">
        <input type="number" id="e-meat" min="0" max="20" value="0" placeholder="葷" style="width:80px;text-align:center">
        <span style="color:#8A7D6A;font-size:12px">葷／素</span>
        <input type="number" id="e-veg" min="0" max="20" value="0" placeholder="素" style="width:80px;text-align:center">
      </div>
    </div>
    <div class="form-group">
      <label style="display:flex;align-items:center;gap:6px;cursor:pointer"><input type="checkbox" id="e-baby-seat" onchange="toggleBabySeat('e', this.checked)" style="width:auto">需要嬰兒座椅</label>
      <div id="e-baby-seat-wrap" style="display:none;margin-top:8px">
        <input type="number" id="e-baby-seat-count" min="1" max="10" value="1" style="width:100px" placeholder="座椅張數">
      </div>
    </div>
    <div class="form-group">
      <label style="display:flex;align-items:center;gap:6px;cursor:pointer"><input type="checkbox" id="e-mail-invite" onchange="toggleMailInvite('e', this.checked)" style="width:auto">需要寄送紙本喜帖</label>
      <div id="e-mail-wrap" style="display:none;margin-top:8px">
        <input type="text" id="e-mail-recipient" placeholder="收件人姓名" style="margin-bottom:8px">
        <input type="text" id="e-mail-address" placeholder="寄送地址">
      </div>
    </div>
    <div class="form-group"><label>RSVP 狀態</label>
      <select id="e-status">
        <option value="pending">待確認</option>
        <option value="confirmed">已確認</option>
        <option value="declined">婉拒</option>
      </select>
    </div>
    <div class="form-group"><label>電話</label><input type="text" id="e-phone"></div>
    <div class="form-group"><label>備註</label><input type="text" id="e-note"></div>
    <?php if ($canCakeView): ?>
    <div class="guest-cake-readonly" id="e-cake" style="display:none;font-size:13px;color:#5C5246;background:#F7F1E4;border-radius:8px;padding:9px 12px;margin-bottom:12px"></div>
    <style>.guest-cake-readonly a{color:#9C7F52;margin-left:8px}</style>
    <?php endif; ?>
    <!-- N1（2026-10-21）：只有「不在名單中」的賓客才顯示；勾選才移除標籤 -->
    <div id="e-unflag-wrap" style="display:none;background:#FBEAE3;border-radius:8px;padding:10px 12px;margin-top:4px">
      <div style="font-size:12px;color:#B23A22;margin-bottom:6px">這位賓客目前標示為「不在名單中」</div>
      <label style="display:flex;align-items:flex-start;gap:6px;cursor:pointer;font-size:13px"><input type="checkbox" id="e-confirm-in-list" style="width:auto;margin-top:3px">已確認為名單內賓客（儲存後移除「不在名單中」標籤）</label>
      <div style="font-size:12px;color:#74695C;margin-top:6px">此操作只移除標籤，不會與預建賓客合併；需要匹配的請先使用「匹配名單」。</div>
    </div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-edit')">取消</button>
      <button class="btn btn-primary" onclick="updateGuest()">儲存</button>
    </div>
  </div>
</div>

<!-- N2（2026-10-21）匹配名單 Modal：步驟 1 選預建賓客 → 步驟 2 對照 →（兩邊都有備註時）步驟 3 確認備註 -->
<div class="modal-overlay" id="modal-merge">
  <div class="modal" style="width:720px">
    <h3 id="mg-title">匹配名單</h3>
    <div id="mg-step1">
      <div class="mg-step">步驟 1／<span class="mg-total">2</span>　選擇要對應的預建賓客</div>
      <div id="mg-reply-summary" class="mg-box"></div>
      <div class="form-group" style="margin-top:12px"><label>搜尋預建賓客（姓名或電話）</label>
        <input type="text" id="mg-q" oninput="mgSearchDebounced()" placeholder="輸入姓名或電話">
        <div style="font-size:12px;color:#8A7D6A;margin-top:4px">只列出：你預先建立、尚未回覆、尚未報到的賓客</div>
      </div>
      <div id="mg-cands" class="mg-list"></div>
      <div class="modal-footer">
        <button class="btn" onclick="closeModal('modal-merge')">取消</button>
        <button class="btn btn-primary" id="mg-next1" onclick="mgPreview()" disabled>下一步：對照資料</button>
      </div>
    </div>
    <div id="mg-step2" style="display:none">
      <div class="mg-step">步驟 2／<span class="mg-total">2</span>　確認兩筆資料怎麼合併</div>
      <div style="overflow-x:auto"><table class="mg-cmp"><thead><tr><th>欄位</th><th id="mg-h-list">你預建的</th><th id="mg-h-reply">表單回覆</th><th>匹配後</th></tr></thead><tbody id="mg-cmp-body"></tbody></table></div>
      <div id="mg-warning" class="mg-warn" style="display:none"></div>
      <ul class="mg-notes">
        <li>匹配後只剩預建那一筆，表單回覆那筆會刪除；若已有禮金紀錄、修改紀錄或已報到，會一起轉過來。</li>
        <li>匹配完成後「不在名單中」標籤消失；賓客之後再填表會顯示「已填寫過」。</li>
        <li>若開啟此畫面後資料被修改或已報到，確認時會提示「資料已變動，請重新開啟匹配」，不會用舊畫面覆蓋。</li>
      </ul>
      <div class="modal-footer">
        <button class="btn" onclick="mgShow(1)">上一步</button>
        <button class="btn" onclick="closeModal('modal-merge')">取消</button>
        <button class="btn btn-primary" id="mg-next2" onclick="mgNext2()">確認匹配</button>
      </div>
    </div>
    <div id="mg-step3" style="display:none">
      <div class="mg-step">步驟 3／3　兩邊都有備註，請決定合併後的備註內容</div>
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <div class="mg-box" style="flex:1;min-width:200px"><div class="mg-lbl" id="mg-n-list-h">你預建的</div><div id="mg-n-list" style="white-space:pre-wrap"></div></div>
        <div class="mg-box" style="flex:1;min-width:200px"><div class="mg-lbl" id="mg-n-reply-h">表單回覆</div><div id="mg-n-reply" style="white-space:pre-wrap"></div></div>
      </div>
      <div class="form-group" style="margin-top:12px"><label>合併後的備註（可自行修改）</label>
        <textarea id="mg-note" rows="3" maxlength="1000" oninput="mgNoteChanged()" style="width:100%"></textarea>
        <div style="font-size:12px;color:#8A7D6A;margin-top:4px">預設已把兩邊的備註串在一起；可以刪改成你要的寫法。</div>
      </div>
      <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
        <button class="btn" id="mg-note-ok" onclick="mgConfirmNote()">確認備註</button>
        <span id="mg-note-state" style="font-size:12px;color:#B23A22">尚未確認備註：按「確認備註」後，「確認匹配」才能按。</span>
      </div>
      <div class="modal-footer">
        <button class="btn" onclick="mgShow(2)">上一步</button>
        <button class="btn" onclick="closeModal('modal-merge')">取消</button>
        <button class="btn btn-primary" id="mg-do" onclick="mgDoMerge()" disabled>確認匹配</button>
      </div>
    </div>
  </div>
</div>

<!-- N3 L1（2026-10-21）修改紀錄 Modal：只限最高權限 -->
<div class="modal-overlay" id="modal-logs">
  <div class="modal" style="width:560px">
    <h3 id="lg-title">修改紀錄</h3>
    <div id="lg-body"></div>
    <div class="modal-footer"><button class="btn" onclick="closeModal('modal-logs')">關閉</button></div>
  </div>
</div>

<style>
.mg-step { font-size:12px; color:#74695C; margin-bottom:10px; }
.mg-box { background:#FAF6EE; border:0.5px solid #E6DCC8; border-radius:8px; padding:10px 12px; font-size:13px; }
.mg-lbl { font-size:12px; color:#74695C; margin-bottom:4px; }
.mg-list { border:0.5px solid #E6DCC8; border-radius:10px; max-height:300px; overflow-y:auto; }
.mg-cand { display:flex; align-items:center; gap:10px; padding:10px 12px; border-bottom:0.5px solid #E6DCC8; cursor:pointer; }
.mg-cand:last-child { border-bottom:none; }
.mg-cand.sel { background:#FFFBF3; box-shadow: inset 3px 0 0 #9C7F52; }
.mg-cand .mg-sub { font-size:11px; color:#74695C; }
.mg-cmp { width:100%; border-collapse:collapse; font-size:12px; }
.mg-cmp td:first-child, .mg-cmp th:first-child { white-space:nowrap; }
.mg-cmp th, .mg-cmp td { border-bottom:0.5px solid #E6DCC8; padding:7px 8px; text-align:left; vertical-align:top; }
.mg-cmp th { background:#FAF6EE; font-weight:500; color:#5E544A; }
.mg-cmp td:last-child { background:#FFFBF3; font-weight:500; }
.mg-rule { display:block; font-weight:400; font-size:11px; color:#8A7D6A; }
.mg-warn { margin-top:10px; padding:8px 12px; border-radius:8px; background:#FAEEDA; color:#854F0B; font-size:12px; }
.mg-notes { margin:10px 0 0 18px; font-size:12px; color:#74695C; line-height:1.7; }
.mg-cmp td:nth-child(n+2)::before { display:none; }
@media (max-width: 600px) {
  .mg-cmp thead { display:none; }
  .mg-cmp, .mg-cmp tbody, .mg-cmp tr, .mg-cmp td { display:block; width:100%; }
  .mg-cmp tr { border-bottom:0.5px solid #E6DCC8; padding:6px 0; }
  .mg-cmp td { border-bottom:none; padding:2px 8px; }
  .mg-cmp td:first-child { font-weight:500; color:#3D362E; padding-top:6px; }
  .mg-cmp td:nth-child(n+2)::before { display:inline; content: attr(data-k) '：'; color:#74695C; font-weight:400; }
  .mg-cmp td:last-child { border-radius:6px; }
}
.lg-item { border-bottom:0.5px solid #E6DCC8; padding:10px 0; font-size:13px; }
.lg-item:last-child { border-bottom:none; }
.lg-head { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
.lg-time { color:#74695C; font-size:12px; }
.lg-ch { font-size:12px; color:#5E544A; margin-top:4px; line-height:1.7; }
/* G39：婉拒不出席 */
.guest-absent-badge { background:#fff; border:1px dashed #C9B89A; color:#8A7D6A; }
</style>

<script>
const CSRF = <?= json_encode(csrfToken()) ?>;
const CAN_EDIT = <?= json_encode(hasEditPermission()) ?>;
const IS_ADMIN = <?= json_encode(isAdmin()) ?>;
const CAN_CAKE_EDIT = <?= json_encode($canCakeEdit) ?>, CAN_CAKE_VIEW = <?= json_encode($canCakeView) ?>;   // G22   // N3：修改紀錄只限最高權限顯示（API 也會檢查）
const statusLabel = {confirmed:'已確認', pending:'待確認', declined:'婉拒'};
const statusBadge = {confirmed:'badge-green', pending:'badge-amber', declined:'badge-red'};
const TABLE_LIST = <?= json_encode($tableOpts) ?>; // 篩選「桌次」選單用

// 關係分類（跟誰有關／關係類別，與匯入頁共用同一份 whos 資料表）
var whosTree = [];
fetch('/wedding/api/guests_import.php?whos_tree=1')
  .then(r => r.json())
  .then(d => { if (d.ok) { whosTree = d.data; setRelationSelects('a', null); setRelationSelects('e', null); if (typeof renderGuestFilters === 'function') renderGuestFilters(); } });

// G7 filter choices are rendered by guests-ui.js after this script loads.
let headcountList = null;

function renderRelationTopOptions(prefix, selectedId) {
  var sel = document.getElementById(prefix + '-relation-top');
  sel.innerHTML = '<option value="">請選擇</option>' + whosTree.map(function(t) {
    return '<option value="' + t.id + '"' + (String(t.id) === String(selectedId) ? ' selected' : '') + '>' + esc(t.label) + '</option>';
  }).join('');
}

function renderRelationSubOptions(prefix, topId, selectedId) {
  var top = whosTree.find(function(t) { return String(t.id) === String(topId); });
  var children = top ? top.children : [];
  var sel = document.getElementById(prefix + '-relation-sub');
  sel.innerHTML = '<option value="">請選擇</option>' + children.map(function(c) {
    return '<option value="' + c.id + '"' + (String(c.id) === String(selectedId) ? ' selected' : '') + '>' + esc(c.label) + '</option>';
  }).join('');
}

function onRelationTopChange(prefix) {
  var topId = document.getElementById(prefix + '-relation-top').value;
  renderRelationSubOptions(prefix, topId, null);
}

// relationTypeId：既有賓客的 whos 分類 leaf id（null／空值代表尚未分類，兩個選單都顯示「請選擇」）
function setRelationSelects(prefix, relationTypeId) {
  var topId = null, subId = null;
  if (relationTypeId) {
    for (var i = 0; i < whosTree.length; i++) {
      var child = (whosTree[i].children || []).find(function(c) { return String(c.id) === String(relationTypeId); });
      if (child) { topId = whosTree[i].id; subId = child.id; break; }
    }
  }
  renderRelationTopOptions(prefix, topId);
  renderRelationSubOptions(prefix, topId, subId);
}

async function api(url, body) {
  const res = await fetch(url, {
    method: 'POST',
    headers: {'Content-Type':'application/json','X-CSRF-Token': CSRF},
    body: JSON.stringify({csrf: CSRF, ...body})
  });
  return res.json();
}

let selectMode = false;
let selectedIds = new Set();
let lastGuestIds = [];
let guestNameById = {};

function toggleSelectMode() {
  selectMode = !selectMode;
  selectedIds.clear();
  document.getElementById('select-toggle-btn').classList.toggle('active', selectMode);
  loadGuests();
}

function exitSelectMode() {
  selectMode = false;
  selectedIds.clear();
  document.getElementById('select-toggle-btn').classList.remove('active');
  loadGuests();
}

function toggleRowSelect(id, cb) {
  if (cb.checked) selectedIds.add(id); else selectedIds.delete(id);
  cb.closest('tr').classList.toggle('row-selected', cb.checked);
  updateBulkBar();
}

function toggleSelectAll() {
  const allSelected = lastGuestIds.length > 0 && lastGuestIds.every(id => selectedIds.has(id));
  if (allSelected) selectedIds.clear();
  else lastGuestIds.forEach(id => selectedIds.add(id));
  loadGuests();
}

function updateBulkBar() {
  const bar = document.getElementById('bulk-bar');
  document.getElementById('bulk-count').textContent = selectedIds.size;
  bar.style.display = selectedIds.size > 0 ? 'flex' : 'none';
  document.getElementById('guest-select-all').hidden = !selectMode;
}

async function bulkDeleteGuests() {
  if (!selectedIds.size) return;
  if (!confirm(`確定要刪除這 ${selectedIds.size} 筆賓客資料嗎？此操作無法復原。`)) return;
  const r = await api('/wedding/api/guests.php', { action: 'bulk_delete', ids: Array.from(selectedIds) });
  if (r.ok) { exitSelectMode(); loadStats(); }
  else alert(r.error);
}

async function loadStats() {
  const res = await fetch('/wedding/api/guests.php?stats=1');
  const data = await res.json();
  if (!data.ok) return;
  document.getElementById('stat-total').textContent = data.data.total;
  document.getElementById('stat-confirmed').textContent = data.data.confirmed;
  document.getElementById('stat-pending').textContent = data.data.pending;
  document.getElementById('stat-headcount').textContent = data.data.headcount;
}

// 桌次欄位顯示：如果這筆賓客有部分或全部人數被指定去主桌（head_table_count > 0），
// 要一併反映出來，不然賓客管理頁會看起來像完全沒有被安排座位（跟座位安排頁的「另N人在主桌」標籤用語一致）
function tableDisplay(g) {
  const headCount = parseInt(g.head_table_count) || 0;
  const base = g.table_name || '待分配';
  if (headCount <= 0) return esc(base);
  const seatable = (parseInt(g.headcount) || 0) - headCount;
  if (seatable <= 0) return '<span class="badge badge-purple"><i class="ti ti-crown"></i> 主桌</span>';
  return `<span class="guest-seat-base">${esc(base)}</span><span class="badge badge-purple guest-seat-extra"><i class="ti ti-crown"></i> 另${headCount}人在主桌</span>`;
}

let guestListRequest = 0;
async function loadGuests() {
  const q    = document.getElementById('q').value;
  const requestId = ++guestListRequest;
  const params = new URLSearchParams({q, filter_status:guestFilters.status, filter_table:guestFilters.table, filter_top:guestFilters.side, filter_relation:guestFilters.relation, filter_headcount:guestFilters.headcount});
  const res = await fetch(`/wedding/api/guests.php?${params.toString()}`);
  const data = await res.json();
  if (!data.ok || requestId !== guestListRequest) return;
  document.getElementById('guest-result-count').textContent = '共 ' + data.data.length + ' 筆';
  const tbody = document.getElementById('guest-tbody');
  const colspan = selectMode ? 9 : 8;
  const theadRow = document.getElementById('guest-thead-row');
  const existingChk = theadRow.querySelector('.bulk-chk-th');
  if (selectMode && !existingChk) {
    const th = document.createElement('th');
    th.className = 'bulk-chk-th';
    th.style.width = '34px';
    th.setAttribute('aria-label', '選取');
    theadRow.insertBefore(th, theadRow.firstChild);
  } else if (!selectMode && existingChk) {
    existingChk.remove();
  }
  lastGuestIds = data.data.map(g => g.id);
  guestNameById = {}; data.data.forEach(g => { guestNameById[g.id] = g.name; });
  if (!data.data.length) {
    tbody.innerHTML = `<tr><td colspan="${colspan}" style="text-align:center;color:#8A7D6A;padding:24px">沒有符合的賓客</td></tr>`;
    updateBulkBar();
    return;
  }
  tbody.innerHTML = data.data.map(g => {
    const mealLabel = g.meal_pref === 'mixed' ? ('葷 ' + (g.meat_count||0) + ' 人／素 ' + (g.veg_count||0) + ' 人')
      : (g.meal_pref === 'vegetarian' ? '素食' : '葷食');
    const mailVal = g.mail_invite == 1
      ? ('需要寄送' + (g.mail_recipient ? '　收件人：' + esc(g.mail_recipient) : '') + (g.mail_address ? '　地址：' + esc(g.mail_address) : ''))
      : '不需要';
    // G39（2026-12-07）：婉拒且未報到者顯示「不出席」，不列為未到；婉拒後仍報到者照常顯示已報到
    const checkinVal = g.checked_in == 1
      ? '<span class="badge badge-green">已報到' + (g.checked_in_at ? '　' + fmtDT(g.checked_in_at) : '') + '</span>'
      : (g.rsvp_status === 'declined' ? '<span class="badge guest-absent-badge">不出席（已婉拒）</span>' : '<span class="badge badge-gray">未到</span>');
    const pairs = {
      '電話': esc(g.phone || '—'),
      '桌次': tableDisplay(g),
      '關係': esc(g.relation || '—') + (g.not_in_list==1 ? '　<span class="badge badge-red">不在名單中</span>' : ''),
      '活動類型': g.event_type === 'full' ? '<span class="badge badge-purple">證婚＋晚宴</span>' : '<span class="badge badge-gray">僅晚宴</span>',
      '出席人數': (g.headcount || 1) + ' 人',
      '餐點偏好': mealLabel,
      '嬰兒座椅': g.baby_seat == 1 ? ((g.baby_seat_count||1) + ' 張') : '不需要',
      '紙本喜帖': mailVal,
      'RSVP 狀態': '<span class="badge ' + statusBadge[g.rsvp_status] + '">' + statusLabel[g.rsvp_status] + '</span>',
      '現場報到': checkinVal,
      '備註': esc(g.note || '—'),
      '建立時間': g.created_at ? fmtDT(g.created_at) : '—',
      '回覆時間': g.rsvp_replied_at ? fmtDT(g.rsvp_replied_at) : '尚未回覆',
    };
    if (g.rsvp_name) pairs['表單填寫姓名'] = esc(g.rsvp_name);
    if (IS_ADMIN) pairs['修改紀錄'] = `<button class="btn btn-sm" onclick="openLogs(${parseInt(g.id)})">查看修改紀錄</button>`;
    const selected = selectedIds.has(g.id);
    return `<tr${selected ? ' class="row-selected"' : ''}>
    ${selectMode ? `<td style="text-align:center"><input type="checkbox" class="bulk-chk" ${selected ? 'checked' : ''} onchange="toggleRowSelect(${g.id}, this)"></td>` : ''}
    <td style="text-align:center"><strong style="font-weight:500">${esc(g.name)}</strong>${g.not_in_list==1 ? ' <span class="badge badge-red guest-name-flag">不在名單中</span>' : ''}${g.rsvp_name ? `<div style="font-size:11px;color:#8A7D6A">表單填：${esc(g.rsvp_name)}</div>` : ''}</td>
    <td class="col-secondary" style="text-align:center">${tableDisplay(g)}</td>
    <td class="col-secondary guest-relation" style="text-align:center;color:#8A7D6A">${esc(g.relation || '—')}</td>
    <td class="guest-count-col" style="text-align:center"><span class="guest-count-base">${g.headcount || 1} 人</span>${babyCountSuspect(g) ? ` <button type="button" class="badge badge-red guest-count-warning" aria-label="人數待確認" onclick="event.stopPropagation(); alert(babySuspectMsg(${parseInt(g.baby_seat_count) || 1}, ${parseInt(g.headcount) || 1}))">待確認</button>` : ''}</td>
    <td class="guest-rsvp-col" style="text-align:center"><span class="badge ${statusBadge[g.rsvp_status]}">${statusLabel[g.rsvp_status]}</span></td>
    <td class="col-secondary" style="text-align:center">${g.checked_in=='1' ? '<span class="badge badge-green">已報到</span>' : (g.rsvp_status==='declined' ? '<span class="badge guest-absent-badge">不出席</span>' : '<span class="badge badge-gray">未到</span>')}</td>
    <td class="col-secondary guest-note" style="color:#8A7D6A;font-size:12px">${esc(g.note || '—')}</td>
    <td style="text-align:center;vertical-align:middle"><div class="guest-actions ${!CAN_EDIT?'guest-actions-readonly':''}">
      ${CAN_EDIT && g.not_in_list==1 && g.rsvp_replied_at ? `<button class="btn btn-sm guest-action-match" data-guest="${escAttr(JSON.stringify(g))}" onclick="openMerge(JSON.parse(this.dataset.guest))">匹配名單</button>` : ''}
      <button class="btn btn-sm guest-action-detail" data-detail="${escAttr(JSON.stringify(pairs))}" data-title="${escAttr(g.name)}" onclick="showDetailModal(this)">詳細</button>
      ${CAN_EDIT ? `<button class="btn btn-sm guest-action-edit" data-guest="${escAttr(JSON.stringify(g))}" onclick="openEdit(JSON.parse(this.dataset.guest))">編輯</button><button class="btn btn-sm btn-danger guest-action-delete" onclick="delGuest(${g.id})">刪除</button>` : ''}
    </div><div class="guest-mobile-actions"><button class="btn btn-sm" data-detail="${escAttr(JSON.stringify(pairs))}" data-title="${escAttr(g.name)}" onclick="showDetailModal(this)">詳細</button>${CAN_EDIT ? `<button class="btn btn-sm" data-guest="${escAttr(JSON.stringify(g))}" aria-label="${escAttr(g.name)}的更多操作" onclick="openGuestMore(this)">⋯</button>` : ''}</div></td>
  </tr>`;
  }).join('');
  updateBulkBar();
}

// G5 防呆：勾了嬰兒座椅，但張數 ≥ 回覆人數（寶寶需要大人陪同，人數一定填錯）；只提醒，不擋任何操作
function babyCountSuspect(g) {
  if (g.baby_seat != '1') return false;
  return (parseInt(g.baby_seat_count) || 1) >= (parseInt(g.headcount) || 0);
}
function babySuspectMsg(seats, count) {
  return '這筆勾了嬰兒座椅 ' + seats + ' 張，但人數只有 ' + count + ' 人；寶寶需要大人陪同，請聯絡賓客確認後，在「編輯」修改人數或嬰兒座椅張數。';
}
function esc(s) {
  return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}
function fmtDT(s) {
  var d = new Date(String(s).replace(' ', 'T'));
  if (isNaN(d.getTime())) return esc(s);
  var p = function(n){ return String(n).padStart(2,'0'); };
  return (d.getMonth()+1) + '/' + d.getDate() + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
}

function toggleMixedMeal(prefix, val) {
  document.getElementById(prefix + '-meal-mix').style.display = val === 'mixed' ? 'block' : 'none';
}
function toggleBabySeat(prefix, checked) {
  document.getElementById(prefix + '-baby-seat-wrap').style.display = checked ? 'block' : 'none';
}
function toggleMailInvite(prefix, checked) {
  document.getElementById(prefix + '-mail-wrap').style.display = checked ? 'block' : 'none';
}

function collectQuestionnaire(prefix) {
  const count = parseInt(document.getElementById(prefix + '-count').value) || 1;
  const meal  = document.getElementById(prefix + '-meal').value;
  const meatCount = meal === 'mixed' ? (parseInt(document.getElementById(prefix + '-meat').value) || 0) : 0;
  const vegCount  = meal === 'mixed' ? (parseInt(document.getElementById(prefix + '-veg').value)  || 0) : 0;
  if (meal === 'mixed' && (meatCount + vegCount) !== count) {
    alert('葷食和素食人數合計須等於出席人數（' + count + ' 人）');
    return null;
  }
  const babySeat = document.getElementById(prefix + '-baby-seat').checked ? 1 : 0;
  const babySeatCount = babySeat ? (parseInt(document.getElementById(prefix + '-baby-seat-count').value) || 1) : 0;
  const mailInvite = document.getElementById(prefix + '-mail-invite').checked ? 1 : 0;
  const mailRecipient = document.getElementById(prefix + '-mail-recipient').value.trim();
  const mailAddress   = document.getElementById(prefix + '-mail-address').value.trim();
  if (mailInvite && (!mailRecipient || !mailAddress)) {
    alert('請填寫紙本喜帖的收件人與寄送地址');
    return null;
  }
  return {
    headcount: count,
    event_type: document.getElementById(prefix + '-event-type').value,
    meal_pref: meal,
    meat_count: meatCount,
    veg_count: vegCount,
    baby_seat: babySeat,
    baby_seat_count: babySeatCount,
    mail_invite: mailInvite,
    mail_recipient: mailInvite ? mailRecipient : '',
    mail_address: mailInvite ? mailAddress : '',
  };
}

function fillQuestionnaire(prefix, g) {
  document.getElementById(prefix + '-count').value = g.headcount || 1;
  document.getElementById(prefix + '-event-type').value = g.event_type || 'dinner';
  document.getElementById(prefix + '-meal').value = g.meal_pref || 'normal';
  document.getElementById(prefix + '-meat').value = g.meat_count || 0;
  document.getElementById(prefix + '-veg').value = g.veg_count || 0;
  toggleMixedMeal(prefix, g.meal_pref || 'normal');
  document.getElementById(prefix + '-baby-seat').checked = g.baby_seat == '1';
  document.getElementById(prefix + '-baby-seat-count').value = g.baby_seat_count || 1;
  toggleBabySeat(prefix, g.baby_seat == '1');
  document.getElementById(prefix + '-mail-invite').checked = g.mail_invite == '1';
  document.getElementById(prefix + '-mail-recipient').value = g.mail_recipient || '';
  document.getElementById(prefix + '-mail-address').value = g.mail_address || '';
  toggleMailInvite(prefix, g.mail_invite == '1');
}

function resetQuestionnaire(prefix) {
  fillQuestionnaire(prefix, {});
  setRelationSelects(prefix, null);
}

// 每次打開「新增賓客」視窗前，先把整張表單（包含姓名、桌次、RSVP 狀態、電話、備註）都重設成空白／預設值，
// 不管上次是存檔離開還是按取消離開，這次打開都一定是乾淨的，不會殘留上一筆賓客的資料
function openAddGuestModal() {
  document.getElementById('a-name').value = '';
  document.getElementById('a-table').value = '';
  document.getElementById('a-status').value = 'pending';
  document.getElementById('a-phone').value = '';
  document.getElementById('a-note').value = '';
  resetQuestionnaire('a');
  cakeAddReset();
  openModal('modal-add');
}

// G22：新增賓客的喜餅盒數。依「關係預設盒數」帶入（關係類別＞跟誰有關＞未分類＞系統預設 1 盒），手動改過就不再自動覆蓋
let cakeRules = null, cakeManual = false;
async function loadCakeRules() {
  if (!CAN_CAKE_EDIT) return;
  try { const r = await fetch('/wedding/api/cakes.php?rules=1', {cache:'no-store'}); const d = await r.json(); if (d.ok) cakeRules = d.data.effective; } catch (e) { cakeRules = null; }
  cakeAddHint();
}
function cakeAddRule() {
  const sub = document.getElementById('a-relation-sub').value;
  const key = sub || '0';
  return (cakeRules && cakeRules[key]) || {boxes: 1, from: '系統預設'};
}
function cakeAddHint() {
  const input = document.getElementById('a-cake'); if (!input) return;
  const rule = cakeAddRule(), hint = document.getElementById('a-cake-hint');
  const sub = document.getElementById('a-relation-sub').value, top = document.getElementById('a-relation-top').value;
  if (!cakeManual) input.value = rule.boxes;
  const note = (!sub && top) ? '（尚未選關係類別，會存成未分類）' : '';
  hint.innerHTML = cakeManual
    ? '<span class="guest-cake-tag is-manual">已手動修改</span> 依規則為 ' + rule.boxes + ' 盒（' + esc(rule.from) + '）。<a href="#" onclick="cakeManual=false;cakeAddHint();return false">改回規則值</a>'
    : '<span class="guest-cake-tag">依規則帶入</span> ' + esc(rule.from) + '：' + rule.boxes + ' 盒' + note + '；0＝不發放';
}
function cakeAddReset() { cakeManual = false; if (CAN_CAKE_EDIT) { if (cakeRules) cakeAddHint(); else loadCakeRules(); } }
if (CAN_CAKE_EDIT) {
  document.getElementById('a-relation-top').addEventListener('change', cakeAddHint);
  document.getElementById('a-relation-sub').addEventListener('change', cakeAddHint);
  document.getElementById('a-cake').addEventListener('input', () => { cakeManual = true; cakeAddHint(); });
}
async function showEditCake(id) {
  const box = document.getElementById('e-cake'); if (!box) return;
  box.style.display = 'none'; box.innerHTML = '';
  try {
    const r = await fetch('/wedding/api/cakes.php?detail=' + encodeURIComponent(id), {cache:'no-store'}); const d = await r.json();
    if (!d.ok || String(document.getElementById('e-id').value) !== String(id)) return;
    const g = d.data.guest, q = (n, rec) => n === null ? (rec ? '未登記' : '未設定') : n + ' 盒';
    box.innerHTML = '喜餅：設定發放 <b>' + q(g.planned_boxes) + '</b> · 實際領取 ' + q(g.received_boxes, true) + '<a href="/wedding/pages/cakes.php">到喜餅管理修改</a>';
    box.style.display = '';
  } catch (e) { /* 喜餅資訊只供參考，讀不到不影響編輯賓客 */ }
}

async function saveGuest() {
  const name = document.getElementById('a-name').value.trim();
  if (!name) { alert('請輸入姓名'); return; }
  const q = collectQuestionnaire('a');
  if (!q) return;
  if (CAN_CAKE_EDIT && !/^(0|[1-9][0-9]*)$/.test(document.getElementById('a-cake').value.trim())) { alert('喜餅盒數請輸入 0 以上的整數'); return; }
  const r = await api('/wedding/api/guests.php', {
    action:'create', name,
    table_id: document.getElementById('a-table').value || null,
    relation_type_id: document.getElementById('a-relation-sub').value || null,
    rsvp_status: document.getElementById('a-status').value,
    phone: document.getElementById('a-phone').value,
    note: document.getElementById('a-note').value,
    ...q,
    ...(CAN_CAKE_EDIT ? { cake_boxes: document.getElementById('a-cake').value.trim() } : {}),
  });
  if (r.ok) { closeModal('modal-add'); resetQuestionnaire('a'); loadGuests(); loadStats(); }
  else alert(r.error);
}

function openEdit(g) {
  document.getElementById('e-id').value = g.id;
  document.getElementById('e-name').value = g.name;
  // G16：記下原本桌次與主桌人數，桌次顯示依目前輸入人數判斷（每次開啟都重設，不殘留上一位）
  editSeat = { tableId: g.table_id ? String(g.table_id) : '', head: parseInt(g.head_table_count) || 0 };
  document.getElementById('e-table').value = editSeat.tableId;
  setRelationSelects('e', g.relation_type_id || null);
  document.getElementById('e-status').value = g.rsvp_status;
  document.getElementById('e-phone').value = g.phone || '';
  document.getElementById('e-note').value = g.note || '';
  fillQuestionnaire('e', g);
  const rn = document.getElementById('e-rsvp-name');
  rn.style.display = g.rsvp_name ? 'block' : 'none';
  rn.textContent = g.rsvp_name ? ('表單填：' + g.rsvp_name) : '';
  document.getElementById('e-unflag-wrap').style.display = g.not_in_list == 1 ? 'block' : 'none';
  document.getElementById('e-confirm-in-list').checked = false;
  refreshEditSeat();
  if (CAN_CAKE_VIEW) showEditCake(g.id);
  openModal('modal-edit');
}

// G16（2026-11-03）：主桌指定（head_table_count）在座位安排頁調整；編輯視窗只反映，不改主桌人數。
// 全員主桌：桌次顯示「主桌」並鎖定（臨時選項只供顯示，儲存時送回原本桌次）；部分主桌：可選其餘人數的桌次並顯示「另 N 人在主桌」。
let editSeat = { tableId: '', head: 0 };
function refreshEditSeat() {
  const sel = document.getElementById('e-table'), tag = document.getElementById('e-head-tag');
  const tmp = sel.querySelector('option[data-head-display]');
  const count = parseInt(document.getElementById('e-count').value) || 1;
  const head = editSeat.head, allHead = head > 0 && count - head <= 0;
  if (allHead) {
    if (!tmp) { const o = document.createElement('option'); o.value = '__head__'; o.textContent = '主桌'; o.dataset.headDisplay = '1'; sel.prepend(o); }
    sel.value = '__head__'; sel.disabled = true;
  } else {
    const wasLocked = sel.disabled || !!tmp;
    if (tmp) tmp.remove();
    sel.disabled = false;
    if (wasLocked) sel.value = editSeat.tableId;
  }
  const extra = head > 0 && !allHead;
  tag.style.display = extra ? '' : 'none';
  tag.innerHTML = extra ? '<i class="ti ti-crown"></i> 另' + head + '人在主桌' : '';
}
document.getElementById('e-count').addEventListener('input', refreshEditSeat);

async function updateGuest() {
  const name = document.getElementById('e-name').value.trim();
  if (!name) { alert('請輸入姓名'); return; }
  const q = collectQuestionnaire('e');
  if (!q) return;
  // G16 防呆（使用者 2026-11-03 同意）：出席人數不能少於已指定主桌的人數
  if (editSeat.head > 0 && q.headcount < editSeat.head) {
    alert('出席人數不能少於已指定主桌的 ' + editSeat.head + ' 人，請先到座位安排調整主桌人數');
    return;
  }
  const sel = document.getElementById('e-table');
  const tableVal = sel.disabled ? editSeat.tableId : sel.value;   // 鎖定（全員主桌）時送回原本桌次
  const r = await api('/wedding/api/guests.php', {
    action:'update',
    id: document.getElementById('e-id').value,
    name,
    table_id: tableVal || null,
    relation_type_id: document.getElementById('e-relation-sub').value || null,
    rsvp_status: document.getElementById('e-status').value,
    phone: document.getElementById('e-phone').value,
    note: document.getElementById('e-note').value,
    confirm_in_list: document.getElementById('e-confirm-in-list').checked ? 1 : 0,
    ...q,
  });
  if (r.ok) { closeModal('modal-edit'); loadGuests(); loadStats(); }
  else alert(r.error);
}


// ===== N2 匹配名單（2026-10-21）=====
const mealText = g => g.meal_pref === 'mixed' ? ('葷 ' + (g.meat_count||0) + ' 素 ' + (g.veg_count||0)) : (g.meal_pref === 'vegetarian' ? '素食' : '葷食');
const eventText = g => g.event_type === 'full' ? '證婚＋晚宴' : '僅晚宴';
let mg = { reply: null, listId: 0, preview: null, noteOk: false };
let mgTimer = null;

function mgShow(n) {
  [1,2,3].forEach(i => document.getElementById('mg-step' + i).style.display = i === n ? 'block' : 'none');
}
function openMerge(g) {
  mg = { reply: g, listId: 0, preview: null, noteOk: false };
  document.getElementById('mg-title').textContent = '匹配名單：' + g.name;
  document.querySelectorAll('.mg-total').forEach(e => e.textContent = '2');
  document.getElementById('mg-reply-summary').innerHTML = '這筆表單回覆：<strong style="font-weight:500">' + esc(g.name) + '</strong>　'
    + esc(g.phone || '電話未填') + '　' + (parseInt(g.headcount) || 1) + ' 人　'
    + '<span class="badge ' + statusBadge[g.rsvp_status] + '">' + statusLabel[g.rsvp_status] + '</span>';
  document.getElementById('mg-q').value = (g.name || '').slice(0, 1);   // 預設用姓氏搜尋（改名者全名不會相同）
  document.getElementById('mg-next1').disabled = true;
  mgShow(1);
  openModal('modal-merge');
  mgSearch();
}
function mgSearchDebounced() { clearTimeout(mgTimer); mgTimer = setTimeout(mgSearch, 250); }
async function mgSearch() {
  const q = document.getElementById('mg-q').value.trim();
  const box = document.getElementById('mg-cands');
  const res = await fetch('/wedding/api/guests.php?merge_candidates=1&q=' + encodeURIComponent(q));
  const d = await res.json();
  if (!d.ok) { box.innerHTML = '<div style="padding:16px;color:#B23A22">' + esc(d.error || '讀取失敗') + '</div>'; return; }
  if (!d.data.length) { box.innerHTML = '<div style="padding:16px;color:#8A7D6A;text-align:center">沒有符合的預建賓客（可改用姓名的一部分或電話搜尋）</div>'; return; }
  box.innerHTML = d.data.map(c => `<div class="mg-cand${mg.listId === parseInt(c.id) ? ' sel' : ''}" data-id="${parseInt(c.id)}" onclick="mgPick(${parseInt(c.id)})">
      <div style="flex:1;display:flex;flex-direction:column;gap:2px"><span style="font-weight:500">${esc(c.name)}${c.rsvp_name ? '　<span class="mg-sub">表單填：' + esc(c.rsvp_name) + '</span>' : ''}</span>
      <span class="mg-sub">${esc(c.relation || '未分類')}　${esc(c.table_name || '待分配')}　${esc(c.phone || '電話未填')}　${parseInt(c.headcount) || 1} 人</span></div>
      <span class="badge badge-amber">待確認</span></div>`).join('');
}
function mgPick(id) {
  mg.listId = id;
  document.querySelectorAll('#mg-cands .mg-cand').forEach(e => e.classList.toggle('sel', parseInt(e.dataset.id) === id));
  document.getElementById('mg-next1').disabled = false;
}
function mgCell(v) { return (v === null || v === undefined || v === '') ? '—' : esc(v); }
async function mgPreview() {
  if (!mg.listId) return;
  const res = await fetch('/wedding/api/guests.php?merge_preview=1&reply_id=' + parseInt(mg.reply.id) + '&list_id=' + mg.listId);
  const d = await res.json();
  if (!d.ok) { alert(d.error || '讀取失敗'); return; }
  const p = d.data; mg.preview = p; mg.noteOk = false;
  const L = p.list, R = p.reply, N = p.result;
  document.getElementById('mg-title').textContent = '匹配名單：' + R.name + ' → ' + L.name;
  document.getElementById('mg-h-list').textContent = '你預建的（' + L.name + '）';
  document.getElementById('mg-h-reply').textContent = '表單回覆（' + R.name + '）';
  const total = p.need_note ? '3' : '2';
  document.querySelectorAll('.mg-total').forEach(e => e.textContent = total);
  const useR = '<span class="mg-rule">（用回覆的）</span>';
  const yn = v => v == 1 ? '需要' : '不需要';
  const baby = g => g.baby_seat == 1 ? ((g.baby_seat_count || 1) + ' 張') : '不需要';
  const mail = g => g.mail_invite == 1 ? '需要寄送' : '不需要';
  const noteRule = {admin: '兩邊都有 → 下一步請你決定', reply: '（用回覆的）', list: '（保留你的）', empty: ''}[p.rules.note];
  const rows = [
    ['姓名', mgCell(L.name), mgCell(R.name), mgCell(L.name) + (N.rsvp_name ? '<span class="mg-rule">表單填：' + esc(N.rsvp_name) + '</span>' : '')],
    ['關係', mgCell(L.relation), mgCell(R.relation), mgCell(N.relation) + '<span class="mg-rule">（' + (p.rules.relation === 'reply' ? '你沒填，採用回覆那筆的分類' : '保留你的；你沒填時才用回覆那筆的分類') + '）</span>'],
    ['桌次', mgCell(L.table_name || '待分配'), '—', mgCell(L.table_name || '待分配') + '<span class="mg-rule">（保留預建名單桌次）</span>'],
    ['電話', mgCell(L.phone), mgCell(R.phone), mgCell(N.phone) + useR],
    ['出席／人數', statusLabel[L.rsvp_status] + '／' + (L.headcount||1) + ' 人', statusLabel[R.rsvp_status] + '／' + (R.headcount||1) + ' 人', statusLabel[N.rsvp_status] + '／' + (N.headcount||1) + ' 人' + useR],
    ['活動／餐點', eventText(L) + '／' + mealText(L), eventText(R) + '／' + mealText(R), eventText(N) + '／' + mealText(N) + useR],
    ['嬰兒椅／喜帖', baby(L) + '／' + mail(L), baby(R) + '／' + mail(R), baby(N) + '／' + mail(N) + useR],
    ['報到 QR', '舊碼（作廢）', '賓客手上的碼', '賓客手上的碼' + useR],
    ['報到狀態', L.checked_in == 1 ? '已報到' : '未到', R.checked_in == 1 ? '已報到' : '未到', (N.checked_in == 1 ? '已報到' : '未到') + useR],
    ['回覆時間', '尚未回覆', R.rsvp_replied_at ? fmtDT(R.rsvp_replied_at) : fmtDT(R.created_at), N.rsvp_replied_at ? fmtDT(N.rsvp_replied_at) + useR : '—'],
    ['備註', mgCell(L.note), mgCell(R.note), p.rules.note === 'admin' ? '<span style="color:#854F0B">' + noteRule + '</span>' : mgCell(N.note) + (noteRule ? '<span class="mg-rule">' + noteRule + '</span>' : '')],
  ];
  document.getElementById('mg-cmp-body').innerHTML = rows.map(r => '<tr><td>' + r[0] + '</td><td data-k="你預建的">' + r[1] + '</td><td data-k="表單回覆">' + r[2] + '</td><td data-k="匹配後">' + r[3] + '</td></tr>').join('');
  const w = document.getElementById('mg-warning');
  w.style.display = p.warning ? 'block' : 'none';
  w.textContent = p.warning ? ('提醒：' + p.warning) : '';
  document.getElementById('mg-next2').textContent = p.need_note ? '下一步：確認備註' : '確認匹配';
  if (p.need_note) {
    document.getElementById('mg-n-list-h').textContent = '你預建的（' + L.name + '）';
    document.getElementById('mg-n-reply-h').textContent = '表單回覆（' + R.name + '）';
    document.getElementById('mg-n-list').textContent = L.note;
    document.getElementById('mg-n-reply').textContent = R.note;
    document.getElementById('mg-note').value = String(L.note).trim() + '／' + String(R.note).trim();
    mgNoteChanged();
  }
  mgShow(2);
}
function mgNext2() {
  if (mg.preview && mg.preview.need_note) { mgShow(3); return; }
  mgDoMerge();
}
function mgNoteChanged() {
  mg.noteOk = false;
  document.getElementById('mg-do').disabled = true;
  const st = document.getElementById('mg-note-state');
  st.style.color = '#B23A22';
  st.textContent = '尚未確認備註：按「確認備註」後，「確認匹配」才能按。';
}
function mgConfirmNote() {
  mg.noteOk = true;
  document.getElementById('mg-do').disabled = false;
  const st = document.getElementById('mg-note-state');
  st.style.color = '#3B6D11';
  st.textContent = '已確認備註；若再修改需要重新確認。';
}
async function mgDoMerge() {
  const p = mg.preview;
  if (!p) return;
  if (p.need_note && !mg.noteOk) { alert('請先確認備註'); return; }
  if (!confirm('確定把「' + p.reply.name + '」的回覆匹配到「' + p.list.name + '」？\n匹配後回覆那筆會併入預建名單，無法自動復原。')) return;
  const body = { action: 'merge', reply_id: p.reply.id, list_id: p.list.id, version: p.version };
  if (p.need_note) body.note_final = document.getElementById('mg-note').value;
  const r = await api('/wedding/api/guests.php', body);
  if (r.ok) { closeModal('modal-merge'); loadGuests(); loadStats(); alert('匹配完成'); }
  else alert(r.error || '匹配失敗');
}

// ===== N3 L1 修改紀錄（只限最高權限）=====
const LOG_ACTION = {reply: '表單回覆', status: '改狀態', merge: '匹配名單', unflag: '移除「不在名單中」標籤'};
const LOG_FIELD = {rsvp_status: 'RSVP 狀態', not_in_list: '不在名單中', name: '姓名', rsvp_name: '表單填寫姓名', phone: '電話',
  headcount: '出席人數', event_type: '活動類型', meal_pref: '餐點', meat_count: '葷食人數', veg_count: '素食人數',
  baby_seat: '嬰兒座椅', baby_seat_count: '嬰兒座椅張數', mail_invite: '紙本喜帖', mail_recipient: '喜帖收件人',
  mail_address: '喜帖地址', note: '備註'};
function logVal(f, v) {
  if (v === null || v === undefined || v === '') return '（空白）';
  if (f === 'rsvp_status') return statusLabel[v] || v;
  if (f === 'event_type') return v === 'full' ? '證婚＋晚宴' : '僅晚宴';
  if (f === 'meal_pref') return ({normal: '葷食', vegetarian: '素食', mixed: '葷素皆有'})[v] || v;
  if (f === 'not_in_list' || f === 'baby_seat' || f === 'mail_invite') return v == 1 ? '是' : '否';
  return String(v);
}
async function openLogs(gid) {
  closeDetailModal();
  document.getElementById('lg-title').textContent = '修改紀錄：' + (guestNameById[gid] || '');
  const body = document.getElementById('lg-body');
  body.innerHTML = '<div style="color:#8A7D6A;padding:12px;text-align:center">讀取中…</div>';
  openModal('modal-logs');
  const res = await fetch('/wedding/api/guests.php?logs=1&guest_id=' + parseInt(gid));
  const d = await res.json();
  if (!d.ok) { body.innerHTML = '<div style="color:#B23A22;padding:12px">' + esc(d.error || '讀取失敗') + '</div>'; return; }
  if (!d.data.length) { body.innerHTML = '<div style="color:#8A7D6A;padding:12px;text-align:center">尚無修改紀錄（此功能上線後才開始記錄）</div>'; return; }
  body.innerHTML = d.data.map(l => {
    const who = l.source === 'form' ? '賓客表單' : ('後台：' + (l.user_name || '（帳號已刪除）'));
    const det = l.detail || {};
    let lines = [];
    if (l.action === 'merge') lines.push('「' + esc(det.reply_name || '') + '」的表單回覆併入「' + esc(det.list_name || '') + '」');
    if (l.action === 'reply' && det.path === 'new') lines.push('不在名單中，新增一筆');
    const ch = det.changes || {};
    Object.keys(ch).forEach(f => {
      lines.push(esc(LOG_FIELD[f] || f) + '：' + esc(logVal(f, ch[f][0])) + ' → ' + esc(logVal(f, ch[f][1])));
    });
    return '<div class="lg-item"><div class="lg-head"><span class="badge badge-gray">' + esc(LOG_ACTION[l.action] || l.action) + '</span>'
      + '<span>' + esc(who) + '</span><span class="lg-time">' + fmtDT(l.created_at) + '</span>'
      + (l.guest_name && l.guest_name !== guestNameById[gid] ? '<span class="lg-time">（當時姓名：' + esc(l.guest_name) + '）</span>' : '')
      + '</div>' + (lines.length ? '<div class="lg-ch">' + lines.join('<br>') + '</div>' : '') + '</div>';
  }).join('');
}

async function delGuest(id) {
  if (!confirm('確定刪除此賓客？')) return;
  const r = await api('/wedding/api/guests.php', {action:'delete', id});
  if (r.ok) { loadGuests(); loadStats(); }
  else alert(r.error);
}

function openModal(id) { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }

</script>
<script src="/wedding/assets/js/guests-ui.js?v=<?= filemtime(__DIR__ . '/../assets/js/guests-ui.js') ?>"></script>
<script>loadGuests();</script>
</div></div>
</body></html>
