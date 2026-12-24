import React, { useState, useEffect } from 'react';
import { useNavigate, Link } from 'react-router-dom';
import { ArrowLeft, CheckCircle2, ShieldCheck, AlertCircle, ShoppingBag, Truck, MapPin, Search, Loader2 } from 'lucide-react';
import { useCart } from '../../context/CartContext';
import { useToast } from '../../context/ToastContext';
import {
  createOrder,
  validateCart,
  getPaymentConfig,
  payOrder,
  getPublicSettings,
  searchShippingDestinations,
  calculateShippingCost,
} from '../../api/endpoints';
import { loadSnapScript } from '../../utils/midtrans';
import { formatRupiah } from '../../utils/format';
import Button from '../../components/ui/Button';
import Input from '../../components/ui/Input';
import Textarea from '../../components/ui/Textarea';
import { useCustomerAuth } from '../../context/CustomerAuthContext';

export default function CheckoutPage() {
  const { items, totalPrice, totalItems, clearCart } = useCart();
  const { customer, loading: customerLoading } = useCustomerAuth();
  const { success, error: toastError } = useToast();
  const navigate = useNavigate();

  const [formData, setFormData] = useState({
    customer_name: '',
    customer_whatsapp: '',
    customer_address: '',
    customer_note: '',
    website: '', // Honeypot field
  });

  const [fieldErrors, setFieldErrors] = useState({});
  const [submitting, setSubmitting] = useState(false);
  const [validating, setValidating] = useState(false);
  const [stockIssues, setStockIssues] = useState([]);
  const [paymentConfig, setPaymentConfig] = useState(null);
  const [shippingOptions, setShippingOptions] = useState([]);
  const [selectedShippingCode, setSelectedShippingCode] = useState('');
  const [rajaOngkirEnabled, setRajaOngkirEnabled] = useState(false);
  const [destQuery, setDestQuery] = useState('');
  const [destResults, setDestResults] = useState([]);
  const [destSearching, setDestSearching] = useState(false);
  const [selectedDest, setSelectedDest] = useState(null);
  const [shippingLoading, setShippingLoading] = useState(false);
  const [shippingWeightGrams, setShippingWeightGrams] = useState(0);
  const [shippingError, setShippingError] = useState('');

  useEffect(() => {
    getPaymentConfig()
      .then((res) => setPaymentConfig(res?.data?.data || res?.data || null))
      .catch(() => {});
    getPublicSettings()
      .then((res) => {
        const pub = res?.data?.data || res?.data || {};
        const roEnabled = Boolean(pub.rajaongkir_enabled);
        setRajaOngkirEnabled(roEnabled);
        if (!roEnabled) {
          const opts = pub.shipping_options || [];
          if (Array.isArray(opts) && opts.length > 0) {
            setShippingOptions(opts);
            setSelectedShippingCode((prev) => prev || opts[0].code);
          }
        }
      })
      .catch(() => {});
  }, []);

  // Pencarian tujuan RajaOngkir dengan debounce
  useEffect(() => {
    if (!rajaOngkirEnabled) return;
    const q = destQuery.trim();
    if (q.length < 2 || (selectedDest && q === selectedDest.label)) {
      setDestResults([]);
      return;
    }
    const timer = setTimeout(() => {
      setDestSearching(true);
      searchShippingDestinations(q)
        .then((res) => {
          const list = res?.data?.items || res?.data?.data?.items || [];
          setDestResults(Array.isArray(list) ? list : []);
        })
        .catch(() => setDestResults([]))
        .finally(() => setDestSearching(false));
    }, 350);
    return () => clearTimeout(timer);
  }, [destQuery, rajaOngkirEnabled, selectedDest]);

  // Hitung ongkos kirim RajaOngkir saat tujuan atau isi keranjang berubah
  useEffect(() => {
    if (!rajaOngkirEnabled || !selectedDest || items.length === 0) return;
    setShippingLoading(true);
    setShippingError('');
    calculateShippingCost({
      destination_id: selectedDest.id,
      items: items.map((i) => ({ product_id: i.id, qty: i.quantity })),
    })
      .then((res) => {
        const data = res?.data?.data || res?.data || {};
        const opts = Array.isArray(data.options) ? data.options : [];
        setShippingWeightGrams(Number(data.weight_grams || 0));
        setShippingOptions(opts);
        if (opts.length > 0) {
          setSelectedShippingCode(opts[0].code);
        }
        if (data.ok === false && data.error) {
          setShippingError(data.error);
        }
      })
      .catch((err) => {
        setShippingError(err?.message || 'Gagal menghitung ongkos kirim.');
      })
      .finally(() => setShippingLoading(false));
  }, [rajaOngkirEnabled, selectedDest, items]);

  const selectedShipping = shippingOptions.find((o) => o.code === selectedShippingCode) || null;
  const shippingCost = selectedShipping ? Number(selectedShipping.cost || 0) : 0;
  const grandTotal = totalPrice + shippingCost;

  useEffect(() => {
    if (!customerLoading && !customer) {
      navigate('/akun', { replace: true, state: { from: '/checkout' } });
    }
  }, [customer, customerLoading, navigate]);

  useEffect(() => {
    if (!customer) return;
    setFormData((current) => ({
      ...current,
      customer_name: current.customer_name || customer.name || '',
      customer_whatsapp: current.customer_whatsapp || customer.whatsapp || '',
    }));
  }, [customer]);

  // Check cart stock availability on load
  useEffect(() => {
    if (items.length === 0) return;

    let isMounted = true;
    setValidating(true);

    const payload = items.map((i) => ({
      product_id: i.id,
      variant_id: i.variant_id || null,
      quantity: i.quantity,
    }));

    validateCart(payload)
      .then((res) => {
        if (!isMounted) return;
        if (res.data && res.data.items) {
          const issues = res.data.items.filter((item) => !item.valid);
          setStockIssues(issues);
        }
      })
      .catch((err) => {
        console.error('Validation error:', err);
      })
      .finally(() => {
        if (isMounted) setValidating(false);
      });

    return () => {
      isMounted = false;
    };
  }, [items]);

  if (customerLoading || !customer) {
    return <div className="min-h-[50vh] flex items-center justify-center text-sm text-muted-text">Memeriksa akun pelanggan...</div>;
  }

  if (items.length === 0) {
    return (
      <div className="max-w-4xl mx-auto px-4 py-16 text-center">
        <div className="w-16 h-16 mx-auto mb-4 bg-neutral-100 rounded-full flex items-center justify-center text-neutral-400">
          <ShoppingBag className="w-8 h-8" />
        </div>
        <h1 className="font-display text-2xl font-bold uppercase tracking-wide text-ink mb-2">
          Keranjang Kosong
        </h1>
        <p className="text-muted-text text-sm mb-6">
          Tidak ada barang untuk di-checkout. Silakan pilih suku cadang terlebih dahulu.
        </p>
        <Link to="/">
          <Button variant="primary">Katalog Suku Cadang</Button>
        </Link>
      </div>
    );
  }

  const handleChange = (e) => {
    const { name, value } = e.target;
    setFormData((prev) => ({ ...prev, [name]: value }));
    if (fieldErrors[name]) {
      setFieldErrors((prev) => ({ ...prev, [name]: null }));
    }
  };

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (submitting || validating) return;

    // Basic client validation
    const errors = {};
    if (!formData.customer_name.trim()) {
      errors.customer_name = 'Nama lengkap wajib diisi.';
    }
    const wa = formData.customer_whatsapp.replace(/\D/g, '');
    if (!wa) {
      errors.customer_whatsapp = 'Nomor WhatsApp wajib diisi.';
    } else if (wa.length < 9 || wa.length > 15) {
      errors.customer_whatsapp = 'Nomor WhatsApp tidak valid (contoh: 081234567890).';
    }
    if (!formData.customer_address.trim()) {
      errors.customer_address = 'Alamat pengiriman wajib diisi lengkap.';
    }
    if (rajaOngkirEnabled && selectedShippingCode !== 'rajaongkir:pickup' && !selectedDest) {
      errors.shipping_destination = 'Pilih kota/kecamatan tujuan pengiriman terlebih dahulu.';
    }

    if (Object.keys(errors).length > 0) {
      setFieldErrors(errors);
      return;
    }

    setSubmitting(true);

    try {
      // Consolidate any duplicate items by product & variant
      const itemMap = new Map();
      items.forEach((i) => {
        const key = `${i.id}:${i.variant_id || 0}`;
        if (itemMap.has(key)) {
          itemMap.get(key).quantity += Number(i.quantity) || 1;
        } else {
          itemMap.set(key, {
            product_id: i.id,
            variant_id: i.variant_id || null,
            quantity: Number(i.quantity) || 1,
          });
        }
      });

      const payload = {
        customer_name: formData.customer_name.trim(),
        customer_whatsapp: formData.customer_whatsapp.trim(),
        customer_address: formData.customer_address.trim(),
        customer_note: formData.customer_note.trim(),
        shipping_option_code: selectedShippingCode,
        shipping_destination_id: selectedDest ? selectedDest.id : null,
        website: formData.website, // Honeypot
        items: Array.from(itemMap.values()),
      };

      const res = await createOrder(payload);
      const orderData = res?.data?.data || res?.data;

      if (res?.success && orderData?.order_code) {
        const { order_code, public_token, whatsapp_url } = orderData;
        const targetUrl = `/pesanan/${order_code}?token=${encodeURIComponent(public_token)}`;

        if (paymentConfig?.payment_enabled) {
          try {
            const payRes = await payOrder(order_code);
            const payData = payRes?.data?.data || payRes?.data;
            const snapToken = payData?.snap_token;
            if (!snapToken) {
              throw new Error('Token pembayaran tidak diterima dari server.');
            }
            const snap = await loadSnapScript(paymentConfig.snap_js_url, paymentConfig.client_key);
            const goToOrder = () => {
              clearCart();
              navigate(targetUrl, {
                replace: true,
                state: { isNewOrder: true, whatsappUrl: whatsapp_url, fromSnap: true },
              });
            };

            snap.pay(snapToken, {
              onSuccess: goToOrder,
              onPending: goToOrder,
              onError: goToOrder,
              onClose: goToOrder,
            });
            return;
          } catch (payErr) {
            console.error('Midtrans Snap init error:', payErr);
            clearCart();
            toastError(payErr.message || 'Gagal membuka pembayaran Midtrans. Anda dapat melanjutkan pembayaran dari halaman pesanan.');
            navigate(targetUrl, {
              replace: true,
              state: { isNewOrder: true, whatsappUrl: whatsapp_url },
            });
            return;
          }
        }

        clearCart();
        success('Pesanan berhasil dibuat!');
        navigate(targetUrl, {
          replace: true,
          state: { isNewOrder: true, whatsappUrl: whatsapp_url },
        });
      } else {
        toastError(res?.message || res?.data?.message || 'Gagal membuat pesanan.');
      }
    } catch (err) {
      console.error('Order creation error:', err);
      const msg = err.message || 'Terjadi kesalahan saat memproses pesanan.';
      toastError(msg);
      if (err.fields) {
        setFieldErrors(err.fields);
      }
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="max-w-6xl mx-auto px-4 sm:px-6 py-8">
      {/* Back Link */}
      <div className="mb-6">
        <Link
          to="/keranjang"
          className="inline-flex items-center gap-2 text-sm text-muted-text hover:text-brand transition-colors font-medium"
        >
          <ArrowLeft className="w-4 h-4" />
          Kembali ke Keranjang
        </Link>
      </div>

      <h1 className="font-display text-2xl sm:text-3xl font-extrabold uppercase tracking-wide text-ink mb-6">
        Konfirmasi Pemesanan
      </h1>

      {/* Stock warning banner if any item is out of stock */}
      {stockIssues.length > 0 && (
        <div className="mb-6 p-4 bg-amber-50 border border-amber-200 rounded-sm flex items-start gap-3 text-amber-800 text-sm">
          <AlertCircle className="w-5 h-5 flex-shrink-0 text-amber-600 mt-0.5" />
          <div>
            <p className="font-bold">Perhatian Ketersediaan Stok</p>
            <p className="text-xs mt-0.5">
              Beberapa barang di keranjang mengalami perubahan ketersediaan. Silakan periksa kembali keranjang Anda.
            </p>
            <ul className="list-disc list-inside mt-2 text-xs space-y-0.5">
              {stockIssues.map((issue) => (
                <li key={`${issue.product_id}:${issue.variant_id || 0}`}>{issue.error}</li>
              ))}
            </ul>
          </div>
        </div>
      )}

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-8">
        {/* Form Pelanggan */}
        <div className="lg:col-span-2">
          <form onSubmit={handleSubmit} className="bg-white border border-neutral-200 rounded-sm p-6 space-y-5">
            <h2 className="font-display text-lg font-bold uppercase tracking-wide text-ink pb-3 border-b border-neutral-200">
              Data Penerima & Pengiriman
            </h2>

            {/* Honeypot field (hidden from real users) */}
            <div style={{ display: 'none' }}>
              <label htmlFor="website">Website (Leave blank)</label>
              <input
                type="text"
                id="website"
                name="website"
                value={formData.website}
                onChange={handleChange}
                tabIndex={-1}
                autoComplete="off"
              />
            </div>

            {/* Nama Lengkap */}
            <div>
              <Input
                label="Nama Lengkap *"
                name="customer_name"
                placeholder="Contoh: Budi Prasetyo"
                value={formData.customer_name}
                onChange={handleChange}
                error={fieldErrors.customer_name}
                required
              />
            </div>

            {/* Nomor WhatsApp */}
            <div>
              <Input
                label="Nomor WhatsApp (Aktif) *"
                name="customer_whatsapp"
                placeholder="Contoh: 081234567890"
                value={formData.customer_whatsapp}
                onChange={handleChange}
                error={fieldErrors.customer_whatsapp}
                required
              />
              <p className="text-[11px] text-muted-text mt-1">
                Digunakan untuk notifikasi pengiriman dan konfirmasi pesanan.
              </p>
            </div>

            {/* Alamat Pengiriman */}
            <div>
              <Textarea
                label="Alamat Pengiriman Lengkap *"
                name="customer_address"
                rows={3}
                placeholder="Jalan, No. Rumah, RT/RW, Kelurahan, Kecamatan, Kota/Kabupaten, Kode Pos"
                value={formData.customer_address}
                onChange={handleChange}
                error={fieldErrors.customer_address}
                required
              />
            </div>

            {/* Catatan Tambahan */}
            <div>
              <Textarea
                label="Catatan Tambahan (Opsional)"
                name="customer_note"
                rows={2}
                placeholder="Contoh: Titip di pos satpam atau pastikan baut pengikat lengkap ya gan"
                value={formData.customer_note}
                onChange={handleChange}
              />
            </div>

            {/* Layanan / Zona Pengiriman */}
            {rajaOngkirEnabled ? (
              <div className="space-y-3">
                <label className="block text-xs font-bold uppercase tracking-wider text-ink">
                  <span className="inline-flex items-center gap-1.5">
                    <Truck className="w-3.5 h-3.5 text-brand" />
                    Tujuan &amp; Kurir Pengiriman *
                  </span>
                </label>

                <div className="relative">
                  <div className="relative">
                    <Search className="w-4 h-4 text-muted-text absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                    <input
                      type="text"
                      value={destQuery}
                      onChange={(e) => {
                        setDestQuery(e.target.value);
                        if (selectedDest && e.target.value !== selectedDest.label) {
                          setSelectedDest(null);
                          setShippingOptions([]);
                          setSelectedShippingCode('');
                        }
                      }}
                      placeholder="Ketik kecamatan / kota tujuan (mis: Bandung, Surabaya, Bekasi)..."
                      className="w-full pl-9 pr-9 py-2.5 text-xs bg-white border border-neutral-300 rounded-sm focus:outline-none focus:border-brand"
                    />
                    {destSearching && (
                      <Loader2 className="w-4 h-4 text-brand animate-spin absolute right-3 top-1/2 -translate-y-1/2" />
                    )}
                  </div>

                  {destResults.length > 0 && (
                    <div className="absolute z-20 left-0 right-0 mt-1 bg-white border border-neutral-200 rounded-sm shadow-lg max-h-56 overflow-y-auto">
                      {destResults.map((d) => (
                        <button
                          key={d.id}
                          type="button"
                          onClick={() => {
                            setSelectedDest(d);
                            setDestQuery(d.label);
                            setDestResults([]);
                            setFieldErrors((prev) => ({ ...prev, shipping_destination: null }));
                          }}
                          className="w-full text-left px-3 py-2 text-xs hover:bg-brand-light/40 border-b border-neutral-100 last:border-b-0 flex items-start gap-2"
                        >
                          <MapPin className="w-3.5 h-3.5 text-brand shrink-0 mt-0.5" />
                          <span className="text-ink">{d.label}</span>
                        </button>
                      ))}
                    </div>
                  )}
                </div>

                {fieldErrors.shipping_destination && (
                  <p className="text-xs text-red-600">{fieldErrors.shipping_destination}</p>
                )}

                {selectedDest && (
                  <div className="text-[11px] text-muted-text flex items-center justify-between bg-neutral-50 px-3 py-1.5 rounded-sm border border-neutral-200">
                    <span>Dikirim dari <strong>Kota Bekasi</strong> → <strong>{selectedDest.label}</strong></span>
                    {shippingWeightGrams > 0 && (
                      <span className="font-mono">Berat: {(shippingWeightGrams / 1000).toFixed(2)} kg</span>
                    )}
                  </div>
                )}

                {shippingLoading && (
                  <div className="flex items-center gap-2 text-xs text-muted-text py-2">
                    <Loader2 className="w-4 h-4 animate-spin text-brand" />
                    <span>Menghitung tarif kurir JNE, J&amp;T, SiCepat, POS, TIKI...</span>
                  </div>
                )}

                {shippingError && (
                  <p className="text-xs text-amber-700 bg-amber-50 border border-amber-200 px-3 py-2 rounded-sm">
                    {shippingError}
                  </p>
                )}

                {!shippingLoading && shippingOptions.length > 0 && (
                  <div className="space-y-2 max-h-64 overflow-y-auto pr-1">
                    {shippingOptions.map((opt) => {
                      const checked = selectedShippingCode === opt.code;
                      const displayName = opt.label || opt.name;
                      const displayEst = opt.etd || opt.estimate;
                      return (
                        <label
                          key={opt.code}
                          className={`flex items-center justify-between gap-3 p-3 border rounded-sm cursor-pointer transition-colors ${
                            checked
                              ? 'border-brand bg-brand-light/40'
                              : 'border-neutral-200 hover:border-neutral-300 bg-white'
                          }`}
                        >
                          <div className="flex items-center gap-3 min-w-0">
                            <input
                              type="radio"
                              name="shipping_option_code"
                              value={opt.code}
                              checked={checked}
                              onChange={() => setSelectedShippingCode(opt.code)}
                              className="accent-brand"
                            />
                            <div className="min-w-0">
                              <p className="text-xs font-bold text-ink">{displayName}</p>
                              {displayEst && (
                                <p className="text-[11px] text-muted-text">Estimasi: {displayEst}</p>
                              )}
                            </div>
                          </div>
                          <span className="font-mono text-xs font-bold text-ink whitespace-nowrap">
                            {Number(opt.cost) === 0 ? 'Gratis' : formatRupiah(opt.cost)}
                          </span>
                        </label>
                      );
                    })}
                  </div>
                )}
              </div>
            ) : (
              shippingOptions.length > 0 && (
                <div>
                  <label className="block text-xs font-bold uppercase tracking-wider text-ink mb-2">
                    <span className="inline-flex items-center gap-1.5">
                      <Truck className="w-3.5 h-3.5 text-brand" />
                      Pilih Layanan / Zona Ongkos Kirim *
                    </span>
                  </label>
                  <div className="space-y-2">
                    {shippingOptions.map((opt) => {
                      const checked = selectedShippingCode === opt.code;
                      return (
                        <label
                          key={opt.code}
                          className={`flex items-center justify-between gap-3 p-3 border rounded-sm cursor-pointer transition-colors ${
                            checked
                              ? 'border-brand bg-brand-light/40'
                              : 'border-neutral-200 hover:border-neutral-300 bg-white'
                          }`}
                        >
                          <div className="flex items-center gap-3 min-w-0">
                            <input
                              type="radio"
                              name="shipping_option_code"
                              value={opt.code}
                              checked={checked}
                              onChange={() => setSelectedShippingCode(opt.code)}
                              className="accent-brand"
                            />
                            <div className="min-w-0">
                              <p className="text-xs font-bold text-ink">{opt.name}</p>
                              {opt.estimate && (
                                <p className="text-[11px] text-muted-text">Estimasi: {opt.estimate}</p>
                              )}
                            </div>
                          </div>
                          <span className="font-mono text-xs font-bold text-ink whitespace-nowrap">
                            {Number(opt.cost) === 0 ? 'Gratis' : formatRupiah(opt.cost)}
                          </span>
                        </label>
                      );
                    })}
                  </div>
                </div>
              )
            )}

            <div className="pt-2">
              <Button
                type="submit"
                variant="primary"
                size="lg"
                loading={submitting || validating}
                disabled={stockIssues.length > 0}
                className="w-full justify-center"
              >
                Buat Pesanan & Bayar ({formatRupiah(grandTotal)})
              </Button>
            </div>

            <div className="flex items-center gap-2 text-xs text-muted-text justify-center pt-2">
              <ShieldCheck className="w-4 h-4 text-emerald-600" />
              <span>Transaksi aman & langsung terhubung dengan owner PEPSO PARTS.</span>
            </div>
          </form>
        </div>

        {/* Ringkasan Barang di Sebelah Kanan */}
        <div className="lg:col-span-1">
          <div className="bg-neutral-50 border border-neutral-200 rounded-sm p-5 sticky top-24">
            <h3 className="font-display text-base font-bold uppercase tracking-wide text-ink pb-3 border-b border-neutral-200">
              Daftar Barang ({totalItems})
            </h3>

            <div className="divide-y divide-neutral-200 max-h-80 overflow-y-auto py-2">
              {items.map((item) => (
                <div key={`${item.id}:${item.variant_id || 0}`} className="py-2.5 flex items-center justify-between text-xs gap-3">
                  <div className="min-w-0">
                    <p className="font-bold text-ink truncate">{item.name}</p>
                    {item.variant_name && (
                      <p className="text-brand font-semibold">Varian: {item.variant_name}</p>
                    )}
                    <p className="text-muted-text">
                      {item.quantity} x {formatRupiah(item.price)}
                    </p>
                  </div>
                  <span className="font-mono font-bold text-ink whitespace-nowrap">
                    {formatRupiah(item.price * item.quantity)}
                  </span>
                </div>
              ))}
            </div>

            <div className="pt-4 border-t border-neutral-200 space-y-2 text-sm">
              <div className="flex justify-between text-xs text-neutral-600">
                <span>Subtotal Barang</span>
                <span className="font-mono font-semibold text-ink">{formatRupiah(totalPrice)}</span>
              </div>
              <div className="flex justify-between text-xs text-neutral-600">
                <span className="truncate pr-2">
                  Ongkir {selectedShipping ? `(${selectedShipping.label || selectedShipping.name})` : ''}
                </span>
                <span className="font-mono font-semibold text-ink whitespace-nowrap">
                  {shippingCost === 0 ? 'Gratis' : formatRupiah(shippingCost)}
                </span>
              </div>
              <div className="flex justify-between font-bold text-ink pt-2 border-t border-neutral-300">
                <span>Total Pembayaran</span>
                <span className="font-display text-xl text-brand">{formatRupiah(grandTotal)}</span>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}

