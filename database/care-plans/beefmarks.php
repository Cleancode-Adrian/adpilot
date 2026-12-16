<?php

/**
 * Beefmarks – regularna kontrola sklepu (WordPress + WooCommerce).
 * Wgranie / odświeżenie planu: php artisan care:import-plan beefmarks
 */
$rules = "Zasady: zamówienia testowe w oknie incognito – tryb testowy płatności albo kod rabatowy -100%; po teście zamówienie anulować i dopisać notatkę „TEST”. "
    ."Każdy punkt checklisty: OK / UWAGA / BŁĄD + krótki komentarz. Zapisz rzeczywisty czas pracy (stoper albo pole „Czas pracy”). "
    ."Po kontroli wyślij status w wątku „Beefmarks – statusy kontroli sklepu” na sklep@beefmarks.pl (przycisk „Status do maila”).";

$i = fn (string $text, string $expected, ?string $report = null) => ['text' => $text, 'expected' => $expected, 'report' => $report];

// ---------------------------------------------------------------- SZYBKA KONTROLA (środa, piątek)
$quick = [
    ['section' => 'A. Dostępność', 'report' => 'Dostępność stron', 'items' => [
        $i('Otwórz stronę główną, 1 kategorię, 1 kartę produktu, koszyk, kasę, Moje konto.', 'Wszystkie strony się ładują, brak błędu 404/500, brak „rozjechanego” wyglądu.'),
        $i('Otwórz panel /wp-admin.', 'Panel działa, brak czerwonych komunikatów o błędach krytycznych.'),
    ]],
    ['section' => 'B. Wymagania klientki', 'items' => [
        $i('Daty dostawy (WooCommerce): sprawdź na karcie produktu, w koszyku i w kasie.', 'Data dostawy jest zgodna z kalendarzem wysyłek (dni wolne, święta, godzina graniczna zamówień).', 'Daty dostawy'),
        $i('Daty obowiązywania „Prestiż”: sprawdź produkty/ofertę Prestiż na stronie i w panelu.', 'Daty są aktualne, oferta wyświetla się tylko w ustalonym okresie.', 'Prestiż – daty obowiązywania'),
        $i('Ceny promocyjne: sprawdź min. 3 produkty w promocji (listing + karta produktu).', 'Cena promocyjna i przekreślona cena regularna są poprawne, promocja ma właściwe daty od–do, informacja o najniższej cenie z 30 dni (Omnibus) się wyświetla.', 'Ceny promocyjne'),
        $i('Rabaty: dodaj produkt w promocji i produkt bez promocji, zastosuj aktywny kod rabatowy.', 'Rabat nalicza się poprawnie w koszyku, w kasie i w gotowym zamówieniu w panelu (sumy się zgadzają).', 'Rabaty i kupony'),
    ]],
    ['section' => 'C. Ścieżka zakupowa (zamówienie testowe)', 'report' => 'Ścieżka zakupowa i zamówienie testowe', 'items' => [
        $i('Incognito → dodaj produkt do koszyka → kasa → wybierz dostawę → płatność w trybie testowym lub kod -100% → „Zamawiam”.', 'Strona podziękowania, dokładnie JEDNO zamówienie w panelu, koszyk pusty po zakupie.'),
        $i('Sprawdź maile.', 'Klient dostał potwierdzenie zamówienia, sklep dostał powiadomienie o nowym zamówieniu.'),
        $i('Anuluj zamówienie testowe, dopisz notatkę „TEST”.', 'Status Anulowane, stan magazynowy wrócił.'),
    ]],
    ['section' => 'D. Formularze', 'report' => 'Formularze', 'items' => [
        $i('Wyślij formularz kontaktowy (z dopiskiem TEST).', 'Komunikat o wysłaniu, wiadomość doszła na skrzynkę.'),
    ]],
    ['section' => 'E. Błędy techniczne', 'report' => 'Błędy techniczne', 'items' => [
        $i('Konsola przeglądarki (F12) na stronie głównej, produkcie i w kasie.', 'Brak czerwonych błędów JS.'),
        $i('Log błędów PHP / WooCommerce → Status → Logi (fatal-errors).', 'Brak nowych błędów krytycznych od ostatniej kontroli.'),
    ]],
];

// ---------------------------------------------------------------- PEŁNA KONTROLA (poniedziałek)
$rest = 'Konto klienta, integracje, kontrola wizualna, kopie, bezpieczeństwo';
$fullB = ['section' => 'B. Wymagania klientki', 'items' => [
    $i('Daty dostawy: karta produktu, koszyk, kasa, mail potwierdzający.', 'Daty poprawne, uwzględniają dni wolne i godzinę graniczną.', 'Daty dostawy'),
    $i('„Prestiż”: wszystkie produkty/oferty Prestiż – daty obowiązywania na stronie i w panelu.', 'Daty aktualne, nic nie wisi po terminie, nic nie znika przed terminem.', 'Prestiż – daty obowiązywania'),
    $i('Ceny promocyjne: WSZYSTKIE produkty z aktywną promocją (filtr w panelu: Produkty → w promocji).', 'Ceny i daty od–do poprawne, informacja Omnibus poprawna, brak promocji „przeterminowanych”.', 'Ceny promocyjne'),
    $i('Rabaty i kupony: Marketing → Kupony – lista aktywnych kuponów, daty ważności, limity. Test: min. 2 kupony w koszyku (w tym na produkt w promocji).', 'Rabat nalicza się zgodnie z ustawieniami, sumy w koszyku = sumy w zamówieniu.', 'Rabaty i kupony'),
]];
$fullC = ['section' => 'C. Ścieżka zakupowa', 'report' => 'Ścieżka zakupowa i zamówienie testowe', 'items' => [
    $i('Wyszukiwarka: wyszukaj 3 frazy (np. nazwa produktu, „stek”, „wołowina”).', 'Trafne wyniki, brak pustej strony.'),
    $i('Filtry i sortowanie w kategorii.', 'Filtry zawężają wyniki, sortowanie po cenie działa.'),
    $i('Karta produktu: zdjęcia, galeria, opis, warianty (np. waga), stan magazynowy, przycisk „Dodaj do koszyka”.', 'Wariant zmienia cenę, brak możliwości zakupu produktu niedostępnego.'),
    $i('Koszyk: zmiana ilości, usunięcie produktu, przeliczenie sum, próg darmowej dostawy (jeśli jest).', 'Sumy przeliczają się poprawnie.'),
    $i('Dostawa: każda aktywna metoda dostawy, koszty, wybór paczkomatu na mapie.', 'Koszty zgodne z cennikiem, paczkomat zapisuje się w zamówieniu.'),
    $i('Zamówienie testowe jako GOŚĆ (incognito, tryb testowy płatności lub kod -100%).', 'Strona podziękowania, jedno zamówienie w panelu, maile do klienta i sklepu.'),
    $i('Zamówienie testowe jako ZALOGOWANY klient (konto testowe).', 'Jak wyżej + zamówienie widoczne w Moje konto → Zamówienia.'),
    $i('Zmiana statusu zamówienia testowego na „W realizacji” i „Zrealizowane” (jeśli wysyłają się maile przy statusach).', 'Maile o zmianie statusu dochodzą.'),
    $i('Anuluj zamówienia testowe, notatka „TEST”.', 'Status Anulowane, stany magazynowe wróciły.'),
]];
$fullE = ['section' => 'E. Formularze', 'report' => 'Formularze', 'items' => [
    $i('Formularz kontaktowy, zapis do newslettera, formularz zwrotu/reklamacji (jeśli jest).', 'Komunikaty sukcesu, wiadomości dochodzą, zapis widoczny w systemie newslettera.'),
    $i('Zabezpieczenie antyspamowe (reCAPTCHA / Turnstile itp.).', 'Działa i nie blokuje prawdziwego wysłania.'),
]];
$full = [
    ['section' => 'A. Dostępność i wydajność', 'report' => 'Dostępność stron', 'items' => [
        $i('Strona główna, 2 kategorie, 3 karty produktów, koszyk, kasa, Moje konto, strony informacyjne (regulamin, polityka prywatności, kontakt, dostawa).', 'Brak błędów 404/500, poprawny wygląd.'),
        $i('Czas ładowania (PageSpeed Insights lub F12 → Network) dla strony głównej i karty produktu.', 'Brak wyraźnego pogorszenia względem poprzedniej pełnej kontroli; zanotuj wynik.'),
        $i('Certyfikat SSL i przekierowania (http → https, bez www / z www).', 'Certyfikat ważny min. 14 dni, przekierowania działają.'),
        $i('Panel /wp-admin i WooCommerce → Status.', 'Brak komunikatów krytycznych.'),
    ]],
    $fullB,
    $fullC,
    ['section' => 'D. Konto klienta', 'report' => $rest, 'items' => [
        $i('Rejestracja nowego konta testowego, logowanie, wylogowanie, reset hasła.', 'Wszystkie maile dochodzą, link resetu działa.'),
        $i('Edycja danych i adresu w Moje konto.', 'Zmiany się zapisują.'),
    ]],
    $fullE,
    ['section' => 'F. Kontrola wizualna', 'report' => $rest, 'items' => [
        $i('Zrzuty ekranu: strona główna, kategoria, karta produktu, koszyk, kasa – na komputerze i telefonie.', 'Porównanie ze zrzutami z poprzedniej pełnej kontroli, brak przesunięć, nakładających się elementów, brakujących zdjęć.'),
        $i('Sprawdzenie w Chrome i Safari (iPhone) – min. strona główna i kasa.', 'Poprawny wygląd i działanie.'),
    ]],
    ['section' => 'G. Integracje', 'report' => $rest, 'items' => [
        $i('Bramka płatności – status połączenia w ustawieniach płatności.', 'Aktywna, brak błędów w logach.'),
        $i('Integracja kurierska / paczkomaty.', 'Działa, brak błędów API.'),
        $i('GA4 i Meta Pixel (np. Tag Assistant / Pixel Helper) – page_view, view_item, add_to_cart, purchase.', 'Zdarzenia wysyłają się raz, bez duplikatów.'),
        $i('Baner zgód cookies.', 'Wyświetla się, „Odrzuć” i „Akceptuj” działają.'),
        $i('Feed produktowy (Google Merchant Center / katalog Meta).', 'Feed aktualny, brak nowych odrzuconych produktów.'),
    ]],
    ['section' => 'H. Kontrola techniczna', 'report' => $rest, 'items' => [
        $i('Narzędzia → Stan witryny.', 'Brak krytycznych problemów, zanotuj wersję PHP i WordPress.'),
        $i('WooCommerce → Status → Zaplanowane działania (Action Scheduler).', 'Brak dużej liczby zaległych lub nieudanych zadań.'),
        $i('Logi błędów PHP i WooCommerce z ostatniego tygodnia.', 'Brak nowych błędów krytycznych; powtarzające się ostrzeżenia zanotować.'),
        $i('Kopie zapasowe.', 'Ostatnia kopia nie starsza niż 24 h, wykonała się poprawnie.'),
        $i('Miejsce na serwerze.', 'Zanotuj zajętość; uwaga, jeśli powyżej 80%.'),
    ]],
    ['section' => 'I. Bezpieczeństwo i SEO techniczne', 'report' => $rest, 'items' => [
        $i('Użytkownicy → lista administratorów.', 'Brak nieznanych kont z uprawnieniami admina.'),
        $i('Skan bezpieczeństwa (wtyczka zabezpieczająca).', 'Brak wykrytych zagrożeń.'),
        $i('Lista dostępnych aktualizacji.', 'Zanotuj; poprawki bezpieczeństwa oznaczone jako pilne wgrać od razu (z kopią zapasową przed).'),
        $i('Sitemap (/sitemap_index.xml) i robots.txt.', 'Dostępne, nic ważnego nie jest zablokowane.'),
        $i('Google Search Console (jeśli dostęp).', 'Brak nowych błędów indeksowania i ręcznych działań.'),
    ]],
];

// ---------------------------------------------------------------- AKTUALIZACJE (2. poniedziałek miesiąca)
$updates = [
    ['section' => 'Aktualizacje', 'report' => 'Aktualizacje', 'items' => [
        $i('Zrób pełną kopię zapasową (pliki + baza) i sprawdź, że się zapisała.', 'Kopia zapisana i możliwa do przywrócenia.'),
        $i('Spisz aktualne wersje: WordPress, WooCommerce, motyw, wszystkie wtyczki.', 'Lista wersji „przed” zapisana w notatce.'),
        $i('Przeczytaj listy zmian dla dużych aktualizacji (zwłaszcza WooCommerce i wtyczek płatności/dostaw).', 'Wiadomo, co się zmienia i na co uważać.'),
        $i('Duże wersje (np. WooCommerce x.0) najpierw na kopii sklepu (staging).', 'Na kopii sklepu wszystko działa.'),
        $i('Aktualizuj po kolei: wtyczki → motyw → WordPress. Nie wszystko naraz.', 'Każda aktualizacja zakończona bez błędu.'),
        $i('Po aktualizacji: wyczyść cache.', 'Cache wyczyszczony, strona pokazuje aktualną wersję.'),
        $i('Wykonaj punkty B, C i E z PEŁNEJ KONTROLI (wymagania klientki, ścieżka zakupowa, formularze) – działy poniżej.', 'Wszystkie punkty B, C i E sprawdzone.'),
        $i('Sprawdź logi błędów PHP i konsolę JS.', 'Brak nowych błędów po aktualizacji.'),
        $i('Zapisz listę: co zaktualizowano, z jakiej wersji na jaką (w notatce zadania – trafi do statusu i podsumowania miesiąca).', 'Lista z wersjami zapisana w notatce.'),
        $i('Jeśli coś przestało działać – przywróć kopię lub poprzednią wersję wtyczki i zgłoś w statusie.', 'Sklep działa jak przed aktualizacją albo problem zgłoszony.'),
    ]],
    $fullB,
    $fullC,
    $fullE,
];

// ---------------------------------------------------------------- PODSUMOWANIE MIESIĄCA (ostatni dzień roboczy)
$summary = [
    ['section' => 'Podsumowanie miesiąca', 'report' => 'Podsumowanie', 'items' => [
        $i('Liczba kontroli (pełne / szybkie) z datami.', 'Zgodna z listą zadań w miesiącu.'),
        $i('Łączny czas pracy z podziałem: kontrole, aktualizacje, poprawki.', 'Czas wpisany przy każdym zadaniu.'),
        $i('Lista aktualizacji (WordPress, WooCommerce, motyw, wtyczki – wersje).', 'Wersje „z → na” przepisane z zadania aktualizacji.'),
        $i('Wykryte problemy: naprawione / czekające na decyzję klientki.', 'Każdy problem ma opisany stan.'),
        $i('Stan techniczny: wersja PHP, kopie zapasowe, miejsce na serwerze, wynik PageSpeed.', 'Dane z ostatniej pełnej kontroli.'),
        $i('Rekomendacje na kolejny miesiąc.', 'Min. 1 konkretna rekomendacja.'),
        $i('Wyślij mail z podsumowaniem na sklep@beefmarks.pl (przycisk „Status do maila” przygotuje szkic).', 'Mail wysłany w wątku statusów.'),
    ]],
];

// ---------------------------------------------------------------- start: 17.12.2026
$start = array_merge($full, [
    ['section' => 'S. Kontrola startowa', 'report' => 'Start projektu', 'items' => [
        $i('Zrzuty ekranu bazowe: strona główna, kategoria, karta produktu, koszyk, kasa – komputer i telefon.', 'Zrzuty zapisane jako punkt odniesienia do kolejnych pełnych kontroli.'),
        $i('Spis wtyczek i wersji: WordPress, WooCommerce, motyw, wszystkie wtyczki.', 'Lista zapisana w notatce.'),
        $i('Konto testowe klienta w sklepie.', 'Konto założone, dane logowania zapisane w zakładce Dostępy.'),
        $i('Aktualizacje: tylko pilne poprawki bezpieczeństwa (z kopią zapasową przed).', 'Bez innych zmian w sklepie w szczycie świątecznym.'),
        $i('Pierwszy mail statusowy – otwiera wątek „Beefmarks – statusy kontroli sklepu”.', 'Mail wysłany na sklep@beefmarks.pl.'),
    ]],
]);

$desc = fn (string $time, string $extra = '') => trim("Czas: ok. $time. $extra")."\n\n".$rules;

return [
    'client' => [
        'name' => 'Beefmarks',
        'website_url' => 'https://beefmarks.pl',
        'contact_email' => 'sklep@beefmarks.pl',
        'admin_url' => 'https://beefmarks.pl/wp-admin',
        'industry' => 'Sklep internetowy (WooCommerce)',
        'notes' => "REGULARNA KONTROLA SKLEPU (WordPress + WooCommerce)\n"
            ."Ustalone z klientką: kontrole 3 razy w tygodniu (pon – pełna, śr i pt – szybka), aktualizacje WordPressa i wtyczek raz w miesiącu (2. poniedziałek), status po każdej kontroli, podsumowanie w ostatni dzień roboczy miesiąca.\n"
            ."Statusy: JEDEN wątek mailowy „Beefmarks – statusy kontroli sklepu” na sklep@beefmarks.pl.\n"
            ."Testowe zamówienia: tryb testowy płatności albo kod rabatowy -100%, w oknie incognito; po teście anulować i dopisać notatkę „TEST”.\n"
            ."Przy każdym zadaniu zapisać rzeczywisty czas pracy (do raportu miesięcznego). Każdy punkt checklisty: OK / UWAGA / BŁĄD + krótki komentarz.\n"
            ."Jeśli termin wypada w dzień wolny – zadanie przechodzi na najbliższy dzień roboczy.",
    ],

    // Stały harmonogram tygodniowy – od stycznia 2027
    'templates' => [
        ['title' => 'Beefmarks – pełna kontrola sklepu', 'kind' => 'full', 'frequency' => 'weekly', 'weekdays' => [1], 'starts_on' => '2027-01-01',
            'description' => $desc('1,5–2 h'), 'checklist' => $full],
        ['title' => 'Beefmarks – szybka kontrola sklepu', 'kind' => 'quick', 'frequency' => 'weekly', 'weekdays' => [3, 5], 'starts_on' => '2027-01-01',
            'description' => $desc('45–60 min'), 'checklist' => $quick],
        ['title' => 'Beefmarks – aktualizacje WordPressa i wtyczek', 'kind' => 'updates', 'frequency' => 'nth_weekday', 'nth' => 2, 'weekdays' => [1], 'starts_on' => '2027-01-01',
            'description' => $desc('1,5–2,5 h', 'Dodatkowo do pełnej kontroli z tego dnia. W styczniu 2027 obejmuje też aktualizacje przeniesione z grudnia.'), 'checklist' => $updates],
        ['title' => 'Beefmarks – podsumowanie miesiąca', 'kind' => 'summary', 'frequency' => 'last_workday', 'starts_on' => '2027-01-01',
            'description' => "Czas: ok. 30–45 min. Zbierz dane ze wszystkich zadań w miesiącu i wyślij mail na sklep@beefmarks.pl (przycisk „Status do maila” przygotuje szkic z liczbą kontroli, czasem pracy, aktualizacjami i problemami).",
            'checklist' => $summary],
    ],

    // Grudzień 2026 – plan startowy (od połowy miesiąca); 24–26.12 wolne
    'tasks' => [
        ['date' => '2026-12-17', 'title' => 'Beefmarks – KONTROLA STARTOWA (pełna)', 'kind' => 'full', 'checklist' => $start,
            'description' => $desc('2–3 h', 'Pełna kontrola + zrzuty ekranu bazowe + spis wtyczek i wersji + konto testowe klienta. Tylko pilne poprawki bezpieczeństwa. Pierwszy mail statusowy (otwiera wątek).')],
        ['date' => '2026-12-18', 'title' => 'Beefmarks – szybka kontrola sklepu', 'kind' => 'quick', 'checklist' => $quick,
            'description' => $desc('45–60 min', 'NACISK: daty dostawy przed świętami, ostatni dzień zamówień na święta.')],
        ['date' => '2026-12-21', 'title' => 'Beefmarks – pełna kontrola sklepu', 'kind' => 'full', 'checklist' => $full,
            'description' => $desc('1,5–2 h')],
        ['date' => '2026-12-23', 'title' => 'Beefmarks – szybka kontrola sklepu', 'kind' => 'quick', 'checklist' => $quick,
            'description' => $desc('45–60 min', 'NACISK: daty dostawy i komunikaty świąteczne, promocje kończące się przed świętami.')],
        ['date' => '2026-12-28', 'title' => 'Beefmarks – pełna kontrola sklepu', 'kind' => 'full', 'checklist' => $full,
            'description' => $desc('1,5–2 h', 'NACISK: wyłączenie lub zmiana świątecznych promocji, dat i komunikatów.')],
        ['date' => '2026-12-30', 'title' => 'Beefmarks – szybka kontrola sklepu', 'kind' => 'quick', 'checklist' => $quick,
            'description' => $desc('45–60 min')],
        ['date' => '2026-12-31', 'title' => 'Beefmarks – szybka kontrola sklepu', 'kind' => 'quick', 'checklist' => $quick,
            'description' => $desc('45–60 min')],
        ['date' => '2026-12-31', 'title' => 'Beefmarks – podsumowanie grudnia', 'kind' => 'summary', 'checklist' => $summary,
            'description' => "Czas: ok. 30–45 min. Podsumowanie za okres niepełny (od 17.12.2026) – zaznacz to w mailu. Aktualizacje za grudzień przeniesione na pon. 11.01.2027 (bez zmian w sklepie w szczycie świątecznym)."],
    ],
];
