<?php
// Verification Test: Exactly Single Hamburger Menu Button Across All Dashboards and Roles

$baseDir = dirname(__DIR__);

echo "======================================================\n";
echo "Testing Single Hamburger Toggle Parity (All Roles)    \n";
echo "======================================================\n\n";

$errors = [];

$filesToCheck = [
    'program_head/dashboard.php'    => 'Program Head Dashboard',
    'program_head/contributors.php' => 'Program Head Contributors',
    'faculty/dashboard.php'         => 'Faculty Dashboard',
    'faculty/activities.php'        => 'Faculty Activities',
    'faculty/my-activities.php'     => 'Faculty My Activities',
    'faculty/drafts.php'            => 'Faculty Drafts',
    'admin1/dashboard.php'          => 'Admin 1 Dashboard',
    'admin2/dashboard.php'          => 'Admin 2 Dashboard',
    'dean/dashboard.php'            => 'Dean Dashboard',
];

foreach ($filesToCheck as $file => $name) {
    $content = file_get_contents($baseDir . '/' . $file);
    if (strpos($content, '<button class="mobile-nav-toggle"') !== false || strpos($content, 'id="mobileNavToggle"') !== false) {
        $errors[] = "{$name} ({$file}): Contains hardcoded mobile-nav-toggle button";
    } else {
        echo "[PASS] {$name}: Has NO hardcoded duplicate hamburger button\n";
    }
}

// Check sidebar duplicate guard
$sidebarContent = file_get_contents($baseDir . '/includes/sidebar.php');
if (!str_contains($sidebarContent, "topbar.querySelector('.mobile-nav-toggle')")) {
    $errors[] = "includes/sidebar.php: Missing querySelector('.mobile-nav-toggle') duplicate guard";
} else {
    echo "[PASS] includes/sidebar.php: Guard prevents injecting duplicate hamburger toggle button\n";
}

echo "\n------------------------------------------------------\n";
if (empty($errors)) {
    echo "ALL 10 SINGLE HAMBURGER TOGGLE CHECKS PASSED!\n";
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
