// 婚禮系統壓力測試（P1，2026-11-06 使用者同意；P1 v4 補強 A～D 2026-11-06）。只能對隔離壓測網站 http://lt-web:8080 執行。
// 模式（環境變數 MODE）：smoke 單人跑通／login 登入尖峰／edge 重複報到、兩人同時報到同一位、查錯限速／
//   main 8 位工作人員（5 分鐘）／margin 16 位（3 分鐘）／probe32、probe64 探上限（2 分鐘）／
//   pub30_5m、pub60_3m、pub60_2m 公開報到查詢（由 run_loadtest.ps1 以另一個 k6 與工作人員情境同時執行）
// 帳號密碼由 run_loadtest.ps1 隨機產生後以 LT_PASS 傳入，不寫在檔案裡。
// 每筆成功寫入以「REC|種類|…」記錄到 k6 輸出，供 run_loadtest.ps1 逐筆與資料庫核對。
import http from 'k6/http';
import { check, sleep, fail } from 'k6';
import { Counter, Rate, Trend } from 'k6/metrics';
import exec from 'k6/execution';
import { SharedArray } from 'k6/data';

const BASE = 'http://lt-web:8080/wedding';
if (__ENV.LT_TARGET !== 'http://lt-web:8080') fail('目標不是隔離壓測網站，拒絕執行');
const MODE = __ENV.MODE || 'smoke';
const TAG = __ENV.REPORT_TAG || MODE;      // 報告檔名（公開查詢依所屬情境命名，避免互相覆蓋）
const PASS = __ENV.LT_PASS || '';
const DATA = JSON.parse(open('/data/lt_data.json'));
const GUESTS = new SharedArray('guests', () => DATA.guests);
const TABLES = DATA.tables;

const unexpected = new Rate('unexpected_errors');      // 應用層檢查失敗比率（門檻）
const appFail = new Counter('app_fail');               // 應用層檢查失敗筆數
const http5xx = new Counter('http_5xx');               // 伺服器錯誤
const httpNoResp = new Counter('http_no_response');    // 逾時或連線失敗（status 0）
const exp409 = new Counter('expected_409');            // 預期的「已報到」
const exp429 = new Counter('expected_429');            // 預期的「查詢次數過多」
const loginFlow = new Trend('login_flow', true);       // 完整登入流程（開登入頁→送出→進入首頁→取得操作權杖）
const checkinOk = new Counter('checkin_ok');
const giftOk = new Counter('gift_ok');
const assignOk = new Counter('assign_ok');
const seatFull = new Counter('assign_seat_full');

const ok200 = http.expectedStatuses(200);
const ok302 = http.expectedStatuses(302);
const ok200or409 = http.expectedStatuses(200, 409);

const DUR = __ENV.LT_DURATION || '';      // 只供開發時縮短測試時間
function staffScenario(vus, duration) {
  return { executor: 'constant-vus', exec: 'staff', vus, duration: DUR || duration, gracefulStop: '20s' };
}
function publicScenario(perMin, duration) {
  return { executor: 'constant-arrival-rate', exec: 'publicLookup', rate: perMin, timeUnit: '1m', duration: DUR || duration,
           preAllocatedVUs: 5, maxVUs: 30, startTime: '5s' };   // 晚 5 秒開始，讓工作人員先登入
}
const P95 = ['p(95)<2000'];
const OPS = ['login_post', 'scan_lookup', 'checkin', 'checkin_list', 'guest_search', 'seats_list', 'seats_summary', 'seat_assign', 'gift_summary', 'gift_search', 'gift_create', 'public_lookup'];
const opThresholds = { login_flow: P95 };
for (const op of OPS) opThresholds[`http_req_duration{op:${op}}`] = P95;

const MODES = {
  smoke:  { scenarios: { s: { executor: 'per-vu-iterations', exec: 'smoke', vus: 1, iterations: 1 } } },
  login:  { scenarios: { s: { executor: 'per-vu-iterations', exec: 'loginOnly', vus: 8, iterations: 1 } } },
  edge:   { scenarios: { s: { executor: 'per-vu-iterations', exec: 'edge', vus: 1, iterations: 1 } } },
  // 工作人員與公開查詢分成兩個 k6 同時執行：k6 的 VU 編號在同一程式內各情境共用、分配不固定，
  // 混在一起會讓兩位工作人員分到同一批賓客（2026-11-06 首次實跑發現重複報到與重複排座位）
  main:   { scenarios: { staff: staffScenario(8, '5m') } },
  margin: { scenarios: { staff: staffScenario(16, '3m') } },
  probe32:{ scenarios: { staff: staffScenario(32, '2m') } },
  probe64:{ scenarios: { staff: staffScenario(64, '2m') } },
  pub30_5m: { scenarios: { pub: publicScenario(30, '5m') } },
  pub60_3m: { scenarios: { pub: publicScenario(60, '3m') } },
  pub60_2m: { scenarios: { pub: publicScenario(60, '2m') } },
};
if (!MODES[MODE]) fail('未知模式 ' + MODE);
export const options = Object.assign({
  thresholds: Object.assign({ unexpected_errors: ['rate<0.01'] }, opThresholds),
  summaryTrendStats: ['count', 'med', 'p(95)', 'max'],
  noCookiesReset: true,                   // 工作人員整段測試維持同一個登入狀態（k6 預設每輪清 Cookie）
}, MODES[MODE]);

// ---------- 共用 ----------
let csrf = null;          // 每個虛擬使用者各自的登入狀態（k6 每個 VU 有自己的 Cookie）
let role = null;
let seq = 0;
let aseq = 0;
let staggered = false;    // margin 是否已做過登入前的隨機等待

function note(okFlag) { unexpected.add(!okFlag); if (!okFlag) appFail.add(1); return okFlag; }
function track(res) {
  if (res.status === 0) httpNoResp.add(1);
  else if (res.status >= 500) http5xx.add(1);
  return res;
}
function json(res) { try { return res.json(); } catch (e) { return null; } }
function rnd(a, b) { return a + Math.random() * (b - a); }
function rec(...parts) { console.log('REC|' + parts.join('|')); }
// 測試帳號：大於 16 的虛擬使用者沿用 1～16 號帳號（同一帳號多個登入狀態，模擬上限探測用）
function accountFor(vu) {
  let n = ((vu - 1) % 16) + 1;
  if (n === 8 && vu !== 8) n = 16;          // 只有第 8 位負責禮金，其餘都是接待
  return { acc: 'lt_s' + String(n).padStart(2, '0'), gift: vu === 8 };
}
function withJar(params, jar) { if (jar) params.jar = jar; return params; }

// 登入：合法的 302 轉址視為正常；驗證轉址目的地、實際開啟首頁並取得操作權杖。回傳 CSRF 或 null
function loginAs(acc, gift, jar) {
  const t0 = Date.now();
  const g = track(http.get(`${BASE}/login.php`, withJar({ tags: { op: 'login_page' }, responseCallback: ok200 }, jar)));
  const m = /name="csrf" value="([0-9a-f]{64})"/.exec(g.body || '');
  if (!note(check(g, { '登入頁可開': () => !!m }))) return null;
  const r = track(http.post(`${BASE}/login.php`, { account: acc, password: PASS, csrf: m[1] },
                            withJar({ redirects: 0, tags: { op: 'login_post' }, responseCallback: ok302 }, jar)));
  const home = gift ? '/wedding/pages/gift.php' : '/wedding/pages/guests.php';
  if (!note(check(r, { '登入後轉往正確首頁': () => r.status === 302 && r.headers['Location'] === home }))) return null;
  const h = track(http.get(`http://lt-web:8080${home}`, withJar({ tags: { op: 'home' }, responseCallback: ok200 }, jar)));
  if (!note(check(h, { '首頁可開': () => h.status === 200 }))) return null;
  const p = gift ? h : track(http.get(`${BASE}/pages/checkin.php`, withJar({ tags: { op: 'page' }, responseCallback: ok200 }, jar)));
  const c = /const CSRF = "([0-9a-f]+)"/.exec(p.body || '');
  if (!note(check(p, { '取得操作權杖': () => !!c }))) return null;
  loginFlow.add(Date.now() - t0);
  return c[1];
}
function login(vu) {
  const a = accountFor(vu);
  const c = loginAs(a.acc, a.gift, null);
  if (!c) return false;
  csrf = c; role = a.gift ? 'gift' : 'staff';
  return true;
}
function api(method, path, body, op, cb, token, jar) {
  const tok = token || csrf || '';
  const params = withJar({ headers: { 'X-CSRF-Token': tok, 'Content-Type': 'application/json' }, tags: { op }, responseCallback: cb || ok200 }, jar);
  return track(method === 'GET' ? http.get(`${BASE}${path}`, params) : http.post(`${BASE}${path}`, JSON.stringify(Object.assign({ csrf: tok }, body)), params));
}

// 每位接待人員分到不重複的賓客（掃碼報到與排座位各自往前取，不重複操作同一筆）
const STAFF_N = { main: 8, margin: 16, probe32: 32, probe64: 64 }[MODE] || 8;
function myGuest(vu, k) {
  const pool = GUESTS.length - 40;          // 最後 40 位保留給禮金
  const idx = (vu - 1) + k * STAFF_N;       // 依同時人數分段，虛擬使用者之間互不重疊
  return idx < pool ? GUESTS[idx] : null;
}
function giftOf(g, i) { return { amount: 1200 + (g.id % 20) * 200, method: i % 2 ? 'transfer' : 'cash' }; }

// ---------- 情境 ----------
export function staff() {
  const vu = exec.vu.idInTest;
  // margin：16 人在前 20 秒內陸續登入（較接近現場）；同秒登入尖峰由 login 情境負責（2026-11-09 使用者選 B）
  if (MODE === 'margin' && !staggered) { staggered = true; sleep(rnd(0, 20)); }
  if (!csrf && !login(vu)) { sleep(5); return; }
  if (role === 'gift') return giftWork();
  const r = Math.random();
  if (r < 0.4) {
    const g = myGuest(vu, seq++);
    if (!g) { sleep(rnd(3, 8)); return; }   // 分到的賓客都報到完了
    const s = api('GET', `/api/checkin.php?token=${g.token}`, null, 'scan_lookup');
    const sj = json(s);
    note(check(s, { '掃碼查到賓客': () => sj && sj.ok && sj.data && sj.data.id === g.id }));
    const c = api('POST', '/api/checkin.php', { action: 'checkin', id: g.id }, 'checkin', ok200or409);
    const cj = json(c);
    if (c.status === 200 && cj && cj.ok) { checkinOk.add(1); rec('checkin', g.id); }
    if (c.status === 409) exp409.add(1);
    note(check(c, { '報到成功': () => c.status === 200 && cj && cj.ok }));
    const l = api('GET', '/api/checkin.php?list=1', null, 'checkin_list');
    const lj = json(l);
    note(check(l, { '報到列表': () => lj && lj.ok && Array.isArray(lj.data.rows) }));
  } else if (r < 0.7) {
    const g = GUESTS[Math.floor(Math.random() * GUESTS.length)];
    const s = api('GET', `/api/guests.php?q=${encodeURIComponent(g.name.slice(0, 6))}`, null, 'guest_search');
    const sj = json(s);
    note(check(s, { '賓客搜尋': () => sj && sj.ok && Array.isArray(sj.data) && sj.data.length > 0 }));
  } else if (r < 0.9) {
    const t = api('GET', '/api/seats.php', null, 'seats_list');
    const tj = json(t);
    note(check(t, { '桌位列表': () => tj && tj.ok && Array.isArray(tj.data) && tj.data.length === 31 }));
    const m = api('GET', '/api/seats.php?summary=1', null, 'seats_summary');
    const mj = json(m);
    note(check(m, { '座位統計': () => mj && mj.ok && mj.data.tables === 31 }));
  } else {
    const gg = myGuest(vu, aseq++);            // 排座位走自己的序號，同樣只用分到的賓客
    if (!gg) { sleep(rnd(3, 8)); return; }
    const tid = TABLES[Math.floor(Math.random() * TABLES.length)];
    const a = api('POST', '/api/seats.php', { action: 'assign', guest_id: gg.id, table_id: tid }, 'seat_assign');
    const aj = json(a);
    const full = aj && !aj.ok && /座位不足/.test(aj.error || '');
    if (aj && aj.ok) { assignOk.add(1); rec('assign', gg.id, tid); }
    if (full) seatFull.add(1);
    note(check(a, { '排座位成功或座位不足': () => aj && (aj.ok || full) }));
  }
  sleep(rnd(3, 8));
}

let giftSeq = 0;
function giftWork() {
  const s = api('GET', '/api/gift.php?summary=1', null, 'gift_summary');
  const sj = json(s);
  note(check(s, { '禮金列表': () => sj && sj.ok && sj.data && Array.isArray(sj.data.rows) }));
  const i = giftSeq++;
  const g = GUESTS[GUESTS.length - 1 - (i % 40)];   // 禮金用最後 40 位賓客，不與報到重疊
  const q = api('GET', `/api/gift.php?guest_search=1&side=${encodeURIComponent(g.side)}&q=${encodeURIComponent(g.name)}`, null, 'gift_search');
  const qj = json(q);
  note(check(q, { '禮金搜尋賓客': () => qj && qj.ok && qj.data.some(x => x.id === g.id) }));
  if (i < 40) {
    const v = giftOf(g, i);
    const c = api('POST', '/api/gift.php', { action: 'create', side: g.side, guest_name: g.name, guest_id: g.id, amount: v.amount, method: v.method, note: '' }, 'gift_create');
    const cj = json(c);
    if (cj && cj.ok) { giftOk.add(1); rec('gift', g.id, v.amount, v.method); }
    note(check(c, { '登記禮金成功': () => cj && cj.ok }));
  }
  sleep(rnd(10, 20));
}

export function publicLookup() {
  const g = GUESTS[Math.floor(Math.random() * GUESTS.length)];
  const r = track(http.post(`${BASE}/checkin_lookup_submit.php`, { name: g.name, phone: g.tail }, { tags: { op: 'public_lookup' }, responseCallback: ok200 }));
  const j = json(r);
  note(check(r, { '公開查詢查到本人': () => j && j.ok === true }));
}

export function smoke() {
  if (!login(1)) fail('單人登入失敗');
  const g = GUESTS[0];
  const s = api('GET', `/api/checkin.php?token=${g.token}`, null, 'scan_lookup');
  const c = api('POST', '/api/checkin.php', { action: 'checkin', id: g.id }, 'checkin');
  if (json(c) && json(c).ok) { checkinOk.add(1); rec('checkin', g.id); }
  const okAll = [s, c, api('GET', '/api/checkin.php?list=1', null, 'checkin_list'), api('GET', '/api/guests.php?q=' + encodeURIComponent('壓測'), null, 'guest_search'),
                 api('GET', '/api/seats.php', null, 'seats_list'), api('GET', '/api/seats.php?summary=1', null, 'seats_summary')]
    .every(x => { const j = json(x); return x.status === 200 && j && j.ok; });
  note(check(null, { '單人各項操作成功': () => okAll }));
  const p = track(http.post(`${BASE}/checkin_lookup_submit.php`, { name: g.name, phone: g.tail }, { tags: { op: 'public_lookup' } }));
  note(check(p, { '公開查詢成功': () => json(p) && json(p).ok === true }));
}

export function loginOnly() {
  login(exec.vu.idInTest);
}

export function edge() {
  if (!login(1)) fail('登入失敗');
  // 1. 依序重複掃同一位：第一次成功，之後都是 409 已報到
  const g = GUESTS[1];
  const first = api('POST', '/api/checkin.php', { action: 'checkin', id: g.id }, 'checkin');
  if (json(first) && json(first).ok) { checkinOk.add(1); rec('checkin', g.id); }
  let all409 = true;
  for (let i = 0; i < 5; i++) {
    const d = api('POST', '/api/checkin.php', { action: 'checkin', id: g.id }, 'checkin_dup', ok200or409);
    if (d.status === 409) exp409.add(1); else all409 = false;
  }
  note(check(null, { '重複掃同一位：第一次成功、之後都是 409 已報到': () => json(first) && json(first).ok && all409 }));

  // 2. 兩位工作人員（各自登入）同時報到同一位：1 筆成功、1 筆 409，報到時間不被覆蓋
  const jarA = new http.CookieJar(), jarB = new http.CookieJar();
  const tokA = loginAs('lt_s02', false, jarA), tokB = loginAs('lt_s03', false, jarB);
  const r = GUESTS[3];
  let raceOk = false;
  if (tokA && tokB) {
    const mk = (tok, jar) => ['POST', `${BASE}/api/checkin.php`, JSON.stringify({ csrf: tok, action: 'checkin', id: r.id }),
      { jar, headers: { 'X-CSRF-Token': tok, 'Content-Type': 'application/json' }, tags: { op: 'checkin_race' }, responseCallback: ok200or409 }];
    const res = http.batch([mk(tokA, jarA), mk(tokB, jarB)]).map(track);
    const st = res.map(x => x.status).sort();
    if (st[0] === 200) { checkinOk.add(1); rec('checkin', r.id); }
    if (st[1] === 409) exp409.add(1);
    const at1 = (json(api('GET', `/api/checkin.php?token=${r.token}`, null, 'scan_lookup', null, tokA, jarA)) || {}).data || {};
    sleep(1.2);
    const again = api('POST', '/api/checkin.php', { action: 'checkin', id: r.id }, 'checkin_dup', ok200or409, tokB, jarB);
    if (again.status === 409) exp409.add(1);
    const at2 = (json(api('GET', `/api/checkin.php?token=${r.token}`, null, 'scan_lookup', null, tokB, jarB)) || {}).data || {};
    raceOk = st[0] === 200 && st[1] === 409 && again.status === 409 && !!at1.checked_in_at && at1.checked_in_at === at2.checked_in_at;
  }
  note(check(null, { '兩人同時報到同一位：1 筆成功、1 筆 409，報到時間不變': () => raceOk }));

  // 3. 同姓名＋錯電話連續查詢：前 5 次查無資料，第 6 次應被暫停（429）
  const w = GUESTS[2];
  let last = null;
  for (let i = 0; i < 6; i++) {
    last = track(http.post(`${BASE}/checkin_lookup_submit.php`, { name: w.name, phone: '0000' }, { tags: { op: 'lookup_wrong' }, responseCallback: http.expectedStatuses(200, 429) }));
  }
  if (last.status === 429) exp429.add(1);
  note(check(last, { '同姓名連續查錯第 6 次被暫停（429）': () => last.status === 429 }));
  // 4. 同一來源（模擬共用 Wi-Fi）查其他賓客仍正常
  let others = true;
  for (let i = 4; i < 9; i++) {
    const q = track(http.post(`${BASE}/checkin_lookup_submit.php`, { name: GUESTS[i].name, phone: GUESTS[i].tail }, { tags: { op: 'public_lookup' } }));
    others = others && q.status === 200 && json(q) && json(q).ok === true;
  }
  note(check(null, { '同一來源查其他賓客不受影響': () => others }));
}

// 結果：寫到容器外的報告資料夾；畫面只印精簡摘要（不連外下載任何模組）
export function handleSummary(data) {
  const m = data.metrics;
  const v = n => (m[n] && m[n].values) || {};
  const c = n => v(n).count || 0;
  const lines = [`模式：${TAG}`];
  for (const k of Object.keys(m).sort()) {
    const mm = /^http_req_duration\{op:(.+)\}$/.exec(k);
    if (mm && v(k).count > 0) {
      const x = v(k);
      lines.push(`  ${mm[1].padEnd(14)} 次數 ${String(x.count).padStart(5)}  中位數 ${x.med.toFixed(0).padStart(5)} ms  95% ${x['p(95)'].toFixed(0).padStart(5)} ms  最慢 ${x.max.toFixed(0).padStart(5)} ms`);
    }
  }
  if (c('login_flow') > 0) {
    const x = v('login_flow');
    lines.push(`  完整登入流程   次數 ${String(x.count).padStart(5)}  中位數 ${x.med.toFixed(0).padStart(5)} ms  95% ${x['p(95)'].toFixed(0).padStart(5)} ms  最慢 ${x.max.toFixed(0).padStart(5)} ms`);
  }
  lines.push(`  應用檢查失敗 ${c('app_fail')} 筆（比率 ${((v('unexpected_errors').rate || 0) * 100).toFixed(2)}%）；伺服器錯誤 5xx ${c('http_5xx')}；逾時／連線失敗 ${c('http_no_response')}；非預期 HTTP 狀態比率 ${((v('http_req_failed').rate || 0) * 100).toFixed(2)}%`);
  lines.push(`  預期回應：已報到 409 ${c('expected_409')}；查詢暫停 429 ${c('expected_429')}`);
  if (MODE.startsWith('pub')) {
    lines.push(`  公開查詢：完成 ${c('iterations')} 次；因來不及而略過 ${c('dropped_iterations')} 次`);
  } else {
    lines.push(`  每秒請求 ${(v('http_reqs').rate || 0).toFixed(2)}；報到成功 ${c('checkin_ok')}；禮金登記 ${c('gift_ok')}；排座位 ${c('assign_ok')}（座位不足 ${c('assign_seat_full')}）`);
  }
  const failed = Object.keys(m).filter(k => m[k].thresholds && Object.values(m[k].thresholds).some(t => !t.ok));
  lines.push(failed.length ? `  未達門檻：${failed.join('、')}` : '  門檻：全部通過');
  const counts = { checkin_ok: c('checkin_ok'), gift_ok: c('gift_ok'), assign_ok: c('assign_ok'), seat_full: c('assign_seat_full'),
                   app_fail: c('app_fail'), http_5xx: c('http_5xx'), no_response: c('http_no_response'),
                   iterations: c('iterations'), dropped: c('dropped_iterations') };
  return {
    stdout: lines.join('\n') + '\n',
    [`/out/summary_${TAG}.json`]: JSON.stringify(data, null, 2),
    [`/out/counts_${TAG}.json`]: JSON.stringify(counts),
  };
}
