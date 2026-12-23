<?php

namespace App\Services\Sales;

use App\Models\Lead;
use App\Models\Quote;
use App\Models\WebAudit;
use Illuminate\Support\Collection;

/**
 * Przypomnienia o kontakcie z potencjalnym klientem:
 * oferta wysłana bez decyzji i audyt strony bez zamiany w klienta – po X dniach „zadzwoń / napisz”.
 * Po kontakcie przypomnienie wraca za 7 dni, aż do decyzji albo wyłączenia.
 */
class Followups
{
    public const FIRST_AFTER_DAYS = 5;

    public const NEXT_AFTER_DAYS = 7;

    /** @return Collection<int, array> */
    public function due(): Collection
    {
        $now = now();
        $quotes = Quote::where('status', 'sent')->where('followup_off', false)->whereNotNull('sent_at')->with('client:id,name,contact_name,contact_email,contact_phone')->get()
            ->filter(fn (Quote $q) => ($q->followup_at ?? $q->sent_at->copy()->addDays(self::FIRST_AFTER_DAYS))->lte($now))
            ->map(fn (Quote $q) => [
                'type' => 'quote',
                'id' => $q->id,
                'title' => "Oferta {$q->number}: {$q->title}",
                'who' => $q->client?->name,
                'contact' => array_filter(['name' => $q->client?->contact_name, 'email' => $q->client?->contact_email, 'phone' => $q->client?->contact_phone]),
                'since' => $q->sent_at,
                'hint' => $q->viewed_at ? 'Klient otworzył ofertę '.$q->viewed_at->format('d.m H:i').' – zapytaj, czy ma pytania.' : 'Klient jeszcze nie otworzył oferty – sprawdź, czy dotarła.',
                'url' => "/quotes/{$q->id}",
            ]);

        $audits = WebAudit::where('status', 'done')->whereNull('client_id')->where('followup_off', false)->whereNotNull('finished_at')
            ->where('finished_at', '>=', $now->copy()->subDays(60))->get()
            ->filter(fn (WebAudit $a) => ($a->followup_at ?? $a->finished_at->copy()->addDays(self::FIRST_AFTER_DAYS))->lte($now))
            ->map(fn (WebAudit $a) => [
                'type' => 'audit',
                'id' => $a->id,
                'title' => 'Audyt strony: '.preg_replace('#^https?://#', '', (string) $a->url),
                'who' => $a->name,
                'contact' => array_filter(['email' => $a->email]),
                'since' => $a->finished_at,
                'hint' => 'Wynik audytu: '.($a->score ?? '–').'/100 – zaproponuj rozmowę o poprawkach.',
                'url' => "/audits/{$a->id}",
            ]);

        // Leady: firma odpowiedziała (odpisz), otworzyła raport albo minął czas od pierwszej wiadomości
        $leads = Lead::whereIn('status', ['contacted', 'replied'])->whereNull('client_id')->whereNotNull('followup_at')->where('followup_at', '<=', $now)->get()
            ->map(fn (Lead $l) => [
                'type' => 'lead',
                'id' => $l->id,
                'title' => $l->status === 'replied' ? 'Lead odpowiedział' : 'Lead: ponowny kontakt',
                'who' => $l->name,
                'contact' => array_filter(['email' => $l->email, 'phone' => $l->phone]),
                'since' => $l->replied_at ?? $l->contacted_at ?? $l->updated_at,
                'hint' => match (true) {
                    $l->wants_contact_at && $l->status === 'replied' => 'Prosi o kontakt'.($l->package ? ' – pakiet „'.$l->package.'”' : '').'. Zadzwoń albo odpisz.',
                    $l->contact_channel === 'letter' && ! $l->replied_at => $l->report_viewed_at ? 'Zeskanował(a) kod z listu i obejrzał(a) wynik, ale nie zostawił(a) kontaktu. Możesz wysłać drugi list albo zajrzeć osobiście.' : 'Brak reakcji na list – wyślij drugi albo odpuść.',
                    $l->consent_at && ! $l->replied_at && ! $l->contacted_at => 'Poprosił(a) o audyt w formularzu, ale raportu nie udało się wysłać – skontaktuj się ręcznie.',
                    $l->consent_at && ! $l->replied_at => 'Sam(a) poprosił(a) o audyt w formularzu'.($l->report_viewed_at ? ' i otworzył(a) raport' : '').' – zadzwoń.',
                    $l->status === 'replied' => 'Odpowiedź: „'.mb_strimwidth(preg_replace('/\s+/', ' ', (string) $l->reply_excerpt), 0, 140, '…').'”',
                    (bool) $l->report_viewed_at => 'Firma otworzyła raport'.($l->report_views > 1 ? " {$l->report_views} razy" : '').' – zadzwoń.',
                    ! $l->email => 'Brak działającego adresu e-mail – zadzwoń.',
                    default => 'Brak odpowiedzi na pierwszą wiadomość – zadzwoń albo odpuść.',
                },
                'url' => '/leads?status='.$l->status,
            ]);

        return $quotes->concat($audits)->concat($leads)->sortBy('since')->values();
    }

    /** contacted – przypomnij znowu za 7 dni; off – nie przypominaj. */
    public function handle(Quote|WebAudit|Lead $item, string $action): void
    {
        if ($item instanceof Lead) {
            $item->update(['followup_at' => $action === 'off' ? null : now()->addDays(self::NEXT_AFTER_DAYS)]);

            return;
        }
        $item->update($action === 'off'
            ? ['followup_off' => true]
            : ['followup_at' => now()->addDays(self::NEXT_AFTER_DAYS)]);
    }
}
