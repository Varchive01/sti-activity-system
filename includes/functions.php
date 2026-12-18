<?php
function sanitize(string $val): string
{
    return strip_tags(trim(htmlspecialchars_decode($val, ENT_QUOTES)));
}

function jsonResponse(mixed $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function getUploadedImageMime(string $filePath): string|false
{
    if (!file_exists($filePath) || filesize($filePath) < 8) {
        return false;
    }
    
    // 1. Try finfo if available
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $m = @finfo_file($finfo, $filePath);
            @finfo_close($finfo);
            if ($m) return $m;
        }
    }
    
    // 2. Try mime_content_type if available
    if (function_exists('mime_content_type')) {
        $m = @mime_content_type($filePath);
        if ($m) return $m;
    }
    
    // 3. Try getimagesize
    $info = @getimagesize($filePath);
    if ($info && !empty($info['mime'])) {
        return $info['mime'];
    }

    // 4. Binary magic bytes header inspection
    $handle = @fopen($filePath, 'rb');
    if (!$handle) return false;
    $bytes = fread($handle, 16);
    fclose($handle);

    if (strlen($bytes) < 8) return false;

    // JPEG: FF D8 FF
    if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
        return 'image/jpeg';
    }
    // PNG: \x89PNG\r\n\x1a\n
    if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
        return 'image/png';
    }
    // GIF: GIF87a / GIF89a
    if (str_starts_with($bytes, "GIF87a") || str_starts_with($bytes, "GIF89a")) {
        return 'image/gif';
    }
    // WEBP: RIFF....WEBP
    if (strlen($bytes) >= 12 && str_starts_with($bytes, "RIFF") && substr($bytes, 8, 4) === "WEBP") {
        return 'image/webp';
    }

    return false;
}

function isUploadedVideo(string $filePath): bool
{
    if (!file_exists($filePath) || filesize($filePath) < 8) {
        return false;
    }
    $handle = @fopen($filePath, 'rb');
    if (!$handle) return false;
    $bytes = fread($handle, 32);
    fclose($handle);

    // MP4 / MOV / M4V: contains 'ftyp' or 'moov'
    if (strpos($bytes, 'ftyp') !== false || strpos($bytes, 'moov') !== false) {
        return true;
    }
    // Matroska / WebM
    if (str_starts_with($bytes, "\x1A\x45\xDF\xA3")) {
        return true;
    }
    // AVI
    if (strlen($bytes) >= 12 && str_starts_with($bytes, "RIFF") && substr($bytes, 8, 4) === "AVI ") {
        return true;
    }
    // FLV
    if (str_starts_with($bytes, "FLV")) {
        return true;
    }
    return false;
}

function isValidPosterImage(array $file): bool
{
    if (empty($file['name']) || empty($file['tmp_name']) || !file_exists($file['tmp_name'])) {
        return false;
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return false;
    }
    if ($file['size'] > MAX_FILE_SIZE) {
        return false;
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $allowedExts = defined('ALLOWED_POSTER_EXTENSIONS') 
        ? ALLOWED_POSTER_EXTENSIONS 
        : ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    if (!in_array($ext, $allowedExts, true)) {
        return false;
    }

    // Explicitly reject video file extensions
    $videoExts = ['mp4', 'mov', 'avi', 'mkv', 'webm', 'flv', 'wmv', 'm4v', '3gp', 'ogv'];
    if (in_array($ext, $videoExts, true)) {
        return false;
    }

    // Explicitly check if binary content is a video
    if (isUploadedVideo($file['tmp_name'])) {
        return false;
    }

    // Validate real image MIME type
    $mime = getUploadedImageMime($file['tmp_name']);
    if (!$mime || str_starts_with($mime, 'video/')) {
        return false;
    }

    $allowedMimes = defined('ALLOWED_POSTER_MIMES') 
        ? ALLOWED_POSTER_MIMES 
        : ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    return in_array($mime, $allowedMimes, true);
}

function isValidFloorPlanFile(array $file): bool
{
    if (empty($file['name']) || empty($file['tmp_name']) || !file_exists($file['tmp_name'])) {
        return false;
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return false;
    }
    if ($file['size'] <= 0 || $file['size'] > MAX_FILE_SIZE) {
        return false;
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $allowedExts = ['png', 'jpg', 'jpeg', 'pdf'];
    if (!in_array($ext, $allowedExts, true)) {
        return false;
    }

    // Explicitly reject video files
    if (isUploadedVideo($file['tmp_name'])) {
        return false;
    }

    // Determine actual MIME type using finfo or mime_content_type
    $mime = false;
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = @finfo_file($finfo, $file['tmp_name']);
            @finfo_close($finfo);
        }
    }
    if (!$mime && function_exists('mime_content_type')) {
        $mime = @mime_content_type($file['tmp_name']);
    }

    $allowedMimes = ['image/png', 'image/jpeg', 'application/pdf'];
    if (!$mime || !in_array($mime, $allowedMimes, true)) {
        return false;
    }

    // Extra check for PDF: verify %PDF- magic header
    if ($ext === 'pdf' || $mime === 'application/pdf') {
        if ($mime !== 'application/pdf' || $ext !== 'pdf') {
            return false;
        }
        $handle = @fopen($file['tmp_name'], 'rb');
        if (!$handle) return false;
        $header = fread($handle, 5);
        fclose($handle);
        if (!str_starts_with($header, '%PDF-')) {
            return false;
        }
    } else {
        // Extra check for image: verify image MIME matches
        $imgMime = getUploadedImageMime($file['tmp_name']);
        if (!$imgMime || !in_array($imgMime, ['image/png', 'image/jpeg'], true)) {
            return false;
        }
    }

    return true;
}

function isValidPdfFile(array $file): bool
{
    if (empty($file['name']) || empty($file['tmp_name']) || !file_exists($file['tmp_name'])) {
        return false;
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return false;
    }
    if ($file['size'] <= 0 || $file['size'] > (15 * 1024 * 1024)) { // 15 MB limit
        return false;
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if ($ext !== 'pdf') {
        return false;
    }
    // Verify PDF magic bytes (%PDF-)
    $handle = @fopen($file['tmp_name'], 'rb');
    if (!$handle) return false;
    $header = fread($handle, 5);
    fclose($handle);
    return str_starts_with($header, '%PDF-');
}

function isValidCsvFile(array $file): bool
{
    if (empty($file['name']) || empty($file['tmp_name']) || !file_exists($file['tmp_name'])) {
        return false;
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return false;
    }
    if ($file['size'] <= 0 || $file['size'] > (10 * 1024 * 1024)) { // 10 MB limit
        return false;
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if ($ext !== 'csv') {
        return false;
    }
    // Verify file is readable as text/csv
    $handle = @fopen($file['tmp_name'], 'r');
    if (!$handle) return false;
    $firstLine = fgets($handle);
    fclose($handle);
    return ($firstLine !== false && strlen(trim($firstLine)) > 0);
}

function isValidDocumentationFile(array $file): bool
{
    if (empty($file['name']) || empty($file['tmp_name']) || !file_exists($file['tmp_name'])) {
        return false;
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return false;
    }
    if ($file['size'] <= 0 || $file['size'] > MAX_FILE_SIZE) {
        return false;
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $allowed = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'doc', 'docx', 'xls', 'xlsx', 'csv'];
    return in_array($ext, $allowed, true);
}

function uploadFile(array $file, string $subdir, int $activityId, ?OneDriveService $oneDriveService = null): string|false
{
    $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ALLOWED_EXTENSIONS)) return false;
    if ($file['size'] > MAX_FILE_SIZE) return false;
    
    // Strict image validation for event posters (no videos or non-image files)
    if ($subdir === 'posters') {
        if (!isValidPosterImage($file)) {
            return false;
        }
    }

    // Strict image/PDF validation for floor plans
    if ($subdir === 'floorplans') {
        if (!isValidFloorPlanFile($file)) {
            return false;
        }
    }
    
    $name = $activityId . '_' . time() . '_' . uniqid() . '.' . $ext;
    
    // Check if Firebase is configured
    if (defined('FIREBASE_CREDENTIALS') && file_exists(FIREBASE_CREDENTIALS) && defined('FIREBASE_BUCKET')) {
        require_once __DIR__ . '/FirebaseStorage.php';
        try {
            $storage = new FirebaseStorage(FIREBASE_CREDENTIALS, FIREBASE_BUCKET);
            $objectName = $subdir . '/' . $name;
            $mimeType = mime_content_type($file['tmp_name']) ?: 'application/octet-stream';
            return $storage->uploadFile($file['tmp_name'], $objectName, $mimeType);
        } catch (Exception $e) {
            error_log("Firebase Upload Error: " . $e->getMessage());
            return false;
        }
    }

    // Fallback to local upload
    $dir  = UPLOAD_PATH . $subdir . '/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    
    $fullLocalPath = $dir . $name;
    $localPath     = $subdir . '/' . $name;

    $saved = @move_uploaded_file($file['tmp_name'], $fullLocalPath);
    // CLI / test runner fallback for non-HTTP uploads
    if (!$saved && (php_sapi_name() === 'cli' || defined('TEST_RUNNER'))) {
        $saved = @copy($file['tmp_name'], $fullLocalPath);
    }

    if (!$saved) {
        return false;
    }

    // Optional Non-Blocking OneDrive Archive Copy (local storage remains authoritative)
    attemptOneDriveArchiveCopy($fullLocalPath, $name, $subdir, $activityId, $oneDriveService);

    return $localPath;
}

/**
 * Global cache accessor for OneDrive sync metadata within the request lifecycle.
 */
function getOneDriveSyncMetadata(string $pathOrFilename): ?array
{
    global $__onedrive_sync_cache;
    if (!is_array($__onedrive_sync_cache)) {
        return null;
    }
    $clean = str_replace('\\', '/', $pathOrFilename);
    $base = basename($clean);
    return $__onedrive_sync_cache[$clean] 
        ?? $__onedrive_sync_cache[$base] 
        ?? null;
}

/**
 * Persists OneDrive sync metadata to an existing document or activity deliverable record.
 */
function persistOneDriveFileMetadata(int $activityId, string $localRelPath, array $metadata): bool
{
    try {
        if (!function_exists('getDB')) {
            require_once __DIR__ . '/../config/database.php';
        }
        $db = getDB();
        if (!$db) return false;

        $fileName = basename($localRelPath);
        $cleanRel = ltrim(str_replace('\\', '/', $localRelPath), '/');

        // Check if documents table has onedrive columns
        $checkCol = $db->query("SHOW COLUMNS FROM `documents` LIKE 'onedrive_status'")->fetch();
        if (!$checkCol) {
            return false;
        }

        // 1. Look for existing record in documents table
        $stmt = $db->prepare("
            SELECT id FROM documents 
            WHERE activity_id = ? AND (file_path = ? OR file_path = ? OR file_path LIKE ?)
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([$activityId, $localRelPath, $cleanRel, '%' . $fileName]);
        $docId = $stmt->fetchColumn();

        if ($docId) {
            $up = $db->prepare("
                UPDATE documents 
                SET onedrive_item_id = ?,
                    onedrive_web_url = ?,
                    onedrive_status = ?,
                    onedrive_synced_at = ?,
                    onedrive_error = ?
                WHERE id = ?
            ");
            $up->execute([
                $metadata['item_id'] ?? null,
                $metadata['web_url'] ?? null,
                $metadata['status'] ?? 'pending',
                $metadata['synced_at'] ?? null,
                $metadata['error'] ?? null,
                $docId
            ]);
            return true;
        }

        // 2. Also check task_deliverables if relevant
        $delivCheck = $db->query("SHOW TABLES LIKE 'task_deliverables'")->fetch();
        if ($delivCheck) {
            $delivStmt = $db->prepare("
                SELECT id FROM task_deliverables 
                WHERE activity_id = ? AND (file_path = ? OR file_path = ? OR file_path LIKE ?)
                ORDER BY id DESC LIMIT 1
            ");
            $delivStmt->execute([$activityId, $localRelPath, $cleanRel, '%' . $fileName]);
            $delivId = $delivStmt->fetchColumn();

            if ($delivId) {
                $upD = $db->prepare("
                    UPDATE task_deliverables 
                    SET onedrive_item_id = ?,
                        onedrive_web_url = ?,
                        onedrive_status = ?,
                        onedrive_synced_at = ?,
                        onedrive_error = ?
                    WHERE id = ?
                ");
                $upD->execute([
                    $metadata['item_id'] ?? null,
                    $metadata['web_url'] ?? null,
                    $metadata['status'] ?? 'pending',
                    $metadata['synced_at'] ?? null,
                    $metadata['error'] ?? null,
                    $delivId
                ]);
                return true;
            }
        }

        return false;
    } catch (\Throwable $t) {
        // Safe isolation: DB persistence error must not crash caller
        error_log("Failed persisting OneDrive metadata: " . $t->getMessage());
        return false;
    }
}

/**
 * Links cached OneDrive sync metadata to a newly inserted document/deliverable row.
 */
function syncOneDriveMetadataToRecord(PDO $db, string $table, int $recordId, string $localRelPath, int $activityId): bool
{
    try {
        $meta = getOneDriveSyncMetadata($localRelPath);
        if (!$meta) {
            $meta = getOneDriveSyncMetadata(basename($localRelPath));
        }

        // Check if onedrive_status column exists in the target table
        $checkCol = $db->query("SHOW COLUMNS FROM `{$table}` LIKE 'onedrive_status'")->fetch();
        if (!$checkCol) {
            return false;
        }

        $itemId   = $meta['item_id'] ?? null;
        $webUrl   = $meta['web_url'] ?? null;
        $status   = $meta['status'] ?? 'pending';
        $syncedAt = $meta['synced_at'] ?? null;
        $error    = $meta['error'] ?? null;

        $stmt = $db->prepare("
            UPDATE `{$table}`
            SET onedrive_item_id = ?,
                onedrive_web_url = ?,
                onedrive_status = ?,
                onedrive_synced_at = ?,
                onedrive_error = ?
            WHERE id = ?
        ");
        return $stmt->execute([$itemId, $webUrl, $status, $syncedAt, $error, $recordId]);
    } catch (\Throwable $t) {
        error_log("Failed syncing OneDrive metadata to record: " . $t->getMessage());
        return false;
    }
}

/**
 * Attempts an optional non-blocking archive copy of a successfully saved local file to OneDrive.
 * Local storage remains authoritative. Any failure here is safely caught and ignored.
 *
 * @param string $fullLocalPath Absolute path to local file on disk
 * @param string $fileName Generated filename
 * @param string $subdir Subdirectory category (e.g. 'posters', 'post-event', 'floorplans')
 * @param int $activityId Associated activity ID
 * @param OneDriveService|null $service Optional injected OneDriveService instance
 * @return array|null Safe metadata if synced, or null if skipped/failed
 */
function attemptOneDriveArchiveCopy(
    string $fullLocalPath,
    string $fileName,
    string $subdir,
    int $activityId,
    ?OneDriveService $service = null
): ?array {
    global $__onedrive_sync_cache;
    if (!is_array($__onedrive_sync_cache)) {
        $__onedrive_sync_cache = [];
    }
    static $syncedFiles = [];

    $localRelPath = trim($subdir, '/\\') . '/' . $fileName;
    $cacheKey = $fullLocalPath . '|' . $fileName;
    if (isset($syncedFiles[$cacheKey])) {
        return $syncedFiles[$cacheKey];
    }

    try {
        // Secure Test Environment Guard:
        // Must NOT be triggerable by arbitrary public request headers in production.
        $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';
        $isLocalClient = in_array($remoteAddr, ['127.0.0.1', '::1', 'localhost', ''], true);
        $isExplicitTestEnv = (getenv('APP_ENV') === 'testing' || getenv('TEST_ENV') === 'true' || (defined('TEST_MOCK_ONEDRIVE') && TEST_MOCK_ONEDRIVE === true));

        // Only honor test headers if running locally and explicitly NOT in production
        $isHeaderTest = ($isLocalClient && (getenv('APP_ENV') ?: '') !== 'production' && (
            !empty($_SERVER['HTTP_X_TEST_ENVIRONMENT']) ||
            !empty($_SERVER['HTTP_X_MOCK_ONEDRIVE']) ||
            !empty($_SERVER['HTTP_X_TEST_RUNNER'])
        ));

        $isTestEnvironment = ($isExplicitTestEnv || $isHeaderTest);

        if ($isTestEnvironment && $service === null) {
            $mockMeta = [
                'item_id'     => 'test_mock_' . md5($fileName),
                'name'        => $fileName,
                'size'        => @filesize($fullLocalPath) ?: 0,
                'web_url'     => 'https://onedrive.live.com/test_mock/' . rawurlencode($fileName),
                'folder_path' => trim($subdir, '/\\'),
                'status'      => 'synced',
                'activity_id' => $activityId,
                'synced_at'   => date('Y-m-d H:i:s'),
                'error'       => null,
            ];
            $syncedFiles[$cacheKey] = $mockMeta;
            $__onedrive_sync_cache[$cacheKey] = $mockMeta;
            $__onedrive_sync_cache[$localRelPath] = $mockMeta;
            $__onedrive_sync_cache[$fileName] = $mockMeta;
            persistOneDriveFileMetadata($activityId, $localRelPath, $mockMeta);
            return $mockMeta;
        }

        if ($service === null) {
            require_once __DIR__ . '/OneDriveService.php';
            $service = new OneDriveService();
        }

        // Respect ONEDRIVE_ENABLED
        if (!$service->isEnabled()) {
            $disabledMeta = [
                'item_id'     => null,
                'name'        => $fileName,
                'size'        => @filesize($fullLocalPath) ?: 0,
                'web_url'     => null,
                'folder_path' => trim($subdir, '/\\'),
                'status'      => 'disabled',
                'error'       => null,
                'activity_id' => $activityId,
                'synced_at'   => null,
            ];
            $syncedFiles[$cacheKey] = $disabledMeta;
            $__onedrive_sync_cache[$cacheKey] = $disabledMeta;
            $__onedrive_sync_cache[$localRelPath] = $disabledMeta;
            $__onedrive_sync_cache[$fileName] = $disabledMeta;
            persistOneDriveFileMetadata($activityId, $localRelPath, $disabledMeta);
            return null;
        }

        // Upload to category subfolder in OneDrive root (e.g. 'posters', 'post-event')
        $targetCategory = trim($subdir, '/\\');
        $result = $service->uploadFile($fullLocalPath, $fileName, null, $targetCategory);

        if ($result['success']) {
            $metadata = [
                'item_id'     => $result['item_id'] ?? '',
                'name'        => $result['name'] ?? $fileName,
                'size'        => $result['size'] ?? 0,
                'web_url'     => $result['web_url'] ?? '',
                'folder_path' => $targetCategory,
                'status'      => 'synced',
                'activity_id' => $activityId,
                'synced_at'   => date('Y-m-d H:i:s'),
                'error'       => null,
            ];

            $syncedFiles[$cacheKey] = $metadata;
            $__onedrive_sync_cache[$cacheKey] = $metadata;
            $__onedrive_sync_cache[$localRelPath] = $metadata;
            $__onedrive_sync_cache[$fileName] = $metadata;

            // Persist to database if record already exists
            persistOneDriveFileMetadata($activityId, $localRelPath, $metadata);

            return $metadata;
        } else {
            // Safe logging without credentials, secrets, or raw payloads
            $safeError = preg_replace('/[^\w\s\.\-_:]/', '', (string)($result['error'] ?? 'Unknown error'));
            $failureMetadata = [
                'item_id'     => null,
                'name'        => $fileName,
                'size'        => @filesize($fullLocalPath) ?: 0,
                'web_url'     => null,
                'folder_path' => $targetCategory,
                'status'      => 'failed',
                'error'       => $safeError,
                'activity_id' => $activityId,
                'synced_at'   => null,
            ];

            $syncedFiles[$cacheKey] = $failureMetadata;
            $__onedrive_sync_cache[$cacheKey] = $failureMetadata;
            $__onedrive_sync_cache[$localRelPath] = $failureMetadata;
            $__onedrive_sync_cache[$fileName] = $failureMetadata;

            persistOneDriveFileMetadata($activityId, $localRelPath, $failureMetadata);

            error_log("OneDrive archive notice: Archive upload skipped or failed [{$safeError}]. Local file preserved.");
            return null;
        }
    } catch (\Throwable $e) {
        // Absolute isolation: OneDrive failure must NEVER disrupt local upload
        $safeMsg = preg_replace('/[^\w\s\.\-_:]/', '', $e->getMessage());
        $failureMetadata = [
            'item_id'     => null,
            'name'        => $fileName,
            'size'        => @filesize($fullLocalPath) ?: 0,
            'web_url'     => null,
            'folder_path' => trim($subdir, '/\\'),
            'status'      => 'failed',
            'error'       => $safeMsg,
            'activity_id' => $activityId,
            'synced_at'   => null,
        ];
        $syncedFiles[$cacheKey] = $failureMetadata;
        $__onedrive_sync_cache[$cacheKey] = $failureMetadata;
        $__onedrive_sync_cache[$localRelPath] = $failureMetadata;
        $__onedrive_sync_cache[$fileName] = $failureMetadata;

        persistOneDriveFileMetadata($activityId, $localRelPath, $failureMetadata);

        error_log("OneDrive archive notice: Exception during archive upload [{$safeMsg}]. Local file preserved.");
        return null;
    }
}

function canonicalizeActivityStatus(string $status): string
{
    $status = trim(strtolower($status));
    if ($status === 'submitted') {
        return 'under_review';
    }
    return $status;
}

function getStatusBadge(string $status): string
{
    $map = [
        'draft'                  => ['Draft',            'badge-secondary'],
        'submitted'              => ['Submitted',        'badge-primary'],
        'under_review'           => ['Under Review',     'badge-warning'],
        'returned_for_revision'  => ['For Revision',     'badge-danger'],
        'resubmitted'            => ['Resubmitted',      'badge-warning'],
        'endorsed'               => ['Endorsed',         'badge-info'],
        'pending_final_approval' => ['Final Review',     'badge-info'],
        'approved'               => ['Approved',         'badge-success'],
        'rejected'               => ['Rejected',         'badge-danger'],
        'completed'              => ['Completed',        'badge-dark'],
    ];
    [$label, $cls] = $map[$status] ?? [$status, 'badge-secondary'];
    return "<span class='badge {$cls}'>{$label}</span>";
}

function getTaskStatusBadge(string $status): string
{
    $map = [
        'Not Started' => ['Not Started', 'badge-secondary'],
        'In Progress' => ['In Progress', 'badge-primary'],
        'Completed'   => ['Completed',   'badge-success'],
        'Delayed'     => ['Delayed',     'badge-warning'],
    ];
    [$label, $cls] = $map[$status] ?? [$status, 'badge-secondary'];
    return "<span class='badge {$cls}'>{$label}</span>";
}

function getNotifications(int $userId): array
{
    $db   = getDB();
    $stmt = $db->prepare('SELECT * FROM notifications WHERE user_id = ? AND is_read = 0 ORDER BY created_at DESC LIMIT 10');
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function renderAiEvaluationQuestions($jsonStr) {
    if (empty($jsonStr)) {
        return '<p class="text-muted" style="font-size:0.85rem; padding: 4px 0;">No evaluation questions generated yet.</p>';
    }
    
    $questions = json_decode($jsonStr, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($questions)) {
        return '<p class="text-muted" style="font-size:0.85rem; padding: 4px 0;">Error: Invalid or malformed evaluation questions.</p>';
    }
    
    if (empty($questions)) {
        return '<p class="text-muted" style="font-size:0.85rem; padding: 4px 0;">No evaluation questions generated yet.</p>';
    }
    
    $html = '<div class="ai-questions-list" style="display: flex; flex-direction: column; gap: 10px; margin-top: 10px;">';
    foreach ($questions as $idx => $q) {
        if (!is_array($q)) continue;
        $questionText = htmlspecialchars($q['question'] ?? '');
        $type = htmlspecialchars($q['type'] ?? 'rating');
        $isShort = ($type === 'short_answer' || $type === 'short-answer' || $type === 'short_text');
        $isOpen = ($type === 'open_ended' || $type === 'text');
        $typeLabel = $isShort ? 'Short Answer' : ($isOpen ? 'Open-ended' : 'Rating Scale');
        $badgeClass = ($isShort || $isOpen) ? 'badge-secondary' : 'badge-info';
        
        $html .= '<div class="ai-question-item" style="padding: 12px; background: var(--bg-card-elevated); border: 1px solid var(--border); border-radius: 8px; display: flex; flex-direction: column; gap: 6px;">';
        $html .= '  <div style="display: flex; justify-content: space-between; align-items: center;">';
        $html .= '    <span class="ai-question-num" style="color: var(--text-muted); font-size: 0.75rem; font-weight: 600;">Question ' . ($idx + 1) . '</span>';
        $html .= '    <span class="badge ' . $badgeClass . '" style="font-size: 0.65rem; padding: 3px 6px; font-weight: 600; border-radius: 4px; display: inline-block;">' . $typeLabel . '</span>';
        $html .= '  </div>';
        $html .= '  <div class="ai-question-text" style="color: var(--text-main); font-size: 0.825rem; font-weight: 500; line-height: 1.4; word-break: break-word;">' . $questionText . '</div>';
        $html .= '</div>';
    }
    $html .= '</div>';
    
    return $html;
}

/**
 * Automatically applies rule-based text capitalization:
 * 1. Corrects every occurrence of the name "john" to "John" regardless of position, count, or sentence length.
 * 2. Ensures every sentence begins with a capital letter (start of text, after . ? ! and line breaks).
 *
 * @param string|null $text
 * @return string
 */
function autoCapitalizeText(?string $text): string
{
    if ($text === null || $text === '') {
        return '';
    }

    // 1. Correct every occurrence of the name "john" to "John" (case-insensitive word boundary)
    $text = preg_replace('/\bjohn\b/i', 'John', $text);

    // 2. Capitalize first letter of string (skipping leading whitespace, quotes, brackets, bullets)
    $text = preg_replace_callback('/^(\s*["\'“‘(\[-]*)(\p{L})/u', function($m) {
        return $m[1] . mb_strtoupper($m[2], 'UTF-8');
    }, $text);

    // 3. Capitalize first letter after terminal punctuation (. ? !) followed by whitespace
    $text = preg_replace_callback('/([.?!]\s+["\'“‘(\[-]*)(\p{L})/u', function($m) {
        return $m[1] . mb_strtoupper($m[2], 'UTF-8');
    }, $text);

    // 4. Capitalize first letter after newlines / bullet points
    $text = preg_replace_callback('/([\r\n]+\s*[-*•\d.)\]]*\s*["\'“‘(\[-]*)(\p{L})/u', function($m) {
        return $m[1] . mb_strtoupper($m[2], 'UTF-8');
    }, $text);

    return $text;
}

/**
 * Normalizes a time string into minutes since midnight (0 to 1439).
 * Supports 12-hour format ("10:00 AM", "10:00 am", "12:00 AM", "12:00 PM")
 * and 24-hour format ("10:00", "14:00", "14:00:00", "00:00").
 * Returns null if invalid or empty.
 */
function parseTimeToMinutes(?string $timeStr): ?int
{
    if ($timeStr === null) {
        return null;
    }
    $timeStr = trim($timeStr);
    if ($timeStr === '') {
        return null;
    }

    // 1. 12-hour format with AM/PM (e.g., "10:00 am", "10:00 AM", "12:00 PM", "12:00 AM")
    if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?\s*([ap]m)$/i', $timeStr, $matches)) {
        $hours = (int)$matches[1];
        $minutes = (int)$matches[2];
        $meridiem = strtolower($matches[3]);

        if ($hours < 1 || $hours > 12 || $minutes < 0 || $minutes > 59) {
            return null;
        }

        if ($meridiem === 'am') {
            $hours = ($hours === 12) ? 0 : $hours;
        } else {
            $hours = ($hours === 12) ? 12 : $hours + 12;
        }

        return $hours * 60 + $minutes;
    }

    // 2. 24-hour format (e.g., "00:00", "10:00", "14:00", "14:00:00")
    if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $timeStr, $matches)) {
        $hours = (int)$matches[1];
        $minutes = (int)$matches[2];

        if ($hours < 0 || $hours > 23 || $minutes < 0 || $minutes > 59) {
            return null;
        }

        return $hours * 60 + $minutes;
    }

    return null;
}

/**
 * Validates a start and end time range for an activity schedule.
 * Rules:
 * - Events must be scheduled between 6:00 AM (360 min) and 8:00 PM (1200 min).
 * - End time must be strictly later than start time on the same calendar day.
 */
function validateScheduleTimeRange(?string $startTime, ?string $endTime, bool $isRequired = true): array
{
    $minMinutes = 360;  // 06:00 (6:00 AM)
    $maxMinutes = 1200; // 20:00 (8:00 PM)

    $startTrimmed = trim((string)$startTime);
    $endTrimmed = trim((string)$endTime);

    if ($startTrimmed === '' && $endTrimmed === '') {
        if ($isRequired) {
            return [
                'valid' => false,
                'error' => 'Start time and end time are required.',
                'code' => 'missing_time'
            ];
        }
        return ['valid' => true, 'start_minutes' => null, 'end_minutes' => null];
    }

    if ($startTrimmed === '') {
        if ($isRequired) {
            return [
                'valid' => false,
                'error' => 'Start time is required.',
                'code' => 'missing_start'
            ];
        }
        // Incomplete draft with only end time
        $em = parseTimeToMinutes($endTrimmed);
        if ($em === null) {
            return [
                'valid' => false,
                'error' => 'End time is invalid.',
                'code' => 'invalid_end',
                'start_minutes' => null,
                'end_minutes' => null
            ];
        }
        if ($em < $minMinutes || $em > $maxMinutes) {
            return [
                'valid' => false,
                'error' => 'Events must be scheduled between 6:00 AM and 8:00 PM.',
                'code' => 'out_of_hours',
                'start_minutes' => null,
                'end_minutes' => $em
            ];
        }
        return [
            'valid' => true,
            'error' => null,
            'code' => null,
            'start_minutes' => null,
            'end_minutes' => $em
        ];
    }

    if ($endTrimmed === '') {
        if ($isRequired) {
            return [
                'valid' => false,
                'error' => 'End time is required.',
                'code' => 'missing_end'
            ];
        }
        // Incomplete draft with only start time
        $sm = parseTimeToMinutes($startTrimmed);
        if ($sm === null) {
            return [
                'valid' => false,
                'error' => 'Start time is invalid.',
                'code' => 'invalid_start',
                'start_minutes' => null,
                'end_minutes' => null
            ];
        }
        if ($sm < $minMinutes || $sm > $maxMinutes) {
            return [
                'valid' => false,
                'error' => 'Events must be scheduled between 6:00 AM and 8:00 PM.',
                'code' => 'out_of_hours',
                'start_minutes' => $sm,
                'end_minutes' => null
            ];
        }
        return [
            'valid' => true,
            'error' => null,
            'code' => null,
            'start_minutes' => $sm,
            'end_minutes' => null
        ];
    }

    $startMinutes = parseTimeToMinutes($startTrimmed);
    if ($startMinutes === null) {
        return [
            'valid' => false,
            'error' => 'Start time is invalid.',
            'code' => 'invalid_start'
        ];
    }

    $endMinutes = parseTimeToMinutes($endTrimmed);
    if ($endMinutes === null) {
        return [
            'valid' => false,
            'error' => 'End time is invalid.',
            'code' => 'invalid_end'
        ];
    }

    if ($startMinutes < $minMinutes || $startMinutes > $maxMinutes || $endMinutes < $minMinutes || $endMinutes > $maxMinutes) {
        return [
            'valid' => false,
            'error' => 'Events must be scheduled between 6:00 AM and 8:00 PM.',
            'code' => 'out_of_hours',
            'start_minutes' => $startMinutes,
            'end_minutes' => $endMinutes
        ];
    }

    if ($endMinutes <= $startMinutes) {
        return [
            'valid' => false,
            'error' => 'End time must be later than the start time.',
            'code' => 'invalid_order',
            'start_minutes' => $startMinutes,
            'end_minutes' => $endMinutes
        ];
    }

    return [
        'valid' => true,
        'start_minutes' => $startMinutes,
        'end_minutes' => $endMinutes
    ];
}

/**
 * Validates multiple schedule rows independently.
 */
function validateScheduleRows(array $rows, bool $isRequired = true): array
{
    $allValid = true;
    $results = [];

    foreach ($rows as $index => $row) {
        $start = is_array($row) ? ($row['start_time'] ?? $row['start'] ?? null) : null;
        $end = is_array($row) ? ($row['end_time'] ?? $row['end'] ?? null) : null;

        $res = validateScheduleTimeRange($start, $end, $isRequired);
        $results[$index] = $res;
        if (!$res['valid']) {
            $allValid = false;
        }
    }

    return [
        'valid' => $allValid,
        'rows' => $results
    ];
}

/**
 * Objective 6: Proposal Escalation Alerts Helper
 *
 * Inspects pending proposals exceeding 3 days of inactivity (updated_at < NOW() - INTERVAL 3 DAY)
 * and dispatches escalation alerts (both in-app notification and email) to both the stalled reviewer
 * and the faculty proponent according to the workflow.
 *
 * Deduplicates notifications so the same inactivity window does not generate repeated alerts.
 */
function checkProposalEscalations(PDO $db, ?int $userId = null, ?string $role = null): array
{
    try {
        require_once __DIR__ . '/EmailService.php';

        if ($userId === null && function_exists('currentUser')) {
            $cur = currentUser();
            if ($cur) {
                $userId = (int)($cur['id'] ?? 0);
                $role   = $role ?? ($cur['role'] ?? null);
            }
        }

        $params = [];
        if (in_array($role, ['faculty', 'program_head'], true)) {
            $sql = "
                SELECT id, faculty_id, title, status, source, updated_at 
                FROM activities 
                WHERE faculty_id = ? 
                  AND status IN ('submitted', 'under_review', 'endorsed', 'pending_final_approval', 'resubmitted') 
                  AND updated_at < NOW() - INTERVAL 3 DAY
            ";
            $params = [$userId];
        } elseif ($role === 'admin1') {
            $sql = "
                SELECT id, faculty_id, title, status, source, updated_at 
                FROM activities 
                WHERE status IN ('under_review', 'submitted', 'resubmitted') 
                  AND updated_at < NOW() - INTERVAL 3 DAY
            ";
        } elseif ($role === 'admin2') {
            $sql = "
                SELECT id, faculty_id, title, status, source, updated_at 
                FROM activities 
                WHERE ((status IN ('submitted', 'endorsed')) OR (status IN ('under_review', 'resubmitted') AND source = 'faculty')) 
                  AND updated_at < NOW() - INTERVAL 3 DAY
            ";
        } elseif ($role === 'dean') {
            $sql = "
                SELECT id, faculty_id, title, status, source, updated_at 
                FROM activities 
                WHERE status = 'pending_final_approval' 
                  AND updated_at < NOW() - INTERVAL 3 DAY
            ";
        } else {
            // Broad / system-wide check
            $sql = "
                SELECT id, faculty_id, title, status, source, updated_at 
                FROM activities 
                WHERE status IN ('submitted', 'under_review', 'endorsed', 'pending_final_approval', 'resubmitted') 
                  AND updated_at < NOW() - INTERVAL 3 DAY
            ";
        }

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $stagnantActs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($stagnantActs)) {
            return ['checked' => 0, 'notified' => 0];
        }

        $emailService = class_exists('EmailService') ? new EmailService() : null;
        $baseUrl = defined('BASE_URL') ? BASE_URL : '';
        $notifiedCount = 0;

        $notifCheckStmt = $db->prepare("
            SELECT COUNT(*) 
            FROM notifications 
            WHERE user_id = ? 
              AND activity_id = ? 
              AND (message LIKE '%stagnant%' OR message LIKE '%Escalation%') 
              AND created_at > ?
        ");

        $insertNotifStmt = $db->prepare("
            INSERT INTO notifications (user_id, activity_id, message) 
            VALUES (?, ?, ?)
        ");

        $userStmt = $db->prepare("SELECT id, name, email, role FROM users WHERE id = ?");
        $reviewersByRoleStmt = $db->prepare("SELECT id, name, email, role FROM users WHERE role = ?");

        foreach ($stagnantActs as $act) {
            $actId = (int)$act['id'];
            $title = sanitize($act['title'] ?? 'Untitled Proposal');
            $status = $act['status'];
            $source = $act['source'] ?? 'faculty';
            $updatedAt = $act['updated_at'];

            // Determine stalled reviewer role
            $reviewerRole = null;
            if (in_array($status, ['under_review', 'submitted', 'resubmitted'], true)) {
                $reviewerRole = 'admin1';
            } elseif ($status === 'pending_final_approval') {
                $reviewerRole = 'dean';
            }

            $targets = [];

            // 1. Reviewer target(s)
            if ($reviewerRole !== null) {
                $reviewersByRoleStmt->execute([$reviewerRole]);
                $revRows = $reviewersByRoleStmt->fetchAll(PDO::FETCH_ASSOC);

                $revLink = match($reviewerRole) {
                    'admin1' => "{$baseUrl}/admin1/review.php?id={$actId}",
                    'admin2' => "{$baseUrl}/admin2/review.php?id={$actId}",
                    'dean'   => "{$baseUrl}/dean/review.php?id={$actId}",
                    default  => "{$baseUrl}/index.php",
                };

                $revMsg = ($reviewerRole === 'dean')
                    ? "Escalation Alert: Proposal '{$title}' has been pending final approval for 3 days and requires attention."
                    : "Escalation Alert: Proposal '{$title}' has been pending review for 3 days and requires attention.";

                $revSubject = "Escalation Alert: Proposal Pending Review - {$title}";

                foreach ($revRows as $rev) {
                    $targets[] = [
                        'user'    => $rev,
                        'message' => $revMsg,
                        'subject' => $revSubject,
                        'link'    => $revLink,
                    ];
                }
            }

            // 2. Faculty proponent target
            if (!empty($act['faculty_id'])) {
                $userStmt->execute([$act['faculty_id']]);
                $facultyUser = $userStmt->fetch(PDO::FETCH_ASSOC);
                if ($facultyUser) {
                    $targets[] = [
                        'user'    => $facultyUser,
                        'message' => "Your proposal '{$title}' has been stagnant under review for 3 days.",
                        'subject' => "Proposal Update: Review Stagnant - {$title}",
                        'link'    => "{$baseUrl}/faculty/proposal-view.php?id={$actId}",
                    ];
                }
            }

            // Process targets with deduplication
            foreach ($targets as $target) {
                $u = $target['user'];
                $uId = (int)$u['id'];

                // Deduplication check: Has this user already received a stagnant/escalation notification after updatedAt?
                $notifCheckStmt->execute([$uId, $actId, $updatedAt]);
                if ((int)$notifCheckStmt->fetchColumn() === 0) {
                    // In-App Notification
                    $insertNotifStmt->execute([$uId, $actId, $target['message']]);
                    $notifiedCount++;

                    // Automated Email Notification (safely handled & logged)
                    if ($emailService && !empty($u['email'])) {
                        try {
                            $emailService->sendNotification(
                                $u['email'],
                                $u['name'] ?? 'User',
                                $target['subject'],
                                $title,
                                $status,
                                $target['message'],
                                $target['link'],
                                $actId,
                                'proposal_escalated'
                            );
                        } catch (\Throwable $e) {
                            error_log("Failed sending escalation email for activity {$actId} to {$u['email']}: " . $e->getMessage());
                        }
                    }
                }
            }
        }

        return [
            'checked'  => count($stagnantActs),
            'notified' => $notifiedCount
        ];
    } catch (\Throwable $e) {
        error_log("checkProposalEscalations error: " . $e->getMessage());
        return ['checked' => 0, 'notified' => 0];
    }
}

/**
 * Return the unread notification count for the specified user.
 *
 * @param PDO $db
 * @param int $userId
 * @return int
 */
function getUnreadNotificationCount(PDO $db, int $userId): int
{
    try {
        $stmt = $db->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
        $stmt->execute([$userId]);
        return (int)$stmt->fetchColumn();
    } catch (\Throwable $e) {
        error_log("getUnreadNotificationCount error: " . $e->getMessage());
        return 0;
    }
}

/**
 * Return the user's recent notifications with activity details.
 *
 * @param PDO $db
 * @param int $userId
 * @param int $limit
 * @return array
 */
function getUserNotifications(PDO $db, int $userId, int $limit = 10): array
{
    try {
        $limit = max(1, (int)$limit);
        $stmt = $db->prepare("
            SELECT n.*, a.title AS activity_title
            FROM notifications n
            LEFT JOIN activities a ON n.activity_id = a.id
            WHERE n.user_id = ?
            ORDER BY n.created_at DESC, n.id DESC
            LIMIT {$limit}
        ");
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    } catch (\Throwable $e) {
        error_log("getUserNotifications error: " . $e->getMessage());
        return [];
    }
}

/**
 * Ensure task_reminder_logs, email_logs, and proposal_collaborators tables exist for production resilience
 */
function ensureTaskReminderLogsTable(PDO $db): void
{
    static $ensured = false;
    if ($ensured) return;
    try {
        $db->exec("
            CREATE TABLE IF NOT EXISTS task_reminder_logs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                task_id INT NOT NULL,
                activity_id INT NOT NULL,
                user_id INT NOT NULL,
                reminder_type VARCHAR(32) NOT NULL,
                task_status VARCHAR(32) NULL,
                due_date DATE NULL,
                completion_pct INT NULL,
                sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_task_reminder (task_id, reminder_type, user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $db->exec("
            CREATE TABLE IF NOT EXISTS email_logs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                recipient_email VARCHAR(180) NOT NULL,
                recipient_name VARCHAR(120) NOT NULL,
                subject VARCHAR(255) NOT NULL,
                activity_id INT NULL,
                notification_type VARCHAR(60) NOT NULL,
                delivery_method VARCHAR(30) NOT NULL DEFAULT 'phpmailer',
                status ENUM('sent','failed') NOT NULL DEFAULT 'sent',
                error_message TEXT NULL,
                sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $db->exec("
            CREATE TABLE IF NOT EXISTS proposal_collaborators (
                id INT AUTO_INCREMENT PRIMARY KEY,
                activity_id INT NOT NULL,
                user_id INT NOT NULL,
                role ENUM('owner', 'co_author', 'contributor') NOT NULL DEFAULT 'contributor',
                added_by INT NOT NULL,
                added_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                status ENUM('active', 'removed') NOT NULL DEFAULT 'active',
                UNIQUE KEY uniq_activity_user (activity_id, user_id),
                INDEX idx_collab_user (user_id, status),
                INDEX idx_collab_activity (activity_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $ensured = true;
    } catch (\Throwable $e) {
        // Table may already exist or user lacks DDL privilege; ignore safely
    }
}

/**
 * Task Progress Reminders Helper
 *
 * Inspects assigned activity tasks and generates reminders:
 * 1. Completed: When a task reaches 100% / Completed, notify the activity leader.
 * 2. About to be delayed: When due date is approaching (within 3 days) and task is not completed,
 *    notify the assigned member (task-specific reminder) and activity leader (monitoring reminder).
 * 3. Delayed: When due date has passed or status is Delayed, and task is not completed,
 *    notify the assigned member (task-specific reminder) and activity leader (monitoring reminder).
 *
 * Channels:
 * - In-app notification (notifications table)
 * - Email / Outlook notification (EmailService & email_logs)
 *
 * Deduplication:
 * - Stored in task_reminder_logs to ensure no repeat notifications for the same condition.
 * - When task state or due date changes, the next appropriate reminder is generated.
 *
 * Security:
 * - Notifications are strictly routed to the assigned member and activity leader.
 * - Dean / Admin receive no individual task notification spam.
 *
 * @param PDO $db
 * @param int|null $userId
 * @param string|null $role
 * @param int|null $activityId
 * @return array
 */
function checkTaskProgressReminders(PDO $db, ?int $userId = null, ?string $role = null, ?int $activityId = null): array
{
    try {
        ensureTaskReminderLogsTable($db);
        require_once __DIR__ . '/EmailService.php';

        if ($userId === null && function_exists('currentUser')) {
            $cur = currentUser();
            if ($cur) {
                $userId = (int)($cur['id'] ?? 0);
                $role   = $role ?? ($cur['role'] ?? null);
            }
        }

        $whereClauses = ["a.status NOT IN ('rejected', 'draft')"];
        $params = [];

        if ($activityId !== null && $activityId > 0) {
            $whereClauses[] = "ft.activity_id = ?";
            $params[] = $activityId;
        } elseif ($userId !== null && $userId > 0 && in_array($role, ['faculty', 'program_head'], true)) {
            $whereClauses[] = "(a.faculty_id = ? OR ft.assigned_user_id = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }

        $whereSql = implode(' AND ', $whereClauses);

        $sql = "
            SELECT ft.id, ft.activity_id, ft.assigned_user_id, ft.faculty_name,
                   ft.task_title, ft.assigned_task, ft.task_description, ft.contribution_desc,
                   ft.role_in_event, ft.due_date, ft.status, ft.completion_pct, ft.updated_at,
                   a.title as activity_title, a.faculty_id as leader_id, a.status as activity_status,
                   u_leader.name as leader_name, u_leader.email as leader_email,
                   u_assigned.name as assigned_name, u_assigned.email as assigned_email
            FROM faculty_tasks ft
            JOIN activities a ON ft.activity_id = a.id
            JOIN users u_leader ON a.faculty_id = u_leader.id
            LEFT JOIN users u_assigned ON ft.assigned_user_id = u_assigned.id
            WHERE {$whereSql}
            ORDER BY ft.id ASC
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($tasks)) {
            return ['checked' => 0, 'notified' => 0, 'reminders' => []];
        }

        $today = date('Y-m-d');
        $emailService = class_exists('EmailService') ? new EmailService() : null;
        $baseUrl = defined('BASE_URL') ? BASE_URL : '';
        $notifiedCount = 0;
        $generatedReminders = [];

        $checkLogStmt = $db->prepare("
            SELECT id, due_date, task_status, completion_pct, reminder_type 
            FROM task_reminder_logs 
            WHERE task_id = ? AND reminder_type = ? AND user_id = ?
            ORDER BY id DESC LIMIT 1
        ");

        $insertLogStmt = $db->prepare("
            INSERT INTO task_reminder_logs (task_id, activity_id, user_id, reminder_type, task_status, due_date, completion_pct)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");

        $insertNotifStmt = $db->prepare("
            INSERT INTO notifications (user_id, activity_id, message)
            VALUES (?, ?, ?)
        ");

        foreach ($tasks as $t) {
            $taskId = (int)$t['id'];
            $actId = (int)$t['activity_id'];
            $taskTitle = trim($t['task_title'] ?: ($t['assigned_task'] ?: 'Untitled Task'));
            $activityTitle = trim($t['activity_title'] ?: 'Activity');
            $rawDueDate = !empty($t['due_date']) ? date('Y-m-d', strtotime($t['due_date'])) : null;
            $status = trim($t['status'] ?: 'Not Started');
            $completionPct = (int)($t['completion_pct'] ?? 0);
            $leaderId = (int)$t['leader_id'];
            $leaderName = trim($t['leader_name'] ?: 'Activity Leader');
            $leaderEmail = trim($t['leader_email'] ?: '');
            $assignedUserId = !empty($t['assigned_user_id']) ? (int)$t['assigned_user_id'] : null;
            $assignedName = trim($t['assigned_name'] ?: ($t['faculty_name'] ?: 'Assigned Member'));
            $assignedEmail = trim($t['assigned_email'] ?: '');

            $isCompleted = ($status === 'Completed' || $completionPct >= 100);

            $reminderType = null;
            if ($isCompleted) {
                $reminderType = 'completed';
            } else {
                $isOverdue = (!empty($rawDueDate) && $rawDueDate < $today);
                $isExplicitDelayed = ($status === 'Delayed');

                if ($isOverdue || $isExplicitDelayed) {
                    $reminderType = 'delayed';
                } elseif (!empty($rawDueDate)) {
                    $diffDays = (int)ceil((strtotime($rawDueDate) - strtotime($today)) / 86400);
                    if ($diffDays >= 0 && $diffDays <= 3) {
                        $reminderType = 'due_soon';
                    }
                }
            }

            if (!$reminderType) {
                continue;
            }

            $targets = [];
            $viewLink = "{$baseUrl}/faculty/view-activity.php?id={$actId}";
            $dueDateDisplay = $rawDueDate ? date('M j, Y', strtotime($rawDueDate)) : 'No due date';

            if ($reminderType === 'completed') {
                $msg = ($assignedUserId && $assignedUserId !== $leaderId)
                    ? "Task Completed: Task '{$taskTitle}' assigned to {$assignedName} in '{$activityTitle}' has reached 100% / Completed."
                    : "Task Completed: Task '{$taskTitle}' in '{$activityTitle}' has reached 100% / Completed.";

                $targets[] = [
                    'user_id'      => $leaderId,
                    'name'         => $leaderName,
                    'email'        => $leaderEmail,
                    'is_leader'    => true,
                    'message'      => $msg,
                    'subject'      => "Task Completed: {$taskTitle} - {$activityTitle}",
                    'status_label' => 'Completed',
                    'link'         => $viewLink,
                ];
            } elseif ($reminderType === 'due_soon') {
                if ($assignedUserId) {
                    $targets[] = [
                        'user_id'      => $assignedUserId,
                        'name'         => $assignedName,
                        'email'        => $assignedEmail,
                        'is_leader'    => false,
                        'message'      => "Task Reminder: Task '{$taskTitle}' in '{$activityTitle}' is approaching its deadline (Due: {$dueDateDisplay}). Current progress: {$completionPct}%.",
                        'subject'      => "Task Due Soon: {$taskTitle} - {$activityTitle}",
                        'status_label' => 'Due Soon',
                        'link'         => $viewLink,
                    ];
                }

                if ($leaderId && $leaderId !== $assignedUserId) {
                    $targets[] = [
                        'user_id'      => $leaderId,
                        'name'         => $leaderName,
                        'email'        => $leaderEmail,
                        'is_leader'    => true,
                        'message'      => "Task Monitoring: Task '{$taskTitle}' assigned to {$assignedName} in '{$activityTitle}' is approaching its deadline (Due: {$dueDateDisplay}). Current progress: {$completionPct}%.",
                        'subject'      => "Task Approaching Deadline: {$taskTitle} - {$activityTitle}",
                        'status_label' => 'Due Soon',
                        'link'         => $viewLink,
                    ];
                }
            } elseif ($reminderType === 'delayed') {
                if ($assignedUserId) {
                    $targets[] = [
                        'user_id'      => $assignedUserId,
                        'name'         => $assignedName,
                        'email'        => $assignedEmail,
                        'is_leader'    => false,
                        'message'      => "Task Delayed: Task '{$taskTitle}' in '{$activityTitle}' is delayed (Due: {$dueDateDisplay}). Current progress: {$completionPct}%. Please update progress or submit deliverable.",
                        'subject'      => "Task Delayed Alert: {$taskTitle} - {$activityTitle}",
                        'status_label' => 'Delayed',
                        'link'         => $viewLink,
                    ];
                }

                if ($leaderId && $leaderId !== $assignedUserId) {
                    $targets[] = [
                        'user_id'      => $leaderId,
                        'name'         => $leaderName,
                        'email'        => $leaderEmail,
                        'is_leader'    => true,
                        'message'      => "Task Monitoring Alert: Task '{$taskTitle}' assigned to {$assignedName} in '{$activityTitle}' is delayed (Due: {$dueDateDisplay}). Current progress: {$completionPct}%.",
                        'subject'      => "Task Monitoring: Task Delayed - {$taskTitle}",
                        'status_label' => 'Delayed',
                        'link'         => $viewLink,
                    ];
                }
            }

            foreach ($targets as $target) {
                $tUserId = (int)$target['user_id'];
                if (!$tUserId) continue;

                $checkLogStmt->execute([$taskId, $reminderType, $tUserId]);
                $lastLog = $checkLogStmt->fetch(PDO::FETCH_ASSOC);

                $shouldSend = false;
                if (!$lastLog) {
                    $shouldSend = true;
                } else {
                    if ($reminderType === 'due_soon' || $reminderType === 'delayed') {
                        if ($lastLog['due_date'] !== $rawDueDate) {
                            $shouldSend = true;
                        }
                    }
                }

                if ($shouldSend) {
                    $insertNotifStmt->execute([$tUserId, $actId, $target['message']]);

                    $insertLogStmt->execute([
                        $taskId,
                        $actId,
                        $tUserId,
                        $reminderType,
                        $status,
                        $rawDueDate,
                        $completionPct
                    ]);

                    if ($emailService && !empty($target['email'])) {
                        try {
                            $emailService->sendNotification(
                                $target['email'],
                                $target['name'],
                                $target['subject'],
                                $activityTitle,
                                $target['status_label'],
                                $target['message'],
                                $target['link'],
                                $actId,
                                "task_{$reminderType}_{$taskId}"
                            );
                        } catch (\Throwable $e) {
                            error_log("Failed sending task reminder email for task {$taskId} to {$target['email']}: " . $e->getMessage());
                        }
                    }

                    $notifiedCount++;
                    $generatedReminders[] = [
                        'task_id'       => $taskId,
                        'activity_id'   => $actId,
                        'user_id'       => $tUserId,
                        'reminder_type' => $reminderType,
                        'recipient'     => $target['name'],
                        'message'       => $target['message']
                    ];
                }
            }
        }

        return [
            'checked'   => count($tasks),
            'notified'  => $notifiedCount,
            'reminders' => $generatedReminders
        ];
    } catch (\Throwable $e) {
        error_log("checkTaskProgressReminders error: " . $e->getMessage());
        return ['checked' => 0, 'notified' => 0, 'reminders' => []];
    }
}

// Post-Activity Compliance calculation helper
require_once __DIR__ . '/compliance_helper.php';

/**
 * Determines whether an activity is a large event that requires budget clearance.
 *
 * @param array $activity Activity record.
 * @param float|null $totalBudget Total calculated budget for materials (optional).
 * @return bool True if clearance is required.
 */
function isLargeEventClearanceRequired(array $activity, ?float $totalBudget = null): bool
{
    if (!empty($activity['clearance_required'])) {
        return true;
    }
    if ($totalBudget !== null && $totalBudget > 0) {
        return true;
    }
    if ($totalBudget === null && !empty($activity['id'])) {
        try {
            $db = getDB();
            $stmt = $db->prepare("SELECT SUM(est_cost * quantity) FROM materials WHERE activity_id = ?");
            $stmt->execute([$activity['id']]);
            $sum = (float)$stmt->fetchColumn();
            if ($sum > 0) {
                return true;
            }
        } catch (Throwable $e) {}
    }
    return false;
}

/**
 * Returns a structured descriptor and HTML badge for large-event clearance.
 *
 * @param array $activity Activity record.
 * @param float|null $totalBudget Total calculated budget (optional).
 * @return array Clearance information.
 */
function getActivityClearanceInfo(array $activity, ?float $totalBudget = null): array
{
    $required = isLargeEventClearanceRequired($activity, $totalBudget);
    $obtained = isset($activity['clearance_obtained']) && $activity['clearance_obtained'] !== null
        ? (int)$activity['clearance_obtained']
        : null;

    if (!$required) {
        return [
            'required' => false,
            'obtained' => null,
            'status'   => 'Not Required',
            'label'    => 'Not Required (Ordinary Event)',
            'badge'    => '<span class="badge badge-secondary" style="font-size:0.75rem;">Clearance Not Required</span>',
            'notes'    => $activity['clearance_notes'] ?? null
        ];
    }

    if ($obtained === 1) {
        return [
            'required' => true,
            'obtained' => 1,
            'status'   => 'Obtained',
            'label'    => 'Clearance Obtained (School Admin / President)',
            'badge'    => '<span class="badge badge-success" style="font-size:0.75rem; background:#10b981; color:#fff;">✓ Clearance Obtained</span>',
            'notes'    => $activity['clearance_notes'] ?? null
        ];
    }

    if ($obtained === 0) {
        return [
            'required' => true,
            'obtained' => 0,
            'status'   => 'Not Obtained',
            'label'    => 'Clearance Not Obtained',
            'badge'    => '<span class="badge badge-danger" style="font-size:0.75rem; background:#ef4444; color:#fff;">✕ Clearance Not Obtained</span>',
            'notes'    => $activity['clearance_notes'] ?? null
        ];
    }

    return [
        'required' => true,
        'obtained' => null,
        'status'   => 'Pending',
        'label'    => 'Clearance Pending / Required',
        'badge'    => '<span class="badge badge-warning" style="font-size:0.75rem" background:#f59e0b; color:#fff;">⏳ Clearance Required</span>',
        'notes'    => $activity['clearance_notes'] ?? null
    ];
}

/**
 * Generates an automatic PDF snapshot of a proposal and syncs it to OneDrive.
 * Non-blocking: ordinary proposal workflows will not be blocked or failed.
 *
 * @param int $activityId
 * @param string $trigger 'submitted' | 'resubmitted' | 'approved'
 * @param int|null $userId
 * @param OneDriveService|null $service
 * @return array|null
 */
function syncProposalPdfSnapshot(int $activityId, string $trigger = 'submitted', ?int $userId = null, ?OneDriveService $service = null): ?array {
    try {
        if (!function_exists('getDB')) {
            require_once __DIR__ . '/../config/database.php';
        }
        $db = getDB();
        if (!$db) return null;

        require_once __DIR__ . '/ProposalPdfService.php';
        return ProposalPdfService::syncProposalSnapshot($db, $activityId, $trigger, $userId, $service);
    } catch (\Throwable $t) {
        error_log("Failed to create proposal PDF snapshot for activity {$activityId}: " . $t->getMessage());
        return null;
    }
}

/**
 * Dispatches an in-app notification and email to a faculty member when assigned a task.
 *
 * @param PDO $db
 * @param int $assignedUserId
 * @param int $activityId
 * @param string $taskTitle
 * @param string|null $dueDate
 * @return bool
 */
function sendTaskAssignmentNotification(PDO $db, int $assignedUserId, int $activityId, string $taskTitle, ?string $dueDate = null): bool
{
    if ($assignedUserId <= 0 || $activityId <= 0) {
        return false;
    }

    try {
        $uStmt = $db->prepare("SELECT id, name, email FROM users WHERE id = ? LIMIT 1");
        $uStmt->execute([$assignedUserId]);
        $assignee = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$assignee) {
            return false;
        }

        $aStmt = $db->prepare("SELECT id, title FROM activities WHERE id = ? LIMIT 1");
        $aStmt->execute([$activityId]);
        $activity = $aStmt->fetch(PDO::FETCH_ASSOC);
        $activityTitle = trim($activity['title'] ?? 'Activity');
        $cleanTaskTitle = trim($taskTitle ?: 'Task Assignment');

        $dueDateDisplay = !empty($dueDate) ? ' (Due: ' . date('M j, Y', strtotime($dueDate)) . ')' : '';
        $msg = "Task Assignment: You have been assigned to '{$cleanTaskTitle}' in '{$activityTitle}'{$dueDateDisplay}.";

        // Insert in-app notification
        $notifStmt = $db->prepare("INSERT INTO notifications (user_id, activity_id, message) VALUES (?, ?, ?)");
        $notifStmt->execute([$assignedUserId, $activityId, $msg]);

        // Dispatch Email if EmailService is available
        require_once __DIR__ . '/EmailService.php';
        $emailService = new EmailService();
        $baseUrl = defined('BASE_URL') ? BASE_URL : '';
        $viewLink = "{$baseUrl}/faculty/view-activity.php?id={$activityId}";
        $subject = "Task Assignment: {$cleanTaskTitle} - {$activityTitle}";

        if (!empty($assignee['email'])) {
            try {
                $emailService->sendNotification(
                    $assignee['email'],
                    $assignee['name'] ?: 'Faculty Member',
                    $subject,
                    $activityTitle,
                    'Assigned',
                    $msg,
                    $viewLink,
                    $activityId,
                    'task_assignment'
                );
            } catch (\Throwable $mailEx) {
                error_log("Failed to send task assignment email: " . $mailEx->getMessage());
            }
        }
        return true;
    } catch (\Throwable $t) {
        error_log("Failed to send task assignment notification: " . $t->getMessage());
        return false;
    }
}

/**
 * Normalizes department string for robust comparison across formats:
 * - 'IT Department', 'IT', 'Information Technology Department' -> 'IT'
 * - 'THM Department', 'THM', 'Hospitality and Tourism' -> 'THM'
 * - 'G.E. Department', 'GE', 'General Education Department' -> 'GE'
 */
/**
 * Resolves the department string for the given user (or current session user),
 * falling back to a database lookup if the session/array department is empty.
 */
function resolveUserDepartment(?PDO $db = null, ?array $user = null): string
{
    $dept = trim((string)($user['dept'] ?? $user['department'] ?? $_SESSION['user_dept'] ?? ''));
    $userId = (int)($user['id'] ?? $_SESSION['user_id'] ?? 0);
    if ($dept === '' && $userId > 0) {
        $db = $db ?: (function_exists('getDB') ? getDB() : ($GLOBALS['testDb'] ?? null));
        if ($db) {
            try {
                $stmt = $db->prepare("SELECT department FROM users WHERE id = ? LIMIT 1");
                $stmt->execute([$userId]);
                $dept = trim((string)$stmt->fetchColumn());
                if ($dept !== '' && isset($_SESSION)) {
                    $_SESSION['user_dept'] = $dept;
                }
            } catch (\Throwable $e) {
                // Ignore DB lookup errors
            }
        }
    }
    return $dept;
}

/**
 * Builds a safe, normalized SQL condition matching all naming variants of a department
 * (IT Department, THM Department, G.E. Department) on the specified SQL column expression.
 * Never matches across different departments.
 */
function buildDepartmentSqlCondition(string $columnExpr, ?string $dept): string
{
    $norm = normalizeDepartmentName($dept);
    if ($norm === 'IT') {
        return "({$columnExpr} IN ('IT Department', 'Information Technology Department', 'IT', 'Information Technology', 'I.T. Department') OR {$columnExpr} LIKE '%Information Technology%')";
    }
    if ($norm === 'THM') {
        return "({$columnExpr} IN ('THM Department', 'Tourism and Hospitality Management', 'Hospitality and Tourism Management', 'THM', 'Tourism & Hospitality Management') OR {$columnExpr} LIKE '%THM%' OR {$columnExpr} LIKE '%Tourism%' OR {$columnExpr} LIKE '%Hospitality%')";
    }
    if ($norm === 'GE') {
        return "({$columnExpr} IN ('G.E. Department', 'General Education Department', 'GE Department', 'GE', 'G.E.', 'General Education') OR {$columnExpr} LIKE '%G.E%' OR {$columnExpr} LIKE '%General Education%')";
    }
    if ($norm === '') {
        return "(1=0)";
    }
    $db = function_exists('getDB') ? getDB() : ($GLOBALS['testDb'] ?? null);
    $quoted = $db ? $db->quote(trim((string)$dept)) : "'" . addslashes(trim((string)$dept)) . "'";
    return "({$columnExpr} = {$quoted})";
}

/**
 * Returns department-specific metadata, labels, and official faculty roster
 * for the IT, THM, and G.E. Program Head dashboards.
 */
function getDepartmentDashboardConfig(?string $dept): array
{
    $norm = normalizeDepartmentName($dept);
    $rosters = [
        'IT' => [
            'code' => 'IT',
            'short_label' => 'IT Department',
            'full_label' => 'Information Technology Department',
            'dashboard_title' => 'IT Program Head Dashboard',
            'subtitle' => 'Information Technology Department — Proposals, Activities, Faculty, Tasks & Schedules',
            'roster' => [
                'Mr. Dave Lord M. Rubaya',
                'Ms. Michelle Carlos, MAEd, LPT',
                'Mr. Ar-Jay C. Agbayani',
                'Ms. Emilou G. Magnaye, LPT',
                'Mr. John Cedrick Agapito',
                'Mr. Jedekiah Veloso',
                'Mr. Shintaro Lagare',
                'Mr. Geo V. De Leon',
                'Ms. Johainna Kristel T. Montejo',
                'Mr. Felmar Solbita',
                'Mr. Michael André Sayson',
            ],
        ],
        'THM' => [
            'code' => 'THM',
            'short_label' => 'THM Department',
            'full_label' => 'Tourism & Hospitality Management Department',
            'dashboard_title' => 'THM Program Head Dashboard',
            'subtitle' => 'THM Department — Proposals, Activities, Faculty, Tasks & Schedules',
            'roster' => [
                'Mr. Aldwin D. Alminar, LPT',
                'Ms. Andrea J. Gatbunton, LPT',
                'Ms. Divine Grace E. Ibarrola, LPT',
                'Ms. Mary Darlene A. Mariano, LPT',
                'Ms. Julieta Caridad C. Cruz',
                'Mr. Exequiel L. Magnipis',
                'Mr. Frankie Chiu, RN, MBA',
            ],
        ],
        'GE' => [
            'code' => 'GE',
            'short_label' => 'G.E. Department',
            'full_label' => 'General Education Department',
            'dashboard_title' => 'G.E. Program Head Dashboard',
            'subtitle' => 'General Education Department — Proposals, Activities, Faculty, Tasks & Schedules',
            'roster' => [
                'Mr. Tristan S. Unabia',
                'Mr. Ian Jade C. Barangan, LPT',
                'Mr. Eulysses Neil Patrick B. Edquilag, LPT',
                'Mr. Gregg Anthony J. Rana',
                'Mr. Ricky E. Manliguis, LPT',
                'Ms. Regina Kate D. Dominguez, LPT',
                'Mr. Benedicto A. Arnoco, LPT',
                'Ms. Jennylyn Q. Abarra, MAEd PE, LPT',
                'Ms. Ruby Ann G. Dasalla, LPT',
                'Ms. Perine O. Dela Cruz, LPT',
            ],
        ],
    ];

    if (isset($rosters[$norm])) {
        return $rosters[$norm];
    }

    $cleanLabel = trim((string)$dept) ?: 'Department';
    return [
        'code' => $norm ?: 'DEPT',
        'short_label' => $cleanLabel,
        'full_label' => $cleanLabel,
        'dashboard_title' => $cleanLabel . ' Program Head Dashboard',
        'subtitle' => $cleanLabel . ' — Proposals, Activities, Faculty, Tasks & Schedules',
        'roster' => [],
    ];
}

function normalizeDepartmentName(?string $dept): string
{
    if (!$dept) {
        return '';
    }
    $clean = strtoupper(trim($dept));
    if (str_contains($clean, 'THM') || str_contains($clean, 'HOSPITALITY') || str_contains($clean, 'TOURISM')) {
        return 'THM';
    }
    if (str_contains($clean, 'GE') || str_contains($clean, 'G.E') || str_contains($clean, 'GENERAL')) {
        return 'GE';
    }
    if (preg_match('/\b(IT|I\.T)\b/', $clean) || str_contains($clean, 'INFORMATION') || str_contains($clean, 'TECHNOLOGY')) {
        return 'IT';
    }
    return $clean;
}

/**
 * Check whether a user has permission to access (view or modify) an activity.
 *
 * Access Rules:
 * - Dean, Admin 1, and Admin 2: Full access across departments for both 'view' and 'modify'.
 * - Faculty:
 *     - 'view': Allowed if user created the activity OR is assigned to any task in the activity.
 *     - 'modify': Allowed ONLY if user created the activity.
 * - Program Head:
 *     - 'view': Allowed if the activity belongs to their department (created by a faculty in their department
 *       or created by the program head), OR if the program head is assigned a task, OR if any faculty member
 *       from their department is assigned a task in this activity (shared / cross-department activity).
 *       Activities belonging exclusively to other departments are DENIED (false).
 *     - 'modify': Allowed ONLY if the activity belongs to their department (created by a faculty in their department
 *       or created by the program head). Modifying another department's activity is DENIED (false).
 */
if (!function_exists('buildAdmin2VisibleActivitySql')) {
    /**
     * Build SQL visibility filter for Admin 2 (Events Committee Head).
     * Excludes:
     * 1. Unsubmitted drafts (unless Admin 2 is creator or active collaborator).
     * 2. Student Organization proposals still at Stage 1 (submitted, under_review, resubmitted) awaiting Admin 1 endorsement.
     * 3. Proposals returned for revision or rejected by the first reviewer (Admin 1) that never reached or were returned/rejected at Stage 1.
 */
    function buildAdmin2VisibleActivitySql(int $admin2UserId, string $alias = 'a'): string
    {
        $uid = (int)$admin2UserId;
        return "(
            {$alias}.faculty_id = {$uid}
            OR EXISTS (
                SELECT 1 FROM proposal_collaborators pc
                WHERE pc.activity_id = {$alias}.id AND pc.user_id = {$uid} AND pc.status = 'active'
            )
            OR (
                {$alias}.status IN ('endorsed', 'pending_final_approval', 'pending_dean_approval', 'approved', 'completed')
                OR ({$alias}.source = 'faculty' AND {$alias}.status IN ('submitted', 'under_review', 'resubmitted'))
                OR (
                    {$alias}.status IN ('returned_for_revision', 'rejected')
                    AND EXISTS (
                        SELECT 1 FROM approval_logs al
                        JOIN users u_rev ON al.reviewer_id = u_rev.id
                        WHERE al.activity_id = {$alias}.id
                          AND (al.reviewer_id = {$uid} OR u_rev.role IN ('admin2', 'dean'))
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM approval_logs al_last
                        JOIN users u_last ON al_last.reviewer_id = u_last.id
                        WHERE al_last.activity_id = {$alias}.id
                          AND u_last.role = 'admin1'
                          AND al_last.action IN ('returned', 'rejected', 'returned_for_revision')
                          AND al_last.id = (SELECT MAX(al_max.id) FROM approval_logs al_max WHERE al_max.activity_id = {$alias}.id)
                    )
                )
            )
        )";
    }
}

if (!function_exists('buildAdmin1ScopeSql')) {
    /**
     * Base organization/proponent scope for Student Organization Head (Admin 1) review queues.
 */
    function buildAdmin1ScopeSql(string $alias = 'a', string $userAlias = 'u'): string
    {
        return "{$alias}.source = 'student_org'";
    }
}

if (!function_exists('buildAdmin1NotArchivedSql')) {
    /**
     * Archive visibility condition shared by Admin 1 dashboard cards and proposal lists.
 */
    function buildAdmin1NotArchivedSql(PDO $db, string $alias = 'a'): string
    {
        if (function_exists('hasActivityArchiveColumn') && hasActivityArchiveColumn($db)) {
            return "({$alias}.is_archived IS NULL OR {$alias}.is_archived = 0)";
        }
        return "1=1";
    }
}

if (!function_exists('buildAdmin1AllActivitiesWhereSql')) {
    /**
     * Unified visibility filter for Admin 1 "All Activities" / "Total Proposals" card and list.
     * Strictly scoped to Student Organization proposals (excluding drafts and archived items);
     * Admin 1's own personal/faculty proposals live under "My Proposals" (faculty/activities.php).
 */
    function buildAdmin1AllActivitiesWhereSql(int $admin1UserId, PDO $db, string $alias = 'a'): string
    {
        $notArchived = buildAdmin1NotArchivedSql($db, $alias);
        return "{$alias}.source = 'student_org' AND {$alias}.status != 'draft' AND {$notArchived}";
    }
}

if (!function_exists('buildAdmin1StatusWhereSql')) {
    /**
     * Unified status + scope + archive filter for Admin 1 dashboard summary cards and sub-pages
     * (pending, approved, returned, rejected) so card counts always match list row counts.
 */
    function buildAdmin1StatusWhereSql(string $category, PDO $db, string $alias = 'a', string $userAlias = 'u', ?int $excludeUserId = null): string
    {
        $scope = buildAdmin1ScopeSql($alias, $userAlias);
        $notArchived = buildAdmin1NotArchivedSql($db, $alias);
        if ($excludeUserId === null && function_exists('currentUser')) {
            $curr = currentUser();
            if (($curr['role'] ?? '') === 'admin1') {
                $excludeUserId = (int)($curr['id'] ?? 0);
            }
        }
        $excludeSelf = ($excludeUserId && $excludeUserId > 0) ? " AND {$alias}.faculty_id != " . (int)$excludeUserId : '';
        $statusMap = [
            'pending'  => "{$alias}.status IN ('under_review', 'submitted', 'resubmitted')",
            'approved' => "{$alias}.status IN ('approved', 'endorsed', 'pending_final_approval', 'pending_dean_approval', 'completed')",
            'returned' => "{$alias}.status = 'returned_for_revision'",
            'rejected' => "{$alias}.status = 'rejected'",
        ];
        $statusSql = $statusMap[$category] ?? '1=0';
        return "{$scope} AND {$statusSql} AND {$notArchived}{$excludeSelf}";
    }
}

if (!function_exists('buildActivityNotArchivedSql')) {
    /**
     * Global archive visibility condition shared across all role dashboards and list pages.
 */
    function buildActivityNotArchivedSql(PDO $db, string $alias = 'a'): string
    {
        return buildAdmin1NotArchivedSql($db, $alias);
    }
}

if (!function_exists('buildFacultyVisibleScopeSql')) {
    /**
     * Base ownership / collaborator / assigned-task scope for Faculty & Program Head personal lists.
 */
    function buildFacultyVisibleScopeSql(int $userId, PDO $db, string $alias = 'a', bool $includeAssignedTasks = true): string
    {
        $uid = (int)$userId;
        $parts = ["{$alias}.faculty_id = {$uid}"];
        if (function_exists('hasCollaboratorsTable') && hasCollaboratorsTable($db)) {
            $parts[] = "EXISTS (SELECT 1 FROM proposal_collaborators pc WHERE pc.activity_id = {$alias}.id AND pc.user_id = {$uid} AND pc.status = 'active')";
        }
        if ($includeAssignedTasks && function_exists('hasFacultyTasksTable') && hasFacultyTasksTable($db)) {
            $parts[] = "({$alias}.status IN ('approved', 'completed') AND EXISTS (SELECT 1 FROM faculty_tasks ft WHERE ft.activity_id = {$alias}.id AND ft.assigned_user_id = {$uid}))";
        }
        return '(' . implode(' OR ', $parts) . ')';
    }
}

if (!function_exists('buildFacultyCategoryWhereSql')) {
    /**
     * Unified status + ownership + archive filter for Faculty & Program Head dashboard cards and sub-pages.
 */
    function buildFacultyCategoryWhereSql(string $category, int $userId, PDO $db, string $alias = 'a'): string
    {
        $uid = (int)$userId;
        $notArchived = buildActivityNotArchivedSql($db, $alias);
        $authorOrCollab = buildFacultyVisibleScopeSql($uid, $db, $alias, false);
        $fullScope = buildFacultyVisibleScopeSql($uid, $db, $alias, true);

        switch ($category) {
            case 'total':
                return "{$fullScope} AND ({$alias}.status != 'draft' OR {$alias}.faculty_id = {$uid}) AND {$notArchived}";
            case 'drafts':
                return "{$alias}.faculty_id = {$uid} AND {$alias}.status = 'draft' AND {$notArchived}";
            case 'pending':
                return "{$authorOrCollab} AND {$alias}.status IN ('submitted', 'under_review', 'endorsed', 'pending_final_approval', 'pending_dean_approval', 'resubmitted') AND {$notArchived}";
            case 'approved':
                return "{$fullScope} AND {$alias}.status = 'approved' AND {$notArchived}";
            case 'returned':
                return "{$authorOrCollab} AND {$alias}.status = 'returned_for_revision' AND {$notArchived}";
            case 'rejected':
                return "{$authorOrCollab} AND {$alias}.status = 'rejected' AND {$notArchived}";
            case 'completed':
                return "{$fullScope} AND {$alias}.status = 'completed' AND {$notArchived}";
            default:
                return '1=0';
        }
    }
}

if (!function_exists('buildAdmin2CategoryWhereSql')) {
    /**
     * Unified status + visibility + archive filter for Admin 2 dashboard cards and sub-pages.
 */
    function buildAdmin2CategoryWhereSql(string $category, int $admin2UserId, PDO $db, string $alias = 'a', string $userAlias = 'u'): string
    {
        $uid = (int)$admin2UserId;
        $visible = buildAdmin2VisibleActivitySql($uid, $alias);
        $notArchived = buildActivityNotArchivedSql($db, $alias);
        $excludeSelf = "{$alias}.faculty_id != {$uid}";

        switch ($category) {
            case 'total':
                return "{$visible} AND {$excludeSelf} AND {$notArchived}";
            case 'pending':
                return "(({$alias}.source = 'faculty' AND {$alias}.status IN ('submitted', 'under_review', 'resubmitted')) OR {$alias}.status = 'endorsed') AND {$excludeSelf} AND {$notArchived}";
            case 'approved':
                return "{$visible} AND {$alias}.status = 'approved' AND {$excludeSelf} AND {$notArchived}";
            case 'returned':
                return "{$visible} AND {$alias}.status = 'returned_for_revision' AND {$excludeSelf} AND {$notArchived}";
            case 'rejected':
                return "{$visible} AND {$alias}.status = 'rejected' AND {$excludeSelf} AND {$notArchived}";
            case 'completed':
                return "{$visible} AND {$alias}.status = 'completed' AND {$excludeSelf} AND {$notArchived}";
            default:
                return '1=0';
        }
    }
}

if (!function_exists('buildDeanCategoryWhereSql')) {
    /**
     * Unified status + visibility + archive filter for Dean dashboard cards and sub-pages.
 */
    function buildDeanCategoryWhereSql(string $category, int $deanUserId, PDO $db, string $alias = 'a'): string
    {
        $uid = (int)$deanUserId;
        $notArchived = buildActivityNotArchivedSql($db, $alias);
        $collabPart = (function_exists('hasCollaboratorsTable') && hasCollaboratorsTable($db))
            ? " OR EXISTS (SELECT 1 FROM proposal_collaborators pc WHERE pc.activity_id = {$alias}.id AND pc.user_id = {$uid} AND pc.status = 'active')"
            : '';

        switch ($category) {
            case 'total':
                return "({$alias}.status != 'draft' OR {$alias}.faculty_id = {$uid}{$collabPart}) AND {$notArchived}";
            case 'pending':
                return "{$alias}.status = 'pending_final_approval' AND {$notArchived}";
            case 'approved':
                return "{$alias}.status = 'approved' AND {$notArchived}";
            case 'returned':
                return "{$alias}.status = 'returned_for_revision' AND {$notArchived}";
            case 'rejected':
                return "{$alias}.status = 'rejected' AND {$notArchived}";
            case 'completed':
                return "{$alias}.status = 'completed' AND {$notArchived}";
            default:
                return '1=0';
        }
    }
}

/**
 * Determine if a user has access to view or modify an activity.
 * @param int $activityId
 * @param string $action 'view' or 'modify'
 * @param int|null $userId
 * @param string|null $userRole
 * @param string|null $userDept
 * @return bool
 */
function canUserAccessActivity(int $activityId, string $action = 'view', ?int $userId = null, ?string $userRole = null, ?string $userDept = null): bool
{
    if ($activityId <= 0) {
        return false;
    }

    if ($userId === null || $userRole === null) {
        if (function_exists('currentUser')) {
            $cur = currentUser();
            $userId   = $userId   ?? (int)($cur['id'] ?? 0);
            $userRole = $userRole ?? ($cur['role'] ?? '');
            $userDept = $userDept ?? ($cur['dept'] ?? '');
        } else {
            $userId   = $userId   ?? (int)($_SESSION['user_id'] ?? 0);
            $userRole = $userRole ?? ($_SESSION['user_role'] ?? '');
            $userDept = $userDept ?? ($_SESSION['user_dept'] ?? '');
        }
    }

    if (!$userId || !$userRole) {
        return false;
    }

    $db = function_exists('getDB') ? getDB() : ($GLOBALS['testDb'] ?? null);
    if (!$db) {
        return false;
    }

    // Fetch activity and creator details (including status for draft privacy enforcement)
    $stmt = $db->prepare("
        SELECT a.id, a.faculty_id, a.status, a.source, u.department AS creator_department, u.role AS creator_role
        FROM activities a
        LEFT JOIN users u ON a.faculty_id = u.id
        WHERE a.id = ?
        LIMIT 1
    ");
    $stmt->execute([$activityId]);
    $act = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$act) {
        return false;
    }

    $creatorId = (int)$act['faculty_id'];
    $creatorDept = (string)($act['creator_department'] ?? '');
    $creatorRole = (string)($act['creator_role'] ?? '');
    $actStatus = strtolower(trim((string)($act['status'] ?? 'draft')));
    $actSource = strtolower(trim((string)($act['source'] ?? 'faculty')));
    $isCreator = ($creatorId === (int)$userId);

    // STRICT GLOBAL DRAFT PRIVACY RULE:
    // Proposals saved as 'draft' are strictly private to the creator and explicitly invited active collaborators.
    if ($actStatus === 'draft') {
        if ($isCreator) {
            return true;
        }
        try {
            $collabStmt = $db->prepare("
                SELECT COUNT(*) FROM proposal_collaborators 
                WHERE activity_id = ? AND user_id = ? AND status = 'active'
            ");
            $collabStmt->execute([$activityId, $userId]);
            if ((int)$collabStmt->fetchColumn() > 0) {
                return true;
            }
        } catch (\PDOException $e) {
            // Fallback gracefully if table not yet migrated
        }
        return false;
    }

    // CAMPUS-WIDE READ-ONLY CALENDAR VISIBILITY RULE:
    // Approved, Ongoing, and Completed events are shared campus-wide on the Activity Calendar.
    // Any authenticated user may view their full details in read-only mode ('view'), while
    // modification ('modify') remains strictly restricted to creators, collaborators, and authorized approvers.
    if ($action === 'view' && in_array($actStatus, ['approved', 'ongoing', 'completed'], true)) {
        return true;
    }

    // 1. Admin 1 (Student Organization Head) reviewer access rules:
    // Admin 1 is strictly restricted to student organization proposals (source = 'student_org').
    // Faculty-initiated proposals bypass Admin 1 entirely and go straight to Admin 2 (Events Committee Head).
    // Admin 1 can only access faculty proposals if explicitly added as the creator or an active collaborator.
    if ($userRole === 'admin1') {
        if ($isCreator) {
            return true;
        }
        $isCollab = false;
        try {
            $collabStmt = $db->prepare("
                SELECT COUNT(*) FROM proposal_collaborators 
                WHERE activity_id = ? AND user_id = ? AND status = 'active'
            ");
            $collabStmt->execute([$activityId, $userId]);
            $isCollab = ((int)$collabStmt->fetchColumn() > 0);
        } catch (\PDOException $e) {}

        if ($action === 'modify') {
            return $isCollab;
        }

        // Action is 'view': allowed for student_org proposals or explicit collaborators
        return ($actSource === 'student_org' || $isCollab);
    }

    // 2. Admin 2 (Events Committee Head) reviewer access rules:
    // When editing (modify), only permitted if explicitly added as an active collaborator or creator.
    // When viewing, permitted on proposals that have reached the Events Committee stage (excluding Stage-1 student_org proposals and Stage-1 admin1 returns/rejections).
    if ($userRole === 'admin2') {
        if ($isCreator) {
            return true;
        }
        $isCollab = false;
        try {
            $collabStmt = $db->prepare("
                SELECT COUNT(*) FROM proposal_collaborators 
                WHERE activity_id = ? AND user_id = ? AND status = 'active'
            ");
            $collabStmt->execute([$activityId, $userId]);
            $isCollab = ((int)$collabStmt->fetchColumn() > 0);
        } catch (\PDOException $e) {
            $isCollab = false;
        }

        if ($action === 'modify') {
            return $isCollab;
        }
        if ($isCollab) {
            return true;
        }

        if (in_array($actStatus, ['endorsed', 'pending_final_approval', 'pending_dean_approval', 'approved', 'completed'], true)) {
            return true;
        }
        if ($actSource === 'faculty' && in_array($actStatus, ['submitted', 'under_review', 'resubmitted'], true)) {
            return true;
        }
        if (in_array($actStatus, ['returned_for_revision', 'rejected'], true)) {
            $revStmt = $db->prepare("
                SELECT COUNT(*) FROM approval_logs al
                JOIN users u_rev ON al.reviewer_id = u_rev.id
                WHERE al.activity_id = ? AND (al.reviewer_id = ? OR u_rev.role IN ('admin2', 'dean'))
            ");
            $revStmt->execute([$activityId, $userId]);
            $hasAdmin2OrDeanAction = ((int)$revStmt->fetchColumn() > 0);
            if (!$hasAdmin2OrDeanAction) {
                return false;
            }
            $lastStmt = $db->prepare("
                SELECT u_last.role, al_last.action
                FROM approval_logs al_last
                JOIN users u_last ON al_last.reviewer_id = u_last.id
                WHERE al_last.activity_id = ?
                ORDER BY al_last.id DESC
                LIMIT 1
            ");
            $lastStmt->execute([$activityId]);
            $lastRow = $lastStmt->fetch(PDO::FETCH_ASSOC);
            if ($lastRow && $lastRow['role'] === 'admin1' && in_array($lastRow['action'], ['returned', 'rejected', 'returned_for_revision'], true)) {
                return false;
            }
            return true;
        }
        return false;
    }

    // 2. Dean (Final Approver / Academic Head) access rules:
    // The Dean possesses institutional oversight to view all officially submitted proposals across
    // every department and activity source, regardless of current approval status.
    // Unsubmitted private drafts belonging to others remain strictly blocked (handled above at line 1961).
    if ($userRole === 'dean') {
        if ($action === 'modify') {
            if ($isCreator) {
                return true;
            }
            try {
                $collabStmt = $db->prepare("
                    SELECT COUNT(*) FROM proposal_collaborators 
                    WHERE activity_id = ? AND user_id = ? AND status = 'active'
                ");
                $collabStmt->execute([$activityId, $userId]);
                return ((int)$collabStmt->fetchColumn() > 0);
            } catch (\PDOException $e) {
                return false;
            }
        }

        // Action is 'view': Dean has institutional visibility over all submitted non-draft proposals
        return true;
    }

    // 3. Faculty access rules
    if ($userRole === 'faculty') {
        if ($isCreator) {
            return true;
        }

        // Active collaborator check (Co-Author or Contributor)
        try {
            $collabStmt = $db->prepare("
                SELECT COUNT(*) FROM proposal_collaborators 
                WHERE activity_id = ? AND user_id = ? AND status = 'active'
            ");
            $collabStmt->execute([$activityId, $userId]);
            if ((int)$collabStmt->fetchColumn() > 0) {
                return true;
            }
        } catch (\PDOException $e) {
            // Fallback gracefully if table not yet migrated
        }

        if ($action === 'modify') {
            return false;
        }
        // Action is 'view': Only allowed if the activity is ALREADY approved or completed and user is assigned a task
        if (in_array($actStatus, ['approved', 'completed'], true)) {
            $taskStmt = $db->prepare("SELECT COUNT(*) FROM faculty_tasks WHERE activity_id = ? AND assigned_user_id = ?");
            $taskStmt->execute([$activityId, $userId]);
            return ((int)$taskStmt->fetchColumn() > 0);
        }

        return false;
    }

    // 4. Program Head access rules (Strictly isolated to their own department: IT, THM, or G.E.)
    if ($userRole === 'program_head') {
        if ($isCreator) {
            return true;
        }

        // Active collaborator check (Co-Author or Contributor)
        try {
            $collabStmt = $db->prepare("
                SELECT COUNT(*) FROM proposal_collaborators 
                WHERE activity_id = ? AND user_id = ? AND status = 'active'
            ");
            $collabStmt->execute([$activityId, $userId]);
            if ((int)$collabStmt->fetchColumn() > 0) {
                return true;
            }
        } catch (\PDOException $e) {
            // Fallback gracefully
        }

        if (empty($userDept)) {
            $uStmt = $db->prepare("SELECT department FROM users WHERE id = ? LIMIT 1");
            $uStmt->execute([$userId]);
            $userDept = (string)$uStmt->fetchColumn();
        }

        // Program Head has full department-level visibility and management over non-draft
        // proposals and activities belonging to their own department (IT, THM, or G.E.),
        // and NO access to other departments' proposals or activities.
        if (!empty($userDept) && !empty($creatorDept)) {
            if (strcasecmp(trim($userDept), trim($creatorDept)) === 0) {
                return true;
            }
            $normUser = normalizeDepartmentName($userDept);
            $normCreator = normalizeDepartmentName($creatorDept);
            if ($normUser !== '' && $normUser === $normCreator) {
                return true;
            }
        }

        return false;
    }

    return false;
}

/**
 * Require that the current user has permission to access an activity,
 * otherwise respond with HTTP 403 Forbidden and terminate execution.
 *
 * @param int $activityId
 * @param string $action 'view' or 'modify'
 * @return void
 */
function requireActivityAccess(int $activityId, string $action = 'view'): void
{
    if (!canUserAccessActivity($activityId, $action)) {
        http_response_code(403);
        $isJson = (!empty($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) ||
                  (!empty($_SERVER['CONTENT_TYPE']) && str_contains($_SERVER['CONTENT_TYPE'], 'application/json')) ||
                  (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') ||
                  (isset($_SERVER['REQUEST_URI']) && str_contains($_SERVER['REQUEST_URI'], '/api/'));

        if ($isJson) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'success' => false,
                'error'   => 'Access denied: You do not have permission to ' . $action . ' this activity.'
            ]);
            exit;
        }

        die('Access denied: You do not have permission to ' . htmlspecialchars($action) . ' this activity.');
    }
}

// COLLABORATIVE PROPOSAL FUNCTIONS

if (!function_exists('formatCollaboratorRole')) {
    function formatCollaboratorRole(?string $role = 'contributor'): string {
        $safeRole = strtolower(trim((string)($role ?? '')));
        switch ($safeRole) {
            case 'owner':
                return 'Proposal Owner';
            case 'can_edit':
            case 'editor':
            case 'co_author':
            case 'co-author':
                return 'Collaborator (Can Edit)';
            case 'can_view':
            case 'viewer':
            case 'contributor':
            default:
                return 'Collaborator (Can View)';
        }
    }
}

if (!function_exists('getUserRoleLabel')) {
    function getUserRoleLabel(?string $role): string {
        $map = [
            'admin1'       => 'Student Organization Head',
            'admin2'       => 'Events Committee Head',
            'dean'         => 'Dean',
            'program_head' => 'Program Head',
            'faculty'      => 'Faculty',
        ];
        $norm = strtolower(trim((string)$role));
        return $map[$norm] ?? (ucwords(str_replace('_', ' ', (string)$role)) ?: 'User');
    }
}

if (!function_exists('getRoleOfficeLabel')) {
    function getRoleOfficeLabel(string $role, string $dept = ''): string {
        $norm = strtolower(trim($role));
        if ($norm === 'program_head') {
            return 'STI College Marikina · ' . ($dept ?: 'Department Head Office');
        }
        if ($norm === 'admin1') {
            return 'STI College Marikina · Student Organizations Office';
        }
        if ($norm === 'admin2') {
            return 'STI College Marikina · Events Committee Office';
        }
        return 'STI College Marikina · Office of the Dean';
    }
}

if (!function_exists('getRoleReportTitle')) {
    function getRoleReportTitle(string $role): string {
        $norm = strtolower(trim($role));
        if ($norm === 'program_head') {
            return 'Department Activity Performance and KPI Report';
        }
        if ($norm === 'admin1') {
            return 'Student Organization Activity Performance and Compliance Report';
        }
        if ($norm === 'admin2') {
            return 'Events Committee Activity Performance and Compliance Report';
        }
        return 'Institutional Activity Performance and Compliance Report';
    }
}

if (!function_exists('getProposalCollaborators')) {
    /**
     * Retrieves active assigned collaborators for an activity, strictly excluding the proposal owner
     * unless $includeOwner is explicitly requested (e.g., for internal change notifications).
     */
    function getProposalCollaborators(int $activityId, ?PDO $db = null, bool $includeOwner = false): array {
        if ($activityId <= 0) return [];
        $db = $db ?? (function_exists('getDB') ? getDB() : null);
        if (!$db) return [];

        // 1. Get proposal owner from activities
        $actStmt = $db->prepare("
            SELECT a.id, a.faculty_id, a.status, u.name, u.email, u.department, u.role as system_role
            FROM activities a
            JOIN users u ON a.faculty_id = u.id
            WHERE a.id = ?
            LIMIT 1
        ");
        $actStmt->execute([$activityId]);
        $owner = $actStmt->fetch(PDO::FETCH_ASSOC);
        if (!$owner) return [];

        $ownerId  = (int)$owner['faculty_id'];
        $ownerKey = function_exists('cleanFacultyNameKey') ? cleanFacultyNameKey((string)$owner['name']) : strtolower(trim((string)$owner['name']));
        $seenKeys = $ownerKey !== '' ? [$ownerKey => true] : [];
        $collaborators = [];

        if ($includeOwner) {
            $collaborators[] = [
                'id'             => 0,
                'activity_id'    => $activityId,
                'user_id'        => $ownerId,
                'role'           => 'owner',
                'role_label'     => 'Proposal Owner',
                'name'           => $owner['name'],
                'email'          => $owner['email'],
                'department'     => $owner['department'],
                'system_role'    => $owner['system_role'],
                'added_by'       => $ownerId,
                'added_by_name'  => $owner['name'],
                'added_at'       => null,
                'is_owner'       => true,
                'can_remove'     => false,
                'status'         => 'active'
            ];
        }

        // 2. Fetch assigned collaborators from proposal_collaborators (strictly excluding owner)
        try {
            $collabStmt = $db->prepare("
                SELECT pc.id, pc.activity_id, pc.user_id, pc.role, pc.added_by, pc.added_at, pc.status,
                       u.name, u.email, u.department, u.role as system_role,
                       ab.name as added_by_name
                FROM proposal_collaborators pc
                JOIN users u ON pc.user_id = u.id
                LEFT JOIN users ab ON pc.added_by = ab.id
                WHERE pc.activity_id = ?
                  AND COALESCE(pc.status, 'active') = 'active'
                  AND pc.user_id != ?
                  AND LOWER(COALESCE(pc.role, '')) != 'owner'
                ORDER BY pc.added_at ASC, pc.id ASC
            ");
            $collabStmt->execute([$activityId, $ownerId]);
            $rows = $collabStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $r) {
                $rUid = (int)$r['user_id'];
                if ($rUid <= 0 || $rUid === $ownerId) continue;
                $rKey = function_exists('cleanFacultyNameKey') ? cleanFacultyNameKey((string)($r['name'] ?? '')) : strtolower(trim((string)($r['name'] ?? '')));
                if ($rKey !== '' && isset($seenKeys[$rKey])) {
                    continue;
                }
                if ($rKey !== '') $seenKeys[$rKey] = true;

                $collabRole = strtolower(trim((string)($r['role'] ?? 'contributor')));
                if ($collabRole === 'owner' || $collabRole === '') {
                    $collabRole = 'contributor';
                }
                $collaborators[] = [
                    'id'             => (int)$r['id'],
                    'activity_id'    => $activityId,
                    'user_id'        => $rUid,
                    'role'           => $collabRole,
                    'role_label'     => formatCollaboratorRole($collabRole),
                    'name'           => $r['name'],
                    'email'          => $r['email'],
                    'department'     => $r['department'],
                    'system_role'    => $r['system_role'],
                    'added_by'       => (int)$r['added_by'],
                    'added_by_name'  => $r['added_by_name'] ?? 'System',
                    'added_at'       => $r['added_at'],
                    'is_owner'       => false,
                    'can_remove'     => true,
                    'status'         => $r['status']
                ];
            }
        } catch (\PDOException $e) {
            // Fallback gracefully
        }

        return $collaborators;
    }
}

if (!function_exists('isProposalCollaborator')) {
    function isProposalCollaborator(int $activityId, int $userId, ?PDO $db = null): bool {
        if ($activityId <= 0 || $userId <= 0) return false;
        $db = $db ?? (function_exists('getDB') ? getDB() : null);
        if (!$db) return false;

        $actStmt = $db->prepare("SELECT faculty_id FROM activities WHERE id = ? LIMIT 1");
        $actStmt->execute([$activityId]);
        $ownerId = (int)$actStmt->fetchColumn();
        if ($ownerId === $userId) return true;

        try {
            $stmt = $db->prepare("SELECT COUNT(*) FROM proposal_collaborators WHERE activity_id = ? AND user_id = ? AND status = 'active'");
            $stmt->execute([$activityId, $userId]);
            return ((int)$stmt->fetchColumn() > 0);
        } catch (\PDOException $e) {
            return false;
        }
    }
}

if (!function_exists('getProposalUserRole')) {
    function getProposalUserRole(int $activityId, int $userId, ?PDO $db = null): ?string {
        if ($activityId <= 0 || $userId <= 0) return null;
        $db = $db ?? (function_exists('getDB') ? getDB() : null);
        if (!$db) return null;

        $actStmt = $db->prepare("SELECT faculty_id FROM activities WHERE id = ? LIMIT 1");
        $actStmt->execute([$activityId]);
        $ownerId = (int)$actStmt->fetchColumn();
        if ($ownerId === $userId) return 'owner';

        try {
            $stmt = $db->prepare("SELECT role FROM proposal_collaborators WHERE activity_id = ? AND user_id = ? AND status = 'active' LIMIT 1");
            $stmt->execute([$activityId, $userId]);
            $role = $stmt->fetchColumn();
            return $role ?: null;
        } catch (\PDOException $e) {
            return null;
        }
    }
}

if (!function_exists('cleanFacultyNameKey')) {
    /**
     * Normalizes a faculty member's name for comparison and deduplication:
     * strips common academic titles, professional suffixes, middle initials, and non-alphanumeric characters.
 */
    function cleanFacultyNameKey(string $name): string {
        $clean = preg_replace('/\b(Mr|Ms|Mrs|Dr|Prof|Dean|Atty|Engr|LPT|MAEd|PE|RN|MBA)\b\.?/i', '', $name);
        $clean = preg_replace('/\b[a-zA-Z]\b\.?/i', ' ', $clean);
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $clean);
            if ($converted !== false) $clean = $converted;
        }
        return strtolower(preg_replace('/[^a-zA-Z]/', '', $clean));
    }
}

if (!function_exists('normalizeFacultyDepartment')) {
    /**
     * Standardizes department names to official department labels (e.g. 'IT Department', 'THM Department', 'G.E. Department').
 */
    function normalizeFacultyDepartment(?string $dept): string {
        $d = trim($dept ?? '');
        if ($d === '' || strcasecmp($d, 'general') === 0) {
            return 'G.E. Department';
        }
        if (preg_match('/^(information technology|it)(\s+department)?$/i', $d)) {
            return 'IT Department';
        }
        if (preg_match('/^(hospitality management|thm|tourism)(\s+department)?$/i', $d)) {
            return 'THM Department';
        }
        if (preg_match('/^(general education|ge|g\.e\.)(\s+department)?$/i', $d)) {
            return 'G.E. Department';
        }
        if (!preg_match('/department/i', $d)) {
            return $d . ' Department';
        }
        return $d;
    }
}

if (!function_exists('getOfficialFacultyRoster')) {
    /**
     * Official 28 faculty members transcribed from the STI College Marikina organizational charts.
     * Excludes Dr. Frederic D. Yulo (Dean).
 */
    function getOfficialFacultyRoster(): array {
        return [
            'IT Department' => [
                'Dave Lord M. Rubaya',
                'Michelle Carlos',
                'Ar-Jay C. Agbayani',
                'Emilou G. Magnaye',
                'John Cedrick Agapito',
                'Jedekiah Veloso',
                'Shintaro Lagare',
                'Geo V. De Leon',
                'Johanna Kristel T. Montejo',
                'Felmar Solbita',
                'Michael André Sayson'
            ],
            'THM Department' => [
                'Aldwin D. Alminar',
                'Andrea J. Gatbonton',
                'Divine Grace E. Ibarroll',
                'Mary Darlene A. Mariano',
                'Julieta Caridad C. Cruz',
                'Exequiel L. Magnipis',
                'Frankie Chiu'
            ],
            'G.E. Department' => [
                'Tristan S. Unabia',
                'Ian Jade C. Barangan',
                'Ulysses Neil Patrick B. Edquilang',
                'Gregg Anthony J. Rana',
                'Ricky E. Manliguis',
                'Regina Kate D. Dominguez',
                'Benedicto A. Arnoco',
                'Jennilyn Q. Abarra',
                'Ruby Ann G. Dasalla',
                'Perine O. Dela Cruz'
            ]
        ];
    }
}

if (!function_exists('getEligibleFacultyMembers')) {
    /**
     * Retrieve all eligible faculty members registered in STI-ARMES dynamically.
     * Includes active faculty, program heads, Student Organization Head (admin1),
     * and Events Committee Head (admin2) from database records.
     * Excludes test, dummy, and Dean accounts, and strictly deduplicates each person.
 */
    function getEligibleFacultyMembers(?PDO $db = null): array {
        $db = $db ?? (function_exists('getDB') ? getDB() : null);
        if (!$db) return [];

        if (function_exists('ensureOfficialFacultyAccountsExist')) {
            ensureOfficialFacultyAccountsExist($db);
        }

        static $cachedList = null;
        if ($cachedList !== null) return $cachedList;

        static $hasStatusCol = null;
        if ($hasStatusCol === null) {
            try {
                $colCheck = $db->query("SHOW COLUMNS FROM users LIKE 'status'")->fetch();
                $hasStatusCol = !empty($colCheck);
            } catch (\Throwable $e) {
                $hasStatusCol = false;
            }
        }

        static $hasIsActiveCol = null;
        if ($hasIsActiveCol === null) {
            try {
                $acCheck = $db->query("SHOW COLUMNS FROM users LIKE 'is_active'")->fetch();
                $hasIsActiveCol = !empty($acCheck);
            } catch (\Throwable $e) {
                $hasIsActiveCol = false;
            }
        }

        $sql = "
            SELECT id, name, email, department, role" . ($hasStatusCol ? ", status" : "") . ($hasIsActiveCol ? ", COALESCE(is_active, 1) AS is_active" : "") . "
            FROM users 
            WHERE role IN ('faculty', 'program_head', 'admin1', 'admin2')
              AND LOWER(name) NOT LIKE '%bad email%'
              AND LOWER(name) NOT LIKE '%unrelated%'
              AND LOWER(name) NOT LIKE '%placeholder%'
              AND LOWER(name) NOT LIKE '%dummy%'
              AND LOWER(name) NOT LIKE '%test%'
              AND LOWER(name) NOT LIKE '%frederic%yulo%'
              AND email NOT LIKE '%@invalid%'
              AND email NOT LIKE '%@test.com%'
              AND email NOT LIKE 'simulated_%'
              AND email NOT LIKE 'fac_%'
        ";
        if ($hasStatusCol) {
            $sql .= " AND (status = 'active' OR status IS NULL) ";
        }
        if ($hasIsActiveCol) {
            $sql .= " AND COALESCE(is_active, 1) = 1 ";
        }
        $sql .= " ORDER BY 
            CASE WHEN email LIKE '%@marikina.sti.edu.ph' OR email LIKE '%@sti.edu%' THEN 0 ELSE 1 END ASC,
            CASE WHEN BINARY name = UPPER(name) THEN 1 ELSE 0 END ASC,
            CHAR_LENGTH(name) DESC,
            id ASC";

        try {
            $stmt = $db->query($sql);
            $rawList = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // Build canonical lookup from official roster for clean display names and departments
            $rosterMap = [];
            if (function_exists('getOfficialFacultyRoster')) {
                foreach (getOfficialFacultyRoster() as $rDept => $rNames) {
                    foreach ($rNames as $rName) {
                        $rKey = cleanFacultyNameKey($rName);
                        if ($rKey !== '') {
                            $rosterMap[$rKey] = [
                                'name'       => $rName,
                                'department' => $rDept
                            ];
                        }
                    }
                }
            }

            $rolePriority = [
                'admin1'       => 4,
                'admin2'       => 4,
                'program_head' => 3,
                'faculty'      => 1
            ];
            $roleLabels = [
                'admin1'       => 'Student Organization Head',
                'admin2'       => 'Events Committee Head',
                'program_head' => 'Program Head',
                'faculty'      => 'Faculty'
            ];

            $excludedNames = ['fredericyulo', 'drfredericyulo'];
            $uniqueList = [];
            $seenIds    = [];
            $seenKeys   = []; // cleanKey => index in $uniqueList

            foreach ($rawList as $row) {
                $id = (int)($row['id'] ?? 0);
                if (!$id || isset($seenIds[$id])) {
                    continue;
                }

                $rawName = trim($row['name'] ?? '');
                if ($rawName === '') {
                    continue;
                }

                $normName = strtolower(preg_replace('/\s+/', ' ', $rawName));
                $cleanKey = cleanFacultyNameKey($rawName);
                if ($cleanKey === '' || in_array($normName, $excludedNames, true) || in_array($cleanKey, $excludedNames, true)) {
                    continue;
                }

                // Resolve canonical name & department from official roster (supports exact key or >=85% fuzzy match for typos like Agabayani)
                $canonicalName = $rawName;
                $canonicalDept = '';
                if (isset($rosterMap[$cleanKey])) {
                    $canonicalName = $rosterMap[$cleanKey]['name'];
                    $canonicalDept = $rosterMap[$cleanKey]['department'];
                    $cleanKey      = cleanFacultyNameKey($canonicalName);
                } else {
                    foreach ($rosterMap as $rKey => $rInfo) {
                        $pct = 0.0;
                        similar_text($cleanKey, $rKey, $pct);
                        if ($pct >= 85.0) {
                            $canonicalName = $rInfo['name'];
                            $canonicalDept = $rInfo['department'];
                            $cleanKey      = $rKey;
                            break;
                        }
                    }
                }

                // Format ALL-CAPS names gracefully if not in rosterMap
                if ($canonicalName === strtoupper($canonicalName)) {
                    $canonicalName = ucwords(strtolower($canonicalName));
                }

                $rawDept = trim($row['department'] ?? '');
                if ($canonicalDept === '') {
                    if ($rawDept !== '' && !preg_match('/(committee|organization|admin|head)/i', $rawDept)) {
                        $canonicalDept = function_exists('normalizeFacultyDepartment')
                            ? normalizeFacultyDepartment($rawDept)
                            : $rawDept;
                    } elseif (preg_match('/administration/i', $rawDept)) {
                        $canonicalDept = 'Administration';
                    } else {
                        $canonicalDept = 'Other Faculty';
                    }
                }

                $rowRole = strtolower(trim($row['role'] ?? 'faculty'));
                if (!isset($roleLabels[$rowRole])) {
                    $rowRole = 'faculty';
                }

                // Check if this person is already in $uniqueList (by exact cleanKey or >=85% similarity)
                $matchedIdx = null;
                if (isset($seenKeys[$cleanKey])) {
                    $matchedIdx = $seenKeys[$cleanKey];
                } else {
                    foreach ($seenKeys as $existingKey => $idx) {
                        $pct = 0.0;
                        similar_text($cleanKey, $existingKey, $pct);
                        if ($pct >= 85.0) {
                            $matchedIdx = $idx;
                            break;
                        }
                    }
                }

                $seenIds[$id] = true;

                if ($matchedIdx !== null) {
                    // Merge elevated role if a duplicate row holds admin1, admin2, or program_head
                    $existingRole = $uniqueList[$matchedIdx]['role'];
                    if (($rolePriority[$rowRole] ?? 0) > ($rolePriority[$existingRole] ?? 0)) {
                        $uniqueList[$matchedIdx]['role']       = $rowRole;
                        $uniqueList[$matchedIdx]['role_label'] = $roleLabels[$rowRole];
                        $uniqueList[$matchedIdx]['id']         = $id;
                    }
                    continue;
                }

                $idx = count($uniqueList);
                $seenKeys[$cleanKey] = $idx;

                $uniqueList[] = [
                    'id'         => $id,
                    'name'       => $canonicalName,
                    'email'      => trim($row['email'] ?? ''),
                    'department' => $canonicalDept,
                    'role'       => $rowRole,
                    'role_label' => $roleLabels[$rowRole]
                ];
            }

            usort($uniqueList, function (array $a, array $b): int {
                return strcasecmp($a['name'], $b['name']);
            });

            $cachedList = $uniqueList;
            return $cachedList;
        } catch (\Throwable $e) {
            error_log("getEligibleFacultyMembers query error: " . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('ensureOfficialFacultyAccountsExist')) {
    /**
     * Globally ensures all 28 official faculty members from the STI organizational charts
     * have active user accounts in the database so all names are clickable in contributor selection.
 */
    function ensureOfficialFacultyAccountsExist(?PDO $db = null): void {
        $db = $db ?? (function_exists('getDB') ? getDB() : null);
        if (!$db) return;

        static $alreadyEnsured = false;
        if ($alreadyEnsured) return;
        $alreadyEnsured = true;

        if (!function_exists('getOfficialFacultyRoster') || !function_exists('cleanFacultyNameKey')) {
            return;
        }

        $roster = getOfficialFacultyRoster();
        $defaultPasswordHash = password_hash('password', PASSWORD_BCRYPT);

        try {
            $stmt = $db->query("SELECT id, name, email, department, role FROM users");
            $existingUsers = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return;
        }

        $insertStmt = $db->prepare("
            INSERT INTO users (name, email, password, role, department, created_at)
            VALUES (?, ?, ?, 'faculty', ?, NOW())
        ");

        foreach ($roster as $dept => $names) {
            foreach ($names as $officialName) {
                if (stripos($officialName, 'Frederic') !== false && stripos($officialName, 'Yulo') !== false) {
                    continue;
                }

                $offKey = cleanFacultyNameKey($officialName);
                $found = false;
                $matchedUser = null;

                foreach ($existingUsers as $u) {
                    if (cleanFacultyNameKey($u['name']) === $offKey) {
                        $found = true;
                        $matchedUser = $u;
                        break;
                    }
                    similar_text($offKey, cleanFacultyNameKey($u['name']), $pct);
                    if ($pct >= 85) {
                        $found = true;
                        $matchedUser = $u;
                        break;
                    }
                }

                if ($found && $matchedUser) {
                    $uEmail = strtolower(trim((string)($matchedUser['email'] ?? '')));
                    // Auto-heal placeholder test domains to official institutional format
                    if (str_contains($uEmail, '@test.com') || str_contains($uEmail, '@invalid') || str_starts_with($uEmail, 'fac_')) {
                        $cleanParts = array_values(array_filter(explode(' ', preg_replace('/[^a-zA-Z\s]/', '', $officialName))));
                        $firstName = strtolower($cleanParts[0] ?? 'faculty');
                        $lastName = strtolower(end($cleanParts) ?? 'member');
                        $newEmail = $firstName . '.' . $lastName . '@marikina.sti.edu.ph';
                        try {
                            $db->prepare("UPDATE users SET email = ? WHERE id = ?")->execute([$newEmail, (int)$matchedUser['id']]);
                        } catch (\Throwable $e) {}
                    }
                }

                if (!$found) {
                    $cleanParts = array_values(array_filter(explode(' ', preg_replace('/[^a-zA-Z\s]/', '', $officialName))));
                    $firstName = strtolower($cleanParts[0] ?? 'faculty');
                    $lastName = strtolower(end($cleanParts) ?? 'member');
                    $baseEmail = $firstName . '.' . $lastName . '@marikina.sti.edu.ph';

                    $email = $baseEmail;
                    $counter = 1;
                    $emailCheck = $db->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
                    while (true) {
                        $emailCheck->execute([$email]);
                        if ((int)$emailCheck->fetchColumn() === 0) break;
                        $counter++;
                        $email = $firstName . '.' . $lastName . $counter . '@marikina.sti.edu.ph';
                    }

                    try {
                        $insertStmt->execute([$officialName, $email, $defaultPasswordHash, $dept]);
                        $newId = (int)$db->lastInsertId();
                        $existingUsers[] = [
                            'id' => $newId,
                            'name' => $officialName,
                            'email' => $email,
                            'department' => $dept,
                            'role' => 'faculty'
                        ];
                    } catch (\Throwable $e) {
                        error_log("Failed to insert faculty account {$officialName}: " . $e->getMessage());
                    }
                }
            }
        }
    }
}

if (!function_exists('getEligibleFacultyForDropdown')) {
    /**
     * Retrieves all 28 faculty members from the official STI organizational charts for the collaborator dropdown.
     * - Grouped and labeled by department.
     * - Existing active, eligible accounts remain selectable.
     * - Missing accounts appear as disabled options labeled "Account Not Registered".
     * - Ineligible accounts appear as disabled options labeled "Not Eligible".
     * - Already assigned collaborators appear as disabled options labeled "Already Assigned".
     * - Completely excludes Dr. Frederic D. Yulo.
     * - Deduplicates accounts and eliminates test accounts.
 */
    function getEligibleFacultyForDropdown(?PDO $db = null, array $excludeIds = [], string $search = '', ?int $ownerId = null): array {
        $db = $db ?? (function_exists('getDB') ? getDB() : null);
        if (!$db) return [];
        if (function_exists('ensureOfficialFacultyAccountsExist')) {
            ensureOfficialFacultyAccountsExist($db);
        }

        $cleanExcludeIds = array_unique(array_filter(array_map('intval', $excludeIds)));
        $ownerUid = (int)($ownerId ?? 0);
        $ownerKey = '';
        if ($ownerUid > 0) {
            try {
                $owStmt = $db->prepare("SELECT name FROM users WHERE id = ? LIMIT 1");
                $owStmt->execute([$ownerUid]);
                $owName = trim((string)$owStmt->fetchColumn());
                if ($owName !== '') {
                    $ownerKey = cleanFacultyNameKey($owName);
                }
            } catch (\Throwable $e) {}
        }
        $excludeKeys = [];
        if (!empty($cleanExcludeIds)) {
            try {
                $ph = implode(',', array_fill(0, count($cleanExcludeIds), '?'));
                $exStmt = $db->prepare("SELECT id, name FROM users WHERE id IN ({$ph})");
                $exStmt->execute(array_values($cleanExcludeIds));
                foreach ($exStmt->fetchAll(PDO::FETCH_ASSOC) as $exRow) {
                    $ek = cleanFacultyNameKey((string)($exRow['name'] ?? ''));
                    if ($ek !== '') $excludeKeys[$ek] = true;
                }
            } catch (\Throwable $e) {}
        }

        // Check if status and is_active columns exist in users table
        static $hasStatusCol = null;
        if ($hasStatusCol === null) {
            try {
                $colCheck = $db->query("SHOW COLUMNS FROM users LIKE 'status'")->fetch();
                $hasStatusCol = !empty($colCheck);
            } catch (\Throwable $e) {
                $hasStatusCol = false;
            }
        }

        static $hasIsActiveCol = null;
        if ($hasIsActiveCol === null) {
            try {
                $acCheck = $db->query("SHOW COLUMNS FROM users LIKE 'is_active'")->fetch();
                $hasIsActiveCol = !empty($acCheck);
            } catch (\Throwable $e) {
                $hasIsActiveCol = false;
            }
        }

        // Fetch users from database, excluding test accounts and Dr. Frederic D. Yulo
        $sql = "
            SELECT id, name, email, department, role" . ($hasStatusCol ? ", status" : "") . ($hasIsActiveCol ? ", COALESCE(is_active, 1) AS is_active" : "") . "
            FROM users 
            WHERE LOWER(name) NOT LIKE '%bad email%'
              AND LOWER(name) NOT LIKE '%unrelated%'
              AND LOWER(name) NOT LIKE '%placeholder%'
              AND LOWER(name) NOT LIKE '%dummy%'
              AND LOWER(name) NOT LIKE '%test%'
              AND email NOT LIKE '%@invalid%'
              AND email NOT LIKE 'simulated_%'
              AND email NOT LIKE 'fac_unrelated_%'
            ORDER BY (CASE
                        WHEN LOWER(email) IN ('faculty@sti.edu','dave@sti.edu','tan@sti.edu','aldwin@sti.edu','arjay@sti.edu','ian@sti.edu') THEN 0
                        WHEN email LIKE '%@marikina.sti.edu.ph%' THEN 1
                        WHEN email LIKE '%@sti.edu%' THEN 2
                        ELSE 3
                      END) ASC, id ASC
        ";

        try {
            $stmt = $db->query($sql);
            $rawUsers = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            $rawUsers = [];
        }

        // Exclude Dr. Frederic D. Yulo completely (Requirement 7)
        $validUsers = [];
        foreach ($rawUsers as $u) {
            if (stripos($u['name'], 'Frederic') !== false && stripos($u['name'], 'Yulo') !== false) {
                continue;
            }
            $validUsers[] = $u;
        }

        $roster = getOfficialFacultyRoster();
        $search = trim($search);
        $cleanList = [];
        $matchedUserIds = [];
        $matchedKeys = [];

        foreach ($roster as $dept => $names) {
            foreach ($names as $officialName) {
                if ($search !== '') {
                    if (stripos($officialName, $search) === false && stripos($dept, $search) === false) {
                        continue;
                    }
                }

                $offKey = cleanFacultyNameKey($officialName);
                $matchedKeys[$offKey] = true;
                $matchedUser = null;

                // 1. Exact normalized match
                foreach ($validUsers as $u) {
                    if (cleanFacultyNameKey($u['name']) === $offKey) {
                        $matchedUser = $u;
                        break;
                    }
                }

                // 2. Fuzzy match fallback (e.g. Ar-jay Agabayani vs Agbayani)
                if (!$matchedUser) {
                    foreach ($validUsers as $u) {
                        $uKey = cleanFacultyNameKey($u['name']);
                        similar_text($offKey, $uKey, $pct);
                        if ($pct >= 85) {
                            $matchedUser = $u;
                            break;
                        }
                    }
                }

                if (!$matchedUser) {
                    // Requirement 4: Missing accounts appear as disabled options labeled "Account Not Registered"
                    $cleanList[] = [
                        'id'           => null,
                        'name'         => $officialName,
                        'department'   => $dept,
                        'role'         => null,
                        'status'       => 'not_registered',
                        'status_label' => 'Account Not Registered',
                        'disabled'     => true,
                        'display_text' => "{$officialName} ({$dept}) — Account Not Registered"
                    ];
                } else {
                    $matchedUserIds[(int)$matchedUser['id']] = true;
                    $matchedKeys[cleanFacultyNameKey($matchedUser['name'])] = true;

                    $userStatus = $hasStatusCol ? ($matchedUser['status'] ?? 'active') : 'active';
                    $userActiveFlag = $hasIsActiveCol ? ((int)($matchedUser['is_active'] ?? 1) === 1) : true;
                    if ($userStatus !== 'active' || !$userActiveFlag) {
                        $cleanList[] = [
                            'id'           => null,
                            'name'         => $officialName,
                            'department'   => $dept,
                            'role'         => $matchedUser['role'],
                            'status'       => 'inactive',
                            'status_label' => 'Account Inactive',
                            'disabled'     => true,
                            'display_text' => "{$officialName} ({$dept}) — Account Inactive"
                        ];
                        continue;
                    }

                    $isMatchedOwner = ($ownerUid > 0 && (int)$matchedUser['id'] === $ownerUid)
                        || ($ownerKey !== '' && ($offKey === $ownerKey || cleanFacultyNameKey($matchedUser['name']) === $ownerKey));
                    if ($isMatchedOwner) {
                        // Never list the proposal owner in the Add Collaborator dropdown
                        continue;
                    }

                    $isEligibleRole = in_array($matchedUser['role'], ['faculty', 'program_head', 'admin1', 'admin2'], true);
                    if (!$isEligibleRole) {
                        // Requirement 5: Accounts with ineligible roles disabled and labeled "Not Eligible"
                        $cleanList[] = [
                            'id'           => null,
                            'name'         => $officialName,
                            'department'   => $dept,
                            'role'         => $matchedUser['role'],
                            'status'       => 'not_eligible',
                            'status_label' => 'Not Eligible',
                            'disabled'     => true,
                            'display_text' => "{$officialName} ({$dept}) — Not Eligible"
                        ];
                    } elseif (in_array((int)$matchedUser['id'], $cleanExcludeIds, true) || isset($excludeKeys[$offKey]) || isset($excludeKeys[cleanFacultyNameKey($matchedUser['name'])])) {
                        // Excluded: Proposal Owner or already active collaborator on this proposal
                        $cleanList[] = [
                            'id'           => null,
                            'name'         => $officialName,
                            'department'   => $dept,
                            'role'         => $matchedUser['role'],
                            'status'       => 'already_assigned',
                            'status_label' => 'Already Assigned',
                            'disabled'     => true,
                            'display_text' => "{$officialName} ({$dept}) — Already Assigned"
                        ];
                    } else {
                        // Requirement 3: Existing active, eligible accounts remain selectable
                        $cleanList[] = [
                            'id'           => (int)$matchedUser['id'],
                            'name'         => $officialName,
                            'department'   => $dept,
                            'role'         => $matchedUser['role'],
                            'status'       => 'eligible',
                            'status_label' => null,
                            'disabled'     => false,
                            'display_text' => "{$officialName} ({$dept})"
                        ];
                    }
                }
            }
        }

        // Dynamically include all active eligible users from live `users` table (e.g. newly added by System Admin)
        foreach ($validUsers as $u) {
            $uid = (int)($u['id'] ?? 0);
            if ($uid <= 0 || isset($matchedUserIds[$uid])) {
                continue;
            }
            $uRole = strtolower(trim((string)($u['role'] ?? '')));
            if (!in_array($uRole, ['faculty', 'program_head', 'admin1', 'admin2'], true)) {
                continue;
            }
            $userStatus = $hasStatusCol ? ($u['status'] ?? 'active') : 'active';
            $userActiveFlag = $hasIsActiveCol ? ((int)($u['is_active'] ?? 1) === 1) : true;
            if ($userStatus !== 'active' || !$userActiveFlag) {
                continue;
            }

            $uName = trim((string)($u['name'] ?? ''));
            if ($uName === '') {
                continue;
            }
            $uKey = cleanFacultyNameKey($uName);
            if ($uKey !== '' && isset($matchedKeys[$uKey])) {
                continue;
            }
            // Fuzzy deduplicate against roster names to avoid adding duplicate rows for org-chart faculty
            $isRosterDup = false;
            if ($uKey !== '') {
                foreach ($roster as $rNames) {
                    foreach ($rNames as $rName) {
                        $pct = 0.0;
                        similar_text($uKey, cleanFacultyNameKey($rName), $pct);
                        if ($pct >= 85) {
                            $isRosterDup = true;
                            break 2;
                        }
                    }
                }
            }
            if ($isRosterDup) {
                continue;
            }
            if ($uKey !== '') {
                $matchedKeys[$uKey] = true;
            }
            $matchedUserIds[$uid] = true;

            $rawDept = trim((string)($u['department'] ?? ''));
            if ($rawDept === '') {
                $deptLabel = 'Other Faculty';
            } elseif (preg_match('/administration/i', $rawDept)) {
                $deptLabel = 'Administration';
            } else {
                $deptLabel = normalizeFacultyDepartment($rawDept);
            }

            if ($search !== '') {
                if (stripos($uName, $search) === false && stripos($deptLabel, $search) === false) {
                    continue;
                }
            }

            if (($ownerUid > 0 && $uid === $ownerUid) || ($ownerKey !== '' && $uKey === $ownerKey)) {
                // Never list the proposal owner in the Add Collaborator dropdown
                continue;
            }

            if (in_array($uid, $cleanExcludeIds, true) || ($uKey !== '' && isset($excludeKeys[$uKey]))) {
                $cleanList[] = [
                    'id'           => null,
                    'name'         => $uName,
                    'department'   => $deptLabel,
                    'role'         => $uRole,
                    'status'       => 'already_assigned',
                    'status_label' => 'Already Assigned',
                    'disabled'     => true,
                    'display_text' => "{$uName} ({$deptLabel}) — Already Assigned"
                ];
            } else {
                $cleanList[] = [
                    'id'           => $uid,
                    'name'         => $uName,
                    'department'   => $deptLabel,
                    'role'         => $uRole,
                    'status'       => 'eligible',
                    'status_label' => null,
                    'disabled'     => false,
                    'display_text' => "{$uName} ({$deptLabel})"
                ];
            }
        }

        // Keep department optgroups contiguous so UI renders one <optgroup> per department
        $deptOrder = [
            'IT Department'   => 1,
            'THM Department'  => 2,
            'G.E. Department' => 3,
            'Administration'  => 4,
            'Other Faculty'   => 5,
        ];
        $grouped = [];
        foreach ($cleanList as $item) {
            $d = $item['department'] ?: 'Other Faculty';
            $grouped[$d][] = $item;
        }
        uksort($grouped, function (string $a, string $b) use ($deptOrder): int {
            $pa = $deptOrder[$a] ?? 10;
            $pb = $deptOrder[$b] ?? 10;
            if ($pa !== $pb) return $pa <=> $pb;
            return strcasecmp($a, $b);
        });
        $sortedList = [];
        foreach ($grouped as $items) {
            foreach ($items as $item) {
                $sortedList[] = $item;
            }
        }

        return $sortedList;
    }
}

if (!function_exists('isProposalEditableStatus')) {
    /**
     * Returns true when an activity proposal status permits collaborative editing and
     * adding/updating/removing faculty collaborators (aligned with proposal-edit.php).
     */
    function isProposalEditableStatus(?string $status): bool {
        $norm = strtolower(trim((string)$status));
        return in_array($norm, ['draft', 'returned_for_revision', 'submitted', ''], true);
    }
}

if (!function_exists('addProposalCollaborator')) {
    function addProposalCollaborator(int $activityId, int $targetUserId, string $role, int $addedBy, ?PDO $db = null): array {
        $db = $db ?? (function_exists('getDB') ? getDB() : null);
        if (!$db) return ['success' => false, 'error' => 'Database unavailable.'];

        // 1. Validate activity
        $actStmt = $db->prepare("SELECT id, faculty_id, title, status FROM activities WHERE id = ? LIMIT 1");
        $actStmt->execute([$activityId]);
        $activity = $actStmt->fetch(PDO::FETCH_ASSOC);
        if (!$activity) {
            return ['success' => false, 'error' => 'Activity proposal not found.'];
        }

        // Only editable proposals can have collaborators added
        if (!isProposalEditableStatus($activity['status'] ?? '')) {
            return ['success' => false, 'error' => 'Cannot add collaborators: This proposal is currently locked under review or completed.'];
        }

        // Only proposal owner or authorized role can add collaborators
        $ownerId = (int)$activity['faculty_id'];
        $userRole = null;
        if (function_exists('currentUser')) {
            $cur = currentUser();
            $userRole = $cur['role'] ?? null;
        }
        $isAuthorizedAdder = ($addedBy === $ownerId || in_array($userRole, ['program_head', 'dean', 'admin1', 'admin2'], true));
        if (!$isAuthorizedAdder) {
            return ['success' => false, 'error' => 'Unauthorized: Only the proposal owner may add contributors.'];
        }

        // 2. Validate target user
        $uStmt = $db->prepare("SELECT id, name, email, role, department FROM users WHERE id = ? LIMIT 1");
        $uStmt->execute([$targetUserId]);
        $targetUser = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$targetUser) {
            return ['success' => false, 'error' => 'Target user account not found.'];
        }

        // Only valid faculty, program head, or committee/org head accounts may be invited as contributors
        if (!in_array($targetUser['role'], ['faculty', 'program_head', 'admin1', 'admin2'], true)) {
            return ['success' => false, 'error' => 'Only valid faculty members, program heads, or committee/org heads may be invited as proposal contributors.'];
        }

        // Target user cannot be the owner (by ID or canonical name)
        $ownerStmt = $db->prepare("SELECT name FROM users WHERE id = ? LIMIT 1");
        $ownerStmt->execute([$ownerId]);
        $ownerName = (string)$ownerStmt->fetchColumn();

        $targetKey = cleanFacultyNameKey($targetUser['name']);
        $ownerKey = cleanFacultyNameKey($ownerName);

        if ($targetUserId === $ownerId || ($targetKey !== '' && $targetKey === $ownerKey)) {
            return ['success' => false, 'error' => 'The proposal owner is already the primary author of this activity.'];
        }

        // Role normalization (Can Edit -> co_author, Can View -> contributor)
        $roleNorm = strtolower(trim((string)$role));
        if (in_array($roleNorm, ['can_edit', 'editor', 'co_author', 'co-author'], true)) {
            $cleanRole = 'co_author';
        } else {
            $cleanRole = 'contributor';
        }

        // 3. Prevent duplicate active collaborators (by ID or canonical name)
        $checkStmt = $db->prepare("SELECT id, status, role FROM proposal_collaborators WHERE activity_id = ? AND user_id = ? LIMIT 1");
        $checkStmt->execute([$activityId, $targetUserId]);
        $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if ($existing && $existing['status'] === 'active') {
            return ['success' => false, 'error' => "{$targetUser['name']} is already an active collaborator on this proposal."];
        }

        // Check if an active collaborator with the same person's name already exists
        $collabUsersStmt = $db->prepare("
            SELECT u.name FROM proposal_collaborators pc 
            JOIN users u ON pc.user_id = u.id 
            WHERE pc.activity_id = ? AND pc.status = 'active'
        ");
        $collabUsersStmt->execute([$activityId]);
        $activeCollabNames = $collabUsersStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if ($targetKey !== '') {
            foreach ($activeCollabNames as $acn) {
                if (cleanFacultyNameKey($acn) === $targetKey) {
                    return ['success' => false, 'error' => "{$targetUser['name']} is already an active collaborator on this proposal."];
                }
            }
        }

        if ($existing) {
            // Re-activate previously removed collaborator
            $upd = $db->prepare("UPDATE proposal_collaborators SET role = ?, added_by = ?, added_at = NOW(), status = 'active' WHERE id = ?");
            $upd->execute([$cleanRole, $addedBy, $existing['id']]);
        } else {
            // Insert new collaborator
            $ins = $db->prepare("
                INSERT INTO proposal_collaborators (activity_id, user_id, role, added_by, status)
                VALUES (?, ?, ?, ?, 'active')
            ");
            $ins->execute([$activityId, $targetUserId, $cleanRole, $addedBy]);
        }

        // 4. Log contribution
        $roleLabel = formatCollaboratorRole($cleanRole);
        logProposalContribution($activityId, $addedBy, 'added_collaborator', 'Collaborators', "Added {$targetUser['name']} as {$roleLabel}", $db);

        // 5. Dispatch real-time in-system & email notifications
        try {
            if (function_exists('dispatchCollaboratorNotification')) {
                dispatchCollaboratorNotification($activityId, $addedBy, 'collaborator_added', [
                    'target_user_id'    => $targetUserId,
                    'target_user_name'  => $targetUser['name'],
                    'target_user_email' => $targetUser['email'] ?? '',
                    'role'              => $cleanRole,
                    'role_label'        => $roleLabel,
                    'proposal_title'    => $activity['title'] ?? ''
                ], $db);
            }
        } catch (\Throwable $notifEx) {
            error_log("Failed to dispatch collaborator_added notifications: " . $notifEx->getMessage());
        }

        return [
            'success'    => true,
            'message'    => "Successfully added {$targetUser['name']} as {$roleLabel}.",
            'user_id'    => $targetUserId,
            'name'       => $targetUser['name'],
            'role'       => $cleanRole,
            'role_label' => $roleLabel
        ];
    }

    /**
     * Update an active collaborator's role on an editable proposal.
 */
    function updateProposalCollaboratorRole(int $activityId, int $targetUserId, string $role, int $updatedBy, ?PDO $db = null): array {
        $db = $db ?? (function_exists('getDB') ? getDB() : null);
        if (!$db) return ['success' => false, 'error' => 'Database unavailable.'];

        $actStmt = $db->prepare("SELECT id, faculty_id, title, status FROM activities WHERE id = ? LIMIT 1");
        $actStmt->execute([$activityId]);
        $activity = $actStmt->fetch(PDO::FETCH_ASSOC);
        if (!$activity) {
            return ['success' => false, 'error' => 'Activity proposal not found.'];
        }

        if (!isProposalEditableStatus($activity['status'] ?? '')) {
            return ['success' => false, 'error' => 'Cannot update collaborator role: This proposal is currently locked under review or completed.'];
        }

        $ownerId = (int)$activity['faculty_id'];
        $userRole = null;
        if (function_exists('currentUser')) {
            $cur = currentUser();
            $userRole = $cur['role'] ?? null;
        }
        $isAuthorized = ($updatedBy === $ownerId || in_array($userRole, ['program_head', 'dean', 'admin1', 'admin2'], true));
        if (!$isAuthorized) {
            return ['success' => false, 'error' => 'Unauthorized: Only the proposal owner or authorized leads may update collaborator roles.'];
        }

        if ($targetUserId === $ownerId) {
            return ['success' => false, 'error' => 'The proposal owner role cannot be changed.'];
        }

        $roleNorm = strtolower(trim((string)$role));
        $cleanRole = in_array($roleNorm, ['can_edit', 'editor', 'co_author', 'co-author'], true)
            ? 'co_author'
            : 'contributor';

        $checkStmt = $db->prepare("
            SELECT pc.id, pc.role, u.name
            FROM proposal_collaborators pc
            JOIN users u ON pc.user_id = u.id
            WHERE pc.activity_id = ? AND pc.user_id = ? AND pc.status = 'active'
            LIMIT 1
        ");
        $checkStmt->execute([$activityId, $targetUserId]);
        $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            return ['success' => false, 'error' => 'Collaborator not found on this proposal.'];
        }

        $roleLabel = formatCollaboratorRole($cleanRole);
        if ($existing['role'] === $cleanRole) {
            return [
                'success'    => true,
                'message'    => "{$existing['name']} already has the {$roleLabel} role.",
                'user_id'    => $targetUserId,
                'name'       => $existing['name'],
                'role'       => $cleanRole,
                'role_label' => $roleLabel
            ];
        }

        $upd = $db->prepare("UPDATE proposal_collaborators SET role = ? WHERE id = ?");
        $upd->execute([$cleanRole, (int)$existing['id']]);

        logProposalContribution(
            $activityId,
            $updatedBy,
            'updated_collaborator_role',
            'Collaborators',
            "Changed {$existing['name']}'s role to {$roleLabel}",
            $db
        );

        return [
            'success'    => true,
            'message'    => "Updated {$existing['name']}'s role to {$roleLabel}.",
            'user_id'    => $targetUserId,
            'name'       => $existing['name'],
            'role'       => $cleanRole,
            'role_label' => $roleLabel
        ];
    }
}

if (!function_exists('removeProposalCollaborator')) {
    function removeProposalCollaborator(int $activityId, int $targetUserId, int $removedBy, ?PDO $db = null): array {
        $db = $db ?? (function_exists('getDB') ? getDB() : null);
        if (!$db) return ['success' => false, 'error' => 'Database unavailable.'];

        $actStmt = $db->prepare("SELECT id, faculty_id, title, status FROM activities WHERE id = ? LIMIT 1");
        $actStmt->execute([$activityId]);
        $activity = $actStmt->fetch(PDO::FETCH_ASSOC);
        if (!$activity) {
            return ['success' => false, 'error' => 'Activity proposal not found.'];
        }

        if (!isProposalEditableStatus($activity['status'] ?? '')) {
            return ['success' => false, 'error' => 'Cannot remove collaborators: This proposal is currently locked under review or completed.'];
        }

        $ownerId = (int)$activity['faculty_id'];
        $userRole = null;
        if (function_exists('currentUser')) {
            $cur = currentUser();
            $userRole = $cur['role'] ?? null;
        }
        $isAuthorizedRemover = ($removedBy === $ownerId || in_array($userRole, ['program_head', 'dean', 'admin1', 'admin2'], true));
        if (!$isAuthorizedRemover) {
            return ['success' => false, 'error' => 'Unauthorized: Only the proposal owner may remove collaborators.'];
        }

        if ($targetUserId === $ownerId) {
            return ['success' => false, 'error' => 'The proposal owner cannot be removed from their own activity.'];
        }

        // Fetch user details for log & notifications
        $uStmt = $db->prepare("SELECT id, name, email FROM users WHERE id = ? LIMIT 1");
        $uStmt->execute([$targetUserId]);
        $targetUserRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        $targetName = $targetUserRow['name'] ?? 'Faculty member';
        $targetEmail = $targetUserRow['email'] ?? '';

        $del = $db->prepare("UPDATE proposal_collaborators SET status = 'removed' WHERE activity_id = ? AND user_id = ?");
        $del->execute([$activityId, $targetUserId]);

        logProposalContribution($activityId, $removedBy, 'removed_collaborator', 'Collaborators', "Removed {$targetName} from proposal collaborators", $db);

        // Dispatch real-time in-system & email notifications
        try {
            if (function_exists('dispatchCollaboratorNotification')) {
                dispatchCollaboratorNotification($activityId, $removedBy, 'collaborator_removed', [
                    'target_user_id'    => $targetUserId,
                    'target_user_name'  => $targetName,
                    'target_user_email' => $targetEmail,
                    'proposal_title'    => $activity['title'] ?? ''
                ], $db);
            }
        } catch (\Throwable $notifEx) {
            error_log("Failed to dispatch collaborator_removed notifications: " . $notifEx->getMessage());
        }

        return [
            'success' => true,
            'message' => "Successfully removed {$targetName} from proposal collaborators."
        ];
    }
}

if (!function_exists('logProposalContribution')) {
    function logProposalContribution(int $activityId, int $userId, string $action, ?string $section = null, ?string $details = null, ?PDO $db = null): bool {
        if ($activityId <= 0 || $userId <= 0) return false;
        $db = $db ?? (function_exists('getDB') ? getDB() : null);
        if (!$db) return false;

        try {
            $collabRole = getProposalUserRole($activityId, $userId, $db) ?: 'contributor';
            $ins = $db->prepare("
                INSERT INTO proposal_contribution_logs (activity_id, user_id, user_role, action, section, details)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            return $ins->execute([$activityId, $userId, $collabRole, $action, $section, $details]);
        } catch (\PDOException $e) {
            return false;
        }
    }
}

if (!function_exists('getProposalContributionLogs')) {
    function getProposalContributionLogs(int $activityId, int $limit = 50, ?PDO $db = null): array {
        if ($activityId <= 0) return [];
        $db = $db ?? (function_exists('getDB') ? getDB() : null);
        if (!$db) return [];

        try {
            $stmt = $db->prepare("
                SELECT pcl.*, u.name as user_name, u.department as user_department
                FROM proposal_contribution_logs pcl
                JOIN users u ON pcl.user_id = u.id
                WHERE pcl.activity_id = ?
                ORDER BY pcl.created_at DESC, pcl.id DESC
                LIMIT " . (int)$limit . "
            ");
            $stmt->execute([$activityId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }
    }
}

if (!function_exists('dispatchCollaboratorNotification')) {
    /**
     * Dispatches real-time in-system and email notifications for collaborative proposal events.
     *
     * @param int $activityId Proposal ID
     * @param int $actorId ID of user performing the action (strictly excluded from receiving self-notifications)
     * @param string $eventType One of: 'collaborator_added', 'collaborator_removed', 'proposal_updated', 'proposal_submitted'
     * @param array $eventData Contextual event data:
     *      - target_user_id (int)
     *      - target_user_name (string)
     *      - target_user_email (string)
     *      - role (string)
     *      - role_label (string)
     *      - proposal_title (string)
     *      - sections (string|array)
     *      - description (string)
     *      - event_key (string)
     * @param PDO|null $db
     * @return array Summary of dispatch results ['in_system_count' => int, 'email_count' => int, 'skipped_count' => int, 'recipients' => array]
 */
    function dispatchCollaboratorNotification(
        int $activityId,
        int $actorId,
        string $eventType,
        array $eventData = [],
        ?PDO $db = null
    ): array {
        if ($activityId <= 0) {
            return ['success' => false, 'error' => 'Invalid activity ID'];
        }

        $db = $db ?? (function_exists('getDB') ? getDB() : null);
        if (!$db) {
            return ['success' => false, 'error' => 'Database connection unavailable'];
        }

        // 1. Resolve proposal details
        $proposalTitle = trim((string)($eventData['proposal_title'] ?? ''));
        if ($proposalTitle === '') {
            $actStmt = $db->prepare("SELECT title, status FROM activities WHERE id = ? LIMIT 1");
            $actStmt->execute([$activityId]);
            $actRow = $actStmt->fetch(PDO::FETCH_ASSOC);
            $proposalTitle = $actRow['title'] ?? "Activity #{$activityId}";
        }

        // 2. Resolve actor name
        $actorName = 'A collaborator';
        if ($actorId > 0) {
            $uStmt = $db->prepare("SELECT name FROM users WHERE id = ? LIMIT 1");
            $uStmt->execute([$actorId]);
            $fetchedName = $uStmt->fetchColumn();
            if ($fetchedName) {
                $actorName = $fetchedName;
            }
        }

        // 3. Resolve active collaborators list (including Owner for internal change notifications)
        $collaborators = getProposalCollaborators($activityId, $db, true);
        $collabMap = [];
        foreach ($collaborators as $c) {
            $collabMap[(int)$c['user_id']] = $c;
        }

        // Base URL for links
        $baseUrl = defined('BASE_URL') ? BASE_URL : 'http://localhost/sti-activity-system';
        $proposalLink = "{$baseUrl}/faculty/proposal-view.php?id={$activityId}";

        // Prepare statements for in-system notifications & deduplication
        $checkNotifStmt = $db->prepare("
            SELECT id FROM notifications 
            WHERE user_id = ? AND activity_id = ? AND message = ? 
              AND created_at >= (NOW() - INTERVAL 30 SECOND) 
            LIMIT 1
        ");
        $insertNotifStmt = $db->prepare("
            INSERT INTO notifications (user_id, activity_id, message, is_read, created_at)
            VALUES (?, ?, ?, 0, NOW())
        ");

        // Lazy-instantiate EmailService safely
        $emailService = null;
        if (!class_exists('EmailService')) {
            $emailServicePath = __DIR__ . '/EmailService.php';
            if (file_exists($emailServicePath)) {
                require_once $emailServicePath;
            }
        }
        if (class_exists('EmailService')) {
            try {
                $emailService = new EmailService();
            } catch (\Throwable $e) {
                error_log("EmailService instantiation error: " . $e->getMessage());
            }
        }

        $inSystemCount = 0;
        $emailCount = 0;
        $skippedCount = 0;
        $notifiedUserIds = [];

        // Internal helper to deliver to a single recipient
        $sendToUser = function(
            int $userId,
            string $recipientName,
            string $recipientEmail,
            string $inSystemMsg,
            string $emailSubject,
            string $emailStatus,
            string $emailBodyMsg,
            string $notificationType
        ) use (
            $activityId,
            $actorId,
            $proposalTitle,
            $proposalLink,
            $checkNotifStmt,
            $insertNotifStmt,
            $emailService,
            &$inSystemCount,
            &$emailCount,
            &$skippedCount,
            &$notifiedUserIds
        ) {
            // STRICT RULE: Never notify the actor about their own change!
            if ($userId === $actorId || $userId <= 0) {
                return;
            }

            // Deduplication for in-system notification (within 30 seconds)
            $checkNotifStmt->execute([$userId, $activityId, $inSystemMsg]);
            if ($checkNotifStmt->fetch()) {
                $skippedCount++;
                return;
            }

            // 1. Deliver In-System Notification
            try {
                $insertNotifStmt->execute([$userId, $activityId, $inSystemMsg]);
                $inSystemCount++;
                $notifiedUserIds[] = $userId;
            } catch (\Throwable $ne) {
                error_log("Failed to insert notification for user {$userId}: " . $ne->getMessage());
            }

            // 2. Deliver Email Notification
            if ($emailService && !empty($recipientEmail)) {
                try {
                    $sent = $emailService->sendNotification(
                        $recipientEmail,
                        $recipientName,
                        $emailSubject,
                        $proposalTitle,
                        $emailStatus,
                        $emailBodyMsg,
                        $proposalLink,
                        $activityId,
                        $notificationType
                    );
                    if ($sent) {
                        $emailCount++;
                    }
                } catch (\Throwable $me) {
                    error_log("Failed sending collaborative email to {$recipientEmail}: " . $me->getMessage());
                }
            }
        };

        $dateTimeStr = date('F j, Y g:i A');

        // 4. Branch by event type
        switch ($eventType) {
            case 'collaborator_added':
                $targetUserId = (int)($eventData['target_user_id'] ?? 0);
                $targetName   = trim((string)($eventData['target_user_name'] ?? ''));
                $targetEmail  = trim((string)($eventData['target_user_email'] ?? ''));
                $roleLabel    = trim((string)($eventData['role_label'] ?? formatCollaboratorRole($eventData['role'] ?? 'contributor')));

                if ($targetUserId <= 0) break;

                // If name/email not provided in eventData, fetch from users table
                if ($targetName === '' || $targetEmail === '') {
                    $uStmt = $db->prepare("SELECT name, email FROM users WHERE id = ? LIMIT 1");
                    $uStmt->execute([$targetUserId]);
                    $tRow = $uStmt->fetch(PDO::FETCH_ASSOC);
                    if ($tRow) {
                        if ($targetName === '') $targetName = $tRow['name'];
                        if ($targetEmail === '') $targetEmail = $tRow['email'];
                    }
                }

                // 4a. Notify the newly added collaborator
                $inviteMsg = "You have been added as a {$roleLabel} to the proposal '{$proposalTitle}' by {$actorName}.";
                $inviteEmailSubject = "Collaboration Invitation: {$proposalTitle}";
                $inviteEmailBody = "You have been invited by {$actorName} to collaborate on the activity proposal '{$proposalTitle}' as a {$roleLabel}.\n\nYou can access and edit your assigned sections directly using the link below.";
                $sendToUser(
                    $targetUserId,
                    $targetName,
                    $targetEmail,
                    $inviteMsg,
                    $inviteEmailSubject,
                    "Invited as {$roleLabel}",
                    $inviteEmailBody,
                    "collab_invite_{$activityId}_{$targetUserId}"
                );

                // 4b. Notify existing active collaborators about the new member
                foreach ($collabMap as $uid => $collab) {
                    if ($uid === $targetUserId || $uid === $actorId) continue;
                    $teamMsg = "{$actorName} added {$targetName} as a {$roleLabel} to proposal '{$proposalTitle}'.";
                    $teamSubject = "Team Update: {$proposalTitle}";
                    $teamBody = "{$actorName} has added {$targetName} ({$roleLabel}) to the collaborative team for proposal '{$proposalTitle}'.";
                    $sendToUser(
                        $uid,
                        $collab['name'],
                        $collab['email'],
                        $teamMsg,
                        $teamSubject,
                        "Collaborator Added",
                        $teamBody,
                        "collab_team_add_{$activityId}_{$targetUserId}_{$uid}"
                    );
                }
                break;

            case 'collaborator_removed':
                $targetUserId = (int)($eventData['target_user_id'] ?? 0);
                $targetName   = trim((string)($eventData['target_user_name'] ?? ''));
                $targetEmail  = trim((string)($eventData['target_user_email'] ?? ''));

                if ($targetUserId <= 0) break;

                if ($targetName === '' || $targetEmail === '') {
                    $uStmt = $db->prepare("SELECT name, email FROM users WHERE id = ? LIMIT 1");
                    $uStmt->execute([$targetUserId]);
                    $tRow = $uStmt->fetch(PDO::FETCH_ASSOC);
                    if ($tRow) {
                        if ($targetName === '') $targetName = $tRow['name'];
                        if ($targetEmail === '') $targetEmail = $tRow['email'];
                    }
                }

                // 4a. Notify the removed collaborator
                $remMsg = "You have been removed from the collaborative team for proposal '{$proposalTitle}' by {$actorName}.";
                $remSubject = "Collaboration Update: {$proposalTitle}";
                $remBody = "You have been removed from the collaborative team for the activity proposal '{$proposalTitle}' by {$actorName}.";
                $sendToUser(
                    $targetUserId,
                    $targetName,
                    $targetEmail,
                    $remMsg,
                    $remSubject,
                    "Removed",
                    $remBody,
                    "collab_removed_{$activityId}_{$targetUserId}"
                );

                // 4b. Notify remaining collaborators about the membership change
                foreach ($collabMap as $uid => $collab) {
                    if ($uid === $targetUserId || $uid === $actorId) continue;
                    $teamMsg = "{$actorName} removed {$targetName} from the collaborative team for proposal '{$proposalTitle}'.";
                    $teamSubject = "Team Update: {$proposalTitle}";
                    $teamBody = "{$actorName} has removed {$targetName} from the collaborative team for proposal '{$proposalTitle}'.";
                    $sendToUser(
                        $uid,
                        $collab['name'],
                        $collab['email'],
                        $teamMsg,
                        $teamSubject,
                        "Collaborator Removed",
                        $teamBody,
                        "collab_team_rem_{$activityId}_{$targetUserId}_{$uid}"
                    );
                }
                break;

            case 'proposal_updated':
                $sections = $eventData['sections'] ?? 'Proposal Details';
                if (is_array($sections)) {
                    $sections = implode(', ', array_filter($sections));
                }
                $sections = trim((string)$sections) ?: 'Proposal Details';
                $description = trim((string)($eventData['description'] ?? "Saved edits to {$sections}"));
                $customKey = trim((string)($eventData['event_key'] ?? ''));
                $eventHash = $customKey !== '' ? $customKey : substr(md5($sections . '_' . date('YmdHi')), 0, 8);

                $updMsg = "{$actorName} updated {$sections} in proposal '{$proposalTitle}'. ({$description})";
                $updSubject = "Proposal Updated: {$proposalTitle}";
                $updBody = "{$actorName} made changes to the proposal '{$proposalTitle}'.\n\nAffected Section(s): {$sections}\nDescription: {$description}\nDate & Time: {$dateTimeStr}";

                foreach ($collabMap as $uid => $collab) {
                    if ($uid === $actorId) continue;
                    $sendToUser(
                        $uid,
                        $collab['name'],
                        $collab['email'],
                        $updMsg,
                        $updSubject,
                        "Draft Updated",
                        $updBody,
                        "collab_upd_{$activityId}_{$eventHash}_{$uid}"
                    );
                }
                break;

            case 'proposal_submitted':
                $subMsg = "The shared proposal '{$proposalTitle}' was submitted for approval by {$actorName}.";
                $subSubject = "Proposal Submitted: {$proposalTitle}";
                $subBody = "The shared activity proposal '{$proposalTitle}' has been submitted for administrative review and approval by {$actorName}.\n\nDate & Time: {$dateTimeStr}";

                foreach ($collabMap as $uid => $collab) {
                    if ($uid === $actorId) continue;
                    $sendToUser(
                        $uid,
                        $collab['name'],
                        $collab['email'],
                        $subMsg,
                        $subSubject,
                        "Submitted for Review",
                        $subBody,
                        "collab_sub_{$activityId}_{$uid}"
                    );
                }
                break;
        }

        return [
            'success'         => true,
            'event_type'      => $eventType,
            'in_system_count' => $inSystemCount,
            'email_count'     => $emailCount,
            'skipped_count'   => $skippedCount,
            'recipients'      => $notifiedUserIds
        ];
    }
}

if (!function_exists('calculateAttendanceRate')) {
    /**
     * Calculates the attendance rate percentage based on actual and target attendance,
     * safely capped at 100.0%.
     *
     * Handles zero, null, or negative target attendance safely without division by zero.
     * Preserves original actual/target values; caps only the calculated percentage.
     *
     * @param mixed $actual Actual attendance count
     * @param mixed $target Target attendance count
     * @param int $precision Decimal precision for rounding (default 1)
     * @return float|null Attendance percentage between 0.0 and 100.0, or null if target is invalid
 */
    function calculateAttendanceRate(mixed $actual, mixed $target, int $precision = 1): ?float
    {
        if ($target === null || !is_numeric($target) || (float)$target <= 0) {
            return null;
        }
        if ($actual === null || !is_numeric($actual)) {
            return 0.0;
        }

        $actualCount = max(0.0, (float)$actual);
        $targetCount = (float)$target;

        $rate = ($actualCount / $targetCount) * 100.0;
        return min(100.0, round($rate, $precision));
    }
}






/**
 * Universal Activity Archiving Schema Helper
 * Ensures `is_archived`, `archived_at`, and `archived_by` exist on `activities` table.
 */
function ensureActivitiesArchiveSchema(PDO $db): void
{
    static $ensured = false;
    if ($ensured) return;
    try {
        $cols = $db->query("SHOW COLUMNS FROM activities LIKE 'is_archived'")->fetchAll();
        if (empty($cols)) {
            $db->exec("
                ALTER TABLE activities 
                ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0,
                ADD COLUMN archived_at DATETIME NULL DEFAULT NULL,
                ADD COLUMN archived_by INT(11) NULL DEFAULT NULL,
                ADD KEY idx_activities_archived (is_archived, status)
            ");
        }
        $ensured = true;
    } catch (\Throwable $e) {
        // Safe fallback if column exists or restricted
    }
}

/**
 * Checks whether the `is_archived` column exists in the `activities` table.
 * Caches result per-request and auto-heals if possible.
 */
function hasActivityArchiveColumn(PDO $db): bool
{
    static $hasCol = null;
    if ($hasCol !== null) return $hasCol;

    ensureActivitiesArchiveSchema($db);

    try {
        $db->query("SELECT is_archived FROM activities LIMIT 1");
        $hasCol = true;
    } catch (\Throwable $e) {
        $hasCol = false;
    }
    return $hasCol;
}

/**
 * Checks whether the `faculty_tasks` table exists and is queryable.
 */
function hasFacultyTasksTable(PDO $db): bool
{
    static $hasTasks = null;
    if ($hasTasks !== null) return $hasTasks;

    try {
        $db->query("SELECT 1 FROM faculty_tasks LIMIT 1");
        $hasTasks = true;
    } catch (\Throwable $e) {
        $hasTasks = false;
    }
    return $hasTasks;
}

/**
 * Checks whether the `proposal_collaborators` table exists and is queryable.
 */
function hasCollaboratorsTable(PDO $db): bool
{
    static $hasCollab = null;
    if ($hasCollab !== null) return $hasCollab;

    try {
        $db->query("SELECT 1 FROM proposal_collaborators LIMIT 1");
        $hasCollab = true;
    } catch (\Throwable $e) {
        $hasCollab = false;
    }
    return $hasCollab;
}

if (!function_exists('getGeminiApiKeySecure')) {
    function getGeminiApiKeySecure(): string
    {
        try {
            if (function_exists('getDB')) {
                $db = getDB();
                if ($db instanceof PDO) {
                    $dbKey = getSystemConfigValue($db, 'gemini_api_key', '');
                    if (is_string($dbKey) && trim($dbKey) !== '') {
                        return trim($dbKey);
                    }
                }
            }
        } catch (\Throwable $e) {}

        $key = getenv('GEMINI_API_KEY');
        if (!$key && defined('GEMINI_API_KEY')) {
            $key = GEMINI_API_KEY;
        }
        if (!$key && isset($_ENV['GEMINI_API_KEY'])) {
            $key = $_ENV['GEMINI_API_KEY'];
        }
        if (!$key && isset($_SERVER['GEMINI_API_KEY'])) {
            $key = $_SERVER['GEMINI_API_KEY'];
        }
        if (!$key) {
            $envFile = __DIR__ . '/../.env';
            if (file_exists($envFile)) {
                $envVars = parse_ini_file($envFile);
                if (isset($envVars['GEMINI_API_KEY'])) {
                    $key = (string)$envVars['GEMINI_API_KEY'];
                }
            }
        }
        return trim((string)$key);
    }
}

if (!function_exists('buildProposalSignatoryData')) {
    /**
     * Resolves deduplicated Lead Proponent, Contributors/Co-Authors (excluding lead author),
     * and role-accurate, full-name Approver signatory cards for Print & PDF exports.
     */
    function buildProposalSignatoryData(PDO $db, int $activityId, array $activity, array $history = []): array
    {
        $ownerId = (int)($activity['faculty_id'] ?? 0);
        $ownerName = trim((string)($activity['faculty_name'] ?? ($activity['fn'] ?? '')));
        $ownerRole = trim(strtolower((string)($activity['author_role'] ?? '')));
        $ownerDept = trim((string)($activity['department'] ?? ($activity['faculty_dept'] ?? '')));

        if ($ownerId > 0 && ($ownerName === '' || $ownerRole === '' || $ownerDept === '')) {
            try {
                $oStmt = $db->prepare("SELECT name, role, department FROM users WHERE id = ? LIMIT 1");
                $oStmt->execute([$ownerId]);
                $oRow = $oStmt->fetch(PDO::FETCH_ASSOC);
                if ($oRow) {
                    if ($ownerName === '') $ownerName = trim((string)$oRow['name']);
                    if ($ownerRole === '') $ownerRole = trim(strtolower((string)$oRow['role']));
                    if ($ownerDept === '') $ownerDept = trim((string)$oRow['department']);
                }
            } catch (\Throwable $e) {}
        }

        if ($ownerName === '') $ownerName = 'Faculty Proponent';
        if ($ownerRole === '') $ownerRole = 'faculty';
        if ($ownerDept === '') $ownerDept = 'Academic Department';

        $createdDate = !empty($activity['created_at']) ? date('M j, Y', strtotime($activity['created_at'])) : '—';
        $leadCard = [
            'name' => $ownerName,
            'role' => 'Project Author / Lead Proponent',
            'sub'  => "Prepared & Submitted ({$createdDate})",
        ];

        $ownerKey = function_exists('cleanFacultyNameKey') ? cleanFacultyNameKey($ownerName) : strtolower(trim($ownerName));
        $seenKeys = [$ownerKey => true];
        $seenIds  = $ownerId > 0 ? [$ownerId => true] : [];
        $collaboratorCards = [];

        if ($activityId > 0) {
            try {
                $cStmt = $db->prepare("
                    SELECT pc.user_id, pc.role, u.name, u.department
                    FROM proposal_collaborators pc
                    JOIN users u ON pc.user_id = u.id
                    WHERE pc.activity_id = ?
                      AND COALESCE(pc.status, 'active') = 'active'
                    ORDER BY pc.id ASC
                ");
                $cStmt->execute([$activityId]);
                foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $cid = (int)($row['user_id'] ?? 0);
                    $cname = trim((string)($row['name'] ?? ''));
                    if ($cname === '') continue;
                    $ckey = function_exists('cleanFacultyNameKey') ? cleanFacultyNameKey($cname) : strtolower($cname);
                    if (($cid > 0 && isset($seenIds[$cid])) || ($ckey !== '' && isset($seenKeys[$ckey]))) {
                        continue;
                    }
                    if ($cid > 0) $seenIds[$cid] = true;
                    if ($ckey !== '') $seenKeys[$ckey] = true;

                    $rNorm = strtolower(trim((string)($row['role'] ?? 'contributor')));
                    $rLabel = ($rNorm === 'co_author' || $rNorm === 'can_edit') ? 'Co-Proponent / Co-Author' : 'Contributor';
                    $collaboratorCards[] = [
                        'user_id'    => $cid,
                        'name'       => $cname,
                        'role'       => $rLabel,
                        'sub'        => trim((string)($row['department'] ?? '')) ?: 'Collaborator',
                    ];
                }
            } catch (\Throwable $e) {}
        }

        // Index approval history by reviewer role for status/date stamps and actual reviewer names
        $historyByRole = [];
        foreach ($history as $h) {
            $r = strtolower(trim((string)($h['reviewer_role'] ?? ($h['role'] ?? ''))));
            if ($r !== '') {
                $historyByRole[$r] = $h;
            }
        }

        $findOfficerName = static function (string $targetRole, ?string $dept = null) use ($db, $historyByRole): string {
            if (!empty($historyByRole[$targetRole])) {
                $hName = trim((string)($historyByRole[$targetRole]['reviewer_name'] ?? ($historyByRole[$targetRole]['name'] ?? '')));
                if ($hName !== '' && stripos($hName, 'System Administrator') === false) return $hName;
            }
            try {
                if ($targetRole === 'program_head' && $dept !== null && $dept !== '') {
                    $cond = function_exists('buildDepartmentSqlCondition') ? buildDepartmentSqlCondition('department', $dept) : 'department = ?';
                    $stmt = $db->prepare("SELECT name FROM users WHERE role = 'program_head' AND COALESCE(is_active, 1) = 1 AND {$cond} ORDER BY id ASC LIMIT 1");
                    $stmt->execute(function_exists('buildDepartmentSqlCondition') ? [] : [$dept]);
                    $name = $stmt->fetchColumn();
                    if ($name) return trim((string)$name);
                }
                $stmt = $db->prepare("SELECT name FROM users WHERE role = ? AND COALESCE(is_active, 1) = 1 AND LOWER(TRIM(name)) NOT LIKE '%system administrator%' ORDER BY id ASC LIMIT 1");
                $stmt->execute([$targetRole]);
                $name = $stmt->fetchColumn();
                if ($name && stripos((string)$name, 'System Administrator') === false) return trim((string)$name);
            } catch (\Throwable $e) {}
            return '';
        };

        $formatOfficerStamp = static function (string $targetRole, string $pendingLabel) use ($historyByRole): string {
            if (!empty($historyByRole[$targetRole])) {
                $h = $historyByRole[$targetRole];
                $act = ucwords(str_replace('_', ' ', strtolower((string)($h['action'] ?? 'Reviewed'))));
                $dt = !empty($h['acted_at']) ? date('M j, Y', strtotime($h['acted_at'])) : '';
                return $dt !== '' ? "{$act} ({$dt})" : $act;
            }
            return $pendingLabel;
        };

        $sigCfg = function_exists('getDynamicSignatories') ? getDynamicSignatories($db) : [
            'dean_name'         => 'Dr. Frederic D. Yulo',
            'dean_title'        => 'Academic Head / Dean',
            'events_head_title' => 'Events Committee Head',
            'org_head_title'    => 'Student Organization Head',
        ];

        $source = strtolower(trim((string)($activity['source'] ?? 'faculty')));
        $status = strtolower(trim((string)($activity['status'] ?? 'draft')));
        $approverCards = [];

        $addProgramHead = static function () use (&$approverCards, $findOfficerName, $formatOfficerStamp, $ownerDept) {
            $name = $findOfficerName('program_head', $ownerDept) ?: ($ownerDept . ' Program Head');
            $approverCards[] = [
                'name' => $name,
                'role' => 'Endorsed by / Program Head',
                'sub'  => $formatOfficerStamp('program_head', 'Pending Departmental Review'),
            ];
        };

        $addOrgHead = static function () use (&$approverCards, $findOfficerName, $formatOfficerStamp, $sigCfg) {
            $name = $findOfficerName('admin1') ?: $sigCfg['org_head_title'];
            $approverCards[] = [
                'name' => $name,
                'role' => 'Endorsed by / ' . $sigCfg['org_head_title'],
                'sub'  => $formatOfficerStamp('admin1', 'Pending Organization Review'),
            ];
        };

        $addEventsHead = static function () use (&$approverCards, $findOfficerName, $formatOfficerStamp, $sigCfg) {
            $name = $findOfficerName('admin2') ?: $sigCfg['events_head_title'];
            $approverCards[] = [
                'name' => $name,
                'role' => 'Reviewed & Endorsed by / ' . $sigCfg['events_head_title'],
                'sub'  => $formatOfficerStamp('admin2', 'Pending Events Committee Review'),
            ];
        };

        $addDean = static function () use (&$approverCards, $findOfficerName, $formatOfficerStamp, $sigCfg, $status) {
            $name = $findOfficerName('dean');
            if ($name === '' || stripos($name, 'System Administrator') !== false) {
                $name = trim((string)($sigCfg['dean_name'] ?? '')) ?: 'Dr. Frederic D. Yulo';
            }
            if (stripos($name, 'System Administrator') !== false) {
                $name = 'Dr. Frederic D. Yulo';
            }
            $defaultSub = ($status === 'approved') ? 'Officially Approved' : 'Pending Final Approval';
            $approverCards[] = [
                'name' => $name,
                'role' => 'Approved by / ' . ($sigCfg['dean_title'] ?? 'Academic Head / Dean'),
                'sub'  => $formatOfficerStamp('dean', $defaultSub),
            ];
        };

        if ($ownerRole === 'program_head') {
            $addEventsHead();
            $addDean();
        } elseif ($ownerRole === 'admin1') {
            if ($source === 'faculty') {
                $addProgramHead();
            }
            $addEventsHead();
            $addDean();
        } elseif ($ownerRole === 'admin2') {
            $addDean();
        } elseif ($ownerRole === 'dean') {
            $addDean();
        } else {
            // Faculty proponent
            if ($source === 'student_org') {
                $addOrgHead();
            } else {
                $addProgramHead();
            }
            $addEventsHead();
            $addDean();
        }

        $allCards = array_merge([$leadCard], $collaboratorCards, $approverCards);

        return [
            'lead'          => $leadCard,
            'collaborators' => $collaboratorCards,
            'approvers'     => $approverCards,
            'all_cards'     => $allCards,
        ];
    }
}

if (!function_exists('getCollaboratorNamesMap')) {
    /**
     * Batch-loads active collaborator full names keyed by activity_id,
     * strictly excluding each proposal's lead owner.
     */
    function getCollaboratorNamesMap(PDO $db, array $activities): array
    {
        $ids = [];
        $owners = [];
        foreach ($activities as $act) {
            $aid = (int)($act['id'] ?? 0);
            if ($aid <= 0) continue;
            $ids[] = $aid;
            $ownerName = trim((string)($act['faculty_name'] ?? ($act['fn'] ?? '')));
            $owners[$aid] = [
                'id'  => (int)($act['faculty_id'] ?? 0),
                'key' => function_exists('cleanFacultyNameKey') ? cleanFacultyNameKey($ownerName) : strtolower($ownerName),
            ];
        }
        $ids = array_values(array_unique($ids));
        if (empty($ids)) return [];

        $map = [];
        try {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $db->prepare("
                SELECT pc.activity_id, pc.user_id, u.name, a.faculty_id AS db_owner_id, u_own.name AS db_owner_name
                FROM proposal_collaborators pc
                JOIN users u ON pc.user_id = u.id
                JOIN activities a ON pc.activity_id = a.id
                LEFT JOIN users u_own ON a.faculty_id = u_own.id
                WHERE pc.activity_id IN ({$placeholders})
                  AND COALESCE(pc.status, 'active') = 'active'
                  AND pc.user_id != a.faculty_id
                  AND LOWER(COALESCE(pc.role, '')) != 'owner'
                ORDER BY pc.id ASC
            ");
            $stmt->execute($ids);
            $seenPerAct = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $aid = (int)$row['activity_id'];
                $uid = (int)$row['user_id'];
                $cname = trim((string)$row['name']);
                if ($cname === '') continue;
                $ckey = function_exists('cleanFacultyNameKey') ? cleanFacultyNameKey($cname) : strtolower($cname);
                $dbOwnerId = (int)($row['db_owner_id'] ?? 0);
                $dbOwnerKey = trim((string)($row['db_owner_name'] ?? ''));
                $dbOwnerCanon = $dbOwnerKey !== ''
                    ? (function_exists('cleanFacultyNameKey') ? cleanFacultyNameKey($dbOwnerKey) : strtolower($dbOwnerKey))
                    : '';
                $ownerInfo = $owners[$aid] ?? ['id' => 0, 'key' => ''];
                if (($dbOwnerId > 0 && $uid === $dbOwnerId)
                    || ($ownerInfo['id'] > 0 && $uid === $ownerInfo['id'])
                    || ($dbOwnerCanon !== '' && $ckey === $dbOwnerCanon)
                    || ($ownerInfo['key'] !== '' && $ckey === $ownerInfo['key'])) {
                    continue;
                }
                if (isset($seenPerAct[$aid][$ckey])) continue;
                $seenPerAct[$aid][$ckey] = true;
                $map[$aid][] = $cname;
            }
        } catch (\Throwable $e) {}

        return $map;
    }
}

if (!function_exists('renderActivityOwnerSubtext')) {
    /**
     * Renders "Owner: [Full Name]" and conditional "Collaborators: [Names]" subtext
     * beneath activity titles across all list views.
     */
    function renderActivityOwnerSubtext(array $activity, array $collabMap = [], string $fallbackName = ''): string
    {
        $aid = (int)($activity['id'] ?? 0);
        $ownerName = trim((string)($activity['faculty_name'] ?? ($activity['fn'] ?? $fallbackName)));
        if ($ownerName === '') $ownerName = 'Faculty Member';
        $collabs = $collabMap[$aid] ?? [];

        $html = '<div class="act-owner-meta" style="font-size:0.76rem; color:var(--text-muted); line-height:1.4; margin-top:2px; overflow-wrap:anywhere;">';
        $html .= '<div>Owner: <strong style="color:var(--text-main); font-weight:600;">' . htmlspecialchars($ownerName) . '</strong></div>';
        if (!empty($collabs)) {
            $html .= '<div>Collaborators: <span>' . htmlspecialchars(implode(', ', $collabs)) . '</span></div>';
        }
        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('ensureActivityReferenceTokenColumn')) {
    /**
     * Self-healing schema check: ensures activities.reference_token exists.
     */
    function ensureActivityReferenceTokenColumn(PDO $db): void
    {
        static $checked = false;
        if ($checked) return;
        $checked = true;
        try {
            $cols = $db->query("SHOW COLUMNS FROM activities LIKE 'reference_token'")->fetchAll(PDO::FETCH_COLUMN);
            if (empty($cols)) {
                $db->exec("ALTER TABLE activities ADD COLUMN reference_token VARCHAR(64) NULL DEFAULT NULL");
            }
        } catch (\Throwable $e) {
            error_log("reference_token schema check notice: " . $e->getMessage());
        }
    }
}

if (!function_exists('getOrCreateProposalReferenceLink')) {
    /**
     * Generates (or retrieves) a unique reference token and URL for a submitted proposal.
     */
    function getOrCreateProposalReferenceLink(PDO $db, int $activityId): array
    {
        if ($activityId <= 0) return ['token' => '', 'url' => ''];
        ensureActivityReferenceTokenColumn($db);

        try {
            $stmt = $db->prepare("SELECT reference_token FROM activities WHERE id = ? LIMIT 1");
            $stmt->execute([$activityId]);
            $token = trim((string)$stmt->fetchColumn());
            if ($token === '') {
                $token = bin2hex(random_bytes(16));
                $db->prepare("UPDATE activities SET reference_token = ? WHERE id = ?")->execute([$token, $activityId]);
            }
            $base = defined('BASE_URL') ? BASE_URL : '';
            return [
                'token' => $token,
                'url'   => $base . '/faculty/proposal-view.php?id=' . $activityId . '&ref=' . urlencode($token),
            ];
        } catch (\Throwable $e) {
            error_log("getOrCreateProposalReferenceLink error: " . $e->getMessage());
            return ['token' => '', 'url' => ''];
        }
    }
}

if (!function_exists('hasValidProposalReferenceAccess')) {
    /**
     * Checks whether a user has read-only reference link access via URL ?ref= token
     * or via a dispatched Reference Link notification.
     */
    function hasValidProposalReferenceAccess(PDO $db, int $activityId, int $userId, string $refToken = ''): bool
    {
        if ($activityId <= 0 || $userId <= 0) return false;
        ensureActivityReferenceTokenColumn($db);

        try {
            if ($refToken !== '') {
                $stmt = $db->prepare("SELECT reference_token FROM activities WHERE id = ? LIMIT 1");
                $stmt->execute([$activityId]);
                $stored = trim((string)$stmt->fetchColumn());
                if ($stored !== '' && hash_equals($stored, $refToken)) {
                    return true;
                }
            }
            $nStmt = $db->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND activity_id = ? AND message LIKE 'Reference Link%'");
            $nStmt->execute([$userId, $activityId]);
            return ((int)$nStmt->fetchColumn() > 0);
        } catch (\Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('dispatchProposalReferenceLinks')) {
    /**
     * Automatically sends the proposal's event reference link to all active eligible
     * users (Faculty, Program Heads, Student Org Heads, Events Committee Heads)
     * who are NOT yet assigned as collaborators (or owner) on this proposal.
     */
    function dispatchProposalReferenceLinks(PDO $db, int $activityId, int $ownerId, string $proposalTitle, string $ownerName = 'Faculty Member'): int
    {
        if ($activityId <= 0 || $ownerId <= 0) return 0;

        $ref = getOrCreateProposalReferenceLink($db, $activityId);
        if (empty($ref['url'])) return 0;

        // Exclude proposal owner, active assigned collaborators, and anyone already notified for this proposal
        $excludeIds = [$ownerId => true];
        try {
            $collabStmt = $db->prepare("
                SELECT user_id FROM proposal_collaborators
                WHERE activity_id = ? AND COALESCE(status, 'active') = 'active'
            ");
            $collabStmt->execute([$activityId]);
            foreach ($collabStmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                if ((int)$cid > 0) $excludeIds[(int)$cid] = true;
            }
        } catch (\Throwable $e) {}

        try {
            $alreadyStmt = $db->prepare("
                SELECT DISTINCT user_id FROM notifications
                WHERE activity_id = ? AND message LIKE 'Reference Link%'
            ");
            $alreadyStmt->execute([$activityId]);
            foreach ($alreadyStmt->fetchAll(PDO::FETCH_COLUMN) as $nid) {
                if ((int)$nid > 0) $excludeIds[(int)$nid] = true;
            }
        } catch (\Throwable $e) {}

        try {
            $eligibleStmt = $db->query("
                SELECT id FROM users
                WHERE role IN ('faculty', 'program_head', 'admin1', 'admin2')
                  AND COALESCE(is_active, 1) = 1
            ");
            $candidateIds = $eligibleStmt ? $eligibleStmt->fetchAll(PDO::FETCH_COLUMN) : [];
            $recipientIds = [];
            foreach ($candidateIds as $uid) {
                $uid = (int)$uid;
                if ($uid > 0 && !isset($excludeIds[$uid])) {
                    $recipientIds[] = $uid;
                    $excludeIds[$uid] = true;
                }
            }
            if (empty($recipientIds)) return 0;

            $msg = "Reference Link shared by {$ownerName}: {$proposalTitle} — {$ref['url']}";
            $notifStmt = $db->prepare("INSERT INTO notifications (user_id, activity_id, message) VALUES (?, ?, ?)");
            $sent = 0;
            foreach ($recipientIds as $rid) {
                $notifStmt->execute([$rid, $activityId, $msg]);
                $sent++;
            }
            return $sent;
        } catch (\Throwable $e) {
            error_log("dispatchProposalReferenceLinks error: " . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('resolveNotificationTargetUrl')) {
    /**
     * Resolves the destination URL when a user clicks a notification.
     * Collaboration reference links and join-request notifications preserve their exact
     * proposal-view / proposal-edit target (including any ?ref= token) across all roles.
     */
    function resolveNotificationTargetUrl(?int $activityId, string $userRole, string $message = '', string $baseUrl = ''): string
    {
        $base = $baseUrl !== '' ? rtrim($baseUrl, '/') : (defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : '');
        $msg = trim($message);
        if ($msg !== '' && preg_match('#/(faculty/(?:proposal-view|proposal-edit)\.php\?id=\d+(?:&ref=[A-Za-z0-9_-]+)?)#i', $msg, $m)) {
            return $base . '/' . $m[1];
        }
        $aid = (int)$activityId;
        if ($aid <= 0) {
            return '';
        }
        if (in_array($userRole, ['admin1', 'admin2', 'dean'], true)) {
            if ($msg !== '' && (stripos($msg, 'post-event') !== false || stripos($msg, 'post event') !== false)) {
                return $base . '/' . $userRole . '/post-event-view.php?id=' . $aid;
            }
            return $base . '/' . $userRole . '/review.php?id=' . $aid;
        }
        return $base . '/faculty/view-activity.php?id=' . $aid;
    }
}

if (!function_exists('ensureProposalJoinRequestsTable')) {
    /**
     * Self-healing schema helper: ensures proposal_join_requests exists.
     */
    function ensureProposalJoinRequestsTable(PDO $db): void
    {
        static $created = false;
        if ($created) return;
        $created = true;
        try {
            $db->exec("
                CREATE TABLE IF NOT EXISTS proposal_join_requests (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    activity_id INT NOT NULL,
                    user_id INT NOT NULL,
                    requested_role VARCHAR(40) NOT NULL DEFAULT 'co_author',
                    status VARCHAR(30) NOT NULL DEFAULT 'pending',
                    reviewed_by INT NULL DEFAULT NULL,
                    reviewed_at TIMESTAMP NULL DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_join_req (activity_id, user_id),
                    INDEX idx_join_req_act_status (activity_id, status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        } catch (\Throwable $e) {
            error_log("ensureProposalJoinRequestsTable notice: " . $e->getMessage());
        }
    }
}

if (!function_exists('getUserJoinRequestStatus')) {
    /**
     * Returns 'pending', 'approved', 'declined', or null for a user's join request on a proposal.
     */
    function getUserJoinRequestStatus(PDO $db, int $activityId, int $userId): ?string
    {
        if ($activityId <= 0 || $userId <= 0) return null;
        ensureProposalJoinRequestsTable($db);
        try {
            $stmt = $db->prepare("SELECT status FROM proposal_join_requests WHERE activity_id = ? AND user_id = ? LIMIT 1");
            $stmt->execute([$activityId, $userId]);
            $st = $stmt->fetchColumn();
            return $st ? (string)$st : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('getProposalJoinRequests')) {
    /**
     * Lists join requests for a proposal filtered by status ('pending', 'all', etc.).
     */
    function getProposalJoinRequests(PDO $db, int $activityId, string $status = 'pending'): array
    {
        if ($activityId <= 0) return [];
        ensureProposalJoinRequestsTable($db);
        try {
            $sql = "
                SELECT r.id, r.activity_id, r.user_id, r.requested_role, r.status, r.created_at,
                       u.name, u.email, u.department, u.role AS system_role
                FROM proposal_join_requests r
                JOIN users u ON r.user_id = u.id
                WHERE r.activity_id = ?
            ";
            $params = [$activityId];
            if ($status !== 'all') {
                $sql .= " AND r.status = ?";
                $params[] = $status;
            }
            $sql .= " ORDER BY r.created_at DESC, r.id DESC";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('requestToJoinProposal')) {
    /**
     * Submits a collaboration join request from an eligible user viewing a Reference Link
     * and notifies the Proposal Owner for one-click approval.
     */
    function requestToJoinProposal(PDO $db, int $activityId, int $userId, string $refToken = ''): array
    {
        if ($activityId <= 0 || $userId <= 0) {
            return ['success' => false, 'error' => 'Invalid proposal or user session.'];
        }
        ensureProposalJoinRequestsTable($db);

        $actStmt = $db->prepare("SELECT id, faculty_id, title, status FROM activities WHERE id = ? LIMIT 1");
        $actStmt->execute([$activityId]);
        $act = $actStmt->fetch(PDO::FETCH_ASSOC);
        if (!$act) {
            return ['success' => false, 'error' => 'Proposal not found.'];
        }
        if ((int)$act['faculty_id'] === $userId) {
            return ['success' => false, 'error' => 'You are already the Proposal Owner.'];
        }
        if (!isProposalEditableStatus($act['status'] ?? '')) {
            return ['success' => false, 'error' => 'This proposal is already under review or completed and cannot accept new collaborators.'];
        }

        $uStmt = $db->prepare("SELECT id, name, role, department, COALESCE(is_active, 1) AS is_active FROM users WHERE id = ? LIMIT 1");
        $uStmt->execute([$userId]);
        $reqUser = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$reqUser || (int)$reqUser['is_active'] !== 1) {
            return ['success' => false, 'error' => 'Your account is not active.'];
        }
        if (!in_array($reqUser['role'], ['faculty', 'program_head', 'admin1', 'admin2'], true)) {
            return ['success' => false, 'error' => 'Only Faculty, Program Heads, Student Org Heads, and Events Committee Heads may request to join.'];
        }

        $hasAccess = canUserAccessActivity($activityId, 'view', $userId, $reqUser['role'], $reqUser['department'] ?? '')
            || hasValidProposalReferenceAccess($db, $activityId, $userId, $refToken);
        if (!$hasAccess) {
            return ['success' => false, 'error' => 'You do not have access to request joining this proposal.'];
        }

        $cChk = $db->prepare("SELECT COUNT(*) FROM proposal_collaborators WHERE activity_id = ? AND user_id = ? AND COALESCE(status, 'active') = 'active'");
        $cChk->execute([$activityId, $userId]);
        if ((int)$cChk->fetchColumn() > 0) {
            return ['success' => false, 'error' => 'You are already a collaborator on this proposal.'];
        }

        $existing = getUserJoinRequestStatus($db, $activityId, $userId);
        if ($existing === 'pending') {
            return ['success' => true, 'already_pending' => true, 'message' => 'Your request to join is already pending approval from the Proposal Owner.'];
        }

        $ins = $db->prepare("
            INSERT INTO proposal_join_requests (activity_id, user_id, requested_role, status, created_at)
            VALUES (?, ?, 'co_author', 'pending', NOW())
            ON DUPLICATE KEY UPDATE status = 'pending', requested_role = 'co_author', reviewed_by = NULL, reviewed_at = NULL, created_at = NOW()
        ");
        $ins->execute([$activityId, $userId]);

        $reqName = trim((string)($reqUser['name'] ?? 'Collaborator'));
        $title = trim((string)($act['title'] ?? 'Proposal'));
        $base = defined('BASE_URL') ? BASE_URL : '';
        $reviewUrl = $base . '/faculty/proposal-view.php?id=' . $activityId;
        try {
            $nStmt = $db->prepare("INSERT INTO notifications (user_id, activity_id, message) VALUES (?, ?, ?)");
            $nStmt->execute([
                (int)$act['faculty_id'],
                $activityId,
                "Join Request: {$reqName} requested to join '{$title}' — Review & Accept: {$reviewUrl}"
            ]);
            logProposalContribution($activityId, $userId, 'requested_to_join', 'Collaborators', "{$reqName} requested to join as Co-Author (Can Edit)", $db);
        } catch (\Throwable $e) {}

        return [
            'success' => true,
            'message' => 'Join request sent to the Proposal Owner. You will be notified once approved to edit.'
        ];
    }
}

if (!function_exists('respondToProposalJoinRequest')) {
    /**
     * Allows the Proposal Owner to approve (granting Can Edit / Can View) or decline a join request.
     */
    function respondToProposalJoinRequest(PDO $db, int $requestId, string $decision, string $grantRole, int $reviewerId): array
    {
        if ($requestId <= 0 || $reviewerId <= 0) {
            return ['success' => false, 'error' => 'Invalid join request or user.'];
        }
        ensureProposalJoinRequestsTable($db);

        $rStmt = $db->prepare("
            SELECT r.*, a.faculty_id AS owner_id, a.title AS proposal_title, a.status AS activity_status,
                   u.name AS requester_name, u.role AS requester_system_role
            FROM proposal_join_requests r
            JOIN activities a ON r.activity_id = a.id
            JOIN users u ON r.user_id = u.id
            WHERE r.id = ?
            LIMIT 1
        ");
        $rStmt->execute([$requestId]);
        $req = $rStmt->fetch(PDO::FETCH_ASSOC);
        if (!$req) {
            return ['success' => false, 'error' => 'Join request not found.'];
        }

        $activityId = (int)$req['activity_id'];
        $ownerId = (int)$req['owner_id'];
        if ($reviewerId !== $ownerId) {
            return ['success' => false, 'error' => 'Only the Proposal Owner can approve or decline join requests.'];
        }

        $decisionNorm = strtolower(trim($decision));
        if (!in_array($decisionNorm, ['approve', 'decline'], true)) {
            return ['success' => false, 'error' => 'Invalid decision action.'];
        }

        $base = defined('BASE_URL') ? BASE_URL : '';
        $title = trim((string)($req['proposal_title'] ?? 'Proposal'));
        $requesterId = (int)$req['user_id'];
        $requesterName = trim((string)($req['requester_name'] ?? 'Collaborator'));

        if ($decisionNorm === 'approve') {
            $cleanGrant = in_array(strtolower(trim($grantRole)), ['contributor', 'can_view'], true) ? 'contributor' : 'co_author';
            $addRes = addProposalCollaborator($activityId, $requesterId, $cleanGrant, $reviewerId, $db);
            if (empty($addRes['success']) && stripos((string)($addRes['error'] ?? ''), 'already an active collaborator') === false) {
                return ['success' => false, 'error' => $addRes['error'] ?? 'Could not add collaborator.'];
            }
            $db->prepare("UPDATE proposal_join_requests SET status = 'approved', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
               ->execute([$reviewerId, $requestId]);

            $editUrl = $base . '/faculty/proposal-edit.php?id=' . $activityId;
            try {
                $db->prepare("INSERT INTO notifications (user_id, activity_id, message) VALUES (?, ?, ?)")
                   ->execute([$requesterId, $activityId, "Join Request Accepted: You now have collaborator access to view and edit '{$title}' — {$editUrl}"]);
            } catch (\Throwable $e) {}

            return [
                'success'     => true,
                'activity_id' => $activityId,
                'decision'    => 'approved',
                'message'     => "Approved {$requesterName} as " . formatCollaboratorRole($cleanGrant) . "."
            ];
        }

        $db->prepare("UPDATE proposal_join_requests SET status = 'declined', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
           ->execute([$reviewerId, $requestId]);
        try {
            $db->prepare("INSERT INTO notifications (user_id, activity_id, message) VALUES (?, ?, ?)")
               ->execute([$requesterId, $activityId, "Join Request Declined: Your request to join '{$title}' was declined by the Proposal Owner."]);
            logProposalContribution($activityId, $reviewerId, 'declined_join_request', 'Collaborators', "Declined join request from {$requesterName}", $db);
        } catch (\Throwable $e) {}

        return [
            'success'     => true,
            'activity_id' => $activityId,
            'decision'    => 'declined',
            'message'     => "Declined join request from {$requesterName}."
        ];
    }
}

if (!function_exists('countInvolvedFacultyForProposal')) {
    /**
     * Counts distinct actual faculty members involved on this specific proposal:
     * 1. Lead Proponent / Proposal Owner (activities.faculty_id)
     * 2. Active Assigned Collaborators (proposal_collaborators where status = 'active')
     * Excludes manpower committees and external/duplicate task names so the count
     * reflects true proposal collaborators only.
     */
    function countInvolvedFacultyForProposal(PDO $db, int $activityId): array
    {
        if ($activityId <= 0) {
            return ['count' => 0, 'names' => [], 'meets_minimum' => false];
        }

        $people = [];
        $seenIds = [];
        $eligibleRoles = ['faculty', 'program_head', 'admin1', 'admin2'];

        $addPerson = function ($userId, $rawName, $role = 'faculty') use (&$people, &$seenIds, $eligibleRoles) {
            $uid = (int)$userId;
            if ($uid > 0 && isset($seenIds[$uid])) {
                return;
            }
            $rNorm = strtolower(trim((string)$role));
            if ($rNorm !== '' && !in_array($rNorm, $eligibleRoles, true)) {
                return;
            }
            $name = trim((string)$rawName);
            if ($name === '') return;
            $key = function_exists('cleanFacultyNameKey')
                ? cleanFacultyNameKey($name)
                : strtolower(preg_replace('/\s+/', ' ', $name));
            if ($key === '') return;
            if ($uid > 0) $seenIds[$uid] = true;
            if (!isset($people[$key])) {
                $people[$key] = $name;
            }
        };

        $ownerCount = 0;
        // 1. Proposal Owner (if valid active faculty/personnel account)
        try {
            $st = $db->prepare("
                SELECT u.id, u.name, u.role
                FROM activities a
                JOIN users u ON a.faculty_id = u.id
                WHERE a.id = ?
                  AND COALESCE(u.is_active, 1) = 1
                LIMIT 1
            ");
            $st->execute([$activityId]);
            if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                $beforeCnt = count($people);
                $addPerson($row['id'], $row['name'], $row['role']);
                if (count($people) > $beforeCnt) {
                    $ownerCount = 1;
                }
            }
        } catch (\Throwable $e) {}

        // 2. Active Assigned Collaborators on this proposal
        try {
            $st = $db->prepare("
                SELECT u.id, u.name, u.role
                FROM proposal_collaborators pc
                JOIN users u ON pc.user_id = u.id
                WHERE pc.activity_id = ?
                  AND COALESCE(pc.status, 'active') = 'active'
                  AND LOWER(COALESCE(pc.role, '')) != 'owner'
                  AND COALESCE(u.is_active, 1) = 1
                ORDER BY pc.id ASC
            ");
            $st->execute([$activityId]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $addPerson($row['id'], $row['name'], $row['role']);
            }
        } catch (\Throwable $e) {}

        $count = count($people);
        return [
            'count'              => $count,
            'owner_count'        => $ownerCount,
            'collaborator_count' => max(0, $count - $ownerCount),
            'names'              => array_values($people),
            'meets_minimum'      => ($count >= 3),
        ];
    }
}

if (!function_exists('renderProposalCollaboratorsStrip')) {
    /**
     * Renders a sleek bar showing Proposal Owner + all assigned faculty collaborators
     * across Review Proposal and Activity Detail views.
     */
    function renderProposalCollaboratorsStrip(PDO $db, int $activityId, array $activity = []): string
    {
        if ($activityId <= 0) return '';
        $ownerName = trim((string)($activity['faculty_name'] ?? ($activity['fn'] ?? '')));
        if ($ownerName === '') {
            try {
                $owQ = $db->prepare("SELECT u.name FROM activities a JOIN users u ON a.faculty_id = u.id WHERE a.id = ? LIMIT 1");
                $owQ->execute([$activityId]);
                $ownerName = trim((string)$owQ->fetchColumn());
            } catch (\Throwable $e) {}
        }
        if ($ownerName === '') $ownerName = 'Faculty Proponent';

        $collabs = function_exists('getProposalCollaborators') ? getProposalCollaborators($activityId, $db, false) : [];
        $collabCount = count($collabs);

        $ownerPill = '<span style="background:rgba(2, 132, 199, 0.12); color:#0284C7; border:1px solid #38BDF8; font-size:0.78rem; padding:4px 10px; border-radius:14px; display:inline-flex; align-items:center; gap:5px; font-weight:600;">'
            . '👑 <strong>' . htmlspecialchars($ownerName) . '</strong>'
            . ' <span style="opacity:0.85; font-weight:500;">(Owner)</span>'
            . '</span>';

        $pills = '';
        foreach ($collabs as $c) {
            $rNorm = strtolower(trim((string)($c['role'] ?? 'contributor')));
            $isEdit = in_array($rNorm, ['co_author', 'can_edit'], true);
            $bg = $isEdit ? 'rgba(16, 185, 129, 0.12)' : 'rgba(100, 116, 139, 0.12)';
            $fg = $isEdit ? '#047857' : 'var(--text-main, #334155)';
            $bd = $isEdit ? '#6EE7B7' : 'var(--border, #cbd5e1)';
            $icon = $isEdit ? '✍️' : '👁️';
            $label = function_exists('formatCollaboratorRole') ? formatCollaboratorRole($rNorm) : ($isEdit ? 'Can Edit' : 'Can View');

            $pills .= '<span style="background:' . $bg . '; color:' . $fg . '; border:1px solid ' . $bd . '; font-size:0.78rem; padding:4px 10px; border-radius:14px; display:inline-flex; align-items:center; gap:5px; font-weight:600;">'
                . $icon . ' <strong>' . htmlspecialchars((string)($c['name'] ?? '')) . '</strong>'
                . ' <span style="opacity:0.85; font-weight:500;">(' . htmlspecialchars($label) . ')</span>'
                . '</span>';
        }

        if ($collabCount === 0) {
            $pills = '<span style="font-size:0.78rem; color:var(--text-muted, #64748b); font-style:italic;">No additional faculty collaborators assigned yet.</span>';
        }

        return '<div class="proposal-team-strip" style="display:flex; align-items:center; flex-wrap:wrap; gap:8px; padding:12px 16px; margin-bottom:16px; border:1px solid var(--border, #e2e8f0); border-left:4px solid var(--sti-blue, #0284C7); border-radius:8px; background:var(--bg-card, #ffffff);">'
            . '<span style="font-size:0.82rem; font-weight:700; color:var(--text-main, #1e293b); display:inline-flex; align-items:center; gap:6px;">👤 Proposal Owner:</span>'
            . $ownerPill
            . '<span style="color:var(--border, #cbd5e1); margin:0 2px;">|</span>'
            . '<span style="font-size:0.82rem; font-weight:700; color:var(--text-main, #1e293b); display:inline-flex; align-items:center; gap:6px;">👥 Collaborators (' . $collabCount . '):</span>'
            . $pills
            . '</div>';
    }
}

if (!function_exists('renderDynamicFacultyTaskOptgroups')) {
    /**
     * Renders <optgroup> options for Faculty Task Assignment dropdowns,
     * dynamically merging live database users so newly added users by System Admin
     * automatically appear under their department.
     */
    function renderDynamicFacultyTaskOptgroups(array $groups, array $facultyUsers = [], $selectedUserId = null, $selectedName = null): string
    {
        $simplify = function (string $n): string {
            $clean = preg_replace('/\b(Mr|Ms|Mrs|Dr|LPT|MAEd|PE|RN|MBA)\b\.?/i', '', $n);
            return preg_replace('/[^a-zA-Z0-9]/', '', strtolower($clean));
        };

        $mergedGroups = $groups;
        $knownKeys = [];
        foreach ($mergedGroups as $dept => $names) {
            foreach ($names as $facName) {
                $k = $simplify((string)$facName);
                if ($k !== '') $knownKeys[$k] = true;
            }
        }

        // Merge any database users (e.g. newly created by System Admin) not already listed
        foreach ($facultyUsers as $fu) {
            $uName = trim((string)($fu['name'] ?? ''));
            if ($uName === '') continue;
            $k = $simplify($uName);
            if ($k !== '' && isset($knownKeys[$k])) continue;
            if ($k !== '') $knownKeys[$k] = true;

            $rawDept = trim((string)($fu['department'] ?? ''));
            $normDept = function_exists('normalizeDepartmentName') ? normalizeDepartmentName($rawDept) : $rawDept;
            $targetGroup = match ($normDept) {
                'IT'  => 'Information Technology Department',
                'THM' => 'THM Department',
                'GE'  => 'General Education Department',
                default => ($rawDept !== '' ? $rawDept : 'Other Faculty'),
            };
            $mergedGroups[$targetGroup][] = $uName;
        }

        $html = '';
        foreach ($mergedGroups as $dept => $names) {
            if (empty($names)) continue;
            $html .= '<optgroup label="' . htmlspecialchars($dept, ENT_QUOTES) . '">';
            foreach ($names as $facName) {
                $matchedId = '';
                $target = $simplify((string)$facName);
                foreach ($facultyUsers as $fu) {
                    $uName = $fu['name'] ?? '';
                    if (strcasecmp(trim($uName), trim($facName)) === 0 || ($target !== '' && $simplify($uName) === $target)) {
                        $matchedId = (int)$fu['id'];
                        break;
                    }
                }
                $isSel = false;
                if (!empty($selectedUserId) && $matchedId && (int)$selectedUserId === (int)$matchedId) {
                    $isSel = true;
                } elseif (!empty($selectedName)) {
                    $selTarget = $simplify((string)$selectedName);
                    if (strcasecmp(trim((string)$selectedName), trim($facName)) === 0 || ($target !== '' && $selTarget === $target)) {
                        $isSel = true;
                    }
                }
                $selAttr = $isSel ? ' selected' : '';
                $valAttr = $matchedId ? (string)$matchedId : '';
                $html .= '<option value="' . htmlspecialchars($valAttr, ENT_QUOTES) . '" data-name="' . htmlspecialchars($facName, ENT_QUOTES) . '"' . $selAttr . '>' . htmlspecialchars($facName, ENT_QUOTES) . '</option>';
            }
            $html .= '</optgroup>';
        }
        return $html;
    }
}

if (!function_exists('ensureCmsTeachersTable')) {
    /**
     * Self-healing schema check: creates cms_teachers table and seeds initial
     * directory entries from getOfficialFacultyRoster() on first run.
     */
    function ensureCmsTeachersTable(PDO $db): void
    {
        static $done = false;
        if ($done) return;
        $done = true;

        try {
            $db->exec("
                CREATE TABLE IF NOT EXISTS cms_teachers (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    full_name VARCHAR(150) NOT NULL,
                    department VARCHAR(120) NOT NULL DEFAULT 'IT Department',
                    position_title VARCHAR(120) NULL DEFAULT 'Faculty',
                    email VARCHAR(190) NULL DEFAULT NULL,
                    is_active TINYINT(1) NOT NULL DEFAULT 1,
                    created_by INT NULL DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_teacher_name_dept (full_name, department)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");

            $cnt = (int)$db->query("SELECT COUNT(*) FROM cms_teachers")->fetchColumn();
            if ($cnt === 0) {
                $seedGroups = function_exists('getOfficialFacultyRoster') ? getOfficialFacultyRoster() : [];
                $ins = $db->prepare("
                    INSERT IGNORE INTO cms_teachers (full_name, department, position_title, is_active)
                    VALUES (?, ?, 'Faculty', 1)
                ");
                foreach ($seedGroups as $dept => $names) {
                    foreach ($names as $tName) {
                        $tName = trim((string)$tName);
                        if ($tName !== '') {
                            $ins->execute([$tName, $dept]);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log("ensureCmsTeachersTable notice: " . $e->getMessage());
        }
    }
}

if (!function_exists('getCmsTeachers')) {
    /**
     * Retrieves teachers managed via the CMS module.
     */
    function getCmsTeachers(PDO $db, bool $activeOnly = true): array
    {
        ensureCmsTeachersTable($db);
        try {
            $sql = "SELECT * FROM cms_teachers" . ($activeOnly ? " WHERE is_active = 1" : "") . " ORDER BY department ASC, full_name ASC";
            return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('getDynamicFacultyDepartmentGroups')) {
    /**
     * Builds department-grouped teacher lists dynamically from cms_teachers
     * (without hardcoding) so newly added teachers appear across proposal forms.
     */
    function getDynamicFacultyDepartmentGroups(PDO $db): array
    {
        $teachers = getCmsTeachers($db, true);
        $groups = [];
        foreach ($teachers as $t) {
            $rawDept = trim((string)($t['department'] ?? ''));
            $normDept = function_exists('normalizeDepartmentName') ? normalizeDepartmentName($rawDept) : $rawDept;
            $label = match ($normDept) {
                'IT'  => 'Information Technology Department',
                'THM' => 'THM Department',
                'GE'  => 'General Education Department',
                default => ($rawDept !== '' ? $rawDept : 'Other Faculty'),
            };
            $name = trim((string)($t['full_name'] ?? ''));
            if ($name !== '') {
                $groups[$label][] = $name;
            }
        }
        return $groups;
    }
}

if (!function_exists('checkSupervisorMinimumRequirements')) {
    /**
     * Evaluates the 5 mandatory supervisor minimum requirements before a proposal
     * can be accepted, endorsed, or approved by admin1, admin2, or dean.
     */
    function checkSupervisorMinimumRequirements(PDO $db, int $activityId): array
    {
        if ($activityId <= 0) {
            return ['passed' => false, 'checks' => [], 'missing' => ['Invalid proposal ID']];
        }

        $act = null;
        try {
            $st = $db->prepare("SELECT * FROM activities WHERE id = ? LIMIT 1");
            $st->execute([$activityId]);
            $act = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {}

        if (!$act) {
            return ['passed' => false, 'checks' => [], 'missing' => ['Proposal not found']];
        }

        // 1. Schedule & Venue
        $hasScheduleVenue = (
            trim((string)($act['title'] ?? '')) !== ''
            && trim((string)($act['venue'] ?? '')) !== ''
            && !empty($act['event_date'])
        );

        // 2. Rationale & Objectives
        $hasObj = (
            trim((string)($act['general_objectives'] ?? '')) !== ''
            || trim((string)($act['specific_objectives'] ?? '')) !== ''
            || trim((string)($act['objectives'] ?? '')) !== ''
        );
        $hasRationaleObj = (
            trim((string)($act['rationale'] ?? '')) !== ''
            && $hasObj
        );

        // 3. Minimum 3 Faculty Members Involved
        $facInfo = function_exists('countInvolvedFacultyForProposal')
            ? countInvolvedFacultyForProposal($db, $activityId)
            : ['count' => 0, 'meets_minimum' => false];
        $hasThreeFaculty = !empty($facInfo['meets_minimum']);

        // 4. Target Participants & Action Timeline/Tasks
        $partCnt = 0;
        $schedOrTaskCnt = 0;
        try {
            $partCnt = (int)$db->query("SELECT COUNT(*) FROM activity_participants WHERE activity_id = {$activityId}")->fetchColumn();
        } catch (\Throwable $e) {}
        if ($partCnt === 0 && trim((string)($act['target_participants'] ?? '')) !== '') {
            $partCnt = 1;
        }
        try {
            $schedOrTaskCnt += (int)$db->query("SELECT COUNT(*) FROM schedules WHERE activity_id = {$activityId}")->fetchColumn();
        } catch (\Throwable $e) {}
        try {
            $schedOrTaskCnt += (int)$db->query("SELECT COUNT(*) FROM faculty_tasks WHERE activity_id = {$activityId}")->fetchColumn();
        } catch (\Throwable $e) {}
        $hasParticipantsAndPlan = ($partCnt > 0 && $schedOrTaskCnt > 0);

        // 5. KPI / Evaluation Criteria
        $kpiCnt = 0;
        try {
            $kpiCnt = (int)$db->query("SELECT COUNT(*) FROM kpi_evaluations WHERE activity_id = {$activityId}")->fetchColumn();
        } catch (\Throwable $e) {}
        if ($kpiCnt === 0 && trim((string)($act['kpi_targets'] ?? '')) !== '') {
            $kpiCnt = 1;
        }
        if ($kpiCnt === 0 && !empty($act['evaluation_questions'])) {
            $decoded = json_decode((string)$act['evaluation_questions'], true);
            if (is_array($decoded) && count($decoded) > 0) {
                $kpiCnt = count($decoded);
            }
        }
        $hasKpi = ($kpiCnt > 0);

        $facTotal  = (int)($facInfo['count'] ?? 0);
        $facCollab = (int)($facInfo['collaborator_count'] ?? max(0, $facTotal - (int)($facInfo['owner_count'] ?? 0)));
        $facDetail = !empty($facInfo['owner_count'])
            ? "{$facTotal}/3 — Owner + {$facCollab} collaborator" . ($facCollab === 1 ? '' : 's')
            : "{$facTotal}/3";

        $checks = [
            ['label' => 'Event Title, Venue & Start/End Dates', 'passed' => $hasScheduleVenue],
            ['label' => 'Rationale & SMART Objectives', 'passed' => $hasRationaleObj],
            ['label' => 'Minimum 3 Faculty Members Involved (' . $facDetail . ')', 'passed' => $hasThreeFaculty],
            ['label' => 'Target Participants & Schedule/Task Plan', 'passed' => $hasParticipantsAndPlan],
            ['label' => 'KPI / Evaluation Criteria Defined', 'passed' => $hasKpi],
        ];

        $missing = [];
        foreach ($checks as $chk) {
            if (empty($chk['passed'])) {
                $missing[] = $chk['label'];
            }
        }

        return [
            'passed'        => empty($missing),
            'checks'        => $checks,
            'missing'       => $missing,
            'faculty_count' => (int)($facInfo['count'] ?? 0),
        ];
    }
}

if (!function_exists('renderSupervisorRequirementsHtml')) {
    /**
     * Renders the shared Supervisor Minimum Requirements Checklist inside review modals.
     */
    function renderSupervisorRequirementsHtml(array $reqCheck): string
    {
        $checks = $reqCheck['checks'] ?? [];
        if (empty($checks)) return '';
        $allPassed = !empty($reqCheck['passed']);
        $bg = $allPassed ? 'rgba(16, 185, 129, 0.08)' : 'rgba(239, 68, 68, 0.08)';
        $border = $allPassed ? '#6EE7B7' : '#FCA5A5';
        $titleColor = $allPassed ? '#047857' : '#B91C1C';

        $html = '<div style="margin-bottom:14px; padding:10px 12px; border-radius:8px; background:' . $bg . '; border:1px solid ' . $border . '; font-size:0.8rem;">';
        $html .= '<div style="font-weight:700; color:' . $titleColor . '; margin-bottom:6px;">'
            . ($allPassed ? '✓ Supervisor Minimum Requirements Met' : '⚠️ Minimum Supervisor Requirements Not Met')
            . '</div>';
        $html .= '<ul style="margin:0; padding-left:18px; list-style:none;">';
        foreach ($checks as $chk) {
            $icon = !empty($chk['passed']) ? '✅' : '❌';
            $html .= '<li style="margin-bottom:2px;">' . $icon . ' ' . htmlspecialchars($chk['label']) . '</li>';
        }
        $html .= '</ul>';
        if (!$allPassed) {
            $html .= '<div style="margin-top:6px; font-weight:600; color:#B91C1C;">Please return this proposal for revision until all minimum requirements are satisfied.</div>';
        }
        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('getFacultyEventInitiationStats')) {
    /**
     * Computes initiated event counts per active faculty/proponent member
     * and identifies the faculty member(s) who initiated the most events.
     */
    function getFacultyEventInitiationStats(PDO $db, ?string $deptFilter = null): array
    {
        $params = [];
        $deptSql = '';
        if ($deptFilter && $deptFilter !== 'all') {
            $norm = function_exists('normalizeDepartmentName') ? normalizeDepartmentName($deptFilter) : $deptFilter;
            if ($norm === 'IT') {
                $deptSql = " AND (u.department = 'IT Department' OR u.department LIKE '%IT%' OR u.department LIKE '%Information Technology%')";
            } elseif ($norm === 'THM') {
                $deptSql = " AND (u.department = 'THM Department' OR u.department LIKE '%THM%' OR u.department LIKE '%Hospitality%' OR u.department LIKE '%Tourism%')";
            } elseif ($norm === 'GE') {
                $deptSql = " AND (u.department = 'G.E. Department' OR u.department LIKE '%G.E%' OR u.department LIKE '%General Education%')";
            } else {
                $deptSql = " AND u.department = ?";
                $params[] = $deptFilter;
            }
        }

        $rows = [];
        try {
            $sql = "
                SELECT u.id, u.name, u.department, u.role,
                       COUNT(DISTINCT CASE WHEN a.id IS NOT NULL AND a.status != 'draft' THEN a.id END) AS total_initiated,
                       COUNT(DISTINCT CASE WHEN a.status IN ('approved', 'ongoing', 'completed') THEN a.id END) AS approved_completed,
                       COUNT(DISTINCT CASE WHEN a.status IN ('submitted', 'under_review', 'endorsed', 'pending_final_approval', 'resubmitted') THEN a.id END) AS in_review,
                       COUNT(DISTINCT CASE WHEN a.status = 'returned_for_revision' THEN a.id END) AS returned_cnt,
                       (SELECT COUNT(DISTINCT pc.activity_id)
                        FROM proposal_collaborators pc
                        JOIN activities ac ON ac.id = pc.activity_id
                        WHERE pc.user_id = u.id
                          AND pc.role != 'owner'
                          AND COALESCE(pc.status, 'active') = 'active'
                          AND COALESCE(ac.is_archived, 0) = 0
                          AND ac.faculty_id != u.id) AS collaborated_in
                FROM users u
                LEFT JOIN activities a ON a.faculty_id = u.id AND COALESCE(a.is_archived, 0) = 0
                WHERE u.role IN ('faculty', 'program_head', 'admin1', 'admin2')
                  AND COALESCE(u.is_active, 1) = 1
                  {$deptSql}
                GROUP BY u.id, u.name, u.department, u.role
                ORDER BY total_initiated DESC, approved_completed DESC, u.name ASC
            ";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            error_log("getFacultyEventInitiationStats error: " . $e->getMessage());
            $rows = [];
        }

        $maxInitiated = 0;
        $totalEvents  = 0;
        foreach ($rows as &$r) {
            $r['total_initiated']    = (int)($r['total_initiated'] ?? 0);
            $r['approved_completed'] = (int)($r['approved_completed'] ?? 0);
            $r['in_review']          = (int)($r['in_review'] ?? 0);
            $r['returned_cnt']       = (int)($r['returned_cnt'] ?? 0);
            $r['collaborated_in']    = (int)($r['collaborated_in'] ?? 0);
            if ($r['total_initiated'] > $maxInitiated) {
                $maxInitiated = $r['total_initiated'];
            }
            $totalEvents += $r['total_initiated'];
        }
        unset($r);

        $topInitiators = [];
        if ($maxInitiated > 0) {
            foreach ($rows as $r) {
                if ($r['total_initiated'] === $maxInitiated) {
                    $topInitiators[] = $r;
                }
            }
        }

        return [
            'rows'           => $rows,
            'top_initiators' => $topInitiators,
            'max_initiated'  => $maxInitiated,
            'total_events'   => $totalEvents,
        ];
    }
}

if (!function_exists('renderFacultyEventMonitoringCard')) {
    /**
     * Renders the responsive "Faculty Event Initiation Monitoring & Leaderboard" card
     * highlighting who has initiated the most events.
     */
    function renderFacultyEventMonitoringCard(PDO $db, ?string $deptFilter = null): string
    {
        $stats = getFacultyEventInitiationStats($db, $deptFilter);
        $rows = $stats['rows'];
        $tops = $stats['top_initiators'];
        $maxIni = (int)$stats['max_initiated'];

        $topNames = array_map(static fn($t) => $t['name'] . (!empty($t['department']) ? ' (' . $t['department'] . ')' : ''), $tops);
        $topSummary = !empty($topNames)
            ? implode(', ', $topNames) . " — {$maxIni} " . ($maxIni === 1 ? 'Event' : 'Events') . ' Initiated'
            : 'No submitted events recorded yet';

        ob_start();
        ?>
        <div class="card" id="facultyEventMonitoringCard" style="margin-bottom:20px; border:1.5px solid rgba(16,185,129,0.28);">
          <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
            <div>
              <h2 style="margin:0; display:flex; align-items:center; gap:8px;">
                <span>🏆</span> Faculty Event Initiation Monitoring
              </h2>
              <span style="font-size:0.78rem; color:var(--text-muted);">
                Tracks total submitted/initiated events per faculty member and highlights who has initiated the most events.
              </span>
            </div>
            <span class="badge badge-primary" style="font-size:0.74rem;">
              <?= count($rows) ?> Active Faculty · <?= (int)$stats['total_events'] ?> Initiated Events
            </span>
          </div>
          <div class="card-body">
            <div style="padding:12px 16px; border-radius:10px; background:rgba(16,185,129,0.09); border:1px solid rgba(16,185,129,0.35); margin-bottom:16px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;">
              <div style="display:flex; align-items:center; gap:10px;">
                <span style="font-size:1.4rem;">🥇</span>
                <div>
                  <div style="font-size:0.72rem; font-weight:700; text-transform:uppercase; color:#047857;">Most Events Initiated</div>
                  <div style="font-size:0.96rem; font-weight:800; color:var(--text-main);"><?= htmlspecialchars($topSummary) ?></div>
                </div>
              </div>
              <?php if ($maxIni > 0): ?>
                <span class="badge badge-success" style="font-size:0.75rem;">Top Event Initiator</span>
              <?php endif; ?>
            </div>

            <div class="table-wrap" style="max-height:380px; overflow-y:auto;">
              <table class="activity-table" style="width:100%; font-size:0.82rem;">
                <thead>
                  <tr>
                    <th style="width:52px;">Rank</th>
                    <th>Faculty / Proponent</th>
                    <th>Department</th>
                    <th>Initiated Events</th>
                    <th>Approved / Completed</th>
                    <th>In Review</th>
                    <th>Collaborated In</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($rows)): ?>
                    <tr><td colspan="7" style="text-align:center; padding:24px; color:var(--text-muted);">No faculty records found.</td></tr>
                  <?php else:
                    $rank = 0;
                    foreach ($rows as $r):
                      $rank++;
                      $isTop = ($maxIni > 0 && $r['total_initiated'] === $maxIni);
                      $barPct = $maxIni > 0 ? min(100, max(6, (int)round(($r['total_initiated'] / $maxIni) * 100))) : 0;
                  ?>
                    <tr style="<?= $isTop ? 'background:rgba(16,185,129,0.06);' : '' ?>">
                      <td style="font-weight:700;"><?= $isTop ? '🥇 #' . $rank : '#' . $rank ?></td>
                      <td>
                        <strong style="color:var(--text-main);"><?= htmlspecialchars($r['name']) ?></strong>
                        <?php if ($isTop): ?>
                          <span class="badge badge-success" style="font-size:0.68rem; margin-left:4px;">Most Initiated</span>
                        <?php endif; ?>
                      </td>
                      <td><?= htmlspecialchars($r['department'] ?: '—') ?></td>
                      <td>
                        <div style="display:flex; align-items:center; gap:8px;">
                          <strong style="min-width:24px; color:var(--text-main);"><?= (int)$r['total_initiated'] ?></strong>
                          <div style="flex:1; min-width:60px; max-width:120px; height:8px; background:var(--border); border-radius:999px; overflow:hidden;">
                            <div style="width:<?= $r['total_initiated'] > 0 ? $barPct : 0 ?>%; height:100%; background:<?= $isTop ? '#10b981' : '#0284c7' ?>; border-radius:999px;"></div>
                          </div>
                        </div>
                      </td>
                      <td><span class="badge badge-success" style="font-size:0.72rem;"><?= (int)$r['approved_completed'] ?></span></td>
                      <td><span class="badge badge-warning" style="font-size:0.72rem;"><?= (int)$r['in_review'] ?></span></td>
                      <td><span class="badge badge-secondary" style="font-size:0.72rem;"><?= (int)$r['collaborated_in'] ?></span></td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
        <?php
        return (string)ob_get_clean();
    }
}





if (!function_exists('deleteProposalCascade')) {
    /**
     * Safely purges an activity and all related child records and uploaded assets.
 */
    function deleteProposalCascade(int $activityId, ?PDO $db = null): bool
    {
        if ($activityId <= 0) return false;
        if ($db === null) {
            $db = getDB();
        }

        try {
            // 1. Fetch file paths for disk cleanup
            $stmt = $db->prepare("SELECT poster_path FROM activities WHERE id = ?");
            $stmt->execute([$activityId]);
            $act = $stmt->fetch(PDO::FETCH_ASSOC);

            $filesToDelete = [];
            if (!empty($act['poster_path'])) {
                $filesToDelete[] = $act['poster_path'];
            }

            // Floor plans
            try {
                $fpStmt = $db->prepare("SELECT file_path FROM floor_plans WHERE activity_id = ?");
                $fpStmt->execute([$activityId]);
                while ($row = $fpStmt->fetch(PDO::FETCH_ASSOC)) {
                    if (!empty($row['file_path'])) $filesToDelete[] = $row['file_path'];
                }
            } catch (\Throwable $e) {}

            // Documents
            try {
                $docStmt = $db->prepare("SELECT file_path FROM documents WHERE activity_id = ?");
                $docStmt->execute([$activityId]);
                while ($row = $docStmt->fetch(PDO::FETCH_ASSOC)) {
                    if (!empty($row['file_path'])) $filesToDelete[] = $row['file_path'];
                }
            } catch (\Throwable $e) {}

            // Task deliverables
            try {
                $delivStmt = $db->prepare("SELECT file_path FROM task_deliverables WHERE activity_id = ?");
                $delivStmt->execute([$activityId]);
                while ($row = $delivStmt->fetch(PDO::FETCH_ASSOC)) {
                    if (!empty($row['file_path'])) $filesToDelete[] = $row['file_path'];
                }
            } catch (\Throwable $e) {}

            // Unlink disk files safely
            if (defined('UPLOAD_PATH')) {
                foreach ($filesToDelete as $relPath) {
                    $clean = ltrim(str_replace(['../', '..\\'], '', $relPath), '/\\');
                    $full = UPLOAD_PATH . $clean;
                    if (file_exists($full) && is_file($full)) {
                        @unlink($full);
                    }
                }
            }

            // 2. Database cascading deletion
            try {
                $db->exec("SET FOREIGN_KEY_CHECKS = 0");
            } catch (\Throwable $e) {}

            $tablesWithActivityId = [
                'activity_kpi_analytics',
                'activity_participants',
                'approval_logs',
                'documents',
                'email_logs',
                'task_deliverables',
                'task_reminder_logs',
                'faculty_tasks',
                'floor_plans',
                'guidelines',
                'kpi_evaluations',
                'manpower',
                'materials',
                'notifications',
                'post_event',
                'program_sequence',
                'proposal_collaborators',
                'proposal_contribution_logs',
                'root_cause_analysis',
                'schedules',
                'section_comments',
                'section_revisions',
            ];

            foreach ($tablesWithActivityId as $table) {
                try {
                    $db->prepare("DELETE FROM `{$table}` WHERE activity_id = ?")->execute([$activityId]);
                } catch (\Throwable $tEx) {
                    // Ignore missing optional tables
                }
            }

            // Finally, delete the activity itself
            $delAct = $db->prepare("DELETE FROM activities WHERE id = ?");
            $delAct->execute([$activityId]);

            try {
                $db->exec("SET FOREIGN_KEY_CHECKS = 1");
            } catch (\Throwable $e) {}

            return true;
        } catch (\Throwable $e) {
            error_log("deleteProposalCascade error for ID {$activityId}: " . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('cleanupDuplicateProposals')) {
    /**
     * Automatically identifies duplicate proposal entries (e.g. from concurrent submissions or draft desyncs)
     * and deletes redundant duplicates, preserving the most complete/submitted proposal.
 */
    function cleanupDuplicateProposals(?PDO $db = null): array
    {
        if ($db === null) {
            $db = getDB();
        }

        $deletedIds = [];
        $retainedIds = [];

        try {
            // Find duplicate activities sharing the same faculty_id and case-insensitive trimmed title
            $sql = "SELECT faculty_id, LOWER(TRIM(title)) AS norm_title, COUNT(*) as cnt, GROUP_CONCAT(id ORDER BY id ASC) as group_ids
                    FROM activities
                    WHERE title IS NOT NULL AND TRIM(title) != ''
                    GROUP BY faculty_id, LOWER(TRIM(title))
                    HAVING COUNT(*) > 1";
            $groups = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

            foreach ($groups as $grp) {
                $ids = array_map('intval', explode(',', $grp['group_ids']));
                if (count($ids) <= 1) continue;

                $bestId = $ids[0];
                $bestScore = -1;

                foreach ($ids as $id) {
                    $score = 0;
                    $stmt = $db->prepare("SELECT status, submitted_at FROM activities WHERE id = ?");
                    $stmt->execute([$id]);
                    $row = $stmt->fetch(PDO::FETCH_ASSOC);
                    if (!$row) continue;

                    if ($row['status'] !== 'draft') {
                        $score += 100;
                    }
                    if (!empty($row['submitted_at'])) {
                        $score += 50;
                    }

                    // Count participants
                    try {
                        $pCount = (int)$db->query("SELECT COUNT(*) FROM activity_participants WHERE activity_id = {$id}")->fetchColumn();
                        $score += ($pCount * 2);
                    } catch (\Throwable $e) {}

                    // Count materials
                    try {
                        $mCount = (int)$db->query("SELECT COUNT(*) FROM materials WHERE activity_id = {$id}")->fetchColumn();
                        $score += $mCount;
                    } catch (\Throwable $e) {}

                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $bestId = $id;
                    }
                }

                $retainedIds[] = $bestId;

                // Delete the duplicate copies
                foreach ($ids as $dupId) {
                    if ($dupId !== $bestId && !in_array($dupId, $deletedIds, true)) {
                        deleteProposalCascade($dupId, $db);
                        $deletedIds[] = $dupId;
                    }
                }
            }

            // Also specifically scan for 'Future Professionals' or 'Career Readiness' duplicates across all entries
            $fps = $db->query("SELECT id, faculty_id, status FROM activities WHERE title LIKE '%Future Professionals%' OR title LIKE '%Career Readiness%' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            if (count($fps) > 1) {
                $keepId = $fps[0]['id'];
                foreach ($fps as $fpRow) {
                    $fId = (int)$fpRow['id'];
                    if ($fId !== $keepId && !in_array($fId, $deletedIds, true)) {
                        deleteProposalCascade($fId, $db);
                        $deletedIds[] = $fId;
                    }
                }
                if (!in_array($keepId, $retainedIds, true)) {
                    $retainedIds[] = $keepId;
                }
            }
        } catch (\Throwable $ex) {
            error_log("cleanupDuplicateProposals error: " . $ex->getMessage());
        }

        return ['deleted_ids' => $deletedIds, 'retained_ids' => $retainedIds];
    }
}

if (!function_exists('parseKpiTargetMetric')) {
    /**
     * Parses human-entered KPI target strings into structured numerical targets and scales.
     * Handles formats like "500 Participants", "90%", "Rating: 4.5", "4.0 / 5.0", "3.5 out of 4.0".
 */
    function parseKpiTargetMetric(string $targetStr, int $defaultParticipants = 0): array
    {
        $t = trim($targetStr);
        if ($t === '') {
            return ['type' => 'unknown', 'target_val' => null, 'calc_target' => null, 'scale' => null, 'raw' => ''];
        }

        // Percentage (e.g., "90%", "85% Satisfaction")
        if (preg_match('/(\d+(?:\.\d+)?)\s*%/i', $t, $m)) {
            $pct = (float)$m[1];
            $val = $defaultParticipants > 0 ? round(($pct / 100.0) * $defaultParticipants) : $pct;
            return ['type' => 'percentage', 'target_val' => $pct, 'calc_target' => $val, 'scale' => 100.0, 'raw' => $t];
        }

        // Ratio / scale (e.g., "4.0 / 5.0", "3.5 out of 4.0")
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:\/|\s*out\s*of)\s*(\d+(?:\.\d+)?)/i', $t, $m)) {
            $num = (float)$m[1];
            $scale = (float)$m[2];
            return ['type' => 'ratio', 'target_val' => $num, 'scale' => $scale, 'calc_target' => $num, 'raw' => $t];
        }

        // Rating pattern (e.g., "Rating: 4.5", "Rating 4")
        if (preg_match('/rating:?\s*(\d+(?:\.\d+)?)/i', $t, $m)) {
            $num = (float)$m[1];
            $scale = ($num <= 4.0) ? 4.0 : 5.0;
            return ['type' => 'rating', 'target_val' => $num, 'scale' => $scale, 'calc_target' => $num, 'raw' => $t];
        }

        // Plain numeric string with optional label (e.g., "50 Participants", "150 attendees", "85")
        if (preg_match('/(\d+(?:\.\d+)?)/', $t, $m)) {
            $num = (float)$m[1];
            return ['type' => 'numeric', 'target_val' => $num, 'scale' => null, 'calc_target' => $num, 'raw' => $t];
        }

        return ['type' => 'unknown', 'target_val' => null, 'calc_target' => null, 'scale' => null, 'raw' => $t];
    }
}

if (!function_exists('resolveUploadedFilePath')) {
    /**
     * Resolves a database-stored relative upload path (e.g. 'post-event/file.csv' or 'uploads/post-event/file.csv')
     * into an existing absolute filesystem path on disk, or null if not found.
 */
    function resolveUploadedFilePath(?string $storedPath): ?string
    {
        if (empty($storedPath) || preg_match('#^https?://#i', $storedPath)) {
            return null;
        }
        $cleanRel = ltrim(str_replace('\\', '/', trim($storedPath)), '/');
        if (str_starts_with($cleanRel, 'uploads/')) {
            $cleanRel = substr($cleanRel, 8);
        }

        $candidates = [];
        if (defined('UPLOAD_PATH')) {
            $candidates[] = rtrim(str_replace('\\', '/', UPLOAD_PATH), '/') . '/' . $cleanRel;
            $candidates[] = rtrim(str_replace('\\', '/', UPLOAD_PATH), '/') . '/post-event/' . basename($cleanRel);
        }
        $projectRoot = str_replace('\\', '/', dirname(__DIR__));
        $candidates[] = $projectRoot . '/uploads/' . $cleanRel;
        $candidates[] = $projectRoot . '/' . $cleanRel;

        foreach ($candidates as $cand) {
            if (is_file($cand) && is_readable($cand)) {
                return $cand;
            }
        }
        return null;
    }
}

if (!function_exists('resolveUploadedFileUrl')) {
    /**
     * Resolves a database-stored relative upload path (e.g. 'post-event/file.pdf' or 'uploads/post-event/file.pdf')
     * into a valid browser-accessible URL under BASE_URL/uploads/.
 */
    function resolveUploadedFileUrl(?string $storedPath): string
    {
        if (empty($storedPath)) {
            return '';
        }
        $trimmed = trim($storedPath);
        if (preg_match('#^https?://#i', $trimmed)) {
            return $trimmed;
        }

        $cleanRel = ltrim(str_replace('\\', '/', $trimmed), '/');
        $cleanRelWithUploads = str_starts_with($cleanRel, 'uploads/') ? $cleanRel : ('uploads/' . $cleanRel);
        $cleanRelWithout = str_starts_with($cleanRel, 'uploads/') ? substr($cleanRel, 8) : $cleanRel;
        $base = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';

        try {
            $db = function_exists('getDB') ? getDB() : ($GLOBALS['testDb'] ?? null);
            if ($db) {
                // 1. Check if this file is recorded in documents table
                $dStmt = $db->prepare("SELECT id FROM documents WHERE file_path = ? OR file_path = ? OR file_path LIKE ? ORDER BY id DESC LIMIT 1");
                $dStmt->execute([$cleanRelWithUploads, $cleanRelWithout, '%' . basename($cleanRelWithout)]);
                $docId = (int)$dStmt->fetchColumn();
                if ($docId > 0) {
                    return $base . '/api/document-download.php?id=' . $docId;
                }

                // 2. Check if this file is an assessment report in post_event
                $peStmt = $db->prepare("SELECT activity_id FROM post_event WHERE assessment_report_path = ? OR assessment_report_path = ? OR assessment_report_path LIKE ? LIMIT 1");
                $peStmt->execute([$cleanRelWithUploads, $cleanRelWithout, '%' . basename($cleanRelWithout)]);
                $peActId = (int)$peStmt->fetchColumn();
                if ($peActId > 0) {
                    return $base . '/api/document-download.php?activity_id=' . $peActId . '&type=assessment';
                }

                // 3. Check if this file is a survey CSV in post_event
                $csvStmt = $db->prepare("SELECT activity_id FROM post_event WHERE survey_csv_path = ? OR survey_csv_path = ? OR survey_csv_path LIKE ? LIMIT 1");
                $csvStmt->execute([$cleanRelWithUploads, $cleanRelWithout, '%' . basename($cleanRelWithout)]);
                $csvActId = (int)$csvStmt->fetchColumn();
                if ($csvActId > 0) {
                    return $base . '/api/document-download.php?activity_id=' . $csvActId . '&type=survey_csv';
                }
            }
        } catch (\Throwable $e) {}

        return $base . '/' . $cleanRelWithUploads;
    }
}

if (!function_exists('getFriendlyDocumentFilename')) {
    /**
     * Returns the user-friendly original filename from the documents table if recorded,
     * falling back to basename($storedPath).
 */
    function getFriendlyDocumentFilename(PDO $db, int $activityId, ?string $storedPath): string
    {
        if (empty($storedPath)) {
            return '';
        }
        try {
            $cleanRel = ltrim(str_replace('\\', '/', trim($storedPath)), '/');
            $withoutUploads = str_starts_with($cleanRel, 'uploads/') ? substr($cleanRel, 8) : $cleanRel;
            $stmt = $db->prepare("SELECT file_name FROM documents WHERE activity_id = ? AND (file_path = ? OR file_path = ? OR file_path LIKE ?) ORDER BY id DESC LIMIT 1");
            $stmt->execute([$activityId, $cleanRel, $withoutUploads, '%' . basename($cleanRel)]);
            $name = $stmt->fetchColumn();
            if (!empty($name)) {
                $cleanName = preg_replace('/^(Assessment Report - |Survey Results - )/i', '', trim((string)$name));
                if ($cleanName !== '') {
                    return $cleanName;
                }
            }
        } catch (\Throwable $e) {
            // Ignore lookup errors and fallback to basename
        }
        return basename($storedPath);
    }
}

if (!function_exists('parseEvaluationCsvFile')) {
    /**
     * Parses an evaluation responses CSV file (Google Forms, MS Forms, or standard template)
     * and returns structured respondent counts, average rating, satisfaction score, criteria averages,
     * and individual respondent entries (ratings + open-ended comments).
 */
    function parseEvaluationCsvFile(string $filePath): array
    {
        $resolvedPath = is_file($filePath) ? $filePath : (resolveUploadedFilePath($filePath) ?? $filePath);
        if (!file_exists($resolvedPath) || !is_readable($resolvedPath)) {
            return [
                'respondent_count'    => 0,
                'average_rating'      => null,
                'satisfaction_score'  => null,
                'criteria_averages'   => [],
                'total_ratings_count' => 0,
                'individual_entries'  => []
            ];
        }

        $handle = @fopen($resolvedPath, 'r');
        if (!$handle) {
            return [
                'respondent_count'    => 0,
                'average_rating'      => null,
                'satisfaction_score'  => null,
                'criteria_averages'   => [],
                'total_ratings_count' => 0,
                'individual_entries'  => []
            ];
        }

        // Strip UTF-8 BOM
        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        // Detect delimiter
        $firstLine = fgets($handle);
        rewind($handle);
        if ($bom === "\xEF\xBB\xBF") {
            fread($handle, 3);
        }

        $delimiter = ',';
        if ($firstLine !== false) {
            $commaCount = substr_count($firstLine, ',');
            $semiCount  = substr_count($firstLine, ';');
            $tabCount   = substr_count($firstLine, "\t");
            if ($semiCount > $commaCount && $semiCount > $tabCount) {
                $delimiter = ';';
            } elseif ($tabCount > $commaCount && $tabCount > $semiCount) {
                $delimiter = "\t";
            }
        }

        $rawHeaders = fgetcsv($handle, 0, $delimiter, '"', '');
        if (!$rawHeaders || !is_array($rawHeaders)) {
            fclose($handle);
            return [
                'respondent_count'    => 0,
                'average_rating'      => null,
                'satisfaction_score'  => null,
                'criteria_averages'   => [],
                'total_ratings_count' => 0,
                'individual_entries'  => []
            ];
        }

        $headers = array_map(function ($h) {
            return trim(str_replace(["\r", "\n"], ' ', (string)$h));
        }, $rawHeaders);

        $normalizedHeaders = array_map('strtolower', $headers);
        $metadataKeywords = [
            'timestamp', 'time stamp', 'start time', 'completion time', 'submission time',
            'id', 'response id', 'email', 'email address', 'name', 'full name',
            'username', 'score', 'total score', 'last modified time',
            'section', 'course', 'program', 'department', 'year', 'year level',
            'student id', 'student no', 'student number', 'strand', 'grade'
        ];

        $hasCriteriaCol = in_array('criteria', $normalizedHeaders, true) || in_array('question', $normalizedHeaders, true);
        $hasRatingCol   = in_array('rating', $normalizedHeaders, true) || in_array('score', $normalizedHeaders, true);
        $isLongFormat   = $hasCriteriaCol && $hasRatingCol;

        $respondents = 0;
        $allRatings = [];
        $criteriaMap = [];
        $individualEntries = [];

        if ($isLongFormat) {
            $critIdx = array_search('criteria', $normalizedHeaders) !== false ? array_search('criteria', $normalizedHeaders) : array_search('question', $normalizedHeaders);
            $rateIdx = array_search('rating', $normalizedHeaders) !== false ? array_search('rating', $normalizedHeaders) : array_search('score', $normalizedHeaders);
            $evalIdx = array_search('evaluator_name', $normalizedHeaders) !== false ? array_search('evaluator_name', $normalizedHeaders) : array_search('name', $normalizedHeaders);
            $commIdx = array_search('comments', $normalizedHeaders) !== false ? array_search('comments', $normalizedHeaders) : array_search('comment', $normalizedHeaders);

            $seenEvaluators = [];
            while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                if (empty(array_filter($row, fn($v) => trim((string)$v) !== ''))) continue;
                $crit = trim((string)($row[$critIdx] ?? ''));
                $rateRaw = trim((string)($row[$rateIdx] ?? ''));
                $commRaw = ($commIdx !== false) ? trim((string)($row[$commIdx] ?? '')) : '';
                $evalName = ($evalIdx !== false && !empty(trim((string)($row[$evalIdx] ?? '')))) ? trim((string)$row[$evalIdx]) : 'Participant_' . (++$respondents);
                if (!isset($seenEvaluators[$evalName])) {
                    $seenEvaluators[$evalName] = true;
                }

                if (is_numeric($rateRaw)) {
                    $r = (float)$rateRaw;
                    $allRatings[] = $r;
                    $criteriaMap[$crit][] = $r;
                    $individualEntries[] = [
                        'criteria'       => $crit ?: 'Evaluation Criterion',
                        'rating'         => min(4, max(1, (int)round($r))),
                        'comments'       => $commRaw !== '' ? $commRaw : null,
                        'evaluator_name' => mb_substr($evalName, 0, 150, 'UTF-8'),
                        'evaluated_at'   => date('Y-m-d H:i:s')
                    ];
                } elseif ($commRaw !== '') {
                    $individualEntries[] = [
                        'criteria'       => $crit ?: 'General Feedback',
                        'rating'         => null,
                        'comments'       => $commRaw,
                        'evaluator_name' => mb_substr($evalName, 0, 150, 'UTF-8'),
                        'evaluated_at'   => date('Y-m-d H:i:s')
                    ];
                }
            }
            $respondents = count($seenEvaluators);
        } else {
            // Wide matrix format (Google Forms / MS Forms)
            $questionIndices = [];
            $timestampIdx = null;
            $sectionIdx   = null;
            $nameIdx      = null;

            foreach ($headers as $idx => $h) {
                $hLow = strtolower($h);
                if ($timestampIdx === null && (str_contains($hLow, 'timestamp') || str_contains($hLow, 'time'))) {
                    $timestampIdx = $idx;
                }
                if ($sectionIdx === null && ($hLow === 'section' || str_contains($hLow, 'section') || $hLow === 'course' || $hLow === 'program')) {
                    $sectionIdx = $idx;
                }
                if ($nameIdx === null && ($hLow === 'name' || $hLow === 'full name' || $hLow === 'email' || $hLow === 'email address')) {
                    $nameIdx = $idx;
                }

                $isMeta = false;
                foreach ($metadataKeywords as $kw) {
                    if ($hLow === $kw || str_starts_with($hLow, $kw . ' ') || str_ends_with($hLow, ' ' . $kw)) {
                        $isMeta = true;
                        break;
                    }
                }
                if (!$isMeta && strlen($h) > 2) {
                    $questionIndices[$idx] = $h;
                }
            }

            while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                if (empty(array_filter($row, fn($v) => trim((string)$v) !== ''))) continue;
                $respondents++;

                $rawTs = ($timestampIdx !== null && isset($row[$timestampIdx])) ? trim((string)$row[$timestampIdx]) : '';
                $cleanTs = preg_replace('/\s+GMT[+-]\d+$/i', '', $rawTs);
                $parsedTime = $cleanTs ? @strtotime($cleanTs) : false;
                $evaluatedAt = $parsedTime ? date('Y-m-d H:i:s', $parsedTime) : date('Y-m-d H:i:s');

                $secVal  = ($sectionIdx !== null && isset($row[$sectionIdx])) ? trim((string)$row[$sectionIdx]) : '';
                $nameVal = ($nameIdx !== null && isset($row[$nameIdx])) ? trim((string)$row[$nameIdx]) : '';
                $evalBase = $nameVal !== '' ? $nameVal : 'Participant #' . $respondents;
                if ($secVal !== '') {
                    $evalBase .= ' (' . $secVal . ')';
                }
                $evaluatorName = mb_substr($evalBase . ' [CSV:' . $respondents . ']', 0, 150, 'UTF-8');

                foreach ($questionIndices as $idx => $qTitle) {
                    $val = trim((string)($row[$idx] ?? ''));
                    if ($val === '') continue;

                    $cName = mb_substr($qTitle, 0, 195, 'UTF-8');
                    if (is_numeric($val) && (float)$val >= 1.0 && (float)$val <= 5.0) {
                        $r = (float)$val;
                        $allRatings[] = $r;
                        $criteriaMap[$qTitle][] = $r;
                        $individualEntries[] = [
                            'criteria'       => $cName,
                            'rating'         => min(4, max(1, (int)round($r))),
                            'comments'       => null,
                            'evaluator_name' => $evaluatorName,
                            'evaluated_at'   => $evaluatedAt
                        ];
                    } elseif (preg_match('/^([1-5])(?:\s*[\/\-:]|\s+out\s+of|\.0$)/i', $val, $m)) {
                        $r = (float)$m[1];
                        $allRatings[] = $r;
                        $criteriaMap[$qTitle][] = $r;
                        $individualEntries[] = [
                            'criteria'       => $cName,
                            'rating'         => min(4, max(1, (int)round($r))),
                            'comments'       => null,
                            'evaluator_name' => $evaluatorName,
                            'evaluated_at'   => $evaluatedAt
                        ];
                    } else {
                        // Open-ended text response / qualitative comment
                        $individualEntries[] = [
                            'criteria'       => $cName,
                            'rating'         => null,
                            'comments'       => $val,
                            'evaluator_name' => $evaluatorName,
                            'evaluated_at'   => $evaluatedAt
                        ];
                    }
                }
            }
        }

        fclose($handle);

        $critAverages = [];
        foreach ($criteriaMap as $q => $vals) {
            $critAverages[] = [
                'criteria'       => $q,
                'avg_rating'     => !empty($vals) ? round(array_sum($vals) / count($vals), 2) : 0,
                'response_count' => count($vals)
            ];
        }

        $overallAvg = !empty($allRatings) ? round(array_sum($allRatings) / count($allRatings), 2) : null;
        $satScore = null;
        if ($overallAvg !== null) {
            $satScore = ($overallAvg <= 4.0)
                ? round(($overallAvg / 4.0) * 5.0, 1)
                : round((float)$overallAvg, 1);
        }

        return [
            'respondent_count'    => $respondents,
            'average_rating'      => $overallAvg,
            'satisfaction_score'  => $satScore,
            'criteria_averages'   => $critAverages,
            'total_ratings_count' => count($allRatings),
            'individual_entries'  => $individualEntries
        ];
    }
}

if (!function_exists('syncCsvEvaluationsToDatabase')) {
    /**
     * Synchronizes parsed CSV respondent ratings and open-ended comments into kpi_evaluations
     * for a given activity without creating duplicate rows.
 */
    function syncCsvEvaluationsToDatabase(PDO $db, int $activityId, array $parsedCsv): void
    {
        if ($activityId <= 0) {
            return;
        }
        try {
            if (!empty($parsedCsv['individual_entries'])) {
                // Remove old single-row 'Survey Summary (...)' placeholders if present
                $delSummary = $db->prepare("DELETE FROM kpi_evaluations WHERE activity_id = ? AND evaluator_name LIKE 'Survey Summary (%'");
                $delSummary->execute([$activityId]);

                $checkStmt = $db->prepare("SELECT id FROM kpi_evaluations WHERE activity_id = ? AND criteria = ? AND evaluator_name = ? LIMIT 1");
                $insStmt   = $db->prepare("INSERT INTO kpi_evaluations (activity_id, criteria, rating, comments, evaluator_name, evaluated_at) VALUES (?, ?, ?, ?, ?, ?)");

                foreach ($parsedCsv['individual_entries'] as $entry) {
                    $cName = mb_substr(trim((string)($entry['criteria'] ?? 'Evaluation Criterion')), 0, 195, 'UTF-8');
                    if ($cName === '') continue;
                    $evalName = mb_substr(trim((string)($entry['evaluator_name'] ?? 'Participant')), 0, 150, 'UTF-8');
                    $rating   = $entry['rating'] ?? null;
                    $comments = $entry['comments'] ?? null;
                    $evalAt   = $entry['evaluated_at'] ?? date('Y-m-d H:i:s');

                    $checkStmt->execute([$activityId, $cName, $evalName]);
                    if (!$checkStmt->fetchColumn()) {
                        $insStmt->execute([$activityId, $cName, $rating, $comments, $evalName, $evalAt]);
                    }
                }
            } elseif (!empty($parsedCsv['criteria_averages'])) {
                $chkCrit = $db->prepare("SELECT COUNT(*) FROM kpi_evaluations WHERE activity_id = ? AND rating IS NOT NULL");
                $chkCrit->execute([$activityId]);
                if ((int)$chkCrit->fetchColumn() === 0) {
                    $insCrit = $db->prepare("INSERT INTO kpi_evaluations (activity_id, criteria, rating, evaluator_name, evaluated_at) VALUES (?, ?, ?, ?, NOW())");
                    foreach ($parsedCsv['criteria_averages'] as $ca) {
                        $cName = mb_substr(trim((string)($ca['criteria'] ?? 'Evaluation Criterion')), 0, 190, 'UTF-8');
                        if ($cName === '') $cName = 'Evaluation Criterion';
                        $rVal  = min(4, max(1, (int)round((float)($ca['avg_rating'] ?? 4))));
                        $insCrit->execute([$activityId, $cName, $rVal, 'Survey Summary (' . (int)($ca['response_count'] ?? 0) . ' responses)']);
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log("syncCsvEvaluationsToDatabase error for activity {$activityId}: " . $e->getMessage());
        }
    }
}

if (!function_exists('reconcilePostEventMetrics')) {
    /**
     * Globally reconciles and self-heals post_event attendance and satisfaction scores
     * from uploaded survey CSV files or kpi_evaluations records.
 */
    function reconcilePostEventMetrics(PDO $db, ?int $activityId = null): void
    {
        try {
            if ($activityId !== null && $activityId > 0) {
                $stmt = $db->prepare("SELECT pe.*, a.title AS act_title, a.target_participants AS act_target FROM post_event pe JOIN activities a ON pe.activity_id = a.id WHERE pe.activity_id = ?");
                $stmt->execute([$activityId]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $stmt = $db->query("SELECT pe.*, a.title AS act_title, a.target_participants AS act_target FROM post_event pe JOIN activities a ON pe.activity_id = a.id WHERE pe.actual_attendance = 0 OR pe.actual_attendance IS NULL OR pe.satisfaction_score IS NULL OR pe.survey_csv_path IS NOT NULL");
                $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            }

            foreach ($rows as $pe) {
                $actId = (int)$pe['activity_id'];
                $surveyPath = $pe['survey_csv_path'] ?? null;
                $csvFullPath = resolveUploadedFilePath($surveyPath);

                // Fallback 1: Check documents table for a .csv attachment on this activity
                if (!$csvFullPath) {
                    $docStmt = $db->prepare("SELECT file_path FROM documents WHERE activity_id = ? AND (file_path LIKE '%.csv' OR file_name LIKE '%.csv') ORDER BY id DESC LIMIT 1");
                    $docStmt->execute([$actId]);
                    $docCsvPath = $docStmt->fetchColumn();
                    if ($docCsvPath) {
                        $resolvedDocCsv = resolveUploadedFilePath((string)$docCsvPath);
                        if ($resolvedDocCsv) {
                            $surveyPath = (string)$docCsvPath;
                            $csvFullPath = $resolvedDocCsv;
                        }
                    }
                }

                // Fallback 2: Check uploads/post-event/{activity_id}_*.csv on disk
                if (!$csvFullPath && defined('UPLOAD_PATH')) {
                    $pattern = rtrim(str_replace('\\', '/', UPLOAD_PATH), '/') . '/post-event/' . $actId . '_*.csv';
                    $matches = @glob($pattern);
                    if (!empty($matches)) {
                        usort($matches, fn($a, $b) => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));
                        $csvFullPath = $matches[0];
                        $surveyPath  = 'post-event/' . basename($csvFullPath);
                    }
                }

                // Fallback 3: Match bundled Tech Innovators survey CSV if activity is Tech Innovators and no CSV linked yet
                if (!$csvFullPath && stripos((string)($pe['act_title'] ?? ''), 'Tech Innovators') !== false) {
                    $bundledRel = 'post-event/tech_innovators_survey_responses.csv';
                    $bundledFull = resolveUploadedFilePath($bundledRel);
                    if ($bundledFull) {
                        $surveyPath  = $bundledRel;
                        $csvFullPath = $bundledFull;
                    }
                }

                $surveyRespondentCount = 0;
                $computedSatScore = null;

                if ($csvFullPath) {
                    $parsed = parseEvaluationCsvFile($csvFullPath);
                    $surveyRespondentCount = (int)($parsed['respondent_count'] ?? 0);
                    $computedSatScore      = $parsed['satisfaction_score'] ?? null;
                    if ($surveyRespondentCount > 0) {
                        syncCsvEvaluationsToDatabase($db, $actId, $parsed);
                    }
                }

                // Fallback to kpi_evaluations table if CSV not present or 0 respondents
                if ($surveyRespondentCount === 0) {
                    $kStmt = $db->prepare("
                        SELECT COUNT(DISTINCT CASE WHEN evaluator_name IS NOT NULL AND TRIM(evaluator_name) != '' AND evaluator_name NOT LIKE 'Survey Summary (%' THEN evaluator_name ELSE id END) AS resp_cnt,
                               AVG(rating) AS avg_rating
                        FROM kpi_evaluations
                        WHERE activity_id = ? AND rating IS NOT NULL
                    ");
                    $kStmt->execute([$actId]);
                    $kRow = $kStmt->fetch(PDO::FETCH_ASSOC);
                    if ($kRow && (int)$kRow['resp_cnt'] > 0) {
                        $surveyRespondentCount = (int)$kRow['resp_cnt'];
                        if ($computedSatScore === null && $kRow['avg_rating'] !== null) {
                            $avgR = (float)$kRow['avg_rating'];
                            $computedSatScore = ($avgR <= 4.0) ? round(($avgR / 4.0) * 5.0, 1) : round($avgR, 1);
                        }
                    }
                }

                $attMethod = $pe['attendance_method'] ?? 'paper_list';
                $manualAtt = isset($pe['manual_attendance']) && $pe['manual_attendance'] !== null ? (int)$pe['manual_attendance'] : null;
                $currentActual = (int)($pe['actual_attendance'] ?? 0);
                $newActual = $currentActual;

                if ($attMethod === 'survey_only') {
                    if ($surveyRespondentCount > 0) {
                        $newActual = $surveyRespondentCount;
                    } elseif ($manualAtt !== null && $manualAtt > 0) {
                        $newActual = $manualAtt;
                    }
                } elseif ($attMethod === 'both') {
                    $newActual = max($manualAtt ?? 0, $surveyRespondentCount, $currentActual);
                } else {
                    if ($currentActual === 0 && $surveyRespondentCount > 0 && ($manualAtt === null || $manualAtt === 0)) {
                        $newActual = $surveyRespondentCount;
                    }
                }

                $newSat = $computedSatScore ?? ($pe['satisfaction_score'] ?? null);
                $newTarget = ((int)($pe['target_attendance'] ?? 0) > 0) ? (int)$pe['target_attendance'] : (int)($pe['act_target'] ?? 0);

                $needsUpdate = (
                    $newActual !== $currentActual ||
                    ($newSat !== null && (float)$newSat !== (float)($pe['satisfaction_score'] ?? -1)) ||
                    ($surveyPath && $surveyPath !== ($pe['survey_csv_path'] ?? null)) ||
                    ($newTarget > 0 && (int)($pe['target_attendance'] ?? 0) === 0)
                );

                if ($needsUpdate) {
                    $upd = $db->prepare("
                        UPDATE post_event
                        SET actual_attendance = ?,
                            target_attendance = ?,
                            satisfaction_score = ?,
                            survey_csv_path = COALESCE(?, survey_csv_path)
                        WHERE id = ?
                    ");
                    $upd->execute([$newActual, $newTarget, $newSat, $surveyPath, $pe['id']]);
                }
            }
        } catch (\Throwable $e) {
            error_log("reconcilePostEventMetrics error: " . $e->getMessage());
        }
    }
}

/**
 * Determines whether an activity has a valid floor plan with actual content
 * (an uploaded image/PDF file, drawn canvas shapes, or floor plan notes if required).
 * If the user skipped the floor plan during submission and provided no file or canvas drawings,
 * this function returns false.
 *
 * @param array|null $floorplan Database row from `floor_plans` or null
 * @param array|null $activity Database row from `activities` or null
 * @return bool
 */
function hasValidFloorPlanContent(?array $floorplan, ?array $activity = null): bool
{
    if (empty($floorplan)) {
        return false;
    }

    // 1. If an actual floor plan file was uploaded
    if (!empty($floorplan['file_path'])) {
        return true;
    }

    // 2. If canvas layout was drawn with shapes or rooms
    if (!empty($floorplan['canvas_json'])) {
        $cj = is_array($floorplan['canvas_json'])
            ? $floorplan['canvas_json']
            : json_decode($floorplan['canvas_json'], true);

        if (is_array($cj)) {
            // Check top-level shapes
            if (!empty($cj['shapes']) && is_array($cj['shapes']) && count($cj['shapes']) > 0) {
                return true;
            }
            // Check multi-floor shapes
            if (!empty($cj['floors']) && is_array($cj['floors'])) {
                foreach ($cj['floors'] as $fl) {
                    if (is_array($fl) && !empty($fl['shapes']) && is_array($fl['shapes']) && count($fl['shapes']) > 0) {
                        return true;
                    }
                }
            }
        }
    }

    // 3. If floor plan was required and non-empty notes were provided
    $floorPlanRequired = true;
    if ($activity !== null && isset($activity['floor_plan_required'])) {
        $floorPlanRequired = (int)$activity['floor_plan_required'] === 1;
    }
    if ($floorPlanRequired && !empty(trim($floorplan['notes'] ?? ''))) {
        return true;
    }

    return false;
}

/**
 * Formats a time string into standard 12-hour AM/PM format (e.g. "8:00 AM", "1:30 PM").
 * Accepts standard MySQL time (HH:MM:SS, HH:MM) or datetime strings.
 * Preserves empty / placeholder strings ("—", "N/A", "TBD", "TBA").
 */
function formatStandardTime(?string $timeStr): string {
    $clean = trim((string)($timeStr ?? ''));
    if ($clean === '' || $clean === '—' || $clean === '–' || $clean === 'N/A' || $clean === 'TBD' || $clean === 'TBA') {
        return '—';
    }
    $ts = strtotime($clean);
    return ($ts !== false) ? date('g:i A', $ts) : $clean;
}

/**
 * Formats a start and optional end time into standard 12-hour range (e.g. "1:00 PM – 5:00 PM").
 */
function formatStandardTimeRange(?string $startTime, ?string $endTime = null, string $separator = ' – '): string {
    $st = formatStandardTime($startTime);
    $et = formatStandardTime($endTime);
    if ($st !== '—' && $et !== '—') {
        return "{$st}{$separator}{$et}";
    }
    if ($st !== '—') {
        return $st;
    }
    if ($et !== '—') {
        return $et;
    }
    return '—';
}

/**
 * Formats a program time slot string which may be a single time ("13:00") or a range ("13:00 - 15:00").
 */
function formatStandardTimeSlot(?string $timeSlot): string {
    $clean = trim((string)($timeSlot ?? ''));
    if ($clean === '' || $clean === '—' || $clean === '–' || $clean === 'N/A' || $clean === 'TBD' || $clean === 'TBA') {
        return '—';
    }
    // Check if it's a range separated by dash or 'to'
    if (preg_match('/^(.*?)\s*(\-|–|\bto\b)\s*(.*)$/i', $clean, $m)) {
        $st = formatStandardTime($m[1]);
        $et = formatStandardTime($m[3]);
        if ($st !== '—' && $et !== '—') {
            return "{$st} – {$et}";
        }
        if ($st !== '—') return $st;
        if ($et !== '—') return $et;
    }
    return formatStandardTime($clean);
}

/**
 * Converts any time string (12-hour AM/PM or 24-hour) into MySQL TIME format (HH:MM:SS).
 * Returns null if empty or invalid.
 */
function to24HourTime(?string $timeStr): ?string {
    $minutes = parseTimeToMinutes($timeStr);
    if ($minutes === null) {
        return null;
    }
    $h = intdiv($minutes, 60);
    $m = $minutes % 60;
    return sprintf('%02d:%02d:00', $h, $m);
}

/**
 * Renders HTML <option> tags for a 12-hour AM/PM standard time dropdown.
 * The option value is formatted in HH:MM (for easy MySQL storage & time comparisons),
 * while the visible label is always standard 12-hour AM/PM (e.g. "1:00 PM", "12:00 PM").
 */
function renderStandardTimeOptions(?string $selectedValue = null, int $stepMinutes = 30, string $placeholder = '-- Select Time --'): string {
    $options = [];
    if ($placeholder !== '') {
        $options[] = '<option value="">' . htmlspecialchars($placeholder) . '</option>';
    }

    $selectedMinutes = parseTimeToMinutes($selectedValue);
    $selectedNormalized = ($selectedMinutes !== null) ? sprintf('%02d:%02d', intdiv($selectedMinutes, 60), $selectedMinutes % 60) : null;

    $hasCustomSelected = false;
    if ($selectedMinutes !== null && ($selectedMinutes % $stepMinutes) !== 0) {
        $hasCustomSelected = true;
    }

    $customInserted = false;
    for ($m = 0; $m < 1440; $m += $stepMinutes) {
        if ($hasCustomSelected && !$customInserted && $selectedMinutes < $m) {
            $hCustom = intdiv($selectedMinutes, 60);
            $minCustom = $selectedMinutes % 60;
            $merCustom = ($hCustom >= 12) ? 'PM' : 'AM';
            $h12Custom = $hCustom % 12;
            if ($h12Custom === 0) $h12Custom = 12;
            $valCustom = sprintf('%02d:%02d', $hCustom, $minCustom);
            $lblCustom = sprintf('%d:%02d %s', $h12Custom, $minCustom, $merCustom);
            $options[] = '<option value="' . $valCustom . '" selected>' . $lblCustom . '</option>';
            $customInserted = true;
        }

        $h = intdiv($m, 60);
        $min = $m % 60;
        $meridiem = ($h >= 12) ? 'PM' : 'AM';
        $h12 = $h % 12;
        if ($h12 === 0) {
            $h12 = 12;
        }
        $val = sprintf('%02d:%02d', $h, $min);
        $label = sprintf('%d:%02d %s', $h12, $min, $meridiem);
        $isSelected = ($selectedNormalized !== null && $selectedNormalized === $val);
        $options[] = '<option value="' . $val . '"' . ($isSelected ? ' selected' : '') . '>' . $label . '</option>';
    }

    if ($hasCustomSelected && !$customInserted && $selectedMinutes !== null) {
        $hCustom = intdiv($selectedMinutes, 60);
        $minCustom = $selectedMinutes % 60;
        $merCustom = ($hCustom >= 12) ? 'PM' : 'AM';
        $h12Custom = $hCustom % 12;
        if ($h12Custom === 0) $h12Custom = 12;
        $valCustom = sprintf('%02d:%02d', $hCustom, $minCustom);
        $lblCustom = sprintf('%d:%02d %s', $h12Custom, $minCustom, $merCustom);
        $options[] = '<option value="' . $valCustom . '" selected>' . $lblCustom . '</option>';
    }

    return implode("\n", $options);
}

if (!function_exists('ensureSystemSettingsTable')) {
    function ensureSystemSettingsTable(PDO $db): void
    {
        static $checked = false;
        if ($checked) return;
        $checked = true;
        try {
            $db->exec("
                CREATE TABLE IF NOT EXISTS system_settings (
                    setting_key VARCHAR(100) PRIMARY KEY,
                    setting_value TEXT NOT NULL,
                    updated_by INT NULL,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        } catch (\Throwable $e) {
            error_log('ensureSystemSettingsTable error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('getWorkflowSettings')) {
    /**
     * Returns System Administrator workflow configuration:
     * - approver_count: 'default' | '1' | '2'
     * - final_approver_bypass_role: 'superadmin_only' | 'superadmin_and_admin2'
 */
    function getWorkflowSettings(PDO $db): array
    {
        $defaults = [
            'approver_count'             => 'default',
            'final_approver_bypass_role' => 'superadmin_only',
        ];
        ensureSystemSettingsTable($db);
        try {
            $stmt = $db->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('approver_count', 'final_approver_bypass_role')");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $k = $row['setting_key'] ?? '';
                $v = $row['setting_value'] ?? '';
                if ($k === 'approver_count' && in_array($v, ['default', '1', '2'], true)) {
                    $defaults[$k] = $v;
                } elseif ($k === 'final_approver_bypass_role' && in_array($v, ['superadmin_only', 'superadmin_and_admin2'], true)) {
                    $defaults[$k] = $v;
                }
            }
        } catch (\Throwable $e) {
            error_log('getWorkflowSettings error: ' . $e->getMessage());
        }
        return $defaults;
    }
}

if (!function_exists('saveWorkflowSettings')) {
    function saveWorkflowSettings(PDO $db, string $approverCount, string $bypassRole, int $userId): void
    {
        ensureSystemSettingsTable($db);
        $approverCount = in_array($approverCount, ['default', '1', '2'], true) ? $approverCount : 'default';
        $bypassRole    = in_array($bypassRole, ['superadmin_only', 'superadmin_and_admin2'], true) ? $bypassRole : 'superadmin_only';
        $stmt = $db->prepare("
            INSERT INTO system_settings (setting_key, setting_value)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        $stmt->execute(['approver_count', $approverCount]);
        $stmt->execute(['final_approver_bypass_role', $bypassRole]);
    }
}

if (!function_exists('getSystemConfigValue')) {
    function getSystemConfigValue(PDO $db, string $key, $default = null)
    {
        ensureSystemSettingsTable($db);
        try {
            $stmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1");
            $stmt->execute([$key]);
            $raw = $stmt->fetchColumn();
            if ($raw === false || $raw === null || $raw === '') {
                return $default;
            }
            if (is_array($default)) {
                $decoded = json_decode((string)$raw, true);
                return is_array($decoded) ? $decoded : $default;
            }
            return (string)$raw;
        } catch (\Throwable $e) {
            error_log("getSystemConfigValue({$key}) error: " . $e->getMessage());
            return $default;
        }
    }
}

if (!function_exists('saveSystemConfigValue')) {
    function saveSystemConfigValue(PDO $db, string $key, $value): void
    {
        ensureSystemSettingsTable($db);
        $stored = is_array($value) ? json_encode(array_values($value), JSON_UNESCAPED_UNICODE) : (string)$value;
        if (is_array($value) && array_keys($value) !== range(0, count($value) - 1)) {
            $stored = json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        $stmt = $db->prepare("
            INSERT INTO system_settings (setting_key, setting_value)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        $stmt->execute([$key, $stored]);
    }
}

if (!function_exists('getDynamicDepartments')) {
    function getDynamicDepartments(PDO $db): array
    {
        $default = ['IT Department', 'THM Department', 'G.E. Department'];
        $items = getSystemConfigValue($db, 'departments_list', $default);
        $clean = array_values(array_filter(array_map('trim', (array)$items), static fn($v) => $v !== ''));
        return $clean ?: $default;
    }
}

if (!function_exists('getDynamicManpowerRoles')) {
    function getDynamicManpowerRoles(PDO $db): array
    {
        $default = [
            'Medic', 'Customer Service', 'Usher', 'Marshall', 'Emcee',
            'Floor Director', 'Sound & AVP Support', 'Tabulators',
            'Photographers', 'Videographers', 'Expected Guest(s)',
            "Students' Audience", 'Adviser(s) / Teacher(s) / Staff(s)',
            'VIP', 'Sponsor(s)'
        ];
        $items = getSystemConfigValue($db, 'manpower_roles', $default);
        $clean = array_values(array_filter(array_map('trim', (array)$items), static fn($v) => $v !== ''));
        return $clean ?: $default;
    }
}

if (!function_exists('getDynamicVenues')) {
    function getDynamicVenues(PDO $db): array
    {
        $default = [
            'STI AVR',
            'STI Auditorium',
            'STI Gymnasium',
            'STI Multi-Purpose Hall',
            'Computer Laboratory',
            'Classroom'
        ];
        $items = getSystemConfigValue($db, 'campus_venues', $default);
        $clean = array_values(array_filter(array_map('trim', (array)$items), static fn($v) => $v !== ''));
        return $clean ?: $default;
    }
}

if (!function_exists('getDynamicStudentOrganizations')) {
    /**
     * Fetches active recognized student organizations configured in Superadmin Lookup Tables.
     */
    function getDynamicStudentOrganizations(PDO $db): array
    {
        try {
            $stmt = $db->query("
                SELECT id, org_code, org_name, department, adviser_name
                FROM authorized_organizations
                WHERE COALESCE(status, 'active') = 'active'
                ORDER BY org_code ASC, org_name ASC
            ");
            return $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        } catch (\Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('getSyntheticActivityExclusionSql')) {
    /**
     * Returns a SQL predicate excluding QA/synthetic test records from compliance and KPI reports.
     */
    function getSyntheticActivityExclusionSql(string $alias = 'a'): string
    {
        $p = $alias !== '' ? rtrim($alias, '.') . '.' : '';
        return " AND {$p}title NOT LIKE 'QA-AO-%' AND {$p}title NOT LIKE '%Functional Test - DO NOT IMPLEMENT%' AND {$p}title NOT LIKE '%DROP TABLE activities%'";
    }
}

if (!function_exists('countDistinctEvaluationRespondents')) {
    /**
     * Counts distinct evaluation respondents (submissions) rather than raw per-question answer rows.
     */
    function countDistinctEvaluationRespondents(array $responsesList): int
    {
        if (empty($responsesList)) {
            return 0;
        }
        $seen = [];
        $anonymousCount = 0;
        foreach ($responsesList as $idx => $row) {
            $rawName = trim((string)($row['evaluator_name'] ?? ''));
            if ($rawName === '') {
                $anonymousCount++;
            } else {
                $seen[strtolower($rawName)] = true;
            }
        }
        $distinctNamed = count($seen);
        // When anonymous rows exist alongside named respondents or alone, count distinct named plus 1 per anonymous submission fallback if no names
        return $distinctNamed > 0 ? ($distinctNamed + $anonymousCount) : $anonymousCount;
    }
}

if (!function_exists('getDynamicSignatories')) {
    function getDynamicSignatories(PDO $db): array
    {
        $default = [
            'dean_name'         => 'Dr. Frederic D. Yulo',
            'dean_short'        => 'Dean Yulo',
            'dean_title'        => 'Academic Dean',
            'events_head_title' => 'Events Committee Head',
            'org_head_title'    => 'Student Organization Head',
        ];
        $val = getSystemConfigValue($db, 'signatories_config', $default);
        return array_merge($default, array_filter((array)$val, static fn($v) => is_string($v) && trim($v) !== ''));
    }
}

if (!function_exists('getDynamicSemesterConfig')) {
    function getDynamicSemesterConfig(PDO $db): array
    {
        $default = [
            'sem1_label'  => '1st Semester',
            'sem1_months' => 'Aug–Dec',
            'sem2_label'  => '2nd Semester',
            'sem2_months' => 'Jan–June',
        ];
        $val = getSystemConfigValue($db, 'semester_config', $default);
        return array_merge($default, array_filter((array)$val, static fn($v) => is_string($v) && trim($v) !== ''));
    }
}

if (!function_exists('renderTaskPaginationBar')) {
    /**
     * Renders a responsive pagination bar with summary ("Showing X-Y of Z tasks")
     * while preserving all active search and filter GET parameters.
 */
    function renderTaskPaginationBar(int $totalItems, int $currentPage, int $perPage, array $queryParams, string $pageParam = 'page'): string
    {
        if ($totalItems <= 0) {
            return '';
        }
        $totalPages = max(1, (int)ceil($totalItems / $perPage));
        $currentPage = max(1, min($currentPage, $totalPages));
        $startItem = (($currentPage - 1) * $perPage) + 1;
        $endItem = min($totalItems, $currentPage * $perPage);

        $buildUrl = static function (int $p) use ($queryParams, $pageParam): string {
            $params = $queryParams;
            $params[$pageParam] = $p;
            return '?' . http_build_query($params);
        };

        ob_start();
        ?>
        <div class="task-pagination-bar">
          <div class="task-pagination-summary">
            Showing <strong><?= $startItem ?>–<?= $endItem ?></strong> of <strong><?= $totalItems ?></strong> tasks
          </div>
          <?php if ($totalPages > 1): ?>
            <div class="task-pagination-controls" role="navigation" aria-label="Task pagination">
              <?php if ($currentPage > 1): ?>
                <a class="task-page-btn" href="<?= htmlspecialchars($buildUrl($currentPage - 1)) ?>">&larr; Prev</a>
              <?php else: ?>
                <span class="task-page-btn disabled" aria-disabled="true">&larr; Prev</span>
              <?php endif; ?>

              <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                <?php if ($p === 1 || $p === $totalPages || abs($p - $currentPage) <= 2): ?>
                  <?php if ($p === $currentPage): ?>
                    <span class="task-page-btn active" aria-current="page"><?= $p ?></span>
                  <?php else: ?>
                    <a class="task-page-btn" href="<?= htmlspecialchars($buildUrl($p)) ?>"><?= $p ?></a>
                  <?php endif; ?>
                <?php elseif (abs($p - $currentPage) === 3): ?>
                  <span class="task-page-ellipsis">&hellip;</span>
                <?php endif; ?>
              <?php endfor; ?>

              <?php if ($currentPage < $totalPages): ?>
                <a class="task-page-btn" href="<?= htmlspecialchars($buildUrl($currentPage + 1)) ?>">Next &rarr;</a>
              <?php else: ?>
                <span class="task-page-btn disabled" aria-disabled="true">Next &rarr;</span>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
        <?php
        return (string)ob_get_clean();
    }
}




if (!function_exists('ensureDynamicTableRowUidColumns')) {
    /**
     * Ensure row_uid, created_at, and updated_at columns exist on all collaborative dynamic tables.
     * Must be called before starting any database transaction.
     */
    function ensureDynamicTableRowUidColumns(PDO $db): void {
        static $ensured = false;
        if ($ensured) {
            return;
        }
        $ensured = true;
        $tables = [
            'activity_participants',
            'materials',
            'program_sequence',
            'schedules',
            'manpower',
            'faculty_tasks',
            'kpi_evaluations',
        ];
        foreach ($tables as $tbl) {
            try {
                $cols = $db->query("SHOW COLUMNS FROM `{$tbl}`")->fetchAll(PDO::FETCH_COLUMN) ?: [];
                if (!in_array('row_uid', $cols, true)) {
                    $db->exec("ALTER TABLE `{$tbl}` ADD COLUMN row_uid VARCHAR(64) NULL DEFAULT NULL");
                }
                if (!in_array('created_at', $cols, true)) {
                    $db->exec("ALTER TABLE `{$tbl}` ADD COLUMN created_at DATETIME NULL DEFAULT NULL");
                }
                if (!in_array('updated_at', $cols, true)) {
                    $db->exec("ALTER TABLE `{$tbl}` ADD COLUMN updated_at DATETIME NULL DEFAULT NULL");
                }
                $prefix = match ($tbl) {
                    'activity_participants' => 'ap_',
                    'materials'             => 'mat_',
                    'program_sequence'      => 'prog_',
                    'schedules'             => 'sched_',
                    'manpower'              => 'mp_',
                    'faculty_tasks'         => 'ft_',
                    'kpi_evaluations'       => 'kpi_',
                    default                 => 'row_',
                };
                $db->exec("UPDATE `{$tbl}` SET row_uid = CONCAT('{$prefix}', id) WHERE row_uid IS NULL OR row_uid = ''");
            } catch (Throwable $e) {
                // Ignore permission/alter errors gracefully
            }
        }
    }
}

if (!function_exists('normalizeCollabRowUid')) {
    function normalizeCollabRowUid(?string $rawUid, string $prefix = 'row_', int $fallbackIdx = 0): string {
        $clean = preg_replace('/[^a-zA-Z0-9_:-]/', '', trim((string)$rawUid));
        if ($clean === '') {
            return $prefix . $fallbackIdx . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
        }
        return substr($clean, 0, 64);
    }
}

if (!function_exists('reconcileDynamicTableRowsByUid')) {
    /**
     * Upsert submitted rows by row_uid into a child table while preserving concurrent rows added by
     * other collaborators after $lastKnownTs (unless explicitly present in $explicitDeletedUids).
     *
     * @param array<int, array<string, mixed>> $submittedRows Each row must contain 'uid' + column => value pairs
     * @param array<int, string> $insertCols Allowed DB column names (excluding activity_id, row_uid, created_at, updated_at)
     * @param array<string, true> $explicitDeletedUids Map of UIDs explicitly removed by the current user
     */
    function reconcileDynamicTableRowsByUid(
        PDO $db,
        int $activityId,
        string $table,
        string $uidPrefix,
        array $submittedRows,
        array $insertCols,
        array $explicitDeletedUids = [],
        int $lastKnownTs = 0,
        array $liveMetaByUid = [],
        int $currentUserId = 0,
        bool $deleteMissingLegacy = true
    ): void {
        if ($activityId <= 0 || empty($insertCols)) {
            return;
        }
        $now = date('Y-m-d H:i:s');

        $existStmt = $db->prepare("SELECT * FROM `{$table}` WHERE activity_id = ? ORDER BY id ASC");
        $existStmt->execute([$activityId]);
        $existingByUid = [];
        foreach ($existStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $er) {
            $eUid = trim((string)($er['row_uid'] ?? ''));
            if ($eUid === '') {
                $eUid = $uidPrefix . (int)$er['id'];
            }
            $existingByUid[$eUid] = $er;
        }

        // Delete explicitly removed UIDs first
        $delStmt = $db->prepare("DELETE FROM `{$table}` WHERE id = ? AND activity_id = ?");
        foreach (array_keys($explicitDeletedUids) as $delUid) {
            if (isset($existingByUid[$delUid])) {
                $delStmt->execute([(int)$existingByUid[$delUid]['id'], $activityId]);
                unset($existingByUid[$delUid]);
            }
        }

        // Prepare UPDATE and INSERT statements
        $setClause = implode(', ', array_map(static fn($c) => "`{$c}` = ?", $insertCols)) . ", `row_uid` = ?, `updated_at` = ?";
        $updStmt = $db->prepare("UPDATE `{$table}` SET {$setClause} WHERE id = ? AND activity_id = ?");

        $allCols = array_merge(['activity_id', 'row_uid'], $insertCols, ['created_at', 'updated_at']);
        $colList = implode(', ', array_map(static fn($c) => "`{$c}`", $allCols));
        $placeholders = implode(', ', array_fill(0, count($allCols), '?'));
        $insStmt = $db->prepare("INSERT INTO `{$table}` ({$colList}) VALUES ({$placeholders})");

        $submittedUidSet = [];
        foreach ($submittedRows as $idx => $row) {
            $rUid = normalizeCollabRowUid($row['uid'] ?? '', $uidPrefix, $idx);
            $submittedUidSet[$rUid] = true;

            $colVals = [];
            foreach ($insertCols as $c) {
                $colVals[] = $row[$c] ?? null;
            }

            if (isset($existingByUid[$rUid])) {
                $dbRow = $existingByUid[$rUid];
                $changed = ((string)($dbRow['row_uid'] ?? '') !== $rUid);
                if (!$changed) {
                    foreach ($insertCols as $cIdx => $c) {
                        if ((string)($dbRow[$c] ?? '') !== (string)($colVals[$cIdx] ?? '')) {
                            $changed = true;
                            break;
                        }
                    }
                }
                if ($changed) {
                    $updStmt->execute(array_merge($colVals, [$rUid, $now, (int)$dbRow['id'], $activityId]));
                }
            } else {
                $insStmt->execute(array_merge([$activityId, $rUid], $colVals, [$now, $now]));
            }
        }

        if ($deleteMissingLegacy) {
            foreach ($existingByUid as $oldUid => $oldRow) {
                if (isset($submittedUidSet[$oldUid])) {
                    continue;
                }
                $rowTs = !empty($oldRow['updated_at'])
                    ? strtotime((string)$oldRow['updated_at'])
                    : (!empty($oldRow['created_at']) ? strtotime((string)$oldRow['created_at']) : 0);
                $addedByOtherLive = isset($liveMetaByUid[$oldUid]) && (int)($liveMetaByUid[$oldUid]['updated_by'] ?? 0) !== $currentUserId;
                $isConcurrent = ($lastKnownTs > 0 && $rowTs > $lastKnownTs) || $addedByOtherLive;
                if (!$isConcurrent) {
                    $delStmt->execute([(int)$oldRow['id'], $activityId]);
                }
            }
        }
    }
}

if (!function_exists('threeWayTextMerge')) {
    /**
     * Merge concurrent edits to a text field against a common baseline so simultaneous additions
     * from multiple collaborators are preserved instead of overwritten.
     */
    function threeWayTextMerge(string $base, string $server, string $mine): string {
        $norm = static function (string $s): string {
            return str_replace(["\r\n", "\r"], "\n", $s);
        };
        $baseN = $norm($base);
        $serverN = $norm($server);
        $mineN = $norm($mine);

        if ($serverN === $baseN) {
            return $mineN;
        }
        if ($mineN === $baseN || $mineN === $serverN) {
            return $serverN;
        }

        // Inline helper for two diverged variants of the same line/paragraph
        $mergePair = static function (string $b, string $s, string $m): string {
            $bT = trim($b);
            $sT = trim($s);
            $mT = trim($m);
            if ($sT === '') return $m;
            if ($mT === '') return $s;
            if ($sT === $mT || mb_strpos($sT, $mT) !== false) return $s;
            if (mb_strpos($mT, $sT) !== false) return $m;

            $hasNl = (strpos($b, "\n") !== false || strpos($s, "\n") !== false || strpos($m, "\n") !== false);
            $joinSep = $hasNl ? "\n" : ' ';

            if ($b !== '' && str_starts_with($s, $b) && str_starts_with($m, $b)) {
                $sTail = substr($s, strlen($b));
                $mTail = substr($m, strlen($b));
                $sClean = ltrim($sTail);
                $mClean = ltrim($mTail);
                if ($sClean === '') return $m;
                if ($mClean === '') return $s;
                if ($sClean === $mClean || mb_strpos($sClean, $mClean) !== false) return $s;
                if (mb_strpos($mClean, $sClean) !== false) return $m;

                $leadSep = '';
                if (preg_match('/^\s+/', $sTail, $mm)) {
                    $leadSep = $mm[0];
                } elseif (preg_match('/^\s+/', $mTail, $mm)) {
                    $leadSep = $mm[0];
                } elseif (!preg_match('/\s$/', $b)) {
                    $leadSep = $hasNl ? "\n" : ' ';
                }
                return $b . $leadSep . $sClean . $joinSep . $mClean;
            }

            if ($b !== '' && str_ends_with($s, $b) && str_ends_with($m, $b)) {
                $sHead = rtrim(substr($s, 0, strlen($s) - strlen($b)));
                $mHead = rtrim(substr($m, 0, strlen($m) - strlen($b)));
                return $sHead . $joinSep . $mHead . $joinSep . $b;
            }

            if ($bT === '') {
                return $s . $joinSep . $m;
            }

            // Common word/character prefix & suffix extraction when modified inline
            $bWords = preg_split('/(\s+)/u', $b, -1, PREG_SPLIT_DELIM_CAPTURE);
            $sWords = preg_split('/(\s+)/u', $s, -1, PREG_SPLIT_DELIM_CAPTURE);
            $mWords = preg_split('/(\s+)/u', $m, -1, PREG_SPLIT_DELIM_CAPTURE);
            if ($bWords !== false && $sWords !== false && $mWords !== false) {
                $p = 0;
                $minLen = min(count($sWords), count($mWords), count($bWords));
                while ($p < $minLen && $sWords[$p] === $bWords[$p] && $mWords[$p] === $bWords[$p]) {
                    $p++;
                }
                if ($p > 0) {
                    $prefix = implode('', array_slice($bWords, 0, $p));
                    $sRem = ltrim(implode('', array_slice($sWords, $p)));
                    $mRem = ltrim(implode('', array_slice($mWords, $p)));
                    if ($sRem !== '' && $mRem !== '') {
                        if ($sRem === $mRem || mb_strpos($sRem, $mRem) !== false) return $s;
                        if (mb_strpos($mRem, $sRem) !== false) return $m;
                        $sepAfterPrefix = ($prefix !== '' && !preg_match('/\s$/', $prefix)) ? $joinSep : '';
                        return $prefix . $sepAfterPrefix . $sRem . $joinSep . $mRem;
                    }
                }
            }

            return $s . $joinSep . $m;
        };

        // Fast prefix check before line-level LCS
        if ($baseN !== '' && str_starts_with($serverN, $baseN) && str_starts_with($mineN, $baseN)) {
            return $mergePair($baseN, $serverN, $mineN);
        }
        if ($baseN === '') {
            return $mergePair('', $serverN, $mineN);
        }

        $baseLines = explode("\n", $baseN);
        $serverLines = explode("\n", $serverN);
        $mineLines = explode("\n", $mineN);

        // If single-line base without newlines in any variant, merge directly
        if (count($baseLines) === 1 && count($serverLines) === 1 && count($mineLines) === 1) {
            return $mergePair($baseN, $serverN, $mineN);
        }

        // Map LCS matches between $baseLines and another line array
        $computeOps = static function (array $bArr, array $tArr): array {
            $n = count($bArr);
            $m = count($tArr);
            $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
            for ($i = $n - 1; $i >= 0; $i--) {
                for ($j = $m - 1; $j >= 0; $j--) {
                    if ($bArr[$i] === $tArr[$j]) {
                        $dp[$i][$j] = $dp[$i + 1][$j + 1] + 1;
                    } else {
                        $dp[$i][$j] = max($dp[$i + 1][$j], $dp[$i][$j + 1]);
                    }
                }
            }
            $matches = [];
            $i = 0;
            $j = 0;
            while ($i < $n && $j < $m) {
                if ($bArr[$i] === $tArr[$j]) {
                    $matches[$i] = $j;
                    $i++;
                    $j++;
                } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
                    $i++;
                } else {
                    $j++;
                }
            }
            // Build base-indexed chunks: insertions[k] before base idx k (0..$n), and status of base idx i (0..$n-1)
            $insertions = array_fill(0, $n + 1, []);
            $modified = array_fill(0, $n, null); // null = kept unchanged, [] = deleted, [lines...] = replaced
            $prevBi = -1;
            $prevTj = -1;
            foreach ($matches as $bi => $tj) {
                $bGapCount = $bi - ($prevBi + 1);
                $tGap = array_slice($tArr, $prevTj + 1, $tj - ($prevTj + 1));
                if ($bGapCount === 0) {
                    $insertions[$bi] = $tGap;
                } elseif ($bGapCount === 1 && count($tGap) >= 1) {
                    $modified[$prevBi + 1] = $tGap;
                } else {
                    for ($k = $prevBi + 1; $k < $bi; $k++) {
                        $modified[$k] = [];
                    }
                    $insertions[$prevBi + 1] = $tGap;
                }
                $prevBi = $bi;
                $prevTj = $tj;
            }
            $tailBCount = $n - ($prevBi + 1);
            $tailT = array_slice($tArr, $prevTj + 1);
            if ($tailBCount === 0) {
                $insertions[$n] = $tailT;
            } elseif ($tailBCount === 1 && count($tailT) >= 1) {
                $modified[$prevBi + 1] = $tailT;
            } else {
                for ($k = $prevBi + 1; $k < $n; $k++) {
                    $modified[$k] = [];
                }
                $insertions[$prevBi + 1] = $tailT;
            }
            return [$insertions, $modified];
        };

        [$sIns, $sMod] = $computeOps($baseLines, $serverLines);
        [$mIns, $mMod] = $computeOps($baseLines, $mineLines);

        $out = [];
        $pushLines = static function (array &$dest, array $lines): void {
            foreach ($lines as $ln) {
                $dest[] = $ln;
            }
        };

        $nBase = count($baseLines);
        for ($i = 0; $i <= $nBase; $i++) {
            $si = $sIns[$i] ?? [];
            $mi = $mIns[$i] ?? [];
            if (!empty($si) && !empty($mi)) {
                if ($si === $mi) {
                    $pushLines($out, $si);
                } else {
                    $pushLines($out, $si);
                    foreach ($mi as $mLine) {
                        if (!in_array($mLine, $si, true) || trim($mLine) === '') {
                            $out[] = $mLine;
                        }
                    }
                }
            } elseif (!empty($si)) {
                $pushLines($out, $si);
            } elseif (!empty($mi)) {
                $pushLines($out, $mi);
            }

            if ($i < $nBase) {
                $sm = $sMod[$i];
                $mm = $mMod[$i];
                if ($sm === null && $mm === null) {
                    $out[] = $baseLines[$i];
                } elseif ($sm !== null && $mm === null) {
                    $pushLines($out, $sm);
                } elseif ($sm === null && $mm !== null) {
                    $pushLines($out, $mm);
                } else {
                    // Both modified base line $i
                    if ($sm === $mm) {
                        $pushLines($out, $sm);
                    } elseif (empty($sm) && !empty($mm)) {
                        $pushLines($out, $mm);
                    } elseif (empty($mm) && !empty($sm)) {
                        $pushLines($out, $sm);
                    } elseif (!empty($sm) && !empty($mm)) {
                        $mergedChunk = $mergePair($baseLines[$i], implode("\n", $sm), implode("\n", $mm));
                        $pushLines($out, explode("\n", $mergedChunk));
                    }
                }
            }
        }

        return implode("\n", $out);
    }
}

if (!function_exists('renderProposalFloorPlanCard')) {
    /**
     * Renders the Floor Plan card consistently across activity/proposal detail views
     * (Included Floors badges, uploaded/exported image preview, PDF link, and Notes).
     */
    function renderProposalFloorPlanCard(array $activity, ?array $floorplan): string
    {
        if (!hasValidFloorPlanContent($floorplan, $activity)) {
            return '';
        }

        $floorsList = [];
        if (!empty($floorplan['canvas_json'])) {
            $parsedFp = json_decode((string)$floorplan['canvas_json'], true);
            if ($parsedFp && !empty($parsedFp['floors']) && is_array($parsedFp['floors'])) {
                foreach ($parsedFp['floors'] as $fKey => $fVal) {
                    $floorsList[] = $fVal['name'] ?? ucfirst((string)$fKey) . ' Floor';
                }
            }
        }
        if (empty($floorsList) && (!empty($floorplan['file_path']) || !empty($floorplan['canvas_json']))) {
            $floorsList = ['Ground Floor'];
        }

        $filePath = trim((string)($floorplan['file_path'] ?? ''));
        $fpUrl = '';
        $isImg = false;
        if ($filePath !== '') {
            $fpUrl = str_starts_with($filePath, 'http')
                ? $filePath
                : BASE_URL . '/api/document-download.php?activity_id=' . (int)$activity['id'] . '&type=floorplan&v=' . time();
            $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            $isImg = in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true);
        }

        ob_start();
        ?>
        <div class="card detail-section-card" id="floorPlanDetailCard">
          <div class="card-header">
            <h2><span>🗺️</span> Floor Plan</h2>
            <?php if (!empty($floorsList)): ?>
              <span class="badge badge-secondary"><?= count($floorsList) ?> floor<?= count($floorsList) > 1 ? 's' : '' ?></span>
            <?php endif; ?>
          </div>
          <div class="card-body">
            <?php if (!empty($floorsList)): ?>
              <div style="margin-bottom:14px; display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                <span style="font-size:0.8rem; font-weight:600; color:var(--text-muted);">Included Floors:</span>
                <?php foreach ($floorsList as $flName): ?>
                  <span class="badge badge-secondary" style="font-size:0.78rem; padding:4px 10px;">🏢 <?= htmlspecialchars($flName) ?></span>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            <?php if ($fpUrl !== ''): ?>
              <?php if ($isImg): ?>
                <div style="margin-bottom:14px; text-align:center; padding:16px; background:var(--bg-base); border-radius:10px; border:1px solid var(--border);">
                  <a href="<?= htmlspecialchars($fpUrl) ?>" target="_blank" style="display:inline-block;">
                    <img src="<?= htmlspecialchars($fpUrl) ?>" class="floorplan-preview-img" style="max-width:100%; max-height:480px; border-radius:8px; object-fit:contain;" alt="Floor Plan">
                  </a>
                </div>
              <?php elseif (strtolower($fpExt) === 'pdf'): ?>
                <div style="margin-bottom:14px; border-radius:10px; overflow:hidden; border:1px solid var(--border); background:#fff;">
                  <iframe src="<?= htmlspecialchars($fpUrl) ?>" style="width:100%; height:460px; border:none;" title="Floor Plan PDF Preview"></iframe>
                </div>
              <?php endif; ?>
              <a href="<?= htmlspecialchars($fpUrl) ?>" target="_blank" class="btn btn-outline btn-sm">📎 View Full Floor Plan</a>
            <?php endif; ?>
            <?php if (!empty($floorplan['notes'])): ?>
              <div style="margin-top:14px;">
                <div style="font-size:0.78rem; font-weight:700; text-transform:uppercase; color:var(--text-muted); margin-bottom:4px;">Floor Plan Notes</div>
                <div style="font-size:0.88rem; color:var(--text-main); line-height:1.5;"><?= nl2br(htmlspecialchars((string)$floorplan['notes'])) ?></div>
              </div>
            <?php endif; ?>
          </div>
        </div>
        <?php
        return (string)ob_get_clean();
    }
}


if (!function_exists('formatActivityDateRangeDisplay')) {
    /**
     * Formats an activity start and optional end date into a readable range.
     */
    function formatActivityDateRangeDisplay(?string $startDate, ?string $endDate = null, string $format = 'F j, Y'): string
    {
        if (empty($startDate)) {
            return '—';
        }
        $startStr = date($format, strtotime($startDate));
        if (!empty($endDate) && $endDate !== $startDate) {
            return $startStr . ' to ' . date($format, strtotime($endDate));
        }
        return $startStr;
    }
}

if (!function_exists('formatMaterialProviderDisplay')) {
    /**
     * Formats material provider slug and optional rental unit/rate cleanly.
     */
    function formatMaterialProviderDisplay(?string $provider, ?string $billingUnit = 'fixed', ?float $rate = 0.0): string
    {
        $prov = strtolower(trim((string)$provider));
        if ($prov === 'in_house' || $prov === '') {
            return 'In-House (School)';
        }
        if ($prov === 'rental') {
            $unit = strtolower(trim((string)$billingUnit));
            $unitLabel = match ($unit) {
                'per_hour' => 'Per Hour',
                'per_day'  => 'Per Day',
                default    => 'Fixed',
            };
            if ($rate !== null && $rate > 0) {
                return 'Rental (' . $unitLabel . ' @ ₱' . number_format((float)$rate, 2) . ')';
            }
            return 'Rental (Supplier)';
        }
        return htmlspecialchars($provider ?? '—');
    }
}

if (!function_exists('renderStructuredCriteriaHtml')) {
    /**
     * Renders judging criteria lines as a structured HTML ordered/unordered list.
     */
    function renderStructuredCriteriaHtml(?string $text): string
    {
        $raw = trim((string)$text);
        if ($raw === '') {
            return '<span class="text-muted">—</span>';
        }
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $raw))));
        if (count($lines) <= 1 && !preg_match('/^\s*(\d+[\.\)]|[-*•])\s+/', $lines[0] ?? '')) {
            return nl2br(htmlspecialchars($raw));
        }
        $html = '<ol style="margin:6px 0 0 18px; padding:0; display:flex; flex-direction:column; gap:4px;">';
        foreach ($lines as $line) {
            $cleanLine = preg_replace('/^\s*(?:\d+[\.\)]\s*|[-*•]\s*)/', '', $line);
            $html .= '<li style="line-height:1.45;">' . htmlspecialchars($cleanLine) . '</li>';
        }
        $html .= '</ol>';
        return $html;
    }
}

if (!function_exists('paginateProposalItems')) {
    /**
     * Slices a list of proposal/activity rows for standard page-based table pagination.
     */
    function paginateProposalItems(array $items, int $perPage = 10, string $paramName = 'page'): array
    {
        $perPage    = max(1, $perPage);
        $totalCount = count($items);
        $totalPages = max(1, (int)ceil($totalCount / $perPage));
        $rawPage    = isset($_GET[$paramName]) ? (int)$_GET[$paramName] : 1;
        $page       = min($totalPages, max(1, $rawPage));
        $offset     = ($page - 1) * $perPage;
        return [
            'items'      => array_slice($items, $offset, $perPage),
            'page'       => $page,
            'totalPages' => $totalPages,
            'totalCount' => $totalCount,
            'perPage'    => $perPage,
        ];
    }
}

if (!function_exists('renderProposalListPagination')) {
    /**
     * Renders the standard pagination footer (matching My Activities) while preserving
     * active search/filter query parameters cleanly.
     */
    function renderProposalListPagination(int $page, int $totalPages, array $queryParams = [], string $paramName = 'page'): string
    {
        if ($totalPages <= 1) {
            return '';
        }

        $cleanParams = [];
        foreach ($queryParams as $k => $v) {
            if ($v !== '' && $v !== null && $k !== $paramName) {
                $cleanParams[$k] = $v;
            }
        }

        $buildHref = static function (int $targetPage) use ($cleanParams, $paramName): string {
            $params = $cleanParams;
            $params[$paramName] = $targetPage;
            return '?' . htmlspecialchars(http_build_query($params), ENT_QUOTES);
        };

        ob_start();
        ?>
        <div class="pagination" style="display:flex; justify-content:center; align-items:center; gap:6px; margin-top:20px; flex-wrap:wrap;" aria-label="List pagination">
          <?php if ($page > 1): ?>
            <a href="<?= $buildHref($page - 1) ?>" class="btn btn-outline btn-sm">‹ Prev</a>
          <?php endif; ?>
          <span style="font-size:0.84rem; color:var(--text-muted); padding:0 8px;">Page <?= $page ?> of <?= $totalPages ?></span>
          <?php if ($page < $totalPages): ?>
            <a href="<?= $buildHref($page + 1) ?>" class="btn btn-outline btn-sm">Next ›</a>
          <?php endif; ?>
        </div>
        <?php
        return (string)ob_get_clean();
    }
}

if (!function_exists('renderProposalTeamHistoryCard')) {
    /**
     * Renders the "Proposal Team & Contribution History" card (Proposal Owner badge,
     * assigned collaborators excluding the owner, Recorded Contribution History table
     * with 5-row pagination, relative timestamps, and real-time polling) consistently
     * across activity detail and review pages.
     */
    function renderProposalTeamHistoryCard(array $activity, ?PDO $db = null): string
    {
        $activityId = (int)($activity['id'] ?? 0);
        if ($activityId <= 0 || !function_exists('hasCollaboratorsTable') || !hasCollaboratorsTable($db)) {
            return '';
        }

        $collaborators = function_exists('getProposalCollaborators')
            ? getProposalCollaborators($activityId, $db)
            : [];
        $assignedCollaborators = array_values(array_filter($collaborators, static function ($c) {
            return empty($c['is_owner']) && (($c['role'] ?? '') !== 'owner');
        }));
        $contributionLogs = function_exists('getProposalContributionLogs')
            ? getProposalContributionLogs($activityId, 50, $db)
            : [];

        if (empty($assignedCollaborators) && empty($contributionLogs)) {
            return '';
        }

        $ownerName = trim((string)($activity['faculty_name'] ?? $activity['fn'] ?? ''));
        if ($ownerName === '' && $db && !empty($activity['faculty_id'])) {
            try {
                $owStmt = $db->prepare("SELECT name FROM users WHERE id = ? LIMIT 1");
                $owStmt->execute([(int)$activity['faculty_id']]);
                $ownerName = trim((string)($owStmt->fetchColumn() ?: ''));
            } catch (\Throwable $e) {}
        }
        if ($ownerName === '') {
            $ownerName = 'Proposal Owner';
        }

        $collabCount = count($assignedCollaborators);
        $baseUrl = defined('BASE_URL') ? BASE_URL : '';

        ob_start();
        ?>
        <div class="card detail-section-card" id="proposalCollabHistoryCard" style="margin-bottom:20px;">
          <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
            <h2>👥 Proposal Team &amp; Contribution History</h2>
            <span class="badge badge-secondary" id="collabMemberCountBadge"><?= $collabCount ?> Collaborator<?= $collabCount !== 1 ? 's' : '' ?></span>
          </div>
          <div class="card-body">
            <div style="margin-bottom:16px; display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
              <span style="font-size:0.85rem; font-weight:700; color:var(--text-main);">Proposal Owner:</span>
              <span class="badge" style="background:rgba(2, 132, 199, 0.12); color:#0284C7; border:1px solid #38BDF8; font-size:0.82rem; padding:4px 10px; border-radius:14px;">
                👑 <?= htmlspecialchars($ownerName) ?>
              </span>
            </div>

            <h4 style="font-size:0.95rem; font-weight:700; margin-bottom:12px; color:var(--text-main);">Assigned Collaborators (<?= $collabCount ?>)</h4>
            <?php if (!empty($assignedCollaborators)): ?>
              <div style="display:grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap:12px; margin-bottom:24px;">
                <?php foreach ($assignedCollaborators as $collab):
                  $isEd = in_array($collab['role'] ?? '', ['co_author', 'can_edit'], true);
                  $bgCol = $isEd ? 'rgba(16, 185, 129, 0.08)' : 'rgba(100, 116, 139, 0.08)';
                  $borderCol = $isEd ? '#6EE7B7' : 'var(--border, #cbd5e1)';
                  $roleIcon = $isEd ? '✍️' : '👁️';
                ?>
                  <div style="border:1px solid <?= $borderCol ?>; background:<?= $bgCol ?>; padding:12px 14px; border-radius:8px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                      <span style="font-weight:700; font-size:0.9rem; color:var(--text-main);">
                        <?= $roleIcon ?> <?= htmlspecialchars($collab['name'] ?? '') ?>
                      </span>
                    </div>
                    <div style="font-size:0.8rem; color:var(--text-muted); margin-bottom:4px;">
                      <strong>Role:</strong> <?= htmlspecialchars(function_exists('formatCollaboratorRole') ? formatCollaboratorRole($collab['role'] ?? 'contributor') : (string)($collab['role'] ?? 'Contributor')) ?>
                    </div>
                    <div style="font-size:0.8rem; color:var(--text-muted);">
                      <strong>Dept:</strong> <?= htmlspecialchars($collab['department'] ?? '—') ?>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php else: ?>
              <p style="font-size:0.84rem; color:var(--text-muted); margin:0 0 20px 0;">
                No collaborators assigned yet.
              </p>
            <?php endif; ?>

            <h4 style="font-size:0.95rem; font-weight:700; margin-bottom:12px; color:var(--text-main);">Recorded Contribution History</h4>
            <style>
              .contrib-history-row.is-paginated-hidden {
                display: none !important;
              }
              .contrib-pagination-bar {
                display: flex;
                align-items: center;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 10px;
                padding: 12px 14px;
                margin-top: 8px;
                background: var(--bg-subtle, #f8fafc);
                border: 1px solid var(--border, #e2e8f0);
                border-radius: 10px;
                font-size: 0.82rem;
                color: var(--text-muted, #64748b);
              }
              [data-theme="dark"] .contrib-pagination-bar {
                background: rgba(15, 23, 42, 0.45);
                border-color: var(--border, #334155);
              }
              .contrib-pagination-controls {
                display: flex;
                align-items: center;
                flex-wrap: wrap;
                gap: 6px;
              }
              .contrib-page-btn {
                min-width: 32px;
                height: 32px;
                padding: 0 10px;
                border-radius: 7px;
                border: 1px solid var(--border, #cbd5e1);
                background: var(--bg-card, #ffffff);
                color: var(--text-main, #1e293b);
                font-size: 0.8rem;
                font-weight: 600;
                cursor: pointer;
                transition: all 0.15s ease;
                display: inline-flex;
                align-items: center;
                justify-content: center;
              }
              .contrib-page-btn:hover:not(:disabled):not(.active) {
                border-color: var(--primary, #0072ce);
                color: var(--primary, #0072ce);
              }
              .contrib-page-btn.active {
                background: var(--primary, #0072ce);
                border-color: var(--primary, #0072ce);
                color: #ffffff;
              }
              .contrib-page-btn:disabled {
                opacity: 0.45;
                cursor: not-allowed;
              }
              [data-theme="dark"] .contrib-page-btn {
                background: var(--bg-card, #1e293b);
                border-color: var(--border, #334155);
                color: var(--text-main, #f1f5f9);
              }
              [data-theme="dark"] .contrib-page-btn.active {
                background: var(--primary, #38bdf8);
                border-color: var(--primary, #38bdf8);
                color: #0f172a;
              }
            </style>
            <div id="contribHistoryContainer">
              <?php if (!empty($contributionLogs)): ?>
                <div class="table-wrap contribution-history-table-wrap">
                  <table class="detail-table contribution-history-table">
                    <thead>
                      <tr>
                        <th>Date &amp; Time</th>
                        <th>Faculty Contributor</th>
                        <th>Action</th>
                        <th>Section</th>
                        <th>Details</th>
                      </tr>
                    </thead>
                    <tbody id="contribHistoryTbody">
                      <?php foreach ($contributionLogs as $log):
                        $logTs = !empty($log['created_at']) ? strtotime($log['created_at']) : false;
                        $logIso = $logTs ? date('c', $logTs) : '';
                        $logFormatted = $logTs ? date('M j, Y • g:i A', $logTs) : '—';
                        $roleDisp = $log['role_label'] ?? (function_exists('formatCollaboratorRole') ? formatCollaboratorRole($log['user_role'] ?? 'contributor') : (string)($log['user_role'] ?? 'Contributor'));
                      ?>
                        <tr class="contrib-history-row">
                          <td class="col-contrib-date" style="white-space:nowrap; font-size:0.82rem; color:var(--text-muted);">
                            <span class="contrib-datetime-val" data-timestamp="<?= htmlspecialchars($logIso) ?>"><?= $logFormatted ?></span>
                            <span class="contrib-rel-time" data-timestamp="<?= htmlspecialchars($logIso) ?>" style="display:block; font-size:0.72rem; color:var(--text-muted); opacity:0.85;"></span>
                          </td>
                          <td class="col-contrib-user" style="font-weight:600; color:var(--text-main);">
                            <span class="contrib-user-name"><?= htmlspecialchars($log['user_name'] ?? 'Faculty') ?></span>
                            <span class="contrib-role-badge" style="font-size:0.75rem; color:var(--text-muted); display:inline-block; font-weight:normal;">
                              (<?= htmlspecialchars($roleDisp) ?>)
                            </span>
                          </td>
                          <td class="col-contrib-action" style="font-weight:500; font-size:0.85rem;">
                            <span class="contrib-mobile-lbl">Action: </span>
                            <span class="contrib-action-badge"><?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)($log['action'] ?? '')))) ?></span>
                          </td>
                          <td class="col-contrib-section" style="color:var(--text-muted); font-size:0.85rem;">
                            <span class="contrib-mobile-lbl">Section: </span>
                            <span class="contrib-section-name"><?= htmlspecialchars($log['section'] ?? 'General') ?></span>
                          </td>
                          <td class="col-contrib-details" style="font-size:0.82rem; color:var(--text-muted);">
                            <span class="contrib-mobile-lbl">Details: </span>
                            <span class="contrib-details-text"><?= htmlspecialchars($log['details'] ?? '—') ?></span>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
                <div id="contribHistoryPaginationBar" class="contrib-pagination-bar" style="display:none;" aria-label="Contribution history pagination">
                  <div id="contribHistoryPageInfo" class="contrib-pagination-info"></div>
                  <div id="contribHistoryPageControls" class="contrib-pagination-controls"></div>
                </div>
              <?php else: ?>
                <p style="font-size:0.85rem; color:var(--text-muted); font-style:italic; margin:0;">
                  No contribution logs recorded yet for this proposal.
                </p>
              <?php endif; ?>
            </div>
          </div>
        </div>
        <script>
          (function () {
            var CONTRIB_PER_PAGE = 5;
            var currentContribPage = 1;

            function applyContribHistoryPagination(targetPage) {
              var tbody = document.getElementById('contribHistoryTbody');
              var bar = document.getElementById('contribHistoryPaginationBar');
              var infoEl = document.getElementById('contribHistoryPageInfo');
              var controlsEl = document.getElementById('contribHistoryPageControls');
              if (!tbody) return;

              var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr.contrib-history-row'));
              var totalRows = rows.length;
              if (totalRows === 0) {
                if (bar) bar.style.display = 'none';
                return;
              }

              var totalPages = Math.max(1, Math.ceil(totalRows / CONTRIB_PER_PAGE));
              if (typeof targetPage === 'number' && !isNaN(targetPage)) {
                currentContribPage = targetPage;
              }
              if (currentContribPage < 1) currentContribPage = 1;
              if (currentContribPage > totalPages) currentContribPage = totalPages;

              var startIdx = (currentContribPage - 1) * CONTRIB_PER_PAGE;
              var endIdx = Math.min(startIdx + CONTRIB_PER_PAGE, totalRows);

              rows.forEach(function (row, idx) {
                if (idx >= startIdx && idx < endIdx) {
                  row.classList.remove('is-paginated-hidden');
                } else {
                  row.classList.add('is-paginated-hidden');
                }
              });

              if (!bar || !infoEl || !controlsEl) return;
              if (totalRows <= CONTRIB_PER_PAGE) {
                bar.style.display = 'none';
                return;
              }

              bar.style.display = 'flex';
              infoEl.textContent = 'Showing ' + (startIdx + 1) + '–' + endIdx + ' of ' + totalRows + ' entries (Page ' + currentContribPage + ' of ' + totalPages + ')';
              controlsEl.innerHTML = '';

              function addBtn(label, pageNum, isDisabled, isActive) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'contrib-page-btn' + (isActive ? ' active' : '');
                btn.textContent = label;
                btn.disabled = !!isDisabled;
                if (!isDisabled && !isActive) {
                  btn.addEventListener('click', function () {
                    applyContribHistoryPagination(pageNum);
                  });
                }
                controlsEl.appendChild(btn);
              }

              addBtn('‹ Prev', currentContribPage - 1, currentContribPage <= 1, false);
              for (var p = 1; p <= totalPages; p++) {
                if (totalPages <= 7 || p === 1 || p === totalPages || Math.abs(p - currentContribPage) <= 1) {
                  addBtn(String(p), p, false, p === currentContribPage);
                } else if (
                  (p === 2 && currentContribPage > 3) ||
                  (p === totalPages - 1 && currentContribPage < totalPages - 2)
                ) {
                  var dots = document.createElement('span');
                  dots.textContent = '…';
                  dots.style.padding = '0 4px';
                  controlsEl.appendChild(dots);
                }
              }
              addBtn('Next ›', currentContribPage + 1, currentContribPage >= totalPages, false);
            }

            function formatRelativeTime(isoStr) {
              if (!isoStr) return '';
              var ms = Date.parse(isoStr);
              if (isNaN(ms)) return '';
              var diffSec = Math.max(0, Math.floor((Date.now() - ms) / 1000));
              if (diffSec < 60) return 'Just now';
              if (diffSec < 3600) return Math.floor(diffSec / 60) + 'm ago';
              if (diffSec < 86400) return Math.floor(diffSec / 3600) + 'h ago';
              if (diffSec < 604800) return Math.floor(diffSec / 86400) + 'd ago';
              return '';
            }

            function refreshContribRelativeTimes() {
              document.querySelectorAll('#proposalCollabHistoryCard .contrib-rel-time[data-timestamp]').forEach(function (el) {
                var rel = formatRelativeTime(el.getAttribute('data-timestamp'));
                el.textContent = rel;
                el.style.display = rel ? 'block' : 'none';
              });
            }

            function esc(s) {
              return String(s == null ? '' : s)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
            }

            function pollContribHistory() {
              if (document.hidden) return;
              fetch('<?= $baseUrl ?>/api/collaborators.php?activity_id=<?= $activityId ?>', { credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (data) {
                  if (!data || !data.success || !Array.isArray(data.contribution_logs)) return;
                  var badge = document.getElementById('collabMemberCountBadge');
                  if (badge && typeof data.collaborator_count === 'number') {
                    badge.textContent = data.collaborator_count + ' Collaborator' + (data.collaborator_count !== 1 ? 's' : '');
                  }
                  var tbody = document.getElementById('contribHistoryTbody');
                  if (!tbody || data.contribution_logs.length === 0) return;
                  tbody.innerHTML = data.contribution_logs.map(function (log) {
                    var iso = esc(log.iso_time || '');
                    var fmt = esc(log.formatted_time || '—');
                    return '<tr class="contrib-history-row">' +
                      '<td class="col-contrib-date" style="white-space:nowrap; font-size:0.82rem; color:var(--text-muted);">' +
                        '<span class="contrib-datetime-val" data-timestamp="' + iso + '">' + fmt + '</span>' +
                        '<span class="contrib-rel-time" data-timestamp="' + iso + '" style="display:block; font-size:0.72rem; color:var(--text-muted); opacity:0.85;"></span>' +
                      '</td>' +
                      '<td class="col-contrib-user" style="font-weight:600; color:var(--text-main);">' +
                        '<span class="contrib-user-name">' + esc(log.user_name || 'Faculty') + '</span> ' +
                        '<span class="contrib-role-badge" style="font-size:0.75rem; color:var(--text-muted); display:inline-block; font-weight:normal;">(' + esc(log.role_display || 'Contributor') + ')</span>' +
                      '</td>' +
                      '<td class="col-contrib-action" style="font-weight:500; font-size:0.85rem;">' +
                        '<span class="contrib-mobile-lbl">Action: </span>' +
                        '<span class="contrib-action-badge">' + esc(log.action_label || '') + '</span>' +
                      '</td>' +
                      '<td class="col-contrib-section" style="color:var(--text-muted); font-size:0.85rem;">' +
                        '<span class="contrib-mobile-lbl">Section: </span>' +
                        '<span class="contrib-section-name">' + esc(log.section || 'General') + '</span>' +
                      '</td>' +
                      '<td class="col-contrib-details" style="font-size:0.82rem; color:var(--text-muted);">' +
                        '<span class="contrib-mobile-lbl">Details: </span>' +
                        '<span class="contrib-details-text">' + esc(log.details || '—') + '</span>' +
                      '</td>' +
                    '</tr>';
                  }).join('');
                  applyContribHistoryPagination(currentContribPage);
                  refreshContribRelativeTimes();
                })
                .catch(function () {});
            }

            applyContribHistoryPagination(1);
            refreshContribRelativeTimes();
            setInterval(refreshContribRelativeTimes, 15000);
            setInterval(pollContribHistory, 15000);
          })();
        </script>
        <?php
        return (string)ob_get_clean();
    }
}

if (!function_exists('getCalendarUpcomingEvents')) {
    /**
     * Fetches upcoming and currently ongoing campus events strictly excluding
     * unapproved proposals (draft, submitted, under_review, endorsed, pending_final_approval,
     * returned_for_revision, rejected) and already completed activities.
     * Sorted strictly in ascending chronological order (year-month-day, time).
     */
    function getCalendarUpcomingEvents(PDO $db, int $limit = 8): array
    {
        $limit = max(1, min(50, $limit));
        try {
            $stmt = $db->prepare("
                SELECT a.id, a.title, a.event_date, a.end_date, a.start_time, a.status, a.venue, a.source, u.name AS faculty_name
                FROM activities a
                JOIN users u ON a.faculty_id = u.id
                WHERE a.status IN ('approved', 'ongoing')
                  AND a.event_date IS NOT NULL
                  AND (a.event_date >= CURDATE() OR (a.end_date IS NOT NULL AND a.end_date >= CURDATE()))
                ORDER BY
                  CASE
                    WHEN a.event_date < CURDATE() AND a.end_date IS NOT NULL AND a.end_date >= CURDATE() THEN CURDATE()
                    ELSE a.event_date
                  END ASC,
                  a.event_date ASC,
                  COALESCE(a.start_time, '00:00:00') ASC,
                  a.id ASC
                LIMIT {$limit}
            ");
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('getCalendarUpcomingEvents error: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('getFacultyCreatedProposalBreakdown')) {
    /**
     * Fetches the submitted-proposal status breakdown for a single faculty contributor
     * (excluding private drafts and archived rows) so Program Head contributor cards
     * and the filtered "View Tasks" page report identical, non-overlapping totals.
     *
     * @return array{total:int, pending:int, approved:int, returned:int, rejected:int, completed:int, collaborated:int}
     */
    function getFacultyCreatedProposalBreakdown(PDO $db, int $facultyUserId): array
    {
        $breakdown = [
            'total'        => 0,
            'pending'      => 0,
            'approved'     => 0,
            'returned'     => 0,
            'rejected'     => 0,
            'completed'    => 0,
            'collaborated' => 0,
        ];
        if ($facultyUserId <= 0) {
            return $breakdown;
        }

        $notArchivedA  = function_exists('buildActivityNotArchivedSql') ? buildActivityNotArchivedSql($db, 'a') : '1=1';
        $notArchivedAc = function_exists('buildActivityNotArchivedSql') ? buildActivityNotArchivedSql($db, 'ac') : '1=1';

        try {
            $stmt = $db->prepare("
                SELECT
                    COUNT(DISTINCT a.id) AS total_created,
                    SUM(CASE WHEN LOWER(TRIM(COALESCE(a.status, ''))) IN ('submitted', 'under_review', 'endorsed', 'pending_final_approval', 'pending_dean_approval', 'resubmitted') THEN 1 ELSE 0 END) AS pending_cnt,
                    SUM(CASE WHEN LOWER(TRIM(COALESCE(a.status, ''))) IN ('approved', 'ongoing') THEN 1 ELSE 0 END) AS approved_cnt,
                    SUM(CASE WHEN LOWER(TRIM(COALESCE(a.status, ''))) = 'returned_for_revision' THEN 1 ELSE 0 END) AS returned_cnt,
                    SUM(CASE WHEN LOWER(TRIM(COALESCE(a.status, ''))) = 'rejected' THEN 1 ELSE 0 END) AS rejected_cnt,
                    SUM(CASE WHEN LOWER(TRIM(COALESCE(a.status, ''))) = 'completed' THEN 1 ELSE 0 END) AS completed_cnt
                FROM activities a
                WHERE a.faculty_id = ?
                  AND LOWER(TRIM(COALESCE(a.status, ''))) != 'draft'
                  AND {$notArchivedA}
            ");
            $stmt->execute([$facultyUserId]);
            if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $breakdown['total']     = (int)($row['total_created'] ?? 0);
                $breakdown['pending']   = (int)($row['pending_cnt'] ?? 0);
                $breakdown['approved']  = (int)($row['approved_cnt'] ?? 0);
                $breakdown['returned']  = (int)($row['returned_cnt'] ?? 0);
                $breakdown['rejected']  = (int)($row['rejected_cnt'] ?? 0);
                $breakdown['completed'] = (int)($row['completed_cnt'] ?? 0);
            }
        } catch (\Throwable $e) {
            error_log('getFacultyCreatedProposalBreakdown error: ' . $e->getMessage());
        }

        try {
            if (function_exists('hasCollaboratorsTable') && hasCollaboratorsTable($db)) {
                $cStmt = $db->prepare("
                    SELECT COUNT(DISTINCT pc.activity_id)
                    FROM proposal_collaborators pc
                    JOIN activities ac ON pc.activity_id = ac.id
                    WHERE pc.user_id = ?
                      AND COALESCE(pc.status, 'active') = 'active'
                      AND ac.faculty_id != ?
                      AND LOWER(TRIM(COALESCE(ac.status, ''))) != 'draft'
                      AND {$notArchivedAc}
                ");
                $cStmt->execute([$facultyUserId, $facultyUserId]);
                $breakdown['collaborated'] = (int)$cStmt->fetchColumn();
            }
        } catch (\Throwable $e) {
            error_log('getFacultyCreatedProposalBreakdown collab error: ' . $e->getMessage());
        }

        return $breakdown;
    }
}








