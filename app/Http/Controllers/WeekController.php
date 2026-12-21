<?php

namespace App\Http\Controllers;

use App\Models\CareTask;
use App\Services\Care\CarePlanner;
use App\Services\Care\Holidays;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Widok tygodnia: zadania w 7 kolumnach z szacowanym czasem pracy na dzień; przeciągnięcie zadania zmienia termin.
 * Szacunek = średni rzeczywisty czas tego samego zadania z planu (albo zadań o tym samym tytule) z wcześniejszych wykonań.
 */
class WeekController extends Controller
{
    private const DAYS = [1 => 'poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota', 'niedziela'];

    public function index(Request $request)
    {
        app(CarePlanner::class)->ensureAll();
        $today = CarbonImmutable::today();
        $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->input('start'))
            ? CarbonImmutable::parse($request->input('start'))->startOfWeek() : $today->startOfWeek();
        $end = $start->addDays(6);
        if ($start->month !== $end->month || $start->gt($today->endOfMonth())) {
            // tydzień na przełomie miesięcy albo w przyszłym miesiącu – zadania z planu muszą już istnieć
            app(CarePlanner::class)->ensureAll($end->startOfMonth());
            app(CarePlanner::class)->ensureAll($start->startOfMonth());
        }

        $cols = ['id', 'client_id', 'care_template_id', 'title', 'due_date', 'status', 'minutes', 'source', 'kind'];
        $base = fn () => CareTask::whereHas('client', fn ($q) => $q->active())->with('client:id,name');
        $week = $base()->whereBetween('due_date', [$start->toDateString(), $end->toDateString()])->whereIn('status', ['todo', 'done'])
            ->orderBy('status', 'desc')->orderBy('id')->get($cols);
        $overdue = $start->lte($today) && $end->gte($today)
            ? $base()->todo()->where('due_date', '<', $start->toDateString())->orderBy('due_date')->limit(40)->get($cols) : collect();

        // średni czas wykonania: po zadaniu z planu, a dla jednorazowych po tytule
        $done = fn () => DB::table('care_tasks')->where('status', 'done')->where('minutes', '>', 0)->where('done_at', '>=', now()->subMonths(6));
        $byTemplate = $done()->whereNotNull('care_template_id')->groupBy('care_template_id')->selectRaw('care_template_id as k, AVG(minutes) as m')->pluck('m', 'k');
        $byTitle = $done()->groupBy('title')->selectRaw('title as k, AVG(minutes) as m')->pluck('m', 'k');
        $map = function (CareTask $t) use ($byTemplate, $byTitle) {
            $est = $t->care_template_id ? ($byTemplate[$t->care_template_id] ?? null) : null;
            $est ??= $byTitle[$t->title] ?? null;

            return [...$t->only(['id', 'title', 'due_date', 'status', 'minutes', 'source', 'kind']), 'client' => $t->client->only(['id', 'name']),
                'est' => $est !== null ? (int) (round($est / 5) * 5 ?: 5) : null];
        };

        $days = [];
        for ($d = $start; $d->lte($end); $d = $d->addDay()) {
            $tasks = $week->where('due_date', $d->toDateString())->map($map)->values();
            $todo = $tasks->where('status', 'todo');
            $days[] = [
                'date' => $d->toDateString(), 'name' => self::DAYS[$d->dayOfWeekIso], 'label' => $d->format('d.m'),
                'today' => $d->equalTo($today), 'free' => ! Holidays::isWorkday($d), 'past' => $d->lt($today),
                'tasks' => $tasks,
                'est' => (int) $todo->sum('est'), 'unknown' => $todo->whereNull('est')->count(),
                'spent' => (int) $tasks->where('status', 'done')->sum('minutes'),
            ];
        }

        return Inertia::render('week', [
            'days' => $days,
            'overdue' => $overdue->map($map)->values(),
            'start' => $start->toDateString(),
            'prev' => $start->subWeek()->toDateString(),
            'next' => $start->addWeek()->toDateString(),
            'isCurrent' => $start->equalTo($today->startOfWeek()),
            'range' => $start->format('d.m').' – '.$end->format('d.m.Y'),
            'calendarUrl' => $request->user()->calendarUrl(),
        ]);
    }
}
