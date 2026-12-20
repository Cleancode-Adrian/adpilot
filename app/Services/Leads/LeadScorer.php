<?php

namespace App\Services\Leads;

use App\Models\Lead;

/**
 * Ocena leada 0–100 (im wyżej, tym więcej można dla firmy zrobić) i konkretne powody kontaktu:
 * brak strony, słaba wizytówka, a po audycie – najpoważniejsze błędy strony.
 */
class LeadScorer
{
    public function refresh(Lead $lead): Lead
    {
        $hooks = [];
        $score = 0;
        $audit = $lead->audit;

        if (! $lead->website_url) {
            $score = 85;
            $hooks[] = 'Firma nie ma własnej strony internetowej'.match ($lead->source) {
                'places' => ' (w wizytówce Google brak adresu strony)',
                'ceidg' => ' (w CEIDG nie podano adresu strony)',
                default => '',
            };
        } elseif ($audit && $audit->status === 'done') {
            $counts = $audit->report['counts'] ?? ['pilne' => 0, 'srednie' => 0];
            $score = (int) min(100, max(0, 100 - (int) $audit->score) + 8 * (int) ($counts['pilne'] ?? 0) + 2 * (int) ($counts['srednie'] ?? 0));
            foreach (['now', 'month'] as $bucket) {
                foreach ($audit->report['plan'][$bucket] ?? [] as $item) {
                    if (count($hooks) < 3 && ! empty($item['title'])) {
                        $hooks[] = rtrim((string) $item['title'], '.');
                    }
                }
            }
        } elseif ($audit && $audit->status === 'failed') {
            $score = 40;
            $hooks[] = 'Strony nie udało się sprawdzić automatycznie'.($audit->error ? ' ('.mb_strimwidth((string) $audit->error, 0, 90, '…').')' : '');
        }

        if ($lead->source === 'places') {
            if ($lead->reviews !== null && $lead->reviews < 10) {
                $score += 5;
                $hooks[] = 'Mało opinii w Google ('.$lead->reviews.')';
            }
            if ($lead->rating !== null && $lead->rating < 4.0 && (int) $lead->reviews >= 5) {
                $score += 5;
                $hooks[] = 'Niska ocena w Google ('.number_format($lead->rating, 1, ',', '').')';
            }
        }

        $done = $audit && in_array($audit->status, ['done', 'failed'], true);
        $platform = $audit && $audit->status === 'done' ? ($audit->areas['tracking']['platform'] ?? null) : null;
        $lead->update(['score' => $lead->website_url && ! $done ? null : min(100, $score), 'hooks' => $hooks,
            // technologia strony – do segmentów i treści wiadomości (znana dopiero po udanym audycie)
            'platform' => $platform,
            'tech' => ! $lead->website_url ? 'none' : ($audit && $audit->status === 'done' ? LeadTech::group($platform) : null),
            // adres e-mail i telefon ze strony – tylko gdy nie ma własnych
            'email' => $lead->email ?: (array_values(array_filter($audit->report['contact']['emails'] ?? [], fn ($e) => LeadMailer::validAddress($e)))[0] ?? null),
            'phone' => $lead->phone ?: ($audit->report['contact']['phones'][0] ?? null)]);

        return $lead;
    }
}
