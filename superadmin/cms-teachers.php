<?php
/**
 * superadmin/cms-teachers.php
 * CMS Module for managing the Teacher / Faculty Directory without hardcoding.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/superadmin-common.php';

[$user, $db, $bodyClass] = saInitPage();
ensureCmsTeachersTable($db);

$actionMsg = '';
$errorMsg  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $cmsAct = trim((string)($_POST['cms_action'] ?? ''));
    if ($cmsAct === 'add_teacher') {
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $dept     = trim((string)($_POST['department'] ?? 'IT Department'));
        $pos      = trim((string)($_POST['position_title'] ?? 'Faculty')) ?: 'Faculty';
        $email    = trim((string)($_POST['email'] ?? ''));

        if ($fullName === '') {
            $errorMsg = 'Teacher full name is required.';
        } else {
            try {
                $stmt = $db->prepare("
                    INSERT INTO cms_teachers (full_name, department, position_title, email, is_active, created_by)
                    VALUES (?, ?, ?, ?, 1, ?)
                ");
                $stmt->execute([$fullName, $dept, $pos, $email !== '' ? $email : null, (int)$user['id']]);
                logSystemAuditEvent('cms_teachers', 'add_teacher', "Added CMS teacher: {$fullName} ({$dept})", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
                $actionMsg = "Teacher '{$fullName}' added to CMS directory and is now available in proposal dropdowns.";
            } catch (\Throwable $e) {
                $errorMsg = "Could not add teacher (may already exist in {$dept}).";
            }
        }
    } elseif ($cmsAct === 'edit_teacher') {
        $tid      = (int)($_POST['teacher_id'] ?? 0);
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $dept     = trim((string)($_POST['department'] ?? 'IT Department'));
        $pos      = trim((string)($_POST['position_title'] ?? 'Faculty')) ?: 'Faculty';
        $email    = trim((string)($_POST['email'] ?? ''));

        if ($tid > 0 && $fullName !== '') {
            $db->prepare("
                UPDATE cms_teachers
                SET full_name = ?, department = ?, position_title = ?, email = ?
                WHERE id = ?
            ")->execute([$fullName, $dept, $pos, $email !== '' ? $email : null, $tid]);
            logSystemAuditEvent('cms_teachers', 'edit_teacher', "Updated CMS teacher #{$tid}: {$fullName} ({$dept})", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
            $actionMsg = "Teacher '{$fullName}' updated.";
        }
    } elseif ($cmsAct === 'toggle_teacher') {
        $tid = (int)($_POST['teacher_id'] ?? 0);
        if ($tid > 0) {
            $db->prepare("UPDATE cms_teachers SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?")->execute([$tid]);
            logSystemAuditEvent('cms_teachers', 'toggle_teacher', "Toggled active status for CMS teacher #{$tid}", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
            $actionMsg = "Teacher visibility status updated.";
        }
    } elseif ($cmsAct === 'delete_teacher') {
        $tid = (int)($_POST['teacher_id'] ?? 0);
        if ($tid > 0) {
            $db->prepare("DELETE FROM cms_teachers WHERE id = ?")->execute([$tid]);
            logSystemAuditEvent('cms_teachers', 'delete_teacher', "Deleted CMS teacher #{$tid}", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
            $actionMsg = "Teacher removed from CMS directory.";
        }
    }
}

$searchQ    = trim((string)($_GET['q'] ?? ''));
$deptFilter = trim((string)($_GET['department'] ?? 'all'));
$allTeachers = getCmsTeachers($db, false);
$filteredTeachers = array_values(array_filter($allTeachers, static function ($t) use ($searchQ, $deptFilter) {
    if ($deptFilter !== '' && $deptFilter !== 'all' && strcasecmp((string)$t['department'], $deptFilter) !== 0) {
        return false;
    }
    if ($searchQ !== '') {
        $hay = strtolower(($t['full_name'] ?? '') . ' ' . ($t['department'] ?? '') . ' ' . ($t['position_title'] ?? '') . ' ' . ($t['email'] ?? ''));
        if (strpos($hay, strtolower($searchQ)) === false) return false;
    }
    return true;
}));
$dynDepartments = getDynamicDepartments($db);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Teacher CMS Directory – System Administrator</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
  <?= saSharedStyles() ?>
</head>
<body class="<?= htmlspecialchars($bodyClass) ?>">
  <?php include __DIR__ . '/../includes/sidebar.php'; ?>
  <div class="main-wrap">
    <header class="topbar">
      <div class="page-title">Teacher CMS Directory</div>
      <div class="topbar-right" style="display:flex; align-items:center; gap:10px;">
        <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
        <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
      </div>
    </header>

    <div class="content">
      <?php if ($actionMsg): ?>
        <div class="alert alert-success" style="margin-bottom:16px;">✓ <?= htmlspecialchars($actionMsg) ?></div>
      <?php endif; ?>
      <?php if ($errorMsg): ?>
        <div class="alert alert-danger" style="margin-bottom:16px;">⚠️ <?= htmlspecialchars($errorMsg) ?></div>
      <?php endif; ?>

      <!-- Add Teacher Card -->
      <div class="card" style="margin-bottom:20px;">
        <div class="card-header">
          <div>
            <h2 style="margin:0;">➕ Add Teacher to CMS Directory</h2>
            <span style="font-size:0.78rem; color:var(--text-muted);">Add teachers dynamically without hardcoding. Active teachers automatically appear in Proposal &amp; Task Assignment dropdowns.</span>
          </div>
        </div>
        <div class="card-body">
          <form method="POST" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(190px, 1fr)); gap:12px; align-items:end;">
            <input type="hidden" name="cms_action" value="add_teacher">
            <div>
              <label class="form-label" style="font-size:0.78rem; font-weight:700;">Full Name <span style="color:#dc2626;">*</span></label>
              <input type="text" name="full_name" class="form-control" required placeholder="e.g., Prof. Juan Dela Cruz">
            </div>
            <div>
              <label class="form-label" style="font-size:0.78rem; font-weight:700;">Department</label>
              <select name="department" class="form-control">
                <?php foreach ($dynDepartments as $dOpt): ?>
                  <option value="<?= htmlspecialchars($dOpt) ?>"><?= htmlspecialchars($dOpt) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label class="form-label" style="font-size:0.78rem; font-weight:700;">Position / Title</label>
              <input type="text" name="position_title" class="form-control" value="Faculty" placeholder="Faculty / Program Head / Lecturer">
            </div>
            <div>
              <label class="form-label" style="font-size:0.78rem; font-weight:700;">Email (Optional)</label>
              <input type="email" name="email" class="form-control" placeholder="name@marikina.sti.edu.ph">
            </div>
            <div>
              <button type="submit" class="btn btn-primary" style="width:100%;">Add Teacher</button>
            </div>
          </form>
        </div>
      </div>

      <!-- Directory List -->
      <div class="card">
        <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
          <div>
            <h2 style="margin:0;">👨‍🏫 Managed Teachers (<?= count($filteredTeachers) ?>)</h2>
            <span style="font-size:0.78rem; color:var(--text-muted);">Dynamic roster powering Faculty Task &amp; Proposal dropdowns.</span>
          </div>
          <form method="GET" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center; width:100%; max-width:440px;">
            <input type="text" name="q" value="<?= htmlspecialchars($searchQ) ?>" class="form-control" placeholder="Search teacher..." style="flex:1 1 160px; min-width:min(160px, 100%);">
            <select name="department" class="form-control" style="flex:1 1 150px; min-width:min(150px, 100%);">
              <option value="all">All Departments</option>
              <?php foreach ($dynDepartments as $dOpt): ?>
                <option value="<?= htmlspecialchars($dOpt) ?>" <?= $deptFilter === $dOpt ? 'selected' : '' ?>><?= htmlspecialchars($dOpt) ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-outline btn-sm">Filter</button>
          </form>
        </div>
        <div class="card-body" style="padding:0;">
          <div class="table-wrap">
            <table style="width:100%; font-size:0.84rem;">
              <thead>
                <tr>
                  <th>Full Name</th>
                  <th>Department</th>
                  <th>Position</th>
                  <th>Email</th>
                  <th>Status</th>
                  <th style="text-align:right;">Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($filteredTeachers)): ?>
                  <tr><td colspan="6" style="text-align:center; padding:24px; color:var(--text-muted);">No teachers matched your filter.</td></tr>
                <?php else: foreach ($filteredTeachers as $t): $isAct = ((int)$t['is_active'] === 1); ?>
                  <tr>
                    <td><strong><?= htmlspecialchars($t['full_name']) ?></strong></td>
                    <td><?= htmlspecialchars($t['department']) ?></td>
                    <td><?= htmlspecialchars($t['position_title'] ?: 'Faculty') ?></td>
                    <td><?= htmlspecialchars($t['email'] ?: '—') ?></td>
                    <td>
                      <span class="badge <?= $isAct ? 'badge-success' : 'badge-secondary' ?>" style="font-size:0.72rem;">
                        <?= $isAct ? 'Active' : 'Hidden' ?>
                      </span>
                    </td>
                    <td style="text-align:right; white-space:nowrap;">
                      <button type="button" class="btn btn-outline btn-sm" style="padding:3px 9px; font-size:0.75rem;"
                        onclick='openEditTeacherModal(<?= (int)$t["id"] ?>, <?= json_encode($t["full_name"]) ?>, <?= json_encode($t["department"]) ?>, <?= json_encode($t["position_title"] ?? "Faculty") ?>, <?= json_encode($t["email"] ?? "") ?>)'>
                        Edit
                      </button>
                      <form method="POST" style="display:inline;">
                        <input type="hidden" name="cms_action" value="toggle_teacher">
                        <input type="hidden" name="teacher_id" value="<?= (int)$t['id'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm" style="padding:3px 9px; font-size:0.75rem;">
                          <?= $isAct ? 'Hide' : 'Show' ?>
                        </button>
                      </form>
                      <form method="POST" style="display:inline;" onsubmit="return confirm('Remove this teacher from CMS directory?');">
                        <input type="hidden" name="cms_action" value="delete_teacher">
                        <input type="hidden" name="teacher_id" value="<?= (int)$t['id'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm" style="padding:3px 9px; font-size:0.75rem; color:#dc2626; border-color:#fca5a5;">
                          Remove
                        </button>
                      </form>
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

  <!-- Edit Teacher Modal -->
  <div class="modal-overlay" id="editTeacherModal" style="display:none; position:fixed; inset:0; background:rgba(10,22,40,0.55); z-index:9999; align-items:center; justify-content:center; padding:16px;">
    <div class="modal" style="background:var(--bg-card); border-radius:12px; max-width:460px; width:100%; padding:20px; border:1px solid var(--border);">
      <h3 style="margin:0 0 14px 0;">Edit Teacher</h3>
      <form method="POST">
        <input type="hidden" name="cms_action" value="edit_teacher">
        <input type="hidden" name="teacher_id" id="editTeacherId">
        <div class="form-group" style="margin-bottom:10px;">
          <label class="form-label">Full Name *</label>
          <input type="text" name="full_name" id="editTeacherName" class="form-control" required>
        </div>
        <div class="form-group" style="margin-bottom:10px;">
          <label class="form-label">Department</label>
          <select name="department" id="editTeacherDept" class="form-control">
            <?php foreach ($dynDepartments as $dOpt): ?>
              <option value="<?= htmlspecialchars($dOpt) ?>"><?= htmlspecialchars($dOpt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group" style="margin-bottom:10px;">
          <label class="form-label">Position / Title</label>
          <input type="text" name="position_title" id="editTeacherPos" class="form-control">
        </div>
        <div class="form-group" style="margin-bottom:16px;">
          <label class="form-label">Email</label>
          <input type="email" name="email" id="editTeacherEmail" class="form-control">
        </div>
        <div style="display:flex; gap:8px; justify-content:flex-end;">
          <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('editTeacherModal').style.display='none'">Cancel</button>
          <button type="submit" class="btn btn-primary btn-sm">Save Changes</button>
        </div>
      </form>
    </div>
  </div>
  <script>
    function openEditTeacherModal(id, name, dept, pos, email) {
      document.getElementById('editTeacherId').value = id;
      document.getElementById('editTeacherName').value = name || '';
      document.getElementById('editTeacherDept').value = dept || '';
      document.getElementById('editTeacherPos').value = pos || 'Faculty';
      document.getElementById('editTeacherEmail').value = email || '';
      document.getElementById('editTeacherModal').style.display = 'flex';
    }
  </script>
</body>
</html>
