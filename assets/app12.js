// Customer profile tabs: Plant details (panels / inverters with serial numbers) and Documents (typed upload, previews, viewer, share, download all).
const docTypes = () => S && S.doc_types && S.doc_types.length ? S.doc_types : DOC_TYPES; /* Settings › Documents › Document types */
const DOC_TYPES = ['Aadhaar card', 'Aadhaar card back side', 'Aadhaar 2', 'PAN card', 'Electricity bill', 'Latest paid bill', 'Passbook', 'Passbook or cancelled cheque', 'DCR Certificate',
  'Loan Quotation', 'Loan Papers', 'Building tax', 'Land tax', 'Agreement', 'Feasibility', 'Acknowledgement', 'Site Photo', 'Geo-tagged Photo', 'Customer Geo Tagged Photo'];
const PL_OPTS = {
  panel_type: ['Mono PERC', 'TOPCon', 'Bifacial', 'HJT', 'Polycrystalline'], inverter_type: ['Single phase', 'Three phase', 'Hybrid', 'Micro inverter', 'Optimizer (SolarEdge)'],
  meter_by: ['Consumer', 'KSEB'], net_meter_by: ['KSEB', 'Consumer'], meter_type: ['Uni-directional (solar generation meter)'], /* the meter we fit is the uni-directional solar generation meter; the net meter is KSEB's */ structure_type: ['Hot Dip Galvanized', 'GI elevated', 'Aluminium', 'Shed / sheet mount', 'Ground mount'], structure_material: ['Hot-dip galvanised iron', 'Aluminium', 'MS painted'], panel_arrangement: ['Portrait', 'Landscape', 'Mixed'],
  system_type: ['On-grid', 'Off-grid', 'Hybrid'], rooftop_type: ['RCC flat', 'RCC sloped', 'Sheet / tin', 'Tile', 'Ground'], rooftop_penetration: ['No (ballasted)', 'Yes (anchored)'],
};
/* filled in on an empty plant form: our solar generation meter (consumer's scope) and KSEB's net meter on rent */
const PL_DEF = { meter_type: PL_OPTS.meter_type[0], meter_by: 'Consumer', net_meter_by: 'KSEB' };
const PL_SECTIONS = [
  ['Plant', 'sun', [['capacity', 'Solar capacity (kWp)', 'n'], ['panel_make', 'Panel make'], ['panel_type', 'Panel type'], ['panel_wattage', 'Panel wattage (W)', 'n'], ['panel_count', 'Number of panels', 'n'], ['panel_model', 'Panel model no.'], ['panel_efficiency', 'Panel efficiency (%)', 'n']]],
  ['Inverter', 'gear', [['inverter_make', 'Inverter make'], ['inverter_count', 'Number of inverters', 'n'], ['inverter_type', 'Inverter type'], ['inverter_capacity', 'Inverter capacity (kW)', 'n'], ['inverter_model', 'Inverter model'], ['inverter_dc_voltage', 'DC input voltage (V)', 'n']]],
  ['Structure', 'project', [['structure_type', 'Structure type'], ['structure_material', 'Material'], ['panel_arrangement', 'Panel arrangement']]],
  ['Rooftop', 'target', [['system_type', 'System type'], ['rooftop_type', 'Rooftop type'], ['rooftop_age', 'Rooftop age (years)', 'n'], ['building_height', 'Building height (m)', 'n'], ['floors', 'Number of floors', 'n'], ['rooftop_penetration', 'Rooftop penetration'], ['slab_thickness', 'Slab thickness (mm)', 'n'], ['slab_slope', 'Slope of slab (degrees)', 'n']]],
  ['Energy meter', 'gauge', [['meter_type', 'Meter type'], ['meter_make', 'Meter make'], ['meter_serial', 'Meter serial no.'], ['meter_reading', 'Solar meter initial reading (kWh)', 'n'], ['meter_by', 'Solar (energy) meter provided by'], ['net_meter_by', 'Net meter provided by']]],
  ['Invoice & warranty', 'receipt', [['gst_invoice_no', 'GST invoice no.'], ['warranty_till', 'Warranty till', 'd']]],
  ['DCR', 'shield', [['dcr_no', 'DCR certificate no.'], ['dcr_date', 'DCR certificate date', 'd'], ['dcr_po_no', 'Purchase order / invoice no.'], ['dcr_po_date', 'Purchase order / invoice date', 'd'], ['cell_maker', 'Cell manufacturer'], ['cell_invoice_no', 'Cell GST invoice no.']]],
  ['Test results', 'check', [['ir_total', 'Insulation resistance, whole installation (MΩ)', 'n'], ['ir_earth', 'Insulation resistance, conductor to earth (MΩ)', 'n'], ['ir_between', 'Insulation resistance, between conductors (MΩ)', 'n'], ['earth_resistance', 'Earth electrode resistance (Ω)', 'n'], ['earth_max', 'Maximum earthing resistance (Ω)', 'n']]],
];
/* a hybrid system has two energy meters (owner, 2026-12-28): the second one's boxes open by themselves on a hybrid plant, or with "Add second energy meter" */
const PL_METER2 = [['meter2_make', 'Meter 2 make'], ['meter2_serial', 'Meter 2 serial no.'], ['meter2_reading', 'Meter 2 initial reading (kWh)', 'n']];
const cpv = (v, l) => v ? `<button class="pfv" data-cp="${esc(v)}" data-l="${esc(l)}" title="Click to copy">${esc(v)}<i class="i i-copy"></i></button>` : '<em class="mut">—</em>';
const bindCopy = root => $$('[data-cp]', root).forEach(b => b.onclick = e => { e.preventDefault(); copyText(b.dataset.cp, b.dataset.l || ''); b.classList.add('ok'); setTimeout(() => b.classList.remove('ok'), 900); });
/* gap-free card grid (.msn in app.css): each card spans as many 1px rows as it is tall + the 14px gap, so the grid puts the next card
   in the shortest column; a ResizeObserver keeps spans right when a card grows (rows added while editing) or the columns change width */
function masonry(el) {
  if (!el || !('ResizeObserver' in window)) return;
  const gap = 14, fit = c => { c.style.gridRowEnd = 'span ' + Math.max(1, Math.ceil(c.getBoundingClientRect().height + gap)); };
  el.classList.add('msn');
  const ro = new ResizeObserver(es => es.forEach(e => fit(e.target)));
  [...el.children].forEach(c => { fit(c); ro.observe(c); });
}

// ---------------- Plant details ----------------
/* st (optional): the profile's page state; with it the view marks empty fields the plant page needs, and a save updates st.p and calls onSaved(st) */
async function renderPlant(box, c, id, edit, st, onSaved) {
  box.innerHTML = '<p class="mut">Loading…</p>';
  const r = await api('plant', 'get', undefined, '&customer_id=' + id), d = r.data || {}, w = canW('customers');
  d.panels = d.panels || []; d.inverters = d.inverters || [];
  if (edit) return plantForm(box, c, id, d, r, st, onSaved);
  const pfs = st ? PFP.PAGES.find(x => x.key === 'plant').sections[0].fields : [], pctx = st ? pfCtx(Object.assign({}, st, { p: d })) : null;
  const need = k => { const ff = pfs.find(x => x.k === k); return ff ? pfNeed(ff, pctx) : ''; };
  const field = ([k, l]) => { const ff = pfs.find(x => x.k === k), v = k === 'rooftop_type' ? (d[k] || c.roof_type) : d[k]; return `<div class="plf"><span>${l}</span>${cpv(v, l)}${ff ? pfNeed(ff, pctx) : ''}</div>`; };
  const pw = d.panels.reduce((a, p) => a + (+p.wattage || +d.panel_wattage || 0), 0);
  const serialList = (list, kind, cols) => list.length ? `<div class="plser">${list.map((x, i) => `<div class="pls"><b>${kind} ${i + 1}</b><span>${cols.map(([k, l, u]) => x[k] ? esc(x[k]) + (u || '') : '').filter(Boolean).join(' · ') || '<em class="mut">—</em>'}</span>${x.serial ? cpv(x.serial, kind + ' ' + (i + 1) + ' serial') : '<em class="mut">no serial</em>'}</div>`).join('')}</div>` : `<p class="mut u-m0-fs13">No ${kind.toLowerCase()}s listed yet.${w ? ' Use <b>Edit</b> to add them with serial numbers.' : ''}</p>`;
  const sec = ([t, ic, fs], extra = '') => `<div class="card pfc"><div class="pfch"><i class="i i-${ic}"></i><h3>${t}</h3></div>${moreSplit(fs, ([k]) => RARE.has(k) && !d[k] && !need(k), field, f => f[1], 'plgrid')}${extra}</div>`;
  const pay = r.payment;
  box.innerHTML = `<div class="card plsum"><div class="plsi"><i class="i i-sun"></i></div><div class="plst"><h3>${d.capacity ? esc(d.capacity) + ' kWp' : 'Plant'} ${d.system_type ? '· ' + esc(d.system_type) : ''}</h3>
      <div class="mut">${[d.panel_count ? `${esc(d.panel_count)} × ${esc(d.panel_make || 'panel')}${d.panel_wattage ? ' ' + esc(d.panel_wattage) + ' W' : ''}` : '', d.inverter_count || d.inverter_make ? `${esc(d.inverter_count || 1)} × ${esc(d.inverter_make || 'inverter')}${d.inverter_capacity ? ' ' + esc(d.inverter_capacity) + ' kW' : ''}` : '', d.application_no ? 'Application ' + esc(d.application_no) : ''].filter(Boolean).join(' · ') || 'No plant details yet'}</div>
      ${st ? '<div class="pp-hand mut" style="margin:2px 0 0">Keep the installation papers and DCR in hand</div>' : ''}
      ${r.updated ? `<small class="mut">Updated ${new Date(r.updated.replace(' ', 'T') + 'Z').toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })}${r.updated_by ? ' by ' + esc(r.updated_by) : ''}</small>` : ''}</div>
      <span class="sp"></span>${d.panels.length || d.inverters.length ? '<button class="btn sec sm" id="plcs"><i class="i i-copy"></i> Copy serials</button>' : ''}${w ? '<button class="btn" id="pled"><i class="i i-pencil"></i> Edit plant details</button>' : ''}</div>
    <div class="plcols">
     ${sec(PL_SECTIONS[0], `<div class="pfsub">Panels (${d.panels.length})${need('panel_serials')}${pw ? ` · ${(pw / 1000).toFixed(2)} kWp total` : ''}</div>${serialList(d.panels, 'Panel', [['make', 'Make'], ['wattage', 'W', ' W']])}`)}
     ${sec(PL_SECTIONS[1], `<div class="pfsub">Inverters (${d.inverters.length})${need('inverter_serials')}</div>${serialList(d.inverters, 'Inverter', [['make', 'Make'], ['type', 'Type'], ['capacity', 'kW', ' kW']])}`)}
     ${PL_SECTIONS.slice(2).map(s => sec(s, s[0] === 'Energy meter' && (PFP.hybrid(d) || PL_METER2.some(([k]) => d[k])) ? `<div class="pfsub" style="margin:18px 0 6px">Energy meter 2</div><div class="plgrid">${PL_METER2.map(field).join('')}</div>` : '')).join('')}
     ${pay ? `<div class="card pfc"><div class="pfch"><i class="i i-coin"></i><h3>Project cost & payment</h3>${r.project ? `<span class="sp"></span><a class="btn sec sm" href="#/projects/${r.project.id}">Open project</a>` : ''}</div>
       <div class="plpay"><div class="b"><small>Total project cost</small><b>${pay.cost ? inr(pay.cost) : 'Not set'}</b></div><div class="g"><small>Total paid</small><b>${inr(pay.paid)}</b><em>${pay.count} payment${pay.count === 1 ? '' : 's'}</em></div>
        <div class="y"><small>Pending</small><b>${inr(pay.pending)}</b></div><div class="n"><small>Status</small><b>${pay.status}</b></div></div></div>` : ''}
    </div>`;
  masonry($('.plcols', box));
  bindCopy(box);
  if ($('#pled', box)) $('#pled', box).onclick = () => renderPlant(box, c, id, true, st, onSaved);
  if ($('#plcs', box)) $('#plcs', box).onclick = () => copyText(`${c.name} — serial numbers\n` + d.panels.map((p, i) => `Panel ${i + 1}: ${p.serial || '-'}`).join('\n') + '\n' + d.inverters.map((p, i) => `Inverter ${i + 1}: ${p.serial || '-'}`).join('\n') + PFP.meters(d).filter(x => x.serial).map(x => `\nEnergy meter ${x.no}: ${x.serial}`).join(''), 'serial numbers');
}

function plantForm(box, c, id, d, r, st, onSaved) {
  const MW = { meter_serial: 'M', meter2_serial: 'M2' };
  const inp = ([k, l, t]) => `<div><label>${l}</label><input data-pk="${k}" ${t === 'n' ? 'inputmode="decimal"' : ''} ${t === 'd' ? 'type="date"' : ''} value="${esc(d[k] || (k === 'rooftop_type' ? c.roof_type : '') || PL_DEF[k] || '')}" ${PL_OPTS[k] ? `list="pl-${k}"` : ''}>${MW[k] ? `<div class="plw" data-w="${MW[k]}" role="status" hidden></div>` : ''}</div>`;
  box.innerHTML = `${Object.entries(PL_OPTS).map(([k, o]) => `<datalist id="pl-${k}">${o.map(x => `<option value="${esc(x)}">`).join('')}</datalist>`).join('')}
    <div class="card plsum"><div class="plsi"><i class="i i-pencil"></i></div><div class="plst"><h3>Edit plant details</h3><div class="mut">Set the number of panels / inverters and the rows below update. Paste serial numbers in one go.</div></div><span class="sp"></span>
     <button class="btn sec" id="plx">Cancel</button><button class="btn" id="plsv">Save</button></div>
    <div class="plcols">${PL_SECTIONS.map(([t, ic, fs], i) => `<div class="card pfc"><div class="pfch"><i class="i i-${ic}"></i><h3>${t}</h3></div>${moreSplit(fs, ([k]) => RARE.has(k) && !d[k] && !PL_DEF[k], inp, f => f[1], 'two')}
      ${i === 0 ? `<div class="pfsub">Panels <span id="pln"></span></div><div class="plbar"><button class="btn sec sm" data-fill="panels">Fill make & wattage</button><button class="btn sec sm" data-paste="panels">Paste serial numbers</button></div><div id="plp"></div>` : ''}
      ${i === 1 ? `<div class="pfsub">Inverters <span id="pli"></span></div><div class="plbar"><button class="btn sec sm" data-fill="inverters">Fill make, type & kW</button><button class="btn sec sm" data-paste="inverters">Paste serial numbers</button></div><div id="plv"></div>` : ''}
      ${t === 'Energy meter' ? `<div id="plm2" hidden><div class="pfsub" style="margin:18px 0 6px">Energy meter 2</div><div class="two">${PL_METER2.map(inp).join('')}</div><button class="btn sec sm" id="plm2x" type="button" style="margin-top:12px">Remove second meter</button></div><button class="btn sec sm" id="plm2a" type="button" style="margin-top:14px">Add second energy meter</button>` : ''}</div>`).join('')}</div>`;
  const P = d.panels.map(x => ({ ...x })), V = d.inverters.map(x => ({ ...x }));
  const val = k => $(`[data-pk="${k}"]`, box).value.trim();
  const sync = () => { // rows follow the counts
    const np = Math.min(400, Math.max(0, parseInt(val('panel_count')) || 0)), nv = Math.min(50, Math.max(0, parseInt(val('inverter_count')) || 0));
    while (P.length < np) P.push({ make: val('panel_make'), wattage: val('panel_wattage'), serial: '' }); P.length = np;
    while (V.length < nv) V.push({ make: val('inverter_make'), type: val('inverter_type'), capacity: val('inverter_capacity'), serial: '' }); V.length = nv;
    $('#pln', box).textContent = `(${np})`; $('#pli', box).textContent = `(${nv})`;
    $('#plp', box).innerHTML = P.map((p, i) => `<div class="plrow"><b>${i + 1}</b><input data-l="P" data-i="${i}" data-f="make" placeholder="Make" value="${esc(p.make)}" list="pl-x"><input data-l="P" data-i="${i}" data-f="wattage" placeholder="W" inputmode="numeric" value="${esc(p.wattage)}"><input data-l="P" data-i="${i}" data-f="serial" placeholder="Serial no." value="${esc(p.serial)}"></div><div class="plw" data-w="P${i}" role="status" hidden></div>`).join('') || '<p class="mut" style="font-size:13px;margin:4px 0">Enter the number of panels above.</p>';
    $('#plv', box).innerHTML = V.map((p, i) => `<div class="plrow inv"><b>${i + 1}</b><input data-l="V" data-i="${i}" data-f="make" placeholder="Make" value="${esc(p.make)}"><input data-l="V" data-i="${i}" data-f="type" placeholder="Type" value="${esc(p.type)}" list="pl-inverter_type"><input data-l="V" data-i="${i}" data-f="capacity" placeholder="kW" inputmode="decimal" value="${esc(p.capacity)}"><input data-l="V" data-i="${i}" data-f="serial" placeholder="Serial no." value="${esc(p.serial)}"></div><div class="plw" data-w="V${i}" role="status" hidden></div>`).join('') || '<p class="mut" style="font-size:13px;margin:4px 0">Enter the number of inverters above.</p>';
    $$('[data-l]', box).forEach(e => e.oninput = () => { (e.dataset.l === 'P' ? P : V)[+e.dataset.i][e.dataset.f] = e.value; if (e.dataset.f === 'serial') warn(); });
    warn();
  };
  /* duplicate warnings as serials are typed (owner 2026-12-23): under a serial already saved for another customer, or typed twice in
     this form (SVC.serialMarks). Other customers' plants come from plant/check_serials, asked once per serial and kept while the form
     is open; a failed check stays quiet (Save still refuses another customer's serial). */
  const OWN = new Map();
  const wrows = () => [...P.map((p, i) => ({ key: 'P' + i, serial: p.serial, label: 'Panel ' + (i + 1) })), ...V.map((p, i) => ({ key: 'V' + i, serial: p.serial, label: 'Inverter ' + (i + 1) })),
    { key: 'M', serial: val('meter_serial'), label: 'Energy meter 1' }, { key: 'M2', serial: val('meter2_serial'), label: 'Energy meter 2' }];
  const paint = () => {
    const o = {}; OWN.forEach((v, k) => { if (v.length) o[k] = v; });
    const mk = SVC.serialMarks(wrows(), o);
    $$('[data-w]', box).forEach(w => { const k = w.dataset.w, t = mk[k] || '';
      w.hidden = !t; w.innerHTML = t ? `<i class="i i-alert"></i><span>${esc(t)}</span>` : '';
      const mk1 = Object.keys(MW).find(x => MW[x] === k), f = mk1 ? $(`[data-pk="${mk1}"]`, box) : $(`[data-l="${k[0]}"][data-i="${k.slice(1)}"][data-f="serial"]`, box);
      if (f) { f.classList.toggle('plbad', !!t); f.setAttribute('aria-invalid', t ? 'true' : 'false'); } });
  };
  const ask = debounce(async () => {
    const need = [...new Set(wrows().map(r => String(r.serial || '').trim()).filter(x => SVC.dupSn(x) && !OWN.has(SVC.dupSn(x))))];
    if (!need.length) return;
    let j; try { j = await (await fetch('api.php?m=plant&a=check_serials', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ customer_id: id, serials: need }) })).json(); } catch (e) { return; }
    if (!j || j.error || !document.body.contains(box)) return;
    need.forEach(x => OWN.set(SVC.dupSn(x), (j.owners || {})[SVC.dupSn(x)] || [])); paint();
  }, 350);
  function warn() { paint(); ask(); }
  masonry($('.plcols', box));
  sync();
  ['panel_count', 'inverter_count'].forEach(k => $(`[data-pk="${k}"]`, box).addEventListener('change', sync));
  Object.keys(MW).forEach(k => $(`[data-pk="${k}"]`, box).addEventListener('input', warn));
  /* the second energy meter: open on a hybrid plant, when it is filled, or after the Add button; Remove empties it (not offered on a hybrid plant) */
  let m2 = false;
  const drawM2 = () => { const hy = PFP.hybrid({ system_type: val('system_type'), inverter_type: val('inverter_type'), inverters: V }), on = hy || m2 || PL_METER2.some(([k]) => val(k));
    $('#plm2', box).hidden = !on; $('#plm2a', box).hidden = on; $('#plm2x', box).hidden = hy; };
  $('#plm2a', box).onclick = () => { m2 = true; drawM2(); $('[data-pk="meter2_make"]', box).focus(); };
  $('#plm2x', box).onclick = () => { m2 = false; PL_METER2.forEach(([k]) => { $(`[data-pk="${k}"]`, box).value = ''; }); drawM2(); warn(); };
  box.addEventListener('input', e => { if (e.target.matches('[data-pk="system_type"],[data-pk="inverter_type"],[data-l="V"][data-f="type"]') && $('#plm2', box)) drawM2(); });
  drawM2();
  $$('[data-fill]', box).forEach(b => b.onclick = () => { if (b.dataset.fill === 'panels') P.forEach(p => { p.make = val('panel_make'); p.wattage = val('panel_wattage'); }); else V.forEach(p => { p.make = val('inverter_make'); p.type = val('inverter_type'); p.capacity = val('inverter_capacity'); }); sync(); toast('Filled'); });
  $$('[data-paste]', box).forEach(b => b.onclick = () => { const L = b.dataset.paste === 'panels' ? P : V;
    const m = modal(`<h2 class="u-mt0">Paste ${b.dataset.paste === 'panels' ? 'panel' : 'inverter'} serial numbers</h2><p class="mut u-fs13">One per line (or separated by commas). They fill ${b.dataset.paste} 1, 2, 3… in order${L.length ? ` — ${L.length} rows` : ''}; extra numbers add rows.</p>
      <textarea id="psx" rows="10" placeholder="RN540M2408001\nRN540M2408002\n…"></textarea><div class="bar u-mt12"><button class="btn" id="psok">Fill serials</button><button class="btn sec" id="psc">Cancel</button></div>`);
    $('#psc', m).onclick = () => m.remove();
    $('#psok', m).onclick = () => { const s = $('#psx', m).value.split(/[\n,;\t]+/).map(x => x.trim()).filter(Boolean);
      s.forEach((x, i) => { if (!L[i]) L.push(b.dataset.paste === 'panels' ? { make: val('panel_make'), wattage: val('panel_wattage'), serial: '' } : { make: val('inverter_make'), type: val('inverter_type'), capacity: val('inverter_capacity'), serial: '' }); L[i].serial = x; });
      $(`[data-pk="${b.dataset.paste === 'panels' ? 'panel_count' : 'inverter_count'}"]`, box).value = L.length; m.remove(); sync(); toast(`${s.length} serial number${s.length === 1 ? '' : 's'} filled`); }; });
  $('#plx', box).onclick = () => renderPlant(box, c, id, false, st, onSaved);
  $('#plsv', box).onclick = async () => { const data = { panels: P, inverters: V }; $$('[data-pk]', box).forEach(e => data[e.dataset.pk] = e.value.trim());
    const b = $('#plsv', box); b.disabled = true; try { await api('plant', 'save', { customer_id: id, data }); toast('Plant details saved'); if (st) { st.p = Object.assign({}, d, data); if (onSaved) { onSaved(st); return; } } renderPlant(box, c, id, false, st, onSaved); } catch (e) { b.disabled = false; } };
}

// ---------------- Documents ----------------
const isImg = f => /\.(jpe?g|png|webp|gif)$/i.test(f.name), isPdf = f => /\.pdf$/i.test(f.name);
const fileUrl = (f, dl) => `api.php?m=files&a=get&id=${f.id}${dl === 1 ? '&dl=1' : dl === 'v' ? '&v=1' : ''}`; // thumbnails: no flag; view / download: audited
/* Keep a copy of a paper made for the customer (KSEB, bank, quotation, tax bill, receipt, warranty certificate) on their Documents page.
   key = which paper ('kseb:wcr', 'bank:bfr', 'quote:<id>', 'tax', 'receipt:<payment id>', 'warranty'); data = the PDF (bytes, Blob or File).
   The server decides how long it is kept (GEN_DAYS; tax bills and warranty certificates until deleted) and puts it in place of the earlier
   copy of the same paper. It never throws: the paper is still downloaded or printed when its copy cannot be kept. Gives {id, life} or null. */
const DOC_STALE = new Set(); /* customers whose Documents tab has to be read again */
async function docKeep(cid, key, title, name, data) {
  if (!+cid || !data) return null;
  try {
    const fd = new FormData(); fd.append('title', title); fd.append('file', new File([data], name, { type: 'application/pdf' }));
    const r = await fetch(`api.php?m=files&a=keep&customer_id=${+cid}&gen=${encodeURIComponent(key)}`, { method: 'POST', body: fd });
    const j = await r.json().catch(() => null);
    if (!r.ok || !j || j.error) { console.warn('Copy not kept in Documents:', (j && j.error) || r.status); return null; }
    DOC_STALE.add(+cid); return j;
  } catch (e) { console.warn('Copy not kept in Documents', e); return null; }
}
function renderDocs(box, c, id) {
  const F = c.files, w = canW('files'), have = new Set(F.map(f => f.item).filter(Boolean));
  box.innerHTML = `<div class="card pfc"><div class="pfch"><i class="i i-file"></i><h3>Documents</h3><small class="mut">${F.length} file${F.length === 1 ? '' : 's'}</small><span class="sp"></span>
      ${F.length ? `<a class="btn sec sm dlall" href="api.php?m=files&a=zip&customer_id=${id}"><i class="i i-download"></i> Download all</a>` : ''}${w ? '<button class="btn sm" id="dcadd"><i class="i i-plus"></i> Add documents</button>' : ''}</div>
     <div class="dcchk">${docTypes().map(t => `<button class="dcc ${have.has(t) ? 'ok' : ''}" data-t="${esc(t)}" ${w ? '' : 'disabled'} title="${have.has(t) ? 'Uploaded' : 'Missing — click to upload'}">${have.has(t) ? '<i class="i i-check"></i>' : ''}${esc(t)}</button>`).join('')}</div>
     <div class="dcchk dcwc"><span class="mut">Warranty cards</span>${DOC_WC.map(t => { const ok = F.some(f => f.kind === 'warranty' && f.item === t);
       return `<button class="dcc ${ok ? 'ok' : ''}" data-wt="${esc(t)}" ${w ? '' : 'disabled'} title="${ok ? 'Uploaded — click to add another' : 'Not uploaded — click to upload'} (kept until an admin deletes it)">${ok ? '<i class="i i-check"></i>' : '<i class="i i-shield"></i>'}${esc(t)}</button>`; }).join('')}</div>
     <p class="mut dckeep">Uploads are kept ${DOC_DAYS} days and papers made in the CRM (quotation, receipt) ${GEN_DAYS} days, then they move to the Recycle bin. Nothing is deleted while the customer’s project is running: the days start when it is completed. Tax bills, warranty cards, the approved quotation and the vendor–customer agreement stay until someone deletes them. The other KSEB and bank papers are not listed here: they are on the project’s KSEB documents tab.</p></div>
    <div class="dcgrid">${F.map((f, i) => { const d = docLeft(f);
      return `<div class="card dcard"><button class="dcth" data-v="${i}" title="View">${isImg(f) ? `<img loading="lazy" src="${fileUrl(f)}" alt="">` : `<span class="dcic"><i class="i i-file"></i><b>${esc((f.name.split('.').pop() || '').toUpperCase())}</b></span>`}</button>
        <div class="dcb"><b title="${esc(f.item || f.name)}">${esc(f.item || f.name)}</b><div class="dcm"><span class="mut">${dt(f.created)}${f.gen ? ' · auto-saved' : ''}${f.by_name ? ' · ' + esc(f.by_name) : ''}</span><span class="dcd ${d <= 30 ? 'warn' : ''}">● ${docRun(f) ? 'Kept: project running' : d === 1e9 ? 'Kept forever' : d > 0 ? d + 'd left' : 'expiring'}</span></div>
        ${f.item ? `<small class="mut dcn" title="${esc(f.name)}">${esc(f.name)}</small>` : ''}
        <div class="dca"><a href="${fileUrl(f, 1)}" download="${esc(f.name)}"><i class="i i-download"></i> Download</a><button data-v="${i}"><i class="i i-eye"></i> View</button><button data-sh="${i}"><i class="i i-link"></i> Share</button>${isImg(f) ? `<button data-ocr="${i}" title="Read the text in this picture so you can copy it. An Aadhaar or PAN card: its number can be saved to the customer"><i class="i i-copy"></i> Copy text</button>` : ''}${isPdf(f) && !f.gen && canW('customers') ? `<button data-rd="${i}" title="Read this PDF (KSEB bill, MNRE / KSEB papers, DCR) and fill the customer’s details"><i class="i i-clipboard"></i> Read &amp; fill</button>` : ''}${w && !((f.kind === 'approved' || f.kind === 'warranty') && ME.role !== 'admin') ? `<button class="dcdel" data-del="${i}" title="Move to Recycle bin"><i class="i i-trash"></i></button>` : ''}</div></div></div>`; }).join('')
      || `<div class="card" style="grid-column:1/-1;text-align:center;padding:30px"><p class="mut u-m0_0_10">No documents yet.</p>${w ? '<button class="btn" id="dcadd2"><i class="i i-plus"></i> Add documents</button>' : ''}</div>`}</div>`;
  const reload = async () => { const nc = await api('customers', 'get', undefined, '&id=' + id); c.files = nc.files; renderDocs(box, c, id); const t = $('[data-pt="docs"]'); if (t) t.innerHTML = `<i class="i i-file"></i> Documents${c.files.length ? ' (' + c.files.length + ')' : ''}`; };
  [$('#dcadd', box), $('#dcadd2', box)].forEach(b => b && (b.onclick = () => docUploadModal(c, id, null, reload)));
  $$('.dcc[data-t]', box).forEach(b => b.onclick = () => docUploadModal(c, id, b.dataset.t, reload));
  $$('.dcc[data-wt]', box).forEach(b => b.onclick = () => docUploadModal(c, id, b.dataset.wt, reload, 'warranty')); /* same files as the Warranty card tab */
  const noImg = img => { img.parentNode.innerHTML = '<span class="dcic"><i class="i i-file"></i><b>IMAGE</b></span>'; };
  $$('.dcth img', box).forEach(img => { if (img.complete && !img.naturalWidth) noImg(img); else img.onerror = () => noImg(img); });
  $$('[data-v]', box).forEach(b => b.onclick = () => docViewer(F, +b.dataset.v));
  $$('[data-sh]', box).forEach(b => b.onclick = () => docShare(F[+b.dataset.sh], c));
  $$('[data-ocr]', box).forEach(b => b.onclick = () => docOcr(F[+b.dataset.ocr], c)); /* app44.js */
  $$('[data-rd]', box).forEach(b => b.onclick = () => docRead(F[+b.dataset.rd], id, () => route()));
  $$('[data-del]', box).forEach(b => b.onclick = async () => { const f = F[+b.dataset.del]; if (!await ask(`Delete "${f.item || f.name}"?\n\nIt goes to the Recycle bin and can be restored for ${RULE('trash_hours')} hours.`)) return; await api('files', 'delete', { id: f.id }); toast('Moved to Recycle bin'); reload(); });
  if (DOC_STALE.delete(+id)) reload(); /* a paper was kept since this customer was loaded */
}
async function docShare(f, c) {
  try {
    const blob = await (await fetch(fileUrl(f), { credentials: 'same-origin' })).blob();
    const file = new File([blob], f.name, { type: blob.type || (isPdf(f) ? 'application/pdf' : 'image/jpeg') });
    if (navigator.canShare && navigator.canShare({ files: [file] })) { await navigator.share({ files: [file], title: `${c.name} — ${f.item || f.name}` }); return; }
    const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = f.name; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 4000);
    toast('This browser can’t share files directly — downloaded it so you can attach it');
  } catch (e) { if (e && e.name !== 'AbortError') toast('Could not share this file', true); }
}
/* The document window: every saved file opens here, inside the CRM, instead of in a new browser tab.
   F = the files to page through ({id, name, item} — a file known only by its id is looked up when shown), i = the one to open.
   PDFs show in the browser's own reader, pictures fit the window (click = full size and back). ← → page through, Esc closes. */
const DOC_META = {};
async function docMeta(f) {
  if (f.name) return f;
  if (!DOC_META[f.id]) DOC_META[f.id] = (async () => {
    try { const r = await fetch('api.php?m=files&a=get&id=' + f.id); /* headers only: the file itself is loaded by the viewer */
      const cd = r.headers.get('content-disposition') || '', m = /filename="([^"]*)"/.exec(cd), type = r.headers.get('content-type') || '';
      try { r.body && r.body.cancel(); } catch (e) { }
      if (!r.ok) return { name: '', bad: true };
      return { name: (m && m[1]) || (/pdf/.test(type) ? 'document.pdf' : /^image\//.test(type) ? 'picture.' + type.split('/')[1].replace('jpeg', 'jpg') : 'file') };
    } catch (e) { return { name: '', bad: true }; } })();
  const x = await DOC_META[f.id]; f.name = x.name; f.bad = x.bad; return f;
}
/* U = how a file's address is made (default the Documents one); the subsidy window passes its own (api/subsidy.php img) */
function docViewer(F, i, U = fileUrl) {
  const m = modal('<div class="dvw"></div>', 1); m.classList.add('dvmod');
  const close = () => { m.remove(); document.removeEventListener('keydown', key); };
  const go = d => { i = (i + d + F.length) % F.length; show(); };
  let seq = 0;
  const show = async () => { const f = F[i], n = ++seq, w = $('.dvw', m);
    w.innerHTML = `<div class="dvh"><b>${esc(f.item || f.name || 'Document')}</b><span class="sp"></span><button class="lvx" id="dvx" title="Close (Esc)"><i class="i i-x"></i></button></div><div class="dvb"><p class="dvl">Opening…</p></div>`;
    $('#dvx', m).onclick = close;
    await docMeta(f); if (n !== seq || !document.body.contains(m)) return;
    w.innerHTML = `<div class="dvh"><span class="dvt"><b>${esc(f.item || f.name || 'Document')}</b><small class="mut">${F.length > 1 ? `${i + 1} of ${F.length} · ` : ''}${esc(f.name || '')}</small></span><span class="sp"></span>
        ${f.bad ? '' : `<a class="btn sec sm" href="${U(f, 1)}" download="${esc(f.name)}" title="Download"><i class="i i-download"></i><span>Download</span></a><a class="btn sec sm" href="${U(f, 'v')}" target="_blank" rel="noopener" data-newtab="1" title="Open in a new browser tab"><i class="i i-file"></i><span>New tab</span></a>${f.size != null ? '<button class="btn sec sm" id="dvs" title="Share"><i class="i i-link"></i><span>Share</span></button>' : ''}`}
        <button class="lvx" id="dvx" title="Close (Esc)"><i class="i i-x"></i></button></div>
      <div class="dvb">${f.bad ? '<p class="dvl">This file could not be opened. It may have been deleted.</p>' : isImg(f) ? `<img src="${U(f, 'v')}" alt="${esc(f.name)}" title="Click for full size">` : isPdf(f) ? `<iframe src="${U(f, 'v')}#view=FitH&navpanes=0" title="${esc(f.name)}"></iframe>` : `<p class="dvl">No preview for this kind of file.<br><a class="btn sm" href="${U(f, 1)}" download="${esc(f.name)}">Download it</a></p>`}
       ${F.length > 1 ? '<button class="dvn p" id="dvp" title="Previous (←)" aria-label="Previous">‹</button><button class="dvn n" id="dvn" title="Next (→)" aria-label="Next">›</button>' : ''}</div>`;
    $('#dvx', m).onclick = close;
    if ($('#dvs', m)) $('#dvs', m).onclick = () => docShare(f, { name: '' });
    const im = $('.dvb img', m); if (im) im.onclick = () => $('.dvb', m).classList.toggle('full');
    if ($('#dvp', m)) { $('#dvp', m).onclick = () => go(-1); $('#dvn', m).onclick = () => go(1); } };
  const key = e => { if (!document.body.contains(m)) return document.removeEventListener('keydown', key); if (e.key === 'ArrowRight' && F.length > 1) go(1); if (e.key === 'ArrowLeft' && F.length > 1) go(-1); if (e.key === 'Escape') close(); };
  document.addEventListener('keydown', key);
  let sx = 0; m.addEventListener('touchstart', e => sx = e.touches[0].clientX, { passive: true }); m.addEventListener('touchend', e => { const dx = e.changedTouches[0].clientX - sx; if (Math.abs(dx) > 60 && F.length > 1) go(dx < 0 ? 1 : -1); });
  show();
}
/* Any link to a saved file (api.php?m=files&a=get&id=…) anywhere in the CRM opens in the document window. Left alone: download
   links, the window's own "New tab" button, and Ctrl / Shift / middle clicks (those still open a browser tab). The other file
   links in the same card can be paged through with the arrows. */
const docLinkId = a => { const m = /[?&]m=files&a=get&id=(\d+)/.exec(a.getAttribute('href') || ''); return m && !/[?&]dl=1/.test(a.getAttribute('href')) && !a.hasAttribute('download') && !a.dataset.newtab ? +m[1] : 0; };
document.addEventListener('click', e => {
  if (e.defaultPrevented || e.button || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
  const a = e.target.closest && e.target.closest('a[href*="m=files&a=get"]'); if (!a) return;
  const id = docLinkId(a); if (!id) return;
  e.preventDefault();
  const box = a.closest('.card, .modal') || document.body, F = [], seen = {};
  $$('a[href*="m=files&a=get"]', box).forEach(x => { const xi = docLinkId(x); if (!xi || seen[xi]) return; seen[xi] = 1;
    const t = (x.getAttribute('aria-label') || '').replace(/^View\s+/, '') || (x.textContent || '').trim();
    F.push({ id: xi, name: /\.(pdf|jpe?g|png|webp|gif)$/i.test(t) ? t : '', item: /\.(pdf|jpe?g|png|webp|gif)$/i.test(t) ? '' : t }); });
  docViewer(F, Math.max(0, F.findIndex(f => f.id === id)));
});
// big phone photos are shrunk before upload (faster, smaller) — max 2200 px, JPEG
async function shrinkImage(f) {
  if (!/^image\/(jpeg|png|webp)$/.test(f.type) || f.size < 1.2e6) return f;
  try { if (f.type === 'image/jpeg' && f.size < 9.5e6 && typeof OCR_GEO !== 'undefined' && OCR_GEO.exif(new Uint8Array(await f.slice(0, 262144).arrayBuffer()))) return f; } catch (e) { } /* a geo-tagged photo is kept as it is: shrinking drops the location data stored in it */
  try { const img = await createImageBitmap(f), k = Math.min(1, 2200 / Math.max(img.width, img.height)); const cv = document.createElement('canvas'); cv.width = Math.round(img.width * k); cv.height = Math.round(img.height * k);
    cv.getContext('2d').drawImage(img, 0, 0, cv.width, cv.height); const b = await new Promise(r => cv.toBlob(r, 'image/jpeg', .85));
    return b && b.size < f.size ? new File([b], f.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : f; } catch (e) { return f; }
}
/* kind 'warranty' = a manufacturer warranty card (panel / inverter): kept until an admin deletes it, also listed on the Warranty card tab */
const DOC_WC = ['Panel warranty card', 'Inverter warranty card'];
function docUploadModal(c, id, only, done, kind = 'doc') {
  const have = {}; c.files.forEach(f => f.item && (kind !== 'warranty' || f.kind === 'warranty') && (have[f.item] = (have[f.item] || 0) + 1));
  const types = only ? [only] : docTypes();
  const m = modal(`<div class="duw"><div class="duh"><h2>Add documents</h2><small class="mut">${esc(c.name)} · photo, scan or PDF (max 10 MB)</small><button class="lvx" id="dux"><i class="i i-x"></i></button></div>
    <div class="dul">${types.map(t => `<div class="dur" data-t="${esc(t)}"><div><b>${esc(t)}</b><small class="mut">${have[t] ? '✓ ' + have[t] + ' uploaded' : ''}</small></div><label class="duup" title="Upload ${esc(t)}"><input type="file" accept="image/*,.pdf" multiple hidden><i class="i i-upload"></i></label></div>`).join('')}
     ${only ? '' : `<div class="dur other"><input id="duo" placeholder="Other document — type its name"><label class="duup" title="Upload"><input type="file" accept="image/*,.pdf,.doc,.docx,.xls,.xlsx" multiple hidden><i class="i i-upload"></i></label></div>`}</div>
    <div class="duf"><span class="mut" id="dus"></span><span class="sp"></span><button class="btn" id="dudone">Done</button></div></div>`);
  m.classList.add('dumod');
  let n = 0; const loanL = []; /* PDFs that may be the bank's loan letter (app31.js loanLetterNew) */
  const close = async () => { m.remove(); if (n) { toast(`${n} document${n === 1 ? '' : 's'} uploaded`); await (done ? done() : route()); loanLetterNew(loanL, c, id, () => route()); } };
  $('#dux', m).onclick = close; $('#dudone', m).onclick = close;
  $$('.dur input[type=file]', m).forEach(inp => inp.onchange = async () => {
    const row = inp.closest('.dur'), t = row.classList.contains('other') ? ($('#duo', m).value.trim() || 'Other document') : row.dataset.t, lab = inp.parentElement, st = row.querySelector('small');
    const files = [...inp.files]; inp.value = ''; if (!files.length) return;
    lab.classList.add('busy');
    for (const f0 of files) {
      const f = await shrinkImage(f0);
      if (f.size > 10 * 1024 * 1024) { toast(`${f0.name} is larger than 10 MB`, true); continue; }
      const fd = new FormData(); fd.append('file', f, f.name); fd.append('customer_id', id); fd.append('kind', kind); fd.append('item', t);
      try { const up = await api('files', 'upload', fd); n++; if (/\.pdf$/i.test(f.name) && (row.classList.contains('other') || /loan|bank|sanction|approval/i.test(t + ' ' + f.name))) loanL.push({ id: up.id, name: f.name, item: t }); have[t] = (have[t] || 0) + 1; if (st) st.textContent = '✓ ' + have[t] + ' uploaded'; row.classList.add('done'); } catch (e) { }
    }
    lab.classList.remove('busy'); $('#dus', m).textContent = n ? `${n} uploaded` : '';
  });
}
