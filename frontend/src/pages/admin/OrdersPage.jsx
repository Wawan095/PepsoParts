import React, { useState, useEffect } from 'react';
import { Link } from 'react-router-dom';
import { Search, Eye, Filter, Calendar, RefreshCw, Trash2, AlertTriangle, X } from 'lucide-react';
import { adminGetOrders, adminDeleteOrder } from '../../api/endpoints';
import { formatRupiah, formatDate } from '../../utils/format';
import { OrderStatusBadge, PaymentStatusBadge } from '../../components/ui/Badge';
import { useToast } from '../../context/ToastContext';
import Button from '../../components/ui/Button';
import Input from '../../components/ui/Input';
import Skeleton from '../../components/ui/Skeleton';

// Pastikan nilai selalu berupa array, supaya .map() tidak membuat halaman crash
const toArray = (v) => {
  if (Array.isArray(v)) return v;
  if (v && typeof v === 'object') {
    for (const k of ['items', 'data', 'orders', 'rows', 'list']) {
      if (Array.isArray(v[k])) return v[k];
    }
  }
  return [];
};

export default function OrdersPage() {
  const { success, error: toastError } = useToast();
  const [orders, setOrders] = useState([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);

  // Modal Hapus Pesanan
  const [orderToDelete, setOrderToDelete] = useState(null);
  const [deleteModalOpen, setDeleteModalOpen] = useState(false);
  const [deleting, setDeleting] = useState(false);

  // Filters
  const [status, setStatus] = useState('');
  const [search, setSearch] = useState('');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [page, setPage] = useState(1);
  const limit = 15;

  const openDeleteModal = (order) => {
    setOrderToDelete(order);
    setDeleteModalOpen(true);
  };

  const closeDeleteModal = () => {
    if (deleting) return;
    setOrderToDelete(null);
    setDeleteModalOpen(false);
  };

  const handleDeleteOrder = async () => {
    if (!orderToDelete) return;
    setDeleting(true);
    try {
      const identifier = orderToDelete.id || orderToDelete.order_code;
      const res = await adminDeleteOrder(identifier);
      if (res?.success) {
        success(`Pesanan ${orderToDelete.order_code} berhasil dihapus.`);
        closeDeleteModal();
        fetchOrders();
      } else {
        toastError(res?.message || 'Gagal menghapus pesanan.');
      }
    } catch (err) {
      console.error('Delete order error:', err);
      toastError(err.message || 'Terjadi kesalahan saat menghapus pesanan.');
    } finally {
      setDeleting(false);
    }
  };

  const fetchOrders = async () => {
    setLoading(true);
    try {
      const params = {
        limit,
        offset: (page - 1) * limit,
      };
      if (status) params.status = status;
      if (search.trim()) params.q = search.trim();
      if (dateFrom) params.date_from = dateFrom;
      if (dateTo) params.date_to = dateTo;

      const res = await adminGetOrders(params);
      const payload = res?.success ? res : res?.data?.success ? res.data : null;
      if (payload) {
        const list = toArray(payload.data);
        setOrders(list);
        setTotal(
          Number(payload.meta?.total ?? payload.data?.total ?? list.length) || 0
        );
      } else {
        console.warn('Respons daftar pesanan tidak dikenali:', res);
        setOrders([]);
        setTotal(0);
      }
    } catch (err) {
      console.error('Error fetching admin orders:', err);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchOrders();
  }, [page, status]);

  const handleFilterSubmit = (e) => {
    e.preventDefault();
    setPage(1);
    fetchOrders();
  };

  const handleResetFilters = () => {
    setStatus('');
    setSearch('');
    setDateFrom('');
    setDateTo('');
    setPage(1);
  };

  const totalPages = Math.ceil(total / limit) || 1;

  return (
    <div className="space-y-6">
      {/* Top Header */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl font-bold uppercase tracking-wider text-ink">
            Kelola Pesanan
          </h1>
          <p className="text-xs text-muted-text mt-0.5">
            Daftar pesanan masuk dari pelanggan dan status pengirimannya
          </p>
        </div>
        <Button variant="outline" size="sm" icon={RefreshCw} onClick={fetchOrders}>
          Segarkan
        </Button>
      </div>

      {/* Filter Bar */}
      <form
        onSubmit={handleFilterSubmit}
        className="bg-white border border-neutral-200 rounded-sm p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3"
      >
        <div>
          <Input
            placeholder="Cari kode / nama / WA..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="text-xs"
          />
        </div>

        <div>
          <select
            value={status}
            onChange={(e) => {
              setStatus(e.target.value);
              setPage(1);
            }}
            className="w-full text-xs h-9 px-3 border border-neutral-300 rounded-sm bg-white text-ink focus:outline-none focus:border-brand"
          >
            <option value="">Semua Status</option>
            <option value="new">Baru (Menunggu)</option>
            <option value="confirmed">Dikonfirmasi</option>
            <option value="shipped">Dikirim</option>
            <option value="completed">Selesai</option>
            <option value="cancelled">Dibatalkan</option>
          </select>
        </div>

        <div>
          <input
            type="date"
            value={dateFrom}
            onChange={(e) => setDateFrom(e.target.value)}
            className="w-full text-xs h-9 px-2 border border-neutral-300 rounded-sm bg-white text-ink focus:outline-none focus:border-brand"
            title="Dari Tanggal"
          />
        </div>

        <div>
          <input
            type="date"
            value={dateTo}
            onChange={(e) => setDateTo(e.target.value)}
            className="w-full text-xs h-9 px-2 border border-neutral-300 rounded-sm bg-white text-ink focus:outline-none focus:border-brand"
            title="Sampai Tanggal"
          />
        </div>

        <div className="flex gap-2">
          <Button type="submit" variant="primary" size="sm" className="flex-1 justify-center">
            Filter
          </Button>
          {(search || status || dateFrom || dateTo) && (
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={handleResetFilters}
              className="text-xs"
            >
              Reset
            </Button>
          )}
        </div>
      </form>

      {/* Orders Table */}
      <div className="bg-white border border-neutral-200 rounded-sm overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-left text-xs">
            <thead className="bg-neutral-50 border-b border-neutral-200 text-neutral-600 font-display uppercase tracking-wider">
              <tr>
                <th className="py-3 px-4 font-bold">Kode Pesanan</th>
                <th className="py-3 px-4 font-bold">Tanggal</th>
                <th className="py-3 px-4 font-bold">Pelanggan</th>
                <th className="py-3 px-4 font-bold text-center">Item</th>
                <th className="py-3 px-4 font-bold text-right">Total</th>
                <th className="py-3 px-4 font-bold text-center">Status</th>
                <th className="py-3 px-4 font-bold text-center">Pembayaran</th>
                <th className="py-3 px-4 font-bold text-center">Aksi</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-neutral-200">
              {loading ? (
                Array.from({ length: 5 }).map((_, i) => (
                  <tr key={i}>
                    <td colSpan={8} className="p-4">
                      <Skeleton className="h-4 w-full" />
                    </td>
                  </tr>
                ))
              ) : toArray(orders).length === 0 ? (
                <tr>
                  <td colSpan={8} className="py-12 text-center text-muted-text">
                    Tidak ada pesanan yang sesuai dengan filter.
                  </td>
                </tr>
              ) : (
                toArray(orders).map((order, idx) => (
                  <tr key={order.id || idx} className="hover:bg-neutral-50 transition-colors">
                    <td className="py-3 px-4 font-mono font-bold text-ink">
                      {order.order_code}
                    </td>
                    <td className="py-3 px-4 text-muted-text whitespace-nowrap">
                      {formatDate(order.created_at)}
                    </td>
                    <td className="py-3 px-4">
                      <p className="font-bold text-ink">{order.customer_name}</p>
                      <p className="text-[11px] text-muted-text">{order.customer_whatsapp}</p>
                    </td>
                    <td className="py-3 px-4 text-center font-mono">
                      {order.items_count} item
                    </td>
                    <td className="py-3 px-4 text-right font-mono font-bold text-ink whitespace-nowrap">
                      {formatRupiah(order.total_amount)}
                    </td>
                    <td className="py-3 px-4 text-center">
                      <OrderStatusBadge status={order.status} />
                    </td>
                    <td className="py-3 px-4 text-center">
                      <div className="flex flex-col items-center gap-1">
                        <PaymentStatusBadge status={order.payment_status} />
                        {order.midtrans_transaction_id && (
                          <span className="font-mono text-[10px] text-muted-text" title="ID Transaksi Midtrans">
                            {order.midtrans_transaction_id}
                          </span>
                        )}
                      </div>
                    </td>
                    <td className="py-3 px-4 text-center whitespace-nowrap">
                      <div className="flex items-center justify-center gap-1.5">
                        <Link to={`/admin/pesanan/${encodeURIComponent(order.order_code)}`}>
                          <Button variant="outline" size="xs" icon={Eye}>
                            Detail
                          </Button>
                        </Link>
                        <Button
                          variant="danger"
                          size="xs"
                          icon={Trash2}
                          onClick={() => openDeleteModal(order)}
                          title="Hapus Pesanan"
                        >
                          Hapus
                        </Button>
                      </div>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>

        {/* Pagination */}
        <div className="p-4 border-t border-neutral-200 flex items-center justify-between text-xs text-muted-text">
          <span>
            Menampilkan {orders.length} dari {total} pesanan
          </span>
          <div className="flex items-center gap-2">
            <Button
              variant="outline"
              size="xs"
              disabled={page <= 1}
              onClick={() => setPage((p) => p - 1)}
            >
              Sebelumnya
            </Button>
            <span className="font-mono font-semibold text-ink">
              {page} / {totalPages}
            </span>
            <Button
              variant="outline"
              size="xs"
              disabled={page >= totalPages}
              onClick={() => setPage((p) => p + 1)}
            >
              Berikutnya
            </Button>
          </div>
        </div>
      </div>

      {/* ─── MODAL KONFIRMASI HAPUS PESANAN ─── */}
      {deleteModalOpen && orderToDelete && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-xs animate-in fade-in duration-200">
          <div className="bg-white max-w-md w-full border border-neutral-300 p-6 shadow-2xl rounded-sm">
            <div className="flex items-start justify-between pb-3 border-b border-neutral-200">
              <div className="flex items-center gap-2 text-rose-600">
                <AlertTriangle className="w-5 h-5 flex-shrink-0" />
                <h3 className="font-display font-bold uppercase text-lg text-ink">
                  Hapus Pesanan
                </h3>
              </div>
              <button
                type="button"
                onClick={closeDeleteModal}
                className="text-neutral-400 hover:text-ink p-1 cursor-pointer"
                disabled={deleting}
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="mt-4 space-y-3 text-xs leading-relaxed">
              <p className="text-neutral-700">
                Apakah Anda yakin ingin menghapus pesanan ini secara permanen?
              </p>

              {/* Detail Ringkas Pesanan */}
              <div className="p-3 bg-neutral-50 border border-neutral-200 rounded-sm space-y-1.5 font-mono text-neutral-800">
                <div className="flex justify-between">
                  <span className="text-muted-text font-sans">Kode Pesanan:</span>
                  <strong className="text-brand">{orderToDelete.order_code}</strong>
                </div>
                <div className="flex justify-between">
                  <span className="text-muted-text font-sans">Pelanggan:</span>
                  <span className="font-sans font-semibold">{orderToDelete.customer_name}</span>
                </div>
                <div className="flex justify-between">
                  <span className="text-muted-text font-sans">Total Belanja:</span>
                  <strong className="text-ink">{formatRupiah(orderToDelete.total_amount)}</strong>
                </div>
                <div className="flex justify-between items-center pt-1 border-t border-neutral-200">
                  <span className="text-muted-text font-sans">Status Saat Ini:</span>
                  <OrderStatusBadge status={orderToDelete.status} />
                </div>
              </div>

              {/* Alert Keamanan & Stok */}
              <div className="p-3 bg-amber-50 border border-amber-200 text-amber-900 rounded-sm space-y-1 text-[11px]">
                <strong className="font-bold block">Peringatan Penghapusan:</strong>
                <p>
                  Tindakan ini tidak dapat dibatalkan. Riwayat transaksi dan rincian item pesanan ini akan dihapus dari sistem.
                </p>
                {orderToDelete.status !== 'cancelled' && orderToDelete.status !== 'completed' && (
                  <p className="text-amber-800 font-medium">
                    * Karena pesanan ini masih aktif (belum selesai/batal), stok barang akan <strong>otomatis dikembalikan</strong> ke katalog produk.
                  </p>
                )}
              </div>
            </div>

            <div className="mt-6 flex items-center justify-end gap-2 pt-3 border-t border-neutral-200">
              <Button
                variant="outline"
                size="sm"
                onClick={closeDeleteModal}
                disabled={deleting}
              >
                Batal
              </Button>
              <button
                type="button"
                onClick={handleDeleteOrder}
                disabled={deleting}
                className="inline-flex items-center gap-1.5 px-4 py-2 bg-rose-600 hover:bg-rose-700 disabled:bg-rose-400 text-white font-display font-bold uppercase tracking-wider text-xs rounded-sm transition-colors shadow-xs cursor-pointer"
              >
                <Trash2 className="w-4 h-4" />
                <span>{deleting ? 'Menghapus...' : 'Ya, Hapus Pesanan'}</span>
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}