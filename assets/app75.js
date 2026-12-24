// NOT-Fe page (#/notfe, api/notfe.php; owner 2026-12-24): enquiries whose KSEB transformer has no capacity. A lead is moved here from
// Leads (⋯ › Move to NOT-Fe, or the lead's Details tab), waits here, is checked again from time to time and goes back to Leads when
// there is room. A row is the lead itself. State: wait = no capacity, ok = capacity found but the customer is not told yet, told.
const NF = { tab: 'wait', q: '', sec: '' }, NF_DUE = 30; /* not checked for this many days: shown in orange */
const nfState = l => l.tf_status === 'yes' ? (l.nf_told ? 'told' : 'ok') : 'wait';
const nfDays = l => l.tf_on ? Math.max(0, Math.round((new Date(today()) - new Date(l.tf_on.slice(0, 10))) / 864e5)) : null;
const nfAgo = n => n === null ? 'Not checked' : n === 0 ? 'Today' : n === 1 ? 'Yesterday' : n + ' days ago';
const nfPlace = l => l.location || l.address || l.city || '';
const NF_F = [{ k: 'name', l: 'Customer name' }, { k: 'phone', l: 'Phone number', t: 'tel' }, { k: 'consumer_no', l: 'Consumer number', ph: '13 digits, from the KSEB bill', im: 'numeric' }, { k: 'kseb_section', l: 'Section name', ph: 'Filled from the consumer number' },
  { k: 'transformer', l: 'Transformer name' }, { k: 'pincode', l: 'PIN code', im: 'numeric' }, { k: 'location', l: 'Location', full: 1 }];
/* The details form: l = a lead (moved here, or already here) or nothing for a new enquiry. Gives the saved details, or null when closed. */
async function notfeBox(l) {
  l = l || {}; if (l.id && !l.nofeas && !('kseb_section' in l)) l = { ...(await api('leads', 'get', undefined, '&id=' + l.id)), ...l };
  const isNew = !l.id, here = !!l.nofeas;
  return new Promise(res => {
    const m = modal(`<h2 class="u-mt0">${isNew ? 'Add to NOT-Fe' : here ? 'Edit details' : 'Move to NOT-Fe'}</h2>${here ? '' : `<p class="mut u-mtn6">${isNew ? 'A customer with no transformer capacity.' : 'The transformer has no capacity. The lead leaves the Leads list and waits on the NOT-Fe page.'}</p>`}
      <div class="two">${NF_F.map(f => fld(f, { ...l, location: nfPlace(l) })).join('')}${isNew && !BA() ? fld({ k: 'lead_type', l: 'Lead type', opts: LT_OPTS }) : ''}</div>
      <div class="bar u-mt14"><button class="btn" id="nfsv">${isNew ? 'Add' : here ? 'Save' : 'Move to NOT-Fe'}</button><button class="btn sec" id="nfx">Cancel</button></div>`);
    let done = false; const end = v => { if (!done) { done = true; res(v); } };
    new MutationObserver((_, o) => { if (!m.isConnected) { o.disconnect(); end(null); } }).observe(document.body, { childList: true }); /* closed with ✕ or a click outside */
    $('#nfx', m).onclick = () => m.remove();
    if (isNew) phoneSameWatch(m, { mod: 'leads', lead: 0 });
    /* the section office is in the consumer number (KSEB list of offices) */
    const cn = $('[data-k="consumer_no"]', m), sec = $('[data-k="kseb_section"]', m); let auto = '';
    cn.addEventListener('input', debounce(async () => { const d = cn.value.replace(/\D/g, ''); if (d.length !== 13 || (sec.value.trim() && sec.value !== auto) || !canR('customers')) return;
      try { const r = await api('kseb', 'office', undefined, '&consumer_no=' + d); if (r.office && cn.value.replace(/\D/g, '') === d) sec.value = auto = r.office.section; } catch (e) { } }, 300));
    $('#nfsv', m).onclick = async e => { const o = collect(m), b = e.currentTarget;
      if (!o.name.trim()) return sayBad('Name required'); if (!o.phone.trim()) return sayBad('Phone number required');
      if (o.lead_type === '') return sayBad('Choose the lead type: Own lead, Office or Meta');
      b.disabled = true;
      try { const r = await api('notfe', 'save', { ...o, id: l.id || 0 }); end({ ...r, tf_status: 'no', tf_kw: '0' }); m.remove(); toast(here ? 'Details saved' : `${r.name} is on the NOT-Fe page`); } catch (x) { b.disabled = false; } };
  });
}
/* The result of a new transformer check */
function nfCheckBox(l, done) {
  const m = modal(`<h2 class="u-mt0">Transformer check</h2><p class="mut u-mtn6">${esc(l.name)}${l.transformer ? ' · ' + esc(l.transformer) : ''}${l.kseb_section ? ' · ' + esc(l.kseb_section) : ''}</p>
    ${l.consumer_no ? `<button type="button" class="nf-cn" id="nfcp" title="Click to copy"><span>Consumer number</span><b>${esc(l.consumer_no)}</b><em><i class="i i-copy"></i> Copy</em></button>`
      : '<div class="nf-cn"><span>No consumer number saved</span><button type="button" class="btn sec sm" id="nfcn"><i class="i i-plus"></i> Add</button></div>'}
    <div class="nf-ck"><button type="button" class="nf-op" data-ok="0"><i class="i i-x"></i><b>Still no capacity</b><span>Keeps waiting; the check date is today</span></button>
    <div class="nf-op nf-yes"><i class="i i-check"></i><b>Capacity available</b><label for="nfkw">kW available (if known)</label><input id="nfkw" inputmode="decimal"><button type="button" class="btn" data-ok="1">Save as available</button></div></div>`);
  /* the feasibility check needs the consumer number: one click copies it (owner 2026-12-24); none saved: add it, then this window opens again */
  if ($('#nfcp', m)) $('#nfcp', m).onclick = () => copyText(l.consumer_no, 'consumer number');
  if ($('#nfcn', m)) $('#nfcn', m).onclick = async () => { m.remove(); const r = await notfeBox({ ...l, nofeas: 1 }); if (r) done(); nfCheckBox({ ...l, ...(r || {}) }, done); };
  $$('[data-ok]', m).forEach(b => b.onclick = async () => { const ok = +b.dataset.ok; b.disabled = true;
    try { await api('notfe', 'check', { id: l.id, ok, kw: ok ? $('#nfkw', m).value : '' }); m.remove(); if (ok) NF.tab = 'ok'; toast(ok ? 'Capacity available. Now tell the customer.' : 'Check saved: still no capacity'); done(); } catch (e) { b.disabled = false; } });
}
/* Tell the customer: call or WhatsApp with a ready message, then mark as informed */
function nfTellBox(l, done) {
  const text = `Dear {name},\n\nGood news! Transformer capacity is now available in your area${l.transformer ? ' (' + l.transformer + ')' : ''}, so your solar plant can go ahead.\n\nPlease contact us soon so that we can start the next steps.\n\n{company}`;
  const m = modal(`<h2 class="u-mt0">Inform the customer</h2><p class="mut u-mtn6">${esc(l.name)} · ${esc(l.phone)}${+l.tf_kw > 0 ? ' · ' + esc(l.tf_kw) + ' kW available' : ''}</p>
    <div class="bar"><a class="btn call" href="tel:${esc(l.phone)}"><i class="i i-phone"></i> Call</a>${BA() ? '' : '<button class="btn ok" id="nfwa"><i class="i i-whatsapp"></i> WhatsApp</button>'}</div>
    <p class="mut">After you have told the customer:</p><div class="bar"><button class="btn" id="nftd"><i class="i i-check"></i> Mark as informed</button><button class="btn sec" id="nfx">Close</button></div>`);
  $('#nfx', m).onclick = () => m.remove();
  if ($('#nfwa', m)) $('#nfwa', m).onclick = () => waOpen({ name: l.name, phone: l.phone, lead_id: l.id, text, textName: 'Transformer capacity available' });
  $('#nftd', m).onclick = async e => { e.currentTarget.disabled = true; try { await api('notfe', 'told', { id: l.id }); m.remove(); NF.tab = 'told'; toast('Marked as informed'); done(); } catch (x) { $('#nftd', m).disabled = false; } };
}
async function pgNotfe() {
  const all = (await api('notfe', 'list')).rows, w = canW('leads'), n = k => all.filter(l => k === 'all' || nfState(l) === k).length;
  const secs = [...new Set(all.map(l => l.kseb_section).filter(Boolean))].sort(); if (!secs.includes(NF.sec)) NF.sec = '';
  $('#main').innerHTML = `<div class="bar pghd"><div><div class="mut pghd-s">Customers with no transformer capacity. Check again from time to time and inform them when there is capacity.</div></div><span class="sp"></span>${w ? '<button class="btn" id="nfnew"><i class="i i-plus"></i> Add customer</button>' : ''}</div>
    <div class="bar nf-bar"><div class="tabs u-m0">${[['wait', 'No capacity'], ['ok', 'Available: inform'], ['told', 'Informed'], ['all', 'All']].map(([k, t]) => `<button data-nft="${k}" class="${NF.tab === k ? 'on' : ''}">${t} (${n(k)})</button>`).join('')}</div>
     <input id="nfq" placeholder="Search name, phone, consumer no., transformer…" value="${esc(NF.q)}">${secs.length ? `<select id="nfs" title="KSEB section"><option value="">All sections</option>${secs.map(s => `<option ${NF.sec === s ? 'selected' : ''}>${esc(s)}</option>`).join('')}</select>` : ''}</div>
    <div class="card tw u-p0"><table id="nft" data-min="980"></table></div>`;
  const reload = () => pgNotfe();
  const draw = () => {
    const t = NF.q.trim().toLowerCase();
    const rows = all.filter(l => (NF.tab === 'all' || nfState(l) === NF.tab) && (!NF.sec || l.kseb_section === NF.sec) && (!t || [l.name, l.phone, l.consumer_no, nfPlace(l), l.pincode, l.kseb_section, l.transformer].join(' ').toLowerCase().includes(t)));
    const dash = v => v ? esc(v) : '<span class="mut">—</span>';
    $('#nft').innerHTML = `<thead><tr><th>Customer</th><th>Consumer no.</th><th>Location</th><th>Section</th><th>Transformer</th><th>Last check</th><th>Status</th><th class="right" aria-label="Actions"></th></tr></thead><tbody>${rows.map(l => { const st = nfState(l), d = nfDays(l), ed = w && l.can_edit;
      return `<tr data-id="${l.id}"><td><b class="nf-nm" role="button" tabindex="0">${esc(l.name)}</b><br>${ed && /\d{6}/.test(l.phone || '') ? `<a href="tel:${esc(l.phone)}">${esc(l.phone)}</a>` : `<span class="mut">${esc(l.phone)}</span>`}</td><td>${dash(l.consumer_no)}</td><td>${dash(nfPlace(l))}${l.pincode ? `<br><small class="mut">${esc(l.pincode)}</small>` : ''}</td><td>${dash(l.kseb_section)}</td><td>${dash(l.transformer)}</td>
        <td><span class="${st === 'wait' && (d === null || d >= NF_DUE) ? 'nf-due' : ''}" title="${esc(l.tf_on ? dmy(l.tf_on) + (l.tf_by ? ' by ' + l.tf_by : '') : '')}">${nfAgo(d)}</span></td>
        <td>${st === 'wait' ? '<span class="pill r">No capacity</span>' : `<span class="pill g">${+l.tf_kw > 0 ? esc(l.tf_kw) + ' kW available' : 'Available'}</span>${st === 'told' ? `<br><small class="mut">Informed ${esc(dmy(l.nf_told))}</small>` : ''}`}</td>
        <td class="nf-act">${ed ? `${st === 'wait' ? '<button class="btn sec sm" data-nfa="ck">Check result</button>' : st === 'ok' ? '<button class="btn sm" data-nfa="tell">Inform</button>' : '<button class="btn sm" data-nfa="back">Back to Leads</button>'}<button class="ib" data-nfa="more" title="More" aria-label="More actions"><i class="i i-dots"></i></button>` : '<small class="mut">Not claimed</small>'}</td></tr>`; }).join('')
      || `<tr><td colspan="8" class="mut">${all.length ? 'Nothing here' : 'No customers yet. In Leads, open the ⋯ menu of a lead and choose “Move to NOT-Fe”.'}</td></tr>`}</tbody>`;
    $$('#nft tr[data-id]').forEach(tr => { const l = all.find(x => x.id == tr.dataset.id), nm = $('.nf-nm', tr);
      nm.onclick = () => leadModal(l.id); nm.onkeydown = e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); nm.click(); } };
      $$('[data-nfa]', tr).forEach(b => b.onclick = () => act(b.dataset.nfa, l, b)); });
    if (typeof fitSoon === 'function') fitSoon();
  };
  const act = async (a, l, b) => {
    if (a === 'more') { const st = nfState(l); return popMenu(b, [['ed', 'pencil', 'Edit details'], ['vw', 'eye', 'Open lead'], st !== 'wait' ? ['ck', 'refresh', 'New check result'] : null, st === 'told' ? ['tell', 'phone', 'Inform again'] : null, st !== 'told' ? ['back', 'undo', 'Back to Leads'] : null], x => act(x, l, b)); }
    if (a === 'vw') return leadModal(l.id);
    if (a === 'ck') return nfCheckBox(l, reload);
    if (a === 'tell') return nfTellBox(l, reload);
    if (a === 'ed') { if (await notfeBox({ ...l, nofeas: 1 })) reload(); return; }
    if (a === 'back') { if (nfState(l) === 'wait' && !await ask(`Move ${l.name} back to Leads?\n\nThe transformer still has no capacity.`)) return;
      try { await api('notfe', 'back', { id: l.id }); toast(`${l.name} is back in Active leads`); reload(); } catch (e) { } }
  };
  draw();
  if ($('#nfnew')) $('#nfnew').onclick = async () => { if (await notfeBox()) { NF.tab = 'wait'; reload(); } };
  $$('[data-nft]').forEach(b => b.onclick = () => { NF.tab = b.dataset.nft; $$('[data-nft]').forEach(x => x.classList.toggle('on', x === b)); draw(); });
  $('#nfq').oninput = debounce(e => { NF.q = $('#nfq') ? $('#nfq').value : ''; if ($('#nft')) draw(); }, 120);
  if ($('#nfs')) $('#nfs').onchange = e => { NF.sec = e.target.value; draw(); };
}
