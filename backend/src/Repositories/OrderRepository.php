<?php

declare(strict_types=1);

namespace Pepso\Repositories;

use Pepso\Core\Database;
use PDO;
use PDOException;
use RuntimeException;

class OrderRepository
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    // ─── Code & Token Generation ──────────────────────────────────────────────

    public function generateCode(): string
    {
        $date = date('ymd');
        $prefix = 'PO-' . $date . '-';

        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM orders WHERE code LIKE ?"
        );
        $stmt->execute([$prefix . '%']);
        $seq = (int)$stmt->fetchColumn() + 1;

        return $prefix . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
    }

    public function generatePublicToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    // ─── Create Order (Atomic) ────────────────────────────────────────────────

    /**
     * Creates an order atomically:
     *  1. Lock product rows with SELECT … FOR UPDATE
     *  2. Validate stock availability
     *  3. Deduct stock and auto-update status
     *  4. Insert order + order_items
     */
    public function createOrder(array $data): array
    {
        $this->db->beginTransaction();
        try {
            $orderCode   = $this->generateCode();
            $publicToken = $this->generatePublicToken();
            $totalAmount = 0.0;
            $itemSnapshots = [];

            $productRepo = new ProductRepository();

            // Consolidate duplicate items if any
            $consolidatedItems = [];
            foreach ($data['items'] as $item) {
                $pid = (int)($item['product_id'] ?? 0);
                $vid = (int)($item['variant_id'] ?? 0);
                $qty = (int)($item['quantity'] ?? 0);
                if ($pid <= 0 || $qty <= 0) continue;
                $key = "{$pid}:{$vid}";
                if (isset($consolidatedItems[$key])) {
                    $consolidatedItems[$key]['quantity'] += $qty;
                } else {
                    $consolidatedItems[$key] = [
                        'product_id' => $pid,
                        'variant_id' => $vid,
                        'quantity'   => $qty,
                    ];
                }
            }

            foreach ($consolidatedItems as $item) {
                $productId = (int)$item['product_id'];
                $variantId = (int)($item['variant_id'] ?? 0);
                $qty       = (int)$item['quantity'];

                // Lock the product row
                $stmt = $this->db->prepare(
                    "SELECT id, code, name, price, stock, status FROM products
                     WHERE id = ? AND deleted_at IS NULL
                     FOR UPDATE"
                );
                $stmt->execute([$productId]);
                $product = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$product) {
                    throw new RuntimeException("Produk ID {$productId} tidak ditemukan.");
                }
                if ($product['status'] !== 'available') {
                    throw new RuntimeException("Produk \"{$product['name']}\" sudah tidak tersedia.");
                }

                $variantName = null;
                $snapshotName = $product['name'];

                if ($productRepo->hasVariants($productId)) {
                    // Produk bervarian: pelanggan wajib memilih varian
                    if ($variantId <= 0) {
                        throw new RuntimeException("Silakan pilih varian untuk produk \"{$product['name']}\".");
                    }
                    $vStmt = $this->db->prepare(
                        "SELECT id, name, price, stock FROM product_variants
                         WHERE id = ? AND product_id = ? FOR UPDATE"
                    );
                    $vStmt->execute([$variantId, $productId]);
                    $variant = $vStmt->fetch(PDO::FETCH_ASSOC);

                    if (!$variant) {
                        throw new RuntimeException("Varian untuk produk \"{$product['name']}\" tidak ditemukan.");
                    }
                    if ((int)$variant['stock'] < $qty) {
                        throw new RuntimeException(
                            "Stok tidak cukup untuk \"{$product['name']}\" varian {$variant['name']}. " .
                            "Tersedia: {$variant['stock']}, diminta: {$qty}."
                        );
                    }

                    $unitPrice    = (float)$variant['price'];
                    $variantName  = $variant['name'];
                    $snapshotName = $product['name'] . ' (' . $variant['name'] . ')';

                    $this->db->prepare(
                        "UPDATE product_variants SET stock = stock - ? WHERE id = ?"
                    )->execute([$qty, $variantId]);
                    $productRepo->recalcFromVariants($productId);
                } else {
                    $variantId = 0;
                    if ((int)$product['stock'] < $qty) {
                        throw new RuntimeException(
                            "Stok tidak cukup untuk produk \"{$product['name']}\". " .
                            "Tersedia: {$product['stock']}, diminta: {$qty}."
                        );
                    }

                    $unitPrice = (float)$product['price'];

                    // Deduct stock
                    $newStock = (int)$product['stock'] - $qty;
                    $newStatus = $newStock === 0 ? 'sold' : 'available';
                    $this->db->prepare(
                        "UPDATE products SET stock = ?, status = ? WHERE id = ?"
                    )->execute([$newStock, $newStatus, $productId]);
                }

                $subtotal = $unitPrice * $qty;
                $totalAmount += $subtotal;

                $itemSnapshots[] = [
                    'product_id'   => $productId,
                    'variant_id'   => $variantId > 0 ? $variantId : null,
                    'product_code' => $product['code'] ?? ('PS-' . $productId),
                    'product_name' => $snapshotName,
                    'variant_name' => $variantName,
                    'unit_price'   => $unitPrice,
                    'quantity'     => $qty,
                    'subtotal'     => $subtotal,
                ];
            }

            $subtotalAmount = $totalAmount;
            $shippingMethod = isset($data['shipping_method']) ? mb_substr(trim((string)$data['shipping_method']), 0, 100) : null;
            $shippingCost   = max(0.0, (float)($data['shipping_cost'] ?? 0));
            $totalAmount    = $subtotalAmount + $shippingCost;

            // Insert order
            $stmt = $this->db->prepare(
                "INSERT INTO orders
                    (code, public_token, customer_id, customer_name, customer_whatsapp,
                     customer_address, customer_note, subtotal_amount, shipping_method, shipping_cost, total_amount, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'new')"
            );
            $stmt->execute([
                $orderCode,
                $publicToken,
                !empty($data['customer_id']) ? (int)$data['customer_id'] : null,
                $data['customer_name'],
                $data['customer_whatsapp'],
                $data['customer_address'],
                $data['customer_note'] ?? '',
                $subtotalAmount,
                $shippingMethod,
                $shippingCost,
                $totalAmount,
            ]);
            $orderId = (int)$this->db->lastInsertId();

            // Insert order_items
            $itemStmt = $this->db->prepare(
                "INSERT INTO order_items
                    (order_id, product_id, variant_id, product_code, product_name, variant_name,
                     unit_price, quantity, subtotal)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            foreach ($itemSnapshots as $snap) {
                $itemStmt->execute([
                    $orderId,
                    $snap['product_id'],
                    $snap['variant_id'],
                    $snap['product_code'],
                    $snap['product_name'],
                    $snap['variant_name'],
                    $snap['unit_price'],
                    $snap['quantity'],
                    $snap['subtotal'],
                ]);
            }

            $this->db->commit();

            return [
                'id'              => $orderId,
                'order_code'      => $orderCode,
                'code'            => $orderCode,
                'public_token'    => $publicToken,
                'subtotal_amount' => $subtotalAmount,
                'shipping_method' => $shippingMethod,
                'shipping_cost'   => $shippingCost,
                'total_amount'    => $totalAmount,
            ];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    // ─── Find Methods ─────────────────────────────────────────────────────────

    public function findByCode(string $code, string $token): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT o.*, o.code as order_code, GROUP_CONCAT(
                JSON_OBJECT(
                    'id', oi.id,
                    'product_id', oi.product_id,
                    'product_code', oi.product_code,
                    'product_name', oi.product_name,
                    'variant_name', oi.variant_name,
                    'unit_price', oi.unit_price,
                    'quantity', oi.quantity,
                    'subtotal', oi.subtotal
                )
             ) as items_json
             FROM orders o
             LEFT JOIN order_items oi ON oi.order_id = o.id
             WHERE o.code = ? AND o.public_token = ?
             GROUP BY o.id"
        );
        $stmt->execute([$code, $token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        return $this->hydrateOrder($row);
    }

    public function findById(int $id, bool $withItems = false): ?array
    {
        if ($withItems) {
            $stmt = $this->db->prepare(
                "SELECT o.*, o.code as order_code, GROUP_CONCAT(
                    JSON_OBJECT(
                        'id', oi.id,
                        'product_id', oi.product_id,
                        'product_code', oi.product_code,
                        'product_name', oi.product_name,
                    'variant_name', oi.variant_name,
                        'unit_price', oi.unit_price,
                        'quantity', oi.quantity,
                        'subtotal', oi.subtotal
                    )
                 ) as items_json
                 FROM orders o
                 LEFT JOIN order_items oi ON oi.order_id = o.id
                 WHERE o.id = ?
                 GROUP BY o.id"
            );
        } else {
            $stmt = $this->db->prepare("SELECT o.*, o.code as order_code FROM orders o WHERE o.id = ?");
        }

        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        return $withItems ? $this->hydrateOrder($row) : $row;
    }

    public function findAdminByCode(string $code): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT o.*, o.code as order_code, GROUP_CONCAT(
                JSON_OBJECT(
                    'id', oi.id,
                    'product_id', oi.product_id,
                    'product_code', oi.product_code,
                    'product_name', oi.product_name,
                    'variant_name', oi.variant_name,
                    'unit_price', oi.unit_price,
                    'quantity', oi.quantity,
                    'subtotal', oi.subtotal
                )
             ) as items_json
             FROM orders o
             LEFT JOIN order_items oi ON oi.order_id = o.id
             WHERE o.code = ?
             GROUP BY o.id"
        );
        $stmt->execute([$code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrateOrder($row) : null;
    }

    // ─── Admin Search / List ──────────────────────────────────────────────────

    public function search(array $params): array
    {
        $where  = ['1=1'];
        $bind   = [];
        $limit  = min((int)($params['limit'] ?? 20), 100);
        $offset = (int)($params['offset'] ?? 0);

        if (!empty($params['status'])) {
            $where[] = 'o.status = ?';
            $bind[]  = $params['status'];
        }

        if (!empty($params['q'])) {
            $where[] = '(o.code LIKE ? OR o.customer_name LIKE ? OR o.customer_whatsapp LIKE ?)';
            $q = '%' . $params['q'] . '%';
            $bind = array_merge($bind, [$q, $q, $q]);
        }

        if (!empty($params['date_from'])) {
            $where[] = 'DATE(o.created_at) >= ?';
            $bind[]  = $params['date_from'];
        }

        if (!empty($params['date_to'])) {
            $where[] = 'DATE(o.created_at) <= ?';
            $bind[]  = $params['date_to'];
        }

        $whereStr = implode(' AND ', $where);

        // Total count
        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM orders o WHERE {$whereStr}");
        $countStmt->execute($bind);
        $total = (int)$countStmt->fetchColumn();

        // Data
        $dataStmt = $this->db->prepare(
            "SELECT o.id, o.code, o.code as order_code, o.customer_name, o.customer_whatsapp,
                    o.total_amount, o.status, o.payment_status, o.paid_at, o.created_at, o.admin_note,
                    (SELECT p.transaction_id FROM payments p WHERE p.order_id = o.id ORDER BY p.id DESC LIMIT 1) as midtrans_transaction_id,
                    (SELECT p.midtrans_order_id FROM payments p WHERE p.order_id = o.id ORDER BY p.id DESC LIMIT 1) as midtrans_order_id,
                    (SELECT COUNT(*) FROM order_items WHERE order_id = o.id) as items_count
             FROM orders o
             WHERE {$whereStr}
             ORDER BY o.created_at DESC
             LIMIT ? OFFSET ?"
        );
        $dataStmt->execute(array_merge($bind, [$limit, $offset]));
        $rows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);

        return ['total' => $total, 'data' => $rows];
    }

    // ─── Status Update ────────────────────────────────────────────────────────

    /**
     * Valid transitions: new→confirmed, new→cancelled
     *                    confirmed→shipped, confirmed→cancelled
     *                    shipped→completed
     */
    public function updateStatus(int $id, string $newStatus): bool
    {
        return $this->updateStatusByIdentifier('id', $id, $newStatus);
    }

    public function updateStatusByCode(string $code, string $newStatus): bool
    {
        return $this->updateStatusByIdentifier('code', $code, $newStatus);
    }

    private function updateStatusByIdentifier(string $column, int|string $identifier, string $newStatus): bool
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT id, status FROM orders WHERE {$column} = ? FOR UPDATE");
            $stmt->execute([$identifier]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {
                $this->db->rollBack();
                return false;
            }

            $currentStatus = $order['status'];

            $allowedTransitions = [
                'new'       => ['confirmed', 'cancelled'],
                'confirmed' => ['cancelled'],
                'shipped'   => ['completed'],
            ];

            if (!isset($allowedTransitions[$currentStatus]) ||
                !in_array($newStatus, $allowedTransitions[$currentStatus], true)) {
                $this->db->rollBack();
                throw new RuntimeException(
                    "Transisi status tidak valid: {$currentStatus} → {$newStatus}"
                );
            }

            // Restore stock if cancelling a new or confirmed order (idempotent via FOR UPDATE)
            if ($newStatus === 'cancelled' && in_array($currentStatus, ['new', 'confirmed'], true)) {
                $idCount = $this->db->prepare("SELECT COUNT(*) FROM orders WHERE id = ?");
                $idCount->execute([(int)$order['id']]);
                if ((int)$idCount->fetchColumn() > 1) {
                    $this->db->rollBack();
                    throw new RuntimeException(
                        'Pesanan tidak dapat dibatalkan karena ID database duplikat; perbaiki data pesanan terlebih dahulu.'
                    );
                }
                $this->restoreStock((int)$order['id']);
            }

            $timestampCol = match ($newStatus) {
                'confirmed' => 'confirmed_at = NOW()',
                'completed' => 'completed_at = NOW()',
                'cancelled' => 'cancelled_at = NOW()',
                default     => null,
            };

            $sql = "UPDATE orders SET status = ?" . ($timestampCol ? ", {$timestampCol}" : '') . " WHERE {$column} = ?";
            $this->db->prepare($sql)->execute([$newStatus, $identifier]);

            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function updateShipping(int $id, string $courier, string $trackingNumber): bool
    {
        return $this->updateShippingByIdentifier('id', $id, $courier, $trackingNumber);
    }

    public function updateShippingByCode(string $code, string $courier, string $trackingNumber): bool
    {
        return $this->updateShippingByIdentifier('code', $code, $courier, $trackingNumber);
    }

    private function updateShippingByIdentifier(
        string $column,
        int|string $identifier,
        string $courier,
        string $trackingNumber
    ): bool
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT status FROM orders WHERE {$column} = ? FOR UPDATE");
            $stmt->execute([$identifier]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {
                $this->db->rollBack();
                return false;
            }

            if (!in_array($order['status'], ['confirmed', 'shipped'], true)) {
                $this->db->rollBack();
                throw new RuntimeException('Informasi pengiriman hanya dapat diisi untuk pesanan yang dikonfirmasi atau dikirim.');
            }

            $statusUpdate = $order['status'] === 'confirmed' ? ", status = 'shipped'" : '';
            $this->db->prepare(
                "UPDATE orders SET courier = ?, tracking_number = ?{$statusUpdate} WHERE {$column} = ?"
            )->execute([$courier, $trackingNumber, $identifier]);

            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function confirmOrderReceived(int $customerId, string $code): bool
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "SELECT id, status FROM orders WHERE code = ? AND customer_id = ? FOR UPDATE"
            );
            $stmt->execute([$code, $customerId]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {
                $this->db->rollBack();
                return false;
            }

            if ($order['status'] !== 'shipped') {
                $this->db->rollBack();
                throw new RuntimeException('Pesanan hanya dapat diselesaikan setelah berstatus Dikirim.');
            }

            $this->db->prepare(
                "UPDATE orders
                 SET status = 'completed', completed_at = NOW(), admin_received_notified_at = NULL
                 WHERE id = ?"
            )->execute([(int)$order['id']]);

            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function acknowledgeReceivedNotification(int $id): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE orders
             SET admin_received_notified_at = NOW()
             WHERE id = ? AND status = 'completed' AND admin_received_notified_at IS NULL"
        );
        $stmt->execute([$id]);

        if ($stmt->rowCount() > 0) {
            return true;
        }

        $check = $this->db->prepare(
            "SELECT status, admin_received_notified_at FROM orders WHERE id = ?"
        );
        $check->execute([$id]);
        $order = $check->fetch(PDO::FETCH_ASSOC);

        return $order && $order['status'] === 'completed' && $order['admin_received_notified_at'] !== null;
    }

    public function acknowledgeReceivedNotificationByCode(string $code): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE orders
             SET admin_received_notified_at = NOW()
             WHERE code = ? AND status = 'completed' AND admin_received_notified_at IS NULL"
        );
        $stmt->execute([$code]);

        if ($stmt->rowCount() > 0) {
            return true;
        }

        $check = $this->db->prepare(
            "SELECT status, admin_received_notified_at FROM orders WHERE code = ?"
        );
        $check->execute([$code]);
        $order = $check->fetch(PDO::FETCH_ASSOC);

        return $order && $order['status'] === 'completed' && $order['admin_received_notified_at'] !== null;
    }

    public function countAdminNotifications(): array
    {
        $stmt = $this->db->query(
            "SELECT
                COUNT(CASE WHEN status = 'new' THEN 1 END) AS new_orders,
                COUNT(CASE WHEN status = 'completed' AND admin_received_notified_at IS NULL THEN 1 END) AS customer_received"
            . " FROM orders"
        );
        $counts = $stmt->fetch(PDO::FETCH_ASSOC);
        $newOrders = (int)$counts['new_orders'];
        $customerReceived = (int)$counts['customer_received'];

        return [
            'count' => $newOrders,
            'new_orders' => $newOrders,
            'customer_received' => $customerReceived,
        ];
    }

    public function acknowledgeAllReceivedNotifications(): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE orders
             SET admin_received_notified_at = NOW()
             WHERE status = 'completed' AND admin_received_notified_at IS NULL"
        );
        return $stmt->execute();
    }

    public function restoreStockForOrder(int $orderId): void
    {
        $this->restoreStock($orderId);
    }

    private function restoreStock(int $orderId): void
    {
        $items = $this->db->prepare(
            "SELECT product_id, variant_id, quantity FROM order_items WHERE order_id = ?"
        );
        $items->execute([$orderId]);
        $productRepo = new ProductRepository();

        foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $item) {
            if (!$item['product_id']) continue;

            // Lock product row
            $lock = $this->db->prepare(
                "SELECT stock, status FROM products WHERE id = ? FOR UPDATE"
            );
            $lock->execute([$item['product_id']]);
            $product = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$product) continue;

            if (!empty($item['variant_id'])) {
                // Kembalikan stok ke varian (jika varian masih ada), lalu hitung ulang produk
                $this->db->prepare(
                    "UPDATE product_variants SET stock = stock + ? WHERE id = ? AND product_id = ?"
                )->execute([(int)$item['quantity'], $item['variant_id'], $item['product_id']]);
                $productRepo->recalcFromVariants((int)$item['product_id']);
                continue;
            }

            $newStock  = (int)$product['stock'] + (int)$item['quantity'];
            $newStatus = $product['status'] === 'sold' ? 'available' : $product['status'];
            $this->db->prepare(
                "UPDATE products SET stock = ?, status = ? WHERE id = ?"
            )->execute([$newStock, $newStatus, $item['product_id']]);
        }
    }

    // ─── Admin Note ──────────────────────────────────────────────────────────

    public function updateNote(int $id, string $note): bool
    {
        $stmt = $this->db->prepare("UPDATE orders SET admin_note = ? WHERE id = ?");
        return $stmt->execute([$note, $id]);
    }

    public function updateNoteByCode(string $code, string $note): bool
    {
        $stmt = $this->db->prepare("UPDATE orders SET admin_note = ? WHERE code = ?");
        return $stmt->execute([$note, $code]);
    }

    // ─── Delete Order ────────────────────────────────────────────────────────

    public function deleteOrder(int $id, bool $restoreStock = true): bool
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT id, status FROM orders WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {
                $this->db->rollBack();
                return false;
            }

            // If order was active (not cancelled, not completed), restore product stock
            if ($restoreStock && $order['status'] !== 'cancelled' && $order['status'] !== 'completed') {
                $this->restoreStock($id);
            }

            // Remove order_items explicitly
            $this->db->prepare("DELETE FROM order_items WHERE order_id = ?")->execute([$id]);

            // Remove order
            $this->db->prepare("DELETE FROM orders WHERE id = ?")->execute([$id]);

            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function deleteOrderByCode(string $code, bool $restoreStock = true): bool
    {
        $stmt = $this->db->prepare("SELECT id FROM orders WHERE code = ?");
        $stmt->execute([$code]);
        $id = $stmt->fetchColumn();
        if (!$id) {
            return false;
        }
        return $this->deleteOrder((int)$id, $restoreStock);
    }

    // ─── Badge Count ─────────────────────────────────────────────────────────

    public function countNew(): int
    {
        $stmt = $this->db->query("SELECT COUNT(*) FROM orders WHERE status = 'new'");
        return (int)$stmt->fetchColumn();
    }

    // ─── Reports ─────────────────────────────────────────────────────────────

    public function stockReport(): array
    {
        $stmt = $this->db->query(
            "SELECT p.id, p.code as product_code, p.name, c.name as category,
                    p.price, p.stock, p.status
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE p.deleted_at IS NULL
             ORDER BY c.name, p.name"
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function salesReport(string $dateFrom, string $dateTo): array
    {
        // Pesanan dihitung sebagai penjualan sah apabila tidak dibatalkan dan sudah dibayar atau dikonfirmasi/dikirim/selesai
        $validSaleCond = "o.status != 'cancelled' AND (o.payment_status = 'paid' OR o.status IN ('confirmed', 'shipped', 'completed'))";

        // Summary (menghitung seluruh status dalam rentang tanggal agar Pesanan Dibatalkan & Belum Bayar akurat)
        $summaryStmt = $this->db->prepare(
            "SELECT
                COUNT(CASE WHEN {$validSaleCond} THEN 1 END) as total_orders,
                COUNT(CASE WHEN o.status = 'new' AND (o.payment_status IS NULL OR o.payment_status != 'paid') THEN 1 END) as unpaid_orders,
                COALESCE(SUM(CASE WHEN {$validSaleCond} THEN o.subtotal_amount ELSE 0 END), 0) as product_revenue,
                COALESCE(SUM(CASE WHEN {$validSaleCond} THEN o.shipping_cost ELSE 0 END), 0) as shipping_revenue,
                COALESCE(SUM(CASE WHEN {$validSaleCond} THEN o.total_amount ELSE 0 END), 0) as total_revenue,
                COUNT(CASE WHEN o.status = 'completed' THEN 1 END) as completed_orders,
                COUNT(CASE WHEN o.status = 'cancelled' THEN 1 END) as cancelled_orders
             FROM orders o
             WHERE DATE(o.created_at) BETWEEN ? AND ?"
        );
        $summaryStmt->execute([$dateFrom, $dateTo]);
        $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC);

        // By category (hanya penjualan sah)
        $catStmt = $this->db->prepare(
            "SELECT COALESCE(c.name, 'Lainnya') as category,
                    SUM(oi.quantity) as items_sold,
                    SUM(oi.subtotal) as revenue
             FROM order_items oi
             JOIN orders o ON o.id = oi.order_id
             LEFT JOIN products p ON p.id = oi.product_id
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE DATE(o.created_at) BETWEEN ? AND ?
               AND {$validSaleCond}
             GROUP BY c.id, c.name
             ORDER BY revenue DESC"
        );
        $catStmt->execute([$dateFrom, $dateTo]);
        $byCategory = $catStmt->fetchAll(PDO::FETCH_ASSOC);

        // Items sold detail (rincian barang terjual dari penjualan sah)
        $itemsSoldStmt = $this->db->prepare(
            "SELECT oi.product_code, oi.product_name, oi.variant_name,
                    SUM(oi.quantity) as quantity_sold,
                    SUM(oi.subtotal) as total_revenue,
                    COUNT(DISTINCT oi.order_id) as order_count
             FROM order_items oi
             JOIN orders o ON o.id = oi.order_id
             WHERE DATE(o.created_at) BETWEEN ? AND ?
               AND {$validSaleCond}
             GROUP BY oi.product_code, oi.product_name, oi.variant_name
             ORDER BY quantity_sold DESC, total_revenue DESC"
        );
        $itemsSoldStmt->execute([$dateFrom, $dateTo]);
        $itemsSold = $itemsSoldStmt->fetchAll(PDO::FETCH_ASSOC);

        // Orders list
        $ordersStmt = $this->db->prepare(
            "SELECT o.id, o.code as order_code, o.customer_name, o.customer_whatsapp,
                    o.subtotal_amount, o.shipping_cost, o.total_amount, o.status, o.payment_status, o.created_at,
                    (SELECT COUNT(*) FROM order_items WHERE order_id = o.id) as items_count
             FROM orders o
             WHERE DATE(o.created_at) BETWEEN ? AND ?
             ORDER BY o.created_at DESC"
        );
        $ordersStmt->execute([$dateFrom, $dateTo]);
        $orders = $ordersStmt->fetchAll(PDO::FETCH_ASSOC);

        // Attach purchased items to each order
        $orderIds = array_column($orders, 'id');
        $itemsByOrder = [];
        if (!empty($orderIds)) {
            $inPlaceholders = implode(',', array_fill(0, count($orderIds), '?'));
            $itemStmt = $this->db->prepare(
                "SELECT oi.id, oi.order_id, oi.product_id, oi.product_code, oi.product_name,
                        oi.variant_name, oi.unit_price, oi.quantity, oi.subtotal
                 FROM order_items oi
                 WHERE oi.order_id IN ($inPlaceholders)
                 ORDER BY oi.id ASC"
            );
            $itemStmt->execute($orderIds);
            while ($item = $itemStmt->fetch(PDO::FETCH_ASSOC)) {
                $itemsByOrder[$item['order_id']][] = $item;
            }
        }
        foreach ($orders as &$order) {
            $order['items'] = $itemsByOrder[$order['id']] ?? [];
        }
        unset($order);

        return [
            'summary'     => $summary,
            'by_category' => $byCategory,
            'items_sold'  => $itemsSold,
            'orders'      => $orders,
        ];
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function hydrateOrder(array $row): array
    {
        if (!empty($row['items_json'])) {
            $row['items'] = json_decode('[' . $row['items_json'] . ']', true) ?? [];
        } else {
            $row['items'] = [];
        }
        unset($row['items_json']);

        if (!empty($row['id'])) {
            $pStmt = $this->db->prepare(
                "SELECT id, midtrans_order_id, attempt, payment_type, payment_channel, va_number,
                        qris_info, gross_amount, status, transaction_id, fraud_status,
                        paid_at, expires_at, created_at
                 FROM payments
                 WHERE order_id = ?
                 ORDER BY id DESC
                 LIMIT 1"
            );
            $pStmt->execute([(int)$row['id']]);
            $row['latest_payment'] = $pStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        return $row;
    }
}
