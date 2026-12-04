<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Kartenzahlung ueber Stripe Checkout (gehostete Bezahlseite von Stripe).
 *
 * Ablauf: Bestellung wird mit payment_status "Offen" gespeichert, Kunde zahlt auf der Stripe-Seite,
 * Stripe meldet die Zahlung per Webhook -> Bestellung wird "Bezahlt" und die Bestaetigung verschickt.
 * Die Bestellnummer reist als metadata.order_id mit, daher braucht die Datenbank keine eigene Spalte.
 */
class StripeController extends Controller
{
    private const API = 'https://api.stripe.com/v1';

    /** Legt die Stripe-Bezahlseite fuer eine gespeicherte Bestellung an und liefert deren URL. */
    public static function createCheckoutSession(object $order): string
    {
        $response = Http::withToken((string) config('naturmarkt.payments.stripe_secret'))
            ->asForm()
            ->timeout(20)
            ->post(self::API.'/checkout/sessions', [
                'mode' => 'payment',
                'customer_email' => $order->email,
                'client_reference_id' => (string) $order->id,
                'metadata' => ['order_id' => (string) $order->id],
                'payment_intent_data' => [
                    'metadata' => ['order_id' => (string) $order->id],
                    'description' => "Dein Naturladen – Bestellung #{$order->id}",
                ],
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'eur',
                        'unit_amount' => self::cents($order->total),
                        'product_data' => [
                            'name' => "Bestellung #{$order->id} bei Dein Naturladen",
                            'description' => self::itemSummary($order),
                        ],
                    ],
                ]],
                'locale' => 'de',
                'expires_at' => now()->addMinutes(60)->timestamp,
                'success_url' => route('stripe.success').'?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => route('stripe.cancel'),
            ])
            ->throw();

        session(['stripe_pending' => ['order_id' => $order->id, 'session_id' => $response->json('id')]]);

        return (string) $response->json('url');
    }

    /** Ruecksprung nach erfolgreicher Zahlung. Der Webhook ist massgeblich; hier wird nur zusaetzlich geprueft. */
    public function success(Request $request): RedirectResponse
    {
        $pending = session('stripe_pending');
        $sessionId = (string) $request->query('session_id');

        if ($pending && $sessionId === $pending['session_id']) {
            try {
                $session = Http::withToken((string) config('naturmarkt.payments.stripe_secret'))
                    ->timeout(20)->get(self::API.'/checkout/sessions/'.urlencode($sessionId))->throw()->json();
                if (($session['payment_status'] ?? null) === 'paid') {
                    self::markPaid((int) $pending['order_id'], $session);
                }
            } catch (\Throwable $e) {
                Log::warning('Stripe-Session konnte nach der Zahlung nicht abgefragt werden.', ['error' => $e->getMessage()]);
            }
            session()->forget('stripe_pending');
        }

        return redirect()->route('checkout.thank-you');
    }

    /** Kunde hat auf der Stripe-Seite abgebrochen: Bezahlseite schliessen, Bestellung stornieren, zurueck zur Kasse. */
    public function cancel(): RedirectResponse
    {
        if ($pending = session('stripe_pending')) {
            try {
                Http::withToken((string) config('naturmarkt.payments.stripe_secret'))
                    ->asForm()->timeout(20)
                    ->post(self::API.'/checkout/sessions/'.urlencode($pending['session_id']).'/expire')
                    ->throw();
                self::cancelOrder((int) $pending['order_id']);
            } catch (RequestException $e) {
                // Session ist evtl. schon bezahlt oder abgelaufen: dann entscheidet der Webhook.
                Log::info('Stripe-Session konnte nicht beendet werden.', ['error' => $e->getMessage()]);
            }
            session()->forget(['stripe_pending', 'completed_order']);
        }

        return redirect()->route('checkout.page')
            ->with('payment_notice', 'Die Zahlung wurde abgebrochen. Dein Warenkorb ist noch da – du kannst es erneut versuchen oder eine andere Zahlungsart wählen.');
    }

    /** Stripe meldet Zahlungsereignisse. Signatur wird mit STRIPE_WEBHOOK_SECRET geprueft. */
    public function webhook(Request $request): Response
    {
        $payload = $request->getContent();
        if (! self::validSignature($payload, (string) $request->header('Stripe-Signature'))) {
            return response('Ungueltige Signatur', 400);
        }

        $event = json_decode($payload, true);
        $session = $event['data']['object'] ?? [];
        $orderId = (int) ($session['metadata']['order_id'] ?? 0);

        if ($orderId > 0) {
            match ($event['type'] ?? '') {
                'checkout.session.completed', 'checkout.session.async_payment_succeeded' => ($session['payment_status'] ?? null) === 'paid'
                    ? self::markPaid($orderId, $session) : null,
                'checkout.session.expired', 'checkout.session.async_payment_failed' => self::cancelOrder($orderId),
                default => null,
            };
        }

        return response('ok');
    }

    /** Setzt die Bestellung genau einmal auf "Bezahlt" und verschickt dann die Bestaetigung. */
    public static function markPaid(int $orderId, array $session): void
    {
        $order = DB::table('checkout_requests')->find($orderId);
        if (! $order) {
            return;
        }

        if (($session['currency'] ?? '') !== 'eur' || (int) ($session['amount_total'] ?? -1) !== self::cents($order->total)) {
            Log::error('Stripe-Betrag passt nicht zur Bestellung.', ['order_id' => $orderId, 'amount' => $session['amount_total'] ?? null]);
            return;
        }

        $wasCancelled = $order->status === 'Storniert';
        $updated = DB::table('checkout_requests')
            ->where('id', $orderId)
            ->where('payment_status', 'Offen')
            ->update(['payment_status' => 'Bezahlt', 'status' => $wasCancelled ? 'Neu' : $order->status, 'updated_at' => now()]);

        if ($updated === 1) {
            HomeController::sendOrderEmails($orderId, $wasCancelled
                ? 'Achtung: Diese Bestellung war bereits storniert und wurde danach doch bezahlt. Bitte Lagerbestand prüfen.'
                : null);
        }
    }

    /** Storniert eine unbezahlte Kartenbestellung und gibt reservierten Bestand und Gutschein wieder frei. */
    public static function cancelOrder(int $orderId): void
    {
        DB::transaction(function () use ($orderId) {
            $updated = DB::table('checkout_requests')
                ->where('id', $orderId)
                ->where('payment_method', 'Kreditkarte')
                ->where('payment_status', 'Offen')
                ->where('status', '!=', 'Storniert')
                ->update(['status' => 'Storniert', 'updated_at' => now()]);

            if ($updated !== 1) {
                return;
            }

            $order = DB::table('checkout_requests')->find($orderId);
            foreach (json_decode($order->cart, true) ?: [] as $item) {
                DB::table('product_overrides')
                    ->where('category_key', $item['category_key'] ?? null)
                    ->where('product_handle', $item['product_handle'] ?? null)
                    ->whereNotNull('stock')
                    ->increment('stock', (int) ($item['quantity'] ?? 0));
            }
            if ($order->coupon_code) {
                $coupon = DB::table('coupons')->where('code', $order->coupon_code)->first();
                if ($coupon) {
                    DB::table('coupons')->where('id', $coupon->id)->where('uses', '>', 0)->decrement('uses');
                    if ($order->customer_id) {
                        DB::table('coupon_customer')->where('coupon_id', $coupon->id)->where('customer_id', $order->customer_id)->delete();
                    }
                }
            }
        });
    }

    private static function validSignature(string $payload, string $header): bool
    {
        $secret = (string) config('naturmarkt.payments.stripe_webhook_secret');
        if ($secret === '' || $header === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't') {
                $timestamp = $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        if (! ctype_digit((string) $timestamp) || abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    private static function cents($amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private static function itemSummary(object $order): string
    {
        $items = collect(json_decode($order->cart, true) ?: [])
            ->map(fn ($item) => ($item['quantity'] ?? 1).'× '.($item['name'] ?? 'Produkt'))
            ->implode(', ');

        return mb_strimwidth($items, 0, 480, '…');
    }
}
