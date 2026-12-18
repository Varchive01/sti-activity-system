<?php
/**
 * api/user-create.php
 *
 * Secure server-side endpoint for User Account Creation.
 * Authorized for Dean and Admin2 only.
 * Enforces role hierarchy, permission-aware role assignment, CSRF protection,
 * and creator-provided default password with forced first-login change.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// 1. Authoritative Guard: Only System Administrator (superadmin) may create user accounts
requireRole('superadmin');

// 2. CSRF Token Protection
requireCsrfToken();

$currentUser = currentUser();
$db = getDB();

// Determine if client expects JSON
$isJsonRequest = (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) ||
                  (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

// Determine base redirect path based on authenticated user's role
$defaultRedirect = BASE_URL . '/superadmin/users.php';

$redirectUrl = $defaultRedirect;
if (!empty($_POST['redirect'])) {
    $allowedPrefixes = [BASE_URL . '/superadmin/users.php'];
    foreach ($allowedPrefixes as $prefix) {
        if (str_starts_with($_POST['redirect'], $prefix)) {
            $redirectUrl = $_POST['redirect'];
            break;
        }
    }
}

function respondError(string $errorCode, string $errorMessage, bool $isJson, string $redirectBase, int $httpCode = 422): void {
    if ($isJson) {
        http_response_code($httpCode);
        header('Content-Type: application/json');
        echo json_encode([
            'success'    => false,
            'error_code' => $errorCode,
            'error'      => $errorMessage
        ]);
        exit;
    }
    $separator = str_contains($redirectBase, '?') ? '&' : '?';
    header("Location: {$redirectBase}{$separator}error=" . urlencode($errorCode));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondError('invalid_method', 'Only POST requests are allowed.', $isJsonRequest, $redirectUrl, 405);
}

// 3. Extract Inputs
$name            = trim($_POST['name'] ?? '');
$email           = strtolower(trim($_POST['email'] ?? ''));
$department      = trim($_POST['department'] ?? '');
$requestedRole   = trim($_POST['role'] ?? 'faculty');
$defaultPassword = $_POST['password'] ?? '';

// 4. Validate Inputs
if ($name === '') {
    respondError('missing_name', 'Full Name is required.', $isJsonRequest, $redirectUrl);
}

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respondError('invalid_email', 'A valid email address is required.', $isJsonRequest, $redirectUrl);
}

// 5. Authoritative Role Hierarchy & Permission Validation (SysAd Only)
$assignedRole = '';
if ($currentUser['role'] === 'superadmin') {
    if (!in_array($requestedRole, ['faculty', 'admin1', 'admin2', 'program_head', 'dean', 'superadmin'], true)) {
        respondError('invalid_role', 'Invalid role selected.', $isJsonRequest, $redirectUrl, 400);
    }
    $assignedRole = $requestedRole;
} else {
    respondError('unauthorized', 'Only System Administrator is authorized to create user accounts.', $isJsonRequest, $redirectUrl, 403);
}

// Helper to normalize department inputs (e.g. IT -> IT Department, GE -> G.E. Department, THM -> THM Department)
$normalizeDept = function(string $d): string {
    $trimmed = trim($d);
    $map = [
        'it'              => 'IT Department',
        'it department'   => 'IT Department',
        'thm'             => 'THM Department',
        'thm department'  => 'THM Department',
        'ge'              => 'G.E. Department',
        'g.e.'            => 'G.E. Department',
        'g.e. department' => 'G.E. Department',
        'ge department'   => 'G.E. Department',
        'administration'  => 'Administration',
    ];
    $key = strtolower($trimmed);
    return $map[$key] ?? $trimmed;
};

$normalizedDept = $department !== '' ? $normalizeDept($department) : '';

// 6. Validate Department
$allowedDepartments = [
    'IT Department',
    'G.E. Department',
    'THM Department',
    'Administration',
];

if ($assignedRole === 'program_head') {
    // Program Head MUST be assigned to an academic department: IT, THM, or GE
    if ($normalizedDept === '' || !in_array($normalizedDept, ['IT Department', 'G.E. Department', 'THM Department'], true)) {
        respondError('missing_program_head_department', 'Program Head must be assigned to a valid department: IT, THM, or GE.', $isJsonRequest, $redirectUrl, 422);
    }
    $department = $normalizedDept;
} else {
    // For other roles, department is optional, but if provided must be one of the allowed departments
    if ($normalizedDept !== '' && !in_array($normalizedDept, $allowedDepartments, true)) {
        respondError('invalid_department', 'Invalid department selected. Must be IT Department, G.E. Department, THM Department, or Administration.', $isJsonRequest, $redirectUrl, 422);
    }
    if ($normalizedDept !== '') {
        $department = $normalizedDept;
    }
}

// 6. Handle Password (Optional Default Password or Auto-Generated Secure Hash)
$mustChangePassword = 0;
if ($defaultPassword !== '') {
    if (strlen($defaultPassword) < 6) {
        respondError('invalid_password', 'Password must be at least 6 characters long.', $isJsonRequest, $redirectUrl);
    }
    $passwordToHash = $defaultPassword;
    $mustChangePassword = 1;
} else {
    // Generate secure random initial password to satisfy NOT NULL database constraint
    $passwordToHash = bin2hex(random_bytes(16));
    $mustChangePassword = 0;
}

// 7. Duplicate Email Validation
$checkStmt = $db->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1');
$checkStmt->execute([$email]);
if ($checkStmt->fetch()) {
    respondError('duplicate_email', 'An account with this email address already exists.', $isJsonRequest, $redirectUrl);
}

// 8. Secure Password Hashing
$hashedPassword = password_hash($passwordToHash, PASSWORD_DEFAULT);

// 9. Insert User Account
try {
    $insertStmt = $db->prepare('
        INSERT INTO users (name, email, password, role, must_change_password, department)
        VALUES (?, ?, ?, ?, ?, ?)
    ');
    $insertStmt->execute([
        $name,
        $email,
        $hashedPassword,
        $assignedRole,
        $mustChangePassword,
        $department !== '' ? $department : null,
    ]);
    $newUserId = (int)$db->lastInsertId();

    if ($isJsonRequest) {
        http_response_code(201);
        header('Content-Type: application/json');
        echo json_encode([
            'success'              => true,
            'user_id'              => $newUserId,
            'name'                 => $name,
            'email'                => $email,
            'role'                 => $assignedRole,
            'must_change_password' => $mustChangePassword,
            'message'              => 'User account created successfully.'
        ]);
        exit;
    }

    $separator = str_contains($redirectUrl, '?') ? '&' : '?';
    header("Location: {$redirectUrl}{$separator}created=1");
    exit;

} catch (PDOException $e) {
    if ($e->getCode() === '23000') {
        respondError('duplicate_email', 'An account with this email address already exists.', $isJsonRequest, $redirectUrl);
    }
    respondError('database_error', 'An error occurred while creating the account. Please try again.', $isJsonRequest, $redirectUrl);
}
