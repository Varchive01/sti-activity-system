<?php
/**
 * Automated Verification: HTML5 Time Input Parity Test
 * Verifies Start Time and End Time fields use standard HTML5 <input type="time">
 * in both Create and Edit Activity Proposal forms across all roles.
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/includes/functions.php';

$passed = 0;
$failed = 0;

function assertCondition(string $description, bool $condition, string $detail = ''): void {
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  [PASS] {$description}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$description}" . ($detail ? " - {$detail}" : "") . "\n";
    }
}

echo "========================================================================\n";
echo "  HTML5 TIME INPUT PARITY & BACKEND COMPATIBILITY VERIFICATION\n";
echo "========================================================================\n\n";

// 1. PHP Syntax Checks
echo "--- 1. PHP Syntax Checks ---\n";
$targetFiles = [
    'faculty/proposal-create.php',
    'faculty/proposal-edit.php',
    'api/proposal-save.php',
    'api/proposal-update.php',
    'includes/functions.php'
];

foreach ($targetFiles as $file) {
    $fullPath = $rootDir . '/' . $file;
    $output = [];
    $returnVar = 0;
    exec("php -l \"{$fullPath}\" 2>&1", $output, $returnVar);
    assertCondition("Syntax check: {$file}", $returnVar === 0, implode(' ', $output));
}

// 2. proposal-create.php Form Elements
echo "\n--- 2. proposal-create.php Markup Checks ---\n";
$createSrc = file_get_contents($rootDir . '/faculty/proposal-create.php');
assertCondition("proposal-create.php has <input type=\"time\" name=\"start_time\">",
    str_contains($createSrc, '<input type="time" name="start_time" id="f1_start_time" class="form-control" required>')
);
assertCondition("proposal-create.php has <input type=\"time\" name=\"end_time\">",
    str_contains($createSrc, '<input type="time" name="end_time" id="f1_end_time" class="form-control" required>')
);
assertCondition("proposal-create.php has error spans for start_time and end_time",
    str_contains($createSrc, 'id="e_start_time"') &&
    str_contains($createSrc, 'id="e_end_time"') &&
    str_contains($createSrc, 'id="e_end_time_order"')
);
assertCondition("proposal-create.php no longer uses <select name=\"start_time\">",
    !str_contains($createSrc, '<select name="start_time"')
);
assertCondition("proposal-create.php no longer uses <select name=\"end_time\">",
    !str_contains($createSrc, '<select name="end_time"')
);

// 3. proposal-edit.php Form Elements and Pre-fill Logic
echo "\n--- 3. proposal-edit.php Markup & Pre-fill Checks ---\n";
$editSrc = file_get_contents($rootDir . '/faculty/proposal-edit.php');
assertCondition("proposal-edit.php has <input type=\"time\" name=\"start_time\">",
    str_contains($editSrc, '<input type="time" name="start_time" id="f1_start_time" class="form-control" required value="<?= htmlspecialchars($editStartTimeVal) ?>" <?= $s1Attr ?>>')
);
assertCondition("proposal-edit.php has <input type=\"time\" name=\"end_time\">",
    str_contains($editSrc, '<input type="time" name="end_time" id="f1_end_time" class="form-control" required value="<?= htmlspecialchars($editEndTimeVal) ?>" <?= $s1Attr ?>>')
);
assertCondition("proposal-edit.php formats pre-fill values with date('H:i', strtotime(...))",
    str_contains($editSrc, "\$editStartTimeVal = !empty(\$activity['start_time']) ? date('H:i', strtotime(\$activity['start_time'])) : '';") &&
    str_contains($editSrc, "\$editEndTimeVal   = !empty(\$activity['end_time'])   ? date('H:i', strtotime(\$activity['end_time'])) : '';")
);
assertCondition("proposal-edit.php no longer uses <select name=\"start_time\">",
    !str_contains($editSrc, '<select name="start_time"')
);
assertCondition("proposal-edit.php no longer uses <select name=\"end_time\">",
    !str_contains($editSrc, '<select name="end_time"')
);

// 4. Time Formatting Simulation for Pre-fill (H:i)
echo "\n--- 4. Pre-fill Time Formatting Simulation ---\n";
$testTimes = [
    '08:00:00' => '08:00',
    '14:30:00' => '14:30',
    '09:15:00' => '09:15',
    '23:45:00' => '23:45',
    '00:00:00' => '00:00',
    '12:00:00' => '12:00',
    ''         => '',
];

foreach ($testTimes as $input => $expected) {
    $result = !empty($input) ? date('H:i', strtotime($input)) : '';
    assertCondition("Pre-fill format for " . var_export($input, true) . " === '{$expected}'", $result === $expected);
}

// 5. Backend Time Range Validation (validateScheduleTimeRange)
echo "\n--- 5. Backend Time Range Validation (validateScheduleTimeRange) ---\n";
// Normal valid range
$check1 = validateScheduleTimeRange('08:00', '17:00', true);
assertCondition("08:00 -> 17:00 is valid", $check1['valid'] === true);

// Same time should be rejected
$check2 = validateScheduleTimeRange('08:00', '08:00', true);
assertCondition("08:00 -> 08:00 rejected as invalid_order", $check2['valid'] === false && $check2['code'] === 'invalid_order');

// Inverted time should be rejected
$check3 = validateScheduleTimeRange('17:00', '08:00', true);
assertCondition("17:00 -> 08:00 rejected as invalid_order", $check3['valid'] === false && $check3['code'] === 'invalid_order');

// Empty times required
$check4 = validateScheduleTimeRange('', '', true);
assertCondition("Empty times rejected when required", $check4['valid'] === false && $check4['code'] === 'missing_time');

// Empty times allowed in draft
$check5 = validateScheduleTimeRange('', '', false);
assertCondition("Empty times accepted for draft saving", $check5['valid'] === true);

// 6. MySQL TIME Storage Conversion (to24HourTime)
echo "\n--- 6. MySQL TIME Storage Conversion (to24HourTime) ---\n";
assertCondition("to24HourTime('08:00') === '08:00:00'", to24HourTime('08:00') === '08:00:00');
assertCondition("to24HourTime('14:30') === '14:30:00'", to24HourTime('14:30') === '14:30:00');
assertCondition("to24HourTime('00:00') === '00:00:00'", to24HourTime('00:00') === '00:00:00');
assertCondition("to24HourTime('23:59') === '23:59:00'", to24HourTime('23:59') === '23:59:00');
assertCondition("to24HourTime('') === null", to24HourTime('') === null);

// 7. offline-drafts.js Time Restoration Checks
echo "\n--- 7. offline-drafts.js Draft Restoration Checks ---\n";
$offlineDraftsSrc = file_get_contents($rootDir . '/assets/js/offline-drafts.js');
assertCondition("offline-drafts.js handles input.type === 'time'",
    str_contains($offlineDraftsSrc, "input.type === 'time'")
);
assertCondition("offline-drafts.js normalizes 12h/24h strings into HH:mm",
    str_contains($offlineDraftsSrc, "match(/^(\\d{1,2}):(\\d{2})(?::\\d{2})?\\s*([ap]m)$/i)") &&
    str_contains($offlineDraftsSrc, "match(/^(\\d{1,2}):(\\d{2})(?::\\d{2})?$/)")
);

// 8. CSS Styling Checks
echo "\n--- 8. CSS Styling Checks ---\n";
$cssSrc = file_get_contents($rootDir . '/assets/css/main.css');
assertCondition("main.css styles input[type=\"time\"]",
    str_contains($cssSrc, 'input[type="time"]')
);
assertCondition("main.css styles -webkit-calendar-picker-indicator",
    str_contains($cssSrc, 'input[type="time"]::-webkit-calendar-picker-indicator')
);
assertCondition("main.css supports dark theme calendar picker indicator",
    str_contains($cssSrc, '[data-theme="dark"] input[type="time"]::-webkit-calendar-picker-indicator')
);

// 9. ScheduleConflictUI Integration
echo "\n--- 9. ScheduleConflictUI Integration Checks ---\n";
$scuSrc = file_get_contents($rootDir . '/assets/js/schedule-conflict-ui.js');
assertCondition("schedule-conflict-ui.js normalizes suggested slot start_time for input",
    str_contains($scuSrc, "selectedAlternative.start_time || '').trim()")
);
assertCondition("schedule-conflict-ui.js normalizes suggested slot end_time for input",
    str_contains($scuSrc, "selectedAlternative.end_time || '').trim()")
);

echo "\n========================================================================\n";
echo "  FINAL RESULT: {$passed} Passed, {$failed} Failed\n";
echo "========================================================================\n";

if ($failed > 0) {
    exit(1);
}
exit(0);
