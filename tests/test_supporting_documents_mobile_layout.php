<?php
// tests/test_supporting_documents_mobile_layout.php
// Verification test for Supporting Documents Attachment Handler mobile responsiveness

echo "=== Testing Supporting Documents Attachment Handler Mobile Responsiveness ===\n";

$passed = 0;
$failed = 0;

function assert_test($description, $condition) {
    global $passed, $failed;
    if ($condition) {
        echo " [PASS] $description\n";
        $passed++;
    } else {
        echo " [FAIL] $description\n";
        $failed++;
    }
}

// 1. Check phase2-proposal-enhancements.php
$enhancementsCode = file_get_contents(__DIR__ . '/../includes/phase2-proposal-enhancements.php');

assert_test(
    "phase2-proposal-enhancements.php has injectSupportingDocumentsAttachmentSection",
    strpos($enhancementsCode, 'injectSupportingDocumentsAttachmentSection') !== false
);

assert_test(
    "Hardcoded inline 220px grid removed from injectSupportingDocumentsAttachmentSection",
    strpos($enhancementsCode, 'grid-template-columns:220px 1fr auto') === false
);

assert_test(
    "supporting-docs-handler-box class added to main wrapper",
    strpos($enhancementsCode, 'supporting-docs-handler-box') !== false
);

assert_test(
    "supporting-doc-cat-select class applied to select element",
    strpos($enhancementsCode, 'supporting-doc-cat-select') !== false
);

assert_test(
    "supporting-doc-file-input class applied to file input element",
    strpos($enhancementsCode, 'supporting-doc-file-input') !== false
);

assert_test(
    "btn-remove-supporting-doc class applied to remove button",
    strpos($enhancementsCode, 'btn-remove-supporting-doc') !== false
);

// 2. Check main.css rules
$mainCss = file_get_contents(__DIR__ . '/../assets/css/main.css');

assert_test(
    "main.css has supporting-docs-handler-box rules",
    strpos($mainCss, '.supporting-docs-handler-box') !== false
);

assert_test(
    "main.css has supporting-doc-row rules with minmax or grid",
    strpos($mainCss, '.supporting-doc-row') !== false && strpos($mainCss, 'grid-template-columns: minmax(180px, 220px) 1fr auto') !== false
);

assert_test(
    "main.css has mobile breakpoint media query for supporting-doc-row",
    strpos($mainCss, '@media (max-width: 767.98px)') !== false && strpos($mainCss, 'grid-template-columns: 1fr auto') !== false
);

assert_test(
    "Mobile layout stacks category select across full width (grid-column: 1 / -1)",
    strpos($mainCss, 'grid-column: 1 / -1') !== false
);

assert_test(
    "Mobile layout assigns file input to column 1 and remove button to column 2",
    strpos($mainCss, 'grid-column: 1 !important') !== false && strpos($mainCss, 'grid-column: 2 !important') !== false
);

echo "\nSummary: $passed passed, $failed failed.\n";
exit($failed > 0 ? 1 : 0);
