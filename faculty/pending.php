<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
requireRole('faculty', 'program_head');
$user = currentUser();
$db   = getDB();

$hasCollabTable = true;
try {
  $db->query("SELECT 1 FROM proposal_collaborators LIMIT 1");
} catch (\PDOException $e) {
  $hasCollabTable = false;
}

// User department resolution
$userDept = resolveUserDepartment($db, $user);

$where = "WHERE " . buildFacultyCategoryWhereSql('pending', (int)$user['id'], $db, 'a');

$activities = $db->query("SELECT a.*,u.name as faculty_name FROM activities a JOIN users u ON a.faculty_id=u.id $where ORDER BY a.updated_at DESC")->fetchAll();
$pg = paginateProposalItems($activities, 10);
$activities = $pg['items'];
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta charset="UTF-8">
  <title>Pending Proposals – STI Activity System</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
  <style>
    @media (max-width: 767.98px) {
      .table-wrap {
        overflow-x: hidden !important;
        width: 100% !important;
        border: none !important;
      }

      .table-wrap table {
        display: block !important;
        width: 100% !important;
        min-width: 0 !important;
        border: none !important;
      }

      .table-wrap table thead {
        display: none !important;
      }

      .table-wrap table tbody {
        display: flex !important;
        flex-direction: column !important;
        gap: 12px !important;
        width: 100% !important;
        padding: 10px 8px !important;
        box-sizing: border-box !important;
      }

      .table-wrap table tbody tr {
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

      [data-theme="dark"] .table-wrap table tbody tr {
        background: #0f1b2e !important;
        border-color: #1e2d45 !important;
      }

      .table-wrap table tbody tr td {
        display: block !important;
        width: 100% !important;
        padding: 2px 0 !important;
        border: none !important;
        white-space: normal !important;
        word-break: break-word !important;
      }

      .table-wrap table tbody tr td:last-child {
        border-top: 1px solid var(--border, #e2e8f0) !important;
        padding-top: 8px !important;
        margin-top: 6px !important;
      }

      .table-wrap table tbody tr td:last-child .act-actions {
        display: flex !important;
        gap: 8px !important;
        width: 100% !important;
      }

      .table-wrap table tbody tr td:last-child .btn {
        flex: 1 1 0 !important;
        width: 100% !important;
        justify-content: center !important;
        height: 36px !important;
        display: flex !important;
      }
    }
  </style>
</head>

<body class="theme-faculty">
  <?php include __DIR__ . '/../includes/sidebar.php'; ?>
  <div class="main-wrap">
    <header class="topbar">
      <div class="page-title">Pending Proposals</div>

      <div class="topbar-right">
        <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
        <!-- User Profile Control -->
        <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
      </div>
    </header>
    <div class="content">
      <div class="card">
        <div class="card-header">
          <h2>Pending Proposals</h2>
        </div>
        <div class="card-body" style="padding:0;">
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Title</th>
                  <th>Faculty</th>
                  <th>Date</th>
                  <th>Status</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($activities)): ?>
                  <tr>
                    <td colspan="5" style="text-align:center;padding:32px;color:var(--text-muted);">No records found.</td>
                  </tr>
                  <?php else: foreach ($activities as $a): ?>
                    <tr>
                      <td><strong><?= htmlspecialchars($a['title']) ?></strong></td>
                      <td><?= htmlspecialchars($a['faculty_name']) ?></td>
                      <td><?= $a['event_date'] ? date('M j, Y', strtotime($a['event_date'])) : '—' ?></td>
                      <td><?= getStatusBadge($a['status']) ?></td>
                      <td>
                        <div class="act-actions" style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
                          <a href="<?= BASE_URL ?>/faculty/view-activity.php?id=<?= $a['id'] ?>" class="btn btn-outline btn-sm">View</a>
                          <?php if (in_array($a['status'], ['draft', 'submitted', 'returned_for_revision'], true) && canUserAccessActivity((int)$a['id'], 'modify', (int)$user['id'], $user['role'], $user['dept'] ?? '')): ?>
                            <a href="<?= BASE_URL ?>/faculty/proposal-edit.php?id=<?= $a['id'] ?>" class="btn btn-primary btn-sm">Edit</a>
                          <?php endif; ?>
                        </div>
                      </td>
                    </tr>
                <?php endforeach;
                endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
      <?= renderProposalListPagination($pg['page'], $pg['totalPages']) ?>
    </div>
  </div>
</body>

</html>