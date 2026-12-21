<?php

namespace App\Services\Work;

use App\Models\Client;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Zgłoszenia z maila: wiadomość z adresu kontaktowego klienta, która trafiła na skrzynkę firmową, staje się zadaniem
 * u tego klienta (jak zgłoszenie z formularza). Dopasowanie tylko po dokładnym adresie e-mail; brane są wiadomości
 * otrzymane po włączeniu funkcji. Wyłączone, dopóki nie włączysz w ustawieniach.
 */
class RequestInbox
{
    public static function enabled(): bool
    {
        return (bool) Setting::get('requests_from_mail', false);
    }

    /**
     * @param  iterable<array{id: string, from: string, subject: string, text: string, date?: ?string}>  $messages
     * @return int liczba utworzonych zadań
     */
    public function process(iterable $messages): int
    {
        if (! self::enabled()) {
            return 0;
        }
        $since = rescue(fn () => CarbonImmutable::parse((string) Setting::get('requests_from_mail_since')), now()->toImmutable(), false);
        $clients = Client::active()->whereNotNull('contact_email')->get(['id', 'name', 'contact_email', 'contact_name'])
            ->keyBy(fn (Client $c) => strtolower(trim((string) $c->contact_email)));
        $created = 0;
        foreach ($messages as $m) {
            $id = mb_substr((string) $m['id'], 0, 250);
            $client = $clients[strtolower(trim((string) $m['from']))] ?? null;
            $date = rescue(fn () => CarbonImmutable::parse($m['date'] ?? null), null, false);
            if (! $client || $id === '' || ! $date || $date->lt($since) || DB::table('lead_inbox_messages')->where('message_id', $id)->exists()
                || preg_match('/(auto-?reply|automatyczna odpowiedź|out of office|poza biurem|nieobecno)/iu', (string) $m['subject'])) {
                continue;
            }
            DB::table('lead_inbox_messages')->insert(['message_id' => $id, 'lead_id' => null, 'kind' => 'request', 'received_at' => $date, 'created_at' => now(), 'updated_at' => now()]);
            $text = trim(preg_split('/^(>.*|-{2,}\s*(original message|wiadomość oryginalna).*|(w dniu|dnia|on)\s.{5,120}(pisze|napisał|napisała|wrote):?\s*)$/imu',
                str_replace(["\r\n", "\r"], "\n", (string) $m['text']), 2)[0] ?? '');
            $due = now()->addWeekdays(3)->toDateString();
            $client->careTasks()->create([
                'title' => Str::limit(trim(preg_replace('/^((re|fwd?|odp|pd):\s*)+/i', '', (string) $m['subject'])) ?: 'Zgłoszenie e-mail', 200, ''),
                'description' => mb_substr($text, 0, 5000),
                'requester' => array_filter(['name' => $client->contact_name, 'email' => $m['from'], 'at' => $date->toDateTimeString(), 'via' => 'e-mail']),
                'source' => 'request',
                'due_date' => $due,
                'period' => substr($due, 0, 7),
            ]);
            $created++;
        }

        return $created;
    }
}
