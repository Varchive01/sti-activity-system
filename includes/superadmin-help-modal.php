<?php
/**
 * Shared Superadmin Quick Guide Modal
 * Wired to #sidebar-help-btn on Superadmin pages.
 */
?>
<div id="superadminHelpModal" class="sa-modal-overlay" role="dialog" aria-modal="true" aria-labelledby="saHelpModalTitle" style="display:none;">
  <div class="sa-modal-card" style="max-width:640px;">
    <div class="sa-modal-header">
      <div>
        <h3 id="saHelpModalTitle" style="margin:0; font-size:1.05rem;">📘 System Administrator Quick Guide</h3>
        <div style="font-size:0.78rem; color:var(--text-muted); margin-top:2px;">Overview of system configuration, user management, integrations, and audit tools.</div>
      </div>
      <button type="button" class="btn btn-outline btn-sm" onclick="closeSuperadminHelpModal()" aria-label="Close">✕</button>
    </div>
    <div class="sa-modal-body" style="display:flex; flex-direction:column; gap:12px; font-size:0.84rem; line-height:1.55;">
      <div style="padding:10px 12px; border:1px solid var(--border); border-radius:10px; background:var(--bg-base);">
        <strong>1. Approval &amp; Routing Rules</strong><br>
        Configure how many approvers a proposal needs (1, 2, or Standard), manage emergency Final Approver bypass when the Dean is unavailable, and customize signatory/semester labels.
      </div>
      <div style="padding:10px 12px; border:1px solid var(--border); border-radius:10px; background:var(--bg-base);">
        <strong>2. Institutional Data</strong><br>
        Add, edit, activate/archive, or delete Academic Terms and Authorized Student Organizations, and update Departments, Manpower Roles, and Campus Venues without touching source code.
      </div>
      <div style="padding:10px 12px; border:1px solid var(--border); border-radius:10px; background:var(--bg-base);">
        <strong>3. Integrations &amp; Backups</strong><br>
        Monitor Google Forms, OneDrive, and Gemini AI status, reauthorize OAuth tokens or update the Gemini API key, export `.SQL`/`.CSV` backups, and bulk-archive completed activities by year.
      </div>
      <div style="padding:10px 12px; border:1px solid var(--border); border-radius:10px; background:var(--bg-base);">
        <strong>4. System Audit Logs &amp; User Accounts</strong><br>
        Search and filter all security, login, and approval events in real time, or open <strong>User Management</strong> to suspend/reactivate accounts without losing activity history.
      </div>
    </div>
    <div class="sa-modal-footer">
      <button type="button" class="btn btn-primary btn-sm" onclick="closeSuperadminHelpModal()">Got it</button>
    </div>
  </div>
</div>
<style>
  .sa-modal-overlay {
    position: fixed;
    inset: 0;
    z-index: 99990;
    background: rgba(15, 23, 42, 0.58);
    backdrop-filter: blur(3px);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 16px;
  }
  .sa-modal-card {
    width: 100%;
    max-height: 88vh;
    background: var(--bg-card, #ffffff);
    color: var(--text-main, #0f172a);
    border: 1px solid var(--border, #e2e8f0);
    border-radius: 14px;
    box-shadow: 0 20px 45px rgba(15, 23, 42, 0.25);
    display: flex;
    flex-direction: column;
    overflow: hidden;
  }
  .sa-modal-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
    padding: 16px 20px;
    border-bottom: 1px solid var(--border, #e2e8f0);
  }
  .sa-modal-body {
    padding: 16px 20px;
    overflow-y: auto;
  }
  .sa-modal-footer {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    padding: 12px 20px;
    border-top: 1px solid var(--border, #e2e8f0);
    background: var(--bg-base, #f8fafc);
  }
</style>
<script>
  function openSuperadminHelpModal() {
    var m = document.getElementById('superadminHelpModal');
    if (m) m.style.display = 'flex';
  }
  function closeSuperadminHelpModal() {
    var m = document.getElementById('superadminHelpModal');
    if (m) m.style.display = 'none';
  }
  (function() {
    var m = document.getElementById('superadminHelpModal');
    if (m) {
      m.addEventListener('click', function(e) {
        if (e.target === m) closeSuperadminHelpModal();
      });
    }
    document.addEventListener('click', function(e) {
      var btn = e.target && e.target.closest ? e.target.closest('#sidebar-help-btn') : null;
      if (btn) {
        e.preventDefault();
        e.stopImmediatePropagation();
        openSuperadminHelpModal();
      }
    }, true);
  })();
</script>
