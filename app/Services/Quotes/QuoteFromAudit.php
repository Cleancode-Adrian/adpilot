<?php

namespace App\Services\Quotes;

use App\Models\Client;
use App\Models\Quote;
use App\Models\Setting;
use App\Models\WebAudit;
use App\Services\Leads\LeadTech;
use App\Services\WebAudit\AuditReportBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Oferta z audytu strony: pozycje biorą się z błędów w raporcie (pilne / średnie / drobne) + opieka miesięczna
 * dobrana do technologii strony. Czas i ceny to punkt wyjścia do poprawienia w edytorze oferty – nie wycena wiążąca.
 */
class QuoteFromAudit
{
    /** Szacowany czas jednej poprawki (godz.) wg priorytetu. */
    private const HOURS = ['pilne' => 0.5, 'srednie' => 0.35, 'drobne' => 0.15];

    private const LABELS = [
        'pilne' => ['now', 'Naprawa pilnych błędów', 'Rzeczy, które szkodzą stronie już teraz'],
        'srednie' => ['month', 'Poprawki o średnim priorytecie', 'Do wykonania w ciągu miesiąca'],
        'drobne' => ['later', 'Drobne poprawki', 'Dopracowanie szczegółów'],
    ];

    /** Opieka miesięczna wg technologii: [nazwa, opis, cena]. */
    private const CARE = [
        'wordpress' => ['Opieka nad stroną WordPress', 'Aktualizacje WordPressa, wtyczek i motywu, kopie zapasowe, monitoring dostępności i certyfikatu SSL, comiesięczny raport z prac, drobne zmiany do 1 h.', 250],
        'woocommerce' => ['Opieka nad sklepem WooCommerce', 'Aktualizacje, kopie zapasowe, monitoring, regularna kontrola ścieżki zakupowej (koszyk, płatność, maile), comiesięczny raport, drobne zmiany do 2 h.', 450],
        'prestashop' => ['Opieka nad sklepem PrestaShop', 'Aktualizacje modułów, kopie zapasowe, monitoring, regularna kontrola ścieżki zakupowej, comiesięczny raport, drobne zmiany do 2 h.', 450],
        'laravel' => ['Opieka nad aplikacją (Laravel)', 'Aktualizacje bezpieczeństwa, kopie zapasowe, monitoring dostępności i błędów, comiesięczny raport, drobne zmiany do 2 h.', 400],
        'custom' => ['Opieka nad stroną', 'Kopie zapasowe, monitoring dostępności i certyfikatu SSL, kontrola formularzy, comiesięczny raport, drobne zmiany do 1 h.', 200],
    ];

    public static function hourlyRate(): float
    {
        return (float) (Setting::get('target_hourly_rate') ?: 150);
    }

    /** Propozycja opieki dla technologii strony: [nazwa, opis, cena miesięczna]. */
    public static function care(?string $tech): array
    {
        return self::CARE[$tech] ?? self::CARE['custom'];
    }

    /** Szybki szacunek wartości poprawek z audytu – te same reguły co pozycje oferty. @return array{urgent: int, medium: int, value: float} */
    public static function estimate(WebAudit $audit): array
    {
        $value = 0.0;
        $n = [];
        foreach (self::LABELS as $sev => [$bucket]) {
            $n[$sev] = count($audit->report['plan'][$bucket] ?? []);
            $value += $n[$sev] ? self::hours($n[$sev], $sev) * self::hourlyRate() : 0;
        }

        return ['urgent' => $n['pilne'], 'medium' => $n['srednie'], 'value' => round($value, 2)];
    }

    private static function hours(int $count, string $sev): float
    {
        return max(1, ceil($count * self::HOURS[$sev] * 2) / 2);
    }

    public function create(Client $client, WebAudit $audit, ?string $tech = null): Quote
    {
        $report = $audit->report ?? app(AuditReportBuilder::class)->build($audit, $audit->areas ?? [], null, null);
        $tech ??= LeadTech::group($audit->areas['tracking']['platform'] ?? null);
        $rate = self::hourlyRate();
        $host = $audit->host();

        $items = [];
        foreach (self::LABELS as $sev => [$bucket, $name, $lead]) {
            $list = $report['plan'][$bucket] ?? [];
            $n = count($list);
            if (! $n) {
                continue;
            }
            $titles = array_map(fn ($i) => '– '.rtrim((string) $i['title'], '.'), array_slice($list, 0, 8));
            $items[] = ["{$name} ({$n})", $lead.":\n".implode("\n", $titles).($n > 8 ? "\n– oraz ".($n - 8).' kolejnych z raportu' : ''),
                self::hours($n, $sev), 'godz.', $rate, null];
        }
        if ($care = self::CARE[$tech] ?? null) {
            $items[] = [$care[0], $care[1], 1, 'mies.', $care[2], 'monthly'];
        }

        return DB::transaction(function () use ($client, $audit, $host, $items) {
            $quote = Quote::newFor($client, [
                'title' => 'Poprawki strony '.$host.' po audycie',
                'intro' => 'Na podstawie audytu strony '.$host.' (wynik '.$audit->score.'/100) przygotowaliśmy zakres prac. Pełny raport z opisem każdego punktu: '
                    .route('public.web-audit', $audit->token),
            ]);
            foreach ($items as $pos => [$name, $desc, $qty, $unit, $price, $rec]) {
                $quote->items()->create(['position' => $pos, 'name' => $name, 'description' => $desc, 'quantity' => $qty, 'unit' => $unit, 'unit_price' => $price, 'recurring' => $rec]);
            }

            return $quote;
        });
    }
}
