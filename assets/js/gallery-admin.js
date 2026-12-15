import PhotoSwipe from '/wedding/assets/vendor/photoswipe/photoswipe.esm.min.js';
import {createProcessor,sha256} from '/wedding/assets/js/gallery-encode.js';
const root=document.getElementById('gallery-admin'),screen=document.getElementById('gallery-admin-screen'),message=document.getElementById('gallery-admin-message'),confirmation=document.getElementById('gallery-admin-confirm');
const photoDialog=document.getElementById('gallery-photo-dialog'); // GA51
const csrf=root.dataset.csrf,base='/wedding/api/gallery_admin/';
const escape=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const statuses={draft:'草稿',published:'已發布',hidden:'已隱藏',deleting:'刪除中',ready:'可瀏覽',receiving:'接收中',queued:'等待處理',running:'處理中',done:'已完成',failed:'處理失敗',expiring:'清理暫存中',expired:'暫存已到期，請重新上傳'};
const jobErrors={UPLOAD_RECEIVE_TIMEOUT:'照片接收逾時，請重新上傳。',UPLOAD_RECEIVE_FAILED:'照片接收中斷，請重新上傳。',GALLERY_PROCESSOR:'此照片暫時無法處理，請確認格式後重試。',GALLERY_PROCESSOR_TIMEOUT:'照片處理逾時，請稍後重試。',GALLERY_ACTOR:'原管理員已無權限，可由目前管理員重新確認並重試。',GALLERY_SOURCE:'照片完整性驗證未通過，請重新上傳。',RETRY_LIMIT:'處理中斷次數過多，請確認後重試。'};
const ACCEPTED=['image/jpeg','image/png','image/webp'],MAX_BYTES=32*1024*1024;
// GA46/GA47: photos are processed in this browser (gallery-encode.js): several at once on a desktop, one at a time on a phone.
let encoder=null,encoderError='';
const encoderReady=createProcessor().then(e=>{encoder=e;},()=>{encoderError='這個瀏覽器無法在上傳前處理照片，請改用最新版的 Chrome、Edge 或 Safari。';});
let tab='albums',albums=[],photos=[],activeAlbum=null,offset=null,selected=new Set(),members=[],acl=[],activeMember=null,writeEnabled=false,workerEnabled=false,uploadEnabled=false,confirmAction=null,uploadBusy=false,pollTimer=null,uploadNote='',localUploads=[],pendingUploadJobs=[],pendingDeletes=0,addOpen=false,sorting=false,draft=[],dragId=null;
const button=(text,action,extra='',primary=false)=>`<button type="button" class="gallery-button${primary?' gallery-primary':''}" data-action="${action}" ${extra}>${text}</button>`;
const chip=status=>`<span class="ga-chip ga-chip-${escape(status)}">${statuses[status]||escape(status)}</span>`;
const when=ts=>ts?new Date(String(ts).replace(' ','T')+'Z').toLocaleString('zh-TW',{timeZone:'Asia/Taipei',month:'numeric',day:'numeric',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}):'';
const icon={
 photo:'<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2.5"/><circle cx="9" cy="10" r="2"/><path d="m4 18 5-5 3.5 3.5L15 14l5 4.5"/></svg>',
 upload:'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 16V4m0 0-4.5 4.5M12 4l4.5 4.5"/><path d="M4 15v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/></svg>',
 lock:'<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="10.5" width="14" height="9.5" rx="2"/><path d="M8 10.5V8a4 4 0 0 1 8 0v2.5"/></svg>'
};
async function api(action,body,query=''){
 const response=await fetch(base+'index.php?action='+encodeURIComponent(action)+query,{method:body?'POST':'GET',headers:body?{'Content-Type':'application/json','X-CSRF-Token':csrf}:{},body:body?JSON.stringify(body):undefined,cache:'no-store'});
 const result=await response.json();if(response.status===401){location.href='/wedding/login.php';throw Error('請重新登入');}if(!response.ok||!result.ok)throw Error(result.error||'操作暫時無法完成');return result.data;
}
function notify(text,error=false){message.textContent=text;message.classList.toggle('gallery-error',error);}
function confirmDelete(title,description,action){document.getElementById('gallery-confirm-title').textContent=title;document.getElementById('gallery-confirm-description').textContent=description;confirmAction=action;confirmation.showModal();}
document.getElementById('gallery-confirm-yes').addEventListener('click',async e=>{e.target.disabled=true;try{await confirmAction();confirmation.close();notify('已停止顯示並排入雲端清理，可至「上傳與刪除進度」查看結果。');await reload();}catch(error){notify(error.message,true);confirmation.close();}finally{e.target.disabled=false;}});
async function getAlbums(){const data=await api('albums');albums=data.albums;writeEnabled=data.write_enabled;workerEnabled=data.worker_enabled;uploadEnabled=data.upload_enabled===true;}
async function reload(){clearTimeout(pollTimer);if(tab==='albums'){await getAlbums();if(activeAlbum){const item=albums.find(a=>a.id===activeAlbum.id);if(item){activeAlbum=item;photos=[];offset=null;selected.clear();await loadPhotos(false);}else{activeAlbum=null;renderAlbums();}}else renderAlbums();}else if(tab==='members')await renderMembers();else if(tab==='jobs')await renderJobs();else await renderLogs();}

/* ---------- 相簿列表 ---------- */
function albumCard(a){
 return `<button type="button" class="ga-album" data-action="open-album" data-id="${a.id}">
  <span class="ga-album-cover">${a.cover?`<img src="${escape(a.cover)}" alt="" loading="lazy">`:`<span class="ga-album-placeholder">${icon.photo}</span>`}${chip(a.status)}</span>
  <span class="ga-album-body"><strong>${escape(a.title)}</strong><span>${a.photo_count} 張照片</span></span>
 </button>`;
}
// GA45: the first grid cell creates an album; "調整順序" switches the list into a sort mode (drag a card or use its arrows,
// nothing is saved until 「儲存順序」).
function addCell(){
 return addOpen?`<form id="gallery-create-album" class="ga-add ga-add-open"><strong>新增相簿</strong><label>相簿名稱<input name="title" maxlength="150" required placeholder="例如：婚禮紀錄" autofocus></label><div class="ga-add-actions"><button class="gallery-button gallery-primary">建立</button>${button('取消','add-close')}</div></form>`
  :`<button type="button" class="ga-add" data-action="add-open"><span class="ga-add-plus" aria-hidden="true">＋</span><strong>新增相簿</strong></button>`;
}
function sortCard(a,i,n){
 return `<div class="ga-sort-card${dragId===a.id?' is-dragging':''}" draggable="true" data-sort-id="${a.id}">
  <span class="ga-sort-cover">${a.cover?`<img src="${escape(a.cover)}" alt="" draggable="false">`:`<span class="ga-album-placeholder">${icon.photo}</span>`}<span class="ga-sort-pos">${i+1}</span><span class="ga-sort-grip" aria-hidden="true">⋮⋮</span></span>
  <span class="ga-sort-body"><strong>${escape(a.title)}</strong>${button('←','sort-move',`data-id="${a.id}" data-dir="-1" aria-label="${escape(a.title)} 往前移" ${i===0?'disabled':''}`)}${button('→','sort-move',`data-id="${a.id}" data-dir="1" aria-label="${escape(a.title)} 往後移" ${i===n-1?'disabled':''}`)}</span>
 </div>`;
}
function renderAlbums(){
 const live=albums.filter(a=>a.status!=='deleting'),deleting=albums.length-live.length;
 if(sorting){
  const byId=new Map(live.map(a=>[a.id,a]));draft=draft.filter(id=>byId.has(id));
  screen.innerHTML=`<header class="ga-head"><div><h2 class="ga-title">相簿</h2><p class="ga-sub">共 ${live.length} 本。</p></div></header>
  <div class="ga-sortbar"><span>拖曳相簿卡片，或用左右箭頭移動位置。家人看到的相簿也會照這個順序排列。</span><span class="ga-sortbar-actions">${button('取消','sort-cancel')}${button('儲存順序','sort-save','',true)}</span></div>
  <div class="ga-albums">${draft.map((id,i)=>sortCard(byId.get(id),i,draft.length)).join('')}</div>`;
  return;
 }
 screen.innerHTML=`<header class="ga-head">
  <div><h2 class="ga-title">相簿</h2><p class="ga-sub">共 ${live.length} 本。草稿只有管理員看得到，發布後依成員權限開放給家人。</p></div>
  ${live.length>1?button(`<svg class="ga-btn-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 4v16m0 0-3-3m3 3 3-3M17 20V4m0 0-3 3m3-3 3 3"/></svg>調整順序`,'sort-start'):''}
 </header>
 ${deleting?`<p class="ga-note" role="status">正在背景刪除 ${deleting} 本相簿。</p>`:''}
 <div class="ga-albums">${addCell()}${live.map(albumCard).join('')}</div>
 ${live.length?'':'<p class="ga-note">建立第一本相簿後，就能一次上傳多張照片。</p>'}`;
 if(addOpen)screen.querySelector('#gallery-create-album input')?.focus();
 if(deleting)schedulePoll(refreshAlbums);
}

/* ---------- 單一相簿 ---------- */
async function loadPhotos(append){clearTimeout(pollTimer);if(!append)uploadNote='';const data=await api('photos',null,'&album='+encodeURIComponent(activeAlbum.id)+(append&&offset!==null?'&offset='+offset:''));activeAlbum=data.album;photos=append?photos.concat(data.photos):data.photos;offset=data.next;notePending(data);renderAlbum();pollAlbumIfBusy();}
// GA41/GA42: while uploads are processing or photos are being deleted, refresh every second and stop once the work is done.
// Photos marked for deletion leave the grid at once (family members already cannot see them), and each accepted upload
// shows the administrator's own file as a "處理中" card until the processed photo replaces it.
// A refresh waits while the administrator is typing, has a settings panel or dialog open, or a batch is still uploading.
// GA46: the album keeps refreshing during a batch so finished photos appear at once.
function editingNow(){return uploadBusy||busyEditing();}
function busyEditing(){const el=document.activeElement;return sorting||addOpen||confirmation.open||photoDialog.open||!!screen.querySelector('details[open]')||!!(el&&screen.contains(el)&&/^(INPUT|SELECT|TEXTAREA)$/.test(el.tagName)&&el.type!=='checkbox'&&el.type!=='file');}
function schedulePoll(task){clearTimeout(pollTimer);pollTimer=setTimeout(()=>task().catch(e=>notify(e.message,true)),1000);}
function notePending(data){pendingUploadJobs=data.pending_upload_jobs||[];pendingDeletes=Number(data.pending_deletes)||0;const aid=data.album.id,loadedIds=new Set(photos.map(p=>p.id));localUploads=localUploads.filter(u=>{const keep=u.aid!==aid||(u.photoId?!loadedIds.has(u.photoId):!u.job||pendingUploadJobs.includes(u.job));if(!keep&&u.url)URL.revokeObjectURL(u.url);return keep;});}
function pollAlbumIfBusy(){if(uploadBusy)return;/* GA46: during a batch the album refreshes after each finished photo instead */if(pendingUploadJobs.length||pendingDeletes||localUploads.some(u=>u.aid===activeAlbum.id&&u.stage!=='ready'))schedulePoll(refreshAlbum);}
// GA46: each chosen file gets a card at once: 等待處理 → 電腦處理中 → 上傳中 n%; it leaves when the photo is in the album or the file fails.
// The card shows the browser-made thumbnail (never the full original, which is heavy on phones).
function localLabel(u){return u.stage==='ready'?'完成':u.stage==='proc'?'電腦處理中':u.stage==='queued'?'等待上傳':u.stage==='send'?`上傳中 ${Math.round(u.pct||0)}%`:u.stage==='done'?'完成':'等待處理';}
function localCard(u){const pct=u.stage==='send'?Math.round(u.pct||0):0;const ready=u.stage==='ready',img=u.url?`<img src="${escape(u.url)}" alt="${escape(u.name)}">`:'';return `<article class="ga-photo is-local${ready?' is-done':''}" data-local="${u.key}"><div class="ga-photo-media">${ready?`<button type="button" class="ga-photo-open" data-action="preview-local" data-key="${u.key}" aria-label="預覽 ${escape(u.name)}">${img}</button>`:img}${ready&&activeAlbum&&activeAlbum.cover_photo_id===u.photoId?'<span class="ga-cover-badge">★ 封面</span>':''}<span class="ga-photo-status">${localLabel(u)}</span>${u.stage==='send'?`<span class="ga-photo-progress"><i style="width:${pct}%"></i></span>`:''}</div><div class="ga-photo-meta"><span class="ga-photo-name" title="${escape(u.name)}">${escape(u.name)}</span>${ready?coverButton(u.photoId):''}</div></article>`;}
function repaintLocal(u){const card=screen.querySelector(`[data-local="${u.key}"]`);if(card)card.outerHTML=localCard(u);}
function dropLocal(u){localUploads=localUploads.filter(x=>x!==u);if(u.url)URL.revokeObjectURL(u.url);screen.querySelector(`[data-local="${u.key}"]`)?.remove();}
function progressLocal(u,pct){u.pct=pct;const card=screen.querySelector(`[data-local="${u.key}"]`);if(!card)return;card.querySelector('.ga-photo-status').textContent=localLabel(u);const bar=card.querySelector('.ga-photo-progress i');if(bar)bar.style.width=pct+'%';}
function addLocalCard(u){if(!activeAlbum||activeAlbum.id!==u.aid)return;const grid=screen.querySelector('#gallery-photo-grid');if(!grid)return;grid.insertAdjacentHTML('afterbegin',localCard(u));screen.querySelector('#gallery-photo-empty')?.remove();}
// GA47: while the settings form on the right is being edited, a refresh updates only the photo grid and count.
// It still waits for an open dialog, album sorting, or a photo's own settings being edited inside the grid.
function gridBusy(){const grid=screen.querySelector('#gallery-photo-grid'),el=document.activeElement;return sorting||addOpen||confirmation.open||!!(grid&&(photoDialog.open||(el&&grid.contains(el)&&/^(INPUT|SELECT|TEXTAREA)$/.test(el.tagName)&&el.type!=='checkbox')));}
function photoCountText(){const a=activeAlbum;return `${a.code?'相簿代碼 '+escape(a.code)+' · ':''}${a.photo_count??photos.filter(p=>p.status!=='deleting').length} 張照片${a.description?' · '+escape(a.description):''}`;}
function patchGrid(){
 const grid=screen.querySelector('#gallery-photo-grid');if(!grid){renderAlbum();return;}
 const visible=photos.filter(p=>p.status!=='deleting'),locals=localUploads.filter(u=>u.aid===activeAlbum.id);
 grid.innerHTML=locals.map(localCard).join('')+visible.map(photoCard).join('');
 if(visible.length||locals.length)screen.querySelector('#gallery-photo-empty')?.remove();
 const sub=screen.querySelector('.ga-head .ga-sub');if(sub)sub.innerHTML=photoCountText();const cover=screen.querySelector('#gallery-cover-panel');if(cover)cover.innerHTML=coverPanel();syncSelection();
}
async function refreshAlbum(){
 if(tab!=='albums'||!activeAlbum)return;if(gridBusy()){schedulePoll(refreshAlbum);return;}
 const id=activeAlbum.id,loaded=photos.length;let all=[],next=0,data;
 do{data=await api('photos',null,'&album='+encodeURIComponent(id)+(next?'&offset='+next:''));all=all.concat(data.photos);next=data.next;}while(next!==null&&all.length<loaded);
 if(tab!=='albums'||!activeAlbum||activeAlbum.id!==id)return;if(gridBusy()){schedulePoll(refreshAlbum);return;}
 const form=busyEditing();
 photos=all;offset=next;notePending(data);selected=new Set([...selected].filter(pid=>photos.some(p=>p.id===pid&&p.status!=='deleting')));
 if(form)activeAlbum={...activeAlbum,photo_count:data.album.photo_count,cover_photo_id:data.album.cover_photo_id,cover:data.album.cover};else activeAlbum=data.album;
 if(form)patchGrid();else renderAlbum();pollAlbumIfBusy();
}
async function refreshAlbums(){if(tab!=='albums'||activeAlbum)return;if(editingNow()){schedulePoll(refreshAlbums);return;}await getAlbums();if(tab!=='albums'||activeAlbum)return;renderAlbums();}
function deleteNote(){const n=photos.filter(p=>p.status==='deleting').length;if(!n)return '';return pendingDeletes?`<p class="ga-note" role="status">正在背景刪除 ${n} 張照片。</p>`:`<p class="ga-note gallery-error" role="status">${n} 張照片刪除未完成，請至「上傳與刪除進度」重試。</p>`;}
function canUpload(){return activeAlbum&&activeAlbum.status!=='deleting'&&writeEnabled&&workerEnabled&&!encoderError;}
function uploadSection(){
 const ok=canUpload();
 const reason=activeAlbum.status==='deleting'?'這本相簿正在刪除，無法上傳。':!writeEnabled||!workerEnabled?'上傳與刪除尚未啟用，請先完成管理寫入與背景處理設定。':encoderError+'刪除照片不受影響。';
 return `<section class="ga-upload${ok?'':' is-off'}" aria-label="上傳照片">
  <label class="ga-drop" id="gallery-drop">
   <input id="gallery-upload-files" class="ga-sr" type="file" accept="${ACCEPTED.join(',')}" multiple ${ok&&!uploadBusy?'':'disabled'}>
   <span class="ga-drop-icon">${ok?icon.upload:icon.lock}</span>
   <span class="ga-drop-copy"><strong>${ok?'拖曳照片到這裡，或<u>點擊選擇照片</u>':encoderError&&activeAlbum.status!=='deleting'&&writeEnabled&&workerEnabled?'這個瀏覽器無法處理照片':'網頁上傳尚未開啟'}</strong><span>${ok?'可一次選取多張，選好後會自動在這台裝置處理並上傳 · JPG、PNG、WebP · 每張 32 MB、4,000 萬像素以內':escape(reason)}</span></span>
  </label>
  <div class="ga-upload-status" id="gallery-upload-status" ${uploadNote||uploadBusy?'':'hidden'}>
   <p id="gallery-upload-progress" role="status" aria-live="polite">${escape(uploadNote)}</p>
   <progress id="gallery-upload-bar" max="100" value="0" hidden></progress>
  </div>
  ${ok?'<p class="ga-hint">原圖完整保留。預覽與縮圖會先在這台裝置產生再上傳，每張傳完就會出現在相簿。上傳途中請不要關閉或離開這個頁面；用手機上傳時請保持螢幕亮著。</p>':''}
 </section>`;
}
// GA48: the cover is chosen on the photo itself (☆ 設為封面) and takes effect at once; the settings form only shows it.
function coverPhoto(){const id=activeAlbum.cover_photo_id;if(!id)return null;const p=photos.find(x=>x.id===id);if(p)return p;const c=activeAlbum.cover;if(c&&c.id===id)return c;const u=localUploads.find(x=>x.photoId===id);return u?{name:u.name,thumbnail:u.url}:{name:'已指定的照片',thumbnail:''};}
function coverPanel(){
 const chosen=coverPhoto(),auto=photos.find(p=>p.status==='ready'),shown=chosen||auto,off=activeAlbum.status==='deleting'?'disabled':'';
 return `<span>封面照片</span><div class="ga-cover">${shown&&shown.thumbnail?`<img src="${escape(shown.thumbnail)}" alt="">`:'<span class="ga-cover-empty"></span>'}<span class="ga-cover-text"><strong title="${escape(chosen?chosen.name:'')}">${chosen?escape(chosen.name):'自動：'+(auto?escape(auto.name):'尚無照片')}</strong><small>${chosen?'已指定封面':'使用第一張可瀏覽的照片'}</small></span>${chosen?button('改回自動','cover-clear',off):''}</div><small class="ga-hint">在左邊照片按「☆ 設為封面」即可更換，馬上生效。</small>`;
}
function coverButton(id){const on=activeAlbum.cover_photo_id===id;return `<button type="button" class="ga-star${on?' is-on':''}" data-action="set-cover" data-id="${id}" aria-pressed="${on}" ${activeAlbum.status==='deleting'?'disabled':''}>${on?'★ 封面':'☆ 設為封面'}</button>`;}
function photoCard(p){
 const on=selected.has(p.id);
 return `<article class="ga-photo${on?' is-selected':''}">
  <div class="ga-photo-media">
   <button type="button" class="ga-photo-open" data-action="preview" data-id="${p.id}" aria-label="預覽 ${escape(p.name)}"><img src="${escape(p.thumbnail)}" alt="${escape(p.name)}" loading="lazy"></button>
   <label class="ga-check"><input type="checkbox" aria-label="選取 ${escape(p.name)}" data-select="${p.id}" ${on?'checked':''}><span></span></label>
   ${p.status!=='ready'?`<span class="ga-photo-chip">${chip(p.status)}</span>`:''}${activeAlbum.cover_photo_id===p.id?'<span class="ga-cover-badge">★ 封面</span>':''}
  </div>
  <div class="ga-photo-meta"><span class="ga-photo-name" title="${escape(p.name)}">${escape(p.name)}</span>
   <div class="ga-photo-actions">${p.status==='ready'?coverButton(p.id):''}<button type="button" class="ga-photo-settings" data-action="photo-settings" data-id="${p.id}" aria-label="${escape(p.name)} 的設定">設定</button></div>
  </div>
 </article>`;
}
// GA51: photo settings in a dialog (the card no longer grows). Photos without an EXIF shooting date may use the upload
// date (default) or a date the admin chooses; the name preview follows the choice.
const ymd=d=>String(d||'').slice(0,10);
function nameWith(p,date){const a=activeAlbum;if(!a.code||!p.photo_no||!date)return p.name;return `${a.code}-${date.replaceAll('-','')}-${String(p.photo_no).padStart(4,'0')}.${p.name_ext||'jpg'}`;}
function openPhotoSettings(p){
 const source=p.name_date_source,custom=source==='manual',date=custom?ymd(p.name_date):ymd(p.upload_date);
 const dateBlock=source==='exif'?`<div class="ga-note"><span>拍攝時間（從照片讀取）</span><strong>${escape(String(p.taken_at||'').slice(0,16).replaceAll('-','/'))}</strong></div>`
  :!source?`<div class="ga-note"><span>拍攝時間</span><strong>讀取中，稍後會自動套用到檔名。</strong></div>`
  :`<fieldset class="ga-note"><legend>檔名日期（照片沒有拍攝時間）</legend>
    <label><input type="radio" name="date_mode" value="upload" ${custom?'':'checked'}>使用上傳日期 ${escape(ymd(p.upload_date).replaceAll('-','/'))}</label>
    <label><input type="radio" name="date_mode" value="custom" ${custom?'checked':''}>自行指定拍攝日期</label>
    <input type="date" name="name_date" value="${escape(date)}" min="1900-01-01" max="2100-12-31" ${custom?'':'hidden'} aria-label="拍攝日期">
    <span class="gallery-muted">檔名會變成：<b data-name-preview>${escape(nameWith(p,date))}</b></span></fieldset>`;
 photoDialog.innerHTML=`<form class="gallery-photo-form" data-id="${p.id}">
  <div class="ga-photo-dialog-head"><img src="${escape(p.thumbnail)}" alt=""><div><h2 id="gallery-photo-dialog-title">${escape(p.name)}</h2><p class="gallery-muted">原始檔名：${escape(p.original_name||p.name)}</p></div></div>
  ${dateBlock}
  <label>順序<input type="number" name="sort_order" value="${p.order}" min="-1000000" max="1000000" required></label>
  <label>顯示<select name="status"><option value="ready" ${p.status==='ready'?'selected':''}>可瀏覽</option><option value="hidden" ${p.status==='hidden'?'selected':''}>隱藏</option></select></label>
  <div class="gallery-actions"><button type="button" class="gallery-button" data-action="photo-settings-close">取消</button><button class="gallery-button gallery-primary">儲存</button></div></form>`;
 photoDialog.showModal();
}
photoDialog.addEventListener('input',e=>{const form=photoDialog.querySelector('form');const p=photos.find(x=>x.id===form?.dataset.id);if(!p||!form.elements.date_mode)return;
 const custom=form.elements.date_mode.value==='custom',input=form.elements.name_date;input.hidden=!custom;
 form.querySelector('[data-name-preview]').textContent=nameWith(p,custom?input.value:ymd(p.upload_date));});
function renderAlbum(){
 const a=activeAlbum,disabled=a.status==='deleting',off=disabled?'disabled':'';
 const visible=photos.filter(p=>p.status!=='deleting'),locals=localUploads.filter(u=>u.aid===a.id);
 const canDelete=writeEnabled&&workerEnabled&&!disabled;
 screen.innerHTML=`<nav class="ga-crumb">${button('← 所有相簿','back-albums')}</nav>
 <header class="ga-head"><div><h2 class="ga-title">${escape(a.title)} ${chip(a.status)}</h2><p class="ga-sub">${photoCountText()}</p></div></header>
 <div class="ga-layout">
  <div class="ga-main">
   ${uploadSection()}
   <div class="ga-toolbar">
    <div class="ga-toolbar-left">${button('全選','select-all',visible.length?'':'disabled')}${button('取消選取','select-none',selected.size?'':'disabled')}<span id="gallery-selected-count">已選 ${selected.size} 張</span></div>
    ${button('刪除已選照片','delete-selected',!selected.size||!canDelete?'disabled':'')}
   </div>
   ${deleteNote()}
   <div class="ga-photos" id="gallery-photo-grid">${locals.map(localCard).join('')}${visible.map(photoCard).join('')}</div>
   ${offset!==null?`<div class="ga-more">${button('載入更多照片','more-photos')}</div>`:''}
   ${!visible.length&&!locals.length?`<div class="ga-empty" id="gallery-photo-empty"><span class="ga-empty-icon">${icon.photo}</span><strong>這本相簿還沒有照片</strong><p>${canUpload()?'把照片拖曳到上方區塊，或點擊選擇多張照片。':'網頁上傳開啟後即可在此上傳照片。'}</p></div>`:''}
  </div>
  <aside class="ga-side">
   <form class="gallery-panel ga-stack" id="gallery-album-form">
    <h3>相簿設定</h3>
    <label>相簿名稱<input name="title" maxlength="150" value="${escape(a.title)}" required ${off}></label>
    <label>狀態<select name="status" ${off}>${['draft','published','hidden'].map(s=>`<option value="${s}" ${a.status===s?'selected':''}>${statuses[s]}</option>`).join('')}</select><small>發布後，具權限的家人才看得到。</small></label>
    <div class="ga-field" id="gallery-cover-panel">${coverPanel()}</div>
    <label>相簿說明<input name="description" maxlength="2000" value="${escape(a.description||'')}" placeholder="選填，會顯示給家人" ${off}></label>
    <button class="gallery-button gallery-primary" ${off}>儲存相簿設定</button>
   </form>
   <section class="gallery-panel ga-danger-zone"><h3>刪除相簿</h3><p>會一併刪除相簿內全部照片的雲端檔案，無法復原。</p>${button('刪除整本相簿','delete-album',!canDelete?'disabled':'')}</section>
  </aside>
 </div>`;
}

/* ---------- 家庭成員 ---------- */
async function renderMembers(){await getAlbums();const data=await api('members');members=data.members;acl=data.acl;activeMember=members.find(m=>m.id===activeMember?.id)||members[0]||null;paintMembers();}
function paintMembers(){
 screen.innerHTML=`<header class="ga-head"><div><h2 class="ga-title">家庭成員與權限</h2><p class="ga-sub">家人用獨立帳號登入家庭瀏覽入口，與工作人員帳號分開。</p></div></header>
 <div class="ga-layout ga-layout-members">
  <aside class="ga-side">
   <details class="gallery-panel ga-new-member" ${members.length?'':'open'}><summary>＋ 新增家庭成員</summary>
    <form id="gallery-member-create" class="ga-stack">
     <label>顯示名稱<input name="display_name" maxlength="100" required placeholder="例如：外婆"></label>
     <label>登入帳號<input name="account" minlength="3" maxlength="100" pattern="[A-Za-z0-9_.-]+" autocomplete="off" required><small>3 碼以上英數字、點、底線或連字號。</small></label>
     <label>登入密碼<input name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required></label>
     <button class="gallery-button gallery-primary">建立成員</button>
    </form>
   </details>
   ${members.length?`<div class="ga-member-list">${members.map(m=>`<button type="button" class="ga-member${activeMember&&activeMember.id===m.id?' is-active':''}" data-action="pick-member" data-id="${m.id}" aria-pressed="${activeMember&&activeMember.id===m.id}"><span class="ga-avatar">${escape([...m.display_name][0]||'?')}</span><span class="ga-member-copy"><strong>${escape(m.display_name)}</strong><span>${escape(m.account)}</span></span>${m.status==='disabled'?'<span class="ga-chip ga-chip-hidden">已停用</span>':''}</button>`).join('')}</div>`:''}
  </aside>
  <div class="ga-main">${activeMember?memberEditor():`<div class="ga-empty"><span class="ga-empty-icon">${icon.lock}</span><strong>尚無家庭成員</strong><p>從左側「新增家庭成員」建立帳號，再設定可瀏覽的相簿。</p></div>`}</div>
 </div>`;
}
function memberEditor(){
 const m=activeMember,live=albums.filter(a=>a.status!=='deleting');
 const levels=[['0','未開放'],['1','只限瀏覽'],['2','可瀏覽及下載']];
 return `<form id="gallery-member-edit" class="gallery-panel">
  <h3>${escape(m.display_name)} 的帳號</h3>
  <div class="ga-grid-3">
   <label>顯示名稱<input name="display_name" value="${escape(m.display_name)}" maxlength="100" required></label>
   <label>帳號狀態<select name="status"><option value="active" ${m.status==='active'?'selected':''}>啟用</option><option value="disabled" ${m.status==='disabled'?'selected':''}>停用</option></select></label>
   <label>重設密碼<input name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" placeholder="留白則保留原密碼"></label>
  </div>
  <div class="ga-form-foot"><p class="gallery-muted">儲存後該成員需重新登入。</p><button class="gallery-button gallery-primary">儲存成員設定</button></div>
 </form>
 <form id="gallery-acl-form" class="gallery-panel">
  <h3>相簿瀏覽與下載權限</h3>
  ${live.length?`<div class="ga-acl">${live.map(a=>{const grant=acl.find(c=>c.member_id===m.id&&c.album_id===a.id),level=String(grant?Number(grant.can_download)+1:0);return `<div class="ga-acl-row"><span class="ga-acl-name">${escape(a.title)} ${chip(a.status)}</span><span class="ga-seg" role="radiogroup" aria-label="${escape(a.title)} 權限">${levels.map(([v,t])=>`<label><input type="radio" name="${a.id}" value="${v}" ${level===v?'checked':''}><span>${t}</span></label>`).join('')}</span></div>`;}).join('')}</div>`:'<p class="gallery-muted">還沒有相簿可以設定。</p>'}
  <div class="ga-form-foot"><p class="gallery-muted">相簿需發布後家人才看得到；收回權限不會收回已下載的檔案，已發出的網址最多 5 分鐘後失效。</p><button class="gallery-button gallery-primary" ${live.length?'':'disabled'}>儲存相簿權限</button></div>
 </form>`;
}

/* ---------- 進度與紀錄 ---------- */
async function renderJobs(){
 const jobs=await api('jobs');
 const kind=k=>k==='upload'?'照片上傳':k==='delete_album'?'整本相簿刪除':'照片刪除';
 screen.innerHTML=`<header class="ga-head"><div><h2 class="ga-title">上傳與刪除進度</h2><p class="ga-sub">照片上傳完成就會出現在相簿；刪除在背景進行。上傳失敗的照片請在相簿頁重新上傳。</p></div></header>
 ${jobs.length?`<div class="gallery-panel ga-list">${jobs.map(j=>`<article class="ga-row"><div class="ga-row-main"><strong>${kind(j.kind)}</strong><span>${escape(j.album_title||'已刪除相簿')}</span>${j.status==='failed'?`<span class="gallery-error">${escape(jobErrors[j.last_error]||'處理未完成，請稍後重試。')}</span>`:''}</div><time>${when(j.created_at)}</time>${chip(j.status)}<span class="ga-row-act">${j.status==='failed'&&(j.kind!=='upload'||(uploadEnabled&&!j.direct))?button('重試','retry-job',`data-id="${j.id}"`):''}</span></article>`).join('')}</div>`:`<div class="ga-empty"><strong>目前沒有上傳或刪除工作</strong></div>`}`;
 if(tab==='jobs'&&jobs.some(j=>['receiving','queued','running','expiring'].includes(j.status)))pollTimer=setTimeout(()=>renderJobs().catch(e=>notify(e.message,true)),3000);
}
async function renderLogs(){
 const logs=await api('logs');
 screen.innerHTML=`<header class="ga-head"><div><h2 class="ga-title">下載授權紀錄</h2><p class="ga-sub">紀錄表示帳號取得下載授權，不代表檔案已完整下載。</p></div></header>
 ${logs.length?`<div class="gallery-panel ga-list">${logs.map(l=>`<article class="ga-row"><div class="ga-row-main"><strong>${escape(l.display_name)}</strong><span>${escape(l.title||'已刪除相簿')} · ${l.resource_type==='archive'?'多張照片 ZIP':escape(l.original_name||'已刪除照片')}</span><span class="gallery-muted">聲明 ${escape(l.terms_version)}</span></div><time>${when(l.issued_at)}</time></article>`).join('')}</div>`:`<div class="ga-empty"><strong>目前沒有下載授權紀錄</strong></div>`}`;
}

/* ---------- 上傳 ---------- */
function uploadFile(file,made,aid,onProgress){return new Promise((resolve,reject)=>{const xhr=new XMLHttpRequest();xhr.open('POST',base+'upload.php');xhr.setRequestHeader('X-CSRF-Token',csrf);xhr.upload.onprogress=e=>{if(e.lengthComputable)onProgress(e.loaded/e.total*100);};xhr.onload=()=>{try{const data=JSON.parse(xhr.responseText);if(xhr.status>=400||!data.ok)reject(Error(data.error||'上傳失敗'));else resolve(data.data);}catch{reject(Error('上傳未完成，請重新整理後確認'));}};xhr.onerror=()=>reject(Error('網路中斷，請稍後重新上傳'));xhr.ontimeout=()=>reject(Error('上傳逾時，請重新上傳'));xhr.timeout=600000;const body=new FormData();body.append('album_id',aid);body.append('photo',file);for(const kind of ['preview','medium','thumbnail'])body.append(kind,made[kind],kind+'.webp');xhr.send(body);});}
async function keepAwake(){try{return await navigator.wakeLock?.request('screen');}catch{return null;}}
// GA46/GA47: encoder.size photos are processed at once (4 on a 16-core desktop, 1 on a phone); up to size+1 finished ones are sent meanwhile.
async function upload(list){
 const files=[...list];if(!files.length)return;if(uploadBusy){notify('上一批照片還在處理中，請稍候。');return;}
 await encoderReady;if(!canUpload())throw Error(encoderError||'網頁上傳尚未開啟');
 const aid=activeAlbum.id,failures=[],items=[];let completed=0,duplicates=0,finished=0;
 for(const file of files){if(!ACCEPTED.includes(file.type))failures.push(file.name+'：格式不支援');else if(file.size>MAX_BYTES)failures.push(file.name+'：超過 32 MB');else items.push({aid,job:null,key:Math.random().toString(36).slice(2),name:file.name,file,url:'',stage:'wait',pct:0});}
 const total=items.length,el=id=>document.getElementById(id);
 const paint=()=>{const bar=el('gallery-upload-bar'),progress=el('gallery-upload-progress');if(!bar||!progress)return;const partial=items.reduce((t,u)=>t+(u.stage==='proc'?0.25:u.stage==='queued'?0.5:u.stage==='send'?0.5+(u.pct||0)/200:0),0);bar.hidden=!total;bar.value=total?Math.min(100,(finished+partial)/total*100):0;const proc=items.filter(u=>u.stage==='proc').length,send=items.filter(u=>u.stage==='send').length;uploadNote=`在這台裝置處理照片並上傳（最多同時處理 ${encoder.size} 張）：已完成 ${finished}/${total} 張（處理中 ${proc} 張、上傳中 ${send} 張）。請先不要關閉這個頁面。`;progress.textContent=uploadNote;};
 const lock=await keepAwake();
 uploadBusy=true;el('gallery-upload-status').hidden=false;el('gallery-upload-files').disabled=true;el('gallery-drop').classList.add('is-busy');
 for(const u of [...items].reverse()){localUploads.push(u);addLocalCard(u);}paint();
 const sending=new Set();
 const finish=(u,error)=>{if(error)failures.push(u.name+'：'+error.message);u.stage='done';u.file=null;finished++;dropLocal(u);paint();};
 const send=async(u,made)=>{u.stage='send';u.pct=0;repaintLocal(u);paint();
  try{const result=await uploadFile(u.file,made,aid,pct=>{progressLocal(u,pct);paint();});completed++;
   if(result.duplicate){duplicates++;finish(u);}
   else{/* GA47: the card stays, marked 完成, until the refreshed grid shows the real photo */u.stage='ready';u.photoId=result.photo_id;u.width=made.width;u.height=made.height;u.file=null;finished++;repaintLocal(u);paint();if(activeAlbum&&activeAlbum.id===aid)schedulePoll(refreshAlbum);}}
  catch(error){finish(u,error);}};
 try{
  let next=0;const sendLimit=2; // GA50: at most 2 uploads at the server at once (512 MiB); the computer still processes encoder.size photos ahead
  const slot=async()=>{while(next<items.length){const u=items[next++];
   try{
    const sha=await sha256(u.file);
    if(sha&&(await api('photo_exists',null,'&album='+encodeURIComponent(aid)+'&sha='+sha)).exists){completed++;duplicates++;finish(u);continue;}
    u.stage='proc';repaintLocal(u);paint();
    const made=await encoder.process(u.file);
    u.url=URL.createObjectURL(made.thumbnail);u.stage='queued';repaintLocal(u);paint();
    // GA50: wait for a free send slot after processing, so the next photo is ready while two are sending.
    while(sending.size>=sendLimit)await Promise.race(sending);
    const task=send(u,made).finally(()=>sending.delete(task));sending.add(task);
   }catch(error){finish(u,error);}
  }};
  await Promise.all(Array.from({length:Math.min(encoder.size,items.length)},slot));
  await Promise.all(sending);
  const added=completed-duplicates;
  uploadNote=`已上傳 ${added}/${files.length} 張${duplicates?`，略過已存在 ${duplicates} 張`:''}。${failures.length?'\n未上傳：\n'+failures.join('\n'):''}`;
  notify(failures.length?`有 ${failures.length} 張未上傳，請看上傳區的說明。`:`${added} 張照片已上傳完成。`,failures.length>0);
 }finally{uploadBusy=false;try{await lock?.release();}catch{}if(activeAlbum&&activeAlbum.id===aid&&tab==='albums'){await refreshAlbum().catch(()=>{});}const input=el('gallery-upload-files'),drop=el('gallery-drop'),progress=el('gallery-upload-progress'),bar=el('gallery-upload-bar');if(input){input.disabled=!canUpload();input.value='';}drop?.classList.remove('is-busy');if(bar)bar.hidden=true;if(progress){progress.textContent=uploadNote;el('gallery-upload-status').hidden=!uploadNote;}}
}
// GA45: album sort mode drag and drop (cards only; file drops go to the upload area above).
root.addEventListener('dragstart',e=>{const card=e.target.closest?.('.ga-sort-card');if(!card)return;dragId=card.dataset.sortId;e.dataTransfer.effectAllowed='move';e.dataTransfer.setData('text/plain',dragId);card.classList.add('is-dragging');screen.querySelector('.ga-albums')?.classList.add('is-sorting');});
root.addEventListener('dragover',e=>{if(!dragId||!e.target.closest?.('.ga-sort-card'))return;e.preventDefault();e.dataTransfer.dropEffect='move';});
root.addEventListener('drop',e=>{const card=e.target.closest?.('.ga-sort-card');if(!dragId||!card)return;e.preventDefault();const to=card.dataset.sortId,from=dragId;dragId=null;if(to===from){renderAlbums();return;}const fi=draft.indexOf(from),ti=draft.indexOf(to);draft.splice(fi,1);draft.splice(ti,0,from);renderAlbums();});
root.addEventListener('dragend',()=>{if(!dragId)return;dragId=null;if(sorting)renderAlbums();});
const hasFiles=e=>[...(e.dataTransfer?.types||[])].includes('Files');
root.addEventListener('dragover',e=>{const drop=e.target.closest('#gallery-drop');if(!drop||!hasFiles(e))return;e.preventDefault();e.dataTransfer.dropEffect=canUpload()&&!uploadBusy?'copy':'none';drop.classList.toggle('is-over',canUpload()&&!uploadBusy);});
root.addEventListener('dragleave',e=>{const drop=e.target.closest('#gallery-drop');if(drop&&!drop.contains(e.relatedTarget))drop.classList.remove('is-over');});
root.addEventListener('drop',e=>{const drop=e.target.closest('#gallery-drop');if(!drop||!hasFiles(e))return;e.preventDefault();drop.classList.remove('is-over');if(canUpload())upload(e.dataTransfer.files).catch(error=>notify(error.message,true));});
// Dropping a file anywhere else must not navigate the browser away from the page.
window.addEventListener('dragover',e=>{if(hasFiles(e))e.preventDefault();});
window.addEventListener('drop',e=>{if(hasFiles(e))e.preventDefault();});

/* ---------- 事件 ---------- */
function syncSelection(){document.getElementById('gallery-selected-count').textContent=`已選 ${selected.size} 張`;root.querySelector('[data-action=delete-selected]').disabled=!selected.size||!writeEnabled||!workerEnabled||activeAlbum?.status==='deleting';const none=root.querySelector('[data-action=select-none]');if(none)none.disabled=!selected.size;}
root.addEventListener('change',e=>{
 if(e.target.dataset.select){e.target.checked?selected.add(e.target.dataset.select):selected.delete(e.target.dataset.select);e.target.closest('.ga-photo')?.classList.toggle('is-selected',e.target.checked);syncSelection();}
 if(e.target.id==='gallery-upload-files'&&e.target.files.length)upload(e.target.files).catch(error=>notify(error.message,true));
});
root.addEventListener('submit',async e=>{
 const form=e.target;if(!form.matches('#gallery-create-album,#gallery-album-form,#gallery-member-create,#gallery-member-edit,#gallery-acl-form,.gallery-photo-form'))return;e.preventDefault();const data=Object.fromEntries(new FormData(form));const submit=form.querySelector('button[type=submit],button:not([type])');if(submit)submit.disabled=true;
 try{if(form.id==='gallery-create-album'){const result=await api('album_create',data);addOpen=false;await getAlbums();activeAlbum=albums.find(a=>a.id===result.id);await loadPhotos(false);}else if(form.id==='gallery-album-form'){await api('album_save',{...data,id:activeAlbum.id,sort_order:Number(activeAlbum.sort_order)||0});await reload();}else if(form.id==='gallery-member-create'){const result=await api('member_save',{...data,status:'active'});activeMember={id:result.id};await renderMembers();}else if(form.id==='gallery-member-edit'){await api('member_save',{...data,id:activeMember.id});await renderMembers();}else if(form.id==='gallery-acl-form'){await api('acl_save',{member_id:activeMember.id,permissions:Object.fromEntries(Object.entries(data).map(([id,value])=>[id,Number(value)]))});await renderMembers();}else{const body={status:data.status,id:form.dataset.id,album_id:activeAlbum.id,sort_order:Number(data.sort_order)};if(data.date_mode){if(data.date_mode==='custom'&&!data.name_date)throw Error('請選擇拍攝日期');body.name_date=data.date_mode==='custom'?data.name_date:null;}await api('photo_save',body);photoDialog.close();await reload();}notify('已儲存。');}catch(error){notify(error.message,true);}finally{if(submit)submit.disabled=false;}
});
root.addEventListener('click',async e=>{
 const tabButton=e.target.closest('[data-tab]');if(tabButton){if(uploadBusy){notify('請等待這批檔案傳送完成，再切換頁面。');return;}tab=tabButton.dataset.tab;sorting=false;addOpen=false;dragId=null;root.querySelectorAll('[data-tab]').forEach(b=>b.setAttribute('aria-selected',String(b===tabButton)));notify('');try{await reload();}catch(error){notify(error.message,true);}return;}
 const trigger=e.target.closest('[data-action]');if(!trigger||trigger.disabled)return;const action=trigger.dataset.action;
 try{if(uploadBusy&&!['preview','preview-local','set-cover'].includes(action))throw Error('請先等待這批檔案傳送完成');
  if(action==='photo-settings'){const p=photos.find(x=>x.id===trigger.dataset.id);if(p)openPhotoSettings(p);return;}
  if(action==='photo-settings-close'){photoDialog.close();return;}
  if(action==='open-album'){activeAlbum=albums.find(a=>a.id===trigger.dataset.id);selected.clear();await loadPhotos(false);}
  else if(action==='add-open'){addOpen=true;renderAlbums();}
  else if(action==='add-close'){addOpen=false;renderAlbums();}
  else if(action==='sort-start'){addOpen=false;sorting=true;draft=albums.filter(a=>a.status!=='deleting').map(a=>a.id);notify('');renderAlbums();}
  else if(action==='sort-cancel'){sorting=false;dragId=null;renderAlbums();}
  else if(action==='sort-move'){const from=draft.indexOf(trigger.dataset.id),to=from+Number(trigger.dataset.dir);if(from<0||to<0||to>=draft.length)return;draft.splice(to,0,draft.splice(from,1)[0]);renderAlbums();screen.querySelector(`[data-action=sort-move][data-id="${trigger.dataset.id}"][data-dir="${trigger.dataset.dir}"]`)?.focus();}
  else if(action==='sort-save'){trigger.disabled=true;await api('albums_order',{ids:draft});sorting=false;dragId=null;await getAlbums();renderAlbums();notify('已儲存相簿順序。');}
  else if(action==='back-albums'){activeAlbum=null;await reload();}
  else if(action==='more-photos')await loadPhotos(true);
  else if(action==='select-all'||action==='select-none'){selected=action==='select-all'?new Set(photos.filter(p=>p.status!=='deleting').map(p=>p.id)):new Set();renderAlbum();}
  else if(action==='pick-member'){activeMember=members.find(m=>m.id===trigger.dataset.id)||activeMember;paintMembers();}
  else if(action==='delete-selected'){const ids=[...selected];confirmDelete('刪除已選照片',`確認刪除「${activeAlbum.title}」中已選的 ${ids.length} 張照片？`,()=>api('photos_delete',{album_id:activeAlbum.id,ids,confirmed:true}));}
  else if(action==='delete-album')confirmDelete('刪除整本相簿',`確認刪除「${activeAlbum.title}」與其中全部照片？`,async()=>{await api('album_delete',{album_id:activeAlbum.id,confirmed:true});activeAlbum=null;});
  else if(action==='retry-job'){await api('job_retry',{id:trigger.dataset.id});notify('已重新排入處理。');await renderJobs();}
  else if(action==='set-cover'||action==='cover-clear'){
   const id=action==='set-cover'?trigger.dataset.id:null;if(id&&id===activeAlbum.cover_photo_id)return;
   await api('album_cover',{album_id:activeAlbum.id,photo_id:id});
   const photo=id&&(photos.find(p=>p.id===id)||localUploads.find(u=>u.photoId===id));
   activeAlbum={...activeAlbum,cover_photo_id:id,cover:photo?{id,name:photo.name,thumbnail:photo.thumbnail||photo.url}:null};const listed=albums.find(a=>a.id===activeAlbum.id);if(listed)listed.cover_photo_id=id;
   patchGrid();notify(id?`已將「${photo?photo.name:'這張照片'}」設為封面。`:'封面已改回自動（第一張可瀏覽的照片）。');}
  else if(action==='preview-local'){const u=localUploads.find(x=>x.key===trigger.dataset.key);if(!u||!u.photoId)return;const result=await api('preview',null,'&id='+encodeURIComponent(u.photoId));new PhotoSwipe({dataSource:[{src:result.url,width:u.width,height:u.height,alt:u.name}],bgOpacity:1,initialZoomLevel:'fit',secondaryZoomLevel:1,maxZoomLevel:2,wheelToZoom:true}).init();}
  else if(action==='preview'){const photo=photos.find(p=>p.id===trigger.dataset.id),result=await api('preview',null,'&id='+encodeURIComponent(photo.id));new PhotoSwipe({dataSource:[{src:result.url,width:photo.width,height:photo.height,alt:photo.name}],bgOpacity:1,initialZoomLevel:'fit',secondaryZoomLevel:1,maxZoomLevel:2,wheelToZoom:true}).init();}
 }catch(error){notify(error.message,true);}
});
window.addEventListener('beforeunload',e=>{if(uploadBusy){e.preventDefault();e.returnValue='';}});
reload().catch(error=>notify(error.message,true));
