<?php

namespace App\Jobs;

use App\Models\Client;
use App\Services\Monitoring\VisualChecker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Zrzuty i porównanie wyglądu stron jednego klienta (w kolejce – przeglądarka potrzebuje kilkunastu sekund na stronę). */
class VisualCheckJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 420;

    public int $tries = 1;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Client $client) {}

    public function handle(VisualChecker $checker): void
    {
        $checker->check($this->client);
    }
}
