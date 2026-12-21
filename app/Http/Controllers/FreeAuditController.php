<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Setting;
use App\Services\Leads\LeadMailer;
use App\Services\Leads\PublicAuditForm;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Publiczny formularz „darmowy audyt strony” (bez logowania). Działa dopiero po włączeniu w Administracja → Ustawienia → Automatyzacje.
 * Wymaga zaznaczonej zgody na kontakt – jej treść, data i adres IP zapisują się przy leadzie.
 */
class FreeAuditController extends Controller
{
    public function show()
    {
        abort_unless(PublicAuditForm::enabled(), 404);

        return view('audits.free', $this->viewData());
    }

    public function submit(Request $request, PublicAuditForm $form)
    {
        abort_unless(PublicAuditForm::enabled(), 404);
        // pułapka na boty – pole niewidoczne dla ludzi
        if (filled($request->input('company_site'))) {
            return view('audits.free', ['sent' => true] + $this->viewData());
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
        $form->submit($data, $request->ip());

        return view('audits.free', ['sent' => true, 'email' => $data['email']] + $this->viewData());
    }

    private function viewData(): array
    {
        return ['brand' => Setting::brand(), 'consent' => PublicAuditForm::consentText(), 'sent' => false];
    }
}
