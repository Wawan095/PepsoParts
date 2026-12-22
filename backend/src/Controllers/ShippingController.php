<?php
declare(strict_types=1);

namespace Pepso\Controllers;

use Pepso\Core\Request;
use Pepso\Core\Response;
use Pepso\Repositories\ProductRepository;
use Pepso\Repositories\SettingsRepository;
use Pepso\Services\RajaOngkirService;

class ShippingController
{
    private RajaOngkirService $rajaOngkir;
    private ProductRepository $products;
    private SettingsRepository $settings;

    public function __construct()
    {
        $this->rajaOngkir = new RajaOngkirService();
        $this->products   = new ProductRepository();
        $this->settings   = new SettingsRepository();
    }

    /**
     * GET /api/shipping/destinations?search=bekasi
     */
    public function destinations(Request $request): void
    {
        $search = trim((string)$request->getQuery('search', ''));
        $limit  = (int)$request->getQuery('limit', 15);

        if (!$this->rajaOngkir->isEnabled()) {
            Response::json([
                'enabled' => false,
                'items'   => [],
            ]);
            return;
        }

        if (mb_strlen($search) < 2) {
            Response::json([
                'enabled' => true,
                'items'   => [],
            ]);
            return;
        }

        $items = $this->rajaOngkir->searchDestination($search, $limit);

        Response::json([
            'enabled' => true,
            'items'   => $items,
        ]);
    }

    /**
     * POST /api/shipping/cost
     * Body: { destination_id: int, items: [{product_id, qty}] } atau { destination_id: int, weight_grams: int }
     */
    public function calculateCost(Request $request): void
    {
        $body = $request->getBody();
        $destinationId = (int)($body['destination_id'] ?? 0);

        $weightGrams = 0;
        if (!empty($body['items']) && is_array($body['items'])) {
            $weightedItems = [];
            foreach ($body['items'] as $row) {
                $pid = (int)($row['product_id'] ?? 0);
                $qty = max(1, (int)($row['qty'] ?? 1));
                $w = 500;
                if ($pid > 0) {
                    $prod = $this->products->findById($pid, true);
                    if ($prod && isset($prod['weight_grams']) && (int)$prod['weight_grams'] > 0) {
                        $w = (int)$prod['weight_grams'];
                    }
                }
                $weightedItems[] = ['qty' => $qty, 'weight_grams' => $w];
            }
            $weightGrams = $this->rajaOngkir->calculateOrderWeightGrams($weightedItems);
        } else {
            $weightGrams = max(100, (int)($body['weight_grams'] ?? 500));
        }

        if (!$this->rajaOngkir->isEnabled()) {
            Response::json([
                'enabled'      => false,
                'weight_grams' => $weightGrams,
                'options'      => $this->settings->getShippingOptions(true),
            ]);
            return;
        }

        if ($destinationId <= 0) {
            Response::error('Pilih kota atau kecamatan tujuan pengiriman terlebih dahulu.', 'VALIDATION_ERROR', 422);
            return;
        }

        $result = $this->rajaOngkir->calculateCost($destinationId, $weightGrams);

        Response::json([
            'enabled'      => true,
            'ok'           => $result['ok'],
            'error'        => $result['error'] ?? null,
            'origin_id'    => $result['origin_id'] ?? null,
            'weight_grams' => $result['weight_grams'],
            'options'      => $result['options'],
        ]);
    }
}
