// Solarize CRM - Finance › Loan follow-up (#/loans): the customers added to it, with three ticks: Approved, First payment, Final payment
// (api/loan_follow.php). Works like the Feasibility fee and Registration fee lists (app15.js).
const LNF = { f: 'all', q: '', T: [['all', 'All'], ['ok', 'Loan approval'], ['p1', 'First payment'], ['p2', 'Final payment'], ['done', 'Completed']] };
const lnfDays = n => n <= 0 ? 'today' : n === 1 ? '1 day' : n + ' days';
async function pgLoans() {
  const main = $('#main'), w = canW('loans'), wp = canW('payments'); let d = await api('loans', 'list');
  $$('aside [data-sub]').forEach(a => a.classList.toggle('on', a.dataset.sub === 'loans')); const g = $('#feesg'); if (g) g.classList.add('open');
  main.innerHTML = `<div class="fhead pghd"><div><div class="mut pghd-s">Bank loans of the customers you add here</div></div><span class="sp"></span>${w ? '<button class="btn" id="lnadd"><i class="i i-plus"></i> Add customers</button>' : ''}</div>
    <div class="fstats" id="lnst"></div><div class="bar fbar"><input id="fq" type="search" placeholder="Search customer, bank, manager…" value="${esc(LNF.q)}" aria-label="Search loans"><div class="tabs u-m0 lnf-t">${LNF.T.map(([k, l]) => `<button type="button" data-ln="${k}" class="${LNF.f === k ? 'on' : ''}">${l}</button>`).join('')}</div></div>
    <div class="card tw u-p0"><table id="lntb" class="ftb" data-min="980"></table></div>
    <p class="mut lnf-n">${d.days ? `Staff are reminded to call the bank every ${d.days} days until it has paid. ` : ''}A loan letter (Jan Samarth PDF) added in a customer’s Documents puts them on this list by itself.</p>`;
  const bank = r => { const tel = String(r.mgr_phone || '').replace(/[^\d+]/g, '');
    return `<b>${esc(r.bank || '—')}</b>${r.branch ? `<div class="fsm mut">${esc(r.branch)}</div>` : ''}${tel ? `<div><a class="lnf-tel" href="tel:${esc(tel)}" title="${esc(r.mgr || 'Bank manager')}"><i class="i i-phone"></i>${esc(r.mgr_phone)}</a></div>` : ''}${r.papers[0] ? `<div><a class="lnf-tel" href="${fileUrl(r.papers[0])}" target="_blank" rel="noopener" title="${esc(r.papers[0].name)}: from the customer’s Documents"><i class="i i-file"></i>Loan letter</a></div>` : ''}`; };
  /* one tick: on = done (its date under it); off = a click records it, when it is its turn and this person may */
  const tick = (r, a, on, date, can, title) => `<button type="button" class="fchk ${on ? 'on g' : ''}" data-la="${a}" ${can ? '' : 'disabled'} title="${esc(title)}" aria-label="${esc(title)}" aria-pressed="${on ? 'true' : 'false'}"><i class="i i-check"></i></button><small class="fcl">${on ? fdate(date) || 'Yes' : ''}</small>`;
  const call = r => r.k === 'done' ? '<span class="mut">—</span>' : `${r.fu ? `${dshort(r.fu.on)}${r.fu.by ? ` <small class="mut">· ${esc(r.fu.by)}</small>` : ''}${r.fu.note ? `<br><small class="mut lnf-note">${esc(r.fu.note)}</small>` : ''}<br>` : ''}${r.call ? `<small class="lnf-w">${r.next ? 'Call due ' + dshort(r.next) : 'Call the bank'}</small><br>` : r.next ? `<small class="mut">Call again ${dshort(r.next)}</small><br>` : ''}${w ? '<button type="button" class="btn sec sm" data-la="fu"><i class="i i-phone"></i> Called the bank</button>' : ''}`;
  const pass = (r, f) => f === 'all' || r.k === f;
  const draw = () => {
    const n = k => d.rows.filter(r => pass(r, k)).length, t = LNF.q.trim().toLowerCase(), L = d.rows.filter(r => pass(r, LNF.f) && (!t || [r.name, r.phone, r.district, r.bank, r.branch, r.mgr].join(' ').toLowerCase().includes(t)));
    $('#lnst', main).innerHTML = [['Total', n('all'), ''], ['Waiting for approval', n('ok'), 'o'], ['First payment due', n('p1'), 'b'], ['Final payment due', n('p2'), 'b'], ['Completed', n('done'), 'g']].map(([l, v, k]) => `<div class="card fst ${k}"><b>${v}</b><span>${l}</span></div>`).join('');
    $('#lntb', main).innerHTML = `<colgroup><col style="width:44px"><col style="width:19%"><col><col style="width:110px"><col style="width:112px"><col style="width:112px"><col style="width:112px"><col style="width:200px"><col style="width:78px"></colgroup>
      <thead><tr><th>#</th><th>Customer</th><th>Bank</th><th>Loan amount</th><th>Approved</th><th>First payment</th><th>Final payment</th><th>Last call</th><th class="right">Remove</th></tr></thead><tbody>${L.map((r, i) => {
        const paid = r.k === 'done' && !r.p2_on, wait = r.k === 'done' ? '' : `<div class="fsm mut">${r.days > 0 ? 'waiting ' + lnfDays(r.days) : 'since today'}</div>`;
        return `<tr data-id="${r.id}"><td class="mut">${i + 1}</td><td><a href="#/customers/${r.customer_id}"><b>${esc(r.name)}</b></a><div class="fsm">${esc([r.phone, r.district].filter(Boolean).join(' · '))}</div>${wait}</td><td>${bank(r)}</td>
          <td>${w ? `<button type="button" class="famt" data-la="amt" title="Change the loan amount">${r.amount ? inr(r.amount) : 'Add'}</button>` : r.amount ? inr(r.amount) : '—'}</td>
          <td>${tick(r, 'ok', !!r.ok_on, r.ok_on, w, r.ok_on ? 'Approved ' + fdate(r.ok_on) : 'Mark the loan as approved')}</td>
          <td>${tick(r, 'p1', !!r.p1_on, r.p1_on, wp && r.k === 'p1', r.p1_on ? 'The bank’s first payment came' : 'Record the bank’s first payment')}</td>
          <td>${tick(r, 'p2', r.k === 'done', r.p2_on, wp && r.k === 'p2', r.k === 'done' ? (paid ? 'Paid in full' : 'The bank’s final payment came') : 'Record the bank’s final payment')}${r.k === 'p2' && !r.inst ? '<small class="fcl">After installation</small>' : r.k === 'p2' && !r.tax ? '<small class="fcl lnf-w">Tax bill not made</small>' : ''}</td>
          <td>${call(r)}</td><td class="right">${w ? '<button type="button" class="ib" data-la="rm" title="Remove from this list" aria-label="Remove from this list"><i class="i i-x"></i></button>' : ''}</td></tr>`; }).join('')
        || `<tr><td colspan="9" class="mut" style="text-align:center;padding:28px">${d.rows.length ? 'Nothing matches.' : `No customers on this list yet.${w ? ' Use <b>Add customers</b>.' : ''}`}</td></tr>`}</tbody>`;
    $$('#lntb [data-la]', main).forEach(b => b.onclick = async () => { const r = d.rows.find(x => x.id === +b.closest('tr').dataset.id), a = b.dataset.la; if (!r) return;
      if (a === 'fu') return lnfCall(r, d, reload);
      if (a === 'ok') { if (!r.ok_on) return lnfApproved(r, d, reload); if (!await ask(`Mark ${r.name}'s loan as NOT approved?`)) return; await api('loans', 'approved', { id: r.id, clear: 1 }); return reload(); }
      if (a === 'p1' || a === 'p2') return acPayForm({ pid: r.id, customer: r.name, kw: r.kw, loan: 'Yes', due: r.due, cost: r.cost }, null, { done: reload, from: a === 'p1' ? 'bank1' : 'bank2' });
      if (a === 'amt') { const v = await askText(`Loan amount for ${r.name} (₹)`, r.amount || ''), n = +String(v || '').replace(/[₹, ]/g, ''); if (v === null || !(n > 0)) return; await api('profile', 'page_save', { customer_id: r.customer_id, page: 'bank', data: { loan_amount: String(n) } }); return reload(); }
      if (a === 'rm') { if (!await ask(`Remove ${r.name} from Loan follow-up?\n\nThe loan details and payments stay. You can add them again.`)) return; await api('loans', 'remove', { id: r.id }); toast('Removed from Loan follow-up'); reload(); } });
    if (typeof fitSoon === 'function') fitSoon();
  };
  const reload = async () => { try { d = await api('loans', 'list'); } catch (e) { return; } if ($('#lntb', main)) draw(); };
  $$('[data-ln]', main).forEach(b => b.onclick = () => { LNF.f = b.dataset.ln; $$('[data-ln]', main).forEach(x => x.classList.toggle('on', x === b)); draw(); });
  $('#fq', main).oninput = e => { LNF.q = e.target.value; draw(); };
  if ($('#lnadd', main)) $('#lnadd', main).onclick = () => lnfAdd(reload);
  draw();
}
/* pick customers who are not on the list (as on the fee lists) */
async function lnfAdd(done) {
  const cs = await api('loans', 'candidates'), sel = new Set();
  const m = modal(`<h2 class="u-mt0">Add customers to Loan follow-up</h2><input id="fcs" placeholder="Search customers…"><div class="fcl2" id="fcl"></div><div class="bar u-mt12"><button class="btn" id="fca">Add selected</button><button class="btn sec" id="fcx">Cancel</button><span class="sp"></span><span class="mut" id="fcn">0 selected</span></div>`);
  const dr = () => { const t = $('#fcs', m).value.toLowerCase(), L = cs.filter(c => !t || [c.name, c.phone, c.consumer_no, c.district, c.loan_bank].join(' ').toLowerCase().includes(t)).slice(0, 200);
    $('#fcl', m).innerHTML = L.map(c => `<label class="fci"><input type="checkbox" value="${c.id}" ${sel.has(+c.id) ? 'checked' : ''}><span><b>${esc(c.name)}</b><small class="mut">${esc([c.phone, c.district, c.loan_bank].filter(Boolean).join(' · '))}</small></span></label>`).join('') || `<p class="mut">${cs.length ? 'Nothing matches.' : 'Every customer is already on this list.'}</p>`;
    $$('input[type=checkbox]', $('#fcl', m)).forEach(x => x.onchange = () => { x.checked ? sel.add(+x.value) : sel.delete(+x.value); $('#fcn', m).textContent = sel.size + ' selected'; }); };
  $('#fcs', m).oninput = dr; dr(); $('#fcx', m).onclick = () => m.remove();
  $('#fca', m).onclick = async e => { if (!sel.size) return toast('Select at least one customer', true); const b = e.currentTarget; b.disabled = true; let r; try { r = await api('loans', 'add', { customer_ids: [...sel] }); } catch (x) { b.disabled = false; return; } m.remove(); toast(`${r.added} customer${r.added === 1 ? '' : 's'} added`); done(); };
}
function lnfCall(r, d, done) {
  const m = modal(`<h2 class="u-mt0">Called the bank</h2><p class="mut u-mtn6">${esc(r.name)} · waiting for the ${esc(d.wait[r.k].toLowerCase())}</p>
    <label for="lnt">What did the bank say?</label><textarea id="lnt" rows="3" maxlength="300" placeholder="e.g. File is with the regional office"></textarea>
    <label for="lnd">Call again on</label><input type="date" id="lnd" min="${today()}"><p class="mut lnf-n">${d.days ? `Leave it empty to be reminded after ${d.days} days.` : 'Reminders are switched off in Settings › Rules.'}</p>
    <div class="bar u-mt14"><button class="btn" id="lns">Save</button><button class="btn sec" id="lnx">Cancel</button></div>`);
  $('#lnx', m).onclick = () => m.remove(); $('#lnt', m).focus();
  $('#lns', m).onclick = async e => { const b = e.currentTarget; b.disabled = true; try { await api('loans', 'follow', { id: r.id, note: $('#lnt', m).value, next: $('#lnd', m).value }); m.remove(); toast('Call saved on ' + r.name); done(); } catch (x) { b.disabled = false; } };
}
/* Approved: the date comes from the loan letter in the customer's Documents when there is one; what the letter says and the profile does not have
   yet (Jan Samarth ID, bank, branch, amount) is filled in with it. Saved details are never replaced here: Documents › Read & fill does that. */
const LNF_F = { jansamarth_id: 'Jan Samarth ID', loan_bank: 'Loan bank', loan_branch: 'Loan branch', loan_amount: 'Loan amount' };
async function lnfApproved(r, d, done) {
  const m = modal(`<h2 class="u-mt0">Loan approved</h2><p class="mut u-mtn6">${esc(r.name)} · it then waits for the bank’s first payment</p><div id="lnr">${r.papers.length ? '<p class="mut">Reading the loan letter in Documents…</p>' : d.docs ? '<p class="mut">There is no loan letter in the customer’s Documents. Add it there as “Loan Papers”, or type the date.</p>' : ''}</div>
    <label for="lno">Approved on</label><input type="date" id="lno" value="${r.papers.length ? '' : today()}" max="${today()}">
    <div class="bar u-mt14"><button class="btn" id="lns">Save</button><button class="btn sec" id="lnx">Cancel</button></div>`);
  let fill = {}; $('#lnx', m).onclick = () => m.remove();
  $('#lns', m).onclick = async e => { const b = e.currentTarget, on = $('#lno', m).value; if (!on) return sayBad('Enter the date the bank approved the loan'); b.disabled = true;
    try { if (Object.keys(fill).length) await api('profile', 'page_save', { customer_id: r.customer_id, page: 'bank', data: fill }); await api('loans', 'approved', { id: r.id, on }); m.remove(); toast(r.name + ': loan approved'); done(); } catch (x) { b.disabled = false; } };
  if (!r.papers.length) return;
  $('#lns', m).disabled = true; let x = null, c = null; try { x = await loanLetter(r.papers); if (x) c = await api('customers', 'get', undefined, '&id=' + r.customer_id); } catch (e) { }
  if (!m.isConnected) return; $('#lns', m).disabled = false; const box = $('#lnr', m), dt = $('#lno', m);
  if (!x || !c) { box.innerHTML = '<p class="mut">The loan paper in Documents could not be read (a scan or another paper). Type the date.</p>'; if (!dt.value) dt.value = today(); return; }
  const f = x.r.fields, val = (k, v) => k === 'loan_amount' ? inr(+v) : v;
  const L = Object.entries(LNF_F).filter(([k]) => f[k]).map(([k, l]) => { const now = String(c[k] || '').trim(), same = now && KREAD.same(k, f[k], now); if (!now) fill[k] = f[k];
    return `<div><span>${l}</span><b>${esc(val(k, f[k]))}</b><small class="mut">${!now ? 'will be filled in' : same ? 'saved already' : 'saved as ' + esc(val(k, k === 'loan_amount' ? now.replace(/[,₹ ]/g, '') : now)) + ', kept'}</small></div>`; });
  if (!dt.value && f.loan_sanctioned_on) dt.value = f.loan_sanctioned_on;
  const other = x.r.who && !KREAD.sameWho(x.r.who, r.name); if (other) fill = {};
  box.innerHTML = `${other ? `<div class="kr-warn"><b>Different name?</b> The letter is for ${esc(x.r.who)}. Nothing is filled in from it except the date. Check it before you save.</div>` : ''}<div class="lnf-l"><div><span>From</span><a href="${fileUrl(x.f)}" target="_blank" rel="noopener">${esc(x.f.name)}</a><small></small></div>${other ? '' : L.join('')}</div>${f.loan_sanctioned_on ? '' : '<p class="lnf-w lnf-n">The letter has no sanction date: it is not approved yet, or type the date.</p>'}`;
}
