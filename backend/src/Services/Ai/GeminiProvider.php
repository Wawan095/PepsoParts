<?php

declare(strict_types=1);

namespace Pepso\Services\Ai;

use Pepso\Core\Config;
use Pepso\Core\Database;
use Pepso\Repositories\ProductRepository;
use PDO;
use RuntimeException;

class GeminiProvider implements AiProviderInterface
{
    private string $apiKey;
    private string $model;
    private MockProvider $fallback;
    private PDO $db;

    public function __construct()
    {
        $this->apiKey   = (string)(Config::get('GEMINI_API_KEY') ?: Config::get('AI_API_KEY', ''));
        $this->model    = (string)(Config::get('AI_MODEL_TEXT') ?: Config::get('GEMINI_MODEL', 'gemini-1.5-flash'));
        $this->fallback = new MockProvider();
        $this->db       = Database::getConnection();
    }

    public function chat(string $message, ?string $myMotorSlug = null, array $history = []): array
    {
        if (empty($this->apiKey)) {
            return $this->fallback->chat($message, $myMotorSlug, $history);
        }

        try {
            $catalogContext = $this->getCatalogContext();
            $addrStmt = $this->db->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('address', 'opening_hours', 'whatsapp_number')");
            $storeSettings = $addrStmt ? ($addrStmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: []) : [];
            $storeAddress = trim((string)($storeSettings['address'] ?? '')) ?: 'Kota Bekasi';
            $openingHours = trim((string)($storeSettings['opening_hours'] ?? '')) ?: 'Senin–Sabtu pukul 09.00 - 17.00 WIB';
            $waRaw = preg_replace('/\D/', '', (string)($storeSettings['whatsapp_number'] ?? '')) ?: '6289523962060';
            $waFormatted = '+' . $waRaw;

            $systemInstruction = "Anda adalah 'Pexo', Asisten AI resmi untuk 'PEPSO PARTS', toko dan bengkel spesialis suku cadang bekas original Kawasaki Ninja 2-Tak (Ninja R, RR, SS) yang berlokasi di {$storeAddress} (Jam buka: {$openingHours}, WhatsApp resmi: {$waFormatted}). " .
                "PENTING: Jika pembeli menanyakan lokasi atau alamat toko/bengkel, jawab bahwa toko berlokasi di {$storeAddress} (bukan Sentul/Bogor). Jika pembeli menanyakan nomor WhatsApp admin/toko, berikan nomor {$waFormatted}. " .
                "Gaya komunikasi Anda: Ramah, santun namun akrab dengan bahasa komunitas pecinta motor Ninja 2-Tak (gunakan sapaan 'Bro' atau 'Mas'), solutif, paham teknis mesin 2-tak (Super KIPS, karburator PWK/PWL, blok silinder 1855/1878, oli samping, knalpot). " .
                "Anda dapat menjawab SEMUA pertanyaan seputar suku cadang, cara perawatan, masalah teknis motor 2-tak, konsultasi pembelian, informasi toko, maupun pertanyaan umum. " .
                "PENTING: Jika pengguna menanyakan ketersediaan atau mencari produk tertentu, Anda WAJIB mencocokkan dengan data katalog di bawah. Jika produk DITEMUKAN di katalog, jawab bahwa produk tersedia dan cantumkan detail produknya (nama, kode, harga, stok). Jika produk TIDAK DITEMUKAN di katalog, jawab dengan jujur bahwa produk tersebut belum tersedia atau tidak ada di katalog saat ini. Jangan mengarang harga atau stok di luar data katalog.\n" .
                "Katalog Produk Ready Saat Ini:\n{$catalogContext}\n\n" .
                "Format output Anda HARUS berupa JSON valid tanpa teks lain di luar kurung kurawal, dengan format:\n" .
                "{\n" .
                '  "text": "Jawaban lengkap, informatif, dan ramah Anda", ' . "\n" .
                '  "suggested_product_ids": [1, 2], ' . "\n" .
                '  "quick_replies": ["pertanyaan singkat 1", "pertanyaan singkat 2", "pertanyaan singkat 3"], ' . "\n" .
                '  "fallback_to_whatsapp": false ' . "\n" .
                "}";

            $contents = [];
            foreach ($history as $h) {
                $role = ($h['role'] ?? 'user') === 'user' ? 'user' : 'model';
                $contents[] = [
                    'role'  => $role,
                    'parts' => [['text' => (string)($h['text'] ?? '')]]
                ];
            }

            $userPrompt = $message;
            if ($myMotorSlug) {
                $userPrompt .= " (Pengguna mengendarai motor: {$myMotorSlug})";
            }

            $contents[] = [
                'role'  => 'user',
                'parts' => [['text' => $userPrompt]]
            ];

            $response = $this->callGeminiApi($contents, $systemInstruction, jsonMode: true);
            
            // Clean markdown blocks if present
            $cleaned = trim($response);
            if (str_starts_with($cleaned, '```')) {
                $cleaned = preg_replace('/^```(?:json)?\s*/i', '', $cleaned);
                $cleaned = preg_replace('/\s*```$/', '', $cleaned);
                $cleaned = trim($cleaned);
            }

            $parsed = json_decode($cleaned, true);

            if (!is_array($parsed) || empty($parsed['text'])) {
                return $this->fallback->chat($message, $myMotorSlug, $history);
            }

            // Fetch suggested products by IDs
            $suggestedProducts = [];
            if (!empty($parsed['suggested_product_ids']) && is_array($parsed['suggested_product_ids'])) {
                $ids = array_map('intval', array_filter($parsed['suggested_product_ids'], 'is_numeric'));
                if (!empty($ids)) {
                    $placeholders = implode(',', array_fill(0, count($ids), '?'));
                    $stmt = $this->db->prepare(
                        "SELECT p.id, p.code, p.name, p.slug, p.price, p.stock,
                                (SELECT thumb_path FROM product_images WHERE product_id = p.id AND is_primary = 1 LIMIT 1) as primary_image
                         FROM products p
                         WHERE p.id IN ({$placeholders}) AND p.deleted_at IS NULL"
                    );
                    $stmt->execute($ids);
                    $suggestedProducts = $stmt->fetchAll(PDO::FETCH_ASSOC);
                }
            }

            return [
                'text'                 => $parsed['text'],
                'suggested_products'   => $suggestedProducts,
                'quick_replies'        => $parsed['quick_replies'] ?? ['Konsultasi via WhatsApp', 'Cek Blok Seher', 'Cek Knalpot'],
                'fallback_to_whatsapp' => (bool)($parsed['fallback_to_whatsapp'] ?? false),
            ];
        } catch (\Throwable $e) {
            error_log("GeminiProvider::chat error: " . $e->getMessage());
            return $this->fallback->chat($message, $myMotorSlug, $history);
        }
    }

    public function search(string $query, ?string $motorType = null): array
    {
        if (empty($this->apiKey)) {
            return $this->fallback->search($query, $motorType);
        }

        try {
            $systemInstruction = "Anda adalah modul 'AI Semantic Search' bertenaga Google Gemini 1.5 Flash untuk katalog toko suku cadang original Kawasaki Ninja 2-Tak 'PEPSO PARTS'. " .
                "Tugas Anda: Menganalisis kata kunci pencarian dari pengguna (termasuk bahasa gaul/slang komunitas 2-tak seperti 'seher', 'olsam', 'karbu', 'telo', 'ob', 'kips', varian Ninja R/RR/SS). " .
                "Kembalikan JSON dengan format:\n" .
                "{\n" .
                '  "normalized_keyword": "istilah pencarian baku yang paling cocok untuk query database SQL LIKE", ' . "\n" .
                '  "detected_motor": "ninja-r|ninja-rr|ninja-ss|null", ' . "\n" .
                '  "explanation": "Penjelasan singkat cerdas 1-2 kalimat kepada pembeli mengenai hasil analisis AI untuk part tersebut"' . "\n" .
                "}";

            $prompt = "Query pencarian pengguna: \"{$query}\"" . ($motorType ? " (Target tipe motor: {$motorType})" : "");
            $contents = [
                ['role' => 'user', 'parts' => [['text' => $prompt]]]
            ];

            $response = $this->callGeminiApi($contents, $systemInstruction, jsonMode: true);
            $parsed = json_decode(trim($response), true);

            $keyword = !empty($parsed['normalized_keyword']) ? (string)$parsed['normalized_keyword'] : $query;
            $effectiveMotor = !empty($parsed['detected_motor']) && $parsed['detected_motor'] !== 'null' ? (string)$parsed['detected_motor'] : $motorType;

            $productRepo = new ProductRepository();
            $results = $productRepo->search([
                'q'          => $keyword,
                'motor_type' => $effectiveMotor,
                'per_page'   => 8,
            ]);

            $products = $results['data'] ?? [];
            if (empty($products) && $keyword !== $query) {
                // Retry with original query if normalized yielded 0 results
                $results = $productRepo->search([
                    'q'          => $query,
                    'motor_type' => $effectiveMotor,
                    'per_page'   => 8,
                ]);
                $products = $results['data'] ?? [];
            }

            return [
                'intent'            => 'catalog_search',
                'detected_category' => null,
                'detected_motor'    => $effectiveMotor,
                'products'          => array_map(function ($p) {
                    return [
                        'id'            => $p['id'],
                        'code'          => $p['code'],
                        'name'          => $p['name'],
                        'slug'          => $p['slug'],
                        'price'         => (float)$p['price'],
                        'stock'         => (int)$p['stock'],
                        'status'        => $p['status'],
                        'condition'     => $p['condition_grade'] ?? 'good',
                        'primary_image' => $p['primary_thumb_path'] ?? $p['primary_image_path'] ?? null,
                    ];
                }, $products),
                'explanation'       => !empty($parsed['explanation'])
                    ? $parsed['explanation']
                    : (count($products) > 0
                        ? "Ditemukan " . count($products) . " sparepart sesuai analisis AI Gemini 1.5 Flash untuk '{$query}'."
                        : "Tidak ada produk yang persis cocok dengan kata kunci '{$query}'.")
            ];
        } catch (\Throwable $e) {
            error_log("GeminiProvider::search error: " . $e->getMessage());
            return $this->fallback->search($query, $motorType);
        }
    }

    public function compatibility(int $productId, string $motorSlug): array
    {
        if (empty($this->apiKey)) {
            return $this->fallback->compatibility($productId, $motorSlug);
        }

        try {
            $productRepo = new ProductRepository();
            $product = $productRepo->findById($productId);
            if (!$product) {
                return $this->fallback->compatibility($productId, $motorSlug);
            }

            // Get standard database compatibility
            $stmt = $this->db->prepare(
                "SELECT mt.id, mt.name, mt.slug, pmt.is_primary
                 FROM product_motor_types pmt
                 JOIN motor_types mt ON mt.id = pmt.motor_type_id
                 WHERE pmt.product_id = ?"
            );
            $stmt->execute([$productId]);
            $compatibles = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $matched = false;
            $supportedMotorNames = [];
            foreach ($compatibles as $c) {
                $supportedMotorNames[] = $c['name'];
                if ($c['slug'] === $motorSlug) {
                    $matched = true;
                }
            }

            $motorNameTarget = match ($motorSlug) {
                'ninja-rr' => 'Kawasaki Ninja 150 RR',
                'ninja-r'  => 'Kawasaki Ninja 150 R',
                'ninja-ss' => 'Kawasaki Ninja 150 SS',
                default    => strtoupper($motorSlug),
            };

            $systemInstruction = "Anda adalah konsultan mekanik ahli spesialis mesin 2-tak Kawasaki Ninja 150 (R, RR, SS) dari 'PEPSO PARTS' bertenaga Google Gemini 1.5 Flash. " .
                "Tugas Anda: Memberikan verifikasi kecocokan teknis (Plug & Play / butuh modifikasi / tidak cocok) antara suku cadang dan tipe motor pengguna. " .
                "Format output Anda HARUS berupa JSON valid:\n" .
                "{\n" .
                '  "compatible": true, ' . "\n" .
                '  "explanation": "Penjelasan mekanik teknis yang meyakinkan, akurat, dan jelas tentang kecocokan part ini di motor target", ' . "\n" .
                '  "notes": "Catatan mekanik penting saat pemasangan (contoh: PNP tanpa ubahan / perlu ganti kabel gas / perlu penyesuaian breket knalpot)"' . "\n" .
                "}";

            $prompt = "Data Produk:\n" .
                "- Nama: {$product['name']} (Kode: {$product['code']})\n" .
                "- Kategori: " . ($product['category_name'] ?? 'Sparepart') . "\n" .
                "- Basis Data Motor Cocok: " . (empty($supportedMotorNames) ? 'Semua varian Ninja 150' : implode(', ', $supportedMotorNames)) . "\n" .
                "- Catatan Kompatibilitas Bawaan: " . ($product['compat_notes'] ?: 'Tidak ada') . "\n\n" .
                "Target Motor Pengguna: {$motorNameTarget} (Slug: {$motorSlug})\n" .
                "Status Database Awal: " . ($matched ? "Tercatat Cocok" : "Tidak Tercatat Cocok") . "\n\n" .
                "Berikan analisis teknis kecocokan pemasangan part ini pada {$motorNameTarget}.";

            $contents = [
                ['role' => 'user', 'parts' => [['text' => $prompt]]]
            ];

            $response = $this->callGeminiApi($contents, $systemInstruction, jsonMode: true);
            $parsed = json_decode(trim($response), true);

            if (!is_array($parsed) || !isset($parsed['explanation'])) {
                return $this->fallback->compatibility($productId, $motorSlug);
            }

            return [
                'compatible'   => (bool)($parsed['compatible'] ?? $matched),
                'product_name' => $product['name'],
                'motor_name'   => $motorNameTarget,
                'explanation'  => $parsed['explanation'],
                'notes'        => $parsed['notes'] ?? ($product['compat_notes'] ?: 'Pemasangan PNP.'),
            ];
        } catch (\Throwable $e) {
            error_log("GeminiProvider::compatibility error: " . $e->getMessage());
            return $this->fallback->compatibility($productId, $motorSlug);
        }
    }

    public function describeProduct(array $imagePaths, ?string $notes = null, ?string $categoryName = null, ?string $productName = null): string
    {
        if (empty($this->apiKey)) {
            return $this->fallback->describeProduct($imagePaths, $notes, $categoryName, $productName);
        }

        try {
            $cat = $categoryName ?: 'Sparepart Kawasaki Ninja 2-Tak';
            $title = $productName ?: ($cat . ' Original');
            $prompt = "Buatkan deskripsi produk penjualan suku cadang motor bekas original untuk toko online 'PEPSO PARTS' di Sentul, Bogor.\n\n" .
                      "Nama Produk: {$title}\n" .
                      "Kategori: {$cat}\n" .
                      "Catatan Kondisi Fisik: " . ($notes ?: 'Original copotan normal mulus, drat dan sirip aman') . "\n\n" .
                      "Instruksi Penulisan:\n" .
                      "1. Tulis dalam Bahasa Indonesia yang profesional, jujur, meyakinkan para penghobi motor Ninja 2-Tak.\n" .
                      "2. Susun dengan format rapi (Pembuka, Poin Keaslian OEM, Kondisi Fisik & Drat, Jaminan PNP, dan Himbauan Checkout).\n" .
                      "3. Berikan penekanan bahwa barang copotan stoknya sangat terbatas.";

            $contents = [
                [
                    'role'  => 'user',
                    'parts' => [['text' => $prompt]]
                ]
            ];

            $response = $this->callGeminiApi($contents, jsonMode: false);
            return trim($response);
        } catch (\Throwable $e) {
            error_log("GeminiProvider::describeProduct error: " . $e->getMessage());
            return $this->fallback->describeProduct($imagePaths, $notes, $categoryName, $productName);
        }
    }

    private function callGeminiApi(array $contents, ?string $systemInstruction = null, bool $jsonMode = false): string
    {
        // Daftar model Flash prioritas (mulai dari model yang dikonfigurasi, lalu fallback otomatis jika 404/503 dari Google)
        $modelsToTry = array_unique([
            $this->model,
            'gemini-3.5-flash-lite',
            'gemini-3.5-flash',
            'gemini-flash-lite-latest',
            'gemini-flash-latest',
            'gemini-1.5-flash',
        ]);

        $lastError = '';

        foreach ($modelsToTry as $targetModel) {
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$targetModel}:generateContent?key={$this->apiKey}";

            $payload = [
                'contents' => $contents,
                'generationConfig' => [
                    'temperature'     => 0.5,
                    'maxOutputTokens' => 1000,
                ]
            ];

            if ($jsonMode) {
                $payload['generationConfig']['responseMimeType'] = 'application/json';
            }

            if ($systemInstruction) {
                $payload['systemInstruction'] = [
                    'parts' => [['text' => $systemInstruction]]
                ];
            }

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => json_encode($payload),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_TIMEOUT        => 15,
            ]);

            $result   = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr  = curl_error($ch);
            curl_close($ch);

            if ($curlErr) {
                $lastError = "cURL Gemini error: {$curlErr}";
                continue;
            }

            // Jika model tidak ditemukan (404) atau overload (503), coba model Flash berikutnya
            if ($httpCode === 404 || $httpCode === 503) {
                $lastError = "Gemini API HTTP status {$httpCode} on {$targetModel}: {$result}";
                continue;
            }

            if ($httpCode !== 200) {
                throw new RuntimeException("Gemini API HTTP status {$httpCode}: {$result}");
            }

            $data = json_decode($result, true);
            $candidateText = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';

            if (!$candidateText) {
                throw new RuntimeException("Respon Gemini kosong atau tidak valid.");
            }

            // Simpan model aktif yang terbukti sukses
            $this->model = $targetModel;
            return $candidateText;
        }

        throw new RuntimeException("Semua model Gemini Flash gagal merespons. Terakhir: {$lastError}");
    }

    private function getCatalogContext(): string
    {
        $stmt = $this->db->query(
            "SELECT p.id, p.code, p.name, p.price, p.stock, c.name as category
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE p.status = 'available' AND p.deleted_at IS NULL
             ORDER BY p.id ASC
             LIMIT 100"
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $out = "";
        foreach ($rows as $r) {
            $price = number_format((float)$r['price'], 0, ',', '.');
            $out .= "- ID: {$r['id']} | Kode: {$r['code']} | {$r['name']} | Kategori: {$r['category']} | Harga: Rp{$price} | Stok: {$r['stock']}\n";
        }
        return $out;
    }
}
