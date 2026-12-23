import { EmptyState, Section } from '@/components/adpilot/ui';
import { Button } from '@/components/ui/button';
import { Link, router } from '@inertiajs/react';
import { Mailbox, Printer } from 'lucide-react';
import { useState } from 'react';

export interface LetterLead {
    id: number;
    name: string;
    address: string;
    host: string | null;
    score: number | null;
    hook: string | null;
}

/** Listy papierowe: wybór firm, PDF do wydruku i oznaczenie jako wysłane. */
export function LeadLetters({ letters, senderAddress }: { letters: LetterLead[]; senderAddress: boolean }) {
    const [off, setOff] = useState<number[]>([]);
    const ids = letters.map((l) => l.id).filter((id) => !off.includes(id));
    const query = ids.map((id) => `ids[]=${id}`).join('&');
    return (
        <Section
            title="Listy do wydruku"
            description="Jedna strona A4 na firmę: konkretne uwagi z audytu i kod QR do wyniku. Adres jest po prawej, pod okienko koperty DL – najpierw sprawdź jeden próbny wydruk. Gdy ktoś zeskanuje kod, zobaczysz to przy firmie."
            actions={
                letters.length > 0 ? (
                    <div className="flex flex-wrap gap-2">
                        <Button size="sm" disabled={!ids.length} asChild={ids.length > 0}>
                            {ids.length > 0 ? (
                                <a href={`/leads/letters?${query}`} target="_blank" rel="noreferrer">
                                    <Printer className="size-4" /> Otwórz PDF ({ids.length})
                                </a>
                            ) : (
                                <span>Wybierz firmy</span>
                            )}
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={!ids.length}
                            onClick={() =>
                                confirm(`Oznaczyć ${ids.length} firm jako „list wysłany”?`) &&
                                router.post('/leads/letters/sent', { ids }, { preserveScroll: true, onSuccess: () => setOff([]) })
                            }
                        >
                            <Mailbox className="size-4" /> Wysłane pocztą
                        </Button>
                    </div>
                ) : undefined
            }
        >
            {!senderAddress && (
                <p className="mb-3 rounded-md border border-[#fab219]/50 bg-[#fab219]/10 px-3 py-2 text-sm">
                    Wpisz swój adres w{' '}
                    <Link href="/admin/settings" className="underline underline-offset-2">
                        Ustawieniach agencji
                    </Link>{' '}
                    – będzie na liście jako adres nadawcy i administratora danych.
                </p>
            )}
            {letters.length === 0 ? (
                <EmptyState title="Brak firm gotowych do listu">
                    Firma musi mieć status „nowy”, adres pocztowy i zakończony audyt strony (albo nie mieć strony).
                </EmptyState>
            ) : (
                <ul className="grid gap-2">
                    {letters.map((l) => (
                        <li key={l.id}>
                            <label className="flex items-start gap-3 rounded-md border px-3 py-2 text-sm">
                                <input
                                    type="checkbox"
                                    className="mt-1"
                                    checked={!off.includes(l.id)}
                                    onChange={(e) => setOff(e.target.checked ? off.filter((x) => x !== l.id) : [...off, l.id])}
                                />
                                <span className="min-w-0 flex-1">
                                    <span className="font-medium">{l.name}</span>{' '}
                                    <span className="text-muted-foreground">{l.host ?? 'brak strony'}</span>
                                    <span className="text-muted-foreground block text-xs">{[l.address, l.hook].filter(Boolean).join(' · ')}</span>
                                </span>
                                {l.score !== null && <span className="text-muted-foreground tabular-nums">{l.score}</span>}
                            </label>
                        </li>
                    ))}
                </ul>
            )}
        </Section>
    );
}
