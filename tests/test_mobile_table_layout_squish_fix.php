<?php
// Verification Test: Mobile Table Layout Squish Fix Across All Roles and Pages

$baseDir = dirname(__DIR__);

echo "======================================================\n";
echo "Testing Mobile Table Layout Squish Fix                \n";
echo "======================================================\n\n";

$errors = [];

function assertCheck($cond, $desc) {
    global $errors;
    if ($cond) {
        echo "  [PASS] {$desc}\n";
    } else {
        echo "  [FAIL] {$desc}\n";
        $errors[] = $desc;
    }
}

// 1. Check assets/css/main.css
$mainCss = file_get_contents($baseDir . '/assets/css/main.css');

assertCheck(
    strpos($mainCss, 'html body .table-wrap table:not(.no-mobile-cards)') !== false,
    "main.css scopes .table-wrap table with :not(.no-mobile-cards) to prevent selector leakage"
);

assertCheck(
    strpos($mainCss, 'html body .card-body table:not(.no-mobile-cards)') !== false,
    "main.css scopes .card-body table with :not(.no-mobile-cards) to prevent selector leakage"
);

assertCheck(
    strpos($mainCss, 'html body table.no-mobile-cards') !== false &&
    strpos($mainCss, 'display: table !important') !== false,
    "main.css defines explicit display: table !important for table.no-mobile-cards"
);

assertCheck(
    strpos($mainCss, 'html body table.no-mobile-cards > thead > tr > th') !== false &&
    strpos($mainCss, 'white-space: nowrap !important') !== false,
    "main.css forces white-space: nowrap !important on table.no-mobile-cards headers to prevent single-letter squishing"
);

assertCheck(
    strpos($mainCss, 'html body table.no-mobile-cards > tbody > tr > td:not(.allow-wrap):not(.wrap-cell):not(.desc-cell)') !== false,
    "main.css protects regular data cells from vertical character breaking"
);

// 2. Check dean/generate-report.php
$reportSource = file_get_contents($baseDir . '/dean/generate-report.php');

assertCheck(
    strpos($reportSource, '.kpi-table.no-mobile-cards') !== false &&
    strpos($reportSource, 'width: max-content !important;') !== false,
    "generate-report.php defines width: max-content for .kpi-table.no-mobile-cards"
);

assertCheck(
    strpos($reportSource, '#taskPerformanceTable.no-mobile-cards') !== false &&
    strpos($reportSource, 'min-width: 820px !important;') !== false,
    "generate-report.php defines min-width: 820px for #taskPerformanceTable.no-mobile-cards"
);

assertCheck(
    strpos($reportSource, '#complianceChecksTable.no-mobile-cards') !== false &&
    strpos($reportSource, 'min-width: 680px !important;') !== false,
    "generate-report.php defines min-width: 680px for #complianceChecksTable.no-mobile-cards"
);

assertCheck(
    strpos($reportSource, 'id="taskPerformanceTable" style="margin-top:0; width:100%;"') === false,
    "generate-report.php removed inline width:100% override from #taskPerformanceTable"
);

assertCheck(
    strpos($reportSource, 'id="complianceChecksTable" style="margin-top:0; width:100%;"') === false,
    "generate-report.php removed inline width:100% override from #complianceChecksTable"
);

assertCheck(
    strpos($reportSource, '<th style="min-width:180px;">Check Name</th>') !== false,
    "generate-report.php defines explicit min-width column sizing on compliance headers"
);

// 3. Check dean/view-activity.php
$viewSource = file_get_contents($baseDir . '/dean/view-activity.php');

assertCheck(
    strpos($viewSource, 'id="compliance-checks-table" class="no-mobile-cards"') !== false,
    "view-activity.php applies class='no-mobile-cards' to #compliance-checks-table"
);

assertCheck(
    strpos($viewSource, '<th style="min-width:180px;">Check Name</th>') !== false,
    "view-activity.php applies min-width headers to compliance table"
);

// 4. Check Mobile Gantt Track & Dashed Pill Complete Hiding
$tmSource = file_get_contents($baseDir . '/dean/task-monitoring.php');
assertCheck(
    strpos($tmSource, '.gantt-bar-item,') !== false &&
    strpos($tmSource, '.gantt-desktop-lane .gantt-bar-item,') !== false &&
    strpos($tmSource, '.gantt-bar-label {') !== false,
    "dean/task-monitoring.php comprehensively hides .gantt-bar-item, .gantt-desktop-lane, and labels on mobile <=768px"
);

$gtcSource = file_get_contents($baseDir . '/includes/gantt-timeline-component.php');
assertCheck(
    strpos($gtcSource, '.gantt-bar-item,') !== false &&
    strpos($gtcSource, '.gantt-desktop-lane .gantt-bar-item,') !== false &&
    strpos($gtcSource, '.gantt-bar-label {') !== false,
    "includes/gantt-timeline-component.php comprehensively hides .gantt-bar-item and labels on mobile <=768px"
);

assertCheck(
    strpos($mainCss, 'html body .gantt-bar-item,') !== false &&
    strpos($mainCss, 'html body .gantt-bar-label {') !== false,
    "main.css globally hides .gantt-bar-item and .gantt-bar-label on mobile viewports"
);

echo "\n------------------------------------------------------\n";
if (empty($errors)) {
    echo "ALL " . (16 - count($errors)) . " TABLE LAYOUT SQUISH & GANTT PILL FIX CHECKS PASSED!\n";
    echo "------------------------------------------------------\n";
    exit(0);
} else {
    echo "FAILURES DETECTED: " . count($errors) . "\n";
    exit(1);
}
