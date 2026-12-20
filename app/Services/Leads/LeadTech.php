<?php

namespace App\Services\Leads;

/**
 * Technologia strony leada – grupy do segmentowania (lista, automat) i zdanie do wiadomości.
 * Nazwę platformy wykrywa audyt (TrackingAuditor); tutaj tylko przypisanie do grupy.
 */
class LeadTech
{
    public const GROUPS = [
        'wordpress' => 'WordPress',
        'woocommerce' => 'WooCommerce',
        'prestashop' => 'PrestaShop',
        'laravel' => 'Laravel',
        'custom' => 'HTML / własny kod',
        'saas' => 'Platforma zamknięta (Shopify, Wix, Shoper…)',
        'other' => 'Inny CMS',
        'none' => 'Bez strony',
    ];

    private const MAP = [
        'WordPress' => 'wordpress', 'WooCommerce' => 'woocommerce', 'PrestaShop' => 'prestashop',
        'Laravel (Inertia)' => 'laravel', 'Laravel (Livewire)' => 'laravel', 'Laravel' => 'laravel',
        'Next.js' => 'custom', 'Nuxt' => 'custom',
        'Shopify' => 'saas', 'Shoper' => 'saas', 'IdoSell' => 'saas', 'Wix' => 'saas', 'Webflow' => 'saas',
    ];

    /** Grupa dla platformy z audytu; brak rozpoznanej platformy = własny kod. */
    public static function group(?string $platform): string
    {
        return $platform === null || $platform === '' ? 'custom' : (self::MAP[$platform] ?? 'other');
    }

    /** Jedno zdanie do pierwszej wiadomości – tylko tam, gdzie technologia coś zmienia dla firmy. */
    public static function pitch(?string $tech): ?string
    {
        return match ($tech) {
            'wordpress' => 'Strona działa na WordPressie – na co dzień opiekuję się takimi stronami (aktualizacje, kopie zapasowe, bezpieczeństwo, poprawki).',
            'woocommerce' => 'Sklep działa na WooCommerce – na co dzień opiekuję się takimi sklepami (aktualizacje, kontrola zamówień i płatności, szybkość, poprawki).',
            'prestashop' => 'Sklep działa na PrestaShop – zajmuję się takimi sklepami na co dzień (aktualizacje, moduły, szybkość, poprawki).',
            'laravel' => 'Strona jest zbudowana na Laravelu – pracuję w tej technologii, więc poprawki da się wprowadzić bez przepisywania strony.',
            default => null,
        };
    }
}
