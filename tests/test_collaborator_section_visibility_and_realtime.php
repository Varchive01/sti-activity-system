<?php
/**
 * Automated Verification: Proposal Collaborators & Contribution History Visibility + Real-Time Timestamps
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/config/config.php';
require_once $rootDir . '/config/database.php';
require_once $rootDir . '/includes/functions.php';

$passed = 0;
$failed = 0;

function checkCollab(string $label, bool $cond, string $detail = ''): void {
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
echo "  COLLABORATOR SECTION VISIBILITY & REAL-TIME TIMESTAMP VERIFICATION\n";
echo "========================================================================\n\n";

// 1. PHP Syntax Checks
foreach (['faculty/proposal-view.php', 'api/collaborators.php'] as $f) {
    $out = []; $rc = 0;
    exec('php -l "' . $rootDir . '/' . $f . '" 2>&1', $out, $rc);
    checkCollab("PHP syntax: {$f}", $rc === 0, implode(' ', $out));
}

// 2. Markup & Script Checks
$pvSrc  = file_get_contents($rootDir . '/faculty/proposal-view.php');
$apiSrc = file_get_contents($rootDir . '/api/collaborators.php');

checkCollab('proposal-view.php gates card on $hasAddedContributors', str_contains($pvSrc, '$hasAddedContributors') && str_contains($pvSrc, '<?php if ($hasAddedContributors): ?>'));
checkCollab('proposal-view.php renders data-timestamp and .contrib-rel-time', str_contains($pvSrc, 'data-timestamp=') && str_contains($pvSrc, 'contrib-rel-time'));
checkCollab('proposal-view.php includes real-time refreshContribRelativeTimes & pollContribHistory', str_contains($pvSrc, 'refreshContribRelativeTimes') && str_contains($pvSrc, 'pollContribHistory') && str_contains($pvSrc, 'api/collaborators.php'));
checkCollab('api/collaborators.php returns formatted_time, iso_time, action_label, role_display', str_contains($apiSrc, "'formatted_time'") && str_contains($apiSrc, "'iso_time'") && str_contains($apiSrc, "'action_label'") && str_contains($apiSrc, "'role_display'"));

// 3. DB Rolled-Back Visibility Simulation
$db = getDB();
$users = $db->query("SELECT id FROM users WHERE role IN ('faculty', 'program_head') LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
if (count($users) >= 2) {
    $ownerId  = (int)$users[0];
    $collabId = (int)$users[1];

    $db->beginTransaction();
    try {
        $db->prepare("INSERT INTO activities (faculty_id, title, venue, event_date, source, status) VALUES (?, '[TEST] Collab Visibility', 'Room 101', '2026-12-20', 'faculty', 'approved')")->execute([$ownerId]);
        $aid = (int)$db->lastInsertId();

        // Case A: Owner only (no added contributors)
        $collabsA = getProposalCollaborators($aid, $db);
        $hasAddedA = !empty(array_filter($collabsA, static fn($c) => empty($c['is_owner']) && (($c['role'] ?? '') !== 'owner')));
        checkCollab('Owner-only proposal has 1 entry (owner) and $hasAddedContributors === false', count($collabsA) === 1 && $hasAddedA === false);

        // Case B: Add an active contributor
        $db->prepare("INSERT INTO proposal_collaborators (activity_id, user_id, role, added_by, status) VALUES (?, ?, 'contributor', ?, 'active')")->execute([$aid, $collabId, $ownerId]);
        $collabsB = getProposalCollaborators($aid, $db);
        $hasAddedB = !empty(array_filter($collabsB, static fn($c) => empty($c['is_owner']) && (($c['role'] ?? '') !== 'owner')));
        checkCollab('Proposal with added contributor has 2 entries and $hasAddedContributors === true', count($collabsB) === 2 && $hasAddedB === true);

        $db->rollBack();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        checkCollab('DB visibility simulation', false, $e->getMessage());
    }
}

echo "\n========================================================================\n";
echo "  FINAL RESULT: {$passed} Passed, {$failed} Failed\n";
echo "========================================================================\n";
exit($failed > 0 ? 1 : 0);
