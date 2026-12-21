<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Bezpłatny audyt strony – {{ $brand['name'] }}</title>
    <meta name="description" content="Sprawdzimy Twoją stronę: szybkość, błędy techniczne, widoczność w Google, zgody i pomiar. Raport wyślemy mailem w kilka minut.">
    <style>
        :root { --surface: #fcfcfb; --card: #ffffff; --ink: #0b0b0b; --ink2: #52514e; --muted: #8a8984; --line: #e6e5e0; --brand: {{ $brand['color'] }}; --bad: #b42f2f; }
        * { box-sizing: border-box; }
        body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--ink); background: var(--surface); margin: 0; font-size: 15px; line-height: 1.55; }
        .wrap { max-width: 640px; margin: 0 auto; padding: 32px 20px 60px; }
        h1 { font-size: 28px; line-height: 1.2; margin: 0 0 8px; }
        .muted { color: var(--muted); } .ink2 { color: var(--ink2); }
        .logo { max-height: 44px; max-width: 200px; margin-bottom: 10px; }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 20px; margin-top: 18px; }
        label { display: block; font-weight: 600; font-size: 14px; margin: 14px 0 4px; }
        input[type=text], input[type=email], input[type=tel] { width: 100%; padding: 10px 11px; border: 1px solid var(--line); border-radius: 8px; font: inherit; background: #fff; }
        .row { display: grid; gap: 0 12px; grid-template-columns: 1fr 1fr; }
        @media (max-width: 560px) { .row { grid-template-columns: 1fr; } }
        .check { display: flex; gap: 9px; align-items: flex-start; font-weight: 400; margin-top: 18px; }
        .check input { margin-top: 4px; }
        .btn { display: inline-block; margin-top: 18px; padding: 11px 20px; border-radius: 8px; background: var(--brand); color: #fff; border: 0; font: inherit; font-weight: 600; cursor: pointer; }
        .err { color: var(--bad); font-size: 13px; margin-top: 3px; }
        .ok { border-left: 4px solid var(--brand); }
        .hp { position: absolute; left: -9999px; width: 1px; height: 1px; overflow: hidden; }
        ul { margin: 10px 0 0; padding-left: 20px; } li { margin: 3px 0; }
        .foot { margin-top: 24px; font-size: 13px; }
    </style>
</head>
<body>
<div class="wrap">
    @if($brand['logo_url'])
        <img class="logo" src="{{ $brand['logo_url'] }}" alt="{{ $brand['name'] }}">
    @endif
    <div class="muted">{{ $brand['name'] }}</div>
    <h1>Bezpłatny audyt Twojej strony</h1>
    <div class="ink2">Podaj adres strony – raport z konkretną listą rzeczy do poprawy wyślemy mailem, zwykle w kilka minut.</div>

    @if($sent)
        <div class="card ok">
            <strong>Dziękujemy – audyt właśnie się wykonuje.</strong>
            <p class="ink2">Raport wyślemy{{ isset($email) ? ' na adres '.$email : '' }} za kilka minut. Jeśli nie dotrze w ciągu godziny, sprawdź folder ze spamem{{ $brand['email'] ? ' albo napisz: '.$brand['email'] : '' }}.</p>
        </div>
    @else
        <form class="card" method="post" action="{{ request()->url() }}">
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

            <button class="btn" type="submit">Wyślij mi raport</button>
        </form>

        <div class="card">
            <strong>Co sprawdzamy</strong>
            <ul class="ink2">
                <li>błędy techniczne i niedziałające linki,</li>
                <li>szybkość ładowania na telefonie i komputerze,</li>
                <li>podstawy widoczności w Google (tytuły, opisy, nagłówki, mapa strony),</li>
                <li>baner zgód, politykę prywatności i pomiar ruchu,</li>
                <li>podstawowe zabezpieczenia strony.</li>
            </ul>
        </div>
    @endif

    <p class="muted foot">Administratorem danych jest {{ $brand['name'] }}{{ $brand['email'] ? ' ('.$brand['email'].')' : '' }}. Adres strony, e-mail i telefon wykorzystamy do przygotowania i przesłania audytu oraz do kontaktu w jego sprawie. Zgodę można wycofać w każdej chwili – wystarczy odpowiedzieć na naszą wiadomość.</p>
</div>
</body>
</html>
