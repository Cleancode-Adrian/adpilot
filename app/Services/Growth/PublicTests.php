<?php

namespace App\Services\Growth;

/**
 * Publiczne testy strony (/test/{slug}): to ten sam audyt co „darmowy audyt”, ale z jednym konkretnym pytaniem.
 * Wynik pokazuje tylko uwagi z danego tematu; reszta jest w pełnym raporcie.
 */
class PublicTests
{
    /** slug => tytuł, wstęp, co sprawdzamy, dopasowanie uwag [sekcja, wzorzec nazwy grupy albo null = wszystkie] */
    public const TESTS = [
        'sklep' => [
            'title' => 'Czy Twój sklep informuje klientów o wszystkim, co trzeba?',
            'short' => 'Test sklepu: regulamin, zwroty, promocje',
            'lead' => 'Sprawdzamy, czy w sklepie widać dokumenty i informacje, których szukają klienci i kontrolerzy.',
            'checks' => ['regulamin, zwroty, reklamacje i wzór odstąpienia od umowy', 'najniższa cena z 30 dni przy promocjach', 'dane firmy i polityka prywatności', 'zgody na cookies i kody śledzące'],
            'match' => [['legal', null]],
            'legal' => true,
            'post' => "Prowadzisz sklep internetowy? Zrobiłem darmowy test, który w kilka minut sprawdza, czy na stronie widać regulamin, informacje o zwrotach, najniższą cenę z 30 dni i poprawne zgody na cookies.\n\nWpisujesz adres, dostajesz listę rzeczy do poprawy. Bez logowania i bez opłat:",
        ],
        'cookies' => [
            'title' => 'Czy Twoja strona śledzi, zanim zapyta o zgodę?',
            'short' => 'Test cookies i zgód',
            'lead' => 'Baner cookies często tylko wygląda dobrze, a kody śledzące działają od pierwszej sekundy. Sprawdzamy to w kodzie strony.',
            'checks' => ['czy Google Analytics, Ads i Meta czekają na zgodę', 'czy baner pozwala odmówić', 'czy polityka prywatności wymienia używane narzędzia', 'czy formularze mówią, co dzieje się z danymi'],
            'match' => [['legal', '/cookies|prywatno/iu'], ['code', '/zgody/iu']],
            'legal' => true,
            'post' => "Baner cookies na stronie to jedno, a to, czy naprawdę blokuje kody śledzące, to drugie. Zrobiłem darmowy test, który to sprawdza.\n\nWpisujesz adres strony i po kilku minutach widzisz, co działa przed zgodą:",
        ],
        'szybkosc' => [
            'title' => 'Ile klientów ucieka, zanim Twoja strona się załaduje?',
            'short' => 'Test szybkości strony',
            'lead' => 'Sprawdzamy szybkość na telefonie i komputerze i pokazujemy, co dokładnie spowalnia stronę.',
            'checks' => ['wynik szybkości na telefonie i komputerze', 'za ciężkie zdjęcia', 'zbędne skrypty i style', 'serwer i pamięć podręczna'],
            'match' => [['perf', null]],
            'legal' => false,
            'post' => "Twoja strona długo się ładuje? Zrobiłem darmowy test, który pokazuje, co ją spowalnia: zdjęcia, skrypty czy serwer.\n\nWpisujesz adres i dostajesz konkretną listę, a nie sam wynik w punktach:",
        ],
        'google' => [
            'title' => 'Co utrudnia Google pokazywanie Twojej strony?',
            'short' => 'Test widoczności w Google',
            'lead' => 'Sprawdzamy podstawy, od których zależy, czy i jak strona pokazuje się w wynikach wyszukiwania.',
            'checks' => ['tytuły i opisy podstron', 'nagłówki i frazy, na które strona odpowiada', 'mapa strony i blokady dla wyszukiwarek', 'opisy zdjęć'],
            'match' => [['*', '/SEO|nagłówków/iu']],
            'legal' => false,
            'post' => "Klienci nie znajdują Cię w Google? Zrobiłem darmowy test, który sprawdza podstawy: tytuły, opisy, nagłówki i to, czy strona nie blokuje wyszukiwarki.\n\nWpisujesz adres i dostajesz listę rzeczy do poprawy:",
        ],
        'bezpieczenstwo' => [
            'title' => 'Czy Twoja strona ma otwarte drzwi?',
            'short' => 'Test podstawowych zabezpieczeń',
            'lead' => 'Sprawdzamy to, co widać z zewnątrz bez włamywania się: certyfikat, ustawienia serwera i pliki, które nie powinny być publiczne.',
            'checks' => ['certyfikat i przekierowanie na https', 'zabezpieczenia ustawiane na serwerze', 'widoczne wersje oprogramowania', 'pliki dostępne publicznie przez pomyłkę'],
            'match' => [['code', '/Bezpieczeństwo/iu']],
            'legal' => false,
            'post' => "Masz stronę na WordPressie i dawno nikt do niej nie zaglądał? Zrobiłem darmowy test, który sprawdza podstawowe zabezpieczenia widoczne z zewnątrz.\n\nWpisujesz adres i dostajesz listę rzeczy do poprawy:",
        ],
    ];

    public static function get(?string $slug): ?array
    {
        return $slug && isset(self::TESTS[$slug]) ? ['slug' => $slug] + self::TESTS[$slug] : null;
    }

    /**
     * Uwagi z raportu: z tematu testu (od najpilniejszych) i liczba pozostałych.
     *
     * @return array{findings: list<array>, other: int}
     */
    public static function results(?array $report, ?string $slug): array
    {
        $test = self::get($slug);
        $hit = [];
        $other = 0;
        foreach ($report['sections'] ?? [] as $s) {
            foreach ($s['groups'] ?? [] as $g) {
                $match = ! $test || (bool) array_filter($test['match'], fn ($m) => ($m[0] === '*' || $m[0] === $s['key']) && ($m[1] === null || preg_match($m[1], (string) $g['title'])));
                foreach ($g['findings'] ?? [] as $f) {
                    $match ? $hit[] = $f : $other++;
                }
            }
        }
        $order = ['pilne' => 0, 'srednie' => 1, 'drobne' => 2];
        usort($hit, fn ($a, $b) => ($order[$a['sev'] ?? ''] ?? 3) <=> ($order[$b['sev'] ?? ''] ?? 3));

        return ['findings' => $hit, 'other' => $other];
    }
}
