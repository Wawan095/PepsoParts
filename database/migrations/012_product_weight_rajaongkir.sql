-- Migration: 012_product_weight_rajaongkir.sql
-- Menambahkan berat produk (dalam gram) untuk perhitungan ongkos kirim RajaOngkir

ALTER TABLE products
    ADD COLUMN weight_grams INT UNSIGNED NOT NULL DEFAULT 500 AFTER stock;
