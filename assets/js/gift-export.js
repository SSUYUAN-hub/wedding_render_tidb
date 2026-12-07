/* G38（2026-12-07）：禮金明細輸出選項。只讀取禮金列表，輸出頁以獨立分頁開啟（pages/gift_print.php）。 */
(() => {
  'use strict';
  const dlg = document.getElementById('gift-export-dialog');
  const btn = document.getElementById('gift-export-btn');
  if (!dlg || !btn) return;
  const STORE = 'wedding.giftExport';
  const SIDES = [['m', '男方'], ['f', '女方'], ['o', '其他']];
  const COLS = [['amount', '金額'], ['method', '方式（現金／轉帳）'], ['note', '備註'], ['time', '登記時間']];
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const money = n => '$' + Number(n || 0).toLocaleString();
  let st = {scope: 'all', rels: [], cols: ['amount', 'method'], sub: true, total: true, sort: 'amount'};
  try { const v = JSON.parse(localStorage.getItem(STORE) || 'null'); if (v && typeof v === 'object') st = Object.assign(st, v); } catch (e) {}
  let tree = [], sel = new Set(st.rels);

  const listView = () => (typeof adminListView !== 'undefined' ? adminListView : null); // admin-lists.js 的頁面列表（篩選條件）
  const t1Of = r => r.gift_side === '男方' ? 'm' : r.gift_side === '女方' ? 'f' : 'o';
  function build(rows, options) {
    const out = [];
    for (const [t1, t1Label] of SIDES) {
      const tops = [];
      for (const o of options) {
        const leaves = [{id: '', label: '未細分'}, ...o.children].map(c => {
          const items = rows.filter(r => t1Of(r) === t1 && r._side === o.id && r._relation === c.id);
          return {key: t1 + '|' + o.id + '|' + c.id, label: c.label, count: items.length, sum: items.reduce((a, r) => a + Number(r.amount || 0), 0)};
        }).filter(l => l.count);
        if (leaves.length) tops.push({label: o.id === 'unclassified' ? '未分類' : o.label, leaves});
      }
      if (tops.length) out.push({t1, label: t1Label, tops});
    }
    return out;
  }
  const keysOf = node => node.leaves ? node.leaves.map(l => l.key) : node.tops.flatMap(keysOf);
  const leafCount = node => node.leaves ? node.leaves.reduce((a, l) => a + l.count, 0) : node.tops.reduce((a, t) => a + leafCount(t), 0);
  const leafSum = node => node.leaves ? node.leaves.reduce((a, l) => a + l.sum, 0) : node.tops.reduce((a, t) => a + leafSum(t), 0);
  const allLeaves = () => tree.flatMap(s => s.tops.flatMap(t => t.leaves));

  function treeHtml() {
    if (!tree.length) return '<p class="gx-empty">目前沒有禮金紀錄</p>';
    let i = 0;
    return '<div class="gx-tree" id="gx-tree"><div class="gx-head"><span>勾選要輸出的關係</span><span><button type="button" data-gx-all="1">全選</button><button type="button" data-gx-all="0">全部取消</button></span></div>' +
      tree.map((s, si) => '<label class="gx-node gx-l1"><input type="checkbox" data-gx-group="' + si + '"><span>' + esc(s.label) + '</span><small>' + leafCount(s) + ' 筆・' + money(leafSum(s)) + '</small></label>' +
        s.tops.map((t, ti) => {
          const single = t.leaves.length === 1 && t.leaves[0].key.endsWith('|');
          if (single) return '<label class="gx-node gx-l2"><input type="checkbox" data-gx-key="' + esc(t.leaves[0].key) + '"><span>' + esc(t.label) + '</span><small>' + t.leaves[0].count + ' 筆・' + money(t.leaves[0].sum) + '</small></label>';
          return '<label class="gx-node gx-l2"><input type="checkbox" data-gx-group="' + si + '.' + ti + '"><span>' + esc(t.label) + '</span><small>' + leafCount(t) + ' 筆・' + money(leafSum(t)) + '</small></label>' +
            t.leaves.map(l => '<label class="gx-node gx-l3"><input type="checkbox" data-gx-key="' + esc(l.key) + '"><span>' + esc(l.label) + '</span><small>' + l.count + ' 筆・' + money(l.sum) + '</small></label>').join('');
        }).join('')).join('') + '</div><div class="gx-sum" id="gx-sum"></div>';
  }
  function groupNode(id) { const [si, ti] = id.split('.').map(Number); return ti === undefined || Number.isNaN(ti) ? tree[si] : tree[si].tops[ti]; }
  // 只更新勾選狀態與合計，不重畫，避免清單捲回最上方
  function refresh() {
    dlg.querySelectorAll('[data-gx-key]').forEach(i => { i.checked = sel.has(i.dataset.gxKey); });
    dlg.querySelectorAll('[data-gx-group]').forEach(i => {
      const keys = keysOf(groupNode(i.dataset.gxGroup)), n = keys.filter(k => sel.has(k)).length;
      i.checked = n > 0 && n === keys.length; i.indeterminate = n > 0 && n < keys.length;
    });
    const sumEl = document.getElementById('gx-sum');
    if (sumEl) {
      const chosen = allLeaves().filter(l => sel.has(l.key));
      sumEl.textContent = chosen.length ? '已選 ' + chosen.length + ' 個關係，共 ' + chosen.reduce((a, l) => a + l.count, 0) + ' 筆・禮金 ' + money(chosen.reduce((a, l) => a + l.sum, 0)) : '尚未勾選任何關係';
    }
  }
  function currentText() {
    const v = listView();
    if (!v) return '';
    const conds = typeof v.conditions === 'function' ? v.conditions() : [];
    const list = (Array.isArray(conds) ? conds : []).filter(Boolean);
    return (list.length ? '目前條件：' + list.join('、') : '目前沒有篩選條件（等同全部明細）') + '，共 ' + v.rows.length + ' 筆';
  }
  function render() {
    const scopes = [['all', '全部明細'], ['rel', '依關係選擇'], ['current', '目前篩選結果']];
    document.getElementById('gx-body').innerHTML =
      '<div class="gx-label">輸出範圍</div><div class="gx-scopes" role="group" aria-label="輸出範圍">' +
      scopes.map(([k, t]) => '<button type="button" class="gx-scope' + (st.scope === k ? ' on' : '') + '" aria-pressed="' + (st.scope === k) + '" data-gx-scope="' + k + '">' + t + '</button>').join('') + '</div>' +
      (st.scope === 'rel' ? treeHtml() : st.scope === 'current' ? '<div class="gx-sum">' + esc(currentText()) + '</div>' : '') +
      '<div class="gx-label">顯示內容</div><div class="gx-opts">' +
      COLS.map(([k, t]) => '<label class="gx-opt"><input type="checkbox" data-gx-col="' + k + '"' + (st.cols.includes(k) ? ' checked' : '') + '>' + t + '</label>').join('') +
      '<label class="gx-opt"><input type="checkbox" data-gx-flag="sub"' + (st.sub ? ' checked' : '') + '>各分類小計</label>' +
      '<label class="gx-opt"><input type="checkbox" data-gx-flag="total"' + (st.total ? ' checked' : '') + '>總計</label></div>' +
      '<label class="gx-sort">同一分類內排序<select id="gx-sort"><option value="amount">依金額（高→低）</option><option value="name">依姓名</option><option value="time">依登記時間</option></select></label>';
    document.getElementById('gx-sort').value = st.sort;
    refresh();
  }
  function save() { try { localStorage.setItem(STORE, JSON.stringify(Object.assign({}, st, {rels: [...sel]}))); } catch (e) {} }

  btn.addEventListener('click', async () => {
    btn.disabled = true;
    try {
      const res = await fetch('/wedding/api/gift.php?summary=1');
      if (res.status === 401) { location.href = '/wedding/login.php'; return; }
      const d = await res.json();
      if (!d.ok) { alert(d.error || '讀取禮金資料失敗'); return; }
      tree = build(d.data.rows, d.data.options);
      const valid = new Set(allLeaves().map(l => l.key));
      sel = new Set([...sel].filter(k => valid.has(k)));
      render();
      if (!dlg.open) dlg.showModal();
    } catch (e) { alert('讀取禮金資料失敗，請稍後再試'); }
    finally { btn.disabled = false; }
  });
  dlg.addEventListener('change', e => {
    const t = e.target;
    if (t.dataset.gxKey !== undefined) { t.checked ? sel.add(t.dataset.gxKey) : sel.delete(t.dataset.gxKey); refresh(); }
    else if (t.dataset.gxGroup !== undefined) { keysOf(groupNode(t.dataset.gxGroup)).forEach(k => t.checked ? sel.add(k) : sel.delete(k)); refresh(); }
    else if (t.dataset.gxCol) { st.cols = COLS.map(c => c[0]).filter(k => k === t.dataset.gxCol ? t.checked : st.cols.includes(k)); }
    else if (t.dataset.gxFlag) { st[t.dataset.gxFlag] = t.checked; }
    else if (t.id === 'gx-sort') { st.sort = t.value; }
  });
  dlg.addEventListener('click', e => {
    const b = e.target.closest('button');
    if (!b) return;
    if (b.dataset.gxScope) { st.scope = b.dataset.gxScope; render(); return; }
    if (b.dataset.gxAll !== undefined) { if (b.dataset.gxAll === '1') allLeaves().forEach(l => sel.add(l.key)); else sel.clear(); refresh(); return; }
    if (b.hasAttribute('data-gx-close')) { dlg.close(); return; }
    if (b.hasAttribute('data-gx-print')) {
      const p = new URLSearchParams({cols: st.cols.join(','), sub: st.sub ? '1' : '0', total: st.total ? '1' : '0', sort: st.sort});
      if (st.scope === 'rel') {
        const keys = allLeaves().map(l => l.key).filter(k => sel.has(k));
        if (!keys.length) { alert('請至少勾選一個關係'); return; }
        p.set('rels', keys.join(','));
      } else if (st.scope === 'current' && listView()) {
        const v = listView();
        p.set('q', v.search().value.trim()); p.set('side', v.filters.side || ''); p.set('relation', v.filters.relation || ''); p.set('method', v.filters.method || '');
      }
      save();
      window.open('/wedding/pages/gift_print.php?' + p, '_blank', 'noopener');
      dlg.close();
    }
  });
})();
