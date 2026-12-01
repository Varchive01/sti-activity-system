<?php
/**
 * Automated Verification: Dual Event Poster Studio (Generate with AI + Upload Own Poster)
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/config/config.php';
require_once $rootDir . '/includes/functions.php';

$passed = 0;
$failed = 0;

function checkPoster(string $label, bool $cond, string $detail = ''): void {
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
echo "  DUAL EVENT POSTER STUDIO (AI + UPLOAD) VERIFICATION\n";
echo "========================================================================\n\n";

// 1. PHP & JS Syntax Checks
echo "--- 1. Syntax Checks ---\n";
foreach (['api/generate-poster.php', 'includes/poster-upload-widget.php', 'faculty/proposal-create.php', 'faculty/proposal-edit.php'] as $f) {
    $out = []; $rc = 0;
    exec('php -l "' . $rootDir . '/' . $f . '" 2>&1', $out, $rc);
    checkPoster("PHP syntax: {$f}", $rc === 0, implode(' ', $out));
}
$out = []; $rc = 0;
exec('node --check "' . $rootDir . '/assets/js/poster-studio.js" 2>&1', $out, $rc);
checkPoster('JS syntax: assets/js/poster-studio.js', $rc === 0, implode(' ', $out));

// 2. Integration & Markup Checks
echo "\n--- 2. Form Integration & Markup Checks ---\n";
$createSrc = file_get_contents($rootDir . '/faculty/proposal-create.php');
$editSrc   = file_get_contents($rootDir . '/faculty/proposal-edit.php');
$widgetSrc = file_get_contents($rootDir . '/includes/poster-upload-widget.php');
$jsSrc     = file_get_contents($rootDir . '/assets/js/poster-studio.js');
$cssSrc    = file_get_contents($rootDir . '/assets/css/main.css');

checkPoster('proposal-create.php includes poster-upload-widget.php', str_contains($createSrc, 'poster-upload-widget.php'));
checkPoster('proposal-create.php loads poster-studio.js', str_contains($createSrc, 'assets/js/poster-studio.js'));
checkPoster('proposal-edit.php includes poster-upload-widget.php', str_contains($editSrc, 'poster-upload-widget.php'));
checkPoster('proposal-edit.php loads poster-studio.js', str_contains($editSrc, 'assets/js/poster-studio.js'));

checkPoster('Widget preserves #f1_poster_file & #e_poster_file',
    str_contains($widgetSrc, 'name="poster_file" id="f1_poster_file"') &&
    str_contains($widgetSrc, 'id="e_poster_file"')
);
checkPoster('Widget includes Generate with AI controls (title indicator, optional style notes, Generate, progress, Regenerate, Use Poster)',
    str_contains($widgetSrc, 'Generate with AI') &&
    str_contains($widgetSrc, 'id="posterAiTitleIndicator"') &&
    str_contains($widgetSrc, 'Generating poster for:') &&
    str_contains($widgetSrc, 'Optional Style / Theme Notes') &&
    str_contains($widgetSrc, 'id="posterAiPrompt"') &&
    str_contains($widgetSrc, 'id="posterAiGenerateBtn"') &&
    str_contains($widgetSrc, 'id="posterAiProgressBar"') &&
    str_contains($widgetSrc, 'id="posterAiRegenBtn"') &&
    str_contains($widgetSrc, 'id="posterAiUseBtn"')
);
checkPoster('poster-studio.js validates empty Activity Title and builds payload from form details',
    str_contains($jsSrc, 'Please enter an Activity Title first before generating a poster.') &&
    str_contains($jsSrc, 'syncTitleIndicator') &&
    str_contains($jsSrc, 'f2_general_objectives') &&
    str_contains($jsSrc, 'style_notes')
);
checkPoster('Widget includes Upload Own Poster dropzone, cloud icon, progress, and trash button',
    str_contains($widgetSrc, 'Upload Own Poster') &&
    str_contains($widgetSrc, 'Drag &amp; drop your file here or') &&
    str_contains($widgetSrc, '(JPEG, PNG up to 10MB)') &&
    str_contains($widgetSrc, 'poster-cloud-icon') &&
    str_contains($widgetSrc, 'id="posterUploadProgressBar"') &&
    str_contains($widgetSrc, 'id="posterClearBtn"')
);
checkPoster('poster-studio.js uses DataTransfer to bind AI & dropped files into #f1_poster_file',
    str_contains($jsSrc, 'new DataTransfer()') &&
    str_contains($jsSrc, '/api/generate-poster.php')
);
checkPoster('main.css has side-by-side desktop grid & 768px mobile vertical stack',
    str_contains($cssSrc, '.poster-studio-grid') &&
    str_contains($cssSrc, 'grid-template-columns: 1fr 1fr;') &&
    str_contains($cssSrc, '@media (max-width: 768px)')
);

// 3. Fallback GD Poster Generation + Backend Validation Compatibility
echo "\n--- 3. Generated PNG Validation Compatibility ---\n";
$apiSrc = file_get_contents($rootDir . '/api/generate-poster.php');
if (preg_match('/function renderFallbackPosterPngBase64[\s\S]*$/', $apiSrc, $fnMatch)) {
    eval($fnMatch[0]);
    $b64 = renderFallbackPosterPngBase64('Tech symposium poster with futuristic robots in blue and orange', 'Tech Symposium 2026', 'Innovation', 'Auditorium', '2026-12-15');
    checkPoster('Fallback poster generator returns non-empty base64 PNG', !empty($b64));
    if ($b64) {
        $tmpPng = sys_get_temp_dir() . '/test_ai_poster_' . uniqid() . '.png';
        file_put_contents($tmpPng, base64_decode($b64));
        $valid = isValidPosterImage([
            'name'     => 'ai_poster_test.png',
            'tmp_name' => $tmpPng,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($tmpPng),
        ]);
        @unlink($tmpPng);
        checkPoster('Generated PNG passes backend isValidPosterImage() check', $valid === true);
    }
} else {
    checkPoster('Locate renderFallbackPosterPngBase64()', false);
}

echo "\n========================================================================\n";
echo "  FINAL RESULT: {$passed} Passed, {$failed} Failed\n";
echo "========================================================================\n";
exit($failed > 0 ? 1 : 0);
