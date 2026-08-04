<?php
// record.php
require_once __DIR__ . '/logic/license.php';
lic_gate();
require_once(__DIR__ . '/logic/connection.php');
require_once(__DIR__ . '/logic/fee_helpers.php');
session_start();
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
feeEnsureColumns($conn);

try {
    $existingCols = [];
    foreach ($conn->query("PRAGMA table_info(students)") as $c) $existingCols[] = $c['name'];
    if (!in_array('status', $existingCols))       $conn->exec("ALTER TABLE students ADD COLUMN status TEXT DEFAULT 'active'");
    if (!in_array('section_name', $existingCols)) $conn->exec("ALTER TABLE students ADD COLUMN section_name TEXT DEFAULT ''");
    if (!in_array('due_amount', $existingCols))   $conn->exec("ALTER TABLE students ADD COLUMN due_amount REAL DEFAULT 0.0");
} catch(Exception $e) { /* non-fatal */ }

$user     = $_SESSION['fullname'] ?? 'Admin';
$initials = strtoupper(mb_substr($user, 0, 2));
$today    = date('Y-m-d');
$currentYear = (int)date('Y');

// ── Helper: parse extra charges from a fee_payment row ───────────────────
// fee.php saves: extra_dues_title = "Paper Money, Pencil Charges"
// and notes may contain "Extra: Paper Money: Rs 200, Pencil Charges: Rs 100"
// We parse what we can; fallback to single row.
function parseExtras(array $row): array {
    return feeParseExtrasFromRow($row);
}

// ── AJAX: Get fee detail ──────────────────────────────────────────────────
if (isset($_GET['fee_detail'])) {
    header('Content-Type: application/json');
    $pid = (int)$_GET['fee_detail'];
    $row = $conn->query(
        "SELECT fp.*, s.name AS student_name, s.father_name, s.class_name, s.section_name,
                s.roll_no, s.contact, s.id AS sid
         FROM fee_payments fp
         JOIN students s ON s.id = fp.student_id
         WHERE fp.id = $pid"
    )->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $row['extras_parsed'] = parseExtras($row);
        if (!empty($row['family_batch_id'])) {
            $row['family_batch'] = feeBuildFamilyBatchSummary($conn, $row['family_batch_id'], (int)$row['student_id']);
        }
    }
    echo json_encode($row ?: null);
    exit;
}

// ── AJAX: Edit paid amount ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='edit_paid') {
    header('Content-Type: application/json');
    try {
        $pid     = (int)$_POST['payment_id'];
        $newPaid = (float)$_POST['new_paid'];
        $row = $conn->query("SELECT * FROM fee_payments WHERE id=$pid")->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['ok'=>false,'error'=>'Record nahi mila']); exit; }
        $net    = (float)$row['net_amount'];
        $newRem = max(0, $net - $newPaid);
        $conn->prepare("UPDATE fee_payments SET amount_paid=?, remaining_due=? WHERE id=?")->execute([$newPaid, $newRem, $pid]);
        $conn->prepare("UPDATE students SET due_amount=? WHERE id=?")->execute([$newRem, $row['student_id']]);
        echo json_encode(['ok'=>true,'new_paid'=>$newPaid,'new_remaining'=>$newRem]);
    } catch(Exception $e){ echo json_encode(['ok'=>false,'error'=>$e->getMessage()]); }
    exit;
}

// ── AJAX: Collect remaining ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='collect_remaining') {
    header('Content-Type: application/json');
    try {
        $pid        = (int)$_POST['payment_id'];
        $collectAmt = (float)$_POST['collect_amount'];
        $method     = trim($_POST['payment_method']) ?: 'Cash';
        $payDate    = trim($_POST['payment_date']) ?: $today;
        $notes      = trim($_POST['notes']);
        $row = $conn->query("SELECT * FROM fee_payments WHERE id=$pid")->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['ok'=>false,'error'=>'Record nahi mila']); exit; }
        $newPaid = (float)$row['amount_paid'] + $collectAmt;
        $newRem  = max(0, (float)$row['net_amount'] - $newPaid);
        $conn->prepare("UPDATE fee_payments SET amount_paid=?, remaining_due=? WHERE id=?")->execute([$newPaid, $newRem, $pid]);
        $conn->prepare("UPDATE students SET due_amount=? WHERE id=?")->execute([$newRem, $row['student_id']]);
        $lastR  = (int)$conn->query("SELECT MAX(CAST(receipt_no AS INTEGER)) FROM fee_payments")->fetchColumn();
        $rcptNo = str_pad($lastR + 1, 5, '0', STR_PAD_LEFT);
        $payMonth = date('Y-m', mktime(0,0,0,$row['fee_month'],1,$row['fee_year']));
        $conn->prepare("INSERT INTO fee_payments
            (receipt_no,student_id,fee_month,fee_year,monthly_fee,previous_due,
             extra_dues_title,extra_dues_amount,discount_amount,gross_amount,net_amount,
           amount_paid,remaining_due,payment_method,notes,payment_month,payment_date,payment_type)
          VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
          ->execute([
            $rcptNo,
            $row['student_id'],
            $row['fee_month'],
            $row['fee_year'],
            0,
            0,
            'Recovered Outstanding Balance',
            $collectAmt,
            0,
            $collectAmt,
            $collectAmt,
            $collectAmt,
            0,
            $method,
            $notes,
            $payMonth,
            $payDate,
            'remaining',
          ]);
        echo json_encode(['ok'=>true,'receipt_no'=>$rcptNo,'new_remaining'=>$newRem,'collect_amt'=>$collectAmt,'method'=>$method,'pay_date'=>$payDate]);
    } catch(Exception $e){ echo json_encode(['ok'=>false,'error'=>$e->getMessage()]); }
    exit;
}

// ── AJAX: Clear year ──────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='clear_year') {
    header('Content-Type: application/json');
    try {
        $year = (int)$_POST['year'];
        $conn->exec('BEGIN TRANSACTION');
        $conn->prepare('DELETE FROM class_extra_due_exclusions WHERE extra_due_id IN (SELECT id FROM class_extra_dues WHERE fee_year=?)')
            ->execute([$year]);
        $conn->prepare('DELETE FROM class_extra_dues WHERE fee_year=?')->execute([$year]);
        $conn->prepare('DELETE FROM fee_payments WHERE fee_year=?')->execute([$year]);
        feeRecalculateAllStudentDues($conn);
        $conn->exec('COMMIT');
        echo json_encode(['ok' => true]);
    } catch (Exception $e) {
        try { $conn->exec('ROLLBACK'); } catch (Exception $x) {}
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ── GET params ────────────────────────────────────────────────────────────
$activeClass = trim($_GET['class'] ?? '');
$selYear     = (int)($_GET['year']  ?? $currentYear);
$search_roll = trim($_GET['roll']   ?? '');
$search_name = trim($_GET['name']   ?? '');
$viewMode    = trim($_GET['view']   ?? 'monthly');

$classRows  = $conn->query("SELECT * FROM classes ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
$allClasses = array_column($classRows, 'name');

$monthsShort = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
$monthsFull  = ['January','February','March','April','May','June','July','August','September','October','November','December'];

// ── Load students ─────────────────────────────────────────────────────────
$students = [];
$payments = [];
$occasionalPayments = [];

if ($activeClass !== '' || $search_roll !== '' || $search_name !== '') {
    $where = ["(s.status = 'active' OR s.status IS NULL)"]; $p = [];
    if ($activeClass !== '') { $where[] = "s.class_name=?"; $p[] = $activeClass; }
    if ($search_roll !== '') { $where[] = "s.roll_no=?";    $p[] = (int)$search_roll; }
    if ($search_name !== '') { $where[] = "(s.name LIKE ? OR s.father_name LIKE ?)"; $p[] = "%$search_name%"; $p[] = "%$search_name%"; }
    $st = $conn->prepare("SELECT * FROM students AS s WHERE ".implode(' AND ',$where)." ORDER BY s.class_name, CAST(s.roll_no AS INTEGER)");
    $st->execute($p);
    $students = $st->fetchAll(PDO::FETCH_ASSOC);

    if ($students) {
        $sids = array_column($students, 'id');
        $in   = implode(',', array_map('intval', $sids));
        $rows = $conn->query("SELECT * FROM fee_payments WHERE student_id IN ($in) AND fee_year=$selYear ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $sid = $r['student_id'];
            $ptype = $r['payment_type'] ?? 'monthly';
            if ($ptype === 'occasional') {
                if (!isset($occasionalPayments[$sid])) $occasionalPayments[$sid] = [];
                $occasionalPayments[$sid][] = $r;
                continue;
            }
            $mo = (int)$r['fee_month'];
            if ($mo >= 1 && $mo <= 12 && !isset($payments[$sid][$mo])) {
                $payments[$sid][$mo] = $r;
            }
        }
    }
}

$totalStudents = count($students);
$totalPaid = 0; $totalPartial = 0; $totalUnpaid = 0;

$allOccasional = [];
if ($viewMode === 'occasional') {
    $occWhere = "fp.fee_year=$selYear AND COALESCE(fp.payment_type,'monthly')='occasional'";
  if ($activeClass !== '') {
        $occSt = $conn->prepare("SELECT fp.*, s.name AS student_name, s.father_name, s.class_name, s.section_name, s.roll_no, s.contact
            FROM fee_payments fp JOIN students s ON s.id=fp.student_id
            WHERE $occWhere AND s.class_name=? ORDER BY fp.payment_date DESC, fp.id DESC");
        $occSt->execute([$activeClass]);
    } elseif ($search_roll !== '' || $search_name !== '') {
        $ow = [$occWhere]; $op = [];
        if ($search_roll !== '') { $ow[] = 's.roll_no=?'; $op[] = (int)$search_roll; }
        if ($search_name !== '') { $ow[] = '(s.name LIKE ? OR s.father_name LIKE ?)'; $op[] = "%$search_name%"; $op[] = "%$search_name%"; }
        $occSt = $conn->prepare("SELECT fp.*, s.name AS student_name, s.father_name, s.class_name, s.section_name, s.roll_no, s.contact
            FROM fee_payments fp JOIN students s ON s.id=fp.student_id
            WHERE ".implode(' AND ', $ow)." ORDER BY fp.payment_date DESC, fp.id DESC");
        $occSt->execute($op);
    } else {
        $occSt = $conn->query("SELECT fp.*, s.name AS student_name, s.father_name, s.class_name, s.section_name, s.roll_no, s.contact
            FROM fee_payments fp JOIN students s ON s.id=fp.student_id
            WHERE $occWhere ORDER BY fp.payment_date DESC, fp.id DESC");
    }
    $allOccasional = $occSt ? $occSt->fetchAll(PDO::FETCH_ASSOC) : [];
    foreach ($allOccasional as &$or) {
        $or['extras_parsed'] = parseExtras($or);
    }
    unset($or);
}

if ($viewMode === 'monthly') {
foreach ($students as $s) {
    if (!isset($payments[$s['id']])) { $totalUnpaid += 12; continue; }
    $sp = $payments[$s['id']] ?? [];
    for ($m = 1; $m <= 12; $m++) {
        $fp = $sp[$m] ?? null;
        if ($fp) {
            $rem = (float)($fp['remaining_due'] ?? 0);
            $pd  = (float)($fp['amount_paid']   ?? 0);
            if ($rem == 0)   $totalPaid++;
            elseif ($pd > 0) $totalPartial++;
            else             $totalUnpaid++;
        } else { $totalUnpaid++; }
    }
}
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Fee Records — Your School Name</title>
<style>
:root{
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
  --shadow-sm:0 1px 2px rgba(15,23,42,.05);
  --sb-bg:#0f172a;--sb-text:#64748b;--sb-hover:rgba(255,255,255,.06);
  --sb-active:rgba(29,110,245,.14);--sb-active-t:#93c5fd;
  --sb-divider:rgba(255,255,255,.05);--sb-user-bg:rgba(255,255,255,.04);
}
[data-theme="dark"]{
  --bg:#0c111b;--surface:#141c2b;--surface-alt:#111827;
  --border:#1e293b;--border-dim:#0f172a;
  --text:#e2e8f0;--text-2:#94a3b8;--text-3:#475569;
  --shadow-sm:0 1px 2px rgba(0,0,0,.3);
  --sb-bg:#080d17;--sb-text:#475569;--sb-hover:rgba(255,255,255,.04);
  --sb-active:rgba(29,110,245,.18);--sb-active-t:#60a5fa;
  --sb-divider:rgba(255,255,255,.04);--sb-user-bg:rgba(255,255,255,.03);
  --blue-dim:rgba(29,110,245,.12);--green-dim:rgba(21,128,61,.12);
  --amber-dim:rgba(180,83,9,.12);--red-dim:rgba(185,28,28,.12);
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
html,body{height:100%;overflow:hidden;}
body{font-family:var(--font-ui);font-size:13px;line-height:1.5;background:var(--bg);color:var(--text);display:flex;-webkit-font-smoothing:antialiased;}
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
.pg{flex:1;display:flex;flex-direction:column;min-height:0;overflow:hidden;}
.ctrl{padding:10px 16px 8px;background:var(--surface);border-bottom:1px solid var(--border);flex-shrink:0;}
.ctrl-r1{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:9px;}
.lbl{font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.6px;color:var(--text-3);white-space:nowrap;}
.fi{height:30px;padding:0 9px;border:1.5px solid var(--border);border-radius:var(--radius);font-size:12px;font-family:var(--font-ui);background:var(--surface);color:var(--text);outline:none;transition:border-color .15s;}
.fi:focus{border-color:var(--blue);}
.btn-del{height:30px;padding:0 12px;background:var(--red-dim);color:var(--red);border:1.5px solid var(--red);border-radius:var(--radius);font-size:11px;font-weight:700;cursor:pointer;display:flex;align-items:center;gap:5px;white-space:nowrap;transition:all .13s;}
.btn-del:hover{background:var(--red);color:#fff;}
.sep{width:1px;height:22px;background:var(--border);flex-shrink:0;}
.cls-row{display:flex;align-items:center;gap:8px;margin-bottom:9px;flex-wrap:wrap;}
.pills{display:flex;gap:5px;flex-wrap:wrap;flex:1;}
.pill{padding:5px 12px;border-radius:20px;font-size:12px;font-weight:700;text-decoration:none;border:1.5px solid var(--border);color:var(--text-2);background:var(--surface);transition:all .12s;white-space:nowrap;}
.pill:hover{border-color:var(--blue);color:var(--blue);}
.pill.act{background:var(--blue);border-color:var(--blue);color:#fff;}
.pill-clr{border-color:rgba(185,28,28,.3)!important;color:var(--red)!important;}
.pill-clr:hover{background:var(--red-dim)!important;}
.srch-row{display:flex;align-items:center;gap:8px;flex-wrap:wrap;}
.si{height:30px;padding:0 10px;border:1.5px solid var(--border);border-radius:var(--radius);font-size:12px;font-family:var(--font-ui);background:var(--surface);color:var(--text);outline:none;transition:border-color .15s;}
.si:focus{border-color:var(--blue);}
.si::placeholder{color:var(--text-3);}
.btn-srch{height:30px;padding:0 14px;background:var(--blue);color:#fff;border:none;border-radius:var(--radius);font-size:11.5px;font-weight:700;cursor:pointer;display:flex;align-items:center;gap:5px;transition:background .13s;}
.btn-clr{height:30px;padding:0 12px;background:var(--surface-alt);color:var(--text-2);border:1.5px solid var(--border);border-radius:var(--radius);font-size:11px;font-weight:700;cursor:pointer;transition:all .12s;text-decoration:none;display:flex;align-items:center;}
.btn-clr:hover{border-color:var(--red);color:var(--red);}
.cbar{flex-shrink:0;display:flex;align-items:center;justify-content:space-between;padding:7px 16px;background:var(--surface);border-top:1px solid var(--border);border-bottom:1px solid var(--border);}
.cbar-l{font-size:12.5px;font-weight:700;color:var(--text);}
.cbar-l b{color:var(--blue);}
.tbl-zone{flex:1;overflow:auto;min-height:0;}
.tbl-zone::-webkit-scrollbar{width:5px;height:5px;}
.tbl-zone::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}
table{border-collapse:collapse;width:100%;min-width:1150px;}
thead th{position:sticky;top:0;z-index:5;background:var(--surface-alt);border-bottom:2px solid var(--border);padding:8px 10px;font-size:9.5px;font-weight:800;text-transform:uppercase;letter-spacing:.6px;color:var(--text-3);text-align:left;white-space:nowrap;}
thead th.mc{text-align:center;width:72px;}
thead th:first-child{width:36px;text-align:center;}
thead th.rh{width:52px;text-align:center;}
tbody tr.grp{background:linear-gradient(90deg,var(--blue-dim),transparent);}
tbody tr.grp td{padding:5px 10px;font-size:10px;font-weight:800;color:var(--blue);letter-spacing:.4px;}
tbody tr{border-bottom:1px solid var(--border-dim);transition:background .08s;}
tbody tr:not(.grp):hover{background:var(--blue-dim);}
tbody td{padding:7px 10px;font-size:12px;vertical-align:middle;}
tbody td:first-child{text-align:center;font-family:var(--font-mono);font-size:11px;color:var(--text-3);}
.td-roll{text-align:center;font-family:var(--font-mono);font-size:11px;font-weight:700;color:var(--text-2);}
.td-av{width:26px;height:26px;border-radius:50%;background:var(--blue-dim);display:inline-flex;align-items:center;justify-content:center;font-size:9px;font-weight:800;color:var(--blue);}
.td-nm{font-size:12px;font-weight:700;}
.td-sub{font-size:10px;color:var(--text-3);}
.nm-wrap{display:flex;align-items:center;gap:7px;}
.mc-td{text-align:center;padding:5px 3px;}
.mb{display:inline-flex;align-items:center;justify-content:center;min-width:60px;height:22px;border-radius:20px;font-size:9.5px;font-weight:800;cursor:pointer;border:1.5px solid transparent;transition:all .12s;letter-spacing:.2px;}
.mb.paid{background:var(--green-dim);color:var(--green);border-color:rgba(21,128,61,.2);}
.mb.paid:hover{background:var(--green);color:#fff;}
.mb.unpaid{background:var(--red-dim);color:var(--red);border-color:rgba(185,28,28,.15);}
.mb.unpaid:hover{background:var(--red);color:#fff;}
.mb.partial{background:var(--amber-dim);color:var(--amber);border-color:rgba(180,83,9,.2);}
.mb.partial:hover{background:var(--amber);color:#fff;}
.mb.occ{background:var(--purple-dim);color:var(--purple);border-color:rgba(124,58,237,.2);}
.mb.occ:hover{background:var(--purple);color:#fff;}
.empty{display:flex;flex-direction:column;align-items:center;justify-content:center;padding:70px 20px;gap:8px;color:var(--text-3);}
.empty svg{width:40px;height:40px;fill:var(--border);margin-bottom:6px;}
.empty p{font-size:13px;font-weight:700;color:var(--text-2);}
.empty small{font-size:12px;}
/* POPUP */
.ov{position:fixed;inset:0;background:rgba(8,13,23,.72);z-index:600;display:flex;align-items:center;justify-content:center;opacity:0;pointer-events:none;transition:opacity .18s;backdrop-filter:blur(3px);}
.ov.open{opacity:1;pointer-events:all;}
.popup{background:var(--surface);border-radius:14px;box-shadow:0 20px 70px rgba(0,0,0,.35);width:440px;max-width:calc(100vw - 24px);max-height:calc(100vh - 32px);overflow-y:auto;transform:translateY(14px) scale(.97);transition:transform .2s cubic-bezier(.34,1.56,.64,1),opacity .2s;opacity:0;}
.popup::-webkit-scrollbar{width:3px;}
.popup::-webkit-scrollbar-thumb{background:var(--border);}
.ov.open .popup{transform:none;opacity:1;}
.pop-hd{padding:15px 18px 13px;border-bottom:1px solid var(--border);display:flex;align-items:flex-start;justify-content:space-between;gap:8px;}
.pop-ttl{font-size:14px;font-weight:800;color:var(--text);}
.pop-sub{font-size:11px;color:var(--text-3);margin-top:2px;}
.pop-cls{width:28px;height:28px;border-radius:50%;background:var(--surface-alt);border:1px solid var(--border);display:flex;align-items:center;justify-content:center;cursor:pointer;color:var(--text-3);font-size:13px;transition:all .12s;flex-shrink:0;}
.pop-cls:hover{background:var(--red-dim);color:var(--red);border-color:var(--red);}
.pop-body{padding:16px 18px 18px;}
.fd-hd{font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.7px;color:var(--text-3);margin-bottom:9px;display:flex;align-items:center;gap:5px;}
.fd-hd svg{width:11px;height:11px;fill:var(--blue);}
.fd-row{display:flex;align-items:center;justify-content:space-between;padding:7px 0;border-bottom:1px solid var(--border-dim);}
.fd-lbl{font-size:13px;font-weight:600;color:var(--text-2);}
.fd-val{font-size:14px;font-weight:800;font-family:var(--font-mono);color:var(--text);}
.fd-val.gr{color:var(--green);}
.fd-val.rd{color:var(--red);}
.fd-val.bl{color:var(--blue);}
.fd-val.am{color:var(--amber);}
.fd-total{display:flex;align-items:center;justify-content:space-between;padding:9px 12px;background:var(--blue-dim);border-radius:var(--radius);margin:4px 0;}
.fd-total .fd-lbl{font-weight:800;color:var(--text);}
.fd-total .fd-val{font-size:15px;}
.paid-row{display:flex;align-items:center;justify-content:space-between;padding:9px 0;border-top:2px solid var(--border);}
.paid-lbl{font-size:13px;font-weight:700;color:var(--text-2);}
.paid-right{display:flex;align-items:center;gap:8px;}
.paid-val{font-size:14px;font-weight:800;font-family:var(--font-mono);color:var(--green);}
.paid-inp{height:30px;padding:0 8px;border:1.5px solid var(--blue);border-radius:var(--radius);font-size:13px;font-weight:700;font-family:var(--font-mono);width:110px;background:var(--blue-dim);color:var(--text);outline:none;display:none;}
.btn-edit{height:26px;padding:0 10px;background:var(--blue-dim);color:var(--blue);border:1.5px solid rgba(29,110,245,.3);border-radius:20px;font-size:10px;font-weight:800;cursor:pointer;transition:all .12s;}
.btn-edit:hover{background:var(--blue);color:#fff;}
.btn-save{height:26px;padding:0 10px;background:var(--green-dim);color:var(--green);border:1.5px solid rgba(21,128,61,.3);border-radius:20px;font-size:10px;font-weight:800;cursor:pointer;transition:all .12s;display:none;}
.btn-save:hover{background:var(--green);color:#fff;}
.rem-row{display:flex;align-items:center;justify-content:space-between;padding:8px 0 12px;}
.rem-lbl{font-size:13px;font-weight:700;color:var(--text-2);}
.rem-val.has{font-size:14px;font-weight:800;font-family:var(--font-mono);color:var(--red);}
.rem-val.ok{font-size:14px;font-weight:800;font-family:var(--font-mono);color:var(--green);}
.cbox{background:var(--amber-dim);border:1.5px solid rgba(180,83,9,.25);border-radius:var(--radius);padding:13px 14px;margin-bottom:12px;}
.cb-t{font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.6px;color:var(--amber);margin-bottom:9px;}
.cb-g{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:9px;}
.cbf{display:flex;flex-direction:column;gap:3px;}
.cbf label{font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text-3);}
.cb-in{height:32px;padding:0 9px;border:1.5px solid var(--border);border-radius:var(--radius);font-size:13px;font-weight:700;font-family:var(--font-mono);background:var(--surface);color:var(--text);outline:none;width:100%;}
.cb-in:focus{border-color:var(--amber);box-shadow:0 0 0 3px rgba(180,83,9,.1);}
.cb-in.t{font-size:12px;font-family:var(--font-ui);font-weight:600;}
.btn-cfm{width:100%;height:40px;background:linear-gradient(135deg,#b45309,#d97706);color:#fff;border:none;border-radius:var(--radius);font-size:13px;font-weight:800;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:7px;transition:all .13s;box-shadow:0 2px 8px rgba(180,83,9,.2);}
.btn-cfm:hover{transform:translateY(-1px);box-shadow:0 4px 14px rgba(180,83,9,.3);}
.btn-cfm svg{width:14px;height:14px;fill:#fff;}
.acts{display:flex;flex-direction:column;gap:7px;margin-top:4px;}
.acts-row{display:grid;grid-template-columns:1fr 1fr;gap:7px;}
.bact{width:100%;height:40px;border-radius:var(--radius);border:none;font-size:12.5px;font-weight:700;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:7px;transition:all .13s;}
.bact svg{width:14px;height:14px;fill:currentColor;}
.bact.blue{background:var(--blue);color:#fff;}.bact.blue:hover{filter:brightness(1.1);}
.bact.green{background:var(--green-dim);color:var(--green);border:1.5px solid rgba(21,128,61,.2);}.bact.green:hover{background:var(--green);color:#fff;}
.bact.grey{background:var(--surface-alt);color:var(--text-2);border:1.5px solid var(--border);}.bact.grey:hover{border-color:var(--blue);color:var(--blue);}
.bact.back{background:var(--surface-alt);color:var(--text-3);border:1.5px solid var(--border);}.bact.back:hover{color:var(--text-2);}
/* Family member card inside popup — gives each student a visually distinct block */
.fam-member{border:1px solid var(--border);border-radius:var(--radius);padding:10px 12px;margin-bottom:8px;background:var(--surface-alt);}
.fam-member.focus{background:var(--blue-dim);border-color:rgba(29,110,245,.25);}
.fam-member-name{font-size:12.5px;font-weight:800;color:var(--text);margin-bottom:6px;display:flex;align-items:center;justify-content:space-between;}
.fam-member-cls{font-size:10px;font-weight:700;color:var(--text-3);text-transform:none;}
.fam-row{display:flex;align-items:center;justify-content:space-between;padding:3px 0;font-size:12px;}
.fam-row .fl{color:var(--text-2);font-weight:600;}
.fam-row .fv{font-weight:800;font-family:var(--font-mono);color:var(--text);}
.fam-row .fv.extra{color:var(--amber);}
.fam-row .fv.disc{color:var(--green);}
.fam-row.total{border-top:1.5px solid var(--border);margin-top:4px;padding-top:6px;}
.fam-row.total .fl,.fam-row.total .fv{font-weight:800;color:var(--blue);}
.fam-row.paidline .fv{color:var(--green);}
/* RECEIPT print */
#rcp{display:none;}
@media print{
*{-webkit-print-color-adjust:exact;print-color-adjust:exact;}
body>*:not(#rcp){display:none!important;}
@page thermal-size{size:80mm auto;margin:2mm 3mm;}
@page a4-size{size:A4 portrait;margin:10mm;}
#rcp.rcp-thermal{display:block!important;page:thermal-size;width:80mm;max-width:80mm;margin:0 auto;padding:2mm 3mm 4mm;font-family:'Segoe UI',Arial,sans-serif;color:#000;font-size:9pt;line-height:1.4;}
#rcp.rcp-a4{display:block!important;width:100%;margin:0;padding:0;font-family:'Segoe UI',Arial,sans-serif;color:#000;font-size:10pt;line-height:1.45;}
#rcp.rcp-a4 .a4-page{page:a4-size;page-break-after:always;box-sizing:border-box;padding:0;}
#rcp.rcp-a4 .a4-page:last-child{page-break-after:auto;}
.a4-head{text-align:center;padding-bottom:5mm;margin-bottom:4mm;border-bottom:2px solid #000;}
.a4-head .rcp-school{font-size:18pt;font-weight:900;}
.a4-head .rcp-tagline{font-size:9pt;color:#444;margin-top:2px;}
.a4-head .rcp-rcpt{font-size:10pt;font-weight:700;margin-top:4px;color:#1d6ef5;}
.a4-meta{display:flex;justify-content:space-between;gap:8mm;margin-bottom:4mm;font-size:9.5pt;}
.a4-meta strong{font-weight:800;}
.a4-page-no{text-align:right;font-size:8pt;color:#666;margin-bottom:2mm;}
.a4-students-grid{display:grid;grid-template-columns:1fr 1fr;gap:4mm;margin:3mm 0;}
.a4-student-card{border:1px solid #c7d2fe;border-radius:4px;padding:3mm;background:#fafbff;break-inside:avoid;page-break-inside:avoid;}
.a4-student-card.focus{background:#eef4ff;border-color:#93c5fd;}
.a4-student-card .fam-name{font-size:11pt;font-weight:900;margin-bottom:1mm;}
.a4-student-card .fam-meta{font-size:8pt;color:#555;margin-bottom:2mm;}
.a4-totals-wrap{margin-top:5mm;padding-top:3mm;border-top:2px solid #000;}
.rcp-head{text-align:center;padding-bottom:4mm;margin-bottom:4mm;border-bottom:2px solid #000;}
.rcp-school{font-size:14pt;font-weight:900;letter-spacing:.5px;}
.rcp-tagline{font-size:7.5pt;color:#555;margin-top:2px;text-transform:uppercase;letter-spacing:.8px;}
.rcp-rcpt{font-size:8pt;font-weight:700;margin-top:5px;color:#1d6ef5;}
.rcp-reprint{display:inline-block;font-size:7pt;font-weight:800;text-transform:uppercase;color:#b91c1c;background:#fee2e2;border:1px solid #fca5a5;border-radius:3px;padding:1px 5px;margin-left:4px;}
.rcp-stu{background:#f5f8ff;border:1px solid #dde6ff;border-radius:3px;padding:3mm 4mm;margin-bottom:3mm;}
.rcp-stu-name{font-size:11pt;font-weight:900;}
.rcp-stu-meta{font-size:7.5pt;color:#444;margin-top:2px;}
.rcp-sec{font-size:7pt;font-weight:800;text-transform:uppercase;letter-spacing:.8px;color:#1d6ef5;margin:3mm 0 1.5mm;border-bottom:1px solid #dde6ff;padding-bottom:1mm;}
.rcp-row{display:flex;justify-content:space-between;align-items:baseline;padding:1.5mm 0;border-bottom:1px dotted #e0e0e0;font-size:8.5pt;}
.rcp-row:last-child{border-bottom:none;}
.rcp-row .lbl{color:#333;}
.rcp-row .val{font-weight:700;font-family:'Consolas',monospace;}
.rcp-net{display:flex;justify-content:space-between;align-items:center;background:#eef2ff;border:1.5px solid #c7d2fe;border-radius:3px;padding:2.5mm 4mm;margin:2.5mm 0;}
.rcp-net .lbl{font-size:9pt;font-weight:800;}
.rcp-net .val{font-size:12pt;font-weight:900;font-family:'Consolas',monospace;color:#1d6ef5;}
.rcp-paid-row{display:flex;justify-content:space-between;align-items:baseline;padding:1.5mm 0;font-size:8.5pt;}
.rcp-paid-row .val{font-weight:700;font-family:'Consolas',monospace;color:#15803d;}
.rcp-due-box{display:flex;justify-content:space-between;align-items:center;background:#fff1f1;border:1.5px solid #fca5a5;border-radius:3px;padding:2.5mm 4mm;margin-top:2mm;}
.rcp-due-box .lbl{font-size:9pt;font-weight:800;color:#b91c1c;}
.rcp-due-box .val{font-size:12pt;font-weight:900;font-family:'Consolas',monospace;color:#b91c1c;}
.rcp-clear-box{text-align:center;background:#f0fdf4;border:1.5px solid #86efac;border-radius:3px;padding:2.5mm 4mm;margin-top:2mm;font-size:9pt;font-weight:800;color:#15803d;}
.rcp-sig{display:flex;justify-content:space-between;margin-top:6mm;font-size:7.5pt;gap:10mm;}
.rcp-sig div{flex:1;border-top:1px solid #000;padding-top:2mm;text-align:center;}
.rcp-footer{text-align:center;font-size:7pt;color:#999;margin-top:5mm;padding-top:3mm;border-top:1px solid #e0e0e0;}
.fam-line{display:flex;justify-content:space-between;gap:8px;font-size:8pt;padding:1mm 0;border-bottom:1px dotted #e7e7e7;}
.fam-line:last-child{border-bottom:none;}
.fam-line .lbl{color:#333;}
.fam-line .val{font-weight:700;font-family:'Consolas',monospace;text-align:right;}
.fam-line.total{background:#eef4ff;border-top:1px solid #c7d2fe;border-bottom:1px solid #c7d2fe;padding:1.4mm 0;margin-top:1mm;}
.fam-line.due .val{color:#b91c1c;}
.fam-line.clear .val{color:#15803d;}
}
#toast{position:fixed;bottom:18px;right:18px;background:var(--text);color:var(--surface);padding:8px 14px;border-radius:var(--radius);font-size:12px;font-weight:600;opacity:0;pointer-events:none;transition:opacity .2s;z-index:999;box-shadow:0 4px 14px rgba(0,0,0,.2);}
#toast.on{opacity:1;}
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
    <a href="employee.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M16 11c1.66 0 2.67-1.34 2.67-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.67-1.34 2.67-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg><span>Employee Base</span></div><span class="kbd">F3</span></a>
    <a href="fee.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg><span>Fee Collection</span></div><span class="kbd">F4</span></a>
    <a href="polio.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-7 3c1.93 0 3.5 1.57 3.5 3.5S13.93 13 12 13s-3.5-1.57-3.5-3.5S10.07 6 12 6zm7 13H5v-.23c0-.62.28-1.2.76-1.58C7.47 15.82 9.64 15 12 15s4.53.82 6.24 2.19c.48.38.76.97.76 1.58V19z"/></svg><span>Age Filter List</span></div><span class="kbd">F5</span></a>
    <div class="sb-group-label">Management</div>
    <a href="record.php" class="sb-link active"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8l-6-6zm4 18H6V4h7v5h5v11z"/></svg><span>Records</span></div><span class="kbd">F6</span></a>
    <a href="attendance.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg><span>Attendance</span></div><span class="kbd">F7</span></a>
    <a href="results.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M19 3H5a2 2 0 00-2 2v14a2 2 0 002 2h14c1.1 0 2-.9 2-2V5a2 2 0 00-2-2zm-7 14l-5-5 1.41-1.41L12 14.17l7.59-7.59L21 8l-9 9z"/></svg><span>Results</span></div><span class="kbd">F8</span></a>
    <a href="expenses.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M4 6h16v2H4zm2 5h12v2H6zm3 5h6v2H9z"/></svg><span>Expenses</span></div><span class="kbd">F9</span></a>
  </nav>
  <div class="sb-footer">
    <div class="sb-user">
      <div class="sb-avatar"><?= $initials ?></div>
      <div style="min-width:0"><div class="sb-user-name"><?= htmlspecialchars($user) ?></div><div class="sb-user-role">Administrator</div></div>
    </div>
    <a href="change.php" class="sb-action"><div class="sb-action-left"><svg class="sb-action-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M18 8h-1V6A5 5 0 007 6v2H6a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V10a2 2 0 00-2-2zm-6 9a2 2 0 110-4 2 2 0 010 4zm3.1-9H8.9V6a3.1 3.1 0 016.2 0v2z"/></svg><span>Change Password</span></div><span class="kbd">F10</span></a>
    <a href="logout.php" class="sb-action logout"><div class="sb-action-left"><svg class="sb-action-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M17 8l-1.41 1.41L17.17 11H9v2h8.17l-1.58 1.58L17 16l4-4-4-4zM5 5h7V3H5a2 2 0 00-2 2v14a2 2 0 002 2h7v-2H5V5z"/></svg><span>Logout</span></div><span class="kbd">F11</span></a>
  </div>
</aside>

<div class="main">
  <header class="topbar">
    <div>
      <div class="topbar-title">Fee Records</div>
      <div class="topbar-sub">
        <?php if($activeClass): ?>Class: <strong><?= htmlspecialchars($activeClass) ?></strong> &mdash; <?= $selYear ?>
        <?php else: ?>Class-wise fee history — <?= $selYear ?><?php endif; ?>
      </div>
    </div>
    <div class="topbar-right">
      <div class="date-chip" id="dateStr"></div>
      <div class="clock" id="clock">--:--:-- --</div>
      <div class="theme-pill" id="themePill">
        <div class="theme-pill-track"><div class="theme-pill-thumb"></div></div>
        <span id="themeLabel">Light</span>
      </div>
    </div>
  </header>

  <div class="pg">
    <div class="ctrl">
      <div class="ctrl-r1">
        <span class="lbl">Year:</span>
        <form method="GET" action="record.php" style="display:flex;gap:8px;align-items:center">
          <?php if($activeClass): ?><input type="hidden" name="class" value="<?=htmlspecialchars($activeClass)?>"> <?php endif; ?>
          <?php if($search_roll): ?><input type="hidden" name="roll" value="<?=htmlspecialchars($search_roll)?>"> <?php endif; ?>
          <?php if($search_name): ?><input type="hidden" name="name" value="<?=htmlspecialchars($search_name)?>"> <?php endif; ?>
          <?php if($viewMode): ?><input type="hidden" name="view" value="<?=htmlspecialchars($viewMode)?>"> <?php endif; ?>
          <select class="fi" name="year" onchange="this.form.submit()" style="width:82px">
            <?php for($y=$currentYear-3;$y<=$currentYear+1;$y++): ?>
            <option value="<?=$y?>" <?=$y===$selYear?'selected':''?>><?=$y?></option>
            <?php endfor; ?>
          </select>
        </form>
        <button class="btn-del" id="btnClearYear">
          <svg viewBox="0 0 24 24" style="width:11px;height:11px;fill:currentColor"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>
          Clear <?= $selYear ?> Records
        </button>
      </div>
      <div class="cls-row">
        <span class="lbl">Class:</span>
        <div class="pills">
          <?php foreach($classRows as $cr): ?>
          <a href="record.php?class=<?=urlencode($cr['name'])?>&year=<?=$selYear?>&view=<?=urlencode($viewMode)?>" class="pill <?= $activeClass===$cr['name']?'act':'' ?>"><?= htmlspecialchars($cr['name']) ?></a>
          <?php endforeach; ?>
          <?php if($activeClass||$search_roll||$search_name): ?>
          <a href="record.php?year=<?=$selYear?>&view=<?=urlencode($viewMode)?>" class="pill pill-clr">✕ Clear</a>
          <?php endif; ?>
        </div>
      </div>
      <form method="GET" action="record.php" class="srch-row">
        <input type="hidden" name="year" value="<?=$selYear?>">
        <input type="hidden" name="view" value="<?=htmlspecialchars($viewMode)?>">
        <?php if($activeClass): ?><input type="hidden" name="class" value="<?=htmlspecialchars($activeClass)?>"> <?php endif; ?>
        <span class="lbl">Search:</span>
        <input class="si" type="text" name="roll" placeholder="Roll #" style="width:74px" value="<?=htmlspecialchars($search_roll)?>">
        <input class="si" type="text" name="name" placeholder="Student ya walid ka naam..." style="width:220px" value="<?=htmlspecialchars($search_name)?>">
        <button type="submit" class="btn-srch"><svg viewBox="0 0 24 24" style="width:12px;height:12px;fill:#fff"><path d="M15.5 14h-.79l-.28-.27A6.471 6.471 0 0016 9.5 6.5 6.5 0 109.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg>Search</button>
        <?php if($search_roll||$search_name): ?><a href="record.php?year=<?=$selYear?><?=$activeClass?'&class='.urlencode($activeClass):''?>" class="btn-clr">✕ Clear</a><?php endif; ?>
      </form>
      <div class="ctrl-r1" style="margin-top:6px;">
        <span class="lbl">View:</span>
        <div class="pills">
          <?php
          $viewQs = "year=$selYear";
          if ($activeClass) $viewQs .= '&class=' . urlencode($activeClass);
          if ($search_roll) $viewQs .= '&roll=' . urlencode($search_roll);
          if ($search_name) $viewQs .= '&name=' . urlencode($search_name);
          ?>
          <a href="record.php?<?=$viewQs?>&view=monthly" class="pill <?= $viewMode==='monthly'?'act':'' ?>">Monthly Fees</a>
          <a href="record.php?<?=$viewQs?>&view=occasional" class="pill <?= $viewMode==='occasional'?'act':'' ?>">Occasional Charges</a>
        </div>
      </div>
    </div>

    <?php if($totalStudents > 0 || $activeClass || $search_roll || $search_name): ?>
    <div class="cbar">
      <div class="cbar-l">
        <?php if($activeClass): ?><b><?=htmlspecialchars($activeClass)?></b> &mdash;
        <?php elseif($search_roll||$search_name): ?>Search Results &mdash;
        <?php endif; ?>
        <b><?=$totalStudents?></b> student<?=$totalStudents!=1?'s':''?>
        <?php if($totalStudents>0): ?>, <?=$selYear?> fee history<?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <div class="tbl-zone">
      <?php if($viewMode==='occasional'): ?>
        <?php if(empty($allOccasional)): ?>
        <div class="empty"><svg viewBox="0 0 24 24"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg><p>No occasional charges for <?= $selYear ?></p><small>Tour and special charges appear here after collection</small></div>
        <?php else: ?>
        <table>
          <thead><tr><th>#</th><th>Date</th><th class="rh">Roll</th><th>Student</th><th>Class</th><th>Charge</th><th>Discount</th><th>Paid</th><th>Receipt</th></tr></thead>
          <tbody>
            <?php $oi=0; foreach($allOccasional as $or): $oi++; $ex=parseExtras($or); $chargeTitle=$ex[0]['title']??($or['extra_dues_title']??'Charge'); ?>
            <tr>
              <td><?=$oi?></td>
              <td><?=htmlspecialchars($or['payment_date']??'—')?></td>
              <td class="td-roll"><?=$or['roll_no']??'—'?></td>
              <td><div class="td-nm"><?=htmlspecialchars($or['student_name']??'—')?></div><div class="td-sub"><?=htmlspecialchars($or['father_name']??'—')?></div></td>
              <td><?=htmlspecialchars($or['class_name']??'—')?></td>
              <td>Rs <?=number_format((float)($or['gross_amount']??$or['extra_dues_amount']??0))?></td>
              <td><?= (float)($or['discount_amount']??0)>0 ? 'Rs '.number_format((float)$or['discount_amount']) : '—' ?></td>
              <td><strong>Rs <?=number_format((float)($or['amount_paid']??0))?></strong></td>
              <td><span class="mb occ" onclick="openPopup(<?=(int)$or['id']?>)">#<?=htmlspecialchars($or['receipt_no']??'—')?></span></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      <?php elseif($activeClass===''&&$search_roll===''&&$search_name===''): ?>
        <div class="empty"><svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8l-6-6zm4 18H6V4h7v5h5v11z"/></svg><p>Class chunein ya search karein</p><small>Upar class button click karein</small></div>
      <?php elseif($totalStudents===0): ?>
        <div class="empty"><svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg><p>Koi student nahi mila</p><small>Filter ya search change karein</small></div>
      <?php else: ?>
        <table>
          <thead><tr><th>#</th><th class="rh">Roll</th><th>Name</th><?php foreach($monthsShort as $m): ?><th class="mc"><?=$m?></th><?php endforeach; ?><th class="mc">Occ</th></tr></thead>
          <tbody>
            <?php $lastCls=null;$idx=0;foreach($students as $s): $idx++;$sp=$payments[$s['id']]??[];$occList=$occasionalPayments[$s['id']]??[];$av=strtoupper(mb_substr($s['name']??'?',0,2)); ?>
            <?php if(!$activeClass&&$s['class_name']!==$lastCls): $lastCls=$s['class_name']; ?>
            <tr class="grp"><td colspan="16">Class <?=htmlspecialchars($s['class_name'])?></td></tr>
            <?php endif; ?>
            <tr>
              <td><?=$idx?></td>
              <td class="td-roll"><?=$s['roll_no']??'—'?></td>
              <td><div class="nm-wrap"><div class="td-av"><?=htmlspecialchars($av)?></div><div><div class="td-nm"><?=htmlspecialchars($s['name'])?></div><div class="td-sub"><?=htmlspecialchars($s['father_name']??'—')?></div></div></div></td>
              <?php for($m=1;$m<=12;$m++):$fp=$sp[$m]??null;if($fp):$rem=(float)($fp['remaining_due']??0);$paid=(float)($fp['amount_paid']??0);if($rem===0.0):$cls2='paid';$lbl2='✓ Paid';elseif($paid>0):$cls2='partial';$lbl2='Partial';else:$cls2='unpaid';$lbl2='Not Paid';endif; ?>
              <td class="mc-td"><span class="mb <?=$cls2?>" onclick="openPopup(<?=$fp['id']?>)"><?=$lbl2?></span></td>
              <?php else: ?><td class="mc-td"><span class="mb unpaid" onclick="window.location='fee.php'">Not Paid</span></td>
              <?php endif;endfor; ?>
              <td class="mc-td">
                <?php if($occList): $latestOcc=end($occList); $occTotal=array_sum(array_map(fn($x)=>(float)$x['amount_paid'],$occList)); ?>
                <span class="mb occ" onclick="openPopup(<?=(int)$latestOcc['id']?>)" title="Rs <?=number_format($occTotal)?>"><?=count($occList)?> Occ</span>
                <?php else: ?><span style="color:var(--text-3);font-size:10px;">—</span><?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- FEE DETAIL POPUP -->
<div class="ov" id="overlay">
  <div class="popup" id="popup">
    <div class="pop-hd">
      <div><div class="pop-ttl" id="popTitle">Fee Details</div><div class="pop-sub" id="popSub">—</div></div>
      <div class="pop-cls" onclick="closePopup()">✕</div>
    </div>
    <div class="pop-body" id="popBody"></div>
  </div>
</div>

<!-- RECEIPT print (content injected by JS) -->
<div id="rcp" class="rcp-thermal"></div>

<div id="toast"></div>
<script>
const DAYS=['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
const MONS=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const MF=['January','February','March','April','May','June','July','August','September','October','November','December'];
function pad(n){return String(n).padStart(2,'0');}
function tick(){const n=new Date();let h=n.getHours(),m=n.getMinutes(),s=n.getSeconds();const ap=h>=12?'PM':'AM';h=h%12||12;document.getElementById('clock').textContent=`${pad(h)}:${pad(m)}:${pad(s)} ${ap}`;document.getElementById('dateStr').textContent=`${DAYS[n.getDay()]}, ${n.getDate()} ${MONS[n.getMonth()]} ${n.getFullYear()}`;}
tick();setInterval(tick,1000);
const html=document.documentElement,pill=document.getElementById('themePill'),lbl=document.getElementById('themeLabel');
const saved=(()=>{try{return localStorage.getItem('vss-theme');}catch(e){return null;}})();
setTheme(saved||'light');
pill.addEventListener('click',()=>setTheme(html.dataset.theme==='light'?'dark':'light'));
function setTheme(t){html.dataset.theme=t;lbl.textContent=t==='dark'?'Dark':'Light';try{localStorage.setItem('vss-theme',t);}catch(e){}}
let _tt;
function toast(m){const el=document.getElementById('toast');el.textContent=m;el.classList.add('on');clearTimeout(_tt);_tt=setTimeout(()=>el.classList.remove('on'),2400);}

let currentRow=null,collectData=null;

function openPopup(pid){
  collectData=null;
  fetch(`record.php?fee_detail=${pid}`)
    .then(r=>r.json()).then(row=>{
      if(!row){toast('Record nahi mila');return;}
      currentRow=row;
      renderPopup(row,false);
      document.getElementById('overlay').classList.add('open');
    }).catch(()=>toast('Error'));
}

/* ── Derive a clean per-member breakdown from a family_batch member object ──
   m.net already includes monthly fee + extras − discount (server-computed total).
   We back out the pure monthly fee so we can show it as its own line,
   instead of folding it into one lump number with the extras. */
function memberBreakdown(m){
  return {
    monthly:parseFloat(m.monthly||0),
    prev:parseFloat(m.prev||0),
    extras:(m.extras||[]).filter(ex=>parseFloat(ex.amount||0)>0),
    discount:parseFloat(m.discount||0),
    net:parseFloat(m.net||0),
    paid:parseFloat(m.paid||0),
    remaining:parseFloat(m.remaining||0)
  };
}

function renderPopup(row,afterCollect){
  const monthly=parseFloat(row.monthly_fee||0),prev=parseFloat(row.previous_due||0);
  const disc=parseFloat(row.discount_amount||0),net=parseFloat(row.net_amount||0);
  const paid=parseFloat(row.amount_paid||0),rem=parseFloat(row.remaining_due||0);
  const moName=MF[(parseInt(row.fee_month)||1)-1];
  const sName=row.student_name||row.name||'—';
  const extras=row.extras_parsed||[];
  const isFamily=!!(row.family_batch && row.family_batch.members && row.family_batch.members.length);

  const ptype=row.payment_type||'monthly';
  const isOcc=ptype==='occasional';
  const isRecovery=ptype==='remaining' || (ptype!=='occasional' && monthly<=0 && prev<=0 && parseFloat(row.extra_dues_amount||0)>0 && !isFamily);
  document.getElementById('popTitle').textContent=isOcc?`Occasional Charge — ${moName} ${row.fee_year}`:(isRecovery?`Recovery Receipt — ${moName} ${row.fee_year}`:(isFamily?`Family Fee — ${moName} ${row.fee_year}`:`Fee Details — ${moName} ${row.fee_year}`));
  document.getElementById('popSub').textContent=isFamily
    ?`${row.family_batch.member_count} student(s) · ${row.father_name||'—'}`
    :`${sName} · Class ${row.class_name} · Roll #${row.roll_no||'—'}${isOcc?' · Occasional':(isRecovery?' · Outstanding recovery':'')}`;

  let rows='';

  if(isFamily){
    // Family batch: render each child as its own clearly separated card with
    // Monthly Fee → each extra charge → discount → that child's own total → paid.
    row.family_batch.members.forEach(m=>{
      const b=memberBreakdown(m);
      let block=`<div class="fam-member${m.is_focus?' focus':''}">`;
      block+=`<div class="fam-member-name"><span>${esc(m.student_name)}</span><span class="fam-member-cls">${esc(m.class_name)}</span></div>`;
      block+=`<div class="fam-row"><span class="fl">Monthly Fee</span><span class="fv">Rs ${fmt(b.monthly)}</span></div>`;
      if(b.prev>0){
        block+=`<div class="fam-row"><span class="fl">Previous Due</span><span class="fv">Rs ${fmt(b.prev)}</span></div>`;
      }
      b.extras.forEach(ex=>{
        block+=`<div class="fam-row"><span class="fl">${esc(ex.title||'Extra Charge')}</span><span class="fv extra">+ Rs ${fmt(ex.amount)}</span></div>`;
      });
      if(b.discount>0){
        block+=`<div class="fam-row"><span class="fl">Discount</span><span class="fv disc">− Rs ${fmt(b.discount)}</span></div>`;
      }
      block+=`<div class="fam-row total"><span class="fl">Student Total</span><span class="fv">Rs ${fmt(b.net)}</span></div>`;
      block+=`<div class="fam-row paidline"><span class="fl">Paid</span><span class="fv">Rs ${fmt(b.paid)}</span></div>`;
      block+=`</div>`;
      rows+=block;
    });
    if(disc>0 && parseFloat(row.family_batch.total_discount||0)===0){
      // extremely rare fallback: top-level discount not attributable to a member
      rows+=`<div class="fd-row"><span class="fd-lbl">Discount</span><span class="fd-val gr">− Rs ${fmt(disc)}</span></div>`;
    }
    rows+=`<div class="fd-total"><span class="fd-lbl">Family Total Bill</span><span class="fd-val bl">Rs ${fmt(row.family_batch.total_net)}</span></div>`;
    rows+=`<div class="fd-total" style="background:var(--green-dim);"><span class="fd-lbl" style="color:var(--green)">Family Total Paid</span><span class="fd-val" style="color:var(--green)">Rs ${fmt(row.family_batch.total_paid)}</span></div>`;
  } else {
    if(!isOcc && !isRecovery) rows+=`<div class="fd-row"><span class="fd-lbl">Monthly Fee</span><span class="fd-val">Rs ${fmt(monthly)}</span></div>`;
    if(!isOcc && !isRecovery && prev>0) rows+=`<div class="fd-row"><span class="fd-lbl">Previous Dues</span><span class="fd-val">Rs ${fmt(prev)}</span></div>`;

    if(isRecovery){
      rows+=`<div class="fd-row"><span class="fd-lbl" style="color:var(--amber)">Recovered Outstanding Balance</span><span class="fd-val am">Rs ${fmt(paid)}</span></div>`;
    } else if(extras.length>0){
      extras.forEach(ex=>{
        if(ex.amount>0) rows+=`<div class="fd-row"><span class="fd-lbl" style="color:var(--amber)">${esc(ex.title)}</span><span class="fd-val am">Rs ${fmt(ex.amount)}</span></div>`;
      });
    } else {
      const exAmt=parseFloat(row.extra_dues_amount||0);
      if(exAmt>0) rows+=`<div class="fd-row"><span class="fd-lbl" style="color:var(--amber)">${esc(row.extra_dues_title||'Extra Dues')}</span><span class="fd-val am">Rs ${fmt(exAmt)}</span></div>`;
    }

    if(disc>0) rows+=`<div class="fd-row"><span class="fd-lbl">Discount</span><span class="fd-val gr">− Rs ${fmt(disc)}</span></div>`;
    rows+=`<div class="fd-total"><span class="fd-lbl">Total Bill</span><span class="fd-val bl">Rs ${fmt(net)}</span></div>`;
  }

  if(!isOcc){
  rows+=`<div class="paid-row"><span class="paid-lbl">Total Paid</span><div class="paid-right"><span class="paid-val" id="pv_${row.id}">Rs ${fmt(paid)}</span><input class="paid-inp" id="pi_${row.id}" type="number" min="0" value="${paid}"><button class="btn-edit" id="be_${row.id}" onclick="startEdit(${row.id},${net})">Edit</button><button class="btn-save" id="bs_${row.id}" onclick="savePaid(${row.id},${net})">Save</button></div></div>`;
  const remCls=rem===0?'ok':'has';
  rows+=`<div class="rem-row"><span class="rem-lbl">Remaining Dues</span><span class="rem-val ${remCls}" id="rv_${row.id}">${rem===0?'Rs 0 ✓ Clear':'Rs '+fmt(rem)}</span></div>`;
  } else {
  rows+=`<div class="paid-row"><span class="paid-lbl">Amount Paid (Full)</span><span class="paid-val gr">Rs ${fmt(paid)}</span></div>`;
  rows+=`<div class="rem-row"><span class="rem-lbl">Status</span><span class="rem-val ok">Paid in Full ✓</span></div>`;
  }

  let collectHtml='';
  if(!isOcc && rem>0&&!afterCollect){
    collectHtml=`<div class="cbox"><div class="cb-t">💰 Baqi Raqam Wasool Karein — Rs ${fmt(rem)} baki</div><div class="cb-g"><div class="cbf"><label>Amount (Rs)</label><input class="cb-in" id="cAmt" type="number" min="1" max="${rem}" value="${rem}" step="50"></div><div class="cbf"><label>Method</label><select class="cb-in t" id="cMethod"><option>Cash</option><option>Bank Transfer</option><option>Cheque</option><option>JazzCash</option><option>EasyPaisa</option></select></div><div class="cbf"><label>Date</label><input class="cb-in t" id="cDate" type="date" value="${new Date().toISOString().slice(0,10)}"></div><div class="cbf"><label>Note</label><input class="cb-in t" id="cNote" type="text" placeholder="Remarks..."></div></div><button class="btn-cfm" onclick="collectNow(${row.id},${rem})"><svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg>Confirm — Raqam Wasool Karein</button></div>`;
  }

  const hasPhone=buildPhone(row.family_batch?.contact||row.contact||'');
  const waBtn=hasPhone?`<button class="bact green" onclick="sendWA()"><svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg>WhatsApp</button>`:'';
  const prtBtn=`<button class="bact grey" onclick="printReceipt(true)"><svg viewBox="0 0 24 24"><path d="M19 8H5c-1.66 0-3 1.34-3 3v6h4v4h12v-4h4v-6c0-1.66-1.34-3-3-3zm-3 11H8v-5h8v5zm3-7c-.55 0-1-.45-1-1s.45-1 1-1 1 .45 1 1-.45 1-1 1zm-1-9H6v4h12V3z"/></svg>${isFamily?'Reprint Family Receipt':'Reprint Receipt'}</button>`;

  let actsHtml;
  if(afterCollect&&collectData){
    actsHtml=`<div class="acts"><div class="acts-row"><button class="bact blue" onclick="printReceipt(false)"><svg viewBox="0 0 24 24"><path d="M19 8H5c-1.66 0-3 1.34-3 3v6h4v4h12v-4h4v-6c0-1.66-1.34-3-3-3zm-3 11H8v-5h8v5zm3-7c-.55 0-1-.45-1-1s.45-1 1-1 1 .45 1 1-.45 1-1 1zm-1-9H6v4h12V3z"/></svg>Print New Receipt</button>${waBtn}</div><button class="bact grey" onclick="printReceipt(true)"><svg viewBox="0 0 24 24"><path d="M19 8H5c-1.66 0-3 1.34-3 3v6h4v4h12v-4h4v-6c0-1.66-1.34-3-3-3zm-3 11H8v-5h8v5zm3-7c-.55 0-1-.45-1-1s.45-1 1-1 1 .45 1 1-.45 1-1 1zm-1-9H6v4h12V3z"/></svg>Print Original</button><button class="bact back" onclick="closePopup()"><svg viewBox="0 0 24 24"><path d="M20 11H7.83l5.59-5.59L12 4l-8 8 8 8 1.41-1.41L7.83 13H20v-2z"/></svg>Wapas Jayen</button></div>`;
  } else {
    actsHtml=`<div class="acts"><div class="acts-row">${prtBtn}${waBtn}</div><button class="bact back" onclick="closePopup()"><svg viewBox="0 0 24 24"><path d="M20 11H7.83l5.59-5.59L12 4l-8 8 8 8 1.41-1.41L7.83 13H20v-2z"/></svg>Wapas Jayen</button></div>`;
  }
  document.getElementById('popBody').innerHTML=`<div class="fd-hd"><svg viewBox="0 0 24 24"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg>Fee Breakdown</div>${rows}<div style="height:10px"></div>${collectHtml}${actsHtml}`;
}

function startEdit(pid,net){
  document.getElementById(`pv_${pid}`).style.display='none';
  document.getElementById(`pi_${pid}`).style.display='block';
  document.getElementById(`be_${pid}`).style.display='none';
  document.getElementById(`bs_${pid}`).style.display='block';
  document.getElementById(`pi_${pid}`).focus();
}
function savePaid(pid,net){
  const np=parseFloat(document.getElementById(`pi_${pid}`).value)||0;
  if(np<0||np>net+0.01){toast('Invalid amount!');return;}
  const fd=new FormData();
  fd.append('action','edit_paid');fd.append('payment_id',pid);fd.append('new_paid',np);
  fetch('record.php',{method:'POST',body:fd}).then(r=>r.json()).then(d=>{
    if(!d.ok){toast('Error: '+(d.error||'?'));return;}
    currentRow.amount_paid=d.new_paid;currentRow.remaining_due=d.new_remaining;
    toast('✓ Paid amount update ho gaya');renderPopup(currentRow,false);
  }).catch(()=>toast('Server error'));
}
function collectNow(pid,maxRem){
  const amt=parseFloat(document.getElementById('cAmt').value)||0;
  const meth=document.getElementById('cMethod').value;
  const date=document.getElementById('cDate').value;
  const note=document.getElementById('cNote').value;
  if(amt<=0){toast('Amount likhein!');return;}
  if(amt>maxRem+0.01){toast(`Max Rs ${fmt(maxRem)} wasool kar saktay hain`);return;}
  const fd=new FormData();
  fd.append('action','collect_remaining');fd.append('payment_id',pid);
  fd.append('collect_amount',amt);fd.append('payment_method',meth);
  fd.append('payment_date',date);fd.append('notes',note);
  fetch('record.php',{method:'POST',body:fd}).then(r=>r.json()).then(d=>{
    if(!d.ok){toast('Error: '+(d.error||'?'));return;}
    collectData=d;
    currentRow.amount_paid=parseFloat(currentRow.amount_paid||0)+d.collect_amt;
    currentRow.remaining_due=d.new_remaining;
    toast('✓ Raqam wasool ho gayi!');renderPopup(currentRow,true);
  }).catch(()=>toast('Server error'));
}

const FAMILY_PAGE_SIZE=4;

function buildStudentCardHtml(m){
  const extraLines=(m.extras||[]).filter(ex=>ex.amount>0).map(ex=>`<div class="fam-line"><span class="lbl">${esc(ex.title)}</span><span class="val">Rs ${fmt(ex.amount)}</span></div>`).join('');
  const focusCls=m.is_focus?' focus':'';
  return `<div class="a4-student-card${focusCls}">
    <div class="fam-name">${esc(m.student_name)}</div>
    <div class="fam-meta">Class ${esc(m.class_name)}${m.section_name?' / '+esc(m.section_name):''} · Roll ${m.roll_no||'—'}</div>
    <div class="fam-line"><span class="lbl">Monthly Fee</span><span class="val">Rs ${fmt(m.monthly)}</span></div>
    <div class="fam-line"><span class="lbl">Previous Due</span><span class="val">Rs ${fmt(m.prev)}</span></div>
    ${extraLines}
    <div class="fam-line"><span class="lbl">Discount</span><span class="val">Rs ${fmt(m.discount)}</span></div>
    <div class="fam-line total"><span class="lbl">Net Payable</span><span class="val">Rs ${fmt(m.net)}</span></div>
    <div class="fam-line"><span class="lbl">Amount Paid</span><span class="val">Rs ${fmt(m.paid)}</span></div>
    <div class="fam-line ${m.remaining>0?'due':'clear'}"><span class="lbl">Remaining Due</span><span class="val">${m.remaining>0?'Rs '+fmt(m.remaining):'Cleared'}</span></div>
  </div>`;
}

function buildFamilyTotalsHtml(batch){
  const rem=Math.max(0,(batch.total_net||0)-(batch.total_paid||0));
  return `<div class="a4-totals-wrap">
    <div class="rcp-sec">Family Totals</div>
    <div class="fam-line"><span class="lbl">Monthly Fee Total</span><span class="val">Rs ${fmt(batch.total_monthly||0)}</span></div>
    <div class="fam-line"><span class="lbl">Previous Due Total</span><span class="val">Rs ${fmt(batch.total_previous||0)}</span></div>
    <div class="fam-line"><span class="lbl">Extra Charges Total</span><span class="val">Rs ${fmt(batch.total_extras||0)}</span></div>
    <div class="fam-line"><span class="lbl">Discount Total</span><span class="val">Rs ${fmt(batch.total_discount||0)}</span></div>
    <div class="fam-line total"><span class="lbl">Family Net Payable</span><span class="val">Rs ${fmt(batch.total_net||0)}</span></div>
    <div class="fam-line"><span class="lbl">Amount Paid</span><span class="val">Rs ${fmt(batch.total_paid||0)}</span></div>
    <div class="fam-line ${rem>0?'due':'clear'}"><span class="lbl">Remaining Due</span><span class="val">${rem>0?'Rs '+fmt(rem):'Fully Cleared'}</span></div>
  </div>`;
}

function renderThermalReceipt(r,rcptNo,isReprint,collectOverride){
  const rcp=document.getElementById('rcp');
  rcp.className='rcp-thermal';
  const sName=r.student_name||r.name||'—';
  const reprintBadge=isReprint?'<span class="rcp-reprint">REPRINTED</span>':'';
  let monthly=0,prev=0,extras=[],discount=0,net=0,paid=0,remaining=0,notes='',payDate='',method='Cash',showMonthly=true;

  if(collectOverride){
    extras=[{title:'Recovered Outstanding Balance',amount:collectOverride.collect_amt}];
    net=collectOverride.collect_amt;
    paid=collectOverride.collect_amt;
    remaining=collectOverride.new_remaining;
    payDate=collectOverride.pay_date;
    method=collectOverride.method;
    showMonthly=false;
  } else {
    const ptype=r.payment_type||'monthly';
    const isRecovery=ptype==='remaining';
    monthly=parseFloat(r.monthly_fee||0);
    prev=parseFloat(r.previous_due||0);
    discount=parseFloat(r.discount_amount||0);
    net=parseFloat(r.net_amount||0);
    paid=parseFloat(r.amount_paid||0);
    remaining=parseFloat(r.remaining_due||0);
    notes=r.notes||'';
    payDate=r.payment_date||'—';
    method=r.payment_method||'Cash';
    showMonthly=!isRecovery;
    const parsed=r.extras_parsed||[];
    if(isRecovery){
      extras=[{title:'Recovered Outstanding Balance',amount:parseFloat(r.extra_dues_amount||paid)}];
    } else if(parsed.length){
      extras=parsed;
    } else if(parseFloat(r.extra_dues_amount||0)>0){
      extras=[{title:r.extra_dues_title||'Extra Dues',amount:parseFloat(r.extra_dues_amount||0)}];
    }
  }

  let exRows='';
  extras.forEach(ex=>{
    if(ex.amount>0) exRows+=`<div class="rcp-row"><span class="lbl">${esc(ex.title||'Extra Dues')}</span><span class="val">Rs ${fmt(ex.amount)}</span></div>`;
  });
  const pdRow=prev>0?`<div class="rcp-row"><span class="lbl">Previous Due</span><span class="val">Rs ${fmt(prev)}</span></div>`:'';
  const mfRow=showMonthly?`<div class="rcp-row"><span class="lbl">Monthly Fee</span><span class="val">Rs ${fmt(monthly)}</span></div>`:'';
  const diRow=discount>0?`<div class="rcp-row"><span class="lbl">Discount</span><span class="val">Rs ${fmt(discount)}</span></div>`:'';
  const notesHtml=notes.trim()?`<div style="margin-top:3mm;font-size:7.5pt;color:#555;"><strong>Note:</strong> ${esc(notes)}</div>`:'';
  const clearHtml=remaining<=0?`<div class="rcp-clear-box">Fully Cleared — No Balance Due</div>`:`<div class="rcp-due-box"><span class="lbl">Remaining Due</span><span class="val">Rs ${fmt(remaining)}</span></div>`;

  rcp.innerHTML=`
    <div class="rcp-head">
      <div class="rcp-school">Your School Name</div>
      <div class="rcp-tagline">(Your School Name) — Official Fee Receipt</div>
      <div class="rcp-rcpt">Receipt # <strong>${esc(rcptNo||'—')}</strong>${reprintBadge}</div>
    </div>
    <div class="rcp-stu">
      <div class="rcp-stu-name">${esc(sName)}</div>
      <div class="rcp-stu-meta">Class ${esc(r.class_name||'—')} / ${esc(r.section_name||'—')} · Roll # ${esc(String(r.roll_no||'—'))} · Father: ${esc(r.father_name||'—')}</div>
    </div>
    <div class="rcp-sec">Fee Details</div>
    <div class="rcp-row"><span class="lbl">Fee Month</span><span class="val">${MF[(parseInt(r.fee_month)||1)-1]} ${r.fee_year}</span></div>
    <div class="rcp-row"><span class="lbl">Payment Date</span><span class="val">${esc(payDate)}</span></div>
    <div class="rcp-row"><span class="lbl">Payment Method</span><span class="val">${esc(method)}</span></div>
    ${mfRow}
    ${pdRow}
    ${exRows}
    ${diRow}
    <div class="rcp-net"><span class="lbl">Net Payable</span><span class="val">Rs ${fmt(net)}</span></div>
    <div class="rcp-sec">Payment Summary</div>
    <div class="rcp-paid-row"><span class="lbl">Amount Paid</span><span class="val">Rs ${fmt(paid)}</span></div>
    ${clearHtml}
    ${notesHtml}
    <div class="rcp-sig"><div>Authorized Signature</div><div>Cashier / Date</div></div>
    <div class="rcp-footer">Software by SOFTWITT · 0306-9521497</div>`;
}

function renderFamilyReceipt(batch,row,isReprint){
  const rcp=document.getElementById('rcp');
  const father=esc(batch.father_name||row.father_name||'—');
  const monthLabel=`${MF[(batch.fee_month||1)-1]} ${batch.fee_year}`;
  const payDate=esc(batch.payment_date||row.payment_date||'—');
  const method=esc(batch.payment_method||row.payment_method||'Cash');
  const receiptNo=esc(batch.receipt_no||row.receipt_no||'—');
  const reprintBadge=isReprint?'<span class="rcp-reprint">REPRINTED</span>':'';
  const pages=[];
  for(let i=0;i<batch.members.length;i+=FAMILY_PAGE_SIZE){
    pages.push(batch.members.slice(i,i+FAMILY_PAGE_SIZE));
  }
  let html='';
  pages.forEach((members,idx)=>{
    const pageNum=idx+1;
    const isLast=idx===pages.length-1;
    html+=`<div class="a4-page">
      <div class="a4-page-no">Page ${pageNum} of ${pages.length}</div>
      <div class="a4-head">
        <div class="rcp-school">Your School Name</div>
        <div class="rcp-tagline">(Your School Name)— Family Fee Receipt (A4)</div>
        <div class="rcp-rcpt">Receipt # <strong>${receiptNo}</strong>${reprintBadge}</div>
      </div>
      <div class="a4-meta">
        <div><strong>Father:</strong> ${father}<br><strong>Students on page:</strong> ${members.length} · <strong>Total family:</strong> ${batch.member_count}</div>
        <div style="text-align:right"><strong>Period:</strong> ${monthLabel}<br><strong>Date:</strong> ${payDate}<br><strong>Method:</strong> ${method}</div>
      </div>
      <div class="rcp-sec">Family Members</div>
      <div class="a4-students-grid">${members.map(m=>buildStudentCardHtml(m)).join('')}</div>
      ${isLast?buildFamilyTotalsHtml(batch):''}
      ${isLast?`<div class="rcp-sig"><div>Authorized Signature</div><div>Cashier / Date</div></div><div class="rcp-footer">Software by SOFTWITT · 0306-9521497</div>`:''}
    </div>`;
  });
  rcp.className='rcp-a4';
  rcp.innerHTML=html;
}

function printReceipt(isReprint){
  const r=currentRow;
  if(!r) return;
  if(r.family_batch && r.family_batch.members && r.family_batch.members.length){
    renderFamilyReceipt(r.family_batch,r,isReprint!==false);
  } else if(!isReprint&&collectData){
    renderThermalReceipt(r,collectData.receipt_no,false,collectData);
  } else {
    renderThermalReceipt(r,r.receipt_no,true);
  }
  setTimeout(()=>window.print(),200);
}

function sendWA(){
  const r=currentRow;
  if(!r) return;
  const ph=buildPhone(r.family_batch?.contact||r.contact||'');
  if(!ph){toast('No phone number on file');return;}
  let msg='';

  if(r.family_batch && r.family_batch.members && r.family_batch.members.length){
    const batch=r.family_batch;
    const memberBlocks=batch.members.map((m,i)=>{
      let extraLines='';
      (m.extras||[]).forEach(ex=>{ if(ex.amount>0) extraLines+=`\n  ${ex.title}: Rs ${fmt(ex.amount)}`; });
      return `${i+1}. *${m.student_name}*\n   Class ${m.class_name}${m.section_name?' / '+m.section_name:''} · Roll # ${m.roll_no}\n   Monthly: Rs ${fmt(m.monthly)} · Prev Due: Rs ${fmt(m.prev)}${extraLines}\n   Discount: Rs ${fmt(m.discount)} · Net: Rs ${fmt(m.net)}\n   Paid: Rs ${fmt(m.paid)}${m.remaining>0?' · Remaining: Rs '+fmt(m.remaining):' · Cleared'}`;
    }).join('\n\n');
    const rem=Math.max(0,(batch.total_net||0)-(batch.total_paid||0));
    msg=`Assalam o Alaikum,\n\n*Family Fee Receipt — Your School Name*\n${'═'.repeat(38)}\n\nReceipt #: *${batch.receipt_no||r.receipt_no}*\nFather: *${batch.father_name||r.father_name||'—'}*\nStudents: ${batch.member_count}\nPeriod: ${MF[(batch.fee_month||1)-1]} ${batch.fee_year} | Date: ${batch.payment_date||r.payment_date||'—'}\nMethod: ${batch.payment_method||r.payment_method||'Cash'}\n\n*Student Details*\n${memberBlocks}\n\n*Family Summary*\nMonthly Total: Rs ${fmt(batch.total_monthly||0)}\nPrevious Due Total: Rs ${fmt(batch.total_previous||0)}\nExtra Charges: Rs ${fmt(batch.total_extras||0)}\nDiscount: Rs ${fmt(batch.total_discount||0)}\n────────────────────────\n*Net Payable: Rs ${fmt(batch.total_net||0)}*\n*Amount Paid: Rs ${fmt(batch.total_paid||0)}*\n*${rem>0?'Remaining: Rs '+fmt(rem):'Fully Cleared'}*\n\n${'═'.repeat(38)}\nThank You — Your School Name\nSoftware by SOFTWITT (0306-9521497)`;
  } else {
    const sName=r.student_name||r.name||'—';
    const moName=MF[(parseInt(r.fee_month)||1)-1];
    const rcptNo=collectData?collectData.receipt_no:r.receipt_no;
    const monthly=parseFloat(r.monthly_fee||0);
    const prev=parseFloat(r.previous_due||0);
    const discount=parseFloat(r.discount_amount||0);
    const gross=parseFloat(r.gross_amount||0);
    const net=parseFloat(r.net_amount||0);
    const paid=parseFloat(r.amount_paid||0);
    const rem=parseFloat(r.remaining_due||0);
    const extras=r.extras_parsed||[];
    let extraLines='';
    if(collectData){
      extraLines=`\nRecovered Outstanding Balance: Rs ${fmt(collectData.collect_amt)}`;
    } else {
      extras.forEach(ex=>{ if(ex.amount>0) extraLines+=`\n${ex.title}: Rs ${fmt(ex.amount)}`; });
      if(!extraLines && parseFloat(r.extra_dues_amount||0)>0){
        extraLines=`\n${r.extra_dues_title||'Extra Dues'}: Rs ${fmt(r.extra_dues_amount)}`;
      }
    }
    msg=`Assalam o Alaikum,\n\n*Fee Receipt — Your School Name*\n${'═'.repeat(38)}\n\nReceipt #: *${rcptNo}*\n\n*${sName}*\nClass ${r.class_name||'—'} / ${r.section_name||'—'} · Roll # ${r.roll_no||'—'}\nFather: ${r.father_name||'—'}\n\n*Fee Breakdown*\nMonth: ${moName} ${r.fee_year} | Date: ${r.payment_date||'—'}\n\nMonthly Fee: Rs ${fmt(monthly)}\nPrevious Due: Rs ${fmt(prev)}${extraLines}\nDiscount: Rs ${fmt(discount)}\n────────────────────────\nGross Total: Rs ${fmt(gross)}\n\n*Net Payable: Rs ${fmt(net)}*\n*Amount Paid: Rs ${fmt(paid)}*\n*${rem>0?'Remaining: Rs '+fmt(rem):'Fully Cleared'}*\n\n${'═'.repeat(38)}\nThank You — Your School Name\nSoftware by SOFTWITT (0306-9521497)`;
  }
  window.open(`https://wa.me/${ph}?text=${encodeURIComponent(msg)}`,'_blank');
}

function closePopup(){document.getElementById('overlay').classList.remove('open');currentRow=null;collectData=null;}
function buildPhone(c){if(!c)return'';let p=c.replace(/\D/g,'');if(p.length===11&&p[0]==='0')p='92'+p.slice(1);return p.length>=10?p:'';}
document.getElementById('overlay').addEventListener('click',e=>{if(e.target===document.getElementById('overlay'))closePopup();});
document.getElementById('btnClearYear').addEventListener('click',()=>{
  const year=<?=$selYear?>;
  if(!confirm(`Kya aap wakai ${year} ki tamam fee records delete karna chahtay hain?\nFee receipts, outstanding dues aur class extra dues bhi saaf ho jayengi.\nYeh wapas nahi aayein gay!`))return;
  const fd=new FormData();fd.append('action','clear_year');fd.append('year',year);
  fetch('record.php',{method:'POST',body:fd}).then(r=>r.json()).then(d=>{
    if(d.ok){toast(`${year} ki records aur outstanding dues saaf ho gayi`);setTimeout(()=>location.reload(),800);}
    else toast(d.error||'Clear failed');
  });
});
document.addEventListener('keydown',e=>{
  if(e.key==='Escape')closePopup();
  const tag=document.activeElement.tagName;
  if(['INPUT','TEXTAREA','SELECT'].includes(tag))return;
  const shortcuts={F1:'dashboard.php',F2:'student.php',F3:'employee.php',F4:'fee.php',F5:'polio.php',F6:'record.php',F7:'attendance.php',F8:'results.php',F9:'expenses.php',F10:'change.php',F11:'logout.php'};
  if(shortcuts[e.key]){e.preventDefault();window.location.href=shortcuts[e.key];}
});
function fmt(n){return Number(n||0).toLocaleString('en-PK');}
function esc(s){const d=document.createElement('div');d.textContent=s??'';return d.innerHTML;}
</script>
</body>
</html>