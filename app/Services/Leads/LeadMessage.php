<?php

namespace App\Services\Leads;

use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;

/**
 * Szkic pierwszej wiadomości do leada – z konkretami z audytu, bez ogólników.
 * ask: krótkie pytanie, czy można przesłać raport (bez oferty); report: od razu z linkiem do raportu.
 */
class LeadMessage
{
    public const VARIANTS = ['ask' => 'Pytanie o zgodę na raport', 'report' => 'Od razu z linkiem do raportu'];

    /** Odpowiedź firmie, która odpisała na pierwszą wiadomość: link do raportu i propozycja krótkiej rozmowy. @return array{subject: string, body: string} */
    public function reply(Lead $lead, ?User $user = null): array
    {
        $brand = Setting::brand();
        $sign = "Pozdrawiam\n".trim(($user?->name ?? '')."\n".$brand['name'].($brand['phone'] ? ' · tel. '.$brand['phone'] : '').($brand['website'] ? "\n".$brand['website'] : ''));
        $audit = $lead->audit && $lead->audit->status === 'done' ? $lead->audit : null;
        $body = "Dzień dobry,\n\ndziękuję za odpowiedź.\n\n".($audit
            ? 'Raport ze strony '.$lead->host().' jest tutaj: '.route('public.web-audit', $audit->token)."\nNa górze są rzeczy najpilniejsze, niżej dokładny opis, co i jak poprawić.\n\n"
            : "Przygotuję krótką propozycję i prześlę ją w osobnej wiadomości.\n\n")
            ."Jeśli będzie to wygodne, chętnie omówię to w 15 minut przez telefon – proszę o numer i porę, która Państwu pasuje.\n\n{$sign}";
        $subject = trim((string) $lead->message_subject) ?: 'Strona '.$lead->host();

        return ['subject' => preg_match('/^re:/i', $subject) ? $subject : 'Re: '.$subject, 'body' => $body];
    }

    /** @return array{subject: string, body: string} */
    public function draft(Lead $lead, string $variant = 'ask', ?User $user = null): array
    {
        $brand = Setting::brand();
        $host = $lead->host();
        $hooks = array_values(array_filter((array) $lead->hooks, fn ($h) => ! str_contains($h, 'nie udało się sprawdzić')));
        $sign = "Pozdrawiam\n".trim(($user?->name ?? '')."\n".$brand['name'].($brand['phone'] ? ' · tel. '.$brand['phone'] : '').($brand['website'] ? "\n".$brand['website'] : ''));
        $stop = 'Jeśli nie chce Pan/Pani dostawać ode mnie wiadomości, proszę o krótką odpowiedź – więcej nie napiszę.';
        $audit = $lead->audit && $lead->audit->status === 'done' ? $lead->audit : null;

        if (! $host && $lead->source === 'ceidg') {
            // brak adresu w CEIDG nie dowodzi, że strony nie ma – wiadomość tego nie twierdzi
            $body = "Dzień dobry,\n\nszukałem firm z branży „{$lead->industry}”".($lead->city ? " ({$lead->city})" : '')." i nie znalazłem strony internetowej firmy {$lead->name}"
                ." – w CEIDG nie ma jej adresu. Jeśli strony jeszcze nie ma, klienci szukający w Google trafiają do konkurencji.\n\n"
                ."Czy mogę przesłać krótką propozycję, jak mogłaby wyglądać Państwa strona i ile to kosztuje? To niezobowiązujące.\n\n{$stop}\n\n{$sign}";

            return ['subject' => $lead->name.' – strona internetowa', 'body' => $body];
        }
        if (! $host) {
            $body = "Dzień dobry,\n\nszukałem firm z branży „{$lead->industry}”".($lead->city ? " ({$lead->city})" : '')." i zauważyłem, że {$lead->name} nie ma własnej strony internetowej"
                .($lead->source === 'places' ? ' – w wizytówce Google nie ma adresu strony' : '').". Klienci, którzy szukają w Google, trafiają wtedy do konkurencji.\n\n"
                ."Czy mogę przesłać krótką propozycję, jak mogłaby wyglądać Państwa strona i ile to kosztuje? To niezobowiązujące.\n\n{$stop}\n\n{$sign}";

            return ['subject' => $lead->name.' – strona internetowa', 'body' => $body];
        }

        $list = implode("\n", array_map(fn ($h) => '– '.$h, array_slice($hooks, 0, 3)));
        $pitch = ($p = LeadTech::pitch($lead->tech)) ? $p."\n\n" : '';
        if ($variant === 'report' && $audit) {
            $body = "Dzień dobry,\n\nprzygotowałem bezpłatny przegląd strony {$host}. Najważniejsze rzeczy do poprawy:\n{$list}\n\n"
                .'Pełny raport z opisem, co i jak poprawić: '.route('public.web-audit', $audit->token)."\n\n"
                .$pitch."Jeśli będą Państwo chcieli, chętnie omówię go w 15 minut przez telefon.\n\n{$stop}\n\n{$sign}";
        } else {
            $body = "Dzień dobry,\n\nprzeglądałem stronę {$host}".($hooks ? " i zauważyłem kilka rzeczy, które warto poprawić, m.in.:\n".$list."\n\n" : ".\n\n")
                .$pitch."Przygotowałem bezpłatny raport z opisem, co i jak poprawić. Czy mogę go Państwu przesłać?\n\n{$stop}\n\n{$sign}";
        }

        return ['subject' => 'Strona '.$host.' – kilka rzeczy do poprawy', 'body' => $body];
    }
}
