<?php
/**
 * Test: Stray Quote & Topbar Layout Guard
 */

echo "=== Verifying Stray Quote & Topbar Link Fix ===\n\n";

$proposalView = file_get_contents(__DIR__ . '/../faculty/proposal-view.php');

// 1. Check line 188 / main.css link tag syntax in proposal-view.php
if (preg_match('/<link\s+rel="stylesheet"\s+href="[^"]*main\.css\?v=[^"]*">/i', $proposalView, $m)) {
    echo " [PASS] faculty/proposal-view.php has valid, cleanly quoted main.css <link> tag: {$m[0]}\n";
} else {
    echo " [FAIL] faculty/proposal-view.php has invalid or unclosed main.css <link> tag!\n";
    exit(1);
}

// 2. Check that no corrupted substring remains
if (strpos($proposalView, '?: time()') !== false) {
    echo " [FAIL] Corrupted '?: time()' still found in faculty/proposal-view.php!\n";
    exit(1);
} else {
    echo " [PASS] No corrupted '?: time()' snippet found in faculty/proposal-view.php.\n";
}

// 3. Check for any stray text before <body>
if (preg_match('/<\/head>\s*([^<\s]+)\s*<body/i', $proposalView, $matches)) {
    echo " [FAIL] Stray text found between </head> and <body>: " . $matches[1] . "\n";
    exit(1);
} else {
    echo " [PASS] No stray characters between </head> and <body> in faculty/proposal-view.php.\n";
}

// 4. Verify main.css has the enhanced mobile button hiding rules
$mainCss = file_get_contents(__DIR__ . '/../assets/css/main.css');
if (strpos($mainCss, '#exportPdfBtn') !== false && strpos($mainCss, 'display: none !important;') !== false) {
    echo " [PASS] assets/css/main.css explicitly suppresses #exportPdfBtn on mobile.\n";
} else {
    echo " [FAIL] assets/css/main.css missing explicit #exportPdfBtn suppression!\n";
    exit(1);
}

echo "\n>>> ALL STRAY QUOTE & TOPBAR LAYOUT CHECKS PASSED SUCCESSFULLY! <<<\n";
