<?php
/**
 * evaluate.php
 *
 * Panel 1 Module 5.1 & 5.2: Built-In QR Code & Link-Based Participant Feedback Portal.
 * Allows event attendees and stakeholders to evaluate an activity after completion,
 * measuring Event Success, Speaker Effectiveness, Logistics, Overall Satisfaction,
 * and activity-specific stakeholder evaluation questions, saving directly to `kpi_evaluations`.
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/QrCodeService.php';

$db = getDB();
$activityId = (int)($_GET['activity_id'] ?? $_POST['activity_id'] ?? 0);
if ($activityId <= 0) {
    $activityId = (int)$db->query("SELECT id FROM activities WHERE status IN ('approved', 'completed') ORDER BY id DESC LIMIT 1")->fetchColumn();
}

$stmt = $db->prepare("SELECT a.*, u.name AS faculty_name, u.department AS faculty_dept FROM activities a LEFT JOIN users u ON a.faculty_id = u.id WHERE a.id = ? LIMIT 1");
$stmt->execute([$activityId]);
$activity = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$activity) {
    http_response_code(404);
    die('Activity not found.');
}

// Parse custom stakeholder questions or default 4 core dimensions (Event Success, Speaker Effectiveness, Logistics, Overall Satisfaction)
$customQuestions = !empty($activity['evaluation_questions']) ? (json_decode($activity['evaluation_questions'], true) ?: []) : [];
$coreRatingItems = [
    ['id' => 'core_event_success',         'question' => 'Event Success & Achievement of Stated Objectives'],
    ['id' => 'core_speaker_effectiveness', 'question' => 'Speaker / Facilitator Effectiveness & Topic Delivery'],
    ['id' => 'core_logistics',             'question' => 'Venue, Program Flow, Equipment & Logistics Organization'],
    ['id' => 'core_overall_satisfaction',  'question' => 'Overall Satisfaction with the Conduct of the Activity'],
];
foreach ($customQuestions as $cq) {
    if (($cq['type'] ?? 'rating') === 'rating' && !empty($cq['question'])) {
        $coreRatingItems[] = [
            'id'       => 'custom_' . ($cq['id'] ?? count($coreRatingItems)),
            'question' => $cq['question']
        ];
    }
}

$submittedSuccess = false;
$evalError = '';
$visibleRatingItems = array_slice($coreRatingItems, 0, 10);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_participant_feedback'])) {
    $evaluatorName = trim((string)($_POST['evaluator_name'] ?? 'Anonymous Participant'));
    $stakeholderRole = trim((string)($_POST['stakeholder_role'] ?? 'Student / Attendee'));
    $evaluatorLabel = ($evaluatorName !== '' ? $evaluatorName : 'Anonymous') . " ({$stakeholderRole})";
    $qualitativeComment = trim((string)($_POST['comments'] ?? ''));

    $ratingsGiven = [];
    $missingRating = false;
    foreach ($visibleRatingItems as $idx => $item) {
        $rawRating = $_POST['rating_' . $idx] ?? null;
        if ($rawRating === null || !is_numeric($rawRating) || (int)$rawRating < 1 || (int)$rawRating > 4) {
            $missingRating = true;
            break;
        }
        $ratingsGiven[$idx] = (int)$rawRating;
    }

    if ($missingRating) {
        $evalError = 'Please select a rating (1 to 4) for every required evaluation question before submitting.';
    } elseif ($qualitativeComment === '') {
        $evalError = 'Please provide comments or suggestions before submitting your evaluation.';
    } else {
        $insStmt = $db->prepare("
            INSERT INTO kpi_evaluations (activity_id, criteria, rating, comments, evaluator_name, evaluated_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");

        foreach ($visibleRatingItems as $idx => $item) {
            $rVal = $ratingsGiven[$idx];
            $cText = ($idx === 0) ? $qualitativeComment : null;
            $insStmt->execute([$activityId, mb_substr($item['question'], 0, 240, 'UTF-8'), $rVal, $cText, $evaluatorLabel]);
        }

        if (function_exists('reconcilePostEventMetrics')) {
            reconcilePostEventMetrics($db, $activityId);
        }
        $submittedSuccess = true;
    }
}

$portalUrl = (defined('BASE_URL') ? BASE_URL : '') . '/evaluate.php?activity_id=' . $activityId;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Participant Feedback Portal – <?= htmlspecialchars($activity['title']) ?></title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
  <style>
    body.eval-page-body {
      background: #f1f5f9;
      min-height: 100vh;
      padding: 28px 16px;
      font-family: 'Plus Jakarta Sans', sans-serif;
    }
    .eval-shell {
      width: 100%;
      max-width: 760px;
      margin: 0 auto;
      box-sizing: border-box;
    }
    .eval-card {
      border-radius: 16px;
      overflow: hidden;
      box-shadow: 0 12px 30px rgba(15, 23, 42, 0.08);
    }
    .eval-hero {
      background: linear-gradient(135deg, #003876 0%, #0284c7 100%);
      color: #ffffff;
      padding: 24px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 16px;
    }
    .eval-hero-copy {
      flex: 1;
      min-width: min(240px, 100%);
    }
    .eval-kicker {
      font-size: 0.75rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.08em;
      color: #fde047;
      margin-bottom: 4px;
    }
    .eval-title {
      margin: 0 0 6px 0;
      font-size: 1.35rem;
      font-weight: 800;
      color: #ffffff;
      line-height: 1.25;
    }
    .eval-meta {
      font-size: 0.82rem;
      opacity: 0.92;
      line-height: 1.45;
    }
    .eval-qr-box {
      background: #ffffff;
      padding: 8px;
      border-radius: 10px;
      text-align: center;
      flex-shrink: 0;
    }
    .eval-qr-box svg {
      display: block;
      margin: 0 auto;
      width: 84px;
      height: 84px;
    }
    .eval-qr-caption {
      font-size: 0.65rem;
      font-weight: 700;
      color: #003876;
      margin-top: 2px;
    }
    .eval-body-pad {
      padding: 24px;
    }
    .eval-form {
      display: flex;
      flex-direction: column;
      gap: 1rem;
    }
    .eval-meta-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
      gap: 0.75rem;
    }
    .eval-field-label {
      font-weight: 700;
      font-size: 0.82rem;
    }
    select.eval-role-select {
      font-weight: 600;
      appearance: none !important;
      -webkit-appearance: none !important;
      -moz-appearance: none !important;
    }
    .eval-scale-banner {
      padding: 0.65rem 0.9rem;
      background: #eff6ff;
      border: 1px solid #bfdbfe;
      border-radius: 8px;
      font-size: 0.8rem;
      color: #1e40af;
      line-height: 1.45;
    }
    .eval-question-card {
      padding: 0.75rem 0.9rem;
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 8px;
    }
    .eval-question-title {
      font-weight: 600;
      font-size: 0.86rem;
      color: #0f172a;
      margin-bottom: 0.5rem;
      line-height: 1.4;
    }
    .eval-radio-group {
      display: flex;
      gap: 0.9rem;
      flex-wrap: wrap;
      font-size: 0.82rem;
    }
    .eval-radio-label {
      display: inline-flex;
      align-items: center;
      gap: 0.35rem;
      cursor: pointer;
      font-weight: 600;
    }
    .eval-radio-label input[type="radio"] {
      width: 1.05em;
      height: 1.05em;
      accent-color: #003876;
    }
    .eval-submit-btn {
      width: 100%;
      justify-content: center;
      padding: 0.75rem 1.25rem;
      font-weight: 700;
      font-size: 0.95rem;
    }

    @media (max-width: 540px) {
      body.eval-page-body {
        padding: 16px 10px;
      }
      .eval-hero,
      .eval-body-pad {
        padding: 18px 16px;
      }
    }

    @media (min-width: 1920px) {
      .eval-shell {
        max-width: 880px;
      }
      .eval-qr-box svg {
        width: 104px;
        height: 104px;
      }
    }

    @media (min-width: 2560px) {
      body.eval-page-body {
        padding: 44px 32px;
      }
      .eval-shell {
        max-width: 1080px;
      }
      .eval-card {
        border-radius: 20px;
      }
      .eval-hero {
        padding: 34px 36px;
        gap: 24px;
      }
      .eval-title {
        font-size: 1.45rem;
      }
      .eval-meta {
        font-size: 0.88rem;
      }
      .eval-qr-box {
        padding: 12px;
        border-radius: 14px;
      }
      .eval-qr-box svg {
        width: 136px;
        height: 136px;
      }
      .eval-qr-caption {
        font-size: 0.72rem;
        margin-top: 5px;
      }
      .eval-body-pad {
        padding: 32px 36px;
      }
    }

    @media (min-width: 3840px) {
      body.eval-page-body {
        padding: 60px 44px;
      }
      .eval-shell {
        max-width: 1480px;
      }
      .eval-card {
        border-radius: 26px;
      }
      .eval-hero {
        padding: 44px 48px;
        gap: 32px;
      }
      .eval-title {
        font-size: 1.5rem;
      }
      .eval-meta {
        font-size: 0.9rem;
      }
      .eval-qr-box {
        padding: 14px;
        border-radius: 16px;
      }
      .eval-qr-box svg {
        width: 180px;
        height: 180px;
      }
      .eval-qr-caption {
        font-size: 0.72rem;
        margin-top: 6px;
      }
      .eval-body-pad {
        padding: 40px 48px;
      }
    }
  </style>
</head>
<body class="eval-page-body">
  <div class="eval-shell">
    <div class="card eval-card">
      <div class="eval-hero">
        <div class="eval-hero-copy">
          <div class="eval-kicker">
            STI-ARMES • Participant Feedback &amp; Evaluation Portal
          </div>
          <h1 class="eval-title"><?= htmlspecialchars($activity['title']) ?></h1>
          <div class="eval-meta">
            📅 <?= $activity['event_date'] ? date('F j, Y', strtotime($activity['event_date'])) : 'Scheduled Date' ?> &bull; 📍 <?= htmlspecialchars($activity['venue'] ?: 'STI College Marikina') ?>
          </div>
        </div>
        <div class="eval-qr-box">
          <?= QrCodeService::generateSvg($portalUrl, 84) ?>
          <div class="eval-qr-caption">Scan QR to Evaluate</div>
        </div>
      </div>

      <div class="card-body eval-body-pad">
        <?php if ($submittedSuccess): ?>
          <div style="text-align:center; padding:32px 16px;">
            <div style="font-size:3rem; margin-bottom:10px;">🎉</div>
            <h2 style="margin:0 0 8px 0; color:#166534;">Thank You for Your Feedback!</h2>
            <p style="color:#475569; font-size:0.92rem; max-width:480px; margin:0 auto 18px;">
              Your evaluation has been recorded and automatically aggregated into the activity's quantitative KPI analytics and AI-assisted post-event assessment report.
            </p>
            <a href="evaluate.php?activity_id=<?= $activityId ?>" class="btn btn-primary btn-sm">Submit Another Response</a>
          </div>
        <?php else: ?>
          <?php if ($evalError !== ''): ?>
            <div style="padding:12px 14px; background:#fef2f2; border:1px solid #fecaca; color:#b91c1c; border-radius:8px; font-size:0.86rem; font-weight:600; margin-bottom:16px;">
              ⚠️ <?= htmlspecialchars($evalError) ?>
            </div>
          <?php endif; ?>
          <form method="POST" class="eval-form">
            <input type="hidden" name="submit_participant_feedback" value="1">
            <input type="hidden" name="activity_id" value="<?= $activityId ?>">

            <div class="eval-meta-grid">
              <div>
                <label class="form-label eval-field-label">Your Name (Optional)</label>
                <input type="text" name="evaluator_name" class="form-control" placeholder="Leave blank for Anonymous" value="<?= htmlspecialchars((string)($_POST['evaluator_name'] ?? '')) ?>">
              </div>
              <div>
                <label class="form-label eval-field-label">Stakeholder Role</label>
                <?php $postedRole = (string)($_POST['stakeholder_role'] ?? 'Student / Attendee'); ?>
                <select name="stakeholder_role" class="form-control eval-role-select">
                  <option value="Student / Attendee" <?= $postedRole === 'Student / Attendee' ? 'selected' : '' ?>>🎓 Student / Attendee</option>
                  <option value="Faculty / Adviser" <?= $postedRole === 'Faculty / Adviser' ? 'selected' : '' ?>>👩‍🏫 Faculty / Adviser</option>
                  <option value="Guest Speaker / Judge" <?= $postedRole === 'Guest Speaker / Judge' ? 'selected' : '' ?>>🎤 Guest Speaker / Judge</option>
                  <option value="Organizing Committee" <?= $postedRole === 'Organizing Committee' ? 'selected' : '' ?>>🛠️ Organizing Committee / Peer</option>
                </select>
              </div>
            </div>

            <div class="eval-scale-banner">
              <strong>Rating Scale:</strong> <strong>4</strong> = Strongly Agree / Excellent &bull; <strong>3</strong> = Agree / Good &bull; <strong>2</strong> = Fair &bull; <strong>1</strong> = Needs Improvement
            </div>

            <?php foreach ($visibleRatingItems as $idx => $qItem):
              $prevVal = isset($_POST['rating_' . $idx]) && is_numeric($_POST['rating_' . $idx]) ? (int)$_POST['rating_' . $idx] : 0;
            ?>
              <div class="eval-question-card">
                <div class="eval-question-title">
                  <?= ($idx + 1) ?>. <?= htmlspecialchars($qItem['question']) ?> <span style="color:#dc2626;">*</span>
                </div>
                <div class="eval-radio-group">
                  <?php foreach ([4 => '4 - Excellent', 3 => '3 - Good', 2 => '2 - Fair', 1 => '1 - Poor'] as $val => $lbl): ?>
                    <label class="eval-radio-label">
                      <input type="radio" name="rating_<?= $idx ?>" value="<?= $val ?>" <?= $prevVal === $val ? 'checked' : '' ?> required>
                      <span><?= $lbl ?></span>
                    </label>
                  <?php endforeach; ?>
                </div>
              </div>
            <?php endforeach; ?>

            <div>
              <label class="form-label" style="font-weight:700; font-size:0.85rem;">💬 Comments, Suggestions &amp; Recommendations for Future Events <span style="color:#dc2626;">*</span></label>
              <textarea name="comments" class="form-control" rows="3" required placeholder="Share your comments and suggestions to help organizers improve future events..."><?= htmlspecialchars((string)($_POST['comments'] ?? '')) ?></textarea>
            </div>

            <button type="submit" class="btn btn-primary eval-submit-btn">
              ✅ Submit Event Evaluation
            </button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <script src="<?= BASE_URL ?>/assets/js/adaptive-select.js?v=1.0.0"></script>
</body>
</html>
