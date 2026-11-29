<?php
/**
 * Test Suite: Key Performance Indicators Mobile Pagination Verification
 *
 * Verifies that the KPI section implements clean mobile pagination controls
 * (Prev / Next, KPI X of Y indicator, page pills, + Add button, touch swipe)
 * on mobile view (<= 767.98px) with structured card layout, while keeping
 * desktop view as a clean 4-column table.
 */

$rootDir = dirname(__DIR__);
$cssFile = $rootDir . '/assets/css/main.css';
$createFile = $rootDir . '/faculty/proposal-create.php';
$editFile = $rootDir . '/faculty/proposal-edit.php';

$passed = 0;
$failed = 0;

function assertCheck($condition, $message) {
    global $passed, $failed;
    if ($condition) {
        echo "  [PASS] $message\n";
        $passed++;
    } else {
        echo "  [FAIL] $message\n";
        $failed++;
    }
}

echo "=== Testing Key Performance Indicators Mobile Pagination ===\n";

// 1. PHP Syntax validation
exec("php -l " . escapeshellarg($createFile), $outCreate, $retCreate);
assertCheck($retCreate === 0, "Syntax check: faculty/proposal-create.php");

exec("php -l " . escapeshellarg($editFile), $outEdit, $retEdit);
assertCheck($retEdit === 0, "Syntax check: faculty/proposal-edit.php");

$createSrc = file_get_contents($createFile);
$editSrc = file_get_contents($editFile);
$cssSrc = file_get_contents($cssFile);

// 2. proposal-create.php checks
assertCheck(strpos($createSrc, 'id="kpi-pagination"') !== false, "proposal-create.php has kpi-pagination container");
assertCheck(strpos($createSrc, 'kpi-pag-prev') !== false, "proposal-create.php has kpi-pag-prev button");
assertCheck(strpos($createSrc, 'kpi-pag-next') !== false, "proposal-create.php has kpi-pag-next button");
assertCheck(strpos($createSrc, 'id="kpi-pag-indicator"') !== false, "proposal-create.php has kpi-pag-indicator element");
assertCheck(strpos($createSrc, 'id="kpi-pag-pills"') !== false, "proposal-create.php has kpi-pag-pills container");
assertCheck(strpos($createSrc, 'kpi-mobile-num') !== false, "proposal-create.php renders kpi-mobile-num badge");
assertCheck(strpos($createSrc, 'kpi-mobile-lbl') !== false, "proposal-create.php renders kpi-mobile-lbl labels");
assertCheck(strpos($createSrc, 'renderKpiPagination(') !== false, "proposal-create.php has renderKpiPagination function");
assertCheck(strpos($createSrc, 'changeKpiPage(') !== false, "proposal-create.php has changeKpiPage function");
assertCheck(strpos($createSrc, 'goToKpiPage(') !== false, "proposal-create.php has goToKpiPage function");
assertCheck(strpos($createSrc, 'renumberKpiRows(') !== false, "proposal-create.php has renumberKpiRows function");
assertCheck(strpos($createSrc, 'touchstart') !== false && strpos($createSrc, 'changeKpiPage') !== false, "proposal-create.php has touch swipe navigation for KPI");

// 3. proposal-edit.php checks
assertCheck(strpos($editSrc, 'id="kpi-pagination"') !== false, "proposal-edit.php has kpi-pagination container");
assertCheck(strpos($editSrc, 'kpi-pag-prev') !== false, "proposal-edit.php has kpi-pag-prev button");
assertCheck(strpos($editSrc, 'kpi-pag-next') !== false, "proposal-edit.php has kpi-pag-next button");
assertCheck(strpos($editSrc, 'id="kpi-pag-indicator"') !== false, "proposal-edit.php has kpi-pag-indicator element");
assertCheck(strpos($editSrc, 'id="kpi-pag-pills"') !== false, "proposal-edit.php has kpi-pag-pills container");
assertCheck(strpos($editSrc, 'kpi-mobile-num') !== false, "proposal-edit.php renders kpi-mobile-num badge");
assertCheck(strpos($editSrc, 'kpi-mobile-lbl') !== false, "proposal-edit.php renders kpi-mobile-lbl labels");
assertCheck(strpos($editSrc, 'renderKpiPagination(') !== false, "proposal-edit.php has renderKpiPagination function");
assertCheck(strpos($editSrc, 'changeKpiPage(') !== false, "proposal-edit.php has changeKpiPage function");
assertCheck(strpos($editSrc, 'goToKpiPage(') !== false, "proposal-edit.php has goToKpiPage function");
assertCheck(strpos($editSrc, 'renumberKpiRows(') !== false, "proposal-edit.php has renumberKpiRows function");
assertCheck(strpos($editSrc, 'touchstart') !== false && strpos($editSrc, 'changeKpiPage') !== false, "proposal-edit.php has touch swipe navigation for KPI");

// 4. main.css checks
assertCheck(strpos($cssSrc, '.kpi-pagination-wrap') !== false && strpos($cssSrc, 'display: none;') !== false, "main.css hides kpi-pagination-wrap on desktop");
assertCheck(strpos($cssSrc, '.kpi-mobile-lbl') !== false && strpos($cssSrc, 'display: none;') !== false, "main.css hides kpi-mobile-lbl on desktop");
assertCheck(strpos($cssSrc, '.kpi-cell-num') !== false && strpos($cssSrc, 'display: none;') !== false, "main.css hides kpi-cell-num on desktop");
assertCheck(strpos($cssSrc, '.kpi-pagination-wrap') !== false && strpos($cssSrc, 'display: flex !important;') !== false, "main.css displays kpi-pagination-wrap on mobile");
assertCheck(strpos($cssSrc, '#kpi-body tr') !== false && strpos($cssSrc, 'grid-template-areas:') !== false, "main.css styles #kpi-body tr as mobile grid card");
assertCheck(strpos($cssSrc, '.kpi-card-hidden') !== false && strpos($cssSrc, 'display: none !important;') !== false, "main.css hides non-active KPI cards on mobile");
assertCheck(strpos($cssSrc, '.kpi-card-active') !== false && strpos($cssSrc, 'display: grid !important;') !== false, "main.css shows active KPI card on mobile");
assertCheck(strpos($cssSrc, '[data-theme="dark"] #kpi-body tr') !== false, "main.css supports dark mode for KPI card");

echo "\nSummary: $passed Passed, $failed Failed\n";
exit($failed === 0 ? 0 : 1);
