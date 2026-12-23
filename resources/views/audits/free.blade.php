<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ $test ? $test['title'] : 'Bezpłatny audyt strony' }} – {{ $brand['name'] }}</title>
    <meta name="description" content="{{ $test ? $test['lead'].' Bezpłatnie, wynik w kilka minut.' : 'Sprawdzimy Twoją stronę: szybkość, błędy techniczne, widoczność w Google, zgody i pomiar. Raport wyślemy mailem w kilka minut.' }}">
    <meta property="og:title" content="{{ $test ? $test['title'] : 'Bezpłatny audyt Twojej strony' }}">
    <meta property="og:description" content="{{ $test ? $test['lead'].' Bezpłatnie, wynik w kilka minut.' : 'Konkretna lista rzeczy do poprawy na Twojej stronie. Bezpłatnie.' }}">
    <meta property="og:type" content="website">
    <meta property="og:url" content="{{ request()->url() }}">
    @if($brand['logo_url'])<meta property="og:image" content="{{ $brand['logo_url'] }}">@endif
    @include('audits.public-style')
</head>
<body>
<div class="wrap">
    @if($brand['logo_url'])
        <img class="logo" src="{{ $brand['logo_url'] }}" alt="{{ $brand['name'] }}">
    @endif
    <div class="muted">{{ $brand['name'] }}</div>
    <h1>{{ $test ? $test['title'] : 'Bezpłatny audyt Twojej strony' }}</h1>
    <div class="ink2">{{ $test ? $test['lead'].' Test jest bezpłatny: wynik zobaczysz na stronie, a pełny raport przyjdzie mailem.' : 'Podaj adres strony – raport z konkretną listą rzeczy do poprawy wyślemy mailem, zwykle w kilka minut.' }}</div>

    @if($sent)
        <div class="card ok">
            <strong>Dziękujemy – audyt właśnie się wykonuje.</strong>
            <p class="ink2">Raport wyślemy{{ isset($email) ? ' na adres '.$email : '' }} za kilka minut. Jeśli nie dotrze w ciągu godziny, sprawdź folder ze spamem{{ $brand['email'] ? ' albo napisz: '.$brand['email'] : '' }}.</p>
        </div>
    @else
        <form class="card" method="post" action="{{ request()->fullUrlWithQuery([]) }}">
            @csrf
            <div class="hp" aria-hidden="true"><label>Strona firmy <input type="text" name="company_site" tabindex="-1" autocomplete="off"></label></div>

            <label for="url">Adres strony</label>
            <input id="url" type="text" name="url" value="{{ old('url') }}" required maxlength="300" placeholder="twojafirma.pl" inputmode="url" autocapitalize="none">
            @error('url')<div class="err">{{ $message }}</div>@enderror

            <label for="email">E-mail, na który wysłać raport</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required maxlength="190">
            @error('email')<div class="err">{{ $message }}</div>@enderror

            <div class="row">
                <div>
                    <label for="name">Imię lub nazwa firmy (opcjonalnie)</label>
                    <input id="name" type="text" name="name" value="{{ old('name') }}" maxlength="120">
                </div>
                <div>
                    <label for="phone">Telefon (opcjonalnie)</label>
                    <input id="phone" type="tel" name="phone" value="{{ old('phone') }}" maxlength="40">
                </div>
            </div>

            <label class="check"><input type="checkbox" name="consent" value="1" required @checked(old('consent'))> <span>{{ $consent }}</span></label>
            @error('consent')<div class="err">{{ $message }}</div>@enderror

            <button class="btn" type="submit">{{ $test ? 'Sprawdź stronę' : 'Wyślij mi raport' }}</button>
        </form>

        <div class="card">
            <strong>Co sprawdzamy</strong>
            @if($test)
                <ul class="ink2">
                    @foreach($test['checks'] as $c)<li>{{ $c }}</li>@endforeach
                </ul>
                @if($test['legal'])<p class="muted foot">To automatyczne sprawdzenie strony, a nie porada prawna.</p>@endif
            @else
            <ul class="ink2">
                <li>błędy techniczne i niedziałające linki,</li>
                <li>szybkość ładowania na telefonie i komputerze,</li>
                <li>podstawy widoczności w Google (tytuły, opisy, nagłówki, mapa strony),</li>
                <li>baner zgód, politykę prywatności i pomiar ruchu,</li>
                <li>podstawowe zabezpieczenia strony.</li>
            </ul>
            @endif
        </div>
    @endif

    <p class="muted foot">Administratorem danych jest {{ $brand['name'] }}{{ $brand['email'] ? ' ('.$brand['email'].')' : '' }}. Adres strony, e-mail i telefon wykorzystamy do przygotowania i przesłania audytu oraz do kontaktu w jego sprawie. Zgodę można wycofać w każdej chwili – wystarczy odpowiedzieć na naszą wiadomość.</p>
</div>
</body>
</html>
