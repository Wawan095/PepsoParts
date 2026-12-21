import React, { useState, useEffect, useCallback, useRef } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Search, SlidersHorizontal, RefreshCw, Sparkles, ChevronDown, ChevronUp } from 'lucide-react';
import ProductCard from '../../components/catalog/ProductCard';
import FilterSheet from '../../components/catalog/FilterSheet';
import { ProductCardSkeleton } from '../../components/ui/Skeleton';
import Button from '../../components/ui/Button';
import AnimatedHeading from '../../components/ui/AnimatedHeading';
import { getProducts, getCategories, getMotorTypes } from '../../api/endpoints';
import { useDebounce } from '../../hooks/useDebounce';
import { useMotor } from '../../context/MotorContext';

const ALL_CATEGORIES = { id: 0, name: 'Semua', slug: '' };

export default function HomePage() {
  const { selectedMotor, motorTypes } = useMotor();
  const [searchParams, setSearchParams] = useSearchParams();

  // Inisialisasi state dari URL params
  const [query, setQuery] = useState(searchParams.get('q') || '');
  const [filters, setFilters] = useState({
    category:     searchParams.get('kategori') || '',
    motor_type:   searchParams.get('motor') || '',
    condition:    searchParams.get('kondisi') || '',
    availability: searchParams.get('status') || '',
    sort:         searchParams.get('urut') || 'default',
  });

  const [products, setProducts] = useState([]);
  const [categories, setCategories] = useState([]);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [loadingMore, setLoadingMore] = useState(false);
  const [error, setError] = useState(null);
  const [filterSheetOpen, setFilterSheetOpen] = useState(false);
  const [showSoldMobile, setShowSoldMobile] = useState(false);

  const debouncedQuery = useDebounce(query, 300);
  const isFirstRender = useRef(true);

  // Muat kategori sekali
  useEffect(() => {
    getCategories()
      .then((res) => setCategories([ALL_CATEGORIES, ...(res?.data || [])]))
      .catch(() => setCategories([ALL_CATEGORIES]));
  }, []);

  // Hitung jumlah filter aktif untuk badge
  const activeFilterCount = [
    filters.motor_type, filters.condition, filters.availability,
  ].filter(Boolean).length;

  // Sinkronisasi state ke URL params
  const syncUrl = useCallback((q, f) => {
    const params = {};
    if (q) params.q = q;
    if (f.category) params.kategori = f.category;
    if (f.motor_type) params.motor = f.motor_type;
    if (f.condition) params.kondisi = f.condition;
    if (f.availability) params.status = f.availability;
    if (f.sort && f.sort !== 'default') params.urut = f.sort;
    setSearchParams(params, { replace: true });
  }, [setSearchParams]);

  // Fetch produk
  const fetchProducts = useCallback(async (currentPage = 1, append = false) => {
    if (currentPage === 1) setLoading(true);
    else setLoadingMore(true);
    setError(null);

    try {
      const params = {
        q:            debouncedQuery,
        category:     filters.category,
        motor_type:   filters.motor_type,
        condition:    filters.condition,
        availability: filters.availability,
        sort:         filters.sort,
        page:         currentPage,
        per_page:     48,
      };
      const res = await getProducts(params);
      const data = res?.data || [];
      const meta = res?.meta || {};

      if (append) {
        setProducts((prev) => [...prev, ...data]);
      } else {
        setProducts(data);
      }
      setTotal(meta.total || 0);
    } catch (err) {
      setError(err.message || 'Gagal memuat produk.');
    } finally {
      setLoading(false);
      setLoadingMore(false);
    }
  }, [debouncedQuery, filters]);

  // Setiap filter/query berubah: reset ke halaman 1
  useEffect(() => {
    if (isFirstRender.current) {
      isFirstRender.current = false;
      fetchProducts(1);
    } else {
      setPage(1);
      fetchProducts(1);
    }
    syncUrl(debouncedQuery, filters);
  }, [debouncedQuery, filters.category, filters.motor_type, filters.condition, filters.availability, filters.sort]);

  const handleLoadMore = () => {
    const nextPage = page + 1;
    setPage(nextPage);
    fetchProducts(nextPage, true);
  };

  const hasMore = products.length < total;
  const availableProducts = products.filter((p) => p.status === 'available' && Number(p.stock) > 0);
  const outOfStockProducts = products.filter((p) => !(p.status === 'available' && Number(p.stock) > 0));
  const forceShowOutOfStock = filters.availability === 'sold';

  return (
    <div className="max-w-7xl mx-auto px-4 sm:px-6 py-6">
      {/* Eyebrow & Judul Hero (Section Katalog) */}
      <div id="katalog" className="scroll-mt-24 mb-6">
        <div className="text-xs font-display uppercase tracking-[0.2em] font-bold text-brand mb-1">
          KATALOG PART
        </div>
        <AnimatedHeading
          as="h1"
          className="text-3xl sm:text-5xl font-extrabold uppercase font-display text-ink tracking-tight"
          text="CARI PART YANG TEPAT"
        />
        <p className="text-xs sm:text-sm text-muted-text mt-1">
          Gunakan kode produk saat menghubungi kami agar tidak tertukar.
        </p>
      </div>

      {/* Search Bar with AI Semantic Tag */}
      <div className="relative mb-4">
        <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-5 h-5 text-neutral-400 pointer-events-none" />
        <input
          type="search"
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder="Cari sparepart (bisa pakai istilah slang seperti 'seher', 'karbu', 'knalpot')..."
          className="w-full pl-10 pr-44 sm:pr-52 py-3 text-base border border-neutral-300 focus:border-brand focus:outline-none focus:ring-1 focus:ring-brand rounded-sm"
        />
        <div className="absolute right-3 top-1/2 -translate-y-1/2 flex items-center gap-2">
          <span className="hidden sm:inline-flex items-center gap-1 text-[10px] bg-brand/10 text-brand px-2 py-0.5 rounded font-mono font-bold uppercase tracking-wider border border-brand/20">
            <Sparkles className="w-2.5 h-2.5 text-brand animate-pulse" />
            AI Search
          </span>
          {!loading && (
            <span className="text-xs text-muted-text font-medium border-l border-neutral-200 pl-2">
              {total} produk
            </span>
          )}
        </div>
      </div>

      {/* Chip Kategori + Tombol Filter */}
      <div className="flex items-center gap-2 mb-6 overflow-x-auto pb-1 scrollbar-hide">
        {categories.map((cat) => (
          <button
            key={cat.id}
            onClick={() => setFilters((prev) => ({ ...prev, category: cat.slug }))}
            className={`flex-shrink-0 px-3 py-1.5 text-xs font-bold font-display uppercase tracking-wider rounded-sm border transition-all ${
              filters.category === cat.slug
                ? 'bg-ink text-white border-ink'
                : 'bg-white text-neutral-600 border-neutral-300 hover:border-brand hover:text-brand'
            }`}
          >
            {cat.name}
          </button>
        ))}

        {/* Tombol Filter Lanjutan */}
        <button
          onClick={() => setFilterSheetOpen(true)}
          className={`flex-shrink-0 flex items-center gap-1.5 px-3 py-1.5 text-xs font-bold font-display uppercase tracking-wider rounded-sm border transition-all ${
            activeFilterCount > 0
              ? 'bg-brand text-white border-brand'
              : 'bg-white text-neutral-600 border-neutral-300 hover:border-brand hover:text-brand'
          }`}
        >
          <SlidersHorizontal className="w-3.5 h-3.5" />
          Filter
          {activeFilterCount > 0 && (
            <span className="px-1.5 py-0.5 bg-white text-brand rounded-full text-[10px] font-extrabold">
              {activeFilterCount}
            </span>
          )}
        </button>
      </div>

      {/* Grid Produk */}
      {loading ? (
        <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-2.5 sm:gap-4">
          {Array.from({ length: 8 }).map((_, i) => (
            <ProductCardSkeleton key={i} />
          ))}
        </div>
      ) : error ? (
        <div className="text-center py-20">
          <div className="text-red-600 font-bold mb-4">{error}</div>
          <Button variant="outline" onClick={() => fetchProducts(1)} icon={RefreshCw}>
            Coba Lagi
          </Button>
        </div>
      ) : products.length === 0 ? (
        <div className="text-center py-20">
          <div className="text-5xl mb-3">🔍</div>
          <div className="font-display font-bold text-xl text-ink uppercase mb-2">
            Produk Tidak Ditemukan
          </div>
          <p className="text-sm text-muted-text mb-4">
            Coba kata kunci lain, atau reset filter pencarian.
          </p>
          <Button
            variant="outline"
            onClick={() => {
              setQuery('');
              setFilters({ category: '', motor_type: '', condition: '', availability: '', sort: 'default' });
            }}
          >
            Reset Filter
          </Button>
        </div>
      ) : (
        <>
          {/* Produk Tersedia */}
          {availableProducts.length > 0 && (
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-2.5 sm:gap-4">
              {availableProducts.map((product, idx) => (
                <ProductCard
                  key={product.id}
                  product={product}
                  myMotorSlug={selectedMotor?.slug}
                  index={idx}
                />
              ))}
            </div>
          )}

          {/* Produk Habis / Terjual (terpisah) */}
          {outOfStockProducts.length > 0 && (
            <div className={availableProducts.length > 0 ? 'mt-8 sm:mt-10' : ''}>
              {/* Tombol Toggle di Handphone (disembunyikan default kecuali filter Habis aktif) */}
              {!forceShowOutOfStock && availableProducts.length > 0 && (
                <div className="md:hidden flex justify-center mb-5">
                  <button
                    type="button"
                    onClick={() => setShowSoldMobile((prev) => !prev)}
                    className="inline-flex items-center gap-1.5 px-5 py-2.5 text-xs font-semibold text-neutral-600 hover:text-ink bg-white border border-neutral-200 hover:border-neutral-300 rounded-full shadow-2xs transition-colors"
                  >
                    <span>
                      {showSoldMobile
                        ? `Sembunyikan produk habis (${outOfStockProducts.length})`
                        : `Lihat produk habis (${outOfStockProducts.length})`}
                    </span>
                    {showSoldMobile ? (
                      <ChevronUp className="w-4 h-4" />
                    ) : (
                      <ChevronDown className="w-4 h-4" />
                    )}
                  </button>
                </div>
              )}

              <div
                className={
                  forceShowOutOfStock || availableProducts.length === 0 || showSoldMobile
                    ? 'block'
                    : 'hidden md:block'
                }
              >
                <div className="flex items-center gap-3 mb-3 sm:mb-4">
                  <h2 className="font-display text-sm sm:text-base font-bold uppercase tracking-widest text-muted-text">
                    HABIS
                  </h2>
                  <span className="text-xs font-mono text-muted-text">
                    ({outOfStockProducts.length})
                  </span>
                  <div className="flex-1 h-px bg-neutral-200" />
                </div>

                <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-2.5 sm:gap-4">
                  {outOfStockProducts.map((product, idx) => (
                    <ProductCard
                      key={product.id}
                      product={product}
                      myMotorSlug={selectedMotor?.slug}
                      index={idx}
                    />
                  ))}
                </div>
              </div>
            </div>
          )}

          {/* Muat Lebih Banyak */}
          {hasMore && (
            <div className="text-center mt-8">
              <Button
                variant="outline"
                onClick={handleLoadMore}
                loading={loadingMore}
                className="min-w-[200px]"
              >
                Muat Lebih Banyak ({products.length} / {total})
              </Button>
            </div>
          )}
        </>
      )}

      {/* Bottom Sheet Filter (Mobile) */}
      {filterSheetOpen && (
        <div className="fixed inset-0 z-50 flex flex-col justify-end lg:justify-center lg:items-end">
          <div
            className="fixed inset-0 bg-black/50"
            onClick={() => setFilterSheetOpen(false)}
          />
          <div className="relative z-10 bg-white lg:w-80 lg:h-full w-full max-h-[90vh] lg:max-h-full flex flex-col shadow-2xl rounded-t-2xl lg:rounded-none">
            <FilterSheet
              filters={filters}
              setFilters={setFilters}
              motorTypes={motorTypes}
              onClose={() => setFilterSheetOpen(false)}
            />
          </div>
        </div>
      )}
    </div>
  );
}
