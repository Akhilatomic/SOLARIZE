// Service desk — the pure rules (no page, no network): status moves, due-by, overdue, warranty, next AMC visit, low generation,
// bill totals with GST and WhatsApp text. Browser global SVC; Node: require('../assets/app55.js') (tests/svc.test.js).
const SVC = (() => {
  const STATUSES = ['Open', 'Assigned', 'Visit scheduled', 'In progress', 'Waiting for parts', 'Resolved', 'Closed', 'Cancelled'];
  const DONE = ['Resolved', 'Closed', 'Cancelled']; /* not active: never overdue, left out of "Open (all active)" */
  const ACTIVE = STATUSES.filter(s => !DONE.includes(s));
  const PRIORITIES = ['Urgent', 'High', 'Normal', 'Low'];
  const SOURCES = ['Call', 'WhatsApp', 'Walk-in', 'Visit', 'AMC', 'QR sticker']; /* KEEP IDENTICAL to SVC_SOURCES in api/service.php */
  const DUE_HOURS = { Urgent: 24, High: 48, Normal: 72, Low: 168 };
  /* Status moves. KEEP IDENTICAL to SVC_MOVES in api/service.php.
     Cancelled from any state that is not Closed; Reopen = back to Open from Resolved, Closed or Cancelled. */
  const MOVES = {
    Open: ['Assigned', 'Visit scheduled', 'In progress', 'Waiting for parts', 'Resolved', 'Cancelled'],
    Assigned: ['Open', 'Visit scheduled', 'In progress', 'Waiting for parts', 'Resolved', 'Cancelled'],
    'Visit scheduled': ['Assigned', 'In progress', 'Waiting for parts', 'Resolved', 'Cancelled'],
    'In progress': ['Visit scheduled', 'Waiting for parts', 'Resolved', 'Cancelled'],
    'Waiting for parts': ['Visit scheduled', 'In progress', 'Resolved', 'Cancelled'],
    Resolved: ['Closed', 'Open', 'Cancelled'],
    Closed: ['Open'],
    Cancelled: ['Open'],
  };
  const WARRANTY_YEARS = 5; /* same as SVC_WARRANTY_YEARS in api/service.php */
  const canMove = (from, to) => from !== to && !!MOVES[from] && MOVES[from].includes(to);
  const isReopen = (from, to) => to === 'Open' && DONE.includes(from);

  const pad = n => String(n).padStart(2, '0');
  /* local date-times are naive text 'YYYY-MM-DD HH:MM' (the server's Asia/Kolkata clock); the sums run in UTC so no daylight-saving step can move them */
  const parseDT = s => { const m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(String(s || '')); return m ? Date.UTC(+m[1], +m[2] - 1, +m[3], +(m[4] || 0), +(m[5] || 0)) : NaN; };
  const fmtDT = ms => { const d = new Date(ms); return `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}-${pad(d.getUTCDate())} ${pad(d.getUTCHours())}:${pad(d.getUTCMinutes())}`; };
  const fmtD = ms => fmtDT(ms).slice(0, 10);
  /* deadline = start + the priority's hours (hoursMap from settings; unknown priority = Normal) → 'YYYY-MM-DD HH:MM', '' for a bad start */
  function dueBy(createdIso, priority, hoursMap) {
    const t = parseDT(createdIso); if (isNaN(t)) return '';
    const map = Object.assign({}, DUE_HOURS, hoursMap || {}), h = Math.max(1, +map[priority] || +map.Normal || 72);
    return fmtDT(t + h * 3600e3);
  }
  /* a ticket is overdue while it is active and its due_by has passed (text compare works on the same format) */
  const isOverdue = (t, nowIso) => !!t && !!t.due_by && !DONE.includes(t.status) && String(t.due_by).slice(0, 16) < String(nowIso || '').slice(0, 16);

  /* a plant date → 'YYYY-MM-DD': 2026-01-31, 31-01-2026, 31/01/2026 or 31.01.2026; '' otherwise */
  function ymd(v) {
    const s = String(v == null ? '' : v).trim(); let y, mo, d, m;
    if ((m = /^(\d{4})-(\d{1,2})-(\d{1,2})/.exec(s))) [y, mo, d] = [+m[1], +m[2], +m[3]];
    else if ((m = /^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})$/.exec(s))) [y, mo, d] = [+m[3], +m[2], +m[1]];
    else return '';
    const t = Date.UTC(y, mo - 1, d), x = new Date(t);
    return x.getUTCFullYear() === y && x.getUTCMonth() === mo - 1 && x.getUTCDate() === d ? fmtD(t) : '';
  }
  /* months later, the day kept or clamped to the month's last day (31 Jan + 1 month = 28/29 Feb) */
  function addMonths(dYmd, n) {
    const s = ymd(dYmd); if (!s) return '';
    const [y, m, d] = s.split('-').map(Number), tot = y * 12 + (m - 1) + (+n || 0), ny = Math.floor(tot / 12), nm = tot - ny * 12;
    const last = new Date(Date.UTC(ny, nm + 1, 0)).getUTCDate();
    return `${ny}-${pad(nm + 1)}-${pad(Math.min(d, last))}`;
  }
  /* in / out of warranty: the plant's warranty_till when given; otherwise WARRANTY_YEARS from commissioned_on (or installed_on);
     'unknown' when the plant has none of these dates */
  function warranty(plantData, todayYmd) {
    const p = plantData || {}, today = ymd(todayYmd); if (!today) return 'unknown';
    let till = ymd(p.warranty_till);
    if (!till) { const from = ymd(p.commissioned_on) || ymd(p.installed_on); if (!from) return 'unknown'; till = addMonths(from, WARRANTY_YEARS * 12); }
    return today <= till ? 'in' : 'out';
  }
  /* the next AMC visit of a contract {start, end, interval_months, status}: interval months after the last visit done, or after
     the start when none was done yet. null when the contract is not Active, has no start, or the visit would fall after its end. */
  function nextAmcVisit(contract, lastDoneYmd) {
    const c = contract || {}; if (c.status && c.status !== 'Active') return null;
    const start = ymd(c.start); if (!start) return null;
    const iv = Math.max(1, Math.round(+c.interval_months || 6)), last = ymd(lastDoneYmd), base = last && last >= start ? last : start;
    let k = 1, next = addMonths(base, iv); const end = ymd(c.end), first = ymd(c.first_visit);
    /* first_visit (Give service, counted from the DCR date): the marks before it are skipped, so no overdue visits on day one */
    while (first && next < first && k < 600) next = addMonths(base, iv * ++k);
    return end && next > end ? null : next;
  }
  /* Give service (Completed work): where a customer's plan starts. From the DCR date while the plan's months still run from it,
     else today (no DCR date, a future one, or the period is over). KEEP IN STEP with 'amc_give' in api/service_amc.php. */
  function giveStart(dcrYmd, planMonths, fromDcr, todayYmd) {
    const d = ymd(dcrYmd), t = ymd(todayYmd), mo = Math.max(1, Math.round(+planMonths || 12));
    return fromDcr && d && d <= t && addMonths(d, mo) >= t ? { start: d, from: 'dcr' } : { start: t, from: 'today' };
  }
  /* the visits a plan gives from its start (first_visit = today skips the past ones): [ymd…] up to the end */
  function giveVisits(startYmd, planMonths, everyMonths, todayYmd) {
    const s = ymd(startYmd), mo = Math.max(1, Math.round(+planMonths || 12)), end = addMonths(s, mo), out = [];
    for (let v = nextAmcVisit({ start: s, end, interval_months: everyMonths, first_visit: todayYmd }); v && out.length < 60; v = nextAmcVisit({ start: s, end, interval_months: everyMonths, first_visit: todayYmd }, v)) out.push(v);
    return out;
  }
  /* low generation between the last two meter readings (cumulative kWh): avg units/day < lowPct % of kWp × unitsPerKwpDay.
     avg is null (and low false) with fewer than two usable readings. avg / expected rounded to 2 decimals. */
  function lowGen(readings, kwp, unitsPerKwpDay, lowPct) {
    const r2 = n => Math.round(n * 100) / 100;
    const expected = r2(Math.max(0, +kwp || 0) * (+unitsPerKwpDay || 4));
    const rs = (readings || []).filter(r => r && ymd(r.date) && isFinite(+r.kwh) && r.kwh !== '' && r.kwh !== null).map(r => ({ date: ymd(r.date), kwh: +r.kwh })).sort((a, b) => a.date < b.date ? -1 : a.date > b.date ? 1 : 0);
    if (rs.length < 2) return { avg: null, expected, low: false };
    const a = rs[rs.length - 2], b = rs[rs.length - 1], days = (parseDT(b.date) - parseDT(a.date)) / 864e5;
    if (days <= 0 || b.kwh < a.kwh) return { avg: null, expected, low: false };
    const avg = r2((b.kwh - a.kwh) / days);
    return { avg, expected, low: expected > 0 && avg < expected * (lowPct == null ? 70 : +lowPct) / 100 };
  }
  /* AMC (app59.js). KEEP IN STEP with api/service_amc.php: a contract's default end = start + months − 1 day (12 months from
     15 Jan 2026 → 14 Jan 2027); the default interval = 12 / visits a year, rounded, 1 to 24 months. */
  function amcEnd(startYmd, months) { const e = addMonths(startYmd, months == null || months === '' ? 12 : +months); if (!e) return ''; return fmtD(parseDT(e) - 864e5); }
  const amcInterval = visitsPerYear => Math.max(1, Math.min(24, Math.round(12 / Math.max(1, +visitsPerYear || 1))));
  /* whole days from a to b (dates 'YYYY-MM-DD'); null when either is not a date */
  const daysBetween = (a, b) => { const x = parseDT(ymd(a)), y = parseDT(ymd(b)); return isNaN(x) || isNaN(y) ? null : Math.round((y - x) / 864e5); };
  /* colour of a visit / end date pill: 'r' past, 'y' within warnDays (30), 'g' later, '' no date */
  function dueTone(dYmd, todayYmd, warnDays) { const n = daysBetween(todayYmd, dYmd); if (n === null) return ''; return n < 0 ? 'r' : n <= (warnDays == null ? 30 : +warnDays) ? 'y' : 'g'; }
  /* bill status from its total and what was paid (same as svc_bill_sync): Cancelled stays; Paid when paid ≥ total; Part paid; Unpaid */
  function billStatus(total, paid, cancelled) { if (cancelled) return 'Cancelled'; const t = +total || 0, p = +paid || 0; return t > 0 && p + 0.005 >= t ? 'Paid' : p > 0 ? 'Part paid' : 'Unpaid'; }
  /* a payment needs its reference number (UTR / cheque / transaction no.) unless it was paid in cash */
  const payNeedsRef = mode => String(mode || '').trim().toLowerCase() !== 'cash';
  /* Bill totals. KEEP IDENTICAL to svc_bill_totals in api/service_amc.php (tests/service_amc_test.php checks the same cases). Rules: each line's amount (qty × rate) is rounded to the paisa; its GST (amount × gst %) is rounded to the paisa
     on that line; taxable and GST are the sums of the lines (2 decimals); total = taxable + GST rounded to the whole rupee (half
     up), and round_off = total − (taxable + GST). All the sums are done in whole paise so no floating-point drift. */
  function billTotals(lines) {
    const paise = x => Math.round((+x || 0) * 100 + (x >= 0 ? 1e-7 : -1e-7));
    let tx = 0, g = 0;
    (lines || []).forEach(l => { if (!l) return; const amt = paise((+l.qty || 0) * (+l.rate || 0)); tx += amt; g += Math.round(amt * (+l.gst || 0) / 100 + 1e-7); });
    const exact = tx + g, total = Math.round(exact / 100) * 100;
    return { taxable: tx / 100, gst: g / 100, total: total / 100, round_off: (total - exact) / 100 };
  }
  /* WhatsApp text: {{1}} {{2}} … from an array (Cloud API template style), or {{name}} from an object; a missing value becomes '' */
  function waText(template, params) {
    const p = params || {};
    return String(template == null ? '' : template).replace(/\{\{\s*([\w.]+)\s*\}\}/g, (m, k) => {
      const v = Array.isArray(p) ? (/^\d+$/.test(k) ? p[+k - 1] : undefined) : p[k];
      return v == null ? '' : String(v);
    });
  }
  /* Jobs (job card, app58.js). KEEP IN STEP with svc_job_missing in api/service.php: what still stops a job from being finished.
     job = { checklist: [{item, state OK|Issue|NA|'', note}], work_done, has_sign (a signature photo is saved), no_sign_reason } */
  const JOB_STATUSES = ['Scheduled', 'In progress', 'Done', 'Cancelled'];
  const CHECK_STATES = ['OK', 'Issue', 'NA'];
  /* ---------- the technician's visit list PDF (owner 2026-12-12: "PDF for technician", picked "Day's visit list") ----------
     d = a service/visit_list answer (+ d.made, the time it was made, as it should print; d.wrap(text, widthMm, sizePt) -> string[] may be
     jsPDF's splitTextToSize, the default estimates; d.measure(text, sizePt, bold) -> mm may be jsPDF's getTextWidth, for the tappable
     areas). mm on A4, text sizes in pt. Returns {pages:[{ops}]}; the caller draws the ops with
     jsPDF. Ops: {t:'text',x,y,s,txt,b?,c?,a?} (a:'r' = right-aligned at x), {t:'line',x1,y1,x2,y2,w}, {t:'box',x,y,w,h},
     {t:'link',x,y,w,h,url} (a tappable area: phone tel:, map). Overdue visits first, then one heading per day (none for a single day);
     a visit is never split over two pages. Never a price: the plan says Free or Chargeable only. */
  const VL_MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sept', 'Oct', 'Nov', 'Dec'], VL_DAY = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  const vlDate = (v, wd) => { const s = ymd(v); if (!s) return ''; const [y, m, dd] = s.split('-').map(Number), w = new Date(Date.UTC(y, m - 1, dd)).getUTCDay();
    return `${wd === false ? '' : VL_DAY[w] + ' '}${dd} ${VL_MON[m - 1]} ${y}`; };
  const vlRange = (a, b) => !b || a === b ? vlDate(a) : `${vlDate(a)} to ${vlDate(b)}`;
  const vlTel = p => { let n = String(p || '').replace(/\D/g, '').replace(/^0+/, ''); if (n.length === 10) n = '91' + n; return n.length >= 10 ? 'tel:+' + n : ''; };
  function vlMap(c) {
    if (c && +c.lat && +c.lng) return `https://maps.google.com/?q=${+c.lat},${+c.lng}`;
    const q = [c && c.address, c && c.district].map(x => String(x || '').trim()).filter(Boolean).join(', ');
    return q ? 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(q) : '';
  }
  /* the day's route (owner 2026-12-12, "build 4"): visits sorted by place (the customer's district), then PIN code, then name; places with no
     name last. A stop for Google Maps is the customer's map pin, else the address. One Maps link takes at most 10 stops (9 on the way and the
     last), so a longer day is split; the first part starts from where the phone is, the next from the last stop before. */
  const vlArea = r => String(((r && r.customer) || {}).district || '').trim();
  const vlSort = rows => rows.slice().sort((a, b) => { const x = vlArea(a).toLowerCase(), y = vlArea(b).toLowerCase(), ca = a.customer || {}, cb = b.customer || {};
    if (!x !== !y) return x ? -1 : 1;
    return x.localeCompare(y) || String(ca.pincode || '').localeCompare(String(cb.pincode || '')) || String(ca.name || '').localeCompare(String(cb.name || '')) || (+a.id - +b.id); });
  const vlStop = c => c && +c.lat && +c.lng ? `${+c.lat},${+c.lng}` : [c && c.address, c && c.district, c && c.pincode].map(x => String(x || '').trim()).filter(Boolean).join(', ');
  function vlRoute(stops) {
    const out = [];
    for (let i = 0; i < stops.length; i += 10) { const part = stops.slice(i, i + 10), way = part.slice(0, -1);
      out.push({ from: i + 1, to: i + part.length, url: 'https://www.google.com/maps/dir/?api=1&travelmode=driving' + (i ? '&origin=' + encodeURIComponent(stops[i - 1]) : '')
        + '&destination=' + encodeURIComponent(part[part.length - 1]) + (way.length ? '&waypoints=' + encodeURIComponent(way.join('|')) : '') }); }
    return out;
  }
  /* the visit list's order and its routes: groups (overdue first, then each day, each sorted by place), the visit numbers, and a route per day
     (the overdue visits ride with the first day) with two stops or more; none for Everyone (several technicians) */
  function visitPlan(d) {
    const rows = d.rows || [], late = vlSort(rows.filter(r => r.overdue)), now = rows.filter(r => !r.overdue), groups = [], num = new Map();
    if (late.length) groups.push({ late: true, date: '', rows: late });
    [...new Set(now.map(r => r.date))].forEach(dt => groups.push({ late: false, date: dt, rows: vlSort(now.filter(r => r.date === dt)) }));
    let k = 0; groups.forEach(g => g.rows.forEach(r => num.set(r.id, ++k)));
    const days = groups.filter(g => !g.late), routes = [];
    if (d.tech !== 'Everyone') (days.length ? days : late.length ? [{ date: d.from, rows: [] }] : []).forEach((g, i) => {
      const lot = i === 0 && late.length ? vlSort([...late, ...g.rows]) : g.rows, on = lot.filter(r => vlStop(r.customer)), off = lot.filter(r => !vlStop(r.customer));
      if (on.length < 2) return;
      routes.push({ date: g.date || d.from, late: i === 0 ? late.length : 0, nums: on.map(r => num.get(r.id)), missing: off.map(r => num.get(r.id)), links: vlRoute(on.map(r => vlStop(r.customer))) }); });
    return { groups, num, routes };
  }
  function visitLayout(d) {
    const M = 12, W = 210, H = 297, R = W - M, BOTTOM = H - 16, LH = 4.3, K = M + 7, V = M + 34, GREY = '#555555', RED = '#c9302c', BLUE = '#0b57d0';
    const wrap = d.wrap || ((t, w, s) => {
      const per = Math.max(1, Math.floor(w / (0.5 * s * 0.3528))), out = []; let cur = '';
      String(t || '').split(/\s+/).filter(Boolean).forEach(word => {
        while (word.length > per) { if (cur) { out.push(cur); cur = ''; } out.push(word.slice(0, per)); word = word.slice(per); }
        if (!cur) cur = word; else if ((cur + ' ' + word).length <= per) cur += ' ' + word; else { out.push(cur); cur = word; }
      });
      if (cur) out.push(cur); return out.length ? out : [''];
    });
    const tw = (t, s, b) => d.measure ? d.measure(String(t || ''), s, !!b) : String(t || '').length * s * 0.3528 * (b ? 0.56 : 0.52); /* text width (mm) */
    const co = d.company || {}, rows = d.rows || [], all = d.tech === 'Everyone', pages = []; let ops, y;
    const text = (x, yy, s, txt, o) => ops.push(Object.assign({ t: 'text', x, y: yy, s, txt: String(txt == null ? '' : txt) }, o));
    const line = (x1, y1, x2, y2, w) => ops.push({ t: 'line', x1, y1, x2, y2, w: w || 0.2 });
    const od = rows.filter(r => r.overdue).length;
    const newPage = () => {
      ops = []; pages.push({ ops }); y = M + 4;
      text(M, y, 13, co.name || '', { b: 1 }); text(R, y, 13, 'VISIT LIST', { b: 1, a: 'r' });
      y += 5; text(M, y, 9, [d.tech, vlRange(d.from, d.to)].filter(Boolean).join(' · '), { c: GREY });
      text(R, y, 9, `${rows.length} visit${rows.length === 1 ? '' : 's'}${od ? ` · ${od} overdue` : ''}`, { a: 'r', c: GREY });
      y += 3; line(M, y, R, y, 0.5); y += 7;
    };
    /* one visit: [label, lines, style] rows, measured first so it never splits */
    const plantTxt = p => { p = p || {};
      const pn = [p.panel_make, p.panel_wattage && p.panel_wattage + ' Wp', +p.panel_count ? '× ' + p.panel_count : ''].filter(Boolean).join(' '), iv = [p.inverter_make, p.inverter_capacity && p.inverter_capacity + ' kW'].filter(Boolean).join(' ');
      return [p.capacity && p.capacity + ' kW', p.system_type, pn && 'Panels: ' + pn, iv && 'Inverter: ' + iv].filter(Boolean).join(' · '); };
    const block = r => {
      const c = r.customer || {}, p = r.plant || {}, f = [], add = (k, v, o) => { if (String(v == null ? '' : v).trim() !== '') f.push([k, wrap(String(v), R - V - 2, 9), o || {}]); };
      add('Customer', c.name, { b: 1 }); add('Phone', [c.phone, c.alt_phone].filter(Boolean).join(' / '), { tel: c.phone ? vlTel(c.phone) : '', tel2: c.alt_phone ? vlTel(c.alt_phone) : '', p1: c.phone || '', p2: c.alt_phone || '' });
      add('Address', [c.address, c.district].filter(Boolean).join(', ')); const map = vlMap(c); if (map) add('Map', 'Open in Google Maps', { url: map, c: BLUE });
      if (c.consumer_no) add('Consumer no.', c.consumer_no);
      add('Plant', plantTxt(p));
      add('DCR / warranty', [p.dcr_date && 'DCR ' + vlDate(p.dcr_date, false), p.warranty === 'in' ? 'In warranty' : p.warranty === 'out' ? 'Out of warranty' : ''].filter(Boolean).join(' · '));
      if (r.plan) { add('Plan', `${r.plan.name} · visit ${r.plan.visit || 1} · ${r.plan.charge}`, { b: 1 }); if (r.plan.includes) add('', r.plan.includes, { c: GREY }); }
      const t = String(r.title || '').trim(), same = !t || t.toLowerCase() === String(r.type || '').toLowerCase() || (r.plan && t.toLowerCase().startsWith(String(r.type || '').toLowerCase()));
      add('Complaint', [same ? '' : t, r.details].filter(Boolean).join(' — '));
      add('Last service', r.last_service ? vlDate(r.last_service, false) : 'None yet', r.last_service ? {} : { c: GREY });
      add('Notes', r.notes); if (all) add('Technician', r.assigned_name || 'Nobody yet', r.assigned_name ? {} : { c: RED });
      return f;
    };
    let cur = null; /* the heading the visits are under: said again, "continued", at the top of the next page */
    const headTxt = (t, c) => { text(M, y, 10, t, { b: 1, c: c || '#1d1d1f' }); y += 2; line(M, y, R, y, 0.3); y += 6; };
    /* area: the place's name over its first visit (kept on the same page as that visit) */
    const visit = (r, k, area) => {
      const f = block(r), h = (area ? 6 : 0) + 6 + f.reduce((a, x) => a + x[1].length * LH, 0) + 4;
      if (y + h > BOTTOM) { newPage(); if (cur) headTxt(cur[0] + ' · continued', cur[1]); }
      if (area) { text(M, y, 8.5, area, { b: 1, c: BLUE }); y += 6; }
      text(M, y, 10, k + '.', { b: 1 }); text(K, y, 10.5, r.type || 'Visit', { b: 1 });
      const sub = [r.overdue && r.date ? 'Was due ' + vlDate(r.date, false) : '', /^(High|Urgent)$/.test(r.priority || '') ? r.priority : '', r.status === 'In progress' ? 'Started' : ''].filter(Boolean).join(' · ');
      if (sub) text(K + tw(r.type || 'Visit', 10.5, 1) + 4, y, 8.5, sub, { b: 1, c: RED });
      text(R - 13, y, 8.5, r.ticket_no || '', { a: 'r', c: GREY }); text(R - 5.2, y, 7, 'Done', { a: 'r', c: GREY }); ops.push({ t: 'box', x: R - 4, y: y - 3.2, w: 4, h: 4 });
      y += 6;
      f.forEach(([lab, ls, o]) => {
        if (lab) text(K, y, 8, lab, { c: GREY });
        ls.forEach((l, i) => { text(V, y + i * LH, 9, l, Object.assign({}, o.b ? { b: 1 } : {}, o.c ? { c: o.c } : {}));
          if (i === 0 && o.url) ops.push({ t: 'link', x: V - 1, y: y - 3.6, w: tw(l, 9, o.b) + 2, h: 5, url: o.url }); });
        if (o.tel) ops.push({ t: 'link', x: V - 1, y: y - 3.6, w: tw(o.p1, 9) + 2, h: 5, url: o.tel });
        if (o.tel2) { const x2 = V + (o.p1 ? tw(o.p1 + ' / ', 9) : 0); ops.push({ t: 'link', x: x2 - 1, y: y - 3.6, w: tw(o.p2, 9) + 2, h: 5, url: o.tel2 }); }
        y += ls.length * LH; });
      y += 1.5; line(M, y, R, y, 0.15); y += 6;
    };
    newPage();
    if (!rows.length) text(M, y, 10, 'No open visits for these days.', { c: GREY });
    const P = visitPlan(d);
    /* the route box on the first page: the stops in order, and the Google Maps link(s) */
    if (P.routes.length) {
      text(M, y, 10, 'Route', { b: 1 }); y += 5.5;
      P.routes.forEach(rt => {
        const many = P.routes.length > 1 || d.from !== d.to;
        wrap(`${many ? vlDate(rt.date) + ' · ' : ''}${rt.nums.length} stops in this order: ${rt.nums.join(', ')}${rt.late ? ` (with ${rt.late} overdue)` : ''}`, R - M, 9).forEach(l => { text(M, y, 9, l); y += LH; });
        let x = M; rt.links.forEach(l => { const t = rt.links.length > 1 ? `Stops ${l.from}–${l.to} in Google Maps` : 'Open the route in Google Maps';
          text(x, y, 9, t, { b: 1, c: BLUE }); ops.push({ t: 'link', x: x - 1, y: y - 3.6, w: tw(t, 9, 1) + 2, h: 5, url: l.url }); x += tw(t, 9, 1) + 8; });
        y += LH;
        if (rt.missing.length) { wrap(`Not on the route (no address or map pin): visit${rt.missing.length > 1 ? 's' : ''} ${rt.missing.join(', ')}`, R - M, 8.5).forEach(l => { text(M, y, 8.5, l, { c: GREY }); y += LH; }); }
        y += 1.5; });
      text(M, y, 7.5, 'Google Maps can reorder the stops: drag them in the route.', { c: GREY }); y += 2.5; line(M, y, R, y, 0.3); y += 7;
    }
    const head = (t, c) => { if (y + 30 > BOTTOM) newPage(); cur = [t, c]; headTxt(t, c); };
    const many = P.groups.filter(g => !g.late).length > 1 || P.groups.some(g => g.late) || d.from !== d.to;
    const areaOf = r => vlArea(r) || 'No place';
    P.groups.forEach(g => {
      if (g.late) head(`Overdue · still open · ${g.rows.length}`, RED); else if (many) head(`${g.date ? vlDate(g.date) : 'No date'} · ${g.rows.length} visit${g.rows.length === 1 ? '' : 's'}`);
      const n = {}; g.rows.forEach(r => { n[areaOf(r)] = (n[areaOf(r)] || 0) + 1; }); const split = Object.keys(n).length > 1; let last = null;
      g.rows.forEach(r => { const a = areaOf(r); visit(r, P.num.get(r.id), split && a !== last ? `${a} · ${n[a]} visit${n[a] === 1 ? '' : 's'}` : ''); last = a; }); });
    pages.forEach((pg, i) => { pg.ops.push({ t: 'text', x: M, y: H - 9, s: 7, txt: d.made ? 'Made ' + d.made : '', c: GREY }, { t: 'text', x: R, y: H - 9, s: 7, txt: `Page ${i + 1} of ${pages.length}`, a: 'r', c: GREY }); });
    return { pages };
  }
  /* the work ticked on the job card (owner 2026-12-12). Same list as SVC_WORKS in api/service.php. */
  const WORKS = ['Periodic maintenance', 'Cleaning', 'Other issue'];
  function jobMissing(job) {
    const j = job || {}, m = [], wk = (j.works || []).filter(w => WORKS.includes(w));
    /* has_sheet: a photo of the filled, signed paper job sheet is on the job (owner 2026-12-12): the checklist and signature are on paper */
    if (!j.has_sheet && !(j.checklist || []).some(c => c && CHECK_STATES.includes(c.state))) m.push('Checklist');
    /* a tick is enough, except 'Other issue', which needs a line saying what it was */
    if (!String(j.work_done == null ? '' : j.work_done).trim() && (!wk.length || wk.includes('Other issue'))) m.push('Work done');
    if (!j.has_sheet && !j.has_sign && String(j.no_sign_reason == null ? '' : j.no_sign_reason).trim().length < 3) m.push('Customer signature');
    return m;
  }
  /* the checklist from the settings items, with the answers already saved kept (matched by item text); saved answers whose item left
     the settings stay at the end so nothing typed is lost */
  function jobChecklist(items, saved) {
    const by = new Map((saved || []).filter(c => c && c.item).map(c => [String(c.item), c]));
    const out = (items || []).map(it => { const c = by.get(String(it)); by.delete(String(it)); return { item: String(it), state: c && CHECK_STATES.includes(c.state) ? c.state : '', note: c ? String(c.note || '') : '' }; });
    by.forEach(c => out.push({ item: String(c.item), state: CHECK_STATES.includes(c.state) ? c.state : '', note: String(c.note || '') }));
    return out;
  }
  /* My jobs: which group a job falls in on a given day — 'today' | 'overdue' | 'upcoming' | 'done' (done or cancelled) */
  function jobGroup(job, todayYmd) {
    const j = job || {}, d = ymd(j.date), t = ymd(todayYmd);
    if (j.status === 'Done' || j.status === 'Cancelled') return 'done';
    if (j.status === 'In progress') return 'today';
    if (!d) return 'upcoming';
    return d === t ? 'today' : d < t ? 'overdue' : 'upcoming';
  }
  /* Warranty claims (app60.js). Claim moves. KEEP IDENTICAL to SVC_CLAIM_FWD / SVC_CLAIM_BACK in api/service_more.php (tests/svc.test.js
     compares them). Forward: anyone who can write; back one step: managers only, and from Closed only to the status it was closed from. */
  const CLAIM_STATUSES = ['Raised', 'Sent to maker', 'Approved', 'Rejected', 'Replacement received', 'Fitted', 'Closed'];
  const CLAIM_ITEMS = ['Panel', 'Inverter', 'Meter', 'Other'];
  const CLAIM_FWD = {
    Raised: ['Sent to maker'],
    'Sent to maker': ['Approved', 'Rejected'],
    Approved: ['Replacement received'],
    Rejected: ['Closed'],
    'Replacement received': ['Fitted'],
    Fitted: ['Closed'],
    Closed: [],
  };
  const CLAIM_BACK = {
    Raised: [],
    'Sent to maker': ['Raised'],
    Approved: ['Sent to maker'],
    Rejected: ['Sent to maker'],
    'Replacement received': ['Approved'],
    Fitted: ['Replacement received'],
    Closed: ['Fitted', 'Rejected'],
  };
  /* the status before the current one, from a claim's log [{status, date, user, note}] */
  const claimPrev = log => { const l = log || []; return l.length >= 2 ? String((l[l.length - 2] || {}).status || '') : ''; };
  function claimMoves(status, manager, from) {
    const m = (CLAIM_FWD[status] || []).slice();
    if (manager) { let b = CLAIM_BACK[status] || []; if (status === 'Closed' && b.includes(from)) b = [from]; m.push(...b); }
    return m;
  }
  const claimIsBack = (from, to) => (CLAIM_BACK[from] || []).includes(to) && !(CLAIM_FWD[from] || []).includes(to);
  /* how far along the happy path a status is (the stepper): Rejected sits where Approved would be */
  const claimStep = st => { const path = ['Raised', 'Sent to maker', 'Approved', 'Replacement received', 'Fitted', 'Closed']; return st === 'Rejected' ? 2 : path.indexOf(st); };
  /* Spares. KEEP IDENTICAL to svc_spare_low in api/service_more.php: low when a minimum is set and the stock is at or below it, or the
     stock went below zero. Stock = the sum of the moves (In +, Adjust ±, Used −). */
  const spareLow = (stock, min) => { const s = +stock || 0, m = +min || 0; return (m > 0 && s <= m + 1e-9) || s < -1e-9; };
  const spareStock = moves => Math.round((moves || []).reduce((t, m) => t + (+(m && m.qty) || 0), 0) * 1000) / 1000;
  /* Feedback: count, rated, average (2 decimals), low (≤ 2) and the count per star, from rows [{rating}] */
  function feedbackStats(rows) {
    const by = { 1: 0, 2: 0, 3: 0, 4: 0, 5: 0 }; let n = 0, sum = 0, low = 0, rated = 0;
    (rows || []).forEach(r => { if (!r) return; n++; const x = +r.rating; if (x >= 1 && x <= 5) { rated++; sum += x; by[Math.round(x)]++; if (x <= 2) low++; } });
    return { count: n, rated, avg: rated ? Math.round(sum / rated * 100) / 100 : null, low, by_stars: by };
  }
  /* a meter reading going backwards against the latest earlier one (or past the next later one): the reason, '' when fine */
  function genBackwards(readings, dateYmd, kwh) {
    const d = ymd(dateYmd), k = +kwh; if (!d || !isFinite(k)) return '';
    const rs = (readings || []).filter(r => r && ymd(r.date)).map(r => ({ date: ymd(r.date), kwh: +r.kwh }));
    const prev = rs.filter(r => r.date < d).sort((a, b) => a.date < b.date ? 1 : -1)[0], next = rs.filter(r => r.date > d).sort((a, b) => a.date < b.date ? -1 : 1)[0];
    return prev && prev.kwh > k ? 'less than ' + prev.date : next && next.kwh < k ? 'more than ' + next.date : '';
  }
  /* automatic WhatsApp settings (app61.js). KEEP IN STEP with settings_save in api/service.php: a template name is lower case letters,
     digits and _; a language code is letters and _ ('en' when none). waOnNoTemplate: the events switched on with no template name. */
  const waTpl = v => String(v == null ? '' : v).trim().toLowerCase().replace(/[^a-z0-9_]/g, '');
  const waLang = v => String(v == null ? '' : v).replace(/[^A-Za-z_]/g, '') || 'en';
  const waOnNoTemplate = wa => Object.keys(wa || {}).filter(k => wa[k] && +wa[k].on && !waTpl(wa[k].template));

  /* ---------- Completed work (app71.js): customers by their DCR certificate date ----------
     Periods count back whole calendar months from today: under 3 months = 'm3', 3 to under 6 = 'm6', 6 to under 12 = 'm12', a year
     or more = 'old'; no DCR date = 'none'. A date in the future (typed wrong) counts as recent. */
  const DCR_PERIODS = [['m3', 'Last 3 months'], ['m6', '3 to 6 months ago'], ['m12', '6 to 12 months ago'], ['old', 'Over a year ago'], ['none', 'No DCR date']];
  const MONTH_NAMES = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  function dcrPeriod(dYmd, todayYmd) {
    const d = ymd(dYmd), t = ymd(todayYmd); if (!d) return 'none'; if (!t || d > addMonths(t, -3)) return 'm3';
    return d > addMonths(t, -6) ? 'm6' : d > addMonths(t, -12) ? 'm12' : 'old';
  }
  /* whole calendar months from a to b (b later): 3 Sep → 2 Dec = 2, 3 Sep → 3 Dec = 3 */
  function monthsBetween(a, b) {
    const x = ymd(a), y = ymd(b); if (!x || !y) return null;
    const [ay, am, ad] = x.split('-').map(Number), [by, bm, bd] = y.split('-').map(Number);
    return (by - ay) * 12 + (bm - am) - (bd < ad && addMonths(x, (by - ay) * 12 + (bm - am)) > y ? 1 : 0);
  }
  /* "3 months ago", "1 year 2 months ago", "12 days ago", "Today"; '' for no date or a date after today */
  function agoText(dYmd, todayYmd) {
    const d = ymd(dYmd), t = ymd(todayYmd); if (!d || !t || d > t) return '';
    if (d === t) return 'Today';
    const m = monthsBetween(d, t), pl = (n, w) => n + ' ' + w + (n === 1 ? '' : 's');
    if (m < 1) { const n = daysBetween(d, t); return n === 1 ? 'Yesterday' : n + ' days ago'; }
    if (m < 12) return pl(m, 'month') + ' ago';
    return pl(Math.floor(m / 12), 'year') + (m % 12 ? ' ' + pl(m % 12, 'month') : '') + ' ago';
  }
  /* the list: f = { q (name, place, phone, consumer no. or DCR no.), period ('' or a DCR_PERIODS key), never (no finished service
     visit yet), sort ('new' newest first | 'old' oldest first) } → [{ key: 'YYYY-MM', label: 'September 2026', rows }…] by DCR month,
     then { key: 'none', label: 'DCR date not entered', rows } (by name) last */
  /* f.year ('2026') and f.month (1–12) narrow by the DCR date itself (owner 2026-12-12: "add DCR date filter by month and year");
     a month without a year = that month in every year (e.g. every September, for yearly check-ups). Either one leaves out customers
     with no DCR date. */
  const dcrYm = (r, f) => { const y = String((f && f.year) || ''), m = +((f && f.month) || 0); if (!y && !m) return true;
    const d = ymd(r && r.dcr_date); return !!d && (!y || d.slice(0, 4) === y) && (!m || +d.slice(5, 7) === m); };
  /* the Year select: [['2026', 19], ['2025', 6]] newest first; the Month select: count per month 1–12 within the chosen year ('' = all years) */
  function dcrYears(rows) { const c = {}; (rows || []).forEach(r => { const d = ymd(r && r.dcr_date); if (d) c[d.slice(0, 4)] = (c[d.slice(0, 4)] || 0) + 1; });
    return Object.keys(c).sort().reverse().map(y => [y, c[y]]); }
  function dcrMonths(rows, year) { const c = Array(13).fill(0); (rows || []).forEach(r => { const d = ymd(r && r.dcr_date); if (d && (!year || d.slice(0, 4) === String(year))) c[+d.slice(5, 7)]++; }); return c; }
  function dcrGroups(rows, f, todayYmd) {
    f = f || {}; const q = String(f.q || '').trim().toLowerCase(), qd = q.replace(/\D/g, ''), low = v => String(v == null ? '' : v).toLowerCase();
    const hit = r => !q || [r.name, r.district, r.consumer_no, r.dcr_no, r.phone].some(v => low(v).includes(q)) || (qd.length >= 4 && [r.phone, r.consumer_no, r.dcr_no].some(v => String(v || '').replace(/\D/g, '').includes(qd)));
    const list = (rows || []).filter(r => r && hit(r) && dcrYm(r, f) && (!f.never || !ymd(r.last_service)) && (!f.period || dcrPeriod(r.dcr_date, todayYmd) === f.period));
    const byName = (a, b) => String(a.name || '').localeCompare(String(b.name || ''), 'en', { sensitivity: 'base' }), old = f.sort === 'old';
    const dated = list.filter(r => ymd(r.dcr_date)).sort((a, b) => { const x = ymd(a.dcr_date), y = ymd(b.dcr_date); return (x === y ? 0 : (x < y) === old ? -1 : 1) || byName(a, b); });
    const none = list.filter(r => !ymd(r.dcr_date)).sort(byName), out = [];
    dated.forEach(r => { const k = ymd(r.dcr_date).slice(0, 7), g = out[out.length - 1];
      if (g && g.key === k) g.rows.push(r); else out.push({ key: k, label: MONTH_NAMES[+k.slice(5) - 1] + ' ' + k.slice(0, 4), rows: [r] }); });
    if (none.length) out.push({ key: 'none', label: 'DCR date not entered', rows: none });
    return out;
  }
  /* how many customers in each period (the cards above the list); all = everyone */
  function dcrCounts(rows, todayYmd) { const c = { all: 0, m3: 0, m6: 0, m12: 0, old: 0, none: 0 }; (rows || []).forEach(r => { if (!r) return; c.all++; c[dcrPeriod(r.dcr_date, todayYmd)]++; }); return c; }
  /* the New ticket picker before anything is typed: the n most recent DCR dates */
  const dcrLatest = (rows, n) => (rows || []).filter(r => r && ymd(r.dcr_date)).sort((a, b) => ymd(b.dcr_date).localeCompare(ymd(a.dcr_date)) || String(a.name || '').localeCompare(String(b.name || ''))).slice(0, n > 0 ? n : 8);

  /* ---------- QR stickers (owner 2026-12-13, "build 5"): the customer scans the sticker on the inverter to report a problem ----------
     qr(text, level): a byte-mode QR code (ISO/IEC 18004), versions 1–10, error correction L / M / Q / H (Q: a quarter of the code may be
     dirty or faded), the mask with the lowest penalty. → { size, version, mask, rows } (rows[y][x] true = dark). Checked with a real
     reader (MuPDF's zxing-cpp) on the sticker PDF; tests/svc.test.js keeps those codes fixed. */
  const QR_ECC = { /* format bits, then per version 1–10: error-correction codewords per block, blocks */
    L: [1, [7, 10, 15, 20, 26, 18, 20, 24, 30, 18], [1, 1, 1, 1, 1, 2, 2, 2, 2, 4]],
    M: [0, [10, 16, 26, 18, 24, 16, 18, 22, 22, 26], [1, 1, 1, 2, 2, 4, 4, 4, 5, 5]],
    Q: [3, [13, 22, 18, 26, 18, 24, 18, 22, 20, 24], [1, 1, 2, 2, 4, 4, 6, 6, 8, 8]],
    H: [2, [17, 28, 22, 16, 22, 28, 26, 26, 24, 28], [1, 1, 2, 4, 4, 4, 5, 6, 8, 8]] };
  const qrMul = (x, y) => { let z = 0; for (let i = 7; i >= 0; i--) { z = (z << 1) ^ ((z >>> 7) * 0x11d); z ^= ((y >>> i) & 1) * x; } return z; };
  const qrDivisor = deg => { const r = new Array(deg).fill(0); r[deg - 1] = 1; let root = 1;
    for (let i = 0; i < deg; i++) { for (let j = 0; j < deg; j++) { r[j] = qrMul(r[j], root); if (j + 1 < deg) r[j] ^= r[j + 1]; } root = qrMul(root, 2); } return r; };
  const qrRem = (data, div) => { const r = div.map(() => 0); data.forEach(b => { const f = b ^ r.shift(); r.push(0); div.forEach((c, i) => { r[i] ^= qrMul(c, f); }); }); return r; };
  const qrRaw = v => { let r = (16 * v + 128) * v + 64; if (v >= 2) { const n = Math.floor(v / 7) + 2; r -= (25 * n - 10) * n - 55; if (v >= 7) r -= 36; } return r; };
  const qrAlign = v => { if (v === 1) return []; const n = Math.floor(v / 7) + 2, size = v * 4 + 17, step = Math.ceil((v * 4 + 4) / (n * 2 - 2)) * 2, r = [6];
    for (let p = size - 7; r.length < n; p -= step) r.splice(1, 0, p); return r; };
  const QR_MASKS = [(x, y) => (x + y) % 2 === 0, (x, y) => y % 2 === 0, x => x % 3 === 0, (x, y) => (x + y) % 3 === 0, (x, y) => (Math.floor(x / 3) + Math.floor(y / 2)) % 2 === 0,
    (x, y) => x * y % 2 + x * y % 3 === 0, (x, y) => (x * y % 2 + x * y % 3) % 2 === 0, (x, y) => ((x + y) % 2 + x * y % 3) % 2 === 0];
  function qr(text, level) {
    const lv = QR_ECC[level] ? level : 'M', [fmt, eccs, blocks] = QR_ECC[lv], bytes = Array.from(new TextEncoder().encode(String(text)));
    let v = 1, cap = 0;
    for (; v <= 10; v++) { cap = Math.floor(qrRaw(v) / 8) - eccs[v - 1] * blocks[v - 1]; if (4 + (v < 10 ? 8 : 16) + bytes.length * 8 <= cap * 8) break; }
    if (v > 10) throw new Error('Too long for a QR code');
    /* the data: mode 0100 (bytes), the count, the bytes, up to 4 zero bits, zeros to a whole byte, then EC 11 EC 11 … */
    const bits = [], put = (val, n) => { for (let i = n - 1; i >= 0; i--) bits.push((val >>> i) & 1); };
    put(4, 4); put(bytes.length, v < 10 ? 8 : 16); bytes.forEach(b => put(b, 8));
    put(0, Math.min(4, cap * 8 - bits.length)); put(0, (8 - bits.length % 8) % 8);
    const data = []; for (let i = 0; i < bits.length; i += 8) data.push(bits.slice(i, i + 8).reduce((a, b) => a * 2 + b, 0));
    for (let p = 0xec; data.length < cap; p ^= 0xec ^ 0x11) data.push(p);
    /* the blocks, each with its Reed–Solomon codewords, then interleaved */
    const nb = blocks[v - 1], el = eccs[v - 1], raw = Math.floor(qrRaw(v) / 8), short = nb - raw % nb, sl = Math.floor(raw / nb), div = qrDivisor(el), bl = [];
    for (let i = 0, k = 0; i < nb; i++) { const d = data.slice(k, k + sl - el + (i < short ? 0 : 1)); k += d.length; const e = qrRem(d, div); if (i < short) d.push(0); bl.push(d.concat(e)); }
    const cw = []; for (let i = 0; i < bl[0].length; i++) bl.forEach((b, j) => { if (i !== sl - el || j >= short) cw.push(b[i]); });
    /* the fixed patterns: timing lines, the three finder squares, the alignment squares, format and version bits */
    const size = v * 4 + 17, M = [], F = [];
    for (let y = 0; y < size; y++) { M.push(new Array(size).fill(false)); F.push(new Array(size).fill(false)); }
    const fn = (x, y, d) => { M[y][x] = d; F[y][x] = true; };
    for (let i = 0; i < size; i++) { fn(6, i, i % 2 === 0); fn(i, 6, i % 2 === 0); }
    [[3, 3], [size - 4, 3], [3, size - 4]].forEach(([cx, cy]) => { for (let dy = -4; dy <= 4; dy++) for (let dx = -4; dx <= 4; dx++) { const x = cx + dx, y = cy + dy, d = Math.max(Math.abs(dx), Math.abs(dy));
      if (x >= 0 && x < size && y >= 0 && y < size) fn(x, y, d !== 2 && d !== 4); } });
    const al = qrAlign(v), na = al.length;
    for (let i = 0; i < na; i++) for (let j = 0; j < na; j++) { if ((i === 0 && j === 0) || (i === 0 && j === na - 1) || (i === na - 1 && j === 0)) continue;
      for (let dy = -2; dy <= 2; dy++) for (let dx = -2; dx <= 2; dx++) fn(al[i] + dx, al[j] + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1); }
    const format = mask => { const d = fmt << 3 | mask; let r = d; for (let i = 0; i < 10; i++) r = (r << 1) ^ ((r >>> 9) * 0x537);
      const b = (d << 10 | r) ^ 0x5412, g = i => ((b >>> i) & 1) === 1;
      for (let i = 0; i <= 5; i++) fn(8, i, g(i)); fn(8, 7, g(6)); fn(8, 8, g(7)); fn(7, 8, g(8)); for (let i = 9; i < 15; i++) fn(14 - i, 8, g(i));
      for (let i = 0; i < 8; i++) fn(size - 1 - i, 8, g(i)); for (let i = 8; i < 15; i++) fn(8, size - 15 + i, g(i)); fn(8, size - 8, true); };
    format(0);
    if (v >= 7) { let r = v; for (let i = 0; i < 12; i++) r = (r << 1) ^ ((r >>> 11) * 0x1f25); const b = v << 12 | r;
      for (let i = 0; i < 18; i++) { const d = ((b >>> i) & 1) === 1, a = size - 11 + i % 3, c = Math.floor(i / 3); fn(a, c, d); fn(c, a, d); } }
    /* the codewords, two columns at a time from the bottom right, up and down in turn (column 6 is the timing line) */
    let n = 0;
    for (let right = size - 1; right >= 1; right -= 2) { if (right === 6) right = 5;
      for (let vert = 0; vert < size; vert++) for (let j = 0; j < 2; j++) { const x = right - j, y = ((right + 1) & 2) === 0 ? size - 1 - vert : vert;
        if (!F[y][x] && n < cw.length * 8) { M[y][x] = ((cw[n >>> 3] >>> (7 - (n & 7))) & 1) === 1; n++; } } }
    /* the mask: each of the 8 tried, the one with the lowest penalty kept (long runs, 2×2 blocks, finder look-alikes, dark / light balance) */
    const apply = m => { for (let y = 0; y < size; y++) for (let x = 0; x < size; x++) if (!F[y][x] && QR_MASKS[m](x, y)) M[y][x] = !M[y][x]; };
    const penalty = () => { let p = 0, dark = 0;
      const line = get => { let run = 0, prev = null, s = '0000';
        for (let k = 0; k < size; k++) { const c = get(k); s += c ? '1' : '0'; if (c === prev) { run++; if (run === 5) p += 3; else if (run > 5) p++; } else { prev = c; run = 1; } }
        s += '0000'; for (let k = 0; k + 11 <= s.length; k++) { const w = s.slice(k, k + 11); if (w === '10111010000' || w === '00001011101') p += 40; } };
      for (let y = 0; y < size; y++) line(x => M[y][x]);
      for (let x = 0; x < size; x++) line(y => M[y][x]);
      for (let y = 0; y < size - 1; y++) for (let x = 0; x < size - 1; x++) { const c = M[y][x]; if (c === M[y][x + 1] && c === M[y + 1][x] && c === M[y + 1][x + 1]) p += 3; }
      M.forEach(r => r.forEach(c => { if (c) dark++; }));
      return p + Math.max(0, Math.ceil(Math.abs(dark * 20 - size * size * 10) / (size * size)) - 1) * 10; };
    let best = 0, low = Infinity;
    for (let m = 0; m < 8; m++) { apply(m); format(m); const p = penalty(); if (p < low) { low = p; best = m; } apply(m); }
    apply(best); format(best);
    return { size, version: v, mask: best, level: lv, rows: M };
  }
  /* the A4 sticker sheet: 8 labels of 99.1 × 67.7 mm, 2 across and 4 down (13.1 mm at the top, 4.65 mm at the sides, 2.5 mm between the
     columns). qrSheet(n, start) → [{ page, x, y }] in mm for n stickers from label `start` (1–8) of the first sheet, then whole sheets */
  const QR_LABEL = { w: 99.1, h: 67.7, top: 13.1, left: 4.65, gap: 2.5, cols: 2, rows: 4 };
  function qrSheet(n, start) { const L = QR_LABEL, per = L.cols * L.rows, out = []; let s = Math.min(per, Math.max(1, Math.floor(+start) || 1)) - 1;
    for (let i = 0; i < n; i++, s++) { const k = s % per; out.push({ page: Math.floor(s / per), x: L.left + (k % L.cols) * (L.w + L.gap), y: L.top + Math.floor(k / L.cols) * L.h }); }
    return out; }

  /* ---------- the monthly service report (app72.js, api/service_digest.php) ---------- */
  /* '2026-12' → 'December 2026' */
  const repMonth = m => { const x = /^(\d{4})-(\d{2})$/.exec(String(m || '')); return x ? MONTH_NAMES[+x[2] - 1] + ' ' + x[1] : ''; };
  /* hours to fix as people say it: "40 minutes", "5.5 hours", "2.3 days"; null → '—' */
  const repHours = h => { if (h === null || h === undefined || h === '' || !isFinite(+h)) return '—'; h = +h;
    if (h < 1) { const n = Math.max(1, Math.round(h * 60)); return n + ' minute' + (n === 1 ? '' : 's'); }
    if (h < 48) { const n = Math.round(h * 10) / 10; return n + ' hour' + (n === 1 ? '' : 's'); }
    const n = Math.round(h / 24 * 10) / 10; return n + ' days'; };
  /* a / b as a whole percent; null when there is nothing to count */
  const repPct = (a, b) => +b > 0 ? Math.round(+a * 100 / +b) : null;
  /* the change against the month before: {text: '+3 vs Nov' | 'Same as Nov' | '', tone: 'g' | 'r' | ''}. up = 'good' | 'bad' | '' (neither).
     unit: '' for counts, '%' for percent points (pts), 'h' for hours (compared as repHours), '★' for ratings (1 decimal) */
  function repDelta(cur, prev, up, prevLabel, unit) {
    if (cur === null || cur === undefined || prev === null || prev === undefined || !isFinite(+cur) || !isFinite(+prev)) return { text: '', tone: '' };
    const c = +cur, p = +prev, lab = prevLabel ? ' vs ' + prevLabel : '';
    const d = unit === '★' ? Math.round((c - p) * 10) / 10 : unit === 'h' ? Math.round((c - p) * 10) / 10 : Math.round(c - p);
    if (!d) return { text: 'Same as ' + (prevLabel || 'before'), tone: '' };
    const sign = d > 0 ? '+' : '−', a = Math.abs(d);
    const txt = unit === '%' ? a + ' pts' : unit === 'h' ? repHours(a) : unit === '★' ? a.toFixed(1) + '★' : String(a);
    return { text: sign + txt + lab, tone: !up ? '' : (d > 0) === (up === 'good') ? 'g' : 'r' };
  }
  /* the bell line of the visit reminder keeps the visit day as 20261214 (notifs.ref_id) → '2026-12-14' */
  const eveDay = n => { const s = String(+n || ''); return /^20\d{6}$/.test(s) ? s.slice(0, 4) + '-' + s.slice(4, 6) + '-' + s.slice(6) : ''; };

  /* Duplicate serials (app73.js, server plant/dups): the groups to show for the kind chip ('' all, 'Inverter', 'Panel') and the search
     (a serial typed with or without spaces / dashes, or a customer's name, phone or place). A mixed group shows under both kinds. */
  const dupSn = s => String(s || '').toLowerCase().replace(/[\s-]+/g, '');
  const dupFilter = (groups, f) => {
    const kind = (f && f.kind) || '', q = String((f && f.q) || '').trim().toLowerCase(), qs = dupSn(q);
    return (groups || []).filter(g => (!kind || g.kind === kind || g.kind === 'Inverter and panel')
      && (!q || (qs && dupSn(g.serial).includes(qs)) || (g.copies || []).some(c => [c.name, c.phone, c.district].some(v => String(v || '').toLowerCase().includes(q)))));
  };
  /* Plant details editor (app12.js): the warning under each serial as it is typed. rows = [{key, serial, label: 'Panel 3'}] (panels,
     inverters, meter); owners = {dupSn: [{name, what}]} from plant/check_serials (other customers' plants). Returns {key: text} for the
     rows to warn: "Already saved for NAME (Inverter 1)" and / or "Also typed for Panel 7" (the same serial twice in this form). */
  const serialMarks = (rows, owners) => {
    const by = {}, out = {}, list = a => a.length > 3 ? a.slice(0, 3).join(', ') + ` and ${a.length - 3} more` : a.length > 1 ? a.slice(0, -1).join(', ') + ' and ' + a[a.length - 1] : a[0];
    (rows || []).forEach(r => { const n = dupSn(r.serial); if (n) (by[n] = by[n] || []).push(r); });
    (rows || []).forEach(r => {
      const n = dupSn(r.serial); if (!n) return;
      const os = ((owners || {})[n] || []).map(o => o.what ? `${o.name} (${o.what})` : o.name), again = by[n].filter(x => x !== r).map(x => x.label), t = [];
      if (os.length) t.push('Already saved for ' + list(os));
      if (again.length) t.push('Also typed for ' + list(again));
      if (t.length) out[r.key] = t.join(' · ');
    });
    return out;
  };
  /* the counts on the chips: every group, the inverter ones, the panel ones, and the ones across customers */
  const dupCounts = groups => (groups || []).reduce((a, g) => { a.all++; if (g.kind !== 'Panel') a.Inverter++; if (g.kind !== 'Inverter') a.Panel++; if (g.where === 'customers') a.customers++; return a; },
    { all: 0, Inverter: 0, Panel: 0, customers: 0 });

  return { dupSn, dupFilter, dupCounts, serialMarks, repMonth, repHours, repPct, repDelta, eveDay, qr, qrSheet, QR_LABEL, visitLayout, visitPlan, vlSort, vlStop, vlRoute, vlDate, vlRange, vlMap, vlTel, WORKS, giveStart, giveVisits, DCR_PERIODS, MONTH_NAMES, dcrPeriod, monthsBetween, agoText, dcrYears, dcrMonths, dcrGroups, dcrCounts, dcrLatest, waTpl, waLang, waOnNoTemplate, CLAIM_STATUSES, CLAIM_ITEMS, CLAIM_FWD, CLAIM_BACK, claimPrev, claimMoves, claimIsBack, claimStep, spareLow, spareStock, feedbackStats, genBackwards, amcEnd, amcInterval, daysBetween, dueTone, billStatus, payNeedsRef, JOB_STATUSES, CHECK_STATES, jobMissing, jobChecklist, jobGroup, STATUSES, DONE, ACTIVE, PRIORITIES, SOURCES, DUE_HOURS, MOVES, WARRANTY_YEARS, canMove, isReopen, dueBy, isOverdue, ymd, addMonths, warranty, nextAmcVisit, lowGen, billTotals, waText };
})();
if (typeof module !== 'undefined') module.exports = SVC;
