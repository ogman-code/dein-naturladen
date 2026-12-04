@php
    /** @var object $order  Zeile aus checkout_requests; $items: Artikel; $admin: Variante fuer den Shop */
    $eur = fn ($v) => number_format((float) $v, 2, ',', '.').' €';
    $firstName = \Illuminate\Support\Str::before(trim((string) $order->customer_name), ' ') ?: $order->customer_name;
    $paid = $order->payment_status === 'Bezahlt';
    $method = ['Ueberweisung' => 'Überweisung', 'Kreditkarte' => 'Kreditkarte / Stripe'][$order->payment_method] ?? $order->payment_method;
    $bank = config('naturmarkt.payments.bank_transfer');
    $bankReady = filled($bank['account_holder'] ?? null) && filled($bank['iban'] ?? null);
    $legal = config('naturmarkt.legal');
    $country = config("naturmarkt.shipping.countries.{$order->country_code}.name", $order->country_code);
@endphp
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Bestellung #{{ $order->id }}</title></head>
<body style="margin:0;background:#f2efe6;color:#26362a;font-family:Arial,Helvetica,sans-serif;padding:28px 12px">
<div style="display:none;max-height:0;overflow:hidden">{{ $admin ? "Neue Bestellung #{$order->id} von {$order->customer_name} über {$eur($order->total)}" : "Danke für deine Bestellung #{$order->id} – hier ist deine Übersicht." }}</div>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td align="center">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:620px;background:#ffffff;border-radius:22px;overflow:hidden;box-shadow:0 12px 35px rgba(43,73,47,.12)">

    <tr><td style="height:8px;background:#d5a33f;font-size:0;line-height:0">&nbsp;</td></tr>
    <tr><td align="center" style="padding:30px 32px 20px;background:#f8f6ee">
        <a href="{{ route('home') }}"><img src="{{ asset('assets/images/dein-naturladen-logo-email.png') }}" width="200" alt="Dein Naturladen" style="display:block;width:200px;max-width:200px;height:auto;border:0"></a>
        <p style="margin:14px 0 0;color:#6b755f;font-size:12px;letter-spacing:1.6px;text-transform:uppercase">{{ $admin ? 'Neue Bestellung im Shop' : 'Bestellbestätigung' }}</p>
    </td></tr>

    <tr><td style="padding:34px 40px 8px">
        @if($admin)
            <h1 style="margin:0 0 10px;font-family:Georgia,'Times New Roman',serif;font-size:28px;line-height:1.25;color:#294932">Bestellung #{{ $order->id }} von {{ $order->customer_name }}</h1>
            <p style="margin:0;color:#596459;font-size:16px;line-height:1.6">{{ $order->email }} · {{ $order->phone }}</p>
            @if(!empty($adminNote))
                <p style="margin:16px 0 0;padding:14px 16px;background:#fbeaea;border-radius:12px;color:#8a2b2b;font-size:15px;line-height:1.5"><strong>{{ $adminNote }}</strong></p>
            @endif
        @else
            <h1 style="margin:0 0 12px;font-family:Georgia,'Times New Roman',serif;font-size:30px;line-height:1.25;color:#294932">Danke für deine Bestellung, {{ $firstName }}!</h1>
            <p style="margin:0;color:#596459;font-size:16px;line-height:1.65">Wir haben deine Bestellung erhalten und packen sie mit Sorgfalt für dich. Hier ist deine Übersicht.</p>
        @endif
        <p style="margin:16px 0 0;color:#7a8378;font-size:14px">Bestellnummer <strong style="color:#294932">#{{ $order->id }}</strong> · {{ \Illuminate\Support\Carbon::parse($order->created_at)->format('d.m.Y, H:i') }} Uhr</p>
    </td></tr>

    {{-- Zahlung --}}
    <tr><td style="padding:22px 40px 4px">
        @if($paid)
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#eaf3e4;border-radius:14px"><tr><td style="padding:18px 20px;color:#2f5a34;font-size:15px;line-height:1.6">
                <strong style="font-size:16px">✓ Zahlung erhalten</strong><br>{{ $eur($order->total) }} per {{ $method }}. Wir bereiten deinen Versand vor.
            </td></tr></table>
        @elseif($order->payment_method === 'Ueberweisung')
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#fbf3df;border:1px solid #ecd49a;border-radius:14px"><tr><td style="padding:18px 20px;color:#5b4313;font-size:15px;line-height:1.6">
                <strong style="font-size:16px">{{ $admin ? 'Zahlung per Überweisung ausstehend' : 'Bitte überweise den Gesamtbetrag' }}</strong><br>
                @if($admin)
                    Bitte nach Zahlungseingang im Admin auf „Bezahlt“ setzen.
                @elseif($bankReady)
                    Sobald das Geld bei uns ist, versenden wir deine Bestellung.
                    <table role="presentation" cellspacing="0" cellpadding="0" style="margin-top:12px;font-size:15px;color:#3d2f12">
                        <tr><td style="padding:3px 18px 3px 0;color:#7a6650">Kontoinhaber</td><td style="padding:3px 0"><strong>{{ $bank['account_holder'] }}</strong></td></tr>
                        <tr><td style="padding:3px 18px 3px 0;color:#7a6650">IBAN</td><td style="padding:3px 0"><strong>{{ $bank['iban'] }}</strong></td></tr>
                        @if(filled($bank['bic'] ?? null))<tr><td style="padding:3px 18px 3px 0;color:#7a6650">BIC</td><td style="padding:3px 0"><strong>{{ $bank['bic'] }}</strong></td></tr>@endif
                        @if(filled($bank['bank_name'] ?? null))<tr><td style="padding:3px 18px 3px 0;color:#7a6650">Bank</td><td style="padding:3px 0">{{ $bank['bank_name'] }}</td></tr>@endif
                        <tr><td style="padding:3px 18px 3px 0;color:#7a6650">Betrag</td><td style="padding:3px 0"><strong>{{ $eur($order->total) }}</strong></td></tr>
                        <tr><td style="padding:3px 18px 3px 0;color:#7a6650">Verwendungszweck</td><td style="padding:3px 0"><strong>Bestellung {{ $order->id }}</strong></td></tr>
                    </table>
                @else
                    Unsere Bankverbindung schicken wir dir in einer separaten E-Mail. Bitte überweise erst, wenn du sie erhalten hast.
                @endif
            </td></tr></table>
        @else
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f1f5eb;border-radius:14px"><tr><td style="padding:18px 20px;color:#405440;font-size:15px;line-height:1.6">
                <strong style="font-size:16px">Zahlungsart: {{ $method }}</strong><br>
                {{ $order->payment_method === 'PayPal' && !$admin ? 'Du erhältst von uns in Kürze einen PayPal-Zahlungslink.' : 'Zahlung ausstehend.' }}
            </td></tr></table>
        @endif
    </td></tr>

    {{-- Artikel --}}
    <tr><td style="padding:26px 40px 0">
        <p style="margin:0 0 10px;color:#294932;font-size:13px;font-weight:bold;letter-spacing:1.2px;text-transform:uppercase">Deine Artikel</p>
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="font-size:15px;color:#26362a">
            @foreach($items as $item)
                <tr>
                    <td style="padding:12px 0;border-bottom:1px solid #ece8dc;line-height:1.4"><strong>{{ $item['name'] ?? 'Produkt' }}</strong><br><span style="color:#7a8378;font-size:13px">{{ $item['quantity'] ?? 1 }} × {{ $eur($item['unit_price'] ?? 0) }}</span></td>
                    <td align="right" style="padding:12px 0;border-bottom:1px solid #ece8dc;white-space:nowrap;vertical-align:top">{{ $eur($item['line_total'] ?? 0) }}</td>
                </tr>
            @endforeach
            <tr><td style="padding:12px 0 4px;color:#596459">Zwischensumme</td><td align="right" style="padding:12px 0 4px;color:#596459">{{ $eur($order->subtotal) }}</td></tr>
            <tr><td style="padding:4px 0;color:#596459">Versand nach {{ $country }}</td><td align="right" style="padding:4px 0;color:#596459">{{ (float) $order->shipping > 0 ? $eur($order->shipping) : 'kostenlos' }}</td></tr>
            @if((float) $order->discount > 0)
                <tr><td style="padding:4px 0;color:#596459">Gutschein{{ $order->coupon_code ? " ({$order->coupon_code})" : '' }}</td><td align="right" style="padding:4px 0;color:#2f7a3a">−{{ $eur($order->discount) }}</td></tr>
            @endif
            <tr><td style="padding:12px 0 0;border-top:2px solid #294932;font-size:18px;color:#294932"><strong>Gesamt</strong></td><td align="right" style="padding:12px 0 0;border-top:2px solid #294932;font-size:18px;color:#294932;white-space:nowrap"><strong>{{ $eur($order->total) }}</strong></td></tr>        </table>
    </td></tr>

    {{-- Adresse --}}
    <tr><td style="padding:26px 40px 0">
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f8f6ee;border-radius:14px"><tr><td style="padding:18px 20px;font-size:15px;line-height:1.6;color:#405440">
            <span style="color:#294932;font-size:13px;font-weight:bold;letter-spacing:1.2px;text-transform:uppercase">Lieferadresse</span><br>
            {{ $order->customer_name }}<br>{{ $order->street }}<br>{{ $order->postal_code }} {{ $order->city }}<br>{{ $country }}
            @if(filled($order->notes))<br><br><span style="color:#7a8378">Hinweis: {{ $order->notes }}</span>@endif
        </td></tr></table>
    </td></tr>

    {{-- Aktionen --}}
    <tr><td style="padding:28px 40px 34px">
        <table role="presentation" cellspacing="0" cellpadding="0"><tr><td style="border-radius:12px;background:#315d38">
            @if($admin)
                <a href="{{ route('admin.manage.orders') }}" style="display:inline-block;padding:14px 22px;color:#ffffff;text-decoration:none;font-size:15px;font-weight:bold">Bestellung im Admin öffnen →</a>
            @elseif($order->customer_id)
                <a href="{{ route('customer.account') }}" style="display:inline-block;padding:14px 22px;color:#ffffff;text-decoration:none;font-size:15px;font-weight:bold">Bestellung im Kundenkonto ansehen →</a>
            @else
                <a href="{{ route('home') }}" style="display:inline-block;padding:14px 22px;color:#ffffff;text-decoration:none;font-size:15px;font-weight:bold">Weiter im Naturladen stöbern →</a>
            @endif
        </td></tr></table>
        @unless($admin)
            <p style="margin:24px 0 0;color:#7a8378;font-size:13px;line-height:1.6">
                Fragen zu deiner Bestellung? Antworte einfach auf diese E-Mail.<br>
                Es gelten unsere <a href="{{ route('terms') }}" style="color:#315d38">AGB</a>. Dein Widerrufsrecht findest du in der <a href="{{ route('returns') }}" style="color:#315d38">Widerrufsbelehrung</a>; widerrufen kannst du auch direkt <a href="{{ route('withdrawal.form', ['bestellung' => $order->id]) }}" style="color:#315d38">über dieses Formular</a>.
            </p>
        @endunless
    </td></tr>

    <tr><td align="center" style="padding:24px;background:#294932;color:#dce7d7;font-size:12px;line-height:1.7">
        <strong style="color:#ffffff">{{ $legal['business_name'] }}</strong>
        @if(!str_contains((string) $legal['street'], 'ergänzen'))<br>{{ $legal['owner'] }} · {{ $legal['street'] }} · {{ $legal['city'] }}@endif
        <br><a href="{{ route('home') }}" style="color:#ffffff">dein-naturladen.com</a> · <a href="{{ route('privacy') }}" style="color:#ffffff">Datenschutz</a> · <a href="{{ route('imprint') }}" style="color:#ffffff">Impressum</a>
    </td></tr>
</table>
</td></tr></table>
</body></html>
