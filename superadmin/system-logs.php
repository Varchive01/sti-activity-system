<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/superadmin-common.php';

[$user, $db, $bodyClass] = saInitPage();

$search = trim((string)($_GET['q'] ?? ''));
$stream = trim((string)($_GET['stream'] ?? ''));
$page   = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;

$allTrail = [];
try {
    $allTrail = $db->query("
        (SELECT created_at AS ts, 'System & Security' AS source_type, COALESCE(user_name, 'System') AS actor, COALESCE(user_role, 'system') AS role, action, COALESCE(details, '') AS details FROM system_audit_logs)
        UNION ALL
        (SELECT al.acted_at AS ts, 'Approval Routing' AS source_type, COALESCE(u.name, 'Reviewer') AS actor, COALESCE(u.role, 'reviewer') AS role, al.action, CONCAT('Activity #', al.activity_id, ' (', COALESCE(a.title, 'Proposal'), ') — ', COALESCE(al.notes, 'Status updated')) AS details FROM approval_logs al LEFT JOIN users u ON al.reviewer_id = u.id LEFT JOIN activities a ON al.activity_id = a.id)
        ORDER BY ts DESC
        LIMIT 500
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {}

$filteredTrail = array_values(array_filter($allTrail, static function (array $row) use ($search, $stream): bool {
    if ($stream !== '' && ($row['source_type'] ?? '') !== $stream) {
        return false;
    }
    if ($search !== '') {
        $haystack = strtolower(($row['actor'] ?? '') . ' ' . ($row['role'] ?? '') . ' ' . ($row['action'] ?? '') . ' ' . ($row['details'] ?? ''));
        if (strpos($haystack, strtolower($search)) === false) {
            return false;
        }
    }
    return true;
}));

$totalRows  = count($filteredTrail);
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page       = min($page, $totalPages);
$pagedTrail = array_slice($filteredTrail, ($page - 1) * $perPage, $perPage);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>System Logs &amp; Audit Trail – System Administrator</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
  <?= saSharedStyles() ?>
</head>
<body class="<?= htmlspecialchars($bodyClass) ?>">
  <?php include __DIR__ . '/../includes/sidebar.php'; ?>
  <div class="main-wrap">
    <header class="topbar">
      <div class="page-title">System Logs &amp; Audit Trail</div>
      <div class="topbar-right" style="display:flex; align-items:center; gap:10px;">
        <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
        <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
      </div>
    </header>

    <div class="content">
      <div class="card">
        <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
          <div>
            <h2 style="margin:0;">🛡️ Institutional System &amp; Approval Audit Logs</h2>
            <span style="font-size:0.78rem; color:var(--text-muted);">Tracks user logins, security events, proposal status changes, and administrative edits.</span>
          </div>
          <span class="badge badge-info"><?= number_format($totalRows) ?> Matching Entries</span>
        </div>

        <form method="GET" class="sa-toolbar">
          <input type="text" name="q" class="form-control" style="max-width:300px; font-size:0.82rem;" placeholder="🔍 Search actor, action, or details..." value="<?= htmlspecialchars($search) ?>">
          <select name="stream" class="form-control" style="max-width:210px; font-size:0.82rem;">
            <option value="">All Streams</option>
            <option value="System & Security" <?= $stream === 'System & Security' ? 'selected' : '' ?>>System &amp; Security</option>
            <option value="Approval Routing" <?= $stream === 'Approval Routing' ? 'selected' : '' ?>>Approval Routing</option>
          </select>
          <button type="submit" class="btn btn-primary btn-sm">Filter</button>
          <?php if ($search !== '' || $stream !== ''): ?>
            <a href="<?= BASE_URL ?>/superadmin/system-logs.php" class="btn btn-outline btn-sm">Reset</a>
          <?php endif; ?>
        </form>

        <div class="card-body" style="padding:0;">
          <div class="table-wrap">
            <table style="width:100%; font-size:0.8rem;">
              <thead>
                <tr>
                  <th>Date &amp; Time</th>
                  <th>Stream</th>
                  <th>Actor</th>
                  <th>Role</th>
                  <th>Action</th>
                  <th>Audit Details</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($pagedTrail)): ?>
                  <tr><td colspan="6" style="text-align:center; padding:28px; color:var(--text-muted);">No matching audit log entries found.</td></tr>
                <?php else: foreach ($pagedTrail as $ut): ?>
                  <tr>
                    <td style="white-space:nowrap; font-size:0.76rem; color:var(--text-muted);"><?= $ut['ts'] ? date('M j, Y h:i A', strtotime($ut['ts'])) : '—' ?></td>
                    <td><span class="badge badge-secondary" style="font-size:0.7rem;"><?= htmlspecialchars($ut['source_type']) ?></span></td>
                    <td><strong><?= htmlspecialchars($ut['actor']) ?></strong></td>
                    <td><?= htmlspecialchars(strtoupper((string)$ut['role'])) ?></td>
                    <td><span class="badge badge-info" style="font-size:0.7rem;"><?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)$ut['action']))) ?></span></td>
                    <td><?= htmlspecialchars($ut['details']) ?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
          <?php if (function_exists('renderTaskPaginationBar') && $totalRows > 0): ?>
            <div style="padding:0 16px 14px 16px;">
              <?= str_replace('tasks', 'entries', renderTaskPaginationBar($totalRows, $page, $perPage, $_GET)) ?>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <?php include __DIR__ . '/../includes/superadmin-help-modal.php'; ?>
</body>
</html>
