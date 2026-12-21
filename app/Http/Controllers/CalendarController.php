<?php

namespace App\Http\Controllers;

use App\Models\CareTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Kalendarz zadań do subskrypcji (plik iCalendar pod adresem z tokenem użytkownika): Kalendarz Google, Apple i Outlook
 * pobierają go same co kilka godzin. Tylko do odczytu – zadania odhacza się w panelu.
 */
class CalendarController extends Controller
{
    public function feed(string $token)
    {
        $user = User::where('calendar_token', $token)->firstOrFail();
        $today = CarbonImmutable::today();
        $tasks = CareTask::todo()->whereHas('client', fn ($q) => $q->active())->with('client:id,name')
            ->whereBetween('due_date', [$today->subDays(30)->toDateString(), $today->addDays(120)->toDateString()])
            ->orderBy('due_date')->limit(1500)->get(['id', 'client_id', 'title', 'description', 'due_date', 'source', 'updated_at']);

        $esc = fn (?string $v) => str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\;', '\,', '\n', '\n', ''], (string) $v);
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'adpilot';
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//AdPilot//Zadania//PL', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
            'X-WR-CALNAME:'.$esc(config('app.name').' – zadania'), 'X-WR-TIMEZONE:Europe/Warsaw', 'REFRESH-INTERVAL;VALUE=DURATION:PT2H', 'X-PUBLISHED-TTL:PT2H'];
        foreach ($tasks as $t) {
            $day = CarbonImmutable::parse($t->due_date);
            array_push($lines, 'BEGIN:VEVENT',
                "UID:task-{$t->id}@{$host}",
                'DTSTAMP:'.($t->updated_at ?? now())->utc()->format('Ymd\THis\Z'),
                'DTSTART;VALUE=DATE:'.$day->format('Ymd'),
                'DTEND;VALUE=DATE:'.$day->addDay()->format('Ymd'),
                'SUMMARY:'.$esc(($t->source === 'request' ? '📨 ' : '').$t->client->name.': '.$t->title),
                'DESCRIPTION:'.$esc(trim(mb_strimwidth((string) $t->description, 0, 600, '…')."\n".route('clients.care', $t->client_id))),
                'URL:'.route('clients.care', $t->client_id),
                'TRANSP:TRANSPARENT',
                'END:VEVENT');
        }
        $lines[] = 'END:VCALENDAR';

        // RFC 5545: linie do 75 bajtów, dłuższe łamane z wcięciem
        $fold = function (string $line): string {
            $out = '';
            while (strlen($line) > 73) {
                $cut = mb_strcut($line, 0, 73, 'UTF-8');
                $out .= $cut."\r\n ";
                $line = substr($line, strlen($cut));
            }

            return $out.$line;
        };

        return response(implode("\r\n", array_map($fold, $lines))."\r\n", 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="zadania.ics"',
            'Cache-Control' => 'private, max-age=900',
        ]);
    }

    /** Nowy adres kalendarza – stary przestaje działać (np. gdy link trafił w niepowołane ręce). */
    public function regenerate(Request $request)
    {
        $request->user()->forceFill(['calendar_token' => null])->save();
        $request->user()->calendarUrl();

        return back()->with('success', 'Wygenerowano nowy adres kalendarza – stary już nie działa. Dodaj subskrypcję ponownie.');
    }
}
