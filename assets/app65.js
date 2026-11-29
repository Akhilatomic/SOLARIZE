// Referral tracking — the pure rules (no page, no network): the phone key people are told apart by, the reward amount, the
// status moves, a referrer's totals, the payment and person checks, the list filters.
// Browser global REF; Node: require('../assets/app65.js') (tests/referral.test.js). KEEP IN STEP with ref_phone_key / ref_amount /
// ref_can_move / ref_totals in api/referral.php (tests/referral_cases.json holds the cases both sides are checked against).
const REF = (() => {
  const RATE_DEFAULT = 1000; /* rupees per kW until the admin sets another rate */
  const STATUSES = ['Pending', 'Approved', 'Paid', 'Rejected'];
  const PILL = { Pending: 'y', Approved: 'b', Paid: 'g', Rejected: 'r' };
  const MODES = ['Cash', 'UPI', 'Bank transfer', 'Cheque'];
  /* action => [statuses it starts from, the status after it] */
  const MOVES = { approve: [['Pending'], 'Approved'], pay: [['Approved'], 'Paid'], reject: [['Pending', 'Approved'], 'Rejected'], reopen: [['Rejected'], 'Pending'] };
  const UNDO = { Paid: 'Approved', Approved: 'Pending' }; /* one step back */
  /* a phone as the key: its last 10 digits; '' when it has fewer than 10 */
  const phoneKey = p => { const d = String(p == null ? '' : p).replace(/\D/g, ''); return d.length >= 10 ? d.slice(-10) : ''; };
  /* '7,500' / '₹ 7500' → 7500; '' or not a number → NaN */
  const num = v => { const s = String(v == null ? '' : v).replace(/[,₹\s]/g, ''); return s === '' ? NaN : +s; };
  /* whole rupees: kW × rate (never negative) */
  const amount = (kw, rate) => Math.round(Math.max(0, +kw || 0) * Math.max(0, +rate || 0));
  const canMove = (action, status) => !!MOVES[action] && MOVES[action][0].includes(status);
  /* what the admin can do with a reward in this status, in button order */
  const actions = (status, admin) => !admin ? [] : ['approve', 'pay', 'reject', 'reopen'].filter(a => canMove(a, status)).concat(UNDO[status] ? ['undo'] : []);
  /* earned = approved + paid; due = approved and not paid yet; pending = waiting for approval */
  const totals = rows => (rows || []).reduce((t, r) => { const a = +r.amount || 0; t.n++;
    if (r.status === 'Pending') t.pending += a; if (r.status === 'Approved') { t.earned += a; t.due += a; } if (r.status === 'Paid') { t.earned += a; t.paid += a; }
    return t; }, { n: 0, pending: 0, earned: 0, paid: 0, due: 0 });
  const kwTxt = kw => String(Math.round((+kw || 0) * 100) / 100);
  const rs = n => '₹' + Math.round(+n || 0).toLocaleString('en-IN');
  /* "5 kW × ₹1,000" — or what is missing */
  const calcTxt = (kw, rate) => +kw > 0 ? `${kwTxt(kw)} kW × ${rs(rate)}` : 'kW not set yet';
  const payNeedsRef = mode => mode !== 'Cash';
  /* the same checks as referral/pay, so the form says what is wrong before sending: '' = fine */
  const payCheck = (f, today) => {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(String(f.paid_on || ''))) return 'Enter the date it was paid';
    if (today && f.paid_on > today) return 'The payment date cannot be in the future';
    if (!MODES.includes(f.mode)) return 'Choose how it was paid';
    if (payNeedsRef(f.mode) && !String(f.ref_no || '').trim()) return 'Enter the transaction / cheque number (not needed for Cash)';
    return '';
  };
  /* a typed person: a name; the phone may be empty, else all 10 digits */
  const personCheck = f => {
    if (!String(f.name || '').trim()) return 'Enter the name of the person';
    if (String(f.phone || '').trim() && !phoneKey(f.phone)) return 'Phone: enter all 10 digits, or leave it empty';
    return '';
  };
  /* the amount typed when approving: '' keeps the calculated one; returns { ok, amount, typed } or { ok: false, why } */
  const approveAmount = (text, calc) => {
    const s = String(text == null ? '' : text).trim(), c = Math.round(+calc || 0);
    if (s === '') return c > 0 ? { ok: true, amount: c, typed: false } : { ok: false, why: 'The plant’s kW is not known yet. Type the reward amount.' };
    const v = num(s);
    if (!(v >= 0) || v > 1e9) return { ok: false, why: 'Enter the amount in rupees' };
    if (!(v > 0)) return { ok: false, why: 'The reward amount must be more than zero' };
    return { ok: true, amount: Math.round(v * 100) / 100, typed: Math.abs(v - c) > 0.004 };
  };
  const has = (r, keys, t) => !t || keys.map(k => r[k] == null ? '' : r[k]).join(' ').toLowerCase().includes(t);
  /* rewards: search text + status ('all' or one status) */
  const filter = (rows, q, status) => { const t = String(q || '').trim().toLowerCase();
    return (rows || []).filter(r => (!status || status === 'all' || r.status === status) && has(r, ['customer_name', 'customer_phone', 'referrer_name', 'referrer_phone', 'ref_no', 'district'], t)); };
  /* referrers: search text */
  const filterPeople = (rows, q) => { const t = String(q || '').trim().toLowerCase(); return (rows || []).filter(r => has(r, ['name', 'phone', 'note'], t)); };
  /* the lead form: the source says Referral and nobody is chosen yet → a reminder (never a block) */
  const nudge = (source, referrerId) => String(source || '').trim().toLowerCase() === 'referral' && !(+referrerId > 0);
  /* "Referred 3 customers · 1 lead" for a customer who refers */
  const asTxt = a => { const c = +(a && a.customers) || 0, l = +(a && a.leads) || 0;
    return `Referred ${c} customer${c === 1 ? '' : 's'}${l ? ` · ${l} lead${l === 1 ? '' : 's'}` : ''}`; };
  return { RATE_DEFAULT, STATUSES, PILL, MODES, MOVES, UNDO, phoneKey, num, amount, canMove, actions, totals, kwTxt, rs, calcTxt, payNeedsRef, payCheck, personCheck, approveAmount, filter, filterPeople, nudge, asTxt };
})();
if (typeof module !== 'undefined') module.exports = REF;
