<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class HomeController extends Controller
{
    private ?array $catalogCache = null;
    private ?array $overrideCache = null;
    public function __invoke(): View
    {
        $categories = $this->homeCategories();
        $products = $this->featuredProducts();

        return view('home', compact('categories', 'products'));
    }

    public function honey(): View
    {
        return $this->category('honigsorten');
    }

    public function honeyMix(): View
    {
        return $this->category('honigmix');
    }

    public function beeProducts(): View
    {
        return $this->category('bienenprodukte');
    }

    public function creamsAndSalves(): View
    {
        return $this->category('cremes-salben');
    }

    public function candles(): View
    {
        return $this->category('kerzen');
    }

    public function supplements(): View
    {
        return $this->category('nahrungsergaenzungsmittel');
    }

    public function soaps(): View
    {
        return $this->category('seife');
    }

    public function syrups(): View
    {
        return $this->category('sirup');
    }

    public function miscellaneous(): View
    {
        return $this->category('verschiedenes');
    }

    public function gemstones(): View
    {
        return $this->category('halbedelsteine-co');
    }

    public function product(string $category, string $product): View
    {
        $categoryData = $this->findCategory($category);
        $productData = collect($categoryData['products'])
            ->firstWhere('handle', $product);

        abort_unless($productData, 404);

        $relatedProducts = collect($categoryData['products'])
            ->reject(fn (array $item) => $item['handle'] === $productData['handle'])
            ->take(4)
            ->values()
            ->all();

        $enrichedProduct = $this->enrichProduct($productData, $categoryData);
        $reviews = DB::table('product_reviews')->join('customers','customers.id','=','product_reviews.customer_id')->where(['category_key'=>$category,'product_handle'=>$product,'status'=>'approved'])->select('product_reviews.*','customers.name')->latest('product_reviews.created_at')->get();
        $customerId = session('customer_id');

        return view('product', [
            'category' => $categoryData,
            'product' => $enrichedProduct,
            'relatedProducts' => array_map(fn (array $item) => $this->enrichProduct($item, $categoryData), $relatedProducts),
            'productSchema' => json_encode([
                '@context' => 'https://schema.org',
                '@type' => 'Product',
                'name' => $enrichedProduct['name'],
                'image' => [$enrichedProduct['image']],
                'description' => $enrichedProduct['description'],
                'offers' => [
                    '@type' => 'Offer',
                    'priceCurrency' => 'EUR',
                    'price' => (float) str_replace(',', '.', str_replace('.', '', str_replace(' EUR', '', $enrichedProduct['price']))),
                    'availability' => $enrichedProduct['active'] ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                    'url' => $enrichedProduct['url'],
                ],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'reviews' => $reviews,
            'averageRating' => $reviews->count() ? round($reviews->avg('rating'),1) : null,
            'wishlisted' => $customerId ? DB::table('wishlists')->where(['customer_id'=>$customerId,'category_key'=>$category,'product_handle'=>$product])->exists() : false,
            'canReview' => $customerId ? DB::table('checkout_requests')->where('customer_id',$customerId)->where('cart','like','%"product_handle":"'.$product.'"%')->exists() : false,
        ]);
    }

    public function cart(): View
    {
        return view('cart', [
            'categories' => $this->homeCategories(),
        ]);
    }

    public function search(Request $request): View
    {
        $query = trim((string) $request->query('q'));
        $products = collect($this->catalog())
            ->flatMap(function (array $category) {
                $category = $this->enrichCategory($category);
                return collect($category['products'])->map(fn (array $product) => $this->enrichProduct($product, $category));
            })
            ->when($query !== '', fn ($items) => $items->filter(
                fn (array $product) => Str::contains(Str::lower($product['search'].' '.$product['description']), Str::lower($query))
            ))
            ->values()
            ->all();

        return view('search', [
            'query' => $query,
            'products' => $products,
            'categories' => $this->homeCategories(),
        ]);
    }

    public function searchSuggestions(Request $request)
    {
        $query = Str::lower(trim((string) $request->query('q')));
        if (mb_strlen($query) < 2) {
            return response()->json(['suggestions' => []]);
        }

        $products = collect($this->catalog())->flatMap(function (array $category) {
            $category = $this->enrichCategory($category);
            return collect($category['products'])->map(fn (array $product) => $this->enrichProduct($product, $category));
        });

        $suggestions = $products->map(function (array $product) use ($query) {
            $name = Str::lower($product['name']);
            $contains = Str::contains($name.' '.$product['category'], $query);
            $distance = levenshtein($query, mb_substr($name, 0, max(mb_strlen($query), 1)));
            return ['product' => $product, 'score' => $contains ? 0 : $distance + 10];
        })->filter(fn (array $item) => $item['score'] === 0 || $item['score'] <= 13)
          ->sortBy('score')->take(6)->map(fn (array $item) => [
              'name' => $item['product']['name'],
              'category' => $item['product']['category'],
              'price' => $item['product']['price'],
              'image' => $item['product']['image'],
              'url' => $item['product']['url'],
          ])->values();

        return response()->json(['suggestions' => $suggestions], 200, ['Cache-Control' => 'public, max-age=60']);
    }

    public function sitemap()
    {
        $urls = collect([
            route('home'), route('cart'), route('contact'), route('shipping'),
            route('returns'), route('imprint'), route('privacy'), route('terms'),
        ]);

        foreach ($this->catalog() as $category) {
            $category = $this->enrichCategory($category);
            $urls->push($category['url']);
            foreach ($category['products'] as $product) {
                $urls->push(route('products.show', [$category['key'], $product['handle']]));
            }
        }

        $xml = view('sitemap', ['urls' => $urls->unique()->values()])->render();
        return response($xml, 200, ['Content-Type' => 'application/xml']);
    }

    public function checkoutPage(): View
    {
        $customer = ($id = session('customer_id')) ? DB::table('customers')->find($id) : null;
        $address = $customer ? DB::table('customer_addresses')->where('customer_id', $customer->id)->orderByDesc('is_default')->first() : null;
        return view('checkout', [
            'categories' => $this->homeCategories(),
            'shippingCountries' => config('naturmarkt.shipping.countries', []),
            'payments' => config('naturmarkt.payments'),
            'customer' => $customer,
            'savedAddress' => $address,
        ]);
    }

    public function thankYou(): View
    {
        $order = session('completed_order');
        if ($order) {
            $order['payment_status'] = DB::table('checkout_requests')->where('id', $order['id'])->value('payment_status');
        }

        return view('thank-you', [
            'categories' => $this->homeCategories(),
            'order' => $order,
        ]);
    }

    public function contact(): View
    {
        return $this->infoPage('Kontakt', 'Fragen zu Produkten, Versand oder deiner Bestellung? Schreibe uns eine Nachricht, wir melden uns persönlich zurück.');
    }

    public function shipping(): View
    {
        return $this->infoPage('Versand', 'Wir verpacken deine Naturprodukte sorgfältig. Die Versandkosten werden im Warenkorb automatisch aus Gesamtgewicht und Lieferland berechnet. Ab 60 EUR Bestellwert ist der Versand kostenlos.');
    }

    public function returns(): View
    {
        // Amtliches Muster nach Anlage 1 zu Art. 246a § 1 Abs. 2 Satz 2 EGBGB (Fassung ab 19.06.2026),
        // ausgefüllt nach Gestaltungshinweisen 1b, 2, 3 (Widerrufsfunktion), 4, 5a, 5b ("Sie tragen ...") und 5c.
        $legal = config('naturmarkt.legal');
        $contact = "{$legal['business_name']}, {$legal['owner']}, {$legal['street']}, {$legal['city']}, Telefon: {$legal['phone']}, E-Mail: {$legal['email']}";
        $address = "{$legal['business_name']}, {$legal['owner']}, {$legal['street']}, {$legal['city']}";
        $withdrawalUrl = route('withdrawal.form');

        return $this->legalPage('Widerrufsbelehrung', [
            ['title' => 'Widerrufsrecht', 'text' => "Sie haben das Recht, binnen vierzehn Tagen ohne Angabe von Gründen diesen Vertrag zu widerrufen.\n\n"
                ."Die Widerrufsfrist beträgt vierzehn Tage ab dem Tag, an dem Sie oder ein von Ihnen benannter Dritter, der nicht der Beförderer ist, die Waren in Besitz genommen haben bzw. hat.\n\n"
                ."Um Ihr Widerrufsrecht auszuüben, müssen Sie uns ({$contact}) mittels einer eindeutigen Erklärung (z. B. ein mit der Post versandter Brief oder eine E-Mail) über Ihren Entschluss, diesen Vertrag zu widerrufen, informieren. Sie können dafür das beigefügte Muster-Widerrufsformular verwenden, das jedoch nicht vorgeschrieben ist. "
                ."Sie können Ihr Widerrufsrecht auch online unter {$withdrawalUrl} ausüben. Wenn Sie diese Online-Funktion nutzen, übermitteln wir Ihnen auf einem dauerhaften Datenträger (z. B. durch eine E-Mail) unverzüglich eine Eingangsbestätigung mit Informationen zum Inhalt der Widerrufserklärung sowie dem Datum und der Uhrzeit ihres Eingangs.\n\n"
                .'Zur Wahrung der Widerrufsfrist reicht es aus, dass Sie die Mitteilung über die Ausübung des Widerrufsrechts vor Ablauf der Widerrufsfrist absenden.'],
            ['title' => 'Folgen des Widerrufs', 'text' => 'Wenn Sie diesen Vertrag widerrufen, haben wir Ihnen alle Zahlungen, die wir von Ihnen erhalten haben, einschließlich der Lieferkosten (mit Ausnahme der zusätzlichen Kosten, die sich daraus ergeben, dass Sie eine andere Art der Lieferung als die von uns angebotene, günstigste Standardlieferung gewählt haben), unverzüglich und spätestens binnen vierzehn Tagen ab dem Tag zurückzuzahlen, an dem die Mitteilung über Ihren Widerruf dieses Vertrags bei uns eingegangen ist. Für diese Rückzahlung verwenden wir dasselbe Zahlungsmittel, das Sie bei der ursprünglichen Transaktion eingesetzt haben, es sei denn, mit Ihnen wurde ausdrücklich etwas anderes vereinbart; in keinem Fall werden Ihnen wegen dieser Rückzahlung Entgelte berechnet. '
                ."Wir können die Rückzahlung verweigern, bis wir die Waren wieder zurückerhalten haben oder bis Sie den Nachweis erbracht haben, dass Sie die Waren zurückgesandt haben, je nachdem, welches der frühere Zeitpunkt ist.\n\n"
                ."Sie haben die Waren unverzüglich und in jedem Fall spätestens binnen vierzehn Tagen ab dem Tag, an dem Sie uns über den Widerruf dieses Vertrags unterrichten, an uns ({$address}) zurückzusenden oder zu übergeben. Die Frist ist gewahrt, wenn Sie die Waren vor Ablauf der Frist von vierzehn Tagen absenden.\n\n"
                ."Sie tragen die unmittelbaren Kosten der Rücksendung der Waren.\n\n"
                .'Sie müssen für einen etwaigen Wertverlust der Waren nur aufkommen, wenn dieser Wertverlust auf einen zur Prüfung der Beschaffenheit, Eigenschaften und Funktionsweise der Waren nicht notwendigen Umgang mit ihnen zurückzuführen ist.'],
            ['title' => 'Ausschluss bzw. vorzeitiges Erlöschen des Widerrufsrechts', 'text' => "Das Widerrufsrecht besteht nicht bei Verträgen zur Lieferung von Waren, die schnell verderben können oder deren Verfallsdatum schnell überschritten würde (§ 312g Abs. 2 Nr. 2 BGB).\n\n"
                .'Das Widerrufsrecht erlischt vorzeitig bei Verträgen zur Lieferung versiegelter Waren, die aus Gründen des Gesundheitsschutzes oder der Hygiene nicht zur Rückgabe geeignet sind, wenn ihre Versiegelung nach der Lieferung entfernt wurde (§ 312g Abs. 2 Nr. 3 BGB).'],
            ['title' => 'Muster-Widerrufsformular', 'text' => "(Wenn Sie den Vertrag widerrufen wollen, dann füllen Sie bitte dieses Formular aus und senden Sie es zurück.)\n\n"
                ."– An {$address}, E-Mail: {$legal['email']}:\n\n"
                ."– Hiermit widerrufe(n) ich/wir (*) den von mir/uns (*) abgeschlossenen Vertrag über den Kauf der folgenden Waren (*)/die Erbringung der folgenden Dienstleistung (*)\n\n"
                ."– Bestellt am (*)/erhalten am (*)\n\n"
                ."– Name des/der Verbraucher(s)\n\n"
                ."– Anschrift des/der Verbraucher(s)\n\n"
                ."– Unterschrift des/der Verbraucher(s) (nur bei Mitteilung auf Papier)\n\n"
                ."– Datum\n\n"
                .'(*) Unzutreffendes streichen.'],
        ]);
    }

    public function imprint(): View
    {
        $legal = config('naturmarkt.legal');
        return $this->legalPage('Impressum', [
            ['title' => 'Angaben gemäß § 5 DDG', 'text' => "{$legal['business_name']}\nInhaber/in: {$legal['owner']}\n{$legal['street']}\n{$legal['city']}"],
            ['title' => 'Kontakt', 'text' => "E-Mail: {$legal['email']}\nTelefon: {$legal['phone']}"],
            ['title' => 'Verantwortlich für Inhalte', 'text' => "{$legal['owner']}\nAnschrift wie oben"],
            ['title' => 'Verbraucherstreitbeilegung', 'text' => 'Wir sind nicht bereit oder verpflichtet, an Streitbeilegungsverfahren vor einer Verbraucherschlichtungsstelle teilzunehmen, sofern keine gesetzliche Verpflichtung besteht.'],
        ]);
    }

    public function privacy(): View
    {
        // Entwurf auf Basis der tatsächlichen Verarbeitung im Shop (Stand 11/2026). Nicht anwaltlich geprüft.
        $legal = config('naturmarkt.legal');
        $controller = "{$legal['business_name']}, {$legal['owner']}\n{$legal['street']}\n{$legal['city']}\nTelefon: {$legal['phone']}\nE-Mail: {$legal['email']}";

        return $this->legalPage('Datenschutz', [
            ['title' => 'Verantwortlicher', 'text' => "Verantwortlich für die Datenverarbeitung auf dieser Website im Sinne der Datenschutz-Grundverordnung (DSGVO) ist:\n\n{$controller}"],
            ['title' => 'Überblick', 'text' => 'Wir verarbeiten personenbezogene Daten nur, soweit dies für den Betrieb dieser Website, die Abwicklung deiner Bestellungen und die Kommunikation mit dir erforderlich ist oder du eingewilligt hast. Wir setzen keine Analyse-, Tracking- oder Werbedienste ein und binden keine Inhalte von Drittanbietern (z. B. Schriftarten, Karten, Videos oder Social-Media-Plugins) ein. Alle Schriftarten und Bilder werden von unserem eigenen Server geladen.'],
            ['title' => 'Hosting und Server-Logfiles', 'text' => "Diese Website wird bei der netcup GmbH, Daimlerstraße 25, 76185 Karlsruhe, gehostet. Mit netcup besteht ein Vertrag zur Auftragsverarbeitung nach Art. 28 DSGVO. Die Server stehen in Deutschland.\n\nBei jedem Aufruf der Website speichert der Server automatisch Informationen in Protokolldateien (Server-Logfiles): IP-Adresse, Datum und Uhrzeit des Zugriffs, aufgerufene Seite, übertragene Datenmenge, Referrer-URL sowie Browser und Betriebssystem. Diese Daten sind für die sichere und stabile Bereitstellung der Website technisch erforderlich. Rechtsgrundlage ist Art. 6 Abs. 1 lit. f DSGVO (berechtigtes Interesse an Betrieb und Sicherheit der Website). Die Logfiles werden regelmäßig automatisch gelöscht, sofern sie nicht zur Aufklärung eines konkreten Sicherheitsvorfalls benötigt werden."],
            ['title' => 'SSL-/TLS-Verschlüsselung', 'text' => 'Diese Website nutzt aus Sicherheitsgründen eine SSL-/TLS-Verschlüsselung. Eine verschlüsselte Verbindung erkennst du an „https://“ und dem Schloss-Symbol in der Adresszeile deines Browsers.'],
            ['title' => 'Cookies und Speicherung im Browser', 'text' => "Wir verwenden ausschließlich technisch notwendige Speichertechniken:\n\n– Sitzungs-Cookie: hält deine Anmeldung und Sicherheitsmerkmale (z. B. Schutz vor gefälschten Formularanfragen) während deines Besuchs aufrecht. Es wird nach spätestens zwei Stunden Inaktivität bzw. beim Abmelden ungültig.\n– Lokaler Speicher deines Browsers (Local Storage): speichert deinen Warenkorb, deine Auswahl im Hinweisbanner und die zuletzt angesehenen Produkte. Diese Daten verbleiben auf deinem Gerät und werden erst an uns übertragen, wenn du eine Bestellung absendest.\n– Sitzungsspeicher (Session Storage): merkt sich, ob das Begrüßungsfenster bereits angezeigt wurde.\n\nRechtsgrundlage ist § 25 Abs. 2 Nr. 2 TDDDG, da diese Speicherung für den von dir gewünschten Dienst unbedingt erforderlich ist, sowie Art. 6 Abs. 1 lit. b bzw. f DSGVO. Du kannst gespeicherte Daten jederzeit in deinem Browser löschen."],
            ['title' => 'Bestellungen', 'text' => "Wenn du bei uns bestellst, verarbeiten wir die dafür nötigen Daten: Name, Liefer- und ggf. Rechnungsanschrift, E-Mail-Adresse, optional Telefonnummer, bestellte Waren, Zahlungsart und Bestellhinweise. Rechtsgrundlage ist Art. 6 Abs. 1 lit. b DSGVO (Vertragserfüllung).\n\nNach vollständiger Abwicklung bewahren wir Bestell- und Rechnungsdaten nur so lange auf, wie es handels- und steuerrechtliche Aufbewahrungspflichten vorschreiben (in der Regel acht bis zehn Jahre, Art. 6 Abs. 1 lit. c DSGVO in Verbindung mit § 147 AO und § 257 HGB). Danach werden sie gelöscht."],
            ['title' => 'Kundenkonto', 'text' => 'Du kannst freiwillig ein Kundenkonto anlegen. Dabei speichern wir deinen Namen, deine E-Mail-Adresse, ein verschlüsseltes Passwort, optional Telefonnummer und Lieferadressen, deine Bestellungen sowie deine Wunschliste. Zur Bestätigung deiner E-Mail-Adresse senden wir dir einen Link. Rechtsgrundlage ist Art. 6 Abs. 1 lit. b DSGVO. Du kannst dein Konto jederzeit selbst in deinem Kundenkonto löschen; gesetzliche Aufbewahrungspflichten für Bestelldaten bleiben davon unberührt.'],
            ['title' => 'Zahlung', 'text' => "Bei Zahlung per Überweisung (Vorkasse) verarbeiten wir die Angaben aus deiner Überweisung (Name, Betrag, Verwendungszweck) zur Zuordnung der Zahlung.\n\nWählst du PayPal, erhältst du von uns einen Zahlungslink. Die Zahlung wird dann von der PayPal (Europe) S.à r.l. et Cie, S.C.A., 22–24 Boulevard Royal, L-2449 Luxemburg, abgewickelt; dabei gelten zusätzlich die Datenschutzbestimmungen von PayPal. Wir übermitteln an PayPal nur die für die Zahlung erforderlichen Daten (z. B. Betrag, Bestellnummer, E-Mail-Adresse).\n\nWählst du Kreditkarte, Apple Pay oder Google Pay, leiten wir dich auf eine Bezahlseite von Stripe weiter. Die Zahlung wird von der Stripe Payments Europe, Limited, 1 Grand Canal Street Lower, Grand Canal Dock, Dublin, D02 H210, Irland, abgewickelt. Deine Zahlungsdaten (z. B. Kartennummer) gibst du direkt bei Stripe ein; wir erhalten sie nicht. Wir übermitteln an Stripe Betrag, Bestellnummer, die bestellten Artikel und deine E-Mail-Adresse. Stripe verarbeitet die Daten auch zur Betrugsprävention und kann sie dabei an Stripe, Inc. in den USA übermitteln; Grundlage dafür sind die Standardvertragsklauseln der EU-Kommission bzw. das EU-US Data Privacy Framework. Es gelten zusätzlich die Datenschutzbestimmungen von Stripe (stripe.com/de/privacy).\n\nRechtsgrundlage ist jeweils Art. 6 Abs. 1 lit. b DSGVO."],
            ['title' => 'Versand', 'text' => 'Zur Zustellung deiner Bestellung geben wir deinen Namen und deine Lieferanschrift an das von uns beauftragte Versandunternehmen weiter. Rechtsgrundlage ist Art. 6 Abs. 1 lit. b DSGVO. Deine E-Mail-Adresse oder Telefonnummer geben wir nur mit deiner ausdrücklichen Einwilligung an das Versandunternehmen weiter (z. B. für Zustellbenachrichtigungen).'],
            ['title' => 'E-Mail-Versand und Kontakt', 'text' => 'Bestell-, Konto- und Servicenachrichten versenden wir über den E-Mail-Server unseres Hosters netcup in Deutschland. Wenn du uns per E-Mail oder Telefon kontaktierst, verarbeiten wir deine Angaben zur Bearbeitung deiner Anfrage (Art. 6 Abs. 1 lit. b DSGVO bei vertragsbezogenen Anfragen, sonst Art. 6 Abs. 1 lit. f DSGVO). Wir löschen die Anfrage, sobald sie erledigt ist und keine Aufbewahrungspflichten bestehen.'],
            ['title' => 'Widerruf über die Widerrufsfunktion', 'text' => 'Wenn du einen Vertrag über unsere Funktion „Vertrag widerrufen“ widerrufst, speichern wir deinen Namen, die Angaben zur Bestellung, deine E-Mail-Adresse sowie Datum und Uhrzeit des Eingangs und senden dir eine Eingangsbestätigung. Rechtsgrundlage ist Art. 6 Abs. 1 lit. c DSGVO in Verbindung mit § 356a BGB sowie Art. 6 Abs. 1 lit. b DSGVO für die Rückabwicklung.'],
            ['title' => 'Produktbewertungen', 'text' => 'Angemeldete Kunden können Produkte bewerten. Wir speichern die Bewertung zusammen mit deinem Kundenkonto. Nach Freigabe wird die Bewertung mit deinem Namen öffentlich beim Produkt angezeigt. Rechtsgrundlage ist deine Einwilligung (Art. 6 Abs. 1 lit. a DSGVO), die du jederzeit widerrufen kannst; die Bewertung wird dann entfernt.'],
            ['title' => 'Newsletter', 'text' => 'Wenn du dich für unseren Newsletter einträgst, speichern wir deine E-Mail-Adresse und den Zeitpunkt der Anmeldung. Wir versenden einen Newsletter nur mit deiner Einwilligung (Art. 6 Abs. 1 lit. a DSGVO). Du kannst die Einwilligung jederzeit mit Wirkung für die Zukunft widerrufen, z. B. per E-Mail an uns; deine Adresse wird dann gelöscht.'],
            ['title' => 'Deine Rechte', 'text' => "Du hast das Recht auf Auskunft (Art. 15 DSGVO), Berichtigung (Art. 16), Löschung (Art. 17), Einschränkung der Verarbeitung (Art. 18), Datenübertragbarkeit (Art. 20) und Widerruf erteilter Einwilligungen mit Wirkung für die Zukunft (Art. 7 Abs. 3). Wende dich dazu einfach an {$legal['email']}.\n\nWiderspruchsrecht: Soweit wir Daten auf Grundlage von Art. 6 Abs. 1 lit. f DSGVO verarbeiten, kannst du aus Gründen, die sich aus deiner besonderen Situation ergeben, jederzeit Widerspruch einlegen (Art. 21 DSGVO).\n\nDu hast außerdem das Recht, dich bei einer Datenschutz-Aufsichtsbehörde zu beschweren. Für uns zuständig ist das Bayerische Landesamt für Datenschutzaufsicht (BayLDA), Promenade 18, 91522 Ansbach."],
            ['title' => 'Keine automatisierte Entscheidungsfindung', 'text' => 'Wir nutzen keine automatisierte Entscheidungsfindung einschließlich Profiling im Sinne von Art. 22 DSGVO.'],
        ]);
    }

    public function terms(): View
    {
        return $this->legalPage('Allgemeine Geschäftsbedingungen', [
            ['title' => 'Geltungsbereich', 'text' => 'Diese Bedingungen gelten für Bestellungen von Verbrauchern über diesen Onlineshop. Abweichende Vereinbarungen bedürfen der ausdrücklichen Bestätigung.'],
            ['title' => 'Vertragsschluss', 'text' => 'Die Produktdarstellung ist kein verbindliches Angebot. Mit „Zahlungspflichtig bestellen“ gibst du ein Angebot ab. Der Vertrag kommt mit unserer Auftragsbestätigung oder dem Versand zustande.'],
            ['title' => 'Preise und Versand', 'text' => 'Alle angezeigten Preise sind Endpreise. Versandkosten werden abhängig von Lieferland und Gesamtgewicht vor der Bestellung ausgewiesen.'],
            ['title' => 'Zahlung und Lieferung', 'text' => 'Es gelten die im Checkout angebotenen Zahlungsarten. Lieferzeit und Lieferbeschränkungen werden vor Abschluss der Bestellung angegeben.'],
            ['title' => 'Eigentum und Mängelrechte', 'text' => 'Die Ware bleibt bis zur vollständigen Zahlung unser Eigentum. Es gelten die gesetzlichen Mängelhaftungsrechte.'],
        ], 'Dieser Entwurf ersetzt keine individuelle Rechtsberatung und muss vor dem Verkaufsstart geprüft werden.');
    }

    public function adminOrders(): View
    {
        $orders = DB::table('checkout_requests')->latest()->limit(100)->get();

        return view('admin-orders', [
            'orders' => $orders,
            'categories' => $this->homeCategories(),
            'stats' => [
                'new' => DB::table('checkout_requests')->where('status', 'Neu')->count(),
                'processing' => DB::table('checkout_requests')->where('status', 'In Bearbeitung')->count(),
                'completed' => DB::table('checkout_requests')->where('status', 'Erledigt')->count(),
                'revenue' => (float) DB::table('checkout_requests')->sum('total'),
            ],
        ]);
    }

    public function updateOrderStatus(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:Neu,In Bearbeitung,Erledigt'],
        ]);

        DB::table('checkout_requests')
            ->where('id', $id)
            ->update(['status' => $validated['status'], 'updated_at' => now()]);

        return back()->with('success', 'Status wurde aktualisiert.');
    }

    public function adminProducts(): View
    {
        $products = collect($this->catalog())->flatMap(function (array $category) {
            $category = $this->enrichCategory($category);
            return collect($category['products'])->map(fn (array $product) => $this->enrichProduct($product, $category));
        })->values()->all();

        return view('admin-products', compact('products'));
    }

    public function updateProduct(Request $request, string $category, string $product): RedirectResponse
    {
        $validated = $request->validate([
            'price' => ['required', 'numeric', 'min:0', 'max:99999'],
            'stock' => ['required', 'integer', 'min:0', 'max:999999'],
            'description' => ['nullable', 'string', 'max:10000'],
            'ingredients' => ['nullable', 'string', 'max:10000'],
            'weight_grams' => ['required', 'integer', 'min:1', 'max:20000'],
            'image_url' => ['nullable', 'url', 'max:2000'],
            'image_file' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'active' => ['nullable', 'boolean'],
        ]);

        $this->productFromCatalog($category, $product);

        $imageUrl = $validated['image_url'] ?: null;
        if ($request->hasFile('image_file')) $imageUrl = Storage::url($request->file('image_file')->store('products', 'public'));
        DB::table('product_overrides')->updateOrInsert(
            ['category_key' => $category, 'product_handle' => $product],
            [
                'price' => $validated['price'],
                'stock' => $validated['stock'],
                'description' => $validated['description'] ?: null,
                'ingredients' => $validated['ingredients'] ?: null,
                'weight_grams' => $validated['weight_grams'],
                'image_url' => $imageUrl,
                'active' => $request->boolean('active'),
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );

        return back()->with('success', 'Produkt wurde aktualisiert.');
    }

    public function bulkUpdateProducts(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'products' => ['required', 'array', 'min:1', 'max:250'],
            'products.*' => ['required', 'string', 'max:500'],
            'bulk_action' => ['required', 'in:show,hide,set_stock'],
            'bulk_stock' => ['nullable', 'required_if:bulk_action,set_stock', 'integer', 'min:0', 'max:999999'],
        ]);

        $selectedProducts = collect($validated['products'])->map(function (string $value): array {
            [$category, $product] = array_pad(explode('|', $value, 2), 2, null);
            abort_unless($category && $product, 422, 'Ungültige Produktauswahl.');
            $this->productFromCatalog($category, $product);

            return ['category_key' => $category, 'product_handle' => $product];
        })->unique(fn (array $product) => $product['category_key'].'|'.$product['product_handle'])->values();

        DB::transaction(function () use ($selectedProducts, $validated): void {
            foreach ($selectedProducts as $product) {
                $changes = ['updated_at' => now()];
                if ($validated['bulk_action'] === 'set_stock') {
                    $changes['stock'] = $validated['bulk_stock'];
                } else {
                    $changes['active'] = $validated['bulk_action'] === 'show';
                }

                DB::table('product_overrides')->updateOrInsert($product, $changes);
            }
        });

        $message = match ($validated['bulk_action']) {
            'show' => 'Ausgewählte Produkte wurden eingeblendet.',
            'hide' => 'Ausgewählte Produkte wurden ausgeblendet.',
            'set_stock' => 'Der Lagerbestand der ausgewählten Produkte wurde aktualisiert.',
        };

        return back()->with('success', $message);
    }
    public function storeProduct(Request $request): RedirectResponse
    {
        $d=$request->validate(['category_key'=>['required','string'],'name'=>['required','string','max:180'],'price'=>['required','numeric','min:0'],'stock'=>['required','integer','min:0'],'weight_grams'=>['required','integer','min:1'],'description'=>['nullable','string'],'ingredients'=>['nullable','string'],'allergens'=>['nullable','string'],'image_url'=>['nullable','url'],'featured'=>['nullable','boolean']]);
        abort_unless(isset(config('naturmarkt.categories')[$d['category_key']]),422);
        DB::table('custom_products')->insert([...$d,'handle'=>Str::slug($d['name']),'active'=>true,'featured'=>$request->boolean('featured'),'created_at'=>now(),'updated_at'=>now()]);
        return back()->with('success','Produkt wurde angelegt.');
    }
    public function deleteProduct(string $category,string $product): RedirectResponse
    {
        DB::table('custom_products')->where(['category_key'=>$category,'handle'=>$product])->delete();
        return back()->with('success','Eigenes Produkt wurde gelöscht.');
    }

    public function newsletter(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'company_website' => ['nullable', 'string', 'max:0'],
        ]);

        DB::table('newsletter_requests')->updateOrInsert(
            ['email' => $validated['email']],
            ['updated_at' => now(), 'created_at' => now()]
        );

        return back()->with('success', 'Danke! Deine Anmeldung wurde vorgemerkt.');
    }

    public function checkout(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:80'],
            'street' => ['required', 'string', 'max:255'],
            'postal_code' => ['required', 'string', 'max:20'],
            'city' => ['required', 'string', 'max:120'],
            'country_code' => ['required', 'string', 'in:DE,AT,NL,LU'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'payment_method' => ['required', 'string', 'in:PayPal,Kreditkarte,Ueberweisung'],
            'coupon_code' => ['nullable', 'string', 'max:40'],
            'cart' => ['required', 'array', 'min:1'],
            'cart.*.name' => ['required', 'string', 'max:255'],
            'cart.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'terms_accepted' => ['accepted'],
            'company_website' => ['nullable', 'string', 'max:0'],
        ]);

        $customer = ($customerId = session('customer_id')) ? DB::table('customers')->find($customerId) : null;
        if ($customer) {
            $validated['email'] = $customer->email;
        } else {
            $customerId = null;
        }

        abort_if($validated['payment_method'] === 'Kreditkarte' && ! config('naturmarkt.payments.stripe_enabled'), 422, 'Kreditkartenzahlung wird zum Verkaufsstart aktiviert.');

        $totals = $this->calculateOrderTotals(
            $validated['cart'],
            $validated['country_code'],
            $validated['coupon_code'] ?? null,
        );

        $orderId = DB::table('checkout_requests')->insertGetId([
            'customer_id' => $customerId,
            'customer_name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'],
            'street' => $validated['street'],
            'postal_code' => $validated['postal_code'],
            'city' => $validated['city'],
            'country_code' => $validated['country_code'],
            'address' => trim($validated['street'] . ', ' . $validated['postal_code'] . ' ' . $validated['city'] . ', ' . $validated['country_code']),
            'notes' => $validated['notes'] ?? null,
            'payment_method' => $validated['payment_method'],
            'payment_status' => 'Offen',
            'cart' => json_encode($totals['cart'], JSON_UNESCAPED_UNICODE),
            'weight_grams' => $totals['weight_grams'],
            'subtotal' => $totals['subtotal'],
            'shipping' => $totals['shipping'],
            'discount' => $totals['discount'],
            'coupon_code' => $totals['coupon_code'],
            'total' => $totals['total'],
            'status' => 'Neu',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($totals['cart'] as $item) {
            DB::table('product_overrides')
                ->where('category_key', $item['category_key'])
                ->where('product_handle', $item['product_handle'])
                ->whereNotNull('stock')
                ->decrement('stock', $item['quantity']);
        }
        if ($totals['coupon_id']) {
            DB::table('coupons')->where('id',$totals['coupon_id'])->increment('uses');
            if ($customerId) DB::table('coupon_customer')->insertOrIgnore(['coupon_id'=>$totals['coupon_id'],'customer_id'=>$customerId,'created_at'=>now(),'updated_at'=>now()]);
        }

        $completed = [
            'id' => $orderId,
            'total' => $totals['total'],
            'email' => $validated['email'],
            'payment_method' => $validated['payment_method'],
        ];

        // Kartenzahlung: erst zur Stripe-Bezahlseite; Bestaetigung geht raus, sobald Stripe die Zahlung meldet.
        if ($validated['payment_method'] === 'Kreditkarte') {
            try {
                $paymentUrl = StripeController::createCheckoutSession(DB::table('checkout_requests')->find($orderId));
            } catch (\Throwable $exception) {
                Log::error('Stripe-Bezahlseite konnte nicht erstellt werden.', ['order_id' => $orderId, 'error' => $exception->getMessage()]);
                StripeController::cancelOrder($orderId);

                return response()->json(['message' => 'Die Kartenzahlung ist gerade nicht erreichbar. Bitte versuche es gleich noch einmal oder wähle Überweisung.'], 503);
            }

            session(['completed_order' => $completed]);

            return response()->json([
                'redirect' => $paymentUrl,
                'message' => 'Du wirst zur sicheren Bezahlseite weitergeleitet …',
            ]);
        }

        self::sendOrderEmails($orderId);

        session(['completed_order' => $completed]);

        return response()->json([
            'redirect' => route('checkout.thank-you'),
            'message' => "Danke! Deine Bestellung #{$orderId} wurde gespeichert.",
        ]);
    }

    /** Bestellbestaetigung an Kundschaft und Hinweis an den Shop. Fehler beim Versand brechen nichts ab. */
    public static function sendOrderEmails(int $orderId, ?string $adminNote = null): void
    {
        $order = DB::table('checkout_requests')->find($orderId);
        if (! $order) {
            return;
        }

        $paymentMethod = $order->payment_method === 'Ueberweisung' ? 'Überweisung' : $order->payment_method;
        $paymentLine = $order->payment_status === 'Bezahlt' ? "Zahlung: {$paymentMethod} – bezahlt" : "Zahlungsart: {$paymentMethod}";

        try {
            $summary = "Vielen Dank für deine Bestellung #{$orderId} bei Dein Naturladen.\n\n"
                ."Gesamt: ".number_format((float) $order->total, 2, ',', '.')." EUR\n"
                ."{$paymentLine}\n\n"
                ."Wir melden uns mit den nächsten Schritten.";

            Mail::raw($summary, fn ($message) => $message
                ->to($order->email)
                ->subject("Dein Naturladen – Bestellung #{$orderId}"));

            if ($adminEmail = config('naturmarkt.admin_email')) {
                $text = "Neue Bestellung #{$orderId} von {$order->customer_name}.\n{$paymentLine}"
                    .($adminNote ? "\n\n{$adminNote}" : '');
                Mail::raw($text, fn ($message) => $message
                    ->to($adminEmail)
                    ->subject("Neue Bestellung bei Dein Naturladen #{$orderId}"));
            }
        } catch (\Throwable $exception) {
            Log::warning('Bestell-E-Mail konnte nicht versendet werden.', [
                'order_id' => $orderId,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function calculateOrderTotals(array $requestedCart, string $countryCode, ?string $couponCode): array
    {
        $catalogProducts = collect($this->catalog())
            ->flatMap(function (array $category) {
                $category = $this->enrichCategory($category);
                return collect($category['products'])->map(fn (array $product) => $this->enrichProduct($product, $category));
            })
            ->keyBy('name');

        $cart = collect($requestedCart)->map(function (array $requested) use ($catalogProducts) {
            $product = $catalogProducts->get($requested['name']);
            abort_unless($product, 422, 'Ein Produkt im Warenkorb ist nicht mehr verfügbar.');

            $quantity = (int) $requested['quantity'];
            abort_unless($product['active'], 422, "{$product['name']} ist derzeit nicht verfügbar.");
            abort_if($product['stock'] !== null && $quantity > $product['stock'], 422, "Für {$product['name']} ist nicht genügend Bestand verfügbar.");
            $unitPrice = (float) str_replace(',', '.', str_replace('.', '', str_replace(' EUR', '', $product['price'])));

            return [
                'name' => $product['name'],
                'category_key' => $product['category_key'],
                'product_handle' => $product['handle'],
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'unit_weight_grams' => $product['weight_grams'],
                'line_weight_grams' => $product['weight_grams'] * $quantity,
                'line_total' => round($unitPrice * $quantity, 2),
            ];
        })->values();

        $subtotal = round((float) $cart->sum('line_total'), 2);
        $weightGrams = (int) $cart->sum('line_weight_grams');
        $shippingConfig = config("naturmarkt.shipping.countries.{$countryCode}");
        abort_unless($shippingConfig, 422, 'Das ausgewählte Lieferland wird nicht unterstützt.');

        $weightShipping = $this->shippingPriceForWeight($shippingConfig['rates'], $weightGrams);
        $shipping = $subtotal >= (float) config('naturmarkt.shipping.free_from', 60)
            ? 0.0
            : $weightShipping;

        $normalizedCoupon = strtoupper(trim((string) $couponCode));
        $couponRecord = $normalizedCoupon !== '' ? DB::table('coupons')->where('code',$normalizedCoupon)->where('active',true)->first() : null;
        $legacy = $normalizedCoupon !== '' ? config("naturmarkt.coupons.{$normalizedCoupon}") : null;
        $coupon = $couponRecord ?: ($legacy ? (object) array_merge($legacy,['id'=>null,'minimum_order'=>0,'expires_at'=>null,'max_uses'=>null,'uses'=>0]) : null);
        abort_if($normalizedCoupon !== '' && ! $coupon, 422, 'Der Gutscheincode ist ungültig.');

        abort_if($coupon && $coupon->expires_at && now()->isAfter($coupon->expires_at),422,'Der Gutschein ist abgelaufen.');
        abort_if($coupon && $coupon->max_uses && $coupon->uses >= $coupon->max_uses,422,'Der Gutschein ist aufgebraucht.');
        abort_if($coupon && $subtotal < (float)$coupon->minimum_order,422,'Der Mindestbestellwert wurde nicht erreicht.');
        $discount = $coupon ? ($coupon->type === 'percent' ? round($subtotal*((float)$coupon->value/100),2) : min($subtotal,(float)$coupon->value)) : 0.0;

        return [
            'cart' => $cart->all(),
            'subtotal' => $subtotal,
            'weight_grams' => $weightGrams,
            'shipping' => $shipping,
            'discount' => $discount,
            'coupon_code' => $coupon ? $normalizedCoupon : null,
            'coupon_id' => $coupon?->id,
            'total' => round($subtotal + $shipping - $discount, 2),
        ];
    }

    private function shippingPriceForWeight(array $rates, int $weightGrams): float
    {
        foreach ($rates as $maximumWeight => $price) {
            if ($weightGrams <= (int) $maximumWeight) {
                return (float) $price;
            }
        }

        abort(422, 'Das Gesamtgewicht ist zu hoch. Bitte teile die Bestellung auf oder kontaktiere uns.');
    }

    private function infoPage(string $title, string $text): View
    {
        return view('info-page', [
            'title' => $title,
            'text' => $text,
            'categories' => $this->homeCategories(),
        ]);
    }

    private function legalPage(string $title, array $sections, ?string $notice = null): View
    {
        return view('legal-page', compact('title', 'sections', 'notice'));
    }

    private function category(string $key): View
    {
        $category = $this->findCategory($key);
        $products = array_map(fn (array $product) => $this->enrichProduct($product, $category), $category['products']);

        return view('category', compact('category', 'products'));
    }

    private function findCategory(string $key): array
    {
        $categories = $this->catalog();

        abort_unless(isset($categories[$key]), 404);

        return $this->enrichCategory($categories[$key]);
    }

    private function catalog(): array
    {
        if ($this->catalogCache !== null) return $this->catalogCache;
        $categories=config('naturmarkt.categories', []);
        foreach ($categories as &$category) {
            $category['image'] = $this->imageUrl($category['image'] ?? '');
            $category['products'] = array_map(
                fn (array $product) => ['image' => $this->imageUrl($product['image'] ?? '')] + $product,
                $category['products'] ?? []
            );
        }
        unset($category);
        if(Schema::hasTable('custom_products')) foreach(DB::table('custom_products')->get() as $p) if(isset($categories[$p->category_key])) $categories[$p->category_key]['products'][]=['name'=>$p->name,'handle'=>$p->handle,'price'=>number_format($p->price,2,',','.').' EUR','badge'=>$categories[$p->category_key]['name'],'image'=>$p->image_url?:$categories[$p->category_key]['image'],'description'=>$p->description?:'Ausgewähltes Produkt aus Dein Naturladen.','ingredients'=>$p->ingredients,'weight_grams'=>$p->weight_grams];
        return $this->catalogCache = $categories;
    }

    /** Turns a path relative to public/assets/images into an absolute URL; full URLs pass through. */
    private function imageUrl(string $image): string
    {
        return $image === '' || preg_match('#^(https?:)?//#', $image) ? $image : asset('assets/images/'.ltrim($image, '/'));
    }

    private function homeCategories(): array
    {
        return collect($this->catalog())
            ->map(fn (array $category) => $this->enrichCategory($category))
            ->values()
            ->all();
    }

    private function featuredProducts(): array
    {
        $featured = [
            ['honigsorten', 'waldhonig'],
            ['cremes-salben', 'gesichtsgel-bienengift-gelee-royal'],
            ['sirup', 'honigsirup-mit-echinaceea-propolis'],
            ['seife', 'seife-kaffe-haselnuss'],
            ['kerzen', 'kerze-linde'],
        ];

        return collect($featured)
            ->map(function (array $pair): ?array {
                $category = $this->findCategory($pair[0]);
                $product = collect($category['products'])->firstWhere('handle', $pair[1]);

                return $product ? $this->enrichProduct($product, $category) : null;
            })
            ->filter()
            ->values()
            ->all();
    }

    private function enrichCategory(array $category): array
    {
        $category['url'] = route($category['route']);
        $category['sort_name'] = Str::lower($category['name']);

        return $category;
    }

    private function enrichProduct(array $product, array $category): array
    {
        if ($this->overrideCache === null) {
            $this->overrideCache = Schema::hasTable('product_overrides')
                ? DB::table('product_overrides')->get()->keyBy(fn ($row) => $row->category_key.'|'.$row->product_handle)->all()
                : [];
        }
        $override = $this->overrideCache[$category['key'].'|'.$product['handle']] ?? null;

        if ($override && $override->price !== null) {
            $product['price'] = number_format((float) $override->price, 2, ',', '.').' EUR';
        }

        if ($override) {
            $product['description'] = $override->description ?: $product['description'];
            $product['image'] = $override->image_url ?: $product['image'];
        }

        $product['stock'] = $override?->stock;
        $product['active'] = $override ? (bool) $override->active : true;
        $product['ingredients'] = $override?->ingredients
            ?: ($product['ingredients'] ?? 'Die vollständige Zutatenliste ist auf dem Produktetikett angegeben und wird vor dem Verkaufsstart zusätzlich hier eingetragen.');
        $product['description_incomplete'] = str_ends_with(trim((string) ($product['description'] ?? '')), '...');
        $product['category'] = $category['name'];
        $product['category_key'] = $category['key'];
        $product['weight_grams'] = (int) ($override?->weight_grams ?? $product['weight_grams']
            ?? config("naturmarkt.shipping.category_weights_grams.{$category['key']}")
            ?? config('naturmarkt.shipping.default_product_weight_grams', 500));
        $product['category_url'] = route($category['route']);
        $product['url'] = route('products.show', [$category['key'], $product['handle']]);
        $product['search'] = Str::lower($product['name'] . ' ' . $category['name'] . ' ' . $product['badge']);

        return $product;
    }

    private function productFromCatalog(string $categoryKey, string $handle): array
    {
        $category = $this->findCategory($categoryKey);
        $product = collect($category['products'])->firstWhere('handle', $handle);
        abort_unless($product, 404);

        return $product;
    }
}
