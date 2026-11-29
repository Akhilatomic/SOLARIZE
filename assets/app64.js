// Staff tasks — the #/tasks page (tabs My tasks · Given by me · All (managers) · Done; groups Overdue / Today / Tomorrow / Later /
// No date; quick add), the task window (tskOpen) and the small "Tasks" box on a lead, customer or project (tskLinkBox).
// api/tasks.php; the pure rules are TSK (app63.js). #/tasks/<id> opens that task over the list.
const TSKP = { tab: 'mine', q: '', user: '', users: null, usersAt: 0, mgr: 0 };
const TSK_TABS = [['mine', 'My tasks'], ['given', 'Given by me'], ['all', 'All'], ['done', 'Done']];
const TSK_PR = { High: 'r', Normal: '', Low: '' };
async function tskUsers(fresh) {
  if (!fresh && TSKP.users && Date.now() - TSKP.usersAt < 120000) return TSKP.users;
  const r = await api('tasks', 'users'); TSKP.users = r.users || []; TSKP.mgr = +r.manager || 0; TSKP.usersAt = Date.now(); return TSKP.users;
}
/* "30 Nov, 2:30 PM"; inside the Today / Tomorrow groups only the time */
const tskWhen = (d, t, timeOnly) => { if (!d) return ''; const tm = t ? (typeof cbT12 === 'function' ? cbT12(t) : t) : ''; return timeOnly ? tm : dshort(d) + (tm ? ', ' + tm : ''); };
/* what a task is linked to: [icon, text, hash] or null */
function tskLinkOf(t) {
  if (t.project_id) return ['project', (t.project_title || 'Project') + (t.customer_name ? ' · ' + t.customer_name : ''), '#/projects/' + (+t.project_id)];
  if (t.customer_id && !t.lead_id) return ['users', t.customer_name || 'Customer', '#/customers/' + (+t.customer_id)];
  if (t.lead_id) return ['target', 'Lead · ' + (t.lead_name || '#' + t.lead_id), ''];
  if (t.customer_id) return ['users', t.customer_name || 'Customer', '#/customers/' + (+t.customer_id)];
  return null;
}
function tskRow(t, me, g) {
  const open = t.status === 'Open', lk = tskLinkOf(t), when = t.due_date ? tskWhen(t.due_date, t.due_time, g === 'today' || g === 'tomorrow') : '';
  const who = +t.assigned_to !== +me ? `<span><i class="i i-user"></i>${esc(t.assigned_name || '')}</span>` : +t.created_by !== +me ? `<span class="mut">from ${esc(t.created_name || '')}</span>` : '';
  return `<div class="tsk-r${open ? '' : ' tsk-x'}${t.overdue ? ' tsk-od' : ''}" data-tid="${+t.id}" role="button" tabindex="0">
    ${open && t.can_edit ? `<button type="button" class="tsk-ck" data-tdone="${+t.id}" title="Mark done" aria-label="Mark done"><i class="i i-check"></i></button>` : `<span class="tsk-ck tsk-ck-on" aria-hidden="true">${t.status === 'Done' ? '<i class="i i-check"></i>' : ''}</span>`}
    <div class="tsk-rb"><div class="tsk-rt">${esc(t.title)}${t.priority !== 'Normal' ? ' ' + pill(t.priority, TSK_PR[t.priority]) : ''}${t.status === 'Cancelled' ? ' ' + pill('Cancelled') : ''}</div>
     <div class="tsk-rm">${when ? `<span class="${t.overdue ? 'over' : ''}"><i class="i i-clock"></i>${esc(when)}</span>` : ''}${who}${lk ? `<span><i class="i i-${lk[0]}"></i>${esc(lk[1])}</span>` : ''}
      ${t.check_total ? `<span><i class="i i-clipboard"></i>${+t.check_done}/${+t.check_total}</span>` : ''}${t.repeat ? `<span><i class="i i-refresh"></i>${esc(TSK.REPEAT_NAMES[t.repeat] || t.repeat)}</span>` : ''}
      ${t.status === 'Done' && t.done_name ? `<span class="mut">done by ${esc(t.done_name)}</span>` : ''}</div></div>
    <i class="i i-chev tsk-go" aria-hidden="true"></i></div>`;
}
/* Done ticks: the button is read before the await (currentTarget is gone after it) */
async function tskDoneClick(e, after) {
  e.stopPropagation(); const b = e.currentTarget, id = +b.dataset.tdone; b.disabled = true;
  try { const r = await api('tasks', 'done', { id }); toast(r.next_due ? 'Done — the next one is on ' + dshort(r.next_due) : 'Task done'); if (after) after(); } catch (x) { b.disabled = false; }
}

async function pgTasks(id) {
  const nav = ROUTE_N, stale = () => nav !== ROUTE_N || !/^#\/tasks(\/|$)/.test(location.hash || '');
  if (TSKP.tab === 'all' && !TSKP.mgr) { try { await tskUsers(); } catch (e) { } if (!TSKP.mgr) TSKP.tab = 'mine'; }
  const qs = '&' + new URLSearchParams(Object.entries({ tab: TSKP.tab, q: TSKP.q.trim(), user: (TSKP.tab === 'all' || TSKP.tab === 'done') && TSKP.mgr ? TSKP.user : '' }).filter(([, v]) => v !== '')).toString();
  let d; try { d = await api('tasks', 'list', undefined, qs); } catch (e) { return; }
  if (stale()) return;
  TSKP.users = d.users; TSKP.usersAt = Date.now(); TSKP.mgr = +d.manager || 0;
  const c = d.counts || {}, me = d.me, w = canW('tasks'), solo = d.users.length <= 1;
  const tabs = TSK_TABS.filter(([k]) => k !== 'all' || TSKP.mgr), cnt = { mine: c.mine, given: c.given, all: c.all };
  const uOpts = (cur, blank) => (blank ? `<option value="">${esc(blank)}</option>` : '') + d.users.map(u => `<option value="${+u.id}" ${String(cur) === String(u.id) ? 'selected' : ''}>${+u.id === +me ? 'Me (' + esc(u.name) + ')' : esc(u.name)}</option>`).join('');
  $('#main').innerHTML = `<div class="bar pghd"><div class="mut pghd-s" id="tskcnt"></div><span class="sp"></span>${w ? '<button class="btn" id="tsknew" type="button"><i class="i i-plus"></i> New task</button>' : ''}</div>
   <div class="tabs tsk-tabs" role="tablist">${tabs.map(([k, l]) => `<button type="button" role="tab" data-tskt="${k}" class="${TSKP.tab === k ? 'on' : ''}" aria-selected="${TSKP.tab === k}">${esc(l)}${cnt[k] ? ` <span class="tsk-n">${+cnt[k]}</span>` : ''}</button>`).join('')}</div>
   ${w && TSKP.tab !== 'done' ? `<form class="tsk-qa" id="tskqa" autocomplete="off"><input id="tskqt" maxlength="200" placeholder="Add a task… (Enter to save)" aria-label="New task" ${SPELL}>
     <input type="date" id="tskqd" aria-label="Due date" value="${TSKP.tab === 'mine' ? esc(d.today) : ''}">${solo ? '' : `<select id="tskqp" aria-label="Person">${uOpts(me)}</select>`}<button class="btn" type="submit"><i class="i i-plus"></i> Add</button></form>` : ''}
   <div class="tsk-f"><input type="search" id="tskq" placeholder="Search tasks…" value="${esc(TSKP.q)}" aria-label="Search tasks">${TSKP.mgr && (TSKP.tab === 'all' || TSKP.tab === 'done') ? `<select id="tsku" aria-label="Person">${uOpts(TSKP.user, TSKP.tab === 'done' ? 'Given to or by me' : 'Everyone')}</select>` : ''}</div>
   <div id="tsklist"></div>`;
  const rows = d.rows, box = $('#tsklist');
  const label = { mine: 'open task', given: 'open task you gave', all: 'open task', done: 'finished task' }[TSKP.tab];
  $('#tskcnt').textContent = `${rows.length} ${label}${rows.length === 1 ? '' : 's'}${TSKP.tab === 'mine' && c.overdue ? ` · ${c.overdue} overdue` : ''}${TSKP.tab === 'mine' && c.today ? ` · ${c.today} today` : ''}`;
  if (TSKP.tab === 'done') box.innerHTML = rows.length ? `<div class="card tsk-l">${rows.map(t => tskRow(t, me, 'done')).join('')}</div>` : '<p class="mut tsk-empty">Nothing finished yet.</p>';
  else {
    const g = TSK.grouped(rows, d.today);
    box.innerHTML = TSK.GROUPS.filter(([k]) => g[k].length).map(([k, l]) => `<section class="tsk-g tsk-g-${k}"><h3>${esc(l)} <span class="pill ${k === 'overdue' ? 'r' : ''}">${g[k].length}</span></h3>
      <div class="card tsk-l">${g[k].map(t => tskRow(t, me, k)).join('')}</div></section>`).join('')
      || `<p class="mut tsk-empty">${TSKP.q ? 'No tasks match this search.' : TSKP.tab === 'given' ? 'You have not given anyone a task. Choose a person in the box above.' : 'Nothing to do. Type a task above and press Enter.'}</p>`;
  }
  const redraw = () => { if (!stale()) pgTasks(); };
  $$('[data-tskt]').forEach(b => b.onclick = () => { TSKP.tab = b.dataset.tskt; TSKP.user = ''; redraw(); });
  if ($('#tsknew')) $('#tsknew').onclick = () => tskOpen(0, {}, redraw);
  const q = $('#tskq'); let qt = 0; q.oninput = () => { clearTimeout(qt); qt = setTimeout(() => { TSKP.q = q.value; redraw(); }, 300); };
  if ($('#tsku')) $('#tsku').onchange = e => { TSKP.user = e.target.value; redraw(); };
  if ($('#tskqa')) $('#tskqa').onsubmit = async e => {
    e.preventDefault(); const f = e.currentTarget, t = $('#tskqt').value.trim(); if (!t) { $('#tskqt').focus(); return; }
    const btn = $('button[type=submit]', f); btn.disabled = true;
    try { await api('tasks', 'save', { title: t, due_date: $('#tskqd').value, assigned_to: $('#tskqp') ? +$('#tskqp').value : me }); toast('Task added'); redraw(); } catch (x) { btn.disabled = false; }
  };
  box.addEventListener('click', e => { const ck = e.target.closest('[data-tdone]'); if (ck) return;
    const r = e.target.closest('[data-tid]'); if (r) tskOpen(+r.dataset.tid, null, redraw); });
  box.addEventListener('keydown', e => { const r = e.target.closest('[data-tid]'); if (r && e.target === r && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); tskOpen(+r.dataset.tid, null, redraw); } });
  $$('[data-tdone]', box).forEach(b => b.onclick = e => tskDoneClick(e, redraw));
  if (id && /^\d+$/.test(String(id))) tskOpen(+id, null, redraw);
}

/* The task window. id = 0 for a new task; preset = starting values for a new one (link from a lead / customer / project:
   {lead_id | customer_id | project_id, link_label}); after() runs once something changed. */
async function tskOpen(id, preset, after) {
  let t, users;
  try {
    if (id) { const r = await api('tasks', 'get', undefined, '&id=' + id); t = r.task; users = r.users; TSKP.users = users; TSKP.usersAt = Date.now(); }
    else { users = await tskUsers(); t = Object.assign({ id: 0, title: '', notes: '', assigned_to: ME.id, due_date: '', due_time: '', priority: 'Normal', status: 'Open', repeat: '', repeat_until: '', checklist: [], lead_id: null, customer_id: null, project_id: null, can_edit: 1, can_manage: 1 }, preset || {}); }
  } catch (e) { tskUnhash(); return; }
  const edit = !!t.can_edit && canW('tasks'), open = t.status === 'Open', st = { link: { lead_id: t.lead_id || 0, customer_id: t.customer_id || 0, project_id: t.project_id || 0 }, label: '', list: (t.checklist || []).map(x => ({ t: x.t, done: +x.done ? 1 : 0 })) };
  const lk0 = id ? tskLinkOf(t) : null; st.label = preset && preset.link_label ? preset.link_label : lk0 ? lk0[1] : '';
  if (!users.some(u => +u.id === +t.assigned_to) && t.assigned_to) users = users.concat([{ id: t.assigned_to, name: t.assigned_name || 'Someone' }]);
  const dis = edit ? '' : ' disabled';
  const m = modal(`<div class="tsk-w"><div class="tsk-wh"><small class="mut">${id ? 'Task' + (t.status !== 'Open' ? ' · ' + esc(t.status) : '') : 'New task'}</small></div>
   <label for="tskt">What is to be done</label><input id="tskt" maxlength="200" value="${esc(t.title)}"${dis} ${SPELL}>
   <div class="tsk-grid">
    <div><label for="tska">Person</label><select id="tska"${dis || (users.length <= 1 ? ' disabled' : '')}>${users.map(u => `<option value="${+u.id}" ${+u.id === +t.assigned_to ? 'selected' : ''}>${+u.id === +ME.id ? 'Me (' + esc(u.name) + ')' : esc(u.name)}</option>`).join('')}</select></div>
    <div><label for="tskp">Priority</label><select id="tskp"${dis}>${TSK.PRIORITIES.map(p => `<option ${p === t.priority ? 'selected' : ''}>${p}</option>`).join('')}</select></div>
    <div><label for="tskd">Due date</label><input type="date" id="tskd" value="${esc(t.due_date)}"${dis}></div>
    <div><label for="tsktm">Time <span class="mut">(optional)</span></label><input type="time" id="tsktm" value="${esc(t.due_time)}"${dis}></div>
    <div><label for="tskr">Repeat</label><select id="tskr"${dis}>${TSK.REPEATS.map(r => `<option value="${r}" ${r === t.repeat ? 'selected' : ''}>${esc(TSK.REPEAT_NAMES[r])}</option>`).join('')}</select></div>
    <div id="tskub"${t.repeat ? '' : ' hidden'}><label for="tsku2">Until <span class="mut">(optional)</span></label><input type="date" id="tsku2" value="${esc(t.repeat_until)}"${dis}></div>
   </div>
   <label for="tskn">Notes</label><textarea id="tskn" rows="2"${dis} ${SPELL}>${esc(t.notes)}</textarea>
   <label>Linked to</label><div class="tsk-lnk" id="tsklk"></div>
   <label>Checklist</label><div class="tsk-cl" id="tskcl"></div>
   ${edit ? `<div class="tsk-cla"><input id="tskca" maxlength="200" placeholder="Add a checklist line… (Enter)" aria-label="Add a checklist line" ${SPELL}><button type="button" class="btn sec sm" id="tskcab"><i class="i i-plus"></i> Add</button></div>` : ''}
   ${id ? `<p class="mut tsk-meta">Given by ${esc(t.created_name || '—')} · ${esc(dmy(t.created))}${t.status === 'Done' && t.done_name ? ` · done by ${esc(t.done_name)}${t.done_at ? ' on ' + esc(dmy(t.done_at)) : ''}` : ''}${t.parent_id ? ' · repeats' : ''}</p>` : ''}
   <div class="bar tsk-wf">${edit ? `<button class="btn" id="tsksv" type="button">${id ? 'Save' : 'Add task'}</button>` : ''}
    ${id && edit && open ? '<button class="btn ok" id="tskdn" type="button"><i class="i i-check"></i> Done</button>' : ''}
    ${id && edit && !open && (t.status === 'Done' || t.can_manage) ? '<button class="btn sec" id="tskro" type="button"><i class="i i-undo"></i> Reopen</button>' : ''}
    <span class="sp"></span>
    ${id && t.can_manage && open ? '<button class="btn sec" id="tskcx" type="button">Cancel task</button>' : ''}
    ${id && t.can_manage ? '<button class="btn bad" id="tskdl" type="button"><i class="i i-trash"></i> Delete</button>' : ''}</div></div>`);
  m.classList.add('tsk-m');
  /* closed in any way (button, X, a click outside): the address loses the task id, and the list / box redraws if anything changed */
  let changed = false; const done = () => { changed = true; m.remove(); };
  new MutationObserver((x, ob) => { if (document.body.contains(m)) return; ob.disconnect(); tskUnhash(); if (changed && after) after(); }).observe(document.body, { childList: true });
  $('#tskr', m).onchange = e => { $('#tskub', m).hidden = !e.target.value; };
  /* the link: a chip with remove, or a search over leads / customers / projects (find/go, the same rules as Ctrl+K) */
  const drawLink = () => {
    const box = $('#tsklk', m), has = st.link.lead_id || st.link.customer_id || st.link.project_id;
    if (has) { box.innerHTML = `<span class="tsk-chip"><i class="i i-link"></i><span>${esc(st.label || 'Linked record')}</span>${edit ? '<button type="button" class="ib" id="tsklx" title="Remove the link" aria-label="Remove the link"><i class="i i-x"></i></button>' : ''}</span>`;
      if ($('#tsklx', m)) $('#tsklx', m).onclick = () => { st.link = { lead_id: 0, customer_id: 0, project_id: 0 }; st.label = ''; drawLink(); }; return; }
    if (!edit) { box.innerHTML = '<span class="mut">Nothing</span>'; return; }
    box.innerHTML = `<input type="search" id="tsklq" placeholder="Search a lead, customer or project…" aria-label="Link a lead, customer or project" autocomplete="off"><div class="tsk-lr" id="tsklr" hidden></div>`;
    const inp = $('#tsklq', m), out = $('#tsklr', m); let tm = 0, seq = 0;
    inp.oninput = () => { clearTimeout(tm); const v = inp.value.trim(); if (v.length < 2) { out.hidden = true; out.innerHTML = ''; return; }
      tm = setTimeout(async () => { const my = ++seq; let r; try { r = await api('find', 'go', undefined, '&q=' + encodeURIComponent(v)); } catch (e) { return; } if (my !== seq || !document.body.contains(m)) return;
        const hits = [...(r.leads || []).filter(l => !l.customer_id).map(l => ({ k: { lead_id: l.id }, i: 'target', l: 'Lead · ' + l.name, s: [l.phone, l.city].filter(Boolean).join(' · ') })),
          ...(r.customers || []).map(c => ({ k: { customer_id: c.id }, i: 'users', l: c.name, s: [c.phone, c.district].filter(Boolean).join(' · ') })),
          ...(r.projects || []).map(p => ({ k: { project_id: p.id }, i: 'project', l: (p.title || 'Project') + (p.customer ? ' · ' + p.customer : ''), s: p.stage || '' }))];
        out.hidden = false;
        out.innerHTML = hits.length ? hits.map((h, i) => `<button type="button" class="tsk-lh" data-lh="${i}"><i class="i i-${h.i}"></i><span><b>${esc(h.l)}</b>${h.s ? `<small class="mut">${esc(h.s)}</small>` : ''}</span></button>`).join('') : '<p class="mut">Nothing found</p>';
        $$('[data-lh]', out).forEach(b => b.onclick = () => { const h = hits[+b.dataset.lh]; st.link = Object.assign({ lead_id: 0, customer_id: 0, project_id: 0 }, h.k); st.label = h.l; drawLink(); });
      }, 250); };
  };
  /* the checklist: on a saved task every change is kept at once; on a new one with the Add task button */
  const saveList = async () => { if (!id) return; try { await api('tasks', 'checklist', { id, checklist: st.list }); changed = true; } catch (e) { } };
  const drawList = () => {
    $('#tskcl', m).innerHTML = st.list.length ? st.list.map((x, i) => `<div class="tsk-cli${x.done ? ' on' : ''}"><label><input type="checkbox" data-cli="${i}" ${x.done ? 'checked' : ''}${dis}><span>${esc(x.t)}</span></label>${edit ? `<button type="button" class="ib" data-clx="${i}" title="Remove" aria-label="Remove this line"><i class="i i-x"></i></button>` : ''}</div>`).join('') : '<span class="mut">No checklist</span>';
    $$('[data-cli]', m).forEach(c => c.onchange = () => { st.list[+c.dataset.cli].done = c.checked ? 1 : 0; drawList(); saveList(); });
    $$('[data-clx]', m).forEach(b => b.onclick = () => { st.list.splice(+b.dataset.clx, 1); drawList(); saveList(); });
  };
  const addLine = () => { const v = $('#tskca', m).value.trim(); if (!v) return; if (st.list.length >= 50) return sayBad('A checklist has at most 50 lines'); st.list.push({ t: v.slice(0, 200), done: 0 }); $('#tskca', m).value = ''; drawList(); saveList(); $('#tskca', m).focus(); };
  if ($('#tskca', m)) { $('#tskcab', m).onclick = addLine; $('#tskca', m).onkeydown = e => { if (e.key === 'Enter') { e.preventDefault(); addLine(); } }; }
  drawLink(); drawList();
  if ($('#tsksv', m)) $('#tsksv', m).onclick = async e => {
    const b = e.currentTarget, title = $('#tskt', m).value.trim(); if (!title) { $('#tskt', m).focus(); return sayBad('Write what is to be done'); }
    const o = { title, notes: $('#tskn', m).value, assigned_to: +$('#tska', m).value, priority: $('#tskp', m).value, due_date: $('#tskd', m).value, due_time: $('#tskd', m).value ? $('#tsktm', m).value : '',
      repeat: $('#tskr', m).value, repeat_until: $('#tskr', m).value ? $('#tsku2', m).value : '', checklist: st.list, ...st.link };
    if (id) o.id = id;
    b.disabled = true;
    try { await api('tasks', 'save', o); toast(id ? 'Task saved' : 'Task added'); done(); } catch (x) { b.disabled = false; }
  };
  if ($('#tskdn', m)) $('#tskdn', m).onclick = async e => { const b = e.currentTarget; b.disabled = true;
    try { const r = await api('tasks', 'done', { id }); toast(r.next_due ? 'Done — the next one is on ' + dshort(r.next_due) : 'Task done'); done(); } catch (x) { b.disabled = false; } };
  if ($('#tskro', m)) $('#tskro', m).onclick = async e => { const b = e.currentTarget; b.disabled = true; try { await api('tasks', 'reopen', { id }); toast('Task reopened'); done(); } catch (x) { b.disabled = false; } };
  if ($('#tskcx', m)) $('#tskcx', m).onclick = async e => { const b = e.currentTarget; if (!(await ask('Cancel this task?\n\nIt moves to the Done tab as Cancelled. You can reopen it later.'))) return; b.disabled = true;
    try { await api('tasks', 'cancel', { id }); toast('Task cancelled'); done(); } catch (x) { b.disabled = false; } };
  if ($('#tskdl', m)) $('#tskdl', m).onclick = async e => { const b = e.currentTarget; if (!(await ask('Delete this task?\n\nIt goes to the Recycle bin, where it can be restored for a while.'))) return; b.disabled = true;
    try { await api('tasks', 'delete', { id }); toast('Task moved to the Recycle bin'); done(); } catch (x) { b.disabled = false; } };
  setTimeout(() => { const f = $('#tskt', m); if (f && !id) f.focus(); });
}
/* #/tasks/<id> → #/tasks once its window closes (without drawing the page again) */
function tskUnhash() { if (/^#\/tasks\/\d+/.test(location.hash)) history.replaceState(null, '', '#/tasks'); }

/* The "Tasks" box on a lead (modal), customer (profile Overview) and project (Overview): its open tasks and Add task.
   link = { lead_id } | { customer_id } | { project_id }; label = the record's name for the new task's link chip. */
async function tskLinkBox(el, link, label) {
  if (!el || typeof canR !== 'function' || !canR('tasks')) { if (el) el.remove(); return; }
  const k = Object.keys(link).find(x => +link[x]); if (!k) { el.remove(); return; }
  const draw = async () => {
    let d; try { d = await api('tasks', 'list', undefined, `&${k}=${+link[k]}`); } catch (e) { el.innerHTML = ''; return; }
    if (!document.body.contains(el)) return;
    const rows = d.rows || [], show = rows.slice(0, 6);
    el.innerHTML = `<div class="tsk-bh"><h3><i class="i i-todo"></i> Tasks</h3>${rows.length ? `<span class="pill">${rows.length}</span>` : ''}<span class="sp"></span>${canW('tasks') ? '<button type="button" class="btn sec sm" data-tskadd><i class="i i-plus"></i> Add task</button>' : ''}</div>
      ${show.length ? `<div class="tsk-bl">${show.map(t => `<div class="tsk-bi${t.overdue ? ' tsk-od' : ''}" data-tid="${+t.id}" role="button" tabindex="0">${t.can_edit ? `<button type="button" class="tsk-ck" data-tdone="${+t.id}" title="Mark done" aria-label="Mark done"><i class="i i-check"></i></button>` : ''}<span class="tsk-bt">${esc(t.title)}</span>
        <small class="${t.overdue ? 'over' : 'mut'}">${esc([t.due_date ? tskWhen(t.due_date, t.due_time) : '', t.assigned_name].filter(Boolean).join(' · '))}</small></div>`).join('')}</div>${rows.length > show.length ? `<a class="tsk-more" href="#/tasks">and ${rows.length - show.length} more on the Tasks page</a>` : ''}` : '<p class="mut tsk-bn">No open tasks.</p>'}`;
    const addB = $('[data-tskadd]', el); if (addB) addB.onclick = () => tskOpen(0, Object.assign({ link_label: label || '' }, { [k]: +link[k] }), draw);
    $$('[data-tid]', el).forEach(r => { r.onclick = e => { if (!e.target.closest('[data-tdone]')) tskOpen(+r.dataset.tid, null, draw); }; r.onkeydown = e => { if (e.target === r && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); tskOpen(+r.dataset.tid, null, draw); } }; });
    $$('[data-tdone]', el).forEach(b => b.onclick = e => tskDoneClick(e, draw));
  };
  el.classList.add('tsk-box'); await draw();
}
