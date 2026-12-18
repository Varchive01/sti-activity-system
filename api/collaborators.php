<?php
/**
 * api/collaborators.php
 *
 * REST API for proposal collaborator management and contribution history.
 * Supports list, add, remove, and available faculty search.
 */

header('Content-Type: application/json; charset=UTF-8');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('faculty', 'program_head', 'dean', 'admin1', 'admin2');

$user = currentUser();
$db   = getDB();

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? $_POST['action'] ?? 'list';
$activityId = (int)($_GET['activity_id'] ?? $_POST['activity_id'] ?? 0);
$sessionToken = trim($_GET['session_token'] ?? $_POST['session_token'] ?? '');

if ($activityId <= 0 && $sessionToken === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid or missing activity ID or session token.']);
    exit;
}

// Ensure session is started and temporary workspace initialized if session_token is provided
if ($sessionToken !== '') {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (!isset($_SESSION['temp_collaborators'][$sessionToken]) || !is_array($_SESSION['temp_collaborators'][$sessionToken])) {
        $_SESSION['temp_collaborators'][$sessionToken] = [];
    }
}

// Action: list
if ($action === 'list') {
    // Temporary workspace handling for new proposals
    if ($activityId <= 0 && $sessionToken !== '') {
        $ownerItem = [
            'id'          => 0,
            'user_id'     => (int)$user['id'],
            'name'        => $user['name'],
            'email'       => $user['email'] ?? '',
            'department'  => $user['dept'] ?? $user['department'] ?? '',
            'system_role' => $user['role'],
            'role'        => 'owner',
            'role_label'  => formatCollaboratorRole('owner'),
            'added_by'    => (int)$user['id'],
            'added_at'    => date('Y-m-d H:i:s'),
            'is_owner'    => true,
            'can_remove'  => false,
            'status'      => 'active'
        ];
        $userKey = function_exists('cleanFacultyNameKey') ? cleanFacultyNameKey((string)($user['name'] ?? '')) : strtolower(trim((string)($user['name'] ?? '')));
        $staged = [];
        foreach (array_values($_SESSION['temp_collaborators'][$sessionToken]) as $sc) {
            $scUid = (int)($sc['user_id'] ?? 0);
            $scKey = function_exists('cleanFacultyNameKey') ? cleanFacultyNameKey((string)($sc['name'] ?? '')) : strtolower(trim((string)($sc['name'] ?? '')));
            if ($scUid === (int)$user['id'] || ($userKey !== '' && $scKey === $userKey)) continue;
            $scRole = strtolower(trim((string)($sc['role'] ?? 'contributor')));
            if ($scRole === 'owner' || $scRole === '') $scRole = 'contributor';
            $sc['role']       = $scRole;
            $sc['role_label'] = formatCollaboratorRole($scRole);
            $sc['is_owner']   = false;
            $sc['can_remove'] = true;
            $staged[] = $sc;
        }
        echo json_encode([
            'success'            => true,
            'activity_id'        => 0,
            'session_token'      => $sessionToken,
            'is_temp'            => true,
            'is_owner'           => true,
            'can_manage'         => true,
            'current_user_id'    => (int)$user['id'],
            'owner'              => $ownerItem,
            'collaborator_count' => count($staged),
            'staged_count'       => count($staged),
            'collaborators'      => $staged,
            'contribution_logs'  => []
        ]);
        exit;
    }
    if (!canUserAccessActivity($activityId, 'view', $user['id'], $user['role'], $user['dept'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Access denied: You cannot view collaborators for this proposal.']);
        exit;
    }

    $actStmt = $db->prepare("SELECT id, faculty_id, status FROM activities WHERE id = ? LIMIT 1");
    $actStmt->execute([$activityId]);
    $activity = $actStmt->fetch(PDO::FETCH_ASSOC);

    if (!$activity) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Activity proposal not found.']);
        exit;
    }

    $isOwner = ((int)$activity['faculty_id'] === (int)$user['id']);
    $isEditable = function_exists('isProposalEditableStatus')
        ? isProposalEditableStatus($activity['status'] ?? '')
        : in_array(strtolower(trim((string)($activity['status'] ?? ''))), ['draft', 'returned_for_revision', 'submitted', ''], true);
    $canManage = ($isOwner || in_array($user['role'], ['program_head', 'dean', 'admin1', 'admin2'], true)) && $isEditable;

    $ownerInfo = null;
    try {
        $owStmt = $db->prepare("SELECT id, name, email, department, role FROM users WHERE id = ? LIMIT 1");
        $owStmt->execute([(int)$activity['faculty_id']]);
        if ($ow = $owStmt->fetch(PDO::FETCH_ASSOC)) {
            $ownerInfo = [
                'id'          => 0,
                'user_id'     => (int)$ow['id'],
                'name'        => $ow['name'],
                'email'       => $ow['email'] ?? '',
                'department'  => $ow['department'] ?? '',
                'system_role' => $ow['role'] ?? 'faculty',
                'role'        => 'owner',
                'role_label'  => 'Proposal Owner',
                'is_owner'    => true,
                'can_remove'  => false,
                'status'      => 'active'
            ];
        }
    } catch (\Throwable $e) {}

    $collaborators = getProposalCollaborators($activityId, $db, false);
    $logs = getProposalContributionLogs($activityId, 30, $db);
    foreach ($logs as &$logItem) {
        $ts = !empty($logItem['created_at']) ? strtotime($logItem['created_at']) : false;
        $logItem['formatted_time'] = $ts ? date('M j, Y • g:i A', $ts) : '—';
        $logItem['iso_time']       = $ts ? date('c', $ts) : '';
        $logItem['action_label']   = ucwords(str_replace('_', ' ', (string)($logItem['action'] ?? '')));
        $logItem['role_display']   = $logItem['role_label'] ?? formatCollaboratorRole($logItem['user_role'] ?? 'contributor');
    }
    unset($logItem);

    $pendingJoinReqs = ($isOwner && function_exists('getProposalJoinRequests'))
        ? getProposalJoinRequests($db, $activityId, 'pending')
        : [];

    echo json_encode([
        'success'               => true,
        'activity_id'           => $activityId,
        'status'                => $activity['status'],
        'is_editable'           => $isEditable,
        'is_owner'              => $isOwner,
        'can_manage'            => $canManage,
        'current_user_id'       => (int)$user['id'],
        'owner'                 => $ownerInfo,
        'collaborator_count'    => count($collaborators),
        'collaborators'         => $collaborators,
        'pending_join_requests' => $pendingJoinReqs,
        'contribution_logs'     => $logs
    ]);
    exit;
}

// Action: add
if ($action === 'add') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed. Use POST.']);
        exit;
    }

    $targetUserId = (int)($_POST['user_id'] ?? 0);
    $collabRole   = trim($_POST['role'] ?? 'contributor');

    if ($targetUserId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Please select a valid faculty member.']);
        exit;
    }

    // Temporary workspace handling for new proposals
    if ($activityId <= 0 && $sessionToken !== '') {
        $uStmt = $db->prepare("SELECT id, name, email, department, role FROM users WHERE id = ? LIMIT 1");
        $uStmt->execute([$targetUserId]);
        $targetUser = $uStmt->fetch(PDO::FETCH_ASSOC);

        if (!$targetUser) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Selected faculty member not found.']);
            exit;
        }

        $targetKey = function_exists('cleanFacultyNameKey') ? cleanFacultyNameKey($targetUser['name']) : strtolower(trim($targetUser['name']));
        $userKey = function_exists('cleanFacultyNameKey') ? cleanFacultyNameKey($user['name']) : strtolower(trim($user['name']));

        if ($targetUserId === (int)$user['id'] || ($targetKey !== '' && $targetKey === $userKey)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'You cannot add yourself as a collaborator. You are already the proposal owner.']);
            exit;
        }

        if (in_array(strtolower(trim($collabRole)), ['can_edit', 'editor', 'co_author', 'co-author'], true)) {
            $collabRole = 'co_author';
        } else {
            $collabRole = 'contributor';
        }

        if (isset($_SESSION['temp_collaborators'][$sessionToken][$targetUserId])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Faculty member is already added to this proposal session.']);
            exit;
        }

        if ($targetKey !== '') {
            foreach ($_SESSION['temp_collaborators'][$sessionToken] as $staged) {
                $stagedKey = function_exists('cleanFacultyNameKey') ? cleanFacultyNameKey($staged['name'] ?? '') : '';
                if ($stagedKey !== '' && $stagedKey === $targetKey) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'Faculty member is already added to this proposal session.']);
                    exit;
                }
            }
        }

        if (!$targetUser) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Selected faculty member not found.']);
            exit;
        }

        if (!in_array($targetUser['role'], ['faculty', 'program_head', 'admin1', 'admin2'], true)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Only faculty members and program heads can be added as proposal collaborators.']);
            exit;
        }

        $roleLabel = formatCollaboratorRole($collabRole);
        $_SESSION['temp_collaborators'][$sessionToken][$targetUserId] = [
            'id'          => 0,
            'user_id'     => (int)$targetUser['id'],
            'name'        => $targetUser['name'],
            'email'       => $targetUser['email'] ?? '',
            'department'  => $targetUser['department'] ?? '',
            'system_role' => $targetUser['role'],
            'role'        => $collabRole,
            'role_label'  => $roleLabel,
            'added_by'    => (int)$user['id'],
            'added_at'    => date('Y-m-d H:i:s'),
            'is_owner'    => false,
            'can_remove'  => true,
            'status'      => 'active'
        ];

        echo json_encode([
            'success'    => true,
            'message'    => "Successfully added {$targetUser['name']} as {$roleLabel}.",
            'user_id'    => $targetUserId,
            'name'       => $targetUser['name'],
            'role'       => $collabRole,
            'role_label' => $roleLabel
        ]);
        exit;
    }

    $result = addProposalCollaborator($activityId, $targetUserId, $collabRole, (int)$user['id'], $db);

    if (!$result['success']) {
        http_response_code(400);
        echo json_encode($result);
        exit;
    }

    echo json_encode($result);
    exit;
}

// Action: update_role
if ($action === 'update_role') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed. Use POST.']);
        exit;
    }

    $targetUserId = (int)($_POST['user_id'] ?? 0);
    $collabRole   = trim($_POST['role'] ?? 'contributor');

    if ($targetUserId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid collaborator user ID.']);
        exit;
    }

    $roleNorm = strtolower($collabRole);
    $cleanRole = in_array($roleNorm, ['can_edit', 'editor', 'co_author', 'co-author'], true)
        ? 'co_author'
        : 'contributor';
    $roleLabel = formatCollaboratorRole($cleanRole);

    if ($activityId <= 0 && $sessionToken !== '') {
        if (isset($_SESSION['temp_collaborators'][$sessionToken][$targetUserId])) {
            $_SESSION['temp_collaborators'][$sessionToken][$targetUserId]['role'] = $cleanRole;
            $_SESSION['temp_collaborators'][$sessionToken][$targetUserId]['role_label'] = $roleLabel;
            $targetName = $_SESSION['temp_collaborators'][$sessionToken][$targetUserId]['name'] ?? 'Collaborator';
            echo json_encode([
                'success'    => true,
                'message'    => "Updated {$targetName}'s role to {$roleLabel}.",
                'user_id'    => $targetUserId,
                'name'       => $targetName,
                'role'       => $cleanRole,
                'role_label' => $roleLabel
            ]);
            exit;
        }

        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Collaborator not found in draft session.']);
        exit;
    }

    $result = updateProposalCollaboratorRole($activityId, $targetUserId, $cleanRole, (int)$user['id'], $db);
    if (!$result['success']) {
        http_response_code(400);
        echo json_encode($result);
        exit;
    }

    echo json_encode($result);
    exit;
}

// Action: remove
if ($action === 'remove') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed. Use POST.']);
        exit;
    }

    $targetUserId = (int)($_POST['user_id'] ?? 0);

    if ($targetUserId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid collaborator user ID.']);
        exit;
    }

    // Temporary workspace handling for new proposals
    if ($activityId <= 0 && $sessionToken !== '') {
        if (isset($_SESSION['temp_collaborators'][$sessionToken][$targetUserId])) {
            $removedName = $_SESSION['temp_collaborators'][$sessionToken][$targetUserId]['name'];
            unset($_SESSION['temp_collaborators'][$sessionToken][$targetUserId]);
            echo json_encode([
                'success' => true,
                'message' => "Successfully removed {$removedName} from proposal collaborators."
            ]);
            exit;
        }

        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Collaborator not found in draft session.']);
        exit;
    }

    $result = removeProposalCollaborator($activityId, $targetUserId, (int)$user['id'], $db);

    if (!$result['success']) {
        http_response_code(400);
        echo json_encode($result);
        exit;
    }

    echo json_encode($result);
    exit;
}

// Action: request_join
if ($action === 'request_join') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed. Use POST.']);
        exit;
    }
    $refTok = trim((string)($_POST['ref'] ?? $_GET['ref'] ?? ''));
    $res = function_exists('requestToJoinProposal')
        ? requestToJoinProposal($db, $activityId, (int)$user['id'], $refTok)
        : ['success' => false, 'error' => 'Join request handler unavailable.'];
    if (empty($res['success'])) {
        http_response_code(400);
    }
    echo json_encode($res);
    exit;
}

// Action: respond_join
if ($action === 'respond_join') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed. Use POST.']);
        exit;
    }
    $reqId = (int)($_POST['request_id'] ?? 0);
    $decision = trim((string)($_POST['decision'] ?? ''));
    $grantRole = trim((string)($_POST['grant_role'] ?? 'co_author'));
    $res = function_exists('respondToProposalJoinRequest')
        ? respondToProposalJoinRequest($db, $reqId, $decision, $grantRole, (int)$user['id'])
        : ['success' => false, 'error' => 'Join response handler unavailable.'];
    if (empty($res['success'])) {
        http_response_code(400);
    }
    echo json_encode($res);
    exit;
}

// Action: search_faculty
if ($action === 'search_faculty') {
    $search = trim($_GET['q'] ?? '');
    if (function_exists('ensureOfficialFacultyAccountsExist')) {
        ensureOfficialFacultyAccountsExist($db);
    }

    // Temporary workspace handling for new proposals
    if ($activityId <= 0 && $sessionToken !== '') {
        $stagedIds = array_keys($_SESSION['temp_collaborators'][$sessionToken]);
        $facultyList = getEligibleFacultyForDropdown($db, $stagedIds, $search, (int)$user['id']);

        echo json_encode([
            'success' => true,
            'activity_id' => 0,
            'available_faculty' => $facultyList
        ]);
        exit;
    }

    if (!canUserAccessActivity($activityId, 'view', $user['id'], $user['role'], $user['dept'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Access denied.']);
        exit;
    }

    $actStmt = $db->prepare("SELECT faculty_id FROM activities WHERE id = ? LIMIT 1");
    $actStmt->execute([$activityId]);
    $ownerId = (int)$actStmt->fetchColumn();

    // Query active collaborator IDs to exclude
    $collabStmt = $db->prepare("
        SELECT user_id FROM proposal_collaborators 
        WHERE activity_id = ? AND status = 'active' AND user_id != ? AND LOWER(COALESCE(role, '')) != 'owner'
    ");
    $collabStmt->execute([$activityId, $ownerId]);
    $existingIds = $collabStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

    $facultyList = getEligibleFacultyForDropdown($db, $existingIds, $search, $ownerId);

    echo json_encode([
        'success' => true,
        'activity_id' => $activityId,
        'available_faculty' => $facultyList
    ]);
    exit;
}

// Default fallback
http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Unknown action.']);
exit;

