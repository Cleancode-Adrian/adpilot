<?php

namespace App\Services\Leads;

use App\Jobs\RunWebAuditJob;
use App\Mail\ClientAlertMail;
use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;
use App\Models\WebAudit;
use App\Services\Growth\PublicTests;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Formularz „darmowy audyt strony” na publicznym adresie: firma sama podaje stronę i e-mail, zaznacza zgodę na kontakt,
 * dostaje raport mailem, a w panelu pojawia się lead ze zgodą. Automat wysyłki „na zimno” takich leadów nie rusza.
 */
class PublicAuditForm
{
    public const SOURCE = 'form';

    public static function enabled(): bool
    {
        return (bool) Setting::get('public_audit', false);
    }

    public static function dailyLimit(): int
    {
        return max(1, (int) Setting::get('public_audit_daily', 30));
    }

    public static function limitReached(): bool
    {
        return Lead::where('source', self::SOURCE)->where('consent_at', '>=', now()->startOfDay())->count() >= self::dailyLimit();
    }

    /** Treść zgody pokazywana przy polu wyboru – zapisywana przy leadzie dokładnie w tym brzmieniu. */
    public static function consentText(): string
    {
        return 'Zgadzam się na kontakt e-mail i telefoniczny ze strony '.Setting::brand()['name'].' w sprawie wyników audytu i oferty dotyczącej mojej strony.';
    }

    /** Prośba o kontakt ze strony wyniku (po teście albo z listu z kodem QR): zgoda, dane, wybrany pakiet i powiadomienie. */
    public function requestContact(Lead $lead, array $data, ?string $ip): void
    {
        $what = 'Prosi o kontakt'.(! empty($data['package']) ? ' – pakiet „'.$data['package'].'”' : '').(! empty($data['message']) ? ': '.$data['message'] : '');
        $lead->update(array_filter(['email' => $data['email'] ?? null, 'phone' => $data['phone'] ?? null, 'contact_name' => $data['name'] ?? null, 'package' => $data['package'] ?? null]) + [
            'consent_at' => now(), 'consent_ip' => $ip, 'consent_text' => self::consentText(), 'opted_out' => false,
            'wants_contact_at' => now(), 'replied_at' => now(), 'reply_excerpt' => mb_substr($what, 0, 1000), 'followup_at' => now(),
            'status' => $lead->status === 'won' ? 'won' : 'replied',
            // firma spoza formularza (list z kodem) prosi o rozmowę, nie o raport mailem – kolejny audyt niczego jej sam nie wyśle
            'report_sent_at' => $lead->report_sent_at ?? ($lead->source === self::SOURCE ? null : now()),
        ]);
        $this->alert('📞 Prośba o kontakt: '.$lead->name, [
            '**'.$lead->name.'**'.($lead->contact_name ? ' – '.$lead->contact_name : ''),
            'Kontakt: '.implode(' · ', array_filter([$lead->email, $lead->phone])),
            $what,
        ], 'replied', 'Ta osoba sama poprosiła o kontakt – odezwij się jak najszybciej.');
    }

    /** @param list<string> $lines */
    private function alert(string $title, array $lines, string $status, string $action): void
    {
        try {
            foreach (User::where('is_admin', true)->pluck('email') as $email) {
                Mail::to($email)->send(new ClientAlertMail($title, $lines, route('leads.index', ['status' => $status]), $action));
            }
        } catch (Throwable $e) {
            Log::warning('Public audit alert failed: '.$e->getMessage());
        }
    }

    /**
     * Zapisuje zgłoszenie: lead (nowy albo istniejący dla tej domeny) + audyt strony w kolejce.
     *
     * @param  array{url: string, email: string, name?: ?string, phone?: ?string, test?: ?string, campaign?: ?string, referred_by?: ?int}  $data
     */
    public function submit(array $data, ?string $ip): Lead
    {
        $host = PlacesSearch::host($data['url']);
        $lead = Lead::where('website_url', 'like', '%://'.$host.'%')->orWhere('website_url', 'like', '%://www.'.$host.'%')->first();
        $consent = ['consent_at' => now(), 'consent_ip' => $ip, 'consent_text' => self::consentText(), 'opted_out' => false,
            'email' => $data['email'], 'contact_name' => $data['name'] ?? null, 'report_sent_at' => null, 'test' => $data['test'] ?? null] + array_filter(['campaign' => $data['campaign'] ?? null]);
        if ($lead) {
            $lead->update($consent + ['phone' => ($data['phone'] ?? null) ?: $lead->phone]);
        } else {
            $lead = Lead::create($consent + ['name' => ($data['name'] ?? null) ?: $host, 'website_url' => $data['url'], 'phone' => $data['phone'] ?? null,
                'source' => self::SOURCE, 'status' => 'new', 'referred_by' => $data['referred_by'] ?? null]);
        }

        // świeży audyt (do 7 dni) wysyłamy od razu; w innym wypadku nowy – bez przeglądu AI
        $audit = $lead->audit;
        if ($audit && $audit->status === 'done' && $audit->finished_at?->gt(now()->subDays(7))) {
            $this->deliver($lead);

            return $lead;
        }
        $audit?->delete();
        $audit = WebAudit::create(['url' => $lead->website_url, 'name' => $lead->name, 'email' => $lead->email, 'token' => Str::random(40),
            'options' => ['ai' => false], 'followup_off' => true]);
        $lead->update(['web_audit_id' => $audit->id, 'score' => null]);
        RunWebAuditJob::dispatch($audit);

        return $lead;
    }

    /** Po zakończeniu audytu: raport do osoby, która o niego poprosiła, i powiadomienie w panelu. */
    public function deliver(Lead $lead): void
    {
        if (! $lead->consent_at || $lead->report_sent_at) {
            return;
        }
        $lead->load('audit');
        $audit = $lead->audit;
        if (! $audit || ! in_array($audit->status, ['done', 'failed'], true)) {
            return;
        }
        $sent = false;
        if ($audit->status === 'done') {
            // po teście tematycznym najpierw uwagi z jego tematu
            $topic = $lead->test ? array_column(PublicTests::results($audit->report, $lead->test)['findings'], 'title') : [];
            $hooks = array_slice($topic ?: $lead->realHooks(), 0, 3);
            $body = "Dzień dobry,\n\nraport z audytu strony {$lead->host()} jest gotowy – przesyłam go w załączniku (PDF).\n\n"
                .($hooks ? "Najważniejsze rzeczy do poprawy:\n".implode("\n", array_map(fn ($h) => '– '.$h, $hooks))."\n\n" : '')
                ."Na górze raportu są sprawy najpilniejsze, niżej dokładny opis, co i jak poprawić. Jeśli będzie to wygodne, chętnie omówię go w 15 minut przez telefon.\n\n"
                .Setting::signature()
                ."\n\nWiadomość wysłana na prośbę złożoną w formularzu audytu. Aby wycofać zgodę na kontakt, wystarczy odpowiedzieć na tę wiadomość.";
            try {
                app(LeadMailer::class)->deliver($lead, 'Audyt strony '.$lead->host().' – raport', $body, true);
                $sent = true;
            } catch (Throwable $e) {
                Log::warning('Public audit mail failed: '.$e->getMessage());
            }
        }
        // raportu nie udało się wysłać → przypomnienie na Dziś od razu (kontakt ręczny), inaczej za 2 dni
        $lead->update(['report_sent_at' => now()]);
        if (! in_array($lead->status, ['won', 'replied'], true)) { // klient albo ktoś, kto w międzyczasie poprosił o kontakt – bez cofania etapu
            $lead->update(['status' => 'contacted', 'contacted_at' => $sent ? now() : null, 'contact_channel' => 'email',
                'followup_at' => $sent ? now()->addDays(2) : now(), 'message_subject' => 'Audyt strony '.$lead->host().' – raport']);
        }

        $this->alert('🎯 Nowy lead z formularza audytu: '.$lead->host(), array_values(array_filter([
            '**'.$lead->host().'**'.($lead->contact_name ? ' – '.$lead->contact_name : ''),
            $lead->test ? 'Test: '.(PublicTests::get($lead->test)['short'] ?? $lead->test) : null,
            $lead->referrer ? 'Z polecenia: '.$lead->referrer->name : null,
            'Kontakt: '.$lead->email.($lead->phone ? ' · '.$lead->phone : ''),
            $audit->status === 'done' ? 'Wynik audytu: '.$audit->score.'/100' : 'Audytu nie udało się wykonać: '.mb_strimwidth((string) $audit->error, 0, 160, '…'),
            $sent ? 'Raport został wysłany na podany adres.' : 'Raport NIE został wysłany – napisz do tej osoby ręcznie.',
            'Zgoda na kontakt: '.$lead->consent_at->format('d.m.Y H:i'),
        ])),
            $sent ? 'contacted' : 'new', 'Ta osoba sama poprosiła o audyt – warto zadzwonić w ciągu 1–2 dni.');
    }
}
