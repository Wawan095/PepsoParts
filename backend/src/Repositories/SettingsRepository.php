<?php

declare(strict_types=1);

namespace Pepso\Repositories;

use Pepso\Core\Database;
use PDO;

class SettingsRepository
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function getAll(): array
    {
        $stmt = $this->db->query('SELECT setting_key, setting_value FROM settings');
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        return $rows ?: [];
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $stmt = $this->db->prepare('SELECT setting_value FROM settings WHERE setting_key = :key');
        $stmt->execute(['key' => $key]);
        $val = $stmt->fetchColumn();
        return ($val !== false) ? (string)$val : $default;
    }

    public function set(string $key, ?string $value): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO settings (setting_key, setting_value, updated_at)
             VALUES (:key, :value, NOW())
             ON DUPLICATE KEY UPDATE setting_value = :update_value, updated_at = NOW()'
        );
        $stmt->execute([
            'key' => $key,
            'value' => $value,
            'update_value' => $value,
        ]);
    }

    public function setMany(array $pairs): void
    {
        foreach ($pairs as $key => $value) {
            $this->set((string)$key, $value !== null ? (string)$value : null);
        }
    }

    public function getDefaultShippingOptions(): array
    {
        return [
            [
                'code'     => 'reg_jabodetabek',
                'name'     => 'Reguler (Jabodetabek)',
                'estimate' => '1-2 hari kerja',
                'cost'     => 15000,
                'active'   => true,
            ],
            [
                'code'     => 'reg_jawa',
                'name'     => 'Reguler (Pulau Jawa)',
                'estimate' => '2-4 hari kerja',
                'cost'     => 25000,
                'active'   => true,
            ],
            [
                'code'     => 'reg_luar_jawa',
                'name'     => 'Reguler (Luar Pulau Jawa)',
                'estimate' => '4-7 hari kerja',
                'cost'     => 45000,
                'active'   => true,
            ],
            [
                'code'     => 'kargo_part_besar',
                'name'     => 'Kargo Part Berat/Besar (Velg, Blok, Knalpot)',
                'estimate' => '3-6 hari kerja',
                'cost'     => 60000,
                'active'   => true,
            ],
            [
                'code'     => 'pickup_toko',
                'name'     => 'Ambil Langsung di Toko / Bengkel',
                'estimate' => 'Sesuai janji',
                'cost'     => 0,
                'active'   => true,
            ],
        ];
    }

    public function getShippingOptions(bool $onlyActive = false): array
    {
        $raw = $this->get('shipping_options');
        $options = $raw ? json_decode($raw, true) : null;
        if (!is_array($options) || count($options) === 0) {
            $options = $this->getDefaultShippingOptions();
        }

        $normalized = [];
        foreach ($options as $opt) {
            if (!is_array($opt) || empty($opt['code']) || empty($opt['name'])) {
                continue;
            }
            $isActive = array_key_exists('active', $opt) ? (bool)$opt['active'] : true;
            if ($onlyActive && !$isActive) {
                continue;
            }
            $normalized[] = [
                'code'     => (string)$opt['code'],
                'name'     => (string)$opt['name'],
                'estimate' => (string)($opt['estimate'] ?? ''),
                'cost'     => max(0, (int)round((float)($opt['cost'] ?? 0))),
                'active'   => $isActive,
            ];
        }

        return $normalized;
    }

    public function getPublic(): array
    {
        $all = $this->getAll();
        // Hanya kembalikan kunci yang aman untuk publik (jangan kembalikan kredensial admin)
        $publicKeys = [
            'store_name', 'whatsapp_number', 'about_text',
            'address', 'opening_hours', 'facebook_url', 'shopee_url',
        ];
        $result = array_filter($all, fn($key) => in_array($key, $publicKeys, true), ARRAY_FILTER_USE_KEY);
        $result['shipping_options'] = $this->getShippingOptions(true);
        $result['rajaongkir_enabled'] = (new \Pepso\Services\RajaOngkirService())->isEnabled();
        return $result;
    }
}

