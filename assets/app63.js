// Staff tasks — the pure rules (no page, no network): the next due date of a repeating task, the list group of a task, when it is due.
// Browser global TSK; Node: require('../assets/app63.js') (tests/tasks.test.js). KEEP IN STEP with tsk_next_due / tsk_due_at in api/tasks.php
// (tests/tasks_cases.json holds the cases both sides are checked against).
const TSK = (() => {
  const REPEATS = ['', 'daily', 'weekly', 'monthly', 'yearly'];
  const REPEAT_NAMES = { '': 'Does not repeat', daily: 'Every day', weekly: 'Every week', monthly: 'Every month', yearly: 'Every year' };
  const PRIORITIES = ['High', 'Normal', 'Low'];
  const STATUSES = ['Open', 'Done', 'Cancelled'];
  const GROUPS = [['overdue', 'Overdue'], ['today', 'Today'], ['tomorrow', 'Tomorrow'], ['later', 'Later'], ['none', 'No date']];
  const DEFAULT_TIME = '09:00'; /* a task with a date and no time is due at 9 in the morning (local) */
  const pad = n => String(n).padStart(2, '0');
  /* 'YYYY-MM-DD' that is a real date, else '' */
  const ymd = v => { const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(v == null ? '' : v).trim()); if (!m) return '';
    const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])); return d.getUTCFullYear() === +m[1] && d.getUTCMonth() === +m[2] - 1 && d.getUTCDate() === +m[3] ? m[0] : ''; };
  const hhmm = v => { const m = /^(\d{1,2}):(\d{2})$/.exec(String(v == null ? '' : v).trim()); return m && +m[1] < 24 && +m[2] < 60 ? pad(+m[1]) + ':' + m[2] : ''; };
  const parts = s => s.split('-').map(Number);
  const fmt = (y, m, d) => `${y}-${pad(m)}-${pad(d)}`;
  const daysIn = (y, m) => new Date(Date.UTC(y, m, 0)).getUTCDate(); /* m = 1..12 */
  function addDays(s, n) { const [y, m, d] = parts(s), x = new Date(Date.UTC(y, m - 1, d + n)); return fmt(x.getUTCFullYear(), x.getUTCMonth() + 1, x.getUTCDate()); }
  /* n months on, the day kept when the month has it, else its last day (31 Jan + 1 = 28 / 29 Feb); day = the series' own day (1..31) */
  function addMonths(s, n, day) { const [y, m, d] = parts(s), t = (m - 1) + n, ny = y + Math.floor(t / 12), nm = ((t % 12) + 12) % 12 + 1;
    return fmt(ny, nm, Math.min(day || d, daysIn(ny, nm))); }
  /* The next due date of a repeating task marked Done: one step after the old due date; when that is still before today, more steps
     until it is today or later. anchorDay = the day of month the series started on (keeps 31st-of-month series on the 31st after a
     short month); 0 = the old due date's day. No old due date = today. '' when the rule is not a repeat, or the date is past `until`. */
  function nextDue(due, rule, today, until, anchorDay) {
    if (!REPEATS.includes(rule) || !rule) return '';
    today = ymd(today); const base = ymd(due) || today; if (!base) return '';
    const day = Math.min(31, Math.max(0, +anchorDay || 0)) || +base.slice(8, 10);
    const step = k => rule === 'daily' ? addDays(base, k) : rule === 'weekly' ? addDays(base, 7 * k) : addMonths(base, (rule === 'monthly' ? 1 : 12) * k, day);
    let k = 1, next = step(1);
    if (today && next < today) {
      if (rule === 'daily' || rule === 'weekly') { const per = rule === 'daily' ? 1 : 7, gap = Math.round((Date.parse(today) - Date.parse(base)) / 864e5); k = Math.max(1, Math.ceil(gap / per)); next = step(k); }
      while (next < today && k < 100000) next = step(++k);
    }
    const u = ymd(until);
    return u && next > u ? '' : next;
  }
  /* when the task is due, local 'YYYY-MM-DD HH:MM' ('' = no date) */
  const dueAt = t => { const d = ymd(t && t.due_date); return d ? d + ' ' + (hhmm(t.due_time) || DEFAULT_TIME) : ''; };
  /* the list group: overdue / today / tomorrow / later / none (no date); done for Done and Cancelled */
  function group(t, today) {
    if (!t || t.status === 'Done' || t.status === 'Cancelled') return 'done';
    const d = ymd(t.due_date); if (!d) return 'none';
    if (d < today) return 'overdue'; if (d === today) return 'today'; if (d === addDays(today, 1)) return 'tomorrow'; return 'later';
  }
  /* open, and the due moment has passed (now = local 'YYYY-MM-DD HH:MM') */
  const isLate = (t, now) => !!t && t.status === 'Open' && !!dueAt(t) && dueAt(t) <= now;
  /* tasks in their groups, in the order shown: due date, time (no time = 09:00), High first, then the oldest */
  function grouped(list, today) {
    const pr = { High: 0, Normal: 1, Low: 2 }, out = {};
    GROUPS.forEach(([k]) => { out[k] = []; }); out.done = [];
    (list || []).forEach(t => out[group(t, today)].push(t));
    const key = t => (dueAt(t) || '9999') + '|' + (pr[t.priority] ?? 1) + '|' + String(+t.id || 0).padStart(10, '0');
    Object.keys(out).forEach(k => { if (k !== 'done') out[k].sort((a, b) => key(a) < key(b) ? -1 : key(a) > key(b) ? 1 : 0); });
    return out;
  }
  /* the checklist as saved: [{t, done}] with text, at most 50 lines of 200 characters */
  const cleanList = v => (Array.isArray(v) ? v : []).map(x => ({ t: String(x && x.t != null ? x.t : '').trim().slice(0, 200), done: x && x.done ? 1 : 0 })).filter(x => x.t).slice(0, 50);
  return { REPEATS, REPEAT_NAMES, PRIORITIES, STATUSES, GROUPS, DEFAULT_TIME, ymd, hhmm, addDays, addMonths, nextDue, dueAt, group, isLate, grouped, cleanList };
})();
if (typeof module !== 'undefined') module.exports = TSK;
