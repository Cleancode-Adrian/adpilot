<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Potencjalny klient: firma znaleziona w Google albo dodana ręcznie – z audytem strony, oceną i pierwszą wiadomością. */
class Lead extends Model
{
    public const STATUSES = ['new' => 'nowy', 'contacted' => 'wysłano', 'replied' => 'odpowiedź', 'won' => 'klient', 'lost' => 'odpuszczony'];

    protected $fillable = ['name', 'industry', 'city', 'address', 'phone', 'email', 'website_url', 'source', 'place_id', 'maps_url', 'rating', 'reviews',
        'status', 'score', 'hooks', 'web_audit_id', 'client_id', 'message_subject', 'message_body', 'attach_report', 'notes', 'contacted_at', 'followup_at',
        'report_viewed_at', 'report_views', 'created_by', 'sent_auto', 'tech', 'platform', 'replied_at', 'reply_excerpt', 'opted_out', 'contact_name', 'consent_at', 'consent_ip', 'consent_text', 'report_sent_at',
        'public_token', 'test', 'campaign', 'referred_by', 'contact_channel', 'wants_contact_at', 'package'];

    protected $hidden = ['public_token'];

    protected $casts = ['wants_contact_at' => 'datetime', 'hooks' => 'array', 'rating' => 'float', 'reviews' => 'integer', 'score' => 'integer', 'report_views' => 'integer', 'sent_auto' => 'boolean', 'attach_report' => 'boolean', 'opted_out' => 'boolean', 'replied_at' => 'datetime', 'consent_at' => 'datetime', 'report_sent_at' => 'datetime',
        'contacted_at' => 'datetime', 'followup_at' => 'datetime', 'report_viewed_at' => 'datetime'];

    public function audit(): BelongsTo
    {
        return $this->belongsTo(WebAudit::class, 'web_audit_id');
    }

    /** Klient, z którego polecenia przyszła firma. */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'referred_by');
    }

    /** Krótki adres strony z wynikiem (test, list z kodem QR); token powstaje przy pierwszym użyciu. */
    public function publicUrl(): string
    {
        if (! $this->public_token) {
            do {
                // bez znaków, które łatwo pomylić przy przepisywaniu z kartki
                $token = '';
                for ($i = 0; $i < 10; $i++) {
                    $token .= 'abcdefghjkmnpqrstuvwxyz23456789'[random_int(0, 30)];
                }
            } while (self::where('public_token', $token)->exists());
            $this->forceFill(['public_token' => $token])->saveQuietly();
        }

        return route('public.result', $this->public_token);
    }

    /** Konkretne powody kontaktu – bez informacji technicznej o nieudanym audycie. @return list<string> */
    public function realHooks(): array
    {
        return array_values(array_filter((array) $this->hooks, fn ($h) => ! str_contains((string) $h, 'nie udało się sprawdzić')));
    }

    public function host(): ?string
    {
        $host = strtolower((string) parse_url((string) $this->website_url, PHP_URL_HOST));

        return $host !== '' ? preg_replace('/^www\./', '', $host) : null;
    }
}
