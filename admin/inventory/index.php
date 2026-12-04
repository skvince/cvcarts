<?php
require __DIR__ . '/../../includes/auth.php';
require __DIR__ . '/../../includes/pages/admin_chrome.php';
cvcarts_require_login('admin');
$db = cvcarts_db();
$user = cvcarts_user();
$alerts = cvcarts_admin_alerts($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    cvcarts_require_csrf();

    if (isset($_POST['add_product'])) {
        $name = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
        $category = is_string($_POST['category'] ?? null) ? trim($_POST['category']) : '';
        $description = is_string($_POST['description'] ?? null) ? trim($_POST['description']) : '';
        $imageUrl = '';
        $uploadedImages = [];
        $price = filter_var(is_string($_POST['price'] ?? null) ? $_POST['price'] : '', FILTER_VALIDATE_FLOAT);
        $productType = ($_POST['product_type'] ?? 'individual') === 'set' ? 'set' : 'individual';
        $hasSizes = ($_POST['has_sizes'] ?? '0') === '1';
        $stockInput = is_string($_POST['stock'] ?? null) ? $_POST['stock'] : '';
        $stock = $productType === 'set' || ($hasSizes && $stockInput === '') ? 0 : filter_var($stockInput, FILTER_VALIDATE_INT);
        $sizes = [];
        $sizeError = null;
        $components = [];
        $componentError = null;
        try {
            $sizes = cvcarts_parse_size_stock_list(is_string($_POST['sizes'] ?? null) ? $_POST['sizes'] : '', $price === false ? 0.0 : (float)$price);
        } catch (InvalidArgumentException $e) {
            $sizeError = $e->getMessage();
        }
        try {
            if ($productType === 'set') {
                $components = cvcarts_parse_component_form_input($_POST['components'] ?? [], $price === false ? 0.0 : (float)$price);
            }
        } catch (InvalidArgumentException $e) {
            $componentError = $e->getMessage();
        }
        $imageIsValid = true;
        try {
            $uploadedImages = cvcarts_store_product_images($_FILES['image_files'] ?? $_FILES['image_file'] ?? []);
            $imageUrl = $uploadedImages[0] ?? '';
        } catch (RuntimeException $e) {
            $imageIsValid = false;
            cvcarts_flash('error', $e->getMessage());
        }

        if ($name === '' || strlen($name) > 150 || $category === '' || strlen($category) > 100 || strlen($description) > 5000
            || $price === false || !is_finite((float)$price) || $price < 0 || $stock === false || $stock < 0 || !$imageIsValid || $sizeError !== null || $componentError !== null || ($productType === 'individual' && $hasSizes && !$sizes)) {
            foreach ($uploadedImages as $uploadedImage) {
                cvcarts_remove_product_image($uploadedImage);
            }
            cvcarts_flash('error', $componentError ?? $sizeError ?? ($productType === 'individual' && $hasSizes && !$sizes
                ? 'Add at least one size and its stock for a sized product.'
                : 'Enter valid product details and a non-negative price and stock, and upload a valid image if desired.'));
        } else {
            $db->beginTransaction();
            try {
                $db->prepare('INSERT INTO products (name, description, category, barcode, price, stock, has_sizes, product_type, image_url, is_active) VALUES (:name, :description, :category, NULL, :price, 0, 0, :product_type, :image_url, 1)')->execute([
                    'name' => $name, 'description' => $description ?: null, 'category' => $category, 'price' => $price,
                    'product_type' => $productType, 'image_url' => $imageUrl ?: null,
                ]);
                $productId = (int)$db->lastInsertId();
                cvcarts_append_product_images($db, $productId, $uploadedImages);
                if ($productType === 'set') {
                    cvcarts_update_product_components($db, $productId, $components, (int)$user['id']);
                } else {
                    cvcarts_update_product_inventory($db, $productId, $hasSizes, (int)$stock, $sizes, (int)$user['id']);
                }
                cvcarts_emit_realtime_event($db, 'product.updated', 'admin');
                cvcarts_emit_realtime_event($db, 'catalog.updated', 'public');
                $db->commit();
                cvcarts_flash('success', 'Product added to inventory.');
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                foreach ($uploadedImages as $uploadedImage) {
                    cvcarts_remove_product_image($uploadedImage);
                }
                error_log('CVCarts product creation failed: ' . $e->getMessage());
                cvcarts_flash('error', $e instanceof InvalidArgumentException ? $e->getMessage() : 'Product could not be added. Please try again.');
            }
        }
        cvcarts_redirect(cvcarts_url('/admin/inventory/index.php'));
    }

    if (isset($_POST['remove_product_images'])) {
        $productId = filter_var($_POST['product_id'] ?? '', FILTER_VALIDATE_INT);
        $rawImageIds = $_POST['remove_image_ids'] ?? [];
        if (!$productId || !is_array($rawImageIds) || !$rawImageIds) {
            cvcarts_flash('error', 'Select at least one product photo to remove.');
            cvcarts_redirect(cvcarts_url('/admin/inventory/index.php'));
        }

        $imageIds = [];
        foreach ($rawImageIds as $rawImageId) {
            if (!is_string($rawImageId) && !is_int($rawImageId)) {
                cvcarts_flash('error', 'The selected product photos are invalid.');
                cvcarts_redirect(cvcarts_url('/admin/inventory/index.php'));
            }
            $imageId = filter_var($rawImageId, FILTER_VALIDATE_INT);
            if ($imageId === false || $imageId < 1) {
                cvcarts_flash('error', 'The selected product photos are invalid.');
                cvcarts_redirect(cvcarts_url('/admin/inventory/index.php'));
            }
            $imageIds[] = (int)$imageId;
        }
        $imageIds = array_values(array_unique($imageIds));

        $db->beginTransaction();
        try {
            $productQuery = $db->prepare('SELECT image_url FROM products WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
            $productQuery->execute(['id' => $productId]);
            $product = $productQuery->fetch(PDO::FETCH_ASSOC);
            if (!$product) {
                throw new RuntimeException('This product is no longer available for editing.');
            }

            $imagePlaceholders = [];
            $imageParams = ['product_id' => $productId];
            foreach ($imageIds as $index => $imageId) {
                $parameter = 'image_id_' . $index;
                $imagePlaceholders[] = ':' . $parameter;
                $imageParams[$parameter] = $imageId;
            }
            $imagesQuery = $db->prepare('SELECT id, image_url FROM product_images WHERE product_id = :product_id AND id IN (' . implode(', ', $imagePlaceholders) . ') FOR UPDATE');
            $imagesQuery->execute($imageParams);
            $selectedImages = $imagesQuery->fetchAll(PDO::FETCH_ASSOC);
            if (count($selectedImages) !== count($imageIds)) {
                throw new RuntimeException('Some selected photos no longer belong to this product. Refresh and try again.');
            }

            $removedImageUrls = array_values(array_unique(array_column($selectedImages, 'image_url')));
            $deleteImages = $db->prepare('DELETE FROM product_images WHERE product_id = :product_id AND id IN (' . implode(', ', $imagePlaceholders) . ')');
            $deleteImages->execute($imageParams);

            if (is_string($product['image_url']) && in_array($product['image_url'], $removedImageUrls, true)) {
                $remainingImageQuery = $db->prepare('SELECT image_url FROM product_images WHERE product_id = :product_id ORDER BY sort_order, id LIMIT 1');
                $remainingImageQuery->execute(['product_id' => $productId]);
                $remainingImage = $remainingImageQuery->fetchColumn();
                $db->prepare('UPDATE products SET image_url = :image_url WHERE id = :id')
                    ->execute(['image_url' => $remainingImage === false ? null : $remainingImage, 'id' => $productId]);
            }

            cvcarts_emit_realtime_event($db, 'product.updated', 'admin');
            cvcarts_emit_realtime_event($db, 'catalog.updated', 'public');
            $imageReferenceQuery = $db->prepare('SELECT 1 FROM products WHERE image_url = :primary_image_url UNION ALL SELECT 1 FROM product_images WHERE image_url = :gallery_image_url LIMIT 1');
            $imagesToRemove = [];
            foreach ($removedImageUrls as $removedImageUrl) {
                $imageReferenceQuery->execute([
                    'primary_image_url' => $removedImageUrl,
                    'gallery_image_url' => $removedImageUrl,
                ]);
                if (!$imageReferenceQuery->fetchColumn()) {
                    $imagesToRemove[] = $removedImageUrl;
                }
            }
            $db->commit();

            foreach ($imagesToRemove as $imageToRemove) {
                cvcarts_remove_product_image($imageToRemove);
            }

            cvcarts_flash('success', count($selectedImages) === 1 ? 'Product photo removed.' : 'Selected product photos removed.');
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($e instanceof RuntimeException && !($e instanceof PDOException)) {
                cvcarts_flash('error', $e->getMessage());
            } else {
                error_log('CVCarts product photo removal failed: ' . $e->getMessage());
                cvcarts_flash('error', 'The selected product photos could not be removed. Please try again.');
            }
        }
        cvcarts_redirect(cvcarts_url('/admin/inventory/index.php'));
    }

    if (isset($_POST['update_product'])) {
        $productId = filter_var($_POST['product_id'] ?? '', FILTER_VALIDATE_INT);
        $name = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
        $category = is_string($_POST['category'] ?? null) ? trim($_POST['category']) : '';
        $description = is_string($_POST['description'] ?? null) ? trim($_POST['description']) : '';
        $imageUrl = '';
        $uploadedImages = [];
        $price = filter_var(is_string($_POST['price'] ?? null) ? $_POST['price'] : '', FILTER_VALIDATE_FLOAT);
        $productType = ($_POST['product_type'] ?? 'individual') === 'set' ? 'set' : 'individual';
        $hasSizes = ($_POST['has_sizes'] ?? '0') === '1';
        $stockInput = is_string($_POST['stock'] ?? null) ? $_POST['stock'] : '';
        $stock = $productType === 'set' || ($hasSizes && $stockInput === '') ? 0 : filter_var($stockInput, FILTER_VALIDATE_INT);
        $sizes = [];
        $sizeError = null;
        $components = [];
        $componentError = null;
        try {
            $sizes = cvcarts_parse_size_stock_list(is_string($_POST['sizes'] ?? null) ? $_POST['sizes'] : '', $price === false ? 0.0 : (float)$price);
        } catch (InvalidArgumentException $e) {
            $sizeError = $e->getMessage();
        }
        try {
            if ($productType === 'set') {
                $components = cvcarts_parse_component_form_input($_POST['components'] ?? [], $price === false ? 0.0 : (float)$price);
            }
        } catch (InvalidArgumentException $e) {
            $componentError = $e->getMessage();
        }
        $currentProduct = $db->prepare('SELECT image_url FROM products WHERE id = :id AND deleted_at IS NULL LIMIT 1');
        $currentProduct->execute(['id' => $productId]);
        $currentProductRow = $currentProduct->fetch(PDO::FETCH_ASSOC);
        if (!$productId || !$currentProductRow) {
            cvcarts_flash('error', 'This product is no longer available for editing.');
            cvcarts_redirect(cvcarts_url('/admin/inventory/index.php'));
        }
        $existingImage = $currentProductRow['image_url'];
        $imageUrl = is_string($existingImage) ? $existingImage : '';
        $imageIsValid = true;
        try {
            $uploadedImages = cvcarts_store_product_images($_FILES['image_files'] ?? $_FILES['image_file'] ?? []);
            if ($imageUrl === '' && isset($uploadedImages[0])) {
                $imageUrl = $uploadedImages[0];
            }
        } catch (RuntimeException $e) {
            $imageIsValid = false;
            cvcarts_flash('error', $e->getMessage());
        }

        if (!$productId || $name === '' || strlen($name) > 150 || $category === '' || strlen($category) > 100 || strlen($description) > 5000
            || $price === false || !is_finite((float)$price) || $price < 0 || $stock === false || $stock < 0 || !$imageIsValid || $sizeError !== null || $componentError !== null || ($productType === 'individual' && $hasSizes && !$sizes)) {
            foreach ($uploadedImages as $uploadedImage) {
                cvcarts_remove_product_image($uploadedImage);
            }
            cvcarts_flash('error', $componentError ?? $sizeError ?? ($productType === 'individual' && $hasSizes && !$sizes
                ? 'Add at least one size and its stock for a sized product.'
                : 'Enter valid product details and a non-negative price and stock, and upload a valid image if desired.'));
        } else {
            $db->beginTransaction();
            try {
                $editLock = $db->prepare('SELECT id FROM products WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
                $editLock->execute(['id' => $productId]);
                if ($editLock->fetchColumn() === false) {
                    throw new RuntimeException('This product is no longer available for editing.');
                }
                $db->prepare('UPDATE products SET name = :name, description = :description, category = :category, price = :price, product_type = :product_type, image_url = :image_url WHERE id = :id AND deleted_at IS NULL')
                    ->execute([
                        'name' => $name, 'description' => $description ?: null, 'category' => $category, 'price' => $price,
                        'product_type' => $productType, 'image_url' => $imageUrl ?: null, 'id' => $productId,
                    ]);
                cvcarts_append_product_images($db, (int)$productId, $uploadedImages);
                if ($productType === 'set') {
                    $db->prepare('UPDATE product_sizes SET is_active = 0 WHERE product_id = :product_id')
                        ->execute(['product_id' => $productId]);
                    $db->prepare('UPDATE products SET has_sizes = 0 WHERE id = :id')
                        ->execute(['id' => $productId]);
                    cvcarts_update_product_components($db, (int)$productId, $components, (int)$user['id']);
                } else {
                    $db->prepare('UPDATE product_components SET is_active = 0 WHERE product_id = :product_id')
                        ->execute(['product_id' => $productId]);
                    cvcarts_update_product_inventory($db, (int)$productId, $hasSizes, (int)$stock, $sizes, (int)$user['id']);
                }
                cvcarts_emit_realtime_event($db, 'product.updated', 'admin');
                cvcarts_emit_realtime_event($db, 'catalog.updated', 'public');
                $db->commit();
                cvcarts_flash('success', 'Product details updated.');
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                foreach ($uploadedImages as $uploadedImage) {
                    cvcarts_remove_product_image($uploadedImage);
                }
                error_log('CVCarts product update failed: ' . $e->getMessage());
                cvcarts_flash('error', $e instanceof InvalidArgumentException ? $e->getMessage() : 'Product details could not be updated. Please try again.');
            }
        }
        cvcarts_redirect(cvcarts_url('/admin/inventory/index.php'));
    }

    if (isset($_POST['restore_product'])) {
        $productId = filter_var($_POST['product_id'] ?? '', FILTER_VALIDATE_INT);
        if (!$productId) {
            cvcarts_flash('error', 'Choose a valid product.');
            cvcarts_redirect(cvcarts_url('/admin/inventory/index.php'));
        }
        $db->beginTransaction();
        try {
            $productQuery = $db->prepare('SELECT is_active, deleted_at FROM products WHERE id = :id FOR UPDATE');
            $productQuery->execute(['id' => $productId]);
            $product = $productQuery->fetch(PDO::FETCH_ASSOC);
            if (!$product) {
                throw new RuntimeException('The product could not be found.');
            }
            if ($product['deleted_at'] !== null) {
                throw new RuntimeException('This product has already been deleted.');
            }
            if ((int)$product['is_active'] === 1) {
                throw new RuntimeException('This product is already active.');
            }
            $db->prepare('UPDATE products SET is_active = 1 WHERE id = :id')->execute(['id' => $productId]);
            $db->prepare('INSERT INTO admin_activity (admin_id, action, details) VALUES (:admin_id, :action, :details)')
                ->execute([
                    'admin_id' => $user['id'],
                    'action' => 'Product restored',
                    'details' => 'Product ID ' . $productId . ' restored to the shop.',
                ]);
            cvcarts_emit_realtime_event($db, 'product.updated', 'admin');
            cvcarts_emit_realtime_event($db, 'catalog.updated', 'public');
            $db->commit();
            cvcarts_flash('success', 'Product restored to the shop.');
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            cvcarts_flash('error', $e instanceof RuntimeException ? $e->getMessage() : 'The product availability could not be updated.');
        }
        cvcarts_redirect(cvcarts_url('/admin/inventory/index.php'));
    }

    if (isset($_POST['delete_product'])) {
        $productId = filter_var($_POST['product_id'] ?? '', FILTER_VALIDATE_INT);
        if (!$productId) {
            cvcarts_flash('error', 'Choose a valid product.');
            cvcarts_redirect(cvcarts_url('/admin/inventory/index.php'));
        }
        $db->beginTransaction();
        try {
            $productQuery = $db->prepare('SELECT is_active, deleted_at FROM products WHERE id = :id FOR UPDATE');
            $productQuery->execute(['id' => $productId]);
            $product = $productQuery->fetch(PDO::FETCH_ASSOC);
            if (!$product) {
                throw new RuntimeException('The product could not be found.');
            }
            if ($product['deleted_at'] !== null) {
                throw new RuntimeException('This product has already been deleted.');
            }
            $cartQuery = $db->prepare('SELECT id FROM cart_items WHERE product_id = :id LIMIT 1 FOR UPDATE');
            $cartQuery->execute(['id' => $productId]);
            $hasCartItems = $cartQuery->fetchColumn() !== false;
            if ((int)$product['is_active'] !== 1 && !$hasCartItems) {
                throw new RuntimeException('Only products in the Shop or a student cart can be deleted.');
            }
            $cartDelete = $db->prepare('DELETE FROM cart_items WHERE product_id = :id');
            $cartDelete->execute(['id' => $productId]);
            $removedCartItems = $cartDelete->rowCount();
            $delete = $db->prepare('UPDATE products SET is_active = 0, deleted_at = CURRENT_TIMESTAMP WHERE id = :id AND deleted_at IS NULL');
            $delete->execute(['id' => $productId]);
            if ($delete->rowCount() !== 1) {
                throw new RuntimeException('The product could not be found.');
            }
            $db->prepare('INSERT INTO admin_activity (admin_id, action, details) VALUES (:admin_id, :action, :details)')
                ->execute(['admin_id' => $user['id'], 'action' => 'Product deleted', 'details' => 'Product ID ' . $productId . ' removed from inventory.']);
            cvcarts_emit_realtime_event($db, 'product.updated', 'admin');
            cvcarts_emit_realtime_event($db, 'catalog.updated', 'public');
            $db->commit();
            cvcarts_flash('success', $removedCartItems > 0
                ? 'Product removed from the Shop and active carts. Existing order and inventory history is preserved.'
                : 'Product removed from the Shop. Existing order and inventory history is preserved.');
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($e instanceof PDOException || !($e instanceof RuntimeException)) {
                error_log('CVCarts product deletion failed: ' . $e->getMessage());
                cvcarts_flash('error', 'The product could not be deleted. Please try again.');
            } else {
                cvcarts_flash('error', $e->getMessage());
            }
        }
        cvcarts_redirect(cvcarts_url('/admin/inventory/index.php'));
    }
}

$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$categoryFilter = is_string($_GET['category'] ?? null) ? trim($_GET['category']) : '';
$stockFilter = is_string($_GET['stock_status'] ?? null) ? $_GET['stock_status'] : '';
$sizeFilter = is_string($_GET['size_type'] ?? null) ? $_GET['size_type'] : '';
$sort = is_string($_GET['sort'] ?? null) ? $_GET['sort'] : 'newest';
$pageSizeInput = filter_var($_GET['per_page'] ?? 25, FILTER_VALIDATE_INT);
$pageSize = in_array($pageSizeInput, [10, 25, 50], true) ? $pageSizeInput : 25;
$page = max(1, (int)($_GET['page'] ?? 1));
$sortOptions = [
    'price_asc' => 'price ASC, name ASC, is_active DESC, id ASC',
    'price_desc' => 'price DESC, name ASC, is_active DESC, id ASC',
    'stock_asc' => 'stock ASC, name ASC, is_active DESC, id ASC',
    'stock_desc' => 'stock DESC, name ASC, is_active DESC, id ASC',
    'newest' => 'created_at DESC, is_active DESC, id DESC',
    'oldest' => 'created_at ASC, is_active DESC, id ASC',
];
if (!isset($sortOptions[$sort])) {
    $sort = 'newest';
}
$where = ['deleted_at IS NULL'];
$params = [];
if ($search !== '') {
    $where[] = '(name LIKE :search_name OR category LIKE :search_category OR description LIKE :search_description)';
    $searchTerm = '%' . $search . '%';
    $params += ['search_name' => $searchTerm, 'search_category' => $searchTerm, 'search_description' => $searchTerm];
}
if ($categoryFilter !== '') {
    $where[] = 'category = :category';
    $params['category'] = $categoryFilter;
}
if (in_array($stockFilter, ['in_stock', 'low_stock'], true)) {
    $where[] = $stockFilter === 'in_stock' ? 'stock >= 10' : 'stock < 10';
}
if (in_array($sizeFilter, ['with_sizes', 'without_sizes'], true)) {
    $where[] = $sizeFilter === 'with_sizes'
        ? '(has_sizes = 1 OR EXISTS (SELECT 1 FROM product_components pc WHERE pc.product_id = products.id AND pc.is_active = 1 AND pc.has_sizes = 1))'
        : '(has_sizes = 0 AND NOT EXISTS (SELECT 1 FROM product_components pc WHERE pc.product_id = products.id AND pc.is_active = 1 AND pc.has_sizes = 1))';
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$countQuery = $db->prepare('SELECT COUNT(*) FROM products' . $whereSql);
$countQuery->execute($params);
$totalProducts = (int)$countQuery->fetchColumn();
$totalPages = max(1, (int)ceil($totalProducts / $pageSize));
$page = min($page, $totalPages);
$stmt = $db->prepare(
    'SELECT products.*,
        (SELECT COUNT(*) FROM cart_items ci WHERE ci.product_id = products.id) AS cart_item_count
     FROM products' . $whereSql . ' ORDER BY ' . $sortOptions[$sort] . ' LIMIT :limit OFFSET :offset'
);
foreach ($params as $key => $value) {
    $stmt->bindValue(':' . $key, $value);
}
$stmt->bindValue(':limit', $pageSize, PDO::PARAM_INT);
$stmt->bindValue(':offset', ($page - 1) * $pageSize, PDO::PARAM_INT);
$stmt->execute();
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);
$productImages = [];
$productImageRows = [];
$productIds = array_map(static function (array $product): int {
    return (int)$product['id'];
}, $products);
if ($productIds) {
    $imagePlaceholders = implode(', ', array_fill(0, count($productIds), '?'));
    $imageQuery = $db->prepare('SELECT id, product_id, image_url FROM product_images WHERE product_id IN (' . $imagePlaceholders . ') ORDER BY product_id, sort_order, id');
    $imageQuery->execute($productIds);
    foreach ($imageQuery->fetchAll(PDO::FETCH_ASSOC) as $imageRow) {
        $productId = (int)$imageRow['product_id'];
        $imageUrl = cvcarts_product_image_url($imageRow['image_url']);
        $productImages[$productId][] = $imageUrl;
        $productImageRows[$productId][] = ['id' => (int)$imageRow['id'], 'url' => $imageUrl];
    }
}
foreach ($products as $product) {
    $productId = (int)$product['id'];
    if (empty($productImages[$productId])) {
        $fallbackImage = cvcarts_product_image_url($product['image_url'] ?? '');
        $productImages[$productId] = [$fallbackImage];
        $productImageRows[$productId] = [['id' => null, 'url' => $fallbackImage]];
    }
}
$categories = $db->query('SELECT DISTINCT category FROM products WHERE deleted_at IS NULL AND category <> "" ORDER BY category')->fetchAll(PDO::FETCH_COLUMN);
$sizeQuery = $db->query("SELECT product_id, id, size, stock, price, is_active FROM product_sizes ORDER BY product_id, CASE UPPER(TRIM(size)) WHEN 'XS' THEN 1 WHEN 'S' THEN 2 WHEN 'M' THEN 3 WHEN 'L' THEN 4 WHEN 'XL' THEN 5 WHEN 'XXL' THEN 6 WHEN 'XXXL' THEN 7 ELSE 8 END, size");
$productSizes = [];
foreach ($sizeQuery->fetchAll(PDO::FETCH_ASSOC) as $sizeRow) {
    $productSizes[(int)$sizeRow['product_id']][] = $sizeRow;
}
$componentQuery = $db->query("SELECT pc.id, pc.product_id, pc.name, pc.has_sizes, pc.stock, pc.price, pc.is_active, cs.size, cs.stock AS size_stock, cs.price AS size_price, cs.is_active AS size_is_active FROM product_components pc LEFT JOIN component_sizes cs ON cs.component_id = pc.id ORDER BY pc.id, CASE UPPER(TRIM(cs.size)) WHEN 'XS' THEN 1 WHEN 'S' THEN 2 WHEN 'M' THEN 3 WHEN 'L' THEN 4 WHEN 'XL' THEN 5 WHEN 'XXL' THEN 6 WHEN 'XXXL' THEN 7 ELSE 8 END, cs.size");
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
            'is_active' => (int)$componentRow['is_active'],
            'sizes' => [],
        ];
    }
    if ($componentRow['size'] !== null) {
        $productComponents[$productId][$componentId]['sizes'][] = [
            'size' => $componentRow['size'],
            'stock' => (int)$componentRow['size_stock'],
            'price' => (float)$componentRow['size_price'],
            'is_active' => (int)$componentRow['size_is_active'],
        ];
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
    <title>CVCarts | Inventory</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" integrity="sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+" crossorigin="anonymous">
    <link rel="stylesheet" href="<?php echo cvcarts_h(cvcarts_url('/assets/css/shared/shared.css?v=' . filemtime(__DIR__ . '/../../assets/css/shared/shared.css'))); ?>">
    <link rel="stylesheet" href="<?php echo cvcarts_h(cvcarts_url('/assets/css/admin/inventory.css?v=' . filemtime(__DIR__ . '/../../assets/css/admin/inventory.css'))); ?>">
</head>
<body>
    <?php cvcarts_admin_header($user, $alerts); ?>
    <div class="app-layout">
        <?php cvcarts_admin_sidebar('inventory'); ?>
        <main class="main-content">
            <div class="page-heading"><div><h1>Inventory</h1><p>Manage products, prices, images, stock, and availability.</p></div><button class="btn" type="button" data-modal-open="add-product-dialog"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add Item</button></div>
            <?php foreach ($flashes as $flash): ?><div class="flash-message <?php echo $flash['type'] === 'error' ? 'error' : ($flash['type'] === 'warning' ? 'warning' : ''); ?>" data-app-alert="true" data-alert-type="<?php echo cvcarts_h($flash['type']); ?>" data-alert-title="<?php echo $flash['type'] === 'error' ? 'Something Went Wrong' : ($flash['type'] === 'warning' ? 'Warning' : 'Success'); ?>" role="status"><?php echo cvcarts_h($flash['message']); ?></div>            <?php endforeach; ?>

            <section class="panel inventory-filter-panel" aria-label="Inventory search and filters">
                <form class="filter-form" data-filter-form method="get" action="<?php echo cvcarts_h(cvcarts_url('/admin/inventory/index.php')); ?>">
                    <label>Search
                        <span class="search-input-wrap">
                            <i class="bi bi-search" aria-hidden="true"></i>
                            <input class="form-control" id="toolbar-search" type="search" name="search" value="<?php echo cvcarts_h($search); ?>" placeholder="Search">
                        </span>
                    </label>
                    <label>Category
                        <select class="form-select" id="toolbar-category" name="category">
                            <option value="">All categories</option>
                            <?php foreach ($categories as $category): ?><option value="<?php echo cvcarts_h($category); ?>" <?php echo $categoryFilter === $category ? 'selected' : ''; ?>><?php echo cvcarts_h($category); ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label>Stock status
                        <select class="form-select" id="toolbar-stock" name="stock_status">
                            <option value="" <?php echo $stockFilter === '' ? 'selected' : ''; ?>>All stock</option>
                            <option value="in_stock" <?php echo $stockFilter === 'in_stock' ? 'selected' : ''; ?>>In stock</option>
                            <option value="low_stock" <?php echo $stockFilter === 'low_stock' ? 'selected' : ''; ?>>Low stock</option>
                        </select>
                    </label>
                    <label>Product type
                        <select class="form-select" id="toolbar-size-type" name="size_type">
                            <option value="">All products</option>
                            <option value="with_sizes" <?php echo $sizeFilter === 'with_sizes' ? 'selected' : ''; ?>>Size-based</option>
                            <option value="without_sizes" <?php echo $sizeFilter === 'without_sizes' ? 'selected' : ''; ?>>Regular stock</option>
                        </select>
                    </label>
                    <label>Sort by
                        <select class="form-select" id="toolbar-sort" name="sort">
                            <?php foreach (['price_asc' => 'Price: low to high', 'price_desc' => 'Price: high to low', 'stock_asc' => 'Stock: low to high', 'stock_desc' => 'Stock: high to low', 'newest' => 'Newest first', 'oldest' => 'Oldest first'] as $value => $label): ?>
                                <option value="<?php echo cvcarts_h($value); ?>" <?php echo $sort === $value ? 'selected' : ''; ?>><?php echo cvcarts_h($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <div class="filter-actions">
                        <button class="btn" type="submit" data-loading-label="Applying…">Apply Filters</button>
                        <a class="btn btn-secondary" data-filter-reset href="<?php echo cvcarts_h(cvcarts_url('/admin/inventory/index.php')); ?>">Reset Filters</a>
                    </div>
                </form>
            </section>

            <dialog id="add-product-dialog" class="app-modal" aria-labelledby="add-product-title">
                <div class="modal-shell">
                    <header class="modal-header">
                        <div>
                            <h2 id="add-product-title">Add Inventory Item</h2>
                            <p>Enter product details and inventory settings.</p>
                        </div>
                        <button class="modal-close" type="button" data-modal-close aria-label="Close">×</button>
                    </header>
                    <form method="post" enctype="multipart/form-data" action="<?php echo cvcarts_h(cvcarts_url('/admin/inventory/index.php')); ?>" data-modal-form>
                        <div class="modal-body form-grid">
                            <input type="hidden" name="csrf_token" value="<?php echo cvcarts_h(cvcarts_csrf_token()); ?>">
                            <input type="hidden" name="add_product" value="1">
                            <div class="form-field"><label class="form-label" for="product-name">Item</label><input class="form-control" id="product-name" name="name" required></div>
                            <div class="form-field"><label class="form-label" for="product-category">Category</label><input class="form-control" id="product-category" name="category" placeholder="Uniform, Supplies, etc." required><p class="form-help">Uniform products can use independent sizes.</p></div>
                            <div class="form-field"><label class="form-label" for="product-type">Product type</label><select class="form-select product-type" id="product-type" name="product_type"><option value="individual">Individual Product</option><option value="set">Set Product</option></select></div>
                            <div class="form-field"><label class="form-label" for="product-price">Price</label><input class="form-control" id="product-price" type="number" step="0.01" min="0" name="price" required></div>
                            <div class="form-field individual-stock-settings"><div class="form-field"><label class="form-label" for="product-has-sizes">Does this individual product have sizes?</label><select class="form-select" id="product-has-sizes" name="has_sizes"><option value="0">No</option><option value="1">Yes</option></select></div>
                            <div class="form-field regular-stock-field"><label class="form-label" for="product-stock">Regular stock</label><input class="form-control" id="product-stock" type="number" min="0" name="stock" value="0" required></div>
                            <div class="form-field size-stock-field" hidden><input type="hidden" class="size-stock-input" id="product-sizes" name="sizes"><button class="btn btn-small" type="button" data-modal-open="size-manager-dialog" data-size-manager="product-sizes">Manage Sizes, Prices and Stock</button><p class="form-help" data-size-summary="product-sizes">No size inventory configured.</p></div></div>
                            <div class="form-field set-component-settings" hidden>
                                <span class="form-label">Set components, prices and stock</span>
                                <div class="component-editor" data-component-editor data-form-key="add" data-initial-components="[]">
                                    <div class="component-rows" data-component-rows></div>
                                    <button class="btn btn-small btn-secondary" type="button" data-component-add>Add Component</button>
                                </div>
                                <p class="form-help">Set each component price independently. Sized components can have a different price for every size.</p>
                            </div>
                            <div class="form-field"><label class="form-label" for="product-description">Description</label><textarea class="form-control" id="product-description" name="description" rows="3"></textarea></div>
                            <div class="form-field"><label class="form-label" for="product-image-upload">Product photos</label><input class="form-control" id="product-image-upload" type="file" name="image_files[]" accept="image/*" multiple data-image-previews="#product-image-previews" data-image-resize="true"><p class="form-help">Choose up to 5 photos. Large photos are resized before upload; each processed photo can be up to 3.5 MB.</p><div id="product-image-previews" class="inventory-image-preview-list" aria-live="polite"></div></div>
                        </div>
                        <footer class="modal-footer"><button class="btn btn-small" type="button" data-modal-close>Cancel</button><button class="btn" type="submit">Save Product</button></footer>
                    </form>
                </div>
            </dialog>
            <template id="component-row-template">
                <div class="component-config-row">
                    <div class="form-field"><label class="form-label">Component name</label><input class="form-control component-name" name="components[__INDEX__][name]" maxlength="100" required></div>
                    <div class="form-field"><label class="form-label">Component inventory</label><select class="form-select component-sizing-toggle"><option value="1">Requires sizing</option><option value="0">Simple stock</option></select><input type="hidden" class="component-has-sizes" name="components[__INDEX__][has_sizes]" value="1"></div>
                    <div class="form-field component-base-price-field" hidden><label class="form-label">Component price</label><input class="form-control component-price-input" type="number" min="0" max="99999999.99" step="0.01" name="components[__INDEX__][price]" value="0.00" required></div>
                    <div class="form-field component-size-settings"><input type="hidden" class="component-size-input" id="component-sizes-__FORM_KEY__-__INDEX__" name="components[__INDEX__][sizes]"><button class="btn btn-small" type="button" data-modal-open="size-manager-dialog" data-size-manager="component-sizes-__FORM_KEY__-__INDEX__">Manage Sizes and Stock</button><p class="form-help" data-size-summary="component-sizes-__FORM_KEY__-__INDEX__">No size inventory configured.</p></div>
                    <div class="form-field component-stock-settings" hidden><label class="form-label">Available stock</label><input class="form-control component-stock-input" type="number" min="0" step="1" name="components[__INDEX__][stock]" value="0" required></div>
                    <button class="btn btn-small btn-secondary component-remove" type="button" data-component-remove>Remove Component</button>
                </div>
            </template>

            <section class="panel">
                <div class="panel-heading"><h2>All Products</h2><span><?php echo number_format($totalProducts); ?> products</span></div>
                <div class="table-wrapper">
                    <table class="table inventory-table">
                        <colgroup>
                            <col class="inventory-col-product">
                            <col class="inventory-col-category">
                            <col class="inventory-col-price">
                            <col class="inventory-col-stock">
                            <col class="inventory-col-status">
                            <col class="inventory-col-actions">
                        </colgroup>
                        <thead><tr><th scope="col">Item / details</th><th scope="col">Category</th><th scope="col">Price</th><th scope="col">Stock</th><th scope="col">Status</th><th scope="col" class="action-cell">Actions</th></tr></thead>
                        <tbody>
                            <?php if (!$products): ?><tr class="inventory-empty-row"><td colspan="6">No inventory items found. Adjust your filters or add a new product.</td></tr><?php endif; ?>
                            <?php foreach ($products as $product): ?>
                                <tr class="<?php echo (int)$product['is_active'] === 1 ? '' : 'is-archived'; ?>">
                                    <td>
                                        <div class="inventory-product">
                                            <img class="inventory-product-image" src="<?php echo cvcarts_h($productImages[(int)$product['id']][0]); ?>" alt="<?php echo cvcarts_h($product['name']); ?>" loading="lazy" decoding="async" onerror="this.onerror=null;this.src='<?php echo cvcarts_h(cvcarts_url('/assets/images/default-product.svg')); ?>'">
                                            <div class="inventory-product-copy">
                                                <strong><?php echo cvcarts_h($product['name']); ?></strong>
                                                <small><?php echo ($product['product_type'] ?? 'individual') === 'set' ? 'Set Product' : 'Individual Product'; ?></small>
                                                <?php if (!empty($product['description'])): ?><small><?php echo cvcarts_h($product['description']); ?></small><?php endif; ?>
                                            </div>
                                        </div>
                                        <?php
                                        $sizeLines = [];
                                        foreach ($productSizes[(int)$product['id']] ?? [] as $sizeRow) {
                                            if ((int)$sizeRow['is_active'] === 1) {
                                                $sizeLines[] = $sizeRow['size'] . ':' . (int)$sizeRow['stock'] . ':' . number_format((float)$sizeRow['price'], 2, '.', '');
                                            }
                                        }
                                        $editableProductImages = $productImageRows[(int)$product['id']] ?? [];
                                        $hasRemovableProductImages = false;
                                        foreach ($editableProductImages as $editableProductImage) {
                                            if ($editableProductImage['id'] !== null) {
                                                $hasRemovableProductImages = true;
                                                break;
                                            }
                                        }
                                        ?>
                                        <dialog id="edit-product-<?php echo (int)$product['id']; ?>" class="app-modal" aria-labelledby="edit-product-title-<?php echo (int)$product['id']; ?>">
                                            <div class="modal-shell">
                                                <header class="modal-header">
                                                    <div>
                                                        <h2 id="edit-product-title-<?php echo (int)$product['id']; ?>">Edit <?php echo cvcarts_h($product['name']); ?></h2>
                                                        <p>Update product details and inventory settings.</p>
                                                    </div>
                                                    <button class="modal-close" type="button" data-modal-close aria-label="Close">×</button>
                                                </header>
                                                <form id="remove-product-images-<?php echo (int)$product['id']; ?>" method="post" action="<?php echo cvcarts_h(cvcarts_url('/admin/inventory/index.php')); ?>">
                                                    <input type="hidden" name="csrf_token" value="<?php echo cvcarts_h(cvcarts_csrf_token()); ?>">
                                                    <input type="hidden" name="remove_product_images" value="1">
                                                    <input type="hidden" name="product_id" value="<?php echo (int)$product['id']; ?>">
                                                </form>
                                                <form method="post" enctype="multipart/form-data" action="<?php echo cvcarts_h(cvcarts_url('/admin/inventory/index.php')); ?>" data-modal-form data-original-sized="<?php echo (int)$product['has_sizes']; ?>">
                                                    <div class="modal-body form-grid">
                                                        <input type="hidden" name="csrf_token" value="<?php echo cvcarts_h(cvcarts_csrf_token()); ?>">
                                                        <input type="hidden" name="update_product" value="1"><input type="hidden" name="product_id" value="<?php echo (int)$product['id']; ?>">
                                                        <div class="form-field"><label class="form-label" for="product-name-<?php echo (int)$product['id']; ?>">Name</label><input class="form-control" id="product-name-<?php echo (int)$product['id']; ?>" name="name" maxlength="150" value="<?php echo cvcarts_h($product['name']); ?>" required></div>
                                                        <div class="form-field"><label class="form-label" for="product-category-<?php echo (int)$product['id']; ?>">Category</label><input class="form-control" id="product-category-<?php echo (int)$product['id']; ?>" name="category" maxlength="100" value="<?php echo cvcarts_h($product['category']); ?>" required></div>
                                                        <div class="form-field"><label class="form-label" for="product-type-<?php echo (int)$product['id']; ?>">Product type</label><select class="form-select product-type" id="product-type-<?php echo (int)$product['id']; ?>" name="product_type"><option value="individual" <?php echo ($product['product_type'] ?? 'individual') !== 'set' ? 'selected' : ''; ?>>Individual Product</option><option value="set" <?php echo ($product['product_type'] ?? 'individual') === 'set' ? 'selected' : ''; ?>>Set Product</option></select></div>
                                                        <div class="form-field"><label class="form-label" for="product-description-<?php echo (int)$product['id']; ?>">Description</label><textarea class="form-control" id="product-description-<?php echo (int)$product['id']; ?>" name="description" rows="3"><?php echo cvcarts_h($product['description'] ?? ''); ?></textarea></div>
                                                        <div class="form-field">
                                                            <label class="form-label" for="product-upload-<?php echo (int)$product['id']; ?>">Product photos</label>
                                                            <input class="form-control" id="product-upload-<?php echo (int)$product['id']; ?>" type="file" name="image_files[]" accept="image/*" multiple data-image-previews="#product-new-previews-<?php echo (int)$product['id']; ?>" data-image-resize="true">
                                                            <p class="form-help">Select photos below to remove them, or choose up to 5 additional photos to add. Each processed upload can be up to 3.5 MB.</p>
                                                            <div class="inventory-image-preview-list" aria-label="Current product photos">
                                                                <?php foreach ($editableProductImages as $imageIndex => $productImage): ?>
                                                                    <label class="inventory-image-gallery-item">
                                                                        <img src="<?php echo cvcarts_h($productImage['url']); ?>" alt="<?php echo cvcarts_h($product['name']); ?> photo <?php echo (int)$imageIndex + 1; ?>" class="inventory-current-thumb" loading="lazy" decoding="async" onerror="this.onerror=null;this.src='<?php echo cvcarts_h(cvcarts_url('/assets/images/default-product.svg')); ?>'">
                                                                        <?php if ($productImage['id'] !== null): ?>
                                                                            <span><input type="checkbox" name="remove_image_ids[]" value="<?php echo (int)$productImage['id']; ?>" form="remove-product-images-<?php echo (int)$product['id']; ?>" aria-label="Select photo <?php echo (int)$imageIndex + 1; ?> to remove"> Remove</span>
                                                                        <?php else: ?>
                                                                            <span>Current photo</span>
                                                                        <?php endif; ?>
                                                                    </label>
                                                                <?php endforeach; ?>
                                                            </div>
                                                            <div id="product-new-previews-<?php echo (int)$product['id']; ?>" class="inventory-image-preview-list" aria-live="polite"></div>
                                                        </div>
                                                        <div class="form-field"><label class="form-label" for="product-price-<?php echo (int)$product['id']; ?>">Price</label><input class="form-control" id="product-price-<?php echo (int)$product['id']; ?>" type="number" min="0" step="0.01" name="price" value="<?php echo cvcarts_h((string)$product['price']); ?>" required></div>
                                                        <?php $sizeSelectorId = 'product-has-sizes-' . (int)$product['id']; ?>
                                                        <div class="individual-stock-settings"><div class="form-field"><label class="form-label" for="<?php echo $sizeSelectorId; ?>">Does this individual product have sizes?</label><select class="form-select product-has-sizes" id="<?php echo $sizeSelectorId; ?>" name="has_sizes" data-original-sized="<?php echo (int)$product['has_sizes']; ?>"><option value="0" <?php echo (int)$product['has_sizes'] !== 1 ? 'selected' : ''; ?>>No</option><option value="1" <?php echo (int)$product['has_sizes'] === 1 ? 'selected' : ''; ?>>Yes</option></select></div>
                                                        <div class="form-field regular-stock-field"><label class="form-label" for="product-stock-<?php echo (int)$product['id']; ?>">Regular stock</label><input class="form-control" id="product-stock-<?php echo (int)$product['id']; ?>" type="number" min="0" name="stock" value="<?php echo (int)$product['stock']; ?>" required></div>
                                                        <div class="form-field size-stock-field" hidden><input type="hidden" class="size-stock-input" id="product-sizes-<?php echo (int)$product['id']; ?>" name="sizes" value="<?php echo cvcarts_h(implode("\n", $sizeLines)); ?>"><button class="btn btn-small" type="button" data-modal-open="size-manager-dialog" data-size-manager="product-sizes-<?php echo (int)$product['id']; ?>">Manage Sizes, Prices and Stock</button><p class="form-help" data-size-summary="product-sizes-<?php echo (int)$product['id']; ?>"></p></div></div>
                                                        <?php
                                                        $componentConfigurations = [];
                                                        foreach ($productComponents[(int)$product['id']] ?? [] as $configuredComponent) {
                                                            if (!$configuredComponent['is_active']) continue;
                                                            $activeComponentSizes = array_filter($configuredComponent['sizes'], static function (array $size): bool { return $size['is_active'] === 1; });
                                                            $componentConfigurations[] = [
                                                                'name' => $configuredComponent['name'],
                                                                'has_sizes' => $configuredComponent['has_sizes'] === 1,
                                                                'stock' => $configuredComponent['stock'],
                                                                'price' => $configuredComponent['price'],
                                                                'sizes' => implode("\n", array_map(static function (array $size): string { return $size['size'] . ':' . $size['stock'] . ':' . number_format((float)$size['price'], 2, '.', ''); }, $activeComponentSizes)),
                                                            ];
                                                        }
                                                        ?>
                                                        <div class="form-field set-component-settings" hidden>
                                                            <span class="form-label">Set components, prices and stock</span>
                                                            <div class="component-editor" data-component-editor data-form-key="<?php echo (int)$product['id']; ?>" data-initial-components="<?php echo cvcarts_h((string)json_encode($componentConfigurations, JSON_UNESCAPED_UNICODE)); ?>">
                                                                <div class="component-rows" data-component-rows></div>
                                                                <button class="btn btn-small btn-secondary" type="button" data-component-add>Add Component</button>
                                                            </div>
                                                            <p class="form-help">Each component and component size has its own price and stock configuration.</p>
                                                        </div>
                                                    </div>
                                                     <footer class="modal-footer">
                                                        <button class="btn btn-small" type="button" data-modal-close>Cancel</button>
                                                        <?php if ($hasRemovableProductImages): ?>
                                                            <button class="btn btn-small btn-danger" type="submit" form="remove-product-images-<?php echo (int)$product['id']; ?>" data-confirm="Remove the selected photos from this product? Photos still used elsewhere will be kept." data-confirm-title="Remove photos?" data-confirm-label="Remove Photos" data-confirm-type="error">Remove selected photos</button>
                                                        <?php endif; ?>
                                                        <button class="btn" type="submit">Update Product</button>
                                                     </footer>
                                                </form>
                                            </div>
                                        </dialog>
                                        <dialog id="view-product-<?php echo (int)$product['id']; ?>" class="app-modal" aria-labelledby="view-product-title-<?php echo (int)$product['id']; ?>">
                                            <div class="modal-shell">
                                                <header class="modal-header">
                                                    <div><h2 id="view-product-title-<?php echo (int)$product['id']; ?>"><?php echo cvcarts_h($product['name']); ?></h2><p>Product and inventory details.</p></div>
                                                    <button class="modal-close" type="button" data-modal-close aria-label="Close">×</button>
                                                </header>
                                                <div class="modal-body">
                                                    <div class="summary-grid">
                                                        <div><span>Category</span><strong><?php echo cvcarts_h($product['category']); ?></strong></div>
                                                        <div><span>Price</span><strong><?php echo cvcarts_format_money((float)$product['price']); ?></strong></div>
                                                        <div><span>Availability</span><strong><?php echo (int)$product['is_active'] === 1 ? 'Active' : 'Archived'; ?></strong></div>
                                                        <div><span>Total stock</span><strong><?php echo (int)$product['stock']; ?></strong></div>
                                                    </div>
                                                    <h3>Description</h3>
                                                    <p><?php echo nl2br(cvcarts_h($product['description'] ?: 'No description provided.')); ?></p>
                                                    <?php if (($product['product_type'] ?? 'individual') === 'set'): ?>
                                                        <h3>Set components</h3>
                                                        <div class="table-wrapper"><table><thead><tr><th>Component</th><th>Size</th><th>Available quantity</th><th>Price</th></tr></thead><tbody>
                                                            <?php foreach ($productComponents[(int)$product['id']] ?? [] as $component): ?>
                                                                <?php if (!$component['is_active']) continue; ?>
                                                                <?php if ($component['has_sizes']): ?>
                                                                    <?php foreach ($component['sizes'] as $componentSize): ?>
                                                                        <?php if ($componentSize['is_active']): ?><tr><td><?php echo cvcarts_h($component['name']); ?></td><td><?php echo cvcarts_h($componentSize['size']); ?></td><td><?php echo (int)$componentSize['stock']; ?></td><td><?php echo cvcarts_format_money((float)$componentSize['price']); ?></td></tr><?php endif; ?>
                                                                    <?php endforeach; ?>
                                                                <?php else: ?><tr><td><?php echo cvcarts_h($component['name']); ?></td><td>—</td><td><?php echo (int)$component['stock']; ?></td><td><?php echo cvcarts_format_money((float)$component['price']); ?></td></tr><?php endif; ?>
                                                            <?php endforeach; ?>
                                                        </tbody></table></div>
                                                    <?php elseif ((int)$product['has_sizes'] === 1): ?>
                                                        <h3>Stock and price by size</h3>
                                                        <div class="table-wrapper"><table><thead><tr><th>Size</th><th>Available quantity</th><th>Price</th></tr></thead><tbody>
                                                            <?php foreach ($productSizes[(int)$product['id']] ?? [] as $sizeRow): ?>
                                                                <?php if ((int)$sizeRow['is_active'] === 1): ?><tr><td><?php echo cvcarts_h($sizeRow['size']); ?></td><td><?php echo (int)$sizeRow['stock']; ?></td><td><?php echo cvcarts_format_money((float)$sizeRow['price']); ?></td></tr><?php endif; ?>
                                                            <?php endforeach; ?>
                                                        </tbody></table></div>
                                                    <?php endif; ?>
                                                </div>
                                                <footer class="modal-footer"><button class="btn btn-small btn-secondary" type="button" data-modal-close>Close</button></footer>
                                            </div>
                                        </dialog>
                                    </td>
                                    <td><?php echo cvcarts_h($product['category']); ?></td>
                                    <td class="currency-cell"><?php echo cvcarts_format_money((float)$product['price']); ?></td>
                                    <td class="numeric-cell">
                                        <?php
                                        $isSetProduct = ($product['product_type'] ?? 'individual') === 'set';
                                        $stockLabel = $isSetProduct ? 'available sets' : 'available stock';
                                        $stockDialogId = 'inventory-stock-' . (int)$product['id'];
                                        ?>
                                        <button class="inventory-stock-trigger" type="button" data-modal-open="<?php echo cvcarts_h($stockDialogId); ?>" aria-label="View stock details for <?php echo cvcarts_h($product['name']); ?>">
                                            <?php echo (int)$product['stock']; ?> <?php echo $stockLabel; ?>
                                        </button>
                                        <dialog id="<?php echo cvcarts_h($stockDialogId); ?>" class="app-modal inventory-stock-modal" aria-labelledby="<?php echo cvcarts_h($stockDialogId); ?>-title">
                                            <div class="modal-shell">
                                                <header class="modal-header">
                                                    <div>
                                                        <h2 id="<?php echo cvcarts_h($stockDialogId); ?>-title"><?php echo cvcarts_h($product['name']); ?></h2>
                                                        <p><?php echo (int)$product['stock']; ?> <?php echo $stockLabel; ?></p>
                                                    </div>
                                                    <button class="modal-close" type="button" data-modal-close aria-label="Close">×</button>
                                                </header>
                                                <div class="modal-body">
                                                    <div class="table-wrapper inventory-stock-table-wrapper">
                                                        <table class="inventory-stock-table">
                                                            <thead><tr><th scope="col">Component / Size</th><th scope="col">Available Stock</th><th scope="col">Price</th></tr></thead>
                                                            <tbody>
                                                                <?php if ($isSetProduct): ?>
                                                                    <?php $hasStockRows = false; ?>
                                                                    <?php foreach ($productComponents[(int)$product['id']] ?? [] as $component): ?>
                                                                        <?php if (!$component['is_active']) continue; ?>
                                                                        <?php if ($component['has_sizes']): ?>
                                                                            <?php foreach ($component['sizes'] as $componentSize): ?>
                                                                                <?php if ($componentSize['is_active']): $hasStockRows = true; ?>
                                                                                    <tr><td><?php echo cvcarts_h($component['name'] . ' / ' . $componentSize['size']); ?></td><td><?php echo (int)$componentSize['stock']; ?></td><td><?php echo cvcarts_format_money((float)$componentSize['price']); ?></td></tr>
                                                                                <?php endif; ?>
                                                                            <?php endforeach; ?>
                                                                        <?php else: $hasStockRows = true; ?>
                                                                            <tr><td><?php echo cvcarts_h($component['name']); ?></td><td><?php echo (int)$component['stock']; ?></td><td><?php echo cvcarts_format_money((float)$component['price']); ?></td></tr>
                                                                        <?php endif; ?>
                                                                    <?php endforeach; ?>
                                                                    <?php if (!$hasStockRows): ?><tr><td colspan="3">No active component stock configured.</td></tr><?php endif; ?>
                                                                <?php elseif ((int)$product['has_sizes'] === 1): ?>
                                                                    <?php $hasStockRows = false; ?>
                                                                    <?php foreach ($productSizes[(int)$product['id']] ?? [] as $sizeRow): ?>
                                                                        <?php if ((int)$sizeRow['is_active'] === 1): $hasStockRows = true; ?>
                                                                            <tr><td><?php echo cvcarts_h($sizeRow['size']); ?></td><td><?php echo (int)$sizeRow['stock']; ?></td><td><?php echo cvcarts_format_money((float)$sizeRow['price']); ?></td></tr>
                                                                        <?php endif; ?>
                                                                    <?php endforeach; ?>
                                                                    <?php if (!$hasStockRows): ?><tr><td colspan="3">No active size stock configured.</td></tr><?php endif; ?>
                                                                <?php else: ?>
                                                                    <tr><td>Standard stock</td><td><?php echo (int)$product['stock']; ?></td><td><?php echo cvcarts_format_money((float)$product['price']); ?></td></tr>
                                                                <?php endif; ?>
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                </div>
                                            </div>
                                        </dialog>
                                    </td>
                                     <td><?php echo (int)$product['is_active'] !== 1 ? cvcarts_status_badge('Archived') : cvcarts_status_badge((int)$product['stock'] < 10 ? 'Low Stock' : 'In Stock'); ?></td>
                                    <td class="action-cell">
                                        <div class="inventory-row-actions">
                                             <button class="btn btn-small btn-secondary" type="button" data-modal-open="view-product-<?php echo (int)$product['id']; ?>">View Details</button>
                                             <button class="btn btn-small btn-secondary" type="button" data-modal-open="edit-product-<?php echo (int)$product['id']; ?>">Edit</button>
                                             <?php if ((int)$product['is_active'] !== 1): ?>
                                                 <form method="post" action="<?php echo cvcarts_h(cvcarts_url('/admin/inventory/index.php')); ?>">
                                                     <input type="hidden" name="csrf_token" value="<?php echo cvcarts_h(cvcarts_csrf_token()); ?>"><input type="hidden" name="product_id" value="<?php echo (int)$product['id']; ?>">
                                                     <button class="btn btn-small" name="restore_product" value="1" type="submit" data-confirm="Restore <?php echo cvcarts_h($product['name']); ?> to the student shop?">Restore</button>
                                                 </form>
                                             <?php endif; ?>
                                             <?php if ((int)$product['is_active'] === 1 || (int)$product['cart_item_count'] > 0): ?>
                                                 <form method="post" action="<?php echo cvcarts_h(cvcarts_url('/admin/inventory/index.php')); ?>">
                                                     <input type="hidden" name="csrf_token" value="<?php echo cvcarts_h(cvcarts_csrf_token()); ?>"><input type="hidden" name="product_id" value="<?php echo (int)$product['id']; ?>">
                                                     <button class="btn btn-small btn-danger" name="delete_product" value="1" type="submit" data-confirm="Remove this item from the Shop and Cart? Existing orders and inventory history will be preserved.<?php echo (int)$product['cart_item_count'] > 0 ? ' It will be removed from ' . (int)$product['cart_item_count'] . ' active student cart(s).' : ''; ?>" data-confirm-title="Delete product?" data-confirm-label="Delete Product" data-confirm-type="error">Delete</button>
                                                 </form>
                                             <?php endif; ?>
                                         </div>
                                     </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php
                $inventoryParams = [
                    'search' => $search,
                    'category' => $categoryFilter,
                    'stock_status' => $stockFilter,
                    'size_type' => $sizeFilter,
                    'sort' => $sort,
                    'per_page' => $pageSize,
                ];
                ?>
                <nav class="pagination" aria-label="Inventory pages">
                    <span>Page <?php echo $page; ?> of <?php echo $totalPages; ?> · <?php echo number_format($totalProducts); ?> records</span>
                    <div class="pagination-pages">
                        <?php if ($page > 1): ?><a class="btn btn-small" href="<?php echo cvcarts_h(cvcarts_url('/admin/inventory/index.php?' . http_build_query($inventoryParams + ['page' => $page - 1]))); ?>">Previous</a><?php endif; ?>
                        <?php for ($pageNumber = max(1, $page - 2); $pageNumber <= min($totalPages, $page + 2); $pageNumber++): ?>
                            <a class="btn btn-small <?php echo $pageNumber === $page ? 'active' : ''; ?>" href="<?php echo cvcarts_h(cvcarts_url('/admin/inventory/index.php?' . http_build_query($inventoryParams + ['page' => $pageNumber]))); ?>" <?php echo $pageNumber === $page ? 'aria-current="page"' : ''; ?>><?php echo $pageNumber; ?></a>
                        <?php endfor; ?>
                        <?php if ($page < $totalPages): ?><a class="btn btn-small" href="<?php echo cvcarts_h(cvcarts_url('/admin/inventory/index.php?' . http_build_query($inventoryParams + ['page' => $page + 1]))); ?>">Next</a><?php endif; ?>
                    </div>
                </nav>
            </section>
            <dialog id="size-manager-dialog" class="app-modal" aria-labelledby="size-manager-title">
                <div class="modal-shell">
                    <header class="modal-header">
                        <div>
                            <h2 id="size-manager-title">Product Size and Inventory Configuration</h2>
                            <p>Add standard sizes, set available stock, and configure each price.</p>
                        </div>
                        <button class="modal-close" type="button" data-modal-close aria-label="Close">×</button>
                    </header>
                    <div class="modal-body form-grid">
                        <div class="form-field"><label class="form-label" for="standard-size">Standard size</label><select class="form-select" id="standard-size"><option value="">Choose a size</option><?php foreach (['XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL'] as $standardSize): ?><option value="<?php echo $standardSize; ?>"><?php echo $standardSize; ?></option><?php endforeach; ?></select></div>
                        <div class="form-field"><label class="form-label" for="standard-stock">Initial stock</label><input class="form-control" id="standard-stock" type="number" min="0" value="0"></div>
                        <div class="form-field"><label class="form-label" for="standard-price">Price</label><input class="form-control" id="standard-price" type="number" min="0" max="99999999.99" step="0.01" value="0.00"></div>
                        <div><button class="btn btn-small" id="add-standard-size" type="button">Add Standard Size</button></div>
                    </div>
                    <div id="size-manager-error" class="flash-message error" role="alert" hidden></div>
                    <div class="table-wrapper"><table><thead><tr><th>Size</th><th>Quantity</th><th>Price</th><th class="action-cell">Action</th></tr></thead><tbody id="size-config-rows"></tbody></table></div>
                    <footer class="modal-footer"><button class="btn btn-small btn-secondary" type="button" data-modal-close>Cancel</button><button class="btn" id="save-size-config" type="button" data-modal-close>Apply Sizes</button></footer>
                </div>
            </dialog>
        </main>
    </div>

    <script src="<?php echo cvcarts_h(cvcarts_url('/assets/js/image-preview.js?v=' . filemtime(__DIR__ . '/../../assets/js/image-preview.js'))); ?>" defer></script>
    <script>
        window.cvcartsInitInventory = function () {
        const sizeDialog = document.getElementById('size-manager-dialog');
        const sizeRows = document.getElementById('size-config-rows');
        const sizeError = document.getElementById('size-manager-error');
        const standardSizes = ['XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL'];
        let activeSizeInput = null;

        function updateSizeSummary(input) {
            const summary = document.querySelector('[data-size-summary="' + input.id + '"]');
            if (!summary) return;
            const entries = input.value.split(/\r?\n/).filter(function (line) { return line.trim() !== ''; }).map(function (line) {
                const parts = line.split(':');
                return parts.length >= 3 ? parts.slice(0, -2).join(':').trim() + ' ' + new Intl.NumberFormat(undefined, { style: 'currency', currency: 'PHP' }).format(Number(parts[parts.length - 1])) : parts[0].trim();
            });
            summary.textContent = entries.length ? entries.length + ' size' + (entries.length === 1 ? '' : 's') + ': ' + entries.join(', ') : 'No size inventory configured.';
        }

        function currentSizeConfiguration() {
            return Array.from(sizeRows.querySelectorAll('tr')).map(function (row) {
                const fields = row.querySelectorAll('input');
                return fields[0].value.trim() + ':' + fields[1].value + ':' + fields[2].value;
            }).join('\n');
        }

        function updateSizeConfigurationSnapshot() {
            sizeDialog.dataset.currentSnapshot = currentSizeConfiguration();
        }

        function addSizeRow(size, stock, price) {
            const row = document.createElement('tr');
            const sizeCell = document.createElement('td');
            const sizeInput = document.createElement('input');
            sizeInput.className = 'form-control';
            sizeInput.maxLength = 50;
            sizeInput.value = size || '';
            sizeInput.readOnly = true;
            sizeInput.setAttribute('aria-label', 'Size name');
            sizeCell.appendChild(sizeInput);

            const stockCell = document.createElement('td');
            const stockInput = document.createElement('input');
            stockInput.className = 'form-control';
            stockInput.type = 'number';
            stockInput.min = '0';
            stockInput.step = '1';
            stockInput.value = stock === undefined ? '0' : String(stock);
            stockInput.setAttribute('aria-label', 'Stock quantity');
            stockCell.appendChild(stockInput);

            const priceCell = document.createElement('td');
            const priceInput = document.createElement('input');
            priceInput.className = 'form-control';
            priceInput.type = 'number';
            priceInput.min = '0';
            priceInput.max = '99999999.99';
            priceInput.step = '0.01';
            priceInput.value = price === undefined ? String(sizeDialog.dataset.defaultPrice || '0.00') : String(price);
            priceInput.setAttribute('aria-label', 'Price for size');
            priceCell.appendChild(priceInput);
            [sizeInput, stockInput, priceInput].forEach(function (input) {
                input.addEventListener('input', updateSizeConfigurationSnapshot);
            });

            const actionCell = document.createElement('td');
            actionCell.className = 'action-cell';
            const removeButton = document.createElement('button');
            removeButton.className = 'btn btn-small';
            removeButton.type = 'button';
            removeButton.textContent = 'Remove';
            removeButton.addEventListener('click', function () {
                row.remove();
                updateSizeConfigurationSnapshot();
            });
            actionCell.appendChild(removeButton);
            row.appendChild(sizeCell);
            row.appendChild(stockCell);
            row.appendChild(priceCell);
            row.appendChild(actionCell);
            sizeRows.appendChild(row);
            Array.from(sizeRows.querySelectorAll('tr')).sort(function (left, right) {
                return standardSizes.indexOf(left.querySelector('input').value.toUpperCase())
                    - standardSizes.indexOf(right.querySelector('input').value.toUpperCase());
            }).forEach(function (sortedRow) {
                sizeRows.appendChild(sortedRow);
            });
        }

        function openSizeManager(button) {
            activeSizeInput = document.getElementById(button.dataset.sizeManager);
            if (!activeSizeInput) return;
            sizeDialog.dataset.initialSnapshot = activeSizeInput.value;
            sizeDialog.dataset.currentSnapshot = activeSizeInput.value;
            sizeRows.replaceChildren();
            sizeError.hidden = true;
            const componentPrice = activeSizeInput.closest('.component-config-row');
            const priceInput = componentPrice
                ? componentPrice.querySelector('.component-price-input')
                : activeSizeInput.form.querySelector('input[name="price"]');
            const defaultPrice = priceInput ? priceInput.value : '0.00';
            sizeDialog.dataset.defaultPrice = defaultPrice;
            document.getElementById('standard-price').value = defaultPrice;
            activeSizeInput.value.split(/\r?\n/).forEach(function (line) {
                const parts = line.split(':');
                if (parts.length >= 2) {
                    const price = parts.length >= 3 ? parts.pop().trim() : defaultPrice;
                    const stock = parts.pop().trim();
                    addSizeRow(parts.join(':').trim(), stock, price);
                }
            });
        }

        window.cvcartsInventoryOpenSizeManager = openSizeManager;
        if (!window.__cvcartsInventorySizeManagerBound) {
            document.addEventListener('click', function (event) {
                const button = event.target.closest('[data-size-manager]');
                if (button && window.cvcartsInventoryOpenSizeManager) {
                    window.cvcartsInventoryOpenSizeManager(button);
                }
            });
            window.__cvcartsInventorySizeManagerBound = true;
        }

        function updateComponentRow(row, isSet) {
            const nameInput = row.querySelector('.component-name');
            const sizingToggle = row.querySelector('.component-sizing-toggle');
            const hasSizesInput = row.querySelector('.component-has-sizes');
            const sizeInput = row.querySelector('.component-size-input');
            const sizeButton = row.querySelector('[data-size-manager]');
            const sizeSettings = row.querySelector('.component-size-settings');
            const stockSettings = row.querySelector('.component-stock-settings');
            const stockInput = row.querySelector('.component-stock-input');
            const priceField = row.querySelector('.component-base-price-field');
            const priceInput = row.querySelector('.component-price-input');
            const requiresSizing = sizingToggle.value === '1';

            nameInput.disabled = !isSet;
            sizingToggle.disabled = !isSet;
            hasSizesInput.disabled = !isSet;
            hasSizesInput.value = requiresSizing ? '1' : '0';
            sizeSettings.hidden = !requiresSizing;
            sizeInput.disabled = !isSet || !requiresSizing;
            sizeButton.disabled = !isSet || !requiresSizing;
            stockSettings.hidden = requiresSizing;
            stockInput.disabled = !isSet || requiresSizing;
            stockInput.required = isSet && !requiresSizing;
            priceField.hidden = !isSet || requiresSizing;
            priceInput.disabled = !isSet;
            priceInput.required = isSet && !requiresSizing;
            row.querySelector('[data-component-remove]').disabled = !isSet;
        }

        function setComponentEditorState(form, isSet) {
            const editor = form.querySelector('[data-component-editor]');
            if (!editor) return;
            editor.querySelector('[data-component-add]').disabled = !isSet;
            editor.querySelectorAll('.component-config-row').forEach(function (row) {
                updateComponentRow(row, isSet);
            });
        }

        function initializeComponentEditors() {
            const rowTemplate = document.getElementById('component-row-template');
            document.querySelectorAll('[data-component-editor]').forEach(function (editor) {
                if (editor.dataset.initialized === 'true') return;
                editor.dataset.initialized = 'true';
                const form = editor.closest('form');
                const rows = editor.querySelector('[data-component-rows]');
                const initialComponents = JSON.parse(editor.dataset.initialComponents || '[]');
                let nextIndex = 0;

                function addComponent(component) {
                    const index = nextIndex++;
                    const formKey = editor.dataset.formKey;
                    const rowMarkup = rowTemplate.innerHTML
                        .replace(/__INDEX__/g, String(index))
                        .replace(/__FORM_KEY__/g, formKey);
                    const holder = document.createElement('div');
                    holder.innerHTML = rowMarkup;
                    const row = holder.firstElementChild;
                    row.querySelector('.component-name').value = component.name || '';
                    row.querySelector('.component-sizing-toggle').value = component.has_sizes ? '1' : '0';
                    row.querySelector('.component-has-sizes').value = component.has_sizes ? '1' : '0';
                    row.querySelector('.component-size-input').value = component.sizes || '';
                    row.querySelector('.component-stock-input').value = String(component.stock || 0);
                    row.querySelector('.component-price-input').value = Number(component.price || 0).toFixed(2);
                    rows.appendChild(row);
                    updateComponentRow(row, form.querySelector('.product-type').value === 'set');
                    updateSizeSummary(row.querySelector('.component-size-input'));
                }

                initialComponents.forEach(addComponent);
                editor.querySelector('[data-component-add]').addEventListener('click', function () {
                    addComponent({ name: '', has_sizes: true, sizes: '', stock: 0, price: 0 });
                    rows.lastElementChild.querySelector('.component-name').focus();
                });
                editor.addEventListener('change', function (event) {
                    if (event.target.matches('.component-sizing-toggle')) {
                        updateComponentRow(event.target.closest('.component-config-row'), form.querySelector('.product-type').value === 'set');
                    }
                });
                editor.addEventListener('click', function (event) {
                    const removeButton = event.target.closest('[data-component-remove]');
                    if (removeButton) removeButton.closest('.component-config-row').remove();
                });
            });
        }

        initializeComponentEditors();
        document.getElementById('add-standard-size').addEventListener('click', function () {
            const select = document.getElementById('standard-size');
            if (!select.value) {
                sizeError.textContent = 'Choose a standard size first.';
                sizeError.hidden = false;
                select.focus();
                return;
            }
            if (Array.from(sizeRows.querySelectorAll('tr input:first-child')).some(function (input) {
                return input.value.trim().toUpperCase() === select.value;
            })) {
                sizeError.textContent = 'This standard size is already configured.';
                sizeError.hidden = false;
                select.focus();
                return;
            }
            addSizeRow(select.value, document.getElementById('standard-stock').value, document.getElementById('standard-price').value);
            updateSizeConfigurationSnapshot();
            sizeError.hidden = true;
            select.value = '';
        });
        document.getElementById('save-size-config').addEventListener('click', function () {
            const entries = [];
            const seen = new Set();
            for (const row of sizeRows.querySelectorAll('tr')) {
                const fields = row.querySelectorAll('input');
                const name = fields[0].value.trim();
                const stock = fields[1].value;
                const price = fields[2].value;
                const key = name.toLocaleLowerCase();
                if (!standardSizes.includes(name.toUpperCase()) || !/^\d+$/.test(stock) || !/^\d{1,8}(?:\.\d{1,2})?$/.test(price) || seen.has(key)) {
                    sizeError.textContent = 'Use each standard size only once, with a non-negative whole-number quantity and a valid price.';
                    sizeError.hidden = false;
                    return;
                }
                seen.add(key);
                entries.push(name + ':' + stock + ':' + Number(price).toFixed(2));
            }
            if (!entries.length) {
                sizeError.textContent = 'Add at least one size before saving the configuration.';
                sizeError.hidden = false;
                return;
            }
            if (entries.length > 40) {
                sizeError.textContent = 'A product may have no more than 40 sizes.';
                sizeError.hidden = false;
                return;
            }
            if (activeSizeInput) {
                activeSizeInput.value = entries.join('\n');
                updateSizeSummary(activeSizeInput);
                sizeDialog.dataset.initialSnapshot = activeSizeInput.value;
                sizeDialog.dataset.currentSnapshot = activeSizeInput.value;
            }
        });

        document.querySelectorAll('select[name="has_sizes"]').forEach(function (select) {
            const form = select.form;
            const sizeField = form.querySelector('.size-stock-field');
            const regularStockField = form.querySelector('.regular-stock-field');
            const individualFields = form.querySelector('.individual-stock-settings');
            const componentFields = form.querySelector('.set-component-settings');
            const stockInput = regularStockField.querySelector('input[name="stock"]');
            const originalSized = select.dataset.originalSized || form.dataset.originalSized || '0';
            function updateSizeFields() {
                const isSet = form.querySelector('.product-type').value === 'set';
                const hasSizes = select.value === '1';
                individualFields.hidden = isSet;
                componentFields.hidden = !isSet;
                select.disabled = isSet;
                sizeField.hidden = isSet || !hasSizes;
                regularStockField.hidden = isSet || hasSizes;
                stockInput.disabled = isSet || hasSizes;
                stockInput.required = !isSet && !hasSizes;
                form.querySelector('.size-stock-input').disabled = isSet || !hasSizes;
                setComponentEditorState(form, isSet);
                if (originalSized === '1' && !hasSizes) {
                    form.dataset.confirm = 'Changing this product to regular inventory will deactivate its size options. Historical order sizes will be retained. Continue?';
                } else {
                    delete form.dataset.confirm;
                }
            }
            select.addEventListener('change', updateSizeFields);
            form.querySelector('.product-type').addEventListener('change', updateSizeFields);
            updateSizeFields();
        });
        document.querySelectorAll('.size-stock-input, .component-size-input').forEach(updateSizeSummary);
        };
        window.cvcartsInitInventory();
        document.addEventListener('cvcarts:content-updated', window.cvcartsInitInventory);
    </script>
</body>
</html>
