<?php

namespace Tests\Feature;

use App\Mail\ClientAlertMail;
use App\Mail\ReportReadyMail;
use App\Models\CareTask;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Report;
use App\Models\Setting;
use App\Models\User;
use App\Services\Care\CareAutoCheck;
use App\Services\Reports\WorkReportAutomation;
use App\Services\Work\RequestInbox;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Automatyzacje: raport z prac na koniec miesiąca, kontrole w checklistach, status do klienta, zgłoszenia z maila, podsumowanie tygodnia. */
class AutomationTest extends TestCase
{
    use RefreshDatabase;

    private function client(array $extra = []): Client
    {
        return Client::create($extra + ['name' => 'Sklep', 'website_url' => 'https://sklep.example', 'currency' => 'PLN', 'contact_email' => 'wlasciciel@sklep.example', 'has_care' => true]);
    }

    public function test_monthly_work_report_is_created_and_sent_on_last_workday(): void
    {
        Mail::fake();
        $send = $this->client(['work_report_mode' => 'send']);
        $draft = $this->client(['name' => 'Szkic', 'work_report_mode' => 'draft', 'contact_email' => 'b@b.example']);
        $empty = $this->client(['name' => 'Bez zadań', 'work_report_mode' => 'send']);
        $off = $this->client(['name' => 'Wyłączony']);
        foreach ([$send, $draft, $off] as $c) {
            $c->careTasks()->create(['title' => 'Aktualizacje', 'period' => '2027-01', 'due_date' => '2027-01-11', 'status' => 'done', 'done_at' => '2027-01-11 10:00:00', 'minutes' => 45]);
        }
        $auto = app(WorkReportAutomation::class);

        // styczeń 2027 kończy się w niedzielę – ostatni dzień roboczy to piątek 29.01
        $this->assertArrayHasKey('skipped', $auto->run(CarbonImmutable::parse('2027-01-28 16:00')));
        $this->assertArrayHasKey('skipped', $auto->run(CarbonImmutable::parse('2027-01-31 16:00')));
        $this->travelTo('2027-01-29 16:00');
        $this->assertSame(['created' => 2, 'sent' => 1], $auto->run(CarbonImmutable::now()));
        $this->assertSame(['created' => 0, 'sent' => 0], $auto->run(CarbonImmutable::now()), 'drugi raz nie dubluje');

        Mail::assertSent(ReportReadyMail::class, 1);
        Mail::assertSent(ReportReadyMail::class, fn ($m) => $m->hasTo('wlasciciel@sklep.example'));
        $this->assertNotNull($send->reports()->first()->sent_at);
        $this->assertNull($draft->reports()->first()->sent_at);
        $this->assertSame(0, $empty->reports()->count() + $off->reports()->count());
        $this->assertSame('Aktualizacje', $send->reports()->first()->data['items'][0]['title']);
        $this->assertSame(2, Report::count());
    }

    public function test_auto_check_fills_only_what_it_can_verify(): void
    {
        $home = '<html><body><a href="/sklep/">Sklep</a><a href="/kontakt/">Kontakt</a><a href="/zepsuta/">Zepsuta</a><a href="https://inna.example/">Obca</a></body></html>';
        $broken = true;
        Http::fake(function (Request $r) use ($home, &$broken) {
            $u = $r->url();

            return match (true) {
                str_starts_with($u, 'http://sklep.example') => Http::response('', 301, ['Location' => 'https://sklep.example/']),
                rtrim($u, '/') === 'https://sklep.example' => Http::response($home),
                str_contains($u, '/zepsuta') => Http::response('', $broken ? 500 : 200),
                str_contains($u, 'sitemap_index.xml'), str_contains($u, 'robots.txt') => Http::response("User-agent: *\nDisallow: /wp-admin/"),
                str_contains($u, 'sklep.example') => Http::response('ok'),
                default => Http::response('', 404),
            };
        });
        $this->partialMock(CareAutoCheck::class, fn ($m) => $m->shouldAllowMockingProtectedMethods()->shouldReceive('certificate')
            ->andReturn(['validTo_time_t' => now()->addDays(60)->timestamp]));
        $item = fn (string $text, array $extra = []) => $extra + ['text' => $text, 'expected' => '', 'status' => null, 'comment' => null];
        $task = $this->client()->careTasks()->create(['title' => 'Kontrola', 'period' => now()->format('Y-m'), 'due_date' => now()->toDateString(), 'status' => 'todo', 'kind' => 'full',
            'checklist' => [['section' => 'A', 'items' => [
                $item('Strona główna, 2 kategorie, koszyk, kasa.'),
                $item('Certyfikat SSL i przekierowania (http → https).'),
                $item('Sitemap (/sitemap_index.xml) i robots.txt.'),
                $item('Czas ładowania (PageSpeed) dla strony głównej.'),
                $item('Wyślij formularz kontaktowy (z dopiskiem TEST).'),
                $item('Certyfikat SSL – drugi punkt oceniony ręcznie.', ['status' => 'uwaga', 'comment' => 'sprawdziłem sam']),
            ]]]]);
        $this->actingAs(User::factory()->create());

        $this->post("/care/tasks/{$task->id}/auto-check")->assertSessionHasNoErrors();
        $items = $task->refresh()->checklist[0]['items'];
        $this->assertSame('blad', $items[0]['status']);
        $this->assertStringContainsString('/zepsuta (500)', $items[0]['comment']);
        $this->assertSame('ok', $items[1]['status']);
        $this->assertStringContainsString('przekierowanie http → https działa', $items[1]['comment']);
        $this->assertSame('ok', $items[2]['status']);
        $this->assertNull($items[3]['status'], 'czas odpowiedzi to tylko notatka');
        $this->assertStringContainsString('odpowiedź serwera strony głównej', $items[3]['comment']);
        $this->assertSame([null, null], [$items[4]['status'], $items[4]['comment']], 'formularza automat nie sprawdza');
        $this->assertSame(['uwaga', 'sprawdziłem sam'], [$items[5]['status'], $items[5]['comment']], 'ręcznej oceny nie rusza');

        // po naprawie: błąd znika, ale OK przy punkcie „do obejrzenia” stawia tylko człowiek
        $broken = false;
        $this->post("/care/tasks/{$task->id}/auto-check");
        $items = $task->refresh()->checklist[0]['items'];
        $this->assertNull($items[0]['status']);
        $this->assertStringContainsString('sprawdź ręcznie', $items[0]['comment']);

        // poranne uruchomienie: tylko gdy włączone
        $this->artisan('care:auto-check')->expectsOutputToContain('wyłączone');
        Setting::put(['care_auto_check' => '1']);
        $this->artisan('care:auto-check')->expectsOutputToContain('Uzupełnione punkty checklist: 4');
    }

    public function test_status_is_sent_to_client_in_one_thread(): void
    {
        Mail::fake();
        $client = $this->client();
        $task = $client->careTasks()->create(['title' => 'Kontrola', 'period' => '2027-01', 'due_date' => '2027-01-11', 'status' => 'done', 'kind' => 'quick',
            'checklist' => [['section' => 'A', 'report' => 'Dostępność stron', 'items' => [['text' => 'Strona główna', 'expected' => '', 'status' => 'ok', 'comment' => null]]]]]);
        $this->actingAs(User::factory()->create());

        $this->post("/care/tasks/{$task->id}/status-send", ['body' => 'Wykryte problemy: [proponowane działanie]'])->assertSessionHasErrors('status');
        $this->post("/care/tasks/{$task->id}/status-send", ['body' => "Kontrola szybka – 11.01.2027\nWykryte problemy: brak"])->assertSessionHasNoErrors();
        $this->assertNotNull($task->refresh()->status_sent_at);

        $client->update(['contact_email' => null]);
        $this->post("/care/tasks/{$task->id}/status-send", ['body' => 'Treść'])->assertSessionHasErrors('status');
    }

    public function test_requests_from_client_mail_become_tasks(): void
    {
        $client = $this->client();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'two_factor_confirmed_at' => now()]));
        $inbox = app(RequestInbox::class);
        $msg = fn (string $id, string $from, string $date, string $subject = 'Re: Zmiana ceny na stronie') => ['id' => $id, 'from' => $from, 'subject' => $subject, 'date' => $date,
            'text' => "Proszę zmienić cenę produktu X na 99 zł.\n\nW dniu 10.01.2027 Adrian pisze:\n> stara treść"];

        $this->assertSame(0, $inbox->process([$msg('r0', 'wlasciciel@sklep.example', '2027-01-12 09:00')]), 'wyłączone');
        $this->travelTo('2027-01-12 10:00');
        Setting::put(['requests_from_mail' => '1', 'requests_from_mail_since' => now()->toIso8601String()]);
        $messages = [
            $msg('r1', 'wlasciciel@sklep.example', '2027-01-12 09:00'),   // sprzed włączenia
            $msg('r2', 'Wlasciciel@Sklep.example', '2027-01-12 11:00'),
            $msg('r3', 'obcy@gdzies.example', '2027-01-12 11:05'),
            $msg('r4', 'wlasciciel@sklep.example', '2027-01-12 11:10', 'Automatyczna odpowiedź: urlop'),
        ];
        $this->assertSame(1, $inbox->process($messages));
        $this->assertSame(0, $inbox->process($messages), 'ta sama poczta drugi raz nic nie tworzy');
        $task = CareTask::where('source', 'request')->sole();
        $this->assertSame([$client->id, 'Zmiana ceny na stronie', 'Proszę zmienić cenę produktu X na 99 zł.', 'todo'], [$task->client_id, $task->title, $task->description, $task->status]);
        $this->assertSame('e-mail', $task->requester['via']);
    }

    public function test_lead_reply_template_and_weekly_summary(): void
    {
        Mail::fake();
        $this->actingAs(User::factory()->create(['name' => 'Adrian', 'is_admin' => true]));
        $lead = Lead::create(['name' => 'Alfa', 'email' => 'biuro@alfa.example', 'website_url' => 'https://alfa.example', 'source' => 'manual', 'status' => 'contacted',
            'contacted_at' => now()->subDays(8), 'message_subject' => 'Strona alfa.example – kilka rzeczy do poprawy', 'message_body' => 'pierwsza wiadomość']);
        $this->post("/leads/{$lead->id}/reply")->assertSessionHasErrors('send'); // jeszcze nie odpisała
        $lead->update(['status' => 'replied', 'replied_at' => now()->subDays(8)]);
        $this->post("/leads/{$lead->id}/reply-draft")->assertSessionHasNoErrors();
        $lead->refresh();
        $this->assertSame('Re: Strona alfa.example – kilka rzeczy do poprawy', $lead->message_subject);
        $this->assertStringContainsString('dziękuję za odpowiedź', $lead->message_body);
        $this->assertStringContainsString('Adrian', $lead->message_body);
        $this->post("/leads/{$lead->id}/reply")->assertSessionHasNoErrors();
        $lead->refresh();
        $this->assertSame('replied', $lead->status);
        $this->assertTrue($lead->followup_at->isFuture());
        $this->assertStringContainsString('wysłano odpowiedź', $lead->notes);
        $lead->update(['opted_out' => true]);
        $this->post("/leads/{$lead->id}/reply")->assertSessionHasErrors('send');

        // podsumowanie tygodnia: wyłączone domyślnie, potem e-mail do administratorów
        $this->client()->careTasks()->create(['title' => 'Zadanie', 'period' => now()->format('Y-m'), 'due_date' => now()->subWeek()->toDateString(), 'status' => 'done',
            'done_at' => now()->subWeek()->startOfWeek()->addDay(), 'minutes' => 95]);
        $this->artisan('adpilot:weekly')->expectsOutputToContain('wyłączone');
        Mail::assertNotSent(ClientAlertMail::class);
        $this->post('/admin/automation', ['care_auto_check' => false, 'requests_from_mail' => true, 'weekly_summary' => true])->assertSessionHasNoErrors();
        $this->assertNotNull(Setting::get('requests_from_mail_since'));
        $this->artisan('adpilot:weekly');
        Mail::assertSent(ClientAlertMail::class, fn ($m) => str_contains(implode("\n", $m->lines), 'Sklep: 1 h 35 min (1 zadań)'));
    }
}
