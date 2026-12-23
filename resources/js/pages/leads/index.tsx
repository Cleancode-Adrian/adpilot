import { CopyLink } from '@/components/adpilot/copy-link';
import { type LeadAuto, LeadAutopilot, type LeadCampaign } from '@/components/adpilot/lead-autopilot';
import { LeadLetters, type LetterLead } from '@/components/adpilot/lead-letters';
import { EmptyState, NativeSelect, Section } from '@/components/adpilot/ui';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { dateTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    ChevronDown,
    ExternalLink,
    Eye,
    FileSignature,
    Mail,
    MapPin,
    Phone,
    RefreshCw,
    ScanSearch,
    Search,
    Send,
    Sparkles,
    Star,
    Trash2,
    Upload,
    UserPlus,
} from 'lucide-react';
import { useState } from 'react';

interface Lead {
    id: number;
    name: string;
    industry: string | null;
    city: string | null;
    address: string | null;
    phone: string | null;
    email: string | null;
    website_url: string | null;
    source: string;
    maps_url: string | null;
    rating: number | null;
    reviews: number | null;
    status: string;
    score: number | null;
    hooks: string[] | null;
    message_subject: string | null;
    message_body: string | null;
    attach_report: boolean;
    notes: string | null;
    contacted_at: string | null;
    followup_at: string | null;
    report_viewed_at: string | null;
    report_views: number;
    client_id: number | null;
    tech: string | null;
    platform: string | null;
    replied_at: string | null;
    reply_excerpt: string | null;
    opted_out: boolean;
    contact_name: string | null;
    consent_at: string | null;
    contact_channel: 'email' | 'letter' | null;
    wants_contact_at: string | null;
    package: string | null;
    campaign: string | null;
    test: string | null;
    referrer: string | null;
    audit: { id: number; status: 'pending' | 'running' | 'done' | 'failed'; score: number | null; url: string | null; pdf_url: string | null } | null;
}

const short = (url: string) => url.replace(/^https?:\/\/(www\.)?/, '').replace(/\/$/, '');

/** Ocena leada: liczba + słowo (kolor tylko pomocniczo). */
function ScoreBadge({ lead }: { lead: Lead }) {
    if (lead.audit && (lead.audit.status === 'pending' || lead.audit.status === 'running')) {
        return (
            <span className="text-muted-foreground inline-flex items-center gap-1 text-xs">
                <RefreshCw className="size-3 animate-spin" /> audyt trwa
            </span>
        );
    }
    if (lead.score === null) return <span className="text-muted-foreground text-xs">bez audytu</span>;
    const [label, cls] =
        lead.score >= 70
            ? ['dużo do poprawy', 'border-[#d03b3b]/40 bg-[#d03b3b]/10 text-[#b42f2f] dark:text-[#f08080]']
            : lead.score >= 40
              ? ['sporo do poprawy', 'border-[#fab219]/50 bg-[#fab219]/15 text-[#7a5600] dark:text-[#fab219]']
              : ['niewiele do poprawy', 'text-muted-foreground'];
    return (
        <span className={cn('inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-medium', cls)}>
            <span className="tabular-nums">{lead.score}</span> {label}
        </span>
    );
}

function LeadRow({
    lead,
    statuses,
    variants,
    techs,
    aiReady,
    carePlans,
}: {
    lead: Lead;
    statuses: Record<string, string>;
    variants: Record<string, string>;
    techs: Record<string, string>;
    aiReady: boolean;
    carePlans: Record<string, string>;
}) {
    const [open, setOpen] = useState(false);
    const [subject, setSubject] = useState(lead.message_subject ?? '');
    const [body, setBody] = useState(lead.message_body ?? '');
    const [email, setEmail] = useState(lead.email ?? '');
    const [address, setAddress] = useState(lead.address ?? '');
    const [notes, setNotes] = useState(lead.notes ?? '');
    const [variant, setVariant] = useState(Object.keys(variants)[0]);
    const errors = usePage().props.errors as Record<string, string>;
    const isAdmin = !!usePage<SharedData>().props.admin;
    const [plan, setPlan] = useState(lead.tech && carePlans[lead.tech] ? lead.tech : '');
    const audited = lead.audit?.status === 'done';
    // nowy szkic (szablon albo AI) – po odpowiedzi serwera podmienia treść w edytorze
    const draft = (path: 'message' | 'reply-draft', data: Record<string, string | boolean>) =>
        router.post(`/leads/${lead.id}/${path}`, data, {
            preserveScroll: true,
            onSuccess: (page) => {
                const fresh = (page.props.leads as Lead[]).find((l) => l.id === lead.id);
                setSubject(fresh?.message_subject ?? '');
                setBody(fresh?.message_body ?? '');
            },
        });
    const patch = (data: Record<string, string | boolean | null>) =>
        router.patch(`/leads/${lead.id}`, data, { preserveScroll: true, preserveState: true });
    const post = (path: string, data: Record<string, string> = {}, onSuccess?: () => void) =>
        router.post(`/leads/${lead.id}/${path}`, data, { preserveScroll: true, onSuccess });
    const followupDue = lead.status === 'contacted' && !!lead.followup_at && new Date(lead.followup_at) <= new Date();

    return (
        <li className="rounded-lg border">
            <div className="flex flex-wrap items-start gap-3 px-3 py-2">
                <button type="button" onClick={() => setOpen(!open)} className="flex min-w-0 flex-1 items-start gap-2 text-left" aria-expanded={open}>
                    <ChevronDown className={cn('mt-1 size-4 shrink-0 opacity-50 transition', !open && '-rotate-90')} />
                    <span className="min-w-0">
                        <span className="block text-sm font-medium">{lead.name}</span>
                        <span className="text-muted-foreground block text-xs">
                            {[lead.industry, lead.city].filter(Boolean).join(' · ')}
                            {lead.website_url ? ` · ${short(lead.website_url)}` : ' · brak strony'}
                            {lead.website_url && lead.tech && ` · ${lead.platform ?? techs[lead.tech] ?? lead.tech}`}
                            {lead.rating !== null && (
                                <>
                                    {' · '}
                                    <Star className="inline size-3 align-[-1px]" /> {lead.rating.toFixed(1).replace('.', ',')} ({lead.reviews ?? 0})
                                </>
                            )}
                        </span>
                        {!!lead.hooks?.length && <span className="mt-0.5 block text-xs">{lead.hooks.join(' · ')}</span>}
                    </span>
                </button>
                <div className="flex flex-wrap items-center gap-2">
                    {lead.report_viewed_at && (
                        <span className="inline-flex items-center gap-1 rounded-full border border-[#2a78d6]/40 bg-[#2a78d6]/10 px-2 py-0.5 text-xs font-medium text-[#1f5fae] dark:text-[#7db3f0]">
                            <Eye className="size-3" /> {lead.contact_channel === 'letter' ? 'zeskanował kod z listu' : 'otworzył raport'}
                            {lead.report_views > 1 ? ` ×${lead.report_views}` : ''}
                        </span>
                    )}
                    {lead.wants_contact_at && lead.status === 'replied' && (
                        <span className="rounded-full bg-[#1f7a4d] px-2 py-0.5 text-xs font-medium text-white">
                            prosi o kontakt{lead.package ? `: ${lead.package}` : ''}
                        </span>
                    )}
                    {lead.referrer && <span className="text-xs font-medium">z polecenia: {lead.referrer}</span>}
                    {lead.consent_at && (
                        <span
                            className="inline-flex items-center gap-1 rounded-full border border-[#1f7a4d]/40 bg-[#1f7a4d]/10 px-2 py-0.5 text-xs font-medium text-[#1f7a4d] dark:text-[#6fcf9b]"
                            title={[`Zgoda na kontakt: ${dateTime(lead.consent_at)}`, lead.test, lead.campaign && `źródło: ${lead.campaign}`]
                                .filter(Boolean)
                                .join(' · ')}
                        >
                            {lead.source === 'form' ? 'sam poprosił o audyt' : 'zgoda na kontakt'}
                        </span>
                    )}
                    {lead.opted_out && <span className="text-xs font-medium text-[#b42f2f] dark:text-[#f08080]">prosi o brak kontaktu</span>}
                    {followupDue && <span className="text-xs font-medium text-[#b42f2f] dark:text-[#f08080]">czas na ponowny kontakt</span>}
                    <ScoreBadge lead={lead} />
                    {lead.status !== 'new' && <span className="text-muted-foreground text-xs">{statuses[lead.status]}</span>}
                </div>
            </div>

            {open && (
                <div className="grid gap-3 border-t px-3 py-3">
                    <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
                        {lead.website_url && (
                            <a href={lead.website_url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 underline">
                                <ExternalLink className="size-3" /> strona
                            </a>
                        )}
                        {lead.maps_url && (
                            <a href={lead.maps_url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 underline">
                                <MapPin className="size-3" /> wizytówka Google
                            </a>
                        )}
                        {lead.phone && (
                            <a href={`tel:${lead.phone.replace(/\s/g, '')}`} className="inline-flex items-center gap-1 underline">
                                <Phone className="size-3" /> {lead.phone}
                            </a>
                        )}
                        {lead.audit?.url && (
                            <a href={lead.audit.url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 underline">
                                <ScanSearch className="size-3" /> raport z audytu ({lead.audit.score}/100)
                            </a>
                        )}
                        {lead.contacted_at && (
                            <span className="text-muted-foreground">
                                {lead.contact_channel === 'letter' ? 'list wysłany' : 'wysłano'} {dateTime(lead.contacted_at)}
                            </span>
                        )}
                    </div>

                    {lead.reply_excerpt && (
                        <div className="bg-muted/50 rounded-md border px-3 py-2 text-sm">
                            <div className="text-muted-foreground mb-1 text-xs">
                                Odpowiedź firmy{lead.replied_at ? ` · ${dateTime(lead.replied_at)}` : ''} (pełna wiadomość jest w skrzynce)
                            </div>
                            <p className="whitespace-pre-wrap">{lead.reply_excerpt}</p>
                        </div>
                    )}

                    <div className="flex flex-wrap items-end gap-2">
                        {lead.website_url && (
                            <Button variant="outline" size="sm" onClick={() => post('audit')}>
                                <ScanSearch className="size-4" /> {lead.audit ? 'Powtórz audyt' : 'Audytuj stronę'}
                            </Button>
                        )}
                        <div className="grid gap-1">
                            <Label className="text-xs">Szkic wiadomości</Label>
                            <div className="flex gap-2">
                                <NativeSelect value={variant} onChange={(e) => setVariant(e.target.value)}>
                                    {Object.entries(variants).map(([k, v]) => (
                                        <option key={k} value={k}>
                                            {v}
                                        </option>
                                    ))}
                                </NativeSelect>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => (!body || confirm('Zastąpić obecną treść nowym szkicem?')) && draft('message', { variant })}
                                >
                                    Przygotuj
                                </Button>
                                {aiReady && audited && (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        title="Claude pisze wiadomość pod tę firmę na podstawie audytu (płatne zapytanie do API). Zdanie o raporcie, zdanie o rezygnacji i podpis dodaje panel."
                                        onClick={() =>
                                            (!body || confirm('Zastąpić obecną treść wiadomością napisaną przez AI?')) &&
                                            draft('message', { variant, ai: true })
                                        }
                                    >
                                        <Sparkles className="size-4" /> Napisz z AI
                                    </Button>
                                )}
                            </div>
                        </div>
                    </div>

                    <div className="grid gap-2">
                        <div className="grid gap-2 sm:grid-cols-[1fr_2fr]">
                            <Input
                                type="email"
                                value={email}
                                onChange={(e) => setEmail(e.target.value)}
                                onBlur={() => email !== (lead.email ?? '') && patch({ email: email || null })}
                                placeholder="adres e-mail firmy"
                                aria-label="Adres e-mail firmy"
                            />
                            <Input
                                value={subject}
                                onChange={(e) => setSubject(e.target.value)}
                                onBlur={() => subject !== (lead.message_subject ?? '') && patch({ message_subject: subject || null })}
                                placeholder="temat wiadomości"
                                aria-label="Temat wiadomości"
                            />
                        </div>
                        <textarea
                            value={body}
                            onChange={(e) => setBody(e.target.value)}
                            onBlur={() => body !== (lead.message_body ?? '') && patch({ message_body: body || null })}
                            rows={body ? Math.min(16, body.split('\n').length + 1) : 3}
                            placeholder="Treść pierwszej wiadomości – kliknij „Przygotuj”, a potem popraw po swojemu. Zapisuje się automatycznie."
                            className="border-input bg-background w-full rounded-md border px-3 py-2 text-sm"
                            aria-label="Treść wiadomości"
                        />
                        {(audited || lead.attach_report) && (lead.status === 'new' || lead.status === 'replied') && (
                            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                                <label className="inline-flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        checked={lead.attach_report}
                                        onChange={(e) => patch({ attach_report: e.target.checked })}
                                    />
                                    Dołącz raport PDF
                                </label>
                                {lead.audit?.pdf_url && (
                                    <a href={lead.audit.pdf_url} className="text-muted-foreground text-xs underline">
                                        pobierz i sprawdź plik
                                    </a>
                                )}
                                {!audited && <span className="text-muted-foreground text-xs">raport będzie gotowy po zakończeniu audytu</span>}
                            </div>
                        )}
                        <InputError message={errors?.send} />
                        <div className="flex flex-wrap items-center gap-2">
                            {lead.status === 'new' && (
                                <>
                                    <Button
                                        size="sm"
                                        disabled={!email || !body}
                                        onClick={() =>
                                            confirm(
                                                lead.consent_at
                                                    ? `Wysłać wiadomość do ${email}?`
                                                    : `Ta firma nie dała zgody na kontakt mailem. Mail z ofertą albo pytaniem o zgodę może być uznany za niedozwolony marketing (art. 398 PKE).\n\nWysłać mimo to do ${email}?`,
                                            ) && post('send')
                                        }
                                        title="Wysyła z poczty panelu; odpowiedź przyjdzie na Twój adres"
                                    >
                                        <Send className="size-4" /> Wyślij
                                    </Button>
                                    <Button variant="outline" size="sm" asChild>
                                        <a
                                            title={
                                                lead.attach_report
                                                    ? 'Załącznika nie da się przekazać do programu pocztowego – pobierz PDF i dodaj go ręcznie'
                                                    : undefined
                                            }
                                            href={`mailto:${email}?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(body)}`}
                                        >
                                            <Mail className="size-4" /> Otwórz w poczcie
                                        </a>
                                    </Button>
                                    <Button variant="ghost" size="sm" onClick={() => patch({ status: 'contacted' })}>
                                        Oznacz jako wysłane
                                    </Button>
                                </>
                            )}
                            {lead.status === 'contacted' && (
                                <>
                                    <Button variant="outline" size="sm" onClick={() => patch({ status: 'replied' })}>
                                        Odpowiedział
                                    </Button>
                                    <Button variant="ghost" size="sm" onClick={() => patch({ followup: 'later' })}>
                                        Przypomnij za 7 dni
                                    </Button>
                                </>
                            )}
                            {lead.status === 'replied' && !lead.opted_out && (
                                <>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            (!body || confirm('Zastąpić treść w edytorze odpowiedzią z raportem?')) && draft('reply-draft', {})
                                        }
                                    >
                                        Przygotuj odpowiedź z raportem
                                    </Button>
                                    {aiReady && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            title="Claude pisze odpowiedź z odniesieniem do tego, co napisała firma (płatne zapytanie do API)."
                                            onClick={() =>
                                                (!body || confirm('Zastąpić treść w edytorze odpowiedzią napisaną przez AI?')) &&
                                                draft('reply-draft', { ai: true })
                                            }
                                        >
                                            <Sparkles className="size-4" /> Odpowiedź z AI
                                        </Button>
                                    )}
                                    <Button
                                        size="sm"
                                        disabled={!email || !body}
                                        onClick={() => confirm(`Wysłać odpowiedź do ${email}?`) && post('reply')}
                                    >
                                        <Send className="size-4" /> Wyślij odpowiedź
                                    </Button>
                                </>
                            )}
                            {(lead.status === 'replied' || lead.status === 'contacted' || lead.status === 'won') && !lead.client_id && (
                                <span className="inline-flex items-center gap-1.5">
                                    <NativeSelect
                                        value={plan}
                                        onChange={(e) => setPlan(e.target.value)}
                                        aria-label="Plan opieki dla nowego klienta"
                                        className="h-8 text-xs"
                                    >
                                        <option value="">bez planu opieki</option>
                                        {Object.entries(carePlans).map(([k, v]) => (
                                            <option key={k} value={k}>
                                                plan: {v}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            confirm(`Utworzyć kartę klienta „${lead.name}”${plan ? ` z planem opieki „${carePlans[plan]}”` : ''}?`) &&
                                            post('convert', plan ? { plan } : {})
                                        }
                                        title="Tworzy klienta z danymi firmy, przypina audyt i – jeśli wybrano – dodaje gotowy plan opieki z checklistami"
                                    >
                                        <UserPlus className="size-4" /> Został klientem – utwórz kartę
                                    </Button>
                                </span>
                            )}
                            {isAdmin && audited && lead.status !== 'new' && lead.status !== 'lost' && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        confirm(
                                            lead.client_id
                                                ? 'Utworzyć ofertę z wyników audytu?'
                                                : 'Utworzyć ofertę z wyników audytu? Firma dostanie kartę klienta (oferta jej wymaga).',
                                        ) && post('quote')
                                    }
                                    title="Pozycje oferty biorą się z błędów w raporcie + opieka pod technologię strony. Czas i ceny poprawisz w edytorze."
                                >
                                    <FileSignature className="size-4" /> Oferta z audytu
                                </Button>
                            )}
                            {lead.client_id && (
                                <Button variant="outline" size="sm" asChild>
                                    <Link href={`/clients/${lead.client_id}`}>Karta klienta</Link>
                                </Button>
                            )}
                            {lead.status !== 'lost' && lead.status !== 'won' && (
                                <Button variant="ghost" size="sm" onClick={() => patch({ status: 'lost' })}>
                                    Odpuść
                                </Button>
                            )}
                            {(lead.status === 'lost' || lead.status === 'won') && (
                                <Button variant="ghost" size="sm" onClick={() => patch({ status: 'new' })}>
                                    Przywróć do nowych
                                </Button>
                            )}
                            {!lead.opted_out && lead.status !== 'won' && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() =>
                                        confirm('Oznaczyć, że firma nie chce kontaktu? Nie dostanie już maila ani listu.') &&
                                        patch({ opted_out: true, status: 'lost' })
                                    }
                                >
                                    Nie chce kontaktu
                                </Button>
                            )}
                            <Button
                                variant="ghost"
                                size="sm"
                                className="text-muted-foreground ml-auto hover:text-[#b42f2f]"
                                onClick={() => confirm(`Usunąć lead „${lead.name}”?`) && router.delete(`/leads/${lead.id}`, { preserveScroll: true })}
                            >
                                <Trash2 className="size-4" /> Usuń
                            </Button>
                        </div>
                    </div>

                    <Input
                        value={address}
                        onChange={(e) => setAddress(e.target.value)}
                        onBlur={() => address !== (lead.address ?? '') && patch({ address: address || null })}
                        placeholder="adres pocztowy (do listu): ulica, kod i miasto"
                        aria-label="Adres pocztowy"
                    />
                    <textarea
                        value={notes}
                        onChange={(e) => setNotes(e.target.value)}
                        onBlur={() => notes !== (lead.notes ?? '') && patch({ notes: notes || null })}
                        rows={2}
                        placeholder="Notatki (np. rozmowa telefoniczna, ustalenia) – zapisują się automatycznie"
                        className="border-input bg-background w-full rounded-md border px-3 py-2 text-sm"
                        aria-label="Notatki"
                    />
                </div>
            )}
        </li>
    );
}

export default function LeadsIndex({
    leads,
    status,
    counts,
    statuses,
    variants,
    placesReady,
    ceidgReady,
    sentToday,
    dailyLimit,
    followupsDue,
    auto,
    campaigns,
    tech,
    techs,
    techCounts,
    inboxReady,
    aiReady,
    carePlans,
    publicAudit,
    letters,
    senderAddress,
}: {
    leads: Lead[];
    status: string;
    counts: Record<string, number>;
    statuses: Record<string, string>;
    variants: Record<string, string>;
    placesReady: boolean;
    ceidgReady: boolean;
    sentToday: number;
    dailyLimit: number;
    followupsDue: number;
    auto: LeadAuto;
    campaigns: LeadCampaign[];
    tech: string | null;
    techs: Record<string, string>;
    techCounts: Record<string, number>;
    inboxReady: boolean;
    aiReady: boolean;
    carePlans: Record<string, string>;
    publicAudit: { enabled: boolean; url: string };
    letters: LetterLead[];
    senderAddress: boolean;
}) {
    const [tab, setTab] = useState<'list' | 'add' | 'letters' | 'auto'>('list');
    const search = useForm({ industry: '', city: '', pages: 1 });
    const add = useForm({ name: '', website_url: '', email: '', phone: '', industry: '', city: '' });
    const ceidg = useForm({ pkd: '', city: '', months: '', industry: '' });
    const imp = useForm<{ list: string; file: File | null; industry: string; city: string }>({ list: '', file: null, industry: '', city: '' });
    const [fileKey, setFileKey] = useState(0);
    const toAudit = leads.filter((l) => l.status === 'new' && l.website_url && !l.audit).length;
    const go = (s: string, t: string | null = tech) => router.get('/leads', t ? { status: s, tech: t } : { status: s }, { preserveScroll: true });

    return (
        <AppLayout breadcrumbs={[{ title: 'Leady', href: '/leads' }]}>
            <Head title="Leady – pozyskiwanie klientów" />
            <div className="flex flex-col gap-4 p-4">
                <div>
                    <h1 className="text-xl font-semibold">Leady – pozyskiwanie klientów</h1>
                    <p className="text-muted-foreground text-sm">
                        Najpierw odezwij się do tych, którzy sami poprosili o audyt. Do pozostałych wyślij list albo zajrzyj osobiście · maile dziś:{' '}
                        {sentToday} z {dailyLimit}
                        {followupsDue > 0 && ` · ${followupsDue} do ponownego kontaktu`}.
                    </p>
                </div>

                <div className="flex flex-wrap gap-1.5" role="tablist" aria-label="Leady">
                    {(
                        [
                            ['list', 'Firmy'],
                            ['add', 'Dodaj firmy'],
                            ['letters', `Listy${letters.length ? ` (${letters.length})` : ''}`],
                            ['auto', `Automat${auto.enabled ? ' – włączony' : ''}`],
                        ] as const
                    ).map(([k, label]) => (
                        <Button
                            key={k}
                            role="tab"
                            aria-selected={tab === k}
                            variant={tab === k ? 'default' : 'outline'}
                            size="sm"
                            onClick={() => setTab(k)}
                        >
                            {label}
                        </Button>
                    ))}
                </div>

                {tab === 'auto' && (
                    <>
                        <LeadAutopilot
                            auto={auto}
                            campaigns={campaigns}
                            variants={variants}
                            dailyLimit={dailyLimit}
                            placesReady={placesReady}
                            techs={techs}
                            inboxReady={inboxReady}
                            ceidgReady={ceidgReady}
                            aiReady={aiReady}
                        />
                    </>
                )}
                {tab === 'letters' && <LeadLetters letters={letters} senderAddress={senderAddress} />}
                {tab === 'add' && (
                    <>
                        <Section
                            title="Formularz „bezpłatny audyt strony”"
                            description="Firma sama podaje adres strony i e-mail, zaznacza zgodę na kontakt i dostaje raport mailem. U Ciebie pojawia się lead ze zgodą – bez wysyłki „na zimno”."
                        >
                            {publicAudit.enabled ? (
                                <div className="grid gap-1.5">
                                    <CopyLink url={publicAudit.url} />
                                    <p className="text-muted-foreground text-xs">
                                        Wstaw ten link na swojej stronie, w stopce maila i w wizytówce Google. Zgłoszenia mają na liście znaczek „sam
                                        poprosił o audyt”.
                                    </p>
                                </div>
                            ) : (
                                <p className="text-muted-foreground text-sm">
                                    Formularz jest wyłączony. Włączysz go w{' '}
                                    <Link href="/admin/settings" className="underline underline-offset-2">
                                        Ustawienia agencji → Automatyzacje
                                    </Link>
                                    .
                                </p>
                            )}
                        </Section>

                        <div className="grid gap-4 lg:grid-cols-2">
                            <Section
                                title="Szukaj firm w Google"
                                description="Branża + miasto, np. „kancelaria prawna” i „Poznań”. Jedna strona wyników to do 20 firm."
                            >
                                {!placesReady && (
                                    <p className="mb-3 rounded-md border border-[#fab219]/50 bg-[#fab219]/10 px-3 py-2 text-sm">
                                        Wyszukiwanie wymaga klucza Google Places API – wpisz go na serwerze w pliku <code>.env</code> jako{' '}
                                        <code>GOOGLE_PLACES_API_KEY</code>. Do tego czasu możesz dodawać firmy ręcznie.
                                    </p>
                                )}
                                <form
                                    className="grid gap-3 sm:grid-cols-[1fr_1fr_auto_auto] sm:items-end"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        search.post('/leads/search', { preserveScroll: true });
                                    }}
                                >
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="industry">Branża</Label>
                                        <Input
                                            id="industry"
                                            required
                                            value={search.data.industry}
                                            onChange={(e) => search.setData('industry', e.target.value)}
                                            placeholder="np. kancelaria prawna"
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="city">Miasto</Label>
                                        <Input
                                            id="city"
                                            required
                                            value={search.data.city}
                                            onChange={(e) => search.setData('city', e.target.value)}
                                            placeholder="np. Poznań"
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="pages">Ile firm</Label>
                                        <NativeSelect
                                            id="pages"
                                            value={search.data.pages}
                                            onChange={(e) => search.setData('pages', Number(e.target.value))}
                                        >
                                            <option value={1}>do 20</option>
                                            <option value={2}>do 40</option>
                                            <option value={3}>do 60</option>
                                        </NativeSelect>
                                    </div>
                                    <Button type="submit" disabled={search.processing || !placesReady}>
                                        <Search className="size-4" /> Szukaj
                                    </Button>
                                </form>
                                <InputError message={search.errors.industry} className="mt-2" />
                            </Section>

                            <Section title="Dodaj firmę ręcznie">
                                <form
                                    className="grid gap-3 sm:grid-cols-3 sm:items-end"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        add.post('/leads', { preserveScroll: true, onSuccess: () => add.reset() });
                                    }}
                                >
                                    <Input
                                        required
                                        value={add.data.name}
                                        onChange={(e) => add.setData('name', e.target.value)}
                                        placeholder="nazwa firmy"
                                        aria-label="Nazwa firmy"
                                    />
                                    <Input
                                        value={add.data.website_url}
                                        onChange={(e) => add.setData('website_url', e.target.value)}
                                        placeholder="strona, np. firma.pl"
                                        aria-label="Strona"
                                    />
                                    <Input
                                        type="email"
                                        value={add.data.email}
                                        onChange={(e) => add.setData('email', e.target.value)}
                                        placeholder="e-mail"
                                        aria-label="E-mail"
                                    />
                                    <Input
                                        value={add.data.industry}
                                        onChange={(e) => add.setData('industry', e.target.value)}
                                        placeholder="branża"
                                        aria-label="Branża"
                                    />
                                    <Input
                                        value={add.data.city}
                                        onChange={(e) => add.setData('city', e.target.value)}
                                        placeholder="miasto"
                                        aria-label="Miasto"
                                    />
                                    <Button type="submit" variant="outline" disabled={add.processing}>
                                        <UserPlus className="size-4" /> Dodaj
                                    </Button>
                                </form>
                                <InputError message={add.errors.website_url ?? add.errors.email} className="mt-2" />
                            </Section>
                        </div>

                        <Section
                            title="Szukaj firm w CEIDG"
                            description="Jednoosobowe działalności po kodzie PKD i mieście – także tylko nowo założone. Jedno wyszukiwanie sprawdza do 50 firm; e-mail, telefon i stronę system bierze z wpisu, jeśli firma je podała."
                        >
                            {!ceidgReady && (
                                <p className="mb-3 rounded-md border border-[#fab219]/50 bg-[#fab219]/10 px-3 py-2 text-sm">
                                    Wyszukiwanie wymaga bezpłatnego tokenu Hurtowni danych CEIDG (dane.biznes.gov.pl) – wpisz go na serwerze w pliku{' '}
                                    <code>.env</code> jako <code>CEIDG_API_TOKEN</code>.
                                </p>
                            )}
                            <form
                                className="grid gap-3 sm:grid-cols-[1fr_1fr_1fr_1fr_auto] sm:items-end"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    ceidg.post('/leads/ceidg', { preserveScroll: true });
                                }}
                            >
                                <div className="grid gap-1.5">
                                    <Label htmlFor="ceidg_pkd">Kod PKD</Label>
                                    <Input
                                        id="ceidg_pkd"
                                        required
                                        value={ceidg.data.pkd}
                                        onChange={(e) => ceidg.setData('pkd', e.target.value)}
                                        placeholder="np. 43.32.Z, 43.39.Z"
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="ceidg_city">Miasto</Label>
                                    <Input id="ceidg_city" required value={ceidg.data.city} onChange={(e) => ceidg.setData('city', e.target.value)} />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="ceidg_months">Firmy</Label>
                                    <NativeSelect
                                        id="ceidg_months"
                                        value={ceidg.data.months}
                                        onChange={(e) => ceidg.setData('months', e.target.value)}
                                    >
                                        <option value="">wszystkie aktywne</option>
                                        <option value="3">założone w ostatnich 3 mies.</option>
                                        <option value="6">założone w ostatnich 6 mies.</option>
                                        <option value="12">założone w ostatnim roku</option>
                                    </NativeSelect>
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="ceidg_industry">Branża (opis)</Label>
                                    <Input
                                        id="ceidg_industry"
                                        value={ceidg.data.industry}
                                        onChange={(e) => ceidg.setData('industry', e.target.value)}
                                        placeholder="np. stolarz"
                                    />
                                </div>
                                <Button type="submit" disabled={ceidg.processing || !ceidgReady}>
                                    <Search className="size-4" /> Szukaj
                                </Button>
                            </form>
                            <InputError message={ceidg.errors.pkd} className="mt-2" />
                        </Section>

                        <Section
                            title="Import listy firm"
                            description="Wklej listę (jedna firma w linii) albo wybierz plik CSV / TXT. W linii może być adres strony, e-mail, telefon i nazwa – w dowolnej kolejności. Komórki skopiowane z Excela też działają."
                        >
                            <form
                                className="grid gap-3"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    imp.post('/leads/import', {
                                        preserveScroll: true,
                                        onSuccess: () => {
                                            imp.reset();
                                            setFileKey((k) => k + 1);
                                        },
                                    });
                                }}
                            >
                                <textarea
                                    value={imp.data.list}
                                    onChange={(e) => imp.setData('list', e.target.value)}
                                    rows={4}
                                    placeholder={'firma-a.pl\nFirma B; firma-b.pl; biuro@firma-b.pl; 61 111 22 33'}
                                    className="border-input bg-background w-full rounded-md border px-3 py-2 font-mono text-sm"
                                    aria-label="Lista firm do importu"
                                />
                                <div className="grid gap-3 sm:grid-cols-[2fr_1fr_1fr_auto] sm:items-end">
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="import_file">albo plik CSV / TXT (do 1 MB)</Label>
                                        <Input
                                            key={fileKey}
                                            id="import_file"
                                            type="file"
                                            accept=".csv,.txt"
                                            onChange={(e) => imp.setData('file', e.target.files?.[0] ?? null)}
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="import_industry">Branża (wspólna)</Label>
                                        <Input
                                            id="import_industry"
                                            value={imp.data.industry}
                                            onChange={(e) => imp.setData('industry', e.target.value)}
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="import_city">Miasto (wspólne)</Label>
                                        <Input id="import_city" value={imp.data.city} onChange={(e) => imp.setData('city', e.target.value)} />
                                    </div>
                                    <Button type="submit" variant="outline" disabled={imp.processing || (!imp.data.list.trim() && !imp.data.file)}>
                                        <Upload className="size-4" /> Importuj
                                    </Button>
                                </div>
                                <InputError message={imp.errors.list ?? imp.errors.file} />
                            </form>
                        </Section>
                    </>
                )}
                {tab === 'list' && (
                    <Section
                        title="Firmy"
                        description="Na górze firmy, które otworzyły raport, potem te z największą liczbą rzeczy do poprawy."
                        actions={
                            toAudit > 0 ? (
                                <Button variant="outline" size="sm" onClick={() => router.post('/leads/audit-all', {}, { preserveScroll: true })}>
                                    <ScanSearch className="size-4" /> Audytuj strony bez audytu ({toAudit})
                                </Button>
                            ) : undefined
                        }
                    >
                        <div className="mb-3 flex flex-wrap gap-1.5">
                            {[...Object.entries(statuses), ['all', 'wszystkie'] as [string, string]].map(([k, label]) => (
                                <Button key={k} variant={status === k ? 'default' : 'outline'} size="sm" onClick={() => go(k)}>
                                    {label}
                                    {k !== 'all' && counts[k] ? ` (${counts[k]})` : ''}
                                </Button>
                            ))}
                        </div>
                        {(Object.keys(techCounts).length > 0 || tech) && (
                            <div className="mb-3 flex flex-wrap items-center gap-1.5">
                                <span className="text-muted-foreground text-xs">Technologia strony:</span>
                                <Button variant={tech === null ? 'secondary' : 'ghost'} size="sm" className="h-7" onClick={() => go(status, null)}>
                                    wszystkie
                                </Button>
                                {Object.entries(techs)
                                    .filter(([k]) => techCounts[k] || tech === k)
                                    .map(([k, label]) => (
                                        <Button
                                            key={k}
                                            variant={tech === k ? 'secondary' : 'ghost'}
                                            size="sm"
                                            className="h-7"
                                            onClick={() => go(status, k)}
                                        >
                                            {label.replace(/ \(.*\)$/, '')} ({techCounts[k] ?? 0})
                                        </Button>
                                    ))}
                            </div>
                        )}
                        {leads.length === 0 ? (
                            <EmptyState title="Brak firm na tej liście">Dodasz je w zakładce „Dodaj firmy”.</EmptyState>
                        ) : (
                            <ul className="grid gap-2">
                                {leads.map((l) => (
                                    <LeadRow
                                        key={l.id}
                                        lead={l}
                                        statuses={statuses}
                                        variants={variants}
                                        techs={techs}
                                        aiReady={aiReady}
                                        carePlans={carePlans}
                                    />
                                ))}
                            </ul>
                        )}
                    </Section>
                )}
            </div>
        </AppLayout>
    );
}
