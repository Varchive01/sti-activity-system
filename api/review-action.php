<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/EmailService.php';
requireRole('admin1', 'admin2', 'dean', 'superadmin');

$user   = currentUser();
$db     = getDB();
$actId  = (int)($_POST['activity_id'] ?? 0);
$action = $_POST['action'] ?? '';
$notes  = sanitize($_POST['notes'] ?? '');

// Derive reviewer role exclusively from authenticated session/user (never trust client $_POST['role'])
$userRole = $user['role'] ?? '';
$roleMap  = [
    'admin1'     => 'arjay',
    'admin2'     => 'ian',
    'dean'       => 'dean',
    'superadmin' => 'superadmin',
];
$role = $roleMap[$userRole] ?? '';
if (!$role) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    die(json_encode(['success' => false, 'error' => 'Access denied: Unauthorized role.']));
}

if (!$actId || !$action) {
    header('Location: ' . BASE_URL . '/');
    exit;
}

$activity = $db->prepare("
    SELECT a.*, u.role as author_role 
    FROM activities a 
    LEFT JOIN users u ON a.faculty_id = u.id 
    WHERE a.id = ?
");
$activity->execute([$actId]);
$act = $activity->fetch();
if (!$act) die('Activity not found.');

// Dedicated Dean-Only Large-Event Clearance Recording
if ($action === 'record_clearance') {
    if ($userRole !== 'dean') {
        http_response_code(403);
        die('Access denied: Only Dean can record large-event clearance.');
    }
    $clearanceObtained = isset($_POST['clearance_obtained']) && $_POST['clearance_obtained'] !== ''
        ? (int)$_POST['clearance_obtained']
        : null;
    $clearanceRequired = isset($_POST['clearance_required'])
        ? (int)$_POST['clearance_required']
        : (!empty($act['clearance_required']) ? 1 : 0);
    $clearanceNotes = sanitize($_POST['clearance_notes'] ?? '');

    $db->prepare("
        UPDATE activities
        SET clearance_required = ?, clearance_obtained = ?, clearance_notes = ?
        WHERE id = ?
    ")->execute([$clearanceRequired, $clearanceObtained, $clearanceNotes, $actId]);

    header("Location: " . BASE_URL . "/dean/review.php?id={$actId}&msg=" . urlencode("Clearance record successfully updated."));
    exit;
}

// Enforce current proposal stage before allowing review action
$isValidStage = false;
$currStatus = trim(strtolower($act['status'] ?? ''));
$authorRole = trim(strtolower($act['author_role'] ?? ''));
$isStudentOrg = (($act['source'] ?? '') === 'student_org');
$isProgramHeadAuthor = ($authorRole === 'program_head');

$wfSettings = function_exists('getWorkflowSettings') ? getWorkflowSettings($db) : ['approver_count' => 'default', 'final_approver_bypass_role' => 'superadmin_only'];
$wfCount = $wfSettings['approver_count'] ?? 'default';
$allowAdmin2Backup = (($wfSettings['final_approver_bypass_role'] ?? 'superadmin_only') === 'superadmin_and_admin2');

if ($userRole === 'admin1') {
    $isValidStage = (
        $isStudentOrg &&
        in_array($currStatus, ['under_review', 'submitted', 'resubmitted'], true)
    );
} elseif ($userRole === 'admin2') {
    $isValidStage = (
        $currStatus === 'endorsed' ||
        (($act['source'] ?? '') === 'faculty' && in_array($currStatus, ['submitted', 'under_review', 'resubmitted'], true)) ||
        ($allowAdmin2Backup && $currStatus === 'pending_final_approval')
    );
} elseif ($userRole === 'dean') {
    $isValidStage = ($currStatus === 'pending_final_approval');
} elseif ($userRole === 'superadmin') {
    // System Administrator can perform emergency final approval bypass if Dean is unavailable
    $isValidStage = in_array($currStatus, ['submitted', 'under_review', 'resubmitted', 'endorsed', 'pending_final_approval'], true);
}

if (!$isValidStage) {
    http_response_code(403);
    $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') ||
        (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'));
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        die(json_encode(['success' => false, 'error' => 'Access denied: Proposal is not in a valid stage for your review role.']));
    }
    if ($userRole === 'superadmin') {
        header("Location: " . BASE_URL . "/superadmin/system-admin.php?error=" . urlencode("Proposal is currently '{$act['status']}' and cannot be bypassed."));
        exit;
    }
    $redirectMap = ['arjay' => 'admin1', 'ian' => 'admin2', 'dean' => 'dean'];
    $dir = $redirectMap[$role] ?? 'admin2';
    $statusLabel = ucwords(str_replace('_', ' ', $act['status'] ?? ''));
    header("Location: " . BASE_URL . "/{$dir}/review.php?id={$actId}&error=" . urlencode("Access denied: Proposal is currently '{$statusLabel}' and cannot be reviewed at this stage."));
    exit;
}

// Determine new status
$isBackupFinalByAdmin2 = ($role === 'ian' && $currStatus === 'pending_final_approval' && $allowAdmin2Backup);
$newStatus = match (true) {
    $action === 'returned' => 'returned_for_revision',
    $action === 'rejected' => 'rejected',
    $action === 'approved' && $userRole === 'superadmin' => 'approved',
    $action === 'approved' && $isBackupFinalByAdmin2 => 'approved',
    $action === 'approved' && $role === 'arjay' => ($wfCount === '2' ? 'pending_final_approval' : 'endorsed'),
    $action === 'approved' && $role === 'ian'   => 'pending_final_approval',
    $action === 'approved' && $role === 'dean'  => 'approved',
    default => $act['status'],
};

$logAction = ($action === 'returned') ? 'returned_for_revision' : (($action === 'approved' && in_array($role, ['arjay', 'ian']) && $newStatus !== 'approved') ? 'forwarded' : $action);

// Enforce comment requirement for rejection
if ($action === 'rejected' && trim($notes) === '') {
    if ($userRole === 'superadmin') {
        header("Location: " . BASE_URL . "/superadmin/system-admin.php?error=" . urlencode("Proposal is currently '{$act['status']}' and cannot be bypassed."));
        exit;
    }
    $redirectMap = ['arjay' => 'admin1', 'ian' => 'admin2', 'dean' => 'dean'];
    $dir = $redirectMap[$role] ?? 'admin2';
    header("Location: " . BASE_URL . "/{$dir}/review.php?id={$actId}&error=" . urlencode("You must provide a comment when rejecting a proposal."));
    exit;
}

// Enforce supervisor minimum requirements before Student Org Head (admin1), Events Committee Head (admin2), or Dean can accept/approve
if ($action === 'approved' && in_array($role, ['arjay', 'ian', 'dean'], true) && function_exists('checkSupervisorMinimumRequirements')) {
    $supReq = checkSupervisorMinimumRequirements($db, $actId);
    if (empty($supReq['passed'])) {
        $missingList = implode('; ', $supReq['missing'] ?? []);
        $errMsg = "Cannot approve or endorse: Minimum supervisor requirements are not met ({$missingList}).";
        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') ||
            (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'));
        if ($isAjax) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            die(json_encode(['success' => false, 'error' => $errMsg]));
        }
        $redirectMap = ['arjay' => 'admin1', 'ian' => 'admin2', 'dean' => 'dean'];
        $dir = $redirectMap[$role] ?? 'admin2';
        header("Location: " . BASE_URL . "/{$dir}/review.php?id={$actId}&error=" . urlencode($errMsg));
        exit;
    }
}

// Bundle section comments when returning
$revisionSectionsJson = null;
$sectionSummary       = '';
if ($action === 'returned') {
    $scStmt = $db->prepare("
        SELECT section_key, comment
        FROM section_comments
        WHERE activity_id = ? AND reviewer_id = ?
        ORDER BY section_key
    ");
    $scStmt->execute([$actId, $user['id']]);
    $sectionRows = $scStmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($sectionRows)) {
        // Enforce requirement: Approvers cannot return a proposal without adding a comment to the section they want the faculty to revise.
        if ($userRole === 'superadmin') {
            header("Location: " . BASE_URL . "/superadmin/system-admin.php?error=" . urlencode("Proposal is currently '{$act['status']}' and cannot be bypassed."));
            exit;
        }
        $redirectMap = ['arjay' => 'admin1', 'ian' => 'admin2', 'dean' => 'dean'];
        $dir = $redirectMap[$role] ?? 'admin2';
        header("Location: " . BASE_URL . "/{$dir}/review.php?id={$actId}&error=" . urlencode("You must add a comment to at least one section before returning the proposal for revision."));
        exit;
    }

    $sectionMap = [];
    $summaryParts = [];
    foreach ($sectionRows as $row) {
        $sectionMap[$row['section_key']] = $row['comment'];
        $label = ucwords(str_replace('_', ' ', $row['section_key']));
        $summaryParts[] = "[{$label}]: {$row['comment']}";
    }
    $revisionSectionsJson = json_encode($sectionMap, JSON_UNESCAPED_UNICODE);
    $sectionSummary = implode(' | ', $summaryParts);

    // Merge section summary into the general notes
    if ($sectionSummary) {
        $notes = $notes
            ? $notes . "\n\nSection-specific comments:\n" . $sectionSummary
            : "Section-specific comments:\n" . $sectionSummary;
    }
}


$db->beginTransaction();
try {
    // Clearance record update during final approval (Dean only)
    $clearanceRequired = (int)($act['clearance_required'] ?? 0);
    $clearanceObtained = isset($act['clearance_obtained']) && $act['clearance_obtained'] !== null
        ? (int)$act['clearance_obtained']
        : null;
    $clearanceNotes    = $act['clearance_notes'] ?? null;

    if ($userRole === 'dean') {
        if (isset($_POST['clearance_obtained']) && $_POST['clearance_obtained'] !== '') {
            $clearanceObtained = (int)$_POST['clearance_obtained'];
        }
        if (isset($_POST['clearance_required'])) {
            $clearanceRequired = (int)$_POST['clearance_required'];
        }
        if (isset($_POST['clearance_notes'])) {
            $clearanceNotes = sanitize($_POST['clearance_notes']);
        }
    }

    // Update activity
    $db->prepare("
        UPDATE activities
        SET status=?, revision_notes=?, revision_sections=?, approved_at=?,
            clearance_required=?, clearance_obtained=?, clearance_notes=?
        WHERE id=?
    ")->execute([
        $newStatus,
        $notes,
        $revisionSectionsJson,
        ($newStatus === 'approved') ? date('Y-m-d H:i:s') : null,
        $clearanceRequired,
        $clearanceObtained,
        $clearanceNotes,
        $actId
    ]);

    // Approval log
    $db->prepare("INSERT INTO approval_logs (activity_id,reviewer_id,action,notes) VALUES (?,?,?,?)")
        ->execute([$actId, $user['id'], $logAction, $notes]);

    // Clear staged section comments after bundling them into revision_sections
    if ($action === 'returned') {
        $db->prepare("DELETE FROM section_comments WHERE activity_id = ? AND reviewer_id = ?")
            ->execute([$actId, $user['id']]);
    }

    // Get faculty info for email
    $facultyStmt = $db->prepare("SELECT email, name FROM users WHERE id = ?");
    $facultyStmt->execute([$act['faculty_id']]);
    $facultyUser = $facultyStmt->fetch();

    $emailService = new EmailService();

    // On Dean final approval, attach an Outlook calendar invite (.ics) to the approval emails
    $calendarAttachments = [];
    if ($newStatus === 'approved') {
        $ics = EmailService::buildActivityCalendarAttachment($act);
        if ($ics) {
            $calendarAttachments[] = $ics;
        }
    }

    // Notify faculty
    $notifMsg = match ($logAction) {
        'forwarded' => "Your proposal '{$act['title']}' has been forwarded to the next reviewer.",
        'approved'  => "Congratulations! Your proposal '{$act['title']}' has been fully APPROVED.",
        'returned', 'returned_for_revision' => "Your proposal '{$act['title']}' has been returned for revision. Please check the section comments.",
        'rejected'  => "Your proposal '{$act['title']}' has been rejected. Notes: {$notes}",
        default     => "Your proposal '{$act['title']}' status has been updated.",
    };
    $db->prepare("INSERT INTO notifications (user_id,activity_id,message) VALUES (?,?,?)")
        ->execute([$act['faculty_id'], $actId, $notifMsg]);

    if ($facultyUser) {
        $emailService->sendNotification(
            $facultyUser['email'],
            $facultyUser['name'],
            "Proposal Status Update: " . sanitize($act['title']),
            sanitize($act['title']),
            $newStatus,
            $notifMsg,
            BASE_URL . "/faculty/proposal-view.php?id=" . $actId,
            $actId,
            "proposal_" . $newStatus,
            $calendarAttachments
        );
    }

    // If endorsed, notify Ian
    if ($newStatus === 'endorsed') {
        $admins = $db->prepare("SELECT id, email, name FROM users WHERE role='admin2'");
        $admins->execute();
        $ns = $db->prepare("INSERT INTO notifications (user_id,activity_id,message) VALUES (?,?,?)");
        foreach ($admins->fetchAll() as $admin) {
            $ns->execute([$admin['id'], $actId, "New endorsed proposal forwarded by Sir Ar-jay: " . sanitize($act['title'])]);

            $emailService->sendNotification(
                $admin['email'],
                $admin['name'],
                "Proposal Endorsed for Review: " . sanitize($act['title']),
                sanitize($act['title']),
                "Endorsed",
                "A proposal has been endorsed and requires your review.",
                BASE_URL . "/admin2/review.php?id=" . $actId,
                $actId,
                "proposal_endorsed"
            );
        }
    }

    // If pending_final_approval, notify Dean
    if ($newStatus === 'pending_final_approval') {
        $deans = $db->prepare("SELECT id, email, name FROM users WHERE role='dean'");
        $deans->execute();
        $ns = $db->prepare("INSERT INTO notifications (user_id,activity_id,message) VALUES (?,?,?)");
        foreach ($deans->fetchAll() as $d) {
            $forwarderNote = in_array($role, ['arjay', 'admin1'], true) ? 'Student Organization Head (Committee Review)' : (in_array($role, ['ian', 'admin2'], true) ? 'Events Committee Head' : 'Committee');
            $ns->execute([$d['id'], $actId, "New proposal forwarded by {$forwarderNote} for final approval: " . sanitize($act['title'])]);

            $emailService->sendNotification(
                $d['email'],
                $d['name'],
                "Proposal Pending Final Approval: " . sanitize($act['title']),
                sanitize($act['title']),
                "Pending Final Approval",
                "A proposal is pending your final approval.",
                BASE_URL . "/dean/review.php?id=" . $actId,
                $actId,
                "proposal_pending_final"
            );
        }
    }

    // If fully approved by Dean, also notify Student Org Head and Events Committee Head
    if ($newStatus === 'approved') {
        $committeeAdmins = $db->query("SELECT id, email, name, role FROM users WHERE role IN ('admin1', 'admin2')")->fetchAll();
        foreach ($committeeAdmins as $cAdmin) {
            $dashDir = ($cAdmin['role'] === 'admin1') ? 'admin1' : 'admin2';
            $emailService->sendNotification(
                $cAdmin['email'],
                $cAdmin['name'],
                "Proposal Fully Approved: " . sanitize($act['title']),
                sanitize($act['title']),
                "Approved",
                "The proposal '" . sanitize($act['title']) . "' has received final approval from the Dean.",
                BASE_URL . "/{$dashDir}/view-activity.php?id=" . $actId,
                $actId,
                "proposal_final_approved",
                $calendarAttachments
            );
        }
    }

    if ($db->inTransaction()) {
        $db->commit();
    }

    // Automatically generate and archive final approved proposal PDF snapshot to OneDrive
    if ($newStatus === 'approved') {
        try {
            syncProposalPdfSnapshot($actId, 'approved', (int)$user['id']);
        } catch (\Throwable $snapEx) {
            error_log("Failed to create approved proposal snapshot: " . $snapEx->getMessage());
        }
    }
} catch (Exception $e) {
    error_log("Review Action Error: " . $e->getMessage());
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}

if ($userRole === 'superadmin') {
    if (function_exists('logSystemAuditEvent')) {
        logSystemAuditEvent('workflow_bypass', 'emergency_final_approval', "System Administrator bypassed final approval for activity #{$actId}. Reason: {$notes}", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
    }
    header("Location: " . BASE_URL . "/superadmin/system-admin.php?bypass_done=1");
    exit;
}

$redirectMap = ['arjay' => 'admin1', 'ian' => 'admin2', 'dean' => 'dean'];
$dir = $redirectMap[$role] ?? 'admin2';
header("Location: " . BASE_URL . "/{$dir}/dashboard.php?action_done=1");
exit;
