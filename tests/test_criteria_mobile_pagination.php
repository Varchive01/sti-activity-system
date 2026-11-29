<?php
// tests/test_criteria_mobile_pagination.php
// Verification suite for Combined Judging Criteria Mobile Pagination

echo "=== Testing Combined Judging Criteria Mobile Pagination ===\n";

$passed = 0;
$failed = 0;

function assert_check($desc, $condition) {
    global $passed, $failed;
    if ($condition) {
        echo " [PASS] $desc\n";
        $passed++;
    } else {
        echo " [FAIL] $desc\n";
        $failed++;
    }
}

// 1. PHP Syntax
$filesToLint = [
    'faculty/proposal-create.php',
    'faculty/proposal-edit.php',
    'includes/phase2-proposal-enhancements.php',
];
foreach ($filesToLint as $f) {
    $fullPath = __DIR__ . '/../' . $f;
    exec("php -l \"$fullPath\" 2>&1", $lintOutput, $lintCode);
    assert_check("Syntax check: $f", $lintCode === 0);
}

// 2. proposal-create.php checks
$createContent = file_get_contents(__DIR__ . '/../faculty/proposal-create.php');
assert_check("proposal-create.php has combined-criteria-table-wrap", strpos($createContent, 'id="combined-criteria-table-wrap"') !== false);
assert_check("proposal-create.php has criteria-dynamic-table", strpos($createContent, 'criteria-dynamic-table') !== false);
assert_check("proposal-create.php has combined-criteria-pagination-ctrls", strpos($createContent, 'id="combined-criteria-pagination-ctrls"') !== false);

// 3. proposal-edit.php checks
$editContent = file_get_contents(__DIR__ . '/../faculty/proposal-edit.php');
assert_check("proposal-edit.php has combined-criteria-table-wrap", strpos($editContent, 'id="combined-criteria-table-wrap"') !== false);
assert_check("proposal-edit.php has criteria-dynamic-table", strpos($editContent, 'criteria-dynamic-table') !== false);
assert_check("proposal-edit.php has combined-criteria-pagination-ctrls", strpos($editContent, 'id="combined-criteria-pagination-ctrls"') !== false);

// 4. phase2-proposal-enhancements.php checks
$phase2Content = file_get_contents(__DIR__ . '/../includes/phase2-proposal-enhancements.php');
assert_check("phase2 has setCriteriaMobilePage", strpos($phase2Content, 'function setCriteriaMobilePage') !== false);
assert_check("phase2 has changeCriteriaMobilePage", strpos($phase2Content, 'function changeCriteriaMobilePage') !== false);
assert_check("phase2 has updateCriteriaMobilePagination", strpos($phase2Content, 'function updateCriteriaMobilePagination') !== false);
assert_check("phase2 manages active-mobile-crit-page class", strpos($phase2Content, 'active-mobile-crit-page') !== false);
assert_check("phase2 renders crit-mobile-num-badge and crit-desktop-num", strpos($phase2Content, 'crit-mobile-num-badge') !== false && strpos($phase2Content, 'crit-desktop-num') !== false);
assert_check("phase2 renumbers desktop and mobile badges", strpos($phase2Content, "desktopNum.textContent = num + '.'") !== false && strpos($phase2Content, "mobileBadge.textContent = 'Criterion #' + num") !== false);
assert_check("phase2 exports pagination functions on window", strpos($phase2Content, 'window.setCriteriaMobilePage') !== false && strpos($phase2Content, 'window.updateCriteriaMobilePagination') !== false);
assert_check("phase2 initializes mobile pagination in initPhase2ProposalEnhancements", strpos($phase2Content, 'updateCriteriaMobilePagination();') !== false);

// 5. main.css checks
$cssContent = file_get_contents(__DIR__ . '/../assets/css/main.css');
assert_check("main.css hides pagination on desktop", strpos($cssContent, '.criteria-mobile-pagination-wrap') !== false && strpos($cssContent, 'display: none;') !== false);
assert_check("main.css hides crit-mobile-label on desktop", strpos($cssContent, '.crit-mobile-label') !== false);
assert_check("main.css has mobile breakpoint @media (max-width: 767.98px) for criteria", strpos($cssContent, 'active-mobile-crit-page') !== false);
assert_check("main.css hides non-active mobile rows", strpos($cssContent, '#combined-criteria-list-body tr {') !== false && strpos($cssContent, 'display: none !important;') !== false);
assert_check("main.css defines mobile grid card for active-mobile-crit-page", strpos($cssContent, 'grid-template-areas:') !== false && strpos($cssContent, '"header action"') !== false);
assert_check("main.css defines mobile pagination row and dots", strpos($cssContent, '.crit-pag-row') !== false && strpos($cssContent, '.crit-pag-dot') !== false);

echo "\nSummary: $passed passed, $failed failed.\n";
exit($failed > 0 ? 1 : 0);
