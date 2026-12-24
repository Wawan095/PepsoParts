<?php

declare(strict_types=1);

namespace Pepso\Controllers;

use Pepso\Core\Config;
use Pepso\Core\Database;
use Pepso\Core\RateLimiter;
use Pepso\Core\Request;
use Pepso\Core\Response;
use Pepso\Core\Session;
use Pepso\Repositories\OrderRepository;
use Pepso\Services\MailService;
use PDOException;

class CustomerAuthController
{
    public function requestRegisterOtp(Request $request): void
    {
        if (!RateLimiter::check('customer_otp_req_' . $request->getIpHash(), 10, 300)) {
            Response::error('Terlalu banyak permintaan kode OTP. Silakan coba beberapa menit lagi.', 'RATE_LIMITED', 429);
        }

        $body = $request->getBody();
        $name = trim((string)($body['name'] ?? ''));
        $email = strtolower(trim((string)($body['email'] ?? '')));
        $whatsapp = $this->normalizeWhatsApp((string)($body['whatsapp'] ?? ''));
        $password = (string)($body['password'] ?? '');
        $errors = [];

        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = 'Nama wajib diisi (maksimal 100 karakter).';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            $errors['email'] = 'Format email tidak valid.';
        }
        if ($whatsapp === false) {
            $errors['whatsapp'] = 'Nomor WhatsApp tidak valid.';
        }
        if (strlen($password) < 8) {
            $errors['password'] = 'Kata sandi minimal 8 karakter.';
        }

        if ($errors) {
            Response::error('Periksa kembali data pendaftaran.', 'VALIDATION_ERROR', 422, $errors);
        }

        $db = Database::getConnection();

        // Pastikan email belum terdaftar
        $existsStmt = $db->prepare('SELECT id FROM customers WHERE email = :email LIMIT 1');
        $existsStmt->execute(['email' => $email]);
        if ($existsStmt->fetch()) {
            Response::error('Email tersebut sudah terdaftar. Silakan masuk.', 'EMAIL_ALREADY_REGISTERED', 409, [
                'email' => 'Email sudah digunakan.',
            ]);
        }

        // Cooldown 60 detik per email
        $lastStmt = $db->prepare(
            "SELECT created_at FROM customer_otps
             WHERE email = :email AND purpose = 'register'
             ORDER BY id DESC LIMIT 1"
        );
        $lastStmt->execute(['email' => $email]);
        $lastOtp = $lastStmt->fetch();
        if ($lastOtp) {
            $elapsed = time() - strtotime((string)$lastOtp['created_at']);
            if ($elapsed >= 0 && $elapsed < 60) {
                $wait = 60 - $elapsed;
                Response::error("Tunggu {$wait} detik sebelum meminta kode OTP baru.", 'OTP_COOLDOWN', 429);
            }
        }

        $otpCode = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpHash = password_hash($otpCode, PASSWORD_BCRYPT, ['cost' => 10]);

        // Nonaktifkan OTP lama yang belum terverifikasi
        $db->prepare(
            "UPDATE customer_otps
             SET expires_at = NOW()
             WHERE email = :email AND purpose = 'register' AND verified_at IS NULL AND expires_at > NOW()"
        )->execute(['email' => $email]);

        $insStmt = $db->prepare(
            "INSERT INTO customer_otps (email, purpose, otp_hash, expires_at)
             VALUES (:email, 'register', :otp_hash, DATE_ADD(NOW(), INTERVAL 10 MINUTE))"
        );
        $insStmt->execute([
            'email' => $email,
            'otp_hash' => $otpHash,
        ]);
        $otpRowId = (int)$db->lastInsertId();

        $mail = new MailService();
        $smtpConfigured = $mail->isConfigured();

        if (!$smtpConfigured && Config::get('APP_ENV', 'local') !== 'local') {
            $db->prepare('DELETE FROM customer_otps WHERE id = :id')->execute(['id' => $otpRowId]);
            Response::error('Layanan email OTP belum dikonfigurasi oleh admin.', 'SMTP_NOT_CONFIGURED', 500);
        }

        try {
            $mail->sendOtpEmail($email, $name, $otpCode);
        } catch (\Throwable $e) {
            // Hapus record OTP yang gagal terkirim agar pengguna tidak terkena cooldown 60 detik
            $db->prepare('DELETE FROM customer_otps WHERE id = :id')->execute(['id' => $otpRowId]);
            Response::error($e->getMessage(), 'OTP_SEND_FAILED', 500);
        }

        $payload = [
            'message' => $smtpConfigured
                ? "Kode OTP telah dikirim ke email {$email}."
                : "Mode lokal: Kode OTP dibuat untuk {$email}.",
            'smtp_configured' => $smtpConfigured,
            'expires_in_seconds' => 600,
            'cooldown_seconds' => 60,
        ];

        if (!$smtpConfigured && Config::get('APP_ENV', 'local') === 'local') {
            $payload['dev_otp'] = $otpCode;
        }

        Response::json($payload);
    }

    public function register(Request $request): void
    {
        if (!RateLimiter::check('customer_register_' . $request->getIpHash(), 10, 3600)) {
            Response::error('Terlalu banyak pendaftaran dari jaringan ini. Silakan coba lagi nanti.', 'RATE_LIMITED', 429);
        }

        $body = $request->getBody();
        $name = trim((string)($body['name'] ?? ''));
        $email = strtolower(trim((string)($body['email'] ?? '')));
        $whatsapp = $this->normalizeWhatsApp((string)($body['whatsapp'] ?? ''));
        $password = (string)($body['password'] ?? '');
        $otpCode = trim((string)($body['otp_code'] ?? ''));
        $errors = [];

        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = 'Nama wajib diisi (maksimal 100 karakter).';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            $errors['email'] = 'Format email tidak valid.';
        }
        if ($whatsapp === false) {
            $errors['whatsapp'] = 'Nomor WhatsApp tidak valid.';
        }
        if (strlen($password) < 8) {
            $errors['password'] = 'Kata sandi minimal 8 karakter.';
        }
        if (!preg_match('/^\d{6}$/', $otpCode)) {
            $errors['otp_code'] = 'Kode OTP harus terdiri dari 6 digit angka.';
        }

        if ($errors) {
            Response::error('Periksa kembali data pendaftaran dan kode OTP.', 'VALIDATION_ERROR', 422, $errors);
        }

        $db = Database::getConnection();

        $otpStmt = $db->prepare(
            "SELECT id, otp_hash, attempts, max_attempts, expires_at
             FROM customer_otps
             WHERE email = :email AND purpose = 'register' AND verified_at IS NULL
             ORDER BY id DESC LIMIT 1"
        );
        $otpStmt->execute(['email' => $email]);
        $otpRow = $otpStmt->fetch();

        if (!$otpRow) {
            Response::error('Kode OTP belum diminta. Silakan klik Kirim Kode OTP terlebih dahulu.', 'OTP_REQUIRED', 422, [
                'otp_code' => 'Kode OTP belum diminta.',
            ]);
        }

        if (strtotime((string)$otpRow['expires_at']) <= time()) {
            Response::error('Kode OTP sudah kedaluwarsa. Silakan kirim ulang kode OTP baru.', 'OTP_EXPIRED', 422, [
                'otp_code' => 'Kode OTP sudah kedaluwarsa.',
            ]);
        }

        $attempts = (int)$otpRow['attempts'];
        $maxAttempts = (int)$otpRow['max_attempts'];
        if ($attempts >= $maxAttempts) {
            Response::error('Terlalu banyak percobaan OTP salah. Silakan kirim ulang kode OTP baru.', 'OTP_MAX_ATTEMPTS', 429, [
                'otp_code' => 'Batas percobaan OTP habis.',
            ]);
        }

        if (!password_verify($otpCode, (string)$otpRow['otp_hash'])) {
            $db->prepare('UPDATE customer_otps SET attempts = attempts + 1 WHERE id = :id')
                ->execute(['id' => (int)$otpRow['id']]);
            $remaining = max(0, $maxAttempts - ($attempts + 1));
            Response::error("Kode OTP salah. Sisa percobaan: {$remaining}.", 'OTP_INVALID', 422, [
                'otp_code' => "Kode OTP tidak cocok (sisa percobaan: {$remaining}).",
            ]);
        }

        $db->beginTransaction();
        try {
            $db->prepare('UPDATE customer_otps SET verified_at = NOW() WHERE id = :id')
                ->execute(['id' => (int)$otpRow['id']]);

            $stmt = $db->prepare(
                'INSERT INTO customers (name, email, whatsapp, password_hash) VALUES (:name, :email, :whatsapp, :password_hash)'
            );
            $stmt->execute([
                'name' => $name,
                'email' => $email,
                'whatsapp' => $whatsapp,
                'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]),
            ]);

            $customerId = (int)$db->lastInsertId();
            $db->commit();
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($e->getCode() === '23000') {
                Response::error('Email tersebut sudah terdaftar. Silakan masuk.', 'EMAIL_ALREADY_REGISTERED', 409, [
                    'email' => 'Email sudah digunakan.',
                ]);
            }
            throw $e;
        }

        $customer = [
            'id' => $customerId,
            'name' => $name,
            'email' => $email,
            'whatsapp' => $whatsapp,
        ];

        $this->startCustomerSession($customer);
        Response::json([
            'customer' => $customer,
            'csrf_token' => Session::getCsrfToken(),
        ], 201);
    }

    public function login(Request $request): void
    {
        $ipKey = 'customer_login_' . $request->getIpHash();
        if (!RateLimiter::check($ipKey, 5, 300)) {
            Response::error('Terlalu banyak percobaan masuk. Silakan tunggu 5 menit.', 'RATE_LIMITED', 429);
        }

        $email = strtolower(trim((string)$request->get('email', '')));
        $password = (string)$request->get('password', '');
        if ($email === '' || $password === '') {
            Response::error('Email dan kata sandi wajib diisi.', 'VALIDATION_ERROR', 422, [
                'email' => $email === '' ? 'Email wajib diisi.' : null,
                'password' => $password === '' ? 'Kata sandi wajib diisi.' : null,
            ]);
        }

        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT id, name, email, whatsapp, password_hash, deleted_at FROM customers WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $email]);
        $record = $stmt->fetch();

        if (!$record || !password_verify($password, $record['password_hash'])) {
            usleep(200000);
            Response::error('Email atau kata sandi tidak cocok.', 'INVALID_CREDENTIALS', 401);
        }

        if (!empty($record['deleted_at'])) {
            Response::error('Akun pelanggan ini telah dinonaktifkan atau dihapus.', 'ACCOUNT_DELETED', 403);
        }

        $db->prepare('UPDATE customers SET last_login_at = NOW() WHERE id = :id')
            ->execute(['id' => $record['id']]);

        $customer = [
            'id' => (int)$record['id'],
            'name' => $record['name'],
            'email' => $record['email'],
            'whatsapp' => $record['whatsapp'],
        ];
        $this->startCustomerSession($customer);

        Response::json([
            'customer' => $customer,
            'csrf_token' => Session::getCsrfToken(),
        ]);
    }

    public function me(Request $request): void
    {
        Session::start();
        $customerId = (int)Session::get('customer_id', 0);
        if (!$customerId) {
            Response::error('Belum masuk ke akun pelanggan.', 'UNAUTHORIZED', 401);
        }

        $stmt = Database::getConnection()->prepare(
            'SELECT id, name, email, whatsapp, created_at FROM customers WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $customerId]);
        $customer = $stmt->fetch();

        if (!$customer) {
            Session::remove('customer_id');
            Session::remove('customer_name');
            Session::remove('customer_email');
            Response::error('Akun pelanggan tidak ditemukan.', 'UNAUTHORIZED', 401);
        }

        $customer['id'] = (int)$customer['id'];
        Response::json([
            'customer' => $customer,
            'csrf_token' => Session::getCsrfToken(),
        ]);
    }

    public function logout(Request $request): void
    {
        Session::remove('customer_id');
        Session::remove('customer_name');
        Session::remove('customer_email');
        Response::json(['message' => 'Berhasil keluar dari akun pelanggan.']);
    }

    public function orders(Request $request): void
    {
        $stmt = Database::getConnection()->prepare(
            "SELECT o.code, o.public_token, o.status, o.payment_status, o.paid_at, o.courier, o.tracking_number, o.total_amount, o.created_at,
                    (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS items_count
             FROM orders o
             WHERE o.customer_id = :customer_id
             ORDER BY o.created_at DESC"
        );
        $stmt->execute(['customer_id' => (int)Session::get('customer_id')]);
        Response::json($stmt->fetchAll());
    }

    public function confirmOrderReceived(Request $request, array $params): void
    {
        $customerId = (int)Session::get('customer_id', 0);
        $code = trim((string)($params['code'] ?? ''));

        try {
            $orders = new OrderRepository();
            $updated = $orders->confirmOrderReceived($customerId, $code);
            if (!$updated) {
                Response::error('Pesanan tidak ditemukan di akun Anda.', 'ORDER_NOT_FOUND', 404);
            }

            Response::json(['message' => 'Pesanan ditandai selesai. Toko akan menerima pemberitahuan.']);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 'INVALID_ORDER_STATUS', 422);
        }
    }

    public function deleteAccount(Request $request): void
    {
        Session::start();
        $customerId = (int)Session::get('customer_id', 0);
        if (!$customerId) {
            Response::error('Silakan masuk ke akun pelanggan untuk melanjutkan.', 'UNAUTHORIZED', 401);
        }

        $body = $request->getBody();
        $password = (string)($body['password'] ?? '');
        $confirmation = trim((string)($body['confirmation'] ?? ''));

        if ($password === '') {
            Response::error('Konfirmasi kata sandi saat ini wajib diisi.', 'VALIDATION_ERROR', 422, [
                'password' => 'Kata sandi saat ini wajib diisi.',
            ]);
        }

        if ($confirmation !== 'HAPUS AKUN') {
            Response::error('Silakan ketik "HAPUS AKUN" dengan huruf kapital untuk mengonfirmasi penghapusan akun.', 'VALIDATION_ERROR', 422, [
                'confirmation' => 'Teks konfirmasi harus persis "HAPUS AKUN".',
            ]);
        }

        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT id, name, email, password_hash, deleted_at FROM customers WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $customerId]);
        $customer = $stmt->fetch();

        if (!$customer) {
            Response::error('Akun pelanggan tidak ditemukan.', 'USER_NOT_FOUND', 404);
        }

        if (!empty($customer['deleted_at'])) {
            Response::error('Akun ini sudah dalam status terhapus.', 'ALREADY_DELETED', 400);
        }

        // Verifikasi kata sandi saat ini
        if (!password_verify($password, $customer['password_hash'])) {
            usleep(150000);
            Response::error('Kata sandi yang Anda masukkan salah. Penghapusan akun dibatalkan.', 'INVALID_PASSWORD', 400);
        }

        // Jalankan Soft Delete:
        // Memberi timestamp deleted_at. Riwayat pesanan tetap utuh di database sehingga laporan keuangan toko tidak rusak.
        $updateStmt = $db->prepare('UPDATE customers SET deleted_at = NOW(), updated_at = NOW() WHERE id = :id');
        $updateStmt->execute(['id' => $customerId]);

        // Hapus sesi secara menyeluruh
        Session::remove('customer_id');
        Session::remove('customer_name');
        Session::remove('customer_email');
        Session::destroy();

        Response::json([
            'message' => 'Akun Anda berhasil dihapus. Semua sesi telah diakhiri.',
        ]);
    }

    public function requestResetPasswordOtp(Request $request): void
    {
        if (!RateLimiter::check('customer_reset_otp_req_' . $request->getIpHash(), 10, 300)) {
            Response::error('Terlalu banyak permintaan reset kata sandi. Silakan coba beberapa menit lagi.', 'RATE_LIMITED', 429);
        }

        $body = $request->getBody();
        $email = strtolower(trim((string)($body['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            Response::error('Format email tidak valid.', 'VALIDATION_ERROR', 422, [
                'email' => 'Format email tidak valid.',
            ]);
        }

        $db = Database::getConnection();
        $custStmt = $db->prepare('SELECT id, name, email FROM customers WHERE email = :email AND deleted_at IS NULL LIMIT 1');
        $custStmt->execute(['email' => $email]);
        $customer = $custStmt->fetch();

        if (!$customer) {
            Response::error('Email tidak terdaftar atau akun sudah dihapus.', 'EMAIL_NOT_FOUND', 404, [
                'email' => 'Email tidak ditemukan.',
            ]);
        }

        // Cooldown 60 detik per email
        $lastStmt = $db->prepare(
            "SELECT created_at FROM customer_otps
             WHERE email = :email AND purpose = 'reset_password'
             ORDER BY id DESC LIMIT 1"
        );
        $lastStmt->execute(['email' => $email]);
        $lastOtp = $lastStmt->fetch();
        if ($lastOtp) {
            $elapsed = time() - strtotime((string)$lastOtp['created_at']);
            if ($elapsed >= 0 && $elapsed < 60) {
                $wait = 60 - $elapsed;
                Response::error("Tunggu {$wait} detik sebelum meminta kode OTP baru.", 'OTP_COOLDOWN', 429);
            }
        }

        $otpCode = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpHash = password_hash($otpCode, PASSWORD_BCRYPT, ['cost' => 10]);

        // Nonaktifkan OTP reset lama yang belum terverifikasi
        $db->prepare(
            "UPDATE customer_otps
             SET expires_at = NOW()
             WHERE email = :email AND purpose = 'reset_password' AND verified_at IS NULL AND expires_at > NOW()"
        )->execute(['email' => $email]);

        $insStmt = $db->prepare(
            "INSERT INTO customer_otps (email, purpose, otp_hash, expires_at)
             VALUES (:email, 'reset_password', :otp_hash, DATE_ADD(NOW(), INTERVAL 10 MINUTE))"
        );
        $insStmt->execute([
            'email' => $email,
            'otp_hash' => $otpHash,
        ]);
        $otpRowId = (int)$db->lastInsertId();

        $mail = new MailService();
        $smtpConfigured = $mail->isConfigured();

        if (!$smtpConfigured && Config::get('APP_ENV', 'local') !== 'local') {
            $db->prepare('DELETE FROM customer_otps WHERE id = :id')->execute(['id' => $otpRowId]);
            Response::error('Layanan email OTP belum dikonfigurasi oleh admin.', 'SMTP_NOT_CONFIGURED', 500);
        }

        try {
            $mail->sendResetPasswordOtpEmail($email, (string)$customer['name'], $otpCode);
        } catch (\Throwable $e) {
            $db->prepare('DELETE FROM customer_otps WHERE id = :id')->execute(['id' => $otpRowId]);
            Response::error($e->getMessage(), 'OTP_SEND_FAILED', 500);
        }

        $payload = [
            'message' => $smtpConfigured
                ? "Kode OTP reset kata sandi telah dikirim ke email {$email}."
                : "Mode lokal: Kode OTP reset kata sandi dibuat untuk {$email}.",
            'smtp_configured' => $smtpConfigured,
            'expires_in_seconds' => 600,
            'cooldown_seconds' => 60,
        ];

        if (!$smtpConfigured && Config::get('APP_ENV', 'local') === 'local') {
            $payload['dev_otp'] = $otpCode;
        }

        Response::json($payload);
    }

    public function resetPassword(Request $request): void
    {
        if (!RateLimiter::check('customer_reset_pwd_' . $request->getIpHash(), 10, 900)) {
            Response::error('Terlalu banyak percobaan reset kata sandi. Silakan coba lagi nanti.', 'RATE_LIMITED', 429);
        }

        $body = $request->getBody();
        $email = strtolower(trim((string)($body['email'] ?? '')));
        $otpCode = trim((string)($body['otp_code'] ?? ''));
        $newPassword = (string)($body['password'] ?? '');
        $errors = [];

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            $errors['email'] = 'Format email tidak valid.';
        }
        if (!preg_match('/^\d{6}$/', $otpCode)) {
            $errors['otp_code'] = 'Kode OTP harus terdiri dari 6 digit angka.';
        }
        if (strlen($newPassword) < 8) {
            $errors['password'] = 'Kata sandi baru minimal 8 karakter.';
        }

        if ($errors) {
            Response::error('Periksa kembali kode OTP dan kata sandi baru Anda.', 'VALIDATION_ERROR', 422, $errors);
        }

        $db = Database::getConnection();

        $custStmt = $db->prepare('SELECT id FROM customers WHERE email = :email AND deleted_at IS NULL LIMIT 1');
        $custStmt->execute(['email' => $email]);
        $customer = $custStmt->fetch();
        if (!$customer) {
            Response::error('Email tidak terdaftar atau akun sudah dihapus.', 'EMAIL_NOT_FOUND', 404, [
                'email' => 'Email tidak ditemukan.',
            ]);
        }

        $otpStmt = $db->prepare(
            "SELECT id, otp_hash, attempts, max_attempts, expires_at
             FROM customer_otps
             WHERE email = :email AND purpose = 'reset_password' AND verified_at IS NULL
             ORDER BY id DESC LIMIT 1"
        );
        $otpStmt->execute(['email' => $email]);
        $otpRow = $otpStmt->fetch();

        if (!$otpRow) {
            Response::error('Kode OTP belum diminta. Silakan minta kode OTP terlebih dahulu.', 'OTP_REQUIRED', 422, [
                'otp_code' => 'Kode OTP belum diminta.',
            ]);
        }

        if (strtotime((string)$otpRow['expires_at']) <= time()) {
            Response::error('Kode OTP sudah kedaluwarsa. Silakan kirim ulang kode OTP baru.', 'OTP_EXPIRED', 422, [
                'otp_code' => 'Kode OTP sudah kedaluwarsa.',
            ]);
        }

        $attempts = (int)$otpRow['attempts'];
        $maxAttempts = (int)$otpRow['max_attempts'];
        if ($attempts >= $maxAttempts) {
            Response::error('Terlalu banyak percobaan OTP salah. Silakan kirim ulang kode OTP baru.', 'OTP_MAX_ATTEMPTS', 429, [
                'otp_code' => 'Batas percobaan OTP habis.',
            ]);
        }

        if (!password_verify($otpCode, (string)$otpRow['otp_hash'])) {
            $db->prepare('UPDATE customer_otps SET attempts = attempts + 1 WHERE id = :id')
                ->execute(['id' => (int)$otpRow['id']]);
            $remaining = max(0, $maxAttempts - ($attempts + 1));
            Response::error("Kode OTP salah. Sisa percobaan: {$remaining}.", 'OTP_INVALID', 422, [
                'otp_code' => "Kode OTP tidak cocok (sisa percobaan: {$remaining}).",
            ]);
        }

        $db->beginTransaction();
        try {
            $db->prepare('UPDATE customer_otps SET verified_at = NOW() WHERE id = :id')
                ->execute(['id' => (int)$otpRow['id']]);

            $db->prepare('UPDATE customers SET password_hash = :password_hash, updated_at = NOW() WHERE id = :id AND deleted_at IS NULL')
                ->execute([
                    'password_hash' => password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]),
                    'id' => (int)$customer['id'],
                ]);

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        Response::json([
            'message' => 'Kata sandi berhasil diperbarui. Silakan masuk dengan kata sandi baru Anda.',
        ]);
    }

    private function startCustomerSession(array $customer): void
    {
        Session::start();
        Session::regenerate();
        Session::set('customer_id', $customer['id']);
        Session::set('customer_name', $customer['name']);
        Session::set('customer_email', $customer['email']);
    }

    private function normalizeWhatsApp(string $number): string|false
    {
        $number = preg_replace('/\D/', '', $number);
        if (str_starts_with($number, '0')) {
            $number = '62' . substr($number, 1);
        } elseif (str_starts_with($number, '8')) {
            $number = '62' . $number;
        } elseif (!str_starts_with($number, '62')) {
            return false;
        }

        return strlen($number) >= 10 && strlen($number) <= 15 ? $number : false;
    }
}
