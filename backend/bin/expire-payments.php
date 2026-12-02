<?php

declare(strict_types=1);

/**
 * Skrip CLI untuk menandai pembayaran pending yang melewati batas waktu (expires_at)
 * sebagai expired, membatalkan pesanan terkait, dan mengembalikan stok secara idempoten.
 *
 * Jalankan via Task Scheduler / cron:
 *   C:\xampp\php\php.exe backend/bin/expire-payments.php
 */

require_once __DIR__ . '/../src/Autoload.php';

use Pepso\Core\Config;
use Pepso\Repositories\PaymentRepository;

Config::load(__DIR__ . '/../.env');
date_default_timezone_set(Config::get('TIMEZONE', 'Asia/Jakarta'));

$repo = new PaymentRepository();
$expiredCount = $repo->expireOverduePayments();

echo '[' . date('Y-m-d H:i:s') . "] Pembayaran kedaluwarsa diproses: {$expiredCount}" . PHP_EOL;
