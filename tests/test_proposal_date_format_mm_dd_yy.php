<?php
// Verification Test: Date Format (mm/dd/yy) on New Proposal and Edit Proposal Pages

$baseDir = dirname(__DIR__);

echo "======================================================\n";
echo "Testing Proposal Pages Date Format (mm/dd/yy) Parity  \n";
echo "======================================================\n\n";

$errors = [];

// 1. Check local assets exist
$jsFile = $baseDir . '/assets/js/flatpickr.min.js';
$cssFile = $baseDir . '/assets/css/flatpickr.min.css';
$formatJsFile = $baseDir . '/assets/js/armes-date-format.js';

if (!file_exists($jsFile) || filesize($jsFile) < 1000) {
    $errors[] = "Missing or invalid assets/js/flatpickr.min.js";
} else {
    echo "[PASS] assets/js/flatpickr.min.js exists and is valid (" . filesize($jsFile) . " bytes)\n";
}

if (!file_exists($cssFile) || filesize($cssFile) < 1000) {
    $errors[] = "Missing or invalid assets/css/flatpickr.min.css";
} else {
    echo "[PASS] assets/css/flatpickr.min.css exists and is valid (" . filesize($cssFile) . " bytes)\n";
}

if (!file_exists($formatJsFile)) {
    $errors[] = "Missing assets/js/armes-date-format.js";
} else {
    echo "[PASS] assets/js/armes-date-format.js exists\n";
}

// 2. Check format logic in armes-date-format.js
$formatCode = file_get_contents($formatJsFile);
if (!str_contains($formatCode, "altFormat: 'm/d/y'")) {
    $errors[] = "armes-date-format.js does not specify altFormat: 'm/d/y' (mm/dd/yy)";
} else {
    echo "[PASS] armes-date-format.js specifies altFormat: 'm/d/y' (mm/dd/yy)\n";
}

if (!str_contains($formatCode, "disableMobile: true")) {
    $errors[] = "armes-date-format.js does not set disableMobile: true to guarantee mm/dd/yy on mobile";
} else {
    echo "[PASS] armes-date-format.js sets disableMobile: true for consistent mobile mm/dd/yy display\n";
}

if (!str_contains($formatCode, "dateFormat: 'Y-m-d'")) {
    $errors[] = "armes-date-format.js does not preserve ISO Y-m-d format for backend MySQL";
} else {
    echo "[PASS] armes-date-format.js preserves ISO Y-m-d format for backend MySQL submission\n";
}

// 3. Check faculty/proposal-create.php
$createContent = file_get_contents($baseDir . '/faculty/proposal-create.php');
if (!str_contains($createContent, 'flatpickr.min.css')) {
    $errors[] = "faculty/proposal-create.php missing flatpickr.min.css in <head>";
} else {
    echo "[PASS] faculty/proposal-create.php includes flatpickr.min.css\n";
}

if (!str_contains($createContent, 'flatpickr.min.js') || !str_contains($createContent, 'armes-date-format.js')) {
    $errors[] = "faculty/proposal-create.php missing flatpickr.min.js or armes-date-format.js scripts";
} else {
    echo "[PASS] faculty/proposal-create.php includes flatpickr.min.js and armes-date-format.js\n";
}

// 4. Check faculty/proposal-edit.php
$editContent = file_get_contents($baseDir . '/faculty/proposal-edit.php');
if (!str_contains($editContent, 'flatpickr.min.css')) {
    $errors[] = "faculty/proposal-edit.php missing flatpickr.min.css in <head>";
} else {
    echo "[PASS] faculty/proposal-edit.php includes flatpickr.min.css\n";
}

if (!str_contains($editContent, 'flatpickr.min.js') || !str_contains($editContent, 'armes-date-format.js')) {
    $errors[] = "faculty/proposal-edit.php missing flatpickr.min.js or armes-date-format.js scripts";
} else {
    echo "[PASS] faculty/proposal-edit.php includes flatpickr.min.js and armes-date-format.js\n";
}

// 5. Check assets/css/main.css for flatpickr styling & dark mode
$mainCss = file_get_contents($baseDir . '/assets/css/main.css');
if (!str_contains($mainCss, '.flatpickr-calendar') || !str_contains($mainCss, '[data-theme="dark"] .flatpickr-calendar')) {
    $errors[] = "assets/css/main.css missing flatpickr theme or dark mode styles";
} else {
    echo "[PASS] assets/css/main.css contains STI-ARMES brand and dark mode styling for flatpickr\n";
}

// 6. Execute date formatting verification in node
$nodeScript = "const fp = require('./assets/js/flatpickr.min.js'); " .
              "const d1 = new Date(2026, 10, 30); " . // Nov 30, 2026
              "const f1 = fp.formatDate(d1, 'm/d/y'); " .
              "const d2 = new Date(2027, 2, 5); " .  // Mar 5, 2027
              "const f2 = fp.formatDate(d2, 'm/d/y'); " .
              "if (f1 !== '11/30/26' || f2 !== '03/05/27') { process.exit(1); } else { console.log('Formatted: ' + f1 + ', ' + f2); }";

$nodeOutput = shell_exec("node -e \"" . addslashes($nodeScript) . "\" 2>&1");
if (strpos($nodeOutput, '11/30/26') !== false && strpos($nodeOutput, '03/05/27') !== false) {
    echo "[PASS] Flatpickr 'm/d/y' accurately outputs 2-digit mm/dd/yy (11/30/26 and 03/05/27)\n";
} else {
    $errors[] = "Node verification of date format failed: " . $nodeOutput;
}

echo "\n------------------------------------------------------\n";
if (empty($errors)) {
    echo "ALL 12 DATE FORMAT (mm/dd/yy) CHECKS PASSED!\n";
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
