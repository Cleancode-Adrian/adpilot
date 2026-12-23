<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Lead;
use App\Models\Setting;
use App\Services\Growth\Packages;
use App\Services\Growth\PublicTests;
use App\Services\Leads\LeadMailer;
use App\Services\Leads\PublicAuditForm;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Publiczny „darmowy audyt strony” i testy tematyczne (bez logowania) oraz strona z wynikiem i prośbą o kontakt.
 * Formularze działają dopiero po włączeniu w Ustawienia agencji → Automatyzacje. Wymagają zaznaczonej zgody na kontakt –
 * jej treść, data i adres IP zapisują się przy leadzie. Strona wyniku działa zawsze (prowadzą do niej kody z listów).
 */
class FreeAuditController extends Controller
{
    public function show(?string $test = null)
    {
        return view('audits.free', $this->viewData($test));
    }

    public function submit(Request $request, PublicAuditForm $form, ?string $test = null)
    {
        $view = $this->viewData($test);
        // pułapka na boty – pole niewidoczne dla ludzi
        if (filled($request->input('company_site'))) {
            return view('audits.free', ['sent' => true] + $view);
        }
        $data = $request->validate([
            'url' => 'required|string|max:300',
            'email' => 'required|email|max:190',
            'name' => 'nullable|string|max:120',
            'phone' => 'nullable|string|max:40',
            'consent' => 'accepted',
        ], ['consent.accepted' => 'Bez zgody na kontakt nie możemy przesłać raportu.'], ['url' => 'adres strony', 'email' => 'e-mail', 'name' => 'imię / firma', 'phone' => 'telefon']);

        if (! ($data['url'] = Client::normalizeUrl($data['url']))) {
            throw ValidationException::withMessages(['url' => 'Nieprawidłowy adres – wpisz np. twojafirma.pl']);
        }
        if (! LeadMailer::validAddress($data['email'])) {
            throw ValidationException::withMessages(['email' => 'Podaj adres e-mail, na który mamy wysłać raport.']);
        }
        if (PublicAuditForm::limitReached()) {
            throw ValidationException::withMessages(['url' => 'Dziś przyjęliśmy już komplet zgłoszeń – prosimy spróbować jutro.']);
        }
        $data['url'] = parse_url($data['url'], PHP_URL_SCHEME).'://'.parse_url($data['url'], PHP_URL_HOST);
        $code = $request->query('p');
        $lead = $form->submit($data + [
            'test' => $test,
            // skąd przyszła firma: ?z=facebook w linku; ?p=kod = polecenie od klienta
            'campaign' => is_string($z = $request->query('z')) ? mb_substr(preg_replace('/[^\pL\d_-]+/u', '', $z), 0, 40) : null,
            'referred_by' => is_string($code) && $code !== '' ? Client::active()->where('referral_code', $code)->value('id') : null,
        ], $request->ip());

        return redirect()->to($lead->publicUrl());
    }

    /** Wynik: w trakcie audytu strona sama się odświeża. */
    public function result(string $token)
    {
        $lead = Lead::where('public_token', $token)->with('audit')->firstOrFail();
        $audit = $lead->audit;
        $done = $audit?->status === 'done';
        if (! auth()->check() && $lead->contact_channel === 'letter' && $lead->status !== 'new') {
            $lead->update(['report_views' => $lead->report_views + 1, 'report_viewed_at' => $lead->report_viewed_at ?? now()]);
        }

        return response()->view('audits.result', [
            'lead' => $lead,
            'audit' => $audit,
            'state' => ! $lead->website_url ? 'nosite' : ($done ? 'done' : ($audit && in_array($audit->status, ['pending', 'running'], true) ? 'wait' : 'failed')),
            'test' => PublicTests::get($lead->test),
            'result' => $done ? PublicTests::results($audit->report, $lead->test) : null,
            'packages' => Packages::active(),
            'suffix' => Setting::netSuffix(),
            'brand' => Setting::brand(),
            'consent' => PublicAuditForm::consentText(),
        ])->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** Prośba o kontakt ze strony wyniku – ze zgodą, więc dalej można dzwonić i pisać. */
    public function contact(Request $request, string $token, PublicAuditForm $form)
    {
        $lead = Lead::where('public_token', $token)->firstOrFail();
        if (blank($request->input('company_site'))) {
            $data = $request->validate([
                'name' => 'nullable|string|max:120',
                'phone' => 'nullable|required_without:email|string|max:40',
                'email' => 'nullable|required_without:phone|email|max:190',
                'message' => 'nullable|string|max:500',
                'package' => ['nullable', Rule::in(array_column(Packages::active(), 'name'))],
                'consent' => 'accepted',
            ], ['consent.accepted' => 'Bez zgody nie możemy się odezwać.', 'phone.required_without' => 'Podaj telefon albo e-mail.', 'email.required_without' => 'Podaj telefon albo e-mail.']);
            $form->requestContact($lead, $data, $request->ip());
        }

        return redirect()->to($lead->publicUrl())->with('contact_sent', true);
    }

    private function viewData(?string $test): array
    {
        abort_unless(PublicAuditForm::enabled(), 404);
        $info = PublicTests::get($test);
        abort_if($test !== null && ! $info, 404);

        return ['brand' => Setting::brand(), 'consent' => PublicAuditForm::consentText(), 'sent' => false, 'test' => $info];
    }
}
