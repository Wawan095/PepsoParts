<?php
declare(strict_types=1);

namespace Pepso\Services;

use Pepso\Core\Config;

/**
 * Integrasi RajaOngkir (Komerce API V2 - Starter Gratis)
 * Dokumentasi: https://rajaongkir.komerce.id/
 */
class RajaOngkirService
{
    private const BASE_URL = 'https://rajaongkir.komerce.id/api/v1';
    private const PICKUP_CODE = 'rajaongkir:pickup';
    private string $apiKey;
    private string $couriers;
    private ?int $originId;
    private string $cacheDir;

    public function __construct()
    {
        $this->apiKey   = trim((string)Config::get('RAJAONGKIR_API_KEY', ''));
        $this->couriers = trim((string)Config::get('RAJAONGKIR_COURIERS', 'jne:jnt:sicepat:pos:tiki'));
        $originEnv      = trim((string)Config::get('RAJAONGKIR_ORIGIN_ID', ''));
        $this->originId = ($originEnv !== '' && is_numeric($originEnv)) ? (int)$originEnv : null;
        $this->cacheDir = dirname(__DIR__, 2) . '/storage/cache/rajaongkir';
    }

    public function isEnabled(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * Ambil ID kecamatan/kota asal toko (Kota Bekasi).
     * Mengutamakan RAJAONGKIR_ORIGIN_ID dari .env; jika kosong, cari "Bekasi" dan cache hasilnya.
     */
    public function getOriginId(): ?int
    {
        if ($this->originId !== null && $this->originId > 0) {
            return $this->originId;
        }
        if (!$this->isEnabled()) {
            return null;
        }

        $cacheFile = $this->cacheDir . '/origin_bekasi.json';
        if (is_file($cacheFile)) {
            $cached = json_decode((string)file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['id'])) {
                $this->originId = (int)$cached['id'];
                return $this->originId;
            }
        }

        $results = $this->searchDestination('Bekasi', 5);
        if (!empty($results[0]['id'])) {
            $this->originId = (int)$results[0]['id'];
            $this->writeCache($cacheFile, ['id' => $this->originId, 'label' => $results[0]['label'] ?? 'Bekasi']);
            return $this->originId;
        }

        return null;
    }

    /**
     * Cari tujuan domestik (kota/kecamatan/kelurahan) via RajaOngkir Komerce V2.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchDestination(string $search, int $limit = 15): array
    {
        if (!$this->isEnabled()) {
            return [];
        }

        $query = trim($search);
        if (mb_strlen($query) < 2) {
            return [];
        }

        $limit = max(1, min(30, $limit));
        $cacheKey = 'dest_' . md5(mb_strtolower($query) . '_' . $limit) . '.json';
        $cacheFile = $this->cacheDir . '/' . $cacheKey;
        if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < 86400 * 7) {
            $cached = json_decode((string)file_get_contents($cacheFile), true);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $url = self::BASE_URL . '/destination/domestic-destination?' . http_build_query([
            'search' => $query,
            'limit'  => $limit,
            'offset' => 0,
        ]);

        $res = $this->request('GET', $url);
        if (!$res['ok']) {
            return [];
        }

        $rawList = $res['data']['data'] ?? [];
        if (!is_array($rawList)) {
            return [];
        }

        $normalized = [];
        foreach ($rawList as $row) {
            if (!is_array($row) || empty($row['id'])) {
                continue;
            }
            $label = trim((string)($row['label'] ?? ''));
            if ($label === '') {
                $parts = array_filter([
                    $row['subdistrict_name'] ?? '',
                    $row['district_name'] ?? '',
                    $row['city_name'] ?? '',
                    $row['province_name'] ?? '',
                    $row['zip_code'] ?? '',
                ]);
                $label = implode(', ', $parts);
            }
            $normalized[] = [
                'id'               => (int)$row['id'],
                'label'            => $label,
                'province_name'    => (string)($row['province_name'] ?? ''),
                'city_name'        => (string)($row['city_name'] ?? ''),
                'district_name'    => (string)($row['district_name'] ?? ''),
                'subdistrict_name' => (string)($row['subdistrict_name'] ?? ''),
                'zip_code'         => (string)($row['zip_code'] ?? ''),
            ];
        }

        if (!empty($normalized)) {
            $this->writeCache($cacheFile, $normalized);
        }

        return $normalized;
    }

    /**
     * Hitung ongkos kirim domestik dari Bekasi ke destinationId untuk total berat (gram).
     * Selalu menyertakan opsi Ambil Langsung di Toko (Rp0).
     *
     * @return array{ok:bool, error?:string, origin_id?:int, weight_grams:int, options:array<int, array<string, mixed>>}
     */
    public function calculateCost(int $destinationId, int $weightGrams, ?string $couriers = null): array
    {
        $weightGrams = max(100, $weightGrams);

        $pickupOption = [
            'code'        => self::PICKUP_CODE,
            'courier'     => 'PICKUP',
            'service'     => 'Ambil di Toko',
            'label'       => 'Ambil Langsung di Toko / Bengkel (Bekasi)',
            'description' => 'Datang langsung ke bengkel PEPSO PARTS Bekasi',
            'etd'         => 'Ambil sesuai janjian',
            'cost'        => 0,
        ];

        if (!$this->isEnabled()) {
            return [
                'ok'           => false,
                'error'        => 'RAJAONGKIR_API_KEY belum dikonfigurasi.',
                'weight_grams' => $weightGrams,
                'options'      => [$pickupOption],
            ];
        }

        if ($destinationId <= 0) {
            return [
                'ok'           => false,
                'error'        => 'Tujuan pengiriman tidak valid.',
                'weight_grams' => $weightGrams,
                'options'      => [$pickupOption],
            ];
        }

        $originId = $this->getOriginId();
        if ($originId === null) {
            return [
                'ok'           => false,
                'error'        => 'Lokasi asal toko (Bekasi) tidak ditemukan di RajaOngkir.',
                'weight_grams' => $weightGrams,
                'options'      => [$pickupOption],
            ];
        }

        $courierList = trim((string)($couriers ?? $this->couriers));
        if ($courierList === '') {
            $courierList = 'jne:jnt:sicepat:pos:tiki';
        }

        $cacheKey = 'cost_' . md5($originId . '_' . $destinationId . '_' . $weightGrams . '_' . $courierList) . '.json';
        $cacheFile = $this->cacheDir . '/' . $cacheKey;
        if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < 3600) {
            $cached = json_decode((string)file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['options'])) {
                return $cached;
            }
        }

        $res = $this->request('POST', self::BASE_URL . '/calculate/domestic-cost', [
            'origin'      => (string)$originId,
            'destination' => (string)$destinationId,
            'weight'      => (string)$weightGrams,
            'courier'     => $courierList,
        ]);

        if (!$res['ok']) {
            return [
                'ok'           => false,
                'error'        => $res['error'] ?? 'Gagal menghitung ongkos kirim dari RajaOngkir.',
                'origin_id'    => $originId,
                'weight_grams' => $weightGrams,
                'options'      => [$pickupOption],
            ];
        }

        $rawData = $res['data']['data'] ?? [];
        $options = $this->parseCostOptions(is_array($rawData) ? $rawData : []);

        // Urutkan dari ongkir termurah
        usort($options, static fn(array $a, array $b) => $a['cost'] <=> $b['cost']);
        $options[] = $pickupOption;

        $result = [
            'ok'           => true,
            'origin_id'    => $originId,
            'weight_grams' => $weightGrams,
            'options'      => $options,
        ];

        $this->writeCache($cacheFile, $result);
        return $result;
    }

    /**
     * Hitung total berat pesanan (gram) dari daftar item keranjang/order.
     *
     * @param array<int, array<string, mixed>> $items
     */
    public function calculateOrderWeightGrams(array $items): int
    {
        $total = 0;
        foreach ($items as $item) {
            $qty = max(1, (int)($item['qty'] ?? 1));
            $weight = (int)($item['weight_grams'] ?? 500);
            if ($weight <= 0) {
                $weight = 500;
            }
            $total += $weight * $qty;
        }
        return max(100, $total);
    }

    /**
     * Validasi opsi ongkir RajaOngkir di sisi server saat checkout.
     *
     * @return array<string, mixed>|null
     */
    public function resolveShippingOption(string $requestedCode, int $destinationId, int $weightGrams): ?array
    {
        if ($requestedCode === self::PICKUP_CODE) {
            return [
                'code'  => self::PICKUP_CODE,
                'label' => 'Ambil Langsung di Toko / Bengkel (Bekasi)',
                'cost'  => 0,
                'etd'   => 'Ambil sesuai janjian',
            ];
        }

        if ($destinationId <= 0 || !$this->isEnabled()) {
            return null;
        }

        $calc = $this->calculateCost($destinationId, $weightGrams);
        foreach ($calc['options'] as $opt) {
            if (($opt['code'] ?? '') === $requestedCode) {
                return [
                    'code'  => $opt['code'],
                    'label' => $opt['label'],
                    'cost'  => (int)$opt['cost'],
                    'etd'   => (string)($opt['etd'] ?? ''),
                ];
            }
        }

        return null;
    }

    /**
     * Mendukung kedua format respons Komerce V2 (flat array maupun nested courier->costs).
     *
     * @param array<int, mixed> $rawData
     * @return array<int, array<string, mixed>>
     */
    private function parseCostOptions(array $rawData): array
    {
        $options = [];
        $seenCodes = [];

        foreach ($rawData as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            // Format nested: {code, name, costs: [{service, description, cost, etd}]}
            if (isset($entry['costs']) && is_array($entry['costs'])) {
                $courierCode = strtolower(trim((string)($entry['code'] ?? '')));
                $courierName = trim((string)($entry['name'] ?? strtoupper($courierCode)));
                foreach ($entry['costs'] as $c) {
                    if (!is_array($c)) {
                        continue;
                    }
                    $opt = $this->buildOption($courierCode, $courierName, $c);
                    if ($opt !== null && !isset($seenCodes[$opt['code']])) {
                        $seenCodes[$opt['code']] = true;
                        $options[] = $opt;
                    }
                }
                continue;
            }

            // Format flat: {name, code, service, description, cost, etd}
            $courierCode = strtolower(trim((string)($entry['code'] ?? '')));
            $courierName = trim((string)($entry['name'] ?? strtoupper($courierCode)));
            $opt = $this->buildOption($courierCode, $courierName, $entry);
            if ($opt !== null && !isset($seenCodes[$opt['code']])) {
                $seenCodes[$opt['code']] = true;
                $options[] = $opt;
            }
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function buildOption(string $courierCode, string $courierName, array $row): ?array
    {
        $service = trim((string)($row['service'] ?? ''));
        if ($courierCode === '' || $service === '') {
            return null;
        }

        $costVal = $row['cost'] ?? 0;
        if (is_array($costVal)) {
            $costVal = $costVal[0]['value'] ?? ($costVal['value'] ?? 0);
        }
        $cost = max(0, (int)round((float)$costVal));

        $etd = trim((string)($row['etd'] ?? ''));
        if ($etd === '' && is_array($row['cost'] ?? null) && isset($row['cost'][0]['etd'])) {
            $etd = trim((string)$row['cost'][0]['etd']);
        }
        if ($etd !== '') {
            $etd = preg_replace('/\bdays?\b/i', 'hari', $etd);
            if (stripos($etd, 'hari') === false && stripos($etd, 'jam') === false) {
                $etd .= ' hari';
            }
        }

        $safeService = preg_replace('/[^a-z0-9_-]+/', '-', strtolower($service)) ?: 'std';
        $code = 'rajaongkir:' . $courierCode . ':' . $safeService;

        $desc = trim((string)($row['description'] ?? ''));
        $labelCourier = strtoupper($courierCode);
        if ($courierName !== '' && stripos($courierName, $labelCourier) === false) {
            $labelCourier = $courierName;
        }

        return [
            'code'        => $code,
            'courier'     => strtoupper($courierCode),
            'service'     => $service,
            'label'       => trim($labelCourier . ' ' . $service),
            'description' => $desc !== '' ? $desc : 'Layanan reguler ' . $labelCourier,
            'etd'         => $etd !== '' ? $etd : '2-5 hari',
            'cost'        => $cost,
        ];
    }

    /**
     * @param array<string, string>|null $formData
     * @return array{ok:bool, status:int, data:array<string, mixed>, error?:string}
     */
    private function request(string $method, string $url, ?array $formData = null): array
    {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'Ekstensi cURL PHP tidak aktif.'];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'Gagal inisialisasi cURL.'];
        }

        $headers = [
            'key: ' . $this->apiKey,
            'Accept: application/json',
        ];

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($formData ?? []));
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw = curl_exec($ch);
        $curlErr = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            return ['ok' => false, 'status' => $status, 'data' => [], 'error' => 'Koneksi RajaOngkir gagal: ' . $curlErr];
        }

        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'status' => $status, 'data' => [], 'error' => 'Respons RajaOngkir tidak valid.'];
        }

        if ($status >= 400) {
            $msg = $decoded['meta']['message'] ?? $decoded['message'] ?? ('HTTP ' . $status);
            return ['ok' => false, 'status' => $status, 'data' => $decoded, 'error' => (string)$msg];
        }

        return ['ok' => true, 'status' => $status, 'data' => $decoded];
    }

    private function writeCache(string $file, array $data): void
    {
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
        @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE));
    }
}
