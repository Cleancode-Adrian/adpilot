<?php

namespace App\Services\Growth;

use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Listy papierowe do firm (jedna strona A4, kod QR do wyniku audytu). Zwykła poczta zamiast maila bez zgody. */
class Letters
{
    public const MAX = 50;

    /** Firmy, do których można wydrukować list: nowe, z adresem, po audycie albo bez strony. */
    public static function ready(): Builder
    {
        return Lead::where('status', 'new')->where('opted_out', false)->whereNull('consent_at')->whereNotNull('address')->where('address', '!=', '')
            ->where(fn ($q) => $q->whereNull('website_url')->orWhereHas('audit', fn ($a) => $a->where('status', 'done')))
            ->orderByDesc('score')->orderBy('id');
    }

    /** @param Collection<int, Lead> $leads */
    public function pdf(Collection $leads, ?User $user = null): \Barryvdh\DomPDF\PDF
    {
        $brand = Setting::brand();

        return Pdf::loadView('leads.letters', [
            'brand' => $brand,
            'sender' => Setting::get('agency_sign_name') ?: $brand['name'],
            'person' => $user?->name,
            'address' => Setting::get('agency_address'),
            'letters' => $leads->map(fn (Lead $l) => [
                'lead' => $l,
                'host' => $l->host(),
                'hooks' => array_map(fn ($h) => mb_strimwidth((string) $h, 0, 140, '…'), array_slice($l->realHooks(), 0, 3)), // list ma się zmieścić na jednej stronie
                'address' => $this->addressLines((string) $l->address),
                'url' => preg_replace('#^https?://#', '', $l->publicUrl()),
                'qr' => 'data:image/svg+xml;base64,'.base64_encode((new Writer(new ImageRenderer(new RendererStyle(200, 0), new SvgImageBackEnd)))->writeString($l->publicUrl())),
                'source' => match ($l->source) {
                    'places' => 'z wizytówki firmy w Google',
                    'ceidg' => 'z publicznego rejestru CEIDG',
                    default => 'z publicznie dostępnych informacji o firmie',
                },
            ])->all(),
        ])->setPaper('a4');
    }

    /** „ul. Długa 5, 62-200 Gniezno, Polska” → osobne linie bez kraju. @return list<string> */
    private function addressLines(string $address): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,\n]+/', $address)), fn ($l) => $l !== '' && ! preg_match('/^(polska|poland)$/iu', $l)));
    }

    /** Usuwa firmy, które dostały list ponad rok temu i się nie odezwały (z audytem ich strony). Sprzeciw zostaje, żeby nie napisać ponownie. */
    public function prune(): int
    {
        $old = Lead::where('contact_channel', 'letter')->where('contacted_at', '<', now()->subYear())->where('opted_out', false)
            ->whereNull('replied_at')->whereNull('consent_at')->whereNull('client_id')->whereIn('status', ['contacted', 'lost'])->with('audit')->get();
        $old->each(function (Lead $l) {
            $l->audit?->delete();
            $l->delete();
        });

        return $old->count();
    }

    public function markSent(Collection $leads): int
    {
        $leads->each(fn (Lead $l) => $l->update(['status' => 'contacted', 'contacted_at' => now(), 'contact_channel' => 'letter', 'sent_auto' => false, 'followup_at' => now()->addDays(14)]));

        return $leads->count();
    }
}
