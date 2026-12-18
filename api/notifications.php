<?php
// /api/notifications.php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
startSession();

header('Content-Type: application/json');

$user = currentUser();
if (!$user || !$user['id']) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$db   = getDB();
$rawInput = file_get_contents('php://input');
$body = $rawInput ? json_decode($rawInput, true) : [];
if (!is_array($body)) $body = [];
$action = $body['action'] ?? ($_GET['action'] ?? '');

switch ($action) {

    case 'fetch':
        $uid = (int)$user['id'];
        $cntStmt = $db->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
        $cntStmt->execute([$uid]);
        $unreadCount = (int)$cntStmt->fetchColumn();

        $listStmt = $db->prepare("
            SELECT n.id, n.activity_id, n.message, n.is_read, n.created_at, a.title AS activity_title
            FROM notifications n
            LEFT JOIN activities a ON n.activity_id = a.id
            WHERE n.user_id = ?
            ORDER BY n.created_at DESC, n.id DESC
            LIMIT 10
        ");
        $listStmt->execute([$uid]);
        $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

        $items = [];
        foreach ($rows as $r) {
            $ts = strtotime($r['created_at']);
            $items[] = [
                'id'             => (int)$r['id'],
                'activity_id'    => (int)($r['activity_id'] ?? 0),
                'activity_title' => $r['activity_title'] ?? '',
                'message'        => $r['message'] ?? '',
                'is_read'        => (int)$r['is_read'],
                'created_at'     => $r['created_at'],
                'iso_timestamp'  => $ts ? date('c', $ts) : '',
                'formatted_time' => $ts ? date('M j, Y g:i A', $ts) : '',
            ];
        }

        echo json_encode([
            'success'       => true,
            'unread_count'  => $unreadCount,
            'notifications' => $items,
        ]);
        break;

    case 'mark_read':
        $id = (int)($body['id'] ?? 0);
        if (!$id) {
            echo json_encode(['success' => false]);
            exit;
        }
        $stmt = $db->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
        $stmt->execute([$id, $user['id']]);
        echo json_encode(['success' => $stmt->rowCount() > 0]);
        break;

    case 'mark_all_read':
        $stmt = $db->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0");
        $stmt->execute([$user['id']]);
        echo json_encode(['success' => true, 'updated' => $stmt->rowCount()]);
        break;

    case 'delete':
        $id = (int)($body['id'] ?? 0);
        if (!$id) {
            echo json_encode(['success' => false]);
            exit;
        }
        $stmt = $db->prepare("DELETE FROM notifications WHERE id = ? AND user_id = ?");
        $stmt->execute([$id, $user['id']]);
        echo json_encode(['success' => true]);
        break;

    case 'delete_all':
        $stmt = $db->prepare("DELETE FROM notifications WHERE user_id = ?");
        $stmt->execute([$user['id']]);
        echo json_encode(['success' => true]);
        break;

    default:
        echo json_encode(['success' => false, 'error' => 'Unknown action']);
}
