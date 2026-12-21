<?php

namespace App\Services\Care;

use App\Models\Client;
use Carbon\CarbonImmutable;

/**
 * Gotowe plany opieki pod technologię strony (WordPress, WooCommerce, PrestaShop, Laravel, HTML / własny kod):
 * zadania cykliczne z checklistami OK / UWAGA / BŁĄD. Punkty o certyfikacie SSL, sitemapie, czasie ładowania
 * i stronie głównej są sformułowane tak, żeby „Sprawdź automatycznie” umiało je wypełnić.
 */
class CareTechPlans
{
    public const LABELS = [
        'wordpress' => 'WordPress – strona firmowa',
        'woocommerce' => 'WooCommerce – sklep',
        'prestashop' => 'PrestaShop – sklep',
        'laravel' => 'Laravel – aplikacja',
        'custom' => 'HTML / własny kod',
    ];

    public static function has(?string $tech): bool
    {
        return isset(self::LABELS[(string) $tech]);
    }

    /** Dodaje plan do klienta (pomija zadania o tym samym tytule) i planuje bieżący oraz następny miesiąc. Zwraca liczbę dodanych zadań stałych. */
    public function apply(Client $client, string $tech): int
    {
        $existing = $client->careTemplates()->pluck('title')->map(fn ($t) => mb_strtolower($t))->all();
        $position = (int) $client->careTemplates()->max('position');
        $added = 0;
        foreach (self::templates($tech) as $t) {
            if (in_array(mb_strtolower($t['title']), $existing, true)) {
                continue;
            }
            // terminy liczą się od dziś – plan dodany w połowie miesiąca nie tworzy zaległych zadań wstecz
            $client->careTemplates()->create($t + ['start_month' => 1, 'due_day' => 1, 'active' => true, 'position' => ++$position, 'starts_on' => now()->toDateString()]);
            $added++;
        }
        $client->has_care || $client->update(['has_care' => true]);
        $planner = app(CarePlanner::class);
        $now = CarbonImmutable::now()->startOfMonth();
        $planner->ensureMonth($client, $now);
        $planner->ensureMonth($client, $now->addMonth());

        return $added;
    }

    /** @return list<array<string, mixed>> */
    public static function templates(string $tech): array
    {
        $i = fn (string $text, string $expected, ?string $report = null) => ['text' => $text, 'expected' => $expected, 'report' => $report];

        // wspólne sekcje
        $availability = ['section' => 'Dostępność', 'report' => 'Dostępność strony', 'items' => [
            $i('Strona główna i podstrony z menu.', 'Wszystkie się ładują, brak błędu 404/500, wygląd bez „rozjechania”.'),
            $i('Certyfikat SSL.', 'Ważny co najmniej 14 dni, brak ostrzeżeń w przeglądarce.'),
            $i('Czas ładowania strony głównej.', 'Strona odpowiada w rozsądnym czasie (bez wyraźnego spowolnienia względem poprzedniej kontroli).'),
            $i('Wersja na telefonie.', 'Menu działa, nic nie wychodzi poza ekran, przyciski da się kliknąć.'),
        ]];
        $forms = ['section' => 'Formularze', 'report' => 'Formularze', 'items' => [
            $i('Wyślij formularz kontaktowy (z dopiskiem TEST).', 'Komunikat o wysłaniu, wiadomość doszła na skrzynkę firmy.'),
        ]];
        $seo = ['section' => 'Widoczność w Google', 'report' => 'Widoczność w Google', 'items' => [
            $i('Sitemap (mapa strony).', 'Plik istnieje i zawiera aktualne adresy.'),
            $i('Google Search Console → Strony i Bezpieczeństwo.', 'Brak nowych błędów indeksowania i ostrzeżeń bezpieczeństwa.'),
        ]];
        $backup = ['section' => 'Kopie zapasowe', 'report' => 'Kopie zapasowe', 'items' => [
            $i('Data ostatniej kopii plików i bazy.', 'Kopia z ostatnich 7 dni, przechowywana także poza serwerem.'),
        ]];
        $errors = ['section' => 'Błędy techniczne', 'report' => 'Błędy techniczne', 'items' => [
            $i('Konsola przeglądarki (F12) na stronie głównej i kluczowej podstronie.', 'Brak czerwonych błędów JS.'),
            $i('Log błędów serwera / PHP.', 'Brak nowych błędów krytycznych od ostatniej kontroli.'),
        ]];
        $shopPath = fn (string $panel) => ['section' => 'Ścieżka zakupowa (zamówienie testowe)', 'report' => 'Ścieżka zakupowa', 'items' => [
            $i('Okno incognito → produkt do koszyka → kasa → dostawa → płatność testowa albo kod -100% → złóż zamówienie.', 'Strona podziękowania, dokładnie jedno zamówienie w panelu, koszyk pusty po zakupie.'),
            $i('Maile po zamówieniu.', 'Klient dostał potwierdzenie, sklep dostał powiadomienie o nowym zamówieniu.'),
            $i("Anuluj zamówienie testowe w panelu {$panel}, dopisz notatkę „TEST”.", 'Status anulowane, stan magazynowy wrócił.'),
        ]];
        $shopOffer = ['section' => 'Oferta i ceny', 'report' => 'Oferta i ceny', 'items' => [
            $i('Min. 3 produkty w promocji (listing + karta produktu).', 'Cena promocyjna i regularna są poprawne, widać najniższą cenę z 30 dni (Omnibus).'),
            $i('Aktywny kod rabatowy w koszyku.', 'Rabat nalicza się poprawnie w koszyku i w kasie.'),
            $i('Metody dostawy i płatności w kasie.', 'Wszystkie włączone metody są widoczne i mają poprawne koszty.'),
        ]];
        $summary = fn (string $what) => ['title' => "Podsumowanie miesiąca – {$what}", 'kind' => 'summary', 'frequency' => 'last_workday',
            'description' => 'Czas: ok. 20–30 min. Zbierz wyniki kontroli z miesiąca i wyślij klientowi podsumowanie (przycisk „Status do maila”).',
            'checklist' => [['section' => 'Podsumowanie', 'items' => [
                $i('Lista wykonanych kontroli i aktualizacji z miesiąca.', 'Wszystkie zaplanowane zadania są odhaczone albo mają notatkę, dlaczego nie.'),
                $i('Otwarte problemy i rekomendacje dla klienta.', 'Każdy problem ma opis i propozycję rozwiązania.'),
            ]]]];

        return match ($tech) {
            'wordpress' => [
                ['title' => 'Kontrola strony WordPress', 'kind' => 'full', 'frequency' => 'nth_weekday', 'nth' => 1, 'weekdays' => [1],
                    'description' => 'Czas: ok. 30–45 min. Każdy punkt: OK / UWAGA / BŁĄD + krótki komentarz.',
                    'checklist' => [$availability, ['section' => 'Panel WordPress', 'report' => 'Panel i bezpieczeństwo', 'items' => [
                        $i('Otwórz /wp-admin → Kokpit i Stan witryny.', 'Brak błędów krytycznych, stan witryny bez pilnych zaleceń.'),
                        $i('Użytkownicy z rolą administratora.', 'Tylko znane konta, żadnych nowych administratorów.'),
                        $i('Wtyczka bezpieczeństwa / skaner hostingu.', 'Brak wykrytych zagrożeń i zmienionych plików rdzenia.'),
                    ]], $forms, $seo, $backup, $errors]],
                ['title' => 'Aktualizacje WordPressa, wtyczek i motywu', 'kind' => 'updates', 'frequency' => 'nth_weekday', 'nth' => 2, 'weekdays' => [1],
                    'description' => 'Czas: ok. 45–60 min. W polu „Notatka” wpisz, co zostało zaktualizowane (z wersjami) – trafi to do statusu dla klienta.',
                    'checklist' => [['section' => 'Przed aktualizacją', 'items' => [
                        $i('Pełna kopia plików i bazy.', 'Kopia wykonana dziś, da się ją pobrać.'),
                    ]], ['section' => 'Aktualizacje', 'report' => 'Aktualizacje', 'items' => [
                        $i('WordPress (rdzeń).', 'Najnowsza wersja z gałęzi; przy wydaniu głównym – po przeczytaniu informacji o zmianach.'),
                        $i('Wtyczki (płatne: ważność licencji).', 'Wszystkie zaktualizowane albo opisane w notatce, dlaczego nie.'),
                        $i('Motyw (motyw potomny bez zmian).', 'Zaktualizowany, nadpisane szablony nie są przestarzałe.'),
                    ]], ['section' => 'Po aktualizacji', 'report' => 'Test po aktualizacji', 'items' => [
                        $i('Strona główna, menu, kluczowe podstrony – komputer i telefon.', 'Wygląd i działanie jak przed aktualizacją.'),
                        $i('Formularz kontaktowy – testowe zgłoszenie.', 'Wiadomość doszła.'),
                    ]]]],
                $summary('strona WordPress'),
            ],
            'woocommerce' => [
                ['title' => 'Pełna kontrola sklepu WooCommerce', 'kind' => 'full', 'frequency' => 'weekly', 'weekdays' => [1],
                    'description' => 'Czas: ok. 1–1,5 h. Zamówienie testowe w oknie incognito; po teście anuluj i dopisz notatkę „TEST”.',
                    'checklist' => [$availability, $shopPath('WooCommerce'), $shopOffer, $forms, ['section' => 'Panel sklepu', 'report' => 'Panel i bezpieczeństwo', 'items' => [
                        $i('WooCommerce → Status i Logi (fatal-errors).', 'Brak nowych błędów krytycznych.'),
                        $i('Zamówienia ze statusem „oczekuje na płatność” / „nieudane” z ostatniego tygodnia.', 'Brak nietypowej liczby nieudanych płatności.'),
                        $i('Użytkownicy z rolą administratora i kierownika sklepu.', 'Tylko znane konta.'),
                    ]], $seo, $backup, $errors]],
                ['title' => 'Szybka kontrola sklepu WooCommerce', 'kind' => 'quick', 'frequency' => 'weekly', 'weekdays' => [4],
                    'description' => 'Czas: ok. 30–40 min.',
                    'checklist' => [$availability, $shopPath('WooCommerce'), $forms]],
                ['title' => 'Aktualizacje WordPressa, WooCommerce i wtyczek', 'kind' => 'updates', 'frequency' => 'nth_weekday', 'nth' => 2, 'weekdays' => [1],
                    'description' => 'Czas: ok. 1,5–2 h. Poza szczytem sprzedaży. W polu „Notatka” wpisz, co zostało zaktualizowane (z wersjami).',
                    'checklist' => [['section' => 'Przed aktualizacją', 'items' => [
                        $i('Pełna kopia plików i bazy.', 'Kopia wykonana dziś, da się ją pobrać.'),
                    ]], ['section' => 'Aktualizacje', 'report' => 'Aktualizacje', 'items' => [
                        $i('WordPress (rdzeń) i WooCommerce.', 'Zaktualizowane; WooCommerce → Status bez przestarzałych szablonów.'),
                        $i('Wtyczki płatności, dostaw i faktur.', 'Zaktualizowane, licencje ważne.'),
                        $i('Pozostałe wtyczki i motyw.', 'Zaktualizowane albo opisane w notatce, dlaczego nie.'),
                    ]], $shopPath('WooCommerce')]],
                $summary('sklep WooCommerce'),
            ],
            'prestashop' => [
                ['title' => 'Pełna kontrola sklepu PrestaShop', 'kind' => 'full', 'frequency' => 'weekly', 'weekdays' => [1],
                    'description' => 'Czas: ok. 1–1,5 h. Zamówienie testowe w oknie incognito; po teście anuluj i dopisz notatkę „TEST”.',
                    'checklist' => [$availability, $shopPath('PrestaShop'), $shopOffer, $forms, ['section' => 'Panel sklepu', 'report' => 'Panel i bezpieczeństwo', 'items' => [
                        $i('Zaawansowane → Logi.', 'Brak nowych błędów krytycznych od ostatniej kontroli.'),
                        $i('Zamówienia z błędem płatności z ostatniego tygodnia.', 'Brak nietypowej liczby nieudanych płatności.'),
                        $i('Pracownicy z uprawnieniami administratora.', 'Tylko znane konta.'),
                        $i('Tryb debugowania i katalog /install.', 'Debugowanie wyłączone, katalog instalacyjny usunięty.'),
                    ]], $seo, $backup, $errors]],
                ['title' => 'Szybka kontrola sklepu PrestaShop', 'kind' => 'quick', 'frequency' => 'weekly', 'weekdays' => [4],
                    'description' => 'Czas: ok. 30–40 min.',
                    'checklist' => [$availability, $shopPath('PrestaShop'), $forms]],
                ['title' => 'Aktualizacje modułów i PrestaShop', 'kind' => 'updates', 'frequency' => 'nth_weekday', 'nth' => 2, 'weekdays' => [1],
                    'description' => 'Czas: ok. 1,5–2 h. Aktualizację rdzenia najpierw na kopii sklepu. W polu „Notatka” wpisz, co zostało zaktualizowane (z wersjami).',
                    'checklist' => [['section' => 'Przed aktualizacją', 'items' => [
                        $i('Pełna kopia plików i bazy.', 'Kopia wykonana dziś, da się ją pobrać.'),
                    ]], ['section' => 'Aktualizacje', 'report' => 'Aktualizacje', 'items' => [
                        $i('Moduły płatności i dostaw.', 'Zaktualizowane, konfiguracja bez zmian.'),
                        $i('Pozostałe moduły i szablon.', 'Zaktualizowane albo opisane w notatce, dlaczego nie.'),
                        $i('Wersja PrestaShop i PHP.', 'Wspierane wersje; plan podniesienia, jeśli kończy się wsparcie.'),
                        $i('Wyczyść pamięć podręczną (Zaawansowane → Wydajność).', 'Sklep działa poprawnie po wyczyszczeniu.'),
                    ]], $shopPath('PrestaShop')]],
                $summary('sklep PrestaShop'),
            ],
            'laravel' => [
                ['title' => 'Kontrola aplikacji (Laravel)', 'kind' => 'full', 'frequency' => 'nth_weekday', 'nth' => 1, 'weekdays' => [1],
                    'description' => 'Czas: ok. 45–60 min. Każdy punkt: OK / UWAGA / BŁĄD + krótki komentarz.',
                    'checklist' => [$availability, ['section' => 'Aplikacja', 'report' => 'Działanie aplikacji', 'items' => [
                        $i('Logowanie i kluczowa ścieżka użytkownika (konto testowe).', 'Działa bez błędów.'),
                        $i('storage/logs – błędy od ostatniej kontroli.', 'Brak nowych powtarzających się wyjątków.'),
                        $i('Kolejka i harmonogram (queue:failed, ostatnie uruchomienia zadań).', 'Brak zaległych i nieudanych zadań.'),
                        $i('Miejsce na dysku i rozmiar logów.', 'Co najmniej 20% wolnego miejsca.'),
                        $i('Wysyłka maili z aplikacji (testowa wiadomość).', 'Wiadomość doszła, nie trafiła do spamu.'),
                    ]], $forms, $backup]],
                ['title' => 'Aktualizacje bezpieczeństwa (Laravel)', 'kind' => 'updates', 'frequency' => 'nth_weekday', 'nth' => 2, 'weekdays' => [1],
                    'description' => 'Czas: ok. 1–2 h. W polu „Notatka” wpisz, co zostało zaktualizowane (z wersjami).',
                    'checklist' => [['section' => 'Przed aktualizacją', 'items' => [
                        $i('Kopia bazy i plików (storage, .env).', 'Kopia wykonana dziś, da się ją pobrać.'),
                    ]], ['section' => 'Aktualizacje', 'report' => 'Aktualizacje', 'items' => [
                        $i('composer audit i npm audit.', 'Brak znanych podatności albo zaplanowane poprawki.'),
                        $i('Poprawki bezpieczeństwa frameworka i pakietów (composer update w ramach wersji).', 'Zaktualizowane, testy przechodzą.'),
                        $i('Wersja PHP i bazy danych na serwerze.', 'Wspierane wersje; plan podniesienia, jeśli kończy się wsparcie.'),
                    ]], ['section' => 'Po wdrożeniu', 'report' => 'Test po aktualizacji', 'items' => [
                        $i('Kluczowa ścieżka użytkownika po wdrożeniu.', 'Działa jak przed aktualizacją.'),
                        $i('APP_DEBUG na produkcji.', 'Wyłączone.'),
                    ]]]],
                $summary('aplikacja'),
            ],
            'custom' => [
                ['title' => 'Kontrola strony', 'kind' => 'full', 'frequency' => 'nth_weekday', 'nth' => 1, 'weekdays' => [1],
                    'description' => 'Czas: ok. 20–30 min. Każdy punkt: OK / UWAGA / BŁĄD + krótki komentarz.',
                    'checklist' => [$availability, $forms, $seo, $backup, ['section' => 'Hosting i domena', 'report' => 'Hosting i domena', 'items' => [
                        $i('Data wygaśnięcia domeny i hostingu.', 'Ponad 30 dni do końca albo zaplanowane odnowienie.'),
                        $i('Wersja PHP / oprogramowania serwera.', 'Wspierana wersja.'),
                    ]], $errors]],
                $summary('strona'),
            ],
            default => [],
        };
    }
}
