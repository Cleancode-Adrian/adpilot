import { CopyLink } from '@/components/adpilot/copy-link';
import { Section } from '@/components/adpilot/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { Head, Link, router } from '@inertiajs/react';
import { CheckCircle2, ChevronLeft, ChevronRight, Inbox } from 'lucide-react';
import { useState } from 'react';

interface WeekTask {
    id: number;
    title: string;
    due_date: string;
    status: 'todo' | 'done';
    minutes: number | null;
    source: string | null;
    kind: string | null;
    client: { id: number; name: string };
    est: number | null;
}

interface Day {
    date: string;
    name: string;
    label: string;
    today: boolean;
    free: boolean;
    past: boolean;
    tasks: WeekTask[];
    est: number;
    unknown: number;
    spent: number;
}

const dur = (min: number) => (min >= 60 ? `${Math.floor(min / 60)} h${min % 60 ? ` ${min % 60} min` : ''}` : `${min} min`);

function TaskCard({ task, days, onMove }: { task: WeekTask; days: Day[]; onMove: (id: number, date: string) => void }) {
    const done = task.status === 'done';
    const idx = days.findIndex((d) => d.date === task.due_date);
    return (
        <li
            draggable={!done}
            onDragStart={(e) => {
                e.dataTransfer.setData('text/plain', String(task.id));
                e.dataTransfer.effectAllowed = 'move';
            }}
            className={cn('bg-background rounded-md border px-2 py-1.5 text-sm', !done && 'cursor-grab active:cursor-grabbing', done && 'opacity-60')}
        >
            <Link href={`/clients/${task.client.id}/care`} className="text-muted-foreground block truncate text-xs hover:underline">
                {task.source === 'request' && <Inbox className="mr-1 inline size-3 align-[-1px]" aria-label="zgłoszenie" />}
                {task.client.name}
            </Link>
            <span className={cn('block leading-snug', done && 'line-through')}>{task.title}</span>
            <span className="text-muted-foreground mt-0.5 flex items-center justify-between gap-1 text-xs">
                <span>
                    {done ? (
                        <>
                            <CheckCircle2 className="mr-0.5 inline size-3 align-[-1px]" />
                            {task.minutes ? dur(task.minutes) : 'zrobione'}
                        </>
                    ) : task.est ? (
                        `~${dur(task.est)}`
                    ) : (
                        'bez szacunku'
                    )}
                </span>
                {!done && (
                    <span className="flex">
                        <button
                            type="button"
                            className="hover:bg-accent rounded px-1 disabled:opacity-30"
                            disabled={idx <= 0}
                            aria-label="Przenieś na dzień wcześniej"
                            title="Dzień wcześniej"
                            onClick={() => idx > 0 && onMove(task.id, days[idx - 1].date)}
                        >
                            ←
                        </button>
                        <button
                            type="button"
                            className="hover:bg-accent rounded px-1 disabled:opacity-30"
                            disabled={idx === days.length - 1}
                            aria-label={idx === -1 ? 'Przenieś na dziś' : 'Przenieś na dzień później'}
                            title={idx === -1 ? 'Na dziś' : 'Dzień później'}
                            onClick={() => onMove(task.id, days[idx === -1 ? Math.max(0, days.findIndex((d) => d.today)) : idx + 1].date)}
                        >
                            →
                        </button>
                    </span>
                )}
            </span>
        </li>
    );
}

export default function Week({
    days,
    overdue,
    prev,
    next,
    isCurrent,
    range,
    calendarUrl,
}: {
    days: Day[];
    overdue: WeekTask[];
    start: string;
    prev: string;
    next: string;
    isCurrent: boolean;
    range: string;
    calendarUrl: string;
}) {
    const [over, setOver] = useState<string | null>(null);
    const [allOverdue, setAllOverdue] = useState(false);
    const move = (id: number, date: string) => router.patch(`/care/tasks/${id}`, { due_date: date }, { preserveScroll: true });
    const total = days.reduce((s, d) => s + d.est, 0);
    const unknown = days.reduce((s, d) => s + d.unknown, 0);

    return (
        <AppLayout breadcrumbs={[{ title: 'Tydzień', href: '/week' }]}>
            <Head title="Tydzień" />
            <div className="flex flex-col gap-4 p-4">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-xl font-semibold">Tydzień {range}</h1>
                        <p className="text-muted-foreground max-w-2xl text-sm">
                            {total > 0 ? `Do zrobienia: ok. ${dur(total)}` : 'Do zrobienia w tym tygodniu'}
                            {unknown > 0 && ` · zadania bez szacunku czasu: ${unknown}`}. Szacunek to średni czas tego samego zadania z wcześniejszych wykonań.
                            Przeciągnij zadanie na inny dzień albo użyj strzałek.
                        </p>
                    </div>
                    <div className="flex items-center gap-1">
                        <Button variant="outline" size="sm" asChild>
                            <Link href={`/week?start=${prev}`} aria-label="Poprzedni tydzień">
                                <ChevronLeft className="size-4" />
                            </Link>
                        </Button>
                        <Button variant={isCurrent ? 'secondary' : 'outline'} size="sm" asChild>
                            <Link href="/week">Ten tydzień</Link>
                        </Button>
                        <Button variant="outline" size="sm" asChild>
                            <Link href={`/week?start=${next}`} aria-label="Następny tydzień">
                                <ChevronRight className="size-4" />
                            </Link>
                        </Button>
                    </div>
                </div>

                {overdue.length > 0 && (
                    <Section title={`Zaległe (${overdue.length})`} description="Przeciągnij na dzień, w którym je zrobisz.">
                        <ul className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                            {(allOverdue ? overdue : overdue.slice(0, 8)).map((t) => (
                                <TaskCard key={t.id} task={t} days={days} onMove={move} />
                            ))}
                        </ul>
                        {overdue.length > 8 && (
                            <Button variant="ghost" size="sm" className="mt-2" onClick={() => setAllOverdue(!allOverdue)}>
                                {allOverdue ? 'Pokaż tylko najstarsze' : `Pokaż wszystkie (${overdue.length})`}
                            </Button>
                        )}
                    </Section>
                )}

                <div className="grid gap-2 md:grid-cols-4 xl:grid-cols-7">
                    {days.map((d) => (
                        <section
                            key={d.date}
                            aria-label={`${d.name} ${d.label}`}
                            onDragOver={(e) => {
                                e.preventDefault();
                                e.dataTransfer.dropEffect = 'move';
                                setOver(d.date);
                            }}
                            onDragLeave={() => setOver((o) => (o === d.date ? null : o))}
                            onDrop={(e) => {
                                e.preventDefault();
                                setOver(null);
                                const id = Number(e.dataTransfer.getData('text/plain'));
                                if (id && !d.tasks.some((t) => t.id === id)) move(id, d.date);
                            }}
                            className={cn(
                                'glass-card flex min-h-40 flex-col rounded-xl border transition-colors',
                                d.today && 'border-primary/60',
                                d.free && 'opacity-80',
                                over === d.date && 'bg-accent/60 border-primary',
                            )}
                        >
                            <header className="border-b px-3 py-2">
                                <div className="flex items-baseline justify-between gap-2">
                                    <h2 className={cn('text-sm font-semibold capitalize', d.today && 'text-primary')}>{d.name}</h2>
                                    <span className="text-muted-foreground text-xs">{d.label}</span>
                                </div>
                                <p className="text-muted-foreground text-xs">
                                    {d.free && 'dzień wolny · '}
                                    {d.est > 0 ? `~${dur(d.est)}` : d.tasks.some((t) => t.status === 'todo') ? 'czas nieznany' : 'nic do zrobienia'}
                                    {d.unknown > 0 && d.est > 0 && ` + ${d.unknown} bez szacunku`}
                                    {d.spent > 0 && ` · zrobione ${dur(d.spent)}`}
                                </p>
                            </header>
                            <ul className="grid content-start gap-1.5 p-2">
                                {d.tasks.map((t) => (
                                    <TaskCard key={t.id} task={t} days={days} onMove={move} />
                                ))}
                            </ul>
                        </section>
                    ))}
                </div>

                <Section
                    title="Zadania w kalendarzu"
                    description="Adres do subskrypcji w Kalendarzu Google, na iPhonie albo w Outlooku. Kalendarz sam pobiera zadania co kilka godzin – tylko do odczytu."
                    actions={
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() =>
                                confirm('Wygenerować nowy adres? Stary przestanie działać i subskrypcję trzeba będzie dodać ponownie.') &&
                                router.post('/calendar/regenerate', {}, { preserveScroll: true })
                            }
                        >
                            Nowy adres
                        </Button>
                    }
                >
                    <div className="grid gap-2">
                        <CopyLink url={calendarUrl} label="Kopiuj adres kalendarza" />
                        <p className="text-muted-foreground text-xs">
                            Google: Inne kalendarze → „+” → Z adresu URL. iPhone: Ustawienia → Kalendarz → Konta → Dodaj konto → Inne → Subskrybowany
                            kalendarz. Adres działa bez logowania – nie udostępniaj go nikomu.
                        </p>
                    </div>
                </Section>
            </div>
        </AppLayout>
    );
}
