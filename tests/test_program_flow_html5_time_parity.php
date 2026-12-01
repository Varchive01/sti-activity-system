<?php
/**
 * Automated Verification: Program Flow HTML5 Time Input Parity
 * Verifies Program Flow rows (static, dynamic, AI-generated, and draft-restored)
 * use standard HTML5 <input type="time"> with 12-hour mobile display support
 * and clean backend HH:mm / 12-hour conversion.
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/includes/functions.php';

$passed = 0;
$failed = 0;

function assertPF(string $label, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : "") . "\n";
    }
}

echo "========================================================================\n";
echo "  PROGRAM FLOW HTML5 TIME INPUT PARITY VERIFICATION\n";
echo "========================================================================\n\n";

// 1. Syntax checks
echo "--- 1. PHP & JS Syntax Checks ---\n";
foreach (['faculty/proposal-create.php', 'faculty/proposal-edit.php', 'api/proposal-save.php', 'api/proposal-update.php'] as $f) {
    $out = []; $rc = 0;
    exec('php -l "' . $rootDir . '/' . $f . '" 2>&1', $out, $rc);
    assertPF("PHP syntax: {$f}", $rc === 0, implode(' ', $out));
}
foreach (['assets/js/ai-proposal-guidance.js', 'assets/js/offline-drafts.js', 'assets/js/standard-time-display.js'] as $jf) {
    $out = []; $rc = 0;
    exec('node --check "' . $rootDir . '/' . $jf . '" 2>&1', $out, $rc);
    assertPF("JS syntax: {$jf}", $rc === 0, implode(' ', $out));
}

// 2. Markup & Dynamic Template Checks
echo "\n--- 2. Form & Dynamic Row Markup ---\n";
$createSrc = file_get_contents($rootDir . '/faculty/proposal-create.php');
$editSrc   = file_get_contents($rootDir . '/faculty/proposal-edit.php');
$aiSrc     = file_get_contents($rootDir . '/assets/js/ai-proposal-guidance.js');

assertPF('proposal-create.php has no <select name="prog_time[]">', !str_contains($createSrc, '<select name="prog_time[]"'));
assertPF('proposal-create.php uses <input type="time" name="prog_time[]">', str_contains($createSrc, '<input type="time" name="prog_time[]" class="form-control prog-field">'));
assertPF('proposal-edit.php has no <select name="prog_time[]">', !str_contains($editSrc, '<select name="prog_time[]"'));
assertPF('proposal-edit.php uses <input type="time" name="prog_time[]" ...> with pre-fill', str_contains($editSrc, '<input type="time" name="prog_time[]" class="form-control prog-field" value="<?= htmlspecialchars($progTimeVal) ?>"'));
assertPF('ai-proposal-guidance.js has no <select name="prog_time[]">', !str_contains($aiSrc, '<select name="prog_time[]"'));
assertPF('ai-proposal-guidance.js uses <input type="time" name="prog_time[]">', str_contains($aiSrc, '<input type="time" name="prog_time[]" class="form-control prog-field"'));

// 3. Pre-fill & Draft Restoration Checks
echo "\n--- 3. Pre-fill & Draft Restoration ---\n";
$draftSrc = file_get_contents($rootDir . '/assets/js/offline-drafts.js');
$stdSrc   = file_get_contents($rootDir . '/assets/js/standard-time-display.js');
$cssSrc   = file_get_contents($rootDir . '/assets/css/main.css');

assertPF('offline-drafts.js normalizes array time inputs (prog_time[])', str_contains($draftSrc, "arrayInputs[idx].type === 'time'") && str_contains($draftSrc, 'normalizeTimeForInput'));
assertPF('standard-time-display.js observes #program-body for dynamic rows', str_contains($stdSrc, "getElementById('program-body')") && str_contains($stdSrc, 'MutationObserver'));
assertPF('main.css styles .dynamic-table input[type="time"].prog-field', str_contains($cssSrc, '.dynamic-table input[type="time"].prog-field'));

// 4. PHP Pre-fill & Backend Roundtrip Simulation
echo "\n--- 4. Pre-fill & Backend Roundtrip Simulation ---\n";
$cases = [
    '08:00'    => ['prefill' => '08:00', 'db' => '08:00:00', 'display' => '8:00 AM'],
    '13:30'    => ['prefill' => '13:30', 'db' => '13:30:00', 'display' => '1:30 PM'],
    '1:30 PM'  => ['prefill' => '13:30', 'db' => '13:30:00', 'display' => '1:30 PM'],
    '12:00 AM' => ['prefill' => '00:00', 'db' => '00:00:00', 'display' => '12:00 AM'],
    '12:00 PM' => ['prefill' => '12:00', 'db' => '12:00:00', 'display' => '12:00 PM'],
];
foreach ($cases as $raw => $exp) {
    $t24 = to24HourTime($raw) ?? '';
    $prefill = $t24 !== '' ? substr($t24, 0, 5) : '';
    $disp = formatStandardTime($t24);
    assertPF("'{$raw}' -> prefill='{$prefill}' db='{$t24}' display='{$disp}'", $prefill === $exp['prefill'] && $t24 === $exp['db'] && $disp === $exp['display']);
}

echo "\n========================================================================\n";
echo "  FINAL RESULT: {$passed} Passed, {$failed} Failed\n";
echo "========================================================================\n";
exit($failed > 0 ? 1 : 0);
