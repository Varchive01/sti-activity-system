<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ai/kpi_helper.php';
require_once __DIR__ . '/../includes/compliance_helper.php';
requireRole('dean', 'admin1', 'admin2', 'faculty', 'program_head');
$user = currentUser();
$db   = getDB();

$activityId = (int)($_GET['activity_id'] ?? 0);

if ($activityId > 0) {
    // Mode A: Individual Activity KPI Report
    $actStmt = $db->prepare("
        SELECT a.*, u.name as faculty_name, u.department as leader_dept 
        FROM activities a 
        JOIN users u ON a.faculty_id=u.id 
        WHERE a.id = ?
    ");
    $actStmt->execute([$activityId]);
    $activity = $actStmt->fetch(PDO::FETCH_ASSOC);

    if (!$activity) {
        http_response_code(404);
        die("Activity not found.");
    }

    // Role-based access control for individual report:
    // Faculty can ONLY access if they own the activity AND the activity is completed
    if ($user['role'] === 'faculty') {
        if ((int)$activity['faculty_id'] !== (int)$user['id'] || $activity['status'] !== 'completed') {
            renderAccessDenied("Faculty can only view individual KPI reports for their own completed activities.");
        }
    }

    // Program Head access check for individual report:
    // Must have permission to view this activity in their department (or shared task)
    if ($user['role'] === 'program_head') {
        if (!canUserAccessActivity($activityId, 'view', (int)$user['id'], $user['role'], $user['dept'] ?? '')) {
            renderAccessDenied("Program Heads can only view reports for activities within their department or assigned tasks.");
        }
    }

    // Student Organization Head access check for individual report:
    // Can only view reports for student organization activities or explicit collaborations
    if ($user['role'] === 'admin1') {
        if (!canUserAccessActivity($activityId, 'view', (int)$user['id'], $user['role'], $user['dept'] ?? '')) {
            renderAccessDenied("Student Organization Head can only view reports for student organization activities.");
        }
    }

    // Events Committee Head / Academic Head access check for individual report:
    if (in_array($user['role'], ['admin2', 'dean'], true)) {
        if (!canUserAccessActivity($activityId, 'view', (int)$user['id'], $user['role'], $user['dept'] ?? '')) {
            renderAccessDenied("You can only view reports for activities within your review scope.");
        }
    }

    // Compute KPI results
    $kpiResults = calculateActivityKpis($activityId, $db);

    // Fetch cached AI interpretation
    $aiStmt = $db->prepare("SELECT analytics_json FROM activity_kpi_analytics WHERE activity_id = ?");
    $aiStmt->execute([$activityId]);
    $aiRow = $aiStmt->fetch(PDO::FETCH_ASSOC);
    $aiInsights = $aiRow ? json_decode($aiRow['analytics_json'], true) : null;

    // 1. Retrieve Approval & Endorsement History
    $logsStmt = $db->prepare("
        SELECT l.*, u.name as reviewer_name, u.role as reviewer_role 
        FROM approval_logs l 
        LEFT JOIN users u ON l.reviewer_id = u.id 
        WHERE l.activity_id = ? 
        ORDER BY l.acted_at ASC, l.id ASC
    ");
    $logsStmt->execute([$activityId]);
    $approvalLogs = $logsStmt->fetchAll(PDO::FETCH_ASSOC);

    // 2. Retrieve Centralized Activity Documentation
    $docsStmt = $db->prepare("
        SELECT d.id, d.activity_id, d.doc_type, d.file_name, d.uploaded_at, u.name as uploader_name 
        FROM documents d 
        LEFT JOIN users u ON d.uploaded_by = u.id 
        WHERE d.activity_id = ? 
        ORDER BY d.uploaded_at ASC, d.id ASC
    ");
    $docsStmt->execute([$activityId]);
    $activityDocs = $docsStmt->fetchAll(PDO::FETCH_ASSOC);

    // 3. Retrieve Participant Feedback Comments
    $commentsStmt = $db->prepare("
        SELECT criteria, rating, comments, evaluator_name, evaluated_at 
        FROM kpi_evaluations 
        WHERE activity_id = ? AND comments IS NOT NULL AND TRIM(comments) != '' 
        ORDER BY id ASC
    ");
    $commentsStmt->execute([$activityId]);
    $participantComments = $commentsStmt->fetchAll(PDO::FETCH_ASSOC);

    // Retrieve all participant evaluations for report/export
    $evalStmt = $db->prepare("
        SELECT criteria, rating, comments, evaluator_name, evaluated_at 
        FROM kpi_evaluations 
        WHERE activity_id = ? 
        ORDER BY id ASC
    ");
    $evalStmt->execute([$activityId]);
    $allEvaluations = $evalStmt->fetchAll(PDO::FETCH_ASSOC);

    // 4. Retrieve AI-Powered Participant Feedback Summaries per Survey Question
    $questionSummaries = [];
    if (!empty($allEvaluations)) {
        if (!class_exists('GeminiKpiAnalyticsService')) {
            require_once __DIR__ . '/../services/GeminiKpiAnalyticsService.php';
        }
        $questionSummaries = getFeedbackQuestionSummaries(
            $activityId,
            $allEvaluations,
            $db,
            $activity['title'] ?? 'Activity',
            $aiInsights
        );
    }

    // Compute KPI rows using proposal-defined criteria if available
    $allKpiRows = !empty($kpiResults['all_kpi_rows']) ? $kpiResults['all_kpi_rows'] : [];
    if (empty($allKpiRows)) {
        $kpis = $kpiResults['kpis'] ?? [];
        if (!empty($kpis['attendance'])) $allKpiRows[] = $kpis['attendance'];
        if (!empty($kpis['satisfaction'])) $allKpiRows[] = $kpis['satisfaction'];
        if (!empty($kpis['criteria'])) {
            foreach ($kpis['criteria'] as $cr) {
                $allKpiRows[] = $cr;
            }
        }
    }

    // Timing & Completion Calculation Helpers for Task Progress
    if (!function_exists('calculateTaskTiming')) {
        function calculateTaskTiming(string $status, ?string $dueDate): array {
            if ($status === 'Completed') {
                return [
                    'key'      => 'Completed',
                    'label'    => 'Completed',
                    'badge'    => '<span class="badge badge-success" style="background:#10b981;color:#fff;">Completed</span>',
                    'color'    => '#10b981',
                    'bg_light' => 'rgba(16, 185, 129, 0.12)'
                ];
            }

            $today = date('Y-m-d');
    
            // Incomplete task past due date is Overdue
            if (!empty($dueDate) && $dueDate < $today) {
                return [
                    'key'      => 'Delayed',
                    'label'    => 'Delayed',
                    'badge'    => '<span class="badge badge-danger" style="background:#ef4444;color:#fff;">Delayed (Overdue)</span>',
                    'color'    => '#ef4444',
                    'bg_light' => 'rgba(239, 68, 68, 0.14)'
                ];
            }
    
            // Explicit Delayed status without being past due date
            if ($status === 'Delayed') {
                return [
                    'key'      => 'Delayed',
                    'label'    => 'Delayed',
                    'badge'    => '<span class="badge badge-danger" style="background:#ef4444;color:#fff;">Delayed</span>',
                    'color'    => '#ef4444',
                    'bg_light' => 'rgba(239, 68, 68, 0.14)'
                ];
            }

            if (!empty($dueDate)) {
                // Target date approaching within 3 days
                $diffDays = (int)ceil((strtotime($dueDate) - strtotime($today)) / 86400);
                if ($diffDays >= 0 && $diffDays <= 3) {
                    return [
                        'key'      => 'At Risk',
                        'label'    => 'At Risk',
                        'badge'    => '<span class="badge badge-warning" style="background:#f59e0b;color:#fff;">At Risk (' . $diffDays . 'd left)</span>',
                        'color'    => '#f59e0b',
                        'bg_light' => 'rgba(245, 158, 11, 0.15)'
                    ];
                }
            }

            return [
                'key'      => 'On Track',
                'label'    => 'On Track',
                'badge'    => '<span class="badge badge-primary" style="background:#0284c7;color:#fff;">On Track</span>',
                'color'    => '#0284c7',
                'bg_light' => 'rgba(2, 132, 199, 0.12)'
            ];
        }
    }

    if (!function_exists('getTaskCompletionPct')) {
        function getTaskCompletionPct(string $status, ?string $desc = '', ?string $title = '', ?int $explicitPct = null): int {
            if ($status === 'Completed') {
                return 100;
            }
            if ($explicitPct !== null && $explicitPct > 0 && $explicitPct <= 100) {
                return $explicitPct;
            }

            if (!empty($desc) && preg_match('/(?:progress|completion)?\s*[:=\-]?\s*(\d{1,3})%/i', $desc, $m)) {
                return max(0, min(100, (int)$m[1]));
            }
            if (!empty($title) && preg_match('/(?:progress|completion)?\s*[:=\-]?\s*(\d{1,3})%/i', $title, $m)) {
                return max(0, min(100, (int)$m[1]));
            }

            if ($status === 'Not Started') {
                return 0;
            }
            if ($status === 'Delayed') {
                return 25;
            }

            return 50;
        }
    }

    // Retrieve Task & Role Assignment Progress Data
    $tasksStmt = $db->prepare("
        SELECT ft.*,
               au.name as assigned_user_name,
               au.department as assigned_user_dept
        FROM faculty_tasks ft
        LEFT JOIN users au ON ft.assigned_user_id = au.id
        WHERE ft.activity_id = ?
        ORDER BY ft.due_date ASC, ft.id DESC
    ");
    $tasksStmt->execute([$activityId]);
    $rawReportTasks = $tasksStmt->fetchAll(PDO::FETCH_ASSOC);

    $spearheadDept = (!empty($activity['leader_dept']) && $activity['leader_dept'] !== 'Unassigned Dept') ? $activity['leader_dept'] : 'Unassigned';

    $reportTasks = [];
    $reportTasksTotal = count($rawReportTasks);
    $reportTasksCompleted = 0;
    $reportTasksInProgress = 0;
    $reportTasksNotStarted = 0;
    $reportTasksDelayed = 0;
    $reportTasksSumPct = 0;

    foreach ($rawReportTasks as $r) {
        $tTitle = $r['task_title'] ?: ($r['assigned_task'] ?: 'Untitled Task');
        $tDesc  = $r['task_description'] ?: ($r['contribution_desc'] ?: '');
        $tMember = !empty($r['assigned_user_name']) ? $r['assigned_user_name'] : (!empty($r['faculty_name']) ? $r['faculty_name'] : 'Unassigned');
        $cRaw = trim($r['committee'] ?? '');
        $tComm = ($cRaw !== '') ? $cRaw : 'Unassigned';
        $tDue   = !empty($r['due_date']) ? date('Y-m-d', strtotime($r['due_date'])) : null;
        $tStatus = in_array($r['status'], ['Not Started', 'In Progress', 'Completed', 'Delayed']) ? $r['status'] : 'Not Started';
        $rawPct  = (isset($r['completion_pct']) && $r['completion_pct'] !== null && $r['completion_pct'] !== '') ? (int)$r['completion_pct'] : null;
        $tPct    = getTaskCompletionPct($tStatus, $tDesc, $tTitle, $rawPct);
        $timing  = calculateTaskTiming($tStatus, $tDue);

        if ($tStatus === 'Completed') {
            $reportTasksCompleted++;
        } elseif ($tStatus === 'In Progress') {
            $reportTasksInProgress++;
        } elseif ($tStatus === 'Not Started') {
            $reportTasksNotStarted++;
        }

        if ($timing['key'] === 'Delayed') {
            $reportTasksDelayed++;
        }

        $reportTasksSumPct += $tPct;

        $reportTasks[] = [
            'id'             => (int)$r['id'],
            'task_title'     => $tTitle,
            'task_description' => $tDesc,
            'committee'      => $tComm,
            'member'         => $tMember,
            'due_date'       => $tDue,
            'completion_pct' => $tPct,
            'status'         => $tStatus,
            'timing_key'     => $timing['key'],
            'timing_label'   => $timing['label'],
            'timing_badge'   => $timing['badge'],
            'timing_color'   => $timing['color'] ?? '#0284c7',
        ];
    }

    $reportTasksOverallPct = $reportTasksTotal > 0 ? (int)round($reportTasksSumPct / $reportTasksTotal) : 0;
    $reportTasksRate = $reportTasksOverallPct . '%';

    // Post-Activity Compliance calculation
    $complianceResult = calculatePostActivityCompliance($activityId, null, $db);
    $complianceStatusBadgeClass = match($complianceResult['overall_status'] ?? '') {
        'Compliant' => 'badge-success',
        'Partially Compliant' => 'badge-warning',
        'Not Compliant', 'Non-Compliant' => 'badge-danger',
        default => 'badge-secondary'
    };
    $complianceNameMap = [
        'Activity title'                    => 'Activity Title',
        'Event date'                        => 'Event Date',
        'Venue'                             => 'Venue',
        'Objectives'                        => 'Objectives',
        'Program/sequence'                  => 'Program / Sequence',
        'Assigned people/manpower'          => 'Assigned People / Manpower',
        'KPI/evaluation criteria'           => 'KPI / Evaluation Criteria',
        'Post-event documentation presence' => 'Post-Event Documentation',
    ];

    // CSV Export Handler (?export=csv)
    if (strtolower((string)($_GET['export'] ?? '')) === 'csv') {
        $safeTitle = preg_replace('/[^a-zA-Z0-9_-]/', '_', $activity['title']);
        $filename = 'Activity_Report_' . $activityId . '_' . substr($safeTitle, 0, 30) . '_' . date('Ymd_His') . '.csv';

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        // UTF-8 BOM for Excel compatibility
        fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));

        // 1. Report Header Information
        fputcsv($out, ['STI College Marikina - Academic Activity KPI Report']);
        fputcsv($out, ['Report Mode', 'Individual Activity Report']);
        fputcsv($out, ['Generated Date', date('Y-m-d H:i:s')]);
        fputcsv($out, ['Generated By', ($user['name'] ?? 'Administrator') . ' (' . getUserRoleLabel($user['role'] ?? 'dean') . ')']);
        fputcsv($out, []);

        // 2. Activity Information
        fputcsv($out, ['--- ACTIVITY INFORMATION ---']);
        fputcsv($out, ['Activity ID', $activity['id']]);
        fputcsv($out, ['Title', $activity['title']]);
        fputcsv($out, ['Faculty In-Charge', $activity['faculty_name']]);
        fputcsv($out, ['Status', ucfirst($activity['status'])]);
        fputcsv($out, ['Event Date', $activity['event_date'] ?? 'N/A']);
        fputcsv($out, ['Venue', $activity['venue'] ?? 'N/A']);
        fputcsv($out, ['Venue Address', $activity['venue_address'] ?? 'N/A']);
        fputcsv($out, ['Target Participants', $activity['target_participants'] ?? 'N/A']);
        fputcsv($out, ['Headed by', ucfirst(str_replace('_', ' ', $activity['source'] ?? 'faculty'))]);
        fputcsv($out, ['Overall Performance Score', ($kpiResults['overall_performance'] !== null ? $kpiResults['overall_performance'] . '%' : 'N/A') . ' (' . $kpiResults['overall_status'] . ')']);
        $clrInfoReport = getActivityClearanceInfo($activity);
        fputcsv($out, ['Large Event Clearance', $clrInfoReport['label']]);
        fputcsv($out, []);

        // Task & Performance Summary
        fputcsv($out, ['--- TASK & PERFORMANCE SUMMARY ---']);
        fputcsv($out, ['Total Tasks', $reportTasksTotal]);
        fputcsv($out, ['Completed', $reportTasksCompleted]);
        fputcsv($out, ['In Progress', $reportTasksInProgress]);
        fputcsv($out, ['Delayed', $reportTasksDelayed]);
        fputcsv($out, ['Overall Completion %', $reportTasksOverallPct . '%']);
        fputcsv($out, []);
        fputcsv($out, ['Activity', 'Spearheading Department', 'Committee', 'Member', 'Task', 'Due Date', 'Completion %', 'Status', 'Timing']);
        if (empty($reportTasks)) {
            fputcsv($out, ['No assigned tasks recorded for this activity.']);
        } else {
            foreach ($reportTasks as $t) {
                fputcsv($out, [
                    $activity['title'],
                    $spearheadDept,
                    $t['committee'],
                    $t['member'],
                    $t['task_title'],
                    $t['due_date'] ?? 'N/A',
                    $t['completion_pct'] . '%',
                    $t['status'],
                    $t['timing_label']
                ]);
            }
        }
        fputcsv($out, []);

        // Post-Activity Compliance
        fputcsv($out, ['--- POST-ACTIVITY COMPLIANCE ---']);
        $compPctStr = ($complianceResult['compliance_percentage'] !== null)
            ? number_format($complianceResult['compliance_percentage'], 1) . '%'
            : 'Not Verifiable';
        fputcsv($out, ['Overall Status', $complianceResult['overall_status']]);
        fputcsv($out, ['Compliance Percentage', $compPctStr]);
        fputcsv($out, ['Verifiable Checks', $complianceResult['verifiable_count'] . ' / ' . $complianceResult['total_checks']]);
        fputcsv($out, ['Compliant Checks', $complianceResult['compliant_count']]);
        fputcsv($out, ['Non-Compliant Checks', $complianceResult['non_compliant_count']]);
        fputcsv($out, ['Not Verifiable Checks', $complianceResult['not_verifiable_count']]);
        fputcsv($out, []);
        fputcsv($out, ['Check Name', 'Result', 'Approved / Proposal Value', 'Actual / Post-Event Value']);
        foreach (($complianceResult['checks'] ?? []) as $chk) {
            $cName = $complianceNameMap[$chk['field']] ?? $chk['field'];
            $approvedVal = !empty($chk['approved_value']) ? $chk['approved_value'] : 'Not Defined';
            $actualVal = ($chk['result'] === 'Not Verifiable' || $chk['actual_value'] === null || trim((string)$chk['actual_value']) === '')
                ? 'Not Verifiable'
                : (string)$chk['actual_value'];
            fputcsv($out, [$cName, $chk['result'], $approvedVal, $actualVal]);
        }
        fputcsv($out, []);

        // 3. KPI Results & Achievement Values
        fputcsv($out, ['--- KPI RESULTS & ACHIEVEMENT VALUES ---']);
        fputcsv($out, ['KPI / Indicator', 'Target', 'Actual', 'Achievement', 'Status']);
        if (empty($allKpiRows)) {
            fputcsv($out, ['No deterministic KPI calculation records available for this activity.']);
        } else {
            foreach ($allKpiRows as $k) {
                fputcsv($out, [
                    $k['indicator'],
                    $k['target'],
                    $k['actual'],
                    $k['achievement'],
                    $k['status']
                ]);
            }
        }
        fputcsv($out, []);

        // 4. Participant Evaluation Results & Comments
        fputcsv($out, ['--- PARTICIPANT EVALUATION RESULTS & COMMENTS ---']);
        fputcsv($out, ['#', 'Criteria / Question', 'Rating (1-4)', 'Evaluator', 'Date', 'Comments']);
        if (empty($allEvaluations)) {
            fputcsv($out, ['No participant evaluation records recorded for this activity.']);
        } else {
            foreach ($allEvaluations as $idx => $ev) {
                $ratingStr = $ev['rating'] !== null ? $ev['rating'] . ' / 4' : 'N/A';
                $commentStr = trim((string)($ev['comments'] ?? ''));
                fputcsv($out, [
                    $idx + 1,
                    $ev['criteria'] ?? 'General',
                    $ratingStr,
                    $ev['evaluator_name'] ?? 'Anonymous',
                    $ev['evaluated_at'] ? date('Y-m-d H:i', strtotime($ev['evaluated_at'])) : 'N/A',
                    $commentStr !== '' ? $commentStr : '-'
                ]);
            }
        }
        fputcsv($out, []);

        // AI-Powered Participant Feedback Summary by Question
        if (!empty($questionSummaries)) {
            fputcsv($out, ['--- AI-POWERED PARTICIPANT FEEDBACK SUMMARY (BY QUESTION) ---']);
            fputcsv($out, ['Question / Criteria', 'Total Responses', 'Average Rating', 'Majority Rating & Consensus', 'AI Qualitative Synthesis']);
            foreach ($questionSummaries as $qs) {
                fputcsv($out, [
                    $qs['question'],
                    $qs['total_responses'],
                    $qs['avg_rating'] . ' / 4.0',
                    $qs['majority_rating'] . ' / 4 (' . $qs['majority_label'] . ' - ' . $qs['majority_pct'] . '%)',
                    $qs['ai_synthesis']
                ]);
            }
            fputcsv($out, []);
        }

        // 5. Approval & Endorsement History
        fputcsv($out, ['--- APPROVAL & ENDORSEMENT HISTORY ---']);
        fputcsv($out, ['Reviewer', 'Role', 'Action', 'Date & Time', 'Remarks / Notes']);
        if (empty($approvalLogs)) {
            fputcsv($out, ['No approval history recorded for this activity.']);
        } else {
            foreach ($approvalLogs as $log) {
                fputcsv($out, [
                    $log['reviewer_name'] ?? 'System',
                    getUserRoleLabel($log['reviewer_role'] ?? 'N/A'),
                    ucfirst($log['action']),
                    $log['acted_at'] ? date('Y-m-d H:i:s', strtotime($log['acted_at'])) : 'N/A',
                    $log['notes'] ?? '-'
                ]);
            }
        }
        fputcsv($out, []);

        // 6. Centralized Activity Documentation
        fputcsv($out, ['--- CENTRALIZED ACTIVITY DOCUMENTATION ---']);
        fputcsv($out, ['Document Name', 'Type', 'Uploaded By', 'Upload Date', 'Secure Download URL']);
        if (empty($activityDocs)) {
            fputcsv($out, ['No attached documents recorded for this activity.']);
        } else {
            foreach ($activityDocs as $doc) {
                fputcsv($out, [
                    $doc['file_name'],
                    ucwords(str_replace('_', ' ', $doc['doc_type'] ?? 'document')),
                    $doc['uploader_name'] ?? 'N/A',
                    $doc['uploaded_at'] ? date('Y-m-d H:i:s', strtotime($doc['uploaded_at'])) : 'N/A',
                    BASE_URL . '/api/document-download.php?id=' . (int)$doc['id']
                ]);
            }
        }
        fputcsv($out, []);

        // 7. AI Numerical KPI Insights Summary
        fputcsv($out, ['--- AI NUMERICAL KPI INTERPRETATION (ADVISORY ONLY) ---']);
        if (empty($aiInsights)) {
            fputcsv($out, ['No AI interpretation generated yet.']);
        } else {
            if (!empty($aiInsights['overall_insight'])) {
                fputcsv($out, ['Overall Analysis Summary', $aiInsights['overall_insight']]);
            }
            if (!empty($aiInsights['strengths'])) {
                fputcsv($out, ['Strengths']);
                foreach ($aiInsights['strengths'] as $s) {
                    fputcsv($out, ['  - ' . $s]);
                }
            }
            if (!empty($aiInsights['areas_of_attention'])) {
                fputcsv($out, ['Areas of Attention']);
                foreach ($aiInsights['areas_of_attention'] as $a) {
                    fputcsv($out, ['  - ' . $a]);
                }
            }
            if (!empty($aiInsights['key_findings'])) {
                fputcsv($out, ['Key Findings']);
                foreach ($aiInsights['key_findings'] as $f) {
                    fputcsv($out, ['  - ' . $f]);
                }
            }
            if (!empty($aiInsights['recommendations'])) {
                fputcsv($out, ['Recommendations']);
                foreach ($aiInsights['recommendations'] as $r) {
                    fputcsv($out, ['  - ' . $r]);
                }
            }
        }
        fputcsv($out, ['Advisory Note', 'AI-generated insights are advisory only and should be reviewed by authorized administrators before making decisions.']);

        fclose($out);
        exit;
    }
    
    // Render individual report page
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
      <meta charset="UTF-8">
      <title>KPI Report - <?= htmlspecialchars($activity['title']) ?></title>
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <script>
    (function() {
      try {
        var savedTheme = localStorage.getItem('sti-theme');
        if (savedTheme === 'dark') {
          document.documentElement.dataset.theme = 'dark';
        } else {
          document.documentElement.dataset.theme = 'light';
        }
      } catch (e) {}
    })();
  </script>
      <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
      <style>
        /* Typography Standardization: Strict Plus Jakarta Sans */
        body, body *,
        h1, h2, h3, h4, h5, h6,
        .page-title,
        .topbar .page-title,
        .card-header h2,
        .card-header h3,
        th, td, table th, table td,
        .badge, .btn,
        .topbar-user-name, .topbar-user-role,
        label, .form-label, input, button, select, textarea {
          font-family: 'Plus Jakarta Sans', sans-serif !important;
        }

        .page-title,
        .topbar .page-title {
          font-family: 'Plus Jakarta Sans', sans-serif !important;
          font-size: 1.15rem !important;
          font-weight: 800 !important;
          color: #0A1628 !important;
          line-height: 1.2 !important;
          letter-spacing: -0.02em !important;
        }
        [data-theme="dark"] .page-title,
        [data-theme="dark"] .topbar .page-title {
          color: #F8FAFC !important;
        }

        .print-only { display: none; }
        header.topbar,
        header.topbar.no-print {
          display: flex !important;
          align-items: center !important;
          justify-content: space-between !important;
          gap: 12px;
          flex-wrap: nowrap;
        }
        header.topbar .topbar-right {
          display: flex !important;
          align-items: center !important;
          gap: 10px;
          flex-wrap: nowrap;
          margin-left: auto;
        }
        .main-wrap,
        .content,
        .card,
        .card-body,
        .table-wrap {
          min-width: 0;
          max-width: 100%;
          box-sizing: border-box;
        }
        @page {
          size: landscape;
          margin: 12mm 15mm;
        }
        @media print {
          *, *::before, *::after {
            box-shadow: none !important;
            text-shadow: none !important;
          }
          html, body, [data-theme="dark"], [data-theme="dark"] body {
            font-size: 10pt !important;
            background: #FFFFFF !important;
            color: #0A1628 !important;
            font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif !important;
            margin: 0 !important;
            padding: 0 !important;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
          }
          .no-print,
          .sidebar,
          aside.sidebar,
          .topbar,
          header.topbar,
          .print-btn,
          .theme-toggle-btn,
          #themeToggleBtn,
          .topbar-profile,
          #topbarProfileBtn,
          .topbar-profile-menu,
          .topbar-widget-btn,
          #notifBellBtn,
          #notifModal,
          .btn,
          button,
          .walkthrough-overlay,
          .walkthrough-spotlight,
          .walkthrough-step-tooltip {
            display: none !important;
            visibility: hidden !important;
            height: 0 !important;
            margin: 0 !important;
            padding: 0 !important;
          }
          .main-wrap {
            margin: 0 !important;
            padding: 0 !important;
            width: 100% !important;
            max-width: 100% !important;
          }
          .content {
            padding: 0 !important;
            margin: 0 !important;
            width: 100% !important;
            max-width: 100% !important;
          }
          .card, [data-theme="dark"] .card {
            border: 1px solid #CBD5E1 !important;
            background: #FFFFFF !important;
            box-shadow: none !important;
            margin-bottom: 16px !important;
            page-break-inside: avoid;
          }
          .table-wrap, [data-theme="dark"] .table-wrap {
            overflow: visible !important;
            overflow-x: visible !important;
            background: #FFFFFF !important;
            border: none !important;
          }
          table {
            width: 100% !important;
            table-layout: auto !important;
            border-collapse: collapse !important;
          }
        }
        .report-header { border-bottom: 2px solid var(--accent); padding-bottom: 12px; margin-bottom: 20px; }
        .report-section { margin-bottom: 20px; }

        /* AI-Powered Participant Feedback Summary Section */
        .feedback-question-card {
          animation: feedbackFadeIn 0.25s ease-in-out;
        }
        @keyframes feedbackFadeIn {
          from { opacity: 0; transform: translateY(4px); }
          to { opacity: 1; transform: translateY(0); }
        }
        .feedback-metric-box {
          background: var(--bg-base);
          border: 1px solid var(--border);
          transition: transform 0.15s ease, box-shadow 0.15s ease;
        }
        [data-theme="dark"] .feedback-metric-box,
        [data-theme="dark"] .feedback-distribution-wrapper {
          background: #1e293b !important;
          border-color: #334155 !important;
        }
        [data-theme="dark"] .feedback-ai-summary-callout {
          background: linear-gradient(135deg, rgba(2, 132, 199, 0.18) 0%, rgba(124, 58, 237, 0.14) 100%) !important;
          border-left: 4px solid #38bdf8 !important;
        }
        [data-theme="dark"] .feedback-comments-list {
          background: #0f172a !important;
          border-color: #334155 !important;
        }
        [data-theme="dark"] .feedback-pill-btn:not(.active) {
          background: #1e293b !important;
          color: #94a3b8 !important;
          border-color: #334155 !important;
        }
        .feedback-pill-btn:hover:not(.active) {
          background: rgba(2, 132, 199, 0.1) !important;
          color: #0284c7 !important;
        }
        .feedback-summary-pillars {
          display: grid;
          grid-template-columns: repeat(3, minmax(0, 1fr));
          gap: 12px;
          margin-bottom: 16px;
        }
        .feedback-pillar-card {
          background: var(--bg-base);
          border: 1px solid var(--border);
          border-radius: 8px;
          padding: 12px 14px;
          display: flex;
          flex-direction: column;
        }
        [data-theme="dark"] .feedback-pillar-card {
          background: #1e293b !important;
          border-color: #334155 !important;
        }
        .feedback-pillar-card .pillar-title {
          font-size: 0.72rem;
          font-weight: 700;
          text-transform: uppercase;
          letter-spacing: 0.4px;
          color: var(--text-muted);
          margin-bottom: 6px;
          display: flex;
          align-items: center;
          gap: 5px;
        }
        .feedback-pillar-card .pillar-content {
          font-size: 0.84rem;
          font-weight: 600;
          color: var(--text-main);
          line-height: 1.45;
        }
        .recurring-themes-wrap {
          display: flex;
          flex-wrap: wrap;
          gap: 6px;
          margin-top: 2px;
        }
        .recurring-theme-tag {
          display: inline-flex;
          align-items: center;
          gap: 4px;
          background: rgba(2, 132, 199, 0.08);
          border: 1px solid rgba(2, 132, 199, 0.2);
          color: #0369a1;
          font-size: 0.75rem;
          font-weight: 600;
          padding: 3px 8px;
          border-radius: 999px;
          line-height: 1.3;
        }
        [data-theme="dark"] .recurring-theme-tag {
          background: rgba(56, 189, 248, 0.12);
          border-color: rgba(56, 189, 248, 0.25);
          color: #38bdf8;
        }

        /* Participant Comments Table & Drawer Pagination */
        .comments-pagination-toolbar {
          display: flex;
          justify-content: space-between;
          align-items: center;
          flex-wrap: wrap;
          gap: 12px;
          padding: 14px 20px;
          border-top: 1px solid var(--border);
          background: var(--bg-base);
        }
        [data-theme="dark"] .comments-pagination-toolbar {
          background: #1e293b !important;
          border-color: #334155 !important;
        }
        .table-pill-btn {
          min-width: 34px;
          height: 34px;
          padding: 0 8px;
          border-radius: 6px;
          border: 1px solid var(--border);
          background: var(--bg-base);
          color: var(--text-main);
          font-weight: 700;
          font-size: 0.8rem;
          cursor: pointer;
          transition: all 0.15s ease;
          display: inline-flex;
          align-items: center;
          justify-content: center;
        }
        .table-pill-btn:hover:not(.active) {
          background: rgba(2, 132, 199, 0.1) !important;
          color: #0284c7 !important;
          border-color: rgba(2, 132, 199, 0.3) !important;
        }
        .table-pill-btn.active {
          background: #0284c7 !important;
          color: #ffffff !important;
          border-color: #0284c7 !important;
        }
        .table-pill-ellipsis {
          display: inline-flex;
          align-items: center;
          justify-content: center;
          padding: 0 4px;
          color: var(--text-muted);
          font-weight: 700;
          font-size: 0.85rem;
        }
        [data-theme="dark"] .table-pill-btn:not(.active) {
          background: #1e293b !important;
          color: #94a3b8 !important;
          border-color: #334155 !important;
        }
        @media print {
          .feedback-question-card {
            display: block !important;
            margin-bottom: 24px !important;
            page-break-inside: avoid !important;
          }
          .feedback-pagination-toolbar,
          .feedback-page-counter,
          .toggle-feedback-comments-btn,
          .comments-pagination-toolbar,
          .drawer-pagination-toolbar {
            display: none !important;
          }
          #participantCommentsTable tbody tr {
            display: table-row !important;
          }
          .drawer-comment-item {
            display: block !important;
          }
          .feedback-comments-list {
            display: block !important;
            max-height: none !important;
            overflow: visible !important;
          }
        }
        @media (max-width: 768px) {
          .comments-pagination-toolbar {
            flex-direction: column !important;
            align-items: stretch !important;
            gap: 10px !important;
            padding: 12px 14px !important;
          }
          .comments-pagination-controls {
            width: 100% !important;
            justify-content: space-between !important;
          }
          .comments-page-pills {
            justify-content: center !important;
            flex-wrap: wrap !important;
          }
          .comments-pagination-info {
            text-align: center !important;
          }
          .feedback-summary-pillars {
            grid-template-columns: 1fr !important;
            gap: 8px !important;
          }
          .feedback-metrics-grid {
            grid-template-columns: 1fr 1fr !important;
            gap: 8px !important;
          }
          .feedback-metric-box {
            padding: 10px !important;
          }
          .feedback-pagination-toolbar {
            flex-direction: column !important;
            align-items: stretch !important;
          }
          .feedback-nav-btn {
            width: 100% !important;
            justify-content: center !important;
          }
          .feedback-page-pills {
            justify-content: center !important;
            margin-block: 4px !important;
          }
          .task-summary-strip {
            grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
            gap: 8px !important;
          }
          .compliance-summary-strip {
            grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
            gap: 8px !important;
          }
          .feedback-strengths-grid {
            grid-template-columns: 1fr !important;
            gap: 12px !important;
          }
          .activity-info-grid {
            grid-template-columns: 1fr !important;
            gap: 8px !important;
          }
        }
        @media (max-width: 480px) {
          .feedback-metrics-grid {
            grid-template-columns: 1fr !important;
          }
          .task-summary-strip {
            grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
          }
          .compliance-summary-strip {
            grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
          }
        }
        .activity-info-grid {
          display: grid;
          grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
          gap: 12px;
          word-break: break-word;
          overflow-wrap: anywhere;
        }
        .table-wrap {
          width: 100% !important;
          max-width: 100% !important;
          overflow-x: auto !important;
          -webkit-overflow-scrolling: touch !important;
          position: relative;
        }
        .kpi-table {
          width: 100%;
          min-width: 0;
          border-collapse: collapse;
          margin-top: 0;
          table-layout: auto;
        }
        .kpi-table.no-mobile-cards {
          width: 100% !important;
          min-width: 0 !important;
        }
        #taskPerformanceTable.no-mobile-cards,
        #complianceChecksTable.no-mobile-cards,
        #participantCommentsTable.no-mobile-cards {
          width: 100% !important;
          min-width: 0 !important;
        }
        #taskPerformanceTable th,
        #complianceChecksTable th,
        #participantCommentsTable th,
        .kpi-table th {
          white-space: normal !important;
          word-break: normal !important;
          overflow-wrap: break-word !important;
          line-height: 1.25;
        }
        .detailed-register-table {
          width: 100% !important;
          min-width: 0 !important;
          max-width: 100% !important;
          table-layout: fixed !important;
        }
        .detailed-register-table th {
          white-space: normal !important;
          word-break: normal !important;
          overflow-wrap: break-word !important;
          line-height: 1.25;
          padding: 0.55rem 0.4rem !important;
          font-size: clamp(0.62rem, 0.7vw, 0.76rem) !important;
          letter-spacing: 0.01em;
        }
        .detailed-register-table td {
          padding: 0.6rem 0.4rem !important;
          font-size: clamp(0.72rem, 0.8vw, 0.86rem) !important;
          line-height: 1.35;
          white-space: normal !important;
          overflow-wrap: break-word;
          word-break: break-word;
        }
        .detailed-register-table th:nth-child(1),
        .detailed-register-table td:nth-child(1) { width: 3.5%; text-align: center; }
        .detailed-register-table th:nth-child(2),
        .detailed-register-table td:nth-child(2) { width: 22.5%; }
        .detailed-register-table th:nth-child(3),
        .detailed-register-table td:nth-child(3) { width: 10%; }
        .detailed-register-table th:nth-child(4),
        .detailed-register-table td:nth-child(4) { width: 13%; }
        .detailed-register-table th:nth-child(5),
        .detailed-register-table td:nth-child(5) { width: 9%; }
        .detailed-register-table th:nth-child(6),
        .detailed-register-table td:nth-child(6) { width: 9%; }
        .detailed-register-table th:nth-child(7),
        .detailed-register-table td:nth-child(7) { width: 11%; }
        .detailed-register-table th:nth-child(8),
        .detailed-register-table td:nth-child(8) { width: 8%; }
        .detailed-register-table th:nth-child(9),
        .detailed-register-table td:nth-child(9) { width: 7%; text-align: center; }
        .detailed-register-table th:nth-child(10),
        .detailed-register-table td:nth-child(10) { width: 7%; text-align: center; }
        .detailed-register-table .badge {
          font-size: 0.68rem;
          padding: 2px 7px;
          white-space: normal;
          text-align: center;
          line-height: 1.2;
        }
        @media (max-width: 768px) {
          .detailed-register-table,
          .kpi-table.no-mobile-cards {
            min-width: 760px !important;
            table-layout: auto !important;
          }
        }
        @media (max-width: 768px) {
          .table-wrap {
            overflow-x: auto !important;
            -webkit-overflow-scrolling: touch !important;
            width: 100% !important;
            max-width: 100% !important;
            display: block !important;
          }
          .kpi-table {
            width: max-content !important;
            min-width: 100% !important;
            table-layout: auto !important;
          }
        }
        .kpi-table th, .kpi-table td {
          border: 1px solid var(--border);
          padding: 8px 10px;
          text-align: left;
          vertical-align: middle;
        }
        .kpi-table th {
          background: var(--bg-base);
          font-size: 0.72rem;
          font-weight: 700;
          text-transform: uppercase;
          letter-spacing: 0.35px;
          line-height: 1.25;
          white-space: nowrap !important;
          word-break: normal !important;
          overflow-wrap: normal !important;
        }
        .kpi-table td {
          font-size: 0.82rem;
          white-space: nowrap;
          word-break: normal;
          overflow-wrap: normal;
        }
        .kpi-table td.allow-wrap,
        .kpi-table td.wrap-cell,
        .kpi-table td.desc-cell,
        .kpi-table td.title-cell {
          white-space: normal !important;
          min-width: 180px !important;
          max-width: 320px !important;
          word-break: break-word !important;
          overflow-wrap: break-word !important;
        }
      </style>
      <!-- jsPDF & autoTable CDN for Client-Side PDF Export -->
      <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
      <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js"></script>
    </head>
    <?php
    $themeMap = ['faculty' => 'theme-faculty', 'program_head' => 'theme-faculty', 'admin1' => 'theme-arjay', 'admin2' => 'theme-ian', 'dean' => 'theme-dean'];
    $bodyTheme = $themeMap[$user['role']] ?? 'theme-dean';
    $backFallbackUrl = BASE_URL . '/' . ($user['role'] === 'faculty' || $user['role'] === 'program_head' ? 'faculty/kpi.php' : ($user['role'] === 'admin1' ? 'admin1/activities.php' : ($user['role'] === 'admin2' ? 'admin2/kpi-overview.php' : 'dean/kpi-reports.php')));
    ?>
    <body class="<?= $bodyTheme ?>">
      <?php include __DIR__ . '/../includes/sidebar.php'; ?>
      <div class="main-wrap">
        <header class="topbar no-print">
          <div class="page-title">Full Activity KPI Report</div>
          <div class="topbar-right">
            <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
            <button class="btn btn-primary btn-sm" id="exportPdfBtn" onclick="exportReportToPdf()">📄 Export PDF</button>
            <a href="?activity_id=<?= $activityId ?>&export=csv" class="btn btn-outline btn-sm">📥 Export CSV</a>
            <a href="<?= htmlspecialchars($backFallbackUrl) ?>" onclick="if (window.opener) { window.close(); return false; } else if (document.referrer && document.referrer.indexOf(window.location.host) !== -1 && window.history.length > 1) { history.back(); return false; }" class="btn btn-outline btn-sm">← Back</a>
            <!-- User Profile Control -->
            <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
          </div>
        </header>
        <div class="content">

          <!-- Mobile Page Action Toolbar (Rendered cleanly below topbar on mobile) -->
          <div class="mobile-page-actions">
            <button class="btn btn-primary btn-sm" onclick="exportReportToPdf()">📄 Export PDF</button>
            <a href="?activity_id=<?= $activityId ?>&export=csv" class="btn btn-outline btn-sm">📥 Export CSV</a>
            <a href="<?= htmlspecialchars($backFallbackUrl) ?>" onclick="if (window.opener) { window.close(); return false; } else if (document.referrer && document.referrer.indexOf(window.location.host) !== -1 && window.history.length > 1) { history.back(); return false; }" class="btn btn-outline btn-sm">← Back</a>
          </div>
          <div class="report-header">
            <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.35rem; font-weight:800;">STI College Marikina</div>
            <div style="font-size:1.1rem; font-weight:700; color:var(--accent); margin-top:4px;">Academic Activity KPI Report</div>
            <div class="text-sm text-muted" style="margin-top:6px;">Generated: <?= date('F j, Y g:i A') ?></div>
          </div>

          <div class="card report-section">
            <div class="card-header"><h2>Activity Information</h2></div>
            <div class="card-body">
              <div class="activity-info-grid">
                <div><strong>Title:</strong> <?= htmlspecialchars($activity['title']) ?></div>
                <div><strong>Faculty In-Charge:</strong> <?= htmlspecialchars($activity['faculty_name']) ?></div>
                <div><strong>Event Date:</strong> <?= $activity['event_date'] ? date('F j, Y', strtotime($activity['event_date'])) : '—' ?></div>
                <div><strong>Venue:</strong> <?= htmlspecialchars($activity['venue'] ?? '—') ?></div>
                <div><strong>Status:</strong> <?= ucfirst($activity['status']) ?></div>
                <div><strong>Overall Performance Score:</strong> <?= $kpiResults['overall_performance'] !== null ? $kpiResults['overall_performance'] . '%' : '—' ?> (<?= $kpiResults['overall_status'] ?>)</div>
                <?php $clrInfoReport = getActivityClearanceInfo($activity); ?>
                <div><strong>Large Event Clearance:</strong> <?= $clrInfoReport['badge'] ?> <span class="text-sm"><?= htmlspecialchars($clrInfoReport['label']) ?></span></div>
              </div>
            </div>
          </div>

          <!-- Section: Task & Performance Summary -->
          <div class="card report-section" id="taskPerformanceSummarySection">
            <div class="card-header"><h2>Task &amp; Performance Summary</h2></div>
            <div class="card-body">
              <div class="task-summary-strip" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(125px, 1fr)); gap:12px; margin-bottom:18px;">
                <div class="task-summary-card" style="background:var(--bg-base); border:1px solid var(--border); border-radius:8px; padding:12px 14px; text-align:center;">
                  <div style="font-size:0.7rem; font-weight:700; text-transform:uppercase; color:var(--text-muted); letter-spacing:0.4px;">Total Tasks</div>
                  <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.4rem; font-weight:800; color:var(--text-main); margin-top:2px;"><?= $reportTasksTotal ?></div>
                </div>
                <div class="task-summary-card" style="background:var(--bg-base); border:1px solid var(--border); border-radius:8px; padding:12px 14px; text-align:center;">
                  <div style="font-size:0.7rem; font-weight:700; text-transform:uppercase; color:var(--text-muted); letter-spacing:0.4px;">Completed</div>
                  <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.4rem; font-weight:800; color:#10b981; margin-top:2px;"><?= $reportTasksCompleted ?></div>
                </div>
                <div class="task-summary-card" style="background:var(--bg-base); border:1px solid var(--border); border-radius:8px; padding:12px 14px; text-align:center;">
                  <div style="font-size:0.7rem; font-weight:700; text-transform:uppercase; color:var(--text-muted); letter-spacing:0.4px;">In Progress</div>
                  <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.4rem; font-weight:800; color:#0284c7; margin-top:2px;"><?= $reportTasksInProgress ?></div>
                </div>
                <div class="task-summary-card" style="background:var(--bg-base); border:1px solid var(--border); border-radius:8px; padding:12px 14px; text-align:center;">
                  <div style="font-size:0.7rem; font-weight:700; text-transform:uppercase; color:var(--text-muted); letter-spacing:0.4px;">Not Started</div>
                  <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.4rem; font-weight:800; color:#64748b; margin-top:2px;"><?= $reportTasksNotStarted ?></div>
                </div>
                <div class="task-summary-card" style="background:var(--bg-base); border:1px solid var(--border); border-radius:8px; padding:12px 14px; text-align:center;">
                  <div style="font-size:0.7rem; font-weight:700; text-transform:uppercase; color:var(--text-muted); letter-spacing:0.4px;">Delayed</div>
                  <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.4rem; font-weight:800; color:<?= $reportTasksDelayed > 0 ? '#ef4444' : 'var(--text-muted)' ?>; margin-top:2px;"><?= $reportTasksDelayed ?></div>
                </div>
                <div class="task-summary-card" style="background:var(--bg-base); border:1px solid var(--border); border-radius:8px; padding:12px 14px; text-align:center;">
                  <div style="font-size:0.7rem; font-weight:700; text-transform:uppercase; color:var(--text-muted); letter-spacing:0.4px;">Overall Completion %</div>
                  <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.4rem; font-weight:800; color:<?= $reportTasksOverallPct >= 100 ? '#10b981' : ($reportTasksDelayed > 0 ? '#ef4444' : 'var(--accent)') ?>; margin-top:2px;"><?= $reportTasksOverallPct ?>%</div>
                </div>
              </div>

              <?php if (empty($reportTasks)): ?>
                <div class="text-muted text-sm" style="text-align:center; padding:20px; background:var(--bg-base); border:1px dashed var(--border); border-radius:8px;">
                  No task assignments or progress records recorded for this activity.
                </div>
              <?php else: ?>
                <div class="table-wrap" style="overflow-x:auto;">
                  <table class="kpi-table no-mobile-cards" id="taskPerformanceTable" style="margin-top:0;">
                    <thead>
                      <tr>
                        <th>Activity</th>
                        <th>Spearheading Department</th>
                        <th>Committee</th>
                        <th>Member</th>
                        <th>Task</th>
                        <th>Due Date</th>
                        <th>Completion %</th>
                        <th>Status</th>
                        <th>Timing</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($reportTasks as $t): ?>
                      <tr>
                        <td class="title-cell"><strong><?= htmlspecialchars($activity['title']) ?></strong></td>
                        <td>
                          <span class="badge badge-secondary" style="font-size:0.75rem;">
                            <?= htmlspecialchars($spearheadDept) ?>
                          </span>
                        </td>
                        <td><?= htmlspecialchars($t['committee']) ?></td>
                        <td><strong><?= htmlspecialchars($t['member']) ?></strong></td>
                        <td class="desc-cell">
                          <div style="font-weight:600;"><?= htmlspecialchars($t['task_title']) ?></div>
                          <?php if (!empty($t['task_description'])): ?>
                            <small class="text-muted" style="display:block; font-size:0.72rem; margin-top:2px;">
                              <?= htmlspecialchars(function_exists('mb_strimwidth') ? mb_strimwidth($t['task_description'], 0, 75, '...') : (strlen($t['task_description']) > 75 ? substr($t['task_description'], 0, 72) . '...' : $t['task_description'])) ?>
                            </small>
                          <?php endif; ?>
                        </td>
                        <td>
                          <?= !empty($t['due_date']) ? date('M j, Y', strtotime($t['due_date'])) : '<span class="text-muted">—</span>' ?>
                        </td>
                        <td>
                          <div style="display:inline-flex; align-items:center; gap:6px;">
                            <div style="width:48px; height:6px; background:var(--border); border-radius:3px; overflow:hidden; display:inline-block; vertical-align:middle;">
                              <div style="width:<?= min(100, max(0, $t['completion_pct'])) ?>%; height:100%; background:<?= $t['timing_color'] ?>; border-radius:3px;"></div>
                            </div>
                            <span style="font-weight:700; font-size:0.78rem; min-width:32px;"><?= $t['completion_pct'] ?>%</span>
                          </div>
                        </td>
                        <td><?= getTaskStatusBadge($t['status']) ?></td>
                        <td><?= $t['timing_badge'] ?></td>
                      </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            </div>
          </div>

          <!-- Section: Post-Activity Compliance -->
          <div class="card report-section" id="postActivityComplianceSection">
            <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
              <h2 style="margin:0;">🛡️ Post-Activity Compliance</h2>
              <span class="badge <?= $complianceStatusBadgeClass ?>" style="font-size:0.82rem; padding:4px 10px; font-weight:700;">
                <?= htmlspecialchars($complianceResult['overall_status'] ?? 'Not Verifiable') ?>
              </span>
            </div>
            <div class="card-body">
              <div class="compliance-summary-strip" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(140px, 1fr)); gap:12px; margin-bottom:18px;">
                <div class="compliance-summary-card" style="background:var(--bg-base); border:1px solid var(--border); border-radius:8px; padding:12px 14px; text-align:center;">
                  <div style="font-size:0.7rem; font-weight:700; text-transform:uppercase; color:var(--text-muted); letter-spacing:0.4px;">Compliance Rate</div>
                  <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.4rem; font-weight:800; color:var(--text-main); margin-top:2px;">
                    <?php if (($complianceResult['compliance_percentage'] ?? null) !== null): ?>
                      <?= number_format($complianceResult['compliance_percentage'], 1) ?>%
                    <?php else: ?>
                      <span class="badge badge-secondary" style="font-size:0.8rem;">Not Verifiable</span>
                    <?php endif; ?>
                  </div>
                </div>
                <div class="compliance-summary-card" style="background:var(--bg-base); border:1px solid var(--border); border-radius:8px; padding:12px 14px; text-align:center;">
                  <div style="font-size:0.7rem; font-weight:700; text-transform:uppercase; color:var(--text-muted); letter-spacing:0.4px;">Verifiable Checks</div>
                  <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.4rem; font-weight:800; color:var(--text-main); margin-top:2px;">
                    <?= (int)($complianceResult['verifiable_count'] ?? 0) ?> <span style="font-size:0.8rem; font-weight:400; color:var(--text-muted);">/ <?= (int)($complianceResult['total_checks'] ?? 8) ?></span>
                  </div>
                </div>
                <div class="compliance-summary-card" style="background:var(--bg-base); border:1px solid var(--border); border-radius:8px; padding:12px 14px; text-align:center;">
                  <div style="font-size:0.7rem; font-weight:700; text-transform:uppercase; color:var(--text-muted); letter-spacing:0.4px;">Compliant Checks</div>
                  <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.4rem; font-weight:800; color:#10b981; margin-top:2px;">
                    <?= (int)($complianceResult['compliant_count'] ?? 0) ?>
                  </div>
                </div>
                <div class="compliance-summary-card" style="background:var(--bg-base); border:1px solid var(--border); border-radius:8px; padding:12px 14px; text-align:center;">
                  <div style="font-size:0.7rem; font-weight:700; text-transform:uppercase; color:var(--text-muted); letter-spacing:0.4px;">Non-Compliant Checks</div>
                  <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.4rem; font-weight:800; color:<?= ($complianceResult['non_compliant_count'] ?? 0) > 0 ? '#ef4444' : 'var(--text-muted)' ?>; margin-top:2px;">
                    <?= (int)($complianceResult['non_compliant_count'] ?? 0) ?>
                  </div>
                </div>
                <div class="compliance-summary-card" style="background:var(--bg-base); border:1px solid var(--border); border-radius:8px; padding:12px 14px; text-align:center;">
                  <div style="font-size:0.7rem; font-weight:700; text-transform:uppercase; color:var(--text-muted); letter-spacing:0.4px;">Not Verifiable Checks</div>
                  <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.4rem; font-weight:800; color:var(--text-muted); margin-top:2px;">
                    <?= (int)($complianceResult['not_verifiable_count'] ?? 0) ?>
                  </div>
                </div>
              </div>

              <div class="table-wrap" style="overflow-x:auto;">
                <table class="kpi-table no-mobile-cards" id="complianceChecksTable" style="margin-top:0;">
                  <thead>
                    <tr>
                      <th style="min-width:180px;">Check Name</th>
                      <th style="min-width:110px;">Result</th>
                      <th style="min-width:200px;">Approved / Proposal Value</th>
                      <th style="min-width:200px;">Actual / Post-Event Value</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach (($complianceResult['checks'] ?? []) as $check):
                        $checkLabel = $complianceNameMap[$check['field']] ?? $check['field'];
                        $resBadgeClass = match($check['result']) {
                            'Compliant' => 'badge-success',
                            'Partially Compliant' => 'badge-warning',
                            'Not Compliant', 'Non-Compliant' => 'badge-danger',
                            default => 'badge-secondary'
                        };
                    ?>
                    <tr>
                      <td class="wrap-cell">
                        <strong style="display:block; font-size:0.85rem; color:var(--text-main);"><?= htmlspecialchars($checkLabel) ?></strong>
                        <?php if (!empty($check['notes'])): ?>
                          <span class="text-sm text-muted" style="display:block; font-size:0.75rem; margin-top:2px; line-height:1.3;"><?= htmlspecialchars($check['notes']) ?></span>
                        <?php endif; ?>
                      </td>
                      <td style="white-space:nowrap;">
                        <span class="badge <?= $resBadgeClass ?>" style="font-weight:700;">
                          <?= htmlspecialchars($check['result']) ?>
                        </span>
                      </td>
                      <td class="wrap-cell">
                        <?php if (!empty($check['approved_value'])): ?>
                          <div style="font-size:0.82rem; line-height:1.4; white-space:pre-wrap; min-width:180px;"><?= htmlspecialchars($check['approved_value']) ?></div>
                        <?php else: ?>
                          <span class="badge badge-secondary" style="font-size:0.75rem;">Not Defined</span>
                        <?php endif; ?>
                      </td>
                      <td class="wrap-cell">
                        <?php if ($check['result'] === 'Not Verifiable' || $check['actual_value'] === null || trim((string)$check['actual_value']) === ''): ?>
                          <span class="badge badge-secondary" style="font-size:0.75rem;">Not Verifiable</span>
                        <?php else: ?>
                          <div style="font-size:0.82rem; line-height:1.4; white-space:pre-wrap; min-width:180px;"><?= htmlspecialchars($check['actual_value']) ?></div>
                        <?php endif; ?>
                      </td>
                    </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>

          <!-- Section 2: Approval & Endorsement History -->
          <div class="card report-section">
            <div class="card-header"><h2>Approval &amp; Endorsement History</h2></div>
            <div class="card-body" style="padding:0;">
              <?php if (empty($approvalLogs)): ?>
                <div class="text-muted text-sm" style="padding:16px 20px;">No approval history recorded for this activity.</div>
              <?php else: ?>
                <div class="table-wrap" style="overflow-x:auto;">
                  <table class="kpi-table no-mobile-cards" style="margin-top:0;">
                    <thead>
                      <tr>
                        <th>Reviewer</th>
                        <th>Role</th>
                        <th>Action</th>
                        <th>Date &amp; Time</th>
                        <th>Remarks / Notes</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($approvalLogs as $log): 
                        $actionCls = 'badge-secondary';
                        if ($log['action'] === 'approved') $actionCls = 'badge-success';
                        elseif ($log['action'] === 'forwarded') $actionCls = 'badge-info';
                        elseif ($log['action'] === 'returned') $actionCls = 'badge-warning';
                        elseif ($log['action'] === 'rejected') $actionCls = 'badge-danger';
                      ?>
                      <tr>
                        <td><strong><?= htmlspecialchars($log['reviewer_name'] ?? 'System') ?></strong></td>
                        <td><?= htmlspecialchars(getUserRoleLabel($log['reviewer_role'] ?? '—')) ?></td>
                        <td><span class="badge <?= $actionCls ?>"><?= htmlspecialchars(ucfirst($log['action'])) ?></span></td>
                        <td class="text-sm"><?= $log['acted_at'] ? date('M j, Y g:i A', strtotime($log['acted_at'])) : '—' ?></td>
                        <td class="text-sm"><?= !empty($log['notes']) ? nl2br(htmlspecialchars($log['notes'])) : '<span class="text-muted">—</span>' ?></td>
                      </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            </div>
          </div>

          <!-- Section 3: Centralized Activity Documentation -->
          <div class="card report-section">
            <div class="card-header"><h2>Centralized Activity Documentation</h2></div>
            <div class="card-body" style="padding:0;">
              <?php if (empty($activityDocs)): ?>
                <div class="text-muted text-sm" style="padding:16px 20px;">No attached documents recorded for this activity.</div>
              <?php else: ?>
                <div class="table-wrap" style="overflow-x:auto;">
                  <table class="kpi-table no-mobile-cards" style="margin-top:0;">
                    <thead>
                      <tr>
                        <th>Document Name</th>
                        <th>Type</th>
                        <th>Uploaded By</th>
                        <th>Upload Date</th>
                        <th class="no-print">Action</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($activityDocs as $doc): ?>
                      <tr>
                        <td><strong><?= htmlspecialchars($doc['file_name']) ?></strong></td>
                        <td><span class="badge badge-secondary"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $doc['doc_type'] ?? 'document'))) ?></span></td>
                        <td class="text-sm"><?= htmlspecialchars($doc['uploader_name'] ?? '—') ?></td>
                        <td class="text-sm"><?= $doc['uploaded_at'] ? date('M j, Y g:i A', strtotime($doc['uploaded_at'])) : '—' ?></td>
                        <td class="no-print">
                          <a href="<?= BASE_URL ?>/api/document-download.php?id=<?= (int)$doc['id'] ?>" class="btn btn-outline btn-sm" target="_blank" style="padding:3px 10px; font-size:0.75rem;">
                            📥 Download
                          </a>
                        </td>
                      </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            </div>
          </div>

          <!-- Section 4: Deterministic KPI Calculations -->
          <div class="card report-section">
            <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
              <h2>Deterministic KPI Calculations</h2>
              <?php if (!empty($kpiResults['attendance_method'])): ?>
                <span class="badge badge-info" style="font-size:0.75rem;">
                  Method: <?= $kpiResults['attendance_method'] === 'both' ? 'Both Paper & Survey' : ($kpiResults['attendance_method'] === 'survey_only' ? 'Survey Only' : 'Paper List Only') ?>
                </span>
              <?php endif; ?>
            </div>
            <?php if (!empty($kpiResults['deduplication_applied'])): ?>
              <div style="padding:10px 16px; background:var(--bg-subtle, #f0fdf4); border-bottom:1px solid #86efac; color:#166534; font-size:0.82rem; line-height:1.4;">
                <strong>ℹ️ Deduplication Applied:</strong> Both paper attendance and online survey responses were logged for this activity. Overlapping participants have been deduplicated to prevent double-counting.
              </div>
            <?php endif; ?>
            <div class="card-body" style="padding:0;">
              <div class="table-wrap" style="overflow-x:auto;">
                <table class="kpi-table no-mobile-cards" style="margin-top:0;">
                  <thead>
                    <tr>
                      <th style="width:20%;">KPI / Indicator</th>
                      <th style="width:14%;">Target Metric</th>
                      <th style="width:15%;">Evaluation Method</th>
                      <th style="width:8%;">Actual</th>
                      <th style="width:10%;">Achievement</th>
                      <th style="width:21%;">Calculation Details</th>
                      <th style="width:12%;">Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php if (empty($allKpiRows)): ?>
                    <tr>
                      <td colspan="7" style="text-align:center; padding:24px; color:var(--text-muted);">
                        No KPI calculation records available for this activity.
                      </td>
                    </tr>
                    <?php else: foreach ($allKpiRows as $k):
                        $cls = getKpiStatusClass($k['status'] ?? 'Insufficient Data');
                    ?>
                    <tr>
                      <td><strong><?= htmlspecialchars($k['indicator'] ?? $k['name'] ?? '') ?></strong></td>
                      <td><?= htmlspecialchars($k['target'] ?? '—') ?></td>
                      <td><small class="badge badge-secondary" style="font-size:0.75rem;"><?= htmlspecialchars($k['evaluation_method'] ?? '—') ?></small></td>
                      <td><?= htmlspecialchars($k['actual'] ?? '—') ?></td>
                      <td><strong><?= htmlspecialchars($k['achievement'] ?? '—') ?></strong></td>
                      <td><small style="color:var(--text-muted); line-height:1.4; display:block;"><?= htmlspecialchars($k['calculation_details'] ?? 'Standard calculation') ?></small></td>
                      <td><span class="badge <?= $cls ?>"><?= htmlspecialchars($k['status'] ?? '—') ?></span></td>
                    </tr>
                    <?php endforeach; endif; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>

          <!-- Section 4.5: AI-Powered Participant Feedback Summary (Paginated per Question) -->
          <div class="card report-section feedback-summary-card" id="ai-feedback-summary-card">
            <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
              <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                <h2 style="margin:0; display:flex; align-items:center; gap:8px;">
                  <span style="font-size:1.25rem;">🤖</span> AI-Powered Participant Feedback Summary
                </h2>
                <span class="badge" style="background:rgba(2, 132, 199, 0.12); color:#0284c7; font-weight:700; border:1px solid rgba(2, 132, 199, 0.25); font-size:0.75rem;">AI Synthesis • Advisory Only</span>
              </div>
              <?php if (!empty($questionSummaries)): ?>
                <div class="feedback-page-counter no-print" style="display:inline-flex; align-items:center; gap:6px;">
                  <span class="badge badge-secondary" id="feedbackSummaryIndicator" style="font-weight:700; font-size:0.8rem; padding:6px 12px; background:var(--bg-base); border:1px solid var(--border); color:var(--text-main);">
                    Question 1 of <?= count($questionSummaries) ?>
                  </span>
                </div>
              <?php endif; ?>
            </div>
            <div class="card-body" style="padding:20px;">
              <?php if (empty($questionSummaries)): ?>
                <div class="feedback-empty-state" style="text-align:center; padding:32px 16px; color:var(--text-muted);">
                  <div style="font-size:2rem; margin-bottom:8px;">📊</div>
                  <strong style="display:block; font-size:1rem; color:var(--text-main); margin-bottom:6px;">No Participant Evaluations Recorded</strong>
                  <p style="margin:0; font-size:0.88rem; max-width:520px; margin-inline:auto; line-height:1.5;">
                    There are no participant survey responses or ratings recorded for this activity yet. Once attendees submit evaluations via the feedback link or responses are imported, the AI will automatically summarize ratings and feedback per question.
                  </p>
                </div>
              <?php else: ?>
                <!-- Paginated Question Cards Carousel -->
                <div class="feedback-summary-carousel" id="feedbackSummaryCarousel">
                  <?php $qIdx = 0; foreach ($questionSummaries as $qKey => $qs): ?>
                    <div class="feedback-question-card <?= $qIdx === 0 ? 'active' : '' ?>" 
                         data-question-idx="<?= $qIdx ?>" 
                         style="<?= $qIdx === 0 ? '' : 'display:none;' ?>">
                      
                      <!-- Question Title & Index Header -->
                      <div class="feedback-question-header" style="margin-bottom:16px; padding-bottom:12px; border-bottom:1px solid var(--border);">
                        <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px; margin-bottom:6px;">
                          <span class="badge badge-primary" style="font-size:0.75rem; text-transform:uppercase; letter-spacing:0.5px; background:#0284c7; color:#fff; font-weight:700;">
                            Question <?= $qIdx + 1 ?> of <?= count($questionSummaries) ?>
                          </span>
                          <span style="font-size:0.82rem; color:var(--text-muted);">
                            👥 <strong><?= $qs['total_responses'] ?></strong> total evaluations analyzed
                          </span>
                        </div>
                        <h3 style="font-size:1.15rem; font-weight:800; color:var(--text-main); margin:4px 0 0; line-height:1.35;">
                          <?= htmlspecialchars($qs['question']) ?>
                        </h3>
                      </div>

                      <!-- Metrics Grid: Majority Consensus, Average Score, Overall Sentiment, Written Remarks -->
                      <div class="feedback-metrics-grid" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:12px; margin-bottom:18px;">
                        <!-- Majority Rating Card -->
                        <div class="feedback-metric-box" style="padding:14px; border-radius:10px;">
                          <div style="font-size:0.75rem; text-transform:uppercase; color:var(--text-muted); font-weight:700; margin-bottom:4px;">Majority Rating</div>
                          <div style="display:flex; align-items:baseline; gap:6px;">
                            <span style="font-size:1.35rem; font-weight:800; color:#16a34a;"><?= $qs['majority_rating'] ?> / 4</span>
                            <span style="font-size:0.85rem; font-weight:700; color:var(--text-muted);">(<?= $qs['majority_pct'] ?>%)</span>
                          </div>
                          <small style="display:block; margin-top:4px; font-size:0.78rem; color:var(--text-muted);"><?= htmlspecialchars($qs['majority_label']) ?></small>
                        </div>

                        <!-- Average Score Card -->
                        <div class="feedback-metric-box" style="padding:14px; border-radius:10px;">
                          <div style="font-size:0.75rem; text-transform:uppercase; color:var(--text-muted); font-weight:700; margin-bottom:4px;">Average Score</div>
                          <div style="display:flex; align-items:baseline; gap:6px;">
                            <span style="font-size:1.35rem; font-weight:800; color:#0284c7;">★ <?= number_format($qs['avg_rating'], 2) ?></span>
                            <span style="font-size:0.85rem; color:var(--text-muted);">/ 4.0</span>
                          </div>
                          <small style="display:block; margin-top:4px; font-size:0.78rem; color:var(--text-muted);"><?= $qs['positive_pct'] ?>% Favorable Satisfaction</small>
                        </div>

                        <!-- Overall Sentiment Card -->
                        <div class="feedback-metric-box" style="padding:14px; border-radius:10px;">
                          <div style="font-size:0.75rem; text-transform:uppercase; color:var(--text-muted); font-weight:700; margin-bottom:4px;">Overall Sentiment</div>
                          <div style="font-size:1.05rem; font-weight:800; color:<?= $qs['positive_pct'] >= 80 ? '#16a34a' : ($qs['positive_pct'] >= 60 ? '#0284c7' : '#d97706') ?>;">
                            <?= htmlspecialchars($qs['sentiment_badge']) ?>
                          </div>
                          <small style="display:block; margin-top:4px; font-size:0.78rem; color:var(--text-muted);">Ratings 3 & 4 Combined</small>
                        </div>

                        <!-- Written Feedback Count Card -->
                        <div class="feedback-metric-box" style="padding:14px; border-radius:10px;">
                          <div style="font-size:0.75rem; text-transform:uppercase; color:var(--text-muted); font-weight:700; margin-bottom:4px;">Written Feedback</div>
                          <div style="font-size:1.35rem; font-weight:800; color:var(--text-main);">
                            <?= count($qs['comments']) ?>
                          </div>
                          <small style="display:block; margin-top:4px; font-size:0.78rem; color:var(--text-muted);">Qualitative comments entered</small>
                        </div>
                      </div>

                      <!-- Rating Distribution Progress Bar -->
                      <div class="feedback-distribution-wrapper" style="margin-bottom:18px; padding:12px 14px; border-radius:10px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; font-size:0.8rem; font-weight:700; color:var(--text-muted);">
                          <span>Rating Distribution (1 to 4 Stars)</span>
                          <span><?= $qs['total_ratings'] ?> Total Ratings</span>
                        </div>
                        <div class="feedback-distribution-bar" style="display:flex; height:12px; border-radius:6px; overflow:hidden; background:rgba(0,0,0,0.06); margin-bottom:10px;">
                          <div style="width:<?= $qs['distribution'][4]['pct'] ?>%; background:#16a34a;" title="4 Stars: <?= $qs['distribution'][4]['count'] ?> (<?= $qs['distribution'][4]['pct'] ?>%)"></div>
                          <div style="width:<?= $qs['distribution'][3]['pct'] ?>%; background:#0284c7;" title="3 Stars: <?= $qs['distribution'][3]['count'] ?> (<?= $qs['distribution'][3]['pct'] ?>%)"></div>
                          <div style="width:<?= $qs['distribution'][2]['pct'] ?>%; background:#d97706;" title="2 Stars: <?= $qs['distribution'][2]['count'] ?> (<?= $qs['distribution'][2]['pct'] ?>%)"></div>
                          <div style="width:<?= $qs['distribution'][1]['pct'] ?>%; background:#dc2626;" title="1 Star: <?= $qs['distribution'][1]['count'] ?> (<?= $qs['distribution'][1]['pct'] ?>%)"></div>
                        </div>
                        <div class="feedback-distribution-legend" style="display:flex; flex-wrap:wrap; gap:12px; font-size:0.78rem; color:var(--text-muted);">
                          <span style="display:inline-flex; align-items:center; gap:5px;"><span style="display:inline-block; width:10px; height:10px; border-radius:2px; background:#16a34a;"></span> 4 Stars: <strong><?= $qs['distribution'][4]['count'] ?></strong> (<?= $qs['distribution'][4]['pct'] ?>%)</span>
                          <span style="display:inline-flex; align-items:center; gap:5px;"><span style="display:inline-block; width:10px; height:10px; border-radius:2px; background:#0284c7;"></span> 3 Stars: <strong><?= $qs['distribution'][3]['count'] ?></strong> (<?= $qs['distribution'][3]['pct'] ?>%)</span>
                          <span style="display:inline-flex; align-items:center; gap:5px;"><span style="display:inline-block; width:10px; height:10px; border-radius:2px; background:#d97706;"></span> 2 Stars: <strong><?= $qs['distribution'][2]['count'] ?></strong> (<?= $qs['distribution'][2]['pct'] ?>%)</span>
                          <span style="display:inline-flex; align-items:center; gap:5px;"><span style="display:inline-block; width:10px; height:10px; border-radius:2px; background:#dc2626;"></span> 1 Star: <strong><?= $qs['distribution'][1]['count'] ?></strong> (<?= $qs['distribution'][1]['pct'] ?>%)</span>
                        </div>
                      </div>

                      <!-- Three Key Pillars: Majority Sentiment, Recurring Themes, Rating Trends -->
                      <div class="feedback-summary-pillars">
                        <!-- Majority Sentiment -->
                        <div class="feedback-pillar-card">
                          <div class="pillar-title">
                            <span>🎯</span> Majority Sentiment
                          </div>
                          <div class="pillar-content">
                            <?= !empty($qs['majority_sentiment']) ? htmlspecialchars($qs['majority_sentiment']) : htmlspecialchars($qs['sentiment_badge'] . " — " . $qs['majority_pct'] . "% awarded " . $qs['majority_rating'] . "/4 (" . $qs['majority_label'] . ")") ?>
                          </div>
                        </div>

                        <!-- Recurring Themes -->
                        <div class="feedback-pillar-card">
                          <div class="pillar-title">
                            <span>🏷️</span> Recurring Themes
                          </div>
                          <div class="pillar-content">
                            <?php if (!empty($qs['recurring_themes'])): ?>
                              <div class="recurring-themes-wrap">
                                <?php foreach ($qs['recurring_themes'] as $theme): ?>
                                  <span class="recurring-theme-tag">
                                    <span>•</span> <?= htmlspecialchars($theme) ?>
                                  </span>
                                <?php endforeach; ?>
                              </div>
                            <?php else: ?>
                              <span style="font-size:0.8rem; font-weight:500; color:var(--text-muted); font-style:italic;">Consistent participant feedback recorded</span>
                            <?php endif; ?>
                          </div>
                        </div>

                        <!-- Rating Trends -->
                        <div class="feedback-pillar-card">
                          <div class="pillar-title">
                            <span>📈</span> Rating Trends
                          </div>
                          <div class="pillar-content">
                            <?= !empty($qs['rating_trends']) ? htmlspecialchars($qs['rating_trends']) : ($qs['avg_rating'] >= 3.0 ? "Solid rating benchmark (" . number_format($qs['avg_rating'], 2) . "/4.0) meeting quality expectations." : "Rating trend (" . number_format($qs['avg_rating'], 2) . "/4.0) suggests room for improvement.") ?>
                          </div>
                        </div>
                      </div>

                      <!-- AI Qualitative Summary Callout -->
                      <div class="feedback-ai-summary-callout" style="padding:16px; border-radius:10px; background:linear-gradient(135deg, rgba(2, 132, 199, 0.08) 0%, rgba(124, 58, 237, 0.05) 100%); border-left:4px solid #0284c7; margin-bottom:16px;">
                        <div style="display:flex; align-items:center; gap:8px; margin-bottom:8px;">
                          <span style="font-size:1.15rem;">✨</span>
                          <strong style="font-size:0.92rem; color:var(--text-main);">AI Synthesis & Qualitative Interpretation:</strong>
                        </div>
                        <p style="margin:0 0 12px; font-size:0.9rem; line-height:1.6; color:var(--text-main);">
                          <?= htmlspecialchars($qs['ai_synthesis']) ?>
                        </p>
                        
                        <?php if (!empty($qs['key_highlights'])): ?>
                          <div style="margin-top:10px; padding-top:10px; border-top:1px dashed rgba(2, 132, 199, 0.2);">
                            <strong style="display:block; font-size:0.8rem; text-transform:uppercase; color:#0284c7; letter-spacing:0.5px; margin-bottom:6px;">Key Findings & Highlights:</strong>
                            <ul style="margin:0; padding-left:18px; font-size:0.84rem; line-height:1.5; color:var(--text-main);">
                              <?php foreach ($qs['key_highlights'] as $kh): ?>
                                <li style="margin-bottom:3px;"><?= htmlspecialchars($kh) ?></li>
                              <?php endforeach; ?>
                            </ul>
                          </div>
                        <?php endif; ?>
                      </div>

                      <!-- Collapsible Written Comments Preview Drawer -->
                      <?php if (!empty($qs['comments'])): ?>
                        <div class="feedback-comments-drawer no-print" style="margin-top:14px;">
                          <button type="button" 
                                  class="btn btn-outline btn-sm toggle-feedback-comments-btn" 
                                  data-target="comments-drawer-<?= $qIdx ?>"
                                  style="font-size:0.8rem; display:inline-flex; align-items:center; gap:6px; padding:6px 14px;">
                            <span>💬 View <?= count($qs['comments']) ?> Participant Comments for this Question</span>
                            <span class="drawer-arrow">▾</span>
                          </button>
                          <div id="comments-drawer-<?= $qIdx ?>" class="feedback-comments-list" style="display:none; margin-top:10px; padding:12px; border-radius:8px; max-height:260px; overflow-y:auto;">
                            <?php foreach ($qs['comments'] as $cIdx => $cmt): ?>
                              <div class="drawer-comment-item" style="padding:8px 10px; border-bottom:1px solid var(--border); font-size:0.83rem; line-height:1.45; <?= $cIdx === count($qs['comments']) - 1 ? 'border-bottom:none;' : '' ?>">
                                <div style="display:flex; justify-content:space-between; margin-bottom:3px; font-size:0.75rem; color:var(--text-muted);">
                                  <strong><?= htmlspecialchars($cmt['evaluator']) ?></strong>
                                  <?php if ($cmt['rating']): ?>
                                    <span class="badge badge-info" style="font-size:0.7rem;"><?= $cmt['rating'] ?> / 4</span>
                                  <?php endif; ?>
                                </div>
                                <div style="font-style:italic; color:var(--text-main);">"<?= htmlspecialchars($cmt['comment']) ?>"</div>
                              </div>
                            <?php endforeach; ?>
                          </div>
                        </div>
                      <?php endif; ?>

                    </div>
                  <?php $qIdx++; endforeach; ?>
                </div>

                <!-- Pagination Controls Toolbar -->
                <?php if (count($questionSummaries) > 1): ?>
                <div class="feedback-pagination-toolbar no-print" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-top:20px; padding-top:16px; border-top:1px solid var(--border);">
                  <button type="button" 
                          id="feedbackPrevBtn" 
                          class="btn btn-outline btn-sm feedback-nav-btn" 
                          style="display:inline-flex; align-items:center; gap:6px; min-width:110px; min-height:40px; font-weight:700;" 
                          disabled>
                    <span>‹ Previous</span>
                  </button>

                  <!-- Page Number Indicator Pills -->
                  <div class="feedback-page-pills" id="feedbackPagePills" style="display:inline-flex; align-items:center; gap:6px; flex-wrap:wrap;">
                    <?php for ($i = 0; $i < count($questionSummaries); $i++): ?>
                      <button type="button" 
                              class="feedback-pill-btn <?= $i === 0 ? 'active' : '' ?>" 
                              data-goto="<?= $i ?>"
                              style="width:34px; height:34px; border-radius:8px; border:1px solid var(--border); background:<?= $i === 0 ? '#0284c7' : 'var(--bg-base)' ?>; color:<?= $i === 0 ? '#fff' : 'var(--text-main)' ?>; font-weight:700; font-size:0.82rem; cursor:pointer; transition:all 0.15s ease;"
                              title="Go to Question <?= $i + 1 ?>">
                        <?= $i + 1 ?>
                      </button>
                    <?php endfor; ?>
                  </div>

                  <button type="button" 
                          id="feedbackNextBtn" 
                          class="btn btn-outline btn-sm feedback-nav-btn" 
                          style="display:inline-flex; align-items:center; gap:6px; min-width:110px; min-height:40px; font-weight:700;">
                    <span>Next ›</span>
                  </button>
                </div>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          </div>

          <!-- Section 5: Participant Feedback Comments -->
          <div class="card report-section" id="participantFeedbackCommentsSection">
            <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
              <h2 style="margin:0;">Participant Feedback Comments</h2>
              <?php if (!empty($participantComments)): ?>
                <span class="badge badge-secondary no-print" id="commentsTableCountBadge" style="font-size:0.8rem; padding:5px 12px; font-weight:700;">
                  Total: <?= count($participantComments) ?> Comments
                </span>
              <?php endif; ?>
            </div>
            <div class="card-body" style="padding:0;">
              <?php if (empty($participantComments)): ?>
                <div class="text-muted text-sm" style="padding:16px 20px;">No participant written comments recorded for this activity.</div>
              <?php else: ?>
                <div class="table-wrap" style="overflow-x:auto;">
                  <table class="kpi-table no-mobile-cards" id="participantCommentsTable" style="margin-top:0;">
                    <thead>
                      <tr>
                        <th style="width:40px;">#</th>
                        <th style="width:20%;">Criteria / Question</th>
                        <th style="width:10%;">Rating</th>
                        <th>Comment</th>
                        <th style="width:15%;">Evaluator</th>
                        <th style="width:13%;">Date</th>
                      </tr>
                    </thead>
                    <tbody id="participantCommentsTbody">
                      <?php foreach ($participantComments as $idx => $pc): ?>
                      <tr class="comment-row" data-comment-idx="<?= $idx ?>">
                        <td class="text-muted"><?= $idx + 1 ?></td>
                        <td><strong><?= htmlspecialchars($pc['criteria'] ?? 'General') ?></strong></td>
                        <td>
                          <?php if ($pc['rating'] !== null): ?>
                            <span class="badge badge-info"><?= htmlspecialchars($pc['rating']) ?> / 4</span>
                          <?php else: ?>
                            <span class="text-muted">—</span>
                          <?php endif; ?>
                        </td>
                        <td style="line-height:1.5; font-style:italic;">
                          "<?= htmlspecialchars($pc['comments']) ?>"
                        </td>
                        <td class="text-sm text-muted"><?= htmlspecialchars($pc['evaluator_name'] ?? 'Anonymous') ?></td>
                        <td class="text-sm text-muted"><?= $pc['evaluated_at'] ? date('M j, Y', strtotime($pc['evaluated_at'])) : '—' ?></td>
                      </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>

                <!-- Table Pagination Toolbar (10 entries per page) -->
                <?php if (count($participantComments) > 10): ?>
                <div class="comments-pagination-toolbar no-print" id="commentsPaginationToolbar" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; padding:14px 20px; border-top:1px solid var(--border); background:var(--bg-base);">
                  <div class="comments-pagination-info" id="commentsPaginationInfo" style="font-size:0.83rem; color:var(--text-muted); font-weight:600;">
                    Showing <span id="commentsRangeStart">1</span>–<span id="commentsRangeEnd"><?= min(10, count($participantComments)) ?></span> of <?= count($participantComments) ?> comments
                  </div>
                  <div class="comments-pagination-controls" style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <button type="button" id="commentsPrevBtn" class="btn btn-outline btn-sm" style="display:inline-flex; align-items:center; gap:6px; min-width:90px; min-height:36px; font-weight:700;" disabled>
                      <span>‹ Previous</span>
                    </button>
                    <div id="commentsPagePills" class="comments-page-pills" style="display:inline-flex; align-items:center; gap:5px; flex-wrap:wrap;">
                      <!-- Generated dynamically via JS -->
                    </div>
                    <button type="button" id="commentsNextBtn" class="btn btn-outline btn-sm" style="display:inline-flex; align-items:center; gap:6px; min-width:90px; min-height:36px; font-weight:700;">
                      <span>Next ›</span>
                    </button>
                  </div>
                </div>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          </div>

          <!-- Section 6: AI-Generated Insight — Advisory Only (Quantitative Interpretation) -->
          <div class="card report-section">
            <div class="card-header"><h2>AI Numerical KPI Interpretation — Advisory Only</h2></div>
            <div class="card-body">
              <?php if ($aiInsights): ?>
                <div style="margin-bottom:14px; padding-bottom:14px; border-bottom:1px solid var(--border);">
                  <strong style="display:block; margin-bottom:4px; font-size:0.9rem;">Overall Analysis Summary:</strong>
                  <p style="color:var(--text-muted); margin:0; line-height:1.5; font-size:0.88rem;"><?= htmlspecialchars($aiInsights['overall_insight']) ?></p>
                </div>
                <div class="feedback-strengths-grid" style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:14px;">
                  <div>
                    <strong style="display:block; margin-bottom:4px; font-size:0.85rem; color:#16A34A;">✓ Strengths</strong>
                    <ul style="font-size:0.82rem; color:var(--text-muted); padding-left:16px; margin:0; line-height:1.4;">
                      <?php foreach ($aiInsights['strengths'] as $s): ?>
                        <li><?= htmlspecialchars($s) ?></li>
                      <?php endforeach; ?>
                    </ul>
                  </div>
                  <div>
                    <strong style="display:block; margin-bottom:4px; font-size:0.85rem; color:#D97706;">⚠ Areas of Attention</strong>
                    <ul style="font-size:0.82rem; color:var(--text-muted); padding-left:16px; margin:0; line-height:1.4;">
                      <?php foreach ($aiInsights['areas_of_attention'] as $a): ?>
                        <li><?= htmlspecialchars($a) ?></li>
                      <?php endforeach; ?>
                    </ul>
                  </div>
                </div>
                <div style="margin-bottom:14px;">
                  <strong style="display:block; margin-bottom:4px; font-size:0.85rem;">• Key Findings</strong>
                  <ul style="font-size:0.82rem; color:var(--text-muted); padding-left:16px; margin:0; line-height:1.4;">
                    <?php foreach ($aiInsights['key_findings'] as $f): ?>
                      <li><?= htmlspecialchars($f) ?></li>
                    <?php endforeach; ?>
                  </ul>
                </div>
                <div>
                  <strong style="display:block; margin-bottom:4px; font-size:0.85rem; color:var(--accent);">💡 Recommendations</strong>
                  <ul style="font-size:0.82rem; color:var(--text-muted); padding-left:16px; margin:0; line-height:1.4;">
                    <?php foreach ($aiInsights['recommendations'] as $r): ?>
                      <li><?= htmlspecialchars($r) ?></li>
                    <?php endforeach; ?>
                  </ul>
                </div>
              <?php else: ?>
                <div class="text-muted text-sm" style="text-align:center; padding:10px;">
                  No AI interpretation has been generated for this activity yet. The report contains numerical KPI values only.
                </div>
              <?php endif; ?>
            </div>
          </div>


          <div style="font-size:0.75rem; color:var(--text-muted); text-align:center; margin-top:30px; font-style:italic;">
            AI-generated insights are advisory only and should be reviewed by authorized administrators before making decisions.
          </div>
        </div>
      </div>
      <?php
      $activityReportPdfData = [
          'title' => 'Academic Activity KPI Report',
          'system_name' => 'STI Activity & Resource Management System (STI-ARMES)',
          'institution' => 'STI College Marikina · Academic Affairs',
          'activity_id' => (string)$activityId,
          'activity_title' => $activity['title'],
          'faculty_name' => $activity['faculty_name'],
          'event_date' => $activity['event_date'] ? date('F j, Y', strtotime($activity['event_date'])) : '—',
          'venue' => $activity['venue'] ?? '—',
          'status' => ucfirst($activity['status']),
          'overall_performance' => $kpiResults['overall_performance'] !== null ? $kpiResults['overall_performance'] . '%' : '—',
          'overall_status' => $kpiResults['overall_status'] ?? '—',
          'generated_at' => date('F j, Y g:i A'),
          'preparer_name' => $user['name'],
          'preparer_role' => getUserRoleLabel($user['role']),
          'tasks_total' => (string)($reportTasksTotal ?? 0),
          'tasks_completed' => (string)($reportTasksCompleted ?? 0),
          'tasks_in_progress' => (string)($reportTasksInProgress ?? 0),
          'tasks_not_started' => (string)($reportTasksNotStarted ?? 0),
          'tasks_delayed' => (string)($reportTasksDelayed ?? 0),
          'tasks_rate' => (string)($reportTasksRate ?? '0%'),
          'kpis' => array_values(array_map(function($k) {
              return [
                  'name' => $k['indicator'] ?? $k['name'] ?? '',
                  'target' => (string)($k['target'] ?? '—'),
                  'method' => (string)($k['evaluation_method'] ?? '—'),
                  'actual' => (string)($k['actual'] ?? '—'),
                  'achievement' => (string)($k['achievement'] ?? ($k['rating'] ?? '—')),
                  'details' => (string)($k['calculation_details'] ?? ''),
                  'status' => $k['status'] ?? '—'
              ];
          }, $allKpiRows ?? [])),
          'approval_logs' => array_values(array_map(function($l) {
              return [
                  'action' => ucfirst(str_replace('_', ' ', $l['action'] ?? '')),
                  'reviewer' => ($l['reviewer_name'] ?? 'System') . ' (' . getUserRoleLabel($l['reviewer_role'] ?? '') . ')',
                  'acted_at' => $l['acted_at'] ? date('M j, Y g:i A', strtotime($l['acted_at'])) : '—',
                  'comments' => $l['notes'] ?? $l['comments'] ?? '—'
              ];
          }, $approvalLogs ?? [])),
          'documents' => array_values(array_map(function($d) {
              return [
                  'type' => ucfirst(str_replace('_', ' ', $d['doc_type'] ?? '')),
                  'filename' => $d['file_name'] ?? '—',
                  'uploader' => $d['uploader_name'] ?? '—',
                  'uploaded_at' => $d['uploaded_at'] ? date('M j, Y g:i A', strtotime($d['uploaded_at'])) : '—'
              ];
          }, $activityDocs ?? []))
      ];
      ?>
      <script>
      const ACT_REPORT_PDF_DATA = <?= json_encode($activityReportPdfData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

      function exportReportToPdf() {
        if (typeof window.jspdf === 'undefined' || !window.jspdf.jsPDF) {
          alert('PDF export library is still loading or unavailable. Please check your internet connection and try again.');
          return;
        }

        const { jsPDF } = window.jspdf;
        const doc = new jsPDF({
          orientation: 'portrait',
          unit: 'mm',
          format: 'a4'
        });

        const pageWidth = 210;
        const pageHeight = 297;
        const marginX = 14;
        const contentWidth = pageWidth - (marginX * 2); // 182mm
        let currentY = 16;

        function ensureSpace(neededHeight) {
          if (currentY + neededHeight > pageHeight - 16) {
            doc.addPage();
            currentY = 16;
          }
        }

        function addSectionHeading(title) {
          ensureSpace(12);
          currentY += 2;
          doc.setFillColor(241, 245, 249);
          doc.rect(marginX, currentY - 4, contentWidth, 7, 'F');
          doc.setFont('helvetica', 'bold');
          doc.setFontSize(9.5);
          doc.setTextColor(15, 46, 94);
          doc.text(title, marginX + 3, currentY + 1.2);
          currentY += 7;
          doc.setTextColor(30, 41, 59);
          doc.setFont('helvetica', 'normal');
        }

        // Header accent
        doc.setFillColor(15, 46, 94);
        doc.rect(marginX, currentY - 2, contentWidth, 2.5, 'F');
        currentY += 4.5;

        doc.setFont('helvetica', 'bold');
        doc.setFontSize(8);
        doc.setTextColor(15, 46, 94);
        doc.text(ACT_REPORT_PDF_DATA.institution.toUpperCase(), marginX, currentY);
        currentY += 5;

        doc.setFont('helvetica', 'bold');
        doc.setFontSize(14);
        doc.setTextColor(15, 23, 42);
        doc.text(ACT_REPORT_PDF_DATA.title, marginX, currentY);
        currentY += 5;

        doc.setFont('helvetica', 'normal');
        doc.setFontSize(8);
        doc.setTextColor(71, 85, 105);
        doc.text('Activity #' + ACT_REPORT_PDF_DATA.activity_id + '   |   Generated: ' + ACT_REPORT_PDF_DATA.generated_at + '   |   Preparer: ' + ACT_REPORT_PDF_DATA.preparer_name, marginX, currentY);
        currentY += 3;

        doc.setDrawColor(226, 232, 240);
        doc.setLineWidth(0.4);
        doc.line(marginX, currentY, pageWidth - marginX, currentY);
        currentY += 4;

        // Activity Overview Grid
        addSectionHeading('Activity Information');
        doc.autoTable({
          startY: currentY,
          margin: { left: marginX, right: marginX },
          tableWidth: contentWidth,
          theme: 'grid',
          styles: { font: 'helvetica', fontSize: 8, cellPadding: 2.2 },
          body: [
            [
              { content: 'Activity Title:', styles: { fontStyle: 'bold', textColor: [71, 85, 105], cellWidth: 32 } },
              { content: ACT_REPORT_PDF_DATA.activity_title, styles: { cellWidth: 59 } },
              { content: 'Faculty In-Charge:', styles: { fontStyle: 'bold', textColor: [71, 85, 105], cellWidth: 32 } },
              { content: ACT_REPORT_PDF_DATA.faculty_name, styles: { cellWidth: 59 } }
            ],
            [
              { content: 'Event Date:', styles: { fontStyle: 'bold', textColor: [71, 85, 105] } },
              { content: ACT_REPORT_PDF_DATA.event_date },
              { content: 'Venue:', styles: { fontStyle: 'bold', textColor: [71, 85, 105] } },
              { content: ACT_REPORT_PDF_DATA.venue }
            ],
            [
              { content: 'Status:', styles: { fontStyle: 'bold', textColor: [71, 85, 105] } },
              { content: ACT_REPORT_PDF_DATA.status },
              { content: 'Overall Score:', styles: { fontStyle: 'bold', textColor: [71, 85, 105] } },
              { content: ACT_REPORT_PDF_DATA.overall_performance + ' (' + ACT_REPORT_PDF_DATA.overall_status + ')' }
            ]
          ]
        });
        currentY = doc.lastAutoTable.finalY + 4;

        // Task & Performance Summary
        addSectionHeading('Task & Performance Summary');
        doc.autoTable({
          startY: currentY,
          margin: { left: marginX, right: marginX },
          tableWidth: contentWidth,
          theme: 'grid',
          styles: { font: 'helvetica', fontSize: 8, cellPadding: 2.5, halign: 'center' },
          headStyles: { fillColor: [248, 250, 252], textColor: [100, 116, 139], fontStyle: 'bold', fontSize: 7 },
          head: [['TOTAL TASKS', 'COMPLETED', 'IN PROGRESS', 'NOT STARTED', 'DELAYED', 'COMPLETION %']],
          body: [[
            { content: ACT_REPORT_PDF_DATA.tasks_total, styles: { fontStyle: 'bold', fontSize: 10, textColor: [15, 46, 94] } },
            { content: ACT_REPORT_PDF_DATA.tasks_completed, styles: { fontStyle: 'bold', fontSize: 10, textColor: [16, 185, 129] } },
            { content: ACT_REPORT_PDF_DATA.tasks_in_progress, styles: { fontStyle: 'bold', fontSize: 10, textColor: [2, 132, 199] } },
            { content: ACT_REPORT_PDF_DATA.tasks_not_started, styles: { fontStyle: 'bold', fontSize: 10, textColor: [100, 116, 139] } },
            { content: ACT_REPORT_PDF_DATA.tasks_delayed, styles: { fontStyle: 'bold', fontSize: 10, textColor: [239, 68, 68] } },
            { content: ACT_REPORT_PDF_DATA.tasks_rate, styles: { fontStyle: 'bold', fontSize: 10, textColor: [15, 46, 94] } }
          ]]
        });
        currentY = doc.lastAutoTable.finalY + 4;

        // KPI Breakdown Table
        if (ACT_REPORT_PDF_DATA.kpis && ACT_REPORT_PDF_DATA.kpis.length > 0) {
          addSectionHeading('Key Performance Indicators (KPIs)');
          const kpiRows = ACT_REPORT_PDF_DATA.kpis.map(function(k) {
            return [k.name, k.target, k.method, k.actual, k.achievement, k.status];
          });
          doc.autoTable({
            startY: currentY,
            margin: { left: marginX, right: marginX },
            tableWidth: contentWidth,
            theme: 'grid',
            styles: { font: 'helvetica', fontSize: 7, cellPadding: 2 },
            headStyles: { fillColor: [15, 46, 94], textColor: [255, 255, 255], fontStyle: 'bold' },
            head: [['KPI Criteria / Indicator', 'Target', 'Method', 'Actual', 'Achievement', 'Status']],
            body: kpiRows
          });
          currentY = doc.lastAutoTable.finalY + 4;
        }

        // Approval History
        if (ACT_REPORT_PDF_DATA.approval_logs && ACT_REPORT_PDF_DATA.approval_logs.length > 0) {
          addSectionHeading('Approval & Endorsement History');
          const logRows = ACT_REPORT_PDF_DATA.approval_logs.map(function(l) {
            return [l.action, l.reviewer, l.acted_at, l.comments];
          });
          doc.autoTable({
            startY: currentY,
            margin: { left: marginX, right: marginX },
            tableWidth: contentWidth,
            theme: 'grid',
            styles: { font: 'helvetica', fontSize: 7.5, cellPadding: 2 },
            headStyles: { fillColor: [15, 46, 94], textColor: [255, 255, 255], fontStyle: 'bold' },
            head: [['Action', 'Reviewer', 'Date & Time', 'Comments']],
            body: logRows
          });
          currentY = doc.lastAutoTable.finalY + 4;
        }

        // Footers
        const totalPages = doc.internal.getNumberOfPages();
        for (let p = 1; p <= totalPages; p++) {
          doc.setPage(p);
          doc.setFont('helvetica', 'normal');
          doc.setFontSize(7.5);
          doc.setTextColor(148, 163, 184);
          doc.setDrawColor(226, 232, 240);
          doc.setLineWidth(0.3);
          doc.line(marginX, pageHeight - 10, pageWidth - marginX, pageHeight - 10);
          doc.text('STI Activity & Resource Management System (STI-ARMES) · Activity Report', marginX, pageHeight - 6);
          doc.text('Page ' + p + ' of ' + totalPages + '   ·   Generated ' + ACT_REPORT_PDF_DATA.generated_at, pageWidth - marginX, pageHeight - 6, { align: 'right' });
        }

        let safeTitle = (ACT_REPORT_PDF_DATA.activity_title || 'Activity')
          .replace(/[^a-zA-Z0-9]/g, '_')
          .substring(0, 40);
        let filename = 'KPI_Report_' + ACT_REPORT_PDF_DATA.activity_id + '_' + safeTitle + '.pdf';
        filename = filename.replace(/_+/g, '_');
        doc.save(filename);
      }

      // AI Participant Feedback Summary Carousel & Drawer
      (function() {
        function initFeedbackSummaryCarousel() {
          const cards = document.querySelectorAll('.feedback-question-card');
          if (!cards || cards.length === 0) return;

          let currentIndex = 0;
          const total = cards.length;
          const prevBtn = document.getElementById('feedbackPrevBtn');
          const nextBtn = document.getElementById('feedbackNextBtn');
          const indicator = document.getElementById('feedbackSummaryIndicator');
          const pills = document.querySelectorAll('.feedback-pill-btn');

          function updateView(newIdx) {
            if (newIdx < 0 || newIdx >= total) return;
            currentIndex = newIdx;

            cards.forEach((card, idx) => {
              if (idx === currentIndex) {
                card.style.display = 'block';
                card.classList.add('active');
              } else {
                card.style.display = 'none';
                card.classList.remove('active');
              }
            });

            if (indicator) {
              indicator.textContent = 'Question ' + (currentIndex + 1) + ' of ' + total;
            }

            if (prevBtn) {
              prevBtn.disabled = (currentIndex === 0);
            }
            if (nextBtn) {
              nextBtn.disabled = (currentIndex === total - 1);
            }

            pills.forEach((pill, idx) => {
              if (idx === currentIndex) {
                pill.classList.add('active');
                pill.style.background = '#0284c7';
                pill.style.color = '#ffffff';
                pill.style.borderColor = '#0284c7';
              } else {
                pill.classList.remove('active');
                pill.style.background = 'var(--bg-base)';
                pill.style.color = 'var(--text-main)';
                pill.style.borderColor = 'var(--border)';
              }
            });
          }

          if (prevBtn) {
            prevBtn.addEventListener('click', function(e) {
              e.preventDefault();
              updateView(currentIndex - 1);
            });
          }

          if (nextBtn) {
            nextBtn.addEventListener('click', function(e) {
              e.preventDefault();
              updateView(currentIndex + 1);
            });
          }

          pills.forEach(pill => {
            pill.addEventListener('click', function(e) {
              e.preventDefault();
              const targetIdx = parseInt(this.getAttribute('data-goto'), 10);
              if (!isNaN(targetIdx)) {
                updateView(targetIdx);
              }
            });
          });

          // Collapsible comment drawer toggle
          document.querySelectorAll('.toggle-feedback-comments-btn').forEach(btn => {
            btn.addEventListener('click', function(e) {
              e.preventDefault();
              const targetId = this.getAttribute('data-target');
              const drawer = document.getElementById(targetId);
              const arrow = this.querySelector('.drawer-arrow');
              if (drawer) {
                if (drawer.style.display === 'none' || drawer.style.display === '') {
                  drawer.style.display = 'block';
                  if (arrow) arrow.textContent = '▴';
                } else {
                  drawer.style.display = 'none';
                  if (arrow) arrow.textContent = '▾';
                }
              }
            });
          });
        }

        function initParticipantCommentsPagination() {
          const table = document.getElementById('participantCommentsTable');
          if (!table) return;
          const rows = table.querySelectorAll('tbody tr.comment-row');
          if (!rows || rows.length === 0) return;

          const pageSize = 10;
          const totalRows = rows.length;
          const totalPages = Math.ceil(totalRows / pageSize);

          const toolbar = document.getElementById('commentsPaginationToolbar');
          const prevBtn = document.getElementById('commentsPrevBtn');
          const nextBtn = document.getElementById('commentsNextBtn');
          const pillsContainer = document.getElementById('commentsPagePills');
          const rangeStart = document.getElementById('commentsRangeStart');
          const rangeEnd = document.getElementById('commentsRangeEnd');

          if (totalPages <= 1) {
            if (toolbar) toolbar.style.display = 'none';
            return;
          }

          let currentPage = 1;

          function renderPagePills() {
            if (!pillsContainer) return;
            pillsContainer.innerHTML = '';

            const maxVisiblePills = 7;
            let pages = [];

            if (totalPages <= maxVisiblePills) {
              for (let p = 1; p <= totalPages; p++) pages.push(p);
            } else {
              if (currentPage <= 4) {
                pages = [1, 2, 3, 4, 5, '...', totalPages];
              } else if (currentPage >= totalPages - 3) {
                pages = [1, '...', totalPages - 4, totalPages - 3, totalPages - 2, totalPages - 1, totalPages];
              } else {
                pages = [1, '...', currentPage - 1, currentPage, currentPage + 1, '...', totalPages];
              }
            }

            pages.forEach(p => {
              if (p === '...') {
                const el = document.createElement('span');
                el.className = 'table-pill-ellipsis';
                el.textContent = '…';
                pillsContainer.appendChild(el);
              } else {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'table-pill-btn' + (p === currentPage ? ' active' : '');
                btn.textContent = p;
                btn.title = 'Go to Page ' + p;
                btn.setAttribute('data-page', p);
                btn.addEventListener('click', function(e) {
                  e.preventDefault();
                  goToPage(p, true);
                });
                pillsContainer.appendChild(btn);
              }
            });
          }

          function goToPage(page, scrollOnMobile = false) {
            if (page < 1 || page > totalPages) return;
            currentPage = page;

            const startIdx = (currentPage - 1) * pageSize;
            const endIdx = Math.min(startIdx + pageSize, totalRows);

            rows.forEach((row, idx) => {
              if (idx >= startIdx && idx < endIdx) {
                row.style.display = '';
              } else {
                row.style.display = 'none';
              }
            });

            if (rangeStart) rangeStart.textContent = (startIdx + 1);
            if (rangeEnd) rangeEnd.textContent = endIdx;

            if (prevBtn) prevBtn.disabled = (currentPage === 1);
            if (nextBtn) nextBtn.disabled = (currentPage === totalPages);

            renderPagePills();

            if (scrollOnMobile) {
              const section = document.getElementById('participantFeedbackCommentsSection');
              if (section && window.innerWidth <= 768) {
                const rect = section.getBoundingClientRect();
                if (rect.top < 0) {
                  section.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
              }
            }
          }

          if (prevBtn) {
            prevBtn.addEventListener('click', function(e) {
              e.preventDefault();
              goToPage(currentPage - 1, true);
            });
          }

          if (nextBtn) {
            nextBtn.addEventListener('click', function(e) {
              e.preventDefault();
              goToPage(currentPage + 1, true);
            });
          }

          goToPage(1, false);
        }

        function initCommentsDrawerPagination() {
          document.querySelectorAll('.feedback-comments-list').forEach(drawer => {
            const items = drawer.querySelectorAll('.drawer-comment-item');
            if (!items || items.length <= 10) return;

            const pageSize = 10;
            const totalItems = items.length;
            const totalPages = Math.ceil(totalItems / pageSize);
            let currentPage = 1;

            let toolbar = drawer.querySelector('.drawer-pagination-toolbar');
            if (!toolbar) {
              toolbar = document.createElement('div');
              toolbar.className = 'drawer-pagination-toolbar no-print';
              toolbar.style.cssText = 'display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-top:10px; padding-top:10px; border-top:1px solid var(--border); font-size:0.78rem;';
              
              const infoSpan = document.createElement('span');
              infoSpan.className = 'drawer-pagination-info text-muted';
              
              const btnWrap = document.createElement('div');
              btnWrap.style.cssText = 'display:flex; align-items:center; gap:6px;';
              
              const prev = document.createElement('button');
              prev.type = 'button';
              prev.className = 'btn btn-outline btn-sm';
              prev.style.cssText = 'padding:2px 8px; font-size:0.75rem;';
              prev.textContent = '‹ Prev';
              
              const pageIndicator = document.createElement('span');
              pageIndicator.style.cssText = 'font-weight:700; color:var(--text-main); padding:0 4px;';
              
              const next = document.createElement('button');
              next.type = 'button';
              next.className = 'btn btn-outline btn-sm';
              next.style.cssText = 'padding:2px 8px; font-size:0.75rem;';
              next.textContent = 'Next ›';

              btnWrap.appendChild(prev);
              btnWrap.appendChild(pageIndicator);
              btnWrap.appendChild(next);

              toolbar.appendChild(infoSpan);
              toolbar.appendChild(btnWrap);
              drawer.appendChild(toolbar);

              function updateDrawerPage(p) {
                if (p < 1 || p > totalPages) return;
                currentPage = p;
                const start = (currentPage - 1) * pageSize;
                const end = Math.min(start + pageSize, totalItems);

                items.forEach((it, idx) => {
                  it.style.display = (idx >= start && idx < end) ? '' : 'none';
                });

                infoSpan.textContent = `Showing ${start + 1}–${end} of ${totalItems}`;
                pageIndicator.textContent = `${currentPage} / ${totalPages}`;
                prev.disabled = (currentPage === 1);
                next.disabled = (currentPage === totalPages);
              }

              prev.addEventListener('click', (e) => {
                e.preventDefault();
                updateDrawerPage(currentPage - 1);
              });
              next.addEventListener('click', (e) => {
                e.preventDefault();
                updateDrawerPage(currentPage + 1);
              });

              updateDrawerPage(1);
            }
          });
        }

        function initAllPagination() {
          initFeedbackSummaryCarousel();
          initParticipantCommentsPagination();
          initCommentsDrawerPagination();
        }

        if (document.readyState === 'loading') {
          document.addEventListener('DOMContentLoaded', initAllPagination);
        } else {
          initAllPagination();
        }
      })();
      </script>
    </body>
    </html>
    <?php
    exit;
}

// Mode B: Aggregate Performance Report (Dean, Admin1, Admin2, and Program Head)
if ($user['role'] === 'faculty') {
    renderAccessDenied("Faculty cannot view the institutional aggregate report. Please visit the Faculty Report Generator.");
}

// Filters: Restrict Year filter strictly to 2026 for all roles
if (isset($_GET['year']) && (int)$_GET['year'] !== 2026) {
    $_GET['year'] = 2026;
}
$filterYear   = 2026;
$filterStatus = sanitize($_GET['status'] ?? '');
$filterSource = sanitize($_GET['source'] ?? '');
$filterDept   = sanitize($_GET['department'] ?? 'all');

// Program Head authorization: Force department filter strictly to their own assigned department
// Reject or override any URL tampering
if ($user['role'] === 'program_head') {
    $filterDept = trim($user['dept'] ?? '');
    if (empty($filterDept)) {
        $uStmt = $db->prepare("SELECT department FROM users WHERE id = ? LIMIT 1");
        $uStmt->execute([$user['id']]);
        $filterDept = (string)$uStmt->fetchColumn();
    }
}

// Student Organization Head authorization: Force source filter strictly to student_org
if ($user['role'] === 'admin1') {
    $filterSource = 'student_org';
}

// Academic oversight covers all officially submitted proposals across the institution (excludes private drafts)
$where = "a.status != 'draft'" . (function_exists('getSyntheticActivityExclusionSql') ? getSyntheticActivityExclusionSql('a') : '');
$params = [];
$where .= " AND YEAR(a.event_date)=?";
$params[] = $filterYear;
if ($filterStatus && $filterStatus !== 'all') { $where .= " AND a.status=?";             $params[] = $filterStatus; }
if ($filterSource && $filterSource !== 'all') { $where .= " AND a.source=?";             $params[] = $filterSource; }

// Department filter logic
if ($filterDept && $filterDept !== 'all') {
    $normDeptFilter = normalizeDepartmentName($filterDept);
    if ($normDeptFilter === 'IT') {
        $where .= " AND (u.department = 'IT Department' OR u.department LIKE '%IT%' OR u.department LIKE '%Information Technology%')";
    } elseif ($normDeptFilter === 'THM') {
        $where .= " AND (u.department = 'THM Department' OR u.department LIKE '%THM%' OR u.department LIKE '%Hospitality%' OR u.department LIKE '%Tourism%')";
    } elseif ($normDeptFilter === 'GE') {
        $where .= " AND (u.department = 'G.E. Department' OR u.department LIKE '%G.E%' OR u.department LIKE '%General Education%')";
    } else {
        $where .= " AND u.department = ?";
        $params[] = $filterDept;
    }
}

if (function_exists('reconcilePostEventMetrics')) {
    reconcilePostEventMetrics($db);
}

$acts = $db->prepare("
    SELECT a.*, u.name as faculty_name, u.department as department,
           pe.actual_attendance, pe.target_attendance, pe.satisfaction_score, pe.recommendations,
           AVG(k.rating) as avg_kpi
    FROM activities a
    JOIN users u ON a.faculty_id=u.id
    LEFT JOIN post_event pe ON a.id=pe.activity_id
    LEFT JOIN kpi_evaluations k ON a.id=k.activity_id
    WHERE $where
    GROUP BY a.id
    ORDER BY a.event_date DESC
");
$acts->execute($params);
$activities = $acts->fetchAll();

// Aggregate totals & metrics
$total = count($activities);
$totalAtt = array_sum(array_column($activities, 'actual_attendance'));
$totalTarget = array_sum(array_column($activities, 'target_attendance'));
$attendanceRate = $totalTarget > 0 ? number_format(min(100.0, ($totalAtt / $totalTarget) * 100), 1) . '%' : 'No data';

$completedActivities = array_filter($activities, fn($a) => $a['status'] === 'completed');
$completedCount = count($completedActivities);
$approvedCount = count(array_filter($activities, fn($a) => $a['status'] === 'approved'));
$returnedCount = count(array_filter($activities, fn($a) => $a['status'] === 'returned_for_revision'));
$rejectedCount = count(array_filter($activities, fn($a) => $a['status'] === 'rejected'));
$completionRate = $total > 0 ? number_format(($completedCount / $total) * 100, 1) . '%' : '0.0%';

$evaluatedKpiActivities = array_filter($activities, fn($a) => !empty($a['avg_kpi']));
$evaluatedKpiCount = count($evaluatedKpiActivities);
$avgKpi = $evaluatedKpiCount > 0 ? (array_sum(array_column($evaluatedKpiActivities, 'avg_kpi')) / $evaluatedKpiCount) : null;

$satisfactionActivities = array_filter($activities, fn($a) => $a['satisfaction_score'] !== null && $a['satisfaction_score'] !== '');
$satisfactionCount = count($satisfactionActivities);
$avgSat = $satisfactionCount > 0 ? (array_sum(array_column($satisfactionActivities, 'satisfaction_score')) / $satisfactionCount) : null;

// Statistical breakdown by activity source
$sourceList = [
    'student_org' => 'Student Organization',
    'faculty'     => 'Faculty-Initiated'
];
foreach ($activities as $a) {
    $src = $a['source'] ?? 'other';
    if (!isset($sourceList[$src])) {
        $sourceList[$src] = ucfirst(str_replace('_', ' ', $src));
    }
}
$sourceBreakdown = [];
foreach ($sourceList as $srcKey => $srcLabel) {
    if ($filterSource && $filterSource !== 'all' && $filterSource !== $srcKey) {
        continue;
    }
    $srcActivities = array_filter($activities, fn($a) => ($a['source'] ?? '') === $srcKey);
    $srcTotal = count($srcActivities);
    $srcCompleted = count(array_filter($srcActivities, fn($a) => $a['status'] === 'completed'));
    $srcApproved = count(array_filter($srcActivities, fn($a) => $a['status'] === 'approved'));
    $srcReturned = count(array_filter($srcActivities, fn($a) => $a['status'] === 'returned_for_revision'));
    $srcRejected = count(array_filter($srcActivities, fn($a) => $a['status'] === 'rejected'));
    $srcCompRate = $srcTotal > 0 ? number_format(($srcCompleted / $srcTotal) * 100, 1) . '%' : '0.0%';

    $srcKpiActs = array_filter($srcActivities, fn($a) => !empty($a['avg_kpi']));
    $srcAvgKpi = !empty($srcKpiActs) ? number_format(array_sum(array_column($srcKpiActs, 'avg_kpi')) / count($srcKpiActs), 2) : 'No data';

    $srcSatActs = array_filter($srcActivities, fn($a) => $a['satisfaction_score'] !== null && $a['satisfaction_score'] !== '');
    $srcAvgSat = !empty($srcSatActs) ? number_format(array_sum(array_column($srcSatActs, 'satisfaction_score')) / count($srcSatActs), 1) . '/5' : 'No data';

    $sourceBreakdown[$srcKey] = [
        'label'           => $srcLabel,
        'total'           => $srcTotal,
        'completed'       => $srcCompleted,
        'approved'        => $srcApproved,
        'returned'        => $srcReturned,
        'rejected'        => $srcRejected,
        'completion_rate' => $srcCompRate,
        'avg_kpi'         => $srcAvgKpi,
        'avg_sat'         => $srcAvgSat,
    ];
}

// CSV Export Handler for Aggregate Report (?export=csv)
if (strtolower((string)($_GET['export'] ?? '')) === 'csv') {
    $deptSuffix = ($filterDept && $filterDept !== 'all') ? '_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $filterDept) : '_All_Departments';
    $filename = 'Aggregate_KPI_Report_' . $filterYear . $deptSuffix . '_' . date('Ymd_His') . '.csv';

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    // UTF-8 BOM
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));

    // 1. Header
    fputcsv($out, ['STI College Marikina - Academic Activity Performance & KPI Report']);
    fputcsv($out, ['Report Mode', ($user['role'] === 'program_head') ? 'Department Performance Report' : 'Aggregate Institutional Report']);
    fputcsv($out, ['Academic Year', $filterYear]);
    fputcsv($out, ['Department Scope', ($filterDept && $filterDept !== 'all') ? $filterDept : 'All Departments']);
    fputcsv($out, ['Status Filter', ($filterStatus && $filterStatus !== 'all') ? ucfirst(str_replace('_', ' ', $filterStatus)) : 'All Statuses']);
    fputcsv($out, ['Headed by Filter', ($filterSource && $filterSource !== 'all') ? ($sourceList[$filterSource] ?? ucfirst(str_replace('_', ' ', $filterSource))) : 'All Headed by']);
    fputcsv($out, ['Generated Date', date('Y-m-d H:i:s')]);
    fputcsv($out, ['Generated By', ($user['name'] ?? 'Administrator') . ' (' . getUserRoleLabel($user['role'] ?? 'dean') . ')']);
    fputcsv($out, []);

    // 2. Summary Metrics
    fputcsv($out, ['--- SUMMARY PERFORMANCE METRICS ---']);
    fputcsv($out, ['Total Monitored Activities', $total]);
    fputcsv($out, ['Completed Activities', $completedCount]);
    fputcsv($out, ['Approved Activities', $approvedCount]);
    fputcsv($out, ['Returned for Revision', $returnedCount]);
    fputcsv($out, ['Rejected Activities', $rejectedCount]);
    fputcsv($out, ['Execution Completion Rate', $completionRate]);
    fputcsv($out, ['Total Target Attendance', $totalTarget]);
    fputcsv($out, ['Total Actual Attendance', $totalAtt]);
    fputcsv($out, ['Attendance Turnout Rate', $attendanceRate]);
    fputcsv($out, ['Average KPI Achievement Score', $avgKpi !== null ? number_format($avgKpi, 2) . ' / 4.0' : 'No data']);
    fputcsv($out, ['Average Participant Satisfaction', $avgSat !== null ? number_format($avgSat, 1) . ' / 5.0' : 'No data']);
    fputcsv($out, []);

    // 3. Headed by Breakdown
    fputcsv($out, ['--- BREAKDOWN BY HEADED BY ---']);
    fputcsv($out, ['Headed by', 'Total', 'Completed', 'Approved', 'Returned', 'Rejected', 'Completion Rate', 'Avg KPI / 4.0', 'Avg Satisfaction / 5.0']);
    foreach ($sourceBreakdown as $sb) {
        fputcsv($out, [
            $sb['label'],
            $sb['total'],
            $sb['completed'],
            $sb['approved'],
            $sb['returned'],
            $sb['rejected'],
            $sb['completion_rate'],
            $sb['avg_kpi'],
            $sb['avg_sat']
        ]);
    }
    fputcsv($out, []);

    // 4. Detailed Activities
    fputcsv($out, ['--- DETAILED ACTIVITIES ---']);
    fputcsv($out, ['#', 'Activity Title', 'Department', 'Faculty In-Charge', 'Event Date', 'Status', 'Headed by', 'Target Attendance', 'Actual Attendance', 'Turnout %', 'Avg KPI / 4.0', 'Satisfaction / 5.0']);
    if (empty($activities)) {
        fputcsv($out, ['No activities found matching the specified criteria.']);
    } else {
        foreach ($activities as $idx => $a) {
            $tAtt = (int)($a['target_attendance'] ?? 0);
            $actAtt = $a['actual_attendance'] !== null ? (int)$a['actual_attendance'] : null;
            $attPctStr = ($tAtt > 0 && $actAtt !== null) ? min(100, round(($actAtt / $tAtt) * 100)) . '%' : 'No data';
            $kpiStr = !empty($a['avg_kpi']) ? number_format((float)$a['avg_kpi'], 2) : 'No data';
            $satStr = ($a['satisfaction_score'] !== null && $a['satisfaction_score'] !== '') ? number_format((float)$a['satisfaction_score'], 1) . '/5' : 'No data';
            fputcsv($out, [
                $idx + 1,
                $a['title'],
                $a['department'] ?? '',
                $a['faculty_name'] ?? '',
                $a['event_date'] ? date('M j, Y', strtotime($a['event_date'])) : 'N/A',
                ucfirst(str_replace('_', ' ', $a['status'] ?? '')),
                ucfirst(str_replace('_', ' ', $a['source'] ?? 'faculty')),
                $tAtt ?: 'N/A',
                $actAtt !== null ? $actAtt : 'N/A',
                $attPctStr,
                $kpiStr,
                $satStr
            ]);
        }
    }
    fclose($out);
    exit;
}

$years = [2026];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <script>
    (function() {
      try {
        var savedTheme = localStorage.getItem('sti-theme');
        if (savedTheme === 'dark') {
          document.documentElement.dataset.theme = 'dark';
        } else {
          document.documentElement.dataset.theme = 'light';
        }
      } catch (e) {}
    })();
  </script>
<title>Generate Report – STI Activity System</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
<!-- jsPDF & autoTable CDN for Client-Side PDF Export -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js"></script>
<style>
/* Institutional Typography Standardization: Strict Plus Jakarta Sans */
body, body *,
h1, h2, h3, h4, h5, h6,
.page-title,
.topbar .page-title,
.card-header h2,
.card-header h3,
.section-title,
.overview-title,
.summary-item .n,
.summary-item .l,
th, td,
table th, table td,
.badge,
.btn,
.topbar-user-name,
.topbar-user-role,
label, .form-label, input, button, select, textarea {
  font-family: 'Plus Jakarta Sans', sans-serif !important;
}

.page-title,
.topbar .page-title {
  font-family: 'Plus Jakarta Sans', sans-serif !important;
  font-size: 1.15rem !important;
  font-weight: 800 !important;
  color: #0A1628 !important;
  line-height: 1.2 !important;
  letter-spacing: -0.02em !important;
}
[data-theme="dark"] .page-title,
[data-theme="dark"] .topbar .page-title {
  color: #F8FAFC !important;
}

.filter-bar{background:var(--bg-card);border:1px solid var(--border);border-radius:var(--radius);padding:18px 22px;margin-bottom:20px;display:flex;gap:14px;align-items:flex-end;flex-wrap:wrap;}
.filter-bar .form-group{margin-bottom:0;min-width:160px;}
.summary-strip{display:grid;grid-template-columns:repeat(5,minmax(0, 1fr));gap:12px;margin-bottom:20px;}
.summary-item{background:var(--bg-card);border:1px solid var(--border);border-radius:10px;padding:14px 16px;text-align:center;}
.summary-item .n{font-family:'Plus Jakarta Sans',sans-serif !important;font-size:1.5rem;font-weight:800;color:var(--accent, var(--sti-blue));line-height:1.1;}
.summary-item .l{font-size:.7rem;text-transform:uppercase;letter-spacing:.3px;color:var(--text-muted);font-weight:700;}
.stat-grid-2{display:grid;grid-template-columns:minmax(0, 1fr) minmax(0, 1fr);gap:18px;margin-bottom:20px;width:100%;max-width:100%;}
.stat-grid-2 > .card{min-width:0;max-width:100%;display:flex;flex-direction:column;}
.stat-grid-2 .card-body{min-width:0;width:100%;}
.stat-grid-2 .table-wrap{min-width:0;width:100%;max-width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch;}
.stat-grid-2 table{width:100%;table-layout:auto;min-width:100%;}
.stat-grid-2 th{padding:10px 12px;font-size:0.75rem;letter-spacing:0.3px;white-space:nowrap;line-height:1.25;}
.stat-grid-2 td{padding:10px 12px;font-size:0.82rem;}
.table-wrap {
  width: 100% !important;
  max-width: 100% !important;
  overflow-x: auto !important;
  -webkit-overflow-scrolling: touch !important;
}
.table-wrap table.no-mobile-cards {
  min-width: 680px;
  width: max-content;
}
.table-wrap table.no-mobile-cards th {
  white-space: nowrap;
}
.stat-grid-2 .table-wrap table.no-mobile-cards {
  min-width: 380px;
}
.report-signoff-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 32px;
  margin-top: 16px;
  margin-bottom: 16px;
  padding: 16px 20px;
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: var(--radius);
}
@media (max-width: 1100px){.stat-grid-2{grid-template-columns:minmax(0, 1fr);}}
@media (max-width: 900px){
  .summary-strip{grid-template-columns:repeat(3,minmax(0, 1fr)) !important;gap:10px !important;}
}
@media (max-width: 768px){
  .filter-bar {
    padding: 14px 14px !important;
    gap: 10px !important;
  }
  .filter-bar .form-group {
    flex: 1 1 100% !important;
    min-width: 100% !important;
  }
  .filter-bar .btn {
    flex: 1 1 100% !important;
    justify-content: center !important;
    text-align: center !important;
  }
}
@media (max-width: 600px){
  .summary-strip{grid-template-columns:repeat(2,minmax(0, 1fr)) !important;gap:8px !important;}
  .report-signoff-grid {
    grid-template-columns: 1fr !important;
    gap: 16px !important;
    padding: 14px 14px !important;
  }
}
@media (max-width: 380px){
  .summary-strip{grid-template-columns:1fr !important;}
}
@page {
  size: A4 landscape;
  margin: 12mm 14mm 16mm 14mm;
  @bottom-right {
    content: "Page " counter(page) " of " counter(pages);
    font-size: 8pt;
    font-family: 'Plus Jakarta Sans', sans-serif;
    color: #475569;
  }
  @bottom-left {
    content: "STI College Marikina — Activity Performance & Compliance Report";
    font-size: 8pt;
    font-family: 'Plus Jakarta Sans', sans-serif;
    color: #475569;
  }
}

@media print {
  /* 1. Global Reset to Crisp White Page with Dark Typography */
  *, *::before, *::after {
    box-shadow: none !important;
    text-shadow: none !important;
  }

  html,
  body,
  [data-theme="dark"],
  [data-theme="dark"] body {
    background: #FFFFFF !important;
    color: #0A1628 !important;
    font-size: 10pt !important;
    font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif !important;
    margin: 0 !important;
    padding: 0 !important;
    -webkit-print-color-adjust: exact !important;
    print-color-adjust: exact !important;
  }

  /* 2. Hide STI-ARMES App Chrome, Navigation, Controls, and Action Buttons */
  .sidebar,
  aside.sidebar,
  .topbar,
  header.topbar,
  .filter-bar,
  form.filter-bar,
  .print-btn,
  .no-print,
  .theme-toggle-btn,
  #themeToggleBtn,
  .topbar-profile,
  #topbarProfileBtn,
  .topbar-profile-menu,
  .topbar-widget-btn,
  #notifBellBtn,
  #notifModal,
  .btn,
  button,
  .walkthrough-overlay,
  .walkthrough-spotlight,
  .walkthrough-step-tooltip {
    display: none !important;
    visibility: hidden !important;
    height: 0 !important;
    margin: 0 !important;
    padding: 0 !important;
  }

  /* 3. Full-width Report Canvas */
  .main-wrap {
    margin-left: 0 !important;
    margin-right: 0 !important;
    margin-top: 0 !important;
    padding: 0 !important;
    width: 100% !important;
    max-width: 100% !important;
  }

  .content {
    padding: 0 !important;
    margin: 0 !important;
    width: 100% !important;
    max-width: 100% !important;
  }

  /* 4. Report Header */
  .report-print-header {
    margin-bottom: 16px !important;
    padding-bottom: 10px !important;
    border-bottom: 2px solid #0284C7 !important;
  }
  .report-print-header .report-title {
    font-family: 'Plus Jakarta Sans', sans-serif !important;
    font-size: 15pt !important;
    font-weight: 800 !important;
    color: #0A1628 !important;
    line-height: 1.2 !important;
  }
  .report-print-header .report-meta {
    font-size: 9pt !important;
    color: #475569 !important;
    margin-top: 4px !important;
  }

  /* 5. KPI Summary Strip */
  .summary-strip {
    display: grid !important;
    grid-template-columns: repeat(5, 1fr) !important;
    gap: 10px !important;
    margin-bottom: 16px !important;
    page-break-inside: avoid !important;
  }
  .summary-item,
  [data-theme="dark"] .summary-item {
    background: #F8FAFD !important;
    border: 1px solid #CBD5E1 !important;
    border-radius: 8px !important;
    padding: 10px 8px !important;
    text-align: center !important;
    page-break-inside: avoid !important;
    -webkit-print-color-adjust: exact !important;
    print-color-adjust: exact !important;
  }
  .summary-item .n {
    font-family: 'Plus Jakarta Sans', sans-serif !important;
    font-size: 15pt !important;
    font-weight: 800 !important;
    color: #0284C7 !important;
    line-height: 1.1 !important;
  }
  .summary-item .l {
    font-size: 7.5pt !important;
    text-transform: uppercase !important;
    letter-spacing: 0.4px !important;
    color: #475569 !important;
    font-weight: 700 !important;
    margin-top: 2px !important;
  }

  /* 6. Card & Table Container (Prevent Clipping and Horizontal Scrollbars) */
  .card,
  [data-theme="dark"] .card {
    background: #FFFFFF !important;
    border: 1px solid #CBD5E1 !important;
    border-radius: 8px !important;
    box-shadow: none !important;
    margin-bottom: 16px !important;
    page-break-inside: auto !important;
  }
  .card-header,
  [data-theme="dark"] .card-header {
    background: #F8FAFD !important;
    border-bottom: 1px solid #CBD5E1 !important;
    padding: 10px 14px !important;
    -webkit-print-color-adjust: exact !important;
    print-color-adjust: exact !important;
  }
  .card-header h2 {
    font-size: 11pt !important;
    font-weight: 700 !important;
    color: #0A1628 !important;
    margin: 0 !important;
  }
  .card-body {
    padding: 0 !important;
  }

  .table-wrap,
  [data-theme="dark"] .table-wrap {
    overflow: visible !important;
    overflow-x: visible !important;
    border: none !important;
    border-radius: 0 !important;
    background: #FFFFFF !important;
    width: 100% !important;
  }

  /* 7. Activity Table Columns & Typography */
  table {
    width: 100% !important;
    border-collapse: collapse !important;
    font-size: 8.5pt !important;
    table-layout: auto !important;
  }
  thead {
    display: table-header-group !important;
  }
  thead tr,
  [data-theme="dark"] thead tr {
    background: #F1F5F9 !important;
    -webkit-print-color-adjust: exact !important;
    print-color-adjust: exact !important;
  }
  th {
    padding: 8px 10px !important;
    font-size: 7.5pt !important;
    font-weight: 700 !important;
    text-transform: uppercase !important;
    letter-spacing: 0.5px !important;
    color: #334155 !important;
    border-bottom: 1.5px solid #94A3B8 !important;
    white-space: nowrap !important;
    text-align: left !important;
  }
  tr {
    page-break-inside: avoid !important;
  }
  td,
  [data-theme="dark"] td {
    padding: 8px 10px !important;
    font-size: 8.5pt !important;
    color: #1E293B !important;
    border-bottom: 1px solid #E2E8F0 !important;
    vertical-align: middle !important;
  }
  td strong {
    color: #0A1628 !important;
    font-size: 8.5pt !important;
  }
  td .text-muted,
  td small {
    color: #64748B !important;
  }

  /* 8. Badges in Print */
  .badge {
    border: 1px solid #CBD5E1 !important;
    font-size: 7.5pt !important;
    font-weight: 600 !important;
    padding: 2px 6px !important;
    border-radius: 4px !important;
    -webkit-print-color-adjust: exact !important;
    print-color-adjust: exact !important;
  }
  .badge-secondary {
    background: #F1F5F9 !important;
    color: #334155 !important;
  }
  .badge-success {
    background: #DCFCE7 !important;
    color: #15803D !important;
  }
  .badge-warning {
    background: #FEF3C7 !important;
    color: #B45309 !important;
  }
  .badge-danger {
    background: #FEE2E2 !important;
    color: #B91C1C !important;
  }
  .badge-dark {
    background: #0A1628 !important;
    color: #FFFFFF !important;
  }

  /* 9. Supplementary Report Sections */
  .report-section {
    page-break-inside: avoid !important;
  }
  .stat-grid-2 {
    display: grid !important;
    grid-template-columns: 1fr 1fr !important;
    gap: 14px !important;
    page-break-inside: avoid !important;
  }
}

/* Dynamic 10-Column Detailed Activity Register (Fits 100% width on desktop/laptop/TV) */
.detailed-register-table {
  width: 100% !important;
  min-width: 0 !important;
  max-width: 100% !important;
  table-layout: fixed !important;
}
.detailed-register-table th {
  white-space: normal !important;
  word-break: normal !important;
  overflow-wrap: normal !important;
  line-height: 1.3;
  padding: 0.7rem 0.45rem !important;
  font-size: 0.74rem !important;
  letter-spacing: 0.015em;
}
.detailed-register-table td {
  padding: 0.75rem 0.45rem !important;
  font-size: 0.86rem !important;
  line-height: 1.45;
  white-space: normal !important;
  overflow-wrap: break-word !important;
  word-break: normal !important;
}
.detailed-register-table td .text-sm {
  font-size: 0.78rem !important;
}
.detailed-register-table th:nth-child(1),
.detailed-register-table td:nth-child(1) { width: 3%; text-align: center; }
.detailed-register-table th:nth-child(2),
.detailed-register-table td:nth-child(2) { width: 19.5%; }
.detailed-register-table th:nth-child(3),
.detailed-register-table td:nth-child(3) { width: 9.5%; }
.detailed-register-table th:nth-child(4),
.detailed-register-table td:nth-child(4) { width: 12%; }
.detailed-register-table th:nth-child(5),
.detailed-register-table td:nth-child(5) { width: 9%; }
.detailed-register-table th:nth-child(6),
.detailed-register-table td:nth-child(6) { width: 8.5%; }
.detailed-register-table th:nth-child(7),
.detailed-register-table td:nth-child(7) { width: 10.5%; }
.detailed-register-table th:nth-child(8),
.detailed-register-table td:nth-child(8) { width: 10%; }
.detailed-register-table th:nth-child(9),
.detailed-register-table td:nth-child(9) { width: 7%; text-align: center; }
.detailed-register-table th:nth-child(10),
.detailed-register-table td:nth-child(10) { width: 11%; text-align: center; }
.detailed-register-table .badge {
  font-size: 0.76rem;
  padding: 3px 8px;
  white-space: normal;
  text-align: center;
  line-height: 1.25;
}
@media (max-width: 768px) {
  .detailed-register-table {
    min-width: 760px !important;
    table-layout: auto !important;
  }
}
</style>
</head>
<?php
$themeMap = ['faculty' => 'theme-faculty', 'program_head' => 'theme-faculty', 'admin1' => 'theme-arjay', 'admin2' => 'theme-ian', 'dean' => 'theme-dean'];
$bodyTheme = $themeMap[$user['role']] ?? 'theme-dean';
?>
<body class="<?= $bodyTheme ?>">
<?php include __DIR__ . '/../includes/sidebar.php'; ?>
<div class="main-wrap">
  <header class="topbar">
    <div class="page-title">Generate Report</div>
    <div class="topbar-right" style="display:flex;align-items:center;gap:10px;">
      <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
      <button class="btn btn-primary print-btn" id="exportPdfBtn" onclick="exportReportToPdf()">📄 Export PDF</button>
      <a href="?year=<?= $filterYear ?>&department=<?= urlencode($filterDept) ?>&status=<?= urlencode($filterStatus) ?>&source=<?= urlencode($filterSource) ?>&export=csv" class="btn btn-outline" style="white-space:nowrap;">📊 Export CSV</a>
      <!-- User Profile Control -->
      <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
    </div>
  </header>
  <div class="content">

    <!-- Mobile Page Action Toolbar (Rendered cleanly below topbar on mobile) -->
    <div class="mobile-page-actions">
      <button class="btn btn-primary btn-sm" onclick="exportReportToPdf()">📄 Export PDF</button>
      <a href="?year=<?= $filterYear ?>&department=<?= urlencode($filterDept) ?>&status=<?= urlencode($filterStatus) ?>&source=<?= urlencode($filterSource) ?>&export=csv" class="btn btn-outline btn-sm">📊 Export CSV</a>
    </div>

    <!-- Filters -->
    <form method="GET" class="filter-bar">
      <div class="form-group">
        <label class="form-label">Year</label>
        <select name="year" class="form-control">
          <?php foreach ($years as $y): ?>
          <option value="<?= $y ?>" <?= $filterYear===$y?'selected':'' ?>><?= $y ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Department</label>
        <?php if ($user['role'] === 'program_head'): ?>
          <input type="text" class="form-control" value="<?= htmlspecialchars($user['dept']) ?>" readonly disabled style="background:var(--bg-base);cursor:not-allowed;">
          <input type="hidden" name="department" value="<?= htmlspecialchars($user['dept']) ?>">
        <?php else: ?>
          <select name="department" class="form-control">
            <option value="all" <?= ($filterDept === 'all' || empty($filterDept)) ? 'selected' : '' ?>>All Departments</option>
            <option value="IT Department" <?= ($filterDept === 'IT Department' || $filterDept === 'IT') ? 'selected' : '' ?>>IT Department</option>
            <option value="G.E. Department" <?= ($filterDept === 'G.E. Department' || $filterDept === 'GE') ? 'selected' : '' ?>>G.E. Department</option>
            <option value="THM Department" <?= ($filterDept === 'THM Department' || $filterDept === 'THM') ? 'selected' : '' ?>>THM Department</option>
          </select>
        <?php endif; ?>
      </div>
      <div class="form-group">
        <label class="form-label">Status</label>
        <select name="status" class="form-control">
          <option value="">All Statuses</option>
          <?php foreach(['approved','completed','rejected','returned_for_revision'] as $s): ?>
          <option value="<?= $s ?>" <?= $filterStatus===$s?'selected':'' ?>><?= ucfirst(str_replace('_',' ',$s)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Headed by</label>
        <select name="source" class="form-control">
          <option value="">All Headed by</option>
          <option value="student_org" <?= $filterSource==='student_org'?'selected':'' ?>>Student Organization</option>
          <option value="faculty" <?= $filterSource==='faculty'?'selected':'' ?>>Faculty</option>
        </select>
      </div>
      <button type="submit" class="btn btn-primary">Apply Filters</button>
      <a href="generate-report.php?year=2026<?= $user['role'] === 'program_head' ? '&department=' . urlencode($filterDept) : '' ?>" class="btn btn-outline">Reset</a>
    </form>

    <!-- Formal Report Header (Visible on screen and in print) -->
    <div class="report-print-header" style="margin-bottom:22px; padding-bottom:16px; border-bottom:2px solid var(--sti-blue, #0284C7);">
      <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px;">
        <div>
          <div style="font-size:0.75rem; font-weight:800; letter-spacing:1px; text-transform:uppercase; color:var(--sti-blue, #0284C7); margin-bottom:4px;">
            <?= htmlspecialchars(getRoleOfficeLabel($user['role'], $user['dept'] ?? '')) ?>
          </div>
          <div class="report-title" style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.4rem; font-weight:800; color:var(--text-main); line-height:1.25;">
            <?= htmlspecialchars(getRoleReportTitle($user['role'])) ?>
          </div>
          <div class="report-meta text-sm text-muted" style="margin-top:6px;">
            <span><strong>Reporting Year:</strong> CY <?= $filterYear ?></span>
            <span style="margin:0 8px;">·</span>
            <span><strong>Department Scope:</strong> <?= ($filterDept && $filterDept !== 'all') ? htmlspecialchars($filterDept) : 'All Departments' ?></span>
            <span style="margin:0 8px;">·</span>
            <span><strong>Status Filter:</strong> <?= ($filterStatus && $filterStatus !== 'all') ? ucfirst(str_replace('_',' ',$filterStatus)) : 'All Statuses' ?></span>
            <span style="margin:0 8px;">·</span>
            <span><strong>Headed by Filter:</strong> <?= ($filterSource && $filterSource !== 'all') ? ($sourceList[$filterSource] ?? ucfirst(str_replace('_',' ',$filterSource))) : 'All Headed by' ?></span>
          </div>
        </div>
        <div style="text-align:right; font-size:0.8rem; color:var(--text-muted); line-height:1.45;">
          <div><strong>Generation Date:</strong> <?= date('F j, Y g:i A') ?></div>
          <div><strong>Report Preparer:</strong> <?= htmlspecialchars($user['name']) ?> (<?= htmlspecialchars(getUserRoleLabel($user['role'])) ?>)</div>
          <div><strong>System:</strong> STI-ARMES Operations</div>
        </div>
      </div>
    </div>

    <!-- Executive Summary Card -->
    <div class="card report-section" style="margin-bottom:20px;">
      <div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
        <h2>Executive Summary — Year <?= $filterYear ?></h2>
        <span class="badge badge-secondary" style="font-size:0.8rem;"><?= $total ?> Total Activities</span>
      </div>
      <div class="card-body" style="padding:18px 20px;">
        <p style="font-size:0.88rem; color:var(--text-muted); margin-bottom:16px; line-height:1.55;">
          During Calendar Year <strong><?= $filterYear ?></strong>, a total of <strong><?= $total ?></strong> <?= $total === 1 ? 'activity was' : 'activities were' ?> tracked in STI-ARMES under the selected criteria. The institutional execution pipeline achieved an overall <strong><?= $completionRate ?></strong> completion rate, with registered activities reaching an attendance turnout of <strong><?= $attendanceRate ?></strong>. Average KPI rating is <strong><?= $avgKpi !== null ? number_format($avgKpi, 2) . '/4.0' : 'No data' ?></strong> and participant satisfaction score stands at <strong><?= $avgSat !== null ? number_format($avgSat, 2) . ' / 5.0' : 'No data' ?></strong>.
        </p>

        <!-- KPI Summary Strip -->
        <div class="summary-strip" style="margin-bottom:0;">
          <div class="summary-item">
            <div class="n"><?= $total ?></div>
            <div class="l">Total Activities</div>
          </div>
          <div class="summary-item">
            <div class="n"><?= $completionRate ?></div>
            <div class="l">Completion Rate</div>
          </div>
          <div class="summary-item">
            <div class="n"><?= $attendanceRate ?></div>
            <div class="l">Attendance Rate</div>
          </div>
          <div class="summary-item">
            <div class="n"><?= $avgKpi !== null ? number_format($avgKpi, 2) : 'No data' ?></div>
            <div class="l">Average KPI</div>
          </div>
          <div class="summary-item">
            <div class="n"><?= $avgSat !== null ? number_format($avgSat, 2) . ' / 5.0' : 'No data' ?></div>
            <div class="l">Avg Satisfaction</div>
          </div>
        </div>
      </div>
    </div>

    <!-- Statistical Breakdown by Status and Source -->
    <div class="stat-grid-2 report-section">
      <!-- Status Breakdown Card -->
      <div class="card" style="margin-bottom:0;">
        <div class="card-header">
          <h2>Statistical Breakdown by Status</h2>
        </div>
        <div class="card-body" style="padding:0;">
          <div class="table-wrap">
            <table class="no-mobile-cards">
              <thead>
                <tr>
                  <th>Status Category</th>
                  <th style="text-align:center;">Count</th>
                  <th style="text-align:right;">Distribution</th>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <td><span class="badge badge-dark">Completed</span></td>
                  <td style="text-align:center; font-weight:700;"><?= $completedCount ?></td>
                  <td style="text-align:right; color:var(--text-muted);"><?= $total > 0 ? number_format(($completedCount / $total) * 100, 1) . '%' : '0.0%' ?></td>
                </tr>
                <tr>
                  <td><span class="badge badge-success">Approved</span></td>
                  <td style="text-align:center; font-weight:700;"><?= $approvedCount ?></td>
                  <td style="text-align:right; color:var(--text-muted);"><?= $total > 0 ? number_format(($approvedCount / $total) * 100, 1) . '%' : '0.0%' ?></td>
                </tr>
                <tr>
                  <td><span class="badge badge-danger">Returned for Revision</span></td>
                  <td style="text-align:center; font-weight:700;"><?= $returnedCount ?></td>
                  <td style="text-align:right; color:var(--text-muted);"><?= $total > 0 ? number_format(($returnedCount / $total) * 100, 1) . '%' : '0.0%' ?></td>
                </tr>
                <tr>
                  <td><span class="badge badge-danger">Rejected</span></td>
                  <td style="text-align:center; font-weight:700;"><?= $rejectedCount ?></td>
                  <td style="text-align:right; color:var(--text-muted);"><?= $total > 0 ? number_format(($rejectedCount / $total) * 100, 1) . '%' : '0.0%' ?></td>
                </tr>
              </tbody>
              <tfoot>
                <tr style="border-top:1.5px solid var(--border); font-weight:700;">
                  <td>Total Monitored</td>
                  <td style="text-align:center;"><?= $total ?></td>
                  <td style="text-align:right;">100.0%</td>
                </tr>
              </tfoot>
            </table>
          </div>
        </div>
      </div>

      <!-- Source Breakdown Card -->
      <div class="card" style="margin-bottom:0;">
        <div class="card-header">
          <h2>Statistical Breakdown by Headed by</h2>
        </div>
        <div class="card-body" style="padding:0;">
          <div class="table-wrap">
            <table class="no-mobile-cards">
              <thead>
                <tr>
                  <th>Headed by</th>
                  <th style="text-align:center;">Events</th>
                  <th style="text-align:center;">Completed</th>
                  <th style="text-align:center;">Completion %</th>
                  <th style="text-align:right;">Avg KPI</th>
                  <th style="text-align:right;">Satisfaction</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($sourceBreakdown as $sb): ?>
                <tr>
                  <td><strong><?= htmlspecialchars($sb['label']) ?></strong></td>
                  <td style="text-align:center; font-weight:700;"><?= $sb['total'] ?></td>
                  <td style="text-align:center;"><?= $sb['completed'] ?></td>
                  <td style="text-align:center; font-weight:600; color:var(--sti-blue, #0284c7);"><?= $sb['completion_rate'] ?></td>
                  <td style="text-align:right;"><?= $sb['avg_kpi'] ?></td>
                  <td style="text-align:right;"><?= $sb['avg_sat'] ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>

    <!-- 5. Detailed Activity Register Table -->
    <div class="card report-section">
      <div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
        <h2>5. Detailed Activity Register — Year <?= $filterYear ?></h2>
        <span class="badge badge-secondary"><?= $total ?> Registered Events</span>
      </div>
      <div class="card-body" style="padding:0;">
        <div class="table-wrap">
          <table class="no-mobile-cards detailed-register-table">
            <thead>
              <tr>
                <th>#</th>
                <th>Activity Title & Venue</th>
                <th>Department</th>
                <th>Responsible Faculty</th>
                <th>Date</th>
                <th>Headed by</th>
                <th>Status</th>
                <th>Attendance</th>
                <th>KPI Avg</th>
                <th>Satisfaction</th>
              </tr>
            </thead>
            <tbody>
            <?php if (empty($activities)): ?>
            <tr><td colspan="10" style="text-align:center;padding:32px;color:var(--text-muted);">No activities match the selected filters.</td></tr>
            <?php else: foreach ($activities as $i=>$a):
              $attPct = ($a['target_attendance'] > 0 && $a['actual_attendance'] !== null) ? min(100, round(($a['actual_attendance'] / $a['target_attendance']) * 100)) : null;
            ?>
            <tr>
              <td class="text-muted"><?= $i+1 ?></td>
              <td><strong><?= htmlspecialchars($a['title']) ?></strong><br>
                <?php if ($a['venue']): ?><span class="text-sm text-muted"><?= htmlspecialchars($a['venue']) ?></span><?php endif; ?></td>
              <td><?= htmlspecialchars($a['department'] ?? '—') ?></td>
              <td><?= htmlspecialchars($a['faculty_name']) ?></td>
              <td><?= $a['event_date'] ? date('M j, Y',strtotime($a['event_date'])) : '—' ?></td>
              <td><span class="badge badge-secondary"><?= ucfirst(str_replace('_',' ',$a['source'])) ?></span></td>
              <td><?= getStatusBadge($a['status']) ?></td>
              <td>
                <?php if ($a['actual_attendance'] !== null && $a['target_attendance'] !== null): ?>
                  <?= $a['actual_attendance'] ?>/<?= $a['target_attendance'] ?>
                  <?php if ($attPct !== null): ?>
                  <br><small style="color:<?= $attPct>=90?'#16A34A':($attPct>=70?'#D97706':'#DC2626') ?>;font-weight:700;"><?= $attPct ?>%</small>
                  <?php endif; ?>
                <?php else: ?>No data<?php endif; ?>
              </td>
              <td><?= $a['avg_kpi'] ? '<strong>'.number_format($a['avg_kpi'],2).'</strong>' : 'No data' ?></td>
              <td><?= $a['satisfaction_score'] !== null && $a['satisfaction_score'] !== '' ? number_format($a['satisfaction_score'],1).'/5' : 'No data' ?></td>
            </tr>
            <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- 6. Completed Activity Performance Details -->
    <?php
    $completedDetails = array_filter($activities, fn($a) => $a['status'] === 'completed');
    ?>
    <div class="card report-section" style="margin-top:20px; page-break-inside:avoid;">
      <div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
        <h2>6. Completed Activity Performance Details</h2>
        <span class="badge badge-dark"><?= count($completedDetails) ?> Completed</span>
      </div>
      <div class="card-body" style="padding:0;">
        <?php if (empty($completedDetails)): ?>
          <div style="padding:24px; text-align:center; color:var(--text-muted); font-size:0.88rem;">
            No completed activities recorded for the selected filter criteria.
          </div>
        <?php else: ?>
          <div class="table-wrap">
            <table class="no-mobile-cards">
              <thead>
                <tr>
                  <th>#</th>
                  <th>Activity Title</th>
                  <th>Proponent</th>
                  <th>Date</th>
                  <th>Target Att.</th>
                  <th>Actual Att.</th>
                  <th>Turnout Rate</th>
                  <th>KPI Score</th>
                  <th>Satisfaction</th>
                  <th>Post-Event Recommendations</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach (array_values($completedDetails) as $ci => $ca):
                  $cAttPct = ($ca['target_attendance'] > 0 && $ca['actual_attendance'] !== null) ? min(100.0, round(($ca['actual_attendance'] / $ca['target_attendance']) * 100, 1)) : null;
                ?>
                <tr>
                  <td class="text-muted"><?= $ci + 1 ?></td>
                  <td><strong><?= htmlspecialchars($ca['title']) ?></strong>
                    <?php if ($ca['venue']): ?><br><span class="text-sm text-muted"><?= htmlspecialchars($ca['venue']) ?></span><?php endif; ?>
                  </td>
                  <td><?= htmlspecialchars($ca['faculty_name']) ?></td>
                  <td><?= $ca['event_date'] ? date('M j, Y', strtotime($ca['event_date'])) : '—' ?></td>
                  <td><?= $ca['target_attendance'] !== null ? $ca['target_attendance'] : 'No data' ?></td>
                  <td><?= $ca['actual_attendance'] !== null ? $ca['actual_attendance'] : 'No data' ?></td>
                  <td>
                    <?php if ($cAttPct !== null): ?>
                      <strong style="color:<?= $cAttPct>=90?'#16A34A':($cAttPct>=70?'#D97706':'#DC2626') ?>;"><?= $cAttPct ?>%</strong>
                    <?php else: ?>No data<?php endif; ?>
                  </td>
                  <td><?= $ca['avg_kpi'] ? '<strong>'.number_format($ca['avg_kpi'], 2).'</strong>' : 'No data' ?></td>
                  <td><?= $ca['satisfaction_score'] !== null && $ca['satisfaction_score'] !== '' ? '<strong>'.number_format($ca['satisfaction_score'], 1).'/5</strong>' : 'No data' ?></td>
                  <td class="text-sm" style="max-width:280px;"><?= htmlspecialchars($ca['recommendations'] ?? 'No data') ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <!-- 7. Data-Based Institutional Findings & Recommended Follow-Up Actions -->
    <div class="card report-section" style="margin-top:20px; page-break-inside:avoid;">
      <div class="card-header">
        <h2>7. Institutional Findings & Recommended Follow-Up Actions</h2>
      </div>
      <div class="card-body" style="padding:20px 22px;">
        <?php if ($total === 0): ?>
          <p style="font-size:0.88rem; color:var(--text-muted); margin:0; line-height:1.5;">
            No activity records match the selected filter criteria for <strong><?= $filterYear ?></strong>. Adjust the filters above to inspect institutional performance records.
          </p>
        <?php else: ?>
          <div style="margin-bottom:18px;">
            <strong style="display:block; font-size:0.92rem; color:var(--text-main); margin-bottom:8px;">A. Data-Based Institutional Findings</strong>
            <ul style="font-size:0.86rem; color:var(--text-muted); margin:0; padding-left:20px; line-height:1.65;">
              <li>
                <strong>Activity Pipeline & Execution:</strong> A total of <strong><?= $total ?></strong> <?= $total === 1 ? 'activity is' : 'activities are' ?> recorded for year <strong><?= $filterYear ?></strong>. Currently, <strong><?= $completedCount ?></strong> (<?= $total > 0 ? round(($completedCount/$total)*100, 1) : 0 ?>%) is completed, <strong><?= $approvedCount ?></strong> (<?= $total > 0 ? round(($approvedCount/$total)*100, 1) : 0 ?>%) is approved and queued for execution, <strong><?= $returnedCount ?></strong> (<?= $total > 0 ? round(($returnedCount/$total)*100, 1) : 0 ?>%) is under revision, and <strong><?= $rejectedCount ?></strong> (<?= $total > 0 ? round(($rejectedCount/$total)*100, 1) : 0 ?>%) is rejected.
              </li>
              <li>
                <strong>Channel Distribution:</strong>
                <?php foreach ($sourceBreakdown as $sb): ?>
                  <?= htmlspecialchars($sb['label']) ?> accounts for <strong><?= $sb['total'] ?></strong> event(s) with <strong><?= $sb['completed'] ?></strong> completed (<?= $sb['completion_rate'] ?> completion rate);
                <?php endforeach; ?>
              </li>
              <li>
                <strong>Turnout & Participation:</strong>
                <?php if ($totalTarget > 0): ?>
                  Overall attendance turnout reached <strong><?= $attendanceRate ?></strong> across events with registered participant targets (<?= $totalAtt ?> actual of <?= $totalTarget ?> targeted participants).
                <?php else: ?>
                  Attendance targets and participant turnout records have not yet been logged for the filtered activities.
                <?php endif; ?>
              </li>
              <li>
                <strong>Evaluation & Quality Scoring:</strong>
                <?php if ($evaluatedKpiCount > 0): ?>
                  Evaluated events achieved an average KPI score of <strong><?= number_format($avgKpi, 2) ?>/4.0</strong>.
                <?php else: ?>
                  Formal KPI rubrics are currently pending submission for the recorded activities (recorded as "No data").
                <?php endif; ?>
                <?php if ($satisfactionCount > 0): ?>
                  Participant satisfaction averaged <strong><?= number_format($avgSat, 1) ?>/5.0</strong> across activities with recorded feedback.
                <?php else: ?>
                  Participant satisfaction scores are pending post-event submission.
                <?php endif; ?>
              </li>
            </ul>
          </div>

          <div style="border-top:1px solid var(--border); padding-top:16px;">
            <strong style="display:block; font-size:0.92rem; color:var(--text-main); margin-bottom:8px;">B. Recommended Follow-Up Actions</strong>
            <ul style="font-size:0.86rem; color:var(--text-muted); margin:0; padding-left:20px; line-height:1.65;">
              <?php if ($approvedCount > 0): ?>
                <li>
                  <strong>Upcoming Approved Activities (<?= $approvedCount ?>):</strong> Coordinate with responsible faculty organizers to ensure logistics, venue bookings, and attendance sheets are prepared prior to scheduled event dates.
                </li>
              <?php endif; ?>
              <?php if ($returnedCount > 0): ?>
                <li>
                  <strong>Revision Follow-Up (<?= $returnedCount ?>):</strong> Prompt proponents of returned proposals to address reviewer comments and resubmit updated plans in STI-ARMES.
                </li>
              <?php endif; ?>
              <li>
                <strong>Post-Event Evaluation Compliance:</strong> Follow up on completed activities without submitted evaluation rubrics to collect participant feedback and finalize official documentation within the required window.
              </li>
              <li>
                <strong>Institutional Audit:</strong> Continue routine monitoring of activity timelines and resource utilization through the Dean and Academic Administration dashboards.
              </li>
            </ul>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <!-- 8. Formal Sign-Off and Print Footer -->
    <div class="report-section" style="margin-top:24px; page-break-inside:avoid;">
      <div class="report-signoff-grid">
        <div>
          <div style="font-size:0.75rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--text-muted); font-weight:700; margin-bottom:24px;">Prepared by:</div>
          <div style="font-weight:700; color:var(--text-main); font-size:0.92rem;"><?= htmlspecialchars($user['name']) ?></div>
          <div style="font-size:0.8rem; color:var(--text-muted);"><?= htmlspecialchars(getUserRoleLabel($user['role'])) ?>, STI College Marikina</div>
        </div>
        <div>
          <div style="font-size:0.75rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--text-muted); font-weight:700; margin-bottom:24px;">Noted by:</div>
          <div style="font-weight:700; color:var(--text-main); font-size:0.92rem;">Office of the Academic Head</div>
          <div style="font-size:0.8rem; color:var(--text-muted);">STI College Marikina</div>
        </div>
      </div>
      <div class="report-print-footer">
        <div style="display:flex; justify-content:space-between; align-items:center; border-top:1.5px solid #CBD5E1; padding-top:8px; font-size:8pt; color:#64748B;">
          <span>STI College Marikina · <?= htmlspecialchars(getRoleReportTitle($user['role'])) ?></span>
          <span>Reporting Year: CY <?= $filterYear ?> · Confidential Institutional Document</span>
        </div>
      </div>
    </div>

    <!-- Recommendations summary -->
    <?php
    $withRecs = array_filter($activities, fn($a) => !empty($a['avg_kpi']) && $a['avg_kpi'] < 2.5);
    if (!empty($withRecs)):
    ?>
    <div class="card no-print" style="margin-top:20px;">
      <div class="card-header"><h2>⚠️ Events Needing Attention (KPI &lt; 2.5)</h2></div>
      <div class="card-body" style="padding:0;">
        <div class="table-wrap">
        <table class="no-mobile-cards">
          <thead><tr><th>Activity</th><th>KPI</th><th>Attendance Rate</th><th>Recommendations</th></tr></thead>
          <tbody>
          <?php foreach ($withRecs as $a):
            $attPct2 = ($a['target_attendance'] > 0 && $a['actual_attendance'] !== null) ? min(100, round(($a['actual_attendance'] / $a['target_attendance']) * 100)) : 0;
            $rec = $db->prepare("SELECT recommendations FROM post_event WHERE activity_id=?");
            $rec->execute([$a['id']]);
            $recRow = $rec->fetch();
          ?>
          <tr>
            <td><strong><?= htmlspecialchars($a['title']) ?></strong><br><span class="text-sm text-muted"><?= $a['event_date'] ? date('M j, Y',strtotime($a['event_date'])) : '—' ?></span></td>
            <td><span class="badge badge-danger"><?= number_format($a['avg_kpi'],2) ?></span></td>
            <td><?= $attPct2 ?>%</td>
            <td class="text-sm"><?= htmlspecialchars($recRow['recommendations'] ?? '—') ?></td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <?php
    $yearInsights = null;
    try {
        $yearStmt = $db->prepare("SELECT analytics_json, updated_at FROM institutional_kpi_analytics WHERE year = ? AND period = 'all'");
        $yearStmt->execute([$filterYear]);
        $yearRow = $yearStmt->fetch();
        if ($yearRow) {
            $yearInsights = json_decode($yearRow['analytics_json'], true);
        }
    } catch (Exception $e) {}
    if ($yearInsights):
    ?>
    <div class="card report-section no-print" style="margin-top:20px; page-break-inside:avoid;">
      <div class="card-header"><h2>🤖 AI Institutional Insights — Year: <?= $filterYear ?> (Advisory Only)</h2></div>
      <div class="card-body">
        <div style="margin-bottom:14px; padding-bottom:14px; border-bottom:1px solid var(--border);">
          <strong style="display:block; margin-bottom:4px; font-size:0.9rem;">Overall Analysis Summary:</strong>
          <p style="color:var(--text-muted); margin:0; line-height:1.5; font-size:0.88rem;"><?= htmlspecialchars($yearInsights['overall_insight']) ?></p>
        </div>
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:14px;">
          <div>
            <strong style="display:block; margin-bottom:4px; font-size:0.85rem; color:#16A34A;">✓ Strengths</strong>
            <ul style="font-size:0.82rem; color:var(--text-muted); padding-left:16px; margin:0; line-height:1.4;">
              <?php foreach ($yearInsights['strengths'] as $s): ?>
                <li><?= htmlspecialchars($s) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
          <div>
            <strong style="display:block; margin-bottom:4px; font-size:0.85rem; color:#D97706;">⚠ Areas of Attention</strong>
            <ul style="font-size:0.82rem; color:var(--text-muted); padding-left:16px; margin:0; line-height:1.4;">
              <?php foreach ($yearInsights['areas_of_attention'] as $a): ?>
                <li><?= htmlspecialchars($a) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        </div>
        <div>
          <strong style="display:block; margin-bottom:4px; font-size:0.85rem; color:var(--accent);">💡 Recommendations</strong>
          <ul style="font-size:0.82rem; color:var(--text-muted); padding-left:16px; margin:0; line-height:1.4;">
            <?php foreach ($yearInsights['recommendations'] as $r): ?>
              <li><?= htmlspecialchars($r) ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      </div>
      <div style="font-size:0.75rem; color:var(--text-muted); text-align:center; padding-bottom:12px; font-style:italic;">
        AI-generated insights are advisory only and should be reviewed by authorized administrators before making decisions.
      </div>
    </div>
    <?php endif; ?>

<?php
// Prepare structured report data for client-side jsPDF export
$reportSummaryText = "During Calendar Year {$filterYear}, a total of {$total} " . ($total === 1 ? 'activity was' : 'activities were') . " tracked in STI-ARMES under the selected criteria. The institutional execution pipeline achieved an overall {$completionRate} completion rate, with registered activities reaching an attendance turnout of {$attendanceRate}. Average KPI rating is " . ($avgKpi !== null ? number_format($avgKpi, 2) . '/4.0' : 'No data') . " and participant satisfaction score stands at " . ($avgSat !== null ? number_format($avgSat, 2) . ' / 5.0' : 'No data') . ".";

$reportPdfData = [
    'title' => getRoleReportTitle($user['role']),
    'system_name' => 'STI Activity & Resource Management System (STI-ARMES)',
    'institution' => getRoleOfficeLabel($user['role'], $user['dept'] ?? ''),
    'year' => (string)$filterYear,
    'department_filter' => ($filterDept && $filterDept !== 'all') ? $filterDept : 'All Departments',
    'status_filter' => ($filterStatus && $filterStatus !== 'all') ? ucfirst(str_replace('_',' ',$filterStatus)) : 'All Statuses',
    'source_filter' => ($filterSource && $filterSource !== 'all') ? ($sourceList[$filterSource] ?? ucfirst(str_replace('_',' ',$filterSource))) : 'All Headed by',
    'generated_at' => date('F j, Y g:i A'),
    'preparer_name' => $user['name'],
    'preparer_role' => getUserRoleLabel($user['role']),
    'summary_text' => $reportSummaryText,
    'total_activities' => (string)$total,
    'completion_rate' => $completionRate,
    'attendance_rate' => $attendanceRate,
    'avg_kpi' => $avgKpi !== null ? number_format($avgKpi, 2) . '/4.0' : 'No data',
    'avg_satisfaction' => $avgSat !== null ? number_format($avgSat, 2) . ' / 5.0' : 'No data',
    'status_breakdown' => [
        ['category' => 'Completed', 'count' => (string)$completedCount, 'dist' => $total > 0 ? number_format(($completedCount / $total) * 100, 1) . '%' : '0.0%'],
        ['category' => 'Approved', 'count' => (string)$approvedCount, 'dist' => $total > 0 ? number_format(($approvedCount / $total) * 100, 1) . '%' : '0.0%'],
        ['category' => 'Returned for Revision', 'count' => (string)$returnedCount, 'dist' => $total > 0 ? number_format(($returnedCount / $total) * 100, 1) . '%' : '0.0%'],
        ['category' => 'Rejected', 'count' => (string)$rejectedCount, 'dist' => $total > 0 ? number_format(($rejectedCount / $total) * 100, 1) . '%' : '0.0%'],
        ['category' => 'Total Monitored', 'count' => (string)$total, 'dist' => '100.0%']
    ],
    'source_breakdown' => array_values(array_map(function($sb) {
        return [
            'label' => $sb['label'],
            'total' => (string)$sb['total'],
            'completed' => (string)$sb['completed'],
            'completion_rate' => (string)$sb['completion_rate'],
            'avg_kpi' => (string)$sb['avg_kpi'],
            'avg_sat' => (string)$sb['avg_sat']
        ];
    }, $sourceBreakdown)),
    'detailed_activities' => array_values(array_map(function($i, $a) {
        $attPct = ($a['target_attendance'] > 0 && $a['actual_attendance'] !== null) ? min(100, round(($a['actual_attendance'] / $a['target_attendance']) * 100)) : null;
        $attStr = ($a['actual_attendance'] !== null && $a['target_attendance'] !== null)
            ? $a['actual_attendance'] . '/' . $a['target_attendance'] . ($attPct !== null ? " ({$attPct}%)" : '')
            : 'No data';
        return [
            'num' => (string)($i + 1),
            'title' => $a['title'] . ($a['venue'] ? " (Venue: " . $a['venue'] . ")" : ''),
            'faculty' => $a['faculty_name'],
            'date' => $a['event_date'] ? date('M j, Y', strtotime($a['event_date'])) : '—',
            'source' => ucfirst(str_replace('_', ' ', $a['source'] ?? '')),
            'status' => ucfirst(str_replace('_', ' ', $a['status'] ?? '')),
            'attendance' => $attStr,
            'avg_kpi' => $a['avg_kpi'] ? number_format($a['avg_kpi'], 2) : 'No data',
            'satisfaction' => ($a['satisfaction_score'] !== null && $a['satisfaction_score'] !== '') ? number_format($a['satisfaction_score'], 1) . '/5' : 'No data'
        ];
    }, array_keys($activities), $activities)),
    'completed_details' => array_values(array_map(function($ci, $ca) {
        $cAttPct = ($ca['target_attendance'] > 0 && $ca['actual_attendance'] !== null) ? min(100.0, round(($ca['actual_attendance'] / $ca['target_attendance']) * 100, 1)) : null;
        return [
            'num' => (string)($ci + 1),
            'title' => $ca['title'] . ($ca['venue'] ? " (Venue: " . $ca['venue'] . ")" : ''),
            'faculty' => $ca['faculty_name'],
            'date' => $ca['event_date'] ? date('M j, Y', strtotime($ca['event_date'])) : '—',
            'target_att' => $ca['target_attendance'] !== null ? (string)$ca['target_attendance'] : 'No data',
            'actual_att' => $ca['actual_attendance'] !== null ? (string)$ca['actual_attendance'] : 'No data',
            'turnout_pct' => $cAttPct !== null ? $cAttPct . '%' : 'No data',
            'kpi_score' => $ca['avg_kpi'] ? number_format($ca['avg_kpi'], 2) : 'No data',
            'satisfaction' => ($ca['satisfaction_score'] !== null && $ca['satisfaction_score'] !== '') ? number_format($ca['satisfaction_score'], 1) . '/5' : 'No data',
            'recommendations' => $ca['recommendations'] ?? 'No data'
        ];
    }, array_keys($completedDetails), $completedDetails)),
    'findings' => [
        "Activity Pipeline & Execution: A total of {$total} " . ($total === 1 ? 'activity is' : 'activities are') . " recorded for year {$filterYear}. Currently, {$completedCount} (" . ($total > 0 ? round(($completedCount/$total)*100, 1) : 0) . "%) is completed, {$approvedCount} (" . ($total > 0 ? round(($approvedCount/$total)*100, 1) : 0) . "%) is approved and queued for execution, {$returnedCount} (" . ($total > 0 ? round(($returnedCount/$total)*100, 1) : 0) . "%) is under revision, and {$rejectedCount} (" . ($total > 0 ? round(($rejectedCount/$total)*100, 1) : 0) . "%) is rejected.",
        "Channel Distribution: " . implode('; ', array_map(fn($sb) => "{$sb['label']} accounts for {$sb['total']} event(s) with {$sb['completed']} completed ({$sb['completion_rate']} completion rate)", $sourceBreakdown)),
        $totalTarget > 0 ? "Turnout & Participation: Overall attendance turnout reached {$attendanceRate} across events with registered participant targets ({$totalAtt} actual of {$totalTarget} targeted participants)." : "Turnout & Participation: Attendance targets and participant turnout records have not yet been logged for the filtered activities.",
        $evaluatedKpiCount > 0 ? "Evaluation & Quality Scoring: Evaluated events achieved an average KPI score of " . number_format($avgKpi, 2) . "/4.0." : "Evaluation & Quality Scoring: Formal KPI rubrics are currently pending submission for the recorded activities."
    ],
    'follow_up_actions' => array_values(array_filter([
        $approvedCount > 0 ? "Upcoming Approved Activities ({$approvedCount}): Coordinate with responsible faculty organizers to ensure logistics, venue bookings, and attendance sheets are prepared prior to scheduled event dates." : null,
        $returnedCount > 0 ? "Revision Follow-Up ({$returnedCount}): Prompt proponents of returned proposals to address reviewer comments and resubmit updated plans in STI-ARMES." : null,
        "Post-Event Evaluation Compliance: Follow up on completed activities without submitted evaluation rubrics to collect participant feedback and finalize official documentation within the required window.",
        "Institutional Audit: Continue routine monitoring of activity timelines and resource utilization through the Dean and Academic Administration dashboards."
    ])),
    'ai_insights' => $yearInsights ? [
        'summary' => $yearInsights['overall_insight'] ?? '',
        'strengths' => $yearInsights['strengths'] ?? [],
        'attention' => $yearInsights['areas_of_attention'] ?? [],
        'recommendations' => $yearInsights['recommendations'] ?? []
    ] : null
];
?>
<script>
const REPORT_PDF_DATA = <?= json_encode($reportPdfData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

function exportReportToPdf() {
  if (typeof window.jspdf === 'undefined' || !window.jspdf.jsPDF) {
    alert('PDF export library is still loading or unavailable. Please check your internet connection and try again.');
    return;
  }

  const { jsPDF } = window.jspdf;
  const doc = new jsPDF({
    orientation: 'landscape',
    unit: 'mm',
    format: 'a4'
  });

  const pageWidth = 297;
  const pageHeight = 210;
  const marginX = 14;
  const contentWidth = pageWidth - (marginX * 2); // 269mm
  let currentY = 14;

  function ensureSpace(neededHeight) {
    if (currentY + neededHeight > pageHeight - 16) {
      doc.addPage();
      currentY = 16;
    }
  }

  function addSectionHeading(title) {
    ensureSpace(12);
    currentY += 2;
    doc.setFillColor(241, 245, 249);
    doc.rect(marginX, currentY - 4, contentWidth, 7, 'F');
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(9.5);
    doc.setTextColor(15, 46, 94); // STI Navy
    doc.text(title, marginX + 3, currentY + 1.2);
    currentY += 7;
    doc.setTextColor(30, 41, 59);
    doc.setFont('helvetica', 'normal');
  }

  // Top Navy accent line
  doc.setFillColor(15, 46, 94);
  doc.rect(marginX, currentY - 2, contentWidth, 2.5, 'F');
  currentY += 4.5;

  // Header Title & Institution
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(8);
  doc.setTextColor(15, 46, 94);
  doc.text(REPORT_PDF_DATA.institution.toUpperCase(), marginX, currentY);
  currentY += 5.5;

  doc.setFont('helvetica', 'bold');
  doc.setFontSize(14);
  doc.setTextColor(15, 23, 42);
  doc.text(REPORT_PDF_DATA.title, marginX, currentY);
  currentY += 5;

  // Metadata / Filter strip
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(8);
  doc.setTextColor(71, 85, 105);
  const metaText = 'Reporting Year: CY ' + REPORT_PDF_DATA.year + '   |   Department: ' + (REPORT_PDF_DATA.department_filter || 'All Departments') + '   |   Status: ' + REPORT_PDF_DATA.status_filter + '   |   Headed by: ' + REPORT_PDF_DATA.source_filter + '   |   Generated: ' + REPORT_PDF_DATA.generated_at + '   |   Preparer: ' + REPORT_PDF_DATA.preparer_name + ' (' + REPORT_PDF_DATA.preparer_role + ')';
  doc.text(metaText, marginX, currentY);
  currentY += 3;

  doc.setDrawColor(226, 232, 240);
  doc.setLineWidth(0.4);
  doc.line(marginX, currentY, pageWidth - marginX, currentY);
  currentY += 4;

  // 1. Executive Summary
  addSectionHeading('1. Executive Summary');
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(8.5);
  doc.setTextColor(51, 65, 85);
  const summaryLines = doc.splitTextToSize(REPORT_PDF_DATA.summary_text, contentWidth);
  for (let i = 0; i < summaryLines.length; i++) {
    ensureSpace(4);
    doc.text(summaryLines[i], marginX, currentY);
    currentY += 4;
  }
  currentY += 2;

  // KPI Summary Strip Grid
  doc.autoTable({
    startY: currentY,
    margin: { left: marginX, right: marginX },
    tableWidth: contentWidth,
    theme: 'grid',
    styles: { font: 'helvetica', fontSize: 8, cellPadding: 2.5, halign: 'center' },
    headStyles: { fillColor: [248, 250, 252], textColor: [100, 116, 139], fontStyle: 'bold', fontSize: 7.5 },
    head: [['TOTAL ACTIVITIES', 'COMPLETION RATE', 'ATTENDANCE RATE', 'AVERAGE KPI', 'AVG SATISFACTION']],
    body: [[
      { content: REPORT_PDF_DATA.total_activities, styles: { fontStyle: 'bold', fontSize: 11, textColor: [15, 46, 94] } },
      { content: REPORT_PDF_DATA.completion_rate, styles: { fontStyle: 'bold', fontSize: 11, textColor: [16, 185, 129] } },
      { content: REPORT_PDF_DATA.attendance_rate, styles: { fontStyle: 'bold', fontSize: 11, textColor: [2, 132, 199] } },
      { content: REPORT_PDF_DATA.avg_kpi, styles: { fontStyle: 'bold', fontSize: 11, textColor: [15, 46, 94] } },
      { content: REPORT_PDF_DATA.avg_satisfaction, styles: { fontStyle: 'bold', fontSize: 11, textColor: [217, 119, 6] } }
    ]]
  });
  currentY = doc.lastAutoTable.finalY + 4;

  // 2. Statistical Breakdown
  addSectionHeading('2. Statistical Breakdown by Status and Headed by');

  const statusRows = REPORT_PDF_DATA.status_breakdown.map(function(s) { return [s.category, s.count, s.dist]; });
  doc.autoTable({
    startY: currentY,
    margin: { left: marginX, right: marginX },
    tableWidth: (contentWidth / 2) - 2,
    theme: 'grid',
    styles: { font: 'helvetica', fontSize: 7.5, cellPadding: 2 },
    headStyles: { fillColor: [15, 46, 94], textColor: [255, 255, 255], fontStyle: 'bold' },
    head: [['Status Category', 'Count', 'Distribution']],
    body: statusRows,
    columnStyles: {
      0: { cellWidth: 55 },
      1: { cellWidth: 35, halign: 'center' },
      2: { cellWidth: 42, halign: 'right' }
    }
  });
  const statusTableEndY = doc.lastAutoTable.finalY;

  const sourceRows = REPORT_PDF_DATA.source_breakdown.map(function(sb) {
    return [sb.label, sb.total, sb.completed, sb.completion_rate, sb.avg_kpi, sb.avg_sat];
  });
  doc.autoTable({
    startY: currentY,
    margin: { left: marginX + (contentWidth / 2) + 2, right: marginX },
    tableWidth: (contentWidth / 2) - 2,
    theme: 'grid',
    styles: { font: 'helvetica', fontSize: 7.5, cellPadding: 2 },
    headStyles: { fillColor: [15, 46, 94], textColor: [255, 255, 255], fontStyle: 'bold' },
    head: [['Headed by', 'Events', 'Completed', 'Comp %', 'Avg KPI', 'Sat.']],
    body: sourceRows,
    columnStyles: {
      0: { cellWidth: 42 },
      1: { cellWidth: 18, halign: 'center' },
      2: { cellWidth: 20, halign: 'center' },
      3: { cellWidth: 20, halign: 'center' },
      4: { cellWidth: 16, halign: 'right' },
      5: { cellWidth: 16, halign: 'right' }
    }
  });
  const sourceTableEndY = doc.lastAutoTable.finalY;
  currentY = Math.max(statusTableEndY, sourceTableEndY) + 5;

  // 3. Detailed Activity Register
  addSectionHeading('3. Detailed Activity Register — Year ' + REPORT_PDF_DATA.year + ' (' + REPORT_PDF_DATA.total_activities + ' Activities)');
  const actRows = REPORT_PDF_DATA.detailed_activities.length > 0
    ? REPORT_PDF_DATA.detailed_activities.map(function(a) {
        return [a.num, a.title, a.faculty, a.date, a.source, a.status, a.attendance, a.avg_kpi, a.satisfaction];
      })
    : [['—', 'No activities match the selected filters.', '—', '—', '—', '—', '—', '—', '—']];

  doc.autoTable({
    startY: currentY,
    margin: { left: marginX, right: marginX },
    tableWidth: contentWidth,
    theme: 'grid',
    styles: { font: 'helvetica', fontSize: 7.5, cellPadding: 2, overflow: 'linebreak' },
    headStyles: { fillColor: [15, 46, 94], textColor: [255, 255, 255], fontStyle: 'bold' },
    head: [['#', 'Activity Title & Venue', 'Responsible Faculty', 'Date', 'Headed by', 'Status', 'Attendance', 'KPI Avg', 'Satisfaction']],
    body: actRows,
    columnStyles: {
      0: { cellWidth: 8, halign: 'center' },
      1: { cellWidth: 64 },
      2: { cellWidth: 38 },
      3: { cellWidth: 22 },
      4: { cellWidth: 32 },
      5: { cellWidth: 26 },
      6: { cellWidth: 35 },
      7: { cellWidth: 20, halign: 'center' },
      8: { cellWidth: 24, halign: 'center' }
    }
  });
  currentY = doc.lastAutoTable.finalY + 5;

  // 4. Completed Activity Performance Details
  if (REPORT_PDF_DATA.completed_details && REPORT_PDF_DATA.completed_details.length > 0) {
    addSectionHeading('4. Completed Activity Performance Details (' + REPORT_PDF_DATA.completed_details.length + ' Completed)');
    const compRows = REPORT_PDF_DATA.completed_details.map(function(ca) {
      return [ca.num, ca.title, ca.faculty, ca.date, ca.target_att, ca.actual_att, ca.turnout_pct, ca.kpi_score, ca.satisfaction, ca.recommendations];
    });

    doc.autoTable({
      startY: currentY,
      margin: { left: marginX, right: marginX },
      tableWidth: contentWidth,
      theme: 'grid',
      styles: { font: 'helvetica', fontSize: 7, cellPadding: 1.8, overflow: 'linebreak' },
      headStyles: { fillColor: [15, 46, 94], textColor: [255, 255, 255], fontStyle: 'bold' },
      head: [['#', 'Activity Title', 'Proponent', 'Date', 'Target', 'Actual', 'Turnout', 'KPI', 'Sat.', 'Post-Event Recommendations']],
      body: compRows,
      columnStyles: {
        0: { cellWidth: 8, halign: 'center' },
        1: { cellWidth: 48 },
        2: { cellWidth: 30 },
        3: { cellWidth: 20 },
        4: { cellWidth: 15, halign: 'center' },
        5: { cellWidth: 15, halign: 'center' },
        6: { cellWidth: 16, halign: 'center' },
        7: { cellWidth: 14, halign: 'center' },
        8: { cellWidth: 15, halign: 'center' },
        9: { cellWidth: 88 }
      }
    });
    currentY = doc.lastAutoTable.finalY + 5;
  }

  // 5. Findings & Recommended Follow-Up Actions
  addSectionHeading('5. Institutional Findings & Recommended Follow-Up Actions');

  ensureSpace(12);
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(8.5);
  doc.setTextColor(15, 46, 94);
  doc.text('A. Data-Based Institutional Findings', marginX + 1, currentY);
  currentY += 4.5;

  doc.setFont('helvetica', 'normal');
  doc.setFontSize(8);
  doc.setTextColor(51, 65, 85);
  for (let i = 0; i < REPORT_PDF_DATA.findings.length; i++) {
    const fLines = doc.splitTextToSize('• ' + REPORT_PDF_DATA.findings[i], contentWidth - 4);
    for (let l = 0; l < fLines.length; l++) {
      ensureSpace(3.8);
      doc.text(fLines[l], marginX + 2, currentY);
      currentY += 3.8;
    }
  }
  currentY += 2;

  ensureSpace(12);
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(8.5);
  doc.setTextColor(15, 46, 94);
  doc.text('B. Recommended Follow-Up Actions', marginX + 1, currentY);
  currentY += 4.5;

  doc.setFont('helvetica', 'normal');
  doc.setFontSize(8);
  doc.setTextColor(51, 65, 85);
  for (let i = 0; i < REPORT_PDF_DATA.follow_up_actions.length; i++) {
    const aLines = doc.splitTextToSize('• ' + REPORT_PDF_DATA.follow_up_actions[i], contentWidth - 4);
    for (let l = 0; l < aLines.length; l++) {
      ensureSpace(3.8);
      doc.text(aLines[l], marginX + 2, currentY);
      currentY += 3.8;
    }
  }
  currentY += 3;

  // AI Insights if available
  if (REPORT_PDF_DATA.ai_insights && REPORT_PDF_DATA.ai_insights.summary) {
    addSectionHeading('6. AI Institutional Insights (Advisory Only)');
    doc.setFont('helvetica', 'normal');
    doc.setFontSize(8);
    doc.setTextColor(71, 85, 105);
    const aiSumLines = doc.splitTextToSize('Summary: ' + REPORT_PDF_DATA.ai_insights.summary, contentWidth);
    for (let l = 0; l < aiSumLines.length; l++) {
      ensureSpace(3.8);
      doc.text(aiSumLines[l], marginX, currentY);
      currentY += 3.8;
    }
    currentY += 2;
  }

  // Formal Sign-Off Box
  ensureSpace(24);
  currentY += 2;
  doc.autoTable({
    startY: currentY,
    margin: { left: marginX, right: marginX },
    tableWidth: contentWidth,
    theme: 'plain',
    styles: { font: 'helvetica', fontSize: 8, cellPadding: 3 },
    body: [
      [
        { content: 'PREPARED BY:\n\n\n' + REPORT_PDF_DATA.preparer_name + '\n' + REPORT_PDF_DATA.preparer_role + ', STI College Marikina', styles: { fontStyle: 'bold', textColor: [30, 41, 59] } },
        { content: 'NOTED BY:\n\n\nOffice of the Academic Head\nSTI College Marikina', styles: { fontStyle: 'bold', textColor: [30, 41, 59] } }
      ]
    ]
  });

  // Footer on all pages
  const totalPages = doc.internal.getNumberOfPages();
  for (let p = 1; p <= totalPages; p++) {
    doc.setPage(p);

    // Header on pages > 1
    if (p > 1) {
      doc.setFont('helvetica', 'normal');
      doc.setFontSize(7);
      doc.setTextColor(148, 163, 184);
      doc.text('STI College Marikina · Institutional Activity Performance and Compliance Report (CY ' + REPORT_PDF_DATA.year + ')', marginX, 8);
      doc.setDrawColor(226, 232, 240);
      doc.setLineWidth(0.2);
      doc.line(marginX, 10, pageWidth - marginX, 10);
    }

    doc.setFont('helvetica', 'normal');
    doc.setFontSize(7.5);
    doc.setTextColor(148, 163, 184);
    doc.setDrawColor(226, 232, 240);
    doc.setLineWidth(0.3);
    doc.line(marginX, pageHeight - 10, pageWidth - marginX, pageHeight - 10);
    doc.text('STI Activity & Resource Management System (STI-ARMES) · Official Report Export', marginX, pageHeight - 6);
    doc.text('Page ' + p + ' of ' + totalPages + '   ·   Generated ' + REPORT_PDF_DATA.generated_at, pageWidth - marginX, pageHeight - 6, { align: 'right' });
  }

  // Filename sanitation and download
  let safeYear = String(REPORT_PDF_DATA.year || '2026').trim();
  let safeStatus = (REPORT_PDF_DATA.status_filter || 'All').replace(/[^a-zA-Z0-9]/g, '_');
  let safeSource = (REPORT_PDF_DATA.source_filter || 'All').replace(/[^a-zA-Z0-9]/g, '_');
  let filename = 'Institutional_Activity_Report_' + safeYear + '_' + safeStatus + '_' + safeSource + '.pdf';
  filename = filename.replace(/_+/g, '_');
  if (!filename || filename === '.pdf') {
    filename = 'STI_ARMES_Institutional_Report.pdf';
  }

  doc.save(filename);
}
</script>
</body>
</html>
