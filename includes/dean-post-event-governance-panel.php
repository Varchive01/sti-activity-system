<?php
/**
 * includes/dean-post-event-governance-panel.php
 *
 * Shared UI panel for:
 * 1) Human-in-the-loop editing of AI Thematic Feedback & Assessment Summary (DT-44)
 * 2) Automatic 5-Whys Root Cause Analysis & Action Plan trigger when attendance < 95% (DT-45)
 *
 * Expects in scope: $db, $activity, $postEvent (array|false), $user (array).
 */

if (!empty($activity['id'])) {
    $govActId   = (int)$activity['id'];
    $govRole    = $user['role'] ?? '';
    $govCanEdit = in_array($govRole, ['dean', 'admin2'], true)
        || (function_exists('canUserAccessActivity') && canUserAccessActivity($govActId, 'modify', (int)($user['id'] ?? 0), $govRole, $user['dept'] ?? ''));

    $peRow = is_array($postEvent ?? null) ? $postEvent : [];
    $govTargetAtt = (int)($peRow['target_attendance'] ?? ($activity['target_participants'] ?? 0));
    $govActualAtt = isset($peRow['actual_attendance']) && $peRow['actual_attendance'] !== null ? (int)$peRow['actual_attendance'] : null;
    $govAttPct    = ($govTargetAtt > 0 && $govActualAtt !== null) ? round(($govActualAtt / $govTargetAtt) * 100, 1) : null;
    $needsRca     = ($govAttPct !== null && $govAttPct < 95.0);

    $existingRca = null;
    try {
        $rcaStmt = $db->prepare("SELECT * FROM root_cause_analysis WHERE activity_id = ? ORDER BY id DESC LIMIT 1");
        $rcaStmt->execute([$govActId]);
        $existingRca = $rcaStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) {}

    $prefillAiSummary = trim((string)($peRow['ai_assessment_summary'] ?? ''));
    $prefillThemeSum  = trim((string)($peRow['comments_summary'] ?? ($peRow['observations'] ?? '')));
    $prefillRecs      = trim((string)($peRow['ai_recommendations'] ?? ($peRow['recommendations'] ?? '')));

    $currentReqUri = htmlspecialchars($_SERVER['REQUEST_URI'] ?? '');
    $redirectSelf  = (defined('BASE_URL') ? BASE_URL : '') . ($currentReqUri !== '' ? '/' . ltrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '', '/') . (parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY) ? '?' . parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY) : '') : '');
    // Normalize redirect path safely
    $redirectSelf = BASE_URL . '/' . ltrim(str_replace(parse_url(BASE_URL, PHP_URL_PATH) ?: '', '', parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: ''), '/');
    $qStr = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY);
    if ($qStr) {
        $redirectSelf .= '?' . $qStr;
    }

    // Parse existing 5-Whys lines if present
    $whyLines = ['', '', '', '', ''];
    if (!empty($existingRca['causes'])) {
        $rawLines = preg_split('/\r?\n/', trim((string)$existingRca['causes']));
        foreach ($rawLines as $idx => $line) {
            if ($idx < 5) {
                $whyLines[$idx] = preg_replace('/^Why\s*\d+\s*:\s*/i', '', trim($line));
            }
        }
    }
    $defaultProblem = $existingRca['problem']
        ?? ($needsRca ? "Attendance reached {$govAttPct}% ({$govActualAtt}/{$govTargetAtt}), below the 95% target KPI threshold." : '');
?>

<?php if ($govCanEdit && (!empty($peRow) || ($activity['status'] ?? '') === 'completed')): ?>
  <div class="card detail-section-card" id="aiSummaryEditSection" style="margin-bottom:20px; border-left:4px solid #0284c7;">
    <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
      <h2><span>✍️</span> Review &amp; Approve AI Thematic Feedback Summary</h2>
      <span class="badge badge-info" style="font-size:0.74rem;">Human-in-the-Loop Governance</span>
    </div>
    <div class="card-body">
      <?php if (isset($_GET['summary_saved'])): ?>
        <div class="alert alert-success" style="margin-bottom:12px;">✓ Approved AI thematic feedback and assessment summary saved for reports and exports.</div>
      <?php endif; ?>
      <form method="POST" action="<?= BASE_URL ?>/api/post-event-summary-update.php" style="display:flex; flex-direction:column; gap:12px;">
        <input type="hidden" name="activity_id" value="<?= $govActId ?>">
        <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirectSelf) ?>">
        <div>
          <label class="form-label" for="gov_comments_summary" style="font-weight:700; font-size:0.84rem;">Thematic Feedback Summary</label>
          <textarea name="comments_summary" id="gov_comments_summary" class="form-control" rows="3" placeholder="Edit or refine the AI-generated thematic participant feedback summary..."><?= htmlspecialchars($prefillThemeSum) ?></textarea>
        </div>
        <div>
          <label class="form-label" for="gov_ai_assessment_summary" style="font-weight:700; font-size:0.84rem;">Overall AI Assessment Narrative (Included in PDF/CSV Reports)</label>
          <textarea name="ai_assessment_summary" id="gov_ai_assessment_summary" class="form-control" rows="3" placeholder="Edit or approve the final assessment narrative before exporting compliance reports..."><?= htmlspecialchars($prefillAiSummary) ?></textarea>
        </div>
        <div>
          <label class="form-label" for="gov_ai_recommendations" style="font-weight:700; font-size:0.84rem;">Approved Actionable Recommendations</label>
          <textarea name="ai_recommendations" id="gov_ai_recommendations" class="form-control" rows="2" placeholder="Optional refinement of recommendations..."><?= htmlspecialchars($prefillRecs) ?></textarea>
        </div>
        <div style="display:flex; justify-content:flex-end;">
          <button type="submit" class="btn btn-primary btn-sm">💾 Save Approved Summary</button>
        </div>
      </form>
    </div>
  </div>
<?php endif; ?>

<?php if ($needsRca || !empty($existingRca)): ?>
  <div class="card detail-section-card" id="rca5WhysSection" style="margin-bottom:20px; border-left:4px solid <?= $needsRca ? '#d97706' : '#059669' ?>;">
    <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
      <h2><span>🔍</span> Root Cause Analysis (5-Whys) &amp; Action Plan</h2>
      <?php if ($needsRca): ?>
        <span class="badge badge-warning" style="font-size:0.75rem;">Triggered: <?= $govAttPct ?>% Attendance (&lt; 95% Target)</span>
      <?php else: ?>
        <span class="badge badge-success" style="font-size:0.75rem;">Recorded</span>
      <?php endif; ?>
    </div>
    <div class="card-body">
      <?php if (isset($_GET['rca_saved'])): ?>
        <div class="alert alert-success" style="margin-bottom:12px;">✓ Root Cause Analysis (5-Whys) and Action Plan saved.</div>
      <?php endif; ?>
      <?php if ($needsRca && empty($existingRca)): ?>
        <div class="alert alert-warning" style="margin-bottom:14px;">
          ⚠️ <strong>Action Required:</strong> Event attendance (<?= $govAttPct ?>%) is below the <strong>95% target KPI threshold</strong>. Complete the 5-Whys Root Cause Analysis and Action Plan before final sign-off.
        </div>
      <?php endif; ?>

      <?php if ($govCanEdit): ?>
        <form method="POST" action="<?= BASE_URL ?>/api/rca-save.php" style="display:flex; flex-direction:column; gap:12px;">
          <input type="hidden" name="activity_id" value="<?= $govActId ?>">
          <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirectSelf) ?>">
          <div>
            <label class="form-label" style="font-weight:700; font-size:0.84rem;">Problem Statement <span class="text-danger">*</span></label>
            <input type="text" name="problem" class="form-control" required value="<?= htmlspecialchars($defaultProblem) ?>" placeholder="State the KPI shortfall or issue...">
          </div>
          <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:10px;">
            <?php for ($wIdx = 1; $wIdx <= 5; $wIdx++): ?>
              <div>
                <label class="form-label" style="font-weight:600; font-size:0.78rem;">Why <?= $wIdx ?><?= $wIdx === 1 ? ' <span class="text-danger">*</span>' : '' ?></label>
                <input type="text" name="why_<?= $wIdx ?>" class="form-control" <?= $wIdx === 1 ? 'required' : '' ?> value="<?= htmlspecialchars($whyLines[$wIdx - 1]) ?>" placeholder="Cause level <?= $wIdx ?>...">
              </div>
            <?php endfor; ?>
          </div>
          <div>
            <label class="form-label" style="font-weight:700; font-size:0.84rem;">Corrective Action Plan <span class="text-danger">*</span></label>
            <textarea name="action_plan" class="form-control" rows="2" required placeholder="Specific preventive &amp; corrective steps for future runs..."><?= htmlspecialchars((string)($existingRca['explanation'] ?? '')) ?></textarea>
          </div>
          <div style="display:flex; justify-content:flex-end;">
            <button type="submit" class="btn btn-primary btn-sm">💾 Save 5-Whys &amp; Action Plan</button>
          </div>
        </form>
      <?php elseif (!empty($existingRca)): ?>
        <div style="font-size:0.86rem; line-height:1.55;">
          <p><strong>Problem:</strong> <?= htmlspecialchars((string)$existingRca['problem']) ?></p>
          <p><strong>5-Whys Analysis:</strong><br><?= nl2br(htmlspecialchars((string)$existingRca['causes'])) ?></p>
          <p style="margin-bottom:0;"><strong>Action Plan:</strong><br><?= nl2br(htmlspecialchars((string)$existingRca['explanation'])) ?></p>
        </div>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>
<?php } ?>
