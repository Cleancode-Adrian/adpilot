<?php

namespace App\Http\Controllers;

use App\Jobs\RunWebAuditJob;
use App\Models\Client;
use App\Models\Lead;
use App\Models\LeadCampaign;
use App\Models\Setting;
use App\Models\WebAudit;
use App\Services\Leads\CeidgSearch;
use App\Services\Leads\LeadAutopilot;
use App\Services\Leads\LeadInbox;
use App\Services\Leads\LeadListImporter;
use App\Services\Leads\LeadTech;
use App\Services\Leads\LeadMailer;
use App\Services\Leads\LeadMessage;
use App\Services\Leads\LeadScorer;
use App\Services\Leads\PlacesSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use RuntimeException;

/** Pozyskiwanie klientów: firmy z Google / dodane ręcznie → audyt strony → ocena → pierwsza wiadomość → kontakt. */
class LeadController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->input('status', 'new');
        $tech = array_key_exists((string) $request->input('tech'), LeadTech::GROUPS) ? (string) $request->input('tech') : null;
        $leads = Lead::with('audit:id,status,score,token,error')
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($tech, fn ($q) => $q->where('tech', $tech))
            ->orderByRaw('report_viewed_at is null')->orderByDesc('score')->orderByDesc('id')->limit(300)->get()
            ->map(fn (Lead $l) => [
                ...$l->only(['id', 'name', 'industry', 'city', 'address', 'phone', 'email', 'website_url', 'source', 'maps_url', 'rating', 'reviews', 'status',
                    'score', 'hooks', 'message_subject', 'message_body', 'notes', 'contacted_at', 'followup_at', 'report_viewed_at', 'report_views', 'client_id',
                    'tech', 'platform', 'replied_at', 'reply_excerpt', 'opted_out']),
                'audit' => $l->audit ? ['id' => $l->audit->id, 'status' => $l->audit->status, 'score' => $l->audit->score,
                    'url' => $l->audit->status === 'done' ? route('public.web-audit', $l->audit->token) : null] : null,
            ]);

        return Inertia::render('leads/index', [
            'leads' => $leads,
            'status' => $status,
            'tech' => $tech,
            'techs' => LeadTech::GROUPS,
            'techCounts' => Lead::when($status !== 'all', fn ($q) => $q->where('status', $status))->whereNotNull('tech')->selectRaw('tech, count(*) as n')->groupBy('tech')->pluck('n', 'tech'),
            'inboxReady' => LeadInbox::configured(),
            'counts' => Lead::selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'statuses' => Lead::STATUSES,
            'variants' => LeadMessage::VARIANTS,
            'placesReady' => PlacesSearch::configured(),
            'ceidgReady' => CeidgSearch::configured(),
            'sentToday' => LeadMailer::sentToday(),
            'dailyLimit' => LeadMailer::dailyLimit(),
            'auto' => [
                'enabled' => LeadAutopilot::enabled(),
                'variant' => (string) Setting::get('leads_auto_variant', 'ask'),
                'min_score' => (int) Setting::get('leads_auto_min_score', 30),
                'techs' => LeadAutopilot::techs(),
                'from' => LeadMailer::from(),
                'dedicated_mail' => LeadMailer::dedicated(),
                'sent_auto_today' => Lead::where('sent_auto', true)->where('contacted_at', '>=', now()->startOfDay())->count(),
                'ready' => Lead::where('status', 'new')->where('opted_out', false)->whereNotNull('email')->whereNotNull('score')->where('score', '>=', (int) Setting::get('leads_auto_min_score', 30))
                    ->when(LeadAutopilot::techs(), fn ($q, $t) => $q->whereIn('tech', $t))->count(),
                'no_email' => Lead::where('status', 'new')->whereNull('email')->whereNotNull('score')->count(),
            ],
            'campaigns' => LeadCampaign::orderBy('id')->get(['id', 'source', 'pkd', 'months', 'industry', 'city', 'active', 'last_run_at', 'found', 'added', 'last_error']),
            'followupsDue' => Lead::where('status', 'contacted')->where('followup_at', '<=', now())->count(),
        ]);
    }

    /** Wyszukaj firmy w Google po branży i mieście i dodaj nowe do leadów. */
    public function search(Request $request, PlacesSearch $places)
    {
        $data = $request->validate(['industry' => 'required|string|max:120', 'city' => 'required|string|max:120', 'pages' => 'nullable|integer|min:1|max:3']);
        try {
            $r = $places->import($data['industry'], $data['city'], (int) ($data['pages'] ?? 1), $request->user()->id);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['industry' => $e->getMessage()]);
        }

        return back()->with('success', "Google: znaleziono {$r['found']}, dodano {$r['added']} nowych".($r['skipped'] ? ", pominięto {$r['skipped']} (już w leadach albo klient)" : '').'.');
    }

    /** Wyszukaj firmy w CEIDG po kodzie PKD i mieście (opcjonalnie tylko nowo założone) i dodaj nowe do leadów. */
    public function ceidg(Request $request, CeidgSearch $ceidg)
    {
        $data = $request->validate([
            'pkd' => 'required|string|max:120', 'city' => 'required|string|max:120',
            'months' => 'nullable|integer|min:1|max:60', 'industry' => 'nullable|string|max:120',
        ]);
        try {
            $r = $ceidg->import($data['pkd'], $data['city'], $data['months'] ?? null, $data['industry'] ?? null, $request->user()->id);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['pkd' => $e->getMessage()]);
        }

        return back()->with('success', "CEIDG: pasujących firm {$r['total']}, sprawdzono {$r['found']}, dodano {$r['added']} nowych"
            .($r['skipped'] ? ", pominięto {$r['skipped']} (już w leadach albo klient)" : '')
            .($r['total'] > $r['found'] ? '. Zawęź wyszukiwanie (np. tylko nowe firmy), żeby dotrzeć do reszty' : '').'.');
    }

    public function store(Request $request, LeadScorer $scorer)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255', 'website_url' => 'nullable|string|max:500', 'email' => 'nullable|email|max:190',
            'phone' => 'nullable|string|max:60', 'industry' => 'nullable|string|max:120', 'city' => 'nullable|string|max:120',
        ]);
        if (! empty($data['website_url']) && ! ($data['website_url'] = Client::normalizeUrl($data['website_url']))) {
            throw ValidationException::withMessages(['website_url' => 'Nieprawidłowy adres – wpisz np. firma.pl']);
        }
        $scorer->refresh(Lead::create($data + ['source' => 'manual', 'created_by' => $request->user()->id]));

        return back()->with('success', 'Dodano lead.');
    }

    /** Import listy firm: wklejony tekst albo plik CSV/TXT (adres strony, e-mail, telefon, nazwa – w dowolnej kolejności). */
    public function import(Request $request, LeadListImporter $importer)
    {
        $data = $request->validate([
            'list' => 'nullable|string|max:200000', 'file' => 'nullable|file|max:1024|extensions:csv,txt',
            'industry' => 'nullable|string|max:120', 'city' => 'nullable|string|max:120',
        ]);
        $text = trim((string) ($data['list'] ?? ''))."\n".($request->file('file') ? (string) file_get_contents($request->file('file')->getRealPath()) : '');
        if (trim($text) === '') {
            throw ValidationException::withMessages(['list' => 'Wklej listę firm albo wybierz plik CSV / TXT.']);
        }
        $r = $importer->import($text, $data['industry'] ?? null, $data['city'] ?? null, $request->user()->id);
        if (! $r['added'] && ! $r['duplicates']) {
            throw ValidationException::withMessages(['list' => 'Nie znalazłem żadnej firmy – w każdej linii powinien być adres strony, e-mail albo telefon.']);
        }

        return back()->with('success', "Import: dodano {$r['added']}".($r['duplicates'] ? ", pominięto {$r['duplicates']} (już na liście albo klient)" : '')
            .($r['invalid'] ? ", {$r['invalid']} linii bez adresu strony, e-maila i telefonu" : '')
            .($r['truncated'] ? '. Wczytano pierwsze '.LeadListImporter::MAX_ROWS.' linii – resztę zaimportuj osobno' : '').'.');
    }

    public function update(Request $request, Lead $lead)
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(array_keys(Lead::STATUSES))],
            'email' => 'sometimes|nullable|email|max:190', 'phone' => 'sometimes|nullable|string|max:60',
            'notes' => 'sometimes|nullable|string|max:5000',
            'message_subject' => 'sometimes|nullable|string|max:255', 'message_body' => 'sometimes|nullable|string|max:10000',
            'followup' => ['sometimes', Rule::in(['later', 'off'])],
        ]);
        if (($data['status'] ?? null) === 'contacted' && ! $lead->contacted_at) {
            $data += ['contacted_at' => now(), 'followup_at' => now()->addDays((int) config('adpilot.leads.followup_days'))];
        }
        if (isset($data['followup'])) {
            $data['followup_at'] = $data['followup'] === 'later' ? now()->addDays(7) : null;
            unset($data['followup']);
        }
        $lead->update($data);

        return back();
    }

    /** Audyt strony leada – bez przeglądu AI (bez kosztu kredytów). */
    public function audit(Request $request, Lead $lead)
    {
        abort_unless((bool) $lead->website_url, 422, 'Lead nie ma strony.');
        $this->queueAudit($lead, $request->user()->id);

        return back()->with('success', 'Audyt uruchomiony – zwykle trwa 1–2 minuty.');
    }

    /** Audyt wszystkich nowych leadów ze stroną, które jeszcze go nie mają (po kolei, w kolejce). */
    public function auditAll(Request $request)
    {
        $leads = Lead::where('status', 'new')->whereNotNull('website_url')->whereNull('web_audit_id')->limit(40)->get();
        $leads->each(fn (Lead $l) => $this->queueAudit($l, $request->user()->id));

        return back()->with('success', $leads->count() ? "Uruchomiono audyt {$leads->count()} stron – idą po kolei." : 'Wszystkie nowe leady ze stroną mają już audyt.');
    }

    /** Nowy szkic wiadomości (nadpisuje obecny). */
    public function message(Request $request, Lead $lead, LeadMessage $message)
    {
        $data = $request->validate(['variant' => ['required', Rule::in(array_keys(LeadMessage::VARIANTS))]]);
        $draft = $message->draft($lead, $data['variant'], $request->user());
        $lead->update(['message_subject' => $draft['subject'], 'message_body' => $draft['body']]);

        return back();
    }

    /** Wysyłka pierwszej wiadomości – pojedynczo, po zatwierdzeniu treści, z dziennym limitem. */
    public function send(Request $request, Lead $lead, LeadMailer $mailer)
    {
        $limit = LeadMailer::dailyLimit();
        if (! $lead->email || ! $lead->message_body) {
            throw ValidationException::withMessages(['send' => 'Uzupełnij adres e-mail i treść wiadomości.']);
        }
        if ($lead->status !== 'new') {
            throw ValidationException::withMessages(['send' => 'Do tej firmy wiadomość już poszła.']);
        }
        if ($lead->opted_out) {
            throw ValidationException::withMessages(['send' => 'Firma poprosiła o brak kontaktu – nie wysyłam.']);
        }
        if (LeadMailer::sentToday() >= $limit) {
            throw ValidationException::withMessages(['send' => "Dzienny limit wysyłki ($limit) wykorzystany – reszta jutro."]);
        }
        try {
            $mailer->send($lead);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['send' => 'Nie udało się wysłać: '.mb_substr($e->getMessage(), 0, 200)]);
        }

        return back()->with('success', 'Wysłano do '.$lead->email.'. Przypomnę o kontakcie za '.config('adpilot.leads.followup_days').' dni.');
    }

    /** Szkic odpowiedzi dla firmy, która odpisała (nadpisuje treść w edytorze). */
    public function replyDraft(Request $request, Lead $lead, LeadMessage $message)
    {
        $draft = $message->reply($lead->load('audit'), $request->user());
        $lead->update(['message_subject' => $draft['subject'], 'message_body' => $draft['body']]);

        return back();
    }

    /** Wysyła odpowiedź firmie, która już odpisała. */
    public function reply(Lead $lead, LeadMailer $mailer)
    {
        if ($lead->status !== 'replied' || $lead->opted_out) {
            throw ValidationException::withMessages(['send' => 'Odpowiedź można wysłać tylko firmie, która odpisała i nie prosiła o brak kontaktu.']);
        }
        if (! $lead->email || ! $lead->message_body) {
            throw ValidationException::withMessages(['send' => 'Uzupełnij adres e-mail i treść odpowiedzi.']);
        }
        try {
            $mailer->sendReply($lead, (string) ($lead->message_subject ?: 'Re: Strona '.$lead->host()), (string) $lead->message_body);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['send' => 'Nie udało się wysłać: '.mb_substr($e->getMessage(), 0, 200)]);
        }

        return back()->with('success', 'Odpowiedź wysłana do '.$lead->email.'. Przypomnę o kontakcie za 3 dni.');
    }

    /** Ustawienia automatu: włącznik, dzienny limit, rodzaj wiadomości, minimalna ocena. */
    public function auto(Request $request)
    {
        $data = $request->validate([
            'enabled' => 'required|boolean', 'daily_limit' => 'required|integer|min:1|max:40',
            'variant' => ['required', Rule::in(array_keys(LeadMessage::VARIANTS))], 'min_score' => 'required|integer|min:0|max:100',
            'techs' => 'sometimes|array', 'techs.*' => [Rule::in(array_keys(LeadTech::GROUPS))],
        ]);
        Setting::put(['leads_auto' => $data['enabled'] ? '1' : '0', 'leads_daily_limit' => (string) $data['daily_limit'],
            'leads_auto_variant' => $data['variant'], 'leads_auto_min_score' => (string) $data['min_score'],
            'leads_auto_tech' => implode(',', $data['techs'] ?? LeadAutopilot::techs())]);

        return back()->with('success', $data['enabled'] ? 'Automat włączony – działa w dni robocze między 9:00 a 15:30.' : 'Automat wyłączony.');
    }

    public function storeCampaign(Request $request)
    {
        $data = $request->validate([
            'source' => ['nullable', Rule::in(['places', 'ceidg'])], 'industry' => 'required|string|max:120', 'city' => 'required|string|max:120',
            'pkd' => 'nullable|required_if:source,ceidg|string|max:120', 'months' => 'nullable|integer|min:1|max:60',
        ]);
        $ceidg = ($data['source'] ?? 'places') === 'ceidg';
        if ($ceidg && ! CeidgSearch::pkdCodes((string) $data['pkd'])) {
            throw ValidationException::withMessages(['pkd' => 'Podaj kod PKD, np. 43.32.Z (kilka kodów oddziel przecinkami).']);
        }
        LeadCampaign::firstOrCreate(['source' => $ceidg ? 'ceidg' : 'places', 'industry' => trim($data['industry']), 'city' => trim($data['city'])],
            $ceidg ? ['pkd' => implode(',', CeidgSearch::pkdCodes((string) $data['pkd'])), 'months' => $data['months'] ?? null] : []);

        return back();
    }

    public function destroyCampaign(LeadCampaign $campaign)
    {
        $campaign->delete();

        return back();
    }

    /** Lead został klientem: karta klienta z danymi firmy, audyt przypięty do klienta. */
    public function convert(Lead $lead)
    {
        $client = $lead->client_id ? Client::find($lead->client_id) : null;
        if (! $client && ! $lead->website_url) {
            // karta klienta wymaga adresu strony (monitoring, audyty)
            throw ValidationException::withMessages(['send' => 'Ta firma nie ma jeszcze strony – dodaj klienta w zakładce Klienci, gdy będzie znany adres.']);
        }
        $client ??= Client::create([
            'name' => $lead->name,
            'website_url' => $lead->website_url,
            'contact_email' => $lead->email,
            'contact_phone' => $lead->phone,
            'industry' => $lead->industry,
            'currency' => 'PLN',
            'has_general' => true,
            'notes' => trim(implode("\n", array_filter([
                $lead->platform || $lead->tech ? 'Technologia strony: '.($lead->platform ?: LeadTech::GROUPS[$lead->tech] ?? $lead->tech) : null,
                $lead->address ? 'Adres: '.$lead->address : null,
                $lead->notes,
            ]))) ?: null,
        ]);
        $lead->audit?->update(['client_id' => $client->id]);
        $lead->update(['status' => 'won', 'client_id' => $client->id, 'followup_at' => null]);

        return redirect()->route('clients.show', $client)->with('success', 'Utworzono klienta z leada. Dodaj plan opieki (Opieka → pakiet) albo przygotuj ofertę.');
    }

    public function destroy(Lead $lead)
    {
        $lead->audit?->delete();
        $lead->delete();

        return back()->with('success', 'Usunięto lead.');
    }

    private function queueAudit(Lead $lead, int $userId): void
    {
        $lead->audit?->delete();
        $audit = WebAudit::create(['url' => $lead->website_url, 'name' => $lead->name, 'email' => $lead->email, 'token' => Str::random(40), 'created_by' => $userId,
            'options' => ['ai' => false], 'followup_off' => true]); // przypomnienia o kontakcie prowadzi lead, nie audyt
        $lead->update(['web_audit_id' => $audit->id, 'score' => null]);
        RunWebAuditJob::dispatch($audit);
    }

}
