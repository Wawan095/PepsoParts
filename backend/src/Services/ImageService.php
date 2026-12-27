<?php

declare(strict_types=1);

namespace Pepso\Services;

use Pepso\Core\Config;
use Pepso\Core\Logger;
use RuntimeException;

class ImageService
{
    private string $uploadDir;
    private int $maxBytes;
    private string $cloudName = '';
    private string $apiKey = '';
    private string $apiSecret = '';
    private string $uploadPreset = '';
    private string $cloudFolder = 'pepsoparts/products';

    public function __construct()
    {
        $this->uploadDir = dirname(__DIR__, 2) . '/public/uploads';
        if (!is_dir($this->uploadDir)) {
            @mkdir($this->uploadDir, 0755, true);
        }
        $maxMb = Config::getInt('UPLOAD_MAX_MB', 10);
        $this->maxBytes = $maxMb * 1024 * 1024;

        $this->loadCloudinaryConfig();
    }

    private function loadCloudinaryConfig(): void
    {
        $this->uploadPreset = trim((string)Config::get('CLOUDINARY_UPLOAD_PRESET', ''), " \t\n\r\0\x0B\"'");

        $cloudUrl = trim((string)Config::get('CLOUDINARY_URL', ''), " \t\n\r\0\x0B\"'");
        if ($cloudUrl !== '' && preg_match('#^cloudinary://([^:]+):([^@]+)@([^/?]+)#', $cloudUrl, $m)) {
            $this->apiKey    = trim(urldecode($m[1]), " \t\n\r\0\x0B\"'");
            $this->apiSecret = trim(urldecode($m[2]), " \t\n\r\0\x0B\"'");
            $this->cloudName = trim(urldecode($m[3]), " \t\n\r\0\x0B\"'");
            return;
        }

        $this->cloudName = trim((string)Config::get('CLOUDINARY_CLOUD_NAME', ''), " \t\n\r\0\x0B\"'");
        $this->apiKey    = trim((string)Config::get('CLOUDINARY_API_KEY', ''), " \t\n\r\0\x0B\"'");
        $this->apiSecret = trim((string)Config::get('CLOUDINARY_API_SECRET', ''), " \t\n\r\0\x0B\"'");
    }

    public function isCloudinaryEnabled(): bool
    {
        if ($this->cloudName === '') {
            return false;
        }
        return $this->uploadPreset !== '' || ($this->apiKey !== '' && $this->apiSecret !== '');
    }

    /**
     * Memproses file upload:
     * - Validasi ukuran dan ekstensi
     * - Cek MIME asli via finfo
     * - Re-encode via GD (membuang EXIF dan metadata berbahaya)
     * - Buat file large (maks 1600px) dan thumbnail (maks 400px) berformat WebP
     * - Jika Cloudinary aktif, unggah ke Cloudinary agar permanen di cloud CDN
     *
     * @return array{path: string, thumb_path: string}
     */
    public function processUpload(array $file): array
    {
        if (!extension_loaded('gd')) {
            throw new RuntimeException('Ekstensi PHP GD belum aktif. Aktifkan extension=gd pada php.ini lalu restart Apache.');
        }

        if (!function_exists('imagewebp')) {
            throw new RuntimeException('Support WebP pada ekstensi PHP GD belum tersedia.');
        }

        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Gagal mengunggah file. Kode error: ' . ($file['error'] ?? 'UNKNOWN'));
        }

        if ($file['size'] > $this->maxBytes) {
            throw new RuntimeException('Ukuran file melebihi batas maksimal ' . ($this->maxBytes / 1024 / 1024) . ' MB.');
        }

        // Cek MIME type sebenarnya
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        $allowedMimes = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
        ];

        if (!isset($allowedMimes[$mime])) {
            throw new RuntimeException('Format gambar tidak didukung. Harap unggah format JPG, PNG, atau WebP.');
        }

        // Buka gambar menggunakan GD
        $srcImage = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($file['tmp_name']),
            'image/png'  => @imagecreatefrompng($file['tmp_name']),
            'image/webp' => @imagecreatefromwebp($file['tmp_name']),
            default      => false,
        };

        if (!$srcImage) {
            throw new RuntimeException('Berkas gambar rusak atau tidak dapat dibaca.');
        }

        $origW = imagesx($srcImage);
        $origH = imagesy($srcImage);

        $hash = bin2hex(random_bytes(16));
        $largeName = "prod_{$hash}.webp";
        $thumbName = "thumb_{$hash}.webp";

        $useCloud = $this->isCloudinaryEnabled();
        $targetDir = $useCloud ? sys_get_temp_dir() : $this->uploadDir;
        $largeFullPath = rtrim($targetDir, '/\\') . DIRECTORY_SEPARATOR . $largeName;
        $thumbFullPath = rtrim($targetDir, '/\\') . DIRECTORY_SEPARATOR . $thumbName;

        try {
            // 1. Simpan versi Large (maks 1600px)
            $this->resizeAndSaveWebP($srcImage, $origW, $origH, 1600, $largeFullPath, 85);

            // 2. Simpan versi Thumbnail (maks 400px)
            $this->resizeAndSaveWebP($srcImage, $origW, $origH, 400, $thumbFullPath, 80);
        } finally {
            imagedestroy($srcImage);
        }

        if ($useCloud) {
            try {
                $largeUrl = $this->uploadToCloudinary($largeFullPath, "prod_{$hash}");
                $thumbUrl = $this->uploadToCloudinary($thumbFullPath, "thumb_{$hash}");
                return [
                    'path'       => $largeUrl,
                    'thumb_path' => $thumbUrl,
                ];
            } finally {
                @unlink($largeFullPath);
                @unlink($thumbFullPath);
            }
        }

        return [
            'path'       => "/uploads/{$largeName}",
            'thumb_path' => "/uploads/{$thumbName}",
        ];
    }

    private function uploadToCloudinary(string $filePath, string $publicId): string
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Ekstensi cURL PHP dibutuhkan untuk upload ke Cloudinary.');
        }

        if ($this->uploadPreset !== '') {
            $postFields = [
                'file'          => new \CURLFile($filePath, 'image/webp', basename($filePath)),
                'upload_preset' => $this->uploadPreset,
                'folder'        => $this->cloudFolder,
            ];
        } else {
            $timestamp = time();
            $paramsToSign = [
                'folder'    => $this->cloudFolder,
                'public_id' => $publicId,
                'timestamp' => (string)$timestamp,
            ];
            ksort($paramsToSign);

            $signPairs = [];
            foreach ($paramsToSign as $k => $v) {
                $signPairs[] = "{$k}={$v}";
            }
            $signature = sha1(implode('&', $signPairs) . $this->apiSecret);

            $postFields = [
                'file'      => new \CURLFile($filePath, 'image/webp', basename($filePath)),
                'api_key'   => $this->apiKey,
                'timestamp' => (string)$timestamp,
                'folder'    => $this->cloudFolder,
                'public_id' => $publicId,
                'signature' => $signature,
            ];
        }

        $url = "https://api.cloudinary.com/v1_1/{$this->cloudName}/image/upload";
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Gagal menginisialisasi koneksi Cloudinary.');
        }

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        $raw = curl_exec($ch);
        $curlErr = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            throw new RuntimeException('Upload Cloudinary gagal: ' . $curlErr);
        }

        $decoded = json_decode((string)$raw, true);
        if ($status >= 400 || empty($decoded['secure_url'])) {
            $errMsg = $decoded['error']['message'] ?? ('HTTP ' . $status);
            throw new RuntimeException('Cloudinary error: ' . $errMsg);
        }

        return (string)$decoded['secure_url'];
    }

    private function destroyCloudinaryByUrl(string $url): void
    {
        if ($this->apiKey === '' || $this->apiSecret === '' || !$this->isCloudinaryEnabled() || !function_exists('curl_init')) {
            return;
        }

        // Ekstrak public_id dari URL: .../upload/v123456/pepsoparts/products/prod_xxx.webp
        if (!preg_match('#/upload/(?:v\d+/)?(.+?)\.[a-z0-9]+(?:\?.*)?$#i', $url, $m)) {
            return;
        }
        $publicId = $m[1];

        $timestamp = time();
        $signature = sha1("public_id={$publicId}&timestamp={$timestamp}" . $this->apiSecret);

        $endpoint = "https://api.cloudinary.com/v1_1/{$this->cloudName}/image/destroy";
        $ch = curl_init($endpoint);
        if ($ch === false) {
            return;
        }

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
            'public_id' => $publicId,
            'api_key'   => $this->apiKey,
            'timestamp' => (string)$timestamp,
            'signature' => $signature,
        ]));
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_exec($ch);
        curl_close($ch);
    }

    private function resizeAndSaveWebP(\GdImage $src, int $w, int $h, int $maxDim, string $destPath, int $quality): void
    {
        $ratio = min($maxDim / max($w, 1), $maxDim / max($h, 1), 1.0);
        $newW = (int)round($w * $ratio);
        $newH = (int)round($h * $ratio);

        $dst = imagecreatetruecolor($newW, $newH);

        // Preserve transparency jika ada
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
        imagefilledrectangle($dst, 0, 0, $newW, $newH, $transparent);

        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);

        imagewebp($dst, $destPath, $quality);
        imagedestroy($dst);
    }

    public function deleteFile(?string $relativePath): void
    {
        if (empty($relativePath)) {
            return;
        }

        if (str_starts_with($relativePath, 'http://') || str_starts_with($relativePath, 'https://')) {
            if (str_contains($relativePath, 'res.cloudinary.com')) {
                $this->destroyCloudinaryByUrl($relativePath);
            }
            return;
        }

        $clean = ltrim(str_replace('/uploads/', '', $relativePath), '/');
        // Pastikan tidak path traversal
        $clean = basename($clean);
        $fullPath = $this->uploadDir . '/' . $clean;
        if (file_exists($fullPath) && is_file($fullPath) && !str_starts_with($clean, 'sample_')) {
            @unlink($fullPath);
        }
    }
}
