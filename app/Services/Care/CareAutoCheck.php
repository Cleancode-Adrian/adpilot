<?php

namespace App\Services\Care;

use App\Models\CareTask;
use Carbon\Carbon;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Automatyczne sprawdzenia do checklisty zadania – tylko to, co widać z zewnątrz bez logowania:
 * czy strony odpowiadają, certyfikat SSL i przekierowanie na https, mapa strony i robots.txt, czas odpowiedzi serwera.
 * Zasada: automat sam stawia OK tylko tam, gdzie sprawdził cały punkt (SSL, mapa strony). Przy punktach, które wymagają oka
 * (wygląd, koszyk, kasa), dopisuje wynik w komentarzu i stawia BŁĄD tylko wtedy, gdy strona faktycznie nie odpowiada.
 * Nie rusza punktów ocenionych przez człowieka ani jego komentarzy.
 */
class CareAutoCheck
{
    private const UA = 'CC-Monitor/1.0 (+care-check)';

    public const PREFIX = 'Automat ';

    /** @return int liczba uzupełnionych punktów */
    public function run(CareTask $task): int
    {
        $url = (string) $task->client?->website_url;
        $list = $task->checklist ?? [];
        if ($url === '' || ! $list) {
            return 0;
        }
        $facts = [];
        $changed = 0;
        foreach ($list as $si => $section) {
            foreach ($section['items'] ?? [] as $ii => $item) {
                $comment = trim((string) ($item['comment'] ?? ''));
                $own = $comment === '' || str_starts_with($comment, self::PREFIX);
                $autoSet = (bool) ($item['auto'] ?? false);
                if (! $own || (($item['status'] ?? null) !== null && ! $autoSet)) {
                    continue; // punkt oceniony albo opisany przez człowieka
                }
                $kind = $this->kind((string) $item['text']);
                if (! $kind) {
                    continue;
                }
                try {
                    $facts[$kind] ??= $this->{$kind}($url);
                } catch (Throwable $e) {
                    $facts[$kind] = ['status' => null, 'text' => 'nie udało się sprawdzić ('.mb_substr($e->getMessage(), 0, 80).')'];
                }
                $list[$si]['items'][$ii]['status'] = $facts[$kind]['status'];
                $list[$si]['items'][$ii]['comment'] = self::PREFIX.now()->format('d.m H:i').': '.$facts[$kind]['text'];
                $list[$si]['items'][$ii]['auto'] = $facts[$kind]['status'] !== null;
                $changed++;
            }
        }
        $changed && $task->update(['checklist' => $list]);

        return $changed;
    }

    private function kind(string $text): ?string
    {
        $t = mb_strtolower($text);

        return match (true) {
            str_contains($t, 'certyfikat ssl') => 'ssl',
            str_contains($t, 'sitemap') => 'sitemap',
            str_contains($t, 'czas ładowania') => 'speed',
            (bool) preg_match('/stron[aęy] główn/u', $t) && ! str_contains($t, 'konsola') => 'pages',
            default => null,
        };
    }

    /** Strona główna i do 8 podstron z jej menu: błąd tylko przy odpowiedzi 4xx/5xx albo braku odpowiedzi. */
    private function pages(string $url): array
    {
        $home = Http::withUserAgent(self::UA)->timeout(20)->get($url);
        if ($home->failed()) {
            return ['status' => 'blad', 'text' => 'strona główna odpowiada błędem HTTP '.$home->status().'.'];
        }
        $host = parse_url($url, PHP_URL_HOST);
        preg_match_all('/<a\s[^>]*href=["\']([^"\'#]+)["\']/i', (string) $home->body(), $m);
        $links = [];
        foreach ($m[1] as $href) {
            $abs = str_starts_with($href, '/') && ! str_starts_with($href, '//') ? rtrim($url, '/').$href : $href;
            if (parse_url($abs, PHP_URL_HOST) === $host && ! preg_match('/\.(jpe?g|png|webp|gif|svg|pdf|zip|css|js)(\?|$)|wp-login|wp-admin|logout|wyloguj|add-to-cart|[?&]s=/i', $abs)) {
                $links[rtrim(strtok($abs, '?'), '/')] = true;
            }
        }
        unset($links[rtrim($url, '/')]);
        $links = array_slice(array_keys($links), 0, 8);
        $bad = [];
        if ($links) {
            $res = Http::pool(function (Pool $pool) use ($links) {
                foreach ($links as $l) {
                    $pool->as($l)->withUserAgent(self::UA)->timeout(15)->get($l);
                }
            });
            foreach ($links as $l) {
                $r = $res[$l] ?? null;
                if (! $r instanceof Response || $r->status() >= 400) {
                    $bad[] = preg_replace('#^https?://[^/]+#', '', $l).' ('.($r instanceof Response ? $r->status() : 'brak odpowiedzi').')';
                }
            }
        }

        return $bad
            ? ['status' => 'blad', 'text' => 'nie odpowiadają: '.implode(', ', $bad).'.']
            : ['status' => null, 'text' => 'strona główna i '.count($links).' podstron z menu odpowiadają poprawnie – wygląd, koszyk i kasę sprawdź ręcznie.'];
    }

    private function ssl(string $url): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $cert = $this->certificate($host);
        if (! $cert) {
            return ['status' => 'blad', 'text' => 'nie udało się pobrać certyfikatu SSL.'];
        }
        $exp = Carbon::createFromTimestamp($cert['validTo_time_t']);
        $days = (int) floor(now()->diffInDays($exp, false));
        $plain = Http::withUserAgent(self::UA)->timeout(15)->withOptions(['allow_redirects' => false])->get('http://'.$host.'/');
        $redirects = $plain->status() >= 300 && $plain->status() < 400 && str_starts_with((string) $plain->header('Location'), 'https://');
        $text = "certyfikat ważny do {$exp->format('d.m.Y')} ($days dni), przekierowanie http → https ".($redirects ? 'działa' : 'NIE działa').'.';

        return ['status' => $days < 0 || ! $redirects ? 'blad' : ($days < 14 ? 'uwaga' : 'ok'), 'text' => $text];
    }

    private function sitemap(string $url): array
    {
        $base = rtrim($url, '/');
        $found = null;
        foreach (['/sitemap_index.xml', '/sitemap.xml', '/wp-sitemap.xml'] as $path) {
            if (Http::withUserAgent(self::UA)->timeout(15)->get($base.$path)->successful()) {
                $found = $path;
                break;
            }
        }
        $robots = Http::withUserAgent(self::UA)->timeout(15)->get($base.'/robots.txt');
        $blocksAll = $robots->successful() && preg_match('/^\s*Disallow:\s*\/\s*$/mi', (string) $robots->body());
        $text = ($found ? "mapa strony $found dostępna" : 'nie znaleziono mapy strony').', robots.txt '
            .(! $robots->successful() ? 'niedostępny' : ($blocksAll ? 'blokuje całą stronę (Disallow: /)' : 'dostępny, nie blokuje całej strony')).'.';

        return ['status' => $blocksAll ? 'blad' : ($found && $robots->successful() ? 'ok' : 'uwaga'), 'text' => $text];
    }

    /** Sam czas odpowiedzi serwera – pełny czas ładowania (PageSpeed) zostaje do ręcznego porównania. */
    private function speed(string $url): array
    {
        $t = microtime(true);
        $r = Http::withUserAgent(self::UA)->timeout(20)->get($url);
        $ms = (int) round((microtime(true) - $t) * 1000);

        return ['status' => $r->failed() ? 'blad' : null, 'text' => $r->failed() ? 'strona główna odpowiada błędem HTTP '.$r->status().'.'
            : "odpowiedź serwera strony głównej: $ms ms – porównaj z poprzednią kontrolą."];
    }

    /** Osobna metoda – w testach podmieniana. */
    protected function certificate(string $host): ?array
    {
        $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $client = @stream_socket_client("ssl://$host:443", $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
        if (! $client) {
            return null;
        }
        $params = stream_context_get_params($client);
        fclose($client);
        $cert = $params['options']['ssl']['peer_certificate'] ?? null;

        return $cert ? (openssl_x509_parse($cert) ?: null) : null;
    }
}
