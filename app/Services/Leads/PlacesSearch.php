<?php

namespace App\Services\Leads;

use App\Models\Client;
use App\Models\Lead;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Wyszukiwanie firm w Google (Places API, Text Search) po branży i mieście – oficjalne API, bez pobierania danych z Map.
 * Każda znaleziona firma trafia do leadów raz (po identyfikatorze Google albo domenie strony).
 */
class PlacesSearch
{
    private const FIELDS = 'places.id,places.displayName,places.formattedAddress,places.nationalPhoneNumber,places.websiteUri,places.rating,'
        .'places.userRatingCount,places.googleMapsUri,places.businessStatus,nextPageToken';

    /** Serwisy, które nie są własną stroną firmy (profil w mediach społecznościowych, katalog). */
    private const NOT_OWN_SITE = '/(facebook|instagram|linkedin|booksy|znanylekarz|olx|allegro|oferteo|fixly|panoramafirm|pkt|google|linktr|youtube|tiktok)\.[a-z.]+$/i';

    public static function configured(): bool
    {
        return (string) config('adpilot.leads.places_api_key') !== '';
    }

    /** @return array{found: int, added: int, skipped: int} */
    public function import(string $industry, string $city, int $pages = 2, ?int $userId = null): array
    {
        if (! self::configured()) {
            throw new RuntimeException('Brak klucza Google Places API (GOOGLE_PLACES_API_KEY w pliku .env).');
        }
        $known = Client::pluck('website_url')->map(fn ($u) => self::host($u))->filter()->flip();
        $found = $added = 0;
        $token = null;
        for ($page = 0; $page < max(1, min(3, $pages)); $page++) {
            $res = Http::withHeaders(['X-Goog-Api-Key' => config('adpilot.leads.places_api_key'), 'X-Goog-FieldMask' => self::FIELDS])
                ->timeout(20)->post('https://places.googleapis.com/v1/places:searchText', array_filter([
                    'textQuery' => trim($industry.' '.$city), 'languageCode' => 'pl', 'regionCode' => 'PL', 'pageSize' => 20, 'pageToken' => $token,
                ]));
            if ($res->failed()) {
                throw new RuntimeException('Google Places: '.($res->json('error.message') ?? 'błąd '.$res->status()));
            }
            foreach ($res->json('places') ?? [] as $p) {
                if (($p['businessStatus'] ?? 'OPERATIONAL') !== 'OPERATIONAL') {
                    continue;
                }
                $found++;
                $site = $p['websiteUri'] ?? null;
                $ownSite = $site && ! preg_match(self::NOT_OWN_SITE, (string) self::host($site)) ? Client::normalizeUrl(strtok($site, '?')) : null;
                $host = self::host($ownSite);
                if (Lead::where('place_id', $p['id'])->exists() || ($host && (isset($known[$host]) || Lead::where('website_url', 'like', '%'.$host.'%')->exists()))) {
                    continue; // już jest w leadach albo to obecny klient
                }
                $lead = Lead::create([
                    'name' => $p['displayName']['text'] ?? '—', 'industry' => $industry, 'city' => $city, 'address' => $p['formattedAddress'] ?? null,
                    'phone' => $p['nationalPhoneNumber'] ?? null, 'website_url' => $ownSite, 'source' => 'places', 'place_id' => $p['id'],
                    'maps_url' => $p['googleMapsUri'] ?? null, 'rating' => $p['rating'] ?? null, 'reviews' => $p['userRatingCount'] ?? null,
                    'notes' => $site && ! $ownSite ? 'W wizytówce zamiast strony: '.$site : null, 'created_by' => $userId,
                ]);
                app(LeadScorer::class)->refresh($lead);
                $added++;
            }
            if (! ($token = $res->json('nextPageToken'))) {
                break;
            }
        }

        return ['found' => $found, 'added' => $added, 'skipped' => $found - $added];
    }

    /** Czy adres to własna strona firmy, a nie profil w mediach społecznościowych albo katalogu. */
    public static function ownSite(?string $url): bool
    {
        $host = self::host(preg_match('#^https?://#i', (string) $url) ? $url : 'https://'.$url);

        return $host !== null && ! preg_match(self::NOT_OWN_SITE, $host);
    }

    public static function host(?string $url): ?string
    {
        $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));

        return $host !== '' ? preg_replace('/^www\./', '', $host) : null;
    }
}
