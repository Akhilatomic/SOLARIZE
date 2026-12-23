// Referral tracking — the #/referrals page (Finance group: tabs Referrers · Rewards, the rate box for the admin), the referrer
// window (refOpen), the reward steps (approve / pay / reject / reopen / undo), and "Referred by" on a lead or a customer:
// the picker (refPick) and the small field (refField). api/referral.php; the pure rules are REF (app65.js).
// Routes: #/referrals (Referrers) · #/referrals/rewards (Rewards) · #/referrals/<id> opens that referrer over the list.
const REFP = { tab: 'referrers', q: '', st: 'all' };
const REF_DASH = '<span class="mut">—</span>';
/* who has the page: Leads or Customers "View", never a Business Associate (the same rule as ref_can_page in api/referral.php) */
const refNavOk = () => !!ME && modOn('referral') && !BA() && (canR('leads') || canR('customers'));
const refMoney = v => +v > 0 ? inr(v) : REF_DASH;
function refUnhash() { if (/^#\/referrals\/\d+/.test(location.hash)) history.replaceState(null, '', REFP.tab === 'rewards' ? '#/referrals/rewards' : '#/referrals'); }

async function pgReferrals() {
  const nav = ROUTE_N, stale = () => nav !== ROUTE_N || !/^#\/referrals(\/|$)/.test(location.hash || '');
  $$('aside [data-sub]').forEach(a => a.classList.toggle('on', a.dataset.sub === 'referrals')); const g = $('#feesg'); if (g) g.classList.add('open');
  $('#title').innerHTML = '<span class="ft t-fees"><i class="i i-wallet"></i></span><span class="ttl">Finance</span><span class="mut ttls">› Referrals</span>';
  if (!refNavOk()) { $('#main').innerHTML = '<p>Not allowed.</p>'; return; }
  const seg = location.hash.split('/')[2] || '', openId = /^\d+$/.test(seg) ? +seg : 0;
  if (seg === 'rewards') REFP.tab = 'rewards'; else if (!openId) REFP.tab = 'referrers';
  const rew = REFP.tab === 'rewards';
  let d; try { d = await api('referral', rew ? 'rewards' : 'list'); } catch (e) { return; }
  if (stale()) return;
  const fin = !!d.finance, adm = !!d.admin, w = !!d.write, c = d.counts || {};
  const tabs = [['referrers', 'Referrers', c.referrers, '#/referrals'], ['rewards', 'Rewards', c.pending, '#/referrals/rewards']];
  const sts = [['all', 'All'], ...REF.STATUSES.map(s => [s, s])];
  if (!sts.some(s => s[0] === REFP.st)) REFP.st = 'all';
  $('#main').innerHTML = `<div class="fhead pghd"><div><div class="mut pghd-s">People who send us customers. The reward is ${fin ? `<b>${esc(REF.rs(d.rate))} per kW</b>` : 'a fixed amount per kW'} of the plant, once the lead becomes a customer and the admin approves it.</div></div><span class="sp"></span>
     <button class="btn sec" id="rfrrf" type="button"><i class="i i-refresh"></i> Refresh</button>${w ? '<button class="btn" id="rfradd" type="button"><i class="i i-plus"></i> Add referrer</button>' : ''}</div>
   <div class="tabs rfr-tabs" role="tablist">${tabs.map(([k, l, n]) => `<button type="button" role="tab" data-rfrt="${k}" class="${REFP.tab === k ? 'on' : ''}" aria-selected="${REFP.tab === k}">${l}${+n ? ` <span class="rfr-n"${k === 'rewards' ? ' title="Waiting for approval"' : ''}>${+n}</span>` : ''}</button>`).join('')}</div>
   ${adm ? `<div class="card rfr-rate"><label for="rfrrate">Reward rate</label><span class="rfr-rin"><span>₹</span><input id="rfrrate" inputmode="decimal" autocomplete="off" value="${esc(String(+d.rate))}" aria-describedby="rfrrh"><span>per kW</span></span>
      ${+c.pending ? `<label class="rfr-rall"><input type="checkbox" id="rfrrall"> Also recalculate the ${+c.pending} waiting reward${+c.pending === 1 ? '' : 's'}</label>` : ''}
      <button class="btn sec sm" id="rfrrsv" type="button">Save rate</button><small class="mut" id="rfrrh">New rewards use this rate. A reward that is already waiting keeps the rate it was made with.</small></div>` : ''}
   <div class="fstats" id="rfrst"></div>
   <div class="bar fbar"><input type="search" id="rfrq" placeholder="${rew ? 'Search by customer, referrer, phone…' : 'Search by name, phone, note…'}" value="${esc(REFP.q)}" aria-label="Search">
     ${rew ? `<div class="tabs u-m0 rfr-sts">${sts.map(([k, l]) => `<button type="button" data-rfrs="${esc(k)}" class="${REFP.st === k ? 'on' : ''}">${esc(l)}</button>`).join('')}</div>` : ''}<span class="mut" id="rfrcnt"></span></div>
   <div class="card tw u-p0"><table id="rfrtb" class="ftb rfr-tb" data-min="${rew ? (adm ? 980 : 760) : (fin ? 900 : 640)}"></table></div>
   <p class="mut rfr-foot">${rew ? `kW comes from the customer’s projects, else the plant capacity, else the lead. A waiting reward follows the kW until it is approved.${fin ? '' : ' Amounts are shown to people with Finance access.'}${adm ? '' : ' Only the admin approves and pays.'}`
     : 'To say who referred a lead or a customer, use “Referred by” on the lead or on the customer’s profile. Referred = leads and customers; Converted = the ones who became customers.'}</p>`;
  const tb = $('#rfrtb'), redraw = () => { if (!stale()) pgReferrals(); };
  const stat = cards => { $('#rfrst').innerHTML = cards.map(([l, v, cl]) => `<div class="card fst ${cl || ''}"><b>${v}</b><span>${esc(l)}</span></div>`).join(''); };
  let draw;
  if (!rew) {
    const head = `<thead><tr><th style="width:44px">#</th><th>Name</th><th>Phone</th><th>Customer</th><th class="num">Referred</th><th class="num">Converted</th>${fin ? '<th class="num">Earned</th><th class="num">Paid</th><th class="num">Due</th>' : ''}<th style="width:36px"></th></tr></thead>`;
    const rowHtml = (r, i) => `<tr data-rid="${+r.id}" class="rfr-row" tabindex="0"><td class="mut">${i + 1}</td>
      <td><b>${esc(r.name)}</b>${r.customer_id ? ' <span class="pill b">Customer</span>' : ''}${+r.n_pending ? ` <span class="pill y" title="Rewards waiting for approval">${+r.n_pending} waiting</span>` : ''}${r.note ? `<div class="fsm mut">${esc(r.note)}</div>` : ''}</td>
      <td>${r.phone ? esc(r.phone) : REF_DASH}</td>
      <td>${r.customer_id ? `<a href="#/customers/${+r.customer_id}">Open profile</a>` : REF_DASH}</td>
      <td class="num">${+r.referred}</td><td class="num">${+r.converted}</td>
      ${fin ? `<td class="num">${refMoney(r.earned)}</td><td class="num">${refMoney(r.paid)}</td><td class="num">${+r.due > 0 ? `<b class="rfr-due">${inr(r.due)}</b>` : REF_DASH}</td>` : ''}
      <td class="right"><i class="i i-chev rfr-go" aria-hidden="true"></i></td></tr>`;
    draw = () => {
      const rows = REF.filterPeople(d.rows, REFP.q), sum = k => rows.reduce((t, r) => t + (+r[k] || 0), 0);
      stat([['Referrers', rows.length], ['Referred', sum('referred')], ['Became customers', sum('converted')], ...(fin ? [['Earned', inr(sum('earned'))], ['Paid', inr(sum('paid')), 'g'], ['Due', inr(sum('due')), sum('due') > 0 ? 'o' : '']] : [])]);
      $('#rfrcnt').textContent = `${rows.length} referrer${rows.length === 1 ? '' : 's'}`;
      tb.innerHTML = `${head}<tbody>${rows.slice(0, LAZY_FIRST).map(rowHtml).join('') || `<tr><td colspan="${fin ? 10 : 7}" class="mut rfr-none">${d.rows.length ? 'Nothing matches.' : 'No referrers yet. Choose “Referred by” on a lead or a customer, or add a person here.'}</td></tr>`}</tbody>`;
      let n = Math.min(rows.length, LAZY_FIRST);
      lazyMore(tb, step => { const next = rows.slice(n, n + step); tb.tBodies[0].insertAdjacentHTML('beforeend', next.map((r, j) => rowHtml(r, n + j)).join('')); n += next.length; return n < rows.length; }, n < rows.length);
      if (typeof fitSoon === 'function') fitSoon();
    };
    tb.onclick = e => { if (e.target.closest('a,button,input,select')) return; const tr = e.target.closest('tr[data-rid]'); if (tr) refOpen(+tr.dataset.rid, redraw); };
    tb.onkeydown = e => { const tr = e.target.closest('tr[data-rid]'); if (tr && e.target === tr && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); refOpen(+tr.dataset.rid, redraw); } };
  } else {
    const ACT = { approve: ['Approve', 'btn sm'], pay: ['Pay', 'btn sm ok'], reject: ['Reject', 'btn sm sec'], reopen: ['Reopen', 'btn sm sec'] };
    const head = `<thead><tr><th style="width:44px">#</th><th>Customer</th><th>Referred by</th><th>${fin ? 'kW × rate' : 'kW'}</th>${fin ? '<th class="num">Reward</th>' : ''}<th>Status</th>${adm ? '<th>Action</th>' : ''}</tr></thead>`;
    const under = r => r.status === 'Paid' && r.paid_on ? `<div class="fsm">${esc(dmy(r.paid_on))} · ${esc(r.mode || '')}${r.ref_no ? ' · ' + esc(r.ref_no) : ''}</div>${r.note ? `<div class="fsm mut">${esc(r.note)}</div>` : ''}`
      : r.status === 'Rejected' && r.reject_reason ? `<div class="fsm mut">${esc(r.reject_reason)}</div>` : r.status === 'Approved' && r.approved_name ? `<div class="fsm mut">by ${esc(r.approved_name)}</div>` : '';
    const rowHtml = (r, i) => `<tr data-wid="${+r.id}"><td class="mut">${i + 1}</td>
      <td>${r.customer_name ? `<a href="#/customers/${+r.customer_id}"><b>${esc(r.customer_name)}</b></a>` : '<span class="mut">Customer not found</span>'}${r.customer_phone ? `<div class="fsm">${esc(r.customer_phone)}</div>` : ''}</td>
      <td>${r.referrer_name ? `<button type="button" class="famt" data-rfro="${+r.referrer_id}" title="Open this referrer">${esc(r.referrer_name)}</button>` : '<span class="mut">Referrer not found</span>'}${r.referrer_phone ? `<div class="fsm">${esc(r.referrer_phone)}</div>` : ''}</td>
      <td>${fin ? esc(REF.calcTxt(r.kw, r.rate)) : +r.kw > 0 ? esc(REF.kwTxt(r.kw)) + ' kW' : '<span class="mut">kW not set yet</span>'}${fin && !+r.auto ? '<div class="fsm mut">typed amount</div>' : ''}</td>
      ${fin ? `<td class="num">${+r.amount > 0 ? `<b>${inr(r.amount)}</b>` : REF_DASH}</td>` : ''}
      <td>${pill(r.status, REF.PILL[r.status] || '')}${under(r)}</td>
      ${adm ? `<td><div class="rfr-act">${REF.actions(r.status, true).map(a => a === 'undo' ? `<button type="button" class="ib" data-rfra="undo" data-id="${+r.id}" title="${r.status === 'Paid' ? 'Undo the payment' : 'Undo the approval'}" aria-label="${r.status === 'Paid' ? 'Undo the payment' : 'Undo the approval'}"><i class="i i-undo"></i></button>`
        : `<button type="button" class="${ACT[a][1]}" data-rfra="${a}" data-id="${+r.id}">${ACT[a][0]}</button>`).join('')}</div></td>` : ''}</tr>`;
    draw = () => {
      const all = REF.filter(d.rows, REFP.q, 'all'), rows = REF.filter(d.rows, REFP.q, REFP.st), T = REF.totals(all), n1 = s => all.filter(r => r.status === s).length;
      stat([['Rewards', all.length], ['Waiting for approval', n1('Pending'), n1('Pending') ? 'b' : ''], ...(fin ? [['Waiting amount', inr(T.pending)], ['Earned', inr(T.earned)], ['Paid', inr(T.paid), 'g'], ['Due', inr(T.due), T.due > 0 ? 'o' : '']] : [['Approved', n1('Approved')], ['Paid', n1('Paid'), 'g']])]);
      $('#rfrcnt').textContent = `${rows.length} reward${rows.length === 1 ? '' : 's'}`;
      $$('[data-rfrs]').forEach(b => { const k = b.dataset.rfrs; b.textContent = `${k === 'all' ? 'All' : k} (${k === 'all' ? all.length : n1(k)})`; });
      tb.innerHTML = `${head}<tbody>${rows.slice(0, LAZY_FIRST).map(rowHtml).join('') || `<tr><td colspan="${5 + (fin ? 1 : 0) + (adm ? 1 : 0)}" class="mut rfr-none">${d.rows.length ? 'Nothing matches.' : 'No rewards yet. One starts when a referred lead becomes a customer.'}</td></tr>`}</tbody>`;
      let n = Math.min(rows.length, LAZY_FIRST);
      lazyMore(tb, step => { const next = rows.slice(n, n + step); tb.tBodies[0].insertAdjacentHTML('beforeend', next.map((r, j) => rowHtml(r, n + j)).join('')); n += next.length; return n < rows.length; }, n < rows.length);
      if (typeof fitSoon === 'function') fitSoon();
    };
    tb.onclick = e => {
      const o = e.target.closest('[data-rfro]'); if (o) return refOpen(+o.dataset.rfro, redraw);
      const b = e.target.closest('[data-rfra]'); if (!b) return;
      const r = d.rows.find(x => +x.id === +b.dataset.id); if (r) refAct(b.dataset.rfra, r, redraw);
    };
    $$('[data-rfrs]').forEach(b => b.onclick = () => { REFP.st = b.dataset.rfrs; $$('[data-rfrs]').forEach(x => x.classList.toggle('on', x === b)); draw(); });
  }
  const drawSoon = debounce(draw, 120);
  $('#rfrq').oninput = e => { REFP.q = e.target.value; drawSoon(); };
  $$('[data-rfrt]').forEach(b => b.onclick = () => { const to = tabs.find(t => t[0] === b.dataset.rfrt)[3]; REFP.q = ''; if (location.hash === to) pgReferrals(); else location.hash = to; });
  $('#rfrrf').onclick = () => pgReferrals();
  if ($('#rfradd')) $('#rfradd').onclick = () => refEdit(null, redraw);
  if ($('#rfrrsv')) $('#rfrrsv').onclick = async e => {
    const b = e.currentTarget, v = REF.num($('#rfrrate').value), all = $('#rfrrall') ? $('#rfrrall').checked : false;
    if (!(v >= 0) || v > 100000) { $('#rfrrate').focus(); return sayBad('Rate per kW: enter an amount in rupees (at most ₹1,00,000)'); }
    b.disabled = true;
    try { const j = await api('referral', 'rate_save', { rate: v, apply_pending: all ? 1 : 0 }); toast(`Reward rate: ${REF.rs(j.rate)} per kW${+j.updated ? ` · ${+j.updated} waiting reward${+j.updated === 1 ? '' : 's'} recalculated` : ''}`); redraw(); } catch (x) { b.disabled = false; }
  };
  draw();
  if (openId) refOpen(openId, redraw);
}

/* One step on a reward (the admin). r = a row of referral/rewards; after() runs once it changed. */
async function refAct(action, r, after) {
  const who = `${r.referrer_name || 'the referrer'} · for referring ${r.customer_name || 'a customer'}`;
  try {
    if (action === 'approve') {
      const calc = REF.amount(r.kw, r.rate);
      const v = await askText(`Approve the referral reward?\n\n${who}. ${REF.calcTxt(r.kw, r.rate)}${calc > 0 ? ' = ' + REF.rs(calc) : ''}. Type another amount if a different reward was agreed.`, calc > 0 ? String(calc) : '');
      if (v === null) return;
      const a = REF.approveAmount(v, calc); if (!a.ok) return sayBad(a.why);
      await api('referral', 'approve', a.typed ? { id: r.id, amount: a.amount } : { id: r.id }); toast('Reward approved: ' + REF.rs(a.amount));
    } else if (action === 'pay') { refPay(r, after); return; }
    else if (action === 'reject') {
      const why = await askText(`Reject this referral reward?\n\n${who}. Write the reason; it can be reopened later.`, ''); if (why === null) return;
      if (!why.trim()) return sayBad('Write why the reward is rejected');
      await api('referral', 'reject', { id: r.id, reason: why.trim() }); toast('Reward rejected');
    } else if (action === 'reopen') {
      if (!(await ask(`Reopen this rejected reward?\n\n${who}. It waits for approval again.`))) return;
      await api('referral', 'reopen', { id: r.id }); toast('Reward reopened');
    } else if (action === 'undo') {
      if (!(await ask(r.status === 'Paid' ? `Undo the payment?\n\n${who}. The payment details are cleared and the reward is Approved again.` : `Undo the approval?\n\n${who}. The reward waits for approval again and follows the kW.`))) return;
      await api('referral', 'undo', { id: r.id }); toast(r.status === 'Paid' ? 'Payment undone' : 'Approval undone');
    } else return;
  } catch (x) { return; }
  if (after) after();
}
/* the payment of an approved reward: date, mode, reference (not for Cash), note */
function refPay(r, after) {
  const td = today();
  const m = modal(`<div class="rfr-w"><h2 class="u-mt0">Record the payment</h2><p class="mut u-mtn6">${esc(r.referrer_name || 'Referrer')} · for referring ${esc(r.customer_name || 'a customer')} · <b>${inr(r.amount)}</b></p>
    ${r.pay_to ? `<p class="rfr-payto"><i class="i i-card"></i><span>Pay to: <b>${esc(r.pay_to)}</b></span></p>` : ''}
    <div class="rfr-grid"><div><label for="rfrpd">Paid on</label><input type="date" id="rfrpd" value="${esc(td)}" max="${esc(td)}"></div>
     <div><label for="rfrpm">Mode</label><select id="rfrpm">${REF.MODES.map(x => `<option ${x === 'UPI' ? 'selected' : ''}>${esc(x)}</option>`).join('')}</select></div></div>
    <label for="rfrpref">Transaction / cheque no. <span class="mut" id="rfrprh"></span></label><input id="rfrpref" maxlength="80" autocomplete="off">
    <label for="rfrpn">Note <span class="mut">(optional)</span></label><input id="rfrpn" maxlength="300" ${SPELL}>
    <div class="bar rfr-wf"><button class="btn" id="rfrpsv" type="button">Record payment</button><button class="btn sec" id="rfrpx" type="button">Cancel</button></div></div>`);
  m.classList.add('rfr-m');
  const hint = () => { $('#rfrprh', m).textContent = REF.payNeedsRef($('#rfrpm', m).value) ? '· needed' : '· not needed for Cash'; };
  $('#rfrpm', m).onchange = hint; hint();
  $('#rfrpx', m).onclick = () => m.remove();
  $('#rfrpsv', m).onclick = async e => {
    const b = e.currentTarget, f = { id: r.id, paid_on: $('#rfrpd', m).value, mode: $('#rfrpm', m).value, ref_no: $('#rfrpref', m).value.trim(), note: $('#rfrpn', m).value.trim() };
    const bad = REF.payCheck(f, td); if (bad) return sayBad(bad);
    b.disabled = true;
    try { await api('referral', 'pay', f); toast('Payment recorded: ' + REF.rs(r.amount)); m.remove(); if (after) after(); } catch (x) { b.disabled = false; }
  };
}

/* The referrer window: who they are, who they referred (customers with the reward's status, open leads), Edit / Delete. */
async function refOpen(id, after) {
  let d; try { d = await api('referral', 'referrer_get', undefined, '&id=' + (+id)); } catch (e) { refUnhash(); return; }
  const r = d.referrer, fin = !!d.finance, w = !!d.write, T = REF.totals(d.rewards || []), rwOf = {};
  (d.rewards || []).forEach(x => { rwOf[x.customer_id] = x; });
  const fact = (l, v) => `<div class="rfr-fc"><span>${esc(l)}</span><b>${v}</b></div>`;
  const cust = (d.customers || []).map(c => { const x = rwOf[c.id];
    return `<div class="rfr-li"><div class="rfr-lm"><a href="#/customers/${+c.id}" data-rfrx><b>${esc(c.name)}</b></a><small class="mut">${esc([c.phone, +c.kw > 0 ? REF.kwTxt(c.kw) + ' kW' : '', c.district, c.created ? 'since ' + dmy(c.created) : ''].filter(Boolean).join(' · '))}</small></div>
      <div class="rfr-ls">${x ? pill(x.status, REF.PILL[x.status] || '') + (fin && +x.amount > 0 ? `<b>${inr(x.amount)}</b>` : '') : '<span class="mut">No reward</span>'}</div></div>`; }).join('');
  const leads = (d.leads || []).map(l => `<div class="rfr-li"><div class="rfr-lm"><button type="button" class="famt" data-rfrl="${+l.id}">${esc(l.name)}</button><small class="mut">${esc([l.city, +l.kw > 0 ? REF.kwTxt(l.kw) + ' kW' : '', l.owner_name ? 'with ' + l.owner_name : '', l.created ? 'added ' + dmy(l.created) : ''].filter(Boolean).join(' · '))}</small></div>
      <div class="rfr-ls">${pill(l.status || 'New', typeof stageCls === 'function' ? stageCls(l.status) : '')}</div></div>`).join('');
  const m = modal(`<div class="rfr-w"><div class="rfr-wh"><small class="mut">Referrer${r.customer_id ? ' · a customer' : ''}</small><h2>${esc(r.name)}</h2></div>
    <div class="rfr-fcs">${fact('Phone', r.phone ? `<a href="tel:${esc(r.phone)}">${esc(r.phone)}</a>` : REF_DASH)}${r.customer_id ? fact('Customer', `<a href="#/customers/${+r.customer_id}" data-rfrx>Open profile</a>`) : ''}${fact('Referred', +r.referred)}${fact('Converted', +r.converted)}${fin ? fact('Earned', inr(T.earned)) + fact('Paid', inr(T.paid)) + fact('Due', inr(T.due)) : ''}</div>
    ${fin && r.pay_to ? `<p class="rfr-payto"><i class="i i-card"></i><span>Pay to: <b>${esc(r.pay_to)}</b></span></p>` : ''}${r.note ? `<p class="rfr-note">${esc(r.note)}</p>` : ''}
    <h3 class="rfr-h">Customers they referred <span class="pill">${(d.customers || []).length}</span></h3><div class="rfr-list">${cust || '<p class="mut rfr-nil">None yet.</p>'}</div>
    <h3 class="rfr-h">Leads they referred <span class="pill">${(d.leads || []).length + (+d.leads_hidden || 0)}</span></h3><div class="rfr-list">${leads || (+d.leads_hidden ? '' : '<p class="mut rfr-nil">No open leads.</p>')}</div>
    ${+d.leads_hidden ? `<p class="mut rfr-nil">${+d.leads_hidden} more lead${+d.leads_hidden === 1 ? ' is' : 's are'} with other staff.</p>` : ''}
    <p class="mut rfr-meta">Added ${r.created_name ? 'by ' + esc(r.created_name) + ' ' : ''}on ${esc(dmy(r.created))}</p>
    <div class="bar rfr-wf">${w ? '<button class="btn sec" id="rfroe" type="button"><i class="i i-pencil"></i> Edit</button>' : ''}${(d.rewards || []).length ? '<a class="btn sec" href="#/referrals/rewards" data-rfrx id="rfrorw">Rewards</a>' : ''}<span class="sp"></span>
      ${w ? '<button class="btn bad" id="rfrod" type="button"><i class="i i-trash"></i> Delete</button>' : ''}<button class="btn sec" id="rfrox" type="button">Close</button></div></div>`, 1);
  m.classList.add('rfr-m');
  /* closed in any way: the address loses the referrer id; the list redraws if something changed */
  let changed = false;
  new MutationObserver((x, ob) => { if (document.body.contains(m)) return; ob.disconnect(); refUnhash(); if (changed && after) after(); }).observe(document.body, { childList: true });
  $('#rfrox', m).onclick = () => m.remove();
  $$('[data-rfrx]', m).forEach(a => a.addEventListener('click', () => { if (a.id === 'rfrorw') { REFP.q = r.name; REFP.st = 'all'; changed = true; } m.remove(); })); /* Rewards: that tab, searched for this referrer (redrawn when it is already open) */
  $$('[data-rfrl]', m).forEach(b => b.onclick = () => { const lid = +b.dataset.rfrl; m.remove(); if (typeof leadModal === 'function') leadModal(lid); });
  if ($('#rfroe', m)) $('#rfroe', m).onclick = () => refEdit(r, () => { changed = true; m.remove(); refOpen(id, after); });
  if ($('#rfrod', m)) $('#rfrod', m).onclick = async e => {
    const b = e.currentTarget;
    if (!(await ask(`Delete the referrer ${r.name}?\n\nOnly someone who referred nobody can be deleted. They go to the Recycle bin, where they can be restored for a while.`))) return;
    b.disabled = true;
    try { await api('referral', 'referrer_delete', { id: r.id }); toast('Referrer moved to the Recycle bin'); changed = true; m.remove(); } catch (x) { b.disabled = false; }
  };
}

/* Add a person (r = null) or edit a referrer. A customer referrer's name and phone belong to the customer profile. done(referrer). */
function refEdit(r, done) {
  const isC = !!(r && r.customer_id), keepPay = !!r && r.pay_to === undefined; /* no Finance: "pay to" is not shown, and is kept unless typed */
  const m = modal(`<div class="rfr-w"><h2 class="u-mt0">${r ? 'Edit referrer' : 'Add a referrer'}</h2>
    <p class="mut u-mtn6">${isC ? 'This referrer is a customer: the name and the phone come from the customer’s profile.' : r ? 'One person per phone number.' : 'A friend, electrician, contractor… For a customer who refers others, choose them under “Referred by” on the lead or the customer.'}</p>
    <div class="rfr-grid"><div><label for="rfren">Name</label><input id="rfren" maxlength="120" value="${esc(r ? r.name : '')}"${isC ? ' disabled' : ''} autocomplete="off"></div>
     <div><label for="rfrep">Phone</label><input id="rfrep" type="tel" inputmode="tel" maxlength="30" value="${esc(r ? r.phone : '')}"${isC ? ' disabled' : ''} autocomplete="off"></div></div>
    <label for="rfrept">Pay to <span class="mut">(UPI ID or bank details, optional)</span></label><input id="rfrept" maxlength="200" value="${esc(r && r.pay_to ? r.pay_to : '')}"${keepPay ? ' placeholder="Kept as it is unless you type here"' : ''} autocomplete="off">
    <label for="rfreno">Note <span class="mut">(optional)</span></label><input id="rfreno" maxlength="500" value="${esc(r ? r.note || '' : '')}" ${SPELL}>
    <div class="bar rfr-wf"><button class="btn" id="rfresv" type="button">${r ? 'Save' : 'Add referrer'}</button><button class="btn sec" id="rfrex" type="button">Cancel</button></div></div>`);
  m.classList.add('rfr-m');
  $('#rfrex', m).onclick = () => m.remove();
  $('#rfresv', m).onclick = async e => {
    const b = e.currentTarget, o = { name: $('#rfren', m).value.trim(), phone: $('#rfrep', m).value.trim(), note: $('#rfreno', m).value.trim() }, pt = $('#rfrept', m).value.trim();
    if (!isC) { const bad = REF.personCheck(o); if (bad) { $(/name/i.test(bad) ? '#rfren' : '#rfrep', m).focus(); return sayBad(bad); } }
    if (!keepPay || pt) o.pay_to = pt;
    if (r) o.id = r.id;
    b.disabled = true;
    try { const j = await api('referral', 'referrer_save', o); toast(j.existing ? `${j.referrer.name} is already a referrer with this phone` : r ? 'Referrer saved' : 'Referrer added'); m.remove(); if (done) done(j.referrer); } catch (x) { b.disabled = false; }
  };
  setTimeout(() => { const f = $(isC ? '#rfrept' : '#rfren', m); if (f) f.focus(); });
}

/* The "Referred by" picker: search customers and referrers, or add a new person (name + phone).
   opts = { current: referrer | null, who: the record's name, skip_customer: the customer being edited }.
   Resolves with the chosen referrer {id, name, phone, customer_id}, { id: 0 } for "nobody", or null when closed. */
function refPick(opts) {
  opts = opts || {};
  return new Promise(res => {
    const cur = opts.current || null;
    const m = modal(`<div class="rfr-w"><h2 class="u-mt0">Referred by</h2><p class="mut u-mtn6">${opts.who ? 'Who referred ' + esc(opts.who) + '?' : 'Who sent this lead to us?'} Search a customer or a referrer, or add a new person.</p>
      ${cur ? `<div class="rfr-cur"><span><i class="i i-userplus"></i>Now: <b>${esc(cur.name)}</b></span><button type="button" class="btn sec sm" id="rfrpno">Remove</button></div>` : ''}
      <input type="search" id="rfrpq" placeholder="Search by name or phone…" aria-label="Search a customer or a referrer" autocomplete="off">
      <div class="rfr-pr" id="rfrpres" aria-live="polite"></div>
      <details class="rfr-new" id="rfrpnew"><summary><i class="i i-plus"></i> Add a new person</summary>
       <div class="rfr-grid"><div><label for="rfrpnn">Name</label><input id="rfrpnn" maxlength="120" autocomplete="off"></div><div><label for="rfrpnp">Phone</label><input id="rfrpnp" type="tel" inputmode="tel" maxlength="30" autocomplete="off"></div></div>
       <button type="button" class="btn sm" id="rfrpna"><i class="i i-plus"></i> Add and choose</button></details></div>`);
    m.classList.add('rfr-m', 'rfr-pk');
    let done = false; const end = v => { if (done) return; done = true; ob.disconnect(); m.remove(); res(v); };
    const ob = new MutationObserver(() => { if (!document.body.contains(m)) end(null); }); ob.observe(document.body, { childList: true });
    const inp = $('#rfrpq', m), out = $('#rfrpres', m); let tm = 0, seq = 0, hits = [];
    const show = (r, q) => {
      hits = [...(r.referrers || []).map(x => ({ t: 'r', x })), ...(r.customers || []).map(x => ({ t: 'c', x }))];
      out.innerHTML = hits.length ? hits.map((h, i) => `<button type="button" class="rfr-ph" data-ph="${i}"><i class="i i-${h.t === 'c' || h.x.customer_id ? 'users' : 'user'}"></i><span><b>${esc(h.x.name)}</b><small class="mut">${esc([h.t === 'c' ? 'Customer' : h.x.customer_id ? 'Customer · referrer' : 'Referrer', h.x.phone, h.t === 'c' ? h.x.district : ''].filter(Boolean).join(' · '))}</small></span></button>`).join('')
        : `<p class="mut">${q ? 'Nobody found. Add them as a new person below.' : 'No referrers yet. Search a customer, or add a new person below.'}</p>`;
      if (!hits.length && q) { const dg = /^[\d\s+()-]+$/.test(q); if (!$('#rfrpnn', m).value && !dg) $('#rfrpnn', m).value = q; if (!$('#rfrpnp', m).value && dg) $('#rfrpnp', m).value = q; $('#rfrpnew', m).open = true; }
    };
    const find = async q => { const my = ++seq; let r; try { r = await api('referral', 'find', undefined, '&q=' + encodeURIComponent(q) + (+opts.skip_customer ? '&skip_customer=' + (+opts.skip_customer) : '')); } catch (e) { return; }
      if (my !== seq || done) return; show(r, q); };
    inp.oninput = () => { clearTimeout(tm); tm = setTimeout(() => find(inp.value.trim()), 250); };
    out.onclick = async e => {
      const b = e.target.closest('[data-ph]'); if (!b) return; const h = hits[+b.dataset.ph]; if (!h) return;
      if (h.t === 'r') return end(h.x);
      b.disabled = true; /* a customer who has not referred anyone before: their referrer row is made now */
      try { const j = await api('referral', 'referrer_save', { customer_id: h.x.id }); end(j.referrer); } catch (x) { b.disabled = false; }
    };
    if ($('#rfrpno', m)) $('#rfrpno', m).onclick = () => end({ id: 0 });
    $('#rfrpna', m).onclick = async e => {
      const b = e.currentTarget, o = { name: $('#rfrpnn', m).value.trim(), phone: $('#rfrpnp', m).value.trim() };
      const bad = REF.personCheck(o); if (bad) { $(/name/i.test(bad) ? '#rfrpnn' : '#rfrpnp', m).focus(); return sayBad(bad); }
      b.disabled = true;
      try { const j = await api('referral', 'referrer_save', o); if (j.existing) toast(`${j.referrer.name} is already a referrer with this phone`); end(j.referrer); } catch (x) { b.disabled = false; }
    };
    find('');
    setTimeout(() => inp.focus());
  });
}

/* The small "Referred by" field: the name with Choose / Change. On a saved record (lead_id or customer_id) a choice is saved at
   once (referral/set); on a new record it is only kept, and the form sends it with the save (handle.id() / handle.phone()).
   o = { lead_id | customer_id, referrer, can, who, skip_customer, compact, source: () => the lead source (for the reminder), onChange }. */
function refField(el, o) {
  const st = { r: o.referrer || null }, k = +o.lead_id ? 'lead_id' : +o.customer_id ? 'customer_id' : '', id = +(o.lead_id || o.customer_id || 0);
  el.classList.add('rfr-f');
  const draw = () => {
    const r = st.r, nd = !!o.can && !r && typeof o.source === 'function' && REF.nudge(o.source(), 0);
    el.classList.toggle('rfr-nudge', nd);
    el.innerHTML = `${r ? `<span class="rfr-fw" title="Referred by ${esc(r.name)}"><i class="i i-userplus"></i><span class="rfr-fn">${esc(r.name)}</span>${r.phone && !o.compact ? `<small class="mut">${esc(r.phone)}</small>` : ''}</span>` : '<span class="rfr-fw mut">Nobody</span>'}${o.can ? `<button type="button" class="owbtn" data-rfrpick>${r ? 'Change' : 'Choose'}</button>` : ''}${nd ? '<small class="rfr-hint">The source is Referral: choose who referred this lead.</small>' : ''}`;
    const b = $('[data-rfrpick]', el); if (b) b.onclick = pick;
  };
  const pick = async () => {
    const p = await refPick({ current: st.r, who: o.who || '', skip_customer: o.skip_customer || 0 }); if (p === null) return;
    const next = +p.id ? p : null;
    if (id) {
      try { const j = await api('referral', 'set', { [k]: id, referrer_id: next ? +next.id : 0, referrer_phone: next ? next.phone || '' : '' }); st.r = j.referrer || null; } catch (e) { return; }
      toast(st.r ? 'Referred by ' + st.r.name : 'Referrer removed');
    } else st.r = next;
    if (document.body.contains(el)) draw();
    if (o.onChange) o.onChange(st.r);
  };
  draw();
  return { get: () => st.r, id: () => st.r ? +st.r.id : 0, phone: () => st.r ? st.r.phone || '' : '', redraw: draw };
}
