-- One-time repair for an existing CVCarts database with the inventory fields
-- reported missing by the information_schema audit. Back up first.
-- Do not run against an empty database or import this more than once.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `product_sizes` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `product_id` INT NOT NULL,
    `size` VARCHAR(50) NOT NULL,
    `stock` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `product_sizes_product_size_unique` (`product_id`, `size`),
    KEY `product_sizes_available_idx` (`product_id`, `is_active`, `stock`),
    CONSTRAINT `product_sizes_product_fk`
        FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_components` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `product_id` INT NOT NULL,
    `name` VARCHAR(100) NOT NULL,
    `has_sizes` TINYINT(1) NOT NULL DEFAULT 0,
    `stock` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `product_components_product_name_unique` (`product_id`, `name`),
    KEY `product_components_available_idx` (`product_id`, `is_active`, `stock`),
    CONSTRAINT `product_components_product_fk`
        FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `component_sizes` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `component_id` INT NOT NULL,
    `size` VARCHAR(50) NOT NULL,
    `stock` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `component_sizes_component_size_unique` (`component_id`, `size`),
    KEY `component_sizes_available_idx` (`component_id`, `is_active`, `stock`),
    CONSTRAINT `component_sizes_component_fk`
        FOREIGN KEY (`component_id`) REFERENCES `product_components` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_images` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `product_id` INT NOT NULL,
    `image_url` VARCHAR(255) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `product_images_product_idx` (`product_id`),
    CONSTRAINT `product_images_product_fk`
        FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `product_sizes`
    ADD COLUMN `price` DECIMAL(10,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `product_components`
    ADD COLUMN `price` DECIMAL(10,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `component_sizes`
    ADD COLUMN `price` DECIMAL(10,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `product_images`
    ADD COLUMN `sort_order` INT NOT NULL DEFAULT 0;

ALTER TABLE `product_images`
    ADD KEY `product_images_order_idx` (`product_id`, `sort_order`, `id`);

UPDATE `product_sizes` AS ps
INNER JOIN `products` AS p ON p.id = ps.product_id
SET ps.price = p.price
WHERE ps.price = 0;

DROP TEMPORARY TABLE IF EXISTS `cvcarts_component_price_backfill`;
CREATE TEMPORARY TABLE `cvcarts_component_price_backfill` AS
SELECT
    pc.id,
    ROUND(p.price * 100) AS total_cents,
    (
        SELECT COUNT(*)
        FROM `product_components` AS active_components
        WHERE active_components.product_id = pc.product_id
          AND active_components.is_active = 1
    ) AS component_count,
    (
        SELECT COUNT(*)
        FROM `product_components` AS prior_components
        WHERE prior_components.product_id = pc.product_id
          AND prior_components.is_active = 1
          AND prior_components.id < pc.id
    ) AS component_position
FROM `product_components` AS pc
INNER JOIN `products` AS p ON p.id = pc.product_id
WHERE pc.is_active = 1;

UPDATE `product_components` AS pc
INNER JOIN `cvcarts_component_price_backfill` AS b ON b.id = pc.id
SET pc.price = (
    FLOOR(b.total_cents / b.component_count)
    + IF(b.component_position < MOD(b.total_cents, b.component_count), 1, 0)
) / 100;

UPDATE `component_sizes` AS cs
INNER JOIN `product_components` AS pc ON pc.id = cs.component_id
SET cs.price = pc.price
WHERE cs.price = 0;

INSERT INTO `product_images` (`product_id`, `image_url`, `sort_order`)
SELECT p.id, p.image_url, 0
FROM `products` AS p
LEFT JOIN `product_images` AS pi
    ON pi.product_id = p.id
   AND pi.image_url = p.image_url
WHERE p.image_url IS NOT NULL
  AND p.image_url <> ''
  AND pi.id IS NULL;

DROP TEMPORARY TABLE `cvcarts_component_price_backfill`;
