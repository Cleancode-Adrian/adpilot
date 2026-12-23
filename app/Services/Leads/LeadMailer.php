<?php

namespace App\Services\Leads;

use App\Models\Lead;
use App\Models\Setting;
use App\Services\WebAudit\AuditPresenter;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/**
 * Wysyłka pierwszej wiadomości do firmy – z osobnej skrzynki sprzedażowej (LEADS_MAIL_* w .env),
 * a gdy jej nie ma, z poczty panelu. Pilnuje dziennego limitu wspólnego dla wysyłki ręcznej i automatu.
 */
class LeadMailer
{
    /** Adresy, które nie są skrzynką firmy (śmieci z kodu strony, adresy techniczne). */
    private const JUNK = '/(\.(png|jpe?g|gif|webp|svg)$|sentry|wixpress|example\.|noreply|no-reply|donotreply|@2x|u003e)/i';

    public static function dedicated(): bool
    {
        return (string) config('mail.mailers.leads.host') !== '' && (string) config('mail.mailers.leads.username') !== '';
    }

    public static function from(): ?string
    {
        return config('adpilot.leads.from_address') ?: (self::dedicated() ? config('mail.mailers.leads.username') : config('mail.from.address'));
    }

    public static function dailyLimit(): int
    {
        return max(0, (int) Setting::get('leads_daily_limit', config('adpilot.leads.daily_limit')));
    }

    public static function sentToday(): int
    {
        // raporty wysłane na prośbę z formularza nie zużywają limitu pierwszych wiadomości
        return Lead::where('contacted_at', '>=', now()->startOfDay())->whereNull('consent_at')
            ->where(fn ($q) => $q->whereNull('contact_channel')->orWhere('contact_channel', '!=', 'letter'))->count();
    }

    public static function validAddress(?string $email): bool
    {
        return (bool) filter_var((string) $email, FILTER_VALIDATE_EMAIL) && ! preg_match(self::JUNK, (string) $email);
    }

    /** Odpowiedź w rozmowie, która już trwa – nie liczy się do dziennego limitu pierwszych wiadomości. */
    public function sendReply(Lead $lead, string $subject, string $body): void
    {
        $this->deliver($lead, $subject, $body, $lead->attach_report);
        $lead->update(['followup_at' => now()->addDays(3), 'notes' => trim($lead->notes."\n".now()->format('d.m.Y').': wysłano odpowiedź'.($lead->attach_report ? ' z raportem' : '').'.')]);
    }

    public function send(Lead $lead, bool $auto = false): void
    {
        $this->deliver($lead, $lead->message_subject ?: 'Strona '.$lead->host(), (string) $lead->message_body, $lead->attach_report);
        $lead->update(['status' => 'contacted', 'contacted_at' => now(), 'contact_channel' => 'email', 'sent_auto' => $auto,
            'followup_at' => now()->addDays((int) config('adpilot.leads.followup_days'))]);
    }

    /** Sama wysyłka, opcjonalnie z raportem PDF. Bez gotowego raportu nic nie wychodzi – treść mówi o załączniku. */
    public function deliver(Lead $lead, string $subject, string $body, bool $attachReport): void
    {
        $pdf = null;
        if ($attachReport) {
            $audit = $lead->audit()->first();
            if (! $audit || $audit->status !== 'done') {
                throw new RuntimeException('raport PDF nie jest gotowy – poczekaj na koniec audytu albo odznacz załącznik.');
            }
            $presenter = app(AuditPresenter::class);
            $pdf = [$presenter->pdf($audit)->output(), AuditPresenter::fileName($audit)];
        }
        $from = self::from();
        $name = config('adpilot.leads.from_name') ?: Setting::brand()['name'];
        Mail::mailer(self::dedicated() ? 'leads' : config('mail.default'))->raw($body, function ($m) use ($lead, $from, $name, $subject, $pdf) {
            $m->to($lead->email)->from($from, $name)->replyTo($from, $name)->subject($subject);
            if ($pdf) {
                $m->attachData($pdf[0], $pdf[1], ['mime' => 'application/pdf']);
            }
        });
    }
}
