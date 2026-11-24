// Actual local application browser checks, using disposable fixtures created by g24_seating_smoke.php.
const fs=require('fs'),path=require('path'),assert=require('assert/strict');
// External web fonts are deliberately blocked in the offline test; use the installed fallback font.
process.env.PW_TEST_SCREENSHOT_NO_FONTS_READY='1';
const {chromium}=require(path.join(process.env.USERPROFILE,'.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'));
const fixture=JSON.parse(fs.readFileSync(path.join(__dirname,'../tmp/g24-browser-fixture.json'),'utf8'));
const base=process.env.G24_BASE||'http://127.0.0.1:18024';
const output=process.env.G24_OUTPUT||path.join(__dirname,'../_封存/G24_隔離測試_20261124');
fs.mkdirSync(output,{recursive:true});
const result=[];
(async()=>{
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
try{
for(const width of (process.env.G24_WIDTH?[Number(process.env.G24_WIDTH)]:[320,390,768,1280,1700])){
const context=await browser.newContext({viewport:{width,height:Number(process.env.G24_HEIGHT)||900},reducedMotion:'reduce',hasTouch:width===390});
await context.addCookies([{name:'PHPSESSID',value:fixture.client.sid,url:base}]);
const p=await context.newPage();p.setDefaultTimeout(7000);const errors=[];p.on('pageerror',e=>errors.push(e.message));
await p.route('https://**',r=>r.abort());
async function test(name,fn){try{await fn();result.push({name:`${width}px ${name}`,pass:true});}catch(e){result.push({name:`${width}px ${name}`,pass:false,error:e.message});console.log(e.message);await p.evaluate(()=>{document.querySelectorAll('dialog[open]').forEach(d=>d.close());document.querySelectorAll('[data-test-scroll-spacer]').forEach(n=>n.remove());document.querySelector('.content').scrollTop=0;});}console.log(`${result.at(-1).pass?'PASS':'FAIL'} ${width}px ${name}`);}
await p.goto(base+'/wedding/pages/seats.php',{waitUntil:'domcontentloaded',timeout:25000});
await p.waitForFunction(()=>document.querySelector('.sf-table[data-slot="4"] small')?.textContent==='2/4');
await test('initial page shows map only before any toggle',async()=>{assert.equal(await p.locator('#seating-list-view').isVisible(),false);assert.equal(await p.locator('.sf-layout').isVisible(),true);assert.equal(await p.locator('[data-view="map"]').getAttribute('aria-pressed'),'true');});
await test('real map/table data',async()=>{assert.equal(await p.locator('.sf-map [data-slot]').count(),22);assert.match(await p.locator('.sf-status').innerText(),/尚未對應/);assert.equal(await p.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false);});
await test('statistics have two rows of three with consistent totals',async()=>{
await p.waitForFunction(()=>/^\d+$/.test(document.getElementById('st-expected')?.textContent||''));
assert.equal(await p.locator('.seat-stats .stat-card').count(),6);
const stats=await p.locator('.seat-stats .stat-card').evaluateAll(cards=>cards.map(c=>({y:c.getBoundingClientRect().top,unit:c.querySelector('.stat-sub').textContent})));
assert(stats.slice(0,3).every(s=>Math.abs(s.y-stats[0].y)<1&&s.unit==='桌'));assert(stats.slice(3).every(s=>Math.abs(s.y-stats[3].y)<1&&s.unit==='人'));assert(stats[3].y>stats[0].y);
const value=async id=>Number(await p.locator('#'+id).textContent());
assert.equal(await value('st-tables'),await value('st-seated-tables')+await value('st-unseated-tables'));
assert.equal(await value('st-expected'),await value('st-seated')+await value('st-unseated'));
});
await test('toolbar stays pinned when scrolling either map or long list',async()=>{
for(const view of ['map','list']){
await p.locator(`#seating-floorplan [data-view="${view}"]`).click();
// Simulate a long venue/list without writing database fixtures just to add vertical content.
await p.locator('#seating-floorplan').evaluate(n=>{const s=document.createElement('div');s.dataset.testScrollSpacer='1';s.style.height='1500px';n.append(s);});
await p.locator('.content').evaluate(n=>n.scrollTop=650);
const geometry=await p.locator('.sf-tools').evaluate(n=>({toolbar:n.getBoundingClientRect().top,scrollport:n.closest('.content').getBoundingClientRect().top,position:getComputedStyle(n).position}));
assert.equal(geometry.position,'sticky');assert(Math.abs(geometry.toolbar-geometry.scrollport)<2,JSON.stringify(geometry));
assert.equal(await p.locator('.sf-search input').isVisible(),true);
if(width===390||width===1700)await p.screenshot({path:path.join(output,`toolbar-pinned-${view}-${width}.png`),fullPage:true});
await p.locator('[data-test-scroll-spacer]').evaluate(n=>n.remove());await p.locator('.content').evaluate(n=>n.scrollTop=0);
}
await p.locator('#seating-floorplan [data-view="map"]').click();
});
await test('table details and mobile sheet',async()=>{
const before=await p.locator('.content').evaluate(n=>n.scrollTop);
await p.locator('.sf-table[data-slot="4"]').click();
await p.locator('.sf-guest').filter({hasText:fixture.guest_name}).waitFor();
if(width<=1000){assert.equal(await p.locator('#sf-detail-dialog').evaluate(n=>n.open),true);assert.equal(await p.locator('.content').evaluate(n=>n.scrollTop),before);await p.locator('.sf-sheet-close').click();}else assert.equal(await p.locator('#sf-detail-dialog').evaluate(n=>n.open),false);
});
await test('guest search and unbound table search',async()=>{
await p.locator('.sf-search input').fill(fixture.guest_name);await p.locator('.sf-search button').click();await p.locator('.sf-results button').first().click();await p.locator('.sf-guest').filter({hasText:fixture.guest_name}).waitFor();
if(width<=1000)await p.keyboard.press('Escape');
await p.locator('.sf-search input').fill('2');await p.locator('.sf-search button').click();assert.match(await p.locator('.sf-status').innerText(),/尚未對應/);
});
await test('existing assignment modal receives current table',async()=>{
await p.locator('.sf-table[data-slot="4"]').click();await p.locator('[data-action="assign"]').click();
await p.locator('#modal-assign.open').waitFor();assert.match(await p.locator('#assign-title').innerText(),new RegExp(fixture.table_ids[0]?'table0':''));
assert.equal(await p.locator('#sf-detail-dialog').evaluate(n=>n.open),false);await p.locator('#modal-assign .modal-footer button').click();
});
const openSettings=async()=>{await p.locator('[data-action="settings"]').click();await p.locator(`[data-edit-mapping="${fixture.table_ids[0]}"]`).waitFor();};
const editMapping=async index=>p.locator(`[data-edit-mapping="${fixture.table_ids[index]}"]`).click();
const ref=slot=>p.locator(`[data-reference-slot="${slot}"] small`);
const closeSettings=async()=>p.locator('[data-action="cancel-settings"]').click();
await test('guest cards identify tables and search by guest, with fixed main table',async()=>{
await openSettings();
assert.equal(await p.locator('[data-reference-slot]').count(),21);
assert.equal(await p.locator('[data-reference-slot="1"]').count(),0);
if(width>780){const g=await p.locator('#sf-settings').evaluate(n=>{const a=n.getBoundingClientRect(),l=n.querySelector('.sf-settings-form').getBoundingClientRect(),r=n.querySelector('.sf-settings-reference').getBoundingClientRect();return {center:Math.abs(a.left+a.width/2-innerWidth/2),top:a.top,bottom:innerHeight-a.bottom,widthGap:Math.abs(l.width-r.width),rightOf:r.left>l.right,clipped:n.scrollWidth>n.clientWidth+1};});assert(g.center<2&&g.top>=8&&g.bottom>=8&&g.widthGap<2&&g.rightOf&&!g.clipped,JSON.stringify(g));}
await p.locator('.sf-picker-search').fill(fixture.guest_name);
assert.equal(await p.locator('.sf-picker-card').count(),1);
assert.match(await p.locator('.sf-picker-card').innerText(),/table0/);
await p.locator('.sf-picker-card summary').click();assert.match(await p.locator('.sf-picker-member').innerText(),/2 人/);
await closeSettings();
});
await test('mapped card can move to empty position, cancel restores persisted mapping',async()=>{
await openSettings();await editMapping(0);
assert.equal(await p.locator('.sf-edit-position option').count(),21);assert.equal(await p.locator('[data-action="apply-mapping-edit"]').isDisabled(),true);
await p.locator('.sf-edit-position').selectOption('5');await p.locator('[data-action="apply-mapping-edit"]').click();
assert.match(await ref(5).textContent(),/table0/);assert.match(await ref(4).textContent(),/尚未對應/);
await closeSettings();await openSettings();assert.match(await ref(4).textContent(),/table0/);assert.match(await ref(5).textContent(),/尚未對應/);await closeSettings();
});
await test('occupied target requires explicit two-table swap, save survives reopen',async()=>{
await openSettings();await editMapping(0);await p.locator('.sf-edit-position').selectOption('22');
assert.match(await p.locator('.sf-edit-summary').innerText(),/table0[\s\S]*4 桌 → 飯店 備桌[\s\S]*table1[\s\S]*備桌 → 飯店 4 桌/);
assert.equal(await p.locator('[data-action="apply-mapping-edit"]').innerText(),'確認交換兩桌');
await p.locator('[data-action="save-settings"]').click();assert.match(await p.locator('.sf-settings-error').innerText(),/先套用或取消/);
const visibleActions=await p.locator('[data-action="apply-mapping-edit"]').evaluate(n=>{const a=n.getBoundingClientRect(),v=n.closest('.sf-settings-fields').getBoundingClientRect();return a.top>=v.top&&a.bottom<=v.bottom+1;});assert.equal(visibleActions,true,'swap confirmation must remain inside the visible scroll area');
await p.screenshot({path:path.join(output,`mapping-settings-${width}.png`),fullPage:true});
await p.locator('[data-action="apply-mapping-edit"]').click();assert.match(await ref(4).textContent(),/table1/);assert.match(await ref(22).textContent(),/table0/);
await p.locator('[data-action="save-settings"]').click();await p.waitForFunction(()=>!document.getElementById('sf-settings').open);
await openSettings();assert.match(await ref(22).textContent(),/table0/);
// Restore the fixture mapping through the same explicit swap workflow.
await editMapping(0);await p.locator('.sf-edit-position').selectOption('4');await p.locator('[data-action="apply-mapping-edit"]').click();
await p.locator('[data-action="save-settings"]').click();await p.waitForFunction(()=>!document.getElementById('sf-settings').open);
});
await test('unlink, card cancel, reference navigation, empty table assignment',async()=>{
await openSettings();await editMapping(0);await p.locator('.sf-edit-position').selectOption('5');await p.locator('[data-action="cancel-mapping-edit"]').click();assert.match(await ref(4).textContent(),/table0/);
await editMapping(0);await p.locator('[data-action="unlink-mapping"]').click();assert.match(await ref(4).textContent(),/尚未對應/);
if(width<=780)await p.locator('[data-settings-pane="map"]').click();await p.locator('[data-reference-slot="21"]').click();
assert.equal(await p.locator('.sf-picker-current').innerText(),'選擇飯店 21 桌 的賓客桌位');
await p.locator(`[data-pick-mapping="${fixture.table_ids[0]}"]`).click();assert.match(await ref(21).textContent(),/table0/);
assert.equal(await p.locator(`[data-edit-mapping="${fixture.table_ids[0]}"]`).isEnabled(),true);
assert.equal(await p.locator(`[data-edit-mapping="${fixture.table_ids[1]}"]`).isEnabled(),true);
assert.equal(await p.locator('#sf-settings').evaluate(n=>n.scrollWidth>n.clientWidth+1),false);
await closeSettings();
});
if(width===1700)await test('guest markup is displayed as text, not executable content',async()=>{
const literal='<img src=x onerror="window.g25Unsafe=true">';
await p.route('**/api/seating_floorplan.php?catalog=1',async r=>{const response=await r.fetch();const data=await response.json();const member=data.data.find(g=>Number(g.table_id)===Number(fixture.table_ids[0]));member.name=literal;member.relation=literal;await r.fulfill({response,json:data});});
await openSettings();await p.locator('.sf-picker-search').fill(literal);assert.equal(await p.locator('.sf-picker-card').count(),1);assert((await p.locator('.sf-picker-card').innerText()).includes(literal));assert.equal(await p.locator('.sf-picker-card img').count(),0);assert.equal(await p.evaluate(()=>window.g25Unsafe),undefined);
await closeSettings();await p.unroute('**/api/seating_floorplan.php?catalog=1');
});
if(width===1700)await test('deleted table mapping is omitted from editable draft',async()=>{
await p.route('**/api/seating_floorplan.php',async r=>{if(r.request().method()!=='GET'){await r.continue();return;}const response=await r.fetch(),data=await response.json();data.data.mapping[21]=2147483647;await r.fulfill({response,json:data});});
await openSettings();assert.match(await ref(21).textContent(),/尚未對應/);
const posted=p.waitForRequest(r=>r.url().endsWith('/api/seating_floorplan.php')&&r.method()==='POST');await p.locator('[data-action="save-settings"]').click();const body=(await posted).postDataJSON();assert.equal(body.mapping[21],undefined);await p.waitForFunction(()=>!document.getElementById('sf-settings').open);await p.unroute('**/api/seating_floorplan.php');
});
if(width===1700)await test('stale mapping save is rejected without closing draft',async()=>{
await openSettings();
const result=await p.evaluate(async csrf=>{const url='/wedding/api/seating_floorplan.php';const current=(await (await fetch(url)).json()).data;const r=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({action:'save_mapping',mapping:current.mapping,version:current.version})});return r.status;},fixture.client.csrf);
assert.equal(result,200);await p.locator('[data-action="save-settings"]').click();await p.locator('.sf-settings-error').filter({hasText:'其他人更新'}).waitFor();
assert.equal(await p.locator('#sf-settings').evaluate(n=>n.open),true);await closeSettings();
});
if(width===390)await test('catalog read failure disables save and allows retry',async()=>{
await p.route('**/api/seating_floorplan.php?catalog=1',r=>r.fulfill({status:503,contentType:'application/json',body:JSON.stringify({ok:false,error:'unavailable'})}));
await p.locator('[data-action="settings"]').click();await p.locator('.sf-settings-error').filter({hasText:'名單讀取失敗'}).waitFor();assert.equal(await p.locator('[data-action="save-settings"]').isDisabled(),true);
await closeSettings();await p.unroute('**/api/seating_floorplan.php?catalog=1');await openSettings();await closeSettings();
});
await test('list switch preserves original table controls',async()=>{
await p.locator('#seating-floorplan [data-view="list"]').click();assert.equal(await p.locator('#seating-list-view').isVisible(),true);assert.equal(await p.locator('.sf-layout').isVisible(),false);
await p.locator('#seating-floorplan [data-view="map"]').click();assert.equal(await p.locator('#seating-list-view').isVisible(),false);assert.equal(await p.locator('.sf-layout').isVisible(),true);
});
if(width===390)await test('short drag stays open; long drag closes',async()=>{
await p.locator('.sf-table[data-slot="4"]').click();await p.locator('.sf-guest').filter({hasText:fixture.guest_name}).waitFor();const r=await p.locator('.sf-grip').boundingBox();
await p.locator('.sf-grip').evaluate(n=>{window.g24gestures=[];for(const type of ['pointerdown','pointerup','click'])n.addEventListener(type,e=>window.g24gestures.push([e.type,e.clientY]));});
await p.mouse.move(r.x+30,r.y+15);await p.mouse.down();await p.mouse.move(r.x+30,r.y+40,{steps:5});await p.mouse.up();assert.equal(await p.locator('#sf-detail-dialog').evaluate(n=>n.open),true);
await p.mouse.move(r.x+30,r.y+15);await p.mouse.down();await p.mouse.move(r.x+30,r.y+110,{steps:8});await p.mouse.up();assert.equal(await p.locator('#sf-detail-dialog').evaluate(n=>n.open),false,JSON.stringify(await p.evaluate(()=>window.g24gestures)));
await p.locator('.sf-table[data-slot="4"]').tap();await p.locator('.sf-guest').filter({hasText:fixture.guest_name}).waitFor();
const touch=await p.locator('.sf-grip').boundingBox(),cdp=await context.newCDPSession(p),x=touch.x+30,y=touch.y+15;
await cdp.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[{x,y}]});
for(let d=10;d<=90;d+=10)await cdp.send('Input.dispatchTouchEvent',{type:'touchMove',touchPoints:[{x,y:y+d}]});
await cdp.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});assert.equal(await p.locator('#sf-detail-dialog').evaluate(n=>n.open),false);
});
await test('no Javascript errors or horizontal overflow',async()=>{assert.deepEqual(errors,[]);assert.equal(await p.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false);});
await p.locator('.sf-table[data-slot="4"]').click();await p.locator('.sf-guest').filter({hasText:fixture.guest_name}).waitFor();await p.screenshot({path:path.join(output,`actual-seating-${width}.png`),fullPage:true});
await context.close();
}
}finally{await browser.close();}
fs.writeFileSync(path.join(output,'browser-results.json'),JSON.stringify(result,null,2));
console.log(JSON.stringify({passed:result.filter(r=>r.pass).length,total:result.length,failures:result.filter(r=>!r.pass)},null,2));
if(result.some(r=>!r.pass))process.exitCode=1;
})().catch(e=>{console.error(e.message);process.exitCode=1;});
