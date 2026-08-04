<?php
// past_employee.php — Past Employees (theme matched)
require_once __DIR__ . '/logic/license.php';
lic_gate();
require_once(__DIR__ . '/logic/connection.php');
session_start();
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$user     = $_SESSION['fullname'] ?? 'Admin';
$initials = strtoupper(mb_substr(trim($user), 0, 2));

// ── Minimal runtime migrations (in case setup.php wasn't re-run) ───────────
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
    return "{$d->y} year {$d->m} months {$d->d} days";
}

// ── POST: Restore employee to active list ──────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action  = $_POST['action'] ?? '';
    $backUrl = $_POST['back_url'] ?? 'past_employee.php';

    if ($action === 'restore') {
        $id = (int)($_POST['id'] ?? 0);
        $st = $conn->prepare("SELECT * FROM past_employees WHERE id=?");
        $st->execute([$id]);
        $e = $st->fetch(PDO::FETCH_ASSOC);

        if (!$e) {
            $_SESSION['flash'] = ['msg' => 'Record not found.', 'err' => true];
            header("Location: $backUrl"); exit;
        }

        // Prevent duplicate reg_no in active list
        $chk = $conn->prepare("SELECT COUNT(*) FROM employees WHERE reg_no=?");
        $chk->execute([(int)($e['reg_no'] ?? 0)]);
        if ((int)$chk->fetchColumn() > 0) {
            $_SESSION['flash'] = ['msg' => 'Employee already exists in active list (same Employee #).', 'err' => true];
            header("Location: $backUrl"); exit;
        }

        $regNo = (int)($e['reg_no'] ?? 0);
        if ($regNo <= 0) {
            $maxA = (int)$conn->query("SELECT COALESCE(MAX(reg_no),0) FROM employees")->fetchColumn();
            $maxP = (int)$conn->query("SELECT COALESCE(MAX(reg_no),0) FROM past_employees WHERE id!=".(int)$id)->fetchColumn();
            $regNo = max($maxA, $maxP) + 1;
        }

        $conn->prepare(
            "INSERT INTO employees (reg_no,type_no,name,cnic,phone,address,qualification,gender,emp_type,pay,joining_date,status)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,'active')"
        )->execute([
            $regNo,
            (int)($e['type_no'] ?? $regNo),
            $e['name'] ?? '',
            $e['cnic'] ?? '',
            $e['phone'] ?? '',
            $e['address'] ?? '',
            $e['qualification'] ?? '',
            $e['gender'] ?? 'Male',
            $e['emp_type'] ?? 'Other',
            (float)($e['pay'] ?? 0),
            $e['joining_date'] ?? ''
        ]);

        $conn->prepare("DELETE FROM past_employees WHERE id=?")->execute([$id]);
        $_SESSION['flash'] = ['msg' => "Employee restored to active list. Employee #{$regNo}.", 'err' => false];
        header("Location: $backUrl"); exit;
    }
}

$typeFilter = trim($_GET['type'] ?? '');
$q          = trim($_GET['q'] ?? ''); // name or employee #

$types = $conn->query("SELECT DISTINCT emp_type FROM past_employees ORDER BY emp_type")->fetchAll(PDO::FETCH_COLUMN);

$sql = "SELECT * FROM past_employees WHERE 1=1";
$params = [];
if ($typeFilter !== '') { $sql .= " AND emp_type=?"; $params[] = $typeFilter; }
if ($q !== '') {
    $sql .= " AND (name LIKE ? OR CAST(reg_no AS TEXT)=?)";
    $params[] = "%$q%";
    $params[] = $q;
}
$sql .= " ORDER BY left_date DESC, id DESC";

$stmt = $conn->prepare($sql);
$stmt->execute($params);
$records = $stmt->fetchAll(PDO::FETCH_ASSOC);
$total = count($records);

$flashMsg = $_SESSION['flash']['msg'] ?? '';
$flashErr = (bool)($_SESSION['flash']['err'] ?? false);
unset($_SESSION['flash']);
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Past Employees — Your School Name</title>
<style>
:root {
  --font-ui:'Segoe UI',system-ui,-apple-system,sans-serif;
  --font-mono:'Consolas','SF Mono',monospace;
  --blue:#1d6ef5;--blue-dim:#e8f0fe;
  --green:#15803d;--green-dim:#dcfce7;
  --amber:#b45309;--amber-dim:#fef3c7;
  --red:#b91c1c;--red-dim:#fee2e2;
  --purple:#7c3aed;--purple-dim:#ede9fe;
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
  --purple-dim:rgba(124,58,237,.15);
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
html,body{height:100%;}
body{font-family:var(--font-ui);font-size:13px;line-height:1.5;background:var(--bg);color:var(--text);display:flex;min-height:100vh;-webkit-font-smoothing:antialiased;}

/* Sidebar (same as other pages, trimmed) */
.sidebar{width:var(--sidebar-w);background:var(--sb-bg);position:fixed;inset:0 auto 0 0;display:flex;flex-direction:column;overflow:hidden;z-index:300;}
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
.kbd{font-family:var(--font-mono);font-size:9px;font-weight:700;color:#334155;background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.07);border-radius:3px;padding:1px 5px;letter-spacing:.2px;flex-shrink:0;}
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

/* Main */
.main{margin-left:var(--sidebar-w);flex:1;display:flex;flex-direction:column;min-height:100vh;min-width:0;}
.topbar{height:var(--topbar-h);background:var(--surface);border-bottom:1px solid var(--border);padding:0 24px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:100;box-shadow:var(--shadow-sm);}
.topbar-title{font-size:14px;font-weight:700;color:var(--text);}
.topbar-sub{font-size:11px;color:var(--text-3);margin-top:1px;}
.topbar-right{display:flex;align-items:center;gap:12px;}
.theme-pill{display:flex;align-items:center;gap:6px;background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius-sm);padding:5px 10px;cursor:pointer;font-size:11px;font-weight:700;color:var(--text-2);user-select:none;transition:border-color .15s,color .15s;}
.theme-pill:hover{border-color:var(--blue);color:var(--blue);}
.theme-pill-track{width:28px;height:15px;background:var(--border);border-radius:8px;position:relative;transition:background .2s;flex-shrink:0;}
[data-theme="dark"] .theme-pill-track{background:var(--blue);}
.theme-pill-thumb{width:11px;height:11px;background:#fff;border-radius:50%;position:absolute;top:2px;left:2px;transition:transform .2s;box-shadow:0 1px 2px rgba(0,0,0,.2);}
[data-theme="dark"] .theme-pill-thumb{transform:translateX(13px);}

.content{padding:16px 24px 28px;flex:1;min-width:0;}
.flash{margin-bottom:12px;padding:10px 12px;border-radius:var(--radius-sm);font-size:12.5px;font-weight:900;border:1px solid var(--border);background:var(--surface);}
.flash.ok{border-color:var(--green);background:var(--green-dim);color:var(--green);}
.flash.er{border-color:var(--red);background:var(--red-dim);color:var(--red);}
.page-row{display:flex;align-items:flex-end;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px;}
.page-title{font-size:16px;font-weight:900;color:var(--text);letter-spacing:-.2px;}
.page-sub{font-size:11px;color:var(--text-3);margin-top:2px;}
.btn{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:var(--radius-sm);font-size:12.5px;font-weight:800;cursor:pointer;border:none;transition:all .15s;text-decoration:none;white-space:nowrap;}
.btn svg{width:14px;height:14px;fill:currentColor;flex-shrink:0;}
.btn-primary{background:var(--blue);color:#fff;}
.btn-primary:hover{background:#1558d0;}
.btn-outline{background:var(--surface);color:var(--text-2);border:1px solid var(--border);}
.btn-outline:hover{border-color:var(--blue);color:var(--blue);}

.type-pills{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;}
.pill{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:999px;border:1px solid var(--border);background:var(--surface);color:var(--text-2);text-decoration:none;font-size:12px;font-weight:800;transition:border-color .12s,background .12s,color .12s;}
.pill:hover{border-color:var(--blue);color:var(--blue);}
.pill.active{border-color:var(--blue);background:var(--blue-dim);color:var(--blue);}
.pill-clear{border-color:rgba(185,28,28,.25);background:var(--red-dim);color:var(--red);}
.pill-clear:hover{background:var(--red);color:#fff;border-color:var(--red);}

.search-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:12px 14px;box-shadow:var(--shadow-sm);margin-bottom:12px;}
.search-row{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;}
.sf{display:flex;flex-direction:column;gap:4px;}
.sf label{font-size:11px;font-weight:800;color:var(--text-2);}
.sf input,.sf select{height:32px;padding:0 10px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:12.5px;background:var(--surface-alt);color:var(--text);font-family:var(--font-ui);outline:none;transition:border-color .15s;}
.sf input:focus,.sf select:focus{border-color:var(--blue);}

.count-bar{display:flex;align-items:center;justify-content:space-between;padding:8px 14px;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-sm);margin-bottom:12px;box-shadow:var(--shadow-sm);}
.count-bar .cb-left{font-size:12.5px;font-weight:900;color:var(--text);}
.count-num{color:var(--blue);font-weight:900;}

.table-wrap{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow);overflow:auto;}
table{width:100%;border-collapse:collapse;}
thead tr{background:var(--surface-alt);border-bottom:1px solid var(--border);}
th{padding:9px 12px;font-size:10.5px;font-weight:900;text-transform:uppercase;letter-spacing:.8px;color:var(--text-3);text-align:left;white-space:nowrap;}
td{padding:9px 12px;font-size:12.5px;color:var(--text-2);border-bottom:1px solid var(--border-dim);white-space:nowrap;}
tr:last-child td{border-bottom:none;}
tbody tr:hover{background:var(--surface-alt);}
.td-name{font-weight:900;color:var(--text);}
.mono{font-family:var(--font-mono);font-size:11.5px;color:var(--text-2);}
.empty{padding:34px 18px;text-align:center;color:var(--text-3);font-weight:700;}
.subtxt{font-size:11px;color:var(--text-3);margin-top:2px;font-weight:800;}
.act{display:flex;gap:6px;}
.btn-mini{padding:6px 10px;font-size:12px;font-weight:900;border-radius:6px;}
.btn-restore{background:var(--green-dim);color:var(--green);border:1px solid rgba(21,128,61,.25);}
.btn-restore:hover{background:var(--green);color:#fff;}
</style>
</head>
<body>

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
    <a href="results.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M19 3H5a2 2 0 00-2 2v14a2 2 0 002 2h14c1.1 0 2-.9 2-2V5a2 2 0 00-2-2zm-7 14l-5-5 1.41-1.41L12 14.17l7.59-7.59L21 8l-9 9z"/></svg><span>Results</span></div><span class="kbd">F8</span></a>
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

<div class="main">
  <header class="topbar">
    <div><div class="topbar-title">Past Employees</div><div class="topbar-sub">Employees who left / were struck off</div></div>
    <div class="topbar-right">
      <div class="theme-pill" id="themePill">
        <div class="theme-pill-track"><div class="theme-pill-thumb"></div></div>
        <span id="themeLabel">Light</span>
      </div>
    </div>
  </header>

  <div class="content">
    <?php if ($flashMsg): ?>
      <div class="flash <?= $flashErr ? 'er' : 'ok' ?>"><?= htmlspecialchars($flashMsg) ?></div>
    <?php endif; ?>

    <div class="page-row">
      <div>
        <div class="page-title">Past Employees</div>
        <div class="page-sub">Search by name or Employee #</div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a class="btn btn-outline" href="employee.php">
          <svg viewBox="0 0 24 24"><path d="M19 11H7.83l5.59-5.59L12 4l-8 8 8 8 1.41-1.41L7.83 13H19v-2z"/></svg>
          Back to Active
        </a>
      </div>
    </div>

    <div class="type-pills">
      <a class="pill <?= $typeFilter==='' ? 'active' : '' ?>" href="past_employee.php<?= $q!=='' ? '?q='.urlencode($q) : '' ?>">All</a>
      <?php foreach ($types as $t): ?>
        <a class="pill <?= $typeFilter===$t ? 'active' : '' ?>" href="past_employee.php?type=<?= urlencode($t) ?>">
          <?= htmlspecialchars($t) ?>
        </a>
      <?php endforeach; ?>
      <?php if ($typeFilter !== '' || $q !== ''): ?>
        <a class="pill pill-clear" href="past_employee.php">&times; Clear</a>
      <?php endif; ?>
    </div>

    <div class="search-card">
      <form method="GET" action="past_employee.php" class="search-row">
        <?php if ($typeFilter !== ''): ?>
          <input type="hidden" name="type" value="<?= htmlspecialchars($typeFilter) ?>">
        <?php endif; ?>
        <div class="sf">
          <label>Search</label>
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
            <a href="past_employee.php<?= $typeFilter!=='' ? '?type='.urlencode($typeFilter) : '' ?>" class="btn btn-outline" style="height:32px;margin-top:auto">Clear</a>
          </div>
        <?php endif; ?>
      </form>
    </div>

    <div class="count-bar">
      <div class="cb-left">Showing <span class="count-num"><?= number_format($total) ?></span> records</div>
      <div style="font-size:11px;color:var(--text-3);font-weight:800;">Past list</div>
    </div>

    <div class="table-wrap">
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
            <th>Left</th>
            <th>Pay</th>
            <th>Action</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($records)): ?>
            <tr><td colspan="11" class="empty">No past employees found.</td></tr>
          <?php else: ?>
            <?php foreach ($records as $e): ?>
              <tr>
                <td class="mono"><?= (int)($e['reg_no'] ?? 0) ?></td>
                <td>
                  <div class="td-name"><?= htmlspecialchars($e['name'] ?? '') ?></div>
                  <div style="font-size:11px;color:var(--text-3)"><?= htmlspecialchars($e['address'] ?? '') ?></div>
                </td>
                <td><?= htmlspecialchars($e['emp_type'] ?? '-') ?></td>
                <td><?= htmlspecialchars($e['gender'] ?? '-') ?></td>
                <td><?= htmlspecialchars($e['phone'] ?? '-') ?></td>
                <td><?= htmlspecialchars($e['cnic'] ?? '-') ?></td>
                <td><?= htmlspecialchars($e['qualification'] ?? '-') ?></td>
                <td class="mono">
                  <?= htmlspecialchars($e['joining_date'] ?? '-') ?>
                  <?php $dur = vss_duration_text($e['joining_date'] ?? '', $e['left_date'] ?? date('Y-m-d')); ?>
                  <?php if ($dur): ?><div class="subtxt"><?= htmlspecialchars($dur) ?></div><?php endif; ?>
                </td>
                <td class="mono"><?= htmlspecialchars($e['left_date'] ?? '-') ?></td>
                <td style="font-weight:900;color:var(--green);">Rs <?= number_format((float)($e['pay'] ?? 0), 0) ?></td>
                <td>
                  <div class="act">
                    <form method="POST" action="past_employee.php" onsubmit="return confirm('Employee ko wapas Active list me restore karna hai?');">
                      <input type="hidden" name="action" value="restore">
                      <input type="hidden" name="id" value="<?= (int)($e['id'] ?? 0) ?>">
                      <input type="hidden" name="back_url" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? 'past_employee.php') ?>">
                      <button type="submit" class="btn btn-mini btn-restore">Restore</button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<script>
const html=document.documentElement;
const pill=document.getElementById('themePill');
const lbl=document.getElementById('themeLabel');
function setTheme(t){html.dataset.theme=t;lbl.textContent=t==='dark'?'Dark':'Light';try{localStorage.setItem('vss-theme',t);}catch(e){}}
try{setTheme(localStorage.getItem('vss-theme')||'light');}catch(e){setTheme('light');}
pill.addEventListener('click',()=>setTheme(html.dataset.theme==='light'?'dark':'light'));

const SC={F1:'dashboard.php',F2:'student.php',F3:'employee.php',F4:'fee.php',F5:'polio.php',F6:'record.php',F7:'attendance.php',F8:'results.php',F9:'expenses.php',F10:'change.php',F11:'logout.php'};
document.addEventListener('keydown',e=>{if(SC[e.key]){window.location=SC[e.key];}});
</script>
</body>
</html>

