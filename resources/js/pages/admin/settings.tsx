import { NativeSelect, Section } from '@/components/adpilot/ui';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { type Brand } from '@/types';
import { Head, useForm } from '@inertiajs/react';

interface Automation {
    care_auto_check: boolean;
    requests_from_mail: boolean;
    weekly_summary: boolean;
    inbox_ready: boolean;
    public_audit: boolean;
    public_audit_url: string;
    client_audits: boolean;
    visual_check: boolean;
    visual_threshold: number;
    visual_ready: boolean;
}

/** Włączniki automatyzacji – każda domyślnie wyłączona, zapis od razu po kliknięciu. */
function AutomationSection({ automation }: { automation: Automation }) {
    const form = useForm({
        care_auto_check: automation.care_auto_check,
        requests_from_mail: automation.requests_from_mail,
        weekly_summary: automation.weekly_summary,
        public_audit: automation.public_audit,
        client_audits: automation.client_audits,
        visual_check: automation.visual_check,
    });
    type Key = 'care_auto_check' | 'requests_from_mail' | 'weekly_summary' | 'public_audit' | 'client_audits' | 'visual_check';
    const toggle = (key: Key, value: boolean) => {
        form.setData(key, value);
        form.transform((d) => ({ ...d, [key]: value }));
        form.post('/admin/automation', { preserveScroll: true });
    };
    const row = (key: Key, title: string, text: string) => (
        <label className="flex items-start gap-3">
            <input
                type="checkbox"
                className="mt-1 size-4"
                checked={form.data[key]}
                disabled={form.processing}
                onChange={(e) => toggle(key, e.target.checked)}
            />
            <span>
                <span className="block text-sm font-medium">{title}</span>
                <span className="text-muted-foreground block text-sm">{text}</span>
            </span>
        </label>
    );
    return (
        <div className="max-w-3xl px-4 pb-4">
            <Section title="Automatyzacje" description="Każdą można włączyć osobno. Raport z prac na koniec miesiąca ustawia się w karcie klienta.">
                <div className="grid gap-4">
                    {row(
                        'care_auto_check',
                        'Automatyczne kontrole w checklistach',
                        'Codziennie o 7:00 system sam sprawdza w dzisiejszych zadaniach to, co widać z zewnątrz: czy strony odpowiadają, certyfikat SSL, mapę strony, czas odpowiedzi. Punktów ocenionych ręcznie nie rusza.',
                    )}
                    {row(
                        'requests_from_mail',
                        'Zgłoszenia z maila',
                        `Wiadomość z adresu kontaktowego klienta, która przyjdzie na skrzynkę firmową, staje się zadaniem u tego klienta. Tylko wiadomości otrzymane po włączeniu.${automation.inbox_ready ? '' : ' Wymaga ustawionego odczytu skrzynki (LEADS_IMAP_HOST w pliku .env).'}`,
                    )}
                    {row(
                        'weekly_summary',
                        'Podsumowanie tygodnia',
                        'W poniedziałek o 7:30 e-mail do administratorów: czas pracy na klientów, zaległe zadania, leady, faktury w tym tygodniu.',
                    )}
                    {row(
                        'public_audit',
                        'Formularz „bezpłatny audyt strony” i testy',
                        `Publiczna strona ${automation.public_audit_url} i testy z zakładki Testy i polecenia: firma podaje adres i e-mail, zaznacza zgodę na kontakt, dostaje raport mailem, a u Ciebie pojawia się lead ze zgodą. Najwyżej 30 zgłoszeń dziennie, audyt bez przeglądu AI.`,
                    )}
                    {row(
                        'client_audits',
                        'Audyt stron klientów co miesiąc',
                        'Trzeciego dnia miesiąca w nocy audyt (bez AI) stron klientów, które nie mają wyniku z ostatnich 3 miesięcy. Wyniki zamieniają się w propozycje w zakładce Okazje u klientów.',
                    )}
                    {row(
                        'visual_check',
                        'Kontrola wyglądu stron',
                        `Codziennie o 6:30 zrzut strony głównej (i podstron wskazanych w zakładce Strona) u klientów z opieką i porównanie z zaakceptowanym wzorem. Zmiana powyżej ${automation.visual_threshold}% obrazu trafia na „Dziś” i mailem.${automation.visual_ready ? '' : ' Wymaga Chrome na serwerze i BROWSER_CHECK=true w pliku .env – bez tego nic się nie wykona.'}`,
                    )}
                </div>
            </Section>
        </div>
    );
}

export default function AgencySettings({
    settings,
    brand,
    automation,
}: {
    settings: Record<string, string | null>;
    brand: Brand;
    automation: Automation;
}) {
    const form = useForm({
        agency_name: brand.name ?? '',
        agency_sign_name: settings.agency_sign_name ?? '',
        agency_address: settings.agency_address ?? '',
        agency_email: settings.agency_email ?? brand.email ?? '',
        agency_phone: settings.agency_phone ?? '',
        agency_website: settings.agency_website ?? '',
        brand_color: brand.color ?? '#2a78d6',
        report_footer: settings.report_footer ?? '',
        vat_rate: settings.vat_rate ?? 'zw',
        target_hourly_rate: settings.target_hourly_rate ?? '',
        logo: null as File | null,
        remove_logo: false as boolean,
    });

    const field = (name: 'agency_name' | 'agency_sign_name' | 'agency_address' | 'agency_email' | 'agency_phone' | 'agency_website', label: string, placeholder = '') => (
        <div className="grid gap-1.5">
            <Label htmlFor={name}>{label}</Label>
            <Input id={name} value={form.data[name]} placeholder={placeholder} onChange={(e) => form.setData(name, e.target.value)} />
            <InputError message={form.errors[name]} />
        </div>
    );

    return (
        <AppLayout breadcrumbs={[{ title: 'Ustawienia agencji', href: '/admin/settings' }]}>
            <Head title="Ustawienia agencji" />
            <form
                className="flex max-w-3xl flex-col gap-4 p-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/admin/settings', { forceFormData: true, preserveScroll: true });
                }}
            >
                <div>
                    <h1 className="text-xl font-semibold">Ustawienia agencji</h1>
                    <p className="text-muted-foreground text-sm">
                        Nazwa, logo i dane kontaktowe – widoczne w panelu, raportach dla klientów i e-mailach.
                    </p>
                </div>

                <Section title="Dane agencji">
                    <div className="grid gap-4 sm:grid-cols-2">
                        {field('agency_name', 'Nazwa agencji', 'np. CleanCode AS')}
                        {field('agency_sign_name', 'Nazwa w podpisie maili do firm', 'puste = nazwa agencji')}
                        {field('agency_email', 'E-mail kontaktowy', 'biuro@twojadomena.pl')}
                        {field('agency_phone', 'Telefon')}
                        {field('agency_website', 'Strona www', 'https://…')}
                        {field('agency_address', 'Adres (nadawca na listach)', 'ulica, kod i miasto')}
                    </div>
                </Section>

                <Section title="Wygląd raportów">
                    <div className="grid gap-4">
                        <div className="flex flex-wrap items-center gap-4">
                            {brand.logo_url && !form.data.remove_logo ? (
                                <img src={brand.logo_url} alt="Logo" className="h-12 max-w-48 rounded border object-contain p-1" />
                            ) : (
                                <div className="text-muted-foreground flex h-12 w-32 items-center justify-center rounded border border-dashed text-xs">
                                    brak logo
                                </div>
                            )}
                            <div className="grid gap-1.5">
                                <Label htmlFor="logo">Logo (PNG/JPG/WebP, maks. 2 MB)</Label>
                                <Input
                                    id="logo"
                                    type="file"
                                    accept="image/png,image/jpeg,image/webp"
                                    onChange={(e) => form.setData('logo', e.target.files?.[0] ?? null)}
                                />
                                <InputError message={form.errors.logo} />
                            </div>
                            {brand.logo_url && (
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        checked={form.data.remove_logo}
                                        onChange={(e) => form.setData('remove_logo', e.target.checked)}
                                    />{' '}
                                    Usuń logo
                                </label>
                            )}
                        </div>
                        <div className="flex items-end gap-3">
                            <div className="grid gap-1.5">
                                <Label htmlFor="brand_color">Kolor marki</Label>
                                <input
                                    id="brand_color"
                                    type="color"
                                    value={form.data.brand_color}
                                    onChange={(e) => form.setData('brand_color', e.target.value)}
                                    className="h-9 w-16 rounded border"
                                />
                            </div>
                            <span className="text-muted-foreground pb-2 text-sm">przyciski i akcenty w raporcie dla klienta</span>
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="report_footer">Stopka raportu</Label>
                            <textarea
                                id="report_footer"
                                rows={2}
                                value={form.data.report_footer}
                                onChange={(e) => form.setData('report_footer', e.target.value)}
                                className="border-input bg-background rounded-md border px-3 py-2 text-sm"
                                placeholder="np. W razie pytań jesteśmy do dyspozycji – zadzwoń lub odpisz na maila."
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="vat_rate">VAT</Label>
                            <NativeSelect id="vat_rate" value={form.data.vat_rate} onChange={(e) => form.setData('vat_rate', e.target.value)}>
                                <option value="zw">Nie jestem płatnikiem VAT – jedna kwota</option>
                                <option value="23">23%</option>
                                <option value="8">8%</option>
                                <option value="5">5%</option>
                                <option value="0">0%</option>
                            </NativeSelect>
                            <p className="text-muted-foreground text-xs">
                                Bez VAT panel, oferty i rozliczenia pokazują jedną kwotę (bez netto/brutto). Ze stawką VAT – kwoty netto z brutto
                                obok, oferty doliczają VAT.
                            </p>
                            <InputError message={form.errors.vat_rate} />
                        </div>
                    </div>
                </Section>

                <Section title="Rentowność" description="Klienci, u których realna stawka za godzinę jest niższa, są oznaczeni na czerwono.">
                    <div className="grid max-w-xs gap-1.5">
                        <Label htmlFor="target_hourly_rate">Docelowa stawka za godzinę (zł)</Label>
                        <Input
                            id="target_hourly_rate"
                            type="number"
                            min={0}
                            step="1"
                            value={form.data.target_hourly_rate}
                            placeholder="np. 150"
                            onChange={(e) => form.setData('target_hourly_rate', e.target.value)}
                        />
                        <InputError message={form.errors.target_hourly_rate} />
                    </div>
                </Section>

                <div>
                    <Button type="submit" disabled={form.processing}>
                        Zapisz ustawienia
                    </Button>
                </div>
            </form>
            <AutomationSection automation={automation} />
        </AppLayout>
    );
}
