import { Section } from '@/components/adpilot/ui';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { dateTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import { router, useForm } from '@inertiajs/react';
import { Camera, Check } from 'lucide-react';
import { useState } from 'react';

export interface VisualCheck {
    id: number;
    url: string;
    status: 'new' | 'ok' | 'changed' | 'error';
    diff: number | null;
    baseline_at: string | null;
    checked_at: string | null;
    changed_at: string | null;
    error: string | null;
    base: string | null;
    last: string | null;
}

export interface VisualProps {
    ready: boolean;
    enabled: boolean;
    threshold: number;
    max: number;
    extra_urls: string[];
    checks: VisualCheck[];
}

const short = (url: string) => url.replace(/^https?:\/\/(www\.)?/, '').replace(/\/$/, '');

const STATUS: Record<VisualCheck['status'], { label: string; className: string }> = {
    new: { label: 'zapisano wzór', className: 'text-muted-foreground' },
    ok: { label: 'bez zmian', className: 'text-[#1f7a4d] dark:text-[#6fcf9b]' },
    changed: { label: 'wygląd się zmienił', className: 'text-[#b42f2f] dark:text-[#f08080]' },
    error: { label: 'nie udało się sprawdzić', className: 'text-[#9a6700] dark:text-[#e0b252]' },
};

/** Kontrola wyglądu: zrzuty stron porównywane z zaakceptowanym wzorem. */
export function VisualChecks({ clientId, visual }: { clientId: number; visual: VisualProps }) {
    const form = useForm({ urls: visual.extra_urls.join('\n') });
    const [open, setOpen] = useState<number | null>(visual.checks.find((c) => c.status === 'changed')?.id ?? null);

    return (
        <Section
            title="Wygląd strony"
            description={`Codzienny zrzut strony głównej i wskazanych podstron, porównywany z zaakceptowanym wzorem. Zmiana powyżej ${visual.threshold}% obrazu to sygnał, żeby obejrzeć stronę (np. rozjechany układ po aktualizacji).`}
            actions={
                <Button
                    variant="outline"
                    size="sm"
                    disabled={!visual.ready}
                    onClick={() => router.post(`/clients/${clientId}/visual/check`, {}, { preserveScroll: true })}
                >
                    <Camera className="size-4" /> Sprawdź teraz
                </Button>
            }
        >
            <div className="grid gap-4">
                {!visual.ready && (
                    <p className="text-sm text-[#9a6700] dark:text-[#e0b252]">
                        Na tym serwerze kontrola wyglądu nie zadziała: potrzebny jest Chrome/Chromium oraz BROWSER_CHECK=true w pliku .env.
                    </p>
                )}
                {visual.ready && !visual.enabled && (
                    <p className="text-muted-foreground text-sm">
                        Codzienna kontrola jest wyłączona (Ustawienia agencji → Automatyzacje). „Sprawdź teraz” działa niezależnie.
                    </p>
                )}

                {visual.checks.length > 0 && (
                    <ul className="grid gap-2">
                        {visual.checks.map((c) => (
                            <li key={c.id} className="rounded-lg border">
                                <div className="flex flex-wrap items-center gap-3 px-3 py-2">
                                    <button type="button" className="min-w-0 flex-1 text-left" onClick={() => setOpen(open === c.id ? null : c.id)} aria-expanded={open === c.id}>
                                        <span className="block truncate text-sm font-medium">{short(c.url)}</span>
                                        <span className="text-muted-foreground block text-xs">
                                            {c.checked_at ? `sprawdzono ${dateTime(c.checked_at)}` : 'jeszcze nie sprawdzono'}
                                            {c.baseline_at && ` · wzór z ${dateTime(c.baseline_at)}`}
                                        </span>
                                    </button>
                                    <span className={cn('text-xs font-medium', STATUS[c.status].className)}>
                                        {STATUS[c.status].label}
                                        {c.diff !== null && c.status !== 'new' && c.status !== 'error' && ` · ${c.diff.toFixed(1).replace('.', ',')}%`}
                                    </span>
                                    {c.status === 'changed' && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                confirm('Obecny wygląd jest poprawny i ma zostać nowym wzorem?') &&
                                                router.post(`/visual/${c.id}/accept`, {}, { preserveScroll: true })
                                            }
                                        >
                                            <Check className="size-4" /> To poprawny wygląd
                                        </Button>
                                    )}
                                </div>
                                {c.error && c.status === 'error' && <p className="text-muted-foreground border-t px-3 py-2 text-xs">{c.error}</p>}
                                {open === c.id && (c.base || c.last) && (
                                    <div className="grid gap-3 border-t p-3 sm:grid-cols-2">
                                        {(
                                            [
                                                ['Wzór', c.base],
                                                ['Ostatni zrzut', c.last],
                                            ] as const
                                        ).map(
                                            ([label, src]) =>
                                                src && (
                                                    <figure key={label} className="grid gap-1">
                                                        <figcaption className="text-muted-foreground text-xs">{label}</figcaption>
                                                        <a href={src} target="_blank" rel="noreferrer" className="block max-h-[420px] overflow-auto rounded-md border">
                                                            <img src={src} alt={`${label}: ${short(c.url)}`} loading="lazy" className="w-full" />
                                                        </a>
                                                    </figure>
                                                ),
                                        )}
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                )}

                <form
                    className="grid gap-1.5"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(`/clients/${clientId}/visual/urls`, { preserveScroll: true });
                    }}
                >
                    <label htmlFor="visual-urls" className="text-sm font-medium">
                        Dodatkowe podstrony (strona główna jest sprawdzana zawsze)
                    </label>
                    <textarea
                        id="visual-urls"
                        rows={3}
                        value={form.data.urls}
                        onChange={(e) => form.setData('urls', e.target.value)}
                        placeholder={'/oferta\n/kontakt\n/sklep'}
                        className="border-input bg-background rounded-md border px-3 py-2 font-mono text-sm"
                    />
                    <p className="text-muted-foreground text-xs">
                        Po jednej w linii, najwyżej {visual.max - 1} – np. oferta, kontakt, koszyk. Strony z karuzelą albo często zmienianą treścią będą zgłaszać zmiany częściej.
                    </p>
                    <InputError message={form.errors.urls} />
                    <div>
                        <Button type="submit" variant="outline" size="sm" disabled={form.processing}>
                            Zapisz podstrony
                        </Button>
                    </div>
                </form>
            </div>
        </Section>
    );
}
