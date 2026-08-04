
<?php
// employee.php — Employee Base (theme matched, action buttons inline like student.php)
require_once __DIR__ . '/logic/license.php';
lic_gate();
require_once(__DIR__ . '/logic/connection.php');
session_start();
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$user     = $_SESSION['fullname'] ?? 'Admin';
$initials = strtoupper(mb_substr(trim($user), 0, 2));

// ── Minimal runtime migrations ─────────────────────────────────────────────
try {
    $empCols = [];
    foreach ($conn->query("PRAGMA table_info(employees)") as $c) $empCols[] = $c['name'];
    if (!in_array('gender', $empCols, true)) $conn->exec("ALTER TABLE employees ADD COLUMN gender TEXT DEFAULT 'Male'");
} catch (Exception $e) {}
try {
    $pastCols = [];
    foreach ($conn->query("PRAGMA table_info(past_employees)") as $c) $pastCols[] = $c['name'];
    if (!in_array('gender', $pastCols, true)) $conn->exec("ALTER TABLE past_employees ADD COLUMN gender TEXT DEFAULT 'Male'");
} catch (Exception $e) {}

// ── Helpers ───────────────────────────────────────────────────────────────
function vss_parse_date(?string $s): ?DateTime {
    $s = trim((string)$s);
    if ($s === '') return null;
    try { return new DateTime($s); } catch (Exception $e) { return null; }
}
function vss_duration_text(?string $from, ?string $to): string {
    $a = vss_parse_date($from);
    $b = vss_parse_date($to);
    if (!$a || !$b) return '';
    if ($b < $a) { $tmp = $a; $a = $b; $b = $tmp; }
    $d = $a->diff($b);
    return "{$d->y}y {$d->m}m {$d->d}d";
}

// ── POST Handlers ──────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action  = $_POST['action'] ?? '';
    $backUrl = $_POST['back_url'] ?? 'employee.php';

    if ($action === 'add_employee') {
        $name   = trim($_POST['name'] ?? '');
        $phone  = trim($_POST['phone'] ?? '');
        $cnic   = trim($_POST['cnic'] ?? '');
        $addr   = trim($_POST['address'] ?? '');
        $qual   = trim($_POST['qualification'] ?? '');
        $gender = trim($_POST['gender'] ?? 'Male');
        $type   = trim($_POST['emp_type'] ?? 'Teacher');
        $join   = trim($_POST['joining_date'] ?? date('Y-m-d'));
        $pay    = (float)str_replace(',', '', $_POST['pay'] ?? '0');

        if (!$name) {
            $_SESSION['flash'] = ['msg' => 'Employee name required.', 'err' => true];
            header("Location: $backUrl"); exit;
        }
        $maxA = (int)$conn->query("SELECT COALESCE(MAX(reg_no),0) FROM employees")->fetchColumn();
        $maxP = (int)$conn->query("SELECT COALESCE(MAX(reg_no),0) FROM past_employees")->fetchColumn();
        $regNo = max($maxA, $maxP) + 1;
        $conn->prepare(
            "INSERT INTO employees (reg_no,type_no,name,cnic,phone,address,qualification,gender,emp_type,pay,joining_date,status)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,'active')"
        )->execute([$regNo,$regNo,$name,$cnic,$phone,$addr,$qual,$gender,$type,$pay,$join]);
        $_SESSION['flash'] = ['msg' => "Employee \"{$name}\" added. Employee #{$regNo}.", 'err' => false];
        header("Location: $backUrl"); exit;
    }

    if ($action === 'edit_employee') {
        $id     = (int)($_POST['id'] ?? 0);
        $name   = trim($_POST['name'] ?? '');
        $phone  = trim($_POST['phone'] ?? '');
        $cnic   = trim($_POST['cnic'] ?? '');
        $addr   = trim($_POST['address'] ?? '');
        $qual   = trim($_POST['qualification'] ?? '');
        $gender = trim($_POST['gender'] ?? 'Male');
        $type   = trim($_POST['emp_type'] ?? 'Teacher');
        $join   = trim($_POST['joining_date'] ?? date('Y-m-d'));
        $pay    = (float)str_replace(',', '', $_POST['pay'] ?? '0');

        if ($id <= 0 || !$name) {
            $_SESSION['flash'] = ['msg' => 'Valid employee data required.', 'err' => true];
            header("Location: $backUrl"); exit;
        }
        $conn->prepare(
            "UPDATE employees SET name=?,cnic=?,phone=?,address=?,qualification=?,gender=?,emp_type=?,pay=?,joining_date=? WHERE id=?"
        )->execute([$name,$cnic,$phone,$addr,$qual,$gender,$type,$pay,$join,$id]);
        $_SESSION['flash'] = ['msg' => "Employee \"{$name}\" updated.", 'err' => false];
        header("Location: $backUrl"); exit;
    }

    if ($action === 'strike_off') {
        $id = (int)($_POST['id'] ?? 0);
        $st = $conn->prepare("SELECT * FROM employees WHERE id=?");
        $st->execute([$id]);
        $e = $st->fetch(PDO::FETCH_ASSOC);
        if ($e) {
            $conn->prepare(
                "INSERT INTO past_employees (reg_no,type_no,name,cnic,phone,address,qualification,gender,emp_type,pay,joining_date,left_date)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,date('now'))"
            )->execute([
                $e['reg_no'],$e['type_no'],$e['name'],$e['cnic'],$e['phone'],$e['address'],
                $e['qualification'],$e['gender'] ?? 'Male',$e['emp_type'],$e['pay'],$e['joining_date']
            ]);
            $conn->prepare("DELETE FROM employees WHERE id=?")->execute([$id]);
            $_SESSION['flash'] = ['msg' => 'Employee moved to Past Employees.', 'err' => false];
        } else {
            $_SESSION['flash'] = ['msg' => 'Employee not found.', 'err' => true];
        }
        header("Location: $backUrl"); exit;
    }
}

// ── Filters ───────────────────────────────────────────────────────────────
$typeFilter = trim($_GET['type'] ?? '');
$q          = trim($_GET['q'] ?? '');
$nameSearch = trim($_GET['name'] ?? '');

$types = $conn->query("SELECT DISTINCT emp_type FROM employees WHERE status='active' ORDER BY emp_type")->fetchAll(PDO::FETCH_COLUMN);

$sql = "SELECT * FROM employees WHERE status='active'";
$params = [];
if ($typeFilter !== '') {
    $sql .= " AND emp_type=?";
    $params[] = $typeFilter;
    if ($nameSearch !== '') { $sql .= " AND name LIKE ?"; $params[] = "%$nameSearch%"; }
    $sql .= " ORDER BY CAST(reg_no AS INTEGER) DESC";
} else {
    if ($q !== '') { $sql .= " AND (name LIKE ? OR CAST(reg_no AS TEXT)=?)"; $params[] = "%$q%"; $params[] = $q; }
    $sql .= " ORDER BY CAST(reg_no AS INTEGER) DESC";
}
$stmt = $conn->prepare($sql);
$stmt->execute($params);
$employees = $stmt->fetchAll(PDO::FETCH_ASSOC);

$flashMsg = $_SESSION['flash']['msg'] ?? '';
$flashErr = (bool)($_SESSION['flash']['err'] ?? false);
unset($_SESSION['flash']);
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Employee Base — Your School Name</title>
<style>
:root {
  --font-ui:'Segoe UI',system-ui,-apple-system,sans-serif;
  --font-mono:'Consolas','SF Mono',monospace;
  --blue:#1d6ef5;--blue-dim:#e8f0fe;
  --green:#15803d;--green-dim:#dcfce7;
  --amber:#b45309;--amber-dim:#fef3c7;
  --red:#b91c1c;--red-dim:#fee2e2;
  --purple:#7c3aed;--purple-dim:#ede9fe;
  --teal:#0d9488;--teal-dim:#ccfbf1;
  --radius-sm:5px;--radius:8px;
  --sidebar-w:220px;--topbar-h:52px;
}
[data-theme="light"]{
  --bg:#f1f5f9;--surface:#fff;--surface-alt:#f8fafc;
  --border:#e2e8f0;--border-dim:#f1f5f9;
  --text:#0f172a;--text-2:#475569;--text-3:#94a3b8;
  --shadow:0 1px 2px rgba(15,23,42,.06),0 3px 10px rgba(15,23,42,.06);
  --shadow-sm:0 1px 2px rgba(15,23,42,.05);
  --sb-bg:#0f172a;--sb-text:#64748b;--sb-hover:rgba(255,255,255,.06);
  --sb-active:rgba(29,110,245,.14);--sb-active-t:#93c5fd;
  --sb-divider:rgba(255,255,255,.05);--sb-user-bg:rgba(255,255,255,.04);
}
[data-theme="dark"]{
  --bg:#0c111b;--surface:#141c2b;--surface-alt:#111827;
  --border:#1e293b;--border-dim:#0f172a;
  --text:#e2e8f0;--text-2:#94a3b8;--text-3:#475569;
  --shadow:0 1px 3px rgba(0,0,0,.4),0 4px 12px rgba(0,0,0,.3);
  --shadow-sm:0 1px 2px rgba(0,0,0,.3);
  --sb-bg:#080d17;--sb-text:#475569;--sb-hover:rgba(255,255,255,.04);
  --sb-active:rgba(29,110,245,.18);--sb-active-t:#60a5fa;
  --sb-divider:rgba(255,255,255,.04);--sb-user-bg:rgba(255,255,255,.03);
  --blue-dim:rgba(29,110,245,.12);--green-dim:rgba(21,128,61,.12);
  --amber-dim:rgba(180,83,9,.12);--red-dim:rgba(185,28,28,.12);
  --purple-dim:rgba(124,58,237,.15);--teal-dim:rgba(13,148,136,.15);
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
html,body{height:100%;overflow:hidden;}
body{font-family:var(--font-ui);font-size:13px;line-height:1.5;background:var(--bg);color:var(--text);display:flex;-webkit-font-smoothing:antialiased;}

/* ── SIDEBAR (exact match dashboard.php) ── */
.sidebar{width:var(--sidebar-w);background:var(--sb-bg);display:flex;flex-direction:column;overflow:hidden;flex-shrink:0;z-index:300;}
.sb-brand{padding:16px 16px 14px;border-bottom:1px solid var(--sb-divider);flex-shrink:0;}
.sb-brand-row{display:flex;align-items:center;gap:10px;}
.sb-brand-mark{width:30px;height:30px;background:var(--blue);border-radius:7px;display:flex;align-items:center;justify-content:center;flex-shrink:0;}
.sb-brand-mark svg{width:16px;height:16px;fill:#fff;}
.sb-brand-name{font-size:12.5px;font-weight:700;color:#e2e8f0;line-height:1.25;}
.sb-brand-sub{font-size:10px;color:#334155;margin-top:1px;text-transform:uppercase;letter-spacing:1px;}
.sb-nav{flex:1;padding:10px 8px;display:flex;flex-direction:column;gap:1px;overflow:hidden;}
.sb-group-label{font-size:9.5px;font-weight:700;letter-spacing:1px;text-transform:uppercase;color:#1e3a5f;padding:8px 8px 4px;}
.sb-link{display:flex;align-items:center;justify-content:space-between;padding:7px 9px;border-radius:var(--radius-sm);color:var(--sb-text);text-decoration:none;font-size:12.5px;font-weight:600;transition:background .12s,color .12s;gap:8px;}
.sb-link:hover{background:var(--sb-hover);color:#94a3b8;}
.sb-link.active{background:var(--sb-active);color:var(--sb-active-t);}
.sb-link-left{display:flex;align-items:center;gap:8px;min-width:0;}
.sb-link-icon{width:18px;height:18px;flex-shrink:0;opacity:.55;}
.sb-link.active .sb-link-icon,.sb-link:hover .sb-link-icon{opacity:1;}
.kbd{font-family:var(--font-mono);font-size:9px;font-weight:700;color:#334155;background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.07);border-radius:3px;padding:1px 5px;flex-shrink:0;}
.sb-link.active .kbd{color:rgba(147,197,253,.5);}
.sb-footer{padding:8px 8px 10px;border-top:1px solid var(--sb-divider);flex-shrink:0;display:flex;flex-direction:column;gap:1px;}
.sb-user{display:flex;align-items:center;gap:9px;padding:8px 9px;border-radius:var(--radius-sm);background:var(--sb-user-bg);margin-bottom:4px;}
.sb-avatar{width:28px;height:28px;background:var(--blue);border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:800;color:#fff;flex-shrink:0;}
.sb-user-name{font-size:12px;font-weight:700;color:#cbd5e1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.sb-user-role{font-size:10px;color:#334155;}
.sb-action{display:flex;align-items:center;justify-content:space-between;padding:7px 9px;border-radius:var(--radius-sm);color:#475569;text-decoration:none;font-size:12px;font-weight:600;transition:background .12s,color .12s;gap:8px;}
.sb-action-left{display:flex;align-items:center;gap:8px;}
.sb-action:hover{background:var(--sb-hover);color:#64748b;}
.sb-action.logout:hover{background:rgba(185,28,28,.12);color:#f87171;}
.sb-action-icon{width:16px;height:16px;opacity:.5;flex-shrink:0;}

/* ── MAIN ── */
.main{flex:1;display:flex;flex-direction:column;height:100vh;overflow:hidden;min-width:0;}
.topbar{height:var(--topbar-h);background:var(--surface);border-bottom:1px solid var(--border);padding:0 24px;display:flex;align-items:center;justify-content:space-between;flex-shrink:0;box-shadow:var(--shadow-sm);z-index:100;}
.topbar-title{font-size:14px;font-weight:700;color:var(--text);}
.topbar-sub{font-size:11px;color:var(--text-3);margin-top:1px;}
.topbar-right{display:flex;align-items:center;gap:12px;}
.theme-pill{display:flex;align-items:center;gap:6px;background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius-sm);padding:5px 10px;cursor:pointer;font-size:11px;font-weight:700;color:var(--text-2);user-select:none;transition:border-color .15s;}
.theme-pill:hover{border-color:var(--blue);color:var(--blue);}
.theme-pill-track{width:28px;height:15px;background:var(--border);border-radius:8px;position:relative;transition:background .2s;flex-shrink:0;}
[data-theme="dark"] .theme-pill-track{background:var(--blue);}
.theme-pill-thumb{width:11px;height:11px;background:#fff;border-radius:50%;position:absolute;top:2px;left:2px;transition:transform .2s;box-shadow:0 1px 2px rgba(0,0,0,.2);}
[data-theme="dark"] .theme-pill-thumb{transform:translateX(13px);}

/* ── UPPER PANEL (like student.php) ── */
.upper-panel{flex-shrink:0;padding:14px 24px 10px;background:var(--bg);border-bottom:1px solid var(--border);}
.flash{padding:9px 14px;border-radius:var(--radius-sm);font-size:12.5px;font-weight:600;margin-bottom:12px;border:1px solid transparent;}
.flash.ok{background:var(--green-dim);color:var(--green);border-color:#bbf7d0;}
.flash.er{background:var(--red-dim);color:var(--red);border-color:#fecaca;}

.page-row{display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;flex-wrap:wrap;gap:8px;}
.page-title{font-size:14px;font-weight:800;color:var(--text);}
.page-sub{font-size:11px;color:var(--text-3);margin-top:1px;}
.action-btns{display:flex;gap:8px;flex-wrap:wrap;}
.btn{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:var(--radius-sm);font-size:12.5px;font-weight:700;cursor:pointer;border:none;background:transparent;text-decoration:none;white-space:nowrap;transition:all .15s;font-family:var(--font-ui);}
.btn-primary{background:var(--blue);color:#fff;}
.btn-primary:hover{background:#1558d0;}
.btn-outline{background:var(--surface);color:var(--text-2);border:1px solid var(--border);}
.btn-outline:hover{border-color:var(--blue);color:var(--blue);}
.btn svg{width:14px;height:14px;fill:currentColor;flex-shrink:0;}

/* Type pills */
.type-pills-row{display:flex;align-items:center;gap:8px;margin-bottom:8px;flex-wrap:wrap;}
.type-pills{display:flex;flex-wrap:wrap;gap:5px;flex:1;}
.cpill{padding:5px 12px;border-radius:20px;font-size:12px;font-weight:700;text-decoration:none;border:1.5px solid var(--border);color:var(--text-2);background:var(--surface);transition:all .12s;white-space:nowrap;}
.cpill:hover{border-color:var(--blue);color:var(--blue);}
.cpill.active{background:var(--blue);border-color:var(--blue);color:#fff;}
.cpill-clear{border-color:rgba(185,28,28,.3) !important;color:var(--red) !important;}
.cpill-clear:hover{background:var(--red-dim) !important;}

/* Search */
.search-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:12px 16px;box-shadow:var(--shadow-sm);}
.search-row{display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;}
.sf{display:flex;flex-direction:column;gap:4px;}
.sf label{font-size:11px;font-weight:700;color:var(--text-2);}
.sf input,.sf select{height:32px;padding:0 10px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:12.5px;background:var(--surface-alt);color:var(--text);font-family:var(--font-ui);outline:none;transition:border-color .15s;}
.sf input{width:200px;}
.sf input:focus,.sf select:focus{border-color:var(--blue);}

/* Count bar */
.count-bar{flex-shrink:0;display:flex;align-items:center;justify-content:space-between;padding:8px 16px;background:var(--surface);border:1px solid var(--border);border-bottom:none;border-radius:var(--radius) var(--radius) 0 0;flex-wrap:wrap;gap:8px;}
.count-left{font-size:12.5px;font-weight:700;color:var(--text);}
.count-left b{color:var(--blue);}

/* Scroll + Table */
.scroll-zone{flex:1;min-height:0;overflow:hidden;display:flex;flex-direction:column;padding:0 24px 20px;}
.table-wrap{flex:1;min-height:0;overflow:auto;background:var(--surface);border:1px solid var(--border);border-radius:0 0 var(--radius) var(--radius);box-shadow:var(--shadow);}
.table-wrap::-webkit-scrollbar{width:5px;height:5px;}
.table-wrap::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}
table{width:100%;border-collapse:collapse;min-width:1000px;}
thead{position:sticky;top:0;z-index:20;}
thead tr{background:var(--surface-alt);}
th{padding:9px 12px;font-size:10.5px;font-weight:800;text-transform:uppercase;letter-spacing:.8px;color:var(--text-3);text-align:left;white-space:nowrap;background:var(--surface-alt);box-shadow:0 1px 0 var(--border);}
td{padding:9px 12px;font-size:12.5px;color:var(--text-2);border-bottom:1px solid var(--border-dim);white-space:nowrap;vertical-align:middle;}
tbody tr:hover{background:var(--surface-alt);}
.td-name{font-weight:700;color:var(--text);}
.reg-b{font-family:var(--font-mono);font-size:11px;background:var(--blue-dim);color:var(--blue);padding:2px 7px;border-radius:4px;font-weight:700;}
.sub-txt{font-size:10.5px;color:var(--text-3);margin-top:2px;}
.type-badge{display:inline-flex;align-items:center;padding:2px 8px;border-radius:4px;font-size:10.5px;font-weight:700;}
.tb-teach{background:var(--blue-dim);color:var(--blue);}
.tb-staff{background:var(--green-dim);color:var(--green);}
.tb-other{background:var(--amber-dim);color:var(--amber);}

/* ── ACTION BUTTONS — exact same style as student.php ── */
.act-btns{display:flex;gap:4px;flex-wrap:nowrap;}
.abt{display:inline-flex;align-items:center;gap:3px;padding:4px 8px;border-radius:4px;font-size:10.5px;font-weight:700;cursor:pointer;border:none;font-family:var(--font-ui);transition:all .12s;white-space:nowrap;text-decoration:none;}
.abt svg{width:11px;height:11px;fill:currentColor;}
.abt-wa{background:var(--green-dim);color:var(--green);}
.abt-wa:hover{background:var(--green);color:#fff;}
.abt-wa-off{background:var(--surface-alt);color:var(--text-3);opacity:.4;cursor:default;}
.abt-edit{background:var(--blue-dim);color:var(--blue);}
.abt-edit:hover{background:var(--blue);color:#fff;}
.abt-struck{background:var(--red-dim);color:var(--red);}
.abt-struck:hover{background:var(--red);color:#fff;}

.empty{display:flex;flex-direction:column;align-items:center;justify-content:center;padding:60px 20px;gap:8px;color:var(--text-3);}
.empty svg{width:36px;height:36px;fill:var(--border);margin-bottom:6px;}
.empty p{font-size:13px;font-weight:600;}

/* ── MODAL ── */
.modal-overlay{position:fixed;inset:0;background:rgba(10,15,28,.6);z-index:500;display:flex;align-items:center;justify-content:center;opacity:0;pointer-events:none;transition:opacity .18s;}
.modal-overlay.open{opacity:1;pointer-events:all;}
.modal-box{background:var(--surface);border-radius:10px;box-shadow:0 8px 40px rgba(0,0,0,.28);width:540px;max-width:calc(100vw - 24px);max-height:90vh;overflow-y:auto;transform:translateY(14px) scale(.98);transition:transform .18s,opacity .18s;opacity:0;}
.modal-overlay.open .modal-box{transform:none;opacity:1;}
.modal-head{padding:15px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;background:var(--surface);z-index:1;}
.modal-head h3{font-size:14px;font-weight:800;color:var(--text);}
.modal-close{width:28px;height:28px;border-radius:5px;border:none;background:var(--surface-alt);color:var(--text-2);font-size:16px;cursor:pointer;display:flex;align-items:center;justify-content:center;}
.modal-close:hover{background:var(--border);}
.modal-body{padding:18px 20px;}
.modal-foot{padding:12px 20px;border-top:1px solid var(--border);display:flex;justify-content:flex-end;gap:8px;position:sticky;bottom:0;background:var(--surface);}
.mrow{display:grid;grid-template-columns:1fr 1fr;gap:12px;}
.mf{display:flex;flex-direction:column;gap:4px;}
.mf.full{grid-column:1/-1;}
.mf label{font-size:11px;font-weight:700;color:var(--text-2);}
.mf input,.mf select{height:34px;padding:0 10px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:13px;background:var(--surface-alt);color:var(--text);font-family:var(--font-ui);outline:none;transition:border-color .15s;width:100%;}
.mf input:focus,.mf select:focus{border-color:var(--blue);}
.pay-hint{font-size:10px;color:var(--text-3);margin-top:2px;font-weight:600;}

/* Confirm */
.confirm-overlay{position:fixed;inset:0;background:rgba(10,15,28,.6);z-index:600;display:flex;align-items:center;justify-content:center;opacity:0;pointer-events:none;transition:opacity .18s;}
.confirm-overlay.open{opacity:1;pointer-events:all;}
.confirm-box{background:var(--surface);border-radius:10px;padding:28px 24px;width:360px;text-align:center;box-shadow:0 8px 40px rgba(0,0,0,.28);}
.confirm-box h4{font-size:14px;font-weight:800;color:var(--text);margin-bottom:8px;}
.confirm-box p{font-size:12.5px;color:var(--text-2);margin-bottom:20px;line-height:1.6;}
.confirm-cf{display:flex;gap:8px;justify-content:center;}

#toast{position:fixed;bottom:20px;right:20px;padding:8px 14px;border-radius:var(--radius-sm);font-size:11.5px;font-weight:600;opacity:0;pointer-events:none;transition:opacity .2s;z-index:999;box-shadow:0 4px 12px rgba(0,0,0,.2);}
#toast.show{opacity:1;}
#toast.ok{background:#15803d;color:#fff;}
#toast.err{background:#b91c1c;color:#fff;}
#toast.info{background:var(--text);color:var(--surface);}
</style>
</head>
<body>

<!-- ══════════ SIDEBAR (exact dashboard.php) ══════════ -->
<aside class="sidebar">
  <div class="sb-brand">
    <div class="sb-brand-row">
      <div class="sb-brand-mark"><svg viewBox="0 0 24 24"><path d="M12 3L1 9l11 6 9-4.91V17h2V9L12 3zM5 13.18v4L12 21l7-3.82v-4L12 17l-7-3.82z"/></svg></div>
      <div><div class="sb-brand-name">Your School<br>Name</div><div class="sb-brand-sub">EduTrack (VERSION 3.0)</div></div>
    </div>
  </div>
  <nav class="sb-nav">
    <div class="sb-group-label">Navigation</div>
    <a href="dashboard.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M3 13h1v7c0 1.1.9 2 2 2h12a2 2 0 002-2v-7h1a1 1 0 00.71-1.71l-9-9a1 1 0 00-1.41 0l-9 9A1 1 0 003 13z"/></svg><span>Dashboard</span></div><span class="kbd">F1</span></a>
    <a href="student.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg><span>Student Base</span></div><span class="kbd">F2</span></a>
    <a href="employee.php" class="sb-link active"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg><span>Employee Base</span></div><span class="kbd">F3</span></a>
    <a href="fee.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg><span>Fee Collection</span></div><span class="kbd">F4</span></a>
    <a href="polio.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-7 3c1.93 0 3.5 1.57 3.5 3.5S13.93 13 12 13s-3.5-1.57-3.5-3.5S10.07 6 12 6zm7 13H5v-.23c0-.62.28-1.2.76-1.58C7.47 15.82 9.64 15 12 15s4.53.82 6.24 2.19c.48.38.76.97.76 1.58V19z"/></svg><span>Age Filter List</span></div><span class="kbd">F5</span></a>
    <div class="sb-group-label">Management</div>
    <a href="record.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8l-6-6zm4 18H6V4h7v5h5v11z"/></svg><span>Records</span></div><span class="kbd">F6</span></a>
    <a href="attendance.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg><span>Attendance</span></div><span class="kbd">F7</span></a>
    <a href="results.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M19 3H5a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2V5a2 2 0 00-2-2zm-7 14l-5-5 1.41-1.41L12 14.17l7.59-7.59L21 8l-9 9z"/></svg><span>Results</span></div><span class="kbd">F8</span></a>
    <a href="expenses.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M4 6h16v2H4zm2 5h12v2H6zm3 5h6v2H9z"/></svg><span>Expenses</span></div><span class="kbd">F9</span></a>
  </nav>
  <div class="sb-footer">
    <div class="sb-user">
      <div class="sb-avatar"><?= $initials ?></div>
      <div style="min-width:0"><div class="sb-user-name"><?= htmlspecialchars($user) ?></div><div class="sb-user-role">Administrator</div></div>
    </div>
    <a href="change.php" class="sb-action"><div class="sb-action-left"><svg class="sb-action-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M18 8h-1V6A5 5 0 007 6v2H6a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V10a2 2 0 00-2-2zm-6 9a2 2 0 110-4 2 2 0 010 4zm3.1-9H8.9V6a3.1 3.1 0 016.2 0v2z"/></svg>Change Password</div><span class="kbd">F10</span></a>
    <a href="logout.php" class="sb-action logout"><div class="sb-action-left"><svg class="sb-action-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M17 8l-1.41 1.41L17.17 11H9v2h8.17l-1.58 1.58L17 16l4-4-4-4zM5 5h7V3H5a2 2 0 00-2 2v14a2 2 0 002 2h7v-2H5V5z"/></svg>Logout</div><span class="kbd">F11</span></a>
  </div>
</aside>

<!-- ══════════ MAIN ══════════ -->
<div class="main">
  <header class="topbar">
    <div><div class="topbar-title">Employee Base</div><div class="topbar-sub">Staff Inventory &amp; Management</div></div>
    <div class="topbar-right">
      <div class="theme-pill" id="themePill">
        <div class="theme-pill-track"><div class="theme-pill-thumb"></div></div>
        <span id="themeLabel">Light</span>
      </div>
    </div>
  </header>

  <div class="upper-panel">

    <?php if ($flashMsg): ?>
      <div class="flash <?= $flashErr ? 'er' : 'ok' ?>"><?= htmlspecialchars($flashMsg) ?></div>
    <?php endif; ?>

    <div class="page-row">
      <div><div class="page-title">Employees Inventory</div><div class="page-sub">Manage active staff members</div></div>
      <div class="action-btns">
        <a href="past_employee.php" class="btn btn-outline">
          <svg viewBox="0 0 24 24"><path d="M13 3a9 9 0 00-9 9H1l3.89 3.89.07.14L9 12H6a7 7 0 107-7c-1.93 0-3.68.79-4.95 2.05L6.5 9.5A5 5 0 0113 5v5h-1.5l2 2 2-2H14V3h-1z"/></svg>
          Past Employees
        </a>
        <button class="btn btn-primary" onclick="openModal('addEmpModal')">
          <svg viewBox="0 0 24 24"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg>
          Add Employee
        </button>
      </div>
    </div>

    <!-- Type filter pills -->
    <div class="type-pills-row">
      <div class="type-pills">
        <a class="cpill <?= $typeFilter===''?'active':'' ?>" href="employee.php">All</a>
        <?php foreach ($types as $t): ?>
          <a class="cpill <?= $typeFilter===$t?'active':'' ?>" href="employee.php?type=<?= urlencode($t) ?>"><?= htmlspecialchars($t) ?></a>
        <?php endforeach; ?>
        <?php if ($typeFilter !== '' || $q !== '' || $nameSearch !== ''): ?>
          <a class="cpill cpill-clear" href="employee.php">&times; Clear</a>
        <?php endif; ?>
      </div>
    </div>

    <!-- Search -->
    <div class="search-card">
      <?php if ($typeFilter === ''): ?>
        <form method="GET" action="employee.php" class="search-row">
          <div class="sf"><label>Quick Search</label>
            <input type="text" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Employee name ya Employee #">
          </div>
          <div class="sf" style="justify-content:flex-end">
            <button type="submit" class="btn btn-primary" style="height:32px;margin-top:auto">
              <svg viewBox="0 0 24 24" style="fill:#fff;width:13px;height:13px"><path d="M15.5 14h-.79l-.28-.27A6.471 6.471 0 0016 9.5 6.5 6.5 0 109.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg>
              Search
            </button>
          </div>
          <?php if ($q !== ''): ?>
          <div class="sf" style="justify-content:flex-end">
            <a href="employee.php" class="btn btn-outline" style="height:32px;margin-top:auto">Clear</a>
          </div>
          <?php endif; ?>
        </form>
      <?php else: ?>
        <form method="GET" action="employee.php" class="search-row">
          <input type="hidden" name="type" value="<?= htmlspecialchars($typeFilter) ?>">
          <div class="sf"><label>Search in <?= htmlspecialchars($typeFilter) ?></label>
            <input type="text" name="name" value="<?= htmlspecialchars($nameSearch) ?>" placeholder="Employee name">
          </div>
          <div class="sf" style="justify-content:flex-end">
            <button type="submit" class="btn btn-primary" style="height:32px;margin-top:auto">
              <svg viewBox="0 0 24 24" style="fill:#fff;width:13px;height:13px"><path d="M15.5 14h-.79l-.28-.27A6.471 6.471 0 0016 9.5 6.5 6.5 0 109.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg>
              Search
            </button>
          </div>
          <?php if ($nameSearch !== ''): ?>
          <div class="sf" style="justify-content:flex-end">
            <a href="employee.php?type=<?= urlencode($typeFilter) ?>" class="btn btn-outline" style="height:32px;margin-top:auto">Clear</a>
          </div>
          <?php endif; ?>
        </form>
      <?php endif; ?>
    </div>

  </div><!-- /upper-panel -->

  <!-- ── SCROLL ZONE + TABLE ── -->
  <div class="scroll-zone">
    <div class="count-bar">
      <div class="count-left">
        <?php if ($typeFilter): ?><b><?= htmlspecialchars($typeFilter) ?></b><?php else: ?>All Employees<?php endif; ?>
        &nbsp;&mdash;&nbsp;<b><?= count($employees) ?></b> employee<?= count($employees) !== 1 ? 's' : '' ?>
      </div>
      <span style="font-size:11px;color:var(--text-3);">Active only</span>
    </div>

    <div class="table-wrap">
      <?php if (empty($employees)): ?>
        <div class="empty">
          <svg viewBox="0 0 24 24"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg>
          <p>No employees found</p>
        </div>
      <?php else: ?>
        <table>
          <thead>
            <tr>
              <th>Emp #</th>
              <th>Name</th>
              <th>Type</th>
              <th>Gender</th>
              <th>Contact</th>
              <th>CNIC</th>
              <th>Qualification</th>
              <th>Joining</th>
              <th>Pay</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($employees as $e):
              $t = strtolower($e['emp_type'] ?? '');
              $typeClass = 'tb-other';
              if (str_contains($t, 'teach')) $typeClass = 'tb-teach';
              elseif (str_contains($t, 'guard') || str_contains($t, 'peon') || str_contains($t, 'caretaker') || str_contains($t, 'cook') || str_contains($t, 'staff')) $typeClass = 'tb-staff';

              $rawPhone = preg_replace('/[^0-9]/', '', $e['phone'] ?? '');
              if (strlen($rawPhone) === 11 && $rawPhone[0] === '0') $rawPhone = '92' . substr($rawPhone, 1);
              $waMsg  = urlencode("Assalam o Alaikum " . ($e['name'] ?? '') . " Sahib,\n\n(Your School Name)");
              $waLink = $rawPhone ? "https://wa.me/{$rawPhone}?text={$waMsg}" : '';
              $dur = vss_duration_text($e['joining_date'] ?? '', date('Y-m-d'));
            ?>
            <tr>
              <td><span class="reg-b"><?= (int)($e['reg_no'] ?? 0) ?></span></td>
              <td>
                <div class="td-name"><?= htmlspecialchars($e['name'] ?? '') ?></div>
                <?php if ($e['address'] ?? ''): ?><div class="sub-txt"><?= htmlspecialchars($e['address']) ?></div><?php endif; ?>
              </td>
              <td><span class="type-badge <?= $typeClass ?>"><?= htmlspecialchars($e['emp_type'] ?? '') ?></span></td>
              <td><?= htmlspecialchars($e['gender'] ?? '—') ?></td>
              <td><?= htmlspecialchars($e['phone'] ?? '—') ?></td>
              <td style="font-family:var(--font-mono);font-size:11.5px;"><?= htmlspecialchars($e['cnic'] ?? '—') ?></td>
              <td><?= htmlspecialchars($e['qualification'] ?? '—') ?></td>
              <td>
                <div style="font-family:var(--font-mono);font-size:11.5px;"><?= htmlspecialchars($e['joining_date'] ?? '—') ?></div>
                <?php if ($dur): ?><div class="sub-txt"><?= htmlspecialchars($dur) ?></div><?php endif; ?>
              </td>
              <td style="font-weight:700;color:var(--green);">Rs <?= number_format((float)($e['pay'] ?? 0), 0) ?></td>
              <td>
                <div class="act-btns">
                  <!-- WhatsApp -->
                  <?php if ($waLink): ?>
                    <a href="<?= $waLink ?>" target="_blank" class="abt abt-wa" title="WhatsApp">
                      <svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg>
                      WhatsApp
                    </a>
                  <?php else: ?>
                    <span class="abt abt-wa-off" title="Phone nahi hai">
                      <svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg>
                      WhatsApp
                    </span>
                  <?php endif; ?>

                  <!-- Edit -->
                  <button type="button" class="abt abt-edit"
                    onclick='openEditModal(<?= json_encode([
                      "id"           => (int)($e["id"] ?? 0),
                      "name"         => $e["name"] ?? "",
                      "phone"        => $e["phone"] ?? "",
                      "cnic"         => $e["cnic"] ?? "",
                      "address"      => $e["address"] ?? "",
                      "qualification"=> $e["qualification"] ?? "",
                      "gender"       => $e["gender"] ?? "Male",
                      "emp_type"     => $e["emp_type"] ?? "Teacher",
                      "pay"          => (float)($e["pay"] ?? 0),
                      "joining_date" => $e["joining_date"] ?? ""
                    ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                    <svg viewBox="0 0 24 24"><path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04a1 1 0 000-1.41l-2.34-2.34a1 1 0 00-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"/></svg>
                    Edit
                  </button>

                  <!-- Strike Off -->
                  <button type="button" class="abt abt-struck"
                    onclick="openConfirm('Strike Off','&quot;<?= htmlspecialchars(addslashes($e['name'] ?? '')) ?>&quot; ko Past Employees mein move karein?','soForm<?= $e['id'] ?>','Strike Off','var(--red)')">
                    <svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm5 11H7v-2h10v2z"/></svg>
                    Strike Off
                  </button>
                  <form id="soForm<?= $e['id'] ?>" method="POST" action="employee.php" style="display:none">
                    <input type="hidden" name="action"   value="strike_off">
                    <input type="hidden" name="id"       value="<?= (int)$e['id'] ?>">
                    <input type="hidden" name="back_url" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? 'employee.php') ?>">
                  </form>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- ══════════ ADD EMPLOYEE MODAL ══════════ -->
<div class="modal-overlay" id="addEmpModal">
  <div class="modal-box">
    <div class="modal-head"><h3>Add New Employee</h3><button class="modal-close" onclick="closeModal('addEmpModal')">&#10005;</button></div>
    <form method="POST" action="employee.php">
      <input type="hidden" name="action"   value="add_employee">
      <input type="hidden" name="back_url" value="employee.php">
      <div class="modal-body">
        <div class="mrow">
          <div class="mf full"><label>Name *</label><input type="text" name="name" required placeholder="Muhammad Ali"></div>
          <div class="mf"><label>Contact (WhatsApp)</label><input type="text" name="phone" placeholder="03xx-xxxxxxx"></div>
          <div class="mf"><label>CNIC</label><input type="text" name="cnic" placeholder="xxxxx-xxxxxxx-x"></div>
          <div class="mf"><label>Gender</label>
            <select name="gender"><option value="Male">Male</option><option value="Female">Female</option><option value="Other">Other</option></select>
          </div>
          <div class="mf"><label>Employee Type</label>
            <select name="emp_type">
              <option value="Teacher">Teacher</option><option value="Admin">Admin</option>
              <option value="Accountant">Accountant</option><option value="Guard">Guard</option>
              <option value="Peon">Peon</option><option value="Caretaker">Caretaker</option>
              <option value="Cook">Cook</option><option value="Other">Other</option>
            </select>
          </div>
          <div class="mf"><label>Joining Date</label><input type="date" name="joining_date" value="<?= date('Y-m-d') ?>"></div>
          <div class="mf"><label>Qualification</label><input type="text" name="qualification" placeholder="BA, Matric, etc."></div>
          <div class="mf"><label>Pay (Rs)</label>
            <input type="number" name="pay" min="0" step="1" placeholder="0">
            <div class="pay-hint">Koi bhi amount: 10100, 12750, 15000</div>
          </div>
          <div class="mf full"><label>Address</label><input type="text" name="address" placeholder="City / Village / Street"></div>
        </div>
      </div>
      <div class="modal-foot">
        <button type="button" class="btn btn-outline" onclick="closeModal('addEmpModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Employee</button>
      </div>
    </form>
  </div>
</div>

<!-- ══════════ EDIT EMPLOYEE MODAL ══════════ -->
<div class="modal-overlay" id="editEmpModal">
  <div class="modal-box">
    <div class="modal-head"><h3>Edit Employee</h3><button class="modal-close" onclick="closeModal('editEmpModal')">&#10005;</button></div>
    <form method="POST" action="employee.php">
      <input type="hidden" name="action"   value="edit_employee">
      <input type="hidden" name="id"       id="edit_id">
      <input type="hidden" name="back_url" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? 'employee.php') ?>">
      <div class="modal-body">
        <div class="mrow">
          <div class="mf full"><label>Name *</label><input type="text" id="edit_name" name="name" required></div>
          <div class="mf"><label>Contact (WhatsApp)</label><input type="text" id="edit_phone" name="phone"></div>
          <div class="mf"><label>CNIC</label><input type="text" id="edit_cnic" name="cnic"></div>
          <div class="mf"><label>Gender</label>
            <select id="edit_gender" name="gender"><option value="Male">Male</option><option value="Female">Female</option><option value="Other">Other</option></select>
          </div>
          <div class="mf"><label>Employee Type</label>
            <select id="edit_emp_type" name="emp_type">
              <option value="Teacher">Teacher</option><option value="Admin">Admin</option>
              <option value="Accountant">Accountant</option><option value="Guard">Guard</option>
              <option value="Peon">Peon</option><option value="Caretaker">Caretaker</option>
              <option value="Cook">Cook</option><option value="Other">Other</option>
            </select>
          </div>
          <div class="mf"><label>Joining Date</label><input type="date" id="edit_joining_date" name="joining_date"></div>
          <div class="mf"><label>Qualification</label><input type="text" id="edit_qualification" name="qualification"></div>
          <div class="mf"><label>Pay (Rs)</label>
            <input type="number" id="edit_pay" name="pay" min="0" step="1">
            <div class="pay-hint">✓ 10100, 12750, 15000 — sab chalega</div>
          </div>
          <div class="mf full"><label>Address</label><input type="text" id="edit_address" name="address"></div>
        </div>
      </div>
      <div class="modal-foot">
        <button type="button" class="btn btn-outline" onclick="closeModal('editEmpModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Update Employee</button>
      </div>
    </form>
  </div>
</div>

<!-- CONFIRM -->
<div class="confirm-overlay" id="confirmOverlay">
  <div class="confirm-box">
    <h4 id="conf_title">Confirm</h4>
    <p id="conf_msg"></p>
    <div class="confirm-cf">
      <button class="btn btn-outline" onclick="closeConfirm()">Cancel</button>
      <button class="btn" id="conf_ok" style="color:#fff">Confirm</button>
    </div>
  </div>
</div>

<div id="toast"></div>

<script>
/* Theme */
const html=document.documentElement,pill=document.getElementById('themePill'),lbl=document.getElementById('themeLabel');
try{setTheme(localStorage.getItem('vss-theme')||'light');}catch(e){setTheme('light');}
pill.addEventListener('click',()=>setTheme(html.dataset.theme==='light'?'dark':'light'));
function setTheme(t){html.dataset.theme=t;lbl.textContent=t==='dark'?'Dark':'Light';try{localStorage.setItem('vss-theme',t);}catch(e){}}

/* Toast */
let _tt;
function toast(msg,type='info'){const el=document.getElementById('toast');el.textContent=msg;el.className='show '+type;clearTimeout(_tt);_tt=setTimeout(()=>el.className='',2800);}

/* Flash auto-dismiss */
const flashEl=document.querySelector('.flash');
if(flashEl)setTimeout(()=>{flashEl.style.transition='opacity .5s';flashEl.style.opacity='0';setTimeout(()=>flashEl.remove(),500);},4000);

/* Modals */
function openModal(id){document.getElementById(id).classList.add('open');}
function closeModal(id){document.getElementById(id).classList.remove('open');}
document.querySelectorAll('.modal-overlay').forEach(el=>{
  el.addEventListener('click',e=>{if(e.target===el)el.classList.remove('open');});
});

/* Confirm */
let _cfFormId=null;
function openConfirm(title,msg,formId,okLabel,okColor){
  document.getElementById('conf_title').textContent=title;
  document.getElementById('conf_msg').innerHTML=msg;
  const ok=document.getElementById('conf_ok');
  ok.textContent=okLabel;ok.style.background=okColor;
  _cfFormId=formId;document.getElementById('confirmOverlay').classList.add('open');
}
function closeConfirm(){document.getElementById('confirmOverlay').classList.remove('open');_cfFormId=null;}
document.getElementById('conf_ok').addEventListener('click',()=>{if(_cfFormId)document.getElementById(_cfFormId).submit();closeConfirm();});
document.getElementById('confirmOverlay').addEventListener('click',e=>{if(e.target===document.getElementById('confirmOverlay'))closeConfirm();});

/* Edit modal populate */
function openEditModal(e){
  document.getElementById('edit_id').value             = e.id            || '';
  document.getElementById('edit_name').value           = e.name          || '';
  document.getElementById('edit_phone').value          = e.phone         || '';
  document.getElementById('edit_cnic').value           = e.cnic          || '';
  document.getElementById('edit_address').value        = e.address       || '';
  document.getElementById('edit_qualification').value  = e.qualification || '';
  document.getElementById('edit_gender').value         = e.gender        || 'Male';
  document.getElementById('edit_emp_type').value       = e.emp_type      || 'Teacher';
  document.getElementById('edit_pay').value            = e.pay           || 0;
  document.getElementById('edit_joining_date').value   = e.joining_date  || '';
  openModal('editEmpModal');
}

/* Keyboard shortcuts — exact same as dashboard.php */
const SC={F1:'dashboard.php',F2:'student.php',F3:'employee.php',F4:'fee.php',F5:'polio.php',F6:'record.php',F7:'attendance.php',F8:'results.php',F9:'expenses.php',F10:'change.php',F11:'logout.php'};
document.addEventListener('keydown',e=>{
  if(['INPUT','TEXTAREA','SELECT'].includes(document.activeElement.tagName))return;
  if(e.key==='Escape'){document.querySelectorAll('.modal-overlay.open').forEach(m=>m.classList.remove('open'));closeConfirm();return;}
  if(e.key==='n'||e.key==='N'){openModal('addEmpModal');return;}
  if(SC[e.key]){e.preventDefault();location.href=SC[e.key];}
});

<?php if (isset($_GET['add'])): ?>openModal('addEmpModal');<?php endif; ?>
</script>
</body>
</html>




