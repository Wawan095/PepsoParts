<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Autoload.php';

use Pepso\Core\Config;
use Pepso\Core\Database;
use Pepso\Core\Request;
use Pepso\Core\Response;
use Pepso\Core\Router;
use Pepso\Middleware\AuthMiddleware;
use Pepso\Middleware\CustomerAuthMiddleware;
use Pepso\Middleware\CorsMiddleware;
use Pepso\Middleware\CsrfMiddleware;

use Pepso\Controllers\HealthController;
use Pepso\Controllers\MasterDataController;
use Pepso\Controllers\ProductController;
use Pepso\Controllers\SettingsController;
use Pepso\Controllers\ShippingController;
use Pepso\Controllers\OrderController;
use Pepso\Controllers\PaymentController;
use Pepso\Controllers\AiController;

use Pepso\Controllers\AdminAuthController;
use Pepso\Controllers\AdminDashboardController;
use Pepso\Controllers\AdminProductController;
use Pepso\Controllers\AdminMasterController;
use Pepso\Controllers\AdminSettingsController;
use Pepso\Controllers\AdminOrderController;
use Pepso\Controllers\AdminReportController;
use Pepso\Controllers\AdminUserController;
use Pepso\Controllers\CustomerAuthController;
use Pepso\Controllers\AuthController;

// 1. Muat konfigurasi .env
Config::load(__DIR__ . '/../.env');

// 2. Set Zona Waktu Asia/Jakarta
date_default_timezone_set(Config::get('TIMEZONE', 'Asia/Jakarta'));

// 3. Inisialisasi Router
$router = new Router();

// 4. Global Middleware (CORS)
$router->use(CorsMiddleware::class);

// ─────────────────────────────────────────────────────────────
// RUTE PUBLIK
// ─────────────────────────────────────────────────────────────
$router->get('/api/health', [HealthController::class, 'index']);
$router->get('/api/settings/public', [SettingsController::class, 'getPublic']);
$router->get('/api/shipping/destinations', [ShippingController::class, 'destinations']);
$router->post('/api/shipping/cost', [ShippingController::class, 'calculateCost']);
$router->get('/api/categories', [MasterDataController::class, 'listCategories']);
$router->get('/api/motor-types', [MasterDataController::class, 'listMotorTypes']);

$router->get('/api/products/{id}/related', [ProductController::class, 'related']);
$router->get('/api/products/{slugOrCode}', [ProductController::class, 'show']);
$router->get('/api/products', [ProductController::class, 'index']);
$router->get('/api/share/{slug}', [ProductController::class, 'shareOg']);

// Pemesanan Publik & Pelacakan
$router->post('/api/cart/validate', [OrderController::class, 'validateCart']);
$router->post('/api/orders', [OrderController::class, 'createOrder'], [CustomerAuthMiddleware::class, CsrfMiddleware::class]);
$router->get('/api/orders/{code}', [OrderController::class, 'trackOrder']);

// Pembayaran Midtrans
$router->get('/api/payments/config', [PaymentController::class, 'config']);
$router->post('/api/orders/{code}/pay', [PaymentController::class, 'pay'], [CustomerAuthMiddleware::class, CsrfMiddleware::class]);
$router->post('/api/orders/{code}/cancel', [PaymentController::class, 'cancel'], [CustomerAuthMiddleware::class, CsrfMiddleware::class]);
$router->get('/api/orders/{code}/payment', [PaymentController::class, 'status']);
// Webhook Midtrans publik (tanpa CSRF/sesi; autentikasi lewat signature SHA512)
$router->post('/api/payments/midtrans/notification', [PaymentController::class, 'notification']);

// Autentikasi dan dashboard pelanggan
$router->post('/api/auth/login', [AuthController::class, 'login']);
$router->post('/api/customer/register/request-otp', [CustomerAuthController::class, 'requestRegisterOtp']);
$router->post('/api/customer/register', [CustomerAuthController::class, 'register']);
$router->post('/api/customer/forgot-password/request-otp', [CustomerAuthController::class, 'requestResetPasswordOtp']);
$router->post('/api/customer/forgot-password/reset', [CustomerAuthController::class, 'resetPassword']);
$router->post('/api/customer/login', [CustomerAuthController::class, 'login']);
$router->get('/api/customer/me', [CustomerAuthController::class, 'me']);
$router->post('/api/customer/logout', [CustomerAuthController::class, 'logout'], [CustomerAuthMiddleware::class, CsrfMiddleware::class]);
$router->post('/api/customer/delete-account', [CustomerAuthController::class, 'deleteAccount'], [CustomerAuthMiddleware::class, CsrfMiddleware::class]);
$router->delete('/api/customer/me', [CustomerAuthController::class, 'deleteAccount'], [CustomerAuthMiddleware::class, CsrfMiddleware::class]);
$router->get('/api/customer/orders', [CustomerAuthController::class, 'orders'], [CustomerAuthMiddleware::class]);
$router->patch('/api/customer/orders/{code}/received', [CustomerAuthController::class, 'confirmOrderReceived'], [CustomerAuthMiddleware::class, CsrfMiddleware::class]);

// Fitur AI Publik
$router->post('/api/ai/chat', [AiController::class, 'chat']);
$router->post('/api/ai/search', [AiController::class, 'search']);
$router->post('/api/ai/compatibility', [AiController::class, 'compatibility']);

// ─────────────────────────────────────────────────────────────
// RUTE ADMIN - AUTENTIKASI
// ─────────────────────────────────────────────────────────────
$router->post('/api/admin/login', [AdminAuthController::class, 'login']);
$router->post('/api/admin/logout', [AdminAuthController::class, 'logout'], [AuthMiddleware::class]);
$router->get('/api/admin/me', [AdminAuthController::class, 'me'], [AuthMiddleware::class]);
$router->put('/api/admin/password', [AdminAuthController::class, 'changePassword'], [AuthMiddleware::class, CsrfMiddleware::class]);

// ─────────────────────────────────────────────────────────────
// RUTE ADMIN - DASHBOARD & BADGE
// ─────────────────────────────────────────────────────────────
$router->get('/api/admin/dashboard', [AdminDashboardController::class, 'index'], [AuthMiddleware::class]);
$router->get('/api/admin/orders/count-new', [AdminOrderController::class, 'countNew'], [AuthMiddleware::class]);
$router->get('/api/admin/orders/count-notifications', [AdminOrderController::class, 'countNotifications'], [AuthMiddleware::class]);

// ─────────────────────────────────────────────────────────────
// RUTE ADMIN - KELOLA PESANAN & LAPORAN
// ─────────────────────────────────────────────────────────────
$router->get('/api/admin/orders', [AdminOrderController::class, 'index'], [AuthMiddleware::class]);
$router->get('/api/admin/orders/{id}', [AdminOrderController::class, 'show'], [AuthMiddleware::class]);
$router->patch('/api/admin/orders/{id}/status', [AdminOrderController::class, 'updateStatus'], [AuthMiddleware::class, CsrfMiddleware::class]);
$router->patch('/api/admin/orders/{id}/shipping', [AdminOrderController::class, 'updateShipping'], [AuthMiddleware::class, CsrfMiddleware::class]);
$router->patch('/api/admin/orders/{id}/received-notification', [AdminOrderController::class, 'acknowledgeReceivedNotification'], [AuthMiddleware::class, CsrfMiddleware::class]);
$router->patch('/api/admin/orders/{id}/note', [AdminOrderController::class, 'updateNote'], [AuthMiddleware::class, CsrfMiddleware::class]);
$router->delete('/api/admin/orders/{id}', [AdminOrderController::class, 'delete'], [AuthMiddleware::class, CsrfMiddleware::class]);

$router->get('/api/admin/reports/stock', [AdminReportController::class, 'stockReport'], [AuthMiddleware::class]);
$router->get('/api/admin/reports/orders', [AdminReportController::class, 'salesReport'], [AuthMiddleware::class]);

// ─────────────────────────────────────────────────────────────
// RUTE ADMIN - KELOLA PENGGUNA (PELANGGAN & ADMIN)
// ─────────────────────────────────────────────────────────────
$router->get('/api/admin/users', [AdminUserController::class, 'index'], [AuthMiddleware::class]);
$router->delete('/api/admin/users/{id}', [AdminUserController::class, 'delete'], [AuthMiddleware::class, CsrfMiddleware::class]);
$router->patch('/api/admin/users/{id}/restore', [AdminUserController::class, 'restore'], [AuthMiddleware::class, CsrfMiddleware::class]);

// ─────────────────────────────────────────────────────────────
// RUTE ADMIN - KELOLA PRODUK & FOTO
// ─────────────────────────────────────────────────────────────
$router->get('/api/admin/products/next-code', [AdminProductController::class, 'nextCode'], [AuthMiddleware::class]);
$router->get('/api/admin/products', [AdminProductController::class, 'index'], [AuthMiddleware::class]);
$router->post('/api/admin/products', [AdminProductController::class, 'create'], [AuthMiddleware::class, CsrfMiddleware::class]);
$router->get('/api/admin/products/{id}', [AdminProductController::class, 'show'], [AuthMiddleware::class]);
$router->put('/api/admin/products/{id}', [AdminProductController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class]);
$router->delete('/api/admin/products/{id}', [AdminProductController::class, 'delete'], [AuthMiddleware::class, CsrfMiddleware::class]);

$router->patch('/api/admin/products/{id}/stock', [AdminProductController::class, 'patchStock'], [AuthMiddleware::class, CsrfMiddleware::class]);
$router->patch('/api/admin/products/{id}/status', [AdminProductController::class, 'patchStatus'], [AuthMiddleware::class, CsrfMiddleware::class]);

// Gambar Produk
$router->post('/api/admin/products/{id}/images', [AdminProductController::class, 'uploadImages'], [AuthMiddleware::class, CsrfMiddleware::class]);
$router->patch('/api/admin/products/{id}/images/{imageId}', [AdminProductController::class, 'patchImage'], [AuthMiddleware::class, CsrfMiddleware::class]);
$router->delete('/api/admin/products/{id}/images/{imageId}', [AdminProductController::class, 'deleteImage'], [AuthMiddleware::class, CsrfMiddleware::class]);

// ─────────────────────────────────────────────────────────────
// RUTE ADMIN - MASTER DATA & PENGATURAN
// ─────────────────────────────────────────────────────────────
$router->get('/api/admin/categories', [AdminMasterController::class, 'listCategories'], [AuthMiddleware::class]);
$router->post('/api/admin/categories', [AdminMasterController::class, 'createCategory'], [AuthMiddleware::class, CsrfMiddleware::class]);
$router->put('/api/admin/categories/{id}', [AdminMasterController::class, 'updateCategory'], [AuthMiddleware::class, CsrfMiddleware::class]);
$router->delete('/api/admin/categories/{id}', [AdminMasterController::class, 'deleteCategory'], [AuthMiddleware::class, CsrfMiddleware::class]);

$router->get('/api/admin/motor-types', [AdminMasterController::class, 'listMotorTypes'], [AuthMiddleware::class]);
$router->post('/api/admin/motor-types', [AdminMasterController::class, 'createMotorType'], [AuthMiddleware::class, CsrfMiddleware::class]);
$router->put('/api/admin/motor-types/{id}', [AdminMasterController::class, 'updateMotorType'], [AuthMiddleware::class, CsrfMiddleware::class]);
$router->delete('/api/admin/motor-types/{id}', [AdminMasterController::class, 'deleteMotorType'], [AuthMiddleware::class, CsrfMiddleware::class]);

$router->get('/api/admin/settings', [AdminSettingsController::class, 'getSettings'], [AuthMiddleware::class]);
$router->put('/api/admin/settings', [AdminSettingsController::class, 'updateSettings'], [AuthMiddleware::class, CsrfMiddleware::class]);

// AI Generator Admin
$router->post('/api/admin/ai/describe-product', [AiController::class, 'describeProduct'], [AuthMiddleware::class, CsrfMiddleware::class]);

// Dispatch request
$request = new Request();
$router->dispatch($request);
