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
$action = $_POST['action'] ?? 'draft';
$isSendToCollaborators = ($action === 'send_to_collaborators' || ($_POST['send_to_collaborators'] ?? '') === '1');
$status = ($action === 'submit') ? 'submitted' : 'draft';

$isAjax = (
    (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') ||
    (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) ||
    (isset($_POST['is_ajax_sync']) && $_POST['is_ajax_sync'] === '1')
);

// Resolve session workspace token and staged collaborators
$sessionToken = trim($_POST['proposal_session_token'] ?? '');
$stagedCollabs = (!empty($sessionToken) && isset($_SESSION['temp_collaborators'][$sessionToken]) && is_array($_SESSION['temp_collaborators'][$sessionToken]))
    ? $_SESSION['temp_collaborators'][$sessionToken]
    : [];

try {
    // Apply global automatic capitalization rules (John correction and sentence capitalization)
    $textFieldsToCapitalize = [
        'title',
        'theme',
        'venue',
        'venue_address',
        'general_objectives',
        'specific_objectives',
        'involved_subjects',
        'rationale',
        'description',
        'floor_plan_notes'
    ];
    foreach ($textFieldsToCapitalize as $tf) {
        if (isset($_POST[$tf]) && is_string($_POST[$tf]) && function_exists('autoCapitalizeText')) {
            $_POST[$tf] = autoCapitalizeText($_POST[$tf]);
        }
    }

    // Validation when owner clicks "Send to Collaborators"
    if ($isSendToCollaborators) {
        $title = trim($_POST['title'] ?? '');
        if ($title === '') {
            if ($isAjax) {
                http_response_code(400);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'error' => 'Activity Title is required before sharing with collaborators.']);
                exit;
            }
            header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=missing_title");
            exit;
        }

        if (empty($stagedCollabs)) {
            if ($isAjax) {
                http_response_code(400);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'error' => 'No collaborators have been added to share with.']);
                exit;
            }
            header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=no_collaborators");
            exit;
        }
    }

    // Duplicate prevention for offline synchronization retries and inline draft-to-submit transitions:
    // If an activity_id is already present and exists in the database, delegate to proposal-update.php
    $existingActivityId = (int)($_POST['activity_id'] ?? 0);
    if ($existingActivityId > 0) {
        $chkExisting = $db->prepare("SELECT id FROM activities WHERE id = ?");
        $chkExisting->execute([$existingActivityId]);
        if ($chkExisting->fetch()) {
            require __DIR__ . '/proposal-update.php';
            exit;
        }
    }

    // Global Duplicate Prevention:
    // Check if this faculty user already has an active draft or recently submitted proposal with the exact same title.
    // Prevents duplicate submissions caused by double clicks, network retries, or creating a proposal when a draft already exists.
    $rawTitle = trim((string)($_POST['title'] ?? ''));
    if ($existingActivityId <= 0 && $rawTitle !== '') {
        // 1. If an existing draft with this exact title exists for this user, adopt that draft ID and update it
        $chkDraft = $db->prepare("SELECT id FROM activities WHERE faculty_id = ? AND LOWER(TRIM(title)) = LOWER(TRIM(?)) AND status = 'draft' ORDER BY id DESC LIMIT 1");
        $chkDraft->execute([(int)$user['id'], $rawTitle]);
        $existingDraftId = (int)$chkDraft->fetchColumn();
        if ($existingDraftId > 0) {
            $_POST['activity_id'] = $existingDraftId;
            require __DIR__ . '/proposal-update.php';
            exit;
        }

        // 2. Prevent concurrent rapid double-submits (within 60 seconds by same user with same title)
        $chkRecent = $db->prepare("SELECT id, status FROM activities WHERE faculty_id = ? AND LOWER(TRIM(title)) = LOWER(TRIM(?)) AND created_at >= (NOW() - INTERVAL 60 SECOND) ORDER BY id DESC LIMIT 1");
        $chkRecent->execute([(int)$user['id'], $rawTitle]);
        $recentRow = $chkRecent->fetch(PDO::FETCH_ASSOC);
        if ($recentRow) {
            $recentId = (int)$recentRow['id'];
            $_POST['activity_id'] = $recentId;
            require __DIR__ . '/proposal-update.php';
            exit;
        }
    }

    // Authoritative server-side date validation (Asia/Manila)
    $todayManila = date('Y-m-d');
    $eventDate   = trim($_POST['event_date'] ?? '');
    $rawSemester = trim($_POST['semester'] ?? '');

    if ($action === 'submit' && (empty($rawSemester) || !in_array($rawSemester, ['1st Semester', '2nd Semester'], true))) {
        if ($isAjax) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error_code' => 'missing_semester', 'error' => 'Please select a valid Semester (1st Semester or 2nd Semester).']);
            exit;
        }
        header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=missing_semester");
        exit;
    }
    $saveSemester = in_array($rawSemester, ['1st Semester', '2nd Semester'], true) ? $rawSemester : '1st Semester';

    $rawSourceInput = trim((string)($_POST['source'] ?? ''));
    if ($action === 'submit' && !in_array($rawSourceInput, ['student_org', 'faculty'], true)) {
        if ($isAjax) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error_code' => 'missing_source', 'error' => 'Please select who heads the activity (Student Organization or Faculty).']);
            exit;
        }
        header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=missing_source");
        exit;
    }

    if ($action === 'submit' && empty($eventDate)) {
        header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=missing_date");
        exit;
    }

    $rawEndDateCheck = isset($_POST['end_date']) && is_string($_POST['end_date']) ? trim($_POST['end_date']) : '';
    if ($action === 'submit' && $rawEndDateCheck === '') {
        if ($isAjax) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error_code' => 'missing_end_date', 'error' => 'Event end date is required.']);
            exit;
        }
        header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=missing_date");
        exit;
    }
    if ($rawEndDateCheck !== '') {
        $edObj = DateTime::createFromFormat('Y-m-d', $rawEndDateCheck);
        if (!$edObj || $edObj->format('Y-m-d') !== $rawEndDateCheck || (!empty($eventDate) && $rawEndDateCheck < $eventDate)) {
            if ($isAjax) {
                http_response_code(400);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'error_code' => 'invalid_end_date', 'error' => 'End date cannot be earlier than start date.']);
                exit;
            }
            header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=invalid_end_date");
            exit;
        }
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
            header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=past_date");
            exit;
        }
        if ($action === 'submit' && $d && $d->format('Y-m-d') === $eventDate) {
            $startMonth = (int)$d->format('n');
            $endObjCheck = (!empty($rawEndDateCheck)) ? DateTime::createFromFormat('Y-m-d', $rawEndDateCheck) : null;
            $endMonth = ($endObjCheck && $endObjCheck->format('Y-m-d') === $rawEndDateCheck) ? (int)$endObjCheck->format('n') : $startMonth;
            $semValidStart = ($saveSemester === '1st Semester') ? ($startMonth >= 8 && $startMonth <= 12) : ($startMonth >= 1 && $startMonth <= 6);
            $semValidEnd = ($saveSemester === '1st Semester') ? ($endMonth >= 8 && $endMonth <= 12) : ($endMonth >= 1 && $endMonth <= 6);
            if (!$semValidStart || !$semValidEnd) {
                if ($isAjax) {
                    http_response_code(400);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['success' => false, 'error_code' => 'invalid_semester_date', 'error' => 'Event Date and End Date must fall within the selected Semester months (Aug-Dec for 1st Semester, Jan-June for 2nd Semester).']);
                    exit;
                }
                header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=invalid_semester_date");
                exit;
            }
        }
    }

    if ($action === 'submit' && !empty($_POST['sched_date']) && is_array($_POST['sched_date'])) {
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
                    header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=past_date");
                    exit;
                }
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
            header("Location: " . BASE_URL . "/faculty/proposal-create.php?error={$errCode}");
            exit;
        }

        // Authoritative server-side schedule conflict check for submitted proposals
        $venue   = isset($_POST['venue']) && is_string($_POST['venue']) ? trim($_POST['venue']) : '';
        $endDate = isset($_POST['end_date']) && is_string($_POST['end_date']) && trim($_POST['end_date']) !== '' ? trim($_POST['end_date']) : $eventDate;
        if (!empty($venue) && !empty($eventDate) && !empty($startTime) && !empty($endTime)) {
            $conflictCheck = checkScheduleConflict($venue, $eventDate, $startTime, $endTime, 0, $endDate);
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
                header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=conflict");
                exit;
            }
        }
    } else {
        // Draft: if any time is provided, enforce allowed hours (6:00 AM - 8:00 PM) and order when both set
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
                header("Location: " . BASE_URL . "/faculty/proposal-create.php?error={$errCode}");
                exit;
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
            header("Location: " . BASE_URL . "/faculty/proposal-create.php?error={$rowErr}");
            exit;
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
            header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=invalid_poster_format");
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
            header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=invalid_floor_plan_format");
            exit;
        }
    }

    // Server-side required-field and KPI validation for submissions
    if ($action === 'submit') {
        $title              = isset($_POST['title']) && is_string($_POST['title']) ? trim($_POST['title']) : '';
        $theme              = isset($_POST['theme']) && is_string($_POST['theme']) ? trim($_POST['theme']) : '';
        $venue              = isset($_POST['venue']) && is_string($_POST['venue']) ? trim($_POST['venue']) : '';
        $generalObjectives  = isset($_POST['general_objectives']) && is_string($_POST['general_objectives']) ? trim($_POST['general_objectives']) : '';
        $specificObjectives = isset($_POST['specific_objectives']) && is_string($_POST['specific_objectives']) ? trim($_POST['specific_objectives']) : '';
        $rationale          = isset($_POST['rationale']) && is_string($_POST['rationale']) ? trim($_POST['rationale']) : '';
        $targetParticipants = isset($_POST['target_participants']) ? trim((string)$_POST['target_participants']) : '';
        $partCounts = $_POST['part_count'] ?? $_POST['participant_count'] ?? [];
        if (is_array($partCounts) && !empty($partCounts)) {
            $sumParticipants = 0;
            foreach ($partCounts as $pc) {
                $sumParticipants += max(0, (int)$pc);
            }
            if ($sumParticipants > 0) {
                $targetParticipants = (string)$sumParticipants;
                $_POST['target_participants'] = $sumParticipants;
            }
        }

        if (
            $title === '' ||
            $theme === '' ||
            $venue === '' ||
            $generalObjectives === '' ||
            $specificObjectives === '' ||
            $rationale === '' ||
            $targetParticipants === '' ||
            !is_numeric($targetParticipants) ||
            (int)$targetParticipants <= 0
        ) {
            header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=missing_fields");
            exit;
        }

        // Authoritative server-side gibberish detection for submissions
        require_once __DIR__ . '/../includes/gibberish_detector.php';
        $gibberishCheck = validateProposalGibberish($_POST, true);
        if (!$gibberishCheck['valid']) {
            header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=invalid_text_input");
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
            header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=missing_kpi");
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
            header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=validation_incomplete");
            exit;
        }
    }

    $saveEventDate = ($eventDate !== '') ? $eventDate : null;
    $rawEndDate    = trim((string)($_POST['end_date'] ?? ''));
    $saveEndDate   = ($rawEndDate !== '') ? $rawEndDate : $saveEventDate;
    $saveStartTime = ($startTime !== '') ? (function_exists('to24HourTime') ? to24HourTime($startTime) : $startTime) : null;
    $saveEndTime   = ($endTime !== '') ? (function_exists('to24HourTime') ? to24HourTime($endTime) : $endTime) : null;

    // Server-side validation of floor plan requirement choice
    $rawFpReq = $_POST['floor_plan_required'] ?? 'yes';
    $floorPlanRequired = true; // default Yes for existing behavior & backward compatibility
    if (is_string($rawFpReq)) {
        $rawFpReqLower = strtolower(trim($rawFpReq));
        if ($rawFpReqLower === 'no' || $rawFpReqLower === '0' || $rawFpReqLower === 'false') {
            $floorPlanRequired = false;
        } elseif ($rawFpReqLower === 'yes' || $rawFpReqLower === '1' || $rawFpReqLower === 'true') {
            $floorPlanRequired = true;
        }
    }
    $fpRequiredInt = $floorPlanRequired ? 1 : 0;

    // Authoritative server-side floor plan validation when required for submission
    if ($action === 'submit' && $floorPlanRequired) {
        $fpNotes = trim($_POST['floor_plan_notes'] ?? '');
        $hasFpFile = !empty($_FILES['floor_plan_file']['name']);
        $hasFpImage = !empty($_POST['floor_plan_image']);
        $hasFpCanvas = false;
        if (!empty($_POST['floor_plan_json'])) {
            $parsedFp = json_decode($_POST['floor_plan_json'], true);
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
            header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=missing_fields");
            exit;
        }

        // When using the integrated creator (and no file uploaded), notes/description is strictly required
        if (!$hasFpFile && ($hasFpImage || $hasFpCanvas) && $fpNotes === '') {
            header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=missing_fields");
            exit;
        }
    }

    // Server-side validation for test scores and actual attendees
    if (!empty($_POST['part_pre_test']) && is_array($_POST['part_pre_test'])) {
        foreach ($_POST['part_pre_test'] as $score) {
            if ($score !== '' && $score !== null) {
                if (!is_numeric($score) || (float)$score < 0 || (float)$score > 999.99) {
                    header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=invalid_score");
                    exit;
                }
            }
        }
    }
    if (!empty($_POST['part_post_test']) && is_array($_POST['part_post_test'])) {
        foreach ($_POST['part_post_test'] as $score) {
            if ($score !== '' && $score !== null) {
                if (!is_numeric($score) || (float)$score < 0 || (float)$score > 999.99) {
                    header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=invalid_score");
                    exit;
                }
            }
        }
    }
    if (!empty($_POST['part_actual_attendees']) && is_array($_POST['part_actual_attendees'])) {
        foreach ($_POST['part_actual_attendees'] as $att) {
            if ($att !== '' && $att !== null) {
                if (!is_numeric($att) || (int)$att < 0) {
                    header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=invalid_score");
                    exit;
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

        $colInfo = $db->query("SHOW COLUMNS FROM activity_participants LIKE 'teacher_name'")->fetch(PDO::FETCH_ASSOC);
        if ($colInfo && stripos($colInfo['Type'], 'varchar') !== false) {
            $db->exec("ALTER TABLE activity_participants MODIFY COLUMN teacher_name TEXT NOT NULL");
        }
    } catch (\Throwable $tblEx) {
        error_log("activity_participants table check notice: " . $tblEx->getMessage());
    }

    // Self-healing schema check: ensure activities.semester and activities.student_org exist on live/remote DBs before transaction
    try {
        $semColCheck = $db->query("SHOW COLUMNS FROM activities LIKE 'semester'")->fetch(PDO::FETCH_ASSOC);
        if (!$semColCheck) {
            $db->exec("ALTER TABLE activities ADD COLUMN semester VARCHAR(20) NOT NULL DEFAULT '1st Semester' AFTER event_date");
        }
        $orgColCheck = $db->query("SHOW COLUMNS FROM activities LIKE 'student_org'")->fetch(PDO::FETCH_ASSOC);
        if (!$orgColCheck) {
            $db->exec("ALTER TABLE activities ADD COLUMN student_org VARCHAR(120) NULL DEFAULT NULL AFTER source");
        }
    } catch (\Throwable $semEx) {
        error_log("activities.semester/student_org column check notice: " . $semEx->getMessage());
    }

    $newlyCreatedDiskPath = null;

    $db->beginTransaction();

    // 1. Insert activity
    $stmt = $db->prepare("INSERT INTO activities
        (faculty_id,title,description,theme,venue,venue_address,event_date,semester,start_time,end_time,
         target_participants,general_objectives,specific_objectives,involved_subjects,rationale,
         evaluation_method,source,student_org,status,submitted_at,evaluation_questions)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");

    $saveTargetParticipants = (int)($_POST['target_participants'] ?? 0);
    $partCounts = $_POST['part_count'] ?? $_POST['participant_count'] ?? [];
    if (is_array($partCounts) && !empty($partCounts)) {
        $sumParticipants = 0;
        foreach ($partCounts as $pc) {
            $sumParticipants += max(0, (int)$pc);
        }
        if ($sumParticipants > 0 || $saveTargetParticipants <= 0) {
            $saveTargetParticipants = $sumParticipants;
        }
    }

    $rawSource = trim($_POST['source'] ?? '');
    $saveSource = in_array($rawSource, ['student_org', 'faculty'], true) ? $rawSource : 'faculty';
    $saveStudentOrg = ($saveSource === 'student_org') ? sanitize(trim((string)($_POST['student_org'] ?? ''))) : null;

    $stmt->execute([
        $user['id'],
        sanitize($_POST['title'] ?? ''),
        sanitize($_POST['description'] ?? ''),
        sanitize($_POST['theme'] ?? ''),
        sanitize($_POST['venue'] ?? ''),
        sanitize($_POST['venue_address'] ?? ''),
        $saveEventDate,
        $saveSemester,
        $saveStartTime,
        $saveEndTime,
        $saveTargetParticipants,
        sanitize($_POST['general_objectives'] ?? ''),
        sanitize($_POST['specific_objectives'] ?? ''),
        sanitize($_POST['involved_subjects'] ?? ''),
        sanitize($_POST['rationale'] ?? ''),
        sanitize($_POST['evaluation_method'] ?? ($_POST['eval_form_link'] ?? '')),
        $saveSource,
        $saveStudentOrg ?: null,
        $status,
        ($status === 'submitted') ? date('Y-m-d H:i:s') : null,
        $_POST['evaluation_questions'] ?? null,
    ]);
    $actId = $db->lastInsertId();

    // Persist evaluation_stakeholder if column exists
    try {
        $allowedStakeholders = ['students', 'faculty', 'speakers_judges', 'committee_peers', 'multi_stakeholder'];
        $rawStakeholder = trim((string)($_POST['evaluation_stakeholder'] ?? 'students'));
        $saveStakeholder = in_array($rawStakeholder, $allowedStakeholders, true) ? $rawStakeholder : 'students';
        $colCheckSt = $db->query("SHOW COLUMNS FROM activities LIKE 'evaluation_stakeholder'")->fetch();
        if ($colCheckSt) {
            $db->prepare("UPDATE activities SET evaluation_stakeholder = ? WHERE id = ?")->execute([$saveStakeholder, $actId]);
        }
    } catch (\Throwable $e) {}

    // 1b. Target Participants (dynamic sections)
    $sections = $_POST['part_section'] ?? $_POST['participant_section'] ?? [];
    $counts   = $_POST['part_count'] ?? $_POST['participant_count'] ?? [];
    $teachers = $_POST['part_teacher'] ?? $_POST['participant_teacher'] ?? [];
    $actuals  = $_POST['part_actual_attendees'] ?? [];
    $preTests = $_POST['part_pre_test'] ?? [];
    $postTests = $_POST['part_post_test'] ?? [];

    if (!empty($sections) || !empty($counts)) {
        try {
            $colCheck = $db->query("SHOW COLUMNS FROM activity_participants LIKE 'actual_attendees'")->fetch();
            $hasKpiCols = (bool)$colCheck;

            if ($hasKpiCols) {
                $pStmt = $db->prepare("INSERT INTO activity_participants (activity_id, row_no, subject_section, participants_count, actual_attendees, pre_test_score, post_test_score, learning_kpi_result, teacher_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            } else {
                $pStmt = $db->prepare("INSERT INTO activity_participants (activity_id, row_no, subject_section, participants_count, teacher_name) VALUES (?, ?, ?, ?, ?)");
            }

            $rowNo = 1;
            foreach ($sections as $i => $sec) {
                $secText = sanitize($sec ?? '');
                $cntNum  = max(0, (int)($counts[$i] ?? 0));
                $rawTeacher = $teachers[$i] ?? '';
                if (is_array($rawTeacher)) {
                    $tName = implode(', ', array_filter(array_map('trim', array_map('sanitize', $rawTeacher))));
                } else {
                    $tName = sanitize((string)$rawTeacher);
                }
                $actVal  = (isset($actuals[$i]) && $actuals[$i] !== '' && is_numeric($actuals[$i])) ? max(0, (int)$actuals[$i]) : null;
                $preVal  = (isset($preTests[$i]) && $preTests[$i] !== '' && is_numeric($preTests[$i])) ? (float)$preTests[$i] : null;
                $postVal = (isset($postTests[$i]) && $postTests[$i] !== '' && is_numeric($postTests[$i])) ? (float)$postTests[$i] : null;
                $kpiOutcome = null;
                if ($preVal !== null && $postVal !== null) {
                    $diff = $postVal - $preVal;
                    $kpiOutcome = ($diff >= 0 ? '+' : '') . number_format($diff, 1) . ' pts';
                }

                if ($secText !== '' || $cntNum > 0 || $tName !== '' || $actVal !== null || $preVal !== null || $postVal !== null) {
                    if ($hasKpiCols) {
                        $pStmt->execute([$actId, $rowNo++, $secText, $cntNum, $actVal, $preVal, $postVal, $kpiOutcome, $tName]);
                    } else {
                        $pStmt->execute([$actId, $rowNo++, $secText, $cntNum, $tName]);
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log("Error saving activity_participants in proposal-save: " . $e->getMessage());
        }
    }

    // Safely persist floor plan requirement if the schema column exists
    try {
        $colCheck = $db->query("SHOW COLUMNS FROM activities LIKE 'floor_plan_required'")->fetch();
        if ($colCheck) {
            $db->prepare("UPDATE activities SET floor_plan_required = ? WHERE id = ?")->execute([$fpRequiredInt, $actId]);
        }
    } catch (\Throwable $e) {
        // Schema migration pending; handled gracefully
    }

    // Safely persist end_date if the schema column exists
    try {
        $colCheckEnd = $db->query("SHOW COLUMNS FROM activities LIKE 'end_date'")->fetch();
        if ($colCheckEnd && $saveEndDate) {
            $db->prepare("UPDATE activities SET end_date = ? WHERE id = ?")->execute([$saveEndDate, $actId]);
        }
    } catch (\Throwable $e) {
        error_log("Error saving end_date in proposal-save: " . $e->getMessage());
    }

    // 2. Materials
    if (!empty($_POST['mat_item'])) {
        $hasBillingFields = false;
        try {
            $colCheckBill = $db->query("SHOW COLUMNS FROM materials LIKE 'billing_unit'")->fetch();
            $hasBillingFields = !empty($colCheckBill);
        } catch (\Throwable $e) {
        }

        if ($hasBillingFields) {
            $ms = $db->prepare("INSERT INTO materials (activity_id,item_name,description,quantity,provider,billing_unit,rate,est_cost) VALUES (?,?,?,?,?,?,?,?)");
            foreach ($_POST['mat_item'] as $i => $name) {
                if (!trim($name)) continue;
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
                $ms->execute([
                    $actId,
                    sanitize($name),
                    sanitize($_POST['mat_desc'][$i] ?? ''),
                    (int)($_POST['mat_qty'][$i] ?? 1),
                    $matProvider,
                    $matUnit,
                    $matRate,
                    $matCost
                ]);
            }
        } else {
            $ms = $db->prepare("INSERT INTO materials (activity_id,item_name,description,quantity,provider,est_cost) VALUES (?,?,?,?,?,?)");
            foreach ($_POST['mat_item'] as $i => $name) {
                if (!trim($name)) continue;
                $ms->execute([
                    $actId,
                    sanitize($name),
                    sanitize($_POST['mat_desc'][$i] ?? ''),
                    (int)($_POST['mat_qty'][$i] ?? 1),
                    sanitize($_POST['mat_provider'][$i] ?? ''),
                    (float)($_POST['mat_cost'][$i] ?? 0)
                ]);
            }
        }
    }

    // 3. Program & Invitation Mode
    $invMode = in_array($_POST['invitation_mode'] ?? 'create', ['create', 'upload'], true) ? $_POST['invitation_mode'] : 'create';
    $savedInvitationPath = null;
    if (!empty($_FILES['invitation_file']['name'])) {
        $invPath = uploadFile($_FILES['invitation_file'], 'invitations', $actId);
        if ($invPath) {
            $savedInvitationPath = $invPath;
        }
    }
    try {
        $colCheckInv = $db->query("SHOW COLUMNS FROM activities LIKE 'invitation_mode'")->fetch();
        if ($colCheckInv) {
            $db->prepare("UPDATE activities SET invitation_mode = ?, invitation_path = ? WHERE id = ?")
                ->execute([$invMode, $savedInvitationPath, $actId]);
        }
    } catch (\Throwable $e) {
    }

    if (!empty($_POST['prog_segment'])) {
        $ps = $db->prepare("INSERT INTO program_sequence (activity_id,time_slot,segment,description,person_ic,sort_order) VALUES (?,?,?,?,?,?)");
        foreach ($_POST['prog_segment'] as $i => $seg) {
            if (!trim($seg)) continue;
            $rawPic = $_POST['prog_pic'][$i] ?? '';
            $pic = function_exists('autoCapitalizeText') ? autoCapitalizeText($rawPic) : $rawPic;
            $rawProgTime = trim((string)($_POST['prog_time'][$i] ?? ''));
            $cleanProgTime = ($rawProgTime !== '') ? (function_exists('to24HourTime') ? to24HourTime($rawProgTime) : $rawProgTime) : null;
            $ps->execute([
                $actId,
                $cleanProgTime,
                sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($seg) : $seg),
                sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($_POST['prog_desc'][$i] ?? '') : ($_POST['prog_desc'][$i] ?? '')),
                sanitize($pic),
                $i
            ]);
        }
    }

    // 4. Manpower (Person in Charge + Members Under Supervision)
    if (!empty($_POST['mp_role'])) {
        $hasMpCountCol = false;
        try {
            $colCheckMp = $db->query("SHOW COLUMNS FROM manpower LIKE 'member_count'")->fetch();
            $hasMpCountCol = !empty($colCheckMp);
        } catch (\Throwable $e) {
        }

        if ($hasMpCountCol) {
            $mp = $db->prepare("INSERT INTO manpower (activity_id,role,assigned_person,type,member_count) VALUES (?,?,?,?,?)");
        } else {
            $mp = $db->prepare("INSERT INTO manpower (activity_id,role,assigned_person,type) VALUES (?,?,?,?)");
        }
        foreach ($_POST['mp_role'] as $i => $role) {
            if (!trim($role)) continue;
            $rawMpType = strtolower(trim((string)($_POST['mp_type'][$i] ?? 'faculty')));
            $normMpType = in_array($rawMpType, ['faculty', 'staff', 'student'], true) ? $rawMpType : 'faculty';
            $rawPerson = $_POST['mp_person'][$i] ?? '';
            $person = function_exists('autoCapitalizeText') ? autoCapitalizeText($rawPerson) : $rawPerson;
            $memberCount = max(0, (int)($_POST['mp_member_count'][$i] ?? 1));
            if ($hasMpCountCol) {
                $mp->execute([$actId, sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($role) : $role), sanitize($person), $normMpType, $memberCount]);
            } else {
                $mp->execute([$actId, sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($role) : $role), sanitize($person), $normMpType]);
            }
        }
    }

    // 5. Schedule
    if (!empty($_POST['sched_event'])) {
        $sc = $db->prepare("INSERT INTO schedules (activity_id,sched_date,event_name,schedule_type,venue,organizer) VALUES (?,?,?,?,?,?)");
        foreach ($_POST['sched_event'] as $i => $ev) {
            if (!trim($ev)) continue;
            $rawOrg = $_POST['sched_organizer'][$i] ?? '';
            $org = function_exists('autoCapitalizeText') ? autoCapitalizeText($rawOrg) : $rawOrg;
            $schedType = trim($_POST['sched_type'][$i] ?? 'main_event');
            if (!in_array($schedType, ['preparation', 'main_event', 'sub_event'], true)) {
                $schedType = 'main_event';
            }
            $sc->execute([
                $actId,
                $_POST['sched_date'][$i] ?? null,
                sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($ev) : $ev),
                $schedType,
                sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($_POST['sched_venue'][$i] ?? '') : ($_POST['sched_venue'][$i] ?? '')),
                sanitize($org)
            ]);
        }
    }

    // 6. Guidelines (Combined Judging Criteria & Scoring System, Regular & Special Awards, Attachment Upload)
    $savedGuidelinesAttach = null;
    if (!empty($_FILES['guidelines_attachment']['name'])) {
        $glPath = uploadFile($_FILES['guidelines_attachment'], 'guidelines', $actId);
        if ($glPath) {
            $savedGuidelinesAttach = $glPath;
        }
    }

    // 6b. Panel 1 Module 2.2: Supporting Documents File Attachment Handler (Letter requests, Safety guidelines, Design layouts, Parental consents)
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
            $sPath = uploadFile($sFile, 'supporting', $actId);
            if ($sPath) {
                $sCat = sanitize($_POST['supporting_doc_category'][$sIdx] ?? 'Supporting Document');
                $sLabel = mb_substr("{$sCat} - " . sanitize($sName), 0, 290, 'UTF-8');
                $supDocStmt->execute([$actId, $sLabel, $sPath, $user['id']]);
            }
        }
    }
    $hasGlExtraCols = false;
    try {
        $colCheckGl = $db->query("SHOW COLUMNS FROM guidelines LIKE 'regular_awards'")->fetch();
        $hasGlExtraCols = !empty($colCheckGl);
    } catch (\Throwable $e) {
    }

    if ($hasGlExtraCols) {
        $gl = $db->prepare("INSERT INTO guidelines (activity_id,mechanics,criteria,scoring_system,regular_awards,special_awards,attachment_path) VALUES (?,?,?,?,?,?,?)");
        $gl->execute([
            $actId,
            sanitize($_POST['guidelines_mechanics'] ?? ''),
            sanitize($_POST['guidelines_criteria'] ?? ''),
            sanitize($_POST['guidelines_scoring'] ?? ''),
            sanitize($_POST['guidelines_regular_awards'] ?? ''),
            sanitize($_POST['guidelines_awards'] ?? ''),
            $savedGuidelinesAttach
        ]);
    } else {
        $gl = $db->prepare("INSERT INTO guidelines (activity_id,mechanics,criteria,scoring_system,special_awards) VALUES (?,?,?,?,?)");
        $gl->execute([
            $actId,
            sanitize($_POST['guidelines_mechanics'] ?? ''),
            sanitize($_POST['guidelines_criteria'] ?? ''),
            sanitize($_POST['guidelines_scoring'] ?? ''),
            sanitize($_POST['guidelines_awards'] ?? '')
        ]);
    }

    // 7. Faculty Tasks
    $taskNotificationsToSend = [];
    $taskItems = !empty($_POST['ft_task']) && is_array($_POST['ft_task'])
        ? $_POST['ft_task']
        : (!empty($_POST['ft_name']) && is_array($_POST['ft_name']) ? $_POST['ft_name'] : []);

    if (!empty($taskItems)) {
        $ft = $db->prepare("
            INSERT INTO faculty_tasks (
                activity_id, assigned_user_id, faculty_name, assigned_task,
                task_title, contribution_desc, task_description, role_in_event,
                start_date, due_date, status, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Not Started', ?)
        ");

        $facultyLookupStmt = $db->prepare("SELECT id, name FROM users WHERE id = ? AND role IN ('faculty', 'program_head', 'admin1', 'admin2') LIMIT 1");

        foreach ($taskItems as $i => $itemVal) {
            $rawTaskTitle = $_POST['ft_task'][$i] ?? '';
            $tTitle = sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($rawTaskTitle) : $rawTaskTitle);
            $rawUserId = isset($_POST['ft_user_id'][$i]) && is_numeric($_POST['ft_user_id'][$i]) ? (int)$_POST['ft_user_id'][$i] : 0;
            $rawSubName = $_POST['ft_name'][$i] ?? '';
            $submittedName = sanitize(function_exists('autoCapitalizeText') ? autoCapitalizeText($rawSubName) : $rawSubName);

            // Skip row if task title, submitted name, and user ID are all completely empty
            if ($tTitle === '' && $submittedName === '' && $rawUserId === 0) {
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
                        header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=invalid_faculty_assignment");
                        exit;
                    } else {
                        $assignedUserId = null;
                        $facultyName = $submittedName !== '' ? $submittedName : null;
                    }
                }
            }

            $tDesc = sanitize($_POST['ft_contribution'][$i] ?? '');
            $tRole = sanitize($_POST['ft_role'][$i] ?? '');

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
                }
            }

            $ft->execute([
                $actId,
                $assignedUserId,
                $facultyName,
                $tTitle,
                $tTitle,
                $tDesc,
                $tDesc,
                $tRole,
                $startDate,
                $dueDate,
                $user['id'] ?? null
            ]);

            if ($assignedUserId && $status !== 'draft') {
                $taskNotificationsToSend[] = [
                    'user_id'    => $assignedUserId,
                    'task_title' => $tTitle,
                    'due_date'   => $dueDate
                ];
            }
        }
    }

    // 8. Floor Plan upload
    $path = null;
    if ($floorPlanRequired || !empty($_FILES['floor_plan_file']['name']) || !empty($_POST['floor_plan_image'])) {
        if (!empty($_FILES['floor_plan_file']['name'])) {
            $path = uploadFile($_FILES['floor_plan_file'], 'floorplans', $actId);
            if ($path === false) {
                $db->rollBack();
                header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=upload_failed");
                exit;
            }
            $newlyCreatedDiskPath = UPLOAD_PATH . $path;
        } elseif (!empty($_POST['floor_plan_image'])) {
            // Base64 image
            $data = $_POST['floor_plan_image'];
            list($type, $data) = explode(';', $data);
            list(, $data)      = explode(',', $data);
            $data = base64_decode($data);
            $filename = 'fp_' . $actId . '_' . time() . '.png';
            $uploadDir = __DIR__ . '/../uploads/floorplans/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);
            file_put_contents($uploadDir . $filename, $data);
            $newlyCreatedDiskPath = $uploadDir . $filename;
            $path = 'uploads/floorplans/' . $filename;
            if (function_exists('attemptOneDriveArchiveCopy')) {
                attemptOneDriveArchiveCopy($newlyCreatedDiskPath, $filename, 'floorplans', $actId);
            }
        }
    }

    // Only insert a floor_plans record if a floor plan is required or if actual content was provided
    $hasCanvasShapes = false;
    if (!empty($_POST['floor_plan_json'])) {
        $cj = json_decode($_POST['floor_plan_json'], true);
        if (is_array($cj)) {
            if (!empty($cj['shapes']) && is_array($cj['shapes']) && count($cj['shapes']) > 0) {
                $hasCanvasShapes = true;
            } elseif (!empty($cj['floors']) && is_array($cj['floors'])) {
                foreach ($cj['floors'] as $fl) {
                    if (is_array($fl) && !empty($fl['shapes']) && is_array($fl['shapes']) && count($fl['shapes']) > 0) {
                        $hasCanvasShapes = true;
                        break;
                    }
                }
            }
        }
    }
    $hasFpNotes = trim($_POST['floor_plan_notes'] ?? '') !== '';

    if ($path || $hasCanvasShapes || ($floorPlanRequired && ($hasFpNotes || !empty($_POST['floor_plan_json'])))) {
        $fp = $db->prepare("INSERT INTO floor_plans (activity_id,file_path,notes,canvas_json) VALUES (?,?,?,?)");
        $fp->execute([$actId, $path, sanitize($_POST['floor_plan_notes'] ?? ''), $_POST['floor_plan_json'] ?? null]);
    }

    // 8.5 Poster upload
    $savedPosterPath = null;
    if (!empty($_FILES['poster_file']['name'])) {
        $posterPath = uploadFile($_FILES['poster_file'], 'posters', $actId);
        if ($posterPath) {
            $db->prepare("UPDATE activities SET poster_path=? WHERE id=?")->execute([$posterPath, $actId]);
            $savedPosterPath = $posterPath;
        }
    }

    // 9. KPIs
    if (!empty($_POST['kpi_indicator'])) {
        $kpi = $db->prepare("INSERT INTO kpi_evaluations (activity_id, indicator, target_metric, evaluation_method) VALUES (?,?,?,?)");
        foreach ($_POST['kpi_indicator'] as $i => $ind) {
            if (!trim($ind)) continue;
            $kpi->execute([
                $actId,
                sanitize($ind),
                sanitize($_POST['kpi_target'][$i] ?? ''),
                sanitize($_POST['kpi_method'][$i] ?? '')
            ]);
        }
    } elseif (!empty($_POST['kpi_criteria'])) {
        $kpi = $db->prepare("INSERT INTO kpi_evaluations (activity_id, indicator, target_metric, evaluation_method) VALUES (?,?,?,?)");
        foreach ($_POST['kpi_criteria'] as $i => $crit) {
            if (!trim($crit)) continue;
            $target = isset($_POST['kpi_rating'][$i]) ? ('Rating: ' . $_POST['kpi_rating'][$i]) : '';
            $kpi->execute([
                $actId,
                sanitize($crit),
                sanitize($target),
                'Student Evaluation'
            ]);
        }
    }

    // 9. Routing logic
    $emailsToSend = [];
    if ($status === 'submitted') {
        $source = $_POST['source'] ?? 'faculty';
        $userRole = $user['role'] ?? 'faculty';
        $wfSettings = function_exists('getWorkflowSettings') ? getWorkflowSettings($db) : ['approver_count' => 'default'];

        if (($wfSettings['approver_count'] ?? 'default') === '1') {
            // 1-Approver mode: route directly to Final Approval (Dean)
            $nextStatus = 'pending_final_approval';
            $notifyRole = 'dean';
            $statusDisplayName = 'Pending Final Approval';
        } elseif ($userRole === 'admin2') {
            // Events Committee Head (admin2) submits own proposal -> routed directly to Dean for final approval
            $nextStatus = 'pending_final_approval';
            $notifyRole = 'dean';
            $statusDisplayName = 'Pending Final Approval';
        } elseif ($userRole === 'admin1' && $source === 'student_org') {
            // Student Org Head (admin1) submits Student Org / IT Club proposal -> auto-endorsed to Events Committee Head (admin2) (or Dean in 2-approver mode)
            $isTwoOnly = (($wfSettings['approver_count'] ?? 'default') === '2');
            $nextStatus = $isTwoOnly ? 'pending_final_approval' : 'endorsed';
            $notifyRole = $isTwoOnly ? 'dean' : 'admin2';
            $statusDisplayName = $isTwoOnly ? 'Pending Final Approval' : 'Endorsed for Review';
        } elseif ($source === 'student_org') {
            $nextStatus = 'submitted';
            $notifyRole = 'admin1';
            $statusDisplayName = 'Submitted';
        } else {
            // Faculty, Program Head, and admin1 Faculty-headed proposals route directly to Events Committee Head (admin2)
            $nextStatus = 'submitted';
            $notifyRole = 'admin2';
            $statusDisplayName = 'Submitted';
        }

        $db->prepare("UPDATE activities SET status=? WHERE id=?")->execute([$nextStatus, $actId]);

        // Notify appropriate admin / reviewer
        $admins = $db->prepare("SELECT id, email, name FROM users WHERE role=?");
        $admins->execute([$notifyRole]);
        $adminRows = $admins->fetchAll();
        $notifStmt = $db->prepare("INSERT INTO notifications (user_id,activity_id,message) VALUES (?,?,?)");
        $proposalTitle = sanitize($_POST['title'] ?? '');
        foreach ($adminRows as $admin) {
            $notifStmt->execute([$admin['id'], $actId, "Submitted proposal: " . $proposalTitle]);
            if (!empty($admin['email'])) {
                $emailsToSend[] = [
                    'email'  => $admin['email'],
                    'name'   => $admin['name'] ?? 'Administrator',
                    'role'   => $notifyRole,
                    'status' => $statusDisplayName,
                ];
            }
        }
    }

    if ($db->inTransaction()) {
        $db->commit();
    }

    // Collaborative Setup: Ensure Owner is never inserted into proposal_collaborators and log initial creation
    try {
        $db->prepare("DELETE FROM proposal_collaborators WHERE activity_id = ? AND (user_id = ? OR LOWER(COALESCE(role, '')) = 'owner')")
            ->execute([$actId, (int)$user['id']]);

        $actionDesc = ($status === 'submitted') ? 'submitted_proposal' : 'created_proposal';
        $detailsDesc = ($status === 'submitted') ? 'Created and submitted proposal for approval' : 'Created initial activity proposal draft';
        logProposalContribution($actId, (int)$user['id'], $actionDesc, 'Event Details', $detailsDesc, $db);

        // Attach staged collaborators if any were selected during creation
        if (!empty($stagedCollabs)) {
            foreach ($stagedCollabs as $collab) {
                $targetUserId = (int)($collab['user_id'] ?? 0);
                $collabRole   = $collab['role'] ?? 'contributor';
                if ($targetUserId > 0 && $targetUserId !== (int)$user['id']) {
                    addProposalCollaborator($actId, $targetUserId, $collabRole, (int)$user['id'], $db);
                }
            }
            if ($isSendToCollaborators) {
                logProposalContribution(
                    $actId,
                    (int)$user['id'],
                    'shared_with_collaborators',
                    'Collaboration',
                    'Owner shared proposal draft with collaborators (' . count($stagedCollabs) . ' member(s))',
                    $db
                );
            }
        }

        // Safely clear session-based temporary collaborators
        if (!empty($sessionToken)) {
            unset($_SESSION['temp_collaborators'][$sessionToken]);
        }
        unset($_SESSION['proposal_create_token']);
    } catch (\Throwable $collabEx) {
        error_log("Collaborator registration notice: " . $collabEx->getMessage());
    }

    // Generate & dispatch Reference Link on proposal creation/save/submit (excluding owner & added collaborators)
    $isBgAutoSync = (($_POST['is_ajax_sync'] ?? '0') === '1');
    $refTitleCheck = trim((string)($_POST['title'] ?? ''));
    if (!$isBgAutoSync && $refTitleCheck !== '' && strcasecmp($refTitleCheck, 'Untitled Proposal Draft') !== 0) {
        try {
            $refTitle = sanitize($refTitleCheck);
            getOrCreateProposalReferenceLink($db, $actId);
            dispatchProposalReferenceLinks($db, $actId, (int)$user['id'], $refTitle, $user['name'] ?? 'Faculty Member');
        } catch (\Throwable $refEx) {
            error_log("Reference link dispatch notice: " . $refEx->getMessage());
        }
    }

    // Non-blocking Instant Response Delivery (FastCGI)
    $targetRedirect = ($status === 'submitted')
        ? ((($user['role'] ?? '') === 'program_head') ? BASE_URL . "/program_head/dashboard.php?submitted=1" : BASE_URL . "/faculty/proposal-view.php?id={$actId}&submitted=1")
        : ((($user['role'] ?? '') === 'program_head') ? BASE_URL . "/program_head/dashboard.php?saved=1" : BASE_URL . "/faculty/dashboard.php?saved=1");

    if ($isSendToCollaborators) {
        $targetRedirect = BASE_URL . "/faculty/proposal-edit.php?id={$actId}&shared=1";
    }

    // Automatically generate and archive proposal PDF snapshot to OneDrive upon submission
    if ($status === 'submitted') {
        try {
            syncProposalPdfSnapshot($actId, 'submitted', (int)$user['id']);
        } catch (\Throwable $snapEx) {
            error_log("Failed to create proposal snapshot on save: " . $snapEx->getMessage());
        }
    }

    // Dispatch task assignment notifications safely after transaction commit
    if (!empty($taskNotificationsToSend)) {
        foreach ($taskNotificationsToSend as $tNotif) {
            try {
                sendTaskAssignmentNotification($db, (int)$tNotif['user_id'], $actId, $tNotif['task_title'], $tNotif['due_date']);
            } catch (\Throwable $taskEx) {
                error_log("Failed to dispatch task assignment notification for user {$tNotif['user_id']}: " . $taskEx->getMessage());
            }
        }
    }

    // Send emails after successful commit so failure never impacts database transaction
    if (!empty($emailsToSend)) {
        try {
            $emailService = new EmailService();
            $proposalTitle = sanitize($_POST['title'] ?? '');
            foreach ($emailsToSend as $recipient) {
                $reviewLink = ($recipient['role'] === 'admin1')
                    ? BASE_URL . "/admin1/review.php?id=" . $actId
                    : BASE_URL . "/admin2/review.php?id=" . $actId;

                $emailService->sendNotification(
                    $recipient['email'],
                    $recipient['name'],
                    "New Proposal Submitted: " . $proposalTitle,
                    $proposalTitle,
                    $recipient['status'],
                    "A new activity proposal has been submitted by " . htmlspecialchars($user['name']) . " and is awaiting your review.",
                    $reviewLink,
                    $actId,
                    "proposal_submitted"
                );
            }

            // Also notify author with confirmation that their proposal was submitted successfully
            if (!empty($user['email'])) {
                $authorViewLink = (($user['role'] ?? '') === 'program_head')
                    ? BASE_URL . "/program_head/dashboard.php"
                    : BASE_URL . "/faculty/proposal-view.php?id=" . $actId;
                $emailService->sendNotification(
                    $user['email'],
                    $user['name'],
                    "Proposal Submitted Successfully: " . $proposalTitle,
                    $proposalTitle,
                    'Submitted',
                    "Your activity proposal '" . $proposalTitle . "' has been submitted successfully and is awaiting review.",
                    $authorViewLink,
                    $actId,
                    "proposal_submitted_author_confirm"
                );
            }
        } catch (\Throwable $mailEx) {
            error_log("Failed to dispatch submission email for activity {$actId}: " . $mailEx->getMessage());
        }
    }

    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success'     => true,
            'activity_id' => $actId,
            'source'      => $saveSource,
            'poster_path' => $savedPosterPath,
            'status'      => $status,
            'shared'      => $isSendToCollaborators,
            'message'     => $isSendToCollaborators
                ? 'Proposal draft saved and shared with collaborators successfully.'
                : ($status === 'submitted' ? 'Proposal submitted for approval successfully.' : 'Proposal draft saved successfully.'),
            'redirect'    => $targetRedirect,
            'updated_at'  => date('Y-m-d H:i:s'),
            'title'       => sanitize($_POST['title'] ?? '')
        ]);
        exit;
    }

    if ($isSendToCollaborators) {
        header("Location: " . BASE_URL . "/faculty/proposal-edit.php?id={$actId}&shared=1");
        exit;
    }
    header("Location: " . $targetRedirect);
    exit;
} catch (\Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        try {
            $db->rollBack();
        } catch (\Throwable $rbEx) {
            error_log("Rollback error in proposal-save: " . $rbEx->getMessage());
        }
    }
    // Clean up newly created orphaned floor plan file if creation transaction failed
    if (!empty($newlyCreatedDiskPath) && file_exists($newlyCreatedDiskPath)) {
        try {
            $floorplansDir = realpath(UPLOAD_PATH . 'floorplans');
            $realNew = realpath($newlyCreatedDiskPath);
            if ($floorplansDir && $realNew && str_starts_with($realNew, $floorplansDir) && is_file($realNew)) {
                $newBase = basename($realNew);
                $refCheck = $db->prepare("SELECT COUNT(*) FROM floor_plans WHERE file_path LIKE ?");
                $refCheck->execute(['%' . $newBase]);
                if ((int)$refCheck->fetchColumn() === 0) {
                    @unlink($realNew);
                }
            }
        } catch (\Throwable $rollEx) {
            error_log("Failed to clean up orphaned floor plan on creation rollback: " . $rollEx->getMessage());
        }
    }
    error_log("proposal-save exception: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    if ($isAjax) {
        http_response_code(422);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success'    => false,
            'error_code' => 'server_error',
            'error'      => 'Server error saving proposal: ' . $e->getMessage()
        ]);
        exit;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['proposal_error'] = 'An unexpected error occurred while saving the proposal. Please verify your data and try again.';
    }
    header("Location: " . BASE_URL . "/faculty/proposal-create.php?error=server_error");
    exit;
}
