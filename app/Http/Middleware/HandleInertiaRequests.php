<?php

namespace App\Http\Middleware;

use App\Models\CareTask;
use App\Models\Lead;
use App\Models\Setting;
use App\Models\SiteMonitor;
use App\Models\WpEvent;
use App\Services\SystemStatus;
use Closure;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Laravel zapamiętuje „poprzedni adres” (cel back()) tylko przy zwykłym wczytaniu strony, a przejścia w panelu idą przez
     * Inertia (XHR). Bez tego zapis na /tasks wracał na ostatnią stronę wczytaną „na twardo”, np. /audits/4.
     */
    public function handle(Request $request, Closure $next)
    {
        $response = parent::handle($request, $next);

        if ($request->isMethod('GET') && $request->header('X-Inertia') && ! $request->header('X-Inertia-Partial-Component')
            && $request->hasSession() && $response->getStatusCode() === 200) {
            $request->session()->setPreviousUrl($request->fullUrl());
        }

        return $response;
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'invite_link' => fn () => $request->session()->get('invite_link'),
            ],
            'brand' => fn () => Setting::brand(),
            // stawka VAT do pokazywania kwot brutto obok netto (null = zwolniony z VAT)
            'vat_rate' => fn () => Setting::vatRate(),
            // działający stoper (pasek u góry) i nowe zgłoszenia od klientów (znaczek w menu)
            'timer' => fn () => $request->user() && ($t = CareTask::whereNotNull('timer_started_at')->with('client:id,name')->first(['id', 'client_id', 'title', 'minutes', 'timer_started_at']))
                ? ['id' => $t->id, 'title' => $t->title, 'minutes' => (int) $t->minutes, 'started_at' => $t->timer_started_at->toIso8601String(), 'client' => $t->client?->only(['id', 'name'])]
                : null,
            'requests_new' => fn () => $request->user() ? CareTask::todo()->where('source', 'request')->whereHas('client', fn ($q) => $q->active())->count() : 0,
            // Licznik w menu „Opieka”: zadania po terminie i na dziś (aktywni klienci)
            'care_due' => fn () => $request->user() ? CareTask::due()->whereHas('client', fn ($q) => $q->active())->count() : 0,
            // Alerty WordPress do sprawdzenia (krytyczne i ostrzeżenia) – znaczek przy „Wszyscy klienci”
            'wp_alerts' => fn () => $request->user() ? WpEvent::alerts()->whereHas('client', fn ($q) => $q->active())->count() : 0,
            'vault' => fn () => ['unlocked_until' => (int) $request->session()->get('vault.unlocked_until') ?: null, 'seconds' => (int) config('adpilot.security.vault_unlock_seconds')],
            // Leady do kontaktu: firma otworzyła raport albo minął termin przypomnienia
            'leads_hot' => fn () => $request->user() ? Lead::where(fn ($q) => $q->where('status', 'contacted')
                ->where(fn ($w) => $w->whereNotNull('report_viewed_at')->orWhere('followup_at', '<=', now())))
                ->orWhere(fn ($q) => $q->where('status', 'replied')->whereNotNull('wants_contact_at')->where('followup_at', '<=', now()))->count() : 0,
            'sites_down' => fn () => $request->user() ? SiteMonitor::where('enabled', true)->where('status', 'down')->whereHas('client', fn ($q) => $q->active())->count() : 0,
            'admin' => fn () => $request->user()?->is_admin ? [
                'problems' => app(SystemStatus::class)->problemCount(),
            ] : null,
        ];
    }
}
