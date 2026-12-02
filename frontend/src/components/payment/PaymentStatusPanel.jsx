import React, { useState, useEffect, useRef, useCallback } from 'react';
import { Link } from 'react-router-dom';
import {
  CreditCard,
  CheckCircle2,
  Clock,
  XCircle,
  AlertTriangle,
  RefreshCw,
  Copy,
  Check,
  ShoppingBag,
} from 'lucide-react';
import { getPaymentConfig, getOrderPaymentStatus, payOrder, cancelOrderPayment } from '../../api/endpoints';
import { formatRupiah, formatDate } from '../../utils/format';
import { loadSnapScript } from '../../utils/midtrans';
import { useToast } from '../../context/ToastContext';
import { useConfirm } from '../../context/ConfirmContext';
import { useCustomerAuth } from '../../context/CustomerAuthContext';
import Button from '../ui/Button';

function formatCountdown(expiresAt) {
  if (!expiresAt) return null;
  const target = new Date(expiresAt.replace(' ', 'T')).getTime();
  if (Number.isNaN(target)) return null;
  const diff = Math.max(0, Math.floor((target - Date.now()) / 1000));
  const hrs = String(Math.floor(diff / 3600)).padStart(2, '0');
  const mins = String(Math.floor((diff % 3600) / 60)).padStart(2, '0');
  const secs = String(diff % 60).padStart(2, '0');
  return { text: `${hrs}:${mins}:${secs}`, expired: diff <= 0 };
}

export default function PaymentStatusPanel({ order, token, onOrderUpdated }) {
  const { success, error: showError } = useToast();
  const { confirm } = useConfirm();
  const { customer } = useCustomerAuth();

  const [paymentConfig, setPaymentConfig] = useState(null);
  const [paymentData, setPaymentData] = useState(order?.latest_payment || null);
  const [paymentStatus, setPaymentStatus] = useState(order?.payment_status || 'unpaid');
  const [syncing, setSyncing] = useState(false);
  const [paying, setPaying] = useState(false);
  const [cancelling, setCancelling] = useState(false);
  const [copiedVa, setCopiedVa] = useState(false);
  const [countdown, setCountdown] = useState(() => formatCountdown(order?.latest_payment?.expires_at));
  const pollCountRef = useRef(0);

  useEffect(() => {
    getPaymentConfig()
      .then((res) => {
        const cfg = res?.data?.data || res?.data || null;
        setPaymentConfig(cfg);
      })
      .catch(() => {});
  }, []);

  const syncStatus = useCallback(async (silent = false) => {
    if (!order?.order_code) return;
    if (!silent) setSyncing(true);
    try {
      const res = await getOrderPaymentStatus(order.order_code, token, true);
      const data = res?.data?.data || res?.data;
      if (data) {
        setPaymentStatus(data.payment_status);
        setPaymentData(data.payment);
        if (onOrderUpdated && (data.order_status !== order.status || data.payment_status !== order.payment_status)) {
          onOrderUpdated({
            status: data.order_status,
            payment_status: data.payment_status,
            paid_at: data.paid_at,
            latest_payment: data.payment,
          });
        }
        if (!silent) {
          success('Status pembayaran berhasil diperbarui.');
        }
      }
    } catch (err) {
      if (!silent) {
        showError(err.message || 'Gagal memeriksa status pembayaran.');
      }
    } finally {
      if (!silent) setSyncing(false);
    }
  }, [order?.order_code, order?.status, order?.payment_status, token, onOrderUpdated, success, showError]);

  // Hitung mundur batas waktu
  useEffect(() => {
    if (paymentStatus !== 'pending' || !paymentData?.expires_at) {
      setCountdown(null);
      return;
    }
    setCountdown(formatCountdown(paymentData.expires_at));
    const timer = setInterval(() => {
      setCountdown(formatCountdown(paymentData.expires_at));
    }, 1000);
    return () => clearInterval(timer);
  }, [paymentStatus, paymentData?.expires_at]);

  // Polling berkala terbatas saat status masih pending
  useEffect(() => {
    if (paymentStatus !== 'pending' || !paymentConfig?.payment_enabled) return;
    if (pollCountRef.current >= 15) return;

    const interval = setInterval(() => {
      pollCountRef.current += 1;
      if (pollCountRef.current >= 15) {
        clearInterval(interval);
        return;
      }
      syncStatus(true);
    }, 8000);

    return () => clearInterval(interval);
  }, [paymentStatus, paymentConfig?.payment_enabled, syncStatus]);

  const handlePayNow = async () => {
    if (!customer) {
      showError('Silakan masuk ke akun pelanggan terlebih dahulu untuk melanjutkan pembayaran.');
      return;
    }
    if (!paymentConfig?.payment_enabled) {
      showError('Pembayaran online belum diaktifkan.');
      return;
    }

    setPaying(true);
    try {
      const res = await payOrder(order.order_code);
      const data = res?.data?.data || res?.data;
      const snapToken = data?.snap_token;
      if (!snapToken) {
        throw new Error('Token pembayaran tidak diterima dari server.');
      }

      const snap = await loadSnapScript(paymentConfig.snap_js_url, paymentConfig.client_key);
      snap.pay(snapToken, {
        onSuccess: () => syncStatus(false),
        onPending: () => syncStatus(false),
        onError: () => {
          showError('Terjadi kendala pada proses pembayaran.');
          syncStatus(true);
        },
        onClose: () => {
          syncStatus(true);
        },
      });
    } catch (err) {
      showError(err.message || 'Gagal membuka jendela pembayaran.');
    } finally {
      setPaying(false);
    }
  };

  const copyVa = (text) => {
    navigator.clipboard.writeText(text);
    setCopiedVa(true);
    setTimeout(() => setCopiedVa(false), 2000);
  };

  const handleCancelOrder = async () => {
    if (!order?.order_code || cancelling) return;
    if (!customer) {
      showError('Silakan masuk ke akun pelanggan terlebih dahulu untuk membatalkan pesanan.');
      return;
    }
    const ok = await confirm({
      title: 'Batalkan Pesanan',
      message: 'Apakah Anda yakin ingin membatalkan pesanan dan pembayaran ini? Stok barang akan dikembalikan ke katalog.',
      confirmText: 'Ya, Batalkan',
      variant: 'danger',
    });
    if (!ok) {
      return;
    }

    setCancelling(true);
    try {
      const res = await cancelOrderPayment(order.order_code);
      const data = res?.data?.data || res?.data;
      const nextPayStatus = data?.payment_status || 'failed';
      setPaymentStatus(nextPayStatus);
      if (data?.payment !== undefined) {
        setPaymentData(data.payment);
      }
      if (onOrderUpdated) {
        onOrderUpdated({
          status: 'cancelled',
          payment_status: nextPayStatus,
          latest_payment: data?.payment ?? paymentData,
        });
      }
      success('Pesanan dan pembayaran berhasil dibatalkan.');
    } catch (err) {
      showError(err.message || 'Gagal membatalkan pesanan.');
    } finally {
      setCancelling(false);
    }
  };

  // Jika Midtrans nonaktif dan status masih unpaid (alur WhatsApp lama), jangan tampilkan panel yang mengganggu
  if (!paymentConfig?.payment_enabled && paymentStatus === 'unpaid' && !paymentData) {
    return null;
  }

  // 1. SUKSES / LUNAS
  if (paymentStatus === 'paid') {
    return (
      <div className="bg-emerald-50 border border-emerald-200 rounded-sm p-5 mb-6">
        <div className="flex items-start gap-3">
          <CheckCircle2 className="w-6 h-6 text-emerald-600 flex-shrink-0 mt-0.5" />
          <div className="flex-1">
            <h3 className="font-display text-base font-bold uppercase tracking-wide text-emerald-900">
              Pembayaran Berhasil & Lunas
            </h3>
            <p className="text-sm text-emerald-800 mt-1">
              Terima kasih! Pembayaran sebesar <strong>{formatRupiah(order.total_amount)}</strong> telah kami terima. Pesanan Anda sedang diproses oleh admin.
            </p>
            <div className="mt-3 grid grid-cols-1 sm:grid-cols-3 gap-2 text-xs text-emerald-900 bg-white/70 border border-emerald-200 rounded-sm p-3">
              <div>
                <span className="text-emerald-700 block">Metode</span>
                <strong className="uppercase">{paymentData?.payment_channel || paymentData?.payment_type || 'Midtrans'}</strong>
              </div>
              <div>
                <span className="text-emerald-700 block">ID Transaksi</span>
                <strong className="font-mono break-all">{paymentData?.transaction_id || paymentData?.midtrans_order_id || '-'}</strong>
              </div>
              <div>
                <span className="text-emerald-700 block">Waktu Bayar</span>
                <strong>{paymentData?.paid_at || order.paid_at ? formatDate(paymentData?.paid_at || order.paid_at) : '-'}</strong>
              </div>
            </div>
          </div>
        </div>
      </div>
    );
  }

  // 2. KEDALUWARSA
  if (paymentStatus === 'expired') {
    return (
      <div className="bg-neutral-100 border border-neutral-300 rounded-sm p-5 mb-6">
        <div className="flex items-start gap-3">
          <AlertTriangle className="w-6 h-6 text-amber-600 flex-shrink-0 mt-0.5" />
          <div className="flex-1">
            <h3 className="font-display text-base font-bold uppercase tracking-wide text-ink">
              Waktu Pembayaran Kedaluwarsa
            </h3>
            <p className="text-sm text-muted-text mt-1">
              Batas waktu pembayaran untuk pesanan ini telah habis. Pesanan otomatis dibatalkan dan stok barang telah dikembalikan ke katalog.
            </p>
            <div className="mt-4">
              <Link to="/">
                <Button variant="primary" size="sm" icon={ShoppingBag}>
                  Pesan Ulang di Katalog
                </Button>
              </Link>
            </div>
          </div>
        </div>
      </div>
    );
  }

  // 3. GAGAL
  if (paymentStatus === 'failed') {
    return (
      <div className="bg-red-50 border border-red-200 rounded-sm p-5 mb-6">
        <div className="flex items-start gap-3">
          <XCircle className="w-6 h-6 text-red-600 flex-shrink-0 mt-0.5" />
          <div className="flex-1">
            <h3 className="font-display text-base font-bold uppercase tracking-wide text-red-900">
              Pembayaran Gagal / Dibatalkan
            </h3>
            <p className="text-sm text-red-800 mt-1">
              Transaksi pembayaran tidak berhasil diselesaikan. Pesanan dibatalkan dan stok barang telah dikembalikan. Silakan lakukan pemesanan ulang bila masih membutuhkan suku cadang ini.
            </p>
            <div className="mt-4">
              <Link to="/">
                <Button variant="primary" size="sm" icon={ShoppingBag}>
                  Kembali ke Katalog
                </Button>
              </Link>
            </div>
          </div>
        </div>
      </div>
    );
  }

  // 4. MENUNGGU PEMBAYARAN (pending / unpaid ketika order masih new)
  if (order.status === 'new') {
    return (
      <div className="bg-amber-50 border border-amber-200 rounded-sm p-5 mb-6">
        <div className="flex flex-col sm:flex-row sm:items-start justify-between gap-4">
          <div className="flex items-start gap-3">
            <Clock className="w-6 h-6 text-amber-600 flex-shrink-0 mt-0.5" />
            <div>
              <h3 className="font-display text-base font-bold uppercase tracking-wide text-amber-950">
                Menunggu Pembayaran
              </h3>
              <p className="text-sm text-amber-900 mt-1">
                Total tagihan: <strong className="font-mono text-base">{formatRupiah(order.total_amount)}</strong>. Selesaikan pembayaran sebelum batas waktu berakhir.
              </p>

              {countdown && (
                <p className="text-xs font-semibold text-amber-800 mt-1.5">
                  Sisa Waktu: <span className="font-mono bg-amber-100 px-2 py-0.5 rounded-sm border border-amber-300">{countdown.text}</span>
                </p>
              )}

              {/* Info VA / QRIS bila sudah memilih metode */}
              {(paymentData?.va_number || paymentData?.qris_info) && (
                <div className="mt-3 p-3 bg-white border border-amber-200 rounded-sm space-y-2 text-xs">
                  {paymentData.va_number && (
                    <div className="flex items-center justify-between gap-3">
                      <div>
                        <span className="text-muted-text block">
                          Virtual Account / Kode Bayar ({paymentData.payment_channel || paymentData.payment_type})
                        </span>
                        <strong className="font-mono text-sm text-ink">{paymentData.va_number}</strong>
                      </div>
                      <button
                        type="button"
                        onClick={() => copyVa(paymentData.va_number)}
                        className="inline-flex items-center gap-1 px-2.5 py-1 bg-neutral-100 hover:bg-neutral-200 rounded-sm text-ink font-semibold"
                      >
                        {copiedVa ? <Check className="w-3.5 h-3.5 text-emerald-600" /> : <Copy className="w-3.5 h-3.5" />}
                        {copiedVa ? 'Tersalin' : 'Salin'}
                      </button>
                    </div>
                  )}
                  {paymentData.qris_info && (
                    <div>
                      <span className="text-muted-text block mb-1">QRIS:</span>
                      {paymentData.qris_info.startsWith('http') ? (
                        <img src={paymentData.qris_info} alt="Kode QRIS" className="w-40 h-40 border border-neutral-200 rounded-sm" />
                      ) : (
                        <code className="block p-2 bg-neutral-50 border border-neutral-200 rounded-sm break-all text-[11px]">
                          {paymentData.qris_info}
                        </code>
                      )}
                    </div>
                  )}
                </div>
              )}
            </div>
          </div>

          <div className="flex flex-wrap sm:flex-col gap-2 flex-shrink-0">
            {paymentConfig?.payment_enabled && (
              <Button
                variant="primary"
                size="sm"
                icon={CreditCard}
                loading={paying}
                onClick={handlePayNow}
              >
                Bayar Sekarang
              </Button>
            )}
            <Button
              variant="outline"
              size="sm"
              icon={RefreshCw}
              loading={syncing}
              onClick={() => syncStatus(false)}
            >
              Cek Status Pembayaran
            </Button>
            {customer && (
              <Button
                variant="outline"
                size="sm"
                icon={XCircle}
                loading={cancelling}
                onClick={handleCancelOrder}
                className="text-red-600 border-red-200 hover:bg-red-50 hover:border-red-300"
              >
                Batalkan Pesanan
              </Button>
            )}
          </div>
        </div>
      </div>
    );
  }

  return null;
}
