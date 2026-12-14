import PhotoSwipe from '/wedding/assets/vendor/photoswipe/photoswipe.esm.min.js';
const root=document.getElementById('family-gallery'),grid=document.getElementById('gallery-grid'),notice=document.getElementById('gallery-notice'),toolbar=document.getElementById('gallery-toolbar'),more=document.getElementById('gallery-more');
const csrf=document.querySelector('meta[name=gallery-csrf]').content,dialog=document.getElementById('gallery-download');
let albumId=root.dataset.album,photos=[],cursor=null,album=null,currentDownload=null,viewer=null,loading=false;
const escape=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
async function api(path,body){const response=await fetch('/wedding/gallery/api/'+path,{method:body?'POST':'GET',headers:body?{'Content-Type':'application/json','X-CSRF-Token':csrf}:{},body:body?JSON.stringify(body):undefined,cache:'no-store'});const data=await response.json();if(response.status===401){location.href='/wedding/gallery/login.php';throw Error('請重新登入');}if(!response.ok||!data.ok)throw Error(data.error||'暫時無法載入');return data.data;}
function download(photo){currentDownload=photo;document.getElementById('gallery-download-name').textContent=photo.name;document.getElementById('gallery-accepted').checked=false;document.getElementById('gallery-download-confirm').disabled=true;document.getElementById('gallery-download-error').textContent='';dialog.showModal();}
document.getElementById('gallery-accepted').addEventListener('change',e=>{document.getElementById('gallery-download-confirm').disabled=!e.target.checked;});
document.getElementById('gallery-download-confirm').addEventListener('click',async()=>{const button=document.getElementById('gallery-download-confirm');button.disabled=true;try{const result=await api('download.php',{photo_id:currentDownload.id,accepted:document.getElementById('gallery-accepted').checked,terms_version:'2026-12-12-v1'});dialog.close();const link=document.createElement('a');link.href=result.url;link.rel='noreferrer';document.body.append(link);link.click();link.remove();}catch(error){document.getElementById('gallery-download-error').textContent=error.message;button.disabled=false;}});
async function showViewer(index){
 notice.textContent='正在載入原尺寸預覽…';
 try{
  const first=await api('preview.php?id='+encodeURIComponent(photos[index].id));notice.textContent='';
  const source=photos.map((photo,i)=>({id:photo.id,src:i===index?first.src:photo.thumbnail,width:photo.width,height:photo.height,msrc:photo.thumbnail,alt:photo.name,authorizedUntil:i===index?Date.now()+240000:0}));
  viewer=new PhotoSwipe({dataSource:source,index,bgOpacity:1,showHideAnimationType:'fade',preload:[1,1],initialZoomLevel:'fit',secondaryZoomLevel:1,maxZoomLevel:2,wheelToZoom:true,errorMsg:'照片暫時無法載入，請關閉後重試。'});
  const instance=viewer,pending=new WeakSet(),retried=new Set();
  instance.on('contentLoadImage',event=>{
    const {content,isLazy}=event;if(content.data.authorizedUntil>Date.now())return;
    event.preventDefault();if(pending.has(content))return;pending.add(content);
    api('preview.php?id='+encodeURIComponent(content.data.id)).then(data=>{
      content.data.src=data.src;content.data.authorizedUntil=Date.now()+240000;
      if(instance.isOpen&&content.element)content.loadImage(isLazy);
    }).catch(error=>{notice.textContent=error.message;if(instance.isOpen)content.onError();}).finally(()=>pending.delete(content));
  });
  instance.on('loadError',({content})=>{
    if(retried.has(content.data.id)||!instance.isOpen)return;retried.add(content.data.id);
    source[content.index].authorizedUntil=0;instance.refreshSlideContent(content.index);
  });
  if(album.can_download)viewer.on('uiRegister',()=>viewer.ui.registerElement({name:'gallery-download',order:9,isButton:true,tagName:'button',html:'下載原圖',onClick:()=>{download(photos[viewer.currIndex]);}}));
  viewer.on('close',()=>grid.querySelector(`[data-index="${viewer.currIndex}"]`)?.focus({preventScroll:true}));viewer.init();
 }catch(error){notice.textContent=error.message;}
}
async function albums(){const data=await api('albums.php');document.getElementById('gallery-subtitle').textContent=`為你開放的 ${data.albums.length} 本相簿`;grid.innerHTML=data.albums.length?data.albums.map(a=>`<a class="gallery-card" href="?album=${encodeURIComponent(a.id)}">${a.cover?`<img src="${escape(a.cover)}" alt="${escape(a.title)}" loading="lazy">`:''}<span class="gallery-card-copy"><strong>${escape(a.title)}</strong><span>${a.photo_count} 張照片</span><span class="gallery-muted">${a.can_download?'可瀏覽及下載':'只限瀏覽'}</span></span></a>`).join(''):'<p>目前沒有開放給你的相簿，請聯絡管理員。</p>';}
async function loadPhotos(){if(loading)return;loading=true;more.disabled=true;try{const data=await api('photos.php?album='+encodeURIComponent(albumId)+(cursor?'&cursor='+encodeURIComponent(cursor):''));album=data.album;photos.push(...data.photos);cursor=data.next;document.getElementById('gallery-subtitle').textContent=album.title;toolbar.innerHTML=`<a href="/wedding/gallery/">← 所有相簿</a><span class="gallery-muted">${album.can_download?'可瀏覽及下載原圖':'只限瀏覽'}</span>`;grid.innerHTML=photos.map((p,i)=>`<article class="gallery-photo"><a href="${escape(p.thumbnail)}" data-index="${i}" aria-label="放大 ${escape(p.name)}"><img src="${escape(p.thumbnail)}" alt="${escape(p.name)}" loading="lazy"></a><div class="gallery-name">${escape(p.name)}</div></article>`).join('');more.hidden=!cursor;if(!photos.length)notice.textContent='此相簿目前沒有照片。';}finally{loading=false;more.disabled=false;}}
grid.addEventListener('click',e=>{const trigger=e.target.closest('[data-index]');if(trigger){e.preventDefault();showViewer(Number(trigger.dataset.index));}});
more.addEventListener('click',()=>loadPhotos().catch(e=>{notice.textContent=e.message;}));
(albumId?loadPhotos():albums()).catch(error=>{notice.textContent=error.message;});
