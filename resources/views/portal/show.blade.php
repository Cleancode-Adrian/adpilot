<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="referrer" content="no-referrer">
    <title>{{ $client->name }} – stan strony</title>
    <style>
        :root { --surface: #fcfcfb; --card: #ffffff; --ink: #0b0b0b; --ink2: #52514e; --muted: #8a8984; --line: #e6e5e0; --brand: {{ $brand['color'] }}; --ok: #1f7a4d; --warn: #9a6700; --bad: #b42f2f; }
        * { box-sizing: border-box; }
        body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--ink); background: var(--surface); margin: 0; font-size: 15px; line-height: 1.55; }
        .wrap { max-width: 760px; margin: 0 auto; padding: 32px 20px 60px; }
        h1 { font-size: 26px; margin: 0 0 2px; } h2 { font-size: 16px; margin: 0 0 10px; }
        .muted { color: var(--muted); } .ink2 { color: var(--ink2); } .small { font-size: 13px; }
        .logo { max-height: 44px; max-width: 200px; margin-bottom: 10px; }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 18px 20px; margin-top: 16px; }
        .head { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; flex-wrap: wrap; }
        .btn { display: inline-block; padding: 10px 18px; border-radius: 8px; background: var(--brand); color: #fff; text-decoration: none; font-weight: 600; }
        .stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
        @media (max-width: 560px) { .stats { grid-template-columns: 1fr; } }
        .stat { border: 1px solid var(--line); border-radius: 10px; padding: 12px 14px; }
        .stat b { display: block; font-size: 19px; }
        .ok { color: var(--ok); } .warn { color: var(--warn); } .bad { color: var(--bad); }
        ul.list { list-style: none; margin: 0; padding: 0; }
        ul.list li { display: flex; justify-content: space-between; gap: 14px; padding: 8px 0; border-top: 1px solid var(--line); }
        ul.list li:first-child { border-top: 0; }
        ul.list .when { color: var(--muted); white-space: nowrap; font-size: 13px; }
        .tag { display: inline-block; font-size: 12px; border-radius: 99px; padding: 1px 9px; border: 1px solid var(--line); white-space: nowrap; }
        a { color: var(--brand); }
        .foot { margin-top: 28px; font-size: 13px; }
    </style>
</head>
<body>
@php $d = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d.m.Y') : '–'; @endphp
<div class="wrap">
    @if($brand['logo_url'])
        <img class="logo" src="{{ $brand['logo_url'] }}" alt="{{ $brand['name'] }}">
    @endif
    <div class="head">
        <div>
            <div class="muted">{{ $brand['name'] }} · opieka nad stroną</div>
            <h1>{{ $client->name }}</h1>
            <div class="ink2">{{ preg_replace('#^https?://#', '', $client->website_url) }}</div>
        </div>
        <a class="btn" href="{{ $request_url }}">Zgłoś zmianę lub problem</a>
    </div>

    @if($site)
        <div class="card">
            <h2>Stan strony</h2>
            <div class="stats">
                <div class="stat">
                    <span class="muted small">Dostępność teraz</span>
                    @if($site['status'] === 'down')
                        <b class="bad">Nie działa</b><span class="small ink2">od {{ $site['down_since']?->format('d.m H:i') }} – pracujemy nad tym</span>
                    @elseif($site['status'] === 'up')
                        <b class="ok">Działa</b><span class="small ink2">sprawdzono {{ $site['checked_at']?->format('d.m H:i') }}</span>
                    @else
                        <b>–</b><span class="small ink2">pierwsze sprawdzenie w toku</span>
                    @endif
                </div>
                <div class="stat">
                    <span class="muted small">Dostępność z 30 dni</span>
                    <b>{{ $site['uptime'] !== null ? number_format($site['uptime'], 2, ',', '').'%' : '–' }}</b>
                    <span class="small ink2">sprawdzamy co 5 minut</span>
                </div>
                <div class="stat">
                    <span class="muted small">Certyfikat SSL</span>
                    @if($site['ssl_days'] === null)
                        <b>–</b>
                    @elseif($site['ssl_days'] < 0)
                        <b class="bad">Wygasł</b>
                    @else
                        <b class="{{ $site['ssl_days'] <= 14 ? 'warn' : 'ok' }}">Ważny</b><span class="small ink2">do {{ $site['ssl_until']?->format('d.m.Y') }}</span>
                    @endif
                </div>
            </div>
        </div>
    @endif

    <div class="card">
        <h2>Twoje zgłoszenia</h2>
        @if($requests->isEmpty())
            <div class="ink2">Brak zgłoszeń z ostatnich 6 miesięcy. Jeśli coś trzeba zmienić na stronie – użyj przycisku na górze.</div>
        @else
            <ul class="list">
                @foreach($requests as $r)
                    <li>
                        <span>{{ $r['title'] }}<br><span class="muted small">zgłoszono {{ $d($r['created_at']) }}</span></span>
                        <span>
                            @if($r['status'] === 'done')
                                <span class="tag ok">wykonane {{ $d($r['done_at']) }}</span>
                            @elseif($r['status'] === 'skipped')
                                <span class="tag">zamknięte</span>
                            @else
                                <span class="tag warn">w realizacji · termin {{ $d($r['due_date']) }}</span>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    <div class="card">
        <h2>Ostatnio wykonane prace</h2>
        @if($done->isEmpty())
            <div class="ink2">W ostatnich 60 dniach nie było jeszcze zakończonych prac.</div>
        @else
            <ul class="list">
                @foreach($done as $t)
                    <li><span>{{ preg_replace('/^PILNE:\s*/u', '', $t->title) }}</span><span class="when">{{ $d($t->done_at) }}</span></li>
                @endforeach
            </ul>
        @endif
    </div>

    @if($planned->isNotEmpty())
        <div class="card">
            <h2>Zaplanowane na najbliższe 2 tygodnie</h2>
            <ul class="list">
                @foreach($planned as $t)
                    <li><span>{{ $t->title }}</span><span class="when">{{ $d($t->due_date) }}</span></li>
                @endforeach
            </ul>
        </div>
    @endif

    @if($reports->isNotEmpty())
        <div class="card">
            <h2>Raporty</h2>
            <ul class="list">
                @foreach($reports as $r)
                    <li><a href="{{ $r['url'] }}">{{ $r['label'] }}</a><a class="when" href="{{ $r['pdf'] }}">PDF</a></li>
                @endforeach
            </ul>
        </div>
    @endif

    @if($referral)
        <div class="card">
            <h2>Znasz kogoś, kto potrzebuje pomocy ze stroną?</h2>
            <div class="ink2">{{ $referral['text'] }}</div>
            <p style="margin: 10px 0 0">Wyślij znajomej firmie ten link do bezpłatnego audytu:<br><a href="{{ $referral['url'] }}">{{ $referral['url'] }}</a></p>
        </div>
    @endif

    <p class="muted foot">{{ collect([$brand['name'], $brand['email'], $brand['phone']])->filter()->implode(' · ') }}<br>Ten adres jest tylko dla Ciebie – nie udostępniaj go dalej.</p>
</div>
</body>
</html>
