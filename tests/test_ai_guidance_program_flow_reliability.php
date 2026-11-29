<?php
/**
 * tests/test_ai_guidance_program_flow_reliability.php
 * Automated verification test suite for AI Proposal Guidance Program Flow Reliability.
 */

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../services/GeminiProposalGuidanceService.php';

$pass = 0;
$fail = 0;

function assertCondition(string $desc, bool $condition): void {
    global $pass, $fail;
    if ($condition) {
        $pass++;
        echo "[PASS] $desc\n";
    } else {
        $fail++;
        echo "[FAIL] $desc\n";
    }
}

echo "=== 1. PHP Syntax Checks ===\n";
$files = [
    __DIR__ . '/../services/GeminiProposalGuidanceService.php',
    __DIR__ . '/../api/ai-proposal-guidance.php'
];
foreach ($files as $f) {
    exec("php -l \"$f\" 2>&1", $out, $ret);
    assertCondition("Syntax check: " . basename($f), $ret === 0);
}

echo "\n=== 2. Fallback Schedule with Normal & Empty Times ===\n";
$svc = new GeminiProposalGuidanceService('DUMMY_KEY');

// Normal times
$normal = $svc->getFallbackSectionSuggestions([
    'title' => 'Leadership Summit 2026',
    'start_time' => '08:00',
    'end_time' => '17:00'
], ['schedule']);

assertCondition("Normal times has schedule array", isset($normal['schedule']) && is_array($normal['schedule']));
assertCondition("Normal schedule has at least 4 items", count($normal['schedule'] ?? []) >= 4);

// Verify strictly chronological
$prevMin = -1;
$isChrono = true;
foreach ($normal['schedule'] as $item) {
    $min = parseTimeToMinutes($item['time']);
    if ($min === null || $min < $prevMin) {
        $isChrono = false;
        break;
    }
    $prevMin = $min;
}
assertCondition("Normal schedule is strictly chronological", $isChrono);

// Empty times
$emptyTimes = $svc->getFallbackSectionSuggestions([
    'title' => 'Leadership Summit 2026',
    'start_time' => '',
    'end_time' => ''
], ['schedule']);

assertCondition("Empty times has schedule array", isset($emptyTimes['schedule']) && is_array($emptyTimes['schedule']));
assertCondition("Empty times schedule has at least 4 items", count($emptyTimes['schedule'] ?? []) >= 4);

$prevMinEmpty = -1;
$isChronoEmpty = true;
$allHave12h = true;
foreach ($emptyTimes['schedule'] as $item) {
    $min = parseTimeToMinutes($item['time']);
    if ($min === null || $min < $prevMinEmpty) {
        $isChronoEmpty = false;
    }
    $prevMinEmpty = $min;

    if (!preg_match('/^(1[0-2]|0?[1-9]):[0-5][0-9]\s*(AM|PM)$/i', $item['time'])) {
        $allHave12h = false;
    }
}
assertCondition("Empty times schedule is strictly chronological without server time offset", $isChronoEmpty);
assertCondition("Empty times schedule uses standard 12-hour AM/PM format for all rows", $allHave12h);

echo "\n=== 3. normalizeScheduleSection() Robustness Unit Tests ===\n";
// Reflection to test private method normalizeScheduleSection
$refClass = new ReflectionClass(GeminiProposalGuidanceService::class);
$normMethod = $refClass->getMethod('normalizeScheduleSection');

$fbList = $normal['schedule'];

// Case A: Nested object {"program": [...]}
$nestedObj = [
    'program' => [
        ['time' => '09:00 AM', 'segment' => 'Registration', 'desc' => 'Ingress', 'pic' => 'Staff'],
        ['time' => '10:00 AM', 'segment' => 'Opening Ceremony', 'desc' => 'Welcome', 'pic' => 'Emcee'],
        ['time' => '11:00 AM', 'segment' => 'Workshop', 'desc' => 'Core session', 'pic' => 'Speaker']
    ]
];
$resNested = $normMethod->invoke($svc, $nestedObj, $fbList);
assertCondition("Nested object 'program' unwrapped to array", is_array($resNested) && count($resNested) === 3);
assertCondition("Nested segment preserved", $resNested[0]['segment'] === 'Registration');

// Case B: Field name synonyms
$synonyms = [
    ['time_slot' => '1:00 PM', 'activity' => 'Hackathon Kickoff', 'details' => 'Team briefing', 'person_in_charge' => 'Lead Mentor'],
    ['start_time' => '2:00 PM', 'title' => 'Coding Sprint', 'description' => 'Hands-on coding', 'speaker' => 'Facilitator']
];
$resSyn = $normMethod->invoke($svc, $synonyms, $fbList);
assertCondition("Synonyms normalized to segment, desc, pic, time", count($resSyn) === 2);
assertCondition("activity mapped to segment", $resSyn[0]['segment'] === 'Hackathon Kickoff');
assertCondition("details mapped to desc", $resSyn[0]['desc'] === 'Team briefing');
assertCondition("person_in_charge mapped to pic", $resSyn[0]['pic'] === 'Lead Mentor');
assertCondition("start_time mapped to time", $resSyn[1]['time'] === '2:00 PM');
assertCondition("title mapped to segment", $resSyn[1]['segment'] === 'Coding Sprint');

// Case C: Empty or broken structure falls back cleanly
$broken1 = "invalid string";
$resBroken1 = $normMethod->invoke($svc, $broken1, $fbList);
assertCondition("String input falls back to default schedule", count($resBroken1) === count($fbList));

$broken2 = [];
$resBroken2 = $normMethod->invoke($svc, $broken2, $fbList);
assertCondition("Empty array input falls back to default schedule", count($resBroken2) === count($fbList));

echo "\n=== 4. JavaScript ai-proposal-guidance.js Client Parity ===\n";
$jsContent = file_get_contents(__DIR__ . '/../assets/js/ai-proposal-guidance.js');
assertCondition("ai-proposal-guidance.js contains normalizeScheduleData", str_contains($jsContent, 'function normalizeScheduleData'));
assertCondition("ai-proposal-guidance.js checks schedule aliases in generateSections", str_contains($jsContent, 'data.suggestions.program'));
assertCondition("ai-proposal-guidance.js switches mode to create on apply", str_contains($jsContent, "handleInvitationModeChange('create')"));
assertCondition("ai-proposal-guidance.js renderPreviewView uses normalizeScheduleData", str_contains($jsContent, 'normalizeScheduleData(data)'));

echo "\n============================================\n";
echo "Results: $pass Passed, $fail Failed.\n";
echo "============================================\n";

if ($fail > 0) {
    exit(1);
}
