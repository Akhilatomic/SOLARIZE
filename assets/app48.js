// Solarize CRM - feasibility about to expire: the CRM's own pop-up with a warning sound (owner's rule 2026-11-20)
/* For staff with Finance fee access. Every paid KSEB feasibility with 3 days or fewer left (Settings › Rules: feasibility alert days)
   shows in one pop-up; it comes back every 3 hours (counted per person on the server, so every tab and device agrees) until the
   person dismisses a customer's one, or that feasibility is renewed (a new payment date), the registration fee is paid or the
   project completes. "Remind me in 3 hours" just closes it for now. Checked when the CRM opens and every 5 minutes after that. */
const FEASPOP = { t: null, open: false, busy: false, next: 0 };
function startFeasPop() {
  if (typeof FRAME !== 'undefined' && FRAME) return; /* menu tabs: only the outer window asks, so it shows once */
  if (!canR('fees')) return;
  clearInterval(FEASPOP.t); FEASPOP.t = setInterval(feasPopCheck, 20000);
  setTimeout(feasPopCheck, 4000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) { FEASPOP.next = 0; feasPopCheck(); } });
}
async function feasPopCheck() {
  if (FEASPOP.open || FEASPOP.busy || document.hidden || Date.now() < FEASPOP.next || !ME || !canR('fees') || !popFree()) return; /* popFree: one at a time, 1 minute apart (app3.js) */
  FEASPOP.busy = true;
  try {
    const d = await api('fees', 'feas_alerts'); FEASPOP.next = Date.now() + 5 * 60000;
    if (!d.rows || !d.rows.length || d.now - d.seen < d.every) return;
    if (popFree()) feasPopShow(d); else FEASPOP.next = 0; /* another one came first */
  } catch (e) { } finally { FEASPOP.busy = false; }
}
/* a short two-tone warning (no sound file needed); follows the bell's sound switch only when it was turned off on purpose */
function feasPopSound() {
  if (typeof SOUND !== 'undefined' && SOUND === false) return;
  try {
    const a = new (window.AudioContext || window.webkitAudioContext)(), g = a.createGain(); g.connect(a.destination);
    [[880, 0], [660, .22], [880, .44], [660, .66]].forEach(([f, t]) => { const o = a.createOscillator(); o.type = 'square'; o.frequency.value = f; o.connect(g); o.start(a.currentTime + t); o.stop(a.currentTime + t + .18); });
    g.gain.setValueAtTime(.06, a.currentTime); g.gain.setValueAtTime(.06, a.currentTime + .84); g.gain.linearRampToValueAtTime(0, a.currentTime + .9);
    setTimeout(() => a.close && a.close(), 1500);
  } catch (e) { }
}
function feasPopShow(d) {
  FEASPOP.open = true;
  const when = n => n <= 0 ? 'Expires today' : n === 1 ? '1 day left' : n + ' days left';
  const m = modal(`<div class="fpw"><div class="fpw-h"><span class="fpw-i"><i class="i i-alert"></i></span><div><h3>Feasibility about to expire</h3>
      <small class="mut">${d.rows.length} customer${d.rows.length === 1 ? '' : 's'} with ${d.warn_days} days or fewer left. Renew the KSEB feasibility payment before it runs out.</small></div></div>
    <div class="fpw-l">${d.rows.map(r => `<div class="fpw-r" data-fid="${r.id}"><div><a href="#/customers/${r.customer_id}" data-go><b>${esc(r.name)}</b></a>
      <small class="mut">${esc([r.phone, r.consumer_no].filter(Boolean).join(' · '))}${r.phone || r.consumer_no ? ' · ' : ''}expires ${dmy(r.expires)}</small></div>
      <span class="pill r">${when(r.days_left)}</span><button class="btn sec sm" type="button" data-dis="${r.id}" title="No more pop-ups for this customer until the feasibility is paid again">Dismiss</button></div>`).join('')}</div>
    <div class="bar fpw-b"><a href="#/fees/feasibility" class="btn sec" data-go>Open Feasibility fee</a><span class="sp"></span>
      <button class="btn sec" id="fpwl" type="button">Remind me in 3 hours</button>${d.rows.length > 1 ? '<button class="btn bad" id="fpwa" type="button">Dismiss all</button>' : ''}</div></div>`);
  m.classList.add('fpwm'); popTake(m);
  let closed = false;
  const close = () => { if (closed) return; closed = true; FEASPOP.open = false; ob.disconnect(); m.remove(); };
  const later = () => { api('fees', 'feas_seen', {}).catch(() => { }); close(); };
  const ob = new MutationObserver(() => { if (!document.body.contains(m)) { if (!closed) { closed = true; FEASPOP.open = false; ob.disconnect(); api('fees', 'feas_seen', {}).catch(() => { }); } } });
  ob.observe(document.body, { childList: true }); /* a click outside or Esc = Remind me later */
  const dismiss = async ids => { try { await api('fees', 'feas_dismiss', { ids }); } catch (e) { return; }
    ids.forEach(id => { const r = $(`[data-fid="${id}"]`, m); if (r) r.remove(); });
    if (!$('.fpw-r', m)) { toast('Feasibility reminders dismissed'); close(); } };
  $$('[data-dis]', m).forEach(b => b.onclick = () => dismiss([+b.dataset.dis]));
  if ($('#fpwa', m)) $('#fpwa', m).onclick = () => dismiss(d.rows.map(r => r.id));
  $('#fpwl', m).onclick = later;
  $$('[data-go]', m).forEach(a => a.addEventListener('click', later));
  m.addEventListener('keydown', e => { if (e.key === 'Escape') later(); });
  setTimeout(() => { const b = $('#fpwl', m); if (b) b.focus(); }); /* Esc works at once */
  feasPopSound();
  if (typeof discDesk === 'function') { try { if ('Notification' in window && Notification.permission === 'granted' && document.hidden) new Notification('Feasibility about to expire', { body: d.rows.map(r => r.name + ' — ' + when(r.days_left)).join('\n'), icon: 'assets/logo.png' }); } catch (e) { } }
}

/* ---- Service visit today (owner, 2026-12-25): on the scheduled date of a service ticket a pop-up comes every 15 minutes until this person
   dismisses it. The rule (who, which tickets, until when) is svc_today_rows in api/service_digest.php; the 15 minutes are counted on the
   server, so every tab and device agrees. While the CRM is in the background a computer notification comes instead, when those are allowed. */
const SVCPOP = { open: false, busy: false, next: 0, desk: 0, hold: 0 };
const svcPopWhen = n => n <= 0 ? 'Today' : n === 1 ? 'Was yesterday' : 'Was ' + n + ' days ago';
/* milliseconds until the server is asked again: at the due moment, at most 5 minutes */
const svcPopWait = d => !d.rows.length ? 300000 : Math.min(300000, Math.max(5000, (d.seen + d.every - d.now) * 1000));
/* a window is open or a field is being typed in, here or in the menu tab in front: the pop-up waits, 2 minutes at the most */
function svcPopBusy() {
  const on = doc => !!doc.querySelector('.modal') || /^(INPUT|TEXTAREA|SELECT)$/.test(doc.activeElement?.tagName || '');
  if (on(document)) return true;
  return $$('iframe').some(f => { try { return f.offsetParent && on(f.contentDocument); } catch (e) { return false; } });
}
function startSvcPop() {
  if (typeof FRAME !== 'undefined' && FRAME) return; /* menu tabs: only the outer window asks */
  if (!canR('service') || BA()) return;
  setInterval(svcPopCheck, 15000); setTimeout(svcPopCheck, 6000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) { SVCPOP.next = 0; svcPopCheck(); } });
}
async function svcPopCheck() {
  if (SVCPOP.open || SVCPOP.busy || Date.now() < SVCPOP.next || !ME || !canR('service') || (!document.hidden && !popFree())) return;
  SVCPOP.busy = true;
  try {
    const d = await api('service', 'today'); SVCPOP.next = Date.now() + svcPopWait(d);
    if (!d.rows.length || d.now - d.seen < d.every) return;
    if (document.hidden) { if (Date.now() - SVCPOP.desk >= d.every * 1000) { SVCPOP.desk = Date.now(); svcPopDesk(d); } SVCPOP.next = Date.now() + 60000; }
    else if (!popFree()) SVCPOP.next = 0;
    else if (svcPopBusy() && Date.now() - (SVCPOP.hold = SVCPOP.hold || Date.now()) < 120000) SVCPOP.next = 0; /* asked again at the next check */
    else { SVCPOP.hold = 0; svcPopShow(d); }
  } catch (e) { SVCPOP.next = Date.now() + 60000; } finally { SVCPOP.busy = false; }
}
function svcPopDesk(d) {
  try { if (!('Notification' in window) || Notification.permission !== 'granted') return;
    const n = new Notification(d.rows.length === 1 ? 'Service visit: ' + svcPopWhen(d.rows[0].days).toLowerCase() : d.rows.length + ' service visits to do', { body: d.rows.slice(0, 5).map(r => [r.customer, r.no].filter(Boolean).join(' · ')).join('\n'), icon: 'assets/logo.png', tag: 'svcpop' });
    n.onclick = () => { window.focus(); n.close(); }; dropSound(); } catch (e) { }
}
function svcPopShow(d) {
  SVCPOP.open = true; const n = d.rows.length, seen = () => { SVCPOP.next = Date.now() + d.every * 1000; api('service', 'today_seen', {}).catch(() => { }); };
  seen(); /* from now, so another device does not show it as well */
  const m = modal(`<div class="fpw"><div class="fpw-h"><span class="fpw-i"><i class="i i-tool"></i></span><div><h3>${n === 1 ? 'Service visit' : n + ' service visits'}${d.rows.every(r => r.days <= 0) ? ' today' : ' to do'}</h3>
      <small class="mut">Comes back every ${Math.round(d.every / 60)} minutes until you dismiss it.</small></div></div>
    <div class="fpw-l">${d.rows.map(r => { const tel = String(r.phone || '').replace(/[^\d+]/g, ''); return `<div class="fpw-r svp-r" data-svp="${r.id}"><div class="svp-t"><b>${esc(r.customer || r.no)}</b><span class="pill ${r.days > 0 ? 'r' : 'b'}">${svcPopWhen(r.days)}</span></div>
      <small>${esc([r.no, r.type, r.title].filter(Boolean).join(' · '))}</small><small class="mut">${esc([r.place, r.mine ? '' : r.who ? 'given to ' + r.who : 'given to nobody yet'].filter(Boolean).join(' · '))}</small>
      <div class="svp-b"><a href="#/service/${r.id}" class="btn sm" data-go>Open ticket</a>${tel.length > 5 ? `<a class="btn sec sm" href="tel:${esc(tel)}"><i class="i i-phone"></i> Call</a>` : ''}<span class="sp"></span><button class="btn sec sm" type="button" data-dis="${r.id}">Dismiss</button></div></div>`; }).join('')}</div>
    <div class="bar fpw-b"><button class="btn sec" id="svpl" type="button">Remind me in ${Math.round(d.every / 60)} minutes</button><span class="sp"></span>${n > 1 ? '<button class="btn sec" id="svpa" type="button">Dismiss all</button>' : ''}</div></div>`);
  m.classList.add('fpwm', 'svpm'); popTake(m);
  const ob = new MutationObserver(() => { if (!document.body.contains(m)) { ob.disconnect(); SVCPOP.open = false; seen(); } });
  ob.observe(document.body, { childList: true }); /* however it is closed: 15 minutes from then */
  const dismiss = async ids => { try { await api('service', 'today_dismiss', { ids }); } catch (e) { return; }
    ids.forEach(id => $(`[data-svp="${id}"]`, m)?.remove()); if (!$('.svp-r', m)) { m.remove(); toast('Reminder dismissed'); } };
  $$('[data-dis]', m).forEach(b => b.onclick = () => { b.disabled = true; dismiss([+b.dataset.dis]).finally(() => { b.disabled = false; }); });
  if ($('#svpa', m)) $('#svpa', m).onclick = () => dismiss(d.rows.map(r => r.id));
  $('#svpl', m).onclick = () => m.remove(); $$('[data-go]', m).forEach(a => a.addEventListener('click', () => m.remove()));
  m.addEventListener('keydown', e => { if (e.key === 'Escape') m.remove(); }); setTimeout(() => $('#svpl', m)?.focus());
  dropSound();
}

/* ---- Site survey reminders (owner, 2026-12-25): the surveyor sees a pop-up the day before, on the morning, that evening when the survey is
   not marked done, and when it is late (the rule: sv_stage in api/survey.php; the bell gets the same). OK ends that reminder; closing the
   window any other way brings it back in an hour. */
const SVYPOP = { open: false, busy: false, next: 0, hold: 0 };
const SVY_ST = { eve: ['Tomorrow', 'b', 'Call the customer to arrange the visit.'], day: ['Today', 'g', 'The visit is today.'], late: ['Update this evening', 'y', 'Update the survey now, or change the date.'], miss: ['Not updated', 'r', 'The visit date has passed. Update the survey, or change the date.'] };
function startSvyPop() {
  if (typeof FRAME !== 'undefined' && FRAME) return; /* menu tabs: only the outer window asks */
  if (!canR('survey') || !modOn('survey') || BA()) return;
  setInterval(svyPopCheck, 20000); setTimeout(svyPopCheck, 5000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) svyPopCheck(); });
}
async function svyPopCheck() {
  if (SVYPOP.open || SVYPOP.busy || document.hidden || Date.now() < SVYPOP.next || !ME || !canR('survey') || !popFree()) return;
  SVYPOP.busy = true;
  try {
    const d = await api('survey', 'today'); SVYPOP.next = Date.now() + 300000; if (!d.rows.length) return;
    if (!popFree() || (svcPopBusy() && Date.now() - (SVYPOP.hold = SVYPOP.hold || Date.now()) < 120000)) { SVYPOP.next = 0; return; } /* after the other pop-up; 2 minutes at the most for someone typing */
    SVYPOP.hold = 0; svyPopShow(d);
  } catch (e) { SVYPOP.next = Date.now() + 60000; } finally { SVYPOP.busy = false; }
}
function svyPopShow(d) {
  SVYPOP.open = true; const n = d.rows.length;
  const m = modal(`<div class="fpw"><div class="fpw-h"><span class="fpw-i"><i class="i i-pin"></i></span><div><h3>${n === 1 ? 'Site survey' : n + ' site surveys'} for you</h3>
      <small class="mut">${n === 1 ? SVY_ST[d.rows[0].stage][2] : 'Arrange the visit, do it, and update it the same evening.'}</small></div></div>
    <div class="fpw-l">${d.rows.map(r => { const tel = String(r.phone || '').replace(/[^\d+]/g, ''), st = SVY_ST[r.stage]; return `<div class="fpw-r svp-r" data-svy="${r.id}"><div class="svp-t"><b>${esc(r.name)}</b><span class="pill ${st[1]}">${st[0]}</span></div>
      <small>${esc([dmy(r.date), r.phone].filter(Boolean).join(' · '))}</small>${r.place ? `<small class="mut">${esc(r.place)}</small>` : ''}${r.note ? `<small class="mut">${esc(r.note)}</small>` : ''}
      <div class="svp-b"><a href="#/survey/${r.id}" class="btn sm" data-go="${r.id}">${r.stage === 'late' || r.stage === 'miss' ? 'Update survey' : 'Open survey'}</a>${tel.length > 5 ? `<a class="btn sec sm" href="tel:${esc(tel)}"><i class="i i-phone"></i> Call</a>` : ''}${canW('survey') ? `<button class="btn sec sm" type="button" data-mv="${r.id}">Change date</button>` : ''}</div></div>`; }).join('')}</div>
    <div class="bar fpw-b"><span class="sp"></span><button class="btn" id="svyok" type="button">OK</button></div></div>`);
  m.classList.add('fpwm', 'svpm'); popTake(m);
  const ob = new MutationObserver(() => { if (!document.body.contains(m)) { ob.disconnect(); SVYPOP.open = false; SVYPOP.next = Date.now() + 3600000; } });
  ob.observe(document.body, { childList: true });
  const ok = ids => api('survey', 'today_ok', { ids }).catch(() => { });
  $('#svyok', m).onclick = () => { ok(d.rows.map(r => r.id)); m.remove(); };
  $$('[data-go]', m).forEach(a => a.addEventListener('click', () => { ok([+a.dataset.go]); m.remove(); }));
  $$('[data-mv]', m).forEach(b => b.onclick = () => { const r = d.rows.find(x => x.id == b.dataset.mv); svPostpone({ id: r.id, visit_date: r.date, name: r.name }, () => { $(`[data-svy="${r.id}"]`, m)?.remove(); if (!$('.svp-r', m)) m.remove(); if (location.hash.startsWith('#/survey')) route(); }); });
  m.addEventListener('keydown', e => { if (e.key === 'Escape') m.remove(); }); setTimeout(() => $('#svyok', m)?.focus());
  dropSound();
}
