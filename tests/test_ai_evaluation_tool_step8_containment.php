<?php
/**
 * Test to verify that AI-Generated Evaluation Tool (#ai-evaluation-tool-card)
 * is strictly contained inside Step 8 (#panel-8) and NOT inside Step 5 (#panel-5)
 * or outside wizard panels in both proposal-create.php and proposal-edit.php.
 */

$files = [
    'proposal-create.php' => __DIR__ . '/../faculty/proposal-create.php',
    'proposal-edit.php'   => __DIR__ . '/../faculty/proposal-edit.php'
];

$allPassed = true;

foreach ($files as $name => $path) {
    echo "Testing $name...\n";
    if (!file_exists($path)) {
        echo "  [FAIL] File $path not found.\n";
        $allPassed = false;
        continue;
    }

    $src = file_get_contents($path);

    // 1. Locate #ai-evaluation-tool-card
    $cardPos = strpos($src, 'id="ai-evaluation-tool-card"');
    if ($cardPos === false) {
        echo "  [FAIL] id=\"ai-evaluation-tool-card\" not found in $name.\n";
        $allPassed = false;
        continue;
    }

    // 2. Locate #panel-5 and #panel-8 opening <div tag
    $p5PosAttr = strpos($src, 'id="panel-5"');
    $p8PosAttr = strpos($src, 'id="panel-8"');

    if ($p5PosAttr === false) {
        echo "  [FAIL] id=\"panel-5\" not found.\n";
        $allPassed = false;
        continue;
    }
    if ($p8PosAttr === false) {
        echo "  [FAIL] id=\"panel-8\" not found.\n";
        $allPassed = false;
        continue;
    }

    $p5Pos = strrpos(substr($src, 0, $p5PosAttr), '<div');
    $p8Pos = strrpos(substr($src, 0, $p8PosAttr), '<div');

    // AI card must be after panel-8
    if ($cardPos <= $p8Pos) {
        echo "  [FAIL] AI card appears before panel-8 starts.\n";
        $allPassed = false;
        continue;
    }

    // Parse panel-8 closing tag
    // Find all div tags from panel-8 onwards to find where panel-8 closes
    preg_match_all('/(<div\b[^>]*>|<\/div>)/i', substr($src, $p8Pos), $matches, PREG_OFFSET_CAPTURE);
    $depth = 0;
    $p8CloseOffset = null;
    foreach ($matches[0] as $m) {
        $tag = $m[0];
        $offset = $p8Pos + $m[1];
        if (strpos($tag, '</') === 0) {
            $depth--;
            if ($depth === 0) {
                $p8CloseOffset = $offset;
                break;
            }
        } else {
            $depth++;
        }
    }

    if ($p8CloseOffset === null) {
        echo "  [FAIL] Could not find closing </div> for panel-8.\n";
        $allPassed = false;
        continue;
    }

    // AI card must be inside panel-8 (before panel-8 closes)
    if ($cardPos >= $p8CloseOffset) {
        echo "  [FAIL] AI card is located OUTSIDE of panel-8 (card at $cardPos, panel-8 closed at $p8CloseOffset).\n";
        $allPassed = false;
        continue;
    }

    echo "  [PASS] AI card is properly enclosed inside panel-8 (starts at $p8Pos, card at $cardPos, closes at $p8CloseOffset).\n";

    // 3. Verify AI card is NOT inside panel-5
    // Find panel-5 close
    preg_match_all('/(<div\b[^>]*>|<\/div>)/i', substr($src, $p5Pos), $m5, PREG_OFFSET_CAPTURE);
    $d5 = 0;
    $p5CloseOffset = null;
    foreach ($m5[0] as $m) {
        $tag = $m[0];
        $offset = $p5Pos + $m[1];
        if (strpos($tag, '</') === 0) {
            $d5--;
            if ($d5 === 0) {
                $p5CloseOffset = $offset;
                break;
            }
        } else {
            $d5++;
        }
    }

    if ($cardPos >= $p5Pos && $cardPos <= $p5CloseOffset) {
        echo "  [FAIL] AI card is contained inside panel-5!\n";
        $allPassed = false;
        continue;
    }
    echo "  [PASS] AI card is completely outside panel-5.\n";
}

if ($allPassed) {
    echo "\nALL TESTS PASSED: AI-Generated Evaluation Tool is correctly isolated to Step 8 only.\n";
    exit(0);
} else {
    echo "\nTESTS FAILED.\n";
    exit(1);
}
