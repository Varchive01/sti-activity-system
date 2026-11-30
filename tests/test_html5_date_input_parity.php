<?php
/**
 * Automated Verification: HTML5 Date Input Parity Test
 * Verifies Activity Date, End Date, and Target Deadline fields use standard HTML5 <input type="date">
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
echo "  HTML5 DATE INPUT PARITY & BACKEND COMPATIBILITY VERIFICATION\n";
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

// 2. proposal-create.php Date Inputs & Scripts
echo "\n--- 2. proposal-create.php HTML5 Date Inputs ---\n";
$createSrc = file_get_contents($rootDir . '/faculty/proposal-create.php');
assertCondition("proposal-create.php has <input type=\"date\" name=\"event_date\" id=\"f1_event_date\">",
    str_contains($createSrc, '<input type="date" name="event_date" id="f1_event_date" class="form-control" min="<?= $tomorrowManila ?>">')
);
assertCondition("proposal-create.php has <input type=\"date\" name=\"end_date\" id=\"f1_end_date\">",
    str_contains($createSrc, '<input type="date" name="end_date" id="f1_end_date" class="form-control" min="<?= $tomorrowManila ?>">')
);
assertCondition("proposal-create.php has <input type=\"date\" name=\"ft_due_date[]\" ... title=\"Target Deadline\">",
    str_contains($createSrc, '<input type="date" name="ft_due_date[]" class="form-control ft-date-field" title="Target Deadline">')
);
assertCondition("proposal-create.php has removed flatpickr.min.css",
    !str_contains($createSrc, 'flatpickr.min.css')
);
assertCondition("proposal-create.php has removed flatpickr.min.js",
    !str_contains($createSrc, 'flatpickr.min.js')
);
assertCondition("proposal-create.php has removed armes-date-format.js",
    !str_contains($createSrc, 'armes-date-format.js')
);

// 3. proposal-edit.php Date Inputs & Pre-fill Logic
echo "\n--- 3. proposal-edit.php HTML5 Date Inputs & Pre-fill ---\n";
$editSrc = file_get_contents($rootDir . '/faculty/proposal-edit.php');
assertCondition("proposal-edit.php has <input type=\"date\" name=\"event_date\" id=\"f1_event_date\">",
    str_contains($editSrc, '<input type="date" name="event_date" id="f1_event_date" class="form-control" required value="<?= htmlspecialchars($formattedEventDate) ?>"')
);
assertCondition("proposal-edit.php has <input type=\"date\" name=\"end_date\" id=\"f1_end_date\">",
    str_contains($editSrc, '<input type="date" name="end_date" id="f1_end_date" class="form-control" required value="<?= htmlspecialchars($formattedEndDate) ?>"')
);
assertCondition("proposal-edit.php has <input type=\"date\" name=\"ft_due_date[]\" ... title=\"Target Deadline\">",
    str_contains($editSrc, 'name="ft_due_date[]" class="form-control ft-date-field"') &&
    str_contains($editSrc, 'title="Target Deadline"')
);
assertCondition("proposal-edit.php formats pre-fill date values with date('Y-m-d', strtotime(...))",
    str_contains($editSrc, "\$formattedEventDate = !empty(\$activity['event_date']) ? date('Y-m-d', strtotime(\$activity['event_date'])) : '';") &&
    str_contains($editSrc, "\$formattedEndDate   = !empty(\$activity['end_date']) ? date('Y-m-d', strtotime(\$activity['end_date'])) : (!empty(\$formattedEventDate) ? \$formattedEventDate : '');")
);
assertCondition("proposal-edit.php has removed flatpickr.min.css",
    !str_contains($editSrc, 'flatpickr.min.css')
);
assertCondition("proposal-edit.php has removed flatpickr.min.js",
    !str_contains($editSrc, 'flatpickr.min.js')
);
assertCondition("proposal-edit.php has removed armes-date-format.js",
    !str_contains($editSrc, 'armes-date-format.js')
);

// 4. Pre-fill Date Formatting Simulation (Y-m-d)
echo "\n--- 4. Pre-fill Date Formatting Simulation ---\n";
$testDates = [
    '2026-12-15'          => '2026-12-15',
    '2026-12-15 08:30:00' => '2026-12-15',
    '2027-01-01'          => '2027-01-01',
    'December 15, 2026'   => '2026-12-15',
    ''                    => '',
];

foreach ($testDates as $input => $expected) {
    $result = !empty($input) ? date('Y-m-d', strtotime($input)) : '';
    assertCondition("Pre-fill format for '{$input}' === '{$expected}'", $result === $expected);
}

// 5. Offline Drafts Restoration Checks
echo "\n--- 5. offline-drafts.js Date Normalization Checks ---\n";
$offlineDraftsSrc = file_get_contents($rootDir . '/assets/js/offline-drafts.js');
assertCondition("offline-drafts.js handles input.type === 'date'",
    str_contains($offlineDraftsSrc, "input.type === 'date'")
);
assertCondition("offline-drafts.js normalizes slash format mm/dd/yy into YYYY-MM-DD",
    str_contains($offlineDraftsSrc, "match(/^(\\d{1,2})\\/(\\d{1,2})\\/(\\d{2,4})$/)")
);
assertCondition("offline-drafts.js handles array date inputs (e.g. ft_due_date[])",
    str_contains($offlineDraftsSrc, "arrayInputs[idx].type === 'date'")
);

// 6. CSS Styling Checks
echo "\n--- 6. CSS Styling Checks ---\n";
$cssSrc = file_get_contents($rootDir . '/assets/css/main.css');
assertCondition("main.css styles input[type=\"date\"]",
    str_contains($cssSrc, 'input[type="date"]')
);
assertCondition("main.css styles input[type=\"date\"]::-webkit-calendar-picker-indicator",
    str_contains($cssSrc, 'input[type="date"]::-webkit-calendar-picker-indicator')
);
assertCondition("main.css supports dark theme calendar picker indicator for date inputs",
    str_contains($cssSrc, '[data-theme="dark"] input[type="date"]::-webkit-calendar-picker-indicator')
);

// 7. ScheduleConflictUI Date Listener Integration
echo "\n--- 7. ScheduleConflictUI Integration ---\n";
$scuSrc = file_get_contents($rootDir . '/assets/js/schedule-conflict-ui.js');
assertCondition("schedule-conflict-ui.js listens to native date input/change events",
    str_contains($scuSrc, "dateEl.addEventListener('change', () => handleDateInput(true));") &&
    str_contains($scuSrc, "dateEl.addEventListener('input', () => handleDateInput(false));")
);

echo "\n========================================================================\n";
echo "  FINAL RESULT: {$passed} Passed, {$failed} Failed\n";
echo "========================================================================\n";

if ($failed > 0) {
    exit(1);
}
exit(0);
