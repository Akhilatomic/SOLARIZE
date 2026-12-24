// Solarize CRM - the admin's dashboard (owner 2026-12-24: "build it, but this dashboard is only for admin").
// pgDashboard (app.js) draws this page for the admin; everybody else keeps the page there. From top to bottom: a greeting that says what is
// waiting, New leads to contact, Do now, Today (week strip and the day), Money, running projects, targets, and "More" (closed until opened).
// Data: dashboard/boss (api/ops.php handle_dash_boss) and dashboard/get; the new leads come from the feed (app3.js), as before.
// Styles: assets/dash.css.
const BD = { all: false, tab: 'all', d: null, b: null, slow: false };

/* ₹36.2 lakh / ₹1.25 crore / ₹84,500 (pure) */
function bdMoney(n) {
  n = Math.round(+n || 0); const t = (v, d) => String(+v.toFixed(d));
  return n >= 1e7 ? '₹' + t(n / 1e7, 2) + ' crore' : n >= 99950 ? '₹' + t(n / 1e5, 1) + ' lakh' : '₹' + n.toLocaleString('en-IN');
}
const bdN = (n, one, many) => `${n} ${n === 1 ? one : many || one + 's'}`;
/* the line under the greeting (pure): leads = unclaimed new leads, o = {follow, late, money, proj, tax} */
function bdSay(leads, o) {
  const parts = [o.follow && bdN(o.follow, 'follow-up') + (o.late ? ` (${o.late} late)` : ''), o.money && bdN(o.money, 'payment') + ' to collect', o.proj && bdN(o.proj, 'project job'), o.tax && bdN(o.tax, 'tax bill') + ' not filed'].filter(Boolean);
  const a = leads ? `${bdN(leads, 'new lead')} to contact.` : '';
  const b = parts.length ? parts.join(', ').replace(/, ([^,]*)$/, ' and $1') + '.' : '';
  return a || b ? [a, b].filter(Boolean).join(' ') : 'Nothing is waiting for you right now.';
}
/* what "All" shows (pure): the first few of each kind, then the rest in turn, seven at most */
function bdMix(lists, first, max = 7) {
  const out = [], left = lists.map(l => l.slice());
  left.forEach((l, i) => out.push(...l.splice(0, first[i])));
  while (out.length < max && left.some(l => l.length)) for (const l of left) if (l.length && out.length < max) out.push(l.shift());
  return out.slice(0, max);
}
/* "4 at DISCOM inspection, 2 at Loan registration and 1 more" (pure) */
function bdSlowBy(by) {
  const top = by.slice(0, 2).map(([s, n]) => `${n} at ${s}`), rest = by.slice(2).reduce((a, x) => a + x[1], 0);
  return top.join(', ') + (rest ? ` and ${rest} more` : '');
}

/* the picture behind the greeting: six calm ones, the next one every day, then from the first again (owner 2026-12-24). day = 'YYYY-MM-DD' */
function bdPic(day) { return Math.floor(Date.parse(day + 'T00:00:00Z') / 864e5) % 6 + 1; }
/* its mist, water, leaves and birds move slowly: the same file is put in the page as a drawing (dash.css, bp-*). Only on a computer: phones and tablets keep the still picture (owner 2026-12-24), and so does a device that asks for less movement, or when the file does not come */
async function bdMove(el) {
  const u = (getComputedStyle(el).backgroundImage.match(/url\("?([^")]+)/) || [])[1];
  if (!u || innerWidth < 960 || /Android|iPhone|iPad/i.test(navigator.userAgent) || !matchMedia('(hover:hover) and (pointer:fine)').matches || matchMedia('(prefers-reduced-motion:reduce)').matches) return;
  try { const r = await fetch(u), t = r.ok ? await r.text() : ''; if (t.startsWith('<svg') && el.isConnected) el.innerHTML = t; } catch (e) { }
}

async function pgBoss() {
  const nav = ROUTE_N, [d, b] = await Promise.all([api('dashboard', 'get'), api('dashboard', 'boss')]);
  if (nav !== ROUTE_N) return; /* another page was opened meanwhile */
  BD.d = d; BD.b = b; BD.all = false; BD.slow = false; BD.tab = 'all';
  const nm = (ME.name || '').trim(), noName = /^(admin|administrator)$/i.test(nm), hr = new Date().getHours();
  const QA = [['new', 'target', 'Lead', canW('leads')], ['quote', 'file', 'Quote', canW('quotes')], ['cust', 'user', 'Customer', canW('customers')], ['proj', 'project', 'Project', canW('projects')]].filter(q => q[3]);
  const M = b.money, card = (t, x, cls = '') => `<section class="card bd-c ${cls}">${t}${x}</section>`;
  $('#main').innerHTML = `<div class="bd-bg b${bdPic(today())}" aria-hidden="true"></div><div class="bdsh"><header class="bd-hd"><div class="bd-hi"><h2>Good ${hr < 12 ? 'morning' : hr < 17 ? 'afternoon' : 'evening'}${noName || !nm ? '' : ', ' + esc(nm.split(' ')[0])}${noName ? ' <button class="btn sec sm" id="dnm" type="button" title="The CRM greets you and signs your work with this name"><i class="i i-pencil"></i> Add your name</button>' : ''}</h2><p id="bdsay"></p></div>
    <div class="dteam" id="dteam" role="button" tabindex="0" title="Who is online"></div><button type="button" class="btn sec" id="bdfind"><i class="i i-search"></i> Find a customer</button>${QA.length ? '<button type="button" class="btn" id="bdnew" aria-haspopup="menu"><i class="i i-plus"></i> New</button>' : ''}</header>
   ${canR('leads') ? '<div id="newleads" class="bd-nl"></div>' : ''}
   <div class="bd-g"><section class="card bd-c" id="bddo"></section><section class="card bd-c" id="bdday"></section></div>
   <div class="bd-g bd-g2${M ? '' : ' one'}">${M ? card(`<div class="bd-ch"><h3>Money</h3></div>`, bdMoneyHtml(M)) : ''}<section class="card bd-c" id="bdrun"></section></div>
   ${card('', bdGoals(d), 'bd-goals')}
   <button type="button" class="bd-more" id="bdmore" aria-expanded="false">More: lead sources, ads, subsidy, feasibility, activity <i class="i i-chev"></i></button><div id="bdmx" hidden></div></div>`;
  bdMove($('.bd-bg'));
  const nl = $('#newleads'); if (nl) nl.draw = () => bdLeads(nl); /* renderNewLeads (app3.js) draws the card with this */
  bdDo(); bdRun(); bdDay(); if (nl) renderNewLeads(); else bdHello();
  dashTeam(); if (typeof presBeat === 'function') presBeat();
  $('#bdfind').onclick = () => qsOpen();
  if ($('#bdnew')) $('#bdnew').onclick = e => popMenu(e.currentTarget, QA.map(q => [q[0], q[1], q[2], true]), k => {
    if (k === 'new') leadModal(0); else if (k === 'quote') { sessionStorage.removeItem('lead2quote'); location.hash = '#/quotes/new'; } else if (k === 'cust') customerModal(0); else if (k === 'proj') startModal({}); });
  if ($('#dnm')) $('#dnm').onclick = dashMyName;
  const mb = $('#bdmore'), mx = $('#bdmx'), more = on => { mb.setAttribute('aria-expanded', on); mx.hidden = !on; if (on && !mx.innerHTML) bdMore(mx); try { localStorage.bdMore = on ? '1' : ''; } catch (e) { } };
  mb.onclick = () => more(mx.hidden); let open = ''; try { open = localStorage.bdMore; } catch (e) { } if (open === '1') more(true);
}
function bdHello() {
  const el = $('#bdsay'), b = BD.b; if (!el || !b) return;
  el.textContent = bdSay(canR('leads') ? FEED.pool_n ?? (FEED.pool || []).length : 0, { follow: canR('leads') ? b.follow.n : 0, late: b.follow.late, money: b.dues ? b.dues.n : 0, proj: b.proj.n, tax: b.tax ? b.tax.n : 0 });
}

/* ---- New leads to contact: the four newest side by side (three short rows on a phone); "Show all" opens the rest below, no sideways scrolling ---- */
function bdLeads(box) {
  const R = FEED.pool || [], n = FEED.pool_n ?? R.length, shared = FEED.share !== 0, L = BD.all ? R : R.slice(0, 4), st = FEED.state || {};
  clearTimeout(window._poolT); if (n) window._poolT = setTimeout(() => { if (!document.hidden && $('#newleads')) refreshFeed(); }, 15000); /* claimed elsewhere: gone within 15 s */
  if (R.length <= 4) BD.all = false;
  const cl = !!ME.can_claim && canW('leads'), fresh = l => Date.now() - Date.parse(String(l.created).replace(' ', 'T') + 'Z') < 36e5;
  const seen = l => !l.phone || l.dup === undefined ? '' : !l.dup ? 'First enquiry' : 'Enquired before';
  const tile = l => `<article class="bd-ld" data-id="${+l.id}"><div class="bd-lt"><b data-open="${+l.id}" title="Open ${esc(l.name)}">${esc(l.name)}</b><span class="${fresh(l) ? 'nw' : ''}">${agoStr(l.created)}</span></div>
    <small class="bd-lp">${esc([l.phone || 'no phone', l.city].filter(Boolean).join(' · '))}</small><small class="bd-ls" title="${esc([l.source, l.meta_campaign].filter(Boolean).join(' · '))}">${esc([l.city, l.meta_campaign || l.source].filter(Boolean).join(' · '))}</small><small class="bd-lx">${esc([l.meta_campaign || l.source, seen(l)].filter(Boolean).join(', '))}</small>
    <div class="bd-la">${cl ? `<button type="button" class="btn sm claim" data-claim="${+l.id}" title="Claim: the lead is locked to you and opens"><i class="i i-lock"></i> Claim</button>` : ''}${l.phone ? `<a class="btn sm ico" href="tel:${esc(l.phone)}" data-ack="${+l.id}" title="Call" aria-label="Call ${esc(l.name)}"><i class="i i-phone"></i></a><button type="button" class="btn sm ico" data-bwa="${+l.id}" title="WhatsApp" aria-label="WhatsApp ${esc(l.name)}"><i class="i i-whatsapp"></i></button>` : ''}<button type="button" class="btn sm ico" data-open="${+l.id}" title="Open the lead" aria-label="Open ${esc(l.name)}"><i class="i i-eye"></i></button></div></article>`;
  box.classList.toggle('none', !n);
  box.innerHTML = `<div class="bd-nh"><h3>${n ? 'New leads to contact' : 'No new leads waiting'}</h3>${n ? `<span class="bd-ct">${n}</span>` : ''}<small>${n ? 'last 24 hours, waiting to be claimed' : 'from the last 24 hours. Older ones are on the <a href="#/leads">Leads page</a>.'}</small><span class="sp"></span>
     ${st.connected ? `<button type="button" class="btn sm ico" id="nlr" title="Synced ${esc(clock(st.last_ok))}. Check for new leads now" aria-label="Check for new leads now"><i class="i i-refresh"></i></button>` : ''}
     <label class="sw nlx-sw" title="${shared ? 'On: everyone who can claim leads sees new leads. Switch off to keep them for yourself.' : 'Off: only you see new leads. Switch on to share them with the team.'}"><input type="checkbox" id="nlsh"${shared ? ' checked' : ''} aria-label="Show new leads to the team"><span class="swt"></span><span><em>Show to </em>team</span></label></div>
    ${shared ? '' : `<div class="bd-own" role="status"><i class="i i-lock"></i> <span><b>Hidden from the team</b>${FEED.share_at ? ' since ' + esc(new Date(FEED.share_at * 1000).toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })) : ''}. Only you can see and claim new leads.</span></div>`}
    ${L.length ? `<div class="bd-ll${BD.all ? ' all' : ''}">${L.map(tile).join('')}</div>` : ''}
    ${R.length > 3 ? `<div class="bd-lf${R.length > 4 ? '' : ' ph'}"><button type="button" class="btn" id="bdall" aria-expanded="${BD.all}">${BD.all ? 'Show less' : 'Show all ' + R.length}</button>${n > R.length ? `<a class="btn" href="#/leads">${n - R.length} more on the Leads page</a>` : ''}</div>` : ''}`;
  bindNl(box);
  $$('[data-bwa]', box).forEach(x => x.onclick = () => { const l = R.find(y => y.id == x.dataset.bwa); if (l) waOpen({ name: l.name, phone: l.phone, lead_id: l.id }); });
  if ($('#bdall', box)) $('#bdall', box).onclick = () => { BD.all = !BD.all; bdLeads(box); };
  if ($('#nlr', box)) $('#nlr', box).onclick = e => manualSync(e.currentTarget);
  $('#nlsh', box).onchange = e => nlShare(e.target);
  bdHello();
}

/* ---- Do now: follow-ups, payments, project jobs and tax bills in one list, one button on each line ---- */
function bdLists() {
  const b = BD.b, ago = n => n > 0 ? bdN(n, 'day') + ' late' : 'Today', since = s => Math.max(0, Math.floor((Date.now() - Date.parse(String(s).replace(' ', 'T') + 'Z')) / 864e5));
  const follow = canR('leads') ? b.follow.rows.map(r => ({ ic: r.kind === 'call' ? 'phone' : 'calendar', t: r.kind === 'call' ? 'Call back ' + r.name : 'Appointment with ' + r.name, s: [r.note, r.city, r.owner ? (r.owner === ME.name ? 'yours' : 'with ' + r.owner) : 'not claimed'].filter(Boolean).join(' · '),
    w: ago(r.late) + (r.late < 1 && r.time ? ', ' + hm(r.time) : ''), late: r.late > 0, go: 'lead:' + r.id, btn: r.phone ? 'Call' : 'Open', tel: r.phone })) : [];
  const dues = (b.dues ? b.dues.rows : []).map(r => ({ ic: 'coin', t: `Collect ${inr(r.cust_due)} from ${r.customer}`, s: [r.stage, r.last_remind ? 'reminded ' + agoStr(r.last_remind.at) : 'not reminded yet'].join(' · '),
    w: r.last_pay ? 'Last paid ' + dshort(r.last_pay) : 'Nothing paid yet', go: '#/projects/' + r.id, btn: canW('accounts') || canW('payments') ? 'Remind' : 'Open', rem: r }));
  const proj = b.proj.rows.map(r => r.k === 'feas' ? { ic: 'clock', t: `Feasibility of ${r.name} ${r.left < 0 ? 'has run out' : 'is ending'}`, s: 'Registration fee not paid yet', w: r.left < 0 ? bdN(-r.left, 'day') + ' ago' : r.left === 0 ? 'Ends today' : r.left === 1 ? 'Ends tomorrow' : r.left + ' days left', late: r.left <= 0, go: '#/customers/' + r.id, btn: 'Open' }
    : { ic: 'file', t: 'Send KSEB papers for ' + r.name, s: `${r.miss} of ${bdN(r.total, 'paper')} not approved yet`, w: (n => n ? bdN(n, 'day') + ' at this stage' : 'New at this stage')(since(r.since)), go: '#/projects/' + r.id, kseb: 1, btn: 'Open' });
  const x = b.tax, prev = new Date(); prev.setDate(0); const one = x && x.first.slice(0, 7) === x.last.slice(0, 7);
  const tax = x && x.n ? [{ ic: 'receipt', t: `${bdN(x.n, 'tax bill')} not marked as filed`, s: one ? `Dated ${pdate(x.last).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' })}` : `Dated ${dmy(x.first)} to ${dmy(x.last)}`, w: 'Before this month', go: '#/accounts/tax', per: one ? x.last.slice(0, 7) : 'fy', btn: 'See bills' }] : [];
  return { follow, dues, proj, tax };
}
function bdDo() {
  const box = $('#bddo'), b = BD.b, L = bdLists(), nf = canR('leads') ? b.follow.n : 0, nm = (b.dues ? b.dues.n : 0) + L.tax.length, np = b.proj.n, all = nf + nm + np;
  const T = [['all', 'All', all], ['follow', 'Follow-ups', nf], ['money', 'Money', nm], ['proj', 'Projects', np]].filter(t => t[0] === 'all' || t[2] || t[0] === BD.tab);
  const rows = BD.tab === 'follow' ? L.follow : BD.tab === 'money' ? [...L.tax, ...L.dues] : BD.tab === 'proj' ? L.proj : bdMix([L.follow, L.dues, L.proj, L.tax], [2, 2, 1, 1]);
  /* the rest of a list is on its own page */
  const rest = { follow: [nf - rows.length, '#/leads', 'on the Leads page'], money: [nm - rows.length, '#/accounts/pending', 'in Accounts'], proj: [np - rows.length, '#/projects', 'on the Projects page'] }[BD.tab];
  box.innerHTML = `<div class="bd-ch"><h3>Do now</h3><span class="sp"></span><div class="bd-tb" role="tablist">${T.map(t => `<button type="button" role="tab" data-bt="${t[0]}" aria-selected="${BD.tab === t[0]}" class="${BD.tab === t[0] ? 'on' : ''}">${t[1]} ${t[2]}</button>`).join('')}</div></div>
   ${rows.map((r, i) => `<div class="bd-r" data-i="${i}"><span class="bd-ic"><i class="i i-${r.ic}"></i></span><a class="bd-t" href="${r.go[0] === '#' ? esc(r.go) : '#/leads'}"><b>${esc(r.t)}</b><small>${esc(r.s)}</small></a><span class="bd-w${r.late ? ' late' : ''}">${esc(r.w)}</span>${r.tel ? `<a class="btn sec sm" href="tel:${esc(r.tel)}">Call</a>` : `<button type="button" class="btn sec sm">${esc(r.btn)}</button>`}</div>`).join('')
     || '<p class="bd-e"><i class="i i-check"></i> All done. Follow-ups, payments and project jobs show here when they need you.</p>'}
   ${rest && rest[0] > 0 ? `<a class="bd-rest" href="${rest[1]}">${rest[0]} more ${rest[2]}</a>` : BD.tab === 'all' && all > rows.length ? `<span class="bd-rest mut">${all - rows.length} more under the headings above</span>` : ''}`;
  $$('[data-bt]', box).forEach(t => t.onclick = () => { BD.tab = t.dataset.bt; bdDo(); });
  $$('.bd-r', box).forEach(el => { const r = rows[+el.dataset.i], bt = $('button', el);
    const go = () => { if (r.go.startsWith('lead:')) return leadModal(+r.go.slice(5)); if (r.kseb) TAB.proj = 'kseb'; else if (r.go.startsWith('#/projects/')) TAB.proj = 'overview';
      if (r.per) { const y = new Date().getFullYear() - (new Date().getMonth() < 3 ? 1 : 0); try { localStorage.accPeriod = r.per === 'fy' ? `fy-${String(y).slice(2)}-${String(y + 1).slice(2)}` : r.per; } catch (e) { } }
      location.hash = r.go; };
    $('.bd-t', el).onclick = e => { if (e.ctrlKey || e.metaKey || e.shiftKey) return; e.preventDefault(); e.stopPropagation(); go(); };
    if (bt) bt.onclick = async () => { if (!r.rem || r.btn !== 'Remind') return go(); await need('docs'); acRemind(r.rem, () => { if ($('#bddo') === box) bdDo(); }); };
  });
  const more = $('a.bd-rest', box); if (more && BD.tab === 'follow') more.onclick = () => { LF.appt = 'overdue'; LF.active = 'active'; };
}

/* ---- Today: this week with a dot on days that have something, and the chosen day in time order. Entries as on the Calendar page. ---- */
async function bdDay() {
  const box = $('#bdday'), full = canR('calendar'), mon = pdate(today()); mon.setDate(mon.getDate() - (mon.getDay() + 6) % 7);
  let sel = today(), items = [], turn = 0;
  const draw = () => {
    const td = today(), on = c => items.filter(i => i.date <= c && i.endDate >= c), ev = on(sel).slice().sort((a, b) => (a.time || '').localeCompare(b.time || '')), now = new Date(), nowT = pad2(now.getHours()) + ':' + pad2(now.getMinutes());
    const days = [...Array(7)].map((_, i) => { const x = new Date(mon); x.setDate(x.getDate() + i); return ymd(x); }), f = (c, o) => pdate(c).toLocaleDateString('en-GB', o);
    const cut = sel === td ? ev.findIndex(i => i.time > nowT) : -1, line = `<div class="bd-now">${hm(nowT)}</div>`;
    box.innerHTML = `<div class="bd-ch"><h3>${sel === td ? 'Today' : f(sel, { weekday: 'long' })}</h3><span class="mut">${f(sel, { weekday: 'short', day: 'numeric', month: 'short' })}</span><span class="sp"></span><button type="button" class="bd-ar prev" id="bdp" aria-label="Week before"><i class="i i-chev"></i></button><button type="button" class="bd-ar" id="bdn" aria-label="Week after"><i class="i i-chev"></i></button>${full && canW('calendar') ? '<button type="button" class="btn sec sm" id="bdadd"><i class="i i-plus"></i> Add</button>' : ''}</div>
     <div class="bd-wk">${days.map(c => { const n = on(c).length; return `<button type="button" data-d="${c}" class="${c === sel ? 'on' : ''}${c === td ? ' td' : ''}" aria-pressed="${c === sel}" aria-label="${f(c, { weekday: 'long', day: 'numeric', month: 'long' })}, ${n} scheduled">${f(c, { weekday: 'short' })}<b>${+c.slice(8)}</b><i class="${n ? 'd' : ''}"></i></button>`; }).join('')}</div>
     <div class="bd-ev">${ev.map((i, x) => `${x === cut ? line : ''}<div class="sitem bd-i${i.status === 'Done' || i.status === 'Cancelled' ? ' dn' : ''}" role="button" tabindex="0" data-k="${i.kind}" data-id="${i.id}"><time>${i.time ? hm(i.time) : 'All day'}</time><div><b>${esc(i.title)}</b><small>${esc([i.type, i.sub].filter(Boolean).join(' · '))}</small></div></div>`).join('') + (sel === td && ev.length && cut < 0 ? line : '')
       || '<p class="bd-e"><i class="i i-calendar"></i> Nothing scheduled.</p>'}</div>${full ? '<a class="bd-rest" href="#/calendar">Open the full calendar</a>' : ''}`;
    $$('[data-d]', box).forEach(b => b.onclick = () => { sel = b.dataset.d; draw(); });
    const go = n => { mon.setDate(mon.getDate() + n); const end = new Date(mon); end.setDate(end.getDate() + 6); const t = today(); sel = t >= ymd(mon) && t <= ymd(end) ? t : ymd(mon); load(); };
    $('#bdp', box).onclick = () => go(-7); $('#bdn', box).onclick = () => go(7);
    if ($('#bdadd', box)) $('#bdadd', box).onclick = async () => { await need('cal'); evModal({ start: sel }); };
    if (typeof bindItems === 'function' && full) bindItems(box); else $$('.sitem', box).forEach(e => e.onclick = () => leadModal(+e.dataset.id));
    $$('.sitem', box).forEach(e => e.onkeydown = k => { if (k.key === 'Enter' || k.key === ' ') { k.preventDefault(); e.click(); } });
  };
  const load = async () => {
    const my = ++turn; items = full ? [] : (BD.d.appts || []).map(a => ({ kind: 'appt', id: a.id, title: a.name, type: 'Lead appointment', date: a.d, endDate: a.d, time: '', status: a.status }));
    draw(); if (!full) return;
    try {
      const end = new Date(mon); end.setDate(end.getDate() + 6);
      const [r] = await Promise.all([api('calendar', 'list', undefined, `&from=${ymd(mon)}&to=${ymd(end)}`), need('cal')]);
      if (my !== turn || !box.isConnected) return;
      const hide = CAL.hide; CAL.data = r; CAL.hide = new Set(); /* every kind here, whatever is switched off on the Calendar page */
      try { items = calItems(); } finally { CAL.hide = hide; }
      draw();
    } catch (e) { } /* api() has said what went wrong */
  };
  load();
}

/* ---- Money: one bar = received since 1 April + still to come. "Due now" is the total of Accounts › Pending payments. ---- */
function bdMoneyHtml(M) {
  const P = [['Received', M.received, 'a', '#/accounts/received', 'payments dated since 1 April'], ['Due now', M.due, 'c', '#/accounts/pending', bdN(M.due_n, 'project') + ', as in Accounts › Pending payments'], ['Not due yet', M.early, 'b', '#/projects', bdN(M.early_n, 'project') + ' still in the early stages']];
  return `<div class="bd-big" title="${esc(inr(M.received))}">${bdMoney(M.received)} <span>received since 1 April ${M.from.slice(0, 4)}</span></div><div class="bd-bar" aria-hidden="true">${P.filter(p => p[1] > 0).map(p => `<i class="${p[2]}" style="flex:${+p[1]} 1 0"></i>`).join('') || '<i class="z"></i>'}</div>
   <div class="bd-lg">${P.map(p => `<a href="${p[3]}" title="${esc(inr(p[1]) + ' · ' + p[4])}"><b>${bdMoney(p[1])}</b><span class="${p[2]}">${p[0]}</span></a>`).join('')}</div>`;
}

/* ---- running projects by step group, and those standing too long in one stage (Settings › Rules) ---- */
function bdRun() {
  const box = $('#bdrun'), r = BD.b.run;
  box.innerHTML = `<div class="bd-ch"><h3>${bdN(r.n, 'project')} running</h3><span class="sp"></span><a class="bd-lk" href="#/projects">See all</a></div><div class="bd-st">${['Registration', 'Execution', 'Closure'].map((s, i) => `<a href="#/projects"><b>${r.steps[i]}</b><span>${s}</span></a>`).join('')}</div>
   ${r.slow_n ? `<button type="button" class="bd-ln" id="bdslow" aria-expanded="${BD.slow}"><i class="i i-alert"></i><span><b>${r.slow_n === 1 ? '1 has' : r.slow_n + ' have'} not moved for more than ${r.slow_days} days.</b> ${esc(bdSlowBy(r.by))}.</span><i class="i i-chev"></i></button>
    ${BD.slow ? `<div class="bd-sl">${r.slow.map(p => `<a href="#/projects/${p.id}"><b>${esc(p.name || 'Project')}</b><span>${esc(p.stage)}</span><em>${p.days} days</em></a>`).join('')}</div>` : ''}` : r.n ? `<p class="bd-ln ok"><i class="i i-check"></i> Every project has moved in the last ${r.slow_days} days.</p>` : ''}`;
  if ($('#bdslow', box)) $('#bdslow', box).onclick = () => { BD.slow = !BD.slow; bdRun(); };
}

/* ---- targets in words, and new leads of the last 30 days ---- */
function bdGoals(d) {
  const now = new Date(), day = now.getDate(), dim = new Date(now.getFullYear(), now.getMonth() + 1, 0).getDate(), lead = +d.leads_month || 0, lt = +d.lead_target || 1000, cu = +d.cust_year || 0, ct = +d.customer_target || 2000, f = n => n.toLocaleString('en-IN');
  const goal = (t, n, of, s) => `<div><b class="bd-gt">${t}</b><div class="bd-pr"><i style="width:${Math.min(100, n / of * 100)}%"></i></div><small>${f(n)} of ${f(of)}. ${n >= of ? 'Target reached.' : s}</small></div>`;
  const days = [...Array(30)].map((_, i) => { const x = new Date(); x.setDate(x.getDate() - 29 + i); return ymd(x); }), tm = Object.fromEntries((d.trend || []).map(t => [t.d, +t.n])), v = days.map(k => tm[k] || 0), mx = Math.max(3, ...v), px = i => (i * 300 / 29).toFixed(1), py = n => (50 - n / mx * 46).toFixed(1);
  return `<div class="bd-gl">${goal('Leads in ' + now.toLocaleDateString('en-GB', { month: 'long' }), lead, lt, day > 2 && lead ? `At this pace ${f(Math.round(lead / day * dim))} by month end.` : f(lt - lead) + ' to go.')}${goal('Customers in ' + now.getFullYear(), cu, ct, f(ct - cu) + ' to go.')}
   <div><div class="bd-tr"><b class="bd-gt">New leads, last 30 days</b><small>${f(v.reduce((a, x) => a + x, 0))} in all, ${v[29]} today</small></div><svg viewBox="0 0 300 54" preserveAspectRatio="none" role="img" aria-label="New leads a day, last 30 days">${days.map((k, i) => `<rect x="${(i * 300 / 29 - 5).toFixed(1)}" y="0" width="10" height="54" fill="transparent"><title>${esc(dmy(k))}: ${v[i]}</title></rect>`).join('')}<polyline points="${v.map((n, i) => px(i) + ',' + py(n)).join(' ')}" fill="none" stroke="var(--pri)" stroke-width="2" stroke-linejoin="round" vector-effect="non-scaling-stroke" pointer-events="none"/></svg><div class="bd-tr"><small>${dshort(days[0])}</small><small>Today</small></div></div></div>`;
}

/* ---- More: what the old page had and is not needed every morning ---- */
function bdMore(box) {
  const d = BD.d, f = n => (+n || 0).toLocaleString('en-IN'), conv = d.leads_all ? Math.round(d.converted / d.leads_all * 1000) / 10 : 0, sec = (t, x, id = '') => `<section class="card bd-c"${id ? ` id="${id}"` : ''}>${t ? `<div class="bd-ch"><h3>${t}</h3></div>` : ''}${x}</section>`;
  const lst = (a, fn, none) => a.length ? `<div class="scroll">${a.map(fn).join('')}</div>` : `<p class="mut">${none}</p>`;
  const nums = [['Active leads', f(d.leads_total), '#/leads'], ['Customers', f(d.cust_total), '#/customers'], ['Leads that became customers', conv + '%', '#/customers'], ...(d.finance ? [['Value of running projects', bdMoney(d.pipeline), '#/projects'], ['Ad spend this month', bdMoney(d.spend_month), '#/ads'], ['Cost per lead this month', d.cpl ? inr(d.cpl) : 'No ad leads', '#/ads']] : [])];
  box.innerHTML = `<div class="bd-nums">${nums.map(n => `<a class="card" href="${n[2]}"><b>${n[1]}</b><span>${n[0]}</span></a>`).join('')}</div><div class="bd-mx">
   ${sec('Where leads come from', bars(d.sources.map(s => [s.s, s.n])))}${sec('Projects by stage', bars(d.stages.map(s => [s.stage, s.n]), S.project_stages))}
   ${sec('Subsidy in progress', lst(d.subsidy_open, p => `<div class="act"><a href="#/subsidy/${+p.id}"><b>${esc(p.title)}</b></a> ${pill(p.subsidy_status, stageCls(p.subsidy_status))} ${p.subsidy_amount ? inr(p.subsidy_amount) : ''}</div>`, 'None'))}
   ${canR('fees') ? sec('', '<p class="mut">Loading…</p>', 'dfeas') : ''}${typeof dashIncShow === 'function' && dashIncShow(ME) ? sec('', '<p class="mut">Loading…</p>', 'dinc') : ''}${d.mail_acc > 0 && canR('email') ? sec('', '<p class="mut">Loading…</p>', 'dmail') : ''}
   ${sec('Recent activity', lst(d.recent, r => `<div class="act"><b>${esc(r.name || r.user)}</b> ${esc(recentTxt(r))} <span class="mut">${esc(r.detail || '')}</span><br><small>${recentWhen(r.created)}</small></div>`, 'No recent activity'))}</div>`;
  if ($('#dfeas')) dashFeas($('#dfeas')); if ($('#dinc')) { $('#dinc').classList.add('dinc'); dashInc($('#dinc')); } if ($('#dmail')) { $('#dmail').classList.add('dmail'); dashMail($('#dmail')); }
}
if (typeof module !== 'undefined') module.exports = { bdMoney, bdSay, bdMix, bdSlowBy, bdN, bdPic };
