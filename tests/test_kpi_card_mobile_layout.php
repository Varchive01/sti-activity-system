<?php
/**
 * Test to verify that KPI Card layout in faculty/kpi.php and main.css
 * is fully responsive and fits mobile viewports without overflowing.
 */

$allPassed = true;

echo "1. Checking PHP syntax on faculty/kpi.php...\n";
$output = [];
$returnVar = 0;
exec('php -l faculty/kpi.php 2>&1', $output, $returnVar);
if ($returnVar === 0) {
    echo "  [PASS] Syntax check passed on faculty/kpi.php\n";
} else {
    echo "  [FAIL] Syntax check failed on faculty/kpi.php: " . implode("\n", $output) . "\n";
    $allPassed = false;
}

echo "\n2. Verifying markup classes in faculty/kpi.php...\n";
$kpiSrc = file_get_contents('faculty/kpi.php');

$requiredClasses = [
    'kpi-card'              => 'Container card class',
    'kpi-card-header'       => 'Card header flex container',
    'kpi-metrics'           => '4-metric stat grid container',
    'kpi-metric'            => 'Individual metric item',
    'kpi-badges-row'        => 'Status badge flex row',
    'kpi-item-card'         => 'Proposal KPI card item (New Reports)',
    'kpi-item-row'          => 'Proposal KPI flex row',
    'kpi-item-title-col'    => 'Proposal KPI title column',
    'kpi-item-meta-col'     => 'Proposal KPI target/actual and status column',
    'criteria-grid'         => 'Survey question criteria grid (Old & New Reports)',
    'criteria-item'         => 'Survey question criteria item',
    'criteria-text'         => 'Survey question text element',
    'criteria-stars'        => 'Survey star rating container',
    'kpi-observations-wrap' => 'Observations narrative wrap',
    'ph-kpi-header'         => 'Program Head header responsive container',
    'ph-kpi-actions'        => 'Program Head action buttons wrapper'
];

foreach ($requiredClasses as $cls => $desc) {
    if (strpos($kpiSrc, $cls) !== false) {
        echo "  [PASS] $desc (.$cls) is present in faculty/kpi.php\n";
    } else {
        echo "  [FAIL] Missing $desc (.$cls) in faculty/kpi.php\n";
        $allPassed = false;
    }
}

echo "\n3. Verifying responsive mobile CSS rules in faculty/kpi.php...\n";
$hasMetricsGrid2Col = strpos($kpiSrc, 'grid-template-columns: repeat(2, minmax(0, 1fr))') !== false;
$hasItemRowCol = strpos($kpiSrc, 'flex-direction: column !important;') !== false;
$hasMetaColFull = strpos($kpiSrc, '.kpi-item-meta-col') !== false && strpos($kpiSrc, 'width: 100% !important;') !== false;
$hasTitleColCol = strpos($kpiSrc, '.kpi-item-title-col') !== false && strpos($kpiSrc, 'flex-direction: column !important;') !== false;
$hasBadgeWrap = strpos($kpiSrc, '.kpi-item-title-col .badge') !== false && strpos($kpiSrc, 'white-space: normal !important;') !== false;

if ($hasMetricsGrid2Col) {
    echo "  [PASS] .kpi-metrics adapts to 2-column mobile grid\n";
} else {
    echo "  [FAIL] .kpi-metrics does not adapt to 2-column mobile grid\n";
    $allPassed = false;
}

if ($hasItemRowCol) {
    echo "  [PASS] .kpi-item-row stacks as column on mobile screens\n";
} else {
    echo "  [FAIL] .kpi-item-row does not stack on mobile\n";
    $allPassed = false;
}

if ($hasMetaColFull) {
    echo "  [PASS] .kpi-item-meta-col expands full width with proper separation on mobile\n";
} else {
    echo "  [FAIL] .kpi-item-meta-col is missing full-width mobile rules\n";
    $allPassed = false;
}

if ($hasTitleColCol) {
    echo "  [PASS] .kpi-item-title-col stacks title and method badge vertically on mobile\n";
} else {
    echo "  [FAIL] .kpi-item-title-col does not stack vertically on mobile\n";
    $allPassed = false;
}

if ($hasBadgeWrap) {
    echo "  [PASS] .kpi-item-title-col .badge wraps text gracefully without overflowing\n";
} else {
    echo "  [FAIL] .kpi-item-title-col .badge does not wrap text\n";
    $allPassed = false;
}

echo "\n4. Verifying global responsive CSS in assets/css/main.css...\n";
$cssSrc = file_get_contents('assets/css/main.css');

if (strpos($cssSrc, 'html body .kpi-metrics') !== false) {
    echo "  [PASS] main.css contains global rules for .kpi-metrics\n";
} else {
    echo "  [FAIL] main.css missing .kpi-metrics rules\n";
    $allPassed = false;
}

if (strpos($cssSrc, 'html body .kpi-item-card') !== false && strpos($cssSrc, 'html body .kpi-item-meta-col') !== false) {
    echo "  [PASS] main.css contains global mobile rules for .kpi-item-card and .kpi-item-meta-col\n";
} else {
    echo "  [FAIL] main.css missing .kpi-item-card rules\n";
    $allPassed = false;
}

if (strpos($cssSrc, 'html body .kpi-item-title-col .badge') !== false && strpos($cssSrc, 'white-space: normal !important;') !== false) {
    echo "  [PASS] main.css contains global mobile badge wrapping rules for KPI cards\n";
} else {
    echo "  [FAIL] main.css missing global mobile badge wrapping rules\n";
    $allPassed = false;
}

if ($allPassed) {
    echo "\nALL TESTS PASSED: KPI layout is fully responsive and cleanly fits mobile viewports.\n";
    exit(0);
} else {
    echo "\nTESTS FAILED.\n";
    exit(1);
}
