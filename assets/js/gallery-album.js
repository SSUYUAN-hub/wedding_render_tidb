// GA35 family album page. Derived from docker/gallery/google-review.js (accepted GA2W QA viewer) by tmp/build-ga35-album.py.
(async()=>{
const boot=JSON.parse(document.getElementById('gallery-album-data').textContent),root=document.getElementById('gp-review'),canDownload=boot.album.can_download===true,csrf=document.querySelector('meta[name="gallery-csrf"]').content;
// GA36: selection and whole-album download are available to members who may download (real ZIP via background job).
const bulkEnabled=canDownload;
const photos=boot.photos.map(p=>({id:p.id,name:p.name,width:p.width,height:p.height,size:p.size||0,image:'',full:'',authorizedUntil:0})),photoById=new Map(photos.map(p=>[p.id,p]));
const escapeHTML=s=>String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
// Signed R2 URLs live 300s; reuse for 240s, share in-flight requests, and re-authorize on demand.
// GA50: URLs are signed in batches of up to 60 (the photos asked for plus the next unsigned ones in album order),
// so scrolling a large album sends about 1/60 of the requests; a failed batch is retried after 1, 3 and 8 seconds.
const pendingAssets=new Map(),queuedAssets=new Map(),wait=ms=>new Promise(r=>setTimeout(r,ms));let batchTimer=0;
function authorize(photo,refresh=false){
 if(!photo)return Promise.reject(Error('找不到照片'));
 if(!refresh&&photo.authorizedUntil>Date.now())return Promise.resolve(photo);
 if(pendingAssets.has(photo.id))return pendingAssets.get(photo.id);
 const entry={};entry.promise=new Promise((resolve,reject)=>{entry.resolve=resolve;entry.reject=reject;});
 queuedAssets.set(photo.id,entry);pendingAssets.set(photo.id,entry.promise);entry.promise.finally(()=>pendingAssets.delete(photo.id)).catch(()=>{});
 if(!batchTimer)batchTimer=setTimeout(flushAssets,15);
 return entry.promise;
}
async function flushAssets(){
 batchTimer=0;const entries=new Map([...queuedAssets].slice(0,60));for(const id of entries.keys())queuedAssets.delete(id);
 if(queuedAssets.size)batchTimer=setTimeout(flushAssets,0);
 const ids=[...entries.keys()],soon=Date.now()+60000;
 for(let i=Math.max(...ids.map(id=>photos.indexOf(photoById.get(id))))+1;i<photos.length&&ids.length<60;i++){const p=photos[i];if(p.authorizedUntil<soon&&!pendingAssets.has(p.id)&&!ids.includes(p.id))ids.push(p.id);}
 let error=Error('照片暫時無法載入');
 for(let attempt=0;attempt<4;attempt++){
  if(attempt)await wait([0,1000,3000,8000][attempt]);
  try{const response=await fetch('/wedding/gallery/api/preview.php?ids='+ids.map(encodeURIComponent).join(','),{credentials:'same-origin',cache:'no-store'});
   if(response.status===401){location.assign('/wedding/gallery/login.php');error=Error('請重新登入');break;}
   const result=await response.json().catch(()=>({}));
   if(!response.ok||!result.ok){error=Error(result.error||'照片暫時無法載入');if(response.status>=400&&response.status<500)break;continue;}
   const until=Date.now()+240000;
   for(const d of result.data.photos){const p=photoById.get(d.id);if(!p)continue;p.image=d.thumbnail;p.full=d.src;p.medium=d.medium||'';p.mediumWidth=d.medium_width||0;p.authorizedUntil=until;}
   for(const [id,e] of entries){const p=photoById.get(id);if(p&&p.authorizedUntil===until)e.resolve(p);else e.reject(Error('找不到照片'));}
   return;
  }catch(e){error=e;}
 }
 for(const e of entries.values())e.reject(error);
}
// GA37: grid uses thumbnail + 2048px medium when available; the full-size q95 is only for the viewer/zoom/slideshow.
function applySource(img,p){const thumb=`${p.image} ${Math.round(400*p.width/Math.max(p.width,p.height))}w`;img.srcset=p.medium&&p.mediumWidth?`${thumb}, ${p.medium} ${p.mediumWidth}w`:`${thumb}, ${p.full} ${p.width}w`;img.src=p.image;}
const desktopMedia=matchMedia('(min-width:901px)');
let selecting=false,selected=new Set(),viewer=null,scope=[];
const icon=path=>`<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${path}</svg>`;
const chevronIcon=icon('<path d="m9 5 7 7-7 7"/>').replace('<svg ','<svg class="pswp__icn" ');
const playIcon=icon('<path d="m9 5 11 7-11 7Z"/>'),pauseIcon=icon('<path d="M9 5v14M15 5v14"/>');
const slideDuration=4500;
let playing=false,playTimer=null,progressFrame=null,playRemaining=slideDuration,playStarted=0,playIndex=-1,playGeneration=0;
function storyPadding(viewport){const width=viewport?.x||document.documentElement.clientWidth;const left=(width-innerWidth*.75)/2+32;return desktopMedia.matches?{top:64,bottom:64,left,right:left}:{top:0,bottom:0,left:0,right:0};}
function updateStory(){if(!viewer?.element)return;
 const caption=viewer.element.querySelector('.gp-story-caption'),slide=viewer.currSlide;
const count=viewer.element.querySelector('.gp-story-count');const countText=`${viewer.currIndex+1} / ${photos.length}`;if(count&&count.textContent!==countText)count.textContent=countText;
 const previous=viewer.element.querySelector('.gp-story-prev'),next=viewer.element.querySelector('.gp-story-next');if(previous)previous.disabled=viewer.currIndex===0;if(next)next.disabled=viewer.currIndex===photos.length-1;
 const elapsed=playStarted?performance.now()-playStarted:0,progress=Math.min(1,Math.max(0,1-(playRemaining-elapsed)/slideDuration));
 // Photo progress can pause; the opening title continues on its own document clock.
 if(caption&&slide){if(viewer.currIndex!==Number(caption.dataset.openingIndex))caption.dataset.dismissed='true';const hidden=caption.dataset.dismissed==='true'||slide.currZoomLevel>slide.zoomLevels.initial+.01;caption.hidden=hidden;viewer.element.querySelector('.gp-story-scrim').hidden=hidden;}
 viewer.element.querySelectorAll('.gp-story-segment').forEach((segment,i)=>{segment.querySelector('i').style.transform=`scaleX(${i<viewer.currIndex?1:i===viewer.currIndex&&i===playIndex?progress:0})`;const current=i===viewer.currIndex?'step':'false';if(segment.getAttribute('aria-current')!==current)segment.setAttribute('aria-current',current);});
}
function stopPlayback(){playGeneration++;if(playStarted)playRemaining=Math.max(0,playRemaining-(performance.now()-playStarted));playStarted=0;playing=false;clearTimeout(playTimer);cancelAnimationFrame(progressFrame);playTimer=null;updatePlayback();updateStory();}
function updatePlayback(){for(const b of viewer?.element?.querySelectorAll('.pswp__button--gp-play,.gp-story-play')||[]){b.innerHTML=playing?pauseIcon:playIcon;b.title=playing?'暫停輪播':'播放輪播';b.setAttribute('aria-label',b.title);b.setAttribute('aria-pressed',String(playing));}}
function schedulePlayback(){const generation=++playGeneration;clearTimeout(playTimer);cancelAnimationFrame(progressFrame);if(!playing||!viewer)return;const instance=viewer,index=instance.currIndex;
 if(playIndex!==index){playIndex=index;playRemaining=slideDuration;}else if(playStarted)playRemaining=Math.max(0,playRemaining-(performance.now()-playStarted));playStarted=0;updateStory();
 const current=()=>generation===playGeneration&&playing&&viewer===instance&&instance.currIndex===index;
 const ready=async()=>{if(!current())return;const content=instance.currSlide?.content,img=content?.element;
  if(content?.state==='error'){stopPlayback();return;}
  if(!img?.complete||!img.naturalWidth){playTimer=setTimeout(ready,250);return;}
  try{await img.decode();}catch{if(current())stopPlayback();return;}if(!current())return;
  playStarted=performance.now();const tick=()=>{if(!current())return;updateStory();progressFrame=requestAnimationFrame(tick);};tick();
  playTimer=setTimeout(()=>{if(!current())return;playRemaining=0;playStarted=0;if(instance.currIndex>=photos.length-1){stopPlayback();return;}storyStep(1);},playRemaining);
 };ready();
}
// Keep the previous full photo during loading, then dissolve over the new one.
function storyStep(direction){if(!viewer)return;const instance=viewer,next=instance.currIndex+direction;if(next<0||next>=photos.length)return;
 instance.element.querySelector('.gp-story-transition')?.remove();
 const current=instance.currSlide?.content?.element;let overlay;
 if(desktopMedia.matches&&instance.element.classList.contains('gp-story')&&current?.naturalWidth&&!matchMedia('(prefers-reduced-motion: reduce)').matches){overlay=document.createElement('div');overlay.className='gp-story-transition';overlay.setAttribute('aria-hidden','true');const img=document.createElement('img');img.src=current.currentSrc||current.src;img.alt='';overlay.append(img);instance.element.append(overlay);}
 instance.goTo(next);
 if(overlay){const img=instance.currSlide?.content?.element;Promise.resolve(img?.decode()).catch(()=>{}).then(()=>{if(viewer!==instance||!overlay.isConnected)return;const animation=overlay.animate([{opacity:1},{opacity:0}],{duration:300,easing:'linear'});animation.onfinish=()=>overlay.remove();});}
}
function togglePlayback(){if(playing)stopPlayback();else startPlayback();}
function clearStoryFeedback(){const feedback=viewer?.element?.querySelector('.gp-story-feedback');feedback?.feedbackAnimation?.cancel();}
function togglePhotoPlayback(){
 togglePlayback();const feedback=viewer?.element?.querySelector('.gp-story-feedback');if(!feedback)return;
 clearStoryFeedback();feedback.dataset.action=playing?'play':'pause';
 feedback.innerHTML=playing?playIcon:icon('<path d="M5 5h5v14H5zM14 5h5v14h-5z"/>');
 const reduced=matchMedia('(prefers-reduced-motion: reduce)').matches;
 feedback.feedbackAnimation=feedback.animate([{opacity:1,transform:reduced?'none':'scale(.9)',offset:0},{opacity:1,transform:'none',offset:.25},{opacity:0,transform:reduced?'none':'scale(1.15)',offset:1}],{duration:650,easing:'ease-out'});
}
function startPlayback(){if(!viewer||document.hidden)return;playing=true;if(viewer.currIndex===photos.length-1&&playRemaining<=0)viewer.goTo(0);updatePlayback();schedulePlayback();}
function mountStory(instance){
 const toolbar=document.createElement('div');toolbar.className='gp-story-toolbar';
 const close=document.createElement('button');close.className='gp-story-close';close.setAttribute('aria-label','關閉輪播');close.innerHTML=icon('<path d="m6 6 12 12M18 6 6 18"/>');close.onclick=()=>instance.close();
 const progress=document.createElement('div');progress.className='gp-story-progress';progress.setAttribute('role','group');progress.setAttribute('aria-label','輪播進度');
 photos.forEach((p,i)=>{const segment=document.createElement('span');segment.className='gp-story-segment';segment.setAttribute('aria-label',`第 ${i+1} 張`);segment.append(document.createElement('i'));progress.append(segment);});
 const play=document.createElement('button');play.className='gp-story-play';play.onclick=togglePhotoPlayback;const heading=document.createElement('span');heading.className='gp-story-heading';heading.textContent=root.querySelector('.gp-cover-title h1').textContent;toolbar.append(close,heading,progress,play);
 const caption=document.createElement('div');caption.className='gp-story-caption';caption.dataset.openingIndex=instance.currIndex;
 const title=document.createElement('span');title.textContent=root.querySelector('.gp-cover-title h1').textContent;caption.append(title);
 const scrim=document.createElement('div');scrim.className='gp-story-scrim';scrim.setAttribute('aria-hidden','true');
 const fadeFrames=(start,end)=>[{opacity:0,offset:0},{opacity:0,offset:start/4450},{opacity:1,offset:end/4450},{opacity:1,offset:4000/4450},{opacity:0,offset:1}];
 const motion=title.animate([{transform:'translateY(68px)'},{transform:'translateY(0)'}],{delay:450,duration:450,easing:'cubic-bezier(.4,0,.2,1)',fill:'both'});
 if(matchMedia('(prefers-reduced-motion: reduce)').matches)motion.cancel();
 caption.storyAnimations=[title.animate(fadeFrames(600,825),{duration:4450,fill:'both'}),scrim.animate(fadeFrames(450,900),{duration:4450,fill:'both'}),...(motion.playState==='idle'?[]:[motion])];
 for(const animation of caption.storyAnimations){animation.pause();animation.currentTime=0;}
 const footer=document.createElement('div');footer.className='gp-story-footer';
 const count=document.createElement('span');count.className='gp-story-count';count.setAttribute('role','status');footer.append(count);
 for(const direction of ['prev','next']){const button=document.createElement('button');button.className='gp-story-'+direction;button.setAttribute('aria-label',direction==='prev'?'上一張':'下一張');button.innerHTML=icon('<path d="m9 5 7 7-7 7"/>');button.onclick=()=>{stopPlayback();storyStep(direction==='prev'?-1:1);};footer.append(button);}
 const feedback=document.createElement('div');feedback.className='gp-story-feedback';feedback.setAttribute('aria-hidden','true');
 const panel=document.createElement('div');panel.className='gp-story-panel';panel.setAttribute('aria-hidden','true');
 const album=document.createElement('button');album.className='gp-story-album';album.textContent='查看相簿';album.onclick=()=>instance.close();
 if(canDownload){const menu=document.createElement('details');menu.className='gp-story-menu';const summary=document.createElement('summary');summary.setAttribute('aria-label','輪播照片更多操作');summary.textContent='⋮';const download=document.createElement('button');download.textContent='下載原圖';download.onclick=()=>{menu.open=false;confirm([instance.currIndex]);};menu.append(summary,download);instance.element.append(menu);}
 instance.element.append(panel,scrim,toolbar,caption,feedback,footer,album);
 // Start once the opening image is ready, independently of play/pause controls.
 const beginTitle=()=>{if(caption.storyStarted||!caption.isConnected||viewer!==instance||instance.currIndex!==Number(caption.dataset.openingIndex))return;
  const image=instance.currSlide?.content?.element;if(!image?.complete||!image.naturalWidth)return;caption.storyStarted=true;
  Promise.resolve(image.decode()).catch(()=>{}).then(()=>{if(!caption.isConnected||viewer!==instance||caption.dataset.dismissed==='true')return;const start=document.timeline.currentTime;for(const animation of caption.storyAnimations){animation.play();animation.startTime=start;}});
 };
 instance.on('loadComplete',beginTitle);instance.on('destroy',()=>{for(const animation of caption.storyAnimations)animation.cancel();});beginTitle();updatePlayback();updateStory();
}
document.addEventListener('visibilitychange',()=>{if(document.hidden)stopPlayback();});
const cover=photos.find(p=>p.height>p.width)||photos[0];
// Presentation grouping only: server order and original files are never written.
function groupPhotoRows(items){
 const pending=[...items],rows=[],portrait=p=>p.height>p.width;
 const tripleAt=start=>pending.length>=start+3&&pending.slice(start,start+3).every(portrait);
 while(pending.length){
  if(tripleAt(0)){rows.push(pending.splice(0,3));continue;}
  if(!portrait(pending[0])&&tripleAt(1)){
   const landscape=pending.findIndex((p,i)=>i>3&&!portrait(p));
   if(landscape<0){rows.push(pending.splice(1,3));continue;}
   const partner=pending.splice(landscape,1)[0];rows.push([pending.shift(),partner]);continue;
  }
  if(portrait(pending[0])){
   const landscape=pending.findIndex(p=>!portrait(p));
   if(landscape>=0){const partner=pending.splice(landscape,1)[0];rows.push([pending.shift(),partner]);}
   else rows.push([pending.shift()]);
  }else rows.push(pending.splice(0,Math.min(2,pending.length)));
 }
 return rows;
}
const mobileRows=groupPhotoRows(photos);
photos.splice(0,photos.length,...mobileRows.flat());

root.innerHTML=`<header><div class="gp-normal-tools"><a href="/wedding/gallery/" aria-label="返回所有相簿">${icon('<path d="M19 12H5m7-7-7 7 7 7"/>')}</a>${canDownload?'':'<span>只限瀏覽</span>'}</div><div class="gp-selection" hidden><button id="gp-cancel" aria-label="取消所有選取">×</button><span id="gp-count" role="status"></span><button id="gp-all" type="button">全選</button><details><summary aria-label="已選照片的更多操作">更多 ⋮</summary><div><button id="gp-batch" disabled>下載</button></div></details></div></header><div class="gp-cover" style="--gp-cover-ratio:${cover?cover.width/cover.height:1}">${cover?'<img alt="相簿封面">':''}${photos.length?`<button id="gp-play" aria-label="播放相簿輪播" title="播放相簿輪播">${playIcon}</button>`:''}<div class="gp-cover-title"><h1>${escapeHTML(boot.album.title)}</h1><p>${photos.length} 張照片</p><span class="gp-private">僅限受邀家庭成員</span></div></div>${bulkEnabled?'<div class="gp-actions"><button id="gp-select">選取照片</button><button id="gp-download">下載整本相簿</button></div>':''}<div class="gp-grid" aria-label="相簿照片"></div><p class="gp-status" role="status" aria-live="polite"></p>`;
const grid=root.querySelector('.gp-grid'),status=root.querySelector('.gp-status');
const desktopTools=document.createElement('div');desktopTools.className='gp-desktop-tools';
const desktopPlay=document.createElement('button');desktopPlay.id='gp-desktop-play';desktopPlay.innerHTML=playIcon;desktopPlay.title='播放相簿輪播';desktopPlay.setAttribute('aria-label',desktopPlay.title);desktopPlay.onclick=()=>open(0,true);desktopTools.append(desktopPlay);
if(bulkEnabled){const menu=document.createElement('details');menu.id='gp-album-menu';menu.innerHTML='<summary aria-label="相簿更多操作">⋮</summary><div><button data-album-action="download">全部下載</button><button data-album-action="select">選取照片</button></div>';menu.onclick=e=>{const action=e.target.dataset.albumAction;if(!action)return;menu.open=false;root.querySelector(action==='select'?'#gp-select':'#gp-download').click();};desktopTools.append(menu);}
root.querySelector('.gp-normal-tools').append(desktopTools);
root.querySelector('#gp-play')?.addEventListener('click',()=>open(0,true));
photos.forEach((p,i)=>{
 const card=document.createElement('article');card.className='gp-photo';card.dataset.index=i;card.dataset.photoId=p.id;
 const button=document.createElement('button');button.className='gp-open';button.setAttribute('aria-label','查看 '+p.name);
 const img=document.createElement('img');img.alt=p.name;img.loading='lazy';img.decoding='async';button.append(img);button.onclick=()=>{if(selecting)toggle(i);else open(i);};card.append(button);
 if(bulkEnabled){const label=document.createElement('label');label.className='gp-pick';const input=document.createElement('input');input.type='checkbox';input.className='gp-mark';input.setAttribute('aria-label','選取 '+p.name);input.onchange=()=>toggle(i);label.append(input);card.append(label);}
 const peek=document.createElement('button');peek.className='gp-peek';peek.innerHTML='<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="10" cy="10" r="6"></circle><path d="M14.5 14.5 20 20M7 10h6M10 7v6"></path></svg>';peek.setAttribute('aria-label','放大查看 '+p.name);peek.onclick=()=>open(i);card.append(peek);grid.append(card);
});
const cards=[...grid.children];let rowSignature='';
function desktopRows(items,width){const rows=[];let start=0;while(start<items.length){let sum=0,best=1,score=Infinity;for(let count=1;count<=Math.min(8,items.length-start);count++){sum+=items[start+count-1].width/items[start+count-1].height;const height=(width-4*(count-1))/sum;const distance=Math.abs(Math.log(height/320))+(count===1?.25:0);if(distance<score){score=distance;best=count;}}rows.push(items.slice(start,start+best));start+=best;}return rows;}
function layout(){if(root.closest('[hidden]'))return;const width=grid.clientWidth,target=desktopMedia.matches?320:width<600?185:270,gap=parseFloat(getComputedStyle(grid).rowGap)||4;const rows=desktopMedia.matches?desktopRows(photos,width):mobileRows,signature=rows.map(row=>row.length).join(',');
 if(signature!==rowSignature){rowSignature=signature;grid.replaceChildren();let index=0;for(const row of rows){const element=document.createElement('div');element.className='gp-row';for(const p of row)element.append(cards[index++]);grid.append(element);}}
 root.querySelector('.gp-cover').hidden=selecting&&!desktopMedia.matches;
 let i=0;for(const row of rows){const sum=row.reduce((n,p)=>n+p.width/p.height,0),height=(width-gap*(row.length-1))/sum,h=(row.length===1||desktopMedia.matches&&row===rows[rows.length-1])?Math.min(target,height):height;
  for(const p of row){const card=cards[i++];card.style.width=(h*p.width/p.height-.03)+'px';card.style.height=h+'px';const img=card.querySelector('.gp-open img');img.sizes=card.style.width;if(!img.srcset&&p.image)applySource(img,p);}
 }
}
new ResizeObserver(layout).observe(grid);
function keepPosition(change){const anchor=[...grid.children].find(el=>el.getBoundingClientRect().bottom>64);const before=anchor?.getBoundingClientRect().top;change();if(anchor&&Number.isFinite(before))scrollBy(0,anchor.getBoundingClientRect().top-before);}
function syncViewerSelection(){if(!viewer?.element)return;const pick=viewer.element.querySelector('.pswp__button--gp-pick'),count=viewer.element.querySelector('.pswp__gp-selected');if(pick){const checked=selected.has(viewer.currIndex);pick.textContent=checked?'已選取 ✓':'選取 ○';pick.setAttribute('aria-pressed',String(checked));}if(count)count.textContent='已選取 '+selected.size+' 張';}
function renderSelection(){keepPosition(()=>{root.classList.toggle('selecting',selecting);root.querySelector('.gp-normal-tools').hidden=selecting;root.querySelector('.gp-selection').hidden=!selecting;root.querySelector('.gp-cover').hidden=selecting&&!desktopMedia.matches;const actions=root.querySelector('.gp-actions');if(actions)actions.hidden=selecting;for(const [i,card] of cards.entries()){card.classList.toggle('selected',selected.has(i));const checkbox=card.querySelector('input');if(checkbox)checkbox.checked=selected.has(i);}root.querySelector('#gp-count').textContent='已選取 '+selected.size+' 張相片';root.querySelector('#gp-batch').disabled=selected.size<2;const all=root.querySelector('#gp-all');if(all){const full=photos.length>0&&selected.size===photos.length;all.textContent=full?'取消全選':'全選';all.setAttribute('aria-pressed',String(full));}const menu=root.querySelector('.gp-selection details');menu.hidden=selected.size<2;if(menu.hidden)menu.open=false;});syncViewerSelection();}
function toggle(i){if(!canDownload||!bulkEnabled)return;selecting=true;if(selected.has(i))selected.delete(i);else selected.add(i);renderSelection();}
if(bulkEnabled){root.querySelector('#gp-select').onclick=()=>{selecting=true;selected.clear();renderSelection();};root.querySelector('#gp-cancel').onclick=()=>{selecting=false;selected.clear();root.querySelector('.gp-selection details').open=false;renderSelection();};root.querySelector('#gp-batch').onclick=()=>{root.querySelector('.gp-selection details').open=false;confirm([...selected]);};root.querySelector('#gp-download').onclick=()=>confirm(photos.map((p,i)=>i));root.querySelector('#gp-all').onclick=()=>{if(selected.size===photos.length)selected.clear();else photos.forEach((p,i)=>selected.add(i));renderSelection();};}
const dialog=document.createElement('dialog');dialog.className='gp-dialog';dialog.innerHTML='<h2>下載前，請先確認</h2><p class="gp-scope"></p><p>照片僅供家庭成員私人保存與欣賞；未經相關當事人同意，請勿公開發布、轉傳至家庭範圍外或作商業使用。</p><label><input type="checkbox">我已閱讀並同意私人使用範圍。</label><p class="gp-plan" hidden></p><p class="gp-error" role="alert"></p><div class="gp-buttons"><button class="gp-no">取消</button><button class="gp-alt" hidden disabled></button><button class="gp-yes" disabled>同意並下載</button></div>';document.body.append(dialog);
// GA53: on iPhone/iPad the original is read into the page and handed to the share sheet ("儲存影像"), so it lands in
// the Photos app; several photos go in batches of SHARE_BATCH (each batch needs one tap, an iOS rule). Elsewhere, and
// whenever the photo cannot be read (storage not allowing this site), the previous download / ZIP is used.
const SHARE_BATCH=20,SHARE_MANY=100;
const canSaveToPhotos=(()=>{try{const ios=/iPhone|iPad|iPod/.test(navigator.userAgent)||(navigator.platform==='MacIntel'&&navigator.maxTouchPoints>1);return ios&&!!navigator.canShare&&navigator.canShare({files:[new File([''],'photo.jpg',{type:'image/jpeg'})]});}catch{return false;}})();
function confirm(ids){if(!canDownload||!ids.length)return;stopPlayback();scope=ids;
 const bytes=ids.reduce((n,i)=>n+photos[i].size,0),batches=Math.ceil(ids.length/SHARE_BATCH),yes=dialog.querySelector('.gp-yes'),alt=dialog.querySelector('.gp-alt'),plan=dialog.querySelector('.gp-plan');
 let text,primary,secondary=null,note='';
 if(ids.length===1){text=photos[ids[0]].name+'（原圖 '+formatBytes(bytes)+'）';primary=['同意並下載',canSaveToPhotos?'photos':'file'];}
 else if(!canSaveToPhotos){text=ids.length+' 張原圖，將打包成一個 ZIP（約 '+formatBytes(bytes)+'）';primary=['同意並下載','zip'];}
 else if(ids.length>SHARE_MANY){text=ids.length+' 張原圖（約 '+formatBytes(bytes)+'）';primary=['下載 ZIP','zip'];secondary=['仍要分 '+batches+' 批存到照片','photos'];note='張數較多（'+batches+' 批），建議下載 ZIP，最好用電腦。也可以分批存進手機相簿，每批最多 '+SHARE_BATCH+' 張，每批按一次。';}
 else{text=ids.length+' 張原圖（約 '+formatBytes(bytes)+'）';primary=[batches>1?'開始準備第 1 批':'開始準備','photos'];secondary=['改為下載 ZIP','zip'];note=batches>1?'會分 '+batches+' 批存進手機相簿，每批最多 '+SHARE_BATCH+' 張，每批按一次「儲存到照片」。':'準備好後按一次「儲存到照片」，就會存進手機相簿。';}
 dialog.querySelector('.gp-scope').textContent=text;yes.textContent=primary[0];yes.dataset.mode=primary[1];alt.hidden=!secondary;if(secondary){alt.textContent=secondary[0];alt.dataset.mode=secondary[1];}
 plan.hidden=!note;plan.textContent=note;dialog.classList.toggle('gp-choice',!!secondary);
 dialog.querySelector('input').checked=false;yes.disabled=alt.disabled=true;dialog.querySelector('.gp-error').textContent='';dialog.showModal();}
dialog.querySelector('input').onchange=e=>{dialog.querySelector('.gp-yes').disabled=dialog.querySelector('.gp-alt').disabled=!e.target.checked;};dialog.querySelector('.gp-no').onclick=()=>dialog.close();dialog.addEventListener('close',()=>viewer?.element?.focus({preventScroll:true}));
async function grant(photo,signal){const response=await fetch('/wedding/gallery/api/download.php',{method:'POST',signal,headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({photo_id:photo.id,accepted:true,terms_version:'2026-12-12-v1'})});
 if(response.status===401){location.assign('/wedding/gallery/login.php');throw Error('請重新登入');}const r=await response.json().catch(()=>({}));if(!response.ok||!r.ok)throw Error(r.error||'下載失敗');return r.data;}
function clickLink(href,name){const a=document.createElement('a');a.href=href;a.rel='noreferrer';if(name)a.download=name;document.body.append(a);a.click();a.remove();}
async function runDownload(mode,button){button.disabled=true;try{
 if(mode==='zip'){await startArchive(scope);dialog.close();return;}
 if(mode==='photos'){const ids=[...scope].sort((a,b)=>a-b);dialog.close();saveToPhotos(ids,0);return;}
 clickLink((await grant(photos[scope[0]])).url);dialog.close();status.textContent='已發出原圖下載授權。';
}catch(error){dialog.querySelector('.gp-error').textContent=error.message;button.disabled=false;}}
dialog.querySelector('.gp-yes').onclick=e=>runDownload(e.currentTarget.dataset.mode,e.currentTarget);
dialog.querySelector('.gp-alt').onclick=e=>runDownload(e.currentTarget.dataset.mode,e.currentTarget);
const saveDialog=document.createElement('dialog');saveDialog.className='gp-dialog gp-save';document.body.append(saveDialog);
let saveRun=null;
const saveDetail=(single,part,from,to)=>single?photos[part[0]].name:`第 ${from}–${to} 張`;
function saveView(html){saveDialog.innerHTML=html;if(!saveDialog.open)saveDialog.showModal();return saveDialog;}
saveDialog.addEventListener('close',()=>{saveRun?.controller.abort();saveRun=null;});
function saveFinished(ids,single){saveDialog.close();status.textContent=single?'照片已存進「照片」App。':`全部 ${ids.length} 張已存進「照片」App。`;if(selecting){selecting=false;selected.clear();renderSelection();}}
function saveFailed(ids,batch,message){const single=ids.length===1,rest=ids.slice(batch*SHARE_BATCH);
 const box=saveView(`<h2>無法直接存到相簿</h2><p>${escapeHTML(message)}</p><p class="gp-save-note">${single?'可以改用一般下載，照片會存到「檔案」App 的「下載項目」。':'可以改用 ZIP 下載剩下的 '+rest.length+' 張（存到「檔案」App）。'}</p><p class="gp-error" role="alert"></p><div class="gp-buttons"><button class="gp-save-close">關閉</button><button class="gp-save-fallback gp-primary">${single?'改為下載檔案':'改為下載 ZIP'}</button></div>`);
 box.querySelector('.gp-save-close').onclick=()=>saveDialog.close();
 box.querySelector('.gp-save-fallback').onclick=async e=>{e.currentTarget.disabled=true;try{if(single)clickLink((await grant(photos[ids[0]])).url);else await startArchive(rest);saveDialog.close();}catch(error){box.querySelector('.gp-error').textContent=error.message;e.currentTarget.disabled=false;}};}
async function saveToPhotos(ids,batch){
 const single=ids.length===1,total=Math.ceil(ids.length/SHARE_BATCH),part=ids.slice(batch*SHARE_BATCH,(batch+1)*SHARE_BATCH),from=batch*SHARE_BATCH+1,to=from+part.length-1;
 const controller=new AbortController(),run={controller};saveRun?.controller.abort();saveRun=run;
 const bytes=Math.max(1,part.reduce((n,i)=>n+photos[i].size,0));let loaded=0,done=0;
 const box=saveView(`<h2>${single?'正在準備原圖':`正在準備第 ${batch+1} / ${total} 批`}</h2><p class="gp-save-detail"></p><div class="gp-save-bar" aria-hidden="true"><i></i></div><p class="gp-save-note">請保持此畫面開啟</p><div class="gp-buttons"><button class="gp-save-close">取消</button></div>`);
 box.querySelector('.gp-save-close').onclick=()=>saveDialog.close();
 const detail=box.querySelector('.gp-save-detail'),bar=box.querySelector('.gp-save-bar i');
 const update=()=>{detail.textContent=single?`${photos[part[0]].name}・${(loaded/1e6).toFixed(1)} / ${formatBytes(bytes)}`:`第 ${from}–${to} 張・已完成 ${done} / ${part.length} 張`;bar.style.transform=`scaleX(${Math.min(1,loaded/bytes)})`;};update();
 const files=new Array(part.length);let next=0;
 const worker=async()=>{while(next<part.length&&!controller.signal.aborted){const k=next++,photo=photos[part[k]];
  const res=await fetch((await grant(photo,controller.signal)).url,{signal:controller.signal,credentials:'omit',cache:'no-store'});if(!res.ok||!res.body)throw Error('原圖下載失敗（'+res.status+'）');
  const reader=res.body.getReader(),chunks=[];for(;;){const {done:end,value}=await reader.read();if(end)break;chunks.push(value);loaded+=value.length;update();}
  const type=(res.headers.get('content-type')||'').startsWith('image/')?res.headers.get('content-type'):'image/jpeg';files[k]=new File(chunks,photo.name,{type});done++;update();}};
 try{await Promise.all(Array.from({length:Math.min(3,part.length)},worker));}
 catch(error){if(controller.signal.aborted||saveRun!==run)return;saveFailed(ids,batch,error instanceof TypeError?'這個網路或瀏覽器無法在頁面中讀取原圖。':error.message);return;}
 if(controller.signal.aborted||saveRun!==run)return;
 const word=part.length>1?`儲存 ${part.length} 張影像`:'儲存影像';
 const ready=saveView(`<h2>${single?'原圖已準備好':total>1?`第 ${batch+1} / ${total} 批已準備好`:`${part.length} 張已準備好`}</h2><p class="gp-save-detail">${escapeHTML(saveDetail(single,part,from,to))}${single?'・'+formatBytes(bytes):`，共 ${part.length} 張`}</p><p>按下方按鈕，在選單中選「${word}」，照片就會存進「照片」App。</p><p class="gp-error" role="alert"></p><button class="gp-save-share gp-primary">儲存${single?'':' '+part.length+' 張'}到照片</button>${single?'<button class="gp-save-file gp-link">改為下載檔案</button>':''}<button class="gp-save-close gp-link">${single?'關閉':'稍後再繼續'}</button>`);
 ready.querySelector('.gp-save-close').onclick=()=>{saveDialog.close();if(!single)status.textContent=`已存 ${batch*SHARE_BATCH} / ${ids.length} 張；要繼續請重新選取剩下的照片。`;};
 ready.querySelector('.gp-save-file')?.addEventListener('click',()=>{const url=URL.createObjectURL(files[0]);clickLink(url,files[0].name);setTimeout(()=>URL.revokeObjectURL(url),60000);saveDialog.close();status.textContent='照片已下載到「檔案」App 的「下載項目」。';});
 ready.querySelector('.gp-save-share').onclick=async e=>{const button=e.currentTarget;button.disabled=true;
  try{await navigator.share({files});}catch(error){button.disabled=false;if(error.name==='AbortError')return;ready.querySelector('.gp-error').textContent='無法開啟分享選單：'+(error.message||error.name);return;}
  if(to>=ids.length){saveFinished(ids,single);return;}
  const nextTo=Math.min(ids.length,to+SHARE_BATCH),doneBox=saveView(`<h2>第 ${batch+1} 批已存好</h2><p>已存 ${to} / ${ids.length} 張。</p><div class="gp-save-bar gp-save-ok" aria-hidden="true"><i style="transform:scaleX(${to/ids.length})"></i></div><button class="gp-save-next gp-primary">準備下一批（第 ${to+1}–${nextTo} 張）</button><button class="gp-save-close gp-link">稍後再繼續</button>`);
  doneBox.querySelector('.gp-save-next').onclick=()=>saveToPhotos(ids,batch+1);
  doneBox.querySelector('.gp-save-close').onclick=()=>{saveDialog.close();status.textContent=`已存 ${to} / ${ids.length} 張；要繼續請重新選取剩下的照片。`;};};
}
let opening=false;
// GA54: like Google Photos, the viewer opens at once from the thumbnail already on screen (zoom out of the grid,
// thumbnail shown enlarged while the sharp image loads) and zooms back into the grid on close. The slideshow keeps
// its fade. A thumbnail that is not loaded or not on screen falls back to a fade.
const thumbOf=i=>cards[i]?.querySelector('.gp-open img');
const thumbShown=img=>{if(!img||!img.complete||!img.naturalWidth)return false;const r=img.getBoundingClientRect();return r.width>0&&r.bottom>0&&r.top<innerHeight;};
async function open(index,autoplay=false){if(viewer||opening||!photos[index])return;opening=true;try{const ready=authorize(photos[index]);if(autoplay||!thumbShown(thumbOf(index)))await ready;else ready.catch(()=>{});const {default:PhotoSwipe}=await import('/wedding/assets/vendor/photoswipe/photoswipe.esm.min.js');viewer=new PhotoSwipe({dataSource:photos.map((p,i)=>{const img=thumbOf(i);return {src:p.full,msrc:img&&img.complete&&img.naturalWidth?img.currentSrc:undefined,element:img||undefined,width:p.width,height:p.height,alt:p.name,photoId:p.id};}),index,mainClass:'gp-swipe'+(autoplay?' gp-story':'')+(selecting?' gp-selection-viewer':''),bgOpacity:1,showHideAnimationType:autoplay?'fade':'zoom',showAnimationDuration:220,hideAnimationDuration:220,initialZoomLevel:'fit',secondaryZoomLevel:1,maxZoomLevel:2,loop:false,wheelToZoom:true,imageClickAction:autoplay?togglePhotoPlayback:false,tapAction:autoplay?((point,event)=>{if(event.target.closest('.pswp__img'))togglePhotoPlayback();}):false,doubleTapAction:false,bgClickAction:false,arrowPrevSVG:chevronIcon,arrowNextSVG:chevronIcon,closeTitle:'返回相簿',zoomTitle:'放大或縮小',arrowPrevTitle:'上一張',arrowNextTitle:'下一張',paddingFn:viewport=>autoplay?storyPadding(viewport):({top:desktopMedia.matches?0:60,bottom:desktopMedia.matches?0:60,left:innerWidth<600?44:52,right:innerWidth<600?44:52})});
const instance=viewer,retriedImages=new Set();
// Zoom back only into a thumbnail that is loaded and visible: scroll the grid to the current photo first.
instance.addFilter('thumbEl',(el,data,i)=>{if(autoplay)return null;const img=thumbOf(i);if(img){const r=img.getBoundingClientRect();if(r.bottom<=0||r.top>=innerHeight)img.scrollIntoView({block:'center',behavior:'instant'});}return thumbShown(img)?img:null;});
// GA54: arrow buttons and keys switch with a short slide + cross-fade (about 0.3 s, like Google Photos); PhotoSwipe
// would cut straight to the next photo. Swiping keeps following the finger; the slideshow keeps its own transition.
if(!autoplay){const jump=instance.goTo.bind(instance),reduce=matchMedia('(prefers-reduced-motion: reduce)');let running=[];
 const step=dir=>{const target=instance.potentialIndex+dir;if(target<0||target>=instance.getNumItems())return;
  for(const a of running)a.finish();running=[];
  const from=instance.currSlide,shown=from?.holderElement?.querySelector('.pswp__img:not(.pswp__img--placeholder)[src]')||from?.holderElement?.querySelector('.pswp__img');
  if(reduce.matches||!shown||(from&&from.currZoomLevel>from.zoomLevels.initial+.01)){jump(target);return;}
  const r=shown.getBoundingClientRect(),ghost=shown.cloneNode(false);ghost.removeAttribute('srcset');ghost.src=shown.currentSrc||shown.src;ghost.className='gp-switch-ghost';ghost.setAttribute('aria-hidden','true');
  Object.assign(ghost.style,{left:r.left+'px',top:r.top+'px',width:r.width+'px',height:r.height+'px'});instance.scrollWrap.querySelector('.pswp__container').after(ghost);
  jump(target);const holder=instance.currSlide?.holderElement,d=Math.round(Math.min(288,innerWidth*.2))*dir,timing={duration:300,easing:'cubic-bezier(0.2,0,0,1)'};
  const out=ghost.animate([{translate:'0 0',opacity:1},{translate:`${-d}px 0`,opacity:0}],timing);out.finished.catch(()=>{}).finally(()=>ghost.remove());running.push(out);
  if(holder)running.push(holder.animate([{translate:`${d}px 0`,opacity:0},{translate:'0 0',opacity:1}],timing));};
 instance.next=()=>step(1);instance.prev=()=>step(-1);instance.on('destroy',()=>{for(const a of running)a.finish();});}
instance.addFilter('placeholderSrc',(src,content)=>{const img=thumbOf(content.index);return img&&img.complete&&img.naturalWidth?img.currentSrc:src;});
// Authorize each slide right before PhotoSwipe loads it (neighbours, long stays, slideshow).
instance.on('contentLoadImage',event=>{const {content,isLazy}=event,photo=photoById.get(content.data.photoId);if(!photo)return;
 if(photo.authorizedUntil>Date.now()&&photo.full){content.data.src=photo.full;return;}
 event.preventDefault();authorize(photo).then(p=>{content.data.src=p.full;if(viewer===instance&&content.element)content.loadImage(isLazy);}).catch(()=>{if(viewer===instance)content.onError();});});
instance.on('loadError',({content})=>{const photo=photoById.get(content.data.photoId);if(!photo||retriedImages.has(photo.id)||viewer!==instance)return;retriedImages.add(photo.id);photo.authorizedUntil=0;instance.refreshSlideContent(content.index);});
instance.on('uiRegister',()=>instance.ui.registerElement({name:'gp-play',order:9,isButton:true,tagName:'button',html:playIcon,title:'播放輪播',onClick:()=>{if(playing)stopPlayback();else startPlayback();}}));
instance.on('afterInit',()=>{playIndex=-1;playRemaining=slideDuration;playStarted=0;if(autoplay)mountStory(instance);updatePlayback();if(autoplay)startPlayback();});
let touchOrigin=null;
instance.on('pointerDown',e=>{const event=e.originalEvent;if(event?.target?.closest('button'))return;if(autoplay)touchOrigin={x:event.clientX,y:event.clientY};else stopPlayback();});
instance.on('pointerMove',e=>{if(autoplay&&touchOrigin&&Math.hypot(e.originalEvent.clientX-touchOrigin.x,e.originalEvent.clientY-touchOrigin.y)>8)stopPlayback();});
instance.on('zoomPanUpdate',()=>{if(instance.currSlide?.currZoomLevel>instance.currSlide?.zoomLevels.initial+.01)stopPlayback();updateStory();});
instance.on('resize',()=>{instance.element.querySelector('.gp-story-transition')?.remove();updateStory();});
// Mobile browser chrome/device metrics may settle after the first resize event.
let viewportFrame=0;
const syncViewport=()=>{cancelAnimationFrame(viewportFrame);viewportFrame=requestAnimationFrame(()=>{viewportFrame=requestAnimationFrame(()=>{
 if(viewer!==instance||instance.isDestroying||!instance.element?.isConnected)return;
 if(instance.viewportSize.x!==document.documentElement.clientWidth||instance.viewportSize.y!==innerHeight)instance.updateSize(true);
 });});};
window.addEventListener('resize',syncViewport);window.visualViewport?.addEventListener('resize',syncViewport);
instance.on('destroy',()=>{cancelAnimationFrame(viewportFrame);window.removeEventListener('resize',syncViewport);window.visualViewport?.removeEventListener('resize',syncViewport);});
instance.on('close',()=>{clearStoryFeedback();stopPlayback();});
if(canDownload&&selecting)instance.on('uiRegister',()=>{
 instance.ui.registerElement({name:'gp-selected',order:7,isButton:false,tagName:'span',html:'已選取 '+selected.size+' 張'});
 instance.ui.registerElement({name:'gp-pick',order:8,isButton:true,tagName:'button',html:'選取 ○',title:'選取這張照片',onClick:()=>toggle(instance.currIndex)});
});

if(canDownload)instance.on('uiRegister',()=>instance.ui.registerElement({name:'gp-more',order:20,isButton:true,tagName:'button',html:'更多 ⋮',title:'更多操作',onClick:()=>{let menu=instance.element.querySelector('.gp-view-menu');if(!menu){menu=document.createElement('div');menu.className='gp-view-menu';const b=document.createElement('button');b.textContent='下載原圖';b.onclick=()=>{menu.hidden=true;confirm([instance.currIndex]);};menu.append(b);instance.element.append(menu);}else menu.hidden=!menu.hidden;}}));
instance.on('change',()=>{clearStoryFeedback();for(const menu of instance.element.querySelectorAll('.gp-story-menu[open]'))menu.open=false;if(!playing&&playIndex!==instance.currIndex){playIndex=instance.currIndex;playRemaining=slideDuration;playStarted=0;}schedulePlayback();updateStory();syncViewerSelection();const menu=instance.element.querySelector('.gp-view-menu');if(menu)menu.hidden=true;});instance.on('destroy',()=>{stopPlayback();const last=instance.currIndex;viewer=null;(autoplay?root.querySelector(desktopMedia.matches?'#gp-desktop-play':'#gp-play'):cards[last]?.querySelector('.gp-open'))?.focus({preventScroll:true});});instance.init();syncViewerSelection();
}catch(error){status.textContent='照片暫時無法載入，請重新整理後再試。';}finally{opening=false;}}
root.addEventListener('click',e=>{if(!e.target.closest('details'))for(const details of root.querySelectorAll('details[open]'))details.open=false;});
document.addEventListener('keydown',e=>{if(e.key!=='Escape')return;const menus=[...root.querySelectorAll('details[open]'),...(viewer?.element?.querySelectorAll('.gp-story-menu[open]')||[])],viewMenu=viewer?.element?.querySelector('.gp-view-menu:not([hidden])');if(menus.length||viewMenu){e.preventDefault();e.stopImmediatePropagation();for(const menu of menus)menu.open=false;if(viewMenu)viewMenu.hidden=true;}},true);
desktopMedia.addEventListener('change',()=>{layout();});
renderSelection();layout();
if(!photos.length){desktopPlay.disabled=true;status.textContent='此相簿目前沒有照片。';}
// GA36: real ZIP downloads — background job, progress polling, re-authorized download.
const termsVersion='2026-12-12-v1';
const formatBytes=n=>n>=1e9?(n/1e9).toFixed(2)+' GB':Math.max(1,Math.round(n/1e6))+' MB';
const archivePanel=document.createElement('div');archivePanel.className='gp-archive';archivePanel.hidden=true;archivePanel.setAttribute('role','status');archivePanel.setAttribute('aria-live','polite');
archivePanel.innerHTML='<div class="gp-archive-text"><strong></strong><span></span></div><div class="gp-archive-bar" aria-hidden="true"><i></i></div><div class="gp-archive-actions"><button class="gp-archive-go" hidden>下載 ZIP</button><button class="gp-archive-retry" hidden>重新打包</button><button class="gp-archive-close" aria-label="關閉 ZIP 狀態">×</button></div>';
document.body.append(archivePanel);
let archiveJob=null,archiveScope=null,archiveTimer=null,archiveFailures=0;
async function archiveRequest(body){const response=await fetch('/wedding/gallery/api/archive.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)});
 if(response.status===401){location.assign('/wedding/gallery/login.php');throw Error('請重新登入');}
 const r=await response.json().catch(()=>({}));if(!response.ok||!r.ok)throw Error(r.error||'ZIP 暫時無法處理');return r.data;}
function renderArchive(job,note=''){archiveJob=job;archivePanel.hidden=false;archivePanel.dataset.state=job.status;
 const [title,detail]=archivePanel.querySelectorAll('.gp-archive-text>*'),bar=archivePanel.querySelector('.gp-archive-bar'),size=formatBytes(job.bytes);
 archivePanel.querySelector('.gp-archive-go').hidden=job.status!=='done';archivePanel.querySelector('.gp-archive-retry').hidden=!['failed','expired'].includes(job.status);bar.hidden=!['queued','running'].includes(job.status);
 if(job.status==='queued'){title.textContent='正在準備 ZIP';detail.textContent=`${job.count} 張 · 約 ${size} · 排隊中`;}
 else if(job.status==='running'){title.textContent='正在準備 ZIP';detail.textContent=`已完成 ${job.done} / ${job.count} 張 · 約 ${size}`;}
 else if(job.status==='done'){title.textContent='ZIP 已準備好';detail.textContent=`${job.count} 張 · ${size} · 1 小時內可下載`;}
 else if(job.status==='expired'){title.textContent='ZIP 已過期';detail.textContent='請重新打包後下載。';}
 else{title.textContent='ZIP 準備失敗';detail.textContent=job.error||'請重新打包。';}
 bar.querySelector('i').style.transform=`scaleX(${job.count?Math.min(1,job.done/job.count):0})`;if(note)detail.textContent=note;}
function pollArchive(){clearTimeout(archiveTimer);if(!archiveJob||!['queued','running'].includes(archiveJob.status))return;
 archiveTimer=setTimeout(async()=>{try{const response=await fetch('/wedding/gallery/api/archive.php?id='+encodeURIComponent(archiveJob.id),{credentials:'same-origin',cache:'no-store'});
  if(response.status===401){location.assign('/wedding/gallery/login.php');return;}const r=await response.json();if(!response.ok||!r.ok)throw Error(r.error);archiveFailures=0;renderArchive(r.data);}
  catch{archiveFailures++;renderArchive(archiveJob,'連線不穩，持續確認進度中…');}pollArchive();},Math.min(10000,2000*(1+archiveFailures)));}
async function startArchive(indexes){const all=indexes.length===photos.length,body={action:'create',album_id:boot.album.id,accepted:true,terms_version:termsVersion,all};if(!all)body.photo_ids=indexes.map(i=>photos[i].id);
 const job=await archiveRequest(body);archiveScope=[...indexes];renderArchive(job);pollArchive();if(selecting){selecting=false;selected.clear();renderSelection();}}
archivePanel.querySelector('.gp-archive-go').onclick=async e=>{const button=e.currentTarget;button.disabled=true;try{const r=await archiveRequest({action:'download',job_id:archiveJob.id});const a=document.createElement('a');a.href=r.url;a.rel='noreferrer';document.body.append(a);a.click();a.remove();renderArchive(archiveJob,'已發出 ZIP 下載授權，請留意瀏覽器的下載項目。');}
 catch(error){renderArchive({...archiveJob,status:/過期/.test(error.message)?'expired':'failed',error:error.message});}finally{button.disabled=false;}};
archivePanel.querySelector('.gp-archive-retry').onclick=async e=>{if(!archiveScope)return;const button=e.currentTarget;button.disabled=true;try{await startArchive(archiveScope);}catch(error){renderArchive({...archiveJob,status:'failed',error:error.message});}finally{button.disabled=false;}};
archivePanel.querySelector('.gp-archive-close').onclick=()=>{clearTimeout(archiveTimer);archivePanel.hidden=true;};

// Grid images: authorize when near the viewport. GA50: a photo that fails to load is retried with a fresh URL after
// 1, 3 and 8 seconds; if it still fails it is tried again when the network comes back or the page is shown again.
const failedImages=new Set();
function showGrid(img,photo,attempt=0){
 authorize(photo,attempt>0).then(p=>{img.onerror=()=>{img.onerror=null;retryGrid(img,photo,attempt);};img.onload=()=>img.closest('.gp-photo')?.classList.remove('gp-failed');applySource(img,p);}).catch(()=>retryGrid(img,photo,attempt));
}
function retryGrid(img,photo,attempt){
 if(attempt<3){setTimeout(()=>showGrid(img,photo,attempt+1),[1000,3000,8000][attempt]);return;}
 img.removeAttribute('srcset');img.removeAttribute('src');img.closest('.gp-photo')?.classList.add('gp-failed');failedImages.add(img);
}
function retryFailed(){for(const img of failedImages){failedImages.delete(img);showGrid(img,photos[Number(img.closest('[data-index]').dataset.index)],1);}if(coverFailed)loadCover(1);}
addEventListener('online',retryFailed);document.addEventListener('visibilitychange',()=>{if(!document.hidden)retryFailed();});
const thumbObserver=new IntersectionObserver(entries=>{for(const entry of entries){if(!entry.isIntersecting)continue;thumbObserver.unobserve(entry.target);
 const img=entry.target;showGrid(img,photos[Number(img.closest('[data-index]').dataset.index)]);}},{rootMargin:'300px 0px'});
for(const card of cards)thumbObserver.observe(card.querySelector('.gp-open img'));
const coverImage=root.querySelector('.gp-cover>img');
// GA38: covers use the 2048px medium when available.
let coverFailed=false;
function loadCover(attempt=0){coverFailed=false;
 authorize(cover,attempt>0).then(p=>{coverImage.onerror=()=>{coverImage.onerror=null;retryCover(attempt);};coverImage.onload=()=>{if(status.textContent.startsWith('封面暫時'))status.textContent='';};coverImage.src=p.medium||p.full;}).catch(()=>retryCover(attempt));
}
function retryCover(attempt){if(attempt<3){setTimeout(()=>loadCover(attempt+1),[1000,3000,8000][attempt]);return;}coverFailed=true;status.textContent='封面暫時無法載入，仍可瀏覽照片。';}
if(coverImage&&cover)loadCover();
// GA39: like Google Photos, keep the spinner until the first screen is ready, then reveal the whole page at once (max 1.5s).
const routeSpinner=document.querySelector('.gallery-route-spinner');
const imageReady=img=>new Promise(done=>{const ok=()=>img.getAttribute('src')&&img.complete&&img.naturalWidth>0;if(ok())return done();const timer=setInterval(()=>{if(ok()||img.closest('.gp-failed')){clearInterval(timer);done();}},50);setTimeout(()=>{clearInterval(timer);done();},1600);});
requestAnimationFrame(()=>{const firstScreen=[...root.querySelectorAll('.gp-open img')].filter(i=>i.getBoundingClientRect().top<innerHeight).slice(0,12);
 if(coverImage&&coverImage.getBoundingClientRect().height>0)firstScreen.push(coverImage);
 let revealed=false;const reveal=()=>{if(revealed)return;revealed=true;root.classList.add('gp-ready');routeSpinner?.classList.remove('show');};
 Promise.all(firstScreen.map(imageReady)).then(reveal);setTimeout(reveal,1500);});
// GA53: phone-width album pages get the same TOP button as the album entry page.
const topButton=document.createElement('button');topButton.type='button';topButton.className='gp-back-top';topButton.hidden=true;topButton.setAttribute('aria-label','回到頁面最上方');
topButton.innerHTML='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m6 11 6-6 6 6M12 5v14"/></svg><span>TOP</span>';document.body.append(topButton);
function updateTop(){topButton.hidden=!(innerWidth<=760&&photos.length&&scrollY>320&&archivePanel.hidden);}
topButton.onclick=()=>{const heading=root.querySelector('h1');if(heading){heading.setAttribute('tabindex','-1');heading.focus({preventScroll:true});}window.scrollTo({top:0,behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});};
addEventListener('scroll',updateTop,{passive:true});addEventListener('resize',updateTop);new MutationObserver(updateTop).observe(archivePanel,{attributes:true,attributeFilter:['hidden']});updateTop();
})();
