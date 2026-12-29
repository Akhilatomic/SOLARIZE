// Email: each user's own mailboxes (Hostinger by default; Gmail, Zoho, Yahoo or any IMAP/SMTP server), over IMAP/SMTP on the server.
// First use: set up your own address. Then: switch between your addresses · folders · message list · reader · compose.
const EM = { f: 'INBOX', p: 1, q: '', unread: false, uid: null, folders: [], cfg: null, list: null, msg: null, acct: 0, relogM: null };
const emAccts = () => (EM.cfg && EM.cfg.accounts) || [];
const emCur = () => { const L = emAccts(); return L.find(a => a.id === EM.acct) || L.find(a => a.id === (EM.cfg || {}).current) || L[0] || null; };
const emQ = id => '&acct=' + (id || (emCur() || {}).id || 0); // every mail call says which of my addresses it is for
const emLabel = a => a ? (a.name ? `${a.name} <${a.email}>` : a.email) : '';
const emTotal = () => emAccts().reduce((s, a) => s + (+a.unread || 0), 0);
const emWhen = iso => { if (!iso) return ''; const d = new Date(iso), n = new Date();
  if (d.toDateString() === n.toDateString()) return d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
  return d.toLocaleDateString('en-GB', d.getFullYear() === n.getFullYear() ? { day: 'numeric', month: 'short' } : { day: 'numeric', month: 'short', year: 'numeric' }); };
const emFull = iso => iso ? new Date(iso).toLocaleString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '';
const emWho = a => a ? (a.name || a.email || '') : '';
const emAddr = a => a.name ? `${a.name} <${a.email}>` : a.email;
const emSize = n => n > 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB';
const emRole = () => (EM.folders.find(f => f.id === EM.f) || {}).role || (/sent/i.test(EM.f) ? 'sent' : '');
const emLinkify = t => esc(t).replace(/(https?:\/\/[^\s<>"']+)/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>');
const emPerson = (p, email) => { const x = p && p[email]; return x ? `<a class="emcp" href="#/${x.kind === 'customer' ? 'customers/' + x.id : 'leads'}" title="Open ${x.kind}"><i class="i i-user"></i>${esc(x.name)}</a>` : ''; };

async function pgEmail() {
  const main = $('#main');
  EM.cfg = await api('mail', 'config');
  if (!emAccts().length) return emFirstRun(main);
  const a = emCur(); if (a.id !== EM.acct) { EM.acct = a.id; EM.f = 'INBOX'; EM.p = 1; EM.q = ''; EM.uid = null; EM.unread = false; }
  main.innerHTML = `<div class="emw v-list" id="emw">
    <nav class="emf card"><button class="mbxsw" id="emsw" title="Switch email" aria-haspopup="menu"></button><button class="btn emnew" id="emnew"><i class="i i-pencil"></i> New email</button><div id="emfl"><p class="mut" style="padding:6px 10px">Loading folders…</p></div></nav>
    <section class="eml card"><div class="emlh"><button class="mbxsw mbxsm" id="emsw2" title="Switch email" aria-haspopup="menu"></button><select id="emfs" class="emfs" aria-label="Folder"></select><div class="emsr"><i class="i i-search"></i><input id="emq" type="search" placeholder="Search mail" value="${esc(EM.q)}"></div>
      <button class="ib ${EM.unread ? 'on' : ''}" id="emun" title="Show unread only"><i class="i i-eye"></i></button><button class="ib" id="emrf" title="Refresh"><i class="i i-refresh"></i></button><button class="btn sm emnew2" id="emnew2" title="New email"><i class="i i-pencil"></i></button></div>
      <div class="emls" id="emls"><p class="mut u-p14">Loading…</p></div><div class="emp" id="emp"></div></section>
    <section class="emr card" id="emr"><div class="emempty"><i class="i i-mail"></i><p>Select an email to read it</p></div></section></div>`;
  emSwDraw();
  $('#emsw').onclick = $('#emsw2').onclick = e => emSwMenu(e.currentTarget);
  $('#emnew').onclick = $('#emnew2').onclick = () => composeMail({});
  $('#emrf').onclick = () => { emFolders(); emList(); };
  $('#emun').onclick = e => { EM.unread = !EM.unread; EM.p = 1; e.currentTarget.classList.toggle('on', EM.unread); emList(); };
  let tq; $('#emq').oninput = e => { clearTimeout(tq); tq = setTimeout(() => { EM.q = e.target.value.trim(); EM.p = 1; emList(); }, 450); };
  $('#emfs').onchange = e => emOpenFolder(e.target.value);
  if (/^#\/email\/sent/.test(location.hash)) { /* from a delivery bell line: the Sent folder of this address */
    history.replaceState(null, '', '#/email'); await emFolders(); const s = (EM.folders || []).find(f => f.role === 'sent'); if (s && s.id !== EM.f) return emOpenFolder(s.id); return emList(); }
  emFolders(); emList();
}

// ---- my addresses: switcher, first-run setup, add / change / remove, new password ----
const emAv = a => `<span class="mbxav ${a.problem ? 'warn' : ''}">${a.problem ? '<i class="i i-alert"></i>' : esc(((a.name || a.email || '?')[0] || '?').toUpperCase())}</span>`;
function emSwDraw() { // the "you are in" button (wide: name + address; narrow: just the round initial); a count shows unread mail waiting in your other addresses
  const a = emCur(); if (!a) return; const other = emTotal() - (+a.unread || 0), dot = other > 0 ? `<em class="mbxo" title="${other} unread in your other email addresses">${other}</em>` : '';
  if ($('#emsw')) $('#emsw').innerHTML = `${emAv(a)}<span class="mbxtx"><b>${esc(a.name || a.email)}</b><small>${esc(a.email)}</small></span>${dot}<i class="i i-chev"></i>`;
  if ($('#emsw2')) { $('#emsw2').innerHTML = emAv(a) + dot; $('#emsw2').title = a.email + ' — switch email'; }
}
function emSwMenu(btn) {
  const a = emCur(), L = emAccts();
  popMenu(btn, [...L.map(x => ['a' + x.id, x.problem ? 'alert' : x.id === a.id ? 'check' : 'mail', `<span class="mbxmi">${esc(x.email)}</span>${x.problem ? '<small class="mbxn bad">password needed</small>' : x.unread ? `<b class="mbxn">${x.unread}</b>` : ''}`]),
    L.length < (EM.cfg.max || 10) ? ['add', 'plus', 'Add another email'] : null, ['edit', 'gear', 'Settings for ' + esc(a.email)]],
    k => k === 'add' ? emAccountModal(null) : k === 'edit' ? emAccountModal(a) : emSwitch(+k.slice(1)));
  const pm = $('#pmenu'), r = btn.getBoundingClientRect(); if (pm) pm.style.left = Math.max(8, Math.min(innerWidth - pm.offsetWidth - 8, r.left)) + 'px'; // drop down under the button, not over the sidebar
}
function emSwitch(id) {
  if (id === EM.acct) return;
  EM.acct = id; EM.cfg.current = id; EM.f = 'INBOX'; EM.p = 1; EM.q = ''; EM.uid = null; EM.unread = false; EM.folders = [];
  api('mail', 'use', { id }).catch(() => { }); // remembered for next time, on any device
  pgEmail();
}
function emFirstRun(main) {
  main.innerHTML = `<div class="card emsetup"><div class="pfch"><i class="i i-mail"></i><h3>Set up your email</h3></div>
    <p class="mut" style="margin:0 0 14px">Connect your own work email to read and send it here. Only you can read it in the CRM. Your password is stored encrypted and is never shown again. You can add more addresses later.</p>
    <div id="mbxf"></div></div>`;
  emAccountForm($('#mbxf'), null, id => { EM.acct = id; startMail(); route(); });
}
function emAccountModal(acc, note) {
  const m = modal(`<div class="mh"><h3>${acc ? 'Email settings' : 'Add another email'}</h3><button class="ib" data-x title="Close"><i class="i i-x"></i></button></div>${!acc && ME.role === 'admin' ? '<p class="mbxfor"><i class="i i-users"></i><span>This adds an address to <b>your own</b> Email. Setting up email for someone else? Connect it in <a href="#/admin" data-x>Users › Edit user</a>: it goes to their login and yours stays as it is.</span></p>' : ''}<div id="mbxf2"></div>`, true);
  $$('[data-x]', m).forEach(x => x.onclick = () => m.remove());
  emAccountForm($('#mbxf2', m), acc, id => { m.remove(); if (id) EM.acct = id; else if (acc && EM.acct === acc.id) EM.acct = 0; startMail(); if (location.hash.startsWith('#/email')) route(); }, note);
  if (note) setTimeout(() => { const p = $('#mbx_p', m); if (p) p.focus(); }, 60);
  return m;
}
// the server refused a saved password (changed at the provider): ask for the current one, once
function emRelogin(id) {
  const a = emAccts().find(x => x.id === +id); if (!a) return;
  a.problem = 'auth'; emSwDraw();
  if (EM.relogM && document.body.contains(EM.relogM)) return;
  EM.relogM = emAccountModal(a, `The saved password for ${a.email} no longer works — it may have been changed. Enter the current password to keep using this address.`);
}
const emNeedPw = (box, id) => { if (!box) return; box.innerHTML = `<div class="emempty sm"><i class="i i-lock"></i><p>Enter the current password for this address to see its mail.</p><button class="btn sm" data-rl>Enter password</button></div>`; $('[data-rl]', box).onclick = () => emRelogin(id); };
/* opt.forUser {id, name}: the admin connects an address for that person (Users › Edit user); it is saved under their login.
   Editing a connected address (acc) keeps the address itself: a different address is a different mailbox (owner 2026-12-09). */
function emAccountForm(box, acc, done, note, opt = {}) {
  const fu = opt.forUser || null, who = fu ? fu.name : (ME && ME.name) || '';
  const P = EM.cfg.providers || {}; let pv = acc ? acc.provider : 'hostinger'; if (!P[pv]) pv = 'other';
  const keys = Object.keys(P), guess = e => { const d = (String(e).split('@')[1] || '').toLowerCase(); return /^(gmail|googlemail)\.com$/.test(d) ? 'gmail' : /^(yahoo|ymail|rocketmail)\./.test(d) ? 'yahoo' : /^zoho(mail)?\./.test(d) ? 'zoho' : ''; };
  box.innerHTML = `${note ? `<p class="mbxwarn"><i class="i i-alert"></i><span>${esc(note)}</span></p>` : ''}
    <label>Email provider</label><div class="mbxpv" role="radiogroup" aria-label="Email provider">${keys.map(k => `<button type="button" role="radio" data-pv="${k}">${esc(P[k].name)}</button>`).join('')}</div>
    <div class="two"><div><label for="mbx_e">Email address</label><input id="mbx_e" type="email" value="${esc(acc ? acc.email : '')}" placeholder="${fu ? 'name' : 'you'}@jasper.solar" autocomplete="off"${acc ? ' readonly class="mbxro" title="The address of a connected email stays as it is"' : ''}>${acc ? '<small class="mut mbxrohelp">To use another address, choose Add another email.</small>' : ''}</div>
      <div><label for="mbx_p">Password</label><input id="mbx_p" type="password" autocomplete="new-password" placeholder="${acc && !note ? 'Unchanged — type to replace' : 'Email password'}"></div>
      <div class="full"><p class="mbxhelp" id="mbx_h"></p></div>
      <div><label for="mbx_n">${fu ? 'Their name (shown to people they email)' : 'Your name (shown to people you email)'}</label><input id="mbx_n" value="${esc(acc ? acc.name : who)}"></div><div></div>
      <div class="full"><label for="mbx_s">Signature (optional)</label><textarea id="mbx_s" rows="3" placeholder="Regards,&#10;${esc(who)}&#10;Jasper Solar Solutions">${esc(acc ? acc.signature : '')}</textarea></div></div>
    <details class="mbxsrv" id="mbx_d"><summary>Server settings</summary><div class="two">
      <div><label for="mbx_ih">Incoming (IMAP) server</label><input id="mbx_ih" autocomplete="off"></div><div><label for="mbx_ip">IMAP port (SSL)</label><input id="mbx_ip" inputmode="numeric"></div>
      <div><label for="mbx_sh">Outgoing (SMTP) server</label><input id="mbx_sh" autocomplete="off"></div><div><label for="mbx_sp">SMTP port (465 SSL or 587 STARTTLS)</label><input id="mbx_sp" inputmode="numeric"></div></div></details>
    <div class="bar u-mt14"><button class="btn" id="mbx_go">${acc ? 'Save' : 'Connect'}</button>${acc ? '<span class="sp"></span><button class="btn sec" id="mbx_rm">Remove this email</button>' : ''}</div>
    <p class="mut u-fs12-m8_0_0">${acc ? 'Saving' : 'Connect'} signs in to ${fu ? 'their' : 'your'} mailbox first to check the details.</p>`;
  const fill = s => { $('#mbx_ih', box).value = s.imap_host || ''; $('#mbx_ip', box).value = s.imap_port || 993; $('#mbx_sh', box).value = s.smtp_host || ''; $('#mbx_sp', box).value = s.smtp_port || 465; };
  let picked = !!acc; // once the user picks a provider, the address no longer changes it
  const setPv = (k, keepServers) => { pv = k;
    $$('[data-pv]', box).forEach(b => { b.classList.toggle('on', b.dataset.pv === k); b.setAttribute('aria-checked', b.dataset.pv === k ? 'true' : 'false'); });
    const p = P[k] || {}; $('#mbx_h', box).innerHTML = esc(p.pass || '') + (p.link ? ` <a href="${esc(p.link)}" target="_blank" rel="noopener noreferrer">Create an app password</a>` : '');
    if (!keepServers) fill(p); $('#mbx_d', box).open = k === 'other'; };
  fill(acc || P[pv] || {}); setPv(pv, true);
  $$('[data-pv]', box).forEach(b => b.onclick = () => { picked = true; setPv(b.dataset.pv); });
  $('#mbx_e', box).onchange = e => { const g = guess(e.target.value); if (g && !picked && P[g] && g !== pv) setPv(g); };
  $('#mbx_go', box).onclick = async e => { const b = e.currentTarget; b.disabled = true; b.textContent = 'Connecting…';
    try { const r = await api('mail', 'setup', { id: acc ? acc.id : 0, ...(fu ? { user_id: fu.id } : {}), provider: pv, email: $('#mbx_e', box).value, password: $('#mbx_p', box).value, name: $('#mbx_n', box).value, signature: $('#mbx_s', box).value,
        imap_host: $('#mbx_ih', box).value, imap_port: $('#mbx_ip', box).value, smtp_host: $('#mbx_sh', box).value, smtp_port: $('#mbx_sp', box).value });
      toast(acc ? 'Email settings saved' : fu ? 'Email connected for ' + fu.name : 'Email connected'); done(r.id); }
    catch (x) { b.disabled = false; b.textContent = acc ? 'Save' : 'Connect'; } };
  if ($('#mbx_rm', box)) $('#mbx_rm', box).onclick = async () => {
    if (!await ask(`Remove ${acc.email} from the CRM?\n\nThe CRM forgets its password. Your emails stay with your email provider.`)) return;
    await api('mail', 'remove', { id: acc.id }); toast(acc.email + ' removed'); done(0); };
}

async function emFolders() {
  const acct = EM.acct;
  try { EM.folders = await api('mail', 'folders', undefined, emQ()); } catch (e) { if (acct !== EM.acct) return; if (e && e.relogin) { emRelogin(e.relogin); emNeedPw($('#emfl'), e.relogin); return; } $('#emfl') && ($('#emfl').innerHTML = '<p class="mut" style="padding:6px 10px">Could not load folders.</p>'); return; }
  if (acct !== EM.acct) return; // switched to another address meanwhile
  const ic = { inbox: 'mail', sent: 'upload', drafts: 'note', junk: 'alert', trash: 'trash', archive: 'folder', '': 'folder' };
  if ($('#emfl')) $('#emfl').innerHTML = EM.folders.map(f => `<button class="emfi ${f.id === EM.f ? 'on' : ''}" data-f="${esc(f.id)}"><i class="i i-${ic[f.role] || 'folder'}"></i><span>${esc(f.name)}</span>${f.unseen ? `<b>${f.unseen}</b>` : ''}</button>`).join('');
  if ($('#emfs')) $('#emfs').innerHTML = EM.folders.map(f => `<option value="${esc(f.id)}" ${f.id === EM.f ? 'selected' : ''}>${esc(f.name)}${f.unseen ? ` (${f.unseen})` : ''}</option>`).join('');
  $$('.emfi').forEach(b => b.onclick = () => emOpenFolder(b.dataset.f));
  emInboxCount();
}
// this address's inbox count → its entry in the switcher + the sidebar badge (all my addresses together)
function emInboxCount() { const ib = EM.folders.find(f => f.role === 'inbox'), a = emCur(); if (ib && a) { a.unread = ib.unseen; a.problem = ''; } emSwDraw(); mailBadgeSet(emTotal()); }
function emOpenFolder(f) { EM.f = f; EM.p = 1; EM.uid = null; $$('.emfi').forEach(b => b.classList.toggle('on', b.dataset.f === f)); if ($('#emfs')) $('#emfs').value = f; emReaderEmpty(); emList(); }
function emReaderEmpty() { const r = $('#emr'); if (r) r.innerHTML = '<div class="emempty"><i class="i i-mail"></i><p>Select an email to read it</p></div>'; $('#emw')?.classList.replace('v-read', 'v-list'); }

async function emList() {
  const box = $('#emls'); if (!box) return; const kk = () => EM.acct + '|' + EM.f + '|' + EM.p + '|' + EM.q + '|' + EM.unread, key = kk();
  box.classList.add('busy');
  let r; try { r = await api('mail', 'list', undefined, `&folder=${encodeURIComponent(EM.f)}&page=${EM.p}&q=${encodeURIComponent(EM.q)}${EM.unread ? '&only=unread' : ''}` + emQ()); }
  catch (e) { if (key !== kk()) return; box.classList.remove('busy'); if (e && e.relogin) return emNeedPw(box, e.relogin); box.innerHTML = '<p class="mut u-p14">Could not load emails.</p>'; return; }
  if (key !== kk() || !$('#emls')) return; // a newer request is on its way
  EM.list = r; box.classList.remove('busy');
  const sent = emRole() === 'sent' || emRole() === 'drafts';
  box.innerHTML = r.items.map(m => { const who = sent ? 'To: ' + (m.to.map(emWho).join(', ') || '—') : emWho(m.from), em = sent ? (m.to[0] || {}).email : m.from.email, cp = r.people && r.people[em];
    return `<button class="emi ${m.seen ? '' : 'un'} ${m.uid === EM.uid ? 'on' : ''}" data-uid="${m.uid}"><span class="emav">${esc((who.replace(/^To: /, '')[0] || '?').toUpperCase())}</span>
      <span class="emb"><span class="emt"><b>${esc(who)}</b><time>${emWhen(m.date)}</time></span><span class="ems">${m.answered ? '<i class="i i-undo" title="Replied"></i>' : ''}${esc(m.subject || '(no subject)')}</span>
      ${cp || m.att || m.trk ? `<span class="emx">${emTrkChip(m.trk)}${cp ? `<span class="emcp sm"><i class="i i-user"></i>${esc(cp.name)}</span>` : ''}${m.att ? '<i class="i i-clip" title="Has attachments"></i>' : ''}</span>` : ''}</span></button>`; }).join('')
    || `<div class="emempty sm"><p>${EM.q ? 'No emails match your search.' : EM.unread ? 'No unread emails.' : 'This folder is empty.'}</p></div>`;
  const from = (r.page - 1) * 40 + 1, to = Math.min(r.total, r.page * 40);
  $('#emp').innerHTML = r.total ? `<span class="mut">${from}–${to} of ${r.total}</span><span class="sp"></span><button class="ib" id="empv" ${r.page <= 1 ? 'disabled' : ''} title="Newer">‹</button><button class="ib" id="empn" ${r.page >= r.pages ? 'disabled' : ''} title="Older">›</button>` : '';
  if ($('#empv')) { $('#empv').onclick = () => { EM.p--; emList(); }; $('#empn').onclick = () => { EM.p++; emList(); }; }
  $$('.emi', box).forEach(b => b.onclick = () => emOpen(+b.dataset.uid));
  box.scrollTop = 0;
}

async function emOpen(uid) {
  EM.uid = uid; $$('.emi').forEach(b => b.classList.toggle('on', +b.dataset.uid === uid));
  const r = $('#emr'); r.innerHTML = '<p class="mut u-p20">Opening…</p>'; $('#emw').classList.replace('v-list', 'v-read');
  let m; try { m = await api('mail', 'get', undefined, `&folder=${encodeURIComponent(EM.f)}&uid=${uid}` + emQ()); } catch (e) { if (e && e.relogin) { emRelogin(e.relogin); return emNeedPw(r, e.relogin); } r.innerHTML = '<p class="mut u-p20">Could not open this email.</p>'; return; }
  if (EM.uid !== uid) return; EM.msg = m;
  const li = $(`.emi[data-uid="${uid}"]`); if (li && li.classList.contains('un')) { li.classList.remove('un'); const it = (EM.list.items || []).find(x => x.uid === uid); if (it) it.seen = true; const f = EM.folders.find(x => x.id === EM.f); if (f && f.unseen > 0) { f.unseen--; emFoldersCounts(); } }
  const w = canW('email'), others = EM.folders.filter(f => f.id !== EM.f);
  const line = (l, arr) => arr && arr.length ? `<div><span>${l}</span>${arr.map(a => `<span class="emad" title="${esc(a.email)}">${esc(emWho(a))}</span>${emPerson(m.people, a.email)}`).join(', ')}</div>` : '';
  r.innerHTML = `<div class="emrh"><button class="btn sec sm emback" id="emback">‹ Back</button><span class="sp"></span>
      ${w ? `<button class="btn sec sm" data-act="reply"><i class="i i-undo"></i> Reply</button><button class="btn sec sm" data-act="all">Reply all</button><button class="btn sec sm" data-act="fwd">Forward</button>
      <button class="ib" data-act="unread" title="Mark as unread"><i class="i i-eye"></i></button>
      ${others.length ? `<select class="emmv" id="emmv" title="Move to folder"><option value="">Move to…</option>${others.map(f => `<option value="${esc(f.id)}">${esc(f.name)}</option>`).join('')}</select>` : ''}
      <button class="ib" data-act="del" title="${emRole() === 'trash' ? 'Delete forever' : 'Delete'}"><i class="i i-trash"></i></button>` : ''}</div>
    <div class="emrs"><h2>${esc(m.subject || '(no subject)')}</h2>
      <div class="emhd"><span class="emav emavl">${esc((emWho(m.from)[0] || '?').toUpperCase())}</span><div class="emhm">
        <div class="emfr"><b>${esc(emWho(m.from))}</b> <span class="mut">&lt;${esc(m.from.email)}&gt;</span>${emPerson(m.people, m.from.email)}<span class="sp"></span><time>${emFull(m.date)}</time></div>
        <div class="emto">${line('To', m.to)}${line('Cc', m.cc)}</div></div></div>
      ${m.trk ? emTrkPanel(m.trk) : ''}
      ${m.att.length ? `<div class="emat">${m.att.map(a => `<a class="emac" href="api.php?m=mail&a=att&folder=${encodeURIComponent(EM.f)}&uid=${uid}&i=${a.i}${emQ()}" title="Download ${esc(a.name)}"><i class="i i-clip"></i><span>${esc(a.name)}</span><small>${emSize(a.size)}</small></a>`).join('')}</div>` : ''}
      ${m.remote ? '<p class="emnote">Pictures from the internet are not loaded, to keep this mailbox safe from tracking.</p>' : ''}
      <div class="embd" id="embd"></div></div>`;
  const bd = $('#embd');
  if (m.html) { const f = document.createElement('iframe'); f.className = 'emif'; f.setAttribute('sandbox', 'allow-same-origin allow-popups allow-popups-to-escape-sandbox'); f.setAttribute('referrerpolicy', 'no-referrer'); f.title = 'Email content';
    f.srcdoc = `<!doctype html><html><head><meta charset="utf-8"><base target="_blank"><style>html,body{margin:0;padding:0;background:#fff}body{font:14px/1.5 -apple-system,"Segoe UI",Arial,sans-serif;color:#1d1d1f;overflow-wrap:anywhere}img{max-width:100%;height:auto}table{max-width:100%!important}pre{white-space:pre-wrap}</style></head><body>${m.html}</body></html>`;
    const fit = () => { try { f.style.height = Math.max(120, f.contentDocument.documentElement.scrollHeight + 8) + 'px'; } catch (e) { f.style.height = '70vh'; } };
    f.onload = () => { fit(); setTimeout(fit, 400); setTimeout(fit, 1500); }; bd.appendChild(f); }
  else bd.innerHTML = `<div class="emtx">${emLinkify(m.text || '')}</div>`;
  $('#emback').onclick = () => { EM.uid = null; emReaderEmpty(); $$('.emi').forEach(b => b.classList.remove('on')); };
  $$('[data-act]', r).forEach(b => b.onclick = () => emAct(b.dataset.act));
  if ($('#emmv')) $('#emmv').onchange = e => e.target.value && emMove(e.target.value);
}
function emFoldersCounts() { $$('.emfi').forEach(b => { const f = EM.folders.find(x => x.id === b.dataset.f); let c = b.querySelector('b'); if (f && f.unseen) { if (!c) { c = document.createElement('b'); b.appendChild(c); } c.textContent = f.unseen; } else if (c) c.remove(); });
  emInboxCount(); }
async function emMove(to) {
  const uid = EM.uid, del = to === 'trash';
  if (del && emRole() === 'trash' && !await ask('Delete this email forever? It cannot be recovered.')) return;
  try { const r = await api('mail', 'move', { folder: EM.f, uids: [uid], to }, emQ()); toast(del ? (r.forever ? 'Email deleted forever' : 'Moved to Trash') : 'Email moved'); } catch (e) { return; }
  const li = $(`.emi[data-uid="${uid}"]`), nx = li && (li.nextElementSibling || li.previousElementSibling); if (li) li.remove();
  if (EM.list) EM.list.items = EM.list.items.filter(x => x.uid !== uid);
  if (nx && nx.dataset.uid && matchMedia('(min-width:761px)').matches) emOpen(+nx.dataset.uid); else { EM.uid = null; emReaderEmpty(); }
  emFolders();
}
async function emAct(k) {
  const m = EM.msg; if (!m) return;
  if (k === 'del') return emMove('trash');
  if (k === 'unread') { await api('mail', 'flag', { folder: EM.f, uids: [m.uid], flag: 'seen', on: 0 }, emQ()); const li = $(`.emi[data-uid="${m.uid}"]`); if (li) li.classList.add('un'); const f = EM.folders.find(x => x.id === EM.f); if (f) { f.unseen++; emFoldersCounts(); } EM.uid = null; emReaderEmpty(); return; }
  const me = ((emCur() || {}).email || '').toLowerCase(), quoteText = (m.text || (m.html ? new DOMParser().parseFromString(m.html, 'text/html').body.innerText : '')).trim();
  const head = `On ${emFull(m.date)}, ${emAddr(m.from)} wrote:`;
  const re = s => /^(re|aw):/i.test(s) ? s : 'Re: ' + s, fw = s => /^(fwd?|wg):/i.test(s) ? s : 'Fwd: ' + s;
  if (k === 'fwd') return composeMail({ subject: fw(m.subject || ''), body: `\n\n---------- Forwarded message ----------\nFrom: ${emAddr(m.from)}\nDate: ${emFull(m.date)}\nSubject: ${m.subject || ''}\nTo: ${m.to.map(emAddr).join(', ')}\n\n${quoteText}`, fwd: m.att.length ? { folder: EM.f, uid: m.uid, acct: EM.acct, names: m.att.map(a => a.name) } : null });
  const to = [m.reply_to || m.from], cc = [];
  if (k === 'all') { m.to.concat(m.cc).forEach(a => { if (a.email !== me && !to.some(x => x.email === a.email)) cc.push(a); }); }
  composeMail({ to: to.map(a => a.email).join(', '), cc: cc.map(a => a.email).join(', '), subject: re(m.subject || ''), body: `\n\n${head}\n` + quoteText.split('\n').map(l => '> ' + l).join('\n'), reply: { msgid: m.msgid, refs: m.refs, uid: m.uid, folder: EM.f, acct: EM.acct } });
}

// Compose — also used from other pages (e.g. Warranty card → "Sent via email"): composeMail({to, subject, body, files:[{id,name}], attach:[File], onSent})
// files = CRM documents (sent by id); attach = files made in the browser (e.g. a receipt PDF), uploaded with the email like ones picked here
/* why a picked file cannot be sent ('' = fine): the same kinds and size the server takes (api/security.php UP_KINDS, 20 MB a file) */
const emFileBad = f => { const x = (/\.([^.]+)$/.exec(f.name || '') || [])[1];
  return /^hei[cf]$/i.test(x || '') ? 'an iPhone photo (HEIC), save it as JPG first' : !/^(jpg|jpeg|png|webp|pdf|doc|docx|xls|xlsx)$/i.test(x || '') ? 'this kind of file cannot be sent (PDF, Word, Excel, JPG, PNG and WebP can)'
    : !f.size ? 'the file is empty' : f.size > 20 * 1048576 ? 'larger than 20 MB' : ''; };
async function composeMail(o = {}) {
  if (!EM.cfg) { try { EM.cfg = await api('mail', 'config'); } catch (e) { return; } }
  if (!emAccts().length) return toast('Set up your email first (Email menu)', true);
  const L = emAccts(); let from = emCur(); // replies and forwards start from the address the message is in
  const sigOf = a => a && a.signature ? '\n\n-- \n' + a.signature : '', sig = sigOf(from);
  const body = (o.body || '').startsWith('\n\n') ? sig + o.body : (o.body || '') + sig;
  const crm = (o.files || []).slice(), local = (o.attach || []).filter(f => f instanceof Blob);
  const m = modal(`<div class="mh"><h3>${o.reply ? 'Reply' : o.fwd ? 'Forward' : 'New email'}</h3><button class="ib" data-x title="Close"><i class="i i-x"></i></button></div>
    <div class="emc"><div class="emcr"><label for="emc_fr">From</label>${L.length > 1 ? `<select id="emc_fr">${L.map(a => `<option value="${a.id}" ${a.id === from.id ? 'selected' : ''}>${esc(emLabel(a))}</option>`).join('')}</select>` : `<div class="emcf">${esc(emLabel(from))}</div>`}</div>
      <div class="emcr"><label for="emc_to">To</label><input id="emc_to" list="emc_dl" value="${esc(o.to || '')}" placeholder="name@example.com, …" autocomplete="off"><button class="btn sec sm" id="emc_ccb" type="button" ${o.cc ? 'hidden' : ''}>Cc / Bcc</button></div>
      <div class="emcr" id="emc_ccr" ${o.cc ? '' : 'hidden'}><label for="emc_cc">Cc</label><input id="emc_cc" list="emc_dl" value="${esc(o.cc || '')}" autocomplete="off"></div>
      <div class="emcr" id="emc_bccr" hidden><label for="emc_bcc">Bcc</label><input id="emc_bcc" list="emc_dl" autocomplete="off"></div>
      <div class="emcr"><label for="emc_su">Subject</label><input id="emc_su" value="${esc(o.subject || '')}"></div>
      <textarea id="emc_bd" rows="14" placeholder="Write your message…">${esc(body)}</textarea>
      <div class="emcat" id="emc_at"></div>
      <div class="bar"><button class="btn" id="emc_go"><i class="i i-upload"></i> Send</button><button class="btn sec" id="emc_ab" type="button" title="Attach files from this computer"><i class="i i-clip"></i> Attach</button><input type="file" id="emc_f" class="emc-file" multiple tabindex="-1" aria-hidden="true"><label class="emtrk" title="Adds an &quot;I received this email&quot; button and tells you when it is delivered, opened or confirmed. Bounces are checked for every email."><input type="checkbox" id="emc_trk"${localStorage.emTrk === '0' ? '' : ' checked'}><span class="emtrk-sw" aria-hidden="true"></span>Ask for delivery confirmation</label><span class="sp"></span><span class="mut u-fs12">Choose files or drop them here, up to 24 MB in total</span></div></div>
    <datalist id="emc_dl"></datalist>`, true);
  m.classList.add('emmod');
  const close = () => m.remove(); $('[data-x]', m).onclick = close;
  $('#emc_ccb', m).onclick = e => { e.currentTarget.hidden = true; $('#emc_ccr', m).hidden = false; $('#emc_bccr', m).hidden = false; $('#emc_cc', m).focus(); };
  const drawAt = () => { $('#emc_at', m).innerHTML = [...(o.fwd ? o.fwd.names.map(n => `<span class="emch"><i class="i i-clip"></i>${esc(n)}<small>from the original</small></span>`) : []),
    ...crm.map((f, i) => `<span class="emch"><i class="i i-file"></i>${esc(f.name)}<small>CRM document</small><button data-rc="${i}" title="Remove"><i class="i i-x"></i></button></span>`),
    ...local.map((f, i) => `<span class="emch"><i class="i i-clip"></i>${esc(f.name)}<small>${emSize(f.size)}</small><button data-rl="${i}" title="Remove"><i class="i i-x"></i></button></span>`)].join('');
    $$('[data-rc]', m).forEach(b => b.onclick = () => { crm.splice(+b.dataset.rc, 1); drawAt(); }); $$('[data-rl]', m).forEach(b => b.onclick = () => { local.splice(+b.dataset.rl, 1); drawAt(); }); };
  drawAt();
  /* Attach (owner, 2026-12-29: "attach in mac os is not working"): a real button opens the file window. It was a label around a hidden file
     box with a list of file types; on a Mac that can do nothing on a click, or grey files out. The kind of file is checked here instead, and
     files can also be dropped on the window or pasted into it. */
  const addFiles = fs => { const no = []; let n = 0;
    [...fs].forEach(f => { const w = emFileBad(f); if (w) return no.push(`${f.name}: ${w}`); n++; local.push(f); });
    if (n) drawAt(); if (no.length) toast('Not attached. ' + no.slice(0, 3).join(' · ') + (no.length > 3 ? ` · and ${no.length - 3} more` : ''), true); };
  $('#emc_ab', m).onclick = () => $('#emc_f', m).click();
  $('#emc_f', m).onchange = e => { const fs = [...e.target.files]; if (!fs.length) return; e.target.value = ''; addFiles(fs); };
  const hasF = e => [...((e.dataTransfer || {}).types || [])].includes('Files');
  m.addEventListener('dragover', e => { if (!hasF(e)) return; e.preventDefault(); m.classList.add('emc-drop'); });
  m.addEventListener('dragleave', e => { if (!e.relatedTarget || !m.contains(e.relatedTarget)) m.classList.remove('emc-drop'); });
  m.addEventListener('drop', e => { if (!hasF(e)) return; e.preventDefault(); e.stopPropagation(); m.classList.remove('emc-drop'); addFiles(e.dataTransfer.files); });
  m.addEventListener('paste', e => { const d = e.clipboardData, fs = d ? [...d.files] : []; if (!fs.length || [...d.types].includes('text/plain')) return; e.preventDefault(); addFiles(fs); });
  if ($('#emc_fr', m)) $('#emc_fr', m).onchange = e => { const nx = L.find(a => a.id === +e.target.value) || from, bd = $('#emc_bd', m), os = sigOf(from), ns = sigOf(nx); // swap in that address's signature
    if (os && bd.value.includes(os)) bd.value = bd.value.replace(os, () => ns); else if (!os && ns && !o.reply && !o.fwd) bd.value += ns; from = nx; };
  if (canR('customers')) list('customers').then(cs => { const dl = $('#emc_dl', m); if (dl) dl.innerHTML = cs.filter(c => c.email).map(c => `<option value="${esc(c.email)}">${esc(c.name)}</option>`).join(''); }).catch(() => { });
  $("#emc_bd", m).value = body; // set directly: a textarea drops its first newline in HTML
  setTimeout(() => (o.to ? $('#emc_bd', m) : $('#emc_to', m)).focus(), 50); if (o.to) $('#emc_bd', m).setSelectionRange(0, 0);
  $('#emc_go', m).onclick = async e => { const b = e.currentTarget;
    if (!$('#emc_to', m).value.trim()) return toast('Add a recipient', true);
    if (!$('#emc_su', m).value.trim() && !await ask('Send without a subject?')) return;
    const fd = new FormData(); fd.append('data', JSON.stringify({ to: $('#emc_to', m).value, cc: $('#emc_cc', m).value, bcc: $('#emc_bcc', m).value, subject: $('#emc_su', m).value, body: $('#emc_bd', m).value, file_ids: crm.map(f => f.id), reply: o.reply || null, track: $('#emc_trk', m).checked ? 1 : 0, fwd: o.fwd ? { folder: o.fwd.folder, uid: o.fwd.uid, acct: o.fwd.acct } : null }));
    local.forEach(f => fd.append('att[]', f, f.name));
    b.disabled = true; b.innerHTML = 'Sending…'; localStorage.emTrk = $('#emc_trk', m).checked ? '1' : '0';
    const pop = emSendPop(mailAddrs($('#emc_to', m).value), from);
    try { const r = await api('mail', 'send', fd, emQ(from.id) + '&pop=1'); await pop.ok(r); close(); if (o.onSent) o.onSent(); if ($('#emw') && (emRole() === 'sent' || o.reply)) emList();
      [45, 130, 660].forEach(s => setTimeout(() => { if (typeof mailBadge === 'function') mailBadge(); }, s * 1000)); } /* bounces come within a minute or two; "Delivered" after 10 */
    catch (x) { b.disabled = false; b.innerHTML = '<i class="i i-upload"></i> Send'; if (x && x.relogin) { pop.close(); emRelogin(x.relogin); } else pop.bad(x && x.error ? x.error : 'The email could not be sent.'); } };
}

/* ---- Delivery confirmation (owner 2026-12-09: "when sending an email show an animated popup — sending, delivered notification, a delivery
   confirm / acknowledged message — because some report they didn't receive emails from our company"; "auto hide after 3 seconds").
   emSendPop: while the email goes out a paper plane flies over three steps (connecting / handing over / waiting for the receipt); on
   success the outgoing server's receipt shows and the card hides itself 3 s later (the pointer on it keeps it); a failure stays until OK.
   What happens next (delivered, opened, confirmed, not delivered) comes as bell lines and shows on the email in Sent (emTrkChip /
   emTrkPanel), from api/mail.php mail_trk_*. ---- */
const mailAddrs = s => String(s || '').split(/[,;\s]+/).map(x => x.replace(/^[<"']+|[>"']+$/g, '')).filter(x => x.includes('@'));
const EM_TRK = { sent: ['Checking', 'clock', 'Sent · checking delivery'], delivered: ['Delivered', 'check', 'Delivered: their mail server took it'], opened: ['Opened', 'eye', 'Opened by the recipient'],
  confirmed: ['Confirmed', 'check', 'The recipient confirmed they received it'], delayed: ['Delayed', 'clock', 'Delayed: their mail server has not taken it yet'], failed: ['Not delivered', 'alert', 'Not delivered: it bounced'] };
function emSendPop(to, from) {
  const old = $('#emsp'); if (old) old.remove();
  const p = document.createElement('div'); p.id = 'emsp'; p.className = 'emsp'; p.setAttribute('role', 'status'); p.setAttribute('aria-live', 'polite');
  const who = to.length ? to[0] + (to.length > 1 ? ` +${to.length - 1}` : '') : '';
  p.innerHTML = `<div class="emsp-c" data-st="go">
    <div class="emsp-art" aria-hidden="true"><span class="emsp-glow"></span>
      <svg class="emsp-path" viewBox="0 0 220 70"><path d="M10 60 C 70 60, 110 14, 210 12"/></svg>
      <span class="emsp-fly"><svg class="emsp-plane" viewBox="0 0 24 24"><path d="M21.5 2.5 10.6 13.4"/><path d="M21.5 2.5 14.6 21.5l-4-8.1-8.1-4z"/></svg></span>
      <svg class="emsp-ok" viewBox="0 0 52 52"><circle cx="26" cy="26" r="23"/><path d="M15.5 27.5l7 7 14-15"/></svg>
      <svg class="emsp-no" viewBox="0 0 52 52"><circle cx="26" cy="26" r="23"/><path d="M19 19l14 14M33 19L19 33"/></svg></div>
    <div class="emsp-t"><b class="emsp-h">Sending your email…</b><span class="emsp-s">From ${esc(from.email)} to ${esc(who)}</span></div>
    <ol class="emsp-st"><li class="on">Connecting to your mail server</li><li>Handing over the email</li><li>Waiting for the server’s receipt</li></ol>
    <div class="emsp-r" hidden></div>
    <div class="emsp-f" hidden><button class="btn sm" type="button">OK</button></div>
    <div class="emsp-bar"><i></i></div></div>`;
  document.body.appendChild(p);
  const c = $('.emsp-c', p), li = $$('.emsp-st li', p), t0 = Date.now();
  const tick = [setTimeout(() => { li[0].className = 'fin'; li[1].className = 'on'; }, 650), setTimeout(() => { li[1].className = 'fin'; li[2].className = 'on'; }, 1500)];
  const close = () => { tick.forEach(clearTimeout); p.classList.add('bye'); setTimeout(() => p.remove(), 260); };
  return {
    close,
    async ok(r) {
      await new Promise(res => setTimeout(res, Math.max(0, 1700 - (Date.now() - t0)))); // at least one flight, even on a fast connection
      tick.forEach(clearTimeout); li.forEach(x => { x.className = 'fin'; });
      p.classList.add('sent'); c.dataset.st = 'ok'; $('.emsp-h', p).textContent = 'Email sent';
      $('.emsp-s', p).textContent = `Accepted by your mail server${r.server ? ' (' + r.server + ')' : ''}${r.saved === false ? ' · a copy could not be saved in Sent' : ''}`;
      const rb = $('.emsp-r', p); rb.hidden = false;
      rb.innerHTML = `${r.receipt ? `<div class="emsp-rc"><i class="i i-receipt"></i><span><b>Server receipt</b>${esc(r.receipt)}</span></div>` : ''}
        <div class="emsp-lad">${['Sent', 'Delivered', ...(r.track ? ['Opened', 'Confirmed'] : [])].map((x, i) => `<span class="${i ? '' : 'on'}">${i ? '' : '<i class="i i-check"></i>'}${x}</span>`).join('<em></em>')}</div>
        <small>${r.track ? 'You’ll be told when it is opened and confirmed, or if it bounces. Delivery shows on the email in Sent.' : 'You’ll be told if it bounces. Delivery shows on the email in Sent.'}</small>`;
      /* hides by itself 3 s after "Sent"; the pointer on the card keeps it, leaving starts the 3 s again; a click closes it */
      let tm; const go = () => { c.classList.remove('count'); void c.offsetWidth; c.classList.add('count'); clearTimeout(tm); tm = setTimeout(close, 3000); };
      c.onmouseenter = () => { clearTimeout(tm); c.classList.remove('count'); }; c.onmouseleave = go; c.onclick = () => { clearTimeout(tm); close(); }; go();
    },
    bad(msg) {
      tick.forEach(clearTimeout); c.dataset.st = 'bad'; li.forEach(x => { if (x.className === 'on') x.className = 'bad'; });
      $('.emsp-h', p).textContent = 'Email not sent'; $('.emsp-s', p).textContent = msg;
      const f = $('.emsp-f', p); f.hidden = false; const b = $('button', f); b.onclick = close; b.focus();
      p.onkeydown = e => { if (e.key === 'Escape') close(); };
    }
  };
}
/* ---- Dashboard "Email delivery" card (owner 2026-12-10: "dashboard — add new email reception confirmation card which shows email status").
   What I sent from the CRM in the last 7 / 30 days: a bar of the statuses, a count per status (tap one to show only those), then the
   emails, those that need a look (not delivered, delayed) first, then the newest; tapping one opens its delivery steps (emTrkPanel).
   Shown when I have an address (dashboard mail_acc); refreshed by delivery bell lines (app9.js). api/mail.php trk_recent. ---- */
const DMAIL = { days: 7, f: '' };
const DMAIL_CH = [['sent', 'Checking', ''], ['delivered', 'Delivered', 'g'], ['opened', 'Opened', 'b'], ['confirmed', 'Confirmed', 'g'], ['failed', 'Not delivered', 'r']];
async function dashMail(box) {
  let d; try { d = await api('mail', 'trk_recent', undefined, '&days=' + DMAIL.days); }
  catch (e) { if (box.isConnected) box.innerHTML = '<div class="ch"><h3>Email delivery</h3></div><p class="mut">Could not load your sent emails.</p>'; return; }
  if (!box.isConnected) return;
  const n = Object.assign({ sent: 0, delivered: 0, opened: 0, confirmed: 0, delayed: 0, failed: 0 }, d.n), all = d.rows || [], tot = all.length;
  const cnt = k => k === 'failed' ? n.failed + n.delayed : n[k]; /* a delay also needs a look: it is counted with "Not delivered" and marked Delayed */
  const reached = n.delivered + n.opened + n.confirmed, need = { failed: 0, delayed: 1 };
  if (DMAIL.f && !cnt(DMAIL.f)) DMAIL.f = '';
  const rows = all.filter(r => !DMAIL.f || r.trk.st === DMAIL.f || (DMAIL.f === 'failed' && r.trk.st === 'delayed')).sort((a, b) => (need[a.trk.st] ?? 2) - (need[b.trk.st] ?? 2));
  const seg = k => n[k] ? `<i class="t-${k}" style="flex:${n[k]}" title="${esc(EM_TRK[k][0])}: ${n[k]}"></i>` : '';
  box.innerHTML = `<div class="ch"><h3>Email delivery</h3><span class="pill ${n.failed ? 'r' : n.delayed ? 'y' : ''}">${tot}</span><span class="dml-p" role="group" aria-label="Period">${[7, 30].map(x => `<button type="button" data-md="${x}" class="${DMAIL.days === x ? 'on' : ''}" aria-pressed="${DMAIL.days === x}">${x} days</button>`).join('')}</span></div>
    <small class="mut dsh-sub">Emails you sent from the CRM${tot ? ` · <b class="dml-ok">${reached} of ${tot} reached them</b>${n.confirmed ? `, ${n.confirmed} confirmed by them` : ''}` : ''}</small>
    ${tot ? `<div class="dml-bar" aria-hidden="true">${['confirmed', 'opened', 'delivered', 'sent', 'delayed', 'failed'].map(seg).join('')}</div>
    <div class="dfs-s dml-s">${DMAIL_CH.map(([k, l, c]) => `<button type="button" class="dfs-c${cnt(k) && c ? ' ' + c : ''}${DMAIL.f === k ? ' on' : ''}" data-mf="${k}" aria-pressed="${DMAIL.f === k}" title="${esc(EM_TRK[k][2])}${k === 'failed' && n.delayed ? ` (${n.delayed} delayed)` : ''}"><b>${cnt(k)}</b><span>${l}</span></button>`).join('')}</div>
    <div class="scroll dml-l">${rows.slice(0, 40).map(r => `<button type="button" class="dml-r t-${r.trk.st}" data-mi="${all.indexOf(r)}">${emTrkChip(r.trk)}<span class="dml-t"><b>${esc(r.subject || '(no subject)')}</b><small>To ${esc(r.who || r.trk.rcpts)} · ${esc(emWhen(r.trk.sent_at))}</small></span><i class="i i-chev"></i></button>`).join('')}</div>
    <div class="dml-f"><a href="#/email/sent">Open Sent folder</a></div>`
    : `<div class="dml-e"><i class="i i-mail"></i><p>No emails sent from the CRM in the last ${DMAIL.days} days.${DMAIL.days === 7 ? ' <button type="button" class="lnk" data-md="30">Show 30 days</button>' : ''}</p><button type="button" class="btn sm" id="dmlnew"><i class="i i-plus"></i> New email</button></div>`}`;
  $$('[data-md]', box).forEach(b => b.onclick = () => { DMAIL.days = +b.dataset.md; DMAIL.f = ''; dashMail(box); });
  $$('[data-mf]', box).forEach(b => b.onclick = () => { DMAIL.f = DMAIL.f === b.dataset.mf ? '' : b.dataset.mf; dashMail(box); });
  $$('[data-mi]', box).forEach(b => b.onclick = () => dashMailOne(all[+b.dataset.mi]));
  if ($('#dmlnew', box)) $('#dmlnew', box).onclick = () => composeMail({ onSent: () => dashMail(box) });
}
// one email from the card: who it went to and its delivery steps
function dashMailOne(r) {
  const who = r.customer_id ? `<a href="#/customers/${r.customer_id}" data-dmx>${esc(r.who)}</a>` : r.lead_id ? `<a href="#" data-lead="${r.lead_id}">${esc(r.who)}</a>` : '';
  const m = modal(`<div class="dml-m"><h3>${esc(r.subject || '(no subject)')}</h3>
    <p class="mut">To ${esc(r.trk.rcpts)}${who ? ` · ${who}` : ''}<br>From ${esc(r.from)}</p>${emTrkPanel(r.trk)}
    <div class="dml-mf"><a class="btn sec" href="#/email/sent" data-dmx><i class="i i-upload"></i> Open Sent folder</a></div></div>`);
  $$('[data-dmx]', m).forEach(a => a.addEventListener('click', () => m.remove()));
  $$('[data-lead]', m).forEach(a => a.onclick = e => { e.preventDefault(); m.remove(); if (typeof leadModal === 'function') leadModal(+a.dataset.lead); });
}
// the status chip on an email in the list
function emTrkChip(t) { if (!t) return ''; const k = EM_TRK[t.st] ? t.st : 'sent'; return `<span class="emtk t-${k}" title="${esc(EM_TRK[k][2])}"><i class="i i-${EM_TRK[k][1]}"></i>${EM_TRK[k][0]}</span>`; }
// the delivery story of one sent email, under its header
function emTrkPanel(t) {
  const st = EM_TRK[t.st] ? t.st : 'sent', b = t.bounce || [], fails = b.filter(x => x.action === 'failed'), dly = b.filter(x => x.action === 'delayed'), when = iso => iso ? esc(emFull(iso)) : '';
  const head = { sent: ['Sent · checking delivery', 'Your mail server accepted it. It counts as delivered when no bounce comes back within about 10 minutes.'],
    delivered: ['Delivered', t.dsn ? 'Their mail server confirmed delivery.' : 'Their mail server took it: no bounce came back.'],
    opened: ['Opened', `Their email app opened it${t.opens > 1 ? ' ' + t.opens + ' times' : ''}. Some email apps open pictures by themselves, so this is a strong sign rather than proof.`],
    confirmed: ['Receipt confirmed', 'They pressed “I received this email”.'],
    delayed: ['Delayed', (dly[0] || {}).why || 'Their mail server has not taken it yet.'],
    failed: ['Not delivered', fails.length ? fails.map(x => (x.rcpt ? x.rcpt + ': ' : '') + x.why).join(' ') : 'Their mail server could not deliver it.'] }[st];
  const step = (on, cls, title, sub, extra = '') => `<li class="${on ? cls : ''}"><b>${title}</b>${sub ? `<span>${sub}</span>` : ''}${extra}</li>`;
  const dlOn = !!t.delivered_at || st === 'opened' || st === 'confirmed';
  return `<div class="emtrk-p t-${st}"><div class="emtrk-h"><span class="emtrk-ic"><i class="i i-${EM_TRK[st][1]}"></i></span><div><b>${head[0]}</b><span>${esc(head[1])}</span></div></div>
    <ol class="emtrk-tl">${step(true, 'on', 'Sent', when(t.sent_at) + ' · accepted by your mail server', t.receipt ? `<small>Receipt: ${esc(t.receipt)}</small>` : '')}${
      st === 'failed' ? step(true, 'bad', 'Not delivered', esc(fails.map(x => x.rcpt).filter(Boolean).join(', ')), fails.filter(x => x.diag).map(x => `<small>Their server said: ${esc(x.diag)}</small>`).join(''))
      : st === 'delayed' ? step(true, 'wait', 'Delayed', esc(dly.map(x => x.rcpt).filter(Boolean).join(', ')) + ' · still trying', dly.filter(x => x.diag).map(x => `<small>Their server said: ${esc(x.diag)}</small>`).join(''))
      : step(dlOn, 'on', 'Delivered', dlOn ? (t.delivered_at ? when(t.delivered_at) + (t.dsn ? ' · confirmed by their mail server' : ' · no bounce') : 'Yes') : 'Checking…')}${
      t.track ? step(!!t.opened_at, 'on', 'Opened', t.opened_at ? when(t.opened_at) + (t.opens > 1 ? ` · ${t.opens} times` : '') : 'Not yet') : ''}${
      t.track ? step(!!t.confirmed_at, 'on', 'Confirmed by them', t.confirmed_at ? when(t.confirmed_at) : 'Not yet') : ''}</ol>
    ${!t.track ? '<p class="emtrk-n">Sent without delivery confirmation, so opening is not followed for this email.</p>' : st === 'delivered' ? '<p class="emtrk-n">If they say it never came, ask them to look in Spam or Promotions.</p>' : ''}</div>`;
}

// unread badge on the sidebar
let MAILU = null;
function mailBadgeSet(n) { const a = $('aside a[data-m="email"]'); if (!a) return; let b = a.querySelector('.nb'); if (!b) { b = document.createElement('span'); b.className = 'nb'; a.appendChild(b); } b.textContent = n || ''; b.style.display = n ? '' : 'none'; }
async function mailBadge() { if (!canR('email')) return; try { const r = await api('mail', 'unread'); if (!r.ready) { clearInterval(MAILU); mailBadgeSet(0); return; } // no address set up yet
  (r.accounts || []).forEach(x => { const a = emAccts().find(y => y.id === x.id); if (a) { a.unread = x.unread; a.problem = x.problem; } }); emSwDraw();
  mailBadgeSet(r.unread); } catch (e) { } }
function startMail() { clearInterval(MAILU); if (!canR('email')) return; mailBadge(); MAILU = setInterval(() => { if (!document.hidden) mailBadge(); }, 90000); }
