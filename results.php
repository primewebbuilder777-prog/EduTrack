<?php
// results.php — Complete Results & Exam Management System
require_once __DIR__ . '/logic/license.php';
lic_gate();
require_once(__DIR__ . '/logic/connection.php');
session_start();
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$user     = $_SESSION['fullname'] ?? 'Admin';
$initials = strtoupper(mb_substr(trim($user), 0, 2));
$today    = date('Y-m-d');

// Ensure results tables exist
$conn->exec("CREATE TABLE IF NOT EXISTS exams (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    name        TEXT NOT NULL,
    year        INTEGER NOT NULL,
    class_name  TEXT NOT NULL,
    subjects    TEXT NOT NULL DEFAULT '[]',
    total_marks INTEGER DEFAULT 100,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");
$conn->exec("CREATE TABLE IF NOT EXISTS exam_results (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    exam_id    INTEGER NOT NULL,
    student_id INTEGER NOT NULL,
    marks      TEXT NOT NULL DEFAULT '{}',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (exam_id) REFERENCES exams(id) ON DELETE CASCADE
)");

// Add missing columns safely
$examCols = [];
foreach ($conn->query("PRAGMA table_info(exams)") as $r) $examCols[] = $r['name'];
if (!in_array('section_name',    $examCols)) $conn->exec("ALTER TABLE exams ADD COLUMN section_name TEXT DEFAULT ''");
if (!in_array('subjects_config', $examCols)) $conn->exec("ALTER TABLE exams ADD COLUMN subjects_config TEXT DEFAULT '{}'");
if (!in_array('exam_date',       $examCols)) $conn->exec("ALTER TABLE exams ADD COLUMN exam_date TEXT DEFAULT ''");

$resCols = [];
foreach ($conn->query("PRAGMA table_info(exam_results)") as $r) $resCols[] = $r['name'];
if (!in_array('notify_sent', $resCols)) $conn->exec("ALTER TABLE exam_results ADD COLUMN notify_sent INTEGER DEFAULT 0");

// Add original_student_id to past_students if missing
$psCols = [];
foreach ($conn->query("PRAGMA table_info(past_students)") as $r) $psCols[] = $r['name'];
if (!in_array('original_student_id', $psCols)) {
    $conn->exec("ALTER TABLE past_students ADD COLUMN original_student_id INTEGER DEFAULT NULL");
}

// Classes + Sections
$classRows  = $conn->query("SELECT * FROM classes ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
$allClasses = array_column($classRows, 'name');
$secRows    = $conn->query("SELECT s.*, c.name as class_name FROM sections s JOIN classes c ON c.id=s.class_id ORDER BY s.name")->fetchAll(PDO::FETCH_ASSOC);
$sectionsByClass = [];
foreach ($secRows as $sr) $sectionsByClass[$sr['class_name']][] = $sr['name'];

// ─────────────────────────────────────────────────────────────────────────
// HELPER: Fetch student info by ID (checks active + past_students both ways)
// ─────────────────────────────────────────────────────────────────────────
function getStudentInfo(PDO $conn, int $sid): array {
    // 1. Check active students first
    $st = $conn->prepare("SELECT id, name, roll_no, father_name, section_name, contact FROM students WHERE id=?");
    $st->execute([$sid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row && !empty(trim($row['name']))) return $row;

    // 2. Check past_students by original_student_id (promoted/struck-off)
    $st = $conn->prepare("SELECT id, name, roll_no, father_name, section_name, contact FROM past_students WHERE original_student_id=? ORDER BY id DESC LIMIT 1");
    $st->execute([$sid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row && !empty(trim($row['name']))) return $row;

    // 3. Fallback: past_students where id = student_id (old records before original_student_id existed)
    $st = $conn->prepare("SELECT id, name, roll_no, father_name, section_name, contact FROM past_students WHERE id=? LIMIT 1");
    $st->execute([$sid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row && !empty(trim($row['name']))) return $row;

    // 4. Nothing found — return placeholder (never show "Student #ID" from SQL)
    return [
        'id'           => $sid,
        'name'         => '',   // blank triggers JS fallback
        'roll_no'      => null,
        'father_name'  => '',
        'section_name' => '',
        'contact'      => '',
    ];
}

// ─────────────────────────────────────────────────────────────────────────
// AJAX / JSON ENDPOINTS
// ─────────────────────────────────────────────────────────────────────────

// get_students — for NEW exam creation only (active students in a class)
if (isset($_GET['get_students'])) {
    header('Content-Type: application/json');
    $cls = trim($_GET['class'] ?? '');
    $sec = trim($_GET['section'] ?? '');
    $where = ["status='active'", "class_name=?"];
    $params = [$cls];
    if ($sec !== '') { $where[] = "section_name=?"; $params[] = $sec; }
    $st = $conn->prepare("SELECT id, name, roll_no, father_name, section_name, contact FROM students WHERE " . implode(' AND ', $where) . " ORDER BY CAST(roll_no AS INTEGER)");
    $st->execute($params);
    echo json_encode($st->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

// get_exam — loads exam + results
// FIX: Use PHP-level getStudentInfo() so ALL student name lookups go through
//      one robust function instead of complex multi-COALESCE SQL.
if (isset($_GET['get_exam'])) {
    header('Content-Type: application/json');
    $eid = (int)$_GET['exam_id'];
    $exam = $conn->prepare("SELECT * FROM exams WHERE id=?");
    $exam->execute([$eid]);
    $examRow = $exam->fetch(PDO::FETCH_ASSOC);
    if (!$examRow) { echo json_encode(['ok'=>false]); exit; }
    $examRow['subjects']        = json_decode($examRow['subjects'],        true) ?: [];
    $examRow['subjects_config'] = json_decode($examRow['subjects_config'] ?? '{}', true) ?: [];

    // Load raw exam_results
    $rs = $conn->prepare("SELECT id as result_id, student_id, marks, notify_sent FROM exam_results WHERE exam_id=? ORDER BY id");
    $rs->execute([$eid]);
    $rawResults = $rs->fetchAll(PDO::FETCH_ASSOC);

    // Enrich each result with student info via robust lookup
    $results = [];
    foreach ($rawResults as $r) {
        $r['marks'] = json_decode($r['marks'], true) ?: [];
        $info = getStudentInfo($conn, (int)$r['student_id']);
        $r['name']         = $info['name'];
        $r['roll_no']      = $info['roll_no'];
        $r['father_name']  = $info['father_name'];
        $r['section_name'] = $info['section_name'];
        $r['contact']      = $info['contact'];
        $results[] = $r;
    }

    // Sort by roll_no
    usort($results, function($a, $b) {
        $ra = (int)($a['roll_no'] ?? 0);
        $rb = (int)($b['roll_no'] ?? 0);
        return $ra <=> $rb;
    });

    // Also load current active students in that class (for adding new entries)
    $where = ["status='active'", "class_name=?"];
    $params = [$examRow['class_name']];
    if ($examRow['section_name'] !== '') { $where[] = "section_name=?"; $params[] = $examRow['section_name']; }
    $st = $conn->prepare("SELECT id, name, roll_no, father_name, section_name, contact FROM students WHERE " . implode(' AND ', $where) . " ORDER BY CAST(roll_no AS INTEGER)");
    $st->execute($params);
    $activeStudents = $st->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(['ok'=>true,'exam'=>$examRow,'results'=>$results,'active_students'=>$activeStudents]);
    exit;
}

if (isset($_GET['student_history'])) {
    header('Content-Type: application/json');
    $sid = (int)$_GET['sid'];

    // Use robust lookup
    $info = getStudentInfo($conn, $sid);
    // Also try to get full student record for history display
    $st = $conn->prepare("SELECT * FROM students WHERE id=?");
    $st->execute([$sid]);
    $student = $st->fetch(PDO::FETCH_ASSOC);
    if (!$student) {
        $st = $conn->prepare("SELECT * FROM past_students WHERE original_student_id=? ORDER BY id DESC LIMIT 1");
        $st->execute([$sid]);
        $student = $st->fetch(PDO::FETCH_ASSOC);
    }
    if (!$student) {
        $st = $conn->prepare("SELECT * FROM past_students WHERE id=?");
        $st->execute([$sid]);
        $student = $st->fetch(PDO::FETCH_ASSOC);
    }
    // Merge robust name info into student record
    if ($student) {
        if (!empty($info['name'])) $student['name'] = $info['name'];
        if (!empty($info['roll_no'])) $student['roll_no'] = $info['roll_no'];
        if (!empty($info['father_name'])) $student['father_name'] = $info['father_name'];
    }
    if (!$student) { echo json_encode(['ok'=>false]); exit; }

    $rs = $conn->prepare("
        SELECT er.id as result_id, er.marks, er.created_at,
               e.id as exam_id, e.name as exam_name, e.year, e.class_name,
               e.exam_date,
               e.section_name as exam_section, e.subjects, e.total_marks, e.subjects_config
        FROM exam_results er
        JOIN exams e ON e.id=er.exam_id
        WHERE er.student_id=?
        ORDER BY e.year DESC, e.id DESC
    ");
    $rs->execute([$sid]);
    $history = $rs->fetchAll(PDO::FETCH_ASSOC);
    foreach ($history as &$h) {
        $h['marks']           = json_decode($h['marks'],           true) ?: [];
        $h['subjects']        = json_decode($h['subjects'],        true) ?: [];
        $h['subjects_config'] = json_decode($h['subjects_config'] ?? '{}', true) ?: [];
    }
    unset($h);
    echo json_encode(['ok'=>true,'student'=>$student,'history'=>$history]);
    exit;
}

// search_student — ONLY active students
if (isset($_GET['search_student'])) {
    header('Content-Type: application/json');
    $roll  = trim($_GET['roll']  ?? '');
    $cls   = trim($_GET['cls']   ?? '');
    $name  = trim($_GET['name']  ?? '');
    $results_out = [];

    $where  = ["status='active'"];
    $params = [];
    if ($roll !== '') { $where[] = "roll_no=?";   $params[] = $roll; }
    if ($cls  !== '') { $where[] = "class_name=?"; $params[] = $cls; }
    if ($name !== '') { $where[] = "(name LIKE ? OR father_name LIKE ?)"; $params[] = "%$name%"; $params[] = "%$name%"; }

    if (count($params) > 0) {
        $st = $conn->prepare("SELECT id, name, roll_no, class_name, section_name, father_name FROM students WHERE " . implode(' AND ', $where) . " ORDER BY class_name, CAST(roll_no AS INTEGER) LIMIT 30");
        $st->execute($params);
        $results_out = $st->fetchAll(PDO::FETCH_ASSOC);
    }

    if (count($params) === 0) { echo json_encode([]); exit; }
    echo json_encode($results_out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $action = $_POST['action'] ?? '';

    if ($action === 'create_exam') {
        try {
            $name       = trim($_POST['name']        ?? '');
            $year       = (int)($_POST['year']       ?? date('Y'));
            $cls        = trim($_POST['class_name']  ?? '');
            $sec        = trim($_POST['section']     ?? '');
            $examDate   = trim($_POST['exam_date']   ?? '');
            $subjects   = json_decode($_POST['subjects']        ?? '[]', true) ?: [];
            $subjConfig = json_decode($_POST['subjects_config'] ?? '{}', true) ?: [];
            $total = !empty($subjConfig) ? max(array_values($subjConfig)) : (int)($_POST['total_marks'] ?? 100);

            if (!$name || !$cls || empty($subjects)) {
                echo json_encode(['ok'=>false,'msg'=>'Name, class and subjects are required.']); exit;
            }
            $conn->prepare("INSERT INTO exams (name,year,class_name,section_name,subjects,total_marks,subjects_config,exam_date) VALUES (?,?,?,?,?,?,?,?)")
                 ->execute([$name, $year, $cls, $sec, json_encode($subjects), $total, json_encode($subjConfig), $examDate]);
            $eid = $conn->lastInsertId();
            echo json_encode(['ok'=>true,'exam_id'=>$eid,'msg'=>"Exam \"{$name}\" created successfully."]);
        } catch(Exception $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
        exit;
    }

    if ($action === 'save_results') {
        try {
            $eid     = (int)($_POST['exam_id'] ?? 0);
            $results = json_decode($_POST['results'] ?? '[]', true) ?: [];
            if (!$eid) { echo json_encode(['ok'=>false,'msg'=>'Exam ID missing.']); exit; }
            $exam = $conn->prepare("SELECT * FROM exams WHERE id=?");
            $exam->execute([$eid]);
            $examRow = $exam->fetch(PDO::FETCH_ASSOC);
            if (!$examRow) { echo json_encode(['ok'=>false,'msg'=>'Exam not found.']); exit; }
            foreach ($results as $res) {
                $sid   = (int)($res['student_id'] ?? 0);
                $marks = $res['marks'] ?? [];
                if (!$sid) continue;
                $ex = $conn->prepare("SELECT id FROM exam_results WHERE exam_id=? AND student_id=?");
                $ex->execute([$eid, $sid]);
                $existId = $ex->fetchColumn();
                if ($existId) {
                    $conn->prepare("UPDATE exam_results SET marks=? WHERE id=?")->execute([json_encode($marks), $existId]);
                } else {
                    $conn->prepare("INSERT INTO exam_results (exam_id,student_id,marks) VALUES (?,?,?)")->execute([$eid, $sid, json_encode($marks)]);
                }
            }
            echo json_encode(['ok'=>true,'msg'=>'Results saved successfully.']);
        } catch(Exception $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
        exit;
    }

    if ($action === 'delete_exam') {
        try {
            $eid = (int)($_POST['exam_id'] ?? 0);
            $conn->prepare("DELETE FROM exam_results WHERE exam_id=?")->execute([$eid]);
            $conn->prepare("DELETE FROM exams WHERE id=?")->execute([$eid]);
            echo json_encode(['ok'=>true]);
        } catch(Exception $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
        exit;
    }

    if ($action === 'delete_result') {
        try {
            $rid = (int)($_POST['result_id'] ?? 0);
            $conn->prepare("DELETE FROM exam_results WHERE id=?")->execute([$rid]);
            echo json_encode(['ok'=>true]);
        } catch(Exception $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
        exit;
    }

    echo json_encode(['ok'=>false,'msg'=>'Unknown action.']); exit;
}

// Load exams list
$filterClass = trim($_GET['class'] ?? '');
$filterYear  = (int)($_GET['year']  ?? date('Y'));
$examWhere   = "WHERE year=?";
$examParams  = [$filterYear];
if ($filterClass !== '') { $examWhere .= " AND class_name=?"; $examParams[] = $filterClass; }
$examStmt = $conn->prepare("SELECT e.*, (SELECT COUNT(*) FROM exam_results WHERE exam_id=e.id) as result_count FROM exams e $examWhere ORDER BY e.id DESC");
$examStmt->execute($examParams);
$examsList = $examStmt->fetchAll(PDO::FETCH_ASSOC);

$currentYear = (int)date('Y');
$years = range($currentYear - 3, $currentYear + 1);
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Results — Your School Name</title>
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

/* MAIN */
.main{margin-left:var(--sidebar-w);flex:1;display:flex;flex-direction:column;height:100vh;overflow:hidden;min-width:0;}
.topbar{height:var(--topbar-h);background:var(--surface);border-bottom:1px solid var(--border);padding:0 24px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:100;box-shadow:var(--shadow-sm);flex-shrink:0;}
.topbar-title{font-size:14px;font-weight:700;color:var(--text);}
.topbar-sub{font-size:11px;color:var(--text-3);margin-top:1px;}
.topbar-right{display:flex;align-items:center;gap:10px;}
.clock{font-family:var(--font-mono);font-size:13px;font-weight:600;color:var(--blue);background:var(--blue-dim);padding:5px 11px;border-radius:var(--radius-sm);min-width:110px;text-align:center;}
.theme-pill{display:flex;align-items:center;gap:6px;background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius-sm);padding:5px 10px;cursor:pointer;font-size:11px;font-weight:700;color:var(--text-2);user-select:none;transition:border-color .15s;}
.theme-pill:hover{border-color:var(--blue);color:var(--blue);}
.theme-pill-track{width:28px;height:15px;background:var(--border);border-radius:8px;position:relative;transition:background .2s;flex-shrink:0;}
[data-theme="dark"] .theme-pill-track{background:var(--blue);}
.theme-pill-thumb{width:11px;height:11px;background:#fff;border-radius:50%;position:absolute;top:2px;left:2px;transition:transform .2s;box-shadow:0 1px 2px rgba(0,0,0,.2);}
[data-theme="dark"] .theme-pill-thumb{transform:translateX(13px);}
.date-chip{font-size:11px;font-weight:600;color:var(--text-3);padding:5px 10px;border-radius:var(--radius-sm);background:var(--surface-alt);border:1px solid var(--border);white-space:nowrap;}

/* PAGE LAYOUT */
.page-wrap{flex:1;min-height:0;overflow:hidden;display:flex;flex-direction:column;}
.upper-panel{flex-shrink:0;padding:12px 24px 10px;background:var(--bg);border-bottom:1px solid var(--border);}
.page-row{display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;flex-wrap:wrap;gap:8px;}
.page-title{font-size:14px;font-weight:800;color:var(--text);}
.page-sub{font-size:11px;color:var(--text-3);margin-top:1px;}

/* FILTER BAR */
.filter-bar{display:flex;align-items:center;gap:8px;flex-wrap:wrap;}
.flt{display:flex;flex-direction:column;gap:3px;}
.flt label{font-size:9px;font-weight:700;color:var(--text-3);text-transform:uppercase;letter-spacing:.6px;}
.flt select,.flt input{height:30px;padding:0 9px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:12px;background:var(--surface);color:var(--text);outline:none;font-family:var(--font-ui);transition:border-color .15s;}
.flt select:focus,.flt input:focus{border-color:var(--blue);}
.flt select{cursor:pointer;}

/* BUTTONS */
.btn{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:var(--radius-sm);font-size:12.5px;font-weight:700;cursor:pointer;border:none;background:transparent;text-decoration:none;white-space:nowrap;transition:all .15s;font-family:var(--font-ui);}
.btn-primary{background:var(--blue);color:#fff;}
.btn-primary:hover{background:#1558d0;}
.btn-outline{background:var(--surface);color:var(--text-2);border:1px solid var(--border);}
.btn-outline:hover{border-color:var(--blue);color:var(--blue);}
.btn-green{background:var(--green);color:#fff;}
.btn-green:hover{background:#166534;}
.btn-danger{background:var(--red-dim);color:var(--red);border:1px solid rgba(185,28,28,.2);}
.btn-danger:hover{background:var(--red);color:#fff;}
.btn-amber{background:var(--amber-dim);color:var(--amber);border:1px solid rgba(180,83,9,.2);}
.btn-amber:hover{background:var(--amber);color:#fff;}
.btn svg{width:14px;height:14px;fill:currentColor;flex-shrink:0;}
.btn-sm{padding:5px 10px;font-size:11.5px;}
.btn-xs{padding:3px 8px;font-size:11px;}

/* SCROLL ZONE */
.scroll-zone{flex:1;min-height:0;overflow:hidden;padding:14px 24px 16px;display:flex;gap:14px;}

/* EXAM CARDS */
.exams-panel{width:320px;flex-shrink:0;display:flex;flex-direction:column;gap:10px;overflow-y:auto;}
.exams-panel::-webkit-scrollbar{width:3px;}
.exams-panel::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}
.exam-card{background:var(--surface);border:1.5px solid var(--border);border-radius:var(--radius);padding:13px 14px;cursor:pointer;transition:all .15s;box-shadow:var(--shadow-sm);}
.exam-card:hover{border-color:var(--blue);box-shadow:0 2px 12px rgba(29,110,245,.1);}
.exam-card.selected{border-color:var(--blue);background:var(--blue-dim);}
.ec-top{display:flex;align-items:flex-start;justify-content:space-between;gap:8px;margin-bottom:6px;}
.ec-name{font-size:13px;font-weight:800;color:var(--text);}
.ec-year{font-size:10px;font-weight:700;background:var(--blue-dim);color:var(--blue);padding:2px 7px;border-radius:12px;flex-shrink:0;}
.ec-meta{font-size:10.5px;color:var(--text-3);margin-bottom:5px;}
.ec-bottom{display:flex;align-items:center;justify-content:space-between;}
.ec-subs{display:flex;flex-wrap:wrap;gap:3px;}
.ec-sub-pill{font-size:9.5px;font-weight:700;background:var(--surface-alt);border:1px solid var(--border);color:var(--text-2);padding:1px 6px;border-radius:10px;}
.exam-card.selected .ec-sub-pill{background:rgba(29,110,245,.1);border-color:rgba(29,110,245,.2);color:var(--blue);}
.ec-count{font-size:10px;font-weight:700;color:var(--text-3);}
.ec-count span{color:var(--green);font-weight:800;}
.empty-exams{display:flex;flex-direction:column;align-items:center;justify-content:center;padding:40px 20px;gap:8px;color:var(--text-3);text-align:center;}
.empty-exams svg{width:36px;height:36px;fill:var(--border);margin-bottom:4px;}
.empty-exams p{font-size:12.5px;font-weight:600;}
.empty-exams small{font-size:11px;}

/* RESULTS PANEL */
.results-panel{flex:1;min-width:0;display:flex;flex-direction:column;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow);overflow:hidden;}
.rp-head{padding:10px 16px;border-bottom:1px solid var(--border);background:var(--surface-alt);display:flex;align-items:center;justify-content:space-between;flex-shrink:0;gap:10px;flex-wrap:wrap;}
.rp-title{font-size:13px;font-weight:800;color:var(--text);}
.rp-sub{font-size:10px;color:var(--text-3);margin-top:1px;}
.rp-actions{display:flex;gap:6px;align-items:center;flex-wrap:wrap;}
.rp-body{flex:1;min-height:0;overflow:auto;}
.rp-body::-webkit-scrollbar{width:4px;height:4px;}
.rp-body::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px;}

/* MARKS TABLE */
.marks-table{width:100%;border-collapse:collapse;min-width:600px;}
.marks-table thead{position:sticky;top:0;z-index:10;}
.marks-table thead tr{background:var(--surface-alt);}
.marks-table th{padding:8px 10px;font-size:9.5px;font-weight:800;text-transform:uppercase;letter-spacing:.7px;color:var(--text-3);text-align:center;background:var(--surface-alt);box-shadow:0 1px 0 var(--border);white-space:nowrap;}
.marks-table th.left{text-align:left;}
.marks-table td{padding:6px 8px;font-size:12px;color:var(--text-2);border-bottom:1px solid var(--border-dim);text-align:center;vertical-align:middle;}
.marks-table td.left{text-align:left;}
.marks-table tbody tr:hover{background:var(--surface-alt);}

.marks-input{
  width:70px;height:28px;padding:0 6px;
  border:1.5px solid var(--border);border-radius:5px;
  font-size:12.5px;font-weight:700;font-family:var(--font-mono);
  text-align:center;text-transform:uppercase;
  background:var(--surface);color:var(--text);
  outline:none;transition:border-color .15s;
  display:block;margin:0 auto;
}
.marks-input:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(29,110,245,.08);}
.marks-input.invalid{border-color:var(--red);background:var(--red-dim);}
.marks-input.is-absent{border-color:var(--amber);background:var(--amber-dim);color:var(--amber);}

.td-name{font-weight:700;color:var(--text);text-align:left;}
.roll-b{font-family:var(--font-mono);font-size:11px;background:var(--surface-alt);color:var(--text-2);padding:2px 6px;border-radius:4px;border:1px solid var(--border);}
.sec-b{font-size:10.5px;background:var(--purple-dim);color:var(--purple);padding:1px 6px;border-radius:4px;font-weight:700;}
.past-badge{font-size:9px;font-weight:700;background:var(--amber-dim);color:var(--amber);border:1px solid rgba(180,83,9,.2);padding:1px 5px;border-radius:3px;margin-left:4px;}

/* Grade badges */
.grade{font-size:11px;font-weight:800;padding:2px 8px;border-radius:10px;}
.g-ap{background:#dcfce7;color:#15803d;}
.g-a{background:#d1fae5;color:#065f46;}
.g-b{background:#dbeafe;color:#1e40af;}
.g-c{background:#fef3c7;color:#92400e;}
.g-d{background:#fee2e2;color:#b91c1c;}
.g-f{background:#fee2e2;color:#991b1b;}
.g-na{background:var(--surface-alt);color:var(--text-3);}
.g-abs{background:var(--amber-dim);color:var(--amber);}

/* Percent bar */
.pct-bar{width:60px;height:5px;background:var(--border);border-radius:3px;overflow:hidden;margin:0 auto 1px;}
.pct-bar-fill{height:100%;border-radius:3px;transition:width .3s;}
.pct-text{font-size:10px;font-weight:700;color:var(--text-2);}

/* TOTAL ROW */
.total-row td{background:var(--surface-alt)!important;font-weight:800;color:var(--text);}

/* EMPTY STATE */
.rp-empty{display:flex;flex-direction:column;align-items:center;justify-content:center;flex:1;gap:8px;color:var(--text-3);}
.rp-empty svg{width:48px;height:48px;fill:var(--border);}
.rp-empty p{font-size:13px;font-weight:600;}
.rp-empty small{font-size:11px;}

/* MODALS */
.modal-overlay{position:fixed;inset:0;background:rgba(10,15,28,.6);z-index:500;display:flex;align-items:center;justify-content:center;opacity:0;pointer-events:none;transition:opacity .18s;}
.modal-overlay.open{opacity:1;pointer-events:all;}
.modal-box{background:var(--surface);border-radius:11px;box-shadow:0 10px 50px rgba(0,0,0,.28);width:520px;max-width:calc(100vw - 24px);max-height:90vh;overflow-y:auto;transform:translateY(14px) scale(.97);transition:transform .18s,opacity .18s;opacity:0;}
.modal-overlay.open .modal-box{transform:none;opacity:1;}
.modal-head{padding:15px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;background:var(--surface);z-index:2;}
.modal-head h3{font-size:14px;font-weight:800;color:var(--text);}
.modal-close{width:28px;height:28px;border-radius:5px;border:none;background:var(--surface-alt);color:var(--text-2);font-size:16px;cursor:pointer;display:flex;align-items:center;justify-content:center;}
.modal-close:hover{background:var(--border);}
.modal-body{padding:18px 20px;}
.modal-foot{padding:12px 20px;border-top:1px solid var(--border);display:flex;justify-content:flex-end;gap:8px;background:var(--surface);}
.mrow{display:grid;grid-template-columns:1fr 1fr;gap:12px;}
.mf{display:flex;flex-direction:column;gap:4px;}
.mf.full{grid-column:1/-1;}
.mf label{font-size:11px;font-weight:700;color:var(--text-2);}
.mf input,.mf select{height:34px;padding:0 10px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:13px;background:var(--surface-alt);color:var(--text);font-family:var(--font-ui);outline:none;transition:border-color .15s;width:100%;}
.mf input:focus,.mf select:focus{border-color:var(--blue);}

/* Subjects builder */
.subs-builder{background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius-sm);padding:10px 12px;margin-top:2px;}
.subs-builder-lbl{font-size:9.5px;font-weight:800;text-transform:uppercase;letter-spacing:.7px;color:var(--text-3);margin-bottom:8px;}
.sub-table{width:100%;border-collapse:collapse;margin-bottom:10px;}
.sub-table th{font-size:9.5px;font-weight:800;color:var(--text-3);text-transform:uppercase;letter-spacing:.6px;padding:5px 8px;border-bottom:1px solid var(--border);text-align:left;}
.sub-table th:last-child{text-align:center;width:110px;}
.sub-table td{padding:5px 8px;border-bottom:1px solid var(--border-dim);font-size:12.5px;color:var(--text);}
.sub-table td:last-child{text-align:center;}
.sub-marks-inp{width:90px;height:28px;padding:0 8px;border:1.5px solid var(--border);border-radius:5px;font-size:12.5px;font-weight:700;font-family:var(--font-mono);text-align:center;background:var(--surface);color:var(--text);outline:none;transition:border-color .15s;}
.sub-marks-inp:focus{border-color:var(--blue);}
.sub-del-btn{background:none;border:none;cursor:pointer;color:var(--text-3);font-size:16px;line-height:1;padding:2px 5px;border-radius:4px;transition:all .12s;}
.sub-del-btn:hover{background:var(--red-dim);color:var(--red);}
.sub-add-row{display:flex;gap:6px;}
.sub-add-inp{flex:1;height:30px;padding:0 9px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:12px;background:var(--surface);color:var(--text);outline:none;}
.sub-add-inp:focus{border-color:var(--blue);}
.sub-add-btn{height:30px;padding:0 12px;background:var(--blue);color:#fff;border:none;border-radius:var(--radius-sm);font-size:11.5px;font-weight:700;cursor:pointer;font-family:var(--font-ui);}
.sub-add-btn:hover{background:#1558d0;}

/* Student search modal */
.search-fields{display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px;margin-bottom:12px;}
.search-field{display:flex;flex-direction:column;gap:3px;}
.search-field label{font-size:9px;font-weight:700;color:var(--text-3);text-transform:uppercase;letter-spacing:.6px;}
.search-field input,.search-field select{height:34px;padding:0 9px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:12px;background:var(--surface-alt);color:var(--text);outline:none;font-family:var(--font-ui);transition:border-color .15s;width:100%;}
.search-field input:focus,.search-field select:focus{border-color:var(--blue);}
.search-hint{font-size:10.5px;color:var(--text-3);margin-bottom:10px;padding:7px 10px;background:var(--blue-dim);border-radius:5px;border-left:3px solid var(--blue);}

/* History modal */
.hist-modal{width:680px;}
.hist-exam-block{background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius);padding:12px 14px;margin-bottom:10px;}
.hist-exam-name{font-size:13px;font-weight:800;color:var(--text);margin-bottom:2px;}
.hist-exam-meta{font-size:10.5px;color:var(--text-3);margin-bottom:10px;}
.hist-marks-row{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:8px;}
.hist-mark-chip{display:flex;flex-direction:column;align-items:center;background:var(--surface);border:1px solid var(--border);border-radius:6px;padding:6px 10px;min-width:80px;}
.hist-mark-sub{font-size:9.5px;font-weight:700;color:var(--text-3);text-transform:uppercase;letter-spacing:.5px;margin-bottom:2px;}
.hist-mark-val{font-size:14px;font-weight:800;font-family:var(--font-mono);color:var(--text);}
.hist-mark-pct{font-size:9px;color:var(--text-3);}
.hist-summary{display:flex;align-items:center;gap:10px;padding-top:8px;border-top:1px solid var(--border-dim);}
.hist-avg-pill{font-size:11px;font-weight:800;padding:3px 10px;border-radius:10px;}

/* Graph modal */
.graph-modal{width:700px;}
.canvas-wrap{position:relative;background:var(--surface-alt);border:1px solid var(--border);border-radius:var(--radius);padding:12px;margin-bottom:12px;}
canvas{display:block;width:100%!important;}

/* Notify modal */
.notif-modal{width:480px;}

/* Save toast */
.save-bar{position:fixed;bottom:20px;left:50%;transform:translateX(-50%);background:var(--green);color:#fff;padding:9px 18px;border-radius:var(--radius);font-size:12.5px;font-weight:700;display:flex;align-items:center;gap:7px;box-shadow:0 4px 16px rgba(21,128,61,.3);opacity:0;pointer-events:none;transition:opacity .2s;z-index:999;}
.save-bar.show{opacity:1;}
.save-bar svg{width:14px;height:14px;fill:#fff;}
#toast{position:fixed;bottom:20px;right:20px;background:var(--text);color:var(--surface);padding:8px 14px;border-radius:var(--radius-sm);font-size:11.5px;font-weight:600;opacity:0;pointer-events:none;transition:opacity .2s;z-index:9999;}

/* Absent legend hint */
.absent-hint{font-size:10.5px;color:var(--amber);font-weight:700;background:var(--amber-dim);border:1px solid rgba(180,83,9,.2);border-radius:5px;padding:5px 10px;display:inline-flex;align-items:center;gap:5px;}

/* PRINT */
@media print{
  *{-webkit-print-color-adjust:exact;print-color-adjust:exact;}
  body>*:not(#printArea){display:none!important;}
  #printArea{display:block!important;font-family:'Segoe UI',Arial,sans-serif;color:#000;padding:10mm;font-size:9pt;line-height:1.5;}
  .print-head{text-align:center;padding-bottom:5mm;margin-bottom:5mm;border-bottom:2px solid #000;}
  .print-school{font-size:14pt;font-weight:900;}
  .print-sub{font-size:8pt;color:#555;margin-top:2px;}
  .print-exam{font-size:11pt;font-weight:700;margin-top:4px;}
  table{width:100%;border-collapse:collapse;font-size:8pt;}
  th{background:#eef2ff!important;border:1px solid #c7d2fe;padding:4px 6px;font-weight:800;text-align:center;}
  td{border:1px solid #dde;padding:4px 6px;text-align:center;}
  td:first-child,td:nth-child(2),td:nth-child(3){text-align:left;}
  .print-foot{text-align:center;font-size:7pt;color:#999;margin-top:6mm;padding-top:3mm;border-top:1px solid #ddd;}
}
#printArea{display:none;}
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
    <a href="results.php" class="sb-link active"><div class="sb-link-left"><svg class="sb-link-icon" viewBox="0 0 24 24" fill="currentColor"><path d="M19 3H5a2 2 0 00-2 2v14a2 2 0 002 2h14c1.1 0 2-.9 2-2V5a2 2 0 00-2-2zm-7 14l-5-5 1.41-1.41L12 14.17l7.59-7.59L21 8l-9 9z"/></svg><span>Results</span></div><span class="kbd">F8</span></a>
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

<!-- MAIN -->
<div class="main">
  <header class="topbar">
    <div>
      <div class="topbar-title">Results</div>
      <div class="topbar-sub">Exam creation, marks entry &amp; student reports</div>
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

  <div class="page-wrap">
    <div class="upper-panel">
      <div class="page-row">
        <div><div class="page-title">Results Management</div><div class="page-sub">Create Exams &bull; Enter Marks &bull; View Reports</div></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
          <button class="btn btn-outline btn-sm" onclick="openModal('studentSearchModal')">
            <svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
            Student Report
          </button>
          <button class="btn btn-primary btn-sm" onclick="openNewExamModal()">
            <svg viewBox="0 0 24 24"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg>
            New Exam
          </button>
        </div>
      </div>
      <div class="filter-bar">
        <div class="flt">
          <label>Year</label>
          <select id="filterYear" onchange="reloadExams()">
            <?php foreach ($years as $y): ?>
              <option value="<?= $y ?>" <?= $y===$filterYear?'selected':'' ?>><?= $y ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="flt">
          <label>Class</label>
          <select id="filterClass" onchange="reloadExams()">
            <option value="">All Classes</option>
            <?php foreach ($allClasses as $c): ?>
              <option value="<?= htmlspecialchars($c) ?>" <?= $c===$filterClass?'selected':'' ?>><?= $c ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="flt" style="justify-content:flex-end;margin-top:auto;">
          <span style="font-size:11px;color:var(--text-3);font-weight:600;"><?= count($examsList) ?> exams</span>
        </div>
      </div>
    </div>

    <div class="scroll-zone">
      <!-- LEFT: Exams list -->
      <div class="exams-panel" id="examsPanel">
        <?php if (empty($examsList)): ?>
          <div class="empty-exams">
            <svg viewBox="0 0 24 24"><path d="M19 3H5a2 2 0 00-2 2v14a2 2 0 002 2h14c1.1 0 2-.9 2-2V5a2 2 0 00-2-2zm-7 14l-5-5 1.41-1.41L12 14.17l7.59-7.59L21 8l-9 9z"/></svg>
            <p>No exams found</p>
            <small>Click "New Exam" above<br>or change year/class filter</small>
          </div>
        <?php else: ?>
          <?php foreach ($examsList as $ex):
            $subs    = json_decode($ex['subjects'],        true) ?: [];
            $subjCfg = json_decode($ex['subjects_config'] ?? '{}', true) ?: [];
            $edStr   = !empty($ex['exam_date']) ? date('d M Y', strtotime($ex['exam_date'])) : '';
          ?>
          <div class="exam-card" id="ec-<?= $ex['id'] ?>" onclick="selectExam(<?= $ex['id'] ?>)">
            <div class="ec-top">
              <div class="ec-name"><?= htmlspecialchars($ex['name']) ?></div>
              <span class="ec-year"><?= $ex['year'] ?></span>
            </div>
            <div class="ec-meta">
              <?= htmlspecialchars($ex['class_name']) ?>
              <?= $ex['section_name'] ? ' — Sec '.$ex['section_name'] : '' ?>
              &bull; <?= count($subs) ?> subjects
              <?= $edStr ? ' &bull; <strong>'.$edStr.'</strong>' : '' ?>
            </div>
            <div class="ec-bottom">
              <div class="ec-subs">
                <?php foreach (array_slice($subs, 0, 4) as $sub): ?>
                  <span class="ec-sub-pill"><?= htmlspecialchars($sub) ?><?php if(isset($subjCfg[$sub])): ?><span style="color:var(--blue);margin-left:2px;">/<?= $subjCfg[$sub] ?></span><?php endif; ?></span>
                <?php endforeach; ?>
                <?php if (count($subs) > 4): ?><span class="ec-sub-pill">+<?= count($subs)-4 ?> more</span><?php endif; ?>
              </div>
              <span class="ec-count"><span><?= $ex['result_count'] ?></span> entered</span>
            </div>
          </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>

      <!-- RIGHT: Results panel -->
      <div class="results-panel" id="resultsPanel">
        <div class="rp-empty" id="rpEmpty">
          <svg viewBox="0 0 24 24"><path d="M19 3H5a2 2 0 00-2 2v14a2 2 0 002 2h14c1.1 0 2-.9 2-2V5a2 2 0 00-2-2zm-7 14l-5-5 1.41-1.41L12 14.17l7.59-7.59L21 8l-9 9z"/></svg>
          <p>Select an exam first</p>
          <small>Click an exam card on the left or create a new exam</small>
        </div>
        <div id="rpContent" style="display:none;flex-direction:column;height:100%;">
          <div class="rp-head">
            <div>
              <div class="rp-title" id="rpTitle">—</div>
              <div class="rp-sub" id="rpSub">—</div>
            </div>
            <div class="rp-actions">
              <button class="btn btn-outline btn-sm" id="btnGraph"    onclick="showGraph()"        style="display:none;"><svg viewBox="0 0 24 24"><path d="M3.5 18.49l6-6.01 4 4L22 6.92l-1.41-1.41-7.09 7.97-4-4L2 16.99l1.5 1.5z"/></svg>Graph</button>
              <button class="btn btn-outline btn-sm" id="btnToppers"  onclick="showToppers()"      style="display:none;"><svg viewBox="0 0 24 24"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>Top 5</button>
              <button class="btn btn-outline btn-sm" id="btnNotify"   onclick="openNotifyModal()"  style="display:none;"><svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413z"/><path d="M12 0C5.373 0 0 5.373 0 12s5.373 12 12 12 12-5.373 12-12S18.627 0 12 0zm0 21.894A9.875 9.875 0 016.968 20.516l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12C2.1 6.542 6.541 2.106 12 2.106c5.46 0 9.9 4.436 9.9 9.894s-4.44 9.894-9.9 9.894z"/></svg>WhatsApp All</button>
              <button class="btn btn-outline btn-sm" id="btnPrint"    onclick="doPrint()"          style="display:none;"><svg viewBox="0 0 24 24"><path d="M19 8H5c-1.66 0-3 1.34-3 3v6h4v4h12v-4h4v-6c0-1.66-1.34-3-3-3zm-3 11H8v-5h8v5zm3-7c-.55 0-1-.45-1-1s.45-1 1-1 1 .45 1 1-.45 1-1 1zm-1-9H6v4h12V3z"/></svg>Print</button>
              <button class="btn btn-amber btn-sm"   id="btnEditExam" onclick="editExam()"         style="display:none;"><svg viewBox="0 0 24 24"><path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04a1 1 0 000-1.41l-2.34-2.34a1 1 0 00-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"/></svg>Edit Exam</button>
              <button class="btn btn-danger btn-sm"  id="btnDelExam"  onclick="deleteExam()"       style="display:none;"><svg viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>Delete</button>
              <button class="btn btn-green btn-sm"   id="btnSave"     onclick="saveResults()"      style="display:none;"><svg viewBox="0 0 24 24"><path d="M17 3H5a2 2 0 00-2 2v14a2 2 0 002 2h14c1.1 0 2-.9 2-2V7l-4-4zm-5 16c-1.66 0-3-1.34-3-3s1.34-3 3-3 3 1.34 3 3-1.34 3-3 3zm3-10H5V5h10v4z"/></svg>Save Results</button>
            </div>
          </div>
          <div class="rp-body" id="rpBody"></div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- CREATE EXAM MODAL -->
<div class="modal-overlay" id="createExamModal">
  <div class="modal-box" style="width:580px;">
    <div class="modal-head">
      <h3 id="createExamTitle">New Exam / Test</h3>
      <button class="modal-close" onclick="closeModal('createExamModal')">&#10005;</button>
    </div>
    <div class="modal-body">
      <input type="hidden" id="editExamId" value="">
      <div class="mrow">
        <div class="mf full">
          <label>Exam / Test Name *</label>
          <input type="text" id="examName" placeholder="e.g. Mid Term 2025, First Weekly Test, Annual Exam">
        </div>
        <div class="mf">
          <label>Class *</label>
          <select id="examClass" onchange="loadExamSections()">
            <option value="">Select Class</option>
            <?php foreach ($allClasses as $c): ?>
              <option value="<?= htmlspecialchars($c) ?>"><?= $c ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="mf">
          <label>Section (optional)</label>
          <select id="examSection">
            <option value="">All sections</option>
          </select>
        </div>
        <div class="mf">
          <label>Year</label>
          <select id="examYear">
            <?php foreach ($years as $y): ?>
              <option value="<?= $y ?>" <?= $y===$currentYear?'selected':'' ?>><?= $y ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="mf">
          <label>Exam Date *</label>
          <input type="date" id="examDate" value="<?= $today ?>">
        </div>
        <div class="mf">
          <label>Default Marks (for new subjects)</label>
          <input type="number" id="examDefaultMarks" value="100" min="1" max="1000" placeholder="100">
        </div>
      </div>
      <div style="margin-top:14px;">
        <label style="font-size:11px;font-weight:700;color:var(--text-2);display:block;margin-bottom:5px;">Subjects &amp; Total Marks per Subject *</label>
        <div class="subs-builder">
          <div class="subs-builder-lbl">Added Subjects — Set total marks for each subject</div>
          <div id="subTableWrap">
            <table class="sub-table" id="subTable" style="display:none;">
              <thead><tr><th>#</th><th>Subject</th><th style="text-align:center;width:120px;">Total Marks</th><th style="width:40px;"></th></tr></thead>
              <tbody id="subTableBody"></tbody>
            </table>
            <div id="subEmptyMsg" style="font-size:11px;color:var(--text-3);font-style:italic;padding:6px 0 8px;">No subjects yet — add below or use quick buttons</div>
          </div>
          <div class="sub-add-row" style="margin-top:8px;">
            <input type="text" class="sub-add-inp" id="subInput" placeholder="Subject name e.g. Urdu, Math, Science" onkeydown="if(event.key==='Enter'){event.preventDefault();addSubject();}">
            <button class="sub-add-btn" onclick="addSubject()">+ Add</button>
          </div>
        </div>
        <div style="margin-top:8px;display:flex;gap:5px;flex-wrap:wrap;">
          <?php
          $quickSubs = ['Urdu','English','Math','Science','Islamiat','S.Studies','Quran','Computer','Drawing','Punjabi'];
          foreach ($quickSubs as $qs): ?>
            <button onclick="quickAddSub('<?= $qs ?>')" style="padding:3px 9px;border-radius:10px;border:1px dashed var(--border);background:transparent;font-size:11px;font-weight:600;color:var(--text-3);cursor:pointer;transition:all .12s;" onmouseover="this.style.borderColor='var(--blue)';this.style.color='var(--blue)';" onmouseout="this.style.borderColor='var(--border)';this.style.color='var(--text-3)';"><?= $qs ?></button>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <div class="modal-foot">
      <button class="btn btn-outline" onclick="closeModal('createExamModal')">Cancel</button>
      <button class="btn btn-primary" onclick="submitCreateExam()">
        <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg>
        <span id="createExamBtnLbl">Create Exam</span>
      </button>
    </div>
  </div>
</div>

<!-- STUDENT SEARCH MODAL -->
<div class="modal-overlay" id="studentSearchModal">
  <div class="modal-box" style="width:520px;">
    <div class="modal-head">
      <h3>Student Full Report</h3>
      <button class="modal-close" onclick="closeModal('studentSearchModal')">&#10005;</button>
    </div>
    <div class="modal-body">
      <div class="search-hint">Search by Roll#, Class, or Name — only current active students</div>
      <div class="search-fields">
        <div class="search-field"><label>Roll Number</label><input type="number" id="srRoll" placeholder="e.g. 12" oninput="searchStudentDebounce()"></div>
        <div class="search-field"><label>Class</label>
          <select id="srClass" onchange="searchStudentDebounce()">
            <option value="">All Classes</option>
            <?php foreach ($allClasses as $c): ?>
              <option value="<?= htmlspecialchars($c) ?>"><?= $c ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="search-field"><label>Student / Father Name</label><input type="text" id="srName" placeholder="e.g. Ali or Ahmad" oninput="searchStudentDebounce()"></div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-bottom:12px;">
        <button class="btn btn-outline btn-sm" onclick="clearStudentSearch()">Clear</button>
        <button class="btn btn-primary btn-sm" onclick="doStudentSearch()"><svg viewBox="0 0 24 24"><path d="M15.5 14h-.79l-.28-.27A6.471 6.471 0 0016 9.5 6.5 6.5 0 109.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg>Search</button>
      </div>
      <div id="stuSearchResults" style="max-height:300px;overflow-y:auto;display:flex;flex-direction:column;gap:4px;">
        <div style="text-align:center;color:var(--text-3);font-size:12px;padding:20px;">Enter roll#, class or name to search</div>
      </div>
    </div>
  </div>
</div>

<!-- STUDENT HISTORY MODAL -->
<div class="modal-overlay" id="historyModal">
  <div class="modal-box hist-modal">
    <div class="modal-head">
      <h3 id="histTitle">Student History</h3>
      <button class="modal-close" onclick="closeModal('historyModal')">&#10005;</button>
    </div>
    <div class="modal-body" id="histBody"></div>
    <div class="modal-foot">
      <button class="btn btn-outline btn-sm" onclick="closeModal('historyModal')">Close</button>
      <button class="btn btn-outline btn-sm" id="histGraphBtn" onclick="showStudentGraph()"><svg viewBox="0 0 24 24" style="width:13px;height:13px;fill:currentColor"><path d="M3.5 18.49l6-6.01 4 4L22 6.92l-1.41-1.41-7.09 7.97-4-4L2 16.99l1.5 1.5z"/></svg>Overall Graph</button>
      <button class="btn btn-primary btn-sm" onclick="printStudentHistory()"><svg viewBox="0 0 24 24" style="width:13px;height:13px;fill:#fff"><path d="M19 8H5c-1.66 0-3 1.34-3 3v6h4v4h12v-4h4v-6c0-1.66-1.34-3-3-3zm-3 11H8v-5h8v5zm3-7c-.55 0-1-.45-1-1s.45-1 1-1 1 .45 1 1-.45 1-1 1zm-1-9H6v4h12V3z"/></svg>Print Report</button>
    </div>
  </div>
</div>

<!-- GRAPH MODAL -->
<div class="modal-overlay" id="graphModal">
  <div class="modal-box graph-modal">
    <div class="modal-head">
      <h3 id="graphTitle">Performance Graph</h3>
      <button class="modal-close" onclick="closeModal('graphModal')">&#10005;</button>
    </div>
    <div class="modal-body">
      <div class="canvas-wrap" style="height:300px;"><canvas id="graphCanvas"></canvas></div>
      <div id="graphSummary" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px;"></div>
    </div>
  </div>
</div>

<!-- NOTIFY MODAL -->
<div class="modal-overlay" id="notifyModal">
  <div class="modal-box notif-modal">
    <div class="modal-head">
      <h3>Send Results via WhatsApp</h3>
      <button class="modal-close" onclick="closeModal('notifyModal')">&#10005;</button>
    </div>
    <div class="modal-body">
      <p style="font-size:12.5px;color:var(--text-2);margin-bottom:12px;">Send result messages to all students' parents via WhatsApp.</p>
      <div id="notifyList" style="display:flex;flex-direction:column;gap:6px;max-height:350px;overflow-y:auto;"></div>
    </div>
    <div class="modal-foot"><button class="btn btn-outline" onclick="closeModal('notifyModal')">Cancel</button></div>
  </div>
</div>

<!-- TOP 5 MODAL -->
<div class="modal-overlay" id="topModal">
  <div class="modal-box" style="width:500px;">
    <div class="modal-head">
      <h3 id="topModalTitle">🏆 Top 5 Students</h3>
      <button class="modal-close" onclick="closeModal('topModal')">&#10005;</button>
    </div>
    <div class="modal-body" id="topModalBody"></div>
    <div class="modal-foot">
      <button class="btn btn-outline btn-sm" onclick="closeModal('topModal')">Close</button>
    </div>
  </div>
</div>

<!-- CONFIRM MODAL -->
<div class="modal-overlay" id="confirmOverlay">
  <div class="modal-box" style="width:360px;padding:0;">
    <div style="padding:24px;text-align:center;">
      <div style="width:44px;height:44px;background:var(--red-dim);border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 12px;">
        <svg style="width:20px;height:20px;fill:var(--red);" viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>
      </div>
      <h4 id="confTitle" style="font-size:14px;font-weight:800;color:var(--text);margin-bottom:6px;">Confirm</h4>
      <p id="confMsg" style="font-size:12.5px;color:var(--text-2);margin-bottom:18px;line-height:1.6;"></p>
      <div style="display:flex;gap:8px;justify-content:center;">
        <button class="btn btn-outline" onclick="closeModal('confirmOverlay')">Cancel</button>
        <button class="btn btn-danger" id="confOkBtn">Delete</button>
      </div>
    </div>
  </div>
</div>

<div class="save-bar" id="saveBar"><svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg><span id="saveBarMsg">Results saved!</span></div>
<div id="toast"></div>
<div id="printArea"></div>

<script>
const SBC         = <?= json_encode($sectionsByClass) ?>;
const ALL_CLASSES = <?= json_encode($allClasses) ?>;

// CLOCK
const DAYS=['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
const MONTHS_S=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
function pad(n){return String(n).padStart(2,'0');}
function tick(){
  const n=new Date();let h=n.getHours(),m=n.getMinutes(),s=n.getSeconds();
  const ap=h>=12?'PM':'AM';h=h%12||12;
  document.getElementById('clock').textContent=`${pad(h)}:${pad(m)}:${pad(s)} ${ap}`;
  document.getElementById('dateStr').textContent=`${DAYS[n.getDay()]}, ${n.getDate()} ${MONTHS_S[n.getMonth()]} ${n.getFullYear()}`;
}
tick();setInterval(tick,1000);

// THEME
const html=document.documentElement,pill=document.getElementById('themePill'),lbl=document.getElementById('themeLabel');
try{setTheme(localStorage.getItem('vss-theme')||'light');}catch(e){setTheme('light');}
pill.addEventListener('click',()=>setTheme(html.dataset.theme==='light'?'dark':'light'));
function setTheme(t){html.dataset.theme=t;lbl.textContent=t==='dark'?'Dark':'Light';try{localStorage.setItem('vss-theme',t);}catch(e){}}

// TOAST
let _tt;
function toast(msg){const el=document.getElementById('toast');el.textContent=msg;el.style.opacity=1;clearTimeout(_tt);_tt=setTimeout(()=>el.style.opacity=0,2500);}
function showSaveBar(msg){const b=document.getElementById('saveBar');document.getElementById('saveBarMsg').textContent=msg||'Results saved!';b.classList.add('show');setTimeout(()=>b.classList.remove('show'),2500);}

// MODALS
function openModal(id){document.getElementById(id).classList.add('open');}
function closeModal(id){document.getElementById(id).classList.remove('open');}
document.querySelectorAll('.modal-overlay').forEach(el=>{
  el.addEventListener('click',e=>{if(e.target===el)el.classList.remove('open');});
});

// RELOAD
function reloadExams(){
  const y=document.getElementById('filterYear').value;
  const c=document.getElementById('filterClass').value;
  let url='results.php?year='+y;
  if(c) url+='&class='+encodeURIComponent(c);
  window.location.href=url;
}

// ─────────────────────────────────────────────────────────────────────────
// CREATE EXAM MODAL
// ─────────────────────────────────────────────────────────────────────────
let examSubjects  = [];
let editingExamId = null;

function openNewExamModal(){
  editingExamId = null;
  examSubjects  = [];
  document.getElementById('createExamTitle').textContent  = 'New Exam / Test';
  document.getElementById('createExamBtnLbl').textContent = 'Create Exam';
  document.getElementById('examName').value          = '';
  document.getElementById('examClass').value         = '';
  document.getElementById('examSection').innerHTML   = '<option value="">All sections</option>';
  document.getElementById('examYear').value          = new Date().getFullYear();
  document.getElementById('examDate').value          = new Date().toISOString().slice(0,10);
  document.getElementById('examDefaultMarks').value  = '100';
  renderSubTable();
  openModal('createExamModal');
}

function loadExamSections(currentSec=''){
  const cls=document.getElementById('examClass').value;
  const sel=document.getElementById('examSection');
  sel.innerHTML='<option value="">All sections</option>';
  (SBC[cls]||[]).forEach(s=>{
    const o=document.createElement('option');
    o.value=s;o.textContent=s;
    if(s===currentSec)o.selected=true;
    sel.appendChild(o);
  });
}

function getDefaultMarks(){return parseInt(document.getElementById('examDefaultMarks').value)||100;}

function addSubject(){
  const inp=document.getElementById('subInput');
  const val=inp.value.trim();
  if(!val)return;
  if(examSubjects.find(s=>s.name===val)){toast('This subject already exists!');return;}
  examSubjects.push({name:val,maxMarks:getDefaultMarks()});
  renderSubTable();inp.value='';inp.focus();
}

function quickAddSub(name){
  if(examSubjects.find(s=>s.name===name)){toast(name+' already added!');return;}
  examSubjects.push({name,maxMarks:getDefaultMarks()});
  renderSubTable();
}

function removeSubject(i){examSubjects.splice(i,1);renderSubTable();}

function renderSubTable(){
  const tbody=document.getElementById('subTableBody');
  const table=document.getElementById('subTable');
  const emptyMsg=document.getElementById('subEmptyMsg');
  if(!examSubjects.length){table.style.display='none';emptyMsg.style.display='block';return;}
  table.style.display='table';emptyMsg.style.display='none';
  tbody.innerHTML=examSubjects.map((s,i)=>`
    <tr>
      <td style="color:var(--text-3);font-size:11px;">${i+1}</td>
      <td style="font-weight:700;">${esc(s.name)}</td>
      <td style="text-align:center;">
        <input class="sub-marks-inp" type="number" min="1" max="9999"
          value="${s.maxMarks}"
          onchange="updateSubMarks(${i},this.value)"
          oninput="updateSubMarks(${i},this.value)">
      </td>
      <td><button class="sub-del-btn" onclick="removeSubject(${i})">&#10005;</button></td>
    </tr>`).join('');
}

function updateSubMarks(i,val){const v=parseInt(val);if(!isNaN(v)&&v>0)examSubjects[i].maxMarks=v;}

async function submitCreateExam(){
  const name    = document.getElementById('examName').value.trim();
  const cls     = document.getElementById('examClass').value;
  const sec     = document.getElementById('examSection').value;
  const year    = document.getElementById('examYear').value;
  const examDate= document.getElementById('examDate').value;

  if(!name){toast('Exam name is required!');return;}
  if(!cls){toast('Please select a class!');return;}
  if(!examDate){toast('Exam date is required!');return;}
  if(!examSubjects.length){toast('Add at least one subject!');return;}

  const subjects   = examSubjects.map(s=>s.name);
  const subjConfig = {};
  examSubjects.forEach(s=>{subjConfig[s.name]=s.maxMarks;});
  const maxTotal   = Math.max(...examSubjects.map(s=>s.maxMarks));

  const fd=new FormData();
  fd.append('action','create_exam');
  fd.append('name',name);
  fd.append('class_name',cls);
  fd.append('section',sec);
  fd.append('year',year);
  fd.append('exam_date',examDate);
  fd.append('total_marks',maxTotal);
  fd.append('subjects',JSON.stringify(subjects));
  fd.append('subjects_config',JSON.stringify(subjConfig));

  try{
    const r=await fetch('results.php',{method:'POST',body:fd});
    const d=await r.json();
    if(d.ok){showSaveBar(d.msg);closeModal('createExamModal');setTimeout(()=>reloadExams(),500);}
    else toast(d.msg||'Error');
  }catch(e){toast('Server error');}
}

// ─────────────────────────────────────────────────────────────────────────
// SELECT & LOAD EXAM
// ─────────────────────────────────────────────────────────────────────────
let currentExam=null, currentResults=[], currentStudents=[];

async function selectExam(eid){
  document.querySelectorAll('.exam-card').forEach(c=>c.classList.remove('selected'));
  const card=document.getElementById('ec-'+eid);
  if(card)card.classList.add('selected');
  try{
    const r=await fetch('results.php?get_exam=1&exam_id='+eid);
    const d=await r.json();
    if(!d.ok){toast('Exam could not be loaded');return;}
    currentExam    = d.exam;
    currentResults = d.results;
    const activeStudents = d.active_students || [];

    // Build merged student list
    // PHP already resolved all names — just use them directly
    const savedIds = new Set(currentResults.map(r=>r.student_id));
    const newStudents = activeStudents.filter(s=>!savedIds.has(s.id));

    currentStudents = [
      ...currentResults.map(r=>({
        id:           r.student_id,
        name:         r.name || '',
        roll_no:      r.roll_no,
        father_name:  r.father_name,
        section_name: r.section_name,
        contact:      r.contact,
        _from_results: true,
        _is_past: !activeStudents.find(s=>s.id===r.student_id)
      })),
      ...newStudents.map(s=>({...s, _from_results: false, _is_past: false}))
    ];

    renderResultsTable();
  }catch(e){toast('Load error: '+e.message);}
}

// ─────────────────────────────────────────────────────────────────────────
// HELPER: get max marks for a subject
// ─────────────────────────────────────────────────────────────────────────
function getSubjectMax(sub){
  if(currentExam.subjects_config && currentExam.subjects_config[sub]!==undefined)
    return parseFloat(currentExam.subjects_config[sub])||100;
  return currentExam.total_marks||100;
}

// isAbsentVal — only "A" alone means absent
function isAbsentVal(v){
  if(v===undefined||v===null||v==='')return false;
  return String(v).trim().toUpperCase()==='A';
}

// ─────────────────────────────────────────────────────────────────────────
// computeRowStats
// ─────────────────────────────────────────────────────────────────────────
function computeRowStats(marks, subs){
  const totalMaxAll = subs.reduce((acc,s)=>acc+getSubjectMax(s), 0);
  let obtained=0, filled=0, absentCnt=0;

  subs.forEach(sub=>{
    const raw = String(marks[sub]??'').trim();
    if(raw==='') return;
    filled++;
    if(isAbsentVal(raw)){
      absentCnt++;
    } else {
      const num = parseFloat(raw);
      if(!isNaN(num)) obtained += num;
    }
  });

  const allFilled  = filled === subs.length;
  const allAbsent  = allFilled && absentCnt === subs.length;
  const someAbsent = absentCnt > 0 && !allAbsent;

  let pct = null;
  if(allFilled && !allAbsent){
    pct = Math.round(obtained / totalMaxAll * 100);
  }

  return { obtained, totalMaxAll, filled, absentCnt, allFilled, allAbsent, someAbsent, pct };
}

// ─────────────────────────────────────────────────────────────────────────
// RENDER RESULTS TABLE
// ─────────────────────────────────────────────────────────────────────────
function renderResultsTable(){
  if(!currentExam)return;
  const exam=currentExam, subs=exam.subjects||[];
  document.getElementById('rpEmpty').style.display='none';
  const rpContent=document.getElementById('rpContent');
  rpContent.style.display='flex';

  const subjMarksStr=subs.map(s=>`${s}(${getSubjectMax(s)})`).join(', ');
  let dateLabel='';
  if(exam.exam_date){
    const d=new Date(exam.exam_date);
    dateLabel=` | Date: ${d.getDate()} ${MONTHS_S[d.getMonth()]} ${d.getFullYear()}`;
  }
  document.getElementById('rpTitle').textContent=exam.name+' — '+exam.year;
  document.getElementById('rpSub').textContent=
    'Class: '+exam.class_name+(exam.section_name?' ('+exam.section_name+')':'')
    +' | Subjects: '+subjMarksStr+dateLabel;

  ['btnGraph','btnToppers','btnNotify','btnPrint','btnEditExam','btnDelExam','btnSave'].forEach(id=>{
    const el=document.getElementById(id);if(el)el.style.display='';
  });

  const resMap={};
  currentResults.forEach(r=>{resMap[r.student_id]={rid:r.result_id||r.id,marks:r.marks};});

  let tableHtml=`
  <div style="padding:6px 12px;background:var(--amber-dim);border-bottom:1px solid rgba(180,83,9,.15);display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
    <span class="absent-hint">💡 Write <strong>A</strong> only in the subject where student was absent</span>
    <span style="font-size:10.5px;color:var(--text-3);">— Absent counts as 0 marks; total max stays full for all students</span>
  </div>
  <table class="marks-table">
    <thead><tr>
      <th class="left" style="min-width:30px;">#</th>
      <th class="left" style="min-width:50px;">Roll</th>
      <th class="left" style="min-width:160px;">Student</th>
      ${subs.map(s=>`<th title="${esc(s)}" style="min-width:90px;">${esc(s.length>8?s.slice(0,7)+'…':s)}<div style="font-size:9px;font-weight:600;color:var(--text-3);margin-top:1px;">/${getSubjectMax(s)}</div></th>`).join('')}
      <th style="min-width:100px;">Total /${subs.reduce((a,s)=>a+getSubjectMax(s),0)}</th>
      <th style="min-width:70px;">%</th>
      <th style="min-width:55px;">Grade</th>
    </tr></thead>
    <tbody>`;

  let classTotal=0, classCount=0;

  currentStudents.forEach((s,i)=>{
    const entry = resMap[s.id] || {rid:null, marks:{}};
    const marks  = entry.marks;
    const stats  = computeRowStats(marks, subs);
    const {obtained, totalMaxAll, allFilled, allAbsent, someAbsent, pct} = stats;
    const gr     = pct!==null ? getGrade(pct) : (allAbsent?'ABS':null);

    if(pct!==null){classTotal+=pct;classCount++;}

    let totHtml='—';
    if(allFilled){
      if(allAbsent){
        totHtml='<span style="color:var(--amber);font-weight:800;">Absent</span>';
      } else {
        totHtml=`${obtained} / ${totalMaxAll}`;
        if(someAbsent){
          totHtml+=` <span style="font-size:9px;color:var(--amber);font-weight:700;">(A in ${stats.absentCnt})</span>`;
        }
      }
    }

    let pctHtml='—';
    if(allFilled){
      if(allAbsent){pctHtml='<span class="grade g-abs">Absent</span>';}
      else if(pct!==null){pctHtml=pctBadge(pct);}
    }

    let grHtml='—';
    if(gr==='ABS'){grHtml='<span class="grade g-abs">A</span>';}
    else if(gr){grHtml=gradeBadge(gr);}

    const pastBadge = s._is_past ? '<span class="past-badge">Promoted</span>' : '';

    // ── KEY FIX: name resolution in JS ──
    // PHP already resolved the name via getStudentInfo().
    // If still empty (unknown legacy record), show a generic label with roll# or ID.
    let displayName = (s.name && String(s.name).trim()) ? String(s.name).trim() : '';
    if(!displayName){
      displayName = s.roll_no ? 'Student (Roll#'+s.roll_no+')' : 'Student #'+s.id;
    }

    tableHtml+=`<tr data-sid="${s.id}">
      <td>${i+1}</td>
      <td><span class="roll-b">${s.roll_no||'—'}</span></td>
      <td class="td-name left">
        ${esc(displayName)}${pastBadge}
        ${s.section_name?`<span class="sec-b" style="margin-left:4px;">${s.section_name}</span>`:''}
        <div style="font-size:10px;color:var(--text-3);">${esc(s.father_name||'')}</div>
      </td>
      ${subs.map(sub=>{
        const v=marks[sub];
        const displayVal=(v!==undefined&&v!=='')?String(v):'';
        const isAbs=isAbsentVal(displayVal);
        return `<td><input class="marks-input${isAbs?' is-absent':''}" type="text" inputmode="decimal"
          placeholder="—" value="${esc(displayVal)}"
          data-sid="${s.id}" data-sub="${esc(sub)}" data-max="${getSubjectMax(sub)}"
          oninput="onMarksChange(this)" onkeydown="marksNav(event,this)"
          onwheel="event.preventDefault()"
          onfocus="this.addEventListener('wheel',stopWheel,{passive:false})"
          onblur="this.removeEventListener('wheel',stopWheel)"></td>`;
      }).join('')}
      <td class="tot-cell" id="tot-${s.id}">${totHtml}</td>
      <td id="pct-${s.id}">${pctHtml}</td>
      <td id="gr-${s.id}">${grHtml}</td>
    </tr>`;
  });

  const avg=classCount>0?Math.round(classTotal/classCount):null;
  tableHtml+=`<tr class="total-row">
    <td colspan="3" style="text-align:left;font-size:11px;">Class Average (${classCount}/${currentStudents.length} complete)</td>
    ${subs.map(()=>'<td>—</td>').join('')}
    <td>—</td>
    <td>${avg!==null?pctBadge(avg):'—'}</td>
    <td>${avg!==null?gradeBadge(getGrade(avg)):'—'}</td>
  </tr>`;
  tableHtml+=`</tbody></table>`;
  document.getElementById('rpBody').innerHTML=tableHtml;
}

// Stop scroll wheel on marks inputs
function stopWheel(e){e.preventDefault();}

// Tab/Enter navigation
function marksNav(e,inp){
  if(e.key==='Tab'||e.key==='Enter'){
    e.preventDefault();
    const all=[...document.querySelectorAll('.marks-input')];
    const i=all.indexOf(inp);
    if(i<all.length-1)all[i+1].focus();
  }
}

// onMarksChange
function onMarksChange(inp){
  const raw  = inp.value.trim().toUpperCase();
  const isAbs = raw==='A';
  const max   = parseFloat(inp.dataset.max)||100;
  const num   = parseFloat(inp.value);

  inp.classList.remove('invalid','is-absent');
  if(isAbs){
    inp.classList.add('is-absent');
  } else if(raw!==''&&(isNaN(num)||num<0||num>max)){
    inp.classList.add('invalid');
  }

  const sid = inp.dataset.sid;
  const row = inp.closest('tr');
  if(!row)return;

  const subs=currentExam.subjects||[];
  const marks={};
  row.querySelectorAll('.marks-input').forEach(i2=>{
    const r2=i2.value.trim().toUpperCase();
    marks[i2.dataset.sub] = r2===''?'':(r2==='A'?'A':parseFloat(i2.value));
  });

  const stats=computeRowStats(marks,subs);
  const {obtained,totalMaxAll,allFilled,allAbsent,someAbsent,pct}=stats;

  const totEl=document.getElementById('tot-'+sid);
  const pctEl=document.getElementById('pct-'+sid);
  const grEl =document.getElementById('gr-' +sid);

  if(!allFilled){
    if(totEl)totEl.textContent='—';
    if(pctEl)pctEl.textContent='—';
    if(grEl) grEl.textContent='—';
    return;
  }
  if(allAbsent){
    if(totEl)totEl.innerHTML='<span style="color:var(--amber);font-weight:800;">Absent</span>';
    if(pctEl)pctEl.innerHTML='<span class="grade g-abs">Absent</span>';
    if(grEl) grEl.innerHTML='<span class="grade g-abs">A</span>';
    return;
  }
  if(totEl){
    totEl.innerHTML=`${obtained} / ${totalMaxAll}`+
      (someAbsent?` <span style="font-size:9px;color:var(--amber);font-weight:700;">(A in ${stats.absentCnt})</span>`:'');
  }
  if(pct!==null){
    if(pctEl)pctEl.innerHTML=pctBadge(pct);
    if(grEl) grEl.innerHTML=gradeBadge(getGrade(pct));
  } else {
    if(pctEl)pctEl.textContent='—';
    if(grEl) grEl.textContent='—';
  }
}

// SAVE RESULTS
async function saveResults(){
  if(!currentExam){toast('Select an exam first');return;}
  const rows=[...document.querySelectorAll('#rpBody tr[data-sid]')];
  const results=[];
  rows.forEach(row=>{
    const sid=row.dataset.sid;
    const marks={};
    row.querySelectorAll('.marks-input').forEach(inp=>{
      const raw=inp.value.trim().toUpperCase();
      if(raw===''){marks[inp.dataset.sub]='';}
      else if(raw==='A'){marks[inp.dataset.sub]='A';}
      else{marks[inp.dataset.sub]=parseFloat(inp.value);}
    });
    results.push({student_id:parseInt(sid),marks});
  });
  const fd=new FormData();
  fd.append('action','save_results');
  fd.append('exam_id',currentExam.id);
  fd.append('results',JSON.stringify(results));
  try{
    const r=await fetch('results.php',{method:'POST',body:fd});
    const d=await r.json();
    if(d.ok)showSaveBar('Results saved successfully!');
    else toast(d.msg||'Save error');
  }catch(e){toast('Server error');}
}

// EDIT EXAM
function editExam(){
  if(!currentExam)return;
  editingExamId=currentExam.id;
  const subs=currentExam.subjects||[];
  const cfg=currentExam.subjects_config||{};
  examSubjects=subs.map(s=>({name:s,maxMarks:cfg[s]||currentExam.total_marks||100}));
  document.getElementById('createExamTitle').textContent  = 'Edit Exam';
  document.getElementById('createExamBtnLbl').textContent = 'Update Exam';
  document.getElementById('examName').value   = currentExam.name;
  document.getElementById('examClass').value  = currentExam.class_name;
  loadExamSections(currentExam.section_name||'');
  document.getElementById('examYear').value   = currentExam.year;
  document.getElementById('examDate').value   = currentExam.exam_date||'';
  document.getElementById('examDefaultMarks').value = currentExam.total_marks||100;
  renderSubTable();
  openModal('createExamModal');
}

// DELETE EXAM
function deleteExam(){
  if(!currentExam)return;
  document.getElementById('confTitle').textContent='Delete Exam';
  document.getElementById('confMsg').innerHTML=`"${esc(currentExam.name)}" and all its results will be permanently deleted.`;
  document.getElementById('confOkBtn').onclick=async()=>{
    closeModal('confirmOverlay');
    const fd=new FormData();fd.append('action','delete_exam');fd.append('exam_id',currentExam.id);
    try{
      const r=await fetch('results.php',{method:'POST',body:fd});
      const d=await r.json();
      if(d.ok){showSaveBar('Exam deleted!');setTimeout(()=>reloadExams(),600);}
      else toast(d.msg);
    }catch(e){toast('Error');}
  };
  openModal('confirmOverlay');
}

// GRAPH
let graphChart=null;
function showGraph(){
  if(!currentExam||!currentStudents.length)return;
  const subs=currentExam.subjects;
  const resMap={};currentResults.forEach(r=>{resMap[r.student_id]=r.marks;});
  const labels=[],data=[],colors=[];
  currentStudents.forEach(s=>{
    const marks=resMap[s.id]||{};
    // Use resolved name from currentStudents
    let studentName = (s.name && String(s.name).trim()) ? String(s.name).trim() : '';
    const graphLabel = studentName
      ? studentName.split(/\s+/)[0]
      : (s.roll_no ? 'Roll'+s.roll_no : 'S'+s.id);
    let obtained=0,filled=0,absentCnt=0;
    subs.forEach(sub=>{
      const raw=String(marks[sub]??'').trim();
      if(raw==='') return;
      filled++;
      if(isAbsentVal(raw)) absentCnt++;
      else {
        const num=parseFloat(raw);
        if(!isNaN(num)) obtained+=num;
      }
    });
    if(filled>0){
      const totalMaxAll=subs.reduce((acc,sub)=>acc+getSubjectMax(sub),0);
      const pct=Math.round(obtained/totalMaxAll*100);
      labels.push(graphLabel+(s.roll_no?'('+s.roll_no+')':''));
      data.push(pct);
      colors.push(pct>=80?'rgba(21,128,61,.7)':pct>=60?'rgba(29,110,245,.7)':pct>=40?'rgba(180,83,9,.7)':'rgba(185,28,28,.7)');
    }
  });
  document.getElementById('graphTitle').textContent=currentExam.name+' — Class Performance';
  if(!labels.length){
    document.getElementById('graphSummary').innerHTML=`<span class="grade g-na">No complete results yet</span>`;
    openModal('graphModal');
    if(graphChart){graphChart.destroy();graphChart=null;}
    return;
  }
  const avg=data.length?Math.round(data.reduce((a,b)=>a+b,0)/data.length):0;
  const max=data.length?Math.max(...data):0;const min=data.length?Math.min(...data):0;
  document.getElementById('graphSummary').innerHTML=`
    <span class="grade g-ap">Class Avg: ${avg}%</span>
    <span class="grade g-b">Highest: ${max}%</span>
    <span class="grade g-d">Lowest: ${min}%</span>
    <span class="grade g-na">${data.length} students</span>`;
  openModal('graphModal');
  setTimeout(()=>{
    const canvas=document.getElementById('graphCanvas');
    if(graphChart)graphChart.destroy();
    const isDark=html.dataset.theme==='dark';
    const textColor=isDark?'#94a3b8':'#475569';const gridColor=isDark?'rgba(255,255,255,.06)':'rgba(0,0,0,.06)';
    graphChart=new Chart(canvas.getContext('2d'),{
      type:'bar',
      data:{labels,datasets:[{label:'Score %',data,backgroundColor:colors,borderRadius:5,borderSkipped:false}]},
      options:{responsive:true,maintainAspectRatio:false,
        plugins:{legend:{display:false}},
        scales:{y:{beginAtZero:true,max:100,ticks:{color:textColor,callback:v=>v+'%'},grid:{color:gridColor}},x:{ticks:{color:textColor},grid:{display:false}}}}
    });
  },100);
}

// STUDENT SEARCH — only active students
let _stuST;
function searchStudentDebounce(){clearTimeout(_stuST);_stuST=setTimeout(doStudentSearch,350);}
function clearStudentSearch(){
  document.getElementById('srRoll').value='';
  document.getElementById('srClass').value='';
  document.getElementById('srName').value='';
  document.getElementById('stuSearchResults').innerHTML='<div style="text-align:center;color:var(--text-3);font-size:12px;padding:20px;">Enter roll#, class or name to search</div>';
}
async function doStudentSearch(){
  const roll=document.getElementById('srRoll').value.trim();
  const cls=document.getElementById('srClass').value.trim();
  const name=document.getElementById('srName').value.trim();
  if(!roll&&!cls&&!name){
    document.getElementById('stuSearchResults').innerHTML='<div style="text-align:center;color:var(--text-3);font-size:12px;padding:20px;">Enter roll#, class or name to search</div>';return;
  }
  let url='results.php?search_student=1';
  if(roll)url+='&roll='+encodeURIComponent(roll);
  if(cls) url+='&cls='+encodeURIComponent(cls);
  if(name)url+='&name='+encodeURIComponent(name);
  try{
    const r=await fetch(url);const data=await r.json();
    const cont=document.getElementById('stuSearchResults');
    if(!data.length){cont.innerHTML='<div style="text-align:center;color:var(--text-3);font-size:12px;padding:16px;">No students found</div>';return;}
    cont.innerHTML=data.map(s=>`
      <div onclick="loadStudentHistory(${s.id},'${esc(s.name)}')" style="display:flex;align-items:center;gap:10px;padding:9px 12px;border:1px solid var(--border);border-radius:var(--radius-sm);cursor:pointer;background:var(--surface-alt);transition:all .12s;" onmouseover="this.style.borderColor='var(--blue)'" onmouseout="this.style.borderColor='var(--border)'">
        <div style="width:32px;height:32px;border-radius:50%;background:var(--blue-dim);color:var(--blue);display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:800;flex-shrink:0;">${esc(s.name.slice(0,2).toUpperCase())}</div>
        <div style="flex:1;min-width:0;">
          <div style="font-weight:700;font-size:12.5px;">${esc(s.name)}</div>
          <div style="font-size:10.5px;color:var(--text-3);">Class ${esc(s.class_name)} · ${esc(s.section_name||'—')} · Roll# ${s.roll_no}</div>
          <div style="font-size:10px;color:var(--text-3);">Father: ${esc(s.father_name||'—')}</div>
        </div>
        <svg style="width:14px;height:14px;fill:var(--text-3);" viewBox="0 0 24 24"><path d="M10 17l5-5-5-5v10z"/></svg>
      </div>`).join('');
  }catch(e){toast('Search error');}
}

let currentHistStudent=null;
async function loadStudentHistory(sid,name){
  closeModal('studentSearchModal');
  try{
    const r=await fetch(`results.php?student_history=1&sid=${sid}`);
    const d=await r.json();
    if(!d.ok){toast('History could not be loaded');return;}
    currentHistStudent=d;
    document.getElementById('histTitle').textContent=name+' — Full History';
    const hist=d.history;
    if(!hist.length){
      document.getElementById('histBody').innerHTML='<div style="text-align:center;padding:30px;color:var(--text-3);"><p style="font-size:13px;font-weight:600;">No results found for this student</p></div>';
      document.getElementById('histGraphBtn').style.display='none';
      openModal('historyModal');return;
    }
    let histHtml='';
    hist.forEach(h=>{
      const subs=h.subjects||[];const cfg=h.subjects_config||{};const marks=h.marks||{};
      const getMax=(sub)=>cfg[sub]||h.total_marks||100;
      const totalMaxAll=subs.reduce((acc,sub)=>acc+getMax(sub),0);
      let obtained=0,filled=0,absentCnt=0;
      subs.forEach(sub=>{
        const v=marks[sub];const raw=String(v??'').trim();
        if(raw==='')return;
        filled++;
        if(isAbsentVal(raw)){absentCnt++;}
        else{const num=parseFloat(raw);if(!isNaN(num))obtained+=num;}
      });
      const allFilled=filled===subs.length;
      const allAbsent=allFilled&&absentCnt===subs.length;
      const pct=allFilled&&!allAbsent&&totalMaxAll>0?Math.round(obtained/totalMaxAll*100):null;
      const gr=pct!==null?getGrade(pct):(allAbsent?'ABS':null);

      let dateStr='';
      if(h.exam_date){const d=new Date(h.exam_date);dateStr=' · '+d.getDate()+' '+MONTHS_S[d.getMonth()]+' '+d.getFullYear();}

      histHtml+=`<div class="hist-exam-block">
        <div class="hist-exam-name">${esc(h.exam_name)}</div>
        <div class="hist-exam-meta">Class: ${esc(h.class_name)} · Year: ${h.year}${dateStr}</div>
        <div class="hist-marks-row">
          ${subs.map(sub=>{
            const sm=getMax(sub);const v=marks[sub];
            const vStr=v!==undefined&&v!==''?String(v):'—';
            const isAbs=isAbsentVal(vStr);
            const numV=parseFloat(v);
            const pctSub=!isAbs&&v!==undefined&&v!==''&&sm>0?Math.round(numV/sm*100):null;
            return `<div class="hist-mark-chip" style="${isAbs?'background:var(--amber-dim);border-color:rgba(180,83,9,.2);':''}">
              <span class="hist-mark-sub">${esc(sub)}</span>
              <span class="hist-mark-val" style="${isAbs?'color:var(--amber);':''}">${isAbs?'Absent':vStr}${!isAbs&&v!==undefined&&v!==''?`<span style="font-size:9px;color:var(--text-3);">/${sm}</span>`:''}</span>
              <span class="hist-mark-pct">${pctSub!==null?pctSub+'%':''}</span>
            </div>`;
          }).join('')}
        </div>
        ${pct!==null
          ?`<div class="hist-summary"><span class="hist-avg-pill ${gradeClass(gr)}">${gr} — ${pct}%</span><span style="font-size:11px;color:var(--text-3);">Total: ${obtained} / ${totalMaxAll}${absentCnt>0?' ('+absentCnt+' absent)':''}</span></div>`
          :(allAbsent?`<div class="hist-summary"><span class="hist-avg-pill" style="background:var(--amber-dim);color:var(--amber);">Absent</span></div>`:'')}
      </div>`;
    });
    document.getElementById('histBody').innerHTML=histHtml;
    document.getElementById('histGraphBtn').style.display='';
    openModal('historyModal');
  }catch(e){toast('Error: '+e.message);}
}

let stuGraphChart=null;
function showStudentGraph(){
  if(!currentHistStudent)return;
  const hist=currentHistStudent.history;
  const labels=[],data=[];
  hist.forEach(h=>{
    const subs=h.subjects||[];const cfg=h.subjects_config||{};const marks=h.marks||{};
    const totalMaxAll=subs.reduce((acc,sub)=>acc+(cfg[sub]||h.total_marks||100),0);
    let obtained=0,filled=0,absentCnt=0;
    subs.forEach(sub=>{
      const v=marks[sub];const raw=String(v??'').trim();
      if(raw==='')return;filled++;
      if(isAbsentVal(raw)){absentCnt++;}
      else{const num=parseFloat(raw);if(!isNaN(num))obtained+=num;}
    });
    const allFilled=filled===subs.length;
    const allAbsent=allFilled&&absentCnt===subs.length;
    if(filled>0&&!allAbsent&&totalMaxAll>0){
      labels.push(h.exam_name+'\n'+h.year);
      data.push(Math.round(obtained/totalMaxAll*100));
    }
  });
  document.getElementById('graphTitle').textContent=currentHistStudent.student.name+' — Performance Trend';
  if(!labels.length){
    document.getElementById('graphSummary').innerHTML=`<span class="grade g-na">No complete exam records yet</span>`;
    closeModal('historyModal');openModal('graphModal');
    if(graphChart){graphChart.destroy();graphChart=null;}
    return;
  }
  const avg=data.length?Math.round(data.reduce((a,b)=>a+b,0)/data.length):0;
  document.getElementById('graphSummary').innerHTML=`<span class="grade g-ap">Average: ${avg}%</span><span class="grade g-b">Best: ${data.length?Math.max(...data):0}%</span><span class="grade g-na">${data.length} exams</span>`;
  closeModal('historyModal');openModal('graphModal');
  setTimeout(()=>{
    const canvas=document.getElementById('graphCanvas');if(graphChart)graphChart.destroy();
    const isDark=html.dataset.theme==='dark';const textColor=isDark?'#94a3b8':'#475569';const gridColor=isDark?'rgba(255,255,255,.06)':'rgba(0,0,0,.06)';
    graphChart=new Chart(canvas.getContext('2d'),{type:'line',
      data:{labels,datasets:[{label:'Score %',data,borderColor:'#1d6ef5',backgroundColor:'rgba(29,110,245,.08)',pointBackgroundColor:'#1d6ef5',pointRadius:5,tension:.35,fill:true}]},
      options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}},
        scales:{y:{beginAtZero:true,max:100,ticks:{color:textColor,callback:v=>v+'%'},grid:{color:gridColor}},x:{ticks:{color:textColor,maxRotation:30},grid:{display:false}}}}
    });
  },100);
}

// WHATSAPP
function openNotifyModal(){
  if(!currentExam||!currentStudents.length)return;
  const resMap={};currentResults.forEach(r=>{resMap[r.student_id]=r;});
  const subs=currentExam.subjects||[];
  const notifHtml=currentStudents.map(s=>{
    const entry=resMap[s.id];const marks=entry?entry.marks:{};
    const stats=computeRowStats(marks,subs);
    const phone=buildPhone(s.contact||'');const hasPhone=!!phone;
    const msg=buildResultMsg(s,currentExam,marks,subs,stats);
    const waLink=phone?`https://wa.me/${phone}?text=${encodeURIComponent(msg)}`:'';
    // Use resolved name
    const displayName = (s.name && String(s.name).trim()) ? String(s.name).trim()
                        : (s.roll_no ? 'Roll#'+s.roll_no : 'Student #'+s.id);
    return `<div style="display:flex;align-items:center;gap:8px;padding:8px 10px;border:1px solid var(--border);border-radius:6px;background:var(--surface-alt);">
      <div style="flex:1;min-width:0;">
        <div style="font-weight:700;font-size:12px;">${esc(displayName)}</div>
        <div style="font-size:10.5px;color:var(--text-3);">${stats.pct!==null?stats.pct+'%':stats.allAbsent?'Absent':''} · ${hasPhone?'Contact available':'No contact'}</div>
      </div>
      ${hasPhone?`<a href="${esc(waLink)}" target="_blank" style="display:inline-flex;align-items:center;gap:4px;padding:5px 10px;background:#dcfce7;color:#15803d;border:none;border-radius:5px;font-size:11.5px;font-weight:700;text-decoration:none;" onmouseover="this.style.background='#15803d';this.style.color='#fff'" onmouseout="this.style.background='#dcfce7';this.style.color='#15803d'">
        <svg style="width:13px;height:13px;fill:currentColor;" viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413z"/><path d="M12 0C5.373 0 0 5.373 0 12s5.373 12 12 12 12-5.373 12-12S18.627 0 12 0zm0 21.894a9.875 9.875 0 01-5.032-1.378l-.36-.214-3.737.98.998-3.648-.235-.374A9.86 9.86 0 012.1 12c0-5.458 4.441-9.894 9.9-9.894 5.46 0 9.9 4.436 9.9 9.894 0 5.458-4.44 9.894-9.9 9.894z"/></svg>Send
      </a>`:`<span style="font-size:10.5px;color:var(--text-3);opacity:.5;">No phone</span>`}
    </div>`;
  }).join('');
  document.getElementById('notifyList').innerHTML=notifHtml;openModal('notifyModal');
}

function buildResultMsg(s,exam,marks,subs,stats){
  const sName = (s.name && String(s.name).trim()) ? String(s.name).trim()
                : (s.roll_no ? 'Roll#'+s.roll_no : 'Student #'+s.id);
  let lines=`Assalam o Alaikum,\n\n📋 *${exam.name} — ${exam.year}*\n`;
  if(exam.exam_date){const d=new Date(exam.exam_date);lines+=`📅 *Date: ${d.getDate()} ${MONTHS_S[d.getMonth()]} ${d.getFullYear()}*\n`;}
  lines+=`${'─'.repeat(35)}\n\n👤 *${sName}*\nClass: ${exam.class_name}${exam.section_name?' / '+exam.section_name:''} · Roll # ${s.roll_no||'—'}\n\n📊 *Subject-wise Marks:*\n`;
  subs.forEach(sub=>{
    const v=marks[sub];const sm=getSubjectMax(sub);
    lines+=`• ${sub}: *${isAbsentVal(v)?'Absent (0)':v!==undefined&&v!==''?v:'—'}* / ${sm}\n`;
  });
  lines+=`\n📈 *Total: ${stats.pct!==null?stats.obtained+' / '+stats.totalMaxAll:(stats.allAbsent?'Absent':'—')}*\n`;
  if(stats.pct!==null)lines+=`📊 *Percentage: ${stats.pct}%*\n📋 *Grade: ${getGrade(stats.pct)}*\n`;
  lines+=`\n${'─'.repeat(35)}\nThank You — Your School Name`;
  return lines;
}

// PRINT
function doPrint(){
  if(!currentExam)return;
  const subs=currentExam.subjects||[];
  const resMap={};currentResults.forEach(r=>{resMap[r.student_id]=r.marks;});
  let dateLabel='';
  if(currentExam.exam_date){const d=new Date(currentExam.exam_date);dateLabel=` | Date: ${d.getDate()} ${MONTHS_S[d.getMonth()]} ${d.getFullYear()}`;}
  const totalMaxAll=subs.reduce((acc,s)=>acc+getSubjectMax(s),0);

  let rows='';
  currentStudents.forEach((s,i)=>{
    const marks=resMap[s.id]||{};
    const stats=computeRowStats(marks,subs);
    const {obtained,allFilled,allAbsent,pct}=stats;
    const gr=pct!==null?getGrade(pct):(allAbsent?'Absent':null);
    // Use resolved name for print too
    const displayName = (s.name && String(s.name).trim()) ? String(s.name).trim()
                        : (s.roll_no ? 'Student (Roll#'+s.roll_no+')' : 'Student #'+s.id);
    rows+=`<tr>
      <td>${i+1}</td><td>${s.roll_no||'—'}</td><td>${displayName}${s._is_past?' (Promoted)':''}</td>
      ${subs.map(sub=>{const v=marks[sub];return `<td>${isAbsentVal(v)?'<strong>Absent</strong>':v!==undefined&&v!==''?v:'—'}</td>`;}).join('')}
      <td>${allFilled?(allAbsent?'Absent':obtained+'/'+totalMaxAll):'—'}</td>
      <td>${pct!==null?pct+'%':(allAbsent?'Absent':'—')}</td>
      <td>${gr||'—'}</td>
    </tr>`;
  });

  document.getElementById('printArea').innerHTML=`
    <div class="print-head">
      <div class="print-school">Your School Name</div>
      <div class="print-sub">Official Result Card</div>
      <div class="print-exam">${currentExam.name} — ${currentExam.year} | Class: ${currentExam.class_name}${currentExam.section_name?' ('+currentExam.section_name+')':''}${dateLabel}</div>
    </div>
    <table>
      <thead><tr><th>#</th><th>Roll</th><th>Name</th>${subs.map(s=>`<th>${s}<br><span style="font-weight:500">/${getSubjectMax(s)}</span></th>`).join('')}<th>Total /${totalMaxAll}</th><th>%</th><th>Grade</th></tr></thead>
      <tbody>${rows}</tbody>
    </table>
    <div class="print-foot">Printed on ${new Date().toLocaleDateString()}  Your School Name </div>`;
  window.print();
}

function printStudentHistory(){
  if(!currentHistStudent)return;
  const s=currentHistStudent.student;const hist=currentHistStudent.history;
  let rows='';
  hist.forEach(h=>{
    const subs=h.subjects||[];const cfg=h.subjects_config||{};const marks=h.marks||{};
    const totalMaxAll=subs.reduce((acc,sub)=>acc+(cfg[sub]||h.total_marks||100),0);
    let obtained=0,filled=0,absentCnt=0;
    subs.forEach(sub=>{
      const v=marks[sub];const raw=String(v??'').trim();if(raw==='')return;filled++;
      if(isAbsentVal(raw)){absentCnt++;}
      else{const num=parseFloat(raw);if(!isNaN(num))obtained+=num;}
    });
    const allFilled=filled===subs.length;
    const allAbsent=allFilled&&absentCnt===subs.length;
    const pct=allFilled&&!allAbsent&&totalMaxAll>0?Math.round(obtained/totalMaxAll*100):null;
    let dateStr='';if(h.exam_date){const ed=new Date(h.exam_date);dateStr=ed.getDate()+' '+MONTHS_S[ed.getMonth()]+' '+ed.getFullYear();}
    rows+=`<tr><td>${h.exam_name}</td><td>${dateStr||h.year}</td><td>${h.class_name}</td>
      <td>${subs.map(sub=>{const v=marks[sub];const sm=cfg[sub]||h.total_marks||100;return sub+': '+(isAbsentVal(v)?'Absent(0)':v!==undefined&&v!==''?v:'—')+'/'+sm;}).join(' | ')}</td>
      <td>${pct!==null?obtained+'/'+totalMaxAll:'—'}</td>
      <td>${pct!==null?pct+'%':(allAbsent?'Absent':'—')}</td>
      <td>${pct!==null?getGrade(pct):(allAbsent?'Absent':'—')}</td></tr>`;
  });
  document.getElementById('printArea').innerHTML=`
    <div class="print-head">
      <div class="print-school">Your School Name</div>
      <div class="print-sub">Student Performance Report</div>
      <div class="print-exam">${s.name||'Student'} | Class: ${s.class_name} | Roll #${s.roll_no||'—'}</div>
    </div>
    <table><thead><tr><th>Exam</th><th>Date</th><th>Class</th><th>Marks Detail</th><th>Total</th><th>%</th><th>Grade</th></tr></thead><tbody>${rows}</tbody></table>
    <div class="print-foot">Printed on ${new Date().toLocaleDateString()}Your School Name</div>`;
  closeModal('historyModal');setTimeout(()=>window.print(),100);
}

// TOP 5 TOPPERS (rank-based — ties share the same position)
function showToppers(){
  if(!currentExam||!currentStudents.length){toast('No students loaded');return;}
  const subs=currentExam.subjects||[];
  const resMap={};currentResults.forEach(r=>{resMap[r.student_id]=r.marks;});
  const totalMaxAll=subs.reduce((acc,sub)=>acc+getSubjectMax(sub),0);

  // Build scored list
  const scored=[];
  currentStudents.forEach(s=>{
    const marks=resMap[s.id]||{};
    let obtained=0,filled=0,absentCnt=0;
    subs.forEach(sub=>{
      const raw=String(marks[sub]??'').trim();
      if(raw==='')return;
      filled++;
      if(isAbsentVal(raw)){absentCnt++;}
      else{const num=parseFloat(raw);if(!isNaN(num))obtained+=num;}
    });
    const allFilled=filled===subs.length;
    const allAbsent=allFilled&&absentCnt===subs.length;
    if(!allFilled||allAbsent)return; // skip incomplete or fully absent
    const pct=Math.round(obtained/totalMaxAll*100);
    const displayName=(s.name&&String(s.name).trim())?String(s.name).trim():(s.roll_no?'Roll#'+s.roll_no:'Student #'+s.id);
    scored.push({name:displayName,roll_no:s.roll_no,father_name:s.father_name||'',obtained,pct,marks,absentCnt});
  });

  // Sort descending by obtained marks
  scored.sort((a,b)=>b.obtained-a.obtained);

  // ── Assign competition rank: same obtained marks = same rank ──
  let rank=0, lastObtained=null;
  scored.forEach(st=>{
    if(st.obtained!==lastObtained){
      rank++;
      lastObtained=st.obtained;
    }
    st.rank=rank;
  });

  // Take everyone whose rank falls within top 5 positions (could be >5 students if tied)
  const top=scored.filter(st=>st.rank<=5);

  document.getElementById('topModalTitle').textContent='🏆 Top 5 Students — '+currentExam.name+' '+currentExam.year;

  const medals=['🥇','🥈','🥉','4️⃣','5️⃣'];
  const medalColors=['#f59e0b','#94a3b8','#cd7c2f','#64748b','#64748b'];
  const medalBg=['#fffbeb','#f8fafc','#fff7ed','#f8fafc','#f8fafc'];

  if(!top.length){
    document.getElementById('topModalBody').innerHTML=`<div style="text-align:center;padding:30px;color:var(--text-3);font-size:13px;font-weight:600;">No complete results yet — enter marks first</div>`;
    openModal('topModal');return;
  }

  let html=`<div style="margin-bottom:14px;font-size:11px;color:var(--text-3);padding:6px 10px;background:var(--blue-dim);border-radius:6px;border-left:3px solid var(--blue);">
    Total Marks: <strong>${totalMaxAll}</strong> &nbsp;|&nbsp; Subjects: <strong>${subs.join(', ')}</strong> &nbsp;|&nbsp; ${scored.length} students ranked
  </div>`;

  top.forEach(st=>{
    const i=st.rank-1; // index into medal arrays (0-based)
    const gr=getGrade(st.pct);
    const subBreakdown=subs.map(sub=>{
      const v=st.marks[sub];const sm=getSubjectMax(sub);
      const isAbs=isAbsentVal(v);
      return `<span style="display:inline-flex;flex-direction:column;align-items:center;background:var(--surface);border:1px solid var(--border);border-radius:5px;padding:4px 8px;min-width:60px;">
        <span style="font-size:9px;font-weight:700;color:var(--text-3);text-transform:uppercase;letter-spacing:.4px;">${esc(sub)}</span>
        <span style="font-size:13px;font-weight:800;color:${isAbs?'var(--amber)':'var(--text)'};">${isAbs?'A':v!==undefined&&v!==''?v:'—'}</span>
        <span style="font-size:9px;color:var(--text-3);">/${sm}</span>
      </span>`;
    }).join('');

    html+=`<div style="display:flex;gap:12px;align-items:flex-start;padding:13px 14px;border-radius:10px;margin-bottom:8px;background:${medalBg[i]};border:1.5px solid ${i===0?'#f59e0b':i===1?'#94a3b8':i===2?'#cd7c2f':'var(--border)'};">
      <div style="width:44px;height:44px;border-radius:50%;background:${medalColors[i]};display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0;box-shadow:0 2px 8px rgba(0,0,0,.12);">${medals[i]}</div>
      <div style="flex:1;min-width:0;">
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:3px;flex-wrap:wrap;">
          <span style="font-size:14px;font-weight:800;color:var(--text);">${esc(st.name)}</span>
          <span style="font-size:10px;font-weight:700;background:var(--surface-alt);border:1px solid var(--border);color:var(--text-3);padding:1px 7px;border-radius:10px;">Roll# ${st.roll_no||'—'}</span>
          <span class="${gradeClass(gr)}" style="font-size:11px;">${gr}</span>
          ${st.absentCnt>0?`<span style="font-size:9px;background:var(--amber-dim);color:var(--amber);padding:1px 6px;border-radius:4px;font-weight:700;">${st.absentCnt} absent</span>`:''}
        </div>
        <div style="font-size:10px;color:var(--text-3);margin-bottom:8px;">${esc(st.father_name)}</div>
        <div style="display:flex;flex-wrap:wrap;gap:5px;margin-bottom:8px;">${subBreakdown}</div>
        <div style="display:flex;align-items:center;gap:10px;">
          <span style="font-size:13px;font-weight:800;color:var(--text);">${st.obtained} / ${totalMaxAll}</span>
          <div style="flex:1;height:8px;background:var(--border);border-radius:4px;overflow:hidden;max-width:120px;">
            <div style="height:100%;width:${st.pct}%;background:${st.pct>=80?'var(--green)':st.pct>=60?'var(--blue)':'var(--amber)'};border-radius:4px;"></div>
          </div>
          <span style="font-size:15px;font-weight:900;color:${st.pct>=80?'var(--green)':st.pct>=60?'var(--blue)':'var(--amber)'};">${st.pct}%</span>
        </div>
      </div>
    </div>`;
  });

  document.getElementById('topModalBody').innerHTML=html;
  openModal('topModal');
}

// HELPERS
function getGrade(pct){if(pct>=90)return'A+';if(pct>=80)return'A';if(pct>=70)return'B';if(pct>=60)return'C';if(pct>=50)return'D';return'F';}
function gradeClass(gr){return 'grade '+({'A+':'g-ap','A':'g-a','B':'g-b','C':'g-c','D':'g-d','F':'g-f'}[gr]||'g-na');}
function gradeBadge(gr){return `<span class="${gradeClass(gr)}">${gr}</span>`;}
function pctBadge(pct){
  const color=pct>=80?'#15803d':pct>=60?'#1d6ef5':pct>=40?'#b45309':'#b91c1c';
  return `<div><div class="pct-bar"><div class="pct-bar-fill" style="width:${pct}%;background:${color};"></div></div><div class="pct-text">${pct}%</div></div>`;
}
function buildPhone(c){if(!c)return'';let p=c.replace(/\D/g,'');if(p.length===11&&p[0]==='0')p='92'+p.slice(1);return p.length>=10?p:'';}
function esc(s){const d=document.createElement('div');d.textContent=s??'';return d.innerHTML;}

// KEYBOARD SHORTCUTS
const SC={F1:'dashboard.php',F2:'student.php',F3:'employee.php',F4:'fee.php',F5:'polio.php',F6:'record.php',F7:'attendance.php',F8:'results.php',F9:'expenses.php',F10:'change.php',F11:'logout.php'};
document.addEventListener('keydown',e=>{
  if(['INPUT','TEXTAREA','SELECT'].includes(document.activeElement.tagName))return;
  if(e.key==='Escape'){document.querySelectorAll('.modal-overlay.open').forEach(m=>m.classList.remove('open'));return;}
  if(e.key==='n'||e.key==='N'){openNewExamModal();return;}
  if(e.key==='s'&&currentExam){saveResults();return;}
  if(SC[e.key]){e.preventDefault();location.href=SC[e.key];}
});
</script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
</body>
</html>