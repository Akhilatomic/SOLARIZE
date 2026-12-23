// Service desk — one ticket (#/service/<id>): the header card (customer, phone, plant, warranty, priority / status / due by),
// the status buttons, who handles it, notes and the timeline, and the parts below (Jobs …). api/service.php get / save / status / note / delete.
//
// Parts under the header are registered, so a later step (job card, claims, bills) adds its own:
//   sdkTicketPart(key, { order, html: d => '…', bind: (root, d, reload) => {} })   d = the service/get answer
const SDK_PARTS = {};
function sdkTicketPart(key, def) { SDK_PARTS[key] = Object.assign({ order: 50, bind: () => { } }, def); }
const SDK_LOGI = { create: 'plus', status: 'tag', assign: 'user', note: 'chat', edit: 'pencil', job: 'tool', wa: 'whatsapp', rating: 'star', repeat: 'refresh' };

async function pgTicket(id) {
  const nav = ROUTE_N;
  let d; try { d = await api('service', 'get', undefined, '&id=' + (+id)); } catch (e) { if (nav === ROUTE_N) $('#main').innerHTML = '<p class="mut">This service ticket could not be opened. <a href="#/service">Back to the Service desk</a></p>'; return; }
  if (nav !== ROUTE_N) return;
  const t = d.ticket, c = d.customer, p = d.plant || {}, pj = d.project, w = !!d.can_write, done = SVC.DONE.includes(t.status);
  const reload = () => { if (nav === ROUTE_N) pgTicket(id); };
  const tel = sdkTel(c.phone), kv = (k, v) => v ? `<div><dt>${esc(k)}</dt><dd>${v}</dd></div>` : '';
  const panel = [p.panel_make, p.panel_wattage ? p.panel_wattage + ' W' : '', p.panel_count ? '× ' + p.panel_count : ''].filter(Boolean).join(' ');
  const inv = [p.inverter_make, p.inverter_capacity ? p.inverter_capacity + ' kW' : ''].filter(Boolean).join(' ');
  const invSer = (p.inverters || []).map(x => x.serial).filter(Boolean);
  const moveLbl = to => to === 'Open' && done ? 'Reopen' : to === 'Cancelled' ? 'Cancel ticket' : to;
  const parts = Object.entries(SDK_PARTS).filter(([k]) => modOn('svc_' + k)).sort((a, b) => a[1].order - b[1].order);
  $('#main').innerHTML = `<div class="card sdk-head">
     <a class="sv-back" href="#/service"><i class="i i-chev"></i> Service desk</a>
     <h2><span class="sdk-no">${esc(t.no)}</span> ${esc(t.title || t.category || '')}</h2>
     <div class="sdk-pills">${sdkPill(t.status, SDK_ST)} ${sdkPill(t.priority, SDK_PR)} ${sdkWarr(t.warranty)}${t.overdue ? ' ' + pill('Overdue', 'r') : ''}${d.repeat ? ' ' + pill('Repeat', 'y') : ''}${t.category && t.category !== t.title ? ' ' + pill(t.category) : ''}</div>
     <div class="sdk-meta">
      ${canR('customers') ? `<a href="#/customers/${+c.id}"><i class="i i-user"></i>${esc(c.name)}</a>` : `<span><i class="i i-user"></i>${esc(c.name)}</span>`}
      ${tel ? `<a href="tel:${esc(tel)}"><i class="i i-phone"></i>${esc(c.phone)}</a>` : ''}
      ${c.district ? `<span><i class="i i-pin"></i>${esc(c.district)}</span>` : ''}
      ${pj && canR('projects') ? `<a href="#/projects/${+pj.id}"><i class="i i-project"></i>${esc(pj.title || 'Project')}${pj.stage ? ' · ' + esc(pj.stage) : ''}</a>` : ''}
     </div>
     ${d.repeat ? `<div class="sdk-rep" role="note"><i class="i i-refresh"></i><div><b>Repeat complaint</b> · ${esc(d.repeat.text)}<br><small>The earlier visit: <a href="${esc(sdkJobHref(d.repeat.ticket_id, d.repeat.job_id))}">${esc(d.repeat.no)}${d.repeat.report_no ? ' · ' + esc(d.repeat.report_no) : ''}</a></small></div>${d.can_manage ? '<button type="button" class="btn sec sm" id="sdkrepx" title="The new complaint has nothing to do with that visit">Not a repeat</button>' : ''}</div>` : ''}
     <dl class="sdk-dl">
      ${kv('Due by', t.due_by ? `<span class="${t.overdue ? 'over' : ''}">${esc(sdkWhen(t.due_by))}</span>` : '')}
      ${kv('Visit', t.visit_date ? esc(dshort(t.visit_date)) : '')}
      ${kv('Came by', esc(t.source))}
      ${kv('Logged', esc(dshort(dt(t.created))) + (t.created_name ? ' · ' + esc(t.created_name) : ''))}
      ${kv('Plant', [p.capacity ? esc(p.capacity) + ' kW' : '', esc(p.system_type || '')].filter(Boolean).join(' · '))}
      ${kv('Panels', esc(panel) + (p.panel_serials && p.panel_serials.length ? ` <small class="mut">· ${p.panel_serials.length} serial no.</small>` : ''))}
      ${kv('Inverter', esc(inv) + (invSer.length ? `<br><small class="mut">S/N ${esc(invSer.join(', '))}</small>` : ''))}
      ${kv('Warranty', p.warranty_till ? 'till ' + esc(p.warranty_till) : p.commissioned_on ? `${SVC.WARRANTY_YEARS} years from ${esc(p.commissioned_on)}` : p.installed_on ? `${SVC.WARRANTY_YEARS} years from ${esc(p.installed_on)}` : '<span class="mut">No plant dates</span>')}
     </dl>
     ${t.details ? `<div class="sdk-det">${esc(t.details)}</div>` : ''}
     ${w ? `<div class="sdk-acts">${d.moves.map(to => `<button type="button" class="btn ${to === 'Cancelled' ? 'bad' : to === 'Resolved' || to === 'Closed' ? 'ok' : 'sec'} sm" data-sdkmv="${esc(to)}">${esc(moveLbl(to))}</button>`).join('')}
       <span class="sp"></span><button type="button" class="btn sec sm" id="sdked"><i class="i i-pencil"></i> Edit</button>${d.can_manage ? '<button type="button" class="ib" id="sdkdel" title="Delete ticket" aria-label="Delete ticket"><i class="i i-trash"></i></button>' : ''}</div>` : ''}
   </div>
   <div class="sdk-grid">
    <div class="card sdk-side"><h3>Handled by</h3>
      ${w && !done ? `<select id="sdkas" aria-label="Give the ticket to"><option value="">Not given to anyone</option>${d.users.map(u => `<option value="${u.id}" ${u.id == t.assigned_to ? 'selected' : ''}>${esc(u.name)}${u.id == ME.id ? ' (me)' : ''}</option>`).join('')}</select>
       <label for="sdkvd2">Visit date</label><input type="date" id="sdkvd2" value="${esc(t.visit_date || '')}">` : `<p>${esc(t.assigned_name || 'Not given to anyone')}${t.visit_date ? ' · visit ' + esc(dshort(t.visit_date)) : ''}</p>`}
    </div>
    <div class="card sdk-tlc"><h3>Notes and timeline</h3>
      ${w ? `<div class="sdk-note"><textarea id="sdknt" rows="2" ${SPELL} placeholder="Add a note: what was said, what was done…" aria-label="Note"></textarea><button type="button" class="btn sm" id="sdkna">Add note</button></div>` : ''}
      <ol class="sdk-tl">${d.log.map(l => `<li class="sdk-k-${esc(l.kind)}"><i class="i i-${SDK_LOGI[l.kind] || 'tag'}"></i><div><span>${esc(l.text)}</span><small class="mut">${esc(l.user || '')} · ${agoStr(l.at)}</small></div></li>`).join('') || '<li class="mut">Nothing yet</li>'}</ol>
    </div>
   </div>
   ${parts.map(([k, x]) => `<section class="sdk-part" data-sdkp="${k}">${x.html(d)}</section>`).join('')}`;
  parts.forEach(([k, x]) => { try { x.bind($(`[data-sdkp="${k}"]`), d, reload); } catch (e) { console.error(e); } });
  if (!w) return;
  const save = async body => { try { await api('service', 'save', Object.assign({ id: t.id }, body)); toast('Saved'); reload(); } catch (e) { reload(); } };
  if ($('#sdkas')) $('#sdkas').onchange = e => save({ assigned_to: +e.target.value || 0 });
  if ($('#sdkvd2')) $('#sdkvd2').onchange = e => save({ visit_date: e.target.value });
  $$('[data-sdkmv]').forEach(x => x.onclick = async () => {
    const to = x.dataset.sdkmv, body = { id: t.id, status: to };
    if (to === 'Cancelled') { const n = await askText('Cancel this ticket?\n\nWhy? (optional)'); if (n === null) return; body.note = n; }
    else if (to === 'Resolved') { const n = await askText('What fixed it? (optional)'); if (n === null) return; body.note = n; }
    else if (to === 'Visit scheduled' && !t.visit_date) { const v = await sdkAskDate('Visit date'); if (v === null) return; body.visit_date = v; }
    else if (to === 'Open' && done && !await ask(`Reopen ${t.no}?\n\nIt gets a fresh due-by from its priority.`)) return;
    x.disabled = true; try { await api('service', 'status', body); toast(`${t.no} · ${moveLbl(to) === 'Reopen' ? 'reopened' : to}`); } catch (e) { } reload(); });
  $('#sdkna').onclick = async () => { const tx = $('#sdknt').value.trim(); if (!tx) return; $('#sdkna').disabled = true; try { await api('service', 'note', { id: t.id, text: tx }); } catch (e) { } reload(); };
  $('#sdked').onclick = () => sdkEditTicket(d, reload);
  if ($('#sdkdel')) $('#sdkdel').onclick = async () => { if (!await ask(`Delete ticket ${t.no}?\n\nIt goes to the Recycle bin with its notes and jobs.`)) return;
    await api('service', 'delete', { id: t.id }); toast('Deleted · ' + t.no); location.hash = '#/service'; };
  if ($('#sdkrepx')) $('#sdkrepx').onclick = async () => {
    if (!await ask(`${t.no} is not a repeat?\n\nUse this when the new complaint has nothing to do with the earlier visit (${d.repeat.text}). The Repeat mark goes; the timeline keeps a line.`)) return;
    await api('service', 'repeat_clear', { id: t.id }); toast('Marked as not a repeat'); reload(); };
}
/* a date, in a small window; null = cancelled, '' allowed (no date) */
function sdkAskDate(title, v = '') {
  return new Promise(res => { const m = modal(`<div class="askw"><h3>${esc(title)}</h3><input type="date" id="sdkad" value="${esc(v || today())}"><div class="bar askb"><span class="sp"></span><button class="btn sec" id="sdkadn" type="button">Cancel</button><button class="btn" id="sdkady" type="button">OK</button></div></div>`);
    m.classList.add('askm'); let ok = false;
    const ob = new MutationObserver(() => { if (!document.body.contains(m)) { ob.disconnect(); if (!ok) res(null); } }); ob.observe(document.body, { childList: true });
    $('#sdkadn', m).onclick = () => m.remove(); $('#sdkady', m).onclick = () => { ok = true; const x = $('#sdkad', m).value; m.remove(); res(x); }; });
}
async function sdkEditTicket(d, reload) {
  let b; try { b = await sdkBoot(); } catch (e) { return; }
  const t = d.ticket, opts = (arr, cur) => arr.map(([v, l]) => `<option value="${esc(v)}" ${String(cur ?? '') === String(v) ? 'selected' : ''}>${esc(l)}</option>`).join('');
  const cats = b.categories.includes(t.category) || !t.category ? b.categories : [t.category, ...b.categories];
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-pencil"></i></span><div><h2>Edit ${esc(t.no)}</h2><small>${esc(d.customer.name)}</small></div><button class="lvx" id="sdex" type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div class="two"><div><label>Category</label><select id="sdecat">${opts([['', 'None'], ...cats.map(c => [c, c])], t.category)}</select></div>
     <div><label>Priority</label><select id="sdepr">${opts(b.priorities.map(p => [p, p]), t.priority)}</select></div>
     <div><label>Came by</label><select id="sdesrc">${opts(b.sources.map(s => [s, s]), t.source)}</select></div>
     <div><label>Due by</label><input type="datetime-local" id="sdedue" value="${esc(String(t.due_by || '').replace(' ', 'T'))}"></div></div>
    <div><label>Problem in short</label><input id="sdeti" maxlength="160" ${SPELL} value="${esc(t.title)}"></div>
    <div><label>Details</label><textarea id="sdede" rows="4" ${SPELL}>${esc(t.details)}</textarea></div>
    <div class="lvd"><i class="i i-clock"></i> Changing the priority sets a new due-by from it, unless you change the due-by too.</div>
   </div>
   <div class="lvf"><button class="btn sec" id="sdec" type="button">Cancel</button><button class="btn" id="sdes" type="button">Save</button></div></div>`);
  m.classList.add('lvmod');
  $('#sdex', m).onclick = $('#sdec', m).onclick = () => m.remove();
  $('#sdes', m).onclick = async () => { const btn = $('#sdes', m); btn.disabled = true;
    const body = { id: t.id, category: $('#sdecat', m).value, priority: $('#sdepr', m).value, source: $('#sdesrc', m).value, title: $('#sdeti', m).value, details: $('#sdede', m).value };
    const due = $('#sdedue', m).value.replace('T', ' ').slice(0, 16); if (due && due !== String(t.due_by || '').slice(0, 16)) body.due_by = due;
    try { await api('service', 'save', body); m.remove(); toast('Saved'); reload(); } catch (e) { btn.disabled = false; } };
}
/* Jobs: the visits of this ticket. The job card comes in the next step and replaces this part. */
sdkTicketPart('jobs', { order: 10, html: d => `<div class="card"><h3>Jobs</h3>${d.jobs.length ? `<ul class="sdk-jobs">${d.jobs.map(j => `<li>${esc(dshort(j.date) || '')} · ${esc(j.type || 'Visit')} · ${sdkPill(j.status, { Scheduled: 'b', Done: 'g', 'In progress': 'y' })}${j.assigned_name || j.technician ? ' · ' + esc(j.assigned_name || j.technician) : ''}</li>`).join('')}</ul>` : '<p class="mut">No visits yet. Job cards (checklist, readings, photos, signature) come in the next step.</p>'}</div>` });
