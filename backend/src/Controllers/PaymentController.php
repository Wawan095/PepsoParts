<?php

declare(strict_types=1);

namespace Pepso\Controllers;

use Pepso\Core\Logger;
use Pepso\Core\Request;
use Pepso\Core\Response;
use Pepso\Core\Session;
use Pepso\Repositories\PaymentRepository;
use Pepso\Services\MidtransService;
use RuntimeException;
use Throwable;

class PaymentController
{
    private MidtransService $midtrans;
    private PaymentRepository $payments;

    public function __construct()
    {
        $this->midtrans = new MidtransService();
        $this->payments = new PaymentRepository();
    }

    // ─── GET /api/payments/config ─────────────────────────────────────────────

    public function config(Request $req, Response $res): void
    {
        $res->json([
            'success' => true,
            'data'    => $this->midtrans->getPublicConfig(),
        ]);
    }

    // ─── POST /api/orders/{code}/pay ──────────────────────────────────────────

    public function pay(Request $req, Response $res, array $params): void
    {
        $code = trim((string)($params['code'] ?? ''));
        $customerId = (int)Session::get('customer_id', 0);

        if ($code === '') {
            $res->json(['success' => false, 'message' => 'Kode pesanan wajib diisi.'], 400);
            return;
        }

        try {
            $result = $this->payments->initiatePayment($code, $customerId, $this->midtrans);
            $res->json([
                'success' => true,
                'data'    => $result,
            ]);
        } catch (RuntimeException $e) {
            $httpCode = (int)$e->getCode();
            if ($httpCode < 400 || $httpCode >= 600) {
                $httpCode = 422;
            }
            $res->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $httpCode);
        }
    }

    // ─── POST /api/orders/{code}/cancel ───────────────────────────────────────

    public function cancel(Request $req, Response $res, array $params): void
    {
        $code = trim((string)($params['code'] ?? ''));
        $customerId = (int)Session::get('customer_id', 0);

        if ($code === '') {
            $res->json(['success' => false, 'message' => 'Kode pesanan wajib diisi.'], 400);
            return;
        }

        try {
            $result = $this->payments->cancelOrderByCustomer($code, $customerId, $this->midtrans);
            $res->json([
                'success' => true,
                'message' => 'Pesanan dan pembayaran berhasil dibatalkan.',
                'data'    => $result,
            ]);
        } catch (RuntimeException $e) {
            $httpCode = (int)$e->getCode();
            if ($httpCode < 400 || $httpCode >= 600) {
                $httpCode = 422;
            }
            $res->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $httpCode);
        }
    }

    // ─── GET /api/orders/{code}/payment ───────────────────────────────────────

    public function status(Request $req, Response $res, array $params): void
    {
        $code = trim((string)($params['code'] ?? ''));
        $publicToken = $req->getQuery('token');
        $sync = $req->getQuery('sync') === '1';

        Session::start();
        $customerId = (int)Session::get('customer_id', 0);

        if ($code === '') {
            $res->json(['success' => false, 'message' => 'Kode pesanan tidak valid.'], 400);
            return;
        }

        try {
            $data = $this->payments->getPaymentStatus(
                $code,
                $publicToken !== null ? (string)$publicToken : null,
                $customerId > 0 ? $customerId : null,
                $sync,
                $this->midtrans
            );

            if ($data === null) {
                $res->json(['success' => false, 'message' => 'Pesanan tidak ditemukan atau token tidak valid.'], 404);
                return;
            }

            $res->json([
                'success' => true,
                'data'    => $data,
            ]);
        } catch (RuntimeException $e) {
            $res->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    // ─── POST /api/payments/midtrans/notification ─────────────────────────────

    public function notification(Request $req, Response $res): void
    {
        $payload = $req->getBody();

        $midtransOrderId = (string)($payload['order_id'] ?? '');
        $statusCode      = (string)($payload['status_code'] ?? '');
        $grossAmount     = (string)($payload['gross_amount'] ?? '');
        $signatureKey    = (string)($payload['signature_key'] ?? '');

        if ($midtransOrderId === '' || $statusCode === '' || $grossAmount === '' || $signatureKey === '') {
            $res->json(['success' => false, 'message' => 'Payload notifikasi tidak lengkap.'], 403);
            return;
        }

        if (!$this->midtrans->verifySignature($midtransOrderId, $statusCode, $grossAmount, $signatureKey)) {
            Logger::warning('Midtrans webhook invalid signature', ['midtrans_order_id' => $midtransOrderId]);
            $res->json(['success' => false, 'message' => 'Signature tidak valid.'], 403);
            return;
        }

        try {
            // Verifikasi ulang lewat Get Status API sebagai sumber kebenaran
            $verifiedData = $this->midtrans->getTransactionStatus($midtransOrderId);
            $result = $this->payments->applyMidtransStatus($midtransOrderId, $verifiedData, $payload);

            $res->json([
                'success'   => true,
                'duplicate' => $result['duplicate'] ?? false,
                'status'    => $result['status'] ?? null,
            ], 200);
        } catch (RuntimeException $e) {
            $code = (int)$e->getCode();
            // 404 (tidak ditemukan) atau 422 (gross_amount tidak cocok): balas 200 agar tidak retry tanpa akhir
            if (in_array($code, [404, 422], true)) {
                Logger::warning('Midtrans webhook ignored', [
                    'midtrans_order_id' => $midtransOrderId,
                    'reason' => $e->getMessage(),
                ]);
                $res->json(['success' => true, 'ignored' => true, 'message' => $e->getMessage()], 200);
                return;
            }

            // Kegagalan sementara (mis. timeout ke Midtrans API) -> 500 agar Midtrans mengulang
            Logger::error('Midtrans webhook transient error', [
                'midtrans_order_id' => $midtransOrderId,
                'error' => $e->getMessage(),
            ]);
            $res->json(['success' => false, 'message' => 'Terjadi kegagalan sementara.'], 500);
        } catch (Throwable $e) {
            Logger::error('Midtrans webhook unexpected error', [
                'midtrans_order_id' => $midtransOrderId,
                'error' => $e->getMessage(),
            ]);
            $res->json(['success' => false, 'message' => 'Kesalahan internal server.'], 500);
        }
    }
}
