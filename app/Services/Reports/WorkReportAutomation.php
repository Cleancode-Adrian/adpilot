<?php

namespace App\Services\Reports;

use App\Mail\ReportReadyMail;
use App\Models\Client;
use App\Services\Care\Holidays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Raport z prac tworzony sam w ostatnim dniu roboczym miesiąca – dla klientów, którzy mają to włączone:
 * „draft” zostawia szkic do przejrzenia, „send” od razu wysyła raport na e-mail kontaktowy klienta.
 * Miesiąc bez żadnego wykonanego zadania nie dostaje raportu.
 */
class WorkReportAutomation
{
    public const MODES = ['off' => 'nie twórz automatycznie', 'draft' => 'utwórz szkic do przejrzenia', 'send' => 'utwórz i wyślij klientowi'];

    public function __construct(private WorkReportBuilder $builder) {}

    public static function isLastWorkday(CarbonImmutable $day): bool
    {
        $d = $day->endOfMonth()->startOfDay();
        while (! Holidays::isWorkday($d)) {
            $d = $d->subDay();
        }

        return $d->isSameDay($day);
    }

    /** @return array{created: int, sent: int, skipped?: string} */
    public function run(?CarbonImmutable $now = null, bool $force = false): array
    {
        $now ??= CarbonImmutable::now();
        $out = ['created' => 0, 'sent' => 0];
        if (! $force && ! self::isLastWorkday($now)) {
            return $out + ['skipped' => 'to nie ostatni dzień roboczy miesiąca'];
        }
        $period = $now->format('Y-m');
        foreach (Client::active()->where('is_demo', false)->whereIn('work_report_mode', ['draft', 'send'])->get() as $client) {
            if ($client->reports()->where('type', 'work')->whereDate('period_start', $now->startOfMonth()->toDateString())->exists()) {
                continue; // raport za ten miesiąc już jest (ręczny albo z wcześniejszego uruchomienia)
            }
            $report = $this->builder->build($client, $period);
            if (! count($report->data['items'])) {
                $report->delete();

                continue;
            }
            $out['created']++;
            if ($client->work_report_mode === 'send' && $client->contact_email) {
                try {
                    Mail::to($client->contact_email)->send(new ReportReadyMail($report));
                    $report->update(['sent_at' => now()]);
                    $out['sent']++;
                } catch (Throwable $e) {
                    report($e); // raport zostaje jako szkic do wysłania ręcznie
                }
            }
        }

        return $out;
    }
}
