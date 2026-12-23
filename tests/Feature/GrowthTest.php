<?php

namespace Tests\Feature;

use App\Jobs\RunWebAuditJob;
use App\Mail\ClientAlertMail;
use App\Models\CareTask;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Quote;
use App\Models\Report;
use App\Models\Setting;
use App\Models\User;
use App\Models\VisualCheck;
use App\Models\WebAudit;
use App\Services\Care\CareTechPlans;
use App\Services\Leads\LeadAiWriter;
use App\Services\Leads\LeadMailer;
use App\Services\Leads\PublicAuditForm;
use App\Services\Monitoring\VisualChecker;
use App\Services\WebAudit\BrowserConsentCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Formularz audytu, oferta z audytu, wiadomości AI, strona klienta, kontrola wyglądu, plany pod technologię, kalendarz i widok tygodnia. */
class GrowthTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function client(array $extra = []): Client
    {
        return Client::create($extra + ['name' => 'Sklep', 'website_url' => 'https://sklep.example', 'currency' => 'PLN', 'contact_email' => 'wlasciciel@sklep.example', 'has_care' => true]);
    }

    private function audit(array $extra = []): WebAudit
    {
        return WebAudit::create($extra + ['url' => 'https://firma.example', 'name' => 'Firma', 'token' => Str::random(40), 'status' => 'done', 'score' => 54,
            'finished_at' => now(), 'areas' => ['tracking' => ['platform' => 'WordPress']], 'options' => ['ai' => false],
            'report' => ['counts' => ['pilne' => 3, 'srednie' => 4, 'drobne' => 1], 'contact' => ['emails' => [], 'phones' => []], 'plan' => [
                'now' => [['title' => 'Brak certyfikatu SSL.'], ['title' => 'Formularz nie wysyła wiadomości'], ['title' => 'Strona ładuje się 9 s']],
                'month' => [['title' => 'Brak opisów meta'], ['title' => 'Brak mapy strony'], ['title' => 'Obrazy bez opisów'], ['title' => 'Dwa nagłówki H1']],
                'later' => [['title' => 'Brak favicony']],
            ]]]);
    }

    public function test_free_audit_form_creates_lead_with_consent_and_delivers_report(): void
    {
        Queue::fake();
        Mail::fake();
        $this->admin();
        $this->get('/darmowy-audyt')->assertNotFound();
        $this->post('/darmowy-audyt', ['url' => 'firma.example', 'email' => 'jan@firma.example', 'consent' => '1'])->assertNotFound();

        Setting::put(['public_audit' => '1']);
        $this->get('/darmowy-audyt')->assertOk()->assertSee('Bezpłatny audyt Twojej strony')->assertSee(PublicAuditForm::consentText());
        // bez zgody – nic nie powstaje
        $this->post('/darmowy-audyt', ['url' => 'firma.example', 'email' => 'jan@firma.example'])->assertSessionHasErrors('consent');
        // pułapka na boty – udaje sukces, nic nie zapisuje
        $this->post('/darmowy-audyt', ['url' => 'firma.example', 'email' => 'jan@firma.example', 'consent' => '1', 'company_site' => 'x'])->assertOk();
        $this->assertSame(0, Lead::count());

        $this->post('/darmowy-audyt', ['url' => 'www.firma.example/oferta', 'email' => 'jan@firma.example', 'name' => 'Jan', 'consent' => '1'])
            ->assertRedirect(Lead::sole()->publicUrl());
        $lead = Lead::sole();
        $this->assertSame(['form', 'new', 'https://www.firma.example', 'Jan'], [$lead->source, $lead->status, $lead->website_url, $lead->contact_name]);
        $this->assertNotNull($lead->consent_at);
        $this->assertSame(PublicAuditForm::consentText(), $lead->consent_text);
        Queue::assertPushed(RunWebAuditJob::class, 1);
        // automat „na zimno” nie pisze do osób z formularza
        $lead->update(['score' => 80]);
        $this->assertSame(0, LeadMailer::sentToday());

        // audyt gotowy → raport do osoby z formularza, lead „wysłano”, powiadomienie dla administratora
        $lead->audit->update(['status' => 'done', 'score' => 61, 'finished_at' => now()]);
        $lead->update(['hooks' => ['Brak certyfikatu SSL']]);
        app(PublicAuditForm::class)->deliver($lead->fresh());
        $lead->refresh();
        $this->assertSame('contacted', $lead->status);
        $this->assertNotNull($lead->report_sent_at);
        $this->assertNotNull($lead->contacted_at, 'raport PDF powstał i został wysłany');
        $this->assertSame(0, LeadMailer::sentToday(), 'raport na prośbę nie zużywa limitu pierwszych wiadomości');
        Mail::assertSent(ClientAlertMail::class, fn ($m) => str_contains($m->title, 'firma.example'));
        // drugi raz nic nie wysyła
        app(PublicAuditForm::class)->deliver($lead);
        Mail::assertSent(ClientAlertMail::class, 1);

        // ta sama firma zgłasza się ponownie ze świeżym audytem – bez nowego audytu, raport od razu
        $this->post('/darmowy-audyt', ['url' => 'firma.example', 'email' => 'anna@firma.example', 'consent' => '1'])->assertRedirect($lead->publicUrl());
        $this->assertSame(1, Lead::count());
        $this->assertSame('anna@firma.example', $lead->fresh()->email);
        Queue::assertPushed(RunWebAuditJob::class, 1);
    }

    public function test_quote_from_audit_and_convert_with_tech_plan(): void
    {
        $admin = $this->admin();
        $audit = $this->audit();
        $lead = Lead::create(['name' => 'Firma', 'website_url' => 'https://firma.example', 'email' => 'biuro@firma.example', 'source' => 'manual', 'status' => 'replied',
            'web_audit_id' => $audit->id, 'tech' => 'wordpress', 'platform' => 'WordPress']);

        $this->actingAs($admin)->post("/leads/{$lead->id}/quote")->assertRedirect();
        $quote = Quote::with('items')->sole();
        $this->assertSame('Poprawki strony firma.example po audycie', $quote->title);
        $this->assertStringContainsString('/audyt/'.$audit->token, $quote->intro);
        $this->assertSame(['Naprawa pilnych błędów (3)', 'Poprawki o średnim priorytecie (4)', 'Drobne poprawki (1)', 'Opieka nad stroną WordPress'], $quote->items->pluck('name')->all());
        $this->assertSame([1.5, 1.5, 1.0, 1.0], $quote->items->pluck('quantity')->all());
        $this->assertSame('monthly', $quote->items->last()->recurring);
        $this->assertStringContainsString('– Brak certyfikatu SSL', $quote->items->first()->description);
        // lead ma kartę klienta, ale nie jest jeszcze „pozyskany”
        $lead->refresh();
        $this->assertSame('replied', $lead->status);
        $this->assertSame($quote->client_id, $lead->client_id);

        // zwykły użytkownik nie tworzy ofert
        $this->actingAs(User::factory()->create())->post("/leads/{$lead->id}/quote")->assertForbidden();
        // oferta prosto z audytu
        $this->actingAs($admin)->post("/audits/{$audit->id}/quote")->assertRedirect();
        $this->assertSame(2, Quote::count());
        $this->assertSame(1, Client::count());

        // nowy lead → klient z planem opieki pod technologię
        $shop = Lead::create(['name' => 'Sklep', 'website_url' => 'https://sklep.example', 'source' => 'manual', 'status' => 'replied', 'tech' => 'woocommerce']);
        $this->actingAs($admin)->post("/leads/{$shop->id}/convert", ['plan' => 'woocommerce'])->assertRedirect();
        $client = Client::where('name', 'Sklep')->sole();
        $this->assertTrue($client->has_care);
        $this->assertSame(count(CareTechPlans::templates('woocommerce')), $client->careTemplates()->count());
        $this->assertTrue($client->careTasks()->whereNotNull('checklist')->exists());
        $this->assertSame('won', $shop->fresh()->status);
        // ponowne dodanie planu niczego nie dubluje
        $this->assertSame(0, app(CareTechPlans::class)->apply($client, 'woocommerce'));
        foreach (array_keys(CareTechPlans::LABELS) as $tech) {
            $this->assertNotEmpty(CareTechPlans::templates($tech), $tech);
        }
    }

    public function test_ai_message_keeps_fixed_parts_and_rejects_bad_output(): void
    {
        $audit = $this->audit();
        $lead = Lead::create(['name' => 'Firma', 'website_url' => 'https://firma.example', 'source' => 'manual', 'status' => 'new', 'web_audit_id' => $audit->id,
            'hooks' => ['Brak certyfikatu SSL']])->load('audit');
        $writer = app(LeadAiWriter::class);
        $text = "Temat: Strona firma.example – trzy rzeczy do poprawy\n\nDzień dobry,\n\n".str_repeat('Przeglądałem Państwa stronę i zauważyłem brak certyfikatu SSL. ', 3)
            .'Czy mogę przesłać raport?';

        $ask = $writer->assemble($text, $lead, 'ask');
        $this->assertSame('Strona firma.example – trzy rzeczy do poprawy', $ask['subject']);
        $this->assertStringContainsString('więcej nie napiszę', $ask['body']);
        $this->assertStringNotContainsString('/audyt/', $ask['body']);
        $report = $writer->assemble($text, $lead, 'report');
        $this->assertStringContainsString('w załączniku (PDF)', $report['body']);
        $this->assertSame([false, true], [$ask['attach_report'], $report['attach_report']]);
        $this->assertStringContainsString('Pozdrawiam', $report['body']);

        // link wstawiony przez model, brak tematu albo zbyt krótka treść → szablon
        $this->assertNull($writer->assemble(str_replace('Czy mogę', 'Zobacz https://zly.example – czy mogę', $text), $lead, 'ask'));
        $this->assertNull($writer->assemble('Dzień dobry, piszę w sprawie strony.', $lead, 'ask'));
        $this->assertNull($writer->assemble("Temat: X\n\nDzień dobry, krótko.", $lead, 'ask'));
        // bez klucza API przycisk AI wstawia szablon i mówi o tym
        config(['adpilot.ai.api_key' => null]);
        $this->actingAs($this->admin())->post("/leads/{$lead->id}/message", ['variant' => 'ask', 'ai' => true])->assertSessionHas('error');
        $this->assertStringContainsString('Czy mogę go Państwu przesłać?', $lead->fresh()->message_body);
    }

    public function test_client_page_shows_status_work_and_requests_without_internal_data(): void
    {
        $client = $this->client();
        $client->careTasks()->create(['title' => 'Aktualizacja wtyczek', 'period' => now()->format('Y-m'), 'due_date' => now()->toDateString(), 'status' => 'done',
            'done_at' => now(), 'minutes' => 45, 'amount' => 321.5, 'note' => 'notatka wewnętrzna']);
        $client->careTasks()->create(['title' => 'PILNE: Zmiana cennika', 'period' => now()->format('Y-m'), 'due_date' => now()->addDay()->toDateString(), 'source' => 'request',
            'requester' => ['name' => 'Jan']]);
        $client->careTasks()->create(['title' => 'Kontrola sklepu', 'period' => now()->format('Y-m'), 'due_date' => now()->addDays(3)->toDateString()]);
        $sent = Report::create(['client_id' => $client->id, 'type' => 'work', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'data' => [], 'sent_at' => now()]);
        Report::create(['client_id' => $client->id, 'type' => 'work', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'data' => []]);

        $url = $client->portalUrl();
        $this->assertSame($url, $client->fresh()->portalUrl(), 'adres jest stały');
        $this->get($url)->assertOk()
            ->assertSee('Aktualizacja wtyczek')->assertSee('Zmiana cennika')->assertSee('w realizacji')->assertSee('Kontrola sklepu')
            ->assertSee('Raport z prac – listopad 2026')->assertDontSee('październik 2026')
            ->assertSee($client->fresh()->requestUrl(), false)
            ->assertDontSee('321')->assertDontSee('notatka wewnętrzna');
        $this->assertStringContainsString("/r/{$client->report_token}/{$sent->id}", $this->get($url)->getContent());
        $this->get('/k/'.Str::random(40))->assertNotFound();
        $client->update(['archived_at' => now()]);
        $this->get($url)->assertNotFound();
    }

    public function test_week_view_calendar_feed_and_moving_tasks(): void
    {
        $this->travelTo('2027-02-10 09:00'); // środa
        $user = User::factory()->create();
        $client = $this->client();
        $mk = fn (array $a) => $client->careTasks()->create($a + ['period' => substr($a['due_date'], 0, 7)]);
        $mk(['title' => 'Kontrola sklepu', 'due_date' => '2027-01-20', 'status' => 'done', 'done_at' => '2027-01-20 10:00', 'minutes' => 50]);
        $mk(['title' => 'Kontrola sklepu', 'due_date' => '2027-01-27', 'status' => 'done', 'done_at' => '2027-01-27 10:00', 'minutes' => 70]);
        $task = $mk(['title' => 'Kontrola sklepu', 'due_date' => '2027-02-11']);
        $mk(['title' => 'Nowa podstrona; oferta, cennik', 'due_date' => '2027-02-12']);
        $mk(['title' => 'Zaległe zadanie', 'due_date' => '2027-02-03']);

        $this->actingAs($user)->get('/week')->assertOk()->assertInertia(fn ($p) => $p->component('week')
            ->where('range', '08.02 – 14.02.2027')->where('isCurrent', true)
            ->has('days', 7)
            ->where('days.3.date', '2027-02-11')->where('days.3.tasks.0.title', 'Kontrola sklepu')->where('days.3.tasks.0.est', 60)->where('days.3.est', 60)
            ->where('days.4.unknown', 1)->where('days.2.today', true)
            ->has('overdue', 1)->where('overdue.0.title', 'Zaległe zadanie'));

        // przeciągnięcie = zmiana terminu
        $this->actingAs($user)->patch("/care/tasks/{$task->id}", ['due_date' => '2027-02-09'])->assertRedirect();
        $this->actingAs($user)->get('/week')->assertInertia(fn ($p) => $p->where('days.1.tasks.0.id', $task->id)->where('days.3.tasks', []));

        // kalendarz do subskrypcji – bez logowania, tylko z tokenem
        $feed = $user->fresh()->calendarUrl();
        auth()->logout();
        $ics = $this->get($feed)->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8')->getContent();
        $this->assertStringContainsString("BEGIN:VCALENDAR\r\n", $ics);
        $this->assertStringContainsString("UID:task-{$task->id}@", $ics);
        $this->assertStringContainsString('DTSTART;VALUE=DATE:20270209', $ics);
        $this->assertStringContainsString('DTEND;VALUE=DATE:20270210', $ics);
        $this->assertStringContainsString('SUMMARY:Sklep: Nowa podstrona\; oferta\, cennik', $ics);
        $this->assertSame(3, substr_count($ics, 'BEGIN:VEVENT'), 'tylko zadania do zrobienia');
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }
        $this->get('/kalendarz/'.Str::random(40).'.ics')->assertNotFound();
        // nowy adres unieważnia stary
        $this->actingAs($user)->post('/calendar/regenerate')->assertRedirect();
        auth()->logout();
        $this->get($feed)->assertNotFound();
    }

    public function test_visual_check_baseline_change_alert_and_accept(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $client = $this->client(['visual_urls' => ['https://sklep.example/oferta', 'https://inna.example/x']]);
        $this->assertSame(['https://sklep.example', 'https://sklep.example/oferta'], VisualChecker::urls($client));

        $this->mock(BrowserConsentCheck::class, fn ($m) => $m->shouldReceive('available')->andReturn(true)->shouldReceive('chrome')->andReturn('chrome'));
        $diff = null;
        $html = '<html><body>'.str_repeat('<p>treść strony</p>', 3000).'</body></html>';
        Process::fake(function ($process) use (&$diff, &$html) {
            file_put_contents($process->command[4], 'png-'.($diff ?? 'base'));

            return Process::result(json_encode(['ok' => true, 'diff' => $diff, 'height' => 2400, 'status' => 200, 'html' => $html]));
        });
        $checker = app(VisualChecker::class);

        // pierwszy zrzut = wzór
        $this->assertSame(['checked' => 2, 'changed' => 0, 'errors' => 0], $checker->check($client));
        $check = $client->visualChecks()->where('url', 'https://sklep.example')->sole();
        $this->assertSame('new', $check->status);
        $this->assertFileExists($check->path('base'));
        // mała różnica – bez zmian; duża – zmiana + jeden alert (kolejnego dnia bez powtórki)
        $diff = 2.5;
        $checker->check($client);
        $this->assertSame('ok', $check->fresh()->status);
        $diff = 31.4;
        $this->assertSame(2, $checker->check($client)['changed']);
        $checker->check($client);
        $this->assertSame(['changed', 31.4], [$check->fresh()->status, $check->fresh()->diff]);
        Mail::assertSent(ClientAlertMail::class, 1);
        $this->actingAs($admin)->get('/today')->assertInertia(fn ($p) => $p->where('urgent.0.kind', 'visual'));
        $this->actingAs($admin)->get("/clients/{$client->id}/site")->assertInertia(fn ($p) => $p->has('visual.checks', 2)->where('visual.checks.0.status', 'changed'));
        $this->actingAs($admin)->get("/visual/{$check->id}/last.png")->assertOk();

        // akceptacja: ostatni zrzut staje się wzorem
        $this->actingAs($admin)->post("/visual/{$check->id}/accept")->assertRedirect();
        $this->assertSame('ok', $check->fresh()->status);
        $this->assertSame('png-31.4', file_get_contents($check->path('base')));

        // ekran weryfikacji zabezpieczeń nie jest porównywany ani zapisywany
        $html = '<html><head><title>Just a moment...</title></head><body>cf-browser-verification</body></html>';
        $checker->check($client);
        $this->assertSame('error', $check->fresh()->status);
        $this->assertStringContainsString('ekran weryfikacji', $check->fresh()->error);
        $this->assertSame('png-31.4', file_get_contents($check->path('last')));

        // lista podstron: tylko adresy tej strony
        $this->actingAs($admin)->post("/clients/{$client->id}/visual/urls", ['urls' => "/kontakt\nhttps://obca.example/a"])->assertSessionHasErrors('urls');
        $this->actingAs($admin)->post("/clients/{$client->id}/visual/urls", ['urls' => "/kontakt\nsklep.example/koszyk"])->assertSessionHasNoErrors();
        $this->assertSame(['https://sklep.example/kontakt', 'https://sklep.example/koszyk'], $client->fresh()->visual_urls);
        $html = '<html><body>'.str_repeat('<p>treść strony</p>', 3000).'</body></html>';
        $checker->check($client->fresh());
        $this->assertSame(3, VisualCheck::count());
        $this->assertDatabaseMissing('visual_checks', ['url' => 'https://sklep.example/oferta']);
        VisualCheck::all()->each(fn ($c) => $checker->forget($c));
    }

    public function test_report_goes_as_pdf_attachment_with_short_signature(): void
    {
        config(['mail.default' => 'array', 'adpilot.leads.from_address' => 'biuro@agencja.example']);
        $user = $this->admin();
        $this->actingAs($user);
        Setting::put(['agency_name' => 'Marka AS', 'agency_sign_name' => 'Marka', 'agency_phone' => '600 000 000']);
        $audit = $this->audit(['report' => null]); // raport złożony z wyników technicznych
        $lead = Lead::create(['name' => 'Firma', 'website_url' => 'https://firma.example', 'email' => 'a@firma.example', 'source' => 'manual', 'status' => 'new',
            'web_audit_id' => $audit->id, 'score' => 50, 'hooks' => ['Brak certyfikatu SSL']]);
        $sent = fn () => app('mailer')->getSymfonyTransport()->messages()->map->getOriginalMessage();

        $this->post("/leads/{$lead->id}/message", ['variant' => 'report'])->assertSessionHasNoErrors();
        $this->assertStringContainsString($user->name."\nMarka · tel. 600 000 000", $lead->refresh()->message_body);
        $this->assertStringNotContainsString('Marka AS', $lead->message_body);

        // audyt w toku → nic nie wychodzi, lead zostaje nowy
        $audit->update(['status' => 'running']);
        $this->post("/leads/{$lead->id}/send")->assertSessionHasErrors('send');
        $this->assertSame('new', $lead->refresh()->status);
        $this->assertCount(0, $sent());

        $audit->update(['status' => 'done']);
        $this->post("/leads/{$lead->id}/send")->assertSessionHasNoErrors();
        $file = $sent()->last()->getAttachments()[0];
        $this->assertStringStartsWith('%PDF', $file->getBody());
        $this->assertSame('audyt-firma-example-'.$audit->created_at->format('Y-m-d').'.pdf', $file->getFilename());

        // odpowiedź: raport w załączniku, a po odznaczeniu – bez niego
        $lead->update(['status' => 'replied']);
        $this->post("/leads/{$lead->id}/reply-draft")->assertSessionHasNoErrors();
        $this->assertTrue($lead->refresh()->attach_report);
        $this->patch("/leads/{$lead->id}", ['attach_report' => false])->assertSessionHasNoErrors();
        $this->post("/leads/{$lead->id}/reply")->assertSessionHasNoErrors();
        $this->assertCount(0, $sent()->last()->getAttachments());

        // formularz darmowego audytu też wysyła PDF
        $lead->update(['consent_at' => now(), 'report_sent_at' => null]);
        app(PublicAuditForm::class)->deliver($lead->fresh());
        $form = $sent()->first(fn ($m) => str_contains((string) $m->getSubject(), 'Audyt strony firma.example'));
        $this->assertCount(1, $form->getAttachments());
        $this->assertStringNotContainsString('/audyt/', $form->getTextBody());
    }
}
