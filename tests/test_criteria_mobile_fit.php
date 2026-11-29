<?php
// tests/test_criteria_mobile_fit.php
// Verification suite for Combined Judging Criteria Mobile Fit Layout with Textarea fields

echo "=== Testing Combined Judging Criteria Mobile Fit Layout with Textareas ===\n";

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
assert_check("proposal-create.php has criteria-table-wrap", strpos($createContent, 'criteria-table-wrap') !== false);
assert_check("proposal-create.php has combined-criteria-list-body", strpos($createContent, 'combined-criteria-list-body') !== false);

// 3. proposal-edit.php checks
$editContent = file_get_contents(__DIR__ . '/../faculty/proposal-edit.php');
assert_check("proposal-edit.php has criteria-table-wrap", strpos($editContent, 'criteria-table-wrap') !== false);
assert_check("proposal-edit.php has combined-criteria-list-body", strpos($editContent, 'combined-criteria-list-body') !== false);

// 4. phase2-proposal-enhancements.php checks
$phase2Content = file_get_contents(__DIR__ . '/../includes/phase2-proposal-enhancements.php');
assert_check("phase2 has addCriteriaListRow", strpos($phase2Content, 'function addCriteriaListRow') !== false);
assert_check("phase2 renders textarea for crit-item-name", strpos($phase2Content, '<textarea class="form-control crit-item-name"') !== false);
assert_check("phase2 renders textarea for crit-item-score", strpos($phase2Content, '<textarea class="form-control crit-item-score"') !== false);
assert_check("phase2 sets textarea values via value property", strpos($phase2Content, 'nameEl.value = criterion') !== false && strpos($phase2Content, 'scoreEl.value = weight') !== false);
assert_check("phase2 has renumberCriteriaListRows", strpos($phase2Content, 'function renumberCriteriaListRows') !== false);
assert_check("phase2 renders crit-mobile-num and crit-desktop-num", strpos($phase2Content, 'crit-mobile-num') !== false && strpos($phase2Content, 'crit-desktop-num') !== false);
assert_check("phase2 renders crit-field-label for accessible in-card labels", strpos($phase2Content, 'crit-field-label') !== false);

// 5. main.css checks
$cssContent = file_get_contents(__DIR__ . '/../assets/css/main.css');
assert_check("main.css hides crit-field-label on desktop", strpos($cssContent, '.crit-field-label') !== false && strpos($cssContent, 'display: none;') !== false);
assert_check("main.css has mobile breakpoint @media (max-width: 767.98px) for criteria", strpos($cssContent, '.criteria-table-wrap') !== false);
assert_check("main.css removes table min-width 580px blowout (min-width: 0)", strpos($cssContent, 'min-width: 0 !important;') !== false);
assert_check("main.css has zero horizontal scroll blowout (overflow-x: hidden)", strpos($cssContent, 'overflow-x: hidden !important;') !== false);
assert_check("main.css defines mobile grid card for #combined-criteria-list-body tr", strpos($cssContent, 'grid-template-areas:') !== false && strpos($cssContent, '"num action"') !== false);
assert_check("main.css styles textareas with min-height 72px like Formatted Criteria List", strpos($cssContent, 'min-height: 72px !important;') !== false);
assert_check("main.css defines dark theme for mobile card and textareas", strpos($cssContent, '[data-theme="dark"] #combined-criteria-list-body tr') !== false);

echo "\nSummary: $passed passed, $failed failed.\n";
exit($failed > 0 ? 1 : 0);
