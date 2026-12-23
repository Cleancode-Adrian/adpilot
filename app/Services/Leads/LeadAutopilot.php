<?php

namespace App\Services\Leads;

use App\Jobs\RunWebAuditJob;
use App\Models\Lead;
use App\Models\LeadCampaign;
use App\Models\Setting;
use App\Models\WebAudit;
use App\Services\Care\Holidays;
use App\Services\Growth\Letters;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Automat pozyskiwania klientów. Jedno uruchomienie (co godzinę w dni robocze):
 * 1) gdy brakuje firm do kontaktu – dobiera nowe z Google dla kolejnej pary „branża + miasto”,
 * 2) zleca audyt stron firm, które go jeszcze nie mają,
 * 3) w trybie „listy” zostawia firmy do wydruku listów, w trybie „e-mail” wysyła kilka pierwszych wiadomości dziennie.
 *    Domyślnie listy: mail marketingowy bez wcześniejszej zgody jest w Polsce niedozwolony także wobec firm (PKE, art. 398).
 */
class LeadAutopilot
{
    public const AUDITS_PER_RUN = 10;

    public const RESEARCH_AFTER_DAYS = 30; // tę samą branżę i miasto Google zwraca podobnie – ponowne szukanie po miesiącu

    public function __construct(private PlacesSearch $places, private CeidgSearch $ceidg, private LeadMessage $message, private LeadMailer $mailer) {}

    public static function enabled(): bool
    {
        return (bool) Setting::get('leads_auto', false);
    }

    public static function byEmail(): bool
    {
        return Setting::get('leads_auto_channel', 'letter') === 'email';
    }

    /** @return array{skipped?: string, imported: int, audits: int, sent: int} */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $out = ['imported' => 0, 'audits' => 0, 'sent' => 0];
        if (! self::enabled()) {
            return $out + ['skipped' => 'automat wyłączony'];
        }
        if (! Holidays::isWorkday($now)) {
            return $out + ['skipped' => 'dzień wolny'];
        }
        $limit = LeadMailer::dailyLimit();
        $remaining = max(0, $limit - LeadMailer::sentToday());
        $minScore = (int) Setting::get('leads_auto_min_score', 30);

        // 1. Zapas firm: gotowe do wysyłki + czekające na audyt. Gdy mały – dobierz z Google.
        $stock = (self::byEmail() ? $this->ready($minScore) : Letters::ready()->where('score', '>=', $minScore))->count() + Lead::where('status', 'new')->whereNotNull('website_url')->whereNull('score')->count();
        $sources = array_keys(array_filter(['places' => PlacesSearch::configured(), 'ceidg' => CeidgSearch::configured()]));
        if ($stock < $limit * 2 && $sources) {
            $campaign = LeadCampaign::where('active', true)->whereIn('source', $sources)
                ->where(fn ($q) => $q->whereNull('last_run_at')->orWhere('last_run_at', '<', $now->subDays(self::RESEARCH_AFTER_DAYS)))
                ->orderByRaw('last_run_at is not null')->orderBy('last_run_at')->orderBy('id')->first();
            if ($campaign) {
                try {
                    $r = $campaign->source === 'ceidg'
                        ? $this->ceidg->import((string) $campaign->pkd, $campaign->city, $campaign->months, $campaign->industry)
                        : $this->places->import($campaign->industry, $campaign->city, 3);
                    $campaign->update(['last_run_at' => $now, 'found' => $r['found'], 'added' => $campaign->added + $r['added'], 'last_error' => null]);
                    $out['imported'] = $r['added'];
                } catch (Throwable $e) {
                    $campaign->update(['last_run_at' => $now, 'last_error' => mb_substr($e->getMessage(), 0, 250)]);
                }
            }
        }

        // 2. Audyt stron (bez AI) – po kilka na uruchomienie, żeby nie zapchać kolejki
        foreach (Lead::where('status', 'new')->whereNotNull('website_url')->whereNull('web_audit_id')->orderBy('id')->limit(self::AUDITS_PER_RUN)->get() as $lead) {
            $audit = WebAudit::create(['url' => $lead->website_url, 'name' => $lead->name, 'email' => $lead->email, 'token' => Str::random(40),
                'options' => ['ai' => false], 'followup_off' => true]);
            $lead->update(['web_audit_id' => $audit->id, 'score' => null]);
            RunWebAuditJob::dispatch($audit);
            $out['audits']++;
        }

        // 3. Listy: drukuje je człowiek (Leady → Listy), automat niczego nie wysyła
        if (! self::byEmail()) {
            return $out;
        }

        // 4. Wysyłka: limit dzienny rozłożony na kilka godzin
        $batch = min($remaining, max(1, (int) ceil($limit / 6)));
        $variant = (string) Setting::get('leads_auto_variant', 'ask');
        foreach ($this->ready($minScore)->limit($batch * 4)->get() as $lead) {
            if ($out['sent'] >= $batch) {
                break;
            }
            if (! LeadMailer::validAddress($lead->email)) {
                $lead->update(['email' => null]); // adres techniczny / śmieć z kodu strony – do ręcznego uzupełnienia

                continue;
            }
            try {
                if (! $lead->message_body) {
                    $draft = (LeadAiWriter::autoEnabled() ? app(LeadAiWriter::class)->write($lead->load('audit'), $variant) : null) ?? $this->message->draft($lead, $variant);
                    $lead->update(['message_subject' => $draft['subject'], 'message_body' => $draft['body'], 'attach_report' => $draft['attach_report']]);
                }
                $this->mailer->send($lead, true);
                $out['sent']++;
            } catch (Throwable $e) {
                // błędny adres albo odmowa serwera poczty – firma zostaje do ręcznego kontaktu, automat jej nie powtarza
                $lead->update(['email' => null, 'notes' => trim($lead->notes."\nAutomat: nie udało się wysłać na {$lead->email} – ".mb_substr($e->getMessage(), 0, 150))]);
            }
        }

        return $out;
    }

    /** Firmy gotowe do pierwszej wiadomości: nowe, z adresem e-mail i z oceną (po audycie albo bez strony). */
    private function ready(int $minScore)
    {
        $techs = self::techs();

        return Lead::where('status', 'new')->where('opted_out', false)->whereNull('consent_at')->whereNotNull('email')->whereNotNull('score')->where('score', '>=', $minScore)
            ->when($techs, fn ($q) => $q->whereIn('tech', $techs))
            ->orderByDesc('score')->orderBy('id');
    }

    /** Technologie, do których automat pisze (pusta lista = wszystkie). @return list<string> */
    public static function techs(): array
    {
        return array_values(array_intersect(array_keys(LeadTech::GROUPS), array_filter(explode(',', (string) Setting::get('leads_auto_tech', '')))));
    }
}
