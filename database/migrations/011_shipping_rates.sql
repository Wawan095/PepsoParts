-- Migrasi 011: Dukungan Biaya Ongkos Kirim pada Pesanan
-- Tanpa FOREIGN KEY (menghindari errno 150).

ALTER TABLE `orders`
    ADD COLUMN `subtotal_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `customer_note`,
    ADD COLUMN `shipping_method` VARCHAR(100) NULL DEFAULT NULL AFTER `subtotal_amount`,
    ADD COLUMN `shipping_cost` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `shipping_method`;

UPDATE `orders` SET `subtotal_amount` = `total_amount` WHERE `subtotal_amount` = 0;
