<?php
// tests/test_activity_management_mobile_layout.php
// Verification script for the 6 core activity management sections mobile layout fit

echo "=== Running Local Mobile Layout Verification Tests ===\n\n";

$targetFiles = [
    'assets/css/main.css',
    'faculty/activities.php',
    'faculty/pending.php',
    'faculty/approved.php',
    'faculty/returned.php',
    'faculty/rejected.php',
    'faculty/tasks.php',
    'includes/my-tasks-template.php',
    'admin1/activities.php',
    'admin1/pending.php',
    'admin1/approved.php',
    'admin1/returned.php',
    'admin1/rejected.php',
    'admin1/tasks.php',
    'admin2/activities.php',
    'admin2/pending.php',
    'admin2/approved.php',
    'admin2/returned.php',
    'admin2/rejected.php',
    'admin2/tasks.php',
    'dean/activities.php',
    'dean/pending.php',
    'dean/approved.php',
    'dean/returned.php',
    'dean/rejected.php'
];

$allPassed = true;

// 1. PHP Lint Syntax Check
echo "1. Checking PHP Syntax across all role pages...\n";
foreach ($targetFiles as $file) {
    if (!str_ends_with($file, '.php')) continue;
    $fullPath = __DIR__ . '/../' . $file;
    if (!file_exists($fullPath)) {
        echo "  [FAIL] Missing file: $file\n";
        $allPassed = false;
        continue;
    }
    $output = [];
    $returnVar = 0;
    exec("php -l " . escapeshellarg($fullPath), $output, $returnVar);
    if ($returnVar === 0) {
        echo "  [PASS] $file (Syntax Valid)\n";
    } else {
        echo "  [FAIL] $file (Syntax Error): " . implode("\n", $output) . "\n";
        $allPassed = false;
    }
}

// 2. Verify Universal Mobile Rules in main.css
echo "\n2. Verifying Universal Mobile Rules in assets/css/main.css...\n";
$mainCss = file_get_contents(__DIR__ . '/../assets/css/main.css');

$requiredCssSnippets = [
    'UNIVERSAL MOBILE VIEWPORT ADAPTATION FOR CORE ACTIVITY MANAGEMENT PAGES',
    'html body .activity-table',
    'html body .task-table',
    'html body .proposal-row',
    'html body .reviewer-note-box',
    'html body .rejection-reason-box',
    'html body form.filters',
    'html body .task-metric-grid',
    'html body .task-view-switcher',
    'html body .pagination'
];

foreach ($requiredCssSnippets as $snippet) {
    if (strpos($mainCss, $snippet) !== false) {
        echo "  [PASS] Found rule: '$snippet'\n";
    } else {
        echo "  [FAIL] Missing expected CSS snippet: '$snippet'\n";
        $allPassed = false;
    }
}

// 3. Verification of Zero Rigid Min-Width Conflicts
echo "\n3. Checking Responsive Containment on Modified Files...\n";
$facActivities = file_get_contents(__DIR__ . '/../faculty/activities.php');
if (strpos($facActivities, '@media (min-width: 768px)') !== false) {
    echo "  [PASS] faculty/activities.php scopes fixed column widths to min-width: 768px\n";
} else {
    echo "  [FAIL] faculty/activities.php does not scope fixed column widths\n";
    $allPassed = false;
}

$myTasks = file_get_contents(__DIR__ . '/../includes/my-tasks-template.php');
if (strpos($myTasks, 'class="tasks-table-wrap"') !== false) {
    echo "  [PASS] includes/my-tasks-template.php wraps task table in .tasks-table-wrap\n";
} else {
    echo "  [FAIL] includes/my-tasks-template.php missing .tasks-table-wrap\n";
    $allPassed = false;
}

echo "\n=======================================================\n";
if ($allPassed) {
    echo ">>> ALL LOCAL VERIFICATION CHECKS PASSED SUCCESSFULLY! <<<\n";
    exit(0);
} else {
    echo ">>> SOME VERIFICATION CHECKS FAILED! <<<\n";
    exit(1);
}
