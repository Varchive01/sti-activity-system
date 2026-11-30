<?php
/**
 * Test: Unified Campus Activity Calendar Verification
 */

$rootDir = dirname(__DIR__);
$calendarFiles = [
    'faculty/calendar.php',
    'admin1/calendar.php',
    'admin2/calendar.php',
    'dean/calendar.php'
];

echo "=================================================================\n";
echo " STI-ARMES Unified Calendar & Status Parity Audit\n";
echo "=================================================================\n\n";

function assertCheck($cond, $desc) {
    if ($cond) {
        echo " [PASS] $desc\n";
    } else {
        echo " [FAIL] $desc\n";
        exit(1);
    }
}

foreach ($calendarFiles as $file) {
    $content = file_get_contents("$rootDir/$file");

    // 1. Verify NO "+ New Proposal" in calendar header or page
    assertCheck(strpos($content, '+ New Proposal') === false, "$file has NO '+ New Proposal' button");

    // 2. Verify Unified SQL query filters ONLY approved, ongoing, completed
    assertCheck(strpos($content, "a.status IN ('approved', 'ongoing', 'completed')") !== false, "$file uses unified query filtering only approved, ongoing, completed");

    // 3. Verify Draft, Under Review, Subject for Final Approval, and Returned for Revision are REMOVED from legend
    assertCheck(strpos($content, "'Draft'") === false, "$file does not have 'Draft' in legend");
    assertCheck(strpos($content, "'Under Review'") === false, "$file does not have 'Under Review' in legend");
    assertCheck(strpos($content, "'Subject for Final Approval'") === false, "$file does not have 'Subject for Final Approval' in legend");
    assertCheck(strpos($content, "'Returned for Revision'") === false, "$file does not have 'Returned for Revision' in legend");

    // 4. Verify Legend contains Approved, Ongoing, Completed
    assertCheck(strpos($content, "'Approved'  => ['color' => '#15803D'") !== false, "$file has Approved (Green) in legend");
    assertCheck(strpos($content, "'Ongoing'   => ['color' => '#0284C7'") !== false, "$file has Ongoing (Blue) in legend");
    assertCheck(strpos($content, "'Completed' => ['color' => '#7C3AED'") !== false, "$file has Completed (Purple) in legend");

    // 5. Verify resolveCalendarStatus exists
    assertCheck(strpos($content, 'resolveCalendarStatus') !== false, "$file has resolveCalendarStatus function");

    // 6. Verify data-status attributes are applied
    assertCheck(strpos($content, 'data-status="<?= $resolvedStatus ?>"') !== false, "$file sets data-status on calendar events and chips");
}

// 7. Verify main.css rules for the 3 statuses
$mainCss = file_get_contents("$rootDir/assets/css/main.css");
assertCheck(strpos($mainCss, '.cal-event[data-status="approved"]') !== false, "main.css has approved (green) styles");
assertCheck(strpos($mainCss, '.cal-event[data-status="ongoing"]') !== false, "main.css has ongoing (blue) styles");
assertCheck(strpos($mainCss, '.cal-event[data-status="completed"]') !== false, "main.css has completed (purple) styles");
assertCheck(strpos($mainCss, '[data-theme="dark"] .cal-event[data-status="approved"]') !== false, "main.css has dark theme overrides for approved");
assertCheck(strpos($mainCss, '[data-theme="dark"] .cal-event[data-status="ongoing"]') !== false, "main.css has dark theme overrides for ongoing");
assertCheck(strpos($mainCss, '[data-theme="dark"] .cal-event[data-status="completed"]') !== false, "main.css has dark theme overrides for completed");

echo "\n>>> ALL UNIFIED CALENDAR TESTS PASSED SUCCESSFULLY! <<<\n";
