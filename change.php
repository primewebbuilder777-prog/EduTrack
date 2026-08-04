<?php
require_once __DIR__ . '/logic/license.php';
lic_gate();
session_start();
require_once(__DIR__ . '/logic/connection.php');

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit();
}

$userId = $_SESSION['user_id'];
$status = '';

$userStmt = $conn->prepare('SELECT fullname, username, password FROM users WHERE id = ?');
$userStmt->execute([$userId]);
$currentUser = $userStmt->fetch(PDO::FETCH_ASSOC);

if (!$currentUser) {
    header('Location: logout.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullname = trim($_POST['fullname'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $current_pass = $_POST['current_password'] ?? '';
    $new_pass = $_POST['new_password'] ?? '';
    $confirm_pass = $_POST['confirm_password'] ?? '';

    if ($fullname === '' || $username === '') {
        $status = 'missing_fields';
    } elseif (!password_verify($current_pass, $currentUser['password'])) {
        $status = 'wrong_old';
    } else {
        $stmt = $conn->prepare('SELECT id FROM users WHERE username = ? AND id != ?');
        $stmt->execute([$username, $userId]);

        if ($stmt->fetch()) {
            $status = 'username_taken';
        } else {
            if ($new_pass !== '' && $new_pass !== $confirm_pass) {
                $status = 'mismatch';
            } else {
                if ($new_pass !== '') {
                    $hashed_password = password_hash($new_pass, PASSWORD_DEFAULT);
                    $update = $conn->prepare('UPDATE users SET fullname = ?, username = ?, password = ? WHERE id = ?');
                    $success = $update->execute([$fullname, $username, $hashed_password, $userId]);
                } else {
                    $update = $conn->prepare('UPDATE users SET fullname = ?, username = ? WHERE id = ?');
                    $success = $update->execute([$fullname, $username, $userId]);
                }

                if ($success) {
                    $_SESSION['fullname'] = $fullname;
                    $currentUser['fullname'] = $fullname;
                    $currentUser['username'] = $username;
                    $status = 'success';
                } else {
                    $status = 'error_db';
                }
            }
        }
    }
}

$user = $_SESSION['fullname'] ?? $currentUser['fullname'] ?? 'Admin';
$initials = strtoupper(mb_substr(trim($user), 0, 2));
$schoolName = 'EduTrack (Version 3.0)
'; // Replace with your actual school name or fetch from database if needed
?>

<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Profile Settings — Your School Name</title>
<script>
    if (typeof Swal === 'undefined') {
        window.Swal = {
            fire: function(options) {
                var title = options.title || '';
                var text = options.text || '';
                var icon = options.icon ? options.icon.toUpperCase() + ': ' : '';
                alert(icon + title + (text ? '\n\n' + text : ''));
            }
        };
    }
</script>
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
.clock{font-family:var(--font-mono);font-size:13px;font-weight:600;color:var(--blue);background:var(--blue-dim);padding:5px 11px;border-radius:var(--radius-sm);min-width:110px;text-align:center;}
.theme-pill{display:flex;align-items:center;gap:6px;background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius-sm);padding:5px 10px;cursor:pointer;font-size:11px;font-weight:700;color:var(--text-2);user-select:none;transition:background .15s,border-color .15s;}
.theme-pill:hover{border-color:var(--blue);color:var(--blue);}
.theme-pill-track{width:28px;height:15px;background:var(--border);border-radius:8px;position:relative;transition:background .2s;flex-shrink:0;}
[data-theme="dark"] .theme-pill-track{background:var(--blue);}
.theme-pill-thumb{width:11px;height:11px;background:#fff;border-radius:50%;position:absolute;top:2px;left:2px;transition:transform .2s;box-shadow:0 1px 2px rgba(0,0,0,.2);}
[data-theme="dark"] .theme-pill-thumb{transform:translateX(13px);}
.date-chip{font-size:11px;font-weight:600;color:var(--text-3);padding:5px 10px;border-radius:var(--radius-sm);background:var(--surface-alt);border:1px solid var(--border);white-space:nowrap;}

/* --- Compact Content Area --- */
.content{padding:15px; flex:1; display:flex; justify-content:center; align-items:center; overflow:hidden;}
.card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-lg);box-shadow:var(--shadow);width:100%;max-width:480px;padding:24px;position:relative;}
.card h1{font-size:18px;font-weight:800;margin-bottom:4px;}
.card p{color:var(--text-2);margin-bottom:18px;font-size:12px;}

.form-grid{display:grid;grid-template-columns:1fr;gap:12px;}
.field{display:flex;flex-direction:column;gap:5px;}
.field label{font-size:11.5px;font-weight:700;color:var(--text-2);}
.field input{width:100%;padding:9px 12px;border:1.5px solid var(--border);border-radius:var(--radius);background:var(--surface-alt);color:var(--text);font-size:13px;transition:all 0.2s;}
.field input:focus{border-color:var(--blue);outline:none;background:var(--surface);}

.btn-row { margin-top: 15px; border-top: 1px solid var(--border); padding-top: 15px; display: flex; justify-content: flex-end; }
.btn{padding:10px 24px;border:none;border-radius:var(--radius);background:var(--blue);color:#fff;font-size:13px;font-weight:700;cursor:pointer;display:flex;align-items:center;gap:6px;}

@media (max-width: 768px) {
  .sidebar { display: none; }
  .main { margin-left: 0; }
  .card { max-width: 95%; padding: 20px; }
}
</style>
</head>
<body>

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
    <div><div class="topbar-title">Profile Settings</div><div class="topbar-sub">Update your name, username, and password</div></div>
    <div class="topbar-right">
      <div class="clock" id="clock">--:--:-- --</div>
      <div class="theme-pill" id="themePill">
        <div class="theme-pill-track"><div class="theme-pill-thumb"></div></div>
        <span id="themeLabel">Light</span>
      </div>
    </div>
  </header>

  <div class="content">
    <div class="card">
      <h1>Account Settings</h1>
      <p>Modify your credentials. Leave passwords blank if not changing.</p>
      
      <form method="POST">
        <div class="form-grid">
          <div class="field"><label>Full Name</label><input type="text" name="fullname" value="<?= htmlspecialchars($currentUser['fullname'] ?? '') ?>" required></div>
          <div class="field"><label>Username</label><input type="text" name="username" value="<?= htmlspecialchars($currentUser['username'] ?? '') ?>" required></div>
          <div class="field"><label>Current Password</label><input type="password" name="current_password" required></div>
          <div style="display:grid; grid-template-columns: 1fr 1fr; gap:10px;">
            <div class="field"><label>New Password</label><input type="password" name="new_password"></div>
            <div class="field"><label>Confirm</label><input type="password" name="confirm_password"></div>
          </div>
        </div>
        <div class="btn-row">
            <button type="submit" class="btn">Save Changes</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
function updateClock(){
  document.getElementById('clock').textContent = new Date().toLocaleTimeString('en-US', { hour12: true, hour: '2-digit', minute: '2-digit' });
}
updateClock(); setInterval(updateClock, 1000);

const html = document.documentElement;
const themePill = document.getElementById('themePill');
function setTheme(t){
  html.dataset.theme = t;
  document.getElementById('themeLabel').textContent = t.charAt(0).toUpperCase() + t.slice(1);
  localStorage.setItem('vss-theme', t);
}
setTheme(localStorage.getItem('vss-theme') || 'light');
themePill.addEventListener('click', () => setTheme(html.dataset.theme === 'light' ? 'dark' : 'light'));

const shortcuts = {
  F1: 'dashboard.php',
  F2: 'student.php',
  F3: 'employee.php',
  F4: 'fee.php',
  F5: 'polio.php',
  F6: 'record.php',
  F7: 'attendance.php',
  F8: 'results.php',
  F9: 'expenses.php',
  F10: 'change.php',
  F11: 'logout.php'
};
document.addEventListener('keydown', e => {
  if (['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement.tagName)) return;
  if (shortcuts[e.key]) {
    e.preventDefault();
    window.location.href = shortcuts[e.key];
  }
});

document.addEventListener('DOMContentLoaded', function() {
    <?php if ($status === 'success'): ?>
        Swal.fire({ icon: 'success', title: 'Updated', text: 'Profile saved!', timer: 2000, showConfirmButton: false });
    <?php elseif ($status === 'wrong_old'): ?>
        Swal.fire({ icon: 'error', title: 'Error', text: 'Current password wrong.' });
    <?php elseif ($status !== ''): ?>
        Swal.fire({ icon: 'info', title: 'Notice', text: 'Check your inputs.' });
    <?php endif; ?>
});
</script>
</body>
</html>