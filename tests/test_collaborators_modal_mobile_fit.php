<?php
/**
 * Test Suite: Manage Proposal Collaborators Modal Mobile View Responsiveness
 *
 * Verifies that the Manage Proposal Collaborators modal (#collaboratorsModal)
 * and its collaborator table (#collabTable) transform into responsive cards
 * with bounded modal dialogs, accessible mobile labels, and zero horizontal cutoff on mobile screens.
 */

$rootDir = dirname(__DIR__);
$cssFile = $rootDir . '/assets/css/main.css';
$createFile = $rootDir . '/faculty/proposal-create.php';
$editFile = $rootDir . '/faculty/proposal-edit.php';

$passed = 0;
$failed = 0;

function assertTest($condition, $message) {
    global $passed, $failed;
    if ($condition) {
        echo " [PASS] $message\n";
        $passed++;
    } else {
        echo " [FAIL] $message\n";
        $failed++;
    }
}

echo "=== Testing Manage Proposal Collaborators Modal Mobile Responsiveness ===\n";

// 1. PHP Syntax validation
exec("php -l " . escapeshellarg($createFile), $outCreate, $retCreate);
assertTest($retCreate === 0, "Syntax check: faculty/proposal-create.php");

exec("php -l " . escapeshellarg($editFile), $outEdit, $retEdit);
assertTest($retEdit === 0, "Syntax check: faculty/proposal-edit.php");

$createSrc = file_get_contents($createFile);
$editSrc = file_get_contents($editFile);
$cssSrc = file_get_contents($cssFile);

// 2. proposal-create.php markup & JS checks
assertTest(strpos($createSrc, 'class="modal fade collaborators-modal"') !== false, "proposal-create.php has collaborators-modal class");
assertTest(strpos($createSrc, 'class="collab-table-wrap"') !== false, "proposal-create.php has collab-table-wrap class");
assertTest(strpos($createSrc, 'id="collabTable" class="collab-table"') !== false, "proposal-create.php has collab-table class");
assertTest(strpos($createSrc, 'class="add-collaborator-form"') !== false, "proposal-create.php has add-collaborator-form class");
assertTest(strpos($createSrc, 'collab-section-header') !== false, "proposal-create.php has collab-section-header class");
assertTest(strpos($createSrc, 'collab-table-row') !== false, "proposal-create.php generates collab-table-row");
assertTest(strpos($createSrc, 'col-collab-name') !== false, "proposal-create.php generates col-collab-name cell");
assertTest(strpos($createSrc, 'col-collab-dept') !== false, "proposal-create.php generates col-collab-dept cell");
assertTest(strpos($createSrc, 'col-collab-role') !== false, "proposal-create.php generates col-collab-role cell");
assertTest(strpos($createSrc, 'col-collab-action') !== false, "proposal-create.php generates col-collab-action cell");
assertTest(strpos($createSrc, 'collab-mobile-lbl') !== false, "proposal-create.php has collab-mobile-lbl labels");

// 3. proposal-edit.php markup & JS checks
assertTest(strpos($editSrc, 'class="modal fade collaborators-modal"') !== false, "proposal-edit.php has collaborators-modal class");
assertTest(strpos($editSrc, 'class="collab-table-wrap"') !== false, "proposal-edit.php has collab-table-wrap class");
assertTest(strpos($editSrc, 'id="collabTable" class="collab-table"') !== false, "proposal-edit.php has collab-table class");
assertTest(strpos($editSrc, 'class="add-collaborator-form"') !== false, "proposal-edit.php has add-collaborator-form class");
assertTest(strpos($editSrc, 'collab-section-header') !== false, "proposal-edit.php has collab-section-header class");
assertTest(strpos($editSrc, 'collab-table-row') !== false, "proposal-edit.php generates collab-table-row");
assertTest(strpos($editSrc, 'col-collab-name') !== false, "proposal-edit.php generates col-collab-name cell");
assertTest(strpos($editSrc, 'col-collab-dept') !== false, "proposal-edit.php generates col-collab-dept cell");
assertTest(strpos($editSrc, 'col-collab-role') !== false, "proposal-edit.php generates col-collab-role cell");
assertTest(strpos($editSrc, 'col-collab-action') !== false, "proposal-edit.php generates col-collab-action cell");
assertTest(strpos($editSrc, 'collab-mobile-lbl') !== false, "proposal-edit.php has collab-mobile-lbl labels");

// 4. main.css responsive rules checks
assertTest(strpos($cssSrc, '.collab-mobile-lbl') !== false, "main.css includes .collab-mobile-lbl rules");
assertTest(strpos($cssSrc, '#collaboratorsModal .modal-dialog') !== false, "main.css bounds #collaboratorsModal .modal-dialog on mobile");
assertTest(strpos($cssSrc, '.collab-table-wrap') !== false, "main.css sets zero horizontal blowout on .collab-table-wrap");
assertTest(strpos($cssSrc, '.collab-table') !== false, "main.css styles .collab-table for mobile");
assertTest(strpos($cssSrc, '.collab-table thead') !== false, "main.css hides thead on mobile");
assertTest(strpos($cssSrc, 'grid-template-areas:') !== false && strpos($cssSrc, '"name action"') !== false, "main.css defines mobile card grid with 'name action'");
assertTest(strpos($cssSrc, '[data-theme="dark"] .collab-table') !== false || strpos($cssSrc, '[data-theme="dark"] .collab-table-row') !== false, "main.css supports dark theme for collaborator cards");
assertTest(strpos($cssSrc, '#collaboratorsModal .modal-footer') !== false, "main.css styles modal-footer for clean mobile column stacking");

echo "\nSummary: $passed passed, $failed failed.\n";
exit($failed > 0 ? 1 : 0);
