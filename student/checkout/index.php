<?php
require __DIR__ . '/../../includes/auth.php';
cvcarts_require_login('student');
$db = cvcarts_db();
$user = cvcarts_user();
$paymentProofMaxBytes = cvcarts_payment_proof_max_bytes();
$paymentProofMaxSizeLabel = rtrim(rtrim(number_format($paymentProofMaxBytes / (1024 * 1024), 1, '.', ''), '0'), '.');
$checkoutCssPath = __DIR__ . '/../../assets/css/student/checkout.css';
$checkoutJsPath = __DIR__ . '/../../assets/js/student/checkout.js';
$checkoutCssVersion = hash_file('sha256', $checkoutCssPath);
$checkoutJsVersion = hash_file('sha256', $checkoutJsPath);
if (!is_string($checkoutCssVersion) || !is_string($checkoutJsVersion)) {
    throw new RuntimeException('Checkout assets could not be versioned.');
}
$checkoutOldInput = is_array($_SESSION['checkout_old_input'] ?? null) ? $_SESSION['checkout_old_input'] : [];
$paymentMethods = cvcarts_payment_method_types();
$paymentDetails = [
    'GCash' => [
        'account' => trim(cvcarts_env('GCASH_ACCOUNT_NAME')),
        'number' => trim(cvcarts_env('GCASH_ACCOUNT_NUMBER')),
        'qr' => trim(cvcarts_env('GCASH_QR_URL')),
    ],
    'Maya' => [
        'account' => trim(cvcarts_env('MAYA_ACCOUNT_NAME')),
        'number' => trim(cvcarts_env('MAYA_ACCOUNT_NUMBER')),
        'qr' => trim(cvcarts_env('MAYA_QR_URL')),
    ],
    'Bank Transfer' => [
        'bank' => trim(cvcarts_env('BANK_NAME')),
        'account' => trim(cvcarts_env('BANK_ACCOUNT_NAME')),
        'number' => trim(cvcarts_env('BANK_ACCOUNT_NUMBER')),
    ],
];
$selectedPaymentMethod = $checkoutOldInput['payment_method'] ?? 'Cash';
if (!array_key_exists($selectedPaymentMethod, $paymentMethods)) {
    $selectedPaymentMethod = 'Cash';
}
$isOnlinePayment = cvcarts_is_online_payment_method($selectedPaymentMethod);
unset($_SESSION['checkout_old_input']);
$rememberCheckoutInput = static function (): void {
    $methods = cvcarts_payment_method_types();
    $method = is_string($_POST['payment_method'] ?? null) ? $_POST['payment_method'] : '';
    $reference = cvcarts_is_online_payment_method($method) && is_string($_POST['transaction_reference'] ?? null)
        ? trim($_POST['transaction_reference'])
        : '';
    $_SESSION['checkout_old_input'] = [
        'payment_method' => array_key_exists($method, $methods) ? $method : 'Cash',
        'transaction_reference' => substr($reference, 0, 150),
    ];
};

$isBuyNow = (($_GET['buy_now'] ?? '') === '1')
    || ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['buy_now_checkout'] ?? '') === '1');
$selectedCartItemIds = [];
if ($isBuyNow) {
    unset($_SESSION['checkout_cart_item_ids']);
    $buyNow = $_SESSION['buy_now'] ?? null;
    if (!is_array($buyNow) || (int)($_SESSION['buy_now_expires_at'] ?? 0) < time()) {
        unset($_SESSION['buy_now'], $_SESSION['buy_now_expires_at']);
        cvcarts_flash('error', 'Your Buy Now session expired. Please select the product again.');
        cvcarts_redirect(cvcarts_url('/student/shop/index.php'));
    }
    $directProduct = $db->prepare("SELECT p.id AS product_id, p.name, COALESCE((SELECT ps.price FROM product_sizes ps WHERE ps.product_id = p.id AND ps.size = :price_size AND ps.is_active = 1 AND UPPER(TRIM(ps.size)) IN ('XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL') LIMIT 1), p.price) AS price, p.stock, p.has_sizes, p.product_type, p.is_active, (SELECT ps.stock FROM product_sizes ps WHERE ps.product_id = p.id AND ps.size = :stock_size AND ps.is_active = 1 AND UPPER(TRIM(ps.size)) IN ('XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL') LIMIT 1) AS selected_size_stock FROM products p WHERE p.id = :id AND p.is_active = 1 LIMIT 1");
    $directProduct->execute(['id' => (int)$buyNow['product_id'], 'price_size' => (string)($buyNow['size'] ?? ''), 'stock_size' => (string)($buyNow['size'] ?? '')]);
    $product = $directProduct->fetch(PDO::FETCH_ASSOC);
    $items = $product ? [[
        'id' => 0,
        'product_id' => (int)$product['product_id'],
        'name' => $product['name'],
        'price' => $product['price'],
        'stock' => $product['stock'],
        'has_sizes' => $product['has_sizes'],
        'product_type' => $product['product_type'],
        'is_active' => $product['is_active'],
        'selected_size_stock' => $product['selected_size_stock'],
        'selected_size' => (string)($buyNow['size'] ?? ''),
        'selected_components' => json_encode($buyNow['components'] ?? [], JSON_UNESCAPED_UNICODE),
        'quantity' => (int)($buyNow['quantity'] ?? 0),
    ]] : [];
} else {
    $storedIds = $_SESSION['checkout_cart_item_ids'] ?? null;
    if (!is_array($storedIds) || !$storedIds) {
        unset($_SESSION['checkout_cart_item_ids']);
        cvcarts_flash('error', 'Select the cart items you want to check out.');
        cvcarts_redirect(cvcarts_url('/student/cart/index.php'));
    }

    foreach ($storedIds as $storedId) {
        $validatedId = filter_var($storedId, FILTER_VALIDATE_INT);
        if ($validatedId === false || $validatedId < 1) {
            unset($_SESSION['checkout_cart_item_ids']);
            cvcarts_flash('error', 'Your selected cart items are invalid. Please select them again.');
            cvcarts_redirect(cvcarts_url('/student/cart/index.php'));
        }
        $selectedCartItemIds[] = (int)$validatedId;
    }
    $selectedCartItemIds = array_values(array_unique($selectedCartItemIds));
    if (!$selectedCartItemIds) {
        unset($_SESSION['checkout_cart_item_ids']);
        cvcarts_flash('error', 'Select the cart items you want to check out.');
        cvcarts_redirect(cvcarts_url('/student/cart/index.php'));
    }

    $placeholders = [];
    $params = ['user_id' => (int)$user['id']];
    foreach ($selectedCartItemIds as $index => $selectedId) {
        $key = 'item_' . $index;
        $placeholders[] = ':' . $key;
        $params[$key] = $selectedId;
    }
    $stmt = $db->prepare(
        "SELECT ci.*, p.name, COALESCE((SELECT ps.price FROM product_sizes ps WHERE ps.product_id = p.id AND ps.size = ci.selected_size AND ps.is_active = 1 AND UPPER(TRIM(ps.size)) IN ('XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL') LIMIT 1), p.price) AS price, p.stock, p.has_sizes, p.product_type, p.is_active, (SELECT ps.stock FROM product_sizes ps WHERE ps.product_id = p.id AND ps.size = ci.selected_size AND ps.is_active = 1 AND UPPER(TRIM(ps.size)) IN ('XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL') LIMIT 1) AS selected_size_stock FROM cart_items ci INNER JOIN products p ON p.id = ci.product_id WHERE ci.user_id = :user_id AND ci.id IN (" . implode(', ', $placeholders) . ') ORDER BY ci.created_at DESC'
    );
    $stmt->execute($params);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($items) !== count($selectedCartItemIds)) {
        unset($_SESSION['checkout_cart_item_ids']);
        cvcarts_flash('error', 'One or more selected items changed in your cart. Please select your items again.');
        cvcarts_redirect(cvcarts_url('/student/cart/index.php'));
    }
}
$checkoutUrl = cvcarts_url('/student/checkout/index.php' . ($isBuyNow ? '?buy_now=1' : ''));
$total = 0.0;
$unavailableItems = [];
$unavailableItemIndexes = [];
foreach ($items as $index => $item) {
    $availableStock = (int)$item['stock'];
    if (($item['product_type'] ?? 'individual') === 'set') {
        $snapshot = json_decode((string)($item['selected_components'] ?? ''), true);
        $selection = [];
        if (is_array($snapshot)) {
            foreach ($snapshot as $component) {
                if (is_array($component) && isset($component['component_id'])) {
                    $selection[(string)$component['component_id']] = (string)($component['size'] ?? '');
                }
            }
        }
        try {
            $snapshot = cvcarts_validate_component_selection($db, (int)$item['product_id'], $selection, 0);
            $items[$index]['price'] = array_sum(array_column($snapshot, 'unit_price'));
            $items[$index]['selected_components'] = json_encode($snapshot, JSON_UNESCAPED_UNICODE);
            cvcarts_validate_component_selection($db, (int)$item['product_id'], $selection, (int)$item['quantity']);
        } catch (RuntimeException $e) {
            $availableStock = 0;
        }
    } elseif ((int)$item['has_sizes'] === 1) {
        $availableStock = $item['selected_size_stock'] === null ? 0 : (int)$item['selected_size_stock'];
    }
    $total += (float)$items[$index]['price'] * (int)$item['quantity'];
    if ((int)$item['is_active'] !== 1 || $availableStock < (int)$item['quantity']) {
        $unavailableItems[] = $item['name'];
        $unavailableItemIndexes[] = $index;
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_checkout'])) {
    cvcarts_require_csrf();
    if (!$items) {
        cvcarts_flash('error', 'Your cart is empty.');
        cvcarts_redirect($isBuyNow ? cvcarts_url('/student/shop/index.php') : cvcarts_url('/student/cart/index.php'));
    }
    $paymentMethod = is_string($_POST['payment_method'] ?? null) ? $_POST['payment_method'] : '';
    $paymentReference = is_string($_POST['transaction_reference'] ?? null) ? trim($_POST['transaction_reference']) : '';
    $validPaymentMethods = cvcarts_payment_method_types();
    if (!array_key_exists($paymentMethod, $validPaymentMethods)) {
        $rememberCheckoutInput();
        cvcarts_flash('error', 'Choose a supported payment method.');
        cvcarts_redirect($checkoutUrl);
    }
    $isCash = cvcarts_is_cash_payment_method($paymentMethod);
    if ($isCash) {
        $paymentReference = '';
    }
    $proofFileName = null;
    $proofTarget = null;
    if (!$isCash) {
        $upload = $_FILES['payment_proof'] ?? null;
        if ($paymentReference === '' || strlen($paymentReference) > 150 || !is_array($upload)) {
            $rememberCheckoutInput();
            cvcarts_flash('error', 'Online payments require a transaction reference and payment proof.');
            cvcarts_redirect($checkoutUrl);
        }
        try {
            $proofFileName = cvcarts_store_payment_proof($upload);
        } catch (RuntimeException $e) {
            $rememberCheckoutInput();
            cvcarts_flash('error', $e->getMessage());
            cvcarts_redirect($checkoutUrl);
        }
        $proofTarget = __DIR__ . '/../../uploads/payment-proofs/' . $proofFileName;
    }

    $orderReference = cvcarts_order_reference();
    $paymentStatus = $isCash ? 'Unpaid' : 'Pending Verification';
    $orderStatus = $isCash ? 'Pending' : 'Payment Verification';

    $db->beginTransaction();
    try {
        $lockedPrices = [];
        $lockedSizes = [];
        $lockedComponents = [];
        $checkoutTotal = 0.0;
        foreach ($items as $index => $item) {
            $lockedComponents[$index] = [];
            if ((int)$item['quantity'] < 1) {
                throw new RuntimeException('Cart quantities must be at least one.');
            }
            $product = $db->prepare('SELECT stock, price, is_active, has_sizes, product_type FROM products WHERE id = :id FOR UPDATE');
            $product->execute(['id' => $item['product_id']]);
            $lockedProduct = $product->fetch(PDO::FETCH_ASSOC);
            if (!$lockedProduct || (int)$lockedProduct['is_active'] !== 1) {
                throw new RuntimeException('One or more products are no longer available.');
            }
            if ($lockedProduct['product_type'] === 'set') {
                $storedComponents = json_decode((string)($item['selected_components'] ?? ''), true);
                $componentSelection = [];
                if (is_array($storedComponents)) {
                    foreach ($storedComponents as $component) {
                        if (is_array($component) && isset($component['component_id'])) {
                            $componentSelection[(string)$component['component_id']] = (string)($component['size'] ?? '');
                        }
                    }
                }
                $snapshot = cvcarts_validate_component_selection($db, (int)$item['product_id'], $componentSelection, (int)$item['quantity'], true);
                foreach ($snapshot as $component) {
                    if ($component['has_sizes']) {
                        $db->prepare('UPDATE component_sizes SET stock = stock - :quantity WHERE component_id = :component_id AND size = :size AND is_active = 1')
                            ->execute(['quantity' => $item['quantity'], 'component_id' => $component['component_id'], 'size' => $component['size']]);
                    } else {
                        $db->prepare('UPDATE product_components SET stock = stock - :quantity WHERE id = :id AND is_active = 1')
                            ->execute(['quantity' => $item['quantity'], 'id' => $component['component_id']]);
                    }
                    $db->prepare('UPDATE product_components SET stock = CASE WHEN has_sizes = 1 THEN (SELECT COALESCE(SUM(stock), 0) FROM component_sizes WHERE component_id = :size_component_id AND is_active = 1) ELSE stock END WHERE id = :component_id')
                        ->execute(['size_component_id' => $component['component_id'], 'component_id' => $component['component_id']]);
                }
                $lockedComponents[$index] = $snapshot;
                $lockedSizes[$index] = '';
                $lockedPrices[$index] = array_sum(array_column($snapshot, 'unit_price'));
            } elseif ((int)$lockedProduct['has_sizes'] === 1) {
                $sizeQuery = $db->prepare("SELECT id, stock, price FROM product_sizes WHERE product_id = :product_id AND size = :size AND is_active = 1 AND UPPER(TRIM(size)) IN ('XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL') FOR UPDATE");
                $sizeQuery->execute(['product_id' => $item['product_id'], 'size' => $item['selected_size']]);
                $sizeRow = $sizeQuery->fetch(PDO::FETCH_ASSOC);
                if (!$sizeRow || (int)$sizeRow['stock'] < (int)$item['quantity']) {
                    throw new RuntimeException('A selected size is no longer available in the requested quantity.');
                }
                $lockedSizes[$index] = (string)$item['selected_size'];
                $lockedPrices[$index] = (float)$sizeRow['price'];
                $db->prepare('UPDATE product_sizes SET stock = stock - :quantity WHERE id = :id')
                    ->execute(['quantity' => $item['quantity'], 'id' => $sizeRow['id']]);
            } elseif ((int)$lockedProduct['stock'] < (int)$item['quantity']) {
                throw new RuntimeException('One or more cart quantities are no longer available.');
            } else {
                $lockedSizes[$index] = '';
                $lockedPrices[$index] = (float)$lockedProduct['price'];
            }
            $checkoutTotal += $lockedPrices[$index] * (int)$item['quantity'];
        }
        $total = $checkoutTotal;
        $insert = $db->prepare('INSERT INTO orders (user_id, reference_number, total_amount, payment_method, payment_status, order_status, payment_reference, payment_proof_path) VALUES (:user_id, :reference_number, :total_amount, :payment_method, :payment_status, :order_status, :payment_reference, :payment_proof_path)');
        $insert->execute([
            'user_id' => $user['id'], 'reference_number' => $orderReference, 'total_amount' => $total,
            'payment_method' => $paymentMethod, 'payment_status' => $paymentStatus, 'order_status' => $orderStatus,
            'payment_reference' => $paymentReference ?: null, 'payment_proof_path' => $proofFileName,
        ]);
        $orderId = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO payments (order_id, payment_method, amount, status, transaction_reference, proof_path, submitted_at) VALUES (:order_id, :method, :amount, :status, :reference, :proof_path, NOW())')
            ->execute([
                'order_id' => $orderId,
                'method' => $paymentMethod,
                'amount' => $total,
                'status' => $paymentStatus,
                'reference' => $paymentReference !== '' ? $paymentReference : null,
                'proof_path' => $proofFileName,
            ]);
        $db->prepare('INSERT INTO order_status_history (order_id, old_status, new_status, changed_by_user_id, reason) VALUES (:order_id, NULL, :new_status, :user_id, :reason)')
            ->execute([
                'order_id' => $orderId, 'new_status' => $orderStatus, 'user_id' => $user['id'],
                'reason' => 'Order placed by student.',
            ]);
        foreach ($items as $index => $item) {
            $db->prepare('INSERT INTO order_items (order_id, product_id, quantity, selected_size, selected_components, unit_price) VALUES (:order_id, :product_id, :quantity, :selected_size, :selected_components, :unit_price)')->execute([
                'order_id' => $orderId, 'product_id' => $item['product_id'], 'quantity' => $item['quantity'],
                'selected_size' => $lockedSizes[$index] !== '' ? $lockedSizes[$index] : null,
                'selected_components' => $lockedComponents[$index] ? json_encode($lockedComponents[$index], JSON_UNESCAPED_UNICODE) : null,
                'unit_price' => $lockedPrices[$index],
            ]);
            if (($item['product_type'] ?? 'individual') === 'set') {
                $db->prepare('UPDATE products SET stock = COALESCE((SELECT MIN(pc.stock) FROM product_components pc WHERE pc.product_id = :product_id AND pc.is_active = 1), 0) WHERE id = :id')
                    ->execute(['product_id' => $item['product_id'], 'id' => $item['product_id']]);
            } elseif ((int)$item['has_sizes'] === 1) {
                $db->prepare('UPDATE products SET stock = (SELECT COALESCE(SUM(stock), 0) FROM product_sizes WHERE product_id = :size_product_id AND is_active = 1) WHERE id = :product_id')
                    ->execute(['size_product_id' => $item['product_id'], 'product_id' => $item['product_id']]);
            } else {
                $db->prepare('UPDATE products SET stock = stock - :quantity WHERE id = :id')
                    ->execute(['quantity' => $item['quantity'], 'id' => $item['product_id']]);
            }
            if (!$lockedComponents[$index]) {
                cvcarts_record_inventory_movement($db, (int)$item['product_id'], $lockedSizes[$index] ?: null, $orderId, null, -(int)$item['quantity'], 'order_placed');
            }
            if ($lockedComponents[$index]) {
                foreach ($lockedComponents[$index] as $component) {
                    cvcarts_record_inventory_movement(
                        $db,
                        (int)$item['product_id'],
                        $component['size'] !== '' ? $component['size'] : null,
                        $orderId,
                        null,
                        -(int)$item['quantity'],
                        'order_placed',
                        (int)$component['component_id']
                    );
                }
            }
        }
        if (!$isBuyNow) {
            $deleteParams = ['user_id' => (int)$user['id']];
            $deletePlaceholders = [];
            foreach ($selectedCartItemIds as $index => $selectedId) {
                $key = 'item_' . $index;
                $deletePlaceholders[] = ':' . $key;
                $deleteParams[$key] = $selectedId;
            }
            $db->prepare(
                'DELETE FROM cart_items WHERE user_id = :user_id AND id IN (' . implode(', ', $deletePlaceholders) . ')'
            )->execute($deleteParams);
            cvcarts_emit_realtime_event($db, 'cart.updated', 'student', (int)$user['id']);
            unset($_SESSION['checkout_cart_item_ids']);
        }
        $db->prepare('INSERT INTO notifications (user_id, title, message, related_order_id) VALUES (:user_id, :title, :message, :order_id)')->execute([
            'user_id' => $user['id'], 'title' => 'Order placed', 'message' => 'Your order ' . $orderReference . ' has been created.', 'order_id' => $orderId,
        ]);
        cvcarts_emit_realtime_event($db, 'notifications.updated', 'student', (int)$user['id']);
        cvcarts_add_admin_notification($db, 'New Order', 'A new order ' . $orderReference . ' was placed. Review it in Order Status.', $orderId);
        cvcarts_sync_stock_notifications($db);
        cvcarts_emit_realtime_event($db, 'order.created', 'admin');
        cvcarts_emit_realtime_event($db, 'order.updated', 'student', (int)$user['id']);
        cvcarts_emit_realtime_event($db, 'catalog.updated', 'public');
        $db->commit();
        if ($isBuyNow) {
            unset($_SESSION['buy_now'], $_SESSION['buy_now_expires_at']);
        }
        cvcarts_flash('success', 'Checkout successful. Order reference: ' . $orderReference . '.');
        cvcarts_redirect(cvcarts_url('/student/receipt.php?order_id=' . $orderId . '&type=claiming'));
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($proofTarget !== null && is_file($proofTarget)) {
            unlink($proofTarget);
        }
        $rememberCheckoutInput();
        cvcarts_flash('error', $e instanceof RuntimeException ? $e->getMessage() : 'Checkout could not be completed. Please try again.');
        cvcarts_redirect($checkoutUrl);
    }
}
$flashes = cvcarts_get_flash();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?= cvcarts_favicon_tags() ?>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CVCarts | Checkout</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" integrity="sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+" crossorigin="anonymous">
    <link rel="stylesheet" href="<?php echo cvcarts_h(cvcarts_url('/assets/css/shared/shared.css?v=' . filemtime(__DIR__ . '/../../assets/css/shared/shared.css'))); ?>">
    <link rel="stylesheet" href="<?php echo cvcarts_h(cvcarts_url('/assets/css/student/checkout.css?v=' . $checkoutCssVersion)); ?>">
</head>
<body>
    <div class="top-strip">CVCarts - Your Essentials, Just a Cart Away.</div>
    <header class="top-header">
        <a class="header-brand" href="<?php echo cvcarts_h(cvcarts_url('/student/shop/index.php')); ?>"><img src="<?php echo cvcarts_h(cvcarts_url('/assets/images/logo.png')); ?>" alt="CVCarts Logo" class="header-logo"></a>
        <div class="header-actions"><a class="header-icon" href="<?php echo cvcarts_h(cvcarts_url('/student/notifications/index.php')); ?>" aria-label="Notifications" title="Notifications"><i class="bi bi-bell" aria-hidden="true"></i></a><?php echo cvcarts_student_profile_menu($user); ?><a class="header-logout" href="<?php echo cvcarts_h(cvcarts_url('/auth/logout.php')); ?>" title="Log out"><i class="bi bi-box-arrow-right" aria-hidden="true"></i><span>Log Out</span></a></div>
    </header>
    <div class="app-layout">
        <aside class="sidebar">
            <nav class="sidebar-nav">
                <a href="<?php echo cvcarts_h(cvcarts_url('/student/cart/index.php')); ?>" class="active" aria-current="page"><span class="nav-icon" aria-hidden="true"><i class="bi bi-cart3"></i></span> My Cart</a>
                <a href="<?php echo cvcarts_h(cvcarts_url('/student/shop/index.php')); ?>"><span class="nav-icon" aria-hidden="true"><i class="bi bi-bag"></i></span> Shop</a>
                <a href="<?php echo cvcarts_h(cvcarts_url('/student/order-status/index.php')); ?>"><span class="nav-icon" aria-hidden="true"><i class="bi bi-clipboard-check"></i></span> Order Status</a>
                <a href="<?php echo cvcarts_h(cvcarts_url('/student/notifications/index.php')); ?>"><span class="nav-icon" aria-hidden="true"><i class="bi bi-bell"></i></span> Notifications</a>
                <a href="<?php echo cvcarts_h(cvcarts_url('/student/order-history/index.php')); ?>"><span class="nav-icon" aria-hidden="true"><i class="bi bi-clock-history"></i></span> Order History</a>
                <a href="<?php echo cvcarts_h(cvcarts_url('/student/settings/index.php')); ?>"><span class="nav-icon" aria-hidden="true"><i class="bi bi-gear"></i></span> Settings</a>
            </nav>
        </aside>
        <main class="main-content">
            <div class="page-heading"><div><h1>Checkout</h1><p><?php echo $isBuyNow ? 'Complete your selected purchase.' : 'Confirm your order and payment method.'; ?></p></div><a href="<?php echo cvcarts_h($isBuyNow ? cvcarts_url('/student/shop/index.php') : cvcarts_url('/student/cart/index.php')); ?>" class="btn"><?php echo $isBuyNow ? 'Back to Shop' : 'Back to Cart'; ?></a></div>
            <?php foreach ($flashes as $flash): ?><div class="flash-message <?php echo $flash['type'] === 'error' ? 'error' : ($flash['type'] === 'warning' ? 'warning' : ''); ?>" data-app-alert="true" data-alert-type="<?php echo cvcarts_h($flash['type']); ?>" data-alert-title="<?php echo $flash['type'] === 'error' ? 'Something Went Wrong' : ($flash['type'] === 'warning' ? 'Please Note' : 'Order Placed'); ?>" role="status"><?php echo cvcarts_h($flash['message']); ?></div><?php endforeach; ?>
            <?php if (!$items): ?>
                <section class="panel"><p><?php echo $isBuyNow ? 'This product is no longer available.' : 'Your cart is empty.'; ?></p><a class="btn" href="<?php echo cvcarts_h(cvcarts_url('/student/shop/index.php')); ?>">Visit Shop</a></section>
            <?php else: ?>
                <section class="checkout-grid">
                    <article class="panel wide-panel">
                        <div class="panel-heading"><h2>Order Summary</h2></div>
                        <div class="table-wrapper">
                            <table class="checkout-summary-table">
                                <thead><tr><th>Product</th><th>Size / Components</th><th>Quantity</th><th>Unit Price</th><th>Subtotal</th></tr></thead>
                                <tbody>
                                    <?php foreach ($items as $itemIndex => $item): ?>
                                        <?php
                                        $itemUnavailable = in_array($itemIndex, $unavailableItemIndexes, true);
                                        ?>
                                        <tr>
                                            <td data-label="Product"><?php echo cvcarts_h($item['name']); ?><?php if ($itemUnavailable): ?><br><small class="status status-unavailable">Not enough stock to check out</small><?php endif; ?></td>
                                            <td data-label="Size / Components">
                                                <?php if (($item['product_type'] ?? 'individual') === 'set'): ?>
                                                    <?php foreach (json_decode((string)($item['selected_components'] ?? ''), true) ?: [] as $component): ?>
                                                        <?php if (is_array($component)): ?>
                                                            <?php echo cvcarts_h((string)($component['name'] ?? 'Component')); ?>: <?php echo cvcarts_h((string)($component['size'] ?? '') ?: '—'); ?>
                                                            <?php if (isset($component['unit_price']) && is_numeric($component['unit_price'])): ?> (<?php echo cvcarts_format_money((float)$component['unit_price']); ?>)<?php endif; ?><br>
                                                        <?php endif; ?>
                                                    <?php endforeach; ?>
                                                <?php else: ?>
                                                    <?php echo cvcarts_h($item['selected_size'] ?: '—'); ?>
                                                <?php endif; ?>
                                            </td>
                                            <td data-label="Quantity"><?php echo (int)$item['quantity']; ?></td>
                                            <td data-label="Unit Price"><?php echo cvcarts_format_money((float)$item['price']); ?></td>
                                            <td data-label="Subtotal"><?php echo cvcarts_format_money((float)$item['price'] * (int)$item['quantity']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="history-toolbar"><div class="page-date">Total: <strong><?php echo cvcarts_format_money($total); ?></strong></div></div>
                        <?php if ($unavailableItems): ?><div class="flash-message error" role="status">Some items are out of stock or unavailable. Return to your cart to adjust quantities before checkout.</div><?php endif; ?>
                    </article>
                    <article class="panel">
                        <div class="panel-heading"><h2>Payment Details</h2></div>
                        <form method="post" enctype="multipart/form-data" action="<?php echo cvcarts_h($checkoutUrl); ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo cvcarts_h(cvcarts_csrf_token()); ?>">
                            <input type="hidden" name="confirm_checkout" value="1">
                            <?php if ($isBuyNow): ?><input type="hidden" name="buy_now_checkout" value="1"><?php endif; ?>
                            <div class="form-field"><label class="form-label" for="payment-method">Payment Method</label><select class="select-control" id="payment-method" name="payment_method"><?php foreach ($paymentMethods as $method => $paymentType): ?><option value="<?php echo cvcarts_h($method); ?>" data-payment-type="<?php echo cvcarts_h($paymentType); ?>" <?php echo $selectedPaymentMethod === $method ? 'selected' : ''; ?>><?php echo cvcarts_h($method); ?></option><?php endforeach; ?></select></div>
                            <div class="payment-method-instructions" id="payment-method-instructions">
                            <section class="payment-method-panel" data-payment-panel="Cash" <?php echo $selectedPaymentMethod === 'Cash' ? '' : 'hidden'; ?>>
                                <div class="note-box"><div class="note-icon">₱</div><div><h3>Cash payment instructions</h3><p>Place the order now, then pay the exact amount at the cashier or designated CVCarts collection point.</p></div></div>
                            </section>
                            <section class="payment-method-panel" data-payment-panel="GCash" <?php echo $selectedPaymentMethod === 'GCash' ? '' : 'hidden'; ?>>
                                <div class="note-box"><div class="note-icon">G</div><div><h3>GCash payment instructions</h3><p>Send the exact amount to the configured GCash account, save the reference number, and upload the payment proof.</p>
                                    <?php if ($paymentDetails['GCash']['account'] || $paymentDetails['GCash']['number']): ?><p><strong><?= cvcarts_h($paymentDetails['GCash']['account'] ?: 'GCash Account') ?><?= $paymentDetails['GCash']['number'] ? ' — ' . cvcarts_h($paymentDetails['GCash']['number']) : '' ?></strong></p><?php endif; ?>
                                    <?php if ($paymentDetails['GCash']['qr']): ?><img class="payment-account-qr" src="<?= cvcarts_h($paymentDetails['GCash']['qr']) ?>" alt="GCash QR code"><?php endif; ?>
                                </div></div>
                            </section>
                            <section class="payment-method-panel" data-payment-panel="Maya" <?php echo $selectedPaymentMethod === 'Maya' ? '' : 'hidden'; ?>>
                                <div class="note-box"><div class="note-icon">M</div><div><h3>Maya payment instructions</h3><p>Send the exact amount to the configured Maya account, save the reference number, and upload the payment proof.</p>
                                    <?php if ($paymentDetails['Maya']['account'] || $paymentDetails['Maya']['number']): ?><p><strong><?= cvcarts_h($paymentDetails['Maya']['account'] ?: 'Maya Account') ?><?= $paymentDetails['Maya']['number'] ? ' — ' . cvcarts_h($paymentDetails['Maya']['number']) : '' ?></strong></p><?php endif; ?>
                                    <?php if ($paymentDetails['Maya']['qr']): ?><img class="payment-account-qr" src="<?= cvcarts_h($paymentDetails['Maya']['qr']) ?>" alt="Maya QR code"><?php endif; ?>
                                </div></div>
                            </section>
                            <section class="payment-method-panel" data-payment-panel="Bank Transfer" <?php echo $selectedPaymentMethod === 'Bank Transfer' ? '' : 'hidden'; ?>>
                                <div class="note-box"><div class="note-icon">B</div><div><h3>Bank transfer instructions</h3><p>Transfer the exact amount to the bank account below, save the transaction reference, and upload the proof.</p>
                                    <?php if ($paymentDetails['Bank Transfer']['bank'] || $paymentDetails['Bank Transfer']['account'] || $paymentDetails['Bank Transfer']['number']): ?>
                                        <p><strong><?= cvcarts_h($paymentDetails['Bank Transfer']['bank'] ?: 'Bank') ?></strong><br><?= cvcarts_h($paymentDetails['Bank Transfer']['account'] ?: 'Account name') ?><?= $paymentDetails['Bank Transfer']['number'] ? '<br>Account number: ' . cvcarts_h($paymentDetails['Bank Transfer']['number']) : '' ?></p>
                                    <?php endif; ?>
                                </div></div>
                            </section>
                            </div>
                            <div class="checkout-conditional-fields" id="online-payment-fields" <?php echo $isOnlinePayment ? '' : 'hidden'; ?>>
                                <div class="form-field">
                                    <label class="form-label" for="transaction-reference">Transaction Reference Number</label>
                                    <input class="form-control" id="transaction-reference" type="text" name="transaction_reference" maxlength="150" value="<?php echo cvcarts_h((string)($checkoutOldInput['transaction_reference'] ?? '')); ?>" placeholder="Enter your reference number" <?php echo $isOnlinePayment ? 'required' : 'disabled'; ?>>
                                </div>
                                <div class="form-field">
                                    <label class="form-label" for="payment-proof">Payment Proof</label>
                                    <input class="form-control" id="payment-proof" type="file" name="payment_proof" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp,application/pdf" data-image-preview="#payment-proof-preview" data-image-preview-initially-hidden="true" data-max-upload-size="<?php echo $paymentProofMaxBytes; ?>" data-allow-pdf="true" data-pdf-preview="#payment-proof-pdf-preview" data-preview-clear="#clear-payment-proof-preview" data-file-meta="#payment-proof-file-meta" data-file-name="#payment-proof-file-name" data-file-type="#payment-proof-file-type" data-validation-error="#payment-proof-error" <?php echo $isOnlinePayment ? 'required' : 'disabled'; ?>>
                                    <div id="payment-proof-file-meta" class="payment-proof-file-meta" aria-live="polite" hidden>
                                        <span id="payment-proof-file-type" class="payment-proof-file-type"></span>
                                        <span id="payment-proof-file-name" class="payment-proof-file-name"></span>
                                    </div>
                                    <img id="payment-proof-preview" class="form-image-preview" src="" alt="Payment proof preview" hidden>
                                    <a id="payment-proof-pdf-preview" class="payment-proof-pdf-preview" href="#" target="_blank" rel="noopener" hidden>Preview selected PDF</a>
                                    <button id="clear-payment-proof-preview" class="btn btn-small btn-secondary payment-proof-clear" type="button" hidden>Remove selected proof</button>
                                    <p id="payment-proof-error" class="payment-proof-error" role="alert" hidden></p>
                                    <p class="form-help">Upload a JPG, JPEG, PNG, WEBP image or PDF up to <?php echo cvcarts_h($paymentProofMaxSizeLabel); ?> MB.</p>
                                </div>
                            </div>
                            <?php foreach ($paymentMethods as $method => $paymentType): ?>
                                <div class="note-box payment-status-panel" data-payment-status="<?php echo cvcarts_h($method); ?>" <?php echo $selectedPaymentMethod === $method ? '' : 'hidden'; ?>>
                                    <div class="note-icon">₱</div>
                                    <div>
                                        <h3><?php echo cvcarts_h($method); ?> payment status</h3>
                                        <?php if ($paymentType === 'cash'): ?>
                                            <p>Cash orders remain unpaid until Admin confirms payment at the cashier or designated CVCarts collection point.</p>
                                        <?php else: ?>
                                            <p><?php echo cvcarts_h($method); ?> orders remain pending verification until Admin reviews your transaction reference and payment proof. After approval, your receipt includes a QR code to present when collecting your order.</p>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <button type="submit" class="btn checkout-submit" data-confirm="Place this order for <?php echo cvcarts_h(cvcarts_format_money($total)); ?>? Verify your items and payment details before confirming." data-confirm-title="Place your order?" data-confirm-label="Place Order" <?php echo $unavailableItems ? 'disabled' : ''; ?>>Place Order</button>
                        </form>
                    </article>
                </section>
            <?php endif; ?>
        </main>
    </div>
    <script src="<?php echo cvcarts_h(cvcarts_url('/assets/js/student/checkout.js?v=' . $checkoutJsVersion)); ?>"></script>
    <script src="<?php echo cvcarts_h(cvcarts_url('/assets/js/modal.js?v=' . filemtime(__DIR__ . '/../../assets/js/modal.js'))); ?>"></script>
    <script src="<?php echo cvcarts_h(cvcarts_url('/assets/js/image-preview.js?v=' . filemtime(__DIR__ . '/../../assets/js/image-preview.js'))); ?>" defer></script>
</body>
</html>
