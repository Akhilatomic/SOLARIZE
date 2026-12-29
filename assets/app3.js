// Meta leads: live feed, notifications (bell, dashboard panel, toast, sound), 30-minute auto sync,
// and a reminder every 15 minutes while new leads wait unattended (they turn Lost after 24 hours — lead_autolost() in api/claims.php)
let FEED = { leads: [], count: 0, state: {} }, KNOWN = null, FEEDTIMER = null, SYNCTIMER = null, REMINDTIMER = null, SOUND = true;
const REMIND_MS = () => RULE('lead_remind_min') * 60 * 1000; /* Settings › Rules */
try { SOUND = localStorage.metaSound !== '0'; } catch (e) { }
const agoStr = c => { const t = new Date(String(c).replace(' ', 'T') + 'Z').getTime(); const m = Math.max(0, Math.round((Date.now() - t) / 60000)); return m < 1 ? 'just now' : m < 60 ? m + ' min ago' : m < 1440 ? Math.round(m / 60) + ' h ago' : Math.round(m / 1440) + ' d ago'; };
const clock = ts => ts ? new Date(ts * 1000).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }) : '—';

function startMeta() {
  clearInterval(FEEDTIMER); clearInterval(SYNCTIMER); clearInterval(REMINDTIMER); KNOWN = null;
  if (!canR('leads')) return;
  refreshFeed(true);
  if (FRAME) { FEEDTIMER = setInterval(() => { if (!document.hidden) refreshFeed(); }, 45000); document.addEventListener('visibilitychange', () => { if (!document.hidden) refreshFeed(); }); return; } /* a menu tab only reads the feed; syncing, reminders and alerts belong to the outer window */
  autoSync();
  FEEDTIMER = setInterval(() => { if (!document.hidden) refreshFeed(); }, 45000);          // pick up new leads quickly
  SYNCTIMER = setInterval(autoSync, 30 * 60 * 1000);                                       // refresh from Meta every 30 minutes
  REMINDTIMER = setInterval(leadRemind, 60000);                                            // checks each minute; reminds every 15 minutes
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refreshFeed(); });
}
/* The automatic sync says nothing when it fails ("Meta is not connected yet", Meta down): nobody asked for it, and the note came back
   every half hour. The Meta Ads page shows the last error, and "Sync now" (manualSync) still reports its own result. */
async function autoSync() { try { const r = await fetch('api.php?m=meta&a=sync', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' }).then(x => x.json()); if (!r || r.error) return; } catch (e) { return; } refreshFeed(); }
async function manualSync(btn) {
  if (btn) { btn.disabled = true; btn.dataset.t = btn.innerHTML; btn.innerHTML = 'Syncing…'; }
  try {
    const r = await fetch('api.php?m=meta&a=sync', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ manual: true }) }).then(x => x.json());
    await refreshFeed();
    const msg = r.error ? 'Sync failed: ' + r.error : /running/i.test(r.skipped || '') ? 'Already checking for new leads. A new one will show here by itself.' : r.skipped ? 'Leads are up to date, checked a moment ago.' : r.new ? r.new + ' new lead' + (r.new > 1 ? 's' : '') + ' from Meta' : 'No new leads right now.';
    toast(msg, !!r.error, false, { key: 'sync' });
  } finally { if (btn) { btn.disabled = false; btn.innerHTML = btn.dataset.t; } if (location.hash.startsWith('#/ads')) renderMetaCard(); }
}
async function refreshFeed(first) {
  let f; try { f = await api('meta', 'feed'); } catch (e) { return; }
  const ids = new Set(f.leads.map(l => l.id));
  if (KNOWN === null) KNOWN = ids;
  else { const fresh = f.leads.filter(l => !KNOWN.has(l.id)); if (fresh.length) alertNew(fresh); ids.forEach(i => KNOWN.add(i)); }
  if (APPLITE && f.leads.length) appCall('seenLead', String(Math.max(...f.leads.map(l => +l.id || 0)))); /* Android app: shown here, so its background check does not announce them again */
  FEED = f; if (typeof navBadge === 'function') navBadge('leads', +f.count || 0, 'nbr', 'New leads waiting'); drawBell(); renderNewLeads(); if (location.hash.startsWith('#/ads') && $('#metasync')) renderMetaCard(true);
}
function leadBeep() { dropSound(false, .22); } /* a new lead: the same water drop, louder */
/* the last lead alert, shared by every open tab so a reminder comes once per 15 minutes, not once per tab */
const remindAt = () => { try { return +localStorage.leadRemindAt || 0; } catch (e) { return 0; } };
const remindMark = () => { try { localStorage.leadRemindAt = String(Date.now()); } catch (e) { } };
/* The pop-up for leads that just arrived: a card that drops in at the top of whatever page is open and stays until it is
   dismissed or one of its buttons is used. It does not cover the page or take the keyboard, so typing elsewhere is not
   interrupted. Leads that arrive while it is open are added to it. Rows and buttons are the same as on the dashboard card
   (nlRow / bindNl): Call, WhatsApp, Open, Mark contacted, or Claim for a lead not claimed yet. */
let NLP = [];
/* ---- One at a time (owner, 2026-12-25): what the CRM shows by itself (new lead, feasibility, service visit and site survey pop-ups, bell
   messages, leave requests) never lies on top of something else of that kind: the next one comes 1 minute after the last one is gone. Bell
   messages that come in meanwhile are shown together on one card. New leads go first. "Saved" and error notes are answers to a click and do
   not wait. popFree() = may something show now; popTake(el) = el is what shows now; popNote() = a bell message for the line. */
const POPQ = { GAP: 60000, last: 0, cur: null, q: [], t: 0 };
try { POPQ.last = +sessionStorage.popqLast || 0; } catch (e) { }
function popLook(now = Date.now()) { if (POPQ.cur && !POPQ.cur.isConnected) { POPQ.cur = null; POPQ.last = now; try { sessionStorage.popqLast = String(now); } catch (e) { } } }
function popFree(lead, now = Date.now()) { popLook(now); return !POPQ.cur && now - POPQ.last >= POPQ.GAP && (!!lead || !NLP.length); }
function popTake(el) { POPQ.cur = el || null; popStart(); }
function popStart() { if (!POPQ.t) POPQ.t = setInterval(popTick, 1000); }
/* text = the message; show() draws it alone; still() = false when it was read in the meantime; key = a newer one takes the place of the older */
function popNote(text, show, still, key) { if (key) POPQ.q = POPQ.q.filter(x => x.key !== key); POPQ.q.push({ text, show, still, key }); popStart(); popTick(); }
/* several waiting messages as one: the first three, and how many more */
const popJoin = l => `${l.length} new notifications\n` + l.slice(0, 3).map(x => '• ' + x.text).join('\n') + (l.length > 3 ? `\n+ ${l.length - 3} more in the bell` : '');
function popTick() {
  popLook(); if (document.hidden) return;
  if (NLP.length && !$('#nlp') && popFree(true)) { const on = new Map(FEED.leads.map(l => [l.id, l])); NLP = NLP.filter(l => on.has(l.id)).map(l => on.get(l.id)); /* claimed or attended while it waited: left out */
    if (NLP.length) { leadPopDraw(); leadBeep(); return; } }
  if (!POPQ.q.length || !popFree()) return;
  const l = POPQ.q.splice(0).filter(x => !x.still || x.still()); if (!l.length) return;
  if (l.length === 1) l[0].show(); else toast(popJoin(l), false, () => setTimeout(() => { const b = $('#bell'); if (b) b.click(); }), { kind: 'info' });
  popTake(toastBox().lastElementChild);
}
function leadPopClose() { const p = $('#nlp'); if (p) { p.classList.add('bye'); setTimeout(() => p.remove(), 220); } NLP = []; document.removeEventListener('keydown', leadPopKey); }
function leadPopKey(e) { if (e.key === 'Escape' && $('#nlp') && !$('.modal')) leadPopClose(); }
function leadPop(fresh) {
  const free = popFree(true);
  fresh.forEach(l => { if (!NLP.some(x => x.id === l.id)) NLP.unshift(l); });
  if ($('#nlp') || (free && !document.hidden)) leadPopDraw(); else popStart(); /* something else is showing: popTick() brings it */
}
function leadPopDraw() {
  const n = NLP.length, show = NLP.slice(0, 4); let p = $('#nlp');
  if (!p) { p = document.createElement('div'); p.id = 'nlp'; p.className = 'nlp'; p.setAttribute('role', 'alertdialog'); p.setAttribute('aria-live', 'assertive'); document.body.appendChild(p); document.addEventListener('keydown', leadPopKey); }
  else { p.classList.remove('again'); void p.offsetWidth; p.classList.add('again'); } /* already open: a small shake for the new arrival */
  p.setAttribute('aria-label', n === 1 ? 'New lead' : n + ' new leads');
  p.innerHTML = `<div class="nlp-g" aria-hidden="true"></div><div class="nlp-h"><span class="nlp-ping"><i class="i i-bell"></i></span><div class="nlp-t"><b>${n === 1 ? 'New lead just arrived' : n + ' new leads just arrived'}</b><small>The first to respond usually wins the customer</small></div><button type="button" class="nlp-x" id="nlpx" title="Dismiss (Esc)" aria-label="Dismiss"><i class="i i-x"></i></button></div>
    <div class="nlp-l">${show.map(nlRow).join('')}${n > show.length ? `<p class="nlp-m">+ ${n - show.length} more in Leads</p>` : ''}</div>
    <div class="nlp-f"><a class="btn sm" href="#/leads" id="nlpa">View all leads</a><button type="button" class="btn sec sm" id="nlpd">Dismiss</button></div>`;
  popTake(p); bindNl(p);
  $('#nlpx', p).onclick = $('#nlpd', p).onclick = leadPopClose; $('#nlpa', p).onclick = () => leadPopClose();
  /* using a lead's button answers the pop-up */
  p.onclick = e => { if (e.target.closest('[data-claim],[data-ack],[data-open],[data-done],[data-wa]')) setTimeout(leadPopClose, 0); };
}
function alertNew(fresh) {
  if (FRAME) return; /* menu tabs: the outer window shows the pop-up once */
  remindMark();
  if (document.body && $('#shell')) leadPop(fresh); else toast(fresh.length === 1 ? 'New lead: ' + fresh[0].name + (fresh[0].phone ? ' · ' + fresh[0].phone : '') : fresh.length + ' new leads from Meta', false, true);
  leadBeep();
  try { if ('Notification' in window && Notification.permission === 'granted') new Notification('New Meta lead', { body: fresh.map(l => l.name + (l.phone ? ' · ' + l.phone : '')).join('\n'), icon: 'assets/logo.png' }); } catch (e) { }
}
/* Owner's rule: while new leads this user can see are still unattended (not opened, called, marked contacted or edited),
   remind every 15 minutes — toast, sound and a desktop notification. Runs in hidden tabs too (that is when it matters). */
async function leadRemind() {
  if (Date.now() - remindAt() < REMIND_MS()) return;
  await refreshFeed();
  const n = FEED.count || 0; if (!n || Date.now() - remindAt() < REMIND_MS()) return; /* another tab may have reminded meanwhile */
  remindMark();
  const L = FEED.leads.slice(0, 3).map(l => l.name + (l.phone ? ' · ' + l.phone : ''));
  const head = n === 1 ? '1 new lead is waiting — not attended yet' : n + ' new leads are waiting — not attended yet';
  { const say = head + (L.length ? ': ' + L.join(', ') + (n > L.length ? '…' : '') : ''); popNote(say, () => { toast(say, false, true); leadBeep(); }, () => FEED.count > 0, 'leads'); }
  if (document.hidden) leadBeep();
  try {
    if ('Notification' in window && Notification.permission === 'granted') {
      const nt = new Notification('Leads waiting', { body: head + (L.length ? '\n' + L.join('\n') : '') + '\nUnattended leads turn Lost after ' + RULE('lead_lost_hours') + ' hours.', icon: 'assets/logo.png', tag: 'lead-remind', renotify: true });
      nt.onclick = () => { window.focus(); location.hash = '#/dashboard'; nt.close(); };
    }
  } catch (e) { }
}
/* The notes at the bottom right (owner 2026-12-24): dark glass like the new leads card, with a round sign (tick = done, bell = news, red = a problem),
   a close button and a line that shows the time left; pointing at a note keeps it open. The same note again does not pile up: the old one
   goes and the new one counts (x2). o.key = a newer note of the same thing takes the place of the older one; o.kind = 'ok' | 'info'.
   click = true: a click opens the dashboard; a function: a click does that. The newest is always the last in #toasts (discTyToast and discQsToast use that). */
function toastKind(msg, bad) {
  const m = String(msg == null ? '' : msg);
  return bad ? 'bad' : m.length < 90 && /\b(saved|added|updated|copied|changed|deleted|removed|restored|recorded|created|uploaded|downloaded|converted|accepted|enabled|emptied|claimed|marked|moved to|back online)\b/i.test(m) && !/\b(not|could not|cannot|unclaimed)\b/i.test(m) ? 'ok' : 'info';
}
function toastBox() { let box = $('#toasts'); if (!box) { box = document.createElement('div'); box.id = 'toasts'; box.setAttribute('aria-live', 'polite'); document.body.appendChild(box); } return box; }
function toastBye(t) { if (t.classList.contains('bye')) return; t.classList.add('bye'); setTimeout(() => t.remove(), 200); }
function toast(msg, bad, click, o = {}) {
  const box = toastBox(), kind = o.kind || toastKind(msg, bad), id = kind + '|' + msg, live = [...box.children].filter(x => !x.classList.contains('bye'));
  const same = live.find(x => x.dataset.m === id), n = same ? +same.dataset.n + 1 : 1, t = document.createElement('div');
  live.filter(x => x === same || (o.key && x.dataset.k === o.key)).forEach(x => x.remove());
  t.className = 'toast ' + kind; t.dataset.m = id; t.dataset.n = n; if (o.key) t.dataset.k = o.key;
  t.innerHTML = `<div class="tst-i"><i class="i i-${{ ok: 'check', bad: 'alert' }[kind] || 'bell'}"></i></div><span>${esc(msg)}</span>${n > 1 ? `<b class="tst-n">×${n}</b>` : ''}<button type="button" class="tst-x" title="Close" aria-label="Close"><i class="i i-x"></i></button><div class="tst-b"></div>`;
  if (click) { t.style.cursor = 'pointer'; t.onclick = () => { if (typeof click === 'function') click(); else location.hash = '#/dashboard'; t.remove(); }; }
  if (bad) t.setAttribute('role', 'alert');
  t.querySelector('.tst-x').addEventListener('click', e => { e.stopPropagation(); toastBye(t); });
  /* a long error stays long enough to read; "Saved" goes sooner */
  let left = bad ? Math.max(7000, Math.min(20000, String(msg).length * 90)) : kind === 'ok' ? 5000 : 9000, at = Date.now(), tm = 0;
  const run = () => { at = Date.now(); tm = setTimeout(() => toastBye(t), left); };
  t.style.setProperty('--t', left + 'ms');
  t.addEventListener('mouseenter', () => { clearTimeout(tm); left = Math.max(1200, left - (Date.now() - at)); }); t.addEventListener('mouseleave', run); run();
  box.appendChild(t);
  const old = [...box.children].filter(x => !x.classList.contains('bye') && !x.classList.contains('bad') && !x.classList.contains('pipo')); if (old.length > 4) toastBye(old[0]);
  if (!document.hidden) dropSound(bad);
}
/* The sound of a water drop (owner 2026-12-24), made here, no sound file: a short tone that slides up, a smaller drop after it and a faint
   echo; a problem = two low drops. Follows the bell's Sound switch; several notes at once make one sound. a = an audio context, at = when */
function dropPlay(a, at, bad, vol) {
  const out = a.createGain(), wet = a.createGain(), echo = a.createDelay(1), back = a.createGain();
  out.gain.value = vol; echo.delayTime.value = .11; wet.gain.value = .3; back.gain.value = .32;
  out.connect(a.destination); out.connect(echo); echo.connect(back); back.connect(echo); echo.connect(wet); wet.connect(a.destination);
  (bad ? [[0, 330, 700, .17, 1], [.17, 280, 600, .2, .85]] : [[0, 480, 1450, .15, 1], [.12, 900, 2100, .1, .38]]).forEach(([d, f, to, len, v]) => {
    const o = a.createOscillator(), g = a.createGain(), t = at + d; o.type = 'sine'; o.connect(g); g.connect(out);
    o.frequency.setValueAtTime(f, t); o.frequency.exponentialRampToValueAtTime(to, t + len * .55);
    g.gain.setValueAtTime(.0001, t); g.gain.exponentialRampToValueAtTime(v, t + .006); g.gain.exponentialRampToValueAtTime(.0001, t + len); o.start(t); o.stop(t + len + .02); });
}
let DROP_A = null, DROP_AT = 0;
function dropSound(bad, vol = .13) {
  let on = SOUND; try { on = localStorage.metaSound !== '0'; } catch (e) { } /* read again: the switch may have been changed in another menu tab */
  if (!on || Date.now() - DROP_AT < 400) return;
  try {
    const a = DROP_A || (DROP_A = new (window.AudioContext || window.webkitAudioContext)()), t = DROP_AT = Date.now();
    /* a browser gives no sound before the first click on the page; then it stays silent instead of playing late */
    if (a.state === 'running') dropPlay(a, a.currentTime + .01, bad, vol); else a.resume().then(() => { if (Date.now() - t < 700) dropPlay(a, a.currentTime + .01, bad, vol); }).catch(() => { });
  } catch (e) { }
}
function drawBell() {
  const lv = typeof HR !== 'undefined' && HR.pend ? HR.pend.length : 0, dn = typeof DISC !== 'undefined' ? DISC.count : 0, n = FEED.count + lv + dn;
  const b = $('#bell'); if (b) { b.querySelector('.bd').textContent = n > 99 ? '99+' : n; b.classList.toggle('has', n > 0); b.title = (FEED.count ? FEED.count + ' new lead(s)' : 'New leads') + (lv ? ' · ' + lv + ' leave request(s)' : '') + (dn ? ' · ' + dn + ' discussion update(s)' : ''); }
  document.title = (n ? '(' + n + ') ' : '') + 'Solarize CRM';
}
/* Repeat enquiries (owner 2026-12-10): under a new lead, whether the same number came to us before (api/claims.php lead_dup_tags):
   "First enquiry", "Enquired before · 12 Oct via Meta Ads · Lost, with Dhanya · 3 times", "Already a customer: Ravi K, with Sandhya",
   or, for an older lead, "Same number came in again 2 Dec". No phone, no line. */
function seenLine(l) {
  if (!l.phone || l.dup === undefined) return '';
  const d = l.dup, ln = (ic, t, c = '') => `<div class="nlsn${c}"><i class="i i-${ic}"></i><span>${t}</span></div>`;
  if (!d) return ln('check', 'First enquiry', ' new');
  if (!d.t) return ln('clock', 'This number is already with the company');
  const h = d.hist || [], who = x => x.owner ? ', with ' + esc(x.owner === ME.name ? 'you' : x.owner) : '', pre = d.pre ?? h.filter(x => x.pre).length;
  const c = h.find(x => x.t === 'customer'), p = h.find(x => x.t === 'lead' && x.pre), nl = pre - h.filter(x => x.t === 'customer').length;
  if (c) return ln('user', `Already a customer: <b>${esc(c.name)}</b>${who(c)}${nl > 0 ? ` · enquired ${nl === 1 ? 'once' : nl + ' times'} before` : ''}`);
  if (p) return ln('clock', `<b>Enquired before</b> · ${seenDay(p.at)}${p.src ? ' via ' + esc(p.src) : ''}${p.st ? ' · ' + esc(p.st) : ''}${who(p)}${pre > 1 ? ` · ${pre} times` : ''}`);
  const a = h[0]; return a ? ln('copy', `Same number came in again ${seenDay(a.at)}${who(a)}`) : '';
}
function nlRow(l) {
  const w = canW('leads') && !!l.can_edit;
  if (!l.can_edit) return `<div class="nl" data-id="${l.id}"><div class="nlm"><b>${esc(l.name)}</b> <span class="mut">· ${agoStr(l.created)}</span><br><span class="u-fs13">${esc(l.phone || '')}${l.city ? ' · ' + esc(l.city) : ''}</span>${l.meta_campaign ? `<br><span class="pill">${esc(l.meta_campaign)}</span>` : ''}${seenLine(l)}</div><div class="nla">${ME.can_claim && canW('leads') ? `<button class="btn sm claim" data-claim="${l.id}"><i class="i i-userplus"></i> Claim</button>` : '<span class="mut u-fs12">Unclaimed</span>'}<button class="btn sm sec" data-open="${l.id}" title="Open lead"><i class="i i-eye"></i></button></div></div>`;
  return `<div class="nl" data-id="${l.id}"><div class="nlm"><b>${esc(l.name)}</b> <span class="mut">· ${agoStr(l.created)}</span><br><span class="u-fs13">${esc(l.phone || 'no phone')}${l.city ? ' · ' + esc(l.city) : ''}</span>${l.meta_campaign ? `<br><span class="pill">${esc(l.meta_campaign)}</span>` : ''}${seenLine(l)}</div>
   <div class="nla">${l.phone ? `<a class="btn sm" href="tel:${esc(l.phone)}" data-ack="${l.id}" title="Call"><i class="i i-phone"></i> Call</a>${BA() ? '' : `<button class="btn sm sec" data-wa="${l.id}" title="WhatsApp"><i class="i i-chat"></i></button>`}` : ''}
   <button class="btn sm sec" data-open="${l.id}" title="Open lead"><i class="i i-eye"></i></button>${w ? `<button class="btn sm sec" data-done="${l.id}" title="Mark contacted"><i class="i i-check"></i></button>` : ''}</div></div>`;
}
/* A row of the dashboard card: a lead nobody has claimed yet. Claim first (the claim window, then the lead opens); the
   phone stays masked until it is claimed, except for the admin. */
function poolRow(l) {
  const cl = !!ME.can_claim && canW('leads'), call = l.can_edit && l.phone;
  return `<div class="nl" data-id="${l.id}"><div class="nlm"><b>${esc(l.name)}</b> <span class="mut">· ${agoStr(l.created)}</span><br><span class="u-fs13">${esc(l.phone || 'no phone')}${l.city ? ' · ' + esc(l.city) : ''}</span>${l.meta_campaign ? `<br><span class="pill">${esc(l.meta_campaign)}</span>` : ''}${seenLine(l)}</div>
   <div class="nla">${cl ? `<button class="btn sm claim" data-claim="${l.id}" title="Claim: the lead is locked to you and opens"><i class="i i-lock"></i> Claim</button>` : ''}${call ? `<a class="btn sm${cl ? ' ico' : ''}" href="tel:${esc(l.phone)}" data-ack="${l.id}" title="Call"><i class="i i-phone"></i>${cl ? '' : ' Call'}</a>` : ''}<button class="btn sm sec" data-open="${l.id}" title="Open lead"><i class="i i-eye"></i></button></div></div>`;
}
function bindNl(root) {
  $$('[data-claim]', root).forEach(b => b.onclick = async () => { const id = +b.dataset.claim, l = [...(FEED.pool || []), ...FEED.leads].find(x => x.id == id); b.disabled = true;
    const ok = await claimLead(id, l && l.name); await refreshFeed(); if (location.hash.startsWith('#/leads')) route(); if (ok) { const p = $('#bellp'); if (p) p.classList.add('hide'); leadModal(id); } });
  $$('[data-ack]', root).forEach(a => a.addEventListener('click', () => { api('meta', 'ack', { id: +a.dataset.ack, contacted: 1 }).then(refreshFeed); }));
  $$('[data-wa]', root).forEach(b => b.onclick = () => { const l = FEED.leads.find(x => x.id == b.dataset.wa); if (l) waOpen({ name: l.name, phone: l.phone, lead_id: l.id }); });
  $$('[data-open]', root).forEach(b => b.onclick = () => { const p = $('#bellp'); if (p) p.classList.add('hide'); leadModal(+b.dataset.open); });
  $$('[data-done]', root).forEach(b => b.onclick = async () => { await api('meta', 'ack', { id: +b.dataset.done, contacted: 1 }); refreshFeed(); });
}
/* the "Show to team" switch was clicked (both dashboards) */
async function nlShare(sw) {
  const on = sw.checked ? 1 : 0; sw.disabled = true;
  try { await api('meta', 'share', { on }); toast(on ? 'New leads are shared with the team again' : 'New leads are hidden from the team. Only you can see and claim them.'); }
  catch (x) { sw.checked = !on; } /* api() has said what went wrong */
  sw.disabled = false; refreshFeed();
}
function renderNewLeads() {
  const box = $('#newleads'); if (box && box.draw) box.draw(); /* the admin's dashboard has its own card (app78.js bdLeads) */
  else if (box) {
    /* dashboard (owner 2026-12-09, narrowed 2026-12-10): leads nobody has claimed yet from the last 24 hours; one leaves when someone claims it or it turns 24 hours old (api/meta.php feed › pool) */
    const R = FEED.pool || [], n = FEED.pool_n ?? R.length, L = R.slice(0, 8);
    clearTimeout(window._poolT); if (n) window._poolT = setTimeout(() => { if (!document.hidden && $('#newleads')) refreshFeed(); }, 15000); /* claimed elsewhere: gone within 15 s */
    /* "Show to team" switch (owner 2026-12-21), the admin only: off = leads nobody has claimed are the admin's alone (api/claims.php lead_share);
       the strip under the title says so while it is off, so it is not forgotten. Nobody else is told (owner: "no hint to other users"):
       the feed only tells the admin, and with it off the others' card is simply "All clear". */
    const adm = ME.role === 'admin', shared = FEED.share !== 0;
    const sw = adm ? `<label class="sw nlx-sw" title="${shared ? 'On: everyone who can claim leads sees new leads. Switch off to keep them for yourself.' : 'Off: only you see new leads. Switch on to share them with the team.'}"><input type="checkbox" id="nlsh"${shared ? ' checked' : ''} aria-label="Show new leads to the team"><span class="swt"></span><span class="nlx-swl">Show to team</span></label>` : '';
    const own = adm && !shared ? `<div class="nlx-own" role="status"><i class="i i-lock"></i><span><b>Hidden from the team</b>${FEED.share_at ? ' since ' + esc(new Date(FEED.share_at * 1000).toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })) : ''}. Only you can see and claim new leads; any still unclaimed go back to the team when you switch it on.</span></div>` : '';
    /* the dashboard card is the dark "radar" card (styles: #newleads in app2.css); the same rows in the bell panel keep the light look */
    box.innerHTML = `<div class="card nlc ${n ? 'hot' : ''}"><div class="nlx-bg" aria-hidden="true"></div><div class="bar nlx-h u-m0_0_6"><h3 class="u-m0"><span class="nlx-bell"><i class="i i-bell"></i></span> New leads to contact <span class="pill ${n ? 'r' : ''}">${n}</span> <small class="mut" style="font-weight:400;font-size:12px">last 24 hours · waiting to be claimed</small></h3><span class="sp"></span>
     ${sw}${FEED.state.connected ? `<small class="mut nlx-sync"><span class="nlx-live" aria-hidden="true"></span>Synced ${clock(FEED.state.last_ok)}</small> <button class="btn sec sm" id="nlr"><i class="i i-refresh"></i> Refresh</button>` : ''}${n > 8 ? '<a class="btn sec sm" href="#/leads">All</a>' : ''}</div>${own}
     ${L.length ? `<div class="nlx-list">${L.map(poolRow).join('')}</div>` : `<div class="nlx-empty"><div class="nlx-radar" aria-hidden="true"><span></span><span></span><span></span><i></i><b></b></div>
       <div class="nlx-et"><b>${ME.can_claim ? 'All clear' : 'Claiming is off for you'}</b><p>${!ME.can_claim ? 'New leads waiting to be claimed show here for people who can claim leads. Ask the admin to switch claiming on for your account.' : FEED.state.connected ? 'No unclaimed leads from the last 24 hours. New Meta leads appear here as soon as they arrive; older ones are on the Leads page.' : 'No unclaimed leads from the last 24 hours. Connect Meta Lead Ads on the Meta Ads page to get new leads here automatically.'}</p></div></div>`}</div>`;
    bindNl(box); if ($('#nlr')) $('#nlr').onclick = e => manualSync(e.currentTarget);
    if ($('#nlsh')) $('#nlsh').onchange = e => nlShare(e.target);
  }
  const p = $('#bellp'); if (p && !p.classList.contains('hide')) drawBellPanel();
}
function drawBellPanel() {
  const p = $('#bellp'); const L = FEED.leads.slice(0, 12), hrH = (typeof discBellHtml === 'function' ? discBellHtml() : '') + (typeof hrBellHtml === 'function' ? hrBellHtml() : '');
  if (!canR('leads')) { p.innerHTML = hrH || '<p class="mut u-fs13-m8_0">No new notifications.</p>'; if (typeof hrBellBind === 'function') hrBellBind(p); if (typeof discBellBind === 'function') discBellBind(p); return; }
  p.innerHTML = hrH + `<div class="bar u-m0_0_4"><b>New leads (${FEED.count})</b><span class="sp"></span>${FEED.count ? '<button class="btn sec sm" id="bclr">Mark all seen</button>' : ''}</div>
   ${L.map(nlRow).join('') || '<p class="mut u-fs13-m8_0">No new leads waiting.</p>'}
   <div class="bar" style="margin:8px 0 0"><label style="margin:0;display:flex;gap:6px;align-items:center;color:var(--tx);font-size:12px"><input type="checkbox" id="bsnd" style="width:auto" ${SOUND ? 'checked' : ''}> Sound</label><button class="btn sec sm" id="bpush">Desktop alerts</button><span class="sp"></span><button class="btn sec sm" id="bsy"><i class="i i-refresh"></i> Sync</button></div>`;
  bindNl(p); if (hrH) { hrBellBind(p); discBellBind(p); }
  if ($('#bclr')) $('#bclr').onclick = async () => { await api('meta', 'ack', { all: 1 }); refreshFeed(); };
  $('#bsnd').onchange = e => { SOUND = e.target.checked; try { localStorage.metaSound = SOUND ? '1' : '0'; } catch (x) { } };
  $('#bpush').onclick = async () => { if (!('Notification' in window)) return sayBad('This browser does not support desktop notifications'); const r = await Notification.requestPermission(); toast(r === 'granted' ? 'Desktop alerts enabled' : 'Desktop alerts blocked in browser settings', r !== 'granted'); };
  $('#bsy').onclick = e => manualSync(e.currentTarget);
}
function mountBell() {
  if ((!canR('leads') && !canR('customers') && !(typeof HR !== 'undefined' && HR.me && HR.me.manage_lv)) || $('#bell')) return;
  const top = $('.top'); if (!top) return;
  const w = document.createElement('div'); w.style.position = 'relative';
  w.innerHTML = '<button class="btn sec sm" id="bell" title="Notifications"><i class="i i-bell"></i><span class="bd">0</span></button><div id="bellp" class="card hide"></div>';
  top.insertBefore(w, $('#pwb')); drawBell();
  $('#bell').onclick = e => { e.stopPropagation(); const p = $('#bellp'); p.classList.toggle('hide'); if (!p.classList.contains('hide')) drawBellPanel(); };
  document.addEventListener('click', e => { const p = $('#bellp'); if (p && !p.classList.contains('hide') && !p.contains(e.target) && !e.target.closest('[data-done],[data-ack],[data-wa],[data-lap],[data-lrj],[data-dn],#dnall,.modal')) p.classList.add('hide'); });
}

// ---------- Meta Ads page: sync status + connection ----------
/* Meta's error in full: the step, Meta's code / subcode and trace id (for Meta support), and what to check */
function metaErrHtml(d) {
  if (!d) return '';
  const meta = [d.step && 'While: ' + d.step.toLowerCase(), d.code && 'Meta error ' + d.code + (d.subcode ? ' / ' + d.subcode : ''), d.trace && 'trace ' + d.trace].filter(Boolean).join(' · ');
  return `<div class="merr">${meta ? `<small>${esc(meta)}</small>` : ''}${d.user_msg ? `<p>${esc(d.user_msg)}</p>` : ''}${d.hint ? `<p><b>What to do:</b> ${esc(d.hint)}</p>` : ''}</div>`;
}
/* Website leads (api/web.php, admin only): the jasper.solar forms send their leads here, signed with this key. The key goes once
   into the website's private lead-config.php on Hostinger; a new key stops website leads until that file has it too. */
async function renderWebCard() {
  const box = $('#websync'); if (!box) return;
  if (ME.role !== 'admin') { box.innerHTML = ''; return; }
  let c; try { c = await api('web', 'config'); } catch (e) { return; }
  if (!$('#websync')) return;
  const when = ts => new Date(ts * 1000).toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
  box.innerHTML = `<div class="card"><h3 class="u-m0">Website leads</h3><div class="mut u-fs13">${c.last_at ? `Last lead from jasper.solar <b>${esc(when(c.last_at))}</b> · ${c.total} in all` : 'No lead from jasper.solar yet'}${c.last_error ? ` · <span class="over">Last refused ${esc(when(c.last_error_at))}: ${esc(c.last_error)}</span>` : ''}</div>
    <details id="wcfg" style="margin-top:12px" ${c.key ? '' : 'open'}><summary style="cursor:pointer;font-weight:600">Website key</summary>
     <p class="mut u-fs13-m8_0">The forms on jasper.solar send each lead here, signed with this key. Paste it once into the website's private settings file on Hostinger, <code>lead-config.php</code>, in the folder that holds <code>public_html</code>. Making a new key stops website leads until that file has the new one. Refer &amp; Earn leads go to an admin, so only admins see them.</p>
     ${c.key ? `<input readonly id="w-key" style="font-family:monospace;font-size:12px" value="${esc(c.key)}">` : ''}
     <div class="bar u-mt10">${c.key ? '<button class="btn sec" id="w-copy">Copy key</button>' : ''}<button class="btn${c.key ? ' bad' : ''}" id="w-new">${c.key ? 'Make a new key' : 'Create the key'}</button></div></details></div>`;
  if ($('#w-copy')) $('#w-copy').onclick = async () => { try { await navigator.clipboard.writeText(c.key); toast('Key copied'); } catch (e) { $('#w-key').select(); } };
  $('#w-new').onclick = async () => {
    if (c.key && !await ask('Make a new website key? Website leads stop until the new key is in lead-config.php on Hostinger.')) return;
    await api('web', 'newkey', {}); renderWebCard();
  };
}
async function renderMetaCard(soft) {
  const box = $('#metasync'); if (!box) return;
  const st = FEED.state || {}, adm = ME.role === 'admin';
  let cfg = null; if (adm) { try { cfg = await api('meta', 'config'); } catch (e) { } }
  if (!$('#metasync')) return;
  const open = $('#mcfg')?.open ?? !(st.connected);
  box.innerHTML = `<div class="card"><div class="bar u-m0"><div><h3 class="u-m0">Meta lead sync</h3><div class="mut u-fs13">${st.connected ? (st.last_error ? `<span class="over">Last sync failed: ${esc(st.last_error)}</span>${metaErrHtml(st.last_detail)}` : `Last synced <b>${clock(st.last_ok)}</b>${st.last_new ? ` · ${st.last_new} new` : ''} · automatic refresh every 30 min · ${st.total_new || 0} leads imported so far`) : 'Not connected. New Meta leads will be imported automatically once connected.'}</div></div><span class="sp"></span>
    ${st.connected ? '<button class="btn" id="msync"><i class="i i-refresh"></i> Refresh now</button>' : ''}</div>
    ${adm && cfg ? `<details id="mcfg" style="margin-top:12px" ${open ? 'open' : ''}><summary style="cursor:pointer;font-weight:600">Connection settings</summary>
     <p class="mut u-fs13-m8_0">Create a long-lived <b>Page access token</b> in Meta (Graph API Explorer or a System User) with <code>leads_retrieval</code>, <code>pages_show_list</code>, <code>pages_read_engagement</code> and <code>pages_manage_ads</code> permissions, then paste it with your Facebook Page ID. Leave Form IDs empty to sync all lead forms on the page.</p>
     <div class="two"><div><label>Facebook Page ID</label><input id="m-page" value="${esc(cfg.page_id)}" placeholder="e.g. 1234567890"></div><div><label>Page access token ${cfg.token_set ? '<span class="pill g">saved ' + esc(cfg.token_hint) + '</span>' : ''}</label><input id="m-token" type="password" placeholder="${cfg.token_set ? 'Leave blank to keep the saved token' : 'Paste token'}" autocomplete="off"></div>
     <div class="full"><label>Lead form IDs (optional, comma separated)</label><input id="m-forms" value="${esc(cfg.form_ids)}"></div></div>
     <div class="bar u-mt10"><button class="btn" id="m-save">Save</button><button class="btn sec" id="m-test">Test connection</button>${cfg.token_set ? '<button class="btn bad" id="m-clear">Disconnect</button>' : ''}</div><div id="m-res" class="mut u-fs13"></div>
     <p class="mut" style="font-size:13px;margin:14px 0 4px"><b>Keep syncing when nobody is logged in (optional):</b> in Hostinger hPanel → Advanced → Cron Jobs, add a job every 30 minutes with this command:</p>
     <input readonly id="m-cron" style="font-family:monospace;font-size:12px" value="wget -q -O /dev/null --header=&quot;X-Cron-Key: ${esc(cfg.cron_key)}&quot; &quot;${esc(location.origin + location.pathname.replace(/[^/]*$/, ''))}api.php?m=meta&a=cron&quot;"></details>` : ''}</div>`;
  if ($('#msync')) $('#msync').onclick = e => manualSync(e.currentTarget);
  if (!adm || !cfg) return;
  $('#m-save').onclick = async () => { await api('meta', 'save', { page_id: $('#m-page').value, token: $('#m-token').value, form_ids: $('#m-forms').value }); toast('Saved'); renderMetaCard(); };
  $('#m-test').onclick = async () => {
    await api('meta', 'save', { page_id: $('#m-page').value, token: $('#m-token').value, form_ids: $('#m-forms').value });
    $('#m-res').textContent = 'Testing…'; const r = await api('meta', 'test', {});
    $('#m-res').innerHTML = r.ok ? `<span class="u-cok">Connected to “${esc(r.page)}”.</span> ${r.forms.length} lead form${r.forms.length === 1 ? '' : 's'} found${r.forms.length ? ': ' + r.forms.map(f => esc(f.name || f.id)).join(', ') : ''}. Click “Refresh now” to import leads.` : `<span class="over">${esc(r.error)}</span>${metaErrHtml(r.detail)}`;
    if (r.ok) { await refreshFeed(); }
  };
  if ($('#m-clear')) $('#m-clear').onclick = async () => { if (await ask('Disconnect Meta? Existing leads stay; syncing stops.')) { await api('meta', 'save', { page_id: $('#m-page').value, clear_token: 1 }); renderMetaCard(); } };
}
