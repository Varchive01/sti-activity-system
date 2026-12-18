<?php
// includes/my-tasks-template.php
// Reusable template for My Tasks page across Admin 1, Admin 2, and Faculty

$user = currentUser();
$db   = getDB();

// Trigger progress reminder checks for this user
checkTaskProgressReminders($db, $user['id'], $user['role']);

// Deterministic timing calculator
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

        if (!empty($dueDate) && $dueDate < $today) {
            return [
                'key'      => 'Delayed',
                'label'    => 'Delayed',
                'badge'    => '<span class="badge badge-danger" style="background:#ef4444;color:#fff;">Delayed (Overdue)</span>',
                'color'    => '#ef4444',
                'bg_light' => 'rgba(239, 68, 68, 0.14)'
            ];
        }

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
            $diffDays = (int)ceil((strtotime($dueDate) - strtotime($today)) / 86400);
            if ($diffDays >= 0 && $diffDays <= 3) {
                return [
                    'key'      => 'At Risk',
                    'label'    => 'At Risk',
                    'badge'    => '<span class="badge badge-warning" style="background:#f59e0b;color:#fff;">At Risk (' . $diffDays . 'd left)</span>',
                    'color'    => '#f59e0b',
                    'bg_light' => 'rgba(245, 158, 11, 0.14)'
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

// Filters (Strictly scoped to session user or department if program_head)
$searchFilter   = sanitize($_GET['q'] ?? '');
$statusFilter   = sanitize($_GET['status'] ?? '');
$timingFilter   = sanitize($_GET['timing'] ?? '');
$activityFilter = (int)($_GET['activity_id'] ?? 0);
$validViews     = ['gantt', 'table', 'all'];
$currentView    = isset($_GET['view']) && in_array(strtolower(trim($_GET['view'])), $validViews, true)
    ? strtolower(trim($_GET['view']))
    : 'all';

$isPH = (($user['role'] ?? '') === 'program_head');
$notArchivedTaskSql  = function_exists('buildActivityNotArchivedSql') ? buildActivityNotArchivedSql($db, 'a') : '1=1';
$facultyFilter       = $isPH ? max(0, (int)($_GET['faculty_id'] ?? ($_GET['assigned_user_id'] ?? 0))) : 0;
$deptFacultyOptions  = [];
$selectedFacultyInfo = null;

if ($isPH) {
    $userDept = resolveUserDepartment($db, $user);
    $deptCondLeader = buildDepartmentSqlCondition('u.department', $userDept);
    $deptCondAssigned = buildDepartmentSqlCondition('au.department', $userDept);

    try {
        $deptCondFac = buildDepartmentSqlCondition('u.department', $userDept);
        $facOptStmt = $db->prepare("SELECT u.id, u.name, u.email, u.department, u.role FROM users u WHERE (u.role IN ('faculty', 'program_head') AND {$deptCondFac}) OR u.id = ? ORDER BY u.name ASC");
        $facOptStmt->execute([(int)$user['id']]);
        $deptFacultyOptions = $facOptStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        $deptFacultyOptions = [];
    }

    if ($facultyFilter > 0) {
        foreach ($deptFacultyOptions as $opt) {
            if ((int)$opt['id'] === $facultyFilter) {
                $selectedFacultyInfo = $opt;
                break;
            }
        }
        if (!$selectedFacultyInfo) {
            try {
                $fLook = $db->prepare("SELECT id, name, email, department, role FROM users WHERE id = ? LIMIT 1");
                $fLook->execute([$facultyFilter]);
                if ($fRow = $fLook->fetch(PDO::FETCH_ASSOC)) {
                    $selectedFacultyInfo = $fRow;
                }
            } catch (\Throwable $e) {}
        }
    }

    $sql = "
        SELECT ft.*,
               a.id as activity_id,
               a.title as activity_title,
               a.event_date,
               a.status as activity_status,
               u.name as leader_name,
               u.department as leader_dept,
               au.name as assigned_to_name,
               au.department as assigned_to_dept
        FROM faculty_tasks ft
        JOIN activities a ON ft.activity_id = a.id
        JOIN users u ON a.faculty_id = u.id
        LEFT JOIN users au ON ft.assigned_user_id = au.id
        WHERE (
                (({$deptCondLeader} OR a.faculty_id = ?) AND ({$deptCondAssigned} OR ft.assigned_user_id = ? OR {$deptCondLeader}))
                OR ({$deptCondAssigned} AND ft.assigned_user_id IS NOT NULL)
              )
          AND (a.status != 'draft' OR a.faculty_id = ?)
          AND {$notArchivedTaskSql}
    ";
    $params = [(int)$user['id'], (int)$user['id'], (int)$user['id']];
    if ($facultyFilter > 0) {
        $sql .= " AND ft.assigned_user_id = ?";
        $params[] = $facultyFilter;
    }
} else {
    $sql = "
        SELECT ft.*,
               a.id as activity_id,
               a.title as activity_title,
               a.event_date,
               a.status as activity_status,
               u.name as leader_name,
               u.department as leader_dept,
               au.name as assigned_to_name,
               au.department as assigned_to_dept
        FROM faculty_tasks ft
        JOIN activities a ON ft.activity_id = a.id
        JOIN users u ON a.faculty_id = u.id
        LEFT JOIN users au ON ft.assigned_user_id = au.id
        WHERE ft.assigned_user_id = ?
          AND (a.status != 'draft' OR a.faculty_id = ?)
          AND {$notArchivedTaskSql}
    ";
    $params = [(int)$user['id'], (int)$user['id']];
}

if ($activityFilter > 0) {
    $sql .= " AND ft.activity_id = ?";
    $params[] = $activityFilter;
}

if ($searchFilter !== '') {
    $sql .= " AND (ft.task_title LIKE ? OR ft.assigned_task LIKE ? OR a.title LIKE ?)";
    $params[] = "%{$searchFilter}%";
    $params[] = "%{$searchFilter}%";
    $params[] = "%{$searchFilter}%";
}

if ($statusFilter !== '') {
    $sql .= " AND ft.status = ?";
    $params[] = $statusFilter;
}

$sql .= " ORDER BY ft.due_date ASC, ft.id DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$rawTasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Process & Enrich Rows for Gantt & Table views
$enrichedTasks  = [];
$activitiesList = [];

foreach ($rawTasks as $r) {
    $actId = (int)$r['activity_id'];
    $activitiesList[$actId] = $r['activity_title'];

    $tTitle  = $r['task_title'] ?: ($r['assigned_task'] ?: 'Untitled Task');
    $tDesc   = $r['task_description'] ?: ($r['contribution_desc'] ?: '');
    $tMember = !empty($r['assigned_to_name']) ? $r['assigned_to_name'] : (!empty($r['faculty_name']) ? $r['faculty_name'] : 'Unassigned');
    $tRole   = $r['role_in_event'] ?: '—';
    $tDue    = !empty($r['due_date']) ? date('Y-m-d', strtotime($r['due_date'])) : null;
    $tStatus = in_array($r['status'], ['Not Started', 'In Progress', 'Completed', 'Delayed']) ? $r['status'] : 'Not Started';
    $tPct    = max(0, min(100, (int)($r['completion_pct'] ?? 0)));
    $timing  = calculateTaskTiming($tStatus, $tDue);

    $createdAtDate = !empty($r['created_at']) ? date('Y-m-d', strtotime($r['created_at'])) : date('Y-m-d');
    $startDate     = $createdAtDate;
    $endDate       = $tDue ?: (!empty($r['event_date']) ? date('Y-m-d', strtotime($r['event_date'])) : $createdAtDate);
    if (strtotime($startDate) > strtotime($endDate)) {
        $startDate = $endDate;
    }

    $item = [
        'id'                  => (int)$r['id'],
        'activity_id'         => $actId,
        'activity_title'      => $r['activity_title'],
        'activity_status'     => $r['activity_status'],
        'leader_name'         => $r['leader_name'] ?? 'Faculty Leader',
        'leader_dept'         => $r['leader_dept'] ?? '',
        'task_title'          => $tTitle,
        'task_description'    => $tDesc,
        'committee'           => $r['committee'] ?: 'General',
        'assigned_user_id'    => $r['assigned_user_id'] ? (int)$r['assigned_user_id'] : null,
        'assigned_to_name'    => $r['assigned_to_name'] ?? null,
        'assigned_to_dept'    => $r['assigned_to_dept'] ?? null,
        'member'              => $tMember,
        'role'                => $tRole,
        'due_date'            => $tDue,
        'start_date'          => $startDate,
        'end_date'            => $endDate,
        'status'              => $tStatus,
        'completion_pct'      => $tPct,
        'timing_key'          => $timing['key'],
        'timing_label'        => $timing['label'],
        'timing_badge'        => $timing['badge'],
        'timing_color'        => $timing['color'],
        'timing_bg'           => $timing['bg_light'],
        'created_at'          => $r['created_at'],
    ];

    if ($timingFilter !== '' && $timing['key'] !== $timingFilter) {
        continue;
    }

    $enrichedTasks[] = $item;
}
ksort($activitiesList);
$tasks = $enrichedTasks;

// Derive summary KPI cards directly from the unified, visibility-scoped $tasks dataset
// so Total Assigned / status counts always match the Task Records Table and "X tasks listed".
$totalCount      = count($tasks);
$completedCount  = 0;
$inProgressCount = 0;
$delayedCount    = 0;
$todayStr        = date('Y-m-d');

foreach ($tasks as $ut) {
    if ($ut['status'] === 'Completed') {
        $completedCount++;
    } elseif ($ut['status'] === 'In Progress') {
        $inProgressCount++;
    }
    if ($ut['status'] === 'Delayed' || (!empty($ut['due_date']) && $ut['due_date'] < $todayStr && $ut['status'] !== 'Completed')) {
        $delayedCount++;
    }
}

$pageTitle = $pageTitle ?? 'My Assigned Tasks';
$themeClass = $themeClass ?? 'theme-arjay';
$viewActivityBase = $viewActivityBase ?? (BASE_URL . '/' . $role . '/view-activity.php');
$allActivitiesBase = $allActivitiesBase ?? (BASE_URL . '/' . $role . '/activities.php');

$facultyProposalBreakdown = null;
if ($isPH && $facultyFilter > 0 && function_exists('getFacultyCreatedProposalBreakdown')) {
    $facultyProposalBreakdown = getFacultyCreatedProposalBreakdown($db, $facultyFilter);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($pageTitle) ?> – STI Activity System</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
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
<style>
  body, body * {
    font-family: 'Plus Jakarta Sans', sans-serif !important;
  }
  .task-metric-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 16px;
    margin-bottom: 24px;
  }
  .task-metric-card {
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 16px 20px;
    box-shadow: var(--shadow-sm);
    display: flex;
    flex-direction: column;
    gap: 6px;
  }
  .task-metric-card .title {
    font-size: 0.78rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--text-muted);
  }
  .task-metric-card .val {
    font-size: 1.6rem;
    font-weight: 800;
    color: var(--text-main);
    line-height: 1.1;
  }
  /* Contributor Submitted Proposal Breakdown Cards (Program Head filtered faculty view) */
  .contrib-prop-section {
    margin-bottom: 20px;
  }
  .contrib-prop-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 10px;
  }
  .contrib-prop-title {
    font-size: 0.78rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--text-muted);
    display: flex;
    align-items: center;
    gap: 6px;
  }
  .contrib-prop-note {
    font-size: 0.75rem;
    font-weight: 600;
    color: var(--text-muted);
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: 999px;
    padding: 3px 10px;
  }
  .contrib-prop-grid {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 10px;
    align-items: stretch;
  }
  @media (max-width: 1199.98px) {
    .contrib-prop-grid {
      grid-template-columns: repeat(3, minmax(0, 1fr));
    }
  }
  @media (max-width: 767.98px) {
    .contrib-prop-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
  }
  .contrib-prop-card {
    position: relative;
    background: var(--bg-card, #ffffff);
    border: 1px solid var(--border, #E2E8F0);
    border-radius: 12px;
    box-shadow: 0 1px 3px rgba(10, 22, 40, 0.04);
    padding: 12px 12px 13px;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    overflow: hidden;
    min-width: 0;
  }
  .contrib-prop-card::after {
    content: '';
    position: absolute;
    bottom: 0;
    left: 0;
    right: 0;
    height: 3px;
    pointer-events: none;
  }
  .contrib-prop-card.is-total::after {
    background: linear-gradient(90deg, #F59E0B 0%, #F59E0B 33.3%, #10B981 33.3%, #10B981 66.6%, #0284C7 66.6%, #0284C7 100%);
  }
  .contrib-prop-card.is-pending::after   { background: #F59E0B; }
  .contrib-prop-card.is-approved::after  { background: #10B981; }
  .contrib-prop-card.is-returned::after  { background: #F59E0B; }
  .contrib-prop-card.is-rejected::after  { background: #DC2626; }
  .contrib-prop-card.is-completed::after { background: #0284C7; }
  .contrib-prop-icon {
    width: 28px;
    height: 28px;
    border-radius: 7px;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 8px;
    flex-shrink: 0;
  }
  .contrib-prop-icon svg {
    width: 15px;
    height: 15px;
  }
  .contrib-prop-card.is-total .contrib-prop-icon     { background: rgba(2, 132, 199, 0.12); color: #0284C7; }
  .contrib-prop-card.is-pending .contrib-prop-icon   { background: rgba(245, 158, 11, 0.14); color: #D97706; }
  .contrib-prop-card.is-approved .contrib-prop-icon  { background: rgba(16, 185, 129, 0.14); color: #059669; }
  .contrib-prop-card.is-returned .contrib-prop-icon  { background: rgba(245, 158, 11, 0.14); color: #D97706; }
  .contrib-prop-card.is-rejected .contrib-prop-icon  { background: rgba(220, 38, 38, 0.12); color: #DC2626; }
  .contrib-prop-card.is-completed .contrib-prop-icon { background: rgba(2, 132, 199, 0.12); color: #0284C7; }
  [data-theme="dark"] .contrib-prop-card {
    background: #0F172A;
    border-color: rgba(255, 255, 255, 0.08);
  }
  [data-theme="dark"] .contrib-prop-card.is-total .contrib-prop-icon     { background: rgba(56, 189, 248, 0.15); color: #38BDF8; }
  [data-theme="dark"] .contrib-prop-card.is-pending .contrib-prop-icon   { background: rgba(251, 191, 36, 0.18); color: #FBBF24; }
  [data-theme="dark"] .contrib-prop-card.is-approved .contrib-prop-icon  { background: rgba(52, 211, 153, 0.15); color: #34D399; }
  [data-theme="dark"] .contrib-prop-card.is-returned .contrib-prop-icon  { background: rgba(251, 191, 36, 0.18); color: #FBBF24; }
  [data-theme="dark"] .contrib-prop-card.is-rejected .contrib-prop-icon  { background: rgba(239, 68, 68, 0.18); color: #F87171; }
  [data-theme="dark"] .contrib-prop-card.is-completed .contrib-prop-icon { background: rgba(56, 189, 248, 0.15); color: #38BDF8; }
  .contrib-prop-meta {
    font-size: 0.65rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: var(--text-muted);
    margin-bottom: 3px;
    line-height: 1.2;
  }
  .contrib-prop-val {
    font-size: 1.55rem;
    font-weight: 800;
    line-height: 1.1;
    color: var(--text-main);
    letter-spacing: -0.02em;
    margin-bottom: 2px;
  }
  .contrib-prop-label {
    font-size: 0.72rem;
    font-weight: 600;
    color: var(--text-muted);
    line-height: 1.25;
    width: 100%;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .tasks-table-card {
    background: var(--bg-card);
    border-radius: 14px;
    border: 1px solid var(--border);
    box-shadow: var(--shadow-sm);
    overflow: hidden;
  }
  .task-table {
    width: 100%;
    border-collapse: collapse;
  }
  .task-table th {
    padding: 12px 16px;
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--text-muted);
    border-bottom: 1px solid var(--border);
    background: var(--border-light, #F8FAFD);
    text-align: left;
  }
  [data-theme="dark"] .task-table th {
    background: rgba(255, 255, 255, 0.03);
  }
  .task-table td {
    padding: 14px 16px;
    border-bottom: 1px solid var(--border);
    font-size: 0.85rem;
    color: var(--text-main);
    vertical-align: middle;
  }
  .task-table tr:hover td {
    background: rgba(2, 132, 199, 0.02);
  }
  [data-theme="dark"] .task-table tr:hover td {
    background: rgba(255, 255, 255, 0.015);
  }
  .progress-bar-bg {
    width: 100%;
    max-width: 90px;
    height: 7px;
    background: var(--border);
    border-radius: 4px;
    overflow: hidden;
    display: inline-block;
    vertical-align: middle;
    margin-right: 6px;
  }
  .progress-bar-fill {
    height: 100%;
    background: var(--accent, #0284c7);
    border-radius: 4px;
    transition: width 0.25s ease;
  }
  .empty-state-box {
    text-align: center;
    padding: 56px 20px;
  }
  .task-status-select {
    font-size: 0.78rem;
    padding: 4px 8px;
    border-radius: 6px;
    border: 1px solid var(--border);
    background: var(--bg-card);
    color: var(--text-main);
    font-weight: 600;
    cursor: pointer;
  }
  .task-status-select:focus {
    outline: none;
    border-color: var(--accent, #0284c7);
  }
  .task-action-btns {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 6px;
  }
  /* Filter Bar Styling */
  .filter-card {
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 16px 20px;
    margin-bottom: 20px;
    box-shadow: var(--shadow-sm);
  }
  .filter-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 14px 16px;
    align-items: flex-end;
  }
  @media (max-width: 1024px) {
    .filter-grid {
      grid-template-columns: repeat(2, 1fr) !important;
    }
    .filter-group.filter-group-search,
    .filter-group[style*="grid-column: span 2"] {
      grid-column: span 2 !important;
    }
  }
  @media (max-width: 640px) {
    .filter-grid {
      grid-template-columns: 1fr !important;
    }
    .filter-group.filter-group-search,
    .filter-group[style*="grid-column: span 2"] {
      grid-column: span 1 !important;
    }
  }
  .filter-group {
    display: flex;
    flex-direction: column;
    gap: 5px;
  }
  .filter-group label {
    font-size: 0.72rem;
    font-weight: 700;
    color: var(--text-muted);
    text-transform: uppercase;
    letter-spacing: 0.4px;
    margin: 0;
  }
  .filter-group select,
  .filter-group input {
    height: 38px;
    padding: 6px 12px;
    font-size: 0.82rem;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--bg-card);
    color: var(--text-main);
    outline: none;
    width: 100%;
    box-sizing: border-box;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
  }
  .filter-group select:focus,
  .filter-group input:focus {
    border-color: var(--accent, #0284c7);
    box-shadow: 0 0 0 2px rgba(2, 132, 199, 0.15);
  }
  .tasks-table-wrap {
    overflow-x: auto;
    width: 100%;
  }
  @media (max-width: 767.98px) {
    .tasks-table-wrap {
      overflow-x: hidden !important;
    }
  }
</style>
</head>
<body class="<?= htmlspecialchars($themeClass) ?>">
<?php include __DIR__ . '/sidebar.php'; ?>
<div class="main-wrap">
  <header class="topbar">
    <div class="page-title"><?= htmlspecialchars($pageTitle) ?></div>
    <div class="topbar-right" style="display:flex;align-items:center;gap:10px;">
      <?php include __DIR__ . '/notification-topbar-widget.php'; ?>
      <?php include __DIR__ . '/topbar-profile.php'; ?>
    </div>
  </header>
  <div class="content">

    <?php if ($isPH && $facultyFilter > 0):
      $filteredFacLabel = $selectedFacultyInfo ? $selectedFacultyInfo['name'] : ('Faculty #' . $facultyFilter);
      $filteredFacDept  = !empty($selectedFacultyInfo['department']) ? (' (' . $selectedFacultyInfo['department'] . ')') : '';
      $clearFacultyHref = 'tasks.php' . ($currentView !== 'all' ? '?view=' . urlencode($currentView) : '');
    ?>
      <div id="activeFacultyTaskFilterBanner" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; padding:12px 16px; margin-bottom:18px; border-radius:10px; background:rgba(2, 132, 199, 0.08); border:1px solid rgba(2, 132, 199, 0.35);">
        <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
          <span style="font-size:1.15rem;">👤</span>
          <div>
            <div style="font-size:0.74rem; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; color:#0284c7;">
              Filtered Faculty Assignments
            </div>
            <div style="font-size:0.95rem; font-weight:700; color:var(--text-main);">
              Showing tasks assigned to: <span><?= htmlspecialchars($filteredFacLabel . $filteredFacDept) ?></span>
            </div>
          </div>
        </div>
        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
          <a href="<?= BASE_URL ?>/program_head/contributors.php" class="btn btn-outline btn-sm" style="text-decoration:none; font-weight:600;">
            &larr; Faculty Contributors
          </a>
          <a href="<?= htmlspecialchars($clearFacultyHref) ?>" id="clearFacultyFilterBtn" class="btn btn-primary btn-sm" style="text-decoration:none; font-weight:600;">
            ✕ Show All Faculty Tasks
          </a>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($isPH && $facultyFilter > 0 && is_array($facultyProposalBreakdown)):
      $propCards = [
          [
              'cls'   => 'is-total',
              'meta'  => 'ALL TIME',
              'val'   => (int)$facultyProposalBreakdown['total'],
              'label' => 'Created Proposals',
              'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>',
          ],
          [
              'cls'   => 'is-pending',
              'meta'  => 'IN REVIEW',
              'val'   => (int)$facultyProposalBreakdown['pending'],
              'label' => 'Pending Review',
              'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>',
          ],
          [
              'cls'   => 'is-approved',
              'meta'  => 'READY',
              'val'   => (int)$facultyProposalBreakdown['approved'],
              'label' => 'Approved',
              'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>',
          ],
          [
              'cls'   => 'is-returned',
              'meta'  => 'RETURNED',
              'val'   => (int)$facultyProposalBreakdown['returned'],
              'label' => 'Returned for Revision',
              'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>',
          ],
          [
              'cls'   => 'is-rejected',
              'meta'  => 'REJECTED',
              'val'   => (int)$facultyProposalBreakdown['rejected'],
              'label' => 'Rejected Proposals',
              'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"/>',
          ],
          [
              'cls'   => 'is-completed',
              'meta'  => 'FINISHED',
              'val'   => (int)$facultyProposalBreakdown['completed'],
              'label' => 'Completed',
              'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L21 12l-5.714 2.143L13 21l-2.286-6.857L5 12l5.714-2.143L13 3z"/>',
          ],
      ];
      $collabExtra = (int)($facultyProposalBreakdown['collaborated'] ?? 0);
    ?>
      <div class="contrib-prop-section" id="contributorProposalBreakdown">
        <div class="contrib-prop-header">
          <div class="contrib-prop-title">
            <span>📋</span>
            <span>Created Proposals Breakdown</span>
          </div>
          <span class="contrib-prop-note">
            Excludes private drafts<?= $collabExtra > 0 ? ' · +' . $collabExtra . ' Collab' : '' ?>
          </span>
        </div>
        <div class="contrib-prop-grid">
          <?php foreach ($propCards as $pc): ?>
            <div class="contrib-prop-card <?= htmlspecialchars($pc['cls']) ?>">
              <div class="contrib-prop-icon">
                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><?= $pc['icon'] ?></svg>
              </div>
              <div class="contrib-prop-meta"><?= htmlspecialchars($pc['meta']) ?></div>
              <div class="contrib-prop-val"><?= $pc['val'] ?></div>
              <div class="contrib-prop-label" title="<?= htmlspecialchars($pc['label']) ?>"><?= htmlspecialchars($pc['label']) ?></div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="contrib-prop-header" style="margin-bottom:10px;">
        <div class="contrib-prop-title">
          <span>🧩</span>
          <span>Assigned Tasks Summary</span>
        </div>
      </div>
    <?php endif; ?>

    <!-- Metric Cards -->
    <div class="task-metric-grid">
      <div class="task-metric-card">
        <div class="title">Total Assigned</div>
        <div class="val"><?= $totalCount ?></div>
      </div>
      <div class="task-metric-card">
        <div class="title">In Progress</div>
        <div class="val" style="color: #0284c7;"><?= $inProgressCount ?></div>
      </div>
      <div class="task-metric-card">
        <div class="title">Completed</div>
        <div class="val" style="color: #10b981;"><?= $completedCount ?></div>
      </div>
      <div class="task-metric-card">
        <div class="title">Delayed / Overdue</div>
        <div class="val" style="color: #ef4444;"><?= $delayedCount ?></div>
      </div>
    </div>

    <!-- View Switcher Tabs & Count -->
    <?php
      $buildTaskTabHref = static function (string $viewMode) use ($facultyFilter, $activityFilter, $statusFilter, $timingFilter, $searchFilter): string {
          $qp = ['view' => $viewMode];
          if ($facultyFilter > 0) $qp['faculty_id'] = $facultyFilter;
          if ($activityFilter > 0) $qp['activity_id'] = $activityFilter;
          if ($statusFilter !== '') $qp['status'] = $statusFilter;
          if ($timingFilter !== '') $qp['timing'] = $timingFilter;
          if ($searchFilter !== '') $qp['q'] = $searchFilter;
          return '?' . htmlspecialchars(http_build_query($qp), ENT_QUOTES);
      };
    ?>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;flex-wrap:wrap;gap:10px;">
      <div class="task-view-switcher" role="tablist" aria-label="Task View Modes" style="display:inline-flex;align-items:center;gap:6px;background:var(--bg-card);border:1px solid var(--border);padding:4px;border-radius:8px;">
        <a href="<?= $buildTaskTabHref('gantt') ?>" id="btnViewGantt" class="btn <?= $currentView === 'gantt' ? 'btn-primary' : 'btn-outline' ?> btn-sm" role="tab" aria-selected="<?= $currentView === 'gantt' ? 'true' : 'false' ?>" style="display:inline-flex;align-items:center;gap:4px;border-radius:6px;text-decoration:none;font-size:0.82rem;font-weight:600;">
          <span>📊</span> Gantt Timeline
        </a>
        <a href="<?= $buildTaskTabHref('table') ?>" id="btnViewTable" class="btn <?= $currentView === 'table' ? 'btn-primary' : 'btn-outline' ?> btn-sm" role="tab" aria-selected="<?= $currentView === 'table' ? 'true' : 'false' ?>" style="display:inline-flex;align-items:center;gap:4px;border-radius:6px;text-decoration:none;font-size:0.82rem;font-weight:600;">
          <span>📋</span> Task Records Table
        </a>
        <a href="<?= $buildTaskTabHref('all') ?>" id="btnViewAll" class="btn <?= $currentView === 'all' ? 'btn-primary' : 'btn-outline' ?> btn-sm" role="tab" aria-selected="<?= $currentView === 'all' ? 'true' : 'false' ?>" style="display:inline-flex;align-items:center;gap:4px;border-radius:6px;text-decoration:none;font-size:0.82rem;font-weight:600;">
          <span>🔀</span> All Views
        </a>
      </div>
      <div style="font-size:0.82rem;color:var(--text-muted);font-weight:600;">
        <span id="taskCountBadge"><?= count($tasks) ?> <?= count($tasks) === 1 ? 'task' : 'tasks' ?> listed</span>
      </div>
    </div>

    <!-- Filters -->
    <div class="filter-card">
      <form method="GET" class="filter-grid" id="myTasksFilterForm">
        <input type="hidden" name="view" id="filterViewMode" value="<?= htmlspecialchars($currentView) ?>">

        <?php if ($isPH && !empty($deptFacultyOptions)): ?>
          <div class="filter-group">
            <label for="filterFaculty">Faculty Member</label>
            <select name="faculty_id" id="filterFaculty" onchange="this.form.submit()">
              <option value="">All Faculty Members (<?= count($deptFacultyOptions) ?>)</option>
              <?php foreach ($deptFacultyOptions as $fOpt): ?>
                <option value="<?= (int)$fOpt['id'] ?>" <?= $facultyFilter === (int)$fOpt['id'] ? 'selected' : '' ?>>
                  <?= htmlspecialchars($fOpt['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
        <?php endif; ?>

        <?php if (!empty($activitiesList)): ?>
          <div class="filter-group">
            <label for="filterActivity">Activity</label>
            <select name="activity_id" id="filterActivity" onchange="this.form.submit()">
              <option value="">All Activities (<?= count($activitiesList) ?>)</option>
              <?php foreach ($activitiesList as $aId => $aTitle): ?>
                <option value="<?= $aId ?>" <?= $activityFilter === $aId ? 'selected' : '' ?>>
                  <?= htmlspecialchars(mb_strimwidth($aTitle, 0, 36, '...')) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
        <?php endif; ?>

        <div class="filter-group">
          <label for="filterStatus">Status</label>
          <select name="status" id="filterStatus" onchange="this.form.submit()">
            <option value="">All Statuses</option>
            <option value="Not Started" <?= $statusFilter === 'Not Started' ? 'selected' : '' ?>>Not Started</option>
            <option value="In Progress" <?= $statusFilter === 'In Progress' ? 'selected' : '' ?>>In Progress</option>
            <option value="Completed" <?= $statusFilter === 'Completed' ? 'selected' : '' ?>>Completed</option>
            <option value="Delayed" <?= $statusFilter === 'Delayed' ? 'selected' : '' ?>>Delayed</option>
          </select>
        </div>

        <div class="filter-group">
          <label for="filterTiming">Timing Indicator</label>
          <select name="timing" id="filterTiming" onchange="this.form.submit()">
            <option value="">All Timing Indicators</option>
            <option value="Completed" <?= $timingFilter === 'Completed' ? 'selected' : '' ?>>Completed</option>
            <option value="On Track" <?= $timingFilter === 'On Track' ? 'selected' : '' ?>>On Track</option>
            <option value="At Risk" <?= $timingFilter === 'At Risk' ? 'selected' : '' ?>>At Risk</option>
            <option value="Delayed" <?= $timingFilter === 'Delayed' ? 'selected' : '' ?>>Delayed</option>
          </select>
        </div>

        <div class="filter-group filter-group-search" <?= empty($activitiesList) ? 'style="grid-column: span 2;"' : '' ?>>
          <label for="filterSearch">Search Task, Activity, Role</label>
          <div style="display:flex;gap:8px;align-items:center;">
            <input type="text" name="q" id="filterSearch" placeholder="Type keyword to filter..." value="<?= htmlspecialchars($searchFilter) ?>" style="flex:1;">
            <button type="submit" class="btn btn-primary btn-sm" style="white-space:nowrap;padding:0 18px;height:38px;border-radius:8px;display:inline-flex;align-items:center;justify-content:center;font-weight:600;">Filter</button>
            <?php if ($searchFilter !== '' || $statusFilter !== '' || $timingFilter !== '' || $activityFilter > 0 || $facultyFilter > 0): ?>
              <a href="tasks.php<?= $currentView !== 'all' ? '?view=' . urlencode($currentView) : '' ?>" class="btn btn-outline btn-sm" style="white-space:nowrap;padding:0 14px;height:38px;border-radius:8px;display:inline-flex;align-items:center;justify-content:center;text-decoration:none;font-weight:600;">Reset</a>
            <?php endif; ?>
          </div>
        </div>
      </form>
    </div>

    <!-- Task Timeline (Gantt Visualization) -->
    <?php
    $ganttTasks = $tasks;
    $ganttSubtitle = $isPH
        ? (($facultyFilter > 0 && $selectedFacultyInfo)
            ? ('Assigned Tasks — ' . $selectedFacultyInfo['name'])
            : ('Department Activity Timeline — ' . ($userDept ?: 'Department')))
        : 'Personal Assigned Tasks Timeline';
    $ganttOptions = [
        'title'                 => 'Task Timeline (Gantt Visualization)',
        'subtitle'              => $ganttSubtitle,
        'viewActivityBase'      => $viewActivityBase,
        'emptyMessage'          => ($searchFilter !== '' || $statusFilter !== '' || $timingFilter !== '' || $activityFilter > 0 || $facultyFilter > 0) ? 'No task assignments matching the current filter criteria.' : ($isPH ? 'No department task assignments found.' : 'You currently have no tasks assigned to you across any activity proposals.'),
        'showNotice'            => true,
        'canManageDeliverables' => true,
        'currentView'           => $currentView
    ];
    include __DIR__ . '/gantt-timeline-component.php';
    ?>

    <!-- Table Card -->
    <div class="tasks-table-card" id="tableSection" <?= ($currentView === 'gantt') ? 'style="display:none;"' : '' ?>>
      <?php if (empty($tasks)): ?>
        <div class="empty-state-box">
          <div style="font-size: 2.6rem; margin-bottom: 10px;">📋</div>
          <h3 style="font-size: 1.15rem; margin-bottom: 6px; color: var(--text-main);">No Assigned Tasks Found</h3>
          <p style="color: var(--text-muted); font-size: 0.88rem; max-width: 440px; margin: 0 auto 16px;">
            <?= ($searchFilter !== '' || $statusFilter !== '' || $timingFilter !== '' || $activityFilter > 0 || $facultyFilter > 0) ? 'No assigned tasks match your current filter criteria.' : 'You currently have no tasks assigned to you across any activity proposals.' ?>
          </p>
          <a href="<?= htmlspecialchars($allActivitiesBase) ?>" class="btn btn-outline btn-sm">View Activities</a>
        </div>
      <?php else: ?>
        <div class="tasks-table-wrap">
          <table class="task-table">
            <thead>
              <tr>
                <th style="min-width: 220px;">Task &amp; Description</th>
                <th style="min-width: 180px;">Activity</th>
                <th style="min-width: 110px;">Deadline</th>
                <th style="min-width: 110px;">Timing</th>
                <th style="min-width: 130px;">Status</th>
                <th style="min-width: 120px;">Progress</th>
                <th style="text-align: right; min-width: 190px;">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php
                // When filtering by a specific faculty member, show all their matching rows on one table
                // so visible rows strictly match the top "Total Assigned" / "tasks listed" summary count.
                $mtTotalTasks = count($tasks);
                $mtPerPage = ($isPH && $facultyFilter > 0) ? max(10, $mtTotalTasks) : 10;
                $mtTotalPages = max(1, (int)ceil($mtTotalTasks / $mtPerPage));
                $mtPage = max(1, min((int)($_GET['page'] ?? 1), $mtTotalPages));
                $paginatedMyTasks = array_slice($tasks, ($mtPage - 1) * $mtPerPage, $mtPerPage);
                foreach ($paginatedMyTasks as $t): 
                $tTitle = ($t['task_title'] ?? '') ?: ($t['assigned_task'] ?? 'Untitled Task');
                $tDesc  = ($t['task_description'] ?? '') ?: ($t['contribution_desc'] ?? '');
                $tDue   = !empty($t['due_date']) ? date('M j, Y', strtotime($t['due_date'])) : 'No deadline';
                $timing = calculateTaskTiming($t['status'], $t['due_date'] ?? null);
                $pct    = max(0, min(100, (int)($t['completion_pct'] ?? 0)));
                $viewUrl = $viewActivityBase . "?id=" . (int)$t['activity_id'] . "#task-row-" . (int)$t['id'];
                $tStatus = in_array($t['status'], ['Not Started', 'In Progress', 'Completed', 'Delayed'], true) ? $t['status'] : 'Not Started';
              ?>
                <tr id="task-row-<?= (int)$t['id'] ?>">
                  <td>
                    <div style="font-weight: 700; color: var(--text-main); margin-bottom: 2px;">
                      <?= htmlspecialchars($tTitle) ?>
                    </div>
                    <?php if ($tDesc !== ''): ?>
                      <div style="font-size: 0.78rem; color: var(--text-muted); max-width: 320px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?= htmlspecialchars($tDesc) ?>">
                        <?= htmlspecialchars($tDesc) ?>
                      </div>
                    <?php endif; ?>
                    <div style="display:flex;gap:6px;align-items:center;margin-top:3px;flex-wrap:wrap;">
                      <?php if (!empty($t['committee'])): ?>
                        <span class="badge badge-secondary" style="font-size:0.68rem;"><?= htmlspecialchars($t['committee']) ?></span>
                      <?php endif; ?>
                      <?php if (!empty($t['role_in_event'])): ?>
                        <span style="font-size: 0.72rem; color: var(--text-muted);">
                          Role: <span style="font-weight: 600;"><?= htmlspecialchars($t['role_in_event']) ?></span>
                        </span>
                      <?php endif; ?>
                    </div>
                  </td>
                  <td>
                    <div style="font-weight: 600; color: var(--text-main);">
                      <a href="<?= htmlspecialchars($viewUrl) ?>" style="color:inherit;text-decoration:none;" class="hover-underline">
                        <?= htmlspecialchars($t['activity_title']) ?>
                      </a>
                    </div>
                    <div style="font-size: 0.75rem; color: var(--text-muted);">
                      Lead: <?= htmlspecialchars($t['leader_name'] ?? 'Faculty Leader') ?>
                    </div>
                    <?php if (!empty($t['assigned_to_name']) && ($user['role'] ?? '') === 'program_head'): ?>
                      <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 2px;">
                        Assigned: <strong style="color: var(--text-main);"><?= htmlspecialchars($t['assigned_to_name']) ?></strong>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <span style="font-size: 0.82rem; font-weight: 600;">
                      <?= htmlspecialchars($tDue) ?>
                    </span>
                  </td>
                  <td>
                    <?= $timing['badge'] ?>
                  </td>
                  <td>
                    <select class="task-status-select" onchange="updateTaskStatus(<?= (int)$t['id'] ?>, <?= (int)$t['activity_id'] ?>, this.value)">
                      <option value="Not Started" <?= $tStatus === 'Not Started' ? 'selected' : '' ?>>Not Started</option>
                      <option value="In Progress" <?= $tStatus === 'In Progress' ? 'selected' : '' ?>>In Progress</option>
                      <option value="Completed" <?= $tStatus === 'Completed' ? 'selected' : '' ?>>Completed</option>
                      <option value="Delayed" <?= $tStatus === 'Delayed' ? 'selected' : '' ?>>Delayed</option>
                    </select>
                  </td>
                  <td>
                    <div class="progress-bar-bg">
                      <div class="progress-bar-fill" style="width: <?= $pct ?>%;"></div>
                    </div>
                    <span style="font-size: 0.76rem; font-weight: 700; color: var(--text-main);"><?= $pct ?>%</span>
                  </td>
                  <td style="text-align: right;">
                    <div class="task-action-btns">
                      <button type="button" class="btn btn-outline btn-sm" style="padding: 4px 8px; font-size: 0.75rem;" onclick="openDeliverablesModal(<?= (int)$t['id'] ?>, <?= (int)$t['activity_id'] ?>, '<?= htmlspecialchars(addslashes($tTitle), ENT_QUOTES) ?>')">
                        📁 Deliverables
                      </button>
                      <a href="<?= htmlspecialchars($viewUrl) ?>" class="btn btn-outline btn-sm" style="padding: 4px 8px; font-size: 0.75rem;">
                        View →
                      </a>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?= function_exists('renderTaskPaginationBar') ? renderTaskPaginationBar($mtTotalTasks, $mtPage, $mtPerPage, $_GET) : '' ?>
      <?php endif; ?>
    </div>

  </div>
</div>

<!-- Deliverables & Progress Modal -->
<div id="deliverablesModal" style="display:none;position:fixed;top:0;left:0;width:100vw;height:100vh;background:rgba(15,23,42,0.6);z-index:9999;align-items:center;justify-content:center;padding:16px;box-sizing:border-box;">
  <div style="background:var(--bg-card);border-radius:14px;border:1px solid var(--border);box-shadow:var(--shadow-lg);width:100%;max-width:560px;max-height:90vh;display:flex;flex-direction:column;overflow:hidden;">
    <div style="display:flex;align-items:center;justify-content:space-between;padding:16px 20px;border-bottom:1px solid var(--border);">
      <div style="display:flex;align-items:center;gap:8px;">
        <span style="font-size:1.1rem;">📁</span>
        <h3 id="delivModalTaskTitle" style="margin:0;font-size:1.05rem;font-weight:700;color:var(--text-main);">Task Deliverables</h3>
      </div>
      <button type="button" onclick="closeDeliverablesModal()" style="border:none;background:transparent;font-size:1.3rem;color:var(--text-muted);cursor:pointer;line-height:1;">&times;</button>
    </div>
    
    <div style="padding:20px;overflow-y:auto;display:flex;flex-direction:column;gap:18px;">
      <!-- Existing Deliverables Section -->
      <div>
        <div style="font-size:0.75rem;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;color:var(--text-muted);margin-bottom:8px;">Submitted Deliverables</div>
        <div id="delivListContainer" style="font-size:0.85rem;color:var(--text-muted);">
          Loading deliverables...
        </div>
      </div>

      <hr style="border:0;border-top:1px solid var(--border);margin:0;">

      <!-- Upload New Deliverable Form -->
      <form id="uploadDeliverableForm" onsubmit="submitDeliverableUpload(event)">
        <input type="hidden" id="modalTaskId" name="task_id" value="">
        <input type="hidden" id="modalActivityId" name="activity_id" value="">
        
        <div style="font-size:0.75rem;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;color:var(--text-muted);margin-bottom:8px;">Submit New Deliverable</div>
        
        <div id="delivUploadError" style="display:none;padding:10px 14px;border-radius:8px;background:rgba(239,68,68,0.12);border:1px solid rgba(239,68,68,0.3);color:#dc2626;font-size:0.82rem;margin-bottom:12px;"></div>

        <div style="margin-bottom:12px;">
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;color:var(--text-main);">Deliverable File (PDF, Word, Excel, PNG, JPG, ZIP)</label>
          <input type="file" id="modalFileInput" name="deliverable_file" required class="form-control" style="font-size:0.82rem;">
        </div>

        <div style="margin-bottom:14px;">
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;color:var(--text-main);">Notes / Description (Optional)</label>
          <textarea id="modalNotesInput" name="notes" rows="2" class="form-control" placeholder="Add any comments or context about this deliverable…" style="font-size:0.82rem;"></textarea>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;">
          <button type="button" class="btn btn-outline btn-sm" onclick="closeDeliverablesModal()">Cancel</button>
          <button type="submit" id="delivSubmitBtn" class="btn btn-primary btn-sm">Upload Deliverable</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
  // Status Update via AJAX
  async function updateTaskStatus(taskId, activityId, newStatus) {
    try {
      const res = await fetch('<?= BASE_URL ?>/api/task-assignment.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'update_status',
          activity_id: activityId,
          id: taskId,
          status: newStatus
        })
      });
      const data = await res.json();
      if (data && data.success) {
        // Success feedback
        window.location.reload();
      } else {
        await alert(data.error || 'Failed to update task status.');
        window.location.reload();
      }
    } catch (err) {
      await alert('Network error while updating task status.');
      window.location.reload();
    }
  }

  // Deliverables Modal
  function openDeliverablesModal(taskId, activityId, taskTitle) {
    document.getElementById('modalTaskId').value = taskId;
    document.getElementById('modalActivityId').value = activityId;
    document.getElementById('delivModalTaskTitle').textContent = taskTitle || 'Task Deliverables';
    document.getElementById('modalFileInput').value = '';
    document.getElementById('modalNotesInput').value = '';
    document.getElementById('delivUploadError').style.display = 'none';
    document.getElementById('deliverablesModal').style.display = 'flex';
    loadDeliverables(taskId);
  }

  function closeDeliverablesModal() {
    document.getElementById('deliverablesModal').style.display = 'none';
  }

  async function loadDeliverables(taskId) {
    const container = document.getElementById('delivListContainer');
    container.innerHTML = '<div style="padding:10px 0;text-align:center;color:var(--text-muted);">Loading deliverables…</div>';
    try {
      const res = await fetch('<?= BASE_URL ?>/api/task-deliverables.php?action=list&task_id=' + taskId);
      const data = await res.json();
      if (!data || !data.success || !data.deliverables || data.deliverables.length === 0) {
        container.innerHTML = '<div style="padding:10px 0;color:var(--text-muted);font-style:italic;">No deliverables submitted yet for this task.</div>';
        return;
      }
      let html = '<div style="display:flex;flex-direction:column;gap:8px;">';
      data.deliverables.forEach(d => {
        const badgeColor = d.review_status === 'approved' ? '#10b981' : (d.review_status === 'returned_for_improvement' ? '#ef4444' : '#f59e0b');
        const badgeText = d.review_status === 'approved' ? 'Approved' : (d.review_status === 'returned_for_improvement' ? 'Returned' : 'Pending Review');
        html += `
          <div style="background:var(--bg-base);border:1px solid var(--border);border-radius:8px;padding:10px 12px;display:flex;align-items:center;justify-content:space-between;gap:12px;">
            <div style="min-width:0;flex:1;">
              <div style="font-weight:600;color:var(--text-main);font-size:0.84rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                <a href="${d.download_url}" target="_blank" style="color:var(--accent,#0284c7);text-decoration:none;">📄 ${escapeHtml(d.file_name)}</a>
              </div>
              <div style="font-size:0.72rem;color:var(--text-muted);margin-top:2px;">
                Uploaded ${escapeHtml(d.uploaded_at)} ${d.review_notes ? '• Notes: ' + escapeHtml(d.review_notes) : ''}
              </div>
            </div>
            <div>
              <span class="badge" style="background:${badgeColor};color:#fff;font-size:0.68rem;padding:3px 7px;border-radius:6px;">${badgeText}</span>
            </div>
          </div>
        `;
      });
      html += '</div>';
      container.innerHTML = html;
    } catch (e) {
      container.innerHTML = '<div style="padding:10px 0;color:#ef4444;">Failed to load deliverables.</div>';
    }
  }

  async function submitDeliverableUpload(e) {
    e.preventDefault();
    const btn = document.getElementById('delivSubmitBtn');
    const err = document.getElementById('delivUploadError');
    err.style.display = 'none';
    btn.disabled = true;
    btn.textContent = 'Uploading…';

    try {
      const form = document.getElementById('uploadDeliverableForm');
      const formData = new FormData(form);
      formData.append('action', 'upload');

      const res = await fetch('<?= BASE_URL ?>/api/task-deliverables.php', {
        method: 'POST',
        body: formData
      });
      const data = await res.json();
      if (data && data.success) {
        loadDeliverables(document.getElementById('modalTaskId').value);
        document.getElementById('modalFileInput').value = '';
        document.getElementById('modalNotesInput').value = '';
        btn.textContent = 'Uploaded ✓';
        setTimeout(() => {
          btn.disabled = false;
          btn.textContent = 'Upload Deliverable';
        }, 1200);
      } else {
        err.textContent = data.error || 'Failed to upload deliverable.';
        err.style.display = 'block';
        btn.disabled = false;
        btn.textContent = 'Upload Deliverable';
      }
    } catch (error) {
      err.textContent = 'Network error while uploading deliverable.';
      err.style.display = 'block';
      btn.disabled = false;
      btn.textContent = 'Upload Deliverable';
    }
  }

  function escapeHtml(str) {
    if (!str) return '';
    return String(str).replace(/[&<>"']/g, function(m) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m];
    });
  }

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') closeDeliverablesModal();
  });
  document.getElementById('deliverablesModal')?.addEventListener('click', (e) => {
    if (e.target.id === 'deliverablesModal') closeDeliverablesModal();
  });

  // Switch Task View Modes (Gantt, Table, All)
  function switchTaskView(viewMode, ev, shouldScroll = false) {
    if (ev && typeof ev.preventDefault === 'function') ev.preventDefault();

    const ganttSection = document.getElementById('ganttSection');
    const tableSection = document.getElementById('tableSection');
    const btnGantt = document.getElementById('btnViewGantt');
    const btnTable = document.getElementById('btnViewTable');
    const btnAll = document.getElementById('btnViewAll');
    const filterInput = document.getElementById('filterViewMode');

    if (!ganttSection || !tableSection) return;

    if (!['gantt', 'table', 'all'].includes(viewMode)) {
      viewMode = 'all';
    }

    if (viewMode === 'gantt') {
      ganttSection.style.display = 'block';
      tableSection.style.display = 'none';
      if (shouldScroll) {
        ganttSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    } else if (viewMode === 'table') {
      ganttSection.style.display = 'none';
      tableSection.style.display = 'block';
      if (shouldScroll) {
        tableSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    } else {
      ganttSection.style.display = 'block';
      tableSection.style.display = 'block';
    }

    // Toggle active button classes
    const buttons = [
      { btn: btnGantt, mode: 'gantt' },
      { btn: btnTable, mode: 'table' },
      { btn: btnAll, mode: 'all' }
    ];

    buttons.forEach(item => {
      if (!item.btn) return;
      if (item.mode === viewMode) {
        item.btn.classList.add('btn-primary');
        item.btn.classList.remove('btn-outline');
        item.btn.setAttribute('aria-selected', 'true');
      } else {
        item.btn.classList.remove('btn-primary');
        item.btn.classList.add('btn-outline');
        item.btn.setAttribute('aria-selected', 'false');
      }
    });

    if (filterInput) filterInput.value = viewMode;

    try {
      localStorage.setItem('task_view_mode', viewMode);
    } catch (e) {}

    // Update URL query state cleanly without full reload
    if (window.history && window.history.replaceState) {
      const url = new URL(window.location.href);
      if (viewMode === 'all') {
        url.searchParams.delete('view');
      } else {
        url.searchParams.set('view', viewMode);
      }
      window.history.replaceState({}, '', url.toString());
    }
  }

  document.addEventListener('DOMContentLoaded', () => {
    const urlParams = new URLSearchParams(window.location.search);
    const paramView = urlParams.get('view');
    const hash = window.location.hash.toLowerCase();

    let activeMode = '<?= $currentView ?>';

    if (paramView && ['gantt', 'table', 'all'].includes(paramView)) {
      activeMode = paramView;
    } else if (hash.startsWith('#task-row-') || hash === '#tablesection' || hash === '#table') {
      activeMode = 'table';
    } else if (hash === '#ganttsection' || hash === '#gantt') {
      activeMode = 'gantt';
    } else {
      try {
        const saved = localStorage.getItem('task_view_mode');
        if (saved && ['gantt', 'table', 'all'].includes(saved)) {
          activeMode = saved;
        }
      } catch (e) {}
    }

    switchTaskView(activeMode, null, false);

    document.getElementById('btnViewGantt')?.addEventListener('click', (e) => switchTaskView('gantt', e, true));
    document.getElementById('btnViewTable')?.addEventListener('click', (e) => switchTaskView('table', e, true));
    document.getElementById('btnViewAll')?.addEventListener('click', (e) => switchTaskView('all', e, true));

    window.addEventListener('hashchange', () => {
      const h = window.location.hash.toLowerCase();
      if (h === '#ganttsection' || h === '#gantt') {
        switchTaskView('gantt', null, true);
      } else if (h === '#tablesection' || h === '#table' || h.startsWith('#task-row-')) {
        switchTaskView('table', null, true);
      }
    });
  });
</script>
</body>
</html>
