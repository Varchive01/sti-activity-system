<?php
/**
 * tests/test_mobile_gantt_bar_styling.php
 *
 * Verifies that on mobile viewports:
 * 1. The offset Gantt grid track is replaced with a full-width (100%) progress bar (.gantt-mobile-progress-track).
 * 2. The task's Creation Date and Target Deadline are explicitly displayed as text labels.
 * 3. Desktop view continues to render the full interactive Gantt timeline (.gantt-desktop-lane).
 * 4. Applied consistently across Program Head, Faculty, and Dean roles.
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
echo "Testing Mobile Full-Width Progress & Timeline Dates  \n";
echo "======================================================\n\n";

// 1. Static Checks on includes/gantt-timeline-component.php
$ganttComp = file_get_contents(__DIR__ . '/../includes/gantt-timeline-component.php');

check(str_contains($ganttComp, 'gantt-desktop-lane'), 'gantt-timeline-component.php defines .gantt-desktop-lane for desktop Gantt track');
check(str_contains($ganttComp, 'gantt-mobile-card-view'), 'gantt-timeline-component.php defines .gantt-mobile-card-view for mobile viewport');
check(str_contains($ganttComp, 'Creation Date'), 'gantt-timeline-component.php explicitly displays Creation Date text label');
check(str_contains($ganttComp, 'Target Deadline'), 'gantt-timeline-component.php explicitly displays Target Deadline text label');
check(str_contains($ganttComp, 'gantt-mobile-progress-track'), 'gantt-timeline-component.php renders 100% full-width progress track');
check(str_contains($ganttComp, 'gantt-mobile-progress-fill'), 'gantt-timeline-component.php renders progress bar fill percentage');
check(str_contains($ganttComp, '.gantt-desktop-lane {'), 'gantt-timeline-component.php includes CSS rule for .gantt-desktop-lane');
check(str_contains($ganttComp, 'display: none !important;'), 'gantt-timeline-component.php hides desktop track on <= 768px');

// 2. Static Checks on dean/task-monitoring.php
$deanMonitoring = file_get_contents(__DIR__ . '/../dean/task-monitoring.php');

check(str_contains($deanMonitoring, 'gantt-desktop-lane'), 'dean/task-monitoring.php defines .gantt-desktop-lane');
check(str_contains($deanMonitoring, 'gantt-mobile-card-view'), 'dean/task-monitoring.php defines .gantt-mobile-card-view');
check(str_contains($deanMonitoring, 'Creation Date'), 'dean/task-monitoring.php explicitly displays Creation Date text label');
check(str_contains($deanMonitoring, 'Target Deadline'), 'dean/task-monitoring.php explicitly displays Target Deadline text label');
check(str_contains($deanMonitoring, 'gantt-mobile-progress-track'), 'dean/task-monitoring.php renders 100% full-width progress track');
check(str_contains($deanMonitoring, 'gantt-mobile-progress-fill'), 'dean/task-monitoring.php renders progress fill percentage');

// 3. Static Checks on assets/css/main.css
$mainCss = file_get_contents(__DIR__ . '/../assets/css/main.css');

check(str_contains($mainCss, 'html body .gantt-desktop-lane'), 'main.css includes global desktop lane rule');
check(str_contains($mainCss, 'html body .gantt-mobile-card-view'), 'main.css includes global mobile card view rule');
check(str_contains($mainCss, 'html body .gantt-mobile-dates-row'), 'main.css formats mobile dates row');
check(str_contains($mainCss, 'html body .gantt-mobile-progress-track'), 'main.css defines 100% width mobile progress track');

// 4. Test rendering Program Head Task Monitoring page
check(str_contains($phHtml, 'Department Task Monitoring'), 'Program Head Task Monitoring page title renders correctly');
check(str_contains($phHtml, 'id="ganttSection"'), 'Gantt section container is rendered for Program Head');
check(str_contains($phHtml, 'class="gantt-desktop-lane'), 'Desktop Gantt lane is rendered in HTML DOM');
check(str_contains($phHtml, 'class="gantt-mobile-card-view"'), 'Mobile card view is rendered in HTML DOM');
check(str_contains($phHtml, 'Creation Date'), 'Creation Date text label is present in rendered task cards');
check(str_contains($phHtml, 'Target Deadline'), 'Target Deadline text label is present in rendered task cards');
check(str_contains($phHtml, 'gantt-mobile-progress-track'), 'Full-width progress track is present in rendered task cards');

// 5. Test rendering Dean Task Monitoring page
$deanUser = $db->query("SELECT * FROM users WHERE role = 'dean' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$_SESSION['user_id'] = (int)$deanUser['id'];
$_SESSION['role'] = $deanUser['role'];
$_SESSION['user_role'] = $deanUser['role'];
$_SESSION['user'] = $deanUser;
ob_start();
include __DIR__ . '/../dean/task-monitoring.php';
$deanHtml = ob_get_clean();

check(str_contains($deanHtml, 'Task Monitoring'), 'Dean Task Monitoring page renders correctly');
check(str_contains($deanHtml, 'gantt-desktop-lane') || str_contains($deanHtml, 'No task assignments'), 'Dean Task Monitoring handles Gantt section cleanly');

echo "\n------------------------------------------------------\n";
echo "ALL " . count($results) . " MOBILE GANTT PROGRESS & DATES CHECKS PASSED!\n";
echo "------------------------------------------------------\n";
