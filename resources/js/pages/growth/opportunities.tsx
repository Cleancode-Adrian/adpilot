import { EmptyState, Section, StatTile, useVat } from '@/components/adpilot/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { money } from '@/lib/format';
import { Head, Link, router } from '@inertiajs/react';
import { FileSignature, ScanSearch } from 'lucide-react';

interface Item {
    type: 'quote' | 'wait' | 'audit' | 'fixes' | 'billing' | 'care';
    title: string;
    text: string;
    once: number;
    monthly: number;
    url: string | null;
    audit_id: number | null;
}

interface Row {
    id: number;
    name: string;
    website_url: string | null;
    agency: string | null;
    items: Item[];
    once: number;
    monthly: number;
}

const LINK: Record<string, string> = { quote: 'Otwórz ofertę', fixes: 'Zobacz audyt', billing: 'Rozliczenia', care: 'Plan opieki' };

export default function Opportunities({
    clients,
    totals,
    to_audit,
}: {
    clients: Row[];
    totals: { once: number; monthly: number };
    to_audit: number;
}) {
    const { net: suffix } = useVat();
    return (
        <AppLayout breadcrumbs={[{ title: 'Okazje u klientów', href: '/opportunities' }]}>
            <Head title="Okazje u klientów" />
            <div className="flex flex-col gap-4 p-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-xl font-semibold">Okazje u klientów</h1>
                        <p className="text-muted-foreground max-w-3xl text-sm">
                            Co możesz dziś zaproponować ludziom, którzy już Cię znają. Zacznij od góry listy i dzwoń po kolei.
                        </p>
                    </div>
                    {to_audit > 0 && (
                        <Button size="sm" onClick={() => router.post('/opportunities/audits', {}, { preserveScroll: true })}>
                            <ScanSearch className="size-4" /> Sprawdź strony bez świeżego audytu ({to_audit})
                        </Button>
                    )}
                </div>

                <div className="grid gap-3 sm:grid-cols-3">
                    <StatTile label="Jednorazowo" value={money(totals.once) + suffix} />
                    <StatTile label="Co miesiąc" value={money(totals.monthly) + suffix} />
                    <StatTile label="Klienci na liście" value={String(clients.length)} />
                </div>
                <p className="text-muted-foreground text-xs">
                    Kwoty to szacunek: liczba uwag z audytu × Twoja stawka godzinowa i domyślne ceny opieki. Ostateczną cenę ustalasz w ofercie.
                </p>

                {clients.length === 0 ? (
                    <EmptyState title="Brak okazji">Wszyscy klienci mają świeży audyt, opiekę i komplet ofert.</EmptyState>
                ) : (
                    clients.map((c) => (
                        <Section
                            key={c.id}
                            title={c.name}
                            description={[c.website_url?.replace(/^https?:\/\/(www\.)?/, ''), c.agency && `przez agencję ${c.agency}`]
                                .filter(Boolean)
                                .join(' · ')}
                            actions={
                                <Button variant="ghost" size="sm" asChild>
                                    <Link href={`/clients/${c.id}`}>Karta klienta</Link>
                                </Button>
                            }
                        >
                            <ul className="grid gap-3">
                                {c.items.map((i, n) => (
                                    <li key={n} className="flex flex-wrap items-center gap-x-4 gap-y-2">
                                        <span className="min-w-0 flex-1 basis-64">
                                            <span className="block text-sm font-medium">{i.title}</span>
                                            <span className="text-muted-foreground block text-sm">{i.text}</span>
                                        </span>
                                        {(i.once > 0 || i.monthly > 0) && (
                                            <span className="text-sm font-medium tabular-nums">
                                                {[i.once > 0 && `ok. ${money(i.once)}`, i.monthly > 0 && `${money(i.monthly)} / mies.`]
                                                    .filter(Boolean)
                                                    .join(' + ')}
                                            </span>
                                        )}
                                        <span className="flex gap-2">
                                            {i.type === 'fixes' && i.audit_id && (
                                                <Button size="sm" onClick={() => router.post(`/audits/${i.audit_id}/quote`)}>
                                                    <FileSignature className="size-4" /> Zrób ofertę
                                                </Button>
                                            )}
                                            {i.url && (
                                                <Button variant="outline" size="sm" asChild>
                                                    <Link href={i.url}>{LINK[i.type]}</Link>
                                                </Button>
                                            )}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </Section>
                    ))
                )}
            </div>
        </AppLayout>
    );
}
