<?php
// attendance.php — Attendance System with Holiday/Off Day Support + Class/EmpType Exclusions
require_once __DIR__ . '/logic/license.php';
lic_gate();
require_once(__DIR__ . '/logic/connection.php');
session_start();
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$user     = $_SESSION['fullname'] ?? 'Admin';
$initials = strtoupper(mb_substr(trim($user), 0, 2));

// ── Ensure columns & tables exist ─────────────────────────────────────────
try {
    $aCols = [];
    foreach ($conn->query("PRAGMA table_info(attendance)") as $c) $aCols[] = $c['name'];
    if (!in_array('employee_id',  $aCols)) $conn->exec("ALTER TABLE attendance ADD COLUMN employee_id INTEGER DEFAULT NULL");
    if (!in_array('leave_type',   $aCols)) $conn->exec("ALTER TABLE attendance ADD COLUMN leave_type TEXT DEFAULT 'full'");
    if (!in_array('entity_type',  $aCols)) $conn->exec("ALTER TABLE attendance ADD COLUMN entity_type TEXT DEFAULT 'student'");
    if (!in_array('class_name',   $aCols)) $conn->exec("ALTER TABLE attendance ADD COLUMN class_name TEXT DEFAULT NULL");

    // Holidays table with exclusion columns
    $conn->exec("CREATE TABLE IF NOT EXISTS holidays (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        date TEXT NOT NULL UNIQUE,
        label TEXT NOT NULL DEFAULT 'Holiday',
        applies_to TEXT NOT NULL DEFAULT 'both',
        exclude_classes TEXT DEFAULT NULL,
        exclude_emp_types TEXT DEFAULT NULL,
        created_at TEXT DEFAULT (date('now'))
    )");

    // Add exclusion columns if table already existed without them
    $hCols = [];
    foreach ($conn->query("PRAGMA table_info(holidays)") as $c) $hCols[] = $c['name'];
    if (!in_array('exclude_classes',   $hCols)) $conn->exec("ALTER TABLE holidays ADD COLUMN exclude_classes TEXT DEFAULT NULL");
    if (!in_array('exclude_emp_types', $hCols)) $conn->exec("ALTER TABLE holidays ADD COLUMN exclude_emp_types TEXT DEFAULT NULL");

} catch (Exception $e) {}

// ── Helpers ────────────────────────────────────────────────────────────────
function fmt_pct(float $v): string { return number_format($v, 1) . '%'; }

/**
 * Returns holiday dates that apply to a given entity.
 * For students: pass applies='student', entityContext = class_name
 * For employees: pass applies='employee', entityContext = emp_type
 */
function get_holiday_dates_for(PDO $conn, string $applies, string $entityContext = ''): array {
    $st = $conn->prepare("SELECT date, exclude_classes, exclude_emp_types FROM holidays WHERE applies_to=? OR applies_to='both' ORDER BY date");
    $st->execute([$applies]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $result = [];
    foreach ($rows as $h) {
        if ($applies === 'student' && $entityContext !== '') {
            $excludeClasses = array_filter(array_map('trim', explode(',', $h['exclude_classes'] ?? '')));
            if (in_array($entityContext, $excludeClasses)) continue; // skip — this class is excluded
        }
        if ($applies === 'employee' && $entityContext !== '') {
            $excludeEmpTypes = array_filter(array_map('trim', explode(',', $h['exclude_emp_types'] ?? '')));
            if (in_array($entityContext, $excludeEmpTypes)) continue; // skip — this emp type is excluded
        }
        $result[] = $h['date'];
    }
    return $result;
}

// Keep old function for backward compat (used in detail views where we show all holidays)
function get_holiday_dates(PDO $conn, string $applies = 'both'): array {
    $st = $conn->prepare("SELECT date FROM holidays WHERE applies_to=? OR applies_to='both' ORDER BY date");
    $st->execute([$applies]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

function att_pct_student(PDO $conn, int $id, string $currentClass, ?string $since = null): array {
    $since = $since ?? '2020-01-01';
    $holidays = get_holiday_dates_for($conn, 'student', $currentClass);

    // Student's own attendance dates (includes any prior class history)
    $st = $conn->prepare("SELECT DISTINCT date FROM attendance WHERE student_id=? AND entity_type='student' AND date >= ? ORDER BY date");
    $st->execute([$id, $since]);
    $allDates = $st->fetchAll(PDO::FETCH_COLUMN);
    $holidayHit = count(array_intersect($allDates, $holidays));
    $schoolDays = array_values(array_diff($allDates, $holidays));
    $total = count($schoolDays);

    if ($total === 0) {
        return ['total'=>0,'present'=>0,'absent'=>0,'half'=>0,'pct'=>0,'holidays'=>$holidayHit,'school_days'=>0];
    }

    $placeholders = implode(',', array_fill(0, count($schoolDays), '?'));
    $params = array_merge([$id], $schoolDays);

    $st = $conn->prepare("SELECT COUNT(*) FROM attendance WHERE student_id=? AND entity_type='student' AND status='present' AND date IN ($placeholders)");
    $st->execute($params); $present = (int)$st->fetchColumn();

    $st = $conn->prepare("SELECT COUNT(*) FROM attendance WHERE student_id=? AND entity_type='student' AND leave_type='half' AND date IN ($placeholders)");
    $st->execute($params); $half = (int)$st->fetchColumn();

    $st = $conn->prepare("SELECT COUNT(*) FROM attendance WHERE student_id=? AND entity_type='student' AND status='absent' AND date IN ($placeholders)");
    $st->execute($params); $absent = (int)$st->fetchColumn();

    $effective = ($present - $half) + ($half * 0.5);
    $pct = $total > 0 ? min(100, ($effective / $total) * 100) : 0;

    return ['total'=>$total,'present'=>$present,'absent'=>$absent,'half'=>$half,'pct'=>$pct,'holidays'=>$holidayHit,'school_days'=>$total];
}

function att_pct_employee(PDO $conn, int $id, string $month, string $empType = ''): array {
    $holidays = get_holiday_dates_for($conn, 'employee', $empType);

    // This employee's own attendance dates in the month
    $st = $conn->prepare("SELECT DISTINCT date FROM attendance WHERE employee_id=? AND entity_type='employee' AND strftime('%Y-%m', date)=? ORDER BY date");
    $st->execute([$id, $month]);
    $allDates = $st->fetchAll(PDO::FETCH_COLUMN);
    $holidayHit = count(array_intersect($allDates, $holidays));
    $schoolDays = array_values(array_diff($allDates, $holidays));
    $total = count($schoolDays);

    if ($total === 0) {
        return ['total'=>0,'present'=>0,'absent'=>0,'half'=>0,'pct'=>0,'holidays'=>$holidayHit,'school_days'=>0];
    }

    $placeholders = implode(',', array_fill(0, count($schoolDays), '?'));
    $params = array_merge([$id], $schoolDays);

    $st = $conn->prepare("SELECT COUNT(*) FROM attendance WHERE employee_id=? AND entity_type='employee' AND status='present' AND date IN ($placeholders)");
    $st->execute($params); $present = (int)$st->fetchColumn();

    $st = $conn->prepare("SELECT COUNT(*) FROM attendance WHERE employee_id=? AND entity_type='employee' AND leave_type='half' AND date IN ($placeholders)");
    $st->execute($params); $half = (int)$st->fetchColumn();

    $st = $conn->prepare("SELECT COUNT(*) FROM attendance WHERE employee_id=? AND entity_type='employee' AND status='absent' AND date IN ($placeholders)");
    $st->execute($params); $absent = (int)$st->fetchColumn();

    $effective = ($present - $half) + ($half * 0.5);
    $pct = $total > 0 ? min(100, ($effective / $total) * 100) : 0;

    return ['total'=>$total,'present'=>$present,'absent'=>$absent,'half'=>$half,'pct'=>$pct,'holidays'=>$holidayHit,'school_days'=>$total];
}

// ── POST Handler ───────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action  = $_POST['action'] ?? '';
    $backUrl = $_POST['back_url'] ?? 'attendance.php';

    // ── Add Holiday ──────────────────────────────────────────────────────
    if ($action === 'add_holiday') {
      $hFrom          = trim($_POST['holiday_from']    ?? '');
      $hTo            = trim($_POST['holiday_to']      ?? '');
      $hLabel         = trim($_POST['holiday_label']   ?? 'Holiday');
      $hApplies       = trim($_POST['holiday_applies'] ?? 'both');
        $excludeClasses  = isset($_POST['exclude_classes'])   ? implode(',', array_map('trim', (array)$_POST['exclude_classes']))   : '';
        $excludeEmpTypes = isset($_POST['exclude_emp_types']) ? implode(',', array_map('trim', (array)$_POST['exclude_emp_types'])) : '';

      if (!$hFrom) {
            $_SESSION['flash'] = ['msg'=>'Date zaruri hai.', 'err'=>true];
        } else {
            try {
          $start = strtotime($hFrom);
          $end   = $hTo ? strtotime($hTo) : $start;
          if (!$start || !$end) {
            throw new Exception('Holiday date range galat hai.');
          }
          if ($end < $start) {
            throw new Exception('To date, from date se chhota nahi ho sakta.');
          }

          $savedDates = [];
          for ($ts = $start; $ts <= $end; $ts = strtotime('+1 day', $ts)) {
            $dateVal = date('Y-m-d', $ts);
            $conn->prepare("INSERT OR REPLACE INTO holidays (date, label, applies_to, exclude_classes, exclude_emp_types) VALUES (?,?,?,?,?)")
               ->execute([$dateVal, $hLabel ?: 'Holiday', $hApplies,
                    $excludeClasses ?: null, $excludeEmpTypes ?: null]);
            $savedDates[] = $dateVal;
          }

          $rangeLabel = count($savedDates) > 1 ? ($savedDates[0] . ' to ' . end($savedDates)) : $savedDates[0];
          $exNote = '';
                if ($excludeClasses)  $exNote .= " (Classes excluded: $excludeClasses)";
                if ($excludeEmpTypes) $exNote .= " (Emp types excluded: $excludeEmpTypes)";
          $_SESSION['flash'] = ['msg'=>"🏖 $rangeLabel — $hLabel add ho gaya.$exNote", 'err'=>false];
            } catch (Exception $e) {
                $_SESSION['flash'] = ['msg'=>'Error: '.$e->getMessage(), 'err'=>true];
            }
        }
        header("Location: attendance.php?mode=holidays"); exit;
    }

    // ── Delete Holiday ────────────────────────────────────────────────────
    if ($action === 'delete_holiday') {
        $hId = (int)($_POST['holiday_id'] ?? 0);
        $conn->prepare("DELETE FROM holidays WHERE id=?")->execute([$hId]);
        $_SESSION['flash'] = ['msg'=>'Holiday/off day hata diya gaya.', 'err'=>false];
        header("Location: attendance.php?mode=holidays"); exit;
    }

    // ── Clear Student Attendance ──────────────────────────────────────────
    if ($action === 'clear_student_attendance') {
        $clearDate  = trim($_POST['clear_date']    ?? '');
        $className  = trim($_POST['class_name']    ?? '');
        $secName    = trim($_POST['section_name']  ?? '');
        $confirmTxt = trim($_POST['confirm_text']  ?? '');

        if (strtoupper($confirmTxt) !== 'DELETE') {
            $_SESSION['flash'] = ['msg'=>'Confirmation galat hai. "DELETE" likhein.', 'err'=>true];
            header("Location: $backUrl"); exit;
        }
        if (!$clearDate || !$className) {
            $_SESSION['flash'] = ['msg'=>'Date aur class zaruri hain.', 'err'=>true];
            header("Location: $backUrl"); exit;
        }
        if ($secName) {
            $st = $conn->prepare("SELECT id FROM students WHERE class_name=? AND section_name=? AND status='active'");
            $st->execute([$className, $secName]);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN);
            $del = 0;
            foreach ($ids as $sid) {
                $d = $conn->prepare("DELETE FROM attendance WHERE student_id=? AND entity_type='student' AND class_name=? AND date=?");
                $d->execute([$sid, $className, $clearDate]);
                $del += $d->rowCount();
            }
        } else {
            $d = $conn->prepare("DELETE FROM attendance WHERE entity_type='student' AND class_name=? AND date=?");
            $d->execute([$className, $clearDate]);
            $del = $d->rowCount();
        }
        $label = $className . ($secName ? " - $secName" : "");
        $_SESSION['flash'] = ['msg'=>"🗑 $label ki $clearDate ki attendance clear ho gayi ($del records delete).", 'err'=>false];
        header("Location: $backUrl"); exit;
    }

    if ($action === 'clear_emp_attendance') {
        $clearDate  = trim($_POST['clear_date']   ?? '');
        $empType    = trim($_POST['emp_type']      ?? '');
        $confirmTxt = trim($_POST['confirm_text']  ?? '');

        if (strtoupper($confirmTxt) !== 'DELETE') {
            $_SESSION['flash'] = ['msg'=>'Confirmation galat hai. "DELETE" likhein.', 'err'=>true];
            header("Location: $backUrl"); exit;
        }
        if (!$clearDate) {
            $_SESSION['flash'] = ['msg'=>'Date zaruri hai.', 'err'=>true];
            header("Location: $backUrl"); exit;
        }
        if ($empType) {
            $st = $conn->prepare("SELECT id FROM employees WHERE emp_type=? AND status='active'");
            $st->execute([$empType]);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN);
            $del = 0;
            foreach ($ids as $eid) {
                $d = $conn->prepare("DELETE FROM attendance WHERE employee_id=? AND entity_type='employee' AND date=?");
                $d->execute([$eid, $clearDate]);
                $del += $d->rowCount();
            }
        } else {
            $d = $conn->prepare("DELETE FROM attendance WHERE entity_type='employee' AND date=?");
            $d->execute([$clearDate]);
            $del = $d->rowCount();
        }
        $label = $empType ?: 'All Employees';
        $_SESSION['flash'] = ['msg'=>"🗑 $label ki $clearDate ki attendance clear ho gayi ($del records delete).", 'err'=>false];
        header("Location: $backUrl"); exit;
    }

    if ($action === 'mark_student_attendance') {
        $date      = trim($_POST['att_date']     ?? date('Y-m-d'));
        $className = trim($_POST['class_name']   ?? '');
        $secName   = trim($_POST['section_name'] ?? '');

        // Check holiday — but respect class exclusions
        $hChk = $conn->prepare("SELECT label, exclude_classes FROM holidays WHERE date=? AND (applies_to='student' OR applies_to='both')");
        $hChk->execute([$date]);
        $hRow = $hChk->fetch(PDO::FETCH_ASSOC);
        if ($hRow) {
            $excludedClasses = array_filter(array_map('trim', explode(',', $hRow['exclude_classes'] ?? '')));
            if (!in_array($className, $excludedClasses)) {
                $_SESSION['flash'] = ['msg'=>"⚠ $date holiday/off hai: {$hRow['label']}. Pehle holiday hataein phir attendance mark karein.", 'err'=>true];
                header("Location: $backUrl"); exit;
            }
            // Class is excluded from holiday — allow marking
        }

        $absentRolls = []; $halfRolls = [];
        $rawAbsent = trim($_POST['absent_rolls'] ?? '');
        $rawHalf   = trim($_POST['half_rolls']   ?? '');
        if ($rawAbsent) foreach (preg_split('/[\s,]+/', $rawAbsent) as $r) { $r=trim($r); if($r!=='') $absentRolls[]=(int)$r; }
        if ($rawHalf)   foreach (preg_split('/[\s,]+/', $rawHalf)   as $r) { $r=trim($r); if($r!=='') $halfRolls[]=(int)$r; }

        if (!$className) { $_SESSION['flash'] = ['msg'=>'Class required.','err'=>true]; header("Location: $backUrl"); exit; }

        $chk = $conn->prepare("SELECT COUNT(*) FROM attendance WHERE entity_type='student' AND class_name=? AND date=?");
        $chk->execute([$className, $date]);
        if ((int)$chk->fetchColumn() > 0) {
            $_SESSION['flash'] = ['msg'=>"$date ko $className ki attendance pehle hi mark ho chuki hai.", 'err'=>true];
            header("Location: $backUrl"); exit;
        }

        if ($secName) {
            $st = $conn->prepare("SELECT id, roll_no FROM students WHERE class_name=? AND section_name=? AND status='active'");
            $st->execute([$className, $secName]);
        } else {
            $st = $conn->prepare("SELECT id, roll_no FROM students WHERE class_name=? AND status='active'");
            $st->execute([$className]);
        }
        $allStudents = $st->fetchAll(PDO::FETCH_ASSOC);
        $marked = 0; $absCnt = 0; $halfCnt = 0; $presCnt = 0;
        foreach ($allStudents as $s) {
            $roll = (int)$s['roll_no']; $sid = (int)$s['id'];
            $isAbsent = in_array($roll, $absentRolls);
            $isHalf   = !$isAbsent && in_array($roll, $halfRolls);
            $status    = $isAbsent ? 'absent' : 'present';
            $leaveType = $isHalf   ? 'half'   : 'full';
            $conn->prepare("INSERT INTO attendance (student_id,date,status,leave_type,entity_type,class_name) VALUES (?,?,?,?,'student',?)")
                 ->execute([$sid, $date, $status, $leaveType, $className]);
            $marked++;
            if ($isAbsent) $absCnt++; elseif ($isHalf) $halfCnt++; else $presCnt++;
        }
        $label = $className . ($secName ? " - $secName" : "");
        $_SESSION['flash'] = ['msg'=>"✓ Attendance saved for $label ($date). Present: $presCnt | Absent: $absCnt | Half: $halfCnt", 'err'=>false];
        header("Location: $backUrl"); exit;
    }

    if ($action === 'mark_emp_attendance') {
        $date    = trim($_POST['att_date'] ?? date('Y-m-d'));
        $empType = trim($_POST['emp_type'] ?? '');

        // Check holiday — respect emp_type exclusions
        $hChk = $conn->prepare("SELECT label, exclude_emp_types FROM holidays WHERE date=? AND (applies_to='employee' OR applies_to='both')");
        $hChk->execute([$date]);
        $hRow = $hChk->fetch(PDO::FETCH_ASSOC);
        if ($hRow) {
            $excludedTypes = array_filter(array_map('trim', explode(',', $hRow['exclude_emp_types'] ?? '')));
            if (!$empType || !in_array($empType, $excludedTypes)) {
                $_SESSION['flash'] = ['msg'=>"⚠ $date holiday/off hai: {$hRow['label']}. Pehle holiday hataein.", 'err'=>true];
                header("Location: $backUrl"); exit;
            }
            // emp type is excluded from holiday — allow marking
        }

        $rawAbsentEmp = trim($_POST['absent_regnos'] ?? '');
        $rawHalfEmp   = trim($_POST['half_regnos']   ?? '');
        $absentRegs = []; $halfRegs = [];
        if ($rawAbsentEmp) foreach (preg_split('/[\s,]+/', $rawAbsentEmp) as $r) { $r=trim($r); if($r!=='') $absentRegs[]=(int)$r; }
        if ($rawHalfEmp)   foreach (preg_split('/[\s,]+/', $rawHalfEmp)   as $r) { $r=trim($r); if($r!=='') $halfRegs[]=(int)$r; }

        $colFilter = $empType ? "AND emp_type=?" : "";
        $chkParams = $empType ? [$date, $empType] : [$date];
        $chkSql = "SELECT COUNT(*) FROM attendance a JOIN employees e ON e.id=a.employee_id WHERE a.entity_type='employee' AND a.date=? $colFilter";
        $chk = $conn->prepare($chkSql); $chk->execute($chkParams);
        if ((int)$chk->fetchColumn() > 0) {
            $_SESSION['flash'] = ['msg'=>"$date ko ".($empType?:"All")." employees ki attendance pehle hi mark ho chuki hai.", 'err'=>true];
            header("Location: $backUrl"); exit;
        }

        if ($empType) { $st = $conn->prepare("SELECT id, reg_no FROM employees WHERE emp_type=? AND status='active'"); $st->execute([$empType]); }
        else           { $st = $conn->query("SELECT id, reg_no FROM employees WHERE status='active'"); }
        $allEmps = $st->fetchAll(PDO::FETCH_ASSOC);
        $absCnt = 0; $halfCnt = 0; $presCnt = 0;
        foreach ($allEmps as $e) {
            $reg = (int)$e['reg_no']; $eid = (int)$e['id'];
            $isAbsent = in_array($reg, $absentRegs);
            $isHalf   = !$isAbsent && in_array($reg, $halfRegs);
            $status    = $isAbsent ? 'absent' : 'present';
            $leaveType = $isHalf   ? 'half'   : 'full';
            $conn->prepare("INSERT INTO attendance (employee_id,date,status,leave_type,entity_type) VALUES (?,?,?,?,'employee')")
                 ->execute([$eid, $date, $status, $leaveType]);
            if ($isAbsent) $absCnt++; elseif ($isHalf) $halfCnt++; else $presCnt++;
        }
        $_SESSION['flash'] = ['msg'=>"✓ Employee attendance saved (".($empType?:"All").") $date. Present: $presCnt | Absent: $absCnt | Half: $halfCnt", 'err'=>false];
        header("Location: $backUrl"); exit;
    }

    if ($action === 'edit_attendance') {
        $attDate    = trim($_POST['edit_date']    ?? '');
        $entityId   = (int)($_POST['entity_id']   ?? 0);
        $entityType = trim($_POST['entity_type']  ?? 'student');
        $newStatus  = trim($_POST['new_status']   ?? 'present');
        $newLeave   = trim($_POST['new_leave']    ?? 'full');
        $className  = trim($_POST['class_name']   ?? '');

        $oneWeekAgo = date('Y-m-d', strtotime('-7 days'));
        if ($attDate < $oneWeekAgo) {
            $_SESSION['flash'] = ['msg'=>'1 hafte se purani attendance edit nahi ho sakti.','err'=>true];
            header("Location: $backUrl"); exit;
        }
        $col = $entityType === 'student' ? 'student_id' : 'employee_id';
        $conn->prepare("DELETE FROM attendance WHERE {$col}=? AND date=? AND entity_type=?")->execute([$entityId,$attDate,$entityType]);
        if ($entityType === 'student') {
            $conn->prepare("INSERT INTO attendance ({$col},date,status,leave_type,entity_type,class_name) VALUES (?,?,?,?,?,?)")
                 ->execute([$entityId,$attDate,$newStatus,$newLeave,$entityType,$className]);
        } else {
            $conn->prepare("INSERT INTO attendance ({$col},date,status,leave_type,entity_type) VALUES (?,?,?,?,?)")
                 ->execute([$entityId,$attDate,$newStatus,$newLeave,$entityType]);
        }
        $_SESSION['flash'] = ['msg'=>'✓ Attendance updated.','err'=>false];
        header("Location: $backUrl"); exit;
    }
}

// ── Flash ──────────────────────────────────────────────────────────────────
$flashMsg = ''; $flashErr = false;
if (!empty($_SESSION['flash'])) { $flashMsg = $_SESSION['flash']['msg']; $flashErr = $_SESSION['flash']['err']; unset($_SESSION['flash']); }

// ── GET state ──────────────────────────────────────────────────────────────
$mode          = trim($_GET['mode']    ?? '');
$activeClass   = trim($_GET['class']   ?? '');
$activeSection = trim($_GET['section'] ?? '');
$activeEmpType = trim($_GET['emptype'] ?? '');
$viewStudentId = (int)($_GET['view_student'] ?? 0);
$viewEmpId     = (int)($_GET['view_emp']     ?? 0);
$today         = date('Y-m-d');
$thisMonth     = date('Y-m');

// ── Classes, sections, emp types ──────────────────────────────────────────
$classRows  = $conn->query("SELECT * FROM classes ORDER BY sort_order,id")->fetchAll(PDO::FETCH_ASSOC);
$allClasses = array_column($classRows, 'name');
$secRows    = $conn->query("SELECT s.*,c.name as class_name FROM sections s JOIN classes c ON c.id=s.class_id ORDER BY s.name")->fetchAll(PDO::FETCH_ASSOC);
$sectionsByClass = [];
foreach ($secRows as $sr) $sectionsByClass[$sr['class_name']][] = $sr['name'];
$empTypes = $conn->query("SELECT DISTINCT emp_type FROM employees WHERE status='active' ORDER BY emp_type")->fetchAll(PDO::FETCH_COLUMN);

// ── All holidays ───────────────────────────────────────────────────────────
$allHolidays = $conn->query("SELECT * FROM holidays ORDER BY date DESC")->fetchAll(PDO::FETCH_ASSOC);
$holidayDatesAll = array_column($allHolidays, 'date');
$todayIsHoliday  = in_array($today, $holidayDatesAll);
$todayHolidayLabel = '';
if ($todayIsHoliday) {
    foreach ($allHolidays as $h) { if ($h['date'] === $today) { $todayHolidayLabel = $h['label']; break; } }
}

// ── Check today's attendance already marked? ──────────────────────────────
$markedTodayClasses = [];
$mtRows = $conn->query("SELECT DISTINCT class_name FROM attendance WHERE entity_type='student' AND date='$today' AND class_name IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
foreach ($mtRows as $r) $markedTodayClasses[] = $r;

$markedTodayEmpTypes = [];
$metRows = $conn->query("SELECT DISTINCT e.emp_type FROM attendance a JOIN employees e ON e.id=a.employee_id WHERE a.entity_type='employee' AND a.date='$today'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($metRows as $r) $markedTodayEmpTypes[] = $r;

// ── Low attendance alerts ──────────────────────────────────────────────────
$lowAttStudents = [];
$allStudentsForAlert = $conn->query("SELECT id,name,class_name,section_name,contact,roll_no FROM students WHERE status='active' ORDER BY class_name,CAST(roll_no AS INTEGER)")->fetchAll(PDO::FETCH_ASSOC);
foreach ($allStudentsForAlert as $s) {
    $d = att_pct_student($conn, $s['id'], $s['class_name']);
    if ($d['total'] > 0 && $d['pct'] < 75) {
        $s = array_merge($s, ['att_pct'=>$d['pct'],'att_present'=>$d['present'],'att_absent'=>$d['absent'],'att_half'=>$d['half']]);
        $lowAttStudents[] = $s;
    }
}

$lowAttEmps = [];
$allEmpsForAlert = $conn->query("SELECT id,name,emp_type,phone,reg_no FROM employees WHERE status='active' ORDER BY CAST(reg_no AS INTEGER)")->fetchAll(PDO::FETCH_ASSOC);
foreach ($allEmpsForAlert as $e) {
    $d = att_pct_employee($conn, $e['id'], $thisMonth, $e['emp_type']);
    if ($d['total'] > 0 && $d['pct'] < 85) {
        $e = array_merge($e, ['att_pct'=>$d['pct'],'att_present'=>$d['present'],'att_absent'=>$d['absent'],'att_half'=>$d['half']]);
        $lowAttEmps[] = $e;
    }
}

// ── Student detail view ────────────────────────────────────────────────────
$detailStudent = null; $detailRecords = []; $monthlyBreakdown = [];
if ($viewStudentId) {
    $ds = $conn->prepare("SELECT * FROM students WHERE id=?"); $ds->execute([$viewStudentId]);
    $detailStudent = $ds->fetch(PDO::FETCH_ASSOC);
    if ($detailStudent) {
        $dr = $conn->prepare("SELECT date,status,leave_type,class_name FROM attendance WHERE student_id=? AND entity_type='student' ORDER BY date DESC");
        $dr->execute([$viewStudentId]);
        $detailRecords = $dr->fetchAll(PDO::FETCH_ASSOC);
        $studentClassHolidays = get_holiday_dates_for($conn, 'student', $detailStudent['class_name']);
        foreach ($detailRecords as $rec) {
            if (in_array($rec['date'], $studentClassHolidays, true)) continue;
            $ym = substr($rec['date'], 0, 7);
            if (!isset($monthlyBreakdown[$ym])) $monthlyBreakdown[$ym] = ['present'=>0,'absent'=>0,'half'=>0,'total'=>0];
            $monthlyBreakdown[$ym]['total']++;
            if ($rec['status']==='present') $monthlyBreakdown[$ym]['present']++; else $monthlyBreakdown[$ym]['absent']++;
            if ($rec['leave_type']==='half') $monthlyBreakdown[$ym]['half']++;
        }
        krsort($monthlyBreakdown);
    }
}

// ── Employee detail view ───────────────────────────────────────────────────
$detailEmp = null; $detailEmpRecords = []; $empMonthly = [];
if ($viewEmpId) {
    $de = $conn->prepare("SELECT * FROM employees WHERE id=?"); $de->execute([$viewEmpId]);
    $detailEmp = $de->fetch(PDO::FETCH_ASSOC);
    if ($detailEmp) {
        $der = $conn->prepare("SELECT date,status,leave_type FROM attendance WHERE employee_id=? AND entity_type='employee' ORDER BY date DESC");
        $der->execute([$viewEmpId]);
        $detailEmpRecords = $der->fetchAll(PDO::FETCH_ASSOC);
        $empTypeHolidays = get_holiday_dates_for($conn, 'employee', $detailEmp['emp_type'] ?? '');
        foreach ($detailEmpRecords as $rec) {
            if (in_array($rec['date'], $empTypeHolidays, true)) continue;
            $ym = substr($rec['date'], 0, 7);
            if (!isset($empMonthly[$ym])) $empMonthly[$ym] = ['present'=>0,'absent'=>0,'half'=>0,'total'=>0];
            $empMonthly[$ym]['total']++;
            if ($rec['status']==='present') $empMonthly[$ym]['present']++; else $empMonthly[$ym]['absent']++;
            if ($rec['leave_type']==='half') $empMonthly[$ym]['half']++;
        }
        krsort($empMonthly);
    }
}

// ── Class students list ────────────────────────────────────────────────────
$classStudents = [];
if ($mode==='students' && $activeClass) {
    if ($activeSection) {
        $st = $conn->prepare("SELECT * FROM students WHERE class_name=? AND section_name=? AND status='active' ORDER BY CAST(roll_no AS INTEGER)");
        $st->execute([$activeClass, $activeSection]);
    } else {
        $st = $conn->prepare("SELECT * FROM students WHERE class_name=? AND status='active' ORDER BY CAST(roll_no AS INTEGER),section_name");
        $st->execute([$activeClass]);
    }
    $classStudents = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($classStudents as &$cs) {
        $d = att_pct_student($conn, $cs['id'], $cs['class_name']);
        $cs['att_pct']=$d['pct']; $cs['att_present']=$d['present']; $cs['att_absent']=$d['absent']; $cs['att_half']=$d['half']; $cs['att_total']=$d['total'];
    } unset($cs);
}

// ── Employee list ──────────────────────────────────────────────────────────
$typeEmps = [];
if ($mode==='employees') {
    if ($activeEmpType) {
        $st = $conn->prepare("SELECT * FROM employees WHERE emp_type=? AND status='active' ORDER BY CAST(reg_no AS INTEGER)");
        $st->execute([$activeEmpType]);
    } else {
        $st = $conn->query("SELECT * FROM employees WHERE status='active' ORDER BY CAST(reg_no AS INTEGER)");
    }
    $typeEmps = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($typeEmps as &$te) {
        $d = att_pct_employee($conn, $te['id'], $thisMonth, $te['emp_type']);
        $te['att_pct']=$d['pct']; $te['att_present']=$d['present']; $te['att_absent']=$d['absent']; $te['att_half']=$d['half']; $te['att_total']=$d['total'];
    } unset($te);
}

// ── Roll numbers for hint display ────────────────────────────────────────
$classRollList = [];
if ($mode==='students' && $activeClass) {
    if ($activeSection) {
        $st = $conn->prepare("SELECT roll_no, name, section_name FROM students WHERE class_name=? AND section_name=? AND status='active' ORDER BY CAST(roll_no AS INTEGER)");
        $st->execute([$activeClass, $activeSection]);
    } else {
        $st = $conn->prepare("SELECT roll_no, name, section_name FROM students WHERE class_name=? AND status='active' ORDER BY CAST(roll_no AS INTEGER), section_name");
        $st->execute([$activeClass]);
    }
    $classRollList = $st->fetchAll(PDO::FETCH_ASSOC);
}

$empRegList = [];
if ($mode==='employees') {
    if ($activeEmpType) {
        $st = $conn->prepare("SELECT reg_no, name, emp_type FROM employees WHERE emp_type=? AND status='active' ORDER BY CAST(reg_no AS INTEGER)");
        $st->execute([$activeEmpType]);
    } else {
        $st = $conn->query("SELECT reg_no, name, emp_type FROM employees WHERE status='active' ORDER BY CAST(reg_no AS INTEGER)");
    }
    $empRegList = $st->fetchAll(PDO::FETCH_ASSOC);
}

$activeSections = ($mode==='students' && $activeClass) ? ($sectionsByClass[$activeClass] ?? []) : [];

$backUrl = 'attendance.php' . ($mode ? '?mode='.$mode : '');
if ($activeClass)   $backUrl .= '&class='.urlencode($activeClass);
if ($activeSection) $backUrl .= '&section='.urlencode($activeSection);
if ($activeEmpType) $backUrl .= '&emptype='.urlencode($activeEmpType);

// ── Today holiday check — with exclusion awareness ────────────────────────
$todayAlreadyMarked = false;
if ($mode==='students' && $activeClass) {
    $todayAlreadyMarked = in_array($activeClass, $markedTodayClasses);
}
if ($mode==='employees') {
    if ($activeEmpType) $todayAlreadyMarked = in_array($activeEmpType, $markedTodayEmpTypes);
    else $todayAlreadyMarked = !empty($markedTodayEmpTypes);
}

// Is today a holiday that applies to current context (considering exclusions)?
$todayIsHolidayForContext = false;
$todayHolidayLabelForContext = '';
if ($todayIsHoliday) {
    foreach ($allHolidays as $h) {
        if ($h['date'] !== $today) continue;
        if ($mode === 'students' && $activeClass) {
            $excl = array_filter(array_map('trim', explode(',', $h['exclude_classes'] ?? '')));
            if (!in_array($activeClass, $excl) && ($h['applies_to']==='student' || $h['applies_to']==='both')) {
                $todayIsHolidayForContext = true;
                $todayHolidayLabelForContext = $h['label'];
            }
        } elseif ($mode === 'employees') {
            $excl = array_filter(array_map('trim', explode(',', $h['exclude_emp_types'] ?? '')));
            if (!$activeEmpType || !in_array($activeEmpType, $excl)) {
                if ($h['applies_to']==='employee' || $h['applies_to']==='both') {
                    $todayIsHolidayForContext = true;
                    $todayHolidayLabelForContext = $h['label'];
                }
            }
        } else {
            $todayIsHolidayForContext = true;
            $todayHolidayLabelForContext = $h['label'];
        }
        break;
    }
}

$upcomingHolidays = $conn->query("SELECT * FROM holidays WHERE date >= date('now') ORDER BY date ASC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
$thisMonthHolidays = $conn->prepare("SELECT * FROM holidays WHERE strftime('%Y-%m',date)=? ORDER BY date");
$thisMonthHolidays->execute([$thisMonth]);
$thisMonthHolidayList = $thisMonthHolidays->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Attendance — Your School Name</title>
<style>
:root {
  --font-ui:'Segoe UI',system-ui,-apple-system,sans-serif;
  --font-mono:'Consolas','SF Mono',monospace;
  --blue:#1d6ef5;--blue-dim:#e8f0fe;--blue-mid:#dbeafe;
  --green:#15803d;--green-dim:#dcfce7;
  --amber:#b45309;--amber-dim:#fef3c7;
  --red:#b91c1c;--red-dim:#fee2e2;
  --orange:#ea580c;--orange-dim:#fff7ed;
  --purple:#7c3aed;--purple-dim:#ede9fe;
  --teal:#0d9488;--teal-dim:#ccfbf1;
  --indigo:#4338ca;--indigo-dim:#eef2ff;
  --radius-sm:5px;--radius:8px;--radius-lg:11px;
  --sidebar-w:220px;--topbar-h:52px;
}
[data-theme="light"] {
  --bg:#f1f5f9;--surface:#fff;--surface-alt:#f8fafc;--surface-hover:#f3f4f6;
  --border:#e2e8f0;--border-dim:#f1f5f9;
  --text:#0f172a;--text-2:#475569;--text-3:#94a3b8;
  --shadow:0 1px 2px rgba(15,23,42,.06),0 3px 10px rgba(15,23,42,.06);
  --shadow-sm:0 1px 2px rgba(15,23,42,.05);
  --shadow-lg:0 8px 32px rgba(0,0,0,.12);
  --sb-bg:#0f172a;--sb-text:#64748b;--sb-hover:rgba(255,255,255,.06);
  --sb-active:rgba(29,110,245,.14);--sb-active-t:#93c5fd;
  --sb-divider:rgba(255,255,255,.05);--sb-user-bg:rgba(255,255,255,.04);
}
[data-theme="dark"] {
  --bg:#0c111b;--surface:#141c2b;--surface-alt:#111827;--surface-hover:#1a2234;
  --border:#1e293b;--border-dim:#0f172a;
  --text:#e2e8f0;--text-2:#94a3b8;--text-3:#475569;
  --shadow:0 1px 3px rgba(0,0,0,.4),0 4px 12px rgba(0,0,0,.3);
  --shadow-sm:0 1px 2px rgba(0,0,0,.3);
  --shadow-lg:0 10px 40px rgba(0,0,0,.6);
  --sb-bg:#080d17;--sb-text:#475569;--sb-hover:rgba(255,255,255,.04);
  --sb-active:rgba(29,110,245,.18);--sb-active-t:#60a5fa;
  --sb-divider:rgba(255,255,255,.04);--sb-user-bg:rgba(255,255,255,.03);
  --blue-dim:rgba(29,110,245,.12);--blue-mid:rgba(29,110,245,.18);
  --green-dim:rgba(21,128,61,.12);--amber-dim:rgba(180,83,9,.12);
  --red-dim:rgba(185,28,28,.12);--orange-dim:rgba(234,88,12,.1);
  --purple-dim:rgba(124,58,237,.15);--teal-dim:rgba(13,148,136,.15);
  --indigo-dim:rgba(67,56,202,.15);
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
.topbar{height:var(--topbar-h);background:var(--surface);border-bottom:1px solid var(--border);padding:0 24px;display:flex;align-items:center;justify-content:space-between;flex-shrink:0;box-shadow:var(--shadow-sm);z-index:100;}
.topbar-title{font-size:14px;font-weight:700;color:var(--text);}
.topbar-sub{font-size:11px;color:var(--text-3);margin-top:1px;}
.topbar-right{display:flex;align-items:center;gap:10px;}
.theme-pill{display:flex;align-items:center;gap:6px;background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius-sm);padding:5px 10px;cursor:pointer;font-size:11px;font-weight:700;color:var(--text-2);user-select:none;transition:border-color .15s;}
.theme-pill:hover{border-color:var(--blue);color:var(--blue);}
.theme-pill-track{width:28px;height:15px;background:var(--border);border-radius:8px;position:relative;transition:background .2s;flex-shrink:0;}
[data-theme="dark"] .theme-pill-track{background:var(--blue);}
.theme-pill-thumb{width:11px;height:11px;background:#fff;border-radius:50%;position:absolute;top:2px;left:2px;transition:transform .2s;box-shadow:0 1px 2px rgba(0,0,0,.2);}
[data-theme="dark"] .theme-pill-thumb{transform:translateX(13px);}
.upper-panel{flex-shrink:0;padding:16px 24px 12px;background:var(--bg);border-bottom:1px solid var(--border);}
.flash{padding:10px 16px;border-radius:8px;font-size:12.5px;font-weight:600;margin-bottom:14px;border:1px solid transparent;display:flex;align-items:center;gap:8px;}
.flash.ok{background:var(--green-dim);color:var(--green);border-color:#bbf7d0;}
.flash.er{background:var(--red-dim);color:var(--red);border-color:#fecaca;}
.flash svg{width:15px;height:15px;fill:currentColor;flex-shrink:0;}
.page-row{display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;flex-wrap:wrap;gap:10px;}
.page-title{font-size:15px;font-weight:800;color:var(--text);}
.page-sub{font-size:11.5px;color:var(--text-3);margin-top:1px;font-weight:500;}
.btn{display:inline-flex;align-items:center;gap:6px;padding:7px 15px;border-radius:7px;font-size:12.5px;font-weight:700;cursor:pointer;border:none;background:transparent;text-decoration:none;white-space:nowrap;transition:all .15s;font-family:var(--font-ui);}
.btn svg{width:14px;height:14px;fill:currentColor;flex-shrink:0;}
.btn-primary{background:var(--blue);color:#fff;box-shadow:0 2px 8px rgba(29,110,245,.3);}
.btn-primary:hover{background:#1558d0;}
.btn-outline{background:var(--surface);color:var(--text-2);border:1.5px solid var(--border);}
.btn-outline:hover{border-color:var(--blue);color:var(--blue);}
.btn-green{background:var(--green);color:#fff;}
.btn-green:hover{background:#166534;}
.btn-indigo{background:var(--indigo);color:#fff;}
.btn-indigo:hover{background:#3730a3;}
.btn-danger{background:var(--red);color:#fff;}
.btn-danger:hover{background:#991b1b;}
.btn-disabled{background:var(--surface-alt);color:var(--text-3);border:1.5px solid var(--border);cursor:not-allowed;}
.mode-selector{display:flex;gap:14px;margin-bottom:16px;flex-wrap:wrap;}
.mode-card{flex:1;min-width:200px;max-width:300px;background:var(--surface);border:2px solid var(--border);border-radius:var(--radius-lg);padding:16px 20px;cursor:pointer;transition:all .18s;text-decoration:none;display:block;box-shadow:var(--shadow-sm);}
.mode-card:hover{border-color:var(--blue);box-shadow:var(--shadow);transform:translateY(-1px);}
.mode-card.active{border-color:var(--blue);background:var(--blue-dim);}
.mode-card.mc-holiday-card:hover{border-color:var(--indigo);}
.mode-card.mc-holiday-card.active{border-color:var(--indigo);background:var(--indigo-dim);}
.mode-card-icon{width:40px;height:40px;border-radius:10px;display:flex;align-items:center;justify-content:center;margin-bottom:10px;}
.mode-card-icon svg{width:20px;height:20px;}
.mc-blue{background:var(--blue-mid);} .mc-blue svg{fill:var(--blue);}
.mc-teal{background:var(--teal-dim);} .mc-teal svg{fill:var(--teal);}
.mc-indigo{background:var(--indigo-dim);} .mc-indigo svg{fill:var(--indigo);}
.mode-card-title{font-size:14px;font-weight:800;color:var(--text);}
.mode-card-sub{font-size:11.5px;color:var(--text-3);margin-top:3px;font-weight:500;}
.mc-badge{display:inline-flex;align-items:center;gap:4px;font-size:10.5px;font-weight:800;padding:2px 8px;border-radius:10px;margin-top:6px;}
.mc-badge-indigo{background:var(--indigo-dim);color:var(--indigo);}
.holiday-day-banner{display:flex;align-items:center;gap:10px;padding:10px 16px;background:var(--indigo-dim);border:1px solid rgba(67,56,202,.25);border-radius:8px;margin-bottom:12px;font-size:12.5px;font-weight:700;color:var(--indigo);}
.holiday-day-banner svg{width:16px;height:16px;fill:var(--indigo);flex-shrink:0;}
/* ── exclusion warning banner ── */
.excl-banner{display:flex;align-items:center;gap:10px;padding:10px 16px;background:var(--amber-dim);border:1px solid rgba(180,83,9,.25);border-radius:8px;margin-bottom:12px;font-size:12.5px;font-weight:700;color:var(--amber);}
.excl-banner svg{width:16px;height:16px;fill:var(--amber);flex-shrink:0;}
.alert-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px;}
.alert-box{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-lg);display:flex;flex-direction:column;box-shadow:var(--shadow-sm);overflow:hidden;}
.alert-head{padding:12px 16px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;background:var(--surface-alt);}
.alert-head-left{display:flex;align-items:center;gap:10px;}
.alert-icon{width:30px;height:30px;border-radius:8px;display:flex;align-items:center;justify-content:center;}
.alert-icon svg{width:14px;height:14px;}
.ai-red{background:var(--red-dim);} .ai-red svg{fill:var(--red);}
.ai-amber{background:var(--amber-dim);} .ai-amber svg{fill:var(--amber);}
.alert-title{font-size:12.5px;font-weight:700;color:var(--text);}
.alert-sub{font-size:10.5px;color:var(--text-3);margin-top:1px;font-weight:500;}
.ab-badge{font-size:10.5px;font-weight:800;padding:3px 9px;border-radius:20px;}
.ab-red{background:var(--red-dim);color:var(--red);}
.ab-amber{background:var(--amber-dim);color:var(--amber);}
.alert-list{flex:1;max-height:210px;overflow-y:auto;}
.alert-list::-webkit-scrollbar{width:3px;}
.alert-list::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}
.alert-row{display:flex;align-items:center;gap:8px;padding:8px 16px;border-bottom:1px solid var(--border-dim);transition:background .1s;}
.alert-row:last-child{border-bottom:none;}
.alert-row:hover{background:var(--surface-alt);}
.alert-ava{width:28px;height:28px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10.5px;font-weight:800;flex-shrink:0;}
.ava-r{background:var(--red-dim);color:var(--red);}
.ava-a{background:var(--amber-dim);color:var(--amber);}
.alert-info{flex:1;min-width:0;}
.alert-name{font-size:12px;font-weight:700;color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.alert-meta{font-size:10.5px;color:var(--text-3);}
.pct-pill{font-size:11px;font-weight:800;padding:3px 9px;border-radius:5px;flex-shrink:0;}
.pp-red{background:var(--red-dim);color:var(--red);}
.pp-amber{background:var(--amber-dim);color:var(--amber);}
.wa-btn{width:28px;height:28px;border-radius:6px;border:none;background:#dcfce7;cursor:pointer;display:flex;align-items:center;justify-content:center;flex-shrink:0;transition:background .12s;text-decoration:none;}
.wa-btn:hover{background:#15803d;}
.wa-btn svg{width:14px;height:14px;fill:#15803d;}
.wa-btn:hover svg{fill:#fff;}
.no-wa{opacity:.3;cursor:default !important;}
.empty-alert{padding:32px;text-align:center;color:var(--text-3);font-size:12px;font-weight:600;}
.class-pills-row{display:flex;align-items:center;gap:8px;margin-bottom:10px;flex-wrap:wrap;}
.class-pills{display:flex;flex-wrap:wrap;gap:5px;flex:1;}
.cpill{padding:5px 13px;border-radius:20px;font-size:12px;font-weight:700;text-decoration:none;border:1.5px solid var(--border);color:var(--text-2);background:var(--surface);transition:all .12s;white-space:nowrap;}
.cpill:hover{border-color:var(--blue);color:var(--blue);}
.cpill.active{background:var(--blue);border-color:var(--blue);color:#fff;}
.cpill-clear{border-color:rgba(185,28,28,.3) !important;color:var(--red) !important;}
.cpill-clear:hover{background:var(--red-dim) !important;}
.sec-row{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:10px;padding:8px 14px;background:var(--surface);border:1px solid var(--border);border-radius:8px;}
.sec-lbl{font-size:10px;font-weight:800;letter-spacing:1px;text-transform:uppercase;color:var(--text-3);flex-shrink:0;}
.spill{padding:4px 12px;border-radius:16px;font-size:11.5px;font-weight:700;text-decoration:none;border:1.5px solid var(--border);color:var(--text-2);background:var(--surface-alt);transition:all .12s;}
.spill:hover{border-color:var(--purple);color:var(--purple);}
.spill.active{background:var(--purple);border-color:var(--purple);color:#fff;}
.scroll-zone{flex:1;min-height:0;overflow:hidden;display:flex;flex-direction:column;padding:0 24px 20px;}
.count-bar{flex-shrink:0;display:flex;align-items:center;justify-content:space-between;padding:10px 18px;background:var(--surface);border:1px solid var(--border);border-bottom:none;border-radius:var(--radius) var(--radius) 0 0;flex-wrap:wrap;gap:10px;}
.count-left{font-size:12.5px;font-weight:700;color:var(--text);}
.count-left b{color:var(--blue);}
.table-wrap{flex:1;min-height:0;overflow:auto;background:var(--surface);border:1px solid var(--border);border-radius:0 0 var(--radius) var(--radius);box-shadow:var(--shadow);}
.table-wrap::-webkit-scrollbar{width:5px;height:5px;}
.table-wrap::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}
table{width:100%;border-collapse:collapse;min-width:780px;}
thead{position:sticky;top:0;z-index:20;}
th{padding:10px 14px;font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.9px;color:var(--text-3);text-align:left;white-space:nowrap;background:var(--surface-alt);box-shadow:0 1px 0 var(--border);}
td{padding:10px 14px;font-size:12.5px;color:var(--text-2);border-bottom:1px solid var(--border-dim);white-space:nowrap;}
tbody tr:hover{background:var(--surface-alt);}
.td-name{font-weight:700;color:var(--text);}
.reg-b{font-family:var(--font-mono);font-size:11px;background:var(--blue-dim);color:var(--blue);padding:2px 8px;border-radius:5px;font-weight:700;}
.roll-b{font-family:var(--font-mono);font-size:11px;background:var(--surface-alt);color:var(--text-2);padding:2px 8px;border-radius:5px;border:1px solid var(--border);font-weight:700;}
.sec-b{font-size:11px;background:var(--purple-dim);color:var(--purple);padding:2px 7px;border-radius:5px;font-weight:700;}
.att-bar-wrap{display:flex;align-items:center;gap:8px;min-width:130px;}
.att-bar{flex:1;height:6px;background:var(--border);border-radius:3px;overflow:hidden;}
.att-bar-fill{height:100%;border-radius:3px;transition:width .4s;}
.pct-txt{font-size:11px;font-weight:800;min-width:40px;}
.pct-good{color:var(--green);} .pct-warn{color:var(--amber);} .pct-bad{color:var(--red);}
.bar-good{background:var(--green);} .bar-warn{background:var(--amber);} .bar-bad{background:var(--red);}
.act-btns{display:flex;gap:4px;}
.abt{display:inline-flex;align-items:center;gap:3px;padding:4px 9px;border-radius:5px;font-size:10.5px;font-weight:700;cursor:pointer;border:none;font-family:var(--font-ui);transition:all .12s;text-decoration:none;}
.abt svg{width:11px;height:11px;fill:currentColor;}
.abt-detail{background:var(--blue-dim);color:var(--blue);}
.abt-detail:hover{background:var(--blue);color:#fff;}
.abt-wa{background:var(--green-dim);color:var(--green);}
.abt-wa:hover{background:var(--green);color:#fff;}
.already-marked-bar{display:flex;align-items:center;gap:10px;padding:10px 16px;background:var(--green-dim);border:1px solid #bbf7d0;border-radius:8px;margin-bottom:10px;font-size:12.5px;font-weight:600;color:var(--green);}
.already-marked-bar svg{width:16px;height:16px;fill:var(--green);flex-shrink:0;}
.inline-search{display:flex;align-items:center;gap:6px;background:var(--surface-alt);border:1px solid var(--border);border-radius:6px;padding:6px 12px;}
.inline-search svg{width:13px;height:13px;fill:var(--text-3);flex-shrink:0;}
.inline-search input{flex:1;border:none;background:transparent;color:var(--text);font-family:var(--font-ui);font-size:12.5px;outline:none;width:130px;}
.inline-search input::placeholder{color:var(--text-3);}

/* ── HOLIDAY PAGE ── */
.holiday-page{flex:1;min-height:0;overflow-y:auto;padding:20px 24px 30px;}
.holiday-page::-webkit-scrollbar{width:5px;}
.holiday-page::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}
.holiday-layout{display:grid;grid-template-columns:1fr 380px;gap:16px;align-items:start;}
.holiday-add-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-lg);box-shadow:var(--shadow-sm);overflow:hidden;position:sticky;top:0;}
.holiday-add-head{padding:14px 18px;border-bottom:1px solid var(--border);background:var(--indigo-dim);display:flex;align-items:center;gap:10px;}
.holiday-add-head h3{font-size:13px;font-weight:800;color:var(--indigo);}
.holiday-add-head svg{width:16px;height:16px;fill:var(--indigo);}
.holiday-add-body{padding:18px;max-height:85vh;overflow-y:auto;}
.holiday-add-body::-webkit-scrollbar{width:4px;}
.holiday-add-body::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}
.holiday-list-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-lg);box-shadow:var(--shadow-sm);overflow:hidden;}
.holiday-list-head{padding:14px 18px;border-bottom:1px solid var(--border);background:var(--surface-alt);display:flex;align-items:center;justify-content:space-between;}
.hlh-title{font-size:12px;font-weight:800;text-transform:uppercase;letter-spacing:.7px;color:var(--text-3);}
.hlh-count{font-size:11px;font-weight:800;padding:2px 9px;border-radius:10px;background:var(--indigo-dim);color:var(--indigo);}
.holiday-items{display:flex;flex-direction:column;}
.holiday-item{display:grid;grid-template-columns:100px 1fr auto auto auto;gap:8px;align-items:start;padding:12px 18px;border-bottom:1px solid var(--border-dim);transition:background .1s;}
.holiday-item:last-child{border-bottom:none;}
.holiday-item:hover{background:var(--surface-alt);}
.hi-date{font-family:var(--font-mono);font-size:12px;font-weight:700;color:var(--text);padding-top:2px;}
.hi-date.today-h{color:var(--indigo);background:var(--indigo-dim);padding:2px 7px;border-radius:4px;}
.hi-date.past-h{color:var(--text-3);}
.hi-body{display:flex;flex-direction:column;gap:4px;min-width:0;}
.hi-label{font-size:12.5px;font-weight:700;color:var(--text);}
/* exclusion tags */
.hi-excl-row{display:flex;flex-wrap:wrap;gap:3px;margin-top:2px;}
.hi-excl-tag{font-size:10px;font-weight:700;padding:1px 7px;border-radius:4px;display:inline-flex;align-items:center;gap:3px;}
.het-class{background:var(--purple-dim);color:var(--purple);}
.het-emp{background:var(--teal-dim);color:var(--teal);}
.hi-applies{font-size:10.5px;font-weight:700;padding:2px 8px;border-radius:4px;flex-shrink:0;align-self:flex-start;}
.hia-both{background:var(--blue-mid);color:var(--blue);}
.hia-student{background:var(--purple-dim);color:var(--purple);}
.hia-employee{background:var(--teal-dim);color:var(--teal);}
.hi-del-btn{width:26px;height:26px;border-radius:5px;border:none;background:transparent;color:var(--text-3);cursor:pointer;display:flex;align-items:center;justify-content:center;transition:all .12s;flex-shrink:0;align-self:flex-start;}
.hi-del-btn:hover{background:var(--red-dim);color:var(--red);}
.hi-del-btn svg{width:13px;height:13px;fill:currentColor;}
.hi-month-header{padding:8px 18px;font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.8px;color:var(--text-3);background:var(--border-dim);border-bottom:1px solid var(--border-dim);}
.empty-holiday{padding:40px;text-align:center;color:var(--text-3);}
.empty-holiday svg{width:32px;height:32px;fill:var(--border);margin-bottom:8px;}
.holiday-info-box{background:var(--indigo-dim);border:1px solid rgba(67,56,202,.2);border-radius:8px;padding:12px 14px;margin-bottom:16px;font-size:12px;color:var(--indigo);font-weight:600;line-height:1.6;}
.preset-row{display:flex;flex-wrap:wrap;gap:5px;margin-bottom:14px;}
.preset-btn{padding:4px 10px;border-radius:5px;font-size:11px;font-weight:700;cursor:pointer;border:1.5px solid var(--border);background:var(--surface-alt);color:var(--text-2);transition:all .12s;font-family:var(--font-ui);}
.preset-btn:hover{border-color:var(--indigo);color:var(--indigo);background:var(--indigo-dim);}

/* ── Exclusion checkboxes section ── */
.excl-section{background:var(--surface-alt);border:1.5px solid var(--border);border-radius:8px;padding:14px;margin-bottom:14px;}
.excl-section-title{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.5px;color:var(--text-3);margin-bottom:10px;display:flex;align-items:center;gap:6px;}
.excl-section-title svg{width:13px;height:13px;fill:var(--text-3);}
.excl-grid{display:flex;flex-wrap:wrap;gap:6px;}
.excl-chip-label{display:flex;align-items:center;gap:5px;padding:5px 11px;border-radius:20px;font-size:11.5px;font-weight:700;cursor:pointer;border:1.5px solid var(--border);background:var(--surface);color:var(--text-2);transition:all .12s;user-select:none;}
.excl-chip-label:hover{border-color:var(--orange);color:var(--orange);}
.excl-chip-label input[type=checkbox]{display:none;}
.excl-chip-label.checked{background:var(--orange-dim);border-color:var(--orange);color:var(--orange);}
.excl-note{font-size:10.5px;color:var(--text-3);font-weight:500;margin-top:8px;line-height:1.5;}

/* ── MODAL ── */
.modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:500;display:flex;align-items:center;justify-content:center;opacity:0;pointer-events:none;transition:opacity .2s;backdrop-filter:blur(4px);}
.modal-overlay.open{opacity:1;pointer-events:all;}
.modal-box{background:var(--surface);border-radius:var(--radius-lg);box-shadow:var(--shadow-lg);width:540px;max-width:calc(100vw - 24px);max-height:92vh;overflow-y:auto;transform:translateY(20px) scale(.97);transition:transform .2s,opacity .2s;opacity:0;border:1px solid var(--border);}
.modal-overlay.open .modal-box{transform:none;opacity:1;}
.modal-head{padding:18px 22px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;background:var(--surface);z-index:1;border-radius:var(--radius-lg) var(--radius-lg) 0 0;}
.modal-head h3{font-size:14px;font-weight:800;color:var(--text);}
.modal-close{width:30px;height:30px;border-radius:7px;border:none;background:var(--surface-alt);color:var(--text-2);font-size:16px;cursor:pointer;display:flex;align-items:center;justify-content:center;}
.modal-close:hover{background:var(--border);}
.modal-body{padding:20px 22px;}
.modal-foot{padding:14px 22px;border-top:1px solid var(--border);display:flex;justify-content:flex-end;gap:8px;position:sticky;bottom:0;background:var(--surface);border-radius:0 0 var(--radius-lg) var(--radius-lg);}
.modal-head-danger{background:var(--red-dim);border-bottom-color:rgba(185,28,28,.2);}
.modal-head-danger h3{color:var(--red);}
.mf{display:flex;flex-direction:column;gap:5px;margin-bottom:14px;}
.mf label{font-size:11px;font-weight:700;color:var(--text-2);text-transform:uppercase;letter-spacing:.5px;}
.mf input,.mf select,.mf textarea{padding:9px 12px;border:1.5px solid var(--border);border-radius:7px;font-size:13px;background:var(--surface-alt);color:var(--text);font-family:var(--font-ui);outline:none;transition:border-color .15s;width:100%;}
.mf input:focus,.mf select:focus,.mf textarea:focus{border-color:var(--blue);}
.confirm-danger-input{border-color:rgba(185,28,28,.35) !important;}
.danger-warn-box{background:var(--red-dim);border:1px solid rgba(185,28,28,.25);border-radius:8px;padding:12px 14px;margin-bottom:14px;font-size:12px;font-weight:600;color:var(--red);display:flex;gap:8px;align-items:flex-start;line-height:1.5;}
.danger-warn-box svg{width:16px;height:16px;fill:var(--red);flex-shrink:0;margin-top:1px;}
.roll-input-section{background:var(--surface-alt);border:1px solid var(--border);border-radius:10px;padding:16px;margin-bottom:14px;}
.roll-input-section.absent-section{border-color:rgba(185,28,28,.25);background:var(--red-dim);}
.roll-input-section.half-section{border-color:rgba(180,83,9,.25);background:var(--amber-dim);}
.roll-section-title{font-size:11.5px;font-weight:800;margin-bottom:8px;display:flex;align-items:center;gap:6px;}
.rct-absent{color:var(--red);} .rct-half{color:var(--amber);}
.roll-section-title svg{width:14px;height:14px;fill:currentColor;}
.roll-chip-wrap{display:flex;flex-wrap:wrap;gap:4px;min-height:32px;margin-top:8px;}
.roll-chip{display:inline-flex;align-items:center;gap:4px;padding:3px 8px;border-radius:5px;font-size:11px;font-weight:700;font-family:var(--font-mono);}
.rc-absent{background:var(--red-dim);color:var(--red);border:1px solid rgba(185,28,28,.2);}
.rc-half{background:var(--amber-dim);color:var(--amber);border:1px solid rgba(180,83,9,.2);}
.att-summary-bar{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:16px;}
.att-sum-card{background:var(--surface);border:1px solid var(--border);border-radius:8px;padding:12px;text-align:center;}
.att-sum-card .n{font-size:20px;font-weight:800;line-height:1;}
.att-sum-card .l{font-size:9.5px;color:var(--text-3);font-weight:700;text-transform:uppercase;letter-spacing:.6px;margin-top:3px;}
.asc-p .n{color:var(--green);} .asc-a .n{color:var(--red);} .asc-h .n{color:var(--amber);}
.roll-hint{font-size:11px;color:var(--text-3);margin-bottom:4px;font-weight:500;}
.roll-ref-toggle{font-size:11px;font-weight:700;color:var(--blue);cursor:pointer;display:inline-flex;align-items:center;gap:4px;margin-bottom:8px;user-select:none;}
.roll-ref-toggle svg{width:12px;height:12px;fill:var(--blue);transition:transform .15s;}
.roll-ref-toggle.open svg{transform:rotate(180deg);}
.roll-ref-table{display:none;border:1px solid var(--border);border-radius:8px;overflow:hidden;margin-bottom:12px;}
.roll-ref-table.show{display:block;}
.roll-ref-row{display:grid;grid-template-columns:60px 1fr auto;gap:8px;padding:6px 12px;border-bottom:1px solid var(--border-dim);font-size:11.5px;align-items:center;}
.roll-ref-row:last-child{border-bottom:none;}
.roll-ref-row:hover{background:var(--surface-alt);}
.roll-ref-head{background:var(--surface-alt);font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.5px;color:var(--text-3);padding:6px 12px;border-bottom:1px solid var(--border);}
.btn-clear-att{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:7px;font-size:12px;font-weight:700;cursor:pointer;border:1.5px solid rgba(185,28,28,.35);background:var(--surface);color:var(--red);white-space:nowrap;transition:all .15s;font-family:var(--font-ui);}
.btn-clear-att svg{width:13px;height:13px;fill:currentColor;flex-shrink:0;}
.btn-clear-att:hover{background:var(--red-dim);border-color:var(--red);}
.marked-dates-list{max-height:120px;overflow-y:auto;border:1px solid var(--border);border-radius:7px;margin-bottom:14px;}
.mdate-row{display:flex;align-items:center;gap:8px;padding:7px 12px;border-bottom:1px solid var(--border-dim);font-size:12px;}
.mdate-row:last-child{border-bottom:none;}
.mdate-dot{width:6px;height:6px;border-radius:50%;background:var(--green);flex-shrink:0;}

/* ── DETAIL PAGE ── */
.detail-page-wrap{flex:1;min-height:0;overflow-y:auto;padding:20px 24px 30px;}
.detail-page-wrap::-webkit-scrollbar{width:5px;}
.detail-page-wrap::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}
.detail-topbar{display:flex;align-items:center;gap:12px;margin-bottom:20px;flex-wrap:wrap;}
.detail-hero-card{background:var(--surface);border:1px solid var(--border);border-radius:16px;box-shadow:var(--shadow);overflow:hidden;margin-bottom:16px;}
.dhc-accent{height:5px;background:linear-gradient(90deg,var(--blue),var(--teal));}
.dhc-accent-green{background:linear-gradient(90deg,var(--teal),var(--green));}
.dhc-body{padding:20px 24px 18px;display:flex;align-items:flex-start;gap:16px;flex-wrap:wrap;}
.dhc-avatar{width:56px;height:56px;border-radius:14px;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:800;flex-shrink:0;}
.dhca-blue{background:var(--blue-mid);color:var(--blue);}
.dhca-teal{background:var(--teal-dim);color:var(--teal);}
.dhc-info{flex:1;min-width:0;}
.dhc-name{font-size:18px;font-weight:800;color:var(--text);margin-bottom:6px;}
.dhc-chips{display:flex;flex-wrap:wrap;gap:5px;margin-bottom:8px;}
.dhc-chip{font-size:11px;font-weight:600;padding:3px 9px;border-radius:5px;background:var(--surface-alt);border:1px solid var(--border);color:var(--text-2);}
.dhc-note{display:inline-flex;align-items:center;gap:5px;font-size:11px;font-weight:600;color:var(--blue);background:var(--blue-dim);padding:4px 10px;border-radius:20px;}
.dhc-note.teal-note{color:var(--teal);background:var(--teal-dim);}
.dhc-note svg{width:12px;height:12px;fill:currentColor;}
.dhc-stats{display:grid;grid-template-columns:repeat(5,1fr);}
.dhc-stat{padding:14px 12px;text-align:center;border-right:1px solid var(--border);border-top:1px solid var(--border);}
.dhc-stat:last-child{border-right:none;}
.dhc-stat-n{font-size:22px;font-weight:800;line-height:1;}
.dhc-stat-l{font-size:9.5px;color:var(--text-3);font-weight:700;text-transform:uppercase;letter-spacing:.6px;margin-top:3px;}
.dcs-green .dhc-stat-n{color:var(--green);} .dcs-red .dhc-stat-n{color:var(--red);}
.dcs-amber .dhc-stat-n{color:var(--amber);} .dcs-blue .dhc-stat-n{color:var(--blue);}
.dcs-indigo .dhc-stat-n{color:var(--indigo);}
.dhc-pct-badge{font-size:28px;font-weight:800;flex-shrink:0;display:flex;flex-direction:column;align-items:flex-end;gap:3px;}
.dhc-pct-sub{font-size:10px;color:var(--text-3);font-weight:600;text-align:right;}
.detail-section{background:var(--surface);border:1px solid var(--border);border-radius:12px;box-shadow:var(--shadow-sm);margin-bottom:14px;overflow:hidden;}
.detail-section-head{padding:13px 18px;border-bottom:1px solid var(--border);background:var(--surface-alt);display:flex;align-items:center;justify-content:space-between;}
.dsh-title{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.8px;color:var(--text-3);}
.dsh-badge{font-size:10.5px;font-weight:700;padding:2px 8px;border-radius:4px;}
.detail-section-body{padding:16px 18px;}
.mini-chart{display:flex;gap:4px;align-items:flex-end;height:80px;padding:0 2px;}
.mini-col{flex:1;display:flex;flex-direction:column;align-items:center;gap:3px;min-width:26px;}
.mini-col-pct{font-size:8px;color:var(--text-3);font-weight:700;}
.mini-col-bar{width:100%;border-radius:3px 3px 0 0;min-height:3px;}
.mini-col-lbl{font-size:8px;color:var(--text-3);font-weight:700;}
.month-rows{display:flex;flex-direction:column;gap:6px;}
.month-row-item{display:grid;gap:8px;align-items:center;padding:10px 14px;border:1px solid var(--border);border-radius:8px;background:var(--surface-alt);grid-template-columns:100px 1fr 44px 44px 44px 44px;}
.mri-lbl{font-size:12px;font-weight:700;color:var(--text);}
.mri-bar-wrap{display:flex;align-items:center;gap:8px;}
.mri-track{flex:1;height:7px;background:var(--border);border-radius:4px;overflow:hidden;}
.mri-fill{height:100%;border-radius:4px;}
.mri-pct{font-size:11px;font-weight:800;min-width:38px;}
.mri-stat{text-align:center;}
.mri-stat .v{font-size:13px;font-weight:800;}
.mri-stat .k{font-size:9px;color:var(--text-3);font-weight:700;text-transform:uppercase;}
.records-list{display:flex;flex-direction:column;}
.record-item{display:flex;align-items:center;gap:10px;padding:9px 0;border-bottom:1px solid var(--border-dim);}
.record-item:last-child{border-bottom:none;}
.record-date{font-family:var(--font-mono);font-size:12px;font-weight:700;color:var(--text);min-width:95px;}
.att-status-badge{font-size:11px;font-weight:800;padding:3px 10px;border-radius:5px;flex-shrink:0;min-width:64px;text-align:center;}
.asb-present{background:var(--green-dim);color:var(--green);}
.asb-absent{background:var(--red-dim);color:var(--red);}
.asb-half{background:var(--amber-dim);color:var(--amber);}
.asb-holiday{background:var(--indigo-dim);color:var(--indigo);}
.edit-att-status{display:flex;gap:5px;flex-wrap:wrap;}
.eas-btn{padding:4px 10px;border-radius:5px;font-size:11.5px;font-weight:700;cursor:pointer;border:1.5px solid var(--border);background:var(--surface-alt);color:var(--text-2);transition:all .12s;font-family:var(--font-ui);}
.eas-btn:hover{border-color:var(--blue);background:var(--blue-dim);color:var(--blue);}
.eas-btn.sel-present{border-color:var(--green);background:var(--green-dim);color:var(--green);}
.eas-btn.sel-absent{border-color:var(--red);background:var(--red-dim);color:var(--red);}
.eas-btn.sel-half{border-color:var(--amber);background:var(--amber-dim);color:var(--amber);}
.lock-badge{font-size:10px;color:var(--text-3);background:var(--surface-alt);border:1px solid var(--border);padding:2px 8px;border-radius:4px;font-weight:600;}
.holiday-badge-inline{font-size:10px;color:var(--indigo);background:var(--indigo-dim);border:1px solid rgba(67,56,202,.2);padding:2px 8px;border-radius:4px;font-weight:700;}
.edit-warn{font-size:11px;color:var(--amber);font-weight:600;display:flex;align-items:center;gap:4px;}
.edit-warn svg{width:12px;height:12px;fill:var(--amber);}
#toast{position:fixed;bottom:22px;right:22px;padding:9px 16px;border-radius:8px;font-size:12px;font-weight:700;opacity:0;pointer-events:none;transition:opacity .22s;z-index:999;box-shadow:0 4px 16px rgba(0,0,0,.22);}
#toast.show{opacity:1;}
#toast.ok{background:#15803d;color:#fff;}
#toast.err{background:#b91c1c;color:#fff;}
#toast.info{background:var(--text);color:var(--surface);}
@media print{.sidebar,.topbar,.upper-panel,.no-print{display:none !important;}.main{overflow:visible !important;height:auto !important;margin-left:0 !important;}body{overflow:visible !important;}.detail-page-wrap{overflow:visible !important;padding:10px !important;}}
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
    <a href="employee.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg><span>Employee Base</span></div><span class="kbd">F3</span></a>
    <a href="fee.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg><span>Fee Collection</span></div><span class="kbd">F4</span></a>
    <a href="polio.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-7 3c1.93 0 3.5 1.57 3.5 3.5S13.93 13 12 13s-3.5-1.57-3.5-3.5S10.07 6 12 6zm7 13H5v-.23c0-.62.28-1.2.76-1.58C7.47 15.82 9.64 15 12 15s4.53.82 6.24 2.19c.48.38.76.97.76 1.58V19z"/></svg><span>Age Filter List</span></div><span class="kbd">F5</span></a>
    <div class="sb-group-label">Management</div>
    <a href="record.php" class="sb-link"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8l-6-6zm4 18H6V4h7v5h5v11z"/></svg><span>Records</span></div><span class="kbd">F6</span></a>
    <a href="attendance.php" class="sb-link active"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg><span>Attendance</span></div><span class="kbd">F7</span></a>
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
    <div><div class="topbar-title">Attendance</div><div class="topbar-sub">Student &amp; Employee Attendance Management</div></div>
    <div class="topbar-right">
      <?php if ($todayIsHoliday): ?>
      <div style="display:flex;align-items:center;gap:6px;font-size:11.5px;font-weight:700;color:var(--indigo);background:var(--indigo-dim);padding:5px 12px;border-radius:6px;border:1px solid rgba(67,56,202,.2);">
        🏖 Aaj Holiday: <?= htmlspecialchars($todayHolidayLabel) ?>
      </div>
      <?php endif; ?>
      <div class="theme-pill" id="themePill">
        <div class="theme-pill-track"><div class="theme-pill-thumb"></div></div>
        <span id="themeLabel">Light</span>
      </div>
    </div>
  </header>

<?php if ($viewStudentId && $detailStudent): ?>
  <?php
    $currentClass = $detailStudent['class_name'];
    $studentClassHolidays = get_holiday_dates_for($conn, 'student', $currentClass);
    $d = att_pct_student($conn, $viewStudentId, $currentClass);
    $overallPct=$d['pct']; $presentC=$d['present']; $absentC=$d['absent']; $halfC=$d['half']; $totalRec=$d['total'];
    $holidayCount = $d['holidays'];
    $pc=$overallPct>=75?'pct-good':($overallPct>=60?'pct-warn':'pct-bad');
  ?>
  <?php if ($flashMsg): ?><div class="upper-panel" style="padding-bottom:0;border-bottom:none;"><div class="flash <?= $flashErr?'er':'ok' ?>"><svg viewBox="0 0 24 24"><?= $flashErr?'<path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/>':'<path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/>' ?></svg><?= htmlspecialchars($flashMsg) ?></div></div><?php endif; ?>
  <div class="detail-page-wrap">
    <div class="detail-topbar no-print">
      <a href="attendance.php?mode=students&class=<?= urlencode($detailStudent['class_name']) ?>" class="btn btn-outline"><svg viewBox="0 0 24 24"><path d="M20 11H7.83l5.59-5.59L12 4l-8 8 8 8 1.41-1.41L7.83 13H20v-2z"/></svg>Back</a>
      <span style="font-size:14px;font-weight:800;color:var(--text);flex:1;"><?= htmlspecialchars($detailStudent['name']) ?></span>
      <button class="btn btn-outline no-print" onclick="window.print()"><svg viewBox="0 0 24 24"><path d="M19 8H5a3 3 0 00-3 3v6h4v4h12v-4h4v-6a3 3 0 00-3-3zM16 19H8v-5h8v5zm1-9a1 1 0 110-2 1 1 0 010 2zm-1-9H8v4h8V1z"/></svg>Print</button>
    </div>
    <div class="detail-hero-card">
      <div class="dhc-accent"></div>
      <div class="dhc-body">
        <div class="dhc-avatar dhca-blue"><?= strtoupper(mb_substr($detailStudent['name'],0,2)) ?></div>
        <div class="dhc-info">
          <div class="dhc-name"><?= htmlspecialchars($detailStudent['name']) ?></div>
          <div class="dhc-chips">
            <span class="dhc-chip">Class <?= htmlspecialchars($currentClass) ?></span>
            <?php if ($detailStudent['section_name']): ?><span class="dhc-chip">Section <?= htmlspecialchars($detailStudent['section_name']) ?></span><?php endif; ?>
            <span class="dhc-chip">Roll# <?= intval($detailStudent['roll_no']) ?></span>
            <span class="dhc-chip">Reg# <?= intval($detailStudent['reg_no']) ?></span>
            <?php if ($detailStudent['contact']): ?><span class="dhc-chip"><?= htmlspecialchars($detailStudent['contact']) ?></span><?php endif; ?>
          </div>
          <div class="dhc-note"><svg viewBox="0 0 24 24"><path d="M12 2L1 9l11 6 9-4.91V17h2V9L12 3z"/></svg>Holidays (applicable to this class) count nahi hotay</div>
        </div>
        <div class="dhc-pct-badge"><span class="<?= $pc ?>"><?= fmt_pct($overallPct) ?></span><span class="dhc-pct-sub">School Days</span></div>
      </div>
      <div class="dhc-stats">
        <div class="dhc-stat dcs-green"><div class="dhc-stat-n"><?= $presentC ?></div><div class="dhc-stat-l">Present</div></div>
        <div class="dhc-stat dcs-red"><div class="dhc-stat-n"><?= $absentC ?></div><div class="dhc-stat-l">Absent</div></div>
        <div class="dhc-stat dcs-amber"><div class="dhc-stat-n"><?= $halfC ?></div><div class="dhc-stat-l">Half Leave</div></div>
        <div class="dhc-stat dcs-blue"><div class="dhc-stat-n"><?= $totalRec ?></div><div class="dhc-stat-l">School Days</div></div>
        <div class="dhc-stat dcs-indigo"><div class="dhc-stat-n"><?= $holidayCount ?></div><div class="dhc-stat-l">Holidays</div></div>
      </div>
    </div>
    <?php if ($monthlyBreakdown): ?>
    <div class="detail-section">
      <div class="detail-section-head"><span class="dsh-title">Monthly Breakdown</span><span class="dsh-badge" style="background:var(--blue-dim);color:var(--blue);"><?= count($monthlyBreakdown) ?> months</span></div>
      <div class="detail-section-body">
        <div class="mini-chart" style="margin-bottom:16px;">
          <?php foreach (array_reverse($monthlyBreakdown,true) as $ym=>$md):
            $mEff=($md['present']-$md['half'])+($md['half']*0.5);
            $mpct=$md['total']>0?min(100,($mEff/$md['total'])*100):0;
            $mbc=$mpct>=75?'var(--green)':($mpct>=60?'var(--amber)':'var(--red)');
            $mh=max(3,round($mpct*0.72));[$my,$mm]=explode('-',$ym);
          ?>
          <div class="mini-col" title="<?= $ym ?>: <?= fmt_pct($mpct) ?>">
            <div class="mini-col-pct"><?= round($mpct) ?>%</div>
            <div class="mini-col-bar" style="background:<?= $mbc ?>;height:<?= $mh ?>px;"></div>
            <div class="mini-col-lbl"><?= date('M',mktime(0,0,0,(int)$mm,1,(int)$my)) ?></div>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="month-rows">
          <?php foreach ($monthlyBreakdown as $ym=>$md):
            $mEff=($md['present']-$md['half'])+($md['half']*0.5);
            $mpct=$md['total']>0?min(100,($mEff/$md['total'])*100):0;
            $mbc=$mpct>=75?'var(--green)':($mpct>=60?'var(--amber)':'var(--red)');
            $mpc=$mpct>=75?'pct-good':($mpct>=60?'pct-warn':'pct-bad');
            [$my,$mm]=explode('-',$ym);
          ?>
          <div class="month-row-item">
            <div class="mri-lbl"><?= date('M Y',mktime(0,0,0,(int)$mm,1,(int)$my)) ?></div>
            <div class="mri-bar-wrap"><div class="mri-track"><div class="mri-fill" style="width:<?= min(100,$mpct) ?>%;background:<?= $mbc ?>"></div></div><span class="mri-pct <?= $mpc ?>"><?= fmt_pct($mpct) ?></span></div>
            <div class="mri-stat"><div class="v" style="color:var(--green)"><?= $md['present'] ?></div><div class="k">P</div></div>
            <div class="mri-stat"><div class="v" style="color:var(--red)"><?= $md['absent'] ?></div><div class="k">A</div></div>
            <div class="mri-stat"><div class="v" style="color:var(--amber)"><?= $md['half'] ?></div><div class="k">H</div></div>
            <div class="mri-stat"><div class="v"><?= $md['total'] ?></div><div class="k">T</div></div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>
    <?php if ($detailRecords): ?>
    <div class="detail-section no-print">
      <div class="detail-section-head"><span class="dsh-title">Recent Records (last 30)</span><span class="edit-warn"><svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg>1 hafte tak edit ho sakti hai</span></div>
      <div class="detail-section-body">
        <div class="records-list">
          <?php $oneWeekAgo=date('Y-m-d',strtotime('-7 days')); $shown=0; ?>
          <?php foreach ($detailRecords as $rec): ?>
            <?php if ($shown>=30) break; $shown++; ?>
            <?php
              $isHol=in_array($rec['date'], $studentClassHolidays, true);
              $canEdit=!$isHol&&$rec['date']>=$oneWeekAgo;
              $rs=$rec['status']; $rl=$rec['leave_type']??'full';
              $rdp=$rs==='present'?($rl==='half'?'asb-half':'asb-present'):'asb-absent';
              $rdl=$rs==='present'?($rl==='half'?'Half':'Present'):'Absent';
              $hLabel='';
              if($isHol){foreach($allHolidays as $h){if($h['date']===$rec['date']){$hLabel=$h['label'];break;}}}
            ?>
            <div class="record-item">
              <span class="record-date"><?= $rec['date'] ?></span>
              <?php if($isHol): ?>
                <span class="att-status-badge asb-holiday">Holiday</span>
                <span class="holiday-badge-inline">🏖 <?= htmlspecialchars($hLabel) ?></span>
              <?php else: ?>
                <span class="att-status-badge <?= $rdp ?>"><?= $rdl ?></span>
                <?php if($canEdit): ?>
                <div class="edit-att-status">
                  <?php foreach([['present','full','✓ Present','sel-present'],['present','half','½ Half','sel-half'],['absent','full','✗ Absent','sel-absent']] as $opt): ?>
                  <form method="POST" action="attendance.php" style="display:inline">
                    <input type="hidden" name="action" value="edit_attendance">
                    <input type="hidden" name="entity_id" value="<?= $viewStudentId ?>">
                    <input type="hidden" name="entity_type" value="student">
                    <input type="hidden" name="edit_date" value="<?= $rec['date'] ?>">
                    <input type="hidden" name="new_status" value="<?= $opt[0] ?>">
                    <input type="hidden" name="new_leave" value="<?= $opt[1] ?>">
                    <input type="hidden" name="class_name" value="<?= htmlspecialchars($currentClass) ?>">
                    <input type="hidden" name="back_url" value="attendance.php?view_student=<?= $viewStudentId ?>">
                    <button type="submit" class="eas-btn <?= ($rs===$opt[0]&&$rl===$opt[1])?$opt[3]:'' ?>"><?= $opt[2] ?></button>
                  </form>
                  <?php endforeach; ?>
                </div>
                <?php else: ?><span class="lock-badge">🔒 Locked</span><?php endif; ?>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>
  </div>

<?php elseif ($viewEmpId && $detailEmp): ?>
  <?php
    $empTypeForDetail = $detailEmp['emp_type'] ?? '';
    $empTypeHolidays = get_holiday_dates_for($conn, 'employee', $empTypeForDetail);
    $dm=att_pct_employee($conn,$viewEmpId,$thisMonth,$empTypeForDetail);
    $epct=$dm['pct'];$ep=$dm['present'];$ea=$dm['absent'];$eh=$dm['half'];$et=$dm['total'];
    $eHolCount=$dm['holidays'];
    $epc=$epct>=85?'pct-good':($epct>=70?'pct-warn':'pct-bad');
  ?>
  <?php if ($flashMsg): ?><div class="upper-panel" style="padding-bottom:0;border-bottom:none;"><div class="flash <?= $flashErr?'er':'ok' ?>"><svg viewBox="0 0 24 24"><?= $flashErr?'<path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/>':'<path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/>' ?></svg><?= htmlspecialchars($flashMsg) ?></div></div><?php endif; ?>
  <div class="detail-page-wrap">
    <div class="detail-topbar no-print">
      <a href="attendance.php?mode=employees" class="btn btn-outline"><svg viewBox="0 0 24 24"><path d="M20 11H7.83l5.59-5.59L12 4l-8 8 8 8 1.41-1.41L7.83 13H20v-2z"/></svg>Back</a>
      <span style="font-size:14px;font-weight:800;color:var(--text);flex:1;"><?= htmlspecialchars($detailEmp['name']) ?></span>
      <button class="btn btn-outline no-print" onclick="window.print()"><svg viewBox="0 0 24 24"><path d="M19 8H5a3 3 0 00-3 3v6h4v4h12v-4h4v-6a3 3 0 00-3-3zM16 19H8v-5h8v5zm1-9a1 1 0 110-2 1 1 0 010 2zm-1-9H8v4h8V1z"/></svg>Print</button>
    </div>
    <div class="detail-hero-card">
      <div class="dhc-accent dhc-accent-green"></div>
      <div class="dhc-body">
        <div class="dhc-avatar dhca-teal"><?= strtoupper(mb_substr($detailEmp['name'],0,2)) ?></div>
        <div class="dhc-info">
          <div class="dhc-name"><?= htmlspecialchars($detailEmp['name']) ?></div>
          <div class="dhc-chips">
            <span class="dhc-chip"><?= htmlspecialchars($detailEmp['emp_type']) ?></span>
            <span class="dhc-chip">Emp# <?= intval($detailEmp['reg_no']) ?></span>
            <?php if($detailEmp['phone']): ?><span class="dhc-chip"><?= htmlspecialchars($detailEmp['phone']) ?></span><?php endif; ?>
          </div>
          <div class="dhc-note teal-note"><svg viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2z"/></svg><?= date('F Y') ?> · Applicable holidays excluded</div>
        </div>
        <div class="dhc-pct-badge"><span class="<?= $epc ?>"><?= fmt_pct($epct) ?></span><span class="dhc-pct-sub"><?= date('F') ?></span></div>
      </div>
      <div class="dhc-stats">
        <div class="dhc-stat dcs-green"><div class="dhc-stat-n"><?= $ep ?></div><div class="dhc-stat-l">Present</div></div>
        <div class="dhc-stat dcs-red"><div class="dhc-stat-n"><?= $ea ?></div><div class="dhc-stat-l">Absent</div></div>
        <div class="dhc-stat dcs-amber"><div class="dhc-stat-n"><?= $eh ?></div><div class="dhc-stat-l">Half Leave</div></div>
        <div class="dhc-stat dcs-blue"><div class="dhc-stat-n"><?= $et ?></div><div class="dhc-stat-l">Work Days</div></div>
        <div class="dhc-stat dcs-indigo"><div class="dhc-stat-n"><?= $eHolCount ?></div><div class="dhc-stat-l">Holidays</div></div>
      </div>
    </div>
    <?php if ($empMonthly): ?>
    <div class="detail-section">
      <div class="detail-section-head"><span class="dsh-title">Monthly History</span><span class="dsh-badge" style="background:var(--teal-dim);color:var(--teal);"><?= count($empMonthly) ?> months</span></div>
      <div class="detail-section-body">
        <div class="mini-chart" style="margin-bottom:16px;">
          <?php foreach(array_reverse($empMonthly,true) as $ym=>$md):
            $mEff=($md['present']-$md['half'])+($md['half']*0.5);
            $mpct=$md['total']>0?min(100,($mEff/$md['total'])*100):0;
            $mbc=$mpct>=85?'var(--green)':($mpct>=70?'var(--amber)':'var(--red)');
            $mh=max(3,round($mpct*0.72));[$my,$mm]=explode('-',$ym);
          ?>
          <div class="mini-col" title="<?= $ym ?>: <?= fmt_pct($mpct) ?>">
            <div class="mini-col-pct"><?= round($mpct) ?>%</div>
            <div class="mini-col-bar" style="background:<?= $mbc ?>;height:<?= $mh ?>px;"></div>
            <div class="mini-col-lbl"><?= date('M',mktime(0,0,0,(int)$mm,1,(int)$my)) ?></div>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="month-rows">
          <?php foreach($empMonthly as $ym=>$md):
            $mEff=($md['present']-$md['half'])+($md['half']*0.5);
            $mpct=$md['total']>0?min(100,($mEff/$md['total'])*100):0;
            $mbc=$mpct>=85?'var(--green)':($mpct>=70?'var(--amber)':'var(--red)');
            $mpc=$mpct>=85?'pct-good':($mpct>=70?'pct-warn':'pct-bad');
            [$my,$mm]=explode('-',$ym);
          ?>
          <div class="month-row-item">
            <div class="mri-lbl"><?= date('M Y',mktime(0,0,0,(int)$mm,1,(int)$my)) ?></div>
            <div class="mri-bar-wrap"><div class="mri-track"><div class="mri-fill" style="width:<?= min(100,$mpct) ?>%;background:<?= $mbc ?>"></div></div><span class="mri-pct <?= $mpc ?>"><?= fmt_pct($mpct) ?></span></div>
            <div class="mri-stat"><div class="v" style="color:var(--green)"><?= $md['present'] ?></div><div class="k">P</div></div>
            <div class="mri-stat"><div class="v" style="color:var(--red)"><?= $md['absent'] ?></div><div class="k">A</div></div>
            <div class="mri-stat"><div class="v" style="color:var(--amber)"><?= $md['half'] ?></div><div class="k">H</div></div>
            <div class="mri-stat"><div class="v"><?= $md['total'] ?></div><div class="k">T</div></div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>
    <?php if ($detailEmpRecords): ?>
    <div class="detail-section no-print">
      <div class="detail-section-head"><span class="dsh-title">Recent Records (last 30)</span><span class="edit-warn"><svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg>1 hafte tak edit ho sakti hai</span></div>
      <div class="detail-section-body">
        <div class="records-list">
          <?php $oneWeekAgo=date('Y-m-d',strtotime('-7 days')); $eshown=0; ?>
          <?php foreach($detailEmpRecords as $rec): ?>
            <?php if($eshown>=30) break; $eshown++; ?>
            <?php
              $isHol=in_array($rec['date'], $empTypeHolidays, true);
              $canEdit=!$isHol&&$rec['date']>=$oneWeekAgo;
              $rs=$rec['status'];$rl=$rec['leave_type']??'full';
              $rdp=$rs==='present'?($rl==='half'?'asb-half':'asb-present'):'asb-absent';
              $rdl=$rs==='present'?($rl==='half'?'Half':'Present'):'Absent';
              $hLabel='';
              if($isHol){foreach($allHolidays as $h){if($h['date']===$rec['date']){$hLabel=$h['label'];break;}}}
            ?>
            <div class="record-item">
              <span class="record-date"><?= $rec['date'] ?></span>
              <?php if($isHol): ?>
                <span class="att-status-badge asb-holiday">Holiday</span>
                <span class="holiday-badge-inline">🏖 <?= htmlspecialchars($hLabel) ?></span>
              <?php else: ?>
                <span class="att-status-badge <?= $rdp ?>"><?= $rdl ?></span>
                <?php if($canEdit): ?>
                <div class="edit-att-status">
                  <?php foreach([['present','full','✓ Present','sel-present'],['present','half','½ Half','sel-half'],['absent','full','✗ Absent','sel-absent']] as $opt): ?>
                  <form method="POST" action="attendance.php" style="display:inline">
                    <input type="hidden" name="action" value="edit_attendance">
                    <input type="hidden" name="entity_id" value="<?= $viewEmpId ?>">
                    <input type="hidden" name="entity_type" value="employee">
                    <input type="hidden" name="edit_date" value="<?= $rec['date'] ?>">
                    <input type="hidden" name="new_status" value="<?= $opt[0] ?>">
                    <input type="hidden" name="new_leave" value="<?= $opt[1] ?>">
                    <input type="hidden" name="back_url" value="attendance.php?view_emp=<?= $viewEmpId ?>">
                    <button type="submit" class="eas-btn <?= ($rs===$opt[0]&&$rl===$opt[1])?$opt[3]:'' ?>"><?= $opt[2] ?></button>
                  </form>
                  <?php endforeach; ?>
                </div>
                <?php else: ?><span class="lock-badge">🔒 Locked</span><?php endif; ?>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>
  </div>

<?php elseif ($mode === 'holidays'): ?>
  <!-- ══ HOLIDAY MANAGEMENT PAGE ══ -->
  <?php if ($flashMsg): ?><div class="upper-panel" style="padding-bottom:0;border-bottom:none;"><div class="flash <?= $flashErr?'er':'ok' ?>"><svg viewBox="0 0 24 24"><?= $flashErr?'<path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/>':'<path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/>' ?></svg><?= htmlspecialchars($flashMsg) ?></div></div><?php endif; ?>
  <div class="upper-panel">
    <div class="page-row">
      <div><div class="page-title">🏖 Holidays &amp; Off Days</div><div class="page-sub">Specific classes ya employee types ko exclude bhi kar sakte hain</div></div>
      <a href="attendance.php" class="btn btn-outline"><svg viewBox="0 0 24 24"><path d="M20 11H7.83l5.59-5.59L12 4l-8 8 8 8 1.41-1.41L7.83 13H20v-2z"/></svg>Back</a>
    </div>
  </div>
  <div class="holiday-page">
    <div class="holiday-layout">
      <!-- Holiday List -->
      <div class="holiday-list-card">
        <div class="holiday-list-head">
          <span class="hlh-title">All Holidays / Off Days</span>
          <span class="hlh-count"><?= count($allHolidays) ?> total</span>
        </div>
        <div class="holiday-items">
          <?php if (empty($allHolidays)): ?>
          <div class="empty-holiday">
            <svg viewBox="0 0 24 24"><path d="M19 3h-1V1h-2v2H8V1H6v2H5c-1.11 0-1.99.9-1.99 2L3 19c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm0 16H5V8h14v11zM7 10h5v5H7z"/></svg>
            <p style="font-size:12.5px;font-weight:700;color:var(--text-3);">Koi holiday add nahi ki</p>
          </div>
          <?php else:
            $lastMonth='';
            foreach ($allHolidays as $h):
              $hMonth=date('F Y',strtotime($h['date']));
              if ($hMonth!==$lastMonth): $lastMonth=$hMonth; ?>
              <div class="hi-month-header"><?= $hMonth ?></div>
              <?php endif;
              $isPast=$h['date']<$today; $isToday=$h['date']===$today;
              $appClass=$h['applies_to']==='both'?'hia-both':($h['applies_to']==='student'?'hia-student':'hia-employee');
              $appLabel=$h['applies_to']==='both'?'Both':($h['applies_to']==='student'?'Students':'Employees');
              $exClasses=array_filter(array_map('trim',explode(',',$h['exclude_classes']??'')));
              $exEmps=array_filter(array_map('trim',explode(',',$h['exclude_emp_types']??'')));
            ?>
            <div class="holiday-item">
              <span class="hi-date <?= $isToday?'today-h':($isPast?'past-h':'') ?>"><?= $h['date'] ?><?= $isToday?' 🔴':'' ?></span>
              <div class="hi-body">
                <div class="hi-label"><?= htmlspecialchars($h['label']) ?></div>
                <?php if (!empty($exClasses) || !empty($exEmps)): ?>
                <div class="hi-excl-row">
                  <?php foreach ($exClasses as $ec): ?><span class="hi-excl-tag het-class">🚫 Class <?= htmlspecialchars($ec) ?></span><?php endforeach; ?>
                  <?php foreach ($exEmps as $ee): ?><span class="hi-excl-tag het-emp">🚫 <?= htmlspecialchars($ee) ?></span><?php endforeach; ?>
                </div>
                <?php endif; ?>
              </div>
              <span class="hi-applies <?= $appClass ?>"><?= $appLabel ?></span>
              <form method="POST" action="attendance.php" style="display:inline" onsubmit="return confirm('<?= htmlspecialchars($h['date']) ?> delete karein?')">
                <input type="hidden" name="action" value="delete_holiday">
                <input type="hidden" name="holiday_id" value="<?= $h['id'] ?>">
                <button type="submit" class="hi-del-btn"><svg viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg></button>
              </form>
            </div>
          <?php endforeach; endif; ?>
        </div>
      </div>

      <!-- Add Holiday Form -->
      <div class="holiday-add-card">
        <div class="holiday-add-head">
          <svg viewBox="0 0 24 24"><path d="M19 3h-1V1h-2v2H8V1H6v2H5c-1.11 0-1.99.9-1.99 2L3 19c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm0 16H5V8h14v11zM7 10h5v5H7z"/></svg>
          <h3>Nayi Holiday / Off Day</h3>
        </div>
        <div class="holiday-add-body">
          <div class="holiday-info-box">
            <svg viewBox="0 0 24 24" style="vertical-align:middle;width:14px;height:14px;fill:var(--indigo);"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg>
            Holiday add karne ke baad jo <strong>exclude</strong> ki gayi classes/types ko woh din <strong>school day count hoga</strong> — baaki sab ke liye holiday rahegi.
          </div>
          <div style="margin-bottom:12px;">
            <div style="font-size:10.5px;font-weight:800;text-transform:uppercase;letter-spacing:.5px;color:var(--text-3);margin-bottom:6px;">Quick Presets:</div>
            <div class="preset-row">
              <button type="button" class="preset-btn" onclick="setPreset('Eid ul Fitr')">🌙 Eid ul Fitr</button>
              <button type="button" class="preset-btn" onclick="setPreset('Eid ul Adha')">🐑 Eid ul Adha</button>
              <button type="button" class="preset-btn" onclick="setPreset('Independence Day')">🇵🇰 14 August</button>
              <button type="button" class="preset-btn" onclick="setPreset('Winter Break')">❄ Winter Break</button>
              <button type="button" class="preset-btn" onclick="setPreset('Summer Break')">☀ Summer Break</button>
              <button type="button" class="preset-btn" onclick="setPreset('Rabi ul Awwal')">☪ Rabi ul Awwal</button>
              <button type="button" class="preset-btn" onclick="setPreset('Public Holiday')">📅 Public Holiday</button>
              <button type="button" class="preset-btn" onclick="setPreset('School Off')">🔒 School Off</button>
              <button type="button" class="preset-btn" onclick="setPreset('Test Day')">📝 Test Day</button>
            </div>
          </div>
          <form method="POST" action="attendance.php" id="addHolidayForm">
            <input type="hidden" name="action" value="add_holiday">
            <div class="mf">
              <label>From Date *</label>
              <input type="date" name="holiday_from" id="holidayFromInput" value="<?= $today ?>" required oninput="syncHolidayRange()">
            </div>
            <div class="mf">
              <label>To Date *</label>
              <input type="date" name="holiday_to" id="holidayToInput" value="<?= $today ?>" required oninput="syncHolidayRange()">
            </div>
            <div class="mf">
              <label>Label / Naam *</label>
              <input type="text" name="holiday_label" id="holidayLabelInput" placeholder="e.g. Eid ul Fitr, Winter Break" maxlength="100" required>
            </div>
            <div class="mf">
              <label>Kis ke liye?</label>
              <select name="holiday_applies" id="holidayAppliesSelect" onchange="updateExclPanels()">
                <option value="both">Students + Employees (dono)</option>
                <option value="student">Sirf Students</option>
                <option value="employee">Sirf Employees</option>
              </select>
            </div>

            <!-- ── Student Class Exclusions ── -->
            <div class="excl-section" id="exclClassesPanel">
              <div class="excl-section-title">
                <svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 18c-4.41 0-8-3.59-8-8s3.59-8 8-8 8 3.59 8 8-3.59 8-8 8zm-1-13h2v6h-2zm0 8h2v2h-2z"/></svg>
                Kin classes ko CHUTTI NAHI? (Exclude)
              </div>
              <div class="excl-grid" id="exclClassGrid">
                <?php foreach ($allClasses as $cls): ?>
                <label class="excl-chip-label" id="lbl_cls_<?= md5($cls) ?>">
                  <input type="checkbox" name="exclude_classes[]" value="<?= htmlspecialchars($cls) ?>" onchange="toggleChip(this,'lbl_cls_<?= md5($cls) ?>')">
                  <?= htmlspecialchars($cls) ?>
                </label>
                <?php endforeach; ?>
              </div>
              <div class="excl-note">⚠ Checked classes ke liye yeh din school day count hoga, holiday nahi.</div>
            </div>

            <!-- ── Employee Type Exclusions ── -->
            <div class="excl-section" id="exclEmpPanel">
              <div class="excl-section-title">
                <svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 18c-4.41 0-8-3.59-8-8s3.59-8 8-8 8 3.59 8 8-3.59 8-8 8zm-1-13h2v6h-2zm0 8h2v2h-2z"/></svg>
                Kin employees ko CHUTTI NAHI? (Exclude)
              </div>
              <div class="excl-grid" id="exclEmpGrid">
                <?php foreach ($empTypes as $et): ?>
                <label class="excl-chip-label" id="lbl_emp_<?= md5($et) ?>">
                  <input type="checkbox" name="exclude_emp_types[]" value="<?= htmlspecialchars($et) ?>" onchange="toggleChip(this,'lbl_emp_<?= md5($et) ?>')">
                  <?= htmlspecialchars($et) ?>
                </label>
                <?php endforeach; ?>
              </div>
              <div class="excl-note">⚠ e.g. Guards ko check karen — unki attendance normal count hogi.</div>
            </div>

            <button type="submit" class="btn btn-indigo" style="width:100%;justify-content:center;margin-top:4px;">
              <svg viewBox="0 0 24 24" fill="#fff"><path d="M19 3h-1V1h-2v2H8V1H6v2H5c-1.11 0-1.99.9-1.99 2L3 19c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-7 3c1.93 0 3.5 1.57 3.5 3.5S13.93 13 12 13s-3.5-1.57-3.5-3.5S10.07 6 12 6zm7 13H5v-.23c0-.62.28-1.2.76-1.58C7.47 15.82 9.64 15 12 15s4.53.82 6.24 2.19c.48.38.76.97.76 1.58V19z"/></svg>
              Holiday Save Karein
            </button>
          </form>

          <?php if (!empty($thisMonthHolidayList)): ?>
          <div style="margin-top:18px;padding-top:16px;border-top:1px solid var(--border);">
            <div style="font-size:10.5px;font-weight:800;text-transform:uppercase;letter-spacing:.5px;color:var(--text-3);margin-bottom:8px;"><?= date('F Y') ?> (<?= count($thisMonthHolidayList) ?>)</div>
            <?php foreach($thisMonthHolidayList as $th): ?>
            <div style="display:flex;align-items:center;gap:8px;padding:6px 0;border-bottom:1px solid var(--border-dim);">
              <span style="font-family:var(--font-mono);font-size:11px;font-weight:700;color:var(--indigo);min-width:90px;"><?= $th['date'] ?></span>
              <span style="font-size:12px;font-weight:600;color:var(--text);flex:1;"><?= htmlspecialchars($th['label']) ?></span>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

<?php else: ?>
  <!-- ══ MAIN LIST PAGES ══ -->
  <div class="upper-panel">
    <?php if ($flashMsg): ?><div class="flash <?= $flashErr?'er':'ok' ?>"><svg viewBox="0 0 24 24"><?= $flashErr?'<path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/>':'<path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/>' ?></svg><?= htmlspecialchars($flashMsg) ?></div><?php endif; ?>
    <div class="page-row">
      <div><div class="page-title">Attendance</div><div class="page-sub">Mark ya check karein — students &amp; employees</div></div>
      <?php if ($mode): ?><a href="attendance.php" class="btn btn-outline"><svg viewBox="0 0 24 24"><path d="M20 11H7.83l5.59-5.59L12 4l-8 8 8 8 1.41-1.41L7.83 13H20v-2z"/></svg>Back</a><?php endif; ?>
    </div>

    <?php if ($todayIsHoliday && !$mode): ?>
    <div class="holiday-day-banner">
      <svg viewBox="0 0 24 24"><path d="M19 3h-1V1h-2v2H8V1H6v2H5c-1.11 0-1.99.9-1.99 2L3 19c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm0 16H5V8h14v11zM7 10h5v5H7z"/></svg>
      <strong>Aaj (<?= $today ?>) holiday hai: <?= htmlspecialchars($todayHolidayLabel) ?></strong> — Applicable entities ke liye percentage mein count nahi hogi.
    </div>
    <?php endif; ?>

    <?php if (!$mode): ?>
    <div class="mode-selector">
      <a href="attendance.php?mode=students" class="mode-card">
        <div class="mode-card-icon mc-blue"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg></div>
        <div class="mode-card-title">Students</div><div class="mode-card-sub">Class-wise attendance mark ya check karein</div>
      </a>
      <a href="attendance.php?mode=employees" class="mode-card">
        <div class="mode-card-icon mc-teal"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg></div>
        <div class="mode-card-title">Employees</div><div class="mode-card-sub">Employee type wise monthly attendance</div>
      </a>
      <a href="attendance.php?mode=holidays" class="mode-card mc-holiday-card">
        <div class="mode-card-icon mc-indigo"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M19 3h-1V1h-2v2H8V1H6v2H5c-1.11 0-1.99.9-1.99 2L3 19c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm0 16H5V8h14v11zM7 10h5v5H7z"/></svg></div>
        <div class="mode-card-title">Holidays / Off Days</div>
        <div class="mode-card-sub">Class/employee-type exclusions ke saath manage karein</div>
        <?php if (!empty($allHolidays)): ?><span class="mc-badge mc-badge-indigo"><?= count($allHolidays) ?> holidays set</span><?php endif; ?>
        <?php if (!empty($upcomingHolidays)): ?><div style="font-size:10.5px;color:var(--indigo);margin-top:4px;font-weight:600;">Agla: <?= htmlspecialchars($upcomingHolidays[0]['label']) ?> (<?= $upcomingHolidays[0]['date'] ?>)</div><?php endif; ?>
      </a>
    </div>
    <div style="font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.9px;color:var(--text-3);margin-bottom:10px;">Low Attendance Alerts</div>
    <div class="alert-grid">
      <div class="alert-box">
        <div class="alert-head">
          <div class="alert-head-left"><div class="alert-icon ai-red"><svg viewBox="0 0 24 24"><path d="M12 2L1 21h22L12 2zm0 3.5L20.5 19h-17L12 5.5zM11 10v4h2v-4h-2zm0 6v2h2v-2h-2z"/></svg></div><div><div class="alert-title">Students &lt;75%</div><div class="alert-sub">Per-class holidays excluded</div></div></div>
          <span class="ab-badge ab-red"><?= count($lowAttStudents) ?></span>
        </div>
        <div class="alert-list">
          <?php if (empty($lowAttStudents)): ?><div class="empty-alert">🎉 Sab students 75%+ hain!</div>
          <?php else: foreach($lowAttStudents as $s):
            $phone=preg_replace('/[^0-9]/','',$s['contact']??'');
            if(strlen($phone)===11&&$phone[0]==='0') $phone='92'.substr($phone,1);
            $msg=urlencode("Assalam o Alaikum,\n\n*{$s['name']}* (Class {$s['class_name']}) ki attendance sirf ".number_format($s['att_pct'],1)."% hai.\n\nSOFTWITT School");
            $waLink=$phone?"https://wa.me/{$phone}?text={$msg}":'';
          ?>
          <div class="alert-row">
            <div class="alert-ava ava-r"><?= strtoupper(mb_substr($s['name'],0,1)) ?></div>
            <div class="alert-info"><div class="alert-name"><?= htmlspecialchars($s['name']) ?></div><div class="alert-meta"><?= htmlspecialchars($s['class_name']) ?><?= $s['section_name']?' ('.$s['section_name'].')':'' ?> · P:<?= $s['att_present'] ?> A:<?= $s['att_absent'] ?></div></div>
            <span class="pct-pill pp-red"><?= fmt_pct($s['att_pct']) ?></span>
            <?php if($waLink): ?><a href="<?= $waLink ?>" target="_blank" class="wa-btn"><svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg></a>
            <?php else: ?><div class="wa-btn no-wa" style="pointer-events:none"><svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg></div><?php endif; ?>
          </div>
          <?php endforeach; endif; ?>
        </div>
      </div>
      <div class="alert-box">
        <div class="alert-head">
          <div class="alert-head-left"><div class="alert-icon ai-amber"><svg viewBox="0 0 24 24"><path d="M12 2L1 21h22L12 2zm0 3.5L20.5 19h-17L12 5.5zM11 10v4h2v-4h-2zm0 6v2h2v-2h-2z"/></svg></div><div><div class="alert-title">Employees &lt;85%</div><div class="alert-sub"><?= date('F Y') ?> · per-type holidays excluded</div></div></div>
          <span class="ab-badge ab-amber"><?= count($lowAttEmps) ?></span>
        </div>
        <div class="alert-list">
          <?php if (empty($lowAttEmps)): ?><div class="empty-alert">🎉 Sab employees 85%+ hain!</div>
          <?php else: foreach($lowAttEmps as $e):
            $phone=preg_replace('/[^0-9]/','',$e['phone']??'');
            if(strlen($phone)===11&&$phone[0]==='0') $phone='92'.substr($phone,1);
            $msg=urlencode("Assalam o Alaikum {$e['name']},\n\nAapki attendance ".number_format($e['att_pct'],1)."% hai jo 85% se kam hai.\nSOFTWITT School");
            $waLink=$phone?"https://wa.me/{$phone}?text={$msg}":'';
          ?>
          <div class="alert-row">
            <div class="alert-ava ava-a"><?= strtoupper(mb_substr($e['name'],0,1)) ?></div>
            <div class="alert-info"><div class="alert-name"><?= htmlspecialchars($e['name']) ?></div><div class="alert-meta"><?= htmlspecialchars($e['emp_type']) ?> · P:<?= $e['att_present'] ?> A:<?= $e['att_absent'] ?></div></div>
            <span class="pct-pill pp-amber"><?= fmt_pct($e['att_pct']) ?></span>
            <?php if($waLink): ?><a href="<?= $waLink ?>" target="_blank" class="wa-btn"><svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg></a>
            <?php else: ?><div class="wa-btn no-wa" style="pointer-events:none"><svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg></div><?php endif; ?>
          </div>
          <?php endforeach; endif; ?>
        </div>
      </div>
    </div>

    <?php elseif ($mode==='students'): ?>
    <div class="class-pills-row"><div class="class-pills">
      <?php foreach ($classRows as $cr): ?><a href="attendance.php?mode=students&class=<?= urlencode($cr['name']) ?>" class="cpill <?= $activeClass===$cr['name']?'active':'' ?>"><?= htmlspecialchars($cr['name']) ?></a><?php endforeach; ?>
      <?php if ($activeClass): ?><a href="attendance.php?mode=students" class="cpill cpill-clear">&times; Clear</a><?php endif; ?>
    </div></div>
    <?php if ($activeClass && count($activeSections)>0): ?>
    <div class="sec-row">
      <span class="sec-lbl">Section:</span>
      <a href="attendance.php?mode=students&class=<?= urlencode($activeClass) ?>" class="spill <?= $activeSection===''?'active':'' ?>">All</a>
      <?php foreach ($activeSections as $sec): ?><a href="attendance.php?mode=students&class=<?= urlencode($activeClass) ?>&section=<?= urlencode($sec) ?>" class="spill <?= $activeSection===$sec?'active':'' ?>"><?= htmlspecialchars($sec) ?></a><?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($activeClass && $todayAlreadyMarked): ?>
    <div class="already-marked-bar"><svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg><strong><?= htmlspecialchars($activeClass) ?></strong> ki aaj (<?= $today ?>) ki attendance pehle hi mark ho chuki hai.</div>
    <?php elseif ($activeClass && $todayIsHolidayForContext): ?>
    <div class="holiday-day-banner"><svg viewBox="0 0 24 24"><path d="M19 3h-1V1h-2v2H8V1H6v2H5c-1.11 0-1.99.9-1.99 2L3 19c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm0 16H5V8h14v11zM7 10h5v5H7z"/></svg>Aaj <strong><?= htmlspecialchars($todayHolidayLabelForContext) ?></strong> hai — <?= htmlspecialchars($activeClass) ?> ke liye aaj holiday hai.</div>
    <?php elseif ($activeClass && $todayIsHoliday && !$todayIsHolidayForContext): ?>
    <div class="excl-banner"><svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg><strong><?= htmlspecialchars($activeClass) ?></strong> ko aaj ki holiday se exclude kiya gaya hai — aap attendance mark kar sakte hain.</div>
    <?php endif; ?>

    <?php elseif ($mode==='employees'): ?>
    <div class="class-pills-row"><div class="class-pills">
      <a href="attendance.php?mode=employees" class="cpill <?= $activeEmpType===''?'active':'' ?>">All</a>
      <?php foreach ($empTypes as $et): ?><a href="attendance.php?mode=employees&emptype=<?= urlencode($et) ?>" class="cpill <?= $activeEmpType===$et?'active':'' ?>"><?= htmlspecialchars($et) ?></a><?php endforeach; ?>
    </div></div>
    <?php if ($todayAlreadyMarked): ?>
    <div class="already-marked-bar"><svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg><strong><?= $activeEmpType?:date('F Y').' tamam' ?></strong> employees ki aaj (<?= $today ?>) ki attendance pehle hi mark ho chuki hai.</div>
    <?php elseif ($todayIsHolidayForContext): ?>
    <div class="holiday-day-banner"><svg viewBox="0 0 24 24"><path d="M19 3h-1V1h-2v2H8V1H6v2H5c-1.11 0-1.99.9-1.99 2L3 19c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm0 16H5V8h14v11zM7 10h5v5H7z"/></svg>Aaj <strong><?= htmlspecialchars($todayHolidayLabelForContext) ?></strong> hai<?= $activeEmpType?' — '.$activeEmpType.' ke liye holiday hai':'' ?>.</div>
    <?php elseif ($activeEmpType && $todayIsHoliday && !$todayIsHolidayForContext): ?>
    <div class="excl-banner"><svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg><strong><?= htmlspecialchars($activeEmpType) ?></strong> ko aaj ki holiday se exclude kiya gaya hai — attendance mark kar sakte hain.</div>
    <?php endif; ?>
    <?php endif; ?>
  </div>

  <div class="scroll-zone" style="<?= !$mode?'padding-top:10px;':'' ?>">
    <?php if ($mode==='students' && $activeClass && !empty($classStudents)): ?>
    <?php
    $markedDatesForClass=$conn->prepare("SELECT DISTINCT date FROM attendance WHERE entity_type='student' AND class_name=? ORDER BY date DESC LIMIT 10");
    $markedDatesForClass->execute([$activeClass]);
    $markedDatesList=$markedDatesForClass->fetchAll(PDO::FETCH_COLUMN);
    ?>
    <div class="count-bar">
      <div class="count-left"><b><?= htmlspecialchars($activeClass) ?></b><?= $activeSection?' &rsaquo; <b>'.htmlspecialchars($activeSection).'</b>':'' ?> — <b id="visCount"><?= count($classStudents) ?></b> students</div>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <div class="inline-search"><svg viewBox="0 0 24 24"><path d="M15.5 14h-.79l-.28-.27A6.471 6.471 0 0016 9.5 6.5 6.5 0 109.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg><input type="text" id="inlineSearch" placeholder="Search naam..." autocomplete="off"></div>
        <button class="btn-clear-att" onclick="openModal('clearStudentAttModal')"><svg viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>Clear Record</button>
        <?php if ($todayAlreadyMarked || $todayIsHolidayForContext): ?>
        <button class="btn btn-disabled"><svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg><?= $todayIsHolidayForContext?'Holiday':'Already Marked' ?></button>
        <?php else: ?>
        <button class="btn btn-primary" onclick="openModal('markAttModal')"><svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg>Mark Attendance</button>
        <?php endif; ?>
      </div>
    </div>
    <div class="table-wrap"><table>
      <thead><tr><th>Roll #</th><th>Name</th><th>Section</th><th>Contact</th><th>Present</th><th>Absent</th><th>Half</th><th>Att %</th><th>Actions</th></tr></thead>
      <tbody id="stBody">
        <?php foreach ($classStudents as $cs):
          $pc=$cs['att_pct']>=75?'pct-good':($cs['att_pct']>=60?'pct-warn':'pct-bad');
          $bc=$cs['att_pct']>=75?'bar-good':($cs['att_pct']>=60?'bar-warn':'bar-bad');
          $phone=preg_replace('/[^0-9]/','',$cs['contact']??'');
          if(strlen($phone)===11&&$phone[0]==='0') $phone='92'.substr($phone,1);
          $msg=urlencode("Assalam o Alaikum,\n\n*{$cs['name']}* (Class {$cs['class_name']}) ki attendance ".number_format($cs['att_pct'],1)."% hai.\nSOFTWITT School");
          $waLink=$phone?"https://wa.me/{$phone}?text={$msg}":'';
        ?>
        <tr data-n="<?= strtolower(htmlspecialchars($cs['name'])) ?>">
          <td><span class="roll-b"><?= intval($cs['roll_no']) ?></span></td>
          <td class="td-name"><?= htmlspecialchars($cs['name']) ?></td>
          <td><?= $cs['section_name']?'<span class="sec-b">'.htmlspecialchars($cs['section_name']).'</span>':'—' ?></td>
          <td><?= htmlspecialchars($cs['contact']??'—') ?></td>
          <td style="color:var(--green);font-weight:700;"><?= $cs['att_present'] ?></td>
          <td style="color:var(--red);font-weight:700;"><?= $cs['att_absent'] ?></td>
          <td style="color:var(--amber);font-weight:700;"><?= $cs['att_half'] ?></td>
          <td><div class="att-bar-wrap"><div class="att-bar"><div class="att-bar-fill <?= $bc ?>" style="width:<?= min(100,$cs['att_pct']) ?>%"></div></div><span class="pct-txt <?= $pc ?>"><?= fmt_pct($cs['att_pct']) ?></span></div></td>
          <td><div class="act-btns">
            <a href="attendance.php?view_student=<?= $cs['id'] ?>" class="abt abt-detail"><svg viewBox="0 0 24 24"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8a3 3 0 100 6 3 3 0 000-6z"/></svg>Detail</a>
            <?php if($waLink): ?><a href="<?= $waLink ?>" target="_blank" class="abt abt-wa"><svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg>WA</a><?php endif; ?>
          </div></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>

    <?php elseif ($mode==='employees' && !empty($typeEmps)): ?>
    <?php
    if($activeEmpType){$mEDQ=$conn->prepare("SELECT DISTINCT a.date FROM attendance a JOIN employees e ON e.id=a.employee_id WHERE a.entity_type='employee' AND e.emp_type=? ORDER BY a.date DESC LIMIT 10");$mEDQ->execute([$activeEmpType]);}
    else{$mEDQ=$conn->query("SELECT DISTINCT date FROM attendance WHERE entity_type='employee' ORDER BY date DESC LIMIT 10");}
    $markedEmpDatesList=$mEDQ->fetchAll(PDO::FETCH_COLUMN);
    ?>
    <div class="count-bar">
      <div class="count-left"><?= $activeEmpType?'<b>'.htmlspecialchars($activeEmpType).'</b>':'All Employees' ?> — <b><?= count($typeEmps) ?></b> &nbsp;·&nbsp; <span style="font-size:11px;color:var(--text-3);"><?= date('F Y') ?></span></div>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <button class="btn-clear-att" onclick="openModal('clearEmpAttModal')"><svg viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>Clear Record</button>
        <?php if($todayAlreadyMarked||$todayIsHolidayForContext): ?>
        <button class="btn btn-disabled"><svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg><?= $todayIsHolidayForContext?'Holiday':'Already Marked' ?></button>
        <?php else: ?>
        <button class="btn btn-primary" onclick="openModal('markEmpAttModal')"><svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg>Mark Attendance</button>
        <?php endif; ?>
      </div>
    </div>
    <div class="table-wrap"><table>
      <thead><tr><th>Emp #</th><th>Name</th><th>Type</th><th>Contact</th><th>Present</th><th>Absent</th><th>Half</th><th>Att % (<?= date('M') ?>)</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach($typeEmps as $te):
          $ep=$te['att_pct']>=85?'pct-good':($te['att_pct']>=70?'pct-warn':'pct-bad');
          $eb=$te['att_pct']>=85?'bar-good':($te['att_pct']>=70?'bar-warn':'bar-bad');
          $ephone=preg_replace('/[^0-9]/','',$te['phone']??'');
          if(strlen($ephone)===11&&$ephone[0]==='0') $ephone='92'.substr($ephone,1);
          $emsg=urlencode("Assalam o Alaikum {$te['name']},\n\nAapki attendance ".number_format($te['att_pct'],1)."% hai.\nSOFTWITT School");
          $ewaLink=$ephone?"https://wa.me/{$ephone}?text={$emsg}":'';
        ?>
        <tr>
          <td><span class="reg-b"><?= intval($te['reg_no']) ?></span></td>
          <td class="td-name"><?= htmlspecialchars($te['name']) ?></td>
          <td><?= htmlspecialchars($te['emp_type']) ?></td>
          <td><?= htmlspecialchars($te['phone']??'—') ?></td>
          <td style="color:var(--green);font-weight:700;"><?= $te['att_present'] ?></td>
          <td style="color:var(--red);font-weight:700;"><?= $te['att_absent'] ?></td>
          <td style="color:var(--amber);font-weight:700;"><?= $te['att_half'] ?></td>
          <td><div class="att-bar-wrap"><div class="att-bar"><div class="att-bar-fill <?= $eb ?>" style="width:<?= min(100,$te['att_pct']) ?>%"></div></div><span class="pct-txt <?= $ep ?>"><?= fmt_pct($te['att_pct']) ?></span></div></td>
          <td><div class="act-btns">
            <a href="attendance.php?view_emp=<?= $te['id'] ?>" class="abt abt-detail"><svg viewBox="0 0 24 24"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8a3 3 0 100 6 3 3 0 000-6z"/></svg>Detail</a>
            <?php if($ewaLink): ?><a href="<?= $ewaLink ?>" target="_blank" class="abt abt-wa"><svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg>WA</a><?php endif; ?>
          </div></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>

    <?php elseif ($mode && $mode !== 'holidays'): ?>
    <div class="table-wrap" style="border-radius:var(--radius);display:flex;align-items:center;justify-content:center;padding:60px;flex-direction:column;gap:10px;color:var(--text-3);">
      <svg width="40" height="40" viewBox="0 0 24 24" fill="none"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z" fill="var(--border)"/></svg>
      <p style="font-size:13px;font-weight:600;"><?= $mode==='students'?'Upar se class select karein':'Employee type select karein ya sab dekhein' ?></p>
    </div>
    <?php endif; ?>
  </div>
<?php endif; ?>
</div>

<!-- ══ MARK STUDENT ATTENDANCE MODAL ══ -->
<div class="modal-overlay" id="markAttModal">
  <div class="modal-box">
    <div class="modal-head">
      <h3>✓ Mark Attendance — <?= htmlspecialchars($activeClass) ?><?= $activeSection?' ('.$activeSection.')':'' ?></h3>
      <button class="modal-close" onclick="closeModal('markAttModal')">✕</button>
    </div>
    <div class="modal-body">
      <form method="POST" action="attendance.php" id="markAttForm">
        <input type="hidden" name="action" value="mark_student_attendance">
        <input type="hidden" name="class_name" value="<?= htmlspecialchars($activeClass) ?>">
        <input type="hidden" name="section_name" value="<?= htmlspecialchars($activeSection) ?>">
        <input type="hidden" name="back_url" value="<?= htmlspecialchars($backUrl) ?>">
        <div class="mf" style="margin-bottom:16px;">
          <label>Attendance Date</label>
          <input type="date" name="att_date" id="attDateInput" value="<?= $today ?>" max="<?= $today ?>" required oninput="checkHolidayDate(this.value,'attDateWarn','student','<?= htmlspecialchars($activeClass) ?>')">
          <div id="attDateWarn" style="display:none;font-size:11px;font-weight:700;color:var(--indigo);margin-top:4px;padding:5px 10px;background:var(--indigo-dim);border-radius:5px;"></div>
        </div>
        <div class="roll-ref-toggle" id="rollRefToggle" onclick="toggleRollRef()">
          <svg viewBox="0 0 24 24"><path d="M7 10l5 5 5-5z"/></svg>
          Roll number list dekhein (<?= count($classRollList) ?> students)
        </div>
        <div class="roll-ref-table" id="rollRefTable">
          <div class="roll-ref-head" style="display:grid;grid-template-columns:60px 1fr auto;gap:8px;padding:6px 12px;"><span>Roll#</span><span>Name</span><span>Section</span></div>
          <?php foreach($classRollList as $rl): ?>
          <div class="roll-ref-row">
            <span style="font-family:var(--font-mono);font-size:11px;font-weight:700;color:var(--blue)"><?= intval($rl['roll_no']) ?></span>
            <span style="font-size:12px;font-weight:600;color:var(--text)"><?= htmlspecialchars($rl['name']) ?></span>
            <span style="font-size:11px;color:var(--text-3)"><?= htmlspecialchars($rl['section_name']??'—') ?></span>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="roll-input-section absent-section">
          <div class="roll-section-title rct-absent"><svg viewBox="0 0 24 24"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>Absent Students</div>
          <div class="roll-hint">Comma ya space se alag karein — e.g. 3, 7, 12</div>
          <textarea name="absent_rolls" id="absentRolls" placeholder="e.g. 3, 7, 12" oninput="updateRollPreview()" rows="2" style="font-family:var(--font-mono);font-size:13px;"></textarea>
          <div class="roll-chip-wrap" id="absentChips"></div>
        </div>
        <div class="roll-input-section half-section" style="margin-top:10px;">
          <div class="roll-section-title rct-half"><svg viewBox="0 0 24 24"><path d="M11 7h2v2h-2zm0 4h2v6h-2zm1-9C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 18c-4.41 0-8-3.59-8-8s3.59-8 8-8 8 3.59 8 8-3.59 8-8 8z"/></svg>Half Leave</div>
          <div class="roll-hint">Jo absent mein hain unhe yahan mat likhein</div>
          <textarea name="half_rolls" id="halfRolls" placeholder="e.g. 2, 9" oninput="updateRollPreview()" rows="2" style="font-family:var(--font-mono);font-size:13px;"></textarea>
          <div class="roll-chip-wrap" id="halfChips"></div>
        </div>
        <div class="att-summary-bar" style="margin-top:14px;">
          <div class="att-sum-card asc-p"><div class="n" id="s_pCount"><?= count($classRollList) ?></div><div class="l">Present</div></div>
          <div class="att-sum-card asc-a"><div class="n" id="s_aCount">0</div><div class="l">Absent</div></div>
          <div class="att-sum-card asc-h"><div class="n" id="s_hCount">0</div><div class="l">Half</div></div>
        </div>
      </form>
    </div>
    <div class="modal-foot">
      <button type="button" class="btn btn-outline" onclick="closeModal('markAttModal')">Cancel</button>
      <button type="button" class="btn btn-green" onclick="document.getElementById('markAttForm').submit()"><svg viewBox="0 0 24 24" style="fill:#fff"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg>Save Attendance</button>
    </div>
  </div>
</div>

<!-- ══ MARK EMPLOYEE ATTENDANCE MODAL ══ -->
<div class="modal-overlay" id="markEmpAttModal">
  <div class="modal-box">
    <div class="modal-head">
      <h3>✓ Mark Employee Attendance<?= $activeEmpType?' — '.htmlspecialchars($activeEmpType):'' ?></h3>
      <button class="modal-close" onclick="closeModal('markEmpAttModal')">✕</button>
    </div>
    <div class="modal-body">
      <form method="POST" action="attendance.php" id="markEmpAttForm">
        <input type="hidden" name="action" value="mark_emp_attendance">
        <input type="hidden" name="emp_type" value="<?= htmlspecialchars($activeEmpType) ?>">
        <input type="hidden" name="back_url" value="<?= htmlspecialchars($backUrl) ?>">
        <div class="mf" style="margin-bottom:16px;">
          <label>Attendance Date</label>
          <input type="date" name="att_date" value="<?= $today ?>" max="<?= $today ?>" required oninput="checkHolidayDate(this.value,'empDateWarn','employee','<?= htmlspecialchars($activeEmpType) ?>')">
          <div id="empDateWarn" style="display:none;font-size:11px;font-weight:700;color:var(--indigo);margin-top:4px;padding:5px 10px;background:var(--indigo-dim);border-radius:5px;"></div>
        </div>
        <div class="roll-ref-toggle" id="empRefToggle" onclick="toggleEmpRef()">
          <svg viewBox="0 0 24 24"><path d="M7 10l5 5 5-5z"/></svg>
          Employee list dekhein (<?= count($empRegList) ?> employees)
        </div>
        <div class="roll-ref-table" id="empRefTable">
          <div class="roll-ref-head" style="display:grid;grid-template-columns:60px 1fr auto;gap:8px;padding:6px 12px;"><span>Emp#</span><span>Name</span><span>Type</span></div>
          <?php foreach($empRegList as $er): ?>
          <div class="roll-ref-row">
            <span style="font-family:var(--font-mono);font-size:11px;font-weight:700;color:var(--teal)"><?= intval($er['reg_no']) ?></span>
            <span style="font-size:12px;font-weight:600;color:var(--text)"><?= htmlspecialchars($er['name']) ?></span>
            <span style="font-size:11px;color:var(--text-3)"><?= htmlspecialchars($er['emp_type']) ?></span>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="roll-input-section absent-section">
          <div class="roll-section-title rct-absent"><svg viewBox="0 0 24 24"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>Absent Employees</div>
          <textarea name="absent_regnos" id="absentEmpRegs" placeholder="e.g. 2, 5, 8" oninput="updateEmpPreview()" rows="2" style="font-family:var(--font-mono);font-size:13px;"></textarea>
          <div class="roll-chip-wrap" id="absentEmpChips"></div>
        </div>
        <div class="roll-input-section half-section" style="margin-top:10px;">
          <div class="roll-section-title rct-half"><svg viewBox="0 0 24 24"><path d="M11 7h2v2h-2zm0 4h2v6h-2zm1-9C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 18c-4.41 0-8-3.59-8-8s3.59-8 8-8 8 3.59 8 8-3.59 8-8 8z"/></svg>Half Leave</div>
          <textarea name="half_regnos" id="halfEmpRegs" placeholder="e.g. 3" oninput="updateEmpPreview()" rows="2" style="font-family:var(--font-mono);font-size:13px;"></textarea>
          <div class="roll-chip-wrap" id="halfEmpChips"></div>
        </div>
        <div class="att-summary-bar" style="margin-top:14px;">
          <div class="att-sum-card asc-p"><div class="n" id="e_pCount"><?= count($empRegList) ?></div><div class="l">Present</div></div>
          <div class="att-sum-card asc-a"><div class="n" id="e_aCount">0</div><div class="l">Absent</div></div>
          <div class="att-sum-card asc-h"><div class="n" id="e_hCount">0</div><div class="l">Half</div></div>
        </div>
      </form>
    </div>
    <div class="modal-foot">
      <button type="button" class="btn btn-outline" onclick="closeModal('markEmpAttModal')">Cancel</button>
      <button type="button" class="btn btn-green" onclick="document.getElementById('markEmpAttForm').submit()"><svg viewBox="0 0 24 24" style="fill:#fff"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg>Save Attendance</button>
    </div>
  </div>
</div>

<!-- ══ CLEAR STUDENT ATTENDANCE MODAL ══ -->
<div class="modal-overlay" id="clearStudentAttModal">
  <div class="modal-box" style="max-width:460px;">
    <div class="modal-head modal-head-danger">
      <h3>🗑 Clear Student Attendance</h3>
      <button class="modal-close" onclick="closeModal('clearStudentAttModal')">✕</button>
    </div>
    <div class="modal-body">
      <div class="danger-warn-box"><svg viewBox="0 0 24 24"><path d="M12 2L1 21h22L12 2zm0 3.5L20.5 19h-17L12 5.5zM11 10v4h2v-4h-2zm0 6v2h2v-2h-2z"/></svg><div>Yeh action <strong>permanently</strong> attendance records delete kar dega.</div></div>
      <form method="POST" action="attendance.php" id="clearStudentForm">
        <input type="hidden" name="action" value="clear_student_attendance">
        <input type="hidden" name="class_name" value="<?= htmlspecialchars($activeClass) ?>">
        <input type="hidden" name="section_name" value="<?= htmlspecialchars($activeSection) ?>">
        <input type="hidden" name="back_url" value="<?= htmlspecialchars($backUrl) ?>">
        <div class="mf"><label>Class</label><input type="text" value="<?= htmlspecialchars($activeClass) ?><?= $activeSection?' ('.$activeSection.')':'' ?>" disabled style="color:var(--text-3);"></div>
        <div class="mf"><label>Attendance Date</label><input type="date" name="clear_date" id="clearStudentDate" value="<?= $today ?>" max="<?= $today ?>" required></div>
        <?php if (!empty($markedDatesList??[])): ?>
        <div style="margin-bottom:14px;">
          <div style="font-size:11px;font-weight:700;color:var(--text-3);text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px;">Marked Dates:</div>
          <div class="marked-dates-list">
            <?php foreach(($markedDatesList??[]) as $md): ?>
            <div class="mdate-row"><div class="mdate-dot"></div><span style="font-family:var(--font-mono);font-size:12px;font-weight:700;color:var(--text);flex:1;"><?= htmlspecialchars($md) ?></span><button type="button" onclick="document.getElementById('clearStudentDate').value='<?= htmlspecialchars($md) ?>'" style="font-size:10.5px;font-weight:700;color:var(--blue);background:var(--blue-dim);border:none;padding:2px 8px;border-radius:4px;cursor:pointer;">Select</button></div>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>
        <div class="mf"><label style="color:var(--red);">Confirm — <strong>DELETE</strong> likhein</label><input type="text" name="confirm_text" id="clearStudentConfirm" class="confirm-danger-input" placeholder="DELETE" autocomplete="off" oninput="checkClearStudentConfirm()" required></div>
      </form>
    </div>
    <div class="modal-foot">
      <button type="button" class="btn btn-outline" onclick="closeModal('clearStudentAttModal')">Cancel</button>
      <button type="button" id="clearStudentSubmitBtn" class="btn btn-danger" disabled onclick="submitClearStudent()"><svg viewBox="0 0 24 24" style="fill:#fff"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>Delete Records</button>
    </div>
  </div>
</div>

<!-- ══ CLEAR EMPLOYEE ATTENDANCE MODAL ══ -->
<div class="modal-overlay" id="clearEmpAttModal">
  <div class="modal-box" style="max-width:460px;">
    <div class="modal-head modal-head-danger">
      <h3>🗑 Clear Employee Attendance</h3>
      <button class="modal-close" onclick="closeModal('clearEmpAttModal')">✕</button>
    </div>
    <div class="modal-body">
      <div class="danger-warn-box"><svg viewBox="0 0 24 24"><path d="M12 2L1 21h22L12 2zm0 3.5L20.5 19h-17L12 5.5zM11 10v4h2v-4h-2zm0 6v2h2v-2h-2z"/></svg><div>Yeh action <strong>permanently</strong> attendance records delete kar dega.</div></div>
      <form method="POST" action="attendance.php" id="clearEmpForm">
        <input type="hidden" name="action" value="clear_emp_attendance">
        <input type="hidden" name="emp_type" value="<?= htmlspecialchars($activeEmpType) ?>">
        <input type="hidden" name="back_url" value="<?= htmlspecialchars($backUrl) ?>">
        <div class="mf"><label>Employee Type</label><input type="text" value="<?= $activeEmpType?htmlspecialchars($activeEmpType):'All Employees' ?>" disabled style="color:var(--text-3);"></div>
        <div class="mf"><label>Attendance Date</label><input type="date" name="clear_date" id="clearEmpDate" value="<?= $today ?>" max="<?= $today ?>" required></div>
        <?php if(!empty($markedEmpDatesList??[])): ?>
        <div style="margin-bottom:14px;">
          <div style="font-size:11px;font-weight:700;color:var(--text-3);text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px;">Marked Dates:</div>
          <div class="marked-dates-list">
            <?php foreach(($markedEmpDatesList??[]) as $md): ?>
            <div class="mdate-row"><div class="mdate-dot"></div><span style="font-family:var(--font-mono);font-size:12px;font-weight:700;color:var(--text);flex:1;"><?= htmlspecialchars($md) ?></span><button type="button" onclick="document.getElementById('clearEmpDate').value='<?= htmlspecialchars($md) ?>'" style="font-size:10.5px;font-weight:700;color:var(--blue);background:var(--blue-dim);border:none;padding:2px 8px;border-radius:4px;cursor:pointer;">Select</button></div>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>
        <div class="mf"><label style="color:var(--red);">Confirm — <strong>DELETE</strong> likhein</label><input type="text" name="confirm_text" id="clearEmpConfirm" class="confirm-danger-input" placeholder="DELETE" autocomplete="off" oninput="checkClearEmpConfirm()" required></div>
      </form>
    </div>
    <div class="modal-foot">
      <button type="button" class="btn btn-outline" onclick="closeModal('clearEmpAttModal')">Cancel</button>
      <button type="button" id="clearEmpSubmitBtn" class="btn btn-danger" disabled onclick="submitClearEmp()"><svg viewBox="0 0 24 24" style="fill:#fff"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>Delete Records</button>
    </div>
  </div>
</div>

<div id="toast"></div>
<script>
// ── Holiday data with exclusions (for JS-side warning) ────────────────────
const HOLIDAY_DATA = <?= json_encode(array_map(function($h){
    return [
        'date'              => $h['date'],
        'label'             => $h['label'],
        'applies_to'        => $h['applies_to'],
        'exclude_classes'   => array_filter(array_map('trim', explode(',', $h['exclude_classes'] ?? ''))),
        'exclude_emp_types' => array_filter(array_map('trim', explode(',', $h['exclude_emp_types'] ?? ''))),
    ];
}, $allHolidays)) ?>;

function isHolidayFor(dateVal, entityType, entityContext) {
    for (const h of HOLIDAY_DATA) {
        if (h.date !== dateVal) continue;
        const appliesToThis = h.applies_to === 'both' ||
            (entityType === 'student'  && (h.applies_to === 'student'  || h.applies_to === 'both')) ||
            (entityType === 'employee' && (h.applies_to === 'employee' || h.applies_to === 'both'));
        if (!appliesToThis) continue;
        if (entityType === 'student'  && entityContext && h.exclude_classes.includes   && Object.values(h.exclude_classes).includes(entityContext))   continue;
        if (entityType === 'employee' && entityContext && h.exclude_emp_types.includes && Object.values(h.exclude_emp_types).includes(entityContext)) continue;
        return h.label;
    }
    return null;
}

function checkHolidayDate(dateVal, warnId, entityType, entityContext) {
    const warn = document.getElementById(warnId);
    if (!warn) return;
    const label = isHolidayFor(dateVal, entityType, entityContext);
    if (label) {
        warn.style.display = 'block';
        warn.textContent = '⚠ Yeh date holiday hai: ' + label + ' — attendance save nahi hogi.';
    } else {
        warn.style.display = 'none';
    }
}

// ── Theme ──────────────────────────────────────────────────────────────────
const html=document.documentElement,pill=document.getElementById('themePill'),lbl=document.getElementById('themeLabel');
const saved=(()=>{try{return localStorage.getItem('vss-theme');}catch(e){return null;}})();
setTheme(saved||'light');
pill.addEventListener('click',()=>setTheme(html.dataset.theme==='light'?'dark':'light'));
function setTheme(t){html.dataset.theme=t;lbl.textContent=t==='dark'?'Dark':'Light';try{localStorage.setItem('vss-theme',t);}catch(e){}}

// ── Toast ──────────────────────────────────────────────────────────────────
let _tt;
function toast(msg,type='info'){const el=document.getElementById('toast');el.textContent=msg;el.className='show '+type;clearTimeout(_tt);_tt=setTimeout(()=>el.className='',2800);}
const flashEl=document.querySelector('.flash');
if(flashEl)setTimeout(()=>{flashEl.style.transition='opacity .5s';flashEl.style.opacity='0';setTimeout(()=>flashEl.remove(),500);},5000);

// ── Modals ─────────────────────────────────────────────────────────────────
function openModal(id){document.getElementById(id).classList.add('open');}
function closeModal(id){
    document.getElementById(id).classList.remove('open');
    const cf=document.getElementById('clearStudentConfirm'),ce=document.getElementById('clearEmpConfirm');
    if(cf){cf.value='';checkClearStudentConfirm();}
    if(ce){ce.value='';checkClearEmpConfirm();}
}
document.querySelectorAll('.modal-overlay').forEach(el=>el.addEventListener('click',e=>{if(e.target===el)closeModal(el.id);}));

// ── Clear confirm ──────────────────────────────────────────────────────────
function checkClearStudentConfirm(){const v=(document.getElementById('clearStudentConfirm')?.value||'').trim();const b=document.getElementById('clearStudentSubmitBtn');if(b)b.disabled=v!=='DELETE';}
function checkClearEmpConfirm(){const v=(document.getElementById('clearEmpConfirm')?.value||'').trim();const b=document.getElementById('clearEmpSubmitBtn');if(b)b.disabled=v!=='DELETE';}
function submitClearStudent(){if((document.getElementById('clearStudentConfirm')?.value||'').trim()!=='DELETE'){toast('Pehle "DELETE" likhein','err');return;}document.getElementById('clearStudentForm').submit();}
function submitClearEmp(){if((document.getElementById('clearEmpConfirm')?.value||'').trim()!=='DELETE'){toast('Pehle "DELETE" likhein','err');return;}document.getElementById('clearEmpForm').submit();}

// ── Roll ref toggles ───────────────────────────────────────────────────────
function toggleRollRef(){document.getElementById('rollRefTable').classList.toggle('show');document.getElementById('rollRefToggle').classList.toggle('open');}
function toggleEmpRef(){document.getElementById('empRefTable').classList.toggle('show');document.getElementById('empRefToggle').classList.toggle('open');}

// ── Roll/Emp preview ───────────────────────────────────────────────────────
function parseNums(str){return str.split(/[\s,]+/).map(s=>s.trim()).filter(s=>s!==''&&!isNaN(s)).map(Number);}
const TOTAL_S=<?= count($classRollList) ?>;
function updateRollPreview(){
    const abNums=parseNums(document.getElementById('absentRolls')?.value||'');
    const haNums=parseNums(document.getElementById('halfRolls')?.value||'');
    const halfOnly=haNums.filter(n=>!abNums.includes(n));
    const ac=document.getElementById('absentChips'),hc=document.getElementById('halfChips');
    if(ac)ac.innerHTML=abNums.length?abNums.map(n=>`<span class="roll-chip rc-absent">${n}</span>`).join(''):'';
    if(hc)hc.innerHTML=halfOnly.length?halfOnly.map(n=>`<span class="roll-chip rc-half">${n}</span>`).join(''):'';
    const sa=document.getElementById('s_aCount'),sh=document.getElementById('s_hCount'),sp=document.getElementById('s_pCount');
    if(sa)sa.textContent=abNums.length; if(sh)sh.textContent=halfOnly.length; if(sp)sp.textContent=Math.max(0,TOTAL_S-abNums.length-halfOnly.length);
}
const TOTAL_E=<?= count($empRegList) ?>;
function updateEmpPreview(){
    const abNums=parseNums(document.getElementById('absentEmpRegs')?.value||'');
    const haNums=parseNums(document.getElementById('halfEmpRegs')?.value||'');
    const halfOnly=haNums.filter(n=>!abNums.includes(n));
    const ac=document.getElementById('absentEmpChips'),hc=document.getElementById('halfEmpChips');
    if(ac)ac.innerHTML=abNums.length?abNums.map(n=>`<span class="roll-chip rc-absent">${n}</span>`).join(''):'';
    if(hc)hc.innerHTML=halfOnly.length?halfOnly.map(n=>`<span class="roll-chip rc-half">${n}</span>`).join(''):'';
    const ea=document.getElementById('e_aCount'),eh=document.getElementById('e_hCount'),ep=document.getElementById('e_pCount');
    if(ea)ea.textContent=abNums.length; if(eh)eh.textContent=halfOnly.length; if(ep)ep.textContent=Math.max(0,TOTAL_E-abNums.length-halfOnly.length);
}

// ── Table search ───────────────────────────────────────────────────────────
const isInput=document.getElementById('inlineSearch'),visCountEl=document.getElementById('visCount');
if(isInput){isInput.addEventListener('input',()=>{const q=isInput.value.trim().toLowerCase();let v=0;document.querySelectorAll('#stBody tr').forEach(row=>{const m=!q||row.dataset.n.includes(q);row.style.display=m?'':'none';if(m)v++;});if(visCountEl)visCountEl.textContent=v;});}

// ── Holiday form: show/hide exclusion panels based on "applies_to" ─────────
function updateExclPanels(){
    const val=document.getElementById('holidayAppliesSelect')?.value||'both';
    const cp=document.getElementById('exclClassesPanel');
    const ep=document.getElementById('exclEmpPanel');
    if(cp) cp.style.display=(val==='employee')?'none':'block';
    if(ep) ep.style.display=(val==='student')?'none':'block';
}
function syncHolidayRange(){
  const from=document.getElementById('holidayFromInput');
  const to=document.getElementById('holidayToInput');
  if(!from || !to) return;
  if(!to.value || (from.value && to.value < from.value)) to.value = from.value;
  to.min = from.value || '';
}
// init on load
document.addEventListener('DOMContentLoaded',()=>{
    updateExclPanels();
  syncHolidayRange();
  const ad=document.getElementById('attDateInput');
    if(ad) checkHolidayDate(ad.value,'attDateWarn','student','<?= htmlspecialchars($activeClass) ?>');
});

// ── Checkbox chip toggle ───────────────────────────────────────────────────
function toggleChip(cb, labelId){
    const lbl=document.getElementById(labelId);
    if(lbl) lbl.classList.toggle('checked', cb.checked);
}

// ── Preset quick fill ──────────────────────────────────────────────────────
function setPreset(label){const inp=document.getElementById('holidayLabelInput');if(inp){inp.value=label;inp.focus();}}

// ── Keyboard shortcuts ─────────────────────────────────────────────────────
const SC={F1:'dashboard.php',F2:'student.php',F3:'employee.php',F4:'fee.php',F5:'polio.php',F6:'record.php',F7:'attendance.php',F8:'results.php',F9:'expenses.php',F10:'change.php',F11:'logout.php'};
document.addEventListener('keydown',e=>{
    if(['INPUT','TEXTAREA','SELECT'].includes(document.activeElement.tagName))return;
    if(e.key==='Escape'){document.querySelectorAll('.modal-overlay.open').forEach(m=>closeModal(m.id));return;}
    if(SC[e.key]){e.preventDefault();location.href=SC[e.key];}
});
</script>
</body>
</html>