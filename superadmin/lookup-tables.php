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
    if ($postAct === 'add_org') {
        $oCode = strtoupper(trim((string)($_POST['org_code'] ?? '')));
        $oName = trim((string)($_POST['org_name'] ?? ''));
        $oDept = trim((string)($_POST['department'] ?? 'IT Department'));
        $oAdv  = trim((string)($_POST['adviser_name'] ?? ''));
        if ($oCode !== '' && $oName !== '') {
            $db->prepare("INSERT INTO authorized_organizations (org_code, org_name, department, adviser_name, status) VALUES (?, ?, ?, ?, 'active')")
               ->execute([$oCode, $oName, $oDept, $oAdv]);
            logSystemAuditEvent('lookup_table', 'add_authorized_organization', "Added organization: {$oCode} - {$oName}", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
            $actionMsg = "Authorized organization '{$oCode} - {$oName}' added.";
        }
    } elseif ($postAct === 'edit_org') {
        $orgId = (int)($_POST['org_id'] ?? 0);
        $oCode = strtoupper(trim((string)($_POST['org_code'] ?? '')));
        $oName = trim((string)($_POST['org_name'] ?? ''));
        $oDept = trim((string)($_POST['department'] ?? 'IT Department'));
        $oAdv  = trim((string)($_POST['adviser_name'] ?? ''));
        if ($orgId > 0 && $oCode !== '' && $oName !== '') {
            $db->prepare("UPDATE authorized_organizations SET org_code = ?, org_name = ?, department = ?, adviser_name = ? WHERE id = ?")
               ->execute([$oCode, $oName, $oDept, $oAdv, $orgId]);
            logSystemAuditEvent('lookup_table', 'edit_authorized_organization', "Updated organization #{$orgId}: {$oCode} - {$oName}", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
            $actionMsg = "Authorized organization '{$oCode} - {$oName}' updated.";
        }
    } elseif ($postAct === 'delete_org') {
        $orgId = (int)($_POST['org_id'] ?? 0);
        if ($orgId > 0) {
            $db->prepare("DELETE FROM authorized_organizations WHERE id = ?")->execute([$orgId]);
            logSystemAuditEvent('lookup_table', 'delete_authorized_organization', "Removed organization #{$orgId}", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
            $actionMsg = "Authorized organization deleted.";
        }
    } elseif ($postAct === 'save_lists') {
        $parseList = static function (string $raw): array {
            $parts = preg_split('/[\r\n,]+/', $raw) ?: [];
            return array_values(array_unique(array_filter(array_map('trim', $parts), static fn($v) => $v !== '')));
        };
        $depts  = $parseList((string)($_POST['departments_list'] ?? ''));
        $roles  = $parseList((string)($_POST['manpower_roles'] ?? ''));
        $venues = $parseList((string)($_POST['campus_venues'] ?? ''));

        if ($depts)  saveSystemConfigValue($db, 'departments_list', $depts);
        if ($roles)  saveSystemConfigValue($db, 'manpower_roles', $roles);
        if ($venues) saveSystemConfigValue($db, 'campus_venues', $venues);

        logSystemAuditEvent('system_config', 'save_dynamic_lists', 'Updated Departments, Manpower Roles, and Campus Venues', (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
        $actionMsg = "Departments, manpower roles, and campus venues saved.";
    } elseif ($postAct === 'save_signatories') {
        $sigCfg = [
            'dean_name'         => trim((string)($_POST['dean_name'] ?? 'Dr. Frederic D. Yulo')) ?: 'Dr. Frederic D. Yulo',
            'dean_short'        => trim((string)($_POST['dean_short'] ?? 'Dean Yulo')) ?: 'Dean Yulo',
            'dean_title'        => trim((string)($_POST['dean_title'] ?? 'Academic Dean')) ?: 'Academic Dean',
            'events_head_title' => trim((string)($_POST['events_head_title'] ?? 'Events Committee Head')) ?: 'Events Committee Head',
            'org_head_title'    => trim((string)($_POST['org_head_title'] ?? 'Student Organization Head')) ?: 'Student Organization Head',
        ];
        saveSystemConfigValue($db, 'signatories_config', $sigCfg);
        logSystemAuditEvent('system_config', 'save_signatories', 'Updated Signatory Titles and Routing Labels', (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
        $actionMsg = "Signatories and routing labels saved.";
    }
}

$authorizedOrgs   = $db->query("SELECT * FROM authorized_organizations ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$dynDepartments   = getDynamicDepartments($db);
$dynManpowerRoles = getDynamicManpowerRoles($db);
$dynVenues        = getDynamicVenues($db);
$dynSignatories   = getDynamicSignatories($db);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Dropdown &amp; Lookup Tables – System Administrator</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
  <?= saSharedStyles() ?>
</head>
<body class="<?= htmlspecialchars($bodyClass) ?>">
  <?php include __DIR__ . '/../includes/sidebar.php'; ?>
  <div class="main-wrap">
    <header class="topbar">
      <div class="page-title">Dropdown &amp; Lookup Tables</div>
      <div class="topbar-right" style="display:flex; align-items:center; gap:10px;">
        <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
        <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
      </div>
    </header>

    <div class="content">
      <?php if ($actionMsg): ?>
        <div class="alert alert-success" style="margin-bottom:16px;">✓ <?= htmlspecialchars($actionMsg) ?></div>
      <?php endif; ?>

      <!-- Authorized Student Organizations -->
      <div class="card" style="margin-bottom:20px;">
        <div class="card-header">
          <div>
            <h2 style="margin:0;">🏛️ Authorized Student Organizations (<?= count($authorizedOrgs) ?>)</h2>
            <span style="font-size:0.78rem; color:var(--text-muted);">Create, edit, or remove recognized student organizations and their advisers.</span>
          </div>
        </div>
        <div class="card-body">
          <div class="table-wrap" style="margin-bottom:16px;">
            <table style="width:100%; font-size:0.82rem;">
              <thead>
                <tr><th>Code</th><th>Organization Name</th><th>Department</th><th>Adviser</th><th style="text-align:right;">Actions</th></tr>
              </thead>
              <tbody>
                <?php if (empty($authorizedOrgs)): ?>
                  <tr><td colspan="5" style="text-align:center; padding:24px; color:var(--text-muted);">No student organizations recorded yet.</td></tr>
                <?php else: foreach ($authorizedOrgs as $ao): ?>
                  <tr>
                    <td><span class="badge badge-primary"><?= htmlspecialchars($ao['org_code']) ?></span></td>
                    <td><strong><?= htmlspecialchars($ao['org_name']) ?></strong></td>
                    <td><?= htmlspecialchars($ao['department']) ?></td>
                    <td><?= htmlspecialchars($ao['adviser_name'] ?: '—') ?></td>
                    <td style="text-align:right; white-space:nowrap;">
                      <button type="button" class="btn btn-outline btn-sm" style="padding:3px 9px; font-size:0.75rem;" onclick="openEditOrgModal(<?= (int)$ao['id'] ?>, <?= htmlspecialchars(json_encode($ao['org_code']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($ao['org_name']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($ao['department']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($ao['adviser_name'] ?? ''), ENT_QUOTES) ?>)">Edit</button>
                      <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this student organization?');">
                        <input type="hidden" name="lookup_action" value="delete_org">
                        <input type="hidden" name="org_id" value="<?= (int)$ao['id'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm" style="padding:3px 9px; font-size:0.75rem; color:#dc2626; border-color:#fca5a5;">Delete</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>

          <h3 style="margin:0 0 10px 0; font-size:0.95rem;">➕ Add Student Organization</h3>
          <form method="POST" class="sa-org-form">
            <input type="hidden" name="lookup_action" value="add_org">
            <input type="text" name="org_code" class="form-control" placeholder="Code" required>
            <input type="text" name="org_name" class="form-control" placeholder="Full Student Organization Name" required>
            <select name="department" class="form-control">
              <?php foreach ($dynDepartments as $deptOpt): ?>
                <option value="<?= htmlspecialchars($deptOpt) ?>"><?= htmlspecialchars($deptOpt) ?></option>
              <?php endforeach; ?>
            </select>
            <input type="text" name="adviser_name" class="form-control" placeholder="Adviser Name">
            <div class="sa-full-col">
              <button type="submit" class="btn btn-primary btn-sm">+ Add Student Organization</button>
            </div>
          </form>
        </div>
      </div>

      <!-- Departments, Manpower Roles & Campus Venues -->
      <div class="card" style="margin-bottom:20px;">
        <div class="card-header">
          <div>
            <h2 style="margin:0;">📋 Departments, Manpower Roles &amp; Campus Venues</h2>
            <span style="font-size:0.78rem; color:var(--text-muted);">One entry per line (or comma-separated). Automatically updates User Management and Proposal forms.</span>
          </div>
        </div>
        <div class="card-body">
          <form method="POST">
            <input type="hidden" name="lookup_action" value="save_lists">
            <div class="sa-grid-3" style="margin-bottom:14px;">
              <div>
                <label class="form-label" style="font-weight:700;">Departments</label>
                <textarea name="departments_list" rows="7" class="form-control" style="font-size:0.82rem; min-height:170px;"><?= htmlspecialchars(implode("\n", $dynDepartments)) ?></textarea>
              </div>
              <div>
                <label class="form-label" style="font-weight:700;">Manpower / Event Roles (Step 5)</label>
                <textarea name="manpower_roles" rows="7" class="form-control" style="font-size:0.82rem; min-height:170px;"><?= htmlspecialchars(implode("\n", $dynManpowerRoles)) ?></textarea>
              </div>
              <div>
                <label class="form-label" style="font-weight:700;">Campus Venues &amp; Rooms (Step 1)</label>
                <textarea name="campus_venues" rows="7" class="form-control" style="font-size:0.82rem; min-height:170px;"><?= htmlspecialchars(implode("\n", $dynVenues)) ?></textarea>
              </div>
            </div>
            <button type="submit" class="btn btn-primary btn-sm">💾 Save Dynamic Lists</button>
          </form>
        </div>
      </div>

      <!-- Signatories & Routing Labels -->
      <div class="card">
        <div class="card-header">
          <div>
            <h2 style="margin:0;">✍️ Signatories &amp; Routing Labels</h2>
            <span style="font-size:0.78rem; color:var(--text-muted);">Customize approver names and titles displayed in confirmation dialogs and institutional labels.</span>
          </div>
        </div>
        <div class="card-body">
          <form method="POST">
            <input type="hidden" name="lookup_action" value="save_signatories">
            <div class="sa-grid-3" style="margin-bottom:14px;">
              <div>
                <label class="form-label" style="font-weight:700;">Academic Dean Full Name</label>
                <input type="text" name="dean_name" class="form-control" value="<?= htmlspecialchars($dynSignatories['dean_name']) ?>">
              </div>
              <div>
                <label class="form-label" style="font-weight:700;">Dean Routing Short Label</label>
                <input type="text" name="dean_short" class="form-control" value="<?= htmlspecialchars($dynSignatories['dean_short']) ?>">
              </div>
              <div>
                <label class="form-label" style="font-weight:700;">Dean Official Title</label>
                <input type="text" name="dean_title" class="form-control" value="<?= htmlspecialchars($dynSignatories['dean_title']) ?>">
              </div>
              <div>
                <label class="form-label" style="font-weight:700;">Events Committee Title</label>
                <input type="text" name="events_head_title" class="form-control" value="<?= htmlspecialchars($dynSignatories['events_head_title']) ?>">
              </div>
              <div>
                <label class="form-label" style="font-weight:700;">Student Org Head Title</label>
                <input type="text" name="org_head_title" class="form-control" value="<?= htmlspecialchars($dynSignatories['org_head_title']) ?>">
              </div>
            </div>
            <button type="submit" class="btn btn-primary btn-sm">💾 Save Signatory Labels</button>
          </form>
        </div>
      </div>
    </div>
  </div>

  <!-- Edit Student Organization Modal -->
  <div id="editOrgModal" class="sa-modal-overlay" style="display:none;" role="dialog" aria-modal="true">
    <div class="sa-modal-card" style="max-width:480px;">
      <div class="sa-modal-header">
        <h3 style="margin:0; font-size:1rem;">✏️ Edit Student Organization</h3>
        <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('editOrgModal').style.display='none'">✕</button>
      </div>
      <form method="POST">
        <div class="sa-modal-body" style="display:flex; flex-direction:column; gap:10px;">
          <input type="hidden" name="lookup_action" value="edit_org">
          <input type="hidden" name="org_id" id="edit_org_id">
          <div>
            <label class="form-label">Organization Code</label>
            <input type="text" name="org_code" id="edit_org_code" class="form-control" required>
          </div>
          <div>
            <label class="form-label">Organization Name</label>
            <input type="text" name="org_name" id="edit_org_name" class="form-control" required>
          </div>
          <div>
            <label class="form-label">Department</label>
            <select name="department" id="edit_org_dept" class="form-control">
              <?php foreach ($dynDepartments as $deptOpt): ?>
                <option value="<?= htmlspecialchars($deptOpt) ?>"><?= htmlspecialchars($deptOpt) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="form-label">Adviser Name</label>
            <input type="text" name="adviser_name" id="edit_org_adv" class="form-control">
          </div>
        </div>
        <div class="sa-modal-footer">
          <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('editOrgModal').style.display='none'">Cancel</button>
          <button type="submit" class="btn btn-primary btn-sm">Save Changes</button>
        </div>
      </form>
    </div>
  </div>

  <?php include __DIR__ . '/../includes/superadmin-help-modal.php'; ?>
  <script>
    function openEditOrgModal(id, code, name, dept, adv) {
      document.getElementById('edit_org_id').value = id;
      document.getElementById('edit_org_code').value = code || '';
      document.getElementById('edit_org_name').value = name || '';
      document.getElementById('edit_org_dept').value = dept || '';
      document.getElementById('edit_org_adv').value = adv || '';
      document.getElementById('editOrgModal').style.display = 'flex';
    }
    var eom = document.getElementById('editOrgModal');
    if (eom) eom.addEventListener('click', function(e) { if (e.target === eom) eom.style.display = 'none'; });
  </script>
</body>
</html>
