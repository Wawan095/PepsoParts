import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
  ArrowRight,
  Bike,
  CheckCircle2,
  Cog,
  Disc,
  ShieldCheck,
  Sparkles,
  Wrench,
  Zap,
  Layers,
  Package,
} from 'lucide-react';
import { getProducts } from '../../api/endpoints';
import { formatRupiah } from '../../utils/format';
import Button from '../../components/ui/Button';

const SPARE_PART_CATEGORIES = [
  {
    title: 'Mesin & Super KIPS',
    icon: Cog,
    desc: 'Blok silinder (1855 / 1878), head silinder, katup & mekanisme Super KIPS, karburator PWL/VM/PWK, kruk as, hingga bak kopling.',
  },
  {
    title: 'Kelistrikan',
    icon: Zap,
    desc: 'CDI original, koil pengapian, spul & magnet, kiprok/regulator, kabel bodi utuh, serta saklar stang kanan-kiri.',
  },
  {
    title: 'Bodi & Fairing',
    icon: Layers,
    desc: 'Tangki bensin, fairing set Ninja RR, batok lampu, spakbor depan-belakang, jok, dan panel bodi copotan mulus.',
  },
  {
    title: 'Kaki-Kaki & Rem',
    icon: Disc,
    desc: 'Velg racing original, shockbreaker depan/monoshock, swing arm, kaliper, master rem, dan piringan cakram.',
  },
  {
    title: 'Knalpot & Aksesoris',
    icon: Wrench,
    desc: 'Knalpot standar/perut original, silencer, speedometer, stang jepit, spion, footstep, dan kelengkapan kokpit.',
  },
];

const NINJA_MODELS = [
  {
    name: 'Kawasaki Ninja 150 R',
    tag: '2-Tak Naked / Sport',
    desc: 'Kompatibel untuk Ninja R generasi awal hingga akhir (lampu bulat maupun barong), mencakup part mesin, rangka, kelistrikan, dan bodi.',
  },
  {
    name: 'Kawasaki Ninja 150 RR',
    tag: '2-Tak Full Fairing',
    desc: 'Tersedia part copotan untuk Ninja RR Old (CBU/CKD blok 1855) maupun RR New (blok 1878), termasuk fairing, speedometer, dan kaki-kaki.',
  },
  {
    name: 'Kawasaki Ninja 150 SS',
    tag: '2-Tak Street Sport',
    desc: 'Suku cadang original copotan untuk seri Ninja SS lampu bulat, mulai dari sektor pengapian, karburator, hingga bodi dan aksesoris.',
  },
];

function resolveImg(path) {
  if (!path) return null;
  if (path.startsWith('http://') || path.startsWith('https://')) return path;
  return path.startsWith('/') ? path : `/${path}`;
}

const HERO_MOTOR_IMAGES = [
  { src: '/images/ninja-rr-1.jpg', label: 'Kawasaki Ninja 150 RR' },
  { src: '/images/ninja-rr-2.jpg', label: 'Kawasaki Ninja 150 RR Classic' },
  { src: '/images/ninja-rr-3.jpg', label: 'Kawasaki Ninja 150 RR New' },
];

export default function LandingPage() {
  const [featuredProducts, setFeaturedProducts] = useState([]);
  const [heroIndex, setHeroIndex] = useState(0);

  useEffect(() => {
    const timer = setInterval(() => {
      setHeroIndex((prev) => (prev + 1) % HERO_MOTOR_IMAGES.length);
    }, 2500);
    return () => clearInterval(timer);
  }, []);

  useEffect(() => {
    getProducts({ per_page: 6 })
      .then((res) => {
        const list = res?.data || [];
        if (Array.isArray(list)) {
          setFeaturedProducts(list);
        }
      })
      .catch(() => {});
  }, []);

  return (
    <div className="bg-white text-ink">
      {/* Hero Section dengan Background Slideshow Motor Ninja 2-Tak */}
      <section className="relative bg-neutral-950 text-white border-b border-neutral-800 overflow-hidden">
        {/* Background Slideshow Layer (Tablet & Desktop) */}
        <div className="hidden md:block absolute inset-0 z-0">
          {HERO_MOTOR_IMAGES.map((img, idx) => {
            const isActive = idx === heroIndex;
            return (
              <img
                key={img.src}
                src={img.src}
                alt={img.label}
                className={`absolute inset-0 w-full h-full object-cover object-center transition-all duration-1000 ease-in-out ${
                  isActive ? 'opacity-100 scale-100' : 'opacity-0 scale-105 pointer-events-none'
                }`}
              />
            );
          })}
          {/* Dark Gradient Overlay agar teks tetap tajam & mudah dibaca */}
          <div className="absolute inset-0 bg-gradient-to-r from-neutral-950/95 via-neutral-950/75 to-neutral-950/40" />
          <div className="absolute inset-0 bg-gradient-to-t from-neutral-950/80 via-transparent to-neutral-950/30" />
        </div>

        {/* Slideshow Utuh Tanpa Terpotong untuk Semua Ukuran HP */}
        <div className="md:hidden relative w-full aspect-[16/10] bg-neutral-950 overflow-hidden">
          {HERO_MOTOR_IMAGES.map((img, idx) => {
            const isActive = idx === heroIndex;
            return (
              <img
                key={`mobile-${img.src}`}
                src={img.src}
                alt={img.label}
                className={`absolute inset-0 w-full h-full object-contain object-center transition-all duration-1000 ease-in-out ${
                  isActive ? 'opacity-100 scale-100' : 'opacity-0 scale-95 pointer-events-none'
                }`}
              />
            );
          })}
          <div className="absolute inset-x-0 bottom-0 h-12 bg-gradient-to-t from-neutral-950 to-transparent pointer-events-none" />
        </div>

        <div className="relative z-10 max-w-7xl mx-auto px-4 sm:px-6 pt-6 pb-12 md:py-24">
          <div className="max-w-2xl space-y-5">
            <div className="inline-flex items-center gap-2 px-3 py-1 bg-brand/20 border border-brand/50 rounded-sm text-brand text-xs font-display font-bold uppercase tracking-widest backdrop-blur-xs">
              <Sparkles className="w-3.5 h-3.5" />
              Spesialis Copotan Original Kawasaki Ninja 2-Tak
            </div>

            <h1 className="font-display text-3xl sm:text-5xl font-extrabold uppercase tracking-wide leading-tight drop-shadow-sm">
              PEPSO PARTS — Sparepart Bekas Original Terverifikasi
            </h1>

            <p className="text-sm sm:text-base text-neutral-200 leading-relaxed">
              PEPSO PARTS adalah toko spesialis suku cadang bekas copotan original (Kawasaki Genuine Parts) yang berlokasi di{' '}
              <strong className="text-white">Kota Bekasi</strong>. Kami hadir untuk membantu para penghobi dan pemilik Kawasaki Ninja 2-Tak mendapatkan part original berkualitas dengan pengecekan kondisi fisik yang jujur, transparan, dan siap pakai.
            </p>

            <div className="flex flex-wrap items-center gap-3 pt-2">
              <Link to="/katalog">
                <Button variant="primary" size="lg" icon={ArrowRight}>
                  Lihat Katalog Sparepart
                </Button>
              </Link>
              <Link to="/tentang">
                <Button variant="outline" size="lg" className="border-white/30 bg-black/30 text-white hover:bg-neutral-800">
                  Tentang Usaha Kami
                </Button>
              </Link>
            </div>
          </div>

          {/* Indikator Slide di Pojok Kanan Bawah */}
          <div className="mt-10 flex items-center justify-between border-t border-white/10 pt-4">
            <span className="text-[11px] font-display font-bold uppercase tracking-widest text-neutral-300">
              {HERO_MOTOR_IMAGES[heroIndex].label}
            </span>
            <div className="flex items-center gap-2">
              {HERO_MOTOR_IMAGES.map((img, idx) => (
                <button
                  key={img.src}
                  type="button"
                  aria-label={`Tampilkan ${img.label}`}
                  onClick={() => setHeroIndex(idx)}
                  className={`h-1.5 rounded-full transition-all duration-300 ${
                    idx === heroIndex ? 'w-6 bg-brand' : 'w-2 bg-white/40 hover:bg-white/75'
                  }`}
                />
              ))}
            </div>
          </div>
        </div>
      </section>

      {/* Penjelasan Usaha & Keunggulan */}
      <section className="max-w-7xl mx-auto px-4 sm:px-6 py-12 sm:py-16">
        <div className="mb-8">
          <span className="text-xs font-display font-bold uppercase tracking-widest text-brand">
            Mengapa PEPSO PARTS
          </span>
          <h2 className="font-display text-2xl sm:text-3xl font-extrabold uppercase tracking-wide text-ink mt-1">
            Kejujuran Kondisi & Keaslian Part
          </h2>
        </div>

        <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
          <div className="p-6 bg-neutral-50 border border-neutral-200 rounded-sm space-y-2.5">
            <ShieldCheck className="w-6 h-6 text-brand" />
            <h3 className="font-display text-lg font-bold uppercase text-ink">100% Copotan Original</h3>
            <p className="text-xs sm:text-sm text-muted-text leading-relaxed">
              Seluruh part berasal dari copotan unit original Kawasaki (bukan barang imitasi/KW), menjaga performa dan keawetan mesin 2-Tak Anda.
            </p>
          </div>

          <div className="p-6 bg-neutral-50 border border-neutral-200 rounded-sm space-y-2.5">
            <CheckCircle2 className="w-6 h-6 text-brand" />
            <h3 className="font-display text-lg font-bold uppercase text-ink">Inspeksi & Grade Riil</h3>
            <p className="text-xs sm:text-sm text-muted-text leading-relaxed">
              Setiap produk diperiksa fisik serta fungsinya dan diberi penilaian kondisi jujur (Mulus, Bagus, Normal, atau Minus) lengkap dengan foto asli.
            </p>
          </div>

          <div className="p-6 bg-neutral-50 border border-neutral-200 rounded-sm space-y-2.5">
            <Bike className="w-6 h-6 text-brand" />
            <h3 className="font-display text-lg font-bold uppercase text-ink">Pengiriman & Ambil di Toko</h3>
            <p className="text-xs sm:text-sm text-muted-text leading-relaxed">
              Mendukung pembayaran online praktis serta pengiriman ekspedisi ke seluruh Indonesia maupun ambil langsung di toko kami di Kota Bekasi.
            </p>
          </div>
        </div>
      </section>

      {/* Etalase Foto Sparepart Terbaru */}
      {featuredProducts.length > 0 && (
        <section className="max-w-7xl mx-auto px-4 sm:px-6 pb-12 sm:pb-16">
          <div className="flex flex-col sm:flex-row sm:items-end justify-between gap-4 mb-6">
            <div>
              <span className="text-xs font-display font-bold uppercase tracking-widest text-brand">
                Stok Pilihan
              </span>
              <h2 className="font-display text-2xl sm:text-3xl font-extrabold uppercase tracking-wide text-ink mt-1">
                Galeri Sparepart Terbaru
              </h2>
            </div>
            <Link to="/katalog" className="text-xs font-display font-bold uppercase tracking-wider text-brand hover:underline inline-flex items-center gap-1">
              Lihat Semua di Katalog <ArrowRight className="w-3.5 h-3.5" />
            </Link>
          </div>

          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4">
            {featuredProducts.map((product) => {
              const imgSrc = resolveImg(product.primary_thumb || product.primary_image);
              return (
                <Link
                  key={product.id}
                  to={`/produk/${product.slug || product.code}`}
                  className="group bg-white border border-neutral-200 hover:border-brand rounded-sm overflow-hidden transition-colors flex flex-col"
                >
                  <div className="aspect-square bg-neutral-100 overflow-hidden">
                    {imgSrc ? (
                      <img
                        src={imgSrc}
                        alt={product.name}
                        className="w-full h-full object-cover group-hover:scale-105 transition-transform duration-300"
                      />
                    ) : (
                      <div className="w-full h-full flex items-center justify-center text-neutral-400">
                        <Package className="w-8 h-8" />
                      </div>
                    )}
                  </div>
                  <div className="p-3 flex-1 flex flex-col justify-between">
                    <p className="text-xs font-bold text-ink line-clamp-2 group-hover:text-brand transition-colors">
                      {product.name}
                    </p>
                    <p className="text-xs font-mono font-bold text-brand mt-2">
                      {formatRupiah(product.price)}
                    </p>
                  </div>
                </Link>
              );
            })}
          </div>
        </section>
      )}

      {/* Jenis-Jenis Sparepart yang Dijual */}
      <section className="bg-neutral-50 border-y border-neutral-200 py-12 sm:py-16">
        <div className="max-w-7xl mx-auto px-4 sm:px-6">
          <div className="flex flex-col sm:flex-row sm:items-end justify-between gap-4 mb-8">
            <div>
              <span className="text-xs font-display font-bold uppercase tracking-widest text-brand">
                Kategori Suku Cadang
              </span>
              <h2 className="font-display text-2xl sm:text-3xl font-extrabold uppercase tracking-wide text-ink mt-1">
                Jenis Sparepart yang Kami Jual
              </h2>
            </div>
            <Link to="/katalog" className="text-xs font-display font-bold uppercase tracking-wider text-brand hover:underline inline-flex items-center gap-1">
              Buka Semua Katalog <ArrowRight className="w-3.5 h-3.5" />
            </Link>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">
            {SPARE_PART_CATEGORIES.map((cat) => {
              const Icon = cat.icon;
              return (
                <Link
                  key={cat.title}
                  to="/katalog"
                  className="group bg-white border border-neutral-200 hover:border-brand rounded-sm p-5 transition-colors space-y-2.5"
                >
                  <div className="w-10 h-10 rounded-sm bg-brand-light text-brand flex items-center justify-center group-hover:bg-brand group-hover:text-white transition-colors">
                    <Icon className="w-5 h-5" />
                  </div>
                  <h3 className="font-display text-base font-bold uppercase text-ink group-hover:text-brand transition-colors">
                    {cat.title}
                  </h3>
                  <p className="text-xs text-muted-text leading-relaxed">
                    {cat.desc}
                  </p>
                </Link>
              );
            })}
          </div>
        </div>
      </section>

      {/* Motor Kawasaki Ninja 2-Tak yang Didukung */}
      <section className="max-w-7xl mx-auto px-4 sm:px-6 py-12 sm:py-16">
        <div className="mb-8">
          <span className="text-xs font-display font-bold uppercase tracking-widest text-brand">
            Kompatibilitas Unit
          </span>
          <h2 className="font-display text-2xl sm:text-3xl font-extrabold uppercase tracking-wide text-ink mt-1">
            Digunakan Untuk Motor Kawasaki Ninja 2-Tak
          </h2>
          <p className="text-xs sm:text-sm text-muted-text mt-1 max-w-2xl">
            Gunakan fitur <strong>Motor Saya</strong> pada bagian atas website untuk memfilter suku cadang yang sesuai dengan tipe motor Ninja 2-Tak Anda.
          </p>
        </div>

        <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
          {NINJA_MODELS.map((model) => (
            <div key={model.name} className="bg-white border border-neutral-200 rounded-sm p-6 flex flex-col justify-between space-y-4">
              <div className="space-y-2">
                <span className="inline-block px-2 py-0.5 bg-neutral-100 border border-neutral-200 rounded-sm text-[10px] font-display font-bold uppercase tracking-wider text-neutral-700">
                  {model.tag}
                </span>
                <h3 className="font-display text-xl font-extrabold uppercase text-ink">
                  {model.name}
                </h3>
                <p className="text-xs text-muted-text leading-relaxed">
                  {model.desc}
                </p>
              </div>
              <Link
                to="/katalog"
                className="inline-flex items-center gap-1.5 text-xs font-display font-bold uppercase tracking-wider text-brand hover:underline"
              >
                Cari Part {model.name.replace('Kawasaki ', '')} <ArrowRight className="w-3.5 h-3.5" />
              </Link>
            </div>
          ))}
        </div>
      </section>
    </div>
  );
}
