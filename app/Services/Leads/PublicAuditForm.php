<?php

namespace App\Services\Leads;

use App\Jobs\RunWebAuditJob;
use App\Mail\ClientAlertMail;
use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;
use App\Models\WebAudit;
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

    /**
     * Zapisuje zgłoszenie: lead (nowy albo istniejący dla tej domeny) + audyt strony w kolejce.
     *
     * @param  array{url: string, email: string, name?: ?string, phone?: ?string}  $data
     */
    public function submit(array $data, ?string $ip): Lead
    {
        $host = PlacesSearch::host($data['url']);
        $lead = Lead::where('website_url', 'like', '%://'.$host.'%')->orWhere('website_url', 'like', '%://www.'.$host.'%')->first();
        $consent = ['consent_at' => now(), 'consent_ip' => $ip, 'consent_text' => self::consentText(), 'opted_out' => false,
            'email' => $data['email'], 'contact_name' => $data['name'] ?? null, 'report_sent_at' => null];
        if ($lead) {
            $lead->update($consent + ['phone' => ($data['phone'] ?? null) ?: $lead->phone]);
        } else {
            $lead = Lead::create($consent + ['name' => ($data['name'] ?? null) ?: $host, 'website_url' => $data['url'], 'phone' => $data['phone'] ?? null,
                'source' => self::SOURCE, 'status' => 'new']);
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
        $brand = Setting::brand();
        $sent = false;
        if ($audit->status === 'done') {
            $hooks = array_slice(array_values(array_filter((array) $lead->hooks, fn ($h) => ! str_contains((string) $h, 'nie udało się sprawdzić'))), 0, 3);
            $body = "Dzień dobry,\n\nraport z audytu strony {$lead->host()} jest gotowy:\n".route('public.web-audit', $audit->token)."\n\n"
                .($hooks ? "Najważniejsze rzeczy do poprawy:\n".implode("\n", array_map(fn ($h) => '– '.$h, $hooks))."\n\n" : '')
                ."Na górze raportu są sprawy najpilniejsze, niżej dokładny opis, co i jak poprawić. Jeśli będzie to wygodne, chętnie omówię go w 15 minut przez telefon.\n\n"
                ."Pozdrawiam\n".trim($brand['name'].($brand['phone'] ? ' · tel. '.$brand['phone'] : '').($brand['website'] ? "\n".$brand['website'] : ''))
                ."\n\nWiadomość wysłana na prośbę złożoną w formularzu audytu. Aby wycofać zgodę na kontakt, wystarczy odpowiedzieć na tę wiadomość.";
            try {
                $from = LeadMailer::from();
                $name = config('adpilot.leads.from_name') ?: $brand['name'];
                Mail::mailer(LeadMailer::dedicated() ? 'leads' : config('mail.default'))
                    ->raw($body, fn ($m) => $m->to($lead->email)->from($from, $name)->replyTo($from, $name)->subject('Audyt strony '.$lead->host().' – raport'));
                $sent = true;
            } catch (Throwable $e) {
                Log::warning('Public audit mail failed: '.$e->getMessage());
            }
        }
        // raportu nie udało się wysłać → przypomnienie na Dziś od razu (kontakt ręczny), inaczej za 2 dni
        $lead->update(['report_sent_at' => now(), 'status' => 'contacted', 'contacted_at' => $sent ? now() : null,
            'followup_at' => $sent ? now()->addDays(2) : now(), 'message_subject' => 'Audyt strony '.$lead->host().' – raport']);

        try {
            $lines = array_values(array_filter([
                '**'.$lead->host().'**'.($lead->contact_name ? ' – '.$lead->contact_name : ''),
                'Kontakt: '.$lead->email.($lead->phone ? ' · '.$lead->phone : ''),
                $audit->status === 'done' ? 'Wynik audytu: '.$audit->score.'/100' : 'Audytu nie udało się wykonać: '.mb_strimwidth((string) $audit->error, 0, 160, '…'),
                $sent ? 'Raport został wysłany na podany adres.' : 'Raport NIE został wysłany – napisz do tej osoby ręcznie.',
                'Zgoda na kontakt: '.$lead->consent_at->format('d.m.Y H:i'),
            ]));
            foreach (User::where('is_admin', true)->pluck('email') as $email) {
                Mail::to($email)->send(new ClientAlertMail('🎯 Nowy lead z formularza audytu: '.$lead->host(), $lines, route('leads.index', ['status' => $sent ? 'contacted' : 'new']),
                    'Ta osoba sama poprosiła o audyt – warto zadzwonić w ciągu 1–2 dni.'));
            }
        } catch (Throwable $e) {
            Log::warning('Public audit alert failed: '.$e->getMessage());
        }
    }
}
