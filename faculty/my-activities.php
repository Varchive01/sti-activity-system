<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
requireRole('faculty', 'program_head', 'admin1', 'admin2');

$user = currentUser();
$db   = getDB();

$search     = sanitize($_GET['q']      ?? '');
$filterStat = sanitize($_GET['status'] ?? '');
$page       = max(1, (int)($_GET['page'] ?? 1));
$perPage    = 10;
$offset     = ($page - 1) * $perPage;

$hasCollabTable = hasCollaboratorsTable($db);
$hasTasksTable  = hasFacultyTasksTable($db);
$hasArchivedCol = hasActivityArchiveColumn($db);

// My Activities is strictly scoped to proposals created by the current user (or active co-author)
$myConditions = ["a.faculty_id = ?"];
$params = [(int)$user['id']];

if ($hasCollabTable) {
    $myConditions[] = "EXISTS (SELECT 1 FROM proposal_collaborators pc WHERE pc.activity_id = a.id AND pc.user_id = ? AND pc.status = 'active')";
    $params[] = (int)$user['id'];
}

$where = "(" . implode(" OR ", $myConditions) . ")";

if ($search) {
    $where .= " AND a.title LIKE ?";
    $params[] = "%$search%";
}

if ($filterStat === 'archived') {
    if ($hasArchivedCol) {
        $where .= " AND a.is_archived = 1";
    } else {
        $where .= " AND 1=0";
    }
} else {
    if ($hasArchivedCol) {
        $where .= " AND (a.is_archived IS NULL OR a.is_archived = 0)";
    }
    if ($filterStat) {
        if (in_array(strtolower($filterStat), ['under_review', 'submitted'], true)) {
            $where .= " AND a.status IN ('submitted', 'under_review')";
        } else {
            $where .= " AND a.status = ?";
            $params[] = $filterStat;
        }
    }
}

$totalCount = 0;
$totalPages = 1;
$activities = [];

try {
    $total = $db->prepare("SELECT COUNT(*) FROM activities a WHERE $where");
    $total->execute($params);
    $totalCount = (int)$total->fetchColumn();
    $totalPages = max(1, (int)ceil($totalCount / $perPage));

    $acts = $db->prepare("SELECT a.*, u.name as faculty_name FROM activities a JOIN users u ON a.faculty_id = u.id WHERE $where ORDER BY a.updated_at DESC LIMIT $perPage OFFSET $offset");
    $acts->execute($params);
    $activities = $acts->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {
    error_log("My activities query error: " . $e->getMessage());
    $totalCount = 0;
    $totalPages = 1;
    $activities = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Activities – STI Activity System</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
<style>
  /* ── Typography Consistency ── */
  body, body *,
  h1, h2, h3, h4, h5, h6,
  .page-title,
  .topbar .page-title,
  .card-header h2,
  th, td, table th, table td,
  .badge, .btn,
  label, input, button, select, textarea {
    font-family: 'Plus Jakarta Sans', sans-serif !important;
  }

  @media (max-width: 767.98px) {
    .filters {
      flex-direction: column !important;
      align-items: stretch !important;
      gap: 10px !important;
    }
    .filters .form-control,
    .filters select,
    .filters .btn {
      width: 100% !important;
      height: 40px;
      min-height: 40px;
      box-sizing: border-box !important;
    }
    .filters-count {
      margin-left: 0 !important;
      text-align: center;
      padding-top: 4px;
    }
    .activities-card .table-wrap {
      overflow-x: hidden !important;
      border: none !important;
      width: 100% !important;
    }
    .activity-table {
      display: block !important;
      width: 100% !important;
      min-width: 0 !important;
      border: none !important;
    }
    .activity-table thead {
      display: none !important;
    }
    .activity-table tbody {
      display: flex !important;
      flex-direction: column !important;
      gap: 12px !important;
      width: 100% !important;
      padding: 10px 8px !important;
      box-sizing: border-box !important;
    }
    .activity-table tbody tr {
      display: flex !important;
      flex-direction: column !important;
      width: 100% !important;
      box-sizing: border-box !important;
      background: var(--bg-card, #ffffff) !important;
      border: 1px solid var(--border, #e2e8f0) !important;
      border-radius: 12px !important;
      padding: 14px !important;
      box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05) !important;
      gap: 8px !important;
    }
    [data-theme="dark"] .activity-table tbody tr {
      background: #0f1b2e !important;
      border-color: #1e2d45 !important;
    }
    .activity-table tbody tr td {
      display: block !important;
      width: 100% !important;
      padding: 2px 0 !important;
      border: none !important;
      white-space: normal !important;
      word-break: break-word !important;
    }
    .activity-table td.col-actions {
      border-top: 1px solid var(--border, #e2e8f0) !important;
      padding-top: 8px !important;
      margin-top: 6px !important;
    }
    .act-actions {
      display: flex !important;
      flex-wrap: wrap !important;
      width: 100% !important;
      gap: 6px !important;
      justify-content: flex-start !important;
    }
    .activity-table td .btn {
      flex: 1 1 calc(50% - 6px) !important;
      min-width: 100px !important;
      height: 36px !important;
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
    }
  }

  @media (max-width: 520px) {
    .activity-table td .btn {
      flex: 1 1 100% !important;
      width: 100% !important;
    }
  }
</style>
</head>
<body class="theme-faculty">
<?php include __DIR__ . '/../includes/sidebar.php'; ?>
<div class="main-wrap">
  <header class="topbar">
    <div class="page-title">My Activities</div>
    <div class="topbar-right">
      <a href="<?= BASE_URL ?>/faculty/proposal-create.php" class="btn btn-primary btn-sm">+ New Proposal</a>
      <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
      <!-- User Profile Control -->
      <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
    </div>
  </header>
  <div class="content">

    <!-- Mobile Page Action Toolbar -->
    <div class="mobile-page-actions">
      <a href="<?= BASE_URL ?>/faculty/proposal-create.php" class="btn btn-primary btn-sm" style="width:100%; justify-content:center;">+ New Proposal</a>
    </div>

    <form method="GET" class="filters" style="display:flex; align-items:center; gap:10px; margin-bottom:20px; flex-wrap:wrap;">
      <input type="text" name="q" class="form-control" placeholder="Search my activities…" value="<?= htmlspecialchars($search) ?>" style="height:38px; padding:8px 14px; border-radius:8px; border:1.5px solid var(--border); background:var(--bg-card); color:var(--text-main);">
      <select name="status" class="form-control" style="height:38px; padding:8px 14px; border-radius:8px; border:1.5px solid var(--border); background:var(--bg-card); color:var(--text-main);">
        <option value="">All Statuses</option>
        <option value="draft" <?= ($filterStat==='draft')?'selected':'' ?>>Draft</option>
        <option value="under_review" <?= ($filterStat==='under_review'||$filterStat==='submitted')?'selected':'' ?>>Under Review</option>
        <option value="approved" <?= ($filterStat==='approved')?'selected':'' ?>>Approved</option>
        <option value="returned_for_revision" <?= ($filterStat==='returned_for_revision')?'selected':'' ?>>Returned for Revision</option>
        <option value="rejected" <?= ($filterStat==='rejected')?'selected':'' ?>>Rejected</option>
        <option value="completed" <?= ($filterStat==='completed')?'selected':'' ?>>Completed</option>
      </select>
      <button type="submit" class="btn btn-primary">Filter</button>
      <?php if ($search || $filterStat): ?><a href="my-activities.php" class="btn btn-outline">Clear</a><?php endif; ?>
      <span class="filters-count" style="margin-left:auto; font-size:0.82rem; color:var(--text-muted); font-weight:500;"><?= $totalCount ?> activities found</span>
    </form>

    <div class="card activities-card" style="background:var(--bg-card); border-radius:14px; border:1px solid var(--border); box-shadow:var(--shadow-sm); overflow:hidden;">
      <div class="card-body" style="padding:0;">
        <div class="table-wrap">
          <table class="activity-table" style="width:100%; border-collapse:collapse;">
            <thead>
              <tr>
                <th style="padding:11px 14px; font-size:0.68rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:var(--text-muted); border-bottom:1px solid var(--border); background:var(--border-light, #F8FAFD); text-align:left;">Activity Title</th>
                <th style="padding:11px 14px; font-size:0.68rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:var(--text-muted); border-bottom:1px solid var(--border); background:var(--border-light, #F8FAFD); text-align:left; width:15%;">Event Date</th>
                <th style="padding:11px 14px; font-size:0.68rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:var(--text-muted); border-bottom:1px solid var(--border); background:var(--border-light, #F8FAFD); text-align:left; width:18%;">Venue</th>
                <th style="padding:11px 14px; font-size:0.68rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:var(--text-muted); border-bottom:1px solid var(--border); background:var(--border-light, #F8FAFD); text-align:left; width:14%;">Status</th>
                <th style="padding:11px 14px; font-size:0.68rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:var(--text-muted); border-bottom:1px solid var(--border); background:var(--border-light, #F8FAFD); text-align:right; width:180px;">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($activities)): ?>
              <tr>
                <td colspan="5" style="text-align:center; padding:36px; color:var(--text-muted);">
                  <div style="font-size:1.8rem; margin-bottom:8px;">📋</div>
                  <strong style="display:block; font-size:0.95rem; color:var(--text-main); margin-bottom:4px;">No Activities Found</strong>
                  <p style="margin:0; font-size:0.84rem;">You haven't created any activity proposals yet. Click "+ New Proposal" above to get started.</p>
                </td>
              </tr>
              <?php else: foreach ($activities as $a): ?>
              <tr>
                <td class="col-title" style="padding:12px 14px; border-bottom:1px solid var(--border);">
                  <a href="<?= BASE_URL ?>/faculty/view-activity.php?id=<?= $a['id'] ?>" style="font-weight:700; color:var(--text-main); text-decoration:none; display:block; margin-bottom:2px; font-size:0.92rem;">
                    <?= htmlspecialchars($a['title']) ?>
                  </a>
                  <small style="color:var(--text-muted); font-size:0.75rem;">Proponent: <?= htmlspecialchars($a['faculty_name'] ?? $user['name']) ?></small>
                </td>
                <td style="padding:12px 14px; border-bottom:1px solid var(--border); font-size:0.82rem; color:var(--text-main);">
                  <?= !empty($a['event_date']) ? date('M j, Y', strtotime($a['event_date'])) : '—' ?>
                </td>
                <td style="padding:12px 14px; border-bottom:1px solid var(--border); font-size:0.82rem; color:var(--text-muted);">
                  <?= htmlspecialchars($a['venue'] ?: '—') ?>
                </td>
                <td style="padding:12px 14px; border-bottom:1px solid var(--border);">
                  <?= getStatusBadge($a['status']) ?>
                </td>
                <td class="col-actions" style="padding:12px 14px; border-bottom:1px solid var(--border); text-align:right;">
                  <div class="act-actions">
                    <a href="<?= BASE_URL ?>/faculty/view-activity.php?id=<?= $a['id'] ?>" class="btn btn-outline btn-sm">View</a>
                    <?php if (in_array($a['status'], ['draft', 'returned_for_revision'], true)): ?>
                      <a href="<?= BASE_URL ?>/faculty/proposal-edit.php?id=<?= $a['id'] ?>" class="btn btn-primary btn-sm">Edit</a>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- Pagination -->
    <?php if ($totalPages > 1): ?>
    <div class="pagination" style="display:flex; justify-content:center; align-items:center; gap:6px; margin-top:20px;">
      <?php if ($page > 1): ?>
        <a href="?page=<?= $page-1 ?>&q=<?= urlencode($search) ?>&status=<?= urlencode($filterStat) ?>" class="btn btn-outline btn-sm">‹ Prev</a>
      <?php endif; ?>
      <span style="font-size:0.84rem; color:var(--text-muted); padding:0 8px;">Page <?= $page ?> of <?= $totalPages ?></span>
      <?php if ($page < $totalPages): ?>
        <a href="?page=<?= $page+1 ?>&q=<?= urlencode($search) ?>&status=<?= urlencode($filterStat) ?>" class="btn btn-outline btn-sm">Next ›</a>
      <?php endif; ?>
    </div>
    <?php endif; ?>

  </div>
</div>
</body>
</html>
