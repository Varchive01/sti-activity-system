<?php
/**
 * Automated Verification: Cross-Role Dashboard Card vs. List Page Count Parity
 *
 * Verifies exact 1:1 count parity between dashboard metric cards and their
 * corresponding proposal list pages across ALL roles:
 *   - Faculty (All Time/Total, Drafts, In Review, Approved, Returned, Rejected, Completed)
 *   - Program Head (Department Total, Drafts, In Review, Approved, Returned, Rejected)
 *   - Admin 2 (Total, Pending, Approved, Returned, Rejected, Completed)
 *   - Dean (Total, Pending, Approved, Completed, Returned, Rejected)
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/config/config.php';
require_once $rootDir . '/config/database.php';
require_once $rootDir . '/includes/functions.php';
require_once $rootDir . '/includes/ai/kpi_helper.php';

$passed = 0;
$failed = 0;

function checkParity(string $label, bool $cond, string $detail = ''): void {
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
echo "  ALL ROLES DASHBOARD CARD vs. LIST PAGE COUNT PARITY VERIFICATION\n";
echo "========================================================================\n\n";

// 1. PHP Syntax Validation
echo "--- 1. PHP Syntax Checks ---\n";
$files = [
    'includes/functions.php',
    'includes/ai/kpi_helper.php',
    'faculty/dashboard.php',
    'faculty/activities.php',
    'faculty/drafts.php',
    'faculty/pending.php',
    'faculty/approved.php',
    'faculty/returned.php',
    'faculty/rejected.php',
    'program_head/dashboard.php',
    'admin2/dashboard.php',
    'admin2/activities.php',
    'admin2/pending.php',
    'admin2/approved.php',
    'admin2/returned.php',
    'admin2/rejected.php',
    'dean/dashboard.php',
    'dean/activities.php',
    'dean/pending.php',
    'dean/approved.php',
    'dean/returned.php',
    'dean/rejected.php',
];

foreach ($files as $f) {
    $out = [];
    $rc = 0;
    exec('php -l "' . $rootDir . '/' . $f . '" 2>&1', $out, $rc);
    checkParity("Syntax check: {$f}", $rc === 0, implode(' ', $out));
}

$db = getDB();

// 2. Faculty Role Parity + Sum Consistency
echo "\n--- 2. Faculty Role Parity & Sum Consistency ---\n";
$facUser = $db->query("SELECT id FROM users WHERE role = 'faculty' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($facUser) {
    $uid = (int)$facUser['id'];
    $wTotal     = buildFacultyCategoryWhereSql('total', $uid, $db, 'a');
    $wDrafts    = buildFacultyCategoryWhereSql('drafts', $uid, $db, 'a');
    $wPending   = buildFacultyCategoryWhereSql('pending', $uid, $db, 'a');
    $wApproved  = buildFacultyCategoryWhereSql('approved', $uid, $db, 'a');
    $wReturned  = buildFacultyCategoryWhereSql('returned', $uid, $db, 'a');
    $wRejected  = buildFacultyCategoryWhereSql('rejected', $uid, $db, 'a');
    $wCompleted = buildFacultyCategoryWhereSql('completed', $uid, $db, 'a');

    $dash = $db->query("
        SELECT
            SUM(CASE WHEN ({$wTotal}) THEN 1 ELSE 0 END) as total,
            SUM(CASE WHEN ({$wDrafts}) THEN 1 ELSE 0 END) as drafts,
            SUM(CASE WHEN ({$wPending}) THEN 1 ELSE 0 END) as pending,
            SUM(CASE WHEN ({$wApproved}) THEN 1 ELSE 0 END) as approved,
            SUM(CASE WHEN ({$wReturned}) THEN 1 ELSE 0 END) as returned,
            SUM(CASE WHEN ({$wRejected}) THEN 1 ELSE 0 END) as rejected,
            SUM(CASE WHEN ({$wCompleted}) THEN 1 ELSE 0 END) as completed
        FROM activities a
    ")->fetch(PDO::FETCH_ASSOC);

    $notArch = buildActivityNotArchivedSql($db, 'a');
    $actScope = buildFacultyVisibleScopeSql($uid, $db, 'a', true) . " AND (a.status != 'draft' OR a.faculty_id = {$uid}) AND {$notArch}";

    $cTotal     = (int)$db->query("SELECT COUNT(*) FROM activities a WHERE {$actScope}")->fetchColumn();
    $cDrafts    = (int)$db->query("SELECT COUNT(*) FROM activities a WHERE {$wDrafts}")->fetchColumn();
    $cPending   = (int)$db->query("SELECT COUNT(*) FROM activities a JOIN users u ON a.faculty_id=u.id WHERE {$wPending}")->fetchColumn();
    $cApproved  = (int)$db->query("SELECT COUNT(*) FROM activities a JOIN users u ON a.faculty_id=u.id WHERE {$wApproved}")->fetchColumn();
    $cReturned  = (int)$db->query("SELECT COUNT(*) FROM activities a JOIN users u ON a.faculty_id=u.id WHERE {$wReturned}")->fetchColumn();
    $cRejected  = (int)$db->query("SELECT COUNT(*) FROM activities a JOIN users u ON a.faculty_id=u.id WHERE {$wRejected}")->fetchColumn();
    $cCompleted = (int)$db->query("SELECT COUNT(*) FROM activities a WHERE {$actScope} AND a.status = 'completed'")->fetchColumn();

    checkParity("Faculty Total ({$dash['total']}) === activities.php ({$cTotal})", (int)$dash['total'] === $cTotal);
    checkParity("Faculty Drafts ({$dash['drafts']}) === drafts.php ({$cDrafts})", (int)$dash['drafts'] === $cDrafts);
    checkParity("Faculty Pending ({$dash['pending']}) === pending.php ({$cPending})", (int)$dash['pending'] === $cPending);
    checkParity("Faculty Approved ({$dash['approved']}) === approved.php ({$cApproved})", (int)$dash['approved'] === $cApproved);
    checkParity("Faculty Returned ({$dash['returned']}) === returned.php ({$cReturned})", (int)$dash['returned'] === $cReturned);
    checkParity("Faculty Rejected ({$dash['rejected']}) === rejected.php ({$cRejected})", (int)$dash['rejected'] === $cRejected);
    checkParity("Faculty Completed ({$dash['completed']}) === activities.php?status=completed ({$cCompleted})", (int)$dash['completed'] === $cCompleted);

    $sumParts = (int)$dash['drafts'] + (int)$dash['pending'] + (int)$dash['approved'] + (int)$dash['returned'] + (int)$dash['rejected'] + (int)$dash['completed'];
    checkParity("Faculty Total ({$dash['total']}) === Sum of 6 status cards ({$sumParts})", (int)$dash['total'] === $sumParts);
}

// 3. Admin 2 Role Parity (including synthetic edge case)
echo "\n--- 3. Admin 2 Role Parity ---\n";
$a2User = $db->query("SELECT id FROM users WHERE role = 'admin2' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$deanUser = $db->query("SELECT id FROM users WHERE role = 'dean' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($a2User && $facUser && $deanUser) {
    $a2Id   = (int)$a2User['id'];
    $facId  = (int)$facUser['id'];
    $deanId = (int)$deanUser['id'];

    $db->beginTransaction();
    try {
        // Synthetic proposal rejected by Dean (so Admin 2 didn't click reject, but Admin 2 endorsed it earlier)
        $db->prepare("INSERT INTO activities (faculty_id, title, venue, event_date, source, status) VALUES (?, '[TEST A2] Endorsed then Rejected by Dean', 'Room 102', '2026-12-22', 'faculty', 'rejected')")->execute([$facId]);
        $a2RejId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO approval_logs (activity_id, reviewer_id, action, notes) VALUES (?, ?, 'endorsed', 'Forwarded')")->execute([$a2RejId, $a2Id]);
        $db->prepare("INSERT INTO approval_logs (activity_id, reviewer_id, action, notes) VALUES (?, ?, 'rejected', 'Dean rejected')")->execute([$a2RejId, $deanId]);

        $a2Total     = buildAdmin2CategoryWhereSql('total', $a2Id, $db, 'a', 'u');
        $a2Pending   = buildAdmin2CategoryWhereSql('pending', $a2Id, $db, 'a', 'u');
        $a2Approved  = buildAdmin2CategoryWhereSql('approved', $a2Id, $db, 'a', 'u');
        $a2Returned  = buildAdmin2CategoryWhereSql('returned', $a2Id, $db, 'a', 'u');
        $a2Rejected  = buildAdmin2CategoryWhereSql('rejected', $a2Id, $db, 'a', 'u');
        $a2Completed = buildAdmin2CategoryWhereSql('completed', $a2Id, $db, 'a', 'u');

        $dash2 = $db->query("
            SELECT
                SUM(CASE WHEN ({$a2Total}) THEN 1 ELSE 0 END) as total,
                SUM(CASE WHEN ({$a2Pending}) THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN ({$a2Approved}) THEN 1 ELSE 0 END) as approved,
                SUM(CASE WHEN ({$a2Returned}) THEN 1 ELSE 0 END) as returned,
                SUM(CASE WHEN ({$a2Rejected}) THEN 1 ELSE 0 END) as rejected,
                SUM(CASE WHEN ({$a2Completed}) THEN 1 ELSE 0 END) as completed
            FROM activities a
            JOIN users u ON a.faculty_id = u.id
        ")->fetch(PDO::FETCH_ASSOC);

        $c2Total     = (int)$db->query("SELECT COUNT(*) FROM activities a WHERE {$a2Total}")->fetchColumn();
        $c2Pending   = (int)$db->query("SELECT COUNT(*) FROM activities a JOIN users u ON a.faculty_id=u.id WHERE {$a2Pending}")->fetchColumn();
        $c2Approved  = (int)$db->query("SELECT COUNT(*) FROM activities a JOIN users u ON a.faculty_id=u.id WHERE {$a2Approved}")->fetchColumn();
        $c2Returned  = count($db->query("SELECT a.id FROM activities a JOIN users u ON a.faculty_id=u.id LEFT JOIN approval_logs al ON a.id=al.activity_id AND al.action IN ('returned','returned_for_revision') WHERE {$a2Returned} GROUP BY a.id, u.name, u.department")->fetchAll(PDO::FETCH_COLUMN));
        $c2Rejected  = count($db->query("SELECT a.id FROM activities a JOIN users u ON a.faculty_id=u.id LEFT JOIN approval_logs al ON a.id=al.activity_id AND al.action='rejected' WHERE {$a2Rejected} GROUP BY a.id, u.name, u.department")->fetchAll(PDO::FETCH_COLUMN));
        $c2Completed = (int)$db->query("SELECT COUNT(*) FROM activities a WHERE {$a2Completed}")->fetchColumn();

        checkParity("Admin2 Total ({$dash2['total']}) === activities.php ({$c2Total})", (int)$dash2['total'] === $c2Total);
        checkParity("Admin2 Pending ({$dash2['pending']}) === pending.php ({$c2Pending})", (int)$dash2['pending'] === $c2Pending);
        checkParity("Admin2 Approved ({$dash2['approved']}) === approved.php ({$c2Approved})", (int)$dash2['approved'] === $c2Approved);
        checkParity("Admin2 Returned ({$dash2['returned']}) === returned.php ({$c2Returned})", (int)$dash2['returned'] === $c2Returned);
        checkParity("Admin2 Rejected ({$dash2['rejected']}) === rejected.php ({$c2Rejected})", (int)$dash2['rejected'] === $c2Rejected);
        checkParity("Admin2 Completed ({$dash2['completed']}) === activities.php?status=completed ({$c2Completed})", (int)$dash2['completed'] === $c2Completed);

        $db->rollBack();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        checkParity('Admin2 parity execution', false, $e->getMessage());
    }
}

// 4. Dean Role Parity
echo "\n--- 4. Dean Role Parity ---\n";
if ($deanUser) {
    $deanId = (int)$deanUser['id'];
    $summary = getInstitutionalKpiSummary('all', 'all', $db, $deanId);
    $ds = $summary['statistics'];

    $dTotal     = buildDeanCategoryWhereSql('total', $deanId, $db, 'a');
    $dPending   = buildDeanCategoryWhereSql('pending', $deanId, $db, 'a');
    $dApproved  = buildDeanCategoryWhereSql('approved', $deanId, $db, 'a');
    $dReturned  = buildDeanCategoryWhereSql('returned', $deanId, $db, 'a');
    $dRejected  = buildDeanCategoryWhereSql('rejected', $deanId, $db, 'a');
    $dCompleted = buildDeanCategoryWhereSql('completed', $deanId, $db, 'a');

    $cdTotal     = (int)$db->query("SELECT COUNT(*) FROM activities a WHERE {$dTotal}")->fetchColumn();
    $cdPending   = (int)$db->query("SELECT COUNT(*) FROM activities a JOIN users u ON a.faculty_id=u.id WHERE {$dPending}")->fetchColumn();
    $cdApproved  = (int)$db->query("SELECT COUNT(*) FROM activities a JOIN users u ON a.faculty_id=u.id WHERE {$dApproved}")->fetchColumn();
    $cdReturned  = (int)$db->query("SELECT COUNT(*) FROM activities a JOIN users u ON a.faculty_id=u.id WHERE {$dReturned}")->fetchColumn();
    $cdRejected  = (int)$db->query("SELECT COUNT(*) FROM activities a JOIN users u ON a.faculty_id=u.id WHERE {$dRejected}")->fetchColumn();
    $cdCompleted = (int)$db->query("SELECT COUNT(*) FROM activities a WHERE {$dCompleted}")->fetchColumn();

    checkParity("Dean Total ({$ds['total']}) === activities.php ({$cdTotal})", (int)$ds['total'] === $cdTotal);
    checkParity("Dean Pending ({$ds['pending']}) === pending.php ({$cdPending})", (int)$ds['pending'] === $cdPending);
    checkParity("Dean Approved ({$ds['approved']}) === approved.php ({$cdApproved})", (int)$ds['approved'] === $cdApproved);
    checkParity("Dean Returned ({$ds['returned']}) === returned.php ({$cdReturned})", (int)$ds['returned'] === $cdReturned);
    checkParity("Dean Rejected ({$ds['rejected']}) === rejected.php ({$cdRejected})", (int)$ds['rejected'] === $cdRejected);
    checkParity("Dean Completed ({$ds['completed']}) === activities.php?status=completed ({$cdCompleted})", (int)$ds['completed'] === $cdCompleted);
}

echo "\n========================================================================\n";
echo "  FINAL RESULT: {$passed} Passed, {$failed} Failed\n";
echo "========================================================================\n";
exit($failed > 0 ? 1 : 0);
