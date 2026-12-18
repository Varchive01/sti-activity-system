<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/superadmin-common.php';

[$user, $db, $bodyClass] = saInitPage();

$totalUsers = (int)$db->query("SELECT COUNT(*) FROM users")->fetchColumn();
$totalAuditLogs = 0;
$recentLogs = [];
try {
    $totalAuditLogs = (int)$db->query("SELECT COUNT(*) FROM system_audit_logs")->fetchColumn();
    $recentLogs = $db->query("
        SELECT event_type,
               action,
               details,
               COALESCE(user_name, 'System') AS actor_name,
               COALESCE(user_role, 'system') AS actor_role,
               created_at
        FROM system_audit_logs
        ORDER BY id DESC
        LIMIT 10
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {
    error_log('superadmin/dashboard audit query error: ' . $e->getMessage());
}

$activeTermLabel = 'None Active';
try {
    $atRow = $db->query("SELECT term_name, academic_year FROM academic_terms WHERE is_active = 1 ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($atRow) {
        $activeTermLabel = trim($atRow['term_name'] . ' • ' . $atRow['academic_year']);
    }
} catch (\Throwable $e) {}

$health = saGetCloudHealth(false);
$readyServices = ($health['google']['connected'] ? 1 : 0)
    + ($health['onedrive']['status'] === 'success' ? 1 : 0)
    + ($health['gemini']['active'] ? 1 : 0);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>System Administrator Dashboard – STI Activity System</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
  <?= saSharedStyles() ?>
  <style>
    .sa-actions-row { display:flex; flex-wrap:wrap; gap:10px; margin-bottom:22px; }
  </style>
</head>
<body class="<?= htmlspecialchars($bodyClass) ?>">
  <?php include __DIR__ . '/../includes/sidebar.php'; ?>
  <div class="main-wrap">
    <header class="topbar">
      <div class="page-title">System Administrator Dashboard</div>
      <div class="topbar-right" style="display:flex; align-items:center; gap:10px;">
        <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
        <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
      </div>
    </header>
    <div class="content">
      <div class="sa-stat-grid">
        <a href="<?= BASE_URL ?>/superadmin/users.php" class="sa-stat-card">
          <div class="sa-stat-val"><?= number_format($totalUsers) ?></div>
          <div class="sa-stat-lbl">Total Registered Users</div>
        </a>
        <a href="<?= BASE_URL ?>/superadmin/academic-terms.php" class="sa-stat-card">
          <div class="sa-stat-val" style="font-size:1.15rem;"><?= htmlspecialchars($activeTermLabel) ?></div>
          <div class="sa-stat-lbl">Active Academic Term</div>
        </a>
        <a href="<?= BASE_URL ?>/superadmin/system-logs.php" class="sa-stat-card">
          <div class="sa-stat-val"><?= number_format($totalAuditLogs) ?></div>
          <div class="sa-stat-lbl">System Audit Trail Events</div>
        </a>
        <a href="<?= BASE_URL ?>/superadmin/integrations.php" class="sa-stat-card">
          <div class="sa-stat-val"><?= $readyServices ?> / 3 Active</div>
          <div class="sa-stat-lbl">Cloud &amp; AI Services Ready</div>
        </a>
      </div>

      <div class="sa-actions-row">
        <a href="<?= BASE_URL ?>/superadmin/users.php" class="btn btn-primary">👥 Manage Users</a>
        <a href="<?= BASE_URL ?>/superadmin/system-admin.php" class="btn btn-outline">⚙️ Approval &amp; Routing</a>
        <a href="<?= BASE_URL ?>/superadmin/academic-terms.php" class="btn btn-outline">📅 Academic Terms</a>
        <a href="<?= BASE_URL ?>/superadmin/lookup-tables.php" class="btn btn-outline">🧩 Lookup Tables</a>
        <a href="<?= BASE_URL ?>/superadmin/integrations.php" class="btn btn-outline">🔗 Cloud &amp; AI</a>
        <a href="<?= BASE_URL ?>/superadmin/backup-archive.php?action=export_sql" class="btn btn-outline">💾 Download SQL Backup</a>
      </div>

      <div class="card">
        <div class="card-header">
          <h2 style="margin:0;">📜 Recent System Audit Trail</h2>
          <a href="<?= BASE_URL ?>/superadmin/system-logs.php" class="btn btn-outline btn-sm">View Full System Logs →</a>
        </div>
        <div class="card-body" style="padding:0;">
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Date &amp; Time</th>
                  <th>Actor</th>
                  <th>Event</th>
                  <th>Details</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($recentLogs)): ?>
                  <tr><td colspan="4" style="text-align:center;padding:30px;color:var(--text-muted);">No audit trail entries recorded yet.</td></tr>
                <?php else: foreach ($recentLogs as $log): ?>
                  <tr>
                    <td style="white-space:nowrap;font-size:0.8rem;"><?= htmlspecialchars(date('M j, Y g:i A', strtotime($log['created_at']))) ?></td>
                    <td><strong><?= htmlspecialchars($log['actor_name'] ?: 'System') ?></strong><br><span class="text-sm text-muted"><?= htmlspecialchars($log['actor_role'] ?: 'system') ?></span></td>
                    <td><span class="badge badge-secondary"><?= htmlspecialchars($log['action'] ?: $log['event_type']) ?></span></td>
                    <td style="font-size:0.84rem;"><?= htmlspecialchars($log['details'] ?? '') ?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>
  <?php include __DIR__ . '/../includes/superadmin-help-modal.php'; ?>
</body>
</html>
