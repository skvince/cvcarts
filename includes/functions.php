<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/urls.php';
require_once __DIR__ . '/migrations.php';

function cvcarts_db(): PDO {
    static $migrated = false;
    global $pdo;
    require_database_connection();
    if (!$migrated) {
        $isLocalEnvironment = CVCARTS_APP_ENV === 'local' || CVCARTS_APP_ENV === 'development';
        $autoMigrate = cvcarts_env('DB_AUTO_MIGRATE', $isLocalEnvironment ? '1' : '0');
        if (!in_array($autoMigrate, ['0', '1'], true)) {
            throw new RuntimeException('DB_AUTO_MIGRATE must be set to 0 or 1.');
        }
        if ($autoMigrate === '1') {
            cvcarts_migrate($pdo);
        }
        $migrated = true;
    }
    return $pdo;
}

function cvcarts_redirect(string $path): void {
    header('Location: ' . $path);
    exit;
}

const CVCARTS_INACTIVITY_SECONDS = 180;
const CVCARTS_INACTIVITY_WARNING_SECONDS = 150;

function cvcarts_destroy_authenticated_session(): void {
    $cookie = session_get_cookie_params();
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    if (ini_get('session.use_cookies')) {
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $cookie['path'],
            'domain' => $cookie['domain'],
            'secure' => $cookie['secure'],
            'httponly' => $cookie['httponly'],
            'samesite' => $cookie['samesite'] ?? 'Lax',
        ]);
    }
}

function cvcarts_enforce_session_timeout(): bool {
    if (!isset($_SESSION['user_id'])) {
        return true;
    }

    $now = time();
    $lastActivity = (int)($_SESSION['last_activity'] ?? 0);
    if ($lastActivity === 0) {
        $_SESSION['last_activity'] = $now;
        return true;
    }

    if ($now - $lastActivity >= CVCARTS_INACTIVITY_SECONDS) {
        return false;
    }
    return true;
}

function cvcarts_session_expired_response(): void {
    $role = $_SESSION['user_role'] ?? '';
    cvcarts_destroy_authenticated_session();

    $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
    $requestedWith = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    $isApi = str_starts_with((string)($_SERVER['REQUEST_URI'] ?? ''), CVCARTS_BASE_PATH . '/api/')
        || str_contains($accept, 'application/json')
        || $requestedWith === 'xmlhttprequest';

    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    if ($isApi) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['expired' => true, 'login_url' => cvcarts_url('/auth/login.php')]);
        exit;
    }

    cvcarts_redirect(cvcarts_url('/auth/login.php?expired=1&role=' . urlencode((string)$role)));
}

function cvcarts_theme_scope(): string {
    $scriptName = strtolower(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')));
    if (str_contains($scriptName, '/auth/')) {
        return 'auth';
    }
    if (str_contains($scriptName, '/admin/')) {
        return 'admin';
    }
    if (str_contains($scriptName, '/student/')) {
        return 'student';
    }

    $role = $_SESSION['user_role'] ?? '';
    return in_array($role, ['admin', 'student'], true) ? $role : 'auth';
}

function cvcarts_favicon_tags(): string {
    $iconUrl = cvcarts_h(cvcarts_url('/assets/images/logo.png'));
    $themeCss = cvcarts_h(cvcarts_url('/assets/css/shared/theme.css') . '?v=' . filemtime(__DIR__ . '/../assets/css/shared/theme.css'));
    $themeJs = cvcarts_h(cvcarts_url('/assets/js/theme.js') . '?v=' . filemtime(__DIR__ . '/../assets/js/theme.js'));
    $themeScope = cvcarts_h(cvcarts_theme_scope());
    return '<link rel="icon" type="image/png" href="' . $iconUrl . '">' . PHP_EOL
        . '<link rel="shortcut icon" type="image/png" href="' . $iconUrl . '">' . PHP_EOL
        . '<link rel="apple-touch-icon" href="' . $iconUrl . '">' . PHP_EOL
        . '<script>(function(){var s="' . $themeScope . '";var k=s==="admin"?"cvcarts_admin_theme":"cvcarts_student_theme";var t="light";if(s!=="auth"){try{t=localStorage.getItem(k)==="dark"?"dark":"light";}catch(e){}}var r=document.documentElement;r.setAttribute("data-theme-scope",s);r.setAttribute("data-theme",t);}());</script>' . PHP_EOL
        . '<link rel="stylesheet" href="' . $themeCss . '">' . PHP_EOL
        . '<script src="' . $themeJs . '" defer></script>';
}

function cvcarts_theme_toggle(): string {
    return '<button class="theme-toggle" type="button" data-theme-toggle aria-label="Switch to dark mode" title="Switch to dark mode" aria-pressed="false">'
        . '<i class="bi bi-sun-fill" aria-hidden="true"></i>'
        . '</button>';
}

function cvcarts_student_profile_menu(array $user): string {
    $firstName = cvcarts_h((string)($user['first_name'] ?? ''));
    $fullName = cvcarts_h(trim((string)($user['first_name'] ?? '') . ' ' . (string)($user['last_name'] ?? '')));
    $email = cvcarts_h((string)($user['email'] ?? ''));
    $profileImage = cvcarts_h(cvcarts_profile_image_url(
        is_string($user['profile_image'] ?? null) ? $user['profile_image'] : null
    ));
    $settingsUrl = cvcarts_h(cvcarts_url('/student/settings/index.php'));

    return cvcarts_theme_toggle()
        . '<details class="header-menu profile-menu">'
        . '<summary class="admin-profile" aria-label="Open account menu">'
        . '<img src="' . $profileImage . '" alt="">'
        . '<span>' . $firstName . '</span>'
        . '</summary>'
        . '<div class="header-dropdown profile-dropdown">'
        . '<div class="dropdown-title profile-title">'
        . '<strong>' . $fullName . '</strong>'
        . '<span>' . $email . '</span>'
        . '</div>'
        . '<a class="dropdown-item" href="' . $settingsUrl . '">'
        . '<span class="dropdown-item-icon" aria-hidden="true"><i class="bi bi-gear"></i></span>'
        . '<span><strong>Settings</strong><small>Profile, password, and recovery</small></span>'
        . '</a>'
        . '</div>'
        . '</details>';
}

function cvcarts_flash(string $type, string $message): void {
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function cvcarts_get_flash(): array {
    $items = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $items;
}

function cvcarts_csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function cvcarts_require_csrf(): void {
    if (!cvcarts_csrf_is_valid()) {
        http_response_code(419);
        exit('The form expired. Please reload the page and try again.');
    }
}

function cvcarts_csrf_is_valid(): bool {
    $submitted = $_POST['csrf_token'] ?? '';
    return is_string($submitted)
        && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $submitted);
}

function cvcarts_normalize_answer(string $answer): string {
    $answer = trim($answer);
    if (function_exists('mb_strtolower')) {
        $answer = mb_strtolower($answer, 'UTF-8');
    } else {
        $answer = strtolower($answer);
    }
    return preg_replace('/\s+/u', ' ', $answer) ?? $answer;
}

function cvcarts_security_questions(): array {
    return [
        1 => 'What was the name of your first school?',
        2 => 'What was your childhood nickname?',
        3 => 'What city were you born in?',
        4 => 'What was the name of your favorite teacher?',
        5 => "What was your first pet's name?",
    ];
}

function cvcarts_password_is_strong(string $password): bool {
    $length = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password);
    return $length >= 12
        && preg_match('/\p{Ll}/u', $password) === 1
        && preg_match('/\p{Lu}/u', $password) === 1
        && preg_match('/[0-9]/', $password) === 1
        && preg_match('/[^\p{L}\p{N}\s]/u', $password) === 1;
}

function cvcarts_rate_limit_key(): string {
    $appKey = cvcarts_env('APP_KEY');
    if (is_string($appKey) && strlen($appKey) >= 32) {
        return $appKey;
    }
    if (defined('CVCARTS_APP_ENV') && CVCARTS_APP_ENV !== 'local' && CVCARTS_APP_ENV !== 'development') {
        throw new RuntimeException('APP_KEY must contain at least 32 characters in production.');
    }
    return 'cvcarts-local-development';
}

function cvcarts_rate_limited(string $action, string $identifier, int $identifierLimit, int $ipLimit, int $windowMinutes, bool $failuresOnly = false): bool {
    $db = cvcarts_db();
    $identifierHash = hash('sha256', strtolower(trim($identifier)));
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $ipHash = hash_hmac('sha256', $ip, cvcarts_rate_limit_key());
    $statusFilter = $failuresOnly ? ' AND succeeded = 0' : '';
    $sql = 'SELECT COUNT(*) FROM auth_attempts WHERE action = :action AND created_at >= DATE_SUB(NOW(), INTERVAL :window MINUTE)';
    $byIdentifier = $db->prepare($sql . ' AND identifier_hash = :key_hash' . $statusFilter);
    $byIdentifier->bindValue('action', $action);
    $byIdentifier->bindValue('window', $windowMinutes, PDO::PARAM_INT);
    $byIdentifier->bindValue('key_hash', $identifierHash);
    $byIdentifier->execute();
    if ((int)$byIdentifier->fetchColumn() >= $identifierLimit) {
        return true;
    }

    $byIp = $db->prepare($sql . ' AND ip_hash = :key_hash' . $statusFilter);
    $byIp->bindValue('action', $action);
    $byIp->bindValue('window', $windowMinutes, PDO::PARAM_INT);
    $byIp->bindValue('key_hash', $ipHash);
    $byIp->execute();
    return (int)$byIp->fetchColumn() >= $ipLimit;
}

function cvcarts_record_auth_attempt(string $action, string $identifier, bool $succeeded): int {
    $db = cvcarts_db();
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $db->prepare('INSERT INTO auth_attempts (action, identifier_hash, ip_hash, succeeded) VALUES (:action, :identifier_hash, :ip_hash, :succeeded)')
        ->execute([
            'action' => $action,
            'identifier_hash' => hash('sha256', strtolower(trim($identifier))),
            'ip_hash' => hash_hmac('sha256', $ip, cvcarts_rate_limit_key()),
            'succeeded' => $succeeded ? 1 : 0,
        ]);
    return (int)$db->lastInsertId();
}

function cvcarts_issue_token(int $userId, string $type, int $lifetimeSeconds): string {
    $db = cvcarts_db();
    $rawToken = bin2hex(random_bytes(32));
    cvcarts_store_token($userId, $type, $rawToken, $lifetimeSeconds);
    return $rawToken;
}

function cvcarts_store_token(int $userId, string $type, string $rawToken, int $lifetimeSeconds): void {
    $db = cvcarts_db();
    $tokenHash = hash('sha256', $rawToken);
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        $db->prepare('UPDATE account_tokens SET used_at = COALESCE(used_at, NOW()) WHERE user_id = :user_id AND token_type = :token_type AND used_at IS NULL')
            ->execute(['user_id' => $userId, 'token_type' => $type]);
        $db->prepare('INSERT INTO account_tokens (user_id, token_type, token_hash, expires_at) VALUES (:user_id, :token_type, :token_hash, DATE_ADD(NOW(), INTERVAL :lifetime SECOND))')
            ->execute(['user_id' => $userId, 'token_type' => $type, 'token_hash' => $tokenHash, 'lifetime' => $lifetimeSeconds]);
        if ($ownsTransaction) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function cvcarts_cleanup_expired_student_registrations(PDO $db): int {
    static $completed = false;
    if ($completed) {
        return 0;
    }

    $db->beginTransaction();
    try {
        $expiredStudents = $db->query(
            "SELECT id
             FROM users
             WHERE role = 'student'
               AND is_verified = 0
               AND email_verified_at IS NULL
               AND is_active = 0
               AND account_status = 'pending_verification'
               AND registration_status = 'pending'
               AND created_at <= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
             ORDER BY created_at ASC, id ASC
             LIMIT 100
             FOR UPDATE"
        )->fetchAll(PDO::FETCH_COLUMN);

        $activeToken = $db->prepare(
            "SELECT id
             FROM account_tokens
             WHERE user_id = :user_id
               AND token_type = 'student_verification'
               AND used_at IS NULL
               AND expires_at > NOW()
             LIMIT 1
             FOR UPDATE"
        );
        $deleteStudent = $db->prepare(
            "DELETE FROM users
             WHERE id = :id
               AND role = 'student'
               AND is_verified = 0
               AND email_verified_at IS NULL
               AND is_active = 0
               AND account_status = 'pending_verification'
               AND registration_status = 'pending'
               AND created_at <= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
        );

        $deleted = 0;
        foreach ($expiredStudents as $studentId) {
            $activeToken->execute(['user_id' => $studentId]);
            if ($activeToken->fetchColumn()) {
                continue;
            }

            $deleteStudent->execute(['id' => $studentId]);
            $deleted += $deleteStudent->rowCount();
        }

        if ($deleted > 0) {
            cvcarts_emit_realtime_event($db, 'users.updated', 'admin');
        }
        $db->commit();
        $completed = true;
        return $deleted;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function cvcarts_app_url(string $path): string {
    return CVCARTS_BASE_URL . '/' . ltrim($path, '/');
}

function cvcarts_mask_email(string $email): string {
    $parts = explode('@', $email, 2);
    if (count($parts) !== 2) {
        return '***';
    }
    $local = $parts[0];
    $visible = function_exists('mb_substr') ? mb_substr($local, 0, 1, 'UTF-8') : substr($local, 0, 1);
    return $visible . str_repeat('*', max(3, strlen($local) - 1)) . '@' . $parts[1];
}

function cvcarts_format_money(float $amount): string {
    return '₱' . number_format($amount, 2, '.', ',');
}

function cvcarts_emit_realtime_event(PDO $db, string $eventType, string $audience, ?int $recipientUserId = null): void {
    if (!preg_match('/^[a-z][a-z0-9.]{1,63}$/', $eventType)
        || !in_array($audience, ['admin', 'student', 'public'], true)
        || ($audience === 'student' && (!$recipientUserId || $recipientUserId < 1))) {
        throw new InvalidArgumentException('Invalid real-time event metadata.');
    }

    $insert = $db->prepare('INSERT INTO realtime_events (event_type, audience, recipient_user_id) VALUES (:event_type, :audience, :recipient_user_id)');
    $insert->execute([
        'event_type' => $eventType,
        'audience' => $audience,
        'recipient_user_id' => $audience === 'student' ? $recipientUserId : null,
    ]);
    $eventId = (int)$db->lastInsertId();
    if ($eventId > 0 && $eventId % 1000 === 0) {
        $db->exec('DELETE FROM realtime_events WHERE created_at < DATE_SUB(NOW(), INTERVAL 14 DAY) LIMIT 5000');
    }
}

function cvcarts_add_admin_notification(PDO $db, string $title, string $message, ?int $orderId = null): void {
    $adminQuery = $db->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1 AND account_status = 'active'");
    $admins = $adminQuery->fetchAll(PDO::FETCH_COLUMN);
    foreach ($admins as $adminId) {
        $check = $db->prepare('SELECT id FROM notifications WHERE user_id = :user_id AND title = :title AND message = :message AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) LIMIT 1');
        $check->execute(['user_id' => (int)$adminId, 'title' => $title, 'message' => $message]);
        if ($check->fetchColumn() !== false) {
            continue;
        }
        $db->prepare('INSERT INTO notifications (user_id, title, message, related_order_id) VALUES (:user_id, :title, :message, :order_id)')
            ->execute(['user_id' => (int)$adminId, 'title' => $title, 'message' => $message, 'order_id' => $orderId]);
    }
    if ($admins) {
        cvcarts_emit_realtime_event($db, 'notifications.updated', 'admin');
    }
}

function cvcarts_admin_notification_count(PDO $db, ?int $adminId = null): int {
    if ($adminId !== null) {
        $stmt = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND is_read = 0');
        $stmt->execute(['user_id' => $adminId]);
        return (int)$stmt->fetchColumn();
    }
    $stmt = $db->query("SELECT COUNT(*) FROM notifications n INNER JOIN users u ON u.id = n.user_id WHERE u.role = 'admin' AND n.is_read = 0");
    return (int)$stmt->fetchColumn();
}

function cvcarts_sync_stock_notifications(PDO $db): void {
    $query = $db->query(
        "SELECT p.id, p.name, p.barcode, p.stock, p.has_sizes, p.deleted_at,
                (SELECT COALESCE(SUM(stock), 0) FROM product_sizes WHERE product_id = p.id AND is_active = 1) AS sized_stock
         FROM products p WHERE p.is_active = 1 AND p.deleted_at IS NULL"
    );
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $product) {
        $stock = (int)$product['has_sizes'] === 1 ? (int)$product['sized_stock'] : (int)$product['stock'];
        $name = trim((string)$product['name']);
        $sku = trim((string)($product['barcode'] ?? ''));
        $identity = $name . ($sku !== '' ? ' (SKU: ' . $sku . ')' : '');
        if ($stock === 0) {
            cvcarts_add_admin_notification($db, 'Out of Stock', $identity . ' is now out of stock (0 remaining).');
        } elseif ($stock < 10) {
            cvcarts_add_admin_notification($db, 'Low Stock Alert', $identity . ' has ' . $stock . ' remaining and is below the 10-unit threshold.');
        }
    }
}

function cvcarts_payment_method_types(): array {
    return [
        'Cash' => 'cash',
        'GCash' => 'online',
        'Maya' => 'online',
        'Bank Transfer' => 'online',
    ];
}

function cvcarts_payment_method_type(string $paymentMethod): ?string {
    return cvcarts_payment_method_types()[$paymentMethod] ?? null;
}

function cvcarts_is_online_payment_method(string $paymentMethod): bool {
    return cvcarts_payment_method_type($paymentMethod) === 'online';
}

function cvcarts_is_cash_payment_method(string $paymentMethod): bool {
    return cvcarts_payment_method_type($paymentMethod) === 'cash';
}

function cvcarts_payment_proof_max_bytes(): int {
    return 5 * 1024 * 1024;
}

function cvcarts_store_payment_proof(array $upload): string {
    if ((int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || !isset($upload['tmp_name'], $upload['size'])
        || !is_string($upload['tmp_name'])
        || !is_uploaded_file($upload['tmp_name'])
        || (int)$upload['size'] < 1
        || (int)$upload['size'] > cvcarts_payment_proof_max_bytes()) {
        throw new RuntimeException('Payment proof must be a valid file no larger than 5 MB.');
    }

    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
    $allowedMimeTypes = ['image/jpeg' => '.jpg', 'image/png' => '.png', 'image/webp' => '.webp', 'application/pdf' => '.pdf'];
    if (!is_string($mimeType) || !isset($allowedMimeTypes[$mimeType])) {
        throw new RuntimeException('Payment proof must be a JPG, JPEG, PNG, WEBP, or PDF file.');
    }
    if ($mimeType === 'application/pdf') {
        $signature = file_get_contents($upload['tmp_name'], false, null, 0, 5);
        if ($signature !== '%PDF-') {
            throw new RuntimeException('Payment proof must be a valid PDF document.');
        }
    }

    $directory = __DIR__ . '/../uploads/payment-proofs';
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Payment proof storage is not available. Please try again later.');
    }

    $filename = bin2hex(random_bytes(16)) . $allowedMimeTypes[$mimeType];
    $target = $directory . '/' . $filename;
    if ($mimeType === 'application/pdf') {
        $stored = move_uploaded_file($upload['tmp_name'], $target);
    } else {
        $stored = cvcarts_process_uploaded_image($upload['tmp_name'], $mimeType, $target, 2000);
    }
    if (!$stored) {
        throw new RuntimeException('Payment proof could not be saved. Please try again.');
    }
    return $filename;
}

function cvcarts_process_uploaded_image(string $source, string $mimeType, string $target, int $maxDimension): bool {
    if (!extension_loaded('gd')) {
        if (in_array(CVCARTS_APP_ENV, ['local', 'development'], true)) {
            error_log('CVCarts GD extension is unavailable; storing the validated development upload without re-encoding.');
            return copy($source, $target);
        }
        throw new RuntimeException('Image processing is unavailable. Enable the PHP GD extension and try again.');
    }

    $imageInfo = @getimagesize($source);
    if (!is_array($imageInfo) || !isset($imageInfo[0], $imageInfo[1], $imageInfo['mime'])
        || $imageInfo['mime'] !== $mimeType
        || (int)$imageInfo[0] < 1
        || (int)$imageInfo[1] < 1
        || (int)$imageInfo[0] * (int)$imageInfo[1] > 12000000) {
        throw new RuntimeException('The selected image dimensions are invalid or too large to process safely.');
    }

    $sourceImage = @imagecreatefromstring((string)file_get_contents($source));
    if ($sourceImage === false) {
        throw new RuntimeException('The selected image could not be decoded.');
    }

    $sourceWidth = imagesx($sourceImage);
    $sourceHeight = imagesy($sourceImage);
    $scale = min(1, $maxDimension / max($sourceWidth, $sourceHeight));
    $width = max(1, (int)round($sourceWidth * $scale));
    $height = max(1, (int)round($sourceHeight * $scale));
    $processedImage = imagecreatetruecolor($width, $height);
    if ($processedImage === false) {
        imagedestroy($sourceImage);
        throw new RuntimeException('Image processing could not allocate enough memory.');
    }

    if ($mimeType !== 'image/jpeg') {
        imagealphablending($processedImage, false);
        imagesavealpha($processedImage, true);
        $transparent = imagecolorallocatealpha($processedImage, 0, 0, 0, 127);
        imagefilledrectangle($processedImage, 0, 0, $width, $height, $transparent);
    }

    imagecopyresampled($processedImage, $sourceImage, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight);
    imagedestroy($sourceImage);

    if ($mimeType === 'image/jpeg') {
        $stored = imagejpeg($processedImage, $target, 85);
    } elseif ($mimeType === 'image/png') {
        $stored = imagepng($processedImage, $target, 6);
    } elseif ($mimeType === 'image/webp' && function_exists('imagewebp')) {
        $stored = imagewebp($processedImage, $target, 84);
    } else {
        $stored = false;
    }
    imagedestroy($processedImage);

    if (!$stored || !is_file($target) || filesize($target) < 1) {
        if (is_file($target)) {
            unlink($target);
        }
        throw new RuntimeException('The selected image could not be safely re-encoded.');
    }

    return true;
}

function cvcarts_product_image_url(?string $imageUrl): string {
    $value = trim((string)($imageUrl ?? ''));
    if ($value === '') {
        return cvcarts_url('/assets/images/default-product.svg');
    }

    if (preg_match('/^https?:\/\//i', $value) === 1) {
        $host = strtolower((string)parse_url($value, PHP_URL_HOST));
        if (!in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            return $value;
        }
        $value = (string)parse_url($value, PHP_URL_PATH);
    }

    if (preg_match('~(?:^|/)(uploads/products/[a-f0-9]{32}\.(?:jpg|png|webp))$~i', $value, $matches) === 1) {
        return cvcarts_url('/' . $matches[1]);
    }

    return cvcarts_url($value);
}

function cvcarts_store_product_image(array $upload, ?string $existingImage = null): string {
    if ((int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || !isset($upload['tmp_name'], $upload['size'])
        || !is_string($upload['tmp_name'])
        || !is_uploaded_file($upload['tmp_name'])
        || (int)$upload['size'] < 1
        || (int)$upload['size'] > 3584 * 1024) {
        throw new RuntimeException('Product image must be a valid file no larger than 3.5 MB (3584 KB).');
    }

    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
    $allowedMimeTypes = ['image/jpeg' => '.jpg', 'image/png' => '.png', 'image/webp' => '.webp'];
    $imageInfo = @getimagesize($upload['tmp_name']);
    if (!is_string($mimeType) || !isset($allowedMimeTypes[$mimeType])
        || !is_array($imageInfo) || !isset($imageInfo['mime']) || $imageInfo['mime'] !== $mimeType) {
        throw new RuntimeException('Product image must be a JPG, JPEG, PNG, or WEBP file.');
    }

    $directory = __DIR__ . '/../uploads/products';
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Product upload directory is not writable.');
    }

    $filename = bin2hex(random_bytes(16)) . $allowedMimeTypes[$mimeType];
    $target = $directory . '/' . $filename;
    if (!cvcarts_process_uploaded_image($upload['tmp_name'], $mimeType, $target, 1600)) {
        throw new RuntimeException('The product image could not be saved.');
    }

    return '/uploads/products/' . $filename;
}

function cvcarts_store_product_images(array $uploads): array {
    if (!isset($uploads['name'])) {
        return [];
    }

    $names = is_array($uploads['name']) ? array_values($uploads['name']) : [$uploads['name']];
    if (count($names) > 5) {
        throw new RuntimeException('Choose no more than 5 product photos at a time.');
    }

    $fileFields = [];
    foreach (['type', 'tmp_name', 'error', 'size'] as $field) {
        if (!array_key_exists($field, $uploads)) {
            throw new RuntimeException('The selected product photos could not be uploaded.');
        }
        $fileFields[$field] = is_array($uploads[$field]) ? array_values($uploads[$field]) : [$uploads[$field]];
        if (count($fileFields[$field]) !== count($names)) {
            throw new RuntimeException('The selected product photos could not be uploaded.');
        }
    }

    $storedImages = [];
    foreach ($names as $index => $name) {
        $upload = [
            'name' => $name,
            'type' => $fileFields['type'][$index],
            'tmp_name' => $fileFields['tmp_name'][$index],
            'error' => (int)$fileFields['error'][$index],
            'size' => (int)$fileFields['size'][$index],
        ];
        if ($upload['error'] === UPLOAD_ERR_NO_FILE) {
            continue;
        }

        try {
            $storedImages[] = cvcarts_store_product_image($upload);
        } catch (RuntimeException $e) {
            foreach ($storedImages as $storedImage) {
                cvcarts_remove_product_image($storedImage);
            }
            throw $e;
        }
    }

    return $storedImages;
}

function cvcarts_append_product_images(PDO $db, int $productId, array $imageUrls): void {
    if (!$imageUrls) {
        return;
    }

    $orderQuery = $db->prepare('SELECT COALESCE(MAX(sort_order), -1) FROM product_images WHERE product_id = :product_id');
    $orderQuery->execute(['product_id' => $productId]);
    $sortOrder = (int)$orderQuery->fetchColumn() + 1;
    $insert = $db->prepare('INSERT INTO product_images (product_id, image_url, sort_order) VALUES (:product_id, :image_url, :sort_order)');
    foreach ($imageUrls as $imageUrl) {
        if (!is_string($imageUrl) || trim($imageUrl) === '') {
            continue;
        }
        $insert->execute([
            'product_id' => $productId,
            'image_url' => $imageUrl,
            'sort_order' => $sortOrder++,
        ]);
    }
}

function cvcarts_remove_product_image(?string $imageUrl): void {
    $path = trim((string)($imageUrl ?? ''));
    if (!preg_match('~^/uploads/products/[a-f0-9]{32}\.(?:jpg|png|webp)$~i', $path)) {
        return;
    }
    $filePath = __DIR__ . '/../' . ltrim($path, '/');
    if (is_file($filePath)) {
        @unlink($filePath);
    }
}

function cvcarts_store_profile_image(array $upload): string {
    if ((int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || !isset($upload['tmp_name'], $upload['size'])
        || !is_string($upload['tmp_name'])
        || !is_uploaded_file($upload['tmp_name'])
        || (int)$upload['size'] < 1
        || (int)$upload['size'] > 3584 * 1024) {
        throw new RuntimeException('Choose a valid profile image no larger than 3.5 MB (3584 KB).');
    }

    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
    $allowedMimeTypes = ['image/jpeg' => '.jpg', 'image/png' => '.png', 'image/webp' => '.webp'];
    $imageInfo = @getimagesize($upload['tmp_name']);
    if (!is_string($mimeType) || !isset($allowedMimeTypes[$mimeType])
        || !is_array($imageInfo) || !isset($imageInfo['mime']) || $imageInfo['mime'] !== $mimeType) {
        throw new RuntimeException('Profile image must be a JPG, PNG, or WEBP image.');
    }

    $directory = __DIR__ . '/../uploads/profile-photos';
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Profile image storage is not available. Please try again later.');
    }

    $filename = bin2hex(random_bytes(16)) . $allowedMimeTypes[$mimeType];
    if (!cvcarts_process_uploaded_image($upload['tmp_name'], $mimeType, $directory . '/' . $filename, 512)) {
        throw new RuntimeException('Your profile image could not be saved. Please try again.');
    }

    return '/uploads/profile-photos/' . $filename;
}

function cvcarts_profile_image_url(?string $imagePath): string {
    $path = trim((string)($imagePath ?? ''));
    if (preg_match('~^/uploads/profile-photos/[a-f0-9]{32}\.(?:jpg|png|webp)$~i', $path) !== 1) {
        return cvcarts_url('/assets/images/default-student-avatar.svg');
    }

    return cvcarts_url($path);
}

function cvcarts_remove_profile_image(?string $imagePath): void {
    $path = trim((string)($imagePath ?? ''));
    if (preg_match('~^/uploads/profile-photos/[a-f0-9]{32}\.(?:jpg|png|webp)$~i', $path) !== 1) {
        return;
    }

    $filePath = __DIR__ . '/../' . ltrim($path, '/');
    if (is_file($filePath) && !unlink($filePath)) {
        error_log('CVCarts could not remove a replaced profile image.');
    }
}

function cvcarts_user(): ?array {
    if (!isset($_SESSION['user_id'])) {
        return null;
    }

    $db = cvcarts_db();
    $stmt = $db->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $_SESSION['user_id']]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($user && !isset($_SESSION['auth_version'])) {
        unset($_SESSION['user_id'], $_SESSION['user_role']);
        return null;
    }
    if ($user && (int)$_SESSION['auth_version'] !== (int)$user['auth_version']) {
        unset($_SESSION['user_id'], $_SESSION['user_role'], $_SESSION['auth_version']);
        return null;
    }
    if ($user && ((int)$user['is_active'] !== 1 || $user['account_status'] !== 'active')) {
        unset($_SESSION['user_id'], $_SESSION['user_role'], $_SESSION['auth_version']);
        return null;
    }
    return $user ?: null;
}

function cvcarts_require_login(?string $role = null): void {
    header('X-Robots-Tag: noindex, nofollow');
    $user = cvcarts_user();
    if (!$user) {
        cvcarts_flash('error', 'Please log in to continue.');
        cvcarts_redirect(cvcarts_url('/index.php'));
    }

    if ($role && $user['role'] !== $role) {
        cvcarts_flash('error', 'You do not have permission to view that page.');
        cvcarts_redirect(cvcarts_url('/index.php'));
    }

    $currentScript = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $isAllowedDuringPasswordChange = preg_match('~/(?:admin/settings/index\.php|auth/logout\.php)$~', $currentScript) === 1;
    if ($user['role'] === 'admin' && (int)$user['must_change_password'] === 1 && !$isAllowedDuringPasswordChange) {
        cvcarts_flash('warning', 'Change the temporary admin password to continue.');
        cvcarts_redirect(cvcarts_url('/admin/settings/index.php?force=1'));
    }

    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
    $requestedWith = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    $isJsonRequest = str_contains($accept, 'application/json')
        || $requestedWith === 'xmlhttprequest';
    if (strpos($scriptName, '/api/') === false && !$isJsonRequest) {
        cvcarts_inactivity_bootstrap();
    }
}

function cvcarts_inactivity_bootstrap(): void {
    $csrf = cvcarts_csrf_token();
    $keepAliveUrl = cvcarts_h(cvcarts_url('/api/session/keepalive.php'));
    ?>
    <script>
        window.CVCARTS_SESSION_CONFIG = {
            keepAliveUrl: <?= json_encode($keepAliveUrl) ?>,
            csrfToken: <?= json_encode($csrf) ?>,
            warningSeconds: <?= CVCARTS_INACTIVITY_WARNING_SECONDS ?>,
            timeoutSeconds: <?= CVCARTS_INACTIVITY_SECONDS ?>
        };
    </script>
    <script src="<?= cvcarts_h(cvcarts_url('/assets/js/inactivity.js?v=' . filemtime(__DIR__ . '/../assets/js/inactivity.js'))) ?>" defer></script>
    <?php
}

function cvcarts_cart_count(): int {
    if (!isset($_SESSION['user_id'])) {
        return 0;
    }

    $db = cvcarts_db();
    $stmt = $db->prepare('SELECT SUM(quantity) AS total FROM cart_items WHERE user_id = :user_id');
    $stmt->execute(['user_id' => $_SESSION['user_id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return (int)($row['total'] ?? 0);
}

function cvcarts_order_reference(): string {
    return 'CC-' . strtoupper(bin2hex(random_bytes(4))) . '-' . date('Ymd');
}

function cvcarts_order_qr_nonce(): string {
    return bin2hex(random_bytes(16));
}

function cvcarts_order_qr_token(int $orderId, string $nonce): string {
    $appKey = cvcarts_env('APP_KEY');
    if ($orderId < 1 || !preg_match('/^[a-f0-9]{32}$/', $nonce)) {
        throw new InvalidArgumentException('A valid order ID and QR nonce are required.');
    }
    if (!is_string($appKey) || strlen($appKey) < 32) {
        throw new RuntimeException('APP_KEY must contain at least 32 characters to secure order QR codes.');
    }
    return hash_hmac('sha256', 'cvcarts-order-claim-v1:' . $orderId . ':' . $nonce, $appKey);
}

function cvcarts_order_qr_value(array $order): string {
    $legacyToken = strtolower(trim((string)($order['qr_token'] ?? '')));
    if (preg_match('/^[a-f0-9]{32}$/', $legacyToken)) {
        return $legacyToken;
    }
    return cvcarts_order_qr_token((int)($order['id'] ?? 0), (string)($order['qr_token_nonce'] ?? ''));
}

function cvcarts_order_qr_display_value(array $order): ?string {
    if (($order['payment_status'] ?? null) !== 'Paid' || ($order['order_status'] ?? null) === 'Cancelled') {
        return null;
    }

    $legacyToken = strtolower(trim((string)($order['qr_token'] ?? '')));
    if (preg_match('/^(?:[a-f0-9]{32}|[a-f0-9]{64})$/', $legacyToken)) {
        return $legacyToken;
    }

    $nonce = (string)($order['qr_token_nonce'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $nonce)) {
        return null;
    }

    $token = cvcarts_order_qr_token((int)($order['id'] ?? 0), $nonce);
    $tokenHash = $order['qr_token_hash'] ?? null;
    return is_string($tokenHash) && hash_equals($tokenHash, hash('sha256', $token)) ? $token : null;
}

function cvcarts_ensure_order_qr_token(PDO $db, int $orderId): void {
    $query = $db->prepare('SELECT id, payment_status, qr_token, qr_token_hash, qr_token_nonce FROM orders WHERE id = :id FOR UPDATE');
    $query->execute(['id' => $orderId]);
    $order = $query->fetch(PDO::FETCH_ASSOC);
    if (!$order || $order['payment_status'] !== 'Paid') {
        throw new RuntimeException('A paid order is required before issuing a claiming QR code.');
    }

    $legacyToken = strtolower(trim((string)($order['qr_token'] ?? '')));
    if (preg_match('/^[a-f0-9]{32}$/', $legacyToken)) {
        $legacyHash = hash('sha256', $legacyToken);
        if (!is_string($order['qr_token_hash']) || !hash_equals($order['qr_token_hash'], $legacyHash)) {
            $db->prepare('UPDATE orders SET qr_token_hash = :token_hash WHERE id = :id')
                ->execute(['token_hash' => $legacyHash, 'id' => $orderId]);
        }
        return;
    }

    $nonce = (string)($order['qr_token_nonce'] ?? '');
    if (preg_match('/^[a-f0-9]{32}$/', $nonce)) {
        $expectedHash = hash('sha256', cvcarts_order_qr_token($orderId, $nonce));
        if (is_string($order['qr_token_hash']) && hash_equals($order['qr_token_hash'], $expectedHash)) {
            return;
        }
    } else {
        $nonce = cvcarts_order_qr_nonce();
    }

    $token = cvcarts_order_qr_token($orderId, $nonce);
    $db->prepare('UPDATE orders SET qr_token_nonce = :nonce, qr_token_hash = :token_hash WHERE id = :id')
        ->execute(['nonce' => $nonce, 'token_hash' => hash('sha256', $token), 'id' => $orderId]);
}

function cvcarts_parse_price_value($value, ?float $default = null): float {
    if ($value === null && $default !== null) {
        return $default;
    }
    if (!is_string($value) && !is_int($value) && !is_float($value)) {
        throw new InvalidArgumentException('Enter a valid non-negative price with up to two decimal places.');
    }
    $rawPrice = trim((string)$value);
    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $rawPrice)) {
        throw new InvalidArgumentException('Enter a valid non-negative price with up to two decimal places.');
    }
    $price = (float)$rawPrice;
    if (!is_finite($price) || $price < 0 || $price > 99999999.99) {
        throw new InvalidArgumentException('Enter a valid non-negative price with up to two decimal places.');
    }
    return $price;
}

function cvcarts_parse_size_stock_list(string $input, ?float $defaultPrice = null): array {
    $input = trim($input);
    if ($input === '') {
        return [];
    }

    $entries = [];
    $seen = [];
    foreach (preg_split('/\R/u', $input) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (!preg_match('/^(.{1,50}?)\s*:\s*(\d+)(?:\s*:\s*(\d{1,8}(?:\.\d{1,2})?))?$/u', $line, $matches)) {
            throw new InvalidArgumentException('Enter each size on its own line as Size:Stock:Price.');
        }
        $size = trim($matches[1]);
        $stock = filter_var($matches[2], FILTER_VALIDATE_INT);
        $price = cvcarts_parse_price_value($matches[3] ?? null, $defaultPrice);
        $sizeKey = function_exists('mb_strtolower') ? mb_strtolower($size, 'UTF-8') : strtolower($size);
        if (!in_array(strtoupper($size), ['XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL'], true)
            || $stock === false || $stock < 0 || isset($seen[$sizeKey])) {
            throw new InvalidArgumentException('Sizes must use a standard size (XS, S, M, L, XL, XXL, or XXXL), be unique, and have non-negative whole-number stock.');
        }
        $seen[$sizeKey] = true;
        $entries[] = ['size' => $size, 'stock' => $stock, 'price' => $price];
        if (count($entries) > 40) {
            throw new InvalidArgumentException('A product may have no more than 40 sizes.');
        }
    }
    $sizeOrder = ['XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL'];
    usort($entries, static function (array $left, array $right) use ($sizeOrder): int {
        return array_search(strtoupper($left['size']), $sizeOrder, true)
            <=> array_search(strtoupper($right['size']), $sizeOrder, true);
    });
    return $entries;
}

function cvcarts_record_inventory_movement(PDO $db, int $productId, ?string $size, ?int $orderId, ?int $adminId, int $change, string $reason, ?int $componentId = null): void {
    if ($change === 0) {
        return;
    }
    $db->prepare('INSERT INTO inventory_movements (product_id, selected_size, order_id, admin_id, quantity_change, reason, component_id) VALUES (:product_id, :size, :order_id, :admin_id, :quantity_change, :reason, :component_id)')
        ->execute([
            'product_id' => $productId,
            'size' => $size,
            'order_id' => $orderId,
            'admin_id' => $adminId,
            'quantity_change' => $change,
            'reason' => $reason,
            'component_id' => $componentId,
        ]);
}

function cvcarts_parse_component_stock_list(string $input): array {
    $components = [];
    $seenComponents = [];
    foreach (preg_split('/\r\n|\r|\n/', trim($input)) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $parts = explode('|', $line, 2);
        $name = trim($parts[0]);
        $key = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        if ($name === '' || strlen($name) > 100 || isset($seenComponents[$key]) || count($components) >= 40 || count($parts) !== 2) {
            throw new InvalidArgumentException('Set components need unique names (up to 100 characters), followed by | and their stock configuration.');
        }
        $seenComponents[$key] = true;
        $configuration = trim($parts[1]);
        if (preg_match('/^stock\s*:\s*(\d+)$/i', $configuration, $match)) {
            $components[] = ['name' => $name, 'has_sizes' => false, 'stock' => (int)$match[1], 'sizes' => []];
            continue;
        }
        if ($configuration === '') {
            throw new InvalidArgumentException('Each component needs sizes and stock, or a stock:quantity entry.');
        }
        $sizes = [];
        $seenSizes = [];
        foreach (explode(',', $configuration) as $entry) {
            $sizeParts = explode(':', trim($entry), 2);
            $size = trim($sizeParts[0] ?? '');
            $stock = filter_var(trim($sizeParts[1] ?? ''), FILTER_VALIDATE_INT);
            $sizeKey = function_exists('mb_strtolower') ? mb_strtolower($size, 'UTF-8') : strtolower($size);
            if ($size === '' || strlen($size) > 50 || $stock === false || $stock < 0 || isset($seenSizes[$sizeKey]) || count($sizeParts) !== 2) {
                throw new InvalidArgumentException('Component sizes must be unique names with non-negative whole-number stock, formatted Size:quantity.');
            }
            $seenSizes[$sizeKey] = true;
            $sizes[] = ['size' => $size, 'stock' => $stock];
            if (count($sizes) > 40) {
                throw new InvalidArgumentException('A component may have no more than 40 sizes.');
            }
        }
        $components[] = ['name' => $name, 'has_sizes' => true, 'stock' => 0, 'sizes' => $sizes];
    }
    if (!$components) {
        throw new InvalidArgumentException('Add at least one component to the product set.');
    }
    return $components;
}

function cvcarts_parse_component_form_input($input, ?float $defaultPrice = null): array {
    if (!is_array($input) || !$input || count($input) > 40) {
        throw new InvalidArgumentException('Add between 1 and 40 components to the set.');
    }

    $components = [];
    $seenComponents = [];
    foreach ($input as $componentInput) {
        if (!is_array($componentInput)) {
            throw new InvalidArgumentException('Each set component needs a name and stock configuration.');
        }
        $name = is_string($componentInput['name'] ?? null) ? trim($componentInput['name']) : '';
        $key = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        if ($name === '' || strlen($name) > 100 || isset($seenComponents[$key])) {
            throw new InvalidArgumentException('Set component names must be unique and no longer than 100 characters.');
        }
        $seenComponents[$key] = true;
        $hasSizes = (string)($componentInput['has_sizes'] ?? '0') === '1';
        $componentPrice = cvcarts_parse_price_value(
            $componentInput['price'] ?? null,
            $defaultPrice !== null ? $defaultPrice / count($input) : null
        );
        if ($hasSizes) {
            $sizeInput = is_string($componentInput['sizes'] ?? null) ? $componentInput['sizes'] : '';
            $sizes = cvcarts_parse_size_stock_list($sizeInput, $componentPrice);
            if (!$sizes) {
                throw new InvalidArgumentException('Add at least one size and its stock for each size-enabled component.');
            }
            $components[] = ['name' => $name, 'has_sizes' => true, 'stock' => 0, 'price' => $componentPrice, 'sizes' => $sizes];
        } else {
            $stockInput = $componentInput['stock'] ?? '';
            $stock = filter_var(is_string($stockInput) || is_int($stockInput) ? (string)$stockInput : '', FILTER_VALIDATE_INT);
            if ($stock === false || $stock < 0) {
                throw new InvalidArgumentException('Enter a non-negative whole-number stock quantity for each component without sizes.');
            }
            $components[] = ['name' => $name, 'has_sizes' => false, 'stock' => $stock, 'price' => $componentPrice, 'sizes' => []];
        }
    }
    return $components;
}

function cvcarts_update_product_components(PDO $db, int $productId, array $components, int $adminId): void {
    $db->prepare('UPDATE product_components SET is_active = 0 WHERE product_id = :product_id')
        ->execute(['product_id' => $productId]);
    $componentStockTotals = [];
    foreach ($components as $component) {
        $find = $db->prepare('SELECT id, stock FROM product_components WHERE product_id = :product_id AND name = :name LIMIT 1 FOR UPDATE');
        $find->execute(['product_id' => $productId, 'name' => $component['name']]);
        $existing = $find->fetch(PDO::FETCH_ASSOC);
        $componentStock = $component['has_sizes']
            ? array_sum(array_column($component['sizes'], 'stock'))
            : (int)$component['stock'];
        if ($existing) {
            $componentId = (int)$existing['id'];
            $db->prepare('UPDATE product_components SET has_sizes = :has_sizes, stock = :stock, price = :price, is_active = 1 WHERE id = :id')
                ->execute(['has_sizes' => $component['has_sizes'] ? 1 : 0, 'stock' => $componentStock, 'price' => $component['price'], 'id' => $componentId]);
        } else {
            $db->prepare('INSERT INTO product_components (product_id, name, has_sizes, stock, price, is_active) VALUES (:product_id, :name, :has_sizes, :stock, :price, 1)')
                ->execute(['product_id' => $productId, 'name' => $component['name'], 'has_sizes' => $component['has_sizes'] ? 1 : 0, 'stock' => $componentStock, 'price' => $component['price']]);
            $componentId = (int)$db->lastInsertId();
        }
        $componentStockTotals[] = $componentStock;
        $db->prepare('UPDATE component_sizes SET is_active = 0 WHERE component_id = :component_id')
            ->execute(['component_id' => $componentId]);
        foreach ($component['sizes'] as $entry) {
            $sizeQuery = $db->prepare('SELECT id, stock FROM component_sizes WHERE component_id = :component_id AND size = :size LIMIT 1 FOR UPDATE');
            $sizeQuery->execute(['component_id' => $componentId, 'size' => $entry['size']]);
            $existingSize = $sizeQuery->fetch(PDO::FETCH_ASSOC);
            if ($existingSize) {
                $db->prepare('UPDATE component_sizes SET stock = :stock, price = :price, is_active = 1 WHERE id = :id')
                    ->execute(['stock' => $entry['stock'], 'price' => $entry['price'], 'id' => $existingSize['id']]);
            } else {
                $db->prepare('INSERT INTO component_sizes (component_id, size, stock, price, is_active) VALUES (:component_id, :size, :stock, :price, 1)')
                    ->execute(['component_id' => $componentId, 'size' => $entry['size'], 'stock' => $entry['stock'], 'price' => $entry['price']]);
            }
            cvcarts_record_inventory_movement($db, $productId, $entry['size'], null, $adminId, (int)$entry['stock'] - (int)($existingSize['stock'] ?? 0), $existingSize ? 'admin_adjustment' : 'initial_stock', $componentId);
        }
        if (!$component['has_sizes']) {
            cvcarts_record_inventory_movement($db, $productId, null, null, $adminId, $componentStock - (int)($existing['stock'] ?? 0), $existing ? 'admin_adjustment' : 'initial_stock', $componentId);
        }
    }
    $availableSetCount = min($componentStockTotals);
    $db->prepare('UPDATE products SET stock = :stock WHERE id = :id')
        ->execute(['stock' => $availableSetCount, 'id' => $productId]);
    cvcarts_sync_stock_notifications($db);
}

function cvcarts_component_selection_key(array $snapshot): string {
    $selection = [];
    foreach ($snapshot as $component) {
        if (!is_array($component) || !isset($component['component_id'])) {
            throw new InvalidArgumentException('The selected set components are invalid.');
        }
        $selection[] = [
            'component_id' => (int)$component['component_id'],
            'name' => (string)($component['name'] ?? ''),
            'has_sizes' => (bool)($component['has_sizes'] ?? false),
            'size' => (string)($component['size'] ?? ''),
        ];
    }
    return '@set:' . substr(hash('sha256', json_encode($selection, JSON_UNESCAPED_UNICODE)), 0, 44);
}

function cvcarts_validate_component_selection(PDO $db, int $productId, array $selection, int $quantity, bool $forUpdate = false): array {
    $componentQuery = $db->prepare('SELECT id, name, has_sizes, stock, price FROM product_components WHERE product_id = :product_id AND is_active = 1 ORDER BY id' . ($forUpdate ? ' FOR UPDATE' : ''));
    $componentQuery->execute(['product_id' => $productId]);
    $components = $componentQuery->fetchAll(PDO::FETCH_ASSOC);
    if (!$components) {
        throw new RuntimeException('This product set has no active components.');
    }

    $snapshot = [];
    foreach ($components as $component) {
        $componentId = (int)$component['id'];
        $size = isset($selection[(string)$componentId]) && is_string($selection[(string)$componentId])
            ? trim($selection[(string)$componentId])
            : '';
        $hasSizes = (int)$component['has_sizes'] === 1;
        if ($hasSizes) {
            if ($size === '') {
                throw new RuntimeException('Choose a size for ' . $component['name'] . '.');
            }
            $sizeQuery = $db->prepare("SELECT stock, price FROM component_sizes WHERE component_id = :component_id AND size = :size AND is_active = 1 AND UPPER(TRIM(size)) IN ('XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL')" . ($forUpdate ? ' FOR UPDATE' : ''));
            $sizeQuery->execute(['component_id' => $componentId, 'size' => $size]);
            $sizeRow = $sizeQuery->fetch(PDO::FETCH_ASSOC);
            if (!$sizeRow) {
                throw new RuntimeException('The selected size for ' . $component['name'] . ' is no longer available.');
            }
            $stock = $sizeRow['stock'];
            $unitPrice = (float)$sizeRow['price'];
        } else {
            $size = '';
            $stock = (int)$component['stock'];
            $unitPrice = (float)$component['price'];
        }
        if ((int)$stock < $quantity) {
            throw new RuntimeException('Not enough stock is available for ' . $component['name'] . ($size !== '' ? ' size ' . $size : '') . '.');
        }
        $snapshot[] = [
            'component_id' => $componentId,
            'name' => (string)$component['name'],
            'has_sizes' => $hasSizes,
            'size' => $size,
            'unit_price' => $unitPrice,
        ];
    }
    return $snapshot;
}

function cvcarts_status_class(string $status): string {
    static $map = [
        'active' => 'status-ready',
        'paid' => 'status-ready',
        'verified' => 'status-done',
        'completed' => 'status-done',
        'ready to claim' => 'status-info',
        'in transit' => 'status-info',
        'claimed' => 'status-done',
        'already received' => 'status-done',
        'pending' => 'status-pending',
        'unpaid' => 'status-pending',
        'pending verification' => 'status-pending',
        'payment verification' => 'status-pending',
        'pending_verification' => 'status-pending',
        'rejected' => 'status-unavailable',
        'payment rejected' => 'status-unavailable',
        'cancelled' => 'status-unavailable',
        'suspended' => 'status-unavailable',
        'out of stock' => 'status-alert',
        'archived' => 'status-unavailable',
        'low stock' => 'status-alert',
        'in stock' => 'status-ready',
    ];

    return $map[strtolower(trim($status))] ?? 'status-pending';
}

function cvcarts_status_badge(string $status): string {
    return '<span class="status ' . cvcarts_status_class($status) . '">' . cvcarts_h($status) . '</span>';
}

function cvcarts_low_stock_alerts(PDO $db): array {
    $query = $db->query(
        "SELECT p.name AS product_name, p.barcode AS barcode, NULL AS size, p.stock AS stock
         FROM products p
         WHERE p.is_active = 1 AND p.has_sizes = 0 AND p.stock < 10
         UNION ALL
         SELECT p.name AS product_name, p.barcode AS barcode, ps.size AS size, ps.stock AS stock
         FROM product_sizes ps
         INNER JOIN products p ON p.id = ps.product_id
         WHERE p.is_active = 1 AND ps.is_active = 1 AND ps.stock < 10
         ORDER BY stock ASC, product_name ASC"
    );

    return array_map(static function (array $row): array {
        $row['label'] = trim(($row['product_name'] ?? '') . (isset($row['size']) && $row['size'] !== null ? ' - ' . $row['size'] : ''));
        return $row;
    }, $query->fetchAll(PDO::FETCH_ASSOC));
}

function cvcarts_sales_series(PDO $db, string $period): array {
    $period = in_array($period, ['week', 'month', 'year'], true) ? $period : 'month';
    $buckets = [];
    $labels = [];

    if ($period === 'week') {
        for ($index = 6; $index >= 0; $index--) {
            $day = new DateTimeImmutable('-' . $index . ' days');
            $key = $day->format('Y-m-d');
            $buckets[$key] = 0.0;
            $labels[$key] = $day->format('D');
        }
        $sql = "SELECT DATE(created_at) AS bucket, COALESCE(SUM(total_amount), 0) AS amount
                FROM orders
                WHERE payment_status = 'Paid' AND order_status <> 'Cancelled'
                  AND created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
                GROUP BY DATE(created_at)";
    } else {
        $months = $period === 'year' ? 12 : 6;
        for ($index = $months - 1; $index >= 0; $index--) {
            $month = new DateTimeImmutable('first day of this month -' . $index . ' months');
            $key = $month->format('Y-m');
            $buckets[$key] = 0.0;
            $labels[$key] = $month->format('M');
        }
        $sql = "SELECT DATE_FORMAT(created_at, '%Y-%m') AS bucket, COALESCE(SUM(total_amount), 0) AS amount
                FROM orders
                WHERE payment_status = 'Paid' AND order_status <> 'Cancelled'
                  AND created_at >= DATE_SUB(CURDATE(), INTERVAL " . $months . " MONTH)
                GROUP BY YEAR(created_at), MONTH(created_at)";
    }

    foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = (string)$row['bucket'];
        if (array_key_exists($key, $buckets)) {
            $buckets[$key] = (float)$row['amount'];
        }
    }

    $seriesLabels = [];
    $seriesValues = [];
    $total = 0.0;
    foreach ($buckets as $key => $amount) {
        $seriesLabels[] = $labels[$key];
        $seriesValues[] = round($amount, 2);
        $total += $amount;
    }

    return [
        'period' => $period,
        'labels' => $seriesLabels,
        'values' => $seriesValues,
        'total' => round($total, 2),
    ];
}

function cvcarts_update_product_inventory(PDO $db, int $productId, bool $hasSizes, int $regularStock, array $sizes, int $adminId): void {
    if ($hasSizes && !$sizes) {
        throw new InvalidArgumentException('Add at least one size and its stock for a sized product.');
    }

    $productQuery = $db->prepare('SELECT stock FROM products WHERE id = :id FOR UPDATE');
    $productQuery->execute(['id' => $productId]);
    $currentStock = $productQuery->fetchColumn();
    if ($currentStock === false) {
        throw new RuntimeException('The product no longer exists.');
    }

    if (!$hasSizes) {
        $db->prepare('UPDATE product_sizes SET is_active = 0 WHERE product_id = :product_id')
            ->execute(['product_id' => $productId]);
        $db->prepare('UPDATE products SET has_sizes = 0, stock = :stock WHERE id = :id')
            ->execute(['stock' => $regularStock, 'id' => $productId]);
        cvcarts_record_inventory_movement($db, $productId, null, null, $adminId, $regularStock - (int)$currentStock, 'admin_adjustment');
        $nameQuery = $db->prepare('SELECT name FROM products WHERE id = :id');
        $nameQuery->execute(['id' => $productId]);
        $productName = (string)$nameQuery->fetchColumn();
        $change = $regularStock - (int)$currentStock;
        if ($change !== 0) {
            cvcarts_add_admin_notification($db, 'Inventory Updated', $productName . ' stock was adjusted by ' . ($change > 0 ? '+' : '') . $change . ' to ' . $regularStock . ' remaining.');
        }
        cvcarts_sync_stock_notifications($db);
        return;
    }

    $db->prepare('UPDATE product_sizes SET is_active = 0 WHERE product_id = :product_id')
        ->execute(['product_id' => $productId]);
    foreach ($sizes as $entry) {
        $sizeQuery = $db->prepare('SELECT id, stock FROM product_sizes WHERE product_id = :product_id AND size = :size LIMIT 1 FOR UPDATE');
        $sizeQuery->execute(['product_id' => $productId, 'size' => $entry['size']]);
        $existing = $sizeQuery->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            $db->prepare('UPDATE product_sizes SET stock = :stock, price = :price, is_active = 1 WHERE id = :id')
                ->execute(['stock' => $entry['stock'], 'price' => $entry['price'], 'id' => $existing['id']]);
            cvcarts_record_inventory_movement(
                $db,
                $productId,
                $entry['size'],
                null,
                $adminId,
                (int)$entry['stock'] - (int)$existing['stock'],
                'admin_adjustment'
            );
        } else {
            $db->prepare('INSERT INTO product_sizes (product_id, size, stock, price, is_active) VALUES (:product_id, :size, :stock, :price, 1)')
                ->execute(['product_id' => $productId, 'size' => $entry['size'], 'stock' => $entry['stock'], 'price' => $entry['price']]);
            cvcarts_record_inventory_movement($db, $productId, $entry['size'], null, $adminId, (int)$entry['stock'], 'initial_stock');
        }
    }

    $db->prepare('UPDATE products SET has_sizes = 1, stock = (SELECT COALESCE(SUM(stock), 0) FROM product_sizes WHERE product_id = :size_product_id AND is_active = 1) WHERE id = :product_id')
        ->execute(['size_product_id' => $productId, 'product_id' => $productId]);
    $nameQuery = $db->prepare('SELECT name FROM products WHERE id = :id');
    $nameQuery->execute(['id' => $productId]);
    $productName = (string)$nameQuery->fetchColumn();
    $stockQuery = $db->prepare('SELECT COALESCE(SUM(stock), 0) FROM product_sizes WHERE product_id = :product_id AND is_active = 1');
    $stockQuery->execute(['product_id' => $productId]);
    cvcarts_add_admin_notification($db, 'Inventory Updated', $productName . ' size inventory was adjusted; total stock is now ' . (int)$stockQuery->fetchColumn() . ' remaining.');
    cvcarts_sync_stock_notifications($db);
}
