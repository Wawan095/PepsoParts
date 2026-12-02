let snapLoadPromise = null;

export function loadSnapScript(snapJsUrl, clientKey) {
  if (typeof window !== 'undefined' && window.snap) {
    return Promise.resolve(window.snap);
  }

  if (snapLoadPromise) {
    return snapLoadPromise;
  }

  if (!snapJsUrl || !clientKey) {
    return Promise.reject(new Error('Konfigurasi Midtrans Snap belum tersedia.'));
  }

  snapLoadPromise = new Promise((resolve, reject) => {
    const existing = document.querySelector('script[data-pepso-snap="true"]');
    if (existing) {
      existing.addEventListener('load', () => resolve(window.snap));
      existing.addEventListener('error', () => {
        snapLoadPromise = null;
        reject(new Error('Gagal memuat skrip pembayaran Midtrans Snap.'));
      });
      return;
    }

    const script = document.createElement('script');
    script.src = snapJsUrl;
    script.setAttribute('data-client-key', clientKey);
    script.setAttribute('data-pepso-snap', 'true');
    script.async = true;

    script.onload = () => {
      if (window.snap) {
        resolve(window.snap);
      } else {
        snapLoadPromise = null;
        reject(new Error('Midtrans Snap gagal diinisialisasi.'));
      }
    };

    script.onerror = () => {
      snapLoadPromise = null;
      reject(new Error('Gagal memuat skrip pembayaran Midtrans Snap. Periksa koneksi internet Anda.'));
    };

    document.head.appendChild(script);
  });

  return snapLoadPromise;
}
