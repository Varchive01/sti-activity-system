<?php
/**
 * Verification: Standard (12-hour) time display on mobile for proposal forms.
 * Native time inputs follow the phone's 24-hour setting; the overlay helper
 * must force a 12-hour label on mobile without changing submitted values.
 */
$root = dirname(__DIR__);
$passed = 0; $failed = 0;
function check(string $d, bool $c): void { global $passed, $failed; if ($c) { $passed++; echo "  [PASS] $d\n"; } else { $failed++; echo "  [FAIL] $d\n"; } }

echo "=== Mobile Standard Time Display Verification ===\n\n";

$js = file_get_contents("$root/assets/js/standard-time-display.js");
check('Helper script exists', $js !== false && strlen($js) > 500);
check('Helper only activates on mobile (max-width: 768px)', str_contains($js, "'(max-width: 768px)'"));
check('Helper converts to 12-hour with AM/PM', str_contains($js, "h >= 12 ? 'PM' : 'AM'"));
check('Helper syncs label when scripts set .value directly', str_contains($js, "Object.defineProperty(input, 'value'"));
check('Helper keeps native input for picker and submission', !str_contains($js, "type = 'text'") && !str_contains($js, "removeAttribute('name')"));

$css = file_get_contents("$root/assets/css/main.css");
check('CSS hides device-formatted digits when active', str_contains($css, 'input[type="time"].std-time-active::-webkit-datetime-edit'));
check('CSS overlay label does not block taps', str_contains($css, 'input[type="time"].std-time-active + .std-time-label') && str_contains($css, 'pointer-events: none;'));
check('CSS label hidden by default (desktop unaffected)', (bool)preg_match('/\.std-time-label\s*\{\s*display:\s*none;/', $css));

foreach (['faculty/proposal-create.php', 'faculty/proposal-edit.php'] as $f) {
    $src = file_get_contents("$root/$f");
    check("$f loads standard-time-display.js", str_contains($src, 'assets/js/standard-time-display.js'));
    check("$f still submits start_time via native time input", str_contains($src, '<input type="time" name="start_time" id="f1_start_time"'));
    check("$f still submits end_time via native time input", str_contains($src, '<input type="time" name="end_time" id="f1_end_time"'));
}

// Mirror of the JS conversion, to confirm expected labels
function to12(string $v): string { if (!preg_match('/^(\d{1,2}):(\d{2})/', $v, $m)) return ''; $h = (int)$m[1]; return (($h % 12) ?: 12) . ':' . $m[2] . ' ' . ($h >= 12 ? 'PM' : 'AM'); }
foreach (['09:46' => '9:46 AM', '17:30' => '5:30 PM', '00:15' => '12:15 AM', '12:00' => '12:00 PM', '23:59' => '11:59 PM'] as $in => $exp) {
    check("$in displays as $exp", to12($in) === $exp);
}

echo "\nResults: $passed Passed, $failed Failed\n";
exit($failed ? 1 : 0);
