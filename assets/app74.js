// Solarize CRM - Customers list: the rules behind it (no screen code, tests/custlist.test.js). The list itself is pgCustomers in app.js.
const CUL = {
  /* one colour per phase of the project (keys of PIPE, api/pipeline.php); no project yet = grey */
  PH: { feasibility: 'y', feas_pay: 'y', reg_pay: 'y', loan: 'p', pmsg: 'b', customer: 'b', delivery: 'c', structure: 'c', electrical: 'c', kseb_docs: 'c', inspection: 'c', netmeter: 'c', subsidy: 'g', tax_bill: 'g', warranty: 'g', completed: 'g' },
  phase: k => CUL.PH[k] || '',
  /* A name in one style, for the list only: the saved name stays as it is, because it must match the KSEB bill. A name typed all in
     capitals or all in small letters is changed; initials (1-2 letters) and words without a vowel (KSRTC) stay capitals. A mixed name is left alone,
     except for single small initials ("Velamma k"). */
  nice(s) {
    s = String(s == null ? '' : s).trim().replace(/\s+/g, ' ');
    const up = s === s.toUpperCase(), low = s === s.toLowerCase();
    if (up === low) return s.replace(/(^|[\s.])([a-z])(?=$|[\s.])/g, (m, a, b) => a + b.toUpperCase()); /* mixed, or a script without capitals */
    return s.replace(/[A-Za-z]+/g, (w, i) => i && s[i - 1] === "'" && w.length === 1 ? w.toLowerCase() : w.length <= 2 || !/[aeiouy]/i.test(w) ? w.toUpperCase() : w[0].toUpperCase() + w.slice(1).toLowerCase());
  },
  /* whole days since `since` (UTC, as the server writes it); null = not known */
  days(since, now = Date.now()) { const t = since ? Date.parse(String(since).replace(' ', 'T') + (String(since).length > 10 ? 'Z' : 'T00:00:00Z')) : NaN; return isNaN(t) ? null : Math.max(0, Math.floor((now - t) / 864e5)); },
  /* days the customer has been in this stage; without a project: since they were added. Completed: null */
  inStage: (c, now) => c.status === 'Project completed' ? null : CUL.days(c.project_id ? c.stage_since : c.created, now),
  slow: (c, limit, now) => { const d = CUL.inStage(c, now); return d != null && d > limit; },
  /* the feasibility fee is entered in Finance but not paid yet */
  unpaid: (c, x) => c.feas != null && !+c.feas && !(x.feas || {})[c.id] && c.status !== 'Project completed',
  /* the quick filters. x: { feas: FEASX.map, warn: days, slow: days, now } */
  F: {
    exp: (c, x) => { const f = (x.feas || {})[c.id]; return !!f && !f.rf && f.days_left != null && +f.days_left <= x.warn; },
    slow: (c, x) => CUL.slow(c, x.slow, x.now),
    fee: (c, x) => { const f = (x.feas || {})[c.id]; return CUL.unpaid(c, x) || (c.status === 'KSEB feasibility payment' ? !+c.feas && !f : c.status === 'KSEB registration fee payment' ? !(f && f.rf) : false); },
    nocno: c => !String(c.consumer_no || '').trim(),
    new: c => c.status === 'New',
  },
  /* "11 Nov"; another year than this one is written out */
  day(s, now = new Date()) { const d = new Date(String(s || '').slice(0, 10) + 'T00:00:00'); return isNaN(d) ? '' : d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', ...(d.getFullYear() === now.getFullYear() ? {} : { year: 'numeric' }) }); },
};
if (typeof module !== 'undefined') module.exports = CUL;
