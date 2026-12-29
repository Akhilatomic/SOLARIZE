// Solarize CRM - core, dashboard, leads, customers, projects
// security: every state-changing call to the API carries the app header (blocks cross-site request forgery)
(() => { const f = window.fetch.bind(window); window.fetch = (u, o = {}) => { if (typeof u === 'string' && /^api\.php/.test(u) && o && String(o.method || 'GET').toUpperCase() === 'POST') { o = { ...o, headers: new Headers(o.headers || {}) }; o.headers.set('X-Solarize', '1'); } return f(u, o); }; })();
const canExport = () => ['admin', 'assistant_manager'].includes(ME && ME.role); // bulk exports: managers only
const $ = (s, r = document) => r.querySelector(s), $$ = (s, r = document) => [...r.querySelectorAll(s)];
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const inr = n => '₹' + Math.round(+n || 0).toLocaleString('en-IN');
const today = () => { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
const dt = s => (s || '').slice(0, 10);
const debounce = (fn, ms = 150) => { let t = 0; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; }; // speed: redraw big tables once the user pauses typing
// speed: long tables put the first rows on screen at once and add the next batch when the last row scrolls into view,
// so a sort, filter or inline edit never lays out thousands of rows nobody is looking at. more(step) appends rows, returns true while rows remain.
const LAZY_FIRST = 200, LAZY_STEP = 300;
function lazyMore(tb, more, pending) {
  if (tb._lazyIO) tb._lazyIO.disconnect();
  if (!pending || !('IntersectionObserver' in window)) { while (pending && more(1e9)); return; } // very old browser: render everything
  const io = tb._lazyIO = new IntersectionObserver(es => { if (!es.some(e => e.isIntersecting)) return; io.disconnect(); if (more(LAZY_STEP)) watch(); });
  const watch = () => { const last = tb.tBodies[0] && tb.tBodies[0].lastElementChild; if (last) io.observe(last); };
  watch();
}
const app = $('#app');
let ME = null, S = {}, CACHE = {}, TAB = {}, STAY = 0;
/* Android app "Solarize Leads" (android/): the CRM runs inside the app, which offers window.SolarizeApp. There the CRM shows the
   Leads page only, stays signed in with a device token kept by the app, and hands its alerts to the phone's notifications. */
const APPLITE = typeof window !== 'undefined' && !!window.SolarizeApp;
/* sign-in page: "Remember this device for 7 days" is ticked unless it was unticked here the last time */
const lgRem = () => { try { return localStorage.getItem('lgRem') !== '0'; } catch (e) { return true; } };
let APP_INFO = {}; /* newest app version and its download address (auth/status) */
const appCall = (fn, ...a) => { try { return window.SolarizeApp[fn](...a); } catch (e) { return ''; } };
if (APPLITE) { document.documentElement.classList.add('applite');
  function AppNote(title, opts) { this.onclick = null; this.close = () => { }; appCall('notify', String(title || ''), String((opts && opts.body) || '')); }
  AppNote.permission = 'granted'; AppNote.requestPermission = () => Promise.resolve('granted'); window.Notification = AppNote; }
/* a phone: touch screen and a narrow window, or the CRM installed as an app on a touch device */
const isPhone = () => { try { const touch = matchMedia('(pointer: coarse)').matches; return touch && (matchMedia('(max-width:820px)').matches || matchMedia('(display-mode: standalone)').matches || navigator.standalone === true); } catch (e) { return false; } };
/* Phones have no `new Notification()` (Android throws, iPhone has it only in the installed app): there the service worker shows
   the notification. PhoneNote stands in for Notification on touch devices, so every alert in the CRM reaches the phone's
   notification shade without changing the places that raise them. A tap brings the CRM to the front and runs the alert's onclick. */
const PHONE_NOTES = {};
(() => {
  if (APPLITE || typeof window === 'undefined' || !('Notification' in window) || !('serviceWorker' in navigator)) return; /* the Android app has its own (above) */
  let touch = false; try { touch = matchMedia('(pointer: coarse)').matches; } catch (e) { }
  if (!touch) return;
  const N = window.Notification;
  function PhoneNote(title, opts) {
    const id = 'n' + Date.now() + Math.random().toString(36).slice(2, 8); this.onclick = null; this.close = () => { };
    PHONE_NOTES[id] = this;
    navigator.serviceWorker.ready.then(r => r.showNotification(title, Object.assign({ icon: 'assets/icon-192.png', badge: 'assets/icon-192.png' }, opts || {}, { data: { id } }))).catch(() => { });
  }
  Object.defineProperty(PhoneNote, 'permission', { get: () => N.permission });
  PhoneNote.requestPermission = (...a) => N.requestPermission(...a);
  window.Notification = PhoneNote;
  navigator.serviceWorker.addEventListener('message', e => { const id = e.data && e.data.solNote, n = id && PHONE_NOTES[id]; if (!n) return; delete PHONE_NOTES[id]; try { if (typeof n.onclick === 'function') n.onclick(); } catch (x) { } });
})();
/* Menu tabs (app43.js): true inside a tab's page-frame. The outer window keeps the side menu, the top bar and every alert. */
let FRAME = false; try { FRAME = window !== window.parent && !!window.frameElement && window.frameElement.classList.contains('mt-f') && !!window.parent.TABS; } catch (e) { }
/* Parts of the CRM that are loaded only when they are needed (owner 2026-12-23: "tune this crm at the max … speed"). index.html lists
   them as <link data-lazy="group" href="…?v=">: need('docs') runs the group's scripts once, in that order, after the groups it uses.
     login = the sign-in screen · docs = Quotation maker, KSEB / bank / MNRE papers, Accounts, warranty card and tax bill, reading of papers
     set = quotation list, Meta Ads, Settings, Admin · cust = one customer's page · mail / wa / cal = Email, WhatsApp, Calendar (the main window also
     runs their badges and reminders) · tasks = Staff tasks · survey = Site survey
     dash = the admin's dashboard · notfe = the NOT-Fe page · assoc = the Business Associates page · svcr = the Service desk rules · svc = the Service desk · folder = Folder · audit = Audit log
   route() loads what a page uses (LAZY_PAGE) before it draws it. Functions that are called from anywhere (LAZY_FN) have a stand-in here
   that loads the group and then runs the real one, which has taken the stand-in's place by then. A NEW call from a file that is always
   loaded into one of these groups needs the same: tests/lazy.test.js checks it. */
const LAZY_USES = { svc: ['docs', 'svcr', 'survey'], docs: ['cust', 'mail'], set: ['mail'], dash: ['pic'], login: ['pic'] };
const LAZY_PAGE = { quotes: ['set', 'docs'], ads: ['set'], settings: ['set'], admin: ['set'], email: ['mail'], whatsapp: ['wa'], calendar: ['cal'], tasks: ['tasks'], survey: ['survey'], kseb: ['docs'], bank: ['docs'], mnre: ['docs'], accounts: ['docs'], service: ['svc'], folder: ['folder'], auditlog: ['audit'], notfe: ['notfe'], associates: ['assoc'], loans: ['loan', 'docs'], salesrep: ['salesrep'] };
const LAZY_ONE = { customers: ['cust', 'docs', 'svcr'], projects: ['docs'] }; /* one customer / one project; their lists need nothing more */
const LAZY_FN = { login: ['lgView'], cust: ['custImport'], mail: ['startMail', 'dashMail', 'emList'], wa: ['startWa'], cal: ['startCal'], tasks: ['tskLinkBox', 'tskOpen'], survey: ['svAddBox', 'svShrink', 'svPostpone'], docs: ['qmShowQuote', 'qmKeepLeadQuotes', 'qmOpenSettings', 'acMaterials', 'acTemplates', 'acTplEditor', 'svFormDownload', 'svReportDownload'],
  svc: ['sdkGive', 'sdkProfileTab', 'sdkNewTicket', 'sdkWaHand', 'sdkClaimView'], audit: ['alogView'], notfe: ['notfeBox'], assoc: ['assocBox'] };
/* a lead's site survey in its action menu: 'id|status|visit date' (leads/list) */
const leadSvLabel = v => { const [, st, d] = String(v).split('|'); return st === 'Done' ? 'View site survey' : st === 'Skipped' ? 'Site survey · skipped' : 'Site survey · ' + (d ? new Date(d + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }) : 'no date yet'); };
const LAZY_GOT = {}; /* group or address -> promise */
const lazyUrls = g => [...document.querySelectorAll(`link[data-lazy="${g}"]`)].map(l => l.getAttribute('href'));
/* Navy look (assets/navy.css; Settings › Company): a class on <html>. The choice is kept in this browser too, so the right look is there
   from the first moment, before the settings have been read. From a menu tab it is set in the main window and every other tab as well. */
const navyKept = () => { try { return localStorage.navy !== '0'; } catch (e) { return true; } };
function navyLook(on) {
  try { localStorage.navy = on ? '1' : '0'; } catch (e) { }
  const w = FRAME ? parent : window;
  [w, ...[...w.document.querySelectorAll('.mt-f')].map(f => f.contentWindow)].forEach(x => { try { x.document.documentElement.classList.toggle('navy', !!on); } catch (e) { } });
}
if (typeof document !== 'undefined' && document.documentElement) document.documentElement.classList.toggle('navy', navyKept());
function lazyFile(u) {
  return LAZY_GOT[u] || (LAZY_GOT[u] = new Promise((ok, bad) => { const s = document.createElement('script'); s.src = u; s.async = false; /* run in the order they are added */
    s.onload = ok; s.onerror = () => { s.remove(); bad(new Error('This part of the CRM could not be loaded. Check the internet connection and reload the page.')); }; document.head.appendChild(s); }));
}
function need(...gs) {
  return Promise.all(gs.map(g => LAZY_GOT[g] || (LAZY_GOT[g] = need(...(LAZY_USES[g] || [])).then(() => Promise.all(lazyUrls(g).map(lazyFile))))));
}
for (const g in LAZY_FN) for (const n of LAZY_FN[g]) {
  const wait = window[n] = async (...a) => { try { await need(g); } catch (e) { sayBad(e.message); return; } if (window[n] !== wait) return window[n](...a); };
}
/* a while after the CRM has opened, the parts this person can use are fetched into the browser's cache (not run): they open at once later */
function lazyAhead() {
  if (FRAME || APPLITE || (navigator.connection && navigator.connection.saveData)) return;
  const gs = ['cust', 'mail', 'set', 'tasks', 'survey', 'cal', 'wa', ...(['quotes', 'checklist', 'loans', 'customers', 'accounts'].some(canR) ? ['docs'] : []), 'svcr', ...(canR('service') ? ['svc'] : []), ...(canR('folder') ? ['folder'] : [])];
  setTimeout(() => gs.flatMap(lazyUrls).forEach(u => { if (LAZY_GOT[u]) return; const l = document.createElement('link'); l.rel = 'prefetch'; l.as = 'script'; l.href = u; document.head.appendChild(l); }), 4000);
}
/* small things the always-loaded files share with the parts above */
const pad2 = n => String(n).padStart(2, '0');
let PFT_OPEN = null;
const isMobile = () => matchMedia('(max-width:820px)').matches || /Android|iPhone|iPad/i.test(navigator.userAgent);
function copyText(t, what) {
  const ok = () => toast(`Copied${what ? ' ' + what : ''}`);
  if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(t).then(ok, () => fallback());
  fallback();
  function fallback() { const a = document.createElement('textarea'); a.value = t; a.style.position = 'fixed'; a.style.opacity = '0'; document.body.appendChild(a); a.select(); try { document.execCommand('copy'); ok(); } catch (e) { } a.remove(); }
}
let PFT = 'overview', PFT_ID = 0;
let WA = { tab: null, chat: null, f: '', q: '', on: null, info: true, timer: null, sig: '' };
function waLaunch(phone, text) {
  const n = waNum(phone), t = text ? encodeURIComponent(text) : '';
  if (isMobile()) { window.open(`https://wa.me/${n}${t ? '?text=' + t : ''}`, '_blank'); return; }
  const w = Math.min(620, Math.round(screen.availWidth * 0.42)), h = screen.availHeight;
  const url = n ? `https://web.whatsapp.com/send?phone=${n}${t ? '&text=' + t : ''}` : t ? `https://wa.me/?text=${t}` : 'https://web.whatsapp.com/';
  const win = window.open(url, 'jasperwa', `width=${w},height=${h},left=${screen.availWidth - w},top=0`);
  if (!win) toast('Allow pop-ups for this site to open WhatsApp Web', true); else win.focus();
}
const ymd = d => d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate());
const pdate = s => { const [y, m, d] = s.slice(0, 10).split('-').map(Number); return new Date(y, m - 1, d); };
const addD = (d, n) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
const hm = t => t ? (+t.slice(0, 2) % 12 || 12) + ':' + t.slice(3, 5) + (+t.slice(0, 2) < 12 ? ' am' : ' pm') : '';
const fdt = d => d ? new Date(d + 'T00:00:00').toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) : '—';
const MODS = [ // id, label, icon, perm
  ['dashboard', 'Dashboard', '<i class="i i-dashboard"></i>', 'dashboard'], ['customers', 'Customers', '<i class="i i-users"></i>', 'customers'], ['leads', 'Leads', '<i class="i i-target"></i>', 'leads'], ['notfe', 'NOT-Fe', '<i class="i i-bolt"></i>', 'leads'], ['associates', 'Business Associates', '<i class="i i-handshake"></i>', 'associates'], ['calendar', 'Calendar', '<i class="i i-calendar"></i>', 'calendar'], ['tasks', 'Tasks', '<i class="i i-todo"></i>', 'tasks'], ['survey', 'Site survey', '<i class="i i-pin"></i>', 'survey'], /* owner 2026-12-24: customers and leads just below the dashboard */
  ['projects', 'Project pipeline', '<i class="i i-project"></i>', 'projects'], ['folder', 'Folder', '<i class="i i-file"></i>', 'folder'], ['quotes', 'Quotations', '<i class="i i-receipt"></i>', 'quotes'], ['salesrep', 'Sales report', '<i class="i i-star"></i>', 'salesrep'], ['service', 'Service desk', '<i class="i i-tool"></i>', 'service'],
  ['subsidy', 'Subsidy (PM Surya Ghar)', '<i class="i i-coin"></i>', 'checklist'], ['kseb', 'KSEB documentation', '<i class="i i-folder"></i>', 'checklist'], ['bank', 'Bank documentation', '<i class="i i-bank"></i>', 'loans'], ['loans', 'Loan follow-up', '<i class="i i-phone"></i>', 'loans'], ['mnre', 'MNRE Agreement', '<i class="i i-award"></i>', 'loans'],
  ['fees', 'Finance', '<i class="i i-wallet"></i>', 'fees'], ['accounts', 'Accounts', '<i class="i i-ledger"></i>', 'accounts'], ['whatsapp', 'WhatsApp', '<i class="i i-whatsapp"></i>', 'whatsapp'], ['email', 'Email', '<i class="i i-mail"></i>', 'email'], ['ads', 'Meta Ads', '<i class="i i-megaphone"></i>', 'ads'], ['attendance', 'Attendance', '<i class="i i-clock"></i>', 'attendance'], ['leaves', 'Leaves', '<i class="i i-leave"></i>', 'leaves'], ['settings', 'Settings', '<i class="i i-gear"></i>', 'settings'], ['auditlog', 'Audit log', '<i class="i i-history"></i>', 'auditlog'], ['recycle', 'Recycle bin', '<i class="i i-trash"></i>', 'recycle'], ['admin', 'Admin panel', '<i class="i i-shield"></i>', 'admin']];
/* Settings › Modules: a part the admin switched off is hidden everywhere (MOD_SWITCHES in api/lib.php). modOn(key); pageOn(menu page) */
const modOn = k => !((S && S.mods_off) || []).includes(k);
const MOD_PAGES = { tasks: 'tasks', survey: 'survey', referrals: 'referral', whatsapp: 'wainbox' }, pageOn = p => !MOD_PAGES[p] || modOn(MOD_PAGES[p]);
const canW = m => ME && modOn(m) && (ME.write === '*' || ME.write.includes(m));
const FIN = () => canR('finance');
const canR = m => ME && modOn(m) && (ME.read === '*' || ME.read.includes(m));
/* Lead type (who brought the lead): Own = the staff member's own contact; Office and Meta = company leads. It decides the incentive (api/comm.php). */
const LT_NAMES = { own: 'Own lead', office: 'Office', meta: 'Meta' }, LT_OPTS = [['', 'Choose…'], ['own', 'Own lead'], ['office', 'Office'], ['meta', 'Meta']];
const ltBadge = t => LT_NAMES[t] ? `<span class="pill ltp lt-${t}" title="Lead type">${LT_NAMES[t]}</span>` : '';
const BA = () => !!ME && ME.role === 'ba'; // Business Associate: own leads & customers only, no money, no WhatsApp, cannot delete or revert customers

/* One way to open a print window (tax bill, receipts, warranty letter, fee lists, old-style quotation): the page is written into a
   new tab, and once its pictures have loaded the print box opens - started from here, because the CRM's content rules do not let
   a script inside the new tab run. o.before(win) runs just before printing (fitting a page); o.blocked = what to say when the
   browser refused the new tab. Returns the window, or null. */
function printWin(html, o = {}) {
  const w = window.open('', '_blank'); if (!w) { sayBad(o.blocked || 'Allow pop-ups to print or save the PDF'); return null; }
  /* the shared u-* classes (app2.css, styles that used to be inline) are not loaded in the print window: copy them in */
  let u = ''; try { u = [...document.styleSheets].flatMap(s => { try { return [...s.cssRules]; } catch (e) { return []; } }).filter(r => r.selectorText && /^\.u-/.test(r.selectorText)).map(r => r.cssText).join(''); } catch (e) { }
  if (u) html = /<\/head>/i.test(html) ? html.replace(/<\/head>/i, `<style>${u}</style></head>`) : `<style>${u}</style>` + html;
  w.document.write(html); w.document.close();
  const go = () => setTimeout(() => { try { if (o.before) o.before(w); w.focus(); w.print(); } catch (e) { } }, o.delay || 300);
  const wait = [...w.document.images].filter(i => !i.complete); let n = wait.length;
  if (!n) go(); else { const one = () => { if (--n === 0) go(); }; wait.forEach(i => { i.addEventListener('load', one); i.addEventListener('error', one); }); }
  return w;
}
/* Messages are shown inside the CRM (a red note, bottom right), not as a browser pop-up: a pop-up stops the whole page until it is
   pressed and, on a phone, covers the form. Before the notes exist (the very first moments) the browser's own box is the fallback. */
const sayBad = msg => { if (typeof toast === 'function') toast(msg, true); else alert(msg); };
/* No connection: one note for a save that could not be sent (what was typed stays on the screen - press Save again), and a small
   banner at the top for as long as the device is offline. Background refreshes fail silently, as before. */
let NET_SAID = 0;
function netDown(saving) {
  if (saving && Date.now() - NET_SAID > 4000) { NET_SAID = Date.now(); sayBad('No internet connection - this was not saved. What you typed is still here: check the connection and try again.'); }
  return { error: 'No internet connection', offline: 1, quiet: 1 };
}
function netBanner() {
  let b = document.getElementById('netoff');
  if (navigator.onLine === false) { if (!b) { b = document.createElement('div'); b.id = 'netoff'; b.setAttribute('role', 'status'); b.innerHTML = '<i class="i i-alert"></i><span>No internet connection - changes cannot be saved until it is back</span>'; document.body.appendChild(b); } }
  else if (b) { b.parentNode.removeChild(b); if (typeof toast === 'function') toast('Back online'); }
}
if (!FRAME) { window.addEventListener('offline', netBanner); window.addEventListener('online', netBanner); document.addEventListener('DOMContentLoaded', netBanner); }
async function api(m, a, body, qs = '') {
  const opt = body instanceof FormData ? { method: 'POST', body } : body !== undefined ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : {};
  let r; try { r = await fetch(`api.php?m=${m}&a=${a}${qs}`, opt); } catch (e) { throw netDown(body !== undefined); }
  const j = await r.json().catch(() => ({ error: 'Bad server response' }));
  if (r.status === 401 && m !== 'auth') { if (!window.SGO) boot(); throw j; } /* SGO: the sign-out goodbye is playing (app38.js); the reload follows */
  /* Every error is thrown. Sign-in errors get no pop-up: the sign-in form shows them under the button (they used to come back as a
     normal answer, so the form reloaded and "Wrong username or password" / "Too many wrong attempts" never appeared).
     quiet: the page shows its own prompt (e.g. email password changed). */
  if (j.error) { if (!j.quiet && !(m === 'auth' && (a === 'login' || a === 'setup'))) sayBad(j.error); throw j; }
  if (body !== undefined && typeof moSaved === 'function') moSaved(a); /* a short green tick on the button that saved (app49.js) */
  if (m === 'leads' && a === 'save' && typeof refreshFeed === 'function') setTimeout(refreshFeed, 0); // edited leads leave "New leads to contact"
  return j;
}
const list = (m, qs = '') => api(m, 'list', undefined, qs);
const waNum = p => { const d = String(p || '').replace(/\D/g, ''); return d.length === 10 ? '91' + d : d; };
const pill = (t, c = '') => `<span class="pill ${c}">${esc(t)}</span>`;
const stageCls = s => (typeof SUBSIDY !== 'undefined' && SUBSIDY.CLS[s]) || ({ Won: 'g', Commissioned: 'g', Closed: 'g', Released: 'g', Approved: 'g', Lost: 'r', New: 'b', Survey: 'b', Submitted: 'y', Applied: 'y', 'Under review': 'y' }[s] || '');

async function boot(pre) {
  /* a tab opened together with the main window: the sign-in and settings the main window read a moment ago, not a second request */
  if (FRAME && !pre) try { const b = parent.BOOT_ST; if (b && Date.now() - b.at < 10000) pre = JSON.parse(b.s); } catch (e) { }
  let s = pre && pre.auth ? pre : await api('auth', 'status', undefined, '&boot=1'); /* pre: the status that came with the sign-in answer */
  let out = false; try { out = sessionStorage.getItem('solOut') === '1'; sessionStorage.removeItem('solOut'); } catch (e) { }
  if (out && s.auth && !pre) { try { await api('auth', 'logout', {}); } catch (e) { } s = await api('auth', 'status', undefined, '&boot=1'); } /* just signed out, but the sign-out had not landed yet */
  if (!s.auth && APPLITE && !s.setup) { const t = appCall('getToken'); /* the app's device token signs in again without the password */
    if (t) { let ok = false; try { const r = await fetch('api.php?m=auth&a=app_login', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ token: t }) }); ok = r.ok; } catch (e) { return appOffline(); }
      if (ok) return boot(); appCall('clear'); } }
  if (!s.auth) { if (FRAME) { try { parent.TABS.signedOut(); } catch (e) { } return; } /* signed out while a tab was open: the whole window goes to the sign-in page */
    loginView(s.setup, s.brand || {}); if (typeof idleSignedOut === 'function') idleSignedOut(); return; }
  if (!FRAME && s.settings) window.BOOT_ST = { at: Date.now(), s: JSON.stringify(s) };
  ME = s.user; S = s.settings || await api('settings', 'get');
  if (!!S.navy !== navyKept() || !document.documentElement.classList.contains('navy') === !!S.navy) navyLook(!!S.navy);
  STAY = (+s.stay || 0) * 1000; /* a remembered device (7 days) or a phone signed in for the day: no sign-out for inactivity before this time (app38.js) */
  APP_INFO = s.app || {};
  if (APPLITE) { STAY = Date.now() + 3650 * 864e5; /* the app stays signed in until Sign out */
    if (typeof startIdle === 'function') startIdle(); shell(); mountBell(); startMeta(); startDisc(); if (typeof startPresence === 'function') startPresence(); route(); appCall('ready'); /* the app's opening screen may go */ return; }
  if (FRAME) return bootFrame();
  if (typeof startIdle === 'function' && startIdle()) return; /* not used for too long: signing out */
  shell(); mountBell(); if (typeof startSideFeed === 'function') startSideFeed(); if (typeof startPresence === 'function') startPresence(); if (typeof startFeas === 'function') startFeas(); if (typeof startFeasPop === 'function') startFeasPop(); if (typeof startSvcPop === 'function') startSvcPop(); if (typeof startSvyPop === 'function') startSvyPop(); if (typeof incNoteCheck === 'function') incNoteCheck(); startMeta(); startHr(); startDisc(); route(); lazyAhead();
  setTimeout(() => { if (canR('calendar')) startCal(); if (canR('whatsapp') && modOn('wainbox')) startWa(); if (canR('email')) startMail(); }, 1500); /* reminders and badges: after the page itself */
}
/* the sign-in screen: glass over the sunrise or the owner's login photo, with the sign-in animation (assets/app54.js, login.css) */
function loginView(setup, brand) { return lgView(setup, brand); }
function shell() {
  const items = MODS.filter(m => m[0] === 'loans' ? false /* under Finance (app15.js) */ : APPLITE ? m[0] === 'leads' : m[0] === 'admin' ? ME.role === 'admin' : m[0] === 'fees' ? feesNavItems().length > 0 : canR(m[3]) && pageOn(m[0]));
  app.innerHTML = `<div id="shell"><aside id="side"><h1 class="brand"><img src="assets/logo.png" alt="Jasper"><span class="bt">Solarize <span>CRM</span></span><button type="button" class="sbpin" id="sbpin" aria-pressed="false"><i class="i i-pin"></i></button></h1>
   ${navHtml(items)}
   ${APPLITE ? appVerHtml() : ''}</aside><div class="content"><div class="top"><button class="btn sec burger" id="bg"><i class="i i-menu"></i></button><h2 id="title"></h2>
   <div id="pwb" class="acctw"><button class="acct" id="acct" title="Account"><span class="acav" data-pres="${ME.id}">${avImg(ME.id, ME.avatar, ME.name)}</span><span class="acn">${esc(ME.name)}<small>${esc(ME.role_name || ME.role)}</small></span></button>
    <div class="card menu acm hide" id="acm"><div class="acmh"><span class="acav big">${avImg(ME.id, ME.avatar, ME.name)}</span><div><b>${esc(ME.name)}</b><small class="mut">${esc(ME.role_name || ME.role)} · @${esc(ME.username || '')}</small></div></div><button id="pdp"><i class="i i-user"></i>Change photo</button><button id="pdr" ${ME.avatar ? '' : 'hidden'}><i class="i i-x"></i>Remove photo</button><button id="pwc"><i class="i i-lock"></i>Change password</button><button id="mtsw" class="mt-sw"><i class="i i-file"></i>Open menus in tabs: ${TABS.off() ? 'Off' : 'On'}</button><button id="lo"><i class="i i-x"></i>Sign out</button></div></div></div><div id="tpw" class="tpw" aria-hidden="true" hidden></div><div id="navbk" class="navbk" hidden></div><main id="main"></main></div><div id="scrim"></div></div>`;
  $('#bg').onclick = () => { $('#side').classList.toggle('open'); document.body.classList.toggle('drawer', $('#side').classList.contains('open')); };
  $('#scrim').onclick = () => { $('#side').classList.remove('open'); document.body.classList.remove('drawer'); };
  $('#acct').onclick = e => { e.stopPropagation(); $('#acm').classList.toggle('hide'); };
  document.addEventListener('click', e => { const m = $('#acm'); if (m && !m.contains(e.target)) m.classList.add('hide'); });
  new MutationObserver(fitSoon).observe($('#main'), { childList: true, subtree: true });
  $('#lo').onclick = async () => { $('#acm').classList.add('hide'); if (typeof idleOut === 'function') return idleOut(false, true); await api('auth', 'logout', {}); location.hash = ''; location.reload(); }; /* idleOut (app38.js) is the quick path; true = with the goodbye animation */
  $('#pdp').onclick = () => { $('#acm').classList.add('hide'); pickAvatar(0, ME.name, setMyAvatar); };
  $('#pdr').onclick = () => { $('#acm').classList.add('hide'); removeAvatar(0, setMyAvatar); };
  $('#pwc').onclick = async () => { $('#acm').classList.add('hide'); const o = await askText('Current password'); if (!o) return; const n = await askText('New password (at least 8 characters, letters and numbers). You will stay signed in here; other devices are signed out.'); if (!n) return; await api('auth', 'password', { old: o, new: n }); toast('Password changed'); };
  $('#mtsw').onclick = () => TABS.setOff(!TABS.off());
  if (APPLITE) appVerBind();
  if (FRAME) return; /* a tab's page-frame: its own menu and top bar stay hidden */
  navBind();
  TABS.mount();
  sideAuto();
}
/* Desktop sidebar: shrinks to an icon rail 2 seconds after it was last used and opens over the page
   when the mouse rests on it, so pages get the full width. The pin keeps it open (remembered per
   browser). Phones keep the slide-in drawer. */
function sideAuto() {
  const s = $('#side'), b = document.body, mq = matchMedia('(min-width:821px)'), pin = $('#sbpin');
  let tOpen = 0, tHide = 0;
  const pinned = () => { try { return localStorage.sidePin === '1'; } catch (e) { return false; } };
  const on = () => b.classList.contains('sbah');
  const hide = () => { clearTimeout(tOpen); clearTimeout(tHide); if (on()) s.classList.add('mini'); };
  const show = () => { clearTimeout(tOpen); clearTimeout(tHide); s.classList.remove('mini'); };
  const later = () => { clearTimeout(tHide); tHide = setTimeout(hide, 2000); };
  const mode = () => {
    const p = pinned(), auto = mq.matches && !p;
    b.classList.toggle('sbah', auto); b.classList.toggle('sbpinned', p);
    pin.setAttribute('aria-pressed', p); pin.title = p ? 'Auto-hide the sidebar' : 'Keep the sidebar open';
    show(); if (auto && !s.matches(':hover')) later();
  };
  pin.onclick = () => { try { localStorage.sidePin = pinned() ? '0' : '1'; } catch (e) { } mode(); };
  const drawer = $('#bg').onclick; /* the menu button opens the rail too: the only way in on a touch screen */
  $('#bg').onclick = e => on() ? (s.classList.contains('mini') ? show() : hide()) : drawer(e);
  s.addEventListener('pointerenter', e => { if (e.pointerType !== 'mouse' || !on()) return; clearTimeout(tHide); if (s.classList.contains('mini')) tOpen = setTimeout(show, 120); });
  s.addEventListener('pointerleave', e => { if (e.pointerType !== 'mouse' || !on()) return; clearTimeout(tOpen); if (!s.classList.contains('mini')) later(); });
  s.addEventListener('click', e => { const a = e.target.closest('a'); if (!a || !on()) return; if (a.classList.contains('sgh')) return; hide(); }); /* a group heading only folds (app83.js) */
  s.addEventListener('focusin', e => { if (on() && e.target.matches(':focus-visible')) show(); });
  s.addEventListener('focusout', e => { if (on() && !s.contains(e.relatedTarget) && !s.matches(':hover')) later(); });
  document.addEventListener('pointerdown', e => { if (on() && !s.contains(e.target) && !e.target.closest('#bg') && !s.classList.contains('mini')) hide(); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && on() && !s.classList.contains('mini')) hide(); });
  mq.addEventListener('change', mode);
  mode();
}
/* ALOG_NAV: the address the person went to (or the CRM opened on); the page it shows logs one "opened" in the Audit log (alogOpen) */
let ALOG_NAV = location.hash;
const alogOpen = () => { if (ALOG_NAV !== location.hash) return ''; ALOG_NAV = ''; return '&open=1'; };
window.onhashchange = () => { ALOG_NAV = location.hash; if (ME) route(); };
let ROUTE_N = 0; // each navigation gets a number, so a slow page you already left can't paint its error over the page you are on
/* Back button on every page (owner's rule 2026-11-20): it goes to the page you came from - the last page visited in this window
   (or menu tab) - and says which ("← Back to Customers"). With nothing before it (a page opened directly), it goes one level up:
   a customer → Customers, any page → Dashboard. The trail lives in sessionStorage per window / menu tab, so a reload keeps it. */
const NAVK = 'navTrail' + (location.search.match(/[?&]tab=([\w-]+)/) || ['', ''])[1];
let NAVBACK = false;
const navNorm = h => { h = String(h || '').replace(/\/$/, ''); return h && h !== '#' && h !== '#/' ? h : '#/dashboard'; };
const navGet = () => { try { return JSON.parse(sessionStorage.getItem(NAVK) || '[]'); } catch (e) { return []; } };
const navSet = a => { try { sessionStorage.setItem(NAVK, JSON.stringify(a.slice(-50))); } catch (e) { } };
function navName(h) {
  const [, mod = 'dashboard', id] = h.split('/'), m = typeof MODS !== 'undefined' && MODS.find(x => x[0] === mod);
  const base = m ? m[1] : mod.charAt(0).toUpperCase() + mod.slice(1);
  return id && /^\d+$/.test(id) ? ({ customers: 'customer', projects: 'project', quotes: 'quotation', survey: 'site survey', service: 'service desk', tasks: 'task', subsidy: 'Subsidy' }[mod] ? (mod === 'subsidy' ? 'Subsidy' : 'the ' + { customers: 'customer', projects: 'project', quotes: 'quotation', survey: 'site survey', service: 'service desk', tasks: 'task' }[mod]) : base) : base;
}
function navTrack() {
  const box = document.getElementById('navbk'); if (!box) return;
  const h = navNorm(location.hash); let a = navGet();
  if (NAVBACK) { NAVBACK = false; while (a.length && a[a.length - 1] !== h) a.pop(); if (!a.length) a.push(h); }
  else if (a[a.length - 1] === h) { /* same page drawn again */ }
  else if (a[a.length - 2] === h) a.pop(); /* the browser's own Back */
  else a.push(h);
  navSet(a);
  const prev = a.length > 1 ? a[a.length - 2] : null, [, mod = 'dashboard', id] = h.split('/');
  const to = prev || (id ? '#/' + mod : mod !== 'dashboard' ? '#/dashboard' : null);
  if (!to) { box.hidden = true; box.innerHTML = ''; return; }
  box.hidden = false;
  box.innerHTML = `<button type="button" class="navbk-b" title="Back to ${esc(navName(to))}"><i class="i i-chev"></i><span>Back to ${esc(navName(to))}</span></button>`;
  box.firstChild.onclick = () => { if (prev) NAVBACK = true; location.hash = to; };
}
/* the calm picture behind the top of every page (owner 2026-12-25; look: .tpw in dash.css): the same on all of them, another one every day and not the one of the admin's dashboard, which has its own (app78.js).
   It moves on a computer only (app79.js). It stands outside the page itself, so a page drawn again does not start it afresh, and no page waits for it */
function topPic(mod, id) {
  const w = $('#tpw'); if (!w) return;
  w.hidden = (mod === 'dashboard' && ME.role === 'admin') || mod === 'leads' || (mod === 'customers' && !id); if (w.hidden) return; /* no picture above the Customers and Leads lists (owner 2026-12-29) */
  need('pic').then(() => { const c = 'dpic cu-bg b' + ((dayPic(today()) + 2) % 6 + 1); if (w.firstChild && w.firstChild.className === c) return;
    w.innerHTML = `<div class="${c}"></div>`; return picMove(w.firstChild); }).catch(() => { });
}
async function route() {
  if (TABS.live) return TABS.route(); /* the outer window only shows tabs; each tab's frame draws its own page */
  if (APPLITE && !/^#\/leads(\/|$)/.test(location.hash)) { const other = /^#\/[a-z]/.test(location.hash) && !/^#\/dashboard/.test(location.hash); history.replaceState(null, '', '#/leads'); if (other && typeof toast === 'function') toast('The app has Leads only. Open the CRM in a browser for the other pages.'); } /* Android app: Leads only */
  const [, mod = 'dashboard', id] = location.hash.split('/');
  if (FRAME) tabFrameRoute(); /* the outer window follows: tab name, address bar, side menu mark */
  const nav = ++ROUTE_N;
  $$('aside a').forEach(a => a.classList.toggle('on', a.dataset.m === mod)); navCur();
  $('#side')?.classList.remove('open'); document.body.classList.remove('drawer');
  const t = MODS.find(m => m[0] === mod);
  $('#title').innerHTML = t ? `<span class="ft t-${t[0]}">${t[2]}</span><span class="ttl">${esc(t[1])}</span>` : '';
  const main = $('#main'); main.className = 'pg-' + mod + ((mod === 'customers' && !id) || (mod === 'leads' && !APPLITE) ? ' pg-slim' : ''); /* pg-slim: two slim rows above the list on a computer (dash.css) */ main.innerHTML = typeof moSkeleton === 'function' ? moSkeleton() : '<p class="mut">Loading…</p>';
  navTrack(); topPic(mod, id); /* the Back button above every page, and the picture behind it */
  const pages = { dashboard: () => pgDashboard, leads: () => pgLeads, customers: () => id ? pgCustomer : pgCustomers, projects: () => id ? pgProject : pgPipeline, quotes: () => id ? pgQuote : pgQuotes, service: () => id ? pgTicket : pgService, tasks: () => pgTasks, notfe: () => pgNotfe, associates: () => pgAssociates, folder: () => pgFolder, recycle: () => pgRecycle, auditlog: () => pgAuditLog, email: () => pgEmail, fees: () => pgFees, calendar: () => pgCalendar, attendance: () => pgAttendance, leaves: () => pgLeaves, survey: () => id ? pgSurvey : pgSurveys, subsidy: () => pgSubsidy, kseb: () => pgKseb, bank: () => pgBank, loans: () => pgLoans, salesrep: () => pgSalesRep, mnre: () => pgMnre, comm: () => pgComm, referrals: () => pgReferrals, accounts: () => pgAccounts, whatsapp: () => pgWa, ads: () => pgAds, settings: () => pgSettings, admin: () => pgAdmin }; /* read only once the page's part is loaded */
  if (!pageOn(mod)) { main.innerHTML = `<div class="card"><h3>${esc(t ? t[1] : 'This page')} is switched off</h3><p class="mut">Nothing is deleted. ${ME.role === 'admin' ? 'Switch it on in <a href="#/settings/modules">Settings › Modules</a>.' : 'The admin can switch it on in Settings › Modules.'}</p></div>`; return; }
  if (t && t[0] !== 'admin' && !canR(t[3])) { main.innerHTML = '<p>Not allowed.</p>'; return; }
  const uses = [...(LAZY_PAGE[mod] || []), ...(id && LAZY_ONE[mod] || [])];
  if (uses.length) { try { await need(...uses); } catch (e) { if (nav === ROUTE_N) { main.innerHTML = `<p class="over">${esc(e.message)}</p><button type="button" class="btn" id="lzr"><i class="i i-refresh"></i> Reload</button>`; $('#lzr').onclick = () => location.reload(); } return; } if (nav !== ROUTE_N) return; } /* another page was opened meanwhile */
  const fn = (pages[mod] || pages.dashboard)();
  try { await fn(id && id !== 'new' ? +id : id); if (nav === ROUTE_N && typeof moPage === 'function') moPage(); } catch (e) { if (!e.error) { if (nav === ROUTE_N) main.innerHTML = `<p class="over">Error: ${esc(e.message || e)}</p>`; console.error(e); } }
}

// ---------- fit-to-window: no horizontal scrolling anywhere ----------
// Tables keep their columns while they fit; when a table can't fit (or its container is narrower than data-min),
// it switches to stacked rows (each row becomes a compact block of labelled fields). Scroll boxes (.fitbox) fill the window height.
function autoFit() {
  const main = $('#main'); if (!main) return;
  $$('table', main).forEach(t => {
    const box = t.parentElement; if (!box || !box.clientWidth || t.dataset.nofit) return;
    const hs = [...t.querySelectorAll(':scope > thead th')].map(th => th.textContent.replace(/[⇅↑↓]/g, '').trim());
    if (hs.length) t.querySelectorAll(':scope > tbody > tr').forEach(tr => [...tr.children].forEach((td, i) => { if (td.dataset.label === undefined && !td.hasAttribute('colspan')) td.dataset.label = hs[i] || ''; }));
    const min = +t.dataset.min || 0;
    t.classList.remove('stack');
    if ((min && box.clientWidth < min) || t.scrollWidth > box.clientWidth + 1 || (box.clientWidth < 600 && hs.length >= 4)) t.classList.add('stack'); // phones: 4+ columns read better as cards
  });
  $$('.fitbox', main).forEach(b => { const top = b.getBoundingClientRect().top; b.style.maxHeight = Math.max(280, innerHeight - top - 18) + 'px'; });
}
let _fitRaf = 0; const fitSoon = () => { cancelAnimationFrame(_fitRaf); _fitRaf = requestAnimationFrame(autoFit); };
addEventListener('resize', fitSoon);
function popMenu(btn, items, pick) {
  const old = $('#pmenu'); if (old) old.remove();
  if (FH) FH.classList.remove('on'); /* the hover card of the row would lie over the menu */
  const m = document.createElement('div'); m.id = 'pmenu'; m.className = 'card menu';
  m.innerHTML = items.filter(Boolean).map(([a, i, t]) => `<button data-m="${a}"><i class="i i-${i}"></i>${t}</button>`).join('');
  document.body.appendChild(m);
  const r = btn.getBoundingClientRect(), mh = m.offsetHeight;
  m.style.left = Math.max(8, Math.min(innerWidth - m.offsetWidth - 8, r.right - m.offsetWidth)) + 'px'; m.style.top = (r.bottom + mh + 8 > innerHeight ? Math.max(8, r.top - mh - 6) : r.bottom + 6) + 'px';
  $$('[data-m]', m).forEach(b => b.onclick = () => { m.remove(); pick(b.dataset.m); });
  setTimeout(() => document.addEventListener('click', function h(e) { if (!m.contains(e.target)) { m.remove(); document.removeEventListener('click', h); } }), 0);
}

// ---------- UI helpers ----------
/* A touch screen (phone, iPad): icon buttons are 40 px there (app.css @media pointer:coarse), so the fixed Actions columns of
   the Leads and Customers tables are sized for them — at the mouse size the last icons (⋯ More) were cut off on an iPad.
   html.touch is set as well, so a style can be tried on a desktop by adding the class (window.FORCE_TOUCH = true). */
const TOUCH = () => !!window.FORCE_TOUCH || matchMedia('(pointer: coarse)').matches;
const IBW = () => TOUCH() ? 42 : 28; /* width one row icon takes */
document.documentElement.classList.toggle('touch', TOUCH());
/* Details that a mouse shows on hover (title) are shown on a tap where there is no hover: the AF/RF pill, the time left on
   someone else's claim, "N for later", days left on a saved paper. */
document.addEventListener('click', e => {
  if (matchMedia('(hover: hover)').matches && !window.FORCE_TOUCH) return;
  const el = e.target.closest && e.target.closest('.fxp[title], .clmt[title], .plater[title], .ksd-t small[title], .qla-ba[title], .clmg[title]');
  if (el && el.title && typeof toast === 'function') { e.stopPropagation(); e.preventDefault(); toast(el.title); } /* the tap is for the details, not for opening the row */
}, true);
/* The CRM's own question windows, in place of the browser's await ask() / await askText():
   ask(text) → true / false, askText(text, start) → the typed text, or null on Cancel. The first paragraph of the text is the
   question, the rest the details. A delete / remove / disconnect question gets a red button named after it ("Delete").
   Enter = OK, Esc or a click outside = Cancel. Page-leaving guards still use the browser's await ask(): they must answer at once. */
function askBox(text, input, ok, safe) { /* ok: the OK button's words (default OK, or the danger verb); safe: Cancel has the focus and Enter presses the focused button */
  return new Promise(res => {
    const parts = String(text || '').split(/\n\s*\n/), head = parts.shift(), verb = (head.match(/^\s*(Delete|Remove|Empty|Disconnect|Discard|Cancel|Unclaim|Stop|Revert|Reset)\b/i) || [])[1];
    const danger = !!verb && !input, okTxt = ok || (input ? 'OK' : danger ? verb.charAt(0).toUpperCase() + verb.slice(1).toLowerCase() : 'OK');
    const m = modal(`<div class="askw"><h3>${esc(head)}</h3>${parts.length ? `<p class="mut">${esc(parts.join('\n\n'))}</p>` : ''}${input ? `<input id="askv" ${SPELL} value="${esc(input.v ?? '')}">` : ''}
      <div class="bar askb"><span class="sp"></span><button class="btn sec" id="askn" type="button">${danger && /^cancel$/i.test(verb) ? 'Keep' : 'Cancel'}</button><button class="btn${danger ? ' bad' : ''}" id="asky" type="button">${esc(okTxt)}</button></div></div>`);
    m.classList.add('askm'); let done = false;
    const end = v => { if (done) return; done = true; ob.disconnect(); m.remove(); res(v); };
    const ob = new MutationObserver(() => { if (!document.body.contains(m)) end(input ? null : false); }); ob.observe(document.body, { childList: true }); /* a click outside closes it = Cancel */
    const val = () => input ? $('#askv', m).value : true;
    $('#asky', m).onclick = () => end(val()); $('#askn', m).onclick = () => end(input ? null : false);
    m.addEventListener('keydown', e => { if (e.key === 'Escape') { e.stopPropagation(); end(input ? null : false); } if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); e.stopPropagation(); end(safe && document.activeElement !== $('#asky', m) ? false : val()); } });
    setTimeout(() => { const f = input ? $('#askv', m) : $(safe ? '#askn' : '#asky', m); if (f) { f.focus(); if (input) f.select(); } });
  });
}
const ask = text => askBox(text);
const askText = (text, v = '') => askBox(text, { v });
/* Owner (2026-11-22): every popup has a close button (.mdx, top right). It does what a click outside does — closes the window
   (a question = Cancel, see askBox). Popups that draw their own close button (.lvx …) hide this one (app2.css). */
function modal(html, wide) {
  const m = document.createElement('div'); m.className = 'modal'; m.innerHTML = `<div ${wide ? 'style="max-width:900px"' : ''}><button type="button" class="mdx" title="Close" aria-label="Close"><i class="i i-x"></i></button>${html}</div>`;
  m.querySelector('.mdx').onclick = () => m.remove();
  m.addEventListener('mousedown', e => { if (e.target === m) m._md = true; }); m.addEventListener('mouseup', e => { if (e.target === m && m._md) m.remove(); m._md = false; });
  document.body.appendChild(m); return m;
}
/* Free-text fields (remarks, notes): browser spell check (red underline, right-click for corrections)
   plus the phone keyboard's word suggestions, autocorrect and a capital letter at the start. */
const SPELL = 'spellcheck="true" autocorrect="on" autocapitalize="sentences"';
const spellOn = el => { el.spellcheck = true; el.setAttribute('autocorrect', 'on'); el.setAttribute('autocapitalize', 'sentences'); return el; };
function fld(f, v = {}) {
  const val = v[f.k] ?? f.d ?? '';
  const cls = f.full ? 'full' : '', sp = f.spell ? ' ' + SPELL : '';
  let inp;
  if (f.opts) inp = `<select data-k="${f.k}">${f.opts.map(o => { const [ov, ol] = Array.isArray(o) ? o : [o, o]; return `<option value="${esc(ov)}" ${String(val) === String(ov) ? 'selected' : ''}>${esc(ol)}</option>`; }).join('')}</select>`;
  else if (f.t === 'textarea') inp = `<textarea data-k="${f.k}" rows="${f.rows || 3}"${sp}>${esc(val)}</textarea>`;
  else inp = `<input data-k="${f.k}" type="${f.t || 'text'}" ${f.t === 'number' ? 'step="any"' : ''}${sp}${f.ph ? ` placeholder="${esc(f.ph)}"` : ''}${f.im ? ` inputmode="${f.im}"` : ''} value="${esc(val)}">`;
  return `<div class="${cls}"><label>${f.l}</label>${inp}</div>`;
}
/* "More details" (owner 2026-12-23, simpler forms): fields hardly anyone fills wait under a fold at the end of their group, but only while
   they are EMPTY and no paper is missing them; a filled one is always in view. They stay in the page, so Save collects them as before.
   moreSplit(fields, hide(f), draw(f), label(f), class of the grid) → the grid and, for at least min folded fields, the fold. */
const RARE = new Set(['landmark', 'gst_no', 'pan_no', 'aadhaar_no', 'premises', 'loan_branch', 'loan_bank_email', 'loan_mgr_name', 'loan_mgr_phone', 'inspected_on', 'commissioned_on',
  'rooftop_age', 'rooftop_penetration', 'slab_thickness', 'slab_slope', 'warranty_till', 'ir_total', 'ir_earth', 'ir_between', 'earth_resistance', 'earth_max']);
const RARE_LEAD = new Set(['email', 'budget', 'rooftop_age', 'slab_thickness', 'slab_slope']);
function moreSplit(fs, hide, draw, label, cls, min = 2) {
  const no = fs.filter(hide); if (no.length < min) return `<div class="${cls}">${fs.map(draw).join('')}</div>`;
  const yes = fs.filter(f => !no.includes(f));
  return `${yes.length ? `<div class="${cls}">${yes.map(draw).join('')}</div>` : ''}<details class="morebox"><summary><i class="i i-chev"></i><b>More details</b><small>${no.map(f => esc(label(f))).join(' · ')}</small></summary><div class="${cls}">${no.map(draw).join('')}</div></details>`;
}
const collect = r => { const o = {}; $$('[data-k]', r).forEach(e => o[e.dataset.k] = e.value); return o; };
const opt = (arr, blank) => (blank ? [['', blank]] : []).concat(arr);
function table(cols, rows, onRow) {
  const id = 't' + Math.random().toString(36).slice(2);
  setTimeout(() => $$(`#${id} tr.row`).forEach(r => r.onclick = e => { if (!e.target.closest('a,button,select,input')) onRow(r.dataset.id); }));
  const cl = c => c[2] ? ` class="${c[2]}"` : ''; /* optional 3rd item: a cell class, e.g. 'num' for right-aligned numbers */
  return `<div class="card tw" id="${id}"><table><thead><tr>${cols.map(c => `<th${cl(c)}>${c[0]}</th>`).join('')}</tr></thead><tbody>${rows.map(r => `<tr class="row" data-id="${r.id}">${cols.map(c => `<td${cl(c)}>${c[1](r)}</td>`).join('')}</tr>`).join('') || `<tr><td colspan="${cols.length}" class="mut">Nothing here yet</td></tr>`}</tbody></table></div>`;
}
function tabsBar(key, names, def) {
  const cur = TAB[key] || def;
  return `<div class="tabs">${names.map(([k, l]) => `<button data-tab="${k}" class="${cur === k ? 'on' : ''}">${l}</button>`).join('')}</div>`;
}
function bindTabs(key, redraw) { $$('[data-tab]').forEach(b => b.onclick = () => { TAB[key] = b.dataset.tab; redraw(); }); }
function csvParse(t) { const rows = []; let r = [], f = '', q = false; for (let i = 0; i < t.length; i++) { const c = t[i]; if (q) { if (c == '"') { if (t[i + 1] == '"') { f += '"'; i++; } else q = false; } else f += c; } else if (c == '"') q = true; else if (c == ',') r.push(f), f = ''; else if (c == '\n') { r.push(f.replace(/\r$/, '')); rows.push(r); r = []; f = ''; } else f += c; } if (f || r.length) { r.push(f); rows.push(r); } return rows; }
function csvObjs(t) { const rows = csvParse(t.replace(/^﻿/, '')); const h = rows.shift().map(x => x.trim().toLowerCase()); return rows.filter(r => r.some(x => x)).map(r => Object.fromEntries(h.map((k, i) => [k, r[i]]))); }
function csvDownload(name, cols, data) {
  try { api('sec', 'log_export', { name, rows: (data || []).length }).catch(() => { }); } catch (e) { }
  const csv = [cols.join(',')].concat(data.map(c => cols.map(k => '"' + String(c[k] ?? '').replace(/"/g, '""') + '"').join(','))).join('\r\n');
  const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv' })); a.download = name; a.click();
}
function pickFile(accept = '') { return new Promise(res => { const i = document.createElement('input'); i.type = 'file'; i.accept = accept; i.onchange = () => res(i.files[0]); i.click(); }); }
async function upload(extra) { const f = await pickFile('.pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx,.txt'); if (!f) return false; const fd = new FormData(); fd.append('file', f); Object.entries(extra).forEach(([k, v]) => fd.append(k, v ?? '')); await api('files', 'upload', fd); return true; }
/* The numbers the CRM works by. The owner changes them in Settings › Rules (S.rules; api/lib.php rule()); these are the usual values. */
const RULE_DEF = { doc_days: 365, gen_days: 120, trash_hours: 72, lead_lost_hours: 24, lead_remind_min: 15, disc_remind_min: 60, disc_end_hours: 48, feas_valid_days: 30, feas_alert_days: 3, claim_hours: 36, idle_min: 30, slow_days: 10, quote_days: 2, pay_days: 7, loan_days: 7 };
const RULE = k => { const v = ((S && S.rules) || {})[k]; return v == null || v === '' || isNaN(+v) ? RULE_DEF[k] : +v; };
/* DOC_DAYS = days an uploaded document is kept, GEN_DAYS = days a paper made in the CRM is kept: read from the rules each time they are used */
Object.defineProperty(window, 'DOC_DAYS', { get: () => RULE('doc_days') }); Object.defineProperty(window, 'GEN_DAYS', { get: () => RULE('gen_days') });
/* days a document is kept: its own files.life (0 = until someone deletes it: tax bills, warranty cards), else the usual DOC_DAYS */
const docDays = f => f.kind === 'warranty' ? 0 : f.life == null ? DOC_DAYS : +f.life;
/* f.run: a project of the customer is still running, so nothing is deleted by age; f.kept_from: the days count from here (the completion, api/trash.php) */
const docRun = f => !!+f.run && docDays(f) > 0;
const docLeft = f => { const k = docDays(f); return k && !+f.run ? Math.ceil((new Date(String(f.kept_from || f.created).replace(' ', 'T') + 'Z').getTime() + k * 864e5 - Date.now()) / 864e5) : 1e9; }; /* 1e9 = kept until deleted */
const fileLink = f => { const d = docLeft(f); return `<a href="api.php?m=files&a=get&id=${f.id}&v=1" target="_blank" rel="noopener">${esc(f.name)}</a> <small class="mut">${dt(f.created)} · ${Math.round(f.size / 1024)} KB</small> <small class="${d <= 30 ? 'dexp' : 'mut'}" title="${docRun(f) ? 'Not deleted while the project is running. The days start when it is completed.' : 'Kept for a set time, then moved to the Recycle bin; tax bills and warranty cards stay'}">· ${docRun(f) ? 'kept while the project runs' : d === 1e9 ? 'kept forever' : d > 0 ? d + ' day' + (d === 1 ? '' : 's') + ' left' : 'expiring'}</small>`; };
function noteBox(entity, id, notes, redo) {
  return `<div class="card"><h3>Notes & activity</h3>${canW(entity) ? `<div class="bar"><input id="nt" placeholder="Add a note or call log…" style="max-width:none;flex:1"><button class="btn" id="an">Add</button></div>` : ''}
  ${(notes || []).map(n => `<div class="act">${esc(n.text)}<br><small>${esc(n.user)} · ${n.created}</small></div>`).join('') || '<p class="mut">No notes yet</p>'}</div>`;
}
function bindNote(entity, id, redo) { const b = $('#an'); if (b) b.onclick = async () => { const t = $('#nt').value; if (!t.trim()) return; await api('notes', 'add', { entity, entity_id: id, text: t }); redo(); }; }

// WhatsApp click-to-chat with template picker; logs the message.
function waOpen(ctx) {
  if (BA()) return toast('WhatsApp is not available for Business Associates', 1);
  const T = (ctx.text ? [{ name: ctx.textName || 'Quotation details', text: ctx.text }] : []).concat(S.wa_templates || []); /* ctx.text: a ready message (e.g. a quotation's details), offered first */
  const fill = (txt, c) => txt.replace(/\{name\}/g, c.name || '').replace(/\{company\}/g, S.company.name).replace(/\{amount\}/g, c.amount ?? '').replace(/\{quote_no\}/g, c.quote_no ?? '').replace(/\{date\}/g, c.date ?? '');
  const m = modal(`<h3 class="u-mt0">WhatsApp → ${esc(ctx.name)} <span class="mut">(${esc(ctx.phone || 'no phone')})</span></h3>
   <label>Template</label><select id="wt">${T.map((t, i) => `<option value="${i}">${esc(t.name)}</option>`).join('')}</select>
   <label>Message (editable)</label><textarea id="wm" rows="6"></textarea>
   <div class="bar u-mt12"><button class="btn ok" id="wgo">Open in WhatsApp Web</button>${WA.on && canW('whatsapp') ? '<button class="btn" id="winb"><i class="i i-chat"></i> Send in CRM inbox</button>' : ''}<button class="btn sec" id="wx">Close</button></div>`);
  const set = () => $('#wm', m).value = fill(T[$('#wt', m).value]?.text || '', ctx);
  $('#wt', m).onchange = set; set();
  $('#wx', m).onclick = () => m.remove();
  if ($('#winb', m)) $('#winb', m).onclick = async () => { if (!waNum(ctx.phone)) return sayBad('This contact has no phone number');
    const r = await api('wa', 'start', { phone: ctx.phone, name: ctx.name, lead_id: ctx.lead_id || 0, customer_id: ctx.customer_id || 0 });
    try { sessionStorage.waDraft = $('#wm', m).value; } catch (e) { } m.remove(); WA.tab = 'inbox'; WA.chat = r.id; location.hash = '#/whatsapp'; route(); };
  $('#wgo', m).onclick = async () => {
    if (!waNum(ctx.phone)) return sayBad('This contact has no phone number');
    const text = $('#wm', m).value;
    waLaunch(ctx.phone, text);
    if (canW('whatsapp')) await api('whatsapp', 'log', { customer_id: ctx.customer_id, lead_id: ctx.lead_id, phone: ctx.phone, text });
    m.remove(); route();
  };
}

// ---------- Dashboard ----------
/* Recent activity in plain words: "added a lead", "moved a project", … (audit_log action + entity) */
const RECENT_WORDS = { create: 'added', update: 'updated', delete: 'deleted', convert: 'converted a lead to a customer', claim: 'claimed a lead', unclaim: 'released a lead', assign: 'assigned a lead', reassign: 'reassigned a customer',
  stage: 'moved a project', checklist: 'updated a checklist', receipt: 'added a receipt', payment_receipt: 'issued a payment receipt', quote_save: 'saved a quotation', quote_status: 'changed a quotation status',
  survey_add: 'added a site survey', survey_status: 'updated a site survey', survey_date: 'changed a site survey date', survey_assign: 'assigned a site survey', survey_upload: 'uploaded survey photos', upload: 'uploaded a file', callback: 'set a call back', remark: 'added a remark', remark_del: 'deleted a remark',
  reschedule: 'rescheduled', add: 'added', status: 'changed the status', remove: 'removed', fees_add: 'added to a fee list', plant: 'updated plant details', import: 'imported', revert: 'reverted a customer to a lead', amc: 'updated AMC', service: 'logged a service',
  svc_create: 'logged a service ticket', svc_update: 'updated a service ticket', svc_status: 'moved a service ticket', svc_delete: 'deleted a service ticket', svc_settings: 'changed the Service desk settings', svc_wa_retry: 'sent a WhatsApp message again', svc_wa_test: 'sent a test WhatsApp message' };
const RECENT_THING = { leads: 'a lead', customers: 'a customer', projects: 'a project', payments: 'a payment', quotes: 'a quotation', subsidy: 'subsidy', surveys: 'a site survey', files: 'a file', fees: 'a fee', events: 'an event', receipts: 'a receipt', tickets: 'a service ticket', wa_queue: 'a WhatsApp message' };
function recentTxt(r) {
  const w = RECENT_WORDS[r.action], t = RECENT_THING[r.entity] || r.entity.replace(/_/g, ' ');
  if (!w) return r.action.replace(/_/g, ' ') + ' · ' + t;
  return ['added', 'updated', 'deleted', 'removed', 'imported', 'rescheduled', 'changed the status'].includes(w) ? (w === 'changed the status' ? w + ' of ' + t : w + ' ' + t) : w;
}
const recentWhen = c => { const d = new Date(String(c || '').replace(' ', 'T') + 'Z'); if (isNaN(d)) return esc(c || ''); /* audit times are UTC */
  return (d.toDateString() === new Date().toDateString() ? 'Today' : dfmt(DF.dm, d)) + ' · ' + d.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' }); };
/* Dashboard › Project pipeline (owner's rule 2026-11-20, in place of "KSEB documents pending"): every running project with its stage
   and days in that stage, scrolling on its own like a live board (pauses under the mouse, stops for people who turn motion off).
   The counts on top are the three step groups; a name opens the project. */
function dashPipeHtml(ps) {
  const g = n => ps.filter(p => +p.step === n).length, cls = { 1: 'y', 2: 'c', 3: 'g' };
  const days = p => { const t = Date.parse(String(p.since || '').replace(' ', 'T') + 'Z'); return isNaN(t) ? '' : Math.max(0, Math.floor((Date.now() - t) / 864e5)) + 'd'; };
  const row = p => `<div class="dpl-r"><div class="dpl-n"><a href="#/projects/${+p.id}"><b>${esc(p.customer || '—')}</b></a>${+p.kw ? `<small>${esc(String(+p.kw))} kW</small>` : ''}</div><div class="dpl-m">${pill(p.stage, cls[+p.step] || '')}<small class="dpl-d" title="Days in this stage">${days(p)} in stage</small></div></div>`;
  return `<div class="${DFW('pipe')} card dpl"><div class="ch"><h3>Project pipeline</h3><span class="dpl-live" title="Running projects, newest move first"><i></i>Live</span><span class="pill">${ps.length}</span></div>
    <div class="dpl-s"><a href="#/projects" class="y"><b>${g(1)}</b><span>Registration</span></a><a href="#/projects" class="c"><b>${g(2)}</b><span>Execution</span></a><a href="#/projects" class="g"><b>${g(3)}</b><span>Closure</span></a></div>
    ${ps.length ? `<div class="dpl-w" id="dplw"><div class="dpl-t" id="dplt">${ps.map(row).join('')}</div></div>` : '<p class="mut">No running projects.</p>'}</div>`;
}
/* the scroll: when the names do not fit, the list is shown twice in a row and slides up one copy's height, then starts over unnoticed */
function dashPipeRun() {
  const w = $('#dplw'), t = $('#dplt'); if (!w || !t) return;
  if (matchMedia('(prefers-reduced-motion: reduce)').matches || t.scrollHeight <= w.clientHeight + 4) { w.classList.add('dpl-static'); return; }
  const h = t.scrollHeight; t.innerHTML += t.innerHTML; /* the second copy carries on where the first ends */
  t.style.setProperty('--dpl-h', h + 'px'); t.style.animationDuration = Math.max(12, Math.round(t.children.length / 2 * 2.6)) + 's'; t.classList.add('dpl-run');
}
/* dashboard list cards (Payments due, Project pipeline, Subsidy in progress, Feasibility, My incentive): one row of equal cards, four at most;
   five go three over two. DLC = the cards this user gets, set by pgDashboard before the page is drawn. */
let DLC = ['pipe', 'subsidy'];
const DFW = k => { const n = DLC.length, i = DLC.indexOf(k), rows = { 5: [3, 2], 6: [3, 3], 7: [4, 3], 8: [4, 4] }[n] || [n]; /* cards per row */
  let r = 0, seen = 0; while (r < rows.length - 1 && i >= seen + rows[r]) seen += rows[r++]; return 's' + Math.max(3, 12 / rows[r]); };
/* Dashboard › Feasibility (owner's rule 2026-11-20): the KSEB feasibility fee list at a glance — how many are pending, demanded,
   valid, expiring and expired, and every paid one with the days left before it runs out (soonest first). A customer whose
   registration fee is paid is left out: their feasibility has done its job. Clicking opens Finance › Feasibility fee. */
async function dashFeas(box) {
  let d, left = {};
  try { [d, left] = await Promise.all([api('fees', 'list', undefined, '&kind=feasibility'), canR('customers') || canR('projects') ? api('fees', 'feas_left').catch(() => ({})) : {}]); }
  catch (e) { box.innerHTML = '<div class="ch"><h3>Feasibility</h3></div><p class="mut">Could not load the feasibility list.</p>'; return; }
  if (!box.isConnected) return;
  const alert = +d.alert_days || 3, rows = (d.rows || []).filter(r => !(left[r.customer_id] && left[r.customer_id].rf));
  const paid = rows.filter(r => +r.paid && r.days_left !== undefined).sort((a, b) => a.days_left - b.days_left);
  const n = { pending: rows.filter(r => !+r.paid && !+r.demanded).length, demanded: rows.filter(r => !+r.paid && +r.demanded).length,
    valid: paid.filter(r => r.days_left > alert).length, expiring: paid.filter(r => r.days_left >= 0 && r.days_left <= alert).length, expired: paid.filter(r => r.days_left < 0).length };
  const tag = r => r.days_left < 0 ? ['r', `Expired ${-r.days_left}d ago`] : r.days_left <= alert ? ['r', r.days_left === 0 ? 'Expires today' : `${r.days_left}d left`] : r.days_left <= 7 ? ['y', `${r.days_left}d left`] : ['g', `${r.days_left}d left`];
  const chip = (k, l, c) => `<a href="#/fees/feasibility" class="dfs-c${n[k] && c ? ' ' + c : ''}" data-ff="${k === 'valid' ? 'paid' : k === 'expired' ? 'all' : k}"><b>${n[k]}</b><span>${l}</span></a>`;
  box.innerHTML = `<div class="ch"><h3>Feasibility</h3><span class="pill ${n.expiring + n.expired ? 'r' : ''}">${paid.length}</span></div>
    <div class="dfs-s">${chip('pending', 'Pending', 'y')}${chip('demanded', 'Demanded', 'b')}${chip('valid', 'Valid', 'g')}${chip('expiring', 'Expiring', 'r')}${chip('expired', 'Expired', 'r')}</div>
    ${paid.length ? `<div class="scroll">${paid.slice(0, 12).map(r => { const [c, t] = tag(r);
      return `<div class="act dfs-r"><a href="#/customers/${+r.customer_id}"><b>${esc(r.name)}</b></a> ${pill(t, c)}<br><small>${r.days_left < 0 ? 'Expired' : 'Valid till'} ${dmy(r.expires)} · paid ${dmy(r.paid_on)}</small></div>`; }).join('')}</div>`
      : `<p class="mut">${rows.length ? 'No paid feasibility running.' : 'No customers on the feasibility list.'}</p>`}`;
  $$('[data-ff]', box).forEach(a => a.onclick = () => { if (typeof FEEQ !== 'undefined') { FEEQ.f.feasibility = a.dataset.ff; FEEQ.q = ''; } });
}
/* the admin's name, in place of "Admin" (the admin's dashboard, app78.js) */
async function dashMyName() {
  const n = await askText('What is your name?\n\nThe dashboard greets you with it, and it shows on the leads, notes and changes you make (in place of "Admin"). You can change it later on the Users page.');
  if (n === null || !n.trim()) return;
  try { const r = await api('user', 'myname', { name: n }); ME.name = r.name; toast('Hello, ' + r.name.split(' ')[0] + '!'); route();
    /* the account chip (top right) and its menu show the new name and initials at once */
    const an = $('#acct .acn'); if (an && an.firstChild) an.firstChild.textContent = r.name; const ab = $('#acm .acmh b'); if (ab) ab.textContent = r.name; $$('#pwb .acav').forEach(e => e.innerHTML = avImg(ME.id, ME.avatar, ME.name)); } catch (e) { }
}
async function pgDashboard() {
  if (ME.role === 'admin') { await need('dash'); return pgBoss(); } /* the admin has a dashboard of their own (owner 2026-12-24, app78.js) */
  const d = await api('dashboard', 'get');
  DLC = [d.finance && 'dues', 'pipe', 'subsidy', canR('fees') && 'feas', typeof dashIncShow === 'function' && dashIncShow(ME) && 'inc', d.mail_acc > 0 && canR('email') && 'mail'].filter(Boolean);
  const first = (ME.name || '').split(' ')[0];
  const hr = new Date().getHours(), gm = hr < 12 ? 'Morning' : hr < 17 ? 'Afternoon' : 'Evening';
  const vs = n => `${n >= 0 ? '+' : '-'}${Math.abs(n)}% vs last month`;
  const card = (ic, label, val, tdy, v, col, go) => `<a class="s3 card sc" href="${go}"><div class="sch"><span class="ic ft t-${String(go).replace('#/', '').split('/')[0]}">${ic}</span>${label}</div><b>${val}</b><small>${tdy} today</small><div class="line"></div><small class="mut">${v}</small></a>`;
  /* create actions beside the greeting (the old Quick Actions card repeated the side menu); each only for people allowed to use it */
  const QA = [['new', 'Lead', canW('leads')], ['quote', 'Quote', canW('quotes')], ['cust', 'Customer', canW('customers')], ['proj', 'Project', canW('projects')]].filter(q => q[2]);
  // lead trend (30 days)
  const days = [...Array(30)].map((_, i) => { const x = new Date(); x.setDate(x.getDate() - 29 + i); return x.toISOString().slice(0, 10); });
  const tm = Object.fromEntries(d.trend.map(t => [t.d, t])), max = Math.max(3, ...days.map(k => tm[k]?.n || 0));
  const px = i => 20 + i * (560 / 29), py = v => 120 - v / max * 100;
  const line = f => days.map((k, i) => `${px(i).toFixed(1)},${py(tm[k]?.[f] || 0).toFixed(1)}`).join(' ');
  const trend = `<svg viewBox="0 0 600 150" style="width:100%;height:auto"><defs><linearGradient id="gA" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#0071e3" stop-opacity=".25"/><stop offset="1" stop-color="#0071e3" stop-opacity="0"/></linearGradient></defs>
   ${[0, 1, 2, 3].map(i => `<line x1="20" x2="580" y1="${20 + i * 33.3}" y2="${20 + i * 33.3}" stroke="#ececf0"/>`).join('')}
   <polygon points="${px(0)},120 ${line('n')} ${px(29)},120" fill="url(#gA)"/><polyline points="${line('n')}" fill="none" stroke="#0071e3" stroke-width="2.5" stroke-linejoin="round"/><polyline points="${line('won')}" fill="none" stroke="#30a14e" stroke-width="2" stroke-dasharray="4 3"/>
   ${[0, 7, 14, 21, 29].map(i => `<text x="${px(i)}" y="142" font-size="11" fill="#8e8e93" text-anchor="middle">${dmy(days[i]).slice(0, 6)}</text>`).join('')}</svg>`;
  // source bars
  const smax = Math.max(1, ...d.sources.map(s => s.n)), cols = ['#0071e3', '#30a14e', '#ff9f0a', '#af52de', '#ff375f', '#64d2ff', '#8e8e93'].map((c, i) => `var(--ch${i + 1},${c})`); /* a look may set --ch1..7 (navy.css) */
  const src = d.sources.length ? d.sources.map((s, i) => `<div style="display:flex;align-items:center;gap:10px;margin:9px 0"><span style="width:110px;font-size:13px">${esc(s.s)}</span><div class="prog u-fx1"><i style="width:${s.n / smax * 100}%;background:${cols[i % cols.length]}"></i></div><b>${s.n}</b></div>`).join('') : '<div style="text-align:center;padding:30px 0"><b style="font-size:30px">0</b><br><small class="mut">LEADS</small></div>';
  // conversion
  const conv = d.leads_all ? Math.round(d.converted / d.leads_all * 1000) / 10 : 0;
  // target gauges: leads this month (Settings → monthly lead target) and customers this year (yearly customer target); green once reached
  const gaugeOf = (n, target, what, color) => {
    const f = Math.min(1, n / (target || 1)), done = n >= target;
    return `<div class="tgg"><svg viewBox="0 0 220 130" style="width:210px;max-width:100%"><path d="M10 115 A100 100 0 0 1 210 115" pathLength="100" fill="none" stroke="#ececf0" stroke-width="24"/><path d="M10 115 A100 100 0 0 1 210 115" pathLength="100" fill="none" stroke="${done ? '#34c759' : color}" stroke-width="24" stroke-dasharray="${f * 100} 100" stroke-linecap="butt"/>
     <text x="110" y="98" text-anchor="middle" font-size="26" font-weight="700" fill="#1d1d1f">${n.toLocaleString('en-IN')}</text><text x="110" y="117" text-anchor="middle" font-size="11" fill="#6e6e73">${what}</text></svg>
     <div class="mut u-fs12p5">${done ? '<b class="u-cok">Target reached</b>' : `Remaining <b style="color:var(--tx)">${(target - n).toLocaleString('en-IN')}</b>`} · Target <b style="color:var(--tx)">${target.toLocaleString('en-IN')}</b> · ${Math.round(f * 100)}%</div></div>`;
  };
  const mName = new Date().toLocaleDateString('en-GB', { month: 'long' });
  const gauge = gaugeOf(+d.leads_month || 0, +d.lead_target || 1000, 'leads in ' + mName, '#0071e3') + gaugeOf(+d.cust_year || 0, +d.customer_target || 2000, 'customers in ' + new Date().getFullYear(), '#5e5ce6');
  const lst = (arr, fn, empty) => arr.length ? `<div class="scroll">${arr.map(fn).join('')}</div>` : `<p class="mut">${empty}</p>`;
  const head = (t, extra = '') => `<div class="ch"><h3>${t}</h3>${extra}</div>`;
  $('#main').innerHTML =`<div class="dhead"><div><h2>Hello, ${esc(first)}!</h2><div class="mut">${BA() ? 'Here’s how your leads and customers are doing today.' : 'Here’s how Jasper Solar is doing today.'}</div></div><div class="dhr">${QA.length ? `<div class="dqa">${QA.map(q => `<button class="btn sec sm" data-qa="${q[0]}"><i class="i i-plus"></i> ${q[1]}</button>`).join('')}</div>` : ''}<div class="dteam" id="dteam" role="button" tabindex="0" title="Who is online"></div><div class="mut dtime">${new Date().toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}</div></div></div>
  <div class="dg">
   <div class="s8" id="newleads"></div>
   <div class="s4 card" id="cal"></div>

   ${card('<i class="i i-target"></i>', 'Active Leads', d.leads_total, d.leads_today, vs(d.leads_vs), '', '#/leads')}${card('<i class="i i-users"></i>', 'Customers', d.cust_total, d.cust_today, vs(d.cust_vs), '', '#/customers')}${card('<i class="i i-project"></i>', 'Active Projects', d.proj_active, d.proj_today, vs(d.proj_vs), '', '#/projects')}${card('<i class="i i-alert"></i>', 'Overdue Follow-ups', d.overdue, d.due_today, d.due_today + ' due today', '', '#/leads')}

   <div class="${d.finance ? DFW('dues') : ''} card ${d.finance ? '' : 'hide'}">${head('Payments due', `<span class="pill ${d.dues.length ? 'r' : ''}">${d.dues.length}</span>`)}<small class="mut dsh-sub">Projects past the early stages with a balance (as in Accounts › Pending)</small>${lst(d.dues.slice(0, 10), p => `<div class="act"><a href="#/projects/${p.id}"><b>${esc(p.customer || p.title)}</b></a> <b class="over">${inr(p.due)}</b><br><small>${esc(p.title)}</small></div>`, 'All clear')}</div>
   ${dashPipeHtml(d.pipe_live || [])}
   <div class="${DFW('subsidy')} card">${head('Subsidy in progress', `<span class="pill">${d.subsidy_open.length}</span>`)}${lst(d.subsidy_open, p => `<div class="act"><a href="#/subsidy/${p.id}"><b>${esc(p.title)}</b></a> ${pill(p.subsidy_status, stageCls(p.subsidy_status))} ${p.subsidy_amount ? inr(p.subsidy_amount) : ''}</div>`, 'None')}</div>
   ${canR('fees') ? `<div class="${DFW('feas')} card" id="dfeas"><p class="mut">Loading…</p></div>` : ''}
   ${DLC.includes('inc') ? `<div class="${DFW('inc')} card dinc" id="dinc"><p class="mut">Loading…</p></div>` : ''}
   ${DLC.includes('mail') ? `<div class="${DFW('mail')} card dmail" id="dmail"><p class="mut">Loading…</p></div>` : ''}

   ${d.finance ? [['Pipeline value', inr(d.pipeline)], ['Billed', inr(d.billed)], ['Received', inr(d.paid)], ['Outstanding · all projects', inr(d.outstanding)], ['Ad spend (month)', inr(d.spend_month)], ['Cost per lead', inr(d.cpl)]].map(([l, v]) => `<div class="s2 card stat"><b>${v}</b><span>${l}</span></div>`).join('') : ''}

   <div class="${BA() ? 's8' : 's6'} card dtop">${head('Lead Trend · 30 days', '<small class="mut"><span style="color:var(--ch1,#0071e3)">●</span> Leads &nbsp;<span style="color:var(--ch2,#30a14e)">●</span> Won</small>')}${trend}</div>
   <div class="${BA() ? 's4' : 's3'} card dtop">${head('Lead by Source')}${src}</div>
   <div class="s3 card dtop ${BA() ? 'hide' : ''}" style="text-align:center">${head('Targets')}<div class="tggs">${gauge}</div></div>

   <div class="s6 card dtop">${head('Lead → Customer Conversion', `<b style="font-size:24px;color:var(--ok)">${conv}%</b>`)}<div class="mut" style="font-size:12px;margin-bottom:10px">${d.converted} of ${d.leads_all} leads converted</div><div class="prog" style="height:10px"><i style="width:${Math.min(100, conv)}%"></i></div>
     <h3 class="u-mt20">Projects by stage</h3>${bars(d.stages.map(s => [s.stage, s.n]), S.project_stages)}</div>
   <div class="s6 card">${head(BA() ? 'Your Recent Activity' : 'Recent Activity')}${lst(d.recent, r => `<div class="act"><b>${esc(r.name || r.user)}</b> ${esc(recentTxt(r))} <span class="mut">${esc(r.detail || '')}</span><br><small>${recentWhen(r.created)}</small></div>`, 'No recent activity')}</div>

  </div>`;
  if ($('#dfeas')) dashFeas($('#dfeas'));
  if ($('#dinc')) dashInc($('#dinc'));
  if ($('#dmail')) dashMail($('#dmail'));
  dashPipeRun();
  $$('[data-qa]').forEach(b => b.onclick = () => { const q = b.dataset.qa; if (q === 'new') leadModal(0); else if (q === 'quote') { sessionStorage.removeItem('lead2quote'); location.hash = '#/quotes/new'; } else if (q === 'cust') customerModal(0); else if (q === 'proj') startModal({}); });
  /* Who's online: names come with the next presence check (it asks for them while #dteam is on the page) */
  dashTeam(); if (typeof presBeat === 'function') presBeat();
  const odc = $('.dg a.sc .i-alert'); if (odc && d.overdue) odc.closest('a').onclick = () => { LF.appt = 'overdue'; LF.active = 'active'; }; /* the link opens Leads, on the overdue ones */
  dashCal(d.appts); renderNewLeads();
}
/* dashboard calendar (owner 2026-12-23, in the place of the "Today" card): the month with a dot in the colour of each kind of entry, and the
   chosen day under it. The same entries and windows as the Calendar page (app5.js); without access to it, the lead appointments only. */
async function dashCal(appts) {
  const box = $('#cal'), full = canR('calendar'), cm = pdate(today()); cm.setDate(1); let sel = today(), items = [], turn = 0;
  const draw = () => {
    const y = cm.getFullYear(), mo = cm.getMonth(), dim = new Date(y, mo + 1, 0).getDate(), td = today();
    const on = c => items.filter(i => i.date <= c && i.endDate >= c), ev = on(sel);
    const lead = (cm.getDay() + 6) % 7, cells = Array.from({ length: Math.ceil((lead + dim) / 7) * 7 }, (_, i) => ymd(new Date(y, mo, i + 1 - lead)));
    const next = ev.length ? null : items.filter(i => i.date > sel && i.date >= td && i.status !== 'Done' && i.status !== 'Cancelled' && i.kind !== 'leave' && i.kind !== 'hol').sort((a, b) => a.date.localeCompare(b.date))[0];
    const day = (c, o) => pdate(c).toLocaleDateString('en-GB', o);
    box.innerHTML = `<div class="dcal-h"><h3>${full ? '<a href="#/calendar" title="Open the Calendar page">' : ''}${cm.toLocaleDateString('en-GB', { month: 'long' })} <span>${y}</span>${full ? '</a>' : ''}</h3>${sel === td ? '' : '<button class="dcal-t" id="ct">Today</button>'}<div class="dcal-n"><button id="cp" aria-label="Previous month"><i class="i i-chev"></i></button><button id="cn" aria-label="Next month"><i class="i i-chev"></i></button></div></div>
     <div class="cg">${['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map(x => `<i>${x}</i>`).join('')}${cells.map((c, x) => { if (c.slice(0, 7) !== ymd(cm).slice(0, 7)) return `<span class="dcal-o">${+c.slice(8)}</span>`; const n = on(c);
      return `<button class="cd${c === td ? ' tdy' : ''}${c === sel ? ' sel' : ''}${n.length ? ' has' : ''}${x % 7 === 6 ? ' sun' : ''}" data-d="${c}" aria-label="${day(c, { day: 'numeric', month: 'long' })}, ${n.length} scheduled"${c === sel ? ' aria-pressed="true"' : ''}>${+c.slice(8)}${n.length ? `<span class="dcal-ds">${[...new Set(n.map(i => i.cls))].slice(0, 3).map(k => `<em class="t-${k}"></em>`).join('')}</span>` : ''}</button>`; }).join('')}</div>
     <div class="cev"><div class="dcal-d"><b>${sel === td ? 'Today' : day(sel, { weekday: 'long' })}</b><small>${day(sel, { day: 'numeric', month: 'short' })}</small>${ev.length ? `<span class="pill b">${ev.length}</span>` : ''}${canW('calendar') && full ? '<button class="btn sec sm" id="cadd"><i class="i i-plus"></i> Add</button>' : ''}</div>
      <div class="dcal-l">${ev.map(i => `<div class="sitem dcal-i t-${i.cls}" role="button" tabindex="0" data-k="${i.kind}" data-id="${i.id}"><span class="dcal-w">${i.time ? hm(i.time) : 'All day'}</span><div><b class="${i.status === 'Done' ? 'done' : ''} ${i.status === 'Cancelled' ? 'cxl' : ''}">${esc(i.title)}</b><small>${esc(i.type)}</small></div></div>`).join('')
        || `<div class="dcal-e"><i class="i i-calendar"></i><div><b>Nothing scheduled</b>${next ? `<button id="cnx">Next: ${esc(next.title)} · ${day(next.date, { weekday: 'short', day: 'numeric', month: 'short' })}</button>` : ''}</div></div>`}</div></div>`;
    if ($('#ct', box)) $('#ct', box).onclick = () => { sel = today(); const t = pdate(sel); t.setDate(1); const same = ymd(t) === ymd(cm); cm.setTime(t.getTime()); same ? draw() : load(); };
    if ($('#cnx', box)) $('#cnx', box).onclick = () => { sel = next.date; draw(); };
    const go = n => { cm.setMonth(cm.getMonth() + n); const t = today(); sel = t.slice(0, 7) === ymd(cm).slice(0, 7) ? t : ymd(cm); load(); };
    $('#cp', box).onclick = () => go(-1); $('#cn', box).onclick = () => go(1);
    $$('.cd', box).forEach(b => b.onclick = () => { sel = b.dataset.d; draw(); });
    if ($('#cadd', box)) $('#cadd', box).onclick = async () => { await need('cal'); evModal({ start: sel }); };
    if (typeof bindItems === 'function' && full) bindItems(box); else $$('.sitem', box).forEach(e => e.onclick = () => leadModal(+e.dataset.id));
    $$('.sitem', box).forEach(e => e.onkeydown = k => { if (k.key === 'Enter' || k.key === ' ') { k.preventDefault(); e.click(); } });
  };
  const load = async () => {
    const my = ++turn; items = full ? [] : appts.map(a => ({ kind: 'appt', id: a.id, title: a.name, type: 'Lead appointment', cls: 'appt', date: a.d, endDate: a.d, time: '', status: a.status }));
    draw(); if (!full) return;
    try {
      const [r] = await Promise.all([api('calendar', 'list', undefined, `&from=${ymd(cm)}&to=${ymd(new Date(cm.getFullYear(), cm.getMonth() + 1, 0))}`), need('cal')]);
      if (my !== turn || !box.isConnected) return;
      const hide = CAL.hide; CAL.data = r; CAL.hide = new Set(); /* every kind here, whatever is switched off on the Calendar page */
      try { items = calItems().map(i => ({ ...i, cls: CT[i.type] || 'oth' })); } finally { CAL.hide = hide; }
      draw();
    } catch (e) { } /* api() has said what went wrong */
  };
  load();
}
function bars(data, order) {
  const m = Object.fromEntries(data), max = Math.max(1, ...data.map(d => d[1]));
  const keys = (order || []).filter(k => m[k] !== undefined).concat(data.map(d => d[0]).filter(k => !(order || []).includes(k)));
  return keys.map(k => `<div style="display:flex;align-items:center;gap:8px;margin:6px 0"><span style="width:100px;font-size:13px">${esc(k)}</span><div class="prog u-fx1"><i style="width:${m[k] / max * 100}%;background:var(--pri)"></i></div><b>${m[k]}</b></div>`).join('') || '<p class="mut">No data</p>';
}

// ---------- Leads ----------
/* a website enquiry (source Website): green row in the leads list and green lead window */
const isWebSrc = v => String(v || '').trim().toLowerCase() === 'website';
const LCOLS = [['date', 'Added'], ['name', 'Name'], ['phone', 'Phone'], ['status', 'Status'], ['city', 'Location'], ['owner', 'Claimed by'], ['remark', 'Remark'], ['appt', 'Appt'], ['cb', 'Call back']];
const LW = { date: 92, phone: 128, status: 96, owner: 174, appt: 128, cb: 136 }; // fixed px; name/location/remark share the rest
let LF = { q: '', status: '', active: 'active', city: '', appt: '', own: '', sort: 'created', dir: -1, edit: false };
let LHIDE = []; try { LHIDE = JSON.parse(localStorage.lcols || '[]'); } catch (e) { }
// speed: build each date formatter once (toLocaleDateString with options builds a new one on every call — seconds on a 4,000-row table)
const DF = { dmy: new Intl.DateTimeFormat('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }), dm: new Intl.DateTimeFormat('en-GB', { day: '2-digit', month: 'short' }), dmyy: new Intl.DateTimeFormat('en-GB', { day: '2-digit', month: 'short', year: '2-digit' }) };
const dfmt = (f, d) => isNaN(d) ? 'Invalid Date' : f.format(d); // same text as before for bad dates (format() would throw)
const dmy = s => s ? dfmt(DF.dmy, new Date(s.slice(0, 10) + 'T00:00:00')) : '';
const isActiveLead = l => !['Won', 'Lost'].includes(l.status);
/* Show: Active leads (the default: neither Won nor Lost) / Lost leads / Won leads / All leads, with how many of each (owner 2026-12-09) */
const LSHOW = [['active', 'Active leads', isActiveLead], ['quoted', 'Quoted, no next call', l => isActiveLead(l) && (l.status === 'Quoted' || !!l.q_ids) && !l.callback_at && (l.appt || '') < today()], ['lost', 'Lost leads', l => l.status === 'Lost'], ['won', 'Won leads', l => l.status === 'Won'], ['all', 'All leads', () => true]];
/* why a lead is lost: a reason of the list (Settings › Leads), own words beside it; "Other" needs the words. null = cancelled (api/sales_report.php) */
function lostAsk(l) {
  return new Promise(res => {
    const R = S.lost_reasons || [], m = modal(`<div class="mh"><h3>Mark ${esc(l.name || 'this lead')} as lost</h3><button type="button" class="ib" data-x title="Close" aria-label="Close"><i class="i i-x"></i></button></div>
      <p class="mut u-mtn6">It leaves the Active leads list. You find it under Lost leads and can reopen it there.${l.callback_at ? ' Its call-back reminder is cleared.' : ''}</p>
      <p class="lsw-q"><b>Why was it lost?</b></p><div class="lsw" role="radiogroup" aria-label="Reason">${R.map(x => `<label><input type="radio" name="lsw" value="${esc(x)}"><span>${esc(x)}</span></label>`).join('')}</div>
      <label for="lswn">More about it</label><input id="lswn" maxlength="300" placeholder="Optional" ${SPELL}><div class="bar u-mt14"><button type="button" class="btn" id="lswo">Mark lost</button><button type="button" class="btn sec" data-x>Cancel</button></div>`);
    let fin = false; const end = v => { if (fin) return; fin = true; ob.disconnect(); m.remove(); res(v); }, ob = new MutationObserver(() => { if (!document.body.contains(m)) end(null); }); ob.observe(document.body, { childList: true });
    $$('[data-x]', m).forEach(b => b.onclick = () => end(null));
    $('#lswo', m).onclick = () => { const r = $('[name=lsw]:checked', m), n = $('#lswn', m).value.trim(); if (!r && R.length) return sayBad('Choose why the lead was lost'); if (r && r.value === 'Other' && !n) { $('#lswn', m).focus(); return sayBad('Write the reason in “More about it”'); } end({ why: r ? r.value : '', reason: n }); };
  });
}
/* Mark lost: asks why; the lead leaves the Active list, its call-back reminder is cleared (api/claims.php leads/lost) */
async function markLost(l) {
  const w = await lostAsk(l); if (!w) return false;
  await api('leads', 'lost', { id: l.id, ...w }); toast((l.name || 'The lead') + ' marked lost · under Lost leads'); return true;
}
async function reopenLead(l) { await api('leads', 'reopen', { id: l.id }); toast((l.name || 'The lead') + (+l.nofeas ? ' reopened · back on the NOT-Fe page' : ' reopened · back in Active leads')); return true; }
const dshort = s => { if (!s) return ''; const d = new Date(s.slice(0, 10) + 'T00:00:00'); return dfmt(d.getFullYear() === new Date().getFullYear() ? DF.dm : DF.dmyy, d); };
function apptBadge(l) {
  if (!l.appt) return '<span class="mut apnone">Not scheduled</span>';
  const od = l.appt < today() && isActiveLead(l), days = Math.round((new Date(today()) - new Date(l.appt)) / 864e5);
  return `<span class="pill ${od ? 'r' : 'g'}" title="${esc(dmy(l.appt) + (l.appt_time ? ', ' + cbT12(l.appt_time) : '') + (od ? ' — overdue by ' + days + ' day' + (days > 1 ? 's' : '') : '') + (l.appt_note ? '\n' + l.appt_note : ''))}">${od ? '<i class="i i-alert"></i> ' : '● '}${dshort(l.appt)}${l.appt_time && !od ? ' · ' + cbT12(l.appt_time) : ''}${od ? ' · ' + days + 'd' : ''}</span>`;
}
// ---- call-back reminders: "call me after a few days". Stored as local 'Y-m-d H:i'; the server sends a bell +
// desktop notification to whoever set it and the lead's owner when it comes due (see callback_alerts in claims.php).
const cbPad = n => String(n).padStart(2, '0');
const cbYmd = d => d.getFullYear() + '-' + cbPad(d.getMonth() + 1) + '-' + cbPad(d.getDate());
const cbNow = () => { const d = new Date(); return cbYmd(d) + ' ' + cbPad(d.getHours()) + ':' + cbPad(d.getMinutes()); };
const cbT12 = t => { const [h, m] = t.split(':').map(Number); return (h % 12 || 12) + (m ? ':' + cbPad(m) : '') + (h < 12 ? ' AM' : ' PM'); };
const cbDay = (d, wd) => d === today() ? 'Today' : d === cbYmd(new Date(Date.now() + 864e5)) ? 'Tomorrow' : (wd ? ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'][new Date(d + 'T00:00:00').getDay()] + ' ' : '') + dshort(d);
const cbWhen = at => cbDay(at.slice(0, 10), 1) + ', ' + cbT12(at.slice(11, 16)); // "Tue 12 Nov, 10 AM"
function cbBadge(l) {
  if (!l.callback_at) return l.can_edit ? '<span class="mut cbadd"><i class="i i-phone"></i> Set</span>' : '<span class="mut">—</span>';
  const due = l.callback_at <= cbNow(), td = l.callback_at.slice(0, 10) === today();
  return `<span class="pill ${due ? 'r' : td ? 'y' : 'b'}" title="${esc('Call back ' + cbWhen(l.callback_at) + (l.callback_note ? ' — ' + l.callback_note : ''))}"><i class="i i-phone"></i> ${due ? 'Due · ' : ''}${esc(cbDay(l.callback_at.slice(0, 10)))}</span>`
    + `<small class="cbsub">${esc(cbT12(l.callback_at.slice(11, 16)) + (l.callback_note ? ' · ' + l.callback_note : ''))}</small>`;
}
const CB_QUICK = [['1h', 'In 1 hour'], ['1d', 'Tomorrow'], ['2d', '2 days'], ['3d', '3 days'], ['1w', '1 week'], ['2w', '2 weeks'], ['1m', '1 month'], ['3m', '3 months']];
const cbBtnTxt = l => '<i class="i i-phone"></i> ' + (l.callback_at ? 'Call back: ' + esc(cbWhen(l.callback_at)) : 'Call back reminder');
let LEADCB = null; // the Leads page redraws its row when a reminder changes elsewhere (lead form, bell)
function callbackBox(l, after) {
  const cur = l.callback_at || '', tmr = cbYmd(new Date(Date.now() + 864e5));
  const m = modal(`<h3 class="u-mt0"><i class="i i-phone"></i> Call back — ${esc(l.name)}</h3>
   <p class="mut" style="margin:-4px 0 12px;font-size:13px">${cur ? `Reminder set for <b>${esc(cbWhen(cur))}</b>${cur <= cbNow() ? ' — <b style="color:#c4271f">due now</b>' : ''}.` : 'When should we call back? You' + (l.assigned_to && l.assigned_to != ME.id ? ' and the lead’s owner' : '') + ' get a notification at that time.'}</p>
   <div class="cbq">${CB_QUICK.map(([k, t]) => `<button type="button" class="btn sec sm" data-q="${k}">${t}</button>`).join('')}</div>
   <div class="cbin"><span>Or in</span><input id="cbn" type="number" min="1" max="365" value="4" inputmode="numeric" aria-label="How many"><select id="cbu" aria-label="Days, weeks or months"><option value="d">days</option><option value="w">weeks</option><option value="m">months</option></select></div>
   <div class="two"><div><label for="cbd">Date</label><input id="cbd" type="date" min="${today()}" value="${cur ? cur.slice(0, 10) : tmr}"></div><div><label for="cbt">Time</label><input id="cbt" type="time" value="${cur ? cur.slice(11, 16) : '10:00'}"></div></div>
   <label for="cbnote">Note (optional)</label><input id="cbnote" maxlength="300" ${SPELL} placeholder="e.g. Call after salary day, ask about the subsidy" value="${esc(l.callback_note || '')}">
   <div class="bar u-mt14"><button class="btn" id="cbs"><i class="i i-bell"></i> ${cur ? 'Update reminder' : 'Set reminder'}</button><button class="btn sec" id="cbc">Cancel</button>${cur ? '<span class="sp"></span><button class="btn sec" id="cbdone"><i class="i i-check"></i> Called — done</button><button class="btn sec" id="cbx">Remove</button>' : ''}</div>`);
  const D = $('#cbd', m), T = $('#cbt', m), mark = k => $$('[data-q]', m).forEach(b => b.classList.toggle('on', b.dataset.q === k));
  const jump = (n, u) => { const d = new Date(); if (u === 'h') { d.setMinutes(d.getMinutes() + 60 * n + (5 - d.getMinutes() % 5) % 5); T.value = cbPad(d.getHours()) + ':' + cbPad(d.getMinutes()); }
    else if (u === 'm') { const day = d.getDate(); d.setDate(1); d.setMonth(d.getMonth() + n); d.setDate(Math.min(day, new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate())); } else d.setDate(d.getDate() + n * (u === 'w' ? 7 : 1));
    D.value = cbYmd(d); };
  if (!cur) mark('1d');
  $$('[data-q]', m).forEach(b => b.onclick = () => { jump(+b.dataset.q.slice(0, -1), b.dataset.q.slice(-1)); mark(b.dataset.q); });
  const custom = () => { const n = Math.max(1, Math.min(365, +$('#cbn', m).value || 1)); jump(n, $('#cbu', m).value); mark(''); };
  $('#cbn', m).oninput = custom; $('#cbu', m).onchange = custom; D.onchange = T.onchange = () => mark('');
  const send = async (at, done) => {
    const note = at ? $('#cbnote', m).value.trim() : '';
    const r = await api('leads', 'callback', { id: l.id, at, note, done: done ? 1 : 0 });
    l.callback_at = at; l.callback_note = note; claimSaved(l, r); m.remove();
    toast(at ? 'Call back reminder set — ' + cbWhen(at) : done ? 'Call back done' : 'Call back reminder removed');
    if (LEADCB) LEADCB(l.id, at, note, r); if (after) after();
  };
  $('#cbs', m).onclick = () => { if (!D.value || !T.value) return sayBad('Pick a date and a time'); const at = D.value + ' ' + T.value;
    if (at <= cbNow()) return sayBad('That time has already passed — pick a later time.'); send(at); };
  $('#cbc', m).onclick = () => m.remove();
  if (cur) { $('#cbdone', m).onclick = () => send('', true); $('#cbx', m).onclick = () => send(''); }
  m.addEventListener('keydown', e => { if (e.key === 'Escape') { e.stopPropagation(); m.remove(); } }); /* only this box, not the lead form under it */
  $('[data-q].on', m)?.focus();
}
/* ---- Schedule appointment (owner 2026-12-13: in the lead window instead of WhatsApp — WhatsApp stays in the Leads ⋯ menu): a date,
   an optional time and a note. The date is the lead's appointment (leads.appt: Calendar, Leads list, the claim lock); time and note
   ride with it (leads/appt in api/claims.php). */
const AP_QUICK = [[0, 'Today'], [1, 'Tomorrow'], [2, 'In 2 days'], [3, 'In 3 days'], [7, 'In a week']];
const apWhen = l => cbDay(l.appt, 1) + (l.appt_time ? ', ' + cbT12(l.appt_time) : ''); // "Tue 15 Dec, 11 AM"
const apBtnTxt = l => '<i class="i i-calendar"></i> ' + (l.appt ? 'Appointment: ' + esc(apWhen(l)) : 'Schedule appointment');
function apptBox(l, after) {
  const cur = l.appt || '', tmr = cbYmd(new Date(Date.now() + 864e5)), od = !!cur && cur < today();
  const m = modal(`<h3 class="u-mt0"><i class="i i-calendar"></i> Appointment — ${esc(l.name)}</h3>
   <p class="mut" style="margin:-4px 0 12px;font-size:13px">${cur ? `Scheduled for <b>${esc(apWhen(l))}</b>${od ? ' — <b style="color:#c4271f">overdue</b>' : ''}.` : 'When are you meeting them? It shows on the Calendar and keeps the lead with its owner until a day after.'}</p>
   <div class="cbq">${AP_QUICK.map(([n, t]) => `<button type="button" class="btn sec sm" data-apq="${n}">${t}</button>`).join('')}</div>
   <div class="two"><div><label for="apd">Date</label><input id="apd" type="date" min="${od ? cur : today()}" value="${cur || tmr}"></div><div><label for="aptm">Time (optional)</label><input id="aptm" type="time" value="${esc(l.appt_time || '')}"></div></div>
   <label for="apnote">Note</label><textarea id="apnote" rows="3" maxlength="500" ${SPELL} placeholder="e.g. Site visit with the engineer — check the roof and the meter position">${esc(l.appt_note || '')}</textarea>
   <div class="bar u-mt14"><button class="btn" id="aps"><i class="i i-calendar"></i> ${cur ? 'Update appointment' : 'Schedule appointment'}</button><button class="btn sec" id="apc">Cancel</button>${cur ? '<span class="sp"></span><button class="btn sec" id="apdel">Remove</button>' : ''}</div>`);
  const D = $('#apd', m), T = $('#aptm', m), N = $('#apnote', m), mark = () => $$('[data-apq]', m).forEach(b => b.classList.toggle('on', cbYmd(new Date(Date.now() + 864e5 * +b.dataset.apq)) === D.value));
  $$('[data-apq]', m).forEach(b => b.onclick = () => { D.value = cbYmd(new Date(Date.now() + 864e5 * +b.dataset.apq)); mark(); });
  D.onchange = mark; mark();
  N.addEventListener('input', () => taGrow(N)); taGrow(N);
  const send = async date => {
    const r = await api('leads', 'appt', { id: l.id, date, time: date ? T.value : '', note: date ? N.value.trim() : '' });
    l.appt = r.appt; l.appt_time = r.appt_time; l.appt_note = r.appt_note; claimSaved(l, r); m.remove();
    toast(date ? 'Appointment set — ' + apWhen(l) : 'Appointment removed'); if (after) after();
  };
  $('#aps', m).onclick = () => { const d = D.value, t = T.value;
    if (!d) return sayBad('Pick a date');
    if (d !== cur && d < today()) return sayBad('Pick today or a later date.');
    if (d !== cur && d === today() && t && t <= cbNow().slice(11)) return sayBad('That time has already passed — pick a later time.');
    send(d); };
  $('#apc', m).onclick = () => m.remove();
  if (cur) $('#apdel', m).onclick = () => send('');
  m.addEventListener('keydown', e => { if (e.key === 'Escape') { e.stopPropagation(); m.remove(); } }); /* only this box, not the lead form under it */
  setTimeout(() => (cur ? N : D).focus());
}
// ---- claiming: a claimed lead is locked to its owner; owner/admin can unclaim, owner/admin/assistant manager can reassign ----
const isAdm = () => ME.role === 'admin';
/* Leads list: the owner's display picture (initials when there is none) with a lock badge; the name shows on hover */
/* Claim clock: a claimed lead unlocks for everyone when it is not a customer by l.unlock_at (unix seconds, from the server) */
const claimLeft = l => { const at = +l.unlock_at || 0; if (!at) return null; const m = Math.floor((at * 1000 - Date.now()) / 60000);
  return { m, soon: m < 360, text: m <= 0 ? 'Unlocking' : m < 60 ? m + 'm left' : m < 2880 ? Math.floor(m / 60) + 'h left' : Math.floor(m / 1440) + 'd left', when: dfmt(DF.dmy, new Date(at * 1000)) + ', ' + new Date(at * 1000).toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' }) }; };
/* An appointment or a call back keeps the lead locked until that date + 24 hours (l.hold = 'appt' | 'cb' while that is what
   holds it). Saving a lead or a call back answers with the new unlock_at / hold: claimSaved() puts them on the row. */
const claimSaved = (l, r) => { if (l && r && r.unlock_at !== undefined) { l.unlock_at = r.unlock_at; l.hold = r.hold || ''; } };
/* Grace period: whoever holds the lead (or the admin) can add 12 hours to the claim, 3 times per claim (leads/extend). Hovering or
   tapping the time-left chip shows "Add more time" (claimGraceTip below); the chip carries what it needs in data- attributes. */
const claimChip = l => { const c = claimLeft(l); if (!c) return ''; const used = +l.grace_used || 0, max = +l.grace_max || 3, mine = l.assigned_to == ME.id || isAdm();
  const tip = esc((l.hold ? `Locked until ${c.when} — 24 hours after the ${l.hold === 'appt' ? 'appointment' : 'call back'}. Then it unlocks for everyone unless the lead becomes a customer` : `Unlocks for everyone on ${c.when} unless the lead becomes a customer`) + (used ? ` · grace period ${used} of ${max} used` : ''));
  return `<span class="clmt${c.soon ? ' soon' : ''}${mine ? ' can' : ''}" ${mine ? `data-grace="${l.id}" data-left="${max - used}" data-max="${max}" data-name="${esc(l.name || '')}" tabindex="0"` : `title="${tip}"`} aria-label="${tip}"><i class="i i-clock"></i>${c.text}${used ? `<b class="clmg" title="Grace periods used">+${used}</b>` : ''}</span>`; };
let CLM_T = 0;
function claimGraceHide() { const p = $('#clmpop'); if (p) p.remove(); }
function claimGraceTip(chip) {
  clearTimeout(CLM_T); const old = $('#clmpop'); if (old && old._chip === chip) return; claimGraceHide();
  const left = +chip.dataset.left || 0, max = +chip.dataset.max || 3, p = document.createElement('div'); p.id = 'clmpop'; p.className = 'card clmpop'; p._chip = chip;
  p.innerHTML = `<small>${esc(chip.getAttribute('aria-label') || '')}</small>` + (left > 0
    ? `<button type="button" class="btn sm" id="clmadd"><i class="i i-plus"></i> Add more time · 12 hours</button><small class="mut">${left} of ${max} grace period${max === 1 ? '' : 's'} left for this claim</small>`
    : `<small class="over">All ${max} grace periods are used for this claim.</small>`);
  document.body.appendChild(p);
  const r = chip.getBoundingClientRect(), w = p.offsetWidth, h = p.offsetHeight;
  p.style.left = Math.max(8, Math.min(innerWidth - w - 8, r.left + r.width / 2 - w / 2)) + 'px'; p.style.top = (r.bottom + h + 10 > innerHeight ? Math.max(8, r.top - h - 6) : r.bottom + 6) + 'px';
  p.onmouseenter = () => clearTimeout(CLM_T); p.onmouseleave = () => { CLM_T = setTimeout(claimGraceHide, 250); };
  const b = $('#clmadd', p); if (b) b.onclick = async e => { e.stopPropagation(); b.disabled = true;
    try { const id = +chip.dataset.grace, name = chip.dataset.name, x = await api('leads', 'extend', { id }); claimGraceHide();
      /* the new time shows at once, on every chip of this lead (the list and the lead window), before the pop-up is answered */
      $$('.clmt[data-grace="' + id + '"]').forEach(el => { el.outerHTML = claimChip({ id, name, assigned_to: ME.id, unlock_at: x.unlock_at, hold: x.hold, grace_used: x.used, grace_max: x.max }); });
      $$('.clmt[data-grace="' + id + '"]').forEach(el => { el.classList.add('fresh'); setTimeout(() => el.classList.remove('fresh'), 2200); });
      claimGraceDone(name, x, id); } catch (er) { b.disabled = false; } };
}
/* the pop-up after a grace period is added */
function claimGraceDone(name, x, id) {
  const when = new Date(x.unlock_at * 1000), wtxt = dfmt(DF.dmy, when) + ', ' + when.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' });
  const m = modal(`<div class="clmok"><span class="clmok-i"><i class="i i-clock"></i></span><h2>Grace period activated</h2>
    <p><b>${x.hours} more hours</b> are added to your claim${name ? ' on <b>' + esc(name) + '</b>' : ''}.</p>
    <p class="clmok-t"><i class="i i-clock"></i> New time left: <b>${(claimLeft({ unlock_at: x.unlock_at }) || {}).text || ''}</b></p>
    <p class="mut">The lead now unlocks on <b>${wtxt}</b> unless it becomes a customer.</p>
    <div class="clmok-n">${Array.from({ length: x.max }, (_, i) => `<span class="${i < x.used ? 'on' : ''}"></span>`).join('')}<small>${x.used} of ${x.max} used · ${x.left ? x.left + ' left' : 'this was the last one'}</small></div>
    <div class="bar" style="justify-content:center;margin-top:16px"><button class="btn" id="clmokb">OK</button></div></div>`);
  /* the list reads the lead again right away (so sorting, filtering or a redraw keeps the new time), however the pop-up is closed */
  if (location.hash.startsWith('#/leads') || location.hash === '' || location.hash.startsWith('#/dashboard')) route();
  $('#clmokb', m).onclick = () => m.remove(); $('#clmokb', m).focus();
}
document.addEventListener('mouseover', e => { const c = e.target.closest && e.target.closest('.clmt[data-grace]'); if (c) claimGraceTip(c); });
document.addEventListener('mouseout', e => { const c = e.target.closest && e.target.closest('.clmt[data-grace]'); if (c) { clearTimeout(CLM_T); CLM_T = setTimeout(claimGraceHide, 300); } });
document.addEventListener('click', e => { const c = e.target.closest && e.target.closest('.clmt[data-grace]'); if (c) { e.stopPropagation(); e.preventDefault(); claimGraceTip(c); } else if (!(e.target.closest && e.target.closest('#clmpop'))) claimGraceHide(); }, true);
document.addEventListener('focusin', e => { const c = e.target.closest && e.target.closest('.clmt[data-grace]'); if (c) claimGraceTip(c); });
const claimRule = () => `You have ${RULE('claim_hours')} hours to convert a claimed lead to a customer. After that the claim unlocks and anyone can claim the lead. If you need longer, point at the time left and press Add more time: 12 more hours, up to 3 times.`;
const ownerDp = l => { const me = l.assigned_to == ME.id, who = me ? 'You' + (ME.name ? ' (' + ME.name + ')' : '') : (l.owner_name || 'another user'), tip = esc('Claimed by ' + who + (l.claimed_at ? ' · ' + agoStr(l.claimed_at) : ''));
  return `<span class="owndp${me ? ' me' : ''}" title="${tip}" data-tip="${tip}" aria-label="${tip}"><span class="dp" data-pres="${l.assigned_to}">${avImg(l.assigned_to, me ? ME.avatar || l.owner_av : l.owner_av, me ? ME.name : l.owner_name)}</span><span class="lk"><i class="i i-lock"></i></span></span>`; };
/* Duplicate (owner's rule 2026-12-09): the number is already another open lead or a customer (api/claims.php lead_dup_tags) */
/* "12 Oct" (this year) or "12 Oct 2025" from a UTC timestamp ("2026-10-12 09:30:00") */
const seenDay = s => { const d = new Date(String(s || '').replace(' ', 'T') + 'Z'); return isNaN(d) ? '' : d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', ...(d.getFullYear() !== new Date().getFullYear() ? { year: 'numeric' } : {}) }); };
const dupWhen = d => { const h = (d.hist || [])[0]; return h && h.t === 'lead' && seenDay(h.at) ? ` (enquired ${seenDay(h.at)}${h.st ? ', ' + h.st : ''})` : ''; };
const dupTxt = d => d.t ? `Same number as the ${d.t} ${d.name}${dupWhen(d)}${d.owner ? ', with ' + (d.owner === ME.name ? 'you' : d.owner) : ''}${d.n > 1 ? ' (+' + (d.n - 1) + ' more)' : ''}` : 'This number is already with the company';
const dupTag = d => `<span class="pill dupt" title="${esc(dupTxt(d))}"><i class="i i-copy"></i>Duplicate</span>`;
/* a lead someone else holds that this user may not release or reassign: why (api/claims.php lead_move_block) */
const leadMovable = l => !l.move_block;
const ownerCellRow = l => (l.assigned_to ? ownerDp(l) : ownerCell(l)) + (l.assigned_to && (isAdm() || l.assigned_to == ME.id) && leadMovable(l) ? ' <button class="ib unc" data-a="unlock" title="Unclaim — release this lead"><i class="i i-x"></i></button>' : '') + (l.assigned_to ? claimChip(l) : '');
const ownerCell = l => l.assigned_to ? `<span class="own${l.assigned_to == ME.id ? ' me' : ''}" title="Claimed${l.claimed_at ? ' ' + agoStr(l.claimed_at) : ''}"><i class="i i-lock"></i>${esc(l.assigned_to == ME.id ? 'You' : (l.owner_name || 'Claimed'))}</span>`
  : (ME.can_claim && canW('leads') ? '<button class="btn sm claim" data-a="claim"><i class="i i-userplus"></i> Claim</button>' : '<span class="mut">Unclaimed</span>');
/* Claim (owner 2026-12-09): one click opens the claim window. It searches (radar) while the server takes the lead — one
   conditional update, so when two people click at once only one gets it — then shows "It's yours!" and resolves true (the caller
   opens the lead), or "X claimed it first" and resolves false. Styles: .clmx in app2.css. */
async function claimLead(id, name) {
  const nm = name || 'this lead', calm = matchMedia('(prefers-reduced-motion: reduce)').matches, wait = ms => new Promise(r => setTimeout(r, ms));
  const m = document.createElement('div'); m.className = 'clmx'; m.setAttribute('role', 'alertdialog'); m.setAttribute('aria-label', 'Claiming ' + nm); m.tabIndex = -1;
  m.innerHTML = `<div class="clmx-c" data-st="go"><div class="clmx-sh" aria-hidden="true"></div>
    <div class="clmx-r" aria-hidden="true"><span></span><span></span><span></span><i></i><b></b>
     <svg class="clmx-ok" viewBox="0 0 52 52"><circle cx="26" cy="26" r="23"/><path d="M15.5 27.5l7 7 14-15"/></svg>
     <svg class="clmx-no" viewBox="0 0 52 52"><circle cx="26" cy="26" r="23"/><path d="M26 15v14M26 36.5v.5"/></svg>
     ${'<em></em>'.repeat(10)}</div>
    <small class="clmx-k">${esc(nm)}</small><h3 class="clmx-t">Claiming<span class="clmx-dots"><i>.</i><i>.</i><i>.</i></span></h3>
    <p class="clmx-s">Checking that nobody else has claimed this lead</p><div class="clmx-bar"><i></i></div><div class="clmx-b"></div></div>`;
  document.body.appendChild(m); m.focus(); requestAnimationFrame(() => requestAnimationFrame(() => m.classList.add('on')));
  const t0 = Date.now(); let r = null, err = null;
  try { r = await api('leads', 'claim', { id, quiet: 1 }); } catch (e) { err = e || {}; }
  await wait(Math.max(0, (calm ? 250 : 1400) - (Date.now() - t0))); /* the search is fast; long enough to see it */
  const c = $('.clmx-c', m), set = (st, t, s) => { c.dataset.st = st; $('.clmx-t', m).textContent = t; $('.clmx-s', m).textContent = s; };
  const close = () => new Promise(res => { m.classList.remove('on'); m.classList.add('off'); setTimeout(() => { m.remove(); res(); }, calm ? 0 : 280); });
  const mine = err && err.mine;
  if ((r && r.ok) || mine) {
    set('ok', mine ? 'Already yours' : 'It’s yours!', (mine ? 'Already locked to you' : 'Locked to you' + (r && r.hours ? ' for ' + r.hours + ' hours' : '')) + '. Opening the lead…');
    await wait(calm ? 900 : 1700); await close(); return true;
  }
  const taken = !!(err && err.taken_by);
  set(taken ? 'taken' : 'bad', taken ? err.taken_by + ' claimed it first' : 'Could not claim', taken ? 'Someone was quicker. It has left the leads waiting to be claimed.' : String((err && err.error) || 'Please try again.'));
  $('.clmx-b', m).innerHTML = '<button class="btn" type="button">OK</button>'; const b = $('.clmx-b button', m); b.focus();
  await new Promise(res => { b.onclick = res; m.addEventListener('keydown', e => { if (e.key === 'Escape') res(); }); m.addEventListener('click', e => { if (e.target === m) res(); }); });
  await close(); return false;
}
async function unlockLead(id, mine) { if (!await ask(mine ? 'Unclaim this lead? It goes back to the unclaimed pool and anyone allowed can claim it.' : 'Unclaim (unlock) this lead? It goes back to the unclaimed pool.')) return false; await api('leads', 'unclaim', { id }); toast('Lead unclaimed — back in the pool'); return true; }
const canReassignLead = l => canW('leads') && OWN.canReassign(l.assigned_to, ME) && leadMovable(l);
async function assignLead(l) { return !!(await reassignBox('leads', l)); } // picker in app26.js
async function pgLeads() {
  if (/^#\/leads\/quoted$/.test(location.hash)) { Object.assign(LF, { active: 'quoted', status: '', q: '', city: '', appt: '' }); history.replaceState(null, '', '#/leads'); } /* from the quotation follow-up alert */
  const ofU = (location.hash.match(/^#\/leads\/of\/(\d+)$/) || [])[1]; if (ofU) { Object.assign(LF, { active: 'active', status: '', q: '', city: '', appt: '', own: ofU, ownFor: ME.id }); history.replaceState(null, '', '#/leads'); } /* the leads of someone on leave (api/leave_cover.php) */
  const [allLeads, camps] = await Promise.all([list('leads'), canR('ads') ? list('campaigns') : [], discSummary()]);
  const leads = allLeads.filter(l => !(+l.nofeas && isActiveLead(l))); /* a lead moved to NOT-Fe is on that page only, in no view of this list (owner 2026-12-24); marked lost there, it is under Lost leads */
  CACHE.leads = leads; CACHE.camps = camps; const w = canW('leads');
  if (LF.ownFor !== ME.id) { LF.ownFor = ME.id; LF.own = ownView('leads') === 'me' ? 'me' : ''; } // Me / All remembered per person
  const cities = [...new Set(leads.map(l => l.city).filter(Boolean))].sort();
  /* owner 2026-12-29: two slim rows above the list on a computer, as on Customers (.cuh in dash.css); phones and the Android app keep their own layout */
  $('#main').innerHTML = `<div class="${APPLITE ? '' : 'cuh'}"><div class="bar pghd"><div><div class="mut pghd-s" id="lcount"></div></div><span class="sp"></span>
   <button class="btn sec" id="lref" title="Refresh" aria-label="Refresh"><i class="i i-refresh"></i><span class="cuw"> Refresh</span></button>${w ? `<button class="btn sec${LF.edit ? ' on' : ''}" id="ledit" aria-pressed="${LF.edit ? 'true' : 'false'}" title="Edit any cell right in the table"><i class="i i-pencil"></i> Quick edit: ${LF.edit ? 'On' : 'Off'}</button><button class="btn" id="lnew"><i class="i i-plus"></i> Add Lead</button>` : ''}</div>
   <div class="bar lbar fltbar${fltOpen('leads') ? ' fopen' : ''}" data-fk="leads" style="margin-top:12px">${ownSwitch('leads', LF.own === 'me' ? 'me' : 'all')}<input id="lq" placeholder="Search by name, phone, city, location…" style="max-width:340px" value="${esc(LF.q)}">${fltBtn([LF.status, LF.city, LF.appt, LF.active !== 'active', LF.own && LF.own !== 'me'].filter(Boolean).length, 'lflt')}
   <select id="ls" title="Status"><option value="">All status</option>${S.lead_statuses.map(s => `<option ${LF.status === s ? 'selected' : ''}>${s}</option>`).join('')}</select>
   <select id="la" title="Show active, lost or won leads">${LSHOW.map(([v, t, f]) => `<option value="${v}" ${LF.active === v ? 'selected' : ''}>${t} (${leads.filter(f).length})</option>`).join('')}</select>
   <select id="lc" title="City"><option value="">All cities</option>${cities.map(c => `<option ${LF.city === c ? 'selected' : ''}>${esc(c)}</option>`).join('')}</select>
   <select id="lap" title="Appointments and call backs">${(o => `${o([['', 'All appts']])}<optgroup label="Appointment">${o([['overdue', 'Overdue'], ['today', 'Today'], ['upcoming', 'Upcoming'], ['none', 'Not scheduled']])}</optgroup><optgroup label="Call back">${o([['cb_due', 'Call back due'], ['cb_today', 'Call back today'], ['cb_set', 'Call back set']])}</optgroup>`)(a => a.map(([v, l]) => `<option value="${v}" ${LF.appt === v ? 'selected' : ''}>${l}</option>`).join(''))}</select>
   <select id="lown" title="Claimed by"><option value="">All owners</option><option value="me" ${LF.own === 'me' ? 'selected' : ''}>My leads</option><option value="none" ${LF.own === 'none' ? 'selected' : ''}>Unclaimed</option>${isAdm() || leads.some(l => l.assigned_to && l.assigned_to != ME.id) ? [...new Map(leads.filter(l => l.assigned_to && (isAdm() || l.assigned_to != ME.id)).map(l => [l.assigned_to, l.owner_name])).entries()].map(([id, n]) => `<option value="${id}" ${LF.own == id ? 'selected' : ''}>Claimed by ${esc(n)}</option>`).join('') : ''}</select>
   <div style="position:relative"><button class="btn sec" id="lcol"><i class="i i-menu"></i> Columns</button><div id="lcm" class="card hide" style="position:absolute;z-index:9;top:42px;left:0;width:190px;padding:10px">${LCOLS.map(([k, l]) => `<label style="margin:4px 0;display:flex;gap:8px;align-items:center;color:var(--tx);font-size:14px"><input type="checkbox" style="width:auto" data-col="${k}" ${LHIDE.includes(k) ? '' : 'checked'}>${l}</label>`).join('')}</div></div></div>
   ${w ? `<p class="mut lhint" style="font-size:13px;margin:0 0 10px"><i class="i i-pencil"></i> ${LF.edit ? 'Click any cell to edit it inline.' : 'Click a Remark or Appt cell to edit it. Turn Quick edit on to edit the other columns.'} Click the column headers to sort.</p>` : ''}</div>
   <div class="card tw fitbox u-p0"><table id="ltb" data-min="1000"></table></div>`;

  const filtered = () => {
    const t = LF.q.toLowerCase(), td = today(), now = cbNow();
    if (LF.appt.startsWith('cb_')) { const cb = LF.appt; LF.appt = ''; const r = filtered(); LF.appt = cb; // call-back filters: everything else as usual, then by reminder
      return r.filter(l => l.callback_at && (cb === 'cb_set' || (cb === 'cb_due' ? l.callback_at <= now : l.callback_at.slice(0, 10) === td))); }
    let r = leads.filter(l => (!LF.status || l.status === LF.status) && (LSHOW.find(x => x[0] === LF.active) || LSHOW[0])[2](l)
      && (!LF.city || l.city === LF.city) && (!t || [l.name, l.phone, l.city, l.location, l.remark, l.address, l.consumer_no].join(' ').toLowerCase().includes(t))
      && (!LF.own || (LF.own === 'me' ? l.assigned_to == ME.id : LF.own === 'none' ? !l.assigned_to : l.assigned_to == LF.own))
      && (!LF.appt || (LF.appt === 'none' ? !l.appt : LF.appt === 'overdue' ? l.appt && l.appt < td && isActiveLead(l) : LF.appt === 'today' ? l.appt === td : l.appt > td)));
    const key = l => l[LF.sort] ?? '';
    r.sort((a, b) => { const x = key(a), y = key(b); if (LF.sort === 'appt' || LF.sort === 'callback_at') { if (!x) return 1; if (!y) return -1; } return (x > y ? 1 : x < y ? -1 : 0) * LF.dir; });
    /* owner's rule: a lead with a live team discussion has priority - it goes to the top (unread messages first, then the latest message) */
    const dr = l => { const x = DISC.lsum[l.id]; return x ? (+x.unread ? 2 : 1) : 0; };
    return r.sort((a, b) => dr(b) - dr(a) || (dr(a) ? String(DISC.lsum[b.id].last_at || '').localeCompare(String(DISC.lsum[a.id].last_at || '')) : 0));
  };
  const sk = k => k === 'date' ? 'created' : k === 'cb' ? 'callback_at' : k;
  let shown = 0; // rows on screen; a redraw after an edit keeps at least this many so the scroll position stays put
  const draw = reset => {
    const rows = filtered(), show = LCOLS.filter(c => !LHIDE.includes(c[0]));
    const inView = leads.filter((LSHOW.find(x => x[0] === LF.active) || LSHOW[0])[2]).length; $('#lcount').textContent = rows.length + (rows.length < inView ? ' of ' + inView : '') + (inView === 1 ? ' lead' : ' leads'); const la = $('#la'); if (la) LSHOW.forEach(([, t, f], i) => { if (la.options[i]) la.options[i].text = t + ' (' + leads.filter(f).length + ')'; }); /* a status changed in the table moves the counts */
    const QE = ['remark', 'appt']; // always editable inline
    const ed = (l, f, html, title) => `<td data-f="${f}" class="${w && l.can_edit && (LF.edit || QE.includes(f)) ? 'qe' : ''}" title="${esc(title || '')}">${html}</td>`;
    const loc = l => { const c = l.city || '', o = l.location || l.address || ''; return o && o.toLowerCase() !== c.toLowerCase() ? (c ? c + ' · ' + o : o) : c; };
    const canCall = l => l.can_edit && /\d{6}/.test(l.phone || '');
    const cell = {
      date: l => `<td class="dt" title="${esc(dmy(l.created) + (l.added_by ? ' · added by ' + l.added_by : ''))}">${dshort(l.created)}<small>${l.web_kind === 'associate' ? '<b class="as-tag" title="Signed up on the website as an associate">Associate</b>' : esc(l.added_by || '')}</small></td>`,
      name: l => ed(l, 'name', `<div class="nm">${l.notify ? '<span class="ndot" title="New lead — not contacted yet"></span>' : ''}${isWebSrc(l.source) ? '<i class="i i-globe webi" role="img" aria-label="Website enquiry" title="Website enquiry"></i>' : ''}${LF.edit ? `<b>${esc(l.name)}</b>` : `<b class="lop" data-a="vw" role="button" tabindex="0">${esc(l.name)}</b>`}${BA() ? '' : ltBadge(l.lead_type || (l.meta_id || l.source === 'Meta Ads' ? 'meta' : 'office'))}${l.referrer_name ? `<span class="pill rfr-by" title="Referred by ${esc(l.referrer_name)}"><i class="i i-userplus"></i>${esc(l.referrer_name)}</span>` : ''}${l.feas != null && !l.customer_id ? '<span class="pill y" title="On Finance › Feasibility fee — becomes a customer when the feasibility is paid">Feasibility</span>' : ''}</div>`, l.name),
      phone: l => ed(l, 'phone', `${canCall(l) && !LF.edit ? `<a class="ph tel" href="tel:${esc(l.phone)}" title="Call ${esc(l.name)}"><i class="i i-phone"></i> ${esc(l.phone)}</a>` : `<span class="ph">${esc(l.phone)}</span>`}${l.dup ? dupTag(l.dup) : ''}`), /* Duplicate: under the number it is about */
      status: l => ed(l, 'status', pill(l.status, stageCls(l.status)) + (l.status === 'Lost' && (l.lost_why || l.lost_note) ? `<small class="mut lsw-r" title="${esc([l.lost_why, l.lost_note].filter(Boolean).join(' · '))}">${esc(l.lost_why || l.lost_note)}</small>` : '')),
      city: l => ed(l, 'city', `<span class="clip">${esc(loc(l))}</span>`, loc(l)),
      owner: l => `<td class="ownc">${ownerCellRow(l)}</td>`,
      /* the history button carries the number of entries in the history; it stays when the remark was removed but a history exists */
      remark: l => { const n = +l.rm_n || 0, add = l.can_edit ? '<span class="mut rmadd"><i>Add remark</i></span>' : '';
        const hb = `<button type="button" class="rmh-b${n ? ' n' : ''}" data-rmh aria-label="Remark history${n ? ', ' + n + (n === 1 ? ' entry' : ' entries') : ''}" title="Remark history: ${n ? n + (n === 1 ? ' entry' : ' entries') + ' - ' : ''}every remark, who wrote it and when"><i class="i i-clock"></i>${n ? `<b>${n > 99 ? '99+' : n}</b>` : ''}</button>`;
        /* the appointment note: one grey line under the remark (owner 2026-12-13 "show it in remark, keep everything minimal") */
        const an = l.appt && l.appt_note ? `<small class="rmap clip"><i class="i i-calendar"></i> ${esc(l.appt_note)}</small>` : '';
        const txt = l.remark ? `<span class="clamp">${esc(l.remark)}</span>${an}` : an || add;
        return ed(l, 'remark', l.remark || n ? `<span class="rmh-c"><span class="rmtx">${txt}</span>${hb}</span>` : txt, [l.remark, an ? 'Appointment note: ' + l.appt_note : ''].filter(Boolean).join('\n')); },
      appt: l => ed(l, 'appt', apptBadge(l)),
      cb: l => `<td data-cb="1" class="cbc${w && l.can_edit ? ' qe' : ''}">${cbBadge(l)}</td>` };
    /* like the Customers list: the discussion, everything else in the ⋯ menu; the name opens the lead and the number calls */
    const acts = l => `${l.can_edit ? discBtn(l.id, 1) : ''}<button class="ib" title="View, call, edit and more" aria-label="More actions" data-a="more"><i class="i i-dots"></i></button>`;
    const rowHtml = l => `<tr data-id="${l.id}"${DISC.lsum[l.id] ? ' class="ldlive" title="Team discussion going on"' : isWebSrc(l.source) ? ' class="ldweb"' : ''}>${show.map(([k]) => cell[k](l)).join('')}<td class="lact">${acts(l)}</td></tr>`;
    const tb = $('#ltb'); let n = Math.min(rows.length, Math.max(LAZY_FIRST, reset === true ? 0 : shown));
    tb.innerHTML = `<colgroup>${show.map(([k]) => `<col class="lc-${k}"${LW[k] ? ` style="width:${LW[k] + (k === 'owner' && TOUCH() ? 34 : 0)}px"` : ''}>`).join('')}<col style="width:${2 * IBW() + (TOUCH() ? 14 : 24)}px"></colgroup>
      <thead><tr>${show.map(([k, t]) => `<th data-sort="${sk(k)}">${t}<span class="so">${LF.sort === sk(k) ? (LF.dir > 0 ? '↑' : '↓') : '⇅'}</span></th>`).join('')}<th class="right" aria-label="Actions"></th></tr></thead>
      <tbody>${rows.slice(0, n).map(rowHtml).join('') || `<tr><td colspan="${show.length + 1}" class="mut">No leads match</td></tr>`}</tbody>`;
    if (reset === true && tb.parentElement) tb.parentElement.scrollTop = 0; // new sort / filter / search starts at the top
    $$('#ltb th[data-sort]').forEach(h => h.onclick = () => { const k = h.dataset.sort; LF.dir = LF.sort === k ? -LF.dir : (k === 'created' ? -1 : 1); LF.sort = k; draw(true); });
    const byId = new Map(rows.map(l => [String(l.id), l])); // O(1) lookup per row (was a scan of every lead for every row)
    const bind = trs => trs.forEach(tr => {
      const l = byId.get(tr.dataset.id); if (!l) return;
      if (w && l.can_edit) $$('td[data-f]', tr).forEach(td => { if (LF.edit || QE.includes(td.dataset.f)) td.onclick = () => startEdit(td, l); });
      { const h = $('[data-rmh]', tr); if (h) h.onclick = e => { e.stopPropagation(); remarkHist(l); }; }
      if (w && l.can_edit) $$('td[data-cb]', tr).forEach(td => td.onclick = () => callbackBox(l));
      $$('[data-a]', tr).forEach(b => b.onclick = e => { e.stopPropagation(); act(b.dataset.a, l, b); });
      { const o = $('.lop', tr); if (o) o.onkeydown = e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); o.click(); } }; }
    });
    bind([...tb.tBodies[0].rows]); shown = n;
    lazyMore(tb, step => { const body = tb.tBodies[0], from = body.rows.length, next = rows.slice(n, n + step);
      body.insertAdjacentHTML('beforeend', next.map(rowHtml).join('')); bind([...body.rows].slice(from)); n += next.length; shown = n; return n < rows.length; }, n < rows.length);
    fitTable();
  };
  // one handler for row buttons and the "more" menu
  const act = async (a, l, btn) => {
    if (a === 'more') return moreMenu(l, btn);
    closeMenu();
    if (a === 'claim') { if (await claimLead(l.id, l.name)) { route(); leadModal(l.id); } else route(); return; }
    if (a === 'unlock') { if (await unlockLead(l.id, l.assigned_to == ME.id)) route(); return; }
    if (a === 'assign') { if (await assignLead(l)) route(); return; }
    if (a === 'lost') { if (await markLost(l)) route(); return; }
    if (a === 'reopen') { if (await reopenLead(l)) route(); return; }
    if (a === 'wa') waOpen({ name: l.name, phone: l.phone, lead_id: l.id });
    if (a === 'ds') discOpen({ lead_id: l.id });
    if (a === 'qv' && typeof qmShowQuote === 'function') qmShowQuote(String(l.q_ids || '').split(','), l.name);
    if (a === 'vw') leadModal(l.id);
    if (a === 'rm') return remarkBox(l);
    if (a === 'rh') return remarkHist(l);
    if (a === 'cb') return callbackBox(l);
    if (a === 'svo') { location.hash = '#/survey/' + parseInt(l.sv, 10); return; } /* it has a survey: open it */
    if (a === 'sv') return svAddBox(l.customer_id ? { customer_id: l.customer_id, name: l.name } : { lead_id: l.id, name: l.name }); /* Site survey: first stage of the project */
    if (a === 'cv') return convertBox(l, r => { location.hash = '#/customers/' + r.customer_id; });
    if (a === 'oc') location.hash = '#/customers/' + l.customer_id;
    if (a === 'assoc') { if (await assocBox({ lead: l })) route(); return; } /* to the Business Associates page (app80.js) */
    if (a === 'nofe') { if (await notfeBox(l)) route(); return; } /* no transformer capacity: waits on the NOT-Fe page (app75.js) */
    if (a === 'feas') { if (await leadToFeas(l)) draw(); return; }
    if (a === 'qt') { sessionStorage.lead2quote = JSON.stringify({ lead_id: l.id, customer_id: l.customer_id || '', name: l.name }); location.hash = '#/quotes/new'; }
  };
  /* "Add remark": a box with spell check (the browser's prompt() has none). Ctrl+Enter saves, Esc closes. */
  const remarkBox = l => {
    const m = modal(`<h3 class="u-mt0">Remark — ${esc(l.name)}</h3><textarea id="rmt" rows="4" ${SPELL} placeholder="Type the remark…">${esc(l.remark || '')}</textarea>
     <div class="bar u-mt12"><button class="btn" id="rms">Save</button><button class="btn sec" id="rmc">Cancel</button><span class="sp"></span><button class="btn sec" id="rmhs"><i class="i i-clock"></i> History</button></div>`);
    $('#rmhs', m).onclick = () => remarkHist(l);
    const t = $('#rmt', m); t.focus(); t.setSelectionRange(t.value.length, t.value.length);
    $('#rmc', m).onclick = () => m.remove();
    $('#rms', m).onclick = async () => { if (t.value !== (l.remark || '')) { l.remark = t.value; claimSaved(l, await api('leads', 'save', { ...l })); } m.remove(); draw(); };
    t.onkeydown = e => { if (e.key === 'Escape') m.remove(); if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) $('#rms', m).click(); };
  };
  const toAssoc = l => canW('associates') && !l.customer_id ? ['assoc', 'handshake', 'Convert to Business Associate'] : null; /* first in the menu for an associate's website sign-up */
  const closeMenu = () => { const m = $('#lmenu'); if (m) m.remove(); };
  const moreMenu = (l, btn) => {
    closeMenu();
    const items = !l.can_edit ? [['vw', 'eye', 'View lead']] : [['vw', 'eye', 'View / edit lead'], l.web_kind === 'associate' ? toAssoc(l) : null, /\d{6}/.test(l.phone || '') ? ['call', 'phone', 'Call'] : null, l.phone && !BA() ? ['wa', 'whatsapp', 'WhatsApp'] : null, ['rm', 'note', 'Add remark'], ['rh', 'clock', 'Remark history'], ['cb', 'bell', l.callback_at ? 'Call back: ' + cbWhen(l.callback_at) : 'Call back reminder'], l.sv && canR('survey') ? ['svo', 'pin', leadSvLabel(l.sv)] : canW('survey') ? ['sv', 'pin', 'Add to site survey'] : null, l.customer_id ? ['oc', 'user', 'Open customer'] : ['cv', 'userplus', 'Convert to customer'], l.web_kind === 'associate' ? null : toAssoc(l), l.feas != null ? ['feas', 'check', 'On feasibility list'] : ['feas', 'clipboard', 'Add to feasibility'], !l.customer_id && isActiveLead(l) ? ['nofe', 'bolt', 'Move to NOT-Fe'] : null, canW('quotes') ? ['qt', 'receipt', 'Create quotation'] : null, l.q_ids && canR('quotes') ? ['qv', 'file', 'Show quotation'] : null, l.can_edit && !l.customer_id && l.status !== 'Lost' ? ['lost', 'x', 'Mark lost'] : null, l.can_edit && l.status === 'Lost' ? ['reopen', 'refresh', 'Reopen lead'] : null,
      l.assigned_to && (isAdm() || l.assigned_to == ME.id) && leadMovable(l) ? ['unlock', 'lock', l.assigned_to == ME.id ? 'Unclaim (release lead)' : 'Unclaim / unlock (admin)'] : null, canReassignLead(l) ? ['assign', 'users', l.assigned_to ? 'Reassign to…' : 'Assign to…'] : null].filter(Boolean);
    const m = document.createElement('div'); m.id = 'lmenu'; m.className = 'card menu';
    m.innerHTML = items.map(([a, i, t]) => a === 'call' ? `<a href="tel:${esc(l.phone)}" data-m="call"><i class="i i-phone"></i>${t}</a>` : `<button data-m="${a}"><i class="i i-${i}"></i>${t}</button>`).join('');
    document.body.appendChild(m);
    const r = btn.getBoundingClientRect(), mh = m.offsetHeight;
    m.style.left = Math.max(8, r.right - m.offsetWidth) + 'px'; m.style.top = Math.max(8, r.bottom + mh + 8 <= innerHeight ? r.bottom + 6 : r.top - mh - 6 >= 8 ? Math.min(r.top - mh - 6, innerHeight - mh - 8) : innerHeight - mh - 8) + 'px'; /* no room above or below: as low as it fits */
    $$('[data-m]', m).forEach(b => b.onclick = () => act(b.dataset.m, l));
    setTimeout(() => document.addEventListener('click', function h(e) { if (!m.contains(e.target)) { closeMenu(); document.removeEventListener('click', h); } }), 0);
  };
  // table fills the rest of the window; header stays visible while rows scroll
  const fitTable = () => { const box = $('#ltb')?.parentElement; if (!box) return; const top = box.getBoundingClientRect().top; box.style.maxHeight = Math.max(260, innerHeight - top - 18) + 'px'; };
  if (!window._lfit) { window._lfit = true; addEventListener('resize', () => { if (location.hash.startsWith('#/leads')) { const b = $('#ltb')?.parentElement; if (b) { const t = b.getBoundingClientRect().top; b.style.maxHeight = Math.max(260, innerHeight - t - 18) + 'px'; } } }); }
  const startEdit = (td, l) => {
    const f = td.dataset.f; if (td.querySelector('input,select,textarea')) return; let el;
    if (f === 'status') { el = document.createElement('select'); el.innerHTML = S.lead_statuses.map(s => `<option ${s === l.status ? 'selected' : ''}>${s}</option>`).join(''); }
    else if (f === 'remark') { el = spellOn(document.createElement('textarea')); el.rows = 3; el.value = l.remark || ''; }
    else { el = document.createElement('input'); el.type = f === 'appt' ? 'date' : f === 'phone' ? 'tel' : 'text'; el.value = (f === 'location' ? (l.location || l.address) : l[f]) || ''; }
    td.innerHTML = ''; td.appendChild(el); el.focus(); if (f === 'remark') el.setSelectionRange(el.value.length, el.value.length); let fin = false;
    const done = async save => { if (fin) return; fin = true; if (save && el.value !== (l[f] || '')) { if (f === 'name' && !el.value.trim()) { draw(); return; } const was = l[f] || '', lw = f === 'status' && el.value === 'Lost' && was !== 'Lost' ? await lostAsk(l) : 0; if (lw === null) { draw(); return; } l[f] = el.value; if (lw) Object.assign(l, { lost_why: lw.why, lost_note: lw.reason }); claimSaved(l, await api('leads', 'save', { ...l, lost_new: lw ? 1 : 0 })); if (f === 'status' && el.value === 'Lost' && was !== 'Lost') { l.callback_at = ''; toast((l.name || 'The lead') + ' marked lost · under Lost leads'); } if (f === 'remark' && was.trim() !== el.value.trim()) l.rm_n = (+l.rm_n || 0) + 1; /* a changed remark is one more entry in its history */ } draw(); };
    /* Enter saves; in the remark box Shift+Enter starts a new line. Not while a phone keyboard is still composing a word. */
    el.onblur = () => done(true); el.onchange = () => done(true); el.onkeydown = e => { if (e.key === 'Enter' && !e.isComposing && !(f === 'remark' && e.shiftKey)) { e.preventDefault(); done(true); } if (e.key === 'Escape') done(false); };
  };
  const drawSoon = debounce(() => draw(true), 120);
  LEADCB = (id, at, note, r) => { const x = leads.find(y => y.id == id); if (x) { x.callback_at = at; x.callback_note = note; claimSaved(x, r); } if ($('#ltb')) draw(); };
  $('#lq').oninput = e => { LF.q = e.target.value; drawSoon(); };
  [['ls', 'status'], ['la', 'active'], ['lc', 'city'], ['lap', 'appt'], ['lown', 'own']].forEach(([id, k]) => $('#' + id).onchange = e => { LF[k] = e.target.value; draw(true); });
  /* Me / All and the owner list stay in step: Me = "My leads"; any other owner choice is part of All */
  $('#lown').addEventListener('change', () => { const v = LF.own === 'me' ? 'me' : 'all'; ownSave('leads', v); ownMark($('.lbar'), v); });
  ownBind($('.lbar'), 'leads', v => { LF.own = v === 'me' ? 'me' : ''; $('#lown').value = LF.own; draw(true); });
  $('#lref').onclick = e => refreshShow(e.currentTarget, 'Leads');
  if ($('#ledit')) $('#ledit').onclick = () => { LF.edit = !LF.edit; route(); };
  if ($('#lnew')) $('#lnew').onclick = () => leadModal(0);
  $('#lcol').onclick = () => $('#lcm').classList.toggle('hide');
  $$('[data-col]').forEach(c => c.onchange = () => { LHIDE = $$('[data-col]').filter(x => !x.checked).map(x => x.dataset.col); try { localStorage.lcols = JSON.stringify(LHIDE); } catch (e) { } draw(); });
  draw(); DISC.lredraw = draw;
}
/* Same phone already in the CRM: while a number is typed into the lead or customer form, a note above the fields names the lead
   or customer that has it and who it is with, with an Open button (api/claims.php phone_same). A warning only - saving still works. */
function phoneSameWatch(m, skip = {}) {
  const inp = $('[data-k="phone"]', m); if (!inp || inp.disabled) return;
  const box = document.createElement('div'); box.className = 'phsame full'; box.hidden = true; (inp.closest('.two') || inp).before(box); /* above the fields: a note inside the grid would push the next fields to a new row */
  let t = 0, seq = 0;
  const check = async () => {
    const d = inp.value.replace(/\D/g, ''), n = ++seq; if (d.length < 10) { box.hidden = true; return; }
    let r; try { r = await fetch('api.php?m=' + (skip.mod || 'leads') + '&a=same', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ phone: d, skip_lead: skip.lead || 0, skip_customer: skip.customer || 0 }) }).then(x => x.json()); } catch (e) { return; }
    if (n !== seq || !document.body.contains(m)) return;
    const rows = (r && r.rows) || []; if (!rows.length) { box.hidden = true; return; }
    box.innerHTML = '<i class="i i-alert"></i><div>' + rows.map((x, i) => `<div class="phs-r"><span>This number is already a <b>${x.type}</b>${x.name ? ': <b>' + esc(x.name) + '</b>' : ' in the CRM'}${x.status ? ' (' + (x.type === 'lead' && seenDay(x.at) ? 'enquired ' + seenDay(x.at) + ', ' : '') + esc(x.status) + ')' : ''}${x.owner ? ' · with ' + esc(x.owner) : x.name && x.type === 'lead' ? ' · not claimed yet' : ''}</span>${x.open ? `<button type="button" class="btn sm sec" data-phs="${i}">Open</button>` : ''}</div>`).join('') + '</div>';
    box.hidden = false;
    $$('[data-phs]', box).forEach(b => b.onclick = () => { const x = rows[+b.dataset.phs]; m.remove(); if (x.type === 'lead') leadModal(x.id); else location.hash = '#/customers/' + x.id; });
  };
  inp.addEventListener('input', () => { clearTimeout(t); t = setTimeout(check, 450); });
  if (inp.value) check();
}
/* Lead notes in full at the top of the Details tab: the Meta form's "Question?: answer" lines as question + answer,
   option codes made readable (flat_roof → Flat roof), any other line as plain text. Edit swaps in the textarea (grows to fit). */
const lnvAns = a => /\s|@|:\/\//.test(a) ? a : (a = a.replace(/_+/g, ' ').replace(/\bi\b/g, 'I').trim(), a.charAt(0).toUpperCase() + a.slice(1));
function leadNotesView(t) {
  return String(t || '').split(/\r?\n/).map(s => s.trim()).filter(Boolean).map(s => {
    const k = s.lastIndexOf('?: '), i = k >= 0 ? k + 1 : s.indexOf(': '), q = i > 0 ? s.slice(0, i).trim() : '', a = i > 0 ? s.slice(i + 1).trim() : '';
    return q && a && q.length <= 160 ? `<div class="lnv-q"><small>${esc(q)}</small><b>${esc(lnvAns(a))}</b></div>` : `<p class="lnv-t">${esc(s)}</p>`;
  }).join('');
}
const leadNotesBox = (l, w) => `<div class="lnv"><div class="lnv-h"><span><i class="i i-note"></i> Notes</span>${w ? '<button type="button" class="owbtn" id="lnved">Edit</button>' : ''}</div>
  <div class="lnv-b" id="lnvb">${leadNotesView(l.notes)}</div><textarea data-k="notes" rows="2" ${SPELL} hidden>${esc(l.notes || '')}</textarea></div>`;
const taGrow = t => { if (!t || t.hidden) return; t.style.height = 'auto'; t.style.height = t.scrollHeight + 2 + 'px'; };
/* delete prompt line: "Its quotation (signed by the customer) goes …" / "Its 3 quotations (1 signed by the customer) go …" */
function leadQuotesGo(n, signed) {
  const sg = signed ? ' (' + (n === 1 ? '' : signed + ' ') + 'signed by the customer)' : '';
  return (n === 1 ? 'Its quotation' + sg + ' goes' : 'Its ' + n + ' quotations' + sg + ' go') + ' to the Recycle bin with it.';
}
/* KSEB consumer no. + transformer feasibility on the lead's Details tab (owner 2026-12-13: "we need to confirm transformer capacity is
   available before proceeding"). tf_status '' = not checked yet, 'yes' = capacity available, 'no' = no capacity; tf_kw = the remaining
   capacity in kW as typed (blank is not 0). The server stamps tf_on / tf_by when the check changes (api/plant.php lead_tf_save). */
const LTF_OPTS = [['', 'Not checked yet'], ['yes', 'Capacity available'], ['no', 'No capacity']];
const LTF_F = [{ k: 'consumer_no', l: 'KSEB consumer no.', ph: '13 digits, from the KSEB bill', im: 'numeric' }, { k: 'tf_status', l: 'Transformer feasibility', opts: LTF_OPTS },
  { k: 'tf_kw', l: 'Remaining capacity (kW)', t: 'number', ph: 'From the KSEB check', im: 'decimal' }];
/* [tone, icon, text] for the line under the fields; tone ok / warn / bad / todo */
function ltfState(st, left, want) {
  const L = String(left == null ? '' : left).trim() === '' ? null : +left, W = +want > 0 ? +want : 0;
  if (st === 'no') return ['bad', 'i-x', '<b>No transformer capacity.</b> Don’t go ahead until KSEB confirms there is room.'];
  if (st === 'yes') {
    if (L === 0) return ['bad', 'i-x', '<b>0 kW left on the transformer.</b> Don’t go ahead until KSEB confirms there is room.'];
    if (L != null && W && L < W) return ['warn', 'i-alert', `<b>Only ${L} kW left on the transformer</b> — less than the ${W} kW asked for.`];
    if (L != null) return ['ok', 'i-check', `<b>Transformer capacity available:</b> ${L} kW left${W ? `, enough for ${W} kW` : ''}.`];
    return ['ok', 'i-check', '<b>Transformer capacity available.</b> Add the remaining kW from the KSEB check.'];
  }
  return ['todo', 'i-bolt', '<b>Transformer not checked yet.</b> Confirm there is capacity before going ahead.'];
}
function ltfBind(m, l) {
  const box = $('#ltfh', m), st = $('[data-k="tf_status"]', m), kw = $('[data-k="tf_kw"]', m), want = $('[data-k="kw"]', m);
  if (!box || !st || !kw) return;
  const draw = () => { const [tone, ic, txt] = ltfState(st.value, kw.value, want ? want.value : l.kw);
    kw.parentElement.hidden = st.value !== 'yes'; /* the remaining kW is asked once there is capacity */
    const same = st.value === (l.tf_status || '') && String(kw.value).trim() === String(l.tf_kw || '').trim(); /* "checked by" only for the saved values */
    box.className = 'full ltf ltf-' + tone;
    box.innerHTML = `<i class="i ${ic}"></i><span>${txt}${same && l.tf_on ? ` <span class="ltf-by">Checked ${dmy(l.tf_on)}${l.tf_on.length > 10 ? ', ' + hm(l.tf_on.slice(11, 16)) : ''}${l.tf_by ? ' by ' + esc(l.tf_by) : ''}</span>` : ''}${st.value === 'no' && l.id && l.can_edit && !l.customer_id && isActiveLead(l) ? (+l.nofeas ? ' <a href="#/notfe" class="ltf-nf">On the NOT-Fe page</a>' : ' <button type="button" class="btn sec sm ltf-nf">Move to NOT-Fe</button>') : ''}</span>`;
    /* zero feasibility: the lead waits on the NOT-Fe page (app75.js). What the form shows now goes along and the form takes what was saved there. */
    const nb = $('button.ltf-nf', box), fe = k => $(`[data-k="${k}"]`, m); { const na = $('a.ltf-nf', box); if (na) na.onclick = () => m.remove(); }
    if (nb) nb.onclick = async () => { const o = { ...l }; ['name', 'phone', 'consumer_no', 'location'].forEach(k => { if (fe(k)) o[k] = fe(k).value; });
      const r = await notfeBox(o); if (!r) return; Object.assign(l, r, { nofeas: 1 }); ['name', 'phone', 'consumer_no', 'location', 'tf_status', 'tf_kw'].forEach(k => { if (fe(k)) fe(k).value = r[k]; }); draw(); route(); }; };
  /* typing the remaining kW while it still says "Not checked yet" means it was checked */
  kw.addEventListener('input', () => { if (!st.value && String(kw.value).trim() !== '' && !st.disabled) st.value = +kw.value > 0 ? 'yes' : 'no'; draw(); });
  st.addEventListener('change', draw); if (want) want.addEventListener('input', draw);
  draw();
}
async function leadModal(id, again) { /* again: the popup redrawn after a claim / note (not a new open for the Audit log) */
  const l = id ? await api('leads', 'get', undefined, '&id=' + id + (again ? '' : '&open=1')) : { status: 'New', source: S.lead_sources[0] };
  if (id && typeof refreshFeed === 'function' && (FEED.leads || []).some(x => x.id == id)) refreshFeed(); // viewed → drops off the dashboard list
  if (id && !l.location) l.location = l.address;
  const F = [{ k: 'name', l: 'Name' }, { k: 'phone', l: 'Phone', t: 'tel' }, { k: 'email', l: 'Email' }, { k: 'source', l: 'Source', opts: !l.source || S.lead_sources.includes(l.source) ? S.lead_sources : [...S.lead_sources, l.source] /* a source no longer in the list stays on its lead */ }, ...(BA() ? [] : [{ k: 'lead_type', l: 'Lead type', opts: l.meta_id ? [['meta', 'Meta (from the Meta form)']] : LT_OPTS }]), { k: 'city', l: 'City' }, { k: 'location', l: 'Location / address' },
    { k: 'status', l: 'Status', opts: S.lead_statuses }, { k: 'appt', l: 'Appointment date', t: 'date' }, { k: 'kw', l: 'Interested kW', t: 'number' }, ...(FIN() ? [{ k: 'budget', l: 'Budget (₹)', t: 'number' }] : []), ...LTF_F, { html: '<div class="full ltf" id="ltfh"></div>' }, { k: 'remark', l: 'Remark', full: 1, t: 'textarea', rows: 2, spell: 1 }];
  if ((CACHE.camps || []).length) F.splice(4, 0, { k: 'campaign_id', l: 'Meta campaign', opts: opt(CACHE.camps.map(c => [c.id, c.name]), '— none —') });
  if (modOn('referral')) F.push({ html: '<div class="full"><label>Referred by</label><div id="lrefby"></div></div>', l: 'Referred by', k: '_ref' });
  /* a calm window (owner 2026-12-24): on a saved lead, where it came from (the source is in the header) and an appointment not made yet wait under More details */
  const fold = f => RARE_LEAD.has(f.k) ? ['', '0'].includes(String(l[f.k] ?? '').trim()) : !id ? false
    : f.k === 'source' ? !!l.source : f.k === 'lead_type' ? !!l.lead_type : f.k === 'campaign_id' ? true : f.k === 'appt' ? !l.appt : f.k === '_ref' ? !l.referrer && l.source !== 'Referral' : false;
  const w = canW('leads') && (!id || !!l.can_edit), ntop = !!id && !!String(l.notes || '').trim(); /* saved notes: shown in full at the top */
  /* one quiet line under the name; the claim rules are behind the i, the rest is in the hover text */
  const lock = id ? `<div class="lockbar">${ownerCell(l)}${l.assigned_to ? `${claimChip(l)}${l.assigned_to == ME.id || w ? '' : '<span class="mut">Only the owner can work on it.</span>'}${l.move_block ? `<span class="lkwhy"><i class="i i-lock"></i>${esc(l.move_block)}</span>` : ''}` : ME.can_claim ? `<span class="mut">${w ? 'Not claimed yet' : 'Claim it to see the full number'}</span><button type="button" class="lki" id="lki" title="${esc(claimRule())}" aria-label="How claiming works">i</button>` : ''}<span id="lplan"></span></div>${l.dup ? `<div class="dupbar"><i class="i i-copy"></i><span><b>Duplicate</b> · ${esc(dupTxt(l.dup))}</span></div>` : ''}` : '';
  const m = modal(`<div class="lmh"><div class="lmt"><div><small class="mut">${id ? 'Lead' : 'New lead'}${id && l.source ? ' · ' + esc(l.source) : ''}<span class="lrefp"${l.referrer && modOn('referral') ? '' : ' hidden'}><i class="i i-userplus"></i>Refer &amp; Earn</span><span class="lrefp lwebp" hidden><i class="i i-globe"></i>Website enquiry</span></small><h2>${id ? esc(l.name || 'Lead') : 'Add a new lead'}</h2></div>${id && w && l.status === 'Lost' ? '<span class="pill r lmlostp">Lost</span>' : ''}<button class="lvx" id="cx2" title="Close (Esc)"><i class="i i-x"></i></button></div>${lock}${leadTabs(l)}</div>
   <div class="lmb"><div class="ltp ltp-d">${ntop ? leadNotesBox(l, w) : ''}${moreSplit(F, fold, f => f.html || fld(f, l), f => f.l, 'two', 1)}${ntop ? '' : `<label>Notes</label><textarea data-k="notes" rows="2" ${SPELL}>${esc(l.notes || '')}</textarea>`}</div>${leadSitePane(l)}${leadPlantPane(l)}
   ${id ? `<div class="ltp-d"><p class="mut u-fs12">Added by ${esc(l.added_by || '—')} on ${dmy(l.created)}</p>` + (canR('tasks') ? '<div class="card u-mt10" id="ltsk"></div>' : '') + noteBox('leads', id, l.notes_log) + ((l.messages || []).length ? `<div class="card u-mt10"><h3>Messages sent</h3>${l.messages.map(x => `<div class="act">${esc(x.text)}<br><small>${esc(x.user)} · ${x.created}</small></div>`).join('')}</div>` : '') + '</div>' : ''}</div>
   <div class="lmf">${w ? '<button class="btn" id="sv">Save</button>' : '<button class="btn sec" id="cx">Close</button>'}${id && l.phone && w ? '<a class="btn sec" href="tel:' + esc(l.phone) + '"><i class="i i-phone"></i> Call</a>' : ''}${id && w && !l.customer_id ? '<button class="btn sec" id="cv">Convert to customer</button>' : ''}${l.customer_id ? `<a class="btn sec" href="#/customers/${l.customer_id}" id="oc">Open customer</a>` : ''}<span class="sp"></span>${id ? '<button class="btn sec" id="lmore" aria-haspopup="menu"><i class="i i-dots"></i> More</button>' : ''}</div>`, 1);
  m.classList.add('lmod');
  /* Refer & Earn: a lead someone referred opens in a green-tinted window with a Refer & Earn tag (app.css .lref), and the tint
     follows the Referred by box at once when a referrer is set or removed (onChange below) */
  let refOn = !!l.referrer && modOn('referral'), src = l.source; /* a website enquiry (source Website) gets the same green window with its own tag, following the Source box */
  const tint = () => { const web = isWebSrc(src);
    m.classList.toggle('lref', refOn || web); $('.lrefp:not(.lwebp)', m).hidden = !refOn; $('.lwebp', m).hidden = !web; };
  const refTint = r => { refOn = !!r; tint(); };
  tint(); $('[data-k="source"]', m).addEventListener('change', e => { src = e.target.value; tint(); });
  $('#cx2', m).onclick = () => m.remove();
  const esc2 = e => { if (!document.body.contains(m)) return document.removeEventListener('keydown', esc2); /* an earlier, closed window */ if (e.key === 'Escape' && $('#pmenu')) return $('#pmenu').remove(); if (e.key === 'Escape' && document.body.contains(m) && !document.querySelector('.modal:not(.lmod)')) { m.remove(); document.removeEventListener('keydown', esc2); } }; document.addEventListener('keydown', esc2);
  if ($('#cx', m)) $('#cx', m).onclick = () => m.remove();
  if ($('#lki', m)) $('#lki', m).onclick = () => modal(`<h3 class="u-mt0">How claiming works</h3><p>${esc(claimRule())}</p>`);
  if (id && !w) $$('[data-k]', m).forEach(e => e.disabled = true);
  if (!id || w) phoneSameWatch(m, { mod: 'leads', lead: id || 0 });
  bindLeadTabs(m, l, w); ltfBind(m, l);
  const nta = $('textarea[data-k="notes"]', m); if (nta) { nta.addEventListener('input', () => taGrow(nta)); taGrow(nta); }
  if ($('#lnved', m)) $('#lnved', m).onclick = e => { const b = e.currentTarget, v = $('#lnvb', m), ed = nta.hidden;
    nta.hidden = !ed; v.hidden = ed; b.textContent = ed ? 'Done' : 'Edit';
    if (ed) { taGrow(nta); nta.focus(); } else v.innerHTML = leadNotesView(nta.value) || '<p class="lnv-t mut">No notes</p>'; };
  if ($('#ltsk', m) && typeof tskLinkBox === 'function') tskLinkBox($('#ltsk', m), { lead_id: id }, 'Lead · ' + (l.name || '')); /* its open tasks (app64.js) */
  /* "Referred by" (app66.js): saved at once on an existing lead, sent with the save on a new one; a reminder while the source is Referral and nobody is chosen */
  const srcSel = $('[data-k="source"]', m), rfh = $('#lrefby', m) && typeof refField === 'function' ? refField($('#lrefby', m), { lead_id: id || 0, referrer: l.referrer || null, can: w, who: l.name || '', source: () => srcSel ? srcSel.value : '', onChange: r => { refTint(r); if (id && location.hash.startsWith('#/leads')) route(); } }) : null; /* the list behind shows the new name */
  if (srcSel && rfh) srcSel.addEventListener('change', () => rfh.redraw());
  const cl = $('.lockbar .claim', m); if (cl) cl.onclick = async () => { if (await claimLead(id, l.name)) { m.remove(); leadModal(id, true); if (location.hash.startsWith('#/leads')) route(); } };
  if ($('#oc', m)) $('#oc', m).onclick = () => m.remove();
  if (w) $('#sv', m).onclick = async () => { const o = { ...l, id, ...collect(m), ...leadExtra(m) }; if (!o.name) return sayBad('Name required'); if (BA()) o.lead_type = 'own';
    if (!o.lead_type) { const lt = $('[data-k="lead_type"]', m); if (lt) { lt.focus(); lt.classList.add('bad'); } return sayBad('Choose the lead type: Own lead, Office or Meta'); } delete o.referrer; delete o.referrer_id; if (!id && rfh && rfh.id()) { o.referrer_id = rfh.id(); o.referrer_phone = rfh.phone(); }
    if (o.status === 'Lost' && l.status !== 'Lost') { const lw = await lostAsk({ ...l, name: o.name }); if (!lw) return; Object.assign(o, { lost_why: lw.why, lost_note: lw.reason, lost_new: 1 }); }
    const sv = await api('leads', 'save', o); if (id && o.status === 'Lost' && l.status !== 'Lost') toast((o.name || 'The lead') + ' marked lost · under Lost leads'); if (sv.referrer_error) sayBad('The lead is saved, but “Referred by” was not set: ' + sv.referrer_error); m.remove(); route(); };
  /* a call back or an appointment that is set shows under the name (red when it is due); a click opens it. Not set: they are in More. */
  const plan = () => { const b = $('#lplan', m); if (!b) return; b.innerHTML = !w ? '' : `${l.callback_at ? `<button type="button" class="lpl${l.callback_at <= cbNow() ? ' due' : ''}" data-pl="cb">${cbBtnTxt(l)}</button>` : ''}${l.appt ? `<button type="button" class="lpl${l.appt < today() && isActiveLead(l) ? ' due' : ''}" data-pl="ap" title="${esc(l.appt_note || '')}">${apBtnTxt(l)}</button>` : ''}`;
    $$('[data-pl]', b).forEach(x => x.onclick = () => act[x.dataset.pl]()); };
  const again2 = async p => { if (await p) { m.remove(); route(); } };
  const act = {
    cb: () => callbackBox(l, plan),
    ap: () => apptBox(l, () => { const f = $('[data-k="appt"]', m); plan(); if (f) f.value = l.appt || ''; /* the Details form's Appointment date follows, so Save keeps it */ if (location.hash.startsWith('#/leads')) route(); }),
    ds: () => { m.remove(); discOpen({ lead_id: id }); },
    qt: () => { m.remove(); sessionStorage.lead2quote = JSON.stringify({ lead_id: id, customer_id: l.customer_id || '', name: l.name }); location.hash = '#/quotes/new'; },
    as: () => again2(assignLead(l)), ul: () => again2(unlockLead(id, l.assigned_to == ME.id)),
    assoc: () => again2(assocBox({ lead: { ...l, id } })),
    lost: () => again2(markLost({ ...l, id })), reop: () => again2(reopenLead({ ...l, id })),
    ldel: async () => { /* its own quotations go to the Recycle bin with it (api/trash.php trash_spec_lead) */
      const oq = l.own_quotes || {}, n = +oq.n || 0;
      if (n && !canW('quotes')) return sayBad('This lead has ' + (n === 1 ? 'a quotation' : n + ' quotations') + ' — ask someone with Quotations access to delete it.');
      if (await ask('Delete this lead?' + (n || +l.own_survey ? '\n' : '') + (n ? '\n' + leadQuotesGo(n, +oq.signed || 0) : '') + (+l.own_survey ? '\nIts site survey, with the photos, goes to the Recycle bin with it.' : ''))) { await api('leads', 'delete', { id }); m.remove(); route(); } }
  };
  plan();
  const items = !id ? [] : [w && !l.callback_at ? ['cb', 'phone', 'Call back reminder'] : null, w && !l.appt ? ['ap', 'calendar', 'Schedule appointment'] : null, l.can_edit !== 0 ? ['ds', 'chat', 'Discussion'] : null,
    w && canW('quotes') ? ['qt', 'receipt', 'Create quotation'] : null, canReassignLead(l) ? ['as', 'users', l.assigned_to ? 'Reassign' : 'Assign'] : null, l.assigned_to && (isAdm() || l.assigned_to == ME.id) && leadMovable(l) ? ['ul', 'lock', 'Unclaim'] : null,
    w && canW('associates') && !l.customer_id && !+l.assoc_id ? ['assoc', 'handshake', 'Convert to Business Associate'] : null,
    w && !l.customer_id && l.status !== 'Lost' ? ['lost', 'x', 'Mark lost'] : null, w && l.status === 'Lost' ? ['reop', 'refresh', 'Reopen'] : null, w ? ['ldel', 'trash', 'Delete'] : null].filter(Boolean);
  if ($('#lmore', m)) { $('#lmore', m).hidden = !items.length; $('#lmore', m).onclick = e => popMenu(e.currentTarget, items.filter(x => !(x[0] === 'cb' && l.callback_at) && !(x[0] === 'ap' && l.appt)), a => act[a]()); }
  const fv = k => { const e = $(`[data-k="${k}"]`, m); return e ? e.value : l[k]; }; /* the transformer check as the form shows it */
  if ($('#cv', m)) $('#cv', m).onclick = () => convertBox({ id, name: l.name, phone: l.phone, tf_status: fv('tf_status'), tf_kw: fv('tf_kw'), kw: fv('kw') }, r => { m.remove(); location.hash = '#/customers/' + r.customer_id; });
  if (w) bindNote('leads', id, () => { m.remove(); leadModal(id, true); }); else if ($('#an', m)) $('#an', m).closest('.bar').remove();
}

/* ---------- a new customer comes with the approved quotation and the total plant cost (api/onboard.php) ----------
   onbHtml() = the three questions for the Add customer and Convert windows; onbBind(m) wires them; onbForm(m, fields) gives the form to
   send (the other fields with the file, in one request, so a customer is never made without them) or null after saying what is missing. */
const ONB_HINT = 'PDF or photo, up to 10 MB';
const onbNum = v => +String(v == null ? '' : v).replace(/[,\s₹]/g, '') || 0;
const onbHtml = () => `<div class="onb"><h3>Approved quotation and plant cost</h3>
   <div class="onb-file"><button type="button" class="btn sec" data-onb="pick"><i class="i i-upload"></i> Upload approved quotation</button><span class="mut" data-onb="name">${ONB_HINT}</span><input type="file" data-onb="file" accept="application/pdf,image/jpeg,image/png,image/webp" hidden></div>
   <label class="onb-skip"><input type="checkbox" data-onb="skip"> No quotation to upload now — add it later from the customer’s profile</label>
   <div class="two"><div><label>Total plant cost (₹)</label><input data-onb="cost" inputmode="numeric" autocomplete="off" placeholder="e.g. 2,50,000"></div>
    <div><label>KSEB charges</label><select data-onb="extra"><option value="0">Included in the plant cost</option><option value="1">Additional (paid on top)</option></select></div>
    <div class="full" data-onb="amtbox" hidden><label>KSEB charges amount (₹) — leave empty if it is not known yet</label><input data-onb="amt" inputmode="numeric" autocomplete="off"></div></div>
   <p class="mut onb-n">The quotation is kept in the customer’s Documents. The plant cost is shown to the admin only.</p></div>`;
function onbBind(m) {
  const f = $('[data-onb="file"]', m), nm = $('[data-onb="name"]', m), money = e => { const n = onbNum(e.target.value); if (n > 0) e.target.value = n.toLocaleString('en-IN'); };
  $('[data-onb="pick"]', m).onclick = () => f.click();
  $('[data-onb="skip"]', m).onchange = e => { $('[data-onb="pick"]', m).disabled = e.target.checked; if (e.target.checked) { f.value = ''; f.onchange(); } }; /* the quotation is left for later */
  f.onchange = () => { const x = f.files[0]; nm.textContent = x ? `${x.name} · ${x.size < 1048576 ? Math.max(1, Math.round(x.size / 1024)) + ' KB' : (x.size / 1048576).toFixed(1) + ' MB'}` : ONB_HINT; nm.classList.toggle('mut', !x); };
  $('[data-onb="extra"]', m).onchange = e => { $('[data-onb="amtbox"]', m).hidden = e.target.value !== '1'; };
  $('[data-onb="cost"]', m).onblur = money; $('[data-onb="amt"]', m).onblur = money;
}
function onbForm(m, fields) {
  const f = $('[data-onb="file"]', m).files[0], cost = onbNum($('[data-onb="cost"]', m).value), extra = $('[data-onb="extra"]', m).value === '1';
  const skip = $('[data-onb="skip"]', m).checked;
  if (!f && !skip) { toast('Upload the approved quotation, or tick “No quotation to upload now”', true); return null; }
  if (f && f.size > 10 * 1048576) { toast('The quotation file is larger than 10 MB', true); return null; }
  if (!(cost > 0)) { toast('Enter the total plant cost', true); $('[data-onb="cost"]', m).focus(); return null; }
  const fd = new FormData();
  Object.entries(fields).forEach(([k, v]) => { if (v != null && typeof v !== 'object') fd.append(k, v); });
  fd.append('plant_cost', cost); fd.append('kseb_extra', extra ? '1' : '0'); if (extra) fd.append('kseb_extra_amt', onbNum($('[data-onb="amt"]', m).value));
  if (f) fd.append('quote', f); else fd.append('no_quote', '1'); return fd;
}
/* Leads ⋯ › Add to feasibility (owner's rule 2026-11-27: any user; the lead STAYS a lead on Finance › Feasibility fee and becomes a
   customer by itself when the feasibility is marked paid — or earlier only by Convert to customer). true = the row should redraw. */
async function leadToFeas(l) {
  if (l.feas != null) { /* already on the list */
    if (canR('fees')) { if (typeof FEEQ !== 'undefined') { FEEQ.q = l.name || ''; FEEQ.f.feasibility = 'all'; } location.hash = '#/fees/feasibility'; }
    else toast(`${l.name || 'This lead'} is on the feasibility list — it becomes a customer when the feasibility is paid`);
    return false; }
  const r = await api('fees', 'lead_add', { lead_id: l.id }); l.feas = 0;
  toast(r.added ? `${l.name || 'Lead'} added to the feasibility list${l.customer_id ? '' : ' — stays a lead until the feasibility is paid'}` : `${l.name || 'Lead'} is already on the feasibility list`);
  return true;
}
/* Convert a lead to a customer: asks for the approved quotation and the total plant cost, then done({customer_id}) */
/* Convert to customer asks first when the transformer capacity is not confirmed (owner 2026-12-13). l = a lead with tf_status / tf_kw / kw
   (the lead window passes what its form shows, the lists their rows); without them the saved lead is read. true = go ahead. */
async function ltfConvertOk(l) {
  if (!l) return true;
  if (!('tf_status' in l)) { try { l = { ...l, ...(await api('leads', 'get', undefined, '&id=' + l.id)) }; } catch (e) { return true; } }
  const [tone] = ltfState(l.tf_status || '', l.tf_kw, l.kw); if (tone === 'ok') return true;
  const L = +l.tf_kw, W = +l.kw, nm = l.name ? l.name + '’s' : 'This lead’s';
  const txt = tone === 'todo' ? `Transformer capacity not checked\n\n${nm} transformer has not been checked yet. Confirm there is capacity before converting.`
    : tone === 'warn' ? `Only ${L} kW left on the transformer\n\nThat is less than the ${W} kW asked for. Convert ${l.name || 'this lead'} anyway?`
    : `No transformer capacity\n\n${nm} transformer is marked “No capacity”. Convert anyway?`;
  return !!(await askBox(txt, null, 'Convert anyway', true)); /* Cancel first: Enter does not convert by habit */
}
async function convertBox(l, done) {
  if (!(await ltfConvertOk(l))) return;
  const m = modal(`<h2 class="u-mt0">Convert to customer</h2><p class="mut u-mtn6">${esc(l.name || 'This lead')}${l.phone ? ' · ' + esc(l.phone) : ''}</p>${onbHtml()}
   <div class="bar u-mt14"><button class="btn" id="cvgo">Convert to customer</button><button class="btn sec" id="cvx">Cancel</button></div>`);
  onbBind(m); $('#cvx', m).onclick = () => m.remove();
  $('#cvgo', m).onclick = async e => { const fd = onbForm(m, { id: l.id }); if (!fd) return; const b = e.currentTarget; b.disabled = true;
    try { const r = await api('leads', 'convert', fd); m.remove(); toast('Converted to customer'); if (canR('quotes') && typeof qmKeepLeadQuotes === 'function') qmKeepLeadQuotes(r.customer_id); /* the lead's quotations → the customer's Documents (200 days) */ if (done) await done(r); } catch (x) { b.disabled = false; } };
}

// ---------- Customers ----------
/* Customers › owner filter (owner, 2026-11-30: "show filter - based on owner / user / all / admin"): all owners, my customers,
   customers owned by an admin, customers without an owner, or one person. The people listed are the owners of the customers on the list. */
const custOwnMatch = (c, ow) => !ow ? true : ow === 'me' ? +c.owner_id === +ME.id : ow === 'admin' ? c.owner_role === 'admin'
  : ow === 'none' ? !(+c.owner_id > 0) : +c.owner_id === +ow;
const custOwnSelect = cs => {
  const ppl = [...new Map(cs.filter(c => +c.owner_id > 0).map(c => [+c.owner_id, c])).values()]
    .sort((a, b) => String(a.owner_name || '').localeCompare(String(b.owner_name || '')));
  if (CUF.ow && !['me', 'admin', 'none'].includes(CUF.ow) && !ppl.some(c => String(c.owner_id) === String(CUF.ow))) CUF.ow = ''; /* that person owns none now */
  const o = (v, t) => `<option value="${esc(v)}" ${String(CUF.ow) === String(v) ? 'selected' : ''}>${esc(t)}</option>`;
  return `<select id="cown" title="Owner">${o('', 'All owners')}${o('me', 'My customers')}${o('admin', 'Owned by admin')}${o('none', 'No owner')}
    ${ppl.length ? `<optgroup label="Owner">${ppl.map(c => o(c.owner_id, (+c.owner_id === +ME.id ? 'You' : c.owner_name || 'User #' + c.owner_id) + (c.owner_role === 'admin' ? ' (admin)' : ''))).join('')}</optgroup>` : ''}</select>`;
};
let CUF = { q: '', st: '', sort: 'feas', ow: '', f: '' }; /* f: quick filter (CUL.F, app74.js) */ /* ow: owner filter ('' all, 'me', 'admin' = owned by an admin, 'none' = no owner, or a user id) */ /* the list opens with the feasibility that runs out first on top */
const STC = { New: 'b', Survey: 'y', Design: 'y', Quotation: 'p', Approval: 'p', Material: 'y', Installation: 'c', 'Net-meter': 'c', Commissioned: 'g', Subsidy: 'g', Closed: 'g' };
async function convertLeadModal() {
  const ls = (await api('leads', 'list')).filter(l => l.can_edit && !l.customer_id && !['Won', 'Lost'].includes(l.status));
  const m = modal(`<h2 class="u-mt0">Convert lead to customer</h2><p class="mut u-mtn6">Only your claimed (or admin-visible) open leads are listed.</p>
   <label>Lead</label><input id="clq" placeholder="Search name, phone, city…" autocomplete="off"><select id="cls" size="8" style="margin-top:6px">${ls.map(l => `<option value="${l.id}">${esc(l.name)}${l.phone ? ' · ' + esc(l.phone) : ''}${l.city ? ' · ' + esc(l.city) : ''}</option>`).join('')}</select>
   ${ls.length ? '' : '<p class="mut">No open leads to convert. Claim a lead first on the Leads page.</p>'}
   ${onbHtml()}
   <label style="display:flex;gap:8px;align-items:center;color:var(--tx);font-size:14px;margin-top:10px"><input type="checkbox" id="clp" style="width:auto" ${canW('projects') ? 'checked' : 'disabled'}> Also start a project for this customer</label>
   <div class="bar u-mt14"><button class="btn" id="clsv">Convert</button><button class="btn sec" id="clcx">Cancel</button></div>`);
  $('#clq', m).oninput = e => { const t = e.target.value.toLowerCase(); [...$('#cls', m).options].forEach(o => o.hidden = !o.text.toLowerCase().includes(t)); };
  $('#clcx', m).onclick = () => m.remove(); onbBind(m);
  $('#clsv', m).onclick = async e => { const id = +$('#cls', m).value; if (!id) return toast('Choose a lead', true);
    const fd = onbForm(m, { id }); if (!fd) return; const b = e.currentTarget;
    if (!(await ltfConvertOk(ls.find(x => +x.id === id) || { id }))) return; /* transformer capacity not confirmed: asks first */
    b.disabled = true;
    let r; try { r = await api('leads', 'convert', fd); } catch (x) { b.disabled = false; return; } m.remove(); toast('Converted to customer');
    if (canR('quotes') && typeof qmKeepLeadQuotes === 'function') qmKeepLeadQuotes(r.customer_id); /* the lead's quotations → the customer's Documents (200 days) */
    if ($('#clp', m).checked) startModal({ customer_id: r.customer_id }); else location.hash = '#/customers/' + r.customer_id; };
}
async function pgCustomers() {
  if (!PIPE && canR('projects')) { try { PIPE = (await api('pipeline', 'board')).stages; } catch (e) { } }
  const [cs] = await Promise.all([list('customers'), discSummary(), feeMembers(), feasLoad()]); cs.forEach(c => c.status = c.stage || 'New');
  const w = canW('customers'); let dense = false; try { dense = localStorage.custDense === '1'; } catch (e) { }
  if (CUF.ownFor !== ME.id) { CUF.ownFor = ME.id; CUF.own = ownView('customers'); } // Me / All remembered per person
  /* owner 2026-12-29 (idea 1): on a computer two slim rows above the list, all filters in sight (.cuh in dash.css); on a narrow window
     Convert lead is under More. Phones keep their own layout */
  $('#main').innerHTML = `<div class="cuh"><div class="bar pghd"><div><div class="mut pghd-s" id="ccount"></div></div><span class="sp"></span>
   <button class="btn sec" id="cref" title="Refresh" aria-label="Refresh"><i class="i i-refresh"></i><span class="cuw"> Refresh</span></button><button class="btn sec" id="cmore" aria-haspopup="true">More <i class="i i-chev cmch"></i></button>${canW('leads') ? '<button class="btn sec" id="cconv"><i class="i i-userplus"></i> Convert lead</button>' : ''}${w ? '<button class="btn" id="cnew"><i class="i i-userplus"></i> Add Customer</button>' : ''}</div>
   <div class="bar cbar fltbar${fltOpen('customers') ? ' fopen' : ''}" data-fk="customers" style="margin-top:12px">${ownSwitch('customers', CUF.own)}<input id="cq" placeholder="Search by name, consumer no, phone, district…" value="${esc(CUF.q)}">${fltBtn([CUF.st, CUF.sort && CUF.sort !== 'feas', CUF.ow].filter(Boolean).length, 'cflt')}
   <select id="cst"><option value="">All statuses</option>${['New', ...S.project_stages].map(x => `<option ${CUF.st === x ? 'selected' : ''}>${esc(x)}</option>`).join('')}</select>
   ${custOwnSelect(cs)}
   <select id="csort">${[['feas', 'AF/RF expiry'], ['recent', 'Recent'], ['oldest', 'Oldest'], ['stage', 'Longest in stage'], ['name', 'Name A–Z'], ['kw', 'Capacity']].map(([v, t]) => `<option value="${v}" ${CUF.sort === v ? 'selected' : ''}>${t}</option>`).join('')}</select>
  </div>
   <div class="cchips"><div class="cchs" id="cchs" role="group" aria-label="Quick filters"></div><button type="button" class="btn sec cdense" id="cdense" aria-pressed="${dense}" title="Shorter rows, more customers on the screen" aria-label="Compact"><i class="i i-menu"></i><span class="cuw"> Compact</span></button></div></div>
   <div class="card tw fitbox u-p0"><table id="ctb" class="ctb2${dense ? ' dense' : ''}" data-min="680"></table></div>`;
  const ic = (a, i, t) => `<button class="ib" data-a="${a}" title="${t}" aria-label="${t}"><i class="i i-${i}"></i></button>`;
  /* quick filters with their counts: over the customers the search, Me / All and owner leave (the status choice narrows the list further) */
  const CHIPS = [['', 'All', ''], ['exp', 'Expiring soon', 'Feasibility expired, or ' + RULE('feas_alert_days') + ' days or less left'], ['slow', 'Slow stage', 'More than ' + RULE('slow_days') + ' days in the same stage'], ['fee', 'KSEB fee pending', 'Waiting for the KSEB feasibility or registration fee to be paid'], ['nocno', 'No consumer no.', 'The KSEB consumer number is missing'], ['new', 'New', 'No project started yet']];
  const chips = (base, X) => { const h = CHIPS.map(([k, t, tip]) => { const n = k ? base.filter(c => CUL.F[k](c, X)).length : base.length, on = (CUF.f || '') === k;
      return `<button type="button" class="cch${on ? ' on' : ''}${n && (k === 'exp' || k === 'slow') ? ' r' : ''}" data-cf="${k}" aria-pressed="${on}"${tip ? ` title="${esc(tip)}"` : ''}>${t} <em>${n}</em></button>`; }).join(''), el = $('#cchs'); if (el && el._h !== h) { el._h = h; el.innerHTML = h; } };
  let onScreen = 0; // rows on screen; a refresh (resize, discussion update) keeps at least this many
  const draw = reset => {
    const t = CUF.q.toLowerCase();
    const X = { feas: FEASX.map, warn: RULE('feas_alert_days'), slow: RULE('slow_days'), now: Date.now() };
    const base = cs.filter(c => (CUF.own !== 'me' || OWN.mine.customers(c, ME)) && custOwnMatch(c, CUF.ow) && (!t || [c.name, c.phone, c.alt_phone, c.alt_phone2, c.consumer_no, c.district, c.address, c.email].join(' ').toLowerCase().includes(t)));
    chips(base, X);
    const rows = base.filter(c => (!CUF.st || c.status === CUF.st) && (!CUF.f || CUL.F[CUF.f](c, X)))
      .sort((a, b) => CUF.sort === 'name' ? a.name.localeCompare(b.name) : CUF.sort === 'kw' ? (b.kw || 0) - (a.kw || 0) : CUF.sort === 'stage' ? (CUL.inStage(b, X.now) ?? -1) - (CUL.inStage(a, X.now) ?? -1) : CUF.sort === 'oldest' ? (a.created > b.created ? 1 : -1) : (a.created < b.created ? 1 : -1))
      .sort((a, b) => CUF.sort === 'feas' ? FEASX.order(FEASX.map, a.id) - FEASX.order(FEASX.map, b.id) : 0) /* stable: the rest stay newest first */
      .sort((a, b) => CUF.sort === 'feas' || CUF.sort === 'stage' ? 0 : discRank(b.id) - discRank(a.id) || (DISC.sum[a.id] && DISC.sum[b.id] ? String(DISC.sum[b.id].last_at).localeCompare(String(DISC.sum[a.id].last_at)) : 0)); // live discussions first
    const nLive = rows.filter(c => DISC.sum[c.id]).length; $('#ccount').innerHTML = rows.length + (rows.length < cs.length ? ' of ' + cs.length : '') + (cs.length === 1 ? ' customer' : ' customers') + (nLive ? ` · <span class="xdlive"><span class="xddot"></span>${nLive} live<span class="cuw"> discussion${nLive === 1 ? '' : 's'}</span></span>` : '');
    const W = ($('#ctb').parentElement || {}).clientWidth || 1200;
    // Fit to the window: the least important columns go first; the district is under the name, and so is the consumer no. when its column goes.
    let COLS = [['name', 'Name', 0], ['status', 'Status', 226], ['days', 'In this stage', 112], ['afrf', 'AF/RF', 146], ['cno', 'Consumer no.', 134], ['phone', 'Phone', 132], ['kw', 'Capacity', 88], ['by', 'Owner', 116], ['date', 'Added on', 96]];
    const actW = 2 * IBW() + (TOUCH() ? 14 : 24), need = () => COLS.reduce((s, c) => s + c[2], 0) + actW + 190, has = k => COLS.some(x => x[0] === k);
    if (W < 680) COLS = COLS.filter(c => c[0] !== 'date'); // phones: card view has room for the key details (owner included)
    else for (const k of ['date', 'kw', 'by', 'cno', 'phone']) { if (need() <= W) break; COLS = COLS.filter(c => c[0] !== k); } /* Owner outlasts Date: Me / All needs it */
    const none = '<span class="mut">—</span>', add = (a, t) => w ? `<button type="button" class="cadd" data-a="${a}">+ ${t}</button>` : none;
    const cell = (k, c) => ({ name: () => { const cno = !has('cno') && c.consumer_no ? `<span class="mono">${esc(c.consumer_no)}</span>` : '';
        return `<td class="cnm"><b class="clip"${CUL.nice(c.name) === c.name ? '' : ` title="Saved as: ${esc(c.name)}"`}>${esc(CUL.nice(c.name))}</b><small class="csub">${[esc(c.district) || 'No district', cno].filter(Boolean).join(' · ')}</small></td>`; },
      /* the status opens the project's Progress (click a step there to change it); no project yet = Start a project */
      status: () => `<td><button type="button" class="pill stbtn cst ${c.status === 'New' ? '' : PIPE ? stepCls(c.status) : STC[c.status] || ''}" data-a="pj" title="${c.project_id ? 'Change status: open the project progress' : 'Start a project to set the status'}">${esc(c.status)}</button></td>`,
      days: () => { const d = CUL.inStage(c, X.now); return `<td>${d == null ? none : `<span class="${d > X.slow ? 'cslow' : ''}" title="${esc(c.project_id ? 'In “' + c.status + '” since ' + CUL.day(c.stage_since) : 'Added ' + CUL.day(c.created) + ', no project yet')}${d > X.slow ? `. Slow: more than ${X.slow} days` : ''}">${d ? d + ' day' + (d === 1 ? '' : 's') : 'Today'}</span>`}</td>`; },
      afrf: () => `<td class="fxtd">${feasCol(c.id, CUL.unpaid(c, X))}</td>`,
      cno: () => c.consumer_no ? `<td class="mono">${esc(c.consumer_no)}</td>` : `<td>${add('cno', 'Add number')}</td>`,
      phone: () => `<td>${c.phone ? `<a href="tel:${esc(c.phone)}" class="tel"><i class="i i-phone"></i> ${esc(c.phone)}</a>` : none}</td>`, kw: () => `<td>${+c.kw ? c.kw + ' kWp' : add('kw', 'Add')}</td>`,
      by: () => `<td title="${esc((c.owner_name ? 'Owner: ' + c.owner_name : 'No owner') + (c.added_by ? ' · added by ' + c.added_by : ''))}">${+c.owner_id ? `<span class="own${+c.owner_id === +ME.id ? ' me' : ''}"><i class="i i-user"></i><span class="clip">${esc(ownLabel(c.owner_id, c.owner_name))}</span></span>` : none}</td>`, date: () => `<td class="mut" title="Added to the CRM on ${esc(dt(c.created))}">${CUL.day(c.created)}</td>` })[k]();
    const rowHtml = c => `<tr class="row ${DISC.sum[c.id] ? 'live' : ''}" data-id="${c.id}">${COLS.map(k => cell(k[0], c)).join('')}
        <td class="cact">${discBtn(c.id)}${ic('more', 'dots', 'Edit, project, documents and more')}</td></tr>`;
    const tb = $('#ctb'); let n = Math.min(rows.length, Math.max(LAZY_FIRST, reset === true ? 0 : onScreen));
    tb.innerHTML = `<colgroup>${COLS.map(c => `<col${c[2] ? ` style="width:${c[2]}px"` : ''}>`).join('')}<col style="width:${actW}px"></colgroup>
      <thead><tr>${COLS.map(c => `<th>${c[1]}</th>`).join('')}<th class="right" aria-label="Actions"></th></tr></thead><tbody>
      ${rows.slice(0, n).map(rowHtml).join('') || `<tr><td colspan="${COLS.length + 1}" class="mut">No customers match</td></tr>`}</tbody>`;
    if (reset === true && tb.parentElement) tb.parentElement.scrollTop = 0; // new sort / filter / search starts at the top
    const byId = new Map(rows.map(c => [String(c.id), c])); // O(1) lookup per row
    const bind = trs => trs.forEach(tr => {
      const c = byId.get(tr.dataset.id); if (!c) return;
      feasHover(tr, c);
      tr.onclick = e => { if (!e.target.closest('a,button')) location.hash = '#/customers/' + c.id; };
      const run = async a => {
        if (a.startsWith('fadd-') || a.startsWith('fopen-')) return feeMenuRun(a, c);
        const proj = tab => { if (!c.project_id) { toast('No project yet — create one first', true); return; } TAB.proj = tab; location.hash = '#/projects/' + c.project_id; };
        if (a === 'cno' || a === 'kw') { PFT_OPEN = { id: c.id, key: a === 'kw' ? 'plant' : 'kseb', edit: true }; location.hash = '#/customers/' + c.id; }
        if (a === 'ed') { PFT_OPEN = { id: c.id, key: 'kseb', edit: true }; location.hash = '#/customers/' + c.id; }
        if (a === 'wa') waOpen({ name: c.name, phone: c.phone, customer_id: c.id });
        if (a === 'ds') discOpen(c.id);
        if (a === 'pj') { if (c.project_id) { TAB.proj = 'overview'; location.hash = '#/projects/' + c.project_id; } else if (canW('projects')) startModal({ customer_id: c.id }); else toast('No project yet', true); }
        if (a === 'qt') { sessionStorage.lead2quote = JSON.stringify({ customer_id: c.id, name: c.name }); location.hash = '#/quotes/new'; }
        if (a === 'pay') proj('overview'); if (a === 'kseb') proj('kseb'); if (a === 'sub') proj('subsidy');
        if (a === 'sv') svAddBox({ customer_id: c.id, name: c.name }); /* Site survey: first stage of the project */
        if (a === 'kdoc') location.hash = '#/kseb/' + c.id; /* KSEB documentation page, filled in for this customer */
        if (a === 'bdoc') location.hash = '#/bank/' + c.id; /* Bank documentation page (loan papers), filled in for this customer */
        if (a === 'mdoc') location.hash = '#/mnre/' + c.id; /* MNRE Agreement page, filled in for this customer */
        if (a === 'op') location.hash = '#/customers/' + c.id;
        if (a === 'sp') startModal({ customer_id: c.id });
        if (a === 'docs') { PFT = 'docs'; PFT_ID = c.id; location.hash = '#/customers/' + c.id; }
        if (a === 'tl') { PFT = 'overview'; PFT_ID = c.id; location.hash = '#/customers/' + c.id; }
        if (a === 'rv') revertToLead(c.id, c.name);
        if (a === 'own') { const r = await reassignBox('customers', c); if (r) { c.owner_id = r.owner_id; c.owner_name = r.owner_name; draw(); } }
      };
      $$('[data-a]', tr).forEach(b => b.onclick = e => { e.stopPropagation(); const a = b.dataset.a;
        if (a !== 'more') return run(a);
        const p = !!c.project_id;
        popMenu(b, [['ed', 'pencil', 'Edit customer', w], ['pj', 'project', p ? 'Open project' : 'Start a project', p || canW('projects')], ['docs', 'file', 'Documents', canR('files')], ['qt', 'receipt', 'New quotation', canW('quotes')], ['pay', 'card', 'Payments', p && canR('payments')], ['kseb', 'folder', 'KSEB documents', p], ['sv', 'pin', 'Add to site survey', canW('survey')], ['kdoc', 'clipboard', 'KSEB documentation', canR('checklist')], ['bdoc', 'bank', 'Bank documentation', canR('loans')], ['sub', 'sun', 'Subsidy', p], ['tl', 'clock', 'Timeline & profile', true], ['own', 'users', +c.owner_id ? 'Reassign owner' : 'Set owner', w && OWN.canReassign(c.owner_id, ME)], ['rv', 'undo', 'Revert to lead', w && canW('leads') && !BA()]].filter(x => x[3]).map(x => x.slice(0, 3)).concat(feeMenuItems(c.id)), run);
      });
    });
    bind([...tb.tBodies[0].rows]); onScreen = n;
    lazyMore(tb, step => { const body = tb.tBodies[0], from = body.rows.length, next = rows.slice(n, n + step);
      body.insertAdjacentHTML('beforeend', next.map(rowHtml).join('')); bind([...body.rows].slice(from)); n += next.length; onScreen = n; return n < rows.length; }, n < rows.length);
  };
  const drawSoon = debounce(() => draw(true), 120);
  $('#cq').oninput = e => { CUF.q = e.target.value; drawSoon(); };
  $('#cst').onchange = e => { CUF.st = e.target.value; draw(true); }; $('#csort').onchange = e => { CUF.sort = e.target.value; draw(true); };
  if ($('#cown')) $('#cown').onchange = e => { CUF.ow = e.target.value; draw(true); };
  ownBind($('.cbar'), 'customers', v => { CUF.own = v; draw(true); });
  $('#cref').onclick = () => route();
  $('#cchs').onclick = e => { const b = e.target.closest('[data-cf]'); if (!b) return; CUF.f = CUF.f === b.dataset.cf ? '' : b.dataset.cf; draw(true); };
  $('#cdense').onclick = e => { dense = !dense; try { localStorage.custDense = dense ? '1' : '0'; } catch (x) { } e.currentTarget.setAttribute('aria-pressed', dense); $('#ctb').classList.toggle('dense', dense); };
  $('#cmore').onclick = e => { e.stopPropagation(); popMenu(e.currentTarget, [$('#cconv') && !$('#cconv').offsetParent ? ['conv', 'userplus', 'Convert lead'] : null, ME.role === 'admin' ? ['imp', 'upload', 'Import customers'] : null, canExport() ? ['ex', 'download', 'Export to CSV'] : null, matchMedia('(hover: hover)').matches ? ['hov', hoverOn() ? 'check' : 'eye', 'Hover info: ' + (hoverOn() ? 'on' : 'off')] : null], a => {
    if (a === 'conv') convertLeadModal();
    if (a === 'imp') custImport(() => route());
    if (a === 'ex') csvDownload('customers-' + today() + '.csv', ['name', 'phone', 'email', 'address', 'district', 'consumer_no', 'kseb_section', 'sanctioned_load', 'roof_type', 'gst_no', 'status', 'kw', 'owner_name', 'added_by', 'created', 'notes'], cs);
    if (a === 'hov') { const on = !hoverOn(); try { localStorage.custHover = on ? '1' : '0'; } catch (x) { } if (FH) FH.classList.remove('on'); toast('Hover info ' + (on ? 'on' : 'off')); } }); };
  if (ME.role !== 'admin' && !canExport() && !matchMedia('(hover: hover)').matches) $('#cconv') ? $('#cmore').classList.add('cuonly') : $('#cmore').remove(); /* nothing to put in it (cuonly: only Convert lead, where that has no button of its own) */
  if ($('#cconv')) $('#cconv').onclick = convertLeadModal;
  if ($('#cnew')) $('#cnew').onclick = () => customerModal(0);
  draw(); DISC.redraw = draw;
  if (!window._custRz) { window._custRz = 1; let tm; addEventListener('resize', () => { clearTimeout(tm); tm = setTimeout(() => { if (/^#\/customers\/?$/.test(location.hash) && DISC.redraw) DISC.redraw(); }, 150); }); }
}
/* New customer: only what is needed to start; the rest is filled on the profile pages (1 · KSEB connection ...) */
const CF = [{ k: 'name', l: 'Consumer name (as on the KSEB bill)' }, { k: 'phone', l: 'Phone', t: 'tel' }, { k: 'lead_type', l: 'Lead type', opts: LT_OPTS }, { k: 'consumer_no', l: 'KSEB consumer no.' }, { k: 'address', l: 'Address', full: 1 }, { k: 'district', l: 'District', d: 'Thiruvananthapuram' }];
function customerModal(id, c = {}) {
  /* Meta only comes from a lead: a customer added here is Own lead or Office */
  const cf = CF.filter(f => !(f.k === 'lead_type' && BA())).map(f => f.k === 'lead_type' ? { ...f, opts: LT_OPTS.filter(o => o[0] !== 'meta') } : f);
  const m = modal(`<h2 class="u-mt0">New customer</h2><div class="two">${cf.map(f => fld(f, c)).join('')}</div>${id || !modOn('referral') ? '' : '<label>Referred by</label><div id="crefby"></div>'}<label>Notes</label><textarea data-k="notes" rows="2">${esc(c.notes || '')}</textarea>${id ? '' : onbHtml()}
   <div class="bar u-mt14"><button class="btn" id="sv">Save</button><button class="btn sec" id="cx">Close</button></div>`);
  $('#cx', m).onclick = () => m.remove(); if (!id) onbBind(m);
  phoneSameWatch(m, { mod: 'customers', customer: id || 0 });
  const lt = $('[data-k="lead_type"]', m);
  const rfh = $('#crefby', m) && typeof refField === 'function' ? refField($('#crefby', m), { customer_id: 0, referrer: null, can: true, who: 'this customer' }) : null; /* "Referred by" (app66.js): sent with the save */
  $('#sv', m).onclick = async () => { const o = { ...c, id, ...collect(m) }; if (!o.name) return sayBad('Name required'); if (BA()) o.lead_type = 'own';
    if (!o.lead_type) { if (lt) lt.focus(); return sayBad('Choose the lead type: Own lead or Office'); }
    /* a new customer goes with the approved quotation and the plant cost, in one request */
    delete o.referrer; delete o.referrer_id; if (!id && rfh && rfh.id()) { o.referrer_id = rfh.id(); o.referrer_phone = rfh.phone(); }
    let body = o; if (!id) { delete o.id; body = onbForm(m, o); if (!body) return; }
    const b = $('#sv', m); b.disabled = true;
    try { const r = await api('customers', 'save', body); if (r.referrer_error) sayBad('The customer is saved, but “Referred by” was not set: ' + r.referrer_error); m.remove(); location.hash = '#/customers/' + r.id; } catch (x) { b.disabled = false; } };
}
// Customer → back to Leads. If a project or documents exist, list what will be deleted and ask to type REVERT.
async function revertToLead(id, name, parent) {
  const why = await askText(`Revert "${name || 'this customer'}" back to Leads?\n\nThe lead is reopened (or created). Quotes, notes, WhatsApp log and team discussions move to the lead.\n\nReason (optional):`, '');
  if (why === null) return;
  const done = r => { if (parent) parent.remove(); toast(r.reopened ? 'Reverted — the original lead is reopened' : 'Reverted — a new lead was created'); location.hash = '#/leads'; };
  const r = await api('customers', 'revert', { id, reason: why });
  if (!r.confirm) return done(r);
  const list = [...r.projects.map(p => `<li><b>Project</b> ${esc(p.title || 'Solar project')}${p.kw ? ' · ' + p.kw + ' kW' : ''} — status <b>${esc(p.stage || '')}</b>, all steps, checklist and receipts</li>`),
    r.payments ? `<li><b>${r.payments} payment record${r.payments === 1 ? '' : 's'}</b>${r.paid != null ? ' (' + inr(r.paid) + ')' : ''}</li>` : '',
    r.docs ? `<li><b>${r.docs} uploaded document${r.docs === 1 ? '' : 's'}</b> (KSEB papers, receipts, photos…)</li>` : ''].join('');
  const m = modal(`<div class="rvw"><div class="rvh"><span class="rvi"><i class="i i-alert"></i></span><div><h2>Delete and revert to lead?</h2><small>${esc(r.name)}</small></div></div>
    <p>Reverting will <b>permanently delete</b>:</p><ul class="rvl">${list}</ul>
    <p class="mut u-fs13">This cannot be undone. Download anything you need first. Quotes, notes, WhatsApp log and discussions are kept on the lead.${r.payments && ME.role !== 'admin' ? '<br><b style="color:#c4271f">Only an admin can revert a customer with payments.</b>' : ''}</p>
    <label>Type <b>REVERT</b> to confirm</label><input id="rvc" autocomplete="off" placeholder="REVERT">
    <div class="bar u-mt14"><button class="btn sec" id="rvx">Cancel</button><span class="sp"></span><button class="btn bad" id="rvgo" disabled>Delete & revert to lead</button></div></div>`);
  m.classList.add('rvmod');
  $('#rvx', m).onclick = () => m.remove();
  $('#rvc', m).oninput = e => $('#rvgo', m).disabled = e.target.value.trim().toUpperCase() !== 'REVERT';
  $('#rvc', m).focus();
  $('#rvgo', m).onclick = async () => { const b = $('#rvgo', m); b.disabled = true; b.textContent = 'Reverting…';
    try { const r2 = await api('customers', 'revert', { id, reason: why, confirm: 1 }); m.remove(); done(r2); } catch (e) { b.disabled = false; b.textContent = 'Delete & revert to lead'; } };
}
// pgCustomer (profile page) lives in app11.js

// ---------- Projects ----------
async function projectModal(id, p = {}) {
  const cs = await list('customers');
  const F = [{ k: 'customer_id', l: 'Customer', opts: opt(cs.map(c => [c.id, c.name]), '— select —'), full: 1 }, { k: 'title', l: 'Project title', d: p.title || '3 kW rooftop solar', full: 1 }, { k: 'kw', l: 'System size (kW)', t: 'number' }, { k: 'loan', l: 'Loan taken?', opts: [['', 'Not decided'], 'Yes', 'No'] },
    { k: 'panel', l: 'Panels', d: 'ReNew 550 Wp M10 Bifacial' }, { k: 'inverter', l: 'Inverter' }, ...(FIN() ? [{ k: 'cost', l: 'Project value (₹)', t: 'number' }] : []), { k: 'engineer', l: 'Site engineer' }, { k: 'start', l: 'Start date', t: 'date' }, { k: 'end', l: 'Completion date', t: 'date' }];
  const m = modal(`<h2 class="u-mt0">${id ? 'Edit' : 'New'} project</h2><div class="two">${F.map(f => fld(f, p)).join('')}</div><label>Notes</label><textarea data-k="notes" rows="2">${esc(p.notes || '')}</textarea>
   <div class="bar u-mt14"><button class="btn" id="sv">Save</button><button class="btn sec" id="cx">Close</button></div>`);
  $('#cx', m).onclick = () => m.remove();
  if (!id) { /* a new project: the capacity already held for the customer is filled in */ const cu = $('[data-k="customer_id"]', m), kw = $('[data-k="kw"]', m), fillKw = () => { const c = cs.find(x => x.id == cu.value); if (c && +c.kw > 0 && (!kw.value || kw.dataset.auto)) { kw.value = c.kw; kw.dataset.auto = '1'; } }; if (cu && kw) { cu.addEventListener('change', fillKw); kw.addEventListener('input', () => { delete kw.dataset.auto; }); fillKw(); } }
  $('#sv', m).onclick = async () => { const o = { ...p, ...collect(m) }; if (id) o.id = id; if (!o.customer_id) return sayBad('Select a customer'); const r = await api('projects', 'save', o); m.remove(); location.hash = '#/projects/' + r.id; route(); };
}
function subsidyCalc(kw) { const r = S.subsidy_rates; kw = Math.max(0, +kw || 0); return Math.min(r.cap, Math.min(kw, 2) * r.per_kw_first2 + Math.max(0, Math.min(kw, 3) - 2) * r.third_kw); }
async function pgProject(id) {
  const p = await api('projects', 'get', undefined, '&id=' + id);
  const w = canW('projects'), wc = canW('checklist');
  const paid = p.payments.reduce((a, x) => a + x.amount, 0);
  const tabs = [['overview', FIN() ? 'Overview & payments' : 'Overview'], ['subsidy', 'Subsidy'], ['kseb', 'KSEB documents'], ...(canR('files') ? [['files', 'Files']] : []), ['amc', modOn('svc_amc') ? 'AMC & service' : 'Service']];
  const draw = () => {
    const t = TAB.proj || 'overview';
    let body = '';
    if (t === 'overview') body = `<div class="grid cols2"><div class="card"><h3>Details</h3><p class="mut u-m0">Panels: ${esc(p.panel)}<br>Inverter: ${esc(p.inverter)}<br>Engineer: ${esc(p.engineer) || '—'}<br>Start: ${esc(p.start) || '—'} · Completion: ${esc(p.end) || '—'}<br>${esc(p.notes)}</p>${p.survey ? `<p style="margin:10px 0 0"><a href="#/survey/${+p.survey.id}"><i class="i i-pin"></i> Site survey</a> ${pill(p.survey.status, { 'To visit': 'y', 'In progress': 'b', Done: 'g' }[p.survey.status])} <span class="mut">${p.survey.assigned_name ? '· ' + esc(p.survey.assigned_name) : ''}${p.survey.visit_date && p.survey.status !== 'Done' && p.survey.status !== 'Skipped' ? ' · visit ' + dmy(p.survey.visit_date) : ''}</span></p>` : ''}</div>
      ${!FIN() ? '<div class="card"><h3>Payments</h3><p class="mut">Finance details are hidden for your role.</p></div>' : ''}${FIN() ? prPayBox(p) : ''}</div>
      ${canR('tasks') ? '<div class="card u-mt12" id="ptsk"></div>' : ''}<div class="u-mt12">${noteBox('projects', id, p.notes_log)}</div>`;
    if (t === 'subsidy') body = `<div class="card"><h3>PM Surya Ghar subsidy</h3><div class="two">
      <div><label>Application no.</label><input id="sa" value="${esc(p.application_no)}" ${w ? '' : 'disabled'}></div><div><label>Status</label><div class="sdy-pick">${typeof SUBSIDY !== 'undefined' && SUBSIDY.CLS[p.subsidy_status] ? pill(p.subsidy_status, SUBSIDY.cls(p.subsidy_status)) + (canR('checklist') ? `<a href="#/subsidy/${p.customer_id}">Open in Subsidy</a>` : '') : '<span class="mut">Not on the subsidy list</span>' + (canR('checklist') ? '<a href="#/subsidy">Subsidy list</a>' : '')}</div></div>
      <div><label>Subsidy amount (₹) — estimate for ${p.kw} kW: ${inr(subsidyCalc(p.kw))}</label><input id="sm" type="number" value="${p.subsidy_amount || ''}" ${w ? '' : 'disabled'}></div>${w ? '<div style="align-self:end"><button class="btn" id="ssv">Save subsidy details</button></div>' : ''}</div></div>
      <div class="card u-mt12"><h3>Subsidy steps</h3>${checklistHtml('subsidy', p.checklist_subsidy, p.files, wc)}</div>`;
    if (t === 'amc') body = '<div id="amcbox"></div>';
    if (t === 'kseb') body = typeof ksebDocsTab === 'function' ? ksebDocsTab(p, wc) : `<div class="card"><h3>KSEB documentation</h3>${checklistHtml('kseb', p.checklist_kseb, p.files, wc)}</div>`;
    if (t === 'files') body = `<div class="card"><h3>All files ${canW('files') ? '<button class="btn sm" id="up" style="float:right">Upload</button>' : ''}</h3>${p.files.map(f => `<div class="act">${fileLink(f)}${f.item ? '<br><small>' + esc(f.kind) + ': ' + esc(f.item) + '</small>' : ''} ${canW('files') ? `<a href="#" data-df="${f.id}"><i class="i i-x"></i></a>` : ''}</div>`).join('') || '<p class="mut">No files</p>'}</div>`;
    $('#pb').innerHTML = tabsBar('proj', tabs, 'overview') + body; bindTabs('proj', draw); bindPB(); if ($('#amcbox')) amcTab(p, $('#amcbox'));
    if ($('#ptsk') && typeof tskLinkBox === 'function') tskLinkBox($('#ptsk'), { project_id: id }, (p.title || 'Project') + (p.customer && p.customer.name ? ' · ' + p.customer.name : '')); /* its open tasks (app64.js) */
  };
  const bindPB = () => {
    if (FIN() && $('#prpay')) prPayBind(p, () => route()); /* payments and the balance (app33.js) */
    $$('[data-df]').forEach(a => a.onclick = async e => { e.preventDefault(); if (await ask('Delete this file?')) { await api('files', 'delete', { id: +a.dataset.df }); route(); } });
    if ($('#up')) $('#up').onclick = async () => { if (await upload({ project_id: id, kind: 'general' })) route(); };
    if ($('#ssv')) $('#ssv').onclick = async () => { await api('projects', 'save', { ...p, application_no: $('#sa').value, subsidy_amount: $('#sm').value }); route(); };
    bindChecklist(id, p); if (typeof ksebDocsBind === 'function') ksebDocsBind(p); bindNote('projects', id, route);
  };
  $('#main').innerHTML = `<p class="u-m0_0_8 mut">Customer: <a href="#/customers/${p.customer_id}">${esc(p.customer?.name || '')}</a></p>
   <div class="card"><div class="bar u-m0"><h2 style="margin:0;margin-right:auto">${esc(p.title)}${new RegExp('\\b' + String(p.kw).replace('.', '\\.') + '\\s*kw\\b', 'i').test(p.title || '') ? '' : ` <span class="mut" style="font-size:14px">${p.kw} kW</span>`}</h2>
   ${canR('accounts') ? `<a class="btn sec" href="#/accounts/cost/${id}"><i class="i i-coin"></i> Project cost</a>` : ''}${w ? `<button class="btn sec" id="ed">Edit</button><button class="btn bad" id="dl">Delete</button>` : pill(p.stage)}</div></div><div id="pstp" class="u-mt12"></div><div id="pb" class="u-mt12"></div>`;
  renderStepper(p, $('#pstp'));
  if ($('#ed')) $('#ed').onclick = () => projectModal(id, p);
  if ($('#dl')) $('#dl').onclick = async () => { if (await ask('Delete this project with its payments, checklists and files?')) { await api('projects', 'delete', { id }); location.hash = '#/projects'; } };
  draw();
}
function checklistHtml(kind, items, files, wc) {
  const done = items.filter(i => i.status === 'Approved' || i.status === 'NA').length;
  return `<div class="bar"><div class="prog u-fx1"><i style="width:${items.length ? done / items.length * 100 : 0}%"></i></div><b>${done}/${items.length}</b></div>` + items.map((i, n) => {
    const fs = files.filter(f => f.kind === kind && f.item === i.item);
    return `<div class="chk" data-kind="${kind}" data-n="${n}"><div>${esc(i.item)}${fs.map(f => '<br>' + fileLink(f)).join('')}</div>
     <select data-f="status" ${wc ? '' : 'disabled'}>${['Pending', 'Submitted', 'Approved', 'NA'].map(s => `<option ${i.status === s ? 'selected' : ''}>${s}</option>`).join('')}</select>
     <input type="date" data-f="date" value="${esc(i.date)}" ${wc ? '' : 'disabled'}><input data-f="notes" placeholder="Notes" value="${esc(i.notes)}" ${wc ? '' : 'disabled'}>
     ${canW('files') ? `<button class="btn sec sm" data-up="${kind}|${n}"><i class="i i-clip"></i> Upload</button>` : '<span></span>'}</div>`;
  }).join('') + otherChkFiles(kind, items, files);
}
/* files uploaded against a checklist item that is no longer on the list (the list was changed in Settings) */
function otherChkFiles(kind, items, files) {
  const fs = files.filter(f => f.kind === kind && !items.some(i => i.item === f.item));
  return fs.length ? `<div class="chk-other"><b>Other ${kind === 'kseb' ? 'KSEB' : 'subsidy'} files</b><small class="mut"> · uploaded for items no longer on the checklist</small>${fs.map(f => `<div>${esc(f.item || '—')}: ${fileLink(f)}</div>`).join('')}</div>` : '';
}
function bindChecklist(pid, p) {
  $$('.chk').forEach(row => {
    const items = row.dataset.kind === 'kseb' ? p.checklist_kseb : p.checklist_subsidy, it = items[row.dataset.n];
    const save = async () => { const o = { project_id: pid, kind: row.dataset.kind, item: it.item }; $$('[data-f]', row).forEach(e => o[e.dataset.f] = e.value); if (o.status !== 'Pending' && !o.date) o.date = today(); await api('checklist', 'save', o); route(); };
    $$('select[data-f],input[type=date]', row).forEach(e => e.onchange = save); const nt = $('input[data-f=notes]', row); if (nt) nt.onchange = save;
    const up = $('[data-up]', row); if (up) up.onclick = async () => { if (await upload({ project_id: pid, kind: row.dataset.kind, item: it.item })) route(); };
  });
}

/* Leads > Remark > history: every remark this lead has had, newest first, with who wrote it and when (table lead_remarks). */
async function remarkHist(l) {
  const m = modal(`<div class="bar u-m0_0_4"><h3 class="u-m0">Remark history</h3><span class="sp"></span><button class="ib" id="rmhx" title="Close"><i class="i i-x"></i></button></div><div class="mut" style="margin-bottom:12px">${esc(l.name || 'Lead')}${l.phone ? ' · ' + esc(l.phone) : ''}</div><div id="rmhl"><p class="mut">Loading…</p></div>`);
  $('#rmhx', m).onclick = () => m.remove();
  let R; try { R = (await api('leads', 'remarks', undefined, '&id=' + l.id)).rows; } catch (e) { m.remove(); return; }
  const when = c => { const d = new Date(String(c).replace(' ', 'T') + 'Z'); return isNaN(d) ? esc(c) : d.toLocaleString('en-IN', { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' }); };
  $('#rmhl', m).innerHTML = R.length ? `<div class="rmh-l">${R.map((r, i) => `<div class="rmh-r${i ? '' : ' now'}"><span class="rmh-d"></span><div class="rmh-t">${r.text ? esc(r.text) : '<i class="mut">Remark removed</i>'}</div>
     <small class="mut">${+r.old ? 'Written before history was kept' : esc(r.user || 'Unknown')} · ${when(r.created)}${i ? '' : ' · current'}</small></div>`).join('')}</div>`
    : '<p class="mut u-m0">No remarks yet. Each remark saved from now on is listed here with the person and the time.</p>';
}

/* Android app: the CRM could not be reached (no network) */
function appOffline() { app.innerHTML = '<div class="lg"><div class="lg-card u-tacenter"><img src="assets/logo.png" alt="Jasper" class="lg-logo"><h2>No connection</h2><p class="lg-sub">The CRM could not be reached. Check the internet and try again.</p><button class="btn lg-go" id="aprt" type="button">Try again</button></div></div>'; document.getElementById('aprt').onclick = () => location.reload(); }

/* ---- Android app: helpers the app's own buttons use ---- */
/* Phones (and the Android app): a list's filters fold behind one "Filters (n)" button; n = filters that are on. Open / closed is
   remembered per list for this browser tab. On a computer the button is hidden and the filters always show (app2.css .pflt). */
const fltOpen = k => { try { return sessionStorage['flt_' + k] === '1'; } catch (e) { return false; } };
const fltBtn = (n, id) => `<button class="btn sec apflt pflt${n ? ' has' : ''}" id="${id}" type="button" aria-expanded="false"><i class="i i-menu"></i> Filters${n ? ` <b class="pfltn">${n}</b>` : ''}</button>`;
/* the count follows a changed filter right away (a filter is "on" when it is not on its first choice) */
document.addEventListener('change', e => { const bar = e.target.closest && e.target.closest('.fltbar'), b = bar && $('.pflt', bar); if (!b || e.target.tagName !== 'SELECT') return;
  const n = $$(':scope>select', bar).filter(x => x.selectedIndex > 0).length; b.classList.toggle('has', n > 0); b.innerHTML = `<i class="i i-menu"></i> Filters${n ? ` <b class="pfltn">${n}</b>` : ''}`; });
document.addEventListener('click', e => { const b = e.target.closest && e.target.closest('.pflt'); if (!b) return;
  const bar = b.closest('.fltbar'), on = !bar.classList.contains('fopen'); bar.classList.toggle('fopen', on); b.setAttribute('aria-expanded', on); try { sessionStorage['flt_' + bar.dataset.fk] = on ? '1' : '0'; } catch (x) { } });
/* The phone's Back button (called by the app): closes what is open on top - a window, a menu, the side menu - and says so.
   'no' = nothing was open, the app may leave the page. */
function appBack() {
  const q = s => document.querySelector(s);
  const top = [...document.querySelectorAll('.modal')].pop(); if (top) { top.remove(); return 'yes'; }
  for (const s of ['#lmenu', '#mtcm', '#clmpop', '#nlp']) { const m = q(s); if (m) { m.remove(); return 'yes'; } }
  for (const s of ['#bellp', '#acm', '#lcm']) { const m = q(s); if (m && !m.classList.contains('hide')) { m.classList.add('hide'); return 'yes'; } }
  const side = q('#side'); if (side && side.classList.contains('open')) { side.classList.remove('open'); document.body.classList.remove('drawer'); return 'yes'; }
  return 'no';
}
/* A tap on a lead's notification (called by the app): the lead's window opens once the CRM is ready. */
function appOpenLead(id, n = 0) {
  if (ME && typeof leadModal === 'function' && document.querySelector('#main')) { if (!document.querySelector('.modal')) leadModal(+id); return; }
  if (n < 60) setTimeout(() => appOpenLead(id, n + 1), 250);
}

/* Refresh with a show (owner's wish): the button's arrow spins, the list dims under a moving blue line and a "Refreshing…" pill
   for 2 seconds, then the page is read again from the server and the new list fades in with a note. */
const REFRESH_MS = 2000;
async function refreshShow(btn, what) {
  if (document.getElementById('rfpill')) return; /* already refreshing */
  const main = document.querySelector('#main'), box = main && main.querySelector('.fitbox');
  const pill = document.createElement('div'); pill.id = 'rfpill'; pill.className = 'rf-pill'; pill.setAttribute('role', 'status');
  pill.innerHTML = `<i class="i i-refresh"></i><span>Refreshing ${esc(String(what || '').toLowerCase())}…</span>`;
  document.body.appendChild(pill);
  if (btn) { btn.disabled = true; btn.classList.add('rf-on'); }
  if (box) box.classList.add('rf-dim');
  const here = location.hash;
  await new Promise(r => setTimeout(r, REFRESH_MS));
  try { if (location.hash === here) await route(); } finally { pill.remove(); }
  if (location.hash !== here) return;
  const nb = document.querySelector('#main .fitbox'); if (nb) { nb.classList.add('rf-in'); setTimeout(() => nb.classList.remove('rf-in'), 700); }
  const t = new Date().toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' });
  if (typeof toast === 'function') toast(`${what} updated · ${t}`);
}

/* Android app: pull the Leads page down from its top to refresh (the same show as the Refresh button). A hint follows the
   finger; letting go past the mark refreshes. Only when nothing is open on top and the page is at its very top. */
if (APPLITE) (() => {
  const NEED = 90; let y0 = 0, on = false, hint = null, far = false;
  const top = () => (window.scrollY || document.documentElement.scrollTop || 0) <= 0;
  const idle = () => /^#\/leads\/?$/.test(location.hash) && !document.querySelector('.modal,#lmenu,#rfpill') && !!document.querySelector('#lref');
  const end = () => { on = false; far = false; if (hint) { hint.remove(); hint = null; } };
  addEventListener('touchstart', e => { end(); if (e.touches.length === 1 && top() && idle() && !e.target.closest('input,textarea,select,.fitbox .qe')) { y0 = e.touches[0].clientY; on = true; } }, { passive: true });
  addEventListener('touchmove', e => { if (!on) return; const d = e.touches[0].clientY - y0;
    if (d < 0 || !top()) return end();
    if (d < 24) return;
    if (!hint) { hint = document.createElement('div'); hint.className = 'rf-pull'; hint.innerHTML = '<i class="i i-refresh"></i><span></span>'; document.body.appendChild(hint); }
    far = d >= NEED; hint.classList.toggle('go', far); hint.lastChild.textContent = far ? 'Release to refresh' : 'Pull down to refresh';
    hint.style.transform = `translate(-50%, ${Math.min(d, NEED + 30) * .5}px)`; hint.firstChild.style.transform = `rotate(${Math.min(d, NEED) * 3}deg)`; }, { passive: true });
  addEventListener('touchend', () => { const go = on && far; end(); if (go) refreshShow(document.querySelector('#lref'), 'Leads'); }, { passive: true });
  addEventListener('touchcancel', end, { passive: true });
})();

/* A tap on a team-discussion notification (called by the app): the discussion opens once the CRM is ready. kind = 'l' lead, 'c' customer. */
function appOpenDisc(kind, id, n = 0) {
  if (ME && typeof discOpen === 'function' && document.querySelector('#main')) { if (!document.querySelector('.modal')) discOpen(kind === 'c' ? { customer_id: +id } : { lead_id: +id }); return; }
  if (n < 60) setTimeout(() => appOpenDisc(kind, id, n + 1), 250);
}
/* ---- Android app: its version at the foot of the side menu, and "New version available" when the server has a newer APK ---- */
const appVerNum = v => String(v || '0').split('.').map(x => parseInt(x, 10) || 0);
const appVerNewer = (a, b) => { const x = appVerNum(a), y = appVerNum(b); for (let i = 0; i < Math.max(x.length, y.length); i++) { if ((x[i] || 0) !== (y[i] || 0)) return (x[i] || 0) > (y[i] || 0); } return false; };
const appVerNow = () => appCall('version') || '1.0';
const appVerUrl = () => new URL(APP_INFO.url || 'app/Jasper.apk', location.href).href;
function appVerHtml() {
  const v = appVerNow(), up = APP_INFO.latest && appVerNewer(APP_INFO.latest, v);
  return `<div class="apver"><div class="apver-v"><b>Jasper app</b><span>Version ${esc(v)}${up ? '' : ' · up to date'}</span></div>${up ? `<button type="button" class="apver-u" id="apvup"><i class="i i-download"></i><span>New version ${esc(APP_INFO.latest)} available<small>Tap to update</small></span></button>` : ''}</div>`;
}
function appVerBind() {
  const b = document.getElementById('apvup'); if (!b) return;
  /* from 1.4 the app hands the APK to the phone's browser, which downloads it; older apps cannot, so they are given the link */
  b.onclick = async () => { if (appVerNewer('1.4', appVerNow())) await askText('Copy this link and open it in Chrome to download the new version:', appVerUrl()); else location.href = appVerUrl(); };
  try { if (sessionStorage.apvSaid !== APP_INFO.latest) { sessionStorage.apvSaid = APP_INFO.latest; setTimeout(() => toast(`New version ${APP_INFO.latest} of the app is available. Open the menu to update.`), 2500); } } catch (e) { }
}
