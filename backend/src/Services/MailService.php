<?php

declare(strict_types=1);

namespace Pepso\Services;

use Pepso\Core\Config;
use Pepso\Core\Logger;
use RuntimeException;

class MailService
{
    public function isConfigured(): bool
    {
        if (trim((string)Config::get('BREVO_API_KEY', '')) !== '' ||
            trim((string)Config::get('RESEND_API_KEY', '')) !== '') {
            return true;
        }

        return trim((string)Config::get('SMTP_HOST', '')) !== ''
            && trim((string)Config::get('SMTP_USER', '')) !== ''
            && trim((string)Config::get('SMTP_PASS', '')) !== '';
    }

    public function sendOtpEmail(string $toEmail, string $toName, string $otpCode): void
    {
        $subject = 'Kode OTP Pendaftaran Akun - PEPSO PARTS';
        $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
        $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="id">
<body style="font-family: Arial, sans-serif; background:#f5f5f5; padding:24px; color:#111;">
  <div style="max-width:480px; margin:0 auto; background:#fff; border:1px solid #e5e5e5; padding:24px;">
    <h2 style="margin:0 0 12px; color:#111;">PEPSO PARTS</h2>
    <p style="font-size:14px; line-height:1.5;">Halo <strong>{$safeName}</strong>,</p>
    <p style="font-size:14px; line-height:1.5;">Gunakan kode OTP berikut untuk memverifikasi pendaftaran akun pelanggan Anda:</p>
    <div style="margin:20px 0; padding:16px; background:#f8fafc; border:1px dashed #cbd5e1; text-align:center;">
      <span style="font-size:28px; font-weight:bold; letter-spacing:6px; font-family:monospace; color:#111;">{$otpCode}</span>
    </div>
    <p style="font-size:12px; color:#555;">Kode ini berlaku selama <strong>10 menit</strong>. Jangan bagikan kode ini kepada siapa pun.</p>
  </div>
</body>
</html>
HTML;

        $this->dispatchEmail($toEmail, $toName, $subject, $htmlBody, $otpCode);
    }

    public function sendResetPasswordOtpEmail(string $toEmail, string $toName, string $otpCode): void
    {
        $subject = 'Kode OTP Reset Kata Sandi - PEPSO PARTS';
        $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
        $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="id">
<body style="font-family: Arial, sans-serif; background:#f5f5f5; padding:24px; color:#111;">
  <div style="max-width:480px; margin:0 auto; background:#fff; border:1px solid #e5e5e5; padding:24px;">
    <h2 style="margin:0 0 12px; color:#111;">PEPSO PARTS</h2>
    <p style="font-size:14px; line-height:1.5;">Halo <strong>{$safeName}</strong>,</p>
    <p style="font-size:14px; line-height:1.5;">Kami menerima permintaan untuk mengatur ulang kata sandi akun Anda. Gunakan kode OTP berikut:</p>
    <div style="margin:20px 0; padding:16px; background:#f8fafc; border:1px dashed #cbd5e1; text-align:center;">
      <span style="font-size:28px; font-weight:bold; letter-spacing:6px; font-family:monospace; color:#111;">{$otpCode}</span>
    </div>
    <p style="font-size:12px; color:#555;">Kode ini berlaku selama <strong>10 menit</strong>. Jika Anda tidak merasa meminta reset kata sandi, abaikan email ini dan jangan bagikan kode ini kepada siapa pun.</p>
  </div>
</body>
</html>
HTML;

        $this->dispatchEmail($toEmail, $toName, $subject, $htmlBody, $otpCode);
    }

    private function dispatchEmail(string $toEmail, string $toName, string $subject, string $htmlBody, string $otpCode = ''): void
    {
        if (!$this->isConfigured()) {
            Logger::info('OTP email (mode lokal tanpa SMTP)', ['email' => $toEmail, 'subject' => $subject, 'otp' => $otpCode]);
            return;
        }

        $brevoKey = trim((string)Config::get('BREVO_API_KEY', ''));
        if ($brevoKey !== '') {
            $this->sendViaBrevo($brevoKey, $toEmail, $toName, $subject, $htmlBody);
            return;
        }

        $resendKey = trim((string)Config::get('RESEND_API_KEY', ''));
        if ($resendKey !== '') {
            $this->sendViaResend($resendKey, $toEmail, $toName, $subject, $htmlBody);
            return;
        }

        $this->sendViaSmtp($toEmail, $toName, $subject, $htmlBody);
    }

    private function sendViaBrevo(string $apiKey, string $toEmail, string $toName, string $subject, string $htmlBody): void
    {
        $fromEmail = trim((string)Config::get('SMTP_FROM_EMAIL', Config::get('SMTP_USER', '')));
        $fromName  = trim((string)Config::get('SMTP_FROM_NAME', 'PEPSO PARTS'));
        if ($fromEmail === '') {
            throw new RuntimeException('SMTP_FROM_EMAIL wajib diisi untuk mengirim email via Brevo.');
        }

        $payload = [
            'sender' => ['name' => $fromName, 'email' => $fromEmail],
            'to' => [['email' => $toEmail, 'name' => $toName]],
            'subject' => $subject,
            'htmlContent' => $htmlBody,
        ];

        $this->postJson(
            'https://api.brevo.com/v3/smtp/email',
            ['api-key: ' . $apiKey, 'accept: application/json', 'content-type: application/json'],
            $payload,
            'Brevo'
        );
    }

    private function sendViaResend(string $apiKey, string $toEmail, string $toName, string $subject, string $htmlBody): void
    {
        $fromEmail = trim((string)Config::get('SMTP_FROM_EMAIL', 'onboarding@resend.dev'));
        $fromName  = trim((string)Config::get('SMTP_FROM_NAME', 'PEPSO PARTS'));

        $payload = [
            'from' => "{$fromName} <{$fromEmail}>",
            'to' => [$toEmail],
            'subject' => $subject,
            'html' => $htmlBody,
        ];

        $this->postJson(
            'https://api.resend.com/emails',
            ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'],
            $payload,
            'Resend'
        );
    }

    private function postJson(string $url, array $headers, array $payload, string $provider): void
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException("Gagal menginisialisasi koneksi ke {$provider}.");
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            Logger::error("{$provider} cURL error", ['error' => $err]);
            throw new RuntimeException("Gagal terhubung ke layanan email {$provider}: {$err}");
        }

        if ($httpCode >= 400) {
            Logger::error("{$provider} API error", ['http_code' => $httpCode, 'response' => $raw]);
            throw new RuntimeException("Layanan email {$provider} menolak pengiriman OTP (HTTP {$httpCode}).");
        }
    }

    private function sendViaSmtp(string $toEmail, string $toName, string $subject, string $htmlBody): void
    {
        $host      = trim((string)Config::get('SMTP_HOST', ''));
        $port      = max(1, Config::getInt('SMTP_PORT', 587));
        $user      = trim((string)Config::get('SMTP_USER', ''));
        $pass      = trim((string)Config::get('SMTP_PASS', ''));
        $fromEmail = trim((string)Config::get('SMTP_FROM_EMAIL', $user));
        $fromName  = trim((string)Config::get('SMTP_FROM_NAME', 'PEPSO PARTS'));

        $transport = ($port === 465) ? "ssl://{$host}:{$port}" : "tcp://{$host}:{$port}";
        $socket = @stream_socket_client($transport, $errno, $errstr, 15);
        if ($socket === false) {
            throw new RuntimeException("Gagal terhubung ke server SMTP ({$errstr}).");
        }

        stream_set_timeout($socket, 15);

        try {
            $this->expectCode($socket, 220);
            $this->sendCmd($socket, 'EHLO ' . ($_SERVER['SERVER_NAME'] ?? 'localhost'), 250);

            if ($port !== 465) {
                $this->sendCmd($socket, 'STARTTLS', 220);
                if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('Gagal mengaktifkan enkripsi TLS pada koneksi SMTP.');
                }
                $this->sendCmd($socket, 'EHLO ' . ($_SERVER['SERVER_NAME'] ?? 'localhost'), 250);
            }

            $this->sendCmd($socket, 'AUTH LOGIN', 334);
            $this->sendCmd($socket, base64_encode($user), 334);
            $this->sendCmd($socket, base64_encode($pass), 235);

            $this->sendCmd($socket, "MAIL FROM:<{$fromEmail}>", 250);
            $this->sendCmd($socket, "RCPT TO:<{$toEmail}>", 250);
            $this->sendCmd($socket, 'DATA', 354);

            $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
            $headers = [
                "From: {$fromName} <{$fromEmail}>",
                "To: {$toName} <{$toEmail}>",
                "Subject: {$encodedSubject}",
                'MIME-Version: 1.0',
                'Content-Type: text/html; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
            ];

            $message = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($htmlBody)) . "\r\n.";
            $this->sendCmd($socket, $message, 250);
            $this->sendCmd($socket, 'QUIT', 221);
        } finally {
            fclose($socket);
        }
    }

    private function sendCmd($socket, string $cmd, int $expectedCode): void
    {
        fwrite($socket, $cmd . "\r\n");
        $this->expectCode($socket, $expectedCode);
    }

    private function expectCode($socket, int $expectedCode): void
    {
        $response = '';
        while (($line = fgets($socket, 515)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        $code = (int)substr($response, 0, 3);
        if ($code !== $expectedCode) {
            Logger::error('SMTP error response', ['expected' => $expectedCode, 'got' => trim($response)]);
            if ($code === 535) {
                throw new RuntimeException(
                    'Login SMTP ditolak oleh server email (535). Untuk Gmail, pastikan SMTP_PASS diisi App Password 16 huruf (bukan kata sandi login biasa).'
                );
            }
            throw new RuntimeException('Server email menolak permintaan pengiriman OTP (kode ' . $code . ').');
        }
    }
}
