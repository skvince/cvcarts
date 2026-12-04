<?php
require_once __DIR__ . '/../../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$user = cvcarts_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['message' => 'Please sign in again.']);
    exit;
}

$db = cvcarts_db();
if ($user['role'] === 'admin') {
    require_once __DIR__ . '/../../includes/pages/admin_chrome.php';
    $alerts = cvcarts_admin_alerts($db);
    $notifications = $db->prepare(
        'SELECT n.id, n.title, n.message, n.related_order_id, n.is_read, n.created_at,
                o.reference_number
         FROM notifications n
         LEFT JOIN orders o ON o.id = n.related_order_id
         WHERE n.user_id = :user_id
         ORDER BY n.created_at DESC, n.id DESC
         LIMIT 20'
    );
    $notifications->execute(['user_id' => $user['id']]);
    echo json_encode([
        'role' => 'admin',
        'notification_count' => cvcarts_admin_notification_count($db, (int)$user['id']),
        'notifications' => $notifications->fetchAll(PDO::FETCH_ASSOC),
        'pending_payments' => (int)$alerts['pending_payments'],
        'payment_verification' => (int)$alerts['payment_verification'],
        'ready_orders' => (int)$alerts['ready'],
        'low_stock_count' => (int)$alerts['low_stock_count'],
        'low_stock' => array_map(static function (array $item): array {
            return ['label' => (string)$item['label'], 'stock' => (int)$item['stock']];
        }, $alerts['low_stock']),
    ]);
    exit;
}

$unread = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND is_read = 0');
$unread->execute(['user_id' => $user['id']]);
$notifications = $db->prepare(
    'SELECT n.id, n.title, n.message, n.related_order_id, n.is_read, n.created_at,
            o.reference_number
     FROM notifications n
     LEFT JOIN orders o ON o.id = n.related_order_id
     WHERE n.user_id = :user_id
     ORDER BY n.created_at DESC, n.id DESC
     LIMIT 20'
);
$notifications->execute(['user_id' => $user['id']]);
echo json_encode([
    'role' => 'student',
    'notification_count' => (int)$unread->fetchColumn(),
    'cart_count' => cvcarts_cart_count(),
    'notifications' => $notifications->fetchAll(PDO::FETCH_ASSOC),
]);
