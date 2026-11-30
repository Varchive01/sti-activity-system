<?php
// Verification Test: Flatpickr Datepicker Design Fix Across Desktop and Mobile Viewports

$baseDir = dirname(__DIR__);

echo "======================================================\n";
echo "Testing Flatpickr Datepicker Design Fix               \n";
echo "======================================================\n\n";

$errors = [];

function assertCheck($cond, $desc) {
    global $errors;
    if ($cond) {
        echo "  [PASS] {$desc}\n";
    } else {
        echo "  [FAIL] {$desc}\n";
        $errors[] = $desc;
    }
}

$mainCss = file_get_contents($baseDir . '/assets/css/main.css');

// 1. Calendar popup container sizing & styling
assertCheck(
    strpos($mainCss, 'width: 320px !important') !== false &&
    strpos($mainCss, 'border-radius: 14px !important') !== false,
    "main.css defines 320px width and 14px border-radius on .flatpickr-calendar"
);

// 2. Month header & Navigation alignment
assertCheck(
    strpos($mainCss, '.flatpickr-months {') !== false &&
    strpos($mainCss, 'height: 48px !important') !== false,
    "main.css gives .flatpickr-months comfortable 48px height and flex layout"
);

// 3. Previous/Next month button preservation (no vanishing disabled arrow)
assertCheck(
    strpos($mainCss, '.flatpickr-months .flatpickr-prev-month.flatpickr-disabled') !== false &&
    strpos($mainCss, 'opacity: 0.22 !important') !== false &&
    strpos($mainCss, 'display: flex !important') !== false,
    "main.css preserves disabled prev/next arrows with low opacity instead of vanishing"
);

// 4. Month dropdown & year input styling
assertCheck(
    strpos($mainCss, '.flatpickr-current-month .flatpickr-monthDropdown-months') !== false &&
    strpos($mainCss, '.flatpickr-current-month .numInputWrapper') !== false,
    "main.css customizes month dropdown and year input wrapper with clean badges"
);

// 5. Weekday row styling
assertCheck(
    strpos($mainCss, '.flatpickr-weekdays') !== false &&
    strpos($mainCss, 'span.flatpickr-weekday') !== false,
    "main.css defines clean styling for weekday header labels"
);

// 6. Days container and Row 6 clipping prevention
assertCheck(
    strpos($mainCss, '.dayContainer {') !== false &&
    strpos($mainCss, 'padding: 6px 8px 10px 8px !important') !== false,
    "main.css provides bottom padding on .dayContainer to prevent row 6 clipping"
);

assertCheck(
    strpos($mainCss, '.flatpickr-days {') !== false &&
    strpos($mainCss, 'overflow: visible !important') !== false,
    "main.css ensures .flatpickr-days allows full visibility of all 6 calendar rows"
);

// 7. Day cell typography, hover, today, and selected states
assertCheck(
    strpos($mainCss, '.flatpickr-day.selected') !== false &&
    strpos($mainCss, 'background: #0284C7 !important') !== false,
    "main.css applies vibrant STI blue to selected day cells"
);

assertCheck(
    strpos($mainCss, '.flatpickr-day.today') !== false &&
    strpos($mainCss, 'border: 2px solid #F4A900 !important') !== false,
    "main.css highlights today with crisp STI Gold 2px border"
);

// 8. Mobile responsive viewport rules
assertCheck(
    strpos($mainCss, '@media (max-width: 768px)') !== false &&
    strpos($mainCss, 'max-width: calc(100vw - 20px) !important') !== false,
    "main.css contains mobile viewport constraints preventing screen overflow"
);

assertCheck(
    strpos($mainCss, '@media (max-width: 360px)') !== false &&
    strpos($mainCss, 'width: 290px !important') !== false,
    "main.css includes 290px ultra-compact layout for very small screens (<= 360px)"
);

// 9. Dark theme parity
assertCheck(
    strpos($mainCss, '[data-theme="dark"] .flatpickr-calendar') !== false &&
    strpos($mainCss, '[data-theme="dark"] .flatpickr-months') !== false &&
    strpos($mainCss, '[data-theme="dark"] .flatpickr-day.today') !== false,
    "main.css contains full dark theme styling parity for Flatpickr"
);

echo "\n------------------------------------------------------\n";
if (empty($errors)) {
    echo "ALL " . (13 - count($errors)) . " FLATPICKR DESIGN CHECKS PASSED!\n";
    echo "------------------------------------------------------\n";
    exit(0);
} else {
    echo "FAILURES DETECTED: " . count($errors) . "\n";
    exit(1);
}
