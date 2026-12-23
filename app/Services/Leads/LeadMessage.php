<?php

namespace App\Services\Leads;

use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;

/**
 * Szkic pierwszej wiadomości do leada – z konkretami z audytu, bez ogólników.
 * ask: krótkie pytanie, czy można przesłać raport (bez oferty); report: od razu z raportem PDF w załączniku.
 * attach_report mówi, czy LeadMailer ma dołączyć PDF do wysyłanej wiadomości.
 */
class LeadMessage
{
    public const VARIANTS = ['ask' => 'Pytanie o zgodę na raport', 'report' => 'Od razu z raportem PDF'];

    /** Odpowiedź firmie, która odpisała na pierwszą wiadomość: raport PDF w załączniku i propozycja krótkiej rozmowy. @return array{subject: string, body: string, attach_report: bool} */
    public function reply(Lead $lead, ?User $user = null): array
    {
        $sign = Setting::signature($user);
        $audit = $lead->audit && $lead->audit->status === 'done' ? $lead->audit : null;
        $body = "Dzień dobry,\n\ndziękuję za odpowiedź.\n\n".($audit
            ? 'W załączniku przesyłam raport ze strony '.$lead->host()." (PDF).\nNa górze są rzeczy najpilniejsze, niżej dokładny opis, co i jak poprawić.\n\n"
            : "Przygotuję krótką propozycję i prześlę ją w osobnej wiadomości.\n\n")
            ."Jeśli będzie to wygodne, chętnie omówię to w 15 minut przez telefon – proszę o numer i porę, która Państwu pasuje.\n\n{$sign}";
        $subject = trim((string) $lead->message_subject) ?: 'Strona '.$lead->host();

        return ['subject' => preg_match('/^re:/i', $subject) ? $subject : 'Re: '.$subject, 'body' => $body, 'attach_report' => (bool) $audit];
    }

    /** @return array{subject: string, body: string, attach_report: bool} */
    public function draft(Lead $lead, string $variant = 'ask', ?User $user = null): array
    {
        $host = $lead->host();
        $hooks = $lead->realHooks();
        $sign = Setting::signature($user);
        $stop = 'Jeśli nie chce Pan/Pani dostawać ode mnie wiadomości, proszę o krótką odpowiedź – więcej nie napiszę.';
        $audit = $lead->audit && $lead->audit->status === 'done' ? $lead->audit : null;

        if (! $host && $lead->source === 'ceidg') {
            // brak adresu w CEIDG nie dowodzi, że strony nie ma – wiadomość tego nie twierdzi
            $body = "Dzień dobry,\n\nszukałem firm z branży „{$lead->industry}”".($lead->city ? " ({$lead->city})" : '')." i nie znalazłem strony internetowej firmy {$lead->name}"
                ." – w CEIDG nie ma jej adresu. Jeśli strony jeszcze nie ma, klienci szukający w Google trafiają do konkurencji.\n\n"
                ."Czy mogę przesłać krótką propozycję, jak mogłaby wyglądać Państwa strona i ile to kosztuje? To niezobowiązujące.\n\n{$stop}\n\n{$sign}";

            return ['subject' => $lead->name.' – strona internetowa', 'body' => $body, 'attach_report' => false];
        }
        if (! $host) {
            $body = "Dzień dobry,\n\nszukałem firm z branży „{$lead->industry}”".($lead->city ? " ({$lead->city})" : '')." i zauważyłem, że {$lead->name} nie ma własnej strony internetowej"
                .($lead->source === 'places' ? ' – w wizytówce Google nie ma adresu strony' : '').". Klienci, którzy szukają w Google, trafiają wtedy do konkurencji.\n\n"
                ."Czy mogę przesłać krótką propozycję, jak mogłaby wyglądać Państwa strona i ile to kosztuje? To niezobowiązujące.\n\n{$stop}\n\n{$sign}";

            return ['subject' => $lead->name.' – strona internetowa', 'body' => $body, 'attach_report' => false];
        }

        $list = implode("\n", array_map(fn ($h) => '– '.$h, array_slice($hooks, 0, 3)));
        $pitch = ($p = LeadTech::pitch($lead->tech)) ? $p."\n\n" : '';
        $attach = $variant === 'report' && $audit;
        if ($attach) {
            $body = "Dzień dobry,\n\nprzygotowałem bezpłatny przegląd strony {$host}. ".(count($hooks) > 1 ? 'Najważniejsze rzeczy do poprawy:' : 'Najważniejsza rzecz do poprawy:')."\n{$list}\n\n"
                ."Pełny raport z opisem, co i jak poprawić, przesyłam w załączniku (PDF).\n\n"
                .$pitch."Jeśli będą Państwo chcieli, chętnie omówię go w 15 minut przez telefon.\n\n{$stop}\n\n{$sign}";
        } else {
            $body = "Dzień dobry,\n\nprzeglądałem stronę {$host}".($hooks ? (count($hooks) > 1 ? ' i zauważyłem kilka rzeczy, które warto poprawić, m.in.:' : ' i zauważyłem rzecz, którą warto poprawić:')."\n".$list."\n\n" : ".\n\n")
                .$pitch."Przygotowałem bezpłatny raport z opisem, co i jak poprawić. Czy mogę go Państwu przesłać?\n\n{$stop}\n\n{$sign}";
        }

        return ['subject' => 'Strona '.$host.(count($hooks) > 1 ? ' – kilka rzeczy do poprawy' : ' – rzecz do poprawy'), 'body' => $body, 'attach_report' => $attach];
    }
}
