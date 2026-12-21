<?php

namespace App\Services\Monitoring;

use App\Mail\ClientAlertMail;
use App\Models\Client;
use App\Models\Setting;
use App\Models\User;
use App\Models\VisualCheck;
use App\Services\WebAudit\BotWall;
use App\Services\WebAudit\BrowserConsentCheck;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Kontrola wyglądu stron klientów: codzienny zrzut strony głównej i wskazanych podstron w przeglądarce bez okna
 * i porównanie z zaakceptowanym wzorem. Duża różnica = „sprawdź” (np. rozjechany układ po aktualizacji wtyczki).
 * To sygnał do obejrzenia strony, nie dowód awarii – baner, nowy wpis na blogu czy slajder też zmieniają obraz.
 *
 * Wymaga tego samego co sprawdzanie zgód w przeglądarce: Chrome/Chromium na serwerze i BROWSER_CHECK=true w .env.
 */
class VisualChecker
{
    public const MAX_URLS = 5;

    public function __construct(private BrowserConsentCheck $browser) {}

    public static function enabled(): bool
    {
        return (bool) Setting::get('visual_check', false);
    }

    /** Od ilu procent zmienionego obrazu strona jest oznaczana do sprawdzenia. */
    public static function threshold(): float
    {
        return max(1.0, (float) Setting::get('visual_threshold', 8));
    }

    public function available(): bool
    {
        return $this->browser->available();
    }

    /** Strona główna + dodatkowe podstrony klienta. @return list<string> */
    public static function urls(Client $client): array
    {
        $home = rtrim((string) $client->website_url, '/');
        $host = parse_url($home, PHP_URL_HOST);
        $extra = array_filter((array) $client->visual_urls, fn ($u) => is_string($u) && parse_url($u, PHP_URL_HOST) === $host && rtrim($u, '/') !== $home);

        return array_slice(array_values(array_unique(array_filter([$home, ...$extra]))), 0, self::MAX_URLS);
    }

    /** @return array{checked: int, changed: int, errors: int} */
    public function check(Client $client): array
    {
        $out = ['checked' => 0, 'changed' => 0, 'errors' => 0];
        if (! $this->available()) {
            return $out;
        }
        $urls = self::urls($client);
        // podstrony usunięte z listy – razem ze zrzutami
        $client->visualChecks()->whereNotIn('url', $urls)->get()->each(fn (VisualCheck $c) => $this->forget($c));

        $changed = [];
        foreach ($urls as $url) {
            $check = $client->visualChecks()->firstOrCreate(['url' => $url]);
            $was = $check->status;
            $this->run($check);
            $out['checked']++;
            $out['errors'] += (int) ($check->status === 'error');
            if ($check->status === 'changed') {
                $out['changed']++;
                $was === 'changed' || $changed[] = $check;
            }
        }
        if ($changed) {
            $this->alert($client, $changed);
        }

        return $out;
    }

    public function run(VisualCheck $check): void
    {
        File::ensureDirectoryExists(dirname($check->path('last')));
        $base = is_file($check->path('base')) ? $check->path('base') : null;
        $tmp = $check->path('last').'.tmp';
        try {
            $p = Process::path(base_path())->timeout(90)->run(array_values(array_filter([(string) config('adpilot.browser_check.node', 'node'),
                base_path('resources/node/visual-check.mjs'), $this->browser->chrome(), $check->url, $tmp, $base])));
            $data = json_decode(trim($p->output()), true);
        } catch (Throwable $e) {
            $data = ['ok' => false, 'error' => $e->getMessage()];
        }
        $wall = is_array($data) && ! empty($data['html']) ? BotWall::detect((string) $data['html'], (int) ($data['status'] ?? 200)) : null;
        $status = (int) ($data['status'] ?? 200);
        if (! is_array($data) || empty($data['ok']) || ! is_file($tmp) || $wall || $status >= 400) {
            @unlink($tmp);
            $check->update(['status' => 'error', 'checked_at' => now(), 'error' => mb_substr(match (true) {
                (bool) $wall => "Serwer pokazał ekran weryfikacji ({$wall}) zamiast strony – zrzut nie jest porównywany.",
                $status >= 400 => "Strona odpowiedziała błędem HTTP {$status}.",
                default => 'Nie udało się zrobić zrzutu: '.($data['error'] ?? 'brak odpowiedzi przeglądarki'),
            }, 0, 290)]);

            return;
        }
        File::move($tmp, $check->path('last'));
        if (! $base) {
            File::copy($check->path('last'), $check->path('base'));
            $check->update(['status' => 'new', 'diff' => null, 'baseline_at' => now(), 'checked_at' => now(), 'changed_at' => null, 'error' => null]);

            return;
        }
        $diff = (float) ($data['diff'] ?? 0);
        $isChanged = $diff >= self::threshold();
        $check->update(['status' => $isChanged ? 'changed' : 'ok', 'diff' => $diff, 'checked_at' => now(), 'error' => null,
            'changed_at' => $isChanged ? ($check->status === 'changed' ? $check->changed_at : now()) : null]);
    }

    /** Obecny wygląd jest poprawny – staje się nowym wzorem. */
    public function accept(VisualCheck $check): void
    {
        if (is_file($check->path('last'))) {
            File::copy($check->path('last'), $check->path('base'));
        }
        $check->update(['status' => 'ok', 'diff' => 0, 'baseline_at' => now(), 'changed_at' => null, 'error' => null]);
    }

    public function forget(VisualCheck $check): void
    {
        @unlink($check->path('base'));
        @unlink($check->path('last'));
        $check->delete();
    }

    /** @param  list<VisualCheck>  $checks */
    private function alert(Client $client, array $checks): void
    {
        try {
            $lines = array_merge(['**'.$client->name.'**'], array_map(fn (VisualCheck $c) => preg_replace('#^https?://#', '', $c->url).' – zmieniło się '
                .number_format((float) $c->diff, 1, ',', '').'% obrazu', $checks));
            foreach (User::where('is_admin', true)->pluck('email') as $email) {
                Mail::to($email)->send(new ClientAlertMail('👁 Wygląd strony się zmienił: '.$client->name, $lines, route('clients.site', $client),
                    'Porównaj zrzuty w zakładce Strona. Jeśli zmiana jest zamierzona – zaakceptuj nowy wygląd jako wzór.'));
            }
        } catch (Throwable $e) {
            Log::warning('Visual alert failed: '.$e->getMessage());
        }
    }
}
