<?php
/**
 * Automated Verification: 3-Path Approval Routing & Program Head 2-Step Workflow
 *
 * Verifies:
 *   Path 1 (Student Org):  Student Org -> Admin 1 (Ar-Jay) -> Admin 2 (Ian) -> Dean Yulo
 *   Path 2 (Faculty):      Faculty -> Admin 2 (Ian) -> Dean Yulo
 *   Path 3 (Program Head): Program Head -> Admin 2 (Ian) -> Dean Yulo
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/config/config.php';
require_once $rootDir . '/config/database.php';
require_once $rootDir . '/includes/functions.php';

$passed = 0;
$failed = 0;

function checkRoute(string $label, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : "") . "\n";
    }
}

echo "========================================================================\n";
echo "  PROGRAM HEAD 2-STEP APPROVAL CHAIN & 3-PATH ROUTING VERIFICATION\n";
echo "========================================================================\n\n";

// 1. PHP Syntax Checks
echo "--- 1. PHP Syntax Checks ---\n";
$files = [
    'api/proposal-save.php',
    'api/proposal-update.php',
    'includes/functions.php',
    'admin1/review.php',
    'admin1/activities.php',
    'admin1/view-activity.php',
    'admin2/review.php',
    'admin2/activities.php',
    'faculty/proposal-view.php',
];
foreach ($files as $f) {
    $out = []; $rc = 0;
    exec('php -l "' . $rootDir . '/' . $f . '" 2>&1', $out, $rc);
    checkRoute("Syntax check: {$f}", $rc === 0, implode(' ', $out));
}

// 2. Source Code Routing Checks
echo "\n--- 2. Source Code Routing Checks ---\n";
$saveSrc   = file_get_contents($rootDir . '/api/proposal-save.php');
$updSrc    = file_get_contents($rootDir . '/api/proposal-update.php');
$a1RevSrc  = file_get_contents($rootDir . '/admin1/review.php');
$a1ActSrc  = file_get_contents($rootDir . '/admin1/activities.php');
$a2RevSrc  = file_get_contents($rootDir . '/admin2/review.php');
$a2ActSrc  = file_get_contents($rootDir . '/admin2/activities.php');
$pvSrc     = file_get_contents($rootDir . '/faculty/proposal-view.php');

checkRoute('api/proposal-save.php routes Program Head to admin2 (no $isProgramHeadSubmitter -> admin1)', !str_contains($saveSrc, '$isProgramHeadSubmitter'));
checkRoute('api/proposal-update.php routes Program Head to admin2 (no $isProgramHeadSubmitter -> admin1)', !str_contains($updSrc, '$isProgramHeadSubmitter'));
checkRoute('admin1/review.php restricts to source=student_org only', !str_contains($a1RevSrc, "u.role='program_head'") && !str_contains($a1RevSrc, '$isProgramHeadAuthor'));
checkRoute('admin1/activities.php does not pull program_head faculty proposals', !str_contains($a1ActSrc, "role = 'program_head'") && !str_contains($a1ActSrc, "author_role'] ?? '') === 'program_head'"));
checkRoute('admin2/review.php allows reviewing Program Head faculty-source proposals', !str_contains($a2RevSrc, '!$isProgramHeadAuthor'));
checkRoute('admin2/activities.php shows Review action for Program Head faculty-source proposals', !str_contains($a2ActSrc, "author_role'] ?? '') !== 'program_head'"));
checkRoute('faculty/proposal-view.php stepper shows Events Committee Head (Ian Jade Barangan) for non-student_org', str_contains($pvSrc, 'Events Committee Head (Ian Jade Barangan)'));

// 3. Live DB Rolled-Back Simulation for All 3 Paths
echo "\n--- 3. Live DB 3-Path Visibility & Queue Simulation ---\n";
$db = getDB();
$facUser = $db->query("SELECT id, department FROM users WHERE role = 'faculty' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$phUser  = $db->query("SELECT id, department FROM users WHERE role = 'program_head' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$a1User  = $db->query("SELECT id FROM users WHERE role = 'admin1' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$a2User  = $db->query("SELECT id FROM users WHERE role = 'admin2' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$deanUser = $db->query("SELECT id FROM users WHERE role = 'dean' LIMIT 1")->fetch(PDO::FETCH_ASSOC);

if ($facUser && $phUser && $a1User && $a2User && $deanUser) {
    $facId  = (int)$facUser['id'];
    $phId   = (int)$phUser['id'];
    $a1Id   = (int)$a1User['id'];
    $a2Id   = (int)$a2User['id'];
    $deanId = (int)$deanUser['id'];

    $db->beginTransaction();
    try {
        $ins = $db->prepare("INSERT INTO activities (faculty_id, title, venue, event_date, source, status) VALUES (?, ?, 'Auditorium', '2026-12-22', ?, ?)");

        // Path 1: Student Org ('student_org', 'submitted')
        $ins->execute([$facId, '[TEST] Student Org Submitted', 'student_org', 'submitted']);
        $soId = (int)$db->lastInsertId();

        // Path 2: Faculty ('faculty', 'submitted')
        $ins->execute([$facId, '[TEST] Faculty Submitted', 'faculty', 'submitted']);
        $fId = (int)$db->lastInsertId();

        // Path 3: Program Head ('faculty', 'submitted')
        $ins->execute([$phId, '[TEST] Program Head Submitted', 'faculty', 'submitted']);
        $phActId = (int)$db->lastInsertId();

        // Path 3b: Program Head after Admin 2 endorses -> 'pending_final_approval'
        $ins->execute([$phId, '[TEST] Program Head Pending Final', 'faculty', 'pending_final_approval']);
        $phFinalId = (int)$db->lastInsertId();

        $a1PendingSql = buildAdmin1StatusWhereSql('pending', $db, 'a', 'u');
        $a2PendingSql = buildAdmin2CategoryWhereSql('pending', $a2Id, $db, 'a', 'u');
        $deanPendingSql = buildDeanCategoryWhereSql('pending', $deanId, $db, 'a');

        $inA1 = fn(int $id) => (int)$db->query("SELECT COUNT(*) FROM activities a JOIN users u ON a.faculty_id=u.id WHERE a.id={$id} AND ({$a1PendingSql})")->fetchColumn() === 1;
        $inA2 = fn(int $id) => (int)$db->query("SELECT COUNT(*) FROM activities a JOIN users u ON a.faculty_id=u.id WHERE a.id={$id} AND ({$a2PendingSql})")->fetchColumn() === 1;
        $inDean = fn(int $id) => (int)$db->query("SELECT COUNT(*) FROM activities a WHERE a.id={$id} AND ({$deanPendingSql})")->fetchColumn() === 1;

        // Verify Path 1 (Student Org)
        checkRoute('Path 1 (Student Org submitted): in Admin 1 queue', $inA1($soId) && canUserAccessActivity($soId, 'view', $a1Id, 'admin1', '') === true);
        checkRoute('Path 1 (Student Org submitted): NOT in Admin 2 queue yet', !$inA2($soId) && canUserAccessActivity($soId, 'view', $a2Id, 'admin2', '') === false);

        // Verify Path 2 (Faculty)
        checkRoute('Path 2 (Faculty submitted): NOT in Admin 1 queue', !$inA1($fId) && canUserAccessActivity($fId, 'view', $a1Id, 'admin1', '') === false);
        checkRoute('Path 2 (Faculty submitted): in Admin 2 queue', $inA2($fId) && canUserAccessActivity($fId, 'view', $a2Id, 'admin2', '') === true);

        // Verify Path 3 (Program Head)
        checkRoute('Path 3 (Program Head submitted): NOT in Admin 1 queue', !$inA1($phActId) && canUserAccessActivity($phActId, 'view', $a1Id, 'admin1', '') === false);
        checkRoute('Path 3 (Program Head submitted): in Admin 2 queue', $inA2($phActId) && canUserAccessActivity($phActId, 'view', $a2Id, 'admin2', '') === true);
        checkRoute('Path 3 (Program Head pending_final_approval): in Dean queue', $inDean($phFinalId) && canUserAccessActivity($phFinalId, 'view', $deanId, 'dean', '') === true);

        $db->rollBack();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        checkRoute('3-Path DB simulation', false, $e->getMessage());
    }
}

echo "\n========================================================================\n";
echo "  FINAL RESULT: {$passed} Passed, {$failed} Failed\n";
echo "========================================================================\n";
exit($failed > 0 ? 1 : 0);
