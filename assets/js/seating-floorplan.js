// G24: fixed venue positions; all seat writes continue through existing seat workflows.
(() => {
  'use strict';
  const root = document.getElementById('seating-floorplan');
  if (!root) return;
  // G37: 沒有編輯權限時不顯示加入／移出（主桌仍限最高權限）；伺服器端同樣檢查。
  const SF_CAN_SEAT = typeof CAN_SEAT_EDIT === 'undefined' ? true : Boolean(CAN_SEAT_EDIT);
  root.innerHTML = `<div class="sf-tools"><div class="sf-tabs" role="group" aria-label="座位檢視"><button type="button" data-view="map" aria-pressed="true">場地圖</button><button type="button" data-view="list" aria-pressed="false">桌次清單</button></div><div class="sf-search-wrap"><form class="sf-search" role="search"><i class="ti ti-search" aria-hidden="true"></i><input type="search" aria-label="搜尋賓客姓名或飯店桌號" placeholder="搜尋姓名或飯店桌號" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="sf-drop" aria-autocomplete="list"><button type="submit">搜尋</button></form><div class="sf-drop" id="sf-drop" role="listbox" aria-label="搜尋結果" hidden></div></div>${IS_ADMIN ? '<div class="sf-tool-actions"><button type="button" class="sf-tool-btn" data-action="settings">設定桌次對應</button><button type="button" class="sf-tool-btn" id="table-select-toggle-btn" data-action="multi" hidden>多選</button></div>' : ''}</div><div class="sf-status" role="status"></div><section class="sf-layout"><div class="sf-venue"><div class="sf-caption"><span>現場桌次配置</span><span>依飯店 I＋II 廳配置圖</span></div><div class="sf-map" aria-label="舞台在上、入口在下、中央為進場走道"><div class="sf-stage">舞　台</div><div class="sf-service">備餐區</div><div class="sf-sound">音控台</div><div class="sf-aisle"><span>進 場 走 道</span></div><div class="sf-table-layer"></div><div class="sf-door">入口</div></div><div class="sf-outside"><span>送客背板</span><span>收禮桌</span></div><div class="sf-legend">深金：目前選取　橘色虛框：搜尋符合　淡橘：已滿　虛線：尚未對應</div></div><div id="sf-detail-slot"><aside class="sf-panel" aria-label="桌次明細"></aside></div></section><dialog id="sf-detail-dialog" aria-label="桌次賓客清單"><div class="sf-sheet-top"><button class="sf-grip" aria-label="下滑或點選關閉清單"><span></span></button><button class="sf-sheet-close" data-action="close" aria-label="關閉清單"><i class="ti ti-x" aria-hidden="true"></i></button></div><div class="sf-sheet-body"></div></dialog><dialog id="sf-settings" aria-labelledby="sf-settings-title"><h3 id="sf-settings-title">設定桌次對應</h3><p class="sf-sub">飯店 1 號是主桌。請明確選擇每個位置對應的系統桌位，同一桌只能放在一個位置。此設定不會移動賓客或改變容量；未對應的桌仍保留於桌次清單。備桌選擇系統桌位後即可使用。</p><div class="sf-mapping-grid"></div><p class="sf-settings-error sf-sub" role="alert"></p><div class="sf-actions"><button class="btn btn-primary" data-action="save-settings">儲存</button><button class="btn" data-action="cancel-settings">取消</button></div></dialog>`;
  const $ = s => root.querySelector(s);
  const panel = $('.sf-panel'), dialog = $('#sf-detail-dialog'), settings = $('#sf-settings');
  settings.innerHTML = `<div class="sf-settings-layout"><section class="sf-settings-form" aria-label="設定桌次對應"><header class="sf-settings-header"><h3 id="sf-settings-title">設定桌次對應</h3><p class="sf-sub sf-picker-current" aria-live="polite"></p><label class="sf-picker-search-label">搜尋桌名、關係或賓客姓名<input type="search" class="sf-picker-search" placeholder="輸入桌名、關係或姓名"></label></header><div class="sf-settings-fields" aria-label="系統桌位名單"></div><footer class="sf-settings-footer"><p class="sf-settings-error sf-sub" role="alert"></p><p class="sf-draft-status sf-sub" role="status"></p><div class="sf-actions"><button class="btn btn-primary" data-action="save-settings">儲存全部對應</button><button class="btn" data-action="cancel-settings">取消變更</button></div></footer></section><section class="sf-settings-reference" aria-label="場地桌次參照"><header class="sf-settings-header"><h3>場地桌次排列</h3><p class="sf-sub">點選飯店位置，再從左側名單選擇桌位。主桌固定。</p></header><div class="sf-settings-map"></div></section></div>`;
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
  let searchHits = new Set();
  let reopenAfterEdit = null;
  let mappingReady = false, detailSeq = 0, searchSeq = 0, returnFocus = null, submitting = false;
  let swipe = null, suppressClick = false;
  let draft = {}, catalog = [], pickerTables = [], activePosition = 2, editingTable = null, editPosition = 2, settingsSeq = 0, settingsLoaded = false;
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
    // G26R2: mapping settings only in the map view; multi-select only in the list view.
    const settingsBtn=$('.sf-tool-actions [data-action="settings"]'), multiBtn=$('#table-select-toggle-btn');
    if(settingsBtn)settingsBtn.hidden=view!=='map';
    if(multiBtn)multiBtn.hidden=view!=='list';
    if(view!=='list'&&typeof tableSelectMode!=='undefined'&&tableSelectMode&&typeof exitTableSelectMode==='function')exitTableSelectMode();
  }
  function draw() {
    const mapped = new Set();
    $('.sf-table-layer').innerHTML = Array.from({length:22}, (_,i) => {
      const slot=i+1, id=slotId(slot), t=tableById(id), [x,y]=position(slot);
      if(t) mapped.add(Number(t.id));
      const canFit = !t || fitsPending(t);
      const count=t?effective(t):0;
      const caption=t?`${count}/${Number(t.capacity)}${count>=Number(t.capacity)?' 滿':''}`:slot===22?'未啟用':'未對應';
      return `<button type="button" class="sf-table ${slot===1?'sf-head':''} ${!t?'sf-unmapped':''} ${t&&count>=Number(t.capacity)?'sf-full':''} ${id&&Number(id)===selected?'sf-selected':''} ${!canFit?'sf-cannot-fit':''} ${id&&searchHits.has(Number(id))?'sf-hit':''}" style="left:${x}%;top:${y}%" data-slot="${slot}" aria-pressed="${Boolean(id&&Number(id)===selected)}" aria-label="${escape(label(slot)+(t?'，'+t.name+'，'+caption:'，'+caption))}" ${!t&&!IS_ADMIN?'disabled':''}><strong>${label(slot)}</strong><small>${caption}</small></button>`;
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
    panel.innerHTML=`<div class="sf-panel-head"><h3>${title?label(title):escape(t.name)}</h3>${IS_ADMIN&&typeof openRenameTable==='function'?'<button type="button" class="sf-edit-table" data-action="edit-table" aria-label="修改桌名與容量"><i class="ti ti-pencil" aria-hidden="true"></i>修改</button>':''}</div><div class="sf-sub">${escape(t.name)}${title?'':' · 尚未對應場地圖'}</div><div class="sf-load"><strong>${effective(t)}</strong><span>／${Number(t.capacity)} 位</span></div><div class="sf-sub">${head?'含新郎新娘固定座位':`嬰兒座椅 ${Number(t.baby_seats)} 張 · 可用 ${Math.max(0,Number(t.capacity)-effective(t))} 位`}</div><div class="sf-guest-list" aria-live="polite">讀取名單中…</div><div class="sf-actions">${((!head&&SF_CAN_SEAT)||IS_ADMIN)?`<button class="btn btn-primary" data-action="assign">${pendingGuest&&!head?'安排目前賓客':head?'指定主桌賓客':'加入賓客'}</button>`:''}</div>`;
    if(!fitsPending(t)){const b=panel.querySelector('[data-action="assign"]');if(b){b.disabled=true;b.textContent='座位不足，無法安排目前賓客';}}
    // G32：先用座位頁已預載的名單立即顯示（避免手機底部清單開啟後才長高造成跳動），再向伺服器更新
    const renderGuests=guests=>{panel.querySelector('.sf-guest-list').innerHTML=(head?'<div class="sf-guest">新郎、新娘 · 固定 2 位</div>':'')+(guests.length?guests.map(g=>`<div class="sf-guest"><div class="sf-guest-copy">${escape(g.name)}<small>${head?Number(g.head_table_count):seatableOf(g)} 人${!head&&Number(g.head_table_count)>0?' · 另 '+Number(g.head_table_count)+' 人在主桌':''}${!head&&g.baby_seat=='1'?' · 嬰兒座椅 '+Number(g.baby_seat_count)+' 張':''}${!head&&g.meal_pref==='vegetarian'?' · 素食':!head&&g.meal_pref==='mixed'?' · 素食 '+Number(g.veg_count)+' 人':''}</small></div>${(!head&&SF_CAN_SEAT)||IS_ADMIN?`<button data-action="remove" data-guest="${Number(g.id)}" data-head="${head?'1':'0'}" aria-label="移出${escape(g.name)}">移出</button>`:''}</div>`).join(''):'<p class="sf-sub">此桌尚無賓客</p>');};
    const cached=head?(typeof headGuestsCache!=='undefined'?headGuestsCache:null):(typeof tableGuestsCache!=='undefined'?tableGuestsCache[id]:null);
    if(Array.isArray(cached))renderGuests(cached);
    try {
      const guests=await request(head?'/wedding/api/seats.php?head_table_guests=1':'/wedding/api/seats.php?table_id='+id);
      if(sequence!==detailSeq||selected!==id)return;
      renderGuests(guests);
    } catch (_) {
      if(sequence===detailSeq)panel.querySelector('.sf-guest-list').innerHTML='<p role="alert" class="sf-sub">名單讀取失敗，請關閉後重新點選桌次。</p>';
    }
    $('.sf-sheet-body').scrollTop=bodyScroll;
    if(hadFocus&&dialog.open)$('.sf-sheet-close').focus({preventScroll:true});
  }
  async function showSettings(position = 2) {
    if(!IS_ADMIN)return;
    closeDetail();
    const sequence=++settingsSeq;
    activePosition=position;editingTable=null;settingsLoaded=false;draft={};
    $('.sf-picker-search').value='';$('.sf-draft-status').textContent='';
    settings.dataset.pane='form';
    settingsNav.querySelectorAll('button').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.settingsPane==='form')));
    settings.showModal();$('.sf-settings-fields').textContent='讀取配置與賓客名單中…';$('.sf-settings-error').textContent='';
    $('.sf-settings-map .sf-table-layer').replaceChildren();$('.sf-picker-current').textContent='';
    $('[data-action="save-settings"]').disabled=true;
    try {
      const [data,guests,currentTables]=await Promise.all([request('/wedding/api/seating_floorplan.php'),request('/wedding/api/seating_floorplan.php?catalog=1'),request('/wedding/api/seats.php')]);
      if(sequence!==settingsSeq||!settings.open)return;
      mapping=data.mapping||{};version=Number(data.version);mappingReady=true;
      catalog=guests;pickerTables=currentTables.filter(t=>Number(t.is_head_table)!==1);
      draft={};const used=new Set();
      for(const [slot,value] of Object.entries(mapping)){
        const id=Number(value),position=Number(slot);
        if(Number.isInteger(position)&&position>=2&&position<=22&&pickerTable(id)&&!used.has(id)){draft[position]=id;used.add(id);}
      }
      const head=currentTables.find(t=>Number(t.is_head_table)===1);if(head)draft[1]=Number(head.id);
      settingsLoaded=true;drawPicker();drawReference(activePosition);
      $('[data-action="save-settings"]').disabled=false;
    } catch(_){if(sequence!==settingsSeq||!settings.open)return;$('.sf-settings-fields').textContent='';$('.sf-settings-error').textContent='設定或名單讀取失敗，請取消後重試。';}
  }
  const pickerTable = id => pickerTables.find(t=>Number(t.id)===Number(id));
  const locationOf = id => Object.keys(draft).map(Number).find(s=>s>1&&Number(draft[s])===Number(id));
  function editMarkup(t,from) {
    return `<div class="sf-mapping-edit"><label>修改「${escape(t.name)}」的飯店位置<select class="sf-edit-position" aria-label="修改飯店位置">${Array.from({length:21},(_,i)=>{
      const slot=i+2,other=pickerTable(draft[slot]);
      return `<option value="${slot}" ${slot===editPosition?'selected':''}>飯店 ${label(slot)}${slot===from?'（目前位置）':other?'（'+escape(other.name)+'，將交換）':'（未對應）'}</option>`;
    }).join('')}</select></label><div class="sf-edit-summary" role="status"></div><div class="sf-actions"><button type="button" class="btn btn-primary" data-action="apply-mapping-edit">套用變更</button><button type="button" class="btn" data-action="cancel-mapping-edit">取消</button><button type="button" class="btn sf-unlink" data-action="unlink-mapping">解除對應</button></div></div>`;
  }
  function drawPicker() {
    const q=$('.sf-picker-search').value.trim().toLocaleLowerCase();
    const found=pickerTables.filter(t=>[t.name,...catalog.filter(g=>Number(g.table_id)===Number(t.id)).flatMap(g=>[g.name,g.rsvp_name,g.relation])].join(' ').toLocaleLowerCase().includes(q));
    // G26: a mapped position puts its table first; an unmapped position puts the not-yet-mapped tables first.
    // Within each group the original table order is kept.
    const pickedId=Number(draft[activePosition]);
    const pickedIndex=found.findIndex(t=>Number(t.id)===pickedId);
    if(pickedIndex>0)found.unshift(...found.splice(pickedIndex,1));
    else if(pickedIndex<0){const free=found.filter(t=>!locationOf(t.id));found.splice(0,found.length,...free,...found.filter(t=>locationOf(t.id)));}
    $('.sf-picker-current').textContent='選擇飯店 '+label(activePosition)+' 的賓客桌位';
    $('.sf-settings-fields').innerHTML=found.length?found.map(t=>{
      const guests=catalog.filter(g=>Number(g.table_id)===Number(t.id)),from=locationOf(t.id);
      const relations=[...new Set(guests.map(g=>g.relation).filter(Boolean))];
      return `<article class="sf-picker-card ${Number(draft[activePosition])===Number(t.id)?'sf-picked':''}" data-picker-card="${Number(t.id)}"><div class="sf-picker-card-heading"><strong>${escape(t.name)}${Number(t.id)===pickedId?`<span class="sf-picked-badge">目前對應 飯店 ${label(activePosition)}</span>`:''}</strong><span>${effective(t)}／${Number(t.capacity)} 位</span></div><div class="sf-sub">${escape(relations.slice(0,3).join('、')||'未設定關係')} · ${guests.length} 組賓客</div><div class="sf-picker-names">${guests.length?guests.slice(0,3).map(g=>escape(g.name)).join('、')+(guests.length>3?'…':''):'此桌尚無賓客'}</div>${guests.length?`<details><summary>展開名單與人數</summary>${guests.map(g=>`<div class="sf-picker-member"><span>${escape(g.name)}</span><span>${Number(g.seatable_headcount)} 人</span></div>`).join('')}</details>`:''}<div class="sf-picker-card-footer"><span>${from?'已對應飯店 '+label(from):'尚未對應場地位置'}</span><button type="button" class="btn btn-sm" ${from?`data-edit-mapping="${Number(t.id)}"`:`data-pick-mapping="${Number(t.id)}"`}>${from?'修改對應':'對應到 '+label(activePosition)}</button></div>${editingTable===Number(t.id)&&from?editMarkup(t,from):''}</article>`;
    }).join(''):'<p class="sf-sub">'+(pickerTables.length?'查無桌位或賓客。':'尚無可對應的一般桌位，請先在桌次清單新增。')+'</p>';
    updateEditSummary();
  }
  function updateEditSummary() {
    if(!editingTable)return;
    const t=pickerTable(editingTable),from=locationOf(editingTable),other=pickerTable(draft[editPosition]);
    $('.sf-edit-summary').innerHTML=from===editPosition?'目前位置未變更。':`<div>${escape(t.name)}：飯店 ${label(from)} → 飯店 ${label(editPosition)}</div>${other?`<div>${escape(other.name)}：飯店 ${label(editPosition)} → 飯店 ${label(from)}</div>`:''}`;
    const button=$('[data-action="apply-mapping-edit"]');button.disabled=from===editPosition;button.textContent=other&&from!==editPosition?'確認交換兩桌':'套用變更';
    $('.sf-mapping-edit').scrollIntoView({block:'nearest'});
  }
  function draftChanged(message) {
    editingTable=null;$('.sf-settings-error').textContent='';$('.sf-draft-status').textContent=message+'，尚未儲存。';drawPicker();drawReference(activePosition);
  }
  function drawReference(active) {
    $('.sf-settings-map .sf-table-layer').innerHTML=Array.from({length:22},(_,i)=>{
      const slot=i+1,t=slot===1?tables.find(t=>Number(t.is_head_table)===1):pickerTable(draft[slot]),[x,y]=position(slot);
      return `<button type="button" class="sf-table ${slot===1?'sf-head':''} ${!t?'sf-unmapped':''} ${slot===active?'sf-selected':''}" style="left:${x}%;top:${y}%" ${slot===1?'disabled':`data-reference-slot="${slot}"`} aria-label="${escape(label(slot)+(t?'，'+t.name:'，尚未對應'))}"><strong>${label(slot)}</strong><small>${slot===1?'固定':t?escape(t.name):'尚未對應'}</small></button>`;
    }).join('');
  }
  async function saveSettings() {
    if(submitting||!settingsLoaded)return;
    if(editingTable){$('.sf-settings-error').textContent='請先套用或取消卡片中的修改，再儲存全部對應。';$('.sf-mapping-edit').scrollIntoView({block:'nearest'});return;}
    const next={},used=new Set();
    for(const [slot,value] of Object.entries(draft)) {
      const id=Number(value);
      if(used.has(id)){$('.sf-settings-error').textContent='同一張系統桌位不能對應兩個位置。';return;}
      used.add(id);next[slot]=id;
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
    if(settings.contains(b)&&submitting)return;
    if(b.dataset.referenceSlot){if(!settingsLoaded)return;activePosition=Number(b.dataset.referenceSlot);editingTable=null;$('.sf-picker-search').value='';settings.dataset.pane='form';settingsNav.querySelectorAll('button').forEach(n=>n.setAttribute('aria-pressed',String(n.dataset.settingsPane==='form')));drawPicker();drawReference(activePosition);$('.sf-settings-fields').scrollTop=0;$('.sf-picker-search').focus({preventScroll:true});return;}
    if(b.dataset.editMapping){editingTable=Number(b.dataset.editMapping);editPosition=locationOf(editingTable);drawPicker();$('.sf-mapping-edit')?.scrollIntoView({block:'nearest'});$('.sf-edit-position')?.focus({preventScroll:true});return;}
    if(b.dataset.pickMapping){const id=Number(b.dataset.pickMapping);if(!pickerTable(id)||locationOf(id))return;draft[activePosition]=id;draftChanged('已更新飯店 '+label(activePosition)+' 的對應');return;}
    if(b.dataset.view){setView(b.dataset.view);return;}
    if(b.dataset.slot){const slot=Number(b.dataset.slot),id=slotId(slot);if(id)openTable(id,b);else if(IS_ADMIN)showSettings(slot);return;}
    if(b.dataset.table){openTable(Number(b.dataset.table),b);return;}
    switch(b.dataset.action){
      case 'close':closeDetail();break;
      case 'edit-table':{   // G34：場地圖明細直接修改桌名與容量（沿用桌次清單的修改視窗與 rename_table）
        const t=tableById(selected);if(!t||typeof openRenameTable!=='function')break;
        if(dialog.open){reopenAfterEdit=Number(t.id);dialog.close();}
        openRenameTable(Number(t.id),t.name,Number(t.capacity));break;
      }
      case 'settings':showSettings();break;
      case 'multi':if(typeof toggleTableSelectMode==='function')toggleTableSelectMode();break;
      case 'cancel-mapping-edit':editingTable=null;drawPicker();$('.sf-settings-error').textContent='';break;
      case 'apply-mapping-edit':{
        const from=locationOf(editingTable);if(!from||from===editPosition||editPosition<2||editPosition>22)return;
        const other=draft[editPosition];draft[editPosition]=editingTable;if(other)draft[from]=other;else delete draft[from];
        activePosition=editPosition;draftChanged(other?'已交換兩桌位置':'已修改對應位置');break;
      }
      case 'unlink-mapping':{const from=locationOf(editingTable);if(from)delete draft[from];draftChanged('已解除對應，賓客名單不變');break;}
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
  $('.sf-picker-search').addEventListener('input',()=>{if(!settingsLoaded||submitting)return;editingTable=null;drawPicker();});
  settings.addEventListener('change',e=>{if(e.target.matches('.sf-edit-position')&&!submitting){editPosition=Number(e.target.value);updateEditSummary();}});
  settings.addEventListener('close',()=>{++settingsSeq;settingsLoaded=false;catalog=[];pickerTables=[];draft={};editingTable=null;$('.sf-settings-fields').replaceChildren();});
  settings.addEventListener('cancel',e=>{if(submitting)e.preventDefault();});
  // G31（2026-11-30）：輸入即查的浮動下拉清單（不推擠版面）；顯示飯店桌號，場地圖同步標示有符合賓客的桌
  const searchInput=$('.sf-search input'), drop=$('.sf-drop');
  let searchTimer=null, searchItems=[], searchActive=-1;
  const slotOfTable=id=>{for(let s=1;s<=22;s++)if(Number(slotId(s))===Number(id))return s;return null;};
  const tablePill=(id,short)=>{const t=tableById(id);if(!t)return '';const s=slotOfTable(id),head=Number(t.is_head_table)===1;
    const main=head?'主桌':s?(short?label(s):'飯店 '+label(s)):escape(t.name);
    return `<button type="button" class="sf-pill${head?' sf-pill-head':''}" data-go="${Number(id)}">${main}${!head&&s&&!short?`<small>${escape(t.name)}</small>`:''}</button>`;};
  const markText=(text,q)=>{const t=String(text??''),i=t.toLocaleLowerCase().indexOf(q.toLocaleLowerCase());return i<0?escape(t):escape(t.slice(0,i))+'<mark>'+escape(t.slice(i,i+q.length))+'</mark>'+escape(t.slice(i+q.length));};
  function setHits(ids){searchHits=new Set(ids.map(Number));if(mappingReady)draw();}
  function closeDrop(){drop.hidden=true;drop.innerHTML='';searchActive=-1;searchInput.setAttribute('aria-expanded','false');if(searchHits.size)setHits([]);}   // G31R1：清單收起即取消搜尋標示，只留選取的桌
  function openDrop(html){drop.innerHTML=html;drop.hidden=false;searchInput.setAttribute('aria-expanded','true');}
  function setActive(i){const rows=[...drop.querySelectorAll('.sf-opt[data-first]')];if(!rows.length)return;searchActive=(i+rows.length)%rows.length;rows.forEach((r,k)=>{r.classList.toggle('sf-opt-active',k===searchActive);r.setAttribute('aria-selected',String(k===searchActive));});rows[searchActive].scrollIntoView({block:'nearest'});}
  // 前往某桌：場地圖檢視開啟桌次明細；桌次清單檢視展開並捲到該桌
  function goTable(id){
    closeDrop();searchInput.blur();id=Number(id);
    if(view==='list'){
      if(typeof expandedTables!=='undefined'&&!expandedTables.has(id)&&typeof toggleRow==='function')toggleRow(id);
      const row=document.querySelector(`#seating-list-view .table-row[data-id="${id}"]`)||document.querySelector(`.table-row[data-id="${id}"]`);
      if(row){row.scrollIntoView({block:'center',behavior:'smooth'});row.classList.add('sf-row-flash');setTimeout(()=>row.classList.remove('sf-row-flash'),1600);}
      return;
    }
    openTable(id,searchInput);
  }
  async function runSearch(){
    const q=searchInput.value.trim(),seq=++searchSeq;
    if(!q){closeDrop();setHits([]);return;}
    const m=q.match(/^(?:第)?(\d+)(?:\s*桌)?$/),slot=q==='主桌'?1:q==='備桌'?22:m?Number(m[1]):null;
    if(slot!==null){
      const id=slot>=1&&slot<=22?slotId(slot):null,t=tableById(id);
      setHits(id?[id]:[]);
      openDrop(t?`<div class="sf-opt sf-opt-jump" role="option" data-first="${Number(id)}"><span class="sf-opt-name">前往 飯店 ${label(slot)}<small>${escape(t.name)} · ${Number(t.guest_count)||0} 組賓客</small></span><span class="sf-pill">${effective(t)}／${Number(t.capacity)} 位</span></div>`:'<div class="sf-drop-empty">這個場地位置尚未對應系統桌位</div>');
      if(t)setActive(0);return;
    }
    if(!drop.innerHTML)openDrop('<div class="sf-drop-empty">搜尋中…</div>');
    let guests;
    try{guests=await request('/wedding/api/seating_floorplan.php?q='+encodeURIComponent(q));}catch(_){if(seq===searchSeq)openDrop('<div class="sf-drop-empty">搜尋失敗，請稍後再試</div>');return;}
    if(seq!==searchSeq)return;
    const head=tables.find(t=>Number(t.is_head_table)===1),hit=[];
    searchItems=guests.map(g=>{const ids=[];if(Number(g.head_table_count)>0&&head)ids.push(Number(head.id));
      if(Number(g.table_id)>0&&Number(g.headcount)-Number(g.head_table_count)>0&&tableById(g.table_id))ids.push(Number(g.table_id));
      ids.forEach(id=>hit.push(id));return {g,ids};});
    setHits(hit);
    if(!searchItems.length){openDrop('<div class="sf-drop-empty">查無賓客</div>');return;}
    const short=mobile.matches;
    const meta=guests.length>=40?'超過 40 位，請再輸入更多字':`找到 ${guests.length} 位`;
    openDrop(`<div class="sf-drop-meta"><span>${meta}</span><span class="sf-drop-keys">↑↓ 選擇・Enter 前往・Esc 關閉</span></div><div class="sf-drop-list">`+searchItems.map(({g,ids})=>{
      const first=ids.length?ids[ids.length-1]:null;   // 一般桌優先，只在主桌時前往主桌
      const sub=[g.rsvp_name&&g.rsvp_name!==g.name?'回覆：'+g.rsvp_name:'',g.relation||''].filter(Boolean).join(' · ');
      return `<div class="sf-opt${first?'':' sf-opt-none'}" role="option" aria-selected="false" ${first?`data-first="${first}"`:''}><span class="sf-opt-name">${markText(g.name,q)}${sub?`<small>${markText(sub,q)}</small>`:''}</span><span class="sf-opt-pills">${ids.length?ids.map(id=>tablePill(id,short)).join(''):'<span class="sf-pill sf-pill-none">尚未安排</span>'}</span></div>`;
    }).join('')+'</div>');
  }
  searchInput.addEventListener('input',()=>{clearTimeout(searchTimer);searchTimer=setTimeout(runSearch,250);});
  searchInput.addEventListener('focus',()=>{if(searchInput.value.trim()&&drop.hidden)runSearch();});
  searchInput.addEventListener('keydown',e=>{
    if(e.key==='ArrowDown'&&!drop.hidden){e.preventDefault();setActive(searchActive+1);}
    else if(e.key==='ArrowUp'&&!drop.hidden){e.preventDefault();setActive(searchActive-1);}
    else if(e.key==='Escape'&&!drop.hidden){e.preventDefault();closeDrop();}
  });
  $('.sf-search').addEventListener('submit',async e=>{
    e.preventDefault();clearTimeout(searchTimer);
    const rows=[...drop.querySelectorAll('.sf-opt[data-first]')];
    if(!drop.hidden&&rows.length){goTable((rows[searchActive]||rows[0]).dataset.first);return;}
    if(!searchInput.value.trim()){status('請輸入賓客姓名或飯店桌號。');return;}
    await runSearch();
    const r=[...drop.querySelectorAll('.sf-opt[data-first]')];
    if(r.length===1)goTable(r[0].dataset.first);
  });
  drop.addEventListener('mousedown',e=>e.preventDefault());   // 點清單時不讓輸入框先失焦
  drop.addEventListener('click',e=>{
    e.stopPropagation();
    const pill=e.target.closest('[data-go]');if(pill){goTable(pill.dataset.go);return;}
    const row=e.target.closest('.sf-opt[data-first]');if(row)goTable(row.dataset.first);
  });
  document.addEventListener('click',e=>{if(!drop.hidden&&!e.target.closest('.sf-search-wrap'))closeDrop();});
  dialog.addEventListener('close',()=>{if(dialog.open)return;$('#sf-detail-slot').append(panel);if(!document.querySelector('.modal-overlay.open')&&!settings.open)restoreFocus();});
  dialog.addEventListener('cancel',()=>{detailSeq++;});
  dialog.addEventListener('click',e=>{if(e.target===dialog){const r=dialog.getBoundingClientRect();if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)closeDetail();}});
  $('.sf-grip').addEventListener('pointerdown',e=>{suppressClick=false;swipe={y:e.clientY,id:e.pointerId};e.currentTarget.setPointerCapture(e.pointerId);});
  $('.sf-grip').addEventListener('pointerup',e=>{if(swipe&&swipe.id===e.pointerId){const d=e.clientY-swipe.y;suppressClick=Math.abs(d)>8;if(d>60)closeDetail();}swipe=null;});
  $('.sf-grip').addEventListener('pointercancel',()=>swipe=null);
  mobile.addEventListener('change',()=>{closeDetail();if(!mobile.matches&&selected)refreshDetail();});
  window.addEventListener('seats:updated',e=>{tables=e.detail;draw();
    // G34：修改桌名或容量後，明細同步更新；手機底部清單為了顯示修改視窗先關閉，儲存後重新開啟
    if(reopenAfterEdit&&tableById(reopenAfterEdit)){const id=reopenAfterEdit;reopenAfterEdit=null;openTable(id);}
    else if(selected&&tableById(selected))refreshDetail();});
  tables=lastTablesData;setView('map');draw();loadMapping();
})();
