import React, { Suspense, lazy } from 'react';
import { Routes, Route, Navigate } from 'react-router-dom';
import PublicLayout from './layouts/PublicLayout';
import LandingPage from './pages/public/LandingPage';
import HomePage from './pages/public/HomePage';
import AboutPage from './pages/public/AboutPage';
import ContactPage from './pages/public/ContactPage';
import NotFoundPage from './pages/public/NotFoundPage';

// Lazy-load rute publik lainnya
const ProductDetailPage = lazy(() => import('./pages/public/ProductDetailPage'));
const CartPage          = lazy(() => import('./pages/public/CartPage'));
const CheckoutPage      = lazy(() => import('./pages/public/CheckoutPage'));
const OrderTrackingPage = lazy(() => import('./pages/public/OrderTrackingPage'));
const CustomerAccountPage = lazy(() => import('./pages/public/CustomerAccountPage'));

// Halaman login terpadu (pelanggan + admin)
const LoginPage         = lazy(() => import('./pages/LoginPage'));

// Lazy-load rute admin
const AdminLayout       = lazy(() => import('./layouts/AdminLayout'));
const DashboardPage     = lazy(() => import('./pages/admin/DashboardPage'));
const ProductsPage      = lazy(() => import('./pages/admin/ProductsPage'));
const ProductFormPage   = lazy(() => import('./pages/admin/ProductFormPage'));
const StockPage         = lazy(() => import('./pages/admin/StockPage'));
const CategoriesPage    = lazy(() => import('./pages/admin/CategoriesPage'));
const MotorTypesPage    = lazy(() => import('./pages/admin/MotorTypesPage'));
const OrdersPage        = lazy(() => import('./pages/admin/OrdersPage'));
const OrderDetailPage   = lazy(() => import('./pages/admin/OrderDetailPage'));
const ReportsPage       = lazy(() => import('./pages/admin/ReportsPage'));
const SettingsPage      = lazy(() => import('./pages/admin/SettingsPage'));
const UsersPage         = lazy(() => import('./pages/admin/UsersPage'));

function PageLoader() {
  return (
    <div className="min-h-[50vh] flex items-center justify-center animate-pulse">
      <div className="text-xs font-display font-bold text-muted-text uppercase tracking-widest">
        Memuat...
      </div>
    </div>
  );
}

export default function App() {
  return (
    <Suspense fallback={<PageLoader />}>
      <Routes>
        {/* ── Rute Publik ── */}
        <Route element={<PublicLayout />}>
          <Route path="/"       element={<LandingPage />} />
          <Route path="/katalog" element={<HomePage />} />
          <Route path="/tentang" element={<AboutPage />} />
          <Route path="/kontak"  element={<ContactPage />} />
          <Route path="/produk/:slug" element={<ProductDetailPage />} />
          <Route path="/keranjang" element={<CartPage />} />
          <Route path="/checkout" element={<CheckoutPage />} />
          <Route path="/pesanan/:code" element={<OrderTrackingPage />} />
          <Route path="/pembayaran/:code" element={<OrderTrackingPage />} />
          <Route path="/akun" element={<CustomerAccountPage />} />
          <Route path="*"       element={<NotFoundPage />} />
        </Route>

        {/* ── Halaman Login Terpadu (Admin & Pelanggan) ── */}
        <Route path="/login" element={<LoginPage />} />
        {/* Redirect lama /admin/login ke halaman login terpadu */}
        <Route path="/admin/login" element={<Navigate to="/login" replace />} />

        {/* ── Rute Admin (dilindungi AdminLayout) ── */}
        <Route path="/admin" element={<AdminLayout />}>
          <Route index element={<DashboardPage />} />
          <Route path="produk" element={<ProductsPage />} />
          <Route path="produk/tambah" element={<ProductFormPage />} />
          <Route path="produk/edit/:id" element={<ProductFormPage />} />
          <Route path="stok" element={<StockPage />} />
          <Route path="kategori" element={<CategoriesPage />} />
          <Route path="tipe-motor" element={<MotorTypesPage />} />
          <Route path="pesanan" element={<OrdersPage />} />
          <Route path="pesanan/:id" element={<OrderDetailPage />} />
          <Route path="pengguna" element={<UsersPage />} />
          <Route path="laporan" element={<ReportsPage />} />
          <Route path="pengaturan" element={<SettingsPage />} />
        </Route>
      </Routes>
    </Suspense>
  );
}
