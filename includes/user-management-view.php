<?php
/**
 * includes/user-management-view.php
 *
 * Unified User Management interface for Dean and Admin2.
 * Contains single user directory table, modal creation/editing, and password management.
 * Enforces role hierarchy, permission-aware role dropdowns, and strict output escaping.
 */

if (!defined('BASE_URL')) {
    exit('Direct script access denied.');
}

$user = currentUser();
if (($user['role'] ?? '') !== 'superadmin') {
    http_response_code(403);
    exit('Access denied: User Management is restricted to System Administrator.');
}
$db   = getDB();

// Ensure is_active column exists before querying
try {
    $acCheck = $db->query("SHOW COLUMNS FROM users LIKE 'is_active'")->fetch(PDO::FETCH_ASSOC);
    if (!$acCheck) {
        $db->exec("ALTER TABLE users ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER department");
    }
} catch (\Throwable $e) {}

// Fetch all users in directory
$userQuery = $db->query("SELECT id, name, email, role, department, COALESCE(is_active, 1) AS is_active, created_at FROM users ORDER BY created_at DESC, id ASC");
$userList  = $userQuery->fetchAll(PDO::FETCH_ASSOC);

$deanCount = 0;
foreach ($userList as $item) {
    if ($item['role'] === 'dean') {
        $deanCount++;
    }
}

// Friendly Error Messages
$errorMessage = '';
if (isset($_GET['error'])) {
    $errCode = $_GET['error'];
    $errorMap = [
        'duplicate_email'           => 'An account with this email address already exists. Please use a unique email.',
        'missing_name'              => 'Full Name is required.',
        'invalid_email'             => 'Please provide a valid email address.',
        'missing_password'          => 'Default password is required.',
        'invalid_password'          => 'Password must be at least 6 characters long.',
        'forbidden_role'            => 'You are not authorized to assign or create this role.',
        'forbidden_target'          => 'You are not authorized to modify or delete this user account.',
        'forbidden_self_demotion'   => 'You cannot modify your own role.',
        'forbidden_self_deletion'   => 'You cannot delete your own account.',
        'forbidden_last_dean'       => 'Cannot delete the last remaining Dean account.',
        'user_has_activity_history' => 'Cannot delete user account: This account has historical activity records, approval logs, or task assignments. Account history must be preserved for audit and compliance integrity.',
        'forbidden_role_change'     => 'You are not authorized to change this user to that role.',
        'invalid_role'              => 'The requested role is invalid.',
        'invalid_department'        => 'Invalid department selected. Must be IT Department, G.E. Department, THM Department, or Administration.',
        'missing_program_head_department' => 'Program Head accounts must be assigned to an academic department (IT, THM, or GE).',
        'invalid_user'              => 'Target user ID is missing or invalid.',
        'user_not_found'            => 'The specified user account was not found.',
        'database_error'            => 'A database error occurred. Please try again.',
        'invalid_method'            => 'Invalid request method.',
        'unauthorized'              => 'You are not authorized to perform this action.',
        'forbidden_identity_change' => 'Email address and password are personal credentials and can only be modified by the account owner themselves.',
        'forbidden_self_service_only' => 'Passwords and personal credentials can only be modified by the individual user themselves.',
    ];
    $errorMessage = $errorMap[$errCode] ?? 'An unexpected error occurred. Please try again.';
}

$csrfToken = generateCsrfToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($pageTitle ?? 'User Management – STI Activity System') ?></title>
  <script>
    (function() {
      try {
        var savedTheme = localStorage.getItem('sti-theme');
        if (savedTheme === 'dark') {
          document.documentElement.dataset.theme = 'dark';
        } else {
          document.documentElement.dataset.theme = 'light';
        }
      } catch (e) {}
    })();
  </script>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
  <style>
    .btn-action-danger:hover {
      background: rgba(220, 38, 38, 0.08) !important;
      color: var(--danger, #DC2626) !important;
      border-color: var(--danger, #DC2626) !important;
      box-shadow: 0 2px 6px rgba(220, 38, 38, 0.15);
    }

    /* Info Notice Banner (Delete Modal & Reset Password Modal) */
    .delete-audit-notice,
    .um-modal-info-banner {
      background: rgba(2, 132, 199, 0.08);
      border: 1px solid rgba(2, 132, 199, 0.28);
      color: #0369A1;
      padding: 11px 14px;
      border-radius: var(--radius-sm, 8px);
      font-size: 0.8rem;
      line-height: 1.45;
      display: flex;
      align-items: flex-start;
      gap: 10px;
    }
    .delete-audit-notice i,
    .um-modal-info-banner i {
      color: var(--sti-blue, #0284C7);
      font-size: 0.95rem;
      margin-top: 2px;
      flex-shrink: 0;
    }
    .delete-audit-notice strong,
    .um-modal-info-banner strong {
      color: #0A1628;
    }

    [data-theme="dark"] .delete-audit-notice,
    [data-theme="dark"] .um-modal-info-banner {
      background: rgba(2, 132, 199, 0.12);
      border: 1px solid rgba(56, 189, 248, 0.32);
      color: #BAE6FD;
    }
    [data-theme="dark"] .delete-audit-notice i,
    [data-theme="dark"] .um-modal-info-banner i {
      color: #38BDF8;
    }
    [data-theme="dark"] .delete-audit-notice strong,
    [data-theme="dark"] .um-modal-info-banner strong {
      color: #F0F9FF;
    }

    /* Modal Cancel Button (Add, Edit, Delete & Reset Modals) */
    #btnCancelAddUser,
    #btnCancelEditUser,
    #btnCancelDeleteUser,
    #btnCancelResetPassword {
      background: #F1F5F9;
      border: 1.5px solid #CBD5E1;
      color: #334155;
      font-weight: 500;
      transition: all 0.18s cubic-bezier(0.16, 1, 0.3, 1);
    }
    #btnCancelAddUser:hover,
    #btnCancelEditUser:hover,
    #btnCancelDeleteUser:hover,
    #btnCancelResetPassword:hover {
      background: #E2E8F0;
      border-color: #94A3B8;
      color: #0F172A;
    }

    [data-theme="dark"] #btnCancelAddUser,
    [data-theme="dark"] #btnCancelEditUser,
    [data-theme="dark"] #btnCancelDeleteUser,
    [data-theme="dark"] #btnCancelResetPassword {
      background: #18263B;
      border: 1.5px solid #283C5A;
      color: #F1F5F9;
    }
    [data-theme="dark"] #btnCancelAddUser:hover,
    [data-theme="dark"] #btnCancelEditUser:hover,
    [data-theme="dark"] #btnCancelDeleteUser:hover,
    [data-theme="dark"] #btnCancelResetPassword:hover {
      background: #20334E;
      border-color: #3B5278;
      color: #FFFFFF;
    }
  </style>
</head>
<body class="<?= htmlspecialchars($themeClass ?? 'theme-dean') ?>">
  <?php include __DIR__ . '/sidebar.php'; ?>

  <div class="main-wrap">
    <header class="topbar">
      <div class="page-title">User Management</div>
      <div class="topbar-right" style="display:flex;align-items:center;gap:12px;">
        <?php include __DIR__ . '/notification-topbar-widget.php'; ?>
        <?php include __DIR__ . '/topbar-profile.php'; ?>
      </div>
    </header>

    <div class="content">
      <!-- UNIFIED HEADER WITH ADD USER ACTION -->
      <div class="um-header">
        <div class="um-header-text">
          <h1>Manage System Accounts</h1>
          <p>Institutional user directory, account provisioning, and access permissions.</p>
        </div>
        <div>
          <button type="button" class="btn btn-primary" onclick="openAddModal()" id="btnAddUser">
            <i class="fa-solid fa-user-plus me-1"></i> Add User
          </button>
        </div>
      </div>

      <!-- FEEDBACK ALERTS -->
      <?php if (isset($_GET['created']) && $_GET['created'] === '1'): ?>
        <div class="alert alert-success" style="margin-bottom:20px;">
          <i class="fa-solid fa-circle-check"></i>
          <div><strong>Success:</strong> User account created successfully!</div>
        </div>
      <?php endif; ?>

      <?php if (isset($_GET['updated']) && $_GET['updated'] === '1'): ?>
        <div class="alert alert-success" style="margin-bottom:20px;">
          <i class="fa-solid fa-circle-check"></i>
          <div><strong>Success:</strong> User account updated successfully!</div>
        </div>
      <?php endif; ?>

      <?php if (isset($_GET['password_reset']) && $_GET['password_reset'] === '1'): ?>
        <div class="alert alert-success" style="margin-bottom:20px;">
          <i class="fa-solid fa-circle-check"></i>
          <div><strong>Success:</strong> New default password set successfully. The user will be required to change it upon next login.</div>
        </div>
      <?php endif; ?>

      <?php if (isset($_GET['deleted']) && $_GET['deleted'] === '1'): ?>
        <div class="alert alert-success" style="margin-bottom:20px;">
          <i class="fa-solid fa-circle-check"></i>
          <div><strong>Success:</strong> User account deleted successfully!</div>
        </div>
      <?php endif; ?>

      <?php if ($errorMessage): ?>
        <div class="alert alert-danger" style="margin-bottom:20px;">
          <i class="fa-solid fa-triangle-exclamation"></i>
          <div><strong>Error:</strong> <?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
      <?php endif; ?>

      <!-- UNIFIED USER DIRECTORY TABLE -->
      <div class="card" style="overflow:hidden;">
        <div class="card-body" style="padding:0;">
          <div class="table-wrap">
            <table id="userDirectoryTable">
              <thead>
                <tr>
                  <th>Name</th>
                  <th>Email</th>
                  <th>Role</th>
                  <th>Department</th>
                  <th>Created</th>
                  <th style="text-align:right;">Actions</th>
                </tr>
              </thead>
              <tbody id="userTableBody">
                <?php if (empty($userList)): ?>
                  <tr>
                    <td colspan="6" class="um-empty-state">
                      <i class="fa-solid fa-users-slash"></i>
                      <p>No users found.</p>
                    </td>
                  </tr>
                <?php else: ?>
                  <?php foreach ($userList as $u): ?>
                    <?php
                      // Determine role label and styling
                      $roleKey = $u['role'];
                      $roleLabels = [
                          'faculty'      => 'Faculty',
                          'program_head' => 'Program Head',
                          'admin1'       => 'Student Organization Head',
                          'admin2'       => 'Events Committee Head',
                          'dean'         => 'Dean',
                          'superadmin'   => 'System Administrator'
                      ];
                      $roleLabel = $roleLabels[$roleKey] ?? ucfirst($roleKey);
                      $badgeClass = 'role-' . $roleKey;

                      // Authority check for editing, resetting password, and deleting:
                      // Dean can edit/reset Faculty, Admin1, Admin2 (and edit own name/dept, but not own role).
                      // Admin2 can ONLY edit/reset/delete Faculty accounts.
                      // Self-deletion and deletion of last Dean are prohibited.
                      $isSelf = ((int)$u['id'] === (int)$user['id']);
                      $canEdit = false;
                      $canDelete = false;

                      if ($user['role'] === 'superadmin') {
                          $canEdit = true;
                          if (!$isSelf) {
                              $canDelete = ($u['role'] !== 'dean' || $deanCount > 1);
                          }
                      }
                    ?>
                    <tr>
                      <td>
                        <strong style="color:var(--text-main);"><?= htmlspecialchars($u['name'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <?php if ((int)($u['is_active'] ?? 1) === 0): ?>
                          <span class="um-status-pill um-status-deactivated" style="display:inline-block;margin-left:6px;padding:2px 7px;border-radius:999px;font-size:0.68rem;font-weight:700;background:#FEE2E2;color:#991B1B;">Deactivated</span>
                        <?php else: ?>
                          <span class="um-status-pill um-status-active" style="display:inline-block;margin-left:6px;padding:2px 7px;border-radius:999px;font-size:0.68rem;font-weight:700;background:#DCFCE7;color:#166534;">Active</span>
                        <?php endif; ?>
                      </td>
                      <td style="color:var(--text-muted);">
                        <?= htmlspecialchars($u['email'], ENT_QUOTES, 'UTF-8') ?>
                      </td>
                      <td>
                        <span class="role-badge <?= $badgeClass ?>"><?= htmlspecialchars($roleLabel, ENT_QUOTES, 'UTF-8') ?></span>
                      </td>
                      <td style="color:var(--text-muted);">
                        <?= !empty($u['department']) ? htmlspecialchars($u['department'], ENT_QUOTES, 'UTF-8') : '—' ?>
                      </td>
                      <td style="font-size:0.825rem; color:var(--text-muted); white-space:nowrap;">
                        <?= !empty($u['created_at']) ? htmlspecialchars(date('M j, Y', strtotime($u['created_at'])), ENT_QUOTES, 'UTF-8') : '—' ?>
                      </td>
                      <td style="text-align:right;">
                        <div class="action-group" style="justify-content: flex-end;">
                          <?php if ($canEdit): ?>
                            <button type="button" class="btn-action" id="btnEditUser_<?= (int)$u['id'] ?>"
                              onclick="openEditModal(<?= (int)$u['id'] ?>, '<?= htmlspecialchars(addslashes($u['name']), ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars(addslashes($u['email']), ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars(addslashes($u['department'] ?? ''), ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars($u['role'], ENT_QUOTES, 'UTF-8') ?>')">
                              <i class="fa-regular fa-pen-to-square" style="color:var(--sti-blue, #0284C7);"></i> Edit
                            </button>
                          <?php endif; ?>

                          <?php if ($canDelete):
                            $isTargetActive = ((int)($u['is_active'] ?? 1) === 1);
                          ?>
                            <form method="POST" action="<?= BASE_URL ?>/api/user-toggle-status.php" style="display:inline;" onsubmit="return confirm('<?= $isTargetActive ? 'Deactivate' : 'Reactivate' ?> account for <?= htmlspecialchars(addslashes($u['name']), ENT_QUOTES, 'UTF-8') ?>?');">
                              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                              <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                              <button type="submit" class="btn-action <?= $isTargetActive ? 'um-btn-deactivate' : 'um-btn-activate' ?>">
                                <i class="fa-solid <?= $isTargetActive ? 'fa-user-slash' : 'fa-user-check' ?>"></i> <?= $isTargetActive ? 'Deactivate' : 'Activate' ?>
                              </button>
                            </form>
                            <?php if (($user['role'] ?? '') !== 'superadmin'): ?>
                            <button type="button" class="btn-action btn-action-danger" id="btnDeleteUser_<?= (int)$u['id'] ?>"
                              onclick="openDeleteModal(<?= (int)$u['id'] ?>, '<?= htmlspecialchars(addslashes($u['name']), ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars(addslashes($u['email']), ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars($roleLabel, ENT_QUOTES, 'UTF-8') ?>')">
                              <i class="fa-regular fa-trash-can" style="color:var(--danger, #DC2626);"></i> Delete
                            </button>
                            <?php endif; ?>
                          <?php endif; ?>

                          <?php if (!$canEdit && !$canDelete): ?>
                            <span class="badge-restricted" id="restrictedBadge_<?= (int)$u['id'] ?>"><i class="fa-solid fa-lock me-1"></i> Restricted</span>
                          <?php endif; ?>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- 1. ADD USER MODAL -->
  <div class="um-modal-backdrop" id="addModalBackdrop" onclick="handleBackdropClick(event, 'addModalBackdrop')">
    <div class="um-modal" role="dialog" aria-labelledby="addModalTitle" aria-modal="true">
      <div class="um-modal-header">
        <h3 id="addModalTitle"><i class="fa-solid fa-user-plus" style="color:var(--sti-blue, #0284C7);"></i> Add User</h3>
        <button type="button" class="um-modal-close" onclick="closeModal('addModalBackdrop')" aria-label="Close modal">&times;</button>
      </div>
      <form method="POST" action="<?= BASE_URL ?>/api/user-create.php" id="addUserForm" novalidate>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="redirect" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? '', ENT_QUOTES, 'UTF-8') ?>">

        <div class="um-modal-body">
          <div class="form-group">
            <label for="add_name">Full Name <span style="color:var(--danger, #DC2626);">*</span></label>
            <input type="text" name="name" id="add_name" class="form-control" placeholder="e.g. Michelle Carlos" required autocomplete="off">
          </div>

          <div class="form-group">
            <label for="add_email">Email Address <span style="color:var(--danger, #DC2626);">*</span></label>
            <input type="email" name="email" id="add_email" class="form-control" placeholder="e.g. firstname.lastname@marikina.sti.edu.ph" required autocomplete="off">
          </div>

          <div class="form-group">
            <label for="add_department">Department <span id="add_dept_required" style="display:none; color:var(--danger, #DC2626);">*</span></label>
            <?php $umDynamicDepts = function_exists('getDynamicDepartments') ? getDynamicDepartments($db) : ['IT Department', 'G.E. Department', 'THM Department']; ?>
            <select name="department" id="add_department" class="form-control">
              <option value="">Select Department (Optional)...</option>
              <?php foreach ($umDynamicDepts as $dOpt): ?>
                <option value="<?= htmlspecialchars($dOpt) ?>"><?= htmlspecialchars($dOpt) ?></option>
              <?php endforeach; ?>
              <option value="Administration" id="optAddDeptAdmin">Administration</option>
            </select>
          </div>

          <div class="form-group">
            <label for="add_role">Role <span style="color:var(--danger, #DC2626);">*</span></label>
            <select name="role" id="add_role" class="form-control" required onchange="handleRoleChange('add')">
              <option value="faculty">Faculty</option>
              <option value="program_head">Program Head</option>
              <option value="admin1">Student Organization Head</option>
              <option value="admin2">Events Committee Head</option>
              <option value="dean">Dean / Academic Head</option>
              <option value="superadmin">System Administrator</option>
            </select>
            <div class="form-help">
              Only System Administrator can create new system user accounts.
            </div>
          </div>
        </div>

        <div class="um-modal-footer">
          <button type="button" class="btn btn-secondary" id="btnCancelAddUser" onclick="closeModal('addModalBackdrop')">Cancel</button>
          <button type="submit" class="btn btn-primary" id="btnSubmitAddUser">
            <i class="fa-solid fa-check me-1"></i> Create User
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- 2. EDIT USER MODAL -->
  <div class="um-modal-backdrop" id="editModalBackdrop" onclick="handleBackdropClick(event, 'editModalBackdrop')">
    <div class="um-modal" role="dialog" aria-labelledby="editModalTitle" aria-modal="true">
      <div class="um-modal-header">
        <h3 id="editModalTitle"><i class="fa-solid fa-user-pen" style="color:var(--sti-blue, #0284C7);"></i> Edit User</h3>
        <button type="button" class="um-modal-close" onclick="closeModal('editModalBackdrop')" aria-label="Close modal">&times;</button>
      </div>
      <form method="POST" action="<?= BASE_URL ?>/api/user-update.php" id="editUserForm" novalidate>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="redirect" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="user_id" id="edit_user_id" value="">

        <div class="um-modal-body">
          <div class="form-group">
            <label for="edit_name">Full Name <span style="color:var(--danger, #DC2626);">*</span></label>
            <input type="text" name="name" id="edit_name" class="form-control" required autocomplete="off">
          </div>

          <div class="form-group">
            <label for="edit_email">Email Address <span style="color:var(--danger, #DC2626);">*</span></label>
            <input type="email" name="email" id="edit_email" class="form-control" required autocomplete="off">
          </div>
          <div id="edit_identity_lock_notice" style="display:none; font-size:0.76rem; color:var(--text-muted, #64748b); background:var(--bg-base, #f8fafc); border:1px solid var(--border, #e2e8f0); border-radius:6px; padding:7px 10px; margin-top:-6px; margin-bottom:12px;">
            <i class="fa-solid fa-lock" style="margin-right:4px;"></i> Email address and password are personal credentials and can only be edited by the account owner themselves.
          </div>

          <div class="form-group">
            <label for="edit_department">Department <span id="edit_dept_required" style="display:none; color:var(--danger, #DC2626);">*</span></label>
            <select name="department" id="edit_department" class="form-control">
              <option value="">Select Department (Optional)...</option>
              <?php foreach ($umDynamicDepts as $dOpt): ?>
                <option value="<?= htmlspecialchars($dOpt) ?>"><?= htmlspecialchars($dOpt) ?></option>
              <?php endforeach; ?>
              <option value="Administration" id="optEditDeptAdmin">Administration</option>
            </select>
          </div>

          <div class="form-group">
            <label for="edit_role">Role <span style="color:var(--danger, #DC2626);">*</span></label>
            <select name="role" id="edit_role" class="form-control" required onchange="handleRoleChange('edit')">
              <option value="faculty">Faculty</option>
              <option value="program_head">Program Head</option>
              <option value="admin1">Student Organization Head</option>
              <option value="admin2">Events Committee Head</option>
              <option value="dean">Dean / Academic Head</option>
              <option value="superadmin">System Administrator</option>
            </select>
            <div class="form-help" id="editRoleHelp">
              System Administrator can modify roles and departments across user accounts (personal credentials remain self-service only).
            </div>
          </div>
        </div>

        <div class="um-modal-footer">
          <button type="button" class="btn btn-secondary" id="btnCancelEditUser" onclick="closeModal('editModalBackdrop')">Cancel</button>
          <button type="submit" class="btn btn-primary" id="btnSubmitEditUser">
            <i class="fa-solid fa-floppy-disk me-1"></i> Save Changes
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- 3. SET DEFAULT PASSWORD MODAL -->
  <div class="um-modal-backdrop" id="resetModalBackdrop" onclick="handleBackdropClick(event, 'resetModalBackdrop')">
    <div class="um-modal" role="dialog" aria-labelledby="resetModalTitle" aria-modal="true">
      <div class="um-modal-header">
        <h3 id="resetModalTitle"><i class="fa-solid fa-key" style="color:var(--sti-gold, #D97706);"></i> Set Default Password</h3>
        <button type="button" class="um-modal-close" onclick="closeModal('resetModalBackdrop')" aria-label="Close modal">&times;</button>
      </div>
      <form method="POST" action="<?= BASE_URL ?>/api/user-reset-password.php" id="resetPasswordForm" novalidate>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="redirect" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="user_id" id="reset_user_id" value="">

        <div class="um-modal-body">
          <div style="background:var(--bg-base); border:1px solid var(--border); border-radius:var(--radius-sm, 8px); padding:12px 16px; margin-bottom:18px;">
            <div style="font-size:0.75rem; text-transform:uppercase; letter-spacing:0.5px; font-weight:700; color:var(--text-muted); margin-bottom:4px;">Setting Password For</div>
            <strong id="reset_user_display" style="color:var(--text-main); font-size:0.92rem;"></strong>
          </div>

          <div class="form-group">
            <label for="reset_new_password">New Default Password <span style="color:var(--danger, #DC2626);">*</span></label>
            <input type="password" name="new_password" id="reset_new_password" class="form-control" placeholder="Minimum 6 characters" minlength="6" required autocomplete="new-password">
            <div class="um-modal-info-banner" style="margin-top:8px;">
              <i class="fa-solid fa-triangle-exclamation me-1"></i>
              <span>The user will be required to change this password on their next login.</span>
            </div>
          </div>
        </div>

        <div class="um-modal-footer">
          <button type="button" class="btn btn-secondary" id="btnCancelResetPassword" onclick="closeModal('resetModalBackdrop')">Cancel</button>
          <button type="submit" class="btn btn-primary" id="btnSubmitResetPassword">
            <i class="fa-solid fa-key me-1"></i> Set Default Password
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- 4. DELETE USER CONFIRMATION MODAL -->
  <div class="um-modal-backdrop" id="deleteModalBackdrop" onclick="handleBackdropClick(event, 'deleteModalBackdrop')">
    <div class="um-modal" role="dialog" aria-labelledby="deleteModalTitle" aria-modal="true">
      <div class="um-modal-header" style="border-bottom:1px solid var(--border);">
        <h3 id="deleteModalTitle" style="color:var(--danger, #DC2626);">
          <i class="fa-solid fa-triangle-exclamation" style="color:var(--danger, #DC2626);"></i> Confirm User Deletion
        </h3>
        <button type="button" class="um-modal-close" onclick="closeModal('deleteModalBackdrop')" aria-label="Close modal">&times;</button>
      </div>
      <form method="POST" action="<?= BASE_URL ?>/api/user-delete.php" id="deleteUserForm">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="redirect" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="user_id" id="delete_user_id" value="">

        <div class="um-modal-body">
          <div style="background:var(--bg-base); border:1px solid var(--border); border-radius:var(--radius-sm, 8px); padding:14px 16px; margin-bottom:18px;">
            <div style="font-size:0.75rem; text-transform:uppercase; letter-spacing:0.5px; font-weight:700; color:var(--text-muted); margin-bottom:4px;">Target Account</div>
            <strong id="delete_user_display" style="color:var(--text-main); font-size:0.95rem; display:block;"></strong>
            <span id="delete_user_role_badge" class="role-badge" style="margin-top:6px; display:inline-block;"></span>
          </div>

          <p style="font-size:0.875rem; color:var(--text-main); line-height:1.5; margin-bottom:12px;">
            Are you sure you want to permanently delete this user account?
          </p>

          <div class="delete-audit-notice" style="margin-top:8px;">
            <i class="fa-solid fa-shield-halved me-1"></i>
            <span><strong>Audit Protection:</strong> If this account has created proposals, logged approvals, or submitted tasks, deletion will be refused to preserve institutional compliance history.</span>
          </div>
        </div>

        <div class="um-modal-footer">
          <button type="button" class="btn btn-secondary" id="btnCancelDeleteUser" onclick="closeModal('deleteModalBackdrop')">Cancel</button>
          <button type="submit" class="btn btn-danger" id="btnConfirmDeleteUser" style="background:var(--danger, #DC2626); border-color:var(--danger, #DC2626); color:#ffffff; font-weight:600;">
            <i class="fa-solid fa-trash-can me-1"></i> Delete User
          </button>
        </div>
      </form>
    </div>
  </div>

  <script>
    function handleRoleChange(mode) {
      const roleSel = document.getElementById(mode + '_role');
      const deptReq = document.getElementById(mode + '_dept_required');
      const deptSel = document.getElementById(mode + '_department');
      const adminOpt = document.getElementById('opt' + (mode === 'add' ? 'Add' : 'Edit') + 'DeptAdmin');

      if (!roleSel || !deptSel) return;
      const isPH = (roleSel.value === 'program_head');

      if (deptReq) {
        deptReq.style.display = isPH ? 'inline' : 'none';
      }
      if (adminOpt) {
        adminOpt.disabled = isPH;
        if (isPH && deptSel.value === 'Administration') {
          deptSel.value = '';
        }
      }
      if (isPH && !deptSel.value) {
        deptSel.setAttribute('required', 'required');
      } else if (!isPH) {
        deptSel.removeAttribute('required');
      }
    }

    function openAddModal() {
      const form = document.getElementById('addUserForm');
      if (form) form.reset();
      handleRoleChange('add');
      const modal = document.getElementById('addModalBackdrop');
      if (modal) {
        modal.classList.add('active');
        modal.style.display = 'flex';
      }
    }

    function openEditModal(userId, name, email, department, role) {
      const editForm = document.getElementById('editUserForm');
      if (!editForm) return;
      document.getElementById('edit_user_id').value = userId;
      const nameInput = document.getElementById('edit_name');
      const emailInput = document.getElementById('edit_email');
      const lockNotice = document.getElementById('edit_identity_lock_notice');
      nameInput.value = name;
      emailInput.value = email;
      const isSuperAdminOther = (<?= json_encode(($user['role'] ?? '') === 'superadmin') ?> && parseInt(userId, 10) !== <?= (int)($user['id'] ?? 0) ?>);
      nameInput.readOnly = false;
      emailInput.readOnly = isSuperAdminOther;
      nameInput.style.opacity = '';
      emailInput.style.opacity = isSuperAdminOther ? '0.7' : '';
      if (lockNotice) lockNotice.style.display = isSuperAdminOther ? 'block' : 'none';
      
      const deptSelect = document.getElementById('edit_department');
      if (deptSelect) {
        const prevLegacy = deptSelect.querySelector('option[data-legacy="1"]');
        if (prevLegacy) prevLegacy.remove();

        deptSelect.value = department || '';
        if (department && deptSelect.value !== department) {
          const legacyOpt = document.createElement('option');
          legacyOpt.value = department;
          legacyOpt.textContent = department;
          legacyOpt.setAttribute('data-legacy', '1');
          deptSelect.appendChild(legacyOpt);
          deptSelect.value = department;
        }
      }
      
      const roleSelect = document.getElementById('edit_role');
      if (roleSelect) {
        // If target is Dean, lock role change
        const currentUserId = <?= (int)$user['id'] ?>;
        if (role === 'dean' || userId === currentUserId) {
          roleSelect.value = role;
          roleSelect.disabled = true;
          // Add hidden input if disabled so form still submits role
          let hiddenRole = document.getElementById('hidden_edit_role');
          if (!hiddenRole) {
            hiddenRole = document.createElement('input');
            hiddenRole.type = 'hidden';
            hiddenRole.name = 'role';
            hiddenRole.id = 'hidden_edit_role';
            editForm.appendChild(hiddenRole);
          }
          hiddenRole.value = role;
        } else {
          roleSelect.disabled = false;
          roleSelect.value = role;
          const hiddenRole = document.getElementById('hidden_edit_role');
          if (hiddenRole) hiddenRole.remove();
        }
      }

      handleRoleChange('edit');

      const modal = document.getElementById('editModalBackdrop');
      if (modal) {
        modal.classList.add('active');
        modal.style.display = 'flex';
      }
    }

    function openResetModal(userId, name, email) {
      const form = document.getElementById('resetPasswordForm');
      if (form) form.reset();
      document.getElementById('reset_user_id').value = userId;
      document.getElementById('reset_user_display').innerText = name + ' (' + email + ')';
      const modal = document.getElementById('resetModalBackdrop');
      if (modal) {
        modal.classList.add('active');
        modal.style.display = 'flex';
      }
    }

    function openDeleteModal(userId, name, email, role) {
      const form = document.getElementById('deleteUserForm');
      if (form) form.reset();
      document.getElementById('delete_user_id').value = userId;
      document.getElementById('delete_user_display').innerText = name + ' (' + email + ')';
      const roleBadge = document.getElementById('delete_user_role_badge');
      if (roleBadge) {
        roleBadge.innerText = role;
        roleBadge.className = 'role-badge role-' + role.toLowerCase().replace(/\s+/g, '');
      }
      const modal = document.getElementById('deleteModalBackdrop');
      if (modal) {
        modal.classList.add('active');
        modal.style.display = 'flex';
      }
    }

    function closeModal(backdropId) {
      const modal = document.getElementById(backdropId);
      if (modal) {
        modal.classList.remove('active');
        modal.style.display = 'none';
      }
    }

    function handleBackdropClick(e, backdropId) {
      if (e.target.id === backdropId) {
        closeModal(backdropId);
      }
    }

    document.getElementById('btnAddUser')?.addEventListener('click', openAddModal);

    function checkHash() {
      const h = window.location.hash;
      if (h === '#openAddUser' || h === '#addUser' || h === '#addUserModal') {
        openAddModal();
      } else if (h.startsWith('#edit_')) {
        const id = h.replace('#edit_', '');
        document.getElementById('btnEditUser_' + id)?.click();
      } else if (h.startsWith('#reset_')) {
        const id = h.replace('#reset_', '');
        document.getElementById('btnResetPass_' + id)?.click();
      } else if (h.startsWith('#delete_')) {
        const id = h.replace('#delete_', '');
        document.getElementById('btnDeleteUser_' + id)?.click();
      }
    }
    window.addEventListener('DOMContentLoaded', checkHash);
    window.addEventListener('hashchange', checkHash);

    // Client-side quick validation
    const dynamicValidPHDepts = <?= json_encode(array_values($umDynamicDepts ?? ['IT Department', 'G.E. Department', 'THM Department']), JSON_UNESCAPED_UNICODE) ?>;
    document.getElementById('addUserForm')?.addEventListener('submit', function(e) {
      const role = document.getElementById('add_role')?.value || '';
      const dept = document.getElementById('add_department')?.value || '';
      if (role === 'program_head') {
        if (!dynamicValidPHDepts.includes(dept)) {
          alert('Program Head accounts must be assigned to an academic department.');
          e.preventDefault();
          return;
        }
      }
    });

    document.getElementById('editUserForm')?.addEventListener('submit', function(e) {
      const role = document.getElementById('edit_role')?.value || document.getElementById('hidden_edit_role')?.value || '';
      const dept = document.getElementById('edit_department')?.value || '';
      if (role === 'program_head') {
        if (!dynamicValidPHDepts.includes(dept)) {
          alert('Program Head accounts must be assigned to an academic department.');
          e.preventDefault();
          return;
        }
      }
    });

    document.getElementById('resetPasswordForm')?.addEventListener('submit', function(e) {
      const p = document.getElementById('reset_new_password')?.value || '';
      if (p.length < 6) {
        alert('New default password must be at least 6 characters long.');
        e.preventDefault();
      }
    });
  </script>
</body>
</html>
