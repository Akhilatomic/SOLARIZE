/* Audit log (System menu, also Admin panel › Audit log): who did what in the CRM, one day at a time, the last 20 days, newest first.
   Every change anyone makes is recorded by the server (api/auditlog.php): the record, the fields that changed (old → new), sign-ins,
   and who opened which customer page or lead.
   Seen by the admin, roles with View on "Audit log" in Settings › User access (assistant manager by default) and the people the
   admin ticks under "Who can see this". CSS: .adt-* in app2.css. */
let ALF = { day: '', q: '', who: '', area: '', kind: '' }; /* kind: '' everything, 'chg' changes only, 'view' opens only */
const ALT = new Intl.DateTimeFormat('en-IN', { hour: 'numeric', minute: '2-digit' }); /* built once (speed) */
const ALD = new Intl.DateTimeFormat('en-GB', { weekday: 'short', day: 'numeric', month: 'short' });
const ALOG_AREA = { leads: 'Leads', customers: 'Customers', profile: 'Customers', plant: 'Customers', notes: 'Notes', projects: 'Projects', pipeline: 'Projects', checklist: 'Checklists',
  quotes: 'Quotations', qm: 'Quotations', quote_sign: 'Quotations', payments: 'Payments', receipts: 'Payments', gen: 'Bills & papers', acc: 'Accounts', fees: 'Finance', comm: 'Incentive', commissions: 'Incentive',
  referral: 'Referrals', referrers: 'Referrals', referral_rewards: 'Referrals', subsidy: 'Subsidy', kseb: 'KSEB documentation', bank: 'Bank documentation', survey: 'Site survey', surveys: 'Site survey',
  service: 'Service desk', tickets: 'Service desk', wa_queue: 'Service desk', tasks: 'Tasks', notfe: 'NOT-Fe', associates: 'Business Associates', calendar: 'Calendar', events: 'Calendar', hr: 'Attendance & leave', attendance: 'Attendance & leave', leaves: 'Attendance & leave',
  wa: 'WhatsApp', whatsapp: 'WhatsApp', messages: 'WhatsApp', mail: 'Email', disc: 'Discussions', files: 'Documents', folder: 'Folder', datasheets: 'Folder', ds_folders: 'Folder',
  meta: 'Meta Ads', ads: 'Meta Ads', campaigns: 'Meta Ads', ad_spend: 'Meta Ads', import: 'Import', settings: 'Settings', admin: 'Users', users: 'Users', user: 'My account',
  trash: 'Recycle bin', reset: 'Data & backup', system: 'Data & backup', sec: 'Security', security: 'Security', auth: 'Sign-in', app: 'Phone app', alog: 'Audit log' };
const ALOG_THING = Object.assign({}, RECENT_THING, { associates: 'a business associate', users: 'a user', login_walls: 'a sign-in wallpaper', tasks: 'a task', notes: 'a note', commissions: 'an incentive', campaigns: 'a campaign', ad_spend: 'ad spend', settings: 'settings' });
const ALOG_WORDS = { loan_follow: 'followed up a loan with the bank for', quote_follow: 'gave a quotation to a lead', assoc_convert: 'converted a lead to Business Associate', assoc_back: 'moved a Business Associate back to Leads', notfe_move: 'moved a lead to NOT-Fe', notfe_check: 'checked a transformer again', notfe_told: 'informed a NOT-Fe customer', notfe_back: 'moved a lead back from NOT-Fe', ack: 'took a new lead off "New leads"', login: 'signed in', logout: 'signed out', login_failed: 'typed a wrong password', login_locked: 'was locked out after wrong passwords', password: 'changed their password', setup: 'set up the CRM',
  user_save: 'saved a user', user_signout: 'signed a user out everywhere', user_delete: 'deleted a user', export: 'exported a list', restore: 'restored a backup', alog_people: 'changed who can see the audit log',
  mail_send: 'sent an email', mail_setup: 'connected a mailbox', mail_update: 'updated a mailbox', mail_remove: 'removed a mailbox', mail_move: 'moved a mailbox', mail_delete: 'deleted emails', mail_att: 'opened an email attachment',
  sync: 'brought in new leads', docs_expired: 'moved old documents to the Recycle bin', leads_autolost: 'marked unattended leads Lost', leads_unlocked: 'unlocked claimed leads', leads_given_back: 'gave typed-in leads back',
  own_email_removed: 'took the company email off a record', download: 'downloaded a file', download_all: 'downloaded all documents', kyc_pdf: 'made a KYC PDF', kseb_login_view: 'looked at a KSEB password',
  doc_autosave: 'saved a paper to documents', approved_quote: 'uploaded an approved quotation', tax_bill: 'saved a tax bill', tax_bill_number: 'changed the number of tax bill', tax_filed: 'marked tax bills as filed', tax_unfiled: 'took back the filed mark of tax bill', tax_download: 'downloaded tax bills', tax_bill_edit: 'edited a final tax bill', tax_bill_early: 'issued a tax bill early',
  warranty_card: 'saved a warranty card', fees_paid: 'marked a fee paid', fees_unpaid: 'marked a fee unpaid', fees_demanded: 'marked a fee demanded', referrer: 'set the referrer', approve: 'approved', reject: 'rejected',
  disc_start: 'started a discussion', disc_end: 'ended a discussion', disc_type: 'changed the type of a discussion' };
const ALOG_CALL = { 'customers/open': 'opened a customer', 'leads/open': 'opened a lead', 'notes/add': 'added a note', 'disc/post': 'wrote in a discussion', 'disc/end': 'closed a discussion', 'wa/send': 'sent a WhatsApp message', 'wa/send_template': 'sent a WhatsApp template',
  'wa/send_media': 'sent a file on WhatsApp', 'wa/send_datasheet': 'sent a datasheet on WhatsApp', 'wa/assign': 'assigned a WhatsApp chat', 'wa/start': 'started a WhatsApp chat', 'wa/delete_chat': 'deleted a WhatsApp chat',
  'wa/link': 'linked a WhatsApp chat', 'hr/punch': 'punched attendance', 'hr/mark': 'marked attendance', 'hr/apply': 'applied for leave', 'hr/decide': 'decided a leave request', 'hr/cancel': 'cancelled a leave request',
  'hr/cfg_save': 'changed the attendance settings', 'hr/holidays_save': 'changed the holidays', 'profile/page_save': 'edited the customer profile', 'profile/kl_save': 'saved the KSEB login', 'profile/cost_save': 'saved the plant cost',
  'plant/save': 'updated plant details', 'pipeline/move': 'moved a project', 'pipeline/step_done': 'finished a project step', 'pipeline/start': 'started a project', 'pipeline/ensure': 'opened a project',
  'tasks/done': 'finished a task', 'tasks/reopen': 'reopened a task', 'tasks/cancel': 'cancelled a task', 'tasks/checklist': 'ticked a task checklist', 'user/avatar_set': 'changed their photo', 'user/avatar_remove': 'removed their photo',
  'leads/callback': 'set a call back', 'notfe/save': 'saved a customer on the NOT-Fe page', 'notfe/check': 'checked a transformer again', 'notfe/told': 'informed a NOT-Fe customer', 'notfe/back': 'moved a lead back from NOT-Fe', 'leads/extend': 'extended a lead claim', 'leads/remarks': 'added a remark', 'settings/save': 'changed settings', 'settings/upload_bg': 'changed the sign-in picture', 'settings/wall_add': 'added a sign-in wallpaper', 'settings/wall_set': 'changed a sign-in wallpaper', 'settings/wall_del': 'deleted a sign-in wallpaper',
  'calendar/move': 'rescheduled', 'qm/save': 'saved a quotation', 'qm/product_save': 'saved a product', 'qm/tpl_save': 'saved a quotation template', 'qm/settings_save': 'changed the quotation settings',
  'gen/save': 'saved a bill', 'gen/draft': 'saved a draft bill', 'trash/restore': 'restored from the Recycle bin', 'trash/purge': 'deleted for good', 'folder/folder_new': 'made a folder', 'folder/move': 'moved files', 'folder/folder_link': 'shared a folder by link', 'folder/folder_unlink': 'stopped a folder link',
  'folder/delete': 'deleted files', 'files/upload': 'uploaded a file', 'meta/save': 'changed the Meta settings', 'survey/upload': 'uploaded survey photos', 'survey/postpone': 'changed a site survey date', 'subsidy/remark': 'added a subsidy remark', 'subsidy/remark_del': 'deleted a subsidy remark', 'import/run': 'imported a list' };
const ALOG_V = { save: 'saved', delete: 'deleted', del: 'deleted', add: 'added', remove: 'removed', set: 'set', new: 'made', upload: 'uploaded', send: 'sent', cancel: 'cancelled', reopen: 'reopened', approve: 'approved',
  reject: 'rejected', move: 'moved', copy: 'copied', put: 'saved', start: 'started', finish: 'finished', update: 'updated', renew: 'renewed', use: 'used', unuse: 'took back', pick: 'picked', mark: 'marked', run: 'ran',
  test: 'tested', retry: 'retried', assign: 'assigned', link: 'linked', register: 'registered', import: 'imported', restore: 'restored', purge: 'emptied', done: 'finished', decide: 'decided', apply: 'applied for',
  punch: 'punched', claim: 'claimed', unclaim: 'released', extend: 'extended', convert: 'converted', revert: 'reverted', post: 'posted', end: 'ended', pay: 'paid', undo: 'undid', share: 'shared', dismiss: 'dismissed',
  show: 'showed', create: 'added', status: 'changed the status of', note: 'noted', req: 'asked for' };
const ALOG_W = { tpl: 'template', cfg: 'settings', feas: 'feasibility', qm: 'quotation', wa: 'WhatsApp', svc: 'service', amc: 'AMC', kl: 'KSEB login', pw: 'password', bg: 'background', cats: 'categories', no: 'number',
  ac: '', gen: 'generation reading', sign: 'signature', spare: 'spare part', pay: 'payment', cust: 'customer' };
const ALOG_FIELD = { appt: 'Appointment', kw: 'kW', alt_phone: 'Alternate phone', alt_phone2: 'Alternate phone 2', code_phone: 'OTP number', assigned_to: 'Assigned to', owner_id: 'Owner', user_id: 'Person', created_by: 'Created by', consumer_no: 'Consumer no.', meta_id: 'Meta lead ID',
  lat: 'Latitude', lng: 'Longitude', gst_no: 'GST no.', pan_no: 'PAN', aadhaar_no: 'Aadhaar', bank_account: 'Bank account', bank_ifsc: 'IFSC', can_claim: 'Can see & claim leads', callback_at: 'Call back' };
const alogField1 = f => ALOG_FIELD[f] || (String(f).charAt(0).toUpperCase() + String(f).slice(1)).replace(/_/g, ' ').replace(/ no$/, ' no.').replace(/ id$/, ' ID');
const alogField = f => String(f).split('.').map(alogField1).join(' › '); /* plant.capacity → Plant › Capacity */
const alogArt = s => /s$/.test(s) ? s : (/^[aeiou]/i.test(s) ? 'an ' : 'a ') + s;
function alogHuman(a) {
  const w = String(a || '').split('_').filter(Boolean); if (!w.length) return 'made a change';
  const vi = w.findIndex(x => ALOG_V[x]), words = (arr) => arr.map(x => ALOG_W[x] ?? x).filter(Boolean).join(' ');
  if (vi < 0) return words(w);
  const rest = words(w.filter((_, i) => i !== vi));
  return rest ? `${ALOG_V[w[vi]]} ${alogArt(rest)}` : ALOG_V[w[vi]];
}
function alogArea(r) { return ['login', 'logout', 'login_failed', 'login_locked', 'password', 'setup'].includes(r.action) ? 'Sign-in' : ALOG_AREA[r.m] || ALOG_AREA[r.entity] || alogField(r.m || r.entity || 'Other'); }
/* "edited a lead", "sent a WhatsApp message", … */
function alogVerb(r) {
  const k = (r.m || '') + '/' + (r.a || ''), thing = ALOG_THING[r.entity] || (r.entity ? alogArt(String(r.entity).replace(/_/g, ' ')) : 'something');
  if (+r.auto && ALOG_CALL[k]) return ALOG_CALL[k];
  if (r.action === 'create') return 'added ' + thing;
  if (r.action === 'update') return 'edited ' + thing;
  if (r.action === 'delete') return 'deleted ' + thing;
  if (ALOG_WORDS[r.action]) return ALOG_WORDS[r.action];
  if (RECENT_WORDS[r.action]) return recentTxt(r);
  if (ALOG_CALL[k]) return ALOG_CALL[k];
  return alogHuman(r.action);
}
/* the record it is about, as a link where there is a page for it */
function alogLink(r, txt) {
  const id = +r.entity_id, t = esc(txt);
  if (!id || r.action === 'delete') return `<b>${t}</b>`;
  const href = { customers: '#/customers/', projects: '#/projects/', quotes: '#/quotes/', tickets: '#/service/', surveys: '#/survey/' }[r.entity];
  if (href) return `<a href="${href}${id}"><b>${t}</b></a>`;
  if (r.entity === 'leads') return `<a href="#" data-allead="${id}"><b>${t}</b></a>`;
  return `<b>${t}</b>`;
}
const alogCut = s => { s = String(s); return s.length > 60 ? s.slice(0, 58) + '…' : s; };
const alogVal = (f, v) => f === 'code_phone' ? ({ phone: 'Main', alt_phone: 'Alternate', alt_phone2: 'Alternate 2' })[v] || alogCut(v) : /^(active|can_claim|notify|visible|loan|done|paid|show|all_day)$/.test(f) && (v === '0' || v === '1') ? (v === '1' ? 'Yes' : 'No') : alogCut(v);
function alogOne(c) {
  const [f, o, n] = c, L = esc(alogField(f));
  if (o === null && n === null) return `${L} changed`;
  if (o === '') return `${L} set to <b>${esc(alogVal(f, n))}</b>`;
  if (n === '') return `${L} cleared <span class="adt-was">(was ${esc(alogVal(f, o))})</span>`;
  return `${L} ${esc(alogVal(f, o))} → <b>${esc(alogVal(f, n))}</b>`;
}
const alogWhen = c => { const d = new Date(String(c || '').replace(' ', 'T') + 'Z'); return isNaN(d) ? esc(c || '') : ALT.format(d); }; /* stored in UTC, shown in local time */
function alogRow(r) {
  const named = ['create', 'update', 'delete'].includes(r.action) || +r.auto, chg = r.chg || [];
  const what = `<span class="adt-v${r.action === 'view' ? ' adt-vw' : ''}">${esc(alogVerb(r))}</span>${r.detail ? (named ? ' ' + alogLink(r, r.detail) : ` <span class="adt-d">· ${esc(r.detail)}</span>`) : ''}${+r.n > 1 ? ` <span class="pill adt-n" title="${r.action === 'view' ? 'Opened' : 'Done'} ${r.n} times within a few minutes">×${r.n}</span>` : ''}`;
  const lines = chg.length ? `<div class="adt-chg">${chg.slice(0, 3).map(alogOne).join(' · ')}${chg.length > 3 ? ` · <span class="adt-more">+${chg.length - 3} more</span>` : ''}</div>` : '';
  const who = r.uid ? `<span class="adt-av" data-pres="${r.uid}">${avImg(r.uid, r.avatar, r.name)}</span>` : `<span class="adt-av adt-sys"><i class="i i-gear"></i></span>`;
  return `<tr class="row" data-al="${r.id}"><td class="adt-t">${alogWhen(r.created)}</td>
    <td><div class="adt-who">${who}<span><b>${esc(r.name || r.user || '')}</b><small>${esc(r.role_name || (r.uid ? '' : 'Automatic'))}</small></span></div></td>
    <td class="adt-a">${esc(alogArea(r))}</td><td class="adt-what">${what}${lines}</td></tr>`;
}
function alogMore(r, adm) {
  const chg = r.chg || [];
  return `<tr class="adt-x" data-alx="${r.id}"><td></td><td colspan="3">${chg.length ? `<ul class="adt-all">${chg.map(c => `<li>${alogOne(c)}</li>`).join('')}</ul>` : '<p class="mut u-m0">No field changes recorded for this entry.</p>'}
    <div class="adt-tech mut">${esc(new Date(String(r.created).replace(' ', 'T') + 'Z').toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' }))}${r.m ? ` · ${esc(r.m)}/${esc(r.a)}` : ''}${r.entity_id ? ` · ${esc(r.entity)} #${r.entity_id}` : ''}${adm && r.ip ? ` · from ${esc(r.ip)}` : ''}${r.user && r.user !== r.name ? ` · @${esc(r.user)}` : ''}</div></td></tr>`;
}
const alogDayName = (d, i) => i === 0 ? 'Today' : i === 1 ? 'Yesterday' : dfmt(ALD, new Date(d + 'T00:00:00'));

async function pgAuditLog() { await alogView($('#main')); }
async function alogView(box) {
  let d;
  try { d = await api('alog', 'list', undefined, ALF.day ? '&day=' + ALF.day : ''); }
  catch (e) { if (ALF.day) { ALF.day = ''; return alogView(box); } throw e; }
  if (!box.isConnected) return;
  ALF.day = d.day;
  const rows = d.rows, ppl = new Map();
  rows.forEach(r => { const k = r.uid ? 'u' + r.uid : 'n' + (r.name || r.user); const p = ppl.get(k) || { k, uid: r.uid, name: r.name || r.user, avatar: r.avatar, n: 0 }; p.n++; ppl.set(k, p); });
  const people = [...ppl.values()].sort((a, b) => b.n - a.n), areas = [...new Set(rows.map(alogArea))].sort();
  if (ALF.who && !ppl.has(ALF.who)) ALF.who = ''; if (ALF.area && !areas.includes(ALF.area)) ALF.area = '';
  box.innerHTML = `<div class="bar pghd"><div><div class="pghd-s"><b>Who did what in the CRM</b></div><div class="mut pghd-s">Every change by every user, and who opened which customer or lead, newest first. Entries are kept for ${d.keep} days.</div></div><span class="sp"></span>
     <button class="btn sec" id="alrf" title="Refresh"><i class="i i-refresh"></i> Refresh</button>${d.admin ? '<button class="btn sec" id="alwho"><i class="i i-users"></i> Who can see this</button>' : ''}</div>
   <div class="adt-days" role="tablist">${d.days.map((x, i) => `<button type="button" role="tab" data-ald="${x.d}" class="${x.d === d.day ? 'on' : ''}" ${x.n ? '' : 'disabled'} aria-selected="${x.d === d.day}"><b>${alogDayName(x.d, i)}</b><small>${x.n}</small></button>`).join('')}</div>
   ${people.length ? `<div class="adt-ppl">${people.slice(0, 16).map(p => `<button type="button" data-alp="${esc(p.k)}" class="${ALF.who === p.k ? 'on' : ''}" title="Only ${esc(p.name)}">${p.uid ? `<span class="adt-av sm">${avImg(p.uid, p.avatar, p.name)}</span>` : '<span class="adt-av sm adt-sys"><i class="i i-gear"></i></span>'}${esc(p.name)}<small>${p.n}</small></button>`).join('')}</div>` : ''}
   <div class="bar" style="margin-bottom:10px"><input id="alq" type="search" placeholder="Search names, records, changes…" style="max-width:320px" value="${esc(ALF.q)}" autocomplete="off">
     <select id="alwsel" class="u-wauto" aria-label="Person"><option value="">Everyone</option>${people.map(p => `<option value="${esc(p.k)}" ${ALF.who === p.k ? 'selected' : ''}>${esc(p.name)} (${p.n})</option>`).join('')}</select>
     <select id="alksel" class="u-wauto" aria-label="Show"><option value="">Everything</option><option value="chg" ${ALF.kind === 'chg' ? 'selected' : ''}>Changes only</option><option value="view" ${ALF.kind === 'view' ? 'selected' : ''}>Opened customers / leads</option></select>
     <select id="alasel" class="u-wauto" aria-label="Area"><option value="">All areas</option>${areas.map(a => `<option ${ALF.area === a ? 'selected' : ''}>${esc(a)}</option>`).join('')}</select>
     <span class="mut" id="alc"></span></div>
   <div class="card tw fitbox u-p0"><table id="alt" data-min="760"><colgroup><col style="width:92px"><col style="width:210px"><col style="width:150px"><col></colgroup>
     <thead><tr><th>Time</th><th>Person</th><th>Area</th><th>What happened</th></tr></thead><tbody></tbody></table></div>
   ${d.more ? '<p class="mut">Showing the latest 5,000 entries of this day.</p>' : ''}`;
  const dd = $('.adt-days', box), on = $('button.on', dd); if (on && dd.scrollWidth > dd.clientWidth) dd.scrollLeft = on.offsetLeft - dd.offsetLeft - 60; /* phone: one row that slides, the open day in view */
  const tb = $('#alt', box), body = tb.tBodies[0];
  let list = [];
  const draw = () => {
    const t = ALF.q.trim().toLowerCase();
    list = rows.filter(r => (!ALF.kind || (ALF.kind === 'view') === (r.action === 'view')) && (!ALF.who || (r.uid ? 'u' + r.uid : 'n' + (r.name || r.user)) === ALF.who) && (!ALF.area || alogArea(r) === ALF.area)
      && (!t || [r.name, r.user, r.detail, alogVerb(r), alogArea(r), ...(r.chg || []).map(c => alogField(c[0]) + ' ' + (c[1] ?? '') + ' ' + (c[2] ?? ''))].join(' ').toLowerCase().includes(t)));
    const np = new Set(list.map(r => r.uid || r.name)).size;
    $('#alc', box).textContent = `${list.length} entr${list.length === 1 ? 'y' : 'ies'} · ${np} ${np === 1 ? 'person' : 'people'}`;
    body.innerHTML = list.length ? '' : `<tr><td colspan="4" class="mut" style="text-align:center;padding:30px">${rows.length ? 'Nothing matches' : 'Nothing was done on this day.'}</td></tr>`;
    let shown = 0;
    const more = n => { const add = list.slice(shown, shown + n); body.insertAdjacentHTML('beforeend', add.map(alogRow).join('')); shown += add.length; return shown < list.length; };
    lazyMore(tb, more, list.length && more(LAZY_FIRST));
  };
  body.onclick = e => {
    const a = e.target.closest('[data-allead]'); if (a) { e.preventDefault(); leadModal(+a.dataset.allead); return; }
    if (e.target.closest('a,button')) return;
    const tr = e.target.closest('tr[data-al]'); if (!tr) return;
    const x = body.querySelector(`[data-alx="${tr.dataset.al}"]`); if (x) { x.remove(); tr.classList.remove('adt-open'); return; }
    const r = rows.find(y => y.id == tr.dataset.al); if (!r) return;
    tr.insertAdjacentHTML('afterend', alogMore(r, d.admin)); tr.classList.add('adt-open');
  };
  $$('[data-ald]', box).forEach(b => b.onclick = () => { ALF.day = b.dataset.ald; ALF.who = ''; alogView(box); });
  $$('[data-alp]', box).forEach(b => b.onclick = () => { ALF.who = ALF.who === b.dataset.alp ? '' : b.dataset.alp; $('#alwsel', box).value = ALF.who; $$('[data-alp]', box).forEach(y => y.classList.toggle('on', y.dataset.alp === ALF.who)); draw(); });
  $('#alq', box).oninput = e => { ALF.q = e.target.value; draw(); };
  $('#alwsel', box).onchange = e => { ALF.who = e.target.value; $$('[data-alp]', box).forEach(y => y.classList.toggle('on', y.dataset.alp === ALF.who)); draw(); };
  $('#alasel', box).onchange = e => { ALF.area = e.target.value; draw(); };
  $('#alksel', box).onchange = e => { ALF.kind = e.target.value; draw(); };
  $('#alrf', box).onclick = () => alogView(box);
  if ($('#alwho', box)) $('#alwho', box).onclick = () => alogPeople();
  draw();
}
/* admin: who can see the audit log — admins, roles ticked in User access, and people ticked here */
async function alogPeople() {
  const P = await api('alog', 'people'), byRole = P.users.filter(u => +u.by_role), rest = P.users.filter(u => !+u.by_role);
  const roles = [...new Set(byRole.map(u => u.role_name))];
  const m = modal(`<h2 class="u-mt0">Who can see the audit log</h2>
    <p class="mut">Admins always. ${roles.length ? `By role: <b>${roles.map(esc).join(', ')}</b> (change it in <a href="#/settings/access" id="alacc">Settings › User access</a>).` : `No role has it — tick "Audit log" for a role in <a href="#/settings/access" id="alacc">Settings › User access</a>.`} Business Associates never.</p>
    <h3 class="u-m0_0_6">Also these people</h3>
    <div class="adt-pick">${rest.map(u => `<label class="ck"><input type="checkbox" value="${u.id}" ${+u.picked ? 'checked' : ''}> ${esc(u.name)} <small class="mut">· ${esc(u.role_name)}</small></label>`).join('') || '<p class="mut">Everyone else already sees it through their role.</p>'}</div>
    ${byRole.length ? `<p class="mut adt-byrole">Already see it through their role: ${byRole.map(u => esc(u.name)).join(', ')}</p>` : ''}
    <p class="mut">A person sees it in their menu after they reload the CRM.</p>
    <div class="bar u-mt14"><button class="btn" id="alsv">Save</button><button class="btn sec" id="alcx">Cancel</button></div>`);
  $('#alcx', m).onclick = () => m.remove();
  if ($('#alacc', m)) $('#alacc', m).onclick = () => m.remove();
  $('#alsv', m).onclick = async () => {
    const ids = $$('.adt-pick input:checked', m).map(i => +i.value);
    const r = await api('alog', 'people_save', { ids }); m.remove();
    toast(r.ids.length ? `${r.ids.length} ${r.ids.length === 1 ? 'person' : 'people'} picked` : 'No one picked one by one');
  };
}
