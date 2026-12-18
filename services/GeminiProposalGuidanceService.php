 <?php
    /**
     * services/GeminiProposalGuidanceService.php
     *
     * Service for providing comprehensive AI-assisted proposal guidance for STI-ARMES (Task 15).
     * Reuses Google Gemini API infrastructure to analyze proposal completeness, objective quality,
     * internal consistency, and improvement opportunities before submission.
     *
     * Implements strict user-control principles: recommendations are actionable suggestions that
     * faculty members can review, accept, modify, or dismiss without automatic overwriting.
     */




    class GeminiProposalGuidanceService
    {
        private string $apiKey;

        public function __construct(?string $apiKey = null)
        {
            if ($apiKey !== null && trim($apiKey) !== '') {
                $this->apiKey = trim($apiKey);
            } elseif (function_exists('getGeminiApiKeySecure')) {
                $this->apiKey = getGeminiApiKeySecure();
            } elseif (defined('GEMINI_API_KEY')) {
                $this->apiKey = (string)GEMINI_API_KEY;
            } else {
                $this->apiKey = '';
            }
        }

        /**
         * Generates comprehensive AI proposal guidance for faculty review.
         *
         * @param array $proposal Associative array of proposal input fields.
         * @return array Standardized guidance report.
         */
        public function generateGuidance(array $proposal): array
        {
            if (empty($this->apiKey)) {
                error_log("GeminiProposalGuidanceService: No API Key configured. Using intelligent rule-based guidance.");
                return $this->getFallbackGuidance($proposal);
            }

            $prompt = $this->buildGuidancePrompt($proposal);

            $modelsToTry = [
                'gemini-3.5-flash-lite',
                'gemini-3.1-flash-lite',
                'gemini-flash-latest'
            ];

            $payloadData = [
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $prompt]
                        ]
                    ]
                ],
                'generationConfig' => [
                    'temperature'     => 0.25,
                    'topP'            => 0.85,
                    'maxOutputTokens' => 4000,
                    'responseMimeType' => 'application/json'
                ]
            ];

            $success = false;
            $response = '';
            $httpCode = 0;
            $curlError = '';

            foreach ($modelsToTry as $modelName) {
                $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . $modelName . ':generateContent?key=' . urlencode($this->apiKey);
                $attempt = 0;

                while ($attempt < 1) {
                    $attempt++;
                    $ch = curl_init($url);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                    curl_setopt($ch, CURLOPT_POST, true);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payloadData));
                    curl_setopt($ch, CURLOPT_TIMEOUT, 6);
                    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);

                    // Windows CA Bundle detection
                    if (file_exists('C:/xampp/phpMyAdmin/vendor/composer/ca-bundle/res/cacert.pem')) {
                        curl_setopt($ch, CURLOPT_CAINFO, 'C:/xampp/phpMyAdmin/vendor/composer/ca-bundle/res/cacert.pem');
                        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
                    } elseif (file_exists('C:/xampp/perl/vendor/lib/Mozilla/CA/cacert.pem')) {
                        curl_setopt($ch, CURLOPT_CAINFO, 'C:/xampp/perl/vendor/lib/Mozilla/CA/cacert.pem');
                        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
                    } else {
                        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
                        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
                    }

                    $response = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $curlError = curl_error($ch);
                    @curl_close($ch);

                    if (!$curlError && $httpCode === 200) {
                        $success = true;
                        break 2; // Success! Break both attempt and model loops
                    }

                    // Retry on rate limit or temporary unavailability
                    if ($httpCode === 503 || $httpCode === 429 || (is_string($response) && str_contains($response, 'UNAVAILABLE'))) {
                        if ($attempt < 1) {
                            sleep(2);
                            continue;
                        }
                    }
                    break;
                }
            }

            if (!$success) {
                error_log("GeminiProposalGuidanceService: Gemini API failed across all models (HTTP {$httpCode}, cURL: {$curlError}). Using fallback guidance.");
                return $this->getFallbackGuidance($proposal);
            }

            try {
                $jsonResponse = json_decode($response, true);
                $rawText = '';

                if (isset($jsonResponse['candidates'][0]['content']['parts'])) {
                    foreach ($jsonResponse['candidates'][0]['content']['parts'] as $part) {
                        if (!empty($part['text'])) {
                            $rawText .= $part['text'];
                        }
                    }
                }

                if (empty(trim($rawText))) {
                    return $this->getFallbackGuidance($proposal);
                }

                $cleanedJson = $this->stripMarkdownCodeBlocks($rawText);
                $parsed = json_decode($cleanedJson, true);

                if (!is_array($parsed)) {
                    error_log("GeminiProposalGuidanceService: Failed to parse JSON response: " . substr($cleanedJson, 0, 300));
                    return $this->getFallbackGuidance($proposal);
                }

                return $this->normalizeGuidanceResponse($parsed, $proposal);
            } catch (Exception $e) {
                error_log("GeminiProposalGuidanceService Exception: " . $e->getMessage());
                return $this->getFallbackGuidance($proposal);
            }
        }

        /**
         * Builds structured prompt for proposal guidance.
         */
        private function buildGuidancePrompt(array $proposal): string
        {
            $rawTitle     = trim((string)($proposal['title'] ?? $proposal['activity_title'] ?? $proposal['event_title'] ?? ''));
            $title        = $rawTitle !== '' ? $rawTitle : 'Untitled Proposal';
            $theme        = trim((string)($proposal['theme'] ?? 'None specified'));
            $venue        = trim((string)($proposal['venue'] ?? 'Campus'));
            $venueAddress = trim((string)($proposal['venue_address'] ?? 'Campus premises'));
            $eventDate    = trim((string)($proposal['event_date'] ?? 'Unscheduled'));
            $startTime    = trim((string)($proposal['start_time'] ?? 'N/A'));
            $endTime      = trim((string)($proposal['end_time'] ?? 'N/A'));
            $participants = (int)($proposal['target_participants'] ?? 0);
            $source       = trim((string)($proposal['source'] ?? 'co_curricular'));
            $genObj       = trim((string)($proposal['general_objectives'] ?? ''));
            $specObj      = trim((string)($proposal['specific_objectives'] ?? ''));
            $rationale    = trim((string)($proposal['rationale'] ?? ''));
            $subjects     = trim((string)($proposal['involved_subjects'] ?? ''));

            // Extract materials summary
            $materialsSummary = [];
            if (!empty($proposal['mat_item']) && is_array($proposal['mat_item'])) {
                foreach ($proposal['mat_item'] as $i => $item) {
                    $item = trim((string)$item);
                    if ($item === '') continue;
                    $qty = $proposal['mat_qty'][$i] ?? '1';
                    $cost = $proposal['mat_cost'][$i] ?? '0';
                    $materialsSummary[] = "{$item} (Qty: {$qty}, Est. Cost: ₱{$cost})";
                }
            }
            $materialsStr = !empty($materialsSummary) ? implode(', ', $materialsSummary) : 'No specific materials listed.';

            // Extract schedule / program
            $progSummary = [];
            if (!empty($proposal['prog_segment']) && is_array($proposal['prog_segment'])) {
                foreach ($proposal['prog_segment'] as $i => $seg) {
                    $seg = trim((string)$seg);
                    if ($seg === '') continue;
                    $t = $proposal['prog_time'][$i] ?? '';
                    $progSummary[] = "{$t}: {$seg}";
                }
            }
            $progStr = !empty($progSummary) ? implode('; ', $progSummary) : 'No program sequence specified.';

            // Extract guidelines
            $guidelinesStr = trim((string)($proposal['guidelines_mechanics'] ?? $proposal['guidelines'] ?? 'None specified'));

            // Extract KPIs
            $kpiSummary = [];
            if (!empty($proposal['kpi_indicator']) && is_array($proposal['kpi_indicator'])) {
                foreach ($proposal['kpi_indicator'] as $i => $ind) {
                    $ind = trim((string)$ind);
                    if ($ind === '') continue;
                    $tgt = $proposal['kpi_target'][$i] ?? 'N/A';
                    $kpiSummary[] = "Indicator: {$ind} (Target: {$tgt})";
                }
            }
            $kpiStr = !empty($kpiSummary) ? implode('; ', $kpiSummary) : 'None specified.';

            return <<<PROMPT
You are an expert Academic Activity Advisor for STI College in the Philippines.
Your role is to help a faculty member review and refine their activity proposal BEFORE final submission.
Review the following proposal details thoroughly:

=== PROPOSAL DETAILS ===
- Activity Title: {$title}
- Theme: {$theme}
- Event Schedule: {$eventDate} ({$startTime} to {$endTime})
- Venue: {$venue} ({$venueAddress})
- Target Participants: {$participants} students/participants
- Activity Category: {$source}
- Involved Subjects / Academic Course: {$subjects}
- General Objectives: {$genObj}
- Specific Objectives: {$specObj}
- Rationale / Educational Justification: {$rationale}
- Materials & Budget: {$materialsStr}
- Program / Schedule Sequence: {$progStr}
- Event Guidelines / Mechanics: {$guidelinesStr}
- Key Performance Indicators (KPIs): {$kpiStr}

=== EVALUATION MANDATE ===
Evaluate the proposal across 4 key dimensions:
A. Proposal Completeness: Identify any missing information, empty sections, or unaddressed logistical/budgetary items.
B. Objective Quality: Evaluate whether objectives are clear, understandable, actionable (SMART principles), and clearly aligned with the title.
C. Proposal Consistency: Check logical alignment between title, rationale, objectives, schedule timing, venue, and expected outcomes.
D. Improvement Opportunities: Identify weak descriptions, vague justifications, or areas where adding specific context will improve review approval.

Organize all recommendations into EXACTLY these four categories:
1. "missing_information": Critical or required details that are absent or blank.
2. "needs_improvement": Existing content that requires revision for clarity, measurability, or alignment.
3. "suggested_enhancements": Optional ideas that would elevate the quality, student engagement, or academic rigor.
4. "good_practices": Commendable elements already present in the proposal.

=== CRITICAL CONSTRAINTS ===
- Do NOT invent external institutional facts or non-existent campus requirements.
- Do NOT present your evaluation as an official Dean evaluation score or final approval decision.
- Recommendations must be constructive, professional, and actionable.
- For each recommendation, provide a concrete 'suggested_improvement' text that the faculty member could apply directly if desired.
- Set 'can_auto_apply' to true if the suggestion provides direct text suitable for the 'target_field' (e.g. general_objectives, specific_objectives, rationale, theme, title).

=== OUTPUT SCHEMA ===
Respond STRICTLY with a valid JSON object matching this schema without markdown fences:
{
  "overall_summary": {
    "completeness_assessment": "1-2 sentences assessing completeness.",
    "objectives_alignment": "1-2 sentences on objective clarity and alignment.",
    "consistency_check": "1-2 sentences on internal consistency across schedule, venue, and scope.",
    "missing_critical_info": ["Item 1", "Item 2"],
    "key_recommendations_summary": ["Recommendation 1", "Recommendation 2"]
  },
  "categories": {
    "missing_information": [
      {
        "id": "missing_1",
        "section": "Objectives",
        "target_field": "specific_objectives",
        "issue": "Brief description of the missing item",
        "explanation": "Why this information is necessary for proposal evaluation",
        "suggested_improvement": "Actionable text or recommendation to resolve",
        "priority": "High",
        "can_auto_apply": false
      }
    ],
    "needs_improvement": [
      {
        "id": "improve_1",
        "section": "Objectives",
        "target_field": "general_objectives",
        "issue": "Identified weakness or ambiguity",
        "explanation": "Educational context on why improvement is recommended",
        "suggested_improvement": "Suggested refined objective wording...",
        "priority": "High",
        "can_auto_apply": true
      }
    ],
    "suggested_enhancements": [
      {
        "id": "enhance_1",
        "section": "Event Details",
        "target_field": "theme",
        "issue": "Enhancement opportunity",
        "explanation": "Benefit to student engagement",
        "suggested_improvement": "Suggested theme wording...",
        "priority": "Medium",
        "can_auto_apply": true
      }
    ],
    "good_practices": [
      {
        "id": "good_1",
        "section": "Event Details",
        "target_field": "title",
        "issue": "Clear and descriptive activity title",
        "explanation": "Appropriately establishes the academic theme",
        "suggested_improvement": "Maintain this clarity in promotional materials",
        "priority": "Info",
        "can_auto_apply": false
      }
    ]
  }
}
PROMPT;
        }

        /**
         * Normalizes and validates the Gemini response JSON.
         */
        private function normalizeGuidanceResponse(array $data, array $proposal): array
        {
            $summary = $data['overall_summary'] ?? [];
            $categories = $data['categories'] ?? [];

            $cleanCategories = [
                'missing_information'   => [],
                'needs_improvement'     => [],
                'suggested_enhancements' => [],
                'good_practices'        => []
            ];

            $totalFindings = 0;

            foreach ($cleanCategories as $catKey => &$itemList) {
                $rawList = $categories[$catKey] ?? [];
                if (!is_array($rawList)) continue;

                $itemIdx = 1;
                foreach ($rawList as $item) {
                    if (!is_array($item)) continue;

                    $section = trim((string)($item['section'] ?? 'General'));
                    $targetField = trim((string)($item['target_field'] ?? ''));
                    $issue = trim((string)($item['issue'] ?? 'Observation identified'));
                    $explanation = trim((string)($item['explanation'] ?? ''));
                    $suggested = trim((string)($item['suggested_improvement'] ?? ''));
                    $priority = trim((string)($item['priority'] ?? 'Medium'));
                    if (!in_array($priority, ['High', 'Medium', 'Low', 'Info'], true)) {
                        $priority = 'Medium';
                    }

                    $canAutoApply = !empty($item['can_auto_apply']) && in_array($targetField, ['title', 'theme', 'general_objectives', 'specific_objectives', 'rationale', 'venue'], true) && $suggested !== '';

                    $itemList[] = [
                        'id'                   => "{$catKey}_{$itemIdx}",
                        'section'              => $section,
                        'target_field'         => $targetField,
                        'issue'                => $issue,
                        'explanation'          => $explanation,
                        'suggested_improvement' => $suggested,
                        'priority'             => $priority,
                        'category'             => $catKey,
                        'can_auto_apply'       => $canAutoApply
                    ];
                    $itemIdx++;
                    $totalFindings++;
                }
            }
            unset($itemList);

            // If proposal title was provided, purge any false-positive "missing title" or "title not defined" findings from missing_information
            $rawTitle = trim((string)($proposal['title'] ?? $proposal['activity_title'] ?? $proposal['event_title'] ?? ''));
            if ($rawTitle !== '') {
                $cleanCategories['missing_information'] = array_values(array_filter(
                    $cleanCategories['missing_information'],
                    function ($item) {
                        $f = strtolower($item['target_field'] ?? '');
                        $iss = strtolower($item['issue'] ?? '');
                        if ($f === 'title') return false;
                        if (str_contains($iss, 'title') && (str_contains($iss, 'missing') || str_contains($iss, 'not defined') || str_contains($iss, 'undefined') || str_contains($iss, 'blank'))) {
                            return false;
                        }
                        return true;
                    }
                ));

                $hasTitleGood = false;
                foreach ($cleanCategories['good_practices'] as $gp) {
                    if (($gp['target_field'] ?? '') === 'title' || str_contains(strtolower($gp['issue'] ?? ''), 'title')) {
                        $hasTitleGood = true;
                        break;
                    }
                }
                if (!$hasTitleGood) {
                    $cleanCategories['good_practices'][] = [
                        'id'                   => 'good_title_defined',
                        'section'              => 'Event Details',
                        'target_field'         => 'title',
                        'issue'                => 'Title Defined',
                        'explanation'          => "Activity has a clearly defined title: '{$rawTitle}'.",
                        'suggested_improvement' => 'Maintain consistency with this title across promotional materials and certificates.',
                        'priority'             => 'Info',
                        'can_auto_apply'       => false,
                        'category'             => 'good_practices'
                    ];
                }
            }

            return [
                'overall_summary' => [
                    'completeness_assessment'    => trim((string)($summary['completeness_assessment'] ?? 'Proposal reviewed across completeness criteria.')),
                    'objectives_alignment'       => trim((string)($summary['objectives_alignment'] ?? 'Objectives evaluated for clarity and activity alignment.')),
                    'consistency_check'          => trim((string)($summary['consistency_check'] ?? 'Internal consistency verified across timeline, venue, and outcomes.')),
                    'missing_critical_info'      => is_array($summary['missing_critical_info'] ?? null) ? array_values($summary['missing_critical_info']) : [],
                    'key_recommendations_summary' => is_array($summary['key_recommendations_summary'] ?? null) ? array_values($summary['key_recommendations_summary']) : []
                ],
                'disclaimer'      => 'These AI-generated findings are recommendations to assist faculty in refining proposal quality prior to submission. They do NOT constitute an official Dean review, evaluation score, or approval decision.',
                'categories'      => $cleanCategories,
                'total_findings'  => $totalFindings,
                'is_fallback'     => false
            ];
        }

        /**
         * Intelligent rule-based fallback guidance engine.
         * Evaluates proposal completeness, objectives quality, and consistency offline.
         */
        public function getFallbackGuidance(array $proposal): array
        {
            $rawTitle     = trim((string)($proposal['title'] ?? $proposal['activity_title'] ?? $proposal['event_title'] ?? ''));
            $title        = $rawTitle;
            $theme        = trim((string)($proposal['theme'] ?? ''));
            $venue        = trim((string)($proposal['venue'] ?? ''));
            $date         = trim((string)($proposal['event_date'] ?? ''));
            $startTime    = trim((string)($proposal['start_time'] ?? ''));
            $endTime      = trim((string)($proposal['end_time'] ?? ''));
            $participants = (int)($proposal['target_participants'] ?? 0);
            $genObj       = trim((string)($proposal['general_objectives'] ?? ''));
            $specObj      = trim((string)($proposal['specific_objectives'] ?? ''));
            $rationale    = trim((string)($proposal['rationale'] ?? ''));

            $missingInfo  = [];
            $needsImprove = [];
            $enhancements = [];
            $goodPractices = [];

            $critMissingList = [];
            $recSummaryList  = [];

            // ── 1. Completeness Checks ───────────────────────────────────────────
            if ($title === '') {
                $missingInfo[] = [
                    'id'                   => 'missing_title',
                    'section'              => 'Event Details',
                    'target_field'         => 'title',
                    'issue'                => 'Activity Title is Missing',
                    'explanation'          => 'A clear, descriptive title is required to identify the activity in institutional records and student announcements.',
                    'suggested_improvement' => 'Provide a concise event title reflecting your program scope (e.g., "Web Development Workshop: Building Scalable APIs").',
                    'priority'             => 'High',
                    'category'             => 'missing_information',
                    'can_auto_apply'       => false
                ];
                $critMissingList[] = 'Activity Title';
            }

            if ($genObj === '') {
                $missingInfo[] = [
                    'id'                   => 'missing_gen_obj',
                    'section'              => 'Objectives',
                    'target_field'         => 'general_objectives',
                    'issue'                => 'General Objective is Missing',
                    'explanation'          => 'The proposal lacks an overarching general objective defining the academic purpose of the activity.',
                    'suggested_improvement' => 'To provide participants with practical knowledge and hands-on skills aligned with institutional curriculum competencies.',
                    'priority'             => 'High',
                    'category'             => 'missing_information',
                    'can_auto_apply'       => true
                ];
                $critMissingList[] = 'General Objective';
            }

            if ($specObj === '') {
                $missingInfo[] = [
                    'id'                   => 'missing_spec_obj',
                    'section'              => 'Objectives',
                    'target_field'         => 'specific_objectives',
                    'issue'                => 'Specific Objectives are Missing',
                    'explanation'          => 'Proposals require 3 to 5 actionable specific objectives to establish measurable learning outcomes.',
                    'suggested_improvement' => "1. Identify core industry principles through interactive lecture discussions.\n2. Apply practical tools and methodologies in guided laboratory exercises.\n3. Evaluate participant output through standardized rubric assessments.",
                    'priority'             => 'High',
                    'category'             => 'missing_information',
                    'can_auto_apply'       => true
                ];
                $critMissingList[] = 'Specific Objectives';
            }

            if ($date === '' || $startTime === '' || $endTime === '') {
                $missingInfo[] = [
                    'id'                   => 'missing_schedule',
                    'section'              => 'Event Details',
                    'target_field'         => 'event_date',
                    'issue'                => 'Event Schedule or Time Slot Incomplete',
                    'explanation'          => 'Activity date, start time, and end time are required to perform venue conflict checks.',
                    'suggested_improvement' => 'Select a future event date and defined morning/afternoon time window.',
                    'priority'             => 'High',
                    'category'             => 'missing_information',
                    'can_auto_apply'       => false
                ];
                $critMissingList[] = 'Event Date & Time Schedule';
            }

            if ($venue === '') {
                $missingInfo[] = [
                    'id'                   => 'missing_venue',
                    'section'              => 'Event Details',
                    'target_field'         => 'venue',
                    'issue'                => 'Venue Location is Unspecified',
                    'explanation'          => 'Designating a designated room, laboratory, or virtual platform is required for logistics review.',
                    'suggested_improvement' => 'Specify the campus facility (e.g., "Auditorium" or "IT Laboratory 1") or online platform.',
                    'priority'             => 'High',
                    'category'             => 'missing_information',
                    'can_auto_apply'       => false
                ];
                $critMissingList[] = 'Venue';
            }

            if ($participants <= 0) {
                $missingInfo[] = [
                    'id'                   => 'missing_participants',
                    'section'              => 'Event Details',
                    'target_field'         => 'target_participants',
                    'issue'                => 'Target Participants Count is Missing or Zero',
                    'explanation'          => 'An estimated attendance figure is required for venue capacity and materials planning.',
                    'suggested_improvement' => 'Enter an estimated student participant count matching the target sections.',
                    'priority'             => 'High',
                    'category'             => 'missing_information',
                    'can_auto_apply'       => false
                ];
                $critMissingList[] = 'Target Participants Count';
            }

            // ── 2. Quality and Improvement Checks ────────────────────────────────
            if ($genObj !== '' && str_word_count($genObj) < 6) {
                $needsImprove[] = [
                    'id'                   => 'improve_gen_obj_short',
                    'section'              => 'Objectives',
                    'target_field'         => 'general_objectives',
                    'issue'                => 'General Objective is Too Brief',
                    'explanation'          => 'The current general objective is very short and would benefit from expressing the expected transformation or learning outcome.',
                    'suggested_improvement' => 'Expand the general objective to state what knowledge or competency participants will gain (e.g., "To equip participants with foundational knowledge and applied skills in...").',
                    'priority'             => 'Medium',
                    'category'             => 'needs_improvement',
                    'can_auto_apply'       => false
                ];
                $recSummaryList[] = 'Expand General Objective to articulate student learning outcomes.';
            }

            if ($specObj !== '') {
                $lines = array_filter(array_map('trim', explode("\n", $specObj)));
                if (count($lines) < 2) {
                    $needsImprove[] = [
                        'id'                   => 'improve_spec_obj_few',
                        'section'              => 'Objectives',
                        'target_field'         => 'specific_objectives',
                        'issue'                => 'Fewer than Three Specific Objectives',
                        'explanation'          => 'Institutional guidelines recommend 3 to 5 distinct specific objectives covering cognitive, psychomotor, or affective domains.',
                        'suggested_improvement' => "1. Understand core concepts and theoretical foundations.\n2. Demonstrate technical execution in practical exercises.\n3. Collaborate effectively with peer teams on deliverables.",
                        'priority'             => 'Medium',
                        'category'             => 'needs_improvement',
                        'can_auto_apply'       => true
                    ];
                    $recSummaryList[] = 'Provide at least 3 distinct specific objectives.';
                }
            }

            if ($rationale === '') {
                $needsImprove[] = [
                    'id'                   => 'missing_rationale',
                    'section'              => 'Objectives',
                    'target_field'         => 'rationale',
                    'issue'                => 'Academic Rationale is Empty',
                    'explanation'          => 'Providing an educational rationale demonstrates why this activity is important to student development and program objectives.',
                    'suggested_improvement' => 'This activity addresses industry demands and enhances practical skills complementary to standard classroom lectures.',
                    'priority'             => 'Medium',
                    'category'             => 'needs_improvement',
                    'can_auto_apply'       => true
                ];
                $recSummaryList[] = 'Add an educational rationale to justify activity relevance.';
            } elseif (str_word_count($rationale) < 15) {
                $needsImprove[] = [
                    'id'                   => 'improve_rationale_short',
                    'section'              => 'Objectives',
                    'target_field'         => 'rationale',
                    'issue'                => 'Rationale Lacks Sufficient Depth',
                    'explanation'          => 'The academic justification is brief. Elaborating on industry trends or student needs strengthens proposal approval prospects.',
                    'suggested_improvement' => $rationale . ' This initiative directly reinforces institutional graduate attributes by bridging academic theory with real-world application.',
                    'priority'             => 'Low',
                    'category'             => 'needs_improvement',
                    'can_auto_apply'       => true
                ];
            }

            // ── 3. Consistency Checks ───────────────────────────────────────────
            if ($startTime !== '' && $endTime !== '') {
                $startSec = strtotime("1970-01-01 {$startTime}");
                $endSec = strtotime("1970-01-01 {$endTime}");
                if ($endSec <= $startSec) {
                    $needsImprove[] = [
                        'id'                   => 'inconsistent_time',
                        'section'              => 'Event Details',
                        'target_field'         => 'end_time',
                        'issue'                => 'End Time is Earlier than or Equal to Start Time',
                        'explanation'          => 'Event schedule times are chronologically inconsistent. Overnight activities are not supported.',
                        'suggested_improvement' => 'Adjust the end time to occur after the start time.',
                        'priority'             => 'High',
                        'category'             => 'needs_improvement',
                        'can_auto_apply'       => false
                    ];
                    $recSummaryList[] = 'Resolve chronological schedule time conflict.';
                }
            }

            // ── 4. Suggested Enhancements ───────────────────────────────────────
            if ($theme === '') {
                $enhancements[] = [
                    'id'                   => 'enhance_theme',
                    'section'              => 'Event Details',
                    'target_field'         => 'theme',
                    'issue'                => 'Add an Engaging Activity Theme',
                    'explanation'          => 'A creative theme enhances event identity, branding, and promotional materials.',
                    'suggested_improvement' => !empty($title) ? "Empowering Innovation: {$title}" : 'Igniting Excellence: Empowering Next-Generation Leaders',
                    'priority'             => 'Low',
                    'category'             => 'suggested_enhancements',
                    'can_auto_apply'       => true
                ];
            }

            $enhancements[] = [
                'id'                   => 'enhance_rubrics',
                'section'              => 'Evaluation & KPI',
                'target_field'         => 'kpi_indicator',
                'issue'                => 'Define Measurable Success Metrics',
                'explanation'          => 'Pairing student satisfaction targets (e.g., >= 85% Good/Excellent) with attendance verification ensures robust post-event reporting.',
                'suggested_improvement' => 'Include both quantitative attendance verification and student learning satisfaction surveys in your KPI section.',
                'priority'             => 'Low',
                'category'             => 'suggested_enhancements',
                'can_auto_apply'       => false
            ];

            // ── 5. Good Practices Already Present ───────────────────────────────
            if ($title !== '') {
                $goodPractices[] = [
                    'id'                   => 'good_title',
                    'section'              => 'Event Details',
                    'target_field'         => 'title',
                    'issue'                => 'Title Defined',
                    'explanation'          => "Activity has an identified title: '{$title}'.",
                    'suggested_improvement' => 'Maintain consistency with this title across promotional materials and certificates.',
                    'priority'             => 'Info',
                    'category'             => 'good_practices',
                    'can_auto_apply'       => false
                ];
            }

            if ($genObj !== '' && str_word_count($genObj) >= 10) {
                $goodPractices[] = [
                    'id'                   => 'good_gen_obj',
                    'section'              => 'Objectives',
                    'target_field'         => 'general_objectives',
                    'issue'                => 'Substantive General Objective',
                    'explanation'          => 'The overarching objective outlines a clear academic purpose.',
                    'suggested_improvement' => 'Ensure program activities directly contribute to this stated goal.',
                    'priority'             => 'Info',
                    'category'             => 'good_practices',
                    'can_auto_apply'       => false
                ];
            }

            if ($participants > 0) {
                $goodPractices[] = [
                    'id'                   => 'good_participants',
                    'section'              => 'Event Details',
                    'target_field'         => 'target_participants',
                    'issue'                => 'Target Audience Defined',
                    'explanation'          => "Estimated attendance is defined at {$participants} participants.",
                    'suggested_improvement' => 'Ensure venue layout and seating accommodate this expected capacity.',
                    'priority'             => 'Info',
                    'category'             => 'good_practices',
                    'can_auto_apply'       => false
                ];
            }

            $compAssessment = empty($critMissingList)
                ? 'All critical required proposal fields are present.'
                : 'Proposal requires attention for missing required fields: ' . implode(', ', $critMissingList) . '.';

            $objAssessment = ($genObj !== '' && $specObj !== '')
                ? 'Objectives are articulated with clear educational focus.'
                : 'Objectives section requires completion to define learning targets.';

            $constCheck = 'Internal alignment between schedule, venue, and scope is maintained.';

            $total = count($missingInfo) + count($needsImprove) + count($enhancements) + count($goodPractices);

            return [
                'overall_summary' => [
                    'completeness_assessment'    => $compAssessment,
                    'objectives_alignment'       => $objAssessment,
                    'consistency_check'          => $constCheck,
                    'missing_critical_info'      => $critMissingList,
                    'key_recommendations_summary' => !empty($recSummaryList) ? $recSummaryList : ['Finalize logistics and review KPI survey indicators.']
                ],
                'disclaimer'      => 'These AI-generated findings are recommendations to assist faculty in refining proposal quality prior to submission. They do NOT constitute an official Dean review, evaluation score, or approval decision.',
                'categories'      => [
                    'missing_information'   => $missingInfo,
                    'needs_improvement'     => $needsImprove,
                    'suggested_enhancements' => $enhancements,
                    'good_practices'        => $goodPractices
                ],
                'total_findings'  => $total,
                'is_fallback'     => true
            ];
        }

        /**
         * Generates structured AI suggestions for the 8 proposal sections.
         *
         * @param array $proposal Proposal context (title, theme, venue, date, etc.).
         * @param array $sections Array of section keys to generate.
         * @return array Associative array of section suggestions.
         */
        public function generateProposalSections(array $proposal, array $sections): array
        {
            if (empty($this->apiKey)) {
                return $this->getFallbackSectionSuggestions($proposal, $sections);
            }

            $rawTitle     = trim((string)($proposal['title'] ?? $proposal['activity_title'] ?? $proposal['event_title'] ?? ''));
            $title        = $rawTitle !== '' ? $rawTitle : 'Academic Activity';
            $theme        = trim((string)($proposal['theme'] ?? ''));
            $source       = trim((string)($proposal['source'] ?? 'Co-Curricular'));
            $venue        = trim((string)($proposal['venue'] ?? 'Campus Premises'));
            $venueAddress = trim((string)($proposal['venue_address'] ?? 'Campus premises'));
            $date         = trim((string)($proposal['event_date'] ?? date('Y-m-d', strtotime('+7 days'))));
            $rawStart     = trim((string)($proposal['start_time'] ?? ''));
            $startTime    = ($rawStart !== '') ? $rawStart : '08:30';
            $rawEnd       = trim((string)($proposal['end_time'] ?? ''));
            $endTime      = ($rawEnd !== '') ? $rawEnd : '16:30';
            $start12      = function_exists('formatStandardTime') ? formatStandardTime($startTime) : $startTime;
            $end12        = function_exists('formatStandardTime') ? formatStandardTime($endTime) : $endTime;
            if ($start12 === '—' || $start12 === '') $start12 = '08:30 AM';
            if ($end12 === '—' || $end12 === '') $end12 = '04:30 PM';
            $participants = max((int)($proposal['target_participants'] ?? 50), 10);
            $subjects     = trim((string)($proposal['involved_subjects'] ?? ''));
            $genObj       = trim((string)($proposal['general_objectives'] ?? ''));
            $specObj      = trim((string)($proposal['specific_objectives'] ?? ''));
            $rationale    = trim((string)($proposal['rationale'] ?? ''));

            $sectionsListStr = implode(', ', $sections);
            $prompt = <<<PROMPT
You are an expert Academic Advisor for STI College in the Philippines.
Generate realistic, detailed, high-quality proposal content based strictly on the following Step 1 event details and context:

=== EVENT DETAILS (STEP 1 CONTEXT) ===
- Activity Title: "{$title}"
- Theme: "{$theme}"
- Category / Source: {$source}
- Scheduled Date: {$date}
- Event Schedule: {$start12} to {$end12} ({$startTime} to {$endTime})
- Venue: {$venue} ({$venueAddress})
- Target Participants: {$participants} attendees
- Involved Subjects / Academic Course: {$subjects}
- Stated Context Objectives (Formulated in Step 2):
  * General Objective: {$genObj}
  * Specific Objectives: {$specObj}

=== CRITICAL GENERATION RULES ===
1. DO NOT generate, modify, or suggest the Activity Title. The title is manually entered by faculty and strictly protected.
2. DO NOT generate Objectives. General and Specific Objectives are already formulated automatically in Step 2.
3. Every suggestion across all requested sections must be realistic, non-boilerplate, and directly tailored to the Step 1 event details (Venue: {$venue}, Timing: {$start12}-{$end12}, Headcount: {$participants} participants, Category: {$source}, Theme: "{$theme}").
4. Evaluation & KPI indicators and methods must directly evaluate the accomplishment of the activity title, theme, and stated objectives.
5. Generate content ONLY for the following requested sections: {$sectionsListStr}.
6. For the "materials" section: Each item MUST have "provider" set strictly to either "in_house" (for school equipment/facilities, lab items, projectors; rate=0.00, cost=0.00, unit="fixed") or "rental" (for external suppliers/rentals, printing, tokens, rented AV; provide realistic numeric rate in PHP, unit as "per_hour", "per_day", or "fixed", and cost = qty * rate). DO NOT invent arbitrary supplier strings for "provider".
7. For the "schedule" section (Program Flow): It MUST strictly be a JSON array of 4 to 8 sequential event segments spanning chronologically from event start ({$start12}) to end ({$end12}). Each segment object MUST have:
   - "time": Time string in standard 12-hour format with AM/PM (e.g. "{$start12}", "10:00 AM", "01:30 PM", "{$end12}").
   - "segment": Program segment title (e.g. "Ingress & Registration", "Opening Ceremonies & Invocation", "Welcome Remarks", "Keynote Session", "Interactive Workshop / Activity", "Open Forum & Q&A", "Awarding & Closing Remarks").
   - "desc": Concise 1-sentence description of what takes place during this segment.
   - "pic": Person, committee, or speaker in-charge (e.g. "Registration Committee", "Emcee / Moderator", "Resource Speaker", "Program Head").
   DO NOT nest "schedule" inside an object, and DO NOT use alternate key names.

Return STRICTLY a valid JSON object without markdown fences matching this schema for the requested sections:
{
  "materials": [
    { "item": "Sound System & Microphones", "desc": "Wireless mics & PA mixer", "qty": 1, "provider": "in_house", "unit": "fixed", "rate": 0.00, "cost": 0.00 },
    { "item": "Event Stage Backdrop / Tarpaulin", "desc": "8x5 ft custom printed event backdrop", "qty": 1, "provider": "rental", "unit": "fixed", "rate": 750.00, "cost": 750.00 }
  ],
  "floor_plan": {
    "notes": "Comprehensive layout description detailing stage, seating rows, aisle widths, exits, and registration for {$venue}."
  },
  "people": [
    { "role": "Emcee", "person": "Faculty Host", "type": "Faculty" }
  ],
  "schedule": [
    { "time": "{$start12}", "segment": "Participant Ingress & Registration", "desc": "Participant QR attendance check-in and kit distribution", "pic": "Registration Committee" },
    { "time": "09:00 AM", "segment": "Opening Ceremonies & Invocation", "desc": "National Anthem, STI Hymn, and Opening Prayer", "pic": "Emcee" },
    { "time": "09:30 AM", "segment": "Keynote Lecture & Core Activity", "desc": "Principal presentation and interactive session aligned with {$title}", "pic": "Resource Speaker" },
    { "time": "{$end12}", "segment": "Awarding & Evaluation", "desc": "Distribution of certificates and digital evaluation survey completion", "pic": "Documentation Lead" }
  ],
  "guidelines": {
    "mechanics": "Detailed event rules and attendance guidelines...",
    "criteria": "Judging or performance evaluation criteria...",
    "scoring": "Scoring system breakdown...",
    "regular_awards": "1. Champion / 1st Place\n2. 1st Runner-Up\n3. 2nd Runner-Up",
    "awards": "Recognitions and certificates..."
  },
  "faculty_tasks": [
    { "task": "Specific task", "contribution": "Deliverable", "role": "Faculty Role", "due_date": "{$date}" }
  ],
  "evaluation_kpi": [
    { "indicator": "Evaluation indicator aligned with {$title}", "target": "Measurable target", "method": "Evaluation method" }
  ]
}
PROMPT;

            $modelsToTry = [
                'gemini-3.5-flash-lite',
                'gemini-3.1-flash-lite',
                'gemini-flash-latest'
            ];

            $payloadData = [
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $prompt]
                        ]
                    ]
                ],
                'generationConfig' => [
                    'temperature'     => 0.35,
                    'topP'            => 0.85,
                    'maxOutputTokens' => 4000,
                    'responseMimeType' => 'application/json'
                ]
            ];

            $success = false;
            $response = '';
            foreach ($modelsToTry as $modelName) {
                $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . $modelName . ':generateContent?key=' . urlencode($this->apiKey);
                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payloadData));
                curl_setopt($ch, CURLOPT_TIMEOUT, 6);
                curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);

                if (file_exists('C:/xampp/phpMyAdmin/vendor/composer/ca-bundle/res/cacert.pem')) {
                    curl_setopt($ch, CURLOPT_CAINFO, 'C:/xampp/phpMyAdmin/vendor/composer/ca-bundle/res/cacert.pem');
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
                } else {
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
                }

                $response = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                @curl_close($ch);

                if (!$curlError && $httpCode === 200) {
                    $success = true;
                    break;
                }
            }

            if (!$success) {
                return $this->getFallbackSectionSuggestions($proposal, $sections);
            }

            $jsonResponse = json_decode($response, true);
            $rawText = '';
            if (isset($jsonResponse['candidates'][0]['content']['parts'])) {
                foreach ($jsonResponse['candidates'][0]['content']['parts'] as $part) {
                    if (!empty($part['text'])) {
                        $rawText .= $part['text'];
                    }
                }
            }

            if (empty(trim($rawText))) {
                return $this->getFallbackSectionSuggestions($proposal, $sections);
            }

            $cleanedJson = $this->stripMarkdownCodeBlocks($rawText);
            $parsed = json_decode($cleanedJson, true);
            if (!is_array($parsed)) {
                return $this->getFallbackSectionSuggestions($proposal, $sections);
            }

            // Check top-level aliases for schedule if missing or empty
            if (!isset($parsed['schedule']) || empty($parsed['schedule'])) {
                $scheduleAliases = ['program', 'program_flow', 'program_sequence', 'agenda', 'timeline', 'event_schedule', 'schedule_flow', 'flow'];
                foreach ($scheduleAliases as $alias) {
                    if (isset($parsed[$alias]) && !empty($parsed[$alias])) {
                        $parsed['schedule'] = $parsed[$alias];
                        break;
                    }
                }
            }

            $fallback = $this->getFallbackSectionSuggestions($proposal, $sections);
            foreach ($sections as $sec) {
                if ($sec === 'schedule') {
                    $parsed['schedule'] = $this->normalizeScheduleSection($parsed['schedule'] ?? null, $fallback['schedule'] ?? []);
                } elseif (!isset($parsed[$sec]) || empty($parsed[$sec])) {
                    $parsed[$sec] = $fallback[$sec] ?? [];
                }
            }

            // Ensure guidelines has both regular_awards and special_awards populated
            if (isset($parsed['guidelines']) && is_array($parsed['guidelines'])) {
                if (empty($parsed['guidelines']['regular_awards'])) {
                    $parsed['guidelines']['regular_awards'] = $fallback['guidelines']['regular_awards'] ?? "1. Champion / 1st Place\n2. 1st Runner-Up\n3. 2nd Runner-Up";
                }
                if (empty($parsed['guidelines']['awards']) && empty($parsed['guidelines']['special_awards'])) {
                    $parsed['guidelines']['awards'] = $fallback['guidelines']['awards'] ?? "Certificate of Active Participation; Certificate of Recognition";
                }
            }

            // Normalize materials items to guarantee valid provider ('in_house' vs 'rental'), unit, rate, and cost
            if (isset($parsed['materials']) && is_array($parsed['materials'])) {
                foreach ($parsed['materials'] as &$m) {
                    if (!is_array($m)) continue;
                    $rawProv = strtolower(trim((string)($m['provider'] ?? '')));
                    $costNum = (float)($m['cost'] ?? 0);
                    $rateNum = isset($m['rate']) ? (float)$m['rate'] : $costNum;
                    $qtyNum = max(1, (int)($m['qty'] ?? 1));

                    $isRental = ($rawProv === 'rental')
                        || strpos($rawProv, 'rental') !== false
                        || strpos($rawProv, 'supplier') !== false
                        || strpos($rawProv, 'external') !== false
                        || strpos($rawProv, 'vendor') !== false
                        || ($rateNum > 0 && strpos($rawProv, 'in_house') === false && strpos($rawProv, 'school') === false && strpos($rawProv, 'internal') === false);

                    $m['provider'] = $isRental ? 'rental' : 'in_house';
                    $m['unit'] = in_array($m['unit'] ?? '', ['per_hour', 'per_day', 'fixed'], true) ? $m['unit'] : 'fixed';
                    $m['rate'] = $isRental ? ($rateNum > 0 ? $rateNum : round($costNum / $qtyNum, 2)) : 0.00;
                    $m['cost'] = $isRental ? ($costNum > 0 ? $costNum : round($m['rate'] * $qtyNum, 2)) : 0.00;
                }
                unset($m);
            }

            // Strictly filter returned suggestions to only requested sections
            $filtered = [];
            foreach ($sections as $sec) {
                if (isset($parsed[$sec]) && !empty($parsed[$sec])) {
                    $filtered[$sec] = $parsed[$sec];
                } elseif (isset($fallback[$sec])) {
                    $filtered[$sec] = $fallback[$sec];
                }
            }

            return $filtered;
        }

        /**
         * Normalizes schedule / program flow data from Gemini or fallback to guarantee
         * a clean, non-empty indexed array of sequential segments.
         */
        private function normalizeScheduleSection(mixed $rawSchedule, array $fallbackSchedule): array
        {
            $items = [];
            
            // 1. If wrapped inside an associative array / object, extract the nested list
            if (is_array($rawSchedule)) {
                if (array_is_list($rawSchedule) || isset($rawSchedule[0])) {
                    $items = $rawSchedule;
                } else {
                    $possibleKeys = ['program', 'program_flow', 'program_sequence', 'segments', 'items', 'timeline', 'agenda', 'schedule', 'flow', 'rows', 'events', 'activities'];
                    foreach ($possibleKeys as $pk) {
                        if (isset($rawSchedule[$pk]) && is_array($rawSchedule[$pk])) {
                            $items = $rawSchedule[$pk];
                            break;
                        }
                    }
                    if (empty($items) && isset($rawSchedule['morning']) && is_array($rawSchedule['morning'])) {
                        $items = array_merge($rawSchedule['morning'], is_array($rawSchedule['afternoon'] ?? null) ? $rawSchedule['afternoon'] : []);
                    }
                }
            }

            // 2. Normalize individual row keys and formats
            $normalized = [];
            if (!empty($items) && is_array($items)) {
                foreach ($items as $it) {
                    if (!is_array($it)) continue;
                    
                    $segment = trim((string)(
                        $it['segment'] 
                        ?? $it['activity'] 
                        ?? $it['title'] 
                        ?? $it['name'] 
                        ?? $it['session'] 
                        ?? $it['topic'] 
                        ?? $it['event'] 
                        ?? ''
                    ));
                    $desc = trim((string)(
                        $it['desc'] 
                        ?? $it['description'] 
                        ?? $it['details'] 
                        ?? $it['overview'] 
                        ?? $it['notes'] 
                        ?? ''
                    ));
                    $pic = trim((string)(
                        $it['pic'] 
                        ?? $it['person'] 
                        ?? $it['person_ic'] 
                        ?? $it['person_in_charge'] 
                        ?? $it['in_charge'] 
                        ?? $it['speaker'] 
                        ?? $it['lead'] 
                        ?? $it['facilitator'] 
                        ?? $it['assigned_to'] 
                        ?? 'Organizing Committee'
                    ));
                    $rawTime = trim((string)(
                        $it['time'] 
                        ?? $it['time_slot'] 
                        ?? $it['start_time'] 
                        ?? $it['schedule'] 
                        ?? ''
                    ));

                    // If both segment and desc are empty, ignore this row
                    if ($segment === '' && $desc === '') {
                        continue;
                    }

                    // Format time into clean single start time (standard 12-hour AM/PM string)
                    $time = '';
                    if ($rawTime !== '') {
                        if (preg_match('/(\d{1,2}:\d{2}(?::\d{2})?\s*(?:AM|PM)?)/i', $rawTime, $tm)) {
                            $token = trim($tm[1]);
                            $ts = strtotime($token);
                            if ($ts !== false) {
                                $time = date('g:i A', $ts);
                            }
                        }
                        if ($time === '' && function_exists('formatStandardTimeSlot')) {
                            $fmt = formatStandardTimeSlot($rawTime);
                            if (preg_match('/^\d{1,2}:\d{2}\s*(?:AM|PM)$/i', $fmt)) {
                                $time = $fmt;
                            }
                        }
                    }
                    if ($time === '' || $time === '—') {
                        $idx = count($normalized);
                        $fbRow = $fallbackSchedule[$idx] ?? null;
                        if ($fbRow && !empty($fbRow['time'])) {
                            $time = $fbRow['time'];
                        } else {
                            $slotMins = min(23 * 60 + 30, (8 * 60 + 30) + ($idx * 30));
                            $time = date('g:i A', mktime(intdiv($slotMins, 60), $slotMins % 60, 0));
                        }
                    }

                    $normalized[] = [
                        'time'    => $time,
                        'segment' => $segment !== '' ? $segment : 'Activity Session',
                        'desc'    => $desc !== '' ? $desc : 'Program execution and participation',
                        'pic'     => $pic !== '' ? $pic : 'Organizing Committee'
                    ];
                }
            }

            // 3. If normalized list has fewer than 2 valid rows, use fallback schedule
            if (count($normalized) < 2) {
                return $fallbackSchedule;
            }

            return $normalized;
        }

        /**
         * Fallback section suggestions based on activity title and context.
         */
        public function getFallbackSectionSuggestions(array $proposal, array $sections): array
        {
            $rawTitle     = trim((string)($proposal['title'] ?? $proposal['activity_title'] ?? $proposal['event_title'] ?? ''));
            $title        = $rawTitle !== '' ? $rawTitle : 'Student Academic Activity';
            $theme        = trim((string)($proposal['theme'] ?? 'Excellence in Action'));
            $source       = trim((string)($proposal['source'] ?? 'Co-Curricular'));
            $venue        = trim((string)($proposal['venue'] ?? 'STI College Campus'));
            $venueAddress = trim((string)($proposal['venue_address'] ?? 'Campus premises'));
            $participants = max((int)($proposal['target_participants'] ?? 50), 10);
            $date         = trim((string)($proposal['event_date'] ?? date('Y-m-d', strtotime('+14 days'))));
            $rawStart     = trim((string)($proposal['start_time'] ?? ''));
            $startTime    = ($rawStart !== '') ? $rawStart : '08:30';
            $rawEnd       = trim((string)($proposal['end_time'] ?? ''));
            $endTime      = ($rawEnd !== '') ? $rawEnd : '16:30';
            $subjects     = !empty($proposal['involved_subjects']) ? trim((string)$proposal['involved_subjects']) : 'Major Academic Courses & General Education';

            $startMin = function_exists('parseTimeToMinutes') ? parseTimeToMinutes($startTime) : null;
            $endMin   = function_exists('parseTimeToMinutes') ? parseTimeToMinutes($endTime) : null;
            if ($startMin === null) $startMin = 8 * 60 + 30; // 08:30 AM
            if ($endMin === null || $endMin <= $startMin) $endMin = max($startMin + 180, 16 * 60 + 30); // 16:30 PM

            $duration = $endMin - $startMin;
            $t0 = $startMin;
            $t1 = $startMin + min(30, max(15, (int)($duration * 0.15)));
            $t2 = $startMin + min(60, max(30, (int)($duration * 0.25)));
            $t3 = $startMin + min(120, max(60, (int)($duration * 0.45)));
            $t4 = max($t3 + 30, $endMin - 45);
            $t5 = max($t4 + 15, $endMin - 15);

            $fmtMin = function(int $mins): string {
                $h = intdiv($mins, 60);
                $m = $mins % 60;
                $mer = ($h >= 12) ? 'PM' : 'AM';
                $h12 = $h % 12;
                if ($h12 === 0) $h12 = 12;
                return sprintf('%d:%02d %s', $h12, $m, $mer);
            };

            $allSuggestions = [
                'materials' => [
                    [
                        'item'     => 'Wireless Microphones & PA Audio System',
                        'desc'     => 'Dual wireless microphones with PA amplifier and receiver',
                        'qty'      => 2,
                        'provider' => 'in_house',
                        'unit'     => 'fixed',
                        'rate'     => 0.00,
                        'cost'     => 0.00
                    ],
                    [
                        'item'     => 'High-Definition Projector & Projection Screen',
                        'desc'     => 'HDMI 1080p presentation display for keynote speakers',
                        'qty'      => 1,
                        'provider' => 'in_house',
                        'unit'     => 'fixed',
                        'rate'     => 0.00,
                        'cost'     => 0.00
                    ],
                    [
                        'item'     => 'Certificate of Participation & Recognition',
                        'desc'     => 'Premium parchment certificate board with embossed STI seal',
                        'qty'      => $participants,
                        'provider' => 'rental',
                        'unit'     => 'fixed',
                        'rate'     => 15.00,
                        'cost'     => round($participants * 15.00, 2)
                    ],
                    [
                        'item'     => 'Event Stage Backdrop / Tarpaulin',
                        'desc'     => '8x5 ft official event banner featuring event theme and branding',
                        'qty'      => 1,
                        'provider' => 'rental',
                        'unit'     => 'fixed',
                        'rate'     => 750.00,
                        'cost'     => 750.00
                    ],
                    [
                        'item'     => 'Tokens of Appreciation for Guest Speakers',
                        'desc'     => 'Plaque or customized institutional token for resource speakers',
                        'qty'      => 2,
                        'provider' => 'rental',
                        'unit'     => 'fixed',
                        'rate'     => 300.00,
                        'cost'     => 600.00
                    ]
                ],
                'floor_plan' => [
                    'notes' => "Front stage positioned centrally at {$venue} with presentation podium, display screen, and PA monitor speakers. Theater seating configured for {$participants} participants with clear 1.5-meter central and side aisles leading to designated emergency exits. Attendance registration desk positioned at the main entrance foyer with technical control booth at the rear."
                ],
                'people' => [
                    ['role' => 'Emcee', 'person' => 'Assigned Faculty Moderator', 'type' => 'Faculty'],
                    ['role' => 'Floor Director', 'person' => 'Lead Event Coordinator', 'type' => 'Faculty'],
                    ['role' => 'Usher', 'person' => 'Student Volunteers (3)', 'type' => 'Student'],
                    ['role' => 'Technical Specialist', 'person' => 'Campus IT Specialist', 'type' => 'Staff'],
                    ['role' => 'Medic', 'person' => 'Campus Health Clinic Personnel', 'type' => 'Staff']
                ],
                'schedule' => [
                    ['time' => $fmtMin($t0), 'segment' => 'Participant Ingress & Registration', 'desc' => 'Participant QR check-in and activity kit distribution at ' . $venue, 'pic' => 'Registration Committee'],
                    ['time' => $fmtMin($t1), 'segment' => 'Opening Ceremonies & Invocation', 'desc' => 'National Anthem, STI Hymn, and Opening Prayer', 'pic' => 'Emcee'],
                    ['time' => $fmtMin($t2), 'segment' => 'Welcome Address & Orientation', 'desc' => "Briefing on event themes and expectations: {$theme}", 'pic' => 'Program Head / Dean'],
                    ['time' => $fmtMin($t3), 'segment' => 'Keynote Presentation & Core Workshop', 'desc' => "Interactive session covering principal topics and hands-on case studies for {$title}", 'pic' => 'Resource Speaker'],
                    ['time' => $fmtMin($t4), 'segment' => 'Open Forum & Synthesis', 'desc' => 'Interactive Q&A session and reflection on key takeaways', 'pic' => 'Moderator'],
                    ['time' => $fmtMin($t5), 'segment' => 'Awarding & Evaluation', 'desc' => 'Presentation of certificates and digital QR evaluation survey', 'pic' => 'Documentation Lead']
                ],
                'guidelines' => [
                    'mechanics' => "1. All {$participants} registered students must wear their valid STI ID and prescribed uniform/attire.\n2. Participants are required to attend all scheduled segments at {$venue} and actively participate in group discussions.\n3. Mobile devices must remain on silent mode throughout all speaker sessions.\n4. Accomplishing the digital evaluation survey is a prerequisite for certificate issuance.",
                    'criteria'  => "1. Active Participation & Punctuality: 25%\n2. Quality of Workshop Output / Demonstration: 40%\n3. Collaborative Engagement & Decorum: 20%\n4. Post-Activity Reflection & Assessment: 15%",
                    'scoring'   => "100-Point Performance Rubric evaluated by designated faculty moderators.",
                    'regular_awards' => "1. Champion / 1st Place\n2. 1st Runner-Up\n3. 2nd Runner-Up",
                    'awards'    => "Certificate of Active Participation for all qualified attendees; Certificate of Recognition for outstanding student outputs."
                ],
                'faculty_tasks' => [
                    ['task' => 'Program & Resource Speaker Management', 'contribution' => 'Coordinate with speaker and oversee timeline flow', 'role' => 'Program Coordinator', 'due_date' => date('Y-m-d', strtotime($date . ' -1 day'))],
                    ['task' => 'Logistics & Venue Setup', 'contribution' => "Verify audio-visual equipment and theater seating for {$participants} attendees at {$venue}", 'role' => 'Logistics Lead', 'due_date' => date('Y-m-d', strtotime($date . ' -2 days'))],
                    ['task' => 'Evaluation Analytics & Documentation', 'contribution' => 'Administer QR evaluation survey and compile post-event KPI metrics', 'role' => 'Evaluation Officer', 'due_date' => date('Y-m-d', strtotime($date . ' +1 day'))]
                ],
                'evaluation_kpi' => [
                    ['indicator' => "Participant Turnout for {$title}", 'target' => "Minimum 85% of {$participants} targeted attendees", 'method' => 'Digital Attendance Log'],
                    ['indicator' => 'Student Satisfaction Score', 'target' => 'At least 4.20 out of 5.00 overall rating', 'method' => 'Post-Activity Evaluation Survey'],
                    ['indicator' => 'Core Competency Mastery', 'target' => '80% of participants pass the reflection assessment', 'method' => 'Output Rubric Assessment']
                ]
            ];

            $result = [];
            foreach ($sections as $sec) {
                if (isset($allSuggestions[$sec])) {
                    $result[$sec] = $allSuggestions[$sec];
                }
            }
            return $result;
        }

        /**
         * Strips ```json ... ``` code fences from Gemini responses.
         */
        private function stripMarkdownCodeBlocks(string $text): string
        {
            $text = trim($text);
            if (str_starts_with($text, '```json')) {
                $text = substr($text, 7);
            } elseif (str_starts_with($text, '```')) {
                $text = substr($text, 3);
            }
            if (str_ends_with($text, '```')) {
                $text = substr($text, 0, -3);
            }
            return trim($text);
        }
    }
