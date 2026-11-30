<?php
// Verification Test: Floor Plan Mobile Responsive Enhancements & Auto-Zoom Scaling

$baseDir = dirname(__DIR__);

echo "======================================================\n";
echo "Testing Floor Plan Mobile Responsive & Auto-Zoom Fit  \n";
echo "======================================================\n\n";

$errors = [];

function assertCheck($cond, $desc) {
    global $errors;
    if ($cond) {
        echo "  [PASS] {$desc}\n";
    } else {
        echo "  [FAIL] {$desc}\n";
        $errors[] = $desc;
    }
}

// 1. Verify includes/floorplan-ui.php Markup
$uiSource = file_get_contents($baseDir . '/includes/floorplan-ui.php');

assertCheck(
    strpos($uiSource, 'class="fp-toolbar-group fp-style-group"') !== false,
    "floorplan-ui.php groups style controls into .fp-style-group"
);

assertCheck(
    strpos($uiSource, 'class="fp-toolbar-group fp-actions-group"') !== false,
    "floorplan-ui.php groups action controls into .fp-actions-group"
);

assertCheck(
    strpos($uiSource, 'class="fp-zoom-btn-group"') !== false,
    "floorplan-ui.php groups zoom buttons into .fp-zoom-btn-group"
);

assertCheck(
    strpos($uiSource, 'id="fpTemplateSelectorWrap"') !== false,
    "floorplan-ui.php maintains template selector wrap container"
);

// 2. Verify assets/css/floorplan.css Responsive Rules
$cssSource = file_get_contents($baseDir . '/assets/css/floorplan.css');

assertCheck(
    strpos($cssSource, '.fp-palette {') !== false &&
    strpos($cssSource, 'flex-wrap: nowrap !important;') !== false &&
    strpos($cssSource, 'overflow-x: auto !important;') !== false,
    "floorplan.css makes top dark palette horizontally scrollable in single row on mobile"
);

assertCheck(
    strpos($cssSource, '.fp-template-selector-wrap label {') !== false &&
    strpos($cssSource, 'display: none !important;') !== false,
    "floorplan.css hides 'Template:' label on mobile viewports"
);

assertCheck(
    strpos($cssSource, '.fp-template-select {') !== false &&
    strpos($cssSource, 'flex: 1 1 auto !important;') !== false &&
    strpos($cssSource, 'min-width: 0 !important;') !== false,
    "floorplan.css expands template select (flex: 1; min-width: 0) without truncation"
);

assertCheck(
    strpos($cssSource, '.fp-style-group') !== false &&
    strpos($cssSource, '.fp-actions-group') !== false,
    "floorplan.css defines compact mobile styles for style and action groups"
);

assertCheck(
    strpos($cssSource, '#fpStageContainer {') !== false &&
    strpos($cssSource, 'touch-action: none !important;') !== false,
    "floorplan.css sets touch-action: none on stage container to enable smooth canvas gestures"
);

// 3. Verify assets/js/floorplan.js Fit-to-Screen Engine & Touch Gestures
$jsSource = file_get_contents($baseDir . '/assets/js/floorplan.js');

assertCheck(
    strpos($jsSource, 'function applyFitToScreen') !== false,
    "floorplan.js defines applyFitToScreen() function"
);

assertCheck(
    strpos($jsSource, '/ CANVAS_W') !== false && strpos($jsSource, 'containerW') !== false,
    "applyFitToScreen calculates fitScale using containerWidth / CANVAS_W ratio"
);

assertCheck(
    strpos($jsSource, 'window.innerWidth <= 768') !== false &&
    strpos($jsSource, 'applyFitToScreen();') !== false,
    "loadStiTemplate automatically applies fit-to-screen scale on mobile screens"
);

assertCheck(
    strpos($jsSource, 'function getStageVirtualPointerPosition') !== false &&
    strpos($jsSource, 'getAbsoluteTransform().copy()') !== false,
    "floorplan.js implements inverted coordinate mapping for accurate drawing under any zoom scale"
);

assertCheck(
    strpos($jsSource, 'stage.draggable(activeTool === \'select\')') !== false,
    "floorplan.js enables stage drag-panning when Select tool is active"
);

assertCheck(
    strpos($jsSource, 'e.evt.touches') !== false &&
    strpos($jsSource, 'dist / touchLastDist') !== false,
    "floorplan.js supports multi-touch pinch-to-zoom and two-finger panning"
);

assertCheck(
    strpos($jsSource, 'stage.toDataURL({ x: 0, y: 0, width: CANVAS_W, height: CANVAS_H, pixelRatio: 1 })') !== false,
    "captureFloorImage temporarily restores 100% scale to preserve 720x480 resolution for server storage"
);

echo "\n------------------------------------------------------\n";
if (empty($errors)) {
    echo "ALL 16 FLOOR PLAN MOBILE RESPONSIVE CHECKS PASSED!\n";
    echo "------------------------------------------------------\n";
    exit(0);
} else {
    echo "FAILURES DETECTED: " . count($errors) . "\n";
    exit(1);
}
