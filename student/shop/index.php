<?php
require __DIR__ . '/../../includes/auth.php';
cvcarts_require_login();

$db = cvcarts_db();
$user = cvcarts_user();
if ($user['role'] !== 'student') {
    cvcarts_redirect(cvcarts_url('/admin/inventory/index.php'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['add_to_cart']) || isset($_POST['buy_now']))) {
    cvcarts_require_csrf();
    $productId = (int)($_POST['product_id'] ?? 0);
    $quantity = filter_var(is_string($_POST['quantity'] ?? null) ? $_POST['quantity'] : '', FILTER_VALIDATE_INT);
    $sizeInput = $_POST['size'] ?? '';
    $size = is_string($sizeInput) ? trim($sizeInput) : '';
    $componentSelection = $_POST['components'] ?? [];
    $componentSelection = is_array($componentSelection) ? $componentSelection : [];
    $stmt = $db->prepare('SELECT * FROM products WHERE id = :id AND is_active = 1 AND deleted_at IS NULL LIMIT 1');
    $stmt->execute(['id' => $productId]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$product || $quantity === false || $quantity < 1) {
        cvcarts_flash('error', 'The product is unavailable or the requested quantity is invalid.');
        cvcarts_redirect(cvcarts_url('/student/shop/index.php'));
    }
    $selectedComponents = [];
    if (($product['product_type'] ?? 'individual') === 'set') {
        try {
            $selectedComponents = cvcarts_validate_component_selection($db, $productId, $componentSelection, (int)$quantity);
        } catch (RuntimeException $e) {
            cvcarts_flash('error', $e->getMessage());
            cvcarts_redirect(cvcarts_url('/student/shop/index.php'));
        }
        $size = cvcarts_component_selection_key($selectedComponents);
    } elseif ((int)$product['has_sizes'] === 1) {
        $sizeQuery = $db->prepare("SELECT stock FROM product_sizes WHERE product_id = :product_id AND size = :size AND is_active = 1 AND UPPER(TRIM(size)) IN ('XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL') LIMIT 1");
        $sizeQuery->execute(['product_id' => $productId, 'size' => $size]);
        $availableStock = $sizeQuery->fetchColumn();
        if ($size === '' || $availableStock === false || (int)$availableStock < (int)$quantity) {
            cvcarts_flash('error', 'Choose an active size for this product.');
            cvcarts_redirect(cvcarts_url('/student/shop/index.php'));
        }
    } else {
        $size = '';
        $availableStock = (int)$product['stock'];
    }

    if (isset($_POST['buy_now'])) {
        if (($product['product_type'] ?? 'individual') !== 'set' && $quantity > (int)$availableStock) {
            cvcarts_flash('error', 'Buy Now is only available for quantities currently in stock. Add the item to your cart instead.');
            cvcarts_redirect(cvcarts_url('/student/shop/index.php'));
        }
        $_SESSION['buy_now'] = ['product_id' => $productId, 'quantity' => $quantity, 'size' => ($product['product_type'] ?? 'individual') === 'set' ? '' : $size, 'components' => $selectedComponents];
        $_SESSION['buy_now_expires_at'] = time() + 1800;
        cvcarts_redirect(cvcarts_url('/student/checkout/index.php?buy_now=1'));
    } else {
        unset($_SESSION['buy_now'], $_SESSION['buy_now_expires_at']);
        $existing = $db->prepare('SELECT id, quantity FROM cart_items WHERE user_id = :user_id AND product_id = :product_id AND selected_size = :selected_size LIMIT 1');
        $existing->execute(['user_id' => $user['id'], 'product_id' => $productId, 'selected_size' => $size]);
        $cartItem = $existing->fetch(PDO::FETCH_ASSOC);
        if ($cartItem) {
            $newQuantity = (int)$cartItem['quantity'] + $quantity;
            if (($product['product_type'] ?? 'individual') === 'set') {
                try {
                    $selectedComponents = cvcarts_validate_component_selection($db, $productId, $componentSelection, $newQuantity);
                } catch (RuntimeException $e) {
                    cvcarts_flash('error', $e->getMessage());
                    cvcarts_redirect(cvcarts_url('/student/shop/index.php'));
                }
            }
            $db->prepare('UPDATE cart_items SET quantity = :quantity, selected_components = :selected_components WHERE id = :id')->execute([
                'quantity' => $newQuantity,
                'selected_components' => ($product['product_type'] ?? 'individual') === 'set' ? json_encode($selectedComponents, JSON_UNESCAPED_UNICODE) : null,
                'id' => $cartItem['id'],
            ]);
        } else {
            $db->prepare('INSERT INTO cart_items (user_id, product_id, selected_size, selected_components, quantity) VALUES (:user_id, :product_id, :selected_size, :selected_components, :quantity)')->execute([
                'user_id' => $user['id'], 'product_id' => $productId, 'selected_size' => $size,
                'selected_components' => ($product['product_type'] ?? 'individual') === 'set' ? json_encode($selectedComponents, JSON_UNESCAPED_UNICODE) : null,
                'quantity' => $quantity,
            ]);
        }
        cvcarts_emit_realtime_event($db, 'cart.updated', 'student', (int)$user['id']);
        cvcarts_flash('success', 'Item added to cart.');
        cvcarts_redirect(cvcarts_url('/student/shop/index.php'));
    }
}

$category = is_string($_GET['category'] ?? null) ? trim($_GET['category']) : '';
$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$productTypeFilter = is_string($_GET['product_type'] ?? null) ? $_GET['product_type'] : '';
$sort = is_string($_GET['sort'] ?? null) ? $_GET['sort'] : 'newest';
$sortOptions = ['newest' => 'created_at DESC, name ASC', 'oldest' => 'created_at ASC, name ASC', 'price_asc' => 'price ASC, name ASC', 'price_desc' => 'price DESC, name ASC'];
if (!isset($sortOptions[$sort])) {
    $sort = 'newest';
}
$pageSize = 9;
$page = max(1, (int)($_GET['page'] ?? 1));
$where = ['is_active = 1', 'deleted_at IS NULL'];
$params = [];
if ($category !== '') {
    $where[] = 'category = :category';
    $params['category'] = $category;
}
if ($search !== '') {
    $where[] = '(name LIKE :search_name OR description LIKE :search_description OR category LIKE :search_category)';
    $term = '%' . $search . '%';
    $params += ['search_name' => $term, 'search_description' => $term, 'search_category' => $term];
}
if (in_array($productTypeFilter, ['individual', 'set'], true)) {
    $where[] = 'product_type = :product_type';
    $params['product_type'] = $productTypeFilter;
}
$whereSql = ' WHERE ' . implode(' AND ', $where);
$countQuery = $db->prepare('SELECT COUNT(*) FROM products' . $whereSql);
$countQuery->execute($params);
$totalProducts = (int)$countQuery->fetchColumn();
$totalPages = max(1, (int)ceil($totalProducts / $pageSize));
$page = min($page, $totalPages);
$stmt = $db->prepare('SELECT * FROM products' . $whereSql . ' ORDER BY ' . $sortOptions[$sort] . ' LIMIT :limit OFFSET :offset');
foreach ($params as $key => $value) {
    $stmt->bindValue(':' . $key, $value);
}
$stmt->bindValue(':limit', $pageSize, PDO::PARAM_INT);
$stmt->bindValue(':offset', ($page - 1) * $pageSize, PDO::PARAM_INT);
$stmt->execute();
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);
$productImages = [];
$productIds = array_map(static function (array $product): int {
    return (int)$product['id'];
}, $products);
if ($productIds) {
    $imagePlaceholders = implode(', ', array_fill(0, count($productIds), '?'));
    $imageQuery = $db->prepare('SELECT product_id, image_url FROM product_images WHERE product_id IN (' . $imagePlaceholders . ') ORDER BY product_id, sort_order, id');
    $imageQuery->execute($productIds);
    foreach ($imageQuery->fetchAll(PDO::FETCH_ASSOC) as $imageRow) {
        $productImages[(int)$imageRow['product_id']][] = cvcarts_product_image_url($imageRow['image_url']);
    }
}
foreach ($products as $product) {
    $productId = (int)$product['id'];
    if (empty($productImages[$productId])) {
        $productImages[$productId] = [cvcarts_product_image_url($product['image_url'] ?? '')];
    }
}
$sizeQuery = $db->query("SELECT product_id, size, stock, price FROM product_sizes WHERE is_active = 1 AND UPPER(TRIM(size)) IN ('XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL') ORDER BY product_id, CASE UPPER(TRIM(size)) WHEN 'XS' THEN 1 WHEN 'S' THEN 2 WHEN 'M' THEN 3 WHEN 'L' THEN 4 WHEN 'XL' THEN 5 WHEN 'XXL' THEN 6 WHEN 'XXXL' THEN 7 END");
$productSizes = [];
foreach ($sizeQuery->fetchAll(PDO::FETCH_ASSOC) as $sizeRow) {
    $productSizes[(int)$sizeRow['product_id']][] = $sizeRow;
}
$componentQuery = $db->query("SELECT pc.id, pc.product_id, pc.name, pc.has_sizes, pc.stock, pc.price, cs.size, cs.stock AS size_stock, cs.price AS size_price FROM product_components pc LEFT JOIN component_sizes cs ON cs.component_id = pc.id AND cs.is_active = 1 AND UPPER(TRIM(cs.size)) IN ('XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL') WHERE pc.is_active = 1 ORDER BY pc.id, CASE UPPER(TRIM(cs.size)) WHEN 'XS' THEN 1 WHEN 'S' THEN 2 WHEN 'M' THEN 3 WHEN 'L' THEN 4 WHEN 'XL' THEN 5 WHEN 'XXL' THEN 6 WHEN 'XXXL' THEN 7 END");
$productComponents = [];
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
$categories = $db->query('SELECT DISTINCT category FROM products WHERE is_active = 1 AND deleted_at IS NULL ORDER BY category')->fetchAll(PDO::FETCH_COLUMN);
$flashes = cvcarts_get_flash();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?= cvcarts_favicon_tags() ?>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CVCarts | Shop</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" integrity="sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+" crossorigin="anonymous">
    <link rel="stylesheet" href="<?php echo cvcarts_h(cvcarts_url('/assets/css/shared/shared.css?v=' . filemtime(__DIR__ . '/../../assets/css/shared/shared.css'))); ?>">
    <link rel="stylesheet" href="<?php echo cvcarts_h(cvcarts_url('/assets/css/student/shop.css?v=' . filemtime(__DIR__ . '/../../assets/css/student/shop.css'))); ?>">
</head>
<body>
    <div class="top-strip">CVCarts - Your Essentials, Just a Cart Away.</div>
    <header class="top-header">
        <a class="header-brand" href="<?php echo cvcarts_h(cvcarts_url('/student/shop/index.php')); ?>"><img src="<?php echo cvcarts_h(cvcarts_url('/assets/images/logo.png')); ?>" alt="CVCarts Logo" class="header-logo"></a>
        <div class="header-actions">
            <a class="header-icon" href="<?php echo cvcarts_h(cvcarts_url('/student/notifications/index.php')); ?>" aria-label="Notifications" title="Notifications"><i class="bi bi-bell" aria-hidden="true"></i></a>
            <?php echo cvcarts_student_profile_menu($user); ?>
            <a class="header-logout" href="<?php echo cvcarts_h(cvcarts_url('/auth/logout.php')); ?>" title="Log out"><i class="bi bi-box-arrow-right" aria-hidden="true"></i><span>Log Out</span></a>
        </div>
    </header>
    <div class="app-layout">
        <aside class="sidebar">
            <nav class="sidebar-nav">
                <a href="<?php echo cvcarts_h(cvcarts_url('/student/cart/index.php')); ?>"><span class="nav-icon" aria-hidden="true"><i class="bi bi-cart3"></i></span> My Cart</a>
                <a href="<?php echo cvcarts_h(cvcarts_url('/student/shop/index.php')); ?>" class="active" aria-current="page"><span class="nav-icon" aria-hidden="true"><i class="bi bi-bag"></i></span> Shop</a>
                <a href="<?php echo cvcarts_h(cvcarts_url('/student/order-status/index.php')); ?>"><span class="nav-icon" aria-hidden="true"><i class="bi bi-clipboard-check"></i></span> Order Status</a>
                <a href="<?php echo cvcarts_h(cvcarts_url('/student/notifications/index.php')); ?>"><span class="nav-icon" aria-hidden="true"><i class="bi bi-bell"></i></span> Notifications</a>
                <a href="<?php echo cvcarts_h(cvcarts_url('/student/order-history/index.php')); ?>"><span class="nav-icon" aria-hidden="true"><i class="bi bi-clock-history"></i></span> Order History</a>
                <a href="<?php echo cvcarts_h(cvcarts_url('/student/settings/index.php')); ?>"><span class="nav-icon" aria-hidden="true"><i class="bi bi-gear"></i></span> Settings</a>
            </nav>
        </aside>
        <main class="main-content">
            <div class="page-heading">
                <div><h1>Shop</h1><p>Browse school essentials and add items to your cart.</p></div>
                <a href="<?php echo cvcarts_h(cvcarts_url('/student/cart/index.php')); ?>" class="btn"><i class="bi bi-cart3" aria-hidden="true"></i> My Cart</a>
            </div>

            <?php foreach ($flashes as $flash): ?>
                <div class="flash-message <?php echo $flash['type'] === 'error' ? 'error' : ($flash['type'] === 'warning' ? 'warning' : ''); ?>" data-app-alert="true" data-alert-type="<?php echo cvcarts_h($flash['type']); ?>" data-alert-title="<?php echo $flash['type'] === 'error' ? 'Something Went Wrong' : ($flash['type'] === 'warning' ? 'Please Note' : 'Success'); ?>" role="status"><?php echo cvcarts_h($flash['message']); ?></div>
            <?php endforeach; ?>

            <form method="get" class="filter-form" data-filter-form>
                <label>Search<span class="search-input-wrap"><i class="bi bi-search" aria-hidden="true"></i><input class="form-control" type="search" name="search" value="<?php echo cvcarts_h($search); ?>" placeholder="Search"></span></label>
                <label>Category<select class="select-control" name="category"><option value="">All categories</option><?php foreach ($categories as $availableCategory): ?><option value="<?php echo cvcarts_h($availableCategory); ?>" <?php echo $category === $availableCategory ? 'selected' : ''; ?>><?php echo cvcarts_h($availableCategory); ?></option><?php endforeach; ?></select></label>
                <label>Product type<select class="select-control" name="product_type"><option value="">All product types</option><option value="individual" <?php echo $productTypeFilter === 'individual' ? 'selected' : ''; ?>>Individual Product</option><option value="set" <?php echo $productTypeFilter === 'set' ? 'selected' : ''; ?>>Set Product</option></select></label>
                <label>Sort<select class="select-control" name="sort"><?php foreach (['newest' => 'Newest first', 'oldest' => 'Oldest first', 'price_asc' => 'Price: low to high', 'price_desc' => 'Price: high to low'] as $value => $label): ?><option value="<?php echo cvcarts_h($value); ?>" <?php echo $sort === $value ? 'selected' : ''; ?>><?php echo cvcarts_h($label); ?></option><?php endforeach; ?></select></label>
                <div class="filter-actions">
                    <button type="submit" class="btn" data-loading-label="Applying…">Apply Filters</button>
                    <a href="<?php echo cvcarts_h(cvcarts_url('/student/shop/index.php')); ?>" class="btn btn-secondary" data-filter-reset>Reset Filters</a>
                </div>
            </form>

            <?php if (!$products): ?>
                <section class="panel"><h2>No matching products</h2><p class="muted">Try changing or clearing the search and filters.</p></section>
            <?php else: ?>
                <section class="product-grid">
                    <?php foreach ($products as $product): ?>
                        <?php $galleryImages = $productImages[(int)$product['id']]; ?>
                        <?php
                        $startingPrice = (float)$product['price'];
                        $isSizedProduct = (int)$product['has_sizes'] === 1;
                        if ($isSizedProduct && !empty($productSizes[(int)$product['id']])) {
                            $startingPrice = min(array_map(static function (array $size): float {
                                return (float)$size['price'];
                            }, $productSizes[(int)$product['id']]));
                        } elseif (($product['product_type'] ?? 'individual') === 'set') {
                            $startingPrice = 0.0;
                            foreach ($productComponents[(int)$product['id']] ?? [] as $component) {
                                if ($component['has_sizes']) {
                                    if (!$component['sizes']) {
                                        $startingPrice = (float)$product['price'];
                                        break;
                                    }
                                    $componentPrices = array_map(static function (array $size): float {
                                        return (float)$size['price'];
                                    }, $component['sizes']);
                                    $startingPrice += min($componentPrices);
                                } else {
                                    $startingPrice += (float)$component['price'];
                                }
                            }
                        }
                        $initialModalPrice = cvcarts_format_money($startingPrice);
                        ?>
                        <article class="product-card">
                            <img src="<?php echo cvcarts_h($galleryImages[0]); ?>" alt="<?php echo cvcarts_h($product['name']); ?>" loading="lazy" decoding="async" onerror="this.onerror=null;this.src='<?php echo cvcarts_h(cvcarts_url('/assets/images/default-product.svg')); ?>'">
                            <div class="product-card-body">
                                <h2><?php echo cvcarts_h($product['name']); ?></h2>
                                <p><?php echo cvcarts_h($product['category']); ?> &nbsp;·&nbsp; <?php echo ($product['product_type'] ?? 'individual') === 'set' ? 'Set product' : ((int)$product['has_sizes'] === 1 ? 'Stock varies by size' : 'Stock: ' . (int)$product['stock']); ?></p>
                                <strong><?php echo cvcarts_format_money($startingPrice); ?></strong>
                                <button class="btn btn-small" type="button" data-modal-open="product-details-<?php echo (int)$product['id']; ?>">View Details</button>
                            </div>
                            <dialog id="product-details-<?php echo (int)$product['id']; ?>" class="app-modal product-details-modal" aria-labelledby="product-title-<?php echo (int)$product['id']; ?>">
                                <div class="modal-shell">
                                    <header class="modal-header product-modal-header">
                                        <div><h2 id="product-title-<?php echo (int)$product['id']; ?>"><?php echo cvcarts_h($product['name']); ?></h2><p><?php echo cvcarts_h($product['category']); ?> · <?php echo ($product['product_type'] ?? 'individual') === 'set' ? 'Set product' : 'Individual product'; ?></p></div>
                                        <button class="modal-close" type="button" data-modal-close aria-label="Close">×</button>
                                    </header>
                                    <div class="modal-body">
                                        <div class="product-details-layout">
                                            <div class="product-gallery" data-product-gallery>
                                                <div class="product-gallery-main-wrap">
                                                    <button class="gallery-nav gallery-prev" type="button" aria-label="Previous image" disabled><i class="bi bi-chevron-left"></i></button>
                                                    <img class="product-details-image" data-gallery-main src="<?php echo cvcarts_h($galleryImages[0]); ?>" alt="<?php echo cvcarts_h($product['name']); ?>" loading="lazy" decoding="async" onerror="this.onerror=null;this.src='<?php echo cvcarts_h(cvcarts_url('/assets/images/default-product.svg')); ?>'">
                                                    <button class="gallery-nav gallery-next" type="button" aria-label="Next image" disabled><i class="bi bi-chevron-right"></i></button>
                                                </div>
                                                <div class="product-gallery-thumbnails" aria-label="Product images">
                                                    <?php foreach ($galleryImages as $imageIndex => $galleryImage): ?>
                                                        <button class="gallery-thumbnail<?php echo $imageIndex === 0 ? ' is-active' : ''; ?>" type="button" data-gallery-image="<?php echo cvcarts_h($galleryImage); ?>" aria-label="View product image <?php echo (int)$imageIndex + 1; ?>" <?php echo $imageIndex === 0 ? 'aria-current="true"' : ''; ?>><img src="<?php echo cvcarts_h($galleryImage); ?>" alt="" loading="lazy" decoding="async" onerror="this.onerror=null;this.src='<?php echo cvcarts_h(cvcarts_url('/assets/images/default-product.svg')); ?>'"></button>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                            <div class="product-details-copy">
                                                <p class="product-details-category"><?php echo cvcarts_h($product['category']); ?> · <?php echo ($product['product_type'] ?? 'individual') === 'set' ? 'Set product' : 'Individual product'; ?></p>
                                                <h3 class="product-details-name"><?php echo cvcarts_h($product['name']); ?></h3>
                                                <div class="product-details-price" data-price-display<?php echo ($product['product_type'] ?? 'individual') === 'set' ? ' data-default-price="' . cvcarts_h(number_format($startingPrice, 2, '.', '')) . '"' : ''; ?>><?php echo cvcarts_h($initialModalPrice); ?></div>
                                                <p class="product-details-description"><?php echo cvcarts_h($product['description'] ?: 'No description is available for this product.'); ?></p>
                                                <p class="product-details-stock" data-product-stock aria-live="polite"><?php echo ($product['product_type'] ?? 'individual') === 'set' ? 'Select sizes to check component stock.' : ((int)$product['has_sizes'] === 1 ? 'Choose a size to see available stock.' : 'Available stock: ' . (int)$product['stock']); ?></p>
                                                <?php if (($product['product_type'] ?? 'individual') === 'set' ? !empty($productComponents[(int)$product['id']]) : ((int)$product['has_sizes'] !== 1 || !empty($productSizes[(int)$product['id']]))): ?>
                                                    <form method="post" action="<?php echo cvcarts_h(cvcarts_url('/student/shop/index.php')); ?>" class="product-order-form" data-modal-form>
                                                        <input type="hidden" name="csrf_token" value="<?php echo cvcarts_h(cvcarts_csrf_token()); ?>">
                                                        <input type="hidden" name="product_id" value="<?php echo (int)$product['id']; ?>">
                                                        <?php if (($product['product_type'] ?? 'individual') === 'set'): ?>
                                                            <div class="product-variants">
                                                                <?php foreach ($productComponents[(int)$product['id']] as $component): ?>
                                                                    <?php if ($component['has_sizes']): ?>
                                                                        <fieldset class="form-field product-variant-field" data-requires-size="true">
                                                                            <legend class="form-label"><?php echo cvcarts_h($component['name']); ?> size</legend>
                                                                            <div class="size-option-group" role="radiogroup" aria-label="<?php echo cvcarts_h($component['name']); ?> size">
                                                                                <?php foreach ($component['sizes'] as $componentSize): ?>
                                                                                    <?php $componentSizeUnavailable = (int)$componentSize['stock'] < 1; ?>
                                                                                    <label class="size-option<?php echo $componentSizeUnavailable ? ' is-unavailable' : ''; ?>">
                                                                                        <input class="product-size set-component-size" type="radio" name="components[<?php echo (int)$component['id']; ?>]" value="<?php echo cvcarts_h($componentSize['size']); ?>" data-stock="<?php echo (int)$componentSize['stock']; ?>" data-price="<?php echo cvcarts_h(number_format((float)$componentSize['price'], 2, '.', '')); ?>" required <?php echo $componentSizeUnavailable ? 'disabled' : ''; ?>>
                                                                                        <span><?php echo cvcarts_h($componentSize['size']); ?></span>
                                                                                        <small><?php echo cvcarts_format_money((float)$componentSize['price']); ?> · <?php echo (int)$componentSize['stock']; ?> in stock</small>
                                                                                    </label>
                                                                                <?php endforeach; ?>
                                                                            </div>
                                                                            <?php if (empty($component['sizes'])): ?><p class="form-help">No active sizes are available.</p><?php endif; ?>
                                                                        </fieldset>
                                                                    <?php else: ?>
                                                                        <div class="form-field product-variant-field"><span class="form-label"><?php echo cvcarts_h($component['name']); ?></span><p class="form-help">Price: <?php echo cvcarts_format_money((float)$component['price']); ?> · Available stock: <?php echo (int)$component['stock']; ?></p><input type="hidden" class="set-component-static-stock" data-stock="<?php echo (int)$component['stock']; ?>" data-price="<?php echo cvcarts_h(number_format((float)$component['price'], 2, '.', '')); ?>" name="components[<?php echo (int)$component['id']; ?>]" value=""></div>
                                                                    <?php endif; ?>
                                                                <?php endforeach; ?>
                                                            </div>
                                                        <?php elseif ((int)$product['has_sizes'] === 1): ?>
                                                            <fieldset class="form-field product-variant-field">
                                                                <legend class="form-label">Choose size</legend>
                                                                <div class="size-option-group" role="radiogroup" aria-label="Product size">
                                                                    <?php foreach ($productSizes[(int)$product['id']] as $sizeRow): ?>
                                                                        <?php $sizeUnavailable = (int)$sizeRow['stock'] < 1; ?>
                                                                        <label class="size-option<?php echo $sizeUnavailable ? ' is-unavailable' : ''; ?>">
                                                                            <input class="product-size" type="radio" name="size" value="<?php echo cvcarts_h($sizeRow['size']); ?>" data-stock="<?php echo (int)$sizeRow['stock']; ?>" data-price="<?php echo cvcarts_h(number_format((float)$sizeRow['price'], 2, '.', '')); ?>" required <?php echo $sizeUnavailable ? 'disabled' : ''; ?>>
                                                                            <span><?php echo cvcarts_h($sizeRow['size']); ?></span>
                                                                            <small><?php echo cvcarts_format_money((float)$sizeRow['price']); ?> · <?php echo (int)$sizeRow['stock']; ?> in stock</small>
                                                                        </label>
                                                                    <?php endforeach; ?>
                                                                </div>
                                                            </fieldset>
                                                        <?php endif; ?>
                                                        <div class="purchase-controls">
                                                            <div class="form-field quantity-field">
                                                                <label class="form-label" for="quantity-<?php echo (int)$product['id']; ?>">Quantity</label>
                                                                <div class="quantity-selector">
                                                                    <button type="button" data-quantity-minus aria-label="Decrease quantity">−</button>
                                                                    <input id="quantity-<?php echo (int)$product['id']; ?>" class="form-control product-quantity" type="number" name="quantity" min="1" value="1" aria-label="Quantity">
                                                                    <button type="button" data-quantity-plus aria-label="Increase quantity">+</button>
                                                                </div>
                                                            </div>
                                                            <div class="action-row">
                                                                <button class="btn btn-small" type="submit" name="add_to_cart" value="1">Add to Cart</button>
                                                                <button class="btn btn-small" type="submit" name="buy_now" value="1" data-stock="<?php echo (int)$product['stock']; ?>" <?php echo (int)$product['has_sizes'] !== 1 && (int)$product['stock'] < 1 ? 'disabled' : ''; ?>>Buy Now</button>
                                                            </div>
                                                        </div>
                                                    </form>
                                                <?php else: ?><span class="status status-unavailable">No active sizes are available for this product.</span><?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </dialog>
                        </article>
                    <?php endforeach; ?>
                </section>
                <?php
                $shopParams = [
                    'search' => $search,
                    'category' => $category,
                    'product_type' => $productTypeFilter,
                    'sort' => $sort,
                ];
                ?>
                <nav class="pagination" aria-label="Product pages">
                    <span>Page <?php echo $page; ?> of <?php echo $totalPages; ?> · <?php echo number_format($totalProducts); ?> products</span>
                    <div class="pagination-pages">
                        <?php if ($page > 1): ?><a class="btn btn-small" href="<?php echo cvcarts_h(cvcarts_url('/student/shop/index.php?' . http_build_query($shopParams + ['page' => $page - 1]))); ?>">Previous</a><?php endif; ?>
                        <?php for ($pageNumber = max(1, $page - 2); $pageNumber <= min($totalPages, $page + 2); $pageNumber++): ?><a class="btn btn-small <?php echo $pageNumber === $page ? 'active' : ''; ?>" href="<?php echo cvcarts_h(cvcarts_url('/student/shop/index.php?' . http_build_query($shopParams + ['page' => $pageNumber]))); ?>" <?php echo $pageNumber === $page ? 'aria-current="page"' : ''; ?>><?php echo $pageNumber; ?></a><?php endfor; ?>
                        <?php if ($page < $totalPages): ?><a class="btn btn-small" href="<?php echo cvcarts_h(cvcarts_url('/student/shop/index.php?' . http_build_query($shopParams + ['page' => $page + 1]))); ?>">Next</a><?php endif; ?>
                    </div>
                </nav>
            <?php endif; ?>
        </main>
    </div>
    <script src="<?php echo cvcarts_h(cvcarts_url('/assets/js/modal.js?v=' . filemtime(__DIR__ . '/../../assets/js/modal.js'))); ?>"></script>
    <script>
        function bindProductGalleries() {
            document.querySelectorAll('[data-product-gallery]').forEach(function (gallery) {
                if (gallery.dataset.bound === 'true') return;
                gallery.dataset.bound = 'true';
                const main = gallery.querySelector('[data-gallery-main]');
                const thumbnails = Array.from(gallery.querySelectorAll('[data-gallery-image]'));
                const previous = gallery.querySelector('.gallery-prev');
                const next = gallery.querySelector('.gallery-next');
                let activeIndex = 0;

                function selectImage(index) {
                    if (!thumbnails.length) return;
                    activeIndex = (index + thumbnails.length) % thumbnails.length;
                    const thumbnail = thumbnails[activeIndex];
                    main.src = thumbnail.dataset.galleryImage;
                    thumbnails.forEach(function (item, itemIndex) {
                        item.classList.toggle('is-active', itemIndex === activeIndex);
                        item.toggleAttribute('aria-current', itemIndex === activeIndex);
                    });
                }
                thumbnails.forEach(function (thumbnail, index) {
                    thumbnail.addEventListener('click', function () { selectImage(index); });
                });
                if (previous) previous.addEventListener('click', function () { selectImage(activeIndex - 1); });
                if (next) next.addEventListener('click', function () { selectImage(activeIndex + 1); });
                previous.disabled = thumbnails.length < 2;
                next.disabled = thumbnails.length < 2;
            });
        }

        bindProductGalleries();
        document.addEventListener('cvcarts:content-updated', bindProductGalleries);

        function bindProductOrderForms() {
            document.querySelectorAll('.product-order-form').forEach(function (form) {
                if (form.dataset.stockHandlerBound === 'true') return;
                form.dataset.stockHandlerBound = 'true';
                const sizes = Array.from(form.querySelectorAll('.product-size'));
                const componentSizes = Array.from(form.querySelectorAll('.set-component-size'));
                const staticComponents = Array.from(form.querySelectorAll('.set-component-static-stock'));
                const requiredSizeFields = Array.from(form.querySelectorAll('.product-variant-field[data-requires-size="true"]'));
                const quantity = form.querySelector('.product-quantity');
                const buyNow = form.querySelector('button[name="buy_now"]');
                const addToCart = form.querySelector('button[name="add_to_cart"]');
                const stockLabel = form.closest('.product-details-copy').querySelector('[data-product-stock]');
                const priceDisplay = form.closest('.product-details-copy').querySelector('[data-price-display]');
                const minus = form.querySelector('[data-quantity-minus]');
                const plus = form.querySelector('[data-quantity-plus]');

                function updateStockControls() {
                    let selectionComplete = true;
                    let available = Number(buyNow.dataset.stock || 0);
                    let stockMessage = 'Available stock: ' + available;
                    let selectedPrice = null;

                    if (componentSizes.length || staticComponents.length || requiredSizeFields.length) {
                        available = Infinity;
                        const componentNames = Array.from(new Set(componentSizes.map(function (input) { return input.name; })));
                        if (componentNames.length < requiredSizeFields.length) selectionComplete = false;
                        componentNames.forEach(function (name) {
                            const selected = componentSizes.find(function (input) {
                                return input.name === name && input.checked;
                            });
                            if (!selected) {
                                selectionComplete = false;
                            } else {
                                available = Math.min(available, Number(selected.dataset.stock || 0));
                            }
                        });
                        staticComponents.forEach(function (component) {
                            available = Math.min(available, Number(component.dataset.stock || 0));
                        });
                        if (!Number.isFinite(available)) available = 0;
                        if (selectionComplete) {
                            selectedPrice = staticComponents.reduce(function (sum, component) {
                                return sum + Number(component.dataset.price || 0);
                            }, 0) + componentNames.reduce(function (sum, name) {
                                const selected = componentSizes.find(function (input) {
                                    return input.name === name && input.checked;
                                });
                                return sum + Number(selected ? selected.dataset.price : 0);
                            }, 0);
                        }
                        stockMessage = selectionComplete
                            ? 'Available stock for selected components: ' + available
                            : componentNames.length < requiredSizeFields.length
                                ? 'No active sizes are available for one or more items.'
                                : 'Select a size for each component.';
                    } else if (sizes.length) {
                        const selected = sizes.find(function (input) { return input.checked; });
                        selectionComplete = Boolean(selected);
                        available = selected ? Number(selected.dataset.stock || 0) : 0;
                        selectedPrice = selected ? Number(selected.dataset.price || 0) : null;
                        stockMessage = selected
                            ? 'Available stock for selected size: ' + available
                            : 'Choose a size to see available stock.';
                    }

                    let count = Math.max(1, Math.floor(Number(quantity.value) || 1));
                    if (selectionComplete && available > 0) {
                        count = Math.min(count, available);
                        quantity.max = String(available);
                    } else {
                        quantity.removeAttribute('max');
                    }
                    quantity.value = String(count);
                    const cannotPurchase = !selectionComplete || available < 1;
                    buyNow.disabled = cannotPurchase || count > available;
                    addToCart.disabled = cannotPurchase || count > available;
                    if (minus) minus.disabled = count <= 1;
                    if (plus) plus.disabled = cannotPurchase || count >= available;
                    if (stockLabel) stockLabel.textContent = stockMessage;
                    if (priceDisplay && (componentSizes.length || staticComponents.length || requiredSizeFields.length || sizes.length)) {
                        priceDisplay.textContent = selectedPrice === null
                            ? (priceDisplay.dataset.defaultPrice
                                ? new Intl.NumberFormat(undefined, { style: 'currency', currency: 'PHP' }).format(Number(priceDisplay.dataset.defaultPrice))
                                : (componentSizes.length || staticComponents.length || requiredSizeFields.length
                                    ? 'Choose sizes to see total price'
                                    : 'Choose a size to see price'))
                            : new Intl.NumberFormat(undefined, { style: 'currency', currency: 'PHP' }).format(selectedPrice);
                    }
                }

                if (minus) minus.addEventListener('click', function () {
                    quantity.value = String(Math.max(1, (Number(quantity.value) || 1) - 1));
                    updateStockControls();
                });
                if (plus) plus.addEventListener('click', function () {
                    quantity.value = String((Number(quantity.value) || 1) + 1);
                    updateStockControls();
                });
                sizes.forEach(function (input) { input.addEventListener('change', updateStockControls); });
                componentSizes.forEach(function (input) { input.addEventListener('change', updateStockControls); });
                quantity.addEventListener('input', updateStockControls);
                quantity.addEventListener('change', updateStockControls);
                updateStockControls();
            });
        }
        bindProductOrderForms();
        document.addEventListener('cvcarts:content-updated', bindProductOrderForms);
    </script>
</body>
</html>
