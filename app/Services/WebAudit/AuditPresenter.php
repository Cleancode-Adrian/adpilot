<?php

namespace App\Services\WebAudit;

use App\Models\Setting;
use App\Models\WebAudit;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;

/** Raport z audytu dla klienta: dane widoku (strona i PDF) oraz gotowy plik PDF do pobrania albo załącznika maila. */
class AuditPresenter
{
    public function pdf(WebAudit $audit): \Barryvdh\DomPDF\PDF
    {
        return Pdf::loadView('audits.public', $this->viewData($audit, true))->setPaper('a4');
    }

    public static function fileName(WebAudit $audit): string
    {
        return 'audyt-'.Str::slug(str_replace('.', '-', $audit->host())).'-'.$audit->created_at->format('Y-m-d').'.pdf';
    }

    /** Audyty sprzed szczegółowego raportu dostają raport złożony z samych wyników technicznych. */
    public function report(WebAudit $audit): ?array
    {
        if ($audit->status !== 'done') {
            return null;
        }

        return $audit->report ?? app(AuditReportBuilder::class)->build($audit, $audit->areas ?? [], null, null);
    }

    public function viewData(WebAudit $audit, bool $pdf): array
    {
        $internal = (bool) $audit->audit_batch_id; // audyt z listy stron = raport wewnętrzny (bez rzeczy „na zielono”)
        $report = $this->report($audit);

        return ['audit' => $audit, 'areas' => WebAuditor::AREAS, 'pdf' => $pdf, 'brand' => Setting::brand(), 'agency' => Setting::brand()['name'],
            'report' => $report ? $this->renumber($report, $internal) : null, 'internal' => $internal,
            'pdfUrl' => $pdf ? null : route('public.web-audit.pdf', $audit->token)];
    }

    /**
     * Numeracja działów i uwag bez luk – po ukryciu działów, które w raporcie nie mają czego pokazać
     * (w raporcie wewnętrznym: działy bez uwag, które nie są podstronami). Numery uwag w planie i checkliście idą za nimi.
     */
    private function renumber(array $r, bool $internal): array
    {
        $pageRoles = array_column($r['pages'] ?? [], 'role');
        $map = [];
        $sections = [];
        foreach ($r['sections'] ?? [] as $s) {
            if ($internal && ! $s['groups'] && ! in_array($s['key'], $pageRoles, true)) {
                continue;
            }
            $s['num'] = count($sections) + 1;
            $i = 0;
            foreach ($s['groups'] as &$g) {
                foreach ($g['findings'] as &$f) {
                    $map[(string) $f['id']] = $s['num'].'.'.(++$i);
                    $f['id'] = $map[(string) $f['id']];
                }
                unset($f);
            }
            unset($g);
            $sections[] = $s;
        }
        $fix = function ($v) use (&$fix, $map) {
            if (is_string($v)) {
                return preg_replace_callback('/\((\d+\.\d+)\)/', fn ($m) => '('.($map[$m[1]] ?? $m[1]).')', $v);
            }
            if (! is_array($v)) {
                return $v;
            }
            foreach ($v as $k => $item) {
                $v[$k] = $k === 'id' && is_string($item) ? ($map[$item] ?? $item) : (in_array($k, ['url', 'urls', 'evidence', 'text', 'fix'], true) ? $item : $fix($item));
            }

            return $v;
        };
        foreach ($r as $k => $v) {
            if (in_array($k, ['plan', 'checklist', 'top', 'proposals'], true)) {
                $r[$k] = $fix($v);
            }
        }
        $r['sections'] = $sections;

        return $r;
    }
}
