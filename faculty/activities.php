<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
requireRole('faculty', 'program_head', 'admin1', 'admin2');
$user = currentUser();
$db   = getDB();

$search     = sanitize($_GET['q']       ?? '');
$filterStat = sanitize($_GET['status']  ?? '');
$activeTab  = sanitize($_GET['tab']     ?? '');
$page       = max(1,(int)($_GET['page'] ?? 1));
$perPage    = 10;
$offset     = ($page-1)*$perPage;
$isDualRoleApprover = in_array($user['role'], ['admin1', 'admin2'], true);

// Schema capability checks (Ensures zero 500 crashes if columns/tables are missing or pending migration)
$hasCollabTable = hasCollaboratorsTable($db);
$hasTasksTable  = hasFacultyTasksTable($db);
$hasArchivedCol = hasActivityArchiveColumn($db);

$myProposalCounts = ['all' => 0, 'drafts' => 0, 'under_review' => 0, 'returned' => 0, 'approved' => 0, 'rejected' => 0];
if ($isDualRoleApprover) {
    $validTabs = ['all', 'drafts', 'under_review', 'returned', 'approved', 'rejected'];
    if (!in_array($activeTab, $validTabs, true)) {
        $activeTab = 'all';
    }
    try {
        $notArchCond = $hasArchivedCol ? "(is_archived IS NULL OR is_archived = 0)" : "1=1";
        $cntStmt = $db->prepare("
            SELECT
                COUNT(*) AS cnt_all,
                SUM(status = 'draft') AS cnt_drafts,
                SUM(status IN ('submitted', 'under_review', 'resubmitted', 'endorsed', 'pending_final_approval', 'pending_dean_approval')) AS cnt_review,
                SUM(status = 'returned_for_revision') AS cnt_returned,
                SUM(status IN ('approved', 'completed')) AS cnt_approved,
                SUM(status = 'rejected') AS cnt_rejected
            FROM activities
            WHERE faculty_id = ? AND {$notArchCond}
        ");
        $cntStmt->execute([(int)$user['id']]);
        $cntRow = $cntStmt->fetch(PDO::FETCH_ASSOC);
        if ($cntRow) {
            $myProposalCounts = [
                'all'          => (int)($cntRow['cnt_all'] ?? 0),
                'drafts'       => (int)($cntRow['cnt_drafts'] ?? 0),
                'under_review' => (int)($cntRow['cnt_review'] ?? 0),
                'returned'     => (int)($cntRow['cnt_returned'] ?? 0),
                'approved'     => (int)($cntRow['cnt_approved'] ?? 0),
                'rejected'     => (int)($cntRow['cnt_rejected'] ?? 0),
            ];
        }
    } catch (\Throwable $e) {
        error_log("My Proposals counts error: " . $e->getMessage());
    }
}

if ($user['role'] === 'program_head') {
    $scope = sanitize($_GET['scope'] ?? 'department');
    if ($scope === 'my') {
        header("Location: " . BASE_URL . "/faculty/my-activities.php" . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : ''));
        exit;
    }
    $userDept = resolveUserDepartment($db, $user);
    $deptCond = buildDepartmentSqlCondition('u_creator.department', $userDept);
    // Department Activities strictly display Approved and Completed events under their respective department,
    // excluding the logged-in Program Head's own created proposals (which live under My Activities).
    $where  = "EXISTS (SELECT 1 FROM users u_creator WHERE u_creator.id = a.faculty_id AND {$deptCond}) AND a.faculty_id != ? AND a.status IN ('approved', 'completed')";
    $params = [(int)$user['id']];
} elseif ($isDualRoleApprover) {
    // Dual-role approvers (admin1 / admin2) monitor strictly their own created proposals here
    $where  = "a.faculty_id = ?";
    $params = [(int)$user['id']];
} else {
    $where  = buildFacultyVisibleScopeSql((int)$user['id'], $db, 'a', true) . " AND (a.status != 'draft' OR a.faculty_id = " . (int)$user['id'] . ")";
    $params = [];
}

if ($search) {
    $where .= " AND a.title LIKE ?";
    $params[] = "%$search%";
}

if ($filterStat === 'archived') {
    if ($hasArchivedCol) {
        $where .= " AND a.is_archived = 1";
    } else {
        // If archived column is not present on database, archive filter yields empty cleanly
        $where .= " AND 1=0";
    }
} else {
    if ($hasArchivedCol) {
        $where .= " AND (a.is_archived IS NULL OR a.is_archived = 0)";
    }
    if ($filterStat) {
        if ($user['role'] === 'program_head') {
            if (in_array(strtolower($filterStat), ['approved', 'completed'], true)) {
                $where .= " AND a.status = ?";
                $params[] = $filterStat;
            } else {
                $where .= " AND 1=0";
            }
        } elseif (in_array(strtolower($filterStat), ['under_review', 'submitted'], true)) {
            $where .= " AND a.status IN ('submitted', 'under_review')";
        } else {
            $where .= " AND a.status=?";
            $params[] = $filterStat;
        }
    } elseif ($isDualRoleApprover && $activeTab !== 'all') {
        $tabSqlMap = [
            'drafts'       => "a.status = 'draft'",
            'under_review' => "a.status IN ('submitted', 'under_review', 'resubmitted', 'endorsed', 'pending_final_approval', 'pending_dean_approval')",
            'returned'     => "a.status = 'returned_for_revision'",
            'approved'     => "a.status IN ('approved', 'completed')",
            'rejected'     => "a.status = 'rejected'",
        ];
        if (isset($tabSqlMap[$activeTab])) {
            $where .= " AND " . $tabSqlMap[$activeTab];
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

    $acts = $db->prepare("
        SELECT a.*,
               u_owner.name AS faculty_name,
               COALESCE(
                   NULLIF(TRIM(a.revision_notes), ''),
                   (SELECT al.notes FROM approval_logs al WHERE al.activity_id = a.id AND al.action IN ('returned', 'returned_for_revision', 'rejected') ORDER BY al.id DESC LIMIT 1)
               ) AS latest_reviewer_notes
        FROM activities a
        LEFT JOIN users u_owner ON a.faculty_id = u_owner.id
        WHERE $where
        ORDER BY a.updated_at DESC
        LIMIT $perPage OFFSET $offset
    ");
    $acts->execute($params);
    $activities = $acts->fetchAll();
} catch (\Throwable $e) {
    error_log("Faculty activities query fallback triggered: " . $e->getMessage());
    try {
        $safeWhere = "a.faculty_id = ?";
        $safeParams = [$user['id']];
        if ($search) {
            $safeWhere .= " AND a.title LIKE ?";
            $safeParams[] = "%$search%";
        }
        $safeTotal = $db->prepare("SELECT COUNT(*) FROM activities a WHERE $safeWhere");
        $safeTotal->execute($safeParams);
        $totalCount = (int)$safeTotal->fetchColumn();
        $totalPages = max(1, (int)ceil($totalCount / $perPage));

        $safeActs = $db->prepare("SELECT a.*, u_owner.name AS faculty_name FROM activities a LEFT JOIN users u_owner ON a.faculty_id = u_owner.id WHERE $safeWhere ORDER BY a.updated_at DESC LIMIT $perPage OFFSET $offset");
        $safeActs->execute($safeParams);
        $activities = $safeActs->fetchAll();
    } catch (\Throwable $e2) {
        error_log("Fatal fallback failure on faculty activities: " . $e2->getMessage());
        $totalCount = 0;
        $totalPages = 1;
        $activities = [];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="base-url" content="<?= BASE_URL ?>">
<meta name="current-user" data-id="<?= (int)$user['id'] ?>" data-role="<?= htmlspecialchars($user['role']) ?>" data-dept="<?= htmlspecialchars($user['dept'] ?? '') ?>">
<title><?= ($user['role'] === 'program_head') ? 'Department Activities' : ($isDualRoleApprover ? 'My Proposals' : 'My Activities') ?> – STI Activity System</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
<style>
  @media (max-width: 767.98px) {
    .filters {
      flex-direction: column !important;
      align-items: stretch !important;
      gap: 10px !important;
    }
    .filters .form-control,
    .filters input[type="text"],
    .filters input[type="search"],
    .filters select,
    .filters select.form-control,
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
      max-width: 100% !important;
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
      box-shadow: 0 1px 3px rgba(0,0,0,0.05) !important;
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

  /* Filter Controls */
  .filters {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 20px;
    flex-wrap: wrap;
  }

  .filters .form-control,
  .filters input[type="text"],
  .filters input[type="search"],
  .filters select,
  .filters select.form-control {
    height: 38px;
    padding: 8px 14px;
    font-size: 0.84rem;
    border-radius: var(--radius-sm, 8px);
    border: 1.5px solid var(--border);
    background: var(--bg-card);
    color: var(--text-main);
    box-sizing: border-box;
    transition: border-color .18s ease, box-shadow .18s ease;
    outline: none;
  }

  .filters .form-control::placeholder,
  .filters input[type="text"]::placeholder {
    color: var(--text-muted);
    opacity: 0.85;
  }

  .filters .form-control:focus,
  .filters input[type="text"]:focus,
  .filters select:focus,
  .filters select.form-control:focus {
    border-color: var(--accent, var(--sti-blue));
    box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.15);
  }

  .filters select option,
  .filters select.form-control option {
    background: var(--bg-card);
    color: var(--text-main);
  }

  .filters .btn {
    height: 38px;
    padding: 0 16px;
    font-size: 0.82rem;
    font-weight: 600;
    border-radius: var(--radius-sm, 8px);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    box-sizing: border-box;
    white-space: nowrap;
    text-decoration: none;
    transition: all 0.15s ease;
  }

  .filters .btn-primary {
    background: var(--accent, var(--sti-blue));
    border: 1px solid var(--accent, var(--sti-blue));
    color: #fff;
  }

  .filters .btn-primary:hover {
    filter: brightness(1.08);
    box-shadow: 0 2px 8px rgba(2, 132, 199, 0.25);
  }

  .filters .btn-outline {
    border: 1.5px solid var(--border);
    background: transparent;
    color: var(--text-secondary);
  }

  .filters .btn-outline:hover {
    border-color: var(--accent, var(--sti-blue));
    color: var(--accent, var(--sti-blue));
    background: var(--accent-lt, rgba(2, 132, 199, 0.08));
  }

  .filters-count {
    margin-left: auto;
    font-size: 0.82rem;
    color: var(--text-muted);
    font-weight: 500;
    white-space: nowrap;
  }

  /* Activities Card & Table Refinements */
  .activities-card {
    background: var(--bg-card);
    border-radius: 14px;
    border: 1px solid var(--border);
    box-shadow: var(--shadow-sm);
    overflow: hidden;
  }

  .activities-card .table-wrap {
    border: none;
    border-radius: 0;
    background: transparent;
    overflow-x: auto;
    scrollbar-width: thin;
  }

  .activity-table {
    width: 100%;
    border-collapse: collapse;
    table-layout: fixed;
    box-sizing: border-box;
  }

  .activity-table th,
  .activity-table td {
    box-sizing: border-box;
    overflow: hidden;
  }

  .activity-table th {
    padding: 11px 14px;
    font-size: 0.68rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--text-muted);
    border-bottom: 1px solid var(--border);
    background: var(--border-light, #F8FAFD);
    text-align: left;
    white-space: nowrap;
  }

  [data-theme="dark"] .activity-table th {
    background: rgba(255, 255, 255, 0.03);
  }

  .activity-table td {
    padding: 12px 14px;
    border-bottom: 1px solid var(--border);
    vertical-align: middle;
    color: var(--text-main);
    font-size: 0.80rem;
    transition: background 0.12s ease;
  }

  .activity-table tbody tr:last-child td {
    border-bottom: none;
  }

  .activity-table tbody tr:hover td {
    background: rgba(2, 132, 199, 0.03);
  }

  [data-theme="dark"] .activity-table tbody tr:hover td {
    background: rgba(255, 255, 255, 0.03);
  }

  /* Flexible Column Sizing (Desktop):
     The Activity Title column is flexible (width: auto) so it absorbs all available
     space when the sidebar is collapsed and compresses naturally when the sidebar is open.
     Non-title columns have defined widths tailored to their content.
     The Actions column is guaranteed enough room for both View and Post-Event buttons. */
  @media (min-width: 768px) {
    .filters input[name="q"] { max-width: 280px; }
    .filters select[name="status"] { max-width: 180px; }
    .col-title   { width: auto; min-width: 170px; }
    .col-date    { width: 110px; }
    .col-venue   { width: 125px; }
    .col-source  { width: 95px; }
    .col-status  { width: 115px; }
    .col-updated { width: 105px; }
    .col-actions { width: 215px; min-width: 205px; text-align: right; }

    .activity-table th.col-actions,
    .activity-table td.col-actions {
      text-align: right;
      padding-left: 4px;
      padding-right: 14px;
      overflow: visible;
    }

    /* When sidebar is collapsed, distribute additional width gracefully */
    body.sidebar-collapsed .col-venue { width: 145px; }
    body.sidebar-collapsed .col-actions { width: 220px; }
  }

  /* Content typography inside cells */
  .act-title {
    font-weight: 600;
    color: var(--text-main);
    line-height: 1.35;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    word-break: break-word;
    text-decoration: none;
    transition: color 0.12s ease;
  }

  .act-title:hover {
    color: var(--accent, var(--sti-blue));
  }

  .act-date {
    color: var(--text-secondary);
    font-size: 0.78rem;
    font-weight: 500;
    white-space: nowrap;
  }

  .act-venue {
    color: var(--text-muted);
    font-size: 0.78rem;
    display: block;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .act-updated {
    color: var(--text-muted);
    font-size: 0.78rem;
    white-space: nowrap;
  }

  /* Badges */
  .activity-table .badge {
    padding: 3px 8px;
    font-size: 0.67rem;
    font-weight: 700;
    border-radius: 999px;
    white-space: nowrap;
    line-height: 1.35;
    display: inline-flex;
    align-items: center;
    gap: 4px;
  }

  [data-theme="dark"] .badge-dark {
    background: rgba(255, 255, 255, 0.12);
    color: #F8FAFC;
    border: 1px solid rgba(255, 255, 255, 0.18);
  }

  /* Actions column */
  .act-actions {
    display: inline-flex;
    align-items: center;
    justify-content: flex-end;
    gap: 5px;
    white-space: nowrap;
    flex-wrap: nowrap;
  }

  .activity-table td .btn {
    padding: 4px 9px;
    height: 27px;
    font-size: 0.72rem;
    font-weight: 600;
    border-radius: 6px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
    box-sizing: border-box;
    white-space: nowrap;
    flex-shrink: 0;
    transition: all 0.15s ease;
  }

  .activity-table td .btn-outline {
    border: 1px solid var(--border);
    color: var(--text-main);
    background: transparent;
  }

  .activity-table td .btn-outline:hover {
    border-color: var(--accent, var(--sti-blue));
    color: var(--accent, var(--sti-blue));
    background: var(--accent-lt, rgba(2, 132, 199, 0.08));
  }

  .activity-table td .btn-primary {
    background: var(--accent, var(--sti-blue));
    border: 1px solid var(--accent, var(--sti-blue));
    color: #fff;
  }

  .activity-table td .btn-primary:hover {
    filter: brightness(1.08);
    box-shadow: 0 2px 6px rgba(2, 132, 199, 0.25);
  }

  .activity-table td .btn-success {
    background: #16A34A;
    border: 1px solid #16A34A;
    color: #fff;
  }

  .activity-table td .btn-success:hover {
    filter: brightness(1.08);
    box-shadow: 0 2px 6px rgba(22, 163, 74, 0.25);
  }

  [data-theme="dark"] .activity-table td .btn-success {
    background: rgba(34, 197, 94, 0.18);
    border-color: rgba(74, 222, 128, 0.35);
    color: #4ADE80;
  }

  [data-theme="dark"] .activity-table td .btn-success:hover {
    background: rgba(34, 197, 94, 0.28);
    color: #86EFAC;
  }

  /* Pagination dark mode refinements */
  [data-theme="dark"] .pagination a,
  [data-theme="dark"] .pagination span {
    background: var(--bg-card);
    border-color: var(--border);
    color: var(--text-main);
  }

  [data-theme="dark"] .pagination a:hover {
    background: rgba(2, 132, 199, 0.18);
    border-color: var(--sti-blue);
    color: #38BDF8;
  }

  /* Typography Consistency: All Visible Text on Faculty My Activities uses Plus Jakarta Sans */
  body.theme-faculty,
  body.theme-faculty *,
  body.theme-faculty *::before,
  body.theme-faculty *::after,
  body,
  h1, h2, h3, h4, h5, h6,
  .page-title,
  .topbar .page-title,
  .brand,
  .sidebar-logo .brand,
  .topbar-profile,
  .topbar-user-name,
  .topbar-user-role,
  .topbar-avatar,
  .filters,
  .filters .form-control,
  .filters input,
  .filters select,
  .filters button,
  .filters-count,
  .activities-card,
  .activity-table,
  .activity-table th,
  .activity-table td,
  .act-title,
  .act-date,
  .act-venue,
  .act-updated,
  .badge,
  .btn,
  .pagination,
  .pagination a,
  .pagination span,
  .notif-dropdown,
  .notif-header h3,
  .notif-modal h3,
  .notif-msg,
  .notif-time,
  label,
  input,
  button,
  select,
  textarea {
    font-family: 'Plus Jakarta Sans', sans-serif !important;
  }

  /* Dual-Role My Proposals Summary Cards & Filter Tabs */
  .my-prop-summary-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 10px;
    margin-bottom: 16px;
  }
  @media (min-width: 1025px) {
    .my-prop-summary-grid {
      grid-template-columns: repeat(6, minmax(0, 1fr));
      gap: 12px;
    }
  }
  @media (max-width: 768px) {
    .my-prop-summary-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 8px;
    }
  }
  .my-prop-mini-card {
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 10px 12px;
    text-decoration: none;
    color: inherit;
    display: flex;
    flex-direction: column;
    gap: 2px;
    transition: border-color .15s ease, transform .15s ease, box-shadow .15s ease;
  }
  .my-prop-mini-card:hover,
  .my-prop-mini-card.active {
    border-color: var(--accent, var(--sti-blue));
    box-shadow: 0 2px 8px rgba(2, 132, 199, 0.14);
    transform: translateY(-1px);
  }
  .my-prop-mini-card.active {
    background: rgba(2, 132, 199, 0.06);
  }
  .my-prop-mini-val {
    font-size: 1.25rem;
    font-weight: 800;
    color: var(--text-main);
    line-height: 1.15;
  }
  .my-prop-mini-lbl {
    font-size: 0.72rem;
    font-weight: 600;
    color: var(--text-muted);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .my-prop-tabs {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 14px;
  }
  @media (max-width: 768px) {
    .my-prop-tabs {
      flex-wrap: nowrap;
      overflow-x: auto;
      padding-bottom: 4px;
      -webkit-overflow-scrolling: touch;
    }
  }
  .my-prop-tab {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 7px 13px;
    border-radius: 999px;
    border: 1px solid var(--border);
    background: var(--bg-card);
    color: var(--text-secondary);
    font-size: 0.78rem;
    font-weight: 600;
    text-decoration: none;
    white-space: nowrap;
    transition: all .15s ease;
  }
  .my-prop-tab:hover {
    border-color: var(--accent, var(--sti-blue));
    color: var(--accent, var(--sti-blue));
  }
  .my-prop-tab.active {
    background: var(--accent, var(--sti-blue));
    border-color: var(--accent, var(--sti-blue));
    color: #ffffff;
  }
  .my-prop-tab .tab-cnt {
    font-size: 0.7rem;
    font-weight: 700;
    padding: 1px 6px;
    border-radius: 999px;
    background: rgba(15, 23, 42, 0.08);
  }
  .my-prop-tab.active .tab-cnt {
    background: rgba(255, 255, 255, 0.24);
    color: #ffffff;
  }
  .stage-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 0.7rem;
    font-weight: 700;
    white-space: nowrap;
  }
  .stage-awaiting { background: #FEF3C7; color: #92400E; }
  .stage-returned { background: #FFEDD5; color: #C2410C; }
  .stage-approved { background: #DCFCE7; color: #166534; }
  .stage-rejected { background: #FEE2E2; color: #991B1B; }
  .stage-draft    { background: #F1F5F9; color: #475569; }
  .reviewer-feedback-box {
    margin-top: 6px;
    padding: 6px 10px;
    border-radius: 6px;
    background: #FFF7ED;
    border-left: 3px solid #EA580C;
    color: #9A3412;
    font-size: 0.74rem;
    line-height: 1.4;
    white-space: normal;
  }
  .reviewer-feedback-box.rejected-box {
    background: #FEF2F2;
    border-left-color: #DC2626;
    color: #991B1B;
  }
  [data-theme="dark"] .reviewer-feedback-box {
    background: rgba(234, 88, 12, 0.14);
    border-left-color: #fb923c;
    color: #fdba74;
  }
  [data-theme="dark"] .reviewer-feedback-box.rejected-box {
    background: rgba(220, 38, 38, 0.16);
    border-left-color: #f87171;
    color: #fca5a5;
  }

  @media (max-width: 767.98px) {
    .activities-card .table-wrap {
      overflow-x: hidden !important;
    }
    .activity-table td.col-title {
      font-size: 0.95rem;
      margin-bottom: 2px;
    }
    .activity-table td.col-actions {
      border-top: 1px solid var(--border);
      padding-top: 8px;
      margin-top: 6px;
    }
  }
</style>
</head>
<body class="theme-faculty">
<?php include __DIR__ . '/../includes/sidebar.php'; ?>
<div class="main-wrap">
  <header class="topbar">
    <div class="page-title"><?= ($user['role'] === 'program_head') ? 'Department Activities' : ($isDualRoleApprover ? 'My Proposals' : 'My Activities') ?></div>
    <div class="topbar-right">
      <button type="button" class="btn btn-outline btn-sm" onclick="openUniversalArchiveModal()" style="display:inline-flex;align-items:center;gap:6px;" title="Archive completed activities by month or overall"><span>📦</span> Universal Archive</button>
      <a href="<?= BASE_URL ?>/faculty/proposal-create.php" class="btn btn-primary btn-sm">+ New Proposal</a>
      <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
      <!-- User Profile Control -->
      <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
    </div>
  </header>
  <div class="content">

    <!-- Mobile Page Action Toolbar (Rendered cleanly below topbar on mobile) -->
    <div class="mobile-page-actions">
      <button type="button" class="btn btn-outline btn-sm" onclick="openUniversalArchiveModal()" title="Archive completed activities by month or overall"><span>📦</span> Universal Archive</button>
      <a href="<?= BASE_URL ?>/faculty/proposal-create.php" class="btn btn-primary btn-sm">+ New Proposal</a>
    </div>

    <?php if ($isDualRoleApprover):
      $tabDefs = [
        'all'          => ['label' => 'All',                   'count' => $myProposalCounts['all']],
        'drafts'       => ['label' => 'Drafts',                'count' => $myProposalCounts['drafts']],
        'under_review' => ['label' => 'Under Review',          'count' => $myProposalCounts['under_review']],
        'returned'     => ['label' => 'Returned for Revision', 'count' => $myProposalCounts['returned']],
        'approved'     => ['label' => 'Approved',              'count' => $myProposalCounts['approved']],
        'rejected'     => ['label' => 'Rejected',              'count' => $myProposalCounts['rejected']],
      ];
    ?>
    <div class="my-prop-summary-grid">
      <?php foreach ($tabDefs as $tKey => $tInfo): ?>
        <a href="?tab=<?= $tKey ?><?= $search ? '&q=' . urlencode($search) : '' ?>" class="my-prop-mini-card <?= ($activeTab === $tKey && !$filterStat) ? 'active' : '' ?>">
          <span class="my-prop-mini-val"><?= (int)$tInfo['count'] ?></span>
          <span class="my-prop-mini-lbl"><?= htmlspecialchars($tInfo['label']) ?></span>
        </a>
      <?php endforeach; ?>
    </div>
    <div class="my-prop-tabs">
      <?php foreach ($tabDefs as $tKey => $tInfo): ?>
        <a href="?tab=<?= $tKey ?><?= $search ? '&q=' . urlencode($search) : '' ?>" class="my-prop-tab <?= ($activeTab === $tKey && !$filterStat) ? 'active' : '' ?>">
          <span><?= htmlspecialchars($tInfo['label']) ?></span>
          <span class="tab-cnt"><?= (int)$tInfo['count'] ?></span>
        </a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <form method="GET" class="filters">
      <input type="text" name="q" class="form-control" placeholder="Search activities…" value="<?= htmlspecialchars($search) ?>">
      <select name="status" class="form-control">
        <option value="">All Statuses</option>
        <option value="archived" <?= ($filterStat==='archived')?'selected':'' ?>>📦 Archived</option>
        <?php 
        $statOptions = ($user['role'] === 'program_head')
            ? ['approved', 'completed']
            : ['draft', 'under_review', 'endorsed', 'pending_final_approval', 'returned_for_revision', 'approved', 'completed', 'rejected'];
        foreach ($statOptions as $s): 
        ?>
        <option value="<?= $s ?>" <?= ($filterStat===$s || ($s==='under_review' && $filterStat==='submitted'))?'selected':'' ?>><?= ucfirst(str_replace('_',' ',$s)) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-primary">Filter</button>
      <?php if ($search||$filterStat): ?><a href="activities.php" class="btn btn-outline">Clear</a><?php endif; ?>
      <span class="filters-count"><?= $totalCount ?> activities found</span>
    </form>

    <?php if (isset($_GET['saved'])): ?>
    <div class="alert alert-success">✓ Proposal saved successfully!</div>
    <?php endif; ?>

    <div class="card activities-card">
      <div class="card-body" style="padding:0;">
        <div class="table-wrap">
          <table class="activity-table">
            <thead>
              <tr>
                <th class="col-title">Title</th>
                <th class="col-date">Date</th>
                <th class="col-venue">Venue</th>
                <th class="col-source">Headed by</th>
                <th class="col-status"><?= $isDualRoleApprover ? 'Current Approval Stage' : 'Status' ?></th>
                <th class="col-updated">Last Updated</th>
                <th class="col-actions">Actions</th>
              </tr>
            </thead>
            <tbody>
            <?php if (empty($activities)): ?>
            <tr><td colspan="7" style="text-align:center;padding:40px;color:var(--text-muted);">
              <?= $search||$filterStat ? 'No activities match your search.' : ($user['role'] === 'program_head' ? 'No department activities yet.' : 'No activities yet.') ?>
              <?php if (!$search && !$filterStat): ?><br><a href="<?= BASE_URL ?>/faculty/proposal-create.php" style="color:var(--accent);">Create your first proposal →</a><?php endif; ?>
            </td></tr>
            <?php else:
              $collabMap = function_exists('getCollaboratorNamesMap') ? getCollaboratorNamesMap($db, $activities) : [];
              foreach($activities as $a): ?>
            <tr>
              <td class="col-title">
                <a href="<?= BASE_URL ?>/faculty/proposal-view.php?id=<?= $a['id'] ?>" class="act-title">
                  <?= htmlspecialchars($a['title']) ?>
                </a>
                <?= renderActivityOwnerSubtext($a, $collabMap, $user['name'] ?? '') ?>
                <?php
                  $revNoteText = trim((string)($a['latest_reviewer_notes'] ?? $a['revision_notes'] ?? ''));
                  if ($revNoteText !== ''):
                ?>
                  <?php if ($a['status'] === 'rejected'): ?>
                    <div class="reviewer-feedback-box rejected-box"><strong>Rejection Note:</strong> <?= nl2br(htmlspecialchars($revNoteText)) ?></div>
                  <?php elseif ($a['status'] === 'returned_for_revision'): ?>
                    <div class="reviewer-feedback-box"><strong>Reviewer Feedback:</strong> <?= nl2br(htmlspecialchars($revNoteText)) ?></div>
                  <?php else: ?>
                    <br><span class="text-sm" style="color:var(--warning);">⚠️ Revision notes</span>
                  <?php endif; ?>
                <?php endif; ?>
              </td>
              <td class="col-date"><span class="act-date"><?= $a['event_date'] ? date('M j, Y',strtotime($a['event_date'])) : '—' ?></span></td>
              <td class="col-venue"><span class="act-venue" title="<?= htmlspecialchars($a['venue']??'') ?>"><?= htmlspecialchars($a['venue']??'—') ?></span></td>
              <td class="col-source"><span class="badge badge-secondary"><?= ucfirst(str_replace('_',' ',$a['source'])) ?></span></td>
              <td class="col-status">
                <?php if ($isDualRoleApprover):
                  $st = $a['status'] ?? '';
                  $src = $a['source'] ?? 'faculty';
                  if ($st === 'draft') {
                      echo '<span class="stage-badge stage-draft">📝 Draft</span>';
                  } elseif (in_array($st, ['submitted', 'under_review', 'resubmitted'], true)) {
                      $awaiting = ($src === 'student_org') ? 'Awaiting Sir Ar-Jay' : 'Awaiting Sir Ian';
                      echo '<span class="stage-badge stage-awaiting">⏳ ' . $awaiting . '</span>';
                  } elseif ($st === 'endorsed') {
                      echo '<span class="stage-badge stage-awaiting">⏳ Awaiting Sir Ian</span>';
                  } elseif (in_array($st, ['pending_final_approval', 'pending_dean_approval'], true)) {
                      echo '<span class="stage-badge stage-awaiting">⏳ Awaiting Dean Yulo</span>';
                  } elseif ($st === 'returned_for_revision') {
                      echo '<span class="stage-badge stage-returned">↩️ Returned for Revision</span>';
                  } elseif ($st === 'approved') {
                      echo '<span class="stage-badge stage-approved">✅ Approved</span>';
                  } elseif ($st === 'completed') {
                      echo '<span class="stage-badge stage-approved">🏁 Completed</span>';
                  } elseif ($st === 'rejected') {
                      echo '<span class="stage-badge stage-rejected">❌ Rejected</span>';
                  } else {
                      echo getStatusBadge($st);
                  }
                else:
                  echo getStatusBadge($a['status']);
                endif; ?>
              </td>
              <td class="col-updated"><span class="act-updated"><?= date('M j, Y',strtotime($a['updated_at'])) ?></span></td>
              <td class="col-actions">
                <div class="act-actions">
                  <a href="<?= BASE_URL ?>/faculty/proposal-view.php?id=<?= $a['id'] ?>" class="btn btn-outline btn-sm">View</a>
                  <?php if ($isDualRoleApprover && $a['status'] === 'draft'): ?>
                  <a href="<?= BASE_URL ?>/faculty/proposal-edit.php?id=<?= $a['id'] ?>" class="btn btn-primary btn-sm">Resume Draft</a>
                  <?php elseif ($isDualRoleApprover && $a['status'] === 'returned_for_revision'): ?>
                  <a href="<?= BASE_URL ?>/faculty/proposal-edit.php?id=<?= $a['id'] ?>" class="btn btn-primary btn-sm">Edit &amp; Resubmit</a>
                  <?php elseif (in_array($a['status'], ['draft', 'submitted', 'returned_for_revision']) && canUserAccessActivity((int)$a['id'], 'modify', (int)$user['id'], $user['role'], $user['dept'] ?? '')): ?>
                  <a href="<?= BASE_URL ?>/faculty/proposal-edit.php?id=<?= $a['id'] ?>" class="btn btn-primary btn-sm">Edit</a>
                  <?php endif; ?>
                  <?php if ($a['status'] === 'draft' && canUserAccessActivity((int)$a['id'], 'modify', (int)$user['id'], $user['role'], $user['dept'] ?? '')): ?>
                  <button type="button" class="btn btn-danger btn-sm" onclick="confirmDeleteDraft(<?= (int)$a['id'] ?>, '<?= htmlspecialchars(addslashes($a['title']), ENT_QUOTES) ?>')">Delete</button>
                  <?php endif; ?>
                  <?php if (!empty($a['is_archived'])): ?>
                  <button type="button" class="btn btn-outline btn-sm" onclick="confirmUnarchiveActivity(<?= (int)$a['id'] ?>, '<?= htmlspecialchars(addslashes($a['title']), ENT_QUOTES) ?>')">Unarchive</button>
                  <?php elseif ($a['status'] === 'completed'): ?>
                  <button type="button" class="btn btn-outline btn-sm" onclick="confirmArchiveSingleActivity(<?= (int)$a['id'] ?>, '<?= htmlspecialchars(addslashes($a['title']), ENT_QUOTES) ?>')">Archive</button>
                  <?php endif; ?>
                  <?php if ($a['status']==='approved'): ?>
                  <a href="<?= BASE_URL ?>/faculty/post-event-form.php?activity_id=<?= $a['id'] ?>" class="btn btn-success btn-sm">Post-Event</a>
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
    <?php if ($totalPages > 1):
      $tabQ = ($isDualRoleApprover && $activeTab) ? '&tab=' . urlencode($activeTab) : '';
    ?>
    <div class="pagination">
      <?php if ($page > 1): ?><a href="?page=<?= $page-1 ?>&q=<?= urlencode($search) ?>&status=<?= urlencode($filterStat) . $tabQ ?>">← Prev</a><?php endif; ?>
      <?php for ($p=1;$p<=$totalPages;$p++): ?>
      <?php if (abs($p-$page)<=2||$p===1||$p===$totalPages): ?>
      <<?= $p===$page?'span class="active"':'a href="?page='.$p.'&q='.urlencode($search).'&status='.urlencode($filterStat).$tabQ.'"' ?>><?= $p ?></<?= $p===$page?'span':'a' ?>>
      <?php elseif (abs($p-$page)===3): echo '<span>…</span>'; endif; ?>
      <?php endfor; ?>
      <?php if ($page < $totalPages): ?><a href="?page=<?= $page+1 ?>&q=<?= urlencode($search) ?>&status=<?= urlencode($filterStat) . $tabQ ?>">Next →</a><?php endif; ?>
    </div>
    <?php endif; ?>

  </div>
</div>
<script src="<?= BASE_URL ?>/assets/js/offline-drafts.js?v=<?= time() ?>"></script>
</body>
</html>
