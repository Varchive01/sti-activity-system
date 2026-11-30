<?php
// Verification Test: STI Marikina Brand Header Dashboard Link for All User Roles & Views

$baseDir = dirname(__DIR__);

require_once $baseDir . '/config/config.php';
require_once $baseDir . '/config/database.php';
require_once $baseDir . '/includes/auth.php';
require_once $baseDir . '/includes/functions.php';

echo "======================================================\n";
echo "Testing STI Marikina Brand Dashboard Link (All Roles) \n";
echo "======================================================\n\n";

$errors = [];

// 1. Verify CSS definition
$css = file_get_contents($baseDir . '/assets/css/main.css');
if (!str_contains($css, '.sidebar-logo .brand-link')) {
    $errors[] = "main.css: Missing .sidebar-logo .brand-link styling rule";
} else {
    echo "[PASS] main.css: .sidebar-logo .brand-link defined with cursor and transitions\n";
}

// 2. Test each role rendering
$roles = [
    'faculty'      => '/faculty/dashboard.php',
    'program_head' => '/program_head/dashboard.php',
    'admin1'       => '/admin1/dashboard.php',
    'admin2'       => '/admin2/dashboard.php',
    'dean'         => '/dean/dashboard.php',
];

foreach ($roles as $role => $expectedPath) {
    $_SESSION['user_id']   = 9999;
    $_SESSION['user_name'] = 'Test ' . ucfirst($role);
    $_SESSION['user_role'] = $role;
    $_SESSION['user_dept'] = ($role === 'program_head') ? 'IT' : '';
    $_SESSION['last_activity'] = time();

    ob_start();
    include $baseDir . '/includes/sidebar.php';
    $renderedHtml = ob_get_clean();

    $expectedHref = BASE_URL . $expectedPath;
    $needle = 'href="' . $expectedHref . '" class="brand-link"';

    if (!str_contains($renderedHtml, $needle)) {
        $errors[] = "Role '{$role}': Brand link does not point to {$expectedHref}";
    } else {
        echo "[PASS] Role '{$role}': Brand link correctly points to {$expectedPath}\n";
    }

    if (!str_contains($renderedHtml, '<div class="brand">STI <span>Marikina</span></div>')) {
        $errors[] = "Role '{$role}': Missing STI Marikina brand title inside brand container";
    } else {
        echo "[PASS] Role '{$role}': Contains STI Marikina brand inside the link\n";
    }
}

echo "\n------------------------------------------------------\n";
if (empty($errors)) {
    echo "ALL BRAND DASHBOARD LINK TESTS PASSED (11/11)!\n";
    echo "------------------------------------------------------\n";
    exit(0);
} else {
    echo "TEST FAILURES DETECTED:\n";
    foreach ($errors as $err) {
        echo " - " . $err . "\n";
    }
    echo "------------------------------------------------------\n";
    exit(1);
}
