// Site survey — the first stage of a project: who visits the site, site photos, confirmed products & structure, site plan (api/survey.php).
const SV = { tab: 'open' };
const SV_ST = { 'To visit': 'y', 'In progress': 'b', Done: 'g', Skipped: '' }; /* Skipped = grey: the admin skipped it (old customer, no visit needed) */
const svDate = d => d ? new Date(d + 'T00:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' }) : '';
const svImg = (id, dl) => `api.php?m=survey&a=img&id=${+id}${dl ? '&dl=1' : ''}`;

// "Add to site survey" window, opened from a lead's or a customer's action menu. who = { lead_id | customer_id, name }
async function svAddBox(who) {
  let b; try { b = await api('survey', 'boot'); } catch (e) { return; }
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-pin"></i></span><div><h2>Add to site survey</h2><small>${esc(who.name || '')}</small></div><button class="lvx" id="svx" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div><label>Site survey by</label><select id="svu">${b.users.map(u => `<option value="${u.id}" ${u.id == b.default_user ? 'selected' : ''}>${esc(u.name)}${u.id == ME.id ? ' (me)' : ''}</option>`).join('')}</select></div>
    <div><label>Visit date</label><input type="date" id="svd" min="${today()}"><small class="mut">The person above is reminded the day before, on the morning, and that evening to update the survey. Without a date there is no reminder.</small></div>
    <div><label>Note for the surveyor <span class="mut u-fw400">· optional</span></label><textarea id="svn" rows="2" placeholder="Landmark, best time to visit, what to check…"></textarea></div>
   </div>
   <div class="lvf"><button class="btn sec" id="svc">Cancel</button><button class="btn" id="svs">Add to site survey</button></div></div>`);
  m.classList.add('lvmod');
  $('#svx', m).onclick = $('#svc', m).onclick = () => m.remove();
  $('#svs', m).onclick = async () => { const btn = $('#svs', m); btn.disabled = true;
    try { const r = await api('survey', 'add', { lead_id: who.lead_id || 0, customer_id: who.customer_id || 0, assigned_to: +$('#svu', m).value, visit_date: $('#svd', m).value, note: $('#svn', m).value });
      m.remove(); toast(r.new ? 'Added to site survey' : 'Already on the survey list · handed to the person you chose', false, () => location.hash = '#/survey/' + r.id); }
    catch (e) { btn.disabled = false; } };
}

// "Change date" window: the survey is put off to another day, with the reason. done() runs after it is saved. s = { id, visit_date, name }
function svPostpone(s, done) {
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-calendar"></i></span><div><h2>Change the visit date</h2><small>${esc(s.name || '')}${s.visit_date ? ' · now ' + svDate(s.visit_date) : ''}</small></div><button class="lvx" id="svpx" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div><label>New date</label><input type="date" id="svpd" min="${today()}"></div>
    <div><label>Reason</label><textarea id="svpr" rows="3" maxlength="300" ${SPELL} placeholder="Why is the survey put off?"></textarea>
     <div class="sv-why">${['Customer not available', 'Rain', 'Surveyor not available', 'Asked by the customer'].map(x => `<button type="button" class="btn sec sm">${x}</button>`).join('')}</div></div>
   </div>
   <div class="lvf"><button class="btn sec" id="svpc">Cancel</button><button class="btn" id="svps">Save new date</button></div></div>`);
  m.classList.add('lvmod');
  $$('.sv-why button', m).forEach(b => b.onclick = () => { $('#svpr', m).value = b.textContent; });
  $('#svpx', m).onclick = $('#svpc', m).onclick = () => m.remove();
  $('#svps', m).onclick = async () => { const b = $('#svps', m), date = $('#svpd', m).value, reason = $('#svpr', m).value.trim();
    if (!date) return sayBad('Pick the new date'); if (!reason) return sayBad('Write the reason');
    b.disabled = true; try { await api('survey', 'postpone', { id: s.id, date, reason }); m.remove(); toast('Visit moved to ' + svDate(date)); done && done(); } catch (e) { b.disabled = false; } };
}

// ---------- list ----------
async function pgSurveys() {
  const d = await api('survey', 'list'), rows = d.rows, open = rows.filter(r => r.status !== 'Done' && r.status !== 'Skipped'), mine = open.filter(r => r.assigned_to == ME.id), skipped = rows.filter(r => r.status === 'Skipped');
  if (SV.tab === 'skipped' && !skipped.length) SV.tab = 'open';
  const show = SV.tab === 'done' ? rows.filter(r => r.status === 'Done') : SV.tab === 'skipped' ? skipped : SV.tab === 'mine' ? mine : SV.tab === 'all' ? rows : open;
  $('#main').innerHTML = `<div class="bar pghd"><div><div class="mut pghd-s">First stage of a project: site photos, products and structure, site plan. Add a lead or customer from its action menu.</div></div><span class="sp"></span>
    <button class="btn sec" id="svblank" title="A blank site survey form to print: fill it on paper at the site, then enter the details here"><i class="i i-download"></i> Blank form (PDF)</button>
    <div class="tabs u-m0">${[['open', `To do (${open.length})`], ...(d.all ? [['mine', `Mine (${mine.length})`]] : []), ['done', 'Done'], ...(skipped.length ? [['skipped', `Skipped (${skipped.length})`]] : []), ['all', 'All']].map(([k, l]) => `<button data-svt="${k}" class="${SV.tab === k ? 'on' : ''}">${l}</button>`).join('')}</div></div>
   <div class="card tw u-p0"><table id="svt"><thead><tr><th>Name</th><th>Place</th><th>Survey by</th><th>Visit</th><th>Status</th><th class="num">Files</th></tr></thead><tbody>
   ${show.map(r => `<tr data-sv="${r.id}" style="cursor:pointer"><td><b>${esc(r.name || '—')}</b> ${r.lead_id ? '<span class="pill b">Lead</span>' : ''}${r.stage ? ` <span class="pill" title="Pipeline stage">${esc(r.stage)}</span>` : ''}<br><small class="mut">${esc(r.phone || '')}</small></td><td>${esc(r.place || '—')}${r.note ? `<br><small class="mut">${esc(r.note)}</small>` : ''}</td>
     <td>${esc(r.assigned_name || '—')}</td><td>${r.visit_date ? `<span class="${r.status !== 'Done' && r.status !== 'Skipped' && r.visit_date < today() ? 'over' : ''}">${svDate(r.visit_date)}</span>` : '<span class="mut">Not set</span>'}</td><td>${pill(r.status, SV_ST[r.status])}</td><td class="num">${r.files || ''}</td></tr>`).join('') || `<tr><td colspan="6" class="mut">${SV.tab === 'done' ? 'No finished surveys yet' : 'Nothing to survey. Open a lead or customer’s action menu and choose “Add to site survey”.'}</td></tr>`}</tbody></table></div>`;
  $$('[data-svt]').forEach(b => b.onclick = () => { SV.tab = b.dataset.svt; pgSurveys(); });
  $('#svblank').onclick = e => svFormDownload(null, e.currentTarget);
  $$('[data-sv]').forEach(tr => tr.onclick = () => location.hash = '#/survey/' + tr.dataset.sv);
}

// ---------- one survey ----------
// phone photos are made smaller before sending (longest side 2000 px) so they upload quickly on site
async function svShrink(file) {
  if (!/^image\/(jpeg|png|webp)$/.test(file.type) || file.size < 700000) return file;
  try { const bmp = await createImageBitmap(file), k = Math.min(1, 2000 / Math.max(bmp.width, bmp.height)); if (k === 1 && file.size < 3000000) return file;
    const c = document.createElement('canvas'); c.width = Math.round(bmp.width * k); c.height = Math.round(bmp.height * k); c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
    const blob = await new Promise(r => c.toBlob(r, 'image/jpeg', .85)); return blob && blob.size < file.size ? new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : file; } catch (e) { return file; }
}
/* a survey that is only looked at: the values as text; empty ones are left out (the hidden field keeps the counts and the PDFs right) */
const svShow = (g, k, l, v, o) => { v = String(v || '').trim(); return `<div class="sv-v${o.full ? ' full' : o.wide ? ' wide' : ''}"${v ? '' : ' hidden'}><label>${l}</label><p>${esc(o.date && /^\d{4}-\d\d-\d\d$/.test(v) ? dmy(v) : v)}</p><input type="hidden" data-g="${g}" data-k="${k}" value="${esc(v)}"></div>`; };
async function pgSurvey(id) {
  let d; try { d = await api('survey', 'get', undefined, '&id=' + (+id)); } catch (e) { $('#main').innerHTML = '<p class="mut">This site survey could not be opened. <a href="#/survey">Back to the list</a></p>'; return; }
  const s = d.survey, t = d.target, done = s.status === 'Done' || s.status === 'Skipped', skipped = s.status === 'Skipped', ed = !!d.can_edit && !done, P = d.products || {};
  const files = k => d.files.filter(f => f.slot === k), isPdf = f => /\.pdf$/i.test(f.name);
  const fld = (g, k, l, o = {}) => !ed ? svShow(g, k, l, d[g][k], o) : `<div${o.full ? ' class="full"' : o.wide ? ' class="wide"' : ''}><label>${l}</label>${o.area ? `<textarea data-g="${g}" data-k="${k}" rows="2" ${ed ? '' : 'disabled'}>${esc(d[g][k] || '')}</textarea>` : `<input data-g="${g}" data-k="${k}" value="${esc(d[g][k] || '')}" ${o.n ? 'inputmode="decimal"' : ''} ${o.date ? 'type="date"' : ''} ${o.list ? `list="svl-${k}"` : ''} ${o.ph ? `placeholder="${esc(o.ph)}"` : ''} ${ed ? '' : 'disabled'}>`}${o.list ? `<datalist id="svl-${k}">${o.list.map(x => `<option value="${esc(x)}">`).join('')}</datalist>` : ''}</div>`;
  const thumbs = k => files(k).map(f => `<div class="sv-ph">${isPdf(f) ? `<a class="sv-pdf" href="${svImg(f.id)}" target="_blank" title="${esc(f.name)}"><i class="i i-file"></i><span>${esc(f.name)}</span></a>` : `<a href="${svImg(f.id)}" target="_blank" title="${esc(f.name)} · ${esc(f.user || '')}"><img loading="lazy" src="${svImg(f.id)}" alt="${esc(d.slots[k])}"></a>`}${ed ? `<button class="sv-del" data-svdel="${f.id}" title="Delete"><i class="i i-x"></i></button>` : ''}</div>`).join('');
  /* The page: a header card (who, where, who surveys and when), a strip with the four steps and how far each is, then the steps.
     A step's number turns green when it is complete: the three photo sets, products confirmed, plan uploaded, every site detail filled. */
  const req = ['roof', 'inverter', 'earth'];
  const slot = (k, hint) => { const fs = files(k); return `<div class="sv-slot"><div class="sv-ch"><h4>${esc(d.slots[k])}${req.includes(k) ? '' : ' <small class="mut">optional</small>'}</h4>${fs.length ? `<span class="sv-n">${fs.length}</span>` : ''}${ed && fs.length ? `<button class="btn sec sm" data-svup="${k}"><i class="i i-plus"></i> Add</button>` : ''}</div>
     ${fs.length ? `<div class="sv-grid">${thumbs(k)}</div>` : ed ? `<button type="button" class="sv-drop" data-svup="${k}"><i class="i i-plus"></i><b>Add photo</b><span>${hint}</span></button>` : '<div class="sv-empty">No photo was added.</div>'}</div>`; };
  const sec = (n, title, body) => `<section class="sv-sec" id="svs${n}"><div class="sv-sh"><span class="sv-no">${n}</span><h3>${title}</h3><span class="sv-st" data-svst="${n}"></span></div>${body}</section>`;
  const plan = files('plan'), L = typeof LS_OPTS !== 'undefined' ? LS_OPTS : {}, site = typeof LS_SITE !== 'undefined' ? LS_SITE : [];
  const STEPS = ['Site photos', 'Products and structure', 'Site plan', 'Site details'];
  const del = d.can_delete ? '<button class="btn sec sv-delb" id="svdelete" type="button" title="The survey with its photos and drawings goes to the Recycle bin"><i class="i i-trash"></i> Delete</button>' : '';
  $('#main').innerHTML = `<div class="card sv-head">
     <div class="sv-hl"><a class="sv-back" href="#/survey"><i class="i i-chev"></i> Site survey</a>
      <h2>${esc(t.name)} ${pill(s.status, SV_ST[s.status])}</h2>
      <div class="sv-meta"><span>${t.kind === 'lead' ? 'Lead' : 'Customer'}</span>${t.phone ? `<a href="tel:${esc(String(t.phone).replace(/[^\d+]/g, ''))}"><i class="i i-phone"></i>${esc(t.phone)}</a>` : ''}${t.place ? `<span><i class="i i-pin"></i>${esc(t.place)}</span>` : ''}${d.project ? `<a href="#/projects/${+d.project.id}" title="Pipeline stage"><i class="i i-project"></i>${esc(d.project.stage)}</a>` : ''}<a href="#/${t.kind === 'lead' ? 'leads' : 'customers/' + t.id}">${t.kind === 'lead' ? 'Open leads' : 'Open customer'}</a></div>
      ${s.note ? `<div class="sv-note">${esc(s.note)}</div>` : ''}
      ${(s.moves || []).map(v => `<div class="sv-mv"><i class="i i-calendar"></i><span><b>${v.from ? svDate(v.from) : 'No date'} → ${svDate(v.to)}</b> · ${esc(v.why)}<small class="mut"> · ${esc(v.by)}, ${dmy(v.at)}</small></span></div>`).join('')}</div>
     <div class="sv-hr"><div class="sv-ctl"><div><label>Survey by</label>${d.can_assign && !done ? `<select id="svby">${d.users.map(u => `<option value="${u.id}" ${u.id == s.assigned_to ? 'selected' : ''}>${esc(u.name)}</option>`).join('')}</select>` : `<b class="sv-by">${esc(s.assigned_name || '—')}</b>`}</div>
      <div><label>Visit date</label>${ed && !s.visit_date ? '<input type="date" id="svvd">' : `<b class="sv-by">${s.visit_date ? svDate(s.visit_date) : '—'}</b>`}</div>${ed && s.visit_date ? '<button class="btn sec" id="svmv" type="button"><i class="i i-calendar"></i> Change date</button>' : ''}</div>
      ${s.status === 'Done' ? '<button class="btn" id="svrep" type="button" title="Everything in this survey with all its photos and drawings"><i class="i i-download"></i> Survey report (PDF)</button>' : ''}
      <button class="btn sec${s.status === 'Done' ? ' hide' : ''}" id="svpdf" title="This survey as a paper form: name, place and what is already entered are printed in, the rest is filled by hand at the site"><i class="i i-download"></i> Paper form (PDF)</button></div></div>
   ${skipped ? `<div class="sv-done sv-skp"><span><b>Survey skipped</b> — no site visit needed${s.skip_reason ? ' · ' + esc(s.skip_reason) : ''}<small class="mut"> · ${esc(s.skip_by || 'Admin')}${s.done_at ? ', ' + dmy(s.done_at.slice(0, 10)) : ''}</small></span>${d.can_skip ? ' <button class="btn sec sm" id="svunskip"><i class="i i-undo"></i> Undo skip</button>' : ''}${del}</div>`
     : done ? `<div class="sv-done"><i class="i i-check"></i> Survey marked done${s.done_at ? ' on ' + dmy(s.done_at.slice(0, 10)) : ''}.${d.can_edit ? ' <button class="btn sec sm" id="svre">Reopen</button>' : ''}${del}</div>` : ''}
   <nav class="sv-nav" aria-label="Survey steps">${STEPS.map((x, i) => `<button type="button" data-svgo="${i + 1}"><span class="sv-no">${i + 1}</span><span class="sv-nt"><b>${x}</b><small data-svnv="${i + 1}"></small></span></button>`).join('')}</nav>
   ${sec(1, 'Site photos', `<div class="sv-slots">${slot('roof', 'Whole roof from two or three sides, and any shade from trees, tanks or buildings.')}${slot('inverter', 'The wall for the inverter and DB boxes, and the route to the meter.')}${slot('earth', 'Where the earth pits will be dug, and the existing earthing if any.')}${slot('other', 'Meter board, KSEB pole, roof access, anything else worth keeping.')}</div>`)}
   ${sec(2, 'Products and structure', `<div class="card">
     <div class="sv-sub">System</div><div class="fg sv-fg">${fld('plant', 'system_type', 'System type', { list: L.system_type })}${fld('plant', 'capacity', 'Capacity (kWp)', { n: 1 })}</div>
     <div class="sv-sub">Panels</div><div class="fg sv-fg">${fld('plant', 'panel_make', 'Panel', { list: P.Panels || [], ph: 'Make and model', wide: 1 })}${fld('plant', 'panel_wattage', 'Panel wattage (W)', { n: 1 })}${fld('plant', 'panel_count', 'Number of panels', { n: 1 })}</div>
     <div class="sv-sub">Inverter</div><div class="fg sv-fg">${fld('plant', 'inverter_make', 'Inverter', { list: P.Inverter || [], ph: 'Make and model', wide: 1 })}${fld('plant', 'inverter_capacity', 'Inverter capacity (kW)', { n: 1 })}${fld('plant', 'inverter_count', 'Number of inverters', { n: 1 })}</div>
     <div class="sv-sub">Structure</div><div class="fg sv-fg">${fld('plant', 'structure_type', 'Structure type', { list: [...new Set([...(L.structure_type || []), ...(P.Structure || [])])] })}${fld('plant', 'structure_material', 'Structure material / height', { ph: 'e.g. HDG, 2 m front leg', wide: 1 })}
     ${fld('plant', 'plant_remarks', 'Remarks', { area: 1, full: 1 })}</div>
     <label class="sv-ok${s.confirmed ? ' on' : ''}"><input type="checkbox" id="svok" ${s.confirmed ? 'checked' : ''} ${ed ? '' : 'disabled'}> <span><b>Products and structure type confirmed with the customer</b>${s.confirmed && s.confirmed_by ? `<small class="mut"> · ${esc(s.confirmed_by)}, ${esc(s.confirmed_at)}</small>` : ''}</span></label></div>`)}
   ${sec(3, 'Site plan for panel arrangement', `<div class="card"><div class="sv-ch"><h4>Plan drawing <small class="mut">sketch photo, image or PDF</small></h4>${ed && plan.length ? '<button class="btn sec sm" data-svup="plan"><i class="i i-upload"></i> Upload another</button>' : ''}</div>
     ${plan.length ? plan.map(f => `<div class="sv-plan">${isPdf(f) ? `<a class="sv-pdf" href="${svImg(f.id)}" target="_blank"><i class="i i-file"></i><span>${esc(f.name)} — open PDF</span></a>` : `<a href="${svImg(f.id)}" target="_blank" title="Open full size"><img src="${svImg(f.id)}" alt="Site plan"></a>`}${ed ? `<button class="sv-del" data-svdel="${f.id}" title="Delete"><i class="i i-x"></i></button>` : ''}</div>`).join('')
       : ed ? '<button type="button" class="sv-drop sv-dropw" data-svup="plan"><i class="i i-upload"></i><b>Upload the plan</b><span>The roof sketch with the panel positions: roof outline with measurements, panels numbered, walkways, tanks and other obstacles, north direction.</span></button>' : '<div class="sv-empty">No plan drawing was uploaded.</div>'}
     <div class="fg sv-fg u-mt14">${fld('plan', 'plan_panels', 'Panels in the plan', { n: 1 })}${fld('plan', 'plan_rows', 'Rows', { ph: 'e.g. 7 + 4 + 5' })}${fld('plan', 'plan_orient', 'Panel direction', { list: ['Portrait', 'Landscape', 'Mixed'] })}
     ${fld('plan', 'plan_size', 'Panel size (mm)', { ph: 'e.g. 2382 × 1138' })}${fld('plan', 'plan_gap', 'Gap between panels', { ph: 'e.g. 3 cm' })}${fld('plan', 'plan_facing', 'Panels face', { list: L.orientation })}${fld('plan', 'plan_note', 'Plan notes', { area: 1, full: 1 })}</div></div>`)}
   ${sec(4, 'Site details', `<div class="card">${site.map(([title, fs]) => `<div class="sv-sub">${esc(title)}</div><div class="fg sv-fg">${fs.map(([k, l, ty]) => fld('site', k, l, { n: ty === 'n', date: ty === 'date', list: L[k] })).join('')}</div>`).join('')}
     <div class="fg sv-fg">${fld('site', 'site_remarks', 'Site remarks', { area: 1, full: 1 })}</div></div>`)}
   ${d.can_edit && !done ? `<div class="sv-bar"><span class="mut" id="svmsg"></span><span class="sp"></span><button class="btn sec" id="svsave">Save</button><button class="btn ok" id="svdone"><i class="i i-check"></i> Save and mark survey done</button>${d.can_skip ? '<button class="btn sec sv-skip" id="svskip" title="Old customer whose site was seen before the CRM: no visit needed, so the survey leaves the To do list. Admin only; you can undo it.">Skip survey</button>' : ''}${del}</div>` : ''}`;

  /* how far each step is: shown in the strip and beside each step's title, and kept in step while typing */
  const stat = () => { const n = g => $$(`#main [data-g="${g}"]`), fill = g => n(g).filter(i => i.value.trim()).length, ph = req.filter(k => files(k).length).length, okc = $('#svok').checked;
    [[ph === req.length, `${ph} of ${req.length} photo sets`], [okc, okc ? 'Confirmed with the customer' : `Not confirmed yet, ${fill('plant')} of ${n('plant').length} filled`],
     [plan.length > 0, plan.length ? (plan.length === 1 ? 'Plan uploaded' : plan.length + ' plans uploaded') : 'No plan drawing yet'], [fill('site') === n('site').length, `${fill('site')} of ${n('site').length} filled`]]
      .forEach(([ok, text], i) => { const nv = $(`[data-svnv="${i + 1}"]`), st = $(`[data-svst="${i + 1}"]`); if (nv) { nv.textContent = text; nv.closest('button').classList.toggle('svdn', ok); } if (st) { st.textContent = ok ? 'Complete' : text; st.closest('.sv-sec').classList.toggle('svdn', ok); } }); };
  stat(); $$('#main [data-g], #svok').forEach(i => i.addEventListener('input', stat));
  $('#svok').addEventListener('change', e => e.target.closest('.sv-ok').classList.toggle('on', e.target.checked));
  $$('[data-svgo]').forEach(b => b.onclick = () => { const el = $('#svs' + b.dataset.svgo); if (el) el.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' }); });

  const grab = g => Object.fromEntries($$(`[data-g="${g}"]`).map(i => [i.dataset.k, i.value]));
  /* the paper form takes what is on the screen now (typed but not saved yet too) */
  $('#svpdf').onclick = e => svFormDownload({ ...d, site: grab('site'), plant: grab('plant'), plan: grab('plan'), survey: { ...s, visit_date: $('#svvd') ? $('#svvd').value : s.visit_date, confirmed: $('#svok').checked ? 1 : 0, assigned_name: $('#svby') ? $('#svby').selectedOptions[0].textContent : s.assigned_name } }, e.currentTarget);
  let dirty = false; $$('#main [data-g], #svok').forEach(i => i.addEventListener('input', () => { dirty = true; if ($('#svmsg')) $('#svmsg').textContent = 'Not saved yet'; }));
  const save = async extra => { await api('survey', 'save', { id: s.id, site: grab('site'), plant: grab('plant'), plan: grab('plan'), confirmed: $('#svok').checked ? 1 : 0, ...($('#svvd') ? { visit_date: $('#svvd').value } : {}), ...(extra || {}) }); dirty = false; };
  const keep = async () => { if (dirty && ed) { try { await save(); } catch (e) { return false; } } return true; }; /* typed values are saved before the page redraws */
  if ($('#svsave')) $('#svsave').onclick = async e => { const b = e.currentTarget; b.disabled = true; try { await save(); toast('Survey saved'); pgSurvey(id); } catch (x) { b.disabled = false; } };
  if ($('#svdone')) $('#svdone').onclick = async e => { const b = e.currentTarget; /* read before any await: the browser clears currentTarget once the click is over */
    const miss = ['roof', 'inverter', 'earth'].filter(k => !files(k).length).map(k => d.slots[k]).concat(plan.length ? [] : ['Site plan']).concat($('#svok').checked ? [] : ['products not confirmed']);
    if (miss.length && !await ask('Still missing: ' + miss.join(', ') + '.\n\nMark the survey done anyway?')) return;
    b.disabled = true; try { await save({ status: 'Done' }); toast('Site survey marked done'); pgSurvey(id); } catch (x) { b.disabled = false; } };
  /* admin only: an old customer needs no site visit — the survey leaves the To do list (Skipped tab), Undo skip puts it back */
  if ($('#svskip')) $('#svskip').onclick = async e => { const b = e.currentTarget;
    const why = await askText(`Skip the site survey for ${t.name}?

For an old customer whose site was seen before the CRM: no visit is needed, so it leaves the To do list. You can undo it later. Reason (optional):`, 'Old customer');
    if (why === null) return; if (!await keep()) return; b.disabled = true;
    try { await api('survey', 'skip', { id: s.id, reason: why }); toast('Site survey skipped'); pgSurvey(id); } catch (x) { b.disabled = false; } };
  /* delete (owner, 2026-12-25): for a manager or the person who added it; the lead or customer itself stays */
  if ($('#svdelete')) $('#svdelete').onclick = async e => { const b = e.currentTarget, n = d.files.length;
    if (!await ask(`Delete the site survey of ${t.name}?\n\nIt goes to the Recycle bin${n ? ` with its ${n} photo${n === 1 ? '' : 's'} and drawings` : ''}. The ${t.kind} stays.`)) return;
    b.disabled = true; try { await api('survey', 'delete', { id: s.id }); dirty = false; toast('Site survey deleted · it is in the Recycle bin'); location.hash = '#/survey'; } catch (x) { b.disabled = false; } };
  if ($('#svunskip')) $('#svunskip').onclick = async e => { e.currentTarget.disabled = true; try { await api('survey', 'skip', { id: s.id, undo: 1 }); toast('Skip undone · back on the To do list'); } finally { pgSurvey(id); } };
  if ($('#svre')) $('#svre').onclick = async () => { await api('survey', 'save', { id: s.id, status: 'In progress' }); pgSurvey(id); };
  if ($('#svby')) $('#svby').onchange = async e => { if (!await keep()) return; try { await api('survey', 'save', { id: s.id, assigned_to: +e.target.value }); toast('Survey handed to ' + e.target.selectedOptions[0].textContent); } finally { pgSurvey(id); } };
  if (ed && $('#svvd')) $('#svvd').onchange = () => { dirty = true; keep().then(ok => { if (ok) { toast('Visit date saved'); pgSurvey(id); } }); };
  if ($('#svmv')) $('#svmv').onclick = async () => { if (await keep()) svPostpone({ id: s.id, visit_date: s.visit_date, name: t.name }, () => pgSurvey(id)); };
  if ($('#svrep')) $('#svrep').onclick = e => svReportDownload(d, e.currentTarget);
  /* only looked at: a sub-heading with nothing under it is left out, and a step with no details says so */
  if (!ed) $$('#main .sv-sub').forEach(h => { const g = h.nextElementSibling; if (g && !$('.sv-v:not([hidden])', g)) { h.hidden = true; g.hidden = true; } });
  if (!ed && !$('#svs4 .sv-v:not([hidden])')) $('#svs4 .card').insertAdjacentHTML('beforeend', '<div class="sv-empty">No site details were entered.</div>');
  $$('[data-svup]').forEach(b => b.onclick = () => { const k = b.dataset.svup, i = document.createElement('input'); i.type = 'file'; i.multiple = true; i.accept = k === 'plan' ? 'image/*,.pdf' : 'image/*';
    i.onchange = async () => { const list = [...i.files]; if (!list.length) return; if (!await keep()) return; b.disabled = true; let n = 0;
      for (const f of list) { b.textContent = `Uploading ${n + 1} of ${list.length}…`; try { const fd = new FormData(); fd.append('id', s.id); fd.append('slot', k); fd.append('file', await svShrink(f)); await api('survey', 'upload', fd); n++; } catch (e) { } }
      if (n) toast(n === 1 ? 'Added to ' + d.slots[k] : `${n} files added to ${d.slots[k]}`); pgSurvey(id); };
    i.click(); });
  $$('[data-svdel]').forEach(b => b.onclick = async e => { e.preventDefault(); e.stopPropagation(); if (!await ask('Delete this file? It goes to the Recycle bin.')) return; if (!await keep()) return; await api('survey', 'file_del', { id: +b.dataset.svdel }); pgSurvey(id); });
}
