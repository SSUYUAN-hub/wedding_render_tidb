(()=>{
'use strict';
const root=document.getElementById('family-gallery-entry'),content=document.getElementById('gallery-entry-content'),stage=document.getElementById('gallery-stage'),topButton=document.getElementById('gallery-entry-top');
let albums=[],loading=false,coverObserver=null,scrollFrame=0;
const href=a=>'/wedding/gallery/?album='+encodeURIComponent(a.id);
const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const arrow='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M4 12h15m-6-6 6 6-6 6"/></svg>';
const heart='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.2" aria-hidden="true"><path d="M12 20S3 14.5 3 8.5C3 3.5 9 2 12 6c3-4 9-2.5 9 2.5 0 6-9 11.5-9 11.5Z"/></svg>';
const total=()=>albums.reduce((sum,a)=>sum+a.photo_count,0),num=n=>String(n).padStart(2,'0');
const permission=a=>a.can_download?'可瀏覽・可下載':'僅限瀏覽';
const count=()=>`為你開放 ${albums.length} 本相簿 · ${total()} 張照片`;
const image=(a,{eager=false}={})=>{const p=a.cover_photo;if(!p)return '<span class="no-photo">照片整理中</span>';return `<img data-cover-id="${esc(p.id)}" alt="${esc(a.title)}相簿封面" width="${p.width}" height="${p.height}" decoding="async" ${eager?'fetchpriority="high"':''}>`;};
const open=(a,label,className)=>`<a class="${className}" href="${href(a)}" aria-label="開啟${esc(a.title)}相簿">${label}${arrow}</a>`;
function chapters(){return `<div class="chapter-layout"><aside class="chapter-index"><p class="eyebrow">THE WEDDING ARCHIVE</p><h1>我們的<br>光影紀事<span class="chapter-title-dot">。</span></h1><p class="intro-copy">珍藏相聚的每個片刻。</p><nav aria-label="相簿章節">${albums.map((a,i)=>`<a class="chapter-nav-link" href="#chapter-${i}" data-chapter="${i}" ${i===0?'aria-current="true"':''}><strong>${esc(a.title)}</strong><small>${a.photo_count} 張照片</small></a>`).join('')}</nav><div class="chapter-mobile-picker"><label for="chapter-select">瀏覽相簿<span>${albums.length} 本收藏</span></label><div class="chapter-select-wrap"><select id="chapter-select" aria-label="選擇要瀏覽的相簿">${albums.map((a,i)=>`<option value="${i}">${esc(a.title)} · ${a.photo_count} 張照片</option>`).join('')}</select><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg></div></div><small>${count()}${albums.length>4?'<span class="chapter-scroll-hint"><br>上下捲動清單，選擇其他相簿。</span>':''}</small></aside><section class="chapter-feed" tabindex="0" aria-label="婚禮相簿章節，可上下捲動">${albums.map((a,i)=>`<article class="chapter" id="chapter-${i}"><div class="chapter-number"><span>CHAPTER</span><b>${num(i+1)}</b></div><a class="chapter-photo" href="${href(a)}" aria-label="開啟${esc(a.title)}相簿">${image(a,{eager:i===0})}</a><div class="chapter-copy"><div><h2>${esc(a.title)}</h2><p>${a.photo_count} 張照片 · ${permission(a)}</p></div>${open(a,'重溫這一章','text-link')}</div></article>`).join('')}</section></div>`;}
function mobile(){return stage.clientWidth<=760;}
function updateLayout(){document.body.classList.toggle('chapter-reading',!mobile()&&albums.length>0);updateTop();}
function updateTop(){topButton.hidden=!(mobile()&&albums.length&&scrollY>320);}
function markChapter(index){root.querySelectorAll('[data-chapter]').forEach(a=>{if(a.dataset.chapter===String(index))a.setAttribute('aria-current','true');else a.removeAttribute('aria-current');});const select=root.querySelector('#chapter-select');if(select)select.value=String(index);}
function navigateChapter(index){const target=root.querySelector('#chapter-'+index),feed=root.querySelector('.chapter-feed');if(!target||!feed)return;markChapter(index);const behavior=matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth';if(!mobile())feed.scrollTo({top:target.offsetTop-feed.firstElementChild.offsetTop,behavior});else target.scrollIntoView({behavior,block:'start'});}
function syncChapter(){const feed=root.querySelector('.chapter-feed');if(!feed)return;const edge=mobile()?0:feed.getBoundingClientRect().top;const rows=[...feed.querySelectorAll('.chapter')];let current=0;rows.forEach((row,index)=>{if(row.getBoundingClientRect().top<=edge+100)current=index;});if(!mobile()&&feed.scrollHeight>feed.clientHeight&&feed.scrollTop>=feed.scrollHeight-feed.clientHeight-2)current=rows.length-1;markChapter(current);}
function scheduleScroll(){if(scrollFrame)return;scrollFrame=requestAnimationFrame(()=>{scrollFrame=0;updateTop();syncChapter();});}
window.addEventListener('scroll',scheduleScroll,{passive:true});
new ResizeObserver(updateLayout).observe(stage);
window.addEventListener('resize',()=>{updateLayout();syncChapter();});
root.addEventListener('click',e=>{const link=e.target.closest('[data-chapter]');if(link){e.preventDefault();navigateChapter(Number(link.dataset.chapter));}});
root.addEventListener('change',e=>{if(e.target.id==='chapter-select')navigateChapter(Number(e.target.value));});
topButton.addEventListener('click',()=>{const heading=root.querySelector('h1');if(heading){heading.setAttribute('tabindex','-1');heading.focus({preventScroll:true});}window.scrollTo({top:0,behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});});
async function api(path){const response=await fetch('/wedding/gallery/api/'+path,{credentials:'same-origin',cache:'no-store'});if(response.status===401){location.assign('/wedding/gallery/login.php');throw Error('請重新登入家庭相簿。');}let result;try{result=await response.json();}catch{throw Error('相簿暫時無法載入，請稍後再試。');}if(!response.ok||!result.ok)throw Error(result.error||'相簿暫時無法載入。');return result.data;}
// GA50: a cover that fails (weak mobile signal, server briefly busy) is retried with a fresh URL after 1, 3 and 8 seconds,
// and again when the network comes back or the page is shown again; the message only shows while it is still failing.
async function loadCover(img,attempt=0){if(img.dataset.coverLoading||img.dataset.coverLoaded)return;img.dataset.coverLoading='1';const holder=img.closest('.chapter-photo');try{const result=await api('preview.php?id='+encodeURIComponent(img.dataset.coverId));const sharp=result.medium||result.src;
 // GA39: show the small thumbnail at once, then swap in the 2048px version once it has decoded.
 if(result.thumbnail&&result.thumbnail!==sharp){img.src=result.thumbnail;await img.decode();holder.classList.add('cover-ready');const full=new Image();full.decoding='async';full.src=sharp;full.decode().then(()=>{img.src=sharp;holder.classList.add('cover-sharp');}).catch(()=>{});}
 else{img.src=sharp;await img.decode();holder.classList.add('cover-ready','cover-sharp');}
 img.dataset.coverLoaded='1';delete img.dataset.coverFailed;holder.querySelector('.cover-state')?.remove();}
 catch{delete img.dataset.coverLoading;if(attempt<3){setTimeout(()=>loadCover(img,attempt+1),[1000,3000,8000][attempt]);return;}
  img.dataset.coverFailed='1';if(!holder.querySelector('.cover-state'))holder.insertAdjacentHTML('beforeend','<span class="cover-state">封面暫時無法載入，仍可點此開啟相簿。</span>');}
 finally{delete img.dataset.coverLoading;}}
function retryCovers(){root.querySelectorAll('img[data-cover-failed]').forEach(img=>{delete img.dataset.coverFailed;loadCover(img,1);});}
addEventListener('online',retryCovers);document.addEventListener('visibilitychange',()=>{if(!document.hidden)retryCovers();});
function observeCovers(){coverObserver?.disconnect();coverObserver=new IntersectionObserver(entries=>{for(const entry of entries){if(!entry.isIntersecting)continue;coverObserver.unobserve(entry.target);loadCover(entry.target);}}, {root:mobile()?null:root.querySelector('.chapter-feed'),rootMargin:'400px 0px'});root.querySelectorAll('img[data-cover-id]:not([data-cover-loaded])').forEach(img=>coverObserver.observe(img));}
async function load(){if(loading)return;loading=true;coverObserver?.disconnect();content.innerHTML='';routeSpinner?.classList.add('show');try{const data=await api('albums.php');albums=data.albums.map(a=>({...a,photo_count:Number(a.photo_count)||0}));content.innerHTML=albums.length?chapters():`<div class="entry-message"><span class="empty-heart">${heart}</span><h1>回憶，正在慢慢整理。</h1><p>目前沒有開放給你的相簿，請稍後再來看看，或聯絡管理員。</p></div>`;updateLayout();if(albums.length){root.querySelector('.chapter-feed').addEventListener('scroll',scheduleScroll,{passive:true});observeCovers();}}catch(error){albums=[];updateLayout();content.innerHTML=`<div class="entry-message" role="alert"><h1>相簿暫時無法載入</h1><p>${esc(error.message)}</p><button type="button" class="entry-retry">重新載入</button></div>`;content.querySelector('.entry-retry').onclick=load;}finally{loading=false;routeSpinner?.classList.remove('show');}}
function render(){albums=albums.map(a=>({...a,photo_count:Number(a.photo_count)||0}));content.innerHTML=albums.length?chapters():`<div class="entry-message"><span class="empty-heart">${heart}</span><h1>回憶，正在慢慢整理。</h1><p>目前沒有開放給你的相簿，請稍後再來看看，或聯絡管理員。</p></div>`;updateLayout();if(albums.length){root.querySelector('.chapter-feed').addEventListener('scroll',scheduleScroll,{passive:true});observeCovers();}}
// GA39: small spinner (Google Photos style) as soon as an album is opened; the next page replaces it.
const routeSpinner=document.querySelector('.gallery-route-spinner');
root.addEventListener('click',e=>{const link=e.target.closest('a[href*="/wedding/gallery/?album="]');if(!link||e.defaultPrevented||e.button!==0||e.metaKey||e.ctrlKey||e.shiftKey||e.altKey)return;routeSpinner?.classList.add('show');});
window.addEventListener('pageshow',()=>routeSpinner?.classList.remove('show'));
let lastMobile=mobile();new ResizeObserver(()=>{const next=mobile();if(next!==lastMobile){lastMobile=next;if(albums.length)observeCovers();}}).observe(stage);
const bootData=document.getElementById('gallery-entry-data');let boot=null;try{boot=bootData?JSON.parse(bootData.textContent):null;}catch{boot=null;}
if(boot&&Array.isArray(boot.albums)){albums=boot.albums;render();}else load();
})();
