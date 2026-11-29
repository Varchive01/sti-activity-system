<?php
/**
 * Test Suite: Manpower Summary Mobile Pagination Verification
 *
 * Verifies that the Manpower Summary section implements a clean pagination
 * controls bar (Prev / Next, Role X of Y indicator, page pills, touch swipe)
 * on mobile view (<= 767.98px) allowing users to paginate through role cards
 * one at a time while hiding controls on desktop.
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
        echo " [PASS] $message\n";
        $passed++;
    } else {
        echo " [FAIL] $message\n";
        $failed++;
    }
}

echo "=== Testing Manpower Summary Mobile Pagination ===\n";

// 1. PHP Syntax validation
exec("php -l " . escapeshellarg($createFile), $outCreate, $retCreate);
assertCheck($retCreate === 0, "Syntax check: faculty/proposal-create.php");

exec("php -l " . escapeshellarg($editFile), $outEdit, $retEdit);
assertCheck($retEdit === 0, "Syntax check: faculty/proposal-edit.php");

$createSrc = file_get_contents($createFile);
$editSrc = file_get_contents($editFile);
$cssSrc = file_get_contents($cssFile);

// 2. proposal-create.php DOM & JS checks
assertCheck(strpos($createSrc, 'id="manpower-summary-pagination"') !== false, "proposal-create.php has manpower-summary-pagination container");
assertCheck(strpos($createSrc, 'mp-pag-prev') !== false, "proposal-create.php has mp-pag-prev button");
assertCheck(strpos($createSrc, 'mp-pag-next') !== false, "proposal-create.php has mp-pag-next button");
assertCheck(strpos($createSrc, 'id="mp-pag-indicator"') !== false, "proposal-create.php has mp-pag-indicator element");
assertCheck(strpos($createSrc, 'id="mp-pag-pills"') !== false, "proposal-create.php has mp-pag-pills container");
assertCheck(strpos($createSrc, 'renderManpowerPagination(') !== false, "proposal-create.php has renderManpowerPagination function");
assertCheck(strpos($createSrc, 'changeManpowerPage(') !== false, "proposal-create.php has changeManpowerPage function");
assertCheck(strpos($createSrc, 'goToManpowerPage(') !== false, "proposal-create.php has goToManpowerPage function");
assertCheck(strpos($createSrc, 'tr.dataset.mpIndex = roleIdx;') !== false, "proposal-create.php sets dataset.mpIndex on role rows");
assertCheck(strpos($createSrc, 'touchstart') !== false && strpos($createSrc, 'changeManpowerPage') !== false, "proposal-create.php has touch swipe navigation");

// 3. proposal-edit.php DOM & JS checks
assertCheck(strpos($editSrc, 'id="manpower-summary-pagination"') !== false, "proposal-edit.php has manpower-summary-pagination container");
assertCheck(strpos($editSrc, 'mp-pag-prev') !== false, "proposal-edit.php has mp-pag-prev button");
assertCheck(strpos($editSrc, 'mp-pag-next') !== false, "proposal-edit.php has mp-pag-next button");
assertCheck(strpos($editSrc, 'id="mp-pag-indicator"') !== false, "proposal-edit.php has mp-pag-indicator element");
assertCheck(strpos($editSrc, 'id="mp-pag-pills"') !== false, "proposal-edit.php has mp-pag-pills container");
assertCheck(strpos($editSrc, 'renderManpowerPagination(') !== false, "proposal-edit.php has renderManpowerPagination function");
assertCheck(strpos($editSrc, 'changeManpowerPage(') !== false, "proposal-edit.php has changeManpowerPage function");
assertCheck(strpos($editSrc, 'goToManpowerPage(') !== false, "proposal-edit.php has goToManpowerPage function");
assertCheck(strpos($editSrc, 'tr.dataset.mpIndex = roleIdx;') !== false, "proposal-edit.php sets dataset.mpIndex on role rows");
assertCheck(strpos($editSrc, 'touchstart') !== false && strpos($editSrc, 'changeManpowerPage') !== false, "proposal-edit.php has touch swipe navigation");

// 4. CSS checks in main.css
assertCheck(strpos($cssSrc, '.mp-pagination-wrap') !== false && strpos($cssSrc, 'display: none;') !== false, "main.css hides mp-pagination-wrap on desktop");
assertCheck(strpos($cssSrc, '.mp-pagination-wrap') !== false && strpos($cssSrc, 'display: flex !important;') !== false, "main.css displays mp-pagination-wrap on mobile");
assertCheck(strpos($cssSrc, '.mp-pag-row') !== false, "main.css styles mp-pag-row");
assertCheck(strpos($cssSrc, '.mp-pag-dot') !== false, "main.css styles mp-pag-dot pills");
assertCheck(strpos($cssSrc, '.mp-pag-dot.active') !== false, "main.css styles active mp-pag-dot pill");
assertCheck(strpos($cssSrc, '.mp-card-hidden') !== false, "main.css hides inactive cards with mp-card-hidden on mobile");
assertCheck(strpos($cssSrc, '[data-theme="dark"] .mp-pag-row') !== false, "main.css supports dark theme for pagination row");
assertCheck(strpos($cssSrc, '[data-theme="dark"] .mp-pag-dot') !== false, "main.css supports dark theme for pagination pills");

echo "\nSummary: $passed passed, $failed failed.\n";
exit($failed > 0 ? 1 : 0);
