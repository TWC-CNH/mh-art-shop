<?php
declare(strict_types=1);

namespace App\Controller;

use App\Catalog;
use App\Config;
use App\Db;
use App\Http;
use App\Log;
use App\RateLimit;
use App\Works;
use Stripe\StripeClient;

/**
 * Kauf eines Werks über Stripe Checkout. Ablauf:
 * 1. Werk in der Datenbank atomar reservieren (nur ein Käufer gleichzeitig)
 * 2. Stripe-Sitzung mit Preis aus der Datenbank anlegen (keine Stripe-Produkte nötig)
 * 3. Nach Zahlung markiert der Webhook das Werk als verkauft; Abbruch oder Ablauf gibt es wieder frei
 */
final class CheckoutController
{
    public const SESSION_COOKIE = 'mh_co';

    public static function stripe(): ?StripeClient
    {
        $c = Config::get();
        if ($c['stripeSecretKey'] === '') {
            return null;
        }
        $opts = ['api_key' => $c['stripeSecretKey']];
        if ($c['stripeApiBase'] !== '') {
            $opts['api_base'] = $c['stripeApiBase']; // nur für Tests gegen einen lokalen Stripe-Ersatz
        }
        // Kurze Netzwerkaussetzer abfangen (stripe-php sendet dabei automatisch Idempotenz-Schlüssel)
        $opts['max_network_retries'] = 2;
        return new StripeClient($opts);
    }

    /**
     * Stripe-Sitzung schließen. Ohne Stripe-Schlüssel wird nicht still „geschlossen“, sondern ein Fehler geworfen –
     * die Aufrufer behandeln das wie ein gescheitertes Schließen (Reservierung bleibt, ehrlicher Hinweis).
     */
    public static function expireSession(string $sessionId): void
    {
        $s = self::stripe();
        if (!$s) {
            throw new \RuntimeException('Stripe nicht eingerichtet: Sitzung kann nicht geschlossen werden');
        }
        try {
            $s->checkout->sessions->expire($sessionId);
        } catch (\Throwable $e) {
            // Stripe schließt nur offene Sitzungen. Ist sie schon abgelaufen (5-Minuten-Puffer, Webhook unterwegs),
            // ist das Ziel erreicht. Abgeschlossen (bezahlt) oder unbekannt bleibt ein Fehler.
            try {
                $status = $s->checkout->sessions->retrieve($sessionId)->status;
            } catch (\Throwable) {
                throw $e;
            }
            if ($status !== 'expired') {
                throw $e;
            }
        }
    }

    /** Eigene Bezahlvorgänge dieses Browsers (Cookie, höchstens 5, durch Punkte getrennt). */
    public static function mySessions(): array
    {
        // höchstens die letzten 5 – das Cookie kommt vom Browser und könnte beliebig lang sein
        return array_slice(array_values(array_filter(explode('.', Http::cookie(self::SESSION_COOKIE)), fn ($s) => (bool) preg_match('/^cs_[A-Za-z0-9_]+$/', $s))), -5);
    }

    public static function isMine(string $sessionId): bool
    {
        foreach (self::mySessions() as $s) {
            if (hash_equals($s, $sessionId)) {
                return true;
            }
        }
        return false;
    }

    private static function rememberSessions(array $ids): void
    {
        $ids = array_slice(array_values(array_unique($ids)), -5);
        Http::setCookie(self::SESSION_COOKIE, '', -1, '/api', 'Lax'); // Überbleibsel mit Pfad /api (frühere Fassung) entfernen
        Http::setCookie(self::SESSION_COOKIE, implode('.', $ids), $ids ? Config::get()['reserveMinutes'] * 60 + 900 : -1, '/', 'Lax');
    }

    /** Antwort für fetch (JSON) oder klassisches Formular (Weiterleitung). */
    private static function reply(string $url, string $error = '', int $status = 303, string $sessionId = ''): never
    {
        if ($sessionId !== '') {
            // Merkt sich die eigene Sitzung, damit man nach "Zurück" im Browser weiterbezahlen kann.
            // So lange gültig wie der Bezahlvorgang (Reservierungsdauer plus Puffer); weitere Käufe in anderen Tabs bleiben erhalten
            self::rememberSessions([...self::mySessions(), $sessionId]);
        }
        if (Http::wantsJson()) {
            Http::jsonOut($error !== '' ? ['error' => $error] : ['url' => $url], $error !== '' ? ($status === 303 ? 400 : $status) : 200);
        }
        Http::redirect($url);
    }

    public static function checkout(): never
    {
        if (Http::method() !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit('Method Not Allowed');
        }
        if (!Http::sameOrigin()) {
            http_response_code(403);
            exit('Forbidden'); // fremde Seiten sollen keine Reservierungen auslösen können
        }
        $cfg = Config::get();
        $raw = Http::json()['slug'] ?? Http::post('slug', 140);
        $slug = is_string($raw) ? mb_substr($raw, 0, 140) : '';
        $back = fn (string $flag) => $cfg['siteUrl'] . '/werk/' . rawurlencode($slug) . "?$flag=1";

        if ($slug === '') {
            self::reply($cfg['siteUrl'] . '/', 'Kein Werk angegeben', 400);
        }
        if ($cfg['demo']) {
            self::reply($back('demo'), 'demo', 409);
        }

        $row = Db::one('SELECT id, reserviert_session, (reserviert_bis > UTC_TIMESTAMP()) AS res FROM werke WHERE slug = ? AND aktiv = 1 AND sichtbar = 1', [$slug]);
        if (!$row) {
            self::reply($cfg['siteUrl'] . '/', 'Werk nicht gefunden', 404);
        }
        $s = self::stripe();

        // Eigene, noch offene Sitzung? Dann einfach dorthin zurück.
        if ((int) $row['res'] && self::isMine((string) $row['reserviert_session'])) {
            try {
                $open = $s->checkout->sessions->retrieve((string) $row['reserviert_session']);
                if ($open->status === 'open' && $open->url) {
                    self::reply($open->url);
                }
                if ($open->status === 'complete') {
                    self::reply($cfg['siteUrl'] . '/danke?session_id=' . rawurlencode((string) $row['reserviert_session']));
                }
                if ($open->status === 'expired') {
                    // eigene Sitzung ist bei Stripe abgelaufen (Webhook noch unterwegs): Reservierung freigeben, neu kaufen
                    Catalog::release((int) $row['id'], (string) $row['reserviert_session']);
                    self::refundCheckoutSlot((string) $row['reserviert_session'], $cfg); // abgelaufener Versuch zählt nicht
                    Db::run('UPDATE bestellungen SET status = \'abgelaufen\' WHERE stripe_session_id = ? AND status = \'offen\'', [(string) $row['reserviert_session']]);
                }
            } catch (\Throwable $e) {
                Log::warn('Eigene Sitzung nicht abrufbar: ' . $e->getMessage());
                self::reply($back('fehler'), 'fehler', 503); // nicht „vergeben“ – es ist ja die eigene Reservierung
            }
        }

        $work = Catalog::bySlug($slug);
        if (!$work || $work['status'] !== 'available' || $work['priceCents'] === null) {
            self::reply($back('vergeben'), 'vergeben', 409);
        }

        // Schon über der Grenze? Dann gar nicht erst reservieren (sonst wäre das Werk für einen Moment blockiert)
        if (RateLimit::attempts('checkout', RateLimit::clientIp(), $cfg['reserveMinutes'] * 60) >= $cfg['limits']['checkoutPerIp']) {
            self::reply($back('zuviele'), 'zuviele', 429);
        }
        // 5 Minuten über der Reservierungsdauer: Stripe verlangt mindestens 30 Minuten Laufzeit, Uhrabweichung und
        // automatische Wiederholungsversuche beim Anlegen dürfen das nicht unterschreiten
        $seconds = $cfg['reserveMinutes'] * 60 + 300;
        $token = Catalog::claim($work['id'], $seconds + 60);
        if ($token === null) {
            self::reply($back('vergeben'), 'vergeben', 409); // zählt nicht gegen die Begrenzung
        }
        // Missbrauchsschutz: Jeder neue Bezahlvorgang reserviert ein Werk. Je IP nur wenige pro Reservierungsdauer.
        $limit = RateLimit::hit('checkout', RateLimit::clientIp(), $cfg['limits']['checkoutPerIp'], $cfg['reserveMinutes'] * 60);
        if (!$limit['ok']) {
            Catalog::release($work['id'], $token);
            self::reply($back('zuviele'), 'zuviele', 429);
        }
        $slot = $limit['id'] ?? null;

        // Nach der Reservierung frisch lesen: Preis, Versand und Maße könnten sich seit dem ersten Lesen geändert haben.
        // Ab jetzt sieht das Atelier die Reservierung und beendet sie bei weiteren Änderungen selbst.
        $fresh = Catalog::bySlug($slug);
        if (!$fresh || $fresh['id'] !== $work['id'] || $fresh['priceCents'] === null) {
            Catalog::release($work['id'], $token);
            RateLimit::undo($slot);
            self::reply($back('vergeben'), 'vergeben', 409);
        }
        $work = $fresh;

        $session = null;
        try {
            // Geheimer Prüfwert nur im Abbruch-Link dieses Bezahlvorgangs; serverseitig an die Sitzung gebunden (s. u.)
            $nonce = bin2hex(random_bytes(16));
            $session = $s->checkout->sessions->create(self::sessionParams($work, $cfg, time() + $seconds, $nonce));
            Db::run('INSERT INTO bestellungen (stripe_session_id, werk_id, betrag_cent, begrenzung_id) VALUES (?, ?, ?, ?)', [$session->id, $work['id'], $work['priceCents'], $slot]);
            if (!Catalog::attachSession($work['id'], $token, $session->id, (int) $session->expires_at, (int) $work['priceCents'])) {
                // Während die Sitzung entstand, wurde das Werk entfernt oder verkauft: Sitzung sofort schließen
                try {
                    $s->checkout->sessions->expire($session->id);
                } catch (\Throwable $e2) {
                    Log::error('Sitzung für vergebenes Werk nicht geschlossen: ' . $e2->getMessage());
                }
                Db::run('UPDATE bestellungen SET status = \'abgelaufen\' WHERE stripe_session_id = ?', [$session->id]);
                Catalog::release($work['id'], $token); // eigene vorläufige Reservierung nicht stehen lassen
                RateLimit::undo($slot);
                self::reply($back('vergeben'), 'vergeben', 409);
            }
        } catch (\Throwable $e) {
            Log::error('Checkout-Fehler: ' . $e->getMessage());
            RateLimit::undo($slot); // kein Bezahlvorgang entstanden: zählt nicht gegen die Begrenzung
            // Aufräumen: Reservierung freigeben (Token oder schon zugeordnete Sitzung) und eine bereits
            // angelegte Stripe-Sitzung schließen, damit sie nicht ohne Bestellung bezahlt werden kann.
            Catalog::release($work['id'], $token);
            if ($session) {
                Catalog::release($work['id'], $session->id);
                try {
                    Db::run('UPDATE bestellungen SET status = \'abgelaufen\' WHERE stripe_session_id = ? AND status = \'offen\'', [$session->id]);
                } catch (\Throwable) {
                }
                try {
                    $s->checkout->sessions->expire($session->id);
                } catch (\Throwable $e2) {
                    Log::error('Stripe-Sitzung konnte nicht geschlossen werden: ' . $e2->getMessage());
                }
            }
            self::reply($back('fehler'), 'fehler', 500);
        }
        // Prüfwert des Abbruch-Links zu dieser Sitzung merken: wer den Link hat, ist der Käufer (Stripe leitet nur ihn dorthin)
        if (!RateLimit::record('abbruch', $session->id . '|' . $nonce)) {
            Log::warn("Prüfwert des Abbruch-Links für {$session->id} nicht gespeichert: Abbruch nur mit Cookie möglich");
        }

        self::reply($session->url, '', 303, $session->id);
    }

    /** Gibt den Platz der Begrenzung je IP zurück, der zu dieser (abgebrochenen/abgelaufenen) Sitzung gehört. */
    private static function refundCheckoutSlot(string $sessionId, array $cfg): void
    {
        // Platz steht an der Bestellung: gilt auch, wenn der Käufer über einen anderen Anschluss abbricht
        try {
            $rid = Db::one('SELECT begrenzung_id FROM bestellungen WHERE stripe_session_id = ?', [$sessionId])['begrenzung_id'] ?? null;
            if ($rid !== null) {
                RateLimit::undo((int) $rid);
                Db::run('UPDATE bestellungen SET begrenzung_id = NULL WHERE stripe_session_id = ?', [$sessionId]);
            }
        } catch (\Throwable $e) {
            Log::warn('Platz der Begrenzung nicht zurückgegeben: ' . $e->getMessage());
        }
    }

    /** Gültigkeit des Prüfwerts im Abbruch-Link (Stripe-Sitzungen laufen höchstens 24 Stunden). */
    private const CANCEL_WINDOW = 86400 + 3600;

    /** Gehört der Prüfwert aus dem Abbruch-Link zu dieser Sitzung? */
    private static function cancelNonceValid(string $sessionId, string $nonce): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $nonce) === 1 && RateLimit::attempts('abbruch', $sessionId . '|' . $nonce, self::CANCEL_WINDOW) > 0;
    }

    private static function sessionParams(array $work, array $cfg, int $expiresAt, string $nonce = ''): array
    {
        $shipEur = Works::shippingFor($work, $cfg);
        [$dMin, $dMax] = array_pad(array_map('intval', explode('-', $cfg['deliveryDays'])), 2, 0);
        $dMin = $dMin ?: 3;
        $dMax = max($dMin, $dMax ?: max($dMin, 7)); // nie kleiner als das Minimum (z. B. DELIVERY_DAYS=10)
        $shipping = [[
            'shipping_rate_data' => [
                'display_name' => 'Versicherter Versand',
                'type' => 'fixed_amount',
                'fixed_amount' => ['amount' => (int) round($shipEur * 100), 'currency' => 'eur'],
                'delivery_estimate' => [
                    'minimum' => ['unit' => 'business_day', 'value' => $dMin],
                    'maximum' => ['unit' => 'business_day', 'value' => $dMax],
                ],
                'tax_behavior' => 'inclusive',
            ],
        ]];
        if ($cfg['pickupEnabled']) {
            $shipping[] = ['shipping_rate_data' => [
                'display_name' => mb_substr($cfg['pickupLabel'], 0, 100),
                'type' => 'fixed_amount',
                'fixed_amount' => ['amount' => 0, 'currency' => 'eur'],
                'tax_behavior' => 'inclusive',
            ]];
        }
        $productData = ['name' => mb_substr($work['title'] . ($work['year'] ? " ({$work['year']})" : ''), 0, 250)];
        $desc = trim(implode(' · ', array_filter([$work['technique'], $work['size'], 'Original, signiert, mit Echtheitszertifikat'])));
        $productData['description'] = mb_substr($desc, 0, 500);
        if (str_starts_with($cfg['siteUrl'], 'https://') && $work['image'] !== '') {
            $productData['images'] = [str_starts_with($work['image'], 'http') ? $work['image'] : $cfg['siteUrl'] . $work['image']];
        }
        $meta = ['werk_id' => (string) $work['id'], 'slug' => $work['slug'], 'title' => mb_substr($work['title'], 0, 450)];

        $params = [
            'mode' => 'payment',
            'submit_type' => 'pay',
            'line_items' => [[
                'quantity' => 1,
                'price_data' => ['currency' => 'eur', 'unit_amount' => $work['priceCents'], 'tax_behavior' => 'inclusive', 'product_data' => $productData],
            ]],
            'success_url' => $cfg['siteUrl'] . '/danke?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $cfg['siteUrl'] . '/api/cancel?session_id={CHECKOUT_SESSION_ID}&slug=' . rawurlencode($work['slug']) . '&n=' . $nonce,
            'expires_at' => $expiresAt,
            'locale' => 'de',
            'billing_address_collection' => 'required',
            'shipping_address_collection' => ['allowed_countries' => $cfg['shippingCountries']],
            'shipping_options' => $shipping,
            'phone_number_collection' => ['enabled' => true],
            'customer_creation' => 'if_required',
            'metadata' => $meta,
            'payment_intent_data' => [
                'description' => mb_substr('Original: ' . $work['title'] . ($work['year'] ? " ({$work['year']})" : ''), 0, 1000),
                'metadata' => ['werk_id' => (string) $work['id'], 'slug' => $work['slug']],
            ],
            'custom_text' => [
                'submit' => ['message' => mb_substr('Unikat, signiert, mit Echtheitszertifikat.' . ($cfg['kleinunternehmer'] ? ' Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.' : '') . " Es gelten die AGB und die Widerrufsbelehrung: {$cfg['siteUrl']}/agb · {$cfg['siteUrl']}/widerruf", 0, 1200)],
                'shipping_address' => ['message' => 'Bitte eine Adresse angeben, an der das Paket persönlich angenommen werden kann. Bei Abholung im Atelier hier einfach Ihre Rechnungsadresse eintragen.'],
            ],
        ];
        if ($cfg['requireTermsConsent']) {
            $params['consent_collection'] = ['terms_of_service' => 'required'];
        }
        if ($cfg['invoiceCreation']) {
            $params['invoice_creation'] = ['enabled' => true];
        }
        if ($cfg['allowPromotionCodes']) {
            $params['allow_promotion_codes'] = true;
        }
        return $params;
    }

    /** Käufer bricht bei Stripe ab: Sitzung schließen, Reservierung sofort freigeben, zurück zum Werk. */
    public static function cancel(): never
    {
        $cfg = Config::get();
        $id = Http::query('session_id');
        $slug = mb_substr(Http::query('slug'), 0, 140);
        $released = false;
        $session = null;
        $s = self::stripe();
        $n = Http::query('n');
        if (!preg_match('/^cs_[A-Za-z0-9_]+$/', $id) && $slug !== '') {
            // Kommt der Platzhalter {CHECKOUT_SESSION_ID} nicht ersetzt an: Sitzung über das Werk finden – nur wenn
            // der geheime Prüfwert aus genau diesem Abbruch-Link zu ihr gehört. Ein Link von einer fremden
            // Seite (nur ?slug=) oder ein alter Link zu einer früheren Sitzung beendet so keinen laufenden Bezahlvorgang.
            $res = (string) (Db::one('SELECT reserviert_session FROM werke WHERE slug = ?', [$slug])['reserviert_session'] ?? '');
            // Bewusst nicht über das Cookie allein: das schickt der Browser auch bei Links von fremden Seiten mit
            $id = $res !== '' && self::cancelNonceValid($res, $n) ? $res : $id;
        }
        // Nur wer den Bezahlvorgang gestartet hat (Cookie mit derselben Sitzung oder Prüfwert aus dem eigenen
        // Abbruch-Link), kann ihn abbrechen. Die Sitzungsnummer allein reicht nicht.
        $mine = preg_match('/^cs_[A-Za-z0-9_]+$/', $id) && (self::isMine($id) || self::cancelNonceValid($id, $n));
        if ($s && $mine) {
            try {
                $session = $s->checkout->sessions->retrieve($id);
                if ($session->status === 'open') {
                    try {
                        $session = $s->checkout->sessions->expire($id);
                    } catch (\Throwable $e) {
                        Log::warn('Abbruch: Sitzung bei Stripe nicht geschlossen: ' . $e->getMessage());
                        // Status neu lesen: vielleicht wurde gerade bezahlt, oder die Sitzung ist doch schon zu
                        try {
                            $session = $s->checkout->sessions->retrieve($id);
                        } catch (\Throwable) {
                            $session = null; // Status unbekannt: nicht freigeben
                        }
                    }
                }
                // Nur freigeben, wenn die Sitzung sicher nicht mehr bezahlt werden kann. Ist sie noch offen (z. B. in einem
                // zweiten Tab) oder unbekannt, bleibt die Reservierung bis zum Ablauf bzw. bis zum Webhook „expired“.
                $werkId = (int) ($session?->metadata['werk_id'] ?? 0);
                if (!$werkId && $session && $slug !== '') {
                    // Sitzung ohne werk_id: über den slug zuordnen (freigegeben wird nur, wenn sie das Werk wirklich reserviert)
                    $werkId = (int) (Db::one('SELECT id FROM werke WHERE slug = ?', [$slug])['id'] ?? 0);
                }
                if ($session && in_array($session->status, ['expired'], true) && $werkId) {
                    $released = Catalog::release($werkId, $id);
                    if (!$released) {
                        // Webhook „expired“ oder Cron war schneller: trotzdem „wieder frei“, wenn das Werk jetzt frei ist
                        $released = (bool) Db::one('SELECT 1 FROM werke WHERE id = ? AND status = \'available\' AND aktiv = 1 AND sichtbar = 1 AND (reserviert_bis IS NULL OR reserviert_bis <= UTC_TIMESTAMP())', [$werkId]);
                    }
                    // Abgebrochener Kauf zählt nicht gegen die Grenze je IP (sonst nach 3 Abbrüchen kein Kauf mehr möglich)
                    self::refundCheckoutSlot($id, $cfg);
                    Db::run('UPDATE bestellungen SET status = \'abgelaufen\' WHERE stripe_session_id = ? AND status = \'offen\'', [$id]);
                }
            } catch (\Throwable $e) {
                Log::warn('Abbruch konnte nicht verarbeitet werden: ' . $e->getMessage());
            }
        }
        // Den Vorgang nur vergessen, wenn er sicher abgelaufen ist. Sonst (Schließen gescheitert, noch offen, Status unbekannt)
        // bleibt er im Cookie: Weiterzahlen und ein zweiter Abbruch bleiben möglich. Ein bezahlter Vorgang bleibt
        // ebenfalls, damit die Danke-Seite im eigenen Browser vollständig bleibt.
        if ($released || !$s || ($session?->status === 'expired')) {
            self::rememberSessions(array_filter(self::mySessions(), fn ($x) => $x !== $id));
        } elseif ($mine && !self::isMine($id)) {
            self::rememberSessions([...self::mySessions(), $id]); // Cookie hatte sie verloren (gleichzeitige Tabs): wieder merken
        }
        // Den Hinweis „Reservierung aufgehoben, wieder frei“ nur zeigen, wenn das auch stimmt
        Http::redirect($slug !== '' ? $cfg['siteUrl'] . '/werk/' . rawurlencode($slug) . ($released ? '?abgebrochen=1' : '') : $cfg['siteUrl'] . '/');
    }

    /** Stripe-Webhook: verkauft / wieder frei. Signatur wird geprüft, jedes Ereignis nur einmal verarbeitet. */
    public static function webhook(): never
    {
        if (Http::method() !== 'POST') {
            http_response_code(405);
            exit('Method Not Allowed');
        }
        $cfg = Config::get();
        // Nur das Webhook-Geheimnis ist nötig: ein leerer STRIPE_SECRET_KEY pausiert das Kaufen, Zahlungsmeldungen
        // (z. B. späte SEPA-Zahlungen) müssen trotzdem verarbeitet werden
        if ($cfg['stripeWebhookSecret'] === '') {
            http_response_code(500);
            exit('Webhook nicht konfiguriert');
        }
        $payload = (string) file_get_contents('php://input');
        try {
            $event = \Stripe\Webhook::constructEvent($payload, (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), $cfg['stripeWebhookSecret']);
        } catch (\Throwable $e) {
            Log::warn('Ungültige Webhook-Signatur: ' . $e->getMessage());
            http_response_code(400);
            exit('Ungültige Signatur');
        }
        // Ereignis beanspruchen: Kommen zwei Zustellungen gleichzeitig, verarbeitet nur eine. „fertig“ wird erst nach
        // Erfolg gesetzt – bricht ein Lauf hart ab (Zeit- oder Speichergrenze), übernimmt eine spätere Zustellung.
        if (Db::run('INSERT IGNORE INTO webhook_events (event_id, typ, fertig) VALUES (?, ?, 0)', [$event->id, $event->type]) === 0) {
            $row = Db::one('SELECT fertig FROM webhook_events WHERE event_id = ?', [$event->id]);
            if ($row && (int) $row['fertig'] === 1) {
                Http::jsonOut(['received' => true, 'duplicate' => true]);
            }
            if (!$row) {
                // Eintrag ist inzwischen weg (die andere Zustellung ist gescheitert): selbst übernehmen
                $taken = Db::run('INSERT IGNORE INTO webhook_events (event_id, typ, fertig) VALUES (?, ?, 0)', [$event->id, $event->type]);
            } else {
                // in Arbeit: nur übernehmen, wenn der andere Lauf seit über 15 Minuten hängt – deutlich länger als der
                // schlimmste Fall eines Laufs (mehrere Stripe-Aufrufe mit je bis zu 3 Versuchen à 80 s), damit nie zwei
                // Läufe dasselbe Ereignis gleichzeitig bearbeiten
                $taken = Db::run('UPDATE webhook_events SET verarbeitet = UTC_TIMESTAMP() WHERE event_id = ? AND fertig = 0 AND verarbeitet <= UTC_TIMESTAMP() - INTERVAL 15 MINUTE', [$event->id]);
            }
            if ($taken === 0) {
                Http::jsonOut(['received' => false, 'busy' => true], 409); // Stripe stellt später erneut zu
            }
        }

        $obj = $event->data->object;
        $werkId = 0;
        if (str_starts_with($event->type, 'checkout.session.')) {
            // Nur Sitzungen, die dieser Shop selbst angelegt hat (eigene Bestellzeile), und das Werk aus dieser Bestellung.
            // Metadaten fremder Sitzungen (Payment Link, Test-/Entwicklungsinstallation auf demselben Stripe-Konto)
            // verkaufen oder reservieren hier nichts.
            try {
                $werkId = !empty($obj->id) ? (int) (Db::one('SELECT werk_id FROM bestellungen WHERE stripe_session_id = ?', [(string) $obj->id])['werk_id'] ?? 0) : 0;
                $meta = (int) ($obj->metadata['werk_id'] ?? 0);
                if (!$werkId) {
                    Log::info("Webhook {$event->type}: Sitzung " . ($obj->id ?? '?') . ' gehört nicht zu diesem Shop, ignoriert');
                } elseif ($meta && $meta !== $werkId) {
                    Log::error("Webhook {$event->type}: Sitzung {$obj->id} gehört laut Bestellung zu Werk $werkId, Metadaten nennen $meta. Ignoriert, bitte prüfen.");
                    $werkId = 0;
                }
            } catch (\Throwable $e) {
                Log::error("Webhook {$event->id}: Zuordnung über die Bestellung fehlgeschlagen: " . $e->getMessage());
                try {
                    Db::run('DELETE FROM webhook_events WHERE event_id = ? AND fertig = 0', [$event->id]);
                } catch (\Throwable) {
                }
                Http::jsonOut(['received' => false], 500); // Stripe stellt erneut zu
            }
        }
        $sid = (string) ($obj->id ?? '');
        try {
            switch ($event->type) {
                // Auch bei verzögerten Zahlarten (z. B. SEPA) sofort als verkauft markieren,
                // damit es niemand zweites kauft. Scheitert die Zahlung später, wird es wieder frei.
                case 'checkout.session.completed':
                case 'checkout.session.async_payment_succeeded':
                    $failedBefore = $event->type === 'checkout.session.completed'
                        && ($obj->payment_status ?? '') !== 'paid'
                        && (Db::one('SELECT status FROM bestellungen WHERE stripe_session_id = ?', [$sid])['status'] ?? '') === 'fehlgeschlagen';
                    if ($failedBefore) {
                        // Zustellung kam nach „Zahlung gescheitert“ an (z. B. erneuter Versuch von Stripe): nicht verkaufen
                        Log::warn("Webhook: verspätetes completed für gescheiterte Zahlung $sid ignoriert");
                        break;
                    }
                    if ($werkId && (Db::one('SELECT status FROM bestellungen WHERE stripe_session_id = ?', [$sid])['status'] ?? '') === 'zurueckgesetzt') {
                        // Matthias hat dieses Werk nach diesem Kauf von Hand wieder auf „Verfügbar“ gestellt (z. B. Widerruf):
                        // die spät eingegangene Zahlung verkauft es nicht erneut und beendet keine fremden Bezahlvorgänge
                        Log::error("ACHTUNG: Zahlung für Sitzung $sid eingegangen, Werk $werkId war inzwischen wieder verfügbar gestellt. Bitte prüfen und ggf. im Stripe-Dashboard erstatten.");
                        Db::run('UPDATE bestellungen SET bezahlt_am = IF(?, UTC_TIMESTAMP(), bezahlt_am) WHERE stripe_session_id = ?', [in_array($obj->payment_status ?? '', ['paid', 'no_payment_required'], true) ? 1 : 0, $sid]);
                        break;
                    }
                    if ($werkId) {
                        $r = Catalog::markSold($werkId, $sid);
                        if ($r['alreadySold']) {
                            Log::error("ACHTUNG: Werk $werkId wurde doppelt bezahlt (Sitzung $sid). Bitte im Stripe-Dashboard erstatten.");
                        }
                        if ($r['expire'] !== null) {
                            try {
                                self::expireSession($r['expire']);
                                Db::run('UPDATE bestellungen SET status = \'abgelaufen\' WHERE stripe_session_id = ? AND status = \'offen\'', [$r['expire']]);
                            } catch (\Throwable $e) {
                                // Der andere Käufer könnte noch bezahlen (seine Reservierung ist schon aufgehoben): laut melden
                                Log::error("ACHTUNG: Offene Sitzung {$r['expire']} nach Verkauf von Werk $werkId nicht geschlossen (" . $e->getMessage() . "). Bitte im Stripe-Dashboard schließen bzw. eine Zahlung darüber erstatten.");
                            }
                        }
                        // 'no_payment_required': z. B. Gutschein über den vollen Betrag – ebenfalls erledigt
                        $paid = in_array($obj->payment_status ?? '', ['paid', 'no_payment_required'], true);
                        Db::run('UPDATE bestellungen SET status = IF(status = \'bezahlt\', status, ?), betrag_cent = COALESCE(?, betrag_cent), bezahlt_am = IF(?, UTC_TIMESTAMP(), bezahlt_am) WHERE stripe_session_id = ?', [$paid ? 'bezahlt' : 'offen', $obj->amount_total ?? null, $paid ? 1 : 0, $sid]);
                    }
                    break;
                case 'checkout.session.async_payment_failed':
                    if ($werkId) {
                        Catalog::markAvailable($werkId, $sid);
                        Catalog::release($werkId, $sid); // kam „failed“ vor „completed“: nur reserviert, nicht verkauft
                        Db::run('UPDATE bestellungen SET status = \'fehlgeschlagen\' WHERE stripe_session_id = ?', [$sid]);
                    }
                    break;
                case 'checkout.session.expired':
                    self::refundCheckoutSlot($sid, $cfg); // nicht bezahlter Versuch zählt nicht gegen die Grenze je IP
                    if ($werkId) {
                        Catalog::release($werkId, $sid);
                        Db::run('UPDATE bestellungen SET status = \'abgelaufen\' WHERE stripe_session_id = ? AND status = \'offen\'', [$sid]);
                    }
                    break;
                default:
                    // charge.refunded u. a.: Werk bleibt bewusst verkauft, bis Matthias es im Atelier wieder freigibt.
                    break;
            }
            Db::run('UPDATE webhook_events SET fertig = 1 WHERE event_id = ?', [$event->id]);
        } catch (\Throwable $e) {
            Log::error("Fehler bei {$event->type}: " . $e->getMessage());
            try {
                Db::run('DELETE FROM webhook_events WHERE event_id = ? AND fertig = 0', [$event->id]); // Stripe soll es erneut zustellen
            } catch (\Throwable) {
            }
            http_response_code(500); // Stripe versucht es dann erneut
            exit('Fehler');
        }
        Http::jsonOut(['received' => true]);
    }
}
