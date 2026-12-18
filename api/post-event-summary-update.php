<?php
/**
 * api/post-event-summary-update.php
 *
 * Persists Dean / Admin2 human-in-the-loop edits to AI thematic feedback
 * and post-event assessment summaries so reports and PDF/CSV exports
 * output the approved narrative.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('dean', 'admin2', 'admin1', 'program_head', 'faculty');

$user = currentUser();
$db   = getDB();

$isAjax = (
    (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') ||
    (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'))
);

$sendJson = static function (int $status, array $payload): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if ($isAjax) $sendJson(405, ['success' => false, 'error' => 'Method Not Allowed.']);
    header('Location: ' . BASE_URL . '/');
    exit;
}

$activityId = (int)($_POST['activity_id'] ?? 0);
if ($activityId <= 0) {
    if ($isAjax) $sendJson(400, ['success' => false, 'error' => 'Invalid activity ID.']);
    header('Location: ' . BASE_URL . '/');
    exit;
}

$role = $user['role'] ?? '';
$isGovernanceRole = in_array($role, ['dean', 'admin2'], true);
if (!$isGovernanceRole && !canUserAccessActivity($activityId, 'modify', (int)$user['id'], $role, $user['dept'] ?? '')) {
    if ($isAjax) $sendJson(403, ['success' => false, 'error' => 'Access denied.']);
    renderAccessDenied('You do not have permission to edit this activity summary.');
}

$aiAssessmentSummary = trim((string)($_POST['ai_assessment_summary'] ?? ''));
$commentsSummary     = trim((string)($_POST['comments_summary'] ?? ''));
$recommendations     = trim((string)($_POST['ai_recommendations'] ?? ''));

try {
    $peCols = $db->query("SHOW COLUMNS FROM post_event")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['comments_summary' => 'TEXT NULL', 'ai_recommendations' => 'TEXT NULL', 'ai_assessment_summary' => 'TEXT NULL'] as $col => $def) {
        if (!in_array($col, $peCols, true)) {
            $db->exec("ALTER TABLE post_event ADD COLUMN {$col} {$def}");
        }
    }

    $chk = $db->prepare("SELECT id FROM post_event WHERE activity_id = ? LIMIT 1");
    $chk->execute([$activityId]);
    $peId = $chk->fetchColumn();

    if ($peId) {
        $db->prepare("
            UPDATE post_event
            SET ai_assessment_summary = ?,
                comments_summary = ?,
                observations = COALESCE(NULLIF(?, ''), observations),
                ai_recommendations = COALESCE(NULLIF(?, ''), ai_recommendations),
                recommendations = COALESCE(NULLIF(?, ''), recommendations)
            WHERE activity_id = ?
        ")->execute([
            $aiAssessmentSummary ?: null,
            $commentsSummary ?: null,
            $commentsSummary,
            $recommendations,
            $recommendations,
            $activityId
        ]);
    } else {
        $db->prepare("
            INSERT INTO post_event (activity_id, submitted_by, submitted_at, comments_summary, ai_recommendations, ai_assessment_summary, observations, recommendations)
            VALUES (?, ?, NOW(), ?, ?, ?, ?, ?)
        ")->execute([
            $activityId,
            (int)$user['id'],
            $commentsSummary ?: null,
            $recommendations ?: null,
            $aiAssessmentSummary ?: null,
            $commentsSummary ?: null,
            $recommendations ?: null,
        ]);
    }

    // Keep cached KPI analytics JSON synchronized with the approved summary for PDF/CSV exports
    $aiStmt = $db->prepare("SELECT analytics_json FROM activity_kpi_analytics WHERE activity_id = ? LIMIT 1");
    $aiStmt->execute([$activityId]);
    $rawAnalytics = $aiStmt->fetchColumn();
    if ($rawAnalytics) {
        $decoded = json_decode((string)$rawAnalytics, true);
        if (is_array($decoded)) {
            if ($aiAssessmentSummary !== '') {
                $decoded['overall_insight'] = $aiAssessmentSummary;
            } elseif ($commentsSummary !== '') {
                $decoded['overall_insight'] = $commentsSummary;
            }
            $decoded['human_edited'] = true;
            $decoded['edited_by'] = $user['name'] ?? 'Authorized Reviewer';
            $db->prepare("UPDATE activity_kpi_analytics SET analytics_json = ? WHERE activity_id = ?")
               ->execute([json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $activityId]);
        }
    }

    if (function_exists('logSystemAuditEvent')) {
        logSystemAuditEvent('post_event_governance', 'edit_ai_summary', "Updated approved AI thematic/assessment summary for activity #{$activityId}", (int)$user['id'], $user['name'] ?? '', $role);
    }

    if ($isAjax) {
        $sendJson(200, ['success' => true, 'message' => 'Approved AI summary saved successfully.']);
    }

    $redirectBack = trim((string)($_POST['redirect'] ?? ''));
    if ($redirectBack !== '' && str_starts_with($redirectBack, BASE_URL)) {
        $sep = str_contains($redirectBack, '?') ? '&' : '?';
        header("Location: {$redirectBack}{$sep}summary_saved=1");
        exit;
    }
    $dir = in_array($role, ['dean', 'admin1', 'admin2'], true) ? $role : 'faculty';
    header("Location: " . BASE_URL . "/{$dir}/view-activity.php?id={$activityId}&summary_saved=1");
    exit;
} catch (\Throwable $e) {
    error_log("post-event-summary-update error: " . $e->getMessage());
    if ($isAjax) $sendJson(500, ['success' => false, 'error' => 'Failed to save summary.']);
    header("Location: " . BASE_URL . "/dean/view-activity.php?id={$activityId}&error=summary_save_failed");
    exit;
}
