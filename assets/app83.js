// Solarize CRM - the side menu (owner, 2026-12-29: "Build idea 1"): everyone's own daily pages on top ("My pages", changed with Edit and kept
// with the login), the other pages in six groups that fold, one open at a time, and Settings / Audit log / Recycle bin / Admin as small icons
// at the bottom. A page is in the menu once: chosen for My pages it leaves its group. Numbers show what is waiting. Pure part first (unit tested).
const NAVM = {
  DEF: ['dashboard', 'customers', 'leads', 'calendar', 'tasks'], MAX: 10,
  FOOT: ['settings', 'auditlog', 'recycle', 'admin'],
  /* id, name, icon, its pages. "s:…" = a page of Finance (feesNavItems, app15.js); 's:*' = all of them, in their own order */
  GROUPS: [['sales', 'Sales', 'receipt', ['customers', 'leads', 'quotes', 'notfe', 'associates', 'salesrep']], ['projects', 'Projects', 'project', ['survey', 'projects', 'service', 'folder']],
    ['docs', 'Documents', 'folder', ['subsidy', 'kseb', 'bank', 'mnre']], ['fin', 'Finance', 'wallet', ['accounts', 's:*']], ['msg', 'Messages', 'mail', ['whatsapp', 'email', 'ads']], ['team', 'Team', 'clock', ['calendar', 'tasks', 'attendance', 'leaves']]],
  /* pure: keys = the pages this person may open, saved = their own list (null: never chosen). The Dashboard always comes first. */
  plan(keys, saved) {
    const may = k => keys.includes(k), foot = NAVM.FOOT.filter(may), pick = (Array.isArray(saved) ? saved : NAVM.DEF).filter((k, i, a) => may(k) && !foot.includes(k) && a.indexOf(k) === i);
    const mine = [...(may('dashboard') ? ['dashboard'] : []), ...pick.filter(k => k !== 'dashboard')].slice(0, NAVM.MAX), left = keys.filter(k => !mine.includes(k) && !foot.includes(k));
    const groups = NAVM.GROUPS.map(([id, name, icon, ks]) => ({ id, name, icon, keys: ks.flatMap(k => k === 's:*' ? left.filter(x => x.startsWith('s:')) : left.includes(k) ? [k] : []) })).filter(g => g.keys.length);
    const rest = left.filter(k => !groups.some(g => g.keys.includes(k)));
    if (rest.length) groups.push({ id: 'more', name: 'More', icon: 'menu', keys: rest }); /* a page nobody put in a group is never lost */
    return { mine, groups, foot };
  },
  /* pure: the number on a folded group = its pages' numbers together; one page alone gives it its colour */
  sum(list) { const L = list.filter(x => x.n > 0); return { n: L.reduce((a, x) => a + x.n, 0), c: L.length === 1 ? L[0].c : L.length ? 'nbd' : '' }; }
};
if (typeof module !== 'undefined') module.exports = NAVM;

/* every page the person may open: key → {h: address, t: name, i: icon, m / s: what marks it as open, c: icon class} */
const NAV_SHORT = { subsidy: 'Subsidy', recycle: 'Recycle', admin: 'Admin' };
let NAV_ALL = {}, NAV_CUR = null;
function navPages(items) {
  const o = {};
  items.forEach(m => { if (m[0] === 'fees') feesNavItems().forEach(([h, k, t, ic]) => { o['s:' + k] = { h, t, i: ic, s: k }; });
    else o[m[0]] = { h: '#/' + m[0], t: m[1], i: (/i-([\w-]+)"/.exec(m[2]) || [])[1] || 'file', m: m[0] }; });
  return o;
}
function navLink(k, ic) {
  const p = NAV_ALL[k];
  return `<a href="${p.h}" ${p.m ? `data-m="${p.m}"` : `data-sub="${p.s}"`} title="${esc(p.t)}">${ic ? `<span class="ft"><i class="i i-${p.i}"></i></span>` : ''}<span class="lbl">${esc(NAV_SHORT[k] || p.t)}</span></a>`;
}
function navInner() {
  const P = NAVM.plan(Object.keys(NAV_ALL), ME.nav), flat = P.groups.length < 2;
  return `<nav class="nvs" aria-label="Pages"><div class="sep nvh"><span>My pages</span><button type="button" class="nved" title="Choose the pages on top">Edit</button></div>${P.mine.map(k => navLink(k, 1)).join('')}
   ${P.groups.length ? '<div class="sep nvh">All pages</div>' : ''}${P.groups.map(g => flat || g.keys.length === 1 ? g.keys.map(k => navLink(k, 1)).join('') /* one page needs no fold */
    : `<div class="sgrp" data-ng="${g.id}"><a class="sgh" role="button" tabindex="0" aria-expanded="false" title="${g.name}"><span class="ft"><i class="i i-${g.icon}"></i></span><span class="lbl">${g.name}</span><span class="gb" hidden></span><i class="i i-chev"></i></a><div class="sgc">${g.keys.map(k => navLink(k)).join('')}</div></div>`).join('')}</nav>`;
}
function navHtml(items) {
  if (APPLITE) return items.map(m => `<a href="#/${m[0]}" data-m="${m[0]}" title="${m[1]}"><span class="ft t-${m[0]}">${m[2]}</span><span class="lbl">${m[1]}</span></a>`).join(''); /* the Android app has Leads only */
  NAV_ALL = navPages(items); NAV_CUR = null; const f = NAVM.FOOT.filter(k => NAV_ALL[k]);
  return navInner() + (f.length ? `<div class="nvf">${f.map(k => navLink(k, 1)).join('')}</div>` : '');
}
/* one group open at a time (g = null: all folded) */
function navOpen(g) { $$('#side .sgrp').forEach(x => { const on = x === g; x.classList.toggle('open', on); x.firstElementChild.setAttribute('aria-expanded', on); }); }
/* the page in front changed: its group is marked, and opened when the page is a new one (a group folded by hand stays folded) */
function navCur() {
  const a = $('#side a.on:not(.sgh)'), g = a ? a.closest('.sgrp') : null, key = a ? a.getAttribute('href') : '';
  $$('#side .sgrp').forEach(x => x.classList.toggle('cur', x === g));
  if (key === NAV_CUR) return; NAV_CUR = key; if (g) navOpen(g);
}
/* a number on a page of the menu (0 = none). c = nbr red, nbd amber */
function navBadge(m, n, c = '', title = '') {
  const a = $(`aside a[data-m="${m}"]`); if (!a) return; let b = a.querySelector('.nb');
  if (!b) { if (!n) return; b = document.createElement('span'); a.appendChild(b); }
  b.className = 'nb ' + c; b.textContent = n ? (n > 99 ? '99+' : n) : ''; b.style.display = n ? '' : 'none'; b.title = n ? title : '';
}
/* open tasks due today or late, and my site surveys to visit up to today: they come with the presence check, every minute (api/user.php) */
function navCounts(d) { if (!d) return; navBadge('tasks', +d.tasks || 0, 'nbd', 'Your tasks due today or late'); navBadge('survey', +d.survey || 0, 'nbd', 'Your site surveys to visit'); }
function navSum() {
  $$('#side .sgrp').forEach(g => { const b = g.querySelector('.gb'); if (!b) return;
    const s = NAVM.sum($$('.sgc .nb', g).map(x => ({ n: x.style.display === 'none' ? 0 : parseInt(x.textContent, 10) || 0, c: (/\b(nbr|nbd|nbo)\b/.exec(x.className) || [''])[0] })));
    const t = s.n ? (s.n > 99 ? '99+' : String(s.n)) : '', c = 'gb ' + s.c; if (b.textContent !== t) b.textContent = t; if (b.className !== c) b.className = c; if (b.hidden !== !t) b.hidden = !t; });
}
/* once per menu drawn (shell(), app.js) */
function navBind() {
  const s = $('#side'); if (!s || APPLITE) return;
  const fold = (h, e) => { e.preventDefault(); const g = h.parentNode, open = g.classList.contains('open') && !s.classList.contains('mini'); s.classList.remove('mini'); navOpen(open ? null : g); if (!open && g.scrollIntoView) g.scrollIntoView({ block: 'nearest' }); };
  s.addEventListener('click', e => { if (e.target.closest('.nved')) return navEdit(); const h = e.target.closest('.sgh'); if (h) fold(h, e); });
  s.addEventListener('keydown', e => { if ((e.key === 'Enter' || e.key === ' ') && e.target.classList.contains('sgh')) fold(e.target, e); });
  if (!FRAME) new MutationObserver(navSum).observe(s, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['style'] });
}
/* My pages were changed: the list is drawn again with the numbers it had */
function navRedraw() {
  const old = $('#side .nvs'); if (!old) return; const had = $$('.nb', old).map(b => [b.parentNode.getAttribute('href'), b]), on = $('#side a.on:not(.sgh)'), cur = on ? on.getAttribute('href') : '';
  const t = document.createElement('template'); t.innerHTML = navInner().trim(); old.replaceWith(t.content);
  had.forEach(([h, b]) => { const a = $$('#side .nvs a').find(x => x.getAttribute('href') === h); if (a) a.appendChild(b); });
  $$('#side a').forEach(a => { if (cur && a.getAttribute('href') === cur) a.classList.add('on'); }); NAV_CUR = null; navCur(); navSum();
}
/* Edit: which pages stand on top, and their order */
function navEdit() {
  let mine = NAVM.plan(Object.keys(NAV_ALL), ME.nav).mine.slice(), own = Array.isArray(ME.nav);
  const m = modal(`<h3 class="u-mt0">My pages</h3><p class="mut u-mtn6">These pages stand on top of your menu, up to ${NAVM.MAX}. The others stay in their groups. Only your own menu changes.</p><div id="nvm"></div>
   <div class="bar u-mt12"><button class="btn" id="nvsv">Save</button><button class="btn sec" id="nvcx">Cancel</button><span class="sp"></span><button class="btn sec" id="nvdf">Usual pages</button></div>`);
  const nm = k => esc(NAV_ALL[k].t), draw = () => { const P = NAVM.plan(Object.keys(NAV_ALL), mine), full = mine.length >= NAVM.MAX;
    $('#nvm', m).innerHTML = `<div class="nvl">${mine.map((k, i) => `<div class="nvr"><i class="i i-${NAV_ALL[k].i}"></i><b>${nm(k)}</b>${k === 'dashboard' ? '<small class="mut">always first</small>'
      : `<button type="button" class="ib nvup" data-up="${i}" title="Move up" aria-label="Move ${nm(k)} up" ${i < 1 || mine[i - 1] === 'dashboard' ? 'disabled' : ''}><i class="i i-chev"></i></button><button type="button" class="ib nvdn" data-dn="${i}" title="Move down" aria-label="Move ${nm(k)} down" ${i === mine.length - 1 ? 'disabled' : ''}><i class="i i-chev"></i></button><button type="button" class="ib" data-rm="${i}" title="Take off" aria-label="Take ${nm(k)} off"><i class="i i-x"></i></button>`}</div>`).join('')}</div>
     <h4 class="nvt">${full ? `${NAVM.MAX} pages is the most. Take one off to add another.` : 'Add a page'}</h4>${P.groups.map(g => `<div class="nvg"><small>${g.name}</small><div>${g.keys.map(k => `<button type="button" class="btn sec sm" data-ad="${k}" ${full ? 'disabled' : ''}><i class="i i-plus"></i> ${nm(k)}</button>`).join('')}</div></div>`).join('') || '<p class="mut">All your pages are on top.</p>'}`; };
  const swap = (i, j) => { [mine[i], mine[j]] = [mine[j], mine[i]]; };
  $('#nvm', m).onclick = e => { const b = e.target.closest('button'); if (!b || b.disabled) return; const d = b.dataset; own = true;
    if (d.up) swap(+d.up, +d.up - 1); else if (d.dn) swap(+d.dn, +d.dn + 1); else if (d.rm) mine.splice(+d.rm, 1); else if (d.ad) mine.push(d.ad); draw(); };
  $('#nvdf', m).onclick = () => { own = false; mine = NAVM.plan(Object.keys(NAV_ALL), null).mine; draw(); };
  $('#nvcx', m).onclick = () => m.remove();
  $('#nvsv', m).onclick = async () => { const r = await api('user', 'nav_save', { pages: own ? mine : null }); ME.nav = r.nav; m.remove(); navRedraw(); toast('Your menu is saved'); };
  draw();
}
