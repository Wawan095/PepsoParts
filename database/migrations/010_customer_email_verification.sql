-- Migrasi 010: Verifikasi Email Pelanggan & Tabel OTP (HMAC-SHA256)
-- Tanpa FOREIGN KEY (menghindari errno 150); relasi menggunakan INDEX.

ALTER TABLE `customers`
    ADD COLUMN `email_verified_at` DATETIME NULL DEFAULT NULL AFTER `last_login_at`,
    ADD INDEX `idx_customers_email_verified` (`email_verified_at`);

CREATE TABLE IF NOT EXISTS `email_otps` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `customer_id` INT UNSIGNED NOT NULL,
    `code_hash` CHAR(64) NOT NULL,
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 5,
    `expires_at` DATETIME NOT NULL,
    `consumed_at` DATETIME NULL DEFAULT NULL,
    `last_sent_at` DATETIME NOT NULL,
    `ip` VARCHAR(45) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_email_otps_customer` (`customer_id`),
    INDEX `idx_email_otps_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
