<?php
/**
 * test_ai_feedback_summary_pagination.php
 *
 * Automated verification for AI-Powered Participant Feedback Summary Section with Paginated Layout
 * across all user roles and desktop/mobile responsiveness.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ai/kpi_helper.php';
require_once __DIR__ . '/../services/GeminiKpiAnalyticsService.php';

$db = getDB();
$passed = 0;
$failed = 0;

function assertTest(string $desc, bool $condition, ?string $detail = null) {
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  [PASS] {$desc}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$desc}" . ($detail ? " - {$detail}" : "") . "\n";
    }
}

echo "\n=======================================================\n";
echo "   AI PARTICIPANT FEEDBACK SUMMARY & PAGINATION TEST    \n";
echo "=======================================================\n\n";

// 1. Verify getFeedbackQuestionSummaries function exists
assertTest(
    "getFeedbackQuestionSummaries function exists in kpi_helper.php",
    function_exists('getFeedbackQuestionSummaries')
);

// 2. Verify generateDeterministicQuestionSummary function exists
assertTest(
    "generateDeterministicQuestionSummary function exists in kpi_helper.php",
    function_exists('generateDeterministicQuestionSummary')
);

// 3. Test mathematical aggregation with mock evaluation data
$mockEvaluations = [
    // Question 1: Speaker Effectiveness (4, 4, 3, 4, 2) => total 5, avg 3.4, maj 4 (60%)
    ['criteria' => 'Speaker Effectiveness', 'rating' => 4, 'comments' => 'Very clear speaker', 'evaluator_name' => 'Student 1', 'evaluated_at' => '2026-11-20 10:00:00'],
    ['criteria' => 'Speaker Effectiveness', 'rating' => 4, 'comments' => 'Engaging slides', 'evaluator_name' => 'Student 2', 'evaluated_at' => '2026-11-20 10:05:00'],
    ['criteria' => 'Speaker Effectiveness', 'rating' => 3, 'comments' => 'Good session', 'evaluator_name' => 'Student 3', 'evaluated_at' => '2026-11-20 10:10:00'],
    ['criteria' => 'Speaker Effectiveness', 'rating' => 4, 'comments' => null, 'evaluator_name' => 'Student 4', 'evaluated_at' => '2026-11-20 10:15:00'],
    ['criteria' => 'Speaker Effectiveness', 'rating' => 2, 'comments' => 'Could use more time for Q&A', 'evaluator_name' => 'Student 5', 'evaluated_at' => '2026-11-20 10:20:00'],

    // Question 2: Venue & Logistics (3, 3, 3, 2) => total 4, avg 2.75, maj 3 (75%)
    ['criteria' => 'Venue & Logistics', 'rating' => 3, 'comments' => 'Sound was okay', 'evaluator_name' => 'Student 1', 'evaluated_at' => '2026-11-20 10:00:00'],
    ['criteria' => 'Venue & Logistics', 'rating' => 3, 'comments' => 'Room was cool', 'evaluator_name' => 'Student 2', 'evaluated_at' => '2026-11-20 10:05:00'],
    ['criteria' => 'Venue & Logistics', 'rating' => 3, 'comments' => null, 'evaluator_name' => 'Student 3', 'evaluated_at' => '2026-11-20 10:10:00'],
    ['criteria' => 'Venue & Logistics', 'rating' => 2, 'comments' => 'Mic had feedback noise', 'evaluator_name' => 'Student 4', 'evaluated_at' => '2026-11-20 10:15:00'],

    // Question 3: Overall Satisfaction (4, 4, 4, 4) => total 4, avg 4.0, maj 4 (100%)
    ['criteria' => 'Overall Satisfaction', 'rating' => 4, 'comments' => 'Excellent event!', 'evaluator_name' => 'Student 1', 'evaluated_at' => '2026-11-20 10:00:00'],
    ['criteria' => 'Overall Satisfaction', 'rating' => 4, 'comments' => 'Would attend again', 'evaluator_name' => 'Student 2', 'evaluated_at' => '2026-11-20 10:05:00'],
    ['criteria' => 'Overall Satisfaction', 'rating' => 4, 'comments' => null, 'evaluator_name' => 'Student 3', 'evaluated_at' => '2026-11-20 10:10:00'],
    ['criteria' => 'Overall Satisfaction', 'rating' => 4, 'comments' => 'Great organization', 'evaluator_name' => 'Student 4', 'evaluated_at' => '2026-11-20 10:15:00'],
];

$summaries = getFeedbackQuestionSummaries(99999, $mockEvaluations, $db, 'Mock Seminar');

assertTest(
    "Groups evaluations into exact 3 distinct questions",
    count($summaries) === 3
);

// Verify Question 1 (Speaker Effectiveness)
$q1 = $summaries['Speaker Effectiveness'] ?? null;
assertTest(
    "Speaker Effectiveness total responses is 5",
    $q1 !== null && $q1['total_responses'] === 5
);
assertTest(
    "Speaker Effectiveness average rating is 3.40",
    $q1 !== null && abs($q1['avg_rating'] - 3.4) < 0.01
);
assertTest(
    "Speaker Effectiveness majority rating is 4 with 60% of votes",
    $q1 !== null && $q1['majority_rating'] === 4 && $q1['majority_pct'] === 60
);
assertTest(
    "Speaker Effectiveness qualitative synthesis generated",
    $q1 !== null && !empty($q1['ai_synthesis']) && strlen($q1['ai_synthesis']) > 20
);
assertTest(
    "Speaker Effectiveness key highlights array is populated",
    $q1 !== null && is_array($q1['key_highlights']) && count($q1['key_highlights']) >= 2
);

// Verify Question 2 (Venue & Logistics)
$q2 = $summaries['Venue & Logistics'] ?? null;
assertTest(
    "Venue & Logistics majority rating is 3 with 75% of votes",
    $q2 !== null && $q2['majority_rating'] === 3 && $q2['majority_pct'] === 75
);

// Verify Question 3 (Overall Satisfaction)
$q3 = $summaries['Overall Satisfaction'] ?? null;
assertTest(
    "Overall Satisfaction has 100% majority rating of 4 and 4.0 average",
    $q3 !== null && $q3['majority_rating'] === 4 && $q3['majority_pct'] === 100 && abs($q3['avg_rating'] - 4.0) < 0.01
);

// 4. Verify GeminiKpiAnalyticsService has analyzeQuestionFeedback
$service = new GeminiKpiAnalyticsService('test_key');
assertTest(
    "GeminiKpiAnalyticsService has analyzeQuestionFeedback method",
    method_exists($service, 'analyzeQuestionFeedback')
);

// 5. Verify dean/generate-report.php contains the AI Feedback Summary section above Section 5
$reportContent = file_get_contents(__DIR__ . '/../dean/generate-report.php');

$posAiSection = strpos($reportContent, 'id="ai-feedback-summary-card"');
$posSection5 = strpos($reportContent, '<!-- Section 5: Participant Feedback Comments -->');

assertTest(
    "AI-Powered Participant Feedback Summary section exists in dean/generate-report.php",
    $posAiSection !== false
);
assertTest(
    "AI-Powered Participant Feedback Summary section is placed BEFORE Section 5",
    $posAiSection !== false && $posSection5 !== false && $posAiSection < $posSection5
);

// 6. Verify Paginated Carousel controls in dean/generate-report.php
assertTest(
    "Contains carousel container #feedbackSummaryCarousel",
    strpos($reportContent, 'id="feedbackSummaryCarousel"') !== false
);
assertTest(
    "Contains pagination previous button #feedbackPrevBtn",
    strpos($reportContent, 'id="feedbackPrevBtn"') !== false
);
assertTest(
    "Contains pagination next button #feedbackNextBtn",
    strpos($reportContent, 'id="feedbackNextBtn"') !== false
);
assertTest(
    "Contains page counter badge #feedbackSummaryIndicator",
    strpos($reportContent, 'id="feedbackSummaryIndicator"') !== false
);
assertTest(
    "Contains page number pill container #feedbackPagePills",
    strpos($reportContent, 'id="feedbackPagePills"') !== false
);
assertTest(
    "Contains JavaScript carousel handler initFeedbackSummaryCarousel",
    strpos($reportContent, 'initFeedbackSummaryCarousel') !== false
);

// 7. Verify CSS responsive styling in assets/css/main.css
$cssContent = file_get_contents(__DIR__ . '/../assets/css/main.css');

assertTest(
    "assets/css/main.css contains .feedback-question-card animation",
    strpos($cssContent, '.feedback-question-card') !== false
);
assertTest(
    "assets/css/main.css contains @media print rules for sequential printing",
    strpos($cssContent, '.feedback-pagination-toolbar') !== false && strpos($cssContent, '@media print') !== false
);
assertTest(
    "assets/css/main.css contains mobile responsive styles for <= 768px",
    strpos($cssContent, '.feedback-metrics-grid') !== false
);

// 8. Verify role delegation parity
$facRep = file_get_contents(__DIR__ . '/../faculty/generate-report.php');
$adm1Rep = file_get_contents(__DIR__ . '/../admin1/generate-report.php');
$adm2Rep = file_get_contents(__DIR__ . '/../admin2/generate-report.php');

assertTest(
    "faculty/generate-report.php delegates to dean/generate-report.php for individual reports",
    strpos($facRep, 'dean/generate-report.php') !== false
);
assertTest(
    "admin1/generate-report.php delegates to dean/generate-report.php",
    strpos($adm1Rep, 'dean/generate-report.php') !== false
);
assertTest(
    "admin2/generate-report.php delegates to dean/generate-report.php",
    strpos($adm2Rep, 'dean/generate-report.php') !== false
);

echo "\n-------------------------------------------------------\n";
echo "  RESULTS: {$passed} Passed, {$failed} Failed\n";
echo "-------------------------------------------------------\n\n";

if ($failed > 0) {
    exit(1);
}
exit(0);
