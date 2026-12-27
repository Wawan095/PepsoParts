import React, { useState, useEffect } from 'react';
import {
  BarChart3,
  Download,
  Calendar,
  Package,
  DollarSign,
  CheckCircle,
  XCircle,
  FileSpreadsheet,
} from 'lucide-react';
import { adminGetStockReport, adminGetOrderReport } from '../../api/endpoints';
import { formatRupiah, formatDate } from '../../utils/format';
import { OrderStatusBadge, StatusBadge } from '../../components/ui/Badge';
import Button from '../../components/ui/Button';
import Skeleton from '../../components/ui/Skeleton';

// Pastikan nilai selalu berupa array, supaya .map() tidak membuat halaman crash
const toArray = (v) => {
  if (Array.isArray(v)) return v;
  if (v && typeof v === 'object') {
    for (const k of ['items', 'data', 'products', 'rows', 'list']) {
      if (Array.isArray(v[k])) return v[k];
    }
  }
  return [];
};

export default function ReportsPage() {
  const [activeTab, setActiveTab] = useState('stock'); // 'stock' | 'sales'

  // Stock State
  const [stockData, setStockData] = useState([]);
  const [stockMeta, setStockMeta] = useState({});
  const [stockLoading, setStockLoading] = useState(false);

  // Helper tanggal lokal (YYYY-MM-DD) tanpa pergeseran timezone UTC
  const formatDateInput = (d) => {
    const year = d.getFullYear();
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
  };

  const today = formatDateInput(new Date());
  const firstDayOfMonth = formatDateInput(new Date(new Date().getFullYear(), new Date().getMonth(), 1));

  const [dateFrom, setDateFrom] = useState(firstDayOfMonth);
  const [dateTo, setDateTo] = useState(today);
  const [salesData, setSalesData] = useState(null);
  const [salesLoading, setSalesLoading] = useState(false);

  // Load Stock Report
  const fetchStock = async () => {
    setStockLoading(true);
    try {
      const res = await adminGetStockReport('json');
      const payload = res?.data?.data ? res.data.data : res?.data ? res.data : res;
      if (payload) {
        setStockData(toArray(payload));
        setStockMeta(res?.meta || res?.data?.meta || {});
      } else {
        console.warn('Respons laporan stok tidak dikenali:', res);
        setStockData([]);
      }
    } catch (err) {
      console.error('Fetch stock report error:', err);
    } finally {
      setStockLoading(false);
    }
  };

  // Load Sales Report
  const fetchSales = async () => {
    setSalesLoading(true);
    try {
      const res = await adminGetOrderReport({ date_from: dateFrom, date_to: dateTo });
      let payload = null;
      if (res?.data) {
        payload = res.data.data || res.data;
      } else if (res) {
        payload = res;
      }
      if (payload?.data && (payload.data.summary || payload.data.orders)) {
        payload = payload.data;
      }
      setSalesData(payload);
    } catch (err) {
      console.error('Fetch sales report error:', err);
    } finally {
      setSalesLoading(false);
    }
  };

  useEffect(() => {
    if (activeTab === 'stock') {
      fetchStock();
    } else {
      fetchSales();
    }
  }, [activeTab]);

  const handleExportStockCsv = () => {
    window.open('/api/admin/reports/stock?format=csv', '_blank');
  };

  const handleExportSalesCsv = () => {
    window.open(`/api/admin/reports/orders?date_from=${dateFrom}&date_to=${dateTo}&format=csv`, '_blank');
  };

  const setPresetRange = (type) => {
    const end = formatDateInput(new Date());
    setDateTo(end);

    if (type === 'this_month') {
      setDateFrom(firstDayOfMonth);
    } else if (type === '7_days') {
      const d = new Date();
      d.setDate(d.getDate() - 7);
      setDateFrom(formatDateInput(d));
    } else if (type === '30_days') {
      const d = new Date();
      d.setDate(d.getDate() - 30);
      setDateFrom(formatDateInput(d));
    }
  };

  return (
    <div className="space-y-6">
      {/* Top Header */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl font-bold uppercase tracking-wider text-ink">
            Laporan & Rekapitulasi
          </h1>
          <p className="text-xs text-muted-text mt-0.5">
            Unduh dan pantau laporan nilai stok barang serta omset penjualan berkala
          </p>
        </div>

        {/* Tab Buttons */}
        <div className="flex bg-neutral-200 p-0.5 rounded-sm">
          <button
            type="button"
            onClick={() => setActiveTab('stock')}
            className={`px-4 py-1.5 text-xs font-bold uppercase tracking-wider rounded-sm transition-colors ${
              activeTab === 'stock'
                ? 'bg-white text-ink shadow-sm'
                : 'text-neutral-600 hover:text-ink'
            }`}
          >
            Laporan Stok
          </button>
          <button
            type="button"
            onClick={() => setActiveTab('sales')}
            className={`px-4 py-1.5 text-xs font-bold uppercase tracking-wider rounded-sm transition-colors ${
              activeTab === 'sales'
                ? 'bg-white text-ink shadow-sm'
                : 'text-neutral-600 hover:text-ink'
            }`}
          >
            Laporan Penjualan
          </button>
        </div>
      </div>

      {/* ─── TAB 1: LAPORAN STOK ────────────────────────────────────────────── */}
      {activeTab === 'stock' && (
        <div className="space-y-6">
          {/* Stock Metrics */}
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div className="bg-white border border-neutral-200 rounded-sm p-4 flex items-center justify-between">
              <div>
                <p className="text-xs text-muted-text uppercase font-semibold">Total Jenis Produk</p>
                <p className="font-display text-2xl font-extrabold text-ink mt-0.5">
                  {stockMeta.total_products ?? 0} Jenis
                </p>
              </div>
              <div className="w-10 h-10 bg-brand-light text-brand rounded-sm flex items-center justify-center">
                <Package className="w-5 h-5" />
              </div>
            </div>

            <div className="bg-white border border-neutral-200 rounded-sm p-4 flex items-center justify-between">
              <div>
                <p className="text-xs text-muted-text uppercase font-semibold">Total Nilai Estimasi Stok</p>
                <p className="font-display text-2xl font-extrabold text-brand mt-0.5">
                  {formatRupiah(stockMeta.total_stock_value ?? 0)}
                </p>
              </div>
              <div className="w-10 h-10 bg-emerald-100 text-emerald-600 rounded-sm flex items-center justify-center">
                <DollarSign className="w-5 h-5" />
              </div>
            </div>
          </div>

          {/* Export Action */}
          <div className="flex justify-end">
            <Button
              variant="primary"
              size="sm"
              icon={Download}
              onClick={handleExportStockCsv}
            >
              Export CSV Stok (Excel)
            </Button>
          </div>

          {/* Stock Table */}
          <div className="bg-white border border-neutral-200 rounded-sm overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-left text-xs">
                <thead className="bg-neutral-50 border-b border-neutral-200 font-display uppercase tracking-wider text-neutral-600">
                  <tr>
                    <th className="py-2.5 px-4 font-bold">Kode</th>
                    <th className="py-2.5 px-4 font-bold">Nama Suku Cadang</th>
                    <th className="py-2.5 px-4 font-bold">Kategori</th>
                    <th className="py-2.5 px-4 font-bold text-right">Harga (Rp)</th>
                    <th className="py-2.5 px-4 font-bold text-center">Stok</th>
                    <th className="py-2.5 px-4 font-bold text-center">Status</th>
                    <th className="py-2.5 px-4 font-bold text-right">Nilai Total</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-neutral-100">
                  {stockLoading ? (
                    Array.from({ length: 6 }).map((_, i) => (
                      <tr key={i}>
                        <td colSpan={7} className="p-3">
                          <Skeleton className="h-4 w-full" />
                        </td>
                      </tr>
                    ))
                  ) : toArray(stockData).length === 0 ? (
                    <tr>
                      <td colSpan={7} className="py-8 text-center text-muted-text">
                        Tidak ada data stok.
                      </td>
                    </tr>
                  ) : (
                    toArray(stockData).map((p) => {
                      const totalVal = (Number(p.price) || 0) * (Number(p.stock) || 0);
                      return (
                        <tr key={p.id} className="hover:bg-neutral-50">
                          <td className="py-2.5 px-4 font-mono font-bold text-brand">{p.product_code}</td>
                          <td className="py-2.5 px-4 font-semibold text-ink">{p.name}</td>
                          <td className="py-2.5 px-4 text-muted-text">{p.category || '-'}</td>
                          <td className="py-2.5 px-4 text-right font-mono">{formatRupiah(p.price)}</td>
                          <td className="py-2.5 px-4 text-center font-mono font-bold">{p.stock}</td>
                          <td className="py-2.5 px-4 text-center">
                            <StatusBadge status={p.status} />
                          </td>
                          <td className="py-2.5 px-4 text-right font-mono font-bold text-ink">
                            {formatRupiah(totalVal)}
                          </td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>
          </div>
        </div>
      )}

      {/* ─── TAB 2: LAPORAN PENJUALAN ───────────────────────────────────────── */}
      {activeTab === 'sales' && (
        <div className="space-y-6">
          {/* Date Range Selector */}
          <div className="bg-white border border-neutral-200 rounded-sm p-4 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
            <div className="flex flex-wrap items-center gap-2">
              <span className="text-xs font-bold uppercase text-ink">Periode:</span>
              <input
                type="date"
                value={dateFrom}
                onChange={(e) => setDateFrom(e.target.value)}
                className="text-xs h-8 px-2 border border-neutral-300 rounded-sm"
              />
              <span className="text-xs text-muted-text">s/d</span>
              <input
                type="date"
                value={dateTo}
                onChange={(e) => setDateTo(e.target.value)}
                className="text-xs h-8 px-2 border border-neutral-300 rounded-sm"
              />
              <Button variant="primary" size="xs" onClick={fetchSales}>
                Terapkan
              </Button>
            </div>

            {/* Presets */}
            <div className="flex items-center gap-1.5 text-xs">
              <button
                type="button"
                onClick={() => setPresetRange('this_month')}
                className="px-2 py-1 bg-neutral-100 hover:bg-neutral-200 text-ink rounded-sm font-medium"
              >
                Bulan Ini
              </button>
              <button
                type="button"
                onClick={() => setPresetRange('7_days')}
                className="px-2 py-1 bg-neutral-100 hover:bg-neutral-200 text-ink rounded-sm font-medium"
              >
                7 Hari
              </button>
              <button
                type="button"
                onClick={() => setPresetRange('30_days')}
                className="px-2 py-1 bg-neutral-100 hover:bg-neutral-200 text-ink rounded-sm font-medium"
              >
                30 Hari
              </button>
            </div>
          </div>

          {/* Sales Summary Cards */}
          {salesData && salesData.summary && (
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
              <div className="bg-white border border-neutral-200 rounded-sm p-4">
                <p className="text-[11px] text-muted-text uppercase font-semibold">Omset Barang (Lunas/Aktif)</p>
                <p className="font-display text-2xl font-extrabold text-brand mt-0.5">
                  {formatRupiah(salesData.summary.product_revenue ?? salesData.summary.total_revenue)}
                </p>
                <p className="text-[11px] text-muted-text mt-1">
                  Ongkir: {formatRupiah(salesData.summary.shipping_revenue ?? 0)} · Total: {formatRupiah(salesData.summary.total_revenue)}
                </p>
              </div>

              <div className="bg-white border border-neutral-200 rounded-sm p-4">
                <p className="text-[11px] text-muted-text uppercase font-semibold">Pesanan Sah</p>
                <p className="font-display text-2xl font-extrabold text-ink mt-0.5">
                  {salesData.summary.total_orders}
                </p>
                <p className="text-[11px] text-muted-text mt-1">
                  Belum dibayar: {salesData.summary.unpaid_orders ?? 0}
                </p>
              </div>

              <div className="bg-white border border-neutral-200 rounded-sm p-4">
                <p className="text-[11px] text-muted-text uppercase font-semibold">Pesanan Selesai</p>
                <p className="font-display text-2xl font-extrabold text-emerald-600 mt-0.5">
                  {salesData.summary.completed_orders}
                </p>
              </div>

              <div className="bg-white border border-neutral-200 rounded-sm p-4">
                <p className="text-[11px] text-muted-text uppercase font-semibold">Pesanan Dibatalkan</p>
                <p className="font-display text-2xl font-extrabold text-red-500 mt-0.5">
                  {salesData.summary.cancelled_orders}
                </p>
              </div>
            </div>
          )}

          {/* Export Action */}
          <div className="flex justify-end">
            <Button
              variant="primary"
              size="sm"
              icon={Download}
              onClick={handleExportSalesCsv}
            >
              Export CSV Penjualan (Excel)
            </Button>
          </div>

          {/* Sales by Category & Orders List */}
          <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
            {/* By Category */}
            <div className="bg-white border border-neutral-200 rounded-sm p-4">
              <h3 className="font-display text-sm font-bold uppercase tracking-wider text-ink border-b border-neutral-200 pb-2 mb-3">
                Penjualan per Kategori
              </h3>
              {salesLoading ? (
                <Skeleton className="h-32 w-full" />
              ) : !salesData || toArray(salesData.by_category).length === 0 ? (
                <p className="text-xs text-muted-text py-4 text-center">Belum ada data penjualan.</p>
              ) : (
                <div className="space-y-3">
                  {toArray(salesData.by_category).map((cat, idx) => (
                    <div key={idx} className="text-xs space-y-1">
                      <div className="flex justify-between font-semibold text-ink">
                        <span>{cat.category || 'Tanpa Kategori'}</span>
                        <span className="font-mono">{formatRupiah(cat.revenue)}</span>
                      </div>
                      <div className="flex justify-between text-[11px] text-muted-text">
                        <span>{cat.items_sold} item terjual</span>
                      </div>
                    </div>
                  ))}
                </div>
              )}
            </div>

            {/* Orders in Period with Item Breakdown */}
            <div className="lg:col-span-2 bg-white border border-neutral-200 rounded-sm overflow-hidden">
              <div className="p-4 border-b border-neutral-200 flex items-center justify-between">
                <h3 className="font-display text-sm font-bold uppercase tracking-wider text-ink">
                  Daftar Pesanan & Barang yang Dibeli
                </h3>
                <span className="text-xs text-muted-text">
                  {toArray(salesData?.orders).length} Pesanan
                </span>
              </div>
              <div className="overflow-x-auto">
                <table className="w-full text-left text-xs">
                  <thead className="bg-neutral-50 border-b border-neutral-200 font-display uppercase tracking-wider text-neutral-600">
                    <tr>
                      <th className="py-2.5 px-4 font-bold">Kode / Tanggal</th>
                      <th className="py-2.5 px-4 font-bold">Pelanggan</th>
                      <th className="py-2.5 px-4 font-bold">Barang yang Dibeli</th>
                      <th className="py-2.5 px-4 font-bold text-right">Total</th>
                      <th className="py-2.5 px-4 font-bold text-center">Status</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-neutral-100">
                    {salesLoading ? (
                      Array.from({ length: 4 }).map((_, i) => (
                        <tr key={i}>
                          <td colSpan={5} className="p-3">
                            <Skeleton className="h-4 w-full" />
                          </td>
                        </tr>
                      ))
                    ) : !salesData || toArray(salesData.orders).length === 0 ? (
                      <tr>
                        <td colSpan={5} className="py-8 text-center text-muted-text">
                          Tidak ada pesanan pada rentang tanggal ini.
                        </td>
                      </tr>
                    ) : (
                      toArray(salesData.orders).map((o, idx) => (
                        <tr key={idx} className="hover:bg-neutral-50 align-top">
                          <td className="py-2.5 px-4 font-mono">
                            <span className="font-bold text-ink block">{o.order_code}</span>
                            <span className="text-[10px] text-muted-text">{formatDate(o.created_at)}</span>
                          </td>
                          <td className="py-2.5 px-4">
                            <span className="font-semibold text-ink block">{o.customer_name}</span>
                            {o.customer_whatsapp && (
                              <span className="text-[10px] text-muted-text font-mono">{o.customer_whatsapp}</span>
                            )}
                          </td>
                          <td className="py-2.5 px-4 min-w-[220px]">
                            {o.items && o.items.length > 0 ? (
                              <ul className="space-y-1">
                                {o.items.map((it, itIdx) => (
                                  <li key={itIdx} className="text-[11px] leading-snug">
                                    <span className="font-medium text-ink">
                                      {it.product_name}
                                      {it.variant_name ? ` (${it.variant_name})` : ''}
                                    </span>
                                    <span className="text-muted-text font-mono ml-1.5">
                                      x{it.quantity} ({formatRupiah(it.unit_price)})
                                    </span>
                                  </li>
                                ))}
                              </ul>
                            ) : (
                              <span className="text-muted-text text-[11px] italic">
                                {o.items_count || 0} item
                              </span>
                            )}
                          </td>
                          <td className="py-2.5 px-4 text-right font-mono font-bold text-ink whitespace-nowrap">
                            {formatRupiah(o.total_amount)}
                          </td>
                          <td className="py-2.5 px-4 text-center whitespace-nowrap">
                            <OrderStatusBadge status={o.status} />
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          </div>

          {/* Rincian Barang Terjual (Summary per Part) */}
          <div className="bg-white border border-neutral-200 rounded-sm overflow-hidden">
            <div className="p-4 border-b border-neutral-200 flex items-center justify-between">
              <div>
                <h3 className="font-display text-sm font-bold uppercase tracking-wider text-ink">
                  Rincian Total Barang Terjual
                </h3>
                <p className="text-xs text-muted-text mt-0.5">
                  Rekapitulasi kuantitas barang yang terjual dari transaksi yang aktif dalam periode terpilih
                </p>
              </div>
            </div>
            <div className="overflow-x-auto">
              <table className="w-full text-left text-xs">
                <thead className="bg-neutral-50 border-b border-neutral-200 font-display uppercase tracking-wider text-neutral-600">
                  <tr>
                    <th className="py-2.5 px-4 font-bold">Kode Part</th>
                    <th className="py-2.5 px-4 font-bold">Nama Produk Suku Cadang</th>
                    <th className="py-2.5 px-4 font-bold">Varian</th>
                    <th className="py-2.5 px-4 font-bold text-center">Jumlah Terjual</th>
                    <th className="py-2.5 px-4 font-bold text-right">Total Omzet</th>
                    <th className="py-2.5 px-4 font-bold text-center">Transaksi</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-neutral-100">
                  {salesLoading ? (
                    Array.from({ length: 3 }).map((_, i) => (
                      <tr key={i}>
                        <td colSpan={6} className="p-3">
                          <Skeleton className="h-4 w-full" />
                        </td>
                      </tr>
                    ))
                  ) : !salesData || toArray(salesData.items_sold).length === 0 ? (
                    <tr>
                      <td colSpan={6} className="py-8 text-center text-muted-text">
                        Belum ada data barang terjual pada rentang tanggal ini.
                      </td>
                    </tr>
                  ) : (
                    toArray(salesData.items_sold).map((it, idx) => (
                      <tr key={idx} className="hover:bg-neutral-50">
                        <td className="py-2.5 px-4 font-mono font-bold text-brand">{it.product_code || '-'}</td>
                        <td className="py-2.5 px-4 font-semibold text-ink">{it.product_name}</td>
                        <td className="py-2.5 px-4 text-muted-text">{it.variant_name || '-'}</td>
                        <td className="py-2.5 px-4 text-center font-mono font-bold text-ink">
                          {it.quantity_sold} unit
                        </td>
                        <td className="py-2.5 px-4 text-right font-mono font-bold text-ink">
                          {formatRupiah(it.total_revenue)}
                        </td>
                        <td className="py-2.5 px-4 text-center font-mono text-muted-text">
                          {it.order_count}x pesanan
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}