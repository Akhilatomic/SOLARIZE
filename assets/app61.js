// Service desk — automatic WhatsApp messages (api/service_wa.php): the "WhatsApp messages" part of the settings window (status of the
// WhatsApp connection with the test-number caution, one row per event: on / off, template name, language, the parameters it sends,
// Send test), the WhatsApp log tab (service managers; #/service/wa) with Retry and Send by hand, and sdkWaHand() — click-to-chat with
// the same text when an automatic message could not go (also from the wa_fail bell line, app9.js). Click-to-chat is waOpen (app.js),
// which a Business Associate never gets (they have no Service desk either).
const SDK_WA_ST = { queued: ['Queued', 'b'], sending: ['Sending', 'y'], sent: ['Sent', 'g'], failed: ['Failed', 'r'], skipped: ['Skipped', ''] };
const sdkWaPill = s => { const x = SDK_WA_ST[s] || [s, '']; return pill(x[0], x[1]); };
/* the same clean-up as settings_save (SVC.waTpl / SVC.waLang, app55.js): template names lower case, digits and _; language en, en_US, ml … */
const sdkWaTpl = SVC.waTpl, sdkWaLang = SVC.waLang;
const sdkWaChips = ev => ev.params.map((p, i) => `<span class="sdk-wachip"><b>{{${i + 1}}}</b> ${esc(p.label)}</span>`).join('');

function sdkWaBanner(st) {
  if (!st.on) return `<div class="sdk-wab sdk-wab-off"><i class="i i-alert"></i><div><b>WhatsApp is not set up</b><span>Connect the WhatsApp Business number first (Settings, WhatsApp). Until then each message switched on fails at once, and the technician or the managers get a bell alert to send it by hand.</span></div></div>`;
  if (st.test_mode) return `<div class="sdk-wab sdk-wab-warn"><i class="i i-alert"></i><div><b>Test number${st.display ? ' · ' + esc(st.display) : ''}</b><span>Automatic messages reach only the test recipients until the real business number and approved templates are live.</span></div></div>`;
  return `<div class="sdk-wab sdk-wab-ok"><i class="i i-check"></i><div><b>Connected${st.display ? ' — number ' + esc(st.display) : ''}</b><span>Each message goes out as an approved template. Create it in Meta (WhatsApp Manager, Message templates) with the same name, language and parameters.</span></div></div>`;
}

// ---------- settings window part ----------
/* fills host; resolves to a getter () => {event: {on, template, lang}} or an error text (a message on with no template), or null */
async function sdkWaSettings(host) {
  if (!host) return null;
  host.innerHTML = '<p class="mut u-fs13">Loading the WhatsApp messages…</p>';
  let st; try { st = await api('service', 'wa_status'); } catch (e) { if (document.body.contains(host)) host.innerHTML = '<p class="mut u-fs13">The WhatsApp messages could not be loaded. They stay as they are.</p>'; return null; }
  if (!document.body.contains(host)) return null;
  const ev = {}; st.events.forEach(e => { ev[e.key] = e; });
  host.innerHTML = `<h3 class="sdk-wah"><i class="i i-whatsapp"></i> WhatsApp messages</h3>${sdkWaBanner(st)}
   <p class="mut u-fs13">Switch on the messages the customer should get. Each one needs an approved template in Meta; the numbers {{1}}, {{2}} … in its body are filled in this order.</p>
   <div class="sdk-wal">${st.events.map(e => `<div class="sdk-war" data-wae="${esc(e.key)}">
     <div class="sdk-war-h"><label class="sw sdk-wasw"><input type="checkbox" data-won ${e.on ? 'checked' : ''}><span class="swt"></span><b>${esc(e.label)}</b></label><small class="mut">${esc(e.when)}</small></div>
     <div class="sdk-war-f"><label>Template name<input data-wtp value="${esc(e.template)}" placeholder="${esc(e.suggest)}" maxlength="60" autocomplete="off" spellcheck="false"></label>
      <label class="sdk-walg">Language<input data-wlg value="${esc(e.lang || 'en')}" maxlength="10" autocomplete="off" spellcheck="false"></label>
      <button type="button" class="btn sec sm" data-wat><i class="i i-whatsapp"></i> Send test</button></div>
     <div class="sdk-wachips">${sdkWaChips(e)}</div>
     <details class="sdk-wabody"><summary>Suggested template body</summary><p>${esc(e.body)}</p><small class="mut">If it cannot be sent: ${esc(e.text)}</small></details></div>`).join('')}</div>
   <p class="u-fs13"><a href="#/service/wa" data-walog>Open the WhatsApp log</a></p>`;
  const vals = r => ({ on: $('[data-won]', r).checked ? 1 : 0, template: sdkWaTpl($('[data-wtp]', r).value), lang: sdkWaLang($('[data-wlg]', r).value) });
  $$('[data-wat]', host).forEach(b => b.onclick = () => { const r = b.closest('[data-wae]'), v = vals(r); sdkWaTest(ev[r.dataset.wae], v.template, v.lang); });
  const lg = $('[data-walog]', host); if (lg) lg.onclick = () => { const m = host.closest('.lvmod'); if (m) m.remove(); };
  return () => { const o = {}; $$('[data-wae]', host).forEach(r => { o[r.dataset.wae] = vals(r); });
    const bad = SVC.waOnNoTemplate(o)[0]; return bad ? `Type the template name for “${ev[bad].label}”, or switch it off` : o; };
}

/* Send test: one message with sample values to a chosen customer, at once (the event may still be off) */
async function sdkWaTest(ev, tpl, lang) {
  if (!ev) return;
  if (!tpl) return sayBad('Type the template name first');
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-whatsapp"></i></span><div><h2>Send a test</h2><small>${esc(ev.label)} · ${esc(tpl)} (${esc(lang)})</small></div><button class="lvx" data-wx type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div><label>To the customer</label><div data-wcu></div></div>
    <div class="lvd"><i class="i i-alert"></i> A real WhatsApp message with sample values goes to this customer’s number now. On Meta’s test number only the registered test recipients get it.</div>
    <div class="sdk-wachips">${sdkWaChips(ev)}</div>
    <div data-wres></div>
   </div>
   <div class="lvf"><button class="btn sec" data-wx type="button">Close</button><button class="btn" data-wgo type="button" disabled>Send test</button></div></div>`);
  m.classList.add('lvmod');
  $$('[data-wx]', m).forEach(x => x.onclick = () => m.remove());
  let cust = null; const go = $('[data-wgo]', m);
  await sdkCustField($('[data-wcu]', m), { onPick: c => { cust = c; go.disabled = false; }, onClear: () => { cust = null; go.disabled = true; } });
  go.onclick = async () => { if (!cust) return sayBad('Choose the customer'); go.disabled = true; const res = $('[data-wres]', m);
    res.innerHTML = '<p class="mut u-fs13">Sending…</p>';
    let r; try { r = await api('service', 'wa_test', { event: ev.key, customer_id: cust.id, template: tpl, lang }); } catch (e) { res.innerHTML = ''; go.disabled = false; return; }
    if (!document.body.contains(res)) return;
    const w = r.row || {};
    res.innerHTML = `<div class="sdk-wares">${sdkWaPill(w.status)} ${w.status === 'sent' ? `Sent to +${esc(w.phone)}. Check the phone.` : esc(w.error || 'Not sent')}</div>`;
    go.disabled = false; };
}

// ---------- click-to-chat when an automatic message could not go ----------
/* q = {id: queue row} or {notif: a wa_fail bell line} */
async function sdkWaHand(q) {
  let r; try { r = await api('service', 'wa_fallback', undefined, q && q.notif ? '&notif=' + (+q.notif) : '&id=' + (+(q && q.id))); } catch (e) { return; }
  waOpen({ name: r.name, phone: r.phone, customer_id: r.customer_id, text: r.text, textName: r.label + ' (Service desk)' });
}

// ---------- WhatsApp log tab (service managers) ----------
const SDK_WAF = { status: '', event: '' };
function sdkWaCols(tries) {
  return [
    ['When', r => `${esc(agoStr(r.created))}${r.sent_at ? `<br><small class="mut">sent ${esc(agoStr(r.sent_at))}</small>` : ''}`, 'sdk-c-wwh'],
    ['Customer', r => `${esc(r.customer_name || '—')}${r.phone ? `<br><small class="mut">+${esc(r.phone)}</small>` : ''}${r.ticket_no ? `<br><a href="#/service/${+r.ticket_id}">${esc(r.ticket_no)}</a>` : ''}`],
    ['Message', r => `<b>${esc(r.label)}</b><br><small class="mut">${esc(r.template)} · ${esc(r.lang)}</small>${String(r.ref || '').startsWith('test:') ? ' ' + pill('Test', 'p') : ''}`],
    ['Status', r => `${sdkWaPill(r.status)}${r.status === 'failed' ? `<br><small class="mut">try ${+r.tries} of ${+tries}</small>` : ''}`],
    ['Error', r => r.error ? `<span class="sdk-clip">${esc(r.error)}</span>` : '<span class="mut">—</span>'],
    ['', r => r.status === 'failed' || r.status === 'skipped' ? `<span class="sdk-ra"><button type="button" class="btn sec sm" data-wrt="${+r.id}"><i class="i i-refresh"></i> Retry</button><button type="button" class="btn sec sm" data-whd="${+r.id}"><i class="i i-whatsapp"></i> Send by hand</button></span>` : '', 'sdk-c-ra']];
}
async function sdkWaLog(box, ctx) {
  const F = SDK_WAF, sel = (id, cur, opts) => `<select id="${id}">${opts.map(([v, l]) => `<option value="${esc(v)}" ${String(cur) === String(v) ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select>`;
  box.innerHTML = `<div id="sdkwab"></div><div class="sdk-filters">
     ${sel('sdkwfs', F.status, [['', 'Any status'], ...Object.entries(SDK_WA_ST).map(([k, v]) => [k, v[0]])])}
     <select id="sdkwfe"><option value="">Any message</option></select>
     <button type="button" class="btn sec sm" id="sdkwrun"><i class="i i-refresh"></i> Send what is due now</button></div>
   <div id="sdkwal"><p class="mut">Loading…</p></div>`;
  const load = async () => {
    const qs = '&' + new URLSearchParams(Object.entries({ status: F.status, event: F.event }).filter(([, v]) => v !== '')).toString();
    let d; try { d = await api('service', 'wa_queue_list', undefined, qs); } catch (e) { return; }
    if (ctx.stale() || !document.body.contains(box)) return;
    const c = d.counts || {};
    ctx.count(`${d.rows.length} message${d.rows.length === 1 ? '' : 's'} shown · ${c.sent || 0} sent · ${c.failed || 0} failed${c.queued ? ` · ${c.queued} waiting` : ''}${c.skipped ? ` · ${c.skipped} skipped` : ''}`);
    const fe = $('#sdkwfe', box); if (fe && fe.options.length < 2) { fe.innerHTML = `<option value="">Any message</option>${Object.entries(d.events || {}).map(([k, l]) => `<option value="${esc(k)}" ${F.event === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}`; }
    const wb = $('#sdkwab', box); if (wb) wb.innerHTML = d.on ? '' : sdkWaBanner({ on: 0 });
    const cols = sdkWaCols(d.tries || 3), rows = d.rows, n0 = Math.min(rows.length, LAZY_FIRST);
    const t = $('#sdkwal', box); t.innerHTML = table(cols, rows.slice(0, n0), () => { });
    const tb = $('table', t); if (!tb) return; tb.classList.add('sdk-tbl', 'sdk-watbl');
    if (!rows.length) tb.tBodies[0].innerHTML = `<tr><td colspan="${cols.length}" class="mut">${F.status || F.event ? 'No messages match these filters.' : 'No WhatsApp messages yet. Switch them on in the Service desk settings (gear).'}</td></tr>`;
    let n = n0;
    lazyMore(tb, step => { const next = rows.slice(n, n + step); tb.tBodies[0].insertAdjacentHTML('beforeend', next.map(r => `<tr class="row" data-id="${+r.id}">${cols.map(c => `<td${c[2] ? ` class="${c[2]}"` : ''}>${c[1](r)}</td>`).join('')}</tr>`).join('')); n += next.length; return n < rows.length; }, n < rows.length);
  };
  box.addEventListener('click', async e => {
    const rt = e.target.closest('[data-wrt]'), hd = e.target.closest('[data-whd]');
    if (hd) return sdkWaHand({ id: +hd.dataset.whd });
    if (rt) { rt.disabled = true; try { const r = await api('service', 'wa_retry', { id: +rt.dataset.wrt }); const w = r.row || {}; if (w.status === 'sent') toast('Sent'); else sayBad(w.error || 'Not sent yet'); } catch (x) { } load(); }
  });
  $('#sdkwfs', box).onchange = e => { F.status = e.target.value; load(); };
  $('#sdkwfe', box).onchange = e => { F.event = e.target.value; load(); };
  $('#sdkwrun', box).onclick = async e => { const b = e.currentTarget; b.disabled = true;
    try { const r = await api('service', 'wa_run', {}); toast(r.sent || r.failed ? `${r.sent} sent${r.failed ? ` · ${r.failed} failed` : ''}` : 'Nothing due'); } catch (x) { }
    b.disabled = false; load(); };
  await load();
}
sdkTab('wa', { label: 'WhatsApp log', order: 90, show: b => !!b.can_manage, render: sdkWaLog });
