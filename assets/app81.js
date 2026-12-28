// Solarize CRM - Loan follow-up (#/loans): the loan projects that wait for the bank now, and for what (api/loan_follow.php)
const LNF = { st: '', q: '', CLS: { ok: 'y', p1: 'b', p2: 'c' } };
const lnfDays = n => n <= 0 ? 'today' : n === 1 ? '1 day' : n + ' days';
async function pgLoans() {
  const main = $('#main'), w = canW('loans'); let d = await api('loans', 'list');
  const pass = (r, s) => !s || (s === 'call' ? !!r.call : r.k === s);
  const hit = () => { const t = LNF.q.trim().toLowerCase(); return d.rows.filter(r => !t || [r.name, r.phone, r.district, r.bank, r.branch, r.mgr].join(' ').toLowerCase().includes(t)); };
  const tile = (s, l, dot) => `<button type="button" class="sdy-t" data-ln="${s}"><b></b><span>${dot ? `<i class="sdy-dot ${dot}"></i>` : ''}${esc(l)}</span></button>`;
  main.innerHTML = `<div class="sdy-bar"><input id="lnq" type="search" placeholder="Search customer, bank, manager…" value="${esc(LNF.q)}" aria-label="Search loans"></div>
    <div class="sdy-tiles">${tile('', 'Waiting for the bank')}${tile('call', 'Call now', 'r')}${Object.entries(d.wait).map(([k, l]) => tile(k, l, LNF.CLS[k])).join('')}</div><div id="lnl"></div><p class="mut lnf-n" id="lnn"></p>`;
  const bank = r => { const tel = String(r.mgr_phone || '').replace(/[^\d+]/g, '');
    return `<b>${esc(r.bank || 'Bank not entered')}</b>${r.branch ? ' · ' + esc(r.branch) : ''}<br><small class="mut">${esc(r.mgr || (tel ? 'Manager' : 'No manager phone'))}</small>${tel ? ` <a class="lnf-tel" href="tel:${esc(tel)}"><i class="i i-phone"></i>${esc(r.mgr_phone)}</a>` : ''}${r.papers[0] ? `<br><a class="lnf-tel" href="${fileUrl(r.papers[0])}" target="_blank" rel="noopener" title="${esc(r.papers[0].name)}: from the customer’s Documents"><i class="i i-file"></i>Loan letter</a>` : d.docs && r.k === 'ok' ? '<br><small class="mut">No loan letter in Documents</small>' : ''}`; };
  const acts = r => `${w ? '<button type="button" class="btn sm" data-la="fu"><i class="i i-phone"></i> Called the bank</button>' : ''}${w && r.k === 'ok' ? '<button type="button" class="btn sec sm" data-la="ok"><i class="i i-check"></i> Approved</button>' : ''}${r.k !== 'ok' && canW('payments') ? '<button type="button" class="btn sec sm" data-la="pay" title="Record a payment received from the bank"><i class="i i-plus"></i> Payment</button>' : ''}`;
  const draw = () => {
    const H = hit(), L = H.filter(r => pass(r, LNF.st));
    $$('[data-ln]', main).forEach(b => { b.classList.toggle('on', b.dataset.ln === LNF.st); b.setAttribute('aria-pressed', b.dataset.ln === LNF.st); $('b', b).textContent = H.filter(r => pass(r, b.dataset.ln)).length; });
    const cols = [['Customer', r => `<b>${esc(r.name)}</b><br><small class="mut">${esc([r.phone, r.district].filter(Boolean).join(' · '))}</small>`], ['Bank', bank],
      ['Waiting for', r => `${pill(d.wait[r.k], LNF.CLS[r.k])}${r.tax === 0 ? '<br><small class="lnf-w">Tax bill not made yet</small>' : ''}`],
      ['Since', r => `<span class="sdy-nw">${dshort(r.since)}</span><br><small class="mut">${lnfDays(r.days)}</small>`],
      ...(d.money ? [['Bank still to pay', r => r.come == null ? '<span class="mut">Loan amount not entered</span>' : inr(r.come), 'num']] : []),
      ['Last call', r => `${r.fu ? `${dshort(r.fu.on)}${r.fu.by ? ` <small class="mut">· ${esc(r.fu.by)}</small>` : ''}${r.fu.note ? `<br><small class="mut lnf-note">${esc(r.fu.note)}</small>` : ''}` : '<span class="mut">Not called yet</span>'}${r.call ? `<br><small class="lnf-w">${r.next ? 'Call due ' + dshort(r.next) : 'Call now'}</small>` : r.next ? `<br><small class="mut">Call again ${dshort(r.next)}</small>` : ''}`],
      ['Actions', acts, 'lnf-a']];
    $('#lnl', main).innerHTML = d.rows.length ? table(cols, L, id => { location.hash = '#/projects/' + id; }) : '<div class="card sdy-empty"><b>No loan is waiting for the bank</b><p class="mut">A project with a loan comes here when it reaches “Loan registration”, and leaves when the bank has paid everything.</p></div>';
    $('#lnn', main).textContent = d.later ? `${d.later} more loan project${d.later === 1 ? ' is' : 's are'} not waiting for the bank now: not registered yet, or the installation is not finished.` : '';
    $$('#lnl [data-la]', main).forEach(b => b.onclick = () => { const r = d.rows.find(x => x.id === +b.closest('tr').dataset.id); if (!r) return;
      if (b.dataset.la === 'fu') lnfCall(r, d, reload); else if (b.dataset.la === 'ok') lnfApproved(r, d, reload);
      else acPayForm({ pid: r.id, customer: r.name, kw: r.kw, loan: 'Yes', due: r.due, cost: r.cost }, null, { done: reload, from: r.k === 'p1' ? 'bank1' : 'bank2' }); });
    if (typeof fitSoon === 'function') fitSoon();
  };
  const reload = async () => { try { d = await api('loans', 'list'); } catch (e) { return; } if ($('#lnl', main)) draw(); };
  $$('[data-ln]', main).forEach(b => b.onclick = () => { LNF.st = b.dataset.ln; draw(); });
  $('#lnq', main).oninput = e => { LNF.q = e.target.value; draw(); };
  draw();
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
