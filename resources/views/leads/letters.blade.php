<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <title>Listy</title>
    <style>
        @page { margin: 16mm 22mm 12mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10.5pt; line-height: 1.4; color: #111; }
        .letter { page-break-after: always; position: relative; }
        .letter:last-child { page-break-after: auto; }
        table { width: 100%; border-collapse: collapse; } td { vertical-align: top; padding: 0; }
        .small { font-size: 8.5pt; color: #444; }
        .logo { max-height: 38px; max-width: 170px; }
        /* adres w okienku koperty DL (prawa strona) */
        .to { width: 85mm; padding-top: 22mm; height: 32mm; }
        h1 { font-size: 14pt; line-height: 1.3; margin: 8mm 0 4mm; }
        p { margin: 0 0 3.2mm; } ul { margin: 0 0 4mm; padding-left: 5mm; } li { margin-bottom: 1.2mm; }
        .box { border: 1px solid #999; padding: 4mm; margin: 5mm 0; }
        .qr { width: 31mm; } .url { font-size: 12pt; font-weight: bold; }
        .rodo { font-size: 7.5pt; line-height: 1.4; color: #555; border-top: 1px solid #ccc; padding-top: 2.5mm; margin-top: 7mm; }
    </style>
</head>
<body>
@foreach($letters as $l)
    <div class="letter">
        <table>
            <tr>
                <td class="small">
                    @if($brand['logo_path'] && is_file($brand['logo_path']))
                        <img class="logo" src="data:{{ mime_content_type($brand['logo_path']) }};base64,{{ base64_encode(file_get_contents($brand['logo_path'])) }}" alt=""><br>
                    @endif
                    <strong>{{ $sender }}</strong><br>
                    @if($address){{ $address }}<br>@endif
                    {{ collect([$brand['phone'] ? 'tel. '.$brand['phone'] : null, $brand['email']])->filter()->implode(' · ') }}<br>
                    {{ preg_replace('#^https?://#', '', (string) $brand['website']) }}
                </td>
                <td class="to">
                    <strong>{{ $l['lead']->name }}</strong><br>
                    @foreach($l['address'] as $line){{ $line }}<br>@endforeach
                </td>
            </tr>
        </table>
        <div class="small">{{ now()->format('d.m.Y') }}</div>

        @if($l['host'])
            <h1>Sprawdziłem stronę {{ $l['host'] }}</h1>
            <p>Dzień dobry,</p>
            @if($l['hooks'])
                <p>{{ count($l['hooks']) > 1 ? 'zajmuję się stronami internetowymi. Na Państwa stronie znalazłem rzeczy, które warto poprawić:' : 'zajmuję się stronami internetowymi. Na Państwa stronie znalazłem rzecz, którą warto poprawić:' }}</p>
                <ul>@foreach($l['hooks'] as $h)<li>{{ $h }}</li>@endforeach</ul>
            @else
                <p>zajmuję się stronami internetowymi i przygotowałem krótki przegląd Państwa strony.</p>
            @endif
            <p>Pełny wynik, z opisem co i jak poprawić, jest pod tym adresem. Mogą go Państwo przekazać osobie, która zajmuje się stroną. Jest bezpłatny i do niczego nie zobowiązuje.</p>
        @else
            <h1>Czy {{ $l['lead']->name }} ma stronę internetową?</h1>
            <p>Dzień dobry,</p>
            <p>szukałem Państwa firmy w internecie i nie znalazłem jej strony. Jeśli jeszcze jej nie ma, mogę pokazać, jak mogłaby wyglądać i ile to kosztuje. Bez zobowiązań.</p>
            <p>Wystarczy zostawić kontakt pod tym adresem:</p>
        @endif

        <div class="box">
            <table><tr>
                <td style="width: 37mm"><img class="qr" src="{{ $l['qr'] }}" alt="Kod QR"></td>
                <td style="padding-top: 4mm">
                    <div class="small">Zeskanuj telefonem albo wpisz w przeglądarce:</div>
                    <div class="url">{{ $l['url'] }}</div>
                    @if($brand['phone'])<div style="margin-top: 3mm">Można też po prostu zadzwonić: <strong>{{ $brand['phone'] }}</strong></div>@endif
                </td>
            </tr></table>
        </div>

        <p>Pozdrawiam<br><br><br>{{ $person ?: $sender }}</p>

        <div class="rodo">
            Administratorem danych jest {{ $brand['name'] }}{{ $address ? ', '.$address : '' }}. Nazwa i adres firmy pochodzą {{ $l['source'] }}. Wykorzystuję je do wysłania tego listu i ewentualnego ponowienia go, na podstawie prawnie uzasadnionego interesu (marketing własnych usług, art. 6 ust. 1 lit. f RODO), nie dłużej niż przez rok. Danych nie przekazuję innym firmom poza dostawcami poczty i hostingu. Mają Państwo prawo dostępu do danych, ich sprostowania, usunięcia i ograniczenia, sprzeciwu wobec marketingu w każdej chwili oraz skargi do Prezesa UODO. Wystarczy wiadomość{{ $brand['email'] ? ' na '.$brand['email'] : '' }}{{ $brand['phone'] ? ' lub telefon' : '' }}, a więcej nie napiszę.
        </div>
    </div>
@endforeach
</body>
</html>
