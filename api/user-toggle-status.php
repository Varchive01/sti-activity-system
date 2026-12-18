<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('superadmin');
requireCsrfToken();

$currentUser = currentUser();
$db = getDB();

$defaultRedirect = match ($currentUser['role']) {
    'superadmin' => BASE_URL . '/superadmin/users.php',
    'dean'       => BASE_URL . '/dean/users.php',
    default      => BASE_URL . '/admin2/users.php',
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $defaultRedirect . '?error=invalid_method');
    exit;
}

$targetId = (int)($_POST['user_id'] ?? 0);
if ($targetId <= 0) {
    header('Location: ' . $defaultRedirect . '?error=invalid_user');
    exit;
}

if ($targetId === (int)$currentUser['id']) {
    header('Location: ' . $defaultRedirect . '?error=forbidden_self_demotion');
    exit;
}

try {
    $activeCol = $db->query("SHOW COLUMNS FROM users LIKE 'is_active'")->fetch(PDO::FETCH_ASSOC);
    if (!$activeCol) {
        $db->exec("ALTER TABLE users ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER department");
    }

    $stmt = $db->prepare("SELECT id, name, email, role, COALESCE(is_active, 1) AS is_active FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$targetId]);
    $target = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$target) {
        header('Location: ' . $defaultRedirect . '?error=user_not_found');
        exit;
    }

    if ($currentUser['role'] === 'admin2' && !in_array($target['role'], ['faculty', 'program_head'], true)) {
        header('Location: ' . $defaultRedirect . '?error=forbidden_target');
        exit;
    }

    $newStatus = ((int)$target['is_active'] === 1) ? 0 : 1;
    if ($newStatus === 0 && $target['role'] === 'dean') {
        $deanActive = (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'dean' AND COALESCE(is_active, 1) = 1")->fetchColumn();
        if ($deanActive <= 1) {
            header('Location: ' . $defaultRedirect . '?error=forbidden_last_dean');
            exit;
        }
    }

    $db->prepare("UPDATE users SET is_active = ? WHERE id = ?")->execute([$newStatus, $targetId]);
    $actWord = $newStatus === 1 ? 'reactivated' : 'deactivated';
    logSystemAuditEvent('user_management', "user_{$actWord}", "Account {$actWord}: {$target['name']} ({$target['email']})", (int)$currentUser['id'], $currentUser['name'] ?? '', $currentUser['role'] ?? '');
    header('Location: ' . $defaultRedirect . '?msg=' . urlencode("Account '{$target['name']}' has been {$actWord}."));
    exit;
} catch (\Throwable $e) {
    error_log('user-toggle-status error: ' . $e->getMessage());
    header('Location: ' . $defaultRedirect . '?error=database_error');
    exit;
}
