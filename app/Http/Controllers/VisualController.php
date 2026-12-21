<?php

namespace App\Http\Controllers;

use App\Jobs\VisualCheckJob;
use App\Models\Client;
use App\Models\VisualCheck;
use App\Services\Monitoring\VisualChecker;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Kontrola wyglądu stron klienta: lista podstron, sprawdzenie na żądanie, akceptacja nowego wzoru, podgląd zrzutów. */
class VisualController extends Controller
{
    /** Dane sekcji „Wygląd strony” w zakładce Strona. */
    public static function props(Client $client): array
    {
        $checker = app(VisualChecker::class);

        return [
            'ready' => $checker->available(),
            'enabled' => VisualChecker::enabled(),
            'threshold' => VisualChecker::threshold(),
            'max' => VisualChecker::MAX_URLS,
            'extra_urls' => array_values((array) $client->visual_urls),
            'checks' => $client->visualChecks()->orderBy('id')->get()->map(fn (VisualCheck $c) => [
                ...$c->only(['id', 'url', 'status', 'diff', 'baseline_at', 'checked_at', 'changed_at', 'error']),
                'base' => is_file($c->path('base')) ? route('visual.image', [$c, 'base']).'?v='.$c->baseline_at?->timestamp : null,
                'last' => is_file($c->path('last')) ? route('visual.image', [$c, 'last']).'?v='.$c->checked_at?->timestamp : null,
            ]),
        ];
    }

    /** Dodatkowe podstrony do kontroli (strona główna jest sprawdzana zawsze). */
    public function urls(Request $request, Client $client)
    {
        $data = $request->validate(['urls' => 'nullable|string|max:3000']);
        $host = preg_replace('/^www\./', '', (string) parse_url((string) $client->website_url, PHP_URL_HOST));
        $urls = [];
        foreach (preg_split('/[\s,;]+/', (string) ($data['urls'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $line) {
            $url = str_starts_with($line, '/') ? rtrim((string) $client->website_url, '/').$line : Client::normalizeUrl($line);
            if (! $url || preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST)) !== $host) {
                throw ValidationException::withMessages(['urls' => "Adres „{$line}” nie należy do strony {$host}."]);
            }
            // adres w tej samej postaci co strona klienta (z www albo bez) – inaczej nie przejdzie porównania domen
            $urls[] = preg_replace('#^https?://[^/]+#', rtrim((string) preg_replace('#^(https?://[^/]+).*$#', '$1', (string) $client->website_url), '/'), $url);
        }
        $urls = array_values(array_unique($urls));
        if (count($urls) > VisualChecker::MAX_URLS - 1) {
            throw ValidationException::withMessages(['urls' => 'Najwyżej '.(VisualChecker::MAX_URLS - 1).' podstrony oprócz strony głównej.']);
        }
        $client->update(['visual_urls' => $urls ?: null]);

        return back()->with('success', 'Zapisano podstrony do kontroli wyglądu.');
    }

    public function check(Client $client, VisualChecker $checker)
    {
        if (! $checker->available()) {
            return back()->with('error', 'Kontrola wyglądu wymaga Chrome na serwerze i BROWSER_CHECK=true w .env.');
        }
        VisualCheckJob::dispatch($client);

        return back()->with('success', 'Zrzuty zlecone – zwykle trwa to do minuty. Odśwież stronę.');
    }

    public function accept(VisualCheck $check, VisualChecker $checker)
    {
        $checker->accept($check);

        return back()->with('success', 'Obecny wygląd zapisany jako wzór.');
    }

    public function image(VisualCheck $check, string $which)
    {
        $path = $check->path($which);
        abort_unless(is_file($path), 404);

        return response()->file($path, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=600']);
    }
}
