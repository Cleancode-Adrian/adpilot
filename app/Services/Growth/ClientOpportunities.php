<?php

namespace App\Services\Growth;

use App\Jobs\RunWebAuditJob;
use App\Models\Client;
use App\Models\WebAudit;
use App\Services\Leads\LeadTech;
use App\Services\Quotes\QuoteFromAudit;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Co można dziś zaproponować obecnym klientom: poprawki z audytu, opieka, oferty bez decyzji, opieka bez rozliczenia. */
class ClientOpportunities
{
    public const AUDIT_FRESH_DAYS = 90;

    public const MAX_AUDITS = 30;

    /** @return Collection<int, array> klienci z listą okazji, od największej kwoty */
    public function all(): Collection
    {
        $clients = Client::active()->where('is_demo', false)->with(['agency:id,name', 'quotes.items', 'billingItems'])->get();
        $audits = WebAudit::whereIn('id', WebAudit::whereIn('client_id', $clients->modelKeys())->where('status', 'done')->selectRaw('max(id)')->groupBy('client_id'))->get()->keyBy('client_id');
        $running = WebAudit::whereIn('client_id', $clients->modelKeys())->whereIn('status', ['pending', 'running'])->pluck('client_id')->flip();

        return $clients->map(function (Client $c) use ($audits, $running) {
            $items = $this->forClient($c, $audits->get($c->id), $running->has($c->id));

            return ['id' => $c->id, 'name' => $c->name, 'website_url' => $c->website_url, 'agency' => $c->agency?->name, 'items' => $items,
                'once' => array_sum(array_column($items, 'once')), 'monthly' => array_sum(array_column($items, 'monthly'))];
        })->filter(fn ($c) => $c['items'])->sortByDesc(fn ($c) => $c['once'] + 12 * $c['monthly'])->values();
    }

    private function forClient(Client $c, ?WebAudit $audit, bool $running): array
    {
        $out = [];
        $add = function (string $type, string $title, string $text, float $once = 0, float $monthly = 0, ?string $url = null, ?int $auditId = null) use (&$out) {
            $out[] = compact('type', 'title', 'text', 'once', 'monthly', 'url') + ['audit_id' => $auditId];
        };
        $openQuote = $c->quotes->first(fn ($q) => in_array($q->status, ['draft', 'sent'], true) && ! $q->isExpired());
        foreach ($c->quotes->filter(fn ($q) => $q->isExpired()) as $q) {
            $totals = $q->totals();
            $add('quote', 'Oferta wygasła bez decyzji', "{$q->number}: {$q->title}. Zadzwoń albo wyślij ją z nową datą.", $totals['once']['net'] ?? 0, $totals['monthly']['net'] ?? 0, "/quotes/{$q->id}");
        }

        if ($running) {
            $add('wait', 'Audyt w toku', 'Wynik pojawi się tu za kilka minut.');
        } elseif (! $audit || $audit->finished_at?->lt(now()->subDays(self::AUDIT_FRESH_DAYS))) {
            $add('audit', $audit ? 'Audyt sprzed ponad 3 miesięcy' : 'Strona bez audytu', 'Uruchom audyt, a zobaczysz, co można klientowi zaproponować.');
        } else {
            $estimate = QuoteFromAudit::estimate($audit);
            $handled = $openQuote || $c->quotes->contains(fn ($q) => $audit->finished_at && $q->created_at->gte($audit->finished_at));
            if ($estimate['urgent'] + $estimate['medium'] > 0 && ! $handled) {
                $add('fixes', "Poprawki z audytu: {$estimate['urgent']} pilnych, {$estimate['medium']} średnich", 'Wynik '.$audit->score.'/100. Kwota to szacunek z liczby uwag i Twojej stawki.', $estimate['value'], 0, "/audits/{$audit->id}", $audit->id);
            }
        }

        $monthly = $c->billingItems->contains(fn ($b) => $b->active && $b->type === 'subscription' && $b->amount > 0);
        if ($c->has_care && ! $monthly && ! $c->agency_id) {
            $add('billing', 'Opieka bez stałej opłaty w Rozliczeniach', 'Robisz opiekę, ale nie ma pozycji typu abonament. Dodaj ją albo sprawdź, czy klient płaci.', 0, 0, "/clients/{$c->id}/billing");
        }
        if (! $c->has_care && ! $openQuote) {
            [$name, , $price] = QuoteFromAudit::care($audit ? LeadTech::group($audit->areas['tracking']['platform'] ?? null) : null);
            $add('care', 'Brak stałej opieki', $name.'. Najłatwiej zaproponować ją zaraz po skończonej poprawce.', 0, $price, "/clients/{$c->id}/care");
        }

        return $out;
    }

    /** Audyty (bez AI) stron klientów, które nie mają świeżego wyniku. Zwraca liczbę uruchomionych. */
    public function auditStale(?int $userId = null): int
    {
        $n = 0;
        foreach (Client::active()->where('is_demo', false)->whereNotNull('website_url')->orderBy('id')->get() as $c) {
            if ($n >= self::MAX_AUDITS) {
                break;
            }
            $fresh = WebAudit::where('client_id', $c->id)->where(fn ($q) => $q->whereIn('status', ['pending', 'running'])
                ->orWhere(fn ($d) => $d->where('status', 'done')->where('finished_at', '>=', now()->subDays(self::AUDIT_FRESH_DAYS)))
                // nieudanego audytu (np. blokada serwera) nie powtarzamy codziennie
                ->orWhere(fn ($f) => $f->where('status', 'failed')->where('finished_at', '>=', now()->subDays(7))))->exists();
            if ($fresh) {
                continue;
            }
            RunWebAuditJob::dispatch(WebAudit::create(['client_id' => $c->id, 'url' => $c->website_url, 'name' => $c->name, 'token' => Str::random(40),
                'created_by' => $userId, 'options' => ['ai' => false], 'followup_off' => true]));
            $n++;
        }

        return $n;
    }
}
