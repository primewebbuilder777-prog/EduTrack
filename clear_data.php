<?php
// clear_data.php
require_once __DIR__ . '/logic/license.php';
lic_gate();
require_once(__DIR__ . '/logic/connection.php');
require_once(__DIR__ . '/logic/fee_helpers.php');
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$confirmText = trim($input['confirm'] ?? '');

// Require exact confirmation phrase
if ($confirmText !== 'DELETE ALL DATA') {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Confirmation text galat hai.']);
    exit;
}

try {
    feeEnsureColumns($conn);

    // Tables to clear (preserve: users, classes, sections)
    $tablesToClear = [
        'class_extra_due_exclusions',
        'class_extra_dues',
        'attendance',
        'expenses',
        'employee_salaries',
        'employee_advances',
        'fee_payments',
        'past_employees',
        'past_students',
        'polio_records',
        'results',
        'employees',
        'students',
        'teachers',
    ];

    $conn->exec('BEGIN TRANSACTION');
    foreach ($tablesToClear as $table) {
        // Check table exists before deleting
        $exists = $conn->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=" . $conn->quote($table)
        )->fetchColumn();
        if ($exists) {
            $conn->exec("DELETE FROM $table");
            // Reset auto-increment
            $conn->exec("DELETE FROM sqlite_sequence WHERE name=" . $conn->quote($table));
        }
    }
    $conn->exec('COMMIT');

    header('Content-Type: application/json');
    echo json_encode([
        'success' => true,
        'message' => 'Tamam data saaf ho gaya. Users, classes aur sections mehfooz hain.',
        'cleared' => $tablesToClear
    ]);

} catch (Exception $e) {
    try { $conn->exec('ROLLBACK'); } catch(Exception $x) {}
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}
?>