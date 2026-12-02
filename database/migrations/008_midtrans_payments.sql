-- Migrasi 008: Tabel Pembayaran Midtrans & Log Idempotensi
-- Tanpa FOREIGN KEY (menghindari errno 150); relasi menggunakan INDEX.

CREATE TABLE IF NOT EXISTS `payments` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `order_id` INT UNSIGNED NOT NULL,
    `midtrans_order_id` VARCHAR(50) NOT NULL,
    `attempt` INT UNSIGNED NOT NULL DEFAULT 1,
    `snap_token` VARCHAR(255) NULL DEFAULT NULL,
    `redirect_url` VARCHAR(500) NULL DEFAULT NULL,
    `payment_type` VARCHAR(50) NULL DEFAULT NULL,
    `payment_channel` VARCHAR(50) NULL DEFAULT NULL,
    `va_number` VARCHAR(100) NULL DEFAULT NULL,
    `qris_info` TEXT NULL DEFAULT NULL,
    `gross_amount` INT UNSIGNED NOT NULL,
    `status` ENUM('pending', 'paid', 'failed', 'expired', 'refunded') NOT NULL DEFAULT 'pending',
    `transaction_id` VARCHAR(100) NULL DEFAULT NULL,
    `fraud_status` VARCHAR(30) NULL DEFAULT NULL,
    `raw_response` JSON NULL DEFAULT NULL,
    `paid_at` TIMESTAMP NULL DEFAULT NULL,
    `expires_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_midtrans_order_id` (`midtrans_order_id`),
    INDEX `idx_payments_order_id` (`order_id`),
    INDEX `idx_payments_status_expires` (`status`, `expires_at`),
    INDEX `idx_payments_transaction_id` (`transaction_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payment_events` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `payment_id` INT UNSIGNED NOT NULL,
    `event_key` CHAR(64) NOT NULL,
    `payload` JSON NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_payment_events_key` (`event_key`),
    INDEX `idx_payment_events_payment_id` (`payment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `orders`
    ADD COLUMN `payment_status` ENUM('unpaid', 'pending', 'paid', 'failed', 'expired', 'refunded') NOT NULL DEFAULT 'unpaid' AFTER `status`,
    ADD COLUMN `paid_at` TIMESTAMP NULL DEFAULT NULL AFTER `confirmed_at`;
