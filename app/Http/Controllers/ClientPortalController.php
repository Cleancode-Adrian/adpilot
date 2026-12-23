<?php

namespace App\Http\Controllers;

use App\Models\CareTask;
use App\Models\Client;
use App\Models\Report;
use App\Models\Setting;
use App\Services\Leads\PublicAuditForm;
use Illuminate\Support\Facades\DB;

/**
 * Strona klienta pod jednym linkiem (token, bez logowania): stan strony, ostatnie i zaplanowane prace,
 * raporty, zgłoszenia i przycisk nowego zgłoszenia. Tylko do odczytu – bez cen, notatek wewnętrznych i dostępów.
 */
class ClientPortalController extends Controller
{
    private const MONTHS = [1 => 'styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];

    public function show(string $token)
    {
        $client = Client::active()->where('portal_token', $token)->firstOrFail();
        $monitor = $client->siteMonitor;
        $up = DB::table('uptime_daily')->where('client_id', $client->id)->where('date', '>=', now()->subDays(30)->toDateString())
            ->selectRaw('SUM(checks) as c, SUM(failures) as f')->first();

        return view('portal.show', [
            'client' => $client,
            'brand' => Setting::brandFor($client),
            'site' => $monitor && $monitor->enabled ? [
                'status' => $monitor->status,
                'down_since' => $monitor->down_since,
                'checked_at' => $monitor->last_checked_at,
                'response_ms' => $monitor->last_response_ms,
                'ssl_days' => $monitor->sslDaysLeft(),
                'ssl_until' => $monitor->ssl_expires_at,
                'uptime' => $up && $up->c ? round(100 - $up->f / $up->c * 100, 2) : null,
            ] : null,
            'done' => $client->careTasks()->where('status', 'done')->where('done_at', '>=', now()->subDays(60))
                ->orderByDesc('done_at')->limit(15)->get(['id', 'title', 'done_at', 'source']),
            'planned' => $client->careTasks()->where('status', 'todo')->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'request'))
                ->whereBetween('due_date', [now()->toDateString(), now()->addDays(14)->toDateString()])
                ->orderBy('due_date')->limit(10)->get(['id', 'title', 'due_date']),
            'requests' => $client->careTasks()->where('source', 'request')->where('created_at', '>=', now()->subMonths(6))
                ->orderByDesc('id')->limit(12)->get(['id', 'title', 'status', 'due_date', 'done_at', 'created_at'])
                ->map(fn (CareTask $t) => ['title' => preg_replace('/^PILNE:\s*/u', '', $t->title), 'created_at' => $t->created_at,
                    'status' => $t->status, 'due_date' => $t->due_date, 'done_at' => $t->done_at]),
            'reports' => $client->reports()->whereIn('type', ['client', 'work'])->whereNotNull('sent_at')->orderByDesc('period_start')->limit(12)->get()
                ->map(fn (Report $r) => ['label' => ($r->type === 'work' ? 'Raport z prac' : 'Raport z reklam').' – '.self::MONTHS[$r->period_start->month].' '.$r->period_start->year,
                    'url' => route('public.report', [$client->report_token, $r->id]), 'pdf' => route('public.report.pdf', [$client->report_token, $r->id])]),
            'request_url' => $client->requestUrl(),
            // polecenia: tylko u własnych klientów, gdy opis nagrody jest ustawiony, a formularz działa
            'referral' => ! $client->agency_id && Setting::get('referral_text') && PublicAuditForm::enabled()
                ? ['text' => Setting::get('referral_text'), 'url' => $client->referralUrl()] : null,
        ]);
    }
}
