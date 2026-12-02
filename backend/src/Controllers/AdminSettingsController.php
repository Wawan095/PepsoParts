<?php

declare(strict_types=1);

namespace Pepso\Controllers;

use Pepso\Core\Request;
use Pepso\Core\Response;
use Pepso\Repositories\SettingsRepository;

class AdminSettingsController
{
    private SettingsRepository $repo;

    public function __construct()
    {
        $this->repo = new SettingsRepository();
    }

    public function getSettings(Request $request): void
    {
        $all = $this->repo->getAll();
        $all['shipping_options'] = $this->repo->getShippingOptions(false);
        Response::json($all);
    }

    public function updateSettings(Request $request): void
    {
        $body = $request->getBody();
        $allowed = [
            'store_name', 'whatsapp_number', 'about_text',
            'address', 'opening_hours', 'facebook_url', 'shopee_url',
        ];

        $updates = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $body)) {
                $updates[$key] = trim((string)$body[$key]);
            }
        }

        if (isset($body['shipping_options']) && is_array($body['shipping_options'])) {
            $cleanOptions = [];
            foreach ($body['shipping_options'] as $idx => $opt) {
                if (!is_array($opt)) continue;
                $name = trim((string)($opt['name'] ?? ''));
                if ($name === '') continue;
                $code = trim((string)($opt['code'] ?? ''));
                if ($code === '') {
                    $code = 'ship_' . ($idx + 1) . '_' . substr(md5($name), 0, 6);
                }
                $cleanOptions[] = [
                    'code'     => preg_replace('/[^a-zA-Z0-9_-]/', '_', $code),
                    'name'     => mb_substr($name, 0, 100),
                    'estimate' => mb_substr(trim((string)($opt['estimate'] ?? '')), 0, 60),
                    'cost'     => max(0, (int)round((float)($opt['cost'] ?? 0))),
                    'active'   => !empty($opt['active']),
                ];
            }
            if (!empty($cleanOptions)) {
                $updates['shipping_options'] = json_encode($cleanOptions, JSON_UNESCAPED_UNICODE);
            }
        }

        $this->repo->setMany($updates);
        $all = $this->repo->getAll();
        $all['shipping_options'] = $this->repo->getShippingOptions(false);
        Response::json($all);
    }
}

