<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
requireRole('faculty', 'program_head');

$user = currentUser();
$db   = getDB();

// Handle deletion of draft proposal
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_draft') {
    $delId = (int)($_POST['activity_id'] ?? 0);
    if ($delId > 0) {
        $check = $db->prepare("SELECT id FROM activities WHERE id = ? AND faculty_id = ? AND status = 'draft'");
        $check->execute([$delId, $user['id']]);
        if ($check->fetch()) {
            try {
                $db->prepare("DELETE FROM schedules WHERE activity_id = ?")->execute([$delId]);
                $db->prepare("DELETE FROM kpi_evaluations WHERE activity_id = ?")->execute([$delId]);
                $db->prepare("DELETE FROM faculty_tasks WHERE activity_id = ?")->execute([$delId]);
                $db->prepare("DELETE FROM activities WHERE id = ?")->execute([$delId]);
                if (function_exists('flashSuccess')) {
                    flashSuccess("Draft proposal deleted successfully.");
                }
            } catch (\Throwable $e) {
                error_log("Error deleting draft: " . $e->getMessage());
            }
        }
    }
    header("Location: " . BASE_URL . "/faculty/drafts.php");
    exit;
}

$search = sanitize($_GET['q'] ?? '');

$where = "WHERE " . buildFacultyCategoryWhereSql('drafts', (int)$user['id'], $db, 'a');
$params = [];

if ($search) {
    $where .= " AND a.title LIKE ?";
    $params[] = "%$search%";
}

$activities = [];
try {
    $stmt = $db->prepare("
        SELECT a.*, u.name as faculty_name 
        FROM activities a 
        JOIN users u ON a.faculty_id = u.id 
        {$where} 
        ORDER BY a.updated_at DESC
    ");
    $stmt->execute($params);
    $activities = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {
    error_log("Draft proposals query error: " . $e->getMessage());
    $activities = [];
}
$totalDrafts = count($activities);
$pg = paginateProposalItems($activities, 10);
$activities = $pg['items'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta charset="UTF-8">
  <title>Draft Proposals – STI Activity System</title>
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

    .drafts-actions {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      flex-wrap: nowrap;
    }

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

      .table-wrap table tbody tr td.col-actions {
        border-top: 1px solid var(--border, #e2e8f0) !important;
        padding-top: 8px !important;
        margin-top: 6px !important;
      }

      .drafts-actions {
        display: flex !important;
        flex-direction: column !important;
        width: 100% !important;
        gap: 8px !important;
      }

      .drafts-actions .btn {
        width: 100% !important;
        justify-content: center !important;
        height: 38px !important;
        display: flex !important;
      }
    }
  </style>
</head>

<body class="theme-faculty">
  <?php include __DIR__ . '/../includes/sidebar.php'; ?>
  <div class="main-wrap">
    <header class="topbar">
      <div class="page-title">Draft Proposals</div>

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

      <!-- Local Offline Drafts Container -->
      <div id="localDraftsContainer" style="display:none; margin-bottom:16px;"></div>

      <div class="card">
        <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
          <div>
            <h2 style="margin:0; font-size:1.15rem; font-weight:800; color:var(--text-main);">Unsubmitted Draft Proposals</h2>
            <p style="margin:2px 0 0; font-size:0.82rem; color:var(--text-muted);">Proposals saved as drafts that have not yet been submitted for review.</p>
          </div>
          <span class="badge badge-secondary" style="font-weight:700; font-size:0.8rem; padding:6px 12px;">
            <?= $totalDrafts ?> Draft<?= $totalDrafts === 1 ? '' : 's' ?>
          </span>
        </div>
        <div class="card-body" style="padding:0;">
          <div class="table-wrap">
            <table style="width:100%; border-collapse:collapse;">
              <thead>
                <tr>
                  <th style="padding:11px 14px; font-size:0.68rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:var(--text-muted); border-bottom:1px solid var(--border); background:var(--border-light, #F8FAFD); text-align:left;">Activity Title & Proponent</th>
                  <th style="padding:11px 14px; font-size:0.68rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:var(--text-muted); border-bottom:1px solid var(--border); background:var(--border-light, #F8FAFD); text-align:left; width:15%;">Target Date</th>
                  <th style="padding:11px 14px; font-size:0.68rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:var(--text-muted); border-bottom:1px solid var(--border); background:var(--border-light, #F8FAFD); text-align:left; width:18%;">Last Updated</th>
                  <th style="padding:11px 14px; font-size:0.68rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:var(--text-muted); border-bottom:1px solid var(--border); background:var(--border-light, #F8FAFD); text-align:left; width:12%;">Status</th>
                  <th style="padding:11px 14px; font-size:0.68rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:var(--text-muted); border-bottom:1px solid var(--border); background:var(--border-light, #F8FAFD); text-align:right; width:180px;">Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($activities)): ?>
                  <tr>
                    <td colspan="5" style="text-align:center; padding:36px; color:var(--text-muted);">
                      <div style="font-size:1.8rem; margin-bottom:8px;">📝</div>
                      <strong style="display:block; font-size:0.95rem; color:var(--text-main); margin-bottom:4px;">No Draft Proposals Found</strong>
                      <p style="margin:0; font-size:0.84rem;">You do not have any unsubmitted draft proposals. Click "+ New Proposal" above to start drafting.</p>
                    </td>
                  </tr>
                <?php else:
                  $collabMap = function_exists('getCollaboratorNamesMap') ? getCollaboratorNamesMap($db, $activities) : [];
                  foreach ($activities as $a): ?>
                  <tr>
                    <td>
                      <a href="<?= BASE_URL ?>/faculty/proposal-edit.php?id=<?= (int)$a['id'] ?>" style="font-weight:700; color:var(--accent, #0284c7); text-decoration:none; display:block; margin-bottom:3px; font-size:0.95rem;">
                        <?= htmlspecialchars($a['title'] ?: 'Untitled Draft Proposal') ?>
                      </a>
                      <?= renderActivityOwnerSubtext($a, $collabMap, $user['name'] ?? '') ?>
                    </td>
                    <td style="font-size:0.83rem; color:var(--text-main);">
                      <?= !empty($a['event_date']) ? date('M j, Y', strtotime($a['event_date'])) : '<span style="color:var(--text-muted); font-style:italic;">Not set</span>' ?>
                    </td>
                    <td style="font-size:0.8rem; color:var(--text-muted);">
                      <?= !empty($a['updated_at']) ? date('M j, Y g:i A', strtotime($a['updated_at'])) : '—' ?>
                    </td>
                    <td>
                      <span class="badge" style="background:#94a3b8; color:#fff; padding:4px 9px; border-radius:999px; font-size:0.72rem; font-weight:700;">
                        Draft
                      </span>
                    </td>
                    <td class="col-actions" style="text-align:right;">
                      <div class="drafts-actions">
                        <a href="<?= BASE_URL ?>/faculty/proposal-edit.php?id=<?= (int)$a['id'] ?>" class="btn btn-primary btn-sm">
                          ✏️ Edit
                        </a>
                        <button type="button" class="btn btn-outline btn-sm btn-delete-draft" 
                                onclick="confirmDeleteDraft(<?= (int)$a['id'] ?>, '<?= htmlspecialchars(addslashes($a['title'] ?: 'Untitled Draft'), ENT_QUOTES) ?>')"
                                style="color:#dc2626; border-color:#fca5a5;">
                          🗑️ Delete
                        </button>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
      <?= renderProposalListPagination($pg['page'], $pg['totalPages'], ['q' => $search]) ?>
    </div>
  </div>

  <!-- Delete Draft Form (Hidden) -->
  <form id="deleteDraftForm" method="POST" action="<?= BASE_URL ?>/faculty/drafts.php" style="display:none;">
    <input type="hidden" name="action" value="delete_draft">
    <input type="hidden" name="activity_id" id="deleteDraftActivityId" value="">
  </form>

  <script>
  function confirmDeleteDraft(id, title) {
    if (confirm('Are you sure you want to delete the draft proposal "' + title + '"? This action cannot be undone.')) {
      document.getElementById('deleteDraftActivityId').value = id;
      document.getElementById('deleteDraftForm').submit();
    }
  }
  </script>
  <script src="<?= BASE_URL ?>/assets/js/offline-drafts.js?v=<?= time() ?>"></script>
</body>
</html>
