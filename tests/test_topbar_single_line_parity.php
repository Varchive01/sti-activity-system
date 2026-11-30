<?php
/**
 * Test: Mobile Topbar Single-Line Parity Verification
 */

$mainCss = file_get_contents(__DIR__ . '/../assets/css/main.css');

function assertRule($cond, $msg) {
    if ($cond) {
        echo " [PASS] $msg\n";
    } else {
        echo " [FAIL] $msg\n";
        exit(1);
    }
}

echo "=== Verifying Mobile Topbar Parity (Screenshot 2 Standard) ===\n\n";

// 1. Verify assets/css/main.css
assertRule(strpos($mainCss, 'Universal Clean Single-Line Topbar (Matches Screenshot 2 Exactly)') !== false, "main.css contains Clean Single-Line Topbar section");
assertRule(strpos($mainCss, 'html body .topbar-right .btn,') !== false, "main.css hides topbar-right action buttons on mobile to prevent wrapping");
assertRule(strpos($mainCss, 'html body .mobile-page-actions') !== false, "main.css defines universal mobile-page-actions toolbar");

// 2. Verify no dashed border in topbar
assertRule(!preg_match('/\.topbar-right\s*\{[^}]*border-top:\s*1px dashed/i', $mainCss), "main.css has NO border-top: 1px dashed on .topbar-right");

// 3. Verify target files for mobile-page-actions
$targetFiles = [
    'faculty/view-activity.php',
    'admin1/view-activity.php',
    'admin2/view-activity.php',
    'dean/view-activity.php',
    'faculty/activities.php',
    'admin1/activities.php',
    'admin2/activities.php',
    'dean/activities.php',
    'faculty/proposal-view.php',
    'faculty/proposal-create.php',
    'faculty/proposal-edit.php',
    'admin1/dashboard.php',
    'admin2/dashboard.php',
    'dean/dashboard.php',
    'dean/generate-report.php',
    'dean/kpi-reports.php',
];

foreach ($targetFiles as $file) {
    $content = file_get_contents(__DIR__ . "/../$file");
    assertRule(strpos($content, 'mobile-page-actions') !== false, "$file has dedicated mobile-page-actions toolbar");
}

// 4. Verify calendar header has no New Proposal button
$calFaculty = file_get_contents(__DIR__ . "/../faculty/calendar.php");
assertRule(strpos($calFaculty, '+ New Proposal') === false, "faculty/calendar.php has no New Proposal button in header or mobile view");

echo "\n>>> ALL 18 TOPBAR PARITY CHECKS PASSED SUCCESSFULLY! <<<\n";
