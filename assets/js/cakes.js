/* G21: single cumulative receipt; server owns concurrency, audit identity and totals.
   G22: relation filters, batch overwrite with receipt confirmation drawer, relation default rules. */
window.CakeUI=(()=>{
 const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
 const canEdit=()=>typeof CAKE_CAN_EDIT!=='undefined'&&CAKE_CAN_EDIT;
 const qty=(n,receipt=false)=>n===null||n===undefined?(receipt?'未登記':'未設定'):Number(n)+' 盒';
 const closeButton='<button type="button" class="btn" data-cake-close>關閉</button>';
 const emptyFilters=()=>({side:'',relation:'',status:''});
 let manager=false,view=null,dialog=null,context=null,seq=0,rows=[],options=[],stats={},filters=emptyFilters(),draftQuery='',draft=null,drawer=null;
 async function request(url,body){const res=await fetch(url,body?{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},body:JSON.stringify(body)}:{cache:'no-store'});if(res.status===401){location.href='/wedding/login.php';throw Error('登入已失效')}const d=await res.json();if(!d.ok)throw Error(d.error||'操作失敗');return d.data;}
 function announce(){try{localStorage.setItem('wedding-cakes-refresh',String(Date.now()));}catch(e){}}
 // G22: the page behind an open dialog must not scroll (same approach as guests-ui.js).
 let lockedOverflow=null;
 function lockPage(){const c=document.querySelector('.cake-content');if(c&&lockedOverflow===null){lockedOverflow=c.style.overflow;c.style.overflow='hidden';}}
 function unlockPage(){const c=document.querySelector('.cake-content');if(c&&lockedOverflow!==null){c.style.overflow=lockedOverflow;lockedOverflow=null;}}
 function open(title,body,actions=closeButton,wide=false){if(view){view.open(title,body,actions);return;}drawerHide();dialog.classList.toggle('cake-dialog-wide',!!wide);document.getElementById('cake-dialog-title').textContent=title;document.getElementById('cake-dialog-body').innerHTML=body;document.getElementById('cake-dialog-actions').innerHTML=actions;if(!dialog.open){dialog.showModal();if(manager)lockPage();}document.getElementById('cake-dialog-title').focus();}
 function close(){dialog.close();}
 function err(message){const e=dialog.querySelector('[data-cake-error]');if(e)e.textContent=message;else alert(message);}
 const errorBox='<div class="cake-error" role="alert" data-cake-error></div>';
 // G22R2: check-in records the receipt; the quantity is prefilled from the planned boxes and the
 // correction note only appears once the entered quantity differs from the planned boxes.
 function box(g,prefix){const planned=g.planned_boxes===null||g.planned_boxes===undefined?'':String(Number(g.planned_boxes)),value=g.received_boxes===null||g.received_boxes===undefined?planned:String(Number(g.received_boxes));
  return '<div class="cake-box"><div class="cake-box-row"><span>應發放喜餅</span><strong>'+esc(qty(g.planned_boxes))+'</strong></div><div class="cake-box-row"><label>實際領取 <input id="'+prefix+'-quantity" type="number" min="0" max="2147483647" step="1" inputmode="numeric" placeholder="請填盒數" aria-label="實際領取數量" data-cake-compare="'+planned+'" data-cake-reason-for="'+prefix+'-reason-wrap" value="'+value+'">盒</label></div><label class="cake-reason" id="'+prefix+'-reason-wrap"'+(planned!==''&&value!==planned?'':' hidden')+'>領取數量修正說明(選填)<input id="'+prefix+'-reason" type="text" maxlength="200"></label></div>';}
 function syncReason(input){const wrap=document.getElementById(input.dataset.cakeReasonFor);if(!wrap)return;const cmp=input.dataset.cakeCompare,show=cmp!==''&&input.value.trim()!==cmp;wrap.hidden=!show;if(!show){const r=wrap.querySelector('input');if(r)r.value='';}}
 document.addEventListener('input',e=>{if(e.target&&e.target.dataset&&e.target.dataset.cakeReasonFor)syncReason(e.target);});
 function logValue(v,key){try{v=JSON.parse(v)}catch(e){}if(key==='extra_info')return esc(v??'');if(key==='extra_delete')return v===null?'已刪除':esc((v.name||'')+(v.role?'（'+v.role+'）':'')+'：設定 '+qty(v.planned)+'、實領 '+qty(v.received,true));return key==='note'?esc(v||'空白'):v===null?(key==='receive'?'未登記':key==='rule'?'未設定（沿用上一層）':'未設定'):esc(v)+' 盒';}
 const labels={stock:'喜餅總數',plan:'設定發放',receive:'實際領取',note:'喜餅備註',rule:'預設盒數',extra_info:'名單資料',extra_delete:'刪除手動加入'},sources={extra:'手動加入',default:'系統預設',cakes:'喜餅管理',batch:'批次修改',scan:'報到登記',checkin:'現場報到更正',cakes_fix:'喜餅管理更正',cakes_receive:'喜餅頁登記',guests:'新增賓客',import:'匯入賓客',undo:'取消報到'};
 // G27：總數與預設發放數量的修改紀錄合併為一個視窗，以分頁切換；切到該分頁時才讀取，同一次開啟內重複切換不重讀
 const historySources={stock:'/wedding/api/cakes.php?stock_history=1',rule:'/wedding/api/cakes.php?rule_history=1'};
 let historyCache={},historySeq=0;
 function historyTabs(kind){return '<div class="cake-history-tabs" role="tablist" aria-label="修改紀錄類別">'+[['stock','總數修改'],['rule','預設發放數量修改']].map(([k,t])=>'<button type="button" role="tab" aria-selected="'+(k===kind)+'" data-cake-history-tab="'+k+'">'+t+'</button>').join('')+'</div>';}
 function historyDialog(kind){historyCache={};open('修改紀錄',historyTabs(kind)+'<div id="cake-history-list"></div>');historyTab(kind);}
 async function historyTab(kind){
  if(!historySources[kind])return;
  document.querySelectorAll('[data-cake-history-tab]').forEach(t=>t.setAttribute('aria-selected',String(t.dataset.cakeHistoryTab===kind)));
  const box=document.getElementById('cake-history-list');if(!box)return;
  if(historyCache[kind]){box.innerHTML=history(historyCache[kind]);return;}
  const seq=++historySeq;box.innerHTML='<div class="cake-dim">讀取中…</div>';
  try{const logs=await request(historySources[kind]);historyCache[kind]=logs;if(seq===historySeq&&document.getElementById('cake-history-list'))document.getElementById('cake-history-list').innerHTML=history(logs);}
  catch(e){if(seq===historySeq&&document.getElementById('cake-history-list'))document.getElementById('cake-history-list').innerHTML='<div class="admin-inline-error">'+esc(e.message)+'</div>';}
 }
 // G33：桌次顯示。後端提供 seat_label（主桌／飯店桌號，以「＋」連接）與 seat_pending（仍有人數未排一般桌）；舊資料退回系統桌名
 function seatText(g){if(g.seat_label===undefined)return g.table_name||'待分配';return (g.seat_label||'')+(g.seat_pending?(g.seat_label?'＋':'')+'待分配':'')||'—';}
 function seatHtml(g){
  if(g.seat_label===undefined)return g.table_name?esc(g.table_name):'<button class="btn-unassigned" onclick="goAssignSeat('+Number(g.id)+')">待分配</button>';
  const parts=(g.seat_label?String(g.seat_label).split('＋'):[]).map(p=>'<span class="ci-seat'+(p==='主桌'?' ci-seat-head':'')+'">'+esc(p)+'</span>');
  if(g.seat_pending)parts.push('<button class="btn-unassigned" onclick="goAssignSeat('+Number(g.id)+')">待分配</button>');
  return parts.join('')||'—';
 }
 function history(logs){return logs.length?'<ol class="cake-audit">'+logs.map(l=>'<li><small>'+esc(l.created_at)+' · '+esc(l.actor_name)+' · '+esc(sources[l.source]||l.source)+'</small><div>'+esc(labels[l.action]||l.action)+'：'+logValue(l.old_value,l.action)+' → '+logValue(l.new_value,l.action)+'</div>'+(l.reason?'<div>'+esc(l.reason)+'</div>':'')+'</li>').join('')+'</ol>':'<div class="cake-dim">尚無修改紀錄</div>';}
 function matches(g,f){return (!f.side||g._side===f.side)&&(!f.relation||g._relation===f.relation)&&(!f.status||(f.status==='unset'?!g.archived&&g.planned_boxes===null:f.status==='zero'?g.planned_boxes===0:Number(g.planned_boxes)>0));}
 function visible(){return rows.filter(g=>matches(g,filters)&&(!draftQuery||g.name.includes(draftQuery)));}
 function relationLabel(g){return g.relation||'未分類';}
 async function load(){const ticket=++seq;try{const d=await request('/wedding/api/cakes.php');if(ticket!==seq)return;rows=d.rows;options=d.options;stats=d.stats;if(!options.some(o=>o.id===filters.side))filters=emptyFilters();render();document.getElementById('cake-error').textContent='';}catch(e){if(ticket===seq)document.getElementById('cake-error').textContent=e.message;}}
 // Filter selects come from admin_list_options (the relation settings), shared with guests, gifts and check-in.
 function filterSelects(f,prefix){const side=options.find(o=>o.id===f.side),kids=side?side.children:[];
  return '<label class="cake-filter-field">跟誰有關<select id="'+prefix+'-side"><option value="">全部</option>'+options.map(o=>'<option value="'+esc(o.id)+'"'+(o.id===f.side?' selected':'')+'>'+esc(o.label)+'</option>').join('')+'</select></label>'
  +'<label class="cake-filter-field">關係類別<select id="'+prefix+'-relation"'+(kids.length?'':' disabled')+'><option value="">'+(side?(kids.length?'全部'+esc(side.label):'沒有子分類'):'請先選跟誰有關')+'</option>'+kids.map(c=>'<option value="'+esc(c.id)+'"'+(c.id===f.relation?' selected':'')+'>'+esc(c.label)+'</option>').join('')+'</select></label>'
  +'<label class="cake-filter-field">數量設定<select id="'+prefix+'-state">'+[['','全部'],['unset','未設定'],['positive','需要發放'],['zero','不發放（0 盒）']].map(([v,t])=>'<option value="'+v+'"'+(v===f.status?' selected':'')+'>'+t+'</option>').join('')+'</select></label>';}
 function renderFilters(){const bar=document.getElementById('cake-filterbar');bar.innerHTML=filterSelects(filters,'cake-bar')+'<button type="button" class="btn btn-sm" data-cake-clear>清除</button>';
  const n=[filters.side,filters.relation,filters.status].filter(Boolean).length;document.getElementById('cake-filter-button').textContent='篩選'+(n?'・'+n:'');}
 function render(){
  // G22R1: every figure on one line as "x組 y盒"; negatives in red.
  const u=t=>'<small>'+t+'</small>',gb=(g,b)=>g+u('組')+' '+b+u('盒'),stat=(label,html,neg)=>'<div class="cake-stat'+(neg?' is-negative':'')+'"><span>'+label+'</span><strong>'+html+'</strong></div>';
  document.getElementById('cake-plan-stats').innerHTML=stat('喜餅總數',stats.total_boxes+u('盒'))+stat('已設定',gb(stats.groups_set,stats.planned_boxes))+stat('尚未設定',stats.groups_unset+u('組'))+stat('預計剩餘',stats.expected_remaining+u('盒'),stats.expected_remaining<0);
  document.getElementById('cake-actual-stats').innerHTML=stat('應發放總數',gb(stats.issue_groups,stats.issue_boxes))+stat('實際已領取',gb(stats.received_groups,stats.received_boxes))+stat('尚未領取',gb(stats.unreceived_groups,stats.unreceived_boxes))+stat('剩餘總數',stats.remaining_total+u('盒'),stats.remaining_total<0);
  const warning=document.getElementById('cake-warning'),warn=[];if(stats.remaining_boxes<0)warn.push('實領登記超出喜餅總數，請核對總數與領取紀錄。');else if(stats.remaining_total<0)warn.push('依目前設定發完後喜餅會不足 '+(-stats.remaining_total)+' 盒，請核對備餅數量。');if(stats.expected_remaining<0)warn.push('預計發放超出喜餅總數，請核對備餅數量。');warning.hidden=!warn.length;warning.textContent=warn.join(' ');
  renderFilters();
  const list=visible();document.getElementById('cake-rows').innerHTML=list.map(g=>'<tr><td>'+esc(g.name)+(g.archived?'<small class="cake-dim">（名單已移除）</small>':'')+(g.extra?'<span class="cake-extra-tag">手動加入</span>':'')+'<span class="cake-mobile-relation">'+esc(relationLabel(g))+'</span></td><td class="cake-relation">'+esc(relationLabel(g))+'</td><td>'+(g.planned_boxes===null?'<span class="cake-unset">未設定</span>':qty(g.planned_boxes))+'</td><td>'+(canEdit()&&g.received_boxes===null&&(g.extra||!g.archived)?'<button type="button" class="btn btn-sm btn-primary cake-receive-inline" '+(g.extra?'data-cake-extra-receive':'data-cake-receive-first')+'="'+g.id+'">登記領取</button>':qty(g.received_boxes,true))+'</td><td class="cake-note"><span>'+esc(g.cake_note||'—')+'</span></td><td><div class="cake-actions"><button type="button" class="btn btn-sm" data-cake-detail="'+g.id+'">詳細</button>'+(canEdit()&&!g.archived?'<button type="button" class="btn btn-sm cake-desktop-action" data-cake-plan-edit="'+g.id+'">編輯</button>'+'<button type="button" class="btn btn-sm cake-mobile-action" data-cake-more="'+g.id+'" aria-label="'+esc(g.name)+'更多操作">⋯</button>':'')+'</div></td></tr>').join('')||'<tr><td colspan="6" class="cake-empty">沒有符合條件的賓客</td></tr>';
  const active=!!(filters.side||filters.relation||filters.status||draftQuery),s=document.getElementById('cake-summary');s.hidden=!active;const planned=list.reduce((n,g)=>n+Number(g.planned_boxes||0),0),received=list.reduce((n,g)=>n+Number(g.received_boxes||0),0),editable=list.filter(g=>!g.archived&&!g.extra).length;
  s.innerHTML='<div><small>篩選結果 · '+list.length+' 組</small><strong>設定 '+planned+' 盒 · 實領 '+received+' 盒</strong></div><div class="cake-summary-actions">'+(canEdit()&&editable?'<button type="button" class="btn btn-sm btn-primary" data-cake-batch>批次修改這 '+editable+' 組</button>':'')+'<button type="button" class="btn btn-sm" data-cake-clear>清除篩選</button></div>';document.getElementById('cake-footer').textContent=list.length+' 組紀錄 · 上方統計為全部名單';
 }
 async function detail(id){try{const d=await request('/wedding/api/cakes.php?detail='+id),g=d.guest;context=g;const pairs=[g.extra?['身分',(g.role||'—')+'（手動加入，非賓客）']:['關係',g.relation||'未分類'],...(view?[['桌次',seatText(g)],['報到時間',g.checked_in_at||'—']]:[]),['設定發放',qty(g.planned_boxes)],['實際領取',qty(g.received_boxes,true)],['喜餅備註',g.cake_note||'—']];open(g.name,'<div class="cake-detail-grid">'+pairs.map(([k,v])=>'<div><small>'+k+'</small><span>'+esc(v)+'</span></div>').join('')+'</div><h4 class="cake-history-heading">設定與修改紀錄</h4>'+history(d.logs),closeButton+(view&&g.checked_in===1&&(canEdit()||g.received_boxes===null)?'<button type="button" class="btn btn-primary" data-cake-receive-edit="'+g.id+'">修改領取數量</button>':''));}catch(e){alert(e.message);}}
 // G22R2: manual check-in opens the same cake confirmation (prefilled) before the guest is checked in.
 let manualAfter=null;
 async function manualCheckin(id,after){manualAfter=after||null;try{const d=await request('/wedding/api/cakes.php?detail='+id);context=d.guest;
  if(context.checked_in===1){alert('此賓客已完成報到');if(view)await view.load();if(manualAfter)manualAfter();return;}
  open(context.name,'<div class="cake-dim">'+esc(context.relation||'未分類')+' · 桌次 '+esc(seatText(context))+'</div>'+box(context,'cake-manual')+errorBox,'<button type="button" class="btn" data-cake-close>取消</button><button type="button" class="btn btn-primary" data-cake-manual-save>確認報到</button>');}catch(e){alert(e.message);}}
 async function manualSave(b){const input=document.getElementById('cake-manual-quantity');if(!input.reportValidity()||input.value.trim()===''){err('請填實際領取盒數。');return;}
  b.disabled=true;try{await request('/wedding/api/checkin.php',{action:'cake_checkin',id:context.id,version:context.version,received_boxes:input.value.trim(),reason:document.getElementById('cake-manual-reason').value});close();announce();if(view)await view.load();if(manualAfter)manualAfter();}catch(e){err(e.message);}finally{b.disabled=false;}}
 async function receiveEdit(id){try{const d=await request('/wedding/api/cakes.php?detail='+id);context=d.guest;open(context.name,box(context,'cake-edit')+errorBox,'<button type="button" class="btn" data-cake-close>取消</button><button type="button" class="btn btn-primary" data-cake-receive-save>儲存領取數量</button>');}catch(e){alert(e.message);}}
 function planInline(){const el=document.getElementById('cake-plan-receipt');if(!el||!context)return;const g=rows.find(r=>r.id===context.id)||context;
  el.innerHTML=g.received_boxes===null?(g.archived?'':'<div class="cake-receipt-note"><div>尚未領取<small>可在此直接登記，不會變更報到狀態</small></div><button type="button" class="btn btn-sm btn-primary" data-cake-receive-first="'+g.id+'">登記領取</button></div>'):'<div class="cake-receipt-note"><div>現場報到已領取 <strong>'+esc(qty(g.received_boxes,true))+'</strong><small>修改設定發放不會變動實際領取</small></div><button type="button" class="btn btn-sm btn-primary" data-cake-receipts>查看領取紀錄</button></div>';}
 async function planEdit(id){if(id<0)return extraDialog(rows.find(r=>r.id===id));try{const d=await request('/wedding/api/cakes.php?detail='+id);context={...d.guest,kind:'plan'};open(context.name,'<div id="cake-plan-receipt"></div><label>設定發放盒數<input id="cake-plan-input" type="number" min="0" max="2147483647" step="1" inputmode="numeric" value="'+(context.planned_boxes===null?'':context.planned_boxes)+'"></label><div class="cake-dim">留白＝未設定；0＝不發放</div><label>喜餅備註<textarea id="cake-note-input" maxlength="200">'+esc(context.cake_note)+'</textarea></label>'+errorBox,'<button type="button" class="btn" data-cake-close>取消</button><button type="button" class="btn btn-primary" data-cake-plan-save>儲存設定</button>');planInline();}catch(e){alert(e.message);}}
 function filtersDialog(){draft={...filters};open('篩選喜餅名單','<div id="cake-filter-draft">'+filterSelects(draft,'cake-draft')+'</div>','<button type="button" class="btn" data-cake-draft-clear>清除</button><button type="button" class="btn" data-cake-close>取消</button><button type="button" class="btn btn-primary" data-cake-filter-save>套用篩選</button>');}
 function stockDialog(){context={...stats};open('喜餅總數','<label>喜餅總數<input id="cake-stock-input" type="number" min="0" max="2147483647" step="1" required value="'+stats.total_boxes+'"></label><label>修改說明（選填）<input id="cake-stock-reason" maxlength="200"></label>'+errorBox,'<button type="button" class="btn" data-cake-close>取消</button><button type="button" class="btn btn-primary" data-cake-stock-save>儲存總數</button>');}
 // ---------- G22 batch ----------
 function describeFilters(){const p=[],side=options.find(o=>o.id===filters.side);if(side)p.push('跟誰有關：'+side.label);if(side&&filters.relation){const c=side.children.find(c=>c.id===filters.relation);if(c)p.push('關係類別：'+c.label);}if(filters.status)p.push('數量：'+{unset:'未設定',positive:'需要發放',zero:'不發放'}[filters.status]);if(draftQuery)p.push('姓名含「'+draftQuery+'」');return p.join('、')||'全部名單';}
 function batchDialog(){const ids=visible().filter(g=>!g.archived&&!g.extra).map(g=>g.id);if(!ids.length)return;context={kind:'batch',ids,mode:'overwrite',checked:new Set(),recIds:[],n:NaN};
  open('批次修改盒數','<div class="cake-batch-target"><strong>對象：目前篩選結果 '+ids.length+' 組</strong><small>'+esc(describeFilters())+'</small></div>'
  +'<label class="cake-radio is-on" data-cake-mode="overwrite"><input type="radio" name="cake-batch-mode" checked><span><strong>覆寫目前名單全部</strong><small>不論原本設定幾盒，都改成下方數量</small></span></label>'
  +'<label class="cake-radio" data-cake-mode="fill"><input type="radio" name="cake-batch-mode"><span><strong>只補未設定</strong><small>已有設定（含 0 盒）者保留不動</small></span></label>'
  +'<label>每組發放盒數<input id="cake-batch-input" type="number" min="0" max="2147483647" step="1" inputmode="numeric" required value="1"></label>'
  +'<label>批次說明（選填，寫入每組修改紀錄）<input id="cake-batch-reason" maxlength="100" placeholder="例：男方依禮俗不發喜餅"></label><div id="cake-batch-preview"></div>'+errorBox,
  '<button type="button" class="btn" data-cake-close>取消</button><button type="button" class="btn btn-primary" id="cake-batch-save" data-cake-batch-save disabled>確認修改</button>',true);batchPreview();}
 function batchPreview(){if(!context||context.kind!=='batch')return;const input=document.getElementById('cake-batch-input');if(!input)return;const v=input.value.trim(),n=/^(0|[1-9][0-9]*)$/.test(v)?Number(v):NaN,ok=Number.isInteger(n)&&n<=2147483647;context.n=n;
  const list=context.ids.map(id=>rows.find(r=>r.id===id)).filter(Boolean),target=list.filter(g=>context.mode==='overwrite'||g.planned_boxes===null),change=ok?target.filter(g=>g.planned_boxes!==n):[];
  context.change=change.map(g=>g.id);context.recIds=change.filter(g=>g.received_boxes!==null).map(g=>g.id);
  const out=document.getElementById('cake-batch-preview'),btn=document.getElementById('cake-batch-save');
  if(!ok){out.innerHTML='<div class="cake-batch-warn">請輸入 0 以上的整數。</div>';btn.disabled=true;btn.textContent='確認修改';return;}
  const dist={};change.forEach(g=>{const k=qty(g.planned_boxes)+' → '+n+' 盒';dist[k]=(dist[k]||0)+1;});const delta=change.reduce((a,g)=>a+n-Number(g.planned_boxes||0),0);
  let h='<div class="cake-batch-preview"><strong>將修改 '+change.length+' 組</strong>（不變動 '+(list.length-change.length)+' 組）<ul>'+(Object.entries(dist).map(([k,c])=>'<li>'+esc(k)+'：'+c+' 組</li>').join('')||'<li>沒有需要變更的賓客</li>')+'</ul><small>預計剩餘：'+stats.expected_remaining+' → '+(stats.expected_remaining-delta)+' 盒</small></div>';
  const need=context.recIds.length,done=context.recIds.filter(id=>context.checked.has(id)).length;
  if(need)h+='<div class="cake-batch-warn"><div>其中 <strong>'+need+' 組</strong>在現場報到已有實際領取紀錄：'+context.recIds.map(id=>{const g=rows.find(r=>r.id===id);return esc(g.name)+(g.received_boxes>0?'（已領 '+g.received_boxes+' 盒）':'（已更正為 0 盒）');}).join('、')+'。</div><div>批次只改「設定發放」。<strong>每組都按「儲存修正」確認後才能送出批次</strong>：數量正確就直接按，有誤先改數字再按。</div><div class="cake-batch-warn-actions"><button type="button" class="btn btn-sm btn-primary" data-cake-receipts>查看領取紀錄</button><small>已確認 '+done+' / '+need+' 組</small></div></div>';
  out.innerHTML=h;btn.disabled=!change.length||done<need;btn.textContent=!change.length?'確認修改':done<need?'請先確認領取紀錄（'+done+' / '+need+'）':'確認修改 '+change.length+' 組';}
 async function batchSave(b){const items=context.change.map(id=>{const g=rows.find(r=>r.id===id);return {id,version:g.version,confirmed:context.checked.has(id)};});
  b.disabled=true;try{await request('/wedding/api/cakes.php',{action:'batch',mode:context.mode,items,planned_boxes:String(context.n),reason:document.getElementById('cake-batch-reason').value});close();announce();await load();}catch(e){err(e.message);await load();batchPreview();}}
 // ---------- G22 receipt drawer (opens to the right of the current dialog) ----------
 function drawerHide(){const d=document.getElementById('cake-drawer');if(!d)return;dialog.classList.remove('cake-drawer-on');d.hidden=true;drawer=null;}
 async function drawerShow(){const ids=context.kind==='batch'?context.recIds:[context.rowId??context.id];if(!ids.length)return;drawer={ids,logs:{}};
  try{await Promise.all(ids.map(async id=>{const d=await request('/wedding/api/cakes.php?detail='+id);drawer.logs[id]=d.logs.filter(l=>l.action==='receive');}));}catch(e){err(e.message);drawer=null;return;}
  drawerRender();const d=document.getElementById('cake-drawer');d.hidden=false;requestAnimationFrame(()=>requestAnimationFrame(()=>dialog.classList.add('cake-drawer-on')));}
 function drawerRender(msg){if(!drawer)return;const single=context.kind!=='batch';
  document.getElementById('cake-drawer-inner').innerHTML='<div class="cake-drawer-head"><div><strong>領取紀錄</strong><small id="cake-drawer-msg">'+esc(msg||(single?(context.kind==='extra'?'手動加入領取紀錄':'現場報到發放紀錄')+' · 修正後喜餅統計立即更新':'批次對象中已有實際領取的 '+drawer.ids.length+' 組 · 修正後喜餅統計立即更新'))+'</small></div><button type="button" class="btn btn-sm" data-cake-drawer-close aria-label="收合領取紀錄">✕</button></div><div class="cake-drawer-body">'
  +drawer.ids.map(id=>{const g=rows.find(r=>r.id===id);if(!g)return '';const ok=!single&&context.checked.has(id);
   return '<div class="cake-receipt-card'+(ok?' is-ok':'')+'"><div class="cake-receipt-name"><strong>'+esc(g.name)+'</strong>'+(ok?'<span class="cake-ok">已確認</span>':'')+'<small>'+(g.extra?esc((g.role?g.role+' · ':'')+'手動加入（非賓客）'):esc(relationLabel(g))+' · 報到 '+esc(g.checked_in_at||'—'))+'</small></div>'
   +'<div class="cake-receipt-grid"><div><small>設定發放</small><span>'+esc(qty(g.planned_boxes))+(single?'':' → 批次後 <strong>'+(Number.isInteger(context.n)?context.n+' 盒':'—')+'</strong>')+'</span></div><div><small>實際領取（目前）</small><strong>'+esc(qty(g.received_boxes,true))+'</strong></div></div>'
   +'<label>實際領取<input type="number" min="0" max="2147483647" step="1" inputmode="numeric" id="cake-fix-'+id+'" data-cake-compare="'+Number(g.received_boxes)+'" data-cake-reason-for="cake-fix-reason-wrap-'+id+'" value="'+Number(g.received_boxes)+'"></label><label id="cake-fix-reason-wrap-'+id+'" hidden>領取數量修正說明(選填)<input maxlength="200" id="cake-fix-reason-'+id+'" placeholder="例：誤登，實際未領"></label><div class="cake-error" role="alert" id="cake-fix-error-'+id+'"></div>'
   +'<div class="cake-receipt-actions"><button type="button" class="btn btn-sm btn-primary" data-cake-fix="'+id+'">儲存修正</button></div>'
   +'<details class="cake-receipt-log"'+(single?' open':'')+'><summary>領取紀錄（'+(drawer.logs[id]||[]).length+' 筆）</summary>'+history(drawer.logs[id]||[])+'</details></div>';}).join('')
  +'</div><div class="cake-drawer-foot"><button type="button" class="btn btn-primary" data-cake-drawer-close>'+(single?'收合':'收合，回到批次修改')+'</button></div>';}
 async function fixSave(id,b){const g=rows.find(r=>r.id===id),input=document.getElementById('cake-fix-'+id),errEl=document.getElementById('cake-fix-error-'+id),v=input.value.trim();
  if(!/^(0|[1-9][0-9]*)$/.test(v)){errEl.textContent='請輸入 0 以上的整數；0＝確認未領。';return;}
  if(Number(v)===g.received_boxes){if(context.kind==='batch'){context.checked.add(id);batchPreview();}drawerRender('「'+g.name+'」數量未變更，已確認（不新增修改紀錄）');return;}
  const fixReason=document.getElementById('cake-fix-reason-'+id).value;
  b.disabled=true;try{await request('/wedding/api/cakes.php',id<0?{action:'extra_receive',id:-id,version:g.version,received_boxes:v,reason:fixReason}:{action:'receive_fix',id,version:g.version,received_boxes:v,reason:fixReason});announce();await load();
   const d=await request('/wedding/api/cakes.php?detail='+id);drawer.logs[id]=d.logs.filter(l=>l.action==='receive');
   if(context.kind==='batch'){context.checked.add(id);batchPreview();}else if(context.kind==='extra')extraInline();else planInline();drawerRender('已更新「'+g.name+'」實際領取為 '+v+' 盒，實際已領取與剩餘總數已重新計算');}
  catch(e){errEl.textContent=e.message;await load();drawerRender();}finally{b.disabled=false;}}
 // ---------- G22 relation default rules ----------
 async function rulesDialog(){try{const d=await request('/wedding/api/cakes.php?rules=1');context={kind:'rules',tree:d.tree,before:d.snapshot,draft:{}};
   d.tree.forEach(t=>{context.draft[t.id]=t.boxes===null?'':String(t.boxes);t.children.forEach(c=>{context.draft[c.id]=c.boxes===null?'':String(c.boxes);});});
   const cell=(id)=>'<input type="number" min="0" max="2147483647" step="1" inputmode="numeric" data-cake-rule="'+esc(id)+'" value="'+esc(context.draft[id])+'" placeholder="—" aria-label="預設盒數"'+(canEdit()?'':' disabled')+'>';
   open('預設發放數量','<div class="cake-dim cake-rule-intro">清單直接讀取系統「關係設定」。新增賓客時依所選關係自動帶入盒數（新增視窗仍可手動改）。留白＝沿用上一層；第一層也留白＝系統預設 1 盒。<strong>只影響之後新增的賓客</strong>，既有名單請篩選後用「批次修改」。</div>'
   +'<table class="cake-rule-table"><thead><tr><th>關係</th><th>預設盒數</th><th>實際套用</th></tr></thead><tbody>'+d.tree.map(t=>'<tr class="is-top"><td>'+esc(t.label)+'</td><td>'+cell(t.id)+'</td><td data-cake-rule-eff="'+esc(t.id)+'"></td></tr>'+t.children.map(c=>'<tr><td class="is-child">'+esc(c.label)+'</td><td>'+cell(c.id)+'</td><td data-cake-rule-eff="'+esc(c.id)+'"></td></tr>').join('')).join('')+'</tbody></table>'+errorBox,
   '<button type="button" class="btn" data-cake-close>'+(canEdit()?'取消':'關閉')+'</button>'+(canEdit()?'<button type="button" class="btn btn-primary" data-cake-rules-save>儲存規則</button>':''),true);rulesEffective();}catch(e){alert(e.message);}}
 function rulesEffective(){const dr=context.draft,val=id=>/^(0|[1-9][0-9]*)$/.test(String(dr[id]??'').trim())?Number(dr[id]):null;
  context.tree.forEach(t=>{const top=val(t.id),topEff=top!==null?[top,'本層']:[1,'系統預設'];
   const set=(id,[n,from])=>{const el=dialog.querySelector('[data-cake-rule-eff="'+id+'"]');if(el)el.textContent=n+' 盒（'+from+'）';};
   set(t.id,topEff);t.children.forEach(c=>{const own=val(c.id);set(c.id,own!==null?[own,'本層']:top!==null?[top,'沿用'+t.label]:[1,'系統預設']);});});}
 async function rulesSave(b){const rules={};for(const [id,v] of Object.entries(context.draft)){const t=String(v).trim();if(t!==''&&!/^(0|[1-9][0-9]*)$/.test(t)){err('預設盒數請輸入 0 以上的整數，或留白沿用上一層。');return;}rules[id]=t;}
  b.disabled=true;try{const d=await request('/wedding/api/cakes.php',{action:'rules',rules,before:context.before});close();announce();alert(d.changed?'已儲存 '+d.changed+' 項關係預設盒數，之後新增的賓客會套用；既有賓客盒數未變動。':'規則沒有變更。');}catch(e){err(e.message);}finally{b.disabled=false;}}
 // ---------- G23 manually added (non-guest) recipients ----------
 const roleChips=['主持人','攝影師','新秘','廠商'];
 // G23R3: once registered, the receipt is corrected from the edit dialog (same flow as checked-in guests), not from the list figure.
 function extraInline(){const el=document.getElementById('cake-extra-receipt');if(!el||!context||!context.rowId)return;const g=rows.find(r=>r.id===context.rowId);if(!g)return;context.version=g.version;
  el.innerHTML=g.received_boxes===null?'':'<div class="cake-receipt-note"><div>已領取 <strong>'+esc(qty(g.received_boxes,true))+'</strong><small>修改設定發放不會變動實際領取</small></div><button type="button" class="btn btn-sm btn-primary" data-cake-receipts>查看領取紀錄</button></div>';}
 function extraDialog(g){const edit=!!g;context={kind:'extra',id:edit?-g.id:null,rowId:edit?g.id:null,version:edit?g.version:0,name:edit?g.name:''};
  open(edit?'編輯手動加入對象':'手動加入喜餅對象','<div id="cake-extra-receipt"></div><div class="cake-dim">給不在賓客名單、但需要發喜餅的人（例如婚禮主持人）。不會建立成賓客，也不會出現在賓客、RSVP、座位與報到名單。</div>'
  +'<label>姓名<input id="cake-extra-name" maxlength="50" required value="'+esc(edit?g.name:'')+'"></label>'
  +'<label>身分<input id="cake-extra-role" maxlength="30" placeholder="例：主持人、攝影師、廠商" value="'+esc(edit?(g.role||''):'')+'"></label><div class="cake-chips">'+roleChips.map(t=>'<button type="button" class="cake-chip" data-cake-role="'+t+'">'+t+'</button>').join('')+'</div>'
  +'<label>設定發放盒數<input id="cake-extra-boxes" type="number" min="0" max="2147483647" step="1" inputmode="numeric" required value="'+(edit?(g.planned_boxes??''):1)+'"></label>'
  +'<label>喜餅備註<input id="cake-extra-note" maxlength="200" value="'+esc(edit?(g.cake_note||''):'')+'"></label>'+errorBox,
  (edit?'<button type="button" class="btn btn-danger cake-extra-delete" data-cake-extra-delete>刪除此筆資料</button>':'')+'<button type="button" class="btn" data-cake-close>取消</button><button type="button" class="btn btn-primary" data-cake-extra-save>'+(edit?'儲存':'加入')+'</button>');extraInline();}
 async function extraSave(b){const name=document.getElementById('cake-extra-name').value.trim(),boxes=document.getElementById('cake-extra-boxes').value.trim();
  if(!name){err('請輸入姓名。');return;}if(!/^(0|[1-9][0-9]*)$/.test(boxes)){err('設定發放盒數請輸入 0 以上的整數。');return;}
  const body={action:context.id?'extra_edit':'extra_add',name,role:document.getElementById('cake-extra-role').value.trim(),planned_boxes:boxes,note:document.getElementById('cake-extra-note').value.trim()};
  if(context.id){body.id=context.id;body.version=context.version;}return save(b,'/wedding/api/cakes.php',body);}
 function extraDelete(){const g=rows.find(r=>r.id===-context.id);if(!g)return;const rec=Number(g.received_boxes||0);
  // G23: wording specified by the user (2026-11-20).
  open('刪除「'+g.name+'」？','<div class="cake-dim">'+(rec>0?'已領取 '+rec+' 盒，請確認返還數量，若未全數返還，請返回修改領取數量。':'已設定發放 '+Number(g.planned_boxes||0)+' 盒尚未領取，本筆刪除後扣除應發放數量。')+'</div>'+errorBox,
   '<button type="button" class="btn" data-cake-close>取消</button>'+(rec>0?'<button type="button" class="btn" data-cake-extra-receive="'+g.id+'">返回修改領取數量</button>':'')+'<button type="button" class="btn btn-primary" data-cake-extra-delete-ok>確認刪除</button>');}
 // G39（2026-12-07）：喜餅頁登記賓客第一次領取（只記錄喜餅，不變更報到狀態）；已有領取時沿用「查看領取紀錄」更正
 async function receiveFirst(id){try{const d=await request('/wedding/api/cakes.php?detail='+id),g=d.guest;if(g.received_boxes!==null){alert('這組已經有領取紀錄，請重新整理後由「查看領取紀錄」更正。');return;}context={...g,kind:'first'};
  open('登記領取：'+g.name,'<div class="cake-dim">'+(Number(g.checked_in)===1?'已報到':'尚未報到')+'・目前沒有領取紀錄。登記只記錄喜餅，不會變更報到狀態。</div>'+box(g,'cake-first')+errorBox,'<button type="button" class="btn" data-cake-close>取消</button><button type="button" class="btn btn-primary" data-cake-first-save>儲存領取</button>');}catch(e){alert(e.message);}}
 function extraReceive(id){const g=rows.find(r=>r.id===id);if(!g)return;context={kind:'extra-receive',id:-id,version:g.version,name:g.name};
  open(g.name,'<div class="cake-dim">'+esc(g.relation)+'（手動加入，非賓客，沒有報到流程）</div>'+box(g,'cake-extra-r')+errorBox,'<button type="button" class="btn" data-cake-close>取消</button><button type="button" class="btn btn-primary" data-cake-extra-receive-save>儲存領取</button>');}
 // G36（2026-12-03）：輸出範圍三選一；「依關係選擇」以勾選樹跨方多選（鍵＝大分類id:細項id，直接歸在大分類者細項為空），記住上次勾選
 let exportScope='all',exportRels=null;
 const relKey=r=>(r._side||'')+':'+(r._relation||'');
 function relTree(){return options.map(o=>{const items=(o.children||[]).map(c=>({key:o.id+':'+c.id,label:c.label}));
  if(!items.length||rows.some(r=>relKey(r)===o.id+':'))items.unshift({key:o.id+':',label:items.length?'（未細分）':o.label,own:!items.length});
  items.forEach(it=>{const rs=rows.filter(r=>relKey(r)===it.key);it.count=rs.length;it.plan=rs.reduce((a,r)=>a+(Number(r.planned_boxes)||0),0);});
  return {id:o.id,label:o.label,items};}).filter(o=>o.items.some(it=>it.count>0));}
 function relLabel(o,it){return it.own?o.label:o.label+'-'+it.label;}
 function exportBody(){
  if(!exportRels){try{const v=JSON.parse(localStorage.getItem('wedding.cakeExportRels')||'null');exportRels=new Set(Array.isArray(v)?v:[]);}catch(e){exportRels=new Set();}}
  const scope=[['all','全部名單'],['rel','依關係選擇'],['current','目前篩選結果']].map(([k,t])=>'<button type="button" class="cake-scope'+(exportScope===k?' on':'')+'" aria-pressed="'+(exportScope===k)+'" data-cake-export-scope="'+k+'">'+t+'</button>').join('');
  let tree='';
  if(exportScope==='rel'){const t=relTree();let n=0,c=0,pl=0;
   tree='<div class="cake-rel-tree" id="cake-rel-tree"><div class="cake-rel-head"><span>勾選要列印的關係</span><span><button type="button" data-cake-rel-all="1">全選</button><button type="button" data-cake-rel-all="0">全部取消</button></span></div>'+t.map(o=>{
    const own=o.items.length===1&&o.items[0].own,sel=o.items.filter(it=>exportRels.has(it.key)),all=sel.length===o.items.length,some=sel.length>0&&!all,tot=o.items.reduce((a,it)=>a+it.count,0);
    sel.forEach(it=>{n++;c+=it.count;pl+=it.plan;});
    return '<label class="cake-rel-node"><input type="checkbox" data-cake-rel-top="'+esc(o.id)+'"'+(all?' checked':'')+(some?' data-some="1"':'')+'><span>'+esc(o.label)+'</span><small>'+(own?tot+' 組':sel.length+'／'+o.items.length+' 項 · '+tot+' 組')+'</small></label>'+(own?'':o.items.map(it=>'<label class="cake-rel-node cake-rel-child"><input type="checkbox" data-cake-rel="'+esc(it.key)+'"'+(exportRels.has(it.key)?' checked':'')+'><span>'+esc(it.label)+'</span><small>'+it.count+' 組</small></label>').join(''));
   }).join('')+'</div><div class="cake-rel-sum">'+(n?'已選 '+n+' 個關係，共 '+c+' 組（設定 '+pl+' 盒）':'尚未勾選任何關係')+'</div>';}
  const inc=document.getElementById('cake-export-state')?.value||'all';
  return '<div class="cake-export-label">輸出範圍</div><div class="cake-scopes" role="group" aria-label="輸出範圍">'+scope+'</div>'+tree+'<label>輸出對象<select id="cake-export-state"><option value="all"'+(inc==='all'?' selected':'')+'>全部賓客</option><option value="positive"'+(inc==='positive'?' selected':'')+'>需發放或已領取喜餅的賓客</option></select></label>';}
 function exportRefresh(){const body=document.getElementById('cake-dialog-body');if(!body)return;const tr=document.getElementById('cake-rel-tree'),tt=tr?tr.scrollTop:0,bt=body.scrollTop;body.innerHTML=exportBody();const nt=document.getElementById('cake-rel-tree');if(nt)nt.scrollTop=tt;body.scrollTop=bt;body.querySelectorAll('[data-some]').forEach(i=>{i.indeterminate=true;});}
 function exportDialog(){open('輸出喜餅總表','<div id="cake-export-body"></div>','<button type="button" class="btn" data-cake-close>取消</button><button type="button" class="btn btn-primary" data-cake-print>輸出總表</button>');exportRefresh();}
 function valid(id,allowBlank=false){const input=document.getElementById(id);if(!input.reportValidity())return false;return allowBlank||input.value.trim()!=='';}
 async function save(button,url,body){button.disabled=true;try{await request(url,body);close();announce();if(manager)await load();else await view.load();}catch(e){err(e.message);}finally{button.disabled=false;}}
 async function handleClick(e){const b=e.target.closest('button,[data-cake-mode]');if(!b)return;
  if(b.dataset.cakeMode){context.mode=b.dataset.cakeMode;dialog.querySelectorAll('[data-cake-mode]').forEach(x=>{x.classList.toggle('is-on',x===b);x.querySelector('input').checked=x===b;});return batchPreview();}
  if(b.hasAttribute('data-cake-close'))return close();
  if(b.dataset.cakeDetail)return detail(Number(b.dataset.cakeDetail));
  if(b.dataset.cakeMore){const g=rows.find(g=>g.id===Number(b.dataset.cakeMore));return open(g.name,'<button type="button" class="btn btn-primary cake-menu-primary" data-cake-plan-edit="'+g.id+'">'+(g.extra?'編輯／刪除':'設定喜餅盒數')+'</button>'+(g.received_boxes===null?'<button type="button" class="btn cake-menu-primary" '+(g.extra?'data-cake-extra-receive':'data-cake-receive-first')+'="'+g.id+'">登記領取</button>':''));}
  if(b.dataset.cakePlanEdit)return planEdit(Number(b.dataset.cakePlanEdit));
  if(b.dataset.cakeReceiveEdit)return receiveEdit(Number(b.dataset.cakeReceiveEdit));
  if(b.dataset.cakeCheckinMore){const g=view.rows.find(g=>Number(g.id)===Number(b.dataset.cakeCheckinMore));return open(g.name,'<button type="button" class="cake-menu-action danger" data-cake-undo="'+g.id+'">取消報到</button>');}
  if(b.dataset.cakeUndo){close();return undoCheckin(Number(b.dataset.cakeUndo));}
  if(b.dataset.cakeFix)return fixSave(Number(b.dataset.cakeFix),b);
  if(b.hasAttribute('data-cake-receipts'))return drawerShow();
  if(b.hasAttribute('data-cake-drawer-close')){drawerHide();if(context&&context.kind==='batch')batchPreview();else if(context&&context.kind==='extra')extraInline();else planInline();return;}
  if(b.closest('.admin-tools-menu'))b.closest('details')?.removeAttribute('open');   // G27：點選功能選單項目後收合選單
  if(b.hasAttribute('data-cake-filter'))return filtersDialog();
  if(b.hasAttribute('data-cake-stock'))return stockDialog();
  if(b.hasAttribute('data-cake-batch'))return batchDialog();
  if(b.hasAttribute('data-cake-rules'))return rulesDialog();
  if(b.hasAttribute('data-cake-export'))return exportDialog();
  if(b.hasAttribute('data-cake-history'))return historyDialog('stock');
  if(b.dataset.cakeHistoryTab)return historyTab(b.dataset.cakeHistoryTab);
  if(b.hasAttribute('data-cake-clear')){filters=emptyFilters();draftQuery='';document.getElementById('cake-search').value='';if(dialog.open)close();render();return;}
  if(b.hasAttribute('data-cake-draft-clear')){draft=emptyFilters();document.getElementById('cake-filter-draft').innerHTML=filterSelects(draft,'cake-draft');return;}
  if(b.hasAttribute('data-cake-filter-save')){filters={...draft};close();render();return;}
  if(b.dataset.cakeExportScope){exportScope=b.dataset.cakeExportScope;exportRefresh();return;}
  if(b.dataset.cakeRelAll){const on=b.dataset.cakeRelAll==='1';exportRels=new Set(on?relTree().flatMap(o=>o.items.map(it=>it.key)):[]);exportRefresh();return;}
  if(b.hasAttribute('data-cake-print')){const p=new URLSearchParams({include:document.getElementById('cake-export-state').value});
   if(exportScope==='current'){p.set('q',draftQuery);p.set('side',filters.side);p.set('relation',filters.relation);p.set('state',filters.status);}
   else if(exportScope==='rel'){if(!exportRels.size){alert('請至少勾選一個關係');return;}const valid=new Set(relTree().flatMap(o=>o.items.map(it=>it.key)));const keys=[...exportRels].filter(k=>valid.has(k));if(!keys.length){alert('請至少勾選一個關係');return;}p.set('rels',keys.join(','));try{localStorage.setItem('wedding.cakeExportRels',JSON.stringify(keys));}catch(e){}}
   window.open('/wedding/pages/cakes_print.php?'+p,'_blank','noopener');close();return;}
  if(b.hasAttribute('data-cake-plan-save')){if(!valid('cake-plan-input',true))return;const value=document.getElementById('cake-plan-input').value;return save(b,'/wedding/api/cakes.php',{action:'plan',id:context.id,version:(rows.find(r=>r.id===context.id)||context).version,planned_boxes:value===''?null:value,note:document.getElementById('cake-note-input').value});}
  if(b.hasAttribute('data-cake-stock-save')){if(!valid('cake-stock-input'))return;return save(b,'/wedding/api/cakes.php',{action:'stock',version:context.stock_version,total_boxes:document.getElementById('cake-stock-input').value,reason:document.getElementById('cake-stock-reason').value});}
  if(b.hasAttribute('data-cake-batch-save'))return batchSave(b);
  if(b.hasAttribute('data-cake-manual-save'))return manualSave(b);
  if(b.hasAttribute('data-cake-extra-add')){b.closest('details')?.removeAttribute('open');return extraDialog(null);}
  if(b.dataset.cakeRole){document.getElementById('cake-extra-role').value=b.dataset.cakeRole;return;}
  if(b.hasAttribute('data-cake-extra-save'))return extraSave(b);
  if(b.hasAttribute('data-cake-extra-delete'))return extraDelete();
  if(b.hasAttribute('data-cake-extra-delete-ok'))return save(b,'/wedding/api/cakes.php',{action:'extra_delete',id:context.id,version:context.version});
  if(b.dataset.cakeExtraReceive)return extraReceive(Number(b.dataset.cakeExtraReceive));
  if(b.dataset.cakeReceiveFirst)return receiveFirst(Number(b.dataset.cakeReceiveFirst));
  if(b.dataset.cakeCheckinNow)return manualCheckin(Number(b.dataset.cakeCheckinNow));
  if(b.hasAttribute('data-cake-first-save')){const input=document.getElementById('cake-first-quantity'),v=input.value.trim();if(!/^(0|[1-9][0-9]*)$/.test(v)){err('請填實際領取盒數（0 以上整數）。');return;}return save(b,'/wedding/api/cakes.php',{action:'receive_first',id:context.id,version:context.version,received_boxes:v,reason:document.getElementById('cake-first-reason').value});}
  if(b.hasAttribute('data-cake-extra-receive-save')){const input=document.getElementById('cake-extra-r-quantity'),v=input.value.trim();if(!/^(0|[1-9][0-9]*)$/.test(v)){err('請填實際領取盒數（0 以上整數）。');return;}return save(b,'/wedding/api/cakes.php',{action:'extra_receive',id:context.id,version:context.version,received_boxes:v,reason:document.getElementById('cake-extra-r-reason').value});}
  if(b.hasAttribute('data-cake-rules-save'))return rulesSave(b);
  if(b.hasAttribute('data-cake-receive-save')){if(!valid('cake-edit-quantity'))return;return save(b,'/wedding/api/checkin.php',{action:'cake_receive',id:context.id,version:context.version,received_boxes:document.getElementById('cake-edit-quantity').value,reason:document.getElementById('cake-edit-reason').value});}
 }
 function handleChange(e){const t=e.target;
  if(t.dataset&&(t.dataset.cakeRel||t.dataset.cakeRelTop)){   // G36：關係勾選
   if(t.dataset.cakeRel){if(t.checked)exportRels.add(t.dataset.cakeRel);else exportRels.delete(t.dataset.cakeRel);}
   else{const o=relTree().find(x=>x.id===t.dataset.cakeRelTop);if(o)o.items.forEach(it=>{if(t.checked)exportRels.add(it.key);else exportRels.delete(it.key);});}
   exportRefresh();return;}
  if(!t.id)return;
  if(t.id==='cake-bar-side'){filters.side=t.value;filters.relation='';render();}
  else if(t.id==='cake-bar-relation'){filters.relation=t.value;render();}
  else if(t.id==='cake-bar-state'){filters.status=t.value;render();}
  else if(t.id==='cake-draft-side'){draft.side=t.value;draft.relation='';document.getElementById('cake-filter-draft').innerHTML=filterSelects(draft,'cake-draft');}
  else if(t.id==='cake-draft-relation')draft.relation=t.value;
  else if(t.id==='cake-draft-state')draft.status=t.value;}
 function handleInput(e){const t=e.target;if(t.id==='cake-batch-input')batchPreview();else if(t.dataset&&t.dataset.cakeRule!==undefined&&context&&context.kind==='rules'){context.draft[t.dataset.cakeRule]=t.value;rulesEffective();}}
 function initManager(){manager=true;dialog=document.getElementById('cake-dialog');const app=document.querySelector('.app');app.addEventListener('click',handleClick);app.addEventListener('change',handleChange);if(!app.contains(dialog)){dialog.addEventListener('click',handleClick);dialog.addEventListener('change',handleChange);}dialog.addEventListener('input',handleInput);
  dialog.addEventListener('close',()=>{drawerHide();unlockPage();});document.getElementById('cake-search').addEventListener('input',e=>{draftQuery=e.target.value.trim();render();});window.addEventListener('storage',e=>{if(e.key==='wedding-cakes-refresh')load();});window.addEventListener('focus',()=>{if(!dialog.open)load();});load();}
 function initCheckin(){view=adminListView;dialog=view.dialog;document.querySelector('.admin-list-content').addEventListener('click',handleClick);dialog.addEventListener('click',handleClick);}
 function renderCheckin(v){const body=document.getElementById('ci-log');body.closest('table').classList.add('cake-checkin-table');body.innerHTML=v.rows.map(g=>'<tr><td class="admin-name-cell"><div class="admin-checkin-name">'+esc(g.name)+(Number(g.checked_in)===1?'<span class="badge badge-green">✓ 已報到</span>':g.rsvp_status==='declined'?'<span class="badge badge-red" title="已婉拒，不計入未到">婉拒</span>':'<span class="badge badge-gray">未報到</span>')+'</div><div class="admin-guest-relation">'+esc(g.relation||'未分類')+'</div><div class="admin-checkin-time">'+esc(g.checked_in_at||'—')+'</div></td><td class="ci-seat-cell">'+seatHtml(g)+'</td><td>'+qty(g.received_boxes,true)+'</td><td>'+(Number(g.checked_in)===1?'<button type="button" class="btn btn-sm btn-danger ci-checkin-btn" data-cake-undo="'+g.id+'">取消報到</button>':'<button type="button" class="btn btn-sm btn-primary ci-checkin-btn" data-cake-checkin-now="'+g.id+'">報到</button>')+'</td><td><div class="cake-actions"><button type="button" class="btn btn-sm" data-cake-detail="'+g.id+'">詳細</button></div></td></tr>').join('')||'<tr><td colspan="5" class="cake-empty">沒有符合條件的賓客</td></tr>';}
 // G39：報到欄直接報到（沿用手動報到的喜餅確認框）或取消報到；操作欄只留詳細
 let scanGuest=null;
 function scanBox(g){scanGuest={...g,version:Number(g.cake_version||0)};return box(scanGuest,'cake-scan')+'<div id="cake-scan-error" class="cake-error" role="alert"></div>';}
 async function submitScan(){if(!scanGuest)return;const input=document.getElementById('cake-scan-quantity');if(!input.reportValidity()||input.value===''){document.getElementById('cake-scan-error').textContent='請填實際領取盒數。';return;}const b=document.getElementById('scan-checkin-btn');b.disabled=true;try{await request('/wedding/api/checkin.php',{action:Number(scanGuest.checked_in)===1?'cake_receive':'cake_checkin',id:scanGuest.id,version:scanGuest.version,received_boxes:input.value,reason:document.getElementById('cake-scan-reason').value});closeScanModal();announce();await loadLog();}catch(e){document.getElementById('cake-scan-error').textContent=e.message;}finally{b.disabled=false;}}
 return {initManager,initCheckin,renderCheckin,scanBox,submitScan,manualCheckin};
})();
