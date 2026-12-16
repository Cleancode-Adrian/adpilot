<?php

namespace App\Services\Care;

use App\Models\CareTask;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Tekst statusu po kontroli (z checklisty zadania) i podsumowania miesiąca – do wklejenia w mail do klienta.
 * Niczego nie wysyła: zwraca adresata, temat wątku i treść.
 */
class CareStatusMail
{
    public const KINDS = ['full' => 'pełna', 'quick' => 'szybka', 'updates' => 'aktualizacje', 'summary' => 'podsumowanie miesiąca'];

    /** @return array{to: ?string, subject: string, body: string} */
    public function for(CareTask $task): array
    {
        $client = $task->client;

        return [
            'to' => $client->contact_email,
            'subject' => $client->name.' – statusy kontroli sklepu',
            'body' => $task->kind === 'summary' ? $this->summary($task) : $this->status($task),
        ];
    }

    private function status(CareTask $task): string
    {
        $date = CarbonImmutable::parse($task->done_at ?? $task->due_date)->format('d.m.Y');
        $lines = ['Kontrola '.(self::KINDS[$task->kind] ?? $task->title).' – '.$date, '', 'Sprawdzone:'];

        // Jedna linia na grupę raportu (punkt albo cały dział); stan grupy = najgorszy z jej punktów
        $groups = [];
        foreach ($this->items($task) as $i) {
            $groups[$i['group']][] = $i;
        }
        foreach ($groups as $label => $items) {
            $bad = array_filter($items, fn ($i) => in_array($i['status'], ['uwaga', 'blad'], true));
            $unchecked = count(array_filter($items, fn ($i) => $i['status'] === null));
            $state = match (true) {
                (bool) $bad => 'uwagi – '.implode('; ', array_map(fn ($i) => $this->problem($i), $bad)),
                $unchecked === count($items) => 'nie sprawdzano',
                $unchecked > 0 => 'OK (bez '.$unchecked.' '.($unchecked === 1 ? 'punktu' : 'punktów').')',
                default => 'OK',
            };
            $lines[] = '- '.$label.': '.$state;
        }

        $errors = array_filter($this->items($task), fn ($i) => $i['status'] === 'blad');
        $lines[] = '';
        $lines[] = 'Zaktualizowano: '.($task->kind === 'updates' ? (trim((string) $task->note) ?: '[lista z wersjami]') : 'nic');
        $lines[] = 'Wykryte problemy: '.($errors ? implode('; ', array_map(fn ($i) => $this->problem($i, true), $errors)).' – [proponowane działanie]' : 'brak');
        if ($task->kind !== 'updates' && trim((string) $task->note) !== '') {
            $lines[] = 'Uwagi: '.trim((string) $task->note);
        }
        $lines[] = 'Czas: '.$this->time((int) $task->minutes);

        return implode("\n", $lines);
    }

    private function summary(CareTask $task): string
    {
        $period = $task->period;
        $month = CarbonImmutable::createFromFormat('Y-m-d', $period.'-01');
        /** @var Collection<int, CareTask> $tasks */
        $tasks = $task->client->careTasks()->where('period', $period)->where('id', '!=', $task->id)->orderBy('due_date')->orderBy('id')->get();
        $done = $tasks->where('status', 'done');
        $dates = fn (string $kind) => $done->where('kind', $kind)->map(fn (CareTask $t) => CarbonImmutable::parse($t->done_at ?? $t->due_date)->format('d.m'))->values();
        $minutes = fn (Collection $c) => $this->time((int) $c->sum('minutes'));

        $first = $tasks->whereNotNull('checklist')->min('due_date');
        $before = $task->client->careTasks()->whereNotNull('checklist')->where('due_date', '<', $period.'-01')->exists();
        $partial = $first && ! $before && CarbonImmutable::parse($first)->day > 7;

        $lines = ['Podsumowanie miesiąca – '.$month->locale('pl')->isoFormat('MMMM YYYY')
            .($partial ? ' (okres niepełny, od '.CarbonImmutable::parse($first)->format('d.m.Y').')' : ''), ''];

        $full = $dates('full');
        $quick = $dates('quick');
        $lines[] = '1. Kontrole: '.($full->count() + $quick->count());
        $lines[] = '   - pełne: '.$full->count().($full->count() ? ' ('.$full->implode(', ').')' : '');
        $lines[] = '   - szybkie: '.$quick->count().($quick->count() ? ' ('.$quick->implode(', ').')' : '');

        $checks = $done->whereIn('kind', ['full', 'quick']);
        $updates = $done->where('kind', 'updates');
        $fixes = $done->whereNotIn('kind', ['full', 'quick', 'updates', 'summary']);
        $lines[] = '';
        $lines[] = '2. Czas pracy łącznie: '.$minutes($done);
        $lines[] = '   - kontrole: '.$minutes($checks);
        $lines[] = '   - aktualizacje: '.$minutes($updates);
        $lines[] = '   - poprawki: '.$minutes($fixes);

        $lines[] = '';
        $lines[] = '3. Aktualizacje:';
        $notes = $updates->filter(fn (CareTask $t) => trim((string) $t->note) !== '');
        foreach ($notes as $t) {
            $lines[] = '   - '.CarbonImmutable::parse($t->done_at ?? $t->due_date)->format('d.m').': '.trim((string) $t->note);
        }
        $notes->isEmpty() && $lines[] = '   - '.($updates->isEmpty() ? 'w tym miesiącu bez aktualizacji' : '[lista z wersjami]');

        $lines[] = '';
        $lines[] = '4. Wykryte problemy:';
        $problems = [];
        foreach ($tasks as $t) {
            foreach ($this->items($t) as $i) {
                if (in_array($i['status'], ['uwaga', 'blad'], true)) {
                    $problems[] = '   - '.CarbonImmutable::parse($t->due_date)->format('d.m').' ['.CareTask::CHECK_STATUSES[$i['status']].'] '.$this->problem($i, true).' – [naprawione / czeka na decyzję]';
                }
            }
        }
        array_push($lines, ...($problems ?: ['   - brak']));
        foreach ($fixes as $t) {
            $lines[] = '   - poprawka '.CarbonImmutable::parse($t->done_at ?? $t->due_date)->format('d.m').': '.$t->title.(trim((string) $t->note) !== '' ? ' – '.trim((string) $t->note) : '');
        }

        $lines[] = '';
        $lines[] = '5. Stan techniczny: wersja PHP [..], WordPress [..], kopie zapasowe [..], miejsce na serwerze [..], PageSpeed [..]';
        $lines[] = '';
        $lines[] = '6. Rekomendacje na kolejny miesiąc: [..]';

        return implode("\n", $lines);
    }

    /** @return list<array{group: string, text: string, status: ?string, comment: ?string}> */
    private function items(CareTask $task): array
    {
        $out = [];
        foreach ($task->checklist ?? [] as $section) {
            foreach ($section['items'] ?? [] as $i) {
                $out[] = ['group' => (string) ($i['report'] ?? $section['report'] ?? $section['section'] ?? ''), 'text' => (string) $i['text'],
                    'status' => $i['status'] ?? null, 'comment' => $i['comment'] ?? null];
            }
        }

        return $out;
    }

    /** Opis problemu: komentarz z checklisty, a gdy go nie ma – skrócona treść punktu. */
    private function problem(array $i, bool $withGroup = false): string
    {
        $text = trim((string) $i['comment']) !== '' ? trim((string) $i['comment'])
            : mb_strimwidth(rtrim(preg_split('/[.:]\s/u', $i['text'])[0], '.'), 0, 70, '…');

        return $withGroup ? $i['group'].': '.$text : $text;
    }

    private function time(int $minutes): string
    {
        return intdiv($minutes, 60).':'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
    }
}
