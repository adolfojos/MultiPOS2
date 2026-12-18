<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Pwa;

use MultiPOS\Domain\Tenancy\Entity\Tenant;

final readonly class TenantManifestBuilder
{
    /**
     * @return array<string, mixed>
     */
    public function build(?Tenant $tenant = null): array
    {
        $name = $tenant !== null ? $tenant->businessName() . ' — MultiPOS2' : 'MultiPOS2 SaaS POS';
        $shortName = $tenant !== null ? mb_substr($tenant->businessName(), 0, 12) : 'MultiPOS2';
        $themeColor = $tenant !== null ? $tenant->themeConfig()->primaryColor : '#191919';
        $darkMode = $tenant !== null && $tenant->themeConfig()->darkModeEnabled;

        return [
            'name' => $name,
            'short_name' => $shortName,
            'description' => 'Punto de Venta bimonetario USD/VES, inventario y cuentas por cobrar multitenant',
            'start_url' => '/app/',
            'scope' => '/',
            'display' => 'standalone',
            'orientation' => 'any',
            'theme_color' => $themeColor,
            'background_color' => $darkMode ? '#111111' : '#f5f5f5',
            'icons' => [
                [
                    'src' => '/assets/icons/icon-192.svg',
                    'sizes' => '192x192',
                    'type' => 'image/svg+xml',
                    'purpose' => 'any maskable',
                ],
                [
                    'src' => '/assets/icons/icon-512.svg',
                    'sizes' => '512x512',
                    'type' => 'image/svg+xml',
                    'purpose' => 'any maskable',
                ],
            ],
        ];
    }
}
