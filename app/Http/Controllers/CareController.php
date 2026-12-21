<?php

namespace App\Http\Controllers;

use App\Models\CareTask;
use App\Models\CareTemplate;
use App\Models\Client;
use App\Services\Care\CarePlanner;
use App\Services\Care\CareStatusMail;
use App\Services\Work\TaskTimer;
use Carbon\CarbonImmutable;
use App\Models\Setting;
use App\Services\Care\CareAutoCheck;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Opieka nad stroną: plan zadań cyklicznych + zadania na dany miesiąc. */
class CareController extends Controller
{
    public function __construct(private CarePlanner $planner) {}

    /** Wszyscy klienci – co jest do zrobienia w tym miesiącu (przypominajka). */
    public function overview(Request $request)
    {
        $month = $this->month($request);
        $period = CarePlanner::period($month);
        if ($month->gte(CarbonImmutable::now()->startOfMonth())) {
            $this->planner->ensureAll($month);
        }

        $clients = Client::active()
            ->where(fn ($q) => $q->whereHas('careTasks', fn ($t) => $t->where('period', $period))
                ->orWhereHas('careTasks', fn ($t) => $t->due()))
            ->orderBy('name')->get(['id', 'name', 'website_url']);

        $rows = $clients->map(function (Client $c) use ($period) {
            $tasks = $c->careTasks()->with('doneBy:id,name')
                ->where(fn ($q) => $q->where('period', $period)->orWhere(fn ($o) => $o->due()->where('period', '<', $period)))
                ->orderByRaw("case status when 'todo' then 0 else 1 end")->orderBy('due_date')->orderBy('id')
                ->get(CareTask::LIST_COLUMNS);

            return [
                'client' => $c,
                'tasks' => $tasks,
                'summary' => $this->planner->summary($c, $period),
            ];
        })->sortBy([
            fn ($a, $b) => $b['summary']['overdue'] <=> $a['summary']['overdue'],
            fn ($a, $b) => ($b['summary']['total'] - $b['summary']['done']) <=> ($a['summary']['total'] - $a['summary']['done']),
        ])->values();

        return Inertia::render('care', [
            'period' => $period,
            'rows' => $rows,
            'clientsWithoutPlan' => Client::active()->where('has_care', true)->whereDoesntHave('careTemplates')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function index(Request $request, Client $client)
    {
        $month = $this->month($request);
        $period = CarePlanner::period($month);
        if ($month->gte(CarbonImmutable::now()->startOfMonth())) {
            $this->planner->ensureMonth($client, $month);
        }

        $columns = CareTask::LIST_COLUMNS;

        return Inertia::render('clients/care', [
            'client' => app(ClientController::class)->clientProps($client),
            'period' => $period,
            'tasks' => $client->careTasks()->where('period', $period)->with('doneBy:id,name')
                ->orderBy('due_date')->orderBy('id')->get($columns),
            'overdue' => $client->careTasks()->due()->where('period', '<', $period)->orderBy('due_date')->get($columns),
            'templates' => $client->careTemplates()->get(),
            'history' => $client->careTasks()
                ->selectRaw("period, count(*) as total, sum(case when status in ('done','skipped') then 1 else 0 end) as done")
                ->where('period', '<=', CarePlanner::period())
                ->groupBy('period')->orderByDesc('period')->limit(12)->get(),
            'frequencies' => collect(CareTemplate::FREQUENCIES)->map(fn ($f) => $f['label']),
            'weekdays' => CareTemplate::WEEKDAYS,
            'presets' => collect(CarePlanner::PRESETS)->map(fn ($p) => ['label' => $p['label'], 'count' => count($p['items'])]),
        ]);
    }

    // --- Zadania w miesiącu

    public function storeTask(Request $request, Client $client)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'due_date' => 'required|date',
        ]);
        $client->careTasks()->create($data + ['period' => substr($data['due_date'], 0, 7)]);

        return back()->with('success', 'Dodano zadanie.');
    }

    public function updateTask(Request $request, CareTask $task)
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['todo', 'done', 'skipped'])],
            'note' => 'sometimes|nullable|string|max:5000',
            'minutes' => 'sometimes|nullable|integer|min:0|max:10000',
            'amount' => 'sometimes|nullable|numeric|min:0|max:1000000',
            'title' => 'sometimes|string|max:255',
            'due_date' => 'sometimes|date',
        ]);
        // Jednorazowe zadanie „wędruje” do miesiąca nowego terminu; zadanie z planu zostaje w swoim miesiącu
        if (isset($data['due_date'])) {
            $data['due_date'] = substr($data['due_date'], 0, 10);
            if (! $task->care_template_id) {
                $data['period'] = substr($data['due_date'], 0, 7);
            }
        }
        if (isset($data['status']) && $data['status'] !== 'todo' && $task->timer_started_at) {
            // odhaczenie zadania z włączonym stoperem – doliczamy czas
            app(TaskTimer::class)->stop($task);
            unset($data['minutes']);
        }
        if (isset($data['status'])) {
            $data += $data['status'] === 'todo'
                ? ['done_at' => null, 'done_by' => null]
                : ['done_at' => now(), 'done_by' => $request->user()->id];
        }
        $task->update($data);

        return back();
    }

    /** Punkt checklisty przy zadaniu: status OK / UWAGA / BŁĄD i komentarz. */
    public function updateChecklist(Request $request, CareTask $task)
    {
        $data = $request->validate([
            'section' => 'required|integer|min:0',
            'item' => 'required|integer|min:0',
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(CareTask::CHECK_STATUSES))],
            'comment' => 'sometimes|nullable|string|max:2000',
        ]);
        $list = $task->checklist ?? [];
        abort_unless(isset($list[$data['section']]['items'][$data['item']]), 404);
        foreach (['status', 'comment'] as $k) {
            if (array_key_exists($k, $data)) {
                $list[$data['section']]['items'][$data['item']][$k] = $data[$k];
            }
        }
        $task->update(['checklist' => $list]);

        return back();
    }

    /** Gotowy status po kontroli (albo podsumowanie miesiąca) do wklejenia w mail. */
    public function statusText(CareTask $task, CareStatusMail $mail)
    {
        return response()->json($mail->for($task));
    }

    /** Wysyła status po kontroli do klienta – zawsze w tym samym wątku (stały temat i nagłówki wątku). */
    public function statusSend(Request $request, CareTask $task, CareStatusMail $mail)
    {
        $body = $request->validate(['body' => 'required|string|max:20000'])['body'];
        $m = $mail->for($task);
        if (! $m['to']) {
            throw ValidationException::withMessages(['status' => 'Uzupełnij e-mail kontaktowy klienta.']);
        }
        if (preg_match('/\[[^\]\n]*\]/u', $body)) {
            throw ValidationException::withMessages(['status' => 'W treści zostały pola w [nawiasach] – uzupełnij je albo usuń przed wysyłką.']);
        }
        $thread = '<care-status-'.$task->client_id.'@'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost').'>';
        $brand = Setting::brand();
        try {
            Mail::raw($body, function ($msg) use ($m, $thread, $brand) {
                $msg->to($m['to'])->subject($m['subject']);
                $brand['email'] && $msg->replyTo($brand['email'], $brand['name']);
                $headers = $msg->getSymfonyMessage()->getHeaders();
                $headers->addTextHeader('In-Reply-To', $thread);
                $headers->addTextHeader('References', $thread);
            });
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['status' => 'Nie udało się wysłać: '.mb_substr($e->getMessage(), 0, 200)]);
        }
        $task->update(['status_sent_at' => now()]);

        return back()->with('success', 'Status wysłany na '.$m['to'].'.');
    }

    /** Automatyczne sprawdzenia punktów checklisty, które da się zweryfikować z zewnątrz. */
    public function autoCheck(CareTask $task, CareAutoCheck $auto)
    {
        $n = $auto->run($task);

        return back()->with('success', $n ? "Automat uzupełnił $n ".($n === 1 ? 'punkt' : 'punkty/punktów').' checklisty.' : 'Brak punktów, które automat potrafi sprawdzić (albo są już ocenione ręcznie).');
    }

    public function destroyTask(Request $request, CareTask $task)
    {
        // Zadanie z planu wróciłoby przy następnym planowaniu – oznaczamy je jako pominięte
        if ($task->care_template_id) {
            $task->update(['status' => 'skipped', 'done_at' => now(), 'done_by' => $request->user()->id]);

            return back()->with('success', 'Zadanie z planu pominięte w tym miesiącu.');
        }
        $task->delete();

        return back()->with('success', 'Usunięto zadanie.');
    }

    // --- Plan opieki (zadania cykliczne)

    public function storeTemplate(Request $request, Client $client)
    {
        $data = $this->templateData($request);
        $client->careTemplates()->create($data + ['position' => (int) $client->careTemplates()->max('position') + 1]);
        $this->planner->ensureMonth($client);

        return back()->with('success', 'Dodano zadanie do planu opieki.');
    }

    public function updateTemplate(Request $request, CareTemplate $template)
    {
        $template->update($this->templateData($request, partial: true));

        $open = $template->tasks()->todo()->where('period', '>=', CarePlanner::period())->get();
        if ($template->isCalendar()) {
            // Rytm z kalendarza: niewykonane zadania od dziś dostają nową treść, a te, które już nie wypadają, znikają
            $open->where('due_date', '>=', now()->toDateString())->each(function (CareTask $t) use ($template) {
                [$y, $m] = explode('-', $t->period);
                $due = $template->active ? ($template->datesIn(CarbonImmutable::create((int) $y, (int) $m, 1))[$t->slot] ?? null) : null;
                $due ? $t->update(['title' => $template->title, 'description' => $template->description, 'kind' => $template->kind]) : $t->delete();
            });
        } else {
            // Zmiany przenoś na jeszcze niewykonane zadania z bieżącego i przyszłych miesięcy
            $open->each(function (CareTask $t) use ($template) {
                [$y, $m] = explode('-', $t->period);
                $first = CarbonImmutable::create((int) $y, (int) $m, 1);
                $t->update([
                    'title' => $template->title,
                    'description' => $template->description,
                    'due_date' => $first->day(min($template->due_day, $first->daysInMonth))->toDateString(),
                ]);
            });
            // Wyłączone / zmienione cyklicznie: usuń niewykonane zadania, które już nie wypadają
            $open->filter(fn (CareTask $t) => $t->slot !== '' || ! $template->active || ! $template->isDueIn((int) substr($t->period, 5, 2)))
                ->each->delete();
        }
        $this->planner->ensureMonth($template->client);

        return back()->with('success', 'Zapisano plan.');
    }

    public function destroyTemplate(CareTemplate $template)
    {
        // Historia wykonanych zadań zostaje; niewykonane z bieżącego/przyszłych miesięcy znikają
        $template->tasks()->todo()->where('period', '>=', CarePlanner::period())->delete();
        $template->delete();

        return back()->with('success', 'Usunięto zadanie z planu (historia wykonanych prac została).');
    }

    public function applyPreset(Request $request, Client $client)
    {
        $key = $request->validate(['preset' => ['required', Rule::in(array_keys(CarePlanner::PRESETS))]])['preset'];
        $added = $this->planner->applyPreset($client, $key);

        return back()->with('success', $added
            ? 'Dodano pakiet „'.CarePlanner::PRESETS[$key]['label']."” ($added zadań). Zadania na ten miesiąc są już na liście."
            : 'Wszystkie zadania z tego pakietu są już w planie.');
    }

    private function templateData(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|' : '';

        $calendar = in_array($request->input('frequency'), CareTemplate::CALENDAR, true);
        $data = $request->validate([
            'title' => $req.'required|string|max:255',
            'description' => 'sometimes|nullable|string|max:5000',
            'frequency' => [$partial ? 'sometimes' : 'required', Rule::in(array_keys(CareTemplate::FREQUENCIES))],
            'start_month' => 'sometimes|integer|min:1|max:12',
            'due_day' => ($calendar ? 'sometimes|' : $req.'required|').'integer|min:1|max:31',
            'weekdays' => [Rule::requiredIf(in_array($request->input('frequency'), ['weekly', 'nth_weekday'], true)), 'nullable', 'array', 'max:7'],
            'weekdays.*' => 'integer|min:1|max:7',
            'nth' => [Rule::requiredIf($request->input('frequency') === 'nth_weekday'), 'nullable', 'integer', 'min:1', 'max:5'],
            'starts_on' => 'sometimes|nullable|date',
            'active' => 'sometimes|boolean',
        ]) + ($partial ? [] : ['start_month' => (int) $request->input('start_month', now()->month)]);
        if (isset($data['weekdays'])) {
            $data['weekdays'] = array_values(array_unique(array_map('intval', $data['weekdays'])));
            sort($data['weekdays']);
        }

        return $data;
    }

    private function month(Request $request): CarbonImmutable
    {
        $m = (string) $request->input('month');

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)
            ? CarbonImmutable::createFromFormat('Y-m-d', "$m-01")->startOfDay()
            : CarbonImmutable::now()->startOfMonth();
    }
}
