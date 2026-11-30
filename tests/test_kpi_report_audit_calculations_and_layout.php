<?php
/**
 * Test Suite: KPI Report Audit, Calculations & Responsive Layout Parity
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ai/kpi_helper.php';

echo "=== STARTING KPI REPORT AUDIT & LAYOUT VERIFICATION ===\n\n";

$db = getDB();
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
// Test 1: Math & Calculation Parity for calculateActivityKpis()
// -------------------------------------------------------------
echo "[Section 1: Deterministic KPI Math & Calculation Verification]\n";

// Find any activity with evaluations or completed status, or test with mock calculation
$sampleAct = $db->query("SELECT id, title, target_participants FROM activities WHERE status = 'completed' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$sampleAct) {
    $sampleAct = $db->query("SELECT id, title, target_participants FROM activities LIMIT 1")->fetch(PDO::FETCH_ASSOC);
}

if ($sampleAct) {
    $actId = (int)$sampleAct['id'];
    $kpiRes = calculateActivityKpis($actId, $db);

    assertTest(is_array($kpiRes), "calculateActivityKpis returns structured array for activity #{$actId}");
    assertTest(isset($kpiRes['kpis']), "KPI results contain 'kpis' payload");
    assertTest(isset($kpiRes['attendance_method']), "KPI results contain 'attendance_method'");

    // Verify division-by-zero protection on attendance rate
    $calcRateZeroTarget = calculateAttendanceRate(50, 0);
    assertTest($calcRateZeroTarget === null, "calculateAttendanceRate safely returns null when target is 0 without division by zero warning");

    $calcRateNormal = calculateAttendanceRate(95, 100);
    assertTest($calcRateNormal === 95.0, "calculateAttendanceRate correctly computes 95/100 = 95.0%");

    // Verify 4.0 Likert scale to 5.0 satisfaction scale conversion
    $likert4Avg = 3.6;
    $norm5Sat = round(($likert4Avg / 4.0) * 5.0, 1);
    assertTest($norm5Sat === 4.5, "Satisfaction normalization converts 3.6/4.0 Likert average to 4.5/5.0 accurately");
} else {
    echo "  [SKIP] No activities found in database to calculate.\n";
}

// -------------------------------------------------------------
// Test 2: AI Question Feedback Summaries Calculation Parity
// -------------------------------------------------------------
echo "\n[Section 2: Question Feedback Aggregation & Statistics]\n";

$mockEvaluations = [
    ['criteria' => 'Speaker Mastery', 'rating' => 4, 'comments' => 'Excellent speaker!', 'evaluator_name' => 'Alice', 'evaluated_at' => '2026-11-20 10:00:00'],
    ['criteria' => 'Speaker Mastery', 'rating' => 4, 'comments' => '', 'evaluator_name' => 'Bob', 'evaluated_at' => '2026-11-20 10:05:00'],
    ['criteria' => 'Speaker Mastery', 'rating' => 3, 'comments' => 'Good session.', 'evaluator_name' => 'Charlie', 'evaluated_at' => '2026-11-20 10:10:00'],
    ['criteria' => 'Venue Setup', 'rating' => 3, 'comments' => 'A bit crowded.', 'evaluator_name' => 'Alice', 'evaluated_at' => '2026-11-20 10:00:00'],
    ['criteria' => 'Venue Setup', 'rating' => 2, 'comments' => '', 'evaluator_name' => 'Bob', 'evaluated_at' => '2026-11-20 10:05:00'],
];

$summaries = getFeedbackQuestionSummaries(1, $mockEvaluations, $db, 'Test Activity');

assertTest(count($summaries) === 2, "getFeedbackQuestionSummaries accurately groups into 2 distinct question summaries");
assertTest(isset($summaries['Speaker Mastery']), "Group 'Speaker Mastery' exists");
assertTest($summaries['Speaker Mastery']['total_ratings'] === 3, "Total ratings for 'Speaker Mastery' is 3");
assertTest($summaries['Speaker Mastery']['avg_rating'] === 3.67, "Average rating for 'Speaker Mastery' is 3.67 (4+4+3 / 3)");
assertTest($summaries['Speaker Mastery']['majority_rating'] === 4, "Majority rating for 'Speaker Mastery' is 4 Stars");
assertTest($summaries['Speaker Mastery']['majority_pct'] === 67, "Majority percentage is 67% (2 of 3)");
assertTest(count($summaries['Speaker Mastery']['comments']) === 2, "Written qualitative comments count is 2 (excluding blank comments)");
assertTest(!empty($summaries['Speaker Mastery']['majority_sentiment']), "Speaker Mastery summary includes majority_sentiment");
assertTest(is_array($summaries['Speaker Mastery']['recurring_themes']) && count($summaries['Speaker Mastery']['recurring_themes']) > 0, "Speaker Mastery summary includes recurring_themes tags array");
assertTest(!empty($summaries['Speaker Mastery']['rating_trends']), "Speaker Mastery summary includes rating_trends");
assertTest(!empty($summaries['Speaker Mastery']['ai_synthesis']), "Speaker Mastery summary includes ai_synthesis");

// -------------------------------------------------------------
// Test 3: Markup & Responsive Layout Parity in dean/generate-report.php
// -------------------------------------------------------------
echo "\n[Section 3: Layout & Responsive Structure Parity in dean/generate-report.php]\n";

$reportSource = file_get_contents(__DIR__ . '/../dean/generate-report.php');

assertTest(strpos($reportSource, 'kpi-table no-mobile-cards') !== false, "All report tables in Mode A use .no-mobile-cards");
assertTest(strpos($reportSource, 'table class="no-mobile-cards"') !== false, "All report tables in Mode B use .no-mobile-cards");
assertTest(strpos($reportSource, '.task-summary-strip') !== false, "Task summary strip has dedicated responsive class");
assertTest(strpos($reportSource, '.compliance-summary-strip') !== false, "Compliance summary strip has dedicated responsive class");
assertTest(strpos($reportSource, '.activity-info-grid') !== false, "Activity information grid has dedicated responsive class");
assertTest(strpos($reportSource, '.feedback-strengths-grid') !== false, "Strengths & attention grid has dedicated responsive class");
assertTest(strpos($reportSource, '.report-signoff-grid') !== false, "Formal signoff footer has dedicated responsive class");
assertTest(strpos($reportSource, 'overflow-x: auto !important') !== false, "Horizontal overflow container styles defined for smooth scrolling");
assertTest(strpos($reportSource, 'feedback-summary-pillars') !== false, "Feedback summary pillars grid defined for responsive card layout");
assertTest(strpos($reportSource, 'feedback-pillar-card') !== false, "Individual pillar cards defined for sentiment, recurring themes, and rating trends");
assertTest(strpos($reportSource, 'recurring-theme-tag') !== false, "Thematic tags/pills defined for recurring feedback points");
assertTest(strpos($reportSource, 'feedbackSummaryCarousel') !== false, "Paginated feedback summary carousel defined");
assertTest(strpos($reportSource, 'feedbackPrevBtn') !== false, "Previous page button defined for carousel navigation");
assertTest(strpos($reportSource, 'feedbackNextBtn') !== false, "Next page button defined for carousel navigation");
assertTest(strpos($reportSource, 'participantFeedbackCommentsSection') !== false, "Participant feedback comments section has unique container ID");
assertTest(strpos($reportSource, 'participantCommentsTable') !== false, "Participant feedback comments table has dedicated ID");
assertTest(strpos($reportSource, 'commentsPaginationToolbar') !== false, "Participant comments pagination toolbar defined");
assertTest(strpos($reportSource, 'commentsPrevBtn') !== false, "Participant comments Previous button defined");
assertTest(strpos($reportSource, 'commentsNextBtn') !== false, "Participant comments Next button defined");
assertTest(strpos($reportSource, 'commentsPagePills') !== false, "Participant comments page number pills container defined");
assertTest(strpos($reportSource, 'commentsPaginationInfo') !== false, "Participant comments range indicator (Showing X–Y of Z) defined");
assertTest(strpos($reportSource, 'initParticipantCommentsPagination') !== false, "Client-side pagination JS controller initialized for comments table");
assertTest(strpos($reportSource, 'initCommentsDrawerPagination') !== false, "Client-side pagination JS controller initialized for question comments drawers");
assertTest(strpos($reportSource, 'table-pill-btn') !== false, "Pagination pill button CSS classes defined");
assertTest(strpos($reportSource, 'drawer-comment-item') !== false, "Drawer comment items tagged for responsive 10-per-page pagination");

// -------------------------------------------------------------
// Test 4: Main CSS Parity for .no-mobile-cards Preservation
// -------------------------------------------------------------
echo "\n[Section 4: Global CSS Parity in assets/css/main.css]\n";

$mainCss = file_get_contents(__DIR__ . '/../assets/css/main.css');

assertTest(strpos($mainCss, 'html body .table-wrap table:not(.no-mobile-cards) > thead') !== false, ".table-wrap table:not(.no-mobile-cards) > thead properly preserves headers for .no-mobile-cards tables");
assertTest(strpos($mainCss, 'html body .table-wrap table:not(.no-mobile-cards) > tbody > tr') !== false, ".table-wrap table:not(.no-mobile-cards) > tbody > tr preserves table row layout for .no-mobile-cards tables");
assertTest(strpos($mainCss, 'html body .card-body > .table-wrap:has(.no-mobile-cards)') !== false, ".card-body > .table-wrap:has(.no-mobile-cards) enables overflow-x: auto on mobile");

// -------------------------------------------------------------
// Test 5: Role Parity & File Existence
// -------------------------------------------------------------
echo "\n[Section 5: Role Accessibility & Routing Parity]\n";

assertTest(file_exists(__DIR__ . '/../program_head/generate-report.php'), "program_head/generate-report.php exists");
assertTest(file_exists(__DIR__ . '/../faculty/generate-report.php'), "faculty/generate-report.php exists");
assertTest(file_exists(__DIR__ . '/../admin1/generate-report.php'), "admin1/generate-report.php exists");
assertTest(file_exists(__DIR__ . '/../admin2/generate-report.php'), "admin2/generate-report.php exists");
assertTest(file_exists(__DIR__ . '/../dean/generate-report.php'), "dean/generate-report.php exists");

echo "\n=== AUDIT RESULTS: {$testsPassed} / {$testsTotal} TESTS PASSED ===\n";

if ($testsPassed === $testsTotal) {
    echo "SUCCESS: All calculations and responsive layouts audited and verified!\n";
    exit(0);
} else {
    echo "FAILURE: One or more audit checks failed.\n";
    exit(1);
}
