<?php

declare(strict_types=1);

namespace Pepso\Services;

use Pepso\Core\Config;
use Pepso\Core\Logger;
use RuntimeException;

class MidtransService
{
    public function isProduction(): bool
    {
        return Config::getBool('MIDTRANS_IS_PRODUCTION', false);
    }

    public function getServerKey(): string
    {
        return trim((string)Config::get('MIDTRANS_SERVER_KEY', ''));
    }

    public function getClientKey(): string
    {
        return trim((string)Config::get('MIDTRANS_CLIENT_KEY', ''));
    }

    public function isEnabled(): bool
    {
        if (!Config::getBool('PAYMENT_ENABLED', false)) {
            return false;
        }
        return $this->getServerKey() !== '' && $this->getClientKey() !== '';
    }

    public function getSnapJsUrl(): string
    {
        return $this->isProduction()
            ? 'https://app.midtrans.com/snap/snap.js'
            : 'https://app.sandbox.midtrans.com/snap/snap.js';
    }

    public function getSnapApiBaseUrl(): string
    {
        return $this->isProduction()
            ? 'https://app.midtrans.com/snap/v1'
            : 'https://app.sandbox.midtrans.com/snap/v1';
    }

    public function getCoreApiBaseUrl(): string
    {
        return $this->isProduction()
            ? 'https://api.midtrans.com/v2'
            : 'https://api.sandbox.midtrans.com/v2';
    }

    public function getExpiryHours(): int
    {
        return max(1, Config::getInt('MIDTRANS_PAYMENT_EXPIRY_HOURS', 24));
    }

    public function getEnabledPayments(): array
    {
        $raw = trim((string)Config::get('MIDTRANS_ENABLED_PAYMENTS', ''));
        if ($raw === '') {
            return [];
        }
        $parts = array_map('trim', explode(',', $raw));
        return array_values(array_filter($parts, static fn(string $v): bool => $v !== ''));
    }

    public function getPublicConfig(): array
    {
        $enabled = $this->isEnabled();
        return [
            'payment_enabled' => $enabled,
            'is_production'   => $this->isProduction(),
            'client_key'      => $enabled ? $this->getClientKey() : '',
            'snap_js_url'     => $enabled ? $this->getSnapJsUrl() : '',
        ];
    }

    public function createSnapTransaction(array $payload): array
    {
        $this->assertConfigured();
        $url = $this->getSnapApiBaseUrl() . '/transactions';
        return $this->request('POST', $url, $payload);
    }

    public function getTransactionStatus(string $midtransOrderId): array
    {
        $this->assertConfigured();
        $url = $this->getCoreApiBaseUrl() . '/' . rawurlencode($midtransOrderId) . '/status';
        return $this->request('GET', $url);
    }

    public function cancelTransaction(string $midtransOrderId): array
    {
        $this->assertConfigured();
        $url = $this->getCoreApiBaseUrl() . '/' . rawurlencode($midtransOrderId) . '/cancel';
        return $this->request('POST', $url);
    }

    public function verifySignature(string $orderId, string $statusCode, string $grossAmount, string $signatureKey): bool
    {
        $serverKey = $this->getServerKey();
        if ($serverKey === '' || $signatureKey === '') {
            return false;
        }
        $expected = hash('sha512', $orderId . $statusCode . $grossAmount . $serverKey);
        return hash_equals($expected, $signatureKey);
    }

    public function extractPaymentDetails(array $data): array
    {
        $paymentType    = isset($data['payment_type']) ? (string)$data['payment_type'] : null;
        $paymentChannel = null;
        $vaNumber       = null;
        $qrisInfo       = null;

        if (!empty($data['va_numbers']) && is_array($data['va_numbers']) && isset($data['va_numbers'][0])) {
            $first = $data['va_numbers'][0];
            $paymentChannel = isset($first['bank']) ? strtoupper((string)$first['bank']) : null;
            $vaNumber       = isset($first['va_number']) ? (string)$first['va_number'] : null;
        } elseif (!empty($data['permata_va_number'])) {
            $paymentChannel = 'PERMATA';
            $vaNumber       = (string)$data['permata_va_number'];
        } elseif (!empty($data['bill_key']) && !empty($data['biller_code'])) {
            $paymentChannel = 'MANDIRI';
            $vaNumber       = (string)$data['biller_code'] . ' / ' . (string)$data['bill_key'];
        } elseif (!empty($data['payment_code'])) {
            $paymentChannel = isset($data['store']) ? strtoupper((string)$data['store']) : strtoupper((string)$paymentType);
            $vaNumber       = (string)$data['payment_code'];
        } elseif ($paymentType !== null) {
            $paymentChannel = strtoupper($paymentType);
        }

        if (!empty($data['qr_string'])) {
            $qrisInfo = (string)$data['qr_string'];
        } elseif (!empty($data['actions']) && is_array($data['actions'])) {
            foreach ($data['actions'] as $action) {
                if (($action['name'] ?? '') === 'generate-qr-code' && !empty($action['url'])) {
                    $qrisInfo = (string)$action['url'];
                    break;
                }
            }
        }

        return [
            'payment_type'    => $paymentType,
            'payment_channel' => $paymentChannel,
            'va_number'       => $vaNumber,
            'qris_info'       => $qrisInfo,
            'transaction_id'  => isset($data['transaction_id']) ? (string)$data['transaction_id'] : null,
            'fraud_status'    => isset($data['fraud_status']) ? (string)$data['fraud_status'] : null,
        ];
    }

    private function assertConfigured(): void
    {
        if (!$this->isEnabled()) {
            throw new RuntimeException('Pembayaran Midtrans belum diaktifkan atau kunci belum dikonfigurasi.');
        }
    }

    private function request(string $method, string $url, ?array $body = null): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Gagal menginisialisasi koneksi cURL ke Midtrans.');
        }

        $auth = base64_encode($this->getServerKey() . ':');
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'Authorization: Basic ' . $auth,
        ];

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
        ];

        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        curl_setopt_array($ch, $opts);
        $rawResponse = curl_exec($ch);
        $curlErrno   = curl_errno($ch);
        $curlError   = curl_error($ch);
        $httpCode    = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($curlErrno !== 0 || $rawResponse === false) {
            Logger::error('Midtrans cURL error', ['url' => $url, 'errno' => $curlErrno, 'error' => $curlError]);
            throw new RuntimeException('Gagal menghubungi gateway pembayaran Midtrans: ' . $curlError);
        }

        $decoded = json_decode($rawResponse, true);
        if (!is_array($decoded)) {
            Logger::error('Midtrans invalid JSON response', ['url' => $url, 'http_code' => $httpCode]);
            throw new RuntimeException("Respons tidak valid dari Midtrans (HTTP {$httpCode}).");
        }

        if ($httpCode >= 400) {
            $messages = $decoded['error_messages'] ?? ($decoded['status_message'] ?? "HTTP {$httpCode}");
            $errMsg = is_array($messages) ? implode('; ', $messages) : (string)$messages;
            Logger::error('Midtrans API error', ['url' => $url, 'http_code' => $httpCode, 'message' => $errMsg]);
            throw new RuntimeException('Midtrans menolak permintaan: ' . $errMsg, $httpCode);
        }

        return $decoded;
    }
}
