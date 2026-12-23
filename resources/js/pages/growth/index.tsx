import { CopyLink } from '@/components/adpilot/copy-link';
import { NativeSelect, Section, StatTile } from '@/components/adpilot/ui';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { Head, Link, useForm } from '@inertiajs/react';
import { Check, Copy, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';

interface Test {
    slug: string;
    short: string;
    title: string;
    post: string;
    url: string;
}

type Package = { name: string; text: string; price: number | string; monthly: boolean; active: boolean };

const SOURCES: Record<string, string> = {
    facebook: 'Facebook',
    wizytowka: 'Wizytówka Google',
    stopka: 'Stopka maila',
    strona: 'Twoja strona',
    ulotka: 'Ulotka',
};

function CopyText({ text }: { text: string }) {
    const [done, setDone] = useState(false);
    return (
        <Button
            variant="outline"
            size="sm"
            onClick={async () => {
                await navigator.clipboard.writeText(text);
                setDone(true);
                setTimeout(() => setDone(false), 2000);
            }}
        >
            {done ? <Check className="size-4" /> : <Copy className="size-4" />} {done ? 'Skopiowano' : 'Kopiuj post z linkiem'}
        </Button>
    );
}

export default function Growth({
    enabled,
    free_url,
    tests,
    by_test,
    by_campaign,
    stats,
    packages,
    referral_text,
    referrers,
}: {
    enabled: boolean;
    free_url: string;
    tests: Test[];
    by_test: Record<string, number>;
    by_campaign: Record<string, number>;
    stats: { forms: number; contacts: number; letters: number; letters_opened: number; referrals: number };
    packages: Package[];
    referral_text: string | null;
    referrers: { id: number; name: string; url: string }[];
}) {
    const [source, setSource] = useState('facebook');
    const pack = useForm<{ packages: Package[] }>({ packages });
    const ref = useForm({ referral_text: referral_text ?? '' });
    const link = (url: string) => `${url}?z=${source}`;
    const setPack = (i: number, patch: Partial<Package>) =>
        pack.setData(
            'packages',
            pack.data.packages.map((p, n) => (n === i ? { ...p, ...patch } : p)),
        );
    const packErrors = Object.values(pack.errors as Record<string, string>);
    const campaigns = Object.entries(by_campaign).filter(([k]) => k);

    return (
        <AppLayout breadcrumbs={[{ title: 'Testy i polecenia', href: '/growth' }]}>
            <Head title="Testy i polecenia" />
            <div className="flex max-w-5xl flex-col gap-4 p-4">
                <div>
                    <h1 className="text-xl font-semibold">Testy i polecenia</h1>
                    <p className="text-muted-foreground text-sm">
                        Firma sama sprawdza swoją stronę, zostawia kontakt i zgodę. Ty dzwonisz do kogoś, kto już wie, co ma do poprawy.
                    </p>
                </div>

                {!enabled && (
                    <p className="rounded-md border border-[#fab219]/50 bg-[#fab219]/10 px-3 py-2 text-sm">
                        Testy są wyłączone, więc linki jeszcze nie działają. Włącz „Formularz bezpłatny audyt strony i testy” w{' '}
                        <Link href="/admin/settings" className="underline underline-offset-2">
                            Ustawieniach agencji
                        </Link>
                        .
                    </p>
                )}

                <div className="grid gap-3 sm:grid-cols-4">
                    <StatTile label="Sprawdzone strony (30 dni)" value={String(stats.forms)} />
                    <StatTile label="Prośby o kontakt (30 dni)" value={String(stats.contacts)} />
                    <StatTile label="Listy: wysłane / obejrzane" value={`${stats.letters} / ${stats.letters_opened}`} />
                    <StatTile label="Firmy z polecenia" value={String(stats.referrals)} />
                </div>

                <Section
                    title="Testy do udostępnienia"
                    description="Każdy test to osobna strona z jednym pytaniem. Publikuj w grupach firmowych tylko tam, gdzie regulamin na to pozwala."
                    actions={
                        <label className="flex items-center gap-2 text-sm">
                            Gdzie wstawiasz link?
                            <NativeSelect value={source} onChange={(e) => setSource(e.target.value)}>
                                {Object.entries(SOURCES).map(([k, v]) => (
                                    <option key={k} value={k}>
                                        {v}
                                    </option>
                                ))}
                            </NativeSelect>
                        </label>
                    }
                >
                    <ul className="grid gap-4">
                        {tests.map((t) => (
                            <li key={t.slug} className="grid gap-2 border-b pb-4">
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <div className="text-sm font-medium">{t.short}</div>
                                        <div className="text-muted-foreground text-sm">
                                            „{t.title}”{by_test[t.slug] ? ` · wypełnień w 30 dni: ${by_test[t.slug]}` : ''}
                                        </div>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <CopyText text={`${t.post}\n${link(t.url)}`} />
                                        <CopyLink url={link(t.url)} />
                                    </div>
                                </div>
                                <details className="text-sm">
                                    <summary className="text-muted-foreground cursor-pointer">Pokaż treść posta</summary>
                                    <p className="bg-muted/60 mt-2 rounded-md p-3 break-words whitespace-pre-line">{`${t.post}\n${link(t.url)}`}</p>
                                </details>
                            </li>
                        ))}
                        <li className="flex flex-wrap items-center justify-between gap-2">
                            <span className="text-sm">
                                <span className="font-medium">Ogólny bezpłatny audyt</span>
                                <span className="text-muted-foreground">{by_test[''] ? ` · wypełnień w 30 dni: ${by_test['']}` : ''}</span>
                            </span>
                            <CopyLink url={link(free_url)} />
                        </li>
                    </ul>
                    {campaigns.length > 0 && (
                        <p className="text-muted-foreground mt-4 text-sm">
                            Skąd przyszły firmy (30 dni): {campaigns.map(([k, n]) => `${SOURCES[k] ?? k} ${n}`).join(' · ')}
                        </p>
                    )}
                </Section>

                <Section
                    title="Pakiety pod wynikiem testu"
                    description="Firma widzi cenę od razu i prosi o termin jednym kliknięciem. Pokazują się tylko włączone. Ceny poniżej to propozycja – zmień je na swoje, zanim je włączysz."
                >
                    <form
                        className="grid gap-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            pack.put('/growth', { preserveScroll: true });
                        }}
                    >
                        {pack.data.packages.map((p, i) => (
                            <div key={i} className="grid gap-2 rounded-md border p-3">
                                <div className="flex flex-wrap items-center gap-2">
                                    <Input
                                        className="min-w-48 flex-1"
                                        value={p.name}
                                        onChange={(e) => setPack(i, { name: e.target.value })}
                                        aria-label="Nazwa pakietu"
                                        placeholder="nazwa pakietu"
                                    />
                                    <Input
                                        className="w-28"
                                        type="number"
                                        min={0}
                                        value={p.price}
                                        onChange={(e) => setPack(i, { price: e.target.value })}
                                        aria-label="Cena w złotych"
                                    />
                                    <span className="text-sm">zł</span>
                                    <label className="flex items-center gap-1.5 text-sm">
                                        <input type="checkbox" checked={p.monthly} onChange={(e) => setPack(i, { monthly: e.target.checked })} /> co
                                        miesiąc
                                    </label>
                                    <label className="flex items-center gap-1.5 text-sm font-medium">
                                        <input type="checkbox" checked={p.active} onChange={(e) => setPack(i, { active: e.target.checked })} />{' '}
                                        pokazuj
                                    </label>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        aria-label={`Usuń pakiet ${p.name}`}
                                        onClick={() =>
                                            pack.setData(
                                                'packages',
                                                pack.data.packages.filter((_, n) => n !== i),
                                            )
                                        }
                                    >
                                        <Trash2 className="size-4" />
                                    </Button>
                                </div>
                                <Input
                                    value={p.text ?? ''}
                                    onChange={(e) => setPack(i, { text: e.target.value })}
                                    aria-label="Opis pakietu"
                                    placeholder="jedno zdanie: co firma dostaje"
                                />
                            </div>
                        ))}
                        <InputError message={packErrors[0]} />
                        <div className="flex flex-wrap gap-2">
                            <Button type="submit" size="sm" disabled={pack.processing}>
                                Zapisz pakiety
                            </Button>
                            {pack.data.packages.length < 8 && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        pack.setData('packages', [
                                            ...pack.data.packages,
                                            { name: '', text: '', price: '', monthly: false, active: false },
                                        ])
                                    }
                                >
                                    <Plus className="size-4" /> Dodaj pakiet
                                </Button>
                            )}
                        </div>
                    </form>
                </Section>

                <Section
                    title="Polecenia od klientów"
                    description="Gdy wpiszesz nagrodę, na stronie klienta pojawi się karta z jego linkiem. Firma z polecenia trafia do leadów z nazwą polecającego, a po podpisaniu dostajesz zadanie z przypomnieniem o nagrodzie."
                >
                    <form
                        className="grid gap-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            ref.put('/growth', { preserveScroll: true });
                        }}
                    >
                        <Label htmlFor="referral_text">Co dostaje polecający (puste = polecenia wyłączone)</Label>
                        <div className="flex flex-wrap gap-2">
                            <Input
                                id="referral_text"
                                className="min-w-64 flex-1"
                                maxLength={400}
                                value={ref.data.referral_text}
                                onChange={(e) => ref.setData('referral_text', e.target.value)}
                                placeholder="np. Za firmę, która zostanie naszym klientem, dostajesz 2 godziny prac na swojej stronie gratis."
                            />
                            <Button type="submit" size="sm" className="h-9" disabled={ref.processing}>
                                Zapisz
                            </Button>
                        </div>
                        <InputError message={ref.errors.referral_text} />
                    </form>
                    {referral_text && referrers.length > 0 && (
                        <details className="mt-4 text-sm">
                            <summary className="text-muted-foreground cursor-pointer">Linki polecające klientów ({referrers.length})</summary>
                            <ul className="mt-2 grid gap-1.5">
                                {referrers.map((r) => (
                                    <li key={r.id} className="flex flex-wrap items-center justify-between gap-2">
                                        {r.name}
                                        <CopyLink url={r.url} />
                                    </li>
                                ))}
                            </ul>
                        </details>
                    )}
                </Section>
            </div>
        </AppLayout>
    );
}
