<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\User;
use App\Services\Reports\AiReportWriter;
use App\Services\SystemStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Throwable;

/** Panel administratora: status, ustawienia agencji, zespół. */
class AdminController extends Controller
{
    // ---------------------------------------------------------------- Status

    public function status(SystemStatus $status)
    {
        return Inertia::render('admin/status', [
            'checks' => $status->checks(),
            'integrations' => $status->integrations(),
        ]);
    }

    public function testMail(Request $request)
    {
        try {
            Mail::raw('To jest testowa wiadomość z panelu '.Setting::brand()['name'].'. Poczta działa poprawnie.', function ($m) use ($request) {
                $m->to($request->user()->email)->subject('Test poczty – '.Setting::brand()['name']);
            });
        } catch (Throwable $e) {
            return back()->with('error', 'Wysyłka nie powiodła się: '.$e->getMessage());
        }
        $note = in_array(config('mail.default'), ['log', 'array'], true) ? ' (MAIL_MAILER=log – wiadomość trafiła do storage/logs/laravel.log, nie do skrzynki)' : '';

        return back()->with('success', 'Wysłano testowy e-mail na '.$request->user()->email.$note);
    }

    public function testAi()
    {
        if (! config('adpilot.ai.api_key')) {
            return back()->with('error', 'Brak ANTHROPIC_API_KEY w .env.');
        }
        [$text, $model] = app(AiReportWriter::class)->ping();

        return $text
            ? back()->with('success', "AI działa ({$model}): „{$text}”")
            : back()->with('error', 'Nie udało się połączyć z AI – szczegóły w storage/logs/laravel.log.');
    }

    // ---------------------------------------------------------------- Ustawienia agencji

    public function settings()
    {
        return Inertia::render('admin/settings', ['settings' => Setting::all_(), 'brand' => Setting::brand(),
            'automation' => [
                'care_auto_check' => (bool) Setting::get('care_auto_check', false),
                'requests_from_mail' => (bool) Setting::get('requests_from_mail', false),
                'weekly_summary' => (bool) Setting::get('weekly_summary', false),
                'public_audit' => (bool) Setting::get('public_audit', false),
                'public_audit_url' => route('public.free-audit'),
                'client_audits' => (bool) Setting::get('client_audits', false),
                'visual_check' => (bool) Setting::get('visual_check', false),
                'visual_threshold' => (int) \App\Services\Monitoring\VisualChecker::threshold(),
                'visual_ready' => app(\App\Services\Monitoring\VisualChecker::class)->available(),
                'inbox_ready' => \App\Services\Leads\LeadInbox::configured(),
            ]]);
    }

    /** Włączniki automatyzacji – każda domyślnie wyłączona. */
    public function updateAutomation(Request $request)
    {
        $data = $request->validate(['care_auto_check' => 'required|boolean', 'requests_from_mail' => 'required|boolean', 'weekly_summary' => 'required|boolean',
            'public_audit' => 'sometimes|boolean', 'client_audits' => 'sometimes|boolean', 'visual_check' => 'sometimes|boolean', 'visual_threshold' => 'sometimes|integer|min:1|max:60']);
        $threshold = $data['visual_threshold'] ?? null;
        unset($data['visual_threshold']);
        $wasOn = (bool) Setting::get('requests_from_mail', false);
        Setting::put(array_map(fn ($v) => $v ? '1' : '0', $data) + ($threshold ? ['visual_threshold' => (string) $threshold] : [])
            // zgłoszenia z maila: tylko wiadomości otrzymane od chwili włączenia
            + ($data['requests_from_mail'] && ! $wasOn ? ['requests_from_mail_since' => now()->toIso8601String()] : []));

        return back()->with('success', 'Zapisano automatyzacje.');
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate([
            'agency_name' => 'required|string|max:100',
            'agency_sign_name' => 'nullable|string|max:100',
            'agency_address' => 'nullable|string|max:200',
            'agency_email' => 'nullable|email',
            'agency_phone' => 'nullable|string|max:40',
            'agency_website' => 'nullable|string|max:150',
            'brand_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'report_footer' => 'nullable|string|max:500',
            'vat_rate' => ['nullable', 'regex:/^(zw|\d{1,2}(\.\d{1,2})?)$/'],
            'target_hourly_rate' => 'nullable|numeric|min:0|max:100000',
            'logo' => 'nullable|image|mimes:png,jpg,jpeg,webp|max:2048',
            'remove_logo' => 'boolean',
        ]);

        if ($request->hasFile('logo')) {
            $old = Setting::get('agency_logo');
            $data['agency_logo'] = $request->file('logo')->store('branding', 'public');
            $old && Storage::disk('public')->delete($old);
        } elseif ($request->boolean('remove_logo')) {
            Storage::disk('public')->delete((string) Setting::get('agency_logo'));
            $data['agency_logo'] = null;
        }
        unset($data['logo'], $data['remove_logo']);
        Setting::put($data);

        return back()->with('success', 'Zapisano ustawienia agencji.');
    }

    // ---------------------------------------------------------------- Zespół

    public function team()
    {
        return Inertia::render('admin/team', [
            'users' => User::orderBy('name')->get(['id', 'name', 'email', 'is_admin', 'daily_digest', 'last_login_at', 'created_at']),
        ]);
    }

    public function storeUser(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|unique:users,email',
            'is_admin' => 'boolean',
        ]);
        $user = User::create($data + ['password' => Str::password(32), 'email_verified_at' => now()]);

        return $this->invite($user, "Dodano {$user->name}.");
    }

    public function resendInvite(User $user)
    {
        return $this->invite($user, 'Wysłano ponownie.');
    }

    /**
     * Wysyła e-mail z linkiem do ustawienia hasła. Gdy poczta nie działa (np. brak SMTP),
     * nie wywraca strony – pokazuje link do ręcznego przekazania (ważny tyle co zwykły reset).
     */
    private function invite(User $user, string $prefix)
    {
        $token = Password::broker()->createToken($user);
        try {
            $user->sendPasswordResetNotification($token);

            return back()->with('success', "$prefix Link do ustawienia hasła wysłano na {$user->email}.");
        } catch (Throwable $e) {
            report($e);
            $link = url(route('password.reset', ['token' => $token, 'email' => $user->email], false));

            return back()
                ->with('error', "$prefix Nie udało się wysłać e-maila (".Str::limit($e->getMessage(), 140).'). Przekaż link poniżej ręcznie i sprawdź ustawienia poczty w Statusie.')
                ->with('invite_link', $link);
        }
    }

    public function updateUser(Request $request, User $user)
    {
        $data = $request->validate(['is_admin' => 'boolean', 'daily_digest' => 'boolean']);
        if ($user->is($request->user()) && array_key_exists('is_admin', $data) && ! $data['is_admin']) {
            return back()->with('error', 'Nie możesz odebrać uprawnień administratora samemu sobie.');
        }
        $user->update($data);

        return back()->with('success', 'Zapisano.');
    }

    public function destroyUser(Request $request, User $user)
    {
        abort_if($user->is($request->user()), 422, 'Nie możesz usunąć własnego konta tutaj.');
        $user->delete();

        return back()->with('success', 'Usunięto użytkownika.');
    }
}
