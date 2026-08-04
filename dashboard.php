<?php
// dashboard.php
session_start();
require_once __DIR__ . '/logic/license.php';
lic_gate();
require_once(__DIR__ . '/logic/connection.php');

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$user     = $_SESSION['fullname'] ?? 'Admin';
$initials = strtoupper(mb_substr($user, 0, 2));

$today      = date('Y-m-d');
$thisMonth  = (int)date('n');   // 1–12
$thisYear   = (int)date('Y');

// ── Ensure employee_salaries / employee_advances tables exist gracefully ──
// (they may not exist in all installations — we guard every query)

$totalStudents = (int)$conn->query("SELECT COUNT(*) FROM students WHERE status='active'")->fetchColumn();

$totalPresentToday = 0;
try {
    $totalPresentToday = (int)$conn->query(
        "SELECT COUNT(*) FROM attendance WHERE date='$today' AND status='present' AND entity_type='student'"
    )->fetchColumn();
} catch(Exception $e){}

$totalEmployees = 0;
try {
    $totalEmployees = (int)$conn->query(
        "SELECT COUNT(*) FROM employees WHERE status='active'"
    )->fetchColumn();
} catch(Exception $e){}

$totalEmpPresentToday = 0;
try {
    $totalEmpPresentToday = (int)$conn->query(
        "SELECT COUNT(*) FROM attendance WHERE date='$today' AND status='present' AND entity_type='employee'"
    )->fetchColumn();
} catch(Exception $e){}

// ── Revenue this month (actual cash collected by payment date) ────────────
$totalRevenue = 0;
$thisMonthYm  = date('Y-m');
try {
    $totalRevenue = (float)$conn->query(
        "SELECT COALESCE(SUM(amount_paid),0)
         FROM fee_payments
         WHERE strftime('%Y-%m', payment_date)='$thisMonthYm'"
    )->fetchColumn();
} catch(Exception $e){}

// ── Expenses this month ───────────────────────────────────────────────────
$totalExpensesOnly = 0;
try {
    $totalExpensesOnly = (float)$conn->query(
        "SELECT COALESCE(SUM(amount),0) FROM expenses
         WHERE strftime('%Y-%m', expense_date)='".date('Y-m')."'"
    )->fetchColumn();
} catch(Exception $e){}

$totalSalariesMonth = 0;
try {
    $totalSalariesMonth = (float)$conn->query(
        "SELECT COALESCE(SUM(amount_paid),0) FROM employee_salaries
         WHERE strftime('%Y-%m',payment_date)='".date('Y-m')."'"
    )->fetchColumn();
} catch(Exception $e){}

$totalAdvancesMonth = 0;
try {
    $totalAdvancesMonth = (float)$conn->query(
        "SELECT COALESCE(SUM(amount),0) FROM employee_advances
         WHERE strftime('%Y-%m',advance_date)='".date('Y-m')."'"
    )->fetchColumn();
} catch(Exception $e){}

$totalExpenses = $totalExpensesOnly + $totalSalariesMonth + $totalAdvancesMonth;
$totalProfit   = $totalRevenue - $totalExpenses;

// ── Cash today ────────────────────────────────────────────────────────────
$cashReceivedToday = 0;
try {
    $cashReceivedToday = (float)$conn->query(
    "SELECT COALESCE(SUM(amount_paid),0)
         FROM fee_payments WHERE payment_date='$today'"
    )->fetchColumn();
} catch(Exception $e){}

$cashSpentTodayExp = 0;
try {
    $cashSpentTodayExp = (float)$conn->query(
        "SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date='$today'"
    )->fetchColumn();
} catch(Exception $e){}

$cashSpentTodaySal = 0;
try {
    $cashSpentTodaySal = (float)$conn->query(
        "SELECT COALESCE(SUM(amount_paid),0) FROM employee_salaries WHERE payment_date='$today'"
    )->fetchColumn();
} catch(Exception $e){}

$cashSpentTodayAdv = 0;
try {
    $cashSpentTodayAdv = (float)$conn->query(
        "SELECT COALESCE(SUM(amount),0) FROM employee_advances WHERE advance_date='$today'"
    )->fetchColumn();
} catch(Exception $e){}

$cashSpentToday = $cashSpentTodayExp + $cashSpentTodaySal + $cashSpentTodayAdv;

// ── Fee Tracker Box 1: Fee NOT paid this month ────────────────────────────
// Logic: active students whose student_id does NOT appear in fee_payments
//        where fee_month=thisMonth AND fee_year=thisYear
// Grace period: only show after day 5
$dayOfMonth  = (int)date('j');
$daysInMonth = (int)date('t');

$box1Students = [];
if ($dayOfMonth > 5) {
    try {
        $stmt = $conn->prepare(
            "SELECT s.id, s.name, s.class_name, s.monthly_fee, s.contact
             FROM students s
             WHERE s.status='active'
               AND s.id NOT IN (
                   SELECT student_id FROM fee_payments
                   WHERE fee_month=? AND fee_year=?
                     AND student_id IS NOT NULL
               )
             ORDER BY s.class_name, s.name"
        );
        $stmt->execute([$thisMonth, $thisYear]);
        $box1Students = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch(Exception $e){}
}

// ── Fee Tracker Box 2: Outstanding dues ───────────────────────────────────
$box2Students = [];
try {
    $stmt = $conn->query(
        "SELECT id, name, class_name, due_amount, contact
         FROM students
         WHERE due_amount > 0 AND status='active'
         ORDER BY due_amount DESC"
    );
    $box2Students = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(Exception $e){}

$totalUnpaidAmt = array_sum(array_column($box1Students, 'monthly_fee'));
$totalDueAmt    = array_sum(array_column($box2Students, 'due_amount'));

// ── Monthly Revenue / Expense / Profit history — LIFETIME (all years on
//    record) for the "Revenue/Expense/Profit Graph" popup (graph view +
//    printable list view, filterable by year, plus an all-years overall
//    summary) ─────────────────────────────────────────────────────────────
$minDates = [];
try { $d = $conn->query("SELECT MIN(payment_date) FROM fee_payments")->fetchColumn();       if ($d) $minDates[] = $d; } catch(Exception $e){}
try { $d = $conn->query("SELECT MIN(expense_date) FROM expenses")->fetchColumn();            if ($d) $minDates[] = $d; } catch(Exception $e){}
try { $d = $conn->query("SELECT MIN(payment_date) FROM employee_salaries")->fetchColumn();    if ($d) $minDates[] = $d; } catch(Exception $e){}
try { $d = $conn->query("SELECT MIN(advance_date) FROM employee_advances")->fetchColumn();    if ($d) $minDates[] = $d; } catch(Exception $e){}

sort($minDates);
$earliestDate = !empty($minDates) ? $minDates[0] : date('Y-m-d');

$cursor  = strtotime(date('Y-m-01', strtotime($earliestDate)));
$endTs   = strtotime(date('Y-m-01'));
if ($cursor > $endTs) { $cursor = $endTs; } // guard against bad/future data

$monthlyHistory = [];
$safetyCap = 0;
while ($cursor <= $endTs && $safetyCap < 600) { // hard cap: 50 years, just a safety net
    $ym  = date('Y-m', $cursor);
    $yr  = (int)date('Y', $cursor);
    $lbl = date('M', $cursor);

    $mRev = 0;
    try {
        $mRev = (float)$conn->query(
            "SELECT COALESCE(SUM(amount_paid),0) FROM fee_payments
             WHERE strftime('%Y-%m', payment_date)='$ym'"
        )->fetchColumn();
    } catch(Exception $e){}

    $mExpOnly = 0;
    try {
        $mExpOnly = (float)$conn->query(
            "SELECT COALESCE(SUM(amount),0) FROM expenses
             WHERE strftime('%Y-%m', expense_date)='$ym'"
        )->fetchColumn();
    } catch(Exception $e){}

    $mSal = 0;
    try {
        $mSal = (float)$conn->query(
            "SELECT COALESCE(SUM(amount_paid),0) FROM employee_salaries
             WHERE strftime('%Y-%m',payment_date)='$ym'"
        )->fetchColumn();
    } catch(Exception $e){}

    $mAdv = 0;
    try {
        $mAdv = (float)$conn->query(
            "SELECT COALESCE(SUM(amount),0) FROM employee_advances
             WHERE strftime('%Y-%m',advance_date)='$ym'"
        )->fetchColumn();
    } catch(Exception $e){}

    $mExp = $mExpOnly + $mSal + $mAdv;

    $monthlyHistory[] = [
        'year'       => $yr,
        'label'      => $lbl,
        'monthLabel' => date('M Y', $cursor),
        'revenue'    => round($mRev, 2),
        'expense'    => round($mExp, 2),
        'profit'     => round($mRev - $mExp, 2),
    ];

    $cursor = strtotime('+1 month', $cursor);
    $safetyCap++;
}
$monthlyHistoryJson = json_encode($monthlyHistory);

$availableYears = array_values(array_unique(array_column($monthlyHistory, 'year')));
rsort($availableYears);
$availableYearsJson = json_encode($availableYears);

$schoolName   = 'SOFTWITT School';
$currentMonth = date('F Y');
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Dashboard — Your School Name</title>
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
.main{flex:1;display:flex;flex-direction:column;height:100vh;overflow:hidden;min-width:0;}
.topbar{height:var(--topbar-h);background:var(--surface);border-bottom:1px solid var(--border);padding:0 24px;display:flex;align-items:center;justify-content:space-between;flex-shrink:0;box-shadow:var(--shadow-sm);z-index:100;}
.topbar-title{font-size:14px;font-weight:700;color:var(--text);}
.topbar-sub{font-size:11px;color:var(--text-3);margin-top:1px;}
.topbar-right{display:flex;align-items:center;gap:8px;}
.clock{font-family:var(--font-mono);font-size:12px;font-weight:600;color:var(--blue);background:var(--blue-dim);padding:4px 10px;border-radius:var(--radius-sm);min-width:105px;text-align:center;}
.theme-pill{display:flex;align-items:center;gap:6px;background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius-sm);padding:5px 10px;cursor:pointer;font-size:11px;font-weight:700;color:var(--text-2);user-select:none;transition:background .15s,border-color .15s;}
.theme-pill:hover{border-color:var(--blue);color:var(--blue);}
.theme-pill-track{width:28px;height:15px;background:var(--border);border-radius:8px;position:relative;transition:background .2s;flex-shrink:0;}
[data-theme="dark"] .theme-pill-track{background:var(--blue);}
.theme-pill-thumb{width:11px;height:11px;background:#fff;border-radius:50%;position:absolute;top:2px;left:2px;transition:transform .2s;box-shadow:0 1px 2px rgba(0,0,0,.2);}
[data-theme="dark"] .theme-pill-thumb{transform:translateX(13px);}
.date-chip{font-size:11px;font-weight:600;color:var(--text-3);padding:4px 9px;border-radius:var(--radius-sm);background:var(--surface-alt);border:1px solid var(--border);white-space:nowrap;}
.topbar-clear-btn{display:inline-flex;align-items:center;gap:5px;padding:5px 11px;border-radius:var(--radius-sm);background:#fee2e2;border:1.5px solid #fecaca;color:#b91c1c;font-size:11px;font-weight:700;cursor:pointer;transition:background .15s,border-color .15s,transform .1s;white-space:nowrap;flex-shrink:0;}
.topbar-clear-btn:hover{background:#fecaca;border-color:#f87171;transform:translateY(-1px);}
.topbar-clear-btn svg{width:12px;height:12px;fill:#b91c1c;flex-shrink:0;}
[data-theme="dark"] .topbar-clear-btn{background:rgba(185,28,28,.18);border-color:rgba(185,28,28,.35);color:#f87171;}
[data-theme="dark"] .topbar-clear-btn svg{fill:#f87171;}
.content{padding:10px 18px 8px;flex:1;min-height:0;overflow:hidden;display:flex;flex-direction:column;gap:8px;}
.sec-head{font-size:10px;font-weight:800;letter-spacing:1.2px;text-transform:uppercase;color:var(--text-3);flex-shrink:0;}
.stat-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;flex-shrink:0;}
.stat-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:11px 13px;display:flex;flex-direction:column;gap:7px;box-shadow:var(--shadow);animation:rise .35s ease both;transition:box-shadow .15s,transform .15s;}
.stat-card:hover{transform:translateY(-1px);box-shadow:0 4px 16px rgba(15,23,42,.1);}
.stat-card:nth-child(2){animation-delay:.05s;}
.stat-card:nth-child(3){animation-delay:.10s;}
.stat-card:nth-child(4){animation-delay:.15s;}
@keyframes rise{from{opacity:0;transform:translateY(10px);}to{opacity:1;transform:translateY(0);}}
.stat-top{display:flex;align-items:center;gap:9px;}
.stat-icon-wrap{width:32px;height:32px;border-radius:7px;display:flex;align-items:center;justify-content:center;flex-shrink:0;}
.stat-icon-wrap svg{width:15px;height:15px;}
.sw-blue{background:var(--blue-dim);} .sw-blue svg{fill:var(--blue);}
.sw-teal{background:var(--teal-dim);} .sw-teal svg{fill:var(--teal);}
.sw-green{background:var(--green-dim);} .sw-green svg{fill:var(--green);}
.sw-amber{background:var(--amber-dim);} .sw-amber svg{fill:var(--amber);}
.sw-red{background:var(--red-dim);} .sw-red svg{fill:var(--red);}
.sw-purple{background:var(--purple-dim);} .sw-purple svg{fill:var(--purple);}
.stat-lbl{font-size:10px;font-weight:700;color:var(--text-3);text-transform:uppercase;letter-spacing:.6px;}
.stat-val{font-size:21px;font-weight:800;color:var(--text);letter-spacing:-.5px;line-height:1;}
.stat-pfx{font-size:11px;font-weight:600;color:var(--text-3);}
.stat-sub-row{display:flex;align-items:center;gap:5px;padding-top:6px;border-top:1px solid var(--border-dim);flex-wrap:wrap;}
.stat-sub-icon{width:15px;height:15px;border-radius:4px;display:flex;align-items:center;justify-content:center;flex-shrink:0;}
.stat-sub-icon svg{width:9px;height:9px;}
.stat-sub-text{font-size:11px;color:var(--text-3);font-weight:600;}
.stat-sub-val{font-size:11px;font-weight:800;color:var(--text-2);}
.exp-breakdown{font-size:10px;color:var(--text-3);display:flex;gap:6px;flex-wrap:wrap;}
.exp-breakdown span{white-space:nowrap;}
.exp-breakdown .eb-exp{color:var(--red);}
.exp-breakdown .eb-sal{color:var(--purple);}
.exp-breakdown .eb-adv{color:var(--amber);}
/* Blurred financial cards */
.blurred-card{position:relative;cursor:pointer;}
.blur-cover{position:absolute;inset:0;border-radius:var(--radius);z-index:5;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:5px;backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);background:rgba(255,255,255,.18);transition:opacity .2s;}
[data-theme="dark"] .blur-cover{background:rgba(10,15,28,.25);}
.blur-cover:hover{background:rgba(255,255,255,.28);}
.blur-lock-icon{width:26px;height:26px;background:var(--surface);border:1.5px solid var(--border);border-radius:50%;display:flex;align-items:center;justify-content:center;box-shadow:var(--shadow-sm);}
.blur-lock-icon svg{width:13px;height:13px;fill:var(--text-3);}
.blur-hint{font-size:9px;font-weight:700;color:var(--text-3);letter-spacing:.5px;}
.blurred-card.unlocked .blur-cover{display:none;}
/* Box grid */
.box-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px;flex:1;min-height:0;overflow:hidden;}
.box-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow);display:flex;flex-direction:column;overflow:hidden;min-height:0;animation:rise .35s .2s ease both;}
.box-head{padding:9px 14px;border-bottom:1px solid var(--border);background:var(--surface-alt);display:flex;align-items:center;justify-content:space-between;flex-shrink:0;}
.box-head-left{display:flex;align-items:center;gap:9px;}
.box-head-icon{width:26px;height:26px;border-radius:6px;display:flex;align-items:center;justify-content:center;}
.box-head-icon svg{width:13px;height:13px;}
.bhi-red{background:var(--red-dim);} .bhi-red svg{fill:var(--red);}
.bhi-amber{background:var(--amber-dim);} .bhi-amber svg{fill:var(--amber);}
.box-head-title{font-size:12px;font-weight:700;color:var(--text);}
.box-head-sub{font-size:10px;color:var(--text-3);margin-top:1px;}
.badge{font-size:11px;font-weight:700;padding:2px 9px;border-radius:20px;}
.badge-red{background:var(--red-dim);color:var(--red);}
.badge-amber{background:var(--amber-dim);color:var(--amber);}
.rcv-info{display:flex;align-items:center;gap:6px;flex-shrink:0;}
.rcv-amt{font-size:11px;font-weight:800;padding:2px 8px;border-radius:5px;white-space:nowrap;}
.rcv-amt-red{background:var(--red-dim);color:var(--red);}
.rcv-amt-amber{background:var(--amber-dim);color:var(--amber);}
.box-table-head{display:grid;grid-template-columns:1fr 90px 44px;background:var(--surface-alt);border-bottom:1px solid var(--border);padding:5px 14px;flex-shrink:0;}
.box-th{font-size:9px;font-weight:800;text-transform:uppercase;letter-spacing:.8px;color:var(--text-3);}
.box-list{flex:1;overflow-y:auto;}
.box-list::-webkit-scrollbar{width:3px;}
.box-list::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}
.list-row{display:flex;align-items:center;padding:7px 14px;gap:9px;border-bottom:1px solid var(--border-dim);transition:background .1s;}
.list-row:last-child{border-bottom:none;}
.list-row:hover{background:var(--surface-alt);}
.list-ava{width:27px;height:27px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:800;flex-shrink:0;}
.ava-red{background:var(--red-dim);color:var(--red);}
.ava-amber{background:var(--amber-dim);color:var(--amber);}
.list-info{flex:1;min-width:0;}
.list-name{font-size:12.5px;font-weight:700;color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.list-meta{font-size:10px;color:var(--text-3);margin-top:1px;}
.list-pill{font-size:11px;font-weight:700;padding:3px 8px;border-radius:5px;white-space:nowrap;flex-shrink:0;}
.pill-red{background:var(--red-dim);color:var(--red);}
.pill-amber{background:var(--amber-dim);color:var(--amber);}
.wa-btn{width:27px;height:27px;border-radius:6px;border:none;background:#dcfce7;cursor:pointer;display:flex;align-items:center;justify-content:center;flex-shrink:0;transition:background .12s;}
.wa-btn:hover{background:#15803d;}
.wa-btn svg{width:14px;height:14px;fill:#15803d;}
.wa-btn:hover svg{fill:#fff;}
.empty{display:flex;flex-direction:column;align-items:center;justify-content:center;padding:28px 20px;gap:6px;color:var(--text-3);}
.empty svg{width:28px;height:28px;fill:var(--border);margin-bottom:3px;}
.empty p{font-size:12px;text-align:center;}
.page-foot{text-align:center;padding:6px 10px;font-size:10px;color:var(--text-3);letter-spacing:1.5px;text-transform:uppercase;border-top:1px solid var(--border);flex-shrink:0;}
/* Password unlock modal */
.modal-overlay{position:fixed;inset:0;background:rgba(10,15,28,.55);z-index:500;display:flex;align-items:center;justify-content:center;opacity:0;pointer-events:none;transition:opacity .2s;}
.modal-overlay.open{opacity:1;pointer-events:all;}
.modal{background:var(--surface);border-radius:10px;box-shadow:0 8px 40px rgba(0,0,0,.25);width:340px;max-width:calc(100vw - 32px);padding:26px;transform:translateY(14px) scale(.98);transition:transform .2s,opacity .2s;opacity:0;text-align:center;}
.modal-overlay.open .modal{transform:none;opacity:1;}
.modal h3{font-size:15px;font-weight:800;color:var(--text);margin-bottom:6px;}
.modal p{font-size:12.5px;color:var(--text-3);margin-bottom:16px;}
.modal-input{width:100%;height:38px;padding:0 12px;border:1.5px solid var(--border);border-radius:var(--radius-sm);font-size:14px;letter-spacing:3px;background:var(--surface-alt);color:var(--text);text-align:center;outline:none;margin-bottom:12px;font-family:var(--font-mono);}
.modal-input:focus{border-color:var(--blue);}
.modal-input.err{border-color:var(--red);animation:shake .3s ease;}
@keyframes shake{0%,100%{transform:translateX(0);}25%{transform:translateX(-6px);}75%{transform:translateX(6px);}}
.modal-err{font-size:11px;color:var(--red);margin-bottom:8px;height:14px;}
.modal-btns{display:flex;gap:8px;justify-content:center;}
.btn{display:inline-flex;align-items:center;gap:6px;padding:7px 16px;border-radius:var(--radius-sm);font-size:12.5px;font-weight:700;cursor:pointer;border:none;transition:all .15s;}
.btn-primary{background:var(--blue);color:#fff;}
.btn-primary:hover{background:#1558d0;}
.btn-danger{background:#b91c1c;color:#fff;}
.btn-danger:hover{background:#991b1b;}
.btn-outline{background:var(--surface-alt);color:var(--text-2);border:1px solid var(--border);}
.btn-outline:hover{border-color:var(--blue);color:var(--blue);}
/* Clear modal */
.clear-modal{width:430px;}
.clear-warning-box{background:#fff1f2;border:1.5px solid #fecdd3;border-radius:8px;padding:12px 14px;margin-bottom:14px;text-align:left;}
[data-theme="dark"] .clear-warning-box{background:rgba(185,28,28,.1);border-color:rgba(185,28,28,.3);}
.clear-warning-title{font-size:11.5px;font-weight:800;color:#b91c1c;display:flex;align-items:center;gap:6px;margin-bottom:7px;}
[data-theme="dark"] .clear-warning-title{color:#f87171;}
.clear-warning-box ul{font-size:11.5px;color:#7f1d1d;padding-left:18px;display:flex;flex-direction:column;gap:3px;line-height:1.6;}
[data-theme="dark"] .clear-warning-box ul{color:#fca5a5;}
.clear-safe-note{font-size:11px;color:#15803d;margin-top:8px;font-weight:700;background:#f0fdf4;border-radius:5px;padding:5px 10px;border:1px solid #bbf7d0;}
[data-theme="dark"] .clear-safe-note{background:rgba(21,128,61,.12);border-color:rgba(21,128,61,.25);color:#86efac;}
.clear-confirm-input{width:100%;height:36px;padding:0 12px;border:1.5px solid var(--border);border-radius:var(--radius-sm);font-size:13px;font-weight:700;letter-spacing:1px;background:var(--surface-alt);color:var(--text);outline:none;margin-bottom:4px;font-family:var(--font-mono);text-align:center;transition:border-color .15s;}
.clear-confirm-input:focus{border-color:#b91c1c;}
.clear-confirm-hint{font-size:11px;color:var(--text-3);margin-bottom:12px;font-style:italic;}
.clear-success-box{background:#f0fdf4;border:1.5px solid #bbf7d0;border-radius:8px;padding:12px;margin-bottom:14px;color:#15803d;font-size:12.5px;font-weight:700;display:none;}
[data-theme="dark"] .clear-success-box{background:rgba(21,128,61,.12);border-color:rgba(21,128,61,.3);color:#86efac;}
#toast{position:fixed;bottom:20px;right:20px;background:var(--text);color:var(--surface);padding:8px 14px;border-radius:var(--radius-sm);font-size:11.5px;font-weight:600;opacity:0;pointer-events:none;transition:opacity .2s;z-index:999;box-shadow:0 4px 12px rgba(0,0,0,.2);}
/* ── Graph trigger button (sits inside the blurred cash card) ── */
.graph-trigger-btn{position:absolute;top:9px;right:11px;z-index:6;display:inline-flex;align-items:center;gap:5px;padding:5px 10px;border-radius:var(--radius-sm);background:var(--blue-dim);border:1px solid rgba(29,110,245,.25);color:var(--blue);font-size:10.5px;font-weight:700;cursor:pointer;transition:background .15s,transform .1s;}
.graph-trigger-btn:hover{background:var(--blue);color:#fff;transform:translateY(-1px);}
.graph-trigger-btn svg{width:12px;height:12px;fill:currentColor;flex-shrink:0;}
/* ── Graph / List modal ── */
.graph-modal{width:820px;max-width:calc(100vw - 32px);text-align:left;padding:20px 22px;}
.graph-modal-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:14px;}
.graph-modal-head h3{margin-bottom:2px;}
.graph-modal-head p{margin-bottom:0;}
.graph-modal-actions{display:flex;align-items:center;gap:6px;flex-shrink:0;}
.view-toggle-btn,.print-btn,.modal-close-btn,.overall-btn{display:inline-flex;align-items:center;gap:5px;padding:6px 12px;border-radius:var(--radius-sm);font-size:11.5px;font-weight:700;cursor:pointer;border:1px solid var(--border);background:var(--surface-alt);color:var(--text-2);transition:background .15s,color .15s,border-color .15s;white-space:nowrap;}
.view-toggle-btn:hover{border-color:var(--blue);color:var(--blue);}
.overall-btn{background:var(--purple-dim);border-color:rgba(124,58,237,.25);color:var(--purple);}
.overall-btn:hover{background:var(--purple);color:#fff;}
.overall-btn.active{background:var(--purple);color:#fff;}
.year-select{padding:6px 10px;border-radius:var(--radius-sm);font-size:11.5px;font-weight:700;border:1px solid var(--border);background:var(--surface-alt);color:var(--text);cursor:pointer;}
.year-select:focus{outline:none;border-color:var(--blue);}
.print-btn{background:var(--green-dim);border-color:rgba(21,128,61,.25);color:var(--green);}
.print-btn:hover{background:var(--green);color:#fff;}
.modal-close-btn{padding:6px 9px;background:var(--red-dim);border-color:rgba(185,28,28,.25);color:var(--red);}
.modal-close-btn:hover{background:var(--red);color:#fff;}
.graph-modal-body{background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius);padding:14px;}
.graph-chart-scroll{width:100%;overflow-x:auto;overflow-y:hidden;}
#graphChartWrap svg{height:340px;display:block;}
.monthly-table{width:100%;border-collapse:collapse;font-size:12.5px;max-height:420px;}
.monthly-table th,.monthly-table td{padding:7px 10px;border-bottom:1px solid var(--border);text-align:left;}
.monthly-table thead th{font-size:10px;text-transform:uppercase;letter-spacing:.6px;color:var(--text-3);background:var(--surface);}
.monthly-table tbody tr:hover{background:var(--surface);}
.monthly-table tfoot td{font-weight:800;background:var(--surface);border-top:2px solid var(--border);color:var(--text);}
#graphListWrap{max-height:420px;overflow-y:auto;}
</style>
</head>
<body>

<aside class="sidebar">
  <div class="sb-brand">
    <div class="sb-brand-row">
      <div class="sb-brand-mark"><svg viewBox="0 0 24 24"><path d="M12 3L1 9l11 6 9-4.91V17h2V9L12 3zM5 13.18v4L12 21l7-3.82v-4L12 17l-7-3.82z"/></svg></div>
      <div><div class="sb-brand-name">Your School<br>Name</div><div class="sb-brand-sub">EduTrack (VERSION 3.0) </div></div>
    </div>
  </div>
  <nav class="sb-nav">
    <div class="sb-group-label">Navigation</div>
    <a href="dashboard.php" class="sb-link active"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M3 13h1v7c0 1.1.9 2 2 2h12a2 2 0 002-2v-7h1a1 1 0 00.71-1.71l-9-9a1 1 0 00-1.41 0l-9 9A1 1 0 003 13z"/></svg><span>Dashboard</span></div><span class="kbd">F1</span></a>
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
    <div><div class="topbar-title">Dashboard</div><div class="topbar-sub">Welcome back, <?= htmlspecialchars($user) ?></div></div>
    <div class="topbar-right">
      <div class="date-chip" id="dateStr"></div>
      <div class="clock" id="clock">--:--:-- --</div>
      <div class="theme-pill" id="themePill">
        <div class="theme-pill-track"><div class="theme-pill-thumb"></div></div>
        <span id="themeLabel">Light</span>
      </div>
      <button class="topbar-clear-btn" onclick="openClearModal()">
        <svg viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>
        Clear All Data
      </button>
    </div>
  </header>

  <div class="content">
    <div class="sec-head"><?= $currentMonth ?> — Overview</div>

    <!-- ── STAT CARDS ── -->
    <div class="stat-grid">

      <!-- Students -->
      <div class="stat-card">
        <div class="stat-top">
          <div class="stat-icon-wrap sw-blue"><svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg></div>
          <div><div class="stat-lbl">Total Students</div><div class="stat-val"><?= number_format($totalStudents) ?></div></div>
        </div>
        <div class="stat-sub-row">
          <div class="stat-sub-icon sw-green"><svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg></div>
          <span class="stat-sub-text">Present Today:</span>
          <span class="stat-sub-val"><?= number_format($totalPresentToday) ?></span>
        </div>
      </div>

      <!-- Employees -->
      <div class="stat-card">
        <div class="stat-top">
          <div class="stat-icon-wrap sw-teal"><svg viewBox="0 0 24 24"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg></div>
          <div><div class="stat-lbl">Total Employees</div><div class="stat-val"><?= number_format($totalEmployees) ?></div></div>
        </div>
        <div class="stat-sub-row">
          <div class="stat-sub-icon sw-green"><svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg></div>
          <span class="stat-sub-text">Present Today:</span>
          <span class="stat-sub-val"><?= number_format($totalEmpPresentToday) ?></span>
        </div>
      </div>

      <!-- Revenue (blurred) -->
      <div class="stat-card blurred-card" id="revenueCard" onclick="requestUnlock(this)">
        <div class="blur-cover" id="revenueCover">
          <div class="blur-lock-icon"><svg viewBox="0 0 24 24"><path d="M18 8h-1V6A5 5 0 007 6v2H6a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V10a2 2 0 00-2-2zm-6 9a2 2 0 110-4 2 2 0 010 4zm3.1-9H8.9V6a3.1 3.1 0 016.2 0v2z"/></svg></div>
          <span class="blur-hint">CLICK TO VIEW</span>
        </div>
        <div class="stat-top">
          <div class="stat-icon-wrap sw-amber"><svg viewBox="0 0 24 24"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg></div>
          <div><div class="stat-lbl">Revenue This Month</div><div class="stat-val"><span class="stat-pfx">Rs </span><?= number_format($totalRevenue) ?></div></div>
        </div>
        <div class="stat-sub-row">
          <div class="stat-sub-icon sw-red"><svg viewBox="0 0 24 24"><path d="M4 6h16v2H4zm2 5h12v2H6zm3 5h6v2H9z"/></svg></div>
          <span class="stat-sub-text">Total Expenses:</span>
          <span class="stat-sub-val" style="color:var(--red)">Rs <?= number_format($totalExpenses) ?></span>
        </div>
        <div class="exp-breakdown">
          <span class="eb-exp">Kharch: Rs <?= number_format($totalExpensesOnly) ?></span>
          <span class="eb-sal">Salaries: Rs <?= number_format($totalSalariesMonth) ?></span>
          <span class="eb-adv">Advances: Rs <?= number_format($totalAdvancesMonth) ?></span>
        </div>
      </div>

      <!-- Profit (blurred) -->
      <div class="stat-card blurred-card" id="profitCard" onclick="requestUnlock(this)">
        <div class="blur-cover" id="profitCover">
          <div class="blur-lock-icon"><svg viewBox="0 0 24 24"><path d="M18 8h-1V6A5 5 0 007 6v2H6a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V10a2 2 0 00-2-2zm-6 9a2 2 0 110-4 2 2 0 010 4zm3.1-9H8.9V6a3.1 3.1 0 016.2 0v2z"/></svg></div>
          <span class="blur-hint">CLICK TO VIEW</span>
        </div>
        <div class="stat-top">
          <div class="stat-icon-wrap <?= $totalProfit >= 0 ? 'sw-green' : 'sw-red' ?>">
            <svg viewBox="0 0 24 24"><?php if($totalProfit>=0): ?><path d="M16 6l2.29 2.29-4.88 4.88-4-4L2 16.59 3.41 18l6-6 4 4 6.3-6.29L22 12V6h-6z"/><?php else: ?><path d="M16 18l2.29-2.29-4.88-4.88-4 4L2 7.41 3.41 6l6 6 4-4 6.3 6.29L22 12v6h-6z"/><?php endif; ?></svg>
          </div>
          <div>
            <div class="stat-lbl">Net Profit</div>
            <div class="stat-val" style="color:<?= $totalProfit>=0?'var(--green)':'var(--red)' ?>">
              <span class="stat-pfx">Rs </span><?= number_format(abs($totalProfit)) ?>
            </div>
          </div>
        </div>
        <div class="stat-sub-row">
          <div class="stat-sub-icon <?= $totalProfit>=0?'sw-green':'sw-red' ?>">
            <svg viewBox="0 0 24 24"><?php if($totalProfit>=0): ?><path d="M16 6l2.29 2.29-4.88 4.88-4-4L2 16.59 3.41 18l6-6 4 4 6.3-6.29L22 12V6h-6z"/><?php else: ?><path d="M16 18l2.29-2.29-4.88-4.88-4 4L2 7.41 3.41 6l6 6 4-4 6.3 6.29L22 12v6h-6z"/><?php endif; ?></svg>
          </div>
          <span class="stat-sub-text"><?= $totalProfit>=0?'Surplus':'Deficit' ?>:</span>
          <span class="stat-sub-val" style="color:<?= $totalProfit>=0?'var(--green)':'var(--red)' ?>">Rs <?= number_format(abs($totalProfit)) ?></span>
        </div>
      </div>

      <!-- Cash today (blurred, full width) -->
      <div class="stat-card blurred-card" id="cashCard" onclick="requestUnlock(this)" style="grid-column:1/5;">
        <div class="blur-cover" id="cashCover">
          <div class="blur-lock-icon"><svg viewBox="0 0 24 24"><path d="M18 8h-1V6A5 5 0 007 6v2H6a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V10a2 2 0 00-2-2zm-6 9a2 2 0 110-4 2 2 0 010 4zm3.1-9H8.9V6a3.1 3.1 0 016.2 0v2z"/></svg></div>
          <span class="blur-hint">CLICK TO VIEW</span>
        </div>
        <button class="graph-trigger-btn" onclick="event.stopPropagation();openGraphModal();">
          <svg viewBox="0 0 24 24"><path d="M5 9h3v11H5zM10.5 5h3v15h-3zM16 13h3v7h-3z"/></svg>
          Revenue/Expense/Profit Graph
        </button>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">
          <div>
            <div class="stat-top">
              <div class="stat-icon-wrap sw-green"><svg viewBox="0 0 24 24"><path d="M20 4H4a2 2 0 00-2 2v12a2 2 0 002 2h16a2 2 0 002-2V6a2 2 0 00-2-2zm0 14H4v-6h16v6zm0-10H4V6h16v2z"/></svg></div>
              <div><div class="stat-lbl">Cash Received Today</div><div class="stat-val" style="color:var(--green)"><span class="stat-pfx">Rs </span><?= number_format($cashReceivedToday) ?></div></div>
            </div>
          </div>
          <div>
            <div class="stat-top">
              <div class="stat-icon-wrap sw-red"><svg viewBox="0 0 24 24"><path d="M4 6h16v2H4zm2 5h12v2H6zm3 5h6v2H9z"/></svg></div>
              <div><div class="stat-lbl">Cash Spent Today</div><div class="stat-val" style="color:var(--red)"><span class="stat-pfx">Rs </span><?= number_format($cashSpentToday) ?></div></div>
            </div>
            <div class="exp-breakdown" style="margin-top:5px;padding-top:5px;border-top:1px solid var(--border-dim);">
              <span class="eb-exp">Exp: Rs <?= number_format($cashSpentTodayExp) ?></span>
              <span class="eb-sal">Sal: Rs <?= number_format($cashSpentTodaySal) ?></span>
              <span class="eb-adv">Adv: Rs <?= number_format($cashSpentTodayAdv) ?></span>
            </div>
          </div>
        </div>
      </div>

    </div><!-- /stat-grid -->

    <div class="sec-head">Fee Tracker</div>

    <div class="box-grid">

      <!-- ── BOX 1: Fee Not Paid This Month ── -->
      <div class="box-card">
        <div class="box-head">
          <div class="box-head-left">
            <div class="box-head-icon bhi-red">
              <svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg>
            </div>
            <div>
              <div class="box-head-title">Fee Not Paid — <?= date('F') ?></div>
              <div class="box-head-sub">Day 6 – <?= $daysInMonth ?> only</div>
            </div>
          </div>
          <div class="rcv-info">
            <?php if (!empty($box1Students)): ?>
              <span class="rcv-amt rcv-amt-red">Rs <?= number_format($totalUnpaidAmt) ?></span>
            <?php endif; ?>
            <span class="badge badge-red"><?= count($box1Students) ?> students</span>
          </div>
        </div>

        <?php if (!empty($box1Students)): ?>
        <div class="box-table-head">
          <div class="box-th">Student</div>
          <div class="box-th">Fee</div>
          <div class="box-th">WA</div>
        </div>
        <?php endif; ?>

        <div class="box-list">
          <?php if (empty($box1Students)): ?>
            <div class="empty">
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg>
              <p><?= $dayOfMonth <= 5
                  ? 'Grace period active — list appears after day 5.'
                  : 'Sab fees jama ho gayi is maah.' ?></p>
            </div>
          <?php else: ?>
            <?php foreach ($box1Students as $s):
              $phone = preg_replace('/[^0-9]/', '', $s['contact'] ?? '');
              if (strlen($phone) === 11 && $phone[0] === '0') $phone = '92' . substr($phone, 1);
              $msg = urlencode(
                "Assalam o Alaikum,\n\nYeh message (YOUR SCHOOL NAME) ki taraf se hai.\n\n"
                . "*{$s['name']}* ka is maah ({$currentMonth}) ka fee Rs "
                . number_format($s['monthly_fee'])
                . " abhi tak jama nahi hua.\n\nBrahkaraam jald az jald fee jama karwayein.\n\nShukriya.\n(YOUR SCHOOL NAME) Management"
              );
              $waLink = $phone ? "https://wa.me/{$phone}?text={$msg}" : '';
            ?>
            <div class="list-row">
              <div class="list-ava ava-red"><?= strtoupper(mb_substr($s['name'],0,1)) ?></div>
              <div class="list-info">
                <div class="list-name"><?= htmlspecialchars($s['name']) ?></div>
                <div class="list-meta">Class <?= htmlspecialchars($s['class_name'] ?? '—') ?></div>
              </div>
              <div class="list-pill pill-red">Rs <?= number_format($s['monthly_fee']) ?></div>
              <?php if ($waLink): ?>
                <a href="<?= $waLink ?>" target="_blank" class="wa-btn" onclick="event.stopPropagation()">
                  <svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg>
                </a>
              <?php else: ?>
                <div class="wa-btn" style="opacity:.3;cursor:default;">
                  <svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg>
                </div>
              <?php endif; ?>
            </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>

      <!-- ── BOX 2: Outstanding Dues ── -->
      <div class="box-card">
        <div class="box-head">
          <div class="box-head-left">
            <div class="box-head-icon bhi-amber">
              <svg viewBox="0 0 24 24"><path d="M20 4H4a2 2 0 00-2 2v12a2 2 0 002 2h16a2 2 0 002-2V6a2 2 0 00-2-2zm0 14H4v-6h16v6zm0-10H4V6h16v2z"/></svg>
            </div>
            <div>
              <div class="box-head-title">Outstanding Dues</div>
              <div class="box-head-sub">Pending balance students</div>
            </div>
          </div>
          <div class="rcv-info">
            <?php if (!empty($box2Students)): ?>
              <span class="rcv-amt rcv-amt-amber">Rs <?= number_format($totalDueAmt) ?></span>
            <?php endif; ?>
            <span class="badge badge-amber"><?= count($box2Students) ?> students</span>
          </div>
        </div>

        <?php if (!empty($box2Students)): ?>
        <div class="box-table-head">
          <div class="box-th">Student</div>
          <div class="box-th">Due</div>
          <div class="box-th">WA</div>
        </div>
        <?php endif; ?>

        <div class="box-list">
          <?php if (empty($box2Students)): ?>
            <div class="empty">
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg>
              <p>Koi outstanding due nahi.</p>
            </div>
          <?php else: ?>
            <?php foreach ($box2Students as $s):
              $phone = preg_replace('/[^0-9]/', '', $s['contact'] ?? '');
              if (strlen($phone) === 11 && $phone[0] === '0') $phone = '92' . substr($phone, 1);
              $msg = urlencode(
                "Assalam o Alaikum,\n\nYeh message (YOUR SCHOOL NAME) ki taraf se hai.\n\n"
                . "*{$s['name']}* par Rs "
                . number_format($s['due_amount'])
                . " ka outstanding due baqi hai.\n\nBrahkaraam jald az jald yeh raqam jama karwayein.\n\nShukriya.\n(YOUR SCHOOL NAME) Management"
              );
              $waLink = $phone ? "https://wa.me/{$phone}?text={$msg}" : '';
            ?>
            <div class="list-row">
              <div class="list-ava ava-amber"><?= strtoupper(mb_substr($s['name'],0,1)) ?></div>
              <div class="list-info">
                <div class="list-name"><?= htmlspecialchars($s['name']) ?></div>
                <div class="list-meta">Class <?= htmlspecialchars($s['class_name'] ?? '—') ?></div>
              </div>
              <div class="list-pill pill-amber">Rs <?= number_format($s['due_amount']) ?></div>
              <?php if ($waLink): ?>
                <a href="<?= $waLink ?>" target="_blank" class="wa-btn" onclick="event.stopPropagation()">
                  <svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg>
                </a>
              <?php else: ?>
                <div class="wa-btn" style="opacity:.3;cursor:default;">
                  <svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg>
                </div>
              <?php endif; ?>
            </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>

    </div><!-- /box-grid -->

    <div class="page-foot">Your School Name &nbsp;&middot;&nbsp; <b>SOFTWITT</b> (<i>SALMAN ENGINEER</i>) &nbsp;&middot;&nbsp; <?= date('Y') ?></div>
  </div>
</div>

<!-- ── PASSWORD UNLOCK MODAL ── -->
<div class="modal-overlay" id="pwModal">
  <div class="modal">
    <h3>&#128274; Protected Content</h3>
    <p>Password enter karein dekhne ke liye</p>
    <input type="password" class="modal-input" id="pwInput" placeholder="••••••" maxlength="10" autocomplete="off">
    <div class="modal-err" id="pwErr"></div>
    <div class="modal-btns">
      <button class="btn btn-outline" onclick="closeModal()">Cancel</button>
      <button class="btn btn-primary" onclick="checkPassword()">Unlock</button>
    </div>
  </div>
</div>

<!-- ── CLEAR ALL DATA MODAL ── -->
<div class="modal-overlay" id="clearModal">
  <div class="modal clear-modal">
    <div style="width:46px;height:46px;background:#fee2e2;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 12px;">
      <svg style="width:22px;height:22px;fill:#b91c1c;" viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>
    </div>
    <h3 style="color:#b91c1c;">&#9888; Clear All Data</h3>
    <p>Yeh action <strong>undo nahi ho sakti</strong>. Tamam school data permanently delete ho jayega.</p>
    <div class="clear-warning-box">
      <div class="clear-warning-title">
        <svg viewBox="0 0 24 24" style="width:13px;height:13px;fill:#b91c1c;flex-shrink:0;"><path d="M12 2L1 21h22L12 2zm0 3.5L20.5 19h-17L12 5.5zM11 10v4h2v-4h-2zm0 6v2h2v-2h-2z"/></svg>
        Yeh tamam data delete ho jayega:
      </div>
      <ul>
        <li>Students aur unka poora record</li>
        <li>Employees</li>
        <li>Fee Payments, Receipts aur Outstanding Dues</li>
        <li>Class Extra Dues (Preset Charges)</li>
        <li>Employee Salaries &amp; Advances</li>
        <li>Attendance Records</li>
        <li>Expenses</li>
        <li>Results aur Polio Records</li>
        <li>Past Students &amp; Past Employees</li>
      </ul>
      <div class="clear-safe-note">&#10003; Users, Classes aur Sections mehfooz rahenge</div>
    </div>
    <div class="clear-success-box" id="clearSuccessBox">&#10003; Tamam data saaf ho gaya! Page reload ho raha hai...</div>
    <div id="clearFormArea">
      <input type="text" class="clear-confirm-input" id="clearConfirmInput"
             placeholder="DELETE ALL DATA" maxlength="20" autocomplete="off"
             oninput="validateClearInput()">
      <div class="clear-confirm-hint">Upar wala text bilkul waise type karein: <strong>DELETE ALL DATA</strong></div>
      <div class="modal-err" id="clearErr"></div>
      <div class="modal-btns">
        <button class="btn btn-outline" onclick="closeClearModal()">Ruk Jao</button>
        <button class="btn btn-danger" id="clearSubmitBtn" onclick="submitClear()"
                disabled style="opacity:.45;cursor:not-allowed;">
          <svg style="width:13px;height:13px;fill:#fff;" viewBox="0 0 24 24">
            <path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/>
          </svg>
          Haan, Delete Karo
        </button>
      </div>
    </div>
  </div>
</div>

<!-- ── REVENUE/EXPENSE/PROFIT GRAPH MODAL ── -->
<div class="modal-overlay" id="graphModal">
  <div class="modal graph-modal">
    <div class="graph-modal-head">
      <div>
        <h3>📊 Revenue / Expense / Profit</h3>
        <p>Your School Name — Lifetime Trend (All Years)</p>
      </div>
      <div class="graph-modal-actions">
        <select class="year-select" id="yearSelect" onchange="renderMonthlyList()" style="display:none;"></select>
        <button class="overall-btn" id="overallStatsBtn" onclick="toggleOverallStats()" style="display:none;">🧮 Overall Stats</button>
        <button class="view-toggle-btn" id="viewToggleBtn" onclick="toggleGraphView()">☰ List</button>
        <button class="print-btn" id="printListBtn" onclick="printMonthlyList()" style="display:none;">🖨 Print</button>
        <button class="modal-close-btn" onclick="closeGraphModal()">✕</button>
      </div>
    </div>
    <div class="graph-modal-body">
      <div id="graphChartWrap" class="graph-chart-scroll">
        <svg id="graphSvg" xmlns="http://www.w3.org/2000/svg"></svg>
      </div>
      <div id="graphListWrap" style="display:none;">
        <table class="monthly-table" id="monthlyTable">
          <thead><tr><th id="monthlyTableHeadCol">Month</th><th>Revenue (Rs)</th><th>Expense (Rs)</th><th>Profit (Rs)</th></tr></thead>
          <tbody id="monthlyTableBody"></tbody>
          <tfoot><tr id="monthlyTotalsRow"></tr></tfoot>
        </table>
      </div>
    </div>
  </div>
</div>

<div id="toast"></div>

<script>
const MONTHLY_HISTORY  = <?= $monthlyHistoryJson ?>;
const AVAILABLE_YEARS  = <?= $availableYearsJson ?>;
let graphListMode = false;
let overallMode   = false;

function populateYearSelect(){
  const sel=document.getElementById('yearSelect');
  if(sel.dataset.filled==='1')return;
  sel.innerHTML = AVAILABLE_YEARS.map(y=>`<option value="${y}">${y}</option>`).join('');
  if(AVAILABLE_YEARS.length) sel.value = AVAILABLE_YEARS[0]; // most recent year by default
  sel.dataset.filled='1';
}

function openGraphModal(){
  if(!unlockSession){ requestUnlock(); return; }
  graphListMode = false;
  overallMode   = false;
  populateYearSelect();
  document.getElementById('graphChartWrap').style.display='block';
  document.getElementById('graphListWrap').style.display='none';
  document.getElementById('viewToggleBtn').textContent='☰ List';
  document.getElementById('printListBtn').style.display='none';
  document.getElementById('yearSelect').style.display='none';
  document.getElementById('overallStatsBtn').style.display='none';
  document.getElementById('overallStatsBtn').classList.remove('active');
  document.getElementById('graphModal').classList.add('open');
  renderGraphChart();
}
function closeGraphModal(){document.getElementById('graphModal').classList.remove('open');}

function toggleGraphView(){
  graphListMode = !graphListMode;
  if(graphListMode){
    populateYearSelect();
    renderMonthlyList();
    document.getElementById('graphChartWrap').style.display='none';
    document.getElementById('graphListWrap').style.display='block';
    document.getElementById('viewToggleBtn').textContent='📊 Graph';
    document.getElementById('printListBtn').style.display='inline-flex';
    document.getElementById('yearSelect').style.display=overallMode?'none':'inline-block';
    document.getElementById('overallStatsBtn').style.display='inline-flex';
  } else {
    document.getElementById('graphChartWrap').style.display='block';
    document.getElementById('graphListWrap').style.display='none';
    document.getElementById('viewToggleBtn').textContent='☰ List';
    document.getElementById('printListBtn').style.display='none';
    document.getElementById('yearSelect').style.display='none';
    document.getElementById('overallStatsBtn').style.display='none';
  }
}

function toggleOverallStats(){
  overallMode = !overallMode;
  const btn=document.getElementById('overallStatsBtn');
  const sel=document.getElementById('yearSelect');
  if(overallMode){
    btn.classList.add('active');
    btn.textContent='📅 Yearly View';
    sel.style.display='none';
  } else {
    btn.classList.remove('active');
    btn.textContent='🧮 Overall Stats';
    sel.style.display='inline-block';
  }
  renderMonthlyList();
}

function renderGraphChart(){
  const svg=document.getElementById('graphSvg');
  const data=MONTHLY_HISTORY;
  const n=data.length || 1;
  const H=340,padL=55,padR=15,padT=26,padB=42;
  const groupW=36;
  const W=Math.max(800, padL+padR+n*groupW);
  svg.setAttribute('viewBox',`0 0 ${W} ${H}`);
  svg.style.width=W+'px';

  let maxVal=1;
  data.forEach(d=>{maxVal=Math.max(maxVal,Math.abs(d.revenue),Math.abs(d.expense),Math.abs(d.profit));});
  maxVal=maxVal*1.15;
  const chartW=W-padL-padR, chartH=H-padT-padB;
  const barW=Math.max(4,Math.min(14,groupW/5));
  let s='';

  s+=`<line x1="${padL}" y1="${padT}" x2="${padL}" y2="${padT+chartH}" stroke="#cbd5e1" stroke-width="1"/>`;
  s+=`<line x1="${padL}" y1="${padT+chartH}" x2="${W-padR}" y2="${padT+chartH}" stroke="#cbd5e1" stroke-width="1"/>`;

  for(let g=0;g<=4;g++){
    const val=maxVal*g/4;
    const y=padT+chartH-(chartH*g/4);
    s+=`<line x1="${padL}" y1="${y}" x2="${W-padR}" y2="${y}" stroke="#e2e8f0" stroke-width="1" stroke-dasharray="3,3"/>`;
    s+=`<text x="${padL-6}" y="${y+3}" font-size="8.5" fill="#94a3b8" text-anchor="end">${Math.round(val).toLocaleString()}</text>`;
  }

  data.forEach((d,i)=>{
    const gx=padL+i*groupW+groupW/2;
    const revH=(d.revenue/maxVal)*chartH;
    const expH=(d.expense/maxVal)*chartH;
    const profH=(Math.abs(d.profit)/maxVal)*chartH;
    const profColor = d.profit>=0 ? '#15803d' : '#b91c1c';

    s+=`<rect x="${gx-barW*1.5}" y="${padT+chartH-revH}" width="${barW}" height="${Math.max(0,revH)}" fill="#1d6ef5" rx="2"/>`;
    s+=`<rect x="${gx-barW/2}" y="${padT+chartH-expH}" width="${barW}" height="${Math.max(0,expH)}" fill="#b45309" rx="2"/>`;
    s+=`<rect x="${gx+barW/2}" y="${padT+chartH-profH}" width="${barW}" height="${Math.max(0,profH)}" fill="${profColor}" rx="2"/>`;

    s+=`<text x="${gx}" y="${padT+chartH+16}" font-size="8.5" fill="#64748b" text-anchor="middle">${d.label}</text>`;
    if(i===0 || d.year!==data[i-1].year){
      s+=`<text x="${gx}" y="${padT+chartH+27}" font-size="8" font-weight="700" fill="#334155" text-anchor="middle">${d.year}</text>`;
    }
  });

  s+=`<rect x="${padL}" y="4" width="9" height="9" fill="#1d6ef5" rx="2"/><text x="${padL+13}" y="12" font-size="9" fill="#334155">Revenue</text>`;
  s+=`<rect x="${padL+80}" y="4" width="9" height="9" fill="#b45309" rx="2"/><text x="${padL+93}" y="12" font-size="9" fill="#334155">Expense</text>`;
  s+=`<rect x="${padL+160}" y="4" width="9" height="9" fill="#15803d" rx="2"/><text x="${padL+173}" y="12" font-size="9" fill="#334155">Profit</text>`;

  svg.innerHTML=s;
}

function renderMonthlyList(){
  if(overallMode){ renderOverallStatsList(); return; }

  const sel=document.getElementById('yearSelect');
  const year=sel.value || (AVAILABLE_YEARS[0]||'');
  document.getElementById('monthlyTableHeadCol').textContent='Month';

  const data=MONTHLY_HISTORY.filter(d=>String(d.year)===String(year));
  const tbody=document.getElementById('monthlyTableBody');
  let rows='';
  let totalRev=0,totalExp=0,totalProfit=0;
  data.forEach(d=>{
    totalRev+=d.revenue; totalExp+=d.expense; totalProfit+=d.profit;
    const profColor = d.profit>=0?'var(--green)':'var(--red)';
    rows+=`<tr><td>${d.label} ${d.year}</td><td>Rs ${d.revenue.toLocaleString()}</td><td>Rs ${d.expense.toLocaleString()}</td><td style="color:${profColor};font-weight:700;">Rs ${d.profit.toLocaleString()}</td></tr>`;
  });
  tbody.innerHTML = rows || `<tr><td colspan="4" style="text-align:center;color:var(--text-3);">Is saal ka data mojood nahi.</td></tr>`;

  const totalsRow=document.getElementById('monthlyTotalsRow');
  const tProfColor=totalProfit>=0?'var(--green)':'var(--red)';
  totalsRow.innerHTML=`<td>Year Total (${year})</td><td>Rs ${totalRev.toLocaleString()}</td><td>Rs ${totalExp.toLocaleString()}</td><td style="color:${tProfColor};">Rs ${totalProfit.toLocaleString()}</td>`;
}

function renderOverallStatsList(){
  document.getElementById('monthlyTableHeadCol').textContent='Year';

  const grouped={};
  MONTHLY_HISTORY.forEach(d=>{
    if(!grouped[d.year]) grouped[d.year]={revenue:0,expense:0,profit:0};
    grouped[d.year].revenue+=d.revenue;
    grouped[d.year].expense+=d.expense;
    grouped[d.year].profit +=d.profit;
  });
  const years=Object.keys(grouped).sort((a,b)=>b-a);

  let rows='';
  let gRev=0,gExp=0,gProf=0;
  years.forEach(y=>{
    const v=grouped[y];
    gRev+=v.revenue; gExp+=v.expense; gProf+=v.profit;
    const c=v.profit>=0?'var(--green)':'var(--red)';
    rows+=`<tr><td>${y}</td><td>Rs ${v.revenue.toLocaleString()}</td><td>Rs ${v.expense.toLocaleString()}</td><td style="color:${c};font-weight:700;">Rs ${v.profit.toLocaleString()}</td></tr>`;
  });
  document.getElementById('monthlyTableBody').innerHTML = rows || `<tr><td colspan="4" style="text-align:center;color:var(--text-3);">Koi data mojood nahi.</td></tr>`;

  const gc=gProf>=0?'var(--green)':'var(--red)';
  document.getElementById('monthlyTotalsRow').innerHTML=`<td>Grand Total (All Years)</td><td>Rs ${gRev.toLocaleString()}</td><td>Rs ${gExp.toLocaleString()}</td><td style="color:${gc};">Rs ${gProf.toLocaleString()}</td>`;
}

function printMonthlyList(){
  const tableHtml=document.getElementById('monthlyTable').outerHTML;
  const subtitle = overallMode
    ? 'Overall Stats &middot; All Years'
    : `Year: ${document.getElementById('yearSelect').value}`;
  const w=window.open('','_blank');
  w.document.open();
  w.document.write(`<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Revenue / Expense / Profit Report</title>
  <style>
    @page{ size:A4; margin:14mm; }
    *{ box-sizing:border-box; }
    html,body{ margin:0; padding:0; }
    body{ font-family:'Segoe UI',Arial,sans-serif; color:#0f172a; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
    .print-wrap{ padding:0; }
    h2{ margin:0 0 4px; font-size:18px; }
    p.meta{ color:#64748b; margin:0 0 16px; font-size:11px; }
    table{ width:100%; border-collapse:collapse; font-size:12.5px; table-layout:fixed; }
    th,td{ border:1px solid #cbd5e1; padding:6px 10px; text-align:left; word-wrap:break-word; }
    thead th{ background:#f1f5f9; }
    tfoot td{ font-weight:800; background:#f8fafc; }
    tr{ page-break-inside:avoid; }
    @media print{
      .print-wrap{ margin:0; }
    }
  </style></head><body>
  <div class="print-wrap">
    <h2>Your School Name — Revenue / Expense / Profit Report</h2>
    <p class="meta">${subtitle} &middot; Generated ${new Date().toLocaleString()}</p>
    ${tableHtml}
  </div>
  </body></html>`);
  w.document.close();

  // Wait for the new window's own load event (not an arbitrary timer) so the
  // table is fully laid out before the print dialog opens — this avoids the
  // "starts from the middle / shifted" bug caused by printing mid-render.
  const triggerPrint = () => {
    w.focus();
    w.print();
  };
  if (w.document.readyState === 'complete') {
    setTimeout(triggerPrint, 50);
  } else {
    w.addEventListener('load', () => setTimeout(triggerPrint, 50));
  }
}

document.getElementById('graphModal').addEventListener('click',e=>{if(e.target===document.getElementById('graphModal'))closeGraphModal();});

/* ── Clock & date ── */
const DAYS=['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
const MONTHS=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
function pad(n){return String(n).padStart(2,'0');}
function tick(){
  const n=new Date();
  let h=n.getHours(),m=n.getMinutes(),s=n.getSeconds();
  const ap=h>=12?'PM':'AM'; h=h%12||12;
  document.getElementById('clock').textContent=`${pad(h)}:${pad(m)}:${pad(s)} ${ap}`;
  document.getElementById('dateStr').textContent=`${DAYS[n.getDay()]}, ${n.getDate()} ${MONTHS[n.getMonth()]} ${n.getFullYear()}`;
}
tick(); setInterval(tick,1000);

/* ── Theme ── */
const html=document.documentElement,pill=document.getElementById('themePill'),lbl=document.getElementById('themeLabel');
const saved=(()=>{try{return localStorage.getItem('vss-theme');}catch(e){return null;}})();
setTheme(saved||'light');
pill.addEventListener('click',()=>setTheme(html.dataset.theme==='light'?'dark':'light'));
function setTheme(t){html.dataset.theme=t;lbl.textContent=t==='dark'?'Dark':'Light';try{localStorage.setItem('vss-theme',t);}catch(e){}}

/* ── Toast ── */
let toastT;
function toast(msg){
  const el=document.getElementById('toast');
  el.textContent=msg;el.style.opacity=1;
  clearTimeout(toastT);toastT=setTimeout(()=>el.style.opacity=0,2500);
}

/* ── Blur / unlock ── */
const UNLOCK_PW='242427';
let unlockSession=false;
const blurCards=['revenueCard','profitCard','cashCard'];

function applyBlurState(){
  blurCards.forEach(id=>{
    const card=document.getElementById(id);if(!card)return;
    if(unlockSession){card.classList.add('unlocked');card.style.cursor='default';}
    else{card.classList.remove('unlocked');card.style.cursor='pointer';}
  });
}
function requestUnlock(card){
  if(unlockSession)return;
  document.getElementById('pwInput').value='';
  document.getElementById('pwErr').textContent='';
  document.getElementById('pwModal').classList.add('open');
  setTimeout(()=>document.getElementById('pwInput').focus(),100);
}
function closeModal(){document.getElementById('pwModal').classList.remove('open');}
function checkPassword(){
  const val=document.getElementById('pwInput').value;
  if(val===UNLOCK_PW){
    unlockSession=true;applyBlurState();closeModal();toast('Unlock ho gaya!');
  } else {
    const inp=document.getElementById('pwInput');
    inp.classList.add('err');
    document.getElementById('pwErr').textContent='Galat password. Dobara koshish karein.';
    setTimeout(()=>inp.classList.remove('err'),400);
    inp.value='';inp.focus();
  }
}
document.getElementById('pwInput').addEventListener('keydown',e=>{if(e.key==='Enter')checkPassword();});
document.getElementById('pwModal').addEventListener('click',e=>{if(e.target===document.getElementById('pwModal'))closeModal();});
applyBlurState();

/* ── Clear all data modal ── */
function openClearModal(){
  document.getElementById('clearConfirmInput').value='';
  document.getElementById('clearErr').textContent='';
  document.getElementById('clearSuccessBox').style.display='none';
  document.getElementById('clearFormArea').style.display='block';
  const btn=document.getElementById('clearSubmitBtn');
  btn.disabled=true;btn.style.opacity='.45';btn.style.cursor='not-allowed';
  document.getElementById('clearModal').classList.add('open');
  setTimeout(()=>document.getElementById('clearConfirmInput').focus(),150);
}
function closeClearModal(){document.getElementById('clearModal').classList.remove('open');}
function validateClearInput(){
  const val=document.getElementById('clearConfirmInput').value;
  const btn=document.getElementById('clearSubmitBtn');
  if(val==='DELETE ALL DATA'){btn.disabled=false;btn.style.opacity='1';btn.style.cursor='pointer';}
  else{btn.disabled=true;btn.style.opacity='.45';btn.style.cursor='not-allowed';}
  document.getElementById('clearErr').textContent='';
}
async function submitClear(){
  const val=document.getElementById('clearConfirmInput').value;
  if(val!=='DELETE ALL DATA'){document.getElementById('clearErr').textContent='Confirmation text galat hai.';return;}
  const btn=document.getElementById('clearSubmitBtn');
  btn.disabled=true;btn.innerHTML='Delete ho raha hai...';
  try{
    const res=await fetch('clear_data.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({confirm:'DELETE ALL DATA'})});
    const data=await res.json();
    if(data.success){
      document.getElementById('clearFormArea').style.display='none';
      document.getElementById('clearSuccessBox').style.display='block';
      setTimeout(()=>window.location.reload(),2000);
    } else {
      document.getElementById('clearErr').textContent=data.message||'Kuch ghalat hua.';
      btn.disabled=false;btn.innerHTML='Haan, Delete Karo';btn.style.opacity='1';btn.style.cursor='pointer';
    }
  } catch(err){
    document.getElementById('clearErr').textContent='Server se connection nahi hua.';
    btn.disabled=false;btn.innerHTML='Haan, Delete Karo';btn.style.opacity='1';btn.style.cursor='pointer';
  }
}
document.getElementById('clearModal').addEventListener('click',e=>{if(e.target===document.getElementById('clearModal'))closeClearModal();});
document.getElementById('clearConfirmInput').addEventListener('keydown',e=>{
  if(e.key==='Enter'&&!document.getElementById('clearSubmitBtn').disabled)submitClear();
  if(e.key==='Escape')closeClearModal();
});

/* ── Keyboard shortcuts ── */
const shortcuts={F1:'dashboard.php',F2:'student.php',F3:'employee.php',F4:'fee.php',F5:'polio.php',F6:'record.php',F7:'attendance.php',F8:'results.php',F9:'expenses.php',F10:'change.php',F11:'logout.php'};
document.addEventListener('keydown',e=>{
  if(['INPUT','TEXTAREA','SELECT'].includes(document.activeElement.tagName))return;
  if(e.key==='Escape'){closeModal();closeClearModal();closeGraphModal();return;}
  if(shortcuts[e.key]){e.preventDefault();window.location.href=shortcuts[e.key];}
});
</script>
</body>
</html>