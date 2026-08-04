<?php
// student.php — 100% OFFLINE COMPATIBLE
// Roll number is CLASS-WIDE (not per section)
// NO fetch() / NO AJAX — Pure PHP POST + Redirect (PRG pattern)
require_once __DIR__ . '/logic/license.php';
lic_gate();
require_once(__DIR__ . '/logic/connection.php');
session_start();
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$user     = $_SESSION['fullname'] ?? 'Admin';
$initials = strtoupper(mb_substr(trim($user), 0, 2));

// ── Ensure father_cnic column exists ─────────────────────────────────────
try {
    foreach (['students', 'past_students'] as $tbl) {
        $cols = [];
        foreach ($conn->query("PRAGMA table_info($tbl)") as $c) $cols[] = $c['name'];
        if (!in_array('father_cnic', $cols, true)) {
            $conn->exec("ALTER TABLE $tbl ADD COLUMN father_cnic TEXT");
        }
    }
} catch (Exception $e) {}

function normalizeCnic(string $cnic): string {
    return preg_replace('/\D/', '', $cnic);
}

function formatCnicInput(string $raw): string {
    $d = normalizeCnic($raw);
    if (strlen($d) === 13) {
        return substr($d, 0, 5) . '-' . substr($d, 5, 7) . '-' . substr($d, 12, 1);
    }
    return trim($raw);
}

function cnicSqlNorm(string $col = 'father_cnic'): string {
    return "REPLACE(REPLACE(REPLACE(TRIM(COALESCE($col,'')), '-', ''), ' ', ''), '.', '')";
}

function siblingRelation(string $anchorGender, string $memberGender, int $anchorId, int $memberId): string {
    if ($anchorId === $memberId) return 'Self';
    if (strcasecmp($memberGender, 'Female') === 0) return 'Sister';
    if (strcasecmp($memberGender, 'Male') === 0) return 'Brother';
    return 'Sibling';
}

function fetchFamilyMembers(PDO $conn, string $fatherCnic): array {
    $norm = normalizeCnic($fatherCnic);
    if (strlen($norm) < 5) {
        return ['active' => [], 'past' => [], 'total_active' => 0, 'total_past' => 0];
    }
    $sqlN = cnicSqlNorm('father_cnic');

    $st = $conn->prepare("SELECT id,reg_no,roll_no,name,gender,class_name,section_name,father_name,father_cnic
        FROM students WHERE status='active' AND $sqlN=? ORDER BY class_name,CAST(roll_no AS INTEGER),name");
    $st->execute([$norm]);
    $active = $st->fetchAll(PDO::FETCH_ASSOC);

    $st = $conn->prepare("SELECT id,reg_no,roll_no,name,gender,class_name,section_name,father_name,father_cnic,reason,struck_off_date
        FROM past_students WHERE $sqlN=? ORDER BY struck_off_date DESC,name");
    $st->execute([$norm]);
    $past = $st->fetchAll(PDO::FETCH_ASSOC);

    return [
        'active'       => $active,
        'past'         => $past,
        'total_active' => count($active),
        'total_past'   => count($past),
    ];
}

function buildSiblingCountIndex(PDO $conn, array $students): array {
    $norms = [];
    foreach ($students as $s) {
        $n = normalizeCnic($s['father_cnic'] ?? '');
        if (strlen($n) >= 5) $norms[$n] = true;
    }
    if (empty($norms)) return [];

    $sqlN = cnicSqlNorm('father_cnic');
    $activeCounts = [];
    foreach (array_keys($norms) as $norm) {
        $st = $conn->prepare("SELECT COUNT(*) FROM students WHERE status='active' AND $sqlN=?");
        $st->execute([$norm]);
        $activeCounts[$norm] = (int)$st->fetchColumn();
    }

    $byStudent = [];
    foreach ($students as $s) {
        $n = normalizeCnic($s['father_cnic'] ?? '');
        $byStudent[(int)$s['id']] = ($n && isset($activeCounts[$n])) ? max(0, $activeCounts[$n] - 1) : 0;
    }
    return $byStudent;
}

// ── Classes + Sections from DB ────────────────────────────────────────────
$classRows = $conn->query("SELECT * FROM classes ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
$allClasses = array_column($classRows, 'name');

$secRows = $conn->query("SELECT s.*, c.name as class_name FROM sections s JOIN classes c ON c.id=s.class_id ORDER BY s.name")->fetchAll(PDO::FETCH_ASSOC);
$sectionsByClass = [];
foreach ($secRows as $sr) {
    $sectionsByClass[$sr['class_name']][] = $sr['name'];
}

// ══════════════════════════════════════════════════════════════════════════
//  HELPER: next roll_no for a class (CLASS-WIDE, section is ignored)
// ══════════════════════════════════════════════════════════════════════════
function nextRollNo(PDO $conn, string $className, int $excludeId = 0): int {
    if ($excludeId) {
        $st = $conn->prepare("SELECT COALESCE(MAX(roll_no),0) FROM students WHERE class_name=? AND status='active' AND id!=?");
        $st->execute([$className, $excludeId]);
    } else {
        $st = $conn->prepare("SELECT COALESCE(MAX(roll_no),0) FROM students WHERE class_name=? AND status='active'");
        $st->execute([$className]);
    }
    return (int)$st->fetchColumn() + 1;
}

// ══════════════════════════════════════════════════════════════════════════
//  POST HANDLERS
// ══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action  = $_POST['action']   ?? '';
    $backUrl = $_POST['back_url'] ?? 'student.php';

    // ── ADD STUDENT ───────────────────────────────────────────────────────
    if ($action === 'add_student') {
        $name       = trim($_POST['name']          ?? '');
        $father     = trim($_POST['father_name']   ?? '');
        $fatherCnic = formatCnicInput(trim($_POST['father_cnic'] ?? ''));
        $contact    = trim($_POST['contact']       ?? '');
        $cnic       = trim($_POST['cnic_bform']    ?? '');
        $gender     = trim($_POST['gender']        ?? 'Male');
        $dob        = trim($_POST['dob']           ?? '');
        $cls        = trim($_POST['class_name']    ?? '');
        $sec        = trim($_POST['section_name']  ?? '');
        $fee        = (float)($_POST['monthly_fee'] ?? 0);

        if (!$name || !$cls) {
            $_SESSION['flash'] = ['msg' => 'Name and Class are required.', 'err' => true];
        } elseif (strlen(normalizeCnic($fatherCnic)) !== 13) {
            $_SESSION['flash'] = ['msg' => 'Father CNIC must be 13 digits in correct format.', 'err' => true];
        } else {
            // Duplicate check — matches if an active student already has the same
            // Name + Father Name, OR the same Name + same Father CNIC.
            // This catches accidental re-adding of the same student.
            $normFatherCnic = normalizeCnic($fatherCnic);
            $dup = $conn->prepare(
                "SELECT id, reg_no, roll_no, class_name, section_name FROM students WHERE
                 status='active' AND LOWER(TRIM(name))=LOWER(TRIM(?))
                 AND (
                    LOWER(TRIM(COALESCE(father_name,'')))=LOWER(TRIM(?))
                    OR (? <> '' AND " . cnicSqlNorm('father_cnic') . " = ?)
                 )
                 LIMIT 1"
            );
            $dup->execute([$name, $father, $normFatherCnic, $normFatherCnic]);
            $dupRow = $dup->fetch(PDO::FETCH_ASSOC);

            if ($dupRow) {
                $dupLabel = $dupRow['class_name'] . ($dupRow['section_name'] ? " - {$dupRow['section_name']}" : "");
                $_SESSION['flash'] = [
                    'msg' => "⚠ \"{$name}\" is already added in the system — Reg# {$dupRow['reg_no']}, Roll# {$dupRow['roll_no']} | {$dupLabel}.",
                    'err' => true
                ];
            } else {
                $maxA = (int)$conn->query("SELECT COALESCE(MAX(reg_no),0) FROM students")->fetchColumn();
                $maxP = (int)$conn->query("SELECT COALESCE(MAX(reg_no),0) FROM past_students")->fetchColumn();
                $regNo = max($maxA, $maxP) + 1;
                $rollNo = nextRollNo($conn, $cls);

                $conn->prepare(
                    "INSERT INTO students (reg_no,roll_no,name,father_name,father_cnic,gender,contact,cnic_bform,dob,class_name,section_name,monthly_fee,status)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,'active')"
                )->execute([$regNo,$rollNo,$name,$father,$fatherCnic,$gender,$contact,$cnic,$dob,$cls,$sec,$fee]);

                $label = $cls . ($sec ? " - $sec" : "");
                $_SESSION['flash'] = ['msg' => "Student \"{$name}\" added — Reg# {$regNo}, Roll# {$rollNo} | {$label}.", 'err' => false];
            }
        }
        header("Location: $backUrl"); exit;
    }

    // ── EDIT STUDENT ──────────────────────────────────────────────────────
    if ($action === 'edit_student') {
        $id         = (int)($_POST['id']           ?? 0);
        $name       = trim($_POST['name']          ?? '');
        $father     = trim($_POST['father_name']   ?? '');
        $fatherCnic = formatCnicInput(trim($_POST['father_cnic'] ?? ''));
        $contact    = trim($_POST['contact']       ?? '');
        $cnic       = trim($_POST['cnic_bform']    ?? '');
        $gender     = trim($_POST['gender']        ?? 'Male');
        $dob        = trim($_POST['dob']           ?? '');
        $cls        = trim($_POST['class_name']    ?? '');
        $sec        = trim($_POST['section_name']  ?? '');
        $fee        = (float)($_POST['monthly_fee'] ?? 0);

        if (!$name) {
            $_SESSION['flash'] = ['msg' => 'Name cannot be empty.', 'err' => true];
        } elseif ($fatherCnic !== '' && strlen(normalizeCnic($fatherCnic)) !== 13) {
            $_SESSION['flash'] = ['msg' => 'Father CNIC must be 13 digits in correct format.', 'err' => true];
        } else {
            $cur = $conn->prepare("SELECT class_name FROM students WHERE id=?");
            $cur->execute([$id]);
            $curCls = $cur->fetchColumn();

            if ($curCls && $curCls !== $cls) {
                $newRoll = nextRollNo($conn, $cls, $id);
                $conn->prepare(
                    "UPDATE students SET name=?,father_name=?,father_cnic=?,gender=?,contact=?,cnic_bform=?,dob=?,class_name=?,section_name=?,roll_no=?,monthly_fee=? WHERE id=?"
                )->execute([$name,$father,$fatherCnic,$gender,$contact,$cnic,$dob,$cls,$sec,$newRoll,$fee,$id]);
            } else {
                $conn->prepare(
                    "UPDATE students SET name=?,father_name=?,father_cnic=?,gender=?,contact=?,cnic_bform=?,dob=?,class_name=?,section_name=?,monthly_fee=? WHERE id=?"
                )->execute([$name,$father,$fatherCnic,$gender,$contact,$cnic,$dob,$cls,$sec,$fee,$id]);
            }
            $_SESSION['flash'] = ['msg' => "Student \"{$name}\" updated.", 'err' => false];
        }
        header("Location: $backUrl"); exit;
    }

    // ── PROMOTE (single) ──────────────────────────────────────────────────
    if ($action === 'promote_student') {
        $id    = (int)($_POST['id']          ?? 0);
        $toSec = trim($_POST['to_section']   ?? '');

        $st = $conn->prepare("SELECT * FROM students WHERE id=?");
        $st->execute([$id]);
        $s = $st->fetch(PDO::FETCH_ASSOC);

        if ($s) {
            $idx = array_search($s['class_name'], $allClasses);
            if ($idx === false || $idx >= count($allClasses) - 1) {
                $_SESSION['flash'] = ['msg' => 'Already in highest class.', 'err' => true];
            } else {
                $nextCls = $allClasses[$idx + 1];
                if (!$toSec) { $secs = $sectionsByClass[$nextCls] ?? ['A']; $toSec = $secs[0]; }
                $newRoll = nextRollNo($conn, $nextCls);
            $conn->prepare("DELETE FROM attendance WHERE student_id=? AND entity_type='student'")->execute([$id]);
                $conn->prepare("UPDATE students SET class_name=?,section_name=?,roll_no=? WHERE id=?")->execute([$nextCls,$toSec,$newRoll,$id]);
            $_SESSION['flash'] = ['msg' => "\"{$s['name']}\" promoted to {$nextCls}" . ($toSec ? " - {$toSec}" : "") . ". Roll# {$newRoll}. Attendance reset.", 'err' => false];
            }
        } else { $_SESSION['flash'] = ['msg' => 'Student not found.', 'err' => true]; }
        header("Location: $backUrl"); exit;
    }

    // ── PROMOTE ALL ───────────────────────────────────────────────────────
    if ($action === 'promote_all') {
        $cls     = trim($_POST['class_name']  ?? '');
        $toSec   = trim($_POST['to_section']  ?? '');
        $skipIds = array_map('intval', (array)json_decode($_POST['skip_ids'] ?? '[]', true));

        $idx = array_search($cls, $allClasses);
        if ($idx === false || $idx >= count($allClasses) - 1) {
            $_SESSION['flash'] = ['msg' => 'No next class available.', 'err' => true];
            header("Location: $backUrl"); exit;
        }
        $nextCls = $allClasses[$idx + 1];
        if (!$toSec) { $secs = $sectionsByClass[$nextCls] ?? ['A']; $toSec = $secs[0]; }

        $stmt = $conn->prepare("SELECT id,name FROM students WHERE class_name=? AND status='active' ORDER BY CAST(roll_no AS INTEGER) ASC");
        $stmt->execute([$cls]);
        $all = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $promoted = 0;
        foreach ($all as $s) {
            if (in_array((int)$s['id'], $skipIds)) continue;
            $newRoll = nextRollNo($conn, $nextCls);
          $conn->prepare("DELETE FROM attendance WHERE student_id=? AND entity_type='student'")->execute([(int)$s['id']]);
            $conn->prepare("UPDATE students SET class_name=?,section_name=?,roll_no=? WHERE id=?")->execute([$nextCls,$toSec,$newRoll,$s['id']]);
            $promoted++;
        }
        $skipped = count($skipIds);
        $_SESSION['flash'] = ['msg' => "{$promoted} students promoted to {$nextCls}" . ($toSec ? " - {$toSec}" : "") . " and their attendance was reset" . ($skipped ? ", {$skipped} skipped." : "."), 'err' => false];
        header("Location: student.php?class=".urlencode($nextCls)); exit;
    }

    // ── INCREASE CLASS FEE (bulk) ─────────────────────────────────────────
    if ($action === 'increase_class_fee') {
        $cls    = trim($_POST['class_name'] ?? '');
        $amount = (float)($_POST['fee_amount'] ?? 0);

        if (!$cls) {
            $_SESSION['flash'] = ['msg' => 'Class is required.', 'err' => true];
        } elseif ($amount == 0) {
            $_SESSION['flash'] = ['msg' => 'Enter a non-zero amount.', 'err' => true];
        } else {
            $st = $conn->prepare(
                "UPDATE students SET monthly_fee = MAX(0, monthly_fee + ?) WHERE class_name=? AND status='active'"
            );
            $st->execute([$amount, $cls]);
            $updated = $st->rowCount();
            $sign = $amount > 0 ? '+' : '';
            $formatted = number_format(abs($amount));
            $verb = $amount > 0 ? 'increased' : 'decreased';
            $_SESSION['flash'] = [
                'msg' => "Fee {$verb} by Rs {$sign}{$formatted} for {$updated} student(s) in \"{$cls}\".",
                'err' => false,
            ];
        }
        header("Location: $backUrl"); exit;
    }

    // ── STRUCK OFF ────────────────────────────────────────────────────────
    if ($action === 'struck_off') {
        $id = (int)($_POST['id'] ?? 0);
        $st = $conn->prepare("SELECT * FROM students WHERE id=?");
        $st->execute([$id]);
        $s = $st->fetch(PDO::FETCH_ASSOC);
        if ($s) {
           $conn->prepare(
                "INSERT INTO past_students (reg_no,roll_no,name,father_name,father_cnic,gender,contact,cnic_bform,dob,class_name,section_name,monthly_fee,due_amount,reason,original_student_id)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'Struck Off',?)"
            )->execute([$s['reg_no'],$s['roll_no'],$s['name'],$s['father_name'],$s['father_cnic']??'',$s['gender'],$s['contact'],$s['cnic_bform'],$s['dob'],$s['class_name'],$s['section_name']??'',$s['monthly_fee'],$s['due_amount']??0,$s['id']]);
            $conn->prepare("DELETE FROM students WHERE id=?")->execute([$id]);
            $_SESSION['flash'] = ['msg' => "\"{$s['name']}\" has been struck off.", 'err' => false];
        } else { $_SESSION['flash'] = ['msg' => 'Student not found.', 'err' => true]; }
        header("Location: $backUrl"); exit;
    }

    // ── COMPLETE EDUCATION ────────────────────────────────────────────────
    if ($action === 'complete_education') {
        $id = (int)($_POST['id'] ?? 0);
        $st = $conn->prepare("SELECT * FROM students WHERE id=?");
        $st->execute([$id]);
        $s = $st->fetch(PDO::FETCH_ASSOC);
        if ($s) {
           $conn->prepare(
             "INSERT INTO past_students (reg_no,roll_no,name,father_name,father_cnic,gender,contact,cnic_bform,dob,class_name,section_name,monthly_fee,due_amount,reason,original_student_id)
              VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'Completed',?)"
            )->execute([$s['reg_no'],$s['roll_no'],$s['name'],$s['father_name'],$s['father_cnic']??'',$s['gender'],$s['contact'],$s['cnic_bform'],$s['dob'],$s['class_name'],$s['section_name']??'',$s['monthly_fee'],$s['due_amount']??0,$s['id']]);
            $conn->prepare("DELETE FROM students WHERE id=?")->execute([$id]);
            $_SESSION['flash'] = ['msg' => "\"{$s['name']}\" marked as Completed Education.", 'err' => false];
        } else { $_SESSION['flash'] = ['msg' => 'Student not found.', 'err' => true]; }
        header("Location: $backUrl"); exit;
    }

    // ── ADD CLASS ─────────────────────────────────────────────────────────
    if ($action === 'add_class') {
        $className = trim($_POST['class_name'] ?? '');
        $secNames  = (array)($_POST['section_names'] ?? []);
        if (!$className) {
            $_SESSION['flash'] = ['msg' => 'Class name is required.', 'err' => true];
        } else {
            $ex = $conn->prepare("SELECT id FROM classes WHERE LOWER(name)=LOWER(?)");
            $ex->execute([$className]);
            if ($ex->fetchColumn()) {
                $_SESSION['flash'] = ['msg' => 'Class already exists.', 'err' => true];
            } else {
                $maxO = (int)$conn->query("SELECT COALESCE(MAX(sort_order),0) FROM classes")->fetchColumn();
                $conn->prepare("INSERT INTO classes (name,sort_order) VALUES (?,?)")->execute([$className, $maxO + 1]);
                $cid = $conn->lastInsertId();
                $insS = $conn->prepare("INSERT INTO sections (class_id,name) VALUES (?,?)");
                $added = [];
                foreach ($secNames as $sn) { $sn = trim($sn); if ($sn && !in_array($sn,$added)) { $insS->execute([$cid,$sn]); $added[] = $sn; } }
                if (empty($added)) $insS->execute([$cid, 'A']);
                $_SESSION['flash'] = ['msg' => "Class \"{$className}\" added successfully.", 'err' => false];
            }
        }
        header("Location: student.php"); exit;
    }

    // ── EDIT CLASS ────────────────────────────────────────────────────────
    if ($action === 'edit_class') {
        $cid         = (int)($_POST['class_id']      ?? 0);
        $newName     = trim($_POST['new_class_name'] ?? '');
        $secNames    = (array)($_POST['section_names'] ?? []);
        $delSecIds   = array_map('intval', (array)json_decode($_POST['delete_section_ids'] ?? '[]', true));

        if (!$cid || !$newName) {
            $_SESSION['flash'] = ['msg' => 'Class name is required.', 'err' => true];
        } else {
            // Check duplicate name (excluding current)
            $dup = $conn->prepare("SELECT id FROM classes WHERE LOWER(name)=LOWER(?) AND id!=?");
            $dup->execute([$newName, $cid]);
            if ($dup->fetchColumn()) {
                $_SESSION['flash'] = ['msg' => 'Another class with this name already exists.', 'err' => true];
            } else {
                $oldNameRow = $conn->prepare("SELECT name FROM classes WHERE id=?");
                $oldNameRow->execute([$cid]);
                $oldName = $oldNameRow->fetchColumn();

                // Update class name
                $conn->prepare("UPDATE classes SET name=? WHERE id=?")->execute([$newName, $cid]);

                // Update students & past_students if name changed
                if ($oldName && $oldName !== $newName) {
                    $conn->prepare("UPDATE students SET class_name=? WHERE class_name=?")->execute([$newName, $oldName]);
                    $conn->prepare("UPDATE past_students SET class_name=? WHERE class_name=?")->execute([$newName, $oldName]);
                }

                // Delete removed sections
                foreach ($delSecIds as $sid) {
                    $conn->prepare("DELETE FROM sections WHERE id=? AND class_id=?")->execute([$sid, $cid]);
                }

                // Add new sections
                $existingSecs = [];
                foreach ($conn->query("SELECT name FROM sections WHERE class_id=$cid") as $r) {
                    $existingSecs[] = strtolower($r['name']);
                }
                $insS = $conn->prepare("INSERT INTO sections (class_id,name) VALUES (?,?)");
                foreach ($secNames as $sn) {
                    $sn = trim($sn);
                    if ($sn && !in_array(strtolower($sn), $existingSecs)) {
                        $insS->execute([$cid, $sn]);
                        $existingSecs[] = strtolower($sn);
                    }
                }

                $_SESSION['flash'] = ['msg' => "Class \"{$newName}\" updated successfully.", 'err' => false];
            }
        }
        $redirectClass = $newName ?: $activeClass ?? '';
        header("Location: student.php" . ($redirectClass ? "?class=".urlencode($redirectClass) : "")); exit;
    }

    // ── DELETE CLASS ──────────────────────────────────────────────────────
    if ($action === 'delete_class') {
        $cid = (int)($_POST['class_id'] ?? 0);
        $cls = $conn->prepare("SELECT name FROM classes WHERE id=?"); $cls->execute([$cid]);
        $row = $cls->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $hs = $conn->prepare("SELECT COUNT(*) FROM students WHERE class_name=? AND status='active'"); $hs->execute([$row['name']]);
            if ((int)$hs->fetchColumn() > 0) {
                $_SESSION['flash'] = ['msg' => 'Cannot delete: class has active students.', 'err' => true];
            } else {
                $conn->prepare("DELETE FROM sections WHERE class_id=?")->execute([$cid]);
                $conn->prepare("DELETE FROM classes WHERE id=?")->execute([$cid]);
                $_SESSION['flash'] = ['msg' => "Class \"{$row['name']}\" deleted.", 'err' => false];
            }
        }
        header("Location: student.php"); exit;
    }
}

// ── Flash ──────────────────────────────────────────────────────────────────
$flashMsg = ''; $flashErr = false;
if (!empty($_SESSION['flash'])) {
    $flashMsg = $_SESSION['flash']['msg'];
    $flashErr = $_SESSION['flash']['err'];
    unset($_SESSION['flash']);
}

// ── GET params ────────────────────────────────────────────────────────────
$activeClass   = trim($_GET['class']          ?? '');
$activeSection = trim($_GET['section']        ?? '');
$search_roll   = trim($_GET['roll']           ?? '');
$search_name   = trim($_GET['name']           ?? '');
$search_cls    = trim($_GET['search_class']   ?? '');

$mode = 'none';
if ($activeClass !== '') $mode = 'class';
elseif ($search_roll !== '' || $search_name !== '' || $search_cls !== '') $mode = 'search';

$students = []; $studentCount = 0;
if ($mode === 'class') {
    if ($activeSection !== '') {
        $stmt = $conn->prepare("SELECT * FROM students WHERE class_name=? AND section_name=? AND status='active' ORDER BY CAST(roll_no AS INTEGER) ASC");
        $stmt->execute([$activeClass, $activeSection]);
    } else {
        $stmt = $conn->prepare("SELECT * FROM students WHERE class_name=? AND status='active' ORDER BY CAST(roll_no AS INTEGER) ASC, section_name");
        $stmt->execute([$activeClass]);
    }
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $studentCount = count($students);
} elseif ($mode === 'search') {
    $sql = "SELECT * FROM students WHERE status='active'"; $params = [];
    if ($search_cls  !== '') { $sql .= " AND class_name=?"; $params[] = $search_cls; }
    if ($search_roll !== '') { $sql .= " AND roll_no=?";    $params[] = (int)$search_roll; }
    if ($search_name !== '') { $sql .= " AND name LIKE ?";  $params[] = "%{$search_name}%"; }
    $sql .= " ORDER BY class_name, CAST(roll_no AS INTEGER)";
    $stmt = $conn->prepare($sql); $stmt->execute($params);
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $studentCount = count($students);
}

$activeSections = $activeClass ? ($sectionsByClass[$activeClass] ?? []) : [];

$qp = [];
if ($activeClass   !== '') $qp[] = 'class='.urlencode($activeClass);
if ($activeSection !== '') $qp[] = 'section='.urlencode($activeSection);
if ($search_roll   !== '') $qp[] = 'roll='.urlencode($search_roll);
if ($search_name   !== '') $qp[] = 'name='.urlencode($search_name);
if ($search_cls    !== '') $qp[] = 'search_class='.urlencode($search_cls);
$backUrl = 'student.php' . ($qp ? '?'.implode('&',$qp) : '');

$nextClassForAll = '';
$nextSectionsForAll = [];
if ($activeClass !== '') {
    $idx = array_search($activeClass, $allClasses);
    if ($idx !== false && $idx < count($allClasses) - 1) {
        $nextClassForAll = $allClasses[$idx + 1];
        $nextSectionsForAll = $sectionsByClass[$nextClassForAll] ?? ['A'];
    }
}

$delClass = null;
foreach ($classRows as $cr) { if ($cr['name'] === $activeClass) { $delClass = $cr; break; } }

// Load current sections for edit class modal
$editClassSections = [];
if ($delClass) {
    $secQ = $conn->prepare("SELECT id, name FROM sections WHERE class_id=? ORDER BY name");
    $secQ->execute([$delClass['id']]);
    $editClassSections = $secQ->fetchAll(PDO::FETCH_ASSOC);
}

$familyViewId = (int)($_GET['family'] ?? 0);
$familyBundle = null;
$siblingCountByStudentId = $studentCount > 0 ? buildSiblingCountIndex($conn, $students) : [];

if ($familyViewId > 0) {
    $fst = $conn->prepare("SELECT * FROM students WHERE id=? AND status='active'");
    $fst->execute([$familyViewId]);
    $anchor = $fst->fetch(PDO::FETCH_ASSOC);
    if ($anchor) {
        $familyBundle = [
            'anchor'   => $anchor,
            'members'  => fetchFamilyMembers($conn, $anchor['father_cnic'] ?? ''),
            'has_cnic' => strlen(normalizeCnic($anchor['father_cnic'] ?? '')) >= 5,
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Student Base — Your School Name</title>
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
.btn-green{background:var(--green);color:#fff;}
.btn-green:hover{background:#166534;}
.btn svg{width:14px;height:14px;fill:currentColor;flex-shrink:0;}

.class-pills-row{display:flex;align-items:center;gap:8px;margin-bottom:8px;flex-wrap:wrap;}
.class-pills{display:flex;flex-wrap:wrap;gap:5px;flex:1;}
.cpill{padding:5px 12px;border-radius:20px;font-size:12px;font-weight:700;text-decoration:none;border:1.5px solid var(--border);color:var(--text-2);background:var(--surface);transition:all .12s;white-space:nowrap;}
.cpill:hover{border-color:var(--blue);color:var(--blue);}
.cpill.active{background:var(--blue);border-color:var(--blue);color:#fff;}
.cpill-clear{border-color:rgba(185,28,28,.3) !important;color:var(--red) !important;}
.cpill-clear:hover{background:var(--red-dim) !important;}
.add-class-btn{display:inline-flex;align-items:center;gap:5px;padding:5px 11px;border-radius:20px;font-size:12px;font-weight:700;cursor:pointer;border:1.5px dashed var(--blue);color:var(--blue);background:var(--blue-dim);transition:all .12s;white-space:nowrap;flex-shrink:0;}
.add-class-btn:hover{background:var(--blue);color:#fff;}

.sec-row{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:8px;padding:8px 12px;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-sm);}
.sec-lbl{font-size:10px;font-weight:800;letter-spacing:1px;text-transform:uppercase;color:var(--text-3);flex-shrink:0;}
.spill{padding:4px 12px;border-radius:16px;font-size:11.5px;font-weight:700;text-decoration:none;border:1.5px solid var(--border);color:var(--text-2);background:var(--surface-alt);transition:all .12s;white-space:nowrap;}
.spill:hover{border-color:var(--purple);color:var(--purple);}
.spill.active{background:var(--purple);border-color:var(--purple);color:#fff;}
.cls-action-btns{display:flex;align-items:center;gap:6px;margin-left:auto;}
.edit-cls-btn{display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:16px;font-size:11px;font-weight:700;cursor:pointer;border:1.5px dashed rgba(29,110,245,.4);color:var(--blue);background:transparent;transition:all .12s;flex-shrink:0;font-family:var(--font-ui);}
.edit-cls-btn:hover{background:var(--blue-dim);}
.del-cls-btn{display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:16px;font-size:11px;font-weight:700;cursor:pointer;border:1.5px dashed rgba(185,28,28,.3);color:var(--red);background:transparent;transition:all .12s;flex-shrink:0;font-family:var(--font-ui);}
.del-cls-btn:hover{background:var(--red-dim);}

.inline-search{display:flex;align-items:center;gap:8px;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-sm);padding:7px 12px;}
.inline-search svg{width:14px;height:14px;fill:var(--text-3);flex-shrink:0;}
.inline-search input{flex:1;border:none;background:transparent;color:var(--text);font-family:var(--font-ui);font-size:13px;outline:none;}
.inline-search input::placeholder{color:var(--text-3);}
.isc{font-size:11px;font-weight:700;color:var(--text-3);flex-shrink:0;}
.isclear{width:22px;height:22px;border-radius:4px;border:none;background:transparent;color:var(--text-3);font-size:14px;cursor:pointer;display:none;align-items:center;justify-content:center;flex-shrink:0;font-family:var(--font-ui);}
.isclear.vis{display:flex;}
.isclear:hover{background:var(--red-dim);color:var(--red);}

.search-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:12px 16px;box-shadow:var(--shadow-sm);}
.search-row{display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;}
.sf{display:flex;flex-direction:column;gap:4px;}
.sf label{font-size:11px;font-weight:700;color:var(--text-2);}
.sf input,.sf select{height:32px;padding:0 10px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:12.5px;background:var(--surface-alt);color:var(--text);font-family:var(--font-ui);outline:none;transition:border-color .15s;}
.sf input{width:140px;}
.sf select{width:155px;}
.sf input:focus,.sf select:focus{border-color:var(--blue);}

.roll-note{font-size:10.5px;color:var(--text-3);padding:5px 0 2px;font-style:italic;}

.count-bar{flex-shrink:0;display:flex;align-items:center;justify-content:space-between;padding:8px 16px;background:var(--surface);border:1px solid var(--border);border-bottom:none;border-radius:var(--radius) var(--radius) 0 0;flex-wrap:wrap;gap:8px;}
.count-left{font-size:12.5px;font-weight:700;color:var(--text);}
.count-left b{color:var(--blue);}
.count-right{display:flex;align-items:center;gap:8px;flex-wrap:wrap;}
.promo-btn{display:inline-flex;align-items:center;gap:5px;height:28px;padding:0 12px;border-radius:5px;font-size:11.5px;font-weight:700;cursor:pointer;border:none;font-family:var(--font-ui);transition:all .12s;}
.promo-btn svg{width:12px;height:12px;fill:currentColor;}
.promo-all{background:var(--green-dim);color:var(--green);border:1.5px solid rgba(21,128,61,.2);}
.promo-all:hover{background:var(--green);color:#fff;}
.promo-except{background:var(--amber-dim);color:var(--amber);border:1.5px solid rgba(180,83,9,.2);}
.promo-except:hover{background:var(--amber);color:#fff;}
.promo-fee{background:var(--blue-dim);color:var(--blue);border:1.5px solid rgba(29,110,245,.2);}
.promo-fee:hover{background:var(--blue);color:#fff;}

.scroll-zone{flex:1;min-height:0;overflow:hidden;display:flex;flex-direction:column;padding:0 24px 20px;}
.table-wrap{flex:1;min-height:0;overflow:auto;background:var(--surface);border:1px solid var(--border);border-radius:0 0 var(--radius) var(--radius);box-shadow:var(--shadow);}
.table-wrap::-webkit-scrollbar{width:5px;height:5px;}
.table-wrap::-webkit-scrollbar-track{background:transparent;}
.table-wrap::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}
.table-wrap::-webkit-scrollbar-thumb:hover{background:var(--text-3);}

table{width:100%;border-collapse:collapse;min-width:980px;}
thead{position:sticky;top:0;z-index:20;}
thead tr{background:var(--surface-alt);}
th{padding:9px 12px;font-size:10.5px;font-weight:800;text-transform:uppercase;letter-spacing:.8px;color:var(--text-3);text-align:left;white-space:nowrap;background:var(--surface-alt);box-shadow:0 1px 0 var(--border);}
td{padding:9px 12px;font-size:12.5px;color:var(--text-2);border-bottom:1px solid var(--border-dim);white-space:nowrap;}
tbody tr:hover{background:var(--surface-alt);}
.td-name{font-weight:700;color:var(--text);}
.reg-b{font-family:var(--font-mono);font-size:11px;background:var(--blue-dim);color:var(--blue);padding:2px 7px;border-radius:4px;font-weight:700;}
.roll-b{font-family:var(--font-mono);font-size:11px;background:var(--surface-alt);color:var(--text-2);padding:2px 7px;border-radius:4px;border:1px solid var(--border);font-weight:700;}
.sec-b{font-size:11px;background:var(--purple-dim);color:var(--purple);padding:2px 7px;border-radius:4px;font-weight:700;}
mark{background:var(--amber-dim);color:var(--amber);border-radius:2px;padding:0 2px;font-weight:700;}

.act-btns{display:flex;gap:4px;flex-wrap:nowrap;}
.abt{display:inline-flex;align-items:center;gap:3px;padding:4px 8px;border-radius:4px;font-size:10.5px;font-weight:700;cursor:pointer;border:none;font-family:var(--font-ui);transition:all .12s;white-space:nowrap;}
.abt svg{width:11px;height:11px;fill:currentColor;}
.abt-edit{background:var(--blue-dim);color:var(--blue);}
.abt-edit:hover{background:var(--blue);color:#fff;}
.abt-promote{background:var(--green-dim);color:var(--green);}
.abt-promote:hover{background:var(--green);color:#fff;}
.abt-complete{background:var(--purple-dim);color:var(--purple);}
.abt-complete:hover{background:var(--purple);color:#fff;}
.abt-struck{background:var(--red-dim);color:var(--red);}
.abt-struck:hover{background:var(--red);color:#fff;}
.abt-wa{background:var(--green-dim);color:var(--green);}
.abt-wa:hover{background:var(--green);color:#fff;}
.abt-family{background:var(--amber-dim);color:var(--amber);}
.abt-family:hover{background:var(--amber);color:#fff;}
.abt-family .fam-badge{font-size:9px;background:rgba(0,0,0,.12);padding:1px 5px;border-radius:8px;margin-left:2px;}
tr.s-hidden{display:none;}
tr.row-self{background:rgba(29,110,245,.06);}
tr.row-self td.td-name{color:var(--blue);}

.family-hero{background:linear-gradient(135deg,var(--blue-dim),var(--purple-dim));border:1px solid var(--border);border-radius:var(--radius);padding:16px 18px;margin-bottom:16px;}
.family-hero-title{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.8px;color:var(--text-3);margin-bottom:8px;}
.family-hero-name{font-size:16px;font-weight:800;color:var(--text);margin-bottom:4px;}
.family-hero-meta{font-size:12px;color:var(--text-2);display:flex;flex-wrap:wrap;gap:10px;}
.family-hero-meta span{display:inline-flex;align-items:center;gap:4px;}
.family-stats{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:16px;}
.family-stat{background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius-sm);padding:10px 12px;text-align:center;}
.family-stat-n{font-size:18px;font-weight:800;color:var(--text);line-height:1;}
.family-stat-l{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text-3);margin-top:4px;}
.family-section{margin-bottom:16px;}
.family-section-title{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.8px;color:var(--text-3);margin-bottom:8px;display:flex;align-items:center;gap:8px;}
.family-section-title .fsb{font-size:10px;font-weight:700;padding:2px 8px;border-radius:10px;background:var(--surface-alt);color:var(--text-2);}
.family-table{width:100%;border-collapse:collapse;font-size:12px;}
.family-table th{padding:7px 10px;text-align:left;font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.6px;color:var(--text-3);background:var(--surface-alt);border-bottom:1px solid var(--border);}
.family-table td{padding:8px 10px;border-bottom:1px solid var(--border-dim);color:var(--text-2);}
.family-table tr:last-child td{border-bottom:none;}
.rel-badge{font-size:10px;font-weight:700;padding:2px 7px;border-radius:4px;background:var(--purple-dim);color:var(--purple);}
.rel-badge.self{background:var(--blue-dim);color:var(--blue);}
.status-active{font-size:10px;font-weight:700;padding:2px 7px;border-radius:4px;background:var(--green-dim);color:var(--green);}
.status-past{font-size:10px;font-weight:700;padding:2px 7px;border-radius:4px;background:var(--amber-dim);color:var(--amber);}
.status-struck{font-size:10px;font-weight:700;padding:2px 7px;border-radius:4px;background:var(--red-dim);color:var(--red);}
.family-empty{text-align:center;padding:28px 16px;color:var(--text-3);font-size:12.5px;}
.family-empty svg{width:32px;height:32px;fill:var(--border);margin-bottom:8px;}
.family-modal-box{width:640px;max-width:calc(100vw - 24px);}

.empty{display:flex;flex-direction:column;align-items:center;justify-content:center;padding:60px 20px;gap:8px;color:var(--text-3);}
.empty svg{width:36px;height:36px;fill:var(--border);margin-bottom:6px;}
.empty p{font-size:13px;font-weight:600;}
.empty small{font-size:12px;}

.modal-overlay{position:fixed;inset:0;background:rgba(10,15,28,.6);z-index:500;display:flex;align-items:center;justify-content:center;opacity:0;pointer-events:none;transition:opacity .18s;}
.modal-overlay.open{opacity:1;pointer-events:all;}
.modal-box{background:var(--surface);border-radius:10px;box-shadow:0 8px 40px rgba(0,0,0,.28);width:500px;max-width:calc(100vw - 24px);max-height:90vh;overflow-y:auto;transform:translateY(14px) scale(.98);transition:transform .18s,opacity .18s;opacity:0;}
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
.step-box{background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius-sm);padding:12px 14px;margin-top:10px;}
.step-title{font-size:10.5px;font-weight:800;text-transform:uppercase;letter-spacing:.8px;color:var(--text-3);margin-bottom:8px;}
.sec-input-row{display:flex;gap:6px;align-items:center;margin-bottom:6px;}
.sec-input-row input{flex:1;height:30px;padding:0 10px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:12.5px;background:var(--surface);color:var(--text);outline:none;}
.sec-input-row input:focus{border-color:var(--blue);}
.sec-input-row .sec-name-lbl{flex:1;height:30px;display:flex;align-items:center;padding:0 10px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:12.5px;background:var(--surface);color:var(--text);font-weight:600;}
.sec-rm-btn{width:24px;height:24px;border-radius:4px;border:none;background:var(--red-dim);color:var(--red);font-size:14px;cursor:pointer;display:flex;align-items:center;justify-content:center;flex-shrink:0;}
.sec-rm-btn:hover{background:var(--red);color:#fff;}
.sec-add-btn{display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:4px;font-size:11.5px;font-weight:700;cursor:pointer;border:1px dashed var(--blue);color:var(--blue);background:transparent;transition:all .12s;margin-top:4px;font-family:var(--font-ui);}
.sec-add-btn:hover{background:var(--blue-dim);}
.sec-option{display:flex;align-items:center;gap:10px;padding:8px 12px;border-radius:6px;border:2px solid var(--border);cursor:pointer;background:var(--surface-alt);transition:all .12s;margin-bottom:6px;}
.sec-option:hover{border-color:var(--green);}
.sec-option.selected{border-color:var(--green);background:var(--green-dim);}
.sec-option input[type=radio]{accent-color:var(--green);flex-shrink:0;}
.except-item{display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:5px;border:1px solid var(--border);cursor:pointer;background:var(--surface-alt);transition:background .1s,border-color .1s;margin-bottom:5px;}
.except-item:hover{border-color:var(--red);background:var(--red-dim);}
.except-item.checked{border-color:var(--red);background:var(--red-dim);}
.except-item input[type="checkbox"]{width:15px;height:15px;cursor:pointer;accent-color:var(--red);flex-shrink:0;}
.except-roll{font-family:var(--font-mono);background:var(--blue-dim);color:var(--blue);padding:1px 7px;border-radius:3px;font-size:11px;font-weight:700;flex-shrink:0;}
.except-sec{background:var(--purple-dim);color:var(--purple);padding:1px 7px;border-radius:3px;font-size:11px;font-weight:700;flex-shrink:0;}
.except-name{font-size:12.5px;font-weight:700;color:var(--text);}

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

<div class="main">
  <header class="topbar">
    <div><div class="topbar-title">Student Base</div><div class="topbar-sub">Students Inventory &amp; Management</div></div>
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
      <div><div class="page-title">Students Inventory</div><div class="page-sub">Manage enrolled students &mdash; Roll # is class-wide</div></div>
      <div class="action-btns">
        <a href="past.php" class="btn btn-outline">
          <svg viewBox="0 0 24 24"><path d="M13 3a9 9 0 00-9 9H1l3.89 3.89.07.14L9 12H6a7 7 0 107-7c-1.93 0-3.68.79-4.95 2.05L6.5 9.5A5 5 0 0113 5v5h-1.5l2 2 2-2H14V3h-1z"/></svg>
          Past Students
        </a>
        <button class="btn btn-primary" onclick="openModal('addModal')">
          <svg viewBox="0 0 24 24"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg>
          Add Student
        </button>
      </div>
    </div>

    <div class="class-pills-row">
      <div class="class-pills">
        <?php foreach ($classRows as $cr): ?>
          <a href="student.php?class=<?= urlencode($cr['name']) ?>"
             class="cpill <?= $activeClass===$cr['name']?'active':'' ?>">
            <?= htmlspecialchars($cr['name']) ?>
          </a>
        <?php endforeach; ?>
        <?php if ($mode !== 'none'): ?>
          <a href="student.php" class="cpill cpill-clear">&times; Clear</a>
        <?php endif; ?>
      </div>
      <button class="add-class-btn" onclick="openModal('addClassModal')">
        <svg viewBox="0 0 24 24" style="width:12px;height:12px;fill:currentColor"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg>
        Add Class
      </button>
    </div>

    <?php if ($mode === 'class'): ?>

      <?php if (count($activeSections) > 0): ?>
      <div class="sec-row">
        <span class="sec-lbl">Section:</span>
        <a href="student.php?class=<?= urlencode($activeClass) ?>"
           class="spill <?= $activeSection===''?'active':'' ?>">All</a>
        <?php foreach ($activeSections as $sec): ?>
          <a href="student.php?class=<?= urlencode($activeClass) ?>&section=<?= urlencode($sec) ?>"
             class="spill <?= $activeSection===$sec?'active':'' ?>"><?= htmlspecialchars($sec) ?></a>
        <?php endforeach; ?>
        <?php if ($delClass): ?>
          <div class="cls-action-btns">
            <button type="button" class="edit-cls-btn" onclick="openEditClassModal()">
              <svg viewBox="0 0 24 24" style="width:11px;height:11px;fill:currentColor"><path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04a1 1 0 000-1.41l-2.34-2.34a1 1 0 00-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"/></svg>
              Edit Class
            </button>
            <form method="POST" action="student.php" style="display:inline">
              <input type="hidden" name="action"   value="delete_class">
              <input type="hidden" name="class_id" value="<?= $delClass['id'] ?>">
              <input type="hidden" name="back_url" value="student.php">
              <button type="submit" class="del-cls-btn"
                onclick="return confirm('Delete class &quot;<?= htmlspecialchars(addslashes($activeClass)) ?>&quot;? All sections will also be deleted.')">
                <svg viewBox="0 0 24 24" style="width:11px;height:11px;fill:currentColor"><path d="M6 19a2 2 0 002 2h8a2 2 0 002-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>
                Delete Class
              </button>
            </form>
          </div>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <div class="inline-search">
        <svg viewBox="0 0 24 24"><path d="M15.5 14h-.79l-.28-.27A6.471 6.471 0 0016 9.5 6.5 6.5 0 109.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg>
        <input type="text" id="inlineSearch" placeholder="Search students by name..." autocomplete="off">
        <span class="isc" id="isCount"><?= $studentCount ?> students</span>
        <button class="isclear" id="isClear" onclick="clearIS()" title="Clear">&#10005;</button>
      </div>

    <?php else: ?>

      <div class="search-card">
        <form method="GET" action="student.php" class="search-row">
          <div class="sf"><label>Roll #</label>
            <input type="number" name="roll" placeholder="e.g. 5" value="<?= htmlspecialchars($search_roll) ?>" min="1">
          </div>
          <div class="sf"><label>Class</label>
            <select name="search_class">
              <option value="">All Classes</option>
              <?php foreach ($classRows as $cr): ?>
                <option value="<?= $cr['name'] ?>" <?= $search_cls===$cr['name']?'selected':'' ?>><?= $cr['name'] ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="sf"><label>Name</label>
            <input type="text" name="name" placeholder="Student name" value="<?= htmlspecialchars($search_name) ?>">
          </div>
          <div class="sf" style="justify-content:flex-end">
            <button type="submit" class="btn btn-primary" style="height:32px;margin-top:auto">
              <svg viewBox="0 0 24 24" style="fill:#fff;width:13px;height:13px"><path d="M15.5 14h-.79l-.28-.27A6.471 6.471 0 0016 9.5 6.5 6.5 0 109.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg>
              Search
            </button>
          </div>
          <?php if ($mode === 'search'): ?>
          <div class="sf" style="justify-content:flex-end">
            <a href="student.php" class="btn btn-outline" style="height:32px;margin-top:auto">Clear</a>
          </div>
          <?php endif; ?>
        </form>
      </div>

    <?php endif; ?>

  </div>

  <div class="scroll-zone">

    <?php if ($mode !== 'none'): ?>
      <div class="count-bar">
        <div class="count-left">
          <?php if ($mode === 'class'): ?>
            <b><?= htmlspecialchars($activeClass) ?></b>
            <?php if ($activeSection): ?> &rsaquo; <b><?= htmlspecialchars($activeSection) ?></b><?php endif; ?>
          <?php else: ?>Search Results<?php endif; ?>
          &nbsp;&mdash;&nbsp;<b id="visCount"><?= $studentCount ?></b> student<?= $studentCount!==1?'s':'' ?>
          <?php if ($mode === 'class' && count($activeSections) > 1 && !$activeSection): ?>
            <span style="font-size:10.5px;color:var(--text-3);font-weight:400;margin-left:8px;">(Roll # is class-wide across all sections)</span>
          <?php endif; ?>
        </div>
        <div class="count-right">
          <?php if ($mode === 'class' && !empty($students)): ?>
            <button class="promo-btn promo-fee" onclick="openModal('feeIncreaseModal')">
              <svg viewBox="0 0 24 24"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg>
              Increase Class Fee
            </button>
            <?php if ($nextClassForAll): ?>
            <button class="promo-btn promo-all" onclick="openModal('promoteAllModal')">
              <svg viewBox="0 0 24 24"><path d="M4 12l1.41 1.41L11 7.83V20h2V7.83l5.58 5.59L20 12l-8-8-8 8z"/></svg>
              Promote All
            </button>
            <button class="promo-btn promo-except" onclick="openExceptModal()">
              <svg viewBox="0 0 24 24"><path d="M4 12l1.41 1.41L11 7.83V20h2V7.83l5.58 5.59L20 12l-8-8-8 8z"/></svg>
              Promote Except...
            </button>
            <?php endif; ?>
          <?php endif; ?>
          <span style="font-size:11px;color:var(--text-3);">Active only</span>
        </div>
      </div>

      <div class="table-wrap">
        <?php if (empty($students)): ?>
          <div class="empty">
            <svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
            <p>No students found</p>
            <small><?= $mode==='class' ? "No active students in ".htmlspecialchars($activeClass).($activeSection?" - ".htmlspecialchars($activeSection):"") : "Try different search terms" ?></small>
          </div>
        <?php else: ?>
          <table>
            <thead>
              <tr>
                <th>Reg #</th><th>Roll #</th><th>Name</th><th>Father</th>
                <th>Gender</th><th>Contact</th><th>DOB</th>
                <th>Class</th><th>Section</th><th>Fee/Mo</th><th>Actions</th>
              </tr>
            </thead>
            <tbody id="stBody">
              <?php foreach ($students as $s): ?>
              <?php
                $waPhone = preg_replace('/[^0-9]/', '', $s['contact'] ?? '');
                if (strlen($waPhone) === 11 && $waPhone[0] === '0') $waPhone = '92' . substr($waPhone, 1);
                $waLink = $waPhone ? "https://wa.me/{$waPhone}" : '';
                $familyUrl = $backUrl . (strpos($backUrl, '?') !== false ? '&' : '?') . 'family=' . (int)$s['id'];
                $siblingCount = $siblingCountByStudentId[(int)$s['id']] ?? 0;
              ?>
              <tr data-n="<?= strtolower(htmlspecialchars($s['name'])) ?>"
                  data-f="<?= strtolower(htmlspecialchars($s['father_name'] ?? '')) ?>">
                <td><span class="reg-b"><?= intval($s['reg_no']) ?></span></td>
                <td><span class="roll-b"><?= intval($s['roll_no']) ?></span></td>
                <td class="td-name ncell"><?= htmlspecialchars($s['name']) ?></td>
                <td class="fcell"><?= htmlspecialchars($s['father_name'] ?: '—') ?></td>
                <td><?= htmlspecialchars($s['gender'] ?: '—') ?></td>
                <td><?= htmlspecialchars($s['contact'] ?: '—') ?></td>
                <td><?= $s['dob'] ? date('d M Y',strtotime($s['dob'])) : '—' ?></td>
                <td><?= htmlspecialchars($s['class_name'] ?: '—') ?></td>
                <td><?= $s['section_name'] ? '<span class="sec-b">'.htmlspecialchars($s['section_name']).'</span>' : '—' ?></td>
                <td>Rs <?= number_format($s['monthly_fee']) ?></td>
                <td>
                  <div class="act-btns">
                    <button class="abt abt-edit"
                      onclick='openEditModal(<?= $s["id"] ?>,<?= json_encode(["name"=>$s["name"],"father_name"=>$s["father_name"],"father_cnic"=>$s["father_cnic"]??"","contact"=>$s["contact"],"cnic_bform"=>$s["cnic_bform"],"gender"=>$s["gender"],"dob"=>$s["dob"],"class_name"=>$s["class_name"],"section_name"=>$s["section_name"]??"",'monthly_fee'=>$s["monthly_fee"]]) ?>)'>
                      <svg viewBox="0 0 24 24"><path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04a1 1 0 000-1.41l-2.34-2.34a1 1 0 00-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"/></svg>
                      Edit
                    </button>
                    <a class="abt abt-family" href="<?= htmlspecialchars($familyUrl) ?>" title="Brothers &amp; sisters (same Father CNIC)">
                      <svg viewBox="0 0 24 24"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg>
                      Family<span class="fam-badge"><?= $siblingCount ?></span>
                    </a>
                    <button class="abt abt-promote"
                      onclick="openPromoteSingle(<?= $s['id'] ?>,'<?= htmlspecialchars(addslashes($s['name'])) ?>','<?= htmlspecialchars($s['class_name']) ?>')">
                      <svg viewBox="0 0 24 24"><path d="M4 12l1.41 1.41L11 7.83V20h2V7.83l5.58 5.59L20 12l-8-8-8 8z"/></svg>
                      Promote
                    </button>
                    <form id="pf<?= $s['id'] ?>" method="POST" action="student.php" style="display:none">
                      <input type="hidden" name="action"     value="promote_student">
                      <input type="hidden" name="id"         value="<?= $s['id'] ?>">
                      <input type="hidden" name="to_section" id="pf<?= $s['id'] ?>_sec" value="">
                      <input type="hidden" name="back_url"   value="<?= htmlspecialchars($backUrl) ?>">
                    </form>
                    <button class="abt abt-complete"
                      onclick="openConfirm('Passed Out','&quot;<?= htmlspecialchars(addslashes($s['name'])) ?>&quot; has completed education?','ceForm<?= $s['id'] ?>','Confirm','var(--purple)')">
                      <svg viewBox="0 0 24 24"><path d="M12 3L1 9l11 6 9-4.91V17h2V9L12 3z"/></svg>
                      Passed Out
                    </button>
                    <form id="ceForm<?= $s['id'] ?>" method="POST" action="student.php" style="display:none">
                      <input type="hidden" name="action"   value="complete_education">
                      <input type="hidden" name="id"       value="<?= $s['id'] ?>">
                      <input type="hidden" name="back_url" value="<?= htmlspecialchars($backUrl) ?>">
                    </form>
                    <button class="abt abt-struck"
                      onclick="openConfirm('Struck Off','Remove &quot;<?= htmlspecialchars(addslashes($s['name'])) ?>&quot; from school?','soForm<?= $s['id'] ?>','Struck Off','var(--red)')">
                      <svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm5 11H7v-2h10v2z"/></svg>
                      Struck Off
                    </button>
                    <form id="soForm<?= $s['id'] ?>" method="POST" action="student.php" style="display:none">
                      <input type="hidden" name="action"   value="struck_off">
                      <input type="hidden" name="id"       value="<?= $s['id'] ?>">
                      <input type="hidden" name="back_url" value="<?= htmlspecialchars($backUrl) ?>">
                    </form>
                    <?php if ($waLink): ?>
                      <a class="abt abt-wa" href="<?= htmlspecialchars($waLink) ?>" target="_blank" title="Open WhatsApp chat">
                        <svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg>
                        WhatsApp
                      </a>
                    <?php else: ?>
                      <button class="abt abt-wa" type="button" style="opacity:.35;cursor:default" title="No phone number" onclick="return false;">
                        <svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.554 4.117 1.526 5.845L.057 23.492l5.842-1.532A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg>
                        WhatsApp
                      </button>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          <div id="noResult" style="display:none">
            <div class="empty">
              <svg viewBox="0 0 24 24"><path d="M15.5 14h-.79l-.28-.27A6.471 6.471 0 0016 9.5 6.5 6.5 0 109.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg>
              <p>No student found</p><small>Clear search to see all</small>
            </div>
          </div>
        <?php endif; ?>
      </div>

    <?php else: ?>
      <div class="table-wrap" style="border-radius:var(--radius);">
        <div class="empty">
          <svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
          <p>Select a class or search</p>
          <small>Click any class button above</small>
        </div>
      </div>
    <?php endif; ?>

  </div>
</div>

<!-- ADD CLASS MODAL -->
<div class="modal-overlay" id="addClassModal">
  <div class="modal-box" style="width:440px;">
    <div class="modal-head"><h3>Add New Class</h3><button class="modal-close" onclick="closeModal('addClassModal')">&#10005;</button></div>
    <div class="modal-body">
      <form method="POST" action="student.php">
        <input type="hidden" name="action" value="add_class">
        <div class="mf full" style="margin-bottom:14px;">
          <label>Class Name *</label>
          <input type="text" name="class_name" placeholder="e.g. Play-Group, Eleven" style="height:36px;padding:0 12px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:13px;background:var(--surface-alt);color:var(--text);outline:none;width:100%;" required>
        </div>
        <div class="step-box">
          <div class="step-title">Sections</div>
          <div id="secInputsContainer">
            <div class="sec-input-row">
              <input type="text" name="section_names[]" placeholder="e.g. A" value="A">
              <button type="button" class="sec-rm-btn" onclick="removeSec(this)">&#10005;</button>
            </div>
          </div>
          <button type="button" class="sec-add-btn" onclick="addSecInput()">
            <svg viewBox="0 0 24 24" style="width:12px;height:12px;fill:currentColor"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg> Add Section
          </button>
        </div>
        <div class="modal-foot">
          <button type="button" class="btn btn-outline" onclick="closeModal('addClassModal')">Cancel</button>
          <button type="submit" class="btn btn-primary">Add Class</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- EDIT CLASS MODAL -->
<div class="modal-overlay" id="editClassModal">
  <div class="modal-box" style="width:480px;">
    <div class="modal-head">
      <h3>Edit Class — <?= htmlspecialchars($activeClass) ?></h3>
      <button class="modal-close" onclick="closeModal('editClassModal')">&#10005;</button>
    </div>
    <div class="modal-body">
      <form method="POST" action="student.php" id="editClassForm">
        <input type="hidden" name="action"          value="edit_class">
        <input type="hidden" name="class_id"        value="<?= $delClass ? $delClass['id'] : '' ?>">
        <input type="hidden" name="back_url"        value="<?= htmlspecialchars($backUrl) ?>">
        <input type="hidden" name="delete_section_ids" id="ecDeleteSecIds" value="[]">

        <div class="mf full" style="margin-bottom:16px;">
          <label>Class Name *</label>
          <input type="text" name="new_class_name" id="ecClassName"
                 value="<?= htmlspecialchars($activeClass) ?>"
                 placeholder="e.g. Play-Group, Class Eight"
                 style="height:36px;padding:0 12px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:13px;background:var(--surface-alt);color:var(--text);outline:none;width:100%;" required>
        </div>

        <div class="step-box">
          <div class="step-title">Sections (existing)</div>
          <div id="ecExistingSecs">
            <?php foreach ($editClassSections as $es): ?>
            <div class="sec-input-row" data-sec-id="<?= $es['id'] ?>">
              <span class="sec-name-lbl"><?= htmlspecialchars($es['name']) ?></span>
              <button type="button" class="sec-rm-btn" onclick="removeExistingSec(this,<?= $es['id'] ?>)" title="Remove this section">&#10005;</button>
            </div>
            <?php endforeach; ?>
          </div>
          <div style="margin-top:10px;">
            <div class="step-title" style="margin-top:8px;">Add New Sections</div>
            <div id="ecNewSecsContainer"></div>
            <button type="button" class="sec-add-btn" onclick="addEditSecInput()">
              <svg viewBox="0 0 24 24" style="width:12px;height:12px;fill:currentColor"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg> Add Section
            </button>
          </div>
        </div>

        <div class="modal-foot">
          <button type="button" class="btn btn-outline" onclick="closeModal('editClassModal')">Cancel</button>
          <button type="submit" class="btn btn-primary" onclick="prepareEditClassSubmit()">Save Changes</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ADD STUDENT MODAL -->
<div class="modal-overlay" id="addModal">
  <div class="modal-box">
    <div class="modal-head"><h3>Add New Student</h3><button class="modal-close" onclick="closeModal('addModal')">&#10005;</button></div>
    <div class="modal-body">
      <form method="POST" action="student.php">
        <input type="hidden" name="action"   value="add_student">
        <input type="hidden" name="back_url" value="<?= htmlspecialchars($backUrl) ?>">
        <div class="mrow">
          <div class="mf full"><label>Full Name *</label><input type="text" name="name" placeholder="Student full name" required></div>
          <div class="mf"><label>Father Name</label><input type="text" name="father_name" placeholder="Father's name"></div>
          <div class="mf"><label>Father CNIC *</label><input type="text" name="father_cnic" class="cnic-input" placeholder="35201-1234567-1" maxlength="15" required>
            <small class="roll-note">Same Father CNIC links siblings automatically (Family button)</small></div>
          <div class="mf"><label>Contact</label><input type="text" name="contact" placeholder="03xx-xxxxxxx"></div>
          <div class="mf"><label>CNIC / B-Form #</label><input type="text" name="cnic_bform" class="cnic-input" placeholder="00000-0000000-0" maxlength="15"></div>
          <div class="mf"><label>Gender</label>
            <select name="gender"><option value="Male">Male</option><option value="Female">Female</option></select>
          </div>
          <div class="mf"><label>Date of Birth</label><input type="date" name="dob"></div>
          <div class="mf"><label>Class *</label>
            <select name="class_name" id="add_cls" onchange="loadSec('add_sec',this.value,'')" required>
              <option value="">-- Select Class --</option>
              <?php foreach ($classRows as $cr): ?>
                <option value="<?= $cr['name'] ?>" <?= $activeClass===$cr['name']?'selected':'' ?>><?= $cr['name'] ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mf"><label>Section</label>
            <select name="section_name" id="add_sec"><option value="">-- Select Class First --</option></select>
          </div>
          <div class="mf full">
            <label>Monthly Fee (Rs)</label>
            <input type="number" name="monthly_fee" placeholder="0" min="0" step="1" value="0">
            <small class="roll-note">Roll # is automatically assigned class-wide (e.g. 3rd student in Class 11 = Roll#3 regardless of section)</small>
          </div>
        </div>
        <div class="modal-foot">
          <button type="button" class="btn btn-outline" onclick="closeModal('addModal')">Cancel</button>
          <button type="submit" class="btn btn-primary">Add Student</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- EDIT STUDENT MODAL -->
<div class="modal-overlay" id="editModal">
  <div class="modal-box">
    <div class="modal-head"><h3>Edit Student</h3><button class="modal-close" onclick="closeModal('editModal')">&#10005;</button></div>
    <div class="modal-body">
      <form method="POST" action="student.php">
        <input type="hidden" name="action"   value="edit_student">
        <input type="hidden" name="id"       id="edit_id">
        <input type="hidden" name="back_url" value="<?= htmlspecialchars($backUrl) ?>">
        <div class="mrow">
          <div class="mf full"><label>Full Name *</label><input type="text" name="name" id="edit_name" required></div>
          <div class="mf"><label>Father Name</label><input type="text" name="father_name" id="edit_father"></div>
          <div class="mf"><label>Father CNIC</label><input type="text" name="father_cnic" id="edit_father_cnic" class="cnic-input" placeholder="35201-1234567-1" maxlength="15"></div>
          <div class="mf"><label>Contact</label><input type="text" name="contact" id="edit_contact"></div>
          <div class="mf"><label>CNIC / B-Form #</label><input type="text" name="cnic_bform" id="edit_cnic" class="cnic-input" maxlength="15"></div>
          <div class="mf"><label>Gender</label><select name="gender" id="edit_gender"><option value="Male">Male</option><option value="Female">Female</option></select></div>
          <div class="mf"><label>Date of Birth</label><input type="date" name="dob" id="edit_dob"></div>
          <div class="mf"><label>Class</label>
            <select name="class_name" id="edit_cls" onchange="loadSec('edit_sec',this.value,'')">
              <?php foreach ($classRows as $cr): ?><option value="<?= $cr['name'] ?>"><?= $cr['name'] ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="mf"><label>Section</label><select name="section_name" id="edit_sec"></select></div>
          <div class="mf full"><label>Monthly Fee (Rs)</label><input type="number" name="monthly_fee" id="edit_fee" min="0" step="1"></div>
        </div>
        <div class="modal-foot">
          <button type="button" class="btn btn-outline" onclick="closeModal('editModal')">Cancel</button>
          <button type="submit" class="btn btn-primary">Save Changes</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- PROMOTE SINGLE MODAL -->
<div class="modal-overlay" id="promoteSingleModal">
  <div class="modal-box" style="width:420px;">
    <div class="modal-head"><h3>Promote Student</h3><button class="modal-close" onclick="closeModal('promoteSingleModal')">&#10005;</button></div>
    <div class="modal-body">
      <p style="font-size:12.5px;color:var(--text-2);margin-bottom:4px;">Student: <strong id="psm_name"></strong></p>
      <p style="font-size:12px;color:var(--text-3);margin-bottom:12px;">Next class: <strong id="psm_next" style="color:var(--green)"></strong></p>
      <div class="step-box"><div class="step-title">Select section</div><div id="psm_secs"></div></div>
    </div>
    <div class="modal-foot">
      <button type="button" class="btn btn-outline" onclick="closeModal('promoteSingleModal')">Cancel</button>
      <button type="button" class="btn btn-green" onclick="submitPromoteSingle()">
        <svg viewBox="0 0 24 24" style="width:13px;height:13px;fill:#fff"><path d="M4 12l1.41 1.41L11 7.83V20h2V7.83l5.58 5.59L20 12l-8-8-8 8z"/></svg> Promote
      </button>
    </div>
  </div>
</div>

<!-- PROMOTE ALL MODAL -->
<div class="modal-overlay" id="promoteAllModal">
  <div class="modal-box" style="width:440px;">
    <div class="modal-head"><h3>Promote All Students</h3><button class="modal-close" onclick="closeModal('promoteAllModal')">&#10005;</button></div>
    <div class="modal-body">
      <p style="font-size:12.5px;color:var(--text-2);margin-bottom:4px;">Promote all <b><?= $studentCount ?></b> students</p>
      <p style="font-size:12px;color:var(--text-3);margin-bottom:12px;">Next class: <strong style="color:var(--green)"><?= htmlspecialchars($nextClassForAll) ?></strong></p>
      <div class="step-box">
        <div class="step-title">Which section will all students go to?</div>
        <div id="pam_secs">
          <?php foreach ($nextSectionsForAll as $i => $sec): ?>
            <div class="sec-option <?= $i===0?'selected':'' ?>" onclick="selSec(this)">
              <input type="radio" name="pam_radio" value="<?= $sec ?>" <?= $i===0?'checked':'' ?>>
              <span style="font-weight:700;font-size:13px;">Section <?= $sec ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <div class="modal-foot">
      <button type="button" class="btn btn-outline" onclick="closeModal('promoteAllModal')">Cancel</button>
      <form method="POST" action="student.php" id="promoteAllForm">
        <input type="hidden" name="action"     value="promote_all">
        <input type="hidden" name="class_name" value="<?= htmlspecialchars($activeClass) ?>">
        <input type="hidden" name="skip_ids"   value="[]">
        <input type="hidden" name="to_section" id="pam_sec_input" value="<?= htmlspecialchars($nextSectionsForAll[0] ?? 'A') ?>">
        <input type="hidden" name="back_url"   value="<?= htmlspecialchars($backUrl) ?>">
        <button type="submit" class="btn btn-green" onclick="syncPamSec()">
          <svg viewBox="0 0 24 24" style="width:13px;height:13px;fill:#fff"><path d="M4 12l1.41 1.41L11 7.83V20h2V7.83l5.58 5.59L20 12l-8-8-8 8z"/></svg> Promote All
        </button>
      </form>
    </div>
  </div>
</div>

<!-- INCREASE CLASS FEE MODAL -->
<div class="modal-overlay" id="feeIncreaseModal">
  <div class="modal-box" style="width:440px;">
    <div class="modal-head"><h3>Increase Class Fee</h3><button class="modal-close" onclick="closeModal('feeIncreaseModal')">&#10005;</button></div>
    <form method="POST" action="student.php" id="feeIncreaseForm">
      <input type="hidden" name="action"     value="increase_class_fee">
      <input type="hidden" name="class_name" value="<?= htmlspecialchars($activeClass) ?>">
      <input type="hidden" name="back_url"   value="<?= htmlspecialchars($backUrl) ?>">
      <div class="modal-body">
        <p style="font-size:12.5px;color:var(--text-2);margin-bottom:4px;">
          Apply fee change to all <b><?= $studentCount ?></b> active student(s) in <b><?= htmlspecialchars($activeClass) ?></b>
        </p>
        <p style="font-size:11.5px;color:var(--text-3);margin-bottom:14px;">
          Each student's monthly fee will be adjusted by this amount. Use a negative value to decrease fees.
        </p>
        <div class="mf full" style="margin-bottom:0;">
          <label>Amount (Rs)</label>
          <input type="number" name="fee_amount" id="fee_amount_input" min="-999999" step="1" placeholder="e.g. 1000" required autofocus>
        </div>
      </div>
      <div class="modal-foot">
        <button type="button" class="btn btn-outline" onclick="closeModal('feeIncreaseModal')">Cancel</button>
        <button type="submit" class="btn btn-primary" onclick="return confirmFeeIncrease(event)">
          <svg viewBox="0 0 24 24" style="width:13px;height:13px;fill:#fff"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg>
          Apply to All
        </button>
      </div>
    </form>
  </div>
</div>

<!-- PROMOTE EXCEPT MODAL -->
<div class="modal-overlay" id="exceptModal">
  <div class="modal-box" style="width:520px;">
    <div class="modal-head"><h3>Promote All — Except Selected</h3><button class="modal-close" onclick="closeModal('exceptModal')">&#10005;</button></div>
    <div class="modal-body">
      <div id="ex_step1">
        <p style="font-size:12px;color:var(--text-2);margin-bottom:4px;">Tick students you do <strong style="color:var(--red)">NOT want to promote</strong>:</p>
        <p style="font-size:11px;color:var(--text-3);margin-bottom:10px;" id="ex_counter">0 selected</p>
        <div id="ex_list" style="max-height:280px;overflow-y:auto;padding-right:4px;"></div>
        <div style="margin-top:12px;display:flex;justify-content:flex-end;">
          <button type="button" class="btn btn-primary" onclick="ex_step2()">Next: Choose Section &rarr;</button>
        </div>
      </div>
      <div id="ex_step2" style="display:none;">
        <p style="font-size:12.5px;color:var(--text-2);margin-bottom:4px;"><strong id="ex_count2"></strong> students will be promoted</p>
        <p style="font-size:12px;color:var(--text-3);margin-bottom:12px;">Next class: <strong style="color:var(--green)"><?= htmlspecialchars($nextClassForAll) ?></strong></p>
        <div class="step-box">
          <div class="step-title">Which section for promoted students?</div>
          <div id="ex_secs">
            <?php foreach ($nextSectionsForAll as $i => $sec): ?>
              <div class="sec-option <?= $i===0?'selected':'' ?>" onclick="selSec(this)">
                <input type="radio" name="ex_radio" value="<?= $sec ?>" <?= $i===0?'checked':'' ?>>
                <span style="font-weight:700;font-size:13px;">Section <?= $sec ?></span>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    </div>
    <div class="modal-foot" id="ex_foot2" style="display:none;">
      <button type="button" class="btn btn-outline" onclick="ex_back()">&larr; Back</button>
      <form method="POST" action="student.php" id="exceptForm">
        <input type="hidden" name="action"     value="promote_all">
        <input type="hidden" name="class_name" value="<?= htmlspecialchars($activeClass) ?>">
        <input type="hidden" name="skip_ids"   id="ex_skip_ids"  value="[]">
        <input type="hidden" name="to_section" id="ex_sec_input" value="<?= htmlspecialchars($nextSectionsForAll[0] ?? 'A') ?>">
        <input type="hidden" name="back_url"   value="<?= htmlspecialchars($backUrl) ?>">
        <button type="submit" class="btn btn-green" onclick="syncExSec()" id="ex_submit_btn">
          <svg viewBox="0 0 24 24" style="width:13px;height:13px;fill:#fff"><path d="M4 12l1.41 1.41L11 7.83V20h2V7.83l5.58 5.59L20 12l-8-8-8 8z"/></svg>
          <span id="ex_submit_lbl">Promote</span>
        </button>
      </form>
    </div>
  </div>
</div>

<!-- FAMILY MODAL -->
<div class="modal-overlay" id="familyModal">
  <div class="modal-box family-modal-box">
    <div class="modal-head">
      <h3>Family Members</h3>
      <a href="<?= htmlspecialchars($backUrl) ?>" class="modal-close" title="Close">&times;</a>
    </div>
    <div class="modal-body">
      <?php if ($familyBundle): ?>
        <?php
          $anchor = $familyBundle['anchor'];
          $members = $familyBundle['members'];
          $anchorId = (int)$anchor['id'];
          $anchorGender = $anchor['gender'] ?? 'Male';
          $displayCnic = formatCnicInput($anchor['father_cnic'] ?? '');
          $totalFam = $members['total_active'] + $members['total_past'];
          $siblingsInSchool = max(0, $members['total_active'] - 1);
        ?>
        <div class="family-hero">
          <div class="family-hero-title">Father / Guardian</div>
          <div class="family-hero-name"><?= htmlspecialchars($anchor['father_name'] ?: '—') ?></div>
          <div class="family-hero-meta">
            <span><strong>CNIC:</strong> <?= $familyBundle['has_cnic'] ? htmlspecialchars($displayCnic) : '— Not set —' ?></span>
            <span><strong>Student:</strong> <?= htmlspecialchars($anchor['name']) ?></span>
          </div>
        </div>

        <?php if (!$familyBundle['has_cnic']): ?>
          <div class="family-empty">
            <svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg>
            <p>Please add Father CNIC to link siblings automatically.</p>
            <small>Edit the student and enter Father CNIC — students with the same CNIC will be linked as siblings.</small>
          </div>
        <?php else: ?>
          <div class="family-stats">
            <div class="family-stat"><div class="family-stat-n"><?= $totalFam ?></div><div class="family-stat-l">Total Family</div></div>
            <div class="family-stat"><div class="family-stat-n" style="color:var(--green)"><?= $members['total_active'] ?></div><div class="family-stat-l">In School</div></div>
            <div class="family-stat"><div class="family-stat-n" style="color:var(--amber)"><?= $members['total_past'] ?></div><div class="family-stat-l">Left / Passed</div></div>
          </div>

          <div class="family-section">
            <div class="family-section-title">Currently Enrolled <span class="fsb"><?= $members['total_active'] ?></span></div>
            <?php if (empty($members['active'])): ?>
              <div class="family-empty" style="padding:16px;"><small>No active students found for this CNIC.</small></div>
            <?php else: ?>
              <table class="family-table">
                <thead><tr><th>Relation</th><th>Name</th><th>Reg#</th><th>Class</th><th>Section</th><th>Status</th></tr></thead>
                <tbody>
                  <?php foreach ($members['active'] as $m):
                    $isSelf = (int)$m['id'] === $anchorId;
                    $rel = siblingRelation($anchorGender, $m['gender'] ?? '', $anchorId, (int)$m['id']);
                  ?>
                  <tr class="<?= $isSelf ? 'row-self' : '' ?>">
                    <td><span class="rel-badge <?= $isSelf ? 'self' : '' ?>"><?= $rel ?></span></td>
                    <td class="td-name"><?= htmlspecialchars($m['name']) ?></td>
                    <td><span class="reg-b"><?= intval($m['reg_no']) ?></span></td>
                    <td><?= htmlspecialchars($m['class_name'] ?: '—') ?></td>
                    <td><?= $m['section_name'] ? htmlspecialchars($m['section_name']) : '—' ?></td>
                    <td><span class="status-active">In School</span></td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>

          <div class="family-section">
            <div class="family-section-title">Left School / Passed Out <span class="fsb"><?= $members['total_past'] ?></span></div>
            <?php if (empty($members['past'])): ?>
              <div class="family-empty" style="padding:16px;"><small>No past records found.</small></div>
            <?php else: ?>
              <table class="family-table">
                <thead><tr><th>Relation</th><th>Name</th><th>Reg#</th><th>Last Class</th><th>Date</th><th>Status</th></tr></thead>
                <tbody>
                  <?php foreach ($members['past'] as $m):
                    $rel = siblingRelation($anchorGender, $m['gender'] ?? '', $anchorId, 0);
                    $isCompleted = ($m['reason'] ?? '') === 'Completed';
                    $statusClass = $isCompleted ? 'status-past' : 'status-struck';
                    $statusLabel = $isCompleted ? 'Passed Out' : 'Struck Off';
                    $leftDate = $m['struck_off_date'] ? date('d M Y', strtotime($m['struck_off_date'])) : '—';
                  ?>
                  <tr>
                    <td><span class="rel-badge"><?= $rel ?></span></td>
                    <td class="td-name"><?= htmlspecialchars($m['name']) ?></td>
                    <td><span class="reg-b"><?= intval($m['reg_no']) ?></span></td>
                    <td><?= htmlspecialchars($m['class_name'] ?: '—') ?><?= $m['section_name'] ? ' ('.htmlspecialchars($m['section_name']).')' : '' ?></td>
                    <td><?= $leftDate ?></td>
                    <td><span class="<?= $statusClass ?>"><?= $statusLabel ?></span></td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>

          <?php if ($siblingsInSchool > 0): ?>
            <p style="font-size:11.5px;color:var(--text-3);margin-top:4px;"><?= $siblingsInSchool ?> brother(s)/sister(s) are currently enrolled in school</p>
          <?php endif; ?>
        <?php endif; ?>
      <?php else: ?>
        <div class="family-empty">
          <p>Student not found.</p>
        </div>
      <?php endif; ?>
    </div>
    <div class="modal-foot">
      <a href="<?= htmlspecialchars($backUrl) ?>" class="btn btn-outline">Close</a>
      <?php if ($familyBundle && !$familyBundle['has_cnic']): ?>
        <?php $fa = $familyBundle['anchor']; ?>
        <button type="button" class="btn btn-primary" onclick='closeFamilyAndEdit(<?= (int)$fa['id'] ?>, <?= json_encode(["name"=>$fa["name"],"father_name"=>$fa["father_name"],"father_cnic"=>$fa["father_cnic"]??"","contact"=>$fa["contact"],"cnic_bform"=>$fa["cnic_bform"],"gender"=>$fa["gender"],"dob"=>$fa["dob"],"class_name"=>$fa["class_name"],"section_name"=>$fa["section_name"]??"",'monthly_fee'=>$fa["monthly_fee"]]) ?>)'>Add Father CNIC</button>
      <?php endif; ?>
    </div>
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
const sectionsByClass = <?= json_encode($sectionsByClass) ?>;
const allClasses      = <?= json_encode($allClasses) ?>;
const allStudents     = <?= json_encode(array_map(fn($s)=>['id'=>(int)$s['id'],'roll_no'=>$s['roll_no'],'name'=>$s['name'],'section_name'=>$s['section_name']??''],$students)) ?>;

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

/* Section helpers */
function loadSec(selectId,clsName,currentVal){
  const sel=document.getElementById(selectId);if(!sel)return;
  const secs=sectionsByClass[clsName]||['A'];
  sel.innerHTML=secs.map(s=>`<option value="${s}" ${s===currentVal?'selected':''}>${s}</option>`).join('');
}
function selSec(el){
  el.closest('div').querySelectorAll('.sec-option').forEach(o=>o.classList.remove('selected'));
  el.classList.add('selected');el.querySelector('input[type=radio]').checked=true;
}
function getCheckedSec(name){const r=document.querySelector(`input[name="${name}"]:checked`);return r?r.value:'A';}

/* Pre-load sections for add modal if class active */
(function(){const ac=document.getElementById('add_cls');if(ac&&ac.value)loadSec('add_sec',ac.value,'<?= htmlspecialchars($activeSection) ?>');})();

/* Edit modal */
function openEditModal(id,data){
  document.getElementById('edit_id').value=id;
  document.getElementById('edit_name').value=data.name||'';
  document.getElementById('edit_father').value=data.father_name||'';
  document.getElementById('edit_father_cnic').value=data.father_cnic||'';
  document.getElementById('edit_contact').value=data.contact||'';
  document.getElementById('edit_cnic').value=data.cnic_bform||'';
  document.getElementById('edit_gender').value=data.gender||'Male';
  document.getElementById('edit_dob').value=data.dob||'';
  document.getElementById('edit_cls').value=data.class_name||'';
  document.getElementById('edit_fee').value=data.monthly_fee||0;
  loadSec('edit_sec',data.class_name||'',data.section_name||'');
  formatCnicField(document.getElementById('edit_father_cnic'));
  formatCnicField(document.getElementById('edit_cnic'));
  openModal('editModal');
}

function closeFamilyAndEdit(id, data) {
  if (window.history && window.history.replaceState) {
    window.history.replaceState(null, '', <?= json_encode($backUrl) ?>);
  }
  closeModal('familyModal');
  openEditModal(id, data);
}

function formatCnicField(el) {
  if (!el) return;
  const d = el.value.replace(/\D/g, '').slice(0, 13);
  if (d.length > 12) el.value = d.slice(0, 5) + '-' + d.slice(5, 12) + '-' + d.slice(12);
  else if (d.length > 5) el.value = d.slice(0, 5) + '-' + d.slice(5);
  else el.value = d;
}

document.querySelectorAll('.cnic-input').forEach(el => {
  el.addEventListener('input', () => formatCnicField(el));
});

<?php if ($familyViewId > 0): ?>
openModal('familyModal');
<?php endif; ?>

/* Add class sections */
function addSecInput(){
  const c=document.getElementById('secInputsContainer');
  const row=document.createElement('div');row.className='sec-input-row';
  row.innerHTML=`<input type="text" name="section_names[]" placeholder="e.g. B"><button type="button" class="sec-rm-btn" onclick="removeSec(this)">&#10005;</button>`;
  c.appendChild(row);row.querySelector('input').focus();
}
function removeSec(btn){
  if(document.querySelectorAll('#secInputsContainer .sec-input-row').length<=1){toast('Minimum one section required.','err');return;}
  btn.closest('.sec-input-row').remove();
}

/* ── EDIT CLASS MODAL ── */
let _ecDeleteIds = [];
function openEditClassModal() {
  _ecDeleteIds = [];
  document.getElementById('ecDeleteSecIds').value = '[]';
  document.getElementById('ecNewSecsContainer').innerHTML = '';
  // Restore removed existing sections (in case modal was opened before)
  document.querySelectorAll('#ecExistingSecs .sec-input-row').forEach(r => r.style.display = 'flex');
  openModal('editClassModal');
}
function removeExistingSec(btn, secId) {
  const row = btn.closest('.sec-input-row');
  // Check if it's the only section left visible
  const visible = [...document.querySelectorAll('#ecExistingSecs .sec-input-row')].filter(r => r.style.display !== 'none');
  const newSecs = document.querySelectorAll('#ecNewSecsContainer .sec-input-row');
  if (visible.length <= 1 && newSecs.length === 0) {
    toast('At least one section is required.', 'err');
    return;
  }
  row.style.display = 'none';
  if (!_ecDeleteIds.includes(secId)) _ecDeleteIds.push(secId);
}
function addEditSecInput() {
  const c = document.getElementById('ecNewSecsContainer');
  const row = document.createElement('div');
  row.className = 'sec-input-row';
  row.innerHTML = `<input type="text" name="section_names[]" placeholder="e.g. C"><button type="button" class="sec-rm-btn" onclick="this.closest('.sec-input-row').remove()">&#10005;</button>`;
  c.appendChild(row);
  row.querySelector('input').focus();
}
function prepareEditClassSubmit() {
  document.getElementById('ecDeleteSecIds').value = JSON.stringify(_ecDeleteIds);
}

/* Promote single */
let _psm_id=null,_psm_nextCls='';
function openPromoteSingle(id,name,currentCls){
  const idx=allClasses.indexOf(currentCls);
  if(idx===-1||idx>=allClasses.length-1){toast('Already in highest class.','err');return;}
  _psm_id=id;_psm_nextCls=allClasses[idx+1];
  document.getElementById('psm_name').textContent=name;
  document.getElementById('psm_next').textContent=_psm_nextCls;
  const secs=sectionsByClass[_psm_nextCls]||['A'];
  document.getElementById('psm_secs').innerHTML=secs.map((s,i)=>`
    <div class="sec-option ${i===0?'selected':''}" onclick="selSec(this)">
      <input type="radio" name="psm_radio" value="${s}" ${i===0?'checked':''}>
      <span style="font-weight:700;font-size:13px;">Section ${s}</span>
    </div>`).join('');
  openModal('promoteSingleModal');
}
function submitPromoteSingle(){
  const sec=getCheckedSec('psm_radio');
  document.getElementById('pf'+_psm_id+'_sec').value=sec;
  document.getElementById('pf'+_psm_id).submit();
  closeModal('promoteSingleModal');
}

/* Promote all */
function syncPamSec(){document.getElementById('pam_sec_input').value=getCheckedSec('pam_radio');}

/* Bulk fee increase */
function confirmFeeIncrease(e){
  e.preventDefault();
  const amt=parseFloat(document.getElementById('fee_amount_input').value);
  if(!amt||amt===0){toast('Enter a non-zero amount.','err');return false;}
  const cls=<?= json_encode($activeClass) ?>;
  const n=<?= (int)$studentCount ?>;
  const sign=amt>0?'+':'';
  const verb=amt>0?'increase':'decrease';
  openConfirm(
    'Confirm Fee Change',
    `Apply <b>Rs ${sign}${Math.abs(amt).toLocaleString()}</b> ${verb} to monthly fee of <b>${n}</b> student(s) in <b>${cls}</b>?`,
    'feeIncreaseForm',
    'Apply to All',
    'var(--blue)'
  );
  return false;
}

/* Promote except */
function openExceptModal(){
  const list=document.getElementById('ex_list');
  list.innerHTML=allStudents.map(s=>`
    <label class="except-item" id="ei_${s.id}">
      <input type="checkbox" value="${s.id}" onchange="syncExCb(this)">
      <span class="except-roll">Roll# ${s.roll_no}</span>
      ${s.section_name?`<span class="except-sec">${s.section_name}</span>`:''}
      <span class="except-name">${s.name}</span>
    </label>`).join('');
  document.getElementById('ex_step1').style.display='block';
  document.getElementById('ex_step2').style.display='none';
  document.getElementById('ex_foot2').style.display='none';
  updateExCounter();
  openModal('exceptModal');
}
function syncExCb(cb){cb.closest('.except-item').classList.toggle('checked',cb.checked);updateExCounter();}
function updateExCounter(){
  const n=document.querySelectorAll('#ex_list input:checked').length;
  const total=allStudents.length;
  document.getElementById('ex_counter').textContent=n===0?`0 selected — all ${total} will be promoted`:`${n} skipped, ${total-n} will be promoted`;
}
function ex_step2(){
  const skipIds=[...document.querySelectorAll('#ex_list input:checked')].map(i=>parseInt(i.value));
  const toPromo=allStudents.filter(s=>!skipIds.includes(s.id));
  if(!toPromo.length){toast('No students to promote.','err');return;}
  document.getElementById('ex_count2').textContent=toPromo.length;
  document.getElementById('ex_submit_lbl').textContent=`Promote ${toPromo.length}`;
  document.getElementById('ex_step1').style.display='none';
  document.getElementById('ex_step2').style.display='block';
  document.getElementById('ex_foot2').style.display='flex';
}
function ex_back(){
  document.getElementById('ex_step1').style.display='block';
  document.getElementById('ex_step2').style.display='none';
  document.getElementById('ex_foot2').style.display='none';
}
function syncExSec(){
  const skipIds=[...document.querySelectorAll('#ex_list input:checked')].map(i=>parseInt(i.value));
  document.getElementById('ex_skip_ids').value=JSON.stringify(skipIds);
  document.getElementById('ex_sec_input').value=getCheckedSec('ex_radio');
}

/* Inline search */
const isInput=document.getElementById('inlineSearch');
const isClear=document.getElementById('isClear');
const isCount=document.getElementById('isCount');
const visCount=document.getElementById('visCount');
if(isInput){
  document.querySelectorAll('#stBody tr').forEach(row=>{
    const nc=row.querySelector('.ncell'),fc=row.querySelector('.fcell');
    if(nc)nc.dataset.raw=nc.textContent;
    if(fc)fc.dataset.raw=fc.textContent;
  });
  isInput.addEventListener('input',()=>{
    const q=isInput.value.trim().toLowerCase();
    let v=0;
    document.querySelectorAll('#stBody tr').forEach(row=>{
      const match=!q||row.dataset.n.includes(q)||row.dataset.f.includes(q);
      row.classList.toggle('s-hidden',!match);
      if(match){
        v++;
        const nc=row.querySelector('.ncell'),fc=row.querySelector('.fcell');
        if(nc)nc.innerHTML=hl(nc.dataset.raw,q);
        if(fc)fc.innerHTML=hl(fc.dataset.raw,q);
      }
    });
    if(isCount)isCount.textContent=v+' students';
    if(visCount)visCount.textContent=v;
    const noR=document.getElementById('noResult');
    if(noR)noR.style.display=v===0?'block':'none';
    if(isClear)isClear.classList.toggle('vis',q.length>0);
  });
}
function hl(text,q){if(!q)return text;return text.replace(new RegExp('('+q.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')+')','gi'),'<mark>$1</mark>');}
function clearIS(){if(isInput){isInput.value='';isInput.dispatchEvent(new Event('input'));isInput.focus();}}

/* Keyboard shortcuts */
const SC={F1:'dashboard.php',F2:'student.php',F3:'employee.php',F4:'fee.php',F5:'polio.php',F6:'record.php',F7:'attendance.php',F8:'results.php',F9:'expenses.php',F10:'change.php',F11:'logout.php'};
document.addEventListener('keydown',e=>{
  if(['INPUT','TEXTAREA','SELECT'].includes(document.activeElement.tagName))return;
  if(e.key==='Escape'){document.querySelectorAll('.modal-overlay.open').forEach(m=>m.classList.remove('open'));closeConfirm();return;}
  if(e.key==='n'||e.key==='N'){openModal('addModal');return;}
  if(SC[e.key]){e.preventDefault();location.href=SC[e.key];}
});
</script>
</body>
</html>