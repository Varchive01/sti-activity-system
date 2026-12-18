<?php
/**
 * superadmin/system-admin.php
 * Dedicated page for Approval & Routing Rules and Emergency Final Approval Bypass.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/superadmin-common.php';

[$user, $db, $bodyClass] = saInitPage();
saHandleExports($db, $user);

$reqTab = trim((string)($_GET['tab'] ?? ''));
if ($reqTab === 'tab-data') {
    header('Location: ' . BASE_URL . '/superadmin/lookup-tables.php');
    exit;
} elseif ($reqTab === 'tab-integrations') {
    header('Location: ' . BASE_URL . '/superadmin/integrations.php');
    exit;
} elseif ($reqTab === 'tab-logs') {
    header('Location: ' . BASE_URL . '/superadmin/system-logs.php');
    exit;
}

$actionMsg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAct = trim((string)($_POST['lookup_action'] ?? ''));
    if ($postAct === 'save_workflow_settings') {
        $wfCount  = trim((string)($_POST['approver_count'] ?? 'default'));
        $wfBypass = trim((string)($_POST['final_approver_bypass_role'] ?? 'superadmin_only'));
        if (function_exists('saveWorkflowSettings')) {
            saveWorkflowSettings($db, $wfCount, $wfBypass, (int)$user['id']);
            logSystemAuditEvent('workflow_settings', 'update_workflow_settings', "Updated workflow settings: approver_count={$wfCount}, bypass={$wfBypass}", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
            $actionMsg = "Approval workflow & final-approver bypass settings saved.";
        }
    } elseif ($postAct === 'save_announcement') {
        $annEnabled = !empty($_POST['announcement_enabled']) ? '1' : '0';
        $annType    = in_array($_POST['announcement_type'] ?? 'info', ['info', 'warning'], true) ? $_POST['announcement_type'] : 'info';
        $annMessage = trim((string)($_POST['announcement_message'] ?? ''));
        saveSystemConfigValue($db, 'system_announcement', [
            'enabled' => $annEnabled,
            'type'    => $annType,
            'message' => $annMessage,
        ]);
        logSystemAuditEvent('system_config', 'save_announcement', ($annEnabled === '1' && $annMessage !== '') ? "Enabled campus announcement: {$annMessage}" : 'Disabled campus announcement banner', (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
        $actionMsg = "Campus-wide announcement banner settings saved.";
    }
}

$wfSettings = function_exists('getWorkflowSettings') ? getWorkflowSettings($db) : ['approver_count' => 'default', 'final_approver_bypass_role' => 'superadmin_only'];
$sysAnnouncement = function_exists('getSystemConfigValue') ? getSystemConfigValue($db, 'system_announcement', ['enabled' => '0', 'type' => 'info', 'message' => '']) : ['enabled' => '0', 'type' => 'info', 'message' => ''];
if (isset($_GET['bypass_done'])) {
    $actionMsg = "Emergency Final Approval Bypass completed and logged to the System Audit Trail.";
}
$bypassQueue = [];
try {
    $bypassQueue = $db->query("
        SELECT a.id, a.title, a.status, a.source, a.event_date, u.name AS proponent_name
        FROM activities a
        JOIN users u ON a.faculty_id = u.id
        WHERE a.status IN ('pending_final_approval', 'endorsed', 'submitted', 'under_review', 'resubmitted')
        ORDER BY (a.status = 'pending_final_approval') DESC, a.updated_at DESC
        LIMIT 25
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Approval &amp; Routing Rules – System Administrator</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
  <?= saSharedStyles() ?>
</head>
<body class="<?= htmlspecialchars($bodyClass) ?>">
  <?php include __DIR__ . '/../includes/sidebar.php'; ?>
  <div class="main-wrap">
    <header class="topbar">
      <div class="page-title">Approval &amp; Routing Rules</div>
      <div class="topbar-right" style="display:flex; align-items:center; gap:10px;">
        <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('defensePortfolioModal').style.display='flex'" title="View Capstone Defense Governance Portfolio">📜 Defense Portfolio</button>
        <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
        <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
      </div>
    </header>

    <div class="content">
      <?php if ($actionMsg): ?>
        <div class="alert alert-success" style="margin-bottom:16px;">✓ <?= htmlspecialchars($actionMsg) ?></div>
      <?php endif; ?>

      <div class="card">
        <div class="card-header">
          <div>
            <h2 style="margin:0;">⚙️ Approval Workflow &amp; Final Approver Bypass Controls</h2>
            <span style="font-size:0.78rem; color:var(--text-muted);">Configure whether proposals require 1 or 2 approvers, and manage emergency bypass when the Final Approver (Dean) is unavailable.</span>
          </div>
        </div>
        <div class="card-body">
          <form method="POST" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(min(100%, 260px), 1fr)); gap:14px; align-items:end; margin-bottom:22px; padding-bottom:18px; border-bottom:1px solid var(--border);">
            <input type="hidden" name="lookup_action" value="save_workflow_settings">
            <div>
              <label class="form-label" style="font-weight:700;">Required Number of Approvers</label>
              <select name="approver_count" class="form-control">
                <option value="default" <?= ($wfSettings['approver_count'] ?? 'default') === 'default' ? 'selected' : '' ?>>Standard (Faculty: 2 Approvers, Student Org: 3 Approvers)</option>
                <option value="1" <?= ($wfSettings['approver_count'] ?? '') === '1' ? 'selected' : '' ?>>1 Approver Only (Direct to Final Approval)</option>
                <option value="2" <?= ($wfSettings['approver_count'] ?? '') === '2' ? 'selected' : '' ?>>2 Approvers (Committee/Org Head → Final Approver)</option>
              </select>
            </div>
            <div>
              <label class="form-label" style="font-weight:700;">Backup / Bypass Authority (If Dean Cannot Approve)</label>
              <select name="final_approver_bypass_role" class="form-control">
                <option value="superadmin_only" <?= ($wfSettings['final_approver_bypass_role'] ?? 'superadmin_only') === 'superadmin_only' ? 'selected' : '' ?>>System Administrator Only (Emergency Override)</option>
                <option value="superadmin_and_admin2" <?= ($wfSettings['final_approver_bypass_role'] ?? '') === 'superadmin_and_admin2' ? 'selected' : '' ?>>System Administrator + Events Committee Head (Admin 2)</option>
              </select>
            </div>
            <div>
              <button type="submit" class="btn btn-primary" style="width:100%;">Save Workflow Settings</button>
            </div>
          </form>

          <h3 style="margin:0 0 10px 0; font-size:0.95rem;">🛡️ Emergency Final Approval Bypass (When Final Approver Is Unavailable)</h3>
          <div class="table-wrap" style="max-height:360px; overflow-y:auto;">
            <table style="width:100%; font-size:0.82rem;">
              <thead>
                <tr>
                  <th>Proposal</th>
                  <th>Proponent</th>
                  <th>Current Stage</th>
                  <th>Event Date</th>
                  <th style="text-align:right;">Emergency Bypass Action</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($bypassQueue)): ?>
                  <tr><td colspan="5" style="text-align:center; padding:24px; color:var(--text-muted);">No pending proposals awaiting approval.</td></tr>
                <?php else: foreach ($bypassQueue as $bq): ?>
                  <tr>
                    <td data-label="Proposal"><strong><?= htmlspecialchars($bq['title']) ?></strong></td>
                    <td data-label="Proponent"><?= htmlspecialchars($bq['proponent_name']) ?></td>
                    <td data-label="Current Stage"><span class="badge badge-info"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $bq['status']))) ?></span></td>
                    <td data-label="Event Date"><?= $bq['event_date'] ? htmlspecialchars(date('M j, Y', strtotime($bq['event_date']))) : '—' ?></td>
                    <td style="text-align:right;">
                      <form method="POST" action="<?= BASE_URL ?>/api/review-action.php" class="sa-bypass-form" style="display:inline-flex; gap:6px; align-items:center; flex-wrap:wrap; justify-content:flex-end;" onsubmit="return confirm('Bypass remaining approval steps and grant Final Approval to this proposal?');">
                        <input type="hidden" name="activity_id" value="<?= (int)$bq['id'] ?>">
                        <input type="hidden" name="action" value="approved">
                        <input type="text" name="notes" class="form-control" placeholder="Bypass reason (e.g. Dean on leave)" required style="flex:1 1 200px; min-width:0; max-width:260px; height:34px; font-size:0.78rem;">
                        <button type="submit" class="btn btn-success btn-sm">✓ Bypass &amp; Final Approve</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- Campus-Wide Announcement / Maintenance Banner -->
      <div class="card" style="margin-top:20px;">
        <div class="card-header">
          <div>
            <h2 style="margin:0;">📢 Campus-Wide Announcement Banner</h2>
            <span style="font-size:0.78rem; color:var(--text-muted);">Display an optional notice banner (e.g. submission deadlines or scheduled maintenance) across all user dashboards.</span>
          </div>
        </div>
        <div class="card-body">
          <form method="POST" style="display:flex; flex-direction:column; gap:12px;">
            <input type="hidden" name="lookup_action" value="save_announcement">
            <div style="display:flex; flex-wrap:wrap; gap:16px; align-items:center;">
              <label style="display:inline-flex; align-items:center; gap:8px; font-weight:700; cursor:pointer; font-size:0.86rem;">
                <input type="checkbox" name="announcement_enabled" value="1" <?= ($sysAnnouncement['enabled'] ?? '0') === '1' ? 'checked' : '' ?>>
                Enable Banner Across System
              </label>
              <select name="announcement_type" class="form-control" style="max-width:220px; font-size:0.84rem;">
                <option value="info" <?= ($sysAnnouncement['type'] ?? 'info') === 'info' ? 'selected' : '' ?>>ℹ️ Info Notice (Blue)</option>
                <option value="warning" <?= ($sysAnnouncement['type'] ?? '') === 'warning' ? 'selected' : '' ?>>⚠️ Important / Maintenance (Amber)</option>
              </select>
            </div>
            <input type="text" name="announcement_message" class="form-control" maxlength="240" placeholder="e.g. Reminder: All 1st Semester activity proposals must be submitted by December 15." value="<?= htmlspecialchars($sysAnnouncement['message'] ?? '') ?>">
            <div>
              <button type="submit" class="btn btn-primary btn-sm">💾 Save Announcement Banner</button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </div>

  <!-- Capstone Defense Portfolio Modal -->
  <div id="defensePortfolioModal" class="sa-modal-overlay" style="display:none;" role="dialog" aria-modal="true">
    <div class="sa-modal-card" style="max-width:780px;">
      <div class="sa-modal-header">
        <div>
          <h3 style="margin:0; font-size:1.05rem;">📜 Capstone Defense Governance Portfolio</h3>
          <div style="font-size:0.78rem; color:var(--text-muted);">Panel 1 Governance Deliverables (Implementation Plan, Sustainability, MOU &amp; UAT Summary).</div>
        </div>
        <div style="display:flex; gap:8px;">
          <button type="button" class="btn btn-outline btn-sm" onclick="window.print()">🖨️ Print</button>
          <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('defensePortfolioModal').style.display='none'">✕</button>
        </div>
      </div>
      <div class="sa-modal-body">
        <div class="sa-grid-2">
          <div style="padding:12px; background:var(--bg-base); border:1px solid var(--border); border-radius:10px; font-size:0.8rem; line-height:1.5;">
            <strong style="color:#0284c7;">1. Free-of-Charge &amp; Implementation Plan (I.1 &amp; I.2)</strong><br>
            Deployed at ₱0.00 software license cost using open-source PHP/MySQL with a 3-month campus rollout (Pilot Setup, Role Onboarding, Full Cutover).
          </div>
          <div style="padding:12px; background:var(--bg-base); border:1px solid var(--border); border-radius:10px; font-size:0.8rem; line-height:1.5;">
            <strong style="color:#10b981;">2. 3-Year Sustainability Plan (I.3)</strong><br>
            Year 1 stabilization &amp; SQL backups, Year 2 BSIT intern handover, Year 3 institutional term archiving &amp; multi-year KPI benchmarking.
          </div>
          <div style="padding:12px; background:var(--bg-base); border:1px solid var(--border); border-radius:10px; font-size:0.8rem; line-height:1.5;">
            <strong style="color:#8b5cf6;">3. Memorandum of Understanding / MOU (I.4)</strong><br>
            Perpetual royalty-free turnover to STI College Marikina with RA 10173 data privacy compliance and full administrator documentation.
          </div>
          <div style="padding:12px; background:var(--bg-base); border:1px solid var(--border); border-radius:10px; font-size:0.8rem; line-height:1.5;">
            <strong style="color:#f59e0b;">4. 5-Expert Testing &amp; 30-User UAT (I.5 &amp; I.6)</strong><br>
            Evaluated across ISO/IEC 25010 criteria by 5 IT/domain experts and 30 multi-role campus users.
          </div>
        </div>
      </div>
      <div class="sa-modal-footer">
        <button type="button" class="btn btn-primary btn-sm" onclick="document.getElementById('defensePortfolioModal').style.display='none'">Close</button>
      </div>
    </div>
  </div>

  <?php include __DIR__ . '/../includes/superadmin-help-modal.php'; ?>
  <script>
    var dpm = document.getElementById('defensePortfolioModal');
    if (dpm) dpm.addEventListener('click', function(e) { if (e.target === dpm) dpm.style.display = 'none'; });
  </script>
</body>
</html>
