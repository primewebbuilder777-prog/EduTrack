<?php
// expenses.php — All-in-one (no separate ajax file needed)
require_once __DIR__ . '/logic/license.php';
lic_gate();
require_once(__DIR__ . '/logic/connection.php');
session_start();

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$user     = $_SESSION['fullname'] ?? 'Admin';
$initials = strtoupper(mb_substr($user, 0, 2));
$today    = date('Y-m-d');
$thisMonth= date('Y-m');

// ── Ensure all tables & columns exist ────────────────────────────────────
try {
    // attendance entity_type
    $attCols = array_column($conn->query("PRAGMA table_info(attendance)")->fetchAll(PDO::FETCH_ASSOC),'name');
    if (!in_array('entity_type',$attCols)) $conn->exec("ALTER TABLE attendance ADD COLUMN entity_type TEXT DEFAULT 'student'");

    // expenses columns
    $expCols = array_column($conn->query("PRAGMA table_info(expenses)")->fetchAll(PDO::FETCH_ASSOC),'name');
    $expNeeded = [
        'category'      => 'TEXT',
        'notes'         => 'TEXT',
        'receipt_image' => 'TEXT',
        'discount'      => 'REAL DEFAULT 0.0',
        'amount_paid'   => 'REAL DEFAULT 0.0',
        'expense_date'  => "TEXT DEFAULT (date('now'))",
        'amount'        => 'REAL DEFAULT 0.0',
    ];
    foreach ($expNeeded as $col => $type) {
        if (!in_array($col,$expCols)) $conn->exec("ALTER TABLE expenses ADD COLUMN $col $type");
    }

    // employee_advances
    $conn->exec("CREATE TABLE IF NOT EXISTS employee_advances (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        employee_id  INTEGER NOT NULL,
        amount       REAL    DEFAULT 0.0,
        advance_date TEXT    DEFAULT (date('now')),
        notes        TEXT,
        status       TEXT    DEFAULT 'pending',
        created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    // employee_salaries
    $conn->exec("CREATE TABLE IF NOT EXISTS employee_salaries (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        employee_id      INTEGER NOT NULL,
        salary_month     TEXT    NOT NULL,
        base_pay         REAL    DEFAULT 0.0,
        advance_deducted REAL    DEFAULT 0.0,
        bonus            REAL    DEFAULT 0.0,
        amount_paid      REAL    DEFAULT 0.0,
        payment_date     TEXT    DEFAULT (date('now')),
        notes            TEXT,
        created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
} catch(Exception $e){}

// uploads folder
$uploadDir = __DIR__ . '/uploads/receipts/';
if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);

// ════════════════════════════════════════════════════════════════════════
// AJAX / POST HANDLERS
// ════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');

    // ── Add Expense ──────────────────────────────────────────────────────
    if ($_POST['action']==='add_expense') {
        $title    = trim($_POST['title'] ?? '');
        $amount   = (float)($_POST['amount'] ?? 0);
        $discount = (float)($_POST['discount'] ?? 0);
        $amtPaid  = (float)($_POST['amount_paid'] ?? $amount);
        $category = trim($_POST['category'] ?? '');
        $notes    = trim($_POST['notes'] ?? '');
        $expDate  = trim($_POST['expense_date'] ?? $today);
        $rcptImg  = null;

        if (!empty($_FILES['receipt_image']['name'])) {
            $ext = strtolower(pathinfo($_FILES['receipt_image']['name'], PATHINFO_EXTENSION));
            if (in_array($ext,['jpg','jpeg','png','gif','webp'])) {
                $fname = 'rcpt_'.time().'_'.rand(1000,9999).'.'.$ext;
                if (move_uploaded_file($_FILES['receipt_image']['tmp_name'], $uploadDir.$fname))
                    $rcptImg = $fname;
            }
        }
        if (!$title) { echo json_encode(['success'=>false,'message'=>'Expense ka naam zaroori hai.']); exit; }
        try {
            $conn->prepare("INSERT INTO expenses (title,amount,discount,amount_paid,category,notes,receipt_image,expense_date) VALUES (?,?,?,?,?,?,?,?)")
                 ->execute([$title,$amount,$discount,$amtPaid?:$amount,$category,$notes,$rcptImg,$expDate]);
            echo json_encode(['success'=>true,'id'=>$conn->lastInsertId()]);
        } catch(Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        exit;
    }

    // ── Delete Expense ───────────────────────────────────────────────────
    if ($_POST['action']==='delete_expense') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $row = $conn->prepare("SELECT receipt_image FROM expenses WHERE id=?");
            $row->execute([$id]);
            $r = $row->fetch(PDO::FETCH_ASSOC);
            if ($r && $r['receipt_image'] && file_exists($uploadDir.$r['receipt_image']))
                @unlink($uploadDir.$r['receipt_image']);
            $conn->prepare("DELETE FROM expenses WHERE id=?")->execute([$id]);
            echo json_encode(['success'=>true]);
        } catch(Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        exit;
    }

    // ── Clear Records ────────────────────────────────────────────────────
    if ($_POST['action']==='clear_records') {
        $clearType = trim($_POST['clear_type'] ?? 'expenses'); // expenses | salary | advances | all
        $period    = trim($_POST['period'] ?? 'today');
        $fromD     = trim($_POST['from_date'] ?? $today);
        $toD       = trim($_POST['to_date']   ?? $today);

        // Build date condition
        if ($period==='today')     { $fromD=$today; $toD=$today; }
        elseif ($period==='week')  { $fromD=date('Y-m-d',strtotime('monday this week')); $toD=$today; }
        elseif ($period==='month') { $fromD=date('Y-m-01'); $toD=date('Y-m-t'); }
        elseif ($period==='year')  { $fromD=date('Y-01-01'); $toD=date('Y-12-31'); }
        // else 'custom' uses fromD/toD as-is

        $deleted = 0;
        try {
            if ($clearType==='expenses' || $clearType==='all') {
                // Also delete receipt images
                $imgs = $conn->prepare("SELECT receipt_image FROM expenses WHERE expense_date BETWEEN ? AND ? AND receipt_image IS NOT NULL");
                $imgs->execute([$fromD,$toD]);
                foreach ($imgs->fetchAll(PDO::FETCH_COLUMN) as $img)
                    if ($img && file_exists($uploadDir.$img)) @unlink($uploadDir.$img);

                $d = $conn->prepare("DELETE FROM expenses WHERE expense_date BETWEEN ? AND ?");
                $d->execute([$fromD,$toD]); $deleted += $d->rowCount();
            }
            if ($clearType==='salary' || $clearType==='all') {
                $d = $conn->prepare("DELETE FROM employee_salaries WHERE payment_date BETWEEN ? AND ?");
                $d->execute([$fromD,$toD]); $deleted += $d->rowCount();
            }
            if ($clearType==='advances' || $clearType==='all') {
                $d = $conn->prepare("DELETE FROM employee_advances WHERE advance_date BETWEEN ? AND ?");
                $d->execute([$fromD,$toD]); $deleted += $d->rowCount();
            }
            echo json_encode(['success'=>true,'deleted'=>$deleted,'from'=>$fromD,'to'=>$toD]);
        } catch(Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        exit;
    }

    // ── Add Advance ──────────────────────────────────────────────────────
    if ($_POST['action']==='add_advance') {
        $empId  = (int)($_POST['employee_id'] ?? 0);
        $amount = (float)($_POST['amount'] ?? 0);
        $date   = trim($_POST['advance_date'] ?? $today);
        $notes  = trim($_POST['notes'] ?? '');
        if (!$empId||$amount<=0){ echo json_encode(['success'=>false,'message'=>'Employee aur amount zaroori hai.']); exit; }
        try {
            $conn->prepare("INSERT INTO employee_advances (employee_id,amount,advance_date,notes) VALUES (?,?,?,?)")
                 ->execute([$empId,$amount,$date,$notes]);
            echo json_encode(['success'=>true]);
        } catch(Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        exit;
    }

    // ── Delete Advance ───────────────────────────────────────────────────
    if ($_POST['action']==='delete_advance') {
        $id=(int)($_POST['id']??0);
        try { $conn->prepare("DELETE FROM employee_advances WHERE id=?")->execute([$id]); echo json_encode(['success'=>true]); }
        catch(Exception $e){ echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        exit;
    }

    // ── Get Pending Advance for an Employee (NEW) ───────────────────────
    // Used by the Salary modal to show "ye employee ka itna advance pending hai"
    if ($_POST['action']==='get_employee_advance') {
        $empId = (int)($_POST['employee_id'] ?? 0);
        try {
            $stmt = $conn->prepare("SELECT COALESCE(SUM(amount),0) FROM employee_advances WHERE employee_id=? AND status='pending'");
            $stmt->execute([$empId]);
            $pending = (float)$stmt->fetchColumn();
            echo json_encode(['success'=>true,'pending_advance'=>$pending]);
        } catch(Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        exit;
    }

    // ── Check Existing Salary for Employee+Month (NEW) ──────────────────
    // Used by the Salary modal to warn before a duplicate payment for the same month
    if ($_POST['action']==='check_existing_salary') {
        $empId = (int)($_POST['employee_id'] ?? 0);
        $month = trim($_POST['salary_month'] ?? $thisMonth);
        try {
            $stmt = $conn->prepare("SELECT COALESCE(SUM(amount_paid),0) as total, COUNT(*) as cnt FROM employee_salaries WHERE employee_id=? AND salary_month=?");
            $stmt->execute([$empId,$month]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            echo json_encode(['success'=>true,'count'=>(int)$row['cnt'],'total_paid'=>(float)$row['total']]);
        } catch(Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        exit;
    }

    // ── Pay Salary ───────────────────────────────────────────────────────
    if ($_POST['action']==='pay_salary') {
        $empId   = (int)($_POST['employee_id'] ?? 0);
        $month   = trim($_POST['salary_month'] ?? $thisMonth);
        $basePay = (float)($_POST['base_pay'] ?? 0);
        $advDed  = (float)($_POST['advance_deducted'] ?? 0);
        $bonus   = (float)($_POST['bonus'] ?? 0);
        $amtPaid = (float)($_POST['amount_paid'] ?? 0);
        $date    = trim($_POST['payment_date'] ?? $today);
        $notes   = trim($_POST['notes'] ?? '');
        if (!$empId){ echo json_encode(['success'=>false,'message'=>'Employee chunein.']); exit; }
        try {
            $conn->prepare("INSERT INTO employee_salaries (employee_id,salary_month,base_pay,advance_deducted,bonus,amount_paid,payment_date,notes) VALUES (?,?,?,?,?,?,?,?)")
                 ->execute([$empId,$month,$basePay,$advDed,$bonus,$amtPaid,$date,$notes]);

            // If advance was deducted in this payment, mark pending advances for this employee as settled
            // up to the deducted amount (oldest first) so the "pending advance" total stays accurate.
            if ($advDed > 0) {
                $remaining = $advDed;
                $advStmt = $conn->prepare("SELECT id,amount FROM employee_advances WHERE employee_id=? AND status='pending' ORDER BY advance_date ASC, id ASC");
                $advStmt->execute([$empId]);
                foreach ($advStmt->fetchAll(PDO::FETCH_ASSOC) as $advRow) {
                    if ($remaining <= 0) break;
                    if ($advRow['amount'] <= $remaining) {
                        $conn->prepare("UPDATE employee_advances SET status='settled' WHERE id=?")->execute([$advRow['id']]);
                        $remaining -= $advRow['amount'];
                    } else {
                        // Partial settle: reduce this advance's amount by what's left, mark nothing as fully settled
                        $conn->prepare("UPDATE employee_advances SET amount=amount-? WHERE id=?")->execute([$remaining,$advRow['id']]);
                        $remaining = 0;
                    }
                }
            }

            echo json_encode(['success'=>true]);
        } catch(Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        exit;
    }

    // ── Delete Salary (NEW — this was missing, which is why the delete button did nothing) ──
    if ($_POST['action']==='delete_salary') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $conn->prepare("DELETE FROM employee_salaries WHERE id=?")->execute([$id]);
            echo json_encode(['success'=>true]);
        } catch(Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        exit;
    }

    echo json_encode(['success'=>false,'message'=>'Unknown action']); exit;
}

// ════════════════════════════════════════════════════════════════════════
// FETCH DATA FOR DISPLAY
// ════════════════════════════════════════════════════════════════════════
$filter    = $_GET['filter'] ?? 'month';
$catFilter = $_GET['cat']    ?? '';
$fromDate  = $_GET['from']   ?? '';
$toDate    = $_GET['to']     ?? '';
$activeTab = $_GET['tab']    ?? 'expenses';

// Build date where
$expWhere = ''; $salWhere = ''; $advWhere = '';
if ($filter==='today') {
    $expWhere = "WHERE expense_date='$today'";
    $salWhere = "WHERE payment_date='$today'";
    $advWhere = "WHERE advance_date='$today'";
} elseif ($filter==='week') {
    $w = date('Y-m-d', strtotime('monday this week'));
    $expWhere = "WHERE expense_date>='$w' AND expense_date<='$today'";
    $salWhere = "WHERE payment_date>='$w' AND payment_date<='$today'";
    $advWhere = "WHERE advance_date>='$w' AND advance_date<='$today'";
} elseif ($filter==='month') {
    $expWhere = "WHERE strftime('%Y-%m',expense_date)='$thisMonth'";
    $salWhere = "WHERE strftime('%Y-%m',payment_date)='$thisMonth'";
    $advWhere = "WHERE strftime('%Y-%m',advance_date)='$thisMonth'";
} elseif ($filter==='year') {
    // NEW: This Year filter
    $thisYear = date('Y');
    $expWhere = "WHERE strftime('%Y',expense_date)='$thisYear'";
    $salWhere = "WHERE strftime('%Y',payment_date)='$thisYear'";
    $advWhere = "WHERE strftime('%Y',advance_date)='$thisYear'";
} elseif ($filter==='custom' && $fromDate && $toDate) {
    $expWhere = "WHERE expense_date>='$fromDate' AND expense_date<='$toDate'";
    $salWhere = "WHERE payment_date>='$fromDate' AND payment_date<='$toDate'";
    $advWhere = "WHERE advance_date>='$fromDate' AND advance_date<='$toDate'";
}

if ($catFilter) $expWhere .= ($expWhere?' AND':' WHERE')." category=".$conn->quote($catFilter);

$expenses=[]; $totalExp=0;
try {
    $expenses=$conn->query("SELECT * FROM expenses $expWhere ORDER BY expense_date DESC,id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $totalExp=array_sum(array_column($expenses,'amount'));
} catch(Exception $e){}

$salaries=[]; $totalSalary=0;
try {
    $salaries=$conn->query("SELECT es.*,e.name as emp_name,e.emp_type FROM employee_salaries es LEFT JOIN employees e ON e.id=es.employee_id $salWhere ORDER BY es.payment_date DESC")->fetchAll(PDO::FETCH_ASSOC);
    $totalSalary=array_sum(array_column($salaries,'amount_paid'));
} catch(Exception $e){}

$advances=[]; $totalAdvance=0;
try {
    $advances=$conn->query("SELECT ea.*,e.name as emp_name,e.emp_type FROM employee_advances ea LEFT JOIN employees e ON e.id=ea.employee_id $advWhere ORDER BY ea.advance_date DESC")->fetchAll(PDO::FETCH_ASSOC);
    $totalAdvance=array_sum(array_column($advances,'amount'));
} catch(Exception $e){}

// Grand total (expenses + salary + advances) — for dashboard sync
$grandTotal = $totalExp + $totalSalary + $totalAdvance;

// ── NEW: Stat cards now follow whichever period filter is currently selected ──
// (Today / This Week / This Month / This Year / Custom) instead of being hardcoded.
$periodLabels = ['today'=>'Today','week'=>'This Week','month'=>'This Month','year'=>'This Year','custom'=>'Custom Period'];
$periodLabel  = $periodLabels[$filter] ?? 'This Month';

// Profit for the selected period = Income (fees collected) − (Expenses + Salary + Advances).
// NOTE: this assumes an income/fee table with a date column and an "amount_paid" column.
// If your fee-collection table/columns are named differently, adjust the query below —
// it is wrapped in try/catch so it will safely fall back to 0 instead of breaking the page.
$periodIncome = 0;
try {
    $feeWhere = str_replace('expense_date', 'payment_date', $expWhere);
    $periodIncome = (float)$conn->query("SELECT COALESCE(SUM(amount_paid),0) FROM fees $feeWhere")->fetchColumn();
} catch (Exception $e) { $periodIncome = 0; }
$periodProfit = $periodIncome - ($totalExp + $totalSalary + $totalAdvance);

$categories=[]; try{$categories=$conn->query("SELECT DISTINCT category FROM expenses WHERE category IS NOT NULL AND category!='' ORDER BY category")->fetchAll(PDO::FETCH_COLUMN);}catch(Exception $e){}
$employees=[]; try{$employees=$conn->query("SELECT id,name,emp_type,pay FROM employees WHERE status='active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);}catch(Exception $e){}

$currentMonth=date('F Y');
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Expenses — Your School Name</title>
<style>
:root{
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
  --shadow-lg:0 8px 32px rgba(0,0,0,.14);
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
  --shadow-lg:0 10px 40px rgba(0,0,0,.6);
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

/* SIDEBAR */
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

/* MAIN */
.main{margin-left:var(--sidebar-w);flex:1;display:flex;flex-direction:column;height:100vh;overflow:hidden;min-width:0;}
.topbar{height:var(--topbar-h);background:var(--surface);border-bottom:1px solid var(--border);padding:0 24px;display:flex;align-items:center;justify-content:space-between;flex-shrink:0;box-shadow:var(--shadow-sm);z-index:100;}
.topbar-title{font-size:14px;font-weight:700;color:var(--text);}
.topbar-sub{font-size:11px;color:var(--text-3);margin-top:1px;}
.topbar-right{display:flex;align-items:center;gap:8px;flex-wrap:wrap;}
.clock{font-family:var(--font-mono);font-size:13px;font-weight:600;color:var(--blue);background:var(--blue-dim);padding:5px 11px;border-radius:var(--radius-sm);min-width:110px;text-align:center;}
.theme-pill{display:flex;align-items:center;gap:6px;background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius-sm);padding:5px 10px;cursor:pointer;font-size:11px;font-weight:700;color:var(--text-2);user-select:none;}
.theme-pill:hover{border-color:var(--blue);color:var(--blue);}
.theme-pill-track{width:28px;height:15px;background:var(--border);border-radius:8px;position:relative;transition:background .2s;flex-shrink:0;}
[data-theme="dark"] .theme-pill-track{background:var(--blue);}
.theme-pill-thumb{width:11px;height:11px;background:#fff;border-radius:50%;position:absolute;top:2px;left:2px;transition:transform .2s;box-shadow:0 1px 2px rgba(0,0,0,.2);}
[data-theme="dark"] .theme-pill-thumb{transform:translateX(13px);}
.date-chip{font-size:11px;font-weight:600;color:var(--text-3);padding:5px 10px;border-radius:var(--radius-sm);background:var(--surface-alt);border:1px solid var(--border);white-space:nowrap;}
.tb-btn{display:inline-flex;align-items:center;gap:5px;padding:5px 12px;border-radius:var(--radius-sm);font-size:11.5px;font-weight:700;cursor:pointer;border:1.5px solid;transition:all .15s;white-space:nowrap;flex-shrink:0;}
.tb-btn svg{width:12px;height:12px;fill:currentColor;}
.tb-green{background:var(--green-dim);border-color:#bbf7d0;color:var(--green);}
.tb-green:hover{background:#bbf7d0;}
.tb-amber{background:var(--amber-dim);border-color:#fde68a;color:var(--amber);}
.tb-amber:hover{background:#fde68a;}
.tb-purple{background:var(--purple-dim);border-color:#ddd6fe;color:var(--purple);}
.tb-purple:hover{background:#ddd6fe;}
.tb-red{background:var(--red-dim);border-color:#fecaca;color:var(--red);}
.tb-red:hover{background:#fecaca;}
[data-theme="dark"] .tb-green{background:rgba(21,128,61,.18);border-color:rgba(21,128,61,.35);color:#86efac;}
[data-theme="dark"] .tb-amber{background:rgba(180,83,9,.18);border-color:rgba(180,83,9,.35);color:#fcd34d;}
[data-theme="dark"] .tb-purple{background:rgba(124,58,237,.18);border-color:rgba(124,58,237,.35);color:#a78bfa;}
[data-theme="dark"] .tb-red{background:rgba(185,28,28,.18);border-color:rgba(185,28,28,.35);color:#f87171;}

/* CONTENT */
.content{padding:14px 24px 20px;flex:1;min-height:0;overflow-y:auto;overflow-x:hidden;display:flex;flex-direction:column;gap:14px;}
.content::-webkit-scrollbar{width:4px;}
.content::-webkit-scrollbar-thumb{background:var(--border);border-radius:4px;}

/* STAT CARDS */
.stat-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;flex-shrink:0;}
.stat-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:14px 16px;display:flex;align-items:center;gap:12px;box-shadow:var(--shadow-sm);}
.stat-icon{width:36px;height:36px;border-radius:8px;display:flex;align-items:center;justify-content:center;flex-shrink:0;}
.stat-icon svg{width:16px;height:16px;}
.si-red{background:var(--red-dim);} .si-red svg{fill:var(--red);}
.si-amber{background:var(--amber-dim);} .si-amber svg{fill:var(--amber);}
.si-green{background:var(--green-dim);} .si-green svg{fill:var(--green);}
.si-purple{background:var(--purple-dim);} .si-purple svg{fill:var(--purple);}
.si-teal{background:var(--teal-dim);} .si-teal svg{fill:var(--teal);}
.stat-lbl{font-size:10px;font-weight:700;color:var(--text-3);text-transform:uppercase;letter-spacing:.5px;}
.stat-val{font-size:18px;font-weight:800;color:var(--text);line-height:1.1;}
.stat-pfx{font-size:11px;color:var(--text-3);}

/* FILTER BAR */
.filter-bar{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:10px 16px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;box-shadow:var(--shadow-sm);flex-shrink:0;}
.f-btn{padding:5px 12px;border-radius:var(--radius-sm);font-size:11.5px;font-weight:700;cursor:pointer;border:1.5px solid var(--border);background:var(--surface-alt);color:var(--text-3);transition:all .12s;}
.f-btn:hover{border-color:var(--blue);color:var(--blue);}
.f-btn.active{background:var(--blue);color:#fff;border-color:var(--blue);}
.f-sep{width:1px;height:22px;background:var(--border);flex-shrink:0;}
.f-input{height:30px;padding:0 9px;border:1.5px solid var(--border);border-radius:var(--radius-sm);font-size:11.5px;background:var(--surface-alt);color:var(--text);outline:none;font-family:var(--font-ui);}
.f-input:focus{border-color:var(--blue);}
.f-apply{padding:5px 14px;border-radius:var(--radius-sm);background:var(--blue);color:#fff;border:none;font-size:11.5px;font-weight:700;cursor:pointer;}
.f-total{margin-left:auto;font-size:11.5px;font-weight:700;color:var(--text-2);background:var(--surface-alt);border:1px solid var(--border);padding:4px 12px;border-radius:var(--radius-sm);white-space:nowrap;}
.f-total span{color:var(--red);}

/* TABS */
.tab-bar{display:flex;gap:0;border-bottom:2px solid var(--border);flex-shrink:0;}
.t-btn{padding:9px 18px;font-size:12.5px;font-weight:700;color:var(--text-3);cursor:pointer;border:none;background:none;border-bottom:2px solid transparent;margin-bottom:-2px;transition:color .12s,border-color .12s;white-space:nowrap;}
.t-btn:hover{color:var(--text-2);}
.t-btn.active{color:var(--blue);border-bottom-color:var(--blue);}
.tab-pane{display:none;}
.tab-pane.active{display:block;}

/* TABLE */
.tbl-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow);overflow:hidden;}
.tbl-head{background:var(--surface-alt);border-bottom:1px solid var(--border);padding:8px 16px;display:grid;gap:0;}
.tbl-head.exp-g{grid-template-columns:36px 1fr 90px 90px 80px 80px 90px;}
.tbl-head.sal-g{grid-template-columns:36px 1fr 90px 80px 70px 80px 80px 60px;}
.tbl-head.adv-g{grid-template-columns:36px 1fr 90px 100px 1fr 60px;}
.th{font-size:9.5px;font-weight:800;text-transform:uppercase;letter-spacing:.8px;color:var(--text-3);}
.tbl-body{max-height:280px;overflow-y:auto;}
.tbl-body::-webkit-scrollbar{width:3px;}
.tbl-body::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}
.tbl-row{padding:9px 16px;display:grid;gap:0;border-bottom:1px solid var(--border-dim);align-items:center;transition:background .1s;}
.tbl-row:last-child{border-bottom:none;}
.tbl-row:hover{background:var(--surface-alt);}
.tbl-row.exp-g{grid-template-columns:36px 1fr 90px 90px 80px 80px 90px;}
.tbl-row.sal-g{grid-template-columns:36px 1fr 90px 80px 70px 80px 80px 60px;}
.tbl-row.adv-g{grid-template-columns:36px 1fr 90px 100px 1fr 60px;}
.td{font-size:12px;color:var(--text-2);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;padding-right:6px;}
.td-sn{font-size:11px;font-weight:700;color:var(--text-3);}
.td-name{font-weight:700;color:var(--text);}
.td-num{font-family:var(--font-mono);font-size:11.5px;font-weight:700;}
.cat-pill{display:inline-block;padding:2px 8px;border-radius:20px;font-size:10.5px;font-weight:700;background:var(--amber-dim);color:var(--amber);}
.rcpt-btn{display:inline-flex;align-items:center;gap:3px;padding:3px 8px;border-radius:4px;font-size:10.5px;font-weight:700;background:var(--purple-dim);color:var(--purple);cursor:pointer;border:none;}
.rcpt-btn svg{width:10px;height:10px;fill:var(--purple);}
.rcpt-btn:hover{background:#ddd6fe;}
.del-btn{width:26px;height:26px;border-radius:5px;border:none;background:var(--red-dim);cursor:pointer;display:flex;align-items:center;justify-content:center;}
.del-btn:hover{background:#fecaca;}
.del-btn svg{width:12px;height:12px;fill:var(--red);}
.empty-row{display:flex;flex-direction:column;align-items:center;justify-content:center;padding:36px;gap:6px;color:var(--text-3);}
.empty-row svg{width:28px;height:28px;fill:var(--border);}
.empty-row p{font-size:12px;}
.row-foot{padding:8px 16px;font-size:12px;font-weight:700;color:var(--text-2);text-align:right;border-top:1px solid var(--border);background:var(--surface-alt);}

/* MODAL */
.modal-overlay{position:fixed;inset:0;background:rgba(10,15,28,.55);z-index:500;display:flex;align-items:center;justify-content:center;opacity:0;pointer-events:none;transition:opacity .2s;padding:16px;}
.modal-overlay.open{opacity:1;pointer-events:all;}
.modal{background:var(--surface);border-radius:12px;box-shadow:var(--shadow-lg);width:100%;max-width:500px;max-height:92vh;overflow-y:auto;transform:translateY(14px) scale(.98);transition:transform .2s,opacity .2s;opacity:0;border:1px solid var(--border);}
.modal-overlay.open .modal{transform:none;opacity:1;}
.modal-hd{padding:18px 22px 14px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;background:var(--surface);z-index:1;}
.modal-title{font-size:14px;font-weight:800;color:var(--text);}
.modal-close{width:28px;height:28px;border:none;background:var(--surface-alt);border-radius:50%;cursor:pointer;display:flex;align-items:center;justify-content:center;color:var(--text-3);font-size:16px;}
.modal-close:hover{background:var(--border);}
.modal-body{padding:18px 22px;}
.modal-ft{padding:14px 22px;border-top:1px solid var(--border);display:flex;gap:8px;justify-content:flex-end;position:sticky;bottom:0;background:var(--surface);}
.fg{display:flex;flex-direction:column;gap:5px;margin-bottom:12px;}
.fg label{font-size:11px;font-weight:700;color:var(--text-2);text-transform:uppercase;letter-spacing:.5px;}
.fg input,.fg select,.fg textarea{width:100%;height:36px;padding:0 10px;border:1.5px solid var(--border);border-radius:var(--radius-sm);font-size:12.5px;background:var(--surface-alt);color:var(--text);outline:none;font-family:var(--font-ui);transition:border-color .15s;}
.fg input:focus,.fg select:focus,.fg textarea:focus{border-color:var(--blue);}
.fg textarea{height:60px;padding:8px 10px;resize:none;}
.fg-row{display:grid;grid-template-columns:1fr 1fr;gap:12px;}
.calc-box{background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius-sm);padding:10px 12px;margin-top:4px;}
.calc-row{display:flex;justify-content:space-between;font-size:12px;padding:2px 0;color:var(--text-2);}
.calc-row.total{font-weight:800;color:var(--text);font-size:13px;border-top:1px solid var(--border);padding-top:6px;margin-top:4px;}
.file-wrap{border:2px dashed var(--border);border-radius:var(--radius-sm);padding:14px;text-align:center;cursor:pointer;background:var(--surface-alt);}
.file-wrap:hover{border-color:var(--blue);}
.file-wrap input{display:none;}
.file-label{font-size:11.5px;color:var(--text-3);font-weight:600;}
.file-preview{margin-top:8px;max-height:80px;max-width:100%;border-radius:5px;object-fit:contain;display:none;}
.modal-err{font-size:11px;color:var(--red);margin-top:6px;min-height:14px;}
.btn{display:inline-flex;align-items:center;gap:6px;padding:7px 18px;border-radius:var(--radius-sm);font-size:12.5px;font-weight:700;cursor:pointer;border:none;transition:all .15s;}
.btn svg{width:13px;height:13px;fill:#fff;}
.btn-blue{background:var(--blue);color:#fff;}
.btn-blue:hover{background:#1558d0;}
.btn-green{background:var(--green);color:#fff;}
.btn-green:hover{background:#166534;}
.btn-amber{background:#b45309;color:#fff;}
.btn-amber:hover{background:#92400e;}
.btn-purple{background:var(--purple);color:#fff;}
.btn-purple:hover{background:#6d28d9;}
.btn-red{background:var(--red);color:#fff;}
.btn-red:hover{background:#991b1b;}
.btn-outline{background:var(--surface-alt);color:var(--text-2);border:1px solid var(--border);}
.btn-outline:hover{border-color:var(--blue);color:var(--blue);}

/* CLEAR MODAL special */
.clear-period-btns{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px;}
.cp-btn{padding:6px 14px;border-radius:var(--radius-sm);font-size:12px;font-weight:700;cursor:pointer;border:1.5px solid var(--border);background:var(--surface-alt);color:var(--text-2);transition:all .12s;}
.cp-btn:hover{border-color:var(--blue);color:var(--blue);}
.cp-btn.active{background:var(--blue);color:#fff;border-color:var(--blue);}
.clear-type-btns{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px;}
.ct-btn{padding:5px 13px;border-radius:var(--radius-sm);font-size:11.5px;font-weight:700;cursor:pointer;border:1.5px solid var(--border);background:var(--surface-alt);color:var(--text-2);transition:all .12s;}
.ct-btn:hover{border-color:var(--red);color:var(--red);}
.ct-btn.active{background:var(--red);color:#fff;border-color:var(--red);}
.danger-note{background:var(--red-dim);border:1px solid rgba(185,28,28,.25);border-radius:8px;padding:10px 14px;font-size:11.5px;color:var(--red);font-weight:600;margin-bottom:14px;display:flex;gap:8px;align-items:flex-start;}
.danger-note svg{width:15px;height:15px;fill:var(--red);flex-shrink:0;margin-top:1px;}
.custom-range{display:none;gap:10px;align-items:center;margin-bottom:10px;}
.custom-range.show{display:flex;}

/* receipt viewer */
.rcpt-viewer{max-width:100%;max-height:70vh;object-fit:contain;border-radius:8px;display:block;margin:0 auto;}

/* page foot */
.page-foot{text-align:center;padding:10px;font-size:10.5px;color:var(--text-3);letter-spacing:1.5px;text-transform:uppercase;border-top:1px solid var(--border);flex-shrink:0;}

/* NEW: advance-info box + duplicate-salary warning box (Salary modal) */
.adv-info-box{display:none;align-items:center;gap:8px;background:var(--teal-dim);border:1px solid #99f6e4;border-radius:7px;padding:9px 12px;font-size:11.5px;color:var(--teal);font-weight:700;margin-top:6px;}
[data-theme="dark"] .adv-info-box{border-color:rgba(13,148,136,.35);}
.adv-info-box svg{width:14px;height:14px;fill:var(--teal);flex-shrink:0;}
.dup-warn-box{display:none;align-items:flex-start;gap:8px;background:var(--red-dim);border:1px solid #fecaca;border-radius:7px;padding:10px 12px;font-size:11.5px;color:var(--red);font-weight:600;margin-top:10px;}
[data-theme="dark"] .dup-warn-box{border-color:rgba(185,28,28,.35);}
.dup-warn-box svg{width:15px;height:15px;fill:var(--red);flex-shrink:0;margin-top:1px;}

#toast{position:fixed;bottom:20px;right:20px;padding:8px 14px;border-radius:var(--radius-sm);font-size:11.5px;font-weight:600;opacity:0;pointer-events:none;transition:opacity .2s;z-index:999;box-shadow:0 4px 12px rgba(0,0,0,.2);}
#toast.show{opacity:1;}
#toast.ok{background:#15803d;color:#fff;}
#toast.err{background:#b91c1c;color:#fff;}
#toast.info{background:var(--text);color:var(--surface);}
</style>
</head>
<body>

<!-- SIDEBAR -->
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
    <a href="employee.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg><span>Employee Base</span></div><span class="kbd">F3</span></a>
    <a href="fee.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg><span>Fee Collection</span></div><span class="kbd">F4</span></a>
    <a href="polio.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-7 3c1.93 0 3.5 1.57 3.5 3.5S13.93 13 12 13s-3.5-1.57-3.5-3.5S10.07 6 12 6zm7 13H5v-.23c0-.62.28-1.2.76-1.58C7.47 15.82 9.64 15 12 15s4.53.82 6.24 2.19c.48.38.76.97.76 1.58V19z"/></svg><span>Age Filter List</span></div><span class="kbd">F5</span></a>
    <div class="sb-group-label">Management</div>
    <a href="record.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8l-6-6zm4 18H6V4h7v5h5v11z"/></svg><span>Records</span></div><span class="kbd">F6</span></a>
    <a href="attendance.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg><span>Attendance</span></div><span class="kbd">F7</span></a>
    <a href="results.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M19 3H5a2 2 0 00-2 2v14a2 2 0 002 2h14c1.1 0 2-.9 2-2V5a2 2 0 00-2-2zm-7 14l-5-5 1.41-1.41L12 14.17l7.59-7.59L21 8l-9 9z"/></svg><span>Results</span></div><span class="kbd">F8</span></a>
    <a href="expenses.php" class="sb-link active"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M4 6h16v2H4zm2 5h12v2H6zm3 5h6v2H9z"/></svg><span>Expenses</span></div><span class="kbd">F9</span></a>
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

<!-- MAIN -->
<div class="main">
  <header class="topbar">
    <div><div class="topbar-title">Expenses &amp; Salaries</div><div class="topbar-sub"><?= $currentMonth ?> </div></div>
    <div class="topbar-right">
      <div class="date-chip" id="dateStr"></div>
      <div class="clock" id="clock">--:--:-- --</div>
      <div class="theme-pill" id="themePill"><div class="theme-pill-track"><div class="theme-pill-thumb"></div></div><span id="themeLabel">Light</span></div>
      <button class="tb-btn tb-green" onclick="openModal('expModal')"><svg viewBox="0 0 24 24"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg>Add Expense</button>
      <button class="tb-btn tb-amber" onclick="openModal('advModal')"><svg viewBox="0 0 24 24"><path d="M20 4H4a2 2 0 00-2 2v12a2 2 0 002 2h16a2 2 0 002-2V6a2 2 0 00-2-2zm0 14H4v-6h16v6zm0-10H4V6h16v2z"/></svg>Advance</button>
      <button class="tb-btn tb-purple" onclick="openModal('salModal')"><svg viewBox="0 0 24 24"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg>Salary</button>
      <button class="tb-btn tb-red" onclick="openModal('clearModal')"><svg viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>Clear Record</button>
    </div>
  </header>

  <div class="content">

    <!-- Stat Cards: now dynamic — reflect whichever period filter is selected below -->
    <div class="stat-grid">
      <div class="stat-card">
        <div class="stat-icon si-red"><svg viewBox="0 0 24 24"><path d="M4 6h16v2H4zm2 5h12v2H6zm3 5h6v2H9z"/></svg></div>
        <div><div class="stat-lbl"><?= htmlspecialchars($periodLabel) ?> Expenses</div><div class="stat-val"><span class="stat-pfx">Rs </span><?= number_format($totalExp) ?></div></div>
      </div>
      
      <div class="stat-card">
        <div class="stat-icon si-purple"><svg viewBox="0 0 24 24"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg></div>
        <div><div class="stat-lbl"><?= htmlspecialchars($periodLabel) ?> Salary</div><div class="stat-val"><span class="stat-pfx">Rs </span><?= number_format($totalSalary) ?></div></div>
      </div>
      <div class="stat-card">
        <div class="stat-icon si-teal"><svg viewBox="0 0 24 24"><path d="M20 4H4a2 2 0 00-2 2v12a2 2 0 002 2h16a2 2 0 002-2V6a2 2 0 00-2-2zm0 14H4v-6h16v6zm0-10H4V6h16v2z"/></svg></div>
        <div><div class="stat-lbl"><?= htmlspecialchars($periodLabel) ?> Advance</div><div class="stat-val"><span class="stat-pfx">Rs </span><?= number_format($totalAdvance) ?></div></div>
      </div>
    </div>

    <!-- Filter Bar -->
    <div class="filter-bar">
      <button class="f-btn <?= $filter==='today'?'active':'' ?>" onclick="setFilter('today')">Today</button>
      <button class="f-btn <?= $filter==='week'?'active':'' ?>"  onclick="setFilter('week')">This Week</button>
      <button class="f-btn <?= $filter==='month'?'active':'' ?>" onclick="setFilter('month')">This Month</button>
      <button class="f-btn <?= $filter==='year'?'active':'' ?>" onclick="setFilter('year')">This Year</button>
      <button class="f-btn <?= $filter==='custom'?'active':'' ?>" id="customBtn" onclick="toggleCustom()">Custom</button>
      <div id="customRange" style="display:<?= $filter==='custom'?'flex':'none' ?>;align-items:center;gap:6px;">
        <span style="font-size:11px;font-weight:700;color:var(--text-3);">From</span>
        <input type="date" class="f-input" id="fromDate" value="<?= htmlspecialchars($fromDate) ?>">
        <span style="font-size:11px;font-weight:700;color:var(--text-3);">To</span>
        <input type="date" class="f-input" id="toDate"   value="<?= htmlspecialchars($toDate) ?>">
        <button class="f-apply" onclick="applyCustom()">Apply</button>
      </div>
      <div class="f-sep"></div>
      <span style="font-size:11px;font-weight:700;color:var(--text-3);">Category:</span>
      <select class="f-input" style="height:30px;cursor:pointer;" onchange="setCategory(this.value)">
        <option value="">All</option>
        <?php foreach($categories as $c): ?>
        <option value="<?= htmlspecialchars($c) ?>" <?= $catFilter===$c?'selected':'' ?>><?= htmlspecialchars($c) ?></option>
        <?php endforeach; ?>
      </select>
      <div class="f-total">Total: <span>Rs <?= number_format($grandTotal) ?></span> (<?= count($expenses)+count($salaries)+count($advances) ?> records)</div>
    </div>

    <!-- TABS -->
    <div>
      <div class="tab-bar">
        <button class="t-btn <?= $activeTab==='expenses'?'active':'' ?>" onclick="switchTab('expenses',this)">
          💰 Expenses (<?= count($expenses) ?>)
        </button>
        <button class="t-btn <?= $activeTab==='salary'?'active':'' ?>" onclick="switchTab('salary',this)">
          🧑‍💼 Salaries (<?= count($salaries) ?>)
        </button>
        <button class="t-btn <?= $activeTab==='advances'?'active':'' ?>" onclick="switchTab('advances',this)">
          💳 Advances (<?= count($advances) ?>)
        </button>
      </div>

      <!-- EXPENSES TAB -->
      <div id="tab-expenses" class="tab-pane <?= $activeTab==='expenses'?'active':'' ?>" style="margin-top:10px;">
        <div class="tbl-card">
          <div class="tbl-head exp-g">
            <div class="th">#</div><div class="th">Expense Name</div><div class="th">Amount</div><div class="th">Paid</div><div class="th">Date</div><div class="th">Category</div><div class="th">Receipt/Del</div>
          </div>
          <div class="tbl-body">
            <?php if(empty($expenses)): ?>
            <div class="empty-row"><svg viewBox="0 0 24 24"><path d="M4 6h16v2H4zm2 5h12v2H6zm3 5h6v2H9z"/></svg><p>Is period mein koi expense nahi.</p></div>
            <?php else: foreach($expenses as $i=>$e): ?>
            <div class="tbl-row exp-g">
              <div class="td td-sn"><?= $i+1 ?></div>
              <div class="td td-name" title="<?= htmlspecialchars($e['title']) ?>"><?= htmlspecialchars($e['title']) ?><?php if($e['notes']??''): ?><div style="font-size:10px;color:var(--text-3);font-weight:400"><?= htmlspecialchars(mb_substr($e['notes'],0,35)) ?>…</div><?php endif; ?></div>
              <div class="td td-num">Rs <?= number_format($e['amount']) ?></div>
              <div class="td td-num" style="color:var(--green)">Rs <?= number_format($e['amount_paid']??$e['amount']) ?></div>
              <div class="td" style="font-size:11px"><?= htmlspecialchars($e['expense_date']) ?></div>
              <div class="td"><?php if($e['category']??''): ?><span class="cat-pill"><?= htmlspecialchars($e['category']) ?></span><?php else: ?><span style="color:var(--text-3);font-size:11px">—</span><?php endif; ?></div>
              <div class="td" style="display:flex;gap:5px;align-items:center;">
                <?php if(!empty($e['receipt_image'])): ?>
                <button class="rcpt-btn" onclick="viewReceipt('uploads/receipts/<?= htmlspecialchars($e['receipt_image']) ?>')"><svg viewBox="0 0 24 24"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8a3 3 0 100 6 3 3 0 000-6z"/></svg>Rcpt</button>
                <?php else: ?><span style="font-size:10px;color:var(--text-3)">No pic</span><?php endif; ?>
                <button class="del-btn" onclick="deleteRow('expense',<?= $e['id'] ?>)"><svg viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg></button>
              </div>
            </div>
            <?php endforeach; endif; ?>
          </div>
          <?php if(!empty($expenses)): ?><div class="row-foot">Total: <span style="color:var(--red)">Rs <?= number_format($totalExp) ?></span></div><?php endif; ?>
        </div>
      </div>

      <!-- SALARY TAB -->
      <div id="tab-salary" class="tab-pane <?= $activeTab==='salary'?'active':'' ?>" style="margin-top:10px;">
        <div class="tbl-card">
          <div class="tbl-head sal-g">
            <div class="th">#</div><div class="th">Employee</div><div class="th">Base Pay</div><div class="th">Adv.Ded</div><div class="th">Bonus</div><div class="th">Paid</div><div class="th">Date</div><div class="th">Del</div>
          </div>
          <div class="tbl-body">
            <?php if(empty($salaries)): ?>
            <div class="empty-row"><svg viewBox="0 0 24 24"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg><p>Is period mein koi salary nahi di gayi.</p></div>
            <?php else: foreach($salaries as $i=>$s): ?>
            <div class="tbl-row sal-g">
              <div class="td td-sn"><?= $i+1 ?></div>
              <div class="td"><div class="td-name"><?= htmlspecialchars($s['emp_name']??'—') ?></div><div style="font-size:10px;color:var(--text-3)"><?= htmlspecialchars($s['emp_type']??'') ?></div></div>
              <div class="td td-num">Rs <?= number_format($s['base_pay']) ?></div>
              <div class="td td-num" style="color:var(--red)">Rs <?= number_format($s['advance_deducted']) ?></div>
              <div class="td td-num" style="color:var(--green)">Rs <?= number_format($s['bonus']) ?></div>
              <div class="td td-num" style="color:var(--purple);font-weight:800">Rs <?= number_format($s['amount_paid']) ?></div>
              <div class="td" style="font-size:11px"><?= htmlspecialchars($s['payment_date']) ?></div>
              <div class="td"><button class="del-btn" onclick="deleteRow('salary',<?= $s['id'] ?>)"><svg viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg></button></div>
            </div>
            <?php endforeach; endif; ?>
          </div>
          <?php if(!empty($salaries)): ?><div class="row-foot">Total Paid: <span style="color:var(--purple)">Rs <?= number_format($totalSalary) ?></span></div><?php endif; ?>
        </div>
      </div>

      <!-- ADVANCES TAB -->
      <div id="tab-advances" class="tab-pane <?= $activeTab==='advances'?'active':'' ?>" style="margin-top:10px;">
        <div class="tbl-card">
          <div class="tbl-head adv-g">
            <div class="th">#</div><div class="th">Employee</div><div class="th">Amount</div><div class="th">Date</div><div class="th">Notes</div><div class="th">Del</div>
          </div>
          <div class="tbl-body">
            <?php if(empty($advances)): ?>
            <div class="empty-row"><svg viewBox="0 0 24 24"><path d="M20 4H4a2 2 0 00-2 2v12a2 2 0 002 2h16a2 2 0 002-2V6a2 2 0 00-2-2zm0 14H4v-6h16v6zm0-10H4V6h16v2z"/></svg><p>Is period mein koi advance nahi.</p></div>
            <?php else: foreach($advances as $i=>$a): ?>
            <div class="tbl-row adv-g">
              <div class="td td-sn"><?= $i+1 ?></div>
              <div class="td"><div class="td-name"><?= htmlspecialchars($a['emp_name']??'—') ?></div><div style="font-size:10px;color:var(--text-3)"><?= htmlspecialchars($a['emp_type']??'') ?></div></div>
              <div class="td td-num" style="color:var(--amber);font-weight:800">Rs <?= number_format($a['amount']) ?></div>
              <div class="td" style="font-size:11px"><?= htmlspecialchars($a['advance_date']) ?></div>
              <div class="td" style="font-size:11px;color:var(--text-3)"><?= htmlspecialchars(mb_substr($a['notes']??'',0,40)) ?></div>
              <div class="td"><button class="del-btn" onclick="deleteRow('advance',<?= $a['id'] ?>)"><svg viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg></button></div>
            </div>
            <?php endforeach; endif; ?>
          </div>
          <?php if(!empty($advances)): ?><div class="row-foot">Total Advances: <span style="color:var(--amber)">Rs <?= number_format($totalAdvance) ?></span></div><?php endif; ?>
        </div>
      </div>
    </div>

    <div class="page-foot">Your School Name &nbsp;&middot;&nbsp;  <b>SOFTWITT</b> (<i>SALMAN ENGINEER</i>) &nbsp;&middot;&nbsp; <?= date('Y') ?></div>
  </div>
</div>

<!-- ══ ADD EXPENSE MODAL ══════════════════════════════════════════════════ -->
<div class="modal-overlay" id="expModal">
  <div class="modal">
    <div class="modal-hd"><div class="modal-title">💰 Add Expense</div><button class="modal-close" onclick="closeModal('expModal')">✕</button></div>
    <div class="modal-body">
      <div class="fg-row">
        <div class="fg"><label>Expense ka Naam *</label><input type="text" id="e_title" placeholder="e.g. Bijli Bill, Stationery..."></div>
        <div class="fg"><label>Date</label><input type="date" id="e_date" value="<?= $today ?>"></div>
      </div>
      <div class="fg-row">
        <div class="fg"><label>Total Amount (Rs)</label><input type="number" id="e_amount" placeholder="0" oninput="calcExp()"></div>
        <div class="fg"><label>Discount (Rs)</label><input type="number" id="e_discount" placeholder="0" value="0" oninput="calcExp()"></div>
      </div>
      <div class="fg" id="expCalcWrap" style="display:none">
        <div class="calc-box">
          <div class="calc-row"><span>Total</span><span id="eCalcTotal">Rs 0</span></div>
          <div class="calc-row"><span>Discount</span><span id="eCalcDisc" style="color:var(--green)">- Rs 0</span></div>
          <div class="calc-row total"><span>Amount Paid</span><span id="eCalcPaid" style="color:var(--red)">Rs 0</span></div>
        </div>
      </div>
      <div class="fg">
        <label>Category</label>
        <input type="text" id="e_category" placeholder="e.g. Utility, Staff, Transport...">
        <?php if(!empty($categories)): ?>
        <div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:5px;">
          <?php foreach(array_slice($categories,0,8) as $c): ?>
          <button style="padding:3px 9px;border-radius:20px;background:var(--blue-dim);color:var(--blue);border:none;font-size:11px;font-weight:700;cursor:pointer;" onclick="document.getElementById('e_category').value='<?= htmlspecialchars($c,ENT_QUOTES) ?>'"><?= htmlspecialchars($c) ?></button>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>
      <div class="fg"><label>Notes (Optional)</label><textarea id="e_notes" placeholder="Koi zaroori details..."></textarea></div>
      <div class="fg">
        <label>Receipt Photo (PC se)</label>
        <div class="file-wrap" onclick="document.getElementById('e_receipt').click()">
          <input type="file" id="e_receipt" accept="image/*" onchange="previewRcpt(this)">
          <div class="file-label">📷 Click karein — JPG, PNG, WEBP</div>
          <img id="e_rcpt_prev" class="file-preview" alt="">
        </div>
      </div>
      <div class="modal-err" id="expErr"></div>
    </div>
    <div class="modal-ft">
      <button class="btn btn-outline" onclick="closeModal('expModal')">Cancel</button>
      <button class="btn btn-green" onclick="submitExpense()"><svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg>Save Expense</button>
    </div>
  </div>
</div>

<!-- ══ ADVANCE MODAL ══════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="advModal">
  <div class="modal">
    <div class="modal-hd"><div class="modal-title">💳 Employee Advance</div><button class="modal-close" onclick="closeModal('advModal')">✕</button></div>
    <div class="modal-body">
      <div class="fg"><label>Employee *</label>
        <select id="adv_emp"><option value="">-- Employee chunein --</option>
          <?php foreach($employees as $e): ?><option value="<?= $e['id'] ?>"><?= htmlspecialchars($e['name']) ?> (<?= htmlspecialchars($e['emp_type']) ?>) — Rs <?= number_format($e['pay']) ?>/mo</option><?php endforeach; ?>
        </select>
      </div>
      <div class="fg-row">
        <div class="fg"><label>Amount (Rs) *</label><input type="number" id="adv_amt" placeholder="0"></div>
        <div class="fg"><label>Date</label><input type="date" id="adv_date" value="<?= $today ?>"></div>
      </div>
      <div class="fg"><label>Notes / Wajah</label><textarea id="adv_notes" placeholder="Wajah ya notes..."></textarea></div>
      <div style="background:var(--amber-dim);border:1px solid #fde68a;border-radius:7px;padding:10px 12px;font-size:11.5px;color:var(--amber);font-weight:600;">⚠️ Yeh advance agle salary se kaat liya jayega. Record zaroor rakhein.</div>
      <div class="modal-err" id="advErr"></div>
    </div>
    <div class="modal-ft">
      <button class="btn btn-outline" onclick="closeModal('advModal')">Cancel</button>
      <button class="btn btn-amber" onclick="submitAdvance()"><svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg>Save Advance</button>
    </div>
  </div>
</div>

<!-- ══ SALARY MODAL ═══════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="salModal">
  <div class="modal">
    <div class="modal-hd"><div class="modal-title">🧑‍💼 Employee Salary Payment</div><button class="modal-close" onclick="closeModal('salModal')">✕</button></div>
    <div class="modal-body">
      <div class="fg"><label>Employee *</label>
        <select id="sal_emp" onchange="fillSalBase(this)"><option value="">-- Employee chunein --</option>
          <?php foreach($employees as $e): ?><option value="<?= $e['id'] ?>" data-pay="<?= $e['pay'] ?>"><?= htmlspecialchars($e['name']) ?> (<?= htmlspecialchars($e['emp_type']) ?>) — Rs <?= number_format($e['pay']) ?>/mo</option><?php endforeach; ?>
        </select>
        <!-- NEW: shows this employee's pending advance amount as soon as they're selected -->
        <div class="adv-info-box" id="advInfoBox">
          <svg viewBox="0 0 24 24"><path d="M11 7h2v6h-2zm0 8h2v2h-2z"/></svg>
          <span id="advInfoText">Is employee ka Rs 0 advance pending hai.</span>
        </div>
      </div>
      <div class="fg-row">
        <div class="fg"><label>Salary Month</label><input type="month" id="sal_month" value="<?= $thisMonth ?>" onchange="checkExistingSalary()"></div>
        <div class="fg"><label>Payment Date</label><input type="date" id="sal_date" value="<?= $today ?>"></div>
      </div>
      <!-- NEW: warns if this employee already has a salary entry for the selected month -->
      <div class="dup-warn-box" id="dupWarnBox">
        <svg viewBox="0 0 24 24"><path d="M12 2L1 21h22L12 2zm0 3.5L20.5 19h-17L12 5.5zM11 10v4h2v-4h-2zm0 6v2h2v-2h-2z"/></svg>
        <span id="dupWarnText">Is employee ko is mahine pehle hi salary di ja chuki hai.</span>
      </div>
      <div class="fg-row">
        <div class="fg"><label>Base Pay (Rs)</label><input type="number" id="sal_base" placeholder="0" oninput="calcSal()"></div>
        <div class="fg"><label>Advance Deducted (Rs)</label><input type="number" id="sal_adv" placeholder="0" value="0" oninput="calcSal()"></div>
      </div>
      <div class="fg-row">
        <div class="fg"><label>Bonus (Rs)</label><input type="number" id="sal_bonus" placeholder="0" value="0" oninput="calcSal()"></div>
        <div class="fg"><label>Amount Paid (Rs)</label><input type="number" id="sal_paid" placeholder="Auto-calculated"></div>
      </div>
      <div class="calc-box" style="margin-bottom:12px;">
        <div class="calc-row"><span>Base Pay</span><span id="sBase">Rs 0</span></div>
        <div class="calc-row"><span>Advance Deducted</span><span id="sAdv" style="color:var(--red)">- Rs 0</span></div>
        <div class="calc-row"><span>Bonus</span><span id="sBonus" style="color:var(--green)">+ Rs 0</span></div>
        <div class="calc-row total"><span>Net Amount Paid</span><span id="sNet" style="color:var(--purple)">Rs 0</span></div>
      </div>
      <div class="fg"><label>Notes</label><textarea id="sal_notes" placeholder="e.g. August ki salary..."></textarea></div>
      <div class="modal-err" id="salErr"></div>
    </div>
    <div class="modal-ft">
      <button class="btn btn-outline" onclick="closeModal('salModal')">Cancel</button>
      <button class="btn btn-purple" onclick="submitSalary()"><svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg>Save Salary</button>
    </div>
  </div>
</div>

<!-- ══ CLEAR RECORDS MODAL ════════════════════════════════════════════════ -->
<div class="modal-overlay" id="clearModal">
  <div class="modal" style="max-width:460px;">
    <div class="modal-hd"><div class="modal-title">🗑 Clear Records</div><button class="modal-close" onclick="closeModal('clearModal')">✕</button></div>
    <div class="modal-body">
      <div class="danger-note"><svg viewBox="0 0 24 24"><path d="M12 2L1 21h22L12 2zm0 3.5L20.5 19h-17L12 5.5zM11 10v4h2v-4h-2zm0 6v2h2v-2h-2z"/></svg><div>Yeh action <strong>permanently</strong> records delete kar dega. Wapis nahi ho sakta. Sirf soch samajh ke karein.</div></div>

      <div style="font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.5px;color:var(--text-3);margin-bottom:6px;">Konsa Period?</div>
      <div class="clear-period-btns">
        <button class="cp-btn active" id="cp_today"  onclick="setClearPeriod('today',this)">Today</button>
        <button class="cp-btn"        id="cp_week"   onclick="setClearPeriod('week',this)">This Week</button>
        <button class="cp-btn"        id="cp_month"  onclick="setClearPeriod('month',this)">This Month</button>
        <button class="cp-btn"        id="cp_year"   onclick="setClearPeriod('year',this)">This Year</button>
        <button class="cp-btn"        id="cp_custom" onclick="setClearPeriod('custom',this)">Custom</button>
      </div>
      <div class="custom-range" id="clearCustomRange">
        <span style="font-size:11px;font-weight:700;color:var(--text-3);">From</span>
        <input type="date" class="f-input" id="clearFrom" value="<?= $today ?>">
        <span style="font-size:11px;font-weight:700;color:var(--text-3);">To</span>
        <input type="date" class="f-input" id="clearTo" value="<?= $today ?>">
      </div>

      <div style="font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.5px;color:var(--text-3);margin-bottom:6px;margin-top:6px;">Konsa Data Delete Karen?</div>
      <div class="clear-type-btns">
        <button class="ct-btn active" id="ct_expenses" onclick="setClearType('expenses',this)">💰 Expenses</button>
        <button class="ct-btn"        id="ct_salary"   onclick="setClearType('salary',this)">🧑‍💼 Salaries</button>
        <button class="ct-btn"        id="ct_advances" onclick="setClearType('advances',this)">💳 Advances</button>
        <button class="ct-btn"        id="ct_all"      onclick="setClearType('all',this)" style="background:var(--surface-alt);color:var(--text-3);">🗑 All (Sab)</button>
      </div>

      <div style="font-size:11.5px;color:var(--text-3);background:var(--surface-alt);border:1px solid var(--border);border-radius:7px;padding:10px 12px;" id="clearSummary">
        <strong>Deleting:</strong> <span id="clearSummaryText">Aaj ki Expenses</span>
      </div>
      <div class="modal-err" id="clearErr"></div>
    </div>
    <div class="modal-ft">
      <button class="btn btn-outline" onclick="closeModal('clearModal')">Cancel</button>
      <button class="btn btn-red" onclick="submitClear()"><svg viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>Delete Records</button>
    </div>
  </div>
</div>

<!-- ══ RECEIPT VIEWER MODAL ═══════════════════════════════════════════════ -->
<div class="modal-overlay" id="rcptModal">
  <div class="modal" style="max-width:600px;text-align:center;">
    <div class="modal-hd"><div class="modal-title">🧾 Receipt</div><button class="modal-close" onclick="closeModal('rcptModal')">✕</button></div>
    <div class="modal-body"><img id="rcptImg" class="rcpt-viewer" src="" alt="Receipt"></div>
    <div class="modal-ft" style="justify-content:center;">
      <a id="rcptDl" href="#" download class="btn btn-outline">⬇ Download</a>
      <button class="btn btn-outline" onclick="closeModal('rcptModal')">Close</button>
    </div>
  </div>
</div>

<div id="toast"></div>

<script>
/* Clock */
const DAYS=['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
const MON=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
function pad(n){return String(n).padStart(2,'0');}
function tick(){const n=new Date();let h=n.getHours(),m=n.getMinutes(),s=n.getSeconds();const ap=h>=12?'PM':'AM';h=h%12||12;document.getElementById('clock').textContent=`${pad(h)}:${pad(m)}:${pad(s)} ${ap}`;document.getElementById('dateStr').textContent=`${DAYS[n.getDay()]}, ${n.getDate()} ${MON[n.getMonth()]} ${n.getFullYear()}`;}
tick();setInterval(tick,1000);

/* Theme */
const html=document.documentElement,pill=document.getElementById('themePill'),lbl=document.getElementById('themeLabel');
const saved=(()=>{try{return localStorage.getItem('vss-theme');}catch(e){return null;}})();
setTheme(saved||'light');
pill.addEventListener('click',()=>setTheme(html.dataset.theme==='light'?'dark':'light'));
function setTheme(t){html.dataset.theme=t;lbl.textContent=t==='dark'?'Dark':'Light';try{localStorage.setItem('vss-theme',t);}catch(e){}}

/* Toast */
let _tt;
function toast(msg,type='info'){const el=document.getElementById('toast');el.textContent=msg;el.className='show '+type;clearTimeout(_tt);_tt=setTimeout(()=>el.className='',2800);}

/* Modals */
function openModal(id){document.getElementById(id).classList.add('open');}
function closeModal(id){document.getElementById(id).classList.remove('open');}
document.querySelectorAll('.modal-overlay').forEach(o=>{o.addEventListener('click',e=>{if(e.target===o)o.classList.remove('open');});});
document.addEventListener('keydown',e=>{
  if(['INPUT','TEXTAREA','SELECT'].includes(document.activeElement.tagName))return;
  if(e.key==='Escape')document.querySelectorAll('.modal-overlay.open').forEach(o=>o.classList.remove('open'));
});

/* Filters */
function setFilter(f){const u=new URL(window.location);u.searchParams.set('filter',f);if(f!=='custom'){u.searchParams.delete('from');u.searchParams.delete('to');}window.location=u;}
function toggleCustom(){document.getElementById('customRange').style.display='flex';}
function applyCustom(){const f=document.getElementById('fromDate').value,t=document.getElementById('toDate').value;if(!f||!t){toast('Dono dates chunein','err');return;}const u=new URL(window.location);u.searchParams.set('filter','custom');u.searchParams.set('from',f);u.searchParams.set('to',t);window.location=u;}
function setCategory(c){const u=new URL(window.location);c?u.searchParams.set('cat',c):u.searchParams.delete('cat');window.location=u;}

/* Tabs */
function switchTab(name,el){
  document.querySelectorAll('.t-btn').forEach(b=>b.classList.remove('active'));
  document.querySelectorAll('.tab-pane').forEach(p=>p.classList.remove('active'));
  el.classList.add('active');
  document.getElementById('tab-'+name).classList.add('active');
}

/* Expense calc */
function calcExp(){
  const a=parseFloat(document.getElementById('e_amount').value)||0;
  const d=parseFloat(document.getElementById('e_discount').value)||0;
  document.getElementById('expCalcWrap').style.display=a>0?'block':'none';
  document.getElementById('eCalcTotal').textContent='Rs '+fmt(a);
  document.getElementById('eCalcDisc').textContent='- Rs '+fmt(d);
  document.getElementById('eCalcPaid').textContent='Rs '+fmt(Math.max(0,a-d));
}
function fmt(n){return Number(n).toLocaleString('en-PK');}

function previewRcpt(inp){
  const f=inp.files[0],p=document.getElementById('e_rcpt_prev');
  if(f){const r=new FileReader();r.onload=e=>{p.src=e.target.result;p.style.display='block';};r.readAsDataURL(f);}
  else p.style.display='none';
}

/* Submit Expense */
async function submitExpense(){
  const title=document.getElementById('e_title').value.trim();
  const amount=document.getElementById('e_amount').value;
  const discount=document.getElementById('e_discount').value||'0';
  const date=document.getElementById('e_date').value;
  const category=document.getElementById('e_category').value.trim();
  const notes=document.getElementById('e_notes').value.trim();
  const receipt=document.getElementById('e_receipt').files[0];
  document.getElementById('expErr').textContent='';
  if(!title){document.getElementById('expErr').textContent='Naam zaroori hai.';return;}
  if(!amount){document.getElementById('expErr').textContent='Amount zaroori hai.';return;}
  const paid=parseFloat(amount)-parseFloat(discount||0);
  const fd=new FormData();
  fd.append('action','add_expense');fd.append('title',title);fd.append('amount',amount);
  fd.append('discount',discount);fd.append('amount_paid',paid);fd.append('expense_date',date);
  fd.append('category',category);fd.append('notes',notes);
  if(receipt)fd.append('receipt_image',receipt);
  try{
    const res=await fetch('expenses.php',{method:'POST',body:fd});
    const d=await res.json();
    if(d.success){toast('Expense save ho gaya!','ok');closeModal('expModal');setTimeout(()=>location.reload(),600);}
    else document.getElementById('expErr').textContent=d.message||'Error';
  }catch(e){document.getElementById('expErr').textContent='Server error.';}
}

/* Delete row — FIXED: now uses correct action names that exist on the server,
   including delete_salary which was missing before (that's why the salary
   delete button wasn't working). */
async function deleteRow(type,id){
  const labels={expense:'expense',salary:'salary record',advance:'advance'};
  if(!confirm(`Yeh ${labels[type]||type} delete karein?`))return;
  const actions={expense:'delete_expense',salary:'delete_salary',advance:'delete_advance'};
  const fd=new FormData();fd.append('action',actions[type]);fd.append('id',id);
  try{
    const res=await fetch('expenses.php',{method:'POST',body:fd});
    const d=await res.json();
    if(d.success){toast('Delete ho gaya!','ok');setTimeout(()=>location.reload(),400);}
    else toast(d.message||'Error','err');
  }catch(e){toast('Server error','err');}
}

/* Submit Advance */
async function submitAdvance(){
  const emp=document.getElementById('adv_emp').value;
  const amt=document.getElementById('adv_amt').value;
  const date=document.getElementById('adv_date').value;
  const notes=document.getElementById('adv_notes').value.trim();
  document.getElementById('advErr').textContent='';
  if(!emp||!amt){document.getElementById('advErr').textContent='Employee aur amount zaroori hai.';return;}
  const fd=new FormData();fd.append('action','add_advance');fd.append('employee_id',emp);fd.append('amount',amt);fd.append('advance_date',date);fd.append('notes',notes);
  try{
    const res=await fetch('expenses.php',{method:'POST',body:fd});
    const d=await res.json();
    if(d.success){toast('Advance save ho gaya!','ok');closeModal('advModal');setTimeout(()=>location.reload(),600);}
    else document.getElementById('advErr').textContent=d.message||'Error';
  }catch(e){document.getElementById('advErr').textContent='Server error.';}
}

/* Salary calc */
function fillSalBase(sel){
  const pay=sel.options[sel.selectedIndex]?.dataset.pay||0;
  document.getElementById('sal_base').value=pay;
  calcSal();
  loadEmployeeAdvance();   // NEW: show pending advance for the selected employee
  checkExistingSalary();   // NEW: check if salary already paid this month
}
function calcSal(){
  const b=parseFloat(document.getElementById('sal_base').value)||0;
  const a=parseFloat(document.getElementById('sal_adv').value)||0;
  const bn=parseFloat(document.getElementById('sal_bonus').value)||0;
  const net=Math.max(0,b-a+bn);
  document.getElementById('sBase').textContent='Rs '+fmt(b);
  document.getElementById('sAdv').textContent='- Rs '+fmt(a);
  document.getElementById('sBonus').textContent='+ Rs '+fmt(bn);
  document.getElementById('sNet').textContent='Rs '+fmt(net);
  document.getElementById('sal_paid').value=net;
}

/* NEW: fetch & display this employee's pending advance total in the salary modal */
async function loadEmployeeAdvance(){
  const empId=document.getElementById('sal_emp').value;
  const box=document.getElementById('advInfoBox');
  if(!empId){box.style.display='none';return;}
  try{
    const fd=new FormData();fd.append('action','get_employee_advance');fd.append('employee_id',empId);
    const res=await fetch('expenses.php',{method:'POST',body:fd});
    const d=await res.json();
    if(d.success){
      const pending=d.pending_advance||0;
      if(pending>0){
        document.getElementById('advInfoText').textContent=`Is employee ka Rs ${fmt(pending)} advance pending hai.`;
        box.style.display='flex';
        // Auto-suggest deducting it (only if Advance Deducted field is still empty/0)
        const advField=document.getElementById('sal_adv');
        if(!parseFloat(advField.value)){advField.value=pending;calcSal();}
      } else {
        box.style.display='none';
      }
    }
  }catch(e){ /* silently ignore — non-critical UI helper */ }
}

/* NEW: warn if this employee already has a salary record for the chosen month */
async function checkExistingSalary(){
  const empId=document.getElementById('sal_emp').value;
  const month=document.getElementById('sal_month').value;
  const box=document.getElementById('dupWarnBox');
  if(!empId||!month){box.style.display='none';return;}
  try{
    const fd=new FormData();fd.append('action','check_existing_salary');fd.append('employee_id',empId);fd.append('salary_month',month);
    const res=await fetch('expenses.php',{method:'POST',body:fd});
    const d=await res.json();
    if(d.success && d.count>0){
      document.getElementById('dupWarnText').textContent=
        `⚠️ Is employee ko is mahine (${month}) salary pehle hi di ja chuki hai — Rs ${fmt(d.total_paid)} (${d.count} entry). Phir bhi save karna chahte hain to continue karein.`;
      box.style.display='flex';
    } else {
      box.style.display='none';
    }
  }catch(e){ /* silently ignore — non-critical UI helper */ }
}

/* Submit Salary — now re-checks duplicate month before saving and asks to confirm */
async function submitSalary(){
  const emp=document.getElementById('sal_emp').value;
  const month=document.getElementById('sal_month').value;
  document.getElementById('salErr').textContent='';
  if(!emp){document.getElementById('salErr').textContent='Employee chunein.';return;}

  // Duplicate-month guard right before saving
  try{
    const fdCheck=new FormData();fdCheck.append('action','check_existing_salary');fdCheck.append('employee_id',emp);fdCheck.append('salary_month',month);
    const resCheck=await fetch('expenses.php',{method:'POST',body:fdCheck});
    const dCheck=await resCheck.json();
    if(dCheck.success && dCheck.count>0){
      const proceed=confirm(`Is employee ko is mahine (${month}) salary pehle hi di ja chuki hai (Rs ${fmt(dCheck.total_paid)}, ${dCheck.count} entry).\n\nPhir bhi dobara salary save karein?`);
      if(!proceed)return;
    }
  }catch(e){ /* if check fails, fall through and let save proceed */ }

  const fd=new FormData();
  fd.append('action','pay_salary');fd.append('employee_id',emp);
  fd.append('salary_month',month);
  fd.append('base_pay',document.getElementById('sal_base').value||0);
  fd.append('advance_deducted',document.getElementById('sal_adv').value||0);
  fd.append('bonus',document.getElementById('sal_bonus').value||0);
  fd.append('amount_paid',document.getElementById('sal_paid').value||0);
  fd.append('payment_date',document.getElementById('sal_date').value);
  fd.append('notes',document.getElementById('sal_notes').value||'');
  try{
    const res=await fetch('expenses.php',{method:'POST',body:fd});
    const d=await res.json();
    if(d.success){toast('Salary save ho gayi!','ok');closeModal('salModal');setTimeout(()=>location.reload(),600);}
    else document.getElementById('salErr').textContent=d.message||'Error';
  }catch(e){document.getElementById('salErr').textContent='Server error.';}
}

/* Clear Records */
let _clearPeriod='today', _clearType='expenses';
function setClearPeriod(p,el){
  _clearPeriod=p;
  document.querySelectorAll('.cp-btn').forEach(b=>b.classList.remove('active'));
  el.classList.add('active');
  document.getElementById('clearCustomRange').classList.toggle('show',p==='custom');
  updateClearSummary();
}
function setClearType(t,el){
  _clearType=t;
  document.querySelectorAll('.ct-btn').forEach(b=>b.classList.remove('active'));
  el.classList.add('active');
  updateClearSummary();
}
function updateClearSummary(){
  const pLabels={today:'Aaj',week:'Is Hafte',month:'Is Maah',year:'Is Saal',custom:'Custom Range'};
  const tLabels={expenses:'Expenses',salary:'Salaries',advances:'Advances',all:'Sab kuch (Expenses + Salary + Advances)'};
  document.getElementById('clearSummaryText').textContent=`${pLabels[_clearPeriod]} ki ${tLabels[_clearType]}`;
}
async function submitClear(){
  document.getElementById('clearErr').textContent='';
  const fromD=document.getElementById('clearFrom').value;
  const toD=document.getElementById('clearTo').value;
  if(_clearPeriod==='custom'&&(!fromD||!toD)){document.getElementById('clearErr').textContent='Dono dates chunein.';return;}
  if(!confirm('Pakka delete karein? Yeh wapis nahi ho sakta.'))return;
  const fd=new FormData();
  fd.append('action','clear_records');fd.append('clear_type',_clearType);fd.append('period',_clearPeriod);
  fd.append('from_date',fromD);fd.append('to_date',toD);
  try{
    const res=await fetch('expenses.php',{method:'POST',body:fd});
    const d=await res.json();
    if(d.success){toast(`${d.deleted} records delete ho gaye!`,'ok');closeModal('clearModal');setTimeout(()=>location.reload(),700);}
    else document.getElementById('clearErr').textContent=d.message||'Error';
  }catch(e){document.getElementById('clearErr').textContent='Server error.';}
}

/* View Receipt */
function viewReceipt(path){
  document.getElementById('rcptImg').src=path;
  document.getElementById('rcptDl').href=path;
  openModal('rcptModal');
}

/* Keyboard shortcuts */
const SC={F1:'dashboard.php',F2:'student.php',F3:'employee.php',F4:'fee.php',F5:'polio.php',F6:'record.php',F7:'attendance.php',F8:'results.php',F9:'expenses.php',F10:'change.php',F11:'logout.php'};
document.addEventListener('keydown',e=>{
  if(['INPUT','TEXTAREA','SELECT'].includes(document.activeElement.tagName))return;
  if(SC[e.key]){e.preventDefault();location.href=SC[e.key];}
});
</script>
</body>
</html>