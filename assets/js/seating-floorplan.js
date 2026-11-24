// G24: fixed venue positions; all seat writes continue through existing seat workflows.
(() => {
  'use strict';
  const root = document.getElementById('seating-floorplan');
  if (!root) return;
  root.innerHTML = `<div class="sf-tools"><div class="sf-tabs" role="group" aria-label="座位檢視"><button class="btn btn-sm" data-view="map" aria-pressed="true">場地圖</button><button class="btn btn-sm" data-view="list" aria-pressed="false">桌次清單</button></div><form class="sf-search"><input type="search" aria-label="搜尋賓客姓名或飯店桌號" placeholder="搜尋姓名或飯店桌號"><button class="btn btn-sm" type="submit">搜尋</button></form>${IS_ADMIN ? '<button class="btn btn-sm" data-action="settings">設定桌次對應</button>' : ''}</div><div class="sf-status" role="status"></div><div class="sf-results"></div><section class="sf-layout"><div class="sf-venue"><div class="sf-caption"><span>現場桌次配置</span><span>依飯店 I＋II 廳配置圖</span></div><div class="sf-map" aria-label="舞台在上、入口在下、中央為進場走道"><div class="sf-stage">舞　台</div><div class="sf-service">備餐區</div><div class="sf-sound">音控台</div><div class="sf-aisle"><span>進 場 走 道</span></div><div class="sf-table-layer"></div><div class="sf-door">入口</div></div><div class="sf-outside"><span>送客背板</span><span>收禮桌</span></div><div class="sf-legend">米色：已選桌　淡橘：已滿　虛線：尚未對應</div></div><div id="sf-detail-slot"><aside class="sf-panel" aria-label="桌次明細"></aside></div></section><dialog id="sf-detail-dialog" aria-label="桌次賓客清單"><div class="sf-sheet-top"><button class="sf-grip" aria-label="下滑或點選關閉清單"><span></span></button><button class="sf-sheet-close" data-action="close">關閉</button></div><div class="sf-sheet-body"></div></dialog><dialog id="sf-settings" aria-labelledby="sf-settings-title"><h3 id="sf-settings-title">設定桌次對應</h3><p class="sf-sub">飯店 1 號是主桌。請明確選擇每個位置對應的系統桌位，同一桌只能放在一個位置。此設定不會移動賓客或改變容量；未對應的桌仍保留於桌次清單。備桌選擇系統桌位後即可使用。</p><div class="sf-mapping-grid"></div><p class="sf-settings-error sf-sub" role="alert"></p><div class="sf-actions"><button class="btn btn-primary" data-action="save-settings">儲存</button><button class="btn" data-action="cancel-settings">取消</button></div></dialog>`;
  const $ = s => root.querySelector(s);
  const panel = $('.sf-panel'), dialog = $('#sf-detail-dialog'), settings = $('#sf-settings');
  settings.innerHTML = `<div class="sf-settings-layout"><section class="sf-settings-form" aria-label="設定桌次對應"><header class="sf-settings-header"><h3 id="sf-settings-title">設定桌次對應</h3><p class="sf-sub">選擇系統桌位，右側同步標示。每桌只能對應一個位置。</p></header><div class="sf-settings-fields"><div class="sf-mapping-grid"></div></div><footer class="sf-settings-footer"><p class="sf-settings-error sf-sub" role="alert"></p><div class="sf-actions"><button class="btn btn-primary" data-action="save-settings">儲存</button><button class="btn" data-action="cancel-settings">取消</button></div></footer></section><section class="sf-settings-reference" aria-label="場地桌次參照"><header class="sf-settings-header"><h3>場地桌次排列</h3><p class="sf-sub">點選圖上的桌次，定位左側設定。</p></header><div class="sf-settings-map"></div></section></div>`;
  const reference = $('.sf-venue').cloneNode(true);
  reference.querySelector('.sf-caption').remove();
  reference.querySelector('.sf-legend').textContent='主桌固定 · 右圖顯示尚未儲存的設定';
  reference.querySelector('.sf-table-layer').replaceChildren();
  $('.sf-settings-map').append(reference);
  settings.dataset.pane='form';
  const settingsNav=document.createElement('div');settingsNav.className='sf-settings-mobile-nav';settingsNav.setAttribute('role','group');settingsNav.setAttribute('aria-label','對應設定與參照');
  settingsNav.innerHTML='<button type="button" class="btn btn-sm" data-settings-pane="form" aria-pressed="true">設定對應</button><button type="button" class="btn btn-sm" data-settings-pane="map" aria-pressed="false">場地參照</button>';
  settings.prepend(settingsNav);
  // Keep the full list inside the sticky toolbar's containing block in both views.
  root.append(document.getElementById('seating-list-view'));
  function syncStickyOffset() {
    const content=root.closest('.content');
    const padding=content?parseFloat(getComputedStyle(content).paddingTop)||0:0;
    root.style.setProperty('--sf-sticky-offset',(-padding)+'px');
  }
  syncStickyOffset();
  window.addEventListener('resize',syncStickyOffset);
  const mobile = matchMedia('(max-width:1000px)');
  let tables = [], mapping = {}, version = 0, selected = null, view = 'map';
  let mappingReady = false, detailSeq = 0, searchSeq = 0, returnFocus = null, submitting = false;
  let swipe = null, suppressClick = false;
  const text = v => String(v ?? '');
  const escape = v => text(v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const tableById = id => tables.find(t => Number(t.id) === Number(id));
  const effective = t => Number(t.is_head_table) === 1 ? Number(t.filled) : Math.max(0, Number(t.filled) + babySeatPenalty(Number(t.baby_seats)));
  const fitsPending = t => {
    if(!pendingGuest||Number(t.is_head_table)===1)return true;
    const baby=pendingGuest.baby_seat=='1'?Number(pendingGuest.baby_seat_count)||1:0;
    return Number(t.capacity)-Number(t.filled)-babySeatPenalty(Number(t.baby_seats)+baby)>=seatableOf(pendingGuest);
  };
  function slotId(slot) {
    const id = Number(mapping[slot]);
    const t = tableById(id);
    if (t && (slot === 1 ? Number(t.is_head_table) === 1 : Number(t.is_head_table) !== 1)) return id;
    // The head table is explicitly identified by the existing schema, never by order/name.
    return slot === 1 ? Number(tables.find(t => Number(t.is_head_table) === 1)?.id) || null : null;
  }
  function position(slot) {
    if (slot === 1) return [50,18];
    if (slot <= 6) return [83,26+(slot-2)*13];
    if (slot <= 11) return [64,37+(slot-7)*13];
    if (slot <= 16) return [35,37+(slot-12)*13];
    if (slot <= 21) return [13,30+(slot-17)*14];
    return [83,91];
  }
  function label(slot) { return slot === 1 ? '主桌 1' : slot === 22 ? '備桌' : slot + ' 桌'; }
  function status(message) { $('.sf-status').textContent = message; }
  async function request(url, options) {
    const res = await fetch(url, options); const data = await res.json();
    if (!data.ok) throw new Error(data.error || '讀取失敗');
    return data.data;
  }
  async function loadMapping() {
    try {
      const data = await request('/wedding/api/seating_floorplan.php');
      mapping = data.mapping || {}; version = Number(data.version); mappingReady = true; draw();
    } catch (_) { mappingReady = false; status('場地圖設定讀取失敗，請重新整理；仍可使用桌次清單。'); setView('list'); }
  }
  function setView(next) {
    view = next; closeDetail();
    $('.sf-layout').hidden = view !== 'map';
    document.getElementById('seating-list-view').hidden = view !== 'list';
    root.querySelectorAll('[data-view]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.view === view)));
  }
  function draw() {
    const mapped = new Set();
    $('.sf-table-layer').innerHTML = Array.from({length:22}, (_,i) => {
      const slot=i+1, id=slotId(slot), t=tableById(id), [x,y]=position(slot);
      if(t) mapped.add(Number(t.id));
      const canFit = !t || fitsPending(t);
      const count=t?effective(t):0;
      const caption=t?`${count}/${Number(t.capacity)}${count>=Number(t.capacity)?' 滿':''}`:slot===22?'未啟用':'未對應';
      return `<button type="button" class="sf-table ${slot===1?'sf-head':''} ${!t?'sf-unmapped':''} ${t&&count>=Number(t.capacity)?'sf-full':''} ${id&&Number(id)===selected?'sf-selected':''} ${!canFit?'sf-cannot-fit':''}" style="left:${x}%;top:${y}%" data-slot="${slot}" aria-pressed="${Boolean(id&&Number(id)===selected)}" aria-label="${escape(label(slot)+(t?'，'+t.name+'，'+caption:'，'+caption))}" ${!t&&!IS_ADMIN?'disabled':''}><strong>${label(slot)}</strong><small>${caption}</small></button>`;
    }).join('');
    if(mappingReady) {
      const unmapped=tables.filter(t=>!mapped.has(Number(t.id))).length;
      status(unmapped?`${unmapped} 張系統桌位尚未對應場地圖，可在桌次清單查看。${IS_ADMIN?'請先設定桌次對應。':''}`:'');
    }
    if(selected&&!tableById(selected)){closeDetail();selected=null;}
    if(selected && (!mobile.matches || dialog.open)) refreshDetail();
    else if(!selected)panel.innerHTML='<p class="sf-sub">點選圖上的桌次，查看名單與安排座位。</p>';
  }
  function closeDetail() {
    detailSeq++;
    if(dialog.open)dialog.close();
    $('#sf-detail-slot').append(panel);
  }
  function restoreFocus() {
    const target=returnFocus?.isConnected?returnFocus:root.querySelector(`.sf-table[data-slot="${Array.from({length:22},(_,i)=>i+1).find(s=>slotId(s)===selected)}"]`);
    target?.focus({preventScroll:true});
  }
  function openTable(id, trigger) {
    if(!tableById(id))return;
    selected=Number(id);returnFocus=trigger||document.activeElement;
    draw();
    if(mobile.matches){$('.sf-sheet-body').append(panel);if(!dialog.open)dialog.showModal();$('.sf-sheet-close').focus({preventScroll:true});}
    refreshDetail();
  }
  async function refreshDetail() {
    const t=tableById(selected);if(!t)return;
    const sequence=++detailSeq,id=Number(t.id),head=Number(t.is_head_table)===1;
    const title=Array.from({length:22},(_,i)=>i+1).find(s=>slotId(s)===id);
    const hadFocus=panel.contains(document.activeElement);
    const bodyScroll=$('.sf-sheet-body').scrollTop;
    panel.innerHTML=`<h3>${title?label(title):escape(t.name)}</h3><div class="sf-sub">${escape(t.name)}${title?'':' · 尚未對應場地圖'}</div><div class="sf-load"><strong>${effective(t)}</strong><span>／${Number(t.capacity)} 位</span></div><div class="sf-sub">${head?'含新郎新娘固定座位':`嬰兒座椅 ${Number(t.baby_seats)} 張 · 可用 ${Math.max(0,Number(t.capacity)-effective(t))} 位`}</div><div class="sf-guest-list" aria-live="polite">讀取名單中…</div><div class="sf-actions">${(!head||IS_ADMIN)?`<button class="btn btn-primary" data-action="assign">${pendingGuest&&!head?'安排目前賓客':head?'指定主桌賓客':'加入賓客'}</button>`:''}</div>`;
    if(!fitsPending(t)){const b=panel.querySelector('[data-action="assign"]');if(b){b.disabled=true;b.textContent='座位不足，無法安排目前賓客';}}
    try {
      const guests=await request(head?'/wedding/api/seats.php?head_table_guests=1':'/wedding/api/seats.php?table_id='+id);
      if(sequence!==detailSeq||selected!==id)return;
      panel.querySelector('.sf-guest-list').innerHTML=(head?'<div class="sf-guest">新郎、新娘 · 固定 2 位</div>':'')+(guests.length?guests.map(g=>`<div class="sf-guest"><div class="sf-guest-copy">${escape(g.name)}<small>${head?Number(g.head_table_count):seatableOf(g)} 人${!head&&Number(g.head_table_count)>0?' · 另 '+Number(g.head_table_count)+' 人在主桌':''}${!head&&g.baby_seat=='1'?' · 嬰兒座椅 '+Number(g.baby_seat_count)+' 張':''}${!head&&g.meal_pref==='vegetarian'?' · 素食':!head&&g.meal_pref==='mixed'?' · 素食 '+Number(g.veg_count)+' 人':''}</small></div>${!head||IS_ADMIN?`<button data-action="remove" data-guest="${Number(g.id)}" data-head="${head?'1':'0'}" aria-label="移出${escape(g.name)}">移出</button>`:''}</div>`).join(''):'<p class="sf-sub">此桌尚無賓客</p>');
    } catch (_) {
      if(sequence===detailSeq)panel.querySelector('.sf-guest-list').innerHTML='<p role="alert" class="sf-sub">名單讀取失敗，請關閉後重新點選桌次。</p>';
    }
    $('.sf-sheet-body').scrollTop=bodyScroll;
    if(hadFocus&&dialog.open)$('.sf-sheet-close').focus({preventScroll:true});
  }
  async function showSettings() {
    if(!IS_ADMIN)return;
    closeDetail();
    settings.dataset.pane='form';
    settingsNav.querySelectorAll('button').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.settingsPane==='form')));
    settings.showModal();$('.sf-mapping-grid').textContent='讀取配置中…';$('.sf-settings-error').textContent='';
    $('[data-action="save-settings"]').disabled=true;
    try {
      const data=await request('/wedding/api/seating_floorplan.php');mapping=data.mapping||{};version=Number(data.version);mappingReady=true;
      $('.sf-mapping-grid').innerHTML=Array.from({length:21},(_,i)=>{
        const slot=i+2,options=tables.filter(t=>Number(t.is_head_table)!==1);
        return `<label class="sf-mapping-row" data-mapping-row="${slot}"><span>${label(slot)}</span><select data-mapping="${slot}" aria-label="${label(slot)}對應系統桌位"><option value="">${slot===22?'備桌未啟用':'尚未對應'}</option>${options.map(t=>`<option value="${Number(t.id)}" ${slotId(slot)===Number(t.id)?'selected':''}>${escape(t.name)}（${Number(t.capacity)} 位）</option>`).join('')}</select></label>`;
      }).join('');
      drawReference(2);
      $('[data-action="save-settings"]').disabled=false;
    } catch(_){$('.sf-mapping-grid').textContent='';$('.sf-settings-error').textContent='設定讀取失敗，請取消後重試。';}
  }
  function mappingDraft() {
    const draft={};
    const head=tables.find(t=>Number(t.is_head_table)===1);
    if(head)draft[1]=Number(head.id);
    root.querySelectorAll('[data-mapping]').forEach(s=>{if(s.value)draft[s.dataset.mapping]=Number(s.value);});
    return draft;
  }
  function drawReference(active) {
    const draft=mappingDraft();
    root.querySelectorAll('[data-mapping-row]').forEach(row=>row.classList.toggle('sf-active',Number(row.dataset.mappingRow)===active));
    $('.sf-settings-map .sf-table-layer').innerHTML=Array.from({length:22},(_,i)=>{
      const slot=i+1,t=tableById(draft[slot]),[x,y]=position(slot);
      return `<button type="button" class="sf-table ${slot===1?'sf-head':''} ${!t?'sf-unmapped':''} ${slot===active?'sf-selected':''}" style="left:${x}%;top:${y}%" ${slot===1?'disabled':`data-reference-slot="${slot}"`} aria-label="${escape(label(slot)+(t?'，'+t.name:'，尚未對應'))}"><strong>${label(slot)}</strong><small>${slot===1?'固定':t?escape(t.name):'尚未對應'}</small></button>`;
    }).join('');
  }
  async function saveSettings() {
    if(submitting)return;
    const next={},used=new Set();
    const head=tables.find(t=>Number(t.is_head_table)===1);
    if(head){next[1]=Number(head.id);used.add(Number(head.id));}
    for(const select of root.querySelectorAll('[data-mapping]')) {
      if(!select.value)continue;
      const id=Number(select.value);
      if(used.has(id)){$('.sf-settings-error').textContent='同一張系統桌位不能對應兩個位置。';return;}
      used.add(id);next[select.dataset.mapping]=id;
    }
    submitting=true;$('[data-action="save-settings"]').disabled=true;
    try {
      const data=await request('/wedding/api/seating_floorplan.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},body:JSON.stringify({action:'save_mapping',mapping:next,version})});
      mapping=data.mapping;version=Number(data.version);settings.close();draw();
    }catch(e){$('.sf-settings-error').textContent=e.message;}
    finally{submitting=false;$('[data-action="save-settings"]').disabled=false;}
  }
  root.addEventListener('click',e=>{
    const b=e.target.closest('button');if(!b||b.disabled)return;
    if(b.classList.contains('sf-grip')){if(suppressClick){suppressClick=false;return;}closeDetail();return;}
    if(b.dataset.settingsPane){settings.dataset.pane=b.dataset.settingsPane;settingsNav.querySelectorAll('button').forEach(n=>n.setAttribute('aria-pressed',String(n===b)));return;}
    if(b.dataset.referenceSlot){const slot=Number(b.dataset.referenceSlot);settings.dataset.pane='form';settingsNav.querySelectorAll('button').forEach(n=>n.setAttribute('aria-pressed',String(n.dataset.settingsPane==='form')));drawReference(slot);const select=root.querySelector(`[data-mapping="${slot}"]`);select?.focus({preventScroll:true});select?.scrollIntoView({block:'nearest'});return;}
    if(b.dataset.view){setView(b.dataset.view);return;}
    if(b.dataset.slot){const id=slotId(Number(b.dataset.slot));if(id)openTable(id,b);else if(IS_ADMIN)showSettings();return;}
    if(b.dataset.table){openTable(Number(b.dataset.table),b);return;}
    switch(b.dataset.action){
      case 'close':closeDetail();break;
      case 'settings':showSettings();break;
      case 'cancel-settings':if(!submitting)settings.close();break;
      case 'save-settings':saveSettings();break;
      case 'assign':{
        const t=tableById(selected);if(!t)return;closeDetail();
        if(Number(t.is_head_table)===1)openHeadTableSearch(Number(t.id));
        else if(pendingGuest)pickTableForPending(Number(t.id),t.name,Number(t.capacity),Number(t.filled),Number(t.baby_seats));
        else openAssignForTable(Number(t.id),t.name,Number(t.capacity),Number(t.filled),Number(t.baby_seats));
        break;
      }
      case 'remove':{
        const id=Number(b.dataset.guest);closeDetail();
        if(b.dataset.head==='1')removeHeadTableGuest(id);else if(confirm('確定將這組賓客移出此桌？'))unassign(id);
        break;
      }
    }
  });
  settings.addEventListener('focusin',e=>{if(e.target.matches('[data-mapping]'))drawReference(Number(e.target.dataset.mapping));});
  settings.addEventListener('change',e=>{if(e.target.matches('[data-mapping]')){drawReference(Number(e.target.dataset.mapping));$('.sf-settings-error').textContent='';}});
  settings.addEventListener('cancel',e=>{if(submitting)e.preventDefault();});
  $('.sf-search').addEventListener('submit',async e=>{
    e.preventDefault();const input=$('.sf-search input'),q=input.value.trim(),seq=++searchSeq;
    $('.sf-results').innerHTML='';if(!q){status('請輸入賓客姓名或飯店桌號。');return;}
    const match=q.match(/^(?:第)?(\d+)(?:\s*桌)?$/),slot=q==='主桌'?1:q==='備桌'?22:match?Number(match[1]):null;
    if(slot!==null){const id=slot>=1&&slot<=22?slotId(slot):null;status(id?'':'這個場地位置尚未對應系統桌位。');if(id){input.blur();openTable(id,input);}return;}
    status('搜尋中…');
    try{
      const guests=await request('/wedding/api/seating_floorplan.php?q='+encodeURIComponent(q));if(seq!==searchSeq)return;
      if(!guests.length){status('查無賓客。');return;}
      status(guests.length===40?'最多顯示 40 筆，請輸入更完整姓名。':'請選擇賓客的桌位查看。');
      const head=tables.find(t=>Number(t.is_head_table)===1);
      guests.forEach(g=>{
        const ids=[];if(Number(g.head_table_count)>0&&head)ids.push(Number(head.id));
        if(Number(g.table_id)>0&&Number(g.headcount)-Number(g.head_table_count)>0)ids.push(Number(g.table_id));
        if(!ids.length){const n=document.createElement('span');n.className='sf-sub';n.textContent=g.name+' · 尚未安排';$('.sf-results').append(n);}
        ids.forEach(id=>{const t=tableById(id);if(!t)return;const b=document.createElement('button');b.type='button';b.className='btn btn-sm';b.dataset.table=id;b.textContent=g.name+' → '+t.name;$('.sf-results').append(b);});
      });
    }catch(_){if(seq===searchSeq)status('搜尋失敗，請稍後再試。');}
  });
  dialog.addEventListener('close',()=>{if(dialog.open)return;$('#sf-detail-slot').append(panel);if(!document.querySelector('.modal-overlay.open')&&!settings.open)restoreFocus();});
  dialog.addEventListener('cancel',()=>{detailSeq++;});
  dialog.addEventListener('click',e=>{if(e.target===dialog){const r=dialog.getBoundingClientRect();if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)closeDetail();}});
  $('.sf-grip').addEventListener('pointerdown',e=>{suppressClick=false;swipe={y:e.clientY,id:e.pointerId};e.currentTarget.setPointerCapture(e.pointerId);});
  $('.sf-grip').addEventListener('pointerup',e=>{if(swipe&&swipe.id===e.pointerId){const d=e.clientY-swipe.y;suppressClick=Math.abs(d)>8;if(d>60)closeDetail();}swipe=null;});
  $('.sf-grip').addEventListener('pointercancel',()=>swipe=null);
  mobile.addEventListener('change',()=>{closeDetail();if(!mobile.matches&&selected)refreshDetail();});
  window.addEventListener('seats:updated',e=>{tables=e.detail;draw();});
  tables=lastTablesData;setView('map');draw();loadMapping();
})();
