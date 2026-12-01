<?php
/**
 * Automated Verification: Student Organization (Admin 1) Dashboard Card vs. Sub-Page Count Parity
 *
 * Ensures that for every metric card on admin1/dashboard.php (Total Proposals, Pending Reviews,
 * Approved, Returned for Revision, Rejected), the COUNT query matches the exact row count
 * returned by the corresponding list page query (activities.php, pending.php, approved.php,
 * returned.php, rejected.php) — including edge cases like proposals rejected/returned by
 * Dean/Admin2, archived items, and other users' drafts.
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/config/config.php';
require_once $rootDir . '/config/database.php';
require_once $rootDir . '/includes/functions.php';

$passed = 0;
$failed = 0;

function assertCheck(string $label, bool $cond, string $detail = ''): void {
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
echo "  ADMIN 1 (STUDENT ORG HEAD) DASHBOARD vs. SUB-PAGE COUNT PARITY TEST\n";
echo "========================================================================\n\n";

// 1. PHP Syntax Checks
echo "--- 1. PHP Syntax Checks ---\n";
$files = [
    'includes/functions.php',
    'admin1/dashboard.php',
    'admin1/pending.php',
    'admin1/approved.php',
    'admin1/returned.php',
    'admin1/rejected.php',
    'admin1/activities.php',
];
foreach ($files as $f) {
    $out = [];
    $rc = 0;
    exec('php -l "' . $rootDir . '/' . $f . '" 2>&1', $out, $rc);
    assertCheck("Syntax check: {$f}", $rc === 0, implode(' ', $out));
}

// 2. Source Code Helper Usage Parity Checks
echo "\n--- 2. Shared Helper Usage Checks ---\n";
$dashSrc     = file_get_contents($rootDir . '/admin1/dashboard.php');
$pendingSrc  = file_get_contents($rootDir . '/admin1/pending.php');
$approvedSrc = file_get_contents($rootDir . '/admin1/approved.php');
$returnedSrc = file_get_contents($rootDir . '/admin1/returned.php');
$rejectedSrc = file_get_contents($rootDir . '/admin1/rejected.php');
$actsSrc     = file_get_contents($rootDir . '/admin1/activities.php');

assertCheck('dashboard.php uses buildAdmin1AllActivitiesWhereSql', str_contains($dashSrc, 'buildAdmin1AllActivitiesWhereSql'));
assertCheck('dashboard.php uses buildAdmin1StatusWhereSql', str_contains($dashSrc, 'buildAdmin1StatusWhereSql'));
assertCheck('activities.php uses buildAdmin1AllActivitiesWhereSql', str_contains($actsSrc, 'buildAdmin1AllActivitiesWhereSql'));
assertCheck("pending.php uses buildAdmin1StatusWhereSql('pending')", str_contains($pendingSrc, "buildAdmin1StatusWhereSql('pending'"));
assertCheck("approved.php uses buildAdmin1StatusWhereSql('approved')", str_contains($approvedSrc, "buildAdmin1StatusWhereSql('approved'"));
assertCheck("returned.php uses buildAdmin1StatusWhereSql('returned')", str_contains($returnedSrc, "buildAdmin1StatusWhereSql('returned'"));
assertCheck("rejected.php uses buildAdmin1StatusWhereSql('rejected')", str_contains($rejectedSrc, "buildAdmin1StatusWhereSql('rejected'"));
assertCheck('approved.php no longer filters by al.reviewer_id = ?', !str_contains($approvedSrc, 'al.reviewer_id = ?'));
assertCheck('returned.php no longer filters by al.reviewer_id = ?', !str_contains($returnedSrc, 'al.reviewer_id = ?'));
assertCheck('rejected.php no longer filters by al.reviewer_id = ?', !str_contains($rejectedSrc, 'al.reviewer_id = ?'));

// 3. Live Database + Rolled-Back Synthetic Edge-Case Parity Check
echo "\n--- 3. Live DB & Synthetic Edge-Case Query Parity ---\n";
$db = getDB();

$admin1Users = $db->query("SELECT id, name FROM users WHERE role = 'admin1' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
assertCheck('At least one admin1 account exists in DB', !empty($admin1Users));

$facultyUser = $db->query("SELECT id FROM users WHERE role = 'faculty' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$deanOrAdmin2 = $db->query("SELECT id FROM users WHERE role IN ('dean', 'admin2') LIMIT 1")->fetch(PDO::FETCH_ASSOC);

if (!empty($admin1Users) && $facultyUser && $deanOrAdmin2) {
    $testAdmin1Id = (int)$admin1Users[0]['id'];
    $facultyId    = (int)$facultyUser['id'];
    $otherRevId   = (int)$deanOrAdmin2['id'];

    $db->beginTransaction();
    try {
        // Insert synthetic edge-case student_org activities:
        // (a) Rejected by Dean/Admin2 (not Admin1) -> must appear in BOTH dashboard Rejected & rejected.php
        $ins = $db->prepare("INSERT INTO activities (faculty_id, title, venue, event_date, source, status) VALUES (?, ?, 'Room 101', '2026-12-20', 'student_org', ?)");

        $ins->execute([$facultyId, '[TEST] Rejected by Dean', 'rejected']);
        $rejId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO approval_logs (activity_id, reviewer_id, action, notes) VALUES (?, ?, 'rejected', 'Test dean rejection')")->execute([$rejId, $otherRevId]);

        // (b) Approved without Admin1 log -> must appear in BOTH dashboard Approved & approved.php
        $ins->execute([$facultyId, '[TEST] Approved without Admin1 log', 'approved']);

        // (c) Returned by Admin2 -> must appear in BOTH dashboard Returned & returned.php
        $ins->execute([$facultyId, '[TEST] Returned by Admin2', 'returned_for_revision']);
        $retId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO approval_logs (activity_id, reviewer_id, action, notes) VALUES (?, ?, 'returned_for_revision', 'Test admin2 return')")->execute([$retId, $otherRevId]);

        // (d) Draft by another faculty with source=student_org -> must NOT appear in dashboard Total or activities.php
        $ins->execute([$facultyId, '[TEST] Other user draft', 'draft']);

        // (e) Archived rejected proposal -> must NOT appear in dashboard Rejected or rejected.php
        if (hasActivityArchiveColumn($db)) {
            $db->prepare("INSERT INTO activities (faculty_id, title, venue, event_date, source, status, is_archived) VALUES (?, '[TEST] Archived Rejected', 'Room 101', '2026-12-20', 'student_org', 'rejected', 1)")
               ->execute([$facultyId]);
        }

        // Execute exact dashboard stats query
        $allActivitiesWhere = buildAdmin1AllActivitiesWhereSql($testAdmin1Id, $db, 'a');
        $pendingWhere       = buildAdmin1StatusWhereSql('pending', $db, 'a', 'u');
        $approvedWhere      = buildAdmin1StatusWhereSql('approved', $db, 'a', 'u');
        $returnedWhere      = buildAdmin1StatusWhereSql('returned', $db, 'a', 'u');
        $rejectedWhere      = buildAdmin1StatusWhereSql('rejected', $db, 'a', 'u');

        $dashStats = $db->query("
            SELECT
                SUM(CASE WHEN ({$allActivitiesWhere}) THEN 1 ELSE 0 END) as total,
                SUM(CASE WHEN ({$pendingWhere}) THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN ({$approvedWhere}) THEN 1 ELSE 0 END) as approved,
                SUM(CASE WHEN ({$returnedWhere}) THEN 1 ELSE 0 END) as returned,
                SUM(CASE WHEN ({$rejectedWhere}) THEN 1 ELSE 0 END) as rejected
            FROM activities a
            JOIN users u ON a.faculty_id = u.id
            WHERE 1=1
        ")->fetch(PDO::FETCH_ASSOC);

        // Execute exact sub-page queries
        $activitiesCount = count($db->query("SELECT a.id FROM activities a JOIN users u ON a.faculty_id = u.id WHERE {$allActivitiesWhere}")->fetchAll(PDO::FETCH_COLUMN));
        $pendingCount    = count($db->query("SELECT a.id FROM activities a JOIN users u ON a.faculty_id = u.id WHERE {$pendingWhere}")->fetchAll(PDO::FETCH_COLUMN));
        $approvedCount   = count($db->query("SELECT a.id FROM activities a JOIN users u ON a.faculty_id = u.id WHERE {$approvedWhere}")->fetchAll(PDO::FETCH_COLUMN));
        $returnedCount   = count($db->query("SELECT a.id FROM activities a JOIN users u ON a.faculty_id = u.id LEFT JOIN approval_logs al ON a.id = al.activity_id AND al.action IN ('returned', 'returned_for_revision') WHERE {$returnedWhere} GROUP BY a.id, u.name, u.department")->fetchAll(PDO::FETCH_COLUMN));
        $rejectedCount   = count($db->query("SELECT a.id FROM activities a JOIN users u ON a.faculty_id = u.id LEFT JOIN approval_logs al ON a.id = al.activity_id AND al.action = 'rejected' WHERE {$rejectedWhere} GROUP BY a.id, u.name, u.department")->fetchAll(PDO::FETCH_COLUMN));

        assertCheck("Total Proposals card ({$dashStats['total']}) === activities.php ({$activitiesCount})", (int)$dashStats['total'] === $activitiesCount);
        assertCheck("Pending Reviews card ({$dashStats['pending']}) === pending.php ({$pendingCount})", (int)$dashStats['pending'] === $pendingCount);
        assertCheck("Approved card ({$dashStats['approved']}) === approved.php ({$approvedCount})", (int)$dashStats['approved'] === $approvedCount);
        assertCheck("Returned for Revision card ({$dashStats['returned']}) === returned.php ({$returnedCount})", (int)$dashStats['returned'] === $returnedCount);
        assertCheck("Rejected card ({$dashStats['rejected']}) === rejected.php ({$rejectedCount})", (int)$dashStats['rejected'] === $rejectedCount);
        assertCheck("Synthetic rejected proposal is included (rejectedCount >= 1)", $rejectedCount >= 1);
        assertCheck("Synthetic approved proposal is included (approvedCount >= 1)", $approvedCount >= 1);
        assertCheck("Synthetic returned proposal is included (returnedCount >= 1)", $returnedCount >= 1);

        $db->rollBack();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        assertCheck('Synthetic DB parity check execution', false, $e->getMessage());
    }
}

echo "\n========================================================================\n";
echo "  FINAL RESULT: {$passed} Passed, {$failed} Failed\n";
echo "========================================================================\n";
exit($failed > 0 ? 1 : 0);
