-- Repair for an existing CVCarts database when Add to Cart reports a missing
-- cart_items.selected_components column. Back up first.
-- Safe to run again; this preserves cart records and leaves an existing column unchanged.

SET @cvcarts_cart_components_sql = (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE `cart_items` ADD COLUMN `selected_components` TEXT DEFAULT NULL',
        'SELECT ''cart_items.selected_components already exists'' AS status'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'cart_items'
      AND COLUMN_NAME = 'selected_components'
);

PREPARE cvcarts_cart_components_stmt FROM @cvcarts_cart_components_sql;
EXECUTE cvcarts_cart_components_stmt;
DEALLOCATE PREPARE cvcarts_cart_components_stmt;
