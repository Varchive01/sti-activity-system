<?php
/**
 * AI Event Poster Generator Endpoint
 * Generates an event poster image via Gemini Image Generation API with a
 * deterministic GD PNG fallback if the external image model is unavailable.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json; charset=utf-8');

requireLogin();
requireRole('faculty', 'program_head', 'admin1', 'admin2');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$raw = file_get_contents('php://input');
$input = json_decode($raw ?: '{}', true);
if (!is_array($input)) {
    $input = $_POST;
}

$title       = trim((string)($input['title'] ?? ''));
$category    = trim((string)($input['category'] ?? ''));
$theme       = trim((string)($input['theme'] ?? ''));
$description = trim((string)($input['description'] ?? ''));
$venue       = trim((string)($input['venue'] ?? ''));
$eventDate   = trim((string)($input['event_date'] ?? ''));
$styleNotes  = trim((string)($input['style_notes'] ?? ($input['prompt'] ?? '')));

if ($title === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Please enter an Activity Title first before generating a poster.']);
    exit;
}

$fullPrompt = "Design a vibrant, clean, modern campus event poster (vertical 3:4 portrait aspect ratio) for STI College Marikina. ";
$fullPrompt .= "Event Title: \"{$title}\". ";
if ($category !== '') {
    $fullPrompt .= "Category / Organizer: {$category}. ";
}
if ($theme !== '') {
    $fullPrompt .= "Event Theme: \"{$theme}\". ";
}
if ($description !== '') {
    $shortDesc = mb_substr(preg_replace('/\s+/', ' ', $description), 0, 220);
    $fullPrompt .= "Event Purpose / Context: {$shortDesc}. ";
}
if ($eventDate !== '' || $venue !== '') {
    $fullPrompt .= "Event Details: " . trim("{$eventDate} {$venue}") . ". ";
}
if ($styleNotes !== '') {
    $fullPrompt .= "Visual Style Preferences: {$styleNotes}. ";
}
$fullPrompt .= "High contrast, professional graphic design, clean typography, no watermarks.";

$apiKey = function_exists('getGeminiApiKeySecure')
    ? getGeminiApiKeySecure()
    : (defined('GEMINI_API_KEY') ? GEMINI_API_KEY : '');

$imageBase64 = null;
$mimeType    = 'image/png';
$source      = 'fallback';

if ($apiKey !== '' && function_exists('curl_init')) {
    $models = [
        'gemini-2.0-flash-exp-image-generation',
        'gemini-2.5-flash-image',
    ];
    foreach ($models as $model) {
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($apiKey);
        $payload = json_encode([
            'contents' => [
                ['parts' => [['text' => $fullPrompt]]]
            ],
            'generationConfig' => [
                'responseModalities' => ['IMAGE', 'TEXT']
            ]
        ]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_TIMEOUT        => 35,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code === 200 && $resp) {
            $json = json_decode($resp, true);
            $parts = $json['candidates'][0]['content']['parts'] ?? [];
            foreach ($parts as $part) {
                $inline = $part['inlineData'] ?? $part['inline_data'] ?? null;
                if (!empty($inline['data'])) {
                    $imageBase64 = $inline['data'];
                    $mimeType    = $inline['mimeType'] ?? $inline['mime_type'] ?? 'image/png';
                    $source      = 'gemini';
                    break 2;
                }
            }
        }
    }
}

if (!$imageBase64) {
    $imageBase64 = renderFallbackPosterPngBase64($styleNotes, $title, $theme, $venue, $eventDate);
    $mimeType    = 'image/png';
    $source      = 'fallback';
}

if (!$imageBase64) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Unable to generate poster image at this time.']);
    exit;
}

$ext = ($mimeType === 'image/jpeg') ? 'jpg' : (($mimeType === 'image/webp') ? 'webp' : 'png');
$filename = 'ai_poster_' . date('Ymd_His') . '.' . $ext;

echo json_encode([
    'success'        => true,
    'image_data_url' => "data:{$mimeType};base64,{$imageBase64}",
    'mime_type'      => $mimeType,
    'filename'       => $filename,
    'source'         => $source,
]);

/**
 * Generates a crisp branded PNG poster using PHP GD when Gemini image generation
 * is unavailable or quota-limited.
 */
function renderFallbackPosterPngBase64(string $prompt, string $title, string $theme, string $venue, string $eventDate): ?string
{
    if (!extension_loaded('gd')) {
        return null;
    }

    $w = 720;
    $h = 960;
    $im = imagecreatetruecolor($w, $h);
    if (!$im) {
        return null;
    }

    // Choose palette based on prompt keywords (default: STI Blue & Gold)
    $lower = strtolower($prompt . ' ' . $theme);
    if (str_contains($lower, 'orange') && str_contains($lower, 'blue')) {
        $bgTop = [11, 37, 69]; $bgBot = [2, 132, 199]; $accent = [249, 115, 22];
    } elseif (str_contains($lower, 'green') || str_contains($lower, 'eco')) {
        $bgTop = [6, 78, 59]; $bgBot = [16, 185, 129]; $accent = [250, 204, 21];
    } elseif (str_contains($lower, 'purple') || str_contains($lower, 'violet')) {
        $bgTop = [46, 16, 101]; $bgBot = [124, 58, 237]; $accent = [56, 189, 248];
    } elseif (str_contains($lower, 'red') || str_contains($lower, 'crimson')) {
        $bgTop = [127, 29, 29]; $bgBot = [220, 38, 38]; $accent = [253, 224, 71];
    } else {
        $bgTop = [0, 56, 118]; $bgBot = [2, 132, 199]; $accent = [255, 242, 0];
    }

    // Vertical gradient background
    for ($y = 0; $y < $h; $y++) {
        $ratio = $y / $h;
        $r = (int)($bgTop[0] + ($bgBot[0] - $bgTop[0]) * $ratio);
        $g = (int)($bgTop[1] + ($bgBot[1] - $bgTop[1]) * $ratio);
        $b = (int)($bgTop[2] + ($bgBot[2] - $bgTop[2]) * $ratio);
        $col = imagecolorallocate($im, $r, $g, $b);
        imageline($im, 0, $y, $w, $y, $col);
    }

    // Subtle geometric accent shapes
    imagealphablending($im, true);
    $glow1 = imagecolorallocatealpha($im, $accent[0], $accent[1], $accent[2], 98);
    $glow2 = imagecolorallocatealpha($im, 255, 255, 255, 112);
    imagefilledellipse($im, 600, 170, 360, 360, $glow1);
    imagefilledellipse($im, 110, 820, 420, 420, $glow2);

    $white  = imagecolorallocate($im, 255, 255, 255);
    $muted  = imagecolorallocate($im, 226, 232, 240);
    $accCol = imagecolorallocate($im, $accent[0], $accent[1], $accent[2]);
    $cardBg = imagecolorallocatealpha($im, 15, 23, 42, 68);

    // Header badge
    imagefilledrectangle($im, 60, 70, 310, 108, $accCol);
    $dark = imagecolorallocate($im, 15, 23, 42);
    imagestring($im, 5, 80, 81, 'STI COLLEGE MARIKINA', $dark);

    // Main title card
    imagefilledrectangle($im, 56, 220, $w - 56, 740, $cardBg);
    imagerectangle($im, 56, 220, $w - 56, 740, $accCol);

    $displayTitle = $title !== '' ? strtoupper($title) : 'CAMPUS EVENT POSTER';
    $titleLines = explode("\n", wordwrap($displayTitle, 26, "\n", true));
    $yPos = 280;
    foreach (array_slice($titleLines, 0, 5) as $line) {
        imagestring($im, 5, 92, $yPos, $line, $white);
        $yPos += 36;
    }

    if ($theme !== '') {
        $themeLines = explode("\n", wordwrap('Theme: ' . $theme, 44, "\n", true));
        $yPos += 18;
        foreach (array_slice($themeLines, 0, 3) as $line) {
            imagestring($im, 4, 92, $yPos, $line, $accCol);
            $yPos += 26;
        }
    }

    if ($prompt !== '') {
        $conceptLines = explode("\n", wordwrap($prompt, 52, "\n", true));
        $yPos += 26;
        foreach (array_slice($conceptLines, 0, 4) as $line) {
            imagestring($im, 3, 92, $yPos, $line, $muted);
            $yPos += 22;
        }
    }

    // Footer metadata strip
    $footerText = trim(($eventDate !== '' ? $eventDate : 'Upcoming Event') . ($venue !== '' ? '  |  ' . $venue : ''));
    imagestring($im, 4, 60, 845, substr($footerText, 0, 62), $white);

    ob_start();
    imagepng($im, null, 6);
    $pngBytes = ob_get_clean();

    return $pngBytes ? base64_encode($pngBytes) : null;
}
