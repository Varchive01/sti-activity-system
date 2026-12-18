<?php
/**
 * tests/seed_30_faculty_event.php
 * Idempotent test data seeder: ensures at least 30 active faculty accounts
 * and one approved event accommodating 30 faculty members simultaneously.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

$db = getDB();

// 1. Ensure at least 30 active faculty accounts
$activeFac = $db->query("SELECT id, name, department FROM users WHERE role = 'faculty' AND is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$needed = max(0, 30 - count($activeFac));
$depts = ['IT Department', 'THM Department', 'G.E. Department'];
$passHash = password_hash('StiTest2026!', PASSWORD_DEFAULT);

$insUser = $db->prepare("
    INSERT INTO users (name, email, password, role, must_change_password, department, is_active, created_at)
    VALUES (?, ?, ?, 'faculty', 0, ?, 1, NOW())
");

$createdUsers = 0;
for ($i = 1; $i <= $needed + 5; $i++) {
    if (count($activeFac) + $createdUsers >= 30) break;
    $email = sprintf('faculty.load%02d@sti.edu', $i);
    $chk = $db->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
    $chk->execute([$email]);
    if ($chk->fetchColumn()) continue;

    $name = sprintf('Test Faculty %02d', $i);
    $dept = $depts[($i - 1) % count($depts)];
    $insUser->execute([$name, $email, $passHash, $dept]);
    $createdUsers++;
}

$faculty30 = $db->query("SELECT id, name, department FROM users WHERE role = 'faculty' AND is_active = 1 ORDER BY id ASC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);

// 2. Ensure one approved event with 30 faculty assigned simultaneously
$eventTitle = '[TEST] Institutional Summit - 30 Faculty Concurrent Event';
$actStmt = $db->prepare("SELECT id FROM activities WHERE title = ? LIMIT 1");
$actStmt->execute([$eventTitle]);
$actId = (int)$actStmt->fetchColumn();

$leadId = (int)$faculty30[0]['id'];
if ($actId <= 0) {
    $insAct = $db->prepare("
        INSERT INTO activities (faculty_id, title, source, venue, event_date, end_date, start_time, end_time, status, rationale, created_at, submitted_at, approved_at)
        VALUES (?, ?, 'faculty', 'STI Marikina Auditorium', '2026-12-20', '2026-12-20', '08:00:00', '17:00:00', 'approved', 'Load verification event accommodating 30 faculty members simultaneously.', NOW(), NOW(), NOW())
    ");
    $insAct->execute([$leadId, $eventTitle]);
    $actId = (int)$db->lastInsertId();
}

$existingTaskUsers = $db->prepare("SELECT assigned_user_id FROM faculty_tasks WHERE activity_id = ?");
$existingTaskUsers->execute([$actId]);
$assignedIds = array_map('intval', $existingTaskUsers->fetchAll(PDO::FETCH_COLUMN));

$committees = ['Registration', 'Logistics & Venue', 'Technical & AV', 'Program & Hosting', 'Documentation', 'Safety & Marshals'];
$insTask = $db->prepare("
    INSERT INTO faculty_tasks (activity_id, assigned_user_id, faculty_name, committee, assigned_task, task_title, role_in_event, start_date, due_date, status, completion_pct, created_by, created_at)
    VALUES (?, ?, ?, ?, ?, ?, 'Committee Member', '2026-12-10', '2026-12-19', 'Pending', 0, ?, NOW())
");

$addedTasks = 0;
foreach ($faculty30 as $idx => $fac) {
    $uid = (int)$fac['id'];
    if (in_array($uid, $assignedIds, true)) continue;
    $comm = $committees[$idx % count($committees)];
    $taskTitle = "Coordinate {$comm} Station #" . ($idx + 1);
    $insTask->execute([$actId, $uid, $fac['name'], $comm, $taskTitle, $taskTitle, $leadId]);
    $addedTasks++;
}

$totalTasksOnEvent = (int)$db->query("SELECT COUNT(DISTINCT assigned_user_id) FROM faculty_tasks WHERE activity_id = {$actId}")->fetchColumn();
$totalActiveFaculty = (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'faculty' AND is_active = 1")->fetchColumn();

echo "Active Faculty Accounts: {$totalActiveFaculty}\n";
echo "Created New Test Accounts: {$createdUsers}\n";
echo "Test Event ID: {$actId} ({$eventTitle})\n";
echo "Distinct Faculty Assigned to Event #{$actId}: {$totalTasksOnEvent}\n";
echo "Newly Added Tasks: {$addedTasks}\n";
