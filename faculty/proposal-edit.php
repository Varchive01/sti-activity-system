<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
requireRole('faculty', 'program_head', 'admin1', 'admin2');
$user = currentUser();
$db   = getDB();
$eligibleFacultyList = function_exists('getEligibleFacultyMembers') ? getEligibleFacultyMembers($db) : [];
$facultyUsersStmt = $db->query("SELECT id, name, department, role FROM users WHERE role IN ('faculty', 'program_head', 'admin1', 'admin2') AND COALESCE(is_active, 1) = 1 ORDER BY name ASC");
$facultyUsers = $facultyUsersStmt ? $facultyUsersStmt->fetchAll(PDO::FETCH_ASSOC) : [];

$facultyDepartmentGroups = function_exists('getDynamicFacultyDepartmentGroups') ? getDynamicFacultyDepartmentGroups($db) : [];

if (!function_exists('renderFacultyTaskOptgroups')) {
  function renderFacultyTaskOptgroups(array $groups, array $facultyUsers = [], $selectedUserId = null, $selectedName = null): string
  {
    if (function_exists('renderDynamicFacultyTaskOptgroups')) {
      return renderDynamicFacultyTaskOptgroups($groups, $facultyUsers, $selectedUserId, $selectedName);
    }
    return '';
  }
}

$id = (int)($_GET['id'] ?? 0);
$act = $db->prepare("SELECT * FROM activities WHERE id=? AND status IN ('draft','submitted','returned_for_revision')");
$act->execute([$id]);
$activity = $act->fetch();
if (!$activity) {
  header('Location: ' . BASE_URL . '/faculty/activities.php');
  exit;
}
if (!canUserAccessActivity($id, 'modify', $user['id'], $user['role'], $user['dept'])) {
  http_response_code(403);
  die('Access denied: You do not have permission to edit this proposal.');
}

// Collaborative Proposal Data
$isOwner = ((int)$activity['faculty_id'] === (int)$user['id']);
$myRole = getProposalUserRole($id, (int)$user['id'], $db);
$allCollaborators = getProposalCollaborators($id, $db, false);
$proposalOwnerName = $user['name'] ?? 'Proposal Owner';
try {
  $owQ = $db->prepare("SELECT name FROM users WHERE id = ? LIMIT 1");
  $owQ->execute([(int)$activity['faculty_id']]);
  $fetchedOw = trim((string)$owQ->fetchColumn());
  if ($fetchedOw !== '') $proposalOwnerName = $fetchedOw;
} catch (\Throwable $e) {
}

$todayManila = date('Y-m-d');
$tomorrowManila = date('Y-m-d', strtotime('+1 day'));

// Parse section-specific reviewer comments from revision_sections JSON
$revisionSections = [];
if (!empty($activity['revision_sections'])) {
  $decoded = json_decode($activity['revision_sections'], true);
  if (is_array($decoded)) $revisionSections = $decoded;
}

// Map section key → wizard step number
$sectionStepMap = [
  'event_details'  => 1,
  'objectives'     => 2,
  'materials'      => 3,
  'floor_plan'     => 4,
  'people'         => 5,
  'schedule'       => 6,   // schedule, program & faculty tasks
  'faculty_tasks'  => 6,
  'guidelines'     => 7,
  'kpi'            => 8,
];

// Build list of flagged step numbers (for JS auto-navigation)
$flaggedSteps = [];
foreach ($revisionSections as $key => $cmt) {
  if (isset($sectionStepMap[$key])) $flaggedSteps[] = $sectionStepMap[$key];
}
$flaggedSteps = array_values(array_unique($flaggedSteps));
sort($flaggedSteps);

ensureDynamicTableRowUidColumns($db);

$mats = $db->prepare("SELECT * FROM materials WHERE activity_id=? ORDER BY id ASC");
$mats->execute([$id]);
$materials = $mats->fetchAll();
$prog = $db->prepare("SELECT * FROM program_sequence WHERE activity_id=? ORDER BY sort_order");
$prog->execute([$id]);
$program = $prog->fetchAll();
$mp   = $db->prepare("SELECT * FROM manpower WHERE activity_id=?");
$mp->execute([$id]);
$manpower = $mp->fetchAll();
$sc   = $db->prepare("SELECT * FROM schedules WHERE activity_id=?");
$sc->execute([$id]);
$schedules = $sc->fetchAll();
$gl   = $db->prepare("SELECT * FROM guidelines WHERE activity_id=?");
$gl->execute([$id]);
$guidelines = $gl->fetch();
$ft   = $db->prepare("SELECT * FROM faculty_tasks WHERE activity_id=?");
$ft->execute([$id]);
$ftasks = $ft->fetchAll();
$fp   = $db->prepare("SELECT * FROM floor_plans WHERE activity_id=?");
$fp->execute([$id]);
$floorplan = $fp->fetch();

$floorPlanRequiredVal = isset($activity['floor_plan_required']) ? (int)$activity['floor_plan_required'] : 1;

$kpiStmt = $db->prepare("SELECT * FROM kpi_evaluations WHERE activity_id=? ORDER BY id ASC");
$kpiStmt->execute([$id]);
$kpis = $kpiStmt->fetchAll();

// Fetch target participant sections
$participantRows = [];
try {
  $partStmt = $db->prepare("SELECT * FROM activity_participants WHERE activity_id=? ORDER BY row_no ASC, id ASC");
  $partStmt->execute([$id]);
  $participantRows = $partStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
  // Table not yet queried or empty
}

// Fetch post-event data & evaluation response summary if available
$postEventData = null;
try {
  $peStmt = $db->prepare("SELECT * FROM post_event WHERE activity_id=? LIMIT 1");
  $peStmt->execute([$id]);
  $postEventData = $peStmt->fetch(PDO::FETCH_ASSOC);
} catch (Exception $e) {
  $postEventData = null;
}

$evalSummary = ['count' => 0, 'avg' => null];
try {
  $esStmt = $db->prepare("SELECT COUNT(id) as count, AVG(rating) as avg_rating FROM kpi_evaluations WHERE activity_id=? AND rating IS NOT NULL");
  $esStmt->execute([$id]);
  $esRes = $esStmt->fetch(PDO::FETCH_ASSOC);
  if ($esRes) {
    $evalSummary['count'] = (int)($esRes['count'] ?? 0);
    $evalSummary['avg'] = $esRes['avg_rating'] !== null ? (float)$esRes['avg_rating'] : null;
  }
} catch (Exception $e) {
  // Ignore
}

// Backward compatibility: If no child rows exist, synthesize 1 row from legacy activity data
if (empty($participantRows) && !empty($activity['target_participants'])) {
  $participantRows = [
    [
      'row_no' => 1,
      'subject_section' => $activity['involved_subjects'] ?? '',
      'participants_count' => (int)$activity['target_participants'],
      'teacher_name' => ''
    ]
  ];
}
if (empty($participantRows)) {
  $participantRows = [
    [
      'row_no' => 1,
      'subject_section' => '',
      'participants_count' => '',
      'teacher_name' => ''
    ]
  ];
}

$isReturned = ($activity['status'] === 'returned_for_revision');
$hasSectionComments = !empty($revisionSections);

// Check editability for each section
$s1Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['event_details']);
$s2Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['objectives']);
$s3Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['materials']);
$s4Editable = true; // Always fully editable as requested
$s5Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['people']);
$s6Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['schedule']) || !empty($revisionSections['faculty_tasks']);
$s7Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['guidelines']);
$s8Editable = !$isReturned || !$hasSectionComments || !empty($revisionSections['kpi']);

// Attribute strings
$s1Attr = $s1Editable ? '' : 'readonly style="background:var(--bg-base); cursor:not-allowed;"';
$s1SelectStyle = $s1Editable ? '' : 'style="pointer-events: none; background:var(--bg-base); cursor:not-allowed;" tabindex="-1"';

$s2Attr = $s2Editable ? '' : 'readonly style="background:var(--bg-base); cursor:not-allowed;"';

$s3Attr = $s3Editable ? '' : 'readonly style="background:var(--bg-base); cursor:not-allowed;"';

$s4Attr = $s4Editable ? '' : 'readonly style="background:var(--bg-base); cursor:not-allowed;"';

$s5Attr = $s5Editable ? '' : 'readonly style="background:var(--bg-base); cursor:not-allowed;"';
$s5SelectStyle = $s5Editable ? '' : 'style="pointer-events: none; background:var(--bg-base); cursor:not-allowed;" tabindex="-1"';

$s6Attr = $s6Editable ? '' : 'readonly style="background:var(--bg-base); cursor:not-allowed;"';

$s7Attr = $s7Editable ? '' : 'readonly style="background:var(--bg-base); cursor:not-allowed;"';

$s8Attr = $s8Editable ? '' : 'readonly style="background:var(--bg-base); cursor:not-allowed;"';
$s8SelectStyle = $s8Editable ? '' : 'style="pointer-events: none; background:var(--bg-base); cursor:not-allowed;" tabindex="-1"';
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="base-url" content="<?= BASE_URL ?>">
  <meta name="current-user" data-id="<?= (int)$user['id'] ?>" data-role="<?= htmlspecialchars($user['role']) ?>" data-dept="<?= htmlspecialchars($user['dept'] ?? '') ?>">
  <title>Edit Proposal – STI Activity System</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/teacher-multiselect.css?v=<?= time() ?>">
  <style>
    .wizard-panel {
      display: none
    }

    .wizard-panel.active {
      display: block
    }

    .nav-btns {
      display: flex;
      justify-content: space-between;
      margin-top: 24px
    }

    @keyframes spin {
      to {
        transform: rotate(360deg);
      }
    }

    .spinner-border {
      display: inline-block;
      width: 1rem;
      height: 1rem;
      vertical-align: text-bottom;
      border: 0.2em solid currentColor;
      border-right-color: transparent;
      border-radius: 50%;
      animation: spin .75s linear infinite;
    }

    /* Modal styling overrides to support Bootstrap 5 Modals without full Bootstrap CSS */
    .modal {
      position: fixed;
      top: 0;
      left: 0;
      z-index: 1055;
      display: none;
      width: 100% !important;
      height: 100% !important;
      max-width: none !important;
      max-height: none !important;
      margin: 0 !important;
      padding: 0 !important;
      border: none !important;
      border-radius: 0 !important;
      box-shadow: none !important;
      overflow-x: hidden;
      overflow-y: auto;
      outline: 0;
      background: rgba(10, 22, 40, 0.65) !important;
      backdrop-filter: blur(10px) !important;
      -webkit-backdrop-filter: blur(10px) !important;
      animation: none !important;
    }

    [data-theme="dark"] .modal,
    html[data-theme="dark"] .modal,
    body.dark-mode .modal {
      background: rgba(4, 9, 20, 0.72) !important;
      backdrop-filter: blur(12px) !important;
      -webkit-backdrop-filter: blur(12px) !important;
    }

    .modal.fade {
      transition: opacity 0.15s linear;
    }

    .modal.show {
      display: block !important;
    }

    .modal-dialog {
      position: relative;
      width: auto;
      margin: 1.75rem auto;
      pointer-events: none;
    }

    .modal-dialog-centered {
      display: flex;
      align-items: center;
      min-height: calc(100% - 3.5rem);
    }

    .modal-dialog-centered::before {
      display: block;
      height: calc(100vh - 3.5rem);
      height: min-content;
      content: "";
    }

    @media (max-width: 575.98px) {
      .modal-dialog {
        margin: 0.5rem;
      }

      .modal-dialog-centered {
        min-height: calc(100% - 1rem);
      }

      .modal-dialog-centered::before {
        height: calc(100vh - 1rem);
      }
    }

    @media (min-width: 576px) {
      .modal-dialog {
        max-width: 500px;
      }
    }

    @media (min-width: 992px) {
      .modal-lg {
        max-width: 800px;
      }
    }

    @media (min-width: 1200px) {
      .modal-xl {
        max-width: 1050px;
      }
    }

    @media (min-width: 1025px) {
      #aiProposalValidationModal .modal-dialog {
        width: min(92vw, 1140px);
        max-width: min(92vw, 1140px);
        margin: 1.75rem auto;
      }
    }

    #aiProposalValidationModal .modal-dialog {
      width: calc(100% - 3.5rem);
      max-width: 1050px;
      margin: 1.75rem auto;
    }

    @media (max-width: 768px) {
      #aiProposalValidationModal .modal-dialog {
        width: calc(100% - 1.5rem);
        margin: 0.75rem auto;
      }
    }

    .modal-content {
      position: relative;
      display: flex;
      flex-direction: column;
      width: 100%;
      pointer-events: auto;
      background-color: var(--bg-card, #fff);
      background-clip: padding-box;
      border: 1px solid var(--border);
      border-radius: var(--radius);
      outline: 0;
    }

    .modal-backdrop {
      position: fixed;
      top: 0;
      left: 0;
      z-index: 1050;
      width: 100vw;
      height: 100vh;
      background-color: rgba(10, 22, 40, 0.65);
      backdrop-filter: blur(10px);
      -webkit-backdrop-filter: blur(10px);
    }

    .modal-backdrop.fade {
      opacity: 0;
    }

    .modal-backdrop.show {
      opacity: 1;
    }

    [data-theme="dark"] .modal-backdrop,
    html[data-theme="dark"] .modal-backdrop,
    body.dark-mode .modal-backdrop {
      background-color: rgba(4, 9, 20, 0.72) !important;
      backdrop-filter: blur(12px) !important;
      -webkit-backdrop-filter: blur(12px) !important;
    }

    .field-error {
      color: #dc3545;
      font-size: .75rem;
      margin-top: 4px;
      display: none;
    }

    .field-error.visible {
      display: block;
    }

    .step-error-banner {
      display: none;
      background: var(--warning-lt, #fff3cd);
      border: 1px solid var(--warning, #ffc107);
      color: var(--text-main, #856404);
      padding: 10px 16px;
      border-radius: 8px;
      margin-bottom: 20px;
      font-size: .875rem;
    }

    .step-error-banner.visible {
      display: flex;
      align-items: center;
      gap: 8px;
    }

    [data-theme="dark"] .step-error-banner {
      background: rgba(217, 119, 6, 0.15) !important;
      border-color: rgba(217, 119, 6, 0.35) !important;
      color: #FCD34D !important;
    }

    /* Wizard step navigation */
    .wizard-steps {
      display: flex !important;
      align-items: stretch !important;
      gap: 0 !important;
      padding: 0 !important;
      background: var(--bg-card) !important;
      border: 1px solid var(--border) !important;
      border-radius: var(--radius, 12px) !important;
      max-width: 100%;
      overflow-x: auto;
      overflow-y: hidden;
      -webkit-overflow-scrolling: touch;
      scrollbar-width: thin;
    }

    .wizard-step {
      background: var(--bg-card) !important;
      color: var(--text-muted) !important;
      border-right: 1px solid var(--border) !important;
      transition: background-color 0.2s ease, color 0.2s ease;
      white-space: nowrap;
      flex: 1 1 0 !important;
      min-width: 72px;
      margin: 0 !important;
      padding: 12px 10px;
      display: flex !important;
      flex-direction: column !important;
      align-items: center !important;
      justify-content: center !important;
      gap: 4px;
      box-sizing: border-box;
    }

    .wizard-step:first-child {
      border-top-left-radius: calc(var(--radius, 12px) - 1px) !important;
      border-bottom-left-radius: calc(var(--radius, 12px) - 1px) !important;
    }

    .wizard-step:last-child {
      border-right: none !important;
      border-top-right-radius: calc(var(--radius, 12px) - 1px) !important;
      border-bottom-right-radius: calc(var(--radius, 12px) - 1px) !important;
    }

    .wizard-step .step-num {
      background: var(--border) !important;
      color: var(--text-muted) !important;
    }

    .wizard-step.active {
      background: rgba(2, 132, 199, 0.12) !important;
      color: var(--sti-blue) !important;
      font-weight: 600;
      box-shadow: none !important;
    }

    .wizard-step.active .step-num {
      background: var(--sti-blue) !important;
      color: #ffffff !important;
    }

    .wizard-step.done {
      color: var(--sti-blue) !important;
    }

    .wizard-step.done .step-num {
      background: var(--sti-blue) !important;
      color: #ffffff !important;
    }

    /* Flagged step indicator */
    .wizard-step.flagged .step-num {
      background: #F59E0B !important;
      color: #fff !important;
    }

    .wizard-step.flagged {
      color: #92400E !important;
    }

    /* Flagged card highlight */
    .card.section-flagged {
      border: 2px solid #F59E0B;
      box-shadow: 0 0 0 3px rgba(245, 158, 11, .15);
    }

    /* Reviewer comment banner inside flagged card */
    .reviewer-comment-banner {
      background: #FEF3C7;
      border-left: 4px solid #F59E0B;
      border-radius: 6px;
      padding: 12px 16px;
      margin-bottom: 16px;
      font-size: .84rem;
      color: #78350F;
      display: flex;
      gap: 10px;
      align-items: flex-start;
    }

    .reviewer-comment-banner .rc-icon {
      font-size: 1.1rem;
      flex-shrink: 0;
    }

    .reviewer-comment-banner .rc-label {
      font-weight: 700;
      display: block;
      margin-bottom: 3px;
    }

    [data-theme="dark"] .wizard-step.active {
      background: rgba(2, 132, 199, 0.22) !important;
      color: #38BDF8 !important;
      font-weight: 600;
      box-shadow: none !important;
    }

    [data-theme="dark"] .wizard-step.active .step-num {
      background: var(--sti-blue) !important;
      color: #ffffff !important;
    }

    [data-theme="dark"] .wizard-step.done {
      color: #38BDF8 !important;
    }

    [data-theme="dark"] .wizard-step.done .step-num {
      background: var(--sti-blue) !important;
      color: #ffffff !important;
    }

    [data-theme="dark"] .wizard-step.flagged {
      color: #FCD34D !important;
    }

    [data-theme="dark"] .wizard-step.flagged .step-num {
      background: #F59E0B !important;
      color: #ffffff !important;
    }

    [data-theme="dark"] .wizard-step:not(.locked):hover {
      background: rgba(255, 255, 255, 0.03) !important;
    }

    [data-theme="dark"] .reviewer-comment-banner {
      background: rgba(245, 158, 11, 0.15) !important;
      border-left-color: #F59E0B !important;
      color: #FCD34D !important;
    }

    /* Materials total */
    .materials-total-row {
      display: flex;
      justify-content: flex-end;
      align-items: center;
      gap: 12px;
      margin-top: 12px;
      padding: 10px 12px;
      background: var(--bg-base);
      border-radius: var(--radius-sm, 6px);
      border: 1px solid var(--border);
    }

    .materials-total-row label {
      font-weight: 600;
      font-size: .9rem;
      color: var(--text-muted);
    }

    .materials-total-row span {
      font-weight: 700;
      font-size: 1.05rem;
      color: var(--text-main);
      min-width: 100px;
      text-align: right;
    }

    [data-theme="dark"] .materials-total-row {
      background: var(--bg-card-elevated) !important;
      border-color: var(--border) !important;
    }

    [data-theme="dark"] .materials-total-row label {
      color: var(--text-muted) !important;
    }

    [data-theme="dark"] .materials-total-row span {
      color: var(--text-main) !important;
    }

    /* Venue Address Dropdown */
    .venue-address-wrapper {
      position: relative;
      width: 100%;
    }

    .venue-address-dropdown {
      position: absolute;
      top: calc(100% + 4px);
      left: 0;
      right: 0;
      background: var(--bg-card, #FFFFFF);
      border: 1px solid var(--border, #E2E8F0);
      border-radius: 8px;
      box-shadow: 0 4px 16px -2px rgba(15, 23, 42, 0.08), 0 2px 6px -1px rgba(15, 23, 42, 0.04);
      z-index: 50;
      padding: 4px;
      display: none;
    }

    .venue-address-item {
      padding: 10px 14px;
      font-size: 0.85rem;
      line-height: 1.4;
      color: var(--text-secondary, #1E293B);
      border-radius: 6px;
      cursor: pointer;
      user-select: none;
      transition: background 0.15s ease, color 0.15s ease;
      font-family: inherit;
      font-weight: 500;
    }

    .venue-address-item:hover,
    .venue-address-item:focus {
      background: #EFF6FF;
      color: #0284C7;
      outline: none;
    }

    /* Dark Mode */
    [data-theme="dark"] .venue-address-dropdown,
    [data-theme="dark"] #venue_address_dropdown {
      background: #15243C;
      border-color: #1E2D45;
      box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.5), 0 8px 10px -6px rgba(0, 0, 0, 0.4);
    }

    [data-theme="dark"] .venue-address-item,
    [data-theme="dark"] .venue-address-dropdown .venue-address-item,
    [data-theme="dark"] #venue_address_dropdown .venue-address-item {
      color: #F8FAFC;
    }

    [data-theme="dark"] .venue-address-item:hover,
    [data-theme="dark"] .venue-address-item:focus,
    [data-theme="dark"] .venue-address-dropdown .venue-address-item:hover,
    [data-theme="dark"] .venue-address-dropdown .venue-address-item:focus,
    [data-theme="dark"] #venue_address_dropdown .venue-address-item:hover,
    [data-theme="dark"] #venue_address_dropdown .venue-address-item:focus {
      background: #1E2D45;
      color: #38BDF8;
    }

    /* Form Controls Design System Consistency */
    .content .form-control,
    .content input[type="text"],
    .content input[type="email"],
    .content input[type="password"],
    .content input[type="date"],
    .content input[type="time"],
    .content input[type="number"],
    .content input[type="search"],
    .content select.form-control,
    .content select,
    .content textarea.form-control,
    .content textarea,
    .eval-question-card .form-control,
    .eval-question-card textarea,
    .eval-question-card select {
      background: var(--bg-card);
      color: var(--text-main);
      border: 1.5px solid var(--border);
      border-radius: var(--radius-sm, 8px);
      box-sizing: border-box;
      transition: border-color .18s ease, box-shadow .18s ease, background-color .18s ease;
    }

    [data-theme="dark"] .content .form-control,
    [data-theme="dark"] .content input[type="text"],
    [data-theme="dark"] .content input[type="email"],
    [data-theme="dark"] .content input[type="password"],
    [data-theme="dark"] .content input[type="date"],
    [data-theme="dark"] .content input[type="time"],
    [data-theme="dark"] .content input[type="number"],
    [data-theme="dark"] .content input[type="search"],
    [data-theme="dark"] .content select.form-control,
    [data-theme="dark"] .content select,
    [data-theme="dark"] .content textarea.form-control,
    [data-theme="dark"] .content textarea,
    [data-theme="dark"] .eval-question-card .form-control,
    [data-theme="dark"] .eval-question-card textarea,
    [data-theme="dark"] .eval-question-card select {
      background: var(--bg-card-elevated, #15243C) !important;
      color: var(--text-main, #F8FAFC) !important;
      border-color: var(--border, #1E2D45) !important;
    }

    [data-theme="dark"] .eval-question-card textarea.eval-question-input,
    [data-theme="dark"] .eval-question-card select.eval-type-select {
      background: var(--bg-card, #0F1B2E) !important;
      color: var(--text-main, #F8FAFC) !important;
      border-color: var(--border, #1E2D45) !important;
    }

    .content .form-control::placeholder,
    .content input::placeholder,
    .content textarea::placeholder,
    .eval-question-card textarea::placeholder {
      color: var(--text-muted);
      opacity: 0.75;
    }

    .content .form-control:focus,
    .content input:focus,
    .content select:focus,
    .content textarea:focus,
    .eval-question-card textarea:focus,
    .eval-question-card select:focus {
      border-color: var(--sti-blue) !important;
      box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.18) !important;
      outline: none;
    }

    .content select option,
    .eval-question-card select option {
      background: var(--bg-card, #FFFFFF);
      color: var(--text-main);
    }

    [data-theme="dark"] .content select option,
    [data-theme="dark"] .eval-question-card select option {
      background: var(--bg-card-elevated, #15243C);
      color: var(--text-main, #F8FAFC);
    }

    /* Dynamic Tables in Wizard Steps */
    .dynamic-table {
      border: 1px solid var(--border) !important;
      border-radius: var(--radius-sm, 8px) !important;
      overflow-x: auto;
      overflow-y: hidden;
      -webkit-overflow-scrolling: touch;
      background: var(--bg-card);
      max-width: 100%;
    }

    .dynamic-table table {
      width: 100%;
      min-width: 580px;
    }

    .dynamic-table table th {
      background: var(--bg-base) !important;
      color: var(--text-muted) !important;
      font-weight: 700 !important;
      font-size: 0.76rem !important;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      border-bottom: 1px solid var(--border) !important;
      padding: 10px 12px !important;
    }

    .dynamic-table table td {
      border-bottom: 1px solid var(--border) !important;
      background: var(--bg-card) !important;
      padding: 8px 10px !important;
      vertical-align: middle;
    }

    [data-theme="dark"] .dynamic-table table th {
      background: var(--bg-card-elevated, #15243C) !important;
      border-bottom-color: var(--border, #1E2D45) !important;
      color: var(--text-muted, #8899B2) !important;
    }

    [data-theme="dark"] .dynamic-table table td {
      background: var(--bg-card, #0F1B2E) !important;
      border-bottom-color: var(--border, #1E2D45) !important;
    }

    /* Target Participants Table & Header Controls */
    .target-participants-controls {
      display: flex;
      align-items: center;
      gap: 12px;
      flex-wrap: wrap;
    }

    .total-participants-badge {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      font-weight: 600;
      font-size: 0.875rem;
      color: var(--text-main, #1e293b);
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      padding: 6px 12px;
      border-radius: 6px;
    }

    .target-participants-scroll-box {
      border: 1px solid #e2e8f0;
      border-radius: 8px 8px 0 0;
      min-height: auto;
      max-height: none;
      overflow: visible !important;
      background: #ffffff;
      position: relative;
    }

    .target-participants-scroll-box::-webkit-scrollbar {
      width: 6px;
      height: 6px;
    }

    .target-participants-scroll-box::-webkit-scrollbar-thumb {
      background: #cbd5e1;
      border-radius: 3px;
    }

    .target-participants-scroll-box::-webkit-scrollbar-track {
      background: #f8fafc;
    }

    .target-participants-scroll-box table {
      width: 100%;
      border-collapse: separate;
      border-spacing: 0;
      background: #ffffff;
      margin: 0;
    }

    .target-participants-scroll-box table th {
      background: #f8fafc !important;
      color: #475569 !important;
      border-bottom: 1px solid #e2e8f0 !important;
      font-size: 0.75rem !important;
      font-weight: 700 !important;
      padding: 9px 12px !important;
      text-transform: uppercase !important;
      letter-spacing: 0.5px !important;
      position: sticky;
      top: 0;
      z-index: 5;
    }

    .target-participants-scroll-box table td {
      background: #ffffff;
      border-bottom: 1px solid #f1f5f9;
      padding: 6px 10px;
      vertical-align: middle;
      position: relative;
    }

    .target-participants-footer {
      display: flex;
      justify-content: space-between;
      align-items: center;
      padding: 8px 14px;
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-top: none;
      border-radius: 0 0 8px 8px;
      font-size: 0.8rem;
      color: #64748b;
    }

    [data-theme="dark"] .target-participants-scroll-box {
      background: var(--bg-card, #0F1B2E) !important;
      border-color: var(--border, #1E2D45) !important;
    }

    [data-theme="dark"] .target-participants-scroll-box::-webkit-scrollbar-thumb {
      background: #334155;
    }

    [data-theme="dark"] .target-participants-scroll-box::-webkit-scrollbar-track {
      background: #0B1524;
    }

    [data-theme="dark"] .target-participants-scroll-box table {
      background: var(--bg-card, #0F1B2E) !important;
    }

    [data-theme="dark"] .target-participants-scroll-box table th {
      background: var(--bg-card-elevated, #15243C) !important;
      color: var(--text-secondary, #CBD5E1) !important;
      border-bottom-color: var(--border, #1E2D45) !important;
    }

    [data-theme="dark"] .target-participants-scroll-box table td {
      background: var(--bg-card, #0F1B2E) !important;
      border-bottom-color: var(--border, #1E2D45) !important;
    }

    [data-theme="dark"] .target-participants-footer {
      background: var(--bg-card-elevated, #15243C) !important;
      border-color: var(--border, #1E2D45) !important;
      color: var(--text-muted, #94A3B8) !important;
    }

    [data-theme="dark"] .part-num-badge {
      background: #1E2D45 !important;
      color: #94A3B8 !important;
    }

    [data-theme="dark"] .total-participants-badge {
      background: var(--bg-card-elevated, #15243C) !important;
      border-color: var(--border, #1E2D45) !important;
      color: var(--text-main, #F8FAFC) !important;
    }

    /* Activity Evaluation and KPI Measurement Styles */
    .kpi-component-card {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 8px;
      padding: 20px;
      transition: box-shadow 0.2s ease;
    }

    .kpi-component-card .dynamic-table {
      background: #ffffff !important;
      border: 1px solid #e2e8f0 !important;
      border-radius: 8px !important;
      overflow-x: auto;
    }

    .kpi-component-card .dynamic-table table {
      width: 100%;
      border-collapse: collapse;
      background: #ffffff !important;
      margin: 0;
    }

    .kpi-component-card .dynamic-table table th {
      background: #f8fafc !important;
      color: #475569 !important;
      border-bottom: 1px solid #e2e8f0 !important;
      font-size: 0.8rem !important;
      font-weight: 600 !important;
      padding: 10px 12px !important;
      text-transform: none !important;
    }

    .kpi-component-card .dynamic-table table td {
      background: #ffffff !important;
      border-bottom: 1px solid #f1f5f9 !important;
      padding: 8px 12px !important;
      vertical-align: middle;
    }

    .kpi-legend-card {
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 8px;
      padding: 16px;
    }

    [data-theme="dark"] .kpi-component-card {
      background: var(--bg-card, #0F1B2E) !important;
      border-color: var(--border, #1E2D45) !important;
    }

    [data-theme="dark"] .kpi-component-card h3 {
      color: var(--text-main, #F8FAFC) !important;
    }

    [data-theme="dark"] .kpi-component-card .dynamic-table {
      background: var(--bg-card, #0F1B2E) !important;
      border-color: var(--border, #1E2D45) !important;
    }

    [data-theme="dark"] .kpi-component-card .dynamic-table table {
      background: var(--bg-card, #0F1B2E) !important;
    }

    [data-theme="dark"] .kpi-component-card .dynamic-table table th {
      background: var(--bg-card-elevated, #15243C) !important;
      color: var(--text-secondary, #CBD5E1) !important;
      border-bottom-color: var(--border, #1E2D45) !important;
    }

    [data-theme="dark"] .kpi-component-card .dynamic-table table td {
      background: var(--bg-card, #0F1B2E) !important;
      border-bottom-color: var(--border, #1E2D45) !important;
      color: var(--text-main, #F8FAFC) !important;
    }

    [data-theme="dark"] .kpi-legend-card {
      background: var(--bg-card-elevated, #15243C) !important;
      border-color: var(--border, #1E2D45) !important;
    }

    [data-theme="dark"] .kpi-legend-card div {
      color: var(--text-main, #F8FAFC) !important;
    }

    /* Evaluation Tool styles */
    .eval-question-row {
      display: grid;
      grid-template-areas:
        "qtext qtext"
        "qtype qcat"
        "qdel qdel";
      grid-template-columns: 130px 1fr;
      gap: 10px;
      align-items: center;
      background: var(--bg-card, #ffffff);
      padding: 12px;
      border: 1px solid var(--border, #dee2e6);
      border-radius: var(--radius-sm, 8px);
      transition: all 0.2s ease;
    }

    .eval-question-row:hover {
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.05);
      border-color: var(--sti-blue);
    }

    .eval-question-row .eval-question-text {
      grid-area: qtext;
      width: 100%;
    }

    .eval-question-row .eval-question-type {
      grid-area: qtype;
      width: 100%;
      min-width: 110px;
    }

    .eval-question-row .eval-question-category {
      grid-area: qcat;
      width: 100%;
      min-width: 140px;
    }

    .eval-question-row .form-control:focus {
      border-color: var(--sti-blue) !important;
      box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.15) !important;
    }

    .eval-question-row .form-control.is-invalid {
      border-color: #dc3545 !important;
      box-shadow: 0 0 0 3px rgba(220, 53, 69, 0.15) !important;
    }

    .eval-question-row .eval-question-delete {
      grid-area: qdel;
      display: flex;
      justify-content: flex-end;
      width: 100%;
    }

    .eval-delete-btn {
      color: #dc3545;
      background: none;
      border: 1px solid #ffcccc;
      font-size: 0.85rem;
      cursor: pointer;
      padding: 6px 12px;
      border-radius: 6px;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      transition: background-color 0.2s, border-color 0.2s;
    }

    .eval-delete-btn:hover {
      background-color: #ffe8e8;
      border-color: #ffb3b3;
    }

    [data-theme="dark"] .eval-delete-btn {
      background: rgba(220, 38, 38, 0.1);
      border-color: rgba(220, 38, 38, 0.3);
      color: #f87171;
    }

    [data-theme="dark"] .eval-delete-btn:hover {
      background-color: rgba(220, 38, 38, 0.2);
      border-color: #f87171;
    }

    .eval-delete-btn .delete-icon {
      font-size: 1rem;
    }

    .eval-delete-btn .delete-text {
      display: inline;
    }

    .proposal-layout-grid {
      display: block;
      width: 100%;
    }

    @media (min-width: 992px) {
      .eval-question-row {
        grid-template-areas: "qtext qtype qcat qdel";
        grid-template-columns: 1fr 140px 240px auto;
      }

      .eval-question-row .eval-question-delete {
        width: auto;
      }

      .eval-delete-btn .delete-text {
        display: none;
      }
    }

    @media (max-width: 991px) {
      .eval-question-row {
        grid-template-areas:
          "qtext qtext"
          "qtype qcat"
          "qdel qdel";
        grid-template-columns: 1fr 1fr;
      }
    }

    @media (max-width: 1200px) {
      .proposal-layout-grid {
        width: 100%;
      }
    }

    @media (max-width: 768px) {

      .form-grid,
      .form-grid.three {
        grid-template-columns: 1fr !important;
        gap: 12px !important;
      }

      .col-span-2,
      .col-span-3 {
        grid-column: span 1 !important;
      }

      .wizard-steps {
        display: grid !important;
        grid-template-columns: repeat(4, 1fr) !important;
        gap: 0 !important;
        padding: 0 !important;
        width: 100% !important;
        max-width: 100% !important;
        min-width: 0 !important;
        overflow: hidden !important;
        border-radius: var(--radius, 12px) !important;
        border: 1px solid var(--border) !important;
        background: var(--bg-card) !important;
        box-sizing: border-box !important;
        scrollbar-width: none !important;
      }

      .wizard-steps::-webkit-scrollbar {
        display: none !important;
      }

      .wizard-step {
        flex: none !important;
        width: 100% !important;
        min-width: 0 !important;
        max-width: 100% !important;
        padding: 8px 2px !important;
        font-size: 0.62rem !important;
        line-height: 1.15 !important;
        text-align: center !important;
        display: flex !important;
        flex-direction: column !important;
        align-items: center !important;
        justify-content: center !important;
        gap: 3px !important;
        white-space: normal !important;
        word-break: normal !important;
        border-right: 1px solid var(--border) !important;
        border-bottom: 1px solid var(--border) !important;
        box-sizing: border-box !important;
        border-radius: 0 !important;
      }

      .wizard-step:nth-child(4n) {
        border-right: none !important;
      }

      .wizard-step:nth-child(n+5) {
        border-bottom: none !important;
      }

      .wizard-step:nth-child(1) {
        border-top-left-radius: calc(var(--radius, 12px) - 1px) !important;
      }

      .wizard-step:nth-child(4) {
        border-top-right-radius: calc(var(--radius, 12px) - 1px) !important;
      }

      .wizard-step:nth-child(5) {
        border-bottom-left-radius: calc(var(--radius, 12px) - 1px) !important;
      }

      .wizard-step:nth-child(8) {
        border-bottom-right-radius: calc(var(--radius, 12px) - 1px) !important;
      }

      .wizard-step .step-num {
        width: 20px !important;
        height: 20px !important;
        font-size: 0.65rem !important;
        margin-bottom: 1px !important;
      }

      .proposal-layout-grid {
        grid-template-columns: 1fr !important;
      }
    }

    @media (max-width: 640px) {
      .nav-btns {
        flex-direction: column-reverse !important;
        gap: 10px !important;
      }

      .nav-btns>div,
      .nav-btns>div:last-child {
        width: 100% !important;
        display: flex !important;
        flex-direction: column !important;
        gap: 8px !important;
      }

      .nav-btns button,
      .nav-btns a.btn {
        width: 100% !important;
        text-align: center !important;
        justify-content: center !important;
        padding: 10px 16px !important;
      }

      #addCollaboratorForm {
        grid-template-columns: 1fr !important;
      }

      #addCollaboratorForm button {
        width: 100% !important;
      }
    }

    @media (max-width: 480px) {
      .topbar .page-title {
        font-size: 0.90rem;
      }

      .card-header {
        flex-direction: column !important;
        align-items: flex-start !important;
        gap: 8px !important;
      }

      .card-header .btn {
        width: 100% !important;
      }
    }

    @media (max-width: 360px) {
      .wizard-step {
        min-width: 58px !important;
        padding: 6px 2px !important;
        font-size: 0.6rem !important;
      }

      .wizard-step .step-num {
        width: 20px !important;
        height: 20px !important;
      }
    }

    .kpi-pagination-wrap,
    .kpi-mobile-lbl,
    .kpi-cell-num {
      display: none;
    }

    /* Mobile Responsive Refinements */
    @media (max-width: 767.98px) {
      #target-participants-scroll-box {
        overflow: visible !important;
        border: none !important;
        background: transparent !important;
        max-width: 100% !important;
        width: 100% !important;
        box-sizing: border-box !important;
      }

      #target-participants-scroll-box table {
        display: block !important;
        width: 100% !important;
        min-width: 0 !important;
        max-width: 100% !important;
        border: none !important;
      }

      #target-participants-scroll-box thead {
        display: none !important;
      }

      #target-participants-scroll-box tbody {
        display: flex !important;
        flex-direction: column !important;
        gap: 12px !important;
        width: 100% !important;
      }

      #target-participants-scroll-box tr.participant-row {
        display: grid !important;
        grid-template-columns: 28px 1fr 75px 32px !important;
        grid-template-areas:
          "num sec cnt del"
          "tch tch tch tch" !important;
        gap: 8px !important;
        align-items: center !important;
        padding: 12px !important;
        background: var(--bg-card, #ffffff) !important;
        border: 1px solid var(--border, #cbd5e1) !important;
        border-radius: 8px !important;
        box-sizing: border-box !important;
        width: 100% !important;
      }

      #target-participants-scroll-box td {
        display: block !important;
        padding: 0 !important;
        border: none !important;
        background: transparent !important;
      }

      #target-participants-scroll-box td.part-row-num {
        grid-area: num !important;
      }

      #target-participants-scroll-box td:nth-child(2) {
        grid-area: sec !important;
      }

      #target-participants-scroll-box td:nth-child(3) {
        grid-area: cnt !important;
        width: auto !important;
      }

      #target-participants-scroll-box td:nth-child(4) {
        grid-area: tch !important;
        min-width: 0 !important;
        width: 100% !important;
      }

      #target-participants-scroll-box td:nth-child(5) {
        grid-area: del !important;
        text-align: right !important;
        width: auto !important;
      }

      [data-theme="dark"] #target-participants-scroll-box tr.participant-row {
        background: var(--bg-card, #0F1B2E) !important;
        border-color: var(--border, #1E2D45) !important;
      }

      .target-participants-footer {
        border-radius: 8px !important;
        border: 1px solid var(--border, #cbd5e1) !important;
        margin-top: 4px !important;
      }

      /* Materials Table Universal Mobile Responsiveness (Zero Sideways Scroll) */
      .materials-table,
      .dynamic-table:has(#materials-body) {
        overflow: visible !important;
        overflow-x: hidden !important;
        border: none !important;
        background: transparent !important;
        max-width: 100% !important;
        width: 100% !important;
        box-sizing: border-box !important;
      }

      .materials-table table,
      .dynamic-table:has(#materials-body) table {
        display: block !important;
        width: 100% !important;
        min-width: 0 !important;
        max-width: 100% !important;
        border: none !important;
      }

      .materials-table thead,
      .dynamic-table:has(#materials-body) thead {
        display: none !important;
      }

      #materials-body {
        display: flex !important;
        flex-direction: column !important;
        gap: 12px !important;
        width: 100% !important;
      }

      #materials-body tr {
        display: grid !important;
        grid-template-columns: repeat(12, 1fr) !important;
        gap: 10px 8px !important;
        padding: 14px !important;
        background: var(--bg-card, #ffffff) !important;
        border: 1px solid var(--border, #cbd5e1) !important;
        border-radius: 10px !important;
        box-sizing: border-box !important;
        width: 100% !important;
        position: relative !important;
        box-shadow: 0 1px 4px rgba(0, 0, 0, 0.03) !important;
      }

      #materials-body td {
        display: block !important;
        padding: 0 !important;
        border: none !important;
        background: transparent !important;
      }

      #materials-body td input,
      #materials-body td select {
        width: 100% !important;
        box-sizing: border-box !important;
      }

      /* Item 1: Item Name (spans columns 1-10 on row 1) */
      #materials-body td:nth-child(1) {
        grid-column: 1 / 11 !important;
        grid-row: 1 !important;
      }

      #materials-body td:nth-child(1)::before {
        content: "Item Name *" !important;
        font-size: 0.72rem !important;
        font-weight: 600 !important;
        color: var(--text-muted, #64748b) !important;
        display: block !important;
        margin-bottom: 3px !important;
      }

      /* Item 8: Remove button (sits on columns 11-12 next to Item Name) */
      #materials-body td:nth-child(8) {
        grid-column: 11 / 13 !important;
        grid-row: 1 !important;
        display: flex !important;
        justify-content: flex-end !important;
        align-items: flex-end !important;
      }

      #materials-body td:nth-child(8) button {
        width: 36px !important;
        height: 36px !important;
        padding: 0 !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
      }

      /* Item 2: Description (full width on row 2) */
      #materials-body td:nth-child(2) {
        grid-column: 1 / 13 !important;
        grid-row: 2 !important;
      }

      #materials-body td:nth-child(2)::before {
        content: "Description / Type" !important;
        font-size: 0.72rem !important;
        font-weight: 600 !important;
        color: var(--text-muted, #64748b) !important;
        display: block !important;
        margin-bottom: 3px !important;
      }

      /* Item 4: Provider / Supplier (spans columns 1-8 ~67% on row 3) */
      #materials-body td:nth-child(4) {
        grid-column: 1 / 9 !important;
        grid-row: 3 !important;
      }

      #materials-body td:nth-child(4)::before {
        content: "Provider / Supplier *" !important;
        font-size: 0.72rem !important;
        font-weight: 600 !important;
        color: var(--text-muted, #64748b) !important;
        display: block !important;
        margin-bottom: 3px !important;
      }

      /* Item 3: Quantity (spans columns 9-12 ~33% on row 3 - spacious!) */
      #materials-body td:nth-child(3) {
        grid-column: 9 / 13 !important;
        grid-row: 3 !important;
      }

      #materials-body td:nth-child(3)::before {
        content: "Qty *" !important;
        font-size: 0.72rem !important;
        font-weight: 600 !important;
        color: var(--text-muted, #64748b) !important;
        display: block !important;
        margin-bottom: 3px !important;
        white-space: nowrap !important;
      }

      /* Item 5: Billing Unit (full width on row 4 - prevents "Fixed / Per Ite" clipping) */
      #materials-body td:nth-child(5) {
        grid-column: 1 / 13 !important;
        grid-row: 4 !important;
      }

      #materials-body td:nth-child(5)::before {
        content: "Billing Unit" !important;
        font-size: 0.72rem !important;
        font-weight: 600 !important;
        color: var(--text-muted, #64748b) !important;
        display: block !important;
        margin-bottom: 3px !important;
      }

      /* Item 6: Rate (spans columns 1-6 ~50% on row 5) */
      #materials-body td:nth-child(6) {
        grid-column: 1 / 7 !important;
        grid-row: 5 !important;
      }

      #materials-body td:nth-child(6)::before {
        content: "Rate (₱)" !important;
        font-size: 0.72rem !important;
        font-weight: 600 !important;
        color: var(--text-muted, #64748b) !important;
        display: block !important;
        margin-bottom: 3px !important;
        white-space: nowrap !important;
      }

      /* Item 7: Est. Cost (spans columns 7-12 ~50% on row 5 - spacious & single-line label!) */
      #materials-body td:nth-child(7) {
        grid-column: 7 / 13 !important;
        grid-row: 5 !important;
      }

      #materials-body td:nth-child(7)::before {
        content: "Est. Cost (₱)" !important;
        font-size: 0.72rem !important;
        font-weight: 600 !important;
        color: var(--text-muted, #64748b) !important;
        display: block !important;
        margin-bottom: 3px !important;
        white-space: nowrap !important;
      }

      [data-theme="dark"] #materials-body tr {
        background: var(--bg-card, #0F1B2E) !important;
        border-color: var(--border, #1E2D45) !important;
      }

      .materials-total-row {
        justify-content: space-between !important;
        padding: 10px 14px !important;
        background: var(--bg-card, #ffffff) !important;
        border: 1px solid var(--border, #cbd5e1) !important;
        border-radius: 8px !important;
        width: 100% !important;
        box-sizing: border-box !important;
      }

      [data-theme="dark"] .materials-total-row {
        background: var(--bg-card, #0F1B2E) !important;
        border-color: var(--border, #1E2D45) !important;
      }

      .target-participants-panel .card-header {
        flex-direction: column !important;
        align-items: stretch !important;
        gap: 10px !important;
      }

      .target-participants-controls {
        flex-direction: column !important;
        align-items: stretch !important;
        width: 100% !important;
        gap: 8px !important;
      }

      .target-participants-controls button,
      .target-participants-controls .total-participants-badge {
        width: 100% !important;
        justify-content: center !important;
        box-sizing: border-box !important;
      }

      .ai-guidance-toolbar {
        flex-direction: column !important;
        align-items: stretch !important;
        gap: 10px !important;
      }

      .ai-guidance-toolbar button {
        width: 100% !important;
        justify-content: center !important;
      }

      /* AI Proposal Guidance Modal Universal Mobile Card Responsiveness */
      #aiProposalGuidanceModal #aiRightPanelActions {
        display: flex !important;
        width: 100% !important;
        justify-content: stretch !important;
        gap: 6px !important;
        margin-top: 8px !important;
      }

      #aiProposalGuidanceModal #aiRightPanelActions button {
        flex: 1 1 auto !important;
        text-align: center !important;
        justify-content: center !important;
        padding: 6px 8px !important;
        font-size: 0.72rem !important;
      }

      #aiProposalGuidanceModal .form-control {
        width: 100% !important;
        box-sizing: border-box !important;
        min-width: 0 !important;
      }

      /* Materials Preview Mobile Cards */
      #aiProposalGuidanceModal #ai_preview_table_materials thead {
        display: none !important;
      }

      #aiProposalGuidanceModal #ai_preview_table_materials,
      #aiProposalGuidanceModal #ai_preview_table_materials tbody {
        display: flex !important;
        flex-direction: column !important;
        gap: 10px !important;
        width: 100% !important;
      }

      #aiProposalGuidanceModal #ai_preview_table_materials tbody tr {
        display: grid !important;
        grid-template-columns: repeat(12, 1fr) !important;
        gap: 6px 8px !important;
        padding: 10px 12px !important;
        background: var(--aig-bg-subtle, #f8fafc) !important;
        border: 1px solid var(--aig-border, #e2e8f0) !important;
        border-radius: 8px !important;
        box-sizing: border-box !important;
        width: 100% !important;
      }

      [data-theme="dark"] #aiProposalGuidanceModal #ai_preview_table_materials tbody tr {
        background: var(--aig-card-bg, #15243C) !important;
        border-color: var(--aig-border, #1E2D45) !important;
      }

      #aiProposalGuidanceModal #ai_preview_table_materials td {
        display: block !important;
        padding: 0 !important;
        border: none !important;
        min-width: 0 !important;
        width: auto !important;
        background: transparent !important;
      }

      #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(1) {
        grid-column: 1 / 9 !important;
        grid-row: 1 !important;
        font-size: 0.85rem !important;
        font-weight: 700 !important;
        color: var(--aig-text-main) !important;
        line-height: 1.3 !important;
      }

      #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(7) {
        grid-column: 9 / 13 !important;
        grid-row: 1 !important;
        text-align: right !important;
        font-size: 0.85rem !important;
        font-weight: 700 !important;
        color: #0284C7 !important;
      }

      #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(2) {
        grid-column: 1 / 13 !important;
        grid-row: 2 !important;
        font-size: 0.76rem !important;
        color: var(--aig-text-muted) !important;
        line-height: 1.35 !important;
      }

      #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(4) {
        grid-column: 1 / 8 !important;
        grid-row: 3 !important;
        display: flex !important;
        align-items: center !important;
      }

      #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(3) {
        grid-column: 8 / 13 !important;
        grid-row: 3 !important;
        text-align: right !important;
        font-size: 0.78rem !important;
        font-weight: 600 !important;
        display: flex !important;
        justify-content: flex-end !important;
        align-items: center !important;
        gap: 4px !important;
      }

      #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(3)::before {
        content: "Qty: " !important;
        font-size: 0.72rem !important;
        color: var(--aig-text-muted) !important;
        font-weight: 500 !important;
      }

      #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(5) {
        grid-column: 1 / 7 !important;
        grid-row: 4 !important;
        font-size: 0.74rem !important;
        color: var(--aig-text-muted) !important;
        display: flex !important;
        align-items: center !important;
        gap: 4px !important;
      }

      #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(5)::before {
        content: "Unit: " !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
      }

      #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(6) {
        grid-column: 7 / 13 !important;
        grid-row: 4 !important;
        text-align: right !important;
        font-size: 0.74rem !important;
        color: var(--aig-text-muted) !important;
        display: flex !important;
        justify-content: flex-end !important;
        align-items: center !important;
        gap: 4px !important;
      }

      #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(6)::before {
        content: "Rate: " !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
      }

      /* Schedule Edit Mobile Cards */
      #aiProposalGuidanceModal #edit_table_schedule thead {
        display: none !important;
      }

      #aiProposalGuidanceModal #edit_table_schedule,
      #aiProposalGuidanceModal #edit_table_schedule tbody {
        display: flex !important;
        flex-direction: column !important;
        gap: 10px !important;
        width: 100% !important;
      }

      #aiProposalGuidanceModal #edit_table_schedule tr.edit-schedule-row {
        display: grid !important;
        grid-template-columns: repeat(12, 1fr) !important;
        gap: 8px !important;
        padding: 12px !important;
        background: var(--aig-bg-subtle, #f8fafc) !important;
        border: 1px solid var(--aig-border, #e2e8f0) !important;
        border-radius: 8px !important;
        width: 100% !important;
        box-sizing: border-box !important;
      }

      [data-theme="dark"] #aiProposalGuidanceModal #edit_table_schedule tr.edit-schedule-row {
        background: var(--aig-card-bg, #15243C) !important;
        border-color: var(--aig-border, #1E2D45) !important;
      }

      #aiProposalGuidanceModal #edit_table_schedule td {
        display: block !important;
        padding: 0 !important;
        border: none !important;
        min-width: 0 !important;
        width: auto !important;
        background: transparent !important;
      }

      #aiProposalGuidanceModal #edit_table_schedule td:nth-child(1) {
        grid-column: 1 / 10 !important;
        grid-row: 1 !important;
      }

      #aiProposalGuidanceModal #edit_table_schedule td:nth-child(1)::before {
        content: "Time" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_schedule td:nth-child(5) {
        grid-column: 10 / 13 !important;
        grid-row: 1 !important;
        display: flex !important;
        justify-content: flex-end !important;
        align-items: flex-end !important;
      }

      #aiProposalGuidanceModal #edit_table_schedule td:nth-child(5) button {
        width: 32px !important;
        height: 32px !important;
        padding: 0 !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
      }

      #aiProposalGuidanceModal #edit_table_schedule td:nth-child(2) {
        grid-column: 1 / 13 !important;
        grid-row: 2 !important;
      }

      #aiProposalGuidanceModal #edit_table_schedule td:nth-child(2)::before {
        content: "Program Segment *" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_schedule td:nth-child(3) {
        grid-column: 1 / 13 !important;
        grid-row: 3 !important;
      }

      #aiProposalGuidanceModal #edit_table_schedule td:nth-child(3)::before {
        content: "Description" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_schedule td:nth-child(4) {
        grid-column: 1 / 13 !important;
        grid-row: 4 !important;
      }

      #aiProposalGuidanceModal #edit_table_schedule td:nth-child(4)::before {
        content: "In-Charge (PIC)" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      /* Materials Edit Mobile Cards */
      #aiProposalGuidanceModal #edit_table_materials thead {
        display: none !important;
      }

      #aiProposalGuidanceModal #edit_table_materials,
      #aiProposalGuidanceModal #edit_table_materials tbody {
        display: flex !important;
        flex-direction: column !important;
        gap: 10px !important;
        width: 100% !important;
      }

      #aiProposalGuidanceModal #edit_table_materials tr.edit-mat-row {
        display: grid !important;
        grid-template-columns: repeat(12, 1fr) !important;
        gap: 8px !important;
        padding: 12px !important;
        background: var(--aig-bg-subtle, #f8fafc) !important;
        border: 1px solid var(--aig-border, #e2e8f0) !important;
        border-radius: 8px !important;
        width: 100% !important;
        box-sizing: border-box !important;
      }

      [data-theme="dark"] #aiProposalGuidanceModal #edit_table_materials tr.edit-mat-row {
        background: var(--aig-card-bg, #15243C) !important;
        border-color: var(--aig-border, #1E2D45) !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td {
        display: block !important;
        padding: 0 !important;
        border: none !important;
        min-width: 0 !important;
        width: auto !important;
        background: transparent !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(1) {
        grid-column: 1 / 10 !important;
        grid-row: 1 !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(1)::before {
        content: "Item Name *" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(8) {
        grid-column: 10 / 13 !important;
        grid-row: 1 !important;
        display: flex !important;
        justify-content: flex-end !important;
        align-items: flex-end !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(8) button {
        width: 32px !important;
        height: 32px !important;
        padding: 0 !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(2) {
        grid-column: 1 / 13 !important;
        grid-row: 2 !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(2)::before {
        content: "Description" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(4) {
        grid-column: 1 / 9 !important;
        grid-row: 3 !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(4)::before {
        content: "Provider / Supplier *" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(3) {
        grid-column: 9 / 13 !important;
        grid-row: 3 !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(3)::before {
        content: "Qty *" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(5) {
        grid-column: 1 / 13 !important;
        grid-row: 4 !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(5)::before {
        content: "Billing Unit" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(6) {
        grid-column: 1 / 7 !important;
        grid-row: 5 !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(6)::before {
        content: "Rate (₱)" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(7) {
        grid-column: 7 / 13 !important;
        grid-row: 5 !important;
      }

      #aiProposalGuidanceModal #edit_table_materials td:nth-child(7)::before {
        content: "Est. Cost (₱)" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      /* People Edit Mobile Cards */
      #aiProposalGuidanceModal #edit_table_people thead {
        display: none !important;
      }

      #aiProposalGuidanceModal #edit_table_people,
      #aiProposalGuidanceModal #edit_table_people tbody {
        display: flex !important;
        flex-direction: column !important;
        gap: 10px !important;
        width: 100% !important;
      }

      #aiProposalGuidanceModal #edit_table_people tr.edit-people-row {
        display: grid !important;
        grid-template-columns: repeat(12, 1fr) !important;
        gap: 8px !important;
        padding: 12px !important;
        background: var(--aig-bg-subtle, #f8fafc) !important;
        border: 1px solid var(--aig-border, #e2e8f0) !important;
        border-radius: 8px !important;
        width: 100% !important;
        box-sizing: border-box !important;
      }

      [data-theme="dark"] #aiProposalGuidanceModal #edit_table_people tr.edit-people-row {
        background: var(--aig-card-bg, #15243C) !important;
        border-color: var(--aig-border, #1E2D45) !important;
      }

      #aiProposalGuidanceModal #edit_table_people td {
        display: block !important;
        padding: 0 !important;
        border: none !important;
        min-width: 0 !important;
        width: auto !important;
        background: transparent !important;
      }

      #aiProposalGuidanceModal #edit_table_people td:nth-child(1) {
        grid-column: 1 / 10 !important;
        grid-row: 1 !important;
      }

      #aiProposalGuidanceModal #edit_table_people td:nth-child(1)::before {
        content: "Role *" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_people td:nth-child(4) {
        grid-column: 10 / 13 !important;
        grid-row: 1 !important;
        display: flex !important;
        justify-content: flex-end !important;
        align-items: flex-end !important;
      }

      #aiProposalGuidanceModal #edit_table_people td:nth-child(4) button {
        width: 32px !important;
        height: 32px !important;
        padding: 0 !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
      }

      #aiProposalGuidanceModal #edit_table_people td:nth-child(2) {
        grid-column: 1 / 8 !important;
        grid-row: 2 !important;
      }

      #aiProposalGuidanceModal #edit_table_people td:nth-child(2)::before {
        content: "Assigned Person *" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_people td:nth-child(3) {
        grid-column: 8 / 13 !important;
        grid-row: 2 !important;
      }

      #aiProposalGuidanceModal #edit_table_people td:nth-child(3)::before {
        content: "Type" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      /* Faculty Tasks Edit Mobile Cards */
      #aiProposalGuidanceModal #edit_table_faculty_tasks thead {
        display: none !important;
      }

      #aiProposalGuidanceModal #edit_table_faculty_tasks,
      #aiProposalGuidanceModal #edit_table_faculty_tasks tbody {
        display: flex !important;
        flex-direction: column !important;
        gap: 10px !important;
        width: 100% !important;
      }

      #aiProposalGuidanceModal #edit_table_faculty_tasks tr.edit-ft-row {
        display: grid !important;
        grid-template-columns: repeat(12, 1fr) !important;
        gap: 8px !important;
        padding: 12px !important;
        background: var(--aig-bg-subtle, #f8fafc) !important;
        border: 1px solid var(--aig-border, #e2e8f0) !important;
        border-radius: 8px !important;
        width: 100% !important;
        box-sizing: border-box !important;
      }

      [data-theme="dark"] #aiProposalGuidanceModal #edit_table_faculty_tasks tr.edit-ft-row {
        background: var(--aig-card-bg, #15243C) !important;
        border-color: var(--aig-border, #1E2D45) !important;
      }

      #aiProposalGuidanceModal #edit_table_faculty_tasks td {
        display: block !important;
        padding: 0 !important;
        border: none !important;
        min-width: 0 !important;
        width: auto !important;
        background: transparent !important;
      }

      #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(1) {
        grid-column: 1 / 10 !important;
        grid-row: 1 !important;
      }

      #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(1)::before {
        content: "Specific Task *" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(5) {
        grid-column: 10 / 13 !important;
        grid-row: 1 !important;
        display: flex !important;
        justify-content: flex-end !important;
        align-items: flex-end !important;
      }

      #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(5) button {
        width: 32px !important;
        height: 32px !important;
        padding: 0 !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
      }

      #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(2) {
        grid-column: 1 / 13 !important;
        grid-row: 2 !important;
      }

      #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(2)::before {
        content: "Contribution / Deliverable" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(3) {
        grid-column: 1 / 7 !important;
        grid-row: 3 !important;
      }

      #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(3)::before {
        content: "Faculty Role" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(4) {
        grid-column: 7 / 13 !important;
        grid-row: 3 !important;
      }

      #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(4)::before {
        content: "Due Date" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      /* Evaluation KPI Edit Mobile Cards */
      #aiProposalGuidanceModal #edit_table_evaluation_kpi thead {
        display: none !important;
      }

      #aiProposalGuidanceModal #edit_table_evaluation_kpi,
      #aiProposalGuidanceModal #edit_table_evaluation_kpi tbody {
        display: flex !important;
        flex-direction: column !important;
        gap: 10px !important;
        width: 100% !important;
      }

      #aiProposalGuidanceModal #edit_table_evaluation_kpi tr.edit-kpi-row {
        display: grid !important;
        grid-template-columns: repeat(12, 1fr) !important;
        gap: 8px !important;
        padding: 12px !important;
        background: var(--aig-bg-subtle, #f8fafc) !important;
        border: 1px solid var(--aig-border, #e2e8f0) !important;
        border-radius: 8px !important;
        width: 100% !important;
        box-sizing: border-box !important;
      }

      [data-theme="dark"] #aiProposalGuidanceModal #edit_table_evaluation_kpi tr.edit-kpi-row {
        background: var(--aig-card-bg, #15243C) !important;
        border-color: var(--aig-border, #1E2D45) !important;
      }

      #aiProposalGuidanceModal #edit_table_evaluation_kpi td {
        display: block !important;
        padding: 0 !important;
        border: none !important;
        min-width: 0 !important;
        width: auto !important;
        background: transparent !important;
      }

      #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(1) {
        grid-column: 1 / 10 !important;
        grid-row: 1 !important;
      }

      #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(1)::before {
        content: "Evaluation Indicator *" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(4) {
        grid-column: 10 / 13 !important;
        grid-row: 1 !important;
        display: flex !important;
        justify-content: flex-end !important;
        align-items: flex-end !important;
      }

      #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(4) button {
        width: 32px !important;
        height: 32px !important;
        padding: 0 !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
      }

      #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(2) {
        grid-column: 1 / 13 !important;
        grid-row: 2 !important;
      }

      #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(2)::before {
        content: "Measurable Target *" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(3) {
        grid-column: 1 / 13 !important;
        grid-row: 3 !important;
      }

      #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(3)::before {
        content: "Evaluation Method" !important;
        font-size: 0.70rem !important;
        font-weight: 600 !important;
        color: var(--aig-text-muted) !important;
        display: block !important;
        margin-bottom: 2px !important;
      }

      /* People & Manpower Universal Mobile Card Responsiveness (Zero Sideways Scroll) */
      .manpower-table,
      .dynamic-table:has(#manpower-body) {
        overflow: visible !important;
        overflow-x: hidden !important;
        border: none !important;
        background: transparent !important;
        max-width: 100% !important;
        width: 100% !important;
        box-sizing: border-box !important;
      }

      .manpower-table table,
      .dynamic-table:has(#manpower-body) table {
        display: block !important;
        width: 100% !important;
        min-width: 0 !important;
        max-width: 100% !important;
        border: none !important;
      }

      .manpower-table thead,
      .dynamic-table:has(#manpower-body) thead {
        display: none !important;
      }

      #manpower-body {
        display: flex !important;
        flex-direction: column !important;
        gap: 12px !important;
        width: 100% !important;
      }

      #manpower-body tr {
        display: grid !important;
        grid-template-columns: repeat(12, 1fr) !important;
        gap: 10px 8px !important;
        padding: 14px !important;
        background: var(--bg-card, #ffffff) !important;
        border: 1px solid var(--border, #cbd5e1) !important;
        border-radius: 10px !important;
        box-sizing: border-box !important;
        width: 100% !important;
        position: relative !important;
        box-shadow: 0 1px 4px rgba(0, 0, 0, 0.03) !important;
      }

      [data-theme="dark"] #manpower-body tr {
        background: var(--bg-card, #0F1B2E) !important;
        border-color: var(--border, #1E2D45) !important;
      }

      #manpower-body td {
        display: block !important;
        padding: 0 !important;
        border: none !important;
        background: transparent !important;
        min-width: 0 !important;
      }

      #manpower-body td input,
      #manpower-body td select {
        width: 100% !important;
        box-sizing: border-box !important;
        min-width: 0 !important;
      }

      /* Item 1: Role / Position (spans columns 1-10 on row 1) */
      #manpower-body td:nth-child(1) {
        grid-column: 1 / 11 !important;
        grid-row: 1 !important;
      }

      #manpower-body td:nth-child(1)::before {
        content: "Role / Position *" !important;
        font-size: 0.72rem !important;
        font-weight: 600 !important;
        color: var(--text-muted, #64748b) !important;
        display: block !important;
        margin-bottom: 3px !important;
      }

      /* Item 5: Remove button (sits on columns 11-12 next to Role) */
      #manpower-body td:nth-child(5) {
        grid-column: 11 / 13 !important;
        grid-row: 1 !important;
        display: flex !important;
        justify-content: flex-end !important;
        align-items: flex-end !important;
      }

      #manpower-body td:nth-child(5) button {
        width: 36px !important;
        height: 36px !important;
        padding: 0 !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
      }

      /* Item 2: Person in Charge (full width on row 2) */
      #manpower-body td:nth-child(2) {
        grid-column: 1 / 13 !important;
        grid-row: 2 !important;
      }

      #manpower-body td:nth-child(2)::before {
        content: "Person in Charge *" !important;
        font-size: 0.72rem !important;
        font-weight: 600 !important;
        color: var(--text-muted, #64748b) !important;
        display: block !important;
        margin-bottom: 3px !important;
      }

      /* Item 3: Type (spans columns 1-6 ~50% on row 3) */
      #manpower-body td:nth-child(3) {
        grid-column: 1 / 7 !important;
        grid-row: 3 !important;
      }

      #manpower-body td:nth-child(3)::before {
        content: "Type *" !important;
        font-size: 0.72rem !important;
        font-weight: 600 !important;
        color: var(--text-muted, #64748b) !important;
        display: block !important;
        margin-bottom: 3px !important;
      }

      /* Item 4: Members Supervised (spans columns 7-12 ~50% on row 3) */
      #manpower-body td:nth-child(4) {
        grid-column: 7 / 13 !important;
        grid-row: 3 !important;
      }

      #manpower-body td:nth-child(4)::before {
        content: "Members Supervised *" !important;
        font-size: 0.72rem !important;
        font-weight: 600 !important;
        color: var(--text-muted, #64748b) !important;
        display: block !important;
        margin-bottom: 3px !important;
        white-space: nowrap !important;
      }

      /* Panel 5 Header & Controls Mobile Responsiveness */
      #panel-5 .card-header {
        flex-direction: column !important;
        align-items: stretch !important;
        gap: 10px !important;
      }

      #panel-5 .card-header>div,
      .manpower-header-controls {
        flex-direction: column !important;
        align-items: stretch !important;
        width: 100% !important;
        gap: 8px !important;
      }

      #panel-5 .card-header button,
      .manpower-header-controls button {
        width: 100% !important;
        justify-content: center !important;
        box-sizing: border-box !important;
      }

      .manpower-summary-wrap>div:first-child {
        flex-direction: column !important;
        align-items: stretch !important;
        gap: 8px !important;
      }

      .manpower-summary-wrap>div:first-child>div {
        width: 100% !important;
        box-sizing: border-box !important;
        text-align: center !important;
      }

      /* Manpower Summary Responsive Mobile Table (Clean Scrollable Layout with Sticky Role Column) */
      .manpower-summary-wrap .dynamic-table {
        overflow-x: auto !important;
        -webkit-overflow-scrolling: touch !important;
        width: 100% !important;
        max-width: 100% !important;
        border: 1px solid var(--border, #cbd5e1) !important;
        border-radius: 8px !important;
        background: var(--bg-card, #ffffff) !important;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04) !important;
        box-sizing: border-box !important;
        margin: 0 !important;
      }

      [data-theme="dark"] .manpower-summary-wrap .dynamic-table {
        background: var(--bg-card, #1E293B) !important;
        border-color: var(--border, #334155) !important;
      }

      /* Hide pagination controls in table mode */
      .mp-pagination-wrap {
        display: none !important;
      }

      #manpower-summary-table {
        display: table !important;
        width: 100% !important;
        min-width: 480px !important;
        table-layout: auto !important;
        border-collapse: separate !important;
        border-spacing: 0 !important;
        background: var(--bg-card, #ffffff) !important;
        margin: 0 !important;
      }

      [data-theme="dark"] #manpower-summary-table {
        background: var(--bg-card, #1E293B) !important;
      }

      #manpower-summary-table thead {
        display: table-header-group !important;
      }

      #manpower-summary-table thead tr {
        display: table-row !important;
        background: var(--bg-card-elevated, #f8fafc) !important;
        border-bottom: 1px solid var(--border, #cbd5e1) !important;
      }

      [data-theme="dark"] #manpower-summary-table thead tr {
        background: #1e293b !important;
        border-color: var(--border, #334155) !important;
      }

      #manpower-summary-table th {
        display: table-cell !important;
        padding: 10px 12px !important;
        font-size: 0.78rem !important;
        font-weight: 700 !important;
        text-transform: uppercase !important;
        letter-spacing: 0.4px !important;
        color: var(--text-muted, #64748b) !important;
        background: var(--bg-card-elevated, #f8fafc) !important;
        border-bottom: 1px solid var(--border, #cbd5e1) !important;
        white-space: nowrap !important;
        word-break: normal !important;
        text-align: center !important;
      }

      [data-theme="dark"] #manpower-summary-table th {
        background: #1e293b !important;
        color: #94a3b8 !important;
        border-color: var(--border, #334155) !important;
      }

      #manpower-summary-table th:first-child {
        text-align: left !important;
        position: sticky !important;
        left: 0 !important;
        z-index: 3 !important;
        background: var(--bg-card-elevated, #f8fafc) !important;
        box-shadow: 2px 0 5px rgba(0, 0, 0, 0.05) !important;
        min-width: 140px !important;
      }

      [data-theme="dark"] #manpower-summary-table th:first-child {
        background: #1e293b !important;
        box-shadow: 2px 0 5px rgba(0, 0, 0, 0.3) !important;
      }

      #manpower-summary-table tbody {
        display: table-row-group !important;
        background: var(--bg-card, #ffffff) !important;
      }

      [data-theme="dark"] #manpower-summary-table tbody {
        background: var(--bg-card, #1E293B) !important;
      }

      .mp-summary-row {
        display: table-row !important;
        background: var(--bg-card, #ffffff) !important;
      }

      [data-theme="dark"] .mp-summary-row {
        background: var(--bg-card, #1E293B) !important;
      }

      #manpower-summary-table td {
        display: table-cell !important;
        padding: 10px 12px !important;
        font-size: 0.84rem !important;
        color: var(--text-main, #1e293b) !important;
        white-space: nowrap !important;
        word-break: normal !important;
        border-bottom: 1px solid var(--border, #e2e8f0) !important;
        vertical-align: middle !important;
        text-align: center !important;
      }

      [data-theme="dark"] #manpower-summary-table td {
        color: #f1f5f9 !important;
        border-color: var(--border, #334155) !important;
      }

      .mp-cell-role {
        position: sticky !important;
        left: 0 !important;
        z-index: 2 !important;
        background: var(--bg-card, #ffffff) !important;
        box-shadow: 2px 0 5px rgba(0, 0, 0, 0.05) !important;
        text-align: left !important;
        font-weight: 600 !important;
        color: var(--text-main, #1e293b) !important;
        min-width: 140px !important;
      }

      [data-theme="dark"] .mp-cell-role {
        background: var(--bg-card, #1E293B) !important;
        color: #f1f5f9 !important;
        box-shadow: 2px 0 5px rgba(0, 0, 0, 0.3) !important;
      }

      .mp-cell-total {
        font-weight: 700 !important;
        color: var(--sti-blue, #0284c7) !important;
        text-align: center !important;
      }

      [data-theme="dark"] .mp-cell-total {
        color: #38bdf8 !important;
      }

      /* Remove before pseudo elements from cards */
      .mp-cell-fac::before,
      .mp-cell-staff::before,
      .mp-cell-students::before,
      .mp-cell-total::before,
      #mp-sum-faculty::before,
      #mp-sum-staff::before,
      #mp-sum-students::before,
      #mp-sum-total::before {
        content: none !important;
        display: none !important;
      }

      #manpower-summary-table tfoot {
        display: table-footer-group !important;
        background: var(--bg-card, #ffffff) !important;
      }

      [data-theme="dark"] #manpower-summary-table tfoot {
        background: var(--bg-card, #1E293B) !important;
      }

      #manpower-summary-foot tr {
        display: table-row !important;
        background: var(--bg-card, #ffffff) !important;
        border-top: 2px solid var(--border, #cbd5e1) !important;
      }

      [data-theme="dark"] #manpower-summary-foot tr {
        background: var(--bg-card, #1E293B) !important;
        border-color: var(--border, #334155) !important;
      }

      #manpower-summary-foot td {
        display: table-cell !important;
        padding: 10px 12px !important;
        font-size: 0.84rem !important;
        font-weight: 700 !important;
        color: var(--text-main, #1e293b) !important;
        white-space: nowrap !important;
        word-break: normal !important;
        border-top: 2px solid var(--border, #cbd5e1) !important;
        border-bottom: none !important;
        vertical-align: middle !important;
        text-align: center !important;
      }

      [data-theme="dark"] #manpower-summary-foot td {
        color: #f1f5f9 !important;
        border-color: var(--border, #334155) !important;
      }

      #manpower-summary-foot td:first-child {
        position: sticky !important;
        left: 0 !important;
        z-index: 2 !important;
        background: var(--bg-card, #ffffff) !important;
        box-shadow: 2px 0 5px rgba(0, 0, 0, 0.05) !important;
        text-align: left !important;
        font-weight: 700 !important;
        min-width: 140px !important;
      }

      [data-theme="dark"] #manpower-summary-foot td:first-child {
        background: var(--bg-card, #1E293B) !important;
        color: #f1f5f9 !important;
        box-shadow: 2px 0 5px rgba(0, 0, 0, 0.3) !important;
      }

      #mp-sum-total {
        font-weight: 800 !important;
        color: var(--sti-blue, #0284c7) !important;
      }

      [data-theme="dark"] #mp-sum-total {
        color: #38bdf8 !important;
      }

      .mp-summary-empty {
        display: table-row !important;
      }

      .mp-summary-empty td {
        display: table-cell !important;
        text-align: center !important;
        padding: 16px 12px !important;
        font-size: 0.84rem !important;
        color: var(--text-muted, #64748b) !important;
      }

      /* Key Performance Indicators Mobile Pagination & Card Layout */
      .kpi-pagination-wrap {
        display: flex !important;
        flex-direction: column !important;
        gap: 8px !important;
        width: 100% !important;
        max-width: 100% !important;
        box-sizing: border-box !important;
        margin-bottom: 12px !important;
      }

      .kpi-pag-row {
        display: flex !important;
        align-items: center !important;
        justify-content: space-between !important;
        gap: 8px !important;
        padding: 6px 12px !important;
        background: var(--bg-card, #ffffff) !important;
        border: 1px solid var(--border, #cbd5e1) !important;
        border-radius: 8px !important;
        box-sizing: border-box !important;
        width: 100% !important;
      }

      [data-theme="dark"] .kpi-pag-row {
        background: var(--bg-card, #1E293B) !important;
        border-color: var(--border, #334155) !important;
      }

      .kpi-pag-prev,
      .kpi-pag-next {
        padding: 6px 14px !important;
        font-size: 0.82rem !important;
        font-weight: 600 !important;
        border-radius: 6px !important;
        min-height: 34px !important;
        line-height: 1.2 !important;
        background: transparent !important;
        border: 1px solid var(--border, #cbd5e1) !important;
        color: var(--text-main, #1e293b) !important;
        cursor: pointer !important;
      }

      [data-theme="dark"] .kpi-pag-prev,
      [data-theme="dark"] .kpi-pag-next {
        border-color: var(--border, #334155) !important;
        color: #f1f5f9 !important;
      }

      .kpi-pag-prev:disabled,
      .kpi-pag-next:disabled {
        opacity: 0.45 !important;
        cursor: not-allowed !important;
      }

      .kpi-pag-indicator {
        font-size: 0.88rem !important;
        font-weight: 700 !important;
        color: var(--text-main, #1e293b) !important;
        text-align: center !important;
      }

      [data-theme="dark"] .kpi-pag-indicator {
        color: #f1f5f9 !important;
      }

      .kpi-pag-pills {
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
        flex-wrap: wrap !important;
        gap: 8px !important;
        width: 100% !important;
        box-sizing: border-box !important;
        padding: 2px 0 !important;
      }

      .kpi-pag-pills-label {
        font-size: 0.78rem !important;
        font-weight: 600 !important;
        color: var(--text-muted, #64748b) !important;
        margin-right: 2px !important;
      }

      [data-theme="dark"] .kpi-pag-pills-label {
        color: #94a3b8 !important;
      }

      .kpi-pag-dot {
        width: 30px !important;
        height: 30px !important;
        border-radius: 50% !important;
        border: 1px solid var(--border, #cbd5e1) !important;
        background: var(--bg-card, #ffffff) !important;
        color: var(--text-main, #475569) !important;
        font-size: 0.8rem !important;
        font-weight: 700 !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        cursor: pointer !important;
        transition: all 0.15s ease !important;
        padding: 0 !important;
      }

      .kpi-pag-dot.active {
        background: var(--sti-blue, #0284c7) !important;
        color: #ffffff !important;
        border-color: var(--sti-blue, #0284c7) !important;
        box-shadow: 0 1px 4px rgba(2, 132, 199, 0.4) !important;
      }

      [data-theme="dark"] .kpi-pag-dot {
        background: var(--bg-card, #1E293B) !important;
        border-color: var(--border, #334155) !important;
        color: #cbd5e1 !important;
      }

      [data-theme="dark"] .kpi-pag-dot.active {
        background: #38bdf8 !important;
        color: #0f172a !important;
        border-color: #38bdf8 !important;
      }

      .kpi-pag-add-pill {
        padding: 4px 10px !important;
        border-radius: 20px !important;
        border: 1px dashed var(--sti-blue, #0284c7) !important;
        background: rgba(2, 132, 199, 0.05) !important;
        color: var(--sti-blue, #0284c7) !important;
        font-size: 0.78rem !important;
        font-weight: 700 !important;
        cursor: pointer !important;
        display: inline-flex !important;
        align-items: center !important;
        gap: 4px !important;
      }

      [data-theme="dark"] .kpi-pag-add-pill {
        border-color: #38bdf8 !important;
        color: #38bdf8 !important;
        background: rgba(56, 189, 248, 0.1) !important;
      }

      /* Table Container on mobile */
      #kpi-table-card .dynamic-table,
      .dynamic-table:has(#kpi-body) {
        border: none !important;
        background: transparent !important;
        box-shadow: none !important;
        overflow: visible !important;
        width: 100% !important;
      }

      #kpi-table-card table,
      .dynamic-table:has(#kpi-body) table {
        display: block !important;
        width: 100% !important;
        min-width: 0 !important;
        border: none !important;
        background: transparent !important;
      }

      #kpi-table-card thead,
      .dynamic-table:has(#kpi-body) thead {
        display: none !important;
      }

      #kpi-body {
        display: flex !important;
        flex-direction: column !important;
        gap: 12px !important;
        width: 100% !important;
        background: transparent !important;
      }

      /* KPI Card Grid */
      #kpi-body tr {
        display: grid !important;
        grid-template-columns: 1fr auto !important;
        grid-template-areas:
          "num action"
          "ind ind"
          "target target"
          "method method" !important;
        gap: 12px 8px !important;
        padding: 16px !important;
        background: var(--bg-card, #ffffff) !important;
        border: 1px solid var(--border, #cbd5e1) !important;
        border-radius: 12px !important;
        box-shadow: 0 1px 4px rgba(0, 0, 0, 0.04) !important;
        box-sizing: border-box !important;
        width: 100% !important;
        max-width: 100% !important;
      }

      [data-theme="dark"] #kpi-body tr {
        background: var(--bg-card, #1E293B) !important;
        border-color: var(--border, #334155) !important;
      }

      /* Pagination visibility for cards */
      #kpi-body tr.kpi-card-hidden {
        display: none !important;
      }

      #kpi-body tr.kpi-card-active {
        display: grid !important;
      }

      #kpi-body tr td {
        display: block !important;
        padding: 0 !important;
        border: none !important;
        background: transparent !important;
        box-sizing: border-box !important;
        width: 100% !important;
      }

      .kpi-cell-num {
        grid-area: num !important;
        display: flex !important;
        align-items: center !important;
        width: auto !important;
      }

      .kpi-mobile-num {
        display: inline-flex !important;
        align-items: center !important;
        padding: 4px 12px !important;
        background: rgba(2, 132, 199, 0.1) !important;
        color: var(--sti-blue, #0284c7) !important;
        border-radius: 9999px !important;
        font-size: 0.82rem !important;
        font-weight: 700 !important;
        letter-spacing: 0.3px !important;
      }

      [data-theme="dark"] .kpi-mobile-num {
        background: rgba(56, 189, 248, 0.15) !important;
        color: #38bdf8 !important;
      }

      .kpi-cell-action {
        grid-area: action !important;
        display: flex !important;
        justify-content: flex-end !important;
        align-items: center !important;
        width: auto !important;
      }

      .kpi-cell-action .btn-delete-kpi {
        padding: 4px 10px !important;
        font-size: 0.85rem !important;
        color: #ef4444 !important;
        border-color: #fca5a5 !important;
        border-radius: 6px !important;
        background: transparent !important;
        min-height: 32px !important;
        min-width: 32px !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        cursor: pointer !important;
      }

      [data-theme="dark"] .kpi-cell-action .btn-delete-kpi {
        color: #f87171 !important;
        border-color: #7f1d1d !important;
      }

      .kpi-cell-indicator {
        grid-area: ind !important;
      }

      .kpi-cell-target {
        grid-area: target !important;
      }

      .kpi-cell-method {
        grid-area: method !important;
      }

      .kpi-mobile-lbl {
        display: block !important;
        font-size: 0.78rem !important;
        font-weight: 600 !important;
        color: var(--text-muted, #64748b) !important;
        margin-bottom: 5px !important;
        line-height: 1.2 !important;
      }

      [data-theme="dark"] .kpi-mobile-lbl {
        color: #94a3b8 !important;
      }

      #kpi-body input.kpi-field {
        width: 100% !important;
        min-height: 42px !important;
        font-size: 0.88rem !important;
        border-radius: 8px !important;
        box-sizing: border-box !important;
        padding: 8px 12px !important;
      }

      .topbar-right {
        gap: 6px !important;
      }

      .topbar-right #offlineSyncBadge {
        display: none !important;
      }
    }

    /* AI Evaluation Tool Side Panel */
    .proposal-eval-side-panel {
      position: sticky;
      top: 90px;
      max-height: calc(100vh - 120px);
      display: flex;
      flex-direction: column;
    }

    .proposal-eval-side-panel .card {
      display: flex;
      flex-direction: column;
      height: 100%;
      background: var(--bg-card);
      border: 1px solid var(--border);
      border-radius: var(--radius, 14px);
      box-shadow: var(--shadow-sm);
      overflow: hidden;
      padding: 0;
    }

    .proposal-eval-side-panel .card-header {
      background: var(--bg-card) !important;
      border-bottom: 1px solid var(--border) !important;
      padding: 14px 18px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 0;
    }

    .proposal-eval-side-panel .card-header h2 {
      font-size: 0.95rem;
      font-weight: 700;
      color: var(--text-main) !important;
      margin: 0;
      display: flex;
      align-items: center;
      gap: 8px;
    }

    .proposal-eval-side-panel .card-body {
      overflow-y: auto;
      flex: 1;
      padding: 16px;
      display: flex;
      flex-direction: column;
      gap: 12px;
      max-height: calc(100vh - 220px);
    }

    #evalStatusBadge {
      font-size: 0.7rem;
      font-weight: 600;
      color: var(--text-muted);
      background: var(--bg-base);
      border: 1px solid var(--border);
      padding: 2px 8px;
      border-radius: 12px;
      display: flex;
      align-items: center;
      gap: 5px;
    }

    #evalStatusIndicator {
      width: 6px;
      height: 6px;
      background: var(--text-muted);
      border-radius: 50%;
      display: inline-block;
    }

    [data-theme="dark"] #evalStatusBadge {
      background: var(--bg-card-elevated, #15243C) !important;
      border-color: var(--border, #1E2D45) !important;
      color: var(--text-secondary, #CBD5E1) !important;
    }

    .info-alert,
    .proposal-eval-side-panel .info-alert {
      font-size: 0.85rem;
      padding: 12px 16px;
      background: #f0f9ff;
      border: 1px solid #bae6fd;
      color: #0369a1;
      border-radius: var(--radius-sm, 8px);
      line-height: 1.4;
      margin-bottom: 4px;
    }

    [data-theme="dark"] .info-alert,
    [data-theme="dark"] .proposal-eval-side-panel .info-alert {
      background: rgba(2, 132, 199, 0.12) !important;
      border-color: rgba(2, 132, 199, 0.28) !important;
      color: #38bdf8 !important;
    }

    .btn-add-manual-q,
    .proposal-eval-side-panel .btn-add-manual-q {
      border: 1px dashed var(--border);
      font-size: 0.85rem;
      padding: 9px 16px;
      border-radius: var(--radius-sm, 8px);
      background: var(--bg-base);
      color: var(--text-main);
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 6px;
      width: auto;
      height: auto;
      cursor: pointer;
      transition: all 0.2s ease;
    }

    .btn-add-manual-q:hover,
    .proposal-eval-side-panel .btn-add-manual-q:hover {
      border-color: var(--sti-blue);
      color: var(--sti-blue);
      background: rgba(2, 132, 199, 0.08);
    }

    [data-theme="dark"] .btn-add-manual-q,
    [data-theme="dark"] .proposal-eval-side-panel .btn-add-manual-q {
      background: var(--bg-card-elevated, #15243C) !important;
      border-color: var(--border, #1E2D45) !important;
      color: var(--text-main, #F1F5F9) !important;
    }

    [data-theme="dark"] .proposal-eval-side-panel .card {
      background: var(--bg-card) !important;
      border-color: var(--border) !important;
    }

    [data-theme="dark"] .proposal-eval-side-panel .card-header {
      background: var(--bg-card) !important;
      border-bottom-color: var(--border) !important;
    }

    [data-theme="dark"] .proposal-eval-side-panel .card-header h2 {
      color: var(--text-main) !important;
    }

    .eval-question-card {
      background: var(--bg-card, #ffffff);
      border: 1px solid var(--border, #e2e8f0);
      border-radius: var(--radius-sm, 8px);
      padding: 12px 14px;
      transition: all 0.2s ease;
      box-shadow: var(--shadow-sm);
      display: flex;
      flex-direction: column;
      gap: 6px;
      margin-bottom: 10px;
    }

    .eval-question-card:hover {
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.06);
      border-color: var(--sti-blue);
    }

    .eval-question-card.editing {
      border-color: var(--sti-blue);
      box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.15);
    }

    .eval-question-card .eval-question-body {
      font-size: 0.85rem;
      line-height: 1.45;
      color: var(--text-main);
      margin-bottom: 8px;
      font-weight: 500;
      word-break: break-word;
    }

    .eval-question-card .eval-question-num {
      font-weight: 600;
      font-size: 0.8rem;
      color: var(--text-muted);
    }

    .eval-question-card .eval-card-actions {
      display: flex;
      gap: 12px;
      font-size: 0.75rem;
      border-top: 1px dashed var(--border);
      padding-top: 6px;
    }

    .badge-type-rating {
      background: var(--sti-blue-lt, #e0f2fe);
      color: var(--sti-blue, #0369a1);
    }

    .badge-type-text {
      background: var(--border-light, #f3f4f6);
      color: var(--text-secondary, #4b5563);
    }

    .eval-action-link {
      cursor: pointer;
      transition: color 0.15s ease;
    }

    .eval-action-link:hover {
      text-decoration: underline !important;
    }

    .btn-xs {
      padding: 2px 8px;
      font-size: 0.75rem;
      border-radius: 4px;
    }

    [data-theme="dark"] .eval-question-card {
      background: var(--bg-card-elevated, #15243C) !important;
      border-color: var(--border, #1E2D45) !important;
    }

    [data-theme="dark"] .eval-question-card:hover {
      border-color: var(--sti-blue-hover, #38bdf8) !important;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.3) !important;
    }

    [data-theme="dark"] .badge-type-rating {
      background: rgba(2, 132, 199, 0.2) !important;
      color: #38bdf8 !important;
    }

    [data-theme="dark"] .badge-type-text {
      background: rgba(148, 163, 184, 0.15) !important;
      color: #cbd5e1 !important;
    }

    [data-theme="dark"] #evalGenStatus {
      background: rgba(2, 132, 199, 0.15) !important;
      color: #38bdf8 !important;
      border: 1px solid rgba(2, 132, 199, 0.3) !important;
      border-radius: var(--radius-sm, 8px) !important;
    }

    [data-theme="dark"] #evalChangeNotice {
      background: rgba(217, 119, 6, 0.15) !important;
      border-color: rgba(217, 119, 6, 0.3) !important;
      border-left: 4px solid #f59e0b !important;
      color: #fcd34d !important;
    }

    [data-theme="dark"] #err-banner-eval-side {
      background: rgba(220, 38, 38, 0.15) !important;
      border-color: rgba(220, 38, 38, 0.3) !important;
      color: #f87171 !important;
    }

    /* Proposal Step 9 Conflict Banner */
    [data-theme="dark"] #scheduleConflictBannerStep9 {
      background: rgba(220, 38, 38, 0.12) !important;
      border-color: rgba(220, 38, 38, 0.3) !important;
      border-left-color: #ef4444 !important;
      color: #fca5a5 !important;
    }

    [data-theme="dark"] #scheduleConflictBannerStep9 .scu-alt-wrap>div:first-child {
      color: #fca5a5 !important;
    }

    /* Modals Consistency */
    [data-theme="dark"] #previewModal .modal-content {
      background: var(--bg-card, #0F1B2E) !important;
      border-color: var(--border, #1E2D45) !important;
    }

    [data-theme="dark"] #previewModal .modal-header,
    [data-theme="dark"] #previewModal .modal-footer {
      border-color: var(--border, #1E2D45) !important;
    }

    [data-theme="dark"] #previewModal .modal-title {
      color: var(--text-main, #F8FAFC) !important;
    }

    [data-theme="dark"] #previewModal .preview-modal-info-box {
      background: var(--bg-card-elevated, #15243C) !important;
      border-color: var(--border, #1E2D45) !important;
    }

    [data-theme="dark"] #previewModalActivityTitle {
      color: var(--text-main, #F8FAFC) !important;
    }

    [data-theme="dark"] .preview-question-card {
      background: var(--bg-card-elevated, #15243C) !important;
      border-color: var(--border, #1E2D45) !important;
    }

    [data-theme="dark"] .preview-question-card textarea {
      background: var(--bg-card, #0F1B2E) !important;
      border-color: var(--border, #1E2D45) !important;
      color: var(--text-main, #F8FAFC) !important;
    }

    [data-theme="dark"] #scheduleConflictModal .modal-content {
      background: var(--bg-card, #0F1B2E) !important;
    }

    [data-theme="dark"] #scheduleConflictModal .modal-body {
      background: var(--bg-base, #070E18) !important;
    }

    [data-theme="dark"] #scheduleConflictModal .modal-body>div {
      background: var(--bg-card, #0F1B2E) !important;
      border-color: var(--border, #1E2D45) !important;
    }

    [data-theme="dark"] #scheduleConflictModal #scuConfTitle {
      color: #F8FAFC !important;
    }

    [data-theme="dark"] #scheduleConflictModal [style*="color: #4a5568"],
    [data-theme="dark"] #scheduleConflictModal [style*="color:#4a5568"] {
      color: #CBD5E1 !important;
    }

    [data-theme="dark"] #scheduleConflictModal .modal-body div[style*="background: #fff"],
    [data-theme="dark"] #scheduleConflictModal .modal-body div[style*="background:#fff"] {
      background: var(--bg-card, #0F1B2E) !important;
      border-color: var(--border, #1E2D45) !important;
      color: var(--text-main, #F8FAFC) !important;
    }

    [data-theme="dark"] #scheduleConflictModal .modal-footer {
      background: var(--bg-card, #0F1B2E) !important;
      border-top: 1px solid var(--border, #1E2D45) !important;
    }

    #scheduleConflictModal .scu-alt-item {
      background: var(--bg-card, #ffffff);
      border-color: var(--border, #e2e8f0) !important;
      color: var(--text-main, #1e293b);
    }

    #scheduleConflictModal .scu-alt-item.scu-alt-selected {
      background: rgba(2, 132, 199, 0.08) !important;
      border-color: #0284c7 !important;
    }

    #scheduleConflictModal .scu-alt-title {
      color: var(--text-main, #0f172a);
    }

    #scheduleConflictModal .scu-alt-venue {
      color: var(--text-main, #334155);
    }

    #scheduleConflictModal .scu-alt-reason {
      color: var(--text-muted, #64748b);
    }

    [data-theme="dark"] #scheduleConflictModal .scu-alt-item {
      background: var(--bg-base, #070E18);
      border-color: var(--border, #1E2D45) !important;
      color: #F8FAFC;
    }

    [data-theme="dark"] #scheduleConflictModal .scu-alt-item.scu-alt-selected {
      background: rgba(56, 189, 248, 0.14) !important;
      border-color: #38BDF8 !important;
    }

    [data-theme="dark"] #scheduleConflictModal .scu-alt-title,
    [data-theme="dark"] #scheduleConflictModal .scu-alt-venue {
      color: #F8FAFC !important;
    }

    [data-theme="dark"] #scheduleConflictModal .scu-alt-reason {
      color: #CBD5E1 !important;
    }
  </style>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/floorplan.css?v=<?= filemtime(__DIR__ . '/../assets/css/floorplan.css') ?>">
</head>

<body class="<?= ($user['role'] === 'admin1') ? 'theme-arjay' : (($user['role'] === 'admin2') ? 'theme-ian' : 'theme-faculty') ?>">
  <?php include __DIR__ . '/../includes/sidebar.php'; ?>
  <div class="main-wrap">
    <header class="topbar">
      <div class="page-title">
        <span>Edit Proposal</span>
      </div>
      <div class="topbar-right">
        <span id="offlineSyncBadge" class="badge" style="font-size:0.75rem;padding:5px 10px;border-radius:12px;background:#10B981;color:#fff;display:inline-flex;align-items:center;gap:5px;font-weight:600;box-shadow:0 1px 3px rgba(0,0,0,0.1);"><span class="sync-icon">✓</span> <span class="sync-text">Synchronized</span></span>
        <a href="<?= BASE_URL ?>/faculty/proposal-view.php?id=<?= $id ?>" class="btn btn-outline btn-sm">← Cancel</a>
        <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
        <!-- User Profile Control -->
        <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
      </div>
    </header>
    <div class="content">

      <!-- Mobile Page Action Toolbar (Rendered cleanly below topbar on mobile) -->
      <div class="mobile-page-actions">
        <a href="<?= BASE_URL ?>/faculty/proposal-view.php?id=<?= $id ?>" class="btn btn-outline btn-sm">← Cancel</a>
      </div>

      <?php if (isset($_GET['shared']) && $_GET['shared'] === '1'): ?>
        <div class="alert alert-success" style="margin-bottom:20px; border-left:6px solid #10b981; background:#ecfdf5; color:#065f46; border-radius:8px; padding:16px 20px; border:1px solid #a7f3d0; display:flex; align-items:center; gap:10px;">
          <span style="font-size:1.4rem;">🎉</span>
          <div>
            <strong>Proposal Draft Created and Shared!</strong><br>
            <span style="font-size:0.875rem;">Your proposal draft has been saved and shared with your assigned Co-Authors and Contributors. In-system and email notifications have been dispatched.</span>
          </div>
        </div>
      <?php endif; ?>

      <?php if (isset($_GET['error']) && $_GET['error'] === 'past_date'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Invalid Date:</strong> Event date must be tomorrow or a future date. Today and past dates are not permitted.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'missing_date'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Missing Date:</strong> Please select an event date before submitting.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'conflict'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Schedule Conflict:</strong> The selected venue is already booked for an approved activity at this date and time. Please check and try again.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'invalid_time'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Invalid Time:</strong> End time must be later than the start time. Overnight activities are not supported.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'out_of_hours'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Outside Allowed Hours:</strong> Events must be scheduled between 6:00 AM and 8:00 PM.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'missing_time'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Missing Time:</strong> Both start time and end time are required before submitting.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'invalid_poster_format'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Invalid Poster Format:</strong> Event poster must be an image (JPG, PNG, WEBP, GIF). Videos and non-image files are not permitted.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'invalid_floor_plan_format'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Invalid Floor Plan File:</strong> The uploaded floor plan must be a valid image (PNG, JPG/JPEG) or PDF document, and must not exceed the maximum file size of 10 MB. Videos, scripts, and other file types are not permitted.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'upload_failed'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ File Upload Failed:</strong> The floor plan file could not be uploaded or saved. Please ensure the file is not corrupted, is within the 10 MB size limit, and try again.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'floor_plan_too_large'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Floor Plan File Too Large:</strong> The selected floor plan file exceeds the maximum allowed size of 10 MB. Please compress or optimize the file and try again.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'invalid_text_input'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Meaningful Input Required:</strong> One or more fields contain random characters, keyboard mashing, or insufficient text. Please provide valid information before submitting.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'invalid_score'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Invalid Assessment Score:</strong> Test scores and attendance values cannot be negative. Please enter valid non-negative values.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'owner_submission_only'): ?>
        <div class="alert alert-warning" style="margin-bottom:20px; border-left:6px solid #f59e0b; background:#fffbeb; color:#92400e; border-radius:8px; padding:16px 20px; border:1px solid #fde68a;">
          <strong>🔒 Owner Submission Only:</strong> Only the Proposal Owner can submit this proposal for formal approval. Your draft edits have been saved successfully.
        </div>
      <?php elseif (isset($_GET['conflict'])): ?>
        <?php
        $hasOtherCollabs = false;
        if (!empty($allCollaborators)) {
          foreach ($allCollaborators as $c) {
            if (!empty($c['user_id']) && (int)$c['user_id'] !== (int)$user['id']) {
              $hasOtherCollabs = true;
              break;
            }
          }
        }
        ?>
        <?php if ($hasOtherCollabs): ?>
          <div class="alert alert-warning" style="margin-bottom:20px; border-left:6px solid #ef4444; background:#fef2f2; color:#991b1b; border-radius:8px; padding:16px 20px; border:1px solid #fecaca;">
            <strong>⚠️ Conflict Detected:</strong> This proposal was updated by another collaborator while you were editing. The latest server version has been loaded to prevent accidental overwrites. Please review the updated sections before saving your changes.
          </div>
        <?php else: ?>
          <div class="alert alert-info" style="margin-bottom:20px; border-left:6px solid #0284c7; background:#f0f9ff; color:#0369a1; border-radius:8px; padding:16px 20px; border:1px solid #bae6fd;">
            <strong>ℹ️ Version Synchronized:</strong> Your proposal has been synchronized with the latest server updates. You may continue editing and saving your changes.
          </div>
        <?php endif; ?>
        <div class="alert alert-info" style="margin-bottom:20px; border-left:6px solid #0284c7; background:#f0f9ff; color:#0369a1; border-radius:8px; padding:16px 20px; border:1px solid #bae6fd;">
          <strong>ℹ️ Version Synchronized:</strong> Your proposal has been merged with the latest updates from contributors.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'missing_fields'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Required Fields Incomplete:</strong> Please ensure all required proposal fields (Title, Theme, Venue, Date, Time, Target Participants, Objectives, and Rationale) are filled out before submitting.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'missing_kpi'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Key Performance Indicators (KPIs) Required:</strong> Please specify at least one Success Indicator or Evaluation Criteria in Step 8 before submitting for approval.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'validation_incomplete'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Rule Validation Check Failed:</strong> One or more required proposal sections are incomplete or have formatting issues. Please review highlighted fields in red before submitting.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'missing_semester'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Semester Required:</strong> Please select a valid Semester (1st Semester or 2nd Semester) in Step 1 before submitting your proposal.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'invalid_semester_date'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Date Outside Selected Semester:</strong> The Event Date and End Date must fall within the months of your selected Semester (Aug–Dec for 1st Semester, Jan–June for 2nd Semester).
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'missing_source'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Headed By Required:</strong> Please select who heads the activity (Student Organization or Faculty) in Step 1 before submitting your proposal.
        </div>
      <?php elseif (isset($_GET['error']) && $_GET['error'] === 'invalid_faculty_assignment'): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Invalid Faculty Assignment:</strong> One of the assigned faculty members in Committee Tasks does not exist or is inactive. Please select a valid faculty member.
        </div>
      <?php elseif (isset($_GET['error'])): ?>
        <div class="alert alert-danger" style="margin-bottom:20px; border-left:6px solid #dc3545; background:#fff5f5; color:#742a2a; border-radius:8px; padding:16px 20px; border:1px solid #feb2b2;">
          <strong>⚠️ Database / Server Error:</strong> An error occurred while saving the proposal. If you are on the live hosting server, please ensure the database migration script has been executed or try saving as a draft first.
        </div>
      <?php endif; ?>

      <?php if ($activity['status'] === 'returned_for_revision'): ?>
        <div class="alert alert-warning" style="margin-bottom:20px;">
          <strong>↩️ This proposal was returned for revision.</strong>
          <?php if (!empty($revisionSections)): ?>
            <span style="margin-left:6px;">Sections highlighted in amber below require your attention.</span>
          <?php elseif ($activity['revision_notes']): ?>
            <br><span><?= nl2br(htmlspecialchars($activity['revision_notes'])) ?></span>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <!-- Offline & Sync Status Banner -->
      <div id="offlineAlertBanner" class="alert alert-warning" style="display:none;margin-bottom:16px;align-items:center;gap:10px;border-left:4px solid #F59E0B;">
        <span style="font-size:1.3rem;">📡</span>
        <div style="flex:1;">
          <strong>Offline Mode:</strong> Internet connection is currently unavailable. Changes will be saved locally to this device and automatically synchronized with the server when connectivity returns.
        </div>
      </div>

      <!-- Collaborative Proposal Banner -->
      <div class="card mb-4 collab-proposal-banner" id="collaborativeProposalBanner" style="border: 1px solid var(--border); border-left: 4px solid var(--sti-blue); background: var(--bg-card); padding: 14px 18px; border-radius: 8px; margin-bottom: 20px;">
        <div class="collab-banner-content" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
          <div class="collab-banner-left" style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
            <div style="display:flex; align-items:center; gap:6px;">
              <span style="font-size:1.25rem;">👥</span>
              <strong style="font-size:0.95rem; color:var(--text-main);">Collaborative Proposal:</strong>
            </div>
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;" id="collaboratorsPillsContainer">
              <span class="badge" style="background:rgba(2, 132, 199, 0.12); color:#0284C7; border:1px solid #38BDF8; font-size:0.82rem; padding:5px 10px; border-radius:14px; display:inline-flex; align-items:center; gap:5px;">
                👑 <strong><?= htmlspecialchars($proposalOwnerName) ?></strong> <span style="opacity:0.85;">(Proposal Owner)</span>
              </span>
              <?php foreach ($allCollaborators as $collab):
                $isEd = in_array($collab['role'], ['co_author', 'can_edit'], true);
              ?>
                <span class="badge" style="background:<?= $isEd ? 'rgba(16, 185, 129, 0.12)' : 'rgba(107, 114, 128, 0.12)' ?>; color:<?= $isEd ? '#10B981' : 'var(--text-main)' ?>; border:1px solid <?= $isEd ? '#6EE7B7' : 'var(--border)' ?>; font-size:0.82rem; padding:5px 10px; border-radius:14px; display:inline-flex; align-items:center; gap:5px;">
                  <?= $isEd ? '✍️' : '👁️' ?>
                  <strong><?= htmlspecialchars($collab['name']) ?></strong> <span style="opacity:0.85;">(<?= htmlspecialchars(formatCollaboratorRole($collab['role'])) ?>)</span>
                </span>
              <?php endforeach; ?>
            </div>
            <span class="badge" style="background:rgba(245, 158, 11, 0.12); color:#B45309; border:1px solid #FCD34D; font-size:0.78rem; padding:5px 10px; border-radius:12px; font-weight:600; display:inline-flex; align-items:center; gap:4px; white-space:normal; max-width:100%; line-height:1.35; box-sizing:border-box;">
              ℹ️ Note: Involve at least 3 faculty members (Proposal Owner + Collaborators).
            </span>
          </div>
          <div class="collab-banner-actions" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
            <?php if ($isOwner): ?>
              <button type="button" class="btn btn-outline btn-sm" onclick="openCollaboratorsModal()" style="display:inline-flex; align-items:center; gap:6px; font-size:0.82rem; padding:6px 12px; font-weight:600;">
                <span>➕</span> Manage Collaborators
              </button>
            <?php else: ?>
              <span class="badge" style="background:rgba(245, 158, 11, 0.15); color:#D97706; border:1px solid #FCD34D; font-size:0.82rem; padding:6px 12px; border-radius:6px; font-weight:600;">
                Contributing as: <?= htmlspecialchars(formatCollaboratorRole($myRole ?? 'contributor')) ?>
              </span>
            <?php endif; ?>
            <button type="button" class="btn btn-outline btn-sm" onclick="openContributionHistoryModal()" style="display:inline-flex; align-items:center; gap:6px; font-size:0.82rem; padding:6px 12px; font-weight:600;">
              <span>📜</span> Contribution History
            </button>
          </div>
        </div>
      </div>

      <?php include __DIR__ . '/../includes/owner-join-requests-card.php'; ?>

      <!-- AI Proposal Guidance Toolbar (Available across all wizard steps) -->
      <div class="ai-guidance-toolbar" style="margin-bottom:16px; background:var(--bg-card, #ffffff); border:1px solid var(--border, #e2e8f0); border-left:4px solid var(--sti-blue, #0284C7); border-radius:10px; padding:12px 18px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
        <div style="display:flex; align-items:center; gap:10px;">
          <span style="font-size:1.4rem;">✨</span>
          <div>
            <strong style="color:var(--text-main, #1e293b); font-size:0.92rem;">AI Proposal Guidance:</strong>
            <span style="font-size:0.84rem; color:var(--text-muted, #64748b);">Analyze completeness, SMART objectives, and schedule alignment with actionable suggestions before submission.</span>
          </div>
        </div>
        <button type="button" class="btn btn-primary btn-sm" id="btnGuidanceToolbar" onclick="AIProposalGuidance.requestGuidance()" style="display:inline-flex; align-items:center; gap:6px; font-weight:600; padding:7px 16px; border-radius:8px; white-space:nowrap; background:var(--sti-blue, #0284C7); border-color:var(--sti-blue, #0284C7); color:#fff; cursor:pointer;">
          <span>✨</span> Request AI Guidance
        </button>
      </div>

      <!-- Wizard Steps -->
      <div class="wizard-steps" id="wizardSteps">
        <div class="wizard-step active <?= in_array(1, $flaggedSteps) ? 'flagged' : '' ?>" data-step="1">
          <div class="step-num">1</div>Event Details
        </div>
        <div class="wizard-step <?= in_array(2, $flaggedSteps) ? 'flagged' : '' ?>" data-step="2">
          <div class="step-num">2</div>Objectives
        </div>
        <div class="wizard-step <?= in_array(3, $flaggedSteps) ? 'flagged' : '' ?>" data-step="3">
          <div class="step-num">3</div>Materials
        </div>
        <div class="wizard-step <?= in_array(4, $flaggedSteps) ? 'flagged' : '' ?>" data-step="4">
          <div class="step-num">4</div>Floor Plan
        </div>
        <div class="wizard-step <?= in_array(5, $flaggedSteps) ? 'flagged' : '' ?>" data-step="5">
          <div class="step-num">5</div>People
        </div>
        <div class="wizard-step <?= in_array(6, $flaggedSteps) ? 'flagged' : '' ?>" data-step="6">
          <div class="step-num">6</div>Schedule &amp; Tasks
        </div>
        <div class="wizard-step <?= in_array(7, $flaggedSteps) ? 'flagged' : '' ?>" data-step="7">
          <div class="step-num">7</div>Guidelines
        </div>
        <div class="wizard-step <?= in_array(8, $flaggedSteps) ? 'flagged' : '' ?>" data-step="8">
          <div class="step-num">8</div>Evaluation &amp; KPI
        </div>
      </div>

      <form method="POST" id="proposalForm" action="<?= BASE_URL ?>/api/proposal-update.php" enctype="multipart/form-data" novalidate data-server-updated-at="<?= htmlspecialchars($activity['updated_at'] ?? '') ?>">
        <input type="hidden" name="faculty_id" value="<?= $user['id'] ?>">
        <input type="hidden" name="activity_id" id="proposalActivityId" value="<?= $id ?>">
        <input type="hidden" name="action" id="proposalFormAction" value="draft">
        <input type="hidden" name="last_known_updated_at" id="proposalLastKnownUpdatedAt" value="<?= htmlspecialchars($activity['updated_at'] ?? '') ?>">
        <!-- tracks the highest step the user has validly reached -->
        <input type="hidden" id="maxUnlockedStep" value="9">
        <div class="proposal-layout-grid">
          <div class="proposal-wizard-container">

            <!-- STEP 1 -->
            <div class="wizard-panel active" id="panel-1">
              <?php
              $s1Flagged = !empty($revisionSections['event_details']) || !empty($revisionSections['objectives']);
              $s1Comment = implode(' | ', array_filter([
                $revisionSections['event_details'] ?? '',
                $revisionSections['objectives'] ?? ''
              ]));
              ?>
              <div class="card <?= $s1Flagged ? 'section-flagged' : '' ?>">
                <div class="card-header">
                  <h2>📄 Event Proposal</h2>
                </div>
                <div class="card-body">
                  <div class="step-error-banner" id="err-banner-1">⚠️ Please fill in all required fields marked with * before continuing.</div>
                  <?php if ($s1Flagged): ?>
                    <div class="reviewer-comment-banner">
                      <span class="rc-icon">⚠️</span>
                      <div><span class="rc-label">Reviewer Comment</span><?= htmlspecialchars($s1Comment) ?></div>
                    </div>
                  <?php endif; ?>
                  <div class="form-grid">
                    <div class="form-group col-span-2">
                      <label class="form-label">Event Name / Title <span class="text-danger">*</span></label>
                      <input type="text" name="title" id="f1_title" class="form-control" placeholder="e.g. Foundation Day Celebration 2025" required value="<?= htmlspecialchars($activity['title'] ?? '') ?>" <?= $s1Attr ?>>
                      <span class="field-error" id="e_title">Event title is required.</span>
                    </div>
                    <?php
                    $formattedEventDate = !empty($activity['event_date']) ? date('Y-m-d', strtotime($activity['event_date'])) : '';
                    $formattedEndDate   = !empty($activity['end_date']) ? date('Y-m-d', strtotime($activity['end_date'])) : (!empty($formattedEventDate) ? $formattedEventDate : '');
                    ?>
                    <div class="form-group">
                      <label class="form-label">Date of Event <span class="text-danger">*</span></label>
                      <input type="date" name="event_date" id="f1_event_date" class="form-control" required value="<?= htmlspecialchars($formattedEventDate) ?>" <?= $s1Attr ?> <?= $s1Editable ? 'min="' . $tomorrowManila . '"' : '' ?>>
                      <span class="field-error" id="e_event_date">Start date is required.</span>
                      <span class="field-error" id="e_event_date_past">Start date must be tomorrow or a future date.</span>
                      <span class="field-error" id="e_event_date_semester">Start date must fall within the selected semester.</span>
                    </div>
                    <div class="form-group">
                      <label class="form-label">End Date of Event <span class="text-danger">*</span></label>
                      <input type="date" name="end_date" id="f1_end_date" class="form-control" required value="<?= htmlspecialchars($formattedEndDate) ?>" <?= $s1Attr ?> <?= $s1Editable ? 'min="' . ($formattedEventDate ?: $tomorrowManila) . '"' : '' ?>>
                      <span class="field-error" id="e_end_date">End date is required.</span>
                      <span class="field-error" id="e_end_date_order">End date cannot be earlier than start date.</span>
                      <span class="field-error" id="e_end_date_semester">End date must fall within the selected semester.</span>
                    </div>
                    <?php
                    $editStartTimeVal = !empty($activity['start_time']) ? date('H:i', strtotime($activity['start_time'])) : '';
                    $editEndTimeVal   = !empty($activity['end_time'])   ? date('H:i', strtotime($activity['end_time'])) : '';
                    ?>
                    <div class="form-group">
                      <label class="form-label">Start Time <span class="text-danger">*</span></label>
                      <input type="time" name="start_time" id="f1_start_time" class="form-control" min="06:00" max="20:00" required value="<?= htmlspecialchars($editStartTimeVal) ?>" <?= $s1Attr ?>>
                      <span class="field-error" id="e_start_time">Start time is required.</span>
                      <span class="field-error" id="e_start_time_hours">Start time must be between 6:00 AM and 8:00 PM.</span>
                    </div>
                    <div class="form-group">
                      <label class="form-label">End Time <span class="text-danger">*</span></label>
                      <input type="time" name="end_time" id="f1_end_time" class="form-control" min="06:00" max="20:00" required value="<?= htmlspecialchars($editEndTimeVal) ?>" <?= $s1Attr ?>>
                      <span class="field-error" id="e_end_time">End time is required.</span>
                      <span class="field-error" id="e_end_time_hours">End time must be between 6:00 AM and 8:00 PM.</span>
                      <span class="field-error" id="e_end_time_order">End time must be later than the start time.</span>
                    </div>
                    <?php
                    $editSemester = $activity['semester'] ?? '';
                    $dynSem = function_exists('getDynamicSemesterConfig') ? getDynamicSemesterConfig($db) : ['sem1_label' => '1st Semester', 'sem1_months' => 'Aug–Dec', 'sem2_label' => '2nd Semester', 'sem2_months' => 'Jan–June'];
                    $dynVenues = function_exists('getDynamicVenues') ? getDynamicVenues($db) : [];
                    $dynOrgs = function_exists('getDynamicStudentOrganizations') ? getDynamicStudentOrganizations($db) : [];
                    $dynSigs = function_exists('getDynamicSignatories') ? getDynamicSignatories($db) : ['events_head_title' => 'Events Committee Head', 'dean_short' => 'Dean Yulo'];
                    ?>
                    <div class="form-group">
                      <label class="form-label">Semester <span class="text-danger">*</span></label>
                      <select name="semester" id="f1_semester" class="form-control" required <?= $s1SelectStyle ?>>
                        <option value="" <?= empty($editSemester) ? 'selected' : '' ?>>Select semester...</option>
                        <option value="<?= htmlspecialchars($dynSem['sem1_label']) ?>" <?= $editSemester === $dynSem['sem1_label'] ? 'selected' : '' ?>><?= htmlspecialchars($dynSem['sem1_label'] . ' (' . $dynSem['sem1_months'] . ')') ?></option>
                        <option value="<?= htmlspecialchars($dynSem['sem2_label']) ?>" <?= $editSemester === $dynSem['sem2_label'] ? 'selected' : '' ?>><?= htmlspecialchars($dynSem['sem2_label'] . ' (' . $dynSem['sem2_months'] . ')') ?></option>
                      </select>
                      <span class="field-error" id="e_semester">Please select a semester.</span>
                    </div>
                    <div class="form-group">
                      <label class="form-label">Headed by <span class="text-danger">*</span></label>
                      <select name="source" id="f1_source" class="form-control" required <?= $s1SelectStyle ?> onchange="var g=document.getElementById('studentOrgGroup'); if(g){ g.style.display = (this.value === 'student_org') ? '' : 'none'; }">
                        <option value="" <?= empty($activity['source']) ? 'selected' : '' ?>>Select who heads the activity...</option>
                        <option value="student_org" <?= ($activity['source'] ?? '') === 'student_org' ? 'selected' : '' ?>>Student Organization</option>
                        <option value="faculty" <?= ($activity['source'] ?? '') === 'faculty' ? 'selected' : '' ?>>Faculty</option>
                      </select>
                      <span class="field-error" id="e_source">Please select who heads the activity.</span>
                    </div>
                    <?php $editStudentOrg = trim((string)($activity['student_org'] ?? '')); ?>
                    <div class="form-group" id="studentOrgGroup" style="<?= ($activity['source'] ?? '') === 'student_org' ? '' : 'display:none;' ?>">
                      <label class="form-label" for="f1_student_org">Student Organization</label>
                      <select name="student_org" id="f1_student_org" class="form-control" <?= $s1SelectStyle ?>>
                        <option value="">Select student organization...</option>
                        <?php foreach ($dynOrgs as $org):
                          $orgCode = trim((string)($org['org_code'] ?? ''));
                          $orgName = trim((string)($org['org_name'] ?? ''));
                          $orgVal = $orgCode ?: $orgName;
                          $orgLabel = $orgCode !== '' ? ($orgCode . ($orgName !== '' ? ' – ' . $orgName : '')) : $orgName;
                        ?>
                          <option value="<?= htmlspecialchars($orgVal) ?>" <?= ($editStudentOrg !== '' && $editStudentOrg === $orgVal) ? 'selected' : '' ?>><?= htmlspecialchars($orgLabel) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="form-group">
                      <label class="form-label">Venue <span class="text-danger">*</span></label>
                      <input type="text" name="venue" id="f1_venue" class="form-control" list="campusVenuesList" placeholder="e.g. STI Marikina Auditorium" required value="<?= htmlspecialchars($activity['venue'] ?? '') ?>" <?= $s1Attr ?>>
                      <datalist id="campusVenuesList">
                        <?php foreach ($dynVenues as $vOpt): ?>
                          <option value="<?= htmlspecialchars($vOpt) ?>">
                          <?php endforeach; ?>
                      </datalist>
                      <span class="field-error" id="e_venue">Venue is required.</span>
                    </div>
                    <div class="form-group col-span-2">
                      <label class="form-label" for="f1_venue_address">Venue Address <span class="text-danger">*</span></label>
                      <div class="venue-address-wrapper">
                        <input type="text" name="venue_address" id="f1_venue_address" class="form-control" placeholder="Full address" value="<?= htmlspecialchars($activity['venue_address'] ?? '') ?>" <?= $s1Attr ?> autocomplete="off">
                        <?php if ($s1Editable): ?>
                          <div id="venue_address_dropdown" class="venue-address-dropdown" role="listbox" aria-label="Suggested venue address">
                            <div class="venue-address-item" role="option" tabindex="0" onmousedown="selectVenueAddress('289 L. de Guzman Street, Concepcion I, Marikina City, 1807 Metro Manila', event)" onclick="selectVenueAddress('289 L. de Guzman Street, Concepcion I, Marikina City, 1807 Metro Manila', event)">
                              289 L. de Guzman Street, Concepcion I, Marikina City, 1807 Metro Manila
                            </div>
                          </div>
                        <?php endif; ?>
                      </div>
                      <span class="field-error" id="e_venue_address">Venue address is required.</span>
                    </div>
                    <div class="form-group col-span-2">
                      <label class="form-label">Theme <span class="text-danger">*</span></label>
                      <div class="theme-input-wrapper" style="position: relative; width: 100%;">
                        <input type="text" name="theme" id="f1_theme" class="form-control" placeholder="e.g. Fostering Innovation Through Technology" value="<?= htmlspecialchars($activity['theme'] ?? '') ?>" <?= $s1Attr ?> style="padding-right: 42px;" aria-busy="false">
                        <?php if ($s1Editable): ?>
                          <div id="themeInputSpinner" style="display: none; position: absolute; right: 14px; top: 50%; transform: translateY(-50%); pointer-events: none; color: #0284c7; align-items: center; justify-content: center;" aria-hidden="true">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" style="animation: spin 0.8s linear infinite;">
                              <circle cx="12" cy="12" r="9" stroke-opacity="0.25"></circle>
                              <path d="M12 3a9 9 0 0 1 9 9"></path>
                            </svg>
                          </div>
                        <?php endif; ?>
                      </div>
                      <?php if ($s1Editable): ?>
                        <!-- Automatic AI Theme Status -->
                        <div id="themeAiStatus" style="margin-top: 6px;"></div>
                      <?php endif; ?>
                      <span class="field-error" id="e_theme">Theme is required.</span>
                    </div>
                    <div class="form-group col-span-2">
                      <?php
                      $existingPosterUrl = '';
                      if (!empty($activity['poster_path'])) {
                        $existingPosterUrl = str_starts_with($activity['poster_path'], 'http')
                          ? $activity['poster_path']
                          : BASE_URL . '/api/document-download.php?activity_id=' . (int)$activity['id'] . '&type=poster';
                      }
                      $posterEditable = $s1Editable;
                      include __DIR__ . '/../includes/event-poster-ui.php';
                      ?>
                    </div>
                  </div>
                </div>
              </div>

              <!-- Target Participants Panel -->
              <div class="card target-participants-panel <?= (!empty($revisionSections['event_details'])) ? 'section-flagged' : '' ?>" id="target-participants-card" style="margin-top: 20px; overflow: visible;">
                <div class="card-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
                  <h2 style="margin: 0; font-size: 1.05rem; display: flex; align-items: center; gap: 6px;">
                    👥 Target Participants <span class="text-danger">*</span>
                  </h2>
                  <div class="target-participants-controls" style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                    <?php if ($s1Editable): ?>
                      <button type="button" class="btn btn-outline btn-sm" id="btn-add-section" onclick="addParticipantSectionRow()" style="font-weight: 600;">+ Add Section</button>
                      <button type="button" class="btn btn-outline btn-sm" id="btn-bulk-add-sections" onclick="openBulkAddSectionsModal()" style="font-weight: 600; color: #0284c7; border-color: #7dd3fc; background: #f0f9ff;">⚡ Bulk Add Sections</button>
                    <?php endif; ?>
                    <div class="total-participants-badge" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 600; font-size: 0.875rem; color: var(--text-main, #1e293b); background: #f8fafc; border: 1px solid #e2e8f0; padding: 6px 12px; border-radius: 6px;">
                      <span>Total Target Participants:</span>
                      <span id="target-participants-total-display" style="color: var(--primary, #0284c7); font-size: 1rem; font-weight: 700;"><?= number_format((int)($activity['target_participants'] ?? 0)) ?></span>
                    </div>
                  </div>
                </div>
                <div class="card-body" style="padding: 20px; overflow: visible;">
                  <input type="hidden" name="target_participants" id="f1_target_participants" value="<?= (int)($activity['target_participants'] ?? 0) ?>">
                  <span class="field-error" id="e_target_participants" style="margin-bottom: 12px;">Target participants is required and must have at least 1 participant.</span>

                  <div class="target-participants-scroll-box" id="target-participants-scroll-box" style="border-radius: 8px 8px 0 0; min-height: auto; max-height: none; border: 1px solid #e2e8f0; background: #ffffff;">
                    <table class="table" style="margin: 0; width: 100%; border-collapse: separate; border-spacing: 0;">
                      <thead style="position: sticky; top: 0; z-index: 5; background: #f8fafc;">
                        <tr style="border-bottom: 1px solid #e2e8f0; background: #f8fafc;">
                          <th style="width: 48px; text-align: center; padding: 9px 10px; font-size: 0.75rem; font-weight: 700; color: #475569; text-transform: uppercase;">#</th>
                          <th style="padding: 9px 12px; font-size: 0.75rem; font-weight: 700; color: #475569; text-transform: uppercase;">Involved Subject / Section <span class="text-danger">*</span></th>
                          <th style="width: 140px; padding: 9px 12px; font-size: 0.75rem; font-weight: 700; color: #475569; text-align: center; text-transform: uppercase;">Participants <span class="text-danger">*</span></th>
                          <th style="min-width: 270px; padding: 9px 12px; font-size: 0.75rem; font-weight: 700; color: #475569; text-transform: uppercase;">Subject Teacher(s)</th>
                          <th style="width: 55px; text-align: center; padding: 9px 10px; font-size: 0.75rem; font-weight: 700; color: #475569; text-transform: uppercase;">Action</th>
                        </tr>
                      </thead>
                      <tbody id="participant-sections-body">
                        <?php foreach ($participantRows as $pIdx => $pRow): ?>
                          <tr class="participant-row" style="border-bottom: 1px solid #f1f5f9;"
                            data-row-uid="<?= htmlspecialchars(!empty($pRow['row_uid']) ? $pRow['row_uid'] : (!empty($pRow['id']) ? ('ap_' . (int)$pRow['id']) : ('init_' . $pIdx))) ?>"
                            data-actual-attendees="<?= htmlspecialchars((string)($pRow['actual_attendees'] ?? '')) ?>"
                            data-pre-test="<?= htmlspecialchars((string)($pRow['pre_test_score'] ?? '')) ?>"
                            data-post-test="<?= htmlspecialchars((string)($pRow['post_test_score'] ?? '')) ?>"
                            data-learning-kpi="<?= htmlspecialchars((string)($pRow['learning_kpi_result'] ?? '')) ?>">
                            <td class="part-row-num" style="text-align: center; padding: 6px 8px; vertical-align: middle;">
                              <span class="part-num-badge" style="display: inline-flex; align-items: center; justify-content: center; width: 26px; height: 26px; border-radius: 6px; background: #f1f5f9; color: #475569; font-weight: 700; font-size: 0.78rem;"><?= $pIdx + 1 ?></span>
                            </td>
                            <td style="padding: 6px 10px; vertical-align: middle;">
                              <input type="hidden" name="part_uid[]" class="part-uid-input" value="<?= htmlspecialchars(!empty($pRow['row_uid']) ? $pRow['row_uid'] : (!empty($pRow['id']) ? ('ap_' . (int)$pRow['id']) : ('init_' . $pIdx))) ?>">
                              <input type="text" name="part_section[]" class="form-control part-section-input" placeholder="e.g. BSIT 301 / Data Structures" value="<?= htmlspecialchars($pRow['subject_section'] ?? '') ?>" <?= $s1Attr ?> style="height: 36px; font-size: 0.85rem; border-radius: 6px; padding: 4px 10px;">
                            </td>
                            <td style="padding: 6px 10px; vertical-align: middle; width: 140px;">
                              <input type="number" name="part_count[]" class="form-control part-count-input" placeholder="0" min="0" value="<?= htmlspecialchars((string)($pRow['participants_count'] ?? '')) ?>" oninput="updateTotalTargetParticipants()" <?= $s1Attr ?> style="height: 36px; font-size: 0.85rem; font-weight: 600; text-align: center; border-radius: 6px; padding: 4px 8px;">
                            </td>
                            <td style="padding: 6px 10px; min-width: 270px; vertical-align: middle; position: relative;">
                              <div class="teacher-multiselect" data-row-idx="<?= $pIdx + 1 ?>">
                                <input type="hidden" name="part_teacher[]" class="part-teacher-input" value="<?= htmlspecialchars($pRow['teacher_name'] ?? '') ?>" <?= $s1Attr ?>>
                                <div class="tms-control" <?= $s1Editable ? 'onclick="focusTmsInput(this)" style="min-height: 36px; padding: 3px 8px; border-radius: 6px;"' : 'style="cursor: default; opacity: 0.85; min-height: 36px; padding: 3px 8px; border-radius: 6px;"' ?>>
                                  <div class="tms-tags"></div>
                                  <?php if ($s1Editable): ?>
                                    <input type="text" class="tms-input" placeholder="Search and select faculty...">
                                  <?php endif; ?>
                                </div>
                                <?php if ($s1Editable): ?>
                                  <div class="tms-dropdown" style="display: none;">
                                    <div class="tms-list"></div>
                                    <div class="tms-empty" style="display: none;">No matching faculty found</div>
                                  </div>
                                <?php endif; ?>
                              </div>
                            </td>
                            <td style="text-align: center; padding: 6px 8px; vertical-align: middle;">
                              <?php if ($s1Editable): ?>
                                <button type="button" class="btn btn-outline btn-sm btn-delete-section" onclick="removeParticipantSectionRow(this)" title="Delete section" style="width: 28px; height: 28px; padding: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 6px; color: #ef4444; border-color: #fca5a5; line-height: 1;" <?= count($participantRows) <= 1 ? 'disabled style="width: 28px; height: 28px; padding: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 6px; color: #ef4444; border-color: #fca5a5; line-height: 1; opacity: 0.4; cursor: not-allowed;" title="Cannot delete the only row"' : '' ?>>✕</button>
                              <?php endif; ?>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>

                  <!-- Sleek Table Footer Status Bar -->
                  <div class="target-participants-footer">
                    <div style="display: flex; align-items: center; gap: 8px;">
                      <span><strong id="part-count-badge" style="color: #0f172a; font-weight: 700;"><?= count($participantRows) ?></strong> Section(s)</span>
                      <span style="color: #cbd5e1;">•</span>
                      <span style="font-size: 0.78rem;">Scroll table to view all sections</span>
                    </div>
                    <div style="display: flex; align-items: center; gap: 10px;">
                      <?php if ($s1Editable): ?>
                        <button type="button" class="btn btn-outline btn-sm" onclick="clearAllParticipantSections()" style="font-size: 0.75rem; padding: 3px 8px; color: #dc2626; border-color: #fca5a5; line-height: 1; border-radius: 4px;">Clear All Sections</button>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
              </div>
              <div class="nav-btns">
                <div></div>
                <div style="display:flex; gap:10px; align-items:center;">
                  <button type="submit" name="action" value="draft" class="btn btn-outline" formnovalidate onclick="document.getElementById('proposalFormAction').value='draft'; try{serializeEvaluationQuestions();}catch(e){};">💾 Save as Draft</button>
                  <button type="button" class="btn btn-primary" onclick="nextStep()">Next: Objectives →</button>
                </div>
              </div>
            </div>

            <!-- STEP 2: Objectives -->
            <div class="wizard-panel" id="panel-2">
              <?php
              $s2Flagged = !empty($revisionSections['objectives']);
              $s2Comment = $revisionSections['objectives'] ?? '';
              ?>
              <div class="card <?= $s2Flagged ? 'section-flagged' : '' ?>">
                <div class="card-header">
                  <h2>🎯 Objectives & Academic Alignment</h2>
                </div>
                <div class="card-body">
                  <div class="step-error-banner" id="err-banner-2" data-default-msg="⚠️ Please fill in all required fields before continuing.">⚠️ Please fill in all required fields before continuing.</div>
                  <?php if ($s2Flagged): ?>
                    <div class="reviewer-comment-banner"><span class="rc-icon">⚠️</span>
                      <div><span class="rc-label">Reviewer Comment</span><?= htmlspecialchars($s2Comment) ?></div>
                    </div>
                  <?php endif; ?>

                  <!-- AI Objectives Status -->
                  <div id="objGenStatus" style="display:none;margin-bottom:16px;padding:12px 16px;border-radius:8px;font-size:.875rem;border:1px solid transparent;"></div>

                  <div class="form-grid">
                    <div class="form-group col-span-2">
                      <label class="form-label">
                        General Objectives <span class="text-danger">*</span>
                        <span id="objInputSpinner" style="display:none;margin-left:8px;vertical-align:middle;" title="Generating objectives with AI...">
                          <span class="spinner-border" style="width:0.875rem;height:0.875rem;border-width:0.18em;color:#0284c7;"></span>
                        </span>
                      </label>
                      <textarea name="general_objectives" id="f2_general_objectives" class="form-control" required <?= $s2Attr ?>><?= htmlspecialchars($activity['general_objectives'] ?? '') ?></textarea>
                      <span class="field-error" id="e_general_objectives">General objectives are required.</span>
                    </div>
                    <div class="form-group col-span-2">
                      <label class="form-label">Specific Objectives <span class="text-danger">*</span></label>
                      <textarea name="specific_objectives" id="f2_specific_objectives" class="form-control" <?= $s2Attr ?>><?= htmlspecialchars($activity['specific_objectives'] ?? '') ?></textarea>
                      <span class="field-error" id="e_specific_objectives">Specific objectives are required.</span>
                    </div>
                    <input type="hidden" name="involved_subjects" id="f2_involved_subjects" value="<?= htmlspecialchars($activity['involved_subjects'] ?? '') ?>">
                    <div class="form-group col-span-2">
                      <label class="form-label">Rationale <span class="text-danger">*</span></label>
                      <textarea name="rationale" id="f2_rationale" class="form-control" placeholder="Why is this activity necessary?" <?= $s2Attr ?>><?= htmlspecialchars($activity['rationale'] ?? '') ?></textarea>
                      <span class="field-error" id="e_rationale">Rationale is required.</span>
                    </div>
                  </div>
                </div>
              </div>
              <div class="nav-btns">
                <button type="button" class="btn btn-outline" onclick="prevStep()">← Back</button>
                <div style="display:flex; gap:10px; align-items:center;">
                  <button type="submit" name="action" value="draft" class="btn btn-outline" formnovalidate onclick="document.getElementById('proposalFormAction').value='draft'; try{serializeEvaluationQuestions();}catch(e){};">💾 Save as Draft</button>
                  <button type="button" class="btn btn-primary" onclick="nextStep()">Next →</button>
                </div>
              </div>
            </div>

            <!-- STEP 3: Materials -->
            <div class="wizard-panel" id="panel-3">
              <?php $s3Flagged = !empty($revisionSections['materials']);
              $s3Comment = $revisionSections['materials'] ?? ''; ?>
              <div class="card <?= $s3Flagged ? 'section-flagged' : '' ?>">
                <div class="card-header">
                  <h2>📄 Materials Needed</h2>
                  <?php if ($s3Editable): ?>
                    <button type="button" class="btn btn-outline btn-sm" onclick="addRow('materials')">+ Add Item</button>
                  <?php endif; ?>
                </div>
                <div class="card-body">
                  <div class="step-error-banner" id="err-banner-3">⚠️ Please complete all material item fields before continuing.</div>
                  <?php if ($s3Flagged): ?>
                    <div class="reviewer-comment-banner"><span class="rc-icon">⚠️</span>
                      <div><span class="rc-label">Reviewer Comment</span><?= htmlspecialchars($s3Comment) ?></div>
                    </div>
                  <?php endif; ?>
                  <div class="dynamic-table materials-table">
                    <table>
                      <thead>
                        <tr>
                          <th style="min-width:140px;">Item Name <span class="text-danger">*</span></th>
                          <th style="min-width:140px;">Description / Type</th>
                          <th style="width:90px;">Quantity <span class="text-danger">*</span></th>
                          <th style="min-width:140px;">Provider / Supplier <span class="text-danger">*</span></th>
                          <th style="min-width:120px;">Billing Unit</th>
                          <th style="width:110px;">Rate (₱)</th>
                          <th style="width:120px;">Est. Cost (₱)</th>
                          <th style="width:40px;"></th>
                        </tr>
                      </thead>
                      <tbody id="materials-body">
                        <?php if (empty($materials)): ?>
                          <tr>
                            <td><input type="hidden" name="mat_uid[]" value=""><input type="text" name="mat_item[]" class="form-control mat-field" placeholder="e.g. Chairs" <?= $s3Attr ?>></td>
                            <td><input type="text" name="mat_desc[]" class="form-control mat-field" placeholder="Description" <?= $s3Attr ?>></td>
                            <td><input type="number" name="mat_qty[]" class="form-control mat-qty" value="1" min="1" <?= $s3Attr ?> oninput="calculateMaterialRow(this)"></td>
                            <td>
                              <select name="mat_provider[]" class="form-control mat-field mat-provider-select" onchange="handleMaterialProviderChange(this)" <?= $s3Attr ?>>
                                <option value="in_house">In-House (School)</option>
                                <option value="rental">Rental (Supplier)</option>
                              </select>
                            </td>
                            <td>
                              <select name="mat_unit[]" class="form-control mat-field mat-unit-select" onchange="calculateMaterialRow(this)" disabled style="opacity:0.6;" <?= $s3Attr ?>>
                                <option value="per_hour">Per Hour</option>
                                <option value="per_day">Per Day</option>
                                <option value="fixed">Fixed / Per Item</option>
                              </select>
                            </td>
                            <td>
                              <input type="number" name="mat_rate[]" class="form-control mat-rate" placeholder="0.00" step="0.01" min="0" value="0.00" disabled style="opacity:0.6;" oninput="calculateMaterialRow(this)" <?= $s3Attr ?>>
                            </td>
                            <td>
                              <input type="number" name="mat_cost[]" class="form-control mat-cost" placeholder="0.00" step="0.01" min="0" value="0.00" readonly style="background:var(--bg-muted, #f8fafc); font-weight:600;" <?= $s3Attr ?>>
                            </td>
                            <td>
                              <?php if ($s3Editable): ?>
                                <button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button>
                              <?php endif; ?>
                            </td>
                          </tr>
                          <?php else: foreach ($materials as $m):
                            $isRent = (($m['provider'] ?? '') === 'rental');
                            $unitVal = $m['billing_unit'] ?? 'fixed';
                            $rateVal = number_format((float)($m['rate'] ?? 0), 2, '.', '');
                            $costVal = number_format((float)($m['est_cost'] ?? 0), 2, '.', '');
                          ?>
                            <tr>
                              <td><input type="hidden" name="mat_uid[]" value="<?= htmlspecialchars(!empty($m['row_uid']) ? $m['row_uid'] : ('mat_' . (int)$m['id'])) ?>"><input type="text" name="mat_item[]" class="form-control mat-field" value="<?= htmlspecialchars($m['item_name']) ?>" <?= $s3Attr ?>></td>
                              <td><input type="text" name="mat_desc[]" class="form-control mat-field" value="<?= htmlspecialchars($m['description'] ?? '') ?>" <?= $s3Attr ?>></td>
                              <td><input type="number" name="mat_qty[]" class="form-control mat-qty" value="<?= $m['quantity'] ?>" min="1" <?= $s3Attr ?> oninput="calculateMaterialRow(this)"></td>
                              <td>
                                <select name="mat_provider[]" class="form-control mat-field mat-provider-select" onchange="handleMaterialProviderChange(this)" <?= $s3Attr ?>>
                                  <option value="in_house" <?= !$isRent ? 'selected' : '' ?>>In-House (School)</option>
                                  <option value="rental" <?= $isRent ? 'selected' : '' ?>>Rental (Supplier)</option>
                                </select>
                              </td>
                              <td>
                                <select name="mat_unit[]" class="form-control mat-field mat-unit-select" onchange="calculateMaterialRow(this)" <?= !$isRent ? 'disabled style="opacity:0.6;"' : '' ?> <?= $s3Attr ?>>
                                  <option value="per_hour" <?= $unitVal === 'per_hour' ? 'selected' : '' ?>>Per Hour</option>
                                  <option value="per_day" <?= $unitVal === 'per_day' ? 'selected' : '' ?>>Per Day</option>
                                  <option value="fixed" <?= $unitVal === 'fixed' ? 'selected' : '' ?>>Fixed / Per Item</option>
                                </select>
                              </td>
                              <td>
                                <input type="number" name="mat_rate[]" class="form-control mat-rate" placeholder="0.00" step="0.01" min="0" value="<?= $rateVal ?>" <?= !$isRent ? 'disabled style="opacity:0.6;"' : '' ?> oninput="calculateMaterialRow(this)" <?= $s3Attr ?>>
                              </td>
                              <td>
                                <input type="number" name="mat_cost[]" class="form-control mat-cost" placeholder="0.00" step="0.01" min="0" value="<?= $costVal ?>" readonly style="background:var(--bg-muted, #f8fafc); font-weight:600;" <?= $s3Attr ?>>
                              </td>
                              <td>
                                <?php if ($s3Editable): ?>
                                  <button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button>
                                <?php endif; ?>
                              </td>
                            </tr>
                        <?php endforeach;
                        endif; ?>
                      </tbody>
                    </table>
                  </div>
                  <!-- Total cost display -->
                  <div class="materials-total-row">
                    <label>Total Estimated Cost:</label>
                    <span id="materials-total">₱ 0.00</span>
                  </div>
                </div>
              </div>
              <div class="nav-btns">
                <button type="button" class="btn btn-outline" onclick="prevStep()">← Back</button>
                <div style="display:flex; gap:10px; align-items:center;">
                  <button type="submit" name="action" value="draft" class="btn btn-outline" formnovalidate onclick="document.getElementById('proposalFormAction').value='draft'; try{serializeEvaluationQuestions();}catch(e){};">💾 Save as Draft</button>
                  <button type="button" class="btn btn-primary" onclick="nextStep()">Next →</button>
                </div>
              </div>
            </div>

            <!-- STEP 4: Floor Plan -->
            <div class="wizard-panel" id="panel-4">
              <?php $s4Flagged = !empty($revisionSections['floor_plan']);
              $s4Comment = $revisionSections['floor_plan'] ?? ''; ?>
              <div class="card <?= $s4Flagged ? 'section-flagged' : '' ?>">
                <div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
                  <h2>🗺️ Floor Plan Layout</h2>
                  <?php if ($s4Editable): ?>
                    <button type="button" class="btn btn-outline btn-xs" onclick="openFloorPlanRequirementModal()" style="font-size:0.8rem; padding:4px 10px;">Change Requirement</button>
                  <?php endif; ?>
                </div>
                <div class="card-body">
                  <div class="step-error-banner" id="err-banner-4">⚠️ Please upload a floor plan file or draw your layout on the canvas before continuing.</div>
                  <?php if ($s4Flagged): ?>
                    <div class="reviewer-comment-banner"><span class="rc-icon">⚠️</span>
                      <div><span class="rc-label">Reviewer Comment</span><?= htmlspecialchars($s4Comment) ?></div>
                    </div>
                  <?php endif; ?>

                  <!-- Hidden input carries floor plan requirement choice -->
                  <input type="hidden" name="floor_plan_required" id="floor_plan_required" value="<?= ($floorPlanRequiredVal === 0) ? 'no' : 'yes' ?>">
                  <input type="hidden" id="has_existing_floor_plan_file" value="<?= ($floorplan && !empty($floorplan['file_path'])) ? '1' : '0' ?>">

                  <!-- Collapsible Floor Plan Interface Wrap -->
                  <div id="floor-plan-interface-wrap" style="<?= ($floorPlanRequiredVal === 0) ? 'display:none;' : 'display:block;' ?>">
                    <?php if ($floorplan && !empty($floorplan['canvas_json'])): ?>
                      <script>
                        window.FP_INITIAL_JSON = <?= json_encode($floorplan['canvas_json']) ?>;
                      </script>
                    <?php endif; ?>

                    <?php if ($s4Editable): ?>
                      <?php include __DIR__ . '/../includes/floorplan-ui.php'; ?>
                      <?php
                        $hasSavedFpFile = ($floorplan && !empty($floorplan['file_path']));
                        $savedFpExt = $hasSavedFpFile ? strtolower(pathinfo((string)$floorplan['file_path'], PATHINFO_EXTENSION)) : '';
                        $savedFpUrl = $hasSavedFpFile ? (BASE_URL . '/api/document-download.php?activity_id=' . (int)$id . '&type=floorplan&v=' . time()) : '';
                      ?>
                      <details class="fp-exported-preview-details" style="margin-top:12px; <?= $hasSavedFpFile ? '' : 'display:none;' ?>">
                        <summary style="cursor:pointer; color:#475569; font-size:0.85rem; font-weight:600;">🖼️ View Last Saved Exported Floor Plan</summary>
                        <div style="margin-top:8px;">
                          <?php if ($hasSavedFpFile && $savedFpExt === 'pdf'): ?>
                            <iframe src="<?= $savedFpUrl ?>" style="width:100%; height:420px; border-radius:8px; border:1px solid #dee2e6; background:#fff;" title="Current Floor Plan PDF"></iframe>
                          <?php else: ?>
                            <img src="<?= $savedFpUrl ?>" class="floorplan-preview-img" style="max-width:100%; border-radius:8px; border:1px solid #dee2e6;" alt="Current Floor Plan">
                          <?php endif; ?>
                        </div>
                      </details>
                    <?php else: ?>
                      <?php
                        $hasSavedFpFile = ($floorplan && !empty($floorplan['file_path']));
                        $savedFpExt = $hasSavedFpFile ? strtolower(pathinfo((string)$floorplan['file_path'], PATHINFO_EXTENSION)) : '';
                        $savedFpUrl = $hasSavedFpFile ? (BASE_URL . '/api/document-download.php?activity_id=' . (int)$id . '&type=floorplan&v=' . time()) : '';
                      ?>
                      <div class="fp-readonly-preview-wrap" style="<?= $hasSavedFpFile ? '' : 'display:none;' ?>">
                        <?php if ($hasSavedFpFile): ?>
                          <div class="alert alert-info">Current floor plan: <strong><?= basename($floorplan['file_path']) ?></strong></div>
                        <?php endif; ?>
                        <?php if ($hasSavedFpFile && $savedFpExt === 'pdf'): ?>
                          <iframe src="<?= $savedFpUrl ?>" style="width:100%; height:420px; border-radius:8px; border:1px solid #dee2e6; background:#fff;" title="Current Floor Plan PDF"></iframe>
                        <?php else: ?>
                          <img src="<?= $savedFpUrl ?>" class="floorplan-preview-img" style="max-width:100%; border-radius:8px; border:1px solid #dee2e6;" alt="Current Floor Plan">
                        <?php endif; ?>
                      </div>
                    <?php endif; ?>

                    <div class="form-group" style="margin-top:16px;">
                      <label class="form-label">Floor Plan Notes / Description <span class="text-danger" id="fp_notes_asterisk" style="<?= ($floorplan && !empty($floorplan['file_path'])) ? 'display:none;' : 'display:inline;' ?>">*</span> <span id="fp_notes_optional_hint" style="<?= ($floorplan && !empty($floorplan['file_path'])) ? 'display:inline;' : 'display:none;' ?> font-size:0.8rem; font-weight:normal; color:var(--text-muted);">(Optional when floor plan file is uploaded)</span></label>
                      <textarea name="floor_plan_notes" id="f3_floor_plan_notes" class="form-control" rows="3" placeholder="Describe the layout — exits, important areas, stage direction, seating arrangement..." <?= $s4Attr ?>><?= htmlspecialchars($floorplan['notes'] ?? '') ?></textarea>
                      <span class="field-error" id="e_floor_plan_notes">Floor plan notes / description are required when using the floor plan creator.</span>
                    </div>
                  </div>
                </div>
              </div>
              <div class="nav-btns">
                <button type="button" class="btn btn-outline" onclick="prevStep()">← Back</button>
                <div style="display:flex; gap:10px; align-items:center;">
                  <button type="submit" name="action" value="draft" class="btn btn-outline" formnovalidate onclick="document.getElementById('proposalFormAction').value='draft'; try{serializeEvaluationQuestions();}catch(e){};">💾 Save as Draft</button>
                  <button type="button" class="btn btn-primary" onclick="nextStep()">Next →</button>
                </div>
              </div>
            </div>

            <!-- STEP 5: People / Manpower -->
            <div class="wizard-panel" id="panel-5">
              <?php $s5Flagged = !empty($revisionSections['people']);
              $s5Comment = $revisionSections['people'] ?? ''; ?>
              <?php $s5Editable = $s5Flagged || empty($revisionSections); ?>
              <div class="card <?= $s5Flagged ? 'section-flagged' : '' ?>">
                <div class="card-header">
                  <h2>📄 People / Manpower</h2>
                  <?php if ($s5Editable): ?>
                    <div class="manpower-header-controls" style="display:flex; align-items:center; gap:8px;">
                      <button type="button" class="btn btn-outline btn-sm" onclick="addRow('manpower')">+ Add Role / Committee</button>
                      <button type="button" class="btn btn-outline btn-sm" id="btn-bulk-add-committees" onclick="openBulkAddCommitteesModal()" style="font-weight: 600; color: #0284c7; border-color: #7dd3fc; background: #f0f9ff;">⚡ Bulk Add Committees</button>
                    </div>
                  <?php endif; ?>
                </div>
                <div class="card-body">
                  <!-- Guidance Notice on Committee Delegation -->
                  <div style="margin-bottom: 14px; padding: 10px 14px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 6px; font-size: 0.83rem; color: #166534; display: flex; align-items: center; gap: 8px;">
                    <span style="font-size: 1.1rem;">💡</span>
                    <span><strong>Committee-Based Delegation:</strong> You only need to encode the Committee Lead / Person in Charge. Enter the total number of volunteers or members in <strong>Members Supervised</strong> (e.g., 1 Lead + 50 Marshals = 50 total headcount). For multiple committees, use <strong>⚡ Bulk Add Committees</strong>.</span>
                  </div>
                  <div class="step-error-banner" id="err-banner-5">⚠️ Please fill in all assigned person fields before continuing.</div>
                  <?php if ($s5Flagged): ?>
                    <div class="reviewer-comment-banner"><span class="rc-icon">⚠️</span>
                      <div><span class="rc-label">Reviewer Comment</span><?= htmlspecialchars($s5Comment) ?></div>
                    </div>
                  <?php endif; ?>
                  <div class="dynamic-table manpower-table" id="manpower-table-wrap">
                    <table>
                      <thead>
                        <tr>
                          <th>Role / Position</th>
                          <th>Person in Charge</th>
                          <th>Type</th>
                          <th style="width:170px;">Members Supervised</th>
                          <th></th>
                        </tr>
                      </thead>
                      <tbody id="manpower-body">
                        <?php
                        $manpowerRoles = function_exists('getDynamicManpowerRoles')
                          ? getDynamicManpowerRoles($db)
                          : ['Medic', 'Customer Service', 'Usher', 'Marshall', 'Emcee', 'Floor Director', 'Sound & AVP Support', 'Tabulators', 'Photographers', 'Videographers', 'Expected Guest(s)', "Students' Audience", 'Adviser(s) / Teacher(s) / Staff(s)', 'VIP', 'Sponsor(s)'];
                        ?>
                        <?php if (empty($manpower)): ?>
                          <tr>
                            <td>
                              <input type="hidden" name="mp_uid[]" value="">
                              <select name="mp_role[]" class="form-control" onchange="updateManpowerSummary()" <?= $s5Editable ? '' : 'disabled' ?>>
                                <?php foreach ($manpowerRoles as $optRole): ?>
                                  <option value="<?= htmlspecialchars($optRole) ?>"><?= htmlspecialchars($optRole) ?></option>
                                <?php endforeach; ?>
                              </select>
                            </td>
                            <td><input type="text" name="mp_person[]" class="form-control mp-person-field" placeholder="Person in Charge full name" oninput="updateManpowerSummary(); refreshEncodedOrganizerDropdowns();" <?= $s5Editable ? '' : 'readonly' ?>></td>
                            <td>
                              <select name="mp_type[]" class="form-control" onchange="updateManpowerSummary()" <?= $s5Editable ? '' : 'disabled' ?>>
                                <option value="faculty">Faculty</option>
                                <option value="staff">Staff</option>
                                <option value="student">Student</option>
                              </select>
                            </td>
                            <td><input type="number" name="mp_member_count[]" class="form-control mp-count-field" value="1" min="0" step="1" oninput="updateManpowerSummary()" <?= $s5Editable ? '' : 'readonly' ?>></td>
                            <td>
                              <?php if ($s5Editable): ?>
                                <button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this); updateManpowerSummary();">✕</button>
                              <?php endif; ?>
                            </td>
                          </tr>
                          <?php else: foreach ($manpower as $m): ?>
                            <tr>
                              <td>
                                <input type="hidden" name="mp_uid[]" value="<?= htmlspecialchars(!empty($m['row_uid']) ? $m['row_uid'] : ('mp_' . (int)$m['id'])) ?>">
                                <select name="mp_role[]" class="form-control" onchange="updateManpowerSummary()" <?= $s5Editable ? '' : 'disabled' ?>>
                                  <?php
                                  $matched = false;
                                  foreach ($manpowerRoles as $optRole):
                                    $isSel = (strcasecmp($m['role'] ?? '', $optRole) === 0 || ($optRole === 'Sound & AVP Support' && in_array($m['role'] ?? '', ['AV Support', 'Sound & AVP Support'])) || ($optRole === 'Tabulators' && in_array($m['role'] ?? '', ['Tabulator', 'Tabulators'])));
                                    if ($isSel) $matched = true;
                                  ?>
                                    <option value="<?= htmlspecialchars($optRole) ?>" <?= $isSel ? 'selected' : '' ?>><?= htmlspecialchars($optRole) ?></option>
                                  <?php endforeach; ?>
                                  <?php if (!$matched && !empty($m['role'])): ?>
                                    <option value="<?= htmlspecialchars($m['role']) ?>" selected><?= htmlspecialchars($m['role']) ?></option>
                                  <?php endif; ?>
                                </select>
                              </td>
                              <td><input type="text" name="mp_person[]" class="form-control mp-person-field" value="<?= htmlspecialchars($m['assigned_person']) ?>" oninput="updateManpowerSummary(); refreshEncodedOrganizerDropdowns();" <?= $s5Editable ? '' : 'readonly' ?>></td>
                              <td>
                                <select name="mp_type[]" class="form-control" onchange="updateManpowerSummary()" <?= $s5Editable ? '' : 'disabled' ?>>
                                  <option value="faculty" <?= $m['type'] == 'faculty' ? 'selected' : '' ?>>Faculty</option>
                                  <option value="staff" <?= $m['type'] == 'staff' ? 'selected' : '' ?>>Staff</option>
                                  <option value="student" <?= $m['type'] == 'student' ? 'selected' : '' ?>>Student</option>
                                </select>
                              </td>
                              <td><input type="number" name="mp_member_count[]" class="form-control mp-count-field" value="<?= (int)($m['member_count'] ?? 1) ?>" min="0" step="1" oninput="updateManpowerSummary()" <?= $s5Editable ? '' : 'readonly' ?>></td>
                              <td>
                                <?php if ($s5Editable): ?>
                                  <button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this); updateManpowerSummary();">✕</button>
                                <?php endif; ?>
                              </td>
                            </tr>
                        <?php endforeach;
                        endif; ?>
                      </tbody>
                    </table>
                  </div>

                  <!-- Manpower Summary Table -->
                  <div class="manpower-summary-wrap" style="margin-top: 24px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; flex-wrap: wrap; gap: 8px;">
                      <h3 style="margin: 0; font-size: 0.95rem; font-weight: 700; color: var(--text-main);">
                        Manpower Summary
                      </h3>
                      <div style="font-size: 0.85rem; font-weight: 600; color: var(--text-main); background: var(--bg-card); border: 1px solid var(--border); padding: 4px 10px; border-radius: 6px;">
                        Total Manpower: <span id="mp-summary-total-headcount" style="font-weight: 700; color: #0284c7;">0</span> <span style="display:none;" id="mp-summary-unique-total">0</span> <span style="font-size: 0.75rem; font-weight: 400; color: var(--text-muted);">(across <span id="mp-summary-lead-count">0</span> committee leads)</span>
                      </div>
                    </div>
                    <div class="dynamic-table" style="background: var(--bg-card); border: 1px solid var(--border); border-radius: 8px; overflow-x: auto;">
                      <!-- Mobile Pagination Bar for Manpower Summary -->
                      <div id="manpower-summary-pagination" class="mp-pagination-wrap" style="display: none;">
                        <div class="mp-pag-row">
                          <button type="button" class="btn btn-outline btn-sm mp-pag-prev" onclick="changeManpowerPage(-1)" disabled>← Prev</button>
                          <div class="mp-pag-info">
                            <span id="mp-pag-indicator" class="mp-pag-indicator">Role 1 of 1</span>
                          </div>
                          <button type="button" class="btn btn-outline btn-sm mp-pag-next" onclick="changeManpowerPage(1)" disabled>Next →</button>
                        </div>
                        <div id="mp-pag-pills" class="mp-pag-pills"></div>
                      </div>

                      <table class="table" id="manpower-summary-table" style="width: 100%; border-collapse: collapse; margin: 0; background: var(--bg-card);">
                        <thead>
                          <tr style="border-bottom: 1px solid var(--border); background: var(--bg-card-elevated);">
                            <th style="padding: 10px 14px; font-size: 0.8rem; font-weight: 600; color: var(--text-muted); text-align: left; background: var(--bg-card-elevated); border-bottom: 1px solid var(--border);">Role / Position</th>
                            <th style="padding: 10px 14px; font-size: 0.8rem; font-weight: 600; color: var(--text-muted); text-align: center; width: 100px; background: var(--bg-card-elevated); border-bottom: 1px solid var(--border);">Faculty</th>
                            <th style="padding: 10px 14px; font-size: 0.8rem; font-weight: 600; color: var(--text-muted); text-align: center; width: 100px; background: var(--bg-card-elevated); border-bottom: 1px solid var(--border);">Staff</th>
                            <th style="padding: 10px 14px; font-size: 0.8rem; font-weight: 600; color: var(--text-muted); text-align: center; width: 100px; background: var(--bg-card-elevated); border-bottom: 1px solid var(--border);">Students</th>
                            <th style="padding: 10px 14px; font-size: 0.8rem; font-weight: 600; color: var(--text-muted); text-align: center; width: 110px; background: var(--bg-card-elevated); border-bottom: 1px solid var(--border);">Total #</th>
                          </tr>
                        </thead>
                        <tbody id="manpower-summary-body" style="background: var(--bg-card);">
                          <tr class="mp-summary-empty">
                            <td colspan="5" style="text-align: center; color: var(--text-muted); font-size: 0.82rem; padding: 14px; background: var(--bg-card);">
                              No manpower assigned yet.
                            </td>
                          </tr>
                        </tbody>
                        <tfoot id="manpower-summary-foot" style="background: var(--bg-card); border-top: 1px solid var(--border);">
                          <tr style="border-top: 1px solid var(--border); background: var(--bg-card); font-weight: 600;">
                            <td style="padding: 10px 14px; font-size: 0.82rem; color: var(--text-main); text-align: left; background: var(--bg-card);">Total</td>
                            <td id="mp-sum-faculty" style="padding: 10px 14px; font-size: 0.82rem; color: var(--text-main); text-align: center; background: var(--bg-card);">0</td>
                            <td id="mp-sum-staff" style="padding: 10px 14px; font-size: 0.82rem; color: var(--text-main); text-align: center; background: var(--bg-card);">0</td>
                            <td id="mp-sum-students" style="padding: 10px 14px; font-size: 0.82rem; color: var(--text-main); text-align: center; background: var(--bg-card);">0</td>
                            <td id="mp-sum-total" style="padding: 10px 14px; font-size: 0.82rem; color: var(--text-main); text-align: center; font-weight: 700; background: var(--bg-card);">0</td>
                          </tr>
                        </tfoot>
                      </table>
                    </div>
                  </div>
                </div>
              </div>
              <div class="nav-btns">
                <button type="button" class="btn btn-outline" onclick="prevStep()">← Back</button>
                <div style="display:flex; gap:10px; align-items:center;">
                  <button type="submit" name="action" value="draft" class="btn btn-outline" formnovalidate onclick="document.getElementById('proposalFormAction').value='draft'; try{serializeEvaluationQuestions();}catch(e){};">💾 Save as Draft</button>
                  <button type="button" class="btn btn-primary" onclick="nextStep()">Next →</button>
                </div>
              </div>
            </div>

            <!-- STEP 6: Schedule & Program / Invitation -->
            <div class="wizard-panel" id="panel-6">
              <?php $s6Flagged = !empty($revisionSections['schedule']);
              $s6Comment = $revisionSections['schedule'] ?? ''; ?>

              <div class="card <?= $s6Flagged ? 'section-flagged' : '' ?>" style="margin-bottom: 20px;">
                <div class="card-header">
                  <h2>📅 Activity Timeline &amp; Calendar Schedule</h2>
                </div>
                <div class="card-body">
                  <div class="step-error-banner" id="err-banner-6">⚠️ Please fill in all schedule and program/invitation fields with valid future dates before continuing.</div>
                  <?php if ($s6Flagged): ?>
                    <div class="reviewer-comment-banner"><span class="rc-icon">⚠️</span>
                      <div><span class="rc-label">Reviewer Comment</span><?= htmlspecialchars($s6Comment) ?></div>
                    </div>
                  <?php endif; ?>

                  <!-- Interactive Calendar Format View -->
                  <div id="schedule-calendar-view-wrap" style="margin-bottom:18px; border:1px solid var(--border, #e2e8f0); border-radius:12px; overflow:hidden; background:var(--bg-card, #ffffff); box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                    <!-- Top Navigation Bar matching Google Calendar UI -->
                    <div class="sched-cal-topbar">
                      <div class="sched-cal-topbar-nav" style="display:flex; align-items:center; gap:12px;">
                        <div style="display:flex; align-items:center; gap:6px;">
                          <button type="button" onclick="shiftScheduleCalendarMonth(-1)" class="cal-nav-btn" title="Previous month" style="width:34px; height:34px; border-radius:50%; border:1px solid var(--border, #e2e8f0); background:var(--bg-card, #ffffff); color:var(--text-muted, #475569); display:inline-flex; align-items:center; justify-content:center; cursor:pointer; font-size:1.1rem; line-height:1; transition:all 0.15s ease;">‹</button>
                          <button type="button" onclick="shiftScheduleCalendarMonth(1)" class="cal-nav-btn" title="Next month" style="width:34px; height:34px; border-radius:50%; border:1.5px solid var(--sti-blue, #0284c7); background:var(--bg-card, #ffffff); color:var(--sti-blue, #0284c7); display:inline-flex; align-items:center; justify-content:center; cursor:pointer; font-size:1.1rem; line-height:1; font-weight:700; transition:all 0.15s ease;">›</button>
                        </div>
                        <h3 id="schedule-calendar-month-label" class="cal-month-title" style="font-size:1.35rem; font-weight:800; color:var(--text-main, #0f172a); margin:0; letter-spacing:-0.3px;">Month Year</h3>
                      </div>

                      <div class="sched-cal-topbar-controls" style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                        <!-- Filter Chips with Category Colored Dots -->
                        <div class="sched-cal-topbar-filters" style="display:flex; gap:4px; background:var(--bg-base, #f8fafc); padding:3px 4px; border-radius:24px; border:1px solid var(--border, #e2e8f0); flex-wrap:wrap;">
                          <button type="button" id="btnSchedFilterAll" class="btn btn-xs btn-primary" onclick="setScheduleCalendarFilter('all')" style="border-radius:20px; padding:3px 10px; font-size:0.75rem; font-weight:600;">All</button>
                          <button type="button" id="btnSchedFilterPrep" class="btn btn-xs btn-outline" onclick="setScheduleCalendarFilter('prep')" style="border-radius:20px; padding:3px 10px; font-size:0.75rem; border:none; color:#92400e; font-weight:600; display:flex; align-items:center; gap:5px;">
                            <span style="display:inline-block; width:7px; height:7px; border-radius:50%; background:#f59e0b;"></span> Prep
                          </button>
                          <button type="button" id="btnSchedFilterMain" class="btn btn-xs btn-outline" onclick="setScheduleCalendarFilter('main')" style="border-radius:20px; padding:3px 10px; font-size:0.75rem; border:none; color:#1e40af; font-weight:600; display:flex; align-items:center; gap:5px;">
                            <span style="display:inline-block; width:7px; height:7px; border-radius:50%; background:#2563eb;"></span> Main Event
                          </button>
                          <button type="button" id="btnSchedFilterSub" class="btn btn-xs btn-outline" onclick="setScheduleCalendarFilter('sub')" style="border-radius:20px; padding:3px 10px; font-size:0.75rem; border:none; color:#5b21b6; font-weight:600; display:flex; align-items:center; gap:5px;">
                            <span style="display:inline-block; width:7px; height:7px; border-radius:50%; background:#8b5cf6;"></span> Sub-Event
                          </button>
                          <button type="button" id="btnSchedFilterTasks" class="btn btn-xs btn-outline" onclick="setScheduleCalendarFilter('tasks')" style="border-radius:20px; padding:3px 10px; font-size:0.75rem; border:none; color:#065f46; font-weight:600; display:flex; align-items:center; gap:5px;">
                            <span style="display:inline-block; width:7px; height:7px; border-radius:50%; background:#10b981;"></span> Faculty Tasks
                          </button>
                        </div>

                        <!-- View Toggle (Calendar / Gantt), Today button & Quick Add shortcuts -->
                        <div class="sched-cal-topbar-actions" style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                          <div style="display:inline-flex; background:var(--bg-base, #f8fafc); padding:3px; border-radius:20px; border:1px solid var(--border, #cbd5e1);">
                            <button type="button" id="btnSchedSubViewCalendar" onclick="setScheduleSubView('calendar')" class="btn btn-xs btn-primary" style="border-radius:16px; padding:4px 10px; font-size:0.75rem; font-weight:600;">📅 Calendar</button>
                            <button type="button" id="btnSchedSubViewGantt" onclick="setScheduleSubView('gantt')" class="btn btn-xs btn-outline" style="border-radius:16px; padding:4px 10px; font-size:0.75rem; font-weight:600; border:none;">📊 Gantt</button>
                          </div>
                          <button type="button" onclick="goToTodayCalendar()" class="cal-today-btn" style="border-radius:20px; padding:6px 16px; border:1px solid var(--border, #cbd5e1); background:var(--bg-card, #ffffff); font-size:0.8rem; font-weight:600; color:var(--text-main, #334155); cursor:pointer; box-shadow:0 1px 2px rgba(0,0,0,0.04); transition:all 0.15s ease;">Today</button>
                          <?php if ($s6Editable): ?>
                            <button type="button" onclick="openAddScheduleEventDialog('', 'task')" class="btn btn-outline btn-sm" style="border-radius:20px; padding:6px 14px; font-size:0.8rem; font-weight:600; display:inline-flex; align-items:center; gap:5px;">📋 + Add Faculty Task</button>
                            <button type="button" onclick="openAddScheduleEventDialog('', 'milestone')" class="btn btn-primary btn-sm" style="border-radius:20px; padding:6px 14px; font-size:0.8rem; font-weight:600; display:inline-flex; align-items:center; gap:5px; background:var(--sti-blue, #003876); border-color:var(--sti-blue, #003876);">📅 + Add Schedule</button>
                          <?php endif; ?>
                        </div>
                      </div>
                    </div>

                    <!-- Calendar Grid Container -->
                    <div id="schedule-calendar-grid" class="schedule-calendar-grid"></div>
                    <!-- Gantt Timeline Container -->
                    <div id="schedule-gantt-wrap" style="display:none; padding:16px; overflow-x:auto;"></div>
                  </div>

                  <!-- Chronological Agenda List (Rendered dynamically below calendar) -->
                  <div id="schedule-agenda-wrap"></div>

                  <!-- Underlying Form Table (Hidden in Calendar Mode, Shown in Table Only Mode) -->
                  <div class="dynamic-table" id="schedule-table-wrap" style="display:none; margin-top:14px;">
                    <table>
                      <thead>
                        <tr>
                          <th>Date</th>
                          <th>Event</th>
                          <th>Venue</th>
                          <th>Responsible Organizer</th>
                          <th></th>
                        </tr>
                      </thead>
                      <tbody id="schedule-body">
                        <?php if (empty($schedules)): ?>
                          <tr>
                            <td><input type="hidden" name="sched_uid[]" value=""><input type="date" name="sched_date[]" class="form-control sched-field" <?= $s6Attr ?> <?= $s6Editable ? 'min="' . $tomorrowManila . '"' : '' ?>></td>
                            <td>
                              <input type="text" name="sched_event[]" class="form-control sched-field" <?= $s6Attr ?>>
                              <input type="hidden" name="sched_type[]" class="sched-type-field" value="main_event">
                            </td>
                            <td><input type="text" name="sched_venue[]" class="form-control sched-field" <?= $s6Attr ?>></td>
                            <td>
                              <select name="sched_organizer[]" class="form-control sched-field sched-organizer-select" data-initial-value="<?= htmlspecialchars($user['name'] ?? '') ?>" <?= $s6Attr ?>>
                                <option value="<?= htmlspecialchars($user['name'] ?? '') ?>"><?= htmlspecialchars($user['name'] ?? 'Select encoded individual...') ?></option>
                              </select>
                            </td>
                            <td>
                              <?php if ($s6Editable): ?>
                                <button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button>
                              <?php endif; ?>
                            </td>
                          </tr>
                          <?php else: foreach ($schedules as $s): ?>
                            <tr>
                              <td><input type="hidden" name="sched_uid[]" value="<?= htmlspecialchars(!empty($s['row_uid']) ? $s['row_uid'] : ('sched_' . (int)$s['id'])) ?>"><input type="date" name="sched_date[]" class="form-control sched-field" value="<?= $s['sched_date'] ?>" <?= $s6Attr ?> <?= $s6Editable ? 'min="' . $tomorrowManila . '"' : '' ?>></td>
                              <td>
                                <input type="text" name="sched_event[]" class="form-control sched-field" value="<?= htmlspecialchars($s['event_name']) ?>" <?= $s6Attr ?>>
                                <input type="hidden" name="sched_type[]" class="sched-type-field" value="<?= htmlspecialchars($s['schedule_type'] ?? 'main_event') ?>">
                              </td>
                              <td><input type="text" name="sched_venue[]" class="form-control sched-field" value="<?= htmlspecialchars($s['venue'] ?? '') ?>" <?= $s6Attr ?>></td>
                              <td>
                                <select name="sched_organizer[]" class="form-control sched-field sched-organizer-select" data-initial-value="<?= htmlspecialchars($s['organizer'] ?? '') ?>" <?= $s6Attr ?>>
                                  <option value="<?= htmlspecialchars($s['organizer'] ?? '') ?>"><?= htmlspecialchars($s['organizer'] ?: 'Select encoded individual...') ?></option>
                                </select>
                              </td>
                              <td>
                                <?php if ($s6Editable): ?>
                                  <button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button>
                                <?php endif; ?>
                              </td>
                            </tr>
                        <?php endforeach;
                        endif; ?>
                      </tbody>
                    </table>
                    <?php if ($s6Editable): ?>
                      <div style="margin-top:10px;">
                        <button type="button" class="btn btn-outline btn-sm" onclick="addRow('schedule')">+ Add Row</button>
                      </div>
                    <?php endif; ?>
                  </div>
                </div>
              </div>

              <!-- Faculty Tasks & Role Assignments Card (Preserved in DOM for Calendar & Form Submission) -->
              <?php $sTaskFlagged = !empty($revisionSections['faculty_tasks']);
              $sTaskComment = $revisionSections['faculty_tasks'] ?? ''; ?>
              <?php if ($sTaskFlagged): ?>
                <div class="reviewer-comment-banner" style="margin-bottom:14px;"><span class="rc-icon">⚠️</span>
                  <div><span class="rc-label">Reviewer Comment (Faculty Tasks)</span><?= htmlspecialchars($sTaskComment) ?></div>
                </div>
              <?php endif; ?>
              <div class="card <?= $sTaskFlagged ? 'section-flagged' : '' ?>" id="faculty-tasks-card" style="display:none;">
                <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                  <h2>📋 Faculty Tasks &amp; Role Assignments</h2>
                  <div style="display:flex; gap:6px; align-items:center;">
                    <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('schedule-calendar-view-wrap')?.scrollIntoView({behavior:'smooth'})" title="View all faculty tasks and deadlines on the unified calendar above">📅 View on Calendar</button>
                    <?php if ($s6Editable): ?>
                      <button type="button" class="btn btn-outline btn-sm" onclick="addRow('faculty-tasks')">+ Add Faculty Task</button>
                    <?php endif; ?>
                  </div>
                </div>
                <div class="card-body">
                  <div class="dynamic-table">
                    <table>
                      <thead>
                        <tr>
                          <th style="min-width: 190px;">Assigned Faculty</th>
                          <th>Assigned Task</th>
                          <th>Contribution</th>
                          <th>Role</th>
                          <th style="min-width: 130px;">Start Date</th>
                          <th style="min-width: 130px;">Target Deadline <span class="text-danger">*</span></th>
                          <th></th>
                        </tr>
                      </thead>
                      <tbody id="faculty-tasks-body">
                        <?php if (empty($ftasks)): ?>
                          <tr>
                            <td>
                              <input type="hidden" name="ft_id[]" value="">
                              <select name="ft_user_id[]" class="form-control ft-user-select" onchange="syncFtName(this)" <?= $s6Attr ?>>
                                <option value="">-- Unassigned / External --</option>
                                <?= renderFacultyTaskOptgroups($facultyDepartmentGroups, $facultyUsers) ?>
                              </select>
                              <input type="text" name="ft_name[]" class="form-control ft-name-field" style="margin-top: 4px; font-size: 0.8rem;" placeholder="External name (if unassigned)" <?= $s6Attr ?>>
                            </td>
                            <td><input type="text" name="ft_task[]" class="form-control ft-field" <?= $s6Attr ?>></td>
                            <td><input type="text" name="ft_contribution[]" class="form-control ft-field" <?= $s6Attr ?>></td>
                            <td><input type="text" name="ft_role[]" class="form-control ft-field" <?= $s6Attr ?>></td>
                            <td><input type="date" name="ft_start_date[]" class="form-control ft-date-field" <?= $s6Attr ?> title="Task Start Date"></td>
                            <td><input type="date" name="ft_due_date[]" class="form-control ft-date-field" <?= $s6Attr ?> title="Target Deadline"></td>
                            <td>
                              <?php if ($s6Editable): ?>
                                <button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button>
                              <?php endif; ?>
                            </td>
                          </tr>
                          <?php else: foreach ($ftasks as $f): ?>
                            <tr>
                              <td>
                                <input type="hidden" name="ft_id[]" value="<?= (int)$f['id'] ?>">
                                <select name="ft_user_id[]" class="form-control ft-user-select" onchange="syncFtName(this)" <?= $s6Attr ?>>
                                  <option value="">-- Unassigned / External --</option>
                                  <?= renderFacultyTaskOptgroups($facultyDepartmentGroups, $facultyUsers, $f['assigned_user_id'] ?? null, $f['faculty_name'] ?? null) ?>
                                </select>
                                <input type="text" name="ft_name[]" class="form-control ft-name-field" style="margin-top: 4px; font-size: 0.8rem;" value="<?= htmlspecialchars($f['faculty_name'] ?? '') ?>" placeholder="External name (if unassigned)" <?= $s6Attr ?>>
                              </td>
                              <td><input type="text" name="ft_task[]" class="form-control ft-field" value="<?= htmlspecialchars($f['task_title'] ?: ($f['assigned_task'] ?? '')) ?>" <?= $s6Attr ?>></td>
                              <td><input type="text" name="ft_contribution[]" class="form-control ft-field" value="<?= htmlspecialchars($f['task_description'] ?: ($f['contribution_desc'] ?? '')) ?>" <?= $s6Attr ?>></td>
                              <td><input type="text" name="ft_role[]" class="form-control ft-field" value="<?= htmlspecialchars($f['role_in_event'] ?? '') ?>" <?= $s6Attr ?>></td>
                              <td><input type="date" name="ft_start_date[]" class="form-control ft-date-field" value="<?= !empty($f['start_date']) ? htmlspecialchars(date('Y-m-d', strtotime($f['start_date']))) : '' ?>" <?= $s6Attr ?> title="Task Start Date"></td>
                              <td><input type="date" name="ft_due_date[]" class="form-control ft-date-field" value="<?= !empty($f['due_date']) ? htmlspecialchars(date('Y-m-d', strtotime($f['due_date']))) : '' ?>" <?= $s6Attr ?> title="Target Deadline"></td>
                              <td>
                                <?php if ($s6Editable): ?>
                                  <button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button>
                                <?php endif; ?>
                              </td>
                            </tr>
                        <?php endforeach;
                        endif; ?>
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>

              <?php $curInvMode = ($activity['invitation_mode'] ?? 'create') === 'upload' ? 'upload' : 'create'; ?>
              <div class="card <?= $s6Flagged ? 'section-flagged' : '' ?>">
                <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                  <h2>✉️ Program Invitation &amp; Flow</h2>
                  <div style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                    <input type="hidden" name="invitation_mode" id="invitation_mode_input" value="<?= $curInvMode ?>">
                    <input type="hidden" id="has_existing_invitation_file" value="<?= !empty($activity['invitation_path']) ? '1' : '0' ?>">
                    <button type="button" id="btnInvModeCreate" class="btn <?= $curInvMode === 'create' ? 'btn-primary' : 'btn-outline' ?> btn-sm" onclick="handleInvitationModeChange('create')">✍️ Create Invitation</button>
                    <button type="button" id="btnInvModeUpload" class="btn <?= $curInvMode === 'upload' ? 'btn-primary' : 'btn-outline' ?> btn-sm" onclick="handleInvitationModeChange('upload')">📤 Upload Invitation</button>
                    <button type="button" id="btnPreviewDigitalInvitation" class="btn btn-outline btn-sm" onclick="openDigitalInvitationPreview()" style="<?= $curInvMode === 'upload' ? 'display:none;' : '' ?>">👁️ Preview Invitation</button>
                    <?php if ($s6Editable): ?>
                      <button type="button" id="btnAddProgramSegment" class="btn btn-outline btn-sm" onclick="addRow('program')" style="<?= $curInvMode === 'upload' ? 'display:none;' : '' ?>">+ Add Segment</button>
                    <?php endif; ?>
                  </div>
                </div>
                <div class="card-body">
                  <div id="invitation-create-mode-wrap" style="<?= $curInvMode === 'upload' ? 'display:none;' : 'display:block;' ?>">
                    <div class="dynamic-table">
                      <table>
                        <thead>
                          <tr>
                            <th>Time</th>
                            <th>Segment</th>
                            <th>Description</th>
                            <th>Person In-Charge</th>
                            <th></th>
                          </tr>
                        </thead>
                        <tbody id="program-body">
                          <?php if (empty($program)): ?>
                            <tr>
                              <td><input type="hidden" name="prog_uid[]" value=""><input type="time" name="prog_time[]" class="form-control prog-field" <?= $s6Attr ?>></td>
                              <td><input type="text" name="prog_segment[]" class="form-control prog-field" <?= $s6Attr ?>></td>
                              <td><input type="text" name="prog_desc[]" class="form-control prog-field" <?= $s6Attr ?>></td>
                              <td><input type="text" name="prog_pic[]" class="form-control prog-field" <?= $s6Attr ?>></td>
                              <td>
                                <?php if ($s6Editable): ?>
                                  <button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button>
                                <?php endif; ?>
                              </td>
                            </tr>
                            <?php else: foreach ($program as $p):
                              $progTime24 = !empty($p['time_slot']) ? (to24HourTime($p['time_slot']) ?? '') : '';
                              $progTimeVal = $progTime24 !== '' ? substr($progTime24, 0, 5) : '';
                            ?>
                              <tr>
                                <td><input type="hidden" name="prog_uid[]" value="<?= htmlspecialchars(!empty($p['row_uid']) ? $p['row_uid'] : ('prog_' . (int)$p['id'])) ?>"><input type="time" name="prog_time[]" class="form-control prog-field" value="<?= htmlspecialchars($progTimeVal) ?>" <?= $s6Attr ?>></td>
                                <td><input type="text" name="prog_segment[]" class="form-control prog-field" value="<?= htmlspecialchars($p['segment']) ?>" <?= $s6Attr ?>></td>
                                <td><input type="text" name="prog_desc[]" class="form-control prog-field" value="<?= htmlspecialchars($p['description'] ?? '') ?>" <?= $s6Attr ?>></td>
                                <td><input type="text" name="prog_pic[]" class="form-control prog-field" value="<?= htmlspecialchars($p['person_ic'] ?? '') ?>" <?= $s6Attr ?>></td>
                                <td>
                                  <?php if ($s6Editable): ?>
                                    <button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button>
                                  <?php endif; ?>
                                </td>
                              </tr>
                          <?php endforeach;
                          endif; ?>
                        </tbody>
                      </table>
                    </div>
                  </div>

                  <?php
                  $existingInvPath = trim((string)($activity['invitation_path'] ?? ''));
                  $existingInvUrl = $existingInvPath !== '' ? (BASE_URL . '/api/document-download.php?activity_id=' . (int)$id . '&type=invitation') : '';
                  $existingInvName = $existingInvPath !== '' ? basename($existingInvPath) : '';
                  $existingInvIsPdf = $existingInvPath !== '' && strtolower(pathinfo($existingInvPath, PATHINFO_EXTENSION)) === 'pdf';
                  ?>
                  <div id="invitation-upload-mode-wrap" style="<?= $curInvMode === 'upload' ? 'display:block;' : 'display:none;' ?> padding:16px; background:var(--bg-base, #f8fafc); border:1px dashed var(--border, #cbd5e1); border-radius:10px;">
                    <input type="hidden" name="remove_invitation" id="inv_remove_file" value="0">
                    <label class="form-label" style="font-weight:700;">📤 Upload Official Event Invitation</label>
                    <p style="font-size:0.82rem; color:var(--text-muted, #64748b); margin:0 0 12px 0;">
                      Upload your prepared event invitation card or program brochure (supports PNG, JPG, JPEG, WEBP, PDF).
                    </p>
                    <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                      <input type="file" name="invitation_file" id="invitation_file" accept=".png,.jpg,.jpeg,.webp,.gif,.pdf" onchange="handleInvitationFileSelect(this)" style="display:none;" <?= $s6Attr ?>>
                      <?php if ($s6Editable): ?>
                        <label for="invitation_file" class="btn btn-outline btn-sm" style="cursor:pointer; display:inline-flex; align-items:center; gap:6px; margin:0; padding:6px 14px; font-weight:600;">
                          📎 Choose Invitation File
                        </label>
                      <?php endif; ?>
                      <div id="inv-selected-file-info" style="display:<?= $existingInvUrl !== '' ? 'inline-flex' : 'none' ?>; align-items:center; gap:8px; font-size:0.84rem; color:var(--text-main, #334155); background:var(--bg-card, #ffffff); border:1px solid var(--border, #cbd5e1); padding:4px 10px; border-radius:6px;">
                        <span id="invitation-selected-filename" style="font-weight:600; max-width:260px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;"><?= htmlspecialchars($existingInvName !== '' ? $existingInvName : 'No file selected') ?></span>
                        <?php if ($existingInvUrl !== ''): ?>
                          <a href="<?= htmlspecialchars($existingInvUrl) ?>" target="_blank" id="inv-view-existing-link" class="btn btn-outline btn-xs" style="padding:2px 8px; font-size:0.75rem; font-weight:600;">Open</a>
                        <?php endif; ?>
                        <?php if ($s6Editable): ?>
                          <button type="button" id="btnRemoveInvitationFile" onclick="clearSelectedInvitationFile()" style="background:none; border:none; color:#ef4444; font-weight:700; cursor:pointer; padding:0 4px; font-size:0.95rem;" title="Remove invitation file" aria-label="Remove invitation file">✕</button>
                        <?php endif; ?>
                      </div>
                    </div>
                    <div id="invitation-upload-preview-wrap" style="display:<?= $existingInvUrl !== '' ? 'block' : 'none' ?>; margin-top:14px; padding:12px; background:var(--bg-card, #ffffff); border:1px solid var(--border, #e2e8f0); border-radius:8px; text-align:center;">
                      <div style="font-size:0.8rem; font-weight:700; color:#15803d; margin-bottom:8px;">✓ Uploaded Invitation Preview</div>
                      <img id="invitation-live-preview-img" src="<?= ($existingInvUrl !== '' && !$existingInvIsPdf) ? htmlspecialchars($existingInvUrl) : '' ?>" alt="Invitation Preview" style="display:<?= ($existingInvUrl !== '' && !$existingInvIsPdf) ? 'block' : 'none' ?>; max-width:100%; max-height:360px; margin:0 auto; border-radius:6px; object-fit:contain;">
                      <iframe id="invitation-live-preview-pdf" src="<?= ($existingInvUrl !== '' && $existingInvIsPdf) ? htmlspecialchars($existingInvUrl) : '' ?>" title="Invitation PDF Preview" style="display:<?= ($existingInvUrl !== '' && $existingInvIsPdf) ? 'block' : 'none' ?>; width:100%; height:360px; border:none; border-radius:6px;"></iframe>
                    </div>
                  </div>
                </div>
              </div>

              <div class="nav-btns">
                <button type="button" class="btn btn-outline" onclick="prevStep()">← Back</button>
                <div style="display:flex; gap:10px; align-items:center;">
                  <button type="submit" name="action" value="draft" class="btn btn-outline" formnovalidate onclick="document.getElementById('proposalFormAction').value='draft'; try{serializeEvaluationQuestions();}catch(e){};">💾 Save as Draft</button>
                  <button type="button" class="btn btn-primary" onclick="nextStep()">Next →</button>
                </div>
              </div>
            </div>

            <!-- STEP 7: Guidelines -->
            <div class="wizard-panel" id="panel-7">
              <?php $s7Flagged = !empty($revisionSections['guidelines']);
              $s7Comment = $revisionSections['guidelines'] ?? ''; ?>
              <div class="card <?= $s7Flagged ? 'section-flagged' : '' ?>">
                <div class="card-header">
                  <h2>📄 Event Guidelines, Judging Criteria &amp; Awards</h2>
                </div>
                <div class="card-body">
                  <div class="step-error-banner" id="err-banner-7">⚠️ Please complete all guidelines sections before continuing.</div>
                  <?php if ($s7Flagged): ?>
                    <div class="reviewer-comment-banner"><span class="rc-icon">⚠️</span>
                      <div><span class="rc-label">Reviewer Comment</span><?= htmlspecialchars($s7Comment) ?></div>
                    </div>
                  <?php endif; ?>
                  <div class="form-group">
                    <label class="form-label">Mechanics / Guidelines <span class="text-danger">*</span></label>
                    <textarea name="guidelines_mechanics" id="f7_mechanics" class="form-control" style="min-height:100px" <?= $s7Attr ?>><?= htmlspecialchars($guidelines['mechanics'] ?? '') ?></textarea>
                    <span class="field-error" id="e_mechanics">Mechanics are required.</span>
                  </div>

                  <!-- Combined Judging Criteria & Scoring System in List Format -->
                  <div class="form-group" style="margin-top:16px; padding:16px; background:var(--bg-base, #f8fafc); border:1px solid var(--border, #e2e8f0); border-radius:10px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
                      <div>
                        <label class="form-label" style="margin-bottom:2px; font-weight:700;">Combined Judging Criteria &amp; Scoring System (List Format) <span class="text-danger">*</span></label>
                        <div style="font-size:0.78rem; color:var(--text-muted, #64748b);">Add each criterion and its corresponding percentage weight or point score in list format.</div>
                      </div>
                      <div style="display:flex; align-items:center; gap:8px;">
                        <span id="combined-criteria-total-badge" style="font-size:0.76rem; font-weight:700; background:#e0f2fe; color:#0369a1; padding:4px 10px; border-radius:999px;">List Format Active</span>
                        <?php if ($s7Editable): ?>
                          <button type="button" class="btn btn-outline btn-sm" onclick="addCriteriaListRow('', '')">+ Add Criterion</button>
                        <?php endif; ?>
                      </div>
                    </div>
                    <div class="dynamic-table criteria-table-wrap" style="margin-bottom:10px;">
                      <table>
                        <thead>
                          <tr>
                            <th style="width:44px; text-align:center;">No.</th>
                            <th>Judging Criterion (List Item)</th>
                            <th style="width:170px;">Scoring Weight / Points</th>
                            <th style="width:44px;"></th>
                          </tr>
                        </thead>
                        <tbody id="combined-criteria-list-body"></tbody>
                      </table>
                    </div>
                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(240px, 1fr)); gap:12px;">
                      <div>
                        <label class="form-label" style="font-size:0.78rem;">Formatted Criteria List <span class="text-danger">*</span></label>
                        <textarea name="guidelines_criteria" id="f7_criteria" class="form-control" rows="3" <?= $s7Attr ?>><?= htmlspecialchars($guidelines['criteria'] ?? '') ?></textarea>
                        <span class="field-error" id="e_criteria">Criteria for judging are required.</span>
                      </div>
                      <div>
                        <label class="form-label" style="font-size:0.78rem;">Scoring System Breakdown <span class="text-danger">*</span></label>
                        <textarea name="guidelines_scoring" id="f7_scoring" class="form-control" rows="3" <?= $s7Attr ?>><?= htmlspecialchars($guidelines['scoring_system'] ?? '') ?></textarea>
                        <span class="field-error" id="e_scoring">Scoring system is required.</span>
                      </div>
                    </div>
                  </div>

                  <!-- Combined Regular Awards & Special Awards -->
                  <div class="form-grid" style="margin-top:16px;">
                    <div class="form-group">
                      <label class="form-label">Regular Awards <span style="font-size:0.78rem; font-weight:normal; color:var(--text-muted);">(Included alongside Special Awards)</span></label>
                      <textarea name="guidelines_regular_awards" id="f7_regular_awards" class="form-control" rows="3" placeholder="e.g.&#10;1. Champion / 1st Place&#10;2. 1st Runner-Up&#10;3. 2nd Runner-Up" <?= $s7Attr ?>><?= htmlspecialchars($guidelines['regular_awards'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group">
                      <label class="form-label">Special Awards <span class="text-danger">*</span></label>
                      <textarea name="guidelines_awards" id="f7_awards" class="form-control" rows="3" <?= $s7Attr ?>><?= htmlspecialchars($guidelines['special_awards'] ?? '') ?></textarea>
                      <span class="field-error" id="e_awards">Special awards are required.</span>
                    </div>
                  </div>

                  <!-- Upload Section / Attachment Feature for Judging Mechanics, Scoring Systems, and Awards -->
                  <div class="form-group" style="margin-top:14px; padding:14px 16px; background:var(--bg-base, #f8fafc); border:1px dashed var(--border, #cbd5e1); border-radius:8px;">
                    <label class="form-label" style="font-weight:700;">📎 Upload Judging Mechanics, Scoring System &amp; Awards Attachment <span style="font-size:0.8rem; font-weight:normal; color:var(--text-muted);">(Optional)</span></label>
                    <?php if (!empty($guidelines['attachment_path'])): ?>
                      <div style="margin-bottom:8px;">
                        <a href="<?= BASE_URL ?>/api/document-download.php?activity_id=<?= (int)$id ?>&type=guidelines" target="_blank" class="btn btn-outline btn-sm">📎 View Current Mechanics / Scoring Attachment</a>
                      </div>
                    <?php endif; ?>
                    <input type="file" name="guidelines_attachment" id="f7_guidelines_attachment" class="form-control" accept=".pdf,.doc,.docx,.png,.jpg,.jpeg,.webp" <?= $s7Attr ?>>
                  </div>
                </div>
              </div>
              <div class="nav-btns">
                <button type="button" class="btn btn-outline" onclick="prevStep()">← Back</button>
                <div style="display:flex; gap:10px; align-items:center;">
                  <button type="submit" name="action" value="draft" class="btn btn-outline" formnovalidate onclick="document.getElementById('proposalFormAction').value='draft'; try{serializeEvaluationQuestions();}catch(e){};">💾 Save as Draft</button>
                  <button type="button" class="btn btn-primary" onclick="nextStep()">Next: Evaluation &amp; KPI →</button>
                </div>
              </div>
            </div>

            <!-- STEP 8: Key Performance Indicators & Evaluation -->
            <div class="wizard-panel" id="panel-8">
              <!-- SECTION 1: Key Performance Indicators -->
              <?php $s8Flagged = !empty($revisionSections['kpi']);
              $s8Comment = $revisionSections['kpi'] ?? ''; ?>
              <div class="card <?= $s8Flagged ? 'section-flagged' : '' ?>" id="kpi-table-card">
                <div class="card-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
                  <h2 style="margin: 0; font-size: 1.15rem; display: flex; align-items: center; gap: 8px;">
                    📈 Key Performance Indicators
                  </h2>
                  <?php if ($s8Editable): ?>
                    <button type="button" class="btn btn-outline btn-sm" id="btn-add-kpi" onclick="addKpiRow()">+ Add KPI</button>
                  <?php endif; ?>
                </div>
                <div class="card-body" style="padding: 20px;">
                  <?php if ($s8Flagged): ?>
                    <div class="reviewer-comment-banner" style="margin-bottom: 16px;"><span class="rc-icon">⚠️</span>
                      <div><span class="rc-label">Reviewer Comment</span><?= htmlspecialchars($s8Comment) ?></div>
                    </div>
                  <?php endif; ?>

                  <!-- Mobile Pagination Bar for KPI -->
                  <div id="kpi-pagination" class="kpi-pagination-wrap" style="display: none;">
                    <div class="kpi-pag-row">
                      <button type="button" class="btn btn-outline btn-sm kpi-pag-prev" onclick="changeKpiPage(-1)" disabled>← Prev</button>
                      <div class="kpi-pag-info">
                        <span id="kpi-pag-indicator" class="kpi-pag-indicator">KPI 1 of 1</span>
                      </div>
                      <button type="button" class="btn btn-outline btn-sm kpi-pag-next" onclick="changeKpiPage(1)" disabled>Next →</button>
                    </div>
                    <div id="kpi-pag-pills" class="kpi-pag-pills"></div>
                  </div>

                  <div class="dynamic-table" style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; overflow-x: auto;">
                    <table class="table" style="margin: 0; width: 100%; border-collapse: collapse; background: #ffffff;">
                      <thead>
                        <tr style="border-bottom: 1px solid #e2e8f0; background: #f8fafc;">
                          <th class="kpi-th-num" style="display:none; width: 0; padding: 0;"></th>
                          <th style="padding: 10px 12px; font-size: 0.8rem; font-weight: 600; color: #475569;">Criteria / Indicator</th>
                          <th style="padding: 10px 12px; font-size: 0.8rem; font-weight: 600; color: #475569;">Target Metric</th>
                          <th style="padding: 10px 12px; font-size: 0.8rem; font-weight: 600; color: #475569;">Evaluation Method</th>
                          <th style="width: 70px; text-align: center; padding: 10px 12px; font-size: 0.8rem; font-weight: 600; color: #475569;"></th>
                        </tr>
                      </thead>
                      <tbody id="kpi-body">
                        <?php if (empty($kpis)): ?>
                          <tr>
                            <td class="kpi-cell-num"><span class="kpi-mobile-num">KPI #1</span></td>
                            <td class="kpi-cell-indicator" style="padding: 10px 12px;">
                              <label class="kpi-mobile-lbl">Criteria / Indicator</label>
                              <input type="hidden" name="kpi_uid[]" value="">
                              <input type="text" name="kpi_indicator[]" class="form-control kpi-field" placeholder="e.g. Number of Attendees" <?= $s8Attr ?>>
                            </td>
                            <td class="kpi-cell-target" style="padding: 10px 12px;">
                              <label class="kpi-mobile-lbl">Target Metric</label>
                              <input type="text" name="kpi_target[]" class="form-control kpi-field" placeholder="e.g. 500 Participants" <?= $s8Attr ?>>
                            </td>
                            <td class="kpi-cell-method" style="padding: 10px 12px;">
                              <label class="kpi-mobile-lbl">Evaluation Method</label>
                              <input type="text" name="kpi_method[]" class="form-control kpi-field" placeholder="e.g. Attendance Sheet" <?= $s8Attr ?>>
                            </td>
                            <td class="kpi-cell-action" style="text-align: center; padding: 10px 12px; vertical-align: middle;">
                              <?php if ($s8Editable): ?>
                                <button type="button" class="btn btn-outline btn-sm btn-delete-kpi" onclick="removeKpiRow(this)" title="Delete KPI" disabled style="padding: 4px 8px; color: #ef4444; border-color: #fca5a5; line-height: 1; opacity: 0.4; cursor: not-allowed;">✕</button>
                              <?php endif; ?>
                            </td>
                          </tr>
                          <?php else: foreach ($kpis as $kIdx => $k):
                            $indVal = !empty($k['indicator']) ? $k['indicator'] : ($k['criteria'] ?? '');
                            $targetVal = !empty($k['target_metric']) ? $k['target_metric'] : (!empty($k['rating']) ? 'Rating: ' . $k['rating'] : '');
                            $methodVal = !empty($k['evaluation_method']) ? $k['evaluation_method'] : ((!empty($k['criteria']) || !empty($k['rating'])) ? 'Student Evaluation' : '');
                          ?>
                            <tr>
                              <td class="kpi-cell-num"><span class="kpi-mobile-num">KPI #<?= ($kIdx + 1) ?></span></td>
                              <td class="kpi-cell-indicator" style="padding: 10px 12px;">
                                <label class="kpi-mobile-lbl">Criteria / Indicator</label>
                                <input type="hidden" name="kpi_uid[]" value="<?= htmlspecialchars(!empty($k['row_uid']) ? $k['row_uid'] : ('kpi_' . (int)$k['id'])) ?>">
                                <input type="text" name="kpi_indicator[]" class="form-control kpi-field" value="<?= htmlspecialchars($indVal) ?>" placeholder="e.g. Number of Attendees" <?= $s8Attr ?>>
                              </td>
                              <td class="kpi-cell-target" style="padding: 10px 12px;">
                                <label class="kpi-mobile-lbl">Target Metric</label>
                                <input type="text" name="kpi_target[]" class="form-control kpi-field" value="<?= htmlspecialchars($targetVal) ?>" placeholder="e.g. 500 Participants" <?= $s8Attr ?>>
                              </td>
                              <td class="kpi-cell-method" style="padding: 10px 12px;">
                                <label class="kpi-mobile-lbl">Evaluation Method</label>
                                <input type="text" name="kpi_method[]" class="form-control kpi-field" value="<?= htmlspecialchars($methodVal) ?>" placeholder="e.g. Attendance Sheet" <?= $s8Attr ?>>
                              </td>
                              <td class="kpi-cell-action" style="text-align: center; padding: 10px 12px; vertical-align: middle;">
                                <?php if ($s8Editable): ?>
                                  <button type="button" class="btn btn-outline btn-sm btn-delete-kpi" onclick="removeKpiRow(this)" title="Delete KPI" style="padding: 4px 8px; color: #ef4444; border-color: #fca5a5; line-height: 1;" <?= count($kpis) <= 1 ? 'disabled style="padding: 4px 8px; color: #ef4444; border-color: #fca5a5; line-height: 1; opacity: 0.4; cursor: not-allowed;"' : '' ?>>✕</button>
                                <?php endif; ?>
                              </td>
                            </tr>
                        <?php endforeach;
                        endif; ?>
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>

              <!-- SECTION 2: AI-Generated Evaluation Tool -->
              <div class="card <?= $s8Flagged ? 'section-flagged' : '' ?>" id="ai-evaluation-tool-card" style="margin-top: 20px;">
                <div class="card-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
                  <h2 style="margin: 0; font-size: 1.15rem; display: flex; align-items: center; gap: 8px;">
                    🤖 AI-Generated Evaluation Tool
                  </h2>
                  <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                    <span id="evalStatusBadge">
                      <span id="evalStatusIndicator"></span> <span id="evalStatusText">Empty</span>
                    </span>
                    <?php if ($s8Editable): ?>
                      <button type="button" class="btn btn-outline btn-sm" id="btn-regenerate-eval" onclick="regenerateEvaluationWithAi(true)" style="font-size: 0.8rem; padding: 6px 12px; display: inline-flex; align-items: center; gap: 4px; height:auto; line-height:1.2;">
                        ↻ Regenerate with AI
                      </button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-outline btn-sm" onclick="openPreviewModal()" style="font-size: 0.8rem; padding: 6px 12px; display: inline-flex; align-items: center; gap: 4px; height:auto; line-height:1.2;">
                      👁 Preview Tool
                    </button>
                  </div>
                </div>
                <div class="card-body" style="padding: 24px; display: flex; flex-direction: column; gap: 16px;">

                  <!-- Needs Update Notice -->
                  <div id="evalChangeNotice" class="alert alert-warning" style="display:none; flex-direction:column; gap:8px; font-size:0.8rem; padding:10px 14px; margin-bottom:4px; border-radius:6px; border-left: 4px solid #d97706; background: #fffbeb;">
                    <div>⚠️ <strong>Your activity details have changed.</strong> The evaluation questions may need to be updated.</div>
                    <div style="display:flex; gap:8px; margin-top:4px;">
                      <button type="button" class="btn btn-outline btn-sm" onclick="dismissEvalChangeNotice()" style="padding: 3px 10px; font-size: 0.75rem; height:auto; line-height:1.2; background:#fff; border:1px solid #d97706; color:#d97706;">Keep Current</button>
                      <button type="button" class="btn btn-primary btn-sm" onclick="regenerateEvaluationWithAi(true)" style="padding: 3px 10px; font-size: 0.75rem; height:auto; line-height:1.2; background: #d97706; border: none; color: white;">Regenerate with AI</button>
                    </div>
                  </div>

                  <div class="step-error-banner" id="err-banner-8" style="display:none; margin-bottom:4px; padding:10px 12px; border-radius:6px; background:#f8d7da; color:#842029; border:1px solid #f5c2c7; font-size:.8rem;">⚠️ Please review evaluation questions and enter a valid evaluation form link.</div>
                  <div class="step-error-banner" id="err-banner-eval-side" style="display:none; margin-bottom:4px; padding:10px 12px; border-radius:6px; background:#f8d7da; color:#842029; border:1px solid #f5c2c7; font-size:.8rem;">⚠️ Please review and fix evaluation questions.</div>

                  <!-- AI Generation Loading & Status -->
                  <div id="evalGenStatus" style="display:none; margin-bottom:4px; padding:10px 14px; border-radius:6px; font-size:.85rem;"></div>

                  <div class="info-alert" style="margin-bottom: 4px;">
                    Review and customize the evaluation questions below, or click <strong>Create Google Form</strong> to generate your survey link.
                  </div>

                  <!-- Hidden JSON field -->
                  <input type="hidden" name="evaluation_questions" id="f10_evaluation_questions">

                  <!-- Questions list container -->
                  <div id="eval-questions-list" style="display: flex; flex-direction: column; gap: 8px;">
                    <!-- Dynamically populated -->
                  </div>

                  <?php if ($s8Editable): ?>
                    <button type="button" class="btn btn-outline btn-sm btn-add-manual-q" onclick="addManualQuestion()" style="align-self: flex-start;">
                      + Add Question
                    </button>
                  <?php endif; ?>

                  <!-- Google Forms Evaluation Link section -->
                  <div style="margin-top: 10px; padding-top: 16px; border-top: 1px solid var(--border, #e2e8f0);">
                    <label class="form-label" style="font-weight: 600;">Google Forms Evaluation Link <span class="text-danger">*</span></label>
                    <div style="display:flex; gap:10px; align-items:flex-start; flex-wrap:wrap;">
                      <div style="flex:1; min-width:240px;">
                        <input type="url" name="eval_form_link" id="f9_eval_form_link" class="form-control" placeholder="https://forms.gle/..." required value="<?= htmlspecialchars($activity['evaluation_method'] ?? '') ?>" <?= $s8Attr ?>>
                      </div>
                      <?php if ($s8Editable): ?>
                        <button type="button" class="btn btn-outline" id="btnCreateGoogleForm" onclick="handleCreateGoogleForm()" style="white-space:nowrap; display:inline-flex; align-items:center; gap:6px; height:42px; font-weight:500;">
                          <span id="btnCreateGoogleFormSpinner" class="spinner-border" style="display:none; width:0.9rem; height:0.9rem;"></span>
                          <span id="btnCreateGoogleFormText">Create Google Form</span>
                        </button>
                      <?php endif; ?>
                    </div>
                    <div id="googleFormStatusMessage" style="display:none; margin-top:8px; font-size:0.85rem; padding:8px 12px; border-radius:6px;"></div>
                    <span class="field-error" id="e_eval_form_link">A valid evaluation form link is required.</span>
                    <small style="color:var(--text-muted);display:block;margin-top:4px;">Required for attendees to provide feedback post-event. You can create one from AI questions or paste your own.</small>
                  </div>

                  <!-- SCHEDULE CONFLICT BANNER (Step 9 review) -->
                  <div id="scheduleConflictBannerStep9" style="display:none; margin-top:16px; padding:16px 20px; border-radius:10px; background:linear-gradient(135deg,#fff5f5 0%,#fed7d7 100%); border:1px solid #feb2b2; border-left:6px solid #e53e3e; color:#742a2a;">
                    <div class="scu-heading" style="display:flex;align-items:center;gap:8px;margin-bottom:8px;"></div>
                    <p class="scu-msg" style="font-size:.875rem;margin-bottom:10px;line-height:1.4;font-weight:500;"></p>
                    <div class="scu-alt-wrap" style="display:none;margin-bottom:10px;">
                      <div style="font-size:.85rem;font-weight:700;margin-bottom:8px;color:#9b2c2c;">🤖 AI-Suggested Alternative Slots:</div>
                      <div class="scu-alt-list" style="display:flex;flex-direction:column;gap:8px;"></div>
                    </div>
                    <div class="scu-advisory-wrap" style="display:none;margin-bottom:10px;"></div>
                    <div class="scu-debug-wrap" style="display:none;"></div>
                    <div style="margin-bottom:8px;">
                      <button type="button" class="btn btn-sm btn-outline-danger" id="scuStep9ResolveBtn" style="border-radius:6px;font-weight:600;font-size:0.8rem;">
                        View Conflict &amp; AI Suggestions
                      </button>
                    </div>
                    <div class="scu-footer" style="font-size:.75rem;font-style:italic;color:inherit;border-top:1px dashed rgba(0,0,0,.15);padding-top:8px;">* Submission is blocked only when a real venue conflict is detected.</div>
                  </div>

                </div>
              </div>
              <div class="nav-btns">
                <button type="button" class="btn btn-outline" onclick="prevStep()">← Back</button>
                <div class="flex gap-2" style="align-items:center;">
                  <button type="submit" name="action" value="draft" class="btn btn-outline" formnovalidate onclick="document.getElementById('proposalFormAction').value='draft'; try{serializeEvaluationQuestions();}catch(e){};">💾 Save as Draft</button>
                  <?php if ($activity['status'] === 'draft' && $isOwner): ?>
                    <button type="button" class="btn btn-danger" onclick="confirmDeleteDraft(<?= (int)$id ?>, '<?= htmlspecialchars(addslashes($activity['title']), ENT_QUOTES) ?>')">🗑️ Delete Draft</button>
                  <?php endif; ?>
                  <?php if ($isOwner): ?>
                    <button type="submit" name="action" value="submit" class="btn btn-primary" id="submitBtn" onclick="document.getElementById('proposalFormAction').value='submit'; try{serializeEvaluationQuestions();}catch(e){};"><?= ($activity['status'] === 'returned_for_revision') ? '🚀 Resubmit for Approval' : '🚀 Submit for Approval' ?></button>
                  <?php else: ?>
                    <button type="button" class="btn btn-secondary" disabled title="Only the Proposal Owner can submit this proposal for formal approval" style="cursor:not-allowed; opacity:0.75; display:inline-flex; align-items:center; gap:6px;">
                      🔒 Owner Submission Only
                    </button>
                  <?php endif; ?>
                </div>
              </div>
            </div>

          </div> <!-- Close proposal-wizard-container -->
        </div> <!-- Close proposal-layout-grid -->

      </form>
    </div>
  </div>

  <script>
    const todayManila = <?= json_encode($todayManila) ?>;
    const tomorrowManila = <?= json_encode($tomorrowManila) ?>;
    const sem1Label = <?= json_encode($dynSem['sem1_label'] ?? '1st Semester') ?>;
    const sem1Months = <?= json_encode($dynSem['sem1_months'] ?? 'Aug–Dec') ?>;
    const sem2Label = <?= json_encode($dynSem['sem2_label'] ?? '2nd Semester') ?>;
    const sem2Months = <?= json_encode($dynSem['sem2_months'] ?? 'Jan–June') ?>;
    const isS1Editable = <?= json_encode($s1Editable) ?>;
    const isS2Editable = <?= json_encode($s2Editable) ?>;
    const isS3Editable = <?= json_encode($s3Editable) ?>;
    const isS4Editable = <?= json_encode($s4Editable) ?>;
    const isS5Editable = <?= json_encode($s5Editable) ?>;
    const isS6Editable = <?= json_encode($s6Editable) ?>;
    const isS7Editable = <?= json_encode($s7Editable) ?>;
    const isS8Editable = <?= json_encode($s8Editable) ?>;
    const hasExistingPoster = <?= !empty($activity['poster_path']) ? 'true' : 'false' ?>;
    let questionsList = <?= json_encode(!empty($activity['evaluation_questions']) ? (json_decode($activity['evaluation_questions'], true) ?: []) : []) ?>;
    window.questionsList = questionsList;
    window.renderQuestions = renderQuestions;
    window.serializeEvaluationQuestions = serializeEvaluationQuestions;
    let currentStep = 1;
    window.currentStep = 1;
    const totalSteps = 8;
    let maxUnlocked = totalSteps;
    const flaggedSteps = <?= json_encode($flaggedSteps) ?>;

    // Floor Plan Requirement Modal & Navigation
    function openFloorPlanRequirementModal() {
      const modal = document.getElementById('floorPlanRequirementModal');
      if (!modal) return;
      modal.removeAttribute('aria-hidden');
      modal.setAttribute('aria-modal', 'true');
      const curChoice = document.getElementById('floor_plan_required')?.value || 'yes';
      const btnYes = document.getElementById('btnFpModalYes');
      const btnNo = document.getElementById('btnFpModalNo');
      if (curChoice === 'no') {
        if (btnNo) {
          btnNo.classList.add('btn-primary');
          btnNo.classList.remove('btn-outline');
        }
        if (btnYes) {
          btnYes.classList.add('btn-outline');
          btnYes.classList.remove('btn-primary');
        }
      } else {
        if (btnYes) {
          btnYes.classList.add('btn-primary');
          btnYes.classList.remove('btn-outline');
        }
        if (btnNo) {
          btnNo.classList.add('btn-outline');
          btnNo.classList.remove('btn-primary');
        }
      }
      modal.style.display = 'block';
      modal.classList.add('show');
    }

    function closeFloorPlanRequirementModal() {
      const modal = document.getElementById('floorPlanRequirementModal');
      if (modal) {
        if (document.activeElement && modal.contains(document.activeElement)) {
          document.activeElement.blur();
        }
        modal.style.display = 'none';
        modal.classList.remove('show');
        modal.setAttribute('aria-hidden', 'true');
        modal.removeAttribute('aria-modal');
      }
    }

    function handleFloorPlanChoice(choice) {
      closeFloorPlanRequirementModal();
      const fpInput = document.getElementById('floor_plan_required');
      if (fpInput) {
        fpInput.value = choice;
      }
      if (typeof toggleFloorPlanRequirement === 'function') {
        toggleFloorPlanRequirement(choice);
      }
      if (choice === 'no') {
        // Automatically skip Step 4 and navigate directly to Step 5
        showStep(5);
      } else {
        // Open Step 4
        showStep(4);
      }
    }

    window.openFloorPlanRequirementModal = openFloorPlanRequirementModal;
    window.closeFloorPlanRequirementModal = closeFloorPlanRequirementModal;
    window.handleFloorPlanChoice = handleFloorPlanChoice;

    function toggleFloorPlanRequirement(val) {
      const iface = document.getElementById('floor-plan-interface-wrap');
      const errBanner = document.getElementById('err-banner-4');
      const wrap = document.getElementById('fp-canvas-invalid-wrap');
      if (val === 'no') {
        if (iface) iface.style.display = 'none';
        if (errBanner) errBanner.style.display = 'none';
        if (wrap) wrap.classList.remove('fp-canvas-invalid');
        const notesErr = document.getElementById('e_floor_plan_notes');
        if (notesErr) notesErr.style.display = 'none';
        const notesEl = document.getElementById('f3_floor_plan_notes');
        if (notesEl) notesEl.classList.remove('is-invalid');
      } else {
        if (iface) iface.style.display = 'block';
      }
    }
    window.toggleFloorPlanRequirement = toggleFloorPlanRequirement;

    // Step Navigation
    function showStep(n) {
      document.querySelectorAll('.wizard-panel').forEach(p => p.classList.remove('active'));
      document.querySelectorAll('.wizard-step').forEach((s, i) => {
        s.classList.remove('active', 'done');
        if (i + 1 < n) s.classList.add('done');
        if (i + 1 === n) s.classList.add('active');
      });
      const activeStepEl = document.querySelector(`.wizard-step[data-step="${n}"]`);
      if (activeStepEl && typeof activeStepEl.scrollIntoView === 'function') {
        const wizardContainer = document.getElementById('wizardSteps');
        if (wizardContainer && wizardContainer.scrollWidth > wizardContainer.clientWidth) {
          activeStepEl.scrollIntoView({
            behavior: 'smooth',
            block: 'nearest',
            inline: 'center'
          });
        }
      }
      document.getElementById('panel-' + n).classList.add('active');
      currentStep = n;
      window.currentStep = n;
      if (n === 4 && typeof window.fpApplyFitToScreen === 'function') {
        requestAnimationFrame(() => window.fpApplyFitToScreen());
      }
      if (n === 6) {
        if (typeof window.renderScheduleTimelineCalendar === 'function') {
          window.renderScheduleTimelineCalendar();
        } else if (typeof renderScheduleTimelineCalendar === 'function') {
          renderScheduleTimelineCalendar();
        }
      }
      if (n === 9 && typeof syncKpiSectionTables === 'function') {
        syncKpiSectionTables();
      }
      window.scrollTo({
        top: 0,
        behavior: 'smooth'
      });
    }
    window.showStep = showStep;

    function nextStep() {
      if (!validateStep(currentStep)) return;

      // Intercept Step 3 -> Step 4 transition to prompt for physical floor plan requirement
      if (currentStep === 3) {
        openFloorPlanRequirementModal();
        return;
      }
      if (currentStep < totalSteps) showStep(currentStep + 1);
    }

    function prevStep() {
      if (currentStep === 5) {
        const fpInput = document.getElementById('floor_plan_required');
        if (fpInput && (fpInput.value === 'no' || fpInput.value === '0')) {
          // Skip Step 4 on backward navigation when floor plan is not required
          showStep(3);
          return;
        }
      }
      if (currentStep > 1) showStep(currentStep - 1);
    }

    document.querySelectorAll('.wizard-step').forEach(s => {
      s.addEventListener('click', () => {
        const target = parseInt(s.dataset.step);
        if (target > currentStep && !validateStep(currentStep)) return;
        showStep(target);
      });
    });

    // Mark flagged steps in the wizard indicator
    flaggedSteps.forEach(n => {
      const stepEl = document.querySelector(`.wizard-step[data-step="${n}"]`);
      if (stepEl) stepEl.classList.add('flagged');
    });

    // Auto-navigate to the first flagged step
    if (flaggedSteps.length > 0) showStep(flaggedSteps[0]);

    // Validation Helpers
    function isGibberishToken(token) {
      token = token.replace(/^[ \t\n\r\v,.:;!?"'()[\]{}/*\-+=@#$%^&<>~`|]+|[ \t\n\r\v,.:;!?"'()[\]{}/*\-+=@#$%^&<>~`|]+$/g, '');
      if (token.length < 3) return false;

      // If token has no letters at all (pure numbers, time like '8:00', '100%', '10,000'), not gibberish
      if (!/[A-Za-z]/.test(token)) return false;

      // Allow standard alphanumeric codes/course codes (e.g. 'CS101', 'ITE314', 'GE102', 'ACT-101')
      if (/^[A-Za-z]{2,5}-?\d{1,4}[A-Za-z]?$/i.test(token)) return false;

      // Allow ordinal numbers (e.g. '1st', '2nd', '3rd', '4th')
      if (/^\d+(st|nd|rd|th)$/i.test(token)) return false;

      // Allow standard measurement, paper, volume, duration and package units attached to numbers
      // (e.g. '220gsm', '500ml', '10kg', '250g', '50pcs', '1080p', '100m', '30fps', '60hz', '32gb', '500mb', '100w')
      if (/^\d+(\.\d+)?(gsm|kg|g|mg|lbs?|oz|ml|l|cm|mm|m|km|in|ft|yd|pcs?|pk|pks|box|boxes|sets?|rolls?|packs?|px|pt|dpi|kb|mb|gb|tb|hz|khz|mhz|ghz|fps|k|v|w|kw|a|ma|rpm|php|usd|eur|gbp)$/i.test(token)) {
        return false;
      }

      // Allow all-uppercase abbreviations up to 6 characters and common pluralized acronyms (e.g. 'JPCS', 'AWS', 'STI', 'PDRRMC', 'SSG', 'UNESCO', 'SDGs', 'KPIs')
      if (/^[A-Z]{2,6}s?$/.test(token)) return false;

      // For compound words separated by hyphens, slashes, or underscores (e.g. 'Pitch/Presentation', 'world-class', 'Input/Output', 'peer-to-peer', 'and/or'),
      // evaluate each component individually so letters are not concatenated across word boundaries.
      if (/[\-\/\\_]/.test(token)) {
        const subTokens = token.split(/[\-\/\\_]+/).map(p => p.trim()).filter(p => p.length > 0);
        for (const sub of subTokens) {
          const subClean = sub.replace(/^[\s,.:;!?"'()[\]{}/*\-+=@#$%^&<>~`|]+|[\s,.:;!?"'()[\]{}/*\-+=@#$%^&<>~`|]+$/g, '');
          if (subClean.length >= 3 && isGibberishToken(subClean)) {
            return true;
          }
        }
        return false;
      }

      const lower = token.toLowerCase();
      // Extract letter portion for checks when numbers or symbols are appended (e.g. 'fsdfsd123', 'asdd99')
      const letters = lower.replace(/[^a-z]/g, '');

      // 1. Must contain at least one vowel (a, e, i, o, u, y) if length of letters >= 3.
      // If only 'y' is present (no a, e, i, o, u) and length >= 6, it is gibberish unless whitelisted (e.g. 'rhythm', 'rhythms').
      if (letters.length >= 3 && !/[aeiouy]/.test(letters)) {
        return true;
      }
      if (letters.length >= 6 && !/[aeiou]/.test(letters)) {
        const yWhitelist = ['rhythm', 'rhythms'];
        if (!yWhitelist.includes(letters)) return true;
      }

      // 2. Obvious keyboard walks / mashing runs (3+ char runs)
      if (/asdf|fdsa|qwerty|ytrewq|zxcvb|bvcxz|hjkl|lkjh|qwer|rewq|ghjk|kjhg|dfgh|fghj|poiuy/i.test(lower)) {
        return true;
      }

      // 3. Repeated characters: 3+ identical characters (e.g. 'aaa', 'zzz') or repeated pairs (e.g. 'asdasd', 'fsdfsd')
      if (/(.)\1{2,}/i.test(lower)) return true;
      if (/(.{2,3})\1{2,}/i.test(letters)) {
        return true;
      }

      // 4. Consecutive consonants: 5+ consecutive consonants in a word (unless whitelisted)
      const consonants = 'bcdfghjklmnpqrstvwxz'; // exclude y as semi-vowel
      if (new RegExp('[' + consonants + ']{5,}', 'i').test(letters)) {
        const whitelist = ['angst', 'strengths', 'twelfths', 'catchphrase', 'knights', 'lengths', 'birthplace', 'instinct', 'abstract', 'construct', 'instruct'];
        if (!whitelist.includes(letters)) return true;
      }

      // 5. Home-row letters [asdfghjkl] keyboard-mash heuristics
      // Flag actual keyboard walks, mash patterns, or consonant clustering rather than all natural words/names made of home-row letters.
      if (letters.length >= 3 && /^[asdfghjkl]+$/.test(letters)) {
        // Unambiguous keyboard mash runs and sequences
        if (/^asd+$/i.test(letters) || /^dsa+$/i.test(letters) || /^asda/i.test(letters)) {
          return true;
        }
        if (/asdf|fdsa|hjkl|lkjh|ghjk|kjhg|dfgh|fghj|sdfg|gfds/i.test(letters)) {
          return true;
        }
        // 4+ consecutive home-row consonants without vowels (e.g. 'dfgh', 'hjkl', 'skld')
        if (/[dfghjkl]{4,}/i.test(letters)) {
          return true;
        }
        // Obvious repeated home-row n-grams (e.g. 'asdasd', 'fdasfda', 'hklhkl')
        if (/^([asdfghjkl]{2,3})\1+$/i.test(letters)) {
          return true;
        }
        // Words 5+ chars long without any vowel
        if (letters.length >= 5 && !/[aeiouy]/i.test(letters)) {
          return true;
        }
      }

      // 6. Pure top-row mash [qwertyuiop] (length >= 3)
      if (letters.length >= 3 && /^[qwertyuiop]+$/.test(letters)) {
        if (['queue', 'queuer'].includes(letters)) return false;
        // Flag structural keyboard-mash characteristics:
        // - 3+ consecutive top-row consonants (e.g. 'qwtp', 'prtq', 'wrtp' - never occurring in English words)
        // - 'q' not followed by 'u' (e.g. 'qwer', 'qwe', 'tq', 'qpo')
        // - 4+ consecutive vowels (e.g. 'uioe', 'eouy')
        // - top-row keyboard walks
        if (/[wrtpq]{3,}/i.test(letters) || /q(?!u)/i.test(letters) || /[aeiouy]{4,}/i.test(letters) || /werty|trewq|poiuy|uytre/i.test(letters)) {
          return true;
        }
      }

      return false;
    }

    function hasGibberishText(val) {
      if (!val) return false;
      const words = val.trim().split(/\s+/);
      for (const w of words) {
        if (isGibberishToken(w)) return true;
      }
      return false;
    }

    function isDescriptiveField(fieldId) {
      return ['f2_general_objectives', 'f2_specific_objectives', 'f2_rationale', 'f3_floor_plan_notes', 'f7_mechanics', 'f7_criteria', 'f7_scoring'].includes(fieldId);
    }

    function checkField(fieldId, errId) {
      const el = document.getElementById(fieldId);
      const errEl = document.getElementById(errId);
      if (!el) return true;
      const val = el.value.trim();
      if (!val) {
        el.classList.add('is-invalid');
        if (errEl) {
          if (!errEl.hasAttribute('data-default-msg')) {
            errEl.setAttribute('data-default-msg', errEl.textContent);
          }
          errEl.textContent = errEl.getAttribute('data-default-msg');
        }
        showError(errId);
        return false;
      }

      // Check gibberish
      const words = val.split(/\s+/);
      let isGibberish = false;
      for (const w of words) {
        if (isGibberishToken(w)) {
          isGibberish = true;
          break;
        }
      }

      const isDescriptive = isDescriptiveField(fieldId);
      if (isDescriptive && (val.length < 10 || words.length < 2)) {
        isGibberish = true;
      }

      if (isGibberish) {
        el.classList.add('is-invalid');
        if (errEl) {
          if (!errEl.hasAttribute('data-default-msg')) {
            errEl.setAttribute('data-default-msg', errEl.textContent);
          }
          errEl.textContent = isDescriptive && (val.length < 10 || words.length < 2) ?
            'Please provide a substantive description (at least 10 characters and 2 words).' :
            'Please enter valid, meaningful text (avoid random characters or keyboard mash).';
        }
        showError(errId);
        return false;
      }

      el.classList.remove('is-invalid');
      if (errEl && errEl.hasAttribute('data-default-msg')) {
        errEl.textContent = errEl.getAttribute('data-default-msg');
      }
      hideError(errId);
      return true;
    }

    function validatePosterInput(fieldId, errId) {
      const el = document.getElementById(fieldId);
      const errEl = document.getElementById(errId);
      if (!el) return true;

      // Event poster is completely optional. If no file selected, clear error and pass.
      if (!el.value || !el.files || el.files.length === 0) {
        el.classList.remove('is-invalid');
        if (errEl) errEl.classList.remove('visible');
        return true;
      }

      const file = el.files[0];
      const fileName = file.name || '';
      const ext = (fileName.split('.').pop() || '').toLowerCase();
      const mime = (file.type || '').toLowerCase();

      const allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
      const allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
      const videoExts = ['mp4', 'mov', 'avi', 'mkv', 'webm', 'flv', 'wmv', 'm4v', '3gp', 'ogv'];

      const isVideo = mime.startsWith('video/') || videoExts.includes(ext);
      const isAllowed = allowedExts.includes(ext) && (!mime || allowedMimes.includes(mime));

      if (isVideo || !isAllowed) {
        el.value = '';
        el.classList.add('is-invalid');
        if (errEl) {
          errEl.textContent = 'Only image files (JPG, PNG, WEBP, GIF) are allowed. Videos are not accepted.';
          errEl.classList.add('visible');
        }
        return false;
      }

      el.classList.remove('is-invalid');
      if (errEl) {
        errEl.classList.remove('visible');
      }
      return true;
    }

    const posterInputEdit = document.getElementById('f1_poster_file');
    if (posterInputEdit) {
      posterInputEdit.addEventListener('change', function() {
        validatePosterInput('f1_poster_file', 'e_poster_file');
      });
    }

    function showError(id) {
      const el = document.getElementById(id);
      if (el) el.classList.add('visible');
    }

    function hideError(id) {
      const el = document.getElementById(id);
      if (el) el.classList.remove('visible');
    }

    function showBanner(step) {
      const b = document.getElementById('err-banner-' + step);
      if (b) b.classList.add('visible');
    }

    function hideBanner(step) {
      const b = document.getElementById('err-banner-' + step);
      if (b) {
        b.classList.remove('visible');
        if (b.hasAttribute('data-default-msg')) {
          b.textContent = b.getAttribute('data-default-msg');
        }
      }
    }

    function isValidUrl(str) {
      try {
        new URL(str);
        return true;
      } catch {
        return false;
      }
    }

    function getSemesterMonthRangeText(semVal) {
      if (semVal === sem1Label) return `${sem1Label} (${sem1Months})`;
      if (semVal === sem2Label) return `${sem2Label} (${sem2Months})`;
      return semVal;
    }

    function isDateMatchingSemester(dateStr, semVal) {
      if (!dateStr || !semVal) return true;
      const parts = dateStr.split('-');
      const month = parts.length >= 2 ? parseInt(parts[1], 10) : 0;
      if (!month) return true;
      if (semVal === sem1Label) return month >= 8 && month <= 12;
      if (semVal === sem2Label) return month >= 1 && month <= 6;
      return true;
    }

    function getSemesterDateBounds(semVal, existingDateStr) {
      if (!semVal || (semVal !== sem1Label && semVal !== sem2Label)) {
        return { min: tomorrowManila, max: '' };
      }
      const tomYear = parseInt(tomorrowManila.slice(0, 4), 10);
      const tomMonth = parseInt(tomorrowManila.slice(5, 7), 10);
      let targetYear = tomYear;

      if (semVal === sem1Label) {
        if (existingDateStr) {
          const exParts = existingDateStr.split('-');
          const exYear = parseInt(exParts[0], 10);
          const exMonth = parseInt(exParts[1], 10);
          if (exYear > tomYear && exMonth >= 8 && exMonth <= 12) {
            targetYear = exYear;
          }
        }
        const semStart = `${targetYear}-08-01`;
        return {
          min: (tomorrowManila > semStart) ? tomorrowManila : semStart,
          max: `${targetYear}-12-31`
        };
      }

      if (tomMonth >= 7) {
        targetYear = tomYear + 1;
      }
      if (existingDateStr) {
        const exParts = existingDateStr.split('-');
        const exYear = parseInt(exParts[0], 10);
        const exMonth = parseInt(exParts[1], 10);
        if (exYear > targetYear && exMonth >= 1 && exMonth <= 6) {
          targetYear = exYear;
        }
      }
      const semStart = `${targetYear}-01-01`;
      return {
        min: (tomorrowManila > semStart) ? tomorrowManila : semStart,
        max: `${targetYear}-06-30`
      };
    }

    function syncSemesterDateBounds(clearIfMismatch) {
      if (!isS1Editable) return;
      const semEl = document.getElementById('f1_semester');
      const startEl = document.getElementById('f1_event_date');
      const endEl = document.getElementById('f1_end_date');
      if (!startEl && !endEl) return;

      const semVal = semEl ? semEl.value.trim() : '';
      const existingVal = (startEl && startEl.value && isDateMatchingSemester(startEl.value, semVal))
        ? startEl.value.trim()
        : ((endEl && endEl.value && isDateMatchingSemester(endEl.value, semVal)) ? endEl.value.trim() : '');
      const bounds = getSemesterDateBounds(semVal, existingVal);

      let cleared = false;
      if (startEl) {
        startEl.min = bounds.min;
        if (bounds.max) {
          startEl.max = bounds.max;
        } else {
          startEl.removeAttribute('max');
        }
        if (clearIfMismatch && semVal && startEl.value && !isDateMatchingSemester(startEl.value, semVal)) {
          startEl.value = '';
          startEl.classList.remove('is-invalid');
          hideError('e_event_date');
          hideError('e_event_date_past');
          hideError('e_event_date_semester');
          cleared = true;
        }
      }

      if (endEl) {
        const startVal = (startEl && startEl.value && (!semVal || isDateMatchingSemester(startEl.value, semVal)))
          ? startEl.value.trim()
          : '';
        endEl.min = (startVal && startVal > bounds.min) ? startVal : bounds.min;
        if (bounds.max) {
          endEl.max = bounds.max;
        } else {
          endEl.removeAttribute('max');
        }
        if (clearIfMismatch && semVal && endEl.value && !isDateMatchingSemester(endEl.value, semVal)) {
          endEl.value = '';
          endEl.classList.remove('is-invalid');
          hideError('e_end_date');
          hideError('e_end_date_order');
          hideError('e_end_date_semester');
          cleared = true;
        }
      }

      if (cleared && startEl) {
        startEl.dispatchEvent(new Event('change', { bubbles: true }));
      }
    }

    function checkEventDateField() {
      if (!isS1Editable) return true;
      const el = document.getElementById('f1_event_date');
      if (!el) return true;
      const val = el.value.trim();
      const errEmpty = document.getElementById('e_event_date');
      const errPast = document.getElementById('e_event_date_past');
      const errSem = document.getElementById('e_event_date_semester');
      const semEl = document.getElementById('f1_semester');
      const semVal = semEl ? semEl.value.trim() : '';
      if (!val) {
        el.classList.add('is-invalid');
        if (errEmpty) errEmpty.classList.add('visible');
        if (errPast) errPast.classList.remove('visible');
        if (errSem) errSem.classList.remove('visible');
        return false;
      }
      if (val <= todayManila) {
        el.classList.add('is-invalid');
        if (errEmpty) errEmpty.classList.remove('visible');
        if (errPast) errPast.classList.add('visible');
        if (errSem) errSem.classList.remove('visible');
        return false;
      }
      if (semVal && !isDateMatchingSemester(val, semVal)) {
        el.classList.add('is-invalid');
        if (errEmpty) errEmpty.classList.remove('visible');
        if (errPast) errPast.classList.remove('visible');
        if (errSem) {
          errSem.textContent = `Start date must fall within ${getSemesterMonthRangeText(semVal)}.`;
          errSem.classList.add('visible');
        }
        return false;
      }
      el.classList.remove('is-invalid');
      if (errEmpty) errEmpty.classList.remove('visible');
      if (errPast) errPast.classList.remove('visible');
      if (errSem) errSem.classList.remove('visible');
      return true;
    }

    function checkEndDateField() {
      if (!isS1Editable) return true;
      const startEl = document.getElementById('f1_event_date');
      const endEl = document.getElementById('f1_end_date');
      if (!endEl) return true;
      const startVal = startEl ? startEl.value.trim() : '';
      let endVal = endEl.value.trim();
      const semEl = document.getElementById('f1_semester');
      const semVal = semEl ? semEl.value.trim() : '';

      if (!endVal && startVal) {
        endEl.value = startVal;
        endVal = startVal;
      }

      if (!endVal) {
        endEl.classList.add('is-invalid');
        showError('e_end_date');
        hideError('e_end_date_order');
        hideError('e_end_date_semester');
        return false;
      }

      if (startVal && endVal < startVal) {
        endEl.classList.add('is-invalid');
        hideError('e_end_date');
        showError('e_end_date_order');
        hideError('e_end_date_semester');
        return false;
      }

      if (semVal && !isDateMatchingSemester(endVal, semVal)) {
        endEl.classList.add('is-invalid');
        hideError('e_end_date');
        hideError('e_end_date_order');
        const semErr = document.getElementById('e_end_date_semester');
        if (semErr) semErr.textContent = `End date must fall within ${getSemesterMonthRangeText(semVal)}.`;
        showError('e_end_date_semester');
        return false;
      }

      endEl.classList.remove('is-invalid');
      hideError('e_end_date');
      hideError('e_end_date_order');
      hideError('e_end_date_semester');
      return true;
    }

    const eventDateInput = document.getElementById('f1_event_date');
    const endDateInput = document.getElementById('f1_end_date');
    const semesterSelectInput = document.getElementById('f1_semester');
    if (eventDateInput && isS1Editable) {
      eventDateInput.min = tomorrowManila;
      ['input', 'change'].forEach(evt => {
        eventDateInput.addEventListener(evt, () => {
          if (eventDateInput.value) {
            if (endDateInput) {
              const semVal = semesterSelectInput ? semesterSelectInput.value.trim() : '';
              const bounds = getSemesterDateBounds(semVal, eventDateInput.value);
              endDateInput.min = (eventDateInput.value > bounds.min) ? eventDateInput.value : bounds.min;
              if (!endDateInput.value || endDateInput.value < eventDateInput.value) {
                endDateInput.value = eventDateInput.value;
              }
            }
            if (semesterSelectInput && !semesterSelectInput.value) {
              const parts = eventDateInput.value.split('-');
              const month = parts.length >= 2 ? parseInt(parts[1], 10) : 0;
              if (month >= 8 && month <= 12) {
                semesterSelectInput.value = sem1Label;
              } else if (month >= 1 && month <= 6) {
                semesterSelectInput.value = sem2Label;
              }
              semesterSelectInput.dispatchEvent(new Event('change', {
                bubbles: true
              }));
            }
            checkEventDateField();
            checkEndDateField();
          } else {
            syncSemesterDateBounds(false);
          }
        });
      });
    }

    if (endDateInput && isS1Editable) {
      endDateInput.min = tomorrowManila;
      ['input', 'change'].forEach(evt => {
        endDateInput.addEventListener(evt, () => {
          if (endDateInput.value) {
            checkEndDateField();
          }
        });
      });
    }

    if (semesterSelectInput && isS1Editable) {
      semesterSelectInput.addEventListener('change', () => {
        syncSemesterDateBounds(true);
        if (eventDateInput && eventDateInput.value) checkEventDateField();
        if (endDateInput && endDateInput.value) checkEndDateField();
      });
    }
    syncSemesterDateBounds(false);

    function parseTimeToMinutes(timeStr) {
      if (!timeStr || typeof timeStr !== 'string') return null;
      const str = timeStr.trim();
      if (!str) return null;

      // 1. 12-hour format with AM/PM (e.g., "10:00 am", "10:00 AM", "12:00 PM", "12:00 AM")
      const match12 = str.match(/^(\d{1,2}):(\d{2})(?::\d{2})?\s*([ap]m)$/i);
      if (match12) {
        let hours = parseInt(match12[1], 10);
        const minutes = parseInt(match12[2], 10);
        const meridiem = match12[3].toLowerCase();

        if (hours < 1 || hours > 12 || minutes < 0 || minutes > 59) {
          return null;
        }
        if (meridiem === 'am') {
          hours = (hours === 12) ? 0 : hours;
        } else {
          hours = (hours === 12) ? 12 : hours + 12;
        }
        return hours * 60 + minutes;
      }

      // 2. 24-hour format (e.g., "00:00", "10:00", "14:00", "14:00:00")
      const match24 = str.match(/^(\d{1,2}):(\d{2})(?::\d{2})?$/);
      if (match24) {
        const hours = parseInt(match24[1], 10);
        const minutes = parseInt(match24[2], 10);

        if (hours < 0 || hours > 23 || minutes < 0 || minutes > 59) {
          return null;
        }
        return hours * 60 + minutes;
      }

      return null;
    }

    function validateTimeFields(isRequired = true) {
      if (!isS1Editable) return true;
      const MIN_EVENT_MINUTES = 360;  // 6:00 AM
      const MAX_EVENT_MINUTES = 1200; // 8:00 PM

      const startEl = document.getElementById('f1_start_time');
      const endEl = document.getElementById('f1_end_time');
      if (!startEl || !endEl) return true;

      const startVal = startEl.value.trim();
      const endVal = endEl.value.trim();

      const errStart = document.getElementById('e_start_time');
      const errStartHours = document.getElementById('e_start_time_hours');
      const errEnd = document.getElementById('e_end_time');
      const errEndHours = document.getElementById('e_end_time_hours');
      const errOrder = document.getElementById('e_end_time_order');

      // Clear error indicators before re-evaluating
      if (errStart) errStart.classList.remove('visible');
      if (errStartHours) errStartHours.classList.remove('visible');
      if (errEnd) errEnd.classList.remove('visible');
      if (errEndHours) errEndHours.classList.remove('visible');
      if (errOrder) errOrder.classList.remove('visible');
      startEl.classList.remove('is-invalid');
      endEl.classList.remove('is-invalid');

      if (!startVal && !endVal) {
        if (isRequired) {
          startEl.classList.add('is-invalid');
          endEl.classList.add('is-invalid');
          if (errStart) errStart.classList.add('visible');
          if (errEnd) errEnd.classList.add('visible');
          return false;
        }
        return true; // Draft allows both empty
      }

      if (!startVal) {
        if (isRequired) {
          startEl.classList.add('is-invalid');
          if (errStart) errStart.classList.add('visible');
          return false;
        }
        const em = parseTimeToMinutes(endVal);
        if (em === null) {
          endEl.classList.add('is-invalid');
          if (errEnd) errEnd.classList.add('visible');
          return false;
        }
        if (em < MIN_EVENT_MINUTES || em > MAX_EVENT_MINUTES) {
          endEl.classList.add('is-invalid');
          if (errEndHours) errEndHours.classList.add('visible');
          return false;
        }
        return true;
      }

      if (!endVal) {
        const sm = parseTimeToMinutes(startVal);
        if (sm === null) {
          startEl.classList.add('is-invalid');
          if (errStart) errStart.classList.add('visible');
          return false;
        }
        if (sm < MIN_EVENT_MINUTES || sm > MAX_EVENT_MINUTES) {
          startEl.classList.add('is-invalid');
          if (errStartHours) errStartHours.classList.add('visible');
          return false;
        }
        if (isRequired) {
          endEl.classList.add('is-invalid');
          if (errEnd) errEnd.classList.add('visible');
          return false;
        }
        return true;
      }

      // Both are populated
      const startMinutes = parseTimeToMinutes(startVal);
      const endMinutes = parseTimeToMinutes(endVal);
      let ok = true;

      if (startMinutes === null) {
        startEl.classList.add('is-invalid');
        if (errStart) errStart.classList.add('visible');
        ok = false;
      } else if (startMinutes < MIN_EVENT_MINUTES || startMinutes > MAX_EVENT_MINUTES) {
        startEl.classList.add('is-invalid');
        if (errStartHours) errStartHours.classList.add('visible');
        ok = false;
      }

      if (endMinutes === null) {
        endEl.classList.add('is-invalid');
        if (errEnd) errEnd.classList.add('visible');
        ok = false;
      } else if (endMinutes < MIN_EVENT_MINUTES || endMinutes > MAX_EVENT_MINUTES) {
        endEl.classList.add('is-invalid');
        if (errEndHours) errEndHours.classList.add('visible');
        ok = false;
      }

      if (!ok) {
        return false;
      }

      if (endMinutes <= startMinutes) {
        endEl.classList.add('is-invalid');
        if (errOrder) errOrder.classList.add('visible');
        return false;
      }

      return true;
    }

    function showVenueAddressDropdown() {
      const input = document.getElementById('f1_venue_address');
      const dropdown = document.getElementById('venue_address_dropdown');
      if (!input || !dropdown) return;
      if (input.disabled || input.readOnly) return;
      if (input.value.trim() === '') {
        dropdown.style.display = 'block';
      } else {
        dropdown.style.display = 'none';
      }
    }

    function hideVenueAddressDropdown() {
      const dropdown = document.getElementById('venue_address_dropdown');
      if (dropdown) dropdown.style.display = 'none';
    }

    function selectVenueAddress(addr, e) {
      if (e) {
        e.preventDefault();
        e.stopPropagation();
      }
      const input = document.getElementById('f1_venue_address');
      if (!input) return;
      input.value = addr;
      input.classList.remove('is-invalid');
      const errReq = document.getElementById('e_venue_address');
      if (errReq) {
        errReq.style.display = 'none';
        errReq.classList.remove('visible');
      }
      hideVenueAddressDropdown();
      input.dispatchEvent(new Event('input', {
        bubbles: true
      }));
      input.dispatchEvent(new Event('change', {
        bubbles: true
      }));
      input.focus();
    }

    function usePresetAddress(addr) {
      selectVenueAddress(addr);
    }

    const venueAddressInput = document.getElementById('f1_venue_address');
    const venueAddressDropdown = document.getElementById('venue_address_dropdown');
    if (venueAddressInput && venueAddressDropdown) {
      venueAddressInput.addEventListener('focus', showVenueAddressDropdown);
      venueAddressInput.addEventListener('click', showVenueAddressDropdown);
      venueAddressInput.addEventListener('input', () => {
        if (venueAddressInput.value.trim() === '') {
          showVenueAddressDropdown();
        } else {
          hideVenueAddressDropdown();
        }
      });
      venueAddressInput.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
          hideVenueAddressDropdown();
        } else if (e.key === 'ArrowDown' && venueAddressDropdown.style.display !== 'none') {
          e.preventDefault();
          const firstItem = venueAddressDropdown.querySelector('.venue-address-item');
          if (firstItem) firstItem.focus();
        }
      });
      venueAddressInput.addEventListener('blur', () => {
        setTimeout(() => {
          const wrapper = venueAddressInput.closest('.venue-address-wrapper');
          if (!wrapper || !wrapper.contains(document.activeElement)) {
            hideVenueAddressDropdown();
          }
        }, 150);
      });

      const firstItem = venueAddressDropdown.querySelector('.venue-address-item');
      if (firstItem) {
        firstItem.addEventListener('keydown', (e) => {
          if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            selectVenueAddress('289 L. de Guzman Street, Concepcion I, Marikina City, 1807 Metro Manila', e);
          } else if (e.key === 'Escape') {
            hideVenueAddressDropdown();
            venueAddressInput.focus();
          }
        });
      }

      document.addEventListener('click', (e) => {
        const wrapper = venueAddressInput.closest('.venue-address-wrapper');
        if (!wrapper || !wrapper.contains(e.target)) {
          hideVenueAddressDropdown();
        }
      });
    }

    const startTimeInputEl = document.getElementById('f1_start_time');
    const endTimeInputEl = document.getElementById('f1_end_time');
    ['input', 'change'].forEach(evt => {
      if (startTimeInputEl && isS1Editable) {
        startTimeInputEl.addEventListener(evt, () => validateTimeFields(false));
      }
      if (endTimeInputEl && isS1Editable) {
        endTimeInputEl.addEventListener(evt, () => validateTimeFields(false));
      }
    });

    document.addEventListener('input', e => {
      if (e.target.id === 'f1_event_date') {
        if (isS1Editable) checkEventDateField();
        return;
      }
      if (e.target.id === 'f1_start_time' || e.target.id === 'f1_end_time') {
        if (isS1Editable) validateTimeFields(false);
        return;
      }
      if (e.target.classList.contains('is-invalid') && e.target.value.trim()) {
        const fieldErrorMap = {
          'f1_title': 'e_title',
          'f1_venue': 'e_venue',
          'f1_target_participants': 'e_target_participants',
          'f1_venue_address': 'e_venue_address',
          'f1_theme': 'e_theme',
          'f2_general_objectives': 'e_general_objectives',
          'f2_specific_objectives': 'e_specific_objectives',
          'f2_rationale': 'e_rationale',
          'f3_floor_plan_notes': 'e_floor_plan_notes',
          'f7_mechanics': 'e_mechanics',
          'f7_criteria': 'e_criteria',
          'f7_scoring': 'e_scoring',
          'f7_awards': 'e_awards'
        };
        if (fieldErrorMap[e.target.id]) {
          checkField(e.target.id, fieldErrorMap[e.target.id]);
        } else if (e.target.type === 'text' || e.target.tagName === 'TEXTAREA') {
          if (!hasGibberishText(e.target.value)) {
            e.target.classList.remove('is-invalid');
          }
        } else {
          e.target.classList.remove('is-invalid');
        }
      }
    });

    document.addEventListener('change', e => {
      if (e.target.id === 'f1_event_date') {
        if (isS1Editable) checkEventDateField();
        return;
      }
      if (e.target.id === 'f1_start_time' || e.target.id === 'f1_end_time') {
        if (isS1Editable) validateTimeFields(false);
        return;
      }
      if (e.target.classList.contains('is-invalid') && e.target.value.trim()) {
        const fieldErrorMap = {
          'f1_title': 'e_title',
          'f1_venue': 'e_venue',
          'f1_target_participants': 'e_target_participants',
          'f1_venue_address': 'e_venue_address',
          'f1_theme': 'e_theme',
          'f2_general_objectives': 'e_general_objectives',
          'f2_specific_objectives': 'e_specific_objectives',
          'f2_rationale': 'e_rationale',
          'f3_floor_plan_notes': 'e_floor_plan_notes',
          'f7_mechanics': 'e_mechanics',
          'f7_criteria': 'e_criteria',
          'f7_scoring': 'e_scoring',
          'f7_awards': 'e_awards'
        };
        if (fieldErrorMap[e.target.id]) {
          checkField(e.target.id, fieldErrorMap[e.target.id]);
        } else if (e.target.type === 'text' || e.target.tagName === 'TEXTAREA') {
          if (!hasGibberishText(e.target.value)) {
            e.target.classList.remove('is-invalid');
          }
        } else {
          e.target.classList.remove('is-invalid');
        }
      }
    });

    function validateEvaluationSidePanel() {
      let valid = true;
      const questionInputs = document.querySelectorAll('#eval-questions-list .eval-question-input');
      const banner = document.getElementById('err-banner-eval-side');

      questionInputs.forEach(inp => {
        if (!inp.value.trim()) {
          inp.classList.add('is-invalid');
          valid = false;
        } else {
          inp.classList.remove('is-invalid');
        }
      });

      if (!valid) {
        if (banner) banner.style.display = 'block';
      } else {
        if (banner) banner.style.display = 'none';
      }
      return valid;
    }

    // Step Validators
    function validateStep(step) {
      let valid = true;
      hideBanner(step);

      if (step === 1) {
        if (isS1Editable) {
          if (!checkEventDateField()) valid = false;
          if (!checkEndDateField()) valid = false;
          if (!validateTimeFields(true)) valid = false;
          const fields = [{
              id: 'f1_title',
              err: 'e_title'
            },
            {
              id: 'f1_semester',
              err: 'e_semester'
            },
            {
              id: 'f1_source',
              err: 'e_source'
            },
            {
              id: 'f1_venue',
              err: 'e_venue'
            },
            {
              id: 'f1_venue_address',
              err: 'e_venue_address'
            },
            {
              id: 'f1_theme',
              err: 'e_theme'
            }
          ];
          fields.forEach(f => {
            if (!checkField(f.id, f.err)) valid = false;
          });

          // Validate target participants dynamic table
          updateTotalTargetParticipants();
          const partRows = document.querySelectorAll('#participant-sections-body tr.participant-row');
          if (partRows.length === 0) {
            valid = false;
            showError('e_target_participants');
          } else {
            let hasEmptyPart = false;
            partRows.forEach(row => {
              const secInput = row.querySelector('.part-section-input');
              const countInput = row.querySelector('.part-count-input');
              if (secInput && !secInput.value.trim()) {
                secInput.classList.add('is-invalid');
                hasEmptyPart = true;
                valid = false;
              } else if (secInput) {
                secInput.classList.remove('is-invalid');
              }
              if (countInput) {
                const cnt = parseInt(countInput.value, 10);
                if (isNaN(cnt) || cnt < 0 || countInput.value.trim() === '') {
                  countInput.classList.add('is-invalid');
                  hasEmptyPart = true;
                  valid = false;
                } else {
                  countInput.classList.remove('is-invalid');
                }
              }
            });

            const totalVal = parseInt(document.getElementById('f1_target_participants')?.value || '0', 10);
            if (totalVal <= 0 || hasEmptyPart) {
              valid = false;
              showError('e_target_participants');
            } else {
              hideError('e_target_participants');
            }
          }
          const posterEl = document.getElementById('f1_poster_file');
          if (posterEl && posterEl.files && posterEl.files.length > 0) {
            if (!validatePosterInput('f1_poster_file', 'e_poster_file')) valid = false;
          } else {
            hideError('e_poster_file');
            if (posterEl) posterEl.classList.remove('is-invalid');
          }
        }
      } else if (step === 2) {
        if (isS2Editable) {
          let hasEmptyRequired = false;
          let hasContentError = false;
          const fields = [{
              id: 'f2_general_objectives',
              err: 'e_general_objectives'
            },
            {
              id: 'f2_specific_objectives',
              err: 'e_specific_objectives'
            },
            {
              id: 'f2_rationale',
              err: 'e_rationale'
            }
          ];
          fields.forEach(f => {
            const el = document.getElementById(f.id);
            const val = el ? el.value.trim() : '';
            if (!val) {
              hasEmptyRequired = true;
            }
            if (!checkField(f.id, f.err)) {
              valid = false;
              if (val) {
                hasContentError = true;
              }
            }
          });
          const banner2 = document.getElementById('err-banner-2');
          if (banner2) {
            if (!banner2.hasAttribute('data-default-msg')) {
              banner2.setAttribute('data-default-msg', banner2.textContent);
            }
            if (!valid && hasContentError && !hasEmptyRequired) {
              banner2.textContent = '⚠️ Please review your objectives and enter valid, meaningful text before continuing.';
            } else {
              banner2.textContent = banner2.getAttribute('data-default-msg');
            }
          }
        }
      } else if (step === 3) {
        if (isS3Editable) {
          const rows = document.querySelectorAll('#materials-body tr');
          rows.forEach(row => {
            const itemInp = row.querySelector('input[name="mat_item[]"]');
            const descInp = row.querySelector('input[name="mat_desc[]"]');
            const rateInp = row.querySelector('input[name="mat_rate[]"]');
            const itemVal = itemInp ? itemInp.value.trim() : '';
            const descVal = descInp ? descInp.value.trim() : '';
            const rateVal = rateInp ? parseFloat(rateInp.value || '0') : 0;
            const isRowCompletelyBlank = (itemVal === '' && descVal === '' && (!rateVal || rateVal === 0));

            if (isRowCompletelyBlank) {
              row.querySelectorAll('input.mat-field, input.mat-qty, input.mat-cost').forEach(inp => {
                inp.classList.remove('is-invalid');
              });
              return;
            }

            row.querySelectorAll('input.mat-field, input.mat-qty, input.mat-cost').forEach(inp => {
              const v = inp.value.trim();
              if (!v) {
                inp.classList.add('is-invalid');
                valid = false;
              } else if (inp.classList.contains('mat-field') && hasGibberishText(v)) {
                inp.classList.add('is-invalid');
                valid = false;
              } else {
                inp.classList.remove('is-invalid');
              }
            });
          });
        }
      } else if (step === 4) {
        if (isS4Editable) {
          const fpInput = document.getElementById('floor_plan_required');
          const isFpNotRequired = fpInput && (fpInput.value === 'no' || fpInput.value === '0');
          if (isFpNotRequired) {
            hideBanner(4);
            const wrap = document.getElementById('fp-canvas-invalid-wrap');
            if (wrap) wrap.classList.remove('fp-canvas-invalid');
            const notesEl = document.getElementById('f3_floor_plan_notes');
            if (notesEl) notesEl.classList.remove('is-invalid');
            const notesErr = document.getElementById('e_floor_plan_notes');
            if (notesErr) notesErr.style.display = 'none';
            return true;
          }

          const fileInput = document.getElementById('floor_plan_file');
          const hasSelectedFile = fileInput && fileInput.files && fileInput.files.length > 0;
          const hasExistingFile = document.getElementById('has_existing_floor_plan_file') ?
            document.getElementById('has_existing_floor_plan_file').value === '1' :
            false;
          const hasFpFile = hasSelectedFile || hasExistingFile;

          if (window.fpSaveToHidden) {
            window.fpSaveToHidden();
          }
          const canvasEl = document.getElementById('fp-canvas-data');
          let hasShapes = false;
          if (canvasEl) {
            const canvasData = canvasEl.value;
            try {
              const parsed = JSON.parse(canvasData);
              hasShapes = (parsed && parsed.shapes && parsed.shapes.length > 0) ||
                (parsed && parsed.floors && Object.values(parsed.floors).some(f => f.shapes && f.shapes.length > 0));
            } catch (e) {
              hasShapes = false;
            }
          }

          const wrap = document.getElementById('fp-canvas-invalid-wrap');
          const banner4 = document.getElementById('err-banner-4');
          const notesEl = document.getElementById('f3_floor_plan_notes');
          const notesErr = document.getElementById('e_floor_plan_notes');

          // Case 1: User uploaded or has existing floor plan file -> notes are not required
          if (hasFpFile) {
            hideBanner(4);
            if (wrap) wrap.classList.remove('fp-canvas-invalid');
            if (notesEl) notesEl.classList.remove('is-invalid');
            if (notesErr) notesErr.style.display = 'none';
            if (notesEl && notesEl.value.trim() !== '') {
              if (!checkField('f3_floor_plan_notes', 'e_floor_plan_notes')) {
                valid = false;
              }
            }
            return valid;
          }

          // Case 2: Neither uploaded file nor created floor plan shapes provided -> block continuation
          if (!hasShapes) {
            if (wrap) wrap.classList.add('fp-canvas-invalid');
            if (banner4) {
              banner4.textContent = '⚠️ Please upload a floor plan file or draw your layout on the canvas before continuing.';
            }
            showBanner(4);
            valid = false;
            return false;
          }

          // Case 3: Created floor plan using integrated creator -> notes/description MUST be required
          if (wrap) wrap.classList.remove('fp-canvas-invalid');
          if (!checkField('f3_floor_plan_notes', 'e_floor_plan_notes')) {
            if (banner4) {
              banner4.textContent = '⚠️ Floor plan notes / description are required when using the floor plan creator.';
            }
            showBanner(4);
            valid = false;
            return false;
          }
        }
      } else if (step === 5) {
        if (isS5Editable) {
          const rows = document.querySelectorAll('#manpower-body tr');
          rows.forEach(row => {
            row.querySelectorAll('input.mp-person-field').forEach(inp => {
              const v = inp.value.trim();
              if (!v || hasGibberishText(v)) {
                inp.classList.add('is-invalid');
                valid = false;
              } else {
                inp.classList.remove('is-invalid');
              }
            });
          });
        }
      } else if (step === 6) {
        if (isS6Editable) {
          const schedRows = document.querySelectorAll('#schedule-body tr');
          schedRows.forEach(row => {
            row.querySelectorAll('input.sched-field, select.sched-field').forEach(inp => {
              const v = inp.value.trim();
              if (!v) {
                inp.classList.add('is-invalid');
                valid = false;
              } else if (inp.type === 'date' && inp.value <= todayManila) {
                inp.classList.add('is-invalid');
                valid = false;
              } else if (inp.type === 'text' && hasGibberishText(v)) {
                inp.classList.add('is-invalid');
                valid = false;
              } else {
                inp.classList.remove('is-invalid');
              }
            });
          });
          const invMode = document.getElementById('invitation_mode_input')?.value || 'create';
          const invFile = document.getElementById('invitation_file');
          const hasExistingInv = document.getElementById('has_existing_invitation_file')?.value === '1';
          const hasInvUpload = (invFile && invFile.files && invFile.files.length > 0) || hasExistingInv;
          if (invMode === 'upload') {
            if (!hasInvUpload) {
              if (invFile) invFile.classList.add('is-invalid');
              valid = false;
            } else if (invFile) {
              invFile.classList.remove('is-invalid');
            }
          } else {
            const progRows = document.querySelectorAll('#program-body tr');
            progRows.forEach(row => {
              row.querySelectorAll('input.prog-field').forEach(inp => {
                const v = inp.value.trim();
                if (!v) {
                  inp.classList.add('is-invalid');
                  valid = false;
                } else if (inp.type === 'text' && hasGibberishText(v)) {
                  inp.classList.add('is-invalid');
                  valid = false;
                } else {
                  inp.classList.remove('is-invalid');
                }
              });
            });
          }
          // Validate faculty task rows only if user began filling them in or added tasks via calendar
          const ftRows = document.querySelectorAll('#faculty-tasks-body tr');
          ftRows.forEach(row => {
            const tVal = (row.querySelector('input[name="ft_task[]"]')?.value || '').trim();
            const dVal = (row.querySelector('input[name="ft_due_date[]"]')?.value || '').trim();
            const sVal = (row.querySelector('input[name="ft_start_date[]"]')?.value || '').trim();
            const uVal = (row.querySelector('select[name="ft_user_id[]"]')?.value || '').trim();
            const nVal = (row.querySelector('input.ft-name-field')?.value || '').trim();
            const hasAny = tVal || dVal || sVal || uVal || nVal;
            if (hasAny) {
              if (!tVal || hasGibberishText(tVal)) {
                row.querySelector('input[name="ft_task[]"]')?.classList.add('is-invalid');
                valid = false;
              } else {
                row.querySelector('input[name="ft_task[]"]')?.classList.remove('is-invalid');
              }
              if (!dVal) {
                row.querySelector('input[name="ft_due_date[]"]')?.classList.add('is-invalid');
                valid = false;
              } else {
                row.querySelector('input[name="ft_due_date[]"]')?.classList.remove('is-invalid');
              }
            } else {
              row.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
            }
          });
        }
      } else if (step === 7) {
        if (isS7Editable && typeof syncCombinedCriteriaToTextareas === 'function') {
          syncCombinedCriteriaToTextareas();
        }
        if (isS7Editable) {
          [{
              id: 'f7_mechanics',
              err: 'e_mechanics'
            },
            {
              id: 'f7_criteria',
              err: 'e_criteria'
            },
            {
              id: 'f7_scoring',
              err: 'e_scoring'
            },
            {
              id: 'f7_awards',
              err: 'e_awards'
            }
          ].forEach(f => {
            if (!checkField(f.id, f.err)) valid = false;
          });
        }
      } else if (step === 8) {
        if (isS8Editable) {
          // Evaluation Tool questions validation (formerly step 9)
          const evalValid = validateEvaluationSidePanel();
          if (!evalValid) {
            valid = false;
          }
          // Eval form link
          const evalLink = document.getElementById('f9_eval_form_link');
          if (evalLink) {
            if (!evalLink.value.trim() || !isValidUrl(evalLink.value.trim())) {
              evalLink.classList.add('is-invalid');
              showError('e_eval_form_link');
              valid = false;
            } else {
              evalLink.classList.remove('is-invalid');
              hideError('e_eval_form_link');
            }
          }
        }
      }

      if (!valid) showBanner(step);
      return valid;
    }

    let isSubmittingEditProposal = false;
    let isEditSubmitConfirmed = false;
    const isProposalResubmission = <?= ($activity['status'] === 'returned_for_revision') ? 'true' : 'false' ?>;

    // Form submit validation
    const proposalFormEl = document.getElementById('proposalForm');
    if (proposalFormEl) {
      proposalFormEl.addEventListener('submit', function(e) {
        try {
          serializeEvaluationQuestions();
        } catch (err) {
          console.warn('serializeEvaluationQuestions notice:', err);
        }
        if (window.fpSaveToHidden) {
          try {
            window.fpSaveToHidden();
          } catch (err) {
            console.warn('fpSaveToHidden notice:', err);
          }
        }

        const actionInputEl = document.getElementById('proposalFormAction');
        if (e.submitter && e.submitter.value) {
          if (actionInputEl) actionInputEl.value = e.submitter.value;
        }
        const isDraft = e.submitter ?
          (e.submitter.value === 'draft') :
          (actionInputEl ? actionInputEl.value === 'draft' : false);

        if (isDraft) {
          if (isS1Editable) {
            const timeValid = validateTimeFields(false);
            if (!timeValid) {
              e.preventDefault();
              showStep(1);
              const endEl = document.getElementById('f1_end_time');
              const startEl = document.getElementById('f1_start_time');
              if (endEl && endEl.classList.contains('is-invalid')) {
                endEl.scrollIntoView({
                  behavior: 'smooth',
                  block: 'center'
                });
                endEl.focus();
              } else if (startEl && startEl.classList.contains('is-invalid')) {
                startEl.scrollIntoView({
                  behavior: 'smooth',
                  block: 'center'
                });
                startEl.focus();
              }
              return;
            }
          }

          // Prevent duplicate draft submissions
          if (isDraftSavingPending) {
            e.preventDefault();
            return;
          }

          // If theme wait was already completed or bypassed, let native submission proceed
          if (isBypassingThemeWaitOnDraft) {
            return;
          }

          // Check if Section 1 (Theme) or Section 2 (Objectives) generation is pending or in-flight
          const curTitle = (document.getElementById('f1_title')?.value || document.querySelector('[name="title"]')?.value || '').trim();
          const curTheme = (document.getElementById('f1_theme')?.value || document.querySelector('[name="theme"]')?.value || '').trim();
          const curGen = (document.getElementById('f2_general_objectives')?.value || document.querySelector('[name="general_objectives"]')?.value || '').trim();
          const curSpec = (document.getElementById('f2_specific_objectives')?.value || document.querySelector('[name="specific_objectives"]')?.value || '').trim();

          const isThemePendingOrInFlight = isS1Editable && ((themeDebounceTimer !== null) || isThemeGenerating || (currentThemePromise !== null));
          const isEligibleEmptyTheme = isS1Editable && (curTitle.length >= 4 && curTheme === '' && !isThemeManuallyEdited);
          const isObjPendingOrInFlight = isS2Editable && ((objDebounceTimer !== null) || isObjGenerating || (currentObjPromise !== null));
          const isEligibleEmptyObj = isS2Editable && (curTitle.length >= 4 && curGen === '' && curSpec === '' && !isObjectivesProtected);

          if (isThemePendingOrInFlight || isEligibleEmptyTheme || isObjPendingOrInFlight || isEligibleEmptyObj) {
            e.preventDefault();
            isDraftSavingPending = true;

            const draftBtns = document.querySelectorAll('button[name="action"][value="draft"], button[type="submit"][value="draft"]');
            const submitBtn = document.getElementById('submitBtn');
            draftBtns.forEach(btn => {
              btn.dataset.origText = btn.innerHTML;
              btn.disabled = true;
              btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Saving (waiting for AI Content...)';
            });
            if (submitBtn) submitBtn.disabled = true;

            // If Theme debounce was waiting, trigger immediate generation
            if (isS1Editable) {
              if (themeDebounceTimer !== null) {
                clearTimeout(themeDebounceTimer);
                themeDebounceTimer = null;
                currentThemePromise = autoGenerateTheme(false);
              } else if (!isThemeGenerating && isEligibleEmptyTheme) {
                currentThemePromise = autoGenerateTheme(false);
              }
            }

            // If Objectives debounce was waiting, trigger immediate generation
            if (isS2Editable) {
              if (objDebounceTimer !== null) {
                clearTimeout(objDebounceTimer);
                objDebounceTimer = null;
                currentObjPromise = autoGenerateObjectives(false);
              } else if (!isObjGenerating && isEligibleEmptyObj) {
                currentObjPromise = autoGenerateObjectives(false);
              }
            }

            (async () => {
              if (currentThemePromise) {
                try {
                  await currentThemePromise;
                } catch (waitErr) {
                  console.warn('Error waiting for theme generation:', waitErr);
                }
              }

              if (currentObjPromise) {
                try {
                  await currentObjPromise;
                } catch (waitObjErr) {
                  console.warn('Error waiting for objectives generation:', waitObjErr);
                }
              }

              const finalThemeEl = document.getElementById('f1_theme') || document.querySelector('[name="theme"]');
              const finalThemeVal = finalThemeEl ? finalThemeEl.value.trim() : '';

              if (finalThemeVal === '' && isS1Editable && isEligibleEmptyTheme) {
                const msg = "⚠️ AI Theme generation could not be completed at this time.\n\nDo you want to save this proposal as a draft with an empty theme for now?";
                const proceed = window.STIModal ?
                  await window.STIModal.confirm(msg, {
                    title: 'Save Draft Without AI Theme?',
                    confirmText: 'Save Draft',
                    cancelText: 'Cancel',
                    variant: 'warning'
                  }) :
                  confirm(msg);
                if (!proceed) {
                  isDraftSavingPending = false;
                  draftBtns.forEach(btn => {
                    if (btn.dataset.origText) btn.innerHTML = btn.dataset.origText;
                    btn.disabled = false;
                  });
                  if (submitBtn) submitBtn.disabled = false;
                  return;
                }
              }

              serializeEvaluationQuestions();
              if (window.fpSaveToHidden) {
                window.fpSaveToHidden();
              }

              const actionInput = document.getElementById('proposalFormAction');
              if (actionInput) actionInput.value = 'draft';

              enableMaterialFieldsForSubmit();
              isBypassingThemeWaitOnDraft = true;
              const formEl = document.getElementById('proposalForm');
              HTMLFormElement.prototype.submit.call(formEl);
            })();

            return;
          }

          return;
        }

        // Non-draft submission: validate ALL wizard steps 1 through 9
        let firstInvalidStep = null;
        for (let s = 1; s <= 9; s++) {
          if (!validateStep(s)) {
            firstInvalidStep = s;
            break;
          }
        }

        const evalValid = validateEvaluationSidePanel();

        if (firstInvalidStep !== null) {
          e.preventDefault();
          showStep(firstInvalidStep);
          const firstInvalidEl = document.querySelector(`#panel-${firstInvalidStep} .is-invalid, #panel-${firstInvalidStep} .fp-canvas-invalid`);
          if (firstInvalidEl) {
            firstInvalidEl.scrollIntoView({
              behavior: 'smooth',
              block: 'center'
            });
            if (typeof firstInvalidEl.focus === 'function') {
              firstInvalidEl.focus();
            }
          }
          return;
        }

        if (!evalValid) {
          e.preventDefault();
          showStep(8);
          alert('⚠️ Please review the AI-Generated Evaluation Tool questions in Step 8 before submitting.');
          return;
        }

        // Prevent duplicate submissions from rapid multi-clicks
        if (isSubmittingEditProposal) {
          e.preventDefault();
          return;
        }

        if (!isEditSubmitConfirmed) {
          e.preventDefault();
          const titleInput = document.getElementById('f1_title');
          const activityTitle = (titleInput && titleInput.value.trim()) ? titleInput.value.trim() : 'Untitled Proposal';
          const routingFlow = <?= json_encode($dynSigs['events_head_title'] . ' → ' . $dynSigs['dean_short'], JSON_UNESCAPED_UNICODE) ?>;
          const confirmMsg =
            `• Activity Title: ${activityTitle}\n` +
            `• Routing Flow: ${routingFlow}\n\n` +
            `Are you sure you want to ${isProposalResubmission ? 'resubmit' : 'submit'} this proposal?`;

          (async () => {
            const confirmed = window.STIModal ?
              await window.STIModal.confirm(confirmMsg, {
                title: isProposalResubmission ? 'Confirm Proposal Resubmission' : 'Confirm Proposal Submission',
                icon: '🚀',
                confirmText: isProposalResubmission ? 'Confirm & Resubmit' : 'Confirm & Submit',
                cancelText: 'Cancel',
                variant: 'info'
              }) :
              window.confirm(confirmMsg);

            if (!confirmed) {
              return;
            }

            isEditSubmitConfirmed = true;
            if (actionInputEl) actionInputEl.value = 'submit';
            if (window.OfflineDraftManager && typeof window.OfflineDraftManager.saveDraftSynchronously === 'function') {
              try {
                window.OfflineDraftManager.saveDraftSynchronously(proposalFormEl, {
                  sync_status: 'pending_sync'
                });
              } catch (odmErr) {
                console.warn('[OfflineDrafts] Pre-submission snapshot notice:', odmErr);
              }
            }

            isSubmittingEditProposal = true;
            const submitBtn = document.getElementById('submitBtn');
            if (submitBtn) {
              submitBtn.style.pointerEvents = 'none';
              submitBtn.classList.add('loading');
              submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Submitting Proposal...';
              setTimeout(() => {
                if (submitBtn) submitBtn.disabled = true;
              }, 100);
            }

            enableMaterialFieldsForSubmit();
            HTMLFormElement.prototype.submit.call(proposalFormEl);
          })();
          return;
        }

        enableMaterialFieldsForSubmit();
        // Synchronously snapshot entered data and progress to offline storage before submit dispatch
        if (window.OfflineDraftManager && typeof window.OfflineDraftManager.saveDraftSynchronously === 'function') {
          try {
            window.OfflineDraftManager.saveDraftSynchronously(proposalFormEl, {
              sync_status: 'pending_sync'
            });
          } catch (odmErr) {
            console.warn('[OfflineDrafts] Pre-submission snapshot notice:', odmErr);
          }
        }

        isSubmittingEditProposal = true;
        const submitBtn = document.getElementById('submitBtn');
        if (submitBtn) {
          submitBtn.style.pointerEvents = 'none';
          submitBtn.classList.add('loading');
          submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Submitting Proposal...';
          setTimeout(() => {
            if (submitBtn) submitBtn.disabled = true;
          }, 100);
        }
      });
    }

    // Dynamic row management
    const facultyOptionsHtml = `<?= addslashes(renderFacultyTaskOptgroups($facultyDepartmentGroups, $facultyUsers)) ?>`;
    const standardTimeOptionsHtml = `<?= addslashes(renderStandardTimeOptions('', 30, '-- Select Time --')) ?>`;

    function syncFtName(sel) {
      const tr = sel.closest('tr');
      if (!tr) return;
      const nameInput = tr.querySelector('input.ft-name-field');
      if (!nameInput) return;
      const opt = sel.options[sel.selectedIndex];
      if (opt && opt.dataset.name) {
        nameInput.value = opt.dataset.name;
        nameInput.readOnly = true;
        nameInput.style.backgroundColor = 'var(--bg-muted, #f8fafc)';
      } else {
        nameInput.value = '';
        nameInput.readOnly = false;
        nameInput.style.backgroundColor = '';
      }
    }

    const rowTemplates = {
      materials: `
        <tr>
          <td><input type="hidden" name="mat_uid[]" value=""><input type="text" name="mat_item[]" class="form-control mat-field" placeholder="e.g. Chairs"></td>
          <td><input type="text" name="mat_desc[]" class="form-control mat-field" placeholder="Description"></td>
          <td><input type="number" name="mat_qty[]" class="form-control mat-qty" value="1" min="1" placeholder="1" oninput="calculateMaterialRow(this)"></td>
          <td>
            <select name="mat_provider[]" class="form-control mat-field mat-provider-select" onchange="handleMaterialProviderChange(this)">
              <option value="in_house">In-House (School)</option>
              <option value="rental">Rental (Supplier)</option>
            </select>
          </td>
          <td>
            <select name="mat_unit[]" class="form-control mat-field mat-unit-select" onchange="calculateMaterialRow(this)" disabled style="opacity:0.6;">
              <option value="per_hour">Per Hour</option>
              <option value="per_day">Per Day</option>
              <option value="fixed">Fixed / Per Item</option>
            </select>
          </td>
          <td>
            <input type="number" name="mat_rate[]" class="form-control mat-rate" placeholder="0.00" step="0.01" min="0" value="0.00" disabled style="opacity:0.6;" oninput="calculateMaterialRow(this)">
          </td>
          <td>
            <input type="number" name="mat_cost[]" class="form-control mat-cost" placeholder="0.00" step="0.01" min="0" value="0.00" readonly style="background:var(--bg-muted, #f8fafc); font-weight:600;">
          </td>
          <td><button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button></td>
        </tr>`,
      program: `
        <tr>
          <td><input type="hidden" name="prog_uid[]" value=""><input type="time" name="prog_time[]" class="form-control prog-field"></td>
          <td><input type="text" name="prog_segment[]" class="form-control prog-field" placeholder="e.g. Invocation"></td>
          <td><input type="text" name="prog_desc[]" class="form-control prog-field" placeholder="Description"></td>
          <td><input type="text" name="prog_pic[]" class="form-control prog-field" placeholder="Name"></td>
          <td><button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button></td>
        </tr>`,
      manpower: `
        <tr>
          <td>
            <input type="hidden" name="mp_uid[]" value="">
            <select name="mp_role[]" class="form-control" onchange="updateManpowerSummary()">
              <?php foreach ($manpowerRoles as $optRole): ?>
                <option value="<?= htmlspecialchars($optRole) ?>"><?= htmlspecialchars($optRole) ?></option>
              <?php endforeach; ?>
            </select>
          </td>
          <td><input type="text" name="mp_person[]" class="form-control mp-person-field" placeholder="Person in Charge full name" oninput="updateManpowerSummary(); refreshEncodedOrganizerDropdowns();"></td>
          <td>
            <select name="mp_type[]" class="form-control" onchange="updateManpowerSummary()">
              <option value="faculty">Faculty</option>
              <option value="staff">Staff</option>
              <option value="student">Student</option>
            </select>
          </td>
          <td><input type="number" name="mp_member_count[]" class="form-control mp-count-field" value="1" min="0" step="1" placeholder="1" oninput="updateManpowerSummary()"></td>
          <td><button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this); updateManpowerSummary();">✕</button></td>
        </tr>`,
      schedule: `
        <tr>
          <td><input type="hidden" name="sched_uid[]" value=""><input type="date" name="sched_date[]" class="form-control sched-field" min="${tomorrowManila}"></td>
          <td>
            <input type="text" name="sched_event[]" class="form-control sched-field" placeholder="Event name">
            <input type="hidden" name="sched_type[]" class="sched-type-field" value="main_event">
          </td>
          <td><input type="text" name="sched_venue[]" class="form-control sched-field" placeholder="Venue"></td>
          <td>
            <select name="sched_organizer[]" class="form-control sched-field sched-organizer-select">
              <option value="">Select encoded individual...</option>
            </select>
          </td>
          <td><button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button></td>
        </tr>`,
      'faculty-tasks': `
        <tr>
          <td>
            <input type="hidden" name="ft_id[]" value="">
            <select name="ft_user_id[]" class="form-control ft-user-select" onchange="syncFtName(this)">
              <option value="">-- Unassigned / External --</option>
              ${facultyOptionsHtml}
            </select>
            <input type="text" name="ft_name[]" class="form-control ft-name-field" style="margin-top: 4px; font-size: 0.8rem;" placeholder="External name (if unassigned)">
          </td>
          <td><input type="text" name="ft_task[]" class="form-control ft-field" placeholder="Assigned task"></td>
          <td><input type="text" name="ft_contribution[]" class="form-control ft-field" placeholder="Contribution description"></td>
          <td><input type="text" name="ft_role[]" class="form-control ft-field" placeholder="Role"></td>
          <td><input type="date" name="ft_start_date[]" class="form-control ft-date-field" title="Task Start Date"></td>
          <td><input type="date" name="ft_due_date[]" class="form-control ft-date-field" title="Target Deadline"></td>
          <td><button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button></td>
        </tr>`,
      kpi: `
        <tr>
          <td><input type="hidden" name="kpi_uid[]" value=""><input type="text" name="kpi_indicator[]" class="form-control kpi-field" placeholder="e.g. Number of Attendees"></td>
          <td><input type="text" name="kpi_target[]" class="form-control kpi-field" placeholder="e.g. 500 Participants"></td>
          <td><input type="text" name="kpi_method[]" class="form-control kpi-field" placeholder="e.g. Attendance Sheet"></td>
          <td><button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button></td>
        </tr>`,
    };

    function addRow(table) {
      const tbody = document.getElementById(table + '-body');
      if (!tbody) return;
      const tmp = document.createElement('tbody');
      tmp.innerHTML = rowTemplates[table];
      tbody.appendChild(tmp.firstElementChild);
      if (table === 'materials') updateTotal();
      if (table === 'manpower') {
        updateManpowerSummary();
        if (typeof refreshEncodedOrganizerDropdowns === 'function') refreshEncodedOrganizerDropdowns();
      }
      if (table === 'schedule') {
        if (typeof refreshEncodedOrganizerDropdowns === 'function') refreshEncodedOrganizerDropdowns();
        if (typeof renderScheduleTimelineCalendar === 'function') renderScheduleTimelineCalendar();
      }
    }

    function removeRow(btn) {
      const tr = btn.closest('tr');
      const tbody = tr.parentElement;
      if (tbody.querySelectorAll('tr').length > 1) {
        tr.remove();
        if (tbody.id === 'materials-body') updateTotal();
        if (tbody.id === 'manpower-body') updateManpowerSummary();
      }
    }

    // Manpower Summary
    function updateManpowerSummary() {
      const summaryBody = document.getElementById('manpower-summary-body');
      if (!summaryBody) return;

      const MANPOWER_ROLES = [
        "Medic",
        "Customer Service",
        "Usher",
        "Marshall",
        "Emcee",
        "Floor Director",
        "Sound & AVP Support",
        "Tabulators",
        "Photographers",
        "Videographers",
        "Expected Guest(s)",
        "Students' Audience",
        "Adviser(s) / Teacher(s) / Staff(s)",
        "VIP",
        "Sponsor(s)"
      ];

      const rows = document.querySelectorAll('#manpower-body tr');
      const countsByRole = {};
      const uniquePersons = new Set();
      let totalAssignedRows = 0;

      rows.forEach((tr) => {
        const roleSel = tr.querySelector('select[name="mp_role[]"]');
        const personInp = tr.querySelector('input[name="mp_person[]"]');
        const typeSel = tr.querySelector('select[name="mp_type[]"]');
        const countInp = tr.querySelector('input[name="mp_member_count[]"]');

        const role = roleSel ? roleSel.value.trim() : '';
        const person = personInp ? personInp.value.trim() : '';
        const type = typeSel ? typeSel.value.trim().toLowerCase() : 'faculty';
        const memberCount = Math.max(1, parseInt(countInp?.value || '1', 10) || 1);

        if (!role) return;

        if (!countsByRole[role]) {
          countsByRole[role] = {
            faculty: 0,
            staff: 0,
            student: 0
          };
        }

        if (person) {
          uniquePersons.add(person.toLowerCase());
          totalAssignedRows++;
        }

        if (type === 'staff') {
          countsByRole[role].staff += memberCount;
        } else if (type === 'student') {
          countsByRole[role].student += memberCount;
        } else {
          countsByRole[role].faculty += memberCount;
        }
      });

      const presentRoles = [];
      MANPOWER_ROLES.forEach(r => {
        if (countsByRole[r] && (countsByRole[r].faculty > 0 || countsByRole[r].staff > 0 || countsByRole[r].student > 0)) {
          presentRoles.push(r);
        }
      });
      Object.keys(countsByRole).forEach(r => {
        if (!presentRoles.includes(r) && (countsByRole[r].faculty > 0 || countsByRole[r].staff > 0 || countsByRole[r].student > 0)) {
          presentRoles.push(r);
        }
      });

      summaryBody.innerHTML = '';

      let colFaculty = 0;
      let colStaff = 0;
      let colStudents = 0;
      let colTotal = 0;

      if (presentRoles.length === 0) {
        summaryBody.innerHTML = `
          <tr class="mp-summary-empty">
            <td colspan="5" style="text-align: center; color: var(--text-muted); font-size: 0.82rem; padding: 14px; background: var(--bg-card);">
              No manpower assigned yet.
            </td>
          </tr>
        `;
      } else {
        presentRoles.forEach((role, roleIdx) => {
          const fCount = countsByRole[role].faculty;
          const sCount = countsByRole[role].staff;
          const stuCount = countsByRole[role].student;
          const rTotal = fCount + sCount + stuCount;

          colFaculty += fCount;
          colStaff += sCount;
          colStudents += stuCount;
          colTotal += rTotal;

          const tr = document.createElement('tr');
          tr.className = 'mp-summary-row';
          tr.dataset.mpIndex = roleIdx;
          tr.style.borderBottom = '1px solid var(--border)';
          tr.style.background = 'var(--bg-card)';
          tr.innerHTML = `
            <td class="mp-cell-role" style="padding: 10px 14px; font-size: 0.82rem; color: var(--text-main); background: var(--bg-card);">${escapeHtml(role)}</td>
            <td class="mp-cell-fac" style="padding: 10px 14px; font-size: 0.82rem; color: var(--text-main); text-align: center; background: var(--bg-card);">${fCount}</td>
            <td class="mp-cell-staff" style="padding: 10px 14px; font-size: 0.82rem; color: var(--text-main); text-align: center; background: var(--bg-card);">${sCount}</td>
            <td class="mp-cell-students" style="padding: 10px 14px; font-size: 0.82rem; color: var(--text-main); text-align: center; background: var(--bg-card);">${stuCount}</td>
            <td class="mp-cell-total" style="padding: 10px 14px; font-size: 0.82rem; color: var(--text-main); text-align: center; font-weight: 600; background: var(--bg-card);">${rTotal}</td>
          `;
          summaryBody.appendChild(tr);
        });
      }

      const elF = document.getElementById('mp-sum-faculty');
      const elS = document.getElementById('mp-sum-staff');
      const elStu = document.getElementById('mp-sum-students');
      const elTot = document.getElementById('mp-sum-total');
      const elUnique = document.getElementById('mp-summary-unique-total');
      const elHeadcount = document.getElementById('mp-summary-total-headcount');
      const elLeads = document.getElementById('mp-summary-lead-count');

      if (elF) elF.textContent = colFaculty;
      if (elS) elS.textContent = colStaff;
      if (elStu) elStu.textContent = colStudents;
      if (elTot) elTot.textContent = colTotal;
      if (elUnique) {
        elUnique.textContent = colTotal;
      }
      if (elHeadcount) elHeadcount.textContent = colTotal;
      if (elLeads) elLeads.textContent = uniquePersons.size || totalAssignedRows;

      // Render mobile pagination
      renderManpowerPagination(presentRoles.length);
    }

    // Manpower Summary Mobile Pagination Logic
    let currentManpowerPage = 0;

    function renderManpowerPagination(totalRoles) {
      const pagWrap = document.getElementById('manpower-summary-pagination');
      if (pagWrap) {
        pagWrap.style.display = 'none';
      }
      updateManpowerCardVisibility(totalRoles);
    }

    function changeManpowerPage(delta) {
      const rows = document.querySelectorAll('#manpower-summary-body .mp-summary-row');
      const total = rows.length;
      if (total <= 1) return;
      const newPage = currentManpowerPage + delta;
      if (newPage >= 0 && newPage < total) {
        currentManpowerPage = newPage;
      }
    }

    function goToManpowerPage(index) {
      const rows = document.querySelectorAll('#manpower-summary-body .mp-summary-row');
      const total = rows.length;
      if (index >= 0 && index < total) {
        currentManpowerPage = index;
      }
    }

    function updateManpowerCardVisibility(totalRoles) {
      const rows = document.querySelectorAll('#manpower-summary-body .mp-summary-row');
      rows.forEach((row) => {
        row.classList.remove('mp-card-hidden');
        row.classList.remove('mp-card-active');
      });
    }

    window.addEventListener('resize', function() {
      const rows = document.querySelectorAll('#manpower-summary-body .mp-summary-row');
      updateManpowerCardVisibility(rows.length);
    });

    document.addEventListener('DOMContentLoaded', function() {
      const mpBody = document.getElementById('manpower-summary-body');
      if (mpBody) {
        let touchStartX = 0;
        let touchEndX = 0;
        mpBody.addEventListener('touchstart', function(e) {
          if (e.changedTouches && e.changedTouches[0]) {
            touchStartX = e.changedTouches[0].screenX;
          }
        }, {
          passive: true
        });
        mpBody.addEventListener('touchend', function(e) {
          if (e.changedTouches && e.changedTouches[0]) {
            touchEndX = e.changedTouches[0].screenX;
            if (touchStartX - touchEndX > 45) changeManpowerPage(1);
            else if (touchEndX - touchStartX > 45) changeManpowerPage(-1);
          }
        }, {
          passive: true
        });
      }
    });

    function checkKpiDeleteButtons() {
      const tbody = document.getElementById('kpi-body');
      if (!tbody) return;
      const rows = tbody.querySelectorAll('tr');
      rows.forEach(row => {
        const delBtn = row.querySelector('.btn-delete-kpi');
        if (delBtn) {
          if (rows.length <= 1) {
            delBtn.disabled = true;
            delBtn.style.opacity = '0.4';
            delBtn.style.cursor = 'not-allowed';
          } else {
            delBtn.disabled = false;
            delBtn.style.opacity = '1';
            delBtn.style.cursor = 'pointer';
          }
        }
      });
    }

    // KPI Mobile Pagination & Dynamic Management
    let currentKpiPage = 0;

    function renumberKpiRows() {
      const rows = document.querySelectorAll('#kpi-body tr');
      rows.forEach((tr, idx) => {
        const num = idx + 1;
        const numEl = tr.querySelector('.kpi-mobile-num');
        if (numEl) numEl.textContent = 'KPI #' + num;
      });
    }

    function renderKpiPagination() {
      const pagWrap = document.getElementById('kpi-pagination');
      if (!pagWrap) return;

      const rows = document.querySelectorAll('#kpi-body tr');
      const total = rows.length;

      if (total === 0) {
        pagWrap.style.display = 'none';
        currentKpiPage = 0;
        return;
      }

      if (currentKpiPage >= total) {
        currentKpiPage = total - 1;
      }
      if (currentKpiPage < 0) {
        currentKpiPage = 0;
      }

      pagWrap.style.display = '';

      const indicator = document.getElementById('kpi-pag-indicator');
      if (indicator) {
        indicator.textContent = `KPI ${currentKpiPage + 1} of ${total}`;
      }

      const btnPrev = pagWrap.querySelector('.kpi-pag-prev');
      const btnNext = pagWrap.querySelector('.kpi-pag-next');
      if (btnPrev) btnPrev.disabled = currentKpiPage === 0;
      if (btnNext) btnNext.disabled = currentKpiPage === total - 1;

      const pillsContainer = document.getElementById('kpi-pag-pills');
      if (pillsContainer) {
        let pillsHtml = '<span class="kpi-pag-pills-label">Pills:</span>';
        for (let i = 0; i < total; i++) {
          const activeClass = (i === currentKpiPage) ? ' active' : '';
          pillsHtml += `<button type="button" class="kpi-pag-dot${activeClass}" onclick="goToKpiPage(${i})">${i + 1}</button>`;
        }
        const canEdit = (typeof isS9Editable === 'undefined' || isS9Editable) && (typeof s8Editable === 'undefined' || s8Editable !== false);
        if (canEdit) {
          pillsHtml += `<button type="button" class="kpi-pag-add-pill" onclick="addKpiRow();">+ Add</button>`;
        }
        pillsContainer.innerHTML = pillsHtml;
      }

      updateKpiCardVisibility();
    }

    function changeKpiPage(delta) {
      const rows = document.querySelectorAll('#kpi-body tr');
      const total = rows.length;
      if (total <= 1) return;
      const newPage = currentKpiPage + delta;
      if (newPage >= 0 && newPage < total) {
        currentKpiPage = newPage;
        renderKpiPagination();
      }
    }

    function goToKpiPage(index) {
      const rows = document.querySelectorAll('#kpi-body tr');
      const total = rows.length;
      if (index >= 0 && index < total) {
        currentKpiPage = index;
        renderKpiPagination();
      }
    }

    function updateKpiCardVisibility() {
      const isMobile = window.innerWidth <= 767.98;
      const rows = document.querySelectorAll('#kpi-body tr');
      rows.forEach((row, idx) => {
        if (isMobile) {
          if (idx === currentKpiPage) {
            row.classList.add('kpi-card-active');
            row.classList.remove('kpi-card-hidden');
          } else {
            row.classList.remove('kpi-card-active');
            row.classList.add('kpi-card-hidden');
          }
        } else {
          row.classList.remove('kpi-card-hidden');
          row.classList.remove('kpi-card-active');
        }
      });
    }

    function addKpiRow(ind = '', target = '', method = '') {
      const tbody = document.getElementById('kpi-body');
      if (!tbody) return;
      const s9Attr = (typeof isS9Editable !== 'undefined' && !isS9Editable) ? 'readonly style="background:var(--bg-base); cursor:not-allowed;"' : '';
      const canEdit = typeof isS9Editable === 'undefined' || isS9Editable;
      const tr = document.createElement('tr');
      tr.innerHTML = `
        <td class="kpi-cell-num"><span class="kpi-mobile-num">KPI #</span></td>
        <td class="kpi-cell-indicator" style="padding: 10px 12px;">
          <label class="kpi-mobile-lbl">Criteria / Indicator</label>
          <input type="hidden" name="kpi_uid[]" value="">
          <input type="text" name="kpi_indicator[]" class="form-control kpi-field" placeholder="e.g. Number of Attendees" value="${escapeHtml(ind)}" ${s9Attr}>
        </td>
        <td class="kpi-cell-target" style="padding: 10px 12px;">
          <label class="kpi-mobile-lbl">Target Metric</label>
          <input type="text" name="kpi_target[]" class="form-control kpi-field" placeholder="e.g. 500 Participants" value="${escapeHtml(target)}" ${s9Attr}>
        </td>
        <td class="kpi-cell-method" style="padding: 10px 12px;">
          <label class="kpi-mobile-lbl">Evaluation Method</label>
          <input type="text" name="kpi_method[]" class="form-control kpi-field" placeholder="e.g. Attendance Sheet" value="${escapeHtml(method)}" ${s9Attr}>
        </td>
        <td class="kpi-cell-action" style="text-align: center; padding: 10px 12px; vertical-align: middle;">
          ${canEdit ? '<button type="button" class="btn btn-outline btn-sm btn-delete-kpi" onclick="removeKpiRow(this)" title="Delete KPI" style="padding: 4px 8px; color: #ef4444; border-color: #fca5a5; line-height: 1;">✕</button>' : ''}
        </td>
      `;
      tbody.appendChild(tr);
      checkKpiDeleteButtons();
      renumberKpiRows();
      const allRows = tbody.querySelectorAll('tr');
      currentKpiPage = allRows.length - 1;
      renderKpiPagination();
      if (!ind && !target && !method) {
        tr.querySelector('input[name="kpi_indicator[]"]')?.focus();
      }
    }

    function removeKpiRow(btn) {
      const tbody = document.getElementById('kpi-body');
      if (!tbody) return;
      const rows = tbody.querySelectorAll('tr');
      if (rows.length <= 1) return; // Do not allow deleting the final remaining row
      const tr = btn.closest('tr');
      if (tr) tr.remove();
      checkKpiDeleteButtons();
      renumberKpiRows();
      const remainingRows = tbody.querySelectorAll('tr');
      if (currentKpiPage >= remainingRows.length) {
        currentKpiPage = remainingRows.length - 1;
      }
      renderKpiPagination();
    }

    function addKPI() {
      addKpiRow();
    }

    window.addEventListener('resize', updateKpiCardVisibility);

    document.addEventListener('DOMContentLoaded', function() {
      const kpiBody = document.getElementById('kpi-body');
      if (kpiBody) {
        let touchStartX = 0;
        let touchEndX = 0;
        kpiBody.addEventListener('touchstart', function(e) {
          if (e.changedTouches && e.changedTouches[0]) {
            touchStartX = e.changedTouches[0].screenX;
          }
        }, {
          passive: true
        });
        kpiBody.addEventListener('touchend', function(e) {
          if (e.changedTouches && e.changedTouches[0]) {
            touchEndX = e.changedTouches[0].screenX;
            if (touchStartX - touchEndX > 45) changeKpiPage(1);
            else if (touchEndX - touchStartX > 45) changeKpiPage(-1);
          }
        }, {
          passive: true
        });
      }
      renumberKpiRows();
      renderKpiPagination();
    });

    // Materials Rental & Duration Helpers
    function getEventTimelineDurationHours() {
      const startEl = document.getElementById('f1_start_time');
      const endEl = document.getElementById('f1_end_time');
      if (!startEl || !endEl || !startEl.value || !endEl.value) return 1;
      const [sH, sM] = startEl.value.split(':').map(Number);
      const [eH, eM] = endEl.value.split(':').map(Number);
      const startMinutes = sH * 60 + sM;
      const endMinutes = eH * 60 + eM;
      let diff = (endMinutes - startMinutes) / 60;
      if (diff <= 0) diff = 1;
      return Math.max(1, diff);
    }

    function getEventDurationDays() {
      const startEl = document.getElementById('f1_event_date');
      const endEl = document.getElementById('f1_end_date');
      if (!startEl || !endEl || !startEl.value) return 1;
      const sDate = new Date(startEl.value);
      const eDate = endEl.value ? new Date(endEl.value) : sDate;
      if (isNaN(sDate.getTime()) || isNaN(eDate.getTime()) || eDate < sDate) return 1;
      const diffTime = Math.abs(eDate - sDate);
      const diffDays = Math.ceil(diffTime / (1000 * 60 * 60 * 24)) + 1;
      return Math.max(1, diffDays);
    }

    function enableMaterialFieldsForSubmit() {
      document.querySelectorAll('#materials-body select[name="mat_unit[]"], #materials-body input[name="mat_rate[]"]').forEach(el => {
        el.disabled = false;
      });
    }

    function handleMaterialProviderChange(selectEl) {
      const row = selectEl.closest('tr');
      if (!row) return;
      const unitSelect = row.querySelector('.mat-unit-select');
      const rateInput = row.querySelector('.mat-rate');
      const costInput = row.querySelector('.mat-cost');
      const isRental = (selectEl.value === 'rental');

      if (unitSelect) {
        unitSelect.disabled = !isRental;
        unitSelect.style.opacity = isRental ? '1' : '0.6';
      }
      if (rateInput) {
        rateInput.disabled = !isRental;
        rateInput.style.opacity = isRental ? '1' : '0.6';
        if (!isRental) rateInput.value = '0.00';
      }
      if (costInput && !isRental) {
        costInput.value = '0.00';
      }
      calculateMaterialRow(selectEl);
    }

    function calculateMaterialRow(el) {
      const row = el.closest('tr');
      if (!row) return;
      const provider = row.querySelector('.mat-provider-select')?.value || 'in_house';
      const qty = parseFloat(row.querySelector('.mat-qty')?.value) || 0;
      const unit = row.querySelector('.mat-unit-select')?.value || 'fixed';
      const rate = parseFloat(row.querySelector('.mat-rate')?.value) || 0;
      const costInput = row.querySelector('.mat-cost');
      if (!costInput) return;

      if (provider === 'in_house') {
        costInput.value = '0.00';
      } else {
        let rowTotal = 0;
        if (unit === 'per_hour') {
          const hours = getEventTimelineDurationHours();
          rowTotal = qty * rate * hours;
        } else if (unit === 'per_day') {
          const days = getEventDurationDays();
          rowTotal = qty * rate * days;
        } else {
          rowTotal = qty * rate;
        }
        costInput.value = rowTotal.toFixed(2);
      }
      updateTotal();
    }

    function recalculateAllMaterials() {
      document.querySelectorAll('#materials-body tr').forEach(row => {
        const providerSelect = row.querySelector('.mat-provider-select');
        if (providerSelect) calculateMaterialRow(providerSelect);
      });
    }

    // Recalculate material rental costs if timeline or dates change
    ['f1_start_time', 'f1_end_time', 'f1_event_date', 'f1_end_date'].forEach(id => {
      const el = document.getElementById(id);
      if (el) {
        el.addEventListener('change', recalculateAllMaterials);
      }
    });

    // Materials Total Cost
    function updateTotal() {
      let total = 0;
      document.querySelectorAll('#materials-body tr').forEach(row => {
        const cost = parseFloat(row.querySelector('.mat-cost')?.value) || 0;
        total += cost;
      });
      const totalEl = document.getElementById('materials-total');
      if (totalEl) {
        totalEl.textContent = '₱ ' + total.toLocaleString('en-PH', {
          minimumFractionDigits: 2,
          maximumFractionDigits: 2
        });
      }
    }

    const matBody = document.getElementById('materials-body');
    if (matBody) {
      matBody.addEventListener('input', e => {
        if (e.target.classList.contains('mat-qty') || e.target.classList.contains('mat-rate') || e.target.classList.contains('mat-cost')) {
          calculateMaterialRow(e.target);
        }
      });
    }
    // Initial run to format total cost
    updateTotal();

    // Target Participants Section Table Functions
    function renumberParticipantRows() {
      const tbody = document.getElementById('participant-sections-body');
      if (!tbody) return;
      const rows = tbody.querySelectorAll('tr.participant-row');
      rows.forEach((row, idx) => {
        const numCell = row.querySelector('.part-row-num');
        if (numCell) {
          const badge = numCell.querySelector('.part-num-badge');
          if (badge) badge.textContent = idx + 1;
          else numCell.innerHTML = `<span class="part-num-badge" style="display: inline-flex; align-items: center; justify-content: center; width: 26px; height: 26px; border-radius: 6px; background: #f1f5f9; color: #475569; font-weight: 700; font-size: 0.78rem;">${idx + 1}</span>`;
        }
        const delBtn = row.querySelector('.btn-delete-section');
        if (delBtn) {
          if (rows.length <= 1) {
            delBtn.disabled = true;
            delBtn.style.opacity = '0.4';
            delBtn.style.cursor = 'not-allowed';
            delBtn.title = 'Cannot delete the only row';
          } else {
            delBtn.disabled = false;
            delBtn.style.opacity = '1';
            delBtn.style.cursor = 'pointer';
            delBtn.title = 'Delete section';
          }
        }
      });
      const countBadge = document.getElementById('part-count-badge');
      if (countBadge) countBadge.textContent = rows.length;
    }

    function updateTotalTargetParticipants() {
      const countInputs = document.querySelectorAll('#participant-sections-body input.part-count-input');
      let total = 0;
      countInputs.forEach(input => {
        const val = parseInt(input.value, 10);
        if (!isNaN(val) && val > 0) {
          total += val;
        }
      });

      const displayEl = document.getElementById('target-participants-total-display');
      if (displayEl) {
        displayEl.textContent = total.toLocaleString();
      }

      const hiddenInput = document.getElementById('f1_target_participants');
      if (hiddenInput) {
        hiddenInput.value = total > 0 ? total : '';
      }

      const countBadge = document.getElementById('part-count-badge');
      if (countBadge) {
        const rows = document.querySelectorAll('#participant-sections-body tr.participant-row');
        countBadge.textContent = rows.length;
      }

      const errEl = document.getElementById('e_target_participants');
      if (errEl && total > 0) {
        errEl.style.display = 'none';
      }

      if (typeof syncKpiSectionTables === 'function') {
        syncKpiSectionTables();
      }
    }

    function addParticipantSectionRow(section = '', count = '', teacher = '') {
      const tbody = document.getElementById('participant-sections-body');
      if (!tbody) return;
      const currentCount = tbody.querySelectorAll('tr.participant-row').length;
      const newIndex = currentCount + 1;

      const tr = document.createElement('tr');
      tr.className = 'participant-row';
      tr.style.borderBottom = '1px solid #f1f5f9';
      tr.innerHTML = `
        <td class="part-row-num" style="text-align: center; padding: 6px 8px; vertical-align: middle;">
          <span class="part-num-badge" style="display: inline-flex; align-items: center; justify-content: center; width: 26px; height: 26px; border-radius: 6px; background: #f1f5f9; color: #475569; font-weight: 700; font-size: 0.78rem;">${newIndex}</span>
        </td>
        <td style="padding: 6px 10px; vertical-align: middle;">
          <input type="hidden" name="part_uid[]" class="part-uid-input" value="">
          <input type="text" name="part_section[]" class="form-control part-section-input" placeholder="e.g. BSIT 301 / Data Structures" value="${escapeHtml(section)}" style="height: 36px; font-size: 0.85rem; border-radius: 6px; padding: 4px 10px;">
        </td>
        <td style="padding: 6px 10px; vertical-align: middle; width: 140px;">
          <input type="number" name="part_count[]" class="form-control part-count-input" placeholder="0" min="0" value="${escapeHtml(count)}" oninput="updateTotalTargetParticipants()" style="height: 36px; font-size: 0.85rem; font-weight: 600; text-align: center; border-radius: 6px; padding: 4px 8px;">
        </td>
        <td style="padding: 6px 10px; min-width: 270px; vertical-align: middle; position: relative;">
          <div class="teacher-multiselect" data-row-idx="${newIndex}">
            <input type="hidden" name="part_teacher[]" class="part-teacher-input" value="${escapeHtml(teacher)}">
            <div class="tms-control" onclick="focusTmsInput(this)" style="min-height: 36px; padding: 3px 8px; border-radius: 6px;">
              <div class="tms-tags"></div>
              <input type="text" class="tms-input" placeholder="Search and select faculty...">
            </div>
            <div class="tms-dropdown" style="display: none;">
              <div class="tms-list"></div>
              <div class="tms-empty" style="display: none;">No matching faculty found</div>
            </div>
          </div>
        </td>
        <td style="text-align: center; padding: 6px 8px; vertical-align: middle;">
          <button type="button" class="btn btn-outline btn-sm btn-delete-section" onclick="removeParticipantSectionRow(this)" title="Delete section" style="width: 28px; height: 28px; padding: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 6px; color: #ef4444; border-color: #fca5a5; line-height: 1;">✕</button>
        </td>
      `;
      tbody.appendChild(tr);
      const newTms = tr.querySelector('.teacher-multiselect');
      if (newTms && typeof window.initTeacherMultiSelect === 'function') {
        window.initTeacherMultiSelect(newTms, teacher);
      }
      renumberParticipantRows();
      updateTotalTargetParticipants();
    }

    function removeParticipantSectionRow(btn) {
      const tbody = document.getElementById('participant-sections-body');
      if (!tbody) return;
      const rows = tbody.querySelectorAll('tr.participant-row');
      if (rows.length <= 1) {
        return; // Never allow deletion of the last remaining row
      }
      const tr = btn.closest('tr');
      if (tr) {
        tr.remove();
        renumberParticipantRows();
        updateTotalTargetParticipants();
      }
    }

    async function clearAllParticipantSections() {
      const msg = 'Are you sure you want to clear all section rows?\n\nThis will remove all currently added sections and reset the table to a single blank row.';
      let confirmed = false;
      if (window.STIModal && typeof window.STIModal.confirm === 'function') {
        confirmed = await window.STIModal.confirm(msg, {
          title: 'Clear All Sections?',
          icon: '🗑️',
          confirmText: 'Yes, Clear All',
          cancelText: 'Cancel',
          variant: 'danger'
        });
      } else {
        confirmed = confirm(msg);
      }
      if (!confirmed) return;

      const tbody = document.getElementById('participant-sections-body');
      if (!tbody) return;
      tbody.innerHTML = '';
      if (typeof window.addParticipantSectionRow === 'function') {
        window.addParticipantSectionRow('', '', '');
      } else if (typeof addParticipantSectionRow === 'function') {
        addParticipantSectionRow('', '', '');
      }
      if (typeof window.renumberParticipantRows === 'function') {
        window.renumberParticipantRows();
      } else if (typeof renumberParticipantRows === 'function') {
        renumberParticipantRows();
      }
      if (typeof window.updateTotalTargetParticipants === 'function') {
        window.updateTotalTargetParticipants();
      } else if (typeof updateTotalTargetParticipants === 'function') {
        updateTotalTargetParticipants();
      }
      if (typeof window.syncKpiSectionTables === 'function') {
        window.syncKpiSectionTables();
      } else if (typeof syncKpiSectionTables === 'function') {
        syncKpiSectionTables();
      }
    }

    // Explicitly expose on window for modal & phase 2 bulk additions
    window.addParticipantSectionRow = addParticipantSectionRow;
    window.removeParticipantSectionRow = removeParticipantSectionRow;
    window.renumberParticipantRows = renumberParticipantRows;
    window.updateTotalTargetParticipants = updateTotalTargetParticipants;
    window.clearAllParticipantSections = clearAllParticipantSections;
    window.syncKpiSectionTables = syncKpiSectionTables;

    // Synchronization for Activity Evaluation & KPI Measurement Tables
    function syncKpiSectionTables() {
      const partRows = document.querySelectorAll('#participant-sections-body tr.participant-row');
      const attTbody = document.getElementById('kpi-attendance-table-body');
      const learnTbody = document.getElementById('kpi-learning-table-body');
      if (!attTbody || !learnTbody) return;

      // Preserve any values currently typed by user in Step 9 inputs if re-syncing
      const currentActualInputs = attTbody.querySelectorAll('.part-actual-input');
      const currentPreInputs = learnTbody.querySelectorAll('.part-pre-input');
      const currentPostInputs = learnTbody.querySelectorAll('.part-post-input');

      const cachedActuals = [];
      const cachedPres = [];
      const cachedPosts = [];

      currentActualInputs.forEach((inp, i) => {
        cachedActuals[i] = inp.value;
      });
      currentPreInputs.forEach((inp, i) => {
        cachedPres[i] = inp.value;
      });
      currentPostInputs.forEach((inp, i) => {
        cachedPosts[i] = inp.value;
      });

      attTbody.innerHTML = '';
      learnTbody.innerHTML = '';

      let totalTarget = 0;
      const s9Attr = (typeof isS9Editable !== 'undefined' && !isS9Editable) ? 'readonly style="background:var(--bg-base); cursor:not-allowed;"' : '';

      partRows.forEach((row, idx) => {
        const secInput = row.querySelector('.part-section-input');
        const cntInput = row.querySelector('.part-count-input');
        const secName = (secInput && secInput.value.trim()) ? secInput.value.trim() : `Section ${idx + 1}`;
        const targetCount = (cntInput && parseInt(cntInput.value, 10) > 0) ? parseInt(cntInput.value, 10) : 0;
        totalTarget += targetCount;

        // Retrieve existing or typed values
        let actualVal = (cachedActuals[idx] !== undefined && cachedActuals[idx] !== '') ?
          cachedActuals[idx] :
          (row.getAttribute('data-actual-attendees') || '');
        let preVal = (cachedPres[idx] !== undefined && cachedPres[idx] !== '') ?
          cachedPres[idx] :
          (row.getAttribute('data-pre-test') || '');
        let postVal = (cachedPosts[idx] !== undefined && cachedPosts[idx] !== '') ?
          cachedPosts[idx] :
          (row.getAttribute('data-post-test') || '');

        // Attendance Row
        const attTr = document.createElement('tr');
        attTr.style.borderBottom = '1px solid #f1f5f9';
        attTr.className = 'kpi-attendance-row';
        attTr.setAttribute('data-target-count', targetCount);
        attTr.innerHTML = `
          <td style="text-align: center; color: #64748b; font-size: 0.85rem; padding: 10px 12px; vertical-align: middle;">${idx + 1}</td>
          <td style="padding: 10px 12px; font-weight: 500; vertical-align: middle;">${escapeHtml(secName)}</td>
          <td style="padding: 10px 12px; text-align: right; font-weight: 600; color: #0284c7; vertical-align: middle;">${targetCount.toLocaleString()}</td>
          <td style="padding: 10px 12px; text-align: center; vertical-align: middle; color: var(--text-muted, #64748b); font-size: 0.82rem;">
            <span class="text-muted">To be recorded after the activity</span>
            <input type="hidden" name="part_actual_attendees[]" class="part-actual-input" value="${escapeHtml(actualVal)}">
          </td>
          <td class="kpi-attendance-result-cell" style="padding: 10px 12px; text-align: center; vertical-align: middle;">
            <span class="text-muted" style="font-size:0.8rem;">— (Post-activity)</span>
          </td>
        `;
        attTbody.appendChild(attTr);

        // Learning Outcome Row
        const learnTr = document.createElement('tr');
        learnTr.style.borderBottom = '1px solid #f1f5f9';
        learnTr.className = 'kpi-learning-row';
        const kpiVal = row.getAttribute('data-learning-kpi') || '';
        learnTr.innerHTML = `
          <td style="text-align: center; color: #64748b; font-size: 0.85rem; padding: 10px 12px; vertical-align: middle;">${idx + 1}</td>
          <td style="padding: 10px 12px; font-weight: 500; vertical-align: middle;">${escapeHtml(secName)}</td>
          <td style="padding: 10px 12px; text-align: right; font-weight: 600; color: #0284c7; vertical-align: middle;">${targetCount.toLocaleString()}</td>
          <td class="kpi-learning-result-cell" style="padding: 10px 12px; text-align: center; vertical-align: middle; color: var(--text-muted, #64748b); font-size: 0.82rem;">
            <span class="text-muted">To be recorded after the activity</span>
            <input type="hidden" name="part_pre_test[]" class="part-pre-input" value="${escapeHtml(preVal)}">
            <input type="hidden" name="part_post_test[]" class="part-post-input" value="${escapeHtml(postVal)}">
            <input type="hidden" name="part_learning_kpi[]" value="${escapeHtml(kpiVal)}">
          </td>
        `;
        learnTbody.appendChild(learnTr);
      });

      // Update total target badge and footer in Component A
      const targetTotalEl = document.getElementById('kpi-attendance-target-total');
      if (targetTotalEl) targetTotalEl.textContent = totalTarget.toLocaleString();
      const footTargetEl = document.getElementById('kpi-attendance-footer-target');
      if (footTargetEl) footTargetEl.textContent = totalTarget.toLocaleString();

      updateKpiAttendanceCalculations();
      updateKpiLearningCalculations();
    }

    function updateKpiAttendanceCalculations() {
      const attRows = document.querySelectorAll('#kpi-attendance-table-body tr.kpi-attendance-row');
      let totalTarget = 0;

      attRows.forEach((tr) => {
        const targetCount = parseInt(tr.getAttribute('data-target-count'), 10) || 0;
        totalTarget += targetCount;
      });

      const footTargetEl = document.getElementById('kpi-attendance-footer-target');
      if (footTargetEl) footTargetEl.textContent = totalTarget.toLocaleString();

      const targetTotalEl = document.getElementById('kpi-attendance-target-total');
      if (targetTotalEl) targetTotalEl.textContent = totalTarget.toLocaleString();

      const footActualEl = document.getElementById('kpi-attendance-footer-actual');
      if (footActualEl) footActualEl.textContent = 'To be recorded after the activity';

      const footResultEl = document.getElementById('kpi-attendance-footer-result');
      if (footResultEl) footResultEl.innerHTML = '<span class="text-muted" style="font-size:0.8rem;">— (Post-activity)</span>';
    }

    function updateKpiLearningCalculations() {
      const learnRows = document.querySelectorAll('#kpi-learning-table-body tr.kpi-learning-row');
      learnRows.forEach((tr) => {
        const resCell = tr.querySelector('.kpi-learning-result-cell span.text-muted');
        if (resCell) {
          resCell.textContent = 'To be recorded after the activity';
        }
      });
    }

    document.addEventListener('DOMContentLoaded', () => {
      renumberParticipantRows();
      updateTotalTargetParticipants();
      if (typeof syncKpiSectionTables === 'function') {
        syncKpiSectionTables();
      }
      if (typeof updateManpowerSummary === 'function') {
        updateManpowerSummary();
      }
      document.querySelectorAll('select.ft-user-select').forEach(sel => {
        const opt = sel.options[sel.selectedIndex];
        if (opt && opt.dataset.name) {
          const tr = sel.closest('tr');
          if (tr) {
            const nameInput = tr.querySelector('input.ft-name-field');
            if (nameInput) {
              nameInput.readOnly = true;
              nameInput.style.backgroundColor = 'var(--bg-muted, #f8fafc)';
            }
          }
        }
      });
      const pBody = document.getElementById('participant-sections-body');
      if (pBody) {
        pBody.addEventListener('input', () => {
          if (typeof syncKpiSectionTables === 'function') {
            syncKpiSectionTables();
          }
        });
      }
    });

    // Evaluation Tool
    let isEvaluationEdited = <?= (!empty($activity['evaluation_questions']) && trim($activity['evaluation_questions']) !== '' && $activity['evaluation_questions'] !== '[]') ? 'true' : 'false' ?>;
    let manualEditVersion = 0;
    let isGeneratingEval = false;
    let lastEvaluationState = '';
    let lastEvaluationHash = '';
    let currentEvalRequestId = 0;
    let currentEvalAbortController = null;
    let evalDebounceTimer = null;
    let editingIndex = -1;

    function getObjectivesAndKpisState() {
      const title = (document.querySelector('[name="title"]')?.value || '').trim();
      const rationale = (document.querySelector('[name="rationale"]')?.value || '').trim();
      const genObj = (document.querySelector('[name="general_objectives"]')?.value || '').trim();
      const specObj = (document.querySelector('[name="specific_objectives"]')?.value || '').trim();

      const kpis = [];
      const criteriaInputs = document.querySelectorAll('input[name="kpi_criteria[]"], input[name="kpi_indicator[]"]');
      criteriaInputs.forEach(input => {
        if (input.value.trim()) {
          kpis.push(input.value.trim());
        }
      });
      return JSON.stringify({
        title,
        rationale,
        genObj,
        specObj,
        kpis
      });
    }

    function cancelPendingEvaluationGeneration() {
      currentEvalRequestId++;
      if (evalDebounceTimer) {
        clearTimeout(evalDebounceTimer);
        evalDebounceTimer = null;
      }
      if (currentEvalAbortController) {
        try {
          currentEvalAbortController.abort();
        } catch (e) {}
        currentEvalAbortController = null;
      }
      isGeneratingEval = false;
    }

    function triggerAutomaticEvaluation(immediate = false) {
      if (evalDebounceTimer) {
        clearTimeout(evalDebounceTimer);
        evalDebounceTimer = null;
      }

      // If Theme is currently generating, wait for cascade to reach Objectives
      if (typeof isThemeGenerating !== 'undefined' && isThemeGenerating) return;
      // If Objectives are currently generating and this was NOT an immediate post-objectives trigger, wait for objectives to finish
      if (!immediate && typeof isObjGenerating !== 'undefined' && isObjGenerating) return;

      if (immediate) {
        evalDebounceTimer = setTimeout(() => {
          autoGenerateEvaluation(false);
        }, 50);
      } else {
        evalDebounceTimer = setTimeout(() => {
          autoGenerateEvaluation(false);
        }, 800);
      }
    }

    // Alias for backward compatibility
    function queueEvaluationAutoUpdate() {
      triggerAutomaticEvaluation(false);
    }

    function checkAndTriggerEvaluationAutoUpdate() {
      triggerAutomaticEvaluation(false);
    }

    function dismissEvalChangeNotice() {
      const noticeEl = document.getElementById('evalChangeNotice');
      if (noticeEl) noticeEl.style.display = 'none';
      lastEvaluationHash = JSON.stringify({
        curTitle: (document.getElementById('f1_title')?.value || '').trim(),
        curTheme: (document.getElementById('f1_theme')?.value || '').trim(),
        curGen: (document.getElementById('f2_general_objectives')?.value || '').trim(),
        curSpec: (document.getElementById('f2_specific_objectives')?.value || '').trim()
      });
      lastEvaluationState = getObjectivesAndKpisState();
      setEvaluationState('READY');
    }

    // Helper to synthesize objective-aligned academic evaluation questions client-side as a non-blocking fallback
    function generateClientSideFallbackQuestions(title, theme, genObj, specObj) {
      const generated = [];
      let qNum = 1;

      // Extract bullet points from objectives
      const combined = (genObj || '') + '\n' + (specObj || '');
      const rawLines = combined.split(/[\r\n]+/);
      const parsedObjectives = [];
      rawLines.forEach(line => {
        const cleaned = line.replace(/^(\d+[\.\)\-]|[•\*\-])\s*/u, '').trim();
        if (cleaned.length >= 8) {
          parsedObjectives.push(cleaned.replace(/\.+$/, ''));
        }
      });

      // 1. Objective-aligned questions (up to 4 specific objectives)
      let objCount = 0;
      parsedObjectives.forEach(objText => {
        if (objCount < 4) {
          generated.push({
            id: 'q' + (qNum++),
            question: `To what extent did the activity successfully achieve the objective to ${objText}?`,
            type: 'rating',
            required: true
          });
          objCount++;
        }
      });

      if (objCount === 0) {
        generated.push({
          id: 'q' + (qNum++),
          question: 'To what extent did the activity fulfill its stated academic and developmental objectives?',
          type: 'rating',
          required: true
        });
      }

      // 2. Theme alignment question
      const cleanTheme = (theme || 'the event theme').trim().replace(/\.+$/, '');
      generated.push({
        id: 'q' + (qNum++),
        question: `The event activities and topics were closely aligned with the theme: '${cleanTheme}'.`,
        type: 'rating',
        required: true
      });

      // 3. Organization, logistics, schedule
      generated.push({
        id: 'q' + (qNum++),
        question: 'The event schedule, venue arrangement, and program coordination were effective and well-organized.',
        type: 'rating',
        required: true
      });

      // 4. Speakers / Facilitators
      generated.push({
        id: 'q' + (qNum++),
        question: 'The speakers and facilitators delivered the topics clearly and engaged participants effectively.',
        type: 'rating',
        required: true
      });

      // 5. Impact / Skill Enhancement
      const cleanTitle = (title || 'this activity').trim().replace(/\.+$/, '');
      generated.push({
        id: 'q' + (qNum++),
        question: `Participating in '${cleanTitle}' enhanced my practical knowledge and academic competence.`,
        type: 'rating',
        required: true
      });

      // 6. Overall satisfaction
      generated.push({
        id: 'q' + (qNum++),
        question: 'Overall, I am highly satisfied with the conduct and experience of this activity.',
        type: 'rating',
        required: true
      });

      // 7 & 8. Open-ended questions (qualitative feedback)
      generated.push({
        id: 'q' + (qNum++),
        question: `What specific aspect or session of '${cleanTitle}' did you find most beneficial or impactful?`,
        type: 'open_ended',
        required: true
      });

      generated.push({
        id: 'q' + (qNum++),
        question: 'What suggestions or recommendations do you have to improve future iterations of this event?',
        type: 'open_ended',
        required: true
      });

      return generated;
    }

    async function autoGenerateEvaluation(forced = false) {
      // If Theme or Objectives are still generating, do not run yet unless forced
      if (!forced && typeof isObjGenerating !== 'undefined' && isObjGenerating) return;
      if (!forced && typeof isThemeGenerating !== 'undefined' && isThemeGenerating) return;

      const titleEl = document.getElementById('f1_title') || document.querySelector('[name="title"]');
      const themeEl = document.getElementById('f1_theme') || document.querySelector('[name="theme"]');
      const genEl = document.getElementById('f2_general_objectives') || document.querySelector('[name="general_objectives"]');
      const specEl = document.getElementById('f2_specific_objectives') || document.querySelector('[name="specific_objectives"]');

      const curTitle = (titleEl?.value || '').trim();
      const curTheme = (themeEl?.value || '').trim();
      const curGen = (genEl?.value || '').trim();
      const curSpec = (specEl?.value || '').trim();

      // Requirements: non-empty title (>=4 chars), theme, and at least one objective
      const missing = [];
      if (!curTitle || curTitle.length < 4) missing.push('activity title (at least 4 characters)');
      if (!curTheme) missing.push('activity theme');
      if (!curGen && !curSpec) missing.push('activity objectives (general or specific)');

      if (missing.length > 0) {
        const msg = 'Please complete the ' + missing.join(', ') + ' before generating evaluation questions.';
        if (!questionsList || questionsList.length === 0) {
          setEvaluationState('EMPTY', msg);
        } else if (forced) {
          alert(msg);
        }
        return;
      }

      // Never silently overwrite Faculty-customized evaluation questions for minor changes.
      // Preserve manual edits unless forced or unless the activity Title changes to a new activity context.
      if (!forced && isEvaluationEdited && questionsList && questionsList.length > 0) {
        const noticeEl = document.getElementById('evalChangeNotice');
        if (noticeEl) {
          noticeEl.style.display = 'flex';
          noticeEl.innerHTML = `
            <div>ℹ️ <strong>Activity details were updated.</strong> Your customized evaluation questions were preserved.</div>
            <div style="display:flex; gap:8px; margin-top:4px;">
              <button type="button" class="btn btn-outline btn-sm" onclick="dismissEvalChangeNotice()" style="padding: 2px 8px; font-size: 0.7rem; height:auto; line-height:1.2; background:#fff; border:1px solid #d97706; color:#d97706;">Keep Current</button>
              <button type="button" class="btn btn-primary btn-sm" onclick="regenerateEvaluationWithAi(true)" style="padding: 2px 8px; font-size: 0.7rem; height:auto; line-height:1.2; background: #d97706; border: none; color: white;">Regenerate with AI</button>
            </div>
          `;
        }
        return;
      }

      // Payload hash check: depends only on title, theme, and objectives
      const currentHash = JSON.stringify({
        curTitle,
        curTheme,
        curGen,
        curSpec
      });
      if (!forced && currentHash === lastEvaluationHash && questionsList && questionsList.length > 0) {
        setEvaluationState('READY');
        return;
      }

      // Abort in-flight evaluation request
      if (currentEvalAbortController) {
        try {
          currentEvalAbortController.abort();
        } catch (e) {}
      }
      currentEvalAbortController = new AbortController();
      const requestId = ++currentEvalRequestId;
      const requestManualVersion = manualEditVersion;

      isGeneratingEval = true;
      setEvaluationState('GENERATING');

      const payload = {
        title: curTitle,
        theme: curTheme,
        general_objectives: curGen,
        specific_objectives: curSpec,
        stakeholder_type: document.getElementById('eval_stakeholder_type_select')?.value || 'students'
      };

      try {
        const res = await fetch('<?= BASE_URL ?>/api/generate-evaluation.php', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json'
          },
          body: JSON.stringify(payload),
          signal: currentEvalAbortController.signal
        });

        // Stale check
        if (requestId !== currentEvalRequestId || (currentEvalAbortController && currentEvalAbortController.signal.aborted) || manualEditVersion !== requestManualVersion || (!forced && isEvaluationEdited)) {
          return;
        }

        const resText = await res.text();
        let data = null;
        try {
          data = JSON.parse(resText);
        } catch (parseErr) {
          console.warn('Evaluation API returned non-JSON:', resText);
        }

        if (data && (data.quota_exhausted || (data.error && data.error === 'QUOTA_EXHAUSTED'))) {
          if (!questionsList || questionsList.length === 0) {
            questionsList = generateClientSideFallbackQuestions(curTitle, curTheme, curGen, curSpec);
            renderQuestions();
            serializeEvaluationQuestions();
          }
          throw new Error("QUOTA_EXHAUSTED");
        } else if (res.status === 429 || (data && (data.rate_limited || (data.error && (data.error.includes('429') || data.error.includes('limit') || data.error === 'RATE_LIMIT'))))) {
          throw new Error("RATE_LIMIT");
        } else if (data && (data.auth_error || (data.error && data.error === 'AUTH_ERROR'))) {
          if (!questionsList || questionsList.length === 0) {
            questionsList = generateClientSideFallbackQuestions(curTitle, curTheme, curGen, curSpec);
            renderQuestions();
            serializeEvaluationQuestions();
          }
          throw new Error("AUTH_ERROR: " + (data.message || 'Invalid or missing API key.'));
        }

        if (data && data.success && Array.isArray(data.questions) && data.questions.length > 0) {
          // Double check that request is still current and no manual question change occurred
          if (requestId !== currentEvalRequestId || (currentEvalAbortController && currentEvalAbortController.signal.aborted) || manualEditVersion !== requestManualVersion || (!forced && isEvaluationEdited)) {
            return;
          }

          // Double check that title or theme didn't change while waiting
          const latestTitle = (titleEl?.value || '').trim();
          const latestTheme = (themeEl?.value || '').trim();
          if (latestTitle !== curTitle || latestTheme !== curTheme) return; // Stale

          questionsList = data.questions;
          isEvaluationEdited = false;
          editingIndex = -1;
          lastEvaluationHash = currentHash;
          lastEvaluationState = getObjectivesAndKpisState();

          renderQuestions();
          serializeEvaluationQuestions();
          setEvaluationState('READY');
        } else {
          // Fallback seamlessly to activity-tailored questions if API returned empty or unparseable response
          questionsList = generateClientSideFallbackQuestions(curTitle, curTheme, curGen, curSpec);
          isEvaluationEdited = false;
          editingIndex = -1;
          lastEvaluationHash = currentHash;
          lastEvaluationState = getObjectivesAndKpisState();

          renderQuestions();
          serializeEvaluationQuestions();
          setEvaluationState('READY');
        }
      } catch (err) {
        if (err.name === 'AbortError') return;
        if (requestId !== currentEvalRequestId || manualEditVersion !== requestManualVersion) return;
        console.warn('autoGenerateEvaluation error:', err);
        let errMsg = err.message || 'Unknown error';
        let isQuota = false;
        let isAuth = false;
        if (errMsg === 'QUOTA_EXHAUSTED') {
          errMsg = 'AI service quota has been reached. You can add evaluation questions manually below.';
          isQuota = true;
        } else if (errMsg === 'RATE_LIMIT') {
          errMsg = 'AI service rate limit reached. Please wait a moment and click Retry.';
        } else if (errMsg.startsWith('AUTH_ERROR')) {
          errMsg = errMsg.replace(/^AUTH_ERROR:\s*/, '');
          isAuth = true;
        } else {
          // Non-quota, non-auth error: provide synthesized fallback questions smoothly
          questionsList = generateClientSideFallbackQuestions(curTitle, curTheme, curGen, curSpec);
          isEvaluationEdited = false;
          editingIndex = -1;
          lastEvaluationHash = currentHash;
          lastEvaluationState = getObjectivesAndKpisState();

          renderQuestions();
          serializeEvaluationQuestions();
          setEvaluationState('READY');
          return;
        }
        setEvaluationState('ERROR', errMsg, isQuota, isAuth);
      } finally {
        if (requestId === currentEvalRequestId) {
          isGeneratingEval = false;
        }
      }
    }

    function regenerateEvaluationWithAi(forced = true) {
      autoGenerateEvaluation(forced);
    }

    function renderQuestions() {
      const container = document.getElementById('eval-questions-list');
      if (!container) return;
      container.innerHTML = '';

      if (questionsList.length === 0) {
        container.innerHTML = '<div class="text-muted" style="text-align:center;font-size:0.8rem;padding:20px 0;">No evaluation questions generated yet.</div>';
        return;
      }

      questionsList.forEach((q, index) => {
        const card = document.createElement('div');
        card.className = 'eval-question-card';
        card.dataset.index = index;

        const isTextType = q.type === 'open_ended' || q.type === 'text';
        const typeLabel = isTextType ? 'Open-ended' : 'Rating Scale';
        const badgeClass = isTextType ? 'badge-type-text' : 'badge-type-rating';

        if (editingIndex === index) {
          card.classList.add('editing');
          card.innerHTML = `
            <div class="form-group" style="margin-bottom:8px; width: 100%;">
              <textarea class="form-control eval-question-input" rows="2" style="font-size: 0.85rem; width: 100%; box-sizing: border-box; resize: vertical;" placeholder="Question Text">${escapeHtml(q.question)}</textarea>
            </div>
            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; width: 100%;">
              <select class="form-control form-control-sm eval-type-select" style="width:120px; font-size:0.75rem; padding: 2px 4px; height: auto;">
                <option value="rating" ${!isTextType ? 'selected' : ''}>Rating Scale</option>
                <option value="open_ended" ${isTextType ? 'selected' : ''}>Open-ended</option>
              </select>
              <div style="display:flex; gap:6px;">
                <button type="button" class="btn btn-outline btn-xs" onclick="cancelEdit(${index})" style="padding:2px 8px; font-size:0.75rem; border-radius:4px; height:auto; line-height:1.2;">Cancel</button>
                <button type="button" class="btn btn-primary btn-xs" onclick="saveEdit(${index})" style="padding:2px 8px; font-size:0.75rem; border-radius:4px; height:auto; line-height:1.2; background:var(--sti-red, #e30613); border:none; color:white;">Save</button>
              </div>
            </div>
          `;
        } else {
          card.innerHTML = `
            <div class="eval-card-header" style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 6px;">
              <span class="eval-question-num" style="font-weight:600; font-size:0.8rem; color:var(--text-muted);">Question ${index + 1}</span>
              <span class="badge ${badgeClass}" style="font-size:0.7rem; padding: 2px 6px; border-radius:4px; font-weight:600;">${typeLabel}</span>
            </div>
            <div class="eval-question-body" style="font-size:0.85rem; line-height:1.45; color:var(--text-main); margin-bottom: 8px; font-weight:500; word-break: break-word;">
              ${escapeHtml(q.question)}
            </div>
            <div class="eval-card-actions" style="display:flex; gap:12px; font-size:0.75rem; border-top: 1px dashed var(--border); padding-top:6px;">
              <a href="javascript:void(0)" class="eval-action-link" onclick="startEdit(${index})" style="color:var(--sti-blue); text-decoration:none; font-weight:600;">Edit</a>
              <a href="javascript:void(0)" class="eval-action-link" onclick="confirmDeleteQuestion(${index})" style="color:#dc3545; text-decoration:none; font-weight:600;">Delete</a>
            </div>
          `;
        }
        container.appendChild(card);
      });
    }

    function setEvaluationState(state, errorMsg = '', isQuota = false, isAuth = false) {
      const badge = document.getElementById('evalStatusBadge');
      const indicator = document.getElementById('evalStatusIndicator');
      const text = document.getElementById('evalStatusText');
      const statusEl = document.getElementById('evalGenStatus');
      const noticeEl = document.getElementById('evalChangeNotice');
      const questionsListEl = document.getElementById('eval-questions-list');
      const regenBtn = document.getElementById('btn-regenerate-eval');

      if (!badge || !indicator || !text) return;

      if (statusEl) statusEl.style.display = 'none';
      if (noticeEl && state !== 'NEEDS_UPDATE') noticeEl.style.display = 'none';

      switch (state) {
        case 'EMPTY':
          text.innerText = 'Empty';
          badge.style.background = '#f1f5f9';
          badge.style.color = '#64748b';
          indicator.style.background = '#64748b';
          if (questionsListEl) {
            questionsListEl.style.opacity = '1';
            questionsListEl.style.pointerEvents = 'auto';
          }
          if (regenBtn) regenBtn.disabled = false;
          if (statusEl) {
            statusEl.style.display = 'block';
            statusEl.style.cssText = 'padding:10px 14px; font-size:0.75rem; border-radius:6px; background:#f0f9ff; color:#0369a1; border:1px solid #e0f2fe; margin-bottom:10px;';
            statusEl.innerText = errorMsg || (questionsList.length === 0 ? 'No evaluation questions generated yet. Click "↻ Regenerate" to create questions with AI.' : 'Please complete the activity title, theme, and objectives to generate evaluation questions.');
          }
          break;
        case 'GENERATING':
          text.innerText = 'Generating...';
          badge.style.background = '#eff6ff';
          badge.style.color = '#1d4ed8';
          indicator.style.background = '#1d4ed8';
          if (noticeEl) noticeEl.style.display = 'none';
          if (questionsListEl) {
            questionsListEl.style.opacity = '0.45';
            questionsListEl.style.pointerEvents = 'none';
            questionsListEl.style.transition = 'opacity 0.2s ease';
          }
          if (regenBtn) regenBtn.disabled = true;
          if (statusEl) {
            statusEl.style.display = 'block';
            statusEl.style.cssText = 'padding:10px 14px; font-size:0.75rem; border-radius:6px; background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; margin-bottom:10px;';
            statusEl.innerHTML = '<span style="display:inline-flex; align-items:center; gap:6px;">' +
              '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" style="animation:spin 1s linear infinite;">' +
              '<path d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83"/></svg>' +
              '🤖 Generating evaluation questions...' +
              '</span>';
          }
          break;
        case 'READY':
          text.innerText = isEvaluationEdited ? 'Custom' : 'Auto-generated';
          badge.style.background = '#dcfce7';
          badge.style.color = '#16a34a';
          indicator.style.background = '#16a34a';
          if (questionsListEl) {
            questionsListEl.style.opacity = '1';
            questionsListEl.style.pointerEvents = 'auto';
          }
          if (regenBtn) regenBtn.disabled = false;
          break;
        case 'NEEDS_UPDATE':
          text.innerText = 'Needs Update';
          badge.style.background = '#fef3c7';
          badge.style.color = '#d97706';
          indicator.style.background = '#d97706';
          if (questionsListEl) {
            questionsListEl.style.opacity = '1';
            questionsListEl.style.pointerEvents = 'auto';
          }
          if (regenBtn) regenBtn.disabled = false;
          if (noticeEl) {
            noticeEl.style.display = 'flex';
          }
          break;
        case 'ERROR':
          text.innerText = 'Error';
          badge.style.background = '#fee2e2';
          badge.style.color = '#dc2626';
          indicator.style.background = '#dc2626';
          if (questionsListEl) {
            questionsListEl.style.opacity = '1';
            questionsListEl.style.pointerEvents = 'auto';
          }
          if (regenBtn) regenBtn.disabled = false;
          if (statusEl) {
            statusEl.style.display = 'block';
            statusEl.style.cssText = 'padding:10px 14px; font-size:0.75rem; border-radius:6px; background:#fee2e2; color:#b91c1c; border:1px solid #fca5a5; margin-bottom:10px;';
            const actionHtml = isQuota || isAuth ?
              `<div style="margin-top:6px; color:#475569; font-size:0.75rem; font-weight:500;">💡 Manual evaluation question entry is active. Use the <strong>+ Add Question</strong> button below to customize your questions.</div>` :
              `<div style="margin-top:6px;"><button type="button" class="btn btn-outline btn-xs" style="background:#fff; border:1px solid #fca5a5; padding:2px 8px; font-size:0.7rem; height:auto; line-height:1.2; color:#b91c1c;" onclick="regenerateEvaluationWithAi(true)">Retry</button></div>`;
            statusEl.innerHTML = `⚠️ <span style="font-weight:600;">Evaluation Question Generation Error</span> <br> <span style="font-size:0.75rem; opacity:0.95;">${escapeHtml(errorMsg || 'Unable to generate evaluation questions right now.')}</span>` + actionHtml;
          }
          break;
      }
    }

    function startEdit(index) {
      editingIndex = index;
      renderQuestions();
    }

    function cancelEdit(index) {
      if (questionsList[index] && !questionsList[index].question.trim()) {
        questionsList.splice(index, 1);
      }
      editingIndex = -1;
      renderQuestions();
    }

    function saveEdit(index) {
      const card = document.querySelector(`.eval-question-card[data-index="${index}"]`);
      if (!card) return;

      const textVal = card.querySelector('.eval-question-input')?.value.trim();
      const typeVal = card.querySelector('.eval-type-select')?.value || 'rating';

      if (!textVal) {
        card.querySelector('.eval-question-input')?.classList.add('is-invalid');
        return;
      }

      cancelPendingEvaluationGeneration();
      manualEditVersion++;
      questionsList[index] = {
        id: questionsList[index]?.id || `q_${Date.now()}_${index}`,
        question: textVal,
        type: typeVal,
        required: questionsList[index]?.required ?? true,
        category: 'Overall Activity'
      };

      editingIndex = -1;
      isEvaluationEdited = true;
      renderQuestions();
      serializeEvaluationQuestions();
      setEvaluationState('READY');
    }

    async function confirmDeleteQuestion(index) {
      const msg = "Are you sure you want to delete this question?";
      const confirmed = window.STIModal ?
        await window.STIModal.confirm(msg, {
          title: 'Delete Evaluation Question?',
          confirmText: 'Delete Question',
          cancelText: 'Cancel',
          variant: 'danger'
        }) :
        confirm(msg);
      if (confirmed) {
        cancelPendingEvaluationGeneration();
        manualEditVersion++;
        questionsList.splice(index, 1);
        isEvaluationEdited = true;
        renderQuestions();
        serializeEvaluationQuestions();
        setEvaluationState('READY');
      }
    }

    function addManualQuestion() {
      if (editingIndex !== -1) {
        alert("Please save or cancel your current edit before adding a new question.");
        return;
      }

      cancelPendingEvaluationGeneration();
      manualEditVersion++;
      isEvaluationEdited = true;

      questionsList.push({
        id: `q_${Date.now()}_${questionsList.length}`,
        question: '',
        type: 'rating',
        required: true,
        category: 'Overall Activity'
      });

      editingIndex = questionsList.length - 1;
      renderQuestions();

      const cardBody = document.querySelector('#panel-8 .card-body') || document.querySelector('.proposal-eval-side-panel .card-body');
      if (cardBody) {
        setTimeout(() => {
          cardBody.scrollTop = cardBody.scrollHeight;
        }, 50);
      }
    }

    function serializeEvaluationQuestions() {
      const hiddenInput = document.getElementById('f10_evaluation_questions');
      if (hiddenInput) {
        hiddenInput.value = JSON.stringify(questionsList);
      }
    }

    function escapeHtml(str) {
      if (!str) return '';
      return str
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#039;");
    }

    function setupEvaluationAutoUpdateListeners() {
      // Evaluation questions depend solely on Title, Theme, and Objectives.
      // Changes to KPI, rationale, target participants, and involved subjects do not trigger evaluation generation.
      const fields = [
        '[name="theme"]',
        '[name="general_objectives"]',
        '[name="specific_objectives"]'
      ];

      fields.forEach(sel => {
        const el = document.querySelector(sel);
        if (el) {
          const handler = () => {
            triggerAutomaticEvaluation(false);
          };
          el.addEventListener('input', handler);
          el.addEventListener('change', handler);
        }
      });
    }

    // Modal preview controls
    function openPreviewModal() {
      const modal = document.getElementById('previewModal');
      if (!modal) return;
      modal.removeAttribute('aria-hidden');
      modal.setAttribute('aria-modal', 'true');
      modal.style.display = 'block';
      modal.classList.add('show');

      const title = (document.querySelector('[name="title"]')?.value || 'Activity Proposal').trim();
      const previewTitle = document.getElementById('previewModalActivityTitle');
      if (previewTitle) previewTitle.innerText = title;

      const list = document.getElementById('preview-questions-list');
      if (!list) return;
      list.innerHTML = '';

      if (questionsList.length === 0) {
        list.innerHTML = '<div style="text-align:center; padding:20px; color:#64748b; font-size:0.9rem;">No evaluation questions generated to preview.</div>';
        return;
      }

      questionsList.forEach((q, idx) => {
        let qHtml = '';
        const isText = q.type === 'open_ended' || q.type === 'text';
        if (!isText) {
          qHtml = `
            <div class="preview-question-card" style="margin-bottom: 16px; padding: 14px; background: var(--bg-card-elevated); border: 1px solid var(--border); border-radius: 8px;">
              <div style="font-weight: 600; font-size: 0.85rem; margin-bottom: 8px; color: var(--text-main);">Question ${idx+1}: ${escapeHtml(q.question)}</div>
              <div style="display: flex; gap: 14px; font-size: 0.8rem; color: var(--text-secondary); flex-wrap: wrap;">
                <label style="display:flex; align-items:center; gap:4px; cursor:pointer;"><input type="radio" name="pq_${idx}" disabled> 4 – Excellent</label>
                <label style="display:flex; align-items:center; gap:4px; cursor:pointer;"><input type="radio" name="pq_${idx}" disabled> 3 – Very Satisfactory</label>
                <label style="display:flex; align-items:center; gap:4px; cursor:pointer;"><input type="radio" name="pq_${idx}" disabled> 2 – Satisfactory</label>
                <label style="display:flex; align-items:center; gap:4px; cursor:pointer;"><input type="radio" name="pq_${idx}" disabled> 1 – Needs Improvement</label>
              </div>
            </div>
          `;
        } else {
          qHtml = `
            <div class="preview-question-card" style="margin-bottom: 16px; padding: 14px; background: var(--bg-card-elevated); border: 1px solid var(--border); border-radius: 8px;">
              <div style="font-weight: 600; font-size: 0.85rem; margin-bottom: 8px; color: var(--text-main);">Question ${idx+1}: ${escapeHtml(q.question)}</div>
              <textarea class="form-control" rows="2" style="font-size: 0.8rem; background: var(--bg-card); color: var(--text-main); border: 1px solid var(--border);" placeholder="Type your answer here..." disabled></textarea>
            </div>
          `;
        }
        list.innerHTML += qHtml;
      });
    }

    function closePreviewModal() {
      const modal = document.getElementById('previewModal');
      if (modal) {
        if (document.activeElement && modal.contains(document.activeElement)) {
          document.activeElement.blur();
        }
        modal.style.display = 'none';
        modal.classList.remove('show');
        modal.setAttribute('aria-hidden', 'true');
        modal.removeAttribute('aria-modal');
      }
    }

    // AI Objectives Generation & Automatic Cascade
    let isObjectivesProtected = false;
    let lastAiGeneralObjective = '';
    let lastAiSpecificObjectives = '';
    let lastAiRationale = '';
    let lastRequestedObjTitle = '';
    let lastRequestedObjTheme = '';
    let currentObjRequestId = 0;
    let currentObjAbortController = null;
    let objDebounceTimer = null;
    let isObjGenerating = false;
    let currentObjPromise = null;

    function hashStr(str) {
      let hash = 0;
      for (let i = 0; i < str.length; i++) {
        hash = ((hash << 5) - hash) + str.charCodeAt(i);
        hash |= 0;
      }
      return String(hash);
    }

    function cancelPendingObjectivesGeneration() {
      if (objDebounceTimer) {
        clearTimeout(objDebounceTimer);
        objDebounceTimer = null;
      }
      if (currentObjAbortController) {
        try {
          currentObjAbortController.abort();
        } catch (e) {}
        currentObjAbortController = null;
      }
      isObjGenerating = false;
      currentObjPromise = null;
      setObjectiveSpinner(false);
    }

    function setObjectiveSpinner(show) {
      const spinner = document.getElementById('objInputSpinner');
      if (spinner) {
        spinner.style.display = show ? 'inline-flex' : 'none';
      }
      const genEl = document.getElementById('f2_general_objectives');
      const specEl = document.getElementById('f2_specific_objectives');
      if (genEl) genEl.setAttribute('aria-busy', show ? 'true' : 'false');
      if (specEl) specEl.setAttribute('aria-busy', show ? 'true' : 'false');
    }

    function renderObjectivesStatus(state, errorMsg = '') {
      const statusEl = document.getElementById('objGenStatus');
      if (!statusEl) return;

      if (typeof isS2Editable !== 'undefined' && !isS2Editable) {
        setObjectiveSpinner(false);
        statusEl.style.display = 'none';
        return;
      }

      switch (state) {
        case 'GENERATING':
          setObjectiveSpinner(true);
          statusEl.removeAttribute('style');
          statusEl.className = 'ai-obj-banner ai-obj-generating';
          statusEl.innerHTML = `
            <div style="display:flex;align-items:center;gap:8px;">
              <span class="spinner-border" style="width:14px;height:14px;border-width:2px;color:#0284c7;"></span>
              <span>✨ Generating SMART objectives &amp; rationale with AI based on your title &amp; theme…</span>
            </div>`;
          break;

        case 'UPDATED':
        case 'SUCCESS':
          setObjectiveSpinner(false);
          statusEl.removeAttribute('style');
          statusEl.className = 'ai-obj-banner ai-obj-success';
          statusEl.innerHTML = `
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
              <span>✅ SMART Objectives &amp; Rationale generated by AI.</span>
              <button type="button" onclick="forceRegenerateObjectives()" style="background:none;border:none;color:#0284c7;cursor:pointer;text-decoration:underline;font-size:0.85rem;font-weight:600;padding:0;">
                ↻ Regenerate with AI
              </button>
            </div>`;
          break;

        case 'OUTDATED':
          setObjectiveSpinner(false);
          statusEl.removeAttribute('style');
          statusEl.className = 'ai-obj-banner ai-obj-outdated';
          statusEl.innerHTML = `
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
              <span>⚠️ Title/theme changed. Your edited objectives &amp; rationale were preserved.</span>
              <button type="button" onclick="forceRegenerateObjectives()" style="background:none;border:none;color:#0284c7;cursor:pointer;text-decoration:underline;font-size:0.85rem;font-weight:600;padding:0;">
                ↻ Regenerate with AI
              </button>
            </div>`;
          break;

        case 'MANUAL':
          setObjectiveSpinner(false);
          statusEl.removeAttribute('style');
          statusEl.className = 'ai-obj-banner ai-obj-manual';
          statusEl.innerHTML = `
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
              <span>✏️ Custom objectives / rationale entered.</span>
              <button type="button" onclick="forceRegenerateObjectives()" style="background:none;border:none;color:#0284c7;cursor:pointer;text-decoration:underline;font-size:0.85rem;font-weight:600;padding:0;">
                ↻ Regenerate with AI
              </button>
            </div>`;
          break;

        case 'ERROR':
          setObjectiveSpinner(false);
          statusEl.removeAttribute('style');
          statusEl.className = 'ai-obj-banner ai-obj-error';
          statusEl.innerHTML = `
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
              <span>⚠️ Could not auto-generate objectives &amp; rationale (${escapeHtml(errorMsg || 'service unavailable')}). You can enter them manually.</span>
              <button type="button" onclick="forceRegenerateObjectives()" style="background:none;border:none;color:#0284c7;cursor:pointer;text-decoration:underline;font-size:0.85rem;padding:0;">
                Retry with AI
              </button>
            </div>`;
          break;

        case 'WAITING':
        default:
          setObjectiveSpinner(false);
          const titleElWait = document.getElementById('f1_title') || document.querySelector('[name="title"]');
          const genElWait = document.getElementById('f2_general_objectives');
          const specElWait = document.getElementById('f2_specific_objectives');
          const curTitleWait = (titleElWait?.value || '').trim();
          const hasAnyObj = (genElWait && genElWait.value.trim() !== '') || (specElWait && specElWait.value.trim() !== '');
          if (!hasAnyObj && curTitleWait.length >= 4) {
            statusEl.style.cssText = 'display:block;margin-bottom:14px;padding:12px 16px;border-radius:6px;font-size:0.875rem;background:#f0f9ff;color:#0369a1;border:1px solid #bae6fd;';
            statusEl.innerHTML = `
              <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
                <span>💡 You can automatically generate SMART objectives based on your Title & Theme.</span>
                <button type="button" onclick="forceRegenerateObjectives()" style="background:#0284c7;color:#fff;border:none;border-radius:4px;padding:5px 12px;font-size:0.85rem;cursor:pointer;font-weight:600;">
                  ⚡ Generate Objectives with AI
                </button>
              </div>`;
          } else {
            statusEl.style.display = 'none';
            statusEl.innerHTML = '';
          }
          break;
      }
    }

    function checkManualObjectiveEdit() {
      const genEl = document.getElementById('f2_general_objectives');
      const specEl = document.getElementById('f2_specific_objectives');
      const ratEl = document.getElementById('f2_rationale');
      if (!genEl || !specEl) return;

      const curGen = genEl.value.trim();
      const curSpec = specEl.value.trim();
      const curRat = ratEl ? ratEl.value.trim() : '';

      if (curGen === '' && curSpec === '' && curRat === '') {
        isObjectivesProtected = false;
        renderObjectivesStatus('WAITING');
        return;
      }

      const isGenMatch = (lastAiGeneralObjective !== '' && curGen === lastAiGeneralObjective.trim());
      const isSpecMatch = (lastAiSpecificObjectives !== '' && curSpec === lastAiSpecificObjectives.trim());
      const isRatMatch = (curRat === '') || (lastAiRationale !== '' && curRat === lastAiRationale.trim());

      if (isGenMatch && isSpecMatch && isRatMatch) {
        isObjectivesProtected = false;
        renderObjectivesStatus('UPDATED');
      } else {
        isObjectivesProtected = true;
        renderObjectivesStatus('MANUAL');
      }
    }

    function forceRegenerateObjectives() {
      if (typeof isS2Editable !== 'undefined' && !isS2Editable) return;
      isObjectivesProtected = false;
      autoGenerateObjectives(true);
    }

    async function autoGenerateObjectives(forced = false, contextOverride = null) {
      if (typeof isS2Editable !== 'undefined' && !isS2Editable) return null;

      const genEl = document.getElementById('f2_general_objectives');
      const specEl = document.getElementById('f2_specific_objectives');
      const titleEl = document.getElementById('f1_title') || document.querySelector('[name="title"]');
      const themeEl = document.getElementById('f1_theme') || document.querySelector('[name="theme"]');
      if (!genEl || !specEl || !titleEl) return null;

      const currentTitle = contextOverride?.title ?? titleEl.value.trim();
      const currentTheme = contextOverride?.theme ?? (themeEl ? themeEl.value.trim() : '');

      if (currentTitle.length < 4) return null;

      // Protected manual content: never silently overwrite unless forced
      if (isObjectivesProtected && !forced) {
        renderObjectivesStatus('OUTDATED');
        return null;
      }

      // If already generating for this exact title & theme and not forced, return existing in-flight promise
      if (isObjGenerating && currentObjPromise && !forced && lastRequestedObjTitle === currentTitle && lastRequestedObjTheme === currentTheme) {
        return currentObjPromise;
      }

      // Clear pending debounce timer
      if (objDebounceTimer) {
        clearTimeout(objDebounceTimer);
        objDebounceTimer = null;
      }

      // Abort in-flight objective request & cancel pending evaluation
      if (typeof cancelPendingEvaluationGeneration === 'function') {
        cancelPendingEvaluationGeneration();
      }
      if (!isEvaluationEdited && typeof setEvaluationState === 'function') {
        setEvaluationState('GENERATING');
      }
      if (currentObjAbortController) {
        try {
          currentObjAbortController.abort();
        } catch (e) {}
      }
      currentObjAbortController = new AbortController();

      const requestId = ++currentObjRequestId;
      lastRequestedObjTitle = currentTitle;
      lastRequestedObjTheme = currentTheme;
      isObjGenerating = true;
      renderObjectivesStatus('GENERATING');

      const payload = {
        activity_id: <?= (int)$id ?>,
        title: currentTitle,
        theme: currentTheme,
        source: (document.getElementById('f1_source')?.value || document.querySelector('[name="source"]')?.value || '').trim(),
        target_participants: (document.getElementById('f1_target_participants')?.value || document.querySelector('[name="target_participants"]')?.value || '').trim(),
        involved_subjects: (document.getElementById('f2_involved_subjects')?.value || document.querySelector('[name="involved_subjects"]')?.value || '').trim(),
        rationale: (document.getElementById('f2_rationale')?.value || document.querySelector('[name="rationale"]')?.value || '').trim()
      };

      const execPromise = (async () => {
        try {
          const res = await fetch('<?= BASE_URL ?>/api/generate-objectives.php', {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json',
              'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify(payload),
            signal: currentObjAbortController.signal
          });

          // Stale check
          if (requestId !== currentObjRequestId || currentObjAbortController.signal.aborted) {
            return null;
          }

          // Verify title & theme haven't changed in the meantime
          const nowTitle = (titleEl.value || '').trim();
          const nowTheme = (themeEl ? themeEl.value.trim() : '');
          if (nowTitle.length >= 4 && (nowTitle !== currentTitle || nowTheme !== currentTheme)) {
            return null;
          }

          const rawText = await res.text();
          let data = null;
          try {
            data = JSON.parse(rawText);
          } catch (parseErr) {
            console.warn('Objectives API returned non-JSON:', rawText);
            throw new Error('Objectives service is busy. Please try again.');
          }

          if (res.ok && data && data.success && data.general_objective && data.specific_objectives) {
            // Check manual edit protection again before writing (in case user edited while fetch was in flight)
            if (isObjectivesProtected && !forced) {
              renderObjectivesStatus('OUTDATED');
              return null;
            }

            const specVal = Array.isArray(data.specific_objectives) ?
              data.specific_objectives.join('\n') :
              (data.specific_objectives || '');

            lastAiGeneralObjective = data.general_objective;
            lastAiSpecificObjectives = specVal;
            isObjectivesProtected = false;

            try {
              sessionStorage.setItem('sti_ai_gen_obj_' + hashStr(data.general_objective.trim()), '1');
              sessionStorage.setItem('sti_ai_spec_obj_' + hashStr(specVal.trim()), '1');
            } catch (e) {}

            genEl.value = data.general_objective;
            specEl.value = specVal;

            const ratEl = document.getElementById('f2_rationale');
            const ratVal = (data.rationale || data.academic_rationale || data.justification || '').trim();
            if (ratEl && ratVal && (!ratEl.value.trim() || forced)) {
              ratEl.value = ratVal;
              lastAiRationale = ratVal;
              try {
                sessionStorage.setItem('sti_ai_rationale_' + hashStr(ratVal), '1');
              } catch (e) {}
              ratEl.classList.remove('is-invalid');
              const eRat = document.getElementById('e_rationale');
              if (eRat) eRat.style.display = 'none';
              ratEl.dispatchEvent(new Event('input', {
                bubbles: true
              }));
              ratEl.dispatchEvent(new Event('change', {
                bubbles: true
              }));
            }

            // Dispatch input and change events so all listeners and validation recognize the new values
            genEl.dispatchEvent(new Event('input', {
              bubbles: true
            }));
            genEl.dispatchEvent(new Event('change', {
              bubbles: true
            }));
            specEl.dispatchEvent(new Event('input', {
              bubbles: true
            }));
            specEl.dispatchEvent(new Event('change', {
              bubbles: true
            }));

            // Subtle green pulse on objective & rationale textareas
            [genEl, specEl, ratEl].filter(Boolean).forEach(el => {
              el.style.transition = 'box-shadow 0.3s ease, border-color 0.3s ease';
              el.style.borderColor = '#22c55e';
              el.style.boxShadow = '0 0 0 3px rgba(34, 197, 94, 0.2)';
              setTimeout(() => {
                el.style.borderColor = '';
                el.style.boxShadow = '';
              }, 1000);
            });

            // Clear validation errors if showing
            const eGen = document.getElementById('e_general_objectives');
            const eSpec = document.getElementById('e_specific_objectives');
            if (eGen) eGen.style.display = 'none';
            if (eSpec) eSpec.style.display = 'none';
            genEl.classList.remove('is-invalid');
            specEl.classList.remove('is-invalid');

            // Also clear banner if step 2 was invalid
            const banner2 = document.getElementById('err-banner-2');
            if (banner2 && !document.querySelector('#panel-2 .is-invalid')) {
              banner2.style.display = 'none';
            }

            renderObjectivesStatus('UPDATED');

            if (requestId === currentObjRequestId) {
              isObjGenerating = false;
              setObjectiveSpinner(false);
            }

            // Automatic cascade step: trigger evaluation tool auto-generation
            if (typeof triggerAutomaticEvaluation === 'function') {
              triggerAutomaticEvaluation(true);
            }

            return {
              general_objective: data.general_objective,
              specific_objectives: specVal
            };
          } else {
            throw new Error(data.error || 'Empty or invalid response from AI.');
          }
        } catch (err) {
          if (err.name === 'AbortError') return null;
          if (requestId !== currentObjRequestId) return null;
          console.warn('autoGenerateObjectives error:', err);
          renderObjectivesStatus('ERROR', err.message);
          return null;
        } finally {
          if (requestId === currentObjRequestId) {
            isObjGenerating = false;
            currentObjPromise = null;
            setObjectiveSpinner(false);
          }
        }
      })();

      currentObjPromise = execPromise;
      return execPromise;
    }

    // Connect Theme changes to Objectives cascade - Single authoritative handler
    document.addEventListener('activityThemeChanged', (e) => {
      const detail = e.detail || {};
      const titleEl = document.getElementById('f1_title') || document.querySelector('[name="title"]');
      const curTitle = detail.title || (titleEl ? titleEl.value.trim() : '');
      const curTheme = (detail.theme || '').trim();

      if (curTitle.length < 4) return;
      if (typeof isS2Editable !== 'undefined' && !isS2Editable) return;

      if (detail.triggerSource === 'auto_theme') {
        cancelPendingObjectivesGeneration();
        const genEl = document.getElementById('f2_general_objectives');
        const specEl = document.getElementById('f2_specific_objectives');
        const hasObjectives = (genEl && genEl.value.trim() !== '') || (specEl && specEl.value.trim() !== '');
        if (isObjectivesProtected || hasObjectives) {
          renderObjectivesStatus('OUTDATED');
        } else {
          autoGenerateObjectives(false, {
            title: curTitle,
            theme: curTheme
          });
        }
      } else if (detail.triggerSource === 'manual_theme_regen') {
        cancelPendingObjectivesGeneration();
        if (typeof cancelPendingEvaluationGeneration === 'function') {
          cancelPendingEvaluationGeneration();
        }
        if (!isEvaluationEdited && typeof setEvaluationState === 'function') {
          setEvaluationState('GENERATING');
        }
        autoGenerateObjectives(true, {
          title: curTitle,
          theme: curTheme
        });
      } else if (detail.triggerSource === 'manual_theme') {
        cancelPendingObjectivesGeneration();
        if (typeof cancelPendingEvaluationGeneration === 'function') {
          cancelPendingEvaluationGeneration();
        }
        if (!isEvaluationEdited && typeof setEvaluationState === 'function') {
          setEvaluationState('GENERATING');
        }
        if (isObjectivesProtected) {
          renderObjectivesStatus('OUTDATED');
          if (typeof triggerAutomaticEvaluation === 'function') {
            triggerAutomaticEvaluation(false);
          }
        } else {
          objDebounceTimer = setTimeout(() => {
            autoGenerateObjectives(false, {
              title: curTitle,
              theme: curTheme
            });
          }, 800);
        }
      }
    });

    function setupAutomaticObjectivesOnEdit() {
      const genEl = document.getElementById('f2_general_objectives');
      const specEl = document.getElementById('f2_specific_objectives');
      const titleEl = document.getElementById('f1_title') || document.querySelector('[name="title"]');
      const themeEl = document.getElementById('f1_theme') || document.querySelector('[name="theme"]');
      if (!genEl || !specEl) return;

      const initialGen = genEl.value.trim();
      const initialSpec = specEl.value.trim();
      const initialTitle = (titleEl ? titleEl.value.trim() : '');
      const initialTheme = (themeEl ? themeEl.value.trim() : '');

      if (initialGen !== '' || initialSpec !== '') {
        lastAiGeneralObjective = initialGen;
        lastAiSpecificObjectives = initialSpec;
        isObjectivesProtected = true;
        renderObjectivesStatus('UPDATED');
      } else {
        isObjectivesProtected = false;
        renderObjectivesStatus('WAITING');
        // Auto-generate objectives if draft has valid title (>=4 chars) and Section 2 is editable
        if (initialTitle.length >= 4 && isS2Editable) {
          objDebounceTimer = setTimeout(() => {
            autoGenerateObjectives(false, {
              title: titleEl ? titleEl.value.trim() : initialTitle,
              theme: themeEl ? themeEl.value.trim() : initialTheme
            });
          }, 700);
        }
      }

      genEl.addEventListener('input', checkManualObjectiveEdit);
      specEl.addEventListener('input', checkManualObjectiveEdit);
      const ratElInit = document.getElementById('f2_rationale');
      if (ratElInit) {
        lastAiRationale = ratElInit.value.trim();
        ratElInit.addEventListener('input', checkManualObjectiveEdit);
      }
    }
    window.setupAutomaticObjectives = setupAutomaticObjectivesOnEdit;

    // Expose helpers globally
    window.generateObjectives = function(forced = false) {
      return autoGenerateObjectives(forced);
    };
    window.autoGenerateObjectives = autoGenerateObjectives;
    window.forceRegenerateObjectives = forceRegenerateObjectives;

    // Automatic AI Theme Generation
    let isThemeManuallyEdited = false;
    let lastAiGeneratedTheme = '';
    let lastGeneratedTitle = '';
    let lastRequestedThemeTitle = '';
    let currentThemeRequestId = 0;
    let currentThemeAbortController = null;
    let themeDebounceTimer = null;
    let isThemeGenerating = false;
    let currentThemePromise = null;
    let isDraftSavingPending = false;
    let isBypassingThemeWaitOnDraft = false;

    function cancelPendingThemeGeneration() {
      if (themeDebounceTimer) {
        clearTimeout(themeDebounceTimer);
        themeDebounceTimer = null;
      }
      if (currentThemeAbortController) {
        try {
          currentThemeAbortController.abort();
        } catch (e) {}
        currentThemeAbortController = null;
      }
      isThemeGenerating = false;
      currentThemePromise = null;
      setThemeSpinner(false);
    }

    function setupAutomaticThemeGeneration() {
      const titleEl = document.getElementById('f1_title') || document.querySelector('[name="title"]');
      const themeEl = document.getElementById('f1_theme') || document.querySelector('[name="theme"]');
      if (!titleEl || !themeEl) return;

      const initialTheme = themeEl.value.trim();
      const initialTitle = titleEl.value.trim();
      lastGeneratedTitle = initialTitle;

      if (initialTheme !== '') {
        lastAiGeneratedTheme = initialTheme;
        isThemeManuallyEdited = false;
        renderThemeStatus('SUCCESS');
      } else {
        isThemeManuallyEdited = false;
        renderThemeStatus('WAITING');
        if (initialTitle.length >= 4 && isS1Editable) {
          themeDebounceTimer = setTimeout(() => {
            autoGenerateTheme(false);
          }, 500);
        }
      }

      themeEl.addEventListener('input', () => {
        const val = themeEl.value.trim();
        if (val === '') {
          isThemeManuallyEdited = false;
          if (titleEl.value.trim().length >= 4) {
            cancelPendingThemeGeneration();
            cancelPendingObjectivesGeneration();
            if (typeof cancelPendingEvaluationGeneration === 'function') cancelPendingEvaluationGeneration();
            themeDebounceTimer = setTimeout(() => autoGenerateTheme(true), 800);
          } else {
            renderThemeStatus('WAITING');
          }
        } else if (val !== lastAiGeneratedTheme) {
          isThemeManuallyEdited = true;
          renderThemeStatus('MANUAL');

          document.dispatchEvent(new CustomEvent('activityThemeChanged', {
            bubbles: true,
            detail: {
              theme: val,
              title: titleEl.value.trim(),
              isAiGenerated: false,
              isManual: true,
              triggerSource: 'manual_theme'
            }
          }));
        } else {
          isThemeManuallyEdited = false;
          renderThemeStatus('SUCCESS');
        }
      });

      titleEl.addEventListener('input', () => {
        const newTitle = titleEl.value.trim();
        cancelPendingThemeGeneration();
        cancelPendingObjectivesGeneration();
        if (typeof cancelPendingEvaluationGeneration === 'function') cancelPendingEvaluationGeneration();

        // If title changed to a new activity context, reset evaluation tool to generating and clear manual edit flag
        if (newTitle !== lastGeneratedTitle) {
          isEvaluationEdited = false; // Reset manual edit flag for new activity context
          lastEvaluationHash = ''; // Reset hash so new topic generates cleanly
          if (newTitle.length >= 4 && typeof setEvaluationState === 'function') {
            setEvaluationState('GENERATING');
          }
        }

        if (!isObjectivesProtected && newTitle !== lastGeneratedTitle) {
          const genEl = document.getElementById('f2_general_objectives') || document.querySelector('[name="general_objectives"]');
          const specEl = document.getElementById('f2_specific_objectives') || document.querySelector('[name="specific_objectives"]');
          if (genEl) genEl.value = '';
          if (specEl) specEl.value = '';
          lastAiGeneralObjective = '';
          lastAiSpecificObjectives = '';
          renderObjectivesStatus('WAITING');
        }

        document.dispatchEvent(new CustomEvent('activityTitleChanged', {
          bubbles: true,
          detail: {
            title: newTitle,
            previousTitle: lastGeneratedTitle
          }
        }));

        if (newTitle.length < 4) {
          if (!isThemeManuallyEdited && themeEl.value.trim() === '') {
            renderThemeStatus('WAITING');
          }
          return;
        }

        if (newTitle === lastGeneratedTitle) return;

        if (isThemeManuallyEdited) {
          renderThemeStatus('OUTDATED');
          if (isObjectivesProtected) {
            renderObjectivesStatus('OUTDATED');
            if (typeof triggerAutomaticEvaluation === 'function') {
              triggerAutomaticEvaluation(false);
            }
          } else {
            objDebounceTimer = setTimeout(() => {
              autoGenerateObjectives(false, {
                title: newTitle,
                theme: themeEl.value.trim()
              });
            }, 800);
          }
          return;
        }

        themeDebounceTimer = setTimeout(() => {
          autoGenerateTheme(false);
        }, 800);
      });
    }

    async function autoGenerateTheme(forced = false) {
      const titleEl = document.getElementById('f1_title') || document.querySelector('[name="title"]');
      const themeEl = document.getElementById('f1_theme') || document.querySelector('[name="theme"]');
      if (!titleEl || !themeEl) return null;

      const titleVal = titleEl.value.trim();
      if (titleVal.length < 4) return null;

      if (isThemeManuallyEdited && !forced) {
        renderThemeStatus('OUTDATED');
        return null;
      }

      // If already generating for this exact title and not forced, return existing in-flight promise
      if (isThemeGenerating && currentThemePromise && !forced && lastRequestedThemeTitle === titleVal) {
        return currentThemePromise;
      }

      // Clear any pending debounce timer
      if (themeDebounceTimer) {
        clearTimeout(themeDebounceTimer);
        themeDebounceTimer = null;
      }

      if (typeof cancelPendingEvaluationGeneration === 'function') {
        cancelPendingEvaluationGeneration();
      }
      if (currentThemeAbortController) {
        try {
          currentThemeAbortController.abort();
        } catch (e) {}
      }
      currentThemeAbortController = new AbortController();

      const requestId = ++currentThemeRequestId;
      lastRequestedThemeTitle = titleVal;
      isThemeGenerating = true;
      renderThemeStatus('GENERATING');

      const payload = {
        activity_id: <?= (int)$id ?>,
        title: titleVal,
        source: (document.querySelector('[name="source"]')?.value || '').trim(),
        target_participants: (document.querySelector('[name="target_participants"]')?.value || '').trim(),
        venue: (document.querySelector('[name="venue"]')?.value || '').trim(),
        involved_subjects: (document.querySelector('[name="involved_subjects"]')?.value || '').trim(),
        rationale: (document.querySelector('[name="rationale"]')?.value || '').trim()
      };

      const execPromise = (async () => {
        try {
          const res = await fetch('<?= BASE_URL ?>/api/generate-theme.php', {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json',
              'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify(payload),
            signal: currentThemeAbortController.signal
          });

          const currentTitleNow = (titleEl ? titleEl.value.trim() : '');
          if (requestId !== currentThemeRequestId || currentThemeAbortController.signal.aborted || currentTitleNow !== titleVal) {
            return null;
          }

          const rawText = await res.text();
          let data = null;
          try {
            data = JSON.parse(rawText);
          } catch (parseErr) {
            console.warn('Theme API returned non-JSON:', rawText);
            throw new Error('Theme generation service is busy. You can enter your theme manually or retry.');
          }

          if (res.ok && data && data.success && data.theme) {
            // Check again: if user manually edited the theme while fetch was in flight, do not overwrite!
            if (isThemeManuallyEdited && !forced) {
              renderThemeStatus('OUTDATED');
              return null;
            }

            lastAiGeneratedTheme = data.theme;
            lastGeneratedTitle = titleVal;
            isThemeManuallyEdited = false;
            try {
              sessionStorage.setItem('sti_ai_theme_' + data.theme.trim(), '1');
            } catch (e) {}

            themeEl.value = data.theme;
            themeEl.dispatchEvent(new Event('change', {
              bubbles: true
            }));

            const errEl = document.getElementById('e_theme');
            if (errEl) errEl.style.display = 'none';
            themeEl.classList.remove('is-invalid');

            themeEl.style.transition = 'box-shadow 0.3s ease, border-color 0.3s ease';
            themeEl.style.borderColor = '#22c55e';
            themeEl.style.boxShadow = '0 0 0 3px rgba(34, 197, 94, 0.2)';
            setTimeout(() => {
              themeEl.style.borderColor = '';
              themeEl.style.boxShadow = '';
            }, 1000);

            renderThemeStatus('SUCCESS');

            document.dispatchEvent(new CustomEvent('activityThemeChanged', {
              bubbles: true,
              detail: {
                theme: data.theme,
                title: titleVal,
                isAiGenerated: true,
                isManual: false,
                triggerSource: forced ? 'manual_theme_regen' : 'auto_theme'
              }
            }));

            return data.theme;
          } else {
            throw new Error(data.error || 'Empty or invalid response from AI.');
          }
        } catch (err) {
          if (err.name === 'AbortError') return null;
          if (requestId !== currentThemeRequestId) return null;
          console.warn('autoGenerateTheme error:', err);
          renderThemeStatus('ERROR', err.message);
          return null;
        } finally {
          if (requestId === currentThemeRequestId) {
            isThemeGenerating = false;
            currentThemePromise = null;
            setThemeSpinner(false);
          }
        }
      })();

      currentThemePromise = execPromise;
      return execPromise;
    }

    function setThemeSpinner(show) {
      const spinner = document.getElementById('themeInputSpinner');
      const input = document.getElementById('f1_theme');
      if (spinner) {
        spinner.style.display = show ? 'inline-flex' : 'none';
      }
      if (input) {
        input.setAttribute('aria-busy', show ? 'true' : 'false');
      }
    }

    function forceRegenerateTheme() {
      isThemeManuallyEdited = false;
      autoGenerateTheme(true);
    }

    function renderThemeStatus(state, errorMsg = '') {
      const statusEl = document.getElementById('themeAiStatus');
      if (!statusEl) return;

      switch (state) {
        case 'GENERATING':
          setThemeSpinner(true);
          statusEl.innerHTML = `<span class="visually-hidden" style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0;" role="status">Generating theme with AI...</span>`;
          break;

        case 'DEBOUNCING':
          setThemeSpinner(false);
          break;

        case 'SUCCESS':
          setThemeSpinner(false);
          statusEl.innerHTML = `
            <div style="font-size: 0.8rem; display: flex; align-items: center; justify-content: flex-end; gap: 6px; flex-wrap: wrap;">
              <button type="button" onclick="forceRegenerateTheme()" style="background: none; border: none; color: #0284c7; cursor: pointer; text-decoration: underline; font-size: 0.8rem; padding: 0;">
                ↻ Regenerate
              </button>
            </div>`;
          break;

        case 'MANUAL':
          setThemeSpinner(false);
          statusEl.innerHTML = `
            <div style="font-size: 0.8rem; color: #64748b; display: flex; align-items: center; justify-content: space-between; gap: 6px; flex-wrap: wrap;">
              <span>Custom theme entered.</span>
              <button type="button" onclick="forceRegenerateTheme()" style="background: none; border: none; color: #0284c7; cursor: pointer; text-decoration: underline; font-size: 0.8rem; padding: 0;">
                ↻ Regenerate
              </button>
            </div>`;
          break;

        case 'OUTDATED':
          setThemeSpinner(false);
          statusEl.innerHTML = `
            <div style="font-size: 0.8rem; color: #b45309; display: flex; align-items: center; justify-content: space-between; gap: 6px; flex-wrap: wrap;">
              <span>⚠️ Activity title changed. Your edited theme was preserved.</span>
              <button type="button" onclick="forceRegenerateTheme()" style="background: none; border: none; color: #0284c7; cursor: pointer; text-decoration: underline; font-size: 0.8rem; padding: 0;">
                ↻ Regenerate
              </button>
            </div>`;
          break;

        case 'ERROR':
          setThemeSpinner(false);
          const themeInputEdit = document.getElementById('f1_theme');
          if (themeInputEdit) {
            themeInputEdit.readOnly = false;
            themeInputEdit.disabled = false;
          }

          let displayErrorText = '';
          const lowerMsg = (errorMsg || '').toLowerCase();
          if (lowerMsg.includes('unexpected response') || lowerMsg.includes('parse') || lowerMsg.includes('empty or invalid')) {
            displayErrorText = 'The AI returned an unexpected response. Please try again.';
          } else if (lowerMsg.includes('service') || lowerMsg.includes('curl') || lowerMsg.includes('http') || lowerMsg.includes('offline') || lowerMsg.includes('unavailable')) {
            displayErrorText = `AI theme service unavailable (${escapeHtml(errorMsg || 'service offline')}).`;
          } else {
            displayErrorText = escapeHtml(errorMsg || 'The AI returned an unexpected response. Please try again.');
          }

          statusEl.innerHTML = `
            <div style="font-size: 0.8rem; color: #b45309; display: flex; align-items: center; justify-content: space-between; gap: 6px; flex-wrap: wrap;">
              <span>⚠️ ${displayErrorText} You can enter your theme manually.</span>
              <button type="button" onclick="forceRegenerateTheme()" style="background: none; border: none; color: #0284c7; cursor: pointer; text-decoration: underline; font-size: 0.8rem; padding: 0;">
                Retry
              </button>
            </div>`;
          break;

        case 'WAITING':
        default:
          setThemeSpinner(false);
          const titleElWaiting = document.getElementById('f1_title') || document.querySelector('[name="title"]');
          const themeElWaiting = document.getElementById('f1_theme') || document.querySelector('[name="theme"]');
          const curTitleWaiting = (titleElWaiting?.value || '').trim();
          const curThemeWaiting = (themeElWaiting?.value || '').trim();
          if (curTitleWaiting.length >= 4 && curThemeWaiting === '' && isS1Editable) {
            statusEl.innerHTML = `
              <div style="font-size: 0.8rem; display: flex; align-items: center; justify-content: flex-end; gap: 6px; flex-wrap: wrap;">
                <button type="button" onclick="forceRegenerateTheme()" style="background: none; border: none; color: #0284c7; cursor: pointer; text-decoration: underline; font-size: 0.8rem; padding: 0;">
                  ⚡ Generate Theme with AI
                </button>
              </div>`;
          } else {
            statusEl.innerHTML = '';
          }
          break;
      }
    }

    // Expose helpers globally
    window.autoGenerateTheme = autoGenerateTheme;
    window.forceRegenerateTheme = forceRegenerateTheme;

    // Initialize all listeners
    let isAutoCascadeInitialized = false;

    function initAutoThemeAndObjectives() {
      if (isAutoCascadeInitialized) return;
      isAutoCascadeInitialized = true;
      setupAutomaticThemeGeneration();
      setupAutomaticObjectivesOnEdit();
      setupEvaluationAutoUpdateListeners();
      serializeEvaluationQuestions();
      renderQuestions();
      updateTotal();

      // Zero Unsolicited Regeneration on Page Load:
      // If questions already exist, mark as READY and compute initial hash to prevent regeneration
      const curTitle = (document.getElementById('f1_title')?.value || '').trim();
      const curTheme = (document.getElementById('f1_theme')?.value || '').trim();
      const curGen = (document.getElementById('f2_general_objectives')?.value || '').trim();
      const curSpec = (document.getElementById('f2_specific_objectives')?.value || '').trim();
      lastEvaluationHash = JSON.stringify({
        curTitle,
        curTheme,
        curGen,
        curSpec
      });

      if (questionsList && questionsList.length > 0) {
        isEvaluationEdited = true;
        setEvaluationState('READY');
      } else {
        const missing = [];
        if (!curTitle || curTitle.length < 4) missing.push('activity title (at least 4 characters)');
        if (!curTheme) missing.push('activity theme');
        if (!curGen && !curSpec) missing.push('activity objectives (general or specific)');
        const msg = missing.length > 0 ? ('Please complete the ' + missing.join(', ') + ' before generating evaluation questions.') : '';
        setEvaluationState('EMPTY', msg);
      }
      lastEvaluationState = getObjectivesAndKpisState();
    }

    if (document.readyState === 'interactive' || document.readyState === 'complete') {
      initAutoThemeAndObjectives();
    } else {
      document.addEventListener('DOMContentLoaded', initAutoThemeAndObjectives);
    }

    // CSS for spinner if not defined
    if (!document.getElementById('style-spin-animation')) {
      const s = document.createElement('style');
      s.id = 'style-spin-animation';
      s.textContent = '@keyframes spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }';
      document.head.appendChild(s);
    }

    // Create Google Form Handler
    let isCreatingGoogleForm = false;

    async function handleCreateGoogleForm() {
      if (isCreatingGoogleForm) return;

      const btn = document.getElementById('btnCreateGoogleForm');
      const spinner = document.getElementById('btnCreateGoogleFormSpinner');
      const btnText = document.getElementById('btnCreateGoogleFormText');
      const statusMsg = document.getElementById('googleFormStatusMessage');
      const linkInput = document.getElementById('f9_eval_form_link');

      function showStatus(text, type = 'error') {
        if (!statusMsg) return;
        statusMsg.style.display = 'block';
        if (type === 'success') {
          statusMsg.style.background = '#d1e7dd';
          statusMsg.style.color = '#0f5132';
          statusMsg.style.border = '1px solid #badbcc';
          statusMsg.innerHTML = '✅ ' + text;
        } else if (type === 'info') {
          statusMsg.style.background = '#cff4fc';
          statusMsg.style.color = '#055160';
          statusMsg.style.border = '1px solid #b6effb';
          statusMsg.innerHTML = 'ℹ️ ' + text;
        } else {
          statusMsg.style.background = '#fff3cd';
          statusMsg.style.color = '#664d03';
          statusMsg.style.border = '1px solid #ffecb5';
          statusMsg.innerHTML = text;
        }
      }

      function showManualGoogleFormHelper(reasonText) {
        if (!statusMsg) return;
        let friendlyReason = reasonText;
        if (reasonText.toLowerCase().includes('expired or revoked') || reasonText.toLowerCase().includes('oauth')) {
          friendlyReason = 'The automated Google connection has expired. Please use the quick manual setup below:';
        }
        statusMsg.style.display = 'block';
        statusMsg.style.background = '#fffbeb';
        statusMsg.style.color = '#92400e';
        statusMsg.style.border = '1px solid #fde68a';
        statusMsg.innerHTML = `
          <div style="display:flex; flex-direction:column; gap:8px;">
            <div>
              ⚠️ <strong>Google Forms Quick Setup:</strong> ${escapeHtml(friendlyReason)}
            </div>
            <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:center;">
              <button type="button" class="btn btn-sm btn-outline-primary" onclick="copyEvaluationQuestionsForGoogleForm()" style="display:inline-flex; align-items:center; gap:5px; font-size:0.75rem; padding:5px 12px; background:#fff; font-weight:600; cursor:pointer;">
                📋 Copy All Evaluation Questions
              </button>
              <a href="https://forms.new" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-primary" style="display:inline-flex; align-items:center; gap:5px; font-size:0.75rem; padding:5px 12px; text-decoration:none; font-weight:600; cursor:pointer;">
                🔗 Open Google Forms (forms.new) ↗
              </a>
              <span id="copyQuestionsFeedback" style="display:none; font-size:0.75rem; color:#16a34a; font-weight:600;">✓ Questions copied to clipboard!</span>
            </div>
            <div style="font-size:0.75rem; color:#64748b; line-height:1.3;">
              Tip: Click <strong>"Copy All Evaluation Questions"</strong>, open Google Forms in a new tab, paste your questions, then copy the form link (e.g., <code>https://forms.gle/...</code>) into the box above. To restore 1-click automated creation, ask your System Administrator to reconnect Google Forms.
            </div>
          </div>
        `;
        if (linkInput) {
          linkInput.focus();
        }
      }

      // Read activity ID if available
      const actIdEl = document.getElementById('proposalActivityId') || document.querySelector('[name="activity_id"]');
      const activityId = actIdEl && actIdEl.value ? parseInt(actIdEl.value, 10) : 0;

      // Ensure evaluation questions are serialized and gathered from memory / DOM
      if (typeof serializeEvaluationQuestions === 'function') {
        serializeEvaluationQuestions();
      }

      let currentQuestions = [];
      if (typeof questionsList !== 'undefined' && Array.isArray(questionsList) && questionsList.length > 0) {
        currentQuestions = questionsList;
      } else {
        const hiddenInput = document.getElementById('f10_evaluation_questions');
        if (hiddenInput && hiddenInput.value) {
          try {
            currentQuestions = JSON.parse(hiddenInput.value);
          } catch (e) {}
        }
      }

      if (!currentQuestions || !Array.isArray(currentQuestions) || currentQuestions.length === 0) {
        showStatus('⚠️ Please generate or add evaluation questions first before creating a Google Form.', 'warning');
        return;
      }

      const title = (document.getElementById('f1_title')?.value || document.querySelector('[name="title"]')?.value || '').trim() || 'Activity Evaluation';

      // Prevent duplicate requests
      isCreatingGoogleForm = true;
      if (btn) btn.disabled = true;
      if (spinner) spinner.style.display = 'inline-block';
      if (btnText) btnText.textContent = 'Creating Form...';
      if (statusMsg) statusMsg.style.display = 'none';

      try {
        const response = await fetch('<?= BASE_URL ?>/api/create-google-form.php', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json'
          },
          body: JSON.stringify({
            activity_id: activityId,
            title: title,
            questions: currentQuestions
          })
        });

        const resText = await response.text();
        let data = null;
        try {
          data = JSON.parse(resText);
        } catch (e) {
          console.warn('Google Form API returned non-JSON:', resText);
        }

        if (response.ok && data && data.success && (data.form_url || data.responder_uri)) {
          const url = data.form_url || data.responder_uri;
          if (linkInput) {
            linkInput.value = url;
            linkInput.classList.remove('is-invalid');
            const errSpan = document.getElementById('e_eval_form_link');
            if (errSpan) errSpan.style.display = 'none';
          }
          if (data.updated_at) {
            const lastKnownEl = document.getElementById('proposalLastKnownUpdatedAt');
            if (lastKnownEl) {
              lastKnownEl.value = data.updated_at;
            }
          }
          showStatus(data.message || 'Google Form created successfully! Link populated.', 'success');
        } else {
          // Handle response cleanly without exposing credentials or sensitive tokens
          const errMsg = (data && data.error) ? String(data.error) : '';
          if (errMsg.toLowerCase().includes('already been created') && (data.form_url || data.responder_uri)) {
            if (linkInput && !linkInput.value) {
              linkInput.value = data.form_url || data.responder_uri;
            }
            showStatus('A Google Form has already been created for this activity.', 'info');
          } else {
            showManualGoogleFormHelper(errMsg || 'Google Forms automated API is in manual mode. You can easily copy your questions and open Google Forms below.');
          }
        }
      } catch (err) {
        showManualGoogleFormHelper('Google Forms automated API service is currently unavailable. You can copy your questions and open Google Forms below.');
      } finally {
        isCreatingGoogleForm = false;
        if (btn) btn.disabled = false;
        if (spinner) spinner.style.display = 'none';
        if (btnText) btnText.textContent = 'Create Google Form';
      }
    }

    // Helper to copy all evaluation questions in a clean, structured format for Microsoft Forms
    function copyEvaluationQuestionsForMicrosoftForms() {
      let questions = (typeof questionsList !== 'undefined' && Array.isArray(questionsList) && questionsList.length > 0) ? questionsList : [];
      if (questions.length === 0) {
        const hiddenInput = document.getElementById('f10_evaluation_questions');
        if (hiddenInput && hiddenInput.value) {
          try {
            questions = JSON.parse(hiddenInput.value);
          } catch (e) {}
        }
      }
      if (questions.length === 0) {
        const titleEl = document.getElementById('f1_title') || document.querySelector('[name="title"]');
        const themeEl = document.getElementById('f1_theme') || document.querySelector('[name="theme"]');
        const genEl = document.getElementById('f2_general_objectives') || document.querySelector('[name="general_objectives"]');
        const specEl = document.getElementById('f2_specific_objectives') || document.querySelector('[name="specific_objectives"]');
        questions = generateClientSideFallbackQuestions(titleEl?.value || '', themeEl?.value || '', genEl?.value || '', specEl?.value || '');
      }

      const actTitle = (document.getElementById('f1_title')?.value || document.querySelector('[name="title"]')?.value || 'Activity Evaluation').trim();
      const actTheme = (document.getElementById('f1_theme')?.value || document.querySelector('[name="theme"]')?.value || '').trim();

      let text = `STI COLLEGE - ACTIVITY EVALUATION FORM (MICROSOFT FORMS)\n`;
      text += `Activity Title: ${actTitle}\n`;
      if (actTheme) text += `Theme: ${actTheme}\n`;
      text += `\nSETUP INSTRUCTIONS FOR MICROSOFT FORMS (forms.office.com):\n`;
      text += `1. Sign in to https://forms.office.com using your STI Microsoft 365 Account (@sti.edu.ph).\n`;
      text += `2. Click "+ New Form" and set Title to: "${actTitle}".\n`;
      text += `3. Add the following questions:\n\n`;
      text += `[QUESTION 1 - TEXT (Required)]\n`;
      text += `Title: Section / Class Code\n`;
      text += `Type: Text (Short Answer)\n`;
      text += `Required: Yes\n\n`;
      text += `[EVALUATION QUESTIONS - RATING (Likert Scale 1 to 4: 1=Strongly Disagree, 2=Disagree, 3=Agree, 4=Strongly Agree)]\n`;

      let ratingNum = 1;
      let textNum = 1;
      questions.forEach(q => {
        const qText = (q.question || q.title || '').trim();
        if (!qText || qText.toLowerCase() === 'section') return;
        const qType = (q.type || 'rating').toLowerCase();
        if (qType === 'rating') {
          text += `Q${ratingNum++} [Rating - 4 Levels]: ${qText}\n`;
        } else {
          text += `Q${textNum++} [Text / Long Feedback]: ${qText}\n`;
        }
      });

      text += `\n4. In Microsoft Forms, click "Collect responses" -> Copy Link (e.g. https://forms.office.com/r/...) and paste into the evaluation link field.\n`;

      function showCopiedNotice() {
        const fb = document.getElementById('copyQuestionsFeedback');
        if (fb) {
          fb.style.display = 'inline';
          fb.textContent = '✓ Questions copied for Microsoft Forms!';
          setTimeout(() => {
            fb.style.display = 'none';
          }, 4000);
        } else {
          alert('Evaluation questions copied for Microsoft Forms!');
        }
      }

      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(showCopiedNotice).catch(() => fallbackCopyText(text));
      } else {
        fallbackCopyText(text);
      }

      function fallbackCopyText(str) {
        const ta = document.createElement('textarea');
        ta.value = str;
        ta.style.position = 'fixed';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        try {
          document.execCommand('copy');
          showCopiedNotice();
        } catch (e) {
          alert('Please copy questions manually:\n\n' + str);
        }
        ta.remove();
      }
    }

    // Helper to copy all evaluation questions in a clean, structured format for Google Forms
    function copyEvaluationQuestionsForGoogleForm() {
      let questions = (typeof questionsList !== 'undefined' && Array.isArray(questionsList) && questionsList.length > 0) ? questionsList : [];
      if (questions.length === 0) {
        const hiddenInput = document.getElementById('f10_evaluation_questions');
        if (hiddenInput && hiddenInput.value) {
          try {
            questions = JSON.parse(hiddenInput.value);
          } catch (e) {}
        }
      }
      if (questions.length === 0) {
        const titleEl = document.getElementById('f1_title') || document.querySelector('[name="title"]');
        const themeEl = document.getElementById('f1_theme') || document.querySelector('[name="theme"]');
        const genEl = document.getElementById('f2_general_objectives') || document.querySelector('[name="general_objectives"]');
        const specEl = document.getElementById('f2_specific_objectives') || document.querySelector('[name="specific_objectives"]');
        questions = generateClientSideFallbackQuestions(titleEl?.value || '', themeEl?.value || '', genEl?.value || '', specEl?.value || '');
      }

      const actTitle = (document.getElementById('f1_title')?.value || document.querySelector('[name="title"]')?.value || 'Activity Evaluation').trim();
      const actTheme = (document.getElementById('f1_theme')?.value || document.querySelector('[name="theme"]')?.value || '').trim();

      let text = `ACTIVITY EVALUATION FORM\n`;
      text += `Title: ${actTitle}\n`;
      if (actTheme) text += `Theme: ${actTheme}\n`;
      text += `\nINSTRUCTIONS:\n`;
      text += `Please evaluate this activity honestly. For rating questions, use the following scale:\n`;
      text += `4 - Strongly Agree\n3 - Agree\n2 - Disagree\n1 - Strongly Disagree\n\n`;
      text += `--- PARTICIPANT PROFILE ---\n`;
      text += `1. Section: [Short Answer - Required]\n\n`;
      text += `--- EVALUATION QUESTIONS ---\n`;

      let ratingNum = 1;
      let textNum = 1;
      questions.forEach(q => {
        const qText = (q.question || q.title || '').trim();
        if (!qText || qText.toLowerCase() === 'section') return;
        const qType = (q.type || 'rating').toLowerCase();
        if (qType === 'rating') {
          text += `${ratingNum++}. ${qText} (Scale: 1-4)\n`;
        } else {
          text += `Feedback ${textNum++}: ${qText} (Paragraph Text)\n`;
        }
      });

      function showCopiedNotice() {
        const fb = document.getElementById('copyQuestionsFeedback');
        if (fb) {
          fb.style.display = 'inline';
          setTimeout(() => {
            fb.style.display = 'none';
          }, 4000);
        } else {
          alert('Evaluation questions copied to clipboard!');
        }
      }

      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(showCopiedNotice).catch(() => fallbackCopyText(text));
      } else {
        fallbackCopyText(text);
      }

      function fallbackCopyText(str) {
        const ta = document.createElement('textarea');
        ta.value = str;
        ta.style.position = 'fixed';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        try {
          document.execCommand('copy');
          showCopiedNotice();
        } catch (e) {
          alert('Please copy questions manually:\n\n' + str);
        }
        document.body.removeChild(ta);
      }
    }
  </script>
  <script src="https://unpkg.com/konva@9/konva.min.js"></script>
  <script src="<?= BASE_URL ?>/assets/js/floorplan.js?v=<?= filemtime(__DIR__ . '/../assets/js/floorplan.js') ?>"></script>
  <!-- AI Evaluation Preview Modal -->
  <div id="previewModal" class="modal fade" tabindex="-1" style="display: none; background:rgba(10,22,40,0.6); backdrop-filter:blur(8px); -webkit-backdrop-filter:blur(8px);">
    <div class="modal-dialog modal-dialog-centered modal-lg" style="max-width: 600px;">
      <div class="modal-content" style="border-radius: 12px; box-shadow: 0 16px 40px rgba(0,0,0,0.3); border: 1px solid var(--border, #cbd5e1);">
        <div class="modal-header" style="border-bottom: 1px solid var(--border); padding: 16px 20px; display: flex; justify-content: space-between; align-items: center;">
          <h5 class="modal-title" style="font-size: 1rem; font-weight: 700; color: var(--text-main); margin: 0;">👁 Preview Evaluation Tool</h5>
          <button type="button" class="btn-close" onclick="closePreviewModal()" style="background: none; border: none; font-size: 1.25rem; cursor: pointer; color: var(--text-muted);">✕</button>
        </div>
        <div class="modal-body" style="padding: 20px; max-height: calc(100vh - 200px); overflow-y: auto;">
          <div style="margin-bottom: 16px; font-size: 0.85rem; color: var(--text-muted); line-height: 1.45;">
            This is how the participant evaluation questionnaire (Evaluation Form) will be displayed to students scanning the QR code post-event.
          </div>
          <div class="preview-modal-info-box" style="border: 1px solid var(--border); border-radius: 8px; padding: 16px; margin-bottom: 16px; background: var(--bg-card-elevated);">
            <h4 id="previewModalActivityTitle" style="margin:0 0 8px 0; font-size:1.05rem; font-weight:700; color: var(--text-main);">Activity Title</h4>
            <div style="font-size:0.8rem; color: var(--text-muted);">Please take a moment to evaluate the activity you attended. Your feedback helps us improve future events.</div>
          </div>
          <div id="preview-questions-list" style="display: flex; flex-direction: column; gap: 14px;">
            <!-- Dynamically populated -->
          </div>
        </div>
        <div class="modal-footer" style="border-top: 1px solid var(--border); padding: 14px 20px; display: flex; justify-content: space-between; align-items: center; width:100%;">
          <span style="font-size:0.75rem; color: var(--text-muted); font-style:italic;">* Submitting from preview is disabled</span>
          <button type="button" class="btn btn-outline" onclick="closePreviewModal()" style="font-size: 0.8rem; padding: 6px 14px; height:auto; line-height:1.2;">Close Preview</button>
        </div>
      </div>
    </div>
  </div>

  <!-- Schedule Conflict Modal -->
  <div class="modal fade" id="scheduleConflictModal" tabindex="-1" aria-labelledby="scheduleConflictModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" style="margin: 1.75rem auto; max-width: 750px;">
      <div class="modal-content" style="border-radius:10px; overflow:hidden; border:none; box-shadow:0 8px 24px rgba(0,0,0,0.15);">
        <div class="modal-header bg-danger text-white" style="border-bottom:none; padding: 12px 20px;">
          <h5 class="modal-title d-flex align-items-center gap-2 fw-bold" id="scheduleConflictModalLabel" style="font-size:1.1rem; margin:0; line-height:1.2;">
            ⚠️ Schedule Conflict Detected
          </h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close" style="background-color: transparent; border: none; font-size: 1.3rem; color: #fff; line-height: 1; cursor: pointer; padding: 0;">&times;</button>
        </div>
        <div class="modal-body" style="background:#f8f9fa; padding: 16px 20px; max-height: 380px; overflow-y: auto;">
          <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
            <!-- Existing Activity -->
            <div style="background: #fff; padding: 10px 14px; border-radius: 8px; border-left: 4px solid #dc3545; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
              <div style="font-size: 0.7rem; text-transform: uppercase; font-weight: 700; color: #dc3545; margin-bottom: 4px;">Existing Approved Activity</div>
              <div id="scuConfTitle" style="font-weight: 700; font-size: 0.9rem; color: #2d3748; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 320px;">Approved Activity</div>
              <div style="font-size: 0.8rem; color: #4a5568; display: flex; flex-wrap: wrap; gap: 8px; margin-top: 4px;">
                <span>📅 <span id="scuConfDate">—</span></span>
                <span>⏰ <span id="scuConfTime">—</span></span>
                <span>📍 <span id="scuConfVenue">—</span></span>
              </div>
            </div>
            <!-- Your Proposed Activity -->
            <div style="background: #fff; padding: 10px 14px; border-radius: 8px; border-left: 4px solid #718096; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
              <div style="font-size: 0.7rem; text-transform: uppercase; font-weight: 700; color: #718096; margin-bottom: 4px;">Your Proposed Activity</div>
              <div style="font-weight: 700; font-size: 0.9rem; color: #4a5568;">(Proposed Slot)</div>
              <div style="font-size: 0.8rem; color: #4a5568; display: flex; flex-wrap: wrap; gap: 8px; margin-top: 4px;">
                <span>📅 <span id="scuPropDate">—</span></span>
                <span>⏰ <span id="scuPropTime">—</span></span>
                <span>📍 <span id="scuPropVenue">—</span></span>
              </div>
            </div>
          </div>

          <!-- Suggested Available Alternative Slots -->
          <div style="background: #fff; padding: 12px 16px; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
            <h6 class="text-primary fw-bold d-flex align-items-center gap-2" style="font-size:0.85rem; color: #0d6efd; margin: 0 0 10px 0; display: flex; align-items: center; gap: 6px;">
              🗓️ Suggested Available Alternative Slots (Rule-Based Verification)
            </h6>
            <div id="scuAlternativeLoading" class="text-center py-2" style="text-align: center; padding: 10px 0;">
              <div class="spinner-border text-primary spinner-border-sm" role="status" style="display: inline-block; width: 0.9rem; height: 0.9rem; border: 0.15em solid currentColor; border-right-color: transparent; border-radius: 50%; animation: spin .75s linear infinite;"></div>
              <span class="ms-2 text-muted" style="font-size:0.8rem; margin-left: 6px; color: #6c757d;">Finding alternative available dates and times...</span>
            </div>
            <div id="scuAlternativeList" class="d-flex flex-column gap-2" style="display:none; flex-direction: column; gap: 6px;">
              <!-- Alternative items -->
            </div>
          </div>
        </div>
        <div class="modal-footer bg-light" style="border-top:none; display: flex; justify-content: flex-end; gap: 8px; background: #f8f9fa; padding: 10px 20px;">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal" style="padding: 5px 12px; font-size: 0.8rem; border-radius: 6px;">Edit Schedule</button>
          <button type="button" class="btn btn-primary btn-sm" id="scuUseBtn" disabled style="padding: 5px 12px; font-size: 0.8rem; border-radius: 6px;">Use Suggested Schedule</button>
        </div>
      </div>
    </div>
  </div>



  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    window.ELIGIBLE_FACULTY_ROSTER = <?= json_encode($eligibleFacultyList, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
  </script>
  <script src="<?= BASE_URL ?>/assets/js/teacher-multiselect.js?v=<?= time() ?>"></script>
  <script src="<?= BASE_URL ?>/assets/js/schedule-conflict-ui.js?v=<?= time() ?>"></script>
  <script src="<?= BASE_URL ?>/assets/js/offline-drafts.js?v=<?= time() ?>"></script>
  <script src="<?= BASE_URL ?>/assets/js/ai-proposal-guidance.js?v=<?= time() ?>"></script>
  <script>
    if (typeof ScheduleConflictUI !== 'undefined') {
      ScheduleConflictUI.init({
        baseUrl: '<?= BASE_URL ?>',
        activityId: <?= (int)$id ?>,
        venueId: 'f1_venue',
        dateId: 'f1_event_date',
        endDateId: 'f1_end_date',
        startId: 'f1_start_time',
        endId: 'f1_end_time',
        formId: 'proposalForm',
        successMessageId: 'scheduleSuccessMessage'
      });
    }

    if (typeof AIProposalGuidance !== 'undefined') {
      window.ACTIVITY_TITLE = <?= json_encode($activity['title'] ?? '') ?>;
      AIProposalGuidance.init({
        baseUrl: '<?= BASE_URL ?>',
        formSelector: '#proposalForm'
      });
    }
  </script>

  <!-- Floor Plan Requirement Modal -->
  <div class="modal fade" id="floorPlanRequirementModal" tabindex="-1" aria-labelledby="fpReqModalLabel" aria-hidden="true" style="display:none;">
    <div class="modal-dialog modal-dialog-centered" style="margin: 1.75rem auto; max-width: 520px;">
      <div class="modal-content" style="border-radius:12px; overflow:hidden; border:1px solid var(--border, #cbd5e1); box-shadow:0 16px 40px rgba(0,0,0,0.3); background:var(--bg-card, #fff);">
        <div class="modal-header" style="padding: 16px 20px; border-bottom:1px solid var(--border, #e2e8f0); display:flex; align-items:center; justify-content:space-between;">
          <h5 class="modal-title fw-bold" id="fpReqModalLabel" style="font-size:1.1rem; margin:0; display:flex; align-items:center; gap:8px; color:var(--text-main, #1e293b);">
            🗺️ Floor Plan Requirement
          </h5>
          <button type="button" class="btn-close" onclick="closeFloorPlanRequirementModal()" aria-label="Close" style="background:none; border:none; font-size:1.3rem; color:var(--text-muted, #64748b); cursor:pointer; line-height:1;">&times;</button>
        </div>
        <div class="modal-body" style="padding: 24px 20px; color:var(--text-main, #334155);">
          <p style="font-size:1.05rem; font-weight:600; margin-bottom:8px; color:var(--text-main, #1e293b);">
            Does this activity require a physical floor plan?
          </p>
          <p style="font-size:0.875rem; color:var(--text-muted, #64748b); line-height:1.5; margin-bottom:0;">
            Select <strong>Yes</strong> if this event needs venue layout, stage direction, seating arrangement, or room blueprints (you can upload a file or draw it online). Select <strong>No</strong> for online webinars or events without a physical venue setup.
          </p>
        </div>
        <div class="modal-footer" style="padding: 14px 20px; border-top:1px solid var(--border, #e2e8f0); display:flex; justify-content:flex-end; gap:12px; background:var(--bg-base, #f8fafc);">
          <button type="button" class="btn btn-outline" id="btnFpModalNo" onclick="handleFloorPlanChoice('no')" style="min-width:110px; font-weight:600;">
            No
          </button>
          <button type="button" class="btn btn-primary" id="btnFpModalYes" onclick="handleFloorPlanChoice('yes')" style="min-width:110px; font-weight:600;">
            Yes
          </button>
        </div>
      </div>
    </div>
  </div>

  <!-- Collaborators Modal -->
  <div class="modal fade collaborators-modal" id="collaboratorsModal" tabindex="-1" aria-labelledby="collaboratorsModalLabel" aria-hidden="true" style="display:none; z-index:9999;">
    <div class="modal-dialog modal-dialog-centered modal-lg" style="margin: 1.75rem auto; max-width: 680px;">
      <div class="modal-content" style="border-radius:12px; overflow:hidden; border:1px solid var(--border, #cbd5e1); box-shadow:0 16px 40px rgba(0,0,0,0.3); background:var(--bg-card, #fff);">
        <div class="modal-header" style="padding: 16px 20px; border-bottom:1px solid var(--border, #e2e8f0); display:flex; align-items:center; justify-content:space-between;">
          <h5 class="modal-title fw-bold" id="collaboratorsModalLabel" style="font-size:1.1rem; margin:0; display:flex; align-items:center; gap:8px; color:var(--text-main, #1e293b);">
            👥 Manage Proposal Collaborators
          </h5>
          <button type="button" class="btn-close" onclick="closeCollaboratorsModal()" aria-label="Close" style="background:none; border:none; font-size:1.3rem; color:var(--text-muted, #64748b); cursor:pointer; line-height:1;">&times;</button>
        </div>
        <div class="modal-body" style="padding: 20px; color:var(--text-main, #334155); max-height: calc(100vh - 220px); overflow-y: auto;">
          <?php if ($isOwner): ?>
            <!-- Add Collaborator Section -->
            <div style="background:var(--bg-base, #f8fafc); border:1px solid var(--border, #e2e8f0); border-radius:8px; padding:16px; margin-bottom:20px;">
              <h6 style="font-weight:700; margin:0 0 10px 0; font-size:0.95rem; color:var(--text-main, #1e293b); display:flex; align-items:center; gap:6px;">
                <span>➕</span> Add Faculty Collaborator
              </h6>
              <div id="collabAlertContainer"></div>
              <form id="addCollaboratorForm" class="add-collaborator-form" onsubmit="submitAddCollaborator(event)" style="display:grid; grid-template-columns: 1fr 1fr auto; gap:10px; align-items:flex-end;">
                <div>
                  <label style="display:block; font-size:0.8rem; font-weight:600; margin-bottom:4px; color:var(--text-muted, #64748b);">Faculty Member</label>
                  <select id="collabFacultySelect" class="form-control" style="width:100%; font-size:0.85rem; padding:8px 10px; border-radius:6px; border:1px solid var(--border, #cbd5e1);" required>
                    <option value="">Loading faculty list...</option>
                  </select>
                </div>
                <div>
                  <label style="display:block; font-size:0.8rem; font-weight:600; margin-bottom:4px; color:var(--text-muted, #64748b);">Role / Permission</label>
                  <select id="collabRoleSelect" class="form-control" style="width:100%; font-size:0.85rem; padding:8px 10px; border-radius:6px; border:1px solid var(--border, #cbd5e1);" required>
                    <option value="can_view">Can View</option>
                    <option value="can_edit">Can Edit</option>
                  </select>
                </div>
                <div>
                  <button type="submit" id="btnAddCollaborator" class="btn btn-primary" style="padding:8px 16px; font-size:0.85rem; font-weight:600; border-radius:6px; white-space:nowrap;">
                    Add Collaborator
                  </button>
                </div>
              </form>
              <div style="font-size:0.75rem; color:var(--text-muted, #64748b); margin-top:8px;">
                * Only active faculty members not currently assigned to this proposal are listed.
              </div>
            </div>

            <!-- Pending Join Requests Section (populated via API) -->
            <div id="collabJoinRequestsSection" style="display:none; background:rgba(245,158,11,0.08); border:1px solid #FCD34D; border-radius:8px; padding:14px 16px; margin-bottom:18px;">
              <h6 style="font-weight:700; margin:0 0 10px 0; font-size:0.9rem; color:#B45309; display:flex; align-items:center; gap:6px;">
                <span>🔔</span> Pending Join Requests
              </h6>
              <div id="collabJoinRequestsList" style="display:flex; flex-direction:column; gap:8px;"></div>
            </div>
          <?php endif; ?>

          <!-- Current Collaborators Table -->
          <div>
            <h6 class="collab-section-header" style="font-weight:700; margin:0 0 10px 0; font-size:0.95rem; color:var(--text-main, #1e293b); display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:4px;">
              <span>Assigned Collaborators (<span id="collabModalCount">...</span>)</span>
              <span style="font-size:0.75rem; font-weight:normal; color:var(--text-muted, #64748b);">At least 3 faculty members can contribute</span>
            </h6>
            <div class="collab-table-wrap" style="overflow-x:auto;">
              <table id="collabTable" class="collab-table" style="width:100%; border-collapse:collapse; font-size:0.85rem;">
                <thead>
                  <tr style="border-bottom:2px solid var(--border, #e2e8f0); text-align:left; background:var(--bg-base, #f8fafc);">
                    <th style="padding:10px 12px; font-weight:600; color:var(--text-muted, #64748b);">Faculty Member</th>
                    <th style="padding:10px 12px; font-weight:600; color:var(--text-muted, #64748b);">Department</th>
                    <th style="padding:10px 12px; font-weight:600; color:var(--text-muted, #64748b);">Role</th>
                    <th style="padding:10px 12px; font-weight:600; color:var(--text-muted, #64748b);">Action</th>
                  </tr>
                </thead>
                <tbody id="collabTableBody">
                  <tr class="collab-loading-row">
                    <td colspan="4" style="text-align:center; padding:16px; color:var(--text-muted, #64748b);">Loading collaborators...</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <div style="margin-top:16px; background:rgba(2, 132, 199, 0.08); border-left:3px solid var(--sti-blue); border-radius:6px; padding:10px 12px; font-size:0.78rem; color:var(--text-muted, #475569); line-height:1.45;">
            <strong>Collaborative Policy:</strong> Multiple faculty members can contribute at different times. Sequential saves are protected by optimistic locking to prevent overwriting. Only the <strong>Proposal Owner</strong> can submit the finalized proposal for Dean/Admin approval.
          </div>
        </div>
        <div class="modal-footer" style="padding: 12px 20px; border-top:1px solid var(--border, #e2e8f0); display:flex; justify-content:flex-end; background:var(--bg-base, #f8fafc);">
          <button type="button" class="btn btn-outline" onclick="closeCollaboratorsModal()" style="font-size:0.85rem; padding:6px 16px;">Close</button>
        </div>
      </div>
    </div>
  </div>

  <!-- Contribution History Modal -->
  <div class="modal fade contribution-history-modal" id="contributionHistoryModal" tabindex="-1" aria-labelledby="contributionHistoryModalLabel" aria-hidden="true" style="display:none; background:rgba(10,22,40,0.6); backdrop-filter:blur(8px); -webkit-backdrop-filter:blur(8px); z-index:9999;">
    <div class="modal-dialog modal-dialog-centered modal-lg" style="margin: 1.75rem auto; max-width: 750px;">
      <div class="modal-content" style="border-radius:12px; overflow:hidden; border:1px solid var(--border, #cbd5e1); box-shadow:0 16px 40px rgba(0,0,0,0.3); background:var(--bg-card, #fff);">
        <div class="modal-header" style="padding: 16px 20px; border-bottom:1px solid var(--border, #e2e8f0); display:flex; align-items:center; justify-content:space-between;">
          <h5 class="modal-title fw-bold" id="contributionHistoryModalLabel" style="font-size:1.1rem; margin:0; display:flex; align-items:center; gap:8px; color:var(--text-main, #1e293b);">
            📜 Proposal Contribution History
          </h5>
          <button type="button" class="btn-close" onclick="closeContributionHistoryModal()" aria-label="Close" style="background:none; border:none; font-size:1.3rem; color:var(--text-muted, #64748b); cursor:pointer; line-height:1;">&times;</button>
        </div>
        <div class="modal-body" style="padding: 20px; color:var(--text-main, #334155); max-height: calc(100vh - 220px); overflow-y: auto;">
          <p style="font-size:0.85rem; color:var(--text-muted, #64748b); margin-bottom:14px;">
            Recorded log of all faculty contributions, section edits, draft saves, and collaborator changes for this proposal.
          </p>
          <div class="contribution-history-table-wrap" style="overflow-x:auto; width:100%;">
            <table class="contribution-history-table" id="contributionHistoryTable" style="width:100%; border-collapse:collapse; font-size:0.82rem;">
              <thead>
                <tr style="border-bottom:2px solid var(--border, #e2e8f0); text-align:left; background:var(--bg-base, #f8fafc);">
                  <th style="padding:8px 10px; font-weight:600; color:var(--text-muted, #64748b); white-space:nowrap;">Date &amp; Time</th>
                  <th style="padding:8px 10px; font-weight:600; color:var(--text-muted, #64748b);">Contributor</th>
                  <th style="padding:8px 10px; font-weight:600; color:var(--text-muted, #64748b);">Action</th>
                  <th style="padding:8px 10px; font-weight:600; color:var(--text-muted, #64748b);">Section</th>
                  <th style="padding:8px 10px; font-weight:600; color:var(--text-muted, #64748b);">Details</th>
                </tr>
              </thead>
              <tbody id="contributionHistoryTableBody">
                <tr>
                  <td colspan="5" style="text-align:center; padding:16px; color:var(--text-muted, #64748b);">Loading contribution history...</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
        <div class="modal-footer" style="padding: 12px 20px; border-top:1px solid var(--border, #e2e8f0); display:flex; justify-content:flex-end; background:var(--bg-base, #f8fafc);">
          <button type="button" class="btn btn-outline" onclick="closeContributionHistoryModal()" style="font-size:0.85rem; padding:6px 16px;">Close</button>
        </div>
      </div>
    </div>
  </div>

  <script>
    // Task 14: Collaborative Proposal Management Script
    const collabActivityId = <?= (int)$id ?>;
    const isCurrentUserOwner = <?= $isOwner ? 'true' : 'false' ?>;

    function openCollaboratorsModal() {
      const modal = document.getElementById('collaboratorsModal');
      if (!modal) return;
      modal.removeAttribute('aria-hidden');
      modal.setAttribute('aria-modal', 'true');
      modal.style.display = 'block';
      modal.classList.add('show');
      loadCollaborators();
      if (isCurrentUserOwner) {
        loadAvailableFaculty();
      }
    }

    function closeCollaboratorsModal() {
      const modal = document.getElementById('collaboratorsModal');
      if (modal) {
        if (document.activeElement && modal.contains(document.activeElement)) {
          document.activeElement.blur();
        }
        modal.style.display = 'none';
        modal.classList.remove('show');
        modal.setAttribute('aria-hidden', 'true');
        modal.removeAttribute('aria-modal');
      }
    }

    function openContributionHistoryModal() {
      const modal = document.getElementById('contributionHistoryModal');
      if (!modal) return;
      modal.removeAttribute('aria-hidden');
      modal.setAttribute('aria-modal', 'true');
      modal.style.display = 'block';
      modal.classList.add('show');
      loadContributionHistory();
    }

    function closeContributionHistoryModal() {
      const modal = document.getElementById('contributionHistoryModal');
      if (modal) {
        if (document.activeElement && modal.contains(document.activeElement)) {
          document.activeElement.blur();
        }
        modal.style.display = 'none';
        modal.classList.remove('show');
        modal.setAttribute('aria-hidden', 'true');
        modal.removeAttribute('aria-modal');
      }
    }

    async function loadCollaborators() {
      const tbody = document.getElementById('collabTableBody');
      const countEl = document.getElementById('collabModalCount');
      if (!tbody) return;

      try {
        const resp = await fetch(`<?= BASE_URL ?>/api/collaborators.php?action=list&activity_id=${collabActivityId}`);
        const data = await resp.json();
        if (!data.success) {
          tbody.innerHTML = `<tr><td colspan="4" style="color:#ef4444;text-align:center;padding:12px;">Error: ${data.error || 'Failed to load'}</td></tr>`;
          return;
        }

        if (countEl) countEl.textContent = data.collaborator_count;

        // Render pending join requests if owner
        renderPendingJoinRequests(data.pending_join_requests || []);

        // Update pills in main banner (Owner shown strictly under Owner badge, Collaborators listed separately)
        renderCollaboratorPills(data.collaborators || [], data.owner || null);

        const nonOwnerCollabs = Array.isArray(data.collaborators) ?
          data.collaborators.filter(c => !c.is_owner && c.role !== 'owner') : [];
        if (countEl) countEl.textContent = nonOwnerCollabs.length;

        if (nonOwnerCollabs.length === 0) {
          tbody.innerHTML = `<tr class="collab-empty-row"><td colspan="4" style="text-align:center;padding:12px;color:var(--text-muted);">No collaborators assigned yet.</td></tr>`;
          return;
        }

        let rowsHtml = '';
        nonOwnerCollabs.forEach(c => {
          const isEditor = (c.role === 'co_author' || c.role === 'can_edit');
          const roleBadgeColor = c.role === 'owner' ? '#0284C7' : (isEditor ? '#10B981' : '#64748B');
          const roleBadgeBg = c.role === 'owner' ? 'rgba(2, 132, 199, 0.12)' : (isEditor ? 'rgba(16, 185, 129, 0.12)' : 'rgba(100, 116, 139, 0.12)');
          const roleIcon = c.role === 'owner' ? '👑' : (isEditor ? '✍️' : '👁️');

          let actionCell = '<span class="collab-no-action" style="color:var(--text-muted);font-size:0.78rem;">—</span>';
          if (c.role !== 'owner' && isCurrentUserOwner) {
            const escapedName = (c.name || '').replace(/'/g, "\\'");
            actionCell = `<button type="button" class="btn btn-outline btn-sm btn-remove-collab" onclick="submitRemoveCollaborator(${c.user_id}, '${escapedName}')" style="color:#dc2626;border-color:#fca5a5;padding:3px 8px;font-size:0.75rem;">Remove</button>`;
          }

          let roleCell = `
                <span class="collab-role-badge" style="background:${roleBadgeBg};color:${roleBadgeColor};padding:3px 8px;border-radius:10px;font-size:0.75rem;font-weight:600;display:inline-flex;align-items:center;gap:4px;">
                  ${roleIcon} ${escapeHtml(c.role_label || c.role)}
                </span>`;
          if (c.role !== 'owner' && (isCurrentUserOwner || data.can_manage)) {
            const currentRoleVal = isEditor ? 'co_author' : 'contributor';
            roleCell = `
                <select class="form-control form-control-sm collab-role-select"
                        data-user-id="${c.user_id}"
                        data-user-name="${escapeHtml(c.name || '')}"
                        data-prev-role="${currentRoleVal}"
                        onchange="handleCollaboratorRoleChange(this)"
                        aria-label="Change role for ${escapeHtml(c.name || '')}"
                        style="min-width:165px;max-width:100%;font-size:0.78rem;padding:4px 8px;border-radius:8px;">
                  <option value="contributor"${currentRoleVal === 'contributor' ? ' selected' : ''}>👁️ Can View (Contributor)</option>
                  <option value="co_author"${currentRoleVal === 'co_author' ? ' selected' : ''}>✍️ Can Edit (Co-Author)</option>
                </select>`;
          }

          rowsHtml += `
            <tr class="collab-table-row" style="border-bottom:1px solid var(--border, #e2e8f0);">
              <td class="col-collab-name" style="padding:10px 12px;font-weight:600;color:var(--text-main);">
                <span class="collab-user-name">${escapeHtml(c.name)}</span>
                ${c.user_id === <?= (int)$user['id'] ?> ? ' <span class="badge-collab-you" style="font-size:0.72rem;background:var(--bg-base);color:var(--text-muted);border:1px solid var(--border);padding:2px 6px;border-radius:4px;font-weight:500;">(You' + (c.role === 'owner' ? ' / Owner' : '') + ')</span>' : ''}
              </td>
              <td class="col-collab-dept" style="padding:10px 12px;color:var(--text-muted);">
                <span class="collab-mobile-lbl">Department: </span><span class="collab-dept-val">${escapeHtml(c.department || '—')}</span>
              </td>
              <td class="col-collab-role" style="padding:10px 12px;">
                <span class="collab-mobile-lbl">Role: </span>
                ${roleCell}
              </td>
              <td class="col-collab-action" style="padding:10px 12px;">${actionCell}</td>
            </tr>
          `;
        });

        tbody.innerHTML = rowsHtml;
      } catch (err) {
        tbody.innerHTML = `<tr><td colspan="4" style="color:#ef4444;text-align:center;padding:12px;">Network error loading collaborators.</td></tr>`;
      }
    }

    function renderPendingJoinRequests(reqs) {
      const sec = document.getElementById('collabJoinRequestsSection');
      const list = document.getElementById('collabJoinRequestsList');
      if (!sec || !list) return;
      if (!Array.isArray(reqs) || reqs.length === 0) {
        sec.style.display = 'none';
        list.innerHTML = '';
        return;
      }
      sec.style.display = 'block';
      list.innerHTML = reqs.map(r => `
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; padding:8px 10px; border-radius:6px; background:var(--bg-card, #fff); border:1px solid var(--border, #e2e8f0);">
          <div>
            <strong style="color:var(--text-main); font-size:0.85rem;">${escapeHtml(r.name)}</strong>
            <span style="font-size:0.75rem; color:var(--text-muted); margin-left:4px;">${escapeHtml(r.department || r.system_role || '')}</span>
          </div>
          <div style="display:flex; gap:6px;">
            <button type="button" class="btn btn-primary btn-xs" onclick="respondModalJoinRequest(${r.id}, 'approve', 'co_author', this)" style="background:#059669; border-color:#059669; padding:3px 9px; font-size:0.75rem; font-weight:600;">✓ Approve (Can Edit)</button>
            <button type="button" class="btn btn-outline btn-xs" onclick="respondModalJoinRequest(${r.id}, 'decline', 'co_author', this)" style="color:#dc2626; border-color:#fca5a5; padding:3px 8px; font-size:0.75rem;">✕ Decline</button>
          </div>
        </div>
      `).join('');
    }

    async function respondModalJoinRequest(reqId, decision, grantRole, btn) {
      if (btn) btn.disabled = true;
      const alertBox = document.getElementById('collabAlertContainer');
      try {
        const fd = new FormData();
        fd.append('action', 'respond_join');
        fd.append('activity_id', String(collabActivityId));
        fd.append('request_id', String(reqId));
        fd.append('decision', decision);
        fd.append('grant_role', grantRole);
        const resp = await fetch('<?= BASE_URL ?>/api/collaborators.php', {
          method: 'POST',
          body: fd
        });
        const data = await resp.json();
        if (data && data.success) {
          if (alertBox) alertBox.innerHTML = `<div class="alert alert-success" style="padding:8px 12px;border-radius:6px;margin-bottom:10px;font-size:0.82rem;background:#d1fae5;color:#065f46;border:1px solid #6ee7b7;">✓ ${escapeHtml(data.message)}</div>`;
          const bannerRow = document.getElementById('joinReqRow_' + reqId);
          if (bannerRow) bannerRow.remove();
          const remBannerRows = document.querySelectorAll('#ownerJoinRequestsCard .join-req-row').length;
          const cntBannerEl = document.getElementById('pendingJoinReqCount');
          if (cntBannerEl) cntBannerEl.textContent = String(remBannerRows);
          if (remBannerRows === 0) {
            const bannerCard = document.getElementById('ownerJoinRequestsCard');
            if (bannerCard) bannerCard.style.display = 'none';
          }
          await loadCollaborators();
          await loadAvailableFaculty();
        } else {
          if (btn) btn.disabled = false;
          if (alertBox) alertBox.innerHTML = `<div class="alert alert-danger" style="padding:8px 12px;border-radius:6px;margin-bottom:10px;font-size:0.82rem;background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;">⚠️ ${escapeHtml((data && data.error) || 'Failed to update join request.')}</div>`;
        }
      } catch (e) {
        if (btn) btn.disabled = false;
      }
    }

    const defaultOwnerName = <?= json_encode($proposalOwnerName) ?>;

    function renderCollaboratorPills(collaborators, ownerObj) {
      const container = document.getElementById('collaboratorsPillsContainer');
      if (!container) return;

      const ownerName = (ownerObj && ownerObj.name) ? ownerObj.name : defaultOwnerName;
      let pillsHtml = `
        <span class="badge" style="background:rgba(2, 132, 199, 0.12); color:#0284C7; border:1px solid #38BDF8; font-size:0.82rem; padding:5px 10px; border-radius:14px; display:inline-flex; align-items:center; gap:5px;">
          👑 <strong>${escapeHtml(ownerName)}</strong> <span style="opacity:0.85;">(Proposal Owner)</span>
        </span>
      `;
      (Array.isArray(collaborators) ? collaborators : []).forEach(c => {
        if (c.is_owner || c.role === 'owner') return;
        const isEditor = (c.role === 'co_author' || c.role === 'can_edit');
        const bg = isEditor ? 'rgba(16, 185, 129, 0.12)' : 'rgba(107, 114, 128, 0.12)';
        const color = isEditor ? '#10B981' : 'var(--text-main)';
        const border = isEditor ? '#6EE7B7' : 'var(--border)';
        const icon = isEditor ? '✍️' : '👁️';

        pillsHtml += `
          <span class="badge" style="background:${bg}; color:${color}; border:1px solid ${border}; font-size:0.82rem; padding:5px 10px; border-radius:14px; display:inline-flex; align-items:center; gap:5px;">
            ${icon} <strong>${escapeHtml(c.name)}</strong> <span style="opacity:0.85;">(${escapeHtml(c.role_label || c.role)})</span>
          </span>
        `;
      });
      container.innerHTML = pillsHtml;
    }

    async function loadAvailableFaculty() {
      const sel = document.getElementById('collabFacultySelect');
      if (!sel) return;

      try {
        const resp = await fetch(`<?= BASE_URL ?>/api/collaborators.php?action=search_faculty&activity_id=${collabActivityId}`);
        const data = await resp.json();
        if (!data.success || !Array.isArray(data.available_faculty)) {
          sel.innerHTML = '<option value="">No faculty members available</option>';
          return;
        }

        if (data.available_faculty.length === 0) {
          sel.innerHTML = '<option value="">No faculty members found</option>';
          return;
        }

        let opts = '<option value="">-- Select Faculty Member --</option>';
        let currentDept = '';
        data.available_faculty.forEach(f => {
          if (f.department && f.department !== currentDept) {
            if (currentDept !== '') opts += '</optgroup>';
            currentDept = f.department;
            opts += `<optgroup label="${escapeHtml(currentDept)}">`;
          }
          const disabledAttr = f.disabled ? ' disabled' : '';
          const val = f.disabled ? '' : (f.id || '');
          const label = f.display_text || `${f.name} (${f.department || 'General'})`;
          opts += `<option value="${val}"${disabledAttr}>${escapeHtml(label)}</option>`;
        });
        if (currentDept !== '') opts += '</optgroup>';
        sel.innerHTML = opts;
      } catch (e) {
        sel.innerHTML = '<option value="">Failed to load faculty list</option>';
      }
    }

    async function submitAddCollaborator(e) {
      e.preventDefault();
      const sel = document.getElementById('collabFacultySelect');
      const roleSel = document.getElementById('collabRoleSelect');
      const btn = document.getElementById('btnAddCollaborator');
      const alertBox = document.getElementById('collabAlertContainer');
      if (!sel || !roleSel) return;

      const targetId = sel.value;
      const targetRole = roleSel.value;
      if (!targetId) {
        alert('Please select a faculty member.');
        return;
      }

      const targetName = (sel.options[sel.selectedIndex]?.text || 'this faculty member').trim();
      const targetRoleLabel = (roleSel.options[roleSel.selectedIndex]?.text || targetRole).replace(/^[^\w(]+/, '').trim();
      const assignMsg = `Are you sure you want to assign ${targetName} as ${targetRoleLabel}?`;
      const assignConfirmed = window.STIModal ?
        await window.STIModal.confirm(assignMsg, {
          title: 'Assign Collaborator?',
          icon: '👥',
          confirmText: 'Assign Collaborator',
          cancelText: 'Cancel',
          variant: 'info'
        }) :
        confirm(assignMsg);
      if (!assignConfirmed) {
        return;
      }

      btn.disabled = true;
      btn.textContent = 'Adding...';
      if (alertBox) alertBox.innerHTML = '';

      try {
        const fd = new FormData();
        fd.append('action', 'add');
        fd.append('activity_id', collabActivityId);
        fd.append('user_id', targetId);
        fd.append('role', targetRole);

        const resp = await fetch(`<?= BASE_URL ?>/api/collaborators.php`, {
          method: 'POST',
          body: fd
        });
        const res = await resp.json();

        if (res.success) {
          if (alertBox) {
            alertBox.innerHTML = `<div class="alert alert-success" style="padding:8px 12px;font-size:0.82rem;margin-bottom:10px;">${escapeHtml(res.message || 'Collaborator added successfully!')}</div>`;
          }
          await loadCollaborators();
          await loadAvailableFaculty();
        } else {
          if (alertBox) {
            alertBox.innerHTML = `<div class="alert alert-danger" style="padding:8px 12px;font-size:0.82rem;margin-bottom:10px;">${escapeHtml(res.error || 'Failed to add collaborator.')}</div>`;
          }
        }
      } catch (err) {
        if (alertBox) {
          alertBox.innerHTML = `<div class="alert alert-danger" style="padding:8px 12px;font-size:0.82rem;margin-bottom:10px;">Network error while adding collaborator.</div>`;
        }
      } finally {
        btn.disabled = false;
        btn.textContent = 'Add Contributor';
      }
    }

    async function handleCollaboratorRoleChange(selectEl) {
      if (!selectEl) return;
      const prevRole = selectEl.dataset.prevRole || 'contributor';
      const newRole = selectEl.value;
      if (newRole === prevRole) return;

      const userId = selectEl.dataset.userId;
      const userName = selectEl.dataset.userName || 'this collaborator';
      const newRoleLabel = (newRole === 'co_author') ? 'Can Edit (Co-Author)' : 'Can View (Contributor)';
      const msg = `Are you sure you want to change ${userName}'s role to ${newRoleLabel}?`;

      const confirmed = window.STIModal ?
        await window.STIModal.confirm(msg, {
          title: 'Update Collaborator Role?',
          icon: '👥',
          confirmText: 'Update Role',
          cancelText: 'Cancel',
          variant: 'info'
        }) :
        confirm(msg);

      if (!confirmed) {
        selectEl.value = prevRole;
        return;
      }

      const alertBox = document.getElementById('collabAlertContainer');
      selectEl.disabled = true;

      try {
        const fd = new FormData();
        fd.append('action', 'update_role');
        fd.append('activity_id', collabActivityId);
        fd.append('user_id', userId);
        fd.append('role', newRole);

        const resp = await fetch(`<?= BASE_URL ?>/api/collaborators.php`, {
          method: 'POST',
          body: fd
        });
        const res = await resp.json();

        if (res.success) {
          selectEl.dataset.prevRole = newRole;
          if (alertBox) {
            alertBox.innerHTML = `<div class="alert alert-success" style="padding:8px 12px;font-size:0.82rem;margin-bottom:10px;">${escapeHtml(res.message || 'Collaborator role updated.')}</div>`;
          }
          await loadCollaborators();
        } else {
          selectEl.value = prevRole;
          if (alertBox) {
            alertBox.innerHTML = `<div class="alert alert-danger" style="padding:8px 12px;font-size:0.82rem;margin-bottom:10px;">${escapeHtml(res.error || 'Failed to update collaborator role.')}</div>`;
          }
        }
      } catch (err) {
        selectEl.value = prevRole;
        if (alertBox) {
          alertBox.innerHTML = `<div class="alert alert-danger" style="padding:8px 12px;font-size:0.82rem;margin-bottom:10px;">Network error while updating collaborator role.</div>`;
        }
      } finally {
        selectEl.disabled = false;
      }
    }

    async function submitRemoveCollaborator(userId, userName) {
      const msg = `Are you sure you want to remove ${userName} from this collaborative proposal?`;
      const confirmed = window.STIModal ?
        await window.STIModal.confirm(msg, {
          title: 'Remove Collaborator?',
          confirmText: 'Remove',
          cancelText: 'Cancel',
          variant: 'danger'
        }) :
        confirm(msg);
      if (!confirmed) {
        return;
      }

      const alertBox = document.getElementById('collabAlertContainer');
      try {
        const fd = new FormData();
        fd.append('action', 'remove');
        fd.append('activity_id', collabActivityId);
        fd.append('user_id', userId);

        const resp = await fetch(`<?= BASE_URL ?>/api/collaborators.php`, {
          method: 'POST',
          body: fd
        });
        const res = await resp.json();

        if (res.success) {
          if (alertBox) {
            alertBox.innerHTML = `<div class="alert alert-success" style="padding:8px 12px;font-size:0.82rem;margin-bottom:10px;">${escapeHtml(res.message || 'Collaborator removed.')}</div>`;
          }
          await loadCollaborators();
          await loadAvailableFaculty();
        } else {
          alert(res.error || 'Failed to remove collaborator.');
        }
      } catch (err) {
        alert('Network error while removing collaborator.');
      }
    }

    function formatContributionDateTime(dateStr) {
      if (!dateStr || dateStr === '—') return '—';
      try {
        const d = new Date(dateStr.replace(/-/g, '/'));
        if (isNaN(d.getTime())) return dateStr;
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        const month = months[d.getMonth()];
        const day = d.getDate();
        const year = d.getFullYear();
        let hours = d.getHours();
        const minutes = d.getMinutes().toString().padStart(2, '0');
        const ampm = hours >= 12 ? 'PM' : 'AM';
        hours = hours % 12;
        hours = hours ? hours : 12;
        return `${month} ${day}, ${year} • ${hours}:${minutes} ${ampm}`;
      } catch (e) {
        return dateStr;
      }
    }

    async function loadContributionHistory() {
      const tbody = document.getElementById('contributionHistoryTableBody');
      if (!tbody) return;

      try {
        const resp = await fetch(`<?= BASE_URL ?>/api/collaborators.php?action=list&activity_id=${collabActivityId}`);
        const data = await resp.json();
        if (!data.success || !Array.isArray(data.contribution_logs)) {
          tbody.innerHTML = `<tr><td colspan="5" style="text-align:center;padding:12px;color:#ef4444;">Error loading contribution history.</td></tr>`;
          return;
        }

        if (data.contribution_logs.length === 0) {
          tbody.innerHTML = `<tr><td colspan="5" style="text-align:center;padding:12px;color:var(--text-muted);">No contributions recorded yet.</td></tr>`;
          return;
        }

        let rowsHtml = '';
        data.contribution_logs.forEach(log => {
          const isEd = (log.user_role === 'co_author' || log.user_role === 'can_edit');
          const roleBadgeColor = log.user_role === 'owner' ? '#0284C7' : (isEd ? '#10B981' : '#64748B');
          const formattedDateTime = formatContributionDateTime(log.created_at);
          const actionText = log.action_label || (log.action || '').replace(/_/g, ' ');
          const roleDisplay = log.role_display || log.role_label || log.user_role || 'Contributor';
          const sectionText = log.section || 'General';
          const detailsText = log.details || '—';

          rowsHtml += `
            <tr class="contrib-history-row" style="border-bottom:1px solid var(--border, #e2e8f0);">
              <td class="col-contrib-date" style="padding:10px 12px;white-space:nowrap;color:var(--text-muted, #64748b);">
                <span class="contrib-datetime-val">${escapeHtml(formattedDateTime)}</span>
              </td>
              <td class="col-contrib-user" style="padding:10px 12px;font-weight:600;">
                <span class="contrib-user-name">${escapeHtml(log.user_name || 'Faculty')}</span>
                <span class="contrib-role-badge" style="font-size:0.74rem;color:${roleBadgeColor};font-weight:600;display:inline-block;">(${escapeHtml(roleDisplay)})</span>
              </td>
              <td class="col-contrib-action" style="padding:10px 12px;font-weight:500;">
                <span class="contrib-mobile-lbl">Action: </span>
                <span class="contrib-action-badge">${escapeHtml(actionText)}</span>
              </td>
              <td class="col-contrib-section" style="padding:10px 12px;color:var(--text-muted, #64748b);">
                <span class="contrib-mobile-lbl">Section: </span>
                <span class="contrib-section-name">${escapeHtml(sectionText)}</span>
              </td>
              <td class="col-contrib-details" style="padding:10px 12px;font-size:0.8rem;">
                <span class="contrib-mobile-lbl">Details: </span>
                <span class="contrib-details-text">${escapeHtml(detailsText)}</span>
              </td>
            </tr>
          `;
        });
        tbody.innerHTML = rowsHtml;
      } catch (e) {
        tbody.innerHTML = `<tr><td colspan="5" style="text-align:center;padding:12px;color:#ef4444;">Network error loading history.</td></tr>`;
      }
    }

    function escapeHtml(str) {
      if (!str) return '';
      return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
    }

    // Dismiss modals on backdrop click or ESC key without blocking interactions
    ['floorPlanRequirementModal', 'collaboratorsModal', 'contributionHistoryModal'].forEach(function(modalId) {
      const modalEl = document.getElementById(modalId);
      if (modalEl) {
        modalEl.addEventListener('click', function(e) {
          if (e.target === this) {
            if (modalId === 'floorPlanRequirementModal') closeFloorPlanRequirementModal();
            else if (modalId === 'collaboratorsModal') closeCollaboratorsModal();
            else if (modalId === 'contributionHistoryModal') closeContributionHistoryModal();
          }
        });
      }
    });

    document.addEventListener('keydown', function(e) {
      if (e.key === 'Escape') {
        closeFloorPlanRequirementModal();
        closeCollaboratorsModal();
        closeContributionHistoryModal();
      }
    });
  </script>
  <script>
    window.PROPOSAL_CURRENT_USER_NAME = <?= json_encode($user['name'] ?? '') ?>;
    window.PROPOSAL_EVALUATION_STAKEHOLDER = <?= json_encode($activity['evaluation_stakeholder'] ?? 'students') ?>;
  </script>
  <script src="<?= BASE_URL ?>/assets/js/mmddyyyy-date-input.js?v=<?= time() ?>"></script>
  <script src="<?= BASE_URL ?>/assets/js/standard-time-display.js?v=<?= time() ?>"></script>
  <script src="<?= BASE_URL ?>/assets/js/proposal-live-sync.js?v=<?= time() ?>"></script>
  <?php include __DIR__ . '/../includes/phase2-proposal-enhancements.php'; ?>
</body>

</html>