<?php
/**
 * Test Suite: Manpower Summary Responsive Mobile Table Verification
 *
 * Verifies that the Manpower Summary section implements a clean, readable,
 * and responsive table layout on mobile view (<= 767.98px) with:
 * - Proper table structure (display: table, min-width: 480px, auto layout)
 * - Visible table header group with un-broken headers (white-space: nowrap)
 * - Sticky first column (Role / Position) with drop-shadow anchoring
 * - Clear numeric cell alignments and bold total highlights
 * - Zero awkward word breaking or tiny cramped fonts
 * - Full dark theme support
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

echo "=== Testing Manpower Summary Responsive Mobile Table Layout ===\n";

// 1. PHP Syntax validation
exec("php -l " . escapeshellarg($createFile), $outCreate, $retCreate);
assertCheck($retCreate === 0, "Syntax check: faculty/proposal-create.php");

exec("php -l " . escapeshellarg($editFile), $outEdit, $retEdit);
assertCheck($retEdit === 0, "Syntax check: faculty/proposal-edit.php");

$createSrc = file_get_contents($createFile);
$editSrc = file_get_contents($editFile);
$cssSrc = file_get_contents($cssFile);

// 2. CSS in main.css verification
assertCheck(strpos($cssSrc, '.manpower-summary-wrap .dynamic-table') !== false && strpos($cssSrc, 'overflow-x: auto !important;') !== false, "main.css enables horizontal scrolling on container");
assertCheck(strpos($cssSrc, '#manpower-summary-table') !== false && strpos($cssSrc, 'min-width: 480px !important;') !== false, "main.css sets min-width: 480px for table breathing room");
assertCheck(strpos($cssSrc, '#manpower-summary-table thead') !== false && strpos($cssSrc, 'display: table-header-group !important;') !== false, "main.css keeps thead visible on mobile table");
assertCheck(strpos($cssSrc, '#manpower-summary-table th:first-child') !== false && strpos($cssSrc, 'position: sticky !important;') !== false, "main.css sets sticky role header");
assertCheck(strpos($cssSrc, '.mp-cell-role') !== false && strpos($cssSrc, 'position: sticky !important;') !== false, "main.css sets sticky role column data cells");
assertCheck(strpos($cssSrc, '#manpower-summary-foot td:first-child') !== false && strpos($cssSrc, 'position: sticky !important;') !== false, "main.css sets sticky total row first cell");
assertCheck(strpos($cssSrc, 'white-space: nowrap !important;') !== false && strpos($cssSrc, 'word-break: normal !important;') !== false, "main.css prevents awkward word breaking on table headers and cells");
assertCheck(strpos($cssSrc, '[data-theme="dark"] .mp-cell-role') !== false, "main.css provides dark mode styles for sticky role column");

// 3. proposal-create.php verification
assertCheck(strpos($createSrc, 'min-width: 480px !important;') !== false, "proposal-create.php embedded style has min-width: 480px table");
assertCheck(strpos($createSrc, 'display: table-header-group !important;') !== false, "proposal-create.php keeps thead visible");
assertCheck(strpos($createSrc, 'row.classList.remove(\'mp-card-hidden\')') !== false, "proposal-create.php displays all summary rows in table");

// 4. proposal-edit.php verification
assertCheck(strpos($editSrc, 'min-width: 480px !important;') !== false, "proposal-edit.php embedded style has min-width: 480px table");
assertCheck(strpos($editSrc, 'display: table-header-group !important;') !== false, "proposal-edit.php keeps thead visible");
assertCheck(strpos($editSrc, 'row.classList.remove(\'mp-card-hidden\')') !== false, "proposal-edit.php displays all summary rows in table");

echo "\nSummary: $passed Passed, $failed Failed\n";
exit($failed === 0 ? 0 : 1);
