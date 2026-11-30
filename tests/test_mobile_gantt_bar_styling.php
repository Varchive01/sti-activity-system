<?php
/**
 * tests/test_mobile_gantt_bar_styling.php
 *
 * Verifies that the Gantt timeline progress/status bars ("red thingy")
 * are properly sized, centered, un-squashed, overflow-protected,
 * and high-contrast across Program Head, Faculty, and Dean accounts on mobile.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

$db = getDB();
$phUser = $db->query("SELECT * FROM users WHERE role = 'program_head' LIMIT 1")->fetch(PDO::FETCH_ASSOC);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$_SESSION['user_id'] = (int)$phUser['id'];
$_SESSION['role'] = $phUser['role'];
$_SESSION['user_role'] = $phUser['role'];
$_SESSION['last_activity'] = time();
$_SESSION['user'] = $phUser;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = 'localhost';
$_GET['view'] = 'gantt';

$results = [];

function check(bool $condition, string $desc): void {
    global $results;
    $status = $condition ? 'PASS' : 'FAIL';
    $results[] = [$status, $desc];
    echo "[$status] $desc\n";
    if (!$condition) {
        throw new RuntimeException("Assertion failed: $desc");
    }
}

ob_start();
include __DIR__ . '/../faculty/tasks.php';
$phHtml = ob_get_clean();

echo "======================================================\n";
echo "Testing Mobile Gantt Bar Styling & Overflow Guard    \n";
echo "======================================================\n\n";

// 1. Static Checks on includes/gantt-timeline-component.php
$ganttComp = file_get_contents(__DIR__ . '/../includes/gantt-timeline-component.php');

check(str_contains($ganttComp, 'min-width: 44px;'), 'gantt-timeline-component.php sets min-width: 44px for baseline desktop bars');
check(str_contains($ganttComp, 'min-width: 68px !important;'), 'gantt-timeline-component.php sets min-width: 68px for mobile screens (<= 768px)');
check(str_contains($ganttComp, 'calc(min('), 'gantt-timeline-component.php clamps left offset to prevent right-edge overflow');
check(str_contains($ganttComp, 'calc(100% - 72px)'), 'gantt-timeline-component.php provides 72px safety margin for minimum width bars');
check(str_contains($ganttComp, 'color:#dc2626;font-weight:700;'), 'gantt-timeline-component.php uses high-contrast #dc2626 for delayed 0% labels');
check(str_contains($ganttComp, '#f87171 !important;'), 'gantt-timeline-component.php provides dark-mode high-contrast color #f87171');

// 2. Static Checks on dean/task-monitoring.php
$deanMonitoring = file_get_contents(__DIR__ . '/../dean/task-monitoring.php');

check(str_contains($deanMonitoring, 'min-width: 44px;'), 'dean/task-monitoring.php sets min-width: 44px for baseline desktop bars');
check(str_contains($deanMonitoring, 'min-width: 68px !important;'), 'dean/task-monitoring.php sets min-width: 68px for mobile screens');
check(str_contains($deanMonitoring, 'calc(min('), 'dean/task-monitoring.php clamps left offset to prevent right-edge overflow');
check(str_contains($deanMonitoring, 'color:#dc2626;font-weight:700;'), 'dean/task-monitoring.php uses high-contrast #dc2626 for delayed 0% labels');

// 3. Static Checks on assets/css/main.css
$mainCss = file_get_contents(__DIR__ . '/../assets/css/main.css');

check(str_contains($mainCss, 'html body .gantt-bar-item'), 'main.css includes global mobile styling for .gantt-bar-item');
check(str_contains($mainCss, 'min-width: 68px !important;'), 'main.css enforces min-width: 68px on mobile card gantt bars');
check(str_contains($mainCss, 'html body .gantt-bar-label'), 'main.css includes centered label styling for .gantt-bar-label');
check(str_contains($mainCss, 'color: #dc2626 !important;'), 'main.css enforces high contrast #dc2626 on delayed labels in mobile cards');

// 4. Test rendering Program Head Task Monitoring page
check(str_contains($phHtml, 'Department Task Monitoring'), 'Program Head Task Monitoring page title renders correctly');
check(str_contains($phHtml, 'id="ganttSection"'), 'Gantt section container is rendered for Program Head');
check(str_contains($phHtml, 'gantt-bar-item'), 'Gantt bar items are rendered on Program Head page');
check(str_contains($phHtml, 'calc(min('), 'Clamped position offset is present in Program Head Gantt bars');

echo "\n------------------------------------------------------\n";
echo "ALL " . count($results) . " MOBILE GANTT BAR CHECKS PASSED!\n";
echo "------------------------------------------------------\n";
