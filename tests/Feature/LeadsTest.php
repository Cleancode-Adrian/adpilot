<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Lead;
use App\Models\User;
use App\Models\WebAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Pozyskiwanie klientów: Google Places → audyt → ocena → wiadomość → wysyłka → otwarcie raportu. */
class LeadsTest extends TestCase
{
    use RefreshDatabase;

    public function test_places_search_audit_message_send_and_report_view(): void
    {
        config(['adpilot.leads.places_api_key' => 'test-key', 'adpilot.leads.daily_limit' => 1, 'adpilot.pagespeed.enabled' => false, 'adpilot.browser_check.enabled' => false]);
        Client::create(['name' => 'Obecny klient', 'website_url' => 'https://klient.example', 'currency' => 'PLN']);
        $home = '<!doctype html><html lang="pl"><head><title>Kancelaria</title></head><body><main><h1>Kancelaria</h1><h1>Drugi</h1>'
            .'<p>'.str_repeat('Tekst o kancelarii. ', 30).'</p><a href="mailto:biuro@kancelaria.example">napisz</a></main></body></html>';
        Http::fake(function (Request $r) use ($home) {
            if (str_contains($r->url(), 'places.googleapis.com')) {
                $this->assertSame('test-key', $r->header('X-Goog-Api-Key')[0]);
                $this->assertSame('kancelaria prawna Poznań', $r['textQuery']);

                return Http::response(['places' => [
                    ['id' => 'p1', 'displayName' => ['text' => 'Kancelaria Alfa'], 'formattedAddress' => 'ul. Długa 1, Poznań', 'nationalPhoneNumber' => '61 111 22 33',
                        'websiteUri' => 'https://kancelaria.example/?utm_source=gmb', 'rating' => 4.8, 'userRatingCount' => 31, 'googleMapsUri' => 'https://maps.google.com/?cid=1'],
                    ['id' => 'p2', 'displayName' => ['text' => 'Mecenas Bez Strony'], 'rating' => 3.4, 'userRatingCount' => 6],
                    ['id' => 'p3', 'displayName' => ['text' => 'Tylko Facebook'], 'websiteUri' => 'https://www.facebook.com/tylko'],
                    ['id' => 'p4', 'displayName' => ['text' => 'Obecny klient'], 'websiteUri' => 'https://www.klient.example/'],
                    ['id' => 'p5', 'displayName' => ['text' => 'Zamknięta'], 'businessStatus' => 'CLOSED_PERMANENTLY'],
                ]]);
            }

            return rtrim($r->url(), '/') === 'https://kancelaria.example' ? Http::response($home, 200, ['Content-Type' => 'text/html; charset=UTF-8']) : Http::response('', 404);
        });
        $this->actingAs($user = User::factory()->create(['name' => 'Adrian', 'email' => 'ja@agencja.example']));

        $this->post('/leads/search', ['industry' => 'kancelaria prawna', 'city' => 'Poznań'])->assertSessionHasNoErrors();
        $this->assertSame(['Kancelaria Alfa', 'Mecenas Bez Strony', 'Tylko Facebook'], Lead::orderBy('id')->pluck('name')->all(), 'bez obecnego klienta i zamkniętej firmy');
        $this->post('/leads/search', ['industry' => 'kancelaria prawna', 'city' => 'Poznań']);
        $this->assertSame(3, Lead::count(), 'ponowne wyszukiwanie nie dubluje firm');

        // firma bez strony: od razu wysoka ocena i powody kontaktu; profil na Facebooku to nie strona
        $noSite = Lead::where('name', 'Mecenas Bez Strony')->first();
        $this->assertGreaterThanOrEqual(85, $noSite->score);
        $this->assertStringContainsString('nie ma własnej strony', $noSite->hooks[0]);
        $this->assertContains('Niska ocena w Google (3,4)', $noSite->hooks);
        $this->assertNull(Lead::where('name', 'Tylko Facebook')->value('website_url'));

        // audyt strony (bez AI) → ocena, powody i e-mail ze strony
        $alfa = Lead::where('name', 'Kancelaria Alfa')->first();
        $this->assertSame('https://kancelaria.example', rtrim($alfa->website_url, '/'));
        $this->assertNull($alfa->score);
        $this->post('/leads/audit-all')->assertSessionHasNoErrors();
        $alfa->refresh();
        $this->assertSame('done', $alfa->audit->status);
        $this->assertFalse($alfa->audit->options['ai']);
        $this->assertNotNull($alfa->score);
        $this->assertNotEmpty($alfa->hooks);
        $this->assertSame('biuro@kancelaria.example', $alfa->email);

        // szkic wiadomości: pytanie o zgodę (bez linku) i wersja z raportem PDF w załączniku
        $this->post("/leads/{$alfa->id}/message", ['variant' => 'ask']);
        $this->assertStringContainsString('Czy mogę go Państwu przesłać?', $alfa->refresh()->message_body);
        $this->assertStringNotContainsString('/audyt/', $alfa->message_body);
        $this->post("/leads/{$alfa->id}/message", ['variant' => 'report']);
        $alfa->refresh();
        $this->assertStringNotContainsString('/audyt/', $alfa->message_body);
        $this->assertStringContainsString('w załączniku (PDF)', $alfa->message_body);
        $this->assertTrue($alfa->attach_report);
        $this->assertStringContainsString('– '.$alfa->hooks[0], $alfa->message_body);
        $this->assertStringContainsString('Adrian', $alfa->message_body);

        // otwarcie raportu przed wysyłką (np. podgląd) się nie liczy
        Mail::fake();
        $this->post("/leads/{$noSite->id}/send")->assertSessionHasErrors('send'); // brak adresu i treści
        $this->post("/leads/{$alfa->id}/send")->assertSessionHasNoErrors();
        $alfa->refresh();
        $this->assertSame('contacted', $alfa->status);
        $this->assertTrue($alfa->followup_at->isFuture());
        $this->post("/leads/{$alfa->id}/send")->assertSessionHasErrors('send'); // drugi raz do tej samej firmy
        $noSite->update(['email' => 'mecenas@example.test', 'message_body' => 'Dzień dobry']);
        $this->post("/leads/{$noSite->id}/send")->assertSessionHasErrors('send'); // dzienny limit = 1

        // firma otwiera raport (niezalogowana) → sygnał przy leadzie i znaczek w menu
        auth()->logout();
        $this->get(route('public.web-audit', $alfa->audit->token))->assertOk();
        $this->assertSame(1, $alfa->refresh()->report_views);
        $this->assertNotNull($alfa->report_viewed_at);

        $this->actingAs($user);
        $this->get('/leads?status=contacted')->assertOk()->assertInertia(fn (Assert $p) => $p->component('leads/index')
            ->has('leads', 1)->where('leads.0.name', 'Kancelaria Alfa')->where('leads.0.report_views', 1)->where('leads_hot', 1)->where('sentToday', 1));
        $this->get(route('public.web-audit', $alfa->audit->token))->assertOk();
        $this->assertSame(1, $alfa->refresh()->report_views, 'własne podglądy się nie liczą');

        $this->patch("/leads/{$alfa->id}", ['status' => 'replied'])->assertSessionHasNoErrors();
        $this->delete("/leads/{$alfa->id}");
        $this->assertSame(0, WebAudit::count());
    }

    public function test_manual_lead_and_search_without_key(): void
    {
        config(['adpilot.leads.places_api_key' => null]);
        $this->actingAs(User::factory()->create());
        $this->post('/leads/search', ['industry' => 'fryzjer', 'city' => 'Gniezno'])->assertSessionHasErrors('industry');
        $this->post('/leads', ['name' => 'Salon X', 'website_url' => 'salon-x.pl', 'email' => 'x@salon-x.pl'])->assertSessionHasNoErrors();
        $this->post('/leads', ['name' => 'Zły adres', 'website_url' => 'to nie adres'])->assertSessionHasErrors('website_url');
        $lead = Lead::first();
        $this->assertSame('https://salon-x.pl', rtrim($lead->website_url, '/'));
        $this->get('/leads')->assertOk()->assertInertia(fn (Assert $p) => $p->where('placesReady', false)->has('leads', 1));
        $this->patch("/leads/{$lead->id}", ['status' => 'contacted'])->assertSessionHasNoErrors();
        $this->assertNotNull($lead->refresh()->contacted_at);
    }
    public function test_autopilot_imports_audits_and_sends_within_daily_limit(): void
    {
        config(['adpilot.leads.places_api_key' => 'test-key', 'adpilot.pagespeed.enabled' => false, 'adpilot.browser_check.enabled' => false,
            'adpilot.leads.from_address' => 'biuro@agencja.example', 'mail.mailers.leads.host' => 'smtp.agencja.example', 'mail.mailers.leads.username' => 'biuro@agencja.example']);
        $page = fn (string $mail) => '<!doctype html><html lang="pl"><head><title>Gabinet</title></head><body><main><h1>Gabinet</h1><h1>Drugi</h1>'
            .'<p>'.str_repeat('Tekst o gabinecie. ', 30).'</p><a href="mailto:'.$mail.'">napisz</a></main></body></html>';
        Http::fake(function (Request $r) use ($page) {
            if (str_contains($r->url(), 'places.googleapis.com')) {
                return Http::response(['places' => array_map(fn ($n) => ['id' => 'g'.$n, 'displayName' => ['text' => 'Gabinet '.$n], 'websiteUri' => "https://gabinet{$n}.example/"], [1, 2, 3, 4])]);
            }
            preg_match('~gabinet(\d)\.example~', $r->url(), $m);

            return $m && rtrim((string) parse_url($r->url(), PHP_URL_PATH), '/') === ''
                ? Http::response($page($m[1] === '4' ? 'logo@2x.png' : "kontakt@gabinet{$m[1]}.example"), 200, ['Content-Type' => 'text/html; charset=UTF-8']) : Http::response('', 404);
        });
        Mail::fake();
        $this->actingAs(User::factory()->create());
        $this->post('/leads/campaigns', ['industry' => 'gabinet stomatologiczny', 'city' => 'Gniezno'])->assertSessionHasNoErrors();
        $auto = app(\App\Services\Leads\LeadAutopilot::class);
        $monday = \Carbon\CarbonImmutable::parse('2027-01-11 10:20:00');
        $this->travelTo($monday);

        $this->assertSame('automat wyłączony', $auto->run()['skipped']);
        $this->post('/leads/auto', ['enabled' => true, 'channel' => 'email', 'daily_limit' => 2, 'variant' => 'ask', 'min_score' => 0])->assertSessionHasNoErrors();
        $this->assertSame('dzień wolny', $auto->run(\Carbon\CarbonImmutable::parse('2027-01-06 10:20:00'))['skipped'], '6 stycznia – święto');

        // 1. uruchomienie: firmy z Google + audyty; kolejka w testach działa od razu, więc pierwsza wiadomość też wychodzi
        $r = $auto->run($monday);
        $this->assertSame([4, 4], [$r['imported'], $r['audits']]);
        $this->assertSame(1, $r['sent'], 'limit 2 dziennie rozłożony na kilka godzin');
        $r = $auto->run($monday);
        $this->assertSame([0, 0, 1], [$r['imported'], $r['audits'], $r['sent']]);
        $this->assertSame(0, $auto->run($monday)['sent'], 'dzienny limit wykorzystany');

        $sent = Lead::where('status', 'contacted')->get();
        $this->assertCount(2, $sent);
        $this->assertTrue($sent->every(fn (Lead $l) => $l->sent_auto && str_contains($l->message_body, 'Czy mogę go Państwu przesłać?')));
        $this->assertSame(1, \App\Models\LeadCampaign::first()->refresh()->found > 0 ? 1 : 0);

        // następnego dnia: reszta; adres-śmieć z kodu strony (logo@2x.png) nie dostaje wiadomości
        $this->travelTo($monday->addDay());
        $this->assertSame(1, $auto->run($monday->addDay())['sent']);
        $this->assertSame(0, $auto->run($monday->addDay())['sent']);
        $this->assertNull(Lead::where('name', 'Gabinet 4')->first()->email);
        $this->assertSame('new', Lead::where('name', 'Gabinet 4')->value('status'));

        $this->get('/leads')->assertOk()->assertInertia(fn (Assert $p) => $p->where('auto.enabled', true)->where('auto.from', 'biuro@agencja.example')
            ->where('auto.dedicated_mail', true)->where('dailyLimit', 2)->has('campaigns', 1));
    }

    public function test_tech_segments_convert_and_followups(): void
    {
        config(['adpilot.pagespeed.enabled' => false, 'adpilot.browser_check.enabled' => false]);
        $page = fn (string $extra) => '<!doctype html><html lang="pl"><head><title>Firma</title>'.$extra.'</head><body><main><h1>Firma</h1><h1>Drugi</h1>'
            .'<p>'.str_repeat('Tekst o firmie. ', 30).'</p></main></body></html>';
        Http::fake(function (Request $r) use ($page) {
            $path = rtrim((string) parse_url($r->url(), PHP_URL_PATH), '/');

            return match (true) {
                $path !== '' => Http::response('', 404),
                str_contains($r->url(), 'wp.example') => Http::response($page('<link rel="stylesheet" href="/wp-content/themes/x/style.css">'), 200, ['Content-Type' => 'text/html; charset=UTF-8']),
                str_contains($r->url(), 'html.example') => Http::response($page(''), 200, ['Content-Type' => 'text/html; charset=UTF-8']),
                default => Http::response('', 404),
            };
        });
        Mail::fake();
        $this->actingAs(User::factory()->create(['name' => 'Adrian']));
        $this->post('/leads', ['name' => 'Firma WP', 'website_url' => 'wp.example', 'email' => 'biuro@wp.example'])->assertSessionHasNoErrors();
        $this->post('/leads', ['name' => 'Firma HTML', 'website_url' => 'html.example', 'email' => 'biuro@html.example'])->assertSessionHasNoErrors();
        $this->post('/leads', ['name' => 'Bez strony', 'email' => 'x@poczta.example'])->assertSessionHasNoErrors();
        $this->post('/leads/audit-all')->assertSessionHasNoErrors();

        $wp = Lead::where('name', 'Firma WP')->first();
        $html = Lead::where('name', 'Firma HTML')->first();
        $none = Lead::where('name', 'Bez strony')->first();
        $this->assertSame(['wordpress', 'WordPress'], [$wp->tech, $wp->platform]);
        $this->assertSame(['custom', null], [$html->tech, $html->platform]);
        $this->assertSame('none', $none->tech);

        // zdanie o technologii tylko tam, gdzie ma znaczenie
        $this->post("/leads/{$wp->id}/message", ['variant' => 'ask']);
        $this->post("/leads/{$html->id}/message", ['variant' => 'ask']);
        $this->assertStringContainsString('działa na WordPressie', $wp->refresh()->message_body);
        $this->assertStringNotContainsString('WordPress', $html->refresh()->message_body);

        // lista: filtr po technologii
        $this->get('/leads?tech=wordpress')->assertOk()->assertInertia(fn (Assert $p) => $p->has('leads', 1)->where('leads.0.name', 'Firma WP')
            ->where('tech', 'wordpress')->where('techCounts.wordpress', 1)->where('techCounts.none', 1));

        // automat: tylko wybrana technologia
        $this->post('/leads/auto', ['enabled' => true, 'channel' => 'email', 'daily_limit' => 6, 'variant' => 'ask', 'min_score' => 0, 'techs' => ['wordpress']])->assertSessionHasNoErrors();
        $monday = \Carbon\CarbonImmutable::parse('2027-01-11 10:20:00');
        $this->travelTo($monday);
        $auto = app(\App\Services\Leads\LeadAutopilot::class);
        $this->assertSame(1, $auto->run($monday)['sent']);
        $this->assertSame(0, $auto->run($monday)['sent'], 'pozostałe firmy mają inną technologię');
        $this->assertSame(['contacted', 'new', 'new'], [$wp->refresh()->status, $html->refresh()->status, $none->refresh()->status]);
        // zapis ustawień bez pola techs nie kasuje wyboru
        $this->post('/leads/auto', ['enabled' => true, 'channel' => 'email', 'daily_limit' => 6, 'variant' => 'ask', 'min_score' => 0]);
        $this->assertSame(['wordpress'], \App\Services\Leads\LeadAutopilot::techs());

        // przypomnienie na „Dziś” po kilku dniach bez odpowiedzi
        $followups = app(\App\Services\Sales\Followups::class);
        $this->assertCount(0, $followups->due()->where('type', 'lead'));
        $this->travelTo($monday->addDays(6));
        $due = $followups->due()->where('type', 'lead')->values();
        $this->assertCount(1, $due);
        $this->assertSame('Firma WP', $due[0]['who']);
        $this->post("/followups/lead/{$wp->id}", ['action' => 'contacted'])->assertSessionHasNoErrors();
        $this->assertCount(0, $followups->due()->where('type', 'lead'));

        // lead → klient
        $this->post("/leads/{$none->id}/convert")->assertSessionHasErrors('send'); // bez strony nie ma karty klienta
        $this->post("/leads/{$wp->id}/convert")->assertRedirect();
        $wp->refresh();
        $client = Client::find($wp->client_id);
        $this->assertSame(['Firma WP', 'biuro@wp.example', 'won'], [$client->name, $client->contact_email, $wp->status]);
        $this->assertStringContainsString('Technologia strony: WordPress', $client->notes);
        $this->assertSame($client->id, $wp->audit->client_id);
        $this->post("/leads/{$wp->id}/convert")->assertRedirect();
        $this->assertSame(1, Client::count(), 'drugie kliknięcie nie dubluje klienta');
    }

    public function test_inbox_matches_replies_optouts_and_bounces(): void
    {
        config(['adpilot.leads.from_address' => 'biuro@agencja.example']);
        $lead = fn (string $name, string $email, ?string $site = null, string $status = 'contacted') => Lead::create(['name' => $name, 'email' => $email, 'website_url' => $site,
            'source' => 'manual', 'status' => $status, 'contacted_at' => now()->subDays(2), 'followup_at' => now()->addDays(3)]);
        $a = $lead('Alfa', 'biuro@alfa.example', 'https://alfa.example');
        $b = $lead('Beta', 'kontakt@beta.example', 'https://www.beta.example');
        $c = $lead('Gamma', 'gamma@gmail.com');
        $d = $lead('Delta', 'zly@delta.example');
        $e = $lead('Nowy', 'nowy@nowy.example', null, 'new');

        $inbox = app(\App\Services\Leads\LeadInbox::class);
        $this->assertArrayHasKey('skipped', $inbox->run(), 'bez ustawionej skrzynki nic nie czyta');
        $messages = [
            ['id' => 'm1', 'from' => 'biuro@alfa.example', 'subject' => 'Re: Strona alfa.example', 'date' => '2027-01-12 09:00:00',
                'text' => "Dzień dobry,\nchętnie zobaczę raport, proszę o przesłanie.\n\nW dniu 11.01.2027 o 10:20 Adrian pisze:\n> Jeśli nie chce Pan/Pani dostawać ode mnie wiadomości, proszę o krótką odpowiedź"],
            ['id' => 'm2', 'from' => 'szef@beta.example', 'subject' => 'Re: Strona', 'text' => 'Proszę nie pisać więcej, nie jesteśmy zainteresowani.'],
            ['id' => 'm3', 'from' => 'ktos@gmail.com', 'subject' => 'Pytanie', 'text' => 'Wiadomość od kogoś innego z gmaila'],
            ['id' => 'm4', 'from' => 'MAILER-DAEMON@serwer.example', 'subject' => 'Undelivered Mail Returned to Sender', 'text' => 'The address <zly@delta.example> does not exist. Sent from biuro@agencja.example'],
            ['id' => 'm5', 'from' => 'biuro@agencja.example', 'subject' => 'Kopia', 'text' => 'własna wiadomość'],
            ['id' => 'm6', 'from' => 'nowy@nowy.example', 'subject' => 'Zapytanie', 'text' => 'Firma, do której jeszcze nie pisaliśmy'],
            ['id' => 'm7', 'from' => 'newsletter@sklep.example', 'subject' => 'Promocja', 'text' => 'Wypisz się tutaj'],
        ];
        $this->assertSame(['replies' => 1, 'optouts' => 1, 'bounces' => 1], $inbox->process($messages));
        $this->assertSame(['replies' => 0, 'optouts' => 0, 'bounces' => 0], $inbox->process($messages), 'ta sama poczta drugi raz nic nie zmienia');
        $this->assertSame(3, \Illuminate\Support\Facades\DB::table('lead_inbox_messages')->count(), 'zapisane tylko wiadomości dopasowane do leadów');

        $a->refresh();
        $this->assertSame('replied', $a->status);
        $this->assertSame("Dzień dobry,\nchętnie zobaczę raport, proszę o przesłanie.", $a->reply_excerpt, 'bez cytowanej wiadomości – inaczej zdanie o rezygnacji z naszego maila oznaczałoby rezygnację');
        $this->assertFalse($a->opted_out);
        $this->assertTrue($a->followup_at->isPast());

        $b->refresh();
        $this->assertSame(['lost', true, null], [$b->status, $b->opted_out, $b->followup_at], 'odpowiedź z innego adresu tej samej domeny');
        $this->assertSame('contacted', $c->refresh()->status, 'wspólna domena pocztowa nie łączy z leadem');
        $d->refresh();
        $this->assertSame('contacted', $d->status);
        $this->assertStringContainsString('nie dotarła', $d->notes);
        $this->assertTrue($d->followup_at->isPast());
        $this->assertSame('new', $e->refresh()->status);

        // firma, która poprosiła o brak kontaktu, nie dostanie wiadomości nawet po przywróceniu do nowych
        Mail::fake();
        $this->actingAs(User::factory()->create());
        $b->update(['status' => 'new', 'message_body' => 'Dzień dobry']);
        $this->post("/leads/{$b->id}/send")->assertSessionHasErrors('send');
        Mail::assertNothingSent();

        // odpowiedź widać w przypomnieniach
        $due = app(\App\Services\Sales\Followups::class)->due()->where('type', 'lead')->keyBy('who');
        $this->assertStringContainsString('chętnie zobaczę raport', $due['Alfa']['hint']);
        $this->assertStringContainsString('zadzwoń', $due['Delta']['hint']);
        $this->assertArrayNotHasKey('Beta', $due->all());
    }

    public function test_import_list_from_text_and_file(): void
    {
        Client::create(['name' => 'Obecny klient', 'website_url' => 'https://klient.example', 'currency' => 'PLN']);
        $this->actingAs(User::factory()->create());
        $this->post('/leads/import', [])->assertSessionHasErrors('list');
        $this->post('/leads/import', ['list' => "sama nazwa bez danych\ninna linia"])->assertSessionHasErrors('list');

        $list = "Nazwa;WWW;E-mail;Telefon\n"
            ."Firma A; firma-a.example; biuro@firma-a.example; 61 111 22 33\n"
            ."https://www.firma-b.example/kontakt\n"
            ."kontakt@firma-c.example; Firma C\n"
            ."Firma D; +48 600 700 800\n"
            ."Obecny; www.klient.example\n"
            ."Duplikat A; https://firma-a.example/\n"
            ."linia bez danych\n";
        $this->post('/leads/import', ['list' => $list, 'industry' => 'stolarz', 'city' => 'Gniezno'])->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Import: dodano 4, pominięto 2 (już na liście albo klient), 1 linii bez adresu strony, e-maila i telefonu.');
        $a = Lead::where('name', 'Firma A')->first();
        $this->assertSame(['https://firma-a.example', 'biuro@firma-a.example', '61 111 22 33', 'stolarz', 'Gniezno', 'import'],
            [rtrim($a->website_url, '/'), $a->email, $a->phone, $a->industry, $a->city, $a->source]);
        $this->assertSame('firma-b.example', Lead::where('website_url', 'like', '%firma-b%')->value('name'), 'bez nazwy – domena');
        $c = Lead::where('name', 'Firma C')->first();
        $this->assertSame([null, 'kontakt@firma-c.example', 'none'], [$c->website_url, $c->email, $c->tech]);
        $this->assertSame('+48 600 700 800', Lead::where('name', 'Firma D')->value('phone'));

        // plik CSV z Excela: przecinki, cudzysłowy, kodowanie Windows-1250; ponowny import nie dubluje
        $csv = iconv('UTF-8', 'Windows-1250', "\"Zakład Ślusarski, Żak\",zak.example,biuro@zak.example\nFirma A,firma-a.example\n");
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('firmy.csv', $csv);
        $this->post('/leads/import', ['file' => $file])->assertSessionHasNoErrors();
        $this->assertSame('https://zak.example', rtrim(Lead::where('name', 'Zakład Ślusarski, Żak')->value('website_url'), '/'));
        $this->assertSame(5, Lead::count());
        $this->post('/leads/import', ['file' => \Illuminate\Http\UploadedFile::fake()->create('firmy.xlsx', 10)])->assertSessionHasErrors('file');
    }

    public function test_ceidg_search_and_autopilot_source(): void
    {
        config(['adpilot.leads.ceidg_token' => null, 'adpilot.leads.places_api_key' => null]);
        $this->actingAs(User::factory()->create());
        $this->post('/leads/ceidg', ['pkd' => '43.32.Z', 'city' => 'Gniezno'])->assertSessionHasErrors('pkd'); // brak tokenu
        config(['adpilot.leads.ceidg_token' => 'jwt-test']);
        $this->post('/leads/ceidg', ['pkd' => 'stolarz', 'city' => 'Gniezno'])->assertSessionHasErrors('pkd'); // to nie kod PKD
        Client::create(['name' => 'Obecny klient', 'website_url' => 'https://klient.example', 'currency' => 'PLN']);

        $lists = [];
        $firm = fn (string $id, string $name) => ['id' => $id, 'nazwa' => $name, 'adresDzialalnosci' => ['ulica' => 'ul. Długa', 'budynek' => '1', 'miasto' => 'Gniezno', 'kod' => '62-200'],
            'wlasciciel' => ['imie' => 'Jan', 'nazwisko' => 'Testowy', 'nip' => '1112223344'], 'dataRozpoczecia' => '2026-11-02', 'status' => 'AKTYWNY'];
        $details = [
            'A1' => ['email' => 'Biuro@Stolarz-A.example', 'www' => 'www.stolarz-a.example', 'telefon' => '600100200', 'pkdGlowny' => ['kod' => '4332Z', 'nazwa' => 'Zakładanie stolarki budowlanej']],
            'B2' => ['pkdGlowny' => ['kod' => '4332Z', 'nazwa' => 'Zakładanie stolarki budowlanej']],
            'C3' => ['www' => 'https://www.facebook.com/stolarzc', 'email' => 'c@poczta.example'],
            'D4' => ['www' => 'klient.example'],
        ];
        Http::fake(function (Request $r) use (&$lists, $firm, $details) {
            if (! str_starts_with($r->url(), 'https://dane.biznes.gov.pl/api/ceidg/v3/')) {
                return Http::response('', 404);
            }
            $this->assertSame('Bearer jwt-test', $r->header('Authorization')[0]);
            if (str_contains($r->url(), '/firmy?')) {
                $lists[] = urldecode((string) parse_url($r->url(), PHP_URL_QUERY));

                return str_contains($r->url(), 'Pusto') ? Http::response('', 204)
                    : Http::response(['firmy' => [$firm('A1', 'Stolarz A'), $firm('B2', 'Stolarz B'), $firm('C3', 'Stolarz C'), $firm('D4', 'Stolarz D')], 'count' => 120]);
            }
            $id = basename((string) parse_url($r->url(), PHP_URL_PATH));

            return Http::response(['firma' => [$firm($id, 'Stolarz '.$id[0]) + $details[$id]]]);
        });

        $this->travelTo(\Carbon\CarbonImmutable::parse('2027-01-11 10:20:00'));
        $this->post('/leads/ceidg', ['pkd' => '43.32.Z, 4339z', 'city' => 'Gniezno', 'months' => 6, 'industry' => 'stolarz'])->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'CEIDG: pasujących firm 120, sprawdzono 4, dodano 3 nowych, pominięto 1 (już w leadach albo klient). Zawęź wyszukiwanie (np. tylko nowe firmy), żeby dotrzeć do reszty.');
        $this->assertSame('miasto=Gniezno&status=AKTYWNY&limit=50&page=0&pkd=4332Z&pkd=4339Z&dataod=2026-07-11&datado=2027-01-11', $lists[0]);

        $a = Lead::where('name', 'Stolarz A')->first();
        $this->assertSame(['https://www.stolarz-a.example', 'biuro@stolarz-a.example', '600100200', 'stolarz', 'Gniezno', 'ceidg', 'ul. Długa 1, 62-200 Gniezno'],
            [rtrim($a->website_url, '/'), $a->email, $a->phone, $a->industry, $a->city, $a->source, $a->address]);
        $this->assertStringContainsString('działalność od 2026-11-02 · PKD główny 4332Z', $a->notes);
        $b = Lead::where('name', 'Stolarz B')->first();
        $this->assertSame([null, 'none'], [$b->website_url, $b->tech]);
        $this->assertStringContainsString('w CEIDG nie podano adresu strony', $b->hooks[0]);
        $c = Lead::where('name', 'Stolarz C')->first();
        $this->assertSame([null, 'c@poczta.example'], [$c->website_url, $c->email], 'profil na Facebooku to nie strona');
        $this->assertNull(Lead::where('name', 'Stolarz D')->first(), 'obecny klient');

        // wiadomość nie twierdzi, że firma nie ma strony – tylko że nie ma jej w CEIDG
        $this->post("/leads/{$c->id}/message", ['variant' => 'ask']);
        $this->assertStringContainsString('nie znalazłem strony internetowej firmy Stolarz C', $c->refresh()->message_body);

        // ponowne wyszukiwanie nie dubluje i nie pobiera znów wpisów szczegółowych znanych firm
        Http::assertSentCount(5);
        $this->post('/leads/ceidg', ['pkd' => '4332Z', 'city' => 'Gniezno'])->assertSessionHasNoErrors();
        $this->assertSame(3, Lead::count());
        Http::assertSentCount(7); // lista + wpis jedynej nieznanej firmy (obecny klient)
        $this->post('/leads/ceidg', ['pkd' => '4332Z', 'city' => 'Pusto'])->assertSessionHasNoErrors(); // 204 = brak wyników

        // automat: źródło CEIDG działa bez klucza Google
        Lead::query()->delete();
        Mail::fake();
        $this->post('/leads/campaigns', ['source' => 'ceidg', 'industry' => 'stolarz', 'city' => 'Gniezno'])->assertSessionHasErrors('pkd');
        $this->post('/leads/campaigns', ['source' => 'ceidg', 'industry' => 'stolarz', 'city' => 'Gniezno', 'pkd' => '43.32.Z', 'months' => 12])->assertSessionHasNoErrors();
        $this->post('/leads/campaigns', ['industry' => 'stolarz', 'city' => 'Gniezno'])->assertSessionHasNoErrors(); // Google – pominięta, brak klucza
        $this->post('/leads/auto', ['enabled' => true, 'channel' => 'email', 'daily_limit' => 6, 'variant' => 'ask', 'min_score' => 0])->assertSessionHasNoErrors();
        $r = app(\App\Services\Leads\LeadAutopilot::class)->run(\Carbon\CarbonImmutable::parse('2027-01-11 10:20:00'));
        $this->assertSame(3, $r['imported']);
        $this->assertSame(1, $r['sent'], 'firma bez strony z adresem e-mail jest gotowa od razu');
        $camp = \App\Models\LeadCampaign::where('source', 'ceidg')->first();
        $this->assertSame(['4332Z', 12, 4], [$camp->pkd, $camp->months, $camp->found]);
        $this->assertNull(\App\Models\LeadCampaign::where('source', 'places')->first()->last_run_at);
        $this->get('/leads')->assertOk()->assertInertia(fn (Assert $p) => $p->where('ceidgReady', true)->where('placesReady', false)->has('campaigns', 2));
    }
}
