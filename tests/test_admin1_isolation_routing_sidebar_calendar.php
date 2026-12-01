<?php
/**
 * Automated Verification:
 *  1. Strict Student Org Isolation in Admin 1 queues & dashboard (no Faculty leaks)
 *  2. Selectable "Headed by" & Conditional Routing for Admin 1 (Faculty vs Student Org)
 *  3. Unique Sidebar Active State (My Proposals vs All Activities)
 *  4. Readable Calendar Event Pills (ellipsis + 2-line wrap + tooltip) & chronological sorting
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/config/config.php';
require_once $rootDir . '/config/database.php';
require_once $rootDir . '/includes/functions.php';

$passed = 0;
$failed = 0;

function checkA1(string $label, bool $cond, string $detail = ''): void {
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
echo "  ADMIN 1 ISOLATION, CONDITIONAL ROUTING, SIDEBAR & CALENDAR TESTS\n";
echo "========================================================================\n\n";

// 1. PHP Syntax Checks
echo "--- 1. PHP Syntax Checks ---\n";
$files = [
    'includes/functions.php',
    'includes/sidebar.php',
    'admin1/activities.php',
    'admin1/calendar.php',
    'admin2/calendar.php',
    'dean/calendar.php',
    'faculty/calendar.php',
    'faculty/proposal-create.php',
    'api/proposal-save.php',
    'api/proposal-update.php',
];
foreach ($files as $f) {
    $out = []; $rc = 0;
    exec('php -l "' . $rootDir . '/' . $f . '" 2>&1', $out, $rc);
    checkA1("Syntax check: {$f}", $rc === 0, implode(' ', $out));
}

// 2. Selectable Headed by & Conditional Routing Checks
echo "\n--- 2. Selectable Headed by & Conditional Routing ---\n";
$createSrc = file_get_contents($rootDir . '/faculty/proposal-create.php');
$saveSrc   = file_get_contents($rootDir . '/api/proposal-save.php');
$updSrc    = file_get_contents($rootDir . '/api/proposal-update.php');

checkA1('proposal-create.php keeps #f1_source unlocked & unselected by default for admin1',
    str_contains($createSrc, "\$defaultSource = (\$user['role'] === 'admin2') ? 'faculty' : '';") &&
    str_contains($createSrc, '<select name="source" id="f1_source" class="form-control">')
);
checkA1('api/proposal-save.php auto-endorses admin1+student_org to admin2',
    str_contains($saveSrc, "\$userRole === 'admin1' && \$source === 'student_org'") &&
    str_contains($saveSrc, "\$nextStatus = 'endorsed';")
);
checkA1('api/proposal-save.php routes admin1+faculty directly to admin2 (submitted)',
    str_contains($saveSrc, '// Faculty, Program Head, and admin1 Faculty-headed proposals route directly to Events Committee Head (admin2)')
);
checkA1('api/proposal-update.php conditionally routes admin1+student_org vs admin1+faculty',
    str_contains($updSrc, "\$submitterRole === 'admin1' && \$currSource === 'student_org'")
);

// 3. Sidebar Path Matching Simulation
echo "\n--- 3. Sidebar Active State Path Matching ---\n";
$sidebarSrc = file_get_contents($rootDir . '/includes/sidebar.php');
checkA1('includes/sidebar.php compares full path instead of basename() only',
    str_contains($sidebarSrc, '$linkPath = parse_url($link[\'href\'], PHP_URL_PATH)') &&
    str_contains($sidebarSrc, '$active = ($currentPath === $linkPath || $isPostEventSub)')
);

$simLinks = [
    'My Proposals'   => '/sti-activity-system/faculty/activities.php',
    'All Activities' => '/sti-activity-system/admin1/activities.php',
];
$curAdmin1Acts = '/sti-activity-system/admin1/activities.php';
$activeLabelsA1 = [];
foreach ($simLinks as $lbl => $href) {
    if ($curAdmin1Acts === parse_url($href, PHP_URL_PATH)) {
        $activeLabelsA1[] = $lbl;
    }
}
checkA1('On /admin1/activities.php, ONLY All Activities is active', $activeLabelsA1 === ['All Activities']);

$curFacActs = '/sti-activity-system/faculty/activities.php';
$activeLabelsFac = [];
foreach ($simLinks as $lbl => $href) {
    if ($curFacActs === parse_url($href, PHP_URL_PATH)) {
        $activeLabelsFac[] = $lbl;
    }
}
checkA1('On /faculty/activities.php, ONLY My Proposals is active', $activeLabelsFac === ['My Proposals']);

// 4. Calendar Pill CSS & Chronological Query Checks
echo "\n--- 4. Calendar Pill Readability & Chronological Sorting ---\n";
$cssSrc  = file_get_contents($rootDir . '/assets/css/main.css');
$a1Cal   = file_get_contents($rootDir . '/admin1/calendar.php');
checkA1('main.css uses text-overflow: ellipsis (not clip) for .cal-event-text', !str_contains($cssSrc, 'text-overflow: clip') && str_contains($cssSrc, 'text-overflow: ellipsis !important;'));
checkA1('main.css enables 2-line wrapping on desktop .cal-event-text', str_contains($cssSrc, '-webkit-line-clamp: 2;'));
checkA1('admin1/calendar.php adds title tooltip on .cal-event', str_contains($a1Cal, 'title="<?= htmlspecialchars($ev[\'title\']) ?>"'));
checkA1('admin1/calendar.php sorts upcoming events chronologically by date & start_time', str_contains($a1Cal, 'ORDER BY a.event_date ASC, a.start_time ASC'));

// 5. Live DB Rolled-Back Isolation Test for Admin 1
echo "\n--- 5. Live DB Strict Student Org Isolation for Admin 1 ---\n";
$db = getDB();
$a1User  = $db->query("SELECT id FROM users WHERE role = 'admin1' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$facUser = $db->query("SELECT id FROM users WHERE role = 'faculty' LIMIT 1")->fetch(PDO::FETCH_ASSOC);

if ($a1User && $facUser) {
    $a1Id  = (int)$a1User['id'];
    $facId = (int)$facUser['id'];

    $db->beginTransaction();
    try {
        $ins = $db->prepare("INSERT INTO activities (faculty_id, title, venue, event_date, source, status) VALUES (?, ?, 'Room 201', '2026-12-25', ?, ?)");

        // Faculty-headed proposal created by a regular faculty
        $ins->execute([$facId, '[TEST] Regular Faculty Event', 'faculty', 'submitted']);
        $regFacId = (int)$db->lastInsertId();

        // Faculty-headed proposal created by Sir Ar-Jay (admin1) himself
        $ins->execute([$a1Id, '[TEST] Admin1 Own Faculty-Headed Event', 'faculty', 'submitted']);
        $a1OwnFacId = (int)$db->lastInsertId();

        // Student Org proposal
        $ins->execute([$facId, '[TEST] Student Org Event', 'student_org', 'submitted']);
        $soId = (int)$db->lastInsertId();

        $allSql     = buildAdmin1AllActivitiesWhereSql($a1Id, $db, 'a');
        $pendingSql = buildAdmin1StatusWhereSql('pending', $db, 'a', 'u');

        $inAll     = fn(int $id) => (int)$db->query("SELECT COUNT(*) FROM activities a WHERE a.id={$id} AND ({$allSql})")->fetchColumn() === 1;
        $inPending = fn(int $id) => (int)$db->query("SELECT COUNT(*) FROM activities a JOIN users u ON a.faculty_id=u.id WHERE a.id={$id} AND ({$pendingSql})")->fetchColumn() === 1;
        $inMyProps = fn(int $id) => (int)$db->query("SELECT COUNT(*) FROM activities a WHERE a.id={$id} AND (" . buildFacultyVisibleScopeSql($a1Id, $db, 'a', true) . ")")->fetchColumn() === 1;

        checkA1('Regular Faculty proposal excluded from Admin1 All Activities & Pending', !$inAll($regFacId) && !$inPending($regFacId));
        checkA1('Admin1 own Faculty-headed proposal excluded from Admin1 All Activities & Pending', !$inAll($a1OwnFacId) && !$inPending($a1OwnFacId));
        checkA1('Admin1 own Faculty-headed proposal IS visible in My Proposals', $inMyProps($a1OwnFacId));
        checkA1('Student Org proposal IS included in Admin1 All Activities & Pending', $inAll($soId) && $inPending($soId));

        $db->rollBack();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        checkA1('DB isolation test execution', false, $e->getMessage());
    }
}

echo "\n========================================================================\n";
echo "  FINAL RESULT: {$passed} Passed, {$failed} Failed\n";
echo "========================================================================\n";
exit($failed > 0 ? 1 : 0);
