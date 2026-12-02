-- Migrasi 009: Tabel OTP Verifikasi Pendaftaran Akun Pelanggan
-- Tanpa FOREIGN KEY (menghindari errno 150); menggunakan INDEX.

CREATE TABLE IF NOT EXISTS `customer_otps` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `email` VARCHAR(150) NOT NULL,
    `purpose` VARCHAR(30) NOT NULL DEFAULT 'register',
    `otp_hash` VARCHAR(255) NOT NULL,
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 5,
    `expires_at` DATETIME NOT NULL,
    `verified_at` DATETIME NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_customer_otps_email_purpose` (`email`, `purpose`),
    INDEX `idx_customer_otps_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
