<?php
/**
 * Test Suite: STI College Marikina Floor Plan Default Templates & Preset Selector
 */

echo "=== STARTING FLOOR PLAN TEMPLATE PRESETS VERIFICATION ===\n\n";

$testsPassed = 0;
$testsTotal = 0;

function assertTest(bool $condition, string $testName) {
    global $testsPassed, $testsTotal;
    $testsTotal++;
    if ($condition) {
        $testsPassed++;
        echo "  [PASS] {$testName}\n";
    } else {
        echo "  [FAIL] {$testName}\n";
    }
}

// -------------------------------------------------------------
// Test 1: UI Markup Verification in includes/floorplan-ui.php
// -------------------------------------------------------------
echo "[Section 1: UI Markup & Dropdown Structure Verification]\n";

$uiSource = file_get_contents(__DIR__ . '/../includes/floorplan-ui.php');

assertTest(strpos($uiSource, 'id="fpTemplateSelect"') !== false, "fpTemplateSelect dropdown defined in includes/floorplan-ui.php");
assertTest(strpos($uiSource, 'id="fpLoadTemplateBtn"') !== false, "fpLoadTemplateBtn action button defined in includes/floorplan-ui.php");
assertTest(strpos($uiSource, 'value="classroom"') !== false, "Classroom option defined in template selector");
assertTest(strpos($uiSource, 'value="computer_lab"') !== false, "Computer Laboratory option defined in template selector");
assertTest(strpos($uiSource, 'value="avr"') !== false, "AVR / Function Room option defined in template selector");
assertTest(strpos($uiSource, 'value="lobby_court"') !== false, "Open Lobby / Court option defined in template selector");

// -------------------------------------------------------------
// Test 2: CSS Styles & Responsive Rules in assets/css/floorplan.css
// -------------------------------------------------------------
echo "\n[Section 2: CSS Styling & Responsive Layout Verification]\n";

$cssSource = file_get_contents(__DIR__ . '/../assets/css/floorplan.css');

assertTest(strpos($cssSource, '.fp-template-selector-wrap') !== false, ".fp-template-selector-wrap defined in assets/css/floorplan.css");
assertTest(strpos($cssSource, '.fp-template-select') !== false, ".fp-template-select defined in assets/css/floorplan.css");
assertTest(strpos($cssSource, '[data-theme="dark"] .fp-template-select') !== false, "Dark mode support defined for template selector");
assertTest(strpos($cssSource, '@media (max-width: 900px)') !== false, "Mobile media query handles responsive toolbar layout");

// -------------------------------------------------------------
// Test 3: JavaScript Engine & Template Definitions Verification
// -------------------------------------------------------------
echo "\n[Section 3: JS Engine & STI Marikina Template Objects Verification]\n";

$jsSource = file_get_contents(__DIR__ . '/../assets/js/floorplan.js');

assertTest(strpos($jsSource, 'STI_MARIKINA_TEMPLATES') !== false, "STI_MARIKINA_TEMPLATES dictionary defined in assets/js/floorplan.js");
assertTest(strpos($jsSource, 'loadStiTemplate') !== false, "loadStiTemplate function defined in assets/js/floorplan.js");
assertTest(strpos($jsSource, 'window.fpLoadTemplate') !== false, "window.fpLoadTemplate exposed globally");
assertTest(strpos($jsSource, 'window.STI_MARIKINA_TEMPLATES') !== false, "window.STI_MARIKINA_TEMPLATES exposed globally");

// Run Node-based template structure validator
$nodeOutput = shell_exec("node tests/validate_templates.js");
$validation = json_decode($nodeOutput, true);

assertTest(is_array($validation) && !empty($validation['keys']), "Node script successfully parsed STI_MARIKINA_TEMPLATES");
assertTest(in_array('classroom', $validation['keys'] ?? []), "Classroom template parsed");
assertTest(in_array('computer_lab', $validation['keys'] ?? []), "Computer lab template parsed");
assertTest(in_array('avr', $validation['keys'] ?? []), "AVR template parsed");
assertTest(in_array('lobby_court', $validation['keys'] ?? []), "Open lobby/court template parsed");

foreach (['classroom', 'computer_lab', 'avr', 'lobby_court'] as $tKey) {
    assertTest(!empty($validation['counts'][$tKey]) && $validation['counts'][$tKey] >= 10, "Template '{$tKey}' contains comprehensive items count ({$validation['counts'][$tKey]} items)");
    assertTest(!empty($validation['hasFurniture'][$tKey]), "Template '{$tKey}' contains standard room furniture and fixtures");
    assertTest(!empty($validation['hasExit'][$tKey]), "Template '{$tKey}' contains entry and exit markers");
    assertTest(!empty($validation['inBounds'][$tKey]), "Template '{$tKey}' all item coordinates fit within 720x480 canvas bounds");
}

echo "\n=== FLOOR PLAN TEMPLATES RESULTS: {$testsPassed} / {$testsTotal} TESTS PASSED ===\n";

if ($testsPassed === $testsTotal) {
    echo "SUCCESS: All STI College Marikina floor plan templates and UI controls verified!\n";
    exit(0);
} else {
    echo "FAILURE: One or more floor plan template tests failed.\n";
    exit(1);
}
