<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('admin2');
$user = currentUser();
$db   = getDB();
if (function_exists('ensureManpowerMonitoringColumns')) {
    ensureManpowerMonitoringColumns($db);
}

$search        = sanitize($_GET['q'] ?? '');
$statusFilter  = sanitize($_GET['status'] ?? '');
$monitorFilter = sanitize($_GET['monitor'] ?? '');
$eventIdFilter = (int)($_GET['activity_id'] ?? 0);

// Fetch approved & completed activities visible to Events Committee Head
$where = buildAdmin2VisibleActivitySql((int)$user['id'], 'a') . " AND a.status IN ('approved', 'completed')";
$params = [];
if (function_exists('hasActivityArchiveColumn') && hasActivityArchiveColumn($db)) {
    $where .= " AND (a.is_archived IS NULL OR a.is_archived = 0)";
}
if ($search !== '') {
    $where .= " AND (a.title LIKE ? OR u.name LIKE ? OR a.venue LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}
if (in_array($statusFilter, ['approved', 'completed'], true)) {
    $where .= " AND a.status = ?";
    $params[] = $statusFilter;
}
if ($eventIdFilter > 0) {
    $where .= " AND a.id = ?";
    $params[] = $eventIdFilter;
}

$actStmt = $db->prepare("
    SELECT a.id, a.title, a.status, a.event_date, a.end_date, a.venue, a.source, u.name AS proponent_name
    FROM activities a
    JOIN users u ON a.faculty_id = u.id
    WHERE {$where}
    ORDER BY COALESCE(a.event_date, a.updated_at) DESC, a.id DESC
");
$actStmt->execute($params);
$rawActivities = $actStmt->fetchAll(PDO::FETCH_ASSOC);

$actIds = array_map(static fn($r) => (int)$r['id'], $rawActivities);
$tasksByAct = [];
$manpowerByAct = [];

if (!empty($actIds)) {
    $ph = implode(',', array_fill(0, count($actIds), '?'));

    $ftStmt = $db->prepare("
        SELECT ft.*, u.name AS assigned_user_name
        FROM faculty_tasks ft
        LEFT JOIN users u ON ft.assigned_user_id = u.id
        WHERE ft.activity_id IN ({$ph})
        ORDER BY ft.id ASC
    ");
    $ftStmt->execute($actIds);
    foreach ($ftStmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $tasksByAct[(int)$t['activity_id']][] = $t;
    }

    $mpStmt = $db->prepare("
        SELECT *
        FROM manpower
        WHERE activity_id IN ({$ph})
        ORDER BY id ASC
    ");
    $mpStmt->execute($actIds);
    foreach ($mpStmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $manpowerByAct[(int)$m['activity_id']][] = $m;
    }
}

// Build event cards & global KPI totals
$eventsList = [];
$totalTasks = 0;
$verifiedTasks = 0;
$totalPersonnel = 0;
$ratedPersonnel = 0;
$needsAttentionCount = 0;

foreach ($rawActivities as $act) {
    $aid = (int)$act['id'];
    $evTasks = $tasksByAct[$aid] ?? [];
    $evManpower = $manpowerByAct[$aid] ?? [];

    // Skip events with neither tasks nor personnel unless explicitly filtered by ID
    if (empty($evTasks) && empty($evManpower) && $eventIdFilter !== $aid) {
        continue;
    }

    $evTasksDone = 0;
    $evPending = 0;
    foreach ($evTasks as $t) {
        $totalTasks++;
        $vs = $t['verification_status'] ?? (($t['status'] ?? '') === 'Completed' ? 'verified_correct' : 'pending');
        if ($vs === 'verified_correct') {
            $verifiedTasks++;
            $evTasksDone++;
        } else {
            $evPending++;
            $needsAttentionCount++;
        }
    }

    $evPersonnelRated = 0;
    foreach ($evManpower as $m) {
        $totalPersonnel++;
        $hasRating = isset($m['performance_rating']) && $m['performance_rating'] !== null;
        $fs = $m['fulfillment_status'] ?? 'pending';
        if ($hasRating && $fs !== 'pending') {
            $ratedPersonnel++;
            $evPersonnelRated++;
        } else {
            $evPending++;
            $needsAttentionCount++;
        }
    }

    if ($monitorFilter === 'pending' && $evPending === 0) {
        continue;
    }
    if ($monitorFilter === 'completed' && $evPending > 0) {
        continue;
    }

    $act['tasks'] = $evTasks;
    $act['manpower'] = $evManpower;
    $act['tasks_verified_count'] = $evTasksDone;
    $act['personnel_rated_count'] = $evPersonnelRated;
    $act['pending_count'] = $evPending;
    $eventsList[] = $act;
}

// Dropdown list of all visible approved/completed events for quick jump
$jumpStmt = $db->prepare("
    SELECT a.id, a.title, a.event_date
    FROM activities a
    WHERE " . buildAdmin2VisibleActivitySql((int)$user['id'], 'a') . "
      AND a.status IN ('approved', 'completed')
    ORDER BY COALESCE(a.event_date, a.updated_at) DESC, a.id DESC
    LIMIT 60
");
$jumpStmt->execute();
$jumpEvents = $jumpStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Task Monitoring – STI Activity System</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
  <style>
    body, body *, h1, h2, h3, h4, .page-title, .card-header h2, .btn, .badge, .form-control, label, select, input {
      font-family: 'Plus Jakarta Sans', sans-serif !important;
    }
    .tm-kpi-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
      gap: 14px;
      margin-bottom: 20px;
    }
    .tm-kpi-card {
      background: var(--bg-card);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 16px 18px;
      box-shadow: var(--shadow-sm);
    }
    .tm-kpi-label {
      font-size: 0.76rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      color: var(--text-muted);
      margin-bottom: 6px;
    }
    .tm-kpi-val {
      font-size: 1.55rem;
      font-weight: 800;
      color: var(--text-main);
      line-height: 1.15;
    }
    .tm-kpi-sub {
      font-size: 0.76rem;
      color: var(--text-muted);
      margin-top: 4px;
    }
    .tm-event-card {
      margin-bottom: 22px;
      overflow: hidden;
    }
    .tm-event-header {
      background: linear-gradient(135deg, rgba(0, 56, 118, 0.06) 0%, rgba(2, 132, 199, 0.06) 100%);
      border-bottom: 1px solid var(--border);
      padding: 16px 20px;
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      flex-wrap: wrap;
      gap: 12px;
    }
    .tm-event-title {
      font-size: 1.05rem;
      font-weight: 800;
      color: var(--text-main);
      text-decoration: none;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .tm-event-title:hover {
      color: #0284c7;
    }
    .tm-event-meta {
      font-size: 0.8rem;
      color: var(--text-muted);
      margin-top: 5px;
      display: flex;
      flex-wrap: wrap;
      gap: 12px;
    }
    .tm-section-bar {
      padding: 11px 20px;
      background: var(--bg-base);
      border-top: 1px solid var(--border);
      border-bottom: 1px solid var(--border);
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 8px;
      font-size: 0.82rem;
      font-weight: 700;
      color: var(--text-main);
    }
    .tm-table {
      width: 100%;
      border-collapse: collapse;
    }
    .tm-table th, .tm-table td {
      padding: 11px 16px;
      text-align: left;
      border-bottom: 1px solid var(--border);
      vertical-align: middle;
    }
    .tm-table th {
      font-size: 0.72rem;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      color: var(--text-muted);
      font-weight: 700;
      background: var(--bg-card);
    }
    .tm-table tr:last-child td {
      border-bottom: none;
    }
    .tm-empty-note {
      padding: 14px 20px;
      font-size: 0.82rem;
      color: var(--text-muted);
    }
    .filters select.form-control {
      width: auto !important;
      min-width: 12.5rem !important;
      max-width: min(24rem, 100%) !important;
    }
    .filters input.form-control {
      width: auto !important;
      min-width: 14rem !important;
      max-width: min(26rem, 100%) !important;
    }
  </style>
</head>
<body class="theme-ian">
  <?php include __DIR__ . '/../includes/sidebar.php'; ?>
  <div class="main-wrap">
    <header class="topbar">
      <div class="page-title">Task Monitoring</div>
      <div class="topbar-right" style="display:flex;align-items:center;gap:10px;">
        <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
        <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
      </div>
    </header>

    <div class="content">
      <!-- KPI Summary -->
      <div class="tm-kpi-grid">
        <div class="tm-kpi-card">
          <div class="tm-kpi-label">Events Monitored</div>
          <div class="tm-kpi-val"><?= count($eventsList) ?></div>
          <div class="tm-kpi-sub">Approved &amp; completed events</div>
        </div>
        <div class="tm-kpi-card">
          <div class="tm-kpi-label">Faculty Tasks Verified</div>
          <div class="tm-kpi-val" style="color:#059669;"><?= $verifiedTasks ?> / <?= $totalTasks ?></div>
          <div class="tm-kpi-sub">Confirmed done correctly</div>
        </div>
        <div class="tm-kpi-card">
          <div class="tm-kpi-label">Personnel Rated</div>
          <div class="tm-kpi-val" style="color:#0284c7;"><?= $ratedPersonnel ?> / <?= $totalPersonnel ?></div>
          <div class="tm-kpi-sub">People &amp; Manpower performance</div>
        </div>
        <div class="tm-kpi-card">
          <div class="tm-kpi-label">Pending Monitoring</div>
          <div class="tm-kpi-val" style="color:<?= $needsAttentionCount > 0 ? '#d97706' : '#059669' ?>;"><?= $needsAttentionCount ?></div>
          <div class="tm-kpi-sub">Items awaiting verification/rating</div>
        </div>
      </div>

      <!-- Filters -->
      <form method="GET" class="filters" style="margin-bottom:20px;">
        <input type="text" name="q" class="form-control" placeholder="Search event, venue, or proponent…" value="<?= htmlspecialchars($search) ?>" style="flex:1 1 16rem; min-width:min(100%, 14rem); max-width:24rem;">
        <select name="activity_id" class="form-control" style="flex:1 1 15rem; min-width:min(100%, 14rem); max-width:22rem;">
          <option value="">Jump to Specific Event…</option>
          <?php foreach ($jumpEvents as $je): ?>
            <option value="<?= (int)$je['id'] ?>" <?= $eventIdFilter === (int)$je['id'] ? 'selected' : '' ?>>
              <?= htmlspecialchars($je['title']) ?><?= $je['event_date'] ? ' (' . date('M j', strtotime($je['event_date'])) . ')' : '' ?>
            </option>
          <?php endforeach; ?>
        </select>
        <select name="status" class="form-control" style="flex:0 1 11.5rem; min-width:min(100%, 10rem);">
          <option value="">All Event Statuses</option>
          <option value="approved" <?= $statusFilter === 'approved' ? 'selected' : '' ?>>Approved</option>
          <option value="completed" <?= $statusFilter === 'completed' ? 'selected' : '' ?>>Completed</option>
        </select>
        <select name="monitor" class="form-control" style="flex:0 1 13rem; min-width:min(100%, 11rem);">
          <option value="">All Monitoring States</option>
          <option value="pending" <?= $monitorFilter === 'pending' ? 'selected' : '' ?>>Has Pending Items</option>
          <option value="completed" <?= $monitorFilter === 'completed' ? 'selected' : '' ?>>Fully Verified &amp; Rated</option>
        </select>
        <button type="submit" class="btn btn-primary">Filter</button>
        <?php if ($search !== '' || $statusFilter !== '' || $monitorFilter !== '' || $eventIdFilter > 0): ?>
          <a href="task-monitoring.php" class="btn btn-outline">Clear</a>
        <?php endif; ?>
      </form>

      <?php if (empty($eventsList)): ?>
        <div class="card">
          <div class="card-body" style="text-align:center; padding:48px 20px; color:var(--text-muted);">
            <div style="font-size:2.2rem; margin-bottom:10px;">📋</div>
            <strong style="display:block; font-size:1rem; color:var(--text-main); margin-bottom:6px;">No Events With Assigned Tasks or Personnel Found</strong>
            <span style="font-size:0.86rem;">Approved and completed events with Faculty Tasks or People &amp; Manpower entries will appear here grouped by event.</span>
          </div>
        </div>
      <?php else: ?>
        <?php foreach ($eventsList as $ev):
          $aid = (int)$ev['id'];
          $evTasks = $ev['tasks'];
          $evManpower = $ev['manpower'];
          $evDateStr = $ev['event_date'] ? date('M j, Y', strtotime($ev['event_date'])) : 'Date TBD';
          $isComp = ($ev['status'] === 'completed');
        ?>
          <div class="card tm-event-card" id="event-card-<?= $aid ?>">
            <div class="tm-event-header">
              <div>
                <a href="<?= BASE_URL ?>/admin2/view-activity.php?id=<?= $aid ?>" class="tm-event-title">
                  <span>🎯 <?= htmlspecialchars($ev['title']) ?></span>
                  <span class="badge <?= $isComp ? 'badge-success' : 'badge-primary' ?>" style="font-size:0.7rem;">
                    <?= $isComp ? 'Completed' : 'Approved' ?>
                  </span>
                </a>
                <div class="tm-event-meta">
                  <span>📅 <?= htmlspecialchars($evDateStr) ?></span>
                  <span>📍 <?= htmlspecialchars($ev['venue'] ?: 'Venue TBD') ?></span>
                  <span>👤 Lead: <?= htmlspecialchars($ev['proponent_name']) ?></span>
                </div>
              </div>
              <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                <span class="badge badge-secondary" style="font-size:0.74rem;">
                  Tasks: <?= (int)$ev['tasks_verified_count'] ?>/<?= count($evTasks) ?> verified
                </span>
                <span class="badge badge-info" style="font-size:0.74rem;">
                  Personnel: <?= (int)$ev['personnel_rated_count'] ?>/<?= count($evManpower) ?> rated
                </span>
                <a href="<?= BASE_URL ?>/admin2/view-activity.php?id=<?= $aid ?>" class="btn btn-outline btn-xs" style="padding:5px 10px; font-size:0.76rem;">
                  View Activity
                </a>
              </div>
            </div>

            <!-- Section 1: Faculty & Assigned Task Verification -->
            <div class="tm-section-bar">
              <span>✅ Faculty &amp; Assigned Task Verification</span>
              <span class="badge badge-primary" style="font-size:0.7rem;"><?= count($evTasks) ?> Task<?= count($evTasks) === 1 ? '' : 's' ?></span>
            </div>
            <?php if (empty($evTasks)): ?>
              <div class="tm-empty-note">No separate Faculty Tasks encoded for this event.</div>
            <?php else: ?>
              <div class="table-wrap" style="margin:0; border:none;">
                <table class="tm-table">
                  <thead>
                    <tr>
                      <th style="width:22%;">Assigned Person</th>
                      <th style="width:26%;">Task &amp; Committee</th>
                      <th style="width:20%;">Verification Status</th>
                      <th style="width:22%;">Fulfillment Rating &amp; Remarks</th>
                      <th style="width:10%; text-align:right;">Action</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($evTasks as $t):
                      $tId = (int)$t['id'];
                      $tPerson = $t['assigned_user_name'] ?: ($t['faculty_name'] ?: 'Assigned Member');
                      $tRole = $t['role_in_event'] ?: 'Task Assignee';
                      $tTitle = $t['task_title'] ?: ($t['assigned_task'] ?: 'Assigned Task');
                      $tComm = $t['committee'] ?: 'General Committee';
                      $verSt = $t['verification_status'] ?? (($t['status'] ?? '') === 'Completed' ? 'verified_correct' : 'pending');
                      $pRating = isset($t['performance_rating']) && $t['performance_rating'] !== null ? (int)$t['performance_rating'] : null;
                      $pRemarks = $t['performance_remarks'] ?? '';
                    ?>
                      <tr>
                        <td>
                          <strong style="color:var(--text-main);"><?= htmlspecialchars($tPerson) ?></strong>
                          <div style="font-size:0.74rem; color:var(--text-muted);"><?= htmlspecialchars($tRole) ?></div>
                        </td>
                        <td>
                          <div style="font-weight:600; color:var(--text-main);"><?= htmlspecialchars($tTitle) ?></div>
                          <span class="badge badge-secondary" style="font-size:0.68rem; margin-top:3px;"><?= htmlspecialchars($tComm) ?></span>
                        </td>
                        <td>
                          <?php if ($verSt === 'verified_correct'): ?>
                            <span class="badge badge-success" style="font-size:0.74rem;">✓ Verified &amp; Done Correctly</span>
                          <?php elseif ($verSt === 'needs_correction'): ?>
                            <span class="badge badge-danger" style="font-size:0.74rem;">⚠️ Needs Correction</span>
                          <?php else: ?>
                            <span class="badge badge-warning" style="font-size:0.74rem;">⏳ Pending Verification</span>
                          <?php endif; ?>
                        </td>
                        <td>
                          <?php if ($pRating !== null): ?>
                            <span style="color:#f59e0b; font-weight:700; font-size:0.86rem;"><?= str_repeat('★', $pRating) . str_repeat('☆', max(0, 5 - $pRating)) ?></span>
                            <strong style="font-size:0.78rem; margin-left:3px;"><?= $pRating ?>/5</strong>
                          <?php else: ?>
                            <span style="font-size:0.76rem; color:var(--text-muted);">Not yet rated</span>
                          <?php endif; ?>
                          <?php if ($pRemarks !== ''): ?>
                            <div style="font-size:0.74rem; color:var(--text-muted); margin-top:2px;"><?= htmlspecialchars($pRemarks) ?></div>
                          <?php endif; ?>
                        </td>
                        <td style="text-align:right;">
                          <button type="button" class="btn btn-primary btn-xs" style="padding:5px 10px; font-size:0.74rem;"
                                  onclick='openTaskVerifyModal(<?= $tId ?>, <?= $aid ?>, <?= json_encode($ev["title"]) ?>, <?= json_encode($tTitle) ?>, <?= json_encode($tPerson) ?>, <?= json_encode($verSt) ?>, <?= json_encode($pRating ?? 5) ?>, <?= json_encode($pRemarks) ?>)'>
                            ✓ Verify
                          </button>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>

            <!-- Section 2: Personnel & Manpower Performance (People & Manpower) -->
            <div class="tm-section-bar">
              <span>👥 Personnel &amp; Manpower Responsibility Monitoring</span>
              <span class="badge badge-info" style="font-size:0.7rem;"><?= count($evManpower) ?> Personnel Entry<?= count($evManpower) === 1 ? '' : ' Entries' ?></span>
            </div>
            <?php if (empty($evManpower)): ?>
              <div class="tm-empty-note">No People &amp; Manpower entries listed for this event.</div>
            <?php else: ?>
              <div class="table-wrap" style="margin:0; border:none;">
                <table class="tm-table">
                  <thead>
                    <tr>
                      <th style="width:24%;">Assigned Personnel / Staff</th>
                      <th style="width:22%;">Role &amp; Category</th>
                      <th style="width:20%;">Responsibility Fulfillment</th>
                      <th style="width:24%;">Performance Rating &amp; Remarks</th>
                      <th style="width:10%; text-align:right;">Action</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($evManpower as $mp):
                      $mpId = (int)$mp['id'];
                      $mpPerson = trim((string)($mp['assigned_person'] ?? '')) ?: 'Assigned Personnel';
                      $mpRole = trim((string)($mp['role'] ?? '')) ?: 'Event Personnel';
                      $mpType = ucfirst(strtolower(trim((string)($mp['type'] ?? 'faculty'))));
                      $mpCount = max(1, (int)($mp['member_count'] ?? 1));
                      $fStatus = $mp['fulfillment_status'] ?? 'pending';
                      $mRating = isset($mp['performance_rating']) && $mp['performance_rating'] !== null ? (int)$mp['performance_rating'] : null;
                      $mRemarks = $mp['performance_remarks'] ?? '';
                    ?>
                      <tr>
                        <td>
                          <strong style="color:var(--text-main);"><?= htmlspecialchars($mpPerson) ?></strong>
                          <?php if ($mpCount > 1): ?>
                            <div style="font-size:0.74rem; color:var(--text-muted);"><?= $mpCount ?> members</div>
                          <?php endif; ?>
                        </td>
                        <td>
                          <div style="font-weight:600; color:var(--text-main);"><?= htmlspecialchars($mpRole) ?></div>
                          <span class="badge badge-secondary" style="font-size:0.68rem; margin-top:3px;"><?= htmlspecialchars($mpType) ?></span>
                        </td>
                        <td>
                          <?php if ($fStatus === 'fulfilled'): ?>
                            <span class="badge badge-success" style="font-size:0.74rem;">✓ Responsibilities Fulfilled</span>
                          <?php elseif ($fStatus === 'partially_fulfilled'): ?>
                            <span class="badge badge-warning" style="font-size:0.74rem;">⚠️ Partially Fulfilled</span>
                          <?php elseif ($fStatus === 'not_fulfilled'): ?>
                            <span class="badge badge-danger" style="font-size:0.74rem;">✕ Did Not Fulfill</span>
                          <?php else: ?>
                            <span class="badge badge-secondary" style="font-size:0.74rem;">⏳ Pending Evaluation</span>
                          <?php endif; ?>
                        </td>
                        <td>
                          <?php if ($mRating !== null): ?>
                            <span style="color:#f59e0b; font-weight:700; font-size:0.86rem;"><?= str_repeat('★', $mRating) . str_repeat('☆', max(0, 5 - $mRating)) ?></span>
                            <strong style="font-size:0.78rem; margin-left:3px;"><?= $mRating ?>/5</strong>
                          <?php else: ?>
                            <span style="font-size:0.76rem; color:var(--text-muted);">Not yet rated</span>
                          <?php endif; ?>
                          <?php if ($mRemarks !== ''): ?>
                            <div style="font-size:0.74rem; color:var(--text-muted); margin-top:2px;"><?= htmlspecialchars($mRemarks) ?></div>
                          <?php endif; ?>
                        </td>
                        <td style="text-align:right;">
                          <button type="button" class="btn btn-outline btn-xs" style="padding:5px 10px; font-size:0.74rem;"
                                  onclick='openPersonnelRateModal(<?= $mpId ?>, <?= $aid ?>, <?= json_encode($ev["title"]) ?>, <?= json_encode($mpPerson) ?>, <?= json_encode($mpRole) ?>, <?= json_encode($fStatus) ?>, <?= json_encode($mRating ?? 5) ?>, <?= json_encode($mRemarks) ?>)'>
                            ★ Rate
                          </button>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>

  <!-- Modal: Verify Faculty Task -->
  <div id="tmTaskModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.65); z-index:99999; align-items:center; justify-content:center; padding:16px; overflow-y:auto;">
    <div style="background:var(--bg-card); border:1px solid var(--border); border-radius:12px; max-width:500px; width:100%; max-height:calc(100dvh - 24px); overflow-y:auto; margin:auto; box-shadow:0 20px 40px rgba(0,0,0,0.3);">
      <div style="padding:14px 18px; border-bottom:1px solid var(--border); display:flex; justify-content:space-between; align-items:center;">
        <strong style="font-size:0.96rem; color:var(--text-main);">✅ Verify Assigned Task</strong>
        <button type="button" onclick="closeTmModal('tmTaskModal')" style="background:none; border:none; font-size:1.25rem; color:var(--text-muted); cursor:pointer;">&times;</button>
      </div>
      <form onsubmit="submitTaskVerification(event)" style="padding:18px; display:flex; flex-direction:column; gap:13px; margin:0;">
        <input type="hidden" id="tmTaskId">
        <input type="hidden" id="tmTaskActId">
        <div>
          <div id="tmTaskEventLabel" style="font-size:0.74rem; color:#0284c7; font-weight:700; text-transform:uppercase;">Event</div>
          <div id="tmTaskPersonLabel" style="font-weight:700; color:var(--text-main); font-size:0.94rem; margin-top:2px;">—</div>
        </div>
        <div>
          <label class="form-label" style="font-size:0.82rem; font-weight:700;">Committee Head Task Verification</label>
          <select id="tmTaskVerStatus" class="form-control" style="font-weight:600;">
            <option value="verified_correct">✅ Verified Completed &amp; Done Correctly</option>
            <option value="needs_correction">⚠️ Incomplete / Needs Correction</option>
            <option value="pending">⏳ Pending Verification</option>
          </select>
        </div>
        <div>
          <label class="form-label" style="font-size:0.82rem; font-weight:700;">Responsibility Fulfillment Rating (1–5)</label>
          <select id="tmTaskRating" class="form-control" style="font-weight:600;">
            <option value="5">★★★★★ (5 - Outstanding Fulfillment)</option>
            <option value="4">★★★★☆ (4 - Exceeded Expectations)</option>
            <option value="3">★★★☆☆ (3 - Fulfilled Responsibilities)</option>
            <option value="2">★★☆☆☆ (2 - Partially Fulfilled)</option>
            <option value="1">★☆☆☆☆ (1 - Did Not Fulfill)</option>
          </select>
        </div>
        <div>
          <label class="form-label" style="font-size:0.82rem; font-weight:700;">Verification &amp; Performance Remarks</label>
          <textarea id="tmTaskRemarks" class="form-control" rows="2" placeholder="Confirm task quality and responsibility fulfillment..."></textarea>
        </div>
        <div style="display:flex; justify-content:flex-end; gap:8px;">
          <button type="button" class="btn btn-outline btn-sm" onclick="closeTmModal('tmTaskModal')">Cancel</button>
          <button type="submit" id="tmTaskSaveBtn" class="btn btn-primary btn-sm">Save Verification</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Modal: Rate Personnel / Manpower -->
  <div id="tmPersonnelModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.65); z-index:99999; align-items:center; justify-content:center; padding:16px; overflow-y:auto;">
    <div style="background:var(--bg-card); border:1px solid var(--border); border-radius:12px; max-width:500px; width:100%; max-height:calc(100dvh - 24px); overflow-y:auto; margin:auto; box-shadow:0 20px 40px rgba(0,0,0,0.3);">
      <div style="padding:14px 18px; border-bottom:1px solid var(--border); display:flex; justify-content:space-between; align-items:center;">
        <strong style="font-size:0.96rem; color:var(--text-main);">★ Measure Personnel Performance</strong>
        <button type="button" onclick="closeTmModal('tmPersonnelModal')" style="background:none; border:none; font-size:1.25rem; color:var(--text-muted); cursor:pointer;">&times;</button>
      </div>
      <form onsubmit="submitPersonnelRating(event)" style="padding:18px; display:flex; flex-direction:column; gap:13px; margin:0;">
        <input type="hidden" id="tmMpId">
        <input type="hidden" id="tmMpActId">
        <div>
          <div id="tmMpEventLabel" style="font-size:0.74rem; color:#0284c7; font-weight:700; text-transform:uppercase;">Event</div>
          <div id="tmMpPersonLabel" style="font-weight:700; color:var(--text-main); font-size:0.94rem; margin-top:2px;">—</div>
        </div>
        <div>
          <label class="form-label" style="font-size:0.82rem; font-weight:700;">Responsibility Fulfillment Status</label>
          <select id="tmMpFulStatus" class="form-control" style="font-weight:600;">
            <option value="fulfilled">✅ Responsibilities Fulfilled</option>
            <option value="partially_fulfilled">⚠️ Partially Fulfilled</option>
            <option value="not_fulfilled">✕ Did Not Fulfill Responsibilities</option>
            <option value="pending">⏳ Pending Evaluation</option>
          </select>
        </div>
        <div>
          <label class="form-label" style="font-size:0.82rem; font-weight:700;">Performance Rating (1–5)</label>
          <select id="tmMpRating" class="form-control" style="font-weight:600;">
            <option value="5">★★★★★ (5 - Outstanding Fulfillment)</option>
            <option value="4">★★★★☆ (4 - Exceeded Expectations)</option>
            <option value="3">★★★☆☆ (3 - Fulfilled Responsibilities)</option>
            <option value="2">★★☆☆☆ (2 - Partially Fulfilled)</option>
            <option value="1">★☆☆☆☆ (1 - Did Not Fulfill)</option>
          </select>
        </div>
        <div>
          <label class="form-label" style="font-size:0.82rem; font-weight:700;">Performance Remarks</label>
          <textarea id="tmMpRemarks" class="form-control" rows="2" placeholder="Describe how this personnel fulfilled their assigned role..."></textarea>
        </div>
        <div style="display:flex; justify-content:flex-end; gap:8px;">
          <button type="button" class="btn btn-outline btn-sm" onclick="closeTmModal('tmPersonnelModal')">Cancel</button>
          <button type="submit" id="tmMpSaveBtn" class="btn btn-primary btn-sm">Save Performance Rating</button>
        </div>
      </form>
    </div>
  </div>

  <script>
    function closeTmModal(id) {
      const el = document.getElementById(id);
      if (el) el.style.display = 'none';
    }

    function openTaskVerifyModal(taskId, actId, evTitle, taskTitle, personName, verStatus, rating, remarks) {
      document.getElementById('tmTaskId').value = taskId;
      document.getElementById('tmTaskActId').value = actId;
      document.getElementById('tmTaskEventLabel').textContent = 'Event: ' + (evTitle || '');
      document.getElementById('tmTaskPersonLabel').textContent = (personName || 'Member') + ' — ' + (taskTitle || 'Task');
      document.getElementById('tmTaskVerStatus').value = verStatus || 'verified_correct';
      document.getElementById('tmTaskRating').value = rating || 5;
      document.getElementById('tmTaskRemarks').value = remarks || 'Task verified completed and done correctly.';
      document.getElementById('tmTaskModal').style.display = 'flex';
    }

    function openPersonnelRateModal(mpId, actId, evTitle, personName, roleName, fulStatus, rating, remarks) {
      document.getElementById('tmMpId').value = mpId;
      document.getElementById('tmMpActId').value = actId;
      document.getElementById('tmMpEventLabel').textContent = 'Event: ' + (evTitle || '');
      document.getElementById('tmMpPersonLabel').textContent = (personName || 'Personnel') + ' (' + (roleName || 'Role') + ')';
      document.getElementById('tmMpFulStatus').value = (fulStatus && fulStatus !== 'pending') ? fulStatus : 'fulfilled';
      document.getElementById('tmMpRating').value = rating || 5;
      document.getElementById('tmMpRemarks').value = remarks || 'Fulfilled assigned responsibilities effectively.';
      document.getElementById('tmPersonnelModal').style.display = 'flex';
    }

    async function submitTaskVerification(e) {
      e.preventDefault();
      const btn = document.getElementById('tmTaskSaveBtn');
      btn.disabled = true;
      btn.textContent = 'Saving...';
      try {
        const res = await fetch('<?= BASE_URL ?>/api/task-assignment.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'verify_task',
            id: parseInt(document.getElementById('tmTaskId').value, 10),
            activity_id: parseInt(document.getElementById('tmTaskActId').value, 10),
            verification_status: document.getElementById('tmTaskVerStatus').value,
            performance_rating: parseInt(document.getElementById('tmTaskRating').value, 10),
            performance_remarks: document.getElementById('tmTaskRemarks').value.trim()
          })
        });
        const data = await res.json();
        if (data && data.success) {
          closeTmModal('tmTaskModal');
          window.location.reload();
        } else {
          alert((data && data.error) || 'Failed to save task verification.');
        }
      } catch (err) {
        alert('Network error while saving task verification.');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Save Verification';
      }
    }

    async function submitPersonnelRating(e) {
      e.preventDefault();
      const btn = document.getElementById('tmMpSaveBtn');
      btn.disabled = true;
      btn.textContent = 'Saving...';
      try {
        const res = await fetch('<?= BASE_URL ?>/api/task-assignment.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'rate_personnel',
            id: parseInt(document.getElementById('tmMpId').value, 10),
            activity_id: parseInt(document.getElementById('tmMpActId').value, 10),
            fulfillment_status: document.getElementById('tmMpFulStatus').value,
            performance_rating: parseInt(document.getElementById('tmMpRating').value, 10),
            performance_remarks: document.getElementById('tmMpRemarks').value.trim()
          })
        });
        const data = await res.json();
        if (data && data.success) {
          closeTmModal('tmPersonnelModal');
          window.location.reload();
        } else {
          alert((data && data.error) || 'Failed to save personnel rating.');
        }
      } catch (err) {
        alert('Network error while saving personnel rating.');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Save Performance Rating';
      }
    }
  </script>
</body>
</html>
