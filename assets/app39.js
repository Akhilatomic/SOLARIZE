// Solarize CRM - AF/RF: "AF demanded", the days left once the feasibility (AF) is paid, "RF demanded", then "RF paid" once the registration fee is paid — wherever a customer or project appears.
// A KSEB feasibility payment is valid for a set number of days (Settings › Rules); the registration fee has to be paid
// before it runs out. The server lists every customer whose feasibility clock is still running (fees/feas_left: paid,
// registration fee not paid yet, project not completed). Any element with data-feas="<customer id>" gets the pill;
// a MutationObserver fills pills drawn later, so a page only has to print the empty element.
const FEASX = { map: null, at: 0, busy: null, on: false,
  /* pure: wording and colour for `left` days (negative = expired); warn = days before expiry to turn red */
  text(left, warn) {
    left = Math.trunc(+left); const d = n => n + ' day' + (n === 1 ? '' : 's');
    if (left < 0) return { t: 'Feasibility expired ' + d(-left) + ' ago', c: 'r' };
    if (left === 0) return { t: 'Feasibility expires today', c: 'r' };
    return { t: 'Feasibility · ' + d(left) + ' left', c: left <= (warn == null ? 3 : warn) ? 'r' : left <= 10 ? 'y' : 'g' };
  },
  /* pure: sort key for a list ordered by feasibility expiry — expired first, then the fewest days left; customers with no
     running feasibility (not paid yet, or the registration fee already paid) come after, in the order they already had */
  order(map, id) { const f = (map || {})[id]; return f && !f.rf && f.days_left != null ? +f.days_left : 1e7; },
  /* pure: the pill for one customer: f = their entry from fees/feas_left, dem = {k: 'AF'|'RF', on} when KSEB demanded a fee that is not
     paid yet; short = inside the AF/RF column. sub / sc: the feasibility days left (and colour) that go with "RF demanded" */
  label(f, warn, short, dem) {
    if (f && f.rf) return { t: 'RF paid', c: 'g', i: 'check' };
    let x = null;
    if (f) { x = FEASX.text(f.days_left, warn); x.i = 'clock';
      if (short) { const n = Math.trunc(+f.days_left), d = Math.abs(n) + ' day' + (Math.abs(n) === 1 ? '' : 's'); x.t = n < 0 ? 'Expired ' + d : n ? d + ' left' : 'Expires today'; } } /* the details are in the hover text */
    if (!dem || (f && dem.k !== 'RF')) return x;
    const o = { t: dem.k + ' demanded', c: 'b', i: 'receipt' }; if (x) { o.sub = short ? 'AF ' + x.t.charAt(0).toLowerCase() + x.t.slice(1) : x.t; o.sc = x.c; }
    return o;
  } };
if (typeof module !== 'undefined') module.exports = FEASX;

const feasSpot = cid => +cid ? `<span class="fxl" data-feas="${+cid}"></span>` : ''; /* put this where the pill should appear */
const FXNO = { 1: '<span class="pill y" title="On Finance › Feasibility fee, not demanded or paid yet">AF not paid</span>', 0: '<span class="mut" title="Feasibility fee (AF) not paid yet">—</span>' };
const feasCol = (cid, unpaid) => +cid ? `<span class="fxl fxc" data-feas="${+cid}" data-fxc="${unpaid ? 2 : 1}">${FXNO[unpaid ? 1 : 0]}</span>` : '<span class="mut">—</span>'; /* the cell of an AF/RF column; unpaid = the fee is on the Finance list, not paid */
function feasPaint() {
  if (!FEASX.map) return;
  const fd = d => d ? new Date(d + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '';
  document.querySelectorAll('[data-feas]').forEach(el => {
    const f = FEASX.map[el.dataset.feas], dem = (FEASX.map.dem || {})[el.dataset.feas], col = !!el.dataset.fxc, key = (f ? (f.rf ? 'rf|' + f.rf_on : f.days_left + '|' + f.expires) : '-') + (dem ? '|' + dem.k + dem.on : '');
    if (el.dataset.fx === key) return; el.dataset.fx = key;
    const x = FEASX.label(f, typeof RULE === 'function' ? RULE('feas_alert_days') : 3, col, dem);
    if (!x) { el.innerHTML = col ? FXNO[el.dataset.fxc === '2' ? 1 : 0] : ''; return; }
    const tip = [f && f.rf ? 'Registration fee (RF) paid' + (f.rf_on ? ' on ' + fd(f.rf_on) : '') : '',
      dem && x.i === 'receipt' ? `${dem.k === 'RF' ? 'Registration fee (RF)' : 'Feasibility fee (AF)'} demanded by KSEB${dem.on ? ' on ' + fd(dem.on) : ''}, not paid yet.` : '',
      f && !f.rf ? `${FEASX.text(f.days_left).t}. Feasibility fee (AF) paid ${fd(f.paid_on)} · ${f.days_left < 0 ? 'expired' : 'expires'} ${fd(f.expires)}. ${f.days_left < 0 ? 'Renew the feasibility payment.' : 'Pay the KSEB registration fee (RF) before then.'}` : ''].filter(Boolean).join(' ');
    el.innerHTML = `<span class="pill ${x.c} fxp" title="${esc(tip)}"><i class="i i-${x.i}"></i>${esc(x.t)}</span>${x.sub ? `<small class="fxs ${x.sc}" title="${esc(tip)}">${esc(x.sub)}</small>` : ''}`;
  });
}
/* a fee was changed in Finance: read the statuses again here and, through localStorage, in the other open tabs of the CRM */
function feasTouch() { try { localStorage.feasAt = Date.now(); } catch (e) { } return feasLoad(true); }
async function feasLoad(force) {
  if (!canR('customers') && !canR('projects')) return;
  if (!force && FEASX.map && Date.now() - FEASX.at < 300000) return feasPaint();
  if (!FEASX.busy) FEASX.busy = (async () => { try { FEASX.map = (await api('fees', 'feas_left')) || {}; FEASX.at = Date.now(); } catch (e) { } FEASX.busy = null; feasPaint(); })();
  return FEASX.busy;
}
/* called from boot(): load once, repaint when pages draw, refresh every 5 minutes and when the tab is looked at again */
function startFeas() {
  feasLoad(true);
  if (FEASX.on) return; FEASX.on = true;
  let t = 0; new MutationObserver(() => { clearTimeout(t); t = setTimeout(feasPaint, 80); }).observe(document.body, { childList: true, subtree: true });
  setInterval(() => { if (!document.hidden) feasLoad(); }, 300000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) feasLoad(); });
  addEventListener('storage', e => { if (e.key === 'feasAt') feasLoad(true); });
}
