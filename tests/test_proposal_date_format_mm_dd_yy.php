<?php
// Verification Test: HTML5 Date Input on New Proposal and Edit Proposal Pages

$baseDir = dirname(__DIR__);

echo "======================================================\n";
echo "Testing Proposal Pages Native HTML5 Date Input Parity \n";
echo "======================================================\n\n";

$errors = [];

// 1. Check faculty/proposal-create.php has HTML5 date inputs and no flatpickr
$createContent = file_get_contents($baseDir . '/faculty/proposal-create.php');
if (str_contains($createContent, 'flatpickr.min.css')) {
    $errors[] = "faculty/proposal-create.php still includes flatpickr.min.css in <head>";
} else {
    echo "[PASS] faculty/proposal-create.php does not load flatpickr.min.css\n";
}

if (str_contains($createContent, 'flatpickr.min.js') || str_contains($createContent, 'armes-date-format.js')) {
    $errors[] = "faculty/proposal-create.php still includes flatpickr.min.js or armes-date-format.js";
} else {
    echo "[PASS] faculty/proposal-create.php uses native HTML5 date input without custom JS pickers\n";
}

if (str_contains($createContent, '<input type="date" name="event_date" id="f1_event_date"')) {
    echo "[PASS] faculty/proposal-create.php uses native <input type=\"date\" name=\"event_date\">\n";
} else {
    $errors[] = "faculty/proposal-create.php missing native <input type=\"date\" name=\"event_date\">";
}

// 2. Check faculty/proposal-edit.php has HTML5 date inputs and no flatpickr
$editContent = file_get_contents($baseDir . '/faculty/proposal-edit.php');
if (str_contains($editContent, 'flatpickr.min.css')) {
    $errors[] = "faculty/proposal-edit.php still includes flatpickr.min.css in <head>";
} else {
    echo "[PASS] faculty/proposal-edit.php does not load flatpickr.min.css\n";
}

if (str_contains($editContent, 'flatpickr.min.js') || str_contains($editContent, 'armes-date-format.js')) {
    $errors[] = "faculty/proposal-edit.php still includes flatpickr.min.js or armes-date-format.js";
} else {
    echo "[PASS] faculty/proposal-edit.php uses native HTML5 date input without custom JS pickers\n";
}

if (str_contains($editContent, '<input type="date" name="event_date" id="f1_event_date"')) {
    echo "[PASS] faculty/proposal-edit.php uses native <input type=\"date\" name=\"event_date\">\n";
} else {
    $errors[] = "faculty/proposal-edit.php missing native <input type=\"date\" name=\"event_date\">";
}

// 3. Check assets/css/main.css for native date picker styling & dark mode
$mainCss = file_get_contents($baseDir . '/assets/css/main.css');
if (str_contains($mainCss, 'input[type="date"]') && str_contains($mainCss, 'input[type="date"]::-webkit-calendar-picker-indicator')) {
    echo "[PASS] assets/css/main.css contains STI-ARMES brand and dark mode styling for input[type=\"date\"]\n";
} else {
    $errors[] = "assets/css/main.css missing input[type=\"date\"] styles";
}

echo "\n------------------------------------------------------\n";
if (empty($errors)) {
    echo "ALL CHECKS PASSED: Native HTML5 date inputs active across proposal forms!\n";
    exit(0);
} else {
    echo "FAILED with " . count($errors) . " error(s):\n";
    foreach ($errors as $e) {
        echo " - " . $e . "\n";
    }
    exit(1);
}
