-- Migration 007: Fix primary keys and auto-increment for orders, order_items, and related tables

ALTER TABLE `admins`
  ADD PRIMARY KEY IF NOT EXISTS (`id`),
  MODIFY `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT;

ALTER TABLE `categories`
  ADD PRIMARY KEY IF NOT EXISTS (`id`),
  MODIFY `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT;

ALTER TABLE `motor_types`
  ADD PRIMARY KEY IF NOT EXISTS (`id`),
  MODIFY `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT;

ALTER TABLE `orders`
  ADD PRIMARY KEY IF NOT EXISTS (`id`),
  MODIFY `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT;

ALTER TABLE `order_items`
  ADD PRIMARY KEY IF NOT EXISTS (`id`),
  MODIFY `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT;

ALTER TABLE `ai_usage_logs`
  MODIFY `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT;
