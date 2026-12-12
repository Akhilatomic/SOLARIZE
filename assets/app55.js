// Service desk — the pure rules (no page, no network): status moves, due-by, overdue, warranty, next AMC visit, low generation,
// bill totals with GST and WhatsApp text. Browser global SVC; Node: require('../assets/app55.js') (tests/svc.test.js).
const SVC = (() => {
  const STATUSES = ['Open', 'Assigned', 'Visit scheduled', 'In progress', 'Waiting for parts', 'Resolved', 'Closed', 'Cancelled'];
  const DONE = ['Resolved', 'Closed', 'Cancelled']; /* not active: never overdue, left out of "Open (all active)" */
  const ACTIVE = STATUSES.filter(s => !DONE.includes(s));
  const PRIORITIES = ['Urgent', 'High', 'Normal', 'Low'];
  const SOURCES = ['Call', 'WhatsApp', 'Walk-in', 'Visit', 'AMC'];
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

  return { visitLayout, visitPlan, vlSort, vlStop, vlRoute, vlDate, vlRange, vlMap, vlTel, WORKS, giveStart, giveVisits, DCR_PERIODS, MONTH_NAMES, dcrPeriod, monthsBetween, agoText, dcrYears, dcrMonths, dcrGroups, dcrCounts, dcrLatest, waTpl, waLang, waOnNoTemplate, CLAIM_STATUSES, CLAIM_ITEMS, CLAIM_FWD, CLAIM_BACK, claimPrev, claimMoves, claimIsBack, claimStep, spareLow, spareStock, feedbackStats, genBackwards, amcEnd, amcInterval, daysBetween, dueTone, billStatus, payNeedsRef, JOB_STATUSES, CHECK_STATES, jobMissing, jobChecklist, jobGroup, STATUSES, DONE, ACTIVE, PRIORITIES, SOURCES, DUE_HOURS, MOVES, WARRANTY_YEARS, canMove, isReopen, dueBy, isOverdue, ymd, addMonths, warranty, nextAmcVisit, lowGen, billTotals, waText };
})();
if (typeof module !== 'undefined') module.exports = SVC;
