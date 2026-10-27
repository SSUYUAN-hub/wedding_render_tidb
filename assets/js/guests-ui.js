// G7: filter drafts and mobile action sheet. Existing guest mutation functions remain unchanged.
let guestFilters={status:'',table:'',side:'',relation:'',headcount:''};
let guestDraft=null,guestDialogFocus=null,guestScrollOverflow='';
function guestFilterOptions(state){
  const top=whosTree.find(t=>String(t.id)===state.side);
  const opts={status:[['confirmed','已確認'],['pending','待確認'],['declined','婉拒']],table:[['none','尚未安排'],...TABLE_LIST.map(t=>[String(t.id),t.name])],side:whosTree.map(t=>[String(t.id),t.label]),relation:(top?.children||[]).map(c=>[String(c.id),c.label]),headcount:(headcountList||[]).map(n=>[String(n),n+' 人'])};
  const labels={status:'回覆狀態',table:'桌次',side:'跟誰有關',relation:'關係類別',headcount:'人數'};
  return Object.keys(labels).map(k=>`<label>${labels[k]}<select data-guest-filter="${k}" aria-label="${labels[k]}" class="${state[k]?'filter-applied':''}" ${k==='relation'&&!state.side?'disabled':''}><option value="">全部</option>${opts[k].map(([id,label])=>`<option value="${escAttr(id)}" ${state[k]===id?'selected':''}>${esc(label)}</option>`).join('')}</select></label>`).join('');
}
function renderGuestFilters(){
  const box=document.getElementById('guest-filter-desktop');
  box.innerHTML=guestFilterOptions(guestFilters)+'<button type="button" class="guest-filter-clear" onclick="clearGuestFilters()">清除</button>';
  box.querySelectorAll('select').forEach(sel=>sel.addEventListener('change',()=>{guestFilters[sel.dataset.guestFilter]=sel.value;if(sel.dataset.guestFilter==='side')guestFilters.relation='';renderGuestFilters();loadGuests();}));
  const n=Object.values(guestFilters).filter(Boolean).length;
  document.getElementById('guest-filter-label').textContent='篩選'+(n?'・'+n:'');
}
function clearGuestFilters(){guestFilters={status:'',table:'',side:'',relation:'',headcount:''};renderGuestFilters();loadGuests();}
async function loadHeadcountOptions(){
  try{const r=await fetch('/wedding/api/guests.php?headcounts=1');const d=await r.json();if(d.ok){headcountList=d.data;renderGuestFilters();}}catch(e){/* Keep the list usable if optional choices cannot load. */}
}
function showGuestDialog(id){
  const d=document.getElementById(id);guestDialogFocus=document.activeElement;
  const content=document.querySelector('.guests-content');guestScrollOverflow=content.style.overflow;content.style.overflow='hidden';d.showModal();
}
function closeGuestDialog(id){document.getElementById(id).close();}
function openGuestFilters(){
  guestDraft={...guestFilters};renderGuestDraft();showGuestDialog('guest-filter-dialog');
}
function renderGuestDraft(){
  const box=document.getElementById('guest-filter-draft');box.innerHTML=guestFilterOptions(guestDraft);
  box.querySelectorAll('select').forEach(sel=>sel.addEventListener('change',()=>{guestDraft[sel.dataset.guestFilter]=sel.value;if(sel.dataset.guestFilter==='side')guestDraft.relation='';renderGuestDraft();}));
}
function clearGuestDraft(){guestDraft={status:'',table:'',side:'',relation:'',headcount:''};renderGuestDraft();}
function applyGuestDraft(){guestFilters={...guestDraft};renderGuestFilters();closeGuestDialog('guest-filter-dialog');loadGuests();}
function openGuestMore(button){
  const g=JSON.parse(button.dataset.guest),box=document.getElementById('guest-more-body');
  document.getElementById('guest-more-title').textContent=g.name;
  box.replaceChildren();
  function action(text,fn,danger=false){const b=document.createElement('button');b.type='button';b.className='guest-more-action'+(danger?' danger':'');b.textContent=text;b.onclick=()=>{closeGuestDialog('guest-more-dialog');fn();};box.append(b);}
  if(CAN_EDIT){action('編輯資料',()=>openEdit(g));if(g.not_in_list==1&&g.rsvp_replied_at)action('匹配名單',()=>openMerge(g));action('刪除賓客',()=>delGuest(g.id),true);}
  showGuestDialog('guest-more-dialog');
}
document.querySelectorAll('.guest-dialog').forEach(d=>{
  d.addEventListener('close',()=>{document.querySelector('.guests-content').style.overflow=guestScrollOverflow;guestDialogFocus?.focus();});
  d.addEventListener('click',e=>{const r=d.getBoundingClientRect();if(e.target===d&&(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom))d.close();});
});
document.addEventListener('keydown',e=>{if(e.key==='Escape')document.querySelectorAll('.guest-tools[open],.sidebar-account details[open]').forEach(d=>d.open=false);});
renderGuestFilters();loadHeadcountOptions();
