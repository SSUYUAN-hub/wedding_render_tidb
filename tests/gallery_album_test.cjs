// GA35/GA36 formal family album page checks (incl. real ZIP download). Isolated QA origin only; never prints secrets or signed URLs.
const fs=require('fs'),path=require('path'),assert=require('assert/strict');
const{chromium,request}=require('C:/Users/思遠/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const qa=process.env.GALLERY_QA_DIR||path.join(process.env.TEMP,'wedding-gallery-8080'),accounts=JSON.parse(fs.readFileSync(path.join(qa,'accounts.json'),'utf8')),base=process.env.GALLERY_TEST_ORIGIN||'http://127.0.0.1:8080';
const origin=new URL(base);assert(['localhost','127.0.0.1'].includes(origin.hostname)&&origin.port==='8080','8080 local test site required');
async function login(h,who){const html=await(await h.get(base+'/wedding/gallery/login.php')).text(),csrf=html.match(/name="csrf"[^>]*value="([a-f0-9]+)"/)[1];assert.equal((await h.post(base+'/wedding/gallery/login.php',{form:{csrf,account:accounts[who].account,password:accounts[who].password},maxRedirects:0})).status(),302);}
const albumUrl=id=>base+'/wedding/gallery/?album='+encodeURIComponent(id);
const decoded=loc=>loc.evaluate(img=>img.complete&&img.naturalWidth>0?img.naturalWidth:(img.decode?img.decode().then(()=>img.naturalWidth):0));
async function noOverflow(p){assert(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'horizontal overflow');}
(async()=>{const b=await chromium.launch({channel:'msedge',headless:true}),contexts=[];const errors=[];const watch=p=>p.on('pageerror',e=>errors.push(e.message));try{
const anon=await request.newContext();contexts.push(anon);
const dad=await request.newContext();contexts.push(dad);await login(dad,'dad');
const albums=(await(await dad.get(base+'/wedding/gallery/api/albums.php')).json()).data.albums;const album=albums.find(a=>Number(a.photo_count)>0);assert(album,'album with photos required');const count=Number(album.photo_count);
assert.equal((await anon.get(albumUrl(album.id),{maxRedirects:0})).status(),302);
const raw=await dad.get(albumUrl(album.id),{maxRedirects:0});assert.equal(raw.status(),200);assert(raw.headers()['cache-control'].includes('no-store'));const html=await raw.text();
assert(!/X-Amz-|r2\.cloudflarestorage|design-review|comparison-shell|__[A-Z_]+__/.test(html),'page must not embed signed URLs or QA markup');
const boot=JSON.parse(html.match(/<script type="application\/json" id="gallery-album-data">([\s\S]*?)<\/script>/)[1]);assert.equal(boot.photos.length,count);assert.equal(boot.album.id,album.id);
assert.equal((await dad.get(albumUrl('00000000-0000-4000-8000-000000000000'),{maxRedirects:0})).status(),404);assert.equal((await dad.get(albumUrl('bad'),{maxRedirects:0})).status(),404);
console.log('PASS login gate, metadata-only page, all photos listed, unknown/invalid album 404');

// Desktop
const ctx=await b.newContext({storageState:await dad.storageState(),viewport:{width:1440,height:1000},acceptDownloads:true});contexts.push(ctx);const p=await ctx.newPage();watch(p);
let aborted=false;await p.route(u=>u.origin!==origin.origin,route=>{if(!aborted&&route.request().resourceType()==='image'){aborted=true;return route.abort();}return route.continue();});
let previewCalls=0;p.on('request',r=>{if(r.url().includes('/gallery/api/preview.php'))previewCalls++;});
await p.goto(albumUrl(album.id),{waitUntil:'domcontentloaded'});assert(p.url().includes('/wedding/gallery/?album='));
await p.locator('#gp-review .gp-photo').first().waitFor({timeout:60000});assert.equal(await p.locator('#gp-review .gp-photo').count(),count);
await p.locator('#gp-review.gp-ready').waitFor({state:'attached',timeout:4000});assert(await p.locator('.gallery-route-spinner.show').count()===0,'GA39 spinner hidden after reveal');assert.equal(await p.getByText(/載入中|正在載入/).count(),0,'GA39 no loading text');
assert.equal(await p.locator('.comparison-shell').count(),0);if(album.can_download){assert.equal(await p.locator('.gp-pick').count(),count,'selection circles');assert.equal(await p.locator('#gp-album-menu').count(),1,'desktop album menu');}assert(await p.locator('.gp-archive').isHidden());
assert(await p.locator('#gp-desktop-play').isVisible());
await p.waitForFunction(()=>[...document.querySelectorAll('.gp-open img')].filter(i=>i.getBoundingClientRect().top<innerHeight).every(i=>i.complete&&i.naturalWidth>0),null,{timeout:60000});
assert(aborted,'first external image was aborted to exercise re-authorization');
const cover=p.locator('.gp-cover>img');if(await cover.count()){await p.waitForFunction(()=>{const i=document.querySelector('.gp-cover>img');return !i.getBoundingClientRect().height||i.complete&&i.naturalWidth>0;},null,{timeout:60000});}
await noOverflow(p);assert(previewCalls<=count+3,'preview requests bounded');
// GA37: wide grid cards use the 2048px medium derivative, never the full-size preview.
const gridSources=await p.evaluate(()=>[...document.querySelectorAll('.gp-open img')].filter(i=>i.getBoundingClientRect().top<innerHeight&&i.complete&&i.naturalWidth).map(i=>({w:i.getBoundingClientRect().width,medium:new URL(i.currentSrc).pathname.includes('/family-gallery/medium/'),thumb:new URL(i.currentSrc).pathname.includes('/family-gallery/thumbnail/'),natural:Math.max(i.naturalWidth,i.naturalHeight)})));
assert(gridSources.length>0);assert(gridSources.every(g=>g.medium||g.thumb),'grid never loads full-size previews');assert(gridSources.every(g=>g.natural<=2048),'grid images at most 2048px');
assert(gridSources.some(g=>g.medium),'wide cards use the medium derivative');
console.log('PASS desktop grid (medium 2048 for wide cards, no full-size in grid): all cards, selection/album menu for downloaders, visible images authorized and recovered after a failed load');
await p.locator('.gp-open').first().click();await p.locator('.pswp--open').waitFor();await p.waitForFunction(()=>{const i=document.querySelector('.pswp__item:not([aria-hidden="true"]) .pswp__img:not(.pswp__img--placeholder)');return i&&i.complete&&i.naturalWidth>1000;},null,{timeout:60000});
if(album.can_download){await p.locator('.pswp__button--gp-more').click();await p.locator('.gp-view-menu button').click();const d=p.locator('dialog.gp-dialog');await d.waitFor();assert(!(await d.locator('.gp-scope').textContent()).includes('ZIP'));assert(await d.locator('.gp-yes').isDisabled());await d.locator('input[type=checkbox]').check();const [dl]=await Promise.all([p.waitForEvent('download',{timeout:60000}),d.locator('.gp-yes').click()]);await dl.cancel();console.log('PASS single original download through confirmation');}
if(count>1){await p.keyboard.press('ArrowRight');await p.waitForFunction(()=>{const i=document.querySelector('.pswp__item:not([aria-hidden="true"]) .pswp__img:not(.pswp__img--placeholder)');return i&&i.complete&&i.naturalWidth>1000;},null,{timeout:60000});}
await p.keyboard.press('Escape');await p.locator('.pswp').waitFor({state:'detached'});
if(count>1){await p.locator('#gp-desktop-play').click();await p.locator('.gp-story .gp-story-caption').waitFor();await p.waitForFunction(n=>document.querySelector('.gp-story-count')?.textContent.startsWith('2 / '+n),count,{timeout:20000});await p.keyboard.press('Escape');await p.locator('.pswp').waitFor({state:'detached'});console.log('PASS viewer open/next and slideshow advances');}

// GA36 real ZIP: select two photos -> confirm -> background build -> download -> verify the archive.
let zipJobId=null;
if(album.can_download&&count>=2){
 await p.locator('#gp-album-menu summary').click();await p.locator('[data-album-action=select]').click();await p.locator('.gp-selection').waitFor();
 const names=[];for(const i of [0,1]){const card=p.locator('.gp-photo').nth(i);names.push((await card.locator('.gp-open').getAttribute('aria-label')).replace(/^查看 /,''));await card.locator('.gp-open').click();}
 await p.locator('.gp-selection').waitFor();assert((await p.locator('#gp-count').textContent()).includes('2'));
 await p.locator('.gp-selection details summary').click();await p.locator('#gp-batch').click();const d=p.locator('dialog.gp-dialog');await d.waitFor();
 assert((await d.locator('.gp-scope').textContent()).includes('ZIP'),'dialog states ZIP and size');await d.locator('input[type=checkbox]').check();await d.locator('.gp-yes').click();
 const panel=p.locator('.gp-archive');await panel.waitFor();assert(await p.locator('.gp-selection').isHidden(),'selection closes after starting');
 await p.waitForFunction(()=>['done','failed'].includes(document.querySelector('.gp-archive')?.dataset.state),null,{timeout:300000});
 assert.equal(await panel.getAttribute('data-state'),'done','ZIP built: '+(await panel.textContent()));
 const csrf=await p.locator('meta[name=gallery-csrf]').getAttribute('content');
 const reuse=await p.evaluate(async([csrf,album,ids])=>{const r=await fetch('/wedding/gallery/api/archive.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({action:'create',album_id:album,accepted:true,terms_version:'2026-12-12-v1',all:false,photo_ids:ids})});return r.json();},[csrf,album.id,await p.evaluate(()=>[...document.querySelectorAll('.gp-photo')].slice(0,2).map(c=>c.dataset.photoId))]);
 assert(reuse.ok&&reuse.data.status==='done','same selection reuses the ready ZIP');zipJobId=reuse.data.id;
 const [dl]=await Promise.all([p.waitForEvent('download',{timeout:60000}),panel.locator('.gp-archive-go').click()]);
 assert(dl.suggestedFilename().endsWith('2張.zip'),'zip file name');const file=path.join(require('os').tmpdir(),'ga36-'+Date.now()+'.zip');await dl.saveAs(file);
 const buf=fs.readFileSync(file);fs.unlinkSync(file);const eocd=buf.lastIndexOf(Buffer.from([0x50,0x4b,0x05,0x06]));assert(eocd>0,'EOCD present');
 const entries=buf.readUInt16LE(eocd+10),cdOffset=buf.readUInt32LE(eocd+16);assert.equal(entries,2);const got=[];let at=cdOffset;
 for(let k=0;k<entries;k++){assert.equal(buf.readUInt32LE(at),0x02014b50);const n=buf.readUInt16LE(at+28),x=buf.readUInt16LE(at+30),c=buf.readUInt16LE(at+32),size=buf.readUInt32LE(at+24);assert(size>100000,'original-size entry');got.push(buf.toString('utf8',at+46,at+46+n));at+=46+n+x+c;}
 assert.deepEqual(got,names,'ZIP holds the two selected originals');
 const big=await p.evaluate(async([csrf])=>{const r=await fetch('/wedding/gallery/api/archive.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({action:'create',album_id:'00000000-0000-4000-8000-000000000000',accepted:true,terms_version:'2026-12-12-v1',all:true})});return r.status;},[csrf]);assert.equal(big,404,'unknown album rejected');
 const noCsrf=await p.evaluate(async()=>{const r=await fetch('/wedding/gallery/api/archive.php',{method:'POST',headers:{'Content-Type':'application/json'},body:'{"action":"create"}'});return r.status;});assert.equal(noCsrf,403,'CSRF required');
 console.log('PASS real ZIP: select 2, confirm, background build, reuse, download, entries match selected originals');
}

// Mobile
const m=await b.newContext({storageState:await dad.storageState(),viewport:{width:390,height:844},isMobile:true,hasTouch:true});contexts.push(m);const mp=await m.newPage();watch(mp);
await mp.goto(albumUrl(album.id),{waitUntil:'domcontentloaded'});await mp.locator('.gp-photo').first().waitFor({timeout:60000});assert(await mp.locator('.gp-cover').isVisible());assert(await mp.locator('#gp-play').isVisible());if(album.can_download)assert(await mp.locator('#gp-select').isVisible(),'mobile select entry');
await mp.waitForFunction(()=>{const i=document.querySelector('.gp-cover>img');return i&&i.complete&&i.naturalWidth>0;},null,{timeout:60000});assert(await mp.locator('.gp-cover>img').evaluate(i=>Math.max(i.naturalWidth,i.naturalHeight)<=2048&&new URL(i.currentSrc).pathname.includes('/family-gallery/medium/')),'GA38 mobile cover uses the 2048px medium');
await mp.waitForFunction(()=>[...document.querySelectorAll('.gp-open img')].filter(i=>i.getBoundingClientRect().top<innerHeight).every(i=>i.complete&&i.naturalWidth>0),null,{timeout:60000});await noOverflow(mp);
console.log('PASS mobile 390 cover, play and select entries, no overflow');

// Browse-only member
const viewer=await request.newContext();contexts.push(viewer);await login(viewer,'viewer');const va=(await(await viewer.get(base+'/wedding/gallery/api/albums.php')).json()).data.albums;assert(va.length>=1);assert(va.every(a=>!a.can_download));
const vc=await b.newContext({storageState:await viewer.storageState(),viewport:{width:1280,height:900}});contexts.push(vc);const vp=await vc.newPage();watch(vp);await vp.goto(albumUrl(va[0].id),{waitUntil:'domcontentloaded'});await vp.locator('.gp-photo').first().waitFor({timeout:60000});
assert.equal(await vp.locator('.gp-pick,#gp-album-menu,#gp-select').count(),0,'no bulk controls for browse-only');
await vp.locator('.gp-open').first().click();await vp.locator('.pswp--open').waitFor();assert.equal(await vp.locator('.pswp__button--gp-more').count(),0);await vp.keyboard.press('Escape');
const vcsrf=await vp.locator('meta[name=gallery-csrf]').getAttribute('content');
const denied=await vp.evaluate(async([csrf,album])=>{const r=await fetch('/wedding/gallery/api/archive.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({action:'create',album_id:album,accepted:true,terms_version:'2026-12-12-v1',all:true})});return r.status;},[vcsrf,va[0].id]);assert.equal(denied,404,'browse-only ZIP create rejected');
if(zipJobId){assert.equal((await viewer.get(base+'/wedding/gallery/api/archive.php?id='+zipJobId)).status(),404,'other member cannot see the ZIP job');const steal=await vp.evaluate(async([csrf,id])=>(await fetch('/wedding/gallery/api/archive.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({action:'download',job_id:id})})).status,[vcsrf,zipJobId]);assert.equal(steal,404,'other member cannot download the ZIP');}
const hidden=albums.find(a=>!va.some(v=>v.id===a.id));if(hidden)assert.equal((await viewer.get(albumUrl(hidden.id),{maxRedirects:0})).status(),404);
console.log('PASS browse-only member: no download/ZIP entry, ZIP API rejected, cannot reach another member\'s ZIP, other albums 404');
assert.deepEqual(errors,[]);console.log('PASS no page errors');
}finally{for(const c of contexts){try{await(typeof c.dispose==='function'?c.dispose():c.close());}catch{}}await b.close();}})().catch(e=>{console.error('FAIL',e.message);process.exit(1);});
