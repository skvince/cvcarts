<?php
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$user = cvcarts_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Please sign in again.', 'expired' => true]);
    exit;
}
if (!in_array($user['role'], ['admin', 'student'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Forbidden']);
    exit;
}

$db = cvcarts_db();
$userId = (int)$user['id'];
$role = (string)$user['role'];

function cvcarts_notification_count_for_user(PDO $db, int $userId): int {
    $stmt = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND is_read = 0');
    $stmt->execute(['user_id' => $userId]);
    return (int)$stmt->fetchColumn();
}

function cvcarts_emit_notification_update(PDO $db, string $role, int $userId): void {
    if ($role === 'admin') {
        cvcarts_emit_realtime_event($db, 'notifications.updated', 'admin');
    } else {
        cvcarts_emit_realtime_event($db, 'notifications.updated', 'student', $userId);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $limit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT) ?: 20;
    $limit = max(1, min(100, (int)$limit));
    $stmt = $db->prepare(
        'SELECT n.id, n.title, n.message, n.related_order_id, n.is_read, n.created_at,
                o.reference_number
         FROM notifications n
         LEFT JOIN orders o ON o.id = n.related_order_id
         WHERE n.user_id = :user_id
         ORDER BY n.created_at DESC, n.id DESC
         LIMIT ' . $limit
    );
    $stmt->execute(['user_id' => $userId]);
    echo json_encode([
        'success' => true,
        'role' => $role,
        'notification_count' => cvcarts_notification_count_for_user($db, $userId),
        'notifications' => $stmt->fetchAll(PDO::FETCH_ASSOC),
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

if (!cvcarts_csrf_is_valid()) {
    http_response_code(419);
    echo json_encode(['success' => false, 'message' => 'The form expired. Please reload the page and try again.']);
    exit;
}
$action = (string)($_POST['action'] ?? '');

try {
    $db->beginTransaction();

    if ($action === 'mark_read') {
        $notificationId = filter_var($_POST['notification_id'] ?? '', FILTER_VALIDATE_INT);
        if (!$notificationId || $notificationId < 1) {
            throw new InvalidArgumentException('Choose a valid notification.');
        }
        $update = $db->prepare(
            'UPDATE notifications SET is_read = 1
             WHERE id = :id AND user_id = :user_id AND is_read = 0'
        );
        $update->execute(['id' => (int)$notificationId, 'user_id' => $userId]);
    } elseif ($action === 'mark_all_read') {
        $update = $db->prepare(
            'UPDATE notifications SET is_read = 1
             WHERE user_id = :user_id AND is_read = 0'
        );
        $update->execute(['user_id' => $userId]);
    } elseif ($action === 'delete') {
        $notificationId = filter_var($_POST['notification_id'] ?? '', FILTER_VALIDATE_INT);
        if (!$notificationId || $notificationId < 1) {
            throw new InvalidArgumentException('Choose a valid notification.');
        }
        $delete = $db->prepare('DELETE FROM notifications WHERE id = :id AND user_id = :user_id');
        $delete->execute(['id' => (int)$notificationId, 'user_id' => $userId]);
    } else {
        throw new InvalidArgumentException('Choose a valid notification action.');
    }

    cvcarts_emit_notification_update($db, $role, $userId);
    $db->commit();

    echo json_encode([
        'success' => true,
        'notification_count' => cvcarts_notification_count_for_user($db, $userId),
    ]);
} catch (InvalidArgumentException $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('CVCarts notification update failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'The notification could not be updated.']);
}
