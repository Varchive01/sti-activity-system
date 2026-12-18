<?php
/**
 * api/task-assignment.php
 *
 * REST API for Task & Role Assignment foundation.
 * Allows the faculty member leading an activity to assign work to specific people and committees.
 *
 * Authorization:
 * - Activity leader (faculty who owns the activity) can manage assignments (create, update, delete, update_status).
 * - Dean can view assignments.
 * - Admins (admin1, admin2) can view assignments according to existing activity access.
 * - Other faculty/unauthorized users are denied access (403).
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

startSession();
$user = currentUser();
if (empty($user['id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Authentication required']);
    exit;
}

$db = getDB();
if (function_exists('ensureManpowerMonitoringColumns')) {
    ensureManpowerMonitoringColumns($db);
}

// Read input from POST, JSON body, or GET
$rawInput = file_get_contents('php://input');
$jsonInput = json_decode($rawInput, true) ?: [];
$params = array_merge($_GET, $_POST, $jsonInput);

$action = trim($params['action'] ?? 'list');
$activityId = (int)($params['activity_id'] ?? 0);

if (!$activityId) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Missing required activity_id']);
    exit;
}

// Fetch activity and verify existence
$actStmt = $db->prepare("
    SELECT a.*, u.name as leader_name, u.email as leader_email, u.department as leader_dept
    FROM activities a
    JOIN users u ON a.faculty_id = u.id
    WHERE a.id = ?
");
$actStmt->execute([$activityId]);
$activity = $actStmt->fetch(PDO::FETCH_ASSOC);

if (!$activity) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Activity not found']);
    exit;
}

$isLeader = (in_array($user['role'], ['faculty', 'program_head'], true) && (int)$activity['faculty_id'] === (int)$user['id']);
$isDean = ($user['role'] === 'dean');
$isAdmin = in_array($user['role'], ['admin1', 'admin2']);

// Valid statuses definition
$validStatuses = ['Not Started', 'In Progress', 'Completed', 'Delayed'];

// Check Access
// Check Access
if (in_array($action, ['create', 'update', 'delete'])) {
    // Only the activity leader (or program head managing department activities) can manage task assignments
    $canManage = $isLeader || ($user['role'] === 'program_head' && canUserAccessActivity($activityId, 'modify', $user['id'], $user['role'], $user['dept']));
    if (!$canManage) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'Unauthorized: Only authorized leaders can manage assignments for this activity.'
        ]);
        exit;
    }
} elseif (in_array($action, ['verify_task', 'rate_personnel'], true)) {
    // Strictly only the Events Committee Head (admin2) can verify task completion and rate personnel performance
    if (($user['role'] ?? '') !== 'admin2') {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error'   => 'Unauthorized: Only the Events Committee Head can verify task completion and rate personnel performance.'
        ]);
        exit;
    }
} elseif ($action === 'save_milestones') {
    // Activity leader / Program head / Admin reviewer / Dean can update implementation milestones
    $canSaveMilestones = $isLeader
        || $isAdmin
        || $isDean
        || ($user['role'] === 'program_head' && canUserAccessActivity($activityId, 'modify', $user['id'], $user['role'], $user['dept']));
    if (!$canSaveMilestones) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error'   => 'Unauthorized: Only authorized monitoring teams or leaders can update this record.'
        ]);
        exit;
    }
} elseif ($action === 'update_status') {
    // Activity leader, department Program Head, or the assigned member can update task status
    $canManageActivity = $isLeader || ($user['role'] === 'program_head' && canUserAccessActivity($activityId, 'modify', $user['id'], $user['role'], $user['dept']));
    if (!$canManageActivity) {
        if (!in_array($user['role'], ['faculty', 'program_head', 'admin1', 'admin2'], true)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error' => 'Unauthorized: Only assigned members can update task status.'
            ]);
            exit;
        }

        $targetTaskId = (int)($params['id'] ?? $params['task_id'] ?? 0);
        if (!$targetTaskId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Missing task ID.']);
            exit;
        }

        $chkTaskAssigned = $db->prepare("SELECT assigned_user_id FROM faculty_tasks WHERE id = ? AND activity_id = ?");
        $chkTaskAssigned->execute([$targetTaskId, $activityId]);
        $taskAssignedUserId = $chkTaskAssigned->fetchColumn();

        if ($taskAssignedUserId === false) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Task assignment not found.']);
            exit;
        }

        if ((int)$taskAssignedUserId !== (int)$user['id']) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error' => 'Unauthorized: You can only update the status of tasks assigned to you.'
            ]);
            exit;
        }
    }
} else {
    // Read access check
    if (!canUserAccessActivity($activityId, 'view', $user['id'], $user['role'], $user['dept'])) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'Unauthorized: You do not have access to view assignments for this activity.'
        ]);
        exit;
    }
}

// Helper to sanitize text
function cleanText(?string $val): string {
    return trim($val ?? '');
}

// ACTION: LIST
if ($action === 'list') {
    $tasksStmt = $db->prepare("
        SELECT ft.*, 
               u.name as assigned_user_name, 
               u.email as assigned_user_email,
               u.department as assigned_user_dept,
               cb.name as creator_name
        FROM faculty_tasks ft
        LEFT JOIN users u ON ft.assigned_user_id = u.id
        LEFT JOIN users cb ON ft.created_by = cb.id
        WHERE ft.activity_id = ?
        ORDER BY ft.id ASC
    ");
    $tasksStmt->execute([$activityId]);
    $rawTasks = $tasksStmt->fetchAll(PDO::FETCH_ASSOC);

    $tasks = [];
    foreach ($rawTasks as $t) {
        $tasks[] = [
            'id' => (int)$t['id'],
            'activity_id' => (int)$t['activity_id'],
            'task_title' => cleanText($t['task_title'] ?: $t['assigned_task']),
            'task_description' => cleanText($t['task_description'] ?: $t['contribution_desc']),
            'committee' => cleanText($t['committee']),
            'assigned_user_id' => $t['assigned_user_id'] ? (int)$t['assigned_user_id'] : null,
            'assigned_member' => cleanText($t['assigned_user_name'] ?: $t['faculty_name']),
            'assigned_user_name' => cleanText($t['assigned_user_name']),
            'role' => cleanText($t['role_in_event']),
            'due_date' => $t['due_date'] ? date('Y-m-d', strtotime($t['due_date'])) : null,
            'status' => in_array($t['status'], $validStatuses) ? $t['status'] : 'Not Started',
            'completion_pct' => (int)($t['completion_pct'] ?? 0),
            'created_by' => $t['created_by'] ? (int)$t['created_by'] : null,
            'creator_name' => cleanText($t['creator_name']),
            'verified_by_head' => (int)($t['verified_by_head'] ?? 0),
            'verified_at' => $t['verified_at'] ?? null,
            'verification_status' => $t['verification_status'] ?? 'pending',
            'performance_rating' => isset($t['performance_rating']) && $t['performance_rating'] !== null ? (int)$t['performance_rating'] : null,
            'performance_remarks' => cleanText($t['performance_remarks'] ?? ''),
            'created_at' => $t['created_at'],
            'updated_at' => $t['updated_at']
        ];
    }

    // Available users for assignment dropdown
    $usersStmt = $db->query("SELECT id, name, email, role, department FROM users WHERE role IN ('faculty','admin1','admin2') ORDER BY name ASC");
    $systemUsers = $usersStmt->fetchAll(PDO::FETCH_ASSOC);

    // Available manpower from this activity
    $mpStmt = $db->prepare("SELECT role, assigned_person, type FROM manpower WHERE activity_id = ?");
    $mpStmt->execute([$activityId]);
    $manpowerPeople = $mpStmt->fetchAll(PDO::FETCH_ASSOC);

    // Available standard committees
    $standardCommittees = [
        'Events Committee',
        'Technical & Logistics Committee',
        'Registration & Ushering Committee',
        'Program & Stage Committee',
        'Documentation & Media Committee',
        'Health & Safety Committee',
        'Finance & Materials Committee',
        'Student Organization',
        'IT Department'
    ];

    echo json_encode([
        'success' => true,
        'activity' => [
            'id' => (int)$activity['id'],
            'title' => $activity['title'],
            'status' => $activity['status'],
            'event_date' => $activity['event_date'],
            'leader_id' => (int)$activity['faculty_id'],
            'leader_name' => $activity['leader_name'],
            'leader_email' => $activity['leader_email'],
            'leader_dept' => $activity['leader_dept'],
            'can_manage' => $isLeader
        ],
        'tasks' => $tasks,
        'available_users' => $systemUsers,
        'available_manpower' => $manpowerPeople,
        'available_committees' => $standardCommittees,
        'valid_statuses' => $validStatuses
    ]);
    exit;
}

// ACTION: CREATE
if ($action === 'create') {
    $taskTitle = cleanText($params['task_title'] ?? $params['assigned_task'] ?? '');
    if ($taskTitle === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Task title is required.']);
        exit;
    }

    $taskDesc = cleanText($params['task_description'] ?? $params['contribution_desc'] ?? '');
    $committee = cleanText($params['committee'] ?? '');
    $role = cleanText($params['role'] ?? $params['role_in_event'] ?? '');
    $assignedUserId = !empty($params['assigned_user_id']) ? (int)$params['assigned_user_id'] : null;
    $assignedMember = cleanText($params['assigned_member'] ?? $params['faculty_name'] ?? '');

    // If user ID provided, get user name
    if ($assignedUserId) {
        $uCheck = $db->prepare("SELECT name FROM users WHERE id = ?");
        $uCheck->execute([$assignedUserId]);
        $uName = $uCheck->fetchColumn();
        if ($uName) {
            $assignedMember = $uName;
        } else {
            $assignedUserId = null;
        }
    } elseif ($assignedMember !== '') {
        // Try to match with registered user
        $uMatch = $db->prepare("SELECT id FROM users WHERE LOWER(name) = LOWER(?) LIMIT 1");
        $uMatch->execute([$assignedMember]);
        $matchedId = $uMatch->fetchColumn();
        if ($matchedId) {
            $assignedUserId = (int)$matchedId;
        }
    }

    $dueDate = !empty($params['due_date']) ? date('Y-m-d', strtotime($params['due_date'])) : null;
    $status = cleanText($params['status'] ?? 'Not Started');
    if (!in_array($status, $validStatuses)) {
        $status = 'Not Started';
    }

    $insertStmt = $db->prepare("
        INSERT INTO faculty_tasks (
            activity_id, assigned_user_id, faculty_name, committee,
            assigned_task, task_title, contribution_desc, task_description,
            role_in_event, due_date, status, created_by
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $insertStmt->execute([
        $activityId,
        $assignedUserId,
        $assignedMember ?: null,
        $committee ?: null,
        $taskTitle,
        $taskTitle,
        $taskDesc ?: null,
        $taskDesc ?: null,
        $role ?: null,
        $dueDate,
        $status,
        $user['id']
    ]);

    $newTaskId = (int)$db->lastInsertId();

    if ($assignedUserId) {
        sendTaskAssignmentNotification($db, $assignedUserId, $activityId, $taskTitle, $dueDate);
    }

    echo json_encode([
        'success' => true,
        'message' => 'Task assignment created successfully.',
        'task_id' => $newTaskId,
        'task' => [
            'id' => $newTaskId,
            'activity_id' => $activityId,
            'task_title' => $taskTitle,
            'task_description' => $taskDesc,
            'committee' => $committee,
            'assigned_user_id' => $assignedUserId,
            'assigned_member' => $assignedMember,
            'role' => $role,
            'due_date' => $dueDate,
            'status' => $status,
            'created_by' => $user['id'],
            'created_at' => date('Y-m-d H:i:s')
        ]
    ]);
    exit;
}

// ACTION: UPDATE
if ($action === 'update') {
    $taskId = (int)($params['id'] ?? $params['task_id'] ?? 0);
    if (!$taskId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing task ID.']);
        exit;
    }

    // Verify task exists and belongs to this activity
    $checkTask = $db->prepare("SELECT id, assigned_user_id FROM faculty_tasks WHERE id = ? AND activity_id = ?");
    $checkTask->execute([$taskId, $activityId]);
    $existingTask = $checkTask->fetch(PDO::FETCH_ASSOC);
    if (!$existingTask) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Task assignment not found for this activity.']);
        exit;
    }
    $prevAssignee = $existingTask['assigned_user_id'] ? (int)$existingTask['assigned_user_id'] : null;

    $taskTitle = cleanText($params['task_title'] ?? $params['assigned_task'] ?? '');
    if ($taskTitle === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Task title is required.']);
        exit;
    }

    $taskDesc = cleanText($params['task_description'] ?? $params['contribution_desc'] ?? '');
    $committee = cleanText($params['committee'] ?? '');
    $role = cleanText($params['role'] ?? $params['role_in_event'] ?? '');
    $assignedUserId = !empty($params['assigned_user_id']) ? (int)$params['assigned_user_id'] : null;
    $assignedMember = cleanText($params['assigned_member'] ?? $params['faculty_name'] ?? '');

    if ($assignedUserId) {
        $uCheck = $db->prepare("SELECT name FROM users WHERE id = ?");
        $uCheck->execute([$assignedUserId]);
        $uName = $uCheck->fetchColumn();
        if ($uName) {
            $assignedMember = $uName;
        } else {
            $assignedUserId = null;
        }
    } elseif ($assignedMember !== '') {
        $uMatch = $db->prepare("SELECT id FROM users WHERE LOWER(name) = LOWER(?) LIMIT 1");
        $uMatch->execute([$assignedMember]);
        $matchedId = $uMatch->fetchColumn();
        if ($matchedId) {
            $assignedUserId = (int)$matchedId;
        }
    }

    $dueDate = !empty($params['due_date']) ? date('Y-m-d', strtotime($params['due_date'])) : null;
    $status = cleanText($params['status'] ?? 'Not Started');
    if (!in_array($status, $validStatuses)) {
        $status = 'Not Started';
    }

    $updateStmt = $db->prepare("
        UPDATE faculty_tasks SET
            assigned_user_id = ?,
            faculty_name = ?,
            committee = ?,
            assigned_task = ?,
            task_title = ?,
            contribution_desc = ?,
            task_description = ?,
            role_in_event = ?,
            due_date = ?,
            status = ?
        WHERE id = ? AND activity_id = ?
    ");

    $updateStmt->execute([
        $assignedUserId,
        $assignedMember ?: null,
        $committee ?: null,
        $taskTitle,
        $taskTitle,
        $taskDesc ?: null,
        $taskDesc ?: null,
        $role ?: null,
        $dueDate,
        $status,
        $taskId,
        $activityId
    ]);

    // Check task progress reminders
    checkTaskProgressReminders($db, null, null, $activityId);

    // Notify new assignee if task was newly assigned or reassigned
    if ($assignedUserId && $assignedUserId !== $prevAssignee) {
        sendTaskAssignmentNotification($db, $assignedUserId, $activityId, $taskTitle, $dueDate);
    }

    echo json_encode([
        'success' => true,
        'message' => 'Task assignment updated successfully.',
        'task' => [
            'id' => $taskId,
            'activity_id' => $activityId,
            'task_title' => $taskTitle,
            'task_description' => $taskDesc,
            'committee' => $committee,
            'assigned_user_id' => $assignedUserId,
            'assigned_member' => $assignedMember,
            'role' => $role,
            'due_date' => $dueDate,
            'status' => $status
        ]
    ]);
    exit;
}

// ACTION: UPDATE STATUS
if ($action === 'update_status') {
    $taskId = (int)($params['id'] ?? $params['task_id'] ?? 0);
    if (!$taskId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing task ID.']);
        exit;
    }

    $newStatus = cleanText($params['status'] ?? '');
    if (!in_array($newStatus, $validStatuses)) {
        http_response_code(400);
        echo json_encode([
            'success' => false, 
            'error' => 'Invalid status. Allowed values: ' . implode(', ', $validStatuses)
        ]);
        exit;
    }

    if ($isLeader) {
        if ($newStatus === 'Completed') {
            $statusStmt = $db->prepare("UPDATE faculty_tasks SET status = ?, completion_pct = 100 WHERE id = ? AND activity_id = ?");
        } elseif ($newStatus === 'Not Started') {
            $statusStmt = $db->prepare("UPDATE faculty_tasks SET status = ?, completion_pct = 0 WHERE id = ? AND activity_id = ?");
        } else {
            $statusStmt = $db->prepare("UPDATE faculty_tasks SET status = ? WHERE id = ? AND activity_id = ?");
        }
    } else {
        // Assigned faculty updates status without modifying reviewer-controlled completion percentage
        $statusStmt = $db->prepare("UPDATE faculty_tasks SET status = ? WHERE id = ? AND activity_id = ?");
    }
    $statusStmt->execute([$newStatus, $taskId, $activityId]);

    if ($statusStmt->rowCount() === 0) {
        // Confirm task exists
        $c = $db->prepare("SELECT id, status FROM faculty_tasks WHERE id = ? AND activity_id = ?");
        $c->execute([$taskId, $activityId]);
        $curr = $c->fetch(PDO::FETCH_ASSOC);
        if (!$curr) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Task assignment not found.']);
            exit;
        }
    }

    if ($newStatus !== 'Completed') {
        $db->prepare("DELETE FROM task_reminder_logs WHERE task_id = ? AND reminder_type = 'completed'")->execute([$taskId]);
    }

    // Check task progress reminders
    checkTaskProgressReminders($db, null, null, $activityId);

    echo json_encode([
        'success' => true,
        'message' => "Task status updated to {$newStatus}.",
        'task_id' => $taskId,
        'status' => $newStatus
    ]);
    exit;
}

// ACTION: DELETE
if ($action === 'delete') {
    $taskId = (int)($params['id'] ?? $params['task_id'] ?? 0);
    if (!$taskId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing task ID.']);
        exit;
    }

    $delStmt = $db->prepare("DELETE FROM faculty_tasks WHERE id = ? AND activity_id = ?");
    $delStmt->execute([$taskId, $activityId]);

    if ($delStmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Task assignment not found or already deleted.']);
        exit;
    }

    $db->prepare("DELETE FROM task_reminder_logs WHERE task_id = ?")->execute([$taskId]);

    echo json_encode([
        'success' => true,
        'message' => 'Task assignment removed successfully.'
    ]);
    exit;
}

// ACTION: VERIFY TASK & RATE PERSONNEL PERFORMANCE (Phase 3)
if ($action === 'verify_task') {
    $taskId = (int)($params['id'] ?? $params['task_id'] ?? 0);
    if (!$taskId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing task ID.']);
        exit;
    }

    $verStatus = cleanText($params['verification_status'] ?? 'verified_correct');
    if (!in_array($verStatus, ['pending', 'verified_correct', 'needs_correction'], true)) {
        $verStatus = 'verified_correct';
    }
    $verifiedByHead = ($verStatus === 'verified_correct') ? 1 : 0;
    $perfRating = isset($params['performance_rating']) && $params['performance_rating'] !== ''
        ? max(1, min(5, (int)$params['performance_rating']))
        : null;
    $perfRemarks = cleanText($params['performance_remarks'] ?? '');

    if ($verStatus === 'verified_correct') {
        $stmt = $db->prepare("
            UPDATE faculty_tasks
            SET verified_by_head = 1,
                verified_at = NOW(),
                verification_status = 'verified_correct',
                status = 'Completed',
                completion_pct = 100,
                performance_rating = ?,
                performance_remarks = ?
            WHERE id = ? AND activity_id = ?
        ");
        $stmt->execute([$perfRating, $perfRemarks ?: null, $taskId, $activityId]);
    } else {
        $stmt = $db->prepare("
            UPDATE faculty_tasks
            SET verified_by_head = ?,
                verified_at = NOW(),
                verification_status = ?,
                performance_rating = ?,
                performance_remarks = ?
            WHERE id = ? AND activity_id = ?
        ");
        $stmt->execute([$verifiedByHead, $verStatus, $perfRating, $perfRemarks ?: null, $taskId, $activityId]);
    }

    echo json_encode([
        'success'             => true,
        'message'             => 'Task verification and personnel performance rating saved.',
        'task_id'             => $taskId,
        'verification_status' => $verStatus,
        'verified_by_head'    => $verifiedByHead,
        'performance_rating'  => $perfRating,
        'performance_remarks' => $perfRemarks,
    ]);
    exit;
}

// ACTION: RATE PERSONNEL / MANPOWER RESPONSIBILITY FULFILLMENT (Strictly admin2)
if ($action === 'rate_personnel') {
    $mpId = (int)($params['id'] ?? $params['manpower_id'] ?? 0);
    if (!$mpId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing manpower personnel ID.']);
        exit;
    }

    $fulStatus = cleanText($params['fulfillment_status'] ?? 'fulfilled');
    if (!in_array($fulStatus, ['pending', 'fulfilled', 'partially_fulfilled', 'not_fulfilled'], true)) {
        $fulStatus = 'fulfilled';
    }
    $verifiedByHead = ($fulStatus === 'fulfilled') ? 1 : 0;
    $perfRating = isset($params['performance_rating']) && $params['performance_rating'] !== ''
        ? max(1, min(5, (int)$params['performance_rating']))
        : 5;
    $perfRemarks = cleanText($params['performance_remarks'] ?? '');

    $stmt = $db->prepare("
        UPDATE manpower
        SET verified_by_head = ?,
            verified_at = NOW(),
            fulfillment_status = ?,
            performance_rating = ?,
            performance_remarks = ?
        WHERE id = ? AND activity_id = ?
    ");
    $stmt->execute([$verifiedByHead, $fulStatus, $perfRating, $perfRemarks ?: null, $mpId, $activityId]);

    if ($stmt->rowCount() === 0) {
        $chkMp = $db->prepare("SELECT id FROM manpower WHERE id = ? AND activity_id = ?");
        $chkMp->execute([$mpId, $activityId]);
        if (!$chkMp->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Personnel entry not found for this activity.']);
            exit;
        }
    }

    echo json_encode([
        'success'             => true,
        'message'             => 'Personnel responsibility fulfillment rating saved.',
        'manpower_id'         => $mpId,
        'fulfillment_status'  => $fulStatus,
        'verified_by_head'    => $verifiedByHead,
        'performance_rating'  => $perfRating,
        'performance_remarks' => $perfRemarks,
    ]);
    exit;
}

// ACTION: SAVE IMPLEMENTATION MILESTONES (Panel 1 Module 4.3)
if ($action === 'save_milestones') {
    $milestones = isset($params['milestones']) && is_array($params['milestones']) ? $params['milestones'] : [];
    $jsonStr = json_encode($milestones, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $db->prepare("UPDATE activities SET implementation_milestones_json = ? WHERE id = ?")->execute([$jsonStr, $activityId]);
    if (function_exists('logSystemAuditEvent')) {
        logSystemAuditEvent('milestone_tracker', 'update_implementation_milestones', "Updated Pre-Activity, On-the-Day, and Post-Activity compliance milestones for Activity #{$activityId}");
    }
    echo json_encode([
        'success'    => true,
        'message'    => 'Implementation compliance milestones saved.',
        'milestones' => $milestones,
    ]);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => "Unknown action '{$action}'."]);
