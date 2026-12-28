// Business Associates page (#/associates, api/associates.php; owner 2026-12-28; the admin, and roles given "Business Associates" in User access: View = look, Edit = change): people who bring us customers. A website sign-up comes in
// as a lead and is moved here with Leads › ⋯ › Convert to Business Associate; others are added by hand.
/* Pure rules (Node-tested in tests/assoc.test.js) */
const ASSOC = {
  CLS: { New: 'b', Contacted: 'c', 'Onboarding pending': 'y', Active: 'g', 'Not active': '' },
  DIST: ['Thiruvananthapuram', 'Kollam', 'Pathanamthitta', 'Alappuzha', 'Kottayam', 'Idukki', 'Ernakulam', 'Thrissur', 'Palakkad', 'Malappuram', 'Kozhikode', 'Wayanad', 'Kannur', 'Kasaragod'],
  /* the answers of a website form as the lead's notes hold them ("District: Kollam"), by label */
  answer(notes, ...labels) { for (const l of labels) { const m = new RegExp('^' + l + ':[ \\t]*(.+)$', 'im').exec(String(notes || '')); if (m) return m[1].trim(); } return ''; },
  /* the form's first values when a lead is converted */
  fromLead(l) { const n = l.notes; return { lead_id: l.id, name: l.name || '', phone: l.phone || '', email: l.email || '', district: this.answer(n, 'District'), place: l.city || l.location || '', profession: this.answer(n, 'Profession', 'Occupation', 'Current work'), status: 'New', owner_id: l.assigned_to || 0, enquiry: n || '' }; },
  /* papers = the admin's list; a tick for one no longer on the list is not counted */
  papers(r, list) { const got = r.papers || {}, L = list || []; return { n: L.filter(x => got[x]).length, of: L.length, missing: L.filter(x => !got[x]) }; },
  due(r, today) { return !!r.followup && r.status !== 'Not active' && r.followup <= today; },
  /* st = a status, 'due' = follow-up today or late, '' = all; people to follow up now come first, the rest newest first */
  filter(rows, st, q, dist, today) {
    const t = String(q || '').trim().toLowerCase();
    const L = rows.filter(r => (!st || (st === 'due' ? this.due(r, today) : r.status === st)) && (!dist || r.district === dist) && (!t || [r.name, r.phone, r.email, r.district, r.place, r.profession, r.note, r.remark, r.owner_name].join(' ').toLowerCase().includes(t)));
    return L.map((r, i) => [this.due(r, today) ? r.followup : '9', i, r]).sort((a, b) => a[0] < b[0] ? -1 : a[0] > b[0] ? 1 : a[1] - b[1]).map(x => x[2]);
  }
};
if (typeof module !== 'undefined') module.exports = { ASSOC };

const ASQ = { st: '', q: '', dist: '' };
/* The form: x = a row of the page, a lead ({lead: l}) to convert, or nothing to add by hand. meta = {staff, logins} (admin). Gives true when saved. */
async function assocBox(x, meta) {
  let l = x && x.lead;
  if (l) { l = { ...l, ...(await api('leads', 'get', undefined, '&id=' + l.id)) }; if (!meta) meta = await api('associates', 'list'); }
  const r = l ? ASSOC.fromLead(l) : x || { status: 'New' }, isNew = !r.id, m0 = meta || {}, op = (L, none) => [['', none], ...(L || []).map(u => [u.id, u.name + (+u.active === 0 ? ' (inactive)' : '')])];
  const dist = r.district && !ASSOC.DIST.includes(r.district) ? [r.district, ...ASSOC.DIST] : ASSOC.DIST;
  const F = [{ k: 'name', l: 'Full name' }, { k: 'phone', l: 'Mobile number', t: 'tel' }, { k: 'email', l: 'Email (optional)', t: 'email' }, { k: 'district', l: 'District', opts: [['', 'Choose…'], ...dist] }, { k: 'place', l: 'Town or PIN code' }, { k: 'profession', l: 'Profession' },
    { k: 'status', l: 'Status', opts: Object.keys(ASSOC.CLS) }, ...(m0.staff ? [{ k: 'owner_id', l: 'Handled by', opts: op(m0.staff, 'Me') }] : []), ...(m0.logins && m0.logins.length ? [{ k: 'user_id', l: 'Their CRM login (if they have one)', opts: op(m0.logins, 'No login yet') }] : []),
    { k: 'note', l: 'Note', t: 'textarea', rows: 2, full: 1, spell: 1 }];
  return new Promise(res => {
    const m = modal(`<h2 class="u-mt0">${l ? 'Convert to Business Associate' : isNew ? 'Add a Business Associate' : 'Edit associate'}</h2>${l ? '<p class="mut u-mtn6">The lead leaves the Leads page and is kept on the Business Associates page.</p>' : ''}
      <div class="two">${F.map(f => fld(f, r)).join('')}</div>${r.enquiry ? `<details class="morebox"><summary><i class="i i-chev"></i><b>Website enquiry</b><small>What they wrote</small></summary><p class="as-enq">${esc(r.enquiry)}</p></details>` : ''}
      <div class="bar u-mt14"><button class="btn" id="assv">${l ? 'Convert' : isNew ? 'Add' : 'Save'}</button><button class="btn sec" id="asx">Cancel</button></div>`);
    let done = false; const end = v => { if (!done) { done = true; res(v); } };
    new MutationObserver((_, o) => { if (!m.isConnected) { o.disconnect(); end(false); } }).observe(document.body, { childList: true });
    $('#asx', m).onclick = () => m.remove();
    $('#assv', m).onclick = async e => { const b = e.currentTarget, o = collect(m);
      if (!o.name.trim()) return sayBad('Name required'); if (!o.phone.trim() && !+o.user_id) return sayBad('Mobile number required');
      if (r.id && r.status !== 'Active' && meta && !await asReady(r, meta, o.status)) return;
      b.disabled = true; try { await api('associates', 'save', { ...o, id: r.id || 0, lead_id: r.id ? 0 : r.lead_id || 0 }); end(true); m.remove(); toast(l ? `${o.name.trim()} is now on the Business Associates page` : 'Saved'); } catch (x2) { b.disabled = false; } };
  });
}
/* the status pill is a button: click it to choose another one */
const asPill = r => !canW('associates') ? pill(r.status, ASSOC.CLS[r.status]) : `<button type="button" class="pill as-st ${ASSOC.CLS[r.status] || ''}" data-st title="Change the status" aria-haspopup="menu">${esc(r.status)}<i class="i i-chev"></i></button>`;
const asFollow = r => r.followup ? `<span class="${ASSOC.due(r, today()) ? 'nf-due' : ''}">${r.followup === today() ? 'Today' : esc(dshort(r.followup))}</span>` : '<span class="mut">—</span>';
/* before Active: say which papers are missing (a reminder, not a block) */
async function asReady(r, d, to) { const p = ASSOC.papers(r, d.papers); return to !== 'Active' || !p.missing.length || await ask(`${p.missing.length} paper${p.missing.length === 1 ? '' : 's'} not received yet\n\n${r.name}: ${p.missing.join(', ')}.\nSet Active anyway?`); }
async function asSet(r, o, msg) { await api('associates', 'update', { id: r.id, ...o }); Object.assign(r, o); toast(msg); }
/* One associate: contact, status, next follow-up, remarks with the history, what they wrote on the website */
async function assocView(r, d, reload) {
  const w = canW('associates');
  const m = modal(`<h2 class="u-mt0">${esc(r.name)}</h2><p class="mut u-mtn6">${esc([r.profession, r.place, r.district].filter(Boolean).join(' · ') || 'Business Associate')}</p>
    <div class="bar as-do">${r.phone ? `<a class="btn" href="tel:${esc(r.phone)}"><i class="i i-phone"></i> ${esc(r.phone)}</a><button class="btn sec" id="avwa"><i class="i i-whatsapp"></i> WhatsApp</button>` : ''}${r.email ? `<a class="btn sec" href="mailto:${esc(r.email)}"><i class="i i-mail"></i> Email</a>` : ''}<span class="sp"></span>${w ? '<button class="btn sec" id="aved"><i class="i i-pencil"></i> Edit</button>' : ''}</div>
    <label>Status</label><div class="as-steps" role="group" aria-label="Status">${d.statuses.map(s => `<button type="button" data-s="${esc(s)}"${w ? '' : ' disabled'}><i class="sdy-dot ${ASSOC.CLS[s]}"></i>${esc(s)}</button>`).join('')}</div>
    <div class="as-pp"><div class="as-ph"><label>Onboarding papers <span class="mut u-fw400" id="avpn"></span></label>${isAdm() ? '<button type="button" class="btn sec sm" id="avpe">Edit list</button>' : ''}</div><div id="avpl"></div></div>
    <div class="two"><div><label for="avfu">Next follow-up <span class="mut u-fw400">· alert at 9 am</span></label><div class="as-fu"><input type="date" id="avfu" min="${today()}" value="${esc(r.followup || '')}"${w ? '' : ' disabled'}><button type="button" class="btn sec sm" id="avfx">Clear</button></div></div>
     <div><label>Handled by</label><p class="as-v">${esc(r.owner_name || '—')}</p></div></div>
    ${r.note ? `<label>Note</label><p class="as-v as-enq">${esc(r.note)}</p>` : ''}
    ${w ? `<label for="avrm">Remarks</label><textarea id="avrm" rows="2" maxlength="1000" ${SPELL} placeholder="e.g. Called today. Will send ID proof on Monday."></textarea><div class="bar u-mt12"><button class="btn sm" id="avrs">Add remark</button></div>` : '<label>Remarks</label>'}
    <div class="sdy-rml" id="avlog"><p class="mut">Loading…</p></div>
    ${isAdm() ? '<div class="as-pp"><div class="as-ph"><label>Customers they brought <span class="mut u-fw400" id="avcn"></span></label><button type="button" class="btn sec sm" id="avca"><i class="i i-plus"></i> Add customer</button></div><div id="avcl"></div></div><div class="as-pp"><div class="as-ph"><label>CRM login</label><span id="avlg"></span></div></div>' : ''}
    ${r.enquiry ? `<details class="morebox"><summary><i class="i i-chev"></i><b>Website enquiry</b><small>What they wrote</small></summary><p class="as-enq">${esc(r.enquiry)}</p></details>` : ''}`);
  let changed = false; new MutationObserver((_, o) => { if (!m.isConnected) { o.disconnect(); if (changed) reload(); } }).observe(document.body, { childList: true });
  const steps = () => $$('[data-s]', m).forEach(b => { const on = b.dataset.s === r.status; b.classList.toggle('on', on); b.setAttribute('aria-pressed', on); });
  const fu = () => { const i = $('#avfu', m); i.classList.toggle('as-late', ASSOC.due(r, today())); $('#avfx', m).hidden = !w || !r.followup; };
  const papers = () => { const p = ASSOC.papers(r, d.papers), got = r.papers || {}; $('#avpn', m).textContent = `· ${p.n} of ${p.of} received`;
    $('#avpl', m).innerHTML = d.papers.map((x, i) => `<label class="as-pc"><input type="checkbox" data-pp="${i}" ${got[x] ? 'checked' : ''} ${w ? '' : 'disabled'}><span>${esc(x)}</span>${got[x] ? `<small class="mut">${esc(dshort(got[x].on))}${got[x].by ? ' · ' + esc(got[x].by) : ''}</small>` : ''}</label>`).join('');
    if (w) $$('[data-pp]', m).forEach(c => c.onchange = async () => { const x = d.papers[+c.dataset.pp], on = c.checked; c.disabled = true;
      try { await api('associates', 'update', { id: r.id, paper: x, on: on ? 1 : 0 }); const g = { ...(r.papers || {}) }; if (on) g[x] = { on: today(), by: ME.name }; else delete g[x]; r.papers = g; changed = true; toast(x + (on ? ' received' : ': tick removed')); log(); } catch (e) { } papers(); }); };
  /* the admin's part: the customers with their commission (the same record as Finance › Commission) and the login */
  const money = o => { const L = o.customers; $('#avcn', m).textContent = L.length ? `· ${L.length}` : '';
    $('#avcl', m).innerHTML = L.map((c, i) => `<div class="as-w"><div><a href="#/customers/${+c.id}"><b>${esc(c.name)}</b></a><small class="mut">${esc([c.phone, c.district].filter(Boolean).join(' · '))}</small></div><span class="as-cm">${+c.amount > 0 ? `${inr(c.amount)}<small class="mut">${+c.paid > 0 ? inr(c.paid) + ' paid' : 'not paid yet'}</small>` : '<span class="mut">Commission not set</span>'}</span><button type="button" class="btn sec sm" data-cm="${i}">Commission</button></div>`).join('') || '<p class="mut u-m0">None yet. Add the customers this person brought.</p>';
    $$('[data-cm]', m).forEach(b => b.onclick = async () => { const c = L[+b.dataset.cm], x = await api('comm', 'for_customer', undefined, '&customer_id=' + (+c.id)); if (x.row) commEdit(x.row, x.people, () => { changed = true; log(); }); else toast('Open Finance › Commission for this customer', true); });
    $('#avlg', m).innerHTML = o.login ? `<b>${esc(o.login.username)}</b> <span class="pill ${o.login.on ? 'g' : ''}">${o.login.on ? 'On' : 'Switched off'}</span>` : '<button type="button" class="btn sec sm" id="avlc"><i class="i i-userplus"></i> Create CRM login</button>';
    if ($('#avlc', m)) $('#avlc', m).onclick = () => asLogin(r, () => { changed = true; r.login_on = 1; log(); }); };
  const log = async () => { const o = await api('associates', 'get', undefined, '&id=' + r.id), L = o.log; if (!m.isConnected) return; if (o.customers) money(o);
    $('#avlog', m).innerHTML = L.map(x => `<div class="sdy-rmi"><p${x.kind === 'status' ? ' class="mut"' : ''}>${esc(x.text)}</p><small class="mut">${esc(x.user)} · ${sdyWhen(x.created)}</small></div>`).join('') || '<p class="mut">No remarks yet.</p>'; };
  steps(); fu(); papers(); log();
  if ($('#avca', m)) $('#avca', m).onclick = () => asPick(r, () => { changed = true; log(); });
  if ($('#avpe', m)) $('#avpe', m).onclick = () => asPapers(d, papers);
  if ($('#avwa', m)) $('#avwa', m).onclick = () => { m.remove(); waOpen({ name: r.name, phone: r.phone, lead_id: r.lead_id || undefined }); };
  if (!w) return;
  $('#aved', m).onclick = async () => { changed = false; m.remove(); await assocBox(r, d); reload(); };
  $$('[data-s]', m).forEach(b => b.onclick = async () => { if (b.dataset.s === r.status || !await asReady(r, d, b.dataset.s)) return; try { await asSet(r, { status: b.dataset.s }, 'Status: ' + b.dataset.s); changed = true; steps(); fu(); log(); } catch (e) { } });
  $('#avfu', m).onchange = async e => { const v = e.target.value; try { await asSet(r, { followup: v }, v ? 'Follow up on ' + dshort(v) : 'Follow-up removed'); changed = true; } catch (x) { e.target.value = r.followup || ''; } fu(); };
  $('#avfx', m).onclick = async () => { try { await asSet(r, { followup: '' }, 'Follow-up removed'); changed = true; $('#avfu', m).value = ''; fu(); } catch (e) { } };
  $('#avrs', m).onclick = async e => { const t = $('#avrm', m), v = t.value.trim(), b = e.currentTarget; if (!v) return sayBad('Type the remark'); b.disabled = true;
    try { await asSet(r, { remark: v }, 'Remark added'); changed = true; t.value = ''; log(); } catch (x) { } b.disabled = false; };
}
/* pick a customer this person brought */
async function asPick(r, done) {
  const cs = (await api('associates', 'candidates', undefined, '&id=' + r.id)).rows;
  const m = modal(`<h2 class="u-mt0">Add a customer</h2><p class="mut u-mtn6">Which customer did ${esc(r.name)} bring? The commission then goes to them.</p><input id="apq" type="search" placeholder="Search name, phone, district…" aria-label="Search customers"><div class="fcl2" id="apl"></div><div class="bar u-mt12"><button class="btn sec" id="apx">Cancel</button></div>`);
  const dr = () => { const t = $('#apq', m).value.trim().toLowerCase(), L = cs.filter(c => !t || [c.name, c.phone, c.district].join(' ').toLowerCase().includes(t)).slice(0, 100);
    $('#apl', m).innerHTML = L.map(c => `<button type="button" class="fci cmn-pick" data-pk="${+c.id}"><span><b>${esc(c.name)}</b><small class="mut">${esc([c.phone, c.district, c.by_name ? 'with ' + c.by_name : ''].filter(Boolean).join(' · '))}</small></span></button>`).join('') || '<p class="mut">No customer matches.</p>'; };
  $('#apq', m).oninput = dr; dr(); $('#apq', m).focus(); $('#apx', m).onclick = () => m.remove(); let busy = false;
  $('#apl', m).onclick = async e => { const b = e.target.closest('[data-pk]'); if (!b || busy) return; busy = true; const c = cs.find(x => +x.id === +b.dataset.pk), send = confirm => api('associates', 'link', { id: r.id, customer_id: +c.id, confirm });
    try { let j = await send(0); if (j.need_confirm) { if (!await ask(`${c.name} belongs to ${j.owner}.\n\nOnly one person is paid for a customer. Give it to ${r.name} as commission, instead of ${j.owner}'s incentive?`)) { busy = false; return; } j = await send(1); }
      m.remove(); toast(`${c.name} added. Set the commission next.`); done(); } catch (x) { busy = false; } };
}
function asLogin(r, done) {
  const m = modal(`<h2 class="u-mt0">Create CRM login</h2><p class="mut u-mtn6">${esc(r.name)} will see only their own leads and customers.</p>
    <div class="two"><div><label for="alu">Username</label><input id="alu" autocomplete="off" autocapitalize="none" maxlength="40" value="${esc(String(r.name || '').toLowerCase().replace(/[^a-z0-9]+/g, '').slice(0, 20))}"></div>
    <div><label for="alp">Password</label><input id="alp" type="text" autocomplete="new-password" maxlength="100" placeholder="8 or more letters and numbers"></div></div><p class="mut u-fs12">Give them the username and password yourself. The password cannot be seen again later.</p>
    <div class="bar u-mt14"><button class="btn" id="als">Create login</button><button class="btn sec" id="alx">Cancel</button></div>`);
  $('#alx', m).onclick = () => m.remove();
  $('#als', m).onclick = async e => { const b = e.currentTarget; b.disabled = true; try { await api('associates', 'login', { id: r.id, username: $('#alu', m).value.trim(), password: $('#alp', m).value }); m.remove(); toast('CRM login created for ' + r.name); done(); } catch (x) { b.disabled = false; } };
}
function asPapers(d, done) {
  const m = modal(`<h2 class="u-mt0">Onboarding papers</h2><p class="mut u-mtn6">One paper on each line. The list is the same for every associate.</p><textarea id="apt" rows="8" maxlength="1500" ${SPELL}>${esc(d.papers.join('\n'))}</textarea><div class="bar u-mt12"><button class="btn" id="aps">Save list</button><button class="btn sec" id="apc">Cancel</button></div>`);
  $('#apc', m).onclick = () => m.remove();
  $('#aps', m).onclick = async e => { const b = e.currentTarget; b.disabled = true; try { d.papers = (await api('associates', 'papers_save', { items: $('#apt', m).value.split('\n') })).papers; m.remove(); toast('List saved'); done(); } catch (x) { b.disabled = false; } };
}
async function pgAssociates(id) { /* #/associates/<id>: straight to that person (a follow-up alert) */
  const d = await api('associates', 'list'), all = d.rows, wait = d.waiting || [], td = today(), n = s => ASSOC.filter(all, s, '', '', td).length, w = canW('associates');
  const dists = [...new Set(all.map(r => r.district).filter(Boolean))].sort(); if (!dists.includes(ASQ.dist)) ASQ.dist = '';
  const tile = (s, l, dot) => `<button type="button" class="sdy-t${ASQ.st === s ? ' on' : ''}" data-ast="${esc(s)}" aria-pressed="${ASQ.st === s}"><b></b><span>${dot === undefined ? '' : `<i class="sdy-dot ${dot}"></i>`}${esc(l)}</span></button>`;
  $('#main').innerHTML = `<div class="bar pghd"><div><div class="mut pghd-s">People who bring us customers</div></div><span class="sp"></span>${w ? '<button class="btn" id="asnew"><i class="i i-plus"></i> Add associate</button>' : ''}</div>
    <div class="sdy-tiles as-tiles">${tile('', 'All')}${d.statuses.map(s => tile(s, s, ASSOC.CLS[s])).join('')}${tile('due', 'Follow up now', 'r')}</div>
    ${wait.length ? `<div class="card as-wait"><h3>New website sign-ups <span class="pill b">${wait.length}</span></h3>${wait.slice(0, 5).map((l, i) => `<div class="as-w"><div><b>${esc(l.name)}</b><small class="mut">${esc([l.phone, ASSOC.answer(l.notes, 'Profession'), ASSOC.answer(l.notes, 'District'), dshort(l.created)].filter(Boolean).join(' · '))}</small></div><button class="btn sec sm" data-wv="${i}">View</button>${w && +l.can_edit ? `<button class="btn sm" data-wc="${i}">Convert</button>` : ''}</div>`).join('')}${wait.length > 5 ? `<a href="#/leads">and ${wait.length - 5} more in Leads</a>` : ''}</div>` : ''}
    <div class="bar nf-bar"><input id="asq" class="as-q" type="search" placeholder="Search name, phone, profession, remark…" value="${esc(ASQ.q)}">${dists.length > 1 ? `<select id="asd" title="District"><option value="">All districts</option>${dists.map(x => `<option ${ASQ.dist === x ? 'selected' : ''}>${esc(x)}</option>`).join('')}</select>` : ''}</div>
    <div class="card tw u-p0"><table id="ast" data-min="980"></table></div>`;
  const reload = () => { if (location.hash.startsWith('#/associates')) return pgAssociates(); }, dash = v => v ? esc(v) : '<span class="mut">—</span>';
  const draw = () => {
    $$('[data-ast]').forEach(b => { const on = b.dataset.ast === ASQ.st; b.classList.toggle('on', on); b.setAttribute('aria-pressed', on); $('b', b).textContent = n(b.dataset.ast); });
    const rows = ASSOC.filter(all, ASQ.st, ASQ.q, ASQ.dist, td);
    $('#ast').innerHTML = `<thead><tr><th>Associate</th><th>Place</th><th>Status</th><th>Follow-up</th><th>Last remark</th><th>Customers</th><th>Handled by</th><th class="right" aria-label="Actions"></th></tr></thead><tbody>${rows.map(r => `<tr data-i="${all.indexOf(r)}">
      <td><b class="as-nm" role="button" tabindex="0">${esc(r.name)}</b>${r.lead_id && isWebSrc(r.source) ? ' <i class="i i-globe webi" role="img" aria-label="From the website" title="From the website"></i>' : ''}<br><small class="mut">${esc(r.profession || (r.phone ? '' : 'Details not filled in yet'))}</small></td>
      <td>${dash(r.district)}${r.place ? `<br><small class="mut">${esc(r.place)}</small>` : ''}</td><td>${asPill(r)}${r.status === 'Onboarding pending' && d.papers.length ? `<br><small class="mut">${ASSOC.papers(r, d.papers).n} of ${d.papers.length} papers</small>` : ''}</td><td>${asFollow(r)}</td><td><span class="as-rm" title="${esc(r.remark || '')}">${dash(r.remark)}</span></td>
      <td>${+r.user_id ? `${+r.n_cust || 0}` : '<span class="mut">—</span>'}</td><td>${dash(r.owner_name)}</td>
      <td class="nf-act">${r.phone ? `<a class="ib" href="tel:${esc(r.phone)}" title="Call ${esc(r.phone)}" aria-label="Call ${esc(r.name)}"><i class="i i-phone"></i></a><button class="ib" data-wa title="WhatsApp" aria-label="WhatsApp ${esc(r.name)}"><i class="i i-whatsapp"></i></button>` : ''}<button class="ib" data-more title="More" aria-label="More actions"><i class="i i-dots"></i></button></td></tr>`).join('')
      || `<tr><td colspan="8" class="mut">${all.length ? 'Nobody here' : 'No associates yet. Website sign-ups show at the top of this page; others can be added by hand.'}</td></tr>`}</tbody>`;
    $$('#ast tr[data-i]').forEach(tr => { const r = all[+tr.dataset.i], nm = $('.as-nm', tr), b = $('[data-more]', tr), st = $('[data-st]', tr);
      nm.onclick = () => act('vw', r); nm.onkeydown = e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); nm.click(); } };
      if ($('[data-wa]', tr)) $('[data-wa]', tr).onclick = () => act('wa', r);
      if (st) st.onclick = () => +r.id ? popMenu(st, d.statuses.map(s => [s, s === r.status ? 'check' : 'none', s]), async s => { if (s === r.status || !await asReady(r, d, s)) return; try { await asSet(r, { status: s }, `${r.name}: ${s}`); draw(); } catch (e) { } }) : act('ed', r);
      b.onclick = () => popMenu(b, [+r.id ? ['vw', 'eye', 'Open'] : null, w ? ['ed', 'pencil', 'Edit details'] : null, r.lead_id && (isAdm() || r.lead_owner == ME.id) ? ['en', 'file', 'Open the enquiry'] : null, w && r.lead_id ? ['back', 'undo', 'Move back to Leads'] : null, w && +r.id ? ['del', 'trash', 'Delete'] : null], a => act(a, r)); });
    fitSoon();
  };
  const act = async (a, r) => {
    if (a === 'vw' && +r.id) return assocView(r, d, reload);
    if (a === 'ed' || a === 'vw') { if (await assocBox(r, d)) reload(); return; }
    if (a === 'wa') return waOpen({ name: r.name, phone: r.phone, lead_id: r.lead_id || undefined });
    if (a === 'en') return leadModal(r.lead_id);
    if (a === 'back' && !await ask(`Move ${r.name} back to Leads?`)) return;
    if (a === 'del' && !await ask(`Delete ${r.name} from Business Associates?\n\nIt goes to the Recycle bin.${r.lead_id ? ' The enquiry goes to Lost leads.' : ''}`)) return;
    try { await api('associates', a === 'back' ? 'back' : 'delete', { id: r.id }); toast(a === 'back' ? `${r.name} is back in Leads` : 'Deleted'); reload(); } catch (e) { }
  };
  draw();
  if (id) { history.replaceState(null, '', '#/associates'); const r = all.find(x => +x.id === +id); if (r) assocView(r, d, reload); else toast('This associate is not on the page any more'); }
  if (w) $('#asnew').onclick = async () => { if (await assocBox(null, d)) reload(); };
  $$('[data-wv]').forEach(b => b.onclick = () => leadModal(wait[+b.dataset.wv].id));
  $$('[data-wc]').forEach(b => b.onclick = async () => { if (await assocBox({ lead: wait[+b.dataset.wc] }, d)) reload(); });
  $$('[data-ast]').forEach(b => b.onclick = () => { ASQ.st = b.dataset.ast; draw(); });
  $('#asq').oninput = debounce(() => { ASQ.q = $('#asq') ? $('#asq').value : ''; if ($('#ast')) draw(); }, 120);
  if ($('#asd')) $('#asd').onchange = e => { ASQ.dist = e.target.value; draw(); };
}
