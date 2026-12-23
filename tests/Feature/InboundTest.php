<?php

namespace Tests\Feature;

use App\Jobs\RunWebAuditJob;
use App\Mail\ClientAlertMail;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Quote;
use App\Models\Setting;
use App\Models\User;
use App\Models\WebAudit;
use App\Services\Growth\Letters;
use App\Services\Growth\Packages;
use App\Services\Growth\PublicTests;
use App\Services\Leads\LeadAutopilot;
use App\Services\Leads\LeadMailer;
use App\Services\Leads\PublicAuditForm;
use App\Services\Sales\Followups;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Klienci bez maili „na zimno”: testy stron, wynik i prośba o kontakt, listy papierowe, polecenia, okazje u klientów. */
class InboundTest extends TestCase
{
    use RefreshDatabase;

    private function audit(array $extra = []): WebAudit
    {
        $f = fn (string $sev, string $title) => ['id' => '1.1', 'sev' => $sev, 'title' => $title, 'text' => 'Opis: '.$title, 'fix' => 'Poprawić', 'urls' => [], 'verify' => false];

        return WebAudit::create($extra + ['url' => 'https://firma.example', 'name' => 'Firma', 'token' => Str::random(40), 'status' => 'done', 'score' => 61, 'finished_at' => now(),
            'areas' => ['tracking' => ['platform' => 'WordPress']], 'options' => ['ai' => false], 'report' => [
                'counts' => ['pilne' => 1, 'srednie' => 2, 'drobne' => 0], 'plan' => ['now' => [['title' => 'Kody przed zgodą']], 'month' => [['title' => 'Ciężkie zdjęcia'], ['title' => 'Brak opisu']], 'later' => []],
                'sections' => [
                    ['key' => 'perf', 'groups' => [['title' => 'Obrazy do optymalizacji', 'findings' => [$f('srednie', 'Ciężkie zdjęcia')]]]],
                    ['key' => 'legal', 'groups' => [['title' => 'Zgody na cookies i śledzenie', 'findings' => [$f('drobne', 'Mały przycisk'), $f('pilne', 'Kody przed zgodą')]]]],
                ]]]);
    }

    public function test_topic_test_result_page_and_contact_request(): void
    {
        Queue::fake();
        Mail::fake();
        User::factory()->create(['is_admin' => true]);
        $this->get('/test/cookies')->assertNotFound();
        Setting::put(['public_audit' => '1']);
        foreach (array_keys(PublicTests::TESTS) as $slug) {
            $this->get('/test/'.$slug)->assertOk()->assertSee(PublicTests::TESTS[$slug]['title']);
        }
        $this->get('/test/nieznany')->assertNotFound();
        $partner = Client::create(['name' => 'Polecający', 'website_url' => 'https://p.example', 'currency' => 'PLN']);
        parse_str(parse_url($partner->referralUrl(), PHP_URL_QUERY), $q);

        $r = $this->post('/test/cookies?z=facebook&p='.$q['p'], ['url' => 'firma.example', 'email' => 'jan@firma.example', 'consent' => '1']);
        $lead = Lead::sole();
        $r->assertRedirect($lead->publicUrl());
        $this->assertSame(['cookies', 'facebook', $partner->id], [$lead->test, $lead->campaign, $lead->referred_by]);
        Queue::assertPushed(RunWebAuditJob::class, 1);
        $this->get($lead->publicUrl())->assertOk()->assertSee('Sprawdzamy stronę')->assertSee('http-equiv="refresh"', false);
        $this->get('/w/zlytoken')->assertNotFound();

        // gotowy audyt: tylko uwagi z tematu, najpilniejsze najpierw; pakiety dopiero po włączeniu
        $ready = $this->audit();
        $lead->audit->delete();
        $lead->update(['web_audit_id' => $ready->id]);
        $this->get($lead->publicUrl())->assertOk()->assertSee('2 rzeczy do poprawy')->assertSeeInOrder(['Kody przed zgodą', 'Mały przycisk'])
            ->assertDontSee('Ciężkie zdjęcia')->assertDontSee('Porządek w cookies i zgodach');
        $packages = Packages::DEFAULTS;
        $packages[1]['active'] = true;
        Packages::save($packages);
        $this->get($lead->publicUrl())->assertSee('Porządek w cookies i zgodach')->assertSee('400 zł')->assertDontSee('Przyspieszenie strony');

        $this->post($lead->publicUrl(), ['consent' => '1'])->assertSessionHasErrors(['phone', 'email']);
        $this->post($lead->publicUrl(), ['phone' => '600100200'])->assertSessionHasErrors('consent');
        $this->post($lead->publicUrl(), ['phone' => '600100200', 'package' => 'Przyspieszenie strony', 'consent' => '1'])->assertSessionHasErrors('package');
        $this->post($lead->publicUrl(), ['phone' => '600100200', 'package' => 'Porządek w cookies i zgodach', 'consent' => '1'])->assertRedirect($lead->publicUrl());
        $lead->refresh();
        $this->assertSame(['replied', '600100200', 'Porządek w cookies i zgodach', 'jan@firma.example'], [$lead->status, $lead->phone, $lead->package, $lead->email]);
        Mail::assertSent(ClientAlertMail::class, fn ($m) => str_contains($m->title, 'Prośba o kontakt'));
        $this->assertStringContainsString('Prosi o kontakt – pakiet', app(Followups::class)->due()->firstWhere('type', 'lead')['hint']);

        // raport wysłany później nie cofa etapu ani przypomnienia
        app(PublicAuditForm::class)->deliver($lead->fresh());
        $this->assertSame('replied', $lead->refresh()->status);
        $this->assertTrue($lead->followup_at->lte(now()));

        // klient z polecenia → zadanie z nagrodą u polecającego
        Setting::put(['referral_text' => 'Godzina pracy gratis']);
        $this->actingAs(User::factory()->create())->post("/leads/{$lead->id}/convert")->assertRedirect();
        $this->assertSame('Nagroda za polecenie: firma.example', $partner->careTasks()->sole()->title);
        $this->get($partner->portalUrl())->assertOk()->assertSee('Godzina pracy gratis')->assertSee($q['p']);
    }

    public function test_letters_with_qr_do_not_use_mail_limit_and_track_scan(): void
    {
        Mail::fake();
        $this->actingAs($user = User::factory()->create());
        $make = fn (array $x) => Lead::create($x + ['name' => 'Firma', 'website_url' => 'https://firma.example', 'source' => 'ceidg', 'status' => 'new', 'score' => 70, 'address' => 'Długa 5, 62-200 Gniezno, Polska', 'hooks' => ['Kody przed zgodą']]);
        $a = $make(['web_audit_id' => $this->audit()->id]);
        $noSite = $make(['name' => 'Bez Strony', 'website_url' => null]);
        $noAddress = $make(['address' => null, 'web_audit_id' => $this->audit()->id]);
        $out = $make(['opted_out' => true, 'web_audit_id' => $this->audit()->id]);
        $noAudit = $make([]);
        $this->assertEqualsCanonicalizing([$a->id, $noSite->id], Letters::ready()->pluck('id')->all());

        $ids = [$a->id, $noSite->id, $noAddress->id, $out->id, $noAudit->id];
        $pdf = $this->get('/leads/letters?'.http_build_query(['ids' => $ids]))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertSame(2, preg_match_all('~/Type\s*/Page\b(?!s)~', $pdf->getContent()), 'jedna strona na firmę');
        $this->get('/leads/letters?'.http_build_query(['ids' => [$out->id]]))->assertSessionHasErrors('ids');

        $this->post('/leads/letters/sent', ['ids' => $ids])->assertSessionHasNoErrors();
        $a->refresh();
        $this->assertSame(['contacted', 'letter'], [$a->status, $a->contact_channel]);
        $this->assertSame('new', $noAudit->refresh()->status);
        $this->assertSame(0, LeadMailer::sentToday(), 'list nie zużywa limitu maili');
        Mail::assertNothingSent();

        $this->get($a->publicUrl());
        $this->assertNull($a->refresh()->report_viewed_at, 'własny podgląd się nie liczy');
        auth()->logout();
        $this->get($a->publicUrl())->assertOk()->assertSee('Kody przed zgodą');
        $this->assertNotNull($a->refresh()->report_viewed_at);
        $this->get($noSite->refresh()->publicUrl())->assertOk()->assertSee('Nie znaleźliśmy strony');

        // sprzeciw zgłoszony telefonicznie i usunięcie po roku
        $this->actingAs($user)->patch("/leads/{$a->id}", ['opted_out' => true, 'status' => 'lost'])->assertSessionHasNoErrors();
        $this->assertTrue($a->refresh()->opted_out);
        $this->assertSame(0, app(Letters::class)->prune());
        $this->travel(13)->months();
        $this->assertSame(1, app(Letters::class)->prune());
        $this->assertNull(Lead::find($noSite->id));
        $this->assertNotNull(Lead::find($a->id), 'sprzeciw zostaje zapisany');
    }

    public function test_autopilot_does_not_email_by_default(): void
    {
        Queue::fake();
        Mail::fake();
        $this->actingAs(User::factory()->create());
        Setting::put(['leads_auto' => '1', 'leads_auto_min_score' => '0']);
        Lead::create(['name' => 'A', 'website_url' => 'https://a.example', 'email' => 'a@a.example', 'source' => 'manual', 'status' => 'new', 'score' => 80, 'web_audit_id' => $this->audit()->id]);
        $monday = CarbonImmutable::parse('2027-01-11 10:20:00');
        $this->travelTo($monday);
        $this->assertSame(0, app(LeadAutopilot::class)->run($monday)['sent']);
        $this->post('/leads/auto', ['enabled' => true, 'channel' => 'email', 'daily_limit' => 2, 'variant' => 'ask', 'min_score' => 0])->assertSessionHasNoErrors();
        $this->assertSame(1, app(LeadAutopilot::class)->run($monday)['sent']);
    }

    public function test_client_opportunities_and_growth_page(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create())->get('/opportunities')->assertForbidden();
        $this->get('/growth')->assertForbidden();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $new = Client::create(['name' => 'Nowy', 'website_url' => 'https://n.example', 'currency' => 'PLN', 'has_general' => true]);
        $care = Client::create(['name' => 'Opieka', 'website_url' => 'https://o.example', 'currency' => 'PLN', 'has_care' => true]);
        $audit = $this->audit(['client_id' => $care->id, 'url' => 'https://o.example']);

        $this->get('/opportunities')->assertOk()->assertInertia(fn (Assert $p) => $p->component('growth/opportunities')->has('clients', 2)->where('to_audit', 1));
        $rows = app(\App\Services\Growth\ClientOpportunities::class)->all()->keyBy('name');
        $this->assertSame(['audit', 'care'], array_column($rows['Nowy']['items'], 'type'));
        $this->assertSame(['fixes', 'billing'], array_column($rows['Opieka']['items'], 'type'));
        $this->assertSame(300.0, (float) $rows['Opieka']['once'], '1 pilna i 2 średnie = 2 × 1 h × 150 zł');

        // oferta z audytu: ta sama kwota co szacunek, a okazja znika
        $this->post("/audits/{$audit->id}/quote")->assertRedirect();
        $this->assertSame(300.0, (float) Quote::with('items')->sole()->totals()['once']['net']);
        $care->billingItems()->create(['type' => 'subscription', 'name' => 'Opieka', 'amount' => 250, 'currency' => 'PLN', 'period' => 'monthly', 'active' => true, 'next_date' => now()->addMonth()]);
        $this->assertSame(['Nowy'], app(\App\Services\Growth\ClientOpportunities::class)->all()->pluck('name')->all());

        $this->post('/opportunities/audits')->assertSessionHas('success');
        Queue::assertPushed(RunWebAuditJob::class, 1);
        $this->post('/opportunities/audits');
        Queue::assertPushed(RunWebAuditJob::class, 1);
        $this->assertSame($new->id, WebAudit::where('status', 'pending')->sole()->client_id);

        $this->get('/growth')->assertOk()->assertInertia(fn (Assert $p) => $p->component('growth/index')->has('tests', 5)->has('packages', 4)->has('referrers', 2));
        $this->put('/growth', ['packages' => [['name' => 'Test', 'text' => 'Opis', 'price' => 100, 'monthly' => false, 'active' => true]]])->assertSessionHasNoErrors();
        $this->assertSame(['Test'], array_column(Packages::active(), 'name'));
        $this->put('/growth', ['packages' => [['name' => '', 'price' => 'x', 'monthly' => false, 'active' => true]]])->assertSessionHasErrors();
        $this->get('/leads')->assertOk()->assertInertia(fn (Assert $p) => $p->has('letters')->where('auto.channel', 'letter'));
    }
}
