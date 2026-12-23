// Service desk — jobs: the Jobs part of a ticket page, the Add / edit visit window, the phone-first job card, the signature pad,
// the service report PDF and the My jobs tab. api/service.php (job_*, jobs_list, upload, img, file_del, spare_use, spare_unuse);
// pure rules SVC.jobMissing / jobChecklist / jobGroup (app55.js).
//
// The job card is its own page at #/service/<ticketId>/job/<jobId>. route() reads location.hash.split('/') and calls
// pgTicket(<ticketId>); pgTicket is wrapped below so that a hash with /job/<id> draws the job card instead of the ticket.
// The card copies the site survey layout (app42.js): numbered sections with a progress strip, photo slots, "Not saved yet",
// typed values saved before every redraw (upload, delete, spares, start).
// Finish job → job_finish on the server (it checks the required items again), then the report PDF is built here
// (DOC_CSS classes, acPdfFromHtml) and kept on the customer's Documents with docKeep(cid, 'service:<jobId>', …) (GEN_KEEP['service']).
const SDK_JST = { Scheduled: 'b', 'In progress': 'y', Done: 'g', Cancelled: '' };
const sdkJobImg = (id, dl) => new URL(`api.php?m=service&a=img&id=${+id}${dl ? '&dl=1' : ''}`, location.href).href;
const sdkJobHref = (tid, jid) => `#/service/${+tid}/job/${+jid}`;
const SDK_READ = [['gen_kwh', 'Generation meter (kWh)', 'Cumulative reading on the meter'], ['inverter_error', 'Inverter error code', 'e.g. E-21, or none'], ['ir', 'Insulation resistance (IR)', 'e.g. 20 MΩ'],
  ['earth', 'Earth resistance', 'e.g. 1.8 Ω'], ['voltage', 'Grid voltage', 'e.g. 238 V'], ['other', 'Other readings', 'String voltages, currents, anything else']];
const SDK_STEPS = ['Arrival', 'Checklist', 'Readings', 'Photos', 'Spares used', 'Work done', 'Signature', 'Rating'];
const SDK_STAR = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3.6l2.55 5.2 5.75.84-4.15 4.05.98 5.72L12 16.72l-5.13 2.7.98-5.72L3.7 9.64l5.75-.84z"/></svg>';
/* a UTC time from the server → "29 Nov 2026, 10:30" (local) */
const sdkUtc = s => { if (!s) return ''; const d = new Date(String(s).replace(' ', 'T') + 'Z'); return isNaN(d) ? String(s) : d.toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }); };

// ---------- the route: #/service/<ticketId>/job/<jobId> ----------
const sdkTicketPage = pgTicket;
pgTicket = async function (id) { const m = /^#\/service\/\d+\/job\/(\d+)/.exec(location.hash); if (m) return sdkJobCard(+m[1], +id);
  const v = /^#\/service\/visits-(\d{4}-\d{2}-\d{2})\/?$/.exec(location.hash.replace(/\?.*$/, '')); /* the visit reminder in the bell (api/service_digest.php): My jobs with that day's visit list (route() makes the id NaN, so the address) */
  if (v) { SDK.tab = 'jobs'; SDK_JF.to = 'me'; SDK_VLGO.day = v[1]; history.replaceState(null, '', '#/service'); return pgService(); }
  return sdkTicketPage(id); };

// ---------- Jobs part of the ticket page ----------
sdkTicketPart('jobs', {
  order: 10,
  html: d => { const t = d.ticket, add = d.can_write && !['Closed', 'Cancelled'].includes(t.status);
    return `<div class="card"><div class="sv-ch"><h3>Visits and jobs</h3>${d.jobs.length ? `<span class="sv-n">${d.jobs.length}</span>` : ''}${add ? '<button type="button" class="btn sm" id="sdkjadd"><i class="i i-plus"></i> Add visit</button>' : ''}</div>
     ${d.jobs.length ? `<ul class="sdk-jl">${d.jobs.map(j => `<li><a class="sdk-jrow" href="${sdkJobHref(t.id, j.id)}">
        <span class="sdk-jd"><b>${esc(j.type || 'Visit')}</b><small class="mut">${esc([j.date ? dshort(j.date) : 'No date', j.assigned_name || j.technician || 'Nobody yet'].join(' · '))}</small></span>
        <span class="sdk-jp">${sdkPill(j.status, SDK_JST)}${j.report_no ? `<small class="mut">${esc(j.report_no)}</small>` : ''}</span><i class="i i-chev sdk-jgo"></i></a>
        ${d.can_write && !['Done'].includes(j.status) ? `<button type="button" class="ib" data-sdkje="${+j.id}" title="Change this visit" aria-label="Change this visit"><i class="i i-pencil"></i></button>` : ''}</li>`).join('')}</ul>`
      : `<p class="mut">No visit yet.${add ? ' Press Add visit to plan one and give it to a technician.' : ''}</p>`}</div>`; },
  bind: (root, d, reload) => {
    const b = $('#sdkjadd', root); if (b) b.onclick = () => sdkJobModal(d.ticket, null, reload);
    $$('[data-sdkje]', root).forEach(x => x.onclick = () => sdkJobModal(d.ticket, d.jobs.find(j => j.id == x.dataset.sdkje), reload));
  },
});

/* Add visit / change a visit: type, date, who, notes (and cancel for an open visit) */
async function sdkJobModal(t, j, done) {
  let b; try { b = await sdkBoot(); } catch (e) { return; }
  const types = b.service_types || ['Repair / complaint'];
  const opts = (arr, cur) => arr.map(([v, l]) => `<option value="${esc(v)}" ${String(cur ?? '') === String(v) ? 'selected' : ''}>${esc(l)}</option>`).join('');
  const notes = j ? String(j.notes || '').split('\n').filter(l => !l.startsWith('Signature not taken: ')).join('\n') : '';
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-tool"></i></span><div><h2>${j ? 'Change visit' : 'Add visit'}</h2><small>${esc(t.no)} · ${esc(t.title || t.category || '')}</small></div><button class="lvx" id="sdjx" type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div class="two"><div><label>Type of visit</label><select id="sdjty">${opts(types.map(x => [x, x]), j ? j.type : (t.category === 'Cleaning request' ? 'Panel cleaning' : t.category === 'AMC visit' || t.source === 'AMC' ? 'AMC visit' : 'Repair / complaint'))}</select></div>
     <div><label>Visit date</label><input type="date" id="sdjdt" value="${esc(j ? j.date || '' : t.visit_date || today())}"></div></div>
    <div><label>Technician</label><select id="sdjto">${opts([['', 'Not yet'], ...b.users.map(u => [u.id, u.name + (u.id == ME.id ? ' (me)' : '')])], j ? j.assigned_to : t.assigned_to || '')}</select></div>
    <div><label>Notes for the technician <span class="mut u-fw400">· optional</span></label><textarea id="sdjno" rows="3" ${SPELL} placeholder="What to carry, landmark, best time…">${esc(notes)}</textarea></div>
    ${j ? '' : '<div class="lvd"><i class="i i-bell"></i> The technician gets a bell alert. A visit date moves the ticket to Visit scheduled.</div>'}
   </div>
   <div class="lvf">${j && j.status !== 'Cancelled' ? '<button class="btn bad" id="sdjcan" type="button">Cancel visit</button>' : ''}${j && j.status === 'Cancelled' ? '<button class="btn sec" id="sdjun" type="button">Plan it again</button>' : ''}<span class="sp"></span><button class="btn sec" id="sdjc" type="button">Close</button><button class="btn" id="sdjs" type="button">${j ? 'Save' : 'Add visit'}</button></div></div>`);
  m.classList.add('lvmod');
  $('#sdjx', m).onclick = $('#sdjc', m).onclick = () => m.remove();
  const send = async (extra, btn) => { btn.disabled = true;
    const body = Object.assign(j ? { id: j.id } : { ticket_id: t.id }, { type: $('#sdjty', m).value, date: $('#sdjdt', m).value, assigned_to: +$('#sdjto', m).value || 0, notes: $('#sdjno', m).value }, extra || {});
    try { const r = await api('service', 'job_save', body); m.remove(); toast(j ? 'Visit saved' : 'Visit added'); done && done(r); } catch (e) { btn.disabled = false; } };
  $('#sdjs', m).onclick = e => send(null, e.currentTarget);
  if ($('#sdjcan', m)) $('#sdjcan', m).onclick = async e => { const btn = e.currentTarget; if (!await ask('Cancel this visit?')) return; send({ status: 'Cancelled' }, btn); };
  if ($('#sdjun', m)) $('#sdjun', m).onclick = e => send({ status: 'Scheduled' }, e.currentTarget);
}

// ---------- signature pad ----------
// Pointer events (mouse, finger, pen) with pointer capture, as the avatar cropper (app17.js); drawn at the screen's pixel density;
// smooth strokes (quadratic curves through the midpoints of the points); a pen's pressure changes the line width a little.
function sdkSignPad(cv) {
  const cx = cv.getContext('2d'); let dpr = 1, drawing = null, dirty = false, cssW = 0;
  const size = () => { const r = cv.getBoundingClientRect(); if (!r.width || (r.width === cssW && cv.width)) return; cssW = r.width; dpr = Math.max(1, Math.min(3, window.devicePixelRatio || 1));
    cv.width = Math.round(r.width * dpr); cv.height = Math.round(r.height * dpr); cx.setTransform(dpr, 0, 0, dpr, 0, 0); cx.lineCap = 'round'; cx.lineJoin = 'round'; cx.strokeStyle = '#1d1d1f'; dirty = false; };
  size(); const ro = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(() => { if (!dirty) size(); }) : null; if (ro) ro.observe(cv);
  const pt = e => { const r = cv.getBoundingClientRect(); return { x: e.clientX - r.left, y: e.clientY - r.top, w: e.pointerType === 'pen' && e.pressure ? 1.2 + e.pressure * 2.2 : 2.4 }; };
  const seg = (a, b, c) => { cx.lineWidth = (a.w + c.w) / 2; cx.beginPath(); cx.moveTo((a.x + b.x) / 2, (a.y + b.y) / 2); cx.quadraticCurveTo(b.x, b.y, (b.x + c.x) / 2, (b.y + c.y) / 2); cx.stroke(); };
  cv.onpointerdown = e => { if (e.button > 0) return; e.preventDefault(); size(); cv.setPointerCapture(e.pointerId); const p = pt(e); drawing = { id: e.pointerId, pts: [p, p] };
    cx.lineWidth = p.w; cx.beginPath(); cx.arc(p.x, p.y, p.w / 2, 0, Math.PI * 2); cx.fillStyle = '#1d1d1f'; cx.fill(); dirty = true; };
  cv.onpointermove = e => { if (!drawing || e.pointerId !== drawing.id) return; e.preventDefault();
    (e.getCoalescedEvents ? e.getCoalescedEvents() : [e]).forEach(ev => { const ps = drawing.pts, p = pt(ev), l = ps[ps.length - 1]; if (Math.hypot(p.x - l.x, p.y - l.y) < 0.8) return; ps.push(p); if (ps.length > 2) seg(ps[ps.length - 3], ps[ps.length - 2], p); if (ps.length > 6) ps.splice(0, ps.length - 3); }); };
  const end = e => { if (!drawing || (e && e.pointerId !== drawing.id)) return; const ps = drawing.pts; if (ps.length > 1) { const a = ps[ps.length - 2], b = ps[ps.length - 1]; cx.lineWidth = b.w; cx.beginPath(); cx.moveTo((a.x + b.x) / 2, (a.y + b.y) / 2); cx.lineTo(b.x, b.y); cx.stroke(); } drawing = null; };
  cv.onpointerup = end; cv.onpointercancel = end; cv.onlostpointercapture = end;
  return {
    get dirty() { return dirty; },
    clear() { cx.save(); cx.setTransform(1, 0, 0, 1, 0, 0); cx.clearRect(0, 0, cv.width, cv.height); cx.restore(); dirty = false; },
    /* a PNG on a white page, cropped to the ink with a small margin */
    async png() { const W = cv.width, H = cv.height, px = cx.getImageData(0, 0, W, H).data; let x0 = W, y0 = H, x1 = -1, y1 = -1;
      for (let y = 0; y < H; y += 2) for (let x = 0; x < W; x += 2) if (px[(y * W + x) * 4 + 3] > 20) { if (x < x0) x0 = x; if (x > x1) x1 = x; if (y < y0) y0 = y; if (y > y1) y1 = y; }
      if (x1 < 0) return null; const pad = Math.round(12 * dpr); x0 = Math.max(0, x0 - pad); y0 = Math.max(0, y0 - pad); x1 = Math.min(W, x1 + pad); y1 = Math.min(H, y1 + pad);
      const o = document.createElement('canvas'); o.width = x1 - x0; o.height = y1 - y0; const oc = o.getContext('2d'); oc.fillStyle = '#fff'; oc.fillRect(0, 0, o.width, o.height); oc.drawImage(cv, x0, y0, o.width, o.height, 0, 0, o.width, o.height);
      return new Promise(r => o.toBlob(r, 'image/png')); },
    stop() { if (ro) ro.disconnect(); },
  };
}

// ---------- the job card ----------
async function sdkJobCard(jid, tid) {
  const nav = ROUTE_N;
  let d; try { d = await api('service', 'job_get', undefined, '&id=' + (+jid)); } catch (e) { if (nav === ROUTE_N) $('#main').innerHTML = `<p class="mut">This job could not be opened. <a href="#/service/${+tid}">Back to the ticket</a></p>`; return; }
  if (nav !== ROUTE_N) return;
  if (d.ticket.id !== +tid) { history.replaceState(null, '', sdkJobHref(d.ticket.id, jid)); }
  const j = d.job, t = d.ticket, c = d.customer || {}, p = d.plant || {}, done = j.status === 'Done', cancelled = j.status === 'Cancelled';
  const w = !!d.can_write, ed = w && !done && !cancelled, rateEd = w && !cancelled;
  const redraw = () => { if (nav === ROUTE_N) sdkJobCard(jid, t.id); };
  const files = k => d.files.filter(f => f.slot === k), sign = files('sign').slice(-1)[0], sheet = files('sheet');
  const CK = SVC.jobChecklist(d.checklist, j.checklist), RD = Object.assign({}, j.readings || {});
  let rating = +j.rating || 0;
  /* owner 2026-12-13: the customer rates from the phone (api/service_quality.php); their rating stays theirs */
  const custRated = j.rating_by === 'customer', rateOk = rateEd && !custRated, ask = done && w && !custRated && d.rate && d.rate.open;
  const tel = sdkTel(c.phone), tel2 = sdkTel(c.alt_phone), map = c.lat && c.lng ? `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(c.lat + ',' + c.lng)}` : c.address ? `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent([c.address, c.district].filter(Boolean).join(', '))}` : '';
  const inv = (p.inverters || []).filter(x => x.make || x.serial).map(x => [x.make, x.serial && 'S/N ' + x.serial].filter(Boolean).join(' ')).join(', ') || [p.inverter_make, p.inverter_capacity && p.inverter_capacity + ' kW'].filter(Boolean).join(' ');
  const sec = (n, title, body) => `<section class="sv-sec sdk-jsec" id="sdjs${n}"><div class="sv-sh"><span class="sv-no">${n}</span><h3>${title}</h3><span class="sv-st" data-sdjst="${n}"></span></div>${body}</section>`;
  const dis = ed ? '' : 'disabled';
  const thumbs = k => files(k).map(f => `<div class="sv-ph"><a href="${esc(sdkJobImg(f.id))}" target="_blank" rel="noopener" title="${esc(f.name)} · ${esc(f.user || '')}"><img loading="lazy" src="${esc(sdkJobImg(f.id))}" alt="${esc(d.slots[k] || 'Photo')}"></a>${ed ? `<button type="button" class="sv-del" data-sdjdel="${+f.id}" title="Delete" aria-label="Delete photo"><i class="i i-x"></i></button>` : ''}</div>`).join('');
  const slot = (k, hint) => { const fs = files(k); return `<div class="sv-slot"><div class="sv-ch"><h4>${esc(d.slots[k])}</h4>${fs.length ? `<span class="sv-n">${fs.length}</span>` : ''}${ed && fs.length ? `<button type="button" class="btn sec sm" data-sdjup="${k}"><i class="i i-plus"></i> Add</button>` : ''}</div>
     ${fs.length ? `<div class="sv-grid">${thumbs(k)}</div>` : ed ? `<button type="button" class="sv-drop sdk-drop" data-sdjup="${k}"><i class="i i-upload"></i><b>Add photos</b><span>${esc(hint)}</span></button>` : '<div class="sv-empty">No photo was added.</div>'}</div>`; };
  const fin = !!d.fin, finW = !!d.fin_write;
  $('#main').innerHTML = `<div class="card sdk-jhead">
     <a class="sv-back" href="#/service/${+t.id}"><i class="i i-chev"></i> ${esc(t.no)} · ${esc(t.title || t.category || 'Ticket')}</a>
     <h2>${esc(j.type || 'Visit')} <span class="sdk-jcu">${esc(c.name || '')}</span></h2>
     <div class="sdk-pills">${sdkPill(j.status, SDK_JST)}${j.report_no ? ' ' + pill(j.report_no, 'g') : ''} ${sdkWarr(t.warranty)}${t.category ? ' ' + pill(t.category) : ''}</div>
     <div class="sdk-meta"><span><i class="i i-calendar"></i>${esc(j.date ? dshort(j.date) : 'No date')}</span><span><i class="i i-user"></i>${esc(j.assigned_name || j.technician || 'Nobody yet')}</span>${c.district ? `<span><i class="i i-pin"></i>${esc(c.district)}</span>` : ''}</div>
     ${ed ? `<div class="sdk-jpaper"><i class="i i-file"></i><span><b>Filled in the paper job sheet?</b><small class="mut">Take a photo of it, tick the work and finish. The checklist and signature need not be typed again.</small></span><button type="button" class="btn sec sm" id="sdjpaper">Finish from paper sheet</button></div>` : ''}
     ${done ? `<div class="sdk-jdone"><i class="i i-check"></i><span>Finished ${esc(sdkUtc(j.done_at))}${j.report_no ? ' · report ' + esc(j.report_no) : ''}</span><span class="sp"></span>
        <button type="button" class="btn sm" id="sdjrep"><i class="i i-file"></i> Report</button>${d.can_manage ? '<button type="button" class="btn sec sm" id="sdjre">Reopen</button>' : ''}</div>` : ''}
     ${cancelled ? `<div class="sdk-jdone sdk-jcan"><i class="i i-x"></i><span>This visit was cancelled.</span>${d.can_manage ? '<span class="sp"></span><button type="button" class="btn sec sm" id="sdjre">Reopen</button>' : ''}</div>` : ''}
   </div>
   <nav class="sdk-jnav" aria-label="Job card steps">${SDK_STEPS.map((x, i) => `<button type="button" data-sdjgo="${i + 1}"><span class="sv-no">${i + 1}</span><span class="sdk-jnt"><b>${x}</b><small data-sdjnv="${i + 1}"></small></span></button>`).join('')}</nav>
   ${sec(1, 'Arrival', `<div class="card sdk-jarr">
      <div class="sdk-jbig">${tel ? `<a class="btn sec sdk-tap" href="tel:${esc(tel)}"><i class="i i-phone"></i> Call ${esc(c.phone)}</a>` : ''}${tel2 ? `<a class="btn sec sdk-tap" href="tel:${esc(tel2)}"><i class="i i-phone"></i> ${esc(c.alt_phone)}</a>` : ''}${map ? `<a class="btn sec sdk-tap" href="${esc(map)}" target="_blank" rel="noopener"><i class="i i-pin"></i> Open map</a>` : ''}</div>
      <dl class="sdk-dl">${[['Address', [c.address, c.landmark && 'Landmark: ' + c.landmark, c.district, c.pincode].filter(Boolean).join(', ')], ['Plant', [p.capacity && p.capacity + ' kW', p.system_type, p.panel_make && [p.panel_make, p.panel_wattage && p.panel_wattage + ' W', p.panel_count && '× ' + p.panel_count].filter(Boolean).join(' ')].filter(Boolean).join(' · ')], ['Inverter', inv], ['Consumer no.', c.consumer_no]]
        .filter(x => x[1]).map(([k, v]) => `<div><dt>${esc(k)}</dt><dd>${esc(v)}</dd></div>`).join('')}</dl>
      ${t.details || t.title ? `<div class="sdk-det"><b>Complaint:</b> ${esc(t.title || '')}${t.details ? '\n' + esc(t.details) : ''}</div>` : ''}
      ${j.notes ? `<div class="sdk-det"><b>Notes:</b> ${esc(j.notes)}</div>` : ''}
      ${j.started_at ? `<p class="sdk-jok"><i class="i i-clock"></i> Started ${esc(sdkUtc(j.started_at))}</p>` : ed ? '<button type="button" class="btn ok sdk-tap sdk-wide" id="sdjstart"><i class="i i-check"></i> Start job — I am on site</button>' : ''}</div>`)}
   ${sec(2, 'Checklist', `<div class="card sdk-ck">${CK.map((x, i) => `<div class="sdk-ckr"><div class="sdk-ckt">${esc(x.item)}</div>
      <div class="sdk-seg" role="group" aria-label="${esc(x.item)}">${SVC.CHECK_STATES.map(v => `<button type="button" data-ck="${i}" data-v="${v}" class="${x.state === v ? 'on' : ''} sdk-s-${v.toLowerCase()}" aria-pressed="${x.state === v}" ${dis}>${v === 'NA' ? 'N/A' : v}</button>`).join('')}</div>
      <input class="sdk-ckn" data-ckn="${i}" value="${esc(x.note)}" placeholder="Note" aria-label="Note for ${esc(x.item)}" ${SPELL} ${dis}></div>`).join('')}</div>`)}
   ${sec(3, 'Readings', `<div class="card"><div class="fg sv-fg sdk-rd">${SDK_READ.map(([k, l, ph]) => `<div${k === 'other' ? ' class="full"' : ''}><label>${esc(l)}</label>${k === 'other' ? `<textarea data-rd="${k}" rows="2" placeholder="${esc(ph)}" ${dis}>${esc(RD[k] || '')}</textarea>` : `<input data-rd="${k}" value="${esc(RD[k] || '')}" placeholder="${esc(ph)}" ${k === 'gen_kwh' ? 'inputmode="decimal"' : ''} ${dis}>`}</div>`).join('')}</div>
      <p class="mut u-fs13">The generation meter reading is also kept in the customer’s generation record when the job is finished.</p></div>`)}
   ${sec(4, 'Photos before and after', `<div class="sv-slots">${slot('before', 'The plant as you found it: panels, inverter display, DB boxes.')}${slot('after', 'The same views after the work.')}${slot('other', 'Damage, labels, serial plates, anything else.')}</div>`)}
   ${sec(5, 'Spares used', `<div class="card">${d.spares_used.length ? `<ul class="sdk-spl">${d.spares_used.map(u => `<li><span><b>${esc(u.name || 'Spare')}</b><small class="mut"> × ${esc(String(+u.qty))} ${esc(u.unit || '')}${u.note ? ' · ' + esc(u.note) : ''}</small></span>${ed ? `<button type="button" class="ib" data-sdjsx="${+u.id}" title="Take off" aria-label="Take ${esc(u.name || 'spare')} off"><i class="i i-trash"></i></button>` : ''}</li>`).join('')}</ul>` : '<p class="mut">No spares used.</p>'}
      ${ed ? (d.spares.length ? `<div class="sdk-spa"><select id="sdjsp" aria-label="Spare part"><option value="">Choose a spare part…</option>${d.spares.map(s => `<option value="${+s.id}">${esc(s.name)} · ${esc(String(+s.stock))} ${esc(s.unit || '')} in stock</option>`).join('')}</select>
        <input id="sdjsq" type="number" min="0.001" step="any" inputmode="decimal" value="1" aria-label="Quantity"><button type="button" class="btn sec sdk-tap" id="sdjsa"><i class="i i-plus"></i> Add</button></div>` : '<p class="mut u-fs13">No spare parts are set up yet (Spares tab).</p>') : ''}</div>`)}
   ${sec(6, 'Work done', `<div class="card"><div class="sdk-wks" role="group" aria-label="Work done at this visit">${SVC.WORKS.map(w => `<label class="sdk-wk"><input type="checkbox" data-wk="${esc(w)}" ${(j.works || []).includes(w) ? 'checked' : ''} ${dis}><span>${esc(w)}</span></label>`).join('')}</div>
      <label for="sdjwd">What was done <small class="mut">· needed for Other issue</small></label><textarea id="sdjwd" rows="4" ${SPELL} placeholder="Cleaned panels, tightened DC connectors, reset the inverter…" ${dis}>${esc(j.work_done || '')}</textarea>
      ${fin ? `<label for="sdjch">Charge to the customer (₹)</label>${finW && ed ? `<input id="sdjch" type="number" min="0" step="0.01" inputmode="decimal" value="${+j.charge || ''}" placeholder="0 = free (warranty / AMC)">` : `<p>${+j.charge ? esc(inr(j.charge)) : '<span class="mut">No charge</span>'}</p>`}` : ''}</div>`)}
   ${sec(7, 'Customer signature', `<div class="card sdk-sig">
      ${sheet.length ? `<div class="sdk-jsheet"><h4>Paper job sheet</h4><div class="sv-grid">${thumbs('sheet')}</div><small class="mut">The checklist and the customer’s signature are on this sheet.</small></div>` : ''}
      ${sign ? `<div class="sdk-sigimg"><img src="${esc(sdkJobImg(sign.id))}" alt="Customer signature"><small class="mut">Signed · ${esc(sdkUtc(sign.created))}</small></div>${ed ? '<button type="button" class="btn sec sm" id="sdjresign"><i class="i i-pencil"></i> Sign again</button>' : ''}` : ''}
      ${ed ? `<div class="sdk-pad"${sign || sheet.length ? ' hidden' : ''}><canvas id="sdjcv" aria-label="Signature pad: sign with a finger, pen or mouse"></canvas><span class="sdk-padl">Customer signs here</span>
        <div class="sdk-padb"><button type="button" class="btn sec sdk-tap" id="sdjclr">Clear</button><button type="button" class="btn sdk-tap" id="sdjsgn"><i class="i i-check"></i> Save signature</button></div></div>` : !sign && !sheet.length ? '<div class="sv-empty">Not signed.</div>' : ''}
      <label for="sdjsn">Signed by (name)</label><input id="sdjsn" value="${esc(j.sign_name || '')}" placeholder="Customer or the person at the site" ${dis}>
      ${!sign && !sheet.length ? `<label for="sdjns">Could not sign? Say why</label><input id="sdjns" value="${esc(j.no_sign_reason || '')}" placeholder="e.g. Customer away, the tenant was at the site" ${SPELL} ${dis}>` : ''}</div>`)}
   ${sec(8, 'Customer rating', `<div class="card"><div class="sdk-stars" role="radiogroup" aria-label="Rating">${[1, 2, 3, 4, 5].map(n => `<button type="button" role="radio" data-star="${n}" class="${n <= rating ? 'on' : ''}" aria-checked="${n === rating}" aria-label="${n} star${n > 1 ? 's' : ''}" ${rateOk ? '' : 'disabled'}>${SDK_STAR}</button>`).join('')}<span class="mut" id="sdjrt">${rating ? rating + ' of 5' : 'Not rated'}</span></div>
      ${custRated ? `<p class="sdk-rby"><i class="i i-phone"></i> The customer rated it from the phone${j.rated_at ? ' · ' + esc(dshort(dt(j.rated_at))) : ''}</p>` : ''}
      <label for="sdjfb">Comment</label><textarea id="sdjfb" rows="2" ${SPELL} placeholder="What the customer said about the visit" ${rateOk ? '' : 'disabled'}>${esc(j.feedback || '')}</textarea>
      ${ask ? `<div class="sdk-ask"><div><b>Let the customer rate it</b><small class="mut">A link for the phone: 5 stars and a comment. It works for ${+d.rate.days} days after the visit.</small></div>
        <div class="sdk-ask-b"><button type="button" class="btn sec sm" id="sdjrwa"><i class="i i-whatsapp"></i> Send on WhatsApp</button><button type="button" class="btn sec sm" id="sdjrcp"><i class="i i-copy"></i> Copy link</button></div></div>` : ''}</div>`)}
   ${rateEd ? `<div class="sv-bar sdk-jbar"><span class="mut" id="sdjmsg"></span><span class="sp"></span>${d.can_manage ? '<button type="button" class="ib" id="sdjdel" title="Delete job" aria-label="Delete job"><i class="i i-trash"></i></button>' : ''}<button type="button" class="btn sec sdk-tap" id="sdjsave">Save</button>${ed ? '<button type="button" class="btn ok sdk-tap" id="sdjfin"><i class="i i-check"></i> Finish job</button>' : ''}</div>` : ''}`;

  /* what is on the screen now */
  const grab = () => {
    const ck = CK.map((x, i) => ({ item: x.item, state: x.state, note: ($(`[data-ckn="${i}"]`) || {}).value || '' }));
    const rd = {}; $$('[data-rd]').forEach(i => { if (i.value.trim()) rd[i.dataset.rd] = i.value.trim(); });
    const o = { checklist: ck, readings: rd, work_done: $('#sdjwd').value, works: $$('[data-wk]').filter(x => x.checked).map(x => x.dataset.wk), sign_name: $('#sdjsn').value, rating, feedback: $('#sdjfb').value };
    if ($('#sdjns')) o.no_sign_reason = $('#sdjns').value;
    if ($('#sdjch')) o.charge = $('#sdjch').value === '' ? 0 : +$('#sdjch').value;
    return o; };
  const stat = () => { const g = grab(), ans = g.checklist.filter(x => x.state).length, rdn = Object.keys(g.readings).length, ph = files('before').length + files('after').length;
    [[!!j.started_at || done, j.started_at || done ? 'Started' : 'Not started'], [(ans === g.checklist.length && ans > 0) || (!!sheet.length && !ans), sheet.length && !ans ? 'On the paper sheet' : `${ans} of ${g.checklist.length} answered`], [rdn > 0, rdn ? `${rdn} noted` : 'None yet'],
     [files('before').length > 0 && files('after').length > 0, ph ? `${files('before').length} before · ${files('after').length} after` : 'No photos'], [d.spares_used.length > 0, d.spares_used.length ? `${d.spares_used.length} item${d.spares_used.length > 1 ? 's' : ''}` : 'None'],
     [!SVC.jobMissing({ checklist: [{ state: 'OK' }], has_sign: 1, works: g.works, work_done: g.work_done }).length, g.works.length ? g.works.join(', ') : g.work_done.trim() ? 'Written' : 'Required'], [!!sign || !!sheet.length || (g.no_sign_reason || '').trim().length >= 3, sign ? 'Signed' : sheet.length ? 'On the paper sheet' : (g.no_sign_reason || '').trim().length >= 3 ? 'Not signed, reason given' : 'Required'], [rating > 0, rating ? rating + ' of 5' : 'Not rated']]
      .forEach(([ok, text], i) => { const nv = $(`[data-sdjnv="${i + 1}"]`), st = $(`[data-sdjst="${i + 1}"]`); if (nv) { nv.textContent = text; nv.closest('button').classList.toggle('svdn', ok); } if (st) { st.textContent = ok ? (i === 4 && !d.spares_used.length ? 'None' : 'Done') : text; st.closest('.sv-sec').classList.toggle('svdn', ok); } }); };
  stat();
  if (!modOn('svc_spares') && !d.spares_used.length) ['#sdjs5', '[data-sdjgo="5"]'].forEach(q => { const el = $(q); if (el) el.hidden = true; }); /* Spares is switched off (Settings › Modules) */
  $$('[data-sdjgo]').forEach(b => b.onclick = () => { const el = $('#sdjs' + b.dataset.sdjgo); if (el) el.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' }); });
  let dirty = false; const touch = () => { dirty = true; const m = $('#sdjmsg'); if (m) m.textContent = 'Not saved yet'; stat(); };
  $$('#main [data-ckn], #main [data-rd], #sdjwd, #sdjsn, #sdjns, #sdjch, #sdjfb').forEach(i => i.addEventListener('input', touch));
  $$('[data-wk]').forEach(i => i.addEventListener('change', touch));
  $$('[data-ck]').forEach(b => b.onclick = () => { const i = +b.dataset.ck, v = b.dataset.v; CK[i].state = CK[i].state === v ? '' : v;
    $$(`[data-ck="${i}"]`).forEach(x => { const on = CK[i].state === x.dataset.v; x.classList.toggle('on', on); x.setAttribute('aria-pressed', on); }); touch(); });
  if ($('#sdjrwa')) $('#sdjrwa').onclick = () => { if (!String(c.phone || '').replace(/\D/g, '')) return toast('This customer has no phone number', true);
    waLaunch(c.phone, `Dear ${c.name || 'customer'},\n\nThank you for letting us service your solar plant${j.date ? ' on ' + dshort(j.date) : ''}. Please rate our visit here, it takes ten seconds:\n${d.rate.url}\n\nRegards,\n${(ME || {}).name || ''}\n${(d.company || {}).name || ''}`); };
  if ($('#sdjrcp')) $('#sdjrcp').onclick = () => copyText(d.rate.url, 'the rating link');
  $$('[data-star]').forEach(b => b.onclick = () => { const n = +b.dataset.star; rating = rating === n ? 0 : n;
    $$('[data-star]').forEach(x => { x.classList.toggle('on', +x.dataset.star <= rating); x.setAttribute('aria-checked', +x.dataset.star === rating); }); $('#sdjrt').textContent = rating ? rating + ' of 5' : 'Not rated'; touch(); });
  const save = async () => { const g = grab(); await api('service', 'job_update', Object.assign({ id: j.id }, done ? { rating: g.rating, feedback: g.feedback } : g)); dirty = false; const m = $('#sdjmsg'); if (m) m.textContent = 'Saved'; };
  const keep = async () => { if (dirty && rateEd) { try { await save(); } catch (e) { return false; } } return true; }; /* typed values are saved before the page redraws */
  if ($('#sdjsave')) $('#sdjsave').onclick = async e => { const b = e.currentTarget; b.disabled = true; try { await save(); toast('Job saved'); } catch (x) { } b.disabled = false; };
  if ($('#sdjstart')) $('#sdjstart').onclick = async e => { e.currentTarget.disabled = true; if (!await keep()) return redraw(); try { await api('service', 'job_start', { id: j.id }); toast('Job started'); } catch (x) { } redraw(); };
  if ($('#sdjre')) $('#sdjre').onclick = async () => { if (!await ask('Reopen this job?\n\nIt can be changed and finished again; it keeps its report number.')) return; try { await api('service', 'job_reopen', { id: j.id }); } catch (x) { } redraw(); };
  if ($('#sdjdel')) $('#sdjdel').onclick = async () => { if (!await ask('Delete this job?\n\nIt goes to the Recycle bin with its photos, spares used and meter reading.')) return; try { await api('service', 'job_delete', { id: j.id }); toast('Job deleted'); location.hash = '#/service/' + t.id; } catch (x) { } };
  if ($('#sdjrep')) $('#sdjrep').onclick = e => sdkReport(d, e.currentTarget);
  /* photos: several at once, made smaller first (longest side 2000 px, JPEG 0.85 — svShrink, app42.js) */
  $$('[data-sdjup]').forEach(b => b.onclick = () => { const k = b.dataset.sdjup, inp = document.createElement('input'); inp.type = 'file'; inp.multiple = true; inp.accept = 'image/*';
    inp.onchange = async () => { const list = [...inp.files]; if (!list.length) return; const room = (d.max_files || 40) - d.files.length;
      if (list.length > room) { sayBad(room > 0 ? `Only ${room} more photo${room > 1 ? 's' : ''} fit on this job` : 'This job already has the most photos it can keep'); if (room <= 0) return; list.length = room; }
      if (!await keep()) return; b.disabled = true; let n = 0;
      for (const f of list) { b.textContent = `Uploading ${n + 1} of ${list.length}…`; try { const fd = new FormData(); fd.append('job_id', j.id); fd.append('slot', k); fd.append('file', typeof svShrink === 'function' ? await svShrink(f) : f); await api('service', 'upload', fd); n++; } catch (e) { } }
      if (n) toast(n === 1 ? 'Photo added' : `${n} photos added`); redraw(); };
    inp.click(); });
  $$('[data-sdjdel]').forEach(b => b.onclick = async e => { e.preventDefault(); e.stopPropagation(); if (!await ask('Delete this photo? It goes to the Recycle bin.')) return; if (!await keep()) return; try { await api('service', 'file_del', { id: +b.dataset.sdjdel }); } catch (x) { } redraw(); });
  /* spares */
  if ($('#sdjsa')) $('#sdjsa').onclick = async e => { const sp = +$('#sdjsp').value, qty = +$('#sdjsq').value; if (!sp) return sayBad('Choose the spare part'); if (!(qty > 0)) return sayBad('Say how many were used');
    e.currentTarget.disabled = true; if (!await keep()) return redraw();
    try { const r = await api('service', 'spare_use', { job_id: j.id, spare_id: sp, qty }); toast(r.short ? `Added · the stock now shows ${r.stock}: enter the stock that came in on the Spares tab` : 'Spare added', !!r.short); } catch (x) { } redraw(); };
  $$('[data-sdjsx]').forEach(b => b.onclick = async () => { if (!await ask('Take this spare off the job? The stock goes back.')) return; if (!await keep()) return; try { await api('service', 'spare_unuse', { job_id: j.id, id: +b.dataset.sdjsx }); } catch (x) { } redraw(); });
  /* signature */
  let pad = null; const cv = $('#sdjcv');
  const padOn = () => { if (!pad && cv && !cv.closest('[hidden]')) pad = sdkSignPad(cv); };
  padOn();
  if ($('#sdjresign')) $('#sdjresign').onclick = () => { $('.sdk-pad').hidden = false; $('#sdjresign').hidden = true; padOn(); };
  if ($('#sdjclr')) $('#sdjclr').onclick = () => pad && pad.clear();
  if ($('#sdjsgn')) $('#sdjsgn').onclick = async e => { if (!pad || !pad.dirty) return sayBad('Ask the customer to sign in the box first');
    const b = e.currentTarget; b.disabled = true; const blob = await pad.png(); if (!blob) { b.disabled = false; return sayBad('Ask the customer to sign in the box first'); }
    if (!await keep()) { b.disabled = false; return; }
    try { const fd = new FormData(); fd.append('job_id', j.id); fd.append('slot', 'sign'); fd.append('file', new File([blob], 'signature.png', { type: 'image/png' })); await api('service', 'upload', fd); toast('Signature saved'); redraw(); } catch (x) { b.disabled = false; } };
  /* finish */
  if ($('#sdjfin')) $('#sdjfin').onclick = async e => {
    const b = e.currentTarget; /* read before any await: the browser clears currentTarget once the click has been handled */
    if (b.disabled) return; /* a second press while the question is open */
    const g = grab(), miss = SVC.jobMissing({ checklist: g.checklist, work_done: g.work_done, works: g.works, has_sign: !!sign, has_sheet: !!sheet.length, no_sign_reason: g.no_sign_reason });
    if (pad && pad.dirty && !sign) return sayBad('Press Save signature first, or clear the box');
    if (miss.length) { sayBad('Still needed: ' + miss.join(', ')); const k = { Checklist: 2, 'Work done': 6, 'Customer signature': 7 }[miss[0]]; const el = $('#sdjs' + k); if (el) el.scrollIntoView({ block: 'start' }); return; }
    b.disabled = true;
    if (!await ask(`Finish this job?\n\nThe service report is made and kept on ${c.name || 'the customer'}’s Documents.`)) { b.disabled = false; return; }
    let r; try { r = await api('service', 'job_finish', Object.assign({ id: j.id }, g)); } catch (x) { b.disabled = false; return; }
    dirty = false; toast(`Job finished · ${r.report_no}${r.ticket_status === 'Resolved' ? ' · ticket resolved' : ''}`);
    let d2; try { d2 = await api('service', 'job_get', undefined, '&id=' + (+j.id)); } catch (x) { return redraw(); }
    if (nav !== ROUTE_N) return;
    redraw(); sdkReport(d2, null);
  };
  /* Finish from the paper sheet: what is typed on the card is saved first and goes into the window */
  if ($('#sdjpaper')) $('#sdjpaper').onclick = async () => { if (!await keep()) return;
    sdkPaperFinish(d, Object.assign({}, j, grab()), keep, async fin => { if (!fin) return redraw(); dirty = false;
      let d2; try { d2 = await api('service', 'job_get', undefined, '&id=' + (+j.id)); } catch (x) { return redraw(); }
      if (nav !== ROUTE_N) return; redraw(); sdkReport(d2, null); }); };
  /* leaving with unsaved typing: save it on the way out */
  const leave = () => { window.removeEventListener('hashchange', leave); if (pad) pad.stop(); if (dirty && rateEd) save().catch(() => { }); };
  window.addEventListener('hashchange', leave);
}

// ---------- the service report (PDF) ----------
const SDK_REP_CSS = '.sdk-rph{display:flex;flex-wrap:wrap;gap:6px;margin:2px 0 8px}.sdk-rph img{width:112px;height:84px;object-fit:cover;border:1px solid #d1d1d6;border-radius:4px}'
  + '.sdk-rsg img{display:block;max-height:58px;max-width:200px;margin:0 auto 4px}.sdk-rk{font-size:10.5px;color:#6e6e73;font-weight:600;margin:8px 0 2px}.sdk-ok{color:#1e7a37;font-weight:600}.sdk-is{color:#c4271f;font-weight:600}'
  + '.sdk-rrd{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:2px 14px}.sdk-rrd div{display:flex;gap:6px}.sdk-rrd span{color:#6e6e73}';
function sdkReportHtml(d) {
  const j = d.job, t = d.ticket, c = d.customer || {}, p = d.plant || {}, co = d.company || {}, R = j.readings || {};
  const rows = (j.checklist || []).filter(x => x.item);
  const inv = (p.inverters || []).filter(x => x.make || x.serial).map(x => [x.make, x.serial && 'S/N ' + x.serial].filter(Boolean).join(' ')).join(', ') || [p.inverter_make, p.inverter_capacity && p.inverter_capacity + ' kW'].filter(Boolean).join(' ');
  const ph = k => d.files.filter(f => f.slot === k).slice(0, 4);
  const sign = d.files.filter(f => f.slot === 'sign').slice(-1)[0], sheets = d.files.filter(f => f.slot === 'sheet');
  const paper = sheets.length > 0 && !rows.some(x => x.state); /* finished from the paper sheet: its photo is the next page(s) */
  const meta = [['Report no.', j.report_no || 'Draft'], ['Date', j.done_at ? sdkUtc(j.done_at).replace(/,.*$/, '') : dshort(today())], ['Ticket', [t.no, t.category].filter(Boolean).join(' · ')],
    ['Visit', j.type], ['Technician', j.assigned_name || j.technician || ''], ['Time on site', paper ? '' : [j.started_at && sdkUtc(j.started_at), j.done_at && sdkUtc(j.done_at).replace(/^.*, /, '')].filter(Boolean).join(' – ')]];
  const rd = SDK_READ.filter(([k]) => R[k]).map(([k, l]) => `<div><span>${esc(l)}:</span><b>${esc(R[k])}</b></div>`).join('');
  const stateHtml = s => s === 'OK' ? '<span class="sdk-ok">OK</span>' : s === 'Issue' ? '<span class="sdk-is">Issue</span>' : s === 'NA' ? 'N/A' : '—';
  return `<div class="doc">
   <div class="dhead">${coBlock(co)}<h1>SERVICE REPORT</h1></div>
   <div class="dmeta">${meta.filter(x => x[1]).map(([k, v]) => `<div><span>${esc(k)}</span><b>${esc(v)}</b></div>`).join('')}</div>
   <div class="dbs"><div class="dbox"><h4>Customer</h4><b>${esc(c.name || '')}</b><div>${esc([c.address, c.district, c.pincode].filter(Boolean).join(', '))}</div><div>${esc([c.phone, c.consumer_no && 'Consumer no. ' + c.consumer_no].filter(Boolean).join(' · '))}</div></div>
    <div class="dbox"><h4>Plant</h4><div>${esc([p.capacity && p.capacity + ' kW', p.system_type].filter(Boolean).join(' · ') || '—')}</div><div>${esc([p.panel_make, p.panel_wattage && p.panel_wattage + ' W', p.panel_count && '× ' + p.panel_count].filter(Boolean).join(' '))}</div><div>${esc(inv ? 'Inverter: ' + inv : '')}</div></div></div>
   ${t.title || t.details ? `<div class="dbox"><h4>Complaint</h4>${esc(t.title || '')}${t.details ? `<div class="dsmall">${esc(t.details)}</div>` : ''}</div>` : ''}
   ${paper ? `<div class="dbox"><h4>Checklist and signature</h4>Filled in at the site and signed on the paper job sheet: page${sheets.length > 1 ? `s 2–${sheets.length + 1}` : ' 2'} of this report.</div>` : ''}
   ${rows.length && !paper ? `<table class="dt"><thead><tr><th>#</th><th>Checked</th><th>Result</th><th>Note</th></tr></thead><tbody>${rows.map((x, i) => `<tr><td>${i + 1}</td><td>${esc(x.item)}</td><td>${stateHtml(x.state)}</td><td>${esc(x.note || '')}</td></tr>`).join('')}</tbody></table>` : ''}
   ${rd ? `<div class="dbox"><h4>Readings</h4><div class="sdk-rrd">${rd}</div></div>` : ''}
   <div class="dbox"><h4>Work done</h4>${(j.works || []).length ? `<div><b>${esc(j.works.join(' · '))}</b></div>` : ''}<div class="dsmall">${esc(j.work_done || '')}</div></div>
   ${d.spares_used.length ? `<table class="dt"><thead><tr><th>Spare part used</th><th class="r">Qty</th></tr></thead><tbody>${d.spares_used.map(u => `<tr><td>${esc(u.name || '')}</td><td class="r">${esc(String(+u.qty))} ${esc(u.unit || '')}</td></tr>`).join('')}</tbody></table>` : ''}
   ${ph('before').length ? `<div class="sdk-rk">BEFORE</div><div class="sdk-rph">${ph('before').map(f => `<img src="${esc(sdkJobImg(f.id))}" alt="">`).join('')}</div>` : ''}
   ${ph('after').length ? `<div class="sdk-rk">AFTER</div><div class="sdk-rph">${ph('after').map(f => `<img src="${esc(sdkJobImg(f.id))}" alt="">`).join('')}</div>` : ''}
   ${j.rating || j.feedback ? `<div class="dbox"><h4>Customer rating</h4>${j.rating ? `<b>${+j.rating} of 5</b>` : ''}${j.feedback ? `<div class="dsmall">${esc(j.feedback)}</div>` : ''}</div>` : ''}
   ${sdkRepCharge(d)}
   <div class="dsig"><div>${esc(j.assigned_name || j.technician || '')}<br>Technician, ${esc(co.name || '')}</div>
    <div class="sdk-rsg">${sign ? `<img src="${esc(sdkJobImg(sign.id))}" alt="">` : paper ? '<small>Signed on the paper job sheet</small><br>' : j.no_sign_reason ? `<small>Not signed: ${esc(j.no_sign_reason)}</small><br>` : ''}${esc(j.sign_name || '')}${j.sign_name ? '<br>' : ''}Customer signature</div></div>
  </div>`;
}
/* the charge on the report only for someone who may see money (the server sends it only then) */
const sdkRepCharge = d => d.fin && +d.job.charge ? `<div class="dbox"><h4>Charge</h4><b>${esc(inr(d.job.charge))}</b></div>` : '';
/* make the PDF, keep it on the customer's Documents, then offer Download / Share on WhatsApp / Print */
async function sdkReport(d, btn) {
  const j = d.job, c = d.customer || {}, name = (typeof acFileName === 'function' ? acFileName('Service report', j.report_no, c.name) : `Service report ${j.report_no || ''}.pdf`);
  const html = sdkReportHtml(d);
  if (btn) btn.disabled = true;
  const sheets = d.files.filter(f => f.slot === 'sheet').map(f => f.id), paper = sheets.length > 0 && !(j.checklist || []).some(x => x && x.state);
  let file = null; try { file = paper ? await sdkPdfPlusPhotos(html, DOC_CSS + SDK_REP_CSS, name, sheets, `Paper job sheet · ${j.report_no || ''} · ${c.name || ''}`) : await acPdfFromHtml(html, DOC_CSS + SDK_REP_CSS, name); } catch (e) { toast('The PDF could not be made: ' + (e.message || e), true); } finally { if (btn) btn.disabled = false; }
  let kept = null; if (file && j.report_no) kept = await docKeep(c.id, 'service:' + j.id, 'Service report ' + j.report_no, name, file);
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-file"></i></span><div><h2>Service report ${esc(j.report_no || '')}</h2><small>${esc(c.name || '')}${kept ? ' · kept on the customer’s Documents' : ''}</small></div><button class="lvx" id="sdrx" type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb sdk-repb">${file ? '' : '<p class="over">The PDF could not be made. You can still print the report.</p>'}
    <button type="button" class="btn sdk-tap" id="sdrdl" ${file ? '' : 'disabled'}><i class="i i-download"></i> Download PDF</button>
    <button type="button" class="btn sec sdk-tap" id="sdrwa" ${file ? '' : 'disabled'}><i class="i i-whatsapp"></i> Share on WhatsApp</button>
    <button type="button" class="btn sec sdk-tap" id="sdrpr"><i class="i i-file"></i> Print</button></div></div>`);
  m.classList.add('lvmod');
  $('#sdrx', m).onclick = () => m.remove();
  $('#sdrdl', m).onclick = () => acDownload(file);
  $('#sdrwa', m).onclick = () => { const phone = String(c.phone || '').trim(); if (!phone.replace(/\D/g, '')) return toast('This customer has no phone number', true);
    const rate = d.rate && d.rate.open && j.rating_by !== 'customer' ? `\n\nHow was our visit? Please rate it here: ${d.rate.url}` : '';
    const text = `Dear ${c.name || 'customer'},\n\nThank you for your time. Please find attached the service report ${j.report_no || ''} for the ${j.type || 'service'} visit to your solar plant.${rate}\n\nRegards,\n${(ME || {}).name || ''}\n${(d.company || {}).name || ''}`;
    acWaFile(file, phone, text, null); };
  /* with the paper sheet the PDF has more than one page: print that */
  $('#sdrpr', m).onclick = () => { if (paper && file) { const u = URL.createObjectURL(file); window.open(u, '_blank', 'noopener'); setTimeout(() => URL.revokeObjectURL(u), 120000); return; }
    printDoc('Service report ' + (j.report_no || ''), `<style>${SDK_REP_CSS}</style>${html}`, true); };
}
/* the report page, then each photo on a page of its own (fitted, with a small caption): the paper job sheet after the service report */
async function sdkPdfPlusPhotos(html, css, name, ids, caption) {
  await qpLibs();
  const W = 595.28, H = 841.89, pdf = new window.jspdf.jsPDF({ unit: 'pt', format: 'a4', orientation: 'portrait', compress: true });
  const host = document.createElement('div'); host.className = 'acx-pdf'; host.setAttribute('aria-hidden', 'true');
  host.style.cssText = 'position:absolute;left:-12000px;top:0;width:794px;background:#fff;pointer-events:none';
  host.innerHTML = `<style>${acScope(css, '.acx-pdf')}</style>${html}`; document.body.appendChild(host);
  try {
    const el = host.querySelector('.doc') || host.lastElementChild;
    Object.assign(el.style, { width: '794px', maxWidth: '794px', margin: '0', boxSizing: 'border-box', boxShadow: 'none', borderRadius: '0' });
    await Promise.all([...host.querySelectorAll('img')].map(i => i.complete && i.naturalWidth ? 0 : i.decode().catch(() => 0)));
    const cv = await window.html2canvas(el, { scale: 2, backgroundColor: '#fff', logging: false, useCORS: false });
    let w = W, h = cv.height * W / cv.width; if (h > H) { w = W * H / h; h = H; }
    pdf.addImage(qpJpeg(cv), 'JPEG', (W - w) / 2, 0, w, h); cv.width = cv.height = 0;
  } finally { host.remove(); }
  for (let i = 0; i < ids.length; i++) {
    const img = new Image(); img.src = sdkJobImg(ids[i]); await img.decode();
    const k = Math.min(1, 2000 / Math.max(img.naturalWidth, img.naturalHeight)), cv = document.createElement('canvas');
    cv.width = Math.round(img.naturalWidth * k); cv.height = Math.round(img.naturalHeight * k);
    const g = cv.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, cv.width, cv.height); g.drawImage(img, 0, 0, cv.width, cv.height);
    const mw = W - 48, mh = H - 72; let w = mw, h = cv.height * mw / cv.width; if (h > mh) { w = w * mh / h; h = mh; }
    pdf.addPage('a4', 'portrait'); pdf.addImage(qpJpeg(cv), 'JPEG', (W - w) / 2, 30, w, h); cv.width = cv.height = 0;
    pdf.setFont('helvetica', 'normal'); pdf.setFontSize(8); pdf.setTextColor('#6e6e73');
    pdf.text(acPdfTxt(`${caption}${ids.length > 1 ? ` · page ${i + 1} of ${ids.length}` : ''}`), 24, H - 20);
  }
  pdf.setProperties({ title: String(name || '').replace(/\.pdf$/i, '') });
  return new File([pdf.output('blob')], name || 'Document.pdf', { type: 'application/pdf' });
}

/* Finish from the paper sheet (owner 2026-12-12, "build 3"): the technician filled in the printed job sheet at the site and the customer
   signed it. Its photo (a page or more) stands for the checklist and the signature: add the photo, tick the work, the day it was done,
   the meter reading and the charge if any, and finish. The report gets the sheet as its next pages. jj = the job with what the card shows. */
function sdkPaperFinish(d, jj, keep, after) {
  const j = jj, c = d.customer || {}, t0 = today(), sheets = d.files.filter(f => f.slot === 'sheet').map(f => f.id);
  const RD = Object.assign({}, j.readings || {}), finW = !!d.fin && !!d.fin_write, day0 = j.date && j.date <= t0 ? j.date : t0;
  const min = (() => { const x = new Date(t0 + 'T12:00:00'); x.setDate(x.getDate() - 90); return x.toISOString().slice(0, 10); })();
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-file"></i></span><div><h2>Finish from paper sheet</h2><small>${esc(j.type || 'Visit')} · ${esc(c.name || '')}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div><label>Photo of the filled job sheet <em>*</em></label>
     <p class="mut u-fs13 sdp-hint">With the customer’s signature on it. The checklist and the signature on the paper count, so they need not be typed again.</p>
     <div class="sdp-ph" id="sdpph"></div></div>
    <div class="two"><div><label for="sdpon">Visit done on</label><input type="date" id="sdpon" value="${day0}" min="${min}" max="${t0}"></div>
     <div><label for="sdpkwh">Generation meter (kWh) <span class="mut u-fw400">· optional</span></label><input id="sdpkwh" inputmode="decimal" value="${esc(RD.gen_kwh || '')}" placeholder="From the sheet"></div></div>
    <div><label>Work done</label><div class="sdk-wks">${SVC.WORKS.map(w => `<label class="sdk-wk"><input type="checkbox" data-pwk="${esc(w)}" ${(j.works || []).includes(w) ? 'checked' : ''}><span>${esc(w)}</span></label>`).join('')}</div>
     <label for="sdpwd">What was done <span class="mut u-fw400">· needed for Other issue</span></label><textarea id="sdpwd" rows="3" ${SPELL} placeholder="As written on the sheet">${esc(j.work_done || '')}</textarea></div>
    <div class="two">${finW ? `<div><label for="sdpch">Charge to the customer (₹)</label><input id="sdpch" type="number" min="0" step="0.01" inputmode="decimal" value="${+j.charge || ''}" placeholder="0 = free"></div>` : ''}
     <div><label for="sdpsn">Signed by <span class="mut u-fw400">· optional</span></label><input id="sdpsn" value="${esc(j.sign_name || '')}" placeholder="The name on the sheet"></div></div>
   </div>
   <div class="lvf"><button class="btn sec" data-x type="button">Cancel</button><button class="btn ok" id="sdpgo" type="button"><i class="i i-check"></i> Finish job</button></div></div>`);
  m.classList.add('lvmod');
  let changed = false; /* photos added or deleted: the card shows them when the window closes */
  $$('[data-x]', m).forEach(x => x.onclick = () => { m.remove(); if (changed) after(false); });
  const add = () => { const inp = document.createElement('input'); inp.type = 'file'; inp.accept = 'image/*'; inp.multiple = true;
    inp.onchange = async () => { const list = [...inp.files]; if (!list.length) return; if (!await keep()) return;
      const b = $('#sdpadd', m); b.disabled = true; let n = 0;
      for (const f of list) { $('b', b).textContent = `Uploading ${++n} of ${list.length}…`;
        try { const fd = new FormData(); fd.append('job_id', j.id); fd.append('slot', 'sheet'); fd.append('file', typeof svShrink === 'function' ? await svShrink(f) : f); const r = await api('service', 'upload', fd); sheets.push(+r.id); changed = true; } catch (e) { } }
      draw(); };
    inp.click(); };
  const draw = () => {
    $('#sdpph', m).innerHTML = sheets.map(id => `<div class="sv-ph"><a href="${esc(sdkJobImg(id))}" target="_blank" rel="noopener"><img src="${esc(sdkJobImg(id))}" alt="Job sheet photo"></a><button type="button" class="sv-del" data-pdel="${+id}" title="Delete" aria-label="Delete this photo"><i class="i i-x"></i></button></div>`).join('')
      + `<button type="button" class="sv-drop sdk-drop sdp-add" id="sdpadd"><i class="i i-upload"></i><b>${sheets.length ? 'Add another page' : 'Take a photo of the sheet'}</b><span>${sheets.length ? `${sheets.length} page${sheets.length > 1 ? 's' : ''} added` : 'Flat, in good light, the whole sheet in the photo'}</span></button>`;
    $('#sdpadd', m).onclick = add;
    $$('[data-pdel]', m).forEach(b => b.onclick = async () => { if (!await ask('Delete this photo? It goes to the Recycle bin.')) return;
      try { await api('service', 'file_del', { id: +b.dataset.pdel }); sheets.splice(sheets.indexOf(+b.dataset.pdel), 1); changed = true; draw(); } catch (e) { } }); };
  draw();
  $('#sdpgo', m).onclick = async () => {
    if (!sheets.length) return sayBad('Take a photo of the filled job sheet first');
    const works = $$('[data-pwk]', m).filter(x => x.checked).map(x => x.dataset.pwk), wd = $('#sdpwd', m).value;
    if (SVC.jobMissing({ has_sheet: 1, works, work_done: wd }).length) return sayBad(works.includes('Other issue') ? 'Say what the other issue was' : 'Tick the work done');
    const on = $('#sdpon', m).value; if (!on || on > t0 || on < min) return sayBad('Pick the day the visit was done');
    const kwh = $('#sdpkwh', m).value.trim().replace(/,/g, ''); if (kwh && !(+kwh >= 0)) return sayBad('The generation meter reading must be a number of kWh');
    const rd = Object.assign({}, RD); if (kwh) rd.gen_kwh = kwh; else delete rd.gen_kwh;
    const o = { id: j.id, paper: 1, done_on: on, works, work_done: wd, readings: rd, sign_name: $('#sdpsn', m).value };
    if ($('#sdpch', m)) o.charge = $('#sdpch', m).value === '' ? 0 : +$('#sdpch', m).value;
    const b = $('#sdpgo', m); b.disabled = true;
    let r; try { r = await api('service', 'job_finish', o); } catch (e) { b.disabled = false; return; }
    m.remove(); toast(`Job finished · ${r.report_no}${r.ticket_status === 'Resolved' ? ' · ticket resolved' : ''}`); after(true);
  };
}

// ---------- the job sheet (owner 2026-12-12: Tickets list › Actions › "View / Print job sheet") ----------
/* One A4 page the technician takes to the site and fills in by hand: the visit, customer, plant, plan (Free / Chargeable only),
   complaint, the work to tick, the checklist (OK / Issue / N/A), readings, what was done, spares, time, charge, rating, signatures.
   service/job_sheet gives the data; the document window (sdkDocWin) shows it with PDF, WhatsApp and Print. */
const SDK_JS_CSS = '.djs .jsx-bx{display:inline-block;width:11px;height:11px;border:1.3px solid #3a3a3c;border-radius:2px;vertical-align:-1px;margin-right:5px}'
  + '.djs .jsx-tk{display:flex;flex-wrap:wrap;gap:6px 26px;font-weight:600}.djs .jsx-c{text-align:center;width:44px}.djs .jsx-c .jsx-bx{margin:0}'
  + '.djs .jsx-ln{border-bottom:1px solid #8e8e93;height:22px}.djs .jsx-rd{display:grid;grid-template-columns:1fr 1fr;gap:4px 18px}.djs .jsx-rd div{display:flex;align-items:flex-end;gap:6px;min-height:22px}'
  + '.djs .jsx-rd span{white-space:nowrap;color:#3a3a3c}.djs .jsx-rd i{flex:1;border-bottom:1px solid #8e8e93;height:15px}.djs .jsx-row{display:flex;flex-wrap:wrap;gap:6px 22px;align-items:flex-end}'
  + '.djs .jsx-row>div{display:flex;align-items:flex-end;gap:6px}.djs .jsx-row i{display:inline-block;width:90px;border-bottom:1px solid #8e8e93;height:15px}.djs .jsx-rt b{display:inline-block;width:20px;height:20px;border:1.3px solid #3a3a3c;border-radius:50%;text-align:center;line-height:18px;font-weight:600;margin-left:3px}'
  + '.djs .dt td{height:21px}.djs .jsx-pl{font-weight:600}.djs .jsx-mut{color:#6e6e73}'
  + '.djs .jsx-h{margin:2px 0 10px}.djs .jsx-h h4{margin:0 0 2px;font-size:11px;color:#6e6e73;font-weight:600}.djs .jsx-h .dt{margin:0}.djs .jsx-h .dt td{height:auto;font-size:10.5px}'
  + '.djs .jsx-h .jsx-d{white-space:nowrap;width:78px}.djs .jsx-h .jsx-v{width:136px}.djs .jsx-h .jsx-t{width:96px}.djs .jsx-h .jsx-r{white-space:nowrap;width:70px}.djs .jsx-h small{color:#6e6e73}';
/* the earlier finished visits, newest first: when, what, the work done, who, the report */
function sdkJobSheetHist(h) {
  const rs = (h && h.rows) || [], more = ((h && h.total) || 0) - rs.length;
  if (!rs.length) return '<div class="jsx-h"><h4>Service history</h4><div class="dsmall">No earlier visits.</div></div>';
  const done = r => { const w = [(r.works || []).join(', '), r.work_done].filter(Boolean).join(' — '); return w.length > 140 ? w.slice(0, 139) + '…' : w; };
  return `<div class="jsx-h"><h4>Service history · ${h.total} visit${h.total === 1 ? '' : 's'} done${more > 0 ? ` · latest ${rs.length}` : ''}</h4>
   <table class="dt"><thead><tr><th class="jsx-d">Date</th><th class="jsx-v">Visit</th><th>Work done</th><th class="jsx-t">Technician</th><th class="jsx-r">Report</th></tr></thead>
    <tbody>${rs.map(r => `<tr><td class="jsx-d">${esc(r.date ? fdt(r.date) : '—')}</td><td class="jsx-v">${esc(r.type || 'Visit')}${r.ticket_title && r.ticket_title !== r.type ? `<br><small>${esc(r.ticket_title)}</small>` : ''}</td>
     <td>${esc(done(r) || '—')}</td><td class="jsx-t">${esc(r.technician || '—')}</td><td class="jsx-r">${esc(r.report_no || r.ticket_no || '—')}</td></tr>`).join('')}</tbody></table></div>`;
}
function sdkJobSheetHtml(d) {
  const t = d.ticket || {}, j = d.job || {}, c = d.customer || {}, p = d.plant || {}, pl = d.plan, co = d.company || {};
  const date = j.date || t.visit_date;
  const inv = (p.inverters || []).filter(x => x.make || x.serial).map(x => [x.make, x.serial && 'S/N ' + x.serial].filter(Boolean).join(' ')).join(', ') || [p.inverter_make, p.inverter_capacity && p.inverter_capacity + ' kW'].filter(Boolean).join(' ');
  const meta = [['Ticket', [t.no, t.category].filter(Boolean).join(' · ')], ['Visit', j.type || t.title || 'Service visit'], ['Visit date', date ? fdt(date) : ''], ['Technician', d.tech || ''],
    ['Priority', t.priority || ''], ['Printed', fdt(d.today || today())]];
  const box = '<span class="jsx-bx"></span>', lines = n => Array.from({ length: n }, () => '<div class="jsx-ln"></div>').join('');
  const war = p.warranty === 'in' ? 'In warranty' : p.warranty === 'out' ? 'Out of warranty' : '';
  return `<style>${SDK_JS_CSS}</style>
   <div class="dhead">${coBlock(co)}<h1>JOB SHEET</h1></div>
   <div class="dmeta">${meta.map(([k, v]) => `<div><span>${esc(k)}</span><b>${v ? esc(v) : '<span class="jsx-mut">____________</span>'}</b></div>`).join('')}</div>
   <div class="dbs"><div class="dbox"><h4>Customer</h4><b>${esc(c.name || '')}</b><div>${esc([c.address, c.district, c.pincode].filter(Boolean).join(', '))}</div>${c.landmark ? `<div>Landmark: ${esc(c.landmark)}</div>` : ''}
     <div>${esc([c.phone, c.alt_phone].filter(Boolean).join(' / '))}</div>${c.consumer_no ? `<div>Consumer no. ${esc(c.consumer_no)}</div>` : ''}</div>
    <div class="dbox"><h4>Plant</h4><div>${esc([p.capacity && p.capacity + ' kW', p.system_type].filter(Boolean).join(' · ') || '—')}</div>
     <div>${esc([p.panel_make, p.panel_wattage && p.panel_wattage + ' W', +p.panel_count ? '× ' + p.panel_count : ''].filter(Boolean).join(' '))}</div>${inv ? `<div>Inverter: ${esc(inv)}</div>` : ''}
     <div>${esc([p.dcr_date && 'DCR ' + fdt(p.dcr_date), war].filter(Boolean).join(' · '))}</div>
     ${pl ? `<div class="jsx-pl">Plan: ${esc(pl.name)} · ${esc(pl.charge)}${pl.end ? ` · till ${esc(fdt(pl.end))}` : ''}</div>` : ''}</div></div>
   <div class="dbox"><h4>Complaint / job</h4>${esc(t.title || '')}${t.details ? `<div class="dsmall">${esc(t.details)}</div>` : ''}${j.notes ? `<div class="dsmall"><b>Notes:</b> ${esc(j.notes)}</div>` : ''}
    ${pl && pl.includes ? `<div class="dsmall">Plan includes: ${esc(pl.includes)}</div>` : ''}</div>
   ${sdkJobSheetHist(d.history)}
   <div class="dbox"><h4>Work done · tick</h4><div class="jsx-tk">${(d.works || []).map(w => `<span>${box}${esc(w)}</span>`).join('')}</div></div>
   <table class="dt"><thead><tr><th>#</th><th>Check</th><th class="jsx-c">OK</th><th class="jsx-c">Issue</th><th class="jsx-c">N/A</th><th>Note</th></tr></thead>
    <tbody>${(d.checklist || []).map((x, i) => `<tr><td>${i + 1}</td><td>${esc(x)}</td><td class="jsx-c">${box}</td><td class="jsx-c">${box}</td><td class="jsx-c">${box}</td><td></td></tr>`).join('')}</tbody></table>
   <div class="dbox"><h4>Readings</h4><div class="jsx-rd">${SDK_READ.map(([, l]) => `<div><span>${esc(l)}</span><i></i></div>`).join('')}</div></div>
   <div class="dbox"><h4>What was done / remarks</h4>${lines(3)}</div>
   <table class="dt"><thead><tr><th>Spare part used</th><th class="jsx-c">Qty</th></tr></thead><tbody>${'<tr><td></td><td></td></tr>'.repeat(3)}</tbody></table>
   <div class="dbox"><div class="jsx-row"><div>Time in <i></i></div><div>Time out <i></i></div>
    <div>${box}Free</div><div>${box}Charge ₹ <i></i></div><div class="jsx-rt">Customer rating ${[1, 2, 3, 4, 5].map(n => `<b>${n}</b>`).join('')}</div></div></div>
   <div class="dsig"><div>${esc(d.tech || '')}<br>Technician signature</div><div>Customer name and signature</div></div>`;
}
/* Tickets list › tick › Job sheets: one A4 page per ticket in one PDF (Download, Share on WhatsApp, Open to print) */
async function sdkJobSheets(ids) {
  if (!ids.length) return;
  let d; try { d = await api('service', 'job_sheet', undefined, '&ids=' + ids.slice(0, 60).join(',')); } catch (e) { return; }
  if (!d.sheets.length) return toast('No job sheets to make', true);
  toast(`Making ${d.sheets.length} job sheet${d.sheets.length === 1 ? '' : 's'}…`);
  await qpLibs();
  const W = 595.28, H = 841.89, pdf = new window.jspdf.jsPDF({ unit: 'pt', format: 'a4', orientation: 'portrait', compress: true });
  const host = document.createElement('div'); host.className = 'acx-pdf'; host.setAttribute('aria-hidden', 'true');
  host.style.cssText = 'position:absolute;left:-12000px;top:0;width:794px;background:#fff;pointer-events:none'; document.body.appendChild(host);
  try {
    for (let i = 0; i < d.sheets.length; i++) {
      host.innerHTML = `<style>${acScope(DOC_CSS, '.acx-pdf')}</style><div class="doc djs">${sdkJobSheetHtml(Object.assign({}, d.sheets[i], { checklist: d.checklist, works: d.works, today: d.today, company: d.company }))}</div>`;
      const el = host.querySelector('.doc'); Object.assign(el.style, { width: '794px', maxWidth: '794px', margin: '0', boxSizing: 'border-box', boxShadow: 'none', borderRadius: '0' });
      await Promise.all([...host.querySelectorAll('img')].map(x => x.complete && x.naturalWidth ? 0 : x.decode().catch(() => 0)));
      const cv = await window.html2canvas(el, { scale: 2, backgroundColor: '#fff', logging: false, useCORS: false });
      let w = W, h = cv.height * W / cv.width; if (h > H) { w = W * H / h; h = H; }
      if (i) pdf.addPage('a4', 'portrait');
      pdf.addImage(qpJpeg(cv), 'JPEG', (W - w) / 2, 0, w, h); cv.width = cv.height = 0;
    }
  } catch (e) { return toast('The PDF could not be made: ' + (e.message || e), true); } finally { host.remove(); }
  const n = d.sheets.length, name = acFileName('Job sheets', fdt(d.today || today()), `${n} tickets`);
  pdf.setProperties({ title: name.replace(/\.pdf$/i, ''), subject: 'Job sheets to fill in at the site' });
  const file = new File([pdf.output('blob')], name, { type: 'application/pdf' });
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-file"></i></span><div><h2>Job sheets</h2><small>${n} ticket${n === 1 ? '' : 's'} · one page each${ids.length > n ? ` · ${ids.length - n} could not be made` : ''}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb sdk-repb">
    <button type="button" class="btn sdk-tap" id="sdjsdl"><i class="i i-download"></i> Download PDF</button>
    <button type="button" class="btn sec sdk-tap" id="sdjswa"><i class="i i-whatsapp"></i> Share on WhatsApp</button>
    <button type="button" class="btn sec sdk-tap" id="sdjsop"><i class="i i-file"></i> Open to print</button></div></div>`);
  m.classList.add('lvmod');
  $$('[data-x]', m).forEach(x => x.onclick = () => m.remove());
  $('#sdjsdl', m).onclick = () => acDownload(file);
  $('#sdjswa', m).onclick = () => acWaFile(file, '', `Job sheets · ${n} ticket${n === 1 ? '' : 's'} · ${d.sheets.map(x => x.ticket.no).slice(0, 10).join(', ')}`, null);
  $('#sdjsop', m).onclick = () => { const u = URL.createObjectURL(file); window.open(u, '_blank', 'noopener'); setTimeout(() => URL.revokeObjectURL(u), 120000); };
}
async function sdkJobSheet(ticketId) {
  let d; try { d = await api('service', 'job_sheet', undefined, '&id=' + (+ticketId)); } catch (e) { return; }
  const t = d.ticket || {}, c = d.customer || {}, make = () => sdkJobSheetHtml(d);
  make.co = d.company || {}; make.noSeal = true; make.fit = true;
  sdkDocWin(`Job sheet ${t.no || ''} — ${c.name || ''}`, 'djs', make, acFileName('Job sheet', t.no, c.name), false,
    `Job sheet ${t.no || ''} · ${c.name || ''}${c.phone ? ' · ' + c.phone : ''}${(d.job || {}).date || t.visit_date ? ' · visit ' + dshort((d.job || {}).date || t.visit_date) : ''}`);
}

// ---------- the technician's visit list PDF (owner 2026-12-12: "PDF for technician", picked "Day's visit list") ----------
/* service/visit_list -> SVC.visitLayout (assets/app55.js, tested) -> jsPDF text, so phone numbers and the map link can be tapped.
   From My jobs: a technician makes their own; a manager also anyone's, or everyone's. Download / Share on WhatsApp / Open. */
async function sdkVisitPdf(d) {
  await qpLibs();
  const pdf = new window.jspdf.jsPDF({ unit: 'mm', format: 'a4', orientation: 'portrait', compress: true });
  const font = (s, b) => { pdf.setFont('helvetica', b ? 'bold' : 'normal'); pdf.setFontSize(s); };
  const now = new Date(), made = `${fdt(today())}, ${now.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' })}`;
  const L = SVC.visitLayout(Object.assign({}, d, { made,
    wrap: (t, w, s) => { font(s); return pdf.splitTextToSize(acPdfTxt(t), w); },
    measure: (t, s, b) => { font(s, b); return pdf.getTextWidth(acPdfTxt(t)); } }));
  L.pages.forEach((pg, i) => {
    if (i) pdf.addPage();
    pg.ops.forEach(o => {
      if (o.t === 'text') { font(o.s, o.b); pdf.setTextColor(o.c || '#1d1d1f'); pdf.text(acPdfTxt(o.txt), o.x, o.y, o.a === 'r' ? { align: 'right' } : {}); }
      else if (o.t === 'line') { pdf.setDrawColor(o.w >= 0.5 ? '#1d1d1f' : o.w >= 0.3 ? '#8e8e93' : '#c7c7cc'); pdf.setLineWidth(o.w); pdf.line(o.x1, o.y1, o.x2, o.y2); }
      else if (o.t === 'box') { pdf.setDrawColor('#555555'); pdf.setLineWidth(0.3); pdf.rect(o.x, o.y, o.w, o.h, 'S'); }
      else if (o.t === 'link' && typeof pdf.link === 'function') pdf.link(o.x, o.y, o.w, o.h, { url: o.url });
    });
  });
  const name = acFileName('Visit list', d.tech, SVC.vlRange(d.from, d.to).replace(/^\w{3} /, '').replace(/ to \w{3} /, ' to '));
  pdf.setProperties({ title: name.replace(/\.pdf$/i, ''), subject: 'Visit list for the technician' });
  return new File([pdf.output('blob')], name, { type: 'application/pdf' });
}

/* pre = 'YYYY-MM-DD': that day picked and the list made at once (the tap on the visit reminder) */
async function sdkVisitList(boot, pre) {
  const mg = !!boot.can_manage, t0 = today(), add = n => { const x = new Date(t0 + 'T12:00:00'); x.setDate(x.getDate() + n); return x.toISOString().slice(0, 10); };
  const DAYS = [['today', 'Today', SVC.vlDate(t0)], ['tomorrow', 'Tomorrow', SVC.vlDate(add(1))], ['week', 'Next 7 days', 'Till ' + SVC.vlDate(add(6))], ['day', 'Another day', 'Pick the date']];
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-file"></i></span><div><h2>Visit list PDF</h2><small>For the technician to take on the visits</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    ${mg ? `<label for="sdvwho">Whose visits</label><select id="sdvwho"><option value="me">My visits</option><option value="all">Everyone’s visits</option>${(boot.users || []).filter(u => u.id != ME.id).map(u => `<option value="${+u.id}">${esc(u.name)}</option>`).join('')}</select>` : ''}
    <label>Days</label>
    <div class="sdg-opt sdv-days" role="radiogroup">${DAYS.map(([v, l, s], i) => `<label><input type="radio" name="sdvd" value="${v}" ${i ? '' : 'checked'}> <span><b>${l}</b><small class="mut">${esc(s)}</small></span></label>`).join('')}</div>
    <div id="sdvdw" hidden><label for="sdvdt">Date</label><input type="date" id="sdvdt" value="${esc(pre || add(1))}"></div>
    <label class="sdv-chk"><input type="checkbox" id="sdvod" checked> <span>Add the overdue visits that are still open</span></label>
    <p class="mut u-fs13" id="sdvmsg">Each visit: customer, phone, address and map, the plant, the plan (free or chargeable), the complaint, the last service and the job notes. Sorted by place, with the day’s route for Google Maps. Phone numbers and the map can be tapped in the PDF.</p>
   </div>
   <div class="lvf"><button class="btn sec" data-x type="button">Cancel</button><button class="btn" id="sdvgo" type="button"><i class="i i-file"></i> Make PDF</button></div></div>`);
  m.classList.add('lvmod');
  $$('[data-x]', m).forEach(x => x.onclick = () => m.remove());
  if (mg) $('#sdvwho', m).value = SDK_JF.to;
  const day = () => ($('[name=sdvd]:checked', m) || {}).value;
  $$('[name=sdvd]', m).forEach(r => r.onchange = () => { $('#sdvdw', m).hidden = day() !== 'day'; });
  if (pre) { const k = pre === t0 ? 'today' : pre === add(1) ? 'tomorrow' : 'day'; $(`[name=sdvd][value=${k}]`, m).checked = true; $('#sdvdw', m).hidden = k !== 'day'; if (mg) $('#sdvwho', m).value = 'me'; }
  $('#sdvgo', m).onclick = async () => {
    const v = day(), dt = $('#sdvdt', m).value, from = v === 'tomorrow' ? add(1) : v === 'day' ? dt : t0, to = v === 'week' ? add(6) : from;
    if (!from) return toast('Pick the date', true);
    const b = $('#sdvgo', m); b.disabled = true;
    try {
      let d; try { d = await api('service', 'visit_list', undefined, `&assigned_to=${encodeURIComponent(mg ? $('#sdvwho', m).value : 'me')}&from=${from}&to=${to}&overdue=${$('#sdvod', m).checked ? 1 : 0}`); } catch (e) { return; }
      if (!d.rows.length) { $('#sdvmsg', m).innerHTML = `<b class="over">No open visits for ${esc(SVC.vlRange(d.from, d.to))}${d.tech && d.tech !== 'Everyone' ? ' for ' + esc(d.tech) : ''}.</b> Visits show here once they are given to someone with a date.`; return; }
      let file; try { file = await sdkVisitPdf(d); } catch (e) { return toast('The PDF could not be made: ' + (e.message || e), true); }
      m.remove(); sdkVisitDone(d, file);
    } finally { b.disabled = false; }
  };
  if (pre) $('#sdvgo', m).click();
}

function sdkVisitDone(d, file) {
  const od = d.rows.filter(r => r.overdue).length, rs = SVC.visitPlan(d).routes;
  /* the day's route straight to Google Maps (the same links are in the PDF); at most 6 buttons here */
  const rb = rs.flatMap(r => r.links.map(l => `<a class="btn sec sdk-tap" href="${esc(l.url)}" target="_blank" rel="noopener"><i class="i i-pin"></i> Route in Google Maps${rs.length > 1 ? ' · ' + esc(SVC.vlDate(r.date)) : ''}${r.links.length > 1 ? ` · stops ${l.from}–${l.to}` : ` · ${r.nums.length} stops`}</a>`)).slice(0, 6).join('');
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-file"></i></span><div><h2>Visit list</h2><small>${esc(d.tech)} · ${esc(SVC.vlRange(d.from, d.to))} · ${d.rows.length} visit${d.rows.length === 1 ? '' : 's'}${od ? ` · ${od} overdue` : ''}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb sdk-repb">
    <button type="button" class="btn sdk-tap" id="sdvdl"><i class="i i-download"></i> Download PDF</button>
    <button type="button" class="btn sec sdk-tap" id="sdvwa"><i class="i i-whatsapp"></i> Share on WhatsApp</button>
    <button type="button" class="btn sec sdk-tap" id="sdvop"><i class="i i-file"></i> Open</button>${rb}</div></div>`);
  m.classList.add('lvmod');
  $$('[data-x]', m).forEach(x => x.onclick = () => m.remove());
  $('#sdvdl', m).onclick = () => acDownload(file);
  $('#sdvwa', m).onclick = () => acWaFile(file, '', `Visit list · ${d.tech} · ${SVC.vlRange(d.from, d.to)} · ${d.rows.length} visit${d.rows.length === 1 ? '' : 's'}`, null);
  $('#sdvop', m).onclick = () => { const u = URL.createObjectURL(file); window.open(u, '_blank', 'noopener'); setTimeout(() => URL.revokeObjectURL(u), 60000); };
}

// ---------- My jobs tab ----------
const SDK_JF = { to: 'me' };
const SDK_VLGO = { day: '' }; /* set by the reminder's tap (pgTicket above): My jobs opens that day's visit list */
const SDK_JG = [['today', 'Today'], ['overdue', 'Overdue'], ['upcoming', 'Upcoming'], ['done', 'Done · last 30 days']];
sdkTab('jobs', {
  label: 'My jobs', order: 20,
  render: async (box, ctx) => {
    const mg = !!ctx.boot.can_manage;
    box.innerHTML = `<div class="sdk-filters">${mg ? `<select id="sdjft" aria-label="Whose jobs"><option value="me">My jobs</option><option value="all">Everyone’s jobs</option>${ctx.boot.users.filter(u => u.id != ME.id).map(u => `<option value="${+u.id}">${esc(u.name)}</option>`).join('')}</select>` : ''}<span class="sdk-sp"></span><button type="button" class="btn sec sm" id="sdjvl"><i class="i i-file"></i> Visit list PDF</button></div><div id="sdjbox"><p class="mut">Loading…</p></div>`;
    if (mg) { $('#sdjft', box).value = SDK_JF.to; $('#sdjft', box).onchange = e => { SDK_JF.to = e.target.value; load(); }; }
    $('#sdjvl', box).onclick = () => sdkVisitList(ctx.boot);
    if (SDK_VLGO.day) { const dd = SDK_VLGO.day; SDK_VLGO.day = ''; sdkVisitList(ctx.boot, dd); }
    const card = r => { const tel = sdkTel(r.phone), late = SVC.jobGroup(r, today()) === 'overdue';
      return `<div class="card sdk-jcard${late ? ' sdk-late' : ''}" data-href="${sdkJobHref(r.ticket_id, r.id)}" role="link" tabindex="0" aria-label="${esc((r.type || 'Visit') + ' · ' + (r.customer_name || ''))}">
       <div class="sdk-jct"><b>${esc(r.customer_name || '—')}</b>${sdkPill(r.status, SDK_JST)}</div>
       <div class="sdk-jcm">${esc(r.type || 'Visit')} · <span class="${late ? 'over' : ''}">${esc(r.date ? dshort(r.date) : 'No date')}</span> · ${esc(r.ticket_no)}${r.category ? ' · ' + esc(r.category) : ''}</div>
       ${r.district || r.address ? `<div class="sdk-jcm mut"><i class="i i-pin"></i> ${esc([r.address, r.district].filter(Boolean).join(', '))}</div>` : ''}
       ${SDK_JF.to !== 'me' ? `<div class="sdk-jcm mut"><i class="i i-user"></i> ${esc(r.assigned_name || r.technician || 'Nobody')}</div>` : ''}
       <div class="sdk-jca">${tel ? `<a class="btn sec sm sdk-tap" href="tel:${esc(tel)}"><i class="i i-phone"></i> ${esc(r.phone)}</a>` : ''}${r.report_no ? `<span class="mut u-fs13">${esc(r.report_no)}</span>` : ''}<span class="sp"></span><span class="sdk-open">Open job card <i class="i i-chev"></i></span></div></div>`; };
    const load = async () => {
      let d; try { d = await api('service', 'jobs_list', undefined, '&assigned_to=' + encodeURIComponent(SDK_JF.to)); } catch (e) { return; }
      if (ctx.stale() || !document.body.contains(box)) return;
      const g = { today: [], overdue: [], upcoming: [], done: [] }; d.rows.forEach(r => g[SVC.jobGroup(r, d.today)].push(r));
      g.done.sort((a, b) => String(b.done_at || b.date).localeCompare(String(a.done_at || a.date)));
      ctx.count(`${g.today.length} today${g.overdue.length ? ` · ${g.overdue.length} overdue` : ''} · ${g.upcoming.length} upcoming`);
      $('#sdjbox', box).innerHTML = d.rows.length ? SDK_JG.filter(([k]) => g[k].length).map(([k, l]) => `<h3 class="sdk-jgh${k === 'overdue' ? ' over' : ''}">${esc(l)} <span class="sv-n">${g[k].length}</span></h3><div class="sdk-jcards">${g[k].map(card).join('')}</div>`).join('')
        : `<div class="card sdk-soon"><i class="i i-tool"></i><div><b>No jobs ${SDK_JF.to === 'me' ? 'for you' : 'here'}</b><p class="mut">Visits given to ${SDK_JF.to === 'me' ? 'you' : 'this person'} on a service ticket show here.</p></div></div>`;
    };
    const go = e => { const cd = e.target.closest('[data-href]'); if (cd && !e.target.closest('a,button,select,input')) location.hash = cd.dataset.href; };
    box.addEventListener('click', go);
    box.addEventListener('keydown', e => { if ((e.key === 'Enter' || e.key === ' ') && e.target.matches('[data-href]')) { e.preventDefault(); location.hash = e.target.dataset.href; } });
    await load();
  },
});
