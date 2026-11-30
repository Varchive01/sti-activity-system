<?php
// Verification Test: Desktop Filter Fields Shortening & Mobile Parity

$baseDir = dirname(__DIR__);
$css = file_get_contents($baseDir . '/assets/css/main.css');
$myActs = file_get_contents($baseDir . '/faculty/my-activities.php');
$acts = file_get_contents($baseDir . '/faculty/activities.php');
$admin1Acts = file_get_contents($baseDir . '/admin1/activities.php');
$admin2Acts = file_get_contents($baseDir . '/admin2/activities.php');
$deanActs = file_get_contents($baseDir . '/dean/activities.php');

echo "======================================================\n";
echo "Testing Desktop Filter Fields Shortening & Mobile Parity\n";
echo "======================================================\n\n";

$errors = [];

// 1. Verify CSS Desktop Media Query exists
if (!str_contains($css, '@media (min-width: 769px)')) {
    $errors[] = "main.css: Missing @media (min-width: 769px) desktop scope";
} else {
    echo "[PASS] main.css: Desktop media query (min-width: 769px) defined\n";
}

// 2. Verify search input is shortened on desktop
if (!str_contains($css, 'html body .filters input[type="text"]') || !str_contains($css, 'width: 280px !important;')) {
    $errors[] = "main.css: Search input width is not shortened to 280px on desktop";
} else {
    echo "[PASS] main.css: Search input explicitly shortened (280px) on desktop\n";
}

// 3. Verify select dropdown is shortened on desktop
if (!str_contains($css, 'html body .filters select') || !str_contains($css, 'width: 180px !important;')) {
    $errors[] = "main.css: Select dropdown width is not shortened to 180px on desktop";
} else {
    echo "[PASS] main.css: Status select dropdown explicitly shortened (180px) on desktop\n";
}

// 4. Verify mobile view preservation
if (!str_contains($css, '@media (max-width: 768px)') || !str_contains($css, 'html body form.filters input')) {
    $errors[] = "main.css: Mobile view stacking rules missing";
} else {
    echo "[PASS] main.css: Mobile view (max-width: 768px) full-width stacking preserved\n";
}

// 5. Verify faculty/my-activities.php uses standard form.filters
if (!str_contains($myActs, '<form method="GET" class="filters">')) {
    $errors[] = "faculty/my-activities.php: Does not use clean <form method=\"GET\" class=\"filters\">";
} else {
    echo "[PASS] faculty/my-activities.php: Uses standard form.filters\n";
}

// 6. Verify cross-role activities pages have filter form
if (!str_contains($acts, 'class="filters"')) {
    $errors[] = "faculty/activities.php: Missing class=\"filters\"";
} else {
    echo "[PASS] faculty/activities.php: Contains class=\"filters\"\n";
}

if (!str_contains($admin1Acts, 'class="filters"')) {
    $errors[] = "admin1/activities.php: Missing class=\"filters\"";
} else {
    echo "[PASS] admin1/activities.php: Contains class=\"filters\"\n";
}

if (!str_contains($admin2Acts, 'class="filters"')) {
    $errors[] = "admin2/activities.php: Missing class=\"filters\"";
} else {
    echo "[PASS] admin2/activities.php: Contains class=\"filters\"\n";
}

if (!str_contains($deanActs, 'class="filters"')) {
    $errors[] = "dean/activities.php: Missing class=\"filters\"";
} else {
    echo "[PASS] dean/activities.php: Contains class=\"filters\"\n";
}

echo "\n------------------------------------------------------\n";
if (empty($errors)) {
    echo "ALL 9 DESKTOP FILTER SHORTENING CHECKS PASSED!\n";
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
