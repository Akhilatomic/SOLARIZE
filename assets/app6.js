// Project pipeline v2: 4 step tabs, stepper on the project page, AMC & service.
// The order is a guide, not a lock: a step can be left for later (p.pending = keys of steps passed without being done).
// On the project page a click on a step moves the project there, or marks a step that was left for later as done.
const STEPS = [[1, 'Step 1', 'Registration'], [2, 'Step 2', 'Execution'], [3, 'Step 3', 'Closure'], [4, 'Step 4', 'AMC & Service']];
let PIPE = null, PL = { step: 1, q: '', view: 'list' };
const stepOf = label => { const s = (PIPE || []).find(x => x[1] === label); return s ? s[2] : 0; };
const stepCls = label => CUL.phase(((PIPE || []).find(x => x[1] === label) || [])[0]); /* one colour per phase (app74.js) */
const pendOf = p => { let v = p && p.pending; if (typeof v === 'string') { try { v = JSON.parse(v || '[]'); } catch (e) { v = []; } } return Array.isArray(v) ? v : []; };
const pendNames = p => pendOf(p).map(k => ((PIPE || []).find(s => s[0] === k) || [])[1]).filter(Boolean);
const pendPill = p => { const n = pendNames(p); return n.length ? ` <span class="pill y plater" title="Left for later: ${esc(n.join(', '))}"><i class="i i-clock"></i> ${n.length} for later</span>` : ''; };
const daysSince = d => d ? Math.max(0, Math.floor((Date.now() - new Date(String(d).replace(' ', 'T') + 'Z')) / 864e5)) : 0;
const addMonths = (ds, n) => { const d = pdate(ds); d.setMonth(d.getMonth() + n); return ymd(d); };
function nextService(p) {
  if (!p.amc_start) return '';
  if (p.svc && p.svc.next_sched) return p.svc.next_sched;
  const base = p.svc && p.svc.last_done ? p.svc.last_done : p.amc_start;
  return p.svc && p.svc.last_done ? addMonths(base, +p.amc_interval || 6) : addMonths(base, +p.amc_interval || 6);
}

async function pgPipeline() {
  const B = await api('pipeline', 'board'); PIPE = B.stages;
  const w = canW('projects'), t = PL.q.toLowerCase();
  if (PL.ownFor !== ME.id) { PL.ownFor = ME.id; PL.own = ownView('projects'); } // Me / All remembered per person
  const match = p => (PL.own !== 'me' || OWN.mine.projects(p, ME)) && (!t || [p.customer, p.title, p.phone, p.district].join(' ').toLowerCase().includes(t));
  const ps = B.projects.filter(match);
  const done = ps.filter(p => p.stage === 'Project completed');
  const counts = { 1: ps.filter(p => stepOf(p.stage) === 1).length, 2: ps.filter(p => stepOf(p.stage) === 2).length, 3: ps.filter(p => stepOf(p.stage) === 3 && p.stage !== 'Project completed').length, 4: done.length };
  $('#main').innerHTML = `<div class="bar pghd"><div><div class="mut pghd-s">${B.projects.length} projects · ${B.projects.filter(p => p.stage !== 'Project completed').length} in progress</div></div><span class="sp"></span>
    ${ownSwitch('projects', PL.own)}<input id="plq" placeholder="Search customer, phone…" value="${esc(PL.q)}" style="max-width:260px">${PL.step < 4 ? `<div class="tabs u-m0"><button data-pv="list" class="${PL.view === 'list' ? 'on' : ''}">List</button><button data-pv="board" class="${PL.view === 'board' ? 'on' : ''}">Board</button></div>` : ''}
    ${w ? '<button class="btn" id="pnew"><i class="i i-plus"></i> Start project</button>' : ''}</div>
   <div class="stepper-tabs">${STEPS.map(([n, a, b]) => `<button data-step="${n}" class="${PL.step === n ? 'on' : ''}"><span class="sn">${n}</span><span><b>${b}</b><small>${a} · ${counts[n]} ${n === 4 ? 'completed' : 'active'}</small></span></button>`).join('')}</div>
   <div id="pbody"></div>`;
  $$('[data-step]').forEach(b => b.onclick = () => { PL.step = +b.dataset.step; pgPipeline(); });
  $$('[data-pv]').forEach(b => b.onclick = () => { PL.view = b.dataset.pv; pgPipeline(); });
  ownBind($('#main'), 'projects', v => { PL.own = v; pgPipeline(); });
  $('#plq').oninput = e => { PL.q = e.target.value; clearTimeout(window._plt); window._plt = setTimeout(pgPipeline, 250); };
  if ($('#pnew')) $('#pnew').onclick = () => startModal({});
  const body = $('#pbody');
  if (PL.step === 4) return amcBoard(body, done, B.service_types);
  const cols = PIPE.filter(s => s[2] === PL.step);
  if (PL.view === 'list') {
    const rows = ps.filter(p => stepOf(p.stage) === PL.step);
    body.innerHTML = `<div class="card tw fitbox u-p0"><table id="ptb"><thead><tr><th>Customer</th><th>Project</th><th>Stage</th><th>In stage</th><th>AF/RF</th><th>Receipts</th><th>Engineer</th><th class="right">Actions</th></tr></thead><tbody>${rows.map(p => `<tr class="row" data-id="${p.id}"><td><b>${esc(p.customer)}</b><br><small class="mut">${esc(p.phone || '')}</small></td><td>${projOwnTitle(p) ? `${esc(p.title)}<br><small class="mut">${p.kw} kW${FIN() ? ' · ' + inr(p.cost) : ''}</small>` : `<b>${p.kw} kW</b>${FIN() ? `<br><small class="mut">${inr(p.cost)}</small>` : ''}`}</td><td>${pill(p.stage, stepCls(p.stage))}${pendPill(p)}</td><td>${daysSince(p.since)}d</td><td>${feasCol(p.customer_id)}</td><td>${rcBadges(p)}</td><td>${esc(p.engineer) || '—'}</td><td class="right">${w ? nextBtn(p) : ''}</td></tr>`).join('') || '<tr><td colspan="8" class="mut">No projects in this step</td></tr>'}</tbody></table></div>`;
    $$('#ptb tr.row').forEach(r => r.onclick = e => { if (!e.target.closest('button')) location.hash = '#/projects/' + r.dataset.id; });
    bindNext(body, ps); return;
  }

  body.innerHTML = `<div class="pboard s${PL.step}">${cols.map(([k, label, , gate]) => { const cs = ps.filter(p => p.stage === label);
    return `<div class="pcol" data-stage="${esc(label)}"><div class="pch"><b title="${esc(label)}">${esc(label)}</b><span>${cs.length}</span></div>${gate === 'receipt' ? '<div class="pgate"><i class="i i-file"></i> Receipt can be uploaded now or later</div>' : gate === 'optional' ? '<div class="pgate">Only if a loan is taken</div>' : ''}
     <div class="pcl">${cs.map(p => pcard(p, k, gate)).join('') || '<p class="mut pce">—</p>'}</div></div>`; }).join('')}</div>`;
  $$('.pk[data-id]', body).forEach(c => { c.onclick = e => { if (!e.target.closest('button')) location.hash = '#/projects/' + c.dataset.id; }; if (w) c.ondragstart = e => e.dataTransfer.setData('text/plain', c.dataset.id); });
  if (w) $$('.pcol[data-stage]', body).forEach(col => { if (!col.dataset.stage) return;
    col.ondragover = e => { e.preventDefault(); col.classList.add('drop'); }; col.ondragleave = () => col.classList.remove('drop');
    col.ondrop = async e => { e.preventDefault(); col.classList.remove('drop'); const p = ps.find(x => x.id == e.dataTransfer.getData('text/plain')); if (p) await moveTo(p, col.dataset.stage); };
  });


  bindNext(body, ps);
}
const rcBadges = p => [['feas_pay', 'Feasibility'], ['reg_pay', 'Registration']].filter(([k]) => PIPE.findIndex(s => s[0] === k) <= PIPE.findIndex(s => s[1] === p.stage)).map(([k, l]) => `<span class="pill ${p.receipts[k] ? 'g' : 'r'}" title="${l} fee receipt">${p.receipts[k] ? '<i class="i i-check"></i>' : '<i class="i i-alert"></i>'} ${l}</span>`).join(' ') || '<span class="mut">—</span>';
function pcard(p, key, gate) {
  const need = gate === 'receipt' && !p.receipts[key];
  return `<div class="pk" data-id="${p.id}" draggable="${canW('projects')}"><b>${esc(p.customer || '—')}</b><small>${esc(p.title)} · ${p.kw} kW</small>
   <div class="pkm">${p.loan === 'Yes' ? '<span class="pill">Loan</span>' : ''}${gate === 'receipt' ? (need ? '<span class="pill r"><i class="i i-alert"></i> Receipt needed</span>' : '<span class="pill g" title="Receipt uploaded, or the fee is marked paid in Finance"><i class="i i-check"></i> Paid</span>') : ''}${pendPill(p)}${feasSpot(p.customer_id)}<span class="mut" title="Days in this stage">${daysSince(p.since)}d</span></div>
   ${canW('projects') ? nextBtn(p) : ''}</div>`;
}
function nextBtn(p) {
  const i = PIPE.findIndex(s => s[1] === p.stage), cur = PIPE[i], nx = PIPE[i + 1]; if (!nx) return '';
  const skip = nx[0] === 'loan' && p.loan === 'No' ? PIPE[i + 2] : nx;
  return `<button class="btn sm sec nx" data-next="${p.id}" data-to="${esc(skip[1])}" title="Move to ${esc(skip[1])}">Next: ${esc(skip[1])} →</button>`;
}
function bindNext(root, ps) {
  $$('[data-next]', root).forEach(b => b.onclick = async e => { e.stopPropagation(); const p = ps.find(x => x.id == b.dataset.next); await moveTo(p, b.dataset.to); });
  $$('[data-rc]', root).forEach(b => b.onclick = e => { e.stopPropagation(); const p = ps.find(x => x.id == b.dataset.rc); receiptModal(p.id, b.dataset.key, () => pgPipeline()); });
}
/* skip = the stage being left is not done yet (left for later). Steps jumped over are left for later too. */
async function moveTo(p, stage, note, skip) {
  if (p.stage === stage) return;
  if (stage === 'Project completed') { const ci = PIPE.findIndex(s => s[1] === p.stage), cur = PIPE[ci];
    const open = pendNames(p).concat(cur && (skip || (cur[3] === 'receipt' && !(p.receipts || {})[cur[0]])) ? [cur[1]] : []);
    if (open.length && !await ask(`Still to do:\n• ${open.join('\n• ')}\n\nMark the project completed anyway? These stay marked as still to do.`)) return false; }
  const who = p.customer && typeof p.customer === 'object' ? p.customer.name : p.customer, mv = x => api('pipeline', 'move', { id: p.id, stage, note: note || '', skip: skip ? 1 : 0, ...x });
  let r; try { r = await mv({ ask_due: 1 }); if (r.owes) { if (!await ask(owesSay(r.owes, who))) return false; r = await mv({}); } } catch (e) { return false; }
  toast((who ? who + ': ' : '') + 'moved to ' + stage + sdySay(r.subsidy) + (r.told ? ' · ' + r.told + ' has been told' : '') + (r.left && r.left.length ? ' · left for later: ' + r.left.join(', ') : '')); route(); if (r.plan) planAsk(r.plan); return true;
}
/* completing with money still to come (api/pay_due.php pay_owes): hidden = this person may not see money, so no amount */
const owesSay = (o, who) => { const rs = v => '₹' + Math.round(v).toLocaleString('en-IN'), n = who || 'The customer';
  return (o.hidden ? `There is still money to collect${who ? ' from ' + who : ''}. Please check with Accounts.` : [o.cust > 0 ? `${n} still owes ${rs(o.cust)}.` : '', o.bank > 0 ? `${rs(o.bank)} is still to come from the loan bank.` : ''].filter(Boolean).join('\n')) + '\n\nMark the project completed anyway?'; };
const sdySay = n => +n === 1 ? ' · added to the Subsidy list' : +n === 2 ? ' · Subsidy list: Netmeter installed' : '';
/* the project is completed and the customer has no service plan: offer one (the owner picks who gets it, api/after_install.php plan_ask) */
async function planAsk(c) { if (await ask(`Give ${c.name} a service plan?\n\nFor example free visits every 3 months for a year. You can also do it later in Service desk › Completed work.`)) sdkGive([c], today()); }
async function stepDone(p, key) { let r; try { r = await api('pipeline', 'step_done', { id: p.id, key }); } catch (e) { return false; } toast(((PIPE.find(s => s[0] === key) || [])[1] || 'Step') + ' marked done' + sdySay(r.subsidy)); route(); return true; }
function receiptModal(pid, key, done) {
  const st = PIPE.find(s => s[0] === key);
  const m = modal(`<h2 class="u-mt0">Upload receipt</h2><p class="mut u-mtn6">${esc(st[1])} — the step is marked done once its receipt is uploaded. The project can move on meanwhile.</p>
   <div class="two"><div><label>Amount paid (₹)</label><input id="ra" type="number" step="any"></div><div><label>Payment date</label><input id="rd" type="date" value="${today()}"></div>
   <div class="full"><label>Receipt / transaction no.</label><input id="rr" placeholder="Optional"></div></div>
   <div id="rdrop" class="drop"><i class="i i-upload" style="width:26px;height:26px"></i><div><b>Choose receipt</b> or drop it here</div><small class="mut">JPG or PDF only · maximum 2 MB</small><input type="file" id="rf" accept=".jpg,.jpeg,.pdf,image/jpeg,application/pdf" class="hide"></div><div id="rinfo" style="margin-top:8px;font-size:14px"></div>
   <div class="bar u-mt12"><button class="btn" id="rsv" disabled>Upload receipt</button><button class="btn sec" id="rcx">Cancel</button></div>`);
  let file = null; const dz = $('#rdrop', m);
  const pick = f => { const ext = (f.name.split('.').pop() || '').toLowerCase(), info = $('#rinfo', m);
    if (!['jpg', 'jpeg', 'pdf'].includes(ext)) { file = null; info.innerHTML = '<span class="over">Only JPG or PDF files are allowed.</span>'; }
    else if (f.size > 2 * 1024 * 1024) { file = null; info.innerHTML = `<span class="over">${esc(f.name)} is ${(f.size / 1048576).toFixed(1)} MB — the limit is 2 MB.</span>`; }
    else { file = f; info.innerHTML = `<div class="act">${esc(f.name)} <small>${Math.round(f.size / 1024)} KB</small></div>`; }
    $('#rsv', m).disabled = !file; };
  dz.onclick = () => $('#rf', m).click(); $('#rf', m).onchange = e => e.target.files[0] && pick(e.target.files[0]);
  dz.ondragover = e => { e.preventDefault(); dz.classList.add('hov'); }; dz.ondragleave = () => dz.classList.remove('hov'); dz.ondrop = e => { e.preventDefault(); dz.classList.remove('hov'); e.dataTransfer.files[0] && pick(e.dataTransfer.files[0]); };
  $('#rcx', m).onclick = () => m.remove();
  $('#rsv', m).onclick = async () => { const fd = new FormData(); fd.append('file', file); fd.append('project_id', pid); fd.append('stage', key); fd.append('amount', $('#ra', m).value); fd.append('date', $('#rd', m).value); fd.append('ref', $('#rr', m).value);
    $('#rsv', m).disabled = true; try { await api('pipeline', 'receipt', fd); toast('Receipt uploaded'); if (typeof feasLoad === 'function') feasLoad(true); m.remove(); done && done(); pipeOffer({ project_id: pid }, key); } catch (e) { $('#rsv', m).disabled = false; } };
}
async function startModal({ customer_id }) {
  const cs = canR('customers') ? await api('customers', 'list') : [];
  const m = modal(`<h2 class="u-mt0">Start a project</h2><p class="mut u-mtn6">Projects start from a customer. To turn a lead into a customer, use <b>Convert lead</b> on the Customers page.</p><div class="two">
   <div class="full"><label>Customer</label><select id="sfrom"><option value="">— choose a customer —</option>${cs.map(c => `<option value="${c.id}" ${customer_id == c.id ? 'selected' : ''}>${esc(c.name)}${c.phone ? ' · ' + esc(c.phone) : ''}${c.stage ? ' (has a project)' : ''}</option>`).join('')}</select></div>
   <div><label>System size (kW)</label><input id="skw" type="number" step="any"></div>${FIN() ? '<div><label>Project value (₹)</label><input id="scost" type="number" step="any"></div>' : ''}
   <div><label>Loan taken?</label><select id="sloan"><option value="">Not decided</option><option>Yes</option><option>No</option></select></div><div><label>Site engineer</label><input id="seng"></div>
   <div class="full"><label>Project title</label><input id="stitle" placeholder="e.g. 3 kW rooftop solar (blank = automatic)"></div></div>
   <div class="bar u-mt14"><button class="btn" id="ssv">Start project</button><button class="btn sec" id="scx">Cancel</button><span class="sp"></span><a class="btn sec" href="#/customers" id="sgoc">Go to Customers</a></div>`);
  /* the capacity already held for the customer is filled in - type it only when it is not known yet */
  const skwFill = () => { const c = cs.find(x => x.id == $('#sfrom', m).value), k = $('#skw', m); if (c && +c.kw > 0 && (!k.value || k.dataset.auto)) { k.value = c.kw; k.dataset.auto = '1'; } }; $('#sfrom', m).onchange = skwFill; $('#skw', m).oninput = e => { delete e.target.dataset.auto; }; skwFill();
  $('#scx', m).onclick = () => m.remove(); $('#sgoc', m).onclick = () => m.remove();
  $('#ssv', m).onclick = async () => { const v = $('#sfrom', m).value; if (!v) return toast('Choose a customer', true);
    $('#ssv', m).disabled = true; /* one click = one project */
    let r; try { r = await api('pipeline', 'start', { customer_id: +v, kw: $('#skw', m).value, cost: $('#scost', m)?.value || 0, loan: $('#sloan', m).value, engineer: $('#seng', m).value, title: $('#stitle', m).value }); } catch (e) { $('#ssv', m).disabled = false; return; }
    m.remove(); toast(r.reused ? 'This customer is already on the pipeline - details saved on that project' : 'Project started'); location.hash = '#/projects/' + r.id; };
}

// ---------- Step 4: AMC & service ----------
function amcBoard(body, done, types) {
  const td = today(), w = canW('projects');
  const rows = done.map(p => ({ ...p, next: nextService(p) })).sort((a, b) => (a.next || '9999').localeCompare(b.next || '9999'));
  const od = rows.filter(r => r.next && r.next < td).length, soon = rows.filter(r => r.next && r.next >= td && r.next <= ymd(addD(new Date(), 30))).length, noamc = rows.filter(r => !r.amc_start).length;
  const svc = canR('service'), sw = canW('service'); /* the Service desk (app56.js): "+ Service" logs an AMC visit ticket with its job there */
  body.innerHTML = `${svc ? '<div class="bar sdk-pbar"><span class="mut">AMC contracts, visits, technicians and bills are run in the Service desk.</span><span class="sp"></span><a class="btn sm sec" href="#/service/amc"><i class="i i-tool"></i> Open Service desk</a></div>' : ''}<div class="grid stats u-mb14">${[['Completed projects', rows.length], ['Service overdue', od], ['Due in 30 days', soon], ['Without AMC', noamc]].map(([l, v]) => `<div class="card stat"><b>${v}</b><span>${l}</span></div>`).join('')}</div>
   <div class="card tw fitbox u-p0"><table id="amt"><thead><tr><th>Customer</th><th>System</th><th>AMC period</th><th>Every</th><th>Last service</th><th>Next service</th><th class="right">Actions</th></tr></thead><tbody>
   ${rows.map(p => `<tr class="row" data-id="${p.id}"><td><b>${esc(p.customer)}</b><br><small class="mut">${esc(p.phone || '')}${p.district ? ' · ' + esc(p.district) : ''}</small></td><td>${p.kw} kW<br><small class="mut">${esc(p.title)}</small></td>
     <td>${p.amc_start ? dmy(p.amc_start) + ' – ' + (p.amc_end ? dmy(p.amc_end) : 'open') : '<span class="mut">No AMC</span>'}${p.amc_end && p.amc_end < td ? ' ' + pill('Expired', 'r') : ''}</td><td>${p.amc_start ? (p.amc_interval || 6) + ' months' : '—'}</td>
     <td>${p.svc && p.svc.last_done ? dmy(p.svc.last_done) : '<span class="mut">—</span>'}</td><td>${p.next ? pill(dmy(p.next), p.next < td ? 'r' : p.next <= ymd(addD(new Date(), 30)) ? 'y' : 'g') : '<span class="mut">—</span>'}</td>
     <td class="right" style="white-space:nowrap">${w || sw ? `<button class="btn sm" data-svc="${p.id}"${sw ? ' title="Log an AMC visit ticket in the Service desk"' : ''}><i class="i i-plus"></i> Service</button>` : ''}${w ? ` <button class="btn sm sec" data-amc="${p.id}">AMC</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="7" class="mut">No completed projects yet. Projects appear here once they reach “Project completed”.</td></tr>'}</tbody></table></div>`;
  $$('#amt tr.row').forEach(r => r.onclick = e => { if (!e.target.closest('button')) { TAB.proj = 'amc'; location.hash = '#/projects/' + r.dataset.id; } });
  $$('[data-svc]', body).forEach(b => b.onclick = () => { const p = rows.find(x => x.id == b.dataset.svc);
    if (sw && p && +p.customer_id) return sdkNewTicket({ customer_id: p.customer_id, project_id: p.id, category: 'AMC visit', source: 'AMC', title: 'AMC visit — ' + (p.customer || p.title || ''), visit_date: p.next && p.next >= td ? p.next : td, job_type: 'AMC visit' });
    serviceModal(+b.dataset.svc, {}, types, () => pgPipeline(), p); });
  $$('[data-amc]', body).forEach(b => b.onclick = () => amcModal(rows.find(p => p.id == b.dataset.amc), () => pgPipeline()));
}
function amcModal(p, done) {
  const m = modal(`<h2 class="u-mt0">AMC — ${esc(p.customer || p.title)}</h2><div class="two"><div><label>AMC start</label><input type="date" id="as" value="${esc(p.amc_start || today())}"></div><div><label>AMC end</label><input type="date" id="ae" value="${esc(p.amc_end || addMonths(today(), 12))}"></div>
   <div><label>Service every</label><select id="ai">${[1, 2, 3, 4, 6, 12].map(n => `<option value="${n}" ${(p.amc_interval || 6) == n ? 'selected' : ''}>${n} month${n > 1 ? 's' : ''}</option>`).join('')}</select></div></div>
   <div class="bar u-mt14"><button class="btn" id="asv">Save AMC</button><button class="btn sec" id="acx">Cancel</button></div>`);
  $('#acx', m).onclick = () => m.remove();
  $('#asv', m).onclick = async () => { await api('pipeline', 'amc', { id: p.id, amc_start: $('#as', m).value, amc_end: $('#ae', m).value, amc_interval: $('#ai', m).value }); m.remove(); toast('AMC saved'); done(); };
}
function serviceModal(pid, s, types, done, p) {
  const m = modal(`<h2 class="u-mt0">${s.id ? 'Service record' : 'Add service'}</h2><div class="two">
   <div><label>Date</label><input type="date" id="vd" value="${esc(s.date || (p && p.next) || today())}"></div><div><label>Type</label><select id="vt">${(types || []).map(t => `<option ${s.type === t ? 'selected' : ''}>${t}</option>`).join('')}</select></div>
   <div><label>Status</label><select id="vs">${['Scheduled', 'Done'].map(x => `<option ${s.status === x ? 'selected' : ''}>${x}</option>`).join('')}</select></div><div><label>Technician</label><input id="vtech" value="${esc(s.technician || '')}"></div>
   <div><label>Charge (₹)</label><input id="vc" type="number" step="any" value="${s.cost || ''}"></div><div></div>
   <div class="full"><label>Notes / work done</label><textarea id="vn" rows="3">${esc(s.notes || '')}</textarea></div>
   ${s.id ? '' : '<div class="full"><label style="display:flex;gap:8px;align-items:center;color:var(--tx);font-size:14px"><input type="checkbox" id="vcal" class="u-wauto" checked> Also add to the calendar</label></div>'}</div>
   <div class="bar u-mt14"><button class="btn" id="vsv">Save</button><button class="btn sec" id="vcx">Cancel</button><span class="sp"></span>${s.id ? '<button class="btn bad" id="vdl">Delete</button>' : ''}</div>`);
  $('#vcx', m).onclick = () => m.remove();
  $('#vsv', m).onclick = async () => { const o = { id: s.id, project_id: pid, date: $('#vd', m).value, type: $('#vt', m).value, status: $('#vs', m).value, technician: $('#vtech', m).value, cost: $('#vc', m).value, notes: $('#vn', m).value };
    await api('pipeline', 'service_save', o);
    if ($('#vcal', m) && $('#vcal', m).checked && o.status === 'Scheduled' && canW('calendar')) { try { await api('calendar', 'save', { title: o.type + (p && p.customer ? ' — ' + p.customer : ''), type: 'Other', all_day: 1, start: o.date, project_id: pid, location: p && p.district || '', notes: o.notes }); } catch (e) { } }
    m.remove(); toast('Service saved'); done(); };
  if ($('#vdl', m)) $('#vdl', m).onclick = async () => { if (await ask('Delete this service record?')) { await api('pipeline', 'service_delete', { id: s.id }); m.remove(); done(); } };
}

// ---------- stepper on the project page ----------
async function renderStepper(p, box) {
  if (!PIPE) PIPE = (await api('pipeline', 'board')).stages;
  const cur = PIPE.findIndex(s => s[1] === p.stage), w = canW('projects'), pend = pendOf(p), later = pendNames(p);
  const rec = Object.fromEntries((p.stage_data || []).map(d => [d.stage, d]));
  const when = {}; (p.steps || []).forEach(s => { when[s.stage] = s; });
  const pp = { ...p, receipts: { feas_pay: !!(rec.feas_pay && rec.feas_pay.file_id), reg_pay: !!(rec.reg_pay && rec.reg_pay.file_id) } };
  box.innerHTML = `<div class="card pst"><div class="ch"><h3>Progress</h3><span class="pill ${stepCls(p.stage)}">Step ${stepOf(p.stage)} · ${esc(p.stage)}</span>${p.with ? `<span class="pill" title="Whose turn it is now. Set in Settings › Projects."><i class="i i-user"></i> With ${esc(p.with)}${p.with_cover ? ` (on leave) · ${esc(p.with_cover)} covers` : ''}</span>` : ''}${feasSpot(p.customer_id)}${later.length ? `<span class="pill y" title="${esc(later.join(', '))}"><i class="i i-clock"></i> ${later.length} left for later</span>` : ''}<span class="sp"></span>${w ? nextBtn(pp) : ''}</div>
   ${w ? '<p class="pshint"><i class="i i-pencil"></i> Click a step to move the project there. Steps you jump over stay marked “Left for later” — click one when it is done.</p>' : ''}
   <div class="psteps">${[1, 2, 3].map(n => `<div class="pstep"><div class="psh">${STEPS[n - 1][1]} · ${STEPS[n - 1][2]}</div>${PIPE.filter(s => s[2] === n).map(s => { const i = PIPE.indexOf(s), lt = pend.includes(s[0]), st = lt ? 'later' : i < cur || (i === cur && s[0] === 'completed') ? 'done' : i === cur ? 'cur' : '';
      const tip = !w ? '' : lt ? (s[3] === 'receipt' ? 'Click to upload the receipt' : 'Click to mark this step done') : i === cur ? (s[3] === 'receipt' && !(rec[s[0]] && rec[s[0]].file_id) ? 'Click to upload the receipt' : '') : i > cur ? 'Click to move the project to this step' : 'Click to move the project back to this step';
      const r = rec[s[0]]; return `<div class="psi ${st} ${s[0] === 'loan' && p.loan === 'No' ? 'skip' : ''}${tip ? ' go' : ''}"${tip ? ` data-go="${i}" title="${tip}" tabindex="0" role="button"` : ''}><span class="pdot">${st === 'done' ? '<i class="i i-check"></i>' : ''}</span><div><b>${esc(s[1])}</b>${when[s[1]] ? `<small>${dmy(when[s[1]].created)} · ${esc(when[s[1]].user)}${when[s[1]].note ? ' · ' + esc(when[s[1]].note) : ''}</small>` : ''}
        ${s[3] === 'receipt' ? (r && r.file_id ? `<small><a href="api.php?m=files&a=get&id=${r.file_id}" target="_blank"><i class="i i-file"></i> Receipt${r.amount ? ' · ' + inr(r.amount) : ''}${r.ref ? ' · ' + esc(r.ref) : ''}</a>${w ? ` · <a href="#" data-rcu="${s[0]}">replace</a>` : ''}</small>` : (i <= cur && w ? `<small><a href="#" data-rcu="${s[0]}" class="over"><i class="i i-upload"></i> Upload receipt${lt ? ' (left for later)' : ''}</a></small>` : `<small class="mut">${lt ? 'Left for later — receipt still to upload' : 'Receipt needed'}</small>`)) : ''}
        ${lt && s[3] !== 'receipt' ? `<small><span class="plt">Left for later</span>${w ? ' · click when done' : ''}</small>` : ''}
        ${i === cur && w && PIPE[i + 1] && s[3] !== 'receipt' ? `<small><a href="#" data-skipcur="1" title="Move on and keep this step as still to do">Skip for now</a></small>` : ''}
        ${s[0] === 'loan' && p.loan === 'No' ? '<small class="mut">No loan — skipped</small>' : ''}</div></div>`; }).join('')}</div>`).join('')}</div></div>`;
  $$('[data-next]', box).forEach(b => b.onclick = () => moveTo(pp, b.dataset.to));
  $$('[data-rc]', box).forEach(b => b.onclick = () => receiptModal(p.id, b.dataset.key, () => route()));
  $$('[data-rcu]', box).forEach(a => a.onclick = e => { e.preventDefault(); receiptModal(p.id, a.dataset.rcu, () => route()); });
  $$('[data-skipcur]', box).forEach(a => a.onclick = e => { e.preventDefault(); e.stopPropagation(); const nb = $('[data-next]', box); if (nb) moveTo(pp, nb.dataset.to, '', true); });
  /* click to select: a later step = move there; a step left for later = done now; an earlier step = move back (asks first) */
  const go = async el => { const i = +el.dataset.go, s = PIPE[i]; if (!s) return;
    if (pend.includes(s[0])) return s[3] === 'receipt' ? receiptModal(p.id, s[0], () => route()) : stepDone(p, s[0]);
    if (i === cur) return receiptModal(p.id, s[0], () => route());
    if (i < cur && !await ask(`Move the project back to “${s[1]}”?\n\nThe steps after it will show as not done yet.`)) return;
    moveTo(pp, s[1]); };
  $$('.psi[data-go]', box).forEach(el => { el.onclick = e => { if (!e.target.closest('a,button')) go(el); }; el.onkeydown = e => { if ((e.key === 'Enter' || e.key === ' ') && e.target === el) { e.preventDefault(); go(el); } }; });
}
async function amcTab(p, box) {
  const types = ['AMC visit', 'Panel cleaning', 'Periodic maintenance', 'Inverter service', 'Repair / complaint', 'Inspection'], w = canW('projects');
  const pp = { ...p, svc: { last_done: (p.services || []).filter(s => s.status === 'Done').map(s => s.date).sort().pop(), next_sched: (p.services || []).filter(s => s.status === 'Scheduled').map(s => s.date).sort()[0] }, customer: p.customer && p.customer.name };
  const nx = nextService(pp);
  box.innerHTML = `<div class="grid${modOn('svc_amc') ? ' cols2' : ''}">${!modOn('svc_amc') ? '' : `<div class="card"><div class="ch"><h3>AMC contract</h3>${canR('service') ? '<a class="btn sm sec" href="#/service/amc" title="AMC contracts, plans, visits and bills">Open in Service desk</a>' : ''}${w ? '<button class="btn sm sec" id="tamc">Edit AMC</button>' : ''}</div>
    ${p.amc_start ? `<p class="u-m0">From <b>${dmy(p.amc_start)}</b> to <b>${p.amc_end ? dmy(p.amc_end) : 'open'}</b>, service every <b>${p.amc_interval || 6} months</b>.</p><p>Next service: ${nx ? pill(dmy(nx), nx < today() ? 'r' : 'g') : '—'}</p>` : '<p class="mut">No AMC set up for this project.</p>'}</div>`}
   <div class="card"><div class="ch"><h3>Service history (${(p.services || []).length})</h3>${w ? '<button class="btn sm" id="tsvc"><i class="i i-plus"></i> Add service</button>' : ''}</div>
    ${(p.services || []).map(s => `<div class="act" data-s="${s.id}" style="cursor:pointer"><b>${esc(s.type)}</b> ${pill(s.status, s.status === 'Done' ? 'g' : 'y')} <span class="mut">${dmy(s.date)}</span>${+s.ticket_id ? ` <small class="mut">· Service desk${s.report_no ? ' · ' + esc(s.report_no) : ''}</small>` : ''}<br><small>${[s.technician, s.cost ? inr(s.cost) : '', s.notes].filter(Boolean).map(esc).join(' · ')}</small></div>`).join('') || '<p class="mut">No service records yet.</p>'}</div></div>`;
  if ($('#tamc', box)) $('#tamc', box).onclick = () => amcModal(pp, () => route());
  if ($('#tsvc', box)) $('#tsvc', box).onclick = () => serviceModal(p.id, {}, types, () => route(), { ...pp, next: nx, district: '' });
  $$('[data-s]', box).forEach(el => el.onclick = () => { const s = p.services.find(x => x.id == el.dataset.s); if (!s) return;
    if (+s.ticket_id) { if (canR('service')) location.hash = '#/service/' + +s.ticket_id + '/job/' + +s.id; return; } /* a Service desk visit: changed on its job card */
    if (w) serviceModal(p.id, s, types, () => route(), pp); });
}

/* A step was just recorded somewhere (receipt uploaded, fee marked paid in Finance, tax bill issued): if the customer's project is at
   that very step, offer the next one - a note with a "Move to ..." button for 20 seconds. Nothing moves unless it is pressed. */
async function pipeOffer(of, key) {
  const qs = of && +of.project_id ? '&project_id=' + +of.project_id : of && +of.customer_id ? '&customer_id=' + +of.customer_id : '';
  if (!qs || typeof canW !== 'function' || !canW('projects')) return;
  let o; try { o = await fetch(`api.php?m=pipeline&a=next${qs}&key=${encodeURIComponent(key)}`).then(r => r.json()); } catch (e) { return; }
  if (!o || !o.id || o.error) return;
  const box = toastBox();
  const t = document.createElement('div'); t.className = 'toast info pipo';
  t.innerHTML = `<div class="tst-i"><i class="i i-bell"></i></div><span><b>${esc(o.customer || o.title || 'Project')}</b>: ${esc(o.from)} is done.</span><button type="button" class="btn sm" data-go>Move to ${esc(o.to)}</button><button type="button" class="tst-x" data-no title="Not now" aria-label="Not now"><i class="i i-x"></i></button>`;
  box.appendChild(t); dropSound(); const tm = setTimeout(() => t.remove(), 20000);
  $('[data-no]', t).onclick = () => { clearTimeout(tm); t.remove(); };
  $('[data-go]', t).onclick = async () => { clearTimeout(tm); t.remove(); await moveTo({ id: o.id, stage: o.from, customer: o.customer }, o.to); };
}

/* a project name someone typed (not the automatic "<customer name> <kW> kW") is worth showing in lists */
function projOwnTitle(p) { const t = String(p.title || '').trim().toLowerCase(), c = String(p.customer || '').trim().toLowerCase(); return !!t && !(c && t.startsWith(c)); }
