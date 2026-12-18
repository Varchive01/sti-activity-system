<?php
/**
 * api/rca-save.php
 *
 * Saves 5-Whys Root Cause Analysis and Corrective Action Plan records
 * for events that fall below the 95% target KPI threshold.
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
    renderAccessDenied('You do not have permission to submit Root Cause Analysis for this activity.');
}

$problem    = trim((string)($_POST['problem'] ?? ''));
$whys       = [];
for ($i = 1; $i <= 5; $i++) {
    $w = trim((string)($_POST["why_{$i}"] ?? ''));
    if ($w !== '') {
        $whys[] = "Why {$i}: {$w}";
    }
}
$causesInput = trim((string)($_POST['causes'] ?? ''));
$causes      = !empty($whys) ? implode("\n", $whys) : $causesInput;
$actionPlan  = trim((string)($_POST['action_plan'] ?? ($_POST['explanation'] ?? '')));

if ($problem === '' || $causes === '' || $actionPlan === '') {
    if ($isAjax) {
        $sendJson(422, ['success' => false, 'error' => 'Problem statement, at least one 5-Whys cause, and an Action Plan are required.']);
    }
    header("Location: " . BASE_URL . "/dean/view-activity.php?id={$activityId}&error=rca_incomplete");
    exit;
}

try {
    $chk = $db->prepare("SELECT id FROM root_cause_analysis WHERE activity_id = ? LIMIT 1");
    $chk->execute([$activityId]);
    $existingId = $chk->fetchColumn();

    if ($existingId) {
        $db->prepare("
            UPDATE root_cause_analysis
            SET problem = ?, method = '5_whys', causes = ?, explanation = ?
            WHERE id = ?
        ")->execute([$problem, $causes, $actionPlan, (int)$existingId]);
    } else {
        $db->prepare("
            INSERT INTO root_cause_analysis (activity_id, problem, method, causes, explanation)
            VALUES (?, ?, '5_whys', ?, ?)
        ")->execute([$activityId, $problem, $causes, $actionPlan]);
    }

    if (function_exists('logSystemAuditEvent')) {
        logSystemAuditEvent('rca_governance', 'save_5_whys_rca', "Recorded 5-Whys Root Cause Analysis & Action Plan for activity #{$activityId}", (int)$user['id'], $user['name'] ?? '', $role);
    }

    if ($isAjax) {
        $sendJson(200, ['success' => true, 'message' => 'Root Cause Analysis (5-Whys) and Action Plan saved.']);
    }

    $redirectBack = trim((string)($_POST['redirect'] ?? ''));
    if ($redirectBack !== '' && str_starts_with($redirectBack, BASE_URL)) {
        $sep = str_contains($redirectBack, '?') ? '&' : '?';
        header("Location: {$redirectBack}{$sep}rca_saved=1");
        exit;
    }
    $dir = in_array($role, ['dean', 'admin1', 'admin2'], true) ? $role : 'faculty';
    header("Location: " . BASE_URL . "/{$dir}/view-activity.php?id={$activityId}&rca_saved=1");
    exit;
} catch (\Throwable $e) {
    error_log("rca-save error: " . $e->getMessage());
    if ($isAjax) $sendJson(500, ['success' => false, 'error' => 'Failed to save Root Cause Analysis.']);
    header("Location: " . BASE_URL . "/dean/view-activity.php?id={$activityId}&error=rca_save_failed");
    exit;
}
