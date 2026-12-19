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

        // szkic wiadomości: pytanie o zgodę (bez linku) i wersja z linkiem do raportu
        $this->post("/leads/{$alfa->id}/message", ['variant' => 'ask']);
        $this->assertStringContainsString('Czy mogę go Państwu przesłać?', $alfa->refresh()->message_body);
        $this->assertStringNotContainsString('/audyt/', $alfa->message_body);
        $this->post("/leads/{$alfa->id}/message", ['variant' => 'report']);
        $alfa->refresh();
        $this->assertStringContainsString(route('public.web-audit', $alfa->audit->token), $alfa->message_body);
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
}
