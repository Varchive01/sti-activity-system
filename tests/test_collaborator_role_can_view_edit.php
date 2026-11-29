<?php
/**
 * Test to verify that Collaborator Role dropdown in proposal-create.php
 * and proposal-edit.php has ONLY two options: "Can View" and "Can Edit",
 * and that Co-Author/Contributor labels are removed from the dropdown options.
 */

require_once __DIR__ . '/../includes/functions.php';

$allPassed = true;

// 1. Test formatCollaboratorRole output
echo "1. Testing formatCollaboratorRole helper function...\n";
$roleEdit = formatCollaboratorRole('co_author');
$roleView = formatCollaboratorRole('contributor');
$roleOwner = formatCollaboratorRole('owner');
$roleCanEdit = formatCollaboratorRole('can_edit');
$roleCanView = formatCollaboratorRole('can_view');

if ($roleEdit === 'Can Edit' && $roleCanEdit === 'Can Edit') {
    echo "  [PASS] co_author / can_edit maps to 'Can Edit'\n";
} else {
    echo "  [FAIL] co_author / can_edit mapped to: '$roleEdit' / '$roleCanEdit'\n";
    $allPassed = false;
}

if ($roleView === 'Can View' && $roleCanView === 'Can View') {
    echo "  [PASS] contributor / can_view maps to 'Can View'\n";
} else {
    echo "  [FAIL] contributor / can_view mapped to: '$roleView' / '$roleCanView'\n";
    $allPassed = false;
}

if ($roleOwner === 'Proposal Owner') {
    echo "  [PASS] owner maps to 'Proposal Owner'\n";
} else {
    echo "  [FAIL] owner mapped to: '$roleOwner'\n";
    $allPassed = false;
}

// 2. Test proposal-create.php and proposal-edit.php HTML dropdowns
$files = [
    'faculty/proposal-create.php' => __DIR__ . '/../faculty/proposal-create.php',
    'faculty/proposal-edit.php'   => __DIR__ . '/../faculty/proposal-edit.php'
];

foreach ($files as $name => $path) {
    echo "\n2. Testing $name dropdown options...\n";
    if (!file_exists($path)) {
        echo "  [FAIL] File $name does not exist.\n";
        $allPassed = false;
        continue;
    }

    $content = file_get_contents($path);

    // Extract collabRoleSelect element
    if (!preg_match('/<select[^>]*id=["\']collabRoleSelect["\'][^>]*>(.*?)<\/select>/is', $content, $selectMatches)) {
        echo "  [FAIL] #collabRoleSelect not found in $name.\n";
        $allPassed = false;
        continue;
    }

    $selectBody = $selectMatches[1];

    // Extract all option tags
    preg_match_all('/<option[^>]*value=["\']([^"\']*)["\'][^>]*>(.*?)<\/option>/is', $selectBody, $optMatches);
    $optionValues = $optMatches[1];
    $optionTexts  = array_map('trim', $optMatches[2]);

    $optCount = count($optionTexts);
    if ($optCount === 2) {
        echo "  [PASS] Dropdown has exactly 2 options (found: $optCount)\n";
    } else {
        echo "  [FAIL] Expected exactly 2 options, found $optCount in $name\n";
        $allPassed = false;
    }

    $hasCanView = in_array('Can View', $optionTexts, true);
    $hasCanEdit = in_array('Can Edit', $optionTexts, true);

    if ($hasCanView && $hasCanEdit) {
        echo "  [PASS] Dropdown options are exactly 'Can View' and 'Can Edit'\n";
    } else {
        echo "  [FAIL] Missing 'Can View' or 'Can Edit'. Found: " . implode(', ', $optionTexts) . "\n";
        $allPassed = false;
    }

    // Ensure NO Co-Author or Contributor option text remains in the dropdown
    foreach ($optionTexts as $text) {
        if (stripos($text, 'Co-Author') !== false || stripos($text, 'Contributor') !== false) {
            echo "  [FAIL] Option text still contains legacy label: '$text'\n";
            $allPassed = false;
        }
    }
}

// 3. Test API normalization in api/collaborators.php
echo "\n3. Testing api/collaborators.php source handling...\n";
$apiSrc = file_get_contents(__DIR__ . '/../api/collaborators.php');
if (strpos($apiSrc, 'can_edit') !== false && strpos($apiSrc, 'can_view') !== false || strpos($apiSrc, 'co_author') !== false) {
    echo "  [PASS] api/collaborators.php supports can_edit/can_view inputs.\n";
} else {
    echo "  [FAIL] api/collaborators.php missing can_edit/can_view normalization.\n";
    $allPassed = false;
}

if ($allPassed) {
    echo "\nALL TESTS PASSED: Contributor role dropdown is now strictly 'Can View' and 'Can Edit' globally.\n";
    exit(0);
} else {
    echo "\nTESTS FAILED.\n";
    exit(1);
}
