<?php

namespace Tests\Feature;

use App\Models\AuditBatch;
use App\Models\User;
use App\Models\WebAudit;
use App\Services\WebAudit\AiPageReviewer;
use App\Services\WebAudit\AuditReportBuilder;
use App\Services\WebAudit\BotWall;
use App\Services\WebAudit\BrowserConsentCheck;
use App\Services\WebAudit\PageInspector;
use App\Services\WebAudit\PageSpeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Szczegółowa analiza strony: wybór podstron, błędy w kodzie, mobile/desktop, przegląd treści AI, raport. */
class DetailedAuditTest extends TestCase
{
    use RefreshDatabase;

    private function fakeSchoolSite(): void
    {
        config(['adpilot.pagespeed.enabled' => false]);
        $header = '<header class="elementor-location-header"><div class="elementor-hidden-mobile"><a href="tel:%20500 600 700">500 600 700</a></div>'
            .'<nav><ul class="menu"><li><a href="#">Korepetycje</a><ul>'.str_repeat('<li><a href="/k">Przedmiot</a></li>', 9).'</ul></li>'
            .'<li><a href="https://szkola.example/oferta/">Oferta</a></li><li><a href="https://szkola.example/kontakt/">Zapisy i kontakt</a></li></ul></nav>'
            .'<div class="elementor-hidden-mobile"><a class="elementor-button" href="tel:500600700">Umów wizytę</a></div></header>';
        $footer = '<footer><a href="/polityka/">Polityka prywatności</a> <a href="/platnosci/">Płatności i odwoływanie zajęć</a> @2025 Szkoła</footer>';
        $head = fn ($title, $ver = '4.3.5', $lang = 'pl') => '<!doctype html><html lang="'.$lang.'"><head><title>'.$title.'</title><meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<meta property="og:site_name" content="Mój Blog"><meta name="google-site-verification" content="google-site-verification=abc123">'
            .'<link rel="stylesheet" href="https://szkola.example/wp-content/plugins/elementor/assets/css/frontend.min.css?ver='.$ver.'"></head><body>';

        $home = $head('Szkoła – korepetycje').$header
            .'<form role="search"><input type="search" placeholder="Search..."></form><span class="screen-reader-text">Skip to content</span>'
            .'<main><img src="/wp-content/uploads/hero.png" loading="lazy" alt="Uczniowie"><h1>Korepetycje online</h1><h2>Jak Wygląda Rozliczenie Zajęć?</h2><h4>Cennik</h4><h2>Czy Muszę Coś Podpisywać?</h2>'
            .'<a class="button" href="/oferta/">Read more</a><a href="https://facebook.com/szkola"><i class="fab"></i></a><a href="https://instagram.com/szkola"><i class="fab"></i></a>'
            .'<a href="http://szkola.example/product/fizyka-sprawdziany/">Fizyka – sprawdziany (Poziom Podstawowy)</a>'
            .'<a href="http://szkola.example/product/fizyka-sprawdziany/">Fizyka – sprawdziany (Poziom Rozszerzony)</a>'
            .'<span class="elementor-counter-number" data-to-value="1800">0</span>'
            .'<img src="https://szkola.example/wp-content/uploads/Zrzut-ekranu-2026-07-08.png" alt="Partner"><img src="/a.png" alt="Partner"><img src="/b.png" alt="Partner"><img src="/c.png" alt="Partner"><img src="/d.jpg"><img src="/e.jpg" alt=""><img src="/ikona.png" width="24" height="24">'
            .'<ul><li>Pierwszy</li><li></li></ul><p>Napisz: <a href="mailto:kontakt@inna-firma.pl">kontakt@inna-firma.pl</a></p>'
            .'<form><input type="text" name="imie" placeholder="Imię"><input type="text" name="telefon" placeholder="Telefon"><input type="email" name="email" placeholder="E-mail">'
            .'<select name="przedmiot"><option>Matematyka</option><option>Fizyka</option></select>'
            .'<label><input type="checkbox" name="zgoda"> Akceptuję Regulamin</label><button>Wyślij</button></form></main>'
            .'<noscript><img height="1" width="1" src="https://www.facebook.com/tr?id=123&ev=PageView&noscript=1"></noscript>'.$footer.'</body></html>';
        $offer = $head('Oferta', '4.3.4', 'en-US').$header.'<main><h1>Oferta</h1><p>'.str_repeat('Zajęcia z doświadczonymi nauczycielami: Łódź, Gdańsk, Kraków, Poznań, Wrocław, Białystok. ', 2).'</p><a href="https://szkola.example/oferta/matematyka-matura/">Matematyka – matura rozszerzona</a></main>'
            .'<footer><a href="/polityka/">Polityka prywatności</a></footer></body></html>';
        $detail = $head('Matematyka – matura').$header.'<main><h1>Matematyka – matura rozszerzona</h1><p>Cena 85 zł / 60 min.</p></main>'.$footer.'</body></html>';
        $contact = $head('Kontakt').$header.'<main><h1>Zapisy i kontakt</h1><p>NIP 1234567890, REGON 123456789</p></main>'.$footer.'</body></html>';

        // Zdjęcie 3000×2000 px w PNG, 900 KB – serwer zwraca pierwsze 128 KB (Range)
        $png = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 3000, 2000)."\x08\x02\x00\x00\x00".'CRC0';
        $png .= str_repeat("\0", 131072 - strlen($png));

        Http::fake(function (Request $r) use ($home, $offer, $detail, $contact, $png) {
            $u = $r->url();
            $html = fn ($b) => Http::response($b, 200, ['Content-Type' => 'text/html; charset=UTF-8']);

            return match (true) {
                $u === 'https://szkola.example/wp-content/uploads/hero.png' => Http::response($png, 206, ['Content-Type' => 'image/png', 'Content-Range' => 'bytes 0-131071/921600']),
                $u === 'https://szkola.example/', $u === 'https://szkola.example' => $html($home),
                $u === 'https://szkola.example/oferta/' => $html($offer),
                $u === 'https://szkola.example/oferta/matematyka-matura/' => $html($detail),
                $u === 'https://szkola.example/kontakt/' => $html($contact),
                $u === 'http://szkola.example/' => Http::response('', 301, ['Location' => 'https://szkola.example/']),
                default => Http::response('', 404),
            };
        });
    }

    public function test_inspector_picks_key_pages_and_finds_code_and_mobile_problems(): void
    {
        $this->fakeSchoolSite();
        $r = app(PageInspector::class)->inspect('https://szkola.example');

        $this->assertSame(['home', 'offer', 'detail', 'contact'], array_keys($r['pages']));
        $this->assertSame('https://szkola.example/oferta/matematyka-matura/', $r['pages']['detail']['url']);

        $titles = collect($r['findings'])->keyBy('title');
        $has = fn (string $part) => $this->assertTrue($titles->keys()->contains(fn ($t) => str_contains($t, $part)), "Brak uwagi: $part\n".$titles->keys()->implode("\n"));

        $this->assertFalse($titles->has('Różne pozycje prowadzą pod ten sam adres'), 'różne nazwy linków do tej samej podstrony to normalna praktyka (SEO) – nie zgłaszamy');
        $has('„Mój Blog”');
        $has('Adres e-mail w innej domenie');
        $has('Linki wewnętrzne przez http://');
        $has('Błędnie zapisane linki telefoniczne');
        $has('„@2025”');
        $has('podwójny prefiks');
        $has('Piksel Facebooka');
        $has('Różne wersje plików na podstronach (elementor)');
        $has('ten sam opis „Partner”');
        $this->assertFalse($titles->keys()->contains(fn ($t) => str_contains($t, 'robocze pliki')), 'nie komentujemy nazw plików graficznych');
        $has('Liczniki mają w kodzie wartość 0');
        $has('Pusty punkt na liście');
        $has('Każde Słowo Wielką Literą');
        $has('Pola formularza bez widocznych etykiet');
        $has('Pole telefonu nie włącza klawiatury numerycznej');
        $has('Zgoda w formularzu bez linku');
        $has('brak adresu firmy');
        $this->assertFalse($titles->keys()->contains(fn ($t) => str_contains($t, 'Stopka różni się')), 'różna stopka bywa celowa – nie zgłaszamy');
        $has('Obrazy bez opisu (alt)');
        $has('prawdopodobnie nie ma numeru');
        $has('Pozycje menu z rozwijaną listą nie mają adresu');
        $has('Bardzo długie podmenu');
        $has('tylko dzwonią');

        // język, nagłówki, dostępność
        $has('Teksty po angielsku na polskiej stronie');
        $this->assertStringContainsString('Read more', $titles['Teksty po angielsku na polskiej stronie']['evidence']);
        $has('Teksty po angielsku ukryte w kodzie');
        $this->assertStringContainsString('Skip to content', $titles['Teksty po angielsku ukryte w kodzie']['evidence']);
        $this->assertStringContainsString('placeholder', $titles['Teksty po angielsku ukryte w kodzie']['evidence']);
        $has('lang="en-US"');
        $has('Przeskoki poziomów nagłówków');
        $this->assertStringContainsString('H2 → H4', $titles['Przeskoki poziomów nagłówków']['evidence']);
        $has('Linki bez nazwy');

        // obrazy i wydajność
        $has('Ciężkie zdjęcia');
        $has('Zdjęcia w rozdzielczości prosto z aparatu');
        $has('Zdjęcia zapisane jako PNG');
        $has('Główne zdjęcie na górze strony ładuje się z opóźnieniem');
        $has('Niedziałające obrazki');
        $this->assertSame('perf', $titles['Ciężkie zdjęcia (1 plik powyżej 250 KB)']['section']);
        $hero = $r['performance']['images'][0];
        $this->assertSame([900, 3000, 'PNG'], [$hero['kb'], $hero['width'], $hero['format']]);
        $this->assertGreaterThan(400, $hero['saving_kb']);
        $this->assertSame('Strona główna', $r['performance']['pages'][0]['label']);
        $this->assertArrayNotHasKey('raw', $r['pages']['home']);

        $this->assertSame('mobile', $titles['Pozycje menu z rozwijaną listą nie mają adresu']['section']);
        $this->assertTrue($titles['Pozycje menu z rozwijaną listą nie mają adresu']['verify']);
    }

    public function test_detailed_report_with_ai_review_and_public_view(): void
    {
        $this->fakeSchoolSite();
        config(['adpilot.ai.api_key' => 'test-key']);
        $this->app->bind(AiPageReviewer::class, fn () => new class extends AiPageReviewer
        {
            protected function request(string $system, string $prompt): ?string
            {
                // prompt zawiera treść podstron i listę uwag automatu
                if (! str_contains($prompt, 'Matematyka – matura rozszerzona') || ! str_contains($prompt, 'already_found_by_automation')) {
                    return null;
                }

                return json_encode([
                    'company' => ['name' => 'Szkoła Example', 'industry' => 'korepetycje online', 'audience' => 'rodzice uczniów'],
                    'summary' => 'Strona ma bogatą ofertę, ale mylące linki i dwie nazwy firmy.',
                    'strengths' => ['Ceny podane przy każdej ofercie'],
                    'findings' => [
                        ['page' => 'home', 'group' => 'Spójność i wiarygodność', 'severity' => 'pilne', 'title' => 'Dwie nazwy firmy na jednej stronie',
                            'description' => 'Logo mówi „Szkoła”, a e-mail to inna-firma.pl.', 'evidence' => 'kontakt@inna-firma.pl', 'fix' => 'Dodać zdanie o marce.', 'verify' => false],
                        ['page' => 'offer', 'group' => 'Oferta i ceny', 'severity' => 'drobne', 'title' => 'Literówki i styl',
                            'description' => '„Menadżera” → menedżera.', 'evidence' => '', 'fix' => 'Poprawić.', 'verify' => false],
                        ['page' => 'about', 'group' => 'X', 'severity' => 'srednie', 'title' => 'Uwaga o nieistniejącej podstronie', 'description' => 'Trafia do „Cała strona”.', 'evidence' => '', 'fix' => '', 'verify' => true],
                    ],
                    'proposals' => [['title' => 'Konfigurator „Dobierz zajęcia i sprawdź koszt”', 'what' => 'Wybór przedmiotu i celu.', 'steps' => ['Przedmiot', 'Cel', 'Wynik'],
                        'benefit' => 'Odpowiada na pytanie o koszt.', 'needs_from_client' => 'Cennik.', 'implementation' => 'Calculated Fields Form.', 'effort' => 'M']],
                    'checklist' => ['Czy kliknięcie „Fizyka – sprawdziany (Poziom Podstawowy)” otwiera właściwą kartę?'],
                ], JSON_UNESCAPED_UNICODE);
            }
        });

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->post('/audits', ['url' => 'szkola.example', 'name' => 'Szkoła Example'])->assertRedirect();
        $audit = WebAudit::first();
        $this->assertSame('done', $audit->status, (string) $audit->error);
        $this->assertArrayNotHasKey('error', $audit->areas['tracking'], 'pomiar sprawdzony na stronie głównej');

        $r = $audit->report;
        $this->assertSame(2, $r['version']);
        $this->assertSame('korepetycje online', $r['industry']);
        $keys = array_column($r['sections'], 'key');
        $this->assertSame(['home', 'offer', 'detail', 'contact', 'site', 'legal', 'code', 'perf', 'mobile'], $keys);
        $this->assertContains('przeskok z H2', array_column($r['pages'][0]['outline'], 'problem'));

        $all = collect($r['sections'])->flatMap(fn ($s) => collect($s['groups'])->flatMap(fn ($g) => $g['findings']));
        $brand = $all->firstWhere('title', 'Dwie nazwy firmy na jednej stronie');
        $this->assertMatchesRegularExpression('/^1.[12]$/', $brand['id'], 'pilna uwaga AI na początku sekcji strony głównej');
        $this->assertSame('site', $all->firstWhere('title', 'Uwaga o nieistniejącej podstronie')['page']);
        $this->assertSame($all->count(), array_sum($r['counts']));
        $this->assertSame($r['counts']['pilne'], count($r['plan']['now']));
        $this->assertSame('Konfigurator „Dobierz zajęcia i sprawdź koszt”', $r['proposals'][0]['title']);
        $this->assertStringContainsString('Fizyka – sprawdziany', $r['checklist'][0]);
        $this->assertTrue($all->contains(fn ($f) => $f['group'] === 'Bezpieczeństwo'), 'uwagi z dziedzin technicznych w sekcji Kod i technika');

        $this->get("/audits/{$audit->id}")->assertOk()->assertInertia(fn ($p) => $p->component('audits/show')->where('report.version', 2)->missing('audit.report'));

        auth()->logout();
        $token = $audit->getRawOriginal('token');
        $this->get("/audyt/{$token}")->assertOk()
            ->assertSee('Szkoła Example – szczegółowa analiza strony')
            ->assertSee('Zakres i metoda')
            ->assertSee('Dwie nazwy firmy na jednej stronie')
            ->assertSee('Telefon a komputer')
            ->assertSee('Plan działań')
            ->assertSee('Propozycje rozbudowy')
            ->assertSee('Checklista do sprawdzenia na telefonie i komputerze')
            ->assertSee('do potwierdzenia')
            ->assertSee('Wydajność i szybkość')
            ->assertSee('Najcięższe obrazy')
            ->assertSee('Załącznik: struktura nagłówków');
        $this->get("/audyt/{$token}/pdf")->assertOk();
    }

    public function test_pagespeed_parse_and_report_findings(): void
    {
        $lh = [
            'categories' => [
                'performance' => ['score' => 0.38, 'auditRefs' => [['id' => 'render-blocking-resources', 'weight' => 0], ['id' => 'modern-image-formats', 'weight' => 0], ['id' => 'largest-contentful-paint', 'weight' => 25]]],
                'accessibility' => ['score' => 0.81, 'auditRefs' => [['id' => 'color-contrast', 'weight' => 7], ['id' => 'html-has-lang', 'weight' => 7]]],
                'best-practices' => ['score' => 0.92, 'auditRefs' => [['id' => 'errors-in-console', 'weight' => 1]]],
                'seo' => ['score' => 0.9, 'auditRefs' => []],
            ],
            'audits' => [
                'largest-contentful-paint' => ['score' => 0.1, 'numericValue' => 6400],
                'first-contentful-paint' => ['numericValue' => 2900],
                'speed-index' => ['numericValue' => 5100],
                'total-blocking-time' => ['numericValue' => 820],
                'cumulative-layout-shift' => ['numericValue' => 0.31],
                'server-response-time' => ['numericValue' => 1250],
                'total-byte-weight' => ['numericValue' => 4_404_019],
                'dom-size' => ['numericValue' => 2100],
                'render-blocking-resources' => ['score' => 0, 'title' => 'Wyeliminuj zasoby blokujące renderowanie', 'description' => 'Zasoby blokują pierwsze wyrenderowanie strony. [Więcej informacji](https://x)',
                    'details' => ['overallSavingsMs' => 1830, 'items' => [['url' => 'https://szkola.example/wp-includes/js/jquery/jquery.min.js', 'totalBytes' => 90000, 'wastedMs' => 900]]]],
                'modern-image-formats' => ['score' => 0.2, 'title' => 'Wyświetlaj obrazy w formatach nowej generacji', 'description' => 'WebP i AVIF.',
                    'details' => ['overallSavingsMs' => 600, 'overallSavingsBytes' => 812_000, 'items' => [['url' => 'https://szkola.example/hero.png', 'totalBytes' => 921600, 'wastedBytes' => 700000]]]],
                'color-contrast' => ['score' => 0, 'title' => 'Kolory tła i pierwszego planu mają niewystarczający współczynnik kontrastu', 'description' => 'Tekst o niskim kontraście jest trudny do odczytania.',
                    'details' => ['items' => [['node' => ['nodeLabel' => 'Zapisz się']], ['node' => ['nodeLabel' => 'Cennik']], ['node' => ['nodeLabel' => 'Stopka']]]]],
                'html-has-lang' => ['score' => 1],
                'errors-in-console' => ['score' => 0, 'title' => 'W konsoli zostały zarejestrowane błędy przeglądarki', 'description' => 'Błędy w konsoli.', 'details' => ['items' => [['description' => 'Uncaught TypeError']]]],
            ],
        ];
        $ps = PageSpeed::parse($lh);
        $this->assertSame([38, 81, 92, 90], [$ps['performance'], $ps['accessibility'], $ps['best_practices'], $ps['seo']]);
        $this->assertSame([6.4, 2.9, 820, 0.31, 1250, 4301], [$ps['lcp_s'], $ps['fcp_s'], $ps['tbt_ms'], $ps['cls'], $ps['ttfb_ms'], $ps['total_kb']]);
        $this->assertSame(['render-blocking-resources', 'modern-image-formats'], array_column($ps['opportunities'], 'id'));
        $this->assertSame('Zasoby blokują pierwsze wyrenderowanie strony.', $ps['opportunities'][0]['description'], 'bez linku „Więcej informacji”');
        $this->assertSame(793, $ps['opportunities'][1]['savings_kb']);
        $this->assertSame('color-contrast', $ps['accessibility_fails'][0]['id']);
        $this->assertSame(3, $ps['accessibility_fails'][0]['count']);

        $audit = new WebAudit(['url' => 'https://szkola.example', 'name' => 'Szkoła']);
        $report = app(AuditReportBuilder::class)->build($audit, ['speed' => ['score' => 38, 'pagespeed' => $ps, 'desktop' => ['performance' => 74] + $ps]], null, null);
        $all = collect($report['sections'])->flatMap(fn ($s) => collect($s['groups'])->flatMap(fn ($g) => $g['findings']));
        $perf = collect($report['sections'])->firstWhere('key', 'perf');
        $this->assertSame(['Wyniki Google PageSpeed', 'Możliwości przyspieszenia (Google PageSpeed)'], array_column($perf['groups'], 'title'));
        $this->assertSame('pilne', $all->firstWhere('title', 'Strona ładuje się wolno na telefonie')['sev']);
        $this->assertStringContainsString('na komputerze: 74/100', $all->firstWhere('title', 'Strona ładuje się wolno na telefonie')['text']);
        $this->assertSame('srednie', $all->firstWhere('title', 'Wyeliminuj zasoby blokujące renderowanie')['sev']);
        $this->assertStringContainsString('jquery.min.js', $all->firstWhere('title', 'Wyeliminuj zasoby blokujące renderowanie')['evidence']);
        $this->assertSame('srednie', $all->firstWhere('title', 'Kolory tła i pierwszego planu mają niewystarczający współczynnik kontrastu')['sev']);
        $this->assertNotNull($all->first(fn ($f) => str_starts_with($f['title'], 'Treść „skacze”')));
        $this->assertSame(74, $report['performance']['desktop']['performance']);
    }

    /** Hosting z limitem zapytań: po kilku pobraniach pokazuje ekran weryfikacji – nie wolno go oceniać jak treści. */
    public function test_verification_screen_is_not_reported_as_site_content(): void
    {
        Sleep::fake();
        $wall = '<!doctype html><html><head><title>One moment, please...</title></head><body><h1>Please wait while your request is being verified...</h1><script>/* challenge */</script></body></html>';
        $this->assertSame('zabezpieczenie hostingu', BotWall::detect($wall));
        $this->assertNull(BotWall::detect('<html><title>Firma</title><body>'.str_repeat('Treść strony. ', 4000).'One moment, please...</body></html>'), 'duża zwykła strona to treść');

        // Zabezpieczenie: 'all' – blokuje od pierwszego zapytania, liczba – blokuje szkołę po tylu zapytaniach
        $block = 'all';
        $count = 0;
        Http::fake(function (Request $r) use (&$block, &$count, $wall) {
            $blocked = $block === 'all' || (str_contains($r->url(), 'szkola.example') && ++$count > $block);

            return $blocked ? Http::response($wall, 200, ['Content-Type' => 'text/html']) : null; // null = dalej obsługuje fałszywa strona szkoły
        });
        $this->fakeSchoolSite();

        // a) blokada od pierwszego zapytania – audyt kończy się czytelnym komunikatem, bez fałszywych uwag
        config(['adpilot.pagespeed.enabled' => false]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->post('/audits', ['url' => 'blokada.example']);
        $audit = WebAudit::first();
        $this->assertSame('failed', $audit->status);
        $this->assertStringContainsString('ekran weryfikacji (zabezpieczenie hostingu)', $audit->error);
        $this->assertNull($audit->report);
        $this->assertSame('zabezpieczenie hostingu', $audit->areas['tracking']['blocked'], 'brak „braku GA4” – pomiar nieoceniony');
        Sleep::assertSlept(fn ($d) => $d->totalSeconds >= 8, 3); // podstrony: 8 s i 20 s, przejście po stronie: 8 s

        // b) blokada po kilku zapytaniach – podstrony sprawdzone, przejście po stronie przerwane, raport z adnotacją
        $block = 25;
        $this->post('/audits', ['url' => 'szkola.example', 'name' => 'Szkoła']);
        $audit = WebAudit::latest('id')->first();
        $this->assertSame('done', $audit->status, (string) $audit->error);
        $this->assertSame('zabezpieczenie hostingu', $audit->report['blocked']);
        $this->assertSame(['home', 'offer', 'detail', 'contact'], array_column($audit->report['pages'], 'role'));
        $titles = collect($audit->report['sections'])->flatMap(fn ($s) => collect($s['groups'])->flatMap(fn ($g) => $g['findings']))->pluck('title');
        $this->assertFalse($titles->contains(fn ($t) => preg_match('/ekran weryfik|one moment|being verified|zabezpieczeni/iu', $t)), 'ekran weryfikacji nie jest uwagą');
        auth()->logout();
        $this->get('/audyt/'.$audit->getRawOriginal('token'))->assertOk()->assertSee('Uwaga o zabezpieczeniu serwera');
    }

    public function test_report_without_ai_has_template_proposals_and_old_audits_still_render(): void
    {
        $this->fakeSchoolSite();
        config(['adpilot.ai.api_key' => null]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->post('/audits', ['url' => 'szkola.example']);
        $audit = WebAudit::first();

        $this->assertNull($audit->report['ai_model']);
        $this->assertNotEmpty($audit->report['proposals']);
        $this->assertContains('Przyklejony pasek kontaktu na telefonie', array_column($audit->report['proposals'], 'title'));
        $this->assertStringContainsString('Sprawdziliśmy 4 podstrony', $audit->report['summary']);

        // audyt sprzed zmiany (bez raportu) – raport składa się z wyników technicznych
        $audit->update(['report' => null]);
        auth()->logout();
        $this->get('/audyt/'.$audit->getRawOriginal('token'))->assertOk()->assertSee('Kod i technika');
    }

    public function test_audit_can_be_deleted_from_the_list(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $audit = WebAudit::create(['url' => 'https://gpi-tanks.com/', 'status' => 'done', 'score' => 65, 'token' => 'tajny-token']);
        $this->get('/audits')->assertOk();

        $this->delete("/audits/{$audit->id}")->assertRedirect('/audits');
        $this->assertDatabaseMissing('web_audits', ['id' => $audit->id]);
        auth()->logout();
        $this->get('/audyt/tajny-token')->assertNotFound(); // link dla klienta przestaje działać
    }

    /** <div class="header"> w sekcji treści to nagłówek sekcji, a nie górny pasek witryny – jego H2 liczą się do struktury strony. */
    public function test_section_header_class_is_not_site_header(): void
    {
        config(['adpilot.pagespeed.enabled' => false]);
        $html = '<!doctype html><html lang="pl"><head><title>Select</title><meta name="viewport" content="width=device-width"></head><body>'
            .'<header class="site-header"><nav><a href="/">Start</a></nav></header>'
            .'<section><div class="content"><h1>Linia Select</h1></div></section>'
            .'<section><div class="header"><h2>Czym jest Select?</h2></div><div class="text"><h3>Marmurkowy deseń</h3><p>'.str_repeat('Opis. ', 60).'</p></div>'
            .'<div class="card"><div class="card-footer"><h2>Jakość ceniona za granicą</h2></div></div></section>'
            .'<article><header><h2>Dla wymagających</h2></header><footer><p>Autor</p></footer></article>'
            .'<footer><h2>Kontakt w stopce</h2></footer></body></html>';
        Http::fake(fn (Request $r) => rtrim($r->url(), '/') === 'https://naglowki.example'
            ? Http::response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']) : Http::response('', 404));

        $r = app(PageInspector::class)->inspect('https://naglowki.example');
        $zones = collect($r['pages']['home']['headings'])->pluck('zone', 'text');
        $this->assertSame('main', $zones['Czym jest Select?']);
        $this->assertSame('main', $zones['Jakość ceniona za granicą']);
        $this->assertSame('main', $zones['Dla wymagających']);
        $this->assertSame('footer', $zones['Kontakt w stopce']);
        $titles = collect($r['findings'])->where('group', 'Struktura nagłówków')->pluck('title')->implode("\n");
        $this->assertStringNotContainsString('Przeskoki poziomów', $titles);
    }

    /** Gdy jest przeglądarka, treść podstron pochodzi z kodu po skryptach – np. nagłówki dokładane przez wtyczkę formularza. */
    public function test_rendered_html_is_used_for_content_checks(): void
    {
        config(['adpilot.pagespeed.enabled' => false]);
        $raw = '<!doctype html><html lang="pl"><head><title>Kancelaria</title></head><body><main><h1>Kancelaria</h1><p>'.str_repeat('Tekst. ', 40).'</p></main></body></html>';
        Http::fake(fn (Request $r) => rtrim($r->url(), '/') === 'https://render.example'
            ? Http::response($raw, 200, ['Content-Type' => 'text/html; charset=UTF-8']) : Http::response('', 404));
        $rendered = str_replace('</main>', '<h2>Napisz do nas</h2><h4></h4><h4>Dziękujemy!</h4><img src="/a.jpg" alt=""><img src="/b.jpg"></main>', $raw);
        $this->app->bind(BrowserConsentCheck::class, fn () => new class($rendered) extends BrowserConsentCheck
        {
            public function __construct(private string $html) {}

            public function render(array $urls): array
            {
                return array_fill_keys($urls, $this->html);
            }

            public function run(string $url): ?array
            {
                return null;
            }
        });

        $r = app(PageInspector::class)->inspect('https://render.example');
        $this->assertTrue($r['pages']['home']['rendered']);
        $titles = collect($r['findings'])->keyBy('title');
        $this->assertTrue($titles->has('Puste nagłówki w kodzie'));
        $this->assertStringContainsString('pusty H4 – po nagłówku H2 „Napisz do nas”', $titles['Puste nagłówki w kodzie']['text']);
        $this->assertTrue($titles->has('Obrazy bez opisu (alt) – 2 na tej podstronie'));
    }

    /** Podstrony z frazami (wskazane w arkuszu): noindex, kilka H1, tytuł bez frazy, artykuł bez linku do oferty, kanibalizacja. */
    public function test_key_pages_get_keyword_seo_checks(): void
    {
        config(['adpilot.pagespeed.enabled' => false]);
        $page = fn (string $head, string $body) => '<!doctype html><html lang="pl"><head>'.$head.'</head><body><header class="site-header"><nav>'
            .'<a href="/oferta/prawo-pracy/">Prawo pracy</a><a href="/oferta/planowanie-sukcesji/">Planowanie sukcesji</a><a href="/kontakt/">Kontakt</a></nav></header>'
            .'<main>'.$body.'</main><footer>GSW</footer></body></html>';
        $pages = [
            'https://kancelaria.example' => $page('<title>Kancelaria prawna Kraków | GSW</title><meta name="description" content="'.str_repeat('Obsługa prawna firm. ', 6).'">',
                '<h1>Kancelaria</h1><p>'.str_repeat('Tekst o kancelarii. ', 30).'</p>'),
            'https://kancelaria.example/oferta/prawo-pracy' => $page('<title>Usługi | GSW</title><meta name="robots" content="noindex,nofollow">',
                '<h1>Oferta</h1><h1>Prawo pracy dla pracodawców</h1><p>'.str_repeat('Doradzamy pracodawcom. ', 20).'</p>'),
            'https://kancelaria.example/publikacje/sukcesja/co-z-firma-po-smierci' => $page('<title>Co z firmą po śmierci przedsiębiorcy – sukcesja | GSW</title>'
                .'<meta name="description" content="'.str_repeat('Sukcesja firmy rodzinnej krok po kroku. ', 4).'"><link rel="canonical" href="https://kancelaria.example/publikacje/sukcesja/co-z-firma-po-smierci/">',
                '<article><h1>Co z firmą po śmierci przedsiębiorcy – sukcesja</h1><p>'.str_repeat('Sukcesja firmy po śmierci właściciela wymaga planu. ', 40).'</p>'
                .'<a href="/publikacje/inne/">Inny artykuł</a></article>'),
            'https://kancelaria.example/kontakt' => $page('<title>Kontakt | GSW</title>', '<h1>Kontakt</h1><a href="tel:+48123456789">123 456 789</a>'),
        ];
        Http::fake(fn (Request $r) => isset($pages[rtrim($r->url(), '/')])
            ? Http::response($pages[rtrim($r->url(), '/')], 200, ['Content-Type' => 'text/html; charset=UTF-8']) : Http::response('', 404));

        $r = app(PageInspector::class)->inspect('https://kancelaria.example', [
            'https://kancelaria.example/oferta/prawo-pracy/', 'https://kancelaria.example/publikacje/sukcesja/co-z-firma-po-smierci/',
        ]);
        $f = collect($r['findings']);
        $key1 = $f->where('page', 'key1')->keyBy('title');
        $this->assertSame('pilne', $key1['Podstrona jest wyłączona z Google (noindex)']['sev']);
        $this->assertStringContainsString('tylko „Prawo pracy dla pracodawców”, a „Oferta”', $key1['Kilka nagłówków H1 na jednej podstronie']['fix']);
        $this->assertTrue($key1->has('Tytuł strony nie zawiera frazy z nagłówka H1'));
        $this->assertTrue($key1->has('Brak opisu strony w Google (meta description)'));
        $this->assertTrue($key1->has('Mało treści na podstronie ('.$r['pages']['key1']['seo_card']['words'].' słów)'));
        $this->assertSame('Prawo pracy dla pracodawców', $r['pages']['key1']['seo_card']['phrase']);

        $key2 = $f->where('page', 'key2')->keyBy('title');
        $this->assertSame('artykuł', $r['pages']['key2']['seo_card']['kind']);
        $this->assertStringContainsString('planowanie-sukcesji', $key2['Artykuł nie prowadzi do oferty']['fix']);
        $this->assertTrue($key2->has('Artykuł bez autora i daty publikacji'));
        $this->assertFalse($key2->has('Brak adresu kanonicznego (canonical)'));
        $this->assertFalse($key2->has('Podstrona jest wyłączona z Google (noindex)'));

        // raport wewnętrzny: karta SEO podstrony, bez propozycji rozbudowy
        $audit = WebAudit::create(['url' => 'https://kancelaria.example', 'status' => 'done', 'token' => Str::random(40), 'score' => 70, 'areas' => [],
            'audit_batch_id' => AuditBatch::create(['name' => 'Lista', 'token' => Str::random(40), 'status' => 'done'])->id]);
        $audit->update(['report' => app(AuditReportBuilder::class)->build($audit, [], $r, null)]);
        $this->get(route('public.web-audit', $audit->token))->assertOk()
            ->assertSee('NOINDEX – niewidoczna w Google')->assertSee('raport wewnętrzny')->assertDontSee('Propozycje rozbudowy')->assertDontSee('Chcesz, żebyśmy to poprawili?');
    }
    public function test_listed_page_redirecting_to_home_is_urgent_and_only_listed_pages_are_audited(): void
    {
        config(['adpilot.pagespeed.enabled' => false]);
        $home = '<!doctype html><html lang="pl"><head><title>Okna aluminiowe | Firma</title></head><body><nav><a href="/kontakt/">Kontakt</a><a href="/oferta/">Oferta</a></nav>'
            .'<main><h1>Okna i fasady</h1><p>'.str_repeat('Produkujemy okna. ', 30).'</p></main></body></html>';
        Http::fake(fn (Request $r) => match (rtrim($r->url(), '/')) {
            'https://okna.example' => Http::response($home, 200, ['Content-Type' => 'text/html; charset=UTF-8']),
            'https://okna.example/okna-aluminiowe' => Http::response('', 301, ['Location' => 'https://okna.example']),
            default => Http::response('<html><head><title>Inna</title></head><body><h1>Inna</h1></body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']),
        });

        $r = app(PageInspector::class)->inspect('https://okna.example', ['https://okna.example/okna-aluminiowe/'], true);
        $this->assertSame(['home', 'key1'], array_keys($r['pages']), 'tylko strona główna i podstrona z listy');
        $key1 = collect($r['findings'])->where('page', 'key1');
        $this->assertSame(['Podstrona z listy przekierowuje na stronę główną – tej podstrony nie ma'], $key1->pluck('title')->all(), 'bez analizy treści strony głównej jako podstrony');
        $this->assertSame('pilne', $key1->first()['sev']);
        $this->assertSame('okna aluminiowe', $r['pages']['key1']['label']);

        $this->assertSame(['home'], array_keys(app(PageInspector::class)->inspect('https://okna.example', [], true)['pages']), 'lista bez podstron: tylko strona główna');
    }
}
