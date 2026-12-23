// Service desk › Duplicate serials (owner, 2026-12-23: "introduce to find duplicate serial number … for inverter and panels", after
// inverter serial ST4323-07506AAB6-DB was found saved for two customers). Every inverter and panel serial saved more than once: in two
// or more customers' plants (most urgent, first), or twice in one plant. Each copy: the customer, which inverter / panel it is, its make
// and size, and when the Plant details were saved and by whom — so the office can check the label on site and correct the wrong one.
// A row opens that customer's Plant details. Spaces, dashes and capital letters are ignored when serials are compared.
// Server: plant/dups (api/plant.php plant_serial_dups). Rules: SVC.dupFilter / dupCounts (app55.js, tests/svc.test.js).
// New duplicates cannot be saved any more (plant/save, the import and the KSEB papers refuse them), so this list only shrinks.

const SDK_DUP = { q: '', kind: '' }; /* kind: '' all, 'Inverter', 'Panel' */

sdkTab('serials', {
  label: 'Duplicate serials', order: 45, show: () => canR('customers'),
  render: async (box, ctx) => {
    const F = SDK_DUP;
    box.innerHTML = `<div class="sdk-filters"><input type="search" id="sdsq" placeholder="Search serial no., customer, phone or place…" value="${esc(F.q)}" aria-label="Search duplicate serials">
      <span id="sdsk" class="sds-kinds" role="group" aria-label="Which serials"></span><span class="sdk-sp"></span>
      <button type="button" class="btn sec sm" id="sdsr"><i class="i i-refresh"></i> Check again</button></div>
     <p class="mut u-fs13 sds-ck" id="sdsck"></p><div id="sdst"><p class="mut">Checking every plant…</p></div>`;
    let d = null;
    const s = n => n === 1 ? '' : 's', num = n => (+n || 0).toLocaleString('en-IN');
    const copy = c => {
      const open = c.customer_id && canR('customers');
      return `<tr class="row${open ? '' : ' sds-off'}"${open ? ` data-id="${+c.customer_id}" title="Open ${esc(c.name)}’s Plant details"` : ''}>
        <td class="sds-c-cu">${c.customer_id ? `<b>${esc(c.name)}</b><small class="mut">${esc([c.phone, c.district].filter(Boolean).join(' · '))}</small>` : `<span class="mut">${esc(c.name)}</span>`}</td>
        <td class="sds-c-at"><b>${esc(c.item)} ${+c.no}</b><small class="mut">of ${+c.of} · saved as <code>${esc(c.serial)}</code></small></td>
        <td class="sds-c-dt">${c.detail ? esc(c.detail) : '<span class="mut">—</span>'}</td>
        <td class="sds-c-sv">${c.updated ? `${esc(dmy(c.updated.slice(0, 10)))}${c.updated_by ? `<small class="mut">by ${esc(c.updated_by)}</small>` : ''}` : '<span class="mut">—</span>'}</td>
        <td class="sds-c-act">${open ? `<button type="button" class="btn sec sm" data-sdsp="${+c.customer_id}"><i class="i i-sun"></i> Plant details</button>` : ''}</td></tr>`;
    };
    const head = g => `<tr class="sdc-grp sds-grp${g.where === 'customers' ? ' sds-x' : ''}"><th colspan="5"><code class="sds-sn">${esc(g.serial)}</code> ${pill(g.kind, g.kind === 'Panel' ? '' : 'b')}
      <small>· ${g.where === 'customers' ? `saved for ${g.customers} customers` : `repeated ${g.copies.length} times in one plant`}</small>
      <small class="sdc-gh">${g.where === 'customers' ? 'One serial belongs to one plant: check the label on site and correct the wrong copy.' : 'The same serial is typed twice in this plant: correct the wrong line.'}</small></th></tr>`;
    const draw = () => {
      if (ctx.stale() || !document.body.contains(box) || !d) return;
      const c = SVC.dupCounts(d.groups), gs = SVC.dupFilter(d.groups, F), k = d.checked || {};
      $('#sdsk', box).innerHTML = [['', 'All', c.all], ['Inverter', 'Inverters', c.Inverter], ['Panel', 'Panels', c.Panel]]
        .map(([v, l, n]) => `<button type="button" class="btn sec sm sdk-chip sdc-chip${F.kind === v ? ' on' : ''}" data-sdsk="${v}" aria-pressed="${F.kind === v}">${l} · ${n}</button>`).join('');
      $('#sdsck', box).textContent = `Checked ${num(k.inverters)} inverter and ${num(k.panels)} panel serial${s(k.panels)} in ${num(k.plants)} plant${s(k.plants)}. Spaces, dashes and capital letters are ignored.`;
      ctx.count(c.all ? `${c.all} duplicate serial${s(c.all)}${c.customers ? ` · ${c.customers} across customers` : ''}` : 'No duplicate serials');
      const empty = !c.all ? 'No duplicate serial numbers. Every inverter and panel serial is saved once.' : 'Nothing matches. Clear the search or pick All.';
      $('#sdst', box).innerHTML = `<div class="card tw"><table class="sdk-tbl sdc-tbl sds-tbl"><thead><tr><th>Customer</th><th>Where</th><th>Make and size</th><th>Plant details saved</th><th class="sds-c-act"></th></tr></thead><tbody>${
        gs.length ? gs.map(g => head(g) + g.copies.map(copy).join('')).join('') : `<tr><td colspan="5" class="mut">${esc(empty)}</td></tr>`}</tbody></table></div>`;
    };
    const load = async () => { try { d = await api('plant', 'dups'); } catch (e) { return; } draw(); };
    const plant = id => { PFT = 'plant'; PFT_ID = +id; location.hash = '#/customers/' + (+id); };
    box.addEventListener('click', e => {
      const k = e.target.closest('[data-sdsk]'); if (k) { F.kind = k.dataset.sdsk; return draw(); }
      if (e.target.closest('#sdsr')) { $('#sdst', box).innerHTML = '<p class="mut">Checking every plant…</p>'; return load(); }
      const b = e.target.closest('[data-sdsp]'); if (b) return plant(b.dataset.sdsp);
      const tr = e.target.closest('tr.row[data-id]'); if (tr && !e.target.closest('a,button,input,label')) plant(tr.dataset.id);
    });
    $('#sdsq', box).oninput = debounce(e => { F.q = e.target.value; draw(); }, 150);
    await load();
  },
});
