<?php

namespace App\Services\Leads;

use App\Models\Lead;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;
use Webklex\PHPIMAP\ClientManager;

/**
 * Czyta skrzynkę nadawcy (IMAP, tylko odczyt – wiadomości zostają nieprzeczytane) i dopasowuje pocztę do leadów:
 * odpowiedź → status „odpowiedź” i przypomnienie na dziś; prośba o brak kontaktu → lead odpuszczony na stałe;
 * zwrotka (adres nie istnieje) → notatka i przypomnienie o kontakcie telefonicznym.
 * Wiadomości, które nie dotyczą leadów, nie są nigdzie zapisywane.
 */
class LeadInbox
{
    public const DAYS_BACK = 4;

    private const OPT_OUT = '/(nie\s+(chc[eę]|chcemy|życz[eę]|życzymy|jestem\s+zainteresowan|jesteśmy\s+zainteresowan)|prosz[eę]\s+(o\s+)?(nie\s+pisa[cć]|nie\s+wysyła[cć]|usun|wypis|zaprzesta)'
        .'|wypisz|rezygnuj|nie\s+wysyła[cć]|unsubscribe|to\s+(jest\s+)?spam|zgłasz?am\s+(to\s+)?(jako\s+)?spam|niezamówion)/iu';

    private const BOUNCE_FROM = '/(mailer-daemon|postmaster|mail delivery)/i';

    private const BOUNCE_SUBJECT = '/(undeliver|delivery status|delivery failure|failure notice|returned mail|niedostarcz|nie można dostarczyć|nie udało się dostarczyć)/iu';

    /** Skrzynki, w których domena nadawcy nic nie mówi o firmie. */
    private const FREE_MAIL = '/^(gmail|googlemail|wp|o2|onet|op|poczta\.onet|interia|interia\.eu|poczta\.fm|outlook|hotmail|live|yahoo|icloud|tlen|gazeta|vp|proton|protonmail)\.[a-z.]+$/i';

    public static function configured(): bool
    {
        $c = (array) config('adpilot.leads.imap');

        return ($c['host'] ?? '') !== '' && ($c['username'] ?? '') !== '' && ($c['password'] ?? '') !== '';
    }

    /** @return array{replies: int, optouts: int, bounces: int, skipped?: string} */
    public function run(): array
    {
        if (! self::configured()) {
            return ['replies' => 0, 'optouts' => 0, 'bounces' => 0, 'skipped' => 'skrzynka nie jest ustawiona (LEADS_IMAP_… w pliku .env)'];
        }

        $messages = $this->fetch();
        $out = $this->process($messages);

        // ta sama skrzynka: wiadomości od obecnych klientów → zgłoszenia (gdy włączone)
        return $out + ['requests' => app(\App\Services\Work\RequestInbox::class)->process($messages)];
    }

    /**
     * Wiadomości z ostatnich dni ze skrzynki odbiorczej. Osobna metoda – w testach podmieniana.
     *
     * @return list<array{id: string, from: string, subject: string, text: string, date: ?string}>
     */
    public function fetch(): array
    {
        $c = (array) config('adpilot.leads.imap');
        $client = (new ClientManager(['options' => ['fetch' => \Webklex\PHPIMAP\IMAP::FT_PEEK]]))->make([
            'host' => $c['host'], 'port' => (int) $c['port'], 'encryption' => $c['encryption'] ?: false, 'validate_cert' => true,
            'username' => $c['username'], 'password' => $c['password'], 'protocol' => 'imap', 'timeout' => 30,
        ]);
        $client->connect();
        $out = [];
        try {
            $messages = $client->getFolder('INBOX')->query()->whereSince(now()->subDays(self::DAYS_BACK))->leaveUnread()->limit(200)->get();
            foreach ($messages as $m) {
                $text = $m->hasTextBody() ? $m->getTextBody() : html_entity_decode(strip_tags(preg_replace('#<(style|script)\b.*?</\1>#is', '', $m->getHTMLBody())));
                $out[] = [
                    'id' => trim((string) $m->getMessageId(), '<> ') ?: 'uid-'.$m->getUid(),
                    'from' => strtolower((string) ($m->getFrom()->first()->mail ?? '')),
                    'subject' => (string) $m->getSubject(),
                    'text' => mb_substr((string) $text, 0, 20000),
                    'date' => rescue(fn () => $m->getDate()->toDate()->toIso8601String(), null, false),
                ];
            }
        } finally {
            rescue(fn () => $client->disconnect(), null, false);
        }

        return $out;
    }

    /**
     * @param  iterable<array{id: string, from: string, subject: string, text: string, date?: ?string}>  $messages
     * @return array{replies: int, optouts: int, bounces: int}
     */
    public function process(iterable $messages): array
    {
        $out = ['replies' => 0, 'optouts' => 0, 'bounces' => 0];
        $own = strtolower((string) LeadMailer::from());
        foreach ($messages as $m) {
            $id = mb_substr((string) $m['id'], 0, 250);
            $from = strtolower(trim((string) $m['from']));
            if ($id === '' || $from === $own || DB::table('lead_inbox_messages')->where('message_id', $id)->exists()) {
                continue;
            }
            try {
                [$lead, $kind] = $this->match($from, (string) $m['subject'], (string) $m['text']);
            } catch (Throwable $e) {
                report($e);

                continue;
            }
            if (! $lead) {
                continue;
            }
            $date = rescue(fn () => CarbonImmutable::parse($m['date'] ?? null), now()->toImmutable(), false);
            DB::table('lead_inbox_messages')->insert(['message_id' => $id, 'lead_id' => $lead->id, 'kind' => $kind, 'received_at' => $date, 'created_at' => now(), 'updated_at' => now()]);
            $excerpt = mb_substr($this->ownText((string) $m['text']), 0, 600);
            match ($kind) {
                'bounce' => $lead->update(['followup_at' => now(), 'notes' => trim($lead->notes."\n".$date->format('d.m.Y').': wiadomość nie dotarła na '.$lead->email.' (zwrotka) – zostaje kontakt telefoniczny.')]),
                'optout' => $lead->update(['status' => 'lost', 'opted_out' => true, 'followup_at' => null, 'replied_at' => $date, 'reply_excerpt' => $excerpt,
                    'notes' => trim($lead->notes."\n".$date->format('d.m.Y').': firma prosi o brak kontaktu – nie pisać.')]),
                default => $lead->update(['status' => 'replied', 'replied_at' => $date, 'reply_excerpt' => $excerpt, 'followup_at' => now()]),
            };
            $out[['bounce' => 'bounces', 'optout' => 'optouts', 'reply' => 'replies'][$kind]]++;
        }

        return $out;
    }

    /** @return array{0: ?Lead, 1: string} */
    private function match(string $from, string $subject, string $text): array
    {
        $waiting = fn () => Lead::whereIn('status', ['contacted', 'replied'])->whereNotNull('contacted_at');

        if (preg_match(self::BOUNCE_FROM, $from) || preg_match(self::BOUNCE_SUBJECT, $subject)) {
            preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', $text, $found);
            $addresses = array_values(array_unique(array_map('strtolower', $found[0])));

            return [$addresses ? $waiting()->where('status', 'contacted')->whereIn('email', $addresses)->orderByDesc('contacted_at')->first() : null, 'bounce'];
        }

        $lead = $waiting()->where('email', $from)->orderByDesc('contacted_at')->first();
        $domain = (string) substr(strrchr($from, '@') ?: '', 1);
        if (! $lead && $domain !== '' && ! preg_match(self::FREE_MAIL, $domain)) {
            // odpowiedź z innego adresu tej samej firmy (np. właściciel zamiast biura)
            $lead = $waiting()->where(fn ($q) => $q->where('email', 'like', '%@'.$domain)->orWhere('website_url', 'like', '%://'.$domain.'%')->orWhere('website_url', 'like', '%://www.'.$domain.'%'))
                ->orderByDesc('contacted_at')->first();
        }

        return [$lead, $lead && preg_match(self::OPT_OUT, $this->ownText($text)) ? 'optout' : 'reply'];
    }

    /** Treść samej odpowiedzi – bez cytowanej wiadomości, na którą firma odpisuje. */
    private function ownText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $parts = preg_split('/^(>.*|-{2,}\s*(original message|wiadomość oryginalna).*|(w dniu|dnia|on)\s.{5,120}(pisze|napisał|napisała|wrote):?\s*|(od|from):\s.+)$/imu', $text, 2);

        return trim(preg_replace('/\n{3,}/', "\n\n", (string) ($parts[0] ?? $text)));
    }
}
