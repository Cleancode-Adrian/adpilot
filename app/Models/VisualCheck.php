<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Kontrola wyglądu jednej podstrony klienta: wzór (zrzut bazowy) i wynik ostatniego porównania. */
class VisualCheck extends Model
{
    protected $fillable = ['client_id', 'url', 'status', 'diff', 'baseline_at', 'checked_at', 'changed_at', 'error'];

    protected $casts = ['diff' => 'float', 'baseline_at' => 'datetime', 'checked_at' => 'datetime', 'changed_at' => 'datetime'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** Ścieżka zrzutu: base = zaakceptowany wzór, last = ostatni zrzut. */
    public function path(string $which): string
    {
        return storage_path("app/visual/{$this->client_id}/{$this->id}-".($which === 'base' ? 'base' : 'last').'.png');
    }
}
