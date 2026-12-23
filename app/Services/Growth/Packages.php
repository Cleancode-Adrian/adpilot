<?php

namespace App\Services\Growth;

use App\Models\Setting;

/**
 * Pakiety ze stałą ceną pokazywane pod wynikiem testu. Kliknięcie to zapytanie o termin, nie zamówienie.
 * Domyślnie wszystkie wyłączone – ceny trzeba najpierw zatwierdzić w panelu.
 */
class Packages
{
    public const DEFAULTS = [
        ['name' => 'Naprawa 3 najpilniejszych rzeczy', 'text' => 'Wybieramy z raportu trzy rzeczy, które najbardziej szkodzą stronie, i je poprawiamy.', 'price' => 450, 'monthly' => false, 'active' => false],
        ['name' => 'Porządek w cookies i zgodach', 'text' => 'Baner, który naprawdę blokuje kody śledzące przed zgodą, i ustawienie pomiaru.', 'price' => 400, 'monthly' => false, 'active' => false],
        ['name' => 'Przyspieszenie strony', 'text' => 'Zdjęcia, pamięć podręczna i skrypty. Pomiar szybkości przed i po.', 'price' => 600, 'monthly' => false, 'active' => false],
        ['name' => 'Stała opieka nad stroną', 'text' => 'Aktualizacje, kopie zapasowe, pilnowanie działania strony i miesięczny raport.', 'price' => 250, 'monthly' => true, 'active' => false],
    ];

    /** @return list<array{name: string, text: string, price: float|int, monthly: bool, active: bool}> */
    public static function all(): array
    {
        $saved = json_decode((string) Setting::get('growth_packages', ''), true);

        return is_array($saved) ? array_values($saved) : self::DEFAULTS;
    }

    public static function active(): array
    {
        return array_values(array_filter(self::all(), fn ($p) => ! empty($p['active']) && ! empty($p['price'])));
    }

    public static function save(array $packages): void
    {
        Setting::put(['growth_packages' => json_encode(array_values($packages), JSON_UNESCAPED_UNICODE)]);
    }
}
