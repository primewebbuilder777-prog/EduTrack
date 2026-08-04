<?php // fee.php
require_once __DIR__ . '/logic/license.php';
lic_gate();
require_once(__DIR__ . '/logic/connection.php');
require_once(__DIR__ . '/logic/fee_helpers.php');
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
feeEnsureColumns($conn);

$user = $_SESSION['fullname'] ?? 'Admin';
$initials = strtoupper(mb_substr($user, 0, 2));
$today = date('Y-m-d');
$currentMonthNum = (int)date('n');
$currentYear = (int)date('Y');

// ── AJAX: Check Duplicate (monthly only) ──────────────────────────────
if (isset($_GET['check_dup'])) {
    header('Content-Type: application/json');
    $sid   = (int)$_GET['sid'];
    $month = (int)$_GET['month'];
    $year  = (int)$_GET['year'];
    $existing = feeFindMonthlyPayment($conn, $sid, $month, $year);
    echo json_encode([
        'duplicate'    => (bool)$existing,
        'receipt_no'   => $existing['receipt_no']   ?? null,
        'amount_paid'  => $existing['amount_paid']  ?? null,
        'payment_date' => $existing['payment_date'] ?? null,
    ]);
    exit;
}

// ── AJAX: Family members ─────────────────────────────────────────────
if (isset($_GET['family'])) {
    header('Content-Type: application/json');
    $sid = (int)$_GET['family'];
    $month = (int)($_GET['month'] ?? date('n'));
    $year = (int)($_GET['year'] ?? date('Y'));
    $bundle = feeGetFamilyMembers($conn, $sid, $month, $year);
    $members = [];
    foreach ($bundle['members'] as $m) {
        $members[] = [
            'id'          => (int)$m['id'],
            'name'        => $m['name'],
            'class_name'  => $m['class_name'],
            'section_name'=> $m['section_name'] ?? '',
            'roll_no'     => $m['roll_no'],
            'monthly_fee' => (float)($m['monthly_fee'] ?? 0),
            'due_amount'  => (float)($m['due_amount'] ?? 0),
            'contact'     => $m['contact'] ?? '',
            'father_cnic' => $m['father_cnic'] ?? '',
        ];
    }
    echo json_encode([
        'ok'      => (bool)$bundle['anchor'],
        'members' => $members,
        'has_cnic'=> strlen(preg_replace('/\D/', '', $bundle['anchor']['father_cnic'] ?? '')) >= 5,
    ]);
    exit;
}

// ── AJAX: Classmates (for apply-to-class extras) ─────────────────────
if (isset($_GET['classmates'])) {
    header('Content-Type: application/json');
    $sid = (int)$_GET['classmates'];
    echo json_encode(feeGetClassmates($conn, $sid));
    exit;
}

// ── AJAX: Preset extra dues for student ──────────────────────────────
if (isset($_GET['preset_extras'])) {
    header('Content-Type: application/json');
    $sid   = (int)$_GET['preset_extras'];
    $month = (int)($_GET['month'] ?? date('n'));
    $year  = (int)($_GET['year'] ?? date('Y'));
    echo json_encode(feeGetStudentPresetExtras($conn, $sid, $month, $year));
    exit;
}

// ── AJAX: List class extra dues (Set Extra Dues panel) ───────────────
if (isset($_GET['list_class_dues'])) {
    header('Content-Type: application/json');
    $cls   = trim($_GET['class'] ?? '');
    $month = (int)($_GET['month'] ?? date('n'));
    $year  = (int)($_GET['year'] ?? date('Y'));
    if ($cls === '') {
        echo json_encode([]);
        exit;
    }
    echo json_encode(feeListClassExtraDues($conn, $cls, $month, $year));
    exit;
}

// ── AJAX: Previous dues breakdown (info only — collect via record.php) ─
if (isset($_GET['previous_dues'])) {
    header('Content-Type: application/json');
    echo json_encode(feeGetPreviousDuesBreakdown($conn, (int)$_GET['previous_dues']));
    exit;
}

// ── AJAX: Family batch for combined receipt ──────────────────────────
if (isset($_GET['family_batch'])) {
    header('Content-Type: application/json');
    $batchId = trim($_GET['family_batch'] ?? '');
    $focusId = (int)($_GET['focus'] ?? 0);
    echo json_encode(feeBuildFamilyBatchSummary($conn, $batchId, $focusId) ?: null);
    exit;
}

// ── AJAX: Submit Fee ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    header('Content-Type: application/json');

    if ($action === 'submit_fee') {
        try {
            $sid      = (int)$_POST['student_id'];
            $fMonth   = (int)$_POST['fee_month'];
            $fYear    = (int)$_POST['fee_year'];
            if (feeFindMonthlyPayment($conn, $sid, $fMonth, $fYear)) {
                throw new Exception('Monthly fee already collected for this student. Same month cannot be collected again.');
            }
            $monthly  = (float)$_POST['monthly_fee'];
            $prevDue  = 0;
            $discount = (float)$_POST['discount_amount'];
            $paid     = (float)$_POST['amount_paid'];
            $method   = trim($_POST['payment_method']) ?: 'Cash';
            $notes    = trim($_POST['notes']);
            $payDate  = trim($_POST['payment_date']) ?: $today;
            $extras   = feeNormalizeExtras(json_decode($_POST['extras'] ?? '[]', true));
            $presets  = json_decode($_POST['preset_extras'] ?? '[]', true) ?: [];
            $extras   = feeMergeExtrasForSubmit($extras, is_array($presets) ? $presets : []);
            $applyClass = !empty($_POST['apply_class_extras']);
            $excludeIds = array_map('intval', json_decode($_POST['exclude_student_ids'] ?? '[]', true) ?: []);

            $payMonth = date('Y-m', mktime(0, 0, 0, $fMonth, 1, $fYear));
            $rcptNo = feeNextReceiptNo($conn);
            $pid = feeInsertPayment($conn, [
                'receipt_no'      => $rcptNo,
                'student_id'      => $sid,
                'fee_month'       => $fMonth,
                'fee_year'        => $fYear,
                'monthly_fee'     => $monthly,
                'previous_due'    => $prevDue,
                'extras'          => $extras,
                'discount_amount' => $discount,
                'amount_paid'     => $paid,
                'payment_method'  => $method,
                'notes'           => feeNotesWithExtras($notes, $extras),
                'payment_month'   => $payMonth,
                'payment_date'    => $payDate,
                'payment_type'    => 'monthly',
                'preserve_student_due' => true,
            ]);

            $classApplied = 0;
            if ($applyClass && $extras) {
                foreach (feeGetClassmates($conn, $sid) as $mate) {
                    $mid = (int)$mate['id'];
                    if ($mid === $sid || in_array($mid, $excludeIds, true)) continue;
                    feeApplyExtrasToStudentMonth($conn, $mid, $fMonth, $fYear, $extras, $payDate);
                    $classApplied++;
                }
            }

            $resp = feeBuildStudentResponse($conn, $pid, $rcptNo);
            $resp['class_extras_applied'] = $classApplied;
            echo json_encode($resp);
        } catch (Exception $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'submit_family_fee') {
        try {
            $payload = json_decode($_POST['payload'] ?? '{}', true);
            if (!is_array($payload)) throw new Exception('Invalid payload');

            $fMonth = (int)($payload['fee_month'] ?? 0);
            $fYear  = (int)($payload['fee_year'] ?? 0);
            $method = trim($payload['payment_method'] ?? 'Cash') ?: 'Cash';
            $payDate = trim($payload['payment_date'] ?? '') ?: $today;
            $payMonth = date('Y-m', mktime(0, 0, 0, $fMonth, 1, $fYear));
            $batchId = 'FAM-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
            $rows = $payload['students'] ?? [];
            $familyPaid = (float)($payload['family_amount_paid'] ?? 0);

            $childNets = [];
            foreach ($rows as $row) {
                if (!empty($row['skip'])) continue;
                $sid = (int)($row['student_id'] ?? 0);
                if (!$sid) continue;
                if (feeFindMonthlyPayment($conn, $sid, $fMonth, $fYear)) {
                    $st = $conn->prepare('SELECT name FROM students WHERE id=?');
                    $st->execute([$sid]);
                    $name = $st->fetchColumn() ?: 'Selected student';
                    throw new Exception("Fee for $name has already been collected for this month.");
                }
                $presets = is_array($row['preset_extras'] ?? null) ? $row['preset_extras'] : [];
                $mergedExtras = feeMergeExtrasForSubmit($row['extras'] ?? [], $presets);
                $totals = feeCalcTotals(
                    (float)($row['monthly_fee'] ?? 0),
                    0,
                    $mergedExtras,
                    (float)($row['discount_amount'] ?? 0),
                    0
                );
                $childNets[] = [
                    'student_id'      => $sid,
                    'monthly_fee'     => (float)($row['monthly_fee'] ?? 0),
                    'previous_due'    => 0,
                    'extras'          => $mergedExtras,
                    'discount_amount' => (float)($row['discount_amount'] ?? 0),
                    'notes'           => trim($row['notes'] ?? ''),
                    'net'             => $totals['net'],
                ];
            }

            if (!$childNets) throw new Exception('No students selected for family collection');

            $distributed = feeDistributePaid($childNets, $familyPaid);
            $receipts = [];
            $sharedReceipt = feeNextReceiptNo($conn);

            foreach ($distributed as $row) {
                $sid = (int)$row['student_id'];
                $pid = feeInsertPayment($conn, [
                    'receipt_no'      => $sharedReceipt,
                    'student_id'      => $sid,
                    'fee_month'       => $fMonth,
                    'fee_year'        => $fYear,
                    'monthly_fee'     => $row['monthly_fee'],
                    'previous_due'    => $row['previous_due'],
                    'extras'          => $row['extras'],
                    'discount_amount' => $row['discount_amount'],
                    'amount_paid'     => $row['amount_paid'],
                    'payment_method'  => $method,
                    'notes'           => $row['notes'] ?: 'Family batch collection',
                    'payment_month'   => $payMonth,
                    'payment_date'    => $payDate,
                    'payment_type'    => 'monthly',
                    'family_batch_id' => $batchId,
                    'preserve_student_due' => true,
                ]);
                $receipts[] = feeBuildStudentResponse($conn, $pid, $sharedReceipt);
            }

            if (!$receipts) throw new Exception('No students selected for family collection');

            $batchSummary = feeBuildFamilyBatchSummary($conn, $batchId, (int)($payload['focus_student_id'] ?? 0));

            echo json_encode([
                'ok'              => true,
                'family_batch_id' => $batchId,
                'receipts'        => $receipts,
                'batch_summary'   => $batchSummary,
                'shared_receipt'  => $sharedReceipt,
            ]);
        } catch (Exception $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'submit_occasional') {
        try {
            $sid = (int)$_POST['student_id'];
            $title = trim($_POST['charge_title'] ?? '') ?: 'Occasional Charge';
            $amount = (float)$_POST['charge_amount'];
            $discount = (float)($_POST['discount_amount'] ?? 0);
            $paid = (float)$_POST['amount_paid'];
            $method = trim($_POST['payment_method'] ?? 'Cash') ?: 'Cash';
            $payDate = trim($_POST['payment_date'] ?? '') ?: $today;
            $notes = trim($_POST['notes'] ?? '');
            $linkMonth = (int)($_POST['linked_month'] ?? 0);
            $linkYear = (int)($_POST['linked_year'] ?? 0);
            $applyClass = !empty($_POST['apply_class']);
            $excludeIds = array_map('intval', json_decode($_POST['exclude_student_ids'] ?? '[]', true) ?: []);

            if ($amount <= 0) throw new Exception('Charge amount must be greater than zero');

            $net = max(0, $amount - $discount);
            if ($paid <= 0) throw new Exception('Amount paid is required');
            if (abs($paid - $net) > 0.01) {
                throw new Exception('Occasional charges must be paid in full (Net: Rs ' . number_format($net) . ')');
            }

            $fMonth = $linkMonth ?: (int)date('n');
            $fYear = $linkYear ?: (int)date('Y');
            $payMonth = date('Y-m', mktime(0, 0, 0, $fMonth, 1, $fYear));
            $extras = [['title' => $title, 'amount' => $amount]];
            $receipts = [];

            $targets = [$sid];
            if ($applyClass) {
                foreach (feeGetClassmates($conn, $sid) as $mate) {
                    $mid = (int)$mate['id'];
                    if ($mid === $sid || in_array($mid, $excludeIds, true)) continue;
                    $targets[] = $mid;
                }
            }

            foreach (array_unique($targets) as $targetId) {
                $rcptNo = feeNextReceiptNo($conn);
                $targetNet = $net;
                $targetPaid = $targetNet;
                $pid = feeInsertPayment($conn, [
                    'receipt_no'      => $rcptNo,
                    'student_id'      => $targetId,
                    'fee_month'       => $fMonth,
                    'fee_year'        => $fYear,
                    'monthly_fee'     => 0,
                    'previous_due'    => 0,
                    'extras'          => $extras,
                    'discount_amount' => $discount,
                    'amount_paid'     => $targetPaid,
                    'payment_method'  => $method,
                    'notes'           => $notes,
                    'payment_month'   => $payMonth,
                    'payment_date'    => $payDate,
                    'payment_type'    => 'occasional',
                ]);
                $receipts[] = feeBuildStudentResponse($conn, $pid, $rcptNo);
            }

            echo json_encode(['ok' => true, 'receipts' => $receipts]);
        } catch (Exception $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'save_class_dues') {
        try {
            $cls = trim($_POST['class_name'] ?? '');
            $month = (int)($_POST['fee_month'] ?? 0);
            $year = (int)($_POST['fee_year'] ?? 0);
            $charges = json_decode($_POST['charges'] ?? '[]', true);
            $append = !empty($_POST['append']);
            if ($cls === '' || $month < 1 || $month > 12 || $year < 2000) {
                throw new Exception('Class, month and year are required');
            }
            $count = $append
                ? feeAppendClassExtraDues($conn, $cls, $month, $year, is_array($charges) ? $charges : [])
                : feeSaveClassExtraDues($conn, $cls, $month, $year, is_array($charges) ? $charges : []);
            echo json_encode(['ok' => true, 'saved' => $count, 'dues' => feeListClassExtraDues($conn, $cls, $month, $year)]);
        } catch (Exception $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'update_class_due') {
        try {
            $id = (int)($_POST['extra_due_id'] ?? 0);
            $title = trim($_POST['title'] ?? '');
            $amount = (float)($_POST['amount'] ?? 0);
            if (!$id || $title === '' || $amount <= 0) {
                throw new Exception('Valid charge title and amount are required');
            }
            if (!feeUpdateClassExtraDue($conn, $id, $title, $amount)) {
                throw new Exception('Charge not found or unchanged');
            }
            echo json_encode(['ok' => true]);
        } catch (Exception $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'delete_class_due') {
        try {
            $id = (int)($_POST['extra_due_id'] ?? 0);
            if (!$id) throw new Exception('Invalid charge id');
            if (!feeDeleteClassExtraDue($conn, $id)) {
                throw new Exception('Charge not found');
            }
            echo json_encode(['ok' => true]);
        } catch (Exception $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'exclude_preset') {
        try {
            $extraDueId = (int)($_POST['extra_due_id'] ?? 0);
            $studentId = (int)($_POST['student_id'] ?? 0);
            if (!$extraDueId || !$studentId) throw new Exception('Invalid exclusion request');
            feeExcludeStudentFromExtraDue($conn, $extraDueId, $studentId);
            echo json_encode(['ok' => true]);
        } catch (Exception $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }
}

// ── AJAX: Search ─────────────────────────────────────────────────────
if (isset($_GET['q'])) {
    header('Content-Type: application/json');
    $q=trim($_GET['q']??'');
    $cls=trim($_GET['cls']??'');
    $where=["status='active'"];
    $p=[];
    if($q!==''){
        if(is_numeric($q)){$where[]="roll_no=?";$p[]=(int)$q;}
        else{$where[]="(name LIKE ? OR father_name LIKE ?)";$p[]="%$q%";$p[]="%$q%";}
    }
    if($cls!==''){$where[]="class_name=?";$p[]=$cls;}
    $st=$conn->prepare("SELECT * FROM students WHERE ".implode(' AND ',$where)." ORDER BY class_name,CAST(roll_no AS INTEGER) LIMIT 10");
    $st->execute($p);
    echo json_encode($st->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

$classes=$conn->query("SELECT name FROM classes ORDER BY sort_order")->fetchAll(PDO::FETCH_COLUMN);
$months=['January','February','March','April','May','June','July','August','September','October','November','December'];
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Fee Collection — Your School Name</title>
<style>
:root{
	--font-ui:'Segoe UI',system-ui,-apple-system,sans-serif;
	--font-mono:'Consolas','SF Mono',monospace;
	--blue:#1d6ef5;--blue-d:#1558d0;--blue-dim:#e8f0fe;
	--green:#15803d;--green-d:#166534;--green-dim:#dcfce7;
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
/* 2-COL */
.pg{display:grid;grid-template-columns:300px 1fr;flex:1;min-height:0;overflow:hidden;}
/* LEFT */
.left{display:flex;flex-direction:column;border-right:1px solid var(--border);background:var(--surface);min-height:0;overflow:hidden;}
.lh{padding:10px 14px;background:var(--surface-alt);border-bottom:1px solid var(--border);flex-shrink:0;}
.lh-t{font-size:12px;font-weight:800;color:var(--text);display:flex;align-items:center;gap:6px;}
.lh-t svg{width:13px;height:13px;fill:var(--blue);}
.lh-s{font-size:9.5px;color:var(--text-3);margin-top:2px;}
.sz{padding:10px 12px;border-bottom:1px solid var(--border);flex-shrink:0;display:flex;flex-direction:column;gap:7px;}
.sr{display:flex;gap:6px;align-items:flex-end;}
.fg{display:flex;flex-direction:column;gap:3px;flex:1;}
label.lbl{font-size:9px;font-weight:700;color:var(--text-3);text-transform:uppercase;letter-spacing:.6px;}
.fi{height:32px;padding:0 9px;border:1.5px solid var(--border);border-radius:var(--radius);font-size:12.5px;font-family:var(--font-ui);background:var(--surface);color:var(--text);outline:none;width:100%;transition:border-color .15s;}
.fi:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(29,110,245,.08);}
select.fi{cursor:pointer;}
.bts{height:32px;padding:0 12px;background:var(--blue);color:#fff;border:none;border-radius:var(--radius);font-size:11px;font-weight:700;cursor:pointer;display:flex;align-items:center;gap:4px;white-space:nowrap;transition:background .13s;flex-shrink:0;}
.bts:hover{background:var(--blue-d);}
.bts svg{width:12px;height:12px;fill:#fff;}
.tip{font-size:9.5px;color:var(--text-3);}
.rl{flex:1;overflow-y:auto;min-height:0;}
.rl::-webkit-scrollbar{width:3px;}
.rl::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}
.ri{padding:7px 12px;border-bottom:1px solid var(--border-dim);cursor:pointer;display:flex;align-items:center;gap:8px;transition:background .1s;}
.ri:hover,.ri.hi{background:var(--blue-dim);}
.ri.sel{background:var(--blue);color:#fff;}
.ri.sel .ri-cls,.ri.sel .ri-fee{color:rgba(255,255,255,.7);}
.ri.sel .ri-fee{color:#86efac;}
.ri-av{width:28px;height:28px;border-radius:50%;background:var(--blue-dim);display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:800;color:var(--blue);flex-shrink:0;}
.ri.sel .ri-av{background:rgba(255,255,255,.2);color:#fff;}
.ri-inf{flex:1;min-width:0;}
.ri-nm{font-size:12px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.ri-cls{font-size:9.5px;color:var(--text-3);margin-top:1px;}
.ri-fee{font-size:10.5px;font-weight:800;color:var(--green);flex-shrink:0;}
.ri-roll{width:20px;height:20px;background:var(--surface-alt);border:1px solid var(--border);border-radius:4px;display:flex;align-items:center;justify-content:center;font-size:9.5px;font-weight:800;color:var(--text-2);flex-shrink:0;}
.ri.sel .ri-roll{background:rgba(255,255,255,.2);border-color:transparent;color:#fff;}
.r-empty{display:flex;flex-direction:column;align-items:center;justify-content:center;padding:40px 16px;gap:7px;color:var(--text-3);}
.r-empty svg{width:34px;height:34px;fill:var(--border);}
.r-empty p{font-size:11px;text-align:center;line-height:1.6;}
/* RIGHT */
.right{display:flex;flex-direction:column;min-height:0;overflow:hidden;}
.stu-bar{padding:9px 18px;background:var(--surface);border-bottom:1px solid var(--border);flex-shrink:0;display:flex;align-items:center;gap:11px;min-height:54px;}
.stu-bar.filled{background:linear-gradient(135deg,#1d4ed8,#2563eb);border-bottom:none;box-shadow:0 2px 10px rgba(29,110,245,.2);}
.sb2-av{width:32px;height:32px;border-radius:50%;background:rgba(255,255,255,.2);display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:800;color:#fff;flex-shrink:0;}
.sb2-nm{font-size:13px;font-weight:800;color:#fff;}
.sb2-mt{font-size:10px;color:rgba(255,255,255,.7);margin-top:1px;}
.sb2-r{margin-left:auto;text-align:right;}
.sb2-fee{font-size:12.5px;font-weight:800;color:#fff;}
.sb2-due{font-size:9.5px;color:rgba(255,255,255,.65);margin-top:1px;}
.sb2-ph{color:var(--text-3);font-size:11.5px;font-weight:600;}
.fg-wrap{flex:1;min-height:0;overflow-y:auto;padding:10px 14px;display:flex;flex-direction:column;gap:8px;}
.fg-wrap::-webkit-scrollbar{width:3px;}
.fg-wrap::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}
.fsec{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow-sm);overflow:hidden;}
.fsh{padding:7px 13px;background:var(--surface-alt);border-bottom:1px solid var(--border);font-size:9px;font-weight:800;text-transform:uppercase;letter-spacing:.8px;color:var(--text-3);display:flex;align-items:center;justify-content:space-between;gap:5px;}
.fsh-l{display:flex;align-items:center;gap:5px;}
.fsh svg{width:11px;height:11px;fill:var(--blue);}
.fb{padding:10px 13px;display:grid;gap:8px;}
.g4{grid-template-columns:repeat(4,1fr);}
.g3{grid-template-columns:repeat(3,1fr);}
.g2{grid-template-columns:repeat(2,1fr);}
.ifg{display:flex;flex-direction:column;gap:2px;}
label.il{font-size:9px;font-weight:700;color:var(--text-3);text-transform:uppercase;letter-spacing:.5px;}
.ii{height:33px;padding:0 9px;border:1.5px solid var(--border);border-radius:var(--radius);font-size:12.5px;font-family:var(--font-ui);background:var(--surface);color:var(--text);outline:none;width:100%;transition:border-color .15s,box-shadow .15s;}
.ii:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(29,110,245,.08);}
select.ii{cursor:pointer;}
.ia{height:33px;padding:0 9px;border:1.5px solid var(--border);border-radius:var(--radius);font-size:14px;font-weight:700;font-family:var(--font-mono);background:var(--surface);color:var(--text);outline:none;width:100%;transition:border-color .15s,box-shadow .15s;}
.ia:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(29,110,245,.08);}
.ia.rdF:focus{border-color:var(--red);}
.ia.grF:focus{border-color:var(--green);}
/* Extra charges button */
.ex-open-btn{display:flex;align-items:center;gap:6px;padding:5px 11px;border:1.5px solid var(--border);border-radius:var(--radius);background:var(--surface);color:var(--text-2);font-size:11.5px;font-weight:700;cursor:pointer;transition:all .12s;white-space:nowrap;}
.ex-open-btn:hover{border-color:var(--blue);color:var(--blue);}
.ex-open-btn svg{width:13px;height:13px;fill:currentColor;}
.ex-open-btn.has-data{border-color:var(--amber);color:var(--amber);background:var(--amber-dim);}
/* Extra charges summary */
.ex-summary{padding:7px 13px;display:flex;flex-direction:column;gap:3px;}
.ex-sum-row{display:flex;align-items:center;justify-content:space-between;font-size:11.5px;}
.ex-sum-title{color:var(--text-2);}
.ex-sum-amt{font-weight:700;font-family:var(--font-mono);color:var(--amber);}
.ex-empty{font-size:11px;color:var(--text-3);padding:7px 13px;}
/* Totals */
.tot{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:8px 12px;display:grid;grid-template-columns:repeat(5,1fr);box-shadow:var(--shadow-sm);}
.ts{display:flex;flex-direction:column;align-items:center;gap:1px;padding:2px 5px;border-right:1px solid var(--border-dim);}
.ts:last-child{border-right:none;}
.ts-l{font-size:8.5px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text-3);}
.ts-v{font-size:16px;font-weight:800;font-family:var(--font-mono);color:var(--text);}
.ts-v.bl{color:var(--blue);}
.ts-v.gr{color:var(--green);}
.ts-v.rd{color:var(--red);}
.bcfm{width:100%;height:44px;background:linear-gradient(135deg,#15803d,#16a34a);color:#fff;border:none;border-radius:var(--radius);font-size:14px;font-weight:800;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:8px;letter-spacing:.3px;box-shadow:0 3px 12px rgba(21,128,61,.25);transition:all .15s;}
.bcfm:hover:not(:disabled){transform:translateY(-2px);box-shadow:0 5px 16px rgba(21,128,61,.32);}
.bcfm:disabled{background:var(--border);color:var(--text-3);cursor:not-allowed;box-shadow:none;transform:none;}
.bcfm svg{width:16px;height:16px;fill:#fff;}
/* MODAL overlay */
.ov{position:fixed;inset:0;background:rgba(10,15,28,.6);z-index:600;display:flex;align-items:center;justify-content:center;opacity:0;pointer-events:none;transition:opacity .18s;}
.ov.open{opacity:1;pointer-events:all;}
.modal{background:var(--surface);border-radius:12px;box-shadow:0 12px 50px rgba(0,0,0,.3);width:370px;max-width:calc(100vw - 32px);transform:translateY(12px) scale(.97);transition:transform .18s,opacity .18s;opacity:0;display:flex;flex-direction:column;max-height:90vh;}
.ov.open .modal{transform:none;opacity:1;}
/* Extra charges modal */
.ex-modal{width:460px;}
.ex-modal-h{padding:14px 18px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;flex-shrink:0;}
.ex-modal-title{font-size:14px;font-weight:800;color:var(--text);}
.ex-modal-body{flex:1;overflow-y:auto;padding:12px 16px;display:flex;flex-direction:column;gap:6px;}
.ex-modal-body::-webkit-scrollbar{width:3px;}
.ex-modal-body::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}
.ex-row{display:grid;grid-template-columns:1fr 120px 34px;gap:6px;align-items:end;}
.ex-del{width:33px;height:33px;border:1.5px solid var(--border);border-radius:var(--radius);background:var(--surface);cursor:pointer;display:flex;align-items:center;justify-content:center;color:var(--text-3);transition:all .12s;align-self:flex-end;}
.ex-del:hover{background:var(--red-dim);border-color:var(--red);color:var(--red);}
.ex-del svg{width:13px;height:13px;fill:currentColor;}
.ex-add-btn{display:flex;align-items:center;gap:5px;padding:6px 10px;border:1.5px dashed var(--border);border-radius:var(--radius);background:transparent;color:var(--text-3);font-size:11.5px;font-weight:700;cursor:pointer;transition:all .12s;width:100%;justify-content:center;}
.ex-add-btn:hover{border-color:var(--blue);color:var(--blue);}
.ex-add-btn svg{width:13px;height:13px;fill:currentColor;}
.ex-modal-foot{padding:10px 16px;border-top:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;flex-shrink:0;}
.ex-total-line{font-size:12px;font-weight:800;color:var(--text-2);}
.ex-total-line span{color:var(--amber);font-family:var(--font-mono);}
.ex-foot-btns{display:flex;gap:7px;}
.bm{height:35px;padding:0 16px;border-radius:var(--radius);border:none;font-size:12px;font-weight:700;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:6px;transition:all .13s;}
.bm svg{width:13px;height:13px;fill:currentColor;}
.bp{background:var(--blue);color:#fff;}
.bp:hover{background:var(--blue-d);}
.bb{background:var(--surface-alt);color:var(--text-2);border:1px solid var(--border);}
.bb:hover{border-color:var(--blue);color:var(--blue);}
/* Success modal */
.mo-ic{width:44px;height:44px;background:var(--green-dim);border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 11px;}
.mo-ic svg{width:21px;height:21px;fill:var(--green);}
.mo-t{font-size:15px;font-weight:800;color:var(--text);text-align:center;margin-bottom:3px;}
.mo-s{font-size:11px;color:var(--text-3);text-align:center;margin-bottom:16px;}
.mo-btns{display:flex;flex-direction:column;gap:7px;}
.bw{background:#dcfce7;color:#15803d;}
.bw:hover{background:#15803d;color:#fff;}
/* Duplicate warning modal */
.dup-ic{width:44px;height:44px;background:var(--amber-dim);border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 11px;}
.dup-ic svg{width:21px;height:21px;fill:var(--amber);}
.dup-info-box{background:var(--amber-dim);border:1.5px solid #fbbf24;border-radius:var(--radius);padding:10px 13px;margin-bottom:14px;font-size:11.5px;color:var(--amber);line-height:1.6;}
.dup-info-box strong{display:block;font-size:12px;margin-bottom:4px;color:var(--amber);}
/* RECEIPT print */
#rcp{display:none;}
.dues-actions{display:flex;gap:6px;flex-shrink:0;}
.dues-act-btn{height:26px;padding:0 10px;border:1px solid var(--border);border-radius:4px;background:var(--surface-alt);font-size:10px;font-weight:700;cursor:pointer;font-family:var(--font-ui);}
.dues-act-btn:hover{border-color:var(--blue);color:var(--blue);}
.dues-act-btn.del:hover{border-color:var(--red);color:var(--red);}
.dues-edit-inline{display:grid;grid-template-columns:1fr 90px 58px 58px;gap:6px;align-items:center;width:100%;}
.dues-edit-inline input{height:28px;padding:0 8px;border:1px solid var(--border);border-radius:4px;font-size:11px;}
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
.rcp-paid-row .val{font-weight:700;font-family:'Consolas',monospace;}
.rcp-paid-row.paid .val{color:#15803d;}
.rcp-paid-row.due .val{color:#b91c1c;}
.rcp-due-box{display:flex;justify-content:space-between;align-items:center;background:#fff1f1;border:1.5px solid #fca5a5;border-radius:3px;padding:2.5mm 4mm;margin-top:2mm;}
.rcp-due-box .lbl{font-size:9pt;font-weight:800;color:#b91c1c;}
.rcp-due-box .val{font-size:12pt;font-weight:900;font-family:'Consolas',monospace;color:#b91c1c;}
.rcp-clear-box{text-align:center;background:#f0fdf4;border:1.5px solid #86efac;border-radius:3px;padding:2.5mm 4mm;margin-top:2mm;font-size:9pt;font-weight:800;color:#15803d;}
.rcp-sig{display:flex;justify-content:space-between;margin-top:6mm;font-size:7.5pt;gap:10mm;}
.rcp-sig div{flex:1;border-top:1px solid #000;padding-top:2mm;text-align:center;}
.rcp-footer{text-align:center;font-size:7pt;color:#999;margin-top:5mm;padding-top:3mm;border-top:1px solid #e0e0e0;}
.fam-card{border:1px solid #d8e0ee;border-radius:4px;padding:3mm 3.5mm;margin-bottom:2.5mm;background:#fff;}
.fam-card.focus{background:#f0f7ff;border-color:#93c5fd;box-shadow:0 0 0 1px rgba(59,130,246,.12) inset;}
.fam-head{margin-bottom:1.8mm;}
.fam-name{font-size:10pt;font-weight:900;}
.fam-meta{font-size:7.5pt;color:#555;margin-top:1px;}
.fam-line{display:flex;justify-content:space-between;gap:8px;font-size:8pt;padding:1mm 0;border-bottom:1px dotted #e7e7e7;}
.fam-line:last-child{border-bottom:none;}
.fam-line .lbl{color:#333;}
.fam-line .val{font-weight:700;font-family:'Consolas',monospace;text-align:right;}
.fam-line.total{background:#eef4ff;border-top:1px solid #c7d2fe;border-bottom:1px solid #c7d2fe;padding:1.4mm 0;margin-top:1mm;}
.fam-line.due .val{color:#b91c1c;}
.fam-line.clear .val{color:#15803d;}
.fam-totals-box{margin-top:2.5mm;padding-top:1mm;}
}
#toast{position:fixed;bottom:16px;right:16px;background:var(--text);color:var(--surface);padding:7px 13px;border-radius:var(--radius-sm);font-size:11.5px;font-weight:600;opacity:0;pointer-events:none;transition:opacity .2s;z-index:999;}
#toast.on{opacity:1;}
.mode-tabs{display:flex;gap:6px;padding:8px 14px 0;background:var(--surface);border-bottom:1px solid var(--border);flex-shrink:0;}
.mode-tabs-left{flex-direction:column;padding:8px 10px;gap:4px;border-bottom:1px solid var(--border);border-right:none;background:var(--surface-alt);}
.mode-tabs-left .mode-tab{flex:none;height:30px;border-radius:var(--radius-sm);font-size:10px;text-align:left;padding:0 10px;}
.mode-tab{flex:1;height:34px;border:1.5px solid var(--border);border-radius:var(--radius-sm) var(--radius-sm) 0 0;background:var(--surface-alt);color:var(--text-2);font-size:11px;font-weight:800;cursor:pointer;transition:all .12s;font-family:var(--font-ui);}
.mode-tab:hover{border-color:var(--blue);color:var(--blue);}
.mode-tab.active{background:var(--blue);border-color:var(--blue);color:#fff;}
.mode-panel{display:none;flex-direction:column;gap:8px;}
.mode-panel.active{display:flex;}
.family-grid{width:100%;border-collapse:collapse;font-size:11.5px;}
.family-grid th{padding:6px 8px;text-align:left;font-size:9px;font-weight:800;text-transform:uppercase;color:var(--text-3);background:var(--surface-alt);border-bottom:1px solid var(--border);}
.family-grid td{padding:6px 8px;border-bottom:1px solid var(--border-dim);vertical-align:middle;}
.family-grid input[type=number]{width:72px;height:28px;padding:0 6px;border:1px solid var(--border);border-radius:4px;font-size:11px;font-weight:700;font-family:var(--font-mono);}
.family-grid .mini-btn{height:26px;padding:0 8px;border:1px solid var(--border);border-radius:4px;background:var(--surface-alt);font-size:10px;font-weight:700;cursor:pointer;}
.family-grid .mini-btn:hover{border-color:var(--amber);color:var(--amber);}
.class-apply-box{margin-top:10px;padding:10px 12px;background:var(--blue-dim);border:1px solid rgba(29,110,245,.2);border-radius:var(--radius-sm);}
.class-apply-box label{font-size:11px;font-weight:700;color:var(--text-2);display:flex;align-items:center;gap:8px;cursor:pointer;}
.classmate-list{max-height:140px;overflow-y:auto;margin-top:8px;display:flex;flex-direction:column;gap:4px;}
.classmate-item{display:flex;align-items:center;gap:8px;font-size:11px;padding:4px 6px;border-radius:4px;background:var(--surface);}
.classmate-item input{margin:0;}
.ex-summary .ex-preset{border-left:3px solid var(--purple);padding-left:6px;}
.ex-preset-tag{font-size:9px;font-weight:800;color:var(--purple);text-transform:uppercase;}
.ex-remove-btn{border:none;background:var(--red-dim);color:var(--red);border-radius:4px;padding:2px 6px;font-size:9px;font-weight:800;cursor:pointer;margin-left:6px;}
.fam-totals{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;padding:10px 13px;background:var(--surface-alt);border-top:1px solid var(--border);}
.fam-totals .ts-v{font-size:14px;}
.fam-paid-row{padding:0 13px 10px;display:grid;grid-template-columns:1fr 1fr;gap:10px;}
.dues-list{font-size:11.5px;padding:8px 10px;}
.dues-item{display:flex;justify-content:space-between;align-items:center;padding:6px 8px;border:1px solid var(--border);border-radius:var(--radius-sm);margin-bottom:6px;background:var(--surface);}
.prev-due-box{display:flex;flex-direction:column;justify-content:center;min-height:36px;padding:6px 10px;border:1.5px solid var(--border);border-radius:var(--radius-sm);background:var(--surface-alt);cursor:default;transition:border-color .12s,background .12s;}
.prev-due-box.has-due{cursor:pointer;border-color:rgba(185,28,28,.25);background:var(--red-dim);}
.prev-due-box.has-due:hover{border-color:var(--red);}
.prev-due-amt{font-size:13px;font-weight:800;font-family:var(--font-mono);color:var(--text);}
.prev-due-box.has-due .prev-due-amt{color:var(--red);}
.prev-due-hint{font-size:9.5px;color:var(--text-3);margin-top:1px;}
.prev-due-box.has-due .prev-due-hint{color:var(--red);}
.fam-prev-due{font-weight:800;font-family:var(--font-mono);color:var(--text-3);}
.fam-prev-due.has-due{color:var(--red);cursor:pointer;text-decoration:underline dotted;}
.sb2-due.clickable{cursor:pointer;text-decoration:underline dotted;}
.sb2-due.clickable:hover{opacity:.85;}
.prev-dues-total{display:flex;justify-content:space-between;align-items:center;padding:10px 12px;background:var(--red-dim);border:1px solid rgba(185,28,28,.15);border-radius:var(--radius-sm);margin-bottom:10px;font-weight:800;}
.prev-dues-note{font-size:11px;color:var(--text-2);padding:0 2px 10px;line-height:1.5;}
.occ-hint{font-size:11px;color:var(--text-3);padding:0 2px;}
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
		<a href="employee.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M16 11c1.66 0 2.67-1.34 2.67-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.67-1.34 2.67-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg><span>Employee Base</span></div><span class="kbd">F3</span></a>
		<a href="fee.php" class="sb-link active"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg><span>Fee Collection</span></div><span class="kbd">F4</span></a>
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
		<a href="change.php" class="sb-action"><div class="sb-action-left"><svg class="sb-action-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M18 8h-1V6A5 5 0 007 6v2H6a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V10a2 2 0 00-2-2zm-6 9a2 2 0 110-4 2 2 0 010 4zm3.1-9H8.9V6a3.1 3.1 0 016.2 0v2z"/></svg><span>Change Password</span></div><span class="kbd">F10</span></a>
		<a href="logout.php" class="sb-action logout"><div class="sb-action-left"><svg class="sb-action-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M17 8l-1.41 1.41L17.17 11H9v2h8.17l-1.58 1.58L17 16l4-4-4-4zM5 5h7V3H5a2 2 0 00-2 2v14a2 2 0 002 2h7v-2H5V5z"/></svg><span>Logout</span></div><span class="kbd">F11</span></a>
	</div>
</aside>

<!-- MAIN -->
<div class="main">
	<header class="topbar">
		<div>
			<div class="topbar-title">Fee Collection</div>
			<div class="topbar-sub">Collect and manage student fees</div>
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
		<!-- LEFT -->
		<div class="left">
			<div class="mode-tabs mode-tabs-left">
				<button type="button" class="mode-tab active" data-mode="individual" onclick="setMode('individual')">Individual Fee</button>
				<button type="button" class="mode-tab" data-mode="family" onclick="setMode('family')">Family Fee</button>
				<button type="button" class="mode-tab" data-mode="occasional" onclick="setMode('occasional')">Occasional Charge</button>
				<button type="button" class="mode-tab" data-mode="setdues" onclick="setMode('setdues')">Set Extra Dues</button>
			</div>
			<div class="lh">
				<div class="lh-t"><svg viewBox="0 0 24 24"><path d="M15.5 14h-.79l-.28-.27A6.471 6.471 0 0016 9.5 6.5 6.5 0 109.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg>Find Student</div>
				<div class="lh-s">↑↓ navigate · Enter select · Roll # or Name</div>
			</div>
			<div class="sz">
				<div class="fg">
					<label class="lbl">Roll # or Student Name</label>
					<input class="fi" id="sQ" type="text" placeholder="Type to search..." autocomplete="off" autofocus>
				</div>
				<div class="sr">
					<div class="fg">
						<label class="lbl">Class</label>
						<select class="fi" id="sCls">
							<option value="">— All —</option>
							<?php foreach($classes as $c): ?>
							<option value="<?= htmlspecialchars($c) ?>"><?= htmlspecialchars($c) ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<button class="bts" onclick="doSearch()">
						<svg viewBox="0 0 24 24"><path d="M15.5 14h-.79l-.28-.27A6.471 6.471 0 0016 9.5 6.5 6.5 0 109.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg>Search
					</button>
				</div>
			</div>
			<div class="rl" id="rl">
				<div class="r-empty">
					<svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
					<p>Enter roll # or name<br>then press Enter</p>
				</div>
			</div>
		</div>
		<!-- RIGHT -->
		<div class="right">
			<div class="stu-bar" id="stuBar">
				<svg viewBox="0 0 24 24" style="width:22px;height:22px;fill:var(--border);flex-shrink:0"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
				<span class="sb2-ph">Select a student from the left</span>
			</div>
			<div class="fg-wrap" id="fgWrap">
				<!-- INDIVIDUAL -->
				<div class="mode-panel active" id="panelIndividual">
				<!-- Section 1: Monthly fee -->
				<div class="fsec">
					<div class="fsh">
						<div class="fsh-l"><svg viewBox="0 0 24 24"><path d="M17 12h-5v5h5v-5zM16 1v2H8V1H6v2H5c-1.11 0-2 .9-2 2v14c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2h-1V1h-2zm3 18H5V8h14v11z"/></svg>Fee Details</div>
					</div>
					<div class="fb g4">
						<div class="ifg">
							<label class="il">Month</label>
							<select class="ii" id="fMonth" tabindex="1">
								<?php foreach($months as $i=>$m): ?>
								<option value="<?= $i+1 ?>" <?= ($i+1)===$currentMonthNum?'selected':'' ?>><?= $m ?></option>
								<?php endforeach; ?>
							</select>
						</div>
						<div class="ifg">
							<label class="il">Year</label>
							<select class="ii" id="fYear" tabindex="2">
								<?php for($y=$currentYear-2;$y<=$currentYear+1;$y++): ?>
								<option value="<?= $y ?>" <?= $y===$currentYear?'selected':'' ?>><?= $y ?></option>
								<?php endfor; ?>
							</select>
						</div>
						<div class="ifg">
							<label class="il">Monthly Fee (Rs)</label>
							<input class="ia" id="fMonthly" type="number" min="0" step="50" placeholder="2500" tabindex="3" oninput="recalc()">
						</div>
						<div class="ifg">
							<label class="il">Previous Due (Info Only)</label>
							<div class="prev-due-box" id="fPrevBox" onclick="openPrevDuesModal()" title="Previous dues detail">
								<span class="prev-due-amt" id="fPrevDisplay">Rs 0</span>
								<span class="prev-due-hint" id="fPrevHint">No previous dues</span>
							</div>
							<input type="hidden" id="fPrev" value="0">
						</div>
					</div>
				</div>

				<!-- Section 2: Extra Charges (multi) -->
				<div class="fsec">
					<div class="fsh">
						<div class="fsh-l"><svg viewBox="0 0 24 24"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg>Extra Charges</div>
						<button class="ex-open-btn" id="exOpenBtn" onclick="openExModal()" tabindex="5">
							<svg viewBox="0 0 24 24"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg>
							<span id="exBtnLbl">Add Charges</span>
						</button>
					</div>
					<div id="exSummary" class="ex-empty">No extra charges — click the button above</div>
				</div>

				<!-- Section 3: Payment -->
				<div class="fsec">
					<div class="fsh"><div class="fsh-l"><svg viewBox="0 0 24 24"><path d="M20 4H4a2 2 0 00-2 2v12a2 2 0 002 2h16a2 2 0 002-2V6a2 2 0 00-2-2zm0 14H4v-6h16v6zm0-10H4V6h16v2z"/></svg>Payment</div></div>
					<div class="fb" style="grid-template-columns:120px 130px 1fr 1fr;">
						<div class="ifg">
							<label class="il">Discount (Rs)</label>
							<input class="ia rdF" id="fDiscount" type="number" min="0" step="50" placeholder="0" tabindex="6" oninput="recalc()">
						</div>
						<div class="ifg">
							<label class="il">Amount Paid (Rs)</label>
							<input class="ia grF" id="fPaid" type="number" min="0" step="50" placeholder="0" tabindex="7" oninput="onPaidInput()">
						</div>
						<div class="ifg">
							<label class="il">Method</label>
							<select class="ii" id="fMethod" tabindex="8">
								<option>Cash</option><option>Bank Transfer</option><option>Cheque</option><option>JazzCash</option><option>EasyPaisa</option>
							</select>
						</div>
						<div class="ifg">
							<label class="il">Date</label>
							<input class="ii" id="fDate" type="date" value="<?= $today ?>" tabindex="9">
						</div>
					</div>
					<div style="padding:0 13px 10px;">
						<div class="ifg">
							<label class="il">Note (Optional)</label>
							<input class="ii" id="fNotes" type="text" placeholder="Koi khas baat..." tabindex="10">
						</div>
					</div>
				</div>

				<!-- Totals -->
				<div class="tot">
					<div class="ts"><span class="ts-l">Monthly</span><span class="ts-v" id="tM">0</span></div>
					<div class="ts"><span class="ts-l">Gross</span><span class="ts-v" id="tG">0</span></div>
					<div class="ts"><span class="ts-l">Net Payable</span><span class="ts-v bl" id="tN">0</span></div>
					<div class="ts"><span class="ts-l">Paid</span><span class="ts-v gr" id="tP">0</span></div>
					<div class="ts"><span class="ts-l">Remaining</span><span class="ts-v rd" id="tR">0</span></div>
				</div>
				<button class="bcfm" id="btnCfm" tabindex="11" onclick="submitFee()">
					<svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg> Confirm Payment — Enter
				</button>
				</div>

				<!-- FAMILY -->
				<div class="mode-panel" id="panelFamily">
					<div class="fsec">
						<div class="fsh"><div class="fsh-l">Family Batch — Shared Period</div></div>
						<div class="fb g4">
							<div class="ifg"><label class="il">Month</label><select class="ii" id="famMonth"><?php foreach($months as $i=>$m): ?><option value="<?= $i+1 ?>" <?= ($i+1)===$currentMonthNum?'selected':'' ?>><?= $m ?></option><?php endforeach; ?></select></div>
							<div class="ifg"><label class="il">Year</label><select class="ii" id="famYear"><?php for($y=$currentYear-2;$y<=$currentYear+1;$y++): ?><option value="<?= $y ?>" <?= $y===$currentYear?'selected':'' ?>><?= $y ?></option><?php endfor; ?></select></div>
							<div class="ifg"><label class="il">Method</label><select class="ii" id="famMethod"><option>Cash</option><option>Bank Transfer</option><option>JazzCash</option><option>EasyPaisa</option></select></div>
							<div class="ifg"><label class="il">Date</label><input class="ii" id="famDate" type="date" value="<?= $today ?>"></div>
						</div>
					</div>
					<div class="fsec">
						<div class="fsh"><div class="fsh-l">Siblings (same Father CNIC)</div></div>
						<div style="padding:8px 10px;overflow:auto;max-height:220px;" id="familyTableWrap">
							<p class="occ-hint">Select a student with family CNIC to load siblings.</p>
						</div>
						<div class="fam-totals">
							<div class="ts"><span class="ts-l">Family Net</span><span class="ts-v bl" id="famTotalNet">0</span></div>
							<div class="ts"><span class="ts-l">Discount</span><span class="ts-v" id="famTotalDisc">0</span></div>
							<div class="ts"><span class="ts-l">Remaining</span><span class="ts-v rd" id="famTotalRem">0</span></div>
						</div>
						<div class="fam-paid-row">
							<div class="ifg"><label class="il">Amount Paid (Rs)</label><input class="ia grF" id="famPaid" type="number" min="0" step="50" placeholder="0" oninput="onFamPaidInput()"></div>
							<div class="ifg"><label class="il">Note (Optional)</label><input class="ii" id="famNotes" type="text" placeholder="Family payment note"></div>
						</div>
					</div>
					<button class="bcfm" id="btnFamCfm" onclick="submitFamilyFee()">
						<svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg> Collect Family Fees
					</button>
				</div>

				<!-- OCCASIONAL -->
				<div class="mode-panel" id="panelOccasional">
					<div class="fsec">
						<div class="fsh"><div class="fsh-l">One-time / Tour / Special Charge</div></div>
						<div class="fb g2">
							<div class="ifg"><label class="il">Charge Title *</label><input class="ii" id="occTitle" type="text" placeholder="e.g. School Tour, Paper Money"></div>
							<div class="ifg"><label class="il">Amount (Rs) *</label><input class="ia" id="occAmount" type="number" min="0" step="50" placeholder="500" oninput="recalcOcc()"></div>
							<div class="ifg"><label class="il">Discount (Rs)</label><input class="ia rdF" id="occDiscount" type="number" min="0" step="50" placeholder="0" oninput="recalcOcc()"></div>
							<div class="ifg"><label class="il">Net Payable (Rs)</label><input class="ia" id="occNet" type="number" readonly style="background:var(--blue-dim);font-weight:800;"></div>
							<div class="ifg"><label class="il">Amount Paid (Rs)</label><input class="ia grF" id="occPaid" type="number" min="0" step="50" placeholder="0" oninput="onOccPaidInput()"></div>
							<div class="ifg"><label class="il">Method</label><select class="ii" id="occMethod"><option>Cash</option><option>Bank Transfer</option><option>JazzCash</option></select></div>
							<div class="ifg"><label class="il">Link to Month (optional)</label><select class="ii" id="occLinkMonth"><option value="0">— Not linked —</option><?php foreach($months as $i=>$m): ?><option value="<?= $i+1 ?>"><?= $m ?></option><?php endforeach; ?></select></div>
							<div class="ifg"><label class="il">Link Year</label><select class="ii" id="occLinkYear"><?php for($y=$currentYear-1;$y<=$currentYear+1;$y++): ?><option value="<?= $y ?>" <?= $y===$currentYear?'selected':'' ?>><?= $y ?></option><?php endfor; ?></select></div>
							<div class="ifg" style="grid-column:1/-1;"><label class="il">Note</label><input class="ii" id="occNotes" type="text" placeholder="Optional note"></div>
						</div>
						<div style="padding:0 13px 12px;">
							<div class="class-apply-box">
								<label><input type="checkbox" id="occApplyClass" onchange="toggleOccClassList()"> Apply this charge to entire class (uncheck students to exclude)</label>
								<div class="classmate-list" id="occClassList" style="display:none;"></div>
							</div>
						</div>
					</div>
					<button class="bcfm" id="btnOccCfm" onclick="submitOccasional()">
						<svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg> Collect Occasional Charge
					</button>
				</div>

				<!-- SET EXTRA DUES -->
				<div class="mode-panel" id="panelSetDues">
					<div class="fsec">
						<div class="fsh"><div class="fsh-l">Class-wide Preset Extra Dues</div></div>
						<p class="occ-hint" style="padding:0 13px 8px;">Set charges for a class and month. Saved charges appear below where you can edit or delete them. New charges are added without removing existing ones.</p>
						<div class="fb g3">
							<div class="ifg"><label class="il">Class *</label>
								<select class="ii" id="duesClass">
									<option value="">— Select Class —</option>
									<?php foreach($classes as $c): ?>
									<option value="<?= htmlspecialchars($c) ?>"><?= htmlspecialchars($c) ?></option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="ifg"><label class="il">Month</label><select class="ii" id="duesMonth"><?php foreach($months as $i=>$m): ?><option value="<?= $i+1 ?>" <?= ($i+1)===$currentMonthNum?'selected':'' ?>><?= $m ?></option><?php endforeach; ?></select></div>
							<div class="ifg"><label class="il">Year</label><select class="ii" id="duesYear"><?php for($y=$currentYear-2;$y<=$currentYear+1;$y++): ?><option value="<?= $y ?>" <?= $y===$currentYear?'selected':'' ?>><?= $y ?></option><?php endfor; ?></select></div>
						</div>
						<div style="padding:0 13px 8px;">
							<button class="ex-open-btn" type="button" onclick="openDuesChargeModal()"><svg viewBox="0 0 24 24"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg> Add Charge Row</button>
						</div>
						<div id="duesChargeRows" style="padding:0 13px 8px;"></div>
						<div style="padding:0 13px 12px;">
							<button class="bcfm" type="button" onclick="saveClassDues()" style="margin-top:0;height:38px;">
								<svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg> Add New Charges
							</button>
						</div>
						<div class="fsh"><div class="fsh-l">Saved for Selected Period</div></div>
						<div class="dues-list" id="duesSavedList"><p class="occ-hint">Select class to view saved dues.</p></div>
					</div>
				</div>
			</div>
		</div>
	</div>
</div>

<!-- ═══ EXTRA CHARGES MODAL ════════════════════════════════════════════ -->
<div class="ov" id="exModal">
	<div class="modal ex-modal">
		<div class="ex-modal-h">
			<span class="ex-modal-title">Add Extra Charges</span>
			<button style="border:none;background:none;cursor:pointer;color:var(--text-3);padding:4px;" onclick="closeExModal()">
				<svg viewBox="0 0 24 24" style="width:18px;height:18px;fill:currentColor"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12 19 6.41z"/></svg>
			</button>
		</div>
		<div class="ex-modal-body" id="exRows">
			<!-- rows injected by JS -->
		</div>
		<div style="padding:4px 16px 8px;">
			<button class="ex-add-btn" onclick="addExRow()">
				<svg viewBox="0 0 24 24"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg>
				Add another charge
			</button>
		</div>
		<div style="padding:0 16px 8px;">
			<div class="class-apply-box" id="exClassApplyBox">
				<label><input type="checkbox" id="exApplyClass" onchange="toggleExClassList()"> Apply these charges to entire class (uncheck to exclude students)</label>
				<div class="classmate-list" id="exClassList" style="display:none;"></div>
			</div>
		</div>
		<div class="ex-modal-foot">
			<div class="ex-total-line">Total: <span id="exModalTotal">Rs 0</span></div>
			<div class="ex-foot-btns">
				<button class="bm bb" onclick="closeExModal()">Cancel</button>
				<button class="bm bp" onclick="applyExtras()">
					<svg viewBox="0 0 24 24" style="width:13px;height:13px;fill:#fff"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg>
					Apply
				</button>
			</div>
		</div>
	</div>
</div>

<!-- ═══ PREVIOUS DUES INFO MODAL ═══════════════════════════════════════ -->
<div class="ov" id="prevDuesModal">
	<div class="modal" style="padding:20px;max-width:440px;">
		<div class="mo-t" id="prevDuesTitle" style="font-size:14px;margin-bottom:8px;">Previous Dues</div>
		<div class="prev-dues-total"><span>Total Outstanding</span><span id="prevDuesTotal" style="color:var(--red);font-family:var(--font-mono);">Rs 0</span></div>
		<p class="prev-dues-note">Yeh sirf maloomat ke liye hai. Previous dues collect karne ke liye <a href="record.php" style="color:var(--blue);font-weight:700;">Records (F6)</a> page par jayein.</p>
		<div class="dues-list" id="prevDuesBody"><p class="occ-hint">Loading...</p></div>
		<div class="mo-btns" style="margin-top:8px;">
			<button class="bm bb" style="width:100%;height:38px;" onclick="closePrevDuesModal()">Close</button>
		</div>
	</div>
</div>

<!-- ═══ DUPLICATE WARNING MODAL ══════════════════════════════════════ -->
<div class="ov" id="dupModal">
	<div class="modal" style="padding:24px;">
		<div class="dup-ic">
			<svg viewBox="0 0 24 24"><path d="M1 21h22L12 2 1 21zm12-3h-2v-2h2v2zm0-4h-2v-4h2v4z"/></svg>
		</div>
		<div class="mo-t" style="color:var(--amber);">Fee Already Collected</div>
		<div class="mo-s" style="margin-bottom:10px;">This student's fee for this month already exists in the database and cannot be collected again.</div>
		<div class="dup-info-box" id="dupInfoBox">
			<strong>Existing Entry:</strong>
			<span id="dupInfoText">—</span>
		</div>
		<div class="mo-btns">
			<button class="bm bb" style="width:100%;height:39px;font-size:12.5px;" onclick="cancelDup()">
				<svg viewBox="0 0 24 24" style="width:13px;height:13px;fill:currentColor"><path d="M20 11H7.83l5.59-5.59L12 4l-8 8 8 8 1.41-1.41L7.83 13H20v-2z"/></svg>
				Close
			</button>
		</div>
	</div>
</div>

<!-- ═══ SUCCESS MODAL ════════════════════════════════════════════════== -->
<div class="ov" id="modal">
	<div class="modal" style="padding:24px;">
		<div class="mo-ic"><svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg></div>
		<div class="mo-t">Fee Collected Successfully</div>
		<div class="mo-s" id="moS">—</div>
		<div class="mo-btns">
			<button class="bm bp" style="width:100%;height:39px;" onclick="doPrint()">
				<svg viewBox="0 0 24 24" style="width:14px;height:14px;fill:#fff"><path d="M19 8H5c-1.66 0-3 1.34-3 3v6h4v4h12v-4h4v-6c0-1.66-1.34-3-3-3zm-3 11H8v-5h8v5zm3-7c-.55 0-1-.45-1-1s.45-1 1-1 1 .45 1 1-.45 1-1 1zm-1-9H6v4h12V3z"/></svg>
				Print Receipt
			</button>
			<button class="bm bw" style="width:100%;height:39px;" id="btnWA" onclick="doWA()">
				<svg viewBox="0 0 24 24" style="width:14px;height:14px;fill:currentColor"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg>
				Send WhatsApp Message
			</button>
			<button class="bm bb" style="width:100%;height:39px;" onclick="goBack()">
				<svg viewBox="0 0 24 24" style="width:13px;height:13px;fill:currentColor"><path d="M20 11H7.83l5.59-5.59L12 4l-8 8 8 8 1.41-1.41L7.83 13H20v-2z"/></svg>
				Back — Next Fee
			</button>
		</div>
	</div>
</div>

<!-- RECEIPT print (content injected by JS) -->
<div id="rcp" class="rcp-thermal"></div>

<div id="toast"></div>
<script>
/* Clock */
const DAYS=['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
const MONTHS_S=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
function pad(n){return String(n).padStart(2,'0');}
function tick(){const n=new Date();let h=n.getHours(),m=n.getMinutes(),s=n.getSeconds();const ap=h>=12?'PM':'AM';h=h%12||12;document.getElementById('clock').textContent=`${pad(h)}:${pad(m)}:${pad(s)} ${ap}`;document.getElementById('dateStr').textContent=`${DAYS[n.getDay()]}, ${n.getDate()} ${MONTHS_S[n.getMonth()]} ${n.getFullYear()}`;}
tick();setInterval(tick,1000);

/* Theme */
const html=document.documentElement,pill=document.getElementById('themePill'),lbl=document.getElementById('themeLabel');
const saved=(()=>{try{return localStorage.getItem('vss-theme');}catch(e){return null;}})();
setTheme(saved||'light');
pill.addEventListener('click',()=>setTheme(html.dataset.theme==='light'?'dark':'light'));
function setTheme(t){html.dataset.theme=t;lbl.textContent=t==='dark'?'Dark':'Light';try{localStorage.setItem('vss-theme',t);}catch(e){}}

/* Toast */
let _tt;
function toast(m){const el=document.getElementById('toast');el.textContent=m;el.classList.add('on');clearTimeout(_tt);_tt=setTimeout(()=>el.classList.remove('on'),2200);}

/* State */
let student=null,lastRes=null,hiIdx=-1,results=[];
let extras=[],presetExtras=[],familyMembers=[],classmates=[];
let familyExtrasMap={},familyPresetMap={},familyDiscountMap={};
let currentMode='individual';
let _dupConfirmed=false;
let _paidManual=false,_famPaidManual=false,_occPaidManual=false;
let duesCharges=[];
let lastFamilyBatch=null;

function setMode(mode){
	currentMode=mode;
	document.querySelectorAll('.mode-tab').forEach(t=>t.classList.toggle('active',t.dataset.mode===mode));
	document.querySelectorAll('.mode-panel').forEach(p=>p.classList.remove('active'));
	const map={individual:'panelIndividual',family:'panelFamily',occasional:'panelOccasional',setdues:'panelSetDues'};
	document.getElementById(map[mode])?.classList.add('active');
	if(mode==='family') loadFamilyPanel();
	if(mode==='occasional'){ recalcOcc(); loadOccClassList(); }
	if(mode==='setdues'){ duesCharges=[{title:'',amount:''}]; renderDuesRows(); loadSavedClassDues(); }
	if(mode==='individual' && student) loadPresetExtras();
}

/* Search */
let _st;
document.getElementById('sQ').addEventListener('input',()=>{clearTimeout(_st);_st=setTimeout(doSearch,280);});
document.getElementById('sCls').addEventListener('change',doSearch);

function doSearch(){
	const q=document.getElementById('sQ').value.trim();
	const cls=document.getElementById('sCls').value;
	if(!q&&!cls)return;
	fetch(`fee.php?q=${encodeURIComponent(q)}&cls=${encodeURIComponent(cls)}`)
		.then(r=>r.json()).then(renderResults).catch(()=>toast('Search error'));
}

function renderResults(data){
	results=data;hiIdx=-1;
	const el=document.getElementById('rl');
	if(!data.length){el.innerHTML=`<div class="r-empty"><svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg><p>No students found.</p></div>`;return;}
	el.innerHTML=data.map((s,i)=>`<div class="ri" data-i="${i}" onclick="selectStudent(${i})"><div class="ri-av">${esc(s.name||'?').toUpperCase().slice(0,2)}</div><div class="ri-inf"><div class="ri-nm">${esc(s.name)}</div><div class="ri-cls">Class ${esc(s.class_name||'—')} · ${esc(s.section_name||'—')} · ${esc(s.father_name||'—')}</div></div><div class="ri-fee">Rs ${fmt(s.monthly_fee)}</div><div class="ri-roll">${s.roll_no||'—'}</div></div>`).join('');
	if(data.length===1)selectStudent(0);
}

function hilite(idx){document.querySelectorAll('.ri').forEach((el,i)=>{el.classList.toggle('hi',i===idx);if(i===idx)el.scrollIntoView({block:'nearest'});});hiIdx=idx;}

function selectStudent(idx){
	student=results[idx];
	document.querySelectorAll('.ri').forEach((el,i)=>el.classList.toggle('sel',i===idx));
	hiIdx=idx;
	const bar=document.getElementById('stuBar');
	bar.className='stu-bar filled';
	bar.innerHTML=`<div class="sb2-av">${esc(student.name||'?').toUpperCase().slice(0,2)}</div><div><div class="sb2-nm">${esc(student.name)}</div><div class="sb2-mt">Class ${esc(student.class_name||'—')} · ${esc(student.section_name||'—')} · Roll # ${student.roll_no||'—'}</div></div><div class="sb2-r"><div class="sb2-fee">Rs ${fmt(student.monthly_fee)} / month</div><div class="sb2-due${+student.due_amount>0?' clickable':''}" ${+student.due_amount>0?'onclick="openPrevDuesModal()" title="Previous dues detail"':''}>${+student.due_amount>0?'Prev Due: Rs '+fmt(student.due_amount)+' (view)':'No dues ✓'}</div></div>`;
	document.getElementById('fMonthly').value=student.monthly_fee||0;
	updatePrevDueDisplay(student.due_amount||0);
	document.getElementById('fDiscount').value=0;
	document.getElementById('fNotes').value='';
	extras=[]; presetExtras=[]; familyExtrasMap={}; familyPresetMap={}; familyDiscountMap={};
	_dupConfirmed=false; _paidManual=false; _famPaidManual=false; _occPaidManual=false;
	updateExSummary();
	loadPresetExtras();
	recalc();
	loadClassmates();
	if(currentMode==='family') loadFamilyPanel();
	if(currentMode==='occasional'){ recalcOcc(); loadOccClassList(); }
	setTimeout(()=>document.getElementById('fMonth').focus(),60);
}

function loadPresetExtras(){
	if(!student){ presetExtras=[]; updateExSummary(); recalc(); return; }
	const month=document.getElementById('fMonth')?.value || document.getElementById('famMonth')?.value;
	const year=document.getElementById('fYear')?.value || document.getElementById('famYear')?.value;
	fetch(`fee.php?preset_extras=${student.id}&month=${month}&year=${year}`)
		.then(r=>r.json()).then(d=>{ presetExtras=d||[]; updateExSummary(); recalc(); })
		.catch(()=>{ presetExtras=[]; updateExSummary(); recalc(); });
}

function loadMemberPresets(memberId, month, year){
	return fetch(`fee.php?preset_extras=${memberId}&month=${month}&year=${year}`).then(r=>r.json()).then(d=>d||[]).catch(()=>[]);
}

function removePresetExtra(id, forStudentId){
	if(!student) return;
	const sid=forStudentId||student.id;
	if(sid===student.id){
		presetExtras=presetExtras.filter(p=>p.id!==id);
		updateExSummary();
		recalc();
	}
	if(familyPresetMap[sid]) familyPresetMap[sid]=familyPresetMap[sid].filter(p=>p.id!==id);
	loadFamilyPanel();
	toast('Preset removed for this collection');
}

function getAllExtras(){
	return [...presetExtras, ...extras];
}

function onPaidInput(){ _paidManual=true; recalcTotalsOnly(); }
function onFamPaidInput(){ _famPaidManual=true; recalcFamilyTotalsOnly(); }
function onOccPaidInput(){ _occPaidManual=true; }

document.getElementById('fMonth').addEventListener('change',()=>{ _paidManual=false; loadPresetExtras(); });
document.getElementById('fYear').addEventListener('change',()=>{ _paidManual=false; loadPresetExtras(); });
document.getElementById('fMonthly').addEventListener('input',()=>{ _paidManual=false; recalc(); });
document.getElementById('fDiscount').addEventListener('input',()=>{ _paidManual=false; recalc(); });
document.getElementById('famMonth')?.addEventListener('change',()=>{ _famPaidManual=false; loadFamilyPanel(); });
document.getElementById('famYear')?.addEventListener('change',()=>{ _famPaidManual=false; loadFamilyPanel(); });
document.getElementById('duesClass')?.addEventListener('change',loadSavedClassDues);
document.getElementById('duesMonth')?.addEventListener('change',loadSavedClassDues);
document.getElementById('duesYear')?.addEventListener('change',loadSavedClassDues);

function loadClassmates(){
	if(!student){ classmates=[]; return; }
	fetch(`fee.php?classmates=${student.id}`).then(r=>r.json()).then(d=>{ classmates=d||[]; }).catch(()=>{classmates=[];});
}

function renderClassmateList(containerId, prefix){
	const el=document.getElementById(containerId);
	if(!el||!student) return;
	if(!classmates.length){
		el.innerHTML='<p class="occ-hint">No classmates found.</p>';
		return;
	}
	el.innerHTML=classmates.map(c=>{
		const isSelf=(+c.id==+student.id);
		return `<label class="classmate-item"><input type="checkbox" class="${prefix}-cls-cb" value="${c.id}" ${isSelf?'':'checked'}> <span>Roll ${c.roll_no} — ${esc(c.name)}${isSelf?' (current)':''}</span></label>`;
	}).join('');
}

function toggleExClassList(){
	const on=document.getElementById('exApplyClass').checked;
	const el=document.getElementById('exClassList');
	el.style.display=on?'block':'none';
	if(on) renderClassmateList('exClassList','ex');
}

function toggleOccClassList(){
	const on=document.getElementById('occApplyClass').checked;
	const el=document.getElementById('occClassList');
	el.style.display=on?'block':'none';
	if(on) renderClassmateList('occClassList','occ');
}

function loadOccClassList(){ if(student) renderClassmateList('occClassList','occ'); }

function getExcludedIds(prefix){
	return [...document.querySelectorAll(`.${prefix}-cls-cb:not(:checked)`)].map(cb=>parseInt(cb.value,10));
}

function loadFamilyPanel(){
	const wrap=document.getElementById('familyTableWrap');
	if(!student){ wrap.innerHTML='<p class="occ-hint">Select a student first.</p>'; return; }
	wrap.innerHTML='<p class="occ-hint">Loading family...</p>';
	const fMonth=document.getElementById('famMonth').value;
	const fYear=document.getElementById('famYear').value;
	fetch(`fee.php?family=${student.id}&month=${fMonth}&year=${fYear}`).then(r=>r.json()).then(async d=>{
		if(!d.ok||!d.members||!d.members.length){
			wrap.innerHTML='<p class="occ-hint">No family found. Add Father CNIC in Student Base.</p>';
			familyMembers=[]; recalcFamily();
			return;
		}
		familyMembers=d.members;
		familyPresetMap={};
		for(const m of d.members){
			familyPresetMap[m.id]=await loadMemberPresets(m.id,fMonth,fYear);
			if(familyDiscountMap[m.id]===undefined) familyDiscountMap[m.id]=0;
		}
		if(!d.has_cnic && d.members.length===1){
			wrap.innerHTML='<p class="occ-hint">Father CNIC missing — only this student loaded.</p>';
		}
		const alreadyPaidCount=d.members.filter(m=>m.already_paid).length;
		const months=['January','February','March','April','May','June','July','August','September','October','November','December'];
		const warning = alreadyPaidCount ? `<div class="occ-hint" style="color:var(--amber);margin-bottom:12px;">${alreadyPaidCount} member${alreadyPaidCount>1?'s':''} already paid for ${months[fMonth-1]||''} ${fYear}. These entries cannot be collected again.</div>` : '';
		wrap.innerHTML=warning + `<table class="family-grid"><thead><tr><th>✓</th><th>Name</th><th>Class</th><th>Monthly</th><th>Prev Due</th><th>Disc</th><th>Extras</th><th>Net</th></tr></thead><tbody>${
			d.members.map(m=>{
				const id=m.id;
				const paid = !!m.already_paid;
				const manual=familyExtrasMap[id]||[];
				const presets=familyPresetMap[id]||[];
				const allEx=[...presets,...manual];
				const exTotal=allEx.reduce((s,e)=>s+e.amount,0);
				const disc=familyDiscountMap[id]||0;
				const dueAmt=+m.due_amount||0;
				const net=Math.max(0,(+m.monthly_fee||0)+exTotal-disc);
				const dueCell=dueAmt>0
					? `<span class="fam-prev-due has-due" onclick="openPrevDuesModal(${id})" title="Previous dues detail">Rs ${fmt(dueAmt)}</span>`
					: `<span class="fam-prev-due">—</span>`;
				return `<tr data-fam-id="${id}"${paid?' class="already-paid"':''}>
				<td><input type="checkbox" class="fam-inc" data-id="${id}" ${paid?'disabled':''} ${paid?'':'checked'} onchange="recalcFamily()"></td>
				<td>${esc(m.name)}${paid?'<div style="font-size:11px;color:var(--amber);margin-top:4px;">Already paid for this month</div>':''}</td><td>${esc(m.class_name)}</td>
				<td><input type="number" class="fam-monthly" data-id="${id}" value="${m.monthly_fee||0}" step="50" oninput="recalcFamily()" ${paid?'disabled':''}></td>
				<td>${dueCell}</td>
				<td><input type="number" class="fam-disc" data-id="${id}" value="${disc}" step="50" oninput="onFamDiscInput(${id},this.value)" ${paid?'disabled':''}></td>
				<td><button type="button" class="mini-btn" onclick="openFamilyExtras(${id})" ${paid?'disabled':''}>${allEx.length?allEx.length+' · Rs '+fmt(exTotal):'Add'}</button>
				${presets.map(p=>`<div style="margin-top:3px;"><span class="ex-preset-tag">Preset</span> ${esc(p.title)} Rs ${fmt(p.amount)} <button type="button" class="ex-remove-btn" onclick="removePresetExtra(${p.id},${id})">Remove</button></div>`).join('')}</td>
				<td class="fam-net" data-id="${id}">Rs ${fmt(net)}</td></tr>`;
			}).join('')
		}</tbody></table>`;
		recalcFamily();
	}).catch(()=>{ wrap.innerHTML='<p class="occ-hint">Failed to load family.</p>'; });
}

function onFamDiscInput(id,val){
	familyDiscountMap[id]=parseFloat(val)||0;
	_famPaidManual=false;
	recalcFamily();
}

function getFamilyRowData(id){
	const monthly=parseFloat(document.querySelector(`.fam-monthly[data-id="${id}"]`)?.value)||0;
	const member=familyMembers.find(m=>m.id===id);
	const due=parseFloat(member?.due_amount)||0;
	const disc=familyDiscountMap[id]||0;
	const presets=familyPresetMap[id]||[];
	const manual=familyExtrasMap[id]||[];
	const allEx=[...presets,...manual];
	const exTotal=allEx.reduce((s,e)=>s+e.amount,0);
	const net=Math.max(0,monthly+exTotal-disc);
	return {monthly,due,disc,presets,manual,allEx,net};
}

function recalcFamily(){
	let totalNet=0,totalDisc=0;
	document.querySelectorAll('.fam-inc:checked').forEach(cb=>{
		const id=parseInt(cb.dataset.id,10);
		const row=getFamilyRowData(id);
		totalNet+=row.net;
		totalDisc+=row.disc;
		const cell=document.querySelector(`.fam-net[data-id="${id}"]`);
		if(cell) cell.textContent='Rs '+fmt(row.net);
	});
	document.getElementById('famTotalNet').textContent=fmt(totalNet);
	document.getElementById('famTotalDisc').textContent=fmt(totalDisc);
	const paidEl=document.getElementById('famPaid');
	if(!_famPaidManual) paidEl.value=totalNet||'';
	const paid=parseFloat(paidEl.value)||0;
	document.getElementById('famTotalRem').textContent=fmt(Math.max(0,totalNet-paid));
}

function recalcFamilyTotalsOnly(){
	let totalNet=0;
	document.querySelectorAll('.fam-inc:checked').forEach(cb=>{
		totalNet+=getFamilyRowData(parseInt(cb.dataset.id,10)).net;
	});
	const paid=parseFloat(document.getElementById('famPaid').value)||0;
	document.getElementById('famTotalRem').textContent=fmt(Math.max(0,totalNet-paid));
}

let _famExTarget=null;
function openFamilyExtras(sid){
	_famExTarget=sid;
	extras=[...(familyExtrasMap[sid]||[])];
	openExModal(true);
}

function syncOccPaid(){ recalcOcc(); }

function recalcOcc(){
	const amount=parseFloat(document.getElementById('occAmount').value)||0;
	const disc=parseFloat(document.getElementById('occDiscount').value)||0;
	const net=Math.max(0,amount-disc);
	document.getElementById('occNet').value=net;
	const paid=document.getElementById('occPaid');
	if(!_occPaidManual || !paid.value || +paid.value===0) paid.value=net;
}

/* Extra charges modal */
function openExModal(forFamily=false){
	if(forFamily!==true) _famExTarget=null;
	renderExRows();
	const classBox=document.getElementById('exClassApplyBox');
	if(classBox) classBox.style.display=_famExTarget?'none':'block';
	document.getElementById('exModal').classList.add('open');
	if(!_famExTarget) toggleExClassList();
	setTimeout(()=>{const first=document.querySelector('#exRows .ii[type=text]');if(first)first.focus();},120);
}
function closeExModal(){document.getElementById('exModal').classList.remove('open');}

function renderExRows(){
	const cont=document.getElementById('exRows');
	if(extras.length===0){
		cont.innerHTML='';
		addExRow();
	} else {
		cont.innerHTML=extras.map((ex,i)=>exRowHTML(i,ex.title,ex.amount)).join('');
	}
	calcExTotal();
}

function exRowHTML(i,title,amount){
	return `<div class="ex-row" data-idx="${i}">
		<div class="ifg"><label class="il">Charge name</label><input class="ii" type="text" placeholder="e.g. Paper Money" value="${esc(title||'')}" oninput="calcExTotal()"></div>
		<div class="ifg"><label class="il">Amount (Rs)</label><input class="ia" type="number" min="0" step="50" placeholder="0" value="${amount||''}" oninput="calcExTotal()"></div>
		<button class="ex-del" onclick="removeExRow(this)" title="Remove"><svg viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg></button>
	</div>`;
}

function addExRow(){
	const cont=document.getElementById('exRows');
	const div=document.createElement('div');
	div.className='ex-row';
	div.innerHTML=`<div class="ifg"><label class="il">Charge name</label><input class="ii" type="text" placeholder="e.g. Pencil Charges" oninput="calcExTotal()"></div><div class="ifg"><label class="il">Amount (Rs)</label><input class="ia" type="number" min="0" step="50" placeholder="0" oninput="calcExTotal()"></div><button class="ex-del" onclick="removeExRow(this)" title="Remove"><svg viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg></button>`;
	cont.appendChild(div);
	div.querySelector('input[type=text]').focus();
	calcExTotal();
}

function removeExRow(btn){
	const row=btn.closest('.ex-row');
	if(document.querySelectorAll('#exRows .ex-row').length<=1){
		row.querySelectorAll('input').forEach(i=>i.value='');
		calcExTotal();return;
	}
	row.remove();calcExTotal();
}

function calcExTotal(){
	let t=0;
	document.querySelectorAll('#exRows input[type=number]').forEach(i=>t+=parseFloat(i.value)||0);
	document.getElementById('exModalTotal').textContent='Rs '+fmt(t);
}

function applyExtras(){
	const rows=[];
	document.querySelectorAll('#exRows .ex-row').forEach(row=>{
		const t=row.querySelector('input[type=text]').value.trim();
		const a=parseFloat(row.querySelector('input[type=number]').value)||0;
		if(t||a) rows.push({title:t||'Extra Charge',amount:a});
	});
	if(_famExTarget){
		familyExtrasMap[_famExTarget]=rows;
		_famExTarget=null;
		closeExModal();
		loadFamilyPanel();
		return;
	}
	extras=rows;
	_paidManual=false;
	updateExSummary();
	recalc();
	closeExModal();
}

function updateExSummary(){
	const cont=document.getElementById('exSummary');
	const btn=document.getElementById('exOpenBtn');
	const lbl=document.getElementById('exBtnLbl');
	const all=getAllExtras();
	if(!all.length){
		cont.className='ex-empty';
		cont.textContent='No extra charges — presets load automatically when set';
		btn.classList.remove('has-data');
		lbl.textContent='Add Charges';
		return;
	}
	btn.classList.add('has-data');
	const total=all.reduce((s,e)=>s+e.amount,0);
	lbl.textContent=`${all.length} charge · Rs ${fmt(total)}`;
	cont.className='ex-summary';
	let html='';
	presetExtras.forEach(p=>{
		html+=`<div class="ex-sum-row ex-preset"><span class="ex-sum-title"><span class="ex-preset-tag">Preset</span> ${esc(p.title)}</span><span><span class="ex-sum-amt">Rs ${fmt(p.amount)}</span><button type="button" class="ex-remove-btn" onclick="removePresetExtra(${p.id})">Remove</button></span></div>`;
	});
	extras.forEach(e=>{
		html+=`<div class="ex-sum-row"><span class="ex-sum-title">${esc(e.title)}</span><span class="ex-sum-amt">Rs ${fmt(e.amount)}</span></div>`;
	});
	cont.innerHTML=html;
}

/* Recalc totals */
function recalc(){
	const m=v('fMonthly'),d=v('fDiscount');
	const exTotal=getAllExtras().reduce((s,e)=>s+e.amount,0);
	const gross=m+exTotal,net=Math.max(0,gross-d);
	if(!_paidManual){
		document.getElementById('fPaid').value=net||'';
	}
	const paid=v('fPaid');
	const rem=Math.max(0,net-paid);
	document.getElementById('tM').textContent=fmt(m);
	document.getElementById('tG').textContent=fmt(gross);
	document.getElementById('tN').textContent=fmt(net);
	document.getElementById('tP').textContent=fmt(paid);
	document.getElementById('tR').textContent=fmt(rem);
}

function recalcTotalsOnly(){
	const m=v('fMonthly'),d=v('fDiscount');
	const exTotal=getAllExtras().reduce((s,e)=>s+e.amount,0);
	const net=Math.max(0,m+exTotal-d);
	const paid=v('fPaid');
	document.getElementById('tP').textContent=fmt(paid);
	document.getElementById('tR').textContent=fmt(Math.max(0,net-paid));
}
function v(id){return parseFloat(document.getElementById(id).value)||0;}

function updatePrevDueDisplay(amt){
	const box=document.getElementById('fPrevBox');
	const disp=document.getElementById('fPrevDisplay');
	const hint=document.getElementById('fPrevHint');
	const hidden=document.getElementById('fPrev');
	const n=parseFloat(amt)||0;
	hidden.value=n;
	disp.textContent='Rs '+fmt(n);
	if(n>0){
		box.classList.add('has-due');
		hint.textContent='Click for details · Collect in Records';
	}else{
		box.classList.remove('has-due');
		hint.textContent='No previous dues';
	}
}

function openPrevDuesModal(forStudentId){
	const sid=forStudentId||student?.id;
	if(!sid){toast('Select a student first');return;}
	const dueAmt=forStudentId
		? (familyMembers.find(m=>m.id===forStudentId)?.due_amount||0)
		: (student?.due_amount||0);
	if(!forStudentId && !(parseFloat(dueAmt)>0)){toast('No previous dues');return;}
	document.getElementById('prevDuesModal').classList.add('open');
	document.getElementById('prevDuesBody').innerHTML='<p class="occ-hint">Loading...</p>';
	fetch(`fee.php?previous_dues=${sid}`).then(r=>r.json()).then(d=>{
		if(!d.ok){document.getElementById('prevDuesBody').innerHTML='<p class="occ-hint">Could not load dues.</p>';return;}
		document.getElementById('prevDuesTitle').textContent=`Previous Dues — ${d.student||''}`;
		document.getElementById('prevDuesTotal').textContent='Rs '+fmt(d.total||0);
		if(!d.items||!d.items.length){
			document.getElementById('prevDuesBody').innerHTML='<p class="occ-hint">No outstanding dues on record.</p>';
			return;
		}
		document.getElementById('prevDuesBody').innerHTML=d.items.map(it=>`
			<div class="dues-item">
				<div>
					<div style="font-weight:700;">${esc(it.label)}</div>
					<div style="font-size:10px;color:var(--text-3);margin-top:2px;">
						${it.receipt_no?'Receipt #'+esc(it.receipt_no)+' · ':''}${it.payment_date?'Date: '+esc(it.payment_date):''}${it.paid>0?' · Paid: Rs '+fmt(it.paid):''}
					</div>
				</div>
				<div style="font-weight:800;color:var(--red);font-family:var(--font-mono);">Rs ${fmt(it.remaining)}</div>
			</div>
		`).join('');
	}).catch(()=>{document.getElementById('prevDuesBody').innerHTML='<p class="occ-hint">Load failed.</p>';});
}

function closePrevDuesModal(){
	document.getElementById('prevDuesModal').classList.remove('open');
}

/* ═══ DUPLICATE CHECK + SUBMIT ═══════════════════════════════════════ */
function submitFee(){
	if(!student){toast('Please select a student first');document.getElementById('sQ').focus();return;}

	// Check for duplicate first
	const month=document.getElementById('fMonth').value;
	const year=document.getElementById('fYear').value;
	fetch(`fee.php?check_dup=1&sid=${student.id}&month=${month}&year=${year}`)
		.then(r=>r.json())
		.then(d=>{
			if(d.duplicate){
				showDupWarning(d);
			} else {
				doActualSubmit();
			}
		})
		.catch(()=>toast('Check failed — please try again'));
}

function showDupWarning(d){
	const MNS=['January','February','March','April','May','June','July','August','September','October','November','December'];
	const mName=MNS[document.getElementById('fMonth').value-1]||'';
	const yr=document.getElementById('fYear').value;
	document.getElementById('dupInfoText').textContent=
		`Receipt #${d.receipt_no} · Amount: Rs ${fmt(d.amount_paid)} · Date: ${d.payment_date}`;
	document.getElementById('dupModal').classList.add('open');
}

function cancelDup(){
	document.getElementById('dupModal').classList.remove('open');
	_dupConfirmed=false;
}


function doActualSubmit(){
	const btn=document.getElementById('btnCfm');
	btn.disabled=true;btn.textContent='Processing...';
	const fd=new FormData();
	fd.append('action','submit_fee');
	fd.append('student_id',student.id);
	fd.append('fee_month',document.getElementById('fMonth').value);
	fd.append('fee_year',document.getElementById('fYear').value);
	fd.append('monthly_fee',v('fMonthly'));
	fd.append('previous_due','0');
	fd.append('extras',JSON.stringify(extras));
	fd.append('preset_extras',JSON.stringify(presetExtras));
	fd.append('discount_amount',v('fDiscount'));
	fd.append('amount_paid',v('fPaid'));
	fd.append('payment_method',document.getElementById('fMethod').value);
	fd.append('notes',document.getElementById('fNotes').value);
	fd.append('payment_date',document.getElementById('fDate').value);
	if(document.getElementById('exApplyClass').checked){
		fd.append('apply_class_extras','1');
		fd.append('exclude_student_ids',JSON.stringify(getExcludedIds('ex')));
	}
	fetch('fee.php',{method:'POST',body:fd})
		.then(r=>r.json()).then(d=>{
			btn.disabled=false;
			btn.innerHTML='<svg viewBox="0 0 24 24" style="width:16px;height:16px;fill:#fff"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg> Confirm Payment — Enter';
			if(!d.ok){toast('Error: '+(d.error||'Unknown'));return;}
			lastRes=d;
			fillReceipt(d);
			let msg=`Receipt #${d.receipt_no} — ${d.student.name}`;
			if(d.class_extras_applied) msg+=` (+${d.class_extras_applied} class extras)`;
			document.getElementById('moS').textContent=msg;
			document.getElementById('btnWA').style.display=buildPhone(d.contact)?'flex':'none';
			document.getElementById('modal').classList.add('open');
		}).catch(()=>{btn.disabled=false;toast('Server error');});
}

function submitFamilyFee(){
	if(!student){toast('Select a student first');return;}
	const rows=[];
	document.querySelectorAll('.fam-inc').forEach(cb=>{
		if(!cb.checked) return;
		const id=parseInt(cb.dataset.id,10);
		const member = familyMembers.find(m=>m.id===id);
		if(member?.already_paid){
			toast(`${member.name} has already been paid for this month and cannot be collected again.`);
			return;
		}
		const row=getFamilyRowData(id);
		rows.push({
			student_id:id,
			skip:false,
			monthly_fee:row.monthly,
			previous_due:0,
			discount_amount:row.disc,
			extras:row.manual,
			preset_extras:row.presets,
			notes:document.getElementById('famNotes').value||'Family batch collection'
		});
	});
	if(!rows.length){toast('Select at least one sibling');return;}
	const btn=document.getElementById('btnFamCfm');
	btn.disabled=true;
	const fd=new FormData();
	fd.append('action','submit_family_fee');
	fd.append('payload',JSON.stringify({
		fee_month:parseInt(document.getElementById('famMonth').value,10),
		fee_year:parseInt(document.getElementById('famYear').value,10),
		payment_method:document.getElementById('famMethod').value,
		payment_date:document.getElementById('famDate').value,
		family_amount_paid:parseFloat(document.getElementById('famPaid').value)||0,
		focus_student_id:student.id,
		students:rows
	}));
	fetch('fee.php',{method:'POST',body:fd}).then(r=>r.json()).then(d=>{
		btn.disabled=false;
		if(!d.ok){toast('Error: '+(d.error||'?'));return;}
		lastRes=d.receipts[d.receipts.length-1];
		lastFamilyBatch=d.batch_summary;
		fillFamilyReceipt(d.batch_summary||null,lastRes);
		document.getElementById('moS').textContent=`Family receipt #${d.shared_receipt||lastRes.receipt_no} — ${d.receipts.length} student(s)`;
		document.getElementById('btnWA').style.display=buildPhone(d.batch_summary?.contact||lastRes.contact)?'flex':'none';
		document.getElementById('modal').classList.add('open');
		_famPaidManual=false;
		loadFamilyPanel();
	}).catch(()=>{btn.disabled=false;toast('Server error');});
}

function submitOccasional(){
	if(!student){toast('Select a student first');return;}
	const title=document.getElementById('occTitle').value.trim();
	const amount=parseFloat(document.getElementById('occAmount').value)||0;
	if(!title||amount<=0){toast('Enter charge title and amount');return;}
	const btn=document.getElementById('btnOccCfm');
	btn.disabled=true;
	const fd=new FormData();
	fd.append('action','submit_occasional');
	fd.append('student_id',student.id);
	fd.append('charge_title',title);
	fd.append('charge_amount',amount);
	fd.append('discount_amount',parseFloat(document.getElementById('occDiscount').value)||0);
	fd.append('amount_paid',parseFloat(document.getElementById('occPaid').value)||0);
	fd.append('payment_method',document.getElementById('occMethod').value);
	fd.append('payment_date',document.getElementById('fDate').value);
	fd.append('notes',document.getElementById('occNotes').value);
	fd.append('linked_month',document.getElementById('occLinkMonth').value);
	fd.append('linked_year',document.getElementById('occLinkYear').value);
	if(document.getElementById('occApplyClass').checked){
		fd.append('apply_class','1');
		fd.append('exclude_student_ids',JSON.stringify(getExcludedIds('occ')));
	}
	fetch('fee.php',{method:'POST',body:fd}).then(r=>r.json()).then(d=>{
		btn.disabled=false;
		if(!d.ok){toast('Error: '+(d.error||'?'));return;}
		lastRes=d.receipts[0];
		fillReceipt(lastRes);
		document.getElementById('moS').textContent=`Occasional charge — ${d.receipts.length} record(s)`;
		document.getElementById('btnWA').style.display=buildPhone(lastRes.contact)?'flex':'none';
		document.getElementById('modal').classList.add('open');
	}).catch(()=>{btn.disabled=false;toast('Server error');});
}

/* Receipt */
const MN=['January','February','March','April','May','June','July','August','September','October','November','December'];
const FAMILY_PAGE_SIZE=4;

function buildStudentCardHtml(m, compact){
	const extraLines=(m.extras||[]).filter(ex=>ex.amount>0).map(ex=>`<div class="fam-line"><span class="lbl">${esc(ex.title)}</span><span class="val">Rs ${fmt(ex.amount)}</span></div>`).join('');
	const cls=compact?'a4-student-card':'fam-card';
	const focusCls=m.is_focus?' focus':'';
	return `<div class="${cls}${focusCls}">
		<div class="fam-head">
			<div class="fam-name">${esc(m.student_name)}</div>
			<div class="fam-meta">Class ${esc(m.class_name)}${m.section_name?' / '+esc(m.section_name):''} · Roll ${m.roll_no||'—'}</div>
		</div>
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

function fillReceipt(d){
	lastFamilyBatch=null;
	const s=d.student;
	const rcp=document.getElementById('rcp');
	rcp.className='rcp-thermal';
	let exRows='';
	if(d.ex_titles && d.ex_titles.length){
		d.ex_titles.forEach((t,i)=>{
			const a=d.ex_amounts[i]||0;
			if(a>0) exRows+=`<div class="rcp-row"><span class="lbl">${esc(t)}</span><span class="val">Rs ${fmt(a)}</span></div>`;
		});
	}
	const notesVal=(document.getElementById('fNotes')?.value||document.getElementById('occNotes')?.value||'').trim();
	const notesHtml=notesVal?`<div style="margin-top:3mm;font-size:7.5pt;color:#555;"><strong>Note:</strong> ${esc(notesVal)}</div>`:'';
	const rem=d.remaining||0;
	const clearHtml=rem<=0?`<div class="rcp-clear-box">Fully Cleared — No Balance Due</div>`:`<div class="rcp-due-box"><span class="lbl">Remaining Due</span><span class="val">Rs ${fmt(rem)}</span></div>`;
	const pdRow=d.prev>0?`<div class="rcp-row"><span class="lbl">Previous Due</span><span class="val">Rs ${fmt(d.prev)}</span></div>`:'';
	const diRow=d.discount>0?`<div class="rcp-row"><span class="lbl">Discount</span><span class="val">Rs ${fmt(d.discount)}</span></div>`:'';
	rcp.innerHTML=`
		<div class="rcp-head">
			<div class="rcp-school">Your School Name</div>
			<div class="rcp-tagline">(Your School Name) — Official Fee Receipt</div>
			<div class="rcp-rcpt">Receipt # <strong>${esc(d.receipt_no)}</strong></div>
		</div>
		<div class="rcp-stu">
			<div class="rcp-stu-name">${esc(s.name||'—')}</div>
			<div class="rcp-stu-meta">Class ${esc(s.class_name||'—')} / ${esc(s.section_name||'—')} · Roll # ${esc(String(s.roll_no||'—'))} · Father: ${esc(s.father_name||'—')}</div>
		</div>
		<div class="rcp-sec">Fee Details</div>
		<div class="rcp-row"><span class="lbl">Fee Month</span><span class="val">${MN[d.fee_month-1]} ${d.fee_year}</span></div>
		<div class="rcp-row"><span class="lbl">Payment Date</span><span class="val">${esc(d.pay_date||'—')}</span></div>
		<div class="rcp-row"><span class="lbl">Payment Method</span><span class="val">${esc(d.method||'Cash')}</span></div>
		<div class="rcp-row"><span class="lbl">Monthly Fee</span><span class="val">Rs ${fmt(d.monthly)}</span></div>
		${pdRow}
		${exRows}
		${diRow}
		<div class="rcp-net"><span class="lbl">Net Payable</span><span class="val">Rs ${fmt(d.net)}</span></div>
		<div class="rcp-sec">Payment Summary</div>
		<div class="rcp-paid-row paid"><span class="lbl">Amount Paid</span><span class="val">Rs ${fmt(d.paid)}</span></div>
		${clearHtml}
		${notesHtml}
		<div class="rcp-sig"><div>Authorized Signature</div><div>Cashier / Date</div></div>
		<div class="rcp-footer">Software by SOFTWITT · 0306-9521497</div>`;
}

function fillFamilyReceipt(batch,fallback){
	const rcp=document.getElementById('rcp');
	if(!batch||!batch.members||!batch.members.length){ fillReceipt(fallback); return; }
	const s=fallback?.student||{};
	const father=esc(batch.father_name||s.father_name||'—');
	const monthLabel=`${MN[(batch.fee_month||1)-1]} ${batch.fee_year}`;
	const payDate=esc(batch.payment_date||fallback?.pay_date||'—');
	const method=esc(batch.payment_method||fallback?.method||'Cash');
	const receiptNo=esc(batch.receipt_no||fallback?.receipt_no||'—');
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
				<div class="rcp-tagline">(Your School Name) — Family Fee Receipt (A4)</div>
				<div class="rcp-rcpt">Receipt # <strong>${receiptNo}</strong></div>
			</div>
			<div class="a4-meta">
				<div><strong>Father:</strong> ${father}<br><strong>Students on page:</strong> ${members.length} · <strong>Total family:</strong> ${batch.member_count}</div>
				<div style="text-align:right"><strong>Period:</strong> ${monthLabel}<br><strong>Date:</strong> ${payDate}<br><strong>Method:</strong> ${method}</div>
			</div>
			<div class="rcp-sec">Family Members</div>
			<div class="a4-students-grid">${members.map(m=>buildStudentCardHtml(m,true)).join('')}</div>
			${isLast?buildFamilyTotalsHtml(batch):''}
			${isLast?`<div class="rcp-sig"><div>Authorized Signature</div><div>Cashier / Date</div></div><div class="rcp-footer">Software by SOFTWITT · 0306-9521497</div>`:''}
		</div>`;
	});
	rcp.className='rcp-a4';
	rcp.innerHTML=html;
}

/* Set Extra Dues panel */
function openDuesChargeModal(){
	if(!duesCharges.length) duesCharges=[{title:'',amount:''}];
	renderDuesRows();
}
function renderDuesRows(){
	const c=document.getElementById('duesChargeRows');
	if(!c) return;
	c.innerHTML=duesCharges.map((ch,i)=>`<div class="ex-row" style="display:grid;grid-template-columns:1fr 100px 30px;gap:8px;margin-bottom:6px;">
		<input class="ii dues-title" data-i="${i}" type="text" placeholder="Charge name" value="${esc(ch.title||'')}" oninput="duesCharges[${i}].title=this.value">
		<input class="ia dues-amt" data-i="${i}" type="number" min="0" step="50" placeholder="0" value="${ch.amount||''}" oninput="duesCharges[${i}].amount=this.value">
		<button type="button" class="ex-del" onclick="removeDuesRow(${i})" title="Remove">✕</button>
	</div>`).join('')+`<button type="button" class="ex-add-btn" onclick="addDuesRow()" style="margin-top:4px;"><svg viewBox="0 0 24 24"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg> Add row</button>`;
}
function addDuesRow(){ duesCharges.push({title:'',amount:''}); renderDuesRows(); }
function removeDuesRow(i){ duesCharges.splice(i,1); if(!duesCharges.length) duesCharges=[{title:'',amount:''}]; renderDuesRows(); }

function saveClassDues(){
	const cls=document.getElementById('duesClass').value;
	const month=document.getElementById('duesMonth').value;
	const year=document.getElementById('duesYear').value;
	if(!cls){ toast('Select a class'); return; }
	const charges=duesCharges.map(c=>({title:(c.title||'').trim(),amount:parseFloat(c.amount)||0})).filter(c=>c.title&&c.amount>0);
	if(!charges.length){ toast('Add at least one charge with title and amount'); return; }
	const fd=new FormData();
	fd.append('action','save_class_dues');
	fd.append('append','1');
	fd.append('class_name',cls);
	fd.append('fee_month',month);
	fd.append('fee_year',year);
	fd.append('charges',JSON.stringify(charges));
	fetch('fee.php',{method:'POST',body:fd}).then(r=>r.json()).then(d=>{
		if(!d.ok){ toast('Error: '+(d.error||'?')); return; }
		toast(`Added ${d.saved} charge(s) for ${cls}`);
		duesCharges=[{title:'',amount:''}];
		renderDuesRows();
		loadSavedClassDues();
	}).catch(()=>toast('Server error'));
}

function renderSavedDuesList(rows){
	const el=document.getElementById('duesSavedList');
	if(!el) return;
	if(!rows.length){
		el.innerHTML='<p class="occ-hint">No preset dues for this class and period.</p>';
		return;
	}
	el.innerHTML=rows.map(r=>{
		if(+r._editing===1){
			return `<div class="dues-item" data-id="${r.id}">
				<div class="dues-edit-inline">
					<input type="text" id="dueEditTitle${r.id}" value="${esc(r.title)}" placeholder="Charge name">
					<input type="number" id="dueEditAmt${r.id}" min="0" step="50" value="${r.amount}">
					<button type="button" class="dues-act-btn" onclick="saveDueEdit(${r.id})">Save</button>
					<button type="button" class="dues-act-btn" onclick="loadSavedClassDues()">Cancel</button>
				</div>
			</div>`;
		}
		return `<div class="dues-item" data-id="${r.id}">
			<span><strong>${esc(r.title)}</strong> — Rs ${fmt(r.amount)}</span>
			<span class="dues-actions">
				<button type="button" class="dues-act-btn" onclick="startDueEdit(${r.id})">Edit</button>
				<button type="button" class="dues-act-btn del" onclick="deleteSavedDue(${r.id})">Delete</button>
			</span>
		</div>`;
	}).join('');
}

let _savedDuesRows=[];
function loadSavedClassDues(){
	const cls=document.getElementById('duesClass')?.value;
	const month=document.getElementById('duesMonth')?.value;
	const year=document.getElementById('duesYear')?.value;
	const el=document.getElementById('duesSavedList');
	if(!el) return;
	if(!cls){ el.innerHTML='<p class="occ-hint">Select class to view saved dues.</p>'; return; }
	fetch(`fee.php?list_class_dues=1&class=${encodeURIComponent(cls)}&month=${month}&year=${year}`)
		.then(r=>r.json()).then(rows=>{
			_savedDuesRows=(rows||[]).map(r=>({...r,_editing:0}));
			renderSavedDuesList(_savedDuesRows);
		}).catch(()=>{ el.innerHTML='<p class="occ-hint">Failed to load.</p>'; });
}

function startDueEdit(id){
	_savedDuesRows=_savedDuesRows.map(r=>({...r,_editing:+r.id===+id?1:0}));
	renderSavedDuesList(_savedDuesRows);
}

function saveDueEdit(id){
	const title=(document.getElementById('dueEditTitle'+id)?.value||'').trim();
	const amount=parseFloat(document.getElementById('dueEditAmt'+id)?.value)||0;
	if(!title||amount<=0){ toast('Enter valid title and amount'); return; }
	const fd=new FormData();
	fd.append('action','update_class_due');
	fd.append('extra_due_id',id);
	fd.append('title',title);
	fd.append('amount',amount);
	fetch('fee.php',{method:'POST',body:fd}).then(r=>r.json()).then(d=>{
		if(!d.ok){ toast('Error: '+(d.error||'?')); return; }
		toast('Charge updated');
		loadSavedClassDues();
	}).catch(()=>toast('Server error'));
}

function deleteSavedDue(id){
	if(!confirm('Delete this extra due charge?')) return;
	const fd=new FormData();
	fd.append('action','delete_class_due');
	fd.append('extra_due_id',id);
	fetch('fee.php',{method:'POST',body:fd}).then(r=>r.json()).then(d=>{
		if(!d.ok){ toast('Error: '+(d.error||'?')); return; }
		toast('Charge deleted');
		loadSavedClassDues();
	}).catch(()=>toast('Server error'));
}

function doPrint(){
	if(lastFamilyBatch) fillFamilyReceipt(lastFamilyBatch,lastRes);
	else if(lastRes) fillReceipt(lastRes);
	window.print();
}
function buildPhone(c){if(!c)return'';let p=c.replace(/\D/g,'');if(p.length===11&&p[0]==='0')p='92'+p.slice(1);return p.length>=10?p:'';}

function doWA(){
	let ph='';
	let msg='';
	if(lastFamilyBatch && lastFamilyBatch.members && lastFamilyBatch.members.length){
		ph=buildPhone(lastFamilyBatch.contact||lastRes?.contact);
		if(!ph){ toast('No phone number on file'); return; }
		const batch=lastFamilyBatch;
		const memberBlocks=batch.members.map((m,i)=>{
			let extraLines='';
			(m.extras||[]).forEach(ex=>{ if(ex.amount>0) extraLines+=`\n  ${ex.title}: Rs ${fmt(ex.amount)}`; });
			return `${i+1}. *${m.student_name}*\n   Class ${m.class_name}${m.section_name?' / '+m.section_name:''} · Roll # ${m.roll_no}\n   Monthly: Rs ${fmt(m.monthly)} · Prev Due: Rs ${fmt(m.prev)}${extraLines}\n   Discount: Rs ${fmt(m.discount)} · Net: Rs ${fmt(m.net)}\n   Paid: Rs ${fmt(m.paid)}${m.remaining>0?' · Remaining: Rs '+fmt(m.remaining):' · Cleared'}`;
		}).join('\n\n');
		const rem=Math.max(0,(batch.total_net||0)-(batch.total_paid||0));
		msg=`Assalam o Alaikum,\n\n*Family Fee Receipt — Your School Name*\n${'═'.repeat(38)}\n\nReceipt #: *${batch.receipt_no}*\nFather: *${batch.father_name||'—'}*\nStudents: ${batch.member_count}\nPeriod: ${MN[(batch.fee_month||1)-1]} ${batch.fee_year} | Date: ${batch.payment_date||'—'}\nMethod: ${batch.payment_method||'Cash'}\n\n*Student Details*\n${memberBlocks}\n\n*Family Summary*\nMonthly Total: Rs ${fmt(batch.total_monthly||0)}\nPrevious Due Total: Rs ${fmt(batch.total_previous||0)}\nExtra Charges: Rs ${fmt(batch.total_extras||0)}\nDiscount: Rs ${fmt(batch.total_discount||0)}\n────────────────────────\n*Net Payable: Rs ${fmt(batch.total_net||0)}*\n*Amount Paid: Rs ${fmt(batch.total_paid||0)}*\n*${rem>0?'Remaining: Rs '+fmt(rem):'Fully Cleared'}*\n\n${'═'.repeat(38)}\nThank You — Your School Name\nSoftware by SOFTWITT (0306-9521497)`;
	}else{
		if(!lastRes) return;
		const d=lastRes,s=d.student;
		ph=buildPhone(d.contact);
		if(!ph){ toast('No phone number on file'); return; }
		let extraLines='';
		if(d.ex_titles && d.ex_titles.length){
			d.ex_titles.forEach((t,i)=>{const a=d.ex_amounts[i]||0;if(a>0)extraLines+=`\n${t}: Rs ${fmt(a)}`;});
		}
		msg=`Assalam o Alaikum,\n\n*Fee Receipt — Your School Name*\n${'═'.repeat(38)}\n\nReceipt #: *${d.receipt_no}*\n\n*${s.name}*\nClass ${s.class_name} / ${s.section_name} · Roll # ${s.roll_no}\n\n*Fee Breakdown*\nMonth: ${MN[d.fee_month-1]} ${d.fee_year} | Date: ${d.pay_date}\n\nMonthly Fee: Rs ${fmt(d.monthly)}\nPrevious Due: Rs ${fmt(d.prev)}${extraLines}\nDiscount: Rs ${fmt(d.discount)}\n────────────────────────\nGross Total: Rs ${fmt(d.gross)}\n\n*Net Payable: Rs ${fmt(d.net)}*\n*Amount Paid: Rs ${fmt(d.paid)}*\n*${d.remaining>0?'Remaining: Rs '+fmt(d.remaining):'Fully Cleared'}*\n\n${'═'.repeat(38)}\nThank You — Your School Name\nSoftware by SOFTWITT (0306-9521497)`;
	}
	window.open(`https://wa.me/${ph}?text=${encodeURIComponent(msg)}`,'_blank');
}

function goBack(){
	document.getElementById('modal').classList.remove('open');
	student=null;lastRes=null;lastFamilyBatch=null;results=[];hiIdx=-1;extras=[];_dupConfirmed=false;
	document.getElementById('rl').innerHTML=`<div class="r-empty"><svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg><p>Enter roll # or name<br>then press Enter</p></div>`;
	document.getElementById('stuBar').className='stu-bar';
	document.getElementById('stuBar').innerHTML=`<svg viewBox="0 0 24 24" style="width:22px;height:22px;fill:var(--border);flex-shrink:0"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg><span class="sb2-ph">Select a student from the left</span>`;
	document.getElementById('sQ').value='';
	updateExSummary();
	document.getElementById('sQ').focus();
}

/* Keyboard shortcuts */
document.addEventListener('keydown',e=>{
	const tag=document.activeElement.tagName;
	const inInp=['INPUT','SELECT','TEXTAREA'].includes(tag);
	const exOpen=document.getElementById('exModal').classList.contains('open');
	const dupOpen=document.getElementById('dupModal').classList.contains('open');
	const prevDuesOpen=document.getElementById('prevDuesModal').classList.contains('open');
	const successOpen=document.getElementById('modal').classList.contains('open');
	if(e.key==='Escape'){
		if(exOpen){closeExModal();return;}
		if(prevDuesOpen){closePrevDuesModal();return;}
		if(dupOpen){cancelDup();return;}
		if(successOpen){goBack();return;}
		document.getElementById('sQ').focus();return;
	}
	if(exOpen||dupOpen||prevDuesOpen)return;
	if(successOpen){
		if(e.key==='p'||e.key==='P'){doPrint();}
		if(e.key==='Enter'||e.key==='n'||e.key==='N'){goBack();}
		return;
	}
	if((e.key==='ArrowDown'||e.key==='ArrowUp')&&results.length){
		e.preventDefault();
		hilite(e.key==='ArrowDown'?Math.min(hiIdx+1,results.length-1):Math.max(hiIdx-1,0));return;
	}
	if(e.key==='Enter'){
		if(document.activeElement===document.getElementById('sQ')||document.activeElement===document.getElementById('sCls')){
			e.preventDefault();
			if(hiIdx>=0&&results[hiIdx])selectStudent(hiIdx);else doSearch();return;
		}
		if(!inInp&&student&&currentMode==='individual'){e.preventDefault();submitFee();return;}
		if(!inInp&&student&&currentMode==='family'){e.preventDefault();submitFamilyFee();return;}
		if(!inInp&&currentMode==='setdues'){e.preventDefault();saveClassDues();return;}
		if(!inInp&&student&&currentMode==='occasional'){e.preventDefault();submitOccasional();return;}
		if(document.activeElement===document.getElementById('btnCfm')){e.preventDefault();submitFee();return;}
	}
	const shortcuts={F1:'dashboard.php',F2:'student.php',F3:'employee.php',F4:'fee.php',F5:'polio.php',F6:'record.php',F7:'attendance.php',F8:'results.php',F9:'expenses.php',F10:'change.php',F11:'logout.php'};
	if(shortcuts[e.key]){e.preventDefault();window.location.href=shortcuts[e.key];}
});
document.getElementById('exModal').addEventListener('click',e=>{if(e.target===document.getElementById('exModal'))closeExModal();});
document.getElementById('dupModal').addEventListener('click',e=>{if(e.target===document.getElementById('dupModal'))cancelDup();});
document.getElementById('prevDuesModal').addEventListener('click',e=>{if(e.target===document.getElementById('prevDuesModal'))closePrevDuesModal();});
document.getElementById('modal').addEventListener('click',e=>{if(e.target===document.getElementById('modal'))goBack();});
function fmt(n){return Number(n||0).toLocaleString('en-PK');}
function esc(s){const d=document.createElement('div');d.textContent=s??'';return d.innerHTML;}
</script>
</body>
</html>