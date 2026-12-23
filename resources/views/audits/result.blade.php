<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    @if($state === 'wait')<meta http-equiv="refresh" content="15">@endif
    <title>Wynik sprawdzenia strony – {{ $brand['name'] }}</title>
    @include('audits.public-style')
</head>
<body>
@php
    $sev = ['pilne' => 'pilne', 'srednie' => 'średnie', 'drobne' => 'drobne'];
    $site = $lead->host() ?: $lead->name;
    $plural = fn (int $n, string $one, string $few, string $many) => $n === 1 ? $one : ($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14) ? $few : $many);
@endphp
<div class="wrap">
    @if($brand['logo_url'])
        <img class="logo" src="{{ $brand['logo_url'] }}" alt="{{ $brand['name'] }}">
    @endif
    <div class="muted">{{ $test ? $test['short'] : $brand['name'] }}</div>
    <h1>{{ $site }}</h1>

    @if(session('contact_sent'))
        <div class="card ok"><strong>Dziękujemy, wiadomość dotarła.</strong><p class="ink2" style="margin: 4px 0 0">Odezwiemy się najszybciej, jak to możliwe.</p></div>
    @endif

    @if($state === 'wait')
        <div class="card ok">
            <strong>Sprawdzamy stronę…</strong>
            <p class="ink2">Zwykle trwa to 1–3 minuty, a przy większym ruchu dłużej. Ta strona odświeża się sama.{{ $lead->consent_at && $lead->email ? ' Raport wyślemy też mailem, więc możesz ją zamknąć.' : '' }}</p>
        </div>
    @elseif($state === 'failed')
        <div class="card">
            <strong>Nie udało się sprawdzić strony automatycznie.</strong>
            <p class="ink2">Najczęściej to blokada na serwerze albo chwilowa przerwa w działaniu strony. Zostaw kontakt, a sprawdzimy ją ręcznie.</p>
        </div>
    @elseif($state === 'nosite')
        <div class="card">
            <strong>Nie znaleźliśmy strony internetowej tej firmy.</strong>
            <p class="ink2">Jeśli jej jeszcze nie ma, chętnie pokażemy, jak mogłaby wyglądać i ile kosztuje. To niezobowiązujące.</p>
        </div>
    @else
        @php $n = count($result['findings']); @endphp
        <div class="card">
            @if($n)
                <div class="score">{{ $n }} {{ $plural($n, 'rzecz', 'rzeczy', 'rzeczy') }} do poprawy</div>
                <div class="ink2">{{ $test ? 'w tym teście' : 'na całej stronie' }} · ogólny wynik strony {{ $audit->score }}/100</div>
            @else
                <div class="score">Tu jest dobrze</div>
                <div class="ink2">W tym teście nie znaleźliśmy nic do poprawy. Ogólny wynik strony: {{ $audit->score }}/100.</div>
            @endif
            <div style="margin-top: 12px">
                @foreach(array_slice($result['findings'], 0, 5) as $f)
                    <div class="finding">
                        <span class="sev {{ $f['sev'] ?? '' }}">{{ $sev[$f['sev'] ?? ''] ?? '' }}</span> <strong>{{ $f['title'] ?? '' }}</strong>
                        <p class="ink2">{{ \Illuminate\Support\Str::limit((string) ($f['text'] ?? ''), 260, '…') }}</p>
                    </div>
                @endforeach
            </div>
            <p style="margin: 8px 0 0">
                <a href="{{ route('public.web-audit', $audit->token) }}">Zobacz pełny raport</a>
                <span class="muted">– co i jak poprawić{{ $n > 5 ? ', w tym '.($n - 5).' kolejnych z tego tematu' : '' }}{{ $result['other'] ? '. Uwagi z innych tematów: '.$result['other'] : '' }}</span>
            </p>
            @if($test['legal'] ?? false)<p class="muted foot">To automatyczne sprawdzenie strony, a nie porada prawna.</p>@endif
        </div>
    @endif

    @if($state !== 'wait' && ! session('contact_sent'))
        <form class="card" method="post" action="{{ request()->url() }}">
            @csrf
            <h2>{{ $state === 'done' ? 'Chcesz, żebyśmy to poprawili?' : 'Zostaw kontakt' }}</h2>
            <div class="ink2">Odezwiemy się, ustalimy zakres i termin. To zapytanie, a nie zamówienie – do niczego nie zobowiązuje.</div>
            <div class="hp" aria-hidden="true"><label>Strona firmy <input type="text" name="company_site" tabindex="-1" autocomplete="off"></label></div>

            @if($packages && $state === 'done')
                <div class="packs">
                    @foreach($packages as $p)
                        <label class="pack">
                            <input type="radio" name="package" value="{{ $p['name'] }}" @checked(old('package') === $p['name'])>
                            <b>{{ $p['name'] }}</b>
                            <span class="ink2">{{ $p['text'] }}</span><br>
                            <span class="price">{{ number_format($p['price'], 0, ',', ' ') }} zł{{ $suffix }}</span>{{ $p['monthly'] ? ' miesięcznie' : '' }}
                        </label>
                    @endforeach
                </div>
                <p class="muted" style="font-size: 13px; margin: 8px 0 0">Ostateczną cenę potwierdzamy po obejrzeniu strony, zanim zaczniemy pracę.</p>
                @error('package')<div class="err">{{ $message }}</div>@enderror
            @endif

            <label for="name">Imię (opcjonalnie)</label>
            <input id="name" type="text" name="name" value="{{ old('name') }}" maxlength="120">
            <div class="row">
                <div>
                    <label for="phone">Telefon</label>
                    <input id="phone" type="tel" name="phone" value="{{ old('phone') }}" maxlength="40">
                    @error('phone')<div class="err">{{ $message }}</div>@enderror
                </div>
                <div>
                    <label for="email">albo e-mail</label>
                    <input id="email" type="email" name="email" value="{{ old('email') }}" maxlength="190">
                    @error('email')<div class="err">{{ $message }}</div>@enderror
                </div>
            </div>
            <label for="message">Wiadomość (opcjonalnie)</label>
            <textarea id="message" name="message" rows="2" maxlength="500">{{ old('message') }}</textarea>
            <label class="check"><input type="checkbox" name="consent" value="1" required> <span>{{ $consent }}</span></label>
            @error('consent')<div class="err">{{ $message }}</div>@enderror
            <button class="btn" type="submit">Proszę o kontakt</button>
        </form>
    @endif

    <p class="muted foot">{{ collect([$brand['name'], $brand['email'], $brand['phone']])->filter()->implode(' · ') }}<br>Administratorem danych jest {{ $brand['name'] }}. Dane z formularza wykorzystamy tylko do kontaktu w sprawie strony. Zgodę można wycofać w każdej chwili, odpowiadając na naszą wiadomość.</p>
</div>
</body>
</html>
