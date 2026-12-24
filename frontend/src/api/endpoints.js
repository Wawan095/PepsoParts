// Endpoint calls yang memanfaatkan client.js
import api from './client';

// ── Settings ──────────────────────────────────────────────────
let publicSettingsCache = null;
let publicSettingsPromise = null;

export const getCachedPublicSettings = () => publicSettingsCache;

export const getPublicSettings = (force = false) => {
  if (!force && publicSettingsCache) {
    return Promise.resolve({ success: true, data: publicSettingsCache });
  }
  if (!force && publicSettingsPromise) {
    return publicSettingsPromise;
  }
  publicSettingsPromise = api.get('/settings/public').then((res) => {
    if (res?.data) {
      publicSettingsCache = res.data;
    }
    publicSettingsPromise = null;
    return res;
  }).catch((err) => {
    publicSettingsPromise = null;
    throw err;
  });
  return publicSettingsPromise;
};

export const searchShippingDestinations = (search) =>
  api.get('/shipping/destinations?search=' + encodeURIComponent(search));
export const calculateShippingCost = (data) => api.post('/shipping/cost', data);

// ── Master Data ───────────────────────────────────────────────
export const getCategories  = () => api.get('/categories');
export const getMotorTypes  = () => api.get('/motor-types');

// ── Produk Publik ─────────────────────────────────────────────
export const getProducts = (params = {}) => {
  const qs = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v !== undefined && v !== null && v !== '') qs.set(k, String(v));
  });
  const query = qs.toString();
  return api.get('/products' + (query ? '?' + query : ''));
};

export const getProduct = (slugOrCode) => api.get(`/products/${encodeURIComponent(slugOrCode)}`);

export const getRelatedProducts = (id) => api.get(`/products/${id}/related`);

// ── Keranjang ─────────────────────────────────────────────────
export const validateCart = (items) => api.post('/cart/validate', { items });

// ── Pesanan ───────────────────────────────────────────────────
export const createOrder   = (data) => api.post('/orders', data);
export const getOrderByCode = (code, token) => api.get(`/orders/${code}?token=${encodeURIComponent(token)}`);

// ── Pembayaran Midtrans ───────────────────────────────────────
export const getPaymentConfig = () => api.get('/payments/config');
export const payOrder = (code) => api.post(`/orders/${encodeURIComponent(code)}/pay`);
export const cancelOrderPayment = (code) => api.post(`/orders/${encodeURIComponent(code)}/cancel`);
export const getOrderPaymentStatus = (code, token = '', sync = false) => {
  const qs = new URLSearchParams();
  if (token) qs.set('token', token);
  if (sync) qs.set('sync', '1');
  const query = qs.toString();
  return api.get(`/orders/${encodeURIComponent(code)}/payment${query ? `?${query}` : ''}`);
};

// ── Autentikasi Terpadu (Admin & Pelanggan) ────────────────────
export const unifiedLogin = (email, password) => api.post('/auth/login', { email, password });

// ── Akun pelanggan ────────────────────────────────────────────
export const customerRequestRegisterOtp = (data) => api.post('/customer/register/request-otp', data);
export const customerRegister = (data) => api.post('/customer/register', data);
export const customerRequestResetOtp = (data) => api.post('/customer/forgot-password/request-otp', data);
export const customerResetPassword = (data) => api.post('/customer/forgot-password/reset', data);
export const customerLogin = (data) => api.post('/customer/login', data);
export const customerLogout = () => api.post('/customer/logout');
export const customerMe = () => api.get('/customer/me');
export const customerDeleteAccount = (data) => api.post('/customer/delete-account', data);
export const customerGetOrders = () => api.get('/customer/orders');
export const customerConfirmOrderReceived = (code) => api.patch(`/customer/orders/${encodeURIComponent(code)}/received`);

// ── AI ────────────────────────────────────────────────────────
export const aiChat          = (data) => api.post('/ai/chat', data);
export const aiSearch        = (data) => api.post('/ai/search', data);
export const aiCompatibility = (data) => api.post('/ai/compatibility', data);

// ── Admin ─────────────────────────────────────────────────────
export const adminLogin  = (email, password) => api.post('/admin/login', { email, password });
export const adminLogout = () => api.post('/admin/logout');
export const adminMe     = () => api.get('/admin/me');

export const adminGetDashboard = () => api.get('/admin/dashboard');

export const adminGetProducts     = (params = {}) => {
  const qs = new URLSearchParams(params).toString();
  return api.get('/admin/products' + (qs ? '?' + qs : ''));
};
export const adminGetProduct  = (id) => api.get(`/admin/products/${id}`);
export const adminCreateProduct = (data) => api.post('/admin/products', data);
export const adminUpdateProduct = (id, data) => api.put(`/admin/products/${id}`, data);
export const adminDeleteProduct = (id) => api.delete(`/admin/products/${id}`);
export const adminNextCode = (categoryId) => api.get(`/admin/products/next-code?category_id=${categoryId}`);
export const adminUploadImages = (id, formData) =>
  api.post(`/admin/products/${id}/images`, formData, { headers: {} }); // FormData: tanpa Content-Type
export const adminDeleteImage = (id, imageId) => api.delete(`/admin/products/${id}/images/${imageId}`);
export const adminPatchImage  = (id, imageId, data) => api.patch(`/admin/products/${id}/images/${imageId}`, data);
export const adminPatchStock  = (id, data) => api.patch(`/admin/products/${id}/stock`, data);
export const adminPatchStatus = (id, data) => api.patch(`/admin/products/${id}/status`, data);

export const adminGetOrders     = (params = {}) => {
  const qs = new URLSearchParams(params).toString();
  return api.get('/admin/orders' + (qs ? '?' + qs : ''));
};
export const adminGetOrder     = (id) => api.get(`/admin/orders/${id}`);
export const adminCountNewOrders = () => api.get('/admin/orders/count-new');
export const adminGetOrderNotifications = () => api.get('/admin/orders/count-notifications');
export const adminPatchOrderStatus = (id, status) => api.patch(`/admin/orders/${id}/status`, { status });
export const adminPatchOrderShipping = (id, data) => api.patch(`/admin/orders/${id}/shipping`, data);
export const adminAcknowledgeReceivedNotification = (id) => api.patch(`/admin/orders/${id}/received-notification`);
export const adminPatchOrderNote   = (id, note) => api.patch(`/admin/orders/${id}/note`, { note });
export const adminDeleteOrder      = (id) => api.delete(`/admin/orders/${id}`);

export const adminGetCategories     = () => api.get('/admin/categories');
export const adminCreateCategory    = (data) => api.post('/admin/categories', data);
export const adminUpdateCategory    = (id, data) => api.put(`/admin/categories/${id}`, data);
export const adminDeleteCategory    = (id) => api.delete(`/admin/categories/${id}`);

export const adminGetMotorTypes     = () => api.get('/admin/motor-types');
export const adminCreateMotorType   = (data) => api.post('/admin/motor-types', data);
export const adminUpdateMotorType   = (id, data) => api.put(`/admin/motor-types/${id}`, data);
export const adminDeleteMotorType   = (id) => api.delete(`/admin/motor-types/${id}`);

export const adminGetSettings    = () => api.get('/admin/settings');
export const adminUpdateSettings = (data) => api.put('/admin/settings', data);
export const adminChangePassword = (data) => api.put('/admin/password', data);

export const adminGetStockReport   = (format = 'json') => api.get(`/admin/reports/stock?format=${format}`);
export const adminGetOrderReport   = (params = {}) => {
  const qs = new URLSearchParams(params).toString();
  return api.get('/admin/reports/orders' + (qs ? '?' + qs : ''));
};

// ── Admin Kelola Pengguna ─────────────────────────────────────
export const adminGetUsers = (params = {}) => {
  const qs = new URLSearchParams(params).toString();
  return api.get('/admin/users' + (qs ? '?' + qs : ''));
};
export const adminDeleteUser = (id, type = 'customer') =>
  api.delete(`/admin/users/${id}?type=${encodeURIComponent(type)}`);
export const adminRestoreUser = (id, type = 'customer') =>
  api.patch(`/admin/users/${id}/restore?type=${encodeURIComponent(type)}`);

export const adminAiDescribeProduct = (data) => api.post('/admin/ai/describe-product', data);

