// Solarize CRM - Settings › Incentives (owner 2026-12-09: "admin can add new incentive scheme; when users login they get notification;
// on/off"). The admin's schemes: the rates Finance › Incentive works out amounts with, month by month (api/incscheme.php). The switch
// on each scheme is for the sign-in notice only (owner's choice); a scheme pays whether it is announced or not.
// Staff with Incentive access see one notice right after they sign in (not on a reload) with every announced scheme that runs this
// month or starts later. Pure part first (unit tested in tests/incs.test.js).
const INCS = {
  MAX_RATE: 100000, MAX_STEPS: 10,
  MON: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
  ym(v) { const m = /^(\d{4})-(\d{2})$/.exec(String(v || '')); return m ? INCS.MON[+m[2] - 1] + ' ' + m[1] : ''; },
  rs: n => '₹' + Math.round(+n || 0).toLocaleString('en-IN'),
  ord(n) { const t = n % 100; return n + (t >= 11 && t <= 13 ? 'th' : ['th', 'st', 'nd', 'rd'][n % 10] || 'th'); },
  /* "Nov 2026 onwards" / "Nov 2026 – Feb 2027" / "Feb 2027 only" */
  months(s) { const a = INCS.ym(s.start_ym); return !s.end_ym ? a + ' onwards' : s.end_ym === s.start_ym ? a + ' only' : a + ' – ' + INCS.ym(s.end_ym); },
  /* the company-lead steps in words: [{ label: '1st–2nd project', rate: 1000 }, …, { label: '6th onwards', rate }] */
  steps(tiers) {
    let from = 1; return (tiers || []).map(([up, rate]) => {
      const label = up == null ? (from === 1 ? 'Every project' : INCS.ord(from) + ' onwards') : up === from ? INCS.ord(from) + ' project' : INCS.ord(from) + '–' + INCS.ord(up) + ' project';
      const x = { label, rate: +rate }; if (up != null) from = up + 1; return x; });
  },
  /* where a scheme stands this month (now = 'YYYY-MM', cur = id of this month's scheme) */
  state(s, now, cur) {
    if (s.id === cur) return ['Running now', 'g'];
    if (s.start_ym > now) return ['Starts ' + INCS.ym(s.start_ym), 'b'];
    if (s.end_ym && s.end_ym < now) return ['Ended', ''];
    return ['Replaced by a later scheme', ''];
  },
  /* the form, checked like the server (api/incscheme.php incs_check): '' = fine, else the first problem */
  check(f) {
    const ymOk = v => /^\d{4}-(0[1-9]|1[0-2])$/.test(v), num = v => { const s = String(v ?? '').replace(/[,₹\s]/g, ''); return s !== '' && isFinite(s) && +s >= 0 && +s <= INCS.MAX_RATE; };
    if (!String(f.name || '').trim()) return 'Give the scheme a name';
    if (!ymOk(f.start_ym)) return 'Choose the month the scheme starts';
    if (f.end_ym && !ymOk(f.end_ym)) return 'Choose a valid end month, or leave it empty';
    if (f.end_ym && f.end_ym < f.start_ym) return 'The end month is before the start month';
    if (!num(f.own_rate)) return 'Own lead: enter a rate in rupees per kW (0 to 1,00,000)';
    const t = f.tiers || []; if (!t.length) return 'Add at least one step for company leads';
    if (t.length > INCS.MAX_STEPS) return 'At most ' + INCS.MAX_STEPS + ' steps';
    let prev = 0;
    for (let i = 0; i < t.length; i++) {
      if (i < t.length - 1) { const u = +t[i][0]; if (!Number.isInteger(u) || u < 1) return `Step ${i + 1}: enter up to which project of the month it counts`;
        if (u <= prev) return `Step ${i + 1}: each step must go higher than the one before (${prev + 1} or more)`; prev = u; }
      if (!num(t[i][1])) return `Step ${i + 1}: enter a rate in rupees per kW (0 to 1,00,000)`;
    }
    return '';
  },
  /* a start month before this one re-works unpaid amounts of those months: the form says so */
  pastWarn: (start, now) => /^\d{4}-\d{2}$/.test(start || '') && start < now,
  /* the list: the scheme running now, then the ones still to start (soonest first), then the rest (latest first) */
  order(rows, now, cur) {
    const g = s => s.id === cur ? 0 : s.start_ym > now ? 1 : 2;
    return rows.slice().sort((a, b) => g(a) - g(b) || (g(a) === 1 ? a.start_ym.localeCompare(b.start_ym) : b.start_ym.localeCompare(a.start_ym)) || b.id - a.id);
  },
};
if (typeof module !== 'undefined') module.exports = INCS;

/* ---------- Settings › Incentives (admin) ---------- */
async function stgIncSchemes(box) {
  if (!box) return;
  let d; try { d = await api('comm', 'inc_list'); } catch (e) { box.innerHTML = '<p class="mut">The incentive schemes could not be loaded.</p>'; return; }
  if (!box.isConnected) return;
  const reload = () => stgIncSchemes(box), rows = INCS.order(d.rows || [], d.now, d.current);
  const card = s => { const [st, sc] = INCS.state(s, d.now, d.current);
    return `<div class="ics-c${s.id === d.current ? ' on' : ''}" data-ics="${s.id}">
      <div class="ics-h"><div class="ics-t"><b>${esc(s.name)}</b>${pill(st, sc)}<small class="mut">${esc(INCS.months(s))}</small></div>
        <label class="sw ics-sw" title="Show this scheme to staff when they sign in"><span class="ics-swl">Sign-in notice</span><input type="checkbox" data-icn="${s.id}"${+s.notice ? ' checked' : ''} aria-label="Sign-in notice for ${esc(s.name)}"><span class="swt"></span></label></div>
      <div class="ics-r"><div class="ics-k"><span>Own lead</span><b>${INCS.rs(s.own_rate)}/kW</b></div>
        ${INCS.steps(s.tiers).map(x => `<div class="ics-k"><span>Company · ${esc(x.label)}</span><b>${INCS.rs(x.rate)}/kW</b></div>`).join('')}</div>
      ${s.msg ? `<p class="ics-m"><i class="i i-megaphone"></i>${esc(s.msg)}</p>` : ''}
      <div class="ics-f"><small class="mut">${s.updated_by ? 'Changed by ' + esc(s.updated_by) + ' · ' : ''}${dmy(String(s.updated || '').slice(0, 10))}</small><span class="sp"></span>
        <button class="btn sec sm" data-ice="${s.id}"><i class="i i-pencil"></i> Edit</button><button class="btn sec sm" data-icd="${s.id}"><i class="i i-trash"></i> Delete</button></div></div>`; };
  box.innerHTML = `<div class="bar ics-bar"><p class="stg-hint">Each customer's incentive is worked out with the scheme running in the month the customer was won. A new scheme takes over from its start month; amounts already paid on never change.</p><span class="sp"></span>
      <button class="btn" id="icsnew"><i class="i i-plus"></i> New scheme</button></div>
    ${rows.length ? `<div class="ics-l">${rows.map(card).join('')}</div>` : '<p class="mut">No scheme yet. Incentive amounts are typed by hand until one starts.</p>'}
    <p class="stg-hint">Approvals and payments are in <a href="#/comm/incentive">Finance › Incentive</a>.</p>`;
  $('#icsnew', box).onclick = () => incsEdit(null, d.now, reload);
  $$('[data-ice]', box).forEach(b => b.onclick = () => incsEdit(rows.find(s => s.id === +b.dataset.ice), d.now, reload));
  $$('[data-icd]', box).forEach(b => b.onclick = async () => { const s = rows.find(x => x.id === +b.dataset.icd);
    if (!await ask(`Delete the scheme “${s.name}”?\n\nIt goes to the Recycle bin. Amounts not paid on yet in its months are worked out again with the scheme before it, or typed by hand if there is none. Amounts already paid on stay as they are.`)) return;
    await api('comm', 'scheme_delete', { id: s.id }); toast('Scheme deleted — it is in the Recycle bin'); reload(); });
  $$('[data-icn]', box).forEach(c => c.onchange = async () => {
    try { await api('comm', 'scheme_notice', { id: +c.dataset.icn, on: c.checked ? 1 : 0 }); toast(c.checked ? 'Staff will see it when they sign in' : 'Sign-in notice off'); }
    catch (e) { c.checked = !c.checked; } });
}
/* New / Edit scheme window */
function incsEdit(s, now, done) {
  const f = s ? { ...s, tiers: s.tiers.map(t => [...t]) } : { name: '', start_ym: now, end_ym: '', own_rate: '', tiers: [[2, ''], [5, ''], [null, '']], msg: '', notice: 1 };
  const m = modal(`<div class="ics-w"><h3 class="u-mt0">${s ? 'Edit scheme' : 'New incentive scheme'}</h3>
    <label>Name<input id="icn" maxlength="80" value="${esc(f.name)}" placeholder="December push" ${SPELL}></label>
    <div class="two"><label>Starts<input type="month" id="ics" value="${esc(f.start_ym)}"></label><label>Ends <small class="mut">(optional)</small><input type="month" id="ice" value="${esc(f.end_ym)}"></label></div>
    <p class="ics-warn" id="icw" hidden><i class="i i-alert"></i> This scheme starts in a past month. Amounts not paid on yet in those months will be worked out again with these rates.</p>
    <label>Own lead <small class="mut">₹ per kW, every project</small><input id="ico" inputmode="decimal" value="${esc(f.own_rate)}" placeholder="3000"></label>
    <div class="ics-sh"><b>Company leads (Meta / Office)</b><small class="mut">The n-th approved project of the person's month earns its step's rate per kW</small></div>
    <div id="ict"></div><button class="btn sec sm" type="button" id="ica"><i class="i i-plus"></i> Add a step</button>
    <label class="u-mt12">Message to staff <small class="mut">(optional, shown on the sign-in notice)</small><textarea id="icm" rows="2" maxlength="500" placeholder="Target: 10 projects this month" ${SPELL}>${esc(f.msg)}</textarea></label>
    <label class="sw ics-sw ics-swf"><input type="checkbox" id="icon"${+f.notice ? ' checked' : ''}><span class="swt"></span><span>Show it to staff when they sign in</span></label>
    <p class="ics-err" id="icx" hidden></p>
    <div class="bar u-mt12"><span class="sp"></span><button class="btn sec" id="icc" type="button">Cancel</button><button class="btn" id="icok" type="button">${s ? 'Save' : 'Add scheme'}</button></div></div>`);
  const T = f.tiers, read = () => { $$('[data-tu]', m).forEach(i => { T[+i.dataset.tu][0] = i.value === '' ? '' : +i.value; }); $$('[data-tr]', m).forEach(i => { T[+i.dataset.tr][1] = i.value; }); };
  /* each step: "Project 1 to [2]" … the last "Project 6 onwards" (or "Every project" when it is the only one), then ₹ [rate] per kW */
  const from = i => { let a = 1; for (let k = 0; k < i; k++) a = (+T[k][0] || a) + 1; return a; };
  const lbl = i => i === T.length - 1 ? (from(i) === 1 ? 'Every project' : `Project ${from(i)} onwards`) : `Project ${from(i)} to`;
  const labels = () => $$('[data-tl]', m).forEach(s => { s.textContent = lbl(+s.dataset.tl); });
  const draw = () => {
    $('#ict', m).innerHTML = T.map((t, i) => { const last = i === T.length - 1;
      return `<div class="ics-st"><span class="ics-sn" data-tl="${i}">${lbl(i)}</span>
        ${last ? '<span class="ics-gap"></span>' : `<input type="number" min="1" step="1" data-tu="${i}" value="${t[0] ?? ''}" aria-label="Step ${i + 1}: up to which project">`}
        <span class="ics-rs">₹</span><input inputmode="decimal" data-tr="${i}" value="${esc(t[1])}" placeholder="0" aria-label="Step ${i + 1}: rupees per kW"><span class="ics-sn">per kW</span>
        ${T.length > 1 ? `<button class="ib" type="button" data-tx="${i}" title="Remove this step" aria-label="Remove step ${i + 1}"><i class="i i-x"></i></button>` : '<span class="ics-gap0"></span>'}</div>`; }).join('');
    $$('[data-tu]', m).forEach(i => i.oninput = () => { read(); labels(); });
    $$('[data-tx]', m).forEach(b => b.onclick = () => { read(); T.splice(+b.dataset.tx, 1); T[T.length - 1][0] = null; draw(); });
    $('#ica', m).hidden = T.length >= INCS.MAX_STEPS; };
  draw();
  const warn = () => { $('#icw', m).hidden = !INCS.pastWarn($('#ics', m).value, now); }; warn(); $('#ics', m).oninput = warn;
  $('#ica', m).onclick = () => { read(); const prev = T.length > 1 ? +T[T.length - 2][0] || 0 : 0; T[T.length - 1][0] = prev + 1; T.push([null, '']); draw(); };
  $('#icc', m).onclick = () => m.remove();
  $('#icok', m).onclick = async () => { read();
    const v = { id: s ? s.id : 0, name: $('#icn', m).value.trim(), start_ym: $('#ics', m).value, end_ym: $('#ice', m).value, own_rate: $('#ico', m).value,
      tiers: T.map((t, i) => [i === T.length - 1 ? null : +t[0], t[1]]), msg: $('#icm', m).value.trim(), notice: $('#icon', m).checked ? 1 : 0 };
    const err = INCS.check(v), x = $('#icx', m); x.hidden = !err; x.textContent = err; if (err) return;
    const b = $('#icok', m); b.disabled = true;
    try { await api('comm', 'scheme_save', v); m.remove(); toast(s ? 'Scheme saved' : 'Scheme added'); done(); } catch (e) { b.disabled = false; } };
  m.firstElementChild.style.maxWidth = '600px';
  setTimeout(() => $('#icn', m).focus());
}

/* ---------- the sign-in notice (staff) ---------- */
/* the sign-in form sets sessionStorage incNote; boot() calls this once: only the outer window asks, so it shows once */
async function incNoteCheck() {
  if (typeof FRAME !== 'undefined' && FRAME) return;
  let flag = null; try { flag = sessionStorage.getItem('incNote'); sessionStorage.removeItem('incNote'); } catch (e) { }
  if (flag !== '1' || !ME || ME.role === 'admin' || ME.role === 'ba' || !canR('incentive')) return;
  let d; try { d = await api('comm', 'inc_notice'); } catch (e) { return; }
  if (d.rows && d.rows.length) setTimeout(() => incNoteShow(d.rows), 900); /* after the dashboard has drawn */
}
function incNoteShow(list) {
  const one = list.length === 1, mine = typeof canW === 'function' && canW('incentive') ? '#/comm/mine' : '#/comm/incentive';
  const m = modal(`<div class="icn-w"><div class="icn-h"><span class="icn-i"><i class="i i-award"></i></span><div><h3>${one ? (+list[0].current ? 'Incentive scheme' : 'New incentive scheme') : 'Incentive schemes'}</h3>
      <small class="mut">${one ? esc(list[0].name) + ' · ' + esc(INCS.months(list[0])) : list.length + ' schemes to know about'}</small></div></div>
    ${list.map(s => `<div class="icn-s">${one ? '' : `<div class="icn-n"><b>${esc(s.name)}</b>${pill(+s.current ? 'Running now' : 'Starts ' + INCS.ym(s.start_ym), +s.current ? 'g' : 'b')}<small class="mut">${esc(INCS.months(s))}</small></div>`}
      ${s.msg ? `<p class="icn-m">${esc(s.msg)}</p>` : ''}
      <div class="icn-r"><div><span>Own lead</span><b>${INCS.rs(s.own_rate)}/kW</b></div>${INCS.steps(s.tiers).map(x => `<div><span>Company lead · ${esc(x.label)}</span><b>${INCS.rs(x.rate)}/kW</b></div>`).join('')}</div></div>`).join('')}
    <p class="mut icn-f">Paid per kW once the admin approves the customer. Company leads = Meta / Office, counted by your approved projects in the month.</p>
    <div class="bar"><a class="btn sec" href="${mine}" id="icnmy">See my incentive</a><span class="sp"></span><button class="btn" id="icnok" type="button">Got it</button></div></div>`);
  m.firstElementChild.style.maxWidth = '500px'; /* a short notice: a narrower window than the usual 700px */
  $('#icnok', m).onclick = () => m.remove(); $('#icnmy', m).onclick = () => m.remove();
  setTimeout(() => $('#icnok', m).focus());
}
