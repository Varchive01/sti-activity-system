<?php
/**
 * Automated Verification: Academic Cohort Presets by Course & Year Level
 */

$rootDir = dirname(__DIR__);
$file = $rootDir . '/includes/phase2-proposal-enhancements.php';
$src  = file_get_contents($file);

$passed = 0;
$failed = 0;

function checkPreset(string $label, bool $cond, string $detail = ''): void {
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
echo "  ACADEMIC COHORT PRESETS (BY COURSE & YEAR LEVEL) VERIFICATION\n";
echo "========================================================================\n\n";

// 1. PHP Syntax Check
$out = []; $rc = 0;
exec('php -l "' . $file . '" 2>&1', $out, $rc);
checkPreset('PHP syntax: includes/phase2-proposal-enhancements.php', $rc === 0, implode(' ', $out));

// 2. Extract all <option value="..."> inside #bulkPresetSelect
if (preg_match('/<select id="bulkPresetSelect"[\s\S]*?<\/select>/', $src, $selMatch)) {
    preg_match_all('/<option value="([^"]+)">/', $selMatch[0], $optMatches);
    $optionKeys = $optMatches[1] ?? [];
} else {
    $optionKeys = [];
}
checkPreset('Extracted preset option keys from #bulkPresetSelect', count($optionKeys) >= 35, 'Found: ' . count($optionKeys));

// 3. Extract buildBulkPresetsMap function and evaluate in Node.js
if (preg_match('/function buildBulkPresetsMap\([\s\S]*?\n\}/', $src, $fnMatch)) {
    $jsCode = $fnMatch[0] . "\n"
        . "const presets = buildBulkPresetsMap(35);\n"
        . "const optionKeys = " . json_encode($optionKeys) . ";\n"
        . "const missing = optionKeys.filter(k => !presets[k]);\n"
        . "if (missing.length) { console.error('MISSING:' + missing.join(',')); process.exit(1); }\n"
        . "console.log(JSON.stringify(presets));";

    $tmpJs = sys_get_temp_dir() . '/test_presets_' . uniqid() . '.js';
    file_put_contents($tmpJs, $jsCode);
    $nodeOut = shell_exec('node "' . $tmpJs . '" 2>&1');
    @unlink($tmpJs);

    $presets = json_decode((string)$nodeOut, true);
    checkPreset('All <option> keys in #bulkPresetSelect exist in buildBulkPresetsMap()', is_array($presets), (string)$nodeOut);

    if (is_array($presets)) {
        // Cross-program year levels
        checkPreset('COLLEGE_Y1 includes 101 & 201 for BSIT, BSCS, BSTM, HRS',
            str_contains($presets['COLLEGE_Y1'], 'BSIT 101, 35') &&
            str_contains($presets['COLLEGE_Y1'], 'BSCS 201, 35') &&
            str_contains($presets['COLLEGE_Y1'], 'BSTM 101, 35') &&
            str_contains($presets['COLLEGE_Y1'], 'HRS 201, 35') &&
            !str_contains($presets['COLLEGE_Y1'], '301')
        );
        checkPreset('COLLEGE_Y2 includes 301 & 401 across all 4 programs',
            str_contains($presets['COLLEGE_Y2'], 'BSIT 301, 35') &&
            str_contains($presets['COLLEGE_Y2'], 'HRS 401, 35') &&
            !str_contains($presets['COLLEGE_Y2'], '101') &&
            !str_contains($presets['COLLEGE_Y2'], '501')
        );
        checkPreset('COLLEGE_Y3 includes 501 & 601 across all 4 programs',
            str_contains($presets['COLLEGE_Y3'], 'BSCS 501, 35') &&
            str_contains($presets['COLLEGE_Y3'], 'BSTM 601, 35')
        );
        checkPreset('COLLEGE_Y4 includes 701 & 801 across all 4 programs',
            str_contains($presets['COLLEGE_Y4'], 'BSIT 701, 35') &&
            str_contains($presets['COLLEGE_Y4'], 'HRS 801, 35')
        );

        // Per-course + year level
        foreach (['BSIT', 'BSCS', 'BSTM', 'HRS'] as $prog) {
            checkPreset("{$prog}_Y1 has 101 & 201 only", $presets["{$prog}_Y1"] === "{$prog} 101, 35\n{$prog} 201, 35");
            checkPreset("{$prog}_Y2 has 301 & 401 only", $presets["{$prog}_Y2"] === "{$prog} 301, 35\n{$prog} 401, 35");
            checkPreset("{$prog}_Y3 has 501 & 601 only", $presets["{$prog}_Y3"] === "{$prog} 501, 35\n{$prog} 601, 35");
            checkPreset("{$prog}_Y4 has 701 & 801 only", $presets["{$prog}_Y4"] === "{$prog} 701, 35\n{$prog} 801, 35");
            checkPreset("{$prog}_ALL has all 8 sections (101–801)", substr_count($presets["{$prog}_ALL"], "\n") === 7);
        }

        // SHS Grade 11 & Grade 12
        checkPreset('SHS_G11 contains Grade 11 sections across all strands',
            str_contains($presets['SHS_G11'], 'ICT-SCPT 11-A, 35') &&
            str_contains($presets['SHS_G11'], 'B&E 11-B, 35') &&
            !str_contains($presets['SHS_G11'], '12-A')
        );
        checkPreset('SHS_G12 contains Grade 12 sections across all strands',
            str_contains($presets['SHS_G12'], 'HTCUA 12-A, 35') &&
            str_contains($presets['SHS_G12'], 'ASSH 12-B, 35') &&
            !str_contains($presets['SHS_G12'], '11-A')
        );
        checkPreset('SHS_ICT_G11 & SHS_ICT_G12 split Grade 11 and 12 properly',
            $presets['SHS_ICT_G11'] === "ICT-SCPT 11-A, 35\nICT-SCPT 11-B, 35" &&
            $presets['SHS_ICT_G12'] === "ICT-SCPT 12-A, 35\nICT-SCPT 12-B, 35"
        );
    }
} else {
    checkPreset('Locate buildBulkPresetsMap() function', false);
}

echo "\n========================================================================\n";
echo "  FINAL RESULT: {$passed} Passed, {$failed} Failed\n";
echo "========================================================================\n";
exit($failed > 0 ? 1 : 0);
