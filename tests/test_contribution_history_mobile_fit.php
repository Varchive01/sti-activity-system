<?php
// tests/test_contribution_history_mobile_fit.php
// Verification suite for Proposal Contribution History Mobile Responsiveness

echo "=== Testing Proposal Contribution History Mobile Responsiveness ===\n";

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
    'faculty/proposal-edit.php',
    'faculty/proposal-view.php',
];
foreach ($filesToLint as $f) {
    $fullPath = __DIR__ . '/../' . $f;
    exec("php -l \"$fullPath\" 2>&1", $lintOutput, $lintCode);
    assert_check("Syntax check: $f", $lintCode === 0);
}

// 2. proposal-edit.php checks
$editContent = file_get_contents(__DIR__ . '/../faculty/proposal-edit.php');
assert_check("proposal-edit.php has contribution-history-modal class", strpos($editContent, 'contribution-history-modal') !== false);
assert_check("proposal-edit.php has contribution-history-table-wrap", strpos($editContent, 'contribution-history-table-wrap') !== false);
assert_check("proposal-edit.php has contribution-history-table class", strpos($editContent, 'contribution-history-table') !== false);
assert_check("proposal-edit.php has add-collaborator-form class", strpos($editContent, 'add-collaborator-form') !== false);
assert_check("proposal-edit.php has formatContributionDateTime function", strpos($editContent, 'function formatContributionDateTime') !== false);
assert_check("proposal-edit.php generates col-contrib-user cell", strpos($editContent, 'col-contrib-user') !== false);
assert_check("proposal-edit.php generates col-contrib-date cell", strpos($editContent, 'col-contrib-date') !== false);
assert_check("proposal-edit.php generates col-contrib-action cell", strpos($editContent, 'col-contrib-action') !== false);
assert_check("proposal-edit.php generates col-contrib-section cell", strpos($editContent, 'col-contrib-section') !== false);
assert_check("proposal-edit.php generates col-contrib-details cell", strpos($editContent, 'col-contrib-details') !== false);
assert_check("proposal-edit.php attaches backdrop click for contributionHistoryModal", strpos($editContent, "'contributionHistoryModal'") !== false);

// 3. proposal-view.php checks
$viewContent = file_get_contents(__DIR__ . '/../faculty/proposal-view.php');
assert_check("proposal-view.php has contribution-history-table-wrap", strpos($viewContent, 'contribution-history-table-wrap') !== false);
assert_check("proposal-view.php has contribution-history-table", strpos($viewContent, 'contribution-history-table') !== false);
assert_check("proposal-view.php has col-contrib-user cell", strpos($viewContent, 'col-contrib-user') !== false);
assert_check("proposal-view.php has col-contrib-date cell", strpos($viewContent, 'col-contrib-date') !== false);

// 4. main.css checks
$cssContent = file_get_contents(__DIR__ . '/../assets/css/main.css');
assert_check("main.css hides contrib-mobile-lbl on desktop", strpos($cssContent, '.contrib-mobile-lbl') !== false && strpos($cssContent, 'display: none;') !== false);
assert_check("main.css bounds modal dialog on mobile (max-width: calc(100vw - 20px))", strpos($cssContent, '#contributionHistoryModal .modal-dialog') !== false && strpos($cssContent, 'max-width: calc(100vw - 20px)') !== false);
assert_check("main.css sets zero horizontal blowout on table wrap (overflow-x: hidden)", strpos($cssContent, '.contribution-history-table-wrap') !== false && strpos($cssContent, 'overflow-x: hidden !important;') !== false);
assert_check("main.css resets table min-width to 0", strpos($cssContent, '.contribution-history-table') !== false && strpos($cssContent, 'min-width: 0 !important;') !== false);
assert_check("main.css defines mobile grid card for contrib-history-row", strpos($cssContent, 'grid-template-areas:') !== false && strpos($cssContent, '"user date"') !== false);
assert_check("main.css stacks add-collaborator-form to 1fr on mobile", strpos($cssContent, '.add-collaborator-form') !== false && strpos($cssContent, 'grid-template-columns: 1fr !important;') !== false);
assert_check("main.css supports dark theme for contribution cards", strpos($cssContent, '[data-theme="dark"] .contrib-history-row') !== false);

echo "\nSummary: $passed passed, $failed failed.\n";
exit($failed > 0 ? 1 : 0);
