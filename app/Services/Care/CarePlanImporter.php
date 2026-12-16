<?php

namespace App\Services\Care;

use App\Models\CareTask;
use App\Models\Client;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Wgrywa gotowy plan opieki z pliku database/care-plans/{nazwa}.php: klient, zadania stałe z checklistami
 * i zadania jednorazowe na konkretne dni. Można uruchamiać wielokrotnie – niczego nie dubluje
 * i nie rusza zadań już wykonanych ani rozpoczętych checklist.
 */
class CarePlanImporter
{
    public function __construct(private CarePlanner $planner) {}

    /** @return array{client: Client, created_client: bool, templates: int, tasks: int, planned: int} */
    public function import(string $name): array
    {
        $file = database_path('care-plans/'.basename($name).'.php');
        if (! is_file($file)) {
            throw new InvalidArgumentException("Nie ma planu „{$name}” (database/care-plans).");
        }
        $plan = require $file;

        $host = fn (?string $u) => preg_replace('~^www\.~', '', strtolower((string) parse_url((string) $u, PHP_URL_HOST)));
        $client = Client::all()->first(fn (Client $c) => $host($c->website_url) !== '' && $host($c->website_url) === $host($plan['client']['website_url']));
        $created = ! $client;
        if ($client) {
            // Istniejący klient: uzupełnij tylko puste pola, notatkę o projekcie dopisz raz
            $fill = array_filter($plan['client'], fn ($v, $k) => $k !== 'notes' && blank($client->{$k}), ARRAY_FILTER_USE_BOTH);
            $notes = (string) $client->notes;
            if (! str_contains($notes, strtok($plan['client']['notes'], "\n"))) {
                $fill['notes'] = trim($notes."\n\n".$plan['client']['notes']);
            }
            $client->update($fill + ['has_care' => true, 'archived_at' => null]);
        } else {
            $client = Client::create($plan['client'] + ['has_care' => true, 'currency' => 'PLN']);
        }

        $position = (int) $client->careTemplates()->max('position');
        foreach ($plan['templates'] ?? [] as $t) {
            $existing = $client->careTemplates()->where('title', $t['title'])->first();
            $existing ? $existing->update($t) : $client->careTemplates()->create($t + ['start_month' => 1, 'active' => true, 'position' => ++$position]);
        }

        $tasks = 0;
        foreach ($plan['tasks'] ?? [] as $t) {
            $task = CareTask::firstOrCreate(
                ['client_id' => $client->id, 'care_template_id' => null, 'slot' => $t['date'], 'title' => $t['title']],
                ['period' => substr($t['date'], 0, 7), 'due_date' => $t['date'], 'description' => $t['description'] ?? null,
                    'kind' => $t['kind'] ?? null, 'checklist' => CarePlanner::freshChecklist($t['checklist'] ?? null)],
            );
            $tasks += (int) $task->wasRecentlyCreated;
        }

        // Zadania z harmonogramu: bieżący i następny miesiąc od razu widoczne w kalendarzu
        $now = CarbonImmutable::now()->startOfMonth();
        $planned = $this->planner->ensureMonth($client, $now) + $this->planner->ensureMonth($client, $now->addMonth());

        return ['client' => $client, 'created_client' => $created, 'templates' => count($plan['templates'] ?? []), 'tasks' => $tasks, 'planned' => $planned];
    }
}
