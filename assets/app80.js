// Business Associates page (#/associates, api/associates.php; owner 2026-12-28): people who bring us customers. A website sign-up comes in
// as a lead and is moved here with Leads › ⋯ › Convert to Business Associate; others are added by hand.
/* Pure rules (Node-tested in tests/assoc.test.js) */
const ASSOC = {
  CLS: { New: 'b', Contacted: 'y', Active: 'g', 'Not active': '' },
  DIST: ['Thiruvananthapuram', 'Kollam', 'Pathanamthitta', 'Alappuzha', 'Kottayam', 'Idukki', 'Ernakulam', 'Thrissur', 'Palakkad', 'Malappuram', 'Kozhikode', 'Wayanad', 'Kannur', 'Kasaragod'],
  /* the answers of a website form as the lead's notes hold them ("District: Kollam"), by label */
  answer(notes, ...labels) { for (const l of labels) { const m = new RegExp('^' + l + ':[ \\t]*(.+)$', 'im').exec(String(notes || '')); if (m) return m[1].trim(); } return ''; },
  /* the form's first values when a lead is converted */
  fromLead(l) { const n = l.notes; return { lead_id: l.id, name: l.name || '', phone: l.phone || '', email: l.email || '', district: this.answer(n, 'District'), place: l.city || l.location || '', profession: this.answer(n, 'Profession', 'Occupation', 'Current work'), status: 'New', owner_id: l.assigned_to || 0, enquiry: n || '' }; },
  filter(rows, st, q) { const t = String(q || '').trim().toLowerCase(); return rows.filter(r => (!st || r.status === st) && (!t || [r.name, r.phone, r.email, r.district, r.place, r.profession, r.note, r.owner_name].join(' ').toLowerCase().includes(t))); }
};
if (typeof module !== 'undefined') module.exports = { ASSOC };

const ASQ = { st: '', q: '' };
/* The form: x = a row of the page, a lead ({lead: l}) to convert, or nothing to add by hand. meta = {staff, logins} (admin). Gives true when saved. */
async function assocBox(x, meta) {
  let l = x && x.lead;
  if (l) { l = { ...l, ...(await api('leads', 'get', undefined, '&id=' + l.id)) }; if (ME.role === 'admin' && !meta) meta = await api('associates', 'list'); }
  const r = l ? ASSOC.fromLead(l) : x || { status: 'New' }, isNew = !r.id, m0 = meta || {}, op = (L, none) => [['', none], ...(L || []).map(u => [u.id, u.name + (+u.active === 0 ? ' (inactive)' : '')])];
  const dist = r.district && !ASSOC.DIST.includes(r.district) ? [r.district, ...ASSOC.DIST] : ASSOC.DIST;
  const F = [{ k: 'name', l: 'Full name' }, { k: 'phone', l: 'Mobile number', t: 'tel' }, { k: 'email', l: 'Email (optional)', t: 'email' }, { k: 'district', l: 'District', opts: [['', 'Choose…'], ...dist] }, { k: 'place', l: 'Town or PIN code' }, { k: 'profession', l: 'Profession' },
    { k: 'status', l: 'Status', opts: Object.keys(ASSOC.CLS) }, ...(m0.staff ? [{ k: 'owner_id', l: 'Handled by', opts: op(m0.staff, 'Me') }] : []), ...(m0.logins && m0.logins.length ? [{ k: 'user_id', l: 'Their CRM login (if they have one)', opts: op(m0.logins, 'No login') }] : []),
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
      b.disabled = true; try { await api('associates', 'save', { ...o, id: r.id || 0, lead_id: r.id ? 0 : r.lead_id || 0 }); end(true); m.remove(); toast(l ? `${o.name.trim()} is now on the Business Associates page` : 'Saved'); } catch (x2) { b.disabled = false; } };
  });
}
async function pgAssociates() {
  const d = await api('associates', 'list'), all = d.rows, w = canW('leads'), adm = ME.role === 'admin', n = s => all.filter(r => !s || r.status === s).length;
  $('#main').innerHTML = `<div class="bar pghd"><div><div class="mut pghd-s">People who bring us customers. Website sign-ups arrive in Leads: open the ⋯ menu there and choose “Convert to Business Associate”.</div></div><span class="sp"></span>${w ? '<button class="btn" id="asnew"><i class="i i-plus"></i> Add associate</button>' : ''}</div>
    <div class="bar nf-bar"><div class="tabs u-m0">${['', ...d.statuses].map(s => `<button data-ast="${esc(s)}" class="${ASQ.st === s ? 'on' : ''}">${s || 'All'} (${n(s)})</button>`).join('')}</div><input id="asq" class="as-q" placeholder="Search name, phone, district, profession…" value="${esc(ASQ.q)}"></div>
    <div class="card tw u-p0"><table id="ast" data-min="900"></table></div>`;
  const reload = () => { if (location.hash.startsWith('#/associates')) return pgAssociates(); }, dash = v => v ? esc(v) : '<span class="mut">—</span>';
  const draw = () => {
    const rows = ASSOC.filter(all, ASQ.st, ASQ.q);
    $('#ast').innerHTML = `<thead><tr><th>Associate</th><th>District and town</th><th>Profession</th><th>Status</th><th>Customers</th>${adm ? '<th>Handled by</th>' : ''}<th>Added</th><th class="right" aria-label="Actions"></th></tr></thead><tbody>${rows.map(r => `<tr data-i="${all.indexOf(r)}">
      <td><b class="as-nm" role="button" tabindex="0">${esc(r.name)}</b>${r.lead_id && isWebSrc(r.source) ? ' <i class="i i-globe webi" role="img" aria-label="From the website" title="From the website"></i>' : ''}<br>${r.phone ? `<a href="tel:${esc(r.phone)}">${esc(r.phone)}</a>` : '<small class="mut">No mobile number yet</small>'}${r.email ? `<br><small class="mut">${esc(r.email)}</small>` : ''}</td>
      <td>${dash(r.district)}${r.place ? `<br><small class="mut">${esc(r.place)}</small>` : ''}</td><td>${dash(r.profession)}</td><td>${pill(r.status, ASSOC.CLS[r.status])}</td>
      <td>${+r.user_id ? `${+r.n_cust || 0}<br><small class="mut">CRM login</small>` : '<span class="mut">—</span>'}</td>${adm ? `<td>${dash(r.owner_name)}</td>` : ''}<td>${r.created ? dmy(r.created) : '<span class="mut">—</span>'}</td>
      <td class="nf-act">${w ? '<button class="ib" data-more title="More" aria-label="More actions"><i class="i i-dots"></i></button>' : ''}</td></tr>`).join('')
      || `<tr><td colspan="${adm ? 8 : 7}" class="mut">${all.length ? 'Nothing here' : 'No associates yet.'}</td></tr>`}</tbody>`;
    $$('#ast tr[data-i]').forEach(tr => { const r = all[+tr.dataset.i], nm = $('.as-nm', tr), b = $('[data-more]', tr); if (!w) return;
      nm.onclick = () => act('ed', r); nm.onkeydown = e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); nm.click(); } };
      b.onclick = () => popMenu(b, [['ed', 'pencil', 'Edit details'], r.phone ? ['wa', 'whatsapp', 'WhatsApp'] : null, r.lead_id ? ['vw', 'eye', 'Open the enquiry'] : null, r.lead_id ? ['back', 'undo', 'Move back to Leads'] : null, +r.id ? ['del', 'trash', 'Delete'] : null], a => act(a, r)); });
    fitSoon();
  };
  const act = async (a, r) => {
    if (a === 'ed') { if (await assocBox(r, d)) reload(); return; }
    if (a === 'wa') return waOpen({ name: r.name, phone: r.phone, lead_id: r.lead_id || undefined });
    if (a === 'vw') return leadModal(r.lead_id);
    if (a === 'back' && !await ask(`Move ${r.name} back to Leads?`)) return;
    if (a === 'del' && !await ask(`Delete ${r.name} from Business Associates?\n\nIt goes to the Recycle bin.${r.lead_id ? ' The enquiry goes to Lost leads.' : ''}`)) return;
    try { await api('associates', a === 'back' ? 'back' : 'delete', { id: r.id }); toast(a === 'back' ? `${r.name} is back in Leads` : 'Deleted'); reload(); } catch (e) { }
  };
  draw();
  if ($('#asnew')) $('#asnew').onclick = async () => { if (await assocBox(null, d)) reload(); };
  $$('[data-ast]').forEach(b => b.onclick = () => { ASQ.st = b.dataset.ast; $$('[data-ast]').forEach(x => x.classList.toggle('on', x === b)); draw(); });
  $('#asq').oninput = debounce(() => { ASQ.q = $('#asq') ? $('#asq').value : ''; if ($('#ast')) draw(); }, 120);
}
