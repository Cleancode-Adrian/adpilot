<?php

namespace App\Services\Leads;

use App\Models\Client;
use App\Models\Lead;

/**
 * Import listy firm do leadów – z wklejonego tekstu albo pliku CSV/TXT (także komórki skopiowane z Excela).
 * Kolejność kolumn jest dowolna: adres strony, e-mail i telefon rozpoznawane są po treści, pierwsza pozostała komórka to nazwa.
 * Firma trafia do leadów raz (po domenie strony albo adresie e-mail); obecni klienci są pomijani.
 */
class LeadListImporter
{
    public const MAX_ROWS = 500;

    private const DOMAIN = '~^(https?://)?(www\.)?([a-z0-9ąćęłńóśźż-]+\.)+[a-z]{2,}(/\S*)?$~iu';

    private const HEADER = '/^(nazwa|firma|nazwa firmy|name|company|www|strona|adres strony|url|website|e-?mail|mail|telefon|tel\.?|phone|miasto|city|branża|branza|industry)$/iu';

    /** @return array{added: int, duplicates: int, invalid: int, truncated: bool} */
    public function import(string $text, ?string $industry = null, ?string $city = null, ?int $userId = null): array
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = (string) iconv('Windows-1250', 'UTF-8//IGNORE', $text); // CSV zapisany w Excelu
        }
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text)), fn ($l) => $l !== ''));
        $truncated = count($lines) > self::MAX_ROWS;
        $lines = array_slice($lines, 0, self::MAX_ROWS);
        $delimiter = $this->delimiter($lines);

        $clients = Client::pluck('website_url')->map(fn ($u) => PlacesSearch::host($u))->filter()->flip();
        $scorer = app(LeadScorer::class);
        $out = ['added' => 0, 'duplicates' => 0, 'invalid' => 0, 'truncated' => $truncated];
        $seen = [];
        foreach ($lines as $i => $line) {
            $cells = array_values(array_filter(array_map(fn ($c) => trim((string) $c, " \t\"'"), str_getcsv($line, $delimiter, '"', '')), fn ($c) => $c !== ''));
            if ($i === 0 && $cells && count(array_filter($cells, fn ($c) => preg_match(self::HEADER, $c))) === count($cells)) {
                continue; // wiersz nagłówków
            }
            $row = $this->row($cells);
            if (! $row['website_url'] && ! $row['email'] && ! $row['phone']) {
                $out['invalid']++;

                continue;
            }
            $host = PlacesSearch::host($row['website_url']);
            $key = $host ?: ($row['email'] ?: $row['phone']);
            $known = isset($seen[$key]) || ($host && isset($clients[$host]))
                || ($host && Lead::where('website_url', 'like', '%://'.$host.'%')->orWhere('website_url', 'like', '%://www.'.$host.'%')->exists())
                || (! $host && $row['email'] && Lead::where('email', $row['email'])->exists())
                || (! $host && ! $row['email'] && Lead::where('phone', $row['phone'])->exists());
            if ($known) {
                $out['duplicates']++;

                continue;
            }
            $seen[$key] = true;
            $scorer->refresh(Lead::create(['name' => $row['name'] ?: ($host ?: $row['email'] ?: $row['phone']),
                // lead to firma, nie podstrona – zostaje adres strony głównej
                'website_url' => $host ? parse_url($row['website_url'], PHP_URL_SCHEME).'://'.parse_url($row['website_url'], PHP_URL_HOST) : null] + $row + ['industry' => $industry ?: null, 'city' => $city ?: null, 'source' => 'import', 'created_by' => $userId]));
            $out['added']++;
        }

        return $out;
    }

    /** @param list<string> $cells */
    private function row(array $cells): array
    {
        $row = ['name' => null, 'website_url' => null, 'email' => null, 'phone' => null];
        foreach ($cells as $cell) {
            if (! $row['email'] && str_contains($cell, '@') && LeadMailer::validAddress($mail = strtolower(preg_replace('/^mailto:/i', '', $cell)))) {
                $row['email'] = $mail;
            } elseif (! $row['website_url'] && ! str_contains($cell, '@') && preg_match(self::DOMAIN, $cell) && ($url = Client::normalizeUrl($cell))) {
                $row['website_url'] = $url;
            } elseif (! $row['phone'] && preg_match('/^\+?[\d\s().-]{9,20}$/', $cell) && strlen(preg_replace('/\D/', '', $cell)) >= 9) {
                $row['phone'] = $cell;
            } elseif (! $row['name'] && ! str_contains($cell, '@')) {
                $row['name'] = mb_substr($cell, 0, 255);
            }
        }

        return $row;
    }

    /** Tabulator (wklejka z arkusza), średnik (polski CSV) albo przecinek – ten, który występuje w największej liczbie linii. */
    private function delimiter(array $lines): string
    {
        $best = ["\t" => 0, ';' => 0, ',' => 0];
        foreach (array_slice($lines, 0, 30) as $line) {
            foreach ($best as $d => $_) {
                $best[$d] += str_contains($line, $d) ? 1 : 0;
            }
        }
        arsort($best);

        return (string) array_key_first($best);
    }
}
