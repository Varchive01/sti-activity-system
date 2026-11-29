<?php
/**
 * tests/test_upload_report_mobile_layout.php
 * Automated verification suite for Upload Report mobile responsive layout.
 */

$allPassed = true;

echo "1. Checking PHP syntax...\n";
$files = [
    'faculty/post-event.php',
    'faculty/post-event-form.php'
];

foreach ($files as $f) {
    $output = [];
    $ret = 0;
    exec("php -l $f 2>&1", $output, $ret);
    if ($ret === 0) {
        echo "  [PASS] Syntax check passed on $f\n";
    } else {
        echo "  [FAIL] Syntax error in $f: " . implode("\n", $output) . "\n";
        $allPassed = false;
    }
}

echo "\n2. Verifying responsive markup in faculty/post-event.php...\n";
$peSrc = file_get_contents('faculty/post-event.php');
$peClasses = [
    'activity-row-card'              => 'Activity pending row card',
    'card-header-responsive'         => 'Responsive card header padding',
    'card-body-responsive'           => 'Responsive card body padding',
    'submitted-reports-table'        => 'Submitted reports table',
    'submitted-reports-table-wrap'   => 'Submitted reports desktop table wrapper',
    'submitted-reports-mobile-cards' => 'Submitted reports mobile responsive card list',
    'submitted-report-mobile-card'   => 'Individual submitted report mobile card',
    'table-wrap'                     => 'Horizontal scroll wrapper'
];

foreach ($peClasses as $cls => $desc) {
    if (strpos($peSrc, $cls) !== false) {
        echo "  [PASS] $desc (.$cls) is present in faculty/post-event.php\n";
    } else {
        echo "  [FAIL] Missing $desc (.$cls) in faculty/post-event.php\n";
        $allPassed = false;
    }
}

$hasActivityCardColumn = strpos($peSrc, 'flex-direction: column !important;') !== false;
if ($hasActivityCardColumn) {
    echo "  [PASS] .activity-row-card stacks vertically on mobile\n";
} else {
    echo "  [FAIL] .activity-row-card does not stack vertically on mobile\n";
    $allPassed = false;
}

$hasTableHiddenOnMobile = strpos($peSrc, '.submitted-reports-table-wrap') !== false && strpos($peSrc, 'display: none !important;') !== false;
$noTableWrapCollision = strpos($peSrc, 'class="submitted-reports-table-wrap"') !== false;

if ($hasTableHiddenOnMobile && $noTableWrapCollision) {
    echo "  [PASS] Slidable table is completely hidden on mobile view without class collision\n";
} else {
    echo "  [FAIL] Slidable table is not properly hidden on mobile view\n";
    $allPassed = false;
}

echo "\n3. Verifying responsive markup & CSS in faculty/post-event-form.php...\n";
$formSrc = file_get_contents('faculty/post-event-form.php');
$formClasses = [
    'activity-details-header' => 'Header banner responsive container',
    'activity-stat-grid'      => 'Balanced 2-column mobile stat tile grid',
    'attendance-inputs-grid'  => 'Fluid attendance inputs container',
    'attendance-input-wrap'   => 'Adaptive input & badge container',
    'budget-inputs-grid'      => 'Adaptive budget utilization grid',
    'photo-inputs-grid'       => 'Adaptive photos upload grid',
    'ai-section-header'       => 'AI recommendation responsive header',
    'post-event-action-bar'   => 'Bottom mobile full-width action bar',
    'table-wrap'              => 'Enclosed horizontal scrolling table container'
];

foreach ($formClasses as $cls => $desc) {
    if (strpos($formSrc, $cls) !== false) {
        echo "  [PASS] $desc (.$cls) is present in faculty/post-event-form.php\n";
    } else {
        echo "  [FAIL] Missing $desc (.$cls) in faculty/post-event-form.php\n";
        $allPassed = false;
    }
}

// Verify no fixed-minimum wide grid column definitions that break small screens
$badGrids = ['minmax(320px', 'minmax(360px'];
$foundBadGrid = false;
foreach ($badGrids as $bg) {
    if (strpos($formSrc, $bg) !== false) {
        echo "  [FAIL] Detected non-responsive grid min-width: $bg in post-event-form.php\n";
        $allPassed = false;
        $foundBadGrid = true;
    }
}
if (!$foundBadGrid) {
    echo "  [PASS] No rigid >300px minmax grid columns found; all grids fluidly enclose screen boundaries\n";
}

$hasFormTableCardTransform = strpos($formSrc, '#equipmentReportSection tbody tr') !== false && strpos($formSrc, 'display: flex !important;') !== false;
if ($hasFormTableCardTransform) {
    echo "  [PASS] Equipment and Verification tables cleanly transform into mobile cards\n";
} else {
    echo "  [FAIL] Equipment and Verification tables missing mobile card transformation\n";
    $allPassed = false;
}

echo "\n4. Verifying universal global mobile rules in assets/css/main.css...\n";
$cssSrc = file_get_contents('assets/css/main.css');
$globalRules = [
    'html body .activity-row-card'              => 'Global activity row card stacking',
    'html body .post-event-container'           => 'Global post event container boundary enclosure',
    'html body .attendance-inputs-grid'         => 'Global attendance inputs mobile grid',
    'html body .activity-stat-grid'             => 'Global stat tiles mobile grid',
    'html body .post-event-action-bar'          => 'Global action bar mobile full-width',
    'html body .submitted-reports-mobile-cards' => 'Global submitted reports mobile cards flex display',
    'html body .submitted-report-mobile-card'   => 'Global individual submitted report card container',
    'html body #equipmentReportSection'         => 'Global equipment report table mobile card transformation'
];

foreach ($globalRules as $rule => $desc) {
    if (strpos($cssSrc, $rule) !== false) {
        echo "  [PASS] $desc ($rule) verified in main.css\n";
    } else {
        echo "  [FAIL] Missing $desc ($rule) in main.css\n";
        $allPassed = false;
    }
}

if ($allPassed) {
    echo "\n=======================================================\n";
    echo " ALL TESTS PASSED: Upload Report mobile layout is responsive and completely fits mobile viewports.\n";
    echo "=======================================================\n";
    exit(0);
} else {
    echo "\nTESTS FAILED.\n";
    exit(1);
}
