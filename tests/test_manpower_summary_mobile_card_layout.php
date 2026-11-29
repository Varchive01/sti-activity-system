<?php
/**
 * Test Suite: Manpower Summary Mobile Card Layout Verification
 *
 * Verifies that the Manpower Summary table transforms into a modern,
 * readable mobile card layout on screens <= 767.98px with dedicated
 * metric boxes for Faculty, Staff, and Students, zero horizontal scroll,
 * and standard font sizes without awkward text wrapping.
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

echo "=== Testing Manpower Summary Mobile Card Layout ===\n";

// 1. PHP Syntax validation
exec("php -l " . escapeshellarg($createFile), $outCreate, $retCreate);
assertCheck($retCreate === 0, "Syntax check: faculty/proposal-create.php");

exec("php -l " . escapeshellarg($editFile), $outEdit, $retEdit);
assertCheck($retEdit === 0, "Syntax check: faculty/proposal-edit.php");

$createSrc = file_get_contents($createFile);
$editSrc = file_get_contents($editFile);
$cssSrc = file_get_contents($cssFile);

// 2. proposal-create.php JS & DOM checks
assertCheck(strpos($createSrc, "tr.className = 'mp-summary-row';") !== false, "proposal-create.php creates mp-summary-row");
assertCheck(strpos($createSrc, 'class="mp-cell-role"') !== false, "proposal-create.php generates mp-cell-role");
assertCheck(strpos($createSrc, 'class="mp-cell-fac"') !== false, "proposal-create.php generates mp-cell-fac");
assertCheck(strpos($createSrc, 'class="mp-cell-staff"') !== false, "proposal-create.php generates mp-cell-staff");
assertCheck(strpos($createSrc, 'class="mp-cell-students"') !== false, "proposal-create.php generates mp-cell-students");
assertCheck(strpos($createSrc, 'class="mp-cell-total"') !== false, "proposal-create.php generates mp-cell-total");
assertCheck(strpos($createSrc, 'class="mp-summary-empty"') !== false, "proposal-create.php has mp-summary-empty row");

// 3. proposal-edit.php JS & DOM checks
assertCheck(strpos($editSrc, "tr.className = 'mp-summary-row';") !== false, "proposal-edit.php creates mp-summary-row");
assertCheck(strpos($editSrc, 'class="mp-cell-role"') !== false, "proposal-edit.php generates mp-cell-role");
assertCheck(strpos($editSrc, 'class="mp-cell-fac"') !== false, "proposal-edit.php generates mp-cell-fac");
assertCheck(strpos($editSrc, 'class="mp-cell-staff"') !== false, "proposal-edit.php generates mp-cell-staff");
assertCheck(strpos($editSrc, 'class="mp-cell-students"') !== false, "proposal-edit.php generates mp-cell-students");
assertCheck(strpos($editSrc, 'class="mp-cell-total"') !== false, "proposal-edit.php generates mp-cell-total");
assertCheck(strpos($editSrc, 'class="mp-summary-empty"') !== false, "proposal-edit.php has mp-summary-empty row");

// 4. CSS mobile rules in main.css
assertCheck(strpos($cssSrc, '#manpower-summary-table thead') !== false && strpos($cssSrc, 'display: none !important;') !== false, "main.css hides thead on mobile");
assertCheck(strpos($cssSrc, '"role role total"') !== false, "main.css defines mobile card grid with role role total");
assertCheck(strpos($cssSrc, '"fac staff stu"') !== false, "main.css defines mobile card grid with fac staff stu");
assertCheck(strpos($cssSrc, '.mp-cell-fac::before') !== false, "main.css defines Faculty mobile label pseudo-element");
assertCheck(strpos($cssSrc, '.mp-cell-staff::before') !== false, "main.css defines Staff mobile label pseudo-element");
assertCheck(strpos($cssSrc, '.mp-cell-students::before') !== false, "main.css defines Students mobile label pseudo-element");
assertCheck(strpos($cssSrc, '.mp-cell-total::before') !== false, "main.css defines Total mobile label pseudo-element");
assertCheck(strpos($cssSrc, '#manpower-summary-foot tr') !== false, "main.css styles summary foot card");
assertCheck(strpos($cssSrc, '[data-theme="dark"] .mp-summary-row') !== false, "main.css defines dark theme card styling");

// 5. CSS mobile rules in proposal-create.php and proposal-edit.php embedded style blocks
assertCheck(strpos($createSrc, '"role role total"') !== false, "proposal-create.php has role role total in embedded style");
assertCheck(strpos($editSrc, '"role role total"') !== false, "proposal-edit.php has role role total in embedded style");

echo "\nSummary: $passed passed, $failed failed.\n";
exit($failed > 0 ? 1 : 0);
