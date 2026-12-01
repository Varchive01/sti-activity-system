<?php
/**
 * Automated Verification: Campus-Wide Calendar Read-Only Access & Security Parity
 *
 * Ensures:
 *  1. Any authenticated user (faculty, program_head, admin1, admin2, dean) can VIEW
 *     Approved, Ongoing, and Completed events regardless of department/creator/source.
 *  2. MODIFY access remains strictly blocked for non-authorized users on those events.
 *  3. Restricted statuses (draft, submitted, under_review, pending_final_approval,
 *     returned_for_revision, rejected) remain strictly protected.
 *  4. Calendar links pass &from=calendar and view pages return cleanly to the calendar.
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/config/config.php';
require_once $rootDir . '/config/database.php';
require_once $rootDir . '/includes/functions.php';

$passed = 0;
$failed = 0;

function checkCal(string $label, bool $cond, string $detail = ''): void {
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
echo "  CAMPUS-WIDE CALENDAR READ-ONLY ACCESS & SECURITY PARITY TEST\n";
echo "========================================================================\n\n";

// 1. PHP Syntax Checks
echo "--- 1. PHP Syntax Checks ---\n";
$files = [
    'includes/functions.php',
    'faculty/calendar.php',
    'admin1/calendar.php',
    'admin2/calendar.php',
    'dean/calendar.php',
    'faculty/proposal-view.php',
    'faculty/view-activity.php',
    'admin1/view-activity.php',
    'admin2/view-activity.php',
    'dean/view-activity.php',
];
foreach ($files as $f) {
    $out = []; $rc = 0;
    exec('php -l "' . $rootDir . '/' . $f . '" 2>&1', $out, $rc);
    checkCal("Syntax check: {$f}", $rc === 0, implode(' ', $out));
}

// 2. Back-Navigation & Calendar Link Checks
echo "\n--- 2. Calendar & Back-Navigation Link Checks ---\n";
foreach (['faculty/calendar.php', 'admin1/calendar.php', 'admin2/calendar.php', 'dean/calendar.php'] as $cf) {
    $src = file_get_contents($rootDir . '/' . $cf);
    checkCal("{$cf} appends &from=calendar to view links", str_contains($src, '&from=calendar'));
}
foreach (['faculty/proposal-view.php', 'faculty/view-activity.php', 'admin1/view-activity.php', 'admin2/view-activity.php', 'dean/view-activity.php'] as $vf) {
    $src = file_get_contents($rootDir . '/' . $vf);
    checkCal("{$vf} supports returning to calendar via from=calendar", str_contains($src, "from") && str_contains($src, "calendar.php"));
}

// 3. Live DB Rolled-Back Access Control Matrix
echo "\n--- 3. Access Control Matrix (Rolled-Back Transaction) ---\n";
$db = getDB();

$itFac   = $db->query("SELECT id, department FROM users WHERE role = 'faculty' AND department LIKE '%IT%' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$gePh    = $db->query("SELECT id, department FROM users WHERE role = 'program_head' AND department NOT LIKE '%IT%' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$otherFac = $db->query("SELECT id, department FROM users WHERE role = 'faculty' AND id != " . (int)($itFac['id'] ?? 0) . " LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$admin1  = $db->query("SELECT id, department FROM users WHERE role = 'admin1' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$admin2  = $db->query("SELECT id, department FROM users WHERE role = 'admin2' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$dean    = $db->query("SELECT id, department FROM users WHERE role = 'dean' LIMIT 1")->fetch(PDO::FETCH_ASSOC);

if ($itFac && $gePh && $otherFac && $admin1 && $admin2 && $dean) {
    $creatorId  = (int)$itFac['id'];
    $gePhId     = (int)$gePh['id'];
    $gePhDept   = (string)$gePh['department'];
    $otherFacId = (int)$otherFac['id'];
    $otherDept  = (string)$otherFac['department'];
    $admin1Id   = (int)$admin1['id'];
    $admin2Id   = (int)$admin2['id'];
    $deanId     = (int)$dean['id'];

    $db->beginTransaction();
    try {
        $ins = $db->prepare("INSERT INTO activities (faculty_id, title, venue, event_date, source, status) VALUES (?, ?, 'Auditorium', '2026-12-15', 'faculty', ?)");

        // Public calendar statuses
        foreach (['approved', 'ongoing', 'completed'] as $pubStatus) {
            $ins->execute([$creatorId, "[TEST] {$pubStatus} IT Event", $pubStatus]);
            $aid = (int)$db->lastInsertId();

            checkCal("{$pubStatus}: cross-dept Program Head CAN view", canUserAccessActivity($aid, 'view', $gePhId, 'program_head', $gePhDept) === true);
            checkCal("{$pubStatus}: cross-dept Program Head CANNOT modify", canUserAccessActivity($aid, 'modify', $gePhId, 'program_head', $gePhDept) === false);

            checkCal("{$pubStatus}: unrelated Faculty CAN view", canUserAccessActivity($aid, 'view', $otherFacId, 'faculty', $otherDept) === true);
            checkCal("{$pubStatus}: unrelated Faculty CANNOT modify", canUserAccessActivity($aid, 'modify', $otherFacId, 'faculty', $otherDept) === false);

            checkCal("{$pubStatus}: Admin 1 CAN view faculty-source event", canUserAccessActivity($aid, 'view', $admin1Id, 'admin1', '') === true);
            checkCal("{$pubStatus}: Admin 1 CANNOT modify faculty-source event", canUserAccessActivity($aid, 'modify', $admin1Id, 'admin1', '') === false);

            checkCal("{$pubStatus}: Admin 2 CAN view", canUserAccessActivity($aid, 'view', $admin2Id, 'admin2', '') === true);
            checkCal("{$pubStatus}: Dean CAN view", canUserAccessActivity($aid, 'view', $deanId, 'dean', '') === true);
        }

        // Restricted statuses
        foreach (['draft', 'submitted', 'under_review', 'pending_final_approval', 'returned_for_revision', 'rejected'] as $privStatus) {
            $ins->execute([$creatorId, "[TEST] {$privStatus} IT Event", $privStatus]);
            $aid = (int)$db->lastInsertId();

            checkCal("{$privStatus}: creator CAN view", canUserAccessActivity($aid, 'view', $creatorId, 'faculty', (string)$itFac['department']) === true);
            checkCal("{$privStatus}: unrelated Faculty CANNOT view", canUserAccessActivity($aid, 'view', $otherFacId, 'faculty', $otherDept) === false);
            checkCal("{$privStatus}: cross-dept Program Head CANNOT view", canUserAccessActivity($aid, 'view', $gePhId, 'program_head', $gePhDept) === false);
            checkCal("{$privStatus}: Admin 1 CANNOT view faculty-source {$privStatus}", canUserAccessActivity($aid, 'view', $admin1Id, 'admin1', '') === false);
        }

        $db->rollBack();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        checkCal('Access control matrix execution', false, $e->getMessage());
    }
} else {
    checkCal('Required test user roles exist in DB', false);
}

echo "\n========================================================================\n";
echo "  FINAL RESULT: {$passed} Passed, {$failed} Failed\n";
echo "========================================================================\n";
exit($failed > 0 ? 1 : 0);
