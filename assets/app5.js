// Calendar: month / week / day / agenda / team views, events CRUD, drag & drop reschedule, lead appointments, call backs, feasibility end
// dates, leave and holidays, project dates, filters, reminders, Google Calendar link and .ics export.
/* The new calendar (owner, 2026-12-25): the filters sit behind one button, each kind has its own colour, the chosen day's work stands next to
   the month with Call / WhatsApp / Map / Done, and the Team tab shows who is free. On a phone the month and the week show dots, and the
   chosen day is listed under them. */
const CAL = { view: 'month', date: null, hide: new Set(), user: '', sel: null, data: null, fopen: false, h0: 6, h1: 22, ph: null };
const CT = { 'Site visit': 'site', 'Installation': 'inst', 'Follow-up': 'fu', 'Meeting': 'meet', 'KSEB inspection': 'kseb', 'Payment': 'pay', 'Other': 'oth', 'Lead appointment': 'appt', 'Project': 'proj', 'Service': 'svcj', 'Task': 'tskc',
  'Call back': 'cb', 'Feasibility ends': 'feas', 'Leave': 'leave', 'Holiday': 'hol' };
const monday = d => addD(d, -((d.getDay() + 6) % 7));
const mins = t => +t.slice(0, 2) * 60 + +t.slice(3, 5);
const hhmm = m => pad2(Math.floor(m / 60)) + ':' + pad2(m % 60);
const calT = t => hm(t).replace(':00', ''); /* 10 am, 4:30 pm */
const calPh = () => matchMedia('(max-width:760px)').matches;
const DAY0 = 6, DAY1 = 22, HPX = 48; // week/day grid 6am–10pm; it grows when something starts earlier or ends later (CAL.h0 / CAL.h1)
const calHalf = h => h === 'first' ? 'first half' : h === 'second' ? 'second half' : '';

function calRange() {
  const d = CAL.date;
  if (CAL.view === 'month') { const f = monday(new Date(d.getFullYear(), d.getMonth(), 1)); const last = new Date(d.getFullYear(), d.getMonth() + 1, 0); const t = addD(monday(last), 6); return [f, t]; }
  if (CAL.view === 'week' || CAL.view === 'team') { const f = monday(d); return [f, addD(f, 6)]; }
  if (CAL.view === 'day') return [d, d];
  return [d, addD(d, 59)];
}
/* every entry in one shape. who: the person it belongs to (0 = the whole team); name, tel, place: for the quick buttons. all: also the kinds switched off in Filters */
function calItems(all) {
  const D = CAL.data, out = [];
  for (const e of D.events) {
    const sd = e.start.slice(0, 10), ed = (e.end || e.start).slice(0, 10);
    out.push({ kind: 'event', id: e.id, title: e.title, type: e.type, date: sd, endDate: ed < sd ? sd : ed, time: e.all_day ? '' : e.start.slice(11, 16), endTime: !e.all_day && e.end && e.end.length > 10 ? e.end.slice(11, 16) : '', status: e.status, raw: e, can: !!e.can_edit,
      who: +e.user_id || 0, name: e.customer_name || e.lead_name || '', tel: e.phone || '', place: e.location || e.place || '', lead_id: e.lead_id, customer_id: e.customer_id,
      sub: [e.user_name, e.lead_name || e.customer_name || e.project_title, e.location].filter(Boolean).join(' · ') });
  }
  for (const l of D.appts) out.push({ kind: 'appt', id: l.id, title: l.name, type: 'Lead appointment', date: l.appt, endDate: l.appt, time: l.appt_time || '', status: l.status, raw: l, can: !!l.can_edit, who: +l.assigned_to || 0, name: l.name, tel: l.can_edit ? l.phone || '' : '', place: l.city || '', lead_id: l.id,
    sub: [l.appt_note, l.owner_name ? 'Claimed by ' + l.owner_name : 'Unclaimed', l.city, l.phone].filter(Boolean).join(' · ') });
  /* call backs set on a lead; a click opens the call back window, Done clears the reminder */
  for (const l of D.callbacks || []) out.push({ kind: 'cb', id: l.id, title: 'Call back ' + l.name, type: 'Call back', date: l.callback_at.slice(0, 10), endDate: l.callback_at.slice(0, 10), time: l.callback_at.slice(11, 16), raw: l, can: false, who: +l.assigned_to || 0, name: l.name, tel: l.can_edit ? l.phone || '' : '', place: '', lead_id: l.id,
    sub: [l.owner_name, l.callback_note ? '“' + l.callback_note + '”' : ''].filter(Boolean).join(' · ') });
  for (const f of D.feas || []) out.push({ kind: 'feas', id: f.id, title: 'Feasibility ends: ' + f.name, type: 'Feasibility ends', date: f.date, endDate: f.date, time: '', raw: f, can: false, who: 0, name: f.name, tel: f.phone || '', place: '', customer_id: f.id, sub: 'Renew the KSEB payment' });
  for (const p of D.projects) {
    if (p.start) out.push({ kind: 'proj', id: p.id, title: 'Start: ' + (p.customer || p.title), type: 'Project', date: p.start, endDate: p.start, time: '', raw: p, can: false, sub: p.title + ' · ' + p.stage });
    if (p.end) out.push({ kind: 'proj', id: p.id, title: 'Finish: ' + (p.customer || p.title), type: 'Project', date: p.end, endDate: p.end, time: '', raw: p, can: false, sub: p.title + ' · ' + p.stage });
  }
  /* Service desk visits (api/calendar.php svc_jobs): read-only like the project dates; a click opens the job card */
  for (const j of D.svc_jobs || []) out.push({ kind: 'svc', id: j.id, title: j.title, type: 'Service', date: j.date, endDate: j.date, time: '', status: j.status, raw: j, can: false, who: +j.assigned_to || 0, name: j.customer || '', tel: j.phone || '', place: [j.address, j.district].filter(Boolean).join(', '), sub: [j.ticket_no, j.tech, j.district, j.status].filter(Boolean).join(' · ') });
  /* Staff tasks with a due date (api/calendar.php tasks): read-only, never dragged; a click opens the task window (app64.js) */
  for (const t of D.tasks || []) out.push({ kind: 'task', id: t.id, title: t.title, type: 'Task', date: t.due_date, endDate: t.due_date, time: t.due_time || '', status: t.status, raw: t, can: false, who: +t.assigned_to || 0, sub: [t.assigned_name, t.priority !== 'Normal' ? t.priority : '', t.status].filter(Boolean).join(' · ') });
  /* leave: the dates only, the server never sends the type or the reason */
  for (const l of D.leaves || []) out.push({ kind: 'leave', id: l.id, title: l.name + ' on leave', type: 'Leave', date: l.from, endDate: l.to, time: '', raw: l, can: false, who: l.user_id, half: l.half, sub: calHalf(l.half) });
  for (const h of D.holidays || []) out.push({ kind: 'hol', id: 0, title: h.name, type: 'Holiday', date: h.date, endDate: h.date, time: '', raw: h, can: false, who: 0, sub: '' });
  return out.filter(i => all || !CAL.hide.has(i.type)).sort((a, b) => (a.date + (a.time || '00:00')).localeCompare(b.date + (b.time || '00:00')) || 0).sort((a, b) => a.date === b.date ? (a.kind === 'feas') - (b.kind === 'feas') : 0); /* a feasibility date stands after the day's work */
}
const onDay = (it, ds) => it.date <= ds && it.endDate >= ds;
const calSt = i => i.status === 'Done' ? 'done' : i.status === 'Cancelled' ? 'cxl' : '';
const calWhen = i => i.time ? hm(i.time) + (i.endTime ? ' – ' + hm(i.endTime) : '') : 'All day';
/* the words in a small cell: the customer's name first, it is what gets cut last; the colour already says the kind. A title of its own stays as typed */
const calShort = i => i.name && (i.kind !== 'event' || i.title.startsWith(i.type + ' — ')) && i.kind !== 'svc' ? i.name + ' · ' + (i.kind === 'appt' ? 'Appointment' : i.type) : i.title;
const chip = (it, ds) => `<div class="ce t-${CT[it.type] || 'oth'} ${calSt(it)}" draggable="${it.can && (it.kind === 'event' || it.kind === 'appt') && it.date === it.endDate ? 'true' : 'false'}" data-k="${it.kind}" data-id="${it.id}" data-d="${ds || it.date}" title="${esc(it.title + (it.time ? ' · ' + hm(it.time) : '') + (it.sub ? '\n' + it.sub : ''))}">${it.time ? `<b>${calT(it.time)}</b> ` : ''}${esc(calShort(it))}</div>`;

/* the kinds this person can meet, for the Filters */
function calKinds() {
  const D = CAL.data, L = canR('leads'), C = canR('customers') || canR('projects');
  return [...D.types, L && 'Lead appointment', L && 'Call back', C && 'Feasibility ends', canR('projects') && 'Project', ((D.svc_jobs || []).length || canR('service')) && 'Service', ((D.tasks || []).length || canR('tasks')) && 'Task', !BA() && 'Leave', !BA() && 'Holiday'].filter(Boolean);
}
async function pgCalendar() {
  if (!CAL.date) { CAL.date = pdate(today()); CAL.sel = today(); }
  const ph = CAL.ph = calPh(); if (CAL.view === 'team' && (ph || BA())) CAL.view = 'month';
  const [f, t] = calRange();
  CAL.data = await api('calendar', 'list', undefined, `&from=${ymd(f)}&to=${ymd(t)}${CAL.user ? '&user=' + CAL.user : ''}`);
  const w = canW('calendar'), d = CAL.date, v = CAL.view, fm = (x, o) => x.toLocaleDateString('en-GB', o);
  const label = v === 'month' ? fm(d, { month: 'long', year: 'numeric' })
    : v === 'week' || v === 'team' ? `${fm(f, f.getMonth() === t.getMonth() ? { day: 'numeric' } : { day: 'numeric', month: 'short' })} – ${fm(t, ph ? { day: 'numeric', month: 'short' } : { day: 'numeric', month: 'short', year: 'numeric' })}`
    : v === 'day' ? fm(d, ph ? { weekday: 'short', day: 'numeric', month: 'short' } : { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }) : (ph ? 'From ' : 'Next 60 days from ') + fm(d, { day: 'numeric', month: 'short' });
  const tabs = `<div class="tabs u-m0">${[['month', 'Month'], ['week', 'Week'], ['day', 'Day'], ['agenda', ph ? 'List' : 'Agenda'], !ph && !BA() && ['team', 'Team']].filter(Boolean).map(([k, l]) => `<button data-v="${k}" class="${v === k ? 'on' : ''}">${l}</button>`).join('')}</div>`;
  const who = `<select id="cuser" title="Show the work of" aria-label="Show the work of"><option value="">Everyone</option>${CAL.data.users.map(u => `<option value="${u.id}" ${CAL.user == u.id ? 'selected' : ''}>${u.id == ME.id ? 'Me (' + esc(u.name) + ')' : esc(u.name)}</option>`).join('')}</select>`;
  const fb = `<button class="btn sec sm" id="cfb" aria-expanded="${CAL.fopen}"><i class="i i-menu"></i> Filters<em id="cfn" hidden></em></button>`;
  const nt = '<button class="btn sec sm" id="ctoday">Today</button>', pv = '<button class="btn sec sm" id="cprev" title="Previous" aria-label="Previous">‹</button>', nx = '<button class="btn sec sm" id="cnext" title="Next" aria-label="Next">›</button>', lb = `<b class="clabel">${label}</b>`;
  $('#main').innerHTML = `<div class="bar calbar pghd">${ph ? pv + lb + nx + nt : nt + pv + nx + lb + '<span class="sp"></span>' + tabs + (w ? '<button class="btn" id="cnew"><i class="i i-plus"></i> New event</button>' : '')}</div>
   <div class="bar calf">${ph ? tabs + fb : fb + who + '<div class="ckey" id="ckey"></div>'}</div>
   <div class="card calfp" id="cfp" ${CAL.fopen ? '' : 'hidden'}><div class="calfk">${calKinds().map(x => `<button class="cf t-${CT[x]} ${CAL.hide.has(x) ? 'off' : ''}" data-t="${esc(x)}" aria-pressed="${!CAL.hide.has(x)}"><i></i>${esc(x)}</button>`).join('')}</div>
    <div class="calfb">${ph ? who : '<small class="mut">Tap a kind to hide it or show it again.</small><span class="sp"></span>'}<button class="btn sec sm" id="cfa">Show all</button><button class="btn sec sm" id="cics" title="Download these events for another calendar app (.ics)"><i class="i i-download"></i> Download</button></div></div>
   <div class="calwrap v-${v}"><div id="cview" class="cview"></div>${v === 'team' || (ph && (v === 'day' || v === 'agenda')) ? '' : '<div class="cside card" id="cside"></div>'}</div>
   ${ph && w ? '<button class="cfab" id="cnew" title="New event" aria-label="New event"><i class="i i-plus"></i></button>' : ''}`;
  $$('[data-v]').forEach(b => b.onclick = () => { CAL.view = b.dataset.v; if (CAL.sel) CAL.date = pdate(CAL.sel); route(); });
  $('#ctoday').onclick = () => { CAL.date = pdate(today()); CAL.sel = today(); route(); };
  const step = n => { const x = new Date(CAL.date); if (v === 'month') { x.setDate(1); x.setMonth(x.getMonth() + n); } else x.setDate(x.getDate() + n * (v === 'week' || v === 'team' ? 7 : v === 'day' ? 1 : 30)); CAL.date = x; CAL.sel = ymd(x); route(); };
  $('#cprev').onclick = () => step(-1); $('#cnext').onclick = () => step(1);
  $('#cfb').onclick = e => { CAL.fopen = !CAL.fopen; $('#cfp').hidden = !CAL.fopen; e.currentTarget.setAttribute('aria-expanded', CAL.fopen); drawCal(); };
  $$('.calfk .cf').forEach(b => b.onclick = () => { const x = b.dataset.t, off = !CAL.hide.has(x); off ? CAL.hide.add(x) : CAL.hide.delete(x); b.classList.toggle('off', off); b.setAttribute('aria-pressed', !off); drawCal(); });
  $('#cfa').onclick = () => { CAL.hide.clear(); $$('.calfk .cf').forEach(b => { b.classList.remove('off'); b.setAttribute('aria-pressed', 'true'); }); drawCal(); };
  $('#cuser').onchange = e => { CAL.user = e.target.value; route(); };
  $('#cics').onclick = exportIcs;
  if ($('#cnew')) $('#cnew').onclick = () => evModal({ start: CAL.sel || today() });
  drawCal();
}

function drawCal() {
  const items = calItems(), box = $('#cview'), v = CAL.view, ph = CAL.ph; if (!box) return;
  box.style.height = box.style.maxHeight = '';
  if (v === 'month' || (v === 'week' && ph)) drawMonth(box, items); else if (v === 'agenda') drawAgenda(box, items); else if (v === 'team') drawTeam(box); else drawWeek(box, items);
  drawSide(items); bindItems(box);
  const n = $('#cfn'); if (n) { n.hidden = !CAL.hide.size; n.textContent = CAL.hide.size; n.title = CAL.hide.size + ' hidden'; }
  const key = $('#ckey'); if (key) { const on = new Set(items.map(i => i.type)); key.innerHTML = calKinds().filter(x => on.has(x) && x !== 'Holiday').map(x => `<span class="t-${CT[x]}"><i></i>${esc(x)}</span>`).join(''); }
  requestAnimationFrame(() => { autoFit(); if (v === 'month' && !ph) { box.style.height = box.style.maxHeight; fitMonth(); } });
}
/* the month; on a phone (also for the week) small cells with a dot per kind, the day itself is listed below */
function drawMonth(box, items) {
  const [f, t] = calRange(), cur = CAL.date.getMonth(), td = today(), ph = CAL.ph, wk = CAL.view === 'week'; let cells = '';
  for (let d = new Date(f); d <= t; d = addD(d, 1)) {
    const ds = ymd(d), its = items.filter(i => onDay(i, ds)), hol = its.find(i => i.kind === 'hol'), evs = its.filter(i => i.kind !== 'hol'), full = d.toLocaleDateString('en-GB', { day: 'numeric', month: 'long' });
    const body = ph ? `<div class="cdots">${[...new Set(evs.map(i => CT[i.type] || 'oth'))].slice(0, 4).map(k => `<i class="t-${k}"></i>`).join('')}</div>` : `<div class="cevs">${evs.map(i => chip(i, ds)).join('')}</div><button class="cmore hide" data-more="${ds}"></button>`;
    cells += `<div class="cd2 ${!wk && d.getMonth() !== cur ? 'out' : ''} ${ds === td ? 'tdy' : ''} ${ds === CAL.sel ? 'sel' : ''} ${hol ? 'hol' : ''}" data-day="${ds}"${ph ? ` role="button" tabindex="0" aria-label="${esc(full + ', ' + evs.length + ' scheduled' + (hol ? ', holiday: ' + hol.title : ''))}"` : ''}><div class="cdn"><span>${d.getDate()}</span>${hol && !ph ? `<em title="${esc(hol.title)}">${esc(hol.title)}</em>` : ''}</div>${body}</div>`;
  }
  box.className = 'cview month' + (ph ? ' ph' : ' fitbox');
  box.innerHTML = `<div class="cmh">${['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map(x => `<div>${ph ? x[0] : x}</div>`).join('')}</div><div class="cmg" style="grid-template-rows:repeat(${Math.round((t - f) / 864e5 + 1) / 7},1fr)">${cells}</div>`;
  $$('.cd2', box).forEach(c => {
    c.onclick = e => { if (e.target.closest('.ce,.cmore')) return; CAL.sel = c.dataset.day; $$('.cd2.sel', box).forEach(x => x.classList.remove('sel')); c.classList.add('sel'); drawSide(calItems()); };
    c.ondblclick = e => { if (!ph && !e.target.closest('.ce') && canW('calendar')) evModal({ start: c.dataset.day }); };
    if (ph) c.onkeydown = e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); c.click(); } };
  });
  $$('.cmore', box).forEach(b => b.onclick = () => { CAL.sel = b.dataset.more; CAL.date = pdate(CAL.sel); CAL.view = 'day'; route(); });
  if (!ph) dropTargets($$('.cd2', box), c => c.dataset.day, null);
}
// show as many chips as fit in each cell, then "+N more"
function fitMonth() {
  $$('.cd2').forEach(c => {
    const list = $('.cevs', c); if (!list) return; const evs = [...list.children], more = $('.cmore', c); evs.forEach(e => e.style.display = '');
    more.classList.add('hide'); const room = c.clientHeight - $('.cdn', c).offsetHeight - 6; let used = 0, shown = 0;
    for (const e of evs) { used += e.offsetHeight + 3; if (used > room - (shown < evs.length - 1 ? 20 : 0) && shown < evs.length) { e.style.display = 'none'; } else shown++; }
    if (shown < evs.length) { more.textContent = '+' + (evs.length - shown) + ' more'; more.classList.remove('hide'); }
  });
}
/* entries with a time on one day, each with its lane: only those that overlap share the width (one busy hour used to squeeze the whole day) */
function calLanes(items, ds) {
  const ev = items.filter(i => i.date === ds && i.time).map(i => { const s = mins(i.time); return { ...i, s, e: i.endDate > ds ? Math.max(s + 60, DAY1 * 60) : i.endTime ? Math.max(mins(i.endTime), s + 30) : s + 60 }; }).sort((a, b) => a.s - b.s);
  let group = [], lanes = [], end = -1; const close = () => { group.forEach(x => x.n = lanes.length); group = []; lanes = []; };
  for (const x of ev) { if (x.s >= end) close(); let k = lanes.findIndex(z => z <= x.s); if (k < 0) { k = lanes.length; lanes.push(0); } lanes[k] = x.e; x.lane = k; group.push(x); end = Math.max(end, x.e); }
  close(); return ev;
}
/* first and last hour of the grid: 6 am to 10 pm, more when something lies outside */
function calHours(items, days) {
  const ev = days.flatMap(ds => calLanes(items, ds));
  return [Math.min(DAY0, ...ev.map(x => Math.floor(x.s / 60))), Math.min(24, Math.max(DAY1, ...ev.map(x => Math.ceil(x.e / 60))))];
}
/* where the red "now" line goes (px from the top), or null when it is earlier or later than the hours shown */
const calNowTop = (now, h0, h1) => now < h0 * 60 || now > h1 * 60 ? null : (now - h0 * 60) / 60 * HPX;
function drawWeek(box, items) {
  const [f, t] = calRange(), days = []; for (let d = new Date(f); d <= t; d = addD(d, 1)) days.push(ymd(d));
  const [h0, h1] = [CAL.h0, CAL.h1] = calHours(items, days), td = today(), H = h1 - h0, nw = new Date(), nowY = calNowTop(nw.getHours() * 60 + nw.getMinutes(), h0, h1);
  box.className = 'cview fitbox week';
  const allday = ds => items.filter(i => onDay(i, ds) && (!i.time || i.date < ds)); /* also the later days of an entry over several days */
  box.innerHTML = `<div class="cwh" style="grid-template-columns:56px repeat(${days.length},1fr)"><div></div>${days.map(ds => `<div class="${ds === td ? 'tdy' : ''}" data-day="${ds}"><small>${pdate(ds).toLocaleDateString('en-GB', { weekday: 'short' })}</small><b>${pdate(ds).getDate()}</b></div>`).join('')}</div>
   <div class="cwa" style="grid-template-columns:56px repeat(${days.length},1fr)"><div class="mut">all-day</div>${days.map(ds => `<div class="cwad" data-day="${ds}">${allday(ds).map(i => chip(i, ds)).join('')}</div>`).join('')}</div>
   <div class="cwb" style="grid-template-columns:56px repeat(${days.length},1fr)"><div class="cwt">${Array.from({ length: H }, (_, h) => `<div style="height:${HPX}px">${calT(pad2(h0 + h) + ':00')}</div>`).join('')}</div>
    ${days.map(ds => `<div class="cwc ${ds === td ? 'tdy' : ''}" data-day="${ds}" style="height:${H * HPX}px">${Array.from({ length: H }, (_, h) => `<div class="cws" style="top:${h * HPX}px;height:${HPX}px"></div>`).join('')}
      ${calLanes(items, ds).map(x => { const top = (x.s - h0 * 60) / 60 * HPX, h = Math.max(22, (Math.min(x.e, h1 * 60) - x.s) / 60 * HPX - 2); return `<div class="cwe-wrap" style="top:${top}px;height:${h}px;left:calc(${x.lane / x.n * 100}% + 2px);width:calc(${100 / x.n}% - 4px)">${chip(x, ds).replace('class="ce', 'class="ce cwe')}</div>`; }).join('')}
      ${ds === td && nowY !== null ? `<div class="cnow" style="top:${nowY}px"></div>` : ''}</div>`).join('')}</div>`;
  const at = (c, e, step, rnd) => Math.min(h1 * 60 - step, Math.max(h0 * 60, rnd((h0 * 60 + (e.clientY - c.getBoundingClientRect().top) / HPX * 60) / step) * step));
  $$('.cwc', box).forEach(c => {
    c.onclick = e => { if (e.target.closest('.ce') || !canW('calendar')) return; evModal({ start: c.dataset.day + 'T' + hhmm(at(c, e, 30, Math.floor)) }); };
  });
  $$('.cwh [data-day]', box).forEach(h => h.onclick = () => { CAL.sel = h.dataset.day; CAL.date = pdate(CAL.sel); CAL.view = 'day'; route(); });
  $$('.cwad', box).forEach(c => c.ondblclick = e => { if (!e.target.closest('.ce') && canW('calendar')) evModal({ start: c.dataset.day }); });
  dropTargets($$('.cwc', box), c => c.dataset.day, (c, e) => hhmm(at(c, e, 15, Math.round)));
  dropTargets($$('.cwad', box), c => c.dataset.day, null);
  box.scrollTop = Math.max(0, ((CAL.view === 'day' || days.includes(td) ? Math.min(nw.getHours(), 17) : 8) - h0 - 1) * HPX);
}
function drawAgenda(box, items) {
  const [f, t] = calRange(), groups = []; box.className = 'cview fitbox agenda';
  for (let d = new Date(f); d <= t; d = addD(d, 1)) { const ds = ymd(d), its = items.filter(i => onDay(i, ds)); if (its.length) groups.push([ds, its]); }
  if (CAL.ph) { /* phone: the same cards as under the month */
    box.className = 'cview cards'; box.innerHTML = groups.map(([ds, its]) => `<h3>${ds === today() ? 'Today, ' : ''}${pdate(ds).toLocaleDateString('en-GB', { weekday: ds === today() ? 'short' : 'long', day: 'numeric', month: 'long' })}</h3>${its.map(i => calCard(i, ds)).join('')}`).join('') || '<p class="mut">Nothing scheduled in the next 60 days.</p>';
    return bindCards(box, items);
  }
  box.innerHTML = groups.map(([ds, its]) => `<div class="cag"><div class="cagd ${ds === today() ? 'tdy' : ''}"><b>${pdate(ds).getDate()}</b><small>${pdate(ds).toLocaleDateString('en-GB', { weekday: 'short', month: 'short' })}</small></div><div class="cagl">${its.map(i => `<div class="cagi" data-k="${i.kind}" data-id="${i.id}"><span class="cagt">${calWhen(i)}</span><span class="cf t-${CT[i.type]}"><i></i>${esc(i.type)}</span><span class="cagx"><b class="${calSt(i)}">${esc(i.title)}</b><small class="mut">${esc(i.sub || '')}</small></span>${i.kind === 'event' && i.status && i.status !== 'Scheduled' ? pill(i.status, i.status === 'Done' ? 'g' : 'r') : ''}</div>`).join('')}</div></div>`).join('')
    || '<p class="mut u-p20">Nothing scheduled in the next 60 days.</p>';
}

/* ---- Team: one row per person, one column per day. Green "Free", grey stripes for leave and holidays, red when two jobs overlap. ---- */
/* the jobs (events and lead appointments with a time, not done or cancelled) that overlap on one day */
function calClash(items, ds) {
  const j = items.filter(i => i.time && (i.kind === 'event' || i.kind === 'appt' || i.kind === 'busy') && !calSt(i) && onDay(i, ds)).map(i => { const s = mins(i.time); return { i, s, e: i.endTime && mins(i.endTime) > s ? mins(i.endTime) : s + 60 }; });
  return new Set(j.filter(a => j.some(b => a !== b && a.s < b.e && b.s < a.e)).map(a => a.i));
}
function drawTeam(box) {
  const D = CAL.data, [f, t] = calRange(), td = today(), w = canW('calendar'), all = calItems(true);
  /* a colleague's own entry, which this person may not see: the time only */
  for (const b of D.busy || []) all.push({ kind: 'busy', id: 0, title: 'Busy', type: 'Other', date: b.start.slice(0, 10), endDate: (b.end || b.start).slice(0, 10), time: b.all_day ? '' : b.start.slice(11, 16), endTime: !b.all_day && b.end.length > 10 ? b.end.slice(11, 16) : '', who: b.user_id, sub: 'This work is private' });
  const mine = (u, ds) => all.filter(i => i.who === u && onDay(i, ds) && i.kind !== 'leave').sort((a, b) => a.time.localeCompare(b.time));
  let days = []; for (let d = new Date(f); d <= t; d = addD(d, 1)) days.push(ymd(d));
  const team = i => !i.who && i.kind === 'event', off = new Set(D.week_off || []);
  days = days.filter(ds => !off.has(pdate(ds).getDay()) || all.some(i => onDay(i, ds) && (i.who && i.kind !== 'leave' || team(i)))); /* the weekly day off only when somebody works */
  const cell = (its, ds, u) => {
    const leave = u && all.find(i => i.kind === 'leave' && i.who === u && onDay(i, ds)), hol = all.find(i => i.kind === 'hol' && onDay(i, ds)), full = leave && !leave.half, bad = u ? calClash(its, ds) : new Set();
    const see = its.filter(i => !CAL.hide.has(i.type)), jobs = its.filter(i => !calSt(i) && i.kind !== 'task' && i.kind !== 'cb');
    const top = full ? '<b class="ctof">On leave</b>' : hol ? `<b class="ctof" title="${esc(hol.title)}">Holiday</b>` : leave ? `<b class="ctof">On leave, ${calHalf(leave.half)}</b>` : '';
    const warn = bad.size ? 'Two jobs at the same time' : full && jobs.length ? 'Has work on a leave day' : '';
    const free = !top && !its.length && u, add = w && ds >= td;
    return `<div class="ctc ${full || (hol && !its.length) ? 'off' : ''} ${warn ? 'bad' : ''} ${ds === td ? 'tdy' : ''}" data-day="${ds}" data-u="${u}">${top}${see.map(i => chip(i, ds)).join('')}${see.length < its.length ? `<small class="mut">${its.length - see.length} hidden by Filters</small>` : ''}${warn ? `<span class="ctw"><i class="i i-alert"></i> ${warn}</span>` : ''}${free ? (add ? `<button class="ctf" data-free title="Add work">Free</button>` : `<span class="ctf${ds < td ? ' old' : ''}">Free</span>`) : ''}</div>`;
  };
  const people = D.users.filter(u => u.role !== 'ba' && (!CAL.user || u.id == CAL.user)), every = CAL.user ? [] : all.filter(team);
  const role = r => { const s = String(r || '').replace(/_/g, ' '); return s.charAt(0).toUpperCase() + s.slice(1); }, ini = n => n.split(/\s+/).filter(Boolean).slice(0, 2).map(x => x[0]).join('').toUpperCase();
  box.className = 'cview fitbox team';
  box.innerHTML = `<div class="ctg" style="grid-template-columns:190px repeat(${days.length},minmax(0,1fr));min-width:${190 + days.length * 135}px"><div class="cth">Person</div>${days.map(ds => `<div class="cth ${ds === td ? 'tdy' : ''}">${pdate(ds).toLocaleDateString('en-GB', { weekday: 'short' })} ${pdate(ds).getDate()}</div>`).join('')}
   ${every.length ? `<div class="ctp"><span class="cta"><i class="i i-users"></i></span><span><b>Whole team</b></span></div>${days.map(ds => cell(every.filter(i => onDay(i, ds)), ds, 0)).join('')}` : ''}
   ${people.map(u => `<div class="ctp"><span class="cta">${esc(ini(u.name))}</span><span><b>${esc(u.name)}</b><small>${esc(role(u.role))}</small></span></div>${days.map(ds => cell(mine(+u.id, ds), ds, +u.id)).join('')}`).join('')}</div>`;
  $$('[data-free]', box).forEach(b => b.onclick = () => { const c = b.closest('.ctc'); CAL.sel = c.dataset.day; evModal({ start: c.dataset.day, user_id: +c.dataset.u }); });
}

/* one piece of work of the chosen day, with what can be done about it straight away */
function calCard(i, ds) {
  const n = String(i.tel || ''), tel = /•/.test(n) || !/\d{6}/.test(n) ? '' : n.replace(/[^\d+]/g, ''), done = i.can && i.kind === 'event' && i.status === 'Scheduled' || i.kind === 'cb' && i.raw.can_edit;
  const map = i.place && (i.kind === 'event' || i.kind === 'appt' || i.kind === 'svc') ? /^https?:\/\//i.test(i.place) ? i.place : 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(i.place) : '';
  const btns = [tel && `<a href="tel:${esc(tel)}">Call</a>`, tel && !BA() && '<button type="button" data-q="wa">WhatsApp</button>', map && `<a href="${esc(map)}" target="_blank" rel="noopener">Map</a>`, done && '<button type="button" class="d" data-q="done">Done</button>'].filter(Boolean);
  const late = i.kind === 'feas' && ds < today();
  return `<div class="cjob t-${CT[i.type] || 'oth'}" data-k="${i.kind}" data-id="${i.id}"><b class="${calSt(i)}">${i.time && i.date === ds ? hm(i.time) + ' · ' : ''}${esc(i.kind === 'feas' && late ? 'Feasibility ended: ' + i.name : i.title)}</b><small>${esc([/^(Leave|Feasibility ends|Call back)$/.test(i.type) || i.title.startsWith(i.type) ? '' : i.type, i.endTime && i.date === i.endDate ? 'until ' + hm(i.endTime) : '', i.kind === 'event' ? [i.raw.user_name || 'Whole team', i.name && !i.title.includes(i.name) ? i.name : i.name ? '' : i.raw.project_title, /^https?:/i.test(i.place) ? '' : i.place].filter(Boolean).join(' · ') : i.sub].filter(Boolean).join(' · '))}</small>${btns.length ? `<div class="cjq">${btns.join('')}</div>` : ''}</div>`;
}
function drawSide(items) {
  const ds = CAL.sel || today(), its = items.filter(i => onDay(i, ds)), side = $('#cside'), ph = CAL.ph; if (!side) return;
  const up = ph ? [] : items.filter(i => i.date > ds && i.kind !== 'leave').slice(0, 6), add = canW('calendar') && !ph;
  side.innerHTML = `<div class="ch"><h3>${pdate(ds).toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long' })}</h3>${add ? '<button class="btn sm" id="sadd"><i class="i i-plus"></i> Add</button>' : ''}</div>
   ${its.map(i => calCard(i, ds)).join('') || `<p class="mut u-fs13">Nothing scheduled.${canW('calendar') ? ph ? ' Tap + to add work.' : ' Double-click a day to add an event.' : ''}</p>`}
   ${up.length ? `<h3 style="margin-top:18px">Coming up</h3>${up.map(i => `<div class="sitem" data-k="${i.kind}" data-id="${i.id}"><span class="sdot t-${CT[i.type]}"></span><div><b>${esc(i.title)}</b><small>${pdate(i.date).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' })}${i.time ? ' · ' + hm(i.time) : ''} · ${esc(i.type)}</small></div></div>`).join('')}` : ''}`;
  if ($('#sadd')) $('#sadd').onclick = () => evModal({ start: ds });
  bindItems(side); bindCards(side, its);
}
function bindCards(root, its) {
  $$('.cjq', root).forEach(q => { const c = q.closest('.cjob'), i = its.find(x => x.kind === c.dataset.k && x.id == c.dataset.id);
    q.onclick = e => e.stopPropagation(); /* a tap between the buttons must not open the entry */
    const wa = $('[data-q=wa]', q), dn = $('[data-q=done]', q);
    if (wa) wa.onclick = () => waOpen({ name: i.name, phone: i.tel, lead_id: i.lead_id || undefined, customer_id: i.customer_id || undefined });
    if (dn) dn.onclick = async () => { dn.disabled = true; try { if (i.kind === 'cb') await api('leads', 'callback', { id: i.id, at: '', note: '', done: 1 }); else await api('calendar', 'status', { id: i.id, status: 'Done' }); } catch (x) { dn.disabled = false; return; } toast(i.kind === 'cb' ? 'Call back done' : 'Marked done'); route(); }; });
}
function bindItems(root) {
  const again = () => { if (location.hash.startsWith('#/calendar')) route(); };
  $$('.ce,.sitem,.cagi,.cjob', root).forEach(el => el.onclick = e => {
    e.stopPropagation(); const k = el.dataset.k, id = +el.dataset.id;
    if (k === 'event') evModal(CAL.data.events.find(x => x.id === id));
    if (k === 'appt') leadModal(id);
    if (k === 'cb') { const l = (CAL.data.callbacks || []).find(x => x.id === id); if (l) l.can_edit ? callbackBox(l, again) : leadModal(id); }
    if (k === 'feas') location.hash = canR('customers') ? '#/customers/' + id : '#/projects';
    if (k === 'leave' && canW('leaves')) location.hash = '#/leaves';
    if (k === 'proj') { TAB.proj = 'overview'; location.hash = '#/projects/' + id; }
    if (k === 'svc') { const j = (CAL.data.svc_jobs || []).find(x => x.id === id); if (j) location.hash = j.link; }
    if (k === 'task') { if (typeof tskOpen === 'function') tskOpen(id, null, again); else location.hash = '#/tasks/' + id; }
  });
  $$('.ce[draggable=true]', root).forEach(el => el.ondragstart = e => { e.dataTransfer.setData('text/plain', JSON.stringify({ k: el.dataset.k, id: +el.dataset.id, from: el.dataset.d })); e.dataTransfer.effectAllowed = 'move'; });
}
function dropTargets(cells, dayOf, timeOf) {
  cells.forEach(c => {
    c.ondragover = e => { e.preventDefault(); c.classList.add('drop'); };
    c.ondragleave = () => c.classList.remove('drop');
    c.ondrop = async e => {
      e.preventDefault(); c.classList.remove('drop');
      let p; try { p = JSON.parse(e.dataTransfer.getData('text/plain')); } catch (x) { return; }
      const day = dayOf(c), tm = timeOf ? timeOf(c, e) : null;
      if (p.k === 'appt') { if (day === p.from) return; await api('calendar', 'move', { kind: 'appt', id: p.id, start: day }); toast('Appointment moved to ' + pdate(day).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })); return route(); }
      const ev = CAL.data.events.find(x => x.id === p.id); if (!ev) return;
      const oldT = ev.all_day ? '' : ev.start.slice(11, 16), newT = tm || oldT;
      if (day === p.from && newT === oldT) return;
      let start = day + (ev.all_day && !tm ? '' : 'T' + (newT || '09:00')), end = '';
      if (ev.end) { const dur = (new Date(ev.end.length > 10 ? ev.end : ev.end + 'T00:00') - new Date(ev.start.length > 10 ? ev.start : ev.start + 'T00:00')); const ne = new Date(new Date(start.length > 10 ? start : start + 'T00:00').getTime() + dur); end = ev.end.length > 10 || start.length > 10 ? ymd(ne) + 'T' + pad2(ne.getHours()) + ':' + pad2(ne.getMinutes()) : ymd(ne); }
      if (tm && ev.all_day) { await api('calendar', 'save', { ...ev, all_day: 0, start, end: '' }); } else await api('calendar', 'move', { id: ev.id, start, end });
      toast('Event moved'); route();
    };
  });
}

/* the event window (owner, 2026-12-25, shorter): what, customer or lead (found by name or phone), when, who; the rest under "More options".
   It says when the person already has a job or is on leave at that time, and who is free; saving stays possible. ev: an event, or for a new
   one {start, user_id}. */
const EV_CHIPS = [['Site visit', 'Site visit'], ['Installation', 'Installation'], ['Meeting', 'Meeting'], ['KSEB inspection', 'KSEB'], ['', 'Other']];
async function evModal(ev) {
  ev = ev || {}; const isNew = !ev.id, w = isNew ? canW('calendar') : !!ev.can_edit, types = CAL.data ? CAL.data.types : Object.keys(CT).slice(0, 7), users = CAL.data ? CAL.data.users : [];
  const s = ev.start || today(), e = ev.end || '', td = today(), tmr = ymd(addD(pdate(td), 1)), dm = d => pdate(d).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
  let type = ev.type || 'Site visit', all = !isNew && !!ev.all_day, pick = null, auto = '', turn = 0, tmo = 0;
  const main = EV_CHIPS.map(x => x[0]).filter(Boolean), rest = types.filter(x => !main.includes(x)), sT = s.length > 10 ? s.slice(11, 16) : '10:00';
  const plus = (d, t, m) => { const x = new Date(pdate(d).getTime()); x.setMinutes(mins(t) + m); return [ymd(x), pad2(x.getHours()) + ':' + pad2(x.getMinutes())]; };
  const end0 = e ? [e.slice(0, 10), e.length > 10 ? e.slice(11, 16) : plus(s, sT, 60)[1]] : all ? [s.slice(0, 10), plus(s, sT, 60)[1]] : plus(s, sT, 60);
  if (!isNew && (ev.customer_id || ev.lead_id)) pick = { k: ev.customer_id ? 'c' : 'l', id: ev.customer_id || ev.lead_id, name: ev.customer_name || ev.lead_name || '', phone: ev.phone || '', place: ev.place || '', projects: [], same: 1 };
  const m = modal(`<h2 class="u-mt0">${isNew ? 'New event' : 'Event'}</h2><div class="evm">
   <label>What</label><div class="evr" id="ety">${EV_CHIPS.map(([k, l]) => `<button type="button" data-ty="${k}">${l}</button>`).join('')}</div><div class="evr sub" id="eto">${rest.map(x => `<button type="button" data-ty2="${esc(x)}">${esc(x === 'Other' ? 'Something else' : x)}</button>`).join('')}</div>
   <div id="etw"><label for="et">Title</label><input id="et" value="${esc(ev.title || '')}" maxlength="200" ${SPELL}></div>
   <label for="ewq">Customer or lead</label><div class="evw"><input id="ewq" autocomplete="off" placeholder="Type a name or phone number"><div class="evp" id="ewp" hidden></div><div class="evl" id="ewl" hidden></div></div>
   <label>When</label><div class="evr" id="ewd"><button type="button" data-d="${td}">Today</button><button type="button" data-d="${tmr}">Tomorrow</button><button type="button" id="epk">Pick a date</button><input type="date" id="esd" aria-label="Date" value="${s.slice(0, 10)}"><input type="time" id="est" aria-label="Time" step="900" value="${sT}"><button type="button" id="ead">All day</button></div>
   <label for="eu">Who</label><select id="eu"><option value="">Whole team</option>${users.map(u => `<option value="${u.id}" ${(ev.user_id ?? (isNew ? ME.id : '')) == u.id ? 'selected' : ''}>${u.id == ME.id ? 'Me (' + esc(u.name) + ')' : esc(u.name)}</option>`).join('')}</select>
   <div class="evc" id="ecl" role="status" hidden></div>
   <details class="evo" id="emo" ${!isNew && (ev.location || ev.notes || ev.project_id || ev.status !== 'Scheduled') ? 'open' : ''}><summary>More options <span>(reminder, place, notes)</span></summary><div class="two">
    <div><label for="eed">Ends</label><input type="date" id="eed" value="${end0[0]}"></div><div class="tm"><label for="eet">End time</label><input type="time" id="eet" step="900" value="${end0[1]}"></div>
    <div><label for="er">Reminder</label><select id="er">${[[0, 'None'], [5, '5 min before'], [10, '10 min before'], [15, '15 min before'], [30, '30 min before'], [60, '1 hour before'], [1440, '1 day before']].map(([v, t]) => `<option value="${v}" ${(ev.remind ?? 10) == v ? 'selected' : ''}>${t}</option>`).join('')}</select></div>
    <div id="epw" hidden><label for="ep">Project</label><select id="ep"></select></div>
    ${isNew ? '' : `<div><label for="es">Status</label><select id="es">${['Scheduled', 'Done', 'Cancelled'].map(x => `<option ${ev.status === x ? 'selected' : ''}>${x}</option>`).join('')}</select></div>`}
    <div class="full"><label for="eloc">Place</label><input id="eloc" value="${esc(ev.location || '')}" placeholder="Address or Google Maps link"></div>
    <div class="full"><label for="en">Notes</label><textarea id="en" rows="3" ${SPELL}>${esc(ev.notes || '')}</textarea></div>${isNew || !ev.created_by_name ? '' : `<p class="mut full u-m0">Added by ${esc(ev.created_by_name)}</p>`}</div></details></div>
   <div class="bar u-mt14">${w ? '<button class="btn" id="esv">Save</button>' : '<button class="btn sec" id="ecx">Close</button>'}
    ${!isNew && w && ev.status !== 'Done' ? '<button class="btn sec" id="edone"><i class="i i-check"></i> Mark done</button>' : ''}
    ${!isNew ? '<a class="btn sec" id="egc" target="_blank" title="Add to Google Calendar"><i class="i i-calendar"></i> Google</a>' : ''}
    ${!isNew && ev.location ? `<a class="btn sec" target="_blank" href="${/^https?:\/\//i.test(ev.location) ? esc(ev.location) : 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(ev.location)}"><i class="i i-target"></i> Map</a>` : ''}
    <span class="sp"></span>${!isNew && w ? '<button class="btn bad" id="edl">Delete</button>' : ''}</div>`);
  m.classList.add('evmo'); const X = k => $('#' + k, m), D = X('esd'), T = X('est');
  /* the length stays the same when the start moves */
  let len = (pdate(end0[0]) - pdate(s)) / 60000 + (all ? 0 : mins(end0[1]) - mins(sT));
  const autoT = () => { const n = pick ? pick.name : X('ewq').value.trim(); return type + (n ? ' — ' + n : ''); };
  const paint = () => {
    const other = rest.includes(type);
    $$('[data-ty]', m).forEach(b => b.classList.toggle('on', b.dataset.ty ? b.dataset.ty === type : other)); X('eto').hidden = !other; $$('[data-ty2]', m).forEach(b => b.classList.toggle('on', b.dataset.ty2 === type));
    X('etw').hidden = isNew && !other && type !== 'Meeting'; X('et').placeholder = autoT();
    const d = D.value, far = d !== td && d !== tmr; $$('[data-d]', m).forEach(b => b.classList.toggle('on', b.dataset.d === d && !D.dataset.open)); X('epk').hidden = far || !!D.dataset.open; D.hidden = !far && !D.dataset.open;
    X('ead').classList.toggle('on', all); T.hidden = all; $$('.tm', m).forEach(x => x.hidden = all);
    X('ewp').hidden = !pick; X('ewq').hidden = !!pick;
    if (pick) { X('ewp').innerHTML = `<span><b>${esc(pick.name)}</b><small>${esc([pick.k === 'c' ? 'Customer' : 'Lead', pick.place].filter(Boolean).join(' · '))}</small></span>${w ? '<button type="button" title="Choose someone else" aria-label="Choose someone else"><i class="i i-x"></i></button>' : ''}`;
      const x = $('#ewp button', m); if (x) x.onclick = () => { if (auto && X('eloc').value === auto) X('eloc').value = ''; pick = null; projs([]); paint(); X('ewq').value = ''; X('ewq').focus(); }; }
  };
  const projs = (list, cur) => { X('epw').hidden = !list.length; X('ep').innerHTML = '<option value="">None</option>' + list.map(p => `<option value="${p.id}" ${cur == p.id ? 'selected' : ''}>${esc(p.title || 'Project')}</option>`).join(''); };
  projs(ev.project_id ? [{ id: ev.project_id, title: ev.project_title }] : [], ev.project_id);
  if (pick && pick.k === 'c' && w) api('calendar', 'who', undefined, '&customer_id=' + pick.id).then(r => { if (r[0] && pick && pick.same) projs(r[0].projects.some(p => p.id == ev.project_id) || !ev.project_id ? r[0].projects : [{ id: ev.project_id, title: ev.project_title }, ...r[0].projects], ev.project_id); }).catch(() => { });
  const choose = r => { pick = r; X('ewl').hidden = true; if (r.place && (!X('eloc').value || X('eloc').value === auto)) X('eloc').value = auto = r.place; projs(r.projects || [], ''); paint(); };
  const find = async () => {
    const q = X('ewq').value.trim(), L = X('ewl'), my = ++turn; X('et').placeholder = autoT(); if (q.length < 2) { L.hidden = true; return; }
    let r; try { r = await api('calendar', 'who', undefined, '&q=' + encodeURIComponent(q)); } catch (x) { return; }
    if (my !== turn || !m.isConnected || pick) return; L.hidden = false;
    L.innerHTML = r.map((x, n) => `<button type="button" data-n="${n}"><b>${esc(x.name)}</b><small>${esc([x.k === 'c' ? 'Customer' : 'Lead', x.phone, x.place].filter(Boolean).join(' · '))}</small></button>`).join('') || `<p>Nobody found. “${esc(q)}” is then used as the name only.</p>`;
    $$('[data-n]', L).forEach(b => b.onclick = () => choose(r[+b.dataset.n]));
  };
  X('ewq').oninput = () => { clearTimeout(tmo); tmo = setTimeout(find, 250); };
  X('ewq').onkeydown = k => { const f = $('#ewl [data-n]', m); if (k.key === 'Enter' && f && !X('ewl').hidden) { k.preventDefault(); f.click(); } };
  const collectEv = () => { const sd = D.value, ed = X('eed').value || sd, typed = X('et').value.trim(), keep = pick && pick.same;
    return { id: ev.id, title: typed || autoT(), type, all_day: all ? 1 : 0, start: all ? sd : sd + 'T' + (T.value || '10:00'), end: all ? (ed !== sd ? ed : '') : ed + 'T' + (X('eet').value || plus(sd, T.value || '10:00', 60)[1]),
      user_id: X('eu').value, lead_id: keep ? ev.lead_id : pick && pick.k === 'l' ? pick.id : '', customer_id: keep ? ev.customer_id : pick && pick.k === 'c' ? pick.id : '', project_id: X('ep').value, remind: X('er').value, location: X('eloc').value, notes: X('en').value, status: X('es')?.value || 'Scheduled' }; };
  /* already a job, on leave or a holiday at that time? */
  let ct = 0, cn = 0; const clash = () => { clearTimeout(ct); ct = setTimeout(async () => {
    const o = collectEv(), B = X('ecl'), my = ++cn; if (!w || !D.value || o.start.slice(0, 10) < td || (o.end && o.end < o.start)) { B.hidden = true; return; }
    let r; try { r = await api('calendar', 'clash', undefined, `&user=${o.user_id || 0}&start=${o.start}&end=${o.end}&all_day=${o.all_day}&id=${ev.id || 0}`); } catch (x) { return; }
    if (my !== cn || !m.isConnected) return;
    const u = users.find(x => x.id == o.user_id), me = u && u.id == ME.id, n = u ? esc(u.name) : '', j = r.jobs[0], L = r.leave;
    const head = L ? `${me ? 'You are' : n + ' is'} on leave ${L.from === L.to ? 'on ' + dm(L.from) : 'from ' + dm(L.from) + ' to ' + dm(L.to)}${L.half ? ' (' + calHalf(L.half) + ')' : ''}` : j ? `${me ? 'You already have' : n + ' already has'} a job ${j.time ? 'at ' + hm(j.time) : 'that day'}` : r.holiday ? `This day is a holiday: ${esc(r.holiday)}` : '';
    const what = j && j.what ? esc(j.what) + (r.jobs.length > 1 ? ` and ${r.jobs.length - 1} more` : '') + '. ' : '';
    B.innerHTML = head ? `<b><i class="i i-alert"></i> ${head}</b><div>${what}${r.free.length ? `${r.free.map(x => esc(x.name)).join(' and ')} ${r.free.length > 1 ? 'are' : 'is'} free at that time.` : ''}</div>${r.free.length ? `<div class="evcb">${r.free.map(x => `<button type="button" data-fr="${x.id}">Choose ${esc(x.name)}</button>`).join('')}</div>` : ''}` : '';
    B.hidden = !head; $$('[data-fr]', B).forEach(b => b.onclick = () => { X('eu').value = b.dataset.fr; clash(); });
  }, 250); };
  const moved = () => { if (!D.value) return; const [d, t] = all ? [ymd(addD(pdate(D.value), Math.round(len / 1440))), X('eet').value] : plus(D.value, T.value || '10:00', len); X('eed').value = d; X('eet').value = t; paint(); clash(); };
  $$('[data-ty]', m).forEach(b => b.onclick = () => { type = b.dataset.ty || (rest.includes(type) ? type : 'Other'); paint(); }); $$('[data-ty2]', m).forEach(b => b.onclick = () => { type = b.dataset.ty2; paint(); });
  $$('[data-d]', m).forEach(b => b.onclick = () => { delete D.dataset.open; D.value = b.dataset.d; moved(); });
  X('epk').onclick = () => { D.dataset.open = 1; paint(); D.focus(); try { D.showPicker(); } catch (x) { } };
  D.onchange = T.onchange = moved; X('eu').onchange = clash;
  X('ead').onclick = () => { all = !all; if (!all) len = len >= 1440 || len < 15 ? 60 : len; else len = len >= 1440 ? len : 0; moved(); };
  X('eed').onchange = X('eet').onchange = () => { if (!X('eed').value) return; len = (pdate(X('eed').value) - pdate(D.value)) / 60000 + (all ? 0 : mins(X('eet').value || '11:00') - mins(T.value || '10:00')); clash(); };
  if (!w) $$('.evm input,.evm select,.evm textarea,.evm .evr button', m).forEach(x => x.disabled = true);
  paint(); clash();
  if (X('ecx')) X('ecx').onclick = () => m.remove();
  const after = () => { if (location.hash.startsWith('#/calendar')) route(); };
  if (X('esv')) X('esv').onclick = async () => { const o = collectEv(); if (!D.value) return sayBad('Pick a date'); if (o.end && o.end < o.start) { X('emo').open = true; return sayBad('The end must be after the start'); } X('esv').disabled = true; try { await api('calendar', 'save', o); } catch (x) { X('esv').disabled = false; return; } m.remove(); toast(isNew ? 'Event added' : 'Event saved'); after(); };
  if (X('edone')) X('edone').onclick = async () => { await api('calendar', 'status', { id: ev.id, status: 'Done' }); m.remove(); toast('Marked done'); route(); };
  if (X('edl')) X('edl').onclick = async () => { if (await ask('Delete this event?')) { await api('calendar', 'delete', { id: ev.id }); m.remove(); toast('Event deleted'); route(); } };
  if (X('egc')) { const o = collectEv(), z = x => x.replace(/[-:]/g, ''), nd = d => ymd(addD(pdate(d), 1)).replace(/-/g, '');
    const dates = o.all_day ? z(o.start) + '/' + (o.end ? nd(o.end) : nd(o.start)) : z(o.start) + '00/' + z(o.end) + '00';
    X('egc').href = `https://calendar.google.com/calendar/render?action=TEMPLATE&text=${encodeURIComponent(o.title)}&dates=${dates}&details=${encodeURIComponent(o.notes || '')}&location=${encodeURIComponent(o.location || '')}&ctz=Asia/Kolkata`; }
}

function exportIcs() {
  const evs = (CAL.data?.events || []).filter(e => !CAL.hide.has(e.type)); if (!evs.length) return toast('No events in this view to export', true);
  const z = x => x.replace(/[-:]/g, ''), esc2 = t => String(t || '').replace(/\\/g, '\\\\').replace(/;/g, '\\;').replace(/,/g, '\\,').replace(/\n/g, '\\n');
  const L = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Jasper Solar//Solarize CRM//EN', 'CALSCALE:GREGORIAN'];
  for (const e of evs) {
    L.push('BEGIN:VEVENT', 'UID:solarize-ev-' + e.id + '@' + location.host, 'DTSTAMP:' + new Date().toISOString().replace(/[-:]/g, '').slice(0, 15) + 'Z');
    if (e.all_day) { L.push('DTSTART;VALUE=DATE:' + z(e.start.slice(0, 10)), 'DTEND;VALUE=DATE:' + ymd(addD(pdate(e.end || e.start), 1)).replace(/-/g, '')); }
    else { L.push('DTSTART;TZID=Asia/Kolkata:' + z(e.start) + '00', 'DTEND;TZID=Asia/Kolkata:' + z(e.end && e.end.length > 10 ? e.end : e.start.slice(0, 11) + pad2(Math.min(23, +e.start.slice(11, 13) + 1)) + e.start.slice(13)) + '00'); }
    L.push('SUMMARY:' + esc2(e.title), 'CATEGORIES:' + esc2(e.type), 'LOCATION:' + esc2(e.location), 'DESCRIPTION:' + esc2([e.notes, e.user_name && 'Assigned: ' + e.user_name].filter(Boolean).join('\n')), 'STATUS:' + (e.status === 'Cancelled' ? 'CANCELLED' : 'CONFIRMED'), 'END:VEVENT');
  }
  L.push('END:VCALENDAR');
  const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([L.join('\r\n')], { type: 'text/calendar' })); a.download = 'solarize-calendar-' + today() + '.ics'; a.click();
}

// reminders while the CRM is open: toast + sound + desktop notification
let CALUP = [], CALT1 = null, CALT2 = null;
function startCal() {
  clearInterval(CALT1); clearInterval(CALT2); if (!canR('calendar')) return;
  const load = async () => { try { CALUP = await api('calendar', 'upcoming'); } catch (e) { } };
  const tick = () => {
    const now = Date.now(); let seen; try { seen = JSON.parse(sessionStorage.calSeen || '[]'); } catch (e) { seen = []; }
    for (const e of CALUP) {
      if (!+e.remind) continue; const at = new Date(e.start).getTime(), key = e.id + '@' + e.start;
      if (now >= at - e.remind * 60000 && now < at + 5 * 60000 && !seen.includes(key)) {
        seen.push(key); const msg = e.title + ' — ' + hm(e.start.slice(11, 16)) + (e.location ? ' · ' + e.location : '');
        toast('Reminder: ' + msg, false, false);
        try { if ('Notification' in window && Notification.permission === 'granted') new Notification('Solarize reminder', { body: msg, icon: 'assets/logo.png' }); } catch (x) { }
        dropSound();
      }
    }
    try { sessionStorage.calSeen = JSON.stringify(seen.slice(-200)); } catch (e) { }
  };
  load().then(tick); CALT1 = setInterval(load, 5 * 60000); CALT2 = setInterval(tick, 30000);
}
addEventListener('resize', () => { if (!location.hash.startsWith('#/calendar') || CAL.ph === null) return; if (CAL.ph !== calPh() && !$('.modal')) return route(); /* a phone or a window turned or made wider: the other layout */
  if (CAL.view === 'month' && !CAL.ph) requestAnimationFrame(() => requestAnimationFrame(() => { const b = $('#cview'); if (b) { b.style.height = b.style.maxHeight; fitMonth(); } })); });
