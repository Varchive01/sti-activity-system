<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/superadmin-common.php';

[$user, $db, $bodyClass] = saInitPage();

$actionMsg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAct = trim((string)($_POST['lookup_action'] ?? ''));
    if ($postAct === 'add_term') {
        $tName  = trim((string)($_POST['term_name'] ?? ''));
        $tYear  = trim((string)($_POST['academic_year'] ?? ''));
        $tStart = !empty($_POST['start_date']) ? $_POST['start_date'] : null;
        $tEnd   = !empty($_POST['end_date']) ? $_POST['end_date'] : null;
        if ($tName !== '' && $tYear !== '') {
            $db->prepare("INSERT INTO academic_terms (term_name, academic_year, start_date, end_date, is_active) VALUES (?, ?, ?, ?, 1)")
               ->execute([$tName, $tYear, $tStart, $tEnd]);
            logSystemAuditEvent('lookup_table', 'add_academic_term', "Added academic term: {$tName} ({$tYear})", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
            $actionMsg = "Academic term '{$tName} ({$tYear})' added.";
        }
    } elseif ($postAct === 'edit_term') {
        $termId = (int)($_POST['term_id'] ?? 0);
        $tName  = trim((string)($_POST['term_name'] ?? ''));
        $tYear  = trim((string)($_POST['academic_year'] ?? ''));
        $tStart = !empty($_POST['start_date']) ? $_POST['start_date'] : null;
        $tEnd   = !empty($_POST['end_date']) ? $_POST['end_date'] : null;
        if ($termId > 0 && $tName !== '' && $tYear !== '') {
            $db->prepare("UPDATE academic_terms SET term_name = ?, academic_year = ?, start_date = ?, end_date = ? WHERE id = ?")
               ->execute([$tName, $tYear, $tStart, $tEnd, $termId]);
            logSystemAuditEvent('lookup_table', 'edit_academic_term', "Updated academic term #{$termId}: {$tName} ({$tYear})", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
            $actionMsg = "Academic term '{$tName} ({$tYear})' updated.";
        }
    } elseif ($postAct === 'toggle_term') {
        $termId = (int)($_POST['term_id'] ?? 0);
        if ($termId > 0) {
            $db->prepare("UPDATE academic_terms SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?")->execute([$termId]);
            logSystemAuditEvent('lookup_table', 'toggle_academic_term', "Toggled status for academic term #{$termId}", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
            $actionMsg = "Academic term status updated.";
        }
    } elseif ($postAct === 'delete_term') {
        $termId = (int)($_POST['term_id'] ?? 0);
        if ($termId > 0) {
            $db->prepare("DELETE FROM academic_terms WHERE id = ?")->execute([$termId]);
            logSystemAuditEvent('lookup_table', 'delete_academic_term', "Removed academic term #{$termId}", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
            $actionMsg = "Academic term deleted.";
        }
    } elseif ($postAct === 'save_semester_labels') {
        $semCfg = [
            'sem1_label'  => trim((string)($_POST['sem1_label'] ?? '1st Semester')) ?: '1st Semester',
            'sem1_months' => trim((string)($_POST['sem1_months'] ?? 'Aug–Dec')) ?: 'Aug–Dec',
            'sem2_label'  => trim((string)($_POST['sem2_label'] ?? '2nd Semester')) ?: '2nd Semester',
            'sem2_months' => trim((string)($_POST['sem2_months'] ?? 'Jan–June')) ?: 'Jan–June',
        ];
        saveSystemConfigValue($db, 'semester_config', $semCfg);
        logSystemAuditEvent('system_config', 'save_semester_labels', 'Updated semester labels and month ranges', (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
        $actionMsg = "Semester labels and month ranges saved.";
    }
}

$academicTerms = $db->query("SELECT * FROM academic_terms ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$dynSemesters  = getDynamicSemesterConfig($db);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Academic Terms &amp; Semesters – System Administrator</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
  <?= saSharedStyles() ?>
</head>
<body class="<?= htmlspecialchars($bodyClass) ?>">
  <?php include __DIR__ . '/../includes/sidebar.php'; ?>
  <div class="main-wrap">
    <header class="topbar">
      <div class="page-title">Academic Terms &amp; Semesters</div>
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
        <div class="card-header">
          <div>
            <h2 style="margin:0;">📅 Academic Terms &amp; School Years (<?= count($academicTerms) ?>)</h2>
            <span style="font-size:0.78rem; color:var(--text-muted);">Create, edit, activate/deactivate, or delete academic terms and date ranges.</span>
          </div>
        </div>
        <div class="card-body">
          <div class="table-wrap" style="margin-bottom:16px;">
            <table style="width:100%; font-size:0.82rem;">
              <thead>
                <tr><th>Term</th><th>Academic Year</th><th>Period</th><th>Status</th><th style="text-align:right;">Actions</th></tr>
              </thead>
              <tbody>
                <?php if (empty($academicTerms)): ?>
                  <tr><td colspan="5" style="text-align:center; padding:24px; color:var(--text-muted);">No academic terms recorded yet.</td></tr>
                <?php else: foreach ($academicTerms as $at): ?>
                  <tr>
                    <td><strong><?= htmlspecialchars($at['term_name']) ?></strong></td>
                    <td><?= htmlspecialchars($at['academic_year']) ?></td>
                    <td><?= htmlspecialchars(($at['start_date'] ?: 'TBA') . ' → ' . ($at['end_date'] ?: 'TBA')) ?></td>
                    <td><span class="badge <?= !empty($at['is_active']) ? 'badge-success' : 'badge-secondary' ?>"><?= !empty($at['is_active']) ? 'Active' : 'Inactive' ?></span></td>
                    <td style="text-align:right; white-space:nowrap;">
                      <button type="button" class="btn btn-outline btn-sm" style="padding:3px 9px; font-size:0.75rem;" onclick="openEditTermModal(<?= (int)$at['id'] ?>, <?= htmlspecialchars(json_encode($at['term_name']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($at['academic_year']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($at['start_date'] ?? ''), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($at['end_date'] ?? ''), ENT_QUOTES) ?>)">Edit</button>
                      <form method="POST" style="display:inline;">
                        <input type="hidden" name="lookup_action" value="toggle_term">
                        <input type="hidden" name="term_id" value="<?= (int)$at['id'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm" style="padding:3px 9px; font-size:0.75rem;"><?= !empty($at['is_active']) ? 'Deactivate' : 'Activate' ?></button>
                      </form>
                      <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this academic term permanently?');">
                        <input type="hidden" name="lookup_action" value="delete_term">
                        <input type="hidden" name="term_id" value="<?= (int)$at['id'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm" style="padding:3px 9px; font-size:0.75rem; color:#dc2626; border-color:#fca5a5;">Delete</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>

          <h3 style="margin:0 0 10px 0; font-size:0.95rem;">➕ Add New Academic Term</h3>
          <form method="POST" class="sa-term-form">
            <input type="hidden" name="lookup_action" value="add_term">
            <div>
              <label class="form-label" style="font-size:0.78rem;">Term Name</label>
              <input type="text" name="term_name" class="form-control" placeholder="e.g. 1st Semester" required>
            </div>
            <div>
              <label class="form-label" style="font-size:0.78rem;">Academic Year</label>
              <input type="text" name="academic_year" class="form-control" placeholder="e.g. AY 2027-2028" required>
            </div>
            <div>
              <label class="form-label" style="font-size:0.78rem;">Start Date</label>
              <input type="date" name="start_date" class="form-control">
            </div>
            <div>
              <label class="form-label" style="font-size:0.78rem;">End Date</label>
              <input type="date" name="end_date" class="form-control">
            </div>
            <button type="submit" class="btn btn-primary btn-sm" style="grid-column:1 / -1;">+ Add Academic Term</button>
          </form>
        </div>
      </div>

      <div class="card">
        <div class="card-header">
          <div>
            <h2 style="margin:0;">🗓️ Semester Labels &amp; Active Month Ranges</h2>
            <span style="font-size:0.78rem; color:var(--text-muted);">Customize semester dropdown labels shown in proposal creation and editing forms.</span>
          </div>
        </div>
        <div class="card-body">
          <form method="POST">
            <input type="hidden" name="lookup_action" value="save_semester_labels">
            <div class="sa-grid-2" style="margin-bottom:14px;">
              <div class="responsive-grid-2" style="gap:10px;">
                <div>
                  <label class="form-label" style="font-weight:700;">1st Semester Label</label>
                  <input type="text" name="sem1_label" class="form-control" value="<?= htmlspecialchars($dynSemesters['sem1_label']) ?>">
                </div>
                <div>
                  <label class="form-label" style="font-weight:700;">1st Semester Months</label>
                  <input type="text" name="sem1_months" class="form-control" value="<?= htmlspecialchars($dynSemesters['sem1_months']) ?>">
                </div>
              </div>
              <div class="responsive-grid-2" style="gap:10px;">
                <div>
                  <label class="form-label" style="font-weight:700;">2nd Semester Label</label>
                  <input type="text" name="sem2_label" class="form-control" value="<?= htmlspecialchars($dynSemesters['sem2_label']) ?>">
                </div>
                <div>
                  <label class="form-label" style="font-weight:700;">2nd Semester Months</label>
                  <input type="text" name="sem2_months" class="form-control" value="<?= htmlspecialchars($dynSemesters['sem2_months']) ?>">
                </div>
              </div>
            </div>
            <button type="submit" class="btn btn-primary btn-sm">💾 Save Semester Settings</button>
          </form>
        </div>
      </div>
    </div>
  </div>

  <!-- Edit Academic Term Modal -->
  <div id="editTermModal" class="sa-modal-overlay" style="display:none;" role="dialog" aria-modal="true">
    <div class="sa-modal-card" style="max-width:460px;">
      <div class="sa-modal-header">
        <h3 style="margin:0; font-size:1rem;">✏️ Edit Academic Term</h3>
        <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('editTermModal').style.display='none'">✕</button>
      </div>
      <form method="POST">
        <div class="sa-modal-body" style="display:flex; flex-direction:column; gap:10px;">
          <input type="hidden" name="lookup_action" value="edit_term">
          <input type="hidden" name="term_id" id="edit_term_id">
          <div>
            <label class="form-label">Term Name</label>
            <input type="text" name="term_name" id="edit_term_name" class="form-control" required>
          </div>
          <div>
            <label class="form-label">Academic Year</label>
            <input type="text" name="academic_year" id="edit_term_year" class="form-control" required>
          </div>
          <div class="responsive-grid-2" style="gap:10px;">
            <div>
              <label class="form-label">Start Date</label>
              <input type="date" name="start_date" id="edit_term_start" class="form-control">
            </div>
            <div>
              <label class="form-label">End Date</label>
              <input type="date" name="end_date" id="edit_term_end" class="form-control">
            </div>
          </div>
        </div>
        <div class="sa-modal-footer">
          <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('editTermModal').style.display='none'">Cancel</button>
          <button type="submit" class="btn btn-primary btn-sm">Save Changes</button>
        </div>
      </form>
    </div>
  </div>

  <?php include __DIR__ . '/../includes/superadmin-help-modal.php'; ?>
  <script>
    function openEditTermModal(id, name, yr, start, end) {
      document.getElementById('edit_term_id').value = id;
      document.getElementById('edit_term_name').value = name || '';
      document.getElementById('edit_term_year').value = yr || '';
      document.getElementById('edit_term_start').value = start || '';
      document.getElementById('edit_term_end').value = end || '';
      document.getElementById('editTermModal').style.display = 'flex';
    }
    var etm = document.getElementById('editTermModal');
    if (etm) etm.addEventListener('click', function(e) { if (e.target === etm) etm.style.display = 'none'; });
  </script>
</body>
</html>
