<?php
require_once __DIR__ . '/capacity.php'; // plant capacity: one value per customer
// Shared bootstrap: DB, schema, settings, permissions, helpers.
const SCHEMA_VERSION = 127; // bump when tables/columns change (53-57 were the company books and 59 two-step sign-in, both removed 2026-11-13; what they added to the database is left untouched)
const IDS = ['customer_id','lead_id','project_id','campaign_id','assigned_to','user_id','file_id'];
const NUMS = ['notify','amc_interval','kw','budget','cost','subsidy_amount','gst_rate','subsidy','total','spend','impressions','clicks','leads','amount','sanctioned_load'];

// entity => [module, columns]
$E = [
  'leads' => ['leads', ['name','phone','email','address','city','location','remark','appt','added_by','source','campaign_id','status','assigned_to','followup','kw','budget','customer_id','notes','meta_id','meta_form','meta_ad','meta_campaign','notify','claimed_at','site','plant','lead_type','consumer_no','tf_status','tf_kw']],
  'customers' => ['customers', ['name','phone','email','address','district','consumer_no','kseb_section','sanctioned_load','roof_type','gst_no','notes','added_by','alt_phone','pincode','phase','tariff','meter_no','bank_holder','bank_name','bank_branch','bank_account','bank_ifsc','lat','lng','landmark','kseb_circle','kseb_division','kseb_subdivision','local_body','village_survey','jansamarth_id','lead_type','premises','transformer','pole_no','aadhaar_no','pan_no','loan_bank','loan_branch','loan_amount','loan_sanctioned_on','loan_bank_email','loan_mgr_name','loan_mgr_phone']],
  'projects' => ['projects', ['customer_id','title','kw','panel','inverter','stage','engineer','start','end','cost','application_no','subsidy_status','subsidy_amount','notes','loan','amc_start','amc_end','amc_interval']],
  'quotes' => ['quotes', ['customer_id','lead_id','number','date','items','gst_rate','subsidy','terms','status','total']],
  'campaigns' => ['ads', ['name','platform','objective','start','end','budget','status']],
  'ad_spend' => ['ads', ['campaign_id','date','spend','impressions','clicks','leads']],
  'payments' => ['payments', ['project_id','date','amount','mode','note','ref_no','src','bank_part']],
];

// role => [read modules, write modules]; '*' = everything
// Permission modules. 'finance' = every money figure (project values, payments, balances, ad spend, dashboard money cards).
const MODULES = ['dashboard','calendar','attendance','leaves','leads','customers','projects','checklist','loans','files','folder','whatsapp','quotes','payments','ads','finance','settings','recycle','fees','email','incentive','accounts','survey','service','tasks','auditlog','associates','salesrep'];
// 'salesrep': Sales report (api/sales_report.php), view only. Off for every role until the admin ticks it. Never for a BA.
// 'associates': Business Associates page (api/associates.php). Off for every role until the admin ticks it; View = see everyone on it, Edit = convert, add, change, delete. Never for a BA.
// 'auditlog': Audit log — who did what in the CRM, the last 20 days (api/auditlog.php). View only. The admin can also tick single people on the page.
// 'tasks': Staff tasks — a to-do list (api/tasks.php). View = see the tasks given to you or by you (managers: everyone's); Edit = add, edit, mark done. A BA's tasks are personal (only for themself, only their own leads / customers).
// 'service': Service desk - complaints / tickets, technician jobs, AMC, warranty claims, spares, generation (api/service*.php). View = see every ticket; Edit = log, assign, update. Money parts also need 'finance'.
// 'survey': Site survey — the first stage of a project (api/survey.php). View = see the surveys given to you; Edit = add to survey, fill it in, upload photos
// 'incentive': View = Finance › Incentive received (my customers the admin shared); Edit = manage every staff member's incentive (api/comm.php)
const ROLE_NAMES = ['admin' => 'Admin', 'assistant_manager' => 'Assistant manager', 'sales' => 'Sales', 'engineer' => 'Engineer', 'accounts' => 'Accounts', 'ba' => 'Business Associate (BA)'];
// role => [read modules, write modules]; '*' = everything. Admin can change these in Settings → User access.
const ROLE_DEFAULTS = [
  'admin' => ['*', '*'],
  'assistant_manager' => [['attendance','leaves','dashboard','calendar','leads','customers','projects','checklist','loans','files','folder','whatsapp','settings','recycle','fees','email','incentive','survey','service','tasks','auditlog'], ['attendance','leaves','calendar','leads','customers','projects','checklist','loans','files','folder','whatsapp','recycle','fees','email','survey','service','tasks']],
  'sales' => [['attendance','leaves','calendar','folder','dashboard','leads','customers','projects','quotes','checklist','loans','files','payments','whatsapp','ads','settings','email','incentive','survey','service','tasks'], ['leads','customers','quotes','loans','whatsapp','files','folder','calendar','projects','email','survey','service','tasks']],
  'engineer' => [['attendance','leaves','calendar','folder','dashboard','leads','customers','projects','quotes','checklist','loans','files','payments','settings','fees','email','incentive','survey','service','tasks'], ['projects','checklist','files','customers','folder','calendar','email','survey','service','tasks']],
  'accounts' => [['attendance','leaves','calendar','folder','dashboard','leads','customers','projects','quotes','checklist','loans','files','payments','ads','whatsapp','settings','finance','fees','email','incentive','accounts','survey','service','tasks'], ['quotes','payments','loans','ads','calendar','fees','email','accounts','tasks']],
  // Business Associate: their own leads and customers, their customers' projects (view only), no money. Rows are limited in claims.php (ba_gate, cust_scope).
  'ba' => [['dashboard','leads','customers','projects','tasks'], ['leads','customers','tasks']],
];
// Lead type: who brought the lead. Meta form leads are always Meta; Own = the staff member's own contact (₹3,000/kW incentive);
// Meta and Office are company leads (milestone incentive, api/comm.php). The admin confirms it when approving the incentive.
const LEAD_TYPES = ['own' => 'Own lead', 'office' => 'Office', 'meta' => 'Meta'];
/* the milestone incentive scheme that was fixed in code until v97: now the first row of inc_schemes (Settings › Incentives) */
const INC_SEED_START = '2026-11';
const INC_SEED_OWN = 3000;
const INC_SEED_TIERS = [[2, 1000], [5, 2000], [null, 3000]];
function lead_type_of($r, $t = 'leads') {
  $v = (string)($r['lead_type'] ?? ''); if (isset(LEAD_TYPES[$v])) return $v;
  return $t === 'leads' && (trim((string)($r['meta_id'] ?? '')) !== '' || ($r['source'] ?? '') === 'Meta Ads') ? 'meta' : 'office';
}
// the lead type a save may set: Meta form leads stay Meta; only the admin re-types an existing customer (it decides the incentive)
function lead_type_save($t, $in, $id) {
  $old = $id ? row("SELECT * FROM $t WHERE id=?", [$id]) : null;
  if ($t === 'leads' && $old && trim((string)($old['meta_id'] ?? '')) !== '') return 'meta';
  if ($t === 'customers' && $old && !is_admin()) return lead_type_of($old, $t);
  $v = (string)($in['lead_type'] ?? '');
  $v = isset(LEAD_TYPES[$v]) ? $v : ($old ? lead_type_of($old, $t) : 'office');
  if ($t === 'customers' && $v === 'meta' && !cust_from_lead($id)) $v = 'office'; // added directly (no lead behind it): never Meta
  return $v;
}
// Meta comes only from a lead: a customer is Meta only when it was won from one; one added directly is Own lead or Office
function cust_from_lead($cid) { return (int)$cid > 0 && (bool)row('SELECT 1 FROM leads WHERE customer_id=? LIMIT 1', [(int)$cid]); }
// Areas a role never gets, whatever is ticked in Settings → User access or granted by "Can see & claim leads".
// Business Associates are outside partners: no WhatsApp (inbox, business number, message history), and commission instead of incentive.
const ROLE_NEVER = ['ba' => ['whatsapp', 'incentive', 'accounts', 'survey', 'service', 'auditlog', 'associates', 'salesrep']];
function claim_grants($role) { return array_values(array_diff(CLAIM_GRANTS, ROLE_NEVER[$role] ?? [])); }
function roles() {
  static $r = null; if ($r !== null) return $r;
  $r = ROLE_DEFAULTS;
  try { $o = row("SELECT v FROM settings WHERE k='role_perms'"); } catch (Throwable $e) { $o = null; }
  $saved = $o ? (json_decode($o['v'], true) ?: []) : [];
  // areas added after the admin saved custom access start from their defaults
  $seen = $saved['_modules'] ?? array_values(array_diff(MODULES, ['attendance', 'leaves', 'incentive', 'accounts', 'survey', 'service', 'tasks', 'auditlog', 'associates', 'salesrep']));
  $fresh = array_values(array_diff(MODULES, $seen));
  foreach ($saved as $role => $p) {
    if ($role === '_modules' || $role === 'admin' || !isset(ROLE_DEFAULTS[$role]) || !is_array($p)) continue;
    $def = ROLE_DEFAULTS[$role];
    $rd = array_values(array_unique(array_merge(array_intersect($p['read'] ?? [], MODULES), array_intersect($def[0], $fresh))));
    $wt = array_values(array_unique(array_merge(array_intersect($p['write'] ?? [], MODULES), array_intersect($def[1], $fresh))));
    $r[$role] = [array_values(array_unique(array_merge($rd, $wt))), $wt]; // edit implies view
  }
  foreach (ROLE_NEVER as $role => $mods) if (isset($r[$role]) && is_array($r[$role][0])) $r[$role] = [array_values(array_diff($r[$role][0], $mods)), array_values(array_diff($r[$role][1], $mods))];
  return $r;
}

function out($d, $code = 200) { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function fail($msg, $code = 400) { out(['error' => $msg] + (!empty($GLOBALS['FAIL_QUIET']) ? ['quiet' => 1] : []), $code); } // FAIL_QUIET: the page shows the error itself (e.g. the email send pop-up)
/* The request body: JSON, or the fields of a form sent with a file (multipart) — so the same checks see them either way
   (the Business Associate gate reads the customer / lead ids from here). */
function body() { static $b; if ($b === null) { $b = json_decode(file_get_contents('php://input'), true) ?: [];
    if (!$b && !empty($_POST) && stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data') === 0) $b = $_POST; }
  return $b; }

/* Settings › Modules (admin): parts of the CRM switched off for everyone. Off = hidden on every screen and silent (no reminders); nothing is
   deleted and switching on brings it all back. The list is kept as what is OFF, so everything (also a part added later) starts on.
   tasks and survey are permission modules too, so can() below refuses them. The others are checked where they work: wainbox (api/wa.php;
   not the 'whatsapp' permission, which also logs messages sent with WhatsApp Web), referral (api/referral.php), kseblogin (api/profile.php).
   svc_* only hides a Service desk part and stops its alerts: tickets keep reading their old bills and claims. Screens: modOn() in app.js. */
const MOD_SWITCHES = ['tasks' => 'Tasks', 'survey' => 'Site survey', 'referral' => 'Referrals', 'wainbox' => 'WhatsApp page', 'kseblogin' => 'KSEB login',
  'svc_amc' => 'AMC', 'svc_claims' => 'Warranty claims', 'svc_bills' => 'Service bills', 'svc_spares' => 'Spares', 'svc_gen' => 'Generation'];
function mod_on($k) { if (!isset(MOD_SWITCHES[$k])) return true; try { return !in_array($k, (array)(settings()['mods_off'] ?? []), true); } catch (Throwable $e) { return true; } }
function mod_need($k) { if (!mod_on($k)) fail(MOD_SWITCHES[$k] . ' is switched off (Settings › Modules)', 403); }

function can($module, $write = false) {
  if (!mod_on($module)) return false;
  $r = roles()[$_SESSION['role'] ?? ''] ?? null; if (!$r) return false;
  $list = $r[$write ? 1 : 0];
  if ($list === '*' || in_array($module, $list)) return true;
  if ($module === 'auditlog' && !$write && function_exists('alog_picked') && alog_picked()) return true; /* a person the admin ticked on the Audit log page (api/auditlog.php) */
  // 'Can see & claim leads' (Admin → Users) lets any role work the leads they claim; ownership is enforced in claims.php
  return in_array($module, claim_grants($_SESSION['role'] ?? '')) && function_exists('can_claim') && can_claim();
}
const CLAIM_GRANTS = ['leads', 'whatsapp'];
function need($module, $write = false) { mod_need($module); if (!can($module, $write)) fail('Not allowed for your role', 403); }

function db() {
  static $db;
  if ($db) return $db;
  $dir = dirname(__DIR__) . '/data';
  if (!is_dir($dir)) mkdir($dir, 0750, true);
  if (!file_exists("$dir/.htaccess")) file_put_contents("$dir/.htaccess", "Require all denied\nDeny from all\n");
  if (!is_dir("$dir/uploads")) mkdir("$dir/uploads", 0750, true);
  $db = new PDO('sqlite:' . $dir . '/crm.sqlite');
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  // WAL + synchronous=NORMAL: fast commits, never corrupts (a power cut can only lose the last instant's write); temp sorts in RAM; 8 MB page cache
  $db->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000; PRAGMA synchronous=NORMAL; PRAGMA temp_store=MEMORY; PRAGMA cache_size=-8000');
  // schema changes run once per SCHEMA_VERSION (not on every request)
  if ((int)$db->query('PRAGMA user_version')->fetchColumn() < SCHEMA_VERSION) { migrate($db); $db->exec('PRAGMA user_version=' . SCHEMA_VERSION); }
  return $db;
}
function q($sql, $args = []) { $s = db()->prepare($sql); $s->execute($args); return $s; }
function rows($sql, $args = []) { return q($sql, $args)->fetchAll(); }
function row($sql, $args = []) { return q($sql, $args)->fetch() ?: null; }
function colType($c) { return in_array($c, IDS) ? 'INTEGER' : (in_array($c, NUMS) ? 'REAL' : 'TEXT'); }

function migrate($db) {
  global $E;
  foreach ($E as $t => [$m, $cols]) {
    $defs = ['id INTEGER PRIMARY KEY AUTOINCREMENT'];
    foreach ($cols as $c) $defs[] = "$c " . colType($c);
    $defs[] = 'created TEXT DEFAULT CURRENT_TIMESTAMP'; $defs[] = 'updated TEXT DEFAULT CURRENT_TIMESTAMP';
    $db->exec("CREATE TABLE IF NOT EXISTS $t(" . implode(',', $defs) . ')');
    $have = array_column($db->query("PRAGMA table_info($t)")->fetchAll(), 'name');
    foreach ($cols as $c) if (!in_array($c, $have)) { try { $db->exec("ALTER TABLE $t ADD COLUMN $c " . colType($c)); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  }
  $db->exec("CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, username TEXT UNIQUE, hash TEXT, role TEXT DEFAULT 'sales', active INTEGER DEFAULT 1, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS audit_log(id INTEGER PRIMARY KEY AUTOINCREMENT, user TEXT, action TEXT, entity TEXT, entity_id INTEGER, detail TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT)");
  $db->exec("CREATE TABLE IF NOT EXISTS notes(id INTEGER PRIMARY KEY AUTOINCREMENT, entity TEXT, entity_id INTEGER, text TEXT, user TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  /* v71: device tokens of the Android app (api/app.php) */
  $db->exec('CREATE TABLE IF NOT EXISTS app_tokens(id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, hash TEXT UNIQUE, sv INTEGER, device TEXT, created INTEGER, used INTEGER)');
  /* v70: every change of a lead's remark, with who and when (leads list > Remark > history). The remarks already there are
     put in once as the first entry (old = 1: who wrote them is not known). */
  $rmNew = !$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='lead_remarks'")->fetchColumn();
  $db->exec("CREATE TABLE IF NOT EXISTS lead_remarks(id INTEGER PRIMARY KEY AUTOINCREMENT, lead_id INTEGER, text TEXT, user_id INTEGER, user TEXT, old INTEGER DEFAULT 0, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE INDEX IF NOT EXISTS lrm_lead ON lead_remarks(lead_id)');
  if ($rmNew && $db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='leads'")->fetchColumn()) { try { $db->exec("INSERT INTO lead_remarks(lead_id,text,user,old,created) SELECT id, remark, '', 1, COALESCE(updated, created, CURRENT_TIMESTAMP) FROM leads WHERE TRIM(COALESCE(remark,''))<>''"); } catch (PDOException $e) { } }
  $db->exec("CREATE TABLE IF NOT EXISTS checklist(id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER, kind TEXT, item TEXT, status TEXT DEFAULT 'Pending', date TEXT, notes TEXT, UNIQUE(project_id,kind,item))");
  $db->exec("CREATE TABLE IF NOT EXISTS files(id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, project_id INTEGER, kind TEXT, item TEXT, name TEXT, path TEXT, size INTEGER, user TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS messages(id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, lead_id INTEGER, phone TEXT, text TEXT, user TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS datasheets(id INTEGER PRIMARY KEY AUTOINCREMENT, category TEXT, title TEXT, brand TEXT, model TEXT, notes TEXT, file_name TEXT, path TEXT, size INTEGER, available INTEGER DEFAULT 1, avail_note TEXT DEFAULT '', token TEXT UNIQUE, user TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS discussions(id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, lead_id INTEGER, topic TEXT DEFAULT '', status TEXT DEFAULT 'Open', created_by INTEGER, closed_by INTEGER, closed_at TEXT, outcome TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  foreach (['discussions', 'notifs'] as $tb) { $have = array_column($db->query("PRAGMA table_info($tb)")->fetchAll(), 'name');
    if ($have && !in_array('lead_id', $have)) { try { $db->exec("ALTER TABLE $tb ADD COLUMN lead_id INTEGER"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } } }
  $db->exec("CREATE INDEX IF NOT EXISTS disc_cust ON discussions(customer_id, status)");
  $db->exec("CREATE INDEX IF NOT EXISTS disc_lead ON discussions(lead_id, status)");
  $db->exec("CREATE TABLE IF NOT EXISTS disc_msgs(id INTEGER PRIMARY KEY AUTOINCREMENT, discussion_id INTEGER, user_id INTEGER, body TEXT, mentions TEXT DEFAULT '[]', kind TEXT DEFAULT 'msg', created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE INDEX IF NOT EXISTS dmsg_disc ON disc_msgs(discussion_id)");
  $db->exec("CREATE TABLE IF NOT EXISTS disc_reads(user_id INTEGER, discussion_id INTEGER, last_id INTEGER, PRIMARY KEY(user_id, discussion_id))");
  $db->exec("CREATE TABLE IF NOT EXISTS notifs(id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, kind TEXT, discussion_id INTEGER, customer_id INTEGER, lead_id INTEGER, from_id INTEGER, text TEXT, seen INTEGER DEFAULT 0, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE INDEX IF NOT EXISTS notif_user ON notifs(user_id, seen)");
  /* v80: signed quotations - who asked, who signed, the signed PDF (data/uploads), the share log; notifs can point at a quotation */
  if (!in_array('quote_id', array_column($db->query("PRAGMA table_info(notifs)")->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE notifs ADD COLUMN quote_id INTEGER"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  $db->exec("CREATE TABLE IF NOT EXISTS quote_sign(quote_id INTEGER PRIMARY KEY, req_by INTEGER, req_at TEXT, signed_by INTEGER, signed_at TEXT, file TEXT DEFAULT '', name TEXT DEFAULT '', size INTEGER DEFAULT 0, ver TEXT DEFAULT '')");
  $db->exec("CREATE TABLE IF NOT EXISTS quote_log(id INTEGER PRIMARY KEY AUTOINCREMENT, quote_id INTEGER, via TEXT, to_whom TEXT, to_addr TEXT DEFAULT '', user_id INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE INDEX IF NOT EXISTS qlog_quote ON quote_log(quote_id)");
  $db->exec("CREATE INDEX IF NOT EXISTS notif_quote ON notifs(quote_id)");
  // Nov 2026: money & bank details (Finance) only for admin, accounts and roles the admin grants — remove it from Sales and Engineer once
  if (!(int)($db->query("SELECT COUNT(*) FROM settings WHERE k='fin_v19'")->fetchColumn())) {
    $rp = $db->query("SELECT v FROM settings WHERE k='role_perms'")->fetchColumn();
    if ($rp) { $p = json_decode($rp, true) ?: [];
      foreach (['sales', 'engineer'] as $role) if (isset($p[$role]) && is_array($p[$role])) foreach (['read', 'write'] as $k) $p[$role][$k] = array_values(array_diff((array)($p[$role][$k] ?? []), ['finance']));
      $st = $db->prepare("UPDATE settings SET v=? WHERE k='role_perms'"); $st->execute([json_encode($p)]); }
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('fin_v19','1')");
  }
  $db->exec("CREATE TABLE IF NOT EXISTS gen_docs(id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, kind TEXT, number TEXT, issued_on TEXT, data TEXT, updated TEXT DEFAULT CURRENT_TIMESTAMP, updated_by TEXT DEFAULT '', UNIQUE(customer_id, kind))");
  $db->exec("CREATE TABLE IF NOT EXISTS fees(id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, kind TEXT, amount REAL DEFAULT 0, demanded INTEGER DEFAULT 0, demanded_on TEXT DEFAULT '', paid INTEGER DEFAULT 0, paid_on TEXT DEFAULT '', ref TEXT DEFAULT '', note TEXT DEFAULT '', alert INTEGER DEFAULT 0, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(customer_id, kind))");
  /* v81: a lead can be on Finance › Feasibility fee (owner's rule 2026-11-27: it stays a lead until the feasibility is paid, then it
     becomes a customer). fees.lead_id = that lead (customer_id NULL until then); by_uid = who put it on the list. */
  $fc = array_column($db->query("PRAGMA table_info(fees)")->fetchAll(), 'name');
  foreach (['lead_id' => 'INTEGER', 'by_uid' => 'INTEGER'] as $col => $ty) if (!in_array($col, $fc)) { try { $db->exec("ALTER TABLE fees ADD COLUMN $col $ty"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  $db->exec("CREATE INDEX IF NOT EXISTS fees_lead ON fees(lead_id)");
  $db->exec("CREATE TABLE IF NOT EXISTS login_guard(k TEXT PRIMARY KEY, fails INTEGER DEFAULT 0, first INTEGER DEFAULT 0, until INTEGER DEFAULT 0)");
  $ucols = array_column($db->query('PRAGMA table_info(users)')->fetchAll(), 'name');
  if (!in_array('avatar', $ucols)) { try { $db->exec("ALTER TABLE users ADD COLUMN avatar TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v65: a deleted user (Admin › Users › Edit › Delete) is kept as a hidden, switched-off row so attendance, incentives, notes and the
     audit log keep the name; users.deleted = 1 hides the row from every list */
  if (!in_array('deleted', $ucols)) { try { $db->exec('ALTER TABLE users ADD COLUMN deleted INTEGER DEFAULT 0'); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v126: a user's own phone number (Users > Edit user; owner, 2026-12-29) */
  if (!in_array('phone', $ucols)) { try { $db->exec("ALTER TABLE users ADD COLUMN phone TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v127: the pages a person put on top of their side menu (JSON list; empty = the usual ones; assets/app83.js) */
  if (!in_array('nav', $ucols)) { try { $db->exec("ALTER TABLE users ADD COLUMN nav TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  if (!in_array('sess_ver', $ucols)) { try { $db->exec('ALTER TABLE users ADD COLUMN sess_ver INTEGER DEFAULT 0'); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  $db->exec("CREATE TABLE IF NOT EXISTS plant(customer_id INTEGER PRIMARY KEY, data TEXT, updated TEXT DEFAULT CURRENT_TIMESTAMP, updated_by TEXT DEFAULT '')");
  $db->exec("CREATE TABLE IF NOT EXISTS trash(id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT, label TEXT, data TEXT, deleted_by TEXT, deleted_at TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS geo_cache(k TEXT PRIMARY KEY, name TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $ac = array_column($db->query('PRAGMA table_info(attendance)')->fetchAll(), 'name');
  foreach (['in_place', 'out_place'] as $c) if ($ac && !in_array($c, $ac)) { try { $db->exec("ALTER TABLE attendance ADD COLUMN $c TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v66: cont = chose "Continue working" past office end time · auto_out = checked out by the CRM, not by the person */
  foreach (['cont', 'auto_out'] as $c) if ($ac && !in_array($c, $ac)) { try { $db->exec("ALTER TABLE attendance ADD COLUMN $c INTEGER DEFAULT 0"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  if ($ac && !in_array('last_act', $ac)) { try { $db->exec("ALTER TABLE attendance ADD COLUMN last_act TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } } /* last time the CRM was used while continuing */
  $uc = array_column($db->query('PRAGMA table_info(users)')->fetchAll(), 'name');
  if (!in_array('can_claim', $uc)) {
    try { $db->exec('ALTER TABLE users ADD COLUMN can_claim INTEGER DEFAULT 0'); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; }
    $db->exec("UPDATE users SET can_claim=1 WHERE role IN ('sales','admin')"); // keep existing sales staff working
  }
  $db->exec("CREATE TABLE IF NOT EXISTS events(id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, type TEXT, start TEXT, end TEXT DEFAULT '', all_day INTEGER DEFAULT 0, lead_id INTEGER, customer_id INTEGER, project_id INTEGER, user_id INTEGER, location TEXT DEFAULT '', notes TEXT DEFAULT '', status TEXT DEFAULT 'Scheduled', remind INTEGER DEFAULT 10, created_by INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE INDEX IF NOT EXISTS ev_start ON events(start)');
  $db->exec("CREATE TABLE IF NOT EXISTS project_steps(id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER, stage TEXT, note TEXT DEFAULT '', user TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS stage_data(project_id INTEGER, stage TEXT, amount REAL DEFAULT 0, ref TEXT DEFAULT '', date TEXT DEFAULT '', file_id INTEGER, note TEXT DEFAULT '', user TEXT, updated TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(project_id, stage))");
  $db->exec("CREATE TABLE IF NOT EXISTS services(id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER, date TEXT, type TEXT, status TEXT DEFAULT 'Scheduled', technician TEXT DEFAULT '', cost REAL DEFAULT 0, notes TEXT DEFAULT '', user TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  // old 10-stage pipeline → new stages (one-time)
  if (!$db->query("SELECT 1 FROM settings WHERE k='pipe_v2'")->fetch()) {
    $map = ['Survey' => 'KSEB feasibility check', 'Design' => 'KSEB feasibility check', 'Quotation' => 'Customer', 'Approval' => 'PMSG portal registration', 'Material' => 'Material delivery', 'Installation' => 'Structure installation',
      'Net-meter' => 'DISCOM net-meter commissioning', 'Commissioned' => 'Subsidy process', 'Subsidy' => 'Subsidy process', 'Closed' => 'Project completed'];
    foreach ($map as $o => $n) $db->prepare('UPDATE projects SET stage=? WHERE stage=?')->execute([$n, $o]);
    $db->exec("UPDATE projects SET stage='Customer' WHERE stage IS NULL OR stage=''");
    $db->exec("INSERT INTO project_steps(project_id,stage,note,user,created) SELECT id,stage,'Moved to the new pipeline','System',updated FROM projects");
    $db->exec("DELETE FROM settings WHERE k='project_stages'");
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('pipe_v2','1')");
  }
  $db->exec("CREATE TABLE IF NOT EXISTS wa_chats(id INTEGER PRIMARY KEY AUTOINCREMENT, wa_id TEXT UNIQUE, name TEXT DEFAULT '', lead_id INTEGER, customer_id INTEGER, assigned_to INTEGER, last_msg TEXT DEFAULT '', last_at TEXT, last_in_at TEXT, last_in_wamid TEXT DEFAULT '', unread INTEGER DEFAULT 0, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS wa_msgs(id INTEGER PRIMARY KEY AUTOINCREMENT, chat_id INTEGER, dir TEXT, type TEXT, body TEXT DEFAULT '', wamid TEXT DEFAULT '', status TEXT DEFAULT '', error TEXT DEFAULT '', user TEXT DEFAULT '', media_id TEXT DEFAULT '', file_path TEXT DEFAULT '', filename TEXT DEFAULT '', mime TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE INDEX IF NOT EXISTS wam_chat ON wa_msgs(chat_id, id)'); $db->exec('CREATE INDEX IF NOT EXISTS wam_wamid ON wa_msgs(wamid)');
  $db->exec("CREATE TABLE IF NOT EXISTS attendance(id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, date TEXT, check_in TEXT, check_out TEXT, in_lat REAL, in_lng REAL, in_acc INTEGER, out_lat REAL, out_lng REAL, out_acc INTEGER, in_place TEXT DEFAULT '', out_place TEXT DEFAULT '', status TEXT DEFAULT 'Present', notes TEXT DEFAULT '', edited_by TEXT DEFAULT '', cont INTEGER DEFAULT 0, auto_out INTEGER DEFAULT 0, last_act TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(user_id, date))");
  $db->exec("CREATE TABLE IF NOT EXISTS leaves(id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, type TEXT, from_date TEXT, to_date TEXT, half TEXT DEFAULT '', days REAL, reason TEXT DEFAULT '', status TEXT DEFAULT 'Pending', approver_id INTEGER, approver_note TEXT DEFAULT '', decided_at TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  /* v68: site survey (api/survey.php) — one row per lead / customer, its photos and site plan in survey_files */
  $db->exec("CREATE TABLE IF NOT EXISTS surveys(id INTEGER PRIMARY KEY AUTOINCREMENT, lead_id INTEGER, customer_id INTEGER, assigned_to INTEGER, status TEXT DEFAULT 'To visit', visit_date TEXT DEFAULT '', note TEXT DEFAULT '', data TEXT DEFAULT '', created_by INTEGER, done_at TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS survey_files(id INTEGER PRIMARY KEY AUTOINCREMENT, survey_id INTEGER, slot TEXT, name TEXT, path TEXT, size INTEGER, user TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  if (!in_array('alerted', array_column($db->query('PRAGMA table_info(surveys)')->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE surveys ADD COLUMN alerted TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } } /* 112: the last reminder sent, 'date|stage' (sv_alerts) */
  $db->exec('CREATE INDEX IF NOT EXISTS ix_surveys_lead ON surveys(lead_id)'); $db->exec('CREATE INDEX IF NOT EXISTS ix_surveys_cust ON surveys(customer_id)');
  $db->exec('CREATE INDEX IF NOT EXISTS ix_surveys_to ON surveys(assigned_to)'); $db->exec('CREATE INDEX IF NOT EXISTS ix_svfiles_s ON survey_files(survey_id)');
  /* v67: leave types are Emergency / Sick / Personal only. Runs once (settings hr_types_rev): a saved type list is replaced, and
     leaves taken under the old Casual / Earned / Maternity / Paternity / Other types are kept as Personal. Old unpaid (LOP) leaves stay as they are. */
  try { if (!$db->query("SELECT 1 FROM settings WHERE k='hr_types_rev'")->fetchColumn()) {
    $hv = $db->query("SELECT v FROM settings WHERE k='hr'")->fetchColumn(); $hs = $hv ? json_decode($hv, true) : null;
    if (is_array($hs) && isset($hs['leave_types'])) { $hs['leave_types'] = [['code' => 'EM', 'name' => 'Emergency Leave', 'quota' => 6], ['code' => 'SL', 'name' => 'Sick Leave', 'quota' => 12], ['code' => 'PE', 'name' => 'Personal Leave', 'quota' => 12]];
      $db->prepare("UPDATE settings SET v=? WHERE k='hr'")->execute([json_encode($hs)]); }
    $db->exec("UPDATE leaves SET type='PE' WHERE type IN ('CL','EL','OT','ML','PL')");
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('hr_types_rev','2')");
  } } catch (PDOException $e) { }
  /* v60: plant capacity is held once per customer (customers.plant_kw, api/capacity.php). Once: every existing customer gets the capacity
     already entered somewhere (projects, plant details, approved / applied capacity, the lead), and a lone project without a size gets it too. */
  if (!in_array('plant_kw', array_column($db->query('PRAGMA table_info(customers)')->fetchAll(), 'name'))) { try { $db->exec('ALTER TABLE customers ADD COLUMN plant_kw REAL DEFAULT 0'); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  if (!$db->query("SELECT 1 FROM settings WHERE k='cap_v1'")->fetchColumn()) {
    foreach ($db->query('SELECT id FROM customers')->fetchAll(PDO::FETCH_COLUMN) as $cid) cap_reconcile($cid);
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('cap_v1','1')");
  }
  migrateV1($db);
  // Speed: indexes on every column used to look up child rows / filter lists (lists, dashboard, pipeline and ads report were scanning whole tables per row)
  foreach ([
    'leads_owner ON leads(assigned_to)', 'leads_cust ON leads(customer_id)', 'leads_camp ON leads(campaign_id, status)', 'leads_notify ON leads(notify, created)',
    'leads_appt ON leads(appt)', 'cust_created ON customers(created)', 'proj_cust ON projects(customer_id)',
    'pay_proj ON payments(project_id, amount)', 'files_cust ON files(customer_id)', 'files_proj ON files(project_id)', 'notes_ent ON notes(entity, entity_id)',
    'msg_cust ON messages(customer_id)', 'msg_lead ON messages(lead_id)', 'quotes_cust ON quotes(customer_id)', 'quotes_lead ON quotes(lead_id)',
    'steps_proj ON project_steps(project_id, created)', 'svc_proj ON services(project_id)', 'spend_camp ON ad_spend(campaign_id)', 'leaves_user ON leaves(user_id, status)',
    'checklist_kind ON checklist(kind, project_id)',
  ] as $ix) $db->exec("CREATE INDEX IF NOT EXISTS $ix");
  // Email: every user connects their own mailboxes (up to 10), each private to them
  $db->exec("CREATE TABLE IF NOT EXISTS mail_accounts(id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, provider TEXT DEFAULT 'hostinger', email TEXT, name TEXT DEFAULT '', imap_host TEXT, imap_port INTEGER DEFAULT 993, smtp_host TEXT, smtp_port INTEGER DEFAULT 465, pass TEXT DEFAULT '', signature TEXT DEFAULT '', unread INTEGER DEFAULT 0, unread_at INTEGER DEFAULT 0, problem TEXT DEFAULT '', last_used INTEGER DEFAULT 0, created TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(user_id, email))");
  if (!$db->query("SELECT 1 FROM settings WHERE k='mail_v25'")->fetch()) { // once: the old company mailbox becomes the admin's own first address; Email on for every role
    $old = json_decode((string)$db->query("SELECT v FROM settings WHERE k='mail_cfg'")->fetchColumn(), true);
    if (is_array($old) && !empty($old['email']) && !empty($old['pass'])) {
      $who = $db->query("SELECT u.id FROM audit_log a JOIN users u ON u.username=a.user WHERE a.action='mail_setup' AND u.role='admin' ORDER BY a.id DESC LIMIT 1")->fetchColumn()
        ?: $db->query("SELECT id FROM users WHERE role='admin' AND active=1 ORDER BY id LIMIT 1")->fetchColumn();
      if ($who) $db->prepare('INSERT OR IGNORE INTO mail_accounts(user_id,provider,email,name,imap_host,imap_port,smtp_host,smtp_port,pass,signature,last_used) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([(int)$who, ($old['imap_host'] ?? '') === 'imap.hostinger.com' ? 'hostinger' : 'other', strtolower($old['email']), $old['name'] ?? '', $old['imap_host'] ?? 'imap.hostinger.com', (int)($old['imap_port'] ?? 993), $old['smtp_host'] ?? 'smtp.hostinger.com', (int)($old['smtp_port'] ?? 465), $old['pass'], $old['signature'] ?? '', time()]);
    }
    $rp = $db->query("SELECT v FROM settings WHERE k='role_perms'")->fetchColumn();
    if ($rp) { $p = json_decode($rp, true) ?: [];
      foreach ($p as $role => &$perm) if ($role !== '_modules' && is_array($perm)) foreach (['read', 'write'] as $k) $perm[$k] = array_values(array_unique(array_merge((array)($perm[$k] ?? []), ['email'])));
      unset($perm); $db->prepare("UPDATE settings SET v=? WHERE k='role_perms'")->execute([json_encode($p)]); }
    $db->exec("DELETE FROM settings WHERE k='mail_unread'");
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('mail_v25','1')");
  }
  // Quotation maker (v26): product catalogue, saved templates, and the maker's document on each quotation
  $db->exec("CREATE TABLE IF NOT EXISTS qm_products(id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT UNIQUE, label TEXT DEFAULT '', cat TEXT, name TEXT DEFAULT '', line TEXT DEFAULT '', details TEXT DEFAULT '', title TEXT DEFAULT '', unit TEXT DEFAULT 'no', qty REAL DEFAULT 1, qty_note TEXT DEFAULT '', wp REAL DEFAULT 0, kw REAL DEFAULT 0, kw_line INTEGER DEFAULT 0, needs_opt INTEGER DEFAULT 0, warranty TEXT DEFAULT '[]', brands TEXT DEFAULT '[]', picture TEXT DEFAULT '', page TEXT DEFAULT '', rate REAL DEFAULT 0, is_default INTEGER DEFAULT 0, hidden INTEGER DEFAULT 0, sort INTEGER DEFAULT 0, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $qpc = array_column($db->query('PRAGMA table_info(qm_products)')->fetchAll(), 'name');
  if (!in_array('label', $qpc)) { try { $db->exec("ALTER TABLE qm_products ADD COLUMN label TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  if (!in_array('kw_line', $qpc)) { try { $db->exec("ALTER TABLE qm_products ADD COLUMN kw_line INTEGER DEFAULT 0"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  $db->exec('CREATE INDEX IF NOT EXISTS qmp_cat ON qm_products(cat, sort)');
  $db->exec("CREATE TABLE IF NOT EXISTS qm_templates(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, data TEXT, created_by INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $qc = array_column($db->query('PRAGMA table_info(quotes)')->fetchAll(), 'name');
  if (!in_array('doc', $qc)) { try { $db->exec("ALTER TABLE quotes ADD COLUMN doc TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v69: who made a quotation and who changed it last (user ids). Older quotations are filled once from the audit log. */
  if (!in_array('made_by', $qc)) {
    foreach (['made_by', 'edit_by'] as $col) { try { $db->exec("ALTER TABLE quotes ADD COLUMN $col INTEGER"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
    $db->exec("UPDATE quotes SET made_by=(SELECT u.id FROM audit_log a JOIN users u ON u.username=a.user WHERE a.entity='quotes' AND a.entity_id=quotes.id ORDER BY a.id ASC LIMIT 1),
      edit_by=(SELECT u.id FROM audit_log a JOIN users u ON u.username=a.user WHERE a.entity='quotes' AND a.entity_id=quotes.id AND a.action IN ('quote_save','create','update') ORDER BY a.id DESC LIMIT 1) WHERE made_by IS NULL");
  }
  $db->exec("INSERT OR IGNORE INTO settings(k,v) VALUES('qm_next','144')");
  /* v27: call-back reminders on leads. Changed only through leads/callback (not the lead save), so saving a lead
     from an older copy can't wipe one. callback_at is local time 'Y-m-d H:i'; callback_sent = bell notification sent. */
  $lc = array_column($db->query('PRAGMA table_info(leads)')->fetchAll(), 'name');
  /* v63: grace periods on a claim — how many were used (claim_ext) on the claim that started at claim_ext_for (= that claim's claimed_at) */
  foreach (['callback_at' => "TEXT DEFAULT ''", 'callback_note' => "TEXT DEFAULT ''", 'callback_by' => 'INTEGER', 'callback_sent' => 'INTEGER DEFAULT 0', 'claim_ext' => 'INTEGER DEFAULT 0', 'claim_ext_for' => "TEXT DEFAULT ''", /* v72: lock kept after a call back is marked done */ 'claim_hold' => 'INTEGER DEFAULT 0', 'claim_hold_for' => "TEXT DEFAULT ''"] as $c => $ty)
    if (!in_array($c, $lc)) { try { $db->exec("ALTER TABLE leads ADD COLUMN $c $ty"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  $db->exec('CREATE INDEX IF NOT EXISTS lead_callback ON leads(callback_sent, callback_at)');
  /* website leads: a lead sent by the jasper.solar forms keeps the website's id, so a retry of one already here is not a second lead (api/web.php) */
  if (!in_array('web_id', $lc)) { try { $db->exec("ALTER TABLE leads ADD COLUMN web_id TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS lead_web_id ON leads(web_id) WHERE web_id<>''");
  /* v30: payment receipts — a payment gets its receipt number (PREFIX/RCPT/FY/NNN) the first time its receipt is made, and keeps it.
     Not in the payments column list, so editing a payment can't clear it. */
  /* v32: presence — seen_at = last heartbeat from an open CRM tab, active_at = last time the person used it (unix seconds) */
  $uc = array_column($db->query('PRAGMA table_info(users)')->fetchAll(), 'name');
  foreach (['seen_at', 'active_at'] as $c) if (!in_array($c, $uc)) { try { $db->exec("ALTER TABLE users ADD COLUMN $c INTEGER DEFAULT 0"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  $pc = array_column($db->query('PRAGMA table_info(payments)')->fetchAll(), 'name');
  if ($pc && !in_array('receipt_no', $pc)) { try { $db->exec("ALTER TABLE payments ADD COLUMN receipt_no TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v28: every customer has an owner (the Me / All filter, reassign). Changed only through customers/reassign, never by a save.
     Customers without an owner (all of them the first time): whoever claimed the lead it came from, else the user whose name is in added_by. */
  $cc = array_column($db->query('PRAGMA table_info(customers)')->fetchAll(), 'name');
  if (!in_array('owner_id', $cc)) { try { $db->exec('ALTER TABLE customers ADD COLUMN owner_id INTEGER'); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  $db->exec('CREATE INDEX IF NOT EXISTS cust_owner ON customers(owner_id)');
  $db->exec('UPDATE customers SET owner_id=(SELECT l.assigned_to FROM leads l WHERE l.customer_id=customers.id AND l.assigned_to>0 ORDER BY l.id DESC LIMIT 1) WHERE owner_id IS NULL');
  $db->exec("UPDATE customers SET owner_id=(SELECT u.id FROM users u WHERE lower(trim(u.name))=lower(trim(customers.added_by)) ORDER BY u.active DESC, u.id LIMIT 1) WHERE owner_id IS NULL AND trim(COALESCE(added_by,''))<>''");
  /* v37: lead type on every lead and customer (Meta form leads → Meta, the rest → Office until someone says Own); incentive approval
     and auto amounts on commissions. Amounts already typed count as approved, so nothing changes for them. */
  $db->exec("UPDATE leads SET lead_type=CASE WHEN COALESCE(meta_id,'')<>'' OR source='Meta Ads' THEN 'meta' ELSE 'office' END WHERE COALESCE(lead_type,'') NOT IN ('own','office','meta')");
  $db->exec("UPDATE customers SET lead_type=COALESCE((SELECT l.lead_type FROM leads l WHERE l.customer_id=customers.id ORDER BY l.id DESC LIMIT 1),'office') WHERE COALESCE(lead_type,'') NOT IN ('own','office','meta')");
  /* v38: a customer added directly (no lead behind it) is never Meta */
  $db->exec("UPDATE customers SET lead_type='office' WHERE lead_type='meta' AND id NOT IN (SELECT customer_id FROM leads WHERE customer_id IS NOT NULL)");
  /* v36: Business Associates never have WhatsApp: chats assigned to one go back to unassigned so staff see them again */
  $db->exec("UPDATE wa_chats SET assigned_to=NULL WHERE assigned_to IN (SELECT id FROM users WHERE role='ba')");
  /* v35: Finance › Commission (BA customers) / Incentive (staff customers). One row per customer: the amount the admin agreed,
     paid in two parts (amount, date, transaction ID); visible = the person may see it. user_id is fixed on the first save. */
  $db->exec("CREATE TABLE IF NOT EXISTS commissions(id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER UNIQUE, user_id INTEGER, amount REAL DEFAULT 0, p1_amount REAL DEFAULT 0, p1_date TEXT DEFAULT '', p1_ref TEXT DEFAULT '', p2_amount REAL DEFAULT 0, p2_date TEXT DEFAULT '', p2_ref TEXT DEFAULT '', visible INTEGER DEFAULT 0, note TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP, updated_by TEXT DEFAULT '')");
  $db->exec('CREATE INDEX IF NOT EXISTS comm_user ON commissions(user_id, visible)');
  /* v37 (continued): incentive approval and auto amounts on commissions, after the table exists */
  $cmc = array_column($db->query('PRAGMA table_info(commissions)')->fetchAll(), 'name');
  foreach (["appr TEXT DEFAULT ''", "appr_by TEXT DEFAULT ''", "appr_at TEXT DEFAULT ''", 'auto INTEGER DEFAULT 0', "calc TEXT DEFAULT ''"] as $col) { $cn = strtok($col, ' ');
    if ($cmc && !in_array($cn, $cmc)) { try { $db->exec("ALTER TABLE commissions ADD COLUMN $col"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } } }
  $db->exec("UPDATE commissions SET appr='ok' WHERE COALESCE(appr,'')='' AND (amount>0 OR p1_amount>0)");
  /* v41: the Folder page is a file manager - ds_folders (nested) and datasheets.folder_id; old category files go to "Old uploads" / <category> */
  $db->exec("CREATE TABLE IF NOT EXISTS ds_folders(id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER, name TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP, user TEXT)");
  $db->exec("CREATE INDEX IF NOT EXISTS ds_folders_parent ON ds_folders(parent_id)");
  if (!in_array('folder_id', array_column($db->query('PRAGMA table_info(datasheets)')->fetchAll(), 'name'))) { try { $db->exec('ALTER TABLE datasheets ADD COLUMN folder_id INTEGER'); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  $db->exec("CREATE INDEX IF NOT EXISTS datasheets_folder ON datasheets(folder_id)");
  /* the sweep below runs exactly once (flag ds_fm_migrated); later schema bumps must not touch top-level files */
  if (!$db->query("SELECT 1 FROM settings WHERE k='ds_fm_migrated'")->fetch()) {
    $db->exec('BEGIN IMMEDIATE');
    try {
      if (!$db->query("SELECT 1 FROM settings WHERE k='ds_fm_migrated'")->fetch()) {
        $legacy = array_column($db->query('SELECT id FROM datasheets WHERE folder_id IS NULL')->fetchAll(), 'id');
        if ($legacy) {
          $old = $db->query("SELECT id FROM ds_folders WHERE parent_id IS NULL AND name='Old uploads' COLLATE NOCASE")->fetchColumn();
          if (!$old) { $db->exec("INSERT INTO ds_folders(parent_id,name,user) VALUES(NULL,'Old uploads','System')"); $old = (int)$db->lastInsertId(); }
          $cats = $db->query("SELECT DISTINCT TRIM(category) FROM datasheets WHERE folder_id IS NULL AND TRIM(COALESCE(category,''))<>''")->fetchAll(PDO::FETCH_COLUMN);
          foreach ($cats as $cat) {
            $nm = trim(preg_replace('/[\x00-\x1f\x7f]/', '', str_replace(['/', '\\'], '-', mb_substr($cat, 0, 80))));
            if ($nm === '' || $nm === '.' || $nm === '..') $nm = 'Other';
            $sub = $db->prepare('SELECT id FROM ds_folders WHERE parent_id=? AND name=? COLLATE NOCASE'); $sub->execute([$old, $nm]); $sid = $sub->fetchColumn();
            if (!$sid) { $db->prepare("INSERT INTO ds_folders(parent_id,name,user) VALUES(?,?,'System')")->execute([$old, $nm]); $sid = (int)$db->lastInsertId(); }
            $db->prepare('UPDATE datasheets SET folder_id=? WHERE folder_id IS NULL AND TRIM(category)=?')->execute([$sid, $cat]);
          }
          $db->prepare('UPDATE datasheets SET folder_id=? WHERE folder_id IS NULL')->execute([$old]);
          /* keep the names staff gave: file_name becomes the title (when it differs from the file-name stem) plus the original extension */
          $rs = $db->query('SELECT id,folder_id,title,file_name FROM datasheets WHERE id IN (' . implode(',', array_map('intval', $legacy)) . ') ORDER BY id')->fetchAll();
          $want = []; $used = [];
          foreach ($rs as $r) {
            $ext = pathinfo($r['file_name'], PATHINFO_EXTENSION); $stem = pathinfo($r['file_name'], PATHINFO_FILENAME);
            $t = trim(mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]/', '', str_replace(['/', '\\'], '', (string)$r['title']))), 0, 80));
            if ($t === '' || $t === '.' || $t === '..' || $t === $stem) { $used[(int)$r['folder_id']][mb_strtolower($r['file_name'])] = 1; continue; }
            $want[] = [$r['id'], (int)$r['folder_id'], $t, $ext];
          }
          foreach ($want as [$id, $fo, $t, $ext]) {
            $sfx = $ext === '' ? '' : ".$ext"; $n = $t . $sfx; $k = 2;
            while (isset($used[$fo][mb_strtolower($n)])) $n = $t . ' (' . $k++ . ')' . $sfx;
            $used[$fo][mb_strtolower($n)] = 1;
            $db->prepare('UPDATE datasheets SET file_name=? WHERE id=?')->execute([$n, $id]);
          }
        }
        $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('ds_fm_migrated','1')");
      }
      $db->exec('COMMIT');
    } catch (Throwable $e) { try { $db->exec('ROLLBACK'); } catch (Throwable $e2) { } throw $e; }
  }
  /* v40: customers.pole_no, aadhaar_no, pan_no and the loan_* columns (TEXT, loan_amount kept out of NUMS so blank stays blank) come from the column list above */
  /* v39: customers.premises (Owned / Leased) and customers.transformer (distribution transformer & HT feeder), asked for by the
     KSEB net metering agreement, come from the column list above; plant.meter_by (Consumer / KSEB) lives in the plant JSON */
  /* v34: customers.jansamarth_id (the Jan Samarth solar loan application ID, ANS-SOLAR-…) comes from the column list above */
  /* v33: every customer's empty KSEB sub division / division / circle (and section) filled from the consumer number or section */
  require_once __DIR__ . '/kseb_offices.php';
  kseb_backfill($db);
  /* v42: Accounts. payments.src and customers.loan_bank_email / loan_mgr_name / loan_mgr_phone come from the column lists above */
  $db->exec("CREATE TABLE IF NOT EXISTS acc_materials(id INTEGER PRIMARY KEY AUTOINCREMENT, grp TEXT, name TEXT, unit TEXT DEFAULT 'Nos', gst REAL DEFAULT 18, rate REAL DEFAULT 0, hidden INTEGER DEFAULT 0, sort INTEGER DEFAULT 0, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS accm_name ON acc_materials(grp, lower(name))');
  $db->exec("CREATE TABLE IF NOT EXISTS acc_costs(id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER, material_id INTEGER, grp TEXT, name TEXT, qty REAL DEFAULT 0, unit TEXT DEFAULT '', rate REAL DEFAULT 0, gst REAL DEFAULT 18, supplier TEXT DEFAULT '', bill_no TEXT DEFAULT '', bill_date TEXT DEFAULT '', note TEXT DEFAULT '', auto TEXT DEFAULT '', sort INTEGER DEFAULT 0, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE INDEX IF NOT EXISTS accc_proj ON acc_costs(project_id)');
  $db->exec("CREATE TABLE IF NOT EXISTS acc_expenses(id INTEGER PRIMARY KEY AUTOINCREMENT, date TEXT, cat TEXT, amount REAL DEFAULT 0, gst REAL DEFAULT 0, paid_to TEXT DEFAULT '', mode TEXT DEFAULT '', note TEXT DEFAULT '', created_by INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE INDEX IF NOT EXISTS acce_date ON acc_expenses(date)');
  $db->exec("CREATE TABLE IF NOT EXISTS acc_log(id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT, payment_id INTEGER, customer_id INTEGER, project_id INTEGER, via TEXT, to_whom TEXT, to_addr TEXT DEFAULT '', user_id INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE INDEX IF NOT EXISTS accl_proj ON acc_log(project_id)');
  $db->exec('CREATE INDEX IF NOT EXISTS accl_pay ON acc_log(payment_id)');
  /* the Accounts lists filter by date (payments received, campaign spend) and the pending list reads the last reminder per project */
  foreach (['pay_date ON payments(date)', 'spend_date ON ad_spend(date)', 'accl_kind ON acc_log(kind, project_id)'] as $ix) $db->exec("CREATE INDEX IF NOT EXISTS $ix");
  /* projects.cost_ver: the cost sheet's version, +1 on every acc/cost_save (two people saving the same sheet: the older page gets 409).
     Not in the projects column list, so a project save never touches it. */
  if (!in_array('pending', array_column($db->query('PRAGMA table_info(projects)')->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE projects ADD COLUMN pending TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } } /* v61: steps left for later */
  /* v64: a customer's KSEB consumer-portal login (customer profile › KSEB login). Its own table, so the password — stored encrypted,
     AES-256-GCM with data/mail.key — never rides along with SELECT * FROM customers. */
  $db->exec("CREATE TABLE IF NOT EXISTS kseb_logins(customer_id INTEGER PRIMARY KEY, user_id TEXT DEFAULT '', pw TEXT DEFAULT '', updated TEXT DEFAULT CURRENT_TIMESTAMP, updated_by TEXT DEFAULT '')");
  /* v63, once: papers that were saved before saving a paper marked its checklist line — their Pending lines become Ready too
     (the same pairs as KSEB_PAPER_ITEMS in api/core.php) */
  if (!$db->query("SELECT 1 FROM settings WHERE k='chk_ready_v63'")->fetch()) {
    foreach (['kseb:an2' => 'Annexure II', 'kseb:an3' => 'Annexure III', 'kseb:doi' => 'Details of installation and checklist', 'kseb:wcr' => 'Work completion report',
      'kseb:almm' => 'Vendor declaration associated with the implementation of ALMM order', 'kseb:dcr' => 'DCR certificate', 'kseb:agr' => 'Solar agreement', 'warranty' => 'Warranty certificate'] as $gen => $item) {
      try { $db->prepare("INSERT INTO checklist(project_id,kind,item,status,date,notes)
        SELECT (SELECT p.id FROM projects p WHERE p.customer_id=f.customer_id ORDER BY p.id DESC LIMIT 1), 'kseb', ?, 'Ready', date(f.created), 'Made in the CRM'
        FROM files f WHERE f.gen=? AND EXISTS(SELECT 1 FROM projects p WHERE p.customer_id=f.customer_id) GROUP BY f.customer_id
        ON CONFLICT(project_id,kind,item) DO UPDATE SET status='Ready', date=excluded.date, notes=CASE WHEN COALESCE(notes,'')='' THEN excluded.notes ELSE notes END WHERE checklist.status='Pending'")->execute([$item, $gen]); } catch (PDOException $e) { }
    }
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('chk_ready_v63','1')");
  }
  /* v74: Meta leads somebody deleted are remembered, so the sync does not bring them in again; the ones in the Recycle bin now are added once */
  $db->exec("CREATE TABLE IF NOT EXISTS meta_gone(meta_id TEXT PRIMARY KEY, at TEXT DEFAULT CURRENT_TIMESTAMP)");
  if (!$db->query("SELECT 1 FROM settings WHERE k='meta_gone_v74'")->fetch()) {
    try { $ins = $db->prepare('INSERT OR IGNORE INTO meta_gone(meta_id) VALUES(?)');
      foreach ($db->query("SELECT data FROM trash WHERE data LIKE '%meta_id%'")->fetchAll() as $t) { $d = json_decode((string)$t['data'], true);
        foreach (($d['rows'] ?? []) as $tr) if (($tr[0] ?? '') === 'leads') foreach (($tr[1] ?? []) as $r) if (trim((string)($r['meta_id'] ?? '')) !== '') $ins->execute([trim((string)$r['meta_id'])]); }
      $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('meta_gone_v74','1')"); } catch (Throwable $e) { }
  }
  /* v78: five KSEB office names came in lower case from KSEB's office list (fixed in api/kseb_offices.json); customers filled from it follow */
  foreach (['kseb_section' => 'kolachery', 'kseb_division' => 'karunagappally', 'kseb_circle' => 'kollam', 'kseb_subdivision' => ['kovoor', 'sivapuram']] as $col => $bad)
    foreach ((array)$bad as $b) { try { $db->prepare("UPDATE customers SET $col=? WHERE $col=?")->execute([ucfirst($b), $b]); } catch (Throwable $e) { } }
  /* v77: Subsidy tracker - customers staff put on the Subsidy list, their current status and every change (api/subsidy.php).
     The old project status is carried over once: Under review / Approved / Released become rows on the list. */
  $db->exec("CREATE TABLE IF NOT EXISTS subsidy_track(id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER UNIQUE, status TEXT DEFAULT '', status_date TEXT DEFAULT '', note TEXT DEFAULT '', added_by TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP, updated_by TEXT DEFAULT '')");
  $db->exec("CREATE TABLE IF NOT EXISTS subsidy_log(id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, status TEXT DEFAULT '', date TEXT DEFAULT '', note TEXT DEFAULT '', by TEXT DEFAULT '', at TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE INDEX IF NOT EXISTS subsidy_log_c ON subsidy_log(customer_id)');
  if (!$db->query("SELECT 1 FROM settings WHERE k='subsidy_map_v77'")->fetch()) {
    foreach (['Under review' => 'Subsidy redeem stage', 'Approved' => 'Subsidy redeemed', 'Released' => 'Subsidy disbursed'] as $was => $now) {
      $st = $db->prepare("SELECT customer_id, MAX(date(updated,'+330 minutes')) d FROM projects WHERE subsidy_status=? AND customer_id>0 AND customer_id IN (SELECT id FROM customers) GROUP BY customer_id"); $st->execute([$was]);
      foreach ($st->fetchAll() as $r) {
        $ins = $db->prepare("INSERT OR IGNORE INTO subsidy_track(customer_id, status, status_date, note, added_by, updated_by) VALUES(?,?,?,?,'System','System')"); $ins->execute([$r['customer_id'], $now, (string)$r['d'], "Carried over from the old status \"$was\""]);
        if ($ins->rowCount()) { $db->prepare("INSERT INTO subsidy_log(customer_id, status, date, note, by) VALUES(?,?,?,?,'System')")->execute([$r['customer_id'], $now, (string)$r['d'], "Carried over from the old status \"$was\""]);
          $db->prepare('UPDATE projects SET subsidy_status=? WHERE customer_id=?')->execute([$now, $r['customer_id']]); }
      }
    }
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('subsidy_map_v77','1')");
  }
  /* v76: active / idle time per person per day, counted from the presence heartbeat (api/user.php presence_time_add) */
  $db->exec('CREATE TABLE IF NOT EXISTS presence_day(user_id INTEGER, day TEXT, active_s INTEGER DEFAULT 0, idle_s INTEGER DEFAULT 0, first_at INTEGER DEFAULT 0, last_at INTEGER DEFAULT 0, act_at INTEGER DEFAULT 0, PRIMARY KEY(user_id, day))');
  /* v75: duplicate projects are merged once (trash.php housekeeping, flag proj_dupes_v1) - the hourly upkeep runs with the next request */
  if (!$db->query("SELECT 1 FROM settings WHERE k='proj_dupes_v1'")->fetch()) $db->exec("DELETE FROM settings WHERE k='hk_last'");
  /* v73: leads typed in by hand no longer unlock; the ones the claim clock had already unlocked go back to their holders, once */
  if (!$db->query("SELECT 1 FROM settings WHERE k='claim_hand_restored'")->fetch()) {
    try { if (function_exists('claim_hand_restore')) { claim_hand_restore($db); $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('claim_hand_restored','1')"); } } catch (Throwable $e) { }
  }
  /* v62: KSEB papers already kept get the 200 days too (they were saved with the general keeping time) */
  try { $db->exec("UPDATE files SET life=200 WHERE gen LIKE 'kseb:%' AND COALESCE(life,0)>0 AND life<200"); } catch (PDOException $e) { }
  /* v61: the registration fee payment now comes right after the feasibility payment. A project already at PMSG portal registration
     has not paid it yet (it used to come next): keep it as left for later. A saved stage list gets the new order. */
  if (!$db->query("SELECT 1 FROM settings WHERE k='pipe_order_v61'")->fetch()) {
    $db->exec("UPDATE projects SET pending='[\"reg_pay\"]' WHERE stage='PMSG portal registration' AND COALESCE(pending,'')='' AND id NOT IN (SELECT project_id FROM stage_data WHERE stage='reg_pay' AND file_id IS NOT NULL)");
    $ps = $db->query("SELECT v FROM settings WHERE k='project_stages'")->fetch(); $L = $ps ? json_decode((string)$ps['v'], true) : null;
    if (is_array($L) && in_array('KSEB registration fee payment', $L, true) && in_array('KSEB feasibility payment', $L, true)) {
      $L = array_values(array_diff($L, ['KSEB registration fee payment'])); array_splice($L, array_search('KSEB feasibility payment', $L, true) + 1, 0, ['KSEB registration fee payment']);
      $db->prepare("UPDATE settings SET v=? WHERE k='project_stages'")->execute([json_encode($L, JSON_UNESCAPED_UNICODE)]);
    }
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('pipe_order_v61','1')");
  }
  if (!in_array('cost_ver', array_column($db->query('PRAGMA table_info(projects)')->fetchAll(), 'name'))) { try { $db->exec('ALTER TABLE projects ADD COLUMN cost_ver INTEGER DEFAULT 0'); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v43: the price list's profit % per item and the Project cost sheet's profit % per line (NULL = the default, settings acc_profit_default) */
  foreach (['acc_materials', 'acc_costs'] as $tb) if (!in_array('profit', array_column($db->query("PRAGMA table_info($tb)")->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE $tb ADD COLUMN profit REAL"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v45: an Expense line marked Purchased / Paid (bought 0/1) and the day it was bought (Y-m-d, blank while To buy). Idempotent like v43. */
  foreach (['bought INTEGER DEFAULT 0', "bought_on TEXT DEFAULT ''"] as $def) { $cn = strtok($def, ' '); if (!in_array($cn, array_column($db->query('PRAGMA table_info(acc_costs)')->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE acc_costs ADD COLUMN $def"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } } }
  /* v92: a material line marked Delivered (0/1) at site and the day it came (Y-m-d, blank while not delivered). Idempotent like v45. */
  foreach (['delivered INTEGER DEFAULT 0', "delivered_on TEXT DEFAULT ''"] as $def) { $cn = strtok($def, ' '); if (!in_array($cn, array_column($db->query('PRAGMA table_info(acc_costs)')->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE acc_costs ADD COLUMN $def"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } } }
  /* v93: the type of a team discussion (api/disc.php DISC_TYPES: follow, subsidy, material, ...; '' = General, the ones started before). Idempotent like v45. */
  if (!in_array('type', array_column($db->query('PRAGMA table_info(discussions)')->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE discussions ADD COLUMN type TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v44: material templates for the Project cost sheet (Settings › Material templates): items = JSON [{material_id, grp, name, unit, qty}], names unique in any case */
  $db->exec("CREATE TABLE IF NOT EXISTS acc_tpls(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, items TEXT DEFAULT '[]', updated_by TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS acct_name ON acc_tpls(lower(name))');
  /* payments.src is new: a Loan-mode payment on a loan project recorded before it was the bank's disbursement (only rows with no source, so a rerun changes nothing) */
  $db->exec("UPDATE payments SET src='bank' WHERE (src IS NULL OR src='') AND mode='Loan' AND project_id IN (SELECT id FROM projects WHERE loan='Yes')");
  /* v52: suppliers and their prices per price list item (acc_offers: one per item + supplier + brand). acc_materials.offer_id = the
     supplier price in use (NULL = a dealer price typed by hand); the dealer price itself stays in acc_materials.rate. */
  $db->exec("CREATE TABLE IF NOT EXISTS acc_suppliers(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, tag TEXT DEFAULT '', contact TEXT DEFAULT '', phone TEXT DEFAULT '', email TEXT DEFAULT '', gstin TEXT DEFAULT '', address TEXT DEFAULT '', note TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS accs_name ON acc_suppliers(lower(name))');
  $db->exec("CREATE TABLE IF NOT EXISTS acc_offers(id INTEGER PRIMARY KEY AUTOINCREMENT, material_id INTEGER, supplier_id INTEGER, brand TEXT DEFAULT '', rate REAL DEFAULT 0, ref TEXT DEFAULT '', on_date TEXT DEFAULT '', note TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS acco_one ON acc_offers(material_id, supplier_id, lower(brand))');
  $db->exec('CREATE INDEX IF NOT EXISTS acco_sup ON acc_offers(supplier_id)');
  if (!in_array('offer_id', array_column($db->query('PRAGMA table_info(acc_materials)')->fetchAll(), 'name'))) { try { $db->exec('ALTER TABLE acc_materials ADD COLUMN offer_id INTEGER'); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  require_once __DIR__ . '/acc_seed.php';
  acc_seed($db); // only fills an empty materials list
  acc_prices_v1($db); /* v51: dealer prices from the supplier's quotation and invoice of Nov 2026, once */
  acc_sup_v1($db); /* v52: the two suppliers, their prices and the new items from the papers of Oct-Nov 2026, once */
  acc_sup_v2($db); /* v79: Usha Electricals bill 23405/26-27 of 26-11-2026 — its prices become the dealer prices in use, once */
  acc_sup_v3($db); /* v82: GIG Automation GIGBBTV/26-2711 (27-11-2026) + Transformers and Electrical Industries A 18176/26-27 (23-11-2026), once */
  acc_sup_v4($db); /* v83: Deye hybrid inverters + batteries, WhatsApp price list of 28-11-2026 (dealer prices, no supplier), once */
  acc_sup_v5($db); /* v84: the Deye prices linked to their supplier Rensolve (distributor), once */
  acc_sup_v6($db); /* v89: Usha Electricals bill 23961/26-27 of 02-12-2026 — its prices become the dealer prices in use, 8 new items, once */
  acc_sup_v7($db); /* v96: Green Factory, new supplier — WhatsApp price list of 06-12-2026 as supplier prices (dealer prices in use kept), its other lines as new items, once */
  acc_sup_v8($db); /* v100: POM Systems & Services, new supplier — proforma invoice 191 of 10-12-2026: POM 10 kW 3 phase hybrid inverter + 51.2 V 100 Ah LiFePO4 battery as new items, once */
  /* v43: KSEB fees and stamp paper are passed on at cost, so their price list items get 0 % profit where the % is blank. Once
     (flag acc_fee_pct0), after the seed so a new database gets it too; a % the owner clears later stays blank. Same names as ACC.FEE_NAMES. */
  if (!$db->query("SELECT 1 FROM settings WHERE k='acc_fee_pct0'")->fetch()) {
    $db->exec("UPDATE acc_materials SET profit=0 WHERE profit IS NULL AND lower(trim(name)) IN ('kseb feasibility','kseb registration','stamp paper')");
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('acc_fee_pct0','1')");
  }
  /* v46: fees already paid in Finance before the fee → Project cost sync go onto their customers' Project cost sheets once (flag acc_fee_sync_v1) */
  if (!$db->query("SELECT 1 FROM settings WHERE k='acc_fee_sync_v1'")->fetch() && function_exists('acc_fee_sync')) {
    foreach ($db->query("SELECT customer_id, kind FROM fees WHERE paid=1 AND amount>0 AND kind IN ('feasibility','registration','stamp')")->fetchAll() as $f) acc_fee_sync((int)$f['customer_id'], $f['kind']);
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('acc_fee_sync_v1','1')");
  }
  /* v47: papers the CRM makes for a customer are kept on their Documents page. files.gen = which paper ('' = an uploaded file);
     files.life = days a document is kept: NULL = the usual DOC_LIFE_DAYS, 0 = until someone deletes it (tax bills, warranty cards) */
  $fc = array_column($db->query('PRAGMA table_info(files)')->fetchAll(), 'name');
  if (!in_array('life', $fc)) $db->exec('ALTER TABLE files ADD COLUMN life INTEGER');
  if (!in_array('gen', $fc)) $db->exec("ALTER TABLE files ADD COLUMN gen TEXT DEFAULT ''");
  $db->exec("UPDATE files SET life=0 WHERE kind='warranty' AND life IS NULL");
  /* v48: the total plant cost agreed when a customer is added (api/onboard.php), and whether the KSEB charges are paid on top of it.
     Its own table, so it is never sent along with the customer record. */
  $db->exec("CREATE TABLE IF NOT EXISTS cust_cost(customer_id INTEGER PRIMARY KEY, plant_cost REAL DEFAULT 0, kseb_extra INTEGER DEFAULT 0, kseb_extra_amt REAL DEFAULT 0, updated_by TEXT DEFAULT '', updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  /* v49: Accounts › In progress / Completed. A customer is tracked from their first payment; this table only holds the "Completed" mark
     the accounts team sets once the payment is complete (api/accounts.php acc_track_rows). */
  $db->exec("CREATE TABLE IF NOT EXISTS acc_track(customer_id INTEGER PRIMARY KEY, done INTEGER DEFAULT 0, done_at TEXT DEFAULT '', done_by TEXT DEFAULT '')");
  /* v50: Accounts lists a customer without waiting for a payment. acc_track.show: NULL or 1 = shown (the default), 0 = switched off on the
     customer's Payments tab. Once (flag acc_show_v1): customers already here with nothing to track — no plant cost, no project value, no
     payment — start switched off, so the old imported customers do not fill In progress. */
  if (!in_array('show', array_column($db->query('PRAGMA table_info(acc_track)')->fetchAll(), 'name'))) $db->exec('ALTER TABLE acc_track ADD COLUMN show INTEGER');
  if (!$db->query("SELECT 1 FROM settings WHERE k='acc_show_v1'")->fetch()) {
    $db->exec("INSERT INTO acc_track(customer_id, show) SELECT c.id, 0 FROM customers c WHERE NOT EXISTS(SELECT 1 FROM acc_track t WHERE t.customer_id=c.id)
      AND NOT EXISTS(SELECT 1 FROM projects p WHERE p.customer_id=c.id AND COALESCE(p.cost,0)>0)
      AND NOT EXISTS(SELECT 1 FROM cust_cost cc WHERE cc.customer_id=c.id AND COALESCE(cc.plant_cost,0)>0)
      AND NOT EXISTS(SELECT 1 FROM payments pa JOIN projects p ON p.id=pa.project_id WHERE p.customer_id=c.id)");
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('acc_show_v1','1')");
  }
  require_once __DIR__ . '/qm_seed.php';
  qm_seed($db); // only fills an empty catalogue
  qm_loan_no_sbi($db); /* v90: quotation loan page says "bank", not SBI, in the saved settings too (owner, 2026-12-03), once */
  /* v85: Service desk (api/service*.php, docs/superpowers/specs/2026-11-29-service-desk-design.md). Every table of the module is made
     here at once; later steps of the build only add to this block. Times: created / updated / *_at are UTC (CURRENT_TIMESTAMP, as in
     every other table); tickets.due_by is the local (Asia/Kolkata) deadline 'YYYY-MM-DD HH:MM'; visit / bill dates are 'YYYY-MM-DD'. */
  $addCols = function ($tb, array $defs) use ($db) { $have = array_column($db->query("PRAGMA table_info($tb)")->fetchAll(), 'name');
    foreach ($defs as $col => $def) if (!in_array($col, $have)) { try { $db->exec("ALTER TABLE $tb ADD COLUMN $col $def"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } } };
  $db->exec("CREATE TABLE IF NOT EXISTS tickets(id INTEGER PRIMARY KEY AUTOINCREMENT, no TEXT, customer_id INTEGER, project_id INTEGER, source TEXT DEFAULT 'Call', category TEXT DEFAULT '', priority TEXT DEFAULT 'Normal', status TEXT DEFAULT 'Open', title TEXT DEFAULT '', details TEXT DEFAULT '', assigned_to INTEGER, visit_date TEXT DEFAULT '', due_by TEXT DEFAULT '', warranty TEXT DEFAULT 'unknown', due_alerted INTEGER DEFAULT 0, resolved_at TEXT, closed_at TEXT, created_by INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  /* a ticket's timeline: kind = create / status / assign / note / edit (later steps: job / wa / claim / bill) */
  $db->exec("CREATE TABLE IF NOT EXISTS ticket_log(id INTEGER PRIMARY KEY AUTOINCREMENT, ticket_id INTEGER, kind TEXT, text TEXT DEFAULT '', user_id INTEGER, user TEXT DEFAULT '', at TEXT DEFAULT CURRENT_TIMESTAMP)");
  /* services = the job / visit (the old AMC visit log keeps working: its rows keep the free-text technician) */
  $addCols('services', ['ticket_id' => 'INTEGER', 'customer_id' => 'INTEGER', 'assigned_to' => 'INTEGER', 'checklist' => "TEXT DEFAULT ''", 'readings' => "TEXT DEFAULT ''", 'work_done' => "TEXT DEFAULT ''", 'sign_name' => "TEXT DEFAULT ''",
    'started_at' => 'TEXT', 'done_at' => 'TEXT', 'report_no' => "TEXT DEFAULT ''", 'charge' => 'REAL DEFAULT 0', 'rating' => 'INTEGER', 'feedback' => "TEXT DEFAULT ''"]);
  $addCols('notifs', ['service_id' => 'INTEGER']); /* the service ticket a bell line is about */
  $db->exec("CREATE TABLE IF NOT EXISTS service_files(id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER, slot TEXT, name TEXT, path TEXT, size INTEGER, user TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS amc_plans(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, months INTEGER DEFAULT 12, visits_per_year INTEGER DEFAULT 2, price REAL DEFAULT 0, gst REAL DEFAULT 18, includes TEXT DEFAULT '', hidden INTEGER DEFAULT 0, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS amc_contracts(id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, project_id INTEGER, plan_id INTEGER, start TEXT DEFAULT '', end TEXT DEFAULT '', interval_months INTEGER DEFAULT 6, price REAL DEFAULT 0, status TEXT DEFAULT 'Active', renewed_from INTEGER, bill_id INTEGER, note TEXT DEFAULT '', created_by INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS svc_bills(id INTEGER PRIMARY KEY AUTOINCREMENT, no TEXT, date TEXT DEFAULT '', customer_id INTEGER, kind TEXT DEFAULT 'service', ref_id INTEGER, lines TEXT DEFAULT '[]', taxable REAL DEFAULT 0, gst REAL DEFAULT 0, total REAL DEFAULT 0, paid REAL DEFAULT 0, status TEXT DEFAULT 'Unpaid', note TEXT DEFAULT '', created_by INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS svc_payments(id INTEGER PRIMARY KEY AUTOINCREMENT, bill_id INTEGER, date TEXT DEFAULT '', amount REAL DEFAULT 0, mode TEXT DEFAULT 'Cash', ref_no TEXT DEFAULT '', receipt_no TEXT DEFAULT '', note TEXT DEFAULT '', user TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS warranty_claims(id INTEGER PRIMARY KEY AUTOINCREMENT, no TEXT, customer_id INTEGER, ticket_id INTEGER, item TEXT DEFAULT 'Panel', make TEXT DEFAULT '', model TEXT DEFAULT '', serial TEXT DEFAULT '', fault TEXT DEFAULT '', maker_ref TEXT DEFAULT '', status TEXT DEFAULT 'Raised', log TEXT DEFAULT '[]', new_serial TEXT DEFAULT '', note TEXT DEFAULT '', created_by INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS spares(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, unit TEXT DEFAULT 'Nos', qty REAL DEFAULT 0, min_qty REAL DEFAULT 0, rate REAL DEFAULT 0, hidden INTEGER DEFAULT 0, low_alerted INTEGER DEFAULT 0, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS spare_moves(id INTEGER PRIMARY KEY AUTOINCREMENT, spare_id INTEGER, qty REAL DEFAULT 0, kind TEXT DEFAULT 'In', job_id INTEGER, note TEXT DEFAULT '', user TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS gen_readings(id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, date TEXT DEFAULT '', kwh REAL DEFAULT 0, source TEXT DEFAULT 'Manual', job_id INTEGER, user TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS wa_queue(id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, phone TEXT DEFAULT '', event TEXT DEFAULT '', template TEXT DEFAULT '', lang TEXT DEFAULT 'en', params TEXT DEFAULT '[]', ref TEXT DEFAULT '', status TEXT DEFAULT 'queued', error TEXT DEFAULT '', tries INTEGER DEFAULT 0, sent_at TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP)");
  foreach (['tk_status ON tickets(status)', 'tk_cust ON tickets(customer_id)', 'tk_to ON tickets(assigned_to)', 'tk_proj ON tickets(project_id)', 'tk_prio ON tickets(priority)', 'tk_cat ON tickets(category)', 'tk_due ON tickets(due_by)', 'tk_no ON tickets(no)',
    'tkl_ticket ON ticket_log(ticket_id, id)', 'svc_ticket ON services(ticket_id)', 'svc_cust ON services(customer_id)', 'svc_to ON services(assigned_to, date)', 'notif_service ON notifs(service_id)',
    'svf_job ON service_files(job_id)', 'amcc_cust ON amc_contracts(customer_id)', 'amcc_proj ON amc_contracts(project_id)', 'amcc_plan ON amc_contracts(plan_id)', 'amcc_status ON amc_contracts(status, end)',
    'svb_cust ON svc_bills(customer_id)', 'svb_ref ON svc_bills(kind, ref_id)', 'svb_status ON svc_bills(status)', 'svp_bill ON svc_payments(bill_id)',
    'wcl_cust ON warranty_claims(customer_id)', 'wcl_ticket ON warranty_claims(ticket_id)', 'wcl_status ON warranty_claims(status)', 'spm_spare ON spare_moves(spare_id)', 'spm_job ON spare_moves(job_id)',
    'genr_cust ON gen_readings(customer_id, date)', 'genr_job ON gen_readings(job_id)', 'waq_status ON wa_queue(status)', 'waq_cust ON wa_queue(customer_id)'] as $ix) $db->exec("CREATE INDEX IF NOT EXISTS $ix");
  svc_amc_upgrade($db); /* AMC contracts and bills (Task 3): extra columns, indexes and the one-time copy of the project AMC dates */
  svc_more_upgrade($db); /* claims, spares, generation, feedback (Task 4): alert flags and indexes */
  svc_wa_upgrade($db); /* automatic WhatsApp (Task 5): queue columns, the bell's link to a queue row */
  /* v86: Staff tasks (api/tasks.php, docs/superpowers/specs/2026-11-29-tasks-and-referrals-design.md Part 1). due_date 'YYYY-MM-DD' and
     due_time 'HH:MM' ('' = none) are local (Asia/Kolkata); done_at / created / updated are UTC. checklist = JSON [{t, done}];
     repeat = '' / daily / weekly / monthly / yearly; parent_id = the first task of a repeating series; remind_sent = the task_due bell went out. */
  $db->exec("CREATE TABLE IF NOT EXISTS tasks(id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT DEFAULT '', notes TEXT DEFAULT '', assigned_to INTEGER, created_by INTEGER, due_date TEXT DEFAULT '', due_time TEXT DEFAULT '',
    priority TEXT DEFAULT 'Normal', status TEXT DEFAULT 'Open', done_at TEXT, done_by INTEGER, lead_id INTEGER, customer_id INTEGER, project_id INTEGER, repeat TEXT DEFAULT '', repeat_until TEXT DEFAULT '',
    parent_id INTEGER, checklist TEXT DEFAULT '[]', remind_sent INTEGER DEFAULT 0, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $addCols('notifs', ['task_id' => 'INTEGER']); /* the task a bell line is about */
  foreach (['tsk_to ON tasks(assigned_to, status, due_date)', 'tsk_by ON tasks(created_by, status)', 'tsk_cust ON tasks(customer_id)', 'tsk_lead ON tasks(lead_id)', 'tsk_proj ON tasks(project_id)',
    'tsk_due ON tasks(remind_sent, status, due_date)', 'notif_task ON notifs(task_id)'] as $ix) $db->exec("CREATE INDEX IF NOT EXISTS $ix");
  /* v87: Referral tracking (api/referral.php, the same design note, Part 2). referrers = a customer (customer_id) or a typed person;
     phone_key = the phone's last 10 digits (one row per phone). leads.referrer_id / customers.referrer_id = who referred them: added
     here and deliberately NOT in $E above, so the generic leads/save and customers/save never write them (only referral/set, a new
     record's referrer_id, lead → customer and customer → lead do). referral_rewards = one row per referred customer; paid_on is
     'YYYY-MM-DD' (local), approved_at / created / updated are UTC. notifs.ref_id = the reward a ref_new bell line is about. */
  $db->exec("CREATE TABLE IF NOT EXISTS referrers(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT DEFAULT '', phone TEXT DEFAULT '', phone_key TEXT DEFAULT '', customer_id INTEGER, pay_to TEXT DEFAULT '', note TEXT DEFAULT '',
    created_by INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec("CREATE TABLE IF NOT EXISTS referral_rewards(id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, referrer_id INTEGER, kw REAL DEFAULT 0, rate REAL DEFAULT 0, amount REAL DEFAULT 0, auto INTEGER DEFAULT 1,
    status TEXT DEFAULT 'Pending', approved_by INTEGER, approved_at TEXT, paid_on TEXT DEFAULT '', mode TEXT DEFAULT '', ref_no TEXT DEFAULT '', note TEXT DEFAULT '', reject_reason TEXT DEFAULT '', paid_by INTEGER,
    created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $addCols('leads', ['referrer_id' => 'INTEGER']); $addCols('customers', ['referrer_id' => 'INTEGER']); $addCols('notifs', ['ref_id' => 'INTEGER']);
  $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS rrw_cust ON referral_rewards(customer_id)'); /* one reward per referred customer */
  foreach (['refr_phone ON referrers(phone_key)', 'refr_cust ON referrers(customer_id)', 'refr_by ON referrers(created_by)', 'rrw_ref ON referral_rewards(referrer_id)', 'rrw_status ON referral_rewards(status)',
    'lead_referrer ON leads(referrer_id)', 'cust_referrer ON customers(referrer_id)', 'notif_ref ON notifs(ref_id)'] as $ix) $db->exec("CREATE INDEX IF NOT EXISTS $ix");
  /* v91: Audit log (api/auditlog.php) — who (user id, role), where (m / a = the API call), from which address, the field changes (chg JSON
     [[field, old, new], …]), auto = 1 for a line written by the request recorder (not by an audit() call), n = how many repeats it folds */
  $addCols('audit_log', ['uid' => 'INTEGER', 'role' => "TEXT DEFAULT ''", 'm' => "TEXT DEFAULT ''", 'a' => "TEXT DEFAULT ''", 'ip' => "TEXT DEFAULT ''", 'chg' => 'TEXT', 'auto' => 'INTEGER DEFAULT 0', 'n' => 'INTEGER DEFAULT 1']);
  foreach (['audit_created ON audit_log(created)', 'audit_ent ON audit_log(entity, entity_id)', 'audit_uid ON audit_log(uid, id)'] as $ix) $db->exec("CREATE INDEX IF NOT EXISTS $ix");
  /* v94: sign-in wallpapers (Settings › Company › Sign-in screen): one row per photo in uploads/ (shown 0/1, dim 0-80 = the shade
     behind the card). The single photo of before (settings login.bg + dim) becomes the first wallpaper, once. */
  $db->exec("CREATE TABLE IF NOT EXISTS login_walls(id INTEGER PRIMARY KEY AUTOINCREMENT, file TEXT DEFAULT '', shown INTEGER DEFAULT 1, dim INTEGER DEFAULT 35, added_by TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $lg = $db->query("SELECT v FROM settings WHERE k='login'")->fetchColumn();
  if ($lg !== false) { $lv = json_decode($lg, true) ?: [];
    if (array_key_exists('bg', $lv) || array_key_exists('dim', $lv)) {
      $f = basename((string)($lv['bg'] ?? ''));
      if ($f !== '' && is_file(dirname(__DIR__) . "/uploads/$f")) { $st = $db->prepare('SELECT 1 FROM login_walls WHERE file=?'); $st->execute([$f]);
        if (!$st->fetchColumn()) $db->prepare('INSERT INTO login_walls(file, shown, dim, added_by) VALUES(?,1,?,?)')->execute([$f, max(0, min(80, (int)($lv['dim'] ?? 35))), 'Admin']); }
      unset($lv['bg'], $lv['dim']);
      $db->prepare("UPDATE settings SET v=? WHERE k='login'")->execute([json_encode($lv, JSON_UNESCAPED_UNICODE)]); } }
  /* v95: subsidy remarks (api/subsidy.php remark / remark_del): follow-up notes on a customer's subsidy, any time, apart from the status
     changes; newest shown on hover in the Subsidy list. at = UTC like subsidy_log. */
  $db->exec("CREATE TABLE IF NOT EXISTS subsidy_remarks(id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, text TEXT DEFAULT '', user_id INTEGER, by TEXT DEFAULT '', at TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE INDEX IF NOT EXISTS subsidy_rm_c ON subsidy_remarks(customer_id, id)');
  /* v97: incentive schemes (Settings › Incentives, api/incscheme.php): the admin's rates per month in place of the fixed ones in code.
     tiers = JSON [[up to n-th project | null = and onwards, ₹ per kW], …]; notice = shown to staff at sign-in. The scheme that was
     fixed in code becomes the first row (notice off), once, so every amount stays as it is. */
  $db->exec("CREATE TABLE IF NOT EXISTS inc_schemes(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT DEFAULT '', start_ym TEXT DEFAULT '', end_ym TEXT DEFAULT '',
    own_rate REAL DEFAULT 0, tiers TEXT DEFAULT '[]', msg TEXT DEFAULT '', notice INTEGER DEFAULT 0, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP, updated_by TEXT DEFAULT '')");
  if (!$db->query("SELECT 1 FROM settings WHERE k='inc_schemes_v1'")->fetch()) {
    if (!$db->query('SELECT 1 FROM inc_schemes')->fetch())
      $db->prepare("INSERT INTO inc_schemes(name, start_ym, end_ym, own_rate, tiers, msg, notice, updated_by) VALUES(?,?,'',?,?,'',0,'System')")
        ->execute(['Milestone scheme', INC_SEED_START, INC_SEED_OWN, json_encode(INC_SEED_TIERS)]);
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('inc_schemes_v1','1')");
  }
  /* v98: project execution (customers/exec in api/claims.php): the user the customer's owner picks to carry out the project.
     The customer, its owner and the incentive stay as they are; changed only through customers/exec, never by a save. */
  if (!in_array('exec_id', array_column($db->query('PRAGMA table_info(customers)')->fetchAll(), 'name'))) { try { $db->exec('ALTER TABLE customers ADD COLUMN exec_id INTEGER'); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  $db->exec('CREATE INDEX IF NOT EXISTS cust_exec ON customers(exec_id)');
  /* v99: email delivery confirmation (api/mail.php, "Delivery confirmation"). mail_sent = one row per email sent from the CRM:
     msgid (our Message-ID, how a bounce and the Sent copy are matched), token (the open picture and the "I received it" page),
     receipt (the outgoing server's answer), track (picture + button were added), state sent / delayed / failed / delivered (a "delivered"
     report from a server that sends them), bounce (JSON [{rcpt, why, code, diag}]), opened_at / opens, confirmed_at, delivered_at.
     mail_accounts.bounce_at = when its inbox was last checked for bounces, bounce_uid = the last inbox message looked at. */
  $db->exec("CREATE TABLE IF NOT EXISTS mail_sent(id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, acct_id INTEGER, msgid TEXT, token TEXT, rcpts TEXT DEFAULT '', subject TEXT DEFAULT '', sent_at INTEGER DEFAULT 0, receipt TEXT DEFAULT '', track INTEGER DEFAULT 0, state TEXT DEFAULT 'sent', bounce TEXT DEFAULT '', delivered_at INTEGER DEFAULT 0, opened_at INTEGER DEFAULT 0, opens INTEGER DEFAULT 0, confirmed_at INTEGER DEFAULT 0, customer_id INTEGER, lead_id INTEGER)");
  foreach (['UNIQUE INDEX IF NOT EXISTS ms_token ON mail_sent(token)', 'INDEX IF NOT EXISTS ms_msgid ON mail_sent(user_id, msgid)', 'INDEX IF NOT EXISTS ms_pend ON mail_sent(acct_id, state, sent_at)'] as $ix) $db->exec("CREATE $ix");
  foreach (['bounce_at', 'bounce_uid'] as $col) if (!in_array($col, array_column($db->query('PRAGMA table_info(mail_accounts)')->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE mail_accounts ADD COLUMN $col INTEGER DEFAULT 0"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v101: QR stickers (api/service_qr.php): customers.qr_key / qr_at, the pub_hits counters of the public page */
  if (function_exists('svc_qr_upgrade')) svc_qr_upgrade($db);
  /* v102: visit quality (api/service_quality.php): services.rate_key / rating_by / rated_at (the customer's rating link), tickets.repeat_job */
  if (function_exists('svc_quality_upgrade')) svc_quality_upgrade($db);
  /* v103: leads.consumer_no / tf_status / tf_kw (KSEB consumer number + transformer feasibility, api/plant.php lead_tf_save) come from the
     column list above; tf_on (local 'Y-m-d H:i') / tf_by = when and by whom the transformer check was last changed, set only by the server */
  $lc = array_column($db->query('PRAGMA table_info(leads)')->fetchAll(), 'name');
  foreach (['tf_on', 'tf_by'] as $c) if (!in_array($c, $lc)) { try { $db->exec("ALTER TABLE leads ADD COLUMN $c TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v104: leads.appt_time ('H:i' or '') / appt_note = the time and note of the lead's appointment (leads.appt), set only through
     leads/appt (api/claims.php) so a lead saved from an older page cannot wipe them */
  foreach (['appt_time', 'appt_note'] as $c) if (!in_array($c, $lc)) { try { $db->exec("ALTER TABLE leads ADD COLUMN $c TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v106: ds_folders.token = the folder's public link (api/folder.php folder_link), '' or NULL = not shared */
  if (!in_array('token', array_column($db->query('PRAGMA table_info(ds_folders)')->fetchAll(), 'name'))) { try { $db->exec('ALTER TABLE ds_folders ADD COLUMN token TEXT'); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v107: ds_marks = each person's own stars and last used files on the Folder page. kind 'f' (datasheets.id) / 'd' (ds_folders.id);
     used = when they last opened or shared the file, in milliseconds (0 = never) */
  $db->exec("CREATE TABLE IF NOT EXISTS ds_marks(user_id INTEGER, kind TEXT, item_id INTEGER, star INTEGER DEFAULT 0, used INTEGER DEFAULT 0, PRIMARY KEY(user_id, kind, item_id))");
  /* v108: vendor-customer agreements already kept stay until deleted too (GEN_FOREVER in api/trash.php) */
  $db->exec("UPDATE files SET life=0 WHERE gen='bank:bag'");
  /* v109: customers.alt_phone2 = a third phone number, code_phone = which number gets the OTP ('' / 'phone' / 'alt_phone' / 'alt_phone2').
     Not in the column list above: only the Personal & contact page sets them (api/profile.php), so a customer saved elsewhere cannot blank them */
  $cc = array_column($db->query('PRAGMA table_info(customers)')->fetchAll(), 'name');
  foreach (['alt_phone2', 'code_phone'] as $c) if (!in_array($c, $cc)) { try { $db->exec("ALTER TABLE customers ADD COLUMN $c TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v110: the NOT-Fe page (api/notfe.php): leads.nofeas = 1 while the lead waits there for transformer capacity, and what is filled in there */
  if (!in_array('nofeas', $lc)) { try { $db->exec('ALTER TABLE leads ADD COLUMN nofeas INTEGER DEFAULT 0'); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  foreach (['pincode', 'kseb_section', 'transformer', 'nf_on', 'nf_by', 'nf_told', 'nf_told_by'] as $c) if (!in_array($c, $lc)) { try { $db->exec("ALTER TABLE leads ADD COLUMN $c TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v111: Accounts > Tax bill: a tax bill (gen_docs kind 'tax') marked as filed for GST: when (UTC) and by whom ('' = not filed) */
  $gc = array_column($db->query('PRAGMA table_info(gen_docs)')->fetchAll(), 'name');
  foreach (['filed_at', 'filed_by'] as $c) if (!in_array($c, $gc)) { try { $db->exec("ALTER TABLE gen_docs ADD COLUMN $c TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v113: the Business Associates page (api/associates.php): leads.assoc_id = the associate a lead was converted to (off the Leads page while
     set); leads.web_kind = 'associate' for a website sign-up of an associate, once also for the ones that came in before (by the form's text) */
  $db->exec("CREATE TABLE IF NOT EXISTS associates(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, phone TEXT DEFAULT '', email TEXT DEFAULT '', district TEXT DEFAULT '', place TEXT DEFAULT '', profession TEXT DEFAULT '', status TEXT DEFAULT 'New', note TEXT DEFAULT '',
    owner_id INTEGER DEFAULT 0, user_id INTEGER DEFAULT 0, lead_id INTEGER, added_by TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  if (!in_array('assoc_id', $lc)) { try { $db->exec('ALTER TABLE leads ADD COLUMN assoc_id INTEGER DEFAULT 0'); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  if (!in_array('web_kind', $lc)) { try { $db->exec("ALTER TABLE leads ADD COLUMN web_kind TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; }
    $db->exec("UPDATE leads SET web_kind='associate' WHERE source='Website' AND (notes LIKE '%Website form:%Associates%' OR notes LIKE '%' || char(10) || 'Profession: %')"); }
  /* v114: Business Associates: the next follow-up day, and each associate's remarks and status changes */
  if (!in_array('followup', array_column($db->query('PRAGMA table_info(associates)')->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE associates ADD COLUMN followup TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  $db->exec("CREATE TABLE IF NOT EXISTS assoc_log(id INTEGER PRIMARY KEY AUTOINCREMENT, assoc_id INTEGER, kind TEXT, text TEXT, user TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE INDEX IF NOT EXISTS assoc_log_a ON assoc_log(assoc_id, id)');
  /* v115: associates.fu_sent = the follow-up day its alert went out for (assoc_alerts in api/associates.php) */
  if (!in_array('fu_sent', array_column($db->query('PRAGMA table_info(associates)')->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE associates ADD COLUMN fu_sent TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v116: associates.papers = the onboarding papers received, {name: {on, by}} (api/associates.php) */
  if (!in_array('papers', array_column($db->query('PRAGMA table_info(associates)')->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE associates ADD COLUMN papers TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v117: projects.stuck_sent = the stage and count its last "stuck" alert went out for (api/stage_people.php) */
  if (!in_array('stuck_sent', array_column($db->query('PRAGMA table_info(projects)')->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE projects ADD COLUMN stuck_sent TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v118: leads.qf_sent = the day of the last "quotation but no next call" alert (api/quote_follow.php) */
  if (!in_array('qf_sent', $lc)) { try { $db->exec("ALTER TABLE leads ADD COLUMN qf_sent TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v119: customers.subsidy_seen = 1 once the customer was put on the Subsidy list by itself, or marked not needed (api/after_install.php) */
  if (!in_array('subsidy_seen', array_column($db->query('PRAGMA table_info(customers)')->fetchAll(), 'name'))) { try { $db->exec('ALTER TABLE customers ADD COLUMN subsidy_seen INTEGER DEFAULT 0'); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v120: projects.pay_sent = the day of the last "still owes" alert (api/pay_due.php) */
  if (!in_array('pay_sent', array_column($db->query('PRAGMA table_info(projects)')->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE projects ADD COLUMN pay_sent TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v124: leave cover (api/leave_cover.php): notifs.go = where a cover's line opens, leaves.cover_told = the cover was told this leave began (not for leave before today) */
  if (!in_array('go', array_column($db->query('PRAGMA table_info(notifs)')->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE notifs ADD COLUMN go TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  if (!in_array('cover_told', array_column($db->query('PRAGMA table_info(leaves)')->fetchAll(), 'name'))) { try { $db->exec('ALTER TABLE leaves ADD COLUMN cover_told INTEGER DEFAULT 0'); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v123: why a lead was lost (api/sales_report.php): lost_why, lost_note, lost_on (Y-m-d, local), lost_by. The ones lost before get their day
     and the words typed then; those the CRM marked itself get that reason */
  if (!in_array('lost_why', $lc)) {
    foreach (['lost_why', 'lost_note', 'lost_on', 'lost_by'] as $k) { try { $db->exec("ALTER TABLE leads ADD COLUMN $k TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
    $n = "FROM notes n WHERE n.entity='leads' AND n.entity_id=leads.id AND (n.text LIKE 'Marked lost%' OR n.text LIKE '%marked Lost') ORDER BY n.id DESC LIMIT 1";
    $db->exec("UPDATE leads SET lost_on=date(COALESCE((SELECT n.created $n), updated, created),'+330 minutes'), lost_by=COALESCE((SELECT n.user $n),''),
      lost_note=COALESCE((SELECT CASE WHEN n.text LIKE 'Marked lost: %' THEN substr(n.text,14) ELSE '' END $n),''), lost_why=COALESCE((SELECT CASE WHEN n.text LIKE 'Not attended within % — marked Lost' THEN 'Nobody attended in time' ELSE '' END $n),'') WHERE status='Lost' AND COALESCE(lost_on,'')=''");
  }
  /* v122: projects.loan_start = the day the bank's loan letter was put in Documents (api/loan_follow.php loans/letter) */
  /* v121: projects.loan_fu = the last call to the bank (JSON), loan_sent = the day of the last loan alert (api/loan_follow.php) */
  foreach (['loan_fu', 'loan_sent', 'loan_start'] as $k) if (!in_array($k, array_column($db->query('PRAGMA table_info(projects)')->fetchAll(), 'name'))) { try { $db->exec("ALTER TABLE projects ADD COLUMN $k TEXT DEFAULT ''"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  /* v125: Loan follow-up is a list of customers added by hand (api/loan_follow.php): one the bank was already called about stays on it (runs once) */
  if (!$db->query("SELECT 1 FROM settings WHERE k='loan_list_v1'")->fetchColumn()) { $s = $db->prepare("UPDATE projects SET loan_start=? WHERE id=?");
    if (in_array('loan_start', array_column($db->query('PRAGMA table_info(projects)')->fetchAll(), 'name'))) foreach ($db->query("SELECT id, loan_fu FROM projects WHERE COALESCE(loan_fu,'')<>'' AND COALESCE(loan_start,'')=''")->fetchAll() as $r) { $f = json_decode((string)$r['loan_fu'], true); if (!empty($f['on'])) $s->execute([$f['on'], $r['id']]); }
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('loan_list_v1','1')"); }
  $db->exec('ANALYZE'); // give the query planner row counts for the new indexes
}

/* Service desk AMC + bills (api/service_amc.php). Called from migrate() (v85) and again by svc_amc_ready() when a database already at v85
   lacks the flag 'svc_amc_v1', so a copy made before this step still gets the columns. Safe to run any number of times:
   - services.contract_id = the AMC contract a job (visit) belongs to (how AMC jobs and their tickets link to a contract);
   - amc_contracts.visit_alerted = the visit date the automatic AMC ticket was made for (fire once per contract + visit date);
     amc_contracts.end_alerted = the "AMC ends in 30 days" bell alert went out (reset when the end date changes);
   - once (flag svc_amc_mig_v1): every project with an AMC start becomes a contract with no plan and price 0 (Expired when its end has
     passed). Projects that already have a contract are skipped, so deleting the flag and running it again adds nothing twice. */
function svc_amc_upgrade($db) {
  $have = fn($tb) => array_column($db->query("PRAGMA table_info($tb)")->fetchAll(), 'name');
  /* v2 (owner 2026-12-12, periodic maintenance every 3 months): amc_contracts.first_visit (visit marks before it are skipped),
     amc_plans.visit_type (the job the automatic visit gets), services.works (the work ticked on the job card) */
  foreach ([['services', 'contract_id', 'INTEGER'], ['amc_contracts', 'visit_alerted', "TEXT DEFAULT ''"], ['amc_contracts', 'end_alerted', 'INTEGER DEFAULT 0'],
    ['amc_contracts', 'first_visit', "TEXT DEFAULT ''"], ['amc_plans', 'visit_type', "TEXT DEFAULT ''"], ['services', 'works', "TEXT DEFAULT ''"]] as [$tb, $col, $def])
    if (!in_array($col, $have($tb))) { try { $db->exec("ALTER TABLE $tb ADD COLUMN $col $def"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  foreach (['svc_contract ON services(contract_id, status)', 'svb_no ON svc_bills(no)', 'svp_receipt ON svc_payments(receipt_no)'] as $ix) $db->exec("CREATE INDEX IF NOT EXISTS $ix");
  if (!$db->query("SELECT 1 FROM settings WHERE k='svc_amc_mig_v1'")->fetch()) {
    $st = $db->prepare("INSERT INTO amc_contracts(customer_id, project_id, plan_id, start, end, interval_months, price, status, note)
      SELECT p.customer_id, p.id, NULL, substr(p.amc_start, 1, 10), substr(COALESCE(p.amc_end, ''), 1, 10),
        CASE WHEN CAST(p.amc_interval AS INTEGER) BETWEEN 1 AND 24 THEN CAST(p.amc_interval AS INTEGER) ELSE 6 END, 0,
        CASE WHEN COALESCE(p.amc_end, '') <> '' AND substr(p.amc_end, 1, 10) < ? THEN 'Expired' ELSE 'Active' END, 'From the project AMC dates'
      FROM projects p WHERE COALESCE(p.amc_start, '') <> '' AND p.customer_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM amc_contracts a WHERE a.project_id = p.id)");
    $st->execute([date('Y-m-d')]);
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('svc_amc_mig_v1','1')");
  }
  /* the plan the owner asked for (2026-12-12): a visit every 3 months for a year, free unless a price is set; managers can edit or hide it */
  if (!$db->query("SELECT 1 FROM settings WHERE k='svc_pm_plan_v1'")->fetch()) {
    if (!$db->query("SELECT 1 FROM amc_plans WHERE lower(name)='periodic maintenance'")->fetch())
      $db->exec("INSERT INTO amc_plans(name, months, visits_per_year, price, gst, includes, visit_type) VALUES('Periodic maintenance', 12, 4, 0, 18, 'A visit every 3 months: check-up, panel cleaning and any other issue', 'Periodic maintenance')");
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('svc_pm_plan_v1','1')"); }
  $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('svc_amc_v1','1')");
  $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('svc_amc_v2','1')");
}

/* Service desk claims / spares / generation / feedback (api/service_more.php). From migrate() (v85) and svc_more_ready() when a database
   already at v85 lacks the flag 'svc_more_v1'. Safe to run again:
   - warranty_claims.serial_unknown = the claim's Panel / Inverter serial is not in the customer's plant list (a warning, allowed);
   - gen_readings.low_alerted = the low-generation bell alert went out for this (latest) reading;
   - services.rating_alerted = the managers were told about a rating of 2 or less on this job (re-armed above 2). */
function svc_more_upgrade($db) {
  $have = fn($tb) => array_column($db->query("PRAGMA table_info($tb)")->fetchAll(), 'name');
  foreach ([['warranty_claims', 'serial_unknown', 'INTEGER DEFAULT 0'], ['gen_readings', 'low_alerted', 'INTEGER DEFAULT 0'], ['services', 'rating_alerted', 'INTEGER DEFAULT 0']] as [$tb, $col, $def])
    if (!in_array($col, $have($tb))) { try { $db->exec("ALTER TABLE $tb ADD COLUMN $col $def"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  foreach (['wcl_no ON warranty_claims(no)', 'spares_name ON spares(name)', 'svc_done ON services(status, done_at)'] as $ix) $db->exec("CREATE INDEX IF NOT EXISTS $ix");
  $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('svc_more_v1','1')");
}

/* Service desk automatic WhatsApp (api/service_wa.php). Called from migrate() (v85) and by svc_wa_ready() on a database already at v85.
   wa_queue: ticket_id (the timeline it reports to), text (the click-to-chat text if sending fails), created_by, tried_at (UTC, the last try),
   fail_alerted (the wa_fail bell sent once), wamid / chat_id (the sent message in the inbox); notifs.wa_queue_id = the row a wa_fail line is about. */
function svc_wa_upgrade($db) {
  $have = fn($tb) => array_column($db->query("PRAGMA table_info($tb)")->fetchAll(), 'name');
  foreach ([['wa_queue', 'ticket_id', 'INTEGER'], ['wa_queue', 'text', "TEXT DEFAULT ''"], ['wa_queue', 'created_by', 'INTEGER'], ['wa_queue', 'tried_at', 'TEXT'], ['wa_queue', 'fail_alerted', 'INTEGER DEFAULT 0'],
      ['wa_queue', 'wamid', "TEXT DEFAULT ''"], ['wa_queue', 'chat_id', 'INTEGER'], ['notifs', 'wa_queue_id', 'INTEGER']] as [$tb, $col, $def])
    if (!in_array($col, $have($tb))) { try { $db->exec("ALTER TABLE $tb ADD COLUMN $col $def"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  foreach (['waq_ref ON wa_queue(event, ref)', 'waq_ticket ON wa_queue(ticket_id)'] as $ix) $db->exec("CREATE INDEX IF NOT EXISTS $ix");
  $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('svc_wa_v1','1')");
}

// v1 (single-table) customers -> projects, once.
function migrateV1($db) {
  if ($db->query("SELECT 1 FROM settings WHERE k='v1_migrated'")->fetch()) return;
  $have = array_column($db->query('PRAGMA table_info(customers)')->fetchAll(), 'name');
  if (in_array('stage', $have)) {
    $map = ['Lead'=>'Survey','Site Survey'=>'Survey','Quotation'=>'Quotation','Negotiation'=>'Quotation','Approved'=>'Approval','Installation'=>'Installation','Commissioned'=>'Commissioned','Lost'=>'Closed'];
    foreach ($db->query('SELECT * FROM customers')->fetchAll() as $c) {
      if (!empty($c['quote']) || !empty($c['kw']) || ($c['stage'] ?? 'Lead') !== 'Lead') {
        $db->prepare('INSERT INTO projects(customer_id,title,kw,panel,inverter,stage,cost,application_no,notes) VALUES(?,?,?,?,?,?,?,?,?)')
           ->execute([$c['id'], ($c['kw'] ? $c['kw'] . ' kW ' : '') . 'Solar', $c['kw'], $c['panel'], $c['inverter'], $map[$c['stage']] ?? 'Survey', $c['quote'] ?? 0, $c['kseb_ref'] ?? '', '']);
        $pid = $db->lastInsertId();
        if (!empty($c['paid'])) $db->prepare('INSERT INTO payments(project_id,date,amount,mode,note) VALUES(?,?,?,?,?)')->execute([$pid, substr($c['updated'] ?? '', 0, 10), $c['paid'], '', 'Migrated from v1']);
      }
    }
  }
  $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('v1_migrated','1')");
}

function defaults() {
  return [
    'company' => ['name'=>'Jasper Solar Solutions','gstin'=>'32CZHPA7698N1ZR','address'=>'Nedumangad, Thiruvananthapuram, Kerala','phone'=>'','email'=>'','quote_prefix'=>'JS','terms'=>"1. Prices valid for 15 days.\n2. 50% advance with order, balance on commissioning.\n3. 25 years panel performance warranty, 5 years inverter warranty (as per manufacturer).\n4. Net-metering and KSEB formalities handled by Jasper Solar.\n5. Central subsidy (PM Surya Ghar) credited by the government directly to the customer's bank account."],
    'gst_rate' => 8.9,
    /* the numbers the CRM works by (Settings › Rules): how long things are kept and when it acts on its own. Read with rule('…'). */
    'rules' => ['doc_days' => 365, 'gen_days' => 120, 'trash_hours' => 72, 'lead_lost_hours' => 24, 'lead_remind_min' => 15, 'disc_remind_min' => 60, 'disc_end_hours' => 48, 'feas_valid_days' => 30, 'feas_alert_days' => 3, 'claim_hours' => 36, 'idle_min' => 30, 'slow_days' => 10, 'quote_days' => 2, 'pay_days' => 7, 'loan_days' => 7],
    /* the document chips on a customer's Documents page (Settings › Documents) */
    'doc_types' => ['Aadhaar card', 'Aadhaar card back side', 'Aadhaar 2', 'PAN card', 'Electricity bill', 'Latest paid bill', 'Passbook', 'Passbook or cancelled cheque', 'DCR Certificate',
      'Loan Quotation', 'Loan Papers', 'Building tax', 'Land tax', 'Agreement', 'Feasibility', 'Acknowledgement', 'Site Photo', 'Geo-tagged Photo', 'Customer Geo Tagged Photo'],
    'lead_target' => 1000, // leads per month (dashboard: Lead target)
    'customer_target' => 2000, // customers per year (dashboard: Customer target)
    'role_perms' => [],
    'navy' => 1, // Settings › Company › Navy look (assets/navy.css): 1 = on, for everyone
    'mods_off' => [], // Settings › Modules: the parts switched off (MOD_SWITCHES)
    'ds_categories' => ['Solar Panel', 'On-Grid String Inverter', 'Micro Inverter', 'SolarEdge'],
    'login' => ['tagline' => 'Max speed CRM', 'nature' => 1, 'tank' => 1], /* nature = the picture of the day is shown instead of everything else (owner 2026-12-24); tank = the goldfish tank is in the sign-in rotation; the wallpapers are rows of login_walls (v94) */
    'lead_sources' => ['Meta Ads','Referral','Website','Other'],
    'leave_cover' => 0, /* the user who covers for people on leave, 0 = nobody (api/leave_cover.php) */
    'lost_reasons' => ['Price too high', 'Loan not approved', 'Went with another company', 'Site or roof not suitable', 'KSEB not feasible', 'Not interested now', 'Could not reach them', 'Wrong enquiry', 'Other'],
    'lead_statuses' => ['New','Contacted','Site Visit','Quoted','Won','Lost'],
    'project_stages' => ['Customer','KSEB feasibility check','Loan registration','KSEB feasibility payment','KSEB registration fee payment','PMSG portal registration','Material delivery','Structure installation','Electrical installation','KSEB documents submission','DISCOM inspection','DISCOM net-meter commissioning','Subsidy process','Tax bill generation','Warranty card delivery','Project completed'],
    'subsidy_steps' => ['Registered on PM Surya Ghar portal','Application submitted (consumer no. + bank)','KSEB feasibility approval','Vendor selected on portal','Installation completed','Net-meter installed','Commissioning report submitted','Bank account details verified','Portal inspection done','Subsidy released to customer'],
    'kseb_items' => KSEB_ITEMS,
    'kseb_items_rev' => 0, // 2 once kseb_items_upgrade() has run on this database
    'subsidy_rates' => ['per_kw_first2' => 30000, 'third_kw' => 18000, 'cap' => 78000],
    'catalog' => [
      ['desc'=>'Solar PV module 550 Wp (DCR) ','rate'=>0],['desc'=>'Grid-tie inverter','rate'=>0],['desc'=>'Mounting structure (GI)','rate'=>0],
      ['desc'=>'DC/AC cables, MC4, earthing, LA','rate'=>0],['desc'=>'Net-meter & KSEB formalities','rate'=>0],['desc'=>'Installation & commissioning','rate'=>0]],
    'wa_templates' => [
      ['name'=>'Greeting','text'=>"Hello {name}, this is {company}. Thank you for your interest in rooftop solar. When can we schedule a free site visit?"],
      ['name'=>'Quotation sent','text'=>"Hello {name}, we have shared your solar quotation ({quote_no}) for ₹{amount}. Please let us know if you have any questions."],
      ['name'=>'Follow-up','text'=>"Hello {name}, following up on your rooftop solar enquiry with {company}. Shall we proceed with the next step?"],
      ['name'=>'Document request','text'=>"Hello {name}, for your KSEB / PM Surya Ghar application please send: latest electricity bill, Aadhaar, bank passbook copy and a roof photo."],
      ['name'=>'Installation date','text'=>"Hello {name}, your solar installation is scheduled on {date}. Our team will contact you before arriving."],
      ['name'=>'Payment due','text'=>"Hello {name}, a balance of ₹{amount} is pending for your solar installation. Kindly arrange the payment. Thank you."],
    ],
  ];
}
// KSEB documentation checklist: the list KSEB asks for with every solar application (Nov 2026).
const KSEB_ITEMS = ['Annexure II', 'Details of installation and checklist', 'Test cum completion certificate', 'Single line drawing',
  'Panel datasheet', 'Inverter datasheet', 'BIS certificate of panel', 'BIS certificate of inverter', 'Work completion report',
  'Panel serial number certificate', 'DCR certificate', 'Energy meter calibration report', 'Annexure III', 'Warranty certificate',
  'Vendor declaration associated with the implementation of ALMM order', 'Inspection report', 'Solar agreement'];
// old checklist items whose ticks and uploaded files carry over to the new list
const KSEB_ITEMS_MAP = ['Single line diagram' => 'Single line drawing', 'Inverter datasheet & warranty' => 'Inverter datasheet',
  'Panel DCR certificate & warranty card' => 'DCR certificate', 'Agreement with KSEB' => 'Solar agreement'];
// once per database (no schema bump): switch to KSEB_ITEMS, carry matching ticks and files over, remember it in kseb_items_rev
function kseb_items_upgrade(&$s) {
  foreach (KSEB_ITEMS_MAP as $old => $new) {
    q("UPDATE OR IGNORE checklist SET item=? WHERE kind='kseb' AND item=?", [$new, $old]);
    q("UPDATE files SET item=? WHERE kind='kseb' AND item=?", [$new, $old]);
  }
  foreach (['kseb_items' => KSEB_ITEMS, 'kseb_items_rev' => 2] as $k => $v)
    q('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v', [$k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
  $s['kseb_items'] = KSEB_ITEMS; $s['kseb_items_rev'] = 2;
}

/* Company details (Settings › Company): a field left empty takes the current details — the company block of the Quotation maker first, then the built-in ones.
   Nov 2026: "Save company" stored an empty record for a while (it read the wrong card), which blanked the form and took the GSTIN off tax bills and receipts;
   filling here brings the details back everywhere. $qmRaw = the stored qm_settings JSON (may be null). */
function company_fill($co, $qmRaw = null) {
  $def = defaults()['company']; $co = is_array($co) ? $co : []; $o = [];
  foreach ($def as $k => $_) $o[$k] = trim((string)($co[$k] ?? ''));
  $ids = ['name', 'gstin', 'phone', 'email', 'address'];
  $blank = !array_filter(array_intersect_key($o, array_flip([...$ids, 'terms'])), fn($v) => $v !== ''); /* nothing typed at all = the wiped record */
  if (array_filter($ids, fn($k) => $o[$k] === '')) {
    $saved = $qmRaw ? json_decode($qmRaw, true) : null;
    $qc = (array)(is_array($saved) ? ($saved['company'] ?? []) : []) + (defined('QM_DEFAULTS') ? QM_DEFAULTS['company'] : []);
    $qm = ['name' => trim((string)($qc['name'] ?? '')), 'phone' => trim((string)($qc['phone'] ?? '')), 'email' => trim((string)($qc['email'] ?? '')), 'address' => '', 'gstin' => ''];
    if (strcasecmp($qm['name'], $def['name']) === 0) $qm['name'] = $def['name']; /* same name: keep the ordinary spelling, not the capitals of the letterhead */
    foreach ((array)($qc['lines'] ?? []) as $l) if (preg_match('/office|address/i', (string)($l['label'] ?? ''))) { $qm['address'] = trim((string)($l['text'] ?? '')); break; }
    if (preg_match('/\b\d{2}[A-Z]{5}\d{4}[A-Z][A-Z\d]Z[A-Z\d]\b/', strtoupper((string)($qc['gstin'] ?? '')), $g)) $qm['gstin'] = $g[0];
    foreach ($ids as $k) if ($o[$k] === '') $o[$k] = $qm[$k] !== '' ? $qm[$k] : $def[$k];
  }
  if ($o['quote_prefix'] === '') $o['quote_prefix'] = $def['quote_prefix'];
  if ($o['terms'] === '' && ($blank || !array_key_exists('terms', $co))) $o['terms'] = $def['terms']; /* terms cleared on purpose stay empty */
  return $o;
}

/* Rules the owner can change in Settings › Rules: [smallest, largest] allowed, and the name used in messages. The defaults are in defaults()['rules']. */
const RULE_LIMITS = ['doc_days' => [30, 3650], 'gen_days' => [7, 3650], 'trash_hours' => [1, 720], 'lead_lost_hours' => [1, 720], 'lead_remind_min' => [5, 240], 'disc_remind_min' => [15, 240], 'disc_end_hours' => [1, 720], 'feas_valid_days' => [1, 365], 'feas_alert_days' => [0, 60], 'claim_hours' => [1, 720], 'idle_min' => [5, 720], 'slow_days' => [1, 365], 'quote_days' => [0, 30], 'pay_days' => [0, 90], 'loan_days' => [0, 90]];
const RULE_NAMES = ['doc_days' => 'Days an uploaded document is kept', 'gen_days' => 'Days a paper made in the CRM is kept', 'trash_hours' => 'Hours an item stays in the Recycle bin', 'lead_lost_hours' => 'Hours before an unattended new lead is marked Lost',
  'lead_remind_min' => 'Minutes between reminders about waiting leads', 'disc_remind_min' => 'Minutes between reminders about an unread team discussion', 'disc_end_hours' => 'Hours without a new message before a team discussion ends by itself', 'feas_valid_days' => 'Days a feasibility payment is valid', 'feas_alert_days' => 'Days before the feasibility runs out to warn', 'claim_hours' => 'Hours a claimed lead stays locked before it unlocks (if not converted)', 'idle_min' => 'Minutes without activity before a user is signed out', 'slow_days' => 'Days in one stage before a customer is marked slow', 'quote_days' => 'Days after a quotation is given before the call-back', 'pay_days' => 'Days without a payment before staff are told to collect', 'loan_days' => 'Days between calls to the bank about a loan'];
function rule($k) { $v = settings()['rules'][$k] ?? null; [$lo, $hi] = RULE_LIMITS[$k]; return is_numeric($v) ? max($lo, min($hi, (int)$v)) : (int)defaults()['rules'][$k]; }

function settings($fresh = false) { // read once per request; only the keys we use (skips big blobs such as mail / Meta state)
  static $s = null;
  if ($s !== null && !$fresh) return $s;
  $s = defaults(); $keys = array_keys($s); $qm = null;
  foreach (rows('SELECT k,v FROM settings WHERE k IN (' . implode(',', array_fill(0, count($keys), '?')) . ",'qm_settings')", $keys) as $r) {
    if ($r['k'] === 'qm_settings') { $qm = $r['v']; continue; } /* only read for the company details below */
    $s[$r['k']] = json_decode($r['v'], true);
  }
  $s['company'] = company_fill($s['company'], $qm);
  if ((int)($s['kseb_items_rev'] ?? 0) < 2) kseb_items_upgrade($s);
  return $s;
}

/* One line of the Audit log. Also who (user id, role), the API call and the address; housekeeping's own lines are the System's.
   alog_mark() tells the request recorder (api/auditlog.php) that this request wrote its own line, so it adds no second one. */
function audit($action, $entity, $id = null, $detail = '') {
  $sys = !empty($GLOBALS['ALOG_SYS']); $c = $GLOBALS['ALOG'] ?? [];
  q('INSERT INTO audit_log(user,action,entity,entity_id,detail,uid,role,m,a,ip) VALUES(?,?,?,?,?,?,?,?,?,?)', [$sys ? 'System' : ($_SESSION['username'] ?? '-'), $action, $entity, $id, $detail,
    $sys ? null : ((int)($_SESSION['uid'] ?? 0) ?: null), $sys ? '' : (string)($_SESSION['role'] ?? ''), $sys ? '' : (string)($c['m'] ?? ''), $sys ? '' : (string)($c['a'] ?? ''), $sys || !function_exists('client_ip') ? '' : client_ip()]);
  if (!$sys && function_exists('alog_mark')) alog_mark((int)db()->lastInsertId(), (string)$entity, $id);
}
function pick($in, $cols) {
  $r = [];
  foreach ($cols as $c) {
    $v = $in[$c] ?? null;
    if (in_array($c, IDS)) $r[$c] = ($v === null || $v === '' || (int)$v === 0) ? null : (int)$v;
    elseif (in_array($c, NUMS)) $r[$c] = (float)$v;
    else $r[$c] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : trim((string)$v);
  }
  return $r;
}

/* the sign-in page's look (auth/status brand): tagline, whether the picture of the day shows (then nothing else does), whether the goldfish tank is in the rotation, and the switched-on wallpapers
   whose file is there (oldest first). Each device shows the next one in turn (LG.wallPick, app53.js). */
function branding() {
  $r = row("SELECT v FROM settings WHERE k='login'"); /* only this row: it is read on every signed-out visit */
  $v = ($r ? (json_decode($r['v'], true) ?: []) : []) + defaults()['login'];
  return ['tagline' => (string)$v['tagline'], 'nature' => !empty($v['nature']), 'tank' => !empty($v['tank']), 'walls' => array_values(array_map(fn($w) => ['id' => $w['id'], 'url' => $w['url'], 'dim' => $w['dim']], array_filter(login_walls(), fn($w) => $w['shown'])))];
}
const LOGIN_WALLS_MAX = 20; /* sign-in wallpapers kept at most */
/* every wallpaper row whose file is in uploads/ (a file deleted by hand leaves its row out) */
function login_walls() {
  $dir = dirname(__DIR__) . '/uploads'; $r = [];
  foreach (rows('SELECT * FROM login_walls ORDER BY id') as $w) {
    $f = basename((string)$w['file']); if ($f === '' || !is_file("$dir/$f")) continue;
    $r[] = ['id' => (int)$w['id'], 'url' => "uploads/$f?v=" . filemtime("$dir/$f"), 'dim' => max(0, min(80, (int)$w['dim'])), 'shown' => (int)$w['shown'] ? 1 : 0, 'added_by' => (string)$w['added_by'], 'created' => (string)$w['created']];
  }
  return $r;
}

function strip_fin($r) {
  if (can('finance')) return $r;
  foreach (['cost', 'paid', 'budget', 'subsidy_amount', 'due', 'total', 'spend', 'amount', 'quote'] as $k) unset($r[$k]);
  if (isset($r['payments'])) $r['payments'] = [];
  if (isset($r['stage_data'])) foreach ($r['stage_data'] as &$d) unset($d['amount']);
  if (isset($r['services'])) foreach ($r['services'] as &$s) unset($s['cost'], $s['charge']); /* charge: a Service desk job's */
  if (isset($r['projects']) && is_array($r['projects'])) foreach ($r['projects'] as &$p) unset($p['cost'], $p['paid'], $p['subsidy_amount']); // customer detail
  if (isset($r['quotes']) && is_array($r['quotes'])) foreach ($r['quotes'] as &$x) unset($x['total']);
  return $r;
}

/* An alert for one user (the bell, desktop and phone notifications): the one place that writes it. $ref = what it is about
   (customer_id, lead_id, discussion_id, quote_id, service_id = a service ticket, task_id = a staff task, ref_id = a referral reward - any of them); $from = who caused it (a user id), null for the CRM itself. */
function notif_add($to, $kind, $text, array $ref = [], $from = null) {
  $to = (int)$to; if (!$to) return;
  $id = fn($k) => (int)($ref[$k] ?? 0) ?: null;
  q('INSERT INTO notifs(user_id,kind,discussion_id,customer_id,lead_id,quote_id,service_id,task_id,ref_id,from_id,text) VALUES(?,?,?,?,?,?,?,?,?,?,?)', [$to, (string)$kind, $id('discussion_id'), $id('customer_id'), $id('lead_id'), $id('quote_id'), $id('service_id'), $id('task_id'), $id('ref_id'), $from === null ? null : (int)$from, (string)$text]);
  cover_copy($to, (string)$kind, (string)$text, $ref, $from); /* on leave: the cover is told too (api/leave_cover.php) */
}
/* ...from the signed-in person to somebody else (never to themself), cut to 200 characters */
function notif_from_me($to, $kind, $text, array $ref = []) { if ((int)$to && (int)$to !== uid()) notif_add($to, $kind, mb_substr((string)$text, 0, 200), $ref, uid()); }
