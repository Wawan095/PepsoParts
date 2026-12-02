import React, { useState, useEffect } from 'react';
import { useParams, Link, useNavigate } from 'react-router-dom';
import {
  ArrowLeft,
  MessageCircle,
  CheckCircle,
  XCircle,
  Truck,
  Save,
  Clock,
  MapPin,
  AlertTriangle,
  Trash2,
  X,
} from 'lucide-react';
import {
  adminGetOrder,
  adminPatchOrderStatus,
  adminPatchOrderShipping,
  adminPatchOrderNote,
  adminAcknowledgeReceivedNotification,
  adminDeleteOrder,
} from '../../api/endpoints';
import { formatRupiah, formatDate } from '../../utils/format';
import { OrderStatusBadge, PaymentStatusBadge } from '../../components/ui/Badge';
import { useToast } from '../../context/ToastContext';
import { useConfirm } from '../../context/ConfirmContext';
import Button from '../../components/ui/Button';
import Textarea from '../../components/ui/Textarea';
import Skeleton from '../../components/ui/Skeleton';

export default function OrderDetailPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const { success, error: toastError } = useToast();
  const { confirm } = useConfirm();

  const [order, setOrder] = useState(null);
  const [loading, setLoading] = useState(true);
  const [note, setNote] = useState('');
  const [courier, setCourier] = useState('');
  const [trackingNumber, setTrackingNumber] = useState('');
  const [savingNote, setSavingNote] = useState(false);
  const [savingShipping, setSavingShipping] = useState(false);
  const [updatingStatus, setUpdatingStatus] = useState(false);
  const [deleteModalOpen, setDeleteModalOpen] = useState(false);
  const [deleting, setDeleting] = useState(false);

  const handleDeleteOrder = async () => {
    if (!order) return;
    setDeleting(true);
    try {
      const identifier = order.id || order.order_code || id;
      const res = await adminDeleteOrder(identifier);
      if (res?.success) {
        success(`Pesanan ${order.order_code} berhasil dihapus.`);
        setDeleteModalOpen(false);
        navigate('/admin/pesanan');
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

  const fetchOrder = async () => {
    setLoading(true);
    try {
      const res = await adminGetOrder(id);
      if (res?.success || res?.data?.success) {
        const orderData = res?.data?.id ? res.data : (res?.data?.data || res?.data);
        setOrder(orderData);
        setNote(orderData?.admin_note || '');
        setCourier(orderData?.courier || '');
        setTrackingNumber(orderData?.tracking_number || '');
        if (orderData?.status === 'completed') {
          try {
            await adminAcknowledgeReceivedNotification(id);
          } catch (err) {
            console.error('Acknowledge received-order notification error:', err);
            toastError('Pemberitahuan penerimaan pesanan belum dapat ditandai sudah dibaca.');
          }
        }
      } else {
        toastError('Pesanan tidak ditemukan.');
        navigate('/admin/pesanan');
      }
    } catch (err) {
      console.error('Fetch order detail error:', err);
      toastError('Gagal memuat rincian pesanan.');
    } finally {
      setLoading(false);
    }
  };

  const handleSaveShipping = async () => {
    setSavingShipping(true);
    try {
      const res = await adminPatchOrderShipping(id, {
        courier: courier.trim(),
        tracking_number: trackingNumber.trim(),
      });
      if (res?.success || res?.data?.success) {
        success('Informasi pengiriman berhasil disimpan.');
        fetchOrder();
      } else {
        toastError(res?.message || res?.data?.message || 'Gagal menyimpan informasi pengiriman.');
      }
    } catch (err) {
      console.error('Save shipping details error:', err);
      toastError(err.response?.data?.message || 'Gagal menyimpan informasi pengiriman.');
    } finally {
      setSavingShipping(false);
    }
  };

  useEffect(() => {
    fetchOrder();
  }, [id]);

  const handleStatusChange = async (newStatus) => {
    const confirmMsg =
      newStatus === 'cancelled'
        ? 'Apakah Anda yakin ingin MEMBATALKAN pesanan ini? Stok barang akan dikembalikan ke katalog jika sebelumnya pesanan sudah dikonfirmasi.'
        : `Ubah status pesanan menjadi "${newStatus}"?`;

    const ok = await confirm({
      title: newStatus === 'cancelled' ? 'Batalkan Pesanan' : 'Perbarui Status Pesanan',
      message: confirmMsg,
      confirmText: newStatus === 'cancelled' ? 'Ya, Batalkan' : 'Ya, Perbarui',
      variant: newStatus === 'cancelled' ? 'danger' : 'primary',
    });
    if (!ok) return;

    setUpdatingStatus(true);
    try {
      const res = await adminPatchOrderStatus(id, newStatus);
      if (res?.success || res?.data?.success) {
        success('Status pesanan berhasil diperbarui.');
        fetchOrder();
      } else {
        toastError(res?.message || res?.data?.message || 'Gagal mengubah status.');
      }
    } catch (err) {
      console.error('Update status error:', err);
      toastError(err.message || 'Gagal mengubah status pesanan.');
    } finally {
      setUpdatingStatus(false);
    }
  };

  const handleSaveNote = async () => {
    setSavingNote(true);
    try {
      const res = await adminPatchOrderNote(id, note);
      if (res?.success || res?.data?.success) {
        success('Catatan admin berhasil disimpan.');
      } else {
        toastError('Gagal menyimpan catatan.');
      }
    } catch (err) {
      console.error('Save note error:', err);
      toastError('Gagal menyimpan catatan admin.');
    } finally {
      setSavingNote(false);
    }
  };

  const getCustomerWhatsAppUrl = () => {
    if (!order) return '#';
    const wa = order.customer_whatsapp.replace(/\D/g, '');
    const msg =
      `Halo Kak *${order.customer_name}*, terima kasih telah memesan di PEPSO PARTS!\n\n` +
      `Pesanan: *${order.order_code}*\n` +
      `Total: *${formatRupiah(order.total_amount)}*\n\n` +
      `Apakah ada yang perlu kami konfirmasikan mengenai alamat dan ekspedisi pengiriman?`;
    return `https://wa.me/${wa}?text=${encodeURIComponent(msg)}`;
  };

  if (loading) {
    return (
      <div className="space-y-6">
        <Skeleton className="h-8 w-48" />
        <Skeleton className="h-40 w-full" />
        <Skeleton className="h-64 w-full" />
      </div>
    );
  }

  if (!order) return null;

  return (
    <div className="space-y-6 max-w-5xl">
      {/* Top Navigation */}
      <div className="flex items-center justify-between">
        <Link
          to="/admin/pesanan"
          className="inline-flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-muted-text hover:text-brand"
        >
          <ArrowLeft className="w-4 h-4" />
          Kembali ke Daftar Pesanan
        </Link>
        <span className="font-mono text-xs text-muted-text">
          ID DB: #{order.id} | Dibuat: {formatDate(order.created_at)}
        </span>
      </div>

      {/* Main Header Card */}
      <div className="bg-white border border-neutral-200 rounded-sm p-6 flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
        <div>
          <span className="text-xs uppercase text-muted-text font-bold">Kode Pesanan</span>
          <h1 className="font-mono text-2xl md:text-3xl font-extrabold text-ink tracking-wider mt-0.5">
            {order.order_code}
          </h1>
          <p className="text-xs text-muted-text mt-1">
            Pelanggan: <strong className="text-ink">{order.customer_name}</strong> ({order.customer_whatsapp})
          </p>
        </div>

        {/* Status & Action Buttons */}
        <div className="flex flex-col sm:flex-row items-start sm:items-center gap-3">
          <div className="mr-2 flex items-center gap-2">
            <OrderStatusBadge status={order.status} />
            <PaymentStatusBadge status={order.payment_status} />
          </div>

          {order.status === 'new' && (
            <>
              <Button
                variant="primary"
                size="sm"
                icon={CheckCircle}
                loading={updatingStatus}
                onClick={() => handleStatusChange('confirmed')}
              >
                Konfirmasi
              </Button>
              <Button
                variant="outline"
                size="sm"
                icon={XCircle}
                disabled={updatingStatus}
                onClick={() => handleStatusChange('cancelled')}
                className="text-red-600 hover:text-red-700 hover:border-red-300"
              >
                Batalkan
              </Button>
            </>
          )}

          {order.status === 'confirmed' && (
            <>
              <span className="text-xs text-muted-text">Isi kurir dan resi untuk menandai dikirim.</span>
            </>
          )}

          <a
            href={getCustomerWhatsAppUrl()}
            target="_blank"
            rel="noopener noreferrer"
            className="inline-flex items-center gap-1.5 px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold uppercase tracking-wider rounded-sm transition-colors"
          >
            <MessageCircle className="w-4 h-4" />
            Chat WhatsApp
          </a>

          <Button
            variant="danger"
            size="sm"
            icon={Trash2}
            onClick={() => setDeleteModalOpen(true)}
            title="Hapus Pesanan Secara Permanen"
          >
            Hapus
          </Button>
        </div>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
        {/* Customer & Shipping Info */}
        <div className="md:col-span-1 space-y-6">
          <div className="bg-white border border-neutral-200 rounded-sm p-5 space-y-4">
            <h3 className="font-display text-sm font-bold uppercase tracking-wider text-ink border-b border-neutral-200 pb-2">
              Informasi Pelanggan
            </h3>
            <div className="text-xs space-y-2 text-neutral-700">
              <div>
                <span className="text-muted-text block">Nama Lengkap</span>
                <span className="font-bold text-ink">{order.customer_name}</span>
              </div>
              <div>
                <span className="text-muted-text block">Nomor WhatsApp</span>
                <span className="font-mono font-bold text-ink">{order.customer_whatsapp}</span>
              </div>
              <div>
                <span className="text-muted-text block">Alamat Pengiriman</span>
                <p className="mt-1 whitespace-pre-line text-neutral-800 leading-relaxed bg-neutral-50 p-2.5 rounded-sm border border-neutral-200">
                  {order.customer_address}
                </p>
              </div>
              {order.customer_note && (
                <div>
                  <span className="text-muted-text block">Catatan Pelanggan</span>
                  <p className="mt-1 italic text-neutral-800 bg-neutral-50 p-2.5 rounded-sm border border-neutral-200">
                    "{order.customer_note}"
                  </p>
                </div>
              )}
            </div>
          </div>

          {/* Info Pembayaran Midtrans */}
          <div className="bg-white border border-neutral-200 rounded-sm p-5 space-y-3">
            <div className="flex items-center justify-between border-b border-neutral-200 pb-2">
              <h3 className="font-display text-sm font-bold uppercase tracking-wider text-ink">
                Pembayaran Midtrans
              </h3>
              <PaymentStatusBadge status={order.payment_status} />
            </div>
            <div className="text-xs space-y-2 text-neutral-700">
              <div>
                <span className="text-muted-text block">ID Transaksi Midtrans</span>
                <span className="font-mono font-bold text-ink break-all">
                  {order.latest_payment?.transaction_id || '-'}
                </span>
              </div>
              <div>
                <span className="text-muted-text block">Order ID Midtrans</span>
                <span className="font-mono text-ink break-all">
                  {order.latest_payment?.midtrans_order_id || '-'}
                </span>
              </div>
              <div>
                <span className="text-muted-text block">Metode / Channel</span>
                <span className="font-semibold uppercase text-ink">
                  {order.latest_payment?.payment_channel || order.latest_payment?.payment_type || '-'}
                </span>
              </div>
              {order.latest_payment?.va_number && (
                <div>
                  <span className="text-muted-text block">Nomor VA / Kode Bayar</span>
                  <span className="font-mono font-bold text-ink">{order.latest_payment.va_number}</span>
                </div>
              )}
              {(order.paid_at || order.latest_payment?.paid_at) && (
                <div>
                  <span className="text-muted-text block">Waktu Lunas</span>
                  <span className="text-ink">{formatDate(order.paid_at || order.latest_payment?.paid_at)}</span>
                </div>
              )}
            </div>
          </div>

          {(order.status === 'confirmed' || order.status === 'shipped') && (
            <div className="bg-white border border-neutral-200 rounded-sm p-5 space-y-3">
              <h3 className="font-display text-sm font-bold uppercase tracking-wider text-ink border-b border-neutral-200 pb-2">
                Informasi Pengiriman
              </h3>
              <label className="block text-xs font-semibold text-neutral-700">
                Kurir
                <input
                  type="text"
                  maxLength={100}
                  value={courier}
                  onChange={(event) => setCourier(event.target.value)}
                  placeholder="Contoh: J&T Express"
                  className="mt-1 w-full border border-neutral-300 rounded-sm px-3 py-2 text-sm focus:outline-none focus:border-brand"
                />
              </label>
              <label className="block text-xs font-semibold text-neutral-700">
                Nomor Resi
                <input
                  type="text"
                  maxLength={100}
                  value={trackingNumber}
                  onChange={(event) => setTrackingNumber(event.target.value)}
                  placeholder="Masukkan nomor resi"
                  className="mt-1 w-full border border-neutral-300 rounded-sm px-3 py-2 text-sm font-mono focus:outline-none focus:border-brand"
                />
              </label>
              <Button
                variant="primary"
                size="sm"
                icon={Truck}
                loading={savingShipping}
                disabled={!courier.trim() || !trackingNumber.trim()}
                onClick={handleSaveShipping}
                className="w-full justify-center"
              >
                {order.status === 'confirmed' ? 'Simpan & Tandai Dikirim' : 'Simpan Perubahan'}
              </Button>
            </div>
          )}

          {/* Admin Note Section */}
          <div className="bg-white border border-neutral-200 rounded-sm p-5 space-y-3">
            <h3 className="font-display text-sm font-bold uppercase tracking-wider text-ink border-b border-neutral-200 pb-2">
              Catatan Tambahan Admin
            </h3>
            <p className="text-[11px] text-muted-text">
              Catatan ini ditampilkan pada halaman lacak pesanan, tetapi tidak mengubah status atau kolom kurir dan resi.
            </p>
            <Textarea
              rows={4}
              value={note}
              onChange={(e) => setNote(e.target.value)}
              placeholder="Contoh: Paket sudah dipacking kayu."
              className="text-xs"
            />
            <Button
              variant="outline"
              size="sm"
              icon={Save}
              loading={savingNote}
              onClick={handleSaveNote}
              className="w-full justify-center"
            >
              Simpan Catatan
            </Button>
          </div>
        </div>

        {/* Order Items Table */}
        <div className="md:col-span-2">
          <div className="bg-white border border-neutral-200 rounded-sm overflow-hidden">
            <div className="p-4 border-b border-neutral-200">
              <h3 className="font-display text-sm font-bold uppercase tracking-wider text-ink">
                Barang yang Dipesan
              </h3>
            </div>
            <table className="w-full text-left text-xs">
              <thead className="bg-neutral-50 border-b border-neutral-200 font-display uppercase tracking-wider text-neutral-600">
                <tr>
                  <th className="py-2.5 px-4 font-bold">Produk</th>
                  <th className="py-2.5 px-4 font-bold text-right">Harga Satuan</th>
                  <th className="py-2.5 px-4 font-bold text-center">Jumlah</th>
                  <th className="py-2.5 px-4 font-bold text-right">Subtotal</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-neutral-100">
                {(order.items || []).map((item, idx) => (
                  <tr key={idx} className="hover:bg-neutral-50">
                    <td className="py-3 px-4">
                      <p className="font-bold text-ink">{item.product_name}</p>
                      <p className="text-[11px] font-mono text-muted-text">ID: #{item.product_id}</p>
                    </td>
                    <td className="py-3 px-4 text-right font-mono">
                      {formatRupiah(item.unit_price)}
                    </td>
                    <td className="py-3 px-4 text-center font-mono font-bold">
                      {item.quantity}
                    </td>
                    <td className="py-3 px-4 text-right font-mono font-bold text-ink">
                      {formatRupiah(item.subtotal)}
                    </td>
                  </tr>
                ))}
              </tbody>
              <tfoot className="bg-neutral-50 border-t border-neutral-200 font-bold">
                {(Number(order.shipping_cost || 0) > 0 || order.shipping_method) && (
                  <>
                    <tr className="text-xs text-neutral-600 font-normal">
                      <td colSpan={3} className="pt-2.5 pb-1 px-4 text-right">
                        Subtotal Barang
                      </td>
                      <td className="pt-2.5 pb-1 px-4 text-right font-mono">
                        {formatRupiah(Number(order.subtotal_amount || order.total_amount - (order.shipping_cost || 0)))}
                      </td>
                    </tr>
                    <tr className="text-xs text-neutral-600 font-normal">
                      <td colSpan={3} className="py-1 px-4 text-right">
                        Ongkos Kirim ({order.shipping_method || 'Pengiriman'})
                      </td>
                      <td className="py-1 px-4 text-right font-mono">
                        {Number(order.shipping_cost || 0) === 0 ? 'Gratis' : formatRupiah(order.shipping_cost)}
                      </td>
                    </tr>
                  </>
                )}
                <tr>
                  <td colSpan={3} className="py-3 px-4 text-right uppercase font-display text-sm text-ink">
                    Total Pesanan
                  </td>
                  <td className="py-3 px-4 text-right font-mono text-base text-brand">
                    {formatRupiah(order.total_amount)}
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>
        </div>
      </div>

      {/* ─── MODAL KONFIRMASI HAPUS PESANAN ─── */}
      {deleteModalOpen && order && (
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
                onClick={() => !deleting && setDeleteModalOpen(false)}
                className="text-neutral-400 hover:text-ink p-1 cursor-pointer"
                disabled={deleting}
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="mt-4 space-y-3 text-xs leading-relaxed">
              <p className="text-neutral-700">
                Apakah Anda yakin ingin menghapus pesanan <strong>{order.order_code}</strong> secara permanen?
              </p>

              {/* Detail Ringkas Pesanan */}
              <div className="p-3 bg-neutral-50 border border-neutral-200 rounded-sm space-y-1.5 font-mono text-neutral-800">
                <div className="flex justify-between">
                  <span className="text-muted-text font-sans">Pelanggan:</span>
                  <span className="font-sans font-semibold">{order.customer_name}</span>
                </div>
                <div className="flex justify-between">
                  <span className="text-muted-text font-sans">Total Belanja:</span>
                  <strong className="text-ink">{formatRupiah(order.total_amount)}</strong>
                </div>
                <div className="flex justify-between items-center pt-1 border-t border-neutral-200">
                  <span className="text-muted-text font-sans">Status:</span>
                  <OrderStatusBadge status={order.status} />
                </div>
              </div>

              {/* Alert Keamanan & Stok */}
              <div className="p-3 bg-amber-50 border border-amber-200 text-amber-900 rounded-sm space-y-1 text-[11px]">
                <strong className="font-bold block">Peringatan Penghapusan:</strong>
                <p>
                  Tindakan ini tidak dapat dibatalkan. Riwayat transaksi dan rincian item pesanan ini akan dihapus dari sistem.
                </p>
                {order.status !== 'cancelled' && order.status !== 'completed' && (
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
                onClick={() => setDeleteModalOpen(false)}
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

