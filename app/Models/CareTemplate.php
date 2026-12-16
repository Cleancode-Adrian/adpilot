<?php

namespace App\Models;

use App\Services\Care\Holidays;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Stałe zadanie z planu opieki – powtarza się co miesiąc / kwartał / pół roku / rok. */
class CareTemplate extends Model
{
    public const FREQUENCIES = [
        'monthly' => ['label' => 'co miesiąc', 'months' => 1],
        'quarterly' => ['label' => 'co kwartał', 'months' => 3],
        'semiannual' => ['label' => 'co pół roku', 'months' => 6],
        'yearly' => ['label' => 'raz w roku', 'months' => 12],
        // rytm kalendarzowy – kilka zadań w miesiącu albo termin liczony z kalendarza (z pominięciem dni wolnych)
        'weekly' => ['label' => 'co tydzień (wybrane dni)', 'months' => 1],
        'nth_weekday' => ['label' => 'n-ty dzień tygodnia w miesiącu', 'months' => 1],
        'last_workday' => ['label' => 'ostatni dzień roboczy miesiąca', 'months' => 1],
    ];

    public const CALENDAR = ['weekly', 'nth_weekday', 'last_workday'];

    public const WEEKDAYS = [1 => 'poniedziałek', 2 => 'wtorek', 3 => 'środa', 4 => 'czwartek', 5 => 'piątek', 6 => 'sobota', 7 => 'niedziela'];

    protected $fillable = ['client_id', 'title', 'description', 'frequency', 'start_month', 'due_day', 'active', 'position',
        'weekdays', 'nth', 'starts_on', 'kind', 'checklist'];

    protected $casts = ['active' => 'boolean', 'start_month' => 'integer', 'due_day' => 'integer', 'position' => 'integer',
        'weekdays' => 'array', 'nth' => 'integer', 'starts_on' => 'date:Y-m-d', 'checklist' => 'array'];

    protected $appends = ['schedule_label'];

    /** Termin liczony z kalendarza (dni tygodnia), a nie z dnia miesiąca. */
    public function isCalendar(): bool
    {
        return in_array($this->frequency, self::CALENDAR, true);
    }

    /** Opis rytmu do listy planu, np. „co tydzień: środa, piątek”. */
    public function getScheduleLabelAttribute(): string
    {
        $days = implode(', ', array_map(fn ($d) => self::WEEKDAYS[$d] ?? '', (array) $this->weekdays));
        $label = match ($this->frequency) {
            'weekly' => 'co tydzień: '.$days,
            'nth_weekday' => $this->nth.'. '.$days.' miesiąca',
            'last_workday' => 'ostatni dzień roboczy miesiąca',
            default => (self::FREQUENCIES[$this->frequency]['label'] ?? $this->frequency).' · do '.$this->due_day.'. dnia miesiąca',
        };

        return $label.(in_array($this->frequency, ['weekly', 'nth_weekday'], true) ? ' (w dni wolne: najbliższy dzień roboczy)' : '')
            .($this->starts_on && $this->starts_on->isFuture() ? ' · od '.$this->starts_on->format('d.m.Y') : '');
    }

    /**
     * Terminy zadań w danym miesiącu dla rytmu kalendarzowego: [termin z harmonogramu => termin po przesunięciu z dni wolnych].
     *
     * @return array<string, string>
     */
    public function datesIn(CarbonImmutable $month): array
    {
        $month = $month->startOfMonth();
        $nominal = [];
        if ($this->frequency === 'weekly') {
            for ($d = $month; $d->month === $month->month; $d = $d->addDay()) {
                if (in_array($d->dayOfWeekIso, (array) $this->weekdays, true)) {
                    $nominal[] = [$d, Holidays::shiftWithinWeek($d)];
                }
            }
        } elseif ($this->frequency === 'nth_weekday') {
            $day = (int) ((array) $this->weekdays)[0];
            $d = $month->addDays(($day - $month->dayOfWeekIso + 7) % 7)->addWeeks(max(1, (int) $this->nth) - 1);
            if ($d->month === $month->month) {
                $nominal[] = [$d, Holidays::nextWorkday($d)];
            }
        } elseif ($this->frequency === 'last_workday') {
            $d = Holidays::lastWorkdayOfMonth($month);
            $nominal[] = [$d, $d];
        }
        $out = [];
        foreach ($nominal as [$slot, $due]) {
            if ($due && (! $this->starts_on || $slot->gte($this->starts_on))) {
                $out[$slot->toDateString()] = $due->toDateString();
            }
        }

        return $out;
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(CareTask::class);
    }

    /** Czy zadanie wypada w danym miesiącu (1–12). */
    public function isDueIn(int $month): bool
    {
        $every = self::FREQUENCIES[$this->frequency]['months'] ?? 1;

        return (($month - $this->start_month) % $every + $every) % $every === 0;
    }
}
