import { NativeSelect, Section } from '@/components/adpilot/ui';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { dateTime } from '@/lib/format';
import { router, useForm } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';

export interface LeadAuto {
    enabled: boolean;
    channel: 'letter' | 'email';
    variant: string;
    min_score: number;
    techs: string[];
    ai: boolean;
    from: string | null;
    dedicated_mail: boolean;
    sent_auto_today: number;
    ready: number;
    no_email: number;
}

export interface LeadCampaign {
    id: number;
    source: 'places' | 'ceidg';
    pkd: string | null;
    months: number | null;
    industry: string;
    city: string;
    active: boolean;
    last_run_at: string | null;
    found: number;
    added: number;
    last_error: string | null;
}

/** Automat: sam dobiera firmy z listy „branża + miasto”, audytuje strony i wysyła pierwsze wiadomości do dziennego limitu. */
export function LeadAutopilot({
    auto,
    campaigns,
    variants,
    dailyLimit,
    placesReady,
    techs,
    inboxReady,
    ceidgReady,
    aiReady,
}: {
    auto: LeadAuto;
    campaigns: LeadCampaign[];
    variants: Record<string, string>;
    dailyLimit: number;
    placesReady: boolean;
    techs: Record<string, string>;
    inboxReady: boolean;
    ceidgReady: boolean;
    aiReady: boolean;
}) {
    const form = useForm({
        enabled: auto.enabled,
        channel: auto.channel,
        daily_limit: dailyLimit,
        variant: auto.variant,
        min_score: auto.min_score,
        techs: auto.techs,
        ai: auto.ai,
    });
    const toggleTech = (key: string) =>
        form.setData('techs', form.data.techs.includes(key) ? form.data.techs.filter((t) => t !== key) : [...form.data.techs, key]);
    const camp = useForm({ source: 'places', industry: '', city: '', pkd: '', months: '' });
    const email = form.data.channel === 'email';
    const save = (enabled: boolean) => {
        if (
            enabled &&
            email &&
            !(auto.enabled && auto.channel === 'email') &&
            !confirm('Automat będzie wysyłał maile do firm, które nie dały zgody. W Polsce jest to niedozwolone także wobec firm. Włączyć mimo to?')
        )
            return;
        form.transform((d) => ({ ...d, enabled }));
        form.post('/leads/auto', { preserveScroll: true, onSuccess: () => form.setData('enabled', enabled) });
    };
    const blockers = [
        !placesReady && !ceidgReady && 'brak klucza Google Places API i tokenu CEIDG – automat nie dobierze nowych firm (zostaje import listy)',
        email &&
            !auto.dedicated_mail &&
            'skrzynka nadawcy nie jest ustawiona na serwerze (LEADS_MAIL_… w pliku .env) – wiadomości wyjdą z poczty panelu',
        email && !inboxReady && 'odczyt skrzynki nie jest ustawiony (LEADS_IMAP_HOST w pliku .env) – odpowiedzi i rezygnacje oznaczasz ręcznie',
        campaigns.length === 0 && 'dodaj przynajmniej jedną branżę i miasto',
    ].filter(Boolean) as string[];

    return (
        <Section
            title={`Automat ${auto.enabled ? '– włączony' : '– wyłączony'}`}
            description="W dni robocze między 9:00 a 15:30 co godzinę: dobiera firmy, audytuje ich strony i odkłada je do zakładki Listy. Maile wysyła tylko wtedy, gdy wybierzesz to poniżej."
            actions={
                <Button variant={auto.enabled ? 'outline' : 'default'} size="sm" disabled={form.processing} onClick={() => save(!auto.enabled)}>
                    {auto.enabled ? 'Wyłącz automat' : 'Włącz automat'}
                </Button>
            }
        >
            <div className="grid gap-4 lg:grid-cols-2">
                <div className="grid content-start gap-3">
                    <div className="grid gap-1.5">
                        <Label htmlFor="channel">Co robi z gotowymi firmami</Label>
                        <NativeSelect
                            id="channel"
                            value={form.data.channel}
                            onChange={(e) => form.setData('channel', e.target.value as LeadAuto['channel'])}
                        >
                            <option value="letter">przygotowuje listy papierowe (nic nie wysyła)</option>
                            <option value="email">wysyła maile</option>
                        </NativeSelect>
                        {email && (
                            <p className="rounded-md border border-[#b42f2f]/40 bg-[#b42f2f]/10 px-3 py-2 text-sm">
                                Mail marketingowy bez wcześniejszej zgody łamie art. 398 Prawa komunikacji elektronicznej, także gdy piszesz do firmy
                                i tylko pytasz o zgodę. Grozi za to kara, a skargi psują dostarczalność Twoich zwykłych maili.
                            </p>
                        )}
                    </div>
                    <div className="grid gap-3 sm:grid-cols-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="daily_limit">{email ? 'Wiadomości dziennie' : 'Firm dziennie'}</Label>
                            <Input
                                id="daily_limit"
                                type="number"
                                min={1}
                                max={40}
                                value={form.data.daily_limit}
                                onChange={(e) => form.setData('daily_limit', Number(e.target.value))}
                            />
                        </div>
                        {email && (
                            <div className="grid min-w-0 gap-1.5 sm:col-span-3">
                                <Label htmlFor="variant">Treść</Label>
                                <NativeSelect id="variant" value={form.data.variant} onChange={(e) => form.setData('variant', e.target.value)}>
                                    {Object.entries(variants).map(([k, v]) => (
                                        <option key={k} value={k}>
                                            {v}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </div>
                        )}
                        <div className="grid gap-1.5">
                            <Label htmlFor="min_score">Min. ocena leada</Label>
                            <Input
                                id="min_score"
                                type="number"
                                min={0}
                                max={100}
                                value={form.data.min_score}
                                onChange={(e) => form.setData('min_score', Number(e.target.value))}
                            />
                        </div>
                    </div>
                    <fieldset className="grid gap-1.5">
                        <legend className="mb-1.5 text-sm font-medium">Pisz tylko do wybranych grup (technologia strony)</legend>
                        <div className="flex flex-wrap gap-x-4 gap-y-1.5">
                            {Object.entries(techs).map(([k, label]) => (
                                <label key={k} className="inline-flex items-center gap-1.5 text-sm">
                                    <input type="checkbox" checked={form.data.techs.includes(k)} onChange={() => toggleTech(k)} />
                                    {label}
                                </label>
                            ))}
                        </div>
                        <p className="text-muted-foreground text-xs">Nic nie zaznaczone = wszystkie firmy, niezależnie od technologii.</p>
                    </fieldset>
                    {aiReady && (
                        <label className="inline-flex items-start gap-2 text-sm">
                            <input type="checkbox" className="mt-1" checked={form.data.ai} onChange={(e) => form.setData('ai', e.target.checked)} />
                            <span>
                                Wiadomości automatu pisze AI (Claude)
                                <span className="text-muted-foreground block text-xs">
                                    Każda wiadomość to jedno płatne zapytanie do API. Gdy AI nie odpowie albo firma nie ma audytu, idzie zwykły
                                    szablon.
                                </span>
                            </span>
                        </label>
                    )}
                    <InputError message={form.errors.daily_limit ?? form.errors.min_score} />
                    <div>
                        <Button variant="outline" size="sm" disabled={form.processing} onClick={() => save(auto.enabled)}>
                            Zapisz ustawienia
                        </Button>
                    </div>
                    <p className="text-muted-foreground text-xs">
                        Nadawca: <strong>{auto.from ?? 'nie ustawiono'}</strong> · dziś automat wysłał {auto.sent_auto_today} · gotowe do wysyłki:{' '}
                        {auto.ready} · bez adresu e-mail (do kontaktu ręcznego): {auto.no_email} · odpowiedzi ze skrzynki:{' '}
                        {inboxReady ? 'czytane co 30 minut' : 'nie czytane'}
                    </p>
                    {blockers.length > 0 && (
                        <ul className="rounded-md border border-[#fab219]/50 bg-[#fab219]/10 px-3 py-2 text-sm">
                            {blockers.map((b) => (
                                <li key={b}>• {b}</li>
                            ))}
                        </ul>
                    )}
                </div>

                <div className="grid content-start gap-2">
                    <Label>Branże i miasta dla automatu</Label>
                    {campaigns.length > 0 && (
                        <ul className="grid gap-1.5">
                            {campaigns.map((c) => (
                                <li key={c.id} className="flex items-center gap-2 rounded-md border px-3 py-1.5 text-sm">
                                    <span className="min-w-0 flex-1">
                                        <span className="font-medium">{c.industry}</span> · {c.city}
                                        <span className="text-muted-foreground">
                                            {' '}
                                            · {c.source === 'ceidg' ? `CEIDG, PKD ${c.pkd}${c.months ? `, nowe z ${c.months} mies.` : ''}` : 'Google'}
                                        </span>
                                        <span className="text-muted-foreground block text-xs">
                                            {c.last_error
                                                ? `błąd: ${c.last_error}`
                                                : c.last_run_at
                                                  ? `szukano ${dateTime(c.last_run_at)} · znaleziono ${c.found}, dodano ${c.added}`
                                                  : 'czeka na pierwsze wyszukiwanie'}
                                        </span>
                                    </span>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        aria-label={`Usuń ${c.industry} ${c.city}`}
                                        onClick={() => router.delete(`/leads/campaigns/${c.id}`, { preserveScroll: true })}
                                    >
                                        <Trash2 className="size-4" />
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                    <form
                        className="grid gap-2 sm:grid-cols-[auto_1fr_1fr_auto]"
                        onSubmit={(e) => {
                            e.preventDefault();
                            camp.post('/leads/campaigns', { preserveScroll: true, onSuccess: () => camp.reset() });
                        }}
                    >
                        <NativeSelect value={camp.data.source} onChange={(e) => camp.setData('source', e.target.value)} aria-label="Źródło firm">
                            <option value="places">Google</option>
                            <option value="ceidg">CEIDG</option>
                        </NativeSelect>
                        <Input
                            required
                            value={camp.data.industry}
                            onChange={(e) => camp.setData('industry', e.target.value)}
                            placeholder="branża, np. gabinet stomatologiczny"
                            aria-label="Branża dla automatu"
                        />
                        <Input
                            required
                            value={camp.data.city}
                            onChange={(e) => camp.setData('city', e.target.value)}
                            placeholder="miasto"
                            aria-label="Miasto dla automatu"
                        />
                        <Button type="submit" variant="outline" disabled={camp.processing}>
                            Dodaj
                        </Button>
                        {camp.data.source === 'ceidg' && (
                            <>
                                <Input
                                    required
                                    className="sm:col-span-2"
                                    value={camp.data.pkd}
                                    onChange={(e) => camp.setData('pkd', e.target.value)}
                                    placeholder="kod PKD, np. 43.32.Z"
                                    aria-label="Kod PKD dla automatu"
                                />
                                <NativeSelect
                                    className="sm:col-span-2"
                                    value={camp.data.months}
                                    onChange={(e) => camp.setData('months', e.target.value)}
                                    aria-label="Wiek firm dla automatu"
                                >
                                    <option value="">wszystkie aktywne firmy</option>
                                    <option value="3">założone w ostatnich 3 miesiącach</option>
                                    <option value="6">założone w ostatnich 6 miesiącach</option>
                                    <option value="12">założone w ostatnim roku</option>
                                </NativeSelect>
                            </>
                        )}
                    </form>
                    <InputError message={camp.errors.pkd ?? camp.errors.industry} />
                </div>
            </div>
        </Section>
    );
}
