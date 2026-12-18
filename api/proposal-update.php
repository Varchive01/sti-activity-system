<?php
@set_time_limit(30);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/EmailService.php';
require_once __DIR__ . '/../includes/schedule_conflict.php';
requireRole('faculty', 'program_head', 'admin1', 'admin2');

$user   = currentUser();
$db     = getDB();
$id     = (int)($_POST['activity_id'] ?? 0);
$action = $_POST['action'] ?? 'draft';
$isSendToCollaborators = ($action === 'send_to_collaborators' || ($_POST['send_to_collaborators'] ?? '') === '1');

$isAjax = (
    (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') ||
    (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) ||
    (isset($_POST['is_ajax_sync']) && $_POST['is_ajax_sync'] === '1')
);

try {
    // Apply global automatic capitalization rules (John correction and sentence capitalization)
    $textFieldsToCapitalize = [
        'title', 'theme', 'venue', 'venue_address',
        'general_objectives', 'specific_objectives',
        'involved_subjects', 'rationale', 'description',
        'floor_plan_notes'
    ];
    foreach ($textFieldsToCapitalize as $tf) {
        if (isset($_POST[$tf]) && is_string($_POST[$tf]) && function_exists('autoCapitalizeText')) {
            $_POST[$tf] = autoCapitalizeText($_POST[$tf]);
        }
    }

// Verify access
if (!canUserAccessActivity($id, 'modify', $user['id'], $user['role'], $user['dept'])) {
    http_response_code(403);
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error_code' => 'access_denied', 'error' => 'Access denied: You do not have permission to modify this activity.']);
        exit;
    }
    die('Access denied: You do not have permission to modify this activity.');
}
$check = $db->prepare("SELECT * FROM activities WHERE id=?");
$check->execute([$id]);
$activity = $check->fetch();
if (!$activity) {
    if ($isAjax) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error_code' => 'not_found', 'error' => 'Activity not found.']);
        exit;
    }
    header('Location: '.BASE_URL.'/faculty/activities.php');
    exit;
}

// Simultaneous collaborative edits are seamlessly merged; optimistic locking conflict blocking is disabled.

// Fetch current status to prevent overwriting proposals already under review or approved
$curr = $db->prepare("SELECT status FROM activities WHERE id=?");
$curr->execute([$id]);
$currStatus = (string)$curr->fetchColumn();
$editableStatuses = ['draft', 'submitted', 'returned_for_revision'];
if (!in_array($currStatus, $editableStatuses, true)) {
    if ($isAjax) {
        http_response_code(409);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success'     => false,
            'error_code'  => 'proposal_locked',
            'activity_id' => $id,
            'status'      => $currStatus,
            'error'       => 'This proposal is already under review or finalized and can no longer be edited.',
            'updated_at'  => $activity['updated_at'] ?? date('Y-m-d H:i:s'),
            'title'       => $activity['title'] ?? ''
        ]);
        exit;
    }
    header("Location: " . BASE_URL . "/faculty/activities.php?error=proposal_locked");
    exit;
}

if ($action === 'submit') {
    // Collaborative permission: Only proposal owner may perform final submission for approval
    $isOwner = ((int)$activity['faculty_id'] === (int)$user['id']);
    if (!$isOwner) {
        http_response_code(403);
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success'    => false,
                'error_code' => 'owner_submission_only',
                'error'      => 'Only the proposal owner may submit this proposal for approval. Contributors may save draft changes.'
            ]);
            exit;
        }
        header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=owner_submission_only");
        exit;
    }
    $userRole = $user['role'] ?? 'faculty';
    $source = $_POST['source'] ?? ($activity['source'] ?? 'faculty');
    $wfSettings = function_exists('getWorkflowSettings') ? getWorkflowSettings($db) : ['approver_count' => 'default'];
    if (($wfSettings['approver_count'] ?? 'default') === '1' || $userRole === 'admin2') {
        $newStatus = 'pending_final_approval';
    } elseif ($userRole === 'admin1' && $source === 'student_org') {
        $newStatus = (($wfSettings['approver_count'] ?? 'default') === '2') ? 'pending_final_approval' : 'endorsed';
    } else {
        $newStatus = 'submitted';
    }
    $clearNotes = true;
} else {
    // Never allow a draft save or background offline-draft sync to downgrade an already-submitted proposal back to 'draft'
    if (in_array($currStatus, ['under_review', 'endorsed', 'pending_final_approval', 'resubmitted', 'approved', 'completed'], true)) {
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success'     => true,
                'activity_id' => $id,
                'status'      => $currStatus,
                'message'     => 'Proposal is under review or approved and cannot be modified.',
                'updated_at'  => $activity['updated_at'] ?? date('Y-m-d H:i:s'),
                'title'       => $activity['title'] ?? ''
            ]);
            exit;
        }
        $newStatus = $currStatus;
    } else {
        // If it was submitted or returned for revision, keep that status when saving
        if ($currStatus === 'submitted') {
            $newStatus = 'submitted';
        } elseif ($currStatus === 'returned_for_revision') {
            $newStatus = 'returned_for_revision';
        } else {
            $newStatus = 'draft';
        }
    }
    $clearNotes = false;
}

// Parse section-specific reviewer comments from revision_sections JSON
$revisionSections = [];
if (!empty($activity['revision_sections'])) {
    $decoded = json_decode($activity['revision_sections'], true);
    if (is_array($decoded)) $revisionSections = $decoded;
}
$isReturned = ($activity['status'] === 'returned_for_revision');
$hasSectionComments = !empty($revisionSections);

// Check editability for all wizard sections
$s1Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['event_details']);
$s2Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['objectives']);
$s3Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['materials']);
$s4Editable = true; // Floor plan is always fully editable
$s5Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['people']);
$s6Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['schedule']);
$s7Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['guidelines']);
$s8Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['faculty_tasks']);
$s9Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['kpi']);

// Authoritative date validation (Asia/Manila)
$todayManila = date('Y-m-d');
$eventDate   = trim($_POST['event_date'] ?? '');
$rawSemester = trim($_POST['semester'] ?? '');

if ($s1Editable) {
    if ($action === 'submit' && (empty($rawSemester) || !in_array($rawSemester, ['1st Semester', '2nd Semester'], true))) {
        if ($isAjax) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error_code' => 'missing_semester', 'error' => 'Please select a valid Semester (1st Semester or 2nd Semester).']);
            exit;
        }
        header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=missing_semester");
        exit;
    }
    $saveSemester = in_array($rawSemester, ['1st Semester', '2nd Semester'], true)
        ? $rawSemester
        : (in_array($activity['semester'] ?? '', ['1st Semester', '2nd Semester'], true) ? $activity['semester'] : '1st Semester');

    $rawSourceInput = trim((string)($_POST['source'] ?? ''));
    if ($action === 'submit' && !in_array($rawSourceInput, ['student_org', 'faculty'], true)) {
        if ($isAjax) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error_code' => 'missing_source', 'error' => 'Please select who heads the activity (Student Organization or Faculty).']);
            exit;
        }
        header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=missing_source");
        exit;
    }

    if ($action === 'submit' && empty($eventDate)) {
        header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=missing_date");
        exit;
    }
    if (!empty($eventDate)) {
        $d = DateTime::createFromFormat('Y-m-d', $eventDate);
        // Rule: event_date > today's date (earliest allowed date is tomorrow) strictly enforced on submission
        if ($action === 'submit' && (!$d || $d->format('Y-m-d') !== $eventDate || $eventDate <= $todayManila)) {
            if ($isAjax) {
                http_response_code(400);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'error_code' => 'past_date', 'error' => 'Event date cannot be in the past.']);
                exit;
            }
            header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=past_date");
            exit;
        }
    }
    $saveEventDate = $eventDate ?: null;
    $rawEndDate    = isset($_POST['end_date']) && is_string($_POST['end_date']) ? trim($_POST['end_date']) : '';
    if ($action === 'submit' && $rawEndDate === '') {
        if ($isAjax) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error_code' => 'missing_end_date', 'error' => 'Event end date is required.']);
            exit;
        }
        header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=missing_date");
        exit;
    }
    if ($rawEndDate !== '') {
        $edObj = DateTime::createFromFormat('Y-m-d', $rawEndDate);
        if (!$edObj || $edObj->format('Y-m-d') !== $rawEndDate || (!empty($eventDate) && $rawEndDate < $eventDate)) {
            if ($isAjax) {
                http_response_code(400);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'error_code' => 'invalid_end_date', 'error' => 'End date cannot be earlier than start date.']);
                exit;
            }
            header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=invalid_end_date");
            exit;
        }
    }
    $saveEndDate   = $rawEndDate ?: $saveEventDate;

    if ($action === 'submit' && !empty($saveEventDate)) {
        $semStartObj = DateTime::createFromFormat('Y-m-d', $saveEventDate);
        $semEndObj = (!empty($saveEndDate)) ? DateTime::createFromFormat('Y-m-d', $saveEndDate) : null;
        if ($semStartObj && $semStartObj->format('Y-m-d') === $saveEventDate) {
            $startMonth = (int)$semStartObj->format('n');
            $endMonth = ($semEndObj && $semEndObj->format('Y-m-d') === $saveEndDate) ? (int)$semEndObj->format('n') : $startMonth;
            $semValidStart = ($saveSemester === '1st Semester') ? ($startMonth >= 8 && $startMonth <= 12) : ($startMonth >= 1 && $startMonth <= 6);
            $semValidEnd = ($saveSemester === '1st Semester') ? ($endMonth >= 8 && $endMonth <= 12) : ($endMonth >= 1 && $endMonth <= 6);
            if (!$semValidStart || !$semValidEnd) {
                if ($isAjax) {
                    http_response_code(400);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['success' => false, 'error_code' => 'invalid_semester_date', 'error' => 'Event Date and End Date must fall within the selected Semester months (Aug-Dec for 1st Semester, Jan-June for 2nd Semester).']);
                    exit;
                }
                header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=invalid_semester_date");
                exit;
            }
        }
    }

    // Authoritative server-side schedule time validation
    $startTime = isset($_POST['start_time']) && is_string($_POST['start_time']) ? trim($_POST['start_time']) : '';
    $endTime   = isset($_POST['end_time']) && is_string($_POST['end_time']) ? trim($_POST['end_time']) : '';

    if ($action === 'submit') {
        $timeCheck = validateScheduleTimeRange($startTime, $endTime, true);
        if (!$timeCheck['valid']) {
            $errCode = match ($timeCheck['code'] ?? '') {
                'out_of_hours' => 'out_of_hours',
                'invalid_order', 'invalid_start', 'invalid_end' => 'invalid_time',
                default => 'missing_time',
            };
            if ($isAjax) {
                http_response_code(400);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'error_code' => $errCode, 'error' => $timeCheck['error'] ?? 'Invalid event time.']);
                exit;
            }
            header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error={$errCode}");
            exit;
        }
    } else {
        // Draft: enforce allowed hours (6:00 AM - 8:00 PM) and chronological order when entered
        if ($startTime !== '' || $endTime !== '') {
            $timeCheck = validateScheduleTimeRange($startTime, $endTime, false);
            if (!$timeCheck['valid']) {
                $errCode = (($timeCheck['code'] ?? '') === 'out_of_hours') ? 'out_of_hours' : 'invalid_time';
                if ($isAjax) {
                    http_response_code(400);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['success' => false, 'error_code' => $errCode, 'error' => $timeCheck['error'] ?? 'Invalid time range.']);
                    exit;
                }
                header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error={$errCode}");
                exit;
            }
        }
    }
    $saveStartTime = $startTime ? (function_exists('to24HourTime') ? to24HourTime($startTime) : $startTime) : null;
    $saveEndTime   = $endTime ? (function_exists('to24HourTime') ? to24HourTime($endTime) : $endTime) : null;
} else {
    // When Section 1 is locked, preserve existing event_date, semester, and times
    $saveEventDate = $activity['event_date'];
    $saveEndDate   = $activity['end_date'] ?? $activity['event_date'];
    $saveSemester  = in_array($activity['semester'] ?? '', ['1st Semester', '2nd Semester'], true) ? $activity['semester'] : '1st Semester';
    $saveStartTime = $activity['start_time'];
    $saveEndTime   = $activity['end_time'];
}

// Authoritative server-side schedule conflict check for submitted proposals
if ($action === 'submit') {
    $venue = isset($_POST['venue']) && is_string($_POST['venue']) ? trim($_POST['venue']) : '';
    if (!$s1Editable && empty($venue) && !empty($activity['venue'])) {
        $venue = trim($activity['venue']);
    }
    if (!empty($venue) && !empty($saveEventDate) && !empty($saveStartTime) && !empty($saveEndTime)) {
        $conflictCheck = checkScheduleConflict($venue, $saveEventDate, $saveStartTime, $saveEndTime, $id, (string)($saveEndDate ?? $saveEventDate));
        if (!empty($conflictCheck['conflict'])) {
            if ($isAjax) {
                http_response_code(422);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'success' => false,
                    'error_code' => 'schedule_conflict',
                    'error' => 'Schedule conflict detected for venue ' . ($venue ?? '') . ' at selected time.'
                ]);
                exit;
            }
            header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=conflict");
            exit;
        }
    }
}

$s6Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['schedule']);
if ($s6Editable && $action === 'submit' && !empty($_POST['sched_date']) && is_array($_POST['sched_date'])) {
    foreach ($_POST['sched_date'] as $sDate) {
        $sDate = trim($sDate);
        if (!empty($sDate)) {
            $sd = DateTime::createFromFormat('Y-m-d', $sDate);
            if (!$sd || $sd->format('Y-m-d') !== $sDate || $sDate <= $todayManila) {
                if ($isAjax) {
                    http_response_code(400);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['success' => false, 'error_code' => 'past_date', 'error' => 'Schedule date cannot be in the past.']);
                    exit;
                }
                header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=past_date");
                exit;
            }
        }
    }
}

if (!empty($_POST['schedule_rows']) && is_array($_POST['schedule_rows'])) {
    $rowsCheck = validateScheduleRows($_POST['schedule_rows'], ($action === 'submit'));
    if (!$rowsCheck['valid']) {
        $rowErr = 'invalid_time';
        foreach (($rowsCheck['rows'] ?? []) as $rr) {
            if (($rr['code'] ?? '') === 'out_of_hours') {
                $rowErr = 'out_of_hours';
                break;
            }
        }
        if ($action === 'submit') {
            if ($isAjax) {
                http_response_code(400);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'error_code' => $rowErr, 'error' => 'Invalid schedule time.']);
                exit;
            }
            header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error={$rowErr}");
            exit;
        }
    }
}

if (!empty($_FILES['poster_file']['name'])) {
    if (!isValidPosterImage($_FILES['poster_file'])) {
        if ($isAjax) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error_code' => 'invalid_poster_format', 'error' => 'Invalid poster format.']);
            exit;
        }
        header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=invalid_poster_format");
        exit;
    }
}

if (!empty($_FILES['floor_plan_file']['name'])) {
    if (!isValidFloorPlanFile($_FILES['floor_plan_file'])) {
        if ($isAjax) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'error_code' => 'invalid_floor_plan_format',
                'error' => 'Invalid floor plan file format.'
            ]);
            exit;
        }
        header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=invalid_floor_plan_format");
        exit;
    }
}

// Resolve Section 1 data (Event Details) for both draft and submission
if (!$s1Editable) {
    $title              = trim($activity['title'] ?? '');
    $theme              = trim($activity['theme'] ?? '');
    $venue              = trim($activity['venue'] ?? '');
    $venueAddress       = trim($activity['venue_address'] ?? '');
    $targetParticipants = (int)($activity['target_participants'] ?? 0);
} else {
    $title              = isset($_POST['title']) && is_string($_POST['title']) ? trim($_POST['title']) : '';
    $theme              = isset($_POST['theme']) && is_string($_POST['theme']) ? trim($_POST['theme']) : '';
    $venue              = isset($_POST['venue']) && is_string($_POST['venue']) ? trim($_POST['venue']) : '';
    $venueAddress       = isset($_POST['venue_address']) && is_string($_POST['venue_address']) ? trim($_POST['venue_address']) : '';
    $targetParticipants = isset($_POST['target_participants']) && is_numeric($_POST['target_participants']) ? (int)$_POST['target_participants'] : 0;
    $partCounts = $_POST['part_count'] ?? $_POST['participant_count'] ?? [];
    if (is_array($partCounts) && !empty($partCounts)) {
        $sumParticipants = 0;
        foreach ($partCounts as $pc) {
            $sumParticipants += max(0, (int)$pc);
        }
        if ($sumParticipants > 0 || $targetParticipants <= 0) {
            $targetParticipants = $sumParticipants;
        }
    }

    // When saving draft, preserve existing values if field was omitted in POST
    if ($action === 'draft') {
        if ($title === '' && !empty($activity['title']) && !isset($_POST['title'])) {
            $title = trim($activity['title']);
        }
        if ($theme === '' && !empty($activity['theme']) && !isset($_POST['theme'])) {
            $theme = trim($activity['theme']);
        }
        if ($venue === '' && !empty($activity['venue']) && !isset($_POST['venue'])) {
            $venue = trim($activity['venue']);
        }
        if ($venueAddress === '' && !empty($activity['venue_address']) && !isset($_POST['venue_address'])) {
            $venueAddress = trim($activity['venue_address']);
        }
        if ($targetParticipants <= 0 && !empty($activity['target_participants']) && !isset($_POST['target_participants']) && empty($partCounts)) {
            $targetParticipants = (int)$activity['target_participants'];
        }
    }
}
$_POST['title'] = $title;
$_POST['theme'] = $theme;
$_POST['venue'] = $venue;
$_POST['venue_address'] = $venueAddress;
$_POST['target_participants'] = $targetParticipants;

// Resolve Section 2 data (Objectives) for both draft and submission
if (!$s2Editable) {
    $generalObjectives  = trim($activity['general_objectives'] ?? '');
    $specificObjectives = trim($activity['specific_objectives'] ?? '');
    $involvedSubjects   = trim($activity['involved_subjects'] ?? '');
    $rationale          = trim($activity['rationale'] ?? '');
} else {
    $generalObjectives  = isset($_POST['general_objectives']) && is_string($_POST['general_objectives']) ? trim($_POST['general_objectives']) : '';
    $specificObjectives = isset($_POST['specific_objectives']) && is_string($_POST['specific_objectives']) ? trim($_POST['specific_objectives']) : '';
    $involvedSubjects   = isset($_POST['involved_subjects']) && is_string($_POST['involved_subjects']) ? trim($_POST['involved_subjects']) : '';
    $rationale          = isset($_POST['rationale']) && is_string($_POST['rationale']) ? trim($_POST['rationale']) : '';

    // When saving draft, preserve existing values if field was omitted in POST
    if ($action === 'draft') {
        if ($generalObjectives === '' && !empty($activity['general_objectives']) && !isset($_POST['general_objectives'])) {
            $generalObjectives = trim($activity['general_objectives']);
        }
        if ($specificObjectives === '' && !empty($activity['specific_objectives']) && !isset($_POST['specific_objectives'])) {
            $specificObjectives = trim($activity['specific_objectives']);
        }
        if ($involvedSubjects === '' && !empty($activity['involved_subjects']) && !isset($_POST['involved_subjects'])) {
            $involvedSubjects = trim($activity['involved_subjects']);
        }
        if ($rationale === '' && !empty($activity['rationale']) && !isset($_POST['rationale'])) {
            $rationale = trim($activity['rationale']);
        }
    }
}
$_POST['general_objectives'] = $generalObjectives;
$_POST['specific_objectives'] = $specificObjectives;
$_POST['involved_subjects'] = $involvedSubjects;
$_POST['rationale'] = $rationale;

// Server-side required-field and KPI validation for submissions
if ($action === 'submit') {
    if (
        $title === '' ||
        $theme === '' ||
        $venue === '' ||
        $generalObjectives === '' ||
        $specificObjectives === '' ||
        $rationale === '' ||
        $targetParticipants <= 0
    ) {
        header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=missing_fields");
        exit;
    }

    // Authoritative server-side gibberish detection for submissions
    require_once __DIR__ . '/../includes/gibberish_detector.php';
    $gibberishCheck = validateProposalGibberish($_POST, $s1Editable);
    if (!$gibberishCheck['valid']) {
        header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=invalid_text_input");
        exit;
    }

    $hasValidIndicator = false;
    if (!empty($_POST['kpi_indicator']) && is_array($_POST['kpi_indicator'])) {
        foreach ($_POST['kpi_indicator'] as $ind) {
            if (is_string($ind) && trim($ind) !== '') {
                $hasValidIndicator = true;
                break;
            }
        }
    }

    $hasValidCriteria = false;
    if (!empty($_POST['kpi_criteria']) && is_array($_POST['kpi_criteria'])) {
        foreach ($_POST['kpi_criteria'] as $crit) {
            if (is_string($crit) && trim($crit) !== '') {
                $hasValidCriteria = true;
                break;
            }
        }
    }

    if (!$hasValidIndicator && !$hasValidCriteria) {
        header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=missing_kpi");
        exit;
    }

    if (!$hasValidIndicator && isset($_POST['kpi_indicator'])) {
        unset($_POST['kpi_indicator']);
    }
    if (!$hasValidCriteria && isset($_POST['kpi_criteria'])) {
        unset($_POST['kpi_criteria']);
    }

    // Server-side rule-based completeness & consistency validation gating (100% offline)
    $ruleTitle     = trim((string)($_POST['title'] ?? ''));
    $ruleGenObj    = trim((string)($_POST['general_objectives'] ?? ''));
    $ruleSpecObj   = trim((string)($_POST['specific_objectives'] ?? ''));
    $ruleRationale = trim((string)($_POST['rationale'] ?? ''));
    $ruleVenue     = trim((string)($_POST['venue'] ?? ''));
    $ruleDate      = trim((string)($_POST['event_date'] ?? ''));
    $ruleStart     = trim((string)($_POST['start_time'] ?? ''));
    $ruleEnd       = trim((string)($_POST['end_time'] ?? ''));

    if ($ruleTitle === '' || $ruleGenObj === '' || $ruleSpecObj === '' || $ruleRationale === '' || $ruleVenue === '' || $ruleDate === '' || $ruleStart === '' || $ruleEnd === '') {
        header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=validation_incomplete");
        exit;
    }
}

$rawSource = trim($_POST['source'] ?? '');
if (in_array($rawSource, ['student_org', 'faculty'], true)) {
    $source = $rawSource;
} elseif (!empty($activity['source']) && in_array($activity['source'], ['student_org', 'faculty'], true)) {
    $source = $activity['source'];
} else {
    $source = 'faculty';
}
$evalQuestions = isset($_POST['evaluation_questions']) ? $_POST['evaluation_questions'] : $activity['evaluation_questions'];

// Server-side validation of floor plan requirement choice
$rawFpReq = $_POST['floor_plan_required'] ?? ($activity['floor_plan_required'] ?? 1);
$floorPlanRequired = true; // default Yes for existing behavior & backward compatibility
if (is_string($rawFpReq)) {
    $rawFpReqLower = strtolower(trim($rawFpReq));
    if ($rawFpReqLower === 'no' || $rawFpReqLower === '0' || $rawFpReqLower === 'false') {
        $floorPlanRequired = false;
    } elseif ($rawFpReqLower === 'yes' || $rawFpReqLower === '1' || $rawFpReqLower === 'true') {
        $floorPlanRequired = true;
    }
} elseif (is_numeric($rawFpReq)) {
    $floorPlanRequired = ((int)$rawFpReq === 1);
}
$fpRequiredInt = $floorPlanRequired ? 1 : 0;

// Authoritative server-side floor plan validation when required for submission
if ($action === 'submit' && $floorPlanRequired) {
    $existingFpStmt = $db->prepare("SELECT file_path, notes, canvas_json FROM floor_plans WHERE activity_id=?");
    $existingFpStmt->execute([$id]);
    $existingFp = $existingFpStmt->fetch();

    $fpNotes = trim($_POST['floor_plan_notes'] ?? ($existingFp['notes'] ?? ''));
    $hasFpFile = !empty($_FILES['floor_plan_file']['name']) || !empty($existingFp['file_path']);
    $hasFpImage = !empty($_POST['floor_plan_image']);
    $hasFpCanvas = false;
    $jsonToCheck = !empty($_POST['floor_plan_json']) ? $_POST['floor_plan_json'] : ($existingFp['canvas_json'] ?? '');
    if (!empty($jsonToCheck)) {
        $parsedFp = json_decode($jsonToCheck, true);
        if (is_array($parsedFp)) {
            if (!empty($parsedFp['shapes']) && is_array($parsedFp['shapes']) && count($parsedFp['shapes']) > 0) {
                $hasFpCanvas = true;
            } elseif (!empty($parsedFp['floors']) && is_array($parsedFp['floors'])) {
                foreach ($parsedFp['floors'] as $fl) {
                    if (is_array($fl) && !empty($fl['shapes']) && is_array($fl['shapes']) && count($fl['shapes']) > 0) {
                        $hasFpCanvas = true;
                        break;
                    }
                }
            }
        }
    }

    $hasAnyFloorPlan = $hasFpFile || $hasFpImage || $hasFpCanvas || ($fpNotes !== '');
    if (!$hasAnyFloorPlan) {
        header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=missing_fields");
        exit;
    }

    // When using the integrated creator (and no file uploaded or existing), notes/description is strictly required
    if (!$hasFpFile && ($hasFpImage || $hasFpCanvas) && $fpNotes === '') {
        header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=missing_fields");
        exit;
    }
}

// Server-side validation for test scores and actual attendees when Section 9 is editable
if ($s9Editable) {
    if (!empty($_POST['part_pre_test']) && is_array($_POST['part_pre_test'])) {
        foreach ($_POST['part_pre_test'] as $score) {
            if ($score !== '' && $score !== null) {
                if (!is_numeric($score) || (float)$score < 0 || (float)$score > 999.99) {
                    header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=invalid_score");
                    exit;
                }
            }
        }
    }
    if (!empty($_POST['part_post_test']) && is_array($_POST['part_post_test'])) {
        foreach ($_POST['part_post_test'] as $score) {
            if ($score !== '' && $score !== null) {
                if (!is_numeric($score) || (float)$score < 0 || (float)$score > 999.99) {
                    header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=invalid_score");
                    exit;
                }
            }
        }
    }
    if (!empty($_POST['part_actual_attendees']) && is_array($_POST['part_actual_attendees'])) {
        foreach ($_POST['part_actual_attendees'] as $att) {
            if ($att !== '' && $att !== null) {
                if (!is_numeric($att) || (int)$att < 0) {
                    header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=invalid_score");
                    exit;
                }
            }
        }
    }
}

// Ensure activity_participants table exists before starting transaction to avoid MySQL implicit DDL commit
try {
    $db->exec("CREATE TABLE IF NOT EXISTS activity_participants (
        id INT AUTO_INCREMENT PRIMARY KEY,
        activity_id INT NOT NULL,
        row_no INT NOT NULL DEFAULT 1,
        subject_section VARCHAR(255) NOT NULL DEFAULT '',
        participants_count INT NOT NULL DEFAULT 0,
        actual_attendees INT NULL DEFAULT NULL,
        pre_test_score DECIMAL(5,2) NULL DEFAULT NULL,
        post_test_score DECIMAL(5,2) NULL DEFAULT NULL,
        learning_kpi_result VARCHAR(100) NULL DEFAULT NULL,
        teacher_name TEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_activity_id (activity_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (\Throwable $tblEx) {
    error_log("activity_participants table check notice: " . $tblEx->getMessage());
}

// Self-healing schema check: ensure activities.semester exists on live/remote DBs before transaction
try {
    $semColCheck = $db->query("SHOW COLUMNS FROM activities LIKE 'semester'")->fetch(PDO::FETCH_ASSOC);
    if (!$semColCheck) {
        $db->exec("ALTER TABLE activities ADD COLUMN semester VARCHAR(20) NOT NULL DEFAULT '1st Semester' AFTER event_date");
    }
} catch (\Throwable $semEx) {
    error_log("activities.semester column check notice: " . $semEx->getMessage());
}

$newlyCreatedDiskPath = null;
$previousFloorPlanPath = null;

// Ensure row_uid and tracking columns exist before opening transaction (avoids implicit DDL commit)
ensureDynamicTableRowUidColumns($db);

$postBaseFields = [];
if (!empty($_POST['base_fields_json']) && is_string($_POST['base_fields_json'])) {
    $decodedBase = json_decode($_POST['base_fields_json'], true);
    if (is_array($decodedBase)) {
        $postBaseFields = $decodedBase;
    }
}

$postDeletedByTable = [];
if (!empty($_POST['deleted_table_uids_json']) && is_string($_POST['deleted_table_uids_json'])) {
    $decodedDel = json_decode($_POST['deleted_table_uids_json'], true);
    if (is_array($decodedDel)) {
        $postDeletedByTable = $decodedDel;
    }
}

$db->beginTransaction();

    // Lock activity row inside transaction and apply 3-way text merge against baseline + live DB state
    try {
        $lockActStmt = $db->prepare("SELECT * FROM activities WHERE id = ? LIMIT 1 FOR UPDATE");
        $lockActStmt->execute([$id]);
        $freshAct = $lockActStmt->fetch(PDO::FETCH_ASSOC);
        if ($freshAct) {
            $activity = $freshAct;
        }
    } catch (\Throwable $e) {}

    $mergeScalarText = static function (string $fieldKey, string $submittedVal, string $serverVal) use ($postBaseFields): string {
        if (!array_key_exists($fieldKey, $postBaseFields)) {
            return $submittedVal;
        }
        $baseVal = trim((string)$postBaseFields[$fieldKey]);
        if ($serverVal !== $baseVal && $submittedVal !== $baseVal && $submittedVal !== $serverVal) {
            return threeWayTextMerge($baseVal, $serverVal, $submittedVal);
        }
        if ($serverVal !== $baseVal && $submittedVal === $baseVal) {
            return $serverVal;
        }
        return $submittedVal;
    };

    if ($s1Editable) {
        $title        = $mergeScalarText('title', $title, trim((string)($activity['title'] ?? '')));
        $theme        = $mergeScalarText('theme', $theme, trim((string)($activity['theme'] ?? '')));
        $venue        = $mergeScalarText('venue', $venue, trim((string)($activity['venue'] ?? '')));
        $venueAddress = $mergeScalarText('venue_address', $venueAddress, trim((string)($activity['venue_address'] ?? '')));
    }
    if ($s2Editable) {
        $generalObjectives  = $mergeScalarText('general_objectives', $generalObjectives, trim((string)($activity['general_objectives'] ?? '')));
        $specificObjectives = $mergeScalarText('specific_objectives', $specificObjectives, trim((string)($activity['specific_objectives'] ?? '')));
        $involvedSubjects   = $mergeScalarText('involved_subjects', $involvedSubjects, trim((string)($activity['involved_subjects'] ?? '')));
        $rationale          = $mergeScalarText('rationale', $rationale, trim((string)($activity['rationale'] ?? '')));
    }
    $rawEvalMethod = trim((string)($_POST['evaluation_method'] ?? ($_POST['eval_form_link'] ?? ($activity['evaluation_method'] ?? ''))));
    $mergedEvalMethod = $mergeScalarText('evaluation_method', $rawEvalMethod, trim((string)($activity['evaluation_method'] ?? '')));
    $_POST['evaluation_method'] = $mergedEvalMethod;

    // Load live-sync metadata once for concurrent table merging across all sections
    $liveTablesDecoded = [];
    try {
        $syncQ = $db->prepare("SELECT tables_json FROM proposal_live_sync WHERE sync_key = ? LIMIT 1 FOR UPDATE");
        $syncQ->execute(['act_' . $id]);
        $syncRaw = $syncQ->fetchColumn();
        if ($syncRaw) {
            $tmpLive = json_decode((string)$syncRaw, true);
            if (is_array($tmpLive)) {
                $liveTablesDecoded = $tmpLive;
            }
        }
    } catch (\Throwable $e) {}
    $lastKnownTs = !empty($_POST['last_known_updated_at']) ? (int)strtotime((string)$_POST['last_known_updated_at']) : 0;

    // Check optional columns in activities table to guarantee backward/remote database compatibility
    static $cachedActivitiesCols = null;
    if ($cachedActivitiesCols === null) {
        try {
            $cachedActivitiesCols = $db->query("SHOW COLUMNS FROM activities")->fetchAll(PDO::FETCH_COLUMN);
        } catch (\Throwable $colEx) {
            $cachedActivitiesCols = [];
        }
    }
    $hasFpCol         = empty($cachedActivitiesCols) || in_array('floor_plan_required', $cachedActivitiesCols, true);
    $hasRevSecCol     = empty($cachedActivitiesCols) || in_array('revision_sections', $cachedActivitiesCols, true);
    $hasEvalQCol      = empty($cachedActivitiesCols) || in_array('evaluation_questions', $cachedActivitiesCols, true);
    $hasSubmittedCol  = empty($cachedActivitiesCols) || in_array('submitted_at', $cachedActivitiesCols, true);
    $hasStudentOrgCol = !empty($cachedActivitiesCols) && in_array('student_org', $cachedActivitiesCols, true);
    $saveStudentOrg   = ($source === 'student_org') ? sanitize(trim((string)($_POST['student_org'] ?? ($activity['student_org'] ?? '')))) : null;

    try {
        if ($clearNotes) {
            $setClauses = [
                "title=?", "theme=?", "venue=?", "venue_address=?", "event_date=?", "start_time=?", "end_time=?",
                "target_participants=?", "general_objectives=?", "specific_objectives=?",
                "involved_subjects=?", "rationale=?", "evaluation_method=?", "source=?",
                "status=?", "revision_notes=NULL"
            ];
            $params = [
                sanitize($title), sanitize($theme), sanitize($venue), sanitize($venueAddress),
                $saveEventDate, $saveStartTime, $saveEndTime,
                (int)$targetParticipants,
                sanitize($generalObjectives), sanitize($specificObjectives),
                sanitize($involvedSubjects), sanitize($rationale),
                sanitize($_POST['evaluation_method'] ?? ($_POST['eval_form_link'] ?? ($activity['evaluation_method'] ?? ''))),
                $source, $newStatus
            ];
            if ($hasStudentOrgCol) {
                $setClauses[] = "student_org=?";
                $params[] = $saveStudentOrg ?: null;
            }
            if ($hasEvalQCol) {
                $setClauses[] = "evaluation_questions=?";
                $params[] = $evalQuestions;
            }
            if ($hasFpCol) {
                $setClauses[] = "floor_plan_required=?";
                $params[] = $fpRequiredInt;
            }
            if ($hasRevSecCol) {
                $setClauses[] = "revision_sections=NULL";
            }
            if ($hasSubmittedCol) {
                $setClauses[] = "submitted_at=?";
                $params[] = date('Y-m-d H:i:s');
            }
            $setClauses[] = "updated_at=NOW()";
            $params[] = $id;

            $db->prepare("UPDATE activities SET " . implode(', ', $setClauses) . " WHERE id=?")->execute($params);
        } else {
            $setClauses = [
                "title=?", "theme=?", "venue=?", "venue_address=?", "event_date=?", "start_time=?", "end_time=?",
                "target_participants=?", "general_objectives=?", "specific_objectives=?",
                "involved_subjects=?", "rationale=?", "evaluation_method=?", "source=?",
                "status=?"
            ];
            $params = [
                sanitize($title), sanitize($theme), sanitize($venue), sanitize($venueAddress),
                $saveEventDate, $saveStartTime, $saveEndTime,
                (int)$targetParticipants,
                sanitize($generalObjectives), sanitize($specificObjectives),
                sanitize($involvedSubjects), sanitize($rationale),
                sanitize($_POST['evaluation_method'] ?? ($_POST['eval_form_link'] ?? ($activity['evaluation_method'] ?? ''))),
                $source, $newStatus
            ];
            if ($hasEvalQCol) {
                $setClauses[] = "evaluation_questions=?";
                $params[] = $evalQuestions;
            }
            if ($hasFpCol) {
                $setClauses[] = "floor_plan_required=?";
                $params[] = $fpRequiredInt;
            }
            $setClauses[] = "updated_at=NOW()";
            $params[] = $id;

            $db->prepare("UPDATE activities SET " . implode(', ', $setClauses) . " WHERE id=?")->execute($params);
        }
    } catch (\Throwable $updEx) {
        error_log("Primary UPDATE activities query failed, retrying minimal update: " . $updEx->getMessage());
        $db->prepare("UPDATE activities SET title=?, theme=?, venue=?, event_date=?, status=?, updated_at=NOW() WHERE id=?")
           ->execute([sanitize($title), sanitize($theme), sanitize($venue), $saveEventDate, $newStatus, $id]);
    }

    // Safely persist end_date, evaluation_stakeholder, and semester if the schema columns exist
    try {
        $colCheckEnd = $db->query("SHOW COLUMNS FROM activities LIKE 'end_date'")->fetch();
        if ($colCheckEnd && $saveEndDate) {
            $db->prepare("UPDATE activities SET end_date = ? WHERE id = ?")->execute([$saveEndDate, $id]);
        }
        $allowedStakeholders = ['students', 'faculty', 'speakers_judges', 'committee_peers', 'multi_stakeholder'];
        $rawStakeholder = trim((string)($_POST['evaluation_stakeholder'] ?? ''));
        if ($rawStakeholder !== '' && in_array($rawStakeholder, $allowedStakeholders, true)) {
            $colCheckSt = $db->query("SHOW COLUMNS FROM activities LIKE 'evaluation_stakeholder'")->fetch();
            if ($colCheckSt) {
                $db->prepare("UPDATE activities SET evaluation_stakeholder = ? WHERE id = ?")->execute([$rawStakeholder, $id]);
            }
        }
        $colCheckSem = $db->query("SHOW COLUMNS FROM activities LIKE 'semester'")->fetch();
        if ($colCheckSem && !empty($saveSemester)) {
            $db->prepare("UPDATE activities SET semester = ? WHERE id = ?")->execute([$saveSemester, $id]);
        }
    } catch (\Throwable $e) {
        error_log("Error saving end_date/semester in proposal-update: " . $e->getMessage());
    }

    // Replace child tables only if their sections are editable or post-activity KPI values submitted
    $partActuals  = $_POST['part_actual_attendees'] ?? null;
    $partPreTests = $_POST['part_pre_test'] ?? null;
    $partPostTests= $_POST['part_post_test'] ?? null;

    if ($s1Editable) {
        $partSections = $_POST['part_section'] ?? $_POST['participant_section'] ?? null;
        $partCounts   = $_POST['part_count'] ?? $_POST['participant_count'] ?? null;
        $partTeachers = $_POST['part_teacher'] ?? $_POST['participant_teacher'] ?? null;
        $partUids     = $_POST['part_uid'] ?? null;

        if ($partSections !== null || $partCounts !== null) {
            try {
                try {
                    $uidColChk = $db->query("SHOW COLUMNS FROM activity_participants LIKE 'row_uid'")->fetch(PDO::FETCH_ASSOC);
                    if (!$uidColChk) {
                        $db->exec("ALTER TABLE activity_participants ADD COLUMN row_uid VARCHAR(64) NULL DEFAULT NULL AFTER row_no");
                    }
                } catch (\Throwable $e) {}

                $colCheck = $db->query("SHOW COLUMNS FROM activity_participants LIKE 'actual_attendees'")->fetch();
                $hasKpiCols = (bool)$colCheck;

                // Load existing DB rows & live-sync metadata so simultaneous additions by other contributors are preserved
                $existingMap = [];
                $existingByUid = [];
                $concurrentRowsToMerge = [];
                $liveDeletedMap = is_array($liveTablesDecoded['deleted_participant_uids'] ?? null)
                    ? $liveTablesDecoded['deleted_participant_uids']
                    : [];
                foreach (($postDeletedByTable['participants'] ?? []) as $dUid) {
                    $dClean = preg_replace('/[^a-zA-Z0-9_:-]/', '', trim((string)$dUid));
                    if ($dClean !== '') $liveDeletedMap[$dClean] = true;
                }
                $liveMetaByUid = [];
                foreach (($liveTablesDecoded['participants'] ?? []) as $lr) {
                    if (!empty($lr['uid'])) {
                        $liveMetaByUid[(string)$lr['uid']] = $lr;
                    }
                }

                $submittedUidSet = [];
                if (is_array($partUids)) {
                    foreach ($partUids as $uRaw) {
                        $uClean = preg_replace('/[^a-zA-Z0-9_:-]/', '', trim((string)$uRaw));
                        if ($uClean !== '') $submittedUidSet[$uClean] = true;
                    }
                }

                $existStmt = $db->prepare("SELECT * FROM activity_participants WHERE activity_id=? ORDER BY row_no ASC, id ASC");
                $existStmt->execute([$id]);
                foreach ($existStmt->fetchAll(PDO::FETCH_ASSOC) as $ep) {
                    $epUid = trim((string)($ep['row_uid'] ?? ''));
                    if ($epUid === '') $epUid = 'ap_' . (int)$ep['id'];
                    $existingMap[$ep['row_no']] = $ep;
                    $existingByUid[$epUid] = $ep;

                    // Preserve rows concurrently added by another collaborator after our page loaded (unless explicitly deleted)
                    if (!isset($submittedUidSet[$epUid]) && !isset($liveDeletedMap[$epUid])) {
                        $epTime = !empty($ep['updated_at']) ? strtotime((string)$ep['updated_at']) : (!empty($ep['created_at']) ? strtotime((string)$ep['created_at']) : 0);
                        $addedByOtherLive = isset($liveMetaByUid[$epUid]) && (int)($liveMetaByUid[$epUid]['updated_by'] ?? 0) !== (int)$user['id'];
                        if (($lastKnownTs > 0 && $epTime > $lastKnownTs) || $addedByOtherLive) {
                            $concurrentRowsToMerge[] = $ep;
                        }
                    }
                }

                $db->prepare("DELETE FROM activity_participants WHERE activity_id=?")->execute([$id]);

                $mergedTargetTotal = 0;
                if (is_array($partSections) || is_array($partCounts)) {
                    if ($hasKpiCols) {
                        $pStmt = $db->prepare("INSERT INTO activity_participants (activity_id, row_no, row_uid, subject_section, participants_count, actual_attendees, pre_test_score, post_test_score, learning_kpi_result, teacher_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    } else {
                        $pStmt = $db->prepare("INSERT INTO activity_participants (activity_id, row_no, row_uid, subject_section, participants_count, teacher_name) VALUES (?, ?, ?, ?, ?, ?)");
                    }

                    $rowNo = 1;
                    $loopList = is_array($partSections) ? $partSections : $partCounts;
                    foreach ($loopList as $i => $item) {
                        $secText = sanitize($partSections[$i] ?? '');
                        $cntVal  = max(0, (int)($partCounts[$i] ?? 0));
                        $rawTeacher = $partTeachers[$i] ?? '';
                        if (is_array($rawTeacher)) {
                            $tVal = implode(', ', array_filter(array_map('trim', array_map('sanitize', $rawTeacher))));
                        } else {
                            $tVal = sanitize((string)$rawTeacher);
                        }
                        $rowUidVal = (is_array($partUids) && !empty($partUids[$i]))
                            ? substr(preg_replace('/[^a-zA-Z0-9_:-]/', '', trim((string)$partUids[$i])), 0, 64)
                            : '';
                        if ($rowUidVal === '') {
                            $rowUidVal = 'row_' . $rowNo . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
                        }

                        $actVal = null;
                        $preVal = null;
                        $postVal = null;
                        $kpiOutcome = null;

                        $matchExist = $existingByUid[$rowUidVal] ?? ($existingMap[$rowNo] ?? null);
                        if ($s9Editable) {
                            if (is_array($partActuals) && isset($partActuals[$i]) && $partActuals[$i] !== '' && is_numeric($partActuals[$i])) {
                                $actVal = max(0, (int)$partActuals[$i]);
                            } elseif (isset($matchExist['actual_attendees'])) {
                                $actVal = $matchExist['actual_attendees'];
                            }

                            if (is_array($partPreTests) && isset($partPreTests[$i]) && $partPreTests[$i] !== '' && is_numeric($partPreTests[$i])) {
                                $preVal = (float)$partPreTests[$i];
                            } elseif (isset($matchExist['pre_test_score'])) {
                                $preVal = $matchExist['pre_test_score'];
                            }

                            if (is_array($partPostTests) && isset($partPostTests[$i]) && $partPostTests[$i] !== '' && is_numeric($partPostTests[$i])) {
                                $postVal = (float)$partPostTests[$i];
                            } elseif (isset($matchExist['post_test_score'])) {
                                $postVal = $matchExist['post_test_score'];
                            }

                            if ($preVal !== null && $postVal !== null) {
                                $diff = $postVal - $preVal;
                                $kpiOutcome = ($diff >= 0 ? '+' : '') . number_format($diff, 1) . ' pts';
                            } elseif (isset($matchExist['learning_kpi_result'])) {
                                $kpiOutcome = $matchExist['learning_kpi_result'];
                            }
                        } else {
                            // Section 9 is locked: discard any submitted KPI changes and preserve existing database values
                            if ($matchExist) {
                                $actVal     = $matchExist['actual_attendees'] ?? null;
                                $preVal     = $matchExist['pre_test_score'] ?? null;
                                $postVal    = $matchExist['post_test_score'] ?? null;
                                $kpiOutcome = $matchExist['learning_kpi_result'] ?? null;
                            }
                        }

                        if ($secText !== '' || $cntVal > 0 || $tVal !== '' || $actVal !== null || $preVal !== null || $postVal !== null) {
                            if ($hasKpiCols) {
                                $pStmt->execute([$id, $rowNo, $rowUidVal, $secText, $cntVal, $actVal, $preVal, $postVal, $kpiOutcome, $tVal]);
                            } else {
                                $pStmt->execute([$id, $rowNo, $rowUidVal, $secText, $cntVal, $tVal]);
                            }
                            $mergedTargetTotal += $cntVal;
                            $rowNo++;
                        }
                    }

                    // Append any sections concurrently added by other collaborators
                    foreach ($concurrentRowsToMerge as $cRow) {
                        $cUid = trim((string)($cRow['row_uid'] ?? '')) ?: ('ap_' . (int)$cRow['id']);
                        $cSec = trim((string)($cRow['subject_section'] ?? ''));
                        $cCnt = max(0, (int)($cRow['participants_count'] ?? 0));
                        $cTch = trim((string)($cRow['teacher_name'] ?? ''));
                        if ($cSec === '' && $cCnt === 0 && $cTch === '') continue;
                        if ($hasKpiCols) {
                            $pStmt->execute([$id, $rowNo, $cUid, $cSec, $cCnt, $cRow['actual_attendees'] ?? null, $cRow['pre_test_score'] ?? null, $cRow['post_test_score'] ?? null, $cRow['learning_kpi_result'] ?? null, $cTch]);
                        } else {
                            $pStmt->execute([$id, $rowNo, $cUid, $cSec, $cCnt, $cTch]);
                        }
                        $mergedTargetTotal += $cCnt;
                        $rowNo++;
                    }
                    if ($mergedTargetTotal > 0) {
                        $db->prepare("UPDATE activities SET target_participants = ? WHERE id = ?")->execute([$mergedTargetTotal, $id]);
                    }
                }
            } catch (\Throwable $e) {
                error_log("Error saving activity_participants in proposal-update: " . $e->getMessage());
            }
        }
    } elseif (!$s1Editable && $s9Editable && ($partActuals !== null || $partPreTests !== null || $partPostTests !== null)) {
        // Section 1 is locked, but Section 9 IS editable: update post-activity KPI values without altering participant structure
        try {
            $existStmt = $db->prepare("SELECT id, row_no, actual_attendees, pre_test_score, post_test_score, learning_kpi_result FROM activity_participants WHERE activity_id=? ORDER BY row_no ASC, id ASC");
            $existStmt->execute([$id]);
            $existingParts = $existStmt->fetchAll(PDO::FETCH_ASSOC);

            $updateKpiStmt = $db->prepare("UPDATE activity_participants SET actual_attendees=?, pre_test_score=?, post_test_score=?, learning_kpi_result=? WHERE id=?");
            foreach ($existingParts as $i => $ep) {
                $actVal = (is_array($partActuals) && isset($partActuals[$i]) && $partActuals[$i] !== '' && is_numeric($partActuals[$i])) ? max(0, (int)$partActuals[$i]) : ($ep['actual_attendees'] ?? null);
                $preVal = (is_array($partPreTests) && isset($partPreTests[$i]) && $partPreTests[$i] !== '' && is_numeric($partPreTests[$i])) ? (float)$partPreTests[$i] : ($ep['pre_test_score'] ?? null);
                $postVal = (is_array($partPostTests) && isset($partPostTests[$i]) && $partPostTests[$i] !== '' && is_numeric($partPostTests[$i])) ? (float)$partPostTests[$i] : ($ep['post_test_score'] ?? null);
                $kpiOutcome = null;
                if ($preVal !== null && $postVal !== null) {
                    $diff = $postVal - $preVal;
                    $kpiOutcome = ($diff >= 0 ? '+' : '') . number_format($diff, 1) . ' pts';
                } else {
                    $kpiOutcome = $ep['learning_kpi_result'] ?? null;
                }
                $updateKpiStmt->execute([$actVal, $preVal, $postVal, $kpiOutcome, $ep['id']]);
            }
        } catch (\Throwable $e) {
            error_log("Error updating post-activity participant KPIs: " . $e->getMessage());
        }
    }

    $buildExplicitDeletedMap = static function (string $tblKey, string $liveDelKey) use ($postDeletedByTable, $liveTablesDecoded): array {
        $map = [];
        foreach (($postDeletedByTable[$tblKey] ?? []) as $dUid) {
            $c = preg_replace('/[^a-zA-Z0-9_:-]/', '', trim((string)$dUid));
            if ($c !== '') $map[$c] = true;
        }
        foreach (array_keys($liveTablesDecoded[$liveDelKey] ?? []) as $dUid) {
            $c = preg_replace('/[^a-zA-Z0-9_:-]/', '', trim((string)$dUid));
            if ($c !== '') $map[$c] = true;
        }
        return $map;
    };
    $buildLiveMetaByUid = static function (string $tblKey) use ($liveTablesDecoded): array {
        $map = [];
        foreach (($liveTablesDecoded[$tblKey] ?? []) as $lr) {
            if (!empty($lr['uid'])) {
                $map[(string)$lr['uid']] = $lr;
            }
        }
        return $map;
    };
    $curUidInt = (int)($user['id'] ?? 0);

    if ($s3Editable && isset($_POST['mat_item']) && is_array($_POST['mat_item'])) {
        $hasBillingFields = false;
        try {
            $colCheckBill = $db->query("SHOW COLUMNS FROM materials LIKE 'billing_unit'")->fetch();
            $hasBillingFields = !empty($colCheckBill);
        } catch (\Throwable $e) {}

        $matCols = $hasBillingFields
            ? ['item_name', 'description', 'quantity', 'provider', 'billing_unit', 'rate', 'est_cost']
            : ['item_name', 'description', 'quantity', 'provider', 'est_cost'];

        $matRows = [];
        $matUids = $_POST['mat_uid'] ?? [];
        foreach ($_POST['mat_item'] as $i => $name) {
            if (!trim((string)$name)) continue;
            $rUid = normalizeCollabRowUid($matUids[$i] ?? '', 'mat_', (int)$i);
            $matProvider = sanitize($_POST['mat_provider'][$i] ?? 'in_house');
            if ($matProvider === 'in_house') {
                $matUnit = 'fixed';
                $matRate = 0.0;
                $matCost = 0.0;
            } else {
                $matUnit = sanitize($_POST['mat_unit'][$i] ?? 'fixed');
                $matRate = max(0.0, (float)($_POST['mat_rate'][$i] ?? 0));
                $matCost = max(0.0, (float)($_POST['mat_cost'][$i] ?? 0));
            }
            $rowItem = [
                'uid'         => $rUid,
                'item_name'   => sanitize($name),
                'description' => sanitize($_POST['mat_desc'][$i] ?? ''),
                'quantity'    => (int)($_POST['mat_qty'][$i] ?? 1),
                'provider'    => $matProvider,
                'est_cost'    => $matCost,
            ];
            if ($hasBillingFields) {
                $rowItem['billing_unit'] = $matUnit;
                $rowItem['rate'] = $matRate;
            }
            $matRows[] = $rowItem;
        }

        reconcileDynamicTableRowsByUid(
            $db,
            $id,
            'materials',
            'mat_',
            $matRows,
            $matCols,
            $buildExplicitDeletedMap('materials', 'deleted_materials_uids'),
            $lastKnownTs,
            $buildLiveMetaByUid('materials'),
            $curUidInt,
            true
        );
    }

    if ($s6Editable) {
        $invMode = in_array($_POST['invitation_mode'] ?? ($activity['invitation_mode'] ?? 'create'), ['create', 'upload'], true)
            ? ($_POST['invitation_mode'] ?? ($activity['invitation_mode'] ?? 'create'))
            : 'create';
        $savedInvitationPath = $activity['invitation_path'] ?? null;
        if (!empty($_FILES['invitation_file']['name'])) {
            $invPath = uploadFile($_FILES['invitation_file'], 'invitations', $id);
            if ($invPath) {
                $savedInvitationPath = $invPath;
            }
        } elseif (($_POST['remove_invitation'] ?? '0') === '1') {
            $savedInvitationPath = null;
        }
        try {
            $colCheckInv = $db->query("SHOW COLUMNS FROM activities LIKE 'invitation_mode'")->fetch();
            if ($colCheckInv) {
                $db->prepare("UPDATE activities SET invitation_mode = ?, invitation_path = ? WHERE id = ?")
                   ->execute([$invMode, $savedInvitationPath, $id]);
            }
        } catch (\Throwable $e) {}

        if (isset($_POST['prog_segment']) && is_array($_POST['prog_segment'])) {
            $progRows = [];
            $progUids = $_POST['prog_uid'] ?? [];
            $sortIdx = 0;
            foreach ($_POST['prog_segment'] as $i => $seg) {
                if (!trim((string)$seg)) continue;
                $rawPic = $_POST['prog_pic'][$i] ?? '';
                $pic = function_exists('autoCapitalizeText') ? autoCapitalizeText($rawPic) : $rawPic;
                $rawProgTime = trim((string)($_POST['prog_time'][$i] ?? ''));
                $cleanProgTime = ($rawProgTime !== '') ? (function_exists('to24HourTime') ? to24HourTime($rawProgTime) : $rawProgTime) : null;
                $progRows[] = [
                    'uid'         => normalizeCollabRowUid($progUids[$i] ?? '', 'prog_', (int)$i),
                    'time_slot'   => $cleanProgTime,
                    'segment'     => sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($seg) : $seg),
                    'description' => sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($_POST['prog_desc'][$i] ?? '') : ($_POST['prog_desc'][$i] ?? '')),
                    'person_ic'   => sanitize($pic),
                    'sort_order'  => $sortIdx++,
                ];
            }
            reconcileDynamicTableRowsByUid(
                $db,
                $id,
                'program_sequence',
                'prog_',
                $progRows,
                ['time_slot', 'segment', 'description', 'person_ic', 'sort_order'],
                $buildExplicitDeletedMap('program', 'deleted_program_uids'),
                $lastKnownTs,
                $buildLiveMetaByUid('program'),
                $curUidInt,
                true
            );
        }

        if (isset($_POST['sched_event']) && is_array($_POST['sched_event'])) {
            $schedRows = [];
            $schedUids = $_POST['sched_uid'] ?? [];
            foreach ($_POST['sched_event'] as $i => $ev) {
                if (!trim((string)$ev)) continue;
                $rawOrg = $_POST['sched_organizer'][$i] ?? '';
                $org = function_exists('autoCapitalizeText') ? autoCapitalizeText($rawOrg) : $rawOrg;
                $schedType = trim($_POST['sched_type'][$i] ?? 'main_event');
                if (!in_array($schedType, ['preparation', 'main_event', 'sub_event'], true)) {
                    $schedType = 'main_event';
                }
                $rawSchedDate = trim((string)($_POST['sched_date'][$i] ?? ''));
                $schedRows[] = [
                    'uid'           => normalizeCollabRowUid($schedUids[$i] ?? '', 'sched_', (int)$i),
                    'sched_date'    => $rawSchedDate !== '' ? $rawSchedDate : null,
                    'event_name'    => sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($ev) : $ev),
                    'schedule_type' => $schedType,
                    'venue'         => sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($_POST['sched_venue'][$i] ?? '') : ($_POST['sched_venue'][$i] ?? '')),
                    'organizer'     => sanitize($org),
                ];
            }
            reconcileDynamicTableRowsByUid(
                $db,
                $id,
                'schedules',
                'sched_',
                $schedRows,
                ['sched_date', 'event_name', 'schedule_type', 'venue', 'organizer'],
                $buildExplicitDeletedMap('schedules', 'deleted_schedules_uids'),
                $lastKnownTs,
                $buildLiveMetaByUid('schedules'),
                $curUidInt,
                true
            );
        }
    }

    if ($s5Editable && isset($_POST['mp_role']) && is_array($_POST['mp_role'])) {
        $hasMpCountCol = false;
        try {
            $colCheckMp = $db->query("SHOW COLUMNS FROM manpower LIKE 'member_count'")->fetch();
            $hasMpCountCol = !empty($colCheckMp);
        } catch (\Throwable $e) {}

        $mpCols = $hasMpCountCol
            ? ['role', 'assigned_person', 'type', 'member_count']
            : ['role', 'assigned_person', 'type'];

        $mpRows = [];
        $mpUids = $_POST['mp_uid'] ?? [];
        foreach ($_POST['mp_role'] as $i => $role) {
            if (!trim((string)$role)) continue;
            $rawMpType = strtolower(trim((string)($_POST['mp_type'][$i] ?? 'faculty')));
            $normMpType = in_array($rawMpType, ['faculty', 'staff', 'student'], true) ? $rawMpType : 'faculty';
            $rawPerson = $_POST['mp_person'][$i] ?? '';
            $person = function_exists('autoCapitalizeText') ? autoCapitalizeText($rawPerson) : $rawPerson;
            $memberCount = max(0, (int)($_POST['mp_member_count'][$i] ?? 1));
            $mpItem = [
                'uid'             => normalizeCollabRowUid($mpUids[$i] ?? '', 'mp_', (int)$i),
                'role'            => sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($role) : $role),
                'assigned_person' => sanitize($person),
                'type'            => $normMpType,
            ];
            if ($hasMpCountCol) {
                $mpItem['member_count'] = $memberCount;
            }
            $mpRows[] = $mpItem;
        }
        reconcileDynamicTableRowsByUid(
            $db,
            $id,
            'manpower',
            'mp_',
            $mpRows,
            $mpCols,
            $buildExplicitDeletedMap('manpower', 'deleted_manpower_uids'),
            $lastKnownTs,
            $buildLiveMetaByUid('manpower'),
            $curUidInt,
            true
        );
    }

    if ($s7Editable) {
        $prevGlRow = null;
        try {
            $prevGl = $db->prepare("SELECT * FROM guidelines WHERE activity_id = ? LIMIT 1");
            $prevGl->execute([$id]);
            $prevGlRow = $prevGl->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (\Throwable $e) {}

        $existingGlAttach = $prevGlRow['attachment_path'] ?? null;
        $savedGuidelinesAttach = $existingGlAttach;
        if (!empty($_FILES['guidelines_attachment']['name'])) {
            $glPath = uploadFile($_FILES['guidelines_attachment'], 'guidelines', $id);
            if ($glPath) {
                $savedGuidelinesAttach = $glPath;
            }
        }

        $glMechanics = $mergeScalarText('guidelines_mechanics', sanitize($_POST['guidelines_mechanics'] ?? ''), trim((string)($prevGlRow['mechanics'] ?? '')));
        $glCriteria  = $mergeScalarText('guidelines_criteria', sanitize($_POST['guidelines_criteria'] ?? ''), trim((string)($prevGlRow['criteria'] ?? '')));
        $glScoring   = $mergeScalarText('guidelines_scoring', sanitize($_POST['guidelines_scoring'] ?? ''), trim((string)($prevGlRow['scoring_system'] ?? '')));
        $glRegAwards = $mergeScalarText('guidelines_regular_awards', sanitize($_POST['guidelines_regular_awards'] ?? ''), trim((string)($prevGlRow['regular_awards'] ?? '')));
        $glSpecAward = $mergeScalarText('guidelines_awards', sanitize($_POST['guidelines_awards'] ?? ''), trim((string)($prevGlRow['special_awards'] ?? '')));

        $db->prepare("DELETE FROM guidelines WHERE activity_id=?")->execute([$id]);
        $hasGlExtraCols = false;
        try {
            $colCheckGl = $db->query("SHOW COLUMNS FROM guidelines LIKE 'regular_awards'")->fetch();
            $hasGlExtraCols = !empty($colCheckGl);
        } catch (\Throwable $e) {}

        if ($hasGlExtraCols) {
            $db->prepare("INSERT INTO guidelines(activity_id,mechanics,criteria,scoring_system,regular_awards,special_awards,attachment_path)VALUES(?,?,?,?,?,?,?)")->execute([
                $id,
                $glMechanics,
                $glCriteria,
                $glScoring,
                $glRegAwards,
                $glSpecAward,
                $savedGuidelinesAttach
            ]);
        } else {
            $db->prepare("INSERT INTO guidelines(activity_id,mechanics,criteria,scoring_system,special_awards)VALUES(?,?,?,?,?)")->execute([
                $id, $glMechanics, $glCriteria, $glScoring, $glSpecAward
            ]);
        }
    }

    // Faculty Tasks Reconciliation
    $s8Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['faculty_tasks']);
    if ($s8Editable) {
        $existingTasksStmt = $db->prepare("SELECT id, assigned_user_id, created_at, updated_at FROM faculty_tasks WHERE activity_id = ?");
        $existingTasksStmt->execute([$id]);
        $existingTaskRows = $existingTasksStmt->fetchAll(PDO::FETCH_ASSOC);
        $existingTaskIdsMap = [];
        $existingTaskAssigneesMap = [];
        $existingTaskTsMap = [];
        foreach ($existingTaskRows as $er) {
            $tid = (int)$er['id'];
            $existingTaskIdsMap[$tid] = true;
            $existingTaskAssigneesMap[$tid] = $er['assigned_user_id'] ? (int)$er['assigned_user_id'] : null;
            $existingTaskTsMap[$tid] = !empty($er['updated_at']) ? (int)strtotime((string)$er['updated_at']) : (!empty($er['created_at']) ? (int)strtotime((string)$er['created_at']) : 0);
        }

        $submittedKeepIds = [];

        $updateTaskStmt = $db->prepare("
            UPDATE faculty_tasks 
            SET assigned_user_id = ?,
                faculty_name = ?,
                assigned_task = ?,
                task_title = ?,
                contribution_desc = ?,
                task_description = ?,
                role_in_event = ?,
                start_date = ?,
                due_date = ?
            WHERE id = ? AND activity_id = ?
        ");

        $insertTaskStmt = $db->prepare("
            INSERT INTO faculty_tasks (
                activity_id, assigned_user_id, faculty_name, assigned_task,
                task_title, contribution_desc, task_description, role_in_event,
                start_date, due_date, status, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Not Started', ?)
        ");

        $facultyLookupStmt = $db->prepare("SELECT id, name FROM users WHERE id = ? AND role IN ('faculty', 'program_head', 'admin1', 'admin2') LIMIT 1");

        $taskNotificationsToSend = [];
        $taskItems = !empty($_POST['ft_task']) && is_array($_POST['ft_task'])
            ? $_POST['ft_task']
            : (!empty($_POST['ft_name']) && is_array($_POST['ft_name']) ? $_POST['ft_name'] : []);

        if (!empty($taskItems)) {
            foreach ($taskItems as $i => $itemVal) {
                $rawTaskTitle = $_POST['ft_task'][$i] ?? '';
                $tTitle = sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($rawTaskTitle) : $rawTaskTitle);
                $rawTaskId = isset($_POST['ft_id'][$i]) ? (int)$_POST['ft_id'][$i] : 0;
                $rawUserId = isset($_POST['ft_user_id'][$i]) && is_numeric($_POST['ft_user_id'][$i]) ? (int)$_POST['ft_user_id'][$i] : 0;
                $rawSubName = $_POST['ft_name'][$i] ?? '';
                $submittedName = sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($rawSubName) : $rawSubName);

                if ($tTitle === '' && $submittedName === '' && $rawUserId === 0 && $rawTaskId === 0) {
                    continue;
                }

                $assignedUserId = null;
                $facultyName = $submittedName !== '' ? $submittedName : null;

                if ($rawUserId > 0) {
                    $facultyLookupStmt->execute([$rawUserId]);
                    $fUser = $facultyLookupStmt->fetch(PDO::FETCH_ASSOC);
                    if ($fUser) {
                        $assignedUserId = (int)$fUser['id'];
                        $facultyName = $fUser['name'];
                    } else {
                        if ($action === 'submit') {
                            $db->rollBack();
                            if ($isAjax) {
                                http_response_code(422);
                                header('Content-Type: application/json; charset=utf-8');
                                echo json_encode(['success' => false, 'error_code' => 'invalid_faculty_assignment', 'error' => 'Invalid faculty member assigned.']);
                                exit;
                            }
                            header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id=" . $id . "&error=invalid_faculty_assignment");
                            exit;
                        } else {
                            $assignedUserId = null;
                            $facultyName = $submittedName !== '' ? $submittedName : null;
                        }
                    }
                }

                $tDesc  = sanitize($_POST['ft_contribution'][$i] ?? '');
                $tRole  = sanitize($_POST['ft_role'][$i] ?? '');

                // Validate optional start date and due date (YYYY-MM-DD)
                $startDate = null;
                if (!empty($_POST['ft_start_date'][$i])) {
                    $rawStartDate = trim($_POST['ft_start_date'][$i]);
                    $sObj = DateTime::createFromFormat('Y-m-d', $rawStartDate);
                    if ($sObj && $sObj->format('Y-m-d') === $rawStartDate) {
                        $startDate = $rawStartDate;
                    }
                }

                $dueDate = null;
                if (!empty($_POST['ft_due_date'][$i])) {
                    $rawDate = trim($_POST['ft_due_date'][$i]);
                    $dObj = DateTime::createFromFormat('Y-m-d', $rawDate);
                    if ($dObj && $dObj->format('Y-m-d') === $rawDate) {
                        $dueDate = $rawDate;
                    } else {
                        if ($action === 'submit') {
                            $db->rollBack();
                            if ($isAjax) {
                                http_response_code(400);
                                header('Content-Type: application/json; charset=utf-8');
                                echo json_encode(['success' => false, 'error_code' => 'invalid_task_deadline', 'error' => 'Invalid task deadline format.']);
                                exit;
                            }
                            header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id=" . $id . "&error=invalid_task_deadline");
                            exit;
                        } else {
                            $dueDate = null;
                        }
                    }
                }

                if ($rawTaskId > 0 && isset($existingTaskIdsMap[$rawTaskId])) {
                    $prevAssignee = $existingTaskAssigneesMap[$rawTaskId] ?? null;
                    $updateTaskStmt->execute([
                        $assignedUserId, $facultyName, $tTitle, $tTitle, $tDesc, $tDesc, $tRole, $startDate, $dueDate, $rawTaskId, $id
                    ]);
                    $submittedKeepIds[] = $rawTaskId;

                    // Notify new assignee if task was newly assigned or reassigned to a different person (only on non-drafts)
                    if ($assignedUserId && $assignedUserId !== $prevAssignee && $newStatus !== 'draft') {
                        $taskNotificationsToSend[] = [
                            'user_id'    => $assignedUserId,
                            'task_title' => $tTitle,
                            'due_date'   => $dueDate
                        ];
                    }
                } else {
                    $insertTaskStmt->execute([
                        $id, $assignedUserId, $facultyName, $tTitle, $tTitle, $tDesc, $tDesc, $tRole, $startDate, $dueDate, $user['id'] ?? null
                    ]);
                    if ($assignedUserId && $newStatus !== 'draft') {
                        $taskNotificationsToSend[] = [
                            'user_id'    => $assignedUserId,
                            'task_title' => $tTitle,
                            'due_date'   => $dueDate
                        ];
                    }
                }
            }
        }

        // Handle omitted tasks: only delete if the task has NO deliverables and NO reminder logs
        $checkDeliv = $db->prepare("SELECT COUNT(*) FROM task_deliverables WHERE task_id = ?");
        $checkRemind = $db->prepare("SELECT COUNT(*) FROM task_reminder_logs WHERE task_id = ?");
        $deleteTaskStmt = $db->prepare("DELETE FROM faculty_tasks WHERE id = ? AND activity_id = ?");

        foreach (array_keys($existingTaskIdsMap) as $oldTaskId) {
            if (!in_array($oldTaskId, $submittedKeepIds, true)) {
                $tTs = $existingTaskTsMap[$oldTaskId] ?? 0;
                if ($lastKnownTs > 0 && $tTs > $lastKnownTs) {
                    continue; // Concurrent faculty task added after our load
                }
                $checkDeliv->execute([$oldTaskId]);
                $hasDeliv = ((int)$checkDeliv->fetchColumn() > 0);

                $checkRemind->execute([$oldTaskId]);
                $hasRemind = ((int)$checkRemind->fetchColumn() > 0);

                if (!$hasDeliv && !$hasRemind) {
                    $deleteTaskStmt->execute([$oldTaskId, $id]);
                }
                // If it has deliverables or reminder logs, preserve the task to prevent orphaned records and history loss
            }
        }
    }

    // Floor plan update
    if (!empty($_FILES['supporting_doc_files']['name']) && is_array($_FILES['supporting_doc_files']['name'])) {
        $supDocStmt = $db->prepare("INSERT INTO documents (activity_id, doc_type, file_name, file_path, uploaded_by) VALUES (?, 'proposal', ?, ?, ?)");
        foreach ($_FILES['supporting_doc_files']['name'] as $sIdx => $sName) {
            if (!$sName || ($_FILES['supporting_doc_files']['error'][$sIdx] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
            $sFile = [
                'name'     => $sName,
                'tmp_name' => $_FILES['supporting_doc_files']['tmp_name'][$sIdx],
                'size'     => $_FILES['supporting_doc_files']['size'][$sIdx],
                'error'    => $_FILES['supporting_doc_files']['error'][$sIdx],
            ];
            $sPath = uploadFile($sFile, 'supporting', $id);
            if ($sPath) {
                $sCat = sanitize($_POST['supporting_doc_category'][$sIdx] ?? 'Supporting Document');
                $sLabel = mb_substr("{$sCat} - " . sanitize($sName), 0, 290, 'UTF-8');
                $supDocStmt->execute([$id, $sLabel, $sPath, $user['id']]);
            }
        }
    }
    $checkFp = $db->prepare("SELECT id, file_path, notes, canvas_json FROM floor_plans WHERE activity_id=?");
    $checkFp->execute([$id]);
    $existingFpRecord = $checkFp->fetch();
    $previousFloorPlanPath = $existingFpRecord['file_path'] ?? null;

    $fpJsonHasShapes = static function (?string $raw): bool {
        if (!$raw) return false;
        $dec = json_decode($raw, true);
        if (!is_array($dec)) return false;
        if (!empty($dec['shapes']) && is_array($dec['shapes']) && count($dec['shapes']) > 0) return true;
        if (!empty($dec['floors']) && is_array($dec['floors'])) {
            foreach ($dec['floors'] as $fl) {
                if (!empty($fl['shapes']) && is_array($fl['shapes']) && count($fl['shapes']) > 0) return true;
            }
        }
        return false;
    };

    $saveFpNotes = sanitize($_POST['floor_plan_notes'] ?? '');
    $saveFpNotes = $mergeScalarText('floor_plan_notes', $saveFpNotes, trim((string)($existingFpRecord['notes'] ?? '')));
    $rawPostFpJson = $_POST['floor_plan_json'] ?? null;
    $existingHasShapes = $fpJsonHasShapes($existingFpRecord['canvas_json'] ?? null);
    $submittedHasShapes = $fpJsonHasShapes(is_string($rawPostFpJson) ? $rawPostFpJson : null);
    // Preserve non-empty server canvas JSON if this tab did not draw or explicitly replace it
    $saveFpJson = ($submittedHasShapes || !$existingHasShapes) ? $rawPostFpJson : ($existingFpRecord['canvas_json'] ?? $rawPostFpJson);

    $path = null;
    $hasNewImage = false;
    if (!empty($_FILES['floor_plan_file']['name'])) {
        $path = uploadFile($_FILES['floor_plan_file'], 'floorplans', $id);
        if ($path === false) {
            $db->rollBack();
            header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=upload_failed");
            exit;
        }
        $newlyCreatedDiskPath = UPLOAD_PATH . $path;
        $hasNewImage = true;
    } elseif (!empty($_POST['floor_plan_image']) && ($submittedHasShapes || !$existingFpRecord)) {
        $rawImg = (string)$_POST['floor_plan_image'];
        $commaPos = strpos($rawImg, ',');
        $imgData = ($commaPos !== false) ? base64_decode(substr($rawImg, $commaPos + 1), true) : false;
        if ($imgData !== false && strlen($imgData) > 150) {
            $filename = 'fp_' . $id . '_' . time() . '.png';
            $uploadDir = __DIR__ . '/../uploads/floorplans/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);
            file_put_contents($uploadDir . $filename, $imgData);
            $newlyCreatedDiskPath = $uploadDir . $filename;
            $path = 'uploads/floorplans/' . $filename;
            $hasNewImage = true;
            if (function_exists('attemptOneDriveArchiveCopy')) {
                attemptOneDriveArchiveCopy($newlyCreatedDiskPath, $filename, 'floorplans', $id);
            }
        }
    }

    if ($hasNewImage) {
        if ($existingFpRecord) {
            $db->prepare("UPDATE floor_plans SET file_path=?, notes=?, canvas_json=? WHERE activity_id=?")
               ->execute([$path, ($saveFpNotes !== '' ? $saveFpNotes : ($existingFpRecord['notes'] ?? '')), ($saveFpJson ? $saveFpJson : ($existingFpRecord['canvas_json'] ?? null)), $id]);
        } else {
            $fp = $db->prepare("INSERT INTO floor_plans(activity_id,file_path,notes,canvas_json) VALUES (?,?,?,?)");
            $fp->execute([$id, $path, $saveFpNotes, $saveFpJson]);
        }
    } else {
        if ($existingFpRecord) {
            $finalNotes = ($saveFpNotes !== '') ? $saveFpNotes : $existingFpRecord['notes'];
            $finalJson = ($saveFpJson !== null && $saveFpJson !== '') ? $saveFpJson : $existingFpRecord['canvas_json'];
            $db->prepare("UPDATE floor_plans SET notes=?, canvas_json=? WHERE activity_id=?")
               ->execute([$finalNotes, $finalJson, $id]);
        } elseif ($floorPlanRequired && ($saveFpNotes !== '' || ($saveFpJson !== null && $saveFpJson !== ''))) {
            $fp = $db->prepare("INSERT INTO floor_plans(activity_id,file_path,notes,canvas_json) VALUES (?,?,?,?)");
            $fp->execute([$id, null, $saveFpNotes, $saveFpJson]);
        }
    }

    // 8.5 Poster update or removal
    $savedPosterPath = null;
    if (!empty($_FILES['poster_file']['name'])) {
        $posterPath = uploadFile($_FILES['poster_file'], 'posters', $id);
        if ($posterPath) {
            $db->prepare("UPDATE activities SET poster_path=? WHERE id=?")->execute([$posterPath, $id]);
            $savedPosterPath = $posterPath;
        }
    } elseif ($s1Editable && ($_POST['remove_poster'] ?? '0') === '1') {
        $db->prepare("UPDATE activities SET poster_path=NULL WHERE id=?")->execute([$id]);
        $savedPosterPath = '';
    }

    // KPIs (Section 9)
    if ($s9Editable && (isset($_POST['kpi_indicator']) || isset($_POST['kpi_criteria']))) {
        $kpiRows = [];
        $kpiUids = $_POST['kpi_uid'] ?? [];
        if (!empty($_POST['kpi_indicator']) && is_array($_POST['kpi_indicator'])) {
            foreach ($_POST['kpi_indicator'] as $i => $ind) {
                $cleanInd = sanitize((string)$ind);
                $cleanTgt = sanitize((string)($_POST['kpi_target'][$i] ?? ''));
                $cleanMtd = sanitize((string)($_POST['kpi_method'][$i] ?? ''));
                if ($cleanInd === '' && $cleanTgt === '' && $cleanMtd === '') continue;
                $kpiRows[] = [
                    'uid'               => normalizeCollabRowUid($kpiUids[$i] ?? '', 'kpi_', (int)$i),
                    'indicator'         => $cleanInd,
                    'target_metric'     => $cleanTgt,
                    'evaluation_method' => $cleanMtd,
                ];
            }
        } elseif (!empty($_POST['kpi_criteria']) && is_array($_POST['kpi_criteria'])) {
            foreach ($_POST['kpi_criteria'] as $i => $crit) {
                $cleanCrit = sanitize((string)$crit);
                if ($cleanCrit === '') continue;
                $target = isset($_POST['kpi_rating'][$i]) ? ('Rating: ' . $_POST['kpi_rating'][$i]) : '';
                $kpiRows[] = [
                    'uid'               => normalizeCollabRowUid($kpiUids[$i] ?? '', 'kpi_', (int)$i),
                    'indicator'         => $cleanCrit,
                    'target_metric'     => sanitize($target),
                    'evaluation_method' => 'Student Evaluation',
                ];
            }
        }
        reconcileDynamicTableRowsByUid(
            $db,
            $id,
            'kpi_evaluations',
            'kpi_',
            $kpiRows,
            ['indicator', 'target_metric', 'evaluation_method'],
            $buildExplicitDeletedMap('kpi', 'deleted_kpi_uids'),
            $lastKnownTs,
            $buildLiveMetaByUid('kpi'),
            $curUidInt,
            true
        );
    }

    // Routing on resubmit
    if ($newStatus === 'submitted') {
        // Find last return reviewer role
        $logStmt = $db->prepare("
            SELECT al.*, u.role
            FROM approval_logs al
            JOIN users u ON al.reviewer_id = u.id
            WHERE al.activity_id = ? AND al.action = 'returned_for_revision'
            ORDER BY al.acted_at DESC LIMIT 1
        ");
        $logStmt->execute([$id]);
        $lastReturn = $logStmt->fetch();

        $currSource = $activity['source'] ?? $source ?? 'faculty';
        $submitterRole = $user['role'] ?? 'faculty';
        $wfSettings = function_exists('getWorkflowSettings') ? getWorkflowSettings($db) : ['approver_count' => 'default'];
        $wfCount = $wfSettings['approver_count'] ?? 'default';

        if ($wfCount === '1' || $submitterRole === 'admin2') {
            // 1-Approver mode or Events Committee Head (admin2) own proposal -> straight to Dean
            $nextStatus = 'pending_final_approval';
            $notifyRole = 'dean';
        } elseif ($lastReturn) {
            if ($lastReturn['role'] === 'admin1') {
                $nextStatus = ($submitterRole === 'admin1' && $currSource === 'student_org') ? ($wfCount === '2' ? 'pending_final_approval' : 'endorsed') : 'submitted';
                $notifyRole = ($submitterRole === 'admin1') ? ($wfCount === '2' ? 'dean' : 'admin2') : (($currSource === 'student_org') ? 'admin1' : 'admin2');
            } elseif ($lastReturn['role'] === 'admin2') {
                $nextStatus = ($currSource === 'student_org') ? 'endorsed' : 'submitted';
                $notifyRole = 'admin2';
            } elseif ($lastReturn['role'] === 'dean') {
                $nextStatus = 'pending_final_approval';
                $notifyRole = 'dean';
            } else {
                $nextStatus = ($submitterRole === 'admin1' && $currSource === 'student_org') ? ($wfCount === '2' ? 'pending_final_approval' : 'endorsed') : 'submitted';
                $notifyRole = ($submitterRole === 'admin1') ? ($wfCount === '2' ? 'dean' : 'admin2') : (($currSource === 'student_org') ? 'admin1' : 'admin2');
            }
        } else {
            // Default routing by source & submitter
            if ($submitterRole === 'admin1' && $currSource === 'student_org') {
                $nextStatus = ($wfCount === '2') ? 'pending_final_approval' : 'endorsed';
                $notifyRole = ($wfCount === '2') ? 'dean' : 'admin2';
            } else {
                $nextStatus = 'submitted';
                $notifyRole = ($currSource === 'student_org') ? 'admin1' : 'admin2';
            }
        }

        $db->prepare("UPDATE activities SET status=?, revision_sections=NULL WHERE id=?")->execute([$nextStatus,$id]);

        $admins = $db->prepare("SELECT id, email, name FROM users WHERE role=?");
        $admins->execute([$notifyRole]);
        $adminRows = $admins->fetchAll();
        $ns = $db->prepare("INSERT INTO notifications(user_id,activity_id,message)VALUES(?,?,?)");
        $proposalTitle = sanitize($_POST['title'] ?? '');
        $isResubmissionAfterRevision = (strtolower(trim((string)$currStatus)) === 'returned_for_revision');
        $notifPrefix = $isResubmissionAfterRevision ? 'Resubmitted proposal: ' : 'Submitted proposal: ';
        $emailsToSend = [];
        foreach ($adminRows as $admin) {
            $ns->execute([$admin['id'], $id, $notifPrefix . $proposalTitle]);
            if (!empty($admin['email'])) {
                $emailsToSend[] = [
                    'email'  => $admin['email'],
                    'name'   => $admin['name'] ?? 'Administrator',
                    'role'   => $notifyRole,
                    'status' => ucwords(str_replace('_', ' ', $nextStatus)),
                ];
            }
        }
    }

    // Refresh proposal_live_sync cache from merged DB state so live collaborators pull manual saves cleanly
    $latestSyncRev = null;
    try {
        $syncStmt = $db->prepare("SELECT revision, tables_json, fields_json FROM proposal_live_sync WHERE sync_key = ? LIMIT 1");
        $syncStmt->execute(['act_' . $id]);
        $existingSync = $syncStmt->fetch(PDO::FETCH_ASSOC);
        if ($existingSync) {
            $nextRev = max(1, (int)$existingSync['revision']) + 1;
            $latestSyncRev = $nextRev;
            $freshActQ = $db->prepare("SELECT * FROM activities WHERE id = ? LIMIT 1");
            $freshActQ->execute([$id]);
            $freshActRow = $freshActQ->fetch(PDO::FETCH_ASSOC) ?: [];
            $fJsonArr = json_decode((string)($existingSync['fields_json'] ?? ''), true);
            $fJsonArr = is_array($fJsonArr) ? $fJsonArr : [];
            $syncCols = [
                'title', 'source', 'venue', 'venue_address', 'theme', 'semester',
                'event_date', 'end_date', 'start_time', 'end_time',
                'description', 'rationale', 'general_objectives', 'specific_objectives',
                'involved_subjects', 'target_participants', 'kpi_targets',
                'evaluation_method', 'evaluation_stakeholder', 'google_form_link', 'evaluation_questions'
            ];
            foreach ($syncCols as $scKey) {
                if (array_key_exists($scKey, $freshActRow) && $freshActRow[$scKey] !== null) {
                    $fJsonArr[$scKey] = (string)$freshActRow[$scKey];
                }
            }
            $fpNQ = $db->prepare("SELECT notes, canvas_json FROM floor_plans WHERE activity_id = ? LIMIT 1");
            $fpNQ->execute([$id]);
            $fpNRow = $fpNQ->fetch(PDO::FETCH_ASSOC);
            if ($fpNRow) {
                if ($fpNRow['notes'] !== null) $fJsonArr['floor_plan_notes'] = (string)$fpNRow['notes'];
                if (!empty($fpNRow['canvas_json'])) $fJsonArr['floor_plan_json'] = (string)$fpNRow['canvas_json'];
            }
            $glSyncQ = $db->prepare("SELECT * FROM guidelines WHERE activity_id = ? LIMIT 1");
            $glSyncQ->execute([$id]);
            $glSyncRow = $glSyncQ->fetch(PDO::FETCH_ASSOC);
            if ($glSyncRow) {
                $glKeyMap = [
                    'guidelines_mechanics'      => 'mechanics',
                    'guidelines_criteria'       => 'criteria',
                    'guidelines_scoring'        => 'scoring_system',
                    'guidelines_regular_awards' => 'regular_awards',
                    'guidelines_awards'         => 'special_awards',
                ];
                foreach ($glKeyMap as $gk => $gc) {
                    if (array_key_exists($gc, $glSyncRow) && $glSyncRow[$gc] !== null) {
                        $fJsonArr[$gk] = (string)$glSyncRow[$gc];
                    }
                }
            }

            $tJsonArr = is_array($liveTablesDecoded) ? $liveTablesDecoded : [];
            $tJsonArr['_field_revs'] = $tJsonArr['_field_revs'] ?? [];
            foreach (array_keys($fJsonArr) as $fk) {
                $tJsonArr['_field_revs'][$fk] = $nextRev;
            }

            $loadChild = static function (string $sql, callable $mapFn) use ($db, $id): array {
                $res = [];
                $st = $db->prepare($sql);
                $st->execute([$id]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                    $res[] = $mapFn($row);
                }
                return $res;
            };
            $tJsonArr['participants'] = $loadChild("SELECT * FROM activity_participants WHERE activity_id = ? ORDER BY row_no ASC, id ASC", static fn($r) => [
                'uid' => trim((string)($r['row_uid'] ?? '')) ?: ('ap_' . (int)$r['id']),
                'section' => (string)($r['subject_section'] ?? ''),
                'count' => (string)((int)($r['participants_count'] ?? 0)),
                'teacher' => (string)($r['teacher_name'] ?? ''),
                'rev' => $nextRev,
                'updated_by' => $curUidInt,
            ]);
            $tJsonArr['materials'] = $loadChild("SELECT * FROM materials WHERE activity_id = ? ORDER BY id ASC", static fn($r) => [
                'uid' => trim((string)($r['row_uid'] ?? '')) ?: ('mat_' . (int)$r['id']),
                'item_name' => (string)($r['item_name'] ?? ''),
                'description' => (string)($r['description'] ?? ''),
                'quantity' => (string)((int)($r['quantity'] ?? 1)),
                'provider' => (string)($r['provider'] ?? 'in_house'),
                'billing_unit' => (string)($r['billing_unit'] ?? 'fixed'),
                'rate' => number_format((float)($r['rate'] ?? 0), 2, '.', ''),
                'est_cost' => number_format((float)($r['est_cost'] ?? 0), 2, '.', ''),
                'rev' => $nextRev,
                'updated_by' => $curUidInt,
            ]);
            $tJsonArr['program'] = $loadChild("SELECT * FROM program_sequence WHERE activity_id = ? ORDER BY sort_order ASC, id ASC", static fn($r) => [
                'uid' => trim((string)($r['row_uid'] ?? '')) ?: ('prog_' . (int)$r['id']),
                'time_slot' => !empty($r['time_slot']) ? substr((string)$r['time_slot'], 0, 5) : '',
                'segment' => (string)($r['segment'] ?? ''),
                'description' => (string)($r['description'] ?? ''),
                'person_ic' => (string)($r['person_ic'] ?? ''),
                'sort_order' => (int)($r['sort_order'] ?? 0),
                'rev' => $nextRev,
                'updated_by' => $curUidInt,
            ]);
            $tJsonArr['schedules'] = $loadChild("SELECT * FROM schedules WHERE activity_id = ? ORDER BY id ASC", static fn($r) => [
                'uid' => trim((string)($r['row_uid'] ?? '')) ?: ('sched_' . (int)$r['id']),
                'sched_date' => (string)($r['sched_date'] ?? ''),
                'event_name' => (string)($r['event_name'] ?? ''),
                'schedule_type' => (string)($r['schedule_type'] ?? 'main_event'),
                'venue' => (string)($r['venue'] ?? ''),
                'organizer' => (string)($r['organizer'] ?? ''),
                'rev' => $nextRev,
                'updated_by' => $curUidInt,
            ]);
            $tJsonArr['manpower'] = $loadChild("SELECT * FROM manpower WHERE activity_id = ? ORDER BY id ASC", static fn($r) => [
                'uid' => trim((string)($r['row_uid'] ?? '')) ?: ('mp_' . (int)$r['id']),
                'role' => (string)($r['role'] ?? ''),
                'assigned_person' => (string)($r['assigned_person'] ?? ''),
                'type' => (string)($r['type'] ?? 'faculty'),
                'member_count' => (string)((int)($r['member_count'] ?? 1)),
                'rev' => $nextRev,
                'updated_by' => $curUidInt,
            ]);
            $tJsonArr['kpi'] = $loadChild("SELECT * FROM kpi_evaluations WHERE activity_id = ? ORDER BY id ASC", static fn($r) => [
                'uid' => trim((string)($r['row_uid'] ?? '')) ?: ('kpi_' . (int)$r['id']),
                'indicator' => (string)(!empty($r['indicator']) ? $r['indicator'] : ($r['criteria'] ?? '')),
                'target_metric' => (string)(!empty($r['target_metric']) ? $r['target_metric'] : (!empty($r['rating']) ? 'Rating: ' . $r['rating'] : '')),
                'evaluation_method' => (string)(!empty($r['evaluation_method']) ? $r['evaluation_method'] : ((!empty($r['criteria']) || !empty($r['rating'])) ? 'Student Evaluation' : '')),
                'rev' => $nextRev,
                'updated_by' => $curUidInt,
            ]);

            $db->prepare("UPDATE proposal_live_sync SET revision = ?, fields_json = ?, tables_json = ?, last_updated_by = ?, last_updated_name = ? WHERE sync_key = ?")
               ->execute([
                   $nextRev,
                   json_encode($fJsonArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                   json_encode($tJsonArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                   $curUidInt,
                   trim((string)($user['name'] ?? 'Collaborator')),
                   'act_' . $id
               ]);
        }
    } catch (\Throwable $liveSyncEx) {
        error_log("proposal-update live sync resync notice: " . $liveSyncEx->getMessage());
    }

    if ($db->inTransaction()) {
        $db->commit();
    }

    // Safely remove superseded floor plan file after successful replacement
    if ($hasNewImage && !empty($previousFloorPlanPath)) {
        try {
            $floorplansDir = realpath(UPLOAD_PATH . 'floorplans');
            $oldClean = str_replace('\\', '/', $previousFloorPlanPath);
            if (str_starts_with($oldClean, 'uploads/floorplans/')) {
                $oldCand = __DIR__ . '/../' . $oldClean;
            } elseif (str_starts_with($oldClean, 'floorplans/')) {
                $oldCand = UPLOAD_PATH . $oldClean;
            } else {
                $oldCand = UPLOAD_PATH . 'floorplans/' . basename($oldClean);
            }

            $realOld = realpath($oldCand);
            $realNew = !empty($newlyCreatedDiskPath) ? realpath($newlyCreatedDiskPath) : null;

            if ($floorplansDir && $realOld && str_starts_with($realOld, $floorplansDir) && is_file($realOld)) {
                if (!$realNew || $realOld !== $realNew) {
                    $oldBase = basename($realOld);
                    // Confirm not referenced by any other floor_plans record
                    $refCheck = $db->prepare("SELECT COUNT(*) FROM floor_plans WHERE file_path LIKE ?");
                    $refCheck->execute(['%' . $oldBase]);
                    $refCount = (int)$refCheck->fetchColumn();
                    if ($refCount === 0) {
                        @unlink($realOld);
                    } else {
                        error_log("Floor plan cleanup skipped for activity {$id}: old file {$oldBase} is still referenced ({$refCount}).");
                    }
                }
            }
        } catch (\Throwable $cleanEx) {
            error_log("Floor plan cleanup skipped for activity {$id}: " . $cleanEx->getMessage());
        }
    }

    // Non-blocking Instant Response Delivery (FastCGI)
    $redirectStatusParam = ($action === 'submit')
        ? (($currStatus === 'returned_for_revision') ? 'resubmitted=1' : 'submitted=1')
        : 'updated=1';
    $targetRedirect = BASE_URL . "/faculty/proposal-view.php?id={$id}&" . $redirectStatusParam;

    if ($isSendToCollaborators) {
        try {
            $sessionToken = trim((string)($_POST['proposal_session_token'] ?? ''));
            $stagedCollabs = (!empty($sessionToken) && isset($_SESSION['temp_collaborators'][$sessionToken]) && is_array($_SESSION['temp_collaborators'][$sessionToken]))
                ? $_SESSION['temp_collaborators'][$sessionToken]
                : [];
            $attachedCount = 0;
            foreach ($stagedCollabs as $collab) {
                $targetUserId = (int)($collab['user_id'] ?? 0);
                $collabRole   = $collab['role'] ?? 'contributor';
                if ($targetUserId > 0 && $targetUserId !== (int)$user['id']) {
                    $addRes = addProposalCollaborator($id, $targetUserId, $collabRole, (int)$user['id'], $db);
                    if (!empty($addRes['success'])) $attachedCount++;
                }
            }
            if ($attachedCount > 0) {
                logProposalContribution(
                    $id,
                    (int)$user['id'],
                    'shared_with_collaborators',
                    'Collaboration',
                    "Owner shared proposal draft with collaborators ({$attachedCount} member(s))",
                    $db
                );
            }
            if (!empty($sessionToken)) {
                unset($_SESSION['temp_collaborators'][$sessionToken]);
            }
            unset($_SESSION['proposal_create_token']);
        } catch (\Throwable $collabAttachEx) {
            error_log("proposal-update send_to_collaborators notice: " . $collabAttachEx->getMessage());
        }
        $targetRedirect = BASE_URL . "/faculty/proposal-edit.php?id={$id}&shared=1";
    }

    // Generate & dispatch Reference Link on explicit save/share/submit to eligible non-collaborators
    $isBgAutoSyncUpd = (($_POST['is_ajax_sync'] ?? '0') === '1');
    $refTitleCheckUpd = trim((string)($_POST['title'] ?? ($activity['title'] ?? '')));
    if (!$isBgAutoSyncUpd && $refTitleCheckUpd !== '' && strcasecmp($refTitleCheckUpd, 'Untitled Proposal Draft') !== 0) {
        try {
            getOrCreateProposalReferenceLink($db, $id);
            dispatchProposalReferenceLinks($db, $id, (int)$activity['faculty_id'], sanitize($refTitleCheckUpd), $user['name'] ?? 'Faculty Member');
        } catch (\Throwable $refEx) {
            error_log("Reference link dispatch notice (update): " . $refEx->getMessage());
        }
    }

    $responseSent = false;
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success'       => true,
            'activity_id'   => $id,
            'status'        => $newStatus,
            'source'        => $source,
            'poster_path'   => $savedPosterPath ?? ($activity['poster_path'] ?? null),
            'message'       => ($action === 'submit') ? 'Proposal submitted for approval successfully.' : 'Proposal draft updated successfully.',
            'redirect'      => $targetRedirect,
            'updated_at'    => date('Y-m-d H:i:s'),
            'title'         => $title,
            'sync_revision' => $latestSyncRev,
            'merged_fields' => [
                'title'               => $title,
                'theme'               => $theme,
                'venue'               => $venue,
                'venue_address'       => $venueAddress,
                'general_objectives'  => $generalObjectives,
                'specific_objectives' => $specificObjectives,
                'involved_subjects'   => $involvedSubjects,
                'rationale'           => $rationale,
                'evaluation_method'   => $mergedEvalMethod,
            ],
        ]);
        $responseSent = true;
    }

    // Automatically generate and archive proposal PDF snapshot to OneDrive upon submission/resubmission
    if ($action === 'submit') {
        try {
            $trigger = ($currStatus === 'returned_for_revision') ? 'resubmitted' : 'submitted';
            syncProposalPdfSnapshot($id, $trigger, (int)$user['id']);
        } catch (\Throwable $snapEx) {
            error_log("Failed to create proposal snapshot on update: " . $snapEx->getMessage());
        }
    }

    // Dispatch task assignment notifications safely after transaction commit
    if (!empty($taskNotificationsToSend)) {
        foreach ($taskNotificationsToSend as $tNotif) {
            try {
                sendTaskAssignmentNotification($db, (int)$tNotif['user_id'], $id, $tNotif['task_title'], $tNotif['due_date']);
            } catch (\Throwable $taskEx) {
                error_log("Failed to dispatch task assignment notification on update for user {$tNotif['user_id']}: " . $taskEx->getMessage());
            }
        }
    }

    // Send emails after successful commit so failure never impacts database transaction
    if (!empty($emailsToSend)) {
        try {
            $emailService = new EmailService();
            $proposalTitle = sanitize($_POST['title'] ?? '');
            foreach ($emailsToSend as $recipient) {
                $reviewLink = match($recipient['role']) {
                    'admin1' => BASE_URL . "/admin1/review.php?id=" . $id,
                    'dean'   => BASE_URL . "/dean/review.php?id=" . $id,
                    default  => BASE_URL . "/admin2/review.php?id=" . $id,
                };

                $emailService->sendNotification(
                    $recipient['email'],
                    $recipient['name'],
                    "Resubmitted Proposal: " . $proposalTitle,
                    $proposalTitle,
                    $recipient['status'],
                    "The activity proposal '" . $proposalTitle . "' has been revised and resubmitted by " . htmlspecialchars($user['name']) . " for your review.",
                    $reviewLink,
                    $id,
                    "proposal_resubmitted"
                );
            }

            // Also notify author with confirmation that their resubmitted proposal was received successfully
            if (!empty($user['email'])) {
                $authorViewLink = (($user['role'] ?? '') === 'program_head')
                    ? BASE_URL . "/program_head/dashboard.php"
                    : BASE_URL . "/faculty/proposal-view.php?id=" . $id;
                $emailService->sendNotification(
                    $user['email'],
                    $user['name'],
                    "Proposal Resubmitted Successfully: " . $proposalTitle,
                    $proposalTitle,
                    'Under Review',
                    "Your revised activity proposal '" . $proposalTitle . "' has been resubmitted successfully and is currently awaiting review.",
                    $authorViewLink,
                    $id,
                    "proposal_resubmitted_author_confirm"
                );
            }
        } catch (\Throwable $mailEx) {
            error_log("Failed to dispatch resubmission email for activity {$id}: " . $mailEx->getMessage());
        }
    }

    // Log Collaborative Contribution & Notifications
    try {
        $contribSections = [];
        $changedSections = [];

        // Check each section for actual changes
        $detailsChanged = (
            $title !== trim($activity['title'] ?? '') ||
            $theme !== trim($activity['theme'] ?? '') ||
            $venue !== trim($activity['venue'] ?? '') ||
            $venueAddress !== trim($activity['venue_address'] ?? '') ||
            (int)$targetParticipants !== (int)($activity['target_participants'] ?? 0)
        );
        if (!empty($s1Editable)) {
            $contribSections[] = 'Event Details';
            if ($detailsChanged) $changedSections[] = 'Event Details';
        }

        $objChanged = (
            $generalObjectives !== trim($activity['general_objectives'] ?? '') ||
            $specificObjectives !== trim($activity['specific_objectives'] ?? '') ||
            $involvedSubjects !== trim($activity['involved_subjects'] ?? '') ||
            $rationale !== trim($activity['rationale'] ?? '')
        );
        if (!empty($s2Editable)) {
            $contribSections[] = 'Objectives';
            if ($objChanged) $changedSections[] = 'Objectives';
        }

        $materialsChanged = !empty($_POST['item_desc']) || !empty($_POST['materials_changed']);
        if (!empty($s3Editable)) {
            $contribSections[] = 'Materials & Budget';
            if ($materialsChanged) $changedSections[] = 'Materials & Budget';
        }

        $manpowerChanged = !empty($_POST['committee']) || !empty($_POST['manpower_changed']);
        if (!empty($s5Editable)) {
            $contribSections[] = 'Manpower & Committees';
            if ($manpowerChanged) $changedSections[] = 'Manpower & Committees';
        }

        $schedChanged = (
            (!empty($saveEventDate) && $saveEventDate !== ($activity['event_date'] ?? '')) ||
            (!empty($saveStartTime) && $saveStartTime !== ($activity['start_time'] ?? '')) ||
            (!empty($saveEndTime) && $saveEndTime !== ($activity['end_time'] ?? '')) ||
            !empty($_POST['schedule_rows']) || !empty($_POST['sched_date']) || !empty($_POST['prog_activity'])
        );
        if (!empty($s6Editable)) {
            $contribSections[] = 'Schedule & Program';
            if ($schedChanged) $changedSections[] = 'Schedule & Program';
        }

        $guidelinesChanged = (
            (isset($_POST['guidelines']) && trim($_POST['guidelines']) !== trim($activity['guidelines'] ?? '')) ||
            (isset($_POST['house_rules']) && trim($_POST['house_rules']) !== trim($activity['house_rules'] ?? ''))
        );
        if (!empty($s7Editable)) {
            $contribSections[] = 'Guidelines';
            if ($guidelinesChanged) $changedSections[] = 'Guidelines';
        }

        $tasksChanged = !empty($_POST['ft_title']) || !empty($_POST['tasks_changed']);
        if (!empty($s8Editable)) {
            $contribSections[] = 'Faculty Tasks';
            if ($tasksChanged) $changedSections[] = 'Faculty Tasks';
        }

        $kpiChanged = !empty($_POST['kpi_indicator']) || !empty($_POST['kpi_criteria']) || !empty($_POST['kpi_changed']);
        if (!empty($s9Editable)) {
            $contribSections[] = 'KPI & Evaluation';
            if ($kpiChanged) $changedSections[] = 'KPI & Evaluation';
        }

        $attachmentsChanged = (
            !empty($_FILES['poster_file']['name']) ||
            !empty($_FILES['floor_plan_file']['name']) ||
            !empty($_POST['floor_plan_image'])
        );
        if ($attachmentsChanged) {
            $contribSections[] = 'Supporting Documents & Attachments';
            $changedSections[] = 'Supporting Documents & Attachments';
        }

        $sectionSummary = !empty($contribSections) ? implode(', ', $contribSections) : 'Proposal Information';
        $changedSummary = !empty($changedSections) ? implode(', ', $changedSections) : $sectionSummary;

        $actionDesc = ($action === 'submit') ? 'submitted_proposal' : 'updated_draft';
        $detailsDesc = ($action === 'submit') 
            ? "Submitted proposal for approval ({$sectionSummary})" 
            : "Saved edits to {$changedSummary}";

        logProposalContribution($id, (int)$user['id'], $actionDesc, ($action === 'submit' ? $sectionSummary : $changedSummary), $detailsDesc, $db);

        // Collaborative Proposal Notifications
        if ($action === 'submit') {
            if (function_exists('dispatchCollaboratorNotification')) {
                dispatchCollaboratorNotification($id, (int)$user['id'], 'proposal_submitted', [
                    'proposal_title' => $title,
                    'status_label'   => 'Submitted for Review'
                ], $db);
            }
        } elseif (!empty($changedSections)) {
            if (function_exists('dispatchCollaboratorNotification')) {
                dispatchCollaboratorNotification($id, (int)$user['id'], 'proposal_updated', [
                    'proposal_title' => $title,
                    'sections'       => $changedSummary,
                    'description'    => $detailsDesc,
                    'date_time'      => date('Y-m-d H:i:s'),
                    'event_key'      => $_POST['event_key'] ?? ''
                ], $db);
            }
        }
    } catch (\Throwable $collabLogEx) {
        error_log("Failed to log proposal contribution or dispatch notifications: " . $collabLogEx->getMessage());
    }

    if (!$responseSent) {
        header("Location: " . $targetRedirect);
        exit;
    }
    exit;
} catch (\Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        try {
            $db->rollBack();
        } catch (\Throwable $rbEx) {
            error_log("Rollback error in proposal-update: " . $rbEx->getMessage());
        }
    }
    // Clean up newly created orphaned floor plan file if transaction failed
    if (!empty($newlyCreatedDiskPath) && file_exists($newlyCreatedDiskPath)) {
        try {
            $floorplansDir = realpath(UPLOAD_PATH . 'floorplans');
            $realNew = realpath($newlyCreatedDiskPath);
            if ($floorplansDir && $realNew && str_starts_with($realNew, $floorplansDir) && is_file($realNew)) {
                $newBase = basename($realNew);
                $prevBase = !empty($previousFloorPlanPath) ? basename($previousFloorPlanPath) : null;
                // Never delete the previous floor plan file during rollback
                if ($newBase !== $prevBase) {
                    $refCheck = $db->prepare("SELECT COUNT(*) FROM floor_plans WHERE file_path LIKE ?");
                    $refCheck->execute(['%' . $newBase]);
                    if ((int)$refCheck->fetchColumn() === 0) {
                        @unlink($realNew);
                    }
                }
            }
        } catch (\Throwable $rollEx) {
            error_log("Failed to clean up orphaned floor plan on rollback: " . $rollEx->getMessage());
        }
    }
    error_log("proposal-update exception: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    if ($isAjax) {
        http_response_code(422);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success'    => false,
            'error_code' => 'server_error',
            'error'      => 'Server error updating proposal: ' . $e->getMessage()
        ]);
        exit;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['proposal_error'] = 'An unexpected error occurred while updating the proposal. Please verify your data and try again.';
    }
    header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$id}&error=server_error");
    exit;
}
