<?php
require_once __DIR__ . '/logic/license.php';
lic_gate();
require_once(__DIR__ . '/logic/connection.php');
session_start();
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$user     = $_SESSION['fullname'] ?? 'Admin';
$initials = strtoupper(mb_substr(trim($user), 0, 2));

// Get all active students with DOB
$allStudents = [];
try {
    $rows = $conn->query("SELECT id, name, dob, class_name, father_name FROM students WHERE status='active' AND dob IS NOT NULL AND dob != '' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $s) {
        $dob   = new DateTime($s['dob']);
        $today = new DateTime();
        $age   = $today->diff($dob);
        // total days for easy comparison
        $totalDays = (int)$age->days;
        $allStudents[] = [
            'id'         => $s['id'],
            'name'       => $s['name'],
            'father_name'=> $s['father_name'] ?? '',
            'class_name' => $s['class_name']  ?? '',
            'dob'        => $s['dob'],
            'age_y'      => (int)$age->y,
            'age_m'      => (int)$age->m,
            'age_d'      => (int)$age->d,
            'total_days' => $totalDays,
            'age_string' => $age->y . 'y ' . $age->m . 'm ' . $age->d . 'd',
        ];
    }
} catch (Exception $e) {
    $allStudents = [];
}

// Pass data to JS as JSON
$jsData = json_encode($allStudents, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);

$schoolName = 'EduTrack (VERSION 3.0)';
?><!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Age Filter List — Your School Name</title>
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
  --radius-sm:5px;--radius:8px;--radius-lg:11px;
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

/* ── SIDEBAR ── */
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
.kbd{font-family:var(--font-mono);font-size:9px;font-weight:700;color:#334155;background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.07);border-radius:3px;padding:1px 5px;flex-shrink:0;}
.sb-link:hover .kbd{color:#475569;}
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
.main{margin-left:var(--sidebar-w);flex:1;display:flex;flex-direction:column;height:100vh;overflow:hidden;min-width:0;}
.topbar{height:var(--topbar-h);background:var(--surface);border-bottom:1px solid var(--border);padding:0 24px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:100;box-shadow:var(--shadow-sm);flex-shrink:0;}
.topbar-title{font-size:14px;font-weight:700;color:var(--text);}
.topbar-sub{font-size:11px;color:var(--text-3);margin-top:1px;}
.topbar-right{display:flex;align-items:center;gap:12px;}
.theme-pill{display:flex;align-items:center;gap:6px;background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius-sm);padding:5px 10px;cursor:pointer;font-size:11px;font-weight:700;color:var(--text-2);user-select:none;transition:background .15s,border-color .15s;}
.theme-pill:hover{border-color:var(--blue);color:var(--blue);}
.theme-pill-track{width:28px;height:15px;background:var(--border);border-radius:8px;position:relative;transition:background .2s;flex-shrink:0;}
[data-theme="dark"] .theme-pill-track{background:var(--blue);}
.theme-pill-thumb{width:11px;height:11px;background:#fff;border-radius:50%;position:absolute;top:2px;left:2px;transition:transform .2s;box-shadow:0 1px 2px rgba(0,0,0,.2);}
[data-theme="dark"] .theme-pill-thumb{transform:translateX(13px);}

/* ── CONTENT ── */
.content{padding:16px 24px 16px;flex:1;min-height:0;overflow:hidden;overflow-x:hidden;display:flex;flex-direction:column;gap:12px;}
.sec-head{font-size:10px;font-weight:800;letter-spacing:1.2px;text-transform:uppercase;color:var(--text-3);}

/* ── FILTER BAR ── */
.filter-bar{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:14px 18px;display:flex;align-items:center;gap:12px;flex-wrap:wrap;flex-shrink:0;box-shadow:var(--shadow-sm);}
.filter-label{font-size:12px;font-weight:700;color:var(--text-2);white-space:nowrap;}
.filter-select{height:36px;padding:0 10px;border:1.5px solid var(--border);border-radius:var(--radius-sm);font-size:13px;font-weight:600;background:var(--surface-alt);color:var(--text);outline:none;cursor:pointer;transition:border-color .15s;}
.filter-select:focus{border-color:var(--blue);}
.age-inputs{display:flex;align-items:center;gap:8px;}
.age-input-wrap{display:flex;flex-direction:column;align-items:center;gap:3px;}
.age-input-lbl{font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;color:var(--text-3);}
.age-input{width:64px;height:36px;padding:0 8px;border:1.5px solid var(--border);border-radius:var(--radius-sm);font-size:14px;font-weight:700;text-align:center;background:var(--surface-alt);color:var(--text);outline:none;transition:border-color .15s;}
.age-input:focus{border-color:var(--blue);}
.filter-sep{font-size:18px;font-weight:300;color:var(--border);align-self:flex-end;padding-bottom:6px;}
.btn-filter{height:36px;padding:0 16px;border:none;border-radius:var(--radius-sm);font-size:12px;font-weight:700;cursor:pointer;background:var(--blue);color:#fff;transition:background .12s;white-space:nowrap;display:inline-flex;align-items:center;gap:6px;}
.btn-filter:hover{background:#1558d0;}
.btn-reset{height:36px;padding:0 14px;border:1.5px solid var(--border);border-radius:var(--radius-sm);font-size:12px;font-weight:700;cursor:pointer;background:var(--surface-alt);color:var(--text-2);transition:all .12s;white-space:nowrap;}
.btn-reset:hover{border-color:var(--red);color:var(--red);}

/* ── RESULT BAR ── */
.result-bar{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;flex-shrink:0;}
.result-badge{font-size:11px;font-weight:700;color:var(--blue);background:var(--blue-dim);padding:4px 10px;border-radius:20px;}
.btn-group{display:flex;gap:8px;flex-wrap:wrap;}
.btn{padding:7px 13px;border:none;border-radius:var(--radius-sm);font-size:12px;font-weight:600;cursor:pointer;transition:all .12s;display:inline-flex;align-items:center;gap:6px;}
.btn-primary{background:var(--blue);color:white;}
.btn-primary:hover{background:#1558d0;}
.btn-secondary{background:var(--surface-alt);color:var(--text-2);border:1px solid var(--border);}
.btn-secondary:hover{border-color:var(--blue);color:var(--blue);}

/* ── TABLE ── */
.table-container{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);overflow:auto;flex:1;}
table{width:100%;border-collapse:collapse;}
th{background:var(--surface-alt);padding:11px 14px;text-align:left;font-weight:700;font-size:12px;color:var(--text-3);border-bottom:1px solid var(--border);position:sticky;top:0;}
td{padding:11px 14px;border-bottom:1px solid var(--border-dim);font-size:13px;}
tr:last-child td{border-bottom:none;}
tr:hover td{background:var(--surface-alt);}
.badge-age{display:inline-block;font-size:11px;font-weight:700;padding:2px 8px;border-radius:20px;background:var(--teal-dim);color:var(--teal);}

/* ── EMPTY ── */
.empty-state{text-align:center;padding:48px 20px;color:var(--text-3);font-size:13px;}
.empty-state svg{width:40px;height:40px;opacity:.3;margin-bottom:10px;}
.empty-title{font-weight:700;font-size:14px;margin-bottom:4px;color:var(--text-2);}

/* ── MODAL ── */
.modal-overlay{position:fixed;inset:0;background:rgba(10,15,28,.55);z-index:500;display:flex;align-items:center;justify-content:center;opacity:0;pointer-events:none;transition:opacity .2s;}
.modal-overlay.open{opacity:1;pointer-events:all;}
.modal{background:var(--surface);border-radius:10px;box-shadow:0 8px 40px rgba(0,0,0,.25);width:340px;max-width:calc(100vw - 32px);padding:28px;transform:translateY(14px) scale(.98);transition:transform .2s,opacity .2s;opacity:0;text-align:center;}
.modal-overlay.open .modal{transform:none;opacity:1;}
.modal h3{font-size:15px;font-weight:800;color:var(--text);margin-bottom:6px;}
.modal p{font-size:12.5px;color:var(--text-3);margin-bottom:18px;}
.modal-input{width:100%;height:38px;padding:0 12px;border:1.5px solid var(--border);border-radius:var(--radius-sm);font-size:14px;background:var(--surface-alt);color:var(--text);outline:none;margin-bottom:14px;}
.modal-input:focus{border-color:var(--blue);}
.modal-btns{display:flex;gap:8px;justify-content:center;}
.modal-btns .btn{flex:1;}

/* ── PRINT ── */
.print-date{display:none;}
@media print{
  .sidebar,.topbar,.filter-bar,.result-bar,.btn-group{display:none;}
  .main{margin-left:0;}
  .content{padding:20px;gap:10px;}
  .table-container{border:none;box-shadow:none;}
  table,th,td{border-color:#ccc;}
  .print-date{display:block;text-align:center;margin-top:20px;font-weight:bold;color:#000;}
}
</style>
</head>
<body>

<!-- ═══ SIDEBAR ══════════════════════════════════════════════════════════ -->
<aside class="sidebar">
  <div class="sb-brand">
    <div class="sb-brand-row">
      <div class="sb-brand-mark"><svg viewBox="0 0 24 24"><path d="M12 3L1 9l11 6 9-4.91V17h2V9L12 3zM5 13.18v4L12 21l7-3.82v-4L12 17l-7-3.82z"/></svg></div>
      <div><div class="sb-brand-name">Your School<br>Name</div><div class="sb-brand-sub"><?= htmlspecialchars($schoolName) ?></div></div>
    </div>
  </div>
  <nav class="sb-nav">
    <div class="sb-group-label">Navigation</div>
    <a href="dashboard.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M3 13h1v7c0 1.1.9 2 2 2h12a2 2 0 002-2v-7h1a1 1 0 00.71-1.71l-9-9a1 1 0 00-1.41 0l-9 9A1 1 0 003 13z"/></svg><span>Dashboard</span></div><span class="kbd">F1</span></a>
    <a href="student.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg><span>Student Base</span></div><span class="kbd">F2</span></a>
    <a href="employee.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg><span>Employee Base</span></div><span class="kbd">F3</span></a>
    <a href="fee.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg><span>Fee Collection</span></div><span class="kbd">F4</span></a>
    <a href="polio.php" class="sb-link active"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-7 3c1.93 0 3.5 1.57 3.5 3.5S13.93 13 12 13s-3.5-1.57-3.5-3.5S10.07 6 12 6zm7 13H5v-.23c0-.62.28-1.2.76-1.58C7.47 15.82 9.64 15 12 15s4.53.82 6.24 2.19c.48.38.76.97.76 1.58V19z"/></svg><span>Age Filter List</span></div><span class="kbd">F5</span></a>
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

<!-- ═══ MAIN ══════════════════════════════════════════════════════════════ -->
<div class="main">
  <header class="topbar">
    <div>
      <div class="topbar-title">Age Filter List</div>
      <div class="topbar-sub" id="topbarSub">Students filtered by age</div>
    </div>
    <div class="topbar-right">
      <div class="theme-pill" id="themePill">
        <div class="theme-pill-track"><div class="theme-pill-thumb"></div></div>
        <span id="themeLabel">Light</span>
      </div>
    </div>
  </header>

  <div class="content">

    <!-- ── FILTER BAR ── -->
    <div class="filter-bar">
      <span class="filter-label">Show students whose age is</span>

      <select class="filter-select" id="filterType">
        <option value="above">Above</option>
        <option value="below">Below</option>
        <option value="equal">Equal to</option>
        <option value="between">Between</option>
      </select>

      <!-- Main age inputs -->
      <div class="age-inputs" id="mainInputs">
        <div class="age-input-wrap">
          <span class="age-input-lbl">Years</span>
          <input type="number" class="age-input" id="years1" value="5" min="0" max="25" placeholder="0">
        </div>
        <div class="filter-sep">:</div>
        <div class="age-input-wrap">
          <span class="age-input-lbl">Months</span>
          <input type="number" class="age-input" id="months1" value="0" min="0" max="11" placeholder="0">
        </div>
        <div class="filter-sep">:</div>
        <div class="age-input-wrap">
          <span class="age-input-lbl">Days</span>
          <input type="number" class="age-input" id="days1" value="7" min="0" max="30" placeholder="0">
        </div>
      </div>

      <!-- Second inputs for "Between" -->
      <div class="age-inputs" id="andLabel" style="display:none;">
        <span class="filter-label">and</span>
      </div>
      <div class="age-inputs" id="secondInputs" style="display:none;">
        <div class="age-input-wrap">
          <span class="age-input-lbl">Years</span>
          <input type="number" class="age-input" id="years2" value="10" min="0" max="25" placeholder="0">
        </div>
        <div class="filter-sep">:</div>
        <div class="age-input-wrap">
          <span class="age-input-lbl">Months</span>
          <input type="number" class="age-input" id="months2" value="0" min="0" max="11" placeholder="0">
        </div>
        <div class="filter-sep">:</div>
        <div class="age-input-wrap">
          <span class="age-input-lbl">Days</span>
          <input type="number" class="age-input" id="days2" value="0" min="0" max="30" placeholder="0">
        </div>
      </div>

      <button class="btn-filter" onclick="applyFilter()">
        <svg style="width:14px;height:14px" viewBox="0 0 24 24" fill="currentColor"><path d="M10 18h4v-2h-4v2zM3 6v2h18V6H3zm3 7h12v-2H6v2z"/></svg>
        Apply Filter
      </button>
      <button class="btn-reset" onclick="resetFilter()">Reset</button>
    </div>

    <!-- ── RESULT BAR ── -->
    <div class="result-bar" id="resultBar" style="display:none;">
      <span class="result-badge" id="resultBadge">0 students found</span>
      <div class="btn-group">
        <button class="btn btn-primary" onclick="window.print()">
          <svg style="width:14px;height:14px" viewBox="0 0 24 24" fill="currentColor"><path d="M19 8H5c-1.66 0-3 1.34-3 3v6h4v4h12v-4h4v-6c0-1.66-1.34-3-3-3zm-3 11H8v-5h8v5zm3-7c-.55 0-1-.45-1-1s.45-1 1-1 1 .45 1 1-.45 1-1 1zm-1-9H6v4h12V3z"/></svg>
          Print
        </button>
        <button class="btn btn-secondary" onclick="openWhatsAppModal()">
          <svg style="width:14px;height:14px" viewBox="0 0 24 24" fill="currentColor"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.272-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.67-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.076 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378L2 21l1.648-4.943A9.886 9.886 0 012.085 11.5C2.085 6.271 6.356 2 11.584 2c2.529 0 4.907.985 6.693 2.772a9.396 9.396 0 012.768 6.694c-.002 5.229-4.273 9.5-9.573 9.5" fill="currentColor"/></svg>
          WhatsApp
        </button>
      </div>
    </div>

    <!-- ── TABLE ── -->
    <div class="table-container" id="tableContainer">
      <div class="empty-state">
        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M10 18h4v-2h-4v2zM3 6v2h18V6H3zm3 7h12v-2H6v2z"/></svg>
        <div class="empty-title">No filter applied</div>
        <p>Select age criteria above and click "Apply Filter"</p>
      </div>
    </div>

    <div class="print-date" id="printDate"></div>

  </div><!-- /content -->
</div><!-- /main -->

<!-- ═══ WHATSAPP MODAL ══════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="whatsappModal">
  <div class="modal">
    <h3>Share via WhatsApp</h3>
    <p>Enter the phone number (with country code, e.g., 923001234567)</p>
    <input type="tel" class="modal-input" id="phoneInput" placeholder="+923001234567" maxlength="15">
    <div class="modal-btns">
      <button class="btn btn-secondary" onclick="closeWhatsAppModal()">Cancel</button>
      <button class="btn btn-primary" onclick="sendWhatsApp()">Send</button>
    </div>
  </div>
</div>

<script>
// ── ALL STUDENTS DATA (from PHP) ────────────────────────────────────────────
const ALL_STUDENTS = <?= $jsData ?>;

// ── THEME ──────────────────────────────────────────────────────────────────
const html = document.documentElement;
const themePill = document.getElementById('themePill');
const themeLabel = document.getElementById('themeLabel');
function setTheme(t){
  html.dataset.theme = t;
  themeLabel.textContent = t === 'light' ? 'Light' : 'Dark';
  try { localStorage.setItem('vss-theme', t); } catch(e) {}
}
try { setTheme(localStorage.getItem('vss-theme') || 'light'); } catch(e) { setTheme('light'); }
themePill.addEventListener('click', () => setTheme(html.dataset.theme === 'light' ? 'dark' : 'light'));

// ── BETWEEN TOGGLE ─────────────────────────────────────────────────────────
document.getElementById('filterType').addEventListener('change', function(){
  const isBetween = this.value === 'between';
  document.getElementById('andLabel').style.display    = isBetween ? 'flex' : 'none';
  document.getElementById('secondInputs').style.display = isBetween ? 'flex' : 'none';
});

// ── AGE TO TOTAL DAYS ──────────────────────────────────────────────────────
// Approximate: 1 year = 365.25 days, 1 month = 30.4375 days
function ageToDays(y, m, d){
  return Math.round(y * 365.25 + m * 30.4375 + d);
}

// ── FILTER LOGIC ───────────────────────────────────────────────────────────
let filteredStudents = [];

function applyFilter(){
  const type   = document.getElementById('filterType').value;
  const y1     = parseInt(document.getElementById('years1').value)  || 0;
  const m1     = parseInt(document.getElementById('months1').value) || 0;
  const d1     = parseInt(document.getElementById('days1').value)   || 0;
  const ref1   = ageToDays(y1, m1, d1);

  let ref2 = 0;
  if(type === 'between'){
    const y2 = parseInt(document.getElementById('years2').value)  || 0;
    const m2 = parseInt(document.getElementById('months2').value) || 0;
    const d2 = parseInt(document.getElementById('days2').value)   || 0;
    ref2 = ageToDays(y2, m2, d2);
  }

  filteredStudents = ALL_STUDENTS.filter(s => {
    const age = s.total_days;
    if(type === 'above')   return age > ref1;
    if(type === 'below')   return age < ref1;
    if(type === 'equal')   return age === ref1;
    if(type === 'between') return age >= Math.min(ref1,ref2) && age <= Math.max(ref1,ref2);
    return false;
  });

  // Sort by age descending (oldest first)
  filteredStudents.sort((a,b) => b.total_days - a.total_days);

  renderTable(filteredStudents, type, y1, m1, d1);
}

function resetFilter(){
  document.getElementById('years1').value  = '5';
  document.getElementById('months1').value = '0';
  document.getElementById('days1').value   = '7';
  document.getElementById('years2').value  = '10';
  document.getElementById('months2').value = '0';
  document.getElementById('days2').value   = '0';
  document.getElementById('filterType').value = 'above';
  document.getElementById('andLabel').style.display     = 'none';
  document.getElementById('secondInputs').style.display = 'none';
  filteredStudents = [];

  document.getElementById('resultBar').style.display = 'none';
  document.getElementById('tableContainer').innerHTML = `
    <div class="empty-state">
      <svg viewBox="0 0 24 24" fill="currentColor" style="width:40px;height:40px;opacity:.3;margin-bottom:10px;display:block;margin-inline:auto">
        <path d="M10 18h4v-2h-4v2zM3 6v2h18V6H3zm3 7h12v-2H6v2z"/>
      </svg>
      <div class="empty-title">No filter applied</div>
      <p>Select age criteria above and click "Apply Filter"</p>
    </div>`;
  document.getElementById('topbarSub').textContent = 'Students filtered by age';
  document.getElementById('printDate').textContent = '';
}

function renderTable(list, type, y1, m1, d1){
  const resultBar  = document.getElementById('resultBar');
  const badge      = document.getElementById('resultBadge');
  const container  = document.getElementById('tableContainer');
  const topSub     = document.getElementById('topbarSub');
  const printDate  = document.getElementById('printDate');

  resultBar.style.display = 'flex';
  badge.textContent = list.length + ' student' + (list.length !== 1 ? 's' : '') + ' found';

  const typeLabel = { above:'Above', below:'Below', equal:'Equal to', between:'Between' }[type];
  topSub.textContent = typeLabel + ' ' + y1 + 'y ' + m1 + 'm ' + d1 + 'd';
  printDate.textContent = 'Printed on: ' + new Date().toLocaleString();

  if(list.length === 0){
    container.innerHTML = `
      <div class="empty-state">
        <svg viewBox="0 0 24 24" fill="currentColor" style="width:40px;height:40px;opacity:.3;margin-bottom:10px;display:block;margin-inline:auto">
          <path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/>
        </svg>
        <div class="empty-title">No students found</div>
        <p>Try adjusting the age filter criteria</p>
      </div>`;
    return;
  }

  let rows = '';
  list.forEach((s, i) => {
    const dobFmt = s.dob ? new Date(s.dob).toLocaleDateString('en-GB',{day:'2-digit',month:'short',year:'numeric'}) : '—';
    rows += `<tr>
      <td style="color:var(--text-3);font-size:11px;font-weight:700">${i+1}</td>
      <td style="font-weight:600">${esc(s.name)}</td>
      <td>${esc(s.father_name)}</td>
      <td>${esc(s.class_name)}</td>
      <td>${dobFmt}</td>
      <td><span class="badge-age">${s.age_string}</span></td>
    </tr>`;
  });

  container.innerHTML = `
    <table>
      <thead>
        <tr>
          <th>#</th>
          <th>Student Name</th>
          <th>Father Name</th>
          <th>Class</th>
          <th>Date of Birth</th>
          <th>Age</th>
        </tr>
      </thead>
      <tbody>${rows}</tbody>
    </table>`;
}

function esc(str){
  if(!str) return '—';
  return str.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

// ── WHATSAPP ────────────────────────────────────────────────────────────────
function openWhatsAppModal(){
  if(filteredStudents.length === 0){ alert('No students to share. Apply a filter first.'); return; }
  document.getElementById('whatsappModal').classList.add('open');
  setTimeout(() => document.getElementById('phoneInput').focus(), 100);
}
function closeWhatsAppModal(){
  document.getElementById('whatsappModal').classList.remove('open');
}
function sendWhatsApp(){
  const phone = document.getElementById('phoneInput').value.trim();
  if(!phone){ alert('Please enter a phone number'); return; }

  const type = document.getElementById('filterType').value;
  const y1   = document.getElementById('years1').value || '0';
  const m1   = document.getElementById('months1').value || '0';
  const d1   = document.getElementById('days1').value || '0';
  const typeLabel = { above:'Above', below:'Below', equal:'Equal to', between:'Between' }[type];

  let msg = `Age Filter List — ${typeLabel} ${y1}y ${m1}m ${d1}d%0A`;
  msg += `Total: ${filteredStudents.length} student(s)%0A%0A`;

  filteredStudents.forEach((s, i) => {
    const dob = s.dob ? new Date(s.dob).toLocaleDateString('en-GB',{day:'2-digit',month:'short',year:'numeric'}) : 'N/A';
    msg += `${i+1}. ${s.name}%0A`;
    msg += `   Father: ${s.father_name || 'N/A'} | Class: ${s.class_name || 'N/A'}%0A`;
    msg += `   DOB: ${dob} | Age: ${s.age_string}%0A%0A`;
  });

  const url = 'https://wa.me/' + phone.replace(/[^0-9]/g,'') + '?text=' + msg;
  window.open(url, '_blank');
  closeWhatsAppModal();
}

// ── KEYBOARD SHORTCUTS ─────────────────────────────────────────────────────
const shortcuts = { F1:'dashboard.php', F2:'student.php', F3:'employee.php', F4:'fee.php', F5:'polio.php', F6:'record.php', F7:'attendance.php', F8:'results.php', F9:'expenses.php', F10:'change.php', F11:'logout.php' };
document.addEventListener('keydown', e => {
  if(['INPUT','TEXTAREA','SELECT'].includes(document.activeElement.tagName)) return;
  if(e.key === 'Escape'){ closeWhatsAppModal(); return; }
  if(shortcuts[e.key]){ e.preventDefault(); window.location.href = shortcuts[e.key]; }
});
document.getElementById('whatsappModal').addEventListener('click', e => {
  if(e.target === document.getElementById('whatsappModal')) closeWhatsAppModal();
});
document.getElementById('phoneInput').addEventListener('keydown', e => {
  if(e.key === 'Enter') sendWhatsApp();
});
</script>
</body>
</html>