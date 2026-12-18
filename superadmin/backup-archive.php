<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/superadmin-common.php';

[$user, $db, $bodyClass] = saInitPage();
saHandleExports($db, $user);

$actionMsg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAct = trim((string)($_POST['lookup_action'] ?? ''));
    if ($postAct === 'bulk_archive_year' || $postAct === 'bulk_unarchive_year') {
        $targetYear  = (int)($_POST['archive_year'] ?? 0);
        $isArchiving = ($postAct === 'bulk_archive_year');
        try {
            $archCol = $db->query("SHOW COLUMNS FROM activities LIKE 'is_archived'")->fetch(PDO::FETCH_ASSOC);
            if (!$archCol) {
                $db->exec("ALTER TABLE activities ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0");
            }
            if ($targetYear > 0) {
                $archStmt = $db->prepare("
                    UPDATE activities
                    SET is_archived = ?
                    WHERE status = 'completed'
                      AND YEAR(event_date) = ?
                      AND COALESCE(is_archived, 0) = ?
                ");
                $archStmt->execute([$isArchiving ? 1 : 0, $targetYear, $isArchiving ? 0 : 1]);
                $affected = $archStmt->rowCount();
                $verb = $isArchiving ? 'Archived' : 'Unarchived';
                logSystemAuditEvent('system_archive', strtolower($postAct), "{$verb} {$affected} completed activities for year {$targetYear}", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
                $actionMsg = "{$verb} {$affected} completed activity/activities for {$targetYear}.";
            }
        } catch (\Throwable $archEx) {
            $actionMsg = "Archive operation notice: " . $archEx->getMessage();
        }
    }
}

$archiveYears = [];
try {
    $archColCheck = $db->query("SHOW COLUMNS FROM activities LIKE 'is_archived'")->fetch(PDO::FETCH_ASSOC);
    $archExpr = $archColCheck ? "COALESCE(is_archived, 0)" : "0";
    $archiveYears = $db->query("
        SELECT YEAR(event_date) AS yr,
               SUM(CASE WHEN {$archExpr} = 0 THEN 1 ELSE 0 END) AS active_completed,
               SUM(CASE WHEN {$archExpr} = 1 THEN 1 ELSE 0 END) AS archived_completed
        FROM activities
        WHERE status = 'completed' AND event_date IS NOT NULL AND event_date != '0000-00-00'
        GROUP BY YEAR(event_date)
        ORDER BY yr DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Backup &amp; Archiving – System Administrator</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
  <?= saSharedStyles() ?>
</head>
<body class="<?= htmlspecialchars($bodyClass) ?>">
  <?php include __DIR__ . '/../includes/sidebar.php'; ?>
  <div class="main-wrap">
    <header class="topbar">
      <div class="page-title">Backup &amp; Archiving</div>
      <div class="topbar-right" style="display:flex; align-items:center; gap:10px;">
        <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
        <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
      </div>
    </header>

    <div class="content">
      <?php if ($actionMsg): ?>
        <div class="alert alert-success" style="margin-bottom:16px;">✓ <?= htmlspecialchars($actionMsg) ?></div>
      <?php endif; ?>

      <div class="card" style="margin-bottom:20px;">
        <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
          <div>
            <h2 style="margin:0;">💾 Database &amp; Audit Trail Exports</h2>
            <span style="font-size:0.78rem; color:var(--text-muted);">Download a full SQL database backup or export the unified activity trail to CSV.</span>
          </div>
          <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="?action=export_sql" class="btn btn-primary btn-sm">⬇ Export Database Backup (.SQL)</a>
            <a href="?action=export_audit_csv" class="btn btn-outline btn-sm">📊 Export Activity Trail (.CSV)</a>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-header">
          <div>
            <h2 style="margin:0;">📦 School-Year Bulk Archiving</h2>
            <span style="font-size:0.78rem; color:var(--text-muted);">Archive completed activities from previous years to keep active dashboards fast while preserving all records.</span>
          </div>
        </div>
        <div class="card-body" style="padding:0;">
          <div class="table-wrap">
            <table style="width:100%; font-size:0.84rem;">
              <thead>
                <tr>
                  <th>Event Year</th>
                  <th>Active Completed</th>
                  <th>Already Archived</th>
                  <th style="text-align:right;">Bulk Action</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($archiveYears)): ?>
                  <tr><td colspan="4" style="text-align:center; padding:24px; color:var(--text-muted);">No completed activities available to archive.</td></tr>
                <?php else: foreach ($archiveYears as $ay): ?>
                  <tr>
                    <td data-label="Event Year"><strong><?= (int)$ay['yr'] ?></strong></td>
                    <td data-label="Active Completed"><?= (int)$ay['active_completed'] ?></td>
                    <td data-label="Already Archived"><?= (int)$ay['archived_completed'] ?></td>
                    <td style="text-align:right;">
                      <div style="display:inline-flex; gap:8px; flex-wrap:wrap; justify-content:flex-end;">
                        <?php if ((int)$ay['active_completed'] > 0): ?>
                          <form method="POST" style="display:inline;" onsubmit="return confirm('Archive all <?= (int)$ay['active_completed'] ?> completed activities from <?= (int)$ay['yr'] ?>?');">
                            <input type="hidden" name="lookup_action" value="bulk_archive_year">
                            <input type="hidden" name="archive_year" value="<?= (int)$ay['yr'] ?>">
                            <button type="submit" class="btn btn-primary btn-sm">📦 Archive <?= (int)$ay['yr'] ?> (<?= (int)$ay['active_completed'] ?>)</button>
                          </form>
                        <?php endif; ?>
                        <?php if ((int)$ay['archived_completed'] > 0): ?>
                          <form method="POST" style="display:inline;" onsubmit="return confirm('Restore archived completed activities from <?= (int)$ay['yr'] ?>?');">
                            <input type="hidden" name="lookup_action" value="bulk_unarchive_year">
                            <input type="hidden" name="archive_year" value="<?= (int)$ay['yr'] ?>">
                            <button type="submit" class="btn btn-outline btn-sm">↩ Restore <?= (int)$ay['yr'] ?></button>
                          </form>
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
    </div>
  </div>

  <?php include __DIR__ . '/../includes/superadmin-help-modal.php'; ?>
</body>
</html>
