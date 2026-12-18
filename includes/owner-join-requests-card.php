<?php
/**
 * Shared Proposal Owner Join Requests Approval Card.
 * Renders pending collaboration join requests whenever the current user owns an editable proposal.
 */
$joinCardAct = $joinCardActivity ?? ($activity ?? null);
$joinCardUsr = $joinCardUser ?? ($user ?? null);
$joinCardActId = (int)($joinCardAct['id'] ?? ($id ?? 0));
$joinCardUserId = (int)($joinCardUsr['id'] ?? 0);
$joinCardIsOwner = ($joinCardActId > 0 && $joinCardUserId > 0 && (int)($joinCardAct['faculty_id'] ?? 0) === $joinCardUserId);
$joinCardEditable = function_exists('isProposalEditableStatus')
    ? isProposalEditableStatus($joinCardAct['status'] ?? '')
    : in_array(strtolower(trim((string)($joinCardAct['status'] ?? ''))), ['draft', 'submitted', 'returned_for_revision', ''], true);

$joinCardPendingReqs = ($joinCardIsOwner && $joinCardEditable && isset($db) && function_exists('getProposalJoinRequests'))
    ? getProposalJoinRequests($db, $joinCardActId, 'pending')
    : [];

if (!defined('JOIN_ACTION_ALERT_BOX_RENDERED')) {
    define('JOIN_ACTION_ALERT_BOX_RENDERED', true);
    echo '<div id="joinActionAlertBox"></div>';
}
?>
<?php if ($joinCardIsOwner && !empty($joinCardPendingReqs)): ?>
  <div class="card no-print" id="ownerJoinRequestsCard" style="margin-bottom:20px; border-left:4px solid #F59E0B;">
    <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
      <h2 style="margin:0; font-size:1rem;">🔔 Pending Collaboration Join Requests (<span id="pendingJoinReqCount"><?= count($joinCardPendingReqs) ?></span>)</h2>
      <span style="font-size:0.78rem; color:var(--text-muted);">Approve to grant Edit access and include them as faculty collaborators.</span>
    </div>
    <div class="card-body" style="padding:14px 18px; display:flex; flex-direction:column; gap:10px;">
      <?php foreach ($joinCardPendingReqs as $jr): ?>
        <div class="join-req-row" id="joinReqRow_<?= (int)$jr['id'] ?>" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; padding:10px 14px; border:1px solid var(--border, #e2e8f0); border-radius:8px; background:var(--bg-base, #f8fafc);">
          <div>
            <strong style="color:var(--text-main);"><?= htmlspecialchars($jr['name']) ?></strong>
            <span style="font-size:0.8rem; color:var(--text-muted); margin-left:6px;">
              <?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)($jr['system_role'] ?? 'faculty')))) ?>
              <?= !empty($jr['department']) ? ' · ' . htmlspecialchars($jr['department']) : '' ?>
            </span>
          </div>
          <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <button type="button" class="btn btn-primary btn-sm" onclick="respondJoinRequestView(<?= (int)$jr['id'] ?>, 'approve', 'co_author', this)" style="background:#059669; border-color:#059669; font-weight:600;">✓ Approve (Can Edit)</button>
            <button type="button" class="btn btn-outline btn-sm" onclick="respondJoinRequestView(<?= (int)$jr['id'] ?>, 'approve', 'contributor', this)">👁️ Can View</button>
            <button type="button" class="btn btn-outline btn-sm" onclick="respondJoinRequestView(<?= (int)$jr['id'] ?>, 'decline', 'co_author', this)" style="color:#dc2626; border-color:#fca5a5;">✕ Decline</button>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
<?php endif; ?>

<?php if (!defined('OWNER_JOIN_CARD_SCRIPT_LOADED') && $joinCardActId > 0): define('OWNER_JOIN_CARD_SCRIPT_LOADED', true); ?>
<script>
  if (typeof window.escapeJoinHtml !== 'function') {
    window.escapeJoinHtml = function(str) {
      if (!str) return '';
      return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
    };
  }
  if (typeof window.respondJoinRequestView !== 'function') {
    window.respondJoinRequestView = async function(reqId, decision, grantRole, btn) {
      if (btn) btn.disabled = true;
      const box = document.getElementById('joinActionAlertBox');
      try {
        const fd = new FormData();
        fd.append('action', 'respond_join');
        fd.append('activity_id', String(<?= (int)$joinCardActId ?>));
        fd.append('request_id', String(reqId));
        fd.append('decision', decision);
        fd.append('grant_role', grantRole);
        const res = await fetch('<?= BASE_URL ?>/api/collaborators.php', { method: 'POST', body: fd });
        const data = await res.json();
        if (data && data.success) {
          const row = document.getElementById('joinReqRow_' + reqId);
          if (row) row.remove();
          const remRows = document.querySelectorAll('#ownerJoinRequestsCard .join-req-row').length;
          const cntEl = document.getElementById('pendingJoinReqCount');
          if (cntEl) cntEl.textContent = String(remRows);
          if (remRows === 0) {
            const card = document.getElementById('ownerJoinRequestsCard');
            if (card) card.style.display = 'none';
          }
          if (box) {
            box.innerHTML = `<div class="alert alert-success" style="margin-bottom:16px; border-radius:10px; padding:12px 16px; background:rgba(16,185,129,0.1); border:1px solid #6EE7B7; color:#047857;">✓ ${window.escapeJoinHtml(data.message)}</div>`;
          }
          if (typeof loadCollaborators === 'function') {
            await loadCollaborators();
          }
          if (typeof loadAvailableFaculty === 'function') {
            await loadAvailableFaculty();
          }
        } else {
          if (btn) btn.disabled = false;
          if (box) {
            box.innerHTML = `<div class="alert alert-danger" style="margin-bottom:16px; border-radius:10px; padding:12px 16px; background:rgba(239,68,68,0.1); border:1px solid #FCA5A5; color:#B91C1C;">⚠️ ${window.escapeJoinHtml((data && data.error) || 'Failed to update join request.')}</div>`;
          }
        }
      } catch (e) {
        if (btn) btn.disabled = false;
      }
    };
  }
</script>
<?php endif; ?>
