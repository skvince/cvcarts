<?php
require __DIR__ . '/../../includes/auth.php';
cvcarts_require_login('student');
$db = cvcarts_db();
$user = cvcarts_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    cvcarts_require_csrf();
    $itemId = (int)($_POST['item_id'] ?? 0);
    if (isset($_POST['start_checkout'])) {
        $requestedIds = $_POST['item_ids'] ?? null;
        if (!is_array($requestedIds) || !$requestedIds) {
            cvcarts_flash('error', 'Select at least one available item to check out.');
            cvcarts_redirect(cvcarts_url('/student/cart/index.php'));
        }

        $selectedIds = [];
        foreach ($requestedIds as $requestedId) {
            $validatedId = filter_var($requestedId, FILTER_VALIDATE_INT);
            if ($validatedId === false || $validatedId < 1) {
                cvcarts_flash('error', 'One or more selected cart items are invalid. Please try again.');
                cvcarts_redirect(cvcarts_url('/student/cart/index.php'));
            }
            $selectedIds[] = (int)$validatedId;
        }
        $selectedIds = array_values(array_unique($selectedIds));

        $placeholders = [];
        $params = ['user_id' => (int)$user['id']];
        foreach ($selectedIds as $index => $selectedId) {
            $key = 'item_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $selectedId;
        }
        $checkSelected = $db->prepare(
            'SELECT id FROM cart_items WHERE user_id = :user_id AND id IN (' . implode(', ', $placeholders) . ')'
        );
        $checkSelected->execute($params);
        $ownedIds = array_map('intval', $checkSelected->fetchAll(PDO::FETCH_COLUMN));
        if (count($ownedIds) !== count($selectedIds)) {
            cvcarts_flash('error', 'One or more selected items are no longer in your cart. Refresh and try again.');
            cvcarts_redirect(cvcarts_url('/student/cart/index.php'));
        }

        $_SESSION['checkout_cart_item_ids'] = $selectedIds;
        cvcarts_redirect(cvcarts_url('/student/checkout/index.php'));
    }
    if (isset($_POST['remove_item'])) {
        $remove = $db->prepare('DELETE FROM cart_items WHERE id = :id AND user_id = :user_id');
        $remove->execute(['id' => $itemId, 'user_id' => $user['id']]);
        if ($remove->rowCount() === 1) {
            cvcarts_emit_realtime_event($db, 'cart.updated', 'student', (int)$user['id']);
        }
        cvcarts_flash($remove->rowCount() === 1 ? 'success' : 'error', $remove->rowCount() === 1
            ? 'Item removed from cart.'
            : 'This cart item is no longer available. Refresh your cart and try again.');
        cvcarts_redirect(cvcarts_url('/student/cart/index.php'));
    }
    if (isset($_POST['update_item'])) {
        $quantity = filter_var(is_string($_POST['quantity'] ?? null) ? $_POST['quantity'] : '', FILTER_VALIDATE_INT);
        $sizeInput = $_POST['selected_size'] ?? '';
        $selectedSize = is_string($sizeInput) ? trim($sizeInput) : '';
        $check = $db->prepare('SELECT ci.id, ci.product_id, p.stock, p.has_sizes, p.product_type FROM cart_items ci INNER JOIN products p ON p.id = ci.product_id WHERE ci.id = :id AND ci.user_id = :user_id');
        $check->execute(['id' => $itemId, 'user_id' => $user['id']]);
        $row = $check->fetch(PDO::FETCH_ASSOC);
        $sizeIsActive = true;
        $selectionError = null;
        $componentSnapshot = [];
        if ($row && $row['product_type'] === 'set') {
            $componentsInput = $_POST['components'] ?? [];
            try {
                $componentSnapshot = cvcarts_validate_component_selection(
                    $db,
                    (int)$row['product_id'],
                    is_array($componentsInput) ? $componentsInput : [],
                    (int)($quantity === false ? 0 : $quantity)
                );
                $selectedSize = cvcarts_component_selection_key($componentSnapshot);
            } catch (RuntimeException $e) {
                $sizeIsActive = false;
                $selectionError = $e->getMessage();
            }
        } elseif ($row && (int)$row['has_sizes'] === 1) {
            $sizeQuery = $db->prepare("SELECT id FROM product_sizes WHERE product_id = :product_id AND size = :size AND is_active = 1 AND UPPER(TRIM(size)) IN ('XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL')");
            $sizeQuery->execute(['product_id' => $row['product_id'], 'size' => $selectedSize]);
            $sizeIsActive = $sizeQuery->fetchColumn() !== false;
        } elseif ($row) {
            $selectedSize = '';
        }

        if ($row && $quantity !== false && $quantity >= 1 && $sizeIsActive) {
            $db->beginTransaction();
            try {
                $duplicate = $db->prepare('SELECT id FROM cart_items WHERE user_id = :user_id AND product_id = :product_id AND selected_size = :selected_size AND id <> :id LIMIT 1 FOR UPDATE');
                $duplicate->execute([
                    'user_id' => $user['id'], 'product_id' => $row['product_id'],
                    'selected_size' => $selectedSize, 'id' => $itemId,
                ]);
                if ($duplicate->fetchColumn()) {
                    $db->rollBack();
                    cvcarts_flash('error', 'That product and size are already in your cart. Update the existing item instead.');
                    cvcarts_redirect(cvcarts_url('/student/cart/index.php'));
                }
                $db->prepare('UPDATE cart_items SET selected_size = :selected_size, selected_components = :selected_components, quantity = :quantity WHERE id = :id AND user_id = :user_id')
                    ->execute([
                        'selected_size' => $selectedSize,
                        'selected_components' => $row['product_type'] === 'set' ? json_encode($componentSnapshot, JSON_UNESCAPED_UNICODE) : null,
                        'quantity' => $quantity, 'id' => $itemId, 'user_id' => $user['id'],
                    ]);
                cvcarts_emit_realtime_event($db, 'cart.updated', 'student', (int)$user['id']);
                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
            cvcarts_flash('success', 'Cart updated.');
        } else {
            cvcarts_flash('error', $selectionError ?? 'Choose an active size and a valid quantity.');
        }
        cvcarts_redirect(cvcarts_url('/student/cart/index.php'));
    }
}

$stmt = $db->prepare('SELECT ci.*, p.name, p.price, p.image_url, p.stock, p.has_sizes, p.product_type, p.is_active FROM cart_items ci INNER JOIN products p ON p.id = ci.product_id WHERE ci.user_id = :user_id ORDER BY ci.created_at DESC');
$stmt->execute(['user_id' => $user['id']]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);
$productIds = [];
$setProductIds = [];
foreach ($items as $item) {
    $productId = (int)$item['product_id'];
    $productIds[$productId] = $productId;
    if (($item['product_type'] ?? 'individual') === 'set') {
        $setProductIds[$productId] = $productId;
    }
}
$productIds = array_values($productIds);
$setProductIds = array_values($setProductIds);
$productSizes = [];
if ($productIds) {
    $productPlaceholders = [];
    $productParams = [];
    foreach ($productIds as $index => $productId) {
        $key = 'product_' . $index;
        $productPlaceholders[] = ':' . $key;
        $productParams[$key] = $productId;
    }
    $sizeQuery = $db->prepare(
        "SELECT product_id, size, stock, price FROM product_sizes WHERE is_active = 1 AND UPPER(TRIM(size)) IN ('XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL') AND product_id IN (" . implode(', ', $productPlaceholders) . ") ORDER BY product_id, CASE UPPER(TRIM(size)) WHEN 'XS' THEN 1 WHEN 'S' THEN 2 WHEN 'M' THEN 3 WHEN 'L' THEN 4 WHEN 'XL' THEN 5 WHEN 'XXL' THEN 6 WHEN 'XXXL' THEN 7 END"
    );
    $sizeQuery->execute($productParams);
    foreach ($sizeQuery->fetchAll(PDO::FETCH_ASSOC) as $sizeRow) {
        $productSizes[(int)$sizeRow['product_id']][$sizeRow['size']] = $sizeRow;
    }
}
$productComponents = [];
if ($setProductIds) {
    $setPlaceholders = [];
    $setParams = [];
    foreach ($setProductIds as $index => $productId) {
        $key = 'set_product_' . $index;
        $setPlaceholders[] = ':' . $key;
        $setParams[$key] = $productId;
    }
    $componentQuery = $db->prepare(
        "SELECT pc.id, pc.product_id, pc.name, pc.has_sizes, pc.stock, pc.price, cs.size, cs.stock AS size_stock, cs.price AS size_price FROM product_components pc LEFT JOIN component_sizes cs ON cs.component_id = pc.id AND cs.is_active = 1 AND UPPER(TRIM(cs.size)) IN ('XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL') WHERE pc.is_active = 1 AND pc.product_id IN (" . implode(', ', $setPlaceholders) . ") ORDER BY pc.id, CASE UPPER(TRIM(cs.size)) WHEN 'XS' THEN 1 WHEN 'S' THEN 2 WHEN 'M' THEN 3 WHEN 'L' THEN 4 WHEN 'XL' THEN 5 WHEN 'XXL' THEN 6 WHEN 'XXXL' THEN 7 END"
    );
    $componentQuery->execute($setParams);
    foreach ($componentQuery->fetchAll(PDO::FETCH_ASSOC) as $componentRow) {
        $productId = (int)$componentRow['product_id'];
        $componentId = (int)$componentRow['id'];
        if (!isset($productComponents[$productId][$componentId])) {
            $productComponents[$productId][$componentId] = [
                'id' => $componentId,
                'name' => $componentRow['name'],
                'has_sizes' => (int)$componentRow['has_sizes'],
                'stock' => (int)$componentRow['stock'],
                'price' => (float)$componentRow['price'],
                'sizes' => [],
            ];
        }
        if ($componentRow['size'] !== null) {
            $productComponents[$productId][$componentId]['sizes'][] = [
                'size' => $componentRow['size'],
                'stock' => (int)$componentRow['size_stock'],
                'price' => (float)$componentRow['size_price'],
            ];
        }
    }
}
foreach ($items as &$item) {
    if (($item['product_type'] ?? 'individual') === 'set') {
        $components = $productComponents[(int)$item['product_id']] ?? [];
        $saved = json_decode((string)($item['selected_components'] ?? ''), true);
        $selectedById = [];
        foreach (is_array($saved) ? $saved : [] as $selected) {
            if (is_array($selected) && isset($selected['component_id'])) {
                $selectedById[(string)$selected['component_id']] = (string)($selected['size'] ?? '');
            }
        }
        $price = 0.0;
        foreach ($components as $componentId => $component) {
            if ((int)$component['has_sizes'] === 1) {
                $selectedSize = $selectedById[(string)$componentId] ?? '';
                foreach ($component['sizes'] as $componentSize) {
                    if ($componentSize['size'] === $selectedSize) {
                        $price += (float)$componentSize['price'];
                        continue 2;
                    }
                }
                $price = 0.0;
                break;
            }
            $price += (float)$component['price'];
        }
        $item['price'] = $price;
    } elseif ((int)$item['has_sizes'] === 1) {
        $item['price'] = (float)($productSizes[(int)$item['product_id']][$item['selected_size'] ?? '']['price'] ?? 0);
    }
}
unset($item);
$total = 0.0;
foreach ($items as $item) {
    $total += (float)$item['price'] * (int)$item['quantity'];
}
$flashes = cvcarts_get_flash();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?= cvcarts_favicon_tags() ?>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CVCarts | My Cart</title>
    <link rel="preload" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" as="style" onload="this.onload=null;this.rel='stylesheet'" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <noscript><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous"></noscript>
    <link rel="preload" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" as="style" onload="this.onload=null;this.rel='stylesheet'" integrity="sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+" crossorigin="anonymous">
    <noscript><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" integrity="sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+" crossorigin="anonymous"></noscript>
    <link rel="stylesheet" href="<?php echo cvcarts_h(cvcarts_url('/assets/css/shared/shared.css?v=' . filemtime(__DIR__ . '/../../assets/css/shared/shared.css'))); ?>">
    <link rel="stylesheet" href="<?php echo cvcarts_h(cvcarts_url('/assets/css/student/cart.css?v=' . filemtime(__DIR__ . '/../../assets/css/student/cart.css'))); ?>">
    <style>
        #checkout-selected-button {
            background: #168653;
            color: #fff;
        }

        #checkout-selected-button:disabled {
            opacity: 1;
        }
    </style>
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
            <div class="page-heading"><div><h1>My Cart</h1><p>Review your items before checkout.</p></div><a href="<?php echo cvcarts_h(cvcarts_url('/student/shop/index.php')); ?>" class="btn">Continue Shopping</a></div>
            <?php foreach ($flashes as $flash): ?><div class="flash-message <?php echo $flash['type'] === 'error' ? 'error' : ($flash['type'] === 'warning' ? 'warning' : ''); ?>" data-app-alert="true" data-alert-type="<?php echo cvcarts_h($flash['type']); ?>" data-alert-title="<?php echo $flash['type'] === 'error' ? 'Something Went Wrong' : ($flash['type'] === 'warning' ? 'Please Note' : 'Success'); ?>" role="status"><?php echo cvcarts_h($flash['message']); ?></div><?php endforeach; ?>

            <?php if (!$items): ?>
                <section class="panel"><h2 class="panel-heading">Your cart is empty</h2><p>Browse the shop to find school essentials.</p><a class="btn" href="<?php echo cvcarts_h(cvcarts_url('/student/shop/index.php')); ?>">Visit Shop</a></section>
            <?php else: ?>
                <section class="panel">
                    <div class="table-wrapper cart-table-wrapper">
                        <table class="cart-table">
                            <thead><tr><th><input type="checkbox" id="select-all-cart-items" aria-label="Select all available items"></th><th>Product</th><th>Size / Components</th><th>Price</th><th>Quantity</th><th>Subtotal</th><th>Action</th></tr></thead>
                            <tbody>
                                <?php foreach ($items as $item): ?>
                                    <?php
                                    $quantityStock = (int)$item['stock'];
                                    $savedComponents = json_decode((string)($item['selected_components'] ?? ''), true);
                                    $componentSelection = [];
                                    if (is_array($savedComponents)) {
                                        foreach ($savedComponents as $savedComponent) {
                                            if (is_array($savedComponent) && isset($savedComponent['component_id'])) {
                                                $componentSelection[(string)$savedComponent['component_id']] = (string)($savedComponent['size'] ?? '');
                                            }
                                        }
                                    }
                                    if (($item['product_type'] ?? 'individual') === 'set') {
                                        $components = $productComponents[(int)$item['product_id']] ?? [];
                                        if (!$components) {
                                            $quantityStock = 0;
                                        } else {
                                            foreach ($components as $componentId => $component) {
                                                $componentStock = (int)$component['stock'];
                                                if ((int)$component['has_sizes'] === 1) {
                                                    $selectedComponentSize = $componentSelection[(string)$componentId] ?? '';
                                                    $componentStock = null;
                                                    foreach ($component['sizes'] as $componentSize) {
                                                        if ($componentSize['size'] === $selectedComponentSize) {
                                                            $componentStock = (int)$componentSize['stock'];
                                                            break;
                                                        }
                                                    }
                                                    if ($componentStock === null) {
                                                        $quantityStock = 0;
                                                        break;
                                                    }
                                                }
                                                if ($componentStock < (int)$item['quantity']) {
                                                    $quantityStock = 0;
                                                    break;
                                                }
                                            }
                                        }
                                    } elseif ((int)$item['has_sizes'] === 1) {
                                        $quantityStock = (int)($productSizes[(int)$item['product_id']][$item['selected_size'] ?? '']['stock'] ?? 0);
                                    }
                                    $itemUnavailable = (int)$item['is_active'] !== 1 || $quantityStock < (int)$item['quantity'];
                                    ?>
                                    <tr data-cart-row>
                                        <td class="cart-select-cell"><input type="checkbox" class="cart-checkout-item" name="item_ids[]" value="<?php echo (int)$item['id']; ?>" form="checkout-selected-form" aria-label="Select <?php echo cvcarts_h($item['name']); ?> for checkout" <?php echo $itemUnavailable ? 'disabled' : ''; ?>></td>
                                        <td class="cart-product-cell">
                                            <div class="cart-product">
                                                <span class="cart-product-image-wrap"><img class="cart-product-image" src="<?php echo cvcarts_h(cvcarts_product_image_url(is_string($item['image_url'] ?? null) ? $item['image_url'] : null)); ?>" alt="" loading="lazy" decoding="async" onerror="this.onerror=null;this.src='<?php echo cvcarts_h(cvcarts_url('/assets/images/default-product.svg')); ?>'"></span>
                                                <div class="cart-product-details">
                                                    <span class="cart-product-name"><?php echo cvcarts_h($item['name']); ?></span>
                                                    <?php if ($itemUnavailable): ?><small class="status status-unavailable"><?php echo (int)$item['is_active'] !== 1 ? 'Product unavailable' : 'Not enough stock to check out'; ?></small><?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td data-label="Size / Components">
                                            <?php if (($item['product_type'] ?? 'individual') === 'set'): ?>
                                                <?php foreach ($savedComponents ?: [] as $savedComponent): ?>
                                                    <?php if (is_array($savedComponent)): ?>
                                                        <?php
                                                        $savedComponentId = (int)($savedComponent['component_id'] ?? 0);
                                                        $componentPrice = null;
                                                        $componentData = $productComponents[(int)$item['product_id']][$savedComponentId] ?? null;
                                                        if ($componentData) {
                                                            if ((int)$componentData['has_sizes'] === 1) {
                                                                foreach ($componentData['sizes'] as $componentSize) {
                                                                    if ($componentSize['size'] === (string)($savedComponent['size'] ?? '')) {
                                                                        $componentPrice = (float)$componentSize['price'];
                                                                        break;
                                                                    }
                                                                }
                                                            } else {
                                                                $componentPrice = (float)$componentData['price'];
                                                            }
                                                        }
                                                        ?>
                                                        <div><?php echo cvcarts_h((string)($savedComponent['name'] ?? 'Component')); ?>: <?php echo cvcarts_h((string)($savedComponent['size'] ?? '') ?: '—'); ?><?php if ($componentPrice !== null): ?> — <?php echo cvcarts_format_money($componentPrice); ?><?php endif; ?></div>
                                                    <?php endif; ?>
                                                <?php endforeach; ?>
                                            <?php else: ?><?php echo cvcarts_h($item['selected_size'] ?: '—'); ?><?php endif; ?>
                                        </td>
                                        <td data-label="Price" data-cart-price data-unit-price="<?php echo cvcarts_h(number_format((float)$item['price'], 2, '.', '')); ?>"><?php echo cvcarts_format_money((float)$item['price']); ?></td>
                                        <td data-label="Quantity">
                                            <form method="post" action="<?php echo cvcarts_h(cvcarts_url('/student/cart/index.php')); ?>" class="form-inline cart-update-form">
                                                <input type="hidden" name="csrf_token" value="<?php echo cvcarts_h(cvcarts_csrf_token()); ?>">
                                                <input type="hidden" name="update_item" value="1"><input type="hidden" name="item_id" value="<?php echo (int)$item['id']; ?>">
                                                <?php if (($item['product_type'] ?? 'individual') === 'set'): ?>
                                                    <?php foreach ($productComponents[(int)$item['product_id']] ?? [] as $component): ?>
                                                        <?php if ($component['has_sizes']): ?>
                                                            <label class="cart-component-size"><span><?php echo cvcarts_h($component['name']); ?> size</span><select class="select-control cart-size" name="components[<?php echo (int)$component['id']; ?>]" aria-label="<?php echo cvcarts_h($component['name']); ?> size" required>
                                                                <?php $currentComponentSize = $componentSelection[(string)$component['id']] ?? ''; ?>
                                                                <?php if ($currentComponentSize === '' || !in_array($currentComponentSize, array_column($component['sizes'], 'size'), true)): ?><option value="" selected disabled><?php echo cvcarts_h($currentComponentSize ?: 'Choose size'); ?><?php echo $currentComponentSize ? ' (unavailable)' : ''; ?></option><?php endif; ?>
                                                                <?php foreach ($component['sizes'] as $componentSize): ?><option value="<?php echo cvcarts_h($componentSize['size']); ?>" data-price="<?php echo cvcarts_h(number_format((float)$componentSize['price'], 2, '.', '')); ?>" <?php echo $currentComponentSize === $componentSize['size'] ? 'selected' : ''; ?>><?php echo cvcarts_h($componentSize['size']); ?> — <?php echo cvcarts_format_money((float)$componentSize['price']); ?> · <?php echo (int)$componentSize['stock']; ?> in stock</option><?php endforeach; ?>
                                                            </select></label>
                                                        <?php else: ?><input type="hidden" class="cart-set-static-price" name="components[<?php echo (int)$component['id']; ?>]" value="" data-price="<?php echo cvcarts_h(number_format((float)$component['price'], 2, '.', '')); ?>"><?php endif; ?>
                                                    <?php endforeach; ?>
                                                <?php elseif ((int)$item['has_sizes'] === 1): ?>
                                                    <select class="select-control cart-size" name="selected_size" aria-label="Size for <?php echo cvcarts_h($item['name']); ?>" required>
                                                        <?php if (!isset($productSizes[(int)$item['product_id']][$item['selected_size'] ?? ''])): ?>
                                                            <option value="<?php echo cvcarts_h((string)$item['selected_size']); ?>" selected disabled><?php echo cvcarts_h(($item['selected_size'] ?: 'Current size') . ' (unavailable)'); ?></option>
                                                        <?php endif; ?>
                                                        <?php foreach ($productSizes[(int)$item['product_id']] ?? [] as $sizeRow): ?>
                                                            <option value="<?php echo cvcarts_h($sizeRow['size']); ?>" data-stock="<?php echo (int)$sizeRow['stock']; ?>" data-price="<?php echo cvcarts_h(number_format((float)$sizeRow['price'], 2, '.', '')); ?>" <?php echo $item['selected_size'] === $sizeRow['size'] ? 'selected' : ''; ?>><?php echo cvcarts_h($sizeRow['size']); ?> — <?php echo cvcarts_format_money((float)$sizeRow['price']); ?> · <?php echo (int)$sizeRow['stock']; ?> in stock</option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                <?php else: ?>
                                                    <input type="hidden" name="selected_size" value="">
                                                <?php endif; ?>
                                                <div class="cart-quantity-control">
                                                    <button class="cart-quantity-adjust" type="button" data-quantity-change="-1" aria-label="Decrease quantity of <?php echo cvcarts_h($item['name']); ?>" <?php echo (int)$item['quantity'] <= 1 ? 'disabled' : ''; ?>>-</button>
                                                    <input class="form-control cart-quantity" type="number" name="quantity" value="<?php echo (int)$item['quantity']; ?>" min="1" step="1" aria-label="Quantity of <?php echo cvcarts_h($item['name']); ?>">
                                                    <button class="cart-quantity-adjust" type="button" data-quantity-change="1" aria-label="Increase quantity of <?php echo cvcarts_h($item['name']); ?>">+</button>
                                                </div>
                                            </form>
                                        </td>
                                        <td data-label="Subtotal" data-cart-subtotal><?php echo cvcarts_format_money((float)$item['price'] * (int)$item['quantity']); ?></td>
                                        <td data-label="Actions"><form method="post" action="<?php echo cvcarts_h(cvcarts_url('/student/cart/index.php')); ?>"><input type="hidden" name="csrf_token" value="<?php echo cvcarts_h(cvcarts_csrf_token()); ?>"><input type="hidden" name="remove_item" value="1"><input type="hidden" name="item_id" value="<?php echo (int)$item['id']; ?>"><button class="btn btn-small btn-danger cart-remove-button" type="submit" aria-label="Remove item" data-confirm="Remove this item from your cart?" data-confirm-title="Remove item?" data-confirm-label="Remove Item" data-confirm-type="error">Remove</button></form></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
                <div class="history-toolbar cart-checkout-toolbar">
                    <div class="page-date">All cart items: <strong data-cart-total><?php echo cvcarts_format_money($total); ?></strong></div>
                    <form id="checkout-selected-form" method="post" action="<?php echo cvcarts_h(cvcarts_url('/student/cart/index.php')); ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo cvcarts_h(cvcarts_csrf_token()); ?>">
                        <input type="hidden" name="start_checkout" value="1">
                        <button class="btn" id="checkout-selected-button" type="submit">Checkout</button>
                    </form>
                </div>
            <?php endif; ?>
        </main>
    </div>
    <script>
        (function () {
            const money = new Intl.NumberFormat(undefined, { style: 'currency', currency: 'PHP' });
            function updateCartTotals() {
                let cartTotal = 0;
                document.querySelectorAll('[data-cart-row]').forEach(function (row) {
                    const form = row.querySelector('.cart-update-form');
                    const priceCell = row.querySelector('[data-cart-price]');
                    const quantity = form ? Number.parseInt(form.querySelector('.cart-quantity').value, 10) : 0;
                    let unitPrice = Number(priceCell.dataset.unitPrice || 0);
                    const componentSizeFields = form ? form.querySelectorAll('select[name^="components["]') : [];
                    const staticComponentFields = form ? form.querySelectorAll('.cart-set-static-price') : [];
                    const individualSizeField = form ? form.querySelector('select[name="selected_size"]') : null;
                    if (componentSizeFields.length || staticComponentFields.length) {
                        unitPrice = Array.from(componentSizeFields).reduce(function (sum, select) {
                            return sum + Number(select.selectedOptions[0] ? select.selectedOptions[0].dataset.price || 0 : 0);
                        }, 0) + Array.from(staticComponentFields).reduce(function (sum, input) {
                            return sum + Number(input.dataset.price || 0);
                        }, 0);
                    } else if (individualSizeField) {
                        unitPrice = Number(individualSizeField.selectedOptions[0] ? individualSizeField.selectedOptions[0].dataset.price || 0 : 0);
                    }
                    if (!Number.isFinite(unitPrice) || unitPrice < 0) unitPrice = 0;
                    const subtotal = unitPrice * (Number.isFinite(quantity) && quantity > 0 ? quantity : 0);
                    priceCell.dataset.unitPrice = unitPrice.toFixed(2);
                    priceCell.textContent = money.format(unitPrice);
                    row.querySelector('[data-cart-subtotal]').textContent = money.format(subtotal);
                    cartTotal += subtotal;
                });
                const total = document.querySelector('[data-cart-total]');
                if (total) total.textContent = money.format(cartTotal);
            }

            document.querySelectorAll('.cart-quantity-adjust').forEach(function (button) {
                button.addEventListener('click', function () {
                    const input = button.parentElement.querySelector('.cart-quantity');
                    const current = Number.parseInt(input.value, 10);
                    const change = Number.parseInt(button.dataset.quantityChange, 10);
                    const next = Math.max(1, (Number.isNaN(current) ? 1 : current) + change);
                    if (next === current) return;
                    input.value = String(next);
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                });
            });

            document.querySelectorAll('.cart-update-form').forEach(function (form) {
                form.addEventListener('change', function (event) {
                    if (event.target.matches('.cart-quantity, .cart-size')) {
                        updateCartTotals();
                        form.requestSubmit();
                    }
                });
                form.querySelector('.cart-quantity').addEventListener('input', updateCartTotals);
            });
            updateCartTotals();

            const form = document.getElementById('checkout-selected-form');
            if (!form) return;

            const items = Array.from(document.querySelectorAll('.cart-checkout-item'));
            const selectAll = document.getElementById('select-all-cart-items');
            function updateSelection() {
                const availableItems = items.filter(function (item) { return !item.disabled; });
                const selectedItems = availableItems.filter(function (item) { return item.checked; });
                selectAll.disabled = availableItems.length === 0;
                selectAll.checked = availableItems.length > 0 && selectedItems.length === availableItems.length;
                selectAll.indeterminate = selectedItems.length > 0 && selectedItems.length < availableItems.length;
            }

            items.forEach(function (item) {
                item.addEventListener('change', updateSelection);
            });
            selectAll.addEventListener('change', function () {
                items.forEach(function (item) {
                    if (!item.disabled) item.checked = selectAll.checked;
                });
                updateSelection();
            });
            updateSelection();
            window.addEventListener('pageshow', updateSelection);
        }());
    </script>
    <script src="<?php echo cvcarts_h(cvcarts_url('/assets/js/modal.js?v=' . filemtime(__DIR__ . '/../../assets/js/modal.js'))); ?>"></script>
</body>
</html>
