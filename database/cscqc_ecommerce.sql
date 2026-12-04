-- CVCarts schema-only export. Select an empty destination database before importing.
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS=0;
SET UNIQUE_CHECKS=0;
CREATE TABLE `auth_attempts` (

  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,

  `action` varchar(32) NOT NULL,

  `identifier_hash` char(64) NOT NULL,

  `ip_hash` char(64) NOT NULL,

  `succeeded` tinyint(1) NOT NULL DEFAULT 0,

  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),

  PRIMARY KEY (`id`),

  KEY `auth_attempts_identifier_idx` (`action`,`identifier_hash`,`created_at`),

  KEY `auth_attempts_ip_idx` (`action`,`ip_hash`,`created_at`)

) ENGINE=InnoDB AUTO_INCREMENT=155 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `email_delivery_log` (

  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,

  `purpose` varchar(40) NOT NULL,

  `recipient_hash` char(64) NOT NULL,

  `delivery_status` enum('accepted','failed') NOT NULL,

  `error_message` varchar(500) DEFAULT NULL,

  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),

  PRIMARY KEY (`id`),

  KEY `email_delivery_purpose_idx` (`purpose`,`created_at`),

  KEY `email_delivery_recipient_idx` (`recipient_hash`,`created_at`)

) ENGINE=InnoDB AUTO_INCREMENT=25 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `products` (

  `id` int(11) NOT NULL AUTO_INCREMENT,

  `name` varchar(150) NOT NULL,

  `description` text DEFAULT NULL,

  `category` varchar(100) NOT NULL,

  `price` decimal(10,2) NOT NULL,

  `stock` int(11) NOT NULL DEFAULT 0,

  `image_url` varchar(255) DEFAULT NULL,

  `is_active` tinyint(1) NOT NULL DEFAULT 1,

  `deleted_at` datetime DEFAULT NULL,

  `barcode` varchar(64) DEFAULT NULL,

  `created_at` timestamp NULL DEFAULT current_timestamp(),

  `has_sizes` tinyint(1) NOT NULL DEFAULT 0,

  `product_type` varchar(20) NOT NULL DEFAULT 'individual',

  PRIMARY KEY (`id`),

  KEY `products_barcode_idx` (`barcode`)

) ENGINE=InnoDB AUTO_INCREMENT=25 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `product_images` (

  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,

  `product_id` int(11) NOT NULL,

  `image_url` varchar(255) NOT NULL,

  `sort_order` int(11) NOT NULL DEFAULT 0,

  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),

  PRIMARY KEY (`id`),

  KEY `product_images_order_idx` (`product_id`,`sort_order`,`id`),

  CONSTRAINT `product_images_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `realtime_events` (

  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,

  `event_type` varchar(64) NOT NULL,

  `audience` enum('admin','student','public') NOT NULL,

  `recipient_user_id` int(11) DEFAULT NULL,

  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),

  PRIMARY KEY (`id`),

  KEY `realtime_events_created_idx` (`created_at`),

  KEY `realtime_events_recipient_idx` (`audience`,`recipient_user_id`,`id`)

) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `schema_migrations` (

  `migration_key` varchar(80) NOT NULL,

  `applied_at` timestamp NOT NULL DEFAULT current_timestamp(),

  PRIMARY KEY (`migration_key`)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `users` (

  `id` int(11) NOT NULL AUTO_INCREMENT,

  `first_name` varchar(100) NOT NULL,

  `middle_name` varchar(100) DEFAULT NULL,

  `last_name` varchar(100) NOT NULL,

  `email` varchar(150) NOT NULL,

  `profile_image` varchar(255) DEFAULT NULL,

  `password_hash` varchar(255) NOT NULL,

  `role` enum('student','admin') NOT NULL DEFAULT 'student',

  `security_question` varchar(255) DEFAULT NULL,

  `security_answer_hash` varchar(255) DEFAULT NULL,

  `is_verified` tinyint(1) NOT NULL DEFAULT 0,

  `is_active` tinyint(1) NOT NULL DEFAULT 1,

  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,

  `last_login` datetime DEFAULT NULL,

  `created_at` timestamp NULL DEFAULT current_timestamp(),

  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),

  `username` varchar(50) DEFAULT NULL,

  `security_question_id` tinyint(3) unsigned DEFAULT NULL,

  `account_status` varchar(24) NOT NULL DEFAULT 'active',

  `registration_status` varchar(24) NOT NULL DEFAULT 'completed',

  `email_verified_at` datetime DEFAULT NULL,

  `last_login_at` datetime DEFAULT NULL,

  `password_changed_at` datetime DEFAULT NULL,

  `security_updated_at` datetime DEFAULT NULL,

  `auth_version` int(10) unsigned NOT NULL DEFAULT 1,

  PRIMARY KEY (`id`),

  UNIQUE KEY `email` (`email`),

  UNIQUE KEY `users_username_unique` (`username`),

  KEY `users_pending_verification_cleanup_idx` (`role`,`account_status`,`is_verified`,`created_at`)

) ENGINE=InnoDB AUTO_INCREMENT=43 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `account_tokens` (

  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,

  `user_id` int(11) NOT NULL,

  `token_type` varchar(32) NOT NULL,

  `token_hash` char(64) NOT NULL,

  `expires_at` datetime NOT NULL,

  `used_at` datetime DEFAULT NULL,

  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),

  PRIMARY KEY (`id`),

  KEY `account_tokens_user_type_idx` (`user_id`,`token_type`,`created_at`),

  KEY `account_tokens_expiry_idx` (`token_type`,`expires_at`,`used_at`),

  KEY `account_tokens_hash_idx` (`token_hash`,`token_type`,`user_id`),

  CONSTRAINT `account_tokens_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE

) ENGINE=InnoDB AUTO_INCREMENT=28 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `admin_activity` (

  `id` int(11) NOT NULL AUTO_INCREMENT,

  `admin_id` int(11) NOT NULL,

  `action` varchar(255) NOT NULL,

  `details` text DEFAULT NULL,

  `created_at` timestamp NULL DEFAULT current_timestamp(),

  PRIMARY KEY (`id`),

  KEY `admin_id` (`admin_id`),

  CONSTRAINT `admin_activity_ibfk_1` FOREIGN KEY (`admin_id`) REFERENCES `users` (`id`) ON DELETE CASCADE

) ENGINE=InnoDB AUTO_INCREMENT=45 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `cart_items` (

  `id` int(11) NOT NULL AUTO_INCREMENT,

  `user_id` int(11) NOT NULL,

  `product_id` int(11) NOT NULL,

  `selected_size` varchar(50) DEFAULT NULL,

  `selected_components` text DEFAULT NULL,

  `quantity` int(11) NOT NULL DEFAULT 1,

  `created_at` timestamp NULL DEFAULT current_timestamp(),

  PRIMARY KEY (`id`),

  UNIQUE KEY `unique_cart_item` (`user_id`,`product_id`,`selected_size`),

  KEY `product_id` (`product_id`),

  CONSTRAINT `cart_items_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,

  CONSTRAINT `cart_items_ibfk_2` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE

) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `password_reset_tokens` (

  `id` int(11) NOT NULL AUTO_INCREMENT,

  `user_id` int(11) NOT NULL,

  `token` varchar(255) NOT NULL,

  `expires_at` datetime NOT NULL,

  `used_at` datetime DEFAULT NULL,

  `created_at` timestamp NULL DEFAULT current_timestamp(),

  PRIMARY KEY (`id`),

  KEY `user_id` (`user_id`),

  CONSTRAINT `password_reset_tokens_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `pickup_schedules` (

  `id` int(11) NOT NULL AUTO_INCREMENT,

  `pickup_date` date NOT NULL,

  `start_time` time NOT NULL,

  `end_time` time NOT NULL,

  `capacity` int(11) DEFAULT NULL,

  `is_active` tinyint(1) NOT NULL DEFAULT 1,

  `created_by_admin_id` int(11) DEFAULT NULL,

  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),

  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),

  PRIMARY KEY (`id`),

  KEY `pickup_schedules_available_idx` (`is_active`,`pickup_date`,`start_time`),

  KEY `pickup_schedules_admin_fk` (`created_by_admin_id`),

  CONSTRAINT `pickup_schedules_admin_fk` FOREIGN KEY (`created_by_admin_id`) REFERENCES `users` (`id`) ON DELETE SET NULL

) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `product_sizes` (

  `id` int(11) NOT NULL AUTO_INCREMENT,

  `product_id` int(11) NOT NULL,

  `size` varchar(50) NOT NULL,

  `stock` int(11) NOT NULL DEFAULT 0,

  `price` decimal(10,2) NOT NULL DEFAULT 0.00,

  `is_active` tinyint(1) NOT NULL DEFAULT 1,

  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),

  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),

  PRIMARY KEY (`id`),

  UNIQUE KEY `product_sizes_product_size_unique` (`product_id`,`size`),

  KEY `product_sizes_available_idx` (`product_id`,`is_active`,`stock`),

  CONSTRAINT `product_sizes_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE

) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `product_components` (

  `id` int(11) NOT NULL AUTO_INCREMENT,

  `product_id` int(11) NOT NULL,

  `name` varchar(100) NOT NULL,

  `has_sizes` tinyint(1) NOT NULL DEFAULT 0,

  `stock` int(11) NOT NULL DEFAULT 0,

  `price` decimal(10,2) NOT NULL DEFAULT 0.00,

  `is_active` tinyint(1) NOT NULL DEFAULT 1,

  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),

  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),

  PRIMARY KEY (`id`),

  UNIQUE KEY `product_components_product_name_unique` (`product_id`,`name`),

  KEY `product_components_available_idx` (`product_id`,`is_active`,`stock`),

  CONSTRAINT `product_components_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `component_sizes` (

  `id` int(11) NOT NULL AUTO_INCREMENT,

  `component_id` int(11) NOT NULL,

  `size` varchar(50) NOT NULL,

  `stock` int(11) NOT NULL DEFAULT 0,

  `price` decimal(10,2) NOT NULL DEFAULT 0.00,

  `is_active` tinyint(1) NOT NULL DEFAULT 1,

  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),

  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),

  PRIMARY KEY (`id`),

  UNIQUE KEY `component_sizes_component_size_unique` (`component_id`,`size`),

  KEY `component_sizes_available_idx` (`component_id`,`is_active`,`stock`),

  CONSTRAINT `component_sizes_component_fk` FOREIGN KEY (`component_id`) REFERENCES `product_components` (`id`) ON DELETE CASCADE

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `orders` (

  `id` int(11) NOT NULL AUTO_INCREMENT,

  `user_id` int(11) NOT NULL,

  `reference_number` varchar(50) NOT NULL,

  `total_amount` decimal(10,2) NOT NULL,

  `payment_method` varchar(50) NOT NULL,

  `payment_status` varchar(30) NOT NULL DEFAULT 'Unpaid',

  `order_status` varchar(30) NOT NULL DEFAULT 'Pending',

  `payment_reference` varchar(150) DEFAULT NULL,

  `payment_proof_path` varchar(255) DEFAULT NULL,

  `qr_token` varchar(255) DEFAULT NULL,

  `claim_date` datetime DEFAULT NULL,

  `created_at` timestamp NULL DEFAULT current_timestamp(),

  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),

  `scheduled_pickup_at` datetime DEFAULT NULL,

  `claimed_by_admin_id` int(11) DEFAULT NULL,

  `qr_token_hash` char(64) DEFAULT NULL,

  `qr_token_nonce` char(32) DEFAULT NULL,

  `pickup_schedule_id` int(11) DEFAULT NULL,

  `verified_at` datetime DEFAULT NULL,

  `cancelled_at` datetime DEFAULT NULL,

  `cancellation_reason` varchar(500) DEFAULT NULL,

  `inventory_released_at` datetime DEFAULT NULL,

  PRIMARY KEY (`id`),

  UNIQUE KEY `reference_number` (`reference_number`),

  UNIQUE KEY `qr_token` (`qr_token`),

  UNIQUE KEY `orders_qr_token_hash_unique` (`qr_token_hash`),

  KEY `user_id` (`user_id`),

  KEY `orders_claimed_by_admin_idx` (`claimed_by_admin_id`),

  KEY `orders_pickup_schedule_idx` (`pickup_schedule_id`),

  KEY `orders_ready_to_claim_idx` (`payment_status`,`order_status`,`verified_at`),

  CONSTRAINT `orders_claimed_by_admin_fk` FOREIGN KEY (`claimed_by_admin_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,

  CONSTRAINT `orders_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,

  CONSTRAINT `orders_pickup_schedule_fk` FOREIGN KEY (`pickup_schedule_id`) REFERENCES `pickup_schedules` (`id`) ON DELETE SET NULL

) ENGINE=InnoDB AUTO_INCREMENT=20 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `inventory_movements` (

  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,

  `product_id` int(11) NOT NULL,

  `selected_size` varchar(50) DEFAULT NULL,

  `order_id` int(11) DEFAULT NULL,

  `admin_id` int(11) DEFAULT NULL,

  `component_id` int(11) DEFAULT NULL,

  `quantity_change` int(11) NOT NULL,

  `reason` varchar(100) NOT NULL,

  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),

  PRIMARY KEY (`id`),

  KEY `inventory_movements_product_idx` (`product_id`,`created_at`),

  KEY `inventory_movements_order_idx` (`order_id`,`created_at`),

  KEY `inventory_movements_admin_fk` (`admin_id`),

  KEY `inventory_movements_component_idx` (`component_id`,`created_at`),

  CONSTRAINT `inventory_movements_component_fk` FOREIGN KEY (`component_id`) REFERENCES `product_components` (`id`) ON DELETE SET NULL,

  CONSTRAINT `inventory_movements_admin_fk` FOREIGN KEY (`admin_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,

  CONSTRAINT `inventory_movements_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL,

  CONSTRAINT `inventory_movements_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE

) ENGINE=InnoDB AUTO_INCREMENT=20 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `notifications` (

  `id` int(11) NOT NULL AUTO_INCREMENT,

  `user_id` int(11) NOT NULL,

  `title` varchar(255) NOT NULL,

  `message` text NOT NULL,

  `related_order_id` int(11) DEFAULT NULL,

  `is_read` tinyint(1) NOT NULL DEFAULT 0,

  `created_at` timestamp NULL DEFAULT current_timestamp(),

  PRIMARY KEY (`id`),

  KEY `user_id` (`user_id`),

  KEY `related_order_id` (`related_order_id`),

  CONSTRAINT `notifications_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,

  CONSTRAINT `notifications_ibfk_2` FOREIGN KEY (`related_order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL

) ENGINE=InnoDB AUTO_INCREMENT=25 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `order_items` (

  `id` int(11) NOT NULL AUTO_INCREMENT,

  `order_id` int(11) NOT NULL,

  `product_id` int(11) NOT NULL,

  `quantity` int(11) NOT NULL,

  `selected_size` varchar(50) DEFAULT NULL,

  `selected_components` text DEFAULT NULL,

  `unit_price` decimal(10,2) NOT NULL,

  PRIMARY KEY (`id`),

  KEY `order_id` (`order_id`),

  KEY `product_id` (`product_id`),

  CONSTRAINT `order_items_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,

  CONSTRAINT `order_items_ibfk_2` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE

) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `order_status_history` (

  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,

  `order_id` int(11) NOT NULL,

  `old_status` varchar(30) DEFAULT NULL,

  `new_status` varchar(30) NOT NULL,

  `changed_by_user_id` int(11) DEFAULT NULL,

  `reason` varchar(500) DEFAULT NULL,

  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),

  PRIMARY KEY (`id`),

  KEY `order_status_history_order_idx` (`order_id`,`created_at`),

  KEY `order_status_history_user_fk` (`changed_by_user_id`),

  CONSTRAINT `order_status_history_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,

  CONSTRAINT `order_status_history_user_fk` FOREIGN KEY (`changed_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL

) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `payments` (

  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,

  `order_id` int(11) NOT NULL,

  `payment_method` varchar(50) NOT NULL,

  `amount` decimal(10,2) NOT NULL,

  `status` varchar(32) NOT NULL DEFAULT 'Pending Verification',

  `transaction_reference` varchar(150) DEFAULT NULL,

  `proof_path` varchar(255) DEFAULT NULL,

  `rejection_reason` varchar(500) DEFAULT NULL,

  `submitted_at` datetime NOT NULL DEFAULT current_timestamp(),

  `reviewed_by_admin_id` int(11) DEFAULT NULL,

  `reviewed_at` datetime DEFAULT NULL,

  `paid_at` datetime DEFAULT NULL,

  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),

  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),

  PRIMARY KEY (`id`),

  KEY `payments_order_status_idx` (`order_id`,`status`,`created_at`),

  KEY `payments_review_idx` (`status`,`submitted_at`),

  KEY `payments_reviewed_by_admin_fk` (`reviewed_by_admin_id`),

  CONSTRAINT `payments_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,

  CONSTRAINT `payments_reviewed_by_admin_fk` FOREIGN KEY (`reviewed_by_admin_id`) REFERENCES `users` (`id`) ON DELETE SET NULL

) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO `schema_migrations` VALUES

('auth_security_20261115','2026-11-15 06:00:04'),

('auth_security_20261115_v2','2026-11-15 06:09:05'),

('disable_legacy_seeded_admin_20261117_v1','2026-11-17 06:55:33'),

('order_claim_qr_20261116_v1','2026-11-16 06:37:40'),

('order_verification_dates_20261117_v1','2026-11-17 05:10:55'),

('payments_orders_20261115_v1','2026-11-15 06:43:43'),

('product_sizes_pickup_slots_20261116_v1','2026-11-16 06:44:04'),

('student_profile_images_20261117_v1','2026-11-17 06:07:06'),
('realtime_events_20261120_v1', CURRENT_TIMESTAMP),
('product_sets_independent_sizes_20261130_v1', CURRENT_TIMESTAMP);
SET FOREIGN_KEY_CHECKS=1;
SET UNIQUE_CHECKS=1;
