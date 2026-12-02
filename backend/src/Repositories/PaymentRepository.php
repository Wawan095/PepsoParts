<?php

declare(strict_types=1);

namespace Pepso\Repositories;

use Pepso\Core\Database;
use Pepso\Core\Logger;
use Pepso\Services\MidtransService;
use PDO;
use RuntimeException;

class PaymentRepository
{
    private PDO $db;
    private OrderRepository $orderRepo;

    public function __construct()
    {
        $this->db = Database::getConnection();
        $this->orderRepo = new OrderRepository();
    }

    /**
     * Inisiasi atau pakai ulang Snap Token untuk pesanan milik pelanggan.
     */
    public function initiatePayment(string $orderCode, int $customerId, MidtransService $midtrans): array
    {
        if (!$midtrans->isEnabled()) {
            throw new RuntimeException('Pembayaran online Midtrans belum diaktifkan.', 400);
        }

        // Jalankan lazy expiry untuk pesanan ini sebelum cek status
        $orderRow = $this->findOrderForCustomer($orderCode, $customerId);
        $this->expireOverduePayments((int)$orderRow['id']);

        // Ambil ulang setelah lazy expiry
        $order = $this->findOrderForCustomer($orderCode, $customerId);

        if ($order['payment_status'] === 'paid') {
            throw new RuntimeException('Pesanan ini sudah dibayar lunas.', 409);
        }
        if ($order['status'] !== 'new') {
            throw new RuntimeException('Pembayaran hanya dapat dilakukan untuk pesanan berstatus Baru (menunggu pembayaran).', 422);
        }

        // Cek apakah ada transaksi pending yang masih berlaku
        $stmt = $this->db->prepare(
            "SELECT * FROM payments
             WHERE order_id = ? AND status = 'pending'
               AND (expires_at IS NULL OR expires_at > NOW())
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([(int)$order['id']]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($existing && !empty($existing['snap_token'])) {
            return [
                'snap_token'        => $existing['snap_token'],
                'redirect_url'      => $existing['redirect_url'],
                'midtrans_order_id' => $existing['midtrans_order_id'],
                'attempt'           => (int)$existing['attempt'],
                'gross_amount'      => (int)$existing['gross_amount'],
                'expires_at'        => $existing['expires_at'],
                'reused'            => true,
            ];
        }

        // Hitung attempt berikutnya
        $maxStmt = $this->db->prepare("SELECT COALESCE(MAX(attempt), 0) FROM payments WHERE order_id = ?");
        $maxStmt->execute([(int)$order['id']]);
        $attempt = (int)$maxStmt->fetchColumn() + 1;

        $midtransOrderId = substr($order['code'] . '-' . $attempt, 0, 50);

        // Susun item_details dan gross_amount integer rupiah
        $itemsStmt = $this->db->prepare(
            "SELECT product_id, product_code, product_name, unit_price, quantity
             FROM order_items WHERE order_id = ? ORDER BY id ASC"
        );
        $itemsStmt->execute([(int)$order['id']]);
        $orderItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($orderItems)) {
            throw new RuntimeException('Item pesanan tidak ditemukan.', 422);
        }

        $itemDetails = [];
        $grossAmount = 0;
        foreach ($orderItems as $item) {
            $unitPrice = (int)round((float)$item['unit_price']);
            $qty = (int)$item['quantity'];
            $grossAmount += $unitPrice * $qty;
            $itemDetails[] = [
                'id'       => (string)($item['product_code'] ?: $item['product_id']),
                'price'    => $unitPrice,
                'quantity' => $qty,
                'name'     => mb_substr((string)$item['product_name'], 0, 50),
            ];
        }

        $shippingCostInt = max(0, (int)round((float)($order['shipping_cost'] ?? 0)));
        if ($shippingCostInt > 0) {
            $grossAmount += $shippingCostInt;
            $itemDetails[] = [
                'id'       => 'SHIPPING',
                'price'    => $shippingCostInt,
                'quantity' => 1,
                'name'     => mb_substr('Ongkir: ' . ($order['shipping_method'] ?: 'Pengiriman'), 0, 50),
            ];
        }

        $orderTotalInt = (int)round((float)$order['total_amount']);
        if ($grossAmount !== $orderTotalInt) {
            throw new RuntimeException('Total item tidak sesuai dengan total pesanan.', 422);
        }

        // Ambil data pelanggan untuk customer_details
        $custStmt = $this->db->prepare("SELECT name, email, whatsapp FROM customers WHERE id = ? LIMIT 1");
        $custStmt->execute([$customerId]);
        $customer = $custStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $expiryHours = $midtrans->getExpiryHours();
        $payload = [
            'transaction_details' => [
                'order_id'     => $midtransOrderId,
                'gross_amount' => $grossAmount,
            ],
            'item_details' => $itemDetails,
            'customer_details' => [
                'first_name' => (string)($customer['name'] ?? $order['customer_name']),
                'email'      => (string)($customer['email'] ?? ''),
                'phone'      => (string)($order['customer_whatsapp'] ?: ($customer['whatsapp'] ?? '')),
                'shipping_address' => [
                    'first_name' => (string)$order['customer_name'],
                    'phone'      => (string)$order['customer_whatsapp'],
                    'address'    => (string)$order['customer_address'],
                ],
            ],
            'expiry' => [
                'start_time' => date('Y-m-d H:i:s O'),
                'unit'       => 'hour',
                'duration'   => $expiryHours,
            ],
        ];

        $enabledPayments = $midtrans->getEnabledPayments();
        if (!empty($enabledPayments)) {
            $payload['enabled_payments'] = $enabledPayments;
        }

        // Panggil Snap API di luar DB lock
        $snapRes = $midtrans->createSnapTransaction($payload);
        $snapToken = (string)($snapRes['token'] ?? '');
        $redirectUrl = (string)($snapRes['redirect_url'] ?? '');

        if ($snapToken === '') {
            throw new RuntimeException('Snap token tidak diterima dari Midtrans.', 502);
        }

        // Simpan ke database secara atomik
        $this->db->beginTransaction();
        try {
            $lockStmt = $this->db->prepare("SELECT id, status, payment_status FROM orders WHERE id = ? FOR UPDATE");
            $lockStmt->execute([(int)$order['id']]);
            $lockedOrder = $lockStmt->fetch(PDO::FETCH_ASSOC);

            if (!$lockedOrder || $lockedOrder['status'] !== 'new' || $lockedOrder['payment_status'] === 'paid') {
                $this->db->rollBack();
                throw new RuntimeException('Status pesanan berubah sebelum token pembayaran disimpan.', 409);
            }

            $expiresAt = date('Y-m-d H:i:s', time() + ($expiryHours * 3600));

            $ins = $this->db->prepare(
                "INSERT INTO payments
                    (order_id, midtrans_order_id, attempt, snap_token, redirect_url, gross_amount, status, expires_at, raw_response)
                 VALUES (?, ?, ?, ?, ?, ?, 'pending', ?, ?)"
            );
            $ins->execute([
                (int)$order['id'],
                $midtransOrderId,
                $attempt,
                $snapToken,
                $redirectUrl,
                $grossAmount,
                $expiresAt,
                json_encode($snapRes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);

            $this->db->prepare("UPDATE orders SET payment_status = 'pending' WHERE id = ?")
                ->execute([(int)$order['id']]);

            $this->db->commit();

            return [
                'snap_token'        => $snapToken,
                'redirect_url'      => $redirectUrl,
                'midtrans_order_id' => $midtransOrderId,
                'attempt'           => $attempt,
                'gross_amount'      => $grossAmount,
                'expires_at'        => $expiresAt,
                'reused'            => false,
            ];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Ambil status pembayaran pesanan (akses pemilik atau public_token).
     * Jika $sync=true dan ada pembayaran pending, panggil Midtrans Get Status API.
     */
    public function getPaymentStatus(
        string $orderCode,
        ?string $publicToken,
        ?int $customerId,
        bool $sync,
        MidtransService $midtrans
    ): ?array {
        $order = $this->findAuthorizedOrder($orderCode, $publicToken, $customerId);
        if (!$order) {
            return null;
        }

        // Lazy expiry check
        $this->expireOverduePayments((int)$order['id']);

        $latest = $this->findLatestPaymentByOrderId((int)$order['id']);

        if ($sync && $latest && $latest['status'] === 'pending' && $midtrans->isEnabled()) {
            try {
                $statusData = $midtrans->getTransactionStatus($latest['midtrans_order_id']);
                $this->applyMidtransStatus($latest['midtrans_order_id'], $statusData, null);
                $latest = $this->findLatestPaymentByOrderId((int)$order['id']);
                $order = $this->findAuthorizedOrder($orderCode, $publicToken, $customerId) ?? $order;
            } catch (RuntimeException $e) {
                // Jika transaksi belum dipilih metodenya di Snap (Midtrans return 404), tetap kembalikan status lokal
                if ((int)$e->getCode() !== 404) {
                    Logger::warning('Midtrans sync status warning', [
                        'midtrans_order_id' => $latest['midtrans_order_id'],
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return [
            'order_code'     => $order['code'],
            'order_status'   => $order['status'],
            'payment_status' => $order['payment_status'],
            'paid_at'        => $order['paid_at'],
            'total_amount'   => (float)$order['total_amount'],
            'payment'        => $latest ? $this->sanitizePaymentForClient($latest) : null,
        ];
    }

    /**
     * Terapkan status dari Midtrans (dipanggil oleh webhook atau ?sync=1).
     */
    public function applyMidtransStatus(
        string $midtransOrderId,
        array $midtransData,
        ?array $rawNotificationPayload = null
    ): array {
        $txStatus    = strtolower((string)($midtransData['transaction_status'] ?? ''));
        $fraudStatus = strtolower((string)($midtransData['fraud_status'] ?? ''));
        $statusCode  = (string)($midtransData['status_code'] ?? '');
        $txId        = (string)($midtransData['transaction_id'] ?? '');
        $grossFloat  = (float)($midtransData['gross_amount'] ?? 0);
        $grossInt    = (int)round($grossFloat);

        $mappedStatus = $this->mapMidtransStatus($txStatus, $fraudStatus);

        $this->db->beginTransaction();
        try {
            $pStmt = $this->db->prepare("SELECT * FROM payments WHERE midtrans_order_id = ? FOR UPDATE");
            $pStmt->execute([$midtransOrderId]);
            $payment = $pStmt->fetch(PDO::FETCH_ASSOC);

            if (!$payment) {
                $this->db->rollBack();
                throw new RuntimeException("Pembayaran {$midtransOrderId} tidak ditemukan.", 404);
            }

            $oStmt = $this->db->prepare("SELECT * FROM orders WHERE id = ? FOR UPDATE");
            $oStmt->execute([(int)$payment['order_id']]);
            $order = $oStmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {
                $this->db->rollBack();
                throw new RuntimeException("Pesanan untuk {$midtransOrderId} tidak ditemukan.", 404);
            }

            // Validasi gross_amount
            $expectedGross = (int)$payment['gross_amount'];
            $orderGross    = (int)round((float)$order['total_amount']);
            if ($grossInt !== $expectedGross || $grossInt !== $orderGross) {
                $this->db->rollBack();
                Logger::error('Midtrans gross_amount mismatch', [
                    'midtrans_order_id' => $midtransOrderId,
                    'received' => $grossInt,
                    'expected' => $expectedGross,
                ]);
                throw new RuntimeException('Nominal pembayaran (gross_amount) tidak sesuai dengan total pesanan.', 422);
            }

            // Idempotency log untuk webhook
            if ($rawNotificationPayload !== null) {
                $eventKey = hash('sha256', implode('|', [
                    $midtransOrderId,
                    (string)($rawNotificationPayload['transaction_status'] ?? $txStatus),
                    (string)($rawNotificationPayload['status_code'] ?? $statusCode),
                    (string)($rawNotificationPayload['transaction_id'] ?? $txId),
                ]));

                $dupStmt = $this->db->prepare("SELECT id FROM payment_events WHERE event_key = ? LIMIT 1");
                $dupStmt->execute([$eventKey]);
                if ($dupStmt->fetch()) {
                    $this->db->commit();
                    return ['duplicate' => true, 'status' => $payment['status']];
                }

                $this->db->prepare(
                    "INSERT INTO payment_events (payment_id, event_key, payload) VALUES (?, ?, ?)"
                )->execute([
                    (int)$payment['id'],
                    $eventKey,
                    json_encode($rawNotificationPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ]);
            }

            // Monotonisitas: status paid tidak boleh turun ke pending/failed/expired
            $currentStatus = $payment['status'];
            $finalPaymentStatus = $mappedStatus;
            if ($currentStatus === 'paid' && $mappedStatus !== 'refunded') {
                $finalPaymentStatus = 'paid';
            } elseif ($currentStatus === 'refunded') {
                $finalPaymentStatus = 'refunded';
            } elseif (in_array($currentStatus, ['failed', 'expired'], true) && $mappedStatus === 'pending') {
                $finalPaymentStatus = $currentStatus;
            }

            $details = (new MidtransService())->extractPaymentDetails($midtransData);
            $paidAtSql = ($finalPaymentStatus === 'paid' && empty($payment['paid_at'])) ? 'NOW()' : 'paid_at';

            $this->db->prepare(
                "UPDATE payments
                 SET status = ?,
                     payment_type = COALESCE(?, payment_type),
                     payment_channel = COALESCE(?, payment_channel),
                     va_number = COALESCE(?, va_number),
                     qris_info = COALESCE(?, qris_info),
                     transaction_id = COALESCE(?, transaction_id),
                     fraud_status = COALESCE(?, fraud_status),
                     raw_response = ?,
                     paid_at = {$paidAtSql}
                 WHERE id = ?"
            )->execute([
                $finalPaymentStatus,
                $details['payment_type'],
                $details['payment_channel'],
                $details['va_number'],
                $details['qris_info'],
                $details['transaction_id'],
                $details['fraud_status'],
                json_encode($midtransData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                (int)$payment['id'],
            ]);

            // Sinkronkan ke tabel orders
            if ($finalPaymentStatus === 'paid') {
                if ($order['status'] === 'new') {
                    $this->db->prepare(
                        "UPDATE orders
                         SET payment_status = 'paid',
                             paid_at = COALESCE(paid_at, NOW()),
                             status = 'confirmed',
                             confirmed_at = COALESCE(confirmed_at, NOW())
                         WHERE id = ?"
                    )->execute([(int)$order['id']]);
                } else {
                    $this->db->prepare(
                        "UPDATE orders
                         SET payment_status = 'paid',
                             paid_at = COALESCE(paid_at, NOW())
                         WHERE id = ?"
                    )->execute([(int)$order['id']]);
                }
            } elseif (in_array($finalPaymentStatus, ['failed', 'expired'], true)) {
                if ($order['status'] !== 'cancelled') {
                    $this->db->prepare(
                        "UPDATE orders
                         SET payment_status = ?,
                             status = 'cancelled',
                             cancelled_at = COALESCE(cancelled_at, NOW())
                         WHERE id = ?"
                    )->execute([$finalPaymentStatus, (int)$order['id']]);
                    $this->orderRepo->restoreStockForOrder((int)$order['id']);
                } else {
                    $this->db->prepare("UPDATE orders SET payment_status = ? WHERE id = ?")
                        ->execute([$finalPaymentStatus, (int)$order['id']]);
                }
            } else {
                $this->db->prepare("UPDATE orders SET payment_status = ? WHERE id = ?")
                    ->execute([$finalPaymentStatus, (int)$order['id']]);
            }

            $this->db->commit();
            return ['duplicate' => false, 'status' => $finalPaymentStatus];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Kedaluwarsa otomatis pembayaran pending yang melewati expires_at.
     */
    public function expireOverduePayments(?int $onlyOrderId = null): int
    {
        $sql = "SELECT id, order_id FROM payments
                WHERE status = 'pending' AND expires_at IS NOT NULL AND expires_at <= NOW()";
        $params = [];
        if ($onlyOrderId !== null) {
            $sql .= " AND order_id = ?";
            $params[] = $onlyOrderId;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $overdue = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $count = 0;
        foreach ($overdue as $row) {
            $this->db->beginTransaction();
            try {
                $pLock = $this->db->prepare(
                    "SELECT id, order_id, status, expires_at FROM payments WHERE id = ? FOR UPDATE"
                );
                $pLock->execute([(int)$row['id']]);
                $payment = $pLock->fetch(PDO::FETCH_ASSOC);

                if (!$payment || $payment['status'] !== 'pending') {
                    $this->db->rollBack();
                    continue;
                }

                $oLock = $this->db->prepare("SELECT id, status FROM orders WHERE id = ? FOR UPDATE");
                $oLock->execute([(int)$payment['order_id']]);
                $order = $oLock->fetch(PDO::FETCH_ASSOC);

                $this->db->prepare("UPDATE payments SET status = 'expired' WHERE id = ?")
                    ->execute([(int)$payment['id']]);

                if ($order) {
                    if ($order['status'] === 'new') {
                        $this->db->prepare(
                            "UPDATE orders
                             SET payment_status = 'expired',
                                 status = 'cancelled',
                                 cancelled_at = COALESCE(cancelled_at, NOW())
                             WHERE id = ?"
                        )->execute([(int)$order['id']]);
                        $this->orderRepo->restoreStockForOrder((int)$order['id']);
                    } elseif ($order['status'] !== 'cancelled') {
                        $this->db->prepare("UPDATE orders SET payment_status = 'expired' WHERE id = ?")
                            ->execute([(int)$order['id']]);
                    }
                }

                $this->db->commit();
                $count++;
            } catch (\Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                Logger::error('Failed expiring payment', ['payment_id' => $row['id'], 'error' => $e->getMessage()]);
            }
        }

        return $count;
    }

    /**
     * Batalkan pembayaran pending di Midtrans ketika admin membatalkan pesanan.
     */
    public function cancelPendingForOrder(int $orderId, MidtransService $midtrans): void
    {
        $stmt = $this->db->prepare(
            "SELECT id, midtrans_order_id FROM payments WHERE order_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$orderId]);
        $pending = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pending) {
            return;
        }

        if ($midtrans->isEnabled()) {
            try {
                $midtrans->cancelTransaction($pending['midtrans_order_id']);
            } catch (RuntimeException $e) {
                // 404/412 berarti transaksi belum dipilih di Snap atau sudah selesai/batal di Midtrans
                Logger::warning('Midtrans cancel warning on admin order cancellation', [
                    'midtrans_order_id' => $pending['midtrans_order_id'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->db->prepare("UPDATE payments SET status = 'failed' WHERE id = ?")
            ->execute([(int)$pending['id']]);
        $this->db->prepare("UPDATE orders SET payment_status = 'failed' WHERE id = ?")
            ->execute([$orderId]);
    }

    /**
     * Pelanggan membatalkan pesanan & pembayaran yang masih menunggu (status new).
     */
    public function cancelOrderByCustomer(string $orderCode, int $customerId, MidtransService $midtrans): array
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT * FROM orders WHERE code = ? FOR UPDATE");
            $stmt->execute([$orderCode]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {
                $this->db->rollBack();
                throw new RuntimeException('Pesanan tidak ditemukan.', 404);
            }
            if ((int)$order['customer_id'] !== $customerId) {
                $this->db->rollBack();
                throw new RuntimeException('Anda tidak memiliki akses untuk membatalkan pesanan ini.', 403);
            }
            if ($order['payment_status'] === 'paid') {
                $this->db->rollBack();
                throw new RuntimeException('Pesanan yang sudah dibayar tidak dapat dibatalkan.', 409);
            }
            if ($order['status'] !== 'new') {
                $this->db->rollBack();
                throw new RuntimeException('Hanya pesanan yang masih menunggu pembayaran yang dapat dibatalkan.', 422);
            }

            $pStmt = $this->db->prepare(
                "SELECT * FROM payments WHERE order_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1 FOR UPDATE"
            );
            $pStmt->execute([(int)$order['id']]);
            $pending = $pStmt->fetch(PDO::FETCH_ASSOC);

            if ($pending) {
                if ($midtrans->isEnabled()) {
                    try {
                        $midtrans->cancelTransaction($pending['midtrans_order_id']);
                    } catch (RuntimeException $e) {
                        // 404/412 berarti transaksi belum dipilih di Snap atau sudah selesai/batal di Midtrans
                        Logger::warning('Midtrans cancel warning on customer cancellation', [
                            'midtrans_order_id' => $pending['midtrans_order_id'],
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                $this->db->prepare("UPDATE payments SET status = 'failed' WHERE order_id = ? AND status = 'pending'")
                    ->execute([(int)$order['id']]);
            }

            $newPaymentStatus = ($order['payment_status'] === 'pending' || $pending) ? 'failed' : $order['payment_status'];

            $this->db->prepare(
                "UPDATE orders
                 SET status = 'cancelled',
                     payment_status = ?,
                     cancelled_at = COALESCE(cancelled_at, NOW())
                 WHERE id = ?"
            )->execute([$newPaymentStatus, (int)$order['id']]);

            $this->orderRepo->restoreStockForOrder((int)$order['id']);
            $this->db->commit();

            $latest = $this->findLatestPaymentByOrderId((int)$order['id']);

            return [
                'order_code'     => $order['code'],
                'order_status'   => 'cancelled',
                'payment_status' => $newPaymentStatus,
                'payment'        => $latest ? $this->sanitizePaymentForClient($latest) : null,
            ];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function findPaymentByMidtransOrderId(string $midtransOrderId): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM payments WHERE midtrans_order_id = ? LIMIT 1");
        $stmt->execute([$midtransOrderId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function findOrderForCustomer(string $orderCode, int $customerId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM orders WHERE code = ? LIMIT 1");
        $stmt->execute([$orderCode]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            throw new RuntimeException('Pesanan tidak ditemukan.', 404);
        }
        if ((int)$order['customer_id'] !== $customerId) {
            throw new RuntimeException('Anda tidak memiliki akses ke pesanan ini.', 403);
        }
        return $order;
    }

    private function findAuthorizedOrder(string $orderCode, ?string $publicToken, ?int $customerId): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM orders WHERE code = ? LIMIT 1");
        $stmt->execute([$orderCode]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            return null;
        }

        $tokenMatch = $publicToken !== null && $publicToken !== '' && hash_equals((string)$order['public_token'], $publicToken);
        $ownerMatch = $customerId !== null && $customerId > 0 && (int)$order['customer_id'] === $customerId;

        if (!$tokenMatch && !$ownerMatch) {
            return null;
        }
        return $order;
    }

    private function findLatestPaymentByOrderId(int $orderId): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM payments WHERE order_id = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([$orderId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function sanitizePaymentForClient(array $payment): array
    {
        return [
            'id'                => (int)$payment['id'],
            'midtrans_order_id' => $payment['midtrans_order_id'],
            'attempt'           => (int)$payment['attempt'],
            'snap_token'        => $payment['status'] === 'pending' ? $payment['snap_token'] : null,
            'payment_type'      => $payment['payment_type'],
            'payment_channel'   => $payment['payment_channel'],
            'va_number'         => $payment['va_number'],
            'qris_info'         => $payment['qris_info'],
            'gross_amount'      => (int)$payment['gross_amount'],
            'status'            => $payment['status'],
            'transaction_id'    => $payment['transaction_id'],
            'fraud_status'      => $payment['fraud_status'],
            'paid_at'           => $payment['paid_at'],
            'expires_at'        => $payment['expires_at'],
            'created_at'        => $payment['created_at'],
        ];
    }

    private function mapMidtransStatus(string $txStatus, string $fraudStatus): string
    {
        return match ($txStatus) {
            'settlement' => 'paid',
            'capture'    => ($fraudStatus === 'challenge') ? 'pending' : 'paid',
            'pending'    => 'pending',
            'deny', 'cancel', 'failure' => 'failed',
            'expire'     => 'expired',
            'refund', 'partial_refund' => 'refunded',
            default      => 'pending',
        };
    }
}
