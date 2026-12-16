<?php

namespace Tests\Feature;

use App\Models\CareTask;
use App\Models\Client;
use App\Models\User;
use App\Services\Care\CarePlanImporter;
use App\Services\Care\CarePlanner;
use App\Services\Care\CareStatusMail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CareScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_beefmarks_plan_weekly_schedule_checklists_and_status_mail(): void
    {
        $this->travelTo('2026-12-16 09:00:00');
        $r = app(CarePlanImporter::class)->import('beefmarks');
        $client = $r['client'];
        $this->assertTrue($r['created_client']);
        $this->assertSame('sklep@beefmarks.pl', $client->contact_email);
        $this->assertSame(4, $client->careTemplates()->count());

        // Grudzień: plan startowy od 17.12, bez zadań z harmonogramu (ten obowiązuje od stycznia) i bez 24–26.12
        $dec = $client->careTasks()->where('period', '2026-12')->orderBy('due_date')->orderBy('id')->get();
        $this->assertSame(['2026-12-17', '2026-12-18', '2026-12-21', '2026-12-23', '2026-12-28', '2026-12-30', '2026-12-31', '2026-12-31'],
            $dec->map(fn ($t) => substr((string) $t->due_date, 0, 10))->all());
        $this->assertSame(['full', 'quick', 'full', 'quick', 'full', 'quick', 'quick', 'summary'], $dec->pluck('kind')->all());
        $this->assertTrue($dec->every(fn ($t) => $t->care_template_id === null));

        // Styczeń 2027: pon pełna, śr + pt szybka; 1.01 (święto, piątek) bez kontroli, 6.01 (święto) → czw 7.01
        $jan = $client->careTasks()->where('period', '2027-01')->orderBy('due_date')->get();
        $dates = fn (string $kind) => $jan->where('kind', $kind)->map(fn ($t) => substr((string) $t->due_date, 8, 2))->values()->all();
        $this->assertSame(['04', '11', '18', '25'], $dates('full'));
        $this->assertSame(['07', '08', '13', '15', '20', '22', '27', '29'], $dates('quick'));
        $this->assertSame(['11'], $dates('updates'), 'aktualizacje w 2. poniedziałek');
        $this->assertSame(['29'], $dates('summary'), 'podsumowanie w ostatni dzień roboczy');

        // Ponowne wgranie niczego nie dubluje
        $again = app(CarePlanImporter::class)->import('beefmarks');
        $this->assertSame([0, 0], [$again['tasks'], $again['planned']]);
        $this->assertSame(1, Client::count());
        $this->assertSame($dec->count() + $jan->count(), CareTask::count());

        // Checklisty: szybka 12 punktów, pełna 38, aktualizacje 10 + działy B, C, E z pełnej
        $count = fn (CareTask $t) => array_sum(array_map(fn ($s) => count($s['items']), $t->checklist));
        $quick = $dec[1];
        $this->assertSame(12, $count($quick));
        $this->assertSame(38, $count($dec[2]));
        $this->assertSame(10 + 4 + 9 + 2, $count($jan->firstWhere('kind', 'updates')));

        // Odhaczanie punktów: OK / UWAGA / BŁĄD + komentarz
        $this->actingAs(User::factory()->create());
        foreach ($quick->checklist as $si => $section) {
            foreach ($section['items'] as $ii => $item) {
                $this->patch("/care/tasks/{$quick->id}/checklist", ['section' => $si, 'item' => $ii, 'status' => 'ok'])->assertRedirect();
            }
        }
        $this->patch("/care/tasks/{$quick->id}/checklist", ['section' => 1, 'item' => 2, 'status' => 'blad', 'comment' => 'brak ceny z 30 dni na karcie'])->assertRedirect();
        $this->patch("/care/tasks/{$quick->id}/checklist", ['section' => 9, 'item' => 0, 'status' => 'ok'])->assertNotFound();
        $this->patch("/care/tasks/{$quick->id}/checklist", ['section' => 0, 'item' => 0, 'status' => 'super'])->assertSessionHasErrors('status');
        $this->patch("/care/tasks/{$quick->id}", ['status' => 'done', 'minutes' => 50]);
        $quick->refresh();
        $this->assertSame('blad', $quick->checklist[1]['items'][2]['status']);

        $mail = $this->getJson("/care/tasks/{$quick->id}/status-text")->assertOk()->json();
        $this->assertSame('sklep@beefmarks.pl', $mail['to']);
        $this->assertSame('Beefmarks – statusy kontroli sklepu', $mail['subject']);
        $this->assertStringContainsString('Kontrola szybka – 16.12.2026', $mail['body']);
        $this->assertStringContainsString('- Daty dostawy: OK', $mail['body']);
        $this->assertStringContainsString('- Ceny promocyjne: uwagi – brak ceny z 30 dni na karcie', $mail['body']);
        $this->assertStringContainsString('Wykryte problemy: Ceny promocyjne: brak ceny z 30 dni na karcie', $mail['body']);
        $this->assertStringContainsString('Czas: 0:50', $mail['body']);

        // Podsumowanie grudnia: okres niepełny, liczba kontroli i czas
        $summary = app(CareStatusMail::class)->for($dec->last())['body'];
        $this->assertStringContainsString('okres niepełny, od 17.12.2026', $summary);
        $this->assertStringContainsString('szybkie: 1 (16.12)', $summary);
        $this->assertStringContainsString('kontrole: 0:50', $summary);
        $this->assertStringContainsString('[BŁĄD] Ceny promocyjne: brak ceny z 30 dni na karcie', $summary);

        $this->get("/clients/{$client->id}/care?month=2027-01")->assertOk();
        $this->get('/care')->assertOk();
    }

    public function test_calendar_template_from_form_and_monthly_templates_still_work(): void
    {
        $this->travelTo('2027-03-01 09:00:00');
        $this->actingAs(User::factory()->create());
        $client = Client::create(['name' => 'Sklep', 'website_url' => 'https://sklep.example', 'currency' => 'PLN', 'has_care' => true]);

        $this->post("/clients/{$client->id}/care/templates", ['title' => 'Kontrola', 'frequency' => 'weekly', 'weekdays' => [5, 1]])->assertRedirect();
        $this->post("/clients/{$client->id}/care/templates", ['title' => 'Bez dni', 'frequency' => 'weekly'])->assertSessionHasErrors('weekdays');
        $this->post("/clients/{$client->id}/care/templates", ['title' => 'Kopia', 'frequency' => 'monthly', 'due_day' => 10])->assertRedirect();

        // marzec 2027: Poniedziałek Wielkanocny 29.03 → wtorek 30.03
        $tasks = $client->careTasks()->where('period', '2027-03')->orderBy('due_date')->get();
        $this->assertSame(['01', '05', '08', '12', '15', '19', '22', '26', '30'],
            $tasks->where('title', 'Kontrola')->map(fn ($t) => substr((string) $t->due_date, 8, 2))->values()->all());
        $this->assertSame(1, $tasks->where('title', 'Kopia')->count());
        $this->assertSame(0, app(CarePlanner::class)->ensureMonth($client, CarbonImmutable::parse('2027-03-01')), 'planowanie jest idempotentne');

        // wstrzymanie planu usuwa niewykonane przyszłe zadania, wykonane zostają
        $tasks->firstWhere('title', 'Kontrola')->update(['status' => 'done', 'done_at' => now()]);
        $template = $client->careTemplates()->where('title', 'Kontrola')->first();
        $this->patch("/care/templates/{$template->id}", ['active' => false])->assertRedirect();
        $this->assertSame(1, $client->careTasks()->where('title', 'Kontrola')->count());
    }
}
