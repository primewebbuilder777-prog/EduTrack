<?php
// past.php
require_once __DIR__ . '/logic/license.php';
lic_gate();
require_once(__DIR__ . '/logic/connection.php');
session_start();
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$user     = $_SESSION['fullname'] ?? 'Admin';
$initials = strtoupper(mb_substr($user, 0, 2));

$classes = [
    'Play-Nursery','Nursery','K.G',
    'One','Two','Three','Four','Five','Six',
    'Seven','Eight','Nine','Ten','Eleven','Twelve'
];

// ── AJAX: Delete past student permanently ─────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'delete') {
        $id  = (int)($_POST['id'] ?? 0);
        $del = $conn->prepare("DELETE FROM past_students WHERE id=?");
        $del->execute([$id]);
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'msg' => 'Record permanently deleted.']);
        exit;
    }
    if ($action === 'restore') {
        $id  = (int)($_POST['id'] ?? 0);
        $st  = $conn->prepare("SELECT * FROM past_students WHERE id=?");
        $st->execute([$id]);
        $s   = $st->fetch(PDO::FETCH_ASSOC);
        if ($s) {
            // Get new reg_no / roll_no
            $maxRegActive = (int)$conn->query("SELECT COALESCE(MAX(reg_no),0) FROM students")->fetchColumn();
            $maxRegPast   = (int)$conn->query("SELECT COALESCE(MAX(reg_no),0) FROM past_students WHERE id!=". (int)$id)->fetchColumn();
            // Keep original reg_no if possible
            $regNo = $s['reg_no'] ?: max($maxRegActive, $maxRegPast) + 1;

            $mrStmt = $conn->prepare("SELECT COALESCE(MAX(roll_no),0) FROM students WHERE class_name=? AND status='active'");
            $mrStmt->execute([$s['class_name']]);
            $rollNo = (int)$mrStmt->fetchColumn() + 1;

            $ins = $conn->prepare("INSERT INTO students
                (reg_no,roll_no,name,father_name,father_cnic,gender,contact,cnic_bform,dob,class_name,section_name,monthly_fee,due_amount,status)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'active')");
            $ins->execute([
                $regNo,$rollNo,$s['name'],$s['father_name'],$s['father_cnic'] ?? '',
                $s['gender'],$s['contact'],$s['cnic_bform'],$s['dob'],
                $s['class_name'],$s['section_name'] ?? '',$s['monthly_fee'],$s['due_amount']
            ]);
            $conn->prepare("DELETE FROM past_students WHERE id=?")->execute([$id]);
            header('Content-Type: application/json');
            echo json_encode(['ok' => true, 'msg' => 'Student restored to active list. Reg#'.$regNo.' Roll#'.$rollNo]);
        } else {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'msg' => 'Record not found.']);
        }
        exit;
    }
}

// ── Filters ───────────────────────────────────────────────────────────────
$filter_reason = trim($_GET['reason'] ?? '');   // 'Struck Off' | 'Completed' | ''
$filter_class  = trim($_GET['class']  ?? '');
$filter_name   = trim($_GET['name']   ?? '');

$sql    = "SELECT * FROM past_students WHERE 1=1";
$params = [];
if ($filter_reason !== '') { $sql .= " AND reason=?";         $params[] = $filter_reason; }
if ($filter_class  !== '') { $sql .= " AND class_name=?";     $params[] = $filter_class; }
if ($filter_name   !== '') { $sql .= " AND name LIKE ?";      $params[] = "%$filter_name%"; }
$sql .= " ORDER BY id DESC";

$stmt    = $conn->prepare($sql);
$stmt->execute($params);
$records = $stmt->fetchAll(PDO::FETCH_ASSOC);
$total   = count($records);

// Counts for stat chips
$totalStruck    = (int)$conn->query("SELECT COUNT(*) FROM past_students WHERE reason='Struck Off'")->fetchColumn();
$totalCompleted = (int)$conn->query("SELECT COUNT(*) FROM past_students WHERE reason='Completed'")->fetchColumn();
$totalAll       = (int)$conn->query("SELECT COUNT(*) FROM past_students")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Past Students — Your School Name</title>
<style>
:root {
  --font-ui:   'Segoe UI', system-ui, -apple-system, sans-serif;
  --font-mono: 'Consolas', 'SF Mono', monospace;
  --blue:#1d6ef5; --blue-dim:#e8f0fe;
  --green:#15803d; --green-dim:#dcfce7;
  --amber:#b45309; --amber-dim:#fef3c7;
  --red:#b91c1c; --red-dim:#fee2e2;
  --purple:#7c3aed; --purple-dim:#ede9fe;
  --radius-sm:5px; --radius:8px;
  --sidebar-w:220px; --topbar-h:52px;
}
[data-theme="light"] {
  --bg:#f1f5f9; --surface:#fff; --surface-alt:#f8fafc;
  --border:#e2e8f0; --border-dim:#f1f5f9;
  --text:#0f172a; --text-2:#475569; --text-3:#94a3b8;
  --shadow:0 1px 2px rgba(15,23,42,.06),0 3px 10px rgba(15,23,42,.06);
  --shadow-sm:0 1px 2px rgba(15,23,42,.05);
  --sb-bg:#0f172a; --sb-text:#64748b; --sb-hover:rgba(255,255,255,.06);
  --sb-active:rgba(29,110,245,.14); --sb-active-t:#93c5fd;
  --sb-divider:rgba(255,255,255,.05); --sb-user-bg:rgba(255,255,255,.04);
}
[data-theme="dark"] {
  --bg:#0c111b; --surface:#141c2b; --surface-alt:#111827;
  --border:#1e293b; --border-dim:#0f172a;
  --text:#e2e8f0; --text-2:#94a3b8; --text-3:#475569;
  --shadow:0 1px 3px rgba(0,0,0,.4),0 4px 12px rgba(0,0,0,.3);
  --shadow-sm:0 1px 2px rgba(0,0,0,.3);
  --sb-bg:#080d17; --sb-text:#475569; --sb-hover:rgba(255,255,255,.04);
  --sb-active:rgba(29,110,245,.18); --sb-active-t:#60a5fa;
  --sb-divider:rgba(255,255,255,.04); --sb-user-bg:rgba(255,255,255,.03);
  --blue-dim:rgba(29,110,245,.12); --green-dim:rgba(21,128,61,.12);
  --amber-dim:rgba(180,83,9,.12); --red-dim:rgba(185,28,28,.12);
  --purple-dim:rgba(124,58,237,.15);
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
html{height:100%;}
body{font-family:var(--font-ui);font-size:13px;line-height:1.5;background:var(--bg);color:var(--text);display:flex;min-height:100vh;transition:background .2s,color .2s;-webkit-font-smoothing:antialiased;}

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
.kbd{font-family:var(--font-mono);font-size:9px;font-weight:700;color:#334155;background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.07);border-radius:3px;padding:1px 5px;letter-spacing:.2px;flex-shrink:0;}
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
.main{margin-left:var(--sidebar-w);flex:1;display:flex;flex-direction:column;min-height:100vh;}
.topbar{height:var(--topbar-h);background:var(--surface);border-bottom:1px solid var(--border);padding:0 24px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:100;box-shadow:var(--shadow-sm);}
.topbar-title{font-size:14px;font-weight:700;color:var(--text);}
.topbar-sub{font-size:11px;color:var(--text-3);margin-top:1px;}
.topbar-right{display:flex;align-items:center;gap:12px;}
.theme-pill{display:flex;align-items:center;gap:6px;background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius-sm);padding:5px 10px;cursor:pointer;font-size:11px;font-weight:700;color:var(--text-2);transition:background .15s,border-color .15s;user-select:none;}
.theme-pill:hover{border-color:var(--blue);color:var(--blue);}
.theme-pill-track{width:28px;height:15px;background:var(--border);border-radius:8px;position:relative;transition:background .2s;flex-shrink:0;}
[data-theme="dark"] .theme-pill-track{background:var(--blue);}
.theme-pill-thumb{width:11px;height:11px;background:#fff;border-radius:50%;position:absolute;top:2px;left:2px;transition:transform .2s;box-shadow:0 1px 2px rgba(0,0,0,.2);}
[data-theme="dark"] .theme-pill-thumb{transform:translateX(13px);}

/* ── CONTENT ── */
.content{padding:20px 24px 40px;flex:1;}
.page-actions{display:flex;align-items:center;justify-content:space-between;margin-bottom:18px;flex-wrap:wrap;gap:10px;}
.page-title-block .pt{font-size:16px;font-weight:800;color:var(--text);letter-spacing:-.2px;}
.page-title-block .ps{font-size:11px;color:var(--text-3);margin-top:2px;}
.btn{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:var(--radius-sm);font-size:12.5px;font-weight:700;cursor:pointer;border:none;transition:all .15s;text-decoration:none;white-space:nowrap;}
.btn-primary{background:var(--blue);color:#fff;}
.btn-primary:hover{background:#1558d0;}
.btn-outline{background:var(--surface);color:var(--text-2);border:1px solid var(--border);}
.btn-outline:hover{border-color:var(--blue);color:var(--blue);}
.btn svg{width:14px;height:14px;fill:currentColor;flex-shrink:0;}

/* ── STAT CHIPS ── */
.stat-row{display:flex;gap:10px;margin-bottom:18px;flex-wrap:wrap;}
.stat-chip{display:flex;align-items:center;gap:10px;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:10px 16px;box-shadow:var(--shadow-sm);min-width:130px;cursor:pointer;transition:border-color .15s;}
.stat-chip:hover{border-color:var(--blue);}
.stat-chip.active-chip{border-color:var(--blue);background:var(--blue-dim);}
.stat-chip.struck-active{border-color:var(--red);background:var(--red-dim);}
.stat-chip.comp-active{border-color:var(--green);background:var(--green-dim);}
.sc-icon{width:32px;height:32px;border-radius:7px;display:flex;align-items:center;justify-content:center;flex-shrink:0;}
.sc-icon svg{width:16px;height:16px;fill:#fff;}
.sc-all   .sc-icon{background:#475569;}
.sc-struck .sc-icon{background:var(--red);}
.sc-comp   .sc-icon{background:var(--green);}
.sc-num{font-size:18px;font-weight:800;color:var(--text);line-height:1;}
.sc-label{font-size:10.5px;color:var(--text-3);margin-top:1px;}

/* ── FILTERS ── */
.filter-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:14px 16px;margin-bottom:16px;box-shadow:var(--shadow-sm);}
.filter-row{display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;}
.ff{display:flex;flex-direction:column;gap:4px;}
.ff label{font-size:11px;font-weight:700;color:var(--text-2);}
.ff input,.ff select{height:32px;padding:0 10px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:12.5px;background:var(--surface-alt);color:var(--text);font-family:var(--font-ui);outline:none;transition:border-color .15s;}
.ff input:focus,.ff select:focus{border-color:var(--blue);}
.ff input{width:160px;}
.ff select{width:140px;}

/* ── COUNT BAR ── */
.count-bar{display:flex;align-items:center;justify-content:space-between;padding:8px 14px;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-sm);margin-bottom:12px;box-shadow:var(--shadow-sm);}
.count-bar .cb-left{font-size:12.5px;font-weight:700;color:var(--text);}
.count-num{color:var(--blue);font-weight:800;}

/* ── TABLE ── */
.table-wrap{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow);overflow:auto;animation:rise .3s ease both;}
@keyframes rise{from{opacity:0;transform:translateY(10px);}to{opacity:1;transform:translateY(0);}}
table{width:100%;border-collapse:collapse;}
thead tr{background:var(--surface-alt);border-bottom:1px solid var(--border);}
th{padding:9px 12px;font-size:10.5px;font-weight:800;text-transform:uppercase;letter-spacing:.8px;color:var(--text-3);text-align:left;white-space:nowrap;}
td{padding:9px 12px;font-size:12.5px;color:var(--text-2);border-bottom:1px solid var(--border-dim);white-space:nowrap;}
tr:last-child td{border-bottom:none;}
tbody tr{transition:background .1s;}
tbody tr:hover{background:var(--surface-alt);}
.td-name{font-weight:700;color:var(--text);}
.reg-badge{font-family:var(--font-mono);font-size:11px;background:var(--blue-dim);color:var(--blue);padding:2px 7px;border-radius:4px;font-weight:700;}

.reason-badge{display:inline-flex;align-items:center;gap:4px;padding:3px 8px;border-radius:4px;font-size:10.5px;font-weight:700;}
.reason-struck{background:var(--red-dim);color:var(--red);}
.reason-comp{background:var(--green-dim);color:var(--green);}

.act-btns{display:flex;gap:5px;}
.abt{display:inline-flex;align-items:center;gap:4px;padding:4px 9px;border-radius:4px;font-size:11px;font-weight:700;cursor:pointer;border:none;transition:all .12s;}
.abt svg{width:12px;height:12px;fill:currentColor;}
.abt-restore{background:var(--green-dim);color:var(--green);}
.abt-restore:hover{background:var(--green);color:#fff;}
.abt-del{background:var(--red-dim);color:var(--red);}
.abt-del:hover{background:var(--red);color:#fff;}

.empty-state{display:flex;flex-direction:column;align-items:center;justify-content:center;padding:52px 20px;gap:8px;color:var(--text-3);}
.empty-state svg{width:36px;height:36px;fill:var(--border);margin-bottom:6px;}
.empty-state p{font-size:13px;text-align:center;}
.empty-state small{font-size:11px;color:var(--text-3);}

#toast{position:fixed;bottom:20px;right:20px;background:var(--text);color:var(--surface);padding:8px 14px;border-radius:var(--radius-sm);font-size:11.5px;font-weight:600;opacity:0;pointer-events:none;transition:opacity .2s;z-index:999;box-shadow:0 4px 12px rgba(0,0,0,.2);}
#toast.show{opacity:1;}
#toast.err{background:#b91c1c;color:#fff;}

#confirm-overlay{position:fixed;inset:0;background:rgba(10,15,28,.55);z-index:600;display:flex;align-items:center;justify-content:center;opacity:0;pointer-events:none;transition:opacity .2s;}
#confirm-overlay.open{opacity:1;pointer-events:all;}
#confirm-box{background:var(--surface);border-radius:10px;padding:24px;width:340px;text-align:center;box-shadow:0 8px 40px rgba(0,0,0,.25);}
#confirm-box h4{font-size:14px;font-weight:800;color:var(--text);margin-bottom:8px;}
#confirm-box p{font-size:12.5px;color:var(--text-2);margin-bottom:18px;}
#confirm-box .cf{display:flex;gap:8px;justify-content:center;}
</style>
</head>
<body>

<!-- ═══ SIDEBAR ══════════════════════════════════════════════════════════ -->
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
    <a href="student.php" class="sb-link active"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg><span>Student Base</span></div><span class="kbd">F2</span></a>
    <a href="employee.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg><span>Employee Base</span></div><span class="kbd">F3</span></a>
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

<!-- ═══ MAIN ══════════════════════════════════════════════════════════════ -->
<div class="main">
  <header class="topbar">
    <div>
      <div class="topbar-title">Past Students</div>
      <div class="topbar-sub">Struck Off &amp; Completed Education Records</div>
    </div>
    <div class="topbar-right">
      <a href="student.php" class="btn btn-outline" style="font-size:12px;">
        <svg viewBox="0 0 24 24"><path d="M20 11H7.83l5.59-5.59L12 4l-8 8 8 8 1.41-1.41L7.83 13H20v-2z"/></svg>
        Back to Students
      </a>
      <div class="theme-pill" id="themePill">
        <div class="theme-pill-track"><div class="theme-pill-thumb"></div></div>
        <span id="themeLabel">Light</span>
      </div>
    </div>
  </header>

  <div class="content">

    <div class="page-actions">
      <div class="page-title-block">
        <div class="pt">Past Students Archive</div>
        <div class="ps">All students who left the school — struck off or completed education</div>
      </div>
    </div>

    <!-- Stat Chips -->
    <div class="stat-row">
      <a href="past.php" class="stat-chip sc-all <?= $filter_reason===''?'active-chip':'' ?>" style="text-decoration:none">
        <div class="sc-icon" style="background:#475569"><svg viewBox="0 0 24 24"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg></div>
        <div><div class="sc-num"><?= $totalAll ?></div><div class="sc-label">All Records</div></div>
      </a>
      <a href="past.php?reason=Struck+Off" class="stat-chip sc-struck <?= $filter_reason==='Struck Off'?'struck-active':'' ?>" style="text-decoration:none">
        <div class="sc-icon" style="background:var(--red)"><svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm5 11H7v-2h10v2z"/></svg></div>
        <div><div class="sc-num"><?= $totalStruck ?></div><div class="sc-label">Struck Off</div></div>
      </a>
      <a href="past.php?reason=Completed" class="stat-chip sc-comp <?= $filter_reason==='Completed'?'comp-active':'' ?>" style="text-decoration:none">
        <div class="sc-icon" style="background:var(--green)"><svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-2 14l-4-4 1.41-1.41L10 13.17l6.59-6.59L18 8l-8 8z"/></svg></div>
        <div><div class="sc-num"><?= $totalCompleted ?></div><div class="sc-label">Completed</div></div>
      </a>
    </div>

    <!-- Filters -->
    <div class="filter-card">
      <form method="GET" action="past.php" class="filter-row">
        <?php if ($filter_reason): ?><input type="hidden" name="reason" value="<?= htmlspecialchars($filter_reason) ?>"><?php endif; ?>
        <div class="ff">
          <label>Class</label>
          <select name="class">
            <option value="">All Classes</option>
            <?php foreach ($classes as $cls): ?>
              <option value="<?= $cls ?>" <?= $filter_class===$cls?'selected':'' ?>><?= $cls ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="ff">
          <label>Name</label>
          <input type="text" name="name" placeholder="Student name" value="<?= htmlspecialchars($filter_name) ?>">
        </div>
        <div class="ff" style="justify-content:flex-end">
          <button type="submit" class="btn btn-primary" style="height:32px;margin-top:auto">
            <svg viewBox="0 0 24 24" style="width:13px;height:13px;fill:#fff"><path d="M15.5 14h-.79l-.28-.27A6.471 6.471 0 0016 9.5 6.5 6.5 0 109.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg>
            Search
          </button>
        </div>
        <?php if ($filter_class || $filter_name): ?>
        <div class="ff" style="justify-content:flex-end">
          <a href="past.php<?= $filter_reason?'?reason='.urlencode($filter_reason):'' ?>" class="btn btn-outline" style="height:32px;margin-top:auto">Clear</a>
        </div>
        <?php endif; ?>
      </form>
    </div>

    <!-- Count bar -->
    <div class="count-bar">
      <div class="cb-left">
        <?php if ($filter_reason === 'Struck Off'): ?>Struck Off Students
        <?php elseif ($filter_reason === 'Completed'): ?>Completed Education
        <?php else: ?>All Past Students
        <?php endif; ?>
        &nbsp;&mdash;&nbsp;
        <span class="count-num"><?= $total ?></span> record<?= $total !== 1 ? 's' : '' ?>
      </div>
      <div style="font-size:11px;color:var(--text-3)">Archive — read only</div>
    </div>

    <!-- Table -->
    <div class="table-wrap">
      <?php if (empty($records)): ?>
        <div class="empty-state">
          <svg viewBox="0 0 24 24"><path d="M13 3a9 9 0 00-9 9H1l3.89 3.89.07.14L9 12H6a7 7 0 107-7c-1.93 0-3.68.79-4.95 2.05L6.5 9.5A5 5 0 0113 5v5h-1.5l2 2 2-2H14V3h-1z"/></svg>
          <p>No records found</p>
          <small>No past students match the current filters</small>
        </div>
      <?php else: ?>
        <table>
          <thead>
            <tr>
              <th>Reg #</th>
              <th>Name</th>
              <th>Father Name</th>
              <th>Gender</th>
              <th>Contact</th>
              <th>Class</th>
              <th>Fee / Mo</th>
              <th>Due Amount</th>
              <th>Left Date</th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($records as $r): ?>
            <tr>
              <td><span class="reg-badge"><?= $r['reg_no'] ?: '—' ?></span></td>
              <td class="td-name"><?= htmlspecialchars($r['name']) ?></td>
              <td><?= htmlspecialchars($r['father_name'] ?: '—') ?></td>
              <td><?= htmlspecialchars($r['gender'] ?: '—') ?></td>
              <td><?= htmlspecialchars($r['contact'] ?: '—') ?></td>
              <td><?= htmlspecialchars($r['class_name'] ?: '—') ?></td>
              <td>Rs <?= number_format($r['monthly_fee']) ?></td>
              <td><?= $r['due_amount'] > 0 ? '<span style="color:var(--red);font-weight:700">Rs '.number_format($r['due_amount']).'</span>' : '—' ?></td>
              <td><?= $r['struck_off_date'] ? date('d M Y', strtotime($r['struck_off_date'])) : '—' ?></td>
              <td>
                <?php if (($r['reason'] ?? 'Struck Off') === 'Completed'): ?>
                  <span class="reason-badge reason-comp">
                    <svg viewBox="0 0 24 24" style="width:10px;height:10px;fill:currentColor"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
                    Completed
                  </span>
                <?php else: ?>
                  <span class="reason-badge reason-struck">
                    <svg viewBox="0 0 24 24" style="width:10px;height:10px;fill:currentColor"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm5 11H7v-2h10v2z"/></svg>
                    Struck Off
                  </span>
                <?php endif; ?>
              </td>
              <td>
                <div class="act-btns">
                  <button class="abt abt-restore"
                          onclick="doRestore(<?= $r['id'] ?>, <?= htmlspecialchars(json_encode($r['name'])) ?>)"
                          title="Restore to Active">
                    <svg viewBox="0 0 24 24"><path d="M13 3a9 9 0 00-9 9H1l3.89 3.89.07.14L9 12H6a7 7 0 107-7c-1.93 0-3.68.79-4.95 2.05L6.5 9.5A5 5 0 0113 5v5h-1.5l2 2 2-2H14V3h-1z"/></svg>
                    Restore
                  </button>
                  <button class="abt abt-del"
                          onclick="doDelete(<?= $r['id'] ?>, <?= htmlspecialchars(json_encode($r['name'])) ?>)"
                          title="Permanently Delete">
                    <svg viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8a2 2 0 002-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>
                    Delete
                  </button>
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

<!-- CONFIRM -->
<div id="confirm-overlay">
  <div id="confirm-box">
    <h4 id="confirm-title">Confirm Action</h4>
    <p id="confirm-msg">Are you sure?</p>
    <div class="cf">
      <button class="btn btn-outline" onclick="closeConfirm()">Cancel</button>
      <button class="btn" id="confirm-ok" style="background:var(--red);color:#fff">Confirm</button>
    </div>
  </div>
</div>
<div id="toast"></div>

<script>
/* Theme */
const html=document.documentElement,pill=document.getElementById('themePill'),lbl=document.getElementById('themeLabel');
const saved=(()=>{try{return localStorage.getItem('vss-theme');}catch(e){return null;}})();
setTheme(saved||'light');
pill.addEventListener('click',()=>setTheme(html.dataset.theme==='light'?'dark':'light'));
function setTheme(t){html.dataset.theme=t;lbl.textContent=t==='dark'?'Dark':'Light';try{localStorage.setItem('vss-theme',t);}catch(e){}}

/* Toast */
let toastT;
function toast(msg,isErr=false){const el=document.getElementById('toast');el.textContent=msg;el.className='show'+(isErr?' err':'');clearTimeout(toastT);toastT=setTimeout(()=>el.className='',2800);}

/* Confirm */
let confirmCb=null;
function showConfirm(title,msg,cb,btnLabel='Confirm',btnColor='var(--red)'){
  document.getElementById('confirm-title').textContent=title;
  document.getElementById('confirm-msg').textContent=msg;
  const ok=document.getElementById('confirm-ok');
  ok.textContent=btnLabel;ok.style.background=btnColor;
  confirmCb=cb;
  document.getElementById('confirm-overlay').classList.add('open');
}
function closeConfirm(){document.getElementById('confirm-overlay').classList.remove('open');confirmCb=null;}
document.getElementById('confirm-ok').addEventListener('click',()=>{if(confirmCb)confirmCb();closeConfirm();});
document.getElementById('confirm-overlay').addEventListener('click',e=>{if(e.target===document.getElementById('confirm-overlay'))closeConfirm();});

/* Restore */
function doRestore(id,name){
  showConfirm('Restore Student',`Restore "${name}" back to active students?`,()=>{
    const fd=new FormData();fd.append('action','restore');fd.append('id',id);
    fetch('past.php',{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},body:fd})
      .then(r=>r.json()).then(d=>{toast(d.msg,!d.ok);if(d.ok)setTimeout(()=>location.reload(),800);})
      .catch(()=>toast('Network error.',true));
  },'Restore','var(--green)');
}

/* Delete */
function doDelete(id,name){
  showConfirm('Permanently Delete',`Delete "${name}" forever? This cannot be undone.`,()=>{
    const fd=new FormData();fd.append('action','delete');fd.append('id',id);
    fetch('past.php',{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},body:fd})
      .then(r=>r.json()).then(d=>{toast(d.msg,!d.ok);if(d.ok)setTimeout(()=>location.reload(),800);})
      .catch(()=>toast('Network error.',true));
  });
}

/* Keyboard */
const shortcuts={F1:'dashboard.php',F2:'student.php',F3:'employee.php',F4:'fee.php',F5:'polio.php',F6:'record.php',F7:'attendance.php',F8:'results.php',F9:'expenses.php',F10:'change.php',F11:'logout.php'};
document.addEventListener('keydown',e=>{
  if(['INPUT','TEXTAREA','SELECT'].includes(document.activeElement.tagName))return;
  if(e.key==='Escape'){closeConfirm();return;}
  if(shortcuts[e.key]){e.preventDefault();window.location.href=shortcuts[e.key];}
});
</script>
</body>
</html>