// Team discussions on customers and leads: chat with @mentions, notifications in the bell, "end discussion".
let DISC = { sum: {}, lsum: {}, notifs: [], count: 0, seen: null, timer: null, live: null, redraw: null, lredraw: null };
// a discussion subject: a customer id (number) or {customer_id} / {lead_id}
const discT = t => (t && typeof t === 'object') ? (t.lead_id ? { lead_id: +t.lead_id } : { customer_id: +t.customer_id }) : { customer_id: +t };
const discRank = id => { const x = DISC.sum[id]; return x ? (+x.unread ? 2 : 1) : 0; };
/* Discussion types (owner's request, 2026-12-03): [key, label, icon], the same keys in the same order as api/disc.php DISC_TYPES
   (tests/disc_type.test.js checks). Each has its own colour (app.css .dt-<key>) on the discussion, History, bell lines, toasts and
   desktop alerts. A discussion started before types existed ('') is General. */
const DISC_TYPES = [['follow', 'Follow up', 'phone'], ['subsidy', 'Subsidy process', 'coin'], ['material', 'Material status', 'box'], ['docs', 'Documentation', 'file'], ['kseb', 'KSEB / net meter', 'bolt'], ['install', 'Installation', 'sun'], ['payment', 'Payment', 'wallet'], ['service', 'Service / complaint', 'tool'], ['general', 'General', 'chat']];
const discTy = k => { const x = DISC_TYPES.find(t => t[0] === k) || DISC_TYPES[DISC_TYPES.length - 1]; return { k: x[0], label: x[1], icon: x[2] }; };
const discTyPill = k => { const y = discTy(k); return `<span class="xdtp dt-${y.k}"><i class="i i-${y.icon}"></i>${esc(y.label)}</span>`; };
/* a bell alert about a discussion (tagged, reply, ended, unattended) and where a click on it goes */
const discIsD = n => !!n.discussion_id && ['mention', 'reply', 'end', 'remind'].includes(n.kind);
const discTgt = n => n.lead_id ? { lead_id: +n.lead_id } : { customer_id: +n.customer_id };
/* a toast in the colour of the discussion's type: coloured edge and icon, the type's name above the text; a click opens the discussion */
function discTyToast(msg, k, tgt) {
  toast(msg); const box = $('#toasts'), t = box && box.lastElementChild; if (!t) return; const y = discTy(k);
  t.classList.add('dty', 'dt-' + y.k); const ic = t.querySelector('.i'); if (ic) ic.className = 'i i-' + y.icon;
  const sp = t.querySelector('span'); if (sp) sp.insertAdjacentHTML('afterbegin', `<small class="dtl">${esc(y.label)}</small>`);
  if (tgt) { t.title = 'Open the discussion'; t.onclick = () => { t.remove(); discOpen(tgt); }; }
}
// desktop notifications: ask once on the first click (browsers only allow the prompt after a user action)
function discDesk(title, body, tgt) {
  if (FRAME) return; /* menu tabs: the outer window alerts once */
  if (!('Notification' in window) || Notification.permission !== 'granted') return;
  try { const n = new Notification(title, { body, tag: 'disc-' + Date.now(), icon: 'assets/logo.png' }); n.onclick = () => { window.focus(); n.close(); if (typeof tgt === 'string') location.hash = tgt; else if (typeof tgt === 'function') tgt(); else if (tgt) discOpen(tgt); }; } catch (e) { }
}
document.addEventListener('click', function askDesk() { document.removeEventListener('click', askDesk, true);
  if ('Notification' in window && Notification.permission === 'default') Notification.requestPermission().then(p => { if (p === 'granted') toast('Desktop notifications turned on'); }); }, true);

async function discSummary() {
  if (!canR('customers') && !canR('leads')) return;
  let r; try { r = await api('disc', 'summary'); } catch (e) { return; }
  const before = JSON.stringify([DISC.sum, DISC.lsum]);
  DISC.sum = Object.fromEntries(r.customers.map(x => [x.customer_id, x])); DISC.lsum = Object.fromEntries(r.leads.map(x => [x.lead_id, x]));
  const all = [...r.customers, ...r.leads], ids = all.map(x => x.id);
  if (DISC.live) all.filter(x => !DISC.live.includes(x.id) && x.created_by != ME.id).forEach(x => { const what = (x.lead_id ? 'lead ' : '') + x.subject, tgt = x.lead_id ? { lead_id: x.lead_id } : { customer_id: x.customer_id };
    discTyToast(`Live discussion started on ${what} by ${x.created_name}`, x.type, tgt);
    discDesk(discTy(x.type).label + ' · Live discussion · ' + what, (x.created_name || 'Someone') + ' started a discussion' + (x.topic ? ': ' + x.topic : ''), tgt); });
  DISC.live = ids;
  if (JSON.stringify([DISC.sum, DISC.lsum]) !== before && !document.querySelector('.xdmod')) {
    if (DISC.redraw && /^#\/customers\/?$/.test(location.hash)) DISC.redraw();
    if (DISC.lredraw && /^#\/leads\/?$/.test(location.hash) && !document.querySelector('#ltb .editing, #ltb input, #ltb select')) DISC.lredraw(); }
}
function discBtn(cid, lead) {
  const s = (lead ? DISC.lsum : DISC.sum)[cid], n = s ? +s.unread : 0;
  return `<button class="ib xdb ${s ? 'on live' : ''}" data-a="ds" title="${s ? `LIVE discussion · ${esc(discTy(s.type).label)} · ${s.msgs} message${s.msgs == 1 ? '' : 's'}${n ? ` · ${n} unread` : ''}` : 'Start a team discussion'}"><i class="i i-chat"></i>${n ? `<span class="xdn">${n > 9 ? '9+' : n}</span>` : ''}</button>`;
}

// ---------- discussion panel ----------
function discFmt(m, users) {
  let h = esc(m.body);
  (m.mentions || []).forEach(id => { const u = users.find(x => x.id == id); if (u) h = h.split('@' + esc(u.name)).join(`<span class="xdm">@${esc(u.name)}</span>`); });
  return h.replace(/\n/g, '<br>');
}
function discTime(c) { const d = new Date(String(c).replace(' ', 'T') + 'Z'); return d.toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }); }
function discMsgs(d, data) {
  if (!d.msgs.length) return '<p class="mut xdempty">No messages yet.</p>';
  return d.msgs.map(m => m.kind === 'end'
    ? `<div class="xdsys"><i class="i i-check"></i> Discussion ended ${+m.user_id ? `by <b>${esc(m.user_name || '')}</b>` : '<b>automatically</b>'} · ${discTime(m.created)}${m.body ? `<div class="xdout">${esc(m.body)}</div>` : ''}</div>`
    : `<div class="xdmsg ${m.user_id == data.me ? 'me' : ''}"><div class="xdav" data-pres="${m.user_id}">${m.user_av ? avImg(m.user_id, m.user_av, m.user_name) : esc((m.user_name || '?').trim().charAt(0).toUpperCase())}</div><div class="xdbub"><div class="xdhd"><b>${esc(m.user_name || 'Removed user')}</b><span>${discTime(m.created)}</span></div><div class="xdtx">${discFmt(m, data.users)}</div></div></div>`).join('');
}

async function discOpen(tgt) {
  const T = discT(tgt), isLead = !!T.lead_id;
  let data, openD, pastOpen = {};
  const m = modal('<div class="xdw"><p class="mut u-p20">Loading…</p></div>'); m.classList.add('xdmod');
  const close = () => { clearInterval(DISC.timer); m.remove(); discSummary().then(() => { if (/^#\/(customers|leads)\/?$/.test(location.hash)) route(); }); refreshNotifs(); };
  m.addEventListener('mouseup', () => { if (!document.body.contains(m)) close(); });
  const load = async () => { data = await api('disc', 'thread', undefined, isLead ? '&lead_id=' + T.lead_id : '&customer_id=' + T.customer_id); openD = data.discussions.find(d => d.status === 'Open'); };
  const draw = () => {
    const c = data.customer, past = data.discussions.filter(d => d.status !== 'Open');
    const keep = $('#xdtx', m) ? { v: $('#xdtx', m).value, s: $('#xdtx', m).selectionStart, f: document.activeElement === $('#xdtx', m), tags: m._tags, topic: $('#xdtopic', m) ? $('#xdtopic', m).value : '' } : null;
    const ty = openD ? discTy(openD.type) : null, chosen = m._type ? discTy(m._type) : null;
    $('.xdw', m).innerHTML = `
     <div class="xdh${ty ? ` dty dt-${ty.k}` : ''}"><span class="lvi"><i class="i i-${ty ? ty.icon : 'chat'}"></i></span><div class="xdht"><h2>${isLead ? '<span class="pill b" style="vertical-align:3px;margin-right:6px">Lead</span>' : ''}${esc(c.name)}</h2>${openD
        ? `<small class="xdsub">${openD.can_end ? `<label class="xdtp dtsel dt-${ty.k}" title="Change the type of this discussion"><i class="i i-${ty.icon}"></i>${esc(ty.label)}<select id="xdtype" aria-label="Type of discussion">${DISC_TYPES.map(([k, l]) => `<option value="${k}"${k === ty.k ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select></label>` : discTyPill(openD.type)}<span>${openD.topic ? esc(openD.topic) + ' · ' : ''}started by ${esc(openD.created_name || '')} ${agoStr(openD.created)}</span></small>`
        : `<small>${isLead ? 'Team discussion about this lead' : 'Team discussion about this customer'}</small>`}</div>
      ${openD && openD.can_end ? '<button class="btn sec sm" id="xdend" title="Ends by itself after ' + RULE('disc_end_hours') + ' hours without a new message"><i class="i i-check"></i> End discussion</button>' : ''}<button class="lvx" id="xdx" title="Close"><i class="i i-x"></i></button></div>
     <div class="xdbody" id="xdb">
      ${past.length ? `<div class="xdhist"><div class="xdhl"><i class="i i-clock"></i> History · ${past.length} ended discussion${past.length === 1 ? '' : 's'}</div>${past.slice().reverse().map((d, k, arr) => { const isOpen = pastOpen[d.id] ?? (!openD && k === arr.length - 1), n = d.msgs.filter(x => x.kind !== 'end').length;
        return `<details class="xdold dty dt-${discTy(d.type).k}" data-pd="${d.id}" ${isOpen ? 'open' : ''}><summary><div class="xdoh"><span class="pill">Ended</span>${discTyPill(d.type)}<b>${esc(d.topic || 'Discussion')}</b><span class="mut">${n} message${n === 1 ? '' : 's'}</span></div>
          <div class="mut xdom">Started by ${esc(d.created_name || '')} · ${discTime(d.created)} — ended ${+d.closed_by ? 'by ' + esc(d.closed_name || '') : 'automatically'} · ${discTime(d.closed_at)}</div>${d.outcome ? `<div class="xdout">${+d.closed_by ? '<b>Outcome:</b> ' : ''}${esc(d.outcome)}</div>` : ''}</summary><div class="xdlist">${discMsgs(d, data)}</div></details>`; }).join('')}</div>` : ''}
      ${openD ? `<div class="xdlist" id="xdl">${discMsgs(openD, data)}</div>` : `<div class="xdnew${chosen ? ` dty dt-${chosen.k}` : ''}"><i class="i i-${chosen ? chosen.icon : 'chat'}"></i><b>${past.length ? 'Start a new discussion' : 'No discussion yet'}</b><span class="mut">Start one to discuss ${isLead ? 'this lead' : 'status and updates'} with the team. Tag people with @ to notify them.</span>
        <div class="xdtyl">What is it about?</div><div class="xdtypes" id="xdtypes" role="radiogroup" aria-label="Type of discussion">${DISC_TYPES.map(([k, l, ic]) => `<button type="button" role="radio" aria-checked="${m._type === k}" class="xdty dt-${k}${m._type === k ? ' on' : ''}" data-ty="${k}"><i class="i i-${ic}"></i>${esc(l)}</button>`).join('')}</div>
        <input id="xdtopic" placeholder="Topic (optional), e.g. KSEB feasibility delay" maxlength="120"></div>`}
     </div>
     <div class="xdcomp"><div class="xdmenu hide" id="xdmenu"></div>
      <textarea id="xdtx" rows="2" placeholder="${openD ? 'Write an update… type @ to tag someone' : 'First message… type @ to tag someone'}"></textarea>
      <div class="xdbar"><button class="btn sec sm" id="xdtag" title="Tag a user">@ Tag</button><span class="mut u-fs12">Enter to send · Shift+Enter for a new line</span><span class="sp"></span><button class="btn" id="xdsend"><i class="i i-chat"></i> ${openD ? 'Send' : 'Start discussion'}</button></div></div>`;
    const tx = $('#xdtx', m); m._tags = keep ? keep.tags : (m._tags || {});
    if (keep) { tx.value = keep.v; if (keep.f) { tx.focus(); tx.setSelectionRange(keep.s, keep.s); } if (keep.topic && $('#xdtopic', m)) $('#xdtopic', m).value = keep.topic; }
    /* the type of a new discussion: one chip, the start screen takes its colour and icon */
    $$('[data-ty]', m).forEach(b => b.onclick = () => { m._type = b.dataset.ty; const y = discTy(m._type), nw = $('.xdnew', m);
      $$('[data-ty]', m).forEach(x => { x.classList.toggle('on', x === b); x.setAttribute('aria-checked', String(x === b)); });
      nw.className = `xdnew dty dt-${y.k}`; nw.firstElementChild.className = 'i i-' + y.icon; $('#xdtypes', m).classList.remove('need'); });
    /* change the type of the open discussion (whoever may end it) */
    if ($('#xdtype', m)) $('#xdtype', m).onchange = async e => { const v = e.target.value;
      try { await api('disc', 'retype', { id: openD.id, type: v }); toast('Type changed to ' + discTy(v).label); } catch (er) { } await load(); draw(); };
    $('#xdb', m).scrollTop = $('#xdb', m).scrollHeight;
    $$('[data-pd]', m).forEach(x => x.ontoggle = () => pastOpen[x.dataset.pd] = x.open);
    $('#xdx', m).onclick = close;
    if ($('#xdend', m)) $('#xdend', m).onclick = async () => { const note = await askText('End this discussion?\n\nAll messages are kept in the History below and can be read any time.\n\nOutcome / summary (optional):', ''); if (note === null) return; await api('disc', 'end', { id: openD.id, note }); toast('Discussion ended · kept in History'); await load(); draw(); };
    // @mention picker
    const menu = $('#xdmenu', m); let sel = 0, opts = [];
    const hide = () => { menu.classList.add('hide'); opts = []; };
    const query = () => { const v = tx.value.slice(0, tx.selectionStart), i = v.lastIndexOf('@'); if (i < 0 || (i > 0 && !/\s/.test(v[i - 1]))) return null; const q = v.slice(i + 1); return /\n/.test(q) || q.length > 30 ? null : { i, q }; };
    const show = () => { const q = query(); if (!q) return hide();
      opts = data.users.filter(u => u.id != data.me && u.name.toLowerCase().includes(q.q.toLowerCase())).slice(0, 8); if (!opts.length) return hide(); sel = Math.min(sel, opts.length - 1);
      menu.innerHTML = opts.map((u, k) => `<button data-u="${u.id}" class="${k === sel ? 'on' : ''}"><span class="xdav" data-pres="${u.id}">${u.avatar ? avImg(u.id, u.avatar, u.name) : esc(u.name.charAt(0).toUpperCase())}</span>${esc(u.name)} <small class="mut">${esc((S.role_names || {})[u.role] || u.role)}</small></button>`).join('');
      menu.classList.remove('hide'); $$('[data-u]', menu).forEach(b => b.onmousedown = e => { e.preventDefault(); pick(opts.find(u => u.id == b.dataset.u)); }); };
    const pick = u => { const q = query(); const pos = q ? q.i : tx.selectionStart; const before = tx.value.slice(0, pos), after = tx.value.slice(q ? tx.selectionStart : pos);
      tx.value = before + '@' + u.name + ' ' + after; const p = (before + '@' + u.name + ' ').length; tx.focus(); tx.setSelectionRange(p, p); m._tags[u.id] = u.name; hide(); };
    tx.oninput = () => { sel = 0; show(); };
    tx.onkeydown = e => {
      if (!menu.classList.contains('hide') && opts.length) {
        if (e.key === 'ArrowDown') { e.preventDefault(); sel = (sel + 1) % opts.length; show(); return; }
        if (e.key === 'ArrowUp') { e.preventDefault(); sel = (sel - 1 + opts.length) % opts.length; show(); return; }
        if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); pick(opts[sel]); return; }
        if (e.key === 'Escape') { e.stopPropagation(); hide(); return; }
      }
      if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send(); }
    };
    tx.onblur = () => setTimeout(hide, 150);
    $('#xdtag', m).onclick = () => { const p = tx.selectionStart, v = tx.value, pre = p > 0 && !/\s/.test(v[p - 1]) ? ' @' : '@'; tx.value = v.slice(0, p) + pre + v.slice(p); tx.focus(); tx.setSelectionRange(p + pre.length, p + pre.length); sel = 0; show(); };
    const send = async () => {
      const body = tx.value.trim(); if (!body) return tx.focus();
      if (!openD && !m._type) { const g = $('#xdtypes', m); g.classList.remove('need'); void g.offsetWidth; g.classList.add('need'); toast('Choose what the discussion is about', true); return; }
      const mentions = Object.entries(m._tags).filter(([, n]) => body.includes('@' + n)).map(([id]) => +id);
      const b = $('#xdsend', m); b.disabled = true;
      try { await api('disc', 'post', { ...T, body, mentions, topic: $('#xdtopic', m) ? $('#xdtopic', m).value : '', type: openD ? '' : m._type }); tx.value = ''; m._tags = {}; m._type = '';
        if (mentions.length) toast(`Sent · ${mentions.length} tagged user${mentions.length === 1 ? '' : 's'} notified`);
        await load(); draw(); $('#xdtx', m).focus(); } finally { if (document.body.contains(b)) b.disabled = false; } };
    $('#xdsend', m).onclick = send;
  };
  try { await load(); } catch (e) { m.remove(); return; }
  draw(); $('#xdtx', m).focus();
  clearInterval(DISC.timer);
  DISC.timer = setInterval(async () => { if (!document.body.contains(m)) return clearInterval(DISC.timer); if (document.hidden) return;
    const before = JSON.stringify(data.discussions.map(d => [d.id, d.status, d.msgs.length]));
    try { await load(); } catch (e) { return; }
    if (JSON.stringify(data.discussions.map(d => [d.id, d.status, d.msgs.length])) !== before) draw(); }, 6000);
}

// ---------- notifications (bell) ----------
/* signed quotations (app52.js): the titles of their bell lines and desktop alerts; a click opens the quotation (nothing to open when it
   was deleted: quote_no is then empty) */
const DISC_QS = { sign_req: 'Signature requested', signed: 'Quotation signed', sign_lost: 'Sign again' };
/* Service desk (app56.js / app57.js): the bell kinds, their titles; a click opens the ticket (or the desk when the alert is not about one ticket) */
const DISC_SVC = { svc_assign: 'Service ticket for you', svc_due: 'Service ticket overdue', amc_due: 'AMC visit due', amc_end: 'AMC ending soon', wa_fail: 'WhatsApp message not sent', spare_low: 'Spares running low', gen_low: 'Low generation', svc_rating: 'Low customer rating', svc_qr: 'Complaint from a QR sticker', svc_rated: 'A customer rated your visit', svc_repeat: 'Repeat complaint', svc_eve: 'Your visits tomorrow', svc_morn: 'Your visits today' };
/* a ticket alert opens the ticket; "AMC ending soon" (no ticket) opens the Service desk on its AMC tab (app59.js reads #/service/amc) */
const discSvcEve = n => (n.kind === 'svc_eve' || n.kind === 'svc_morn') && /^20\d{6}$/.test(String(+n.ref_id || '')) ? String(+n.ref_id).replace(/^(\d{4})(\d\d)(\d\d)$/, '$1-$2-$3') : ''; /* = SVC.eveDay: the Service desk rules are not loaded on every page */ /* the visit reminder: its day */
const discSvcGo = n => discSvcEve(n) ? '#/service/visits-' + discSvcEve(n) : n.service_id ? '#/service/' + (+n.service_id) : n.kind === 'amc_end' || n.kind === 'amc_due' ? '#/service/amc' : n.kind === 'spare_low' ? '#/service/spares' : n.kind === 'gen_low' ? '#/service/gen' : n.kind === 'wa_fail' ? '#/service/wa' : '#/service';
/* Email delivery confirmation (app19.js / api/mail.php): the bell kinds and their titles; a click opens Email › Sent */
const DISC_MAIL = { mail_fail: 'Email not delivered', mail_open: 'Email opened', mail_ok: 'Receipt confirmed' };
const discMailGo = () => '#/email/sent';
/* Staff tasks (app64.js): the bell kinds and their titles; a click opens the task (#/tasks/<id>) */
const DISC_TSK = { task_assign: 'Task for you', task_due: 'Task due', task_done: 'Task done' };
const discTskGo = n => n.task_id ? '#/tasks/' + (+n.task_id) : '#/tasks';
/* Referral rewards (app66.js): a reward waits for the admin's approval; a click opens Finance › Referrals › Rewards */
const DISC_REF = { ref_new: 'Referral reward to approve' };
const discRefGo = () => '#/referrals/rewards';
/* Business Associates (app80.js): the follow-up day has come; a click opens the associate */
/* Projects (api/stage_people.php): it reached a stage that is yours, or it is stuck there; a click opens the project (several: the pipeline) */
const discQfGo = n => n.lead_id ? () => leadModal(n.lead_id) : '#/leads/quoted'; /* quotations with no next call (api/quote_follow.php) */
const DISC_COVER = 'Covering for a colleague', discCvGo = n => n.go || (n.lead_id ? () => leadModal(n.lead_id) : null); /* someone is on leave (api/leave_cover.php) */
const DISC_LOAN = 'Call the bank'; /* a loan waits for the bank (api/loan_follow.php) */
const DISC_PAY = 'Payment to collect'; /* delivered, and nothing paid for days (api/pay_due.php) */
const DISC_PLAN = 'Service plan?'; /* a completed project with no plan (api/after_install.php) */
const DISC_BK = { backup: 'Backup did not work', backup_dl: 'Download a backup' }; /* the admin's: api/autobackup.php */
const DISC_PRJ = { stage: 'Project: your turn', stuck: 'Project stuck' };
const discPrjGo = n => '#/projects' + (+n.ref_id ? '/' + (+n.ref_id) : '');
const discAsGo = n => '#/associates/' + (+n.ref_id || '');
const discQsGo = n => n.quote_id && n.quote_no ? '#/quotes/' + (+n.quote_id) : '';
function discQsToast(n) {
  toast(n.text); const go = discQsGo(n), box = $('#toasts'), t = box && box.lastElementChild;
  if (go && t) { t.style.cursor = 'pointer'; t.title = 'Open the quotation'; t.onclick = () => { t.remove(); location.hash = go; }; }
}
async function refreshNotifs() {
  try { const r = await api('disc', 'notifs'); DISC.notifs = r.rows; DISC.count = r.count; } catch (e) { return; }
  const ids = DISC.notifs.map(n => n.id);
  if (APPLITE && ids.length) appCall('seenAlert', String(Math.max(...ids.map(Number)))); /* Android app: no second announcement by its background check */
  if (DISC.seen) { const fresh = DISC.notifs.filter(n => !DISC.seen.includes(n.id));
    if (!FRAME) fresh.forEach(n => popNote(n.kind === 'mention' ? `${n.from_name} tagged you · ${n.customer_name}` : DISC_MAIL[n.kind] ? DISC_MAIL[n.kind] + ' · ' + n.text : n.text, () => DISC_MAIL[n.kind] ? toast(DISC_MAIL[n.kind] + ' · ' + n.text, n.kind === 'mail_fail', () => { location.hash = discMailGo(n); }) : DISC_QS[n.kind] ? discQsToast(n) : discIsD(n) ? discTyToast(n.kind === 'mention' ? `${n.from_name} tagged you · ${n.customer_name}` : n.text, n.disc_type, discTgt(n)) : toast(n.text), () => DISC.notifs.some(x => x.id === n.id)));
    if (fresh.length && !FRAME && document.hidden) dropSound(); /* a note that shows has its own sound */
    fresh.filter(n => n.kind === 'feas').slice(0, 3).forEach(n => discDesk('Feasibility expiry', n.text, '#/fees/feasibility'));
    fresh.filter(n => n.kind === 'dup').slice(0, 3).forEach(n => discDesk('Duplicate lead', String(n.text).replace(/^Duplicate: (.)/, (_, x) => x.toUpperCase()), n.lead_id ? () => leadModal(n.lead_id) : '#/customers/' + n.customer_id));
    fresh.filter(n => n.kind === 'exec').slice(0, 3).forEach(n => discDesk('Project execution', n.text, '#/customers/' + n.customer_id));
    fresh.filter(n => n.kind === 'callback').slice(0, 3).forEach(n => discDesk('Call back · ' + (n.customer_name || 'lead'), n.text, () => leadModal(n.lead_id)));
    fresh.filter(n => n.kind === 'assign').slice(0, 3).forEach(n => discDesk('New ' + (n.lead_id ? 'lead' : 'customer') + ' for you · ' + (n.customer_name || ''), n.text, n.lead_id ? () => leadModal(n.lead_id) : '#/customers/' + n.customer_id));
    fresh.filter(n => n.kind === 'survey').slice(0, 3).forEach(n => discDesk('Site survey', n.text, '#/survey' + (n.ref_id ? '/' + +n.ref_id : '')));
    fresh.filter(n => DISC_SVC[n.kind]).slice(0, 3).forEach(n => discDesk(DISC_SVC[n.kind], n.text, discSvcGo(n)));
    fresh.filter(n => DISC_TSK[n.kind]).slice(0, 3).forEach(n => discDesk(DISC_TSK[n.kind], n.text, discTskGo(n)));
    fresh.filter(n => DISC_MAIL[n.kind]).slice(0, 3).forEach(n => discDesk(DISC_MAIL[n.kind], n.text, discMailGo(n)));
    if (fresh.some(n => DISC_MAIL[n.kind]) && $('#emls') && typeof emList === 'function') emList(); /* the open Email page shows the new status */
    if (fresh.some(n => DISC_MAIL[n.kind]) && $('#dmail') && typeof dashMail === 'function') dashMail($('#dmail')); /* and the dashboard card */
    fresh.filter(n => DISC_REF[n.kind]).slice(0, 3).forEach(n => discDesk(DISC_REF[n.kind], n.text, discRefGo(n)));
    if (fresh.some(n => DISC_REF[n.kind]) && location.hash.startsWith('#/referrals')) route(); /* the open Referrals page shows the new reward */
    fresh.filter(n => n.kind === 'cover').slice(0, 3).forEach(n => discDesk(DISC_COVER, n.text, discCvGo(n)));
    fresh.filter(n => n.kind === 'loan_fu').slice(0, 1).forEach(n => discDesk(DISC_LOAN, n.text, '#/loans'));
    fresh.filter(n => n.kind === 'pay_due').slice(0, 1).forEach(n => discDesk(DISC_PAY, n.text, '#/accounts/pending'));
    fresh.filter(n => n.kind === 'plan_ask').slice(0, 3).forEach(n => discDesk(DISC_PLAN, n.text, '#/service/completed'));
    fresh.filter(n => n.kind === 'quote_fu').slice(0, 1).forEach(n => discDesk('Quotation follow-up', n.text, discQfGo(n)));
    fresh.filter(n => DISC_BK[n.kind]).slice(0, 1).forEach(n => discDesk(DISC_BK[n.kind], n.text, '#/settings/data'));
    fresh.filter(n => DISC_PRJ[n.kind]).slice(0, 3).forEach(n => discDesk(DISC_PRJ[n.kind], n.text, discPrjGo(n)));
    fresh.filter(n => n.kind === 'assoc_fu').slice(0, 3).forEach(n => discDesk('Business Associate follow-up', n.text, discAsGo(n)));
    fresh.filter(n => n.kind === 'leave').slice(0, 3).forEach(n => discDesk('Leave', n.text, '#/leaves'));
    if (fresh.some(n => n.kind === 'leave') && typeof hrMe === 'function') { hrMe(); if (location.hash.startsWith('#/leaves')) route(); } /* an answer to a leave request: button and list follow at once */
    fresh.filter(n => n.kind === 'remind').slice(0, 3).forEach(n => discDesk(discTy(n.disc_type).label + ' · Unattended discussion · ' + (n.customer_name || ''), n.text.replace(/^.*?:\s/, ''), n.lead_id ? { lead_id: n.lead_id } : { customer_id: n.customer_id }));
    fresh.filter(n => DISC_QS[n.kind]).slice(0, 3).forEach(n => discDesk(DISC_QS[n.kind], n.text, discQsGo(n) || null));
    if (fresh.some(n => DISC_QS[n.kind]) && typeof qsNotified === 'function') qsNotified(fresh.filter(n => DISC_QS[n.kind])); /* the quotation open in the maker follows */
    fresh.filter(n => n.kind !== 'feas' && n.kind !== 'callback' && n.kind !== 'dup' && n.kind !== 'exec' && n.kind !== 'assign' && n.kind !== 'leave' && n.kind !== 'survey' && n.kind !== 'remind' && n.kind !== 'assoc_fu' && !DISC_PRJ[n.kind] && !DISC_BK[n.kind] && n.kind !== 'quote_fu' && n.kind !== 'plan_ask' && n.kind !== 'pay_due' && n.kind !== 'loan_fu' && n.kind !== 'cover' && !DISC_QS[n.kind] && !DISC_SVC[n.kind] && !DISC_TSK[n.kind] && !DISC_REF[n.kind] && !DISC_MAIL[n.kind] && !['svc_assign', 'svc_due', 'amc_due', 'amc_end', 'wa_fail', 'spare_low', 'gen_low', 'svc_rating'].includes(n.kind)).slice(0, 3).forEach(n => discDesk((discIsD(n) ? discTy(n.disc_type).label + ' · ' : '') + (n.kind === 'mention' ? `${n.from_name} tagged you · ${n.customer_name}` : n.kind === 'end' ? `Discussion ended · ${n.customer_name}` : `${n.from_name} · ${n.customer_name}`), n.text.replace(/^.*?:\s/, ''), n.lead_id ? { lead_id: n.lead_id } : { customer_id: n.customer_id })); }
  DISC.seen = ids;
  if (typeof drawBell === 'function') drawBell();
  const p = $('#bellp'); if (p && !p.classList.contains('hide') && typeof drawBellPanel === 'function') drawBellPanel();
}
function discBellHtml() {
  const N = DISC.notifs; if (!N.length) return '';
  const lbl = { mention: 'tagged you', reply: 'replied', end: 'ended the discussion' };
  return `<div class="bar u-m0_0_4"><b>Notifications (${DISC.count})</b><span class="sp"></span><button class="btn sec sm" id="dnall">Mark all read</button></div>
   ${N.slice(0, 8).map(n => n.kind === 'assign' ? `<div class="nl xdnot" data-dn="${n.id}" ${n.lead_id ? `data-lead="${+n.lead_id}"` : `data-go="#/customers/${+n.customer_id}"`}><div class="xdav">${n.from_av ? avImg(n.from_id, n.from_av, n.from_name) : esc((n.from_name || '?').charAt(0).toUpperCase())}</div><div class="nlm"><b>${esc(n.from_name || '')}</b> assigned you ${n.lead_id ? 'a lead' : 'a customer'} <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13"><b>${n.lead_id ? '<span class="pill b">Lead</span> ' : ''}${esc(n.customer_name || '')}</b></span></div></div>` : n.kind === 'remind' ? `<div class="nl xdnot${discIsD(n) ? ` dty dt-${discTy(n.disc_type).k}` : ''}" data-dn="${n.id}" data-dt='${JSON.stringify(n.lead_id ? { lead_id: n.lead_id } : { customer_id: n.customer_id })}'><div class="xdav warn"><i class="i i-chat"></i></div><div class="nlm"><b>Unattended discussion</b> <span class="mut">· ${agoStr(n.created)}</span>${discIsD(n) ? ' ' + discTyPill(n.disc_type) : ''}<br><span class="u-fs13">${esc(n.text)}</span></div></div>` : n.kind === 'dup' ? `<div class="nl xdnot" data-dn="${n.id}" ${n.lead_id ? `data-lead="${+n.lead_id}"` : `data-go="#/customers/${+n.customer_id}"`}><div class="xdav cbav dupav"><i class="i i-copy"></i></div><div class="nlm"><b>Duplicate lead</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(String(n.text).replace(/^Duplicate: (.)/, (_, x) => x.toUpperCase()))}</span></div></div>` : n.kind === 'exec' ? `<div class="nl xdnot" data-dn="${n.id}" data-go="#/customers/${+n.customer_id}"><div class="xdav cbav"><i class="i i-project"></i></div><div class="nlm"><b>Project execution</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : n.kind === 'callback' ? `<div class="nl xdnot cbn" data-dn="${n.id}" data-lead="${n.lead_id}"><div class="xdav cbav"><i class="i i-phone"></i></div><div class="nlm"><b>Call back</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : n.kind === 'survey' ? `<div class="nl xdnot" data-dn="${n.id}" data-go="#/survey${n.ref_id ? '/' + +n.ref_id : ''}"><div class="xdav cbav"><i class="i i-pin"></i></div><div class="nlm"><b>Site survey</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : n.kind === 'leave' ? `<div class="nl xdnot" data-dn="${n.id}" data-go="#/leaves"><div class="xdav cbav"><i class="i i-leave"></i></div><div class="nlm"><b>Leave</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : n.kind === 'feas' ? `<div class="nl xdnot feasn" data-dn="${n.id}" data-go="#/fees/feasibility"><div class="xdav warn">!</div><div class="nlm"><b>Feasibility</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : DISC_SVC[n.kind] ? `<div class="nl xdnot" data-dn="${n.id}" data-go="${discSvcGo(n)}"><div class="xdav cbav"><i class="i i-tool"></i></div><div class="nlm"><b>${DISC_SVC[n.kind]}</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span>${n.kind === 'wa_fail' && n.wa_queue_id ? `<br><button type="button" class="btn sec sm sdk-wahand" data-wafb="${+n.id}"><i class="i i-whatsapp"></i> Send by hand</button>` : ''}</div></div>` : n.kind === 'cover' ? `<div class="nl xdnot" data-dn="${n.id}" ${n.go ? `data-go="${esc(n.go)}"` : n.lead_id ? `data-lead="${+n.lead_id}"` : ''}><div class="xdav cbav"><i class="i i-users"></i></div><div class="nlm"><b>${DISC_COVER}</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : n.kind === 'loan_fu' ? `<div class="nl xdnot" data-dn="${n.id}" data-go="#/loans"><div class="xdav cbav"><i class="i i-bank"></i></div><div class="nlm"><b>${DISC_LOAN}</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : n.kind === 'pay_due' ? `<div class="nl xdnot" data-dn="${n.id}" data-go="#/accounts/pending"><div class="xdav cbav"><i class="i i-coin"></i></div><div class="nlm"><b>${DISC_PAY}</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : n.kind === 'plan_ask' ? `<div class="nl xdnot" data-dn="${n.id}" data-go="#/service/completed"><div class="xdav cbav"><i class="i i-tool"></i></div><div class="nlm"><b>${DISC_PLAN}</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : n.kind === 'quote_fu' ? `<div class="nl xdnot" data-dn="${n.id}" ${n.lead_id ? `data-lead="${+n.lead_id}"` : 'data-go="#/leads/quoted"'}><div class="xdav cbav"><i class="i i-receipt"></i></div><div class="nlm"><b>Quotation follow-up</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : DISC_BK[n.kind] ? `<div class="nl xdnot" data-dn="${n.id}" data-go="#/settings/data"><div class="xdav cbav"><i class="i i-${n.kind === 'backup' ? 'alert' : 'download'}"></i></div><div class="nlm"><b>${DISC_BK[n.kind]}</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : DISC_PRJ[n.kind] ? `<div class="nl xdnot" data-dn="${n.id}" data-go="${discPrjGo(n)}"><div class="xdav cbav"><i class="i i-${n.kind === 'stuck' ? 'clock' : 'project'}"></i></div><div class="nlm"><b>${DISC_PRJ[n.kind]}</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : n.kind === 'assoc_fu' ? `<div class="nl xdnot" data-dn="${n.id}" data-go="${discAsGo(n)}"><div class="xdav cbav"><i class="i i-handshake"></i></div><div class="nlm"><b>Associate follow-up</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : DISC_REF[n.kind] ? `<div class="nl xdnot" data-dn="${n.id}" data-go="${discRefGo(n)}"><div class="xdav cbav"><i class="i i-userplus"></i></div><div class="nlm"><b>${DISC_REF[n.kind]}</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : DISC_MAIL[n.kind] ? `<div class="nl xdnot" data-dn="${n.id}" data-go="${discMailGo(n)}"><div class="xdav cbav ${n.kind === 'mail_fail' ? 'emtk-bad' : 'emtk-ok'}"><i class="i i-${n.kind === 'mail_fail' ? 'alert' : n.kind === 'mail_open' ? 'eye' : 'check'}"></i></div><div class="nlm"><b>${DISC_MAIL[n.kind]}</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : DISC_TSK[n.kind] ? `<div class="nl xdnot" data-dn="${n.id}" data-go="${discTskGo(n)}"><div class="xdav cbav"><i class="i i-todo"></i></div><div class="nlm"><b>${DISC_TSK[n.kind]}</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : DISC_QS[n.kind] ? `<div class="nl xdnot" data-dn="${n.id}"${discQsGo(n) ? ` data-go="${discQsGo(n)}"` : ''}><div class="xdav cbav"><i class="i i-award"></i></div><div class="nlm"><b>${DISC_QS[n.kind]}</b> <span class="mut">· ${agoStr(n.created)}</span><br><span class="u-fs13">${esc(n.text)}</span></div></div>` : `<div class="nl xdnot${discIsD(n) ? ` dty dt-${discTy(n.disc_type).k}` : ''}" data-dn="${n.id}" data-dt='${JSON.stringify(n.lead_id ? { lead_id: n.lead_id } : { customer_id: n.customer_id })}'><div class="xdav">${n.from_av ? avImg(n.from_id, n.from_av, n.from_name) : n.kind === 'end' && !n.from_id ? '<i class="i i-chat"></i>' : esc((n.from_name || '?').charAt(0).toUpperCase())}</div><div class="nlm"><b>${esc(n.kind === 'end' && !n.from_id ? 'Discussion' : n.from_name || '')}</b> ${n.kind === 'end' && !n.from_id ? 'ended automatically' : lbl[n.kind] || ''} <span class="mut">· ${agoStr(n.created)}</span>${discIsD(n) ? ' ' + discTyPill(n.disc_type) : ''}<br><span class="u-fs13"><b>${n.lead_id ? '<span class="pill b">Lead</span> ' : ''}${esc(n.customer_name || '')}</b> — ${esc(n.text.replace(/^.*?:\s/, ''))}</span></div></div>`).join('')}<div class="bsep"></div>`;
}
function discBellBind(root) {
  if ($('#dnall', root)) $('#dnall', root).onclick = async e => { e.stopPropagation(); await api('disc', 'seen', { all: 1 }); refreshNotifs(); };
  /* wa_fail: the same message by click-to-chat (sdkWaHand, app61.js); marks the line read without opening the ticket */
  $$('[data-wafb]', root).forEach(x => x.onclick = e => { e.stopPropagation(); const p = $('#bellp'); if (p) p.classList.add('hide'); const id = +x.dataset.wafb;
    if (typeof sdkWaHand === 'function') sdkWaHand({ notif: id }).then(() => { api('disc', 'seen', { id }); refreshNotifs(); }); });
  $$('[data-dn]', root).forEach(x => x.onclick = async () => { const p = $('#bellp'); if (p) p.classList.add('hide'); api('disc', 'seen', { id: +x.dataset.dn }); if (x.dataset.lead) { leadModal(+x.dataset.lead); refreshNotifs(); } else if (x.dataset.go) { location.hash = x.dataset.go; refreshNotifs(); } else if (x.dataset.dt) discOpen(JSON.parse(x.dataset.dt)); else refreshNotifs(); }); /* no target (a deleted quotation): only marked read */
}
function startDisc() {
  if (!canR('customers') && !canR('leads')) return;
  if (typeof mountBell === 'function') mountBell();
  discSummary(); refreshNotifs();
  // every 20 s while the tab is in view, 30 s in a background tab (the old setInterval picked one delay at start-up and kept it);
  // one timer only, even when boot() runs again after a sign-in
  clearTimeout(DISC.poll);
  const next = () => { DISC.poll = setTimeout(() => { if (!FRAME || !document.hidden) { refreshNotifs(); discSummary(); } next(); }, document.hidden ? 30000 : 20000); };
  next();
}
