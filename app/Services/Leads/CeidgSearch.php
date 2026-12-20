<?php

namespace App\Services\Leads;

use App\Models\Client;
use App\Models\Lead;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Wyszukiwanie firm w CEIDG (oficjalne API Hurtowni danych, v3) po kodzie PKD i mieście – także tylko nowo założonych.
 * Lista zwraca nazwę i adres; e-mail, telefon i stronę (jeśli firma je podała) daje dopiero wpis szczegółowy.
 * Limit API: 1000 zapytań na godzinę – jedno wyszukiwanie to najwyżej 1 + liczba firm.
 */
class CeidgSearch
{
    public const BASE = 'https://dane.biznes.gov.pl/api/ceidg/v3';

    public const PER_SEARCH = 50;

    public static function configured(): bool
    {
        return (string) config('adpilot.leads.ceidg_token') !== '';
    }

    /** Kody PKD w zapisie API: bez kropek i spacji, wielkie litery (62.01.Z → 6201Z). @return list<string> */
    public static function pkdCodes(string $input): array
    {
        $codes = array_map(fn ($c) => strtoupper(preg_replace('/[^0-9a-z]/i', '', $c)), preg_split('/[,;\s]+/', trim($input)) ?: []);

        return array_values(array_unique(array_filter($codes, fn ($c) => preg_match('/^\d{4}[A-Z]$/', $c))));
    }

    /**
     * @param  int|null  $months  tylko firmy, które rozpoczęły działalność w ostatnich N miesiącach (null = wszystkie)
     * @return array{found: int, added: int, skipped: int, total: int}
     */
    public function import(string $pkd, string $city, ?int $months = null, ?string $industry = null, ?int $userId = null, int $max = self::PER_SEARCH): array
    {
        if (! self::configured()) {
            throw new RuntimeException('Brak tokenu CEIDG (CEIDG_API_TOKEN w pliku .env).');
        }
        $codes = self::pkdCodes($pkd);
        if (! $codes) {
            throw new RuntimeException('Podaj kod PKD, np. 43.32.Z albo 4332Z (kilka kodów oddziel przecinkami).');
        }
        // parametry listowe API przyjmuje jako powtórzone klucze (pkd=A&pkd=B)
        $query = 'miasto='.rawurlencode(trim($city)).'&status=AKTYWNY&limit='.min(self::PER_SEARCH, max(1, $max)).'&page=0'
            .implode('', array_map(fn ($c) => '&pkd='.$c, $codes))
            .($months ? '&dataod='.now()->subMonths($months)->toDateString().'&datado='.now()->toDateString() : '');
        $res = $this->get('/firmy?'.$query);
        $rows = $res->status() === 204 ? [] : (array) $res->json('firmy');
        $total = $res->status() === 204 ? 0 : (int) ($res->json('count') ?? count($rows));

        $clients = Client::pluck('website_url')->map(fn ($u) => PlacesSearch::host($u))->filter()->flip();
        $scorer = app(LeadScorer::class);
        $found = $added = 0;
        foreach (array_slice($rows, 0, $max) as $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $found++;
            if (Lead::where('place_id', 'ceidg:'.$id)->exists()) {
                continue;
            }
            $d = $this->get('/firma/'.rawurlencode($id));
            $firm = $d->status() === 204 ? $row : ((array) ($d->json('firma.0') ?? [])) + $row;

            $www = trim((string) ($firm['www'] ?? ''));
            $site = $www !== '' && PlacesSearch::ownSite($www) ? Client::normalizeUrl($www) : null;
            $host = PlacesSearch::host($site);
            $email = strtolower(trim((string) ($firm['email'] ?? '')));
            $email = LeadMailer::validAddress($email) ? $email : null;
            if (($host && (isset($clients[$host]) || Lead::where('website_url', 'like', '%://'.$host.'%')->orWhere('website_url', 'like', '%://www.'.$host.'%')->exists()))
                || (! $host && $email && Lead::where('email', $email)->exists())) {
                continue; // firma już jest w leadach albo to obecny klient
            }
            $a = (array) ($firm['adresDzialalnosci'] ?? []);
            $main = (array) ($firm['pkdGlowny'] ?? []);
            $lead = Lead::create([
                'name' => mb_substr((string) ($firm['nazwa'] ?? '—'), 0, 255),
                'industry' => $industry ?: (isset($main['nazwa']) ? mb_substr((string) $main['nazwa'], 0, 120) : null),
                'city' => $a['miasto'] ?? $city,
                'address' => trim(implode(' ', array_filter([$a['ulica'] ?? null, $a['budynek'] ?? null])).', '.trim(($a['kod'] ?? '').' '.($a['miasto'] ?? '')), ', ') ?: null,
                'phone' => ($firm['telefon'] ?? null) ?: null, 'email' => $email, 'website_url' => $site,
                'source' => 'ceidg', 'place_id' => 'ceidg:'.$id, 'created_by' => $userId,
                'notes' => trim('CEIDG: działalność od '.($firm['dataRozpoczecia'] ?? '?')
                    .(isset($main['kod']) ? ' · PKD główny '.$main['kod'].(isset($main['nazwa']) ? ' ('.$main['nazwa'].')' : '') : '')
                    .(! empty($firm['wlasciciel']['nip']) ? ' · NIP '.$firm['wlasciciel']['nip'] : '')
                    .($www !== '' && ! $site ? "\nW CEIDG zamiast strony: ".$www : '')),
            ]);
            $scorer->refresh($lead);
            $added++;
        }

        return ['found' => $found, 'added' => $added, 'skipped' => $found - $added, 'total' => $total];
    }

    private function get(string $path): Response
    {
        $res = Http::withToken((string) config('adpilot.leads.ceidg_token'))->acceptJson()->timeout(25)->get(self::BASE.$path);
        if ($res->successful()) {
            return $res;
        }
        throw new RuntimeException('CEIDG: '.match ($res->status()) {
            401, 403 => 'token odrzucony – sprawdź CEIDG_API_TOKEN w pliku .env',
            429 => 'przekroczony limit zapytań (1000 na godzinę) – spróbuj za godzinę',
            400 => 'niepoprawne zapytanie ('.($res->json('code') ?? $res->json('message') ?? 'sprawdź kod PKD i miasto').')',
            default => 'błąd '.$res->status(),
        });
    }
}
