<?php

namespace App\Services\Leads;

use Anthropic\Client as Anthropic;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Wiadomość do firmy pisana przez Claude – pod konkretną stronę, na podstawie ustaleń z audytu.
 * Model pisze tylko środek wiadomości; link do raportu, zdanie o rezygnacji z kontaktu i podpis dokleja kod,
 * więc nie mogą zniknąć ani zostać przeinaczone. Bez klucza API albo przy błędzie zwraca null (zostaje szablon).
 */
class LeadAiWriter
{
    private const SYSTEM = <<<'TXT'
    Piszesz krótką, rzeczową wiadomość e-mail po polsku w imieniu jednoosobowej firmy, która naprawia i prowadzi strony internetowe (WordPress, WooCommerce, PrestaShop, Laravel, HTML).
    Adresatem jest właściciel małej firmy, który nie zna żargonu technicznego.

    Zasady:
    - Opieraj się wyłącznie na faktach z danych (JSON). Niczego nie dopisuj: żadnych liczb, obietnic wyników, nazw narzędzi ani błędów, których nie ma w danych.
    - Wymień 2–3 najważniejsze ustalenia własnymi słowami i przy każdym jednym zdaniem wyjaśnij, co to znaczy dla klientów tej firmy.
    - Bez nachalnej sprzedaży, bez wykrzykników, bez zwrotów typu „mam nadzieję, że ta wiadomość zastaje Państwa w dobrym zdrowiu”. Forma „Państwo”.
    - Długość: 60–110 słów. Zwykły tekst, bez Markdownu, bez list numerowanych (myślniki są w porządku).
    - Zacznij od „Dzień dobry,”. Nie pisz podpisu, pozdrowień ani informacji o rezygnacji z wiadomości – zostaną dodane osobno.
    - Nie wklejaj żadnych linków – link do raportu zostanie dodany osobno.
    - Zakończ jednym pytaniem zgodnym z polem "cel".

    Format odpowiedzi (dokładnie):
    Temat: <temat do 70 znaków, bez słowa „oferta”>

    <treść wiadomości>
    TXT;

    public static function available(): bool
    {
        return (bool) config('adpilot.ai.api_key');
    }

    /** Autopilot pisze wiadomości przez AI (osobny włącznik – każda wiadomość to płatne zapytanie). */
    public static function autoEnabled(): bool
    {
        return self::available() && (bool) Setting::get('leads_ai_auto', false);
    }

    /**
     * @param  'ask'|'report'|'reply'  $variant
     * @return array{subject: string, body: string}|null
     */
    public function write(Lead $lead, string $variant, ?User $user = null): ?array
    {
        if (! self::available() || ! $lead->host()) {
            return null;
        }
        $audit = $lead->audit && $lead->audit->status === 'done' ? $lead->audit : null;
        $hooks = array_values(array_filter((array) $lead->hooks, fn ($h) => ! str_contains((string) $h, 'nie udało się sprawdzić')));
        if (! $hooks && $variant !== 'reply') {
            return null; // bez ustaleń z audytu model nie miałby o czym pisać
        }
        if ($variant === 'report' && ! $audit) {
            $variant = 'ask';
        }
        $facts = array_filter([
            'firma' => $lead->name,
            'strona' => $lead->host(),
            'branza' => $lead->industry,
            'miasto' => $lead->city,
            'technologia_strony' => $lead->platform ?: (LeadTech::GROUPS[$lead->tech] ?? null),
            'ustalenia_z_audytu' => array_slice($hooks, 0, 5),
            'wynik_audytu_na_100' => $audit?->score,
            'odpowiedz_firmy' => $variant === 'reply' ? mb_strimwidth((string) $lead->reply_excerpt, 0, 600, '…') : null,
            'cel' => match ($variant) {
                'report' => 'pierwsza wiadomość; raport jest gotowy i link zostanie dodany pod treścią – zapytaj, czy chcą omówić go w 15 minut przez telefon',
                'reply' => 'odpowiedź firmie, która odpisała na pierwszą wiadomość; podziękuj, odnieś się do jej odpowiedzi, zaproponuj 15 minut rozmowy i poproś o numer oraz dogodną porę',
                default => 'pierwsza wiadomość; zapytaj, czy możesz przesłać bezpłatny raport z opisem, co i jak poprawić',
            },
        ], fn ($v) => $v !== null && $v !== [] && $v !== '');

        try {
            $message = (new Anthropic(apiKey: config('adpilot.ai.api_key')))->messages->create(
                model: config('adpilot.ai.lead_model') ?: config('adpilot.ai.model'),
                maxTokens: 2000,
                system: self::SYSTEM,
                messages: [['role' => 'user', 'content' => "Napisz wiadomość na podstawie danych:\n".json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)]],
                outputConfig: ['effort' => 'low'],
            );
            if ($message->stopReason === 'refusal') {
                return null;
            }
            $text = '';
            foreach ($message->content as $block) {
                if ($block->type === 'text') {
                    $text .= $block->text;
                }
            }
        } catch (APIStatusException|APIConnectionException $e) {
            Log::warning('Anthropic (wiadomość do leada): '.$e->getMessage());

            return null;
        }

        return $this->assemble(trim($text), $lead, $variant, $user);
    }

    /** Skleja odpowiedź modelu ze stałymi elementami wiadomości. Zwraca null, gdy odpowiedź nie nadaje się do wysyłki. */
    public function assemble(string $text, Lead $lead, string $variant, ?User $user = null): ?array
    {
        if (! preg_match('/^Temat:\s*(.+?)\R+(.+)$/su', $text, $m)) {
            return null;
        }
        $subject = trim(mb_strimwidth(trim($m[1]), 0, 120, ''));
        $body = trim($m[2]);
        // odpowiedź z linkiem, podpisem albo zbyt krótka/długa nie przechodzi – wraca szablon
        if (mb_strlen($body) < 120 || mb_strlen($body) > 1600 || preg_match('~https?://|www\.~i', $body) || ! str_starts_with($body, 'Dzień dobry')) {
            return null;
        }
        $brand = Setting::brand();
        $sign = "Pozdrawiam\n".trim(($user?->name ?? '')."\n".$brand['name'].($brand['phone'] ? ' · tel. '.$brand['phone'] : '').($brand['website'] ? "\n".$brand['website'] : ''));
        $audit = $lead->audit && $lead->audit->status === 'done' ? $lead->audit : null;
        $link = in_array($variant, ['report', 'reply'], true) && $audit
            ? "\n\nRaport z opisem, co i jak poprawić: ".route('public.web-audit', $audit->token) : '';
        $stop = $variant === 'reply' ? '' : "\n\nJeśli nie chce Pan/Pani dostawać ode mnie wiadomości, proszę o krótką odpowiedź – więcej nie napiszę.";
        if ($variant === 'reply') {
            $prev = trim((string) $lead->message_subject) ?: 'Strona '.$lead->host();
            $subject = preg_match('/^re:/i', $prev) ? $prev : 'Re: '.$prev;
        }

        return ['subject' => $subject, 'body' => $body.$link.$stop."\n\n".$sign];
    }
}
