# Paymos PHP SDK — Stablecoin-Zahlungsclient für PHP

[English](README.md) | [简体中文](README.zh-CN.md) | [Русский](README.ru.md) | [Español](README.es.md) | **Deutsch** | [Türkçe](README.tr.md)

Offizielles PHP SDK (`1.11.0`, `Paymos\Version::VERSION`) für die Paymos Merchant API. Akzeptieren Sie USDT (11 Netzwerke: Tron, Ethereum, BSC, Polygon, Arbitrum, Optimism, TON, Avalanche, Solana, NEAR, Plasma) und USDC (10 Netzwerke: Ethereum, BSC, Polygon, Arbitrum, Optimism, Base, Avalanche, Solana, NEAR, Sui) — native Abwicklung ohne automatische Konvertierung.

Geben Sie jedem Kunden ein statisches Wallet — eine dauerhafte Einzahlungsadresse pro Netzwerk, die sich nie ändert — und lesen Sie jede bestätigte Einzahlung aus einem fortsetzbaren Feed aus.

Genau dieses SDK verwenden die offiziellen Plugins für [WooCommerce](https://github.com/paymos-labs/woocommerce), [WHMCS](https://github.com/paymos-labs/whmcs) und [OpenCart](https://github.com/paymos-labs/opencart) unter der Haube. Binden Sie es in ein eigenes PHP-Backend ein und Sie erhalten dieselbe HMAC-Signierung, Webhook-Prüfung und Wiederholungslogik wie in den offiziellen Plugins.

- Dokumentation: [paymos.io/de/docs/server-sdks](https://paymos.io/de/docs/server-sdks)
- API-Zugangsdaten: [app.paymos.io/developers/api](https://app.paymos.io/developers/api)
- Webhook-Dashboard: [app.paymos.io/developers/webhooks](https://app.paymos.io/developers/webhooks)

[![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue)](LICENSE)

[![Video ansehen: Paymos-API-Schnellstart in 10 Minuten — von der Sandbox bis zu signierten Webhooks](https://i.ytimg.com/vi/aHQfHszuRBo/maxresdefault.jpg)](https://www.youtube.com/watch?v=aHQfHszuRBo)

> **Video-Walkthrough (1:22, Untertitel in 6 Sprachen):** [Auf YouTube ansehen](https://www.youtube.com/watch?v=aHQfHszuRBo)

---

## Überblick

Ein schlanker, abhängigkeitsfreier Client für die öffentliche Paymos Merchant API (HMAC-SHA256-Authentifizierung, `snake_case`-JSON, Webhook-Signaturprüfung).

- Kompatibel mit PHP 7.4 / 8.x
- Keine Composer-Laufzeitabhängigkeiten (nutzt `ext-curl`, `ext-hash`, `ext-json`, `ext-openssl`)
- Austauschbare Transportschicht (standardmäßig cURL, Mock für Tests)
- Integrierte Wiederholungsversuche mit exponentiellem Backoff und `Retry-After`-Unterstützung (429 bei jeder Methode; 5xx nur bei idempotenten Methoden)
- Webhook-Signaturprüfung mit Secret-Rotation und Stripe-ähnlicher Kulanzfrist für mehrere Signaturen

---

## Installation

```bash
composer require paymos/php-sdk
```

Oder binden Sie das Verzeichnis `src/` direkt in ein Plugin (z. B. WooCommerce, OpenCart) ein und registrieren Sie `Paymos\` -> `src/` in Ihrem Autoloader.

---

## Schnellstart

### 1. Zugangsdaten abrufen

Gehen Sie im Paymos-Dashboard zu **Developers -> API Keys** (`/developers/api`) und erstellen Sie ein API-Schlüsselpaar. Sie erhalten zwei Zeichenketten:

| Feld | Format | Hinweise |
| --- | --- | --- |
| **API Key** | `pk_test_...` / `pk_live_...` (Payment) | Wird im `Authorization`-Header gesendet |
|  | `rk_test_...` / `rk_live_...` (Payout) |  |
| **API Secret** | `sk_test_...` / `sk_live_...` | Dient zur Berechnung der HMAC-Signatur. Wird niemals über das Netzwerk übertragen. |

Das Segment `_test_` / `_live_` kennzeichnet die Umgebung — einen separaten `X-Environment`-Header gibt es nicht. Reine Sandbox-Endpunkte unter `/v1/sandbox/...` lehnen `_live_`-Schlüssel mit HTTP 403 ab.

### 2. Client initialisieren

```php
use Paymos\Client;
use Paymos\ClientConfig;

$client = new Client(new ClientConfig(
    'pk_test_REPLACE_WITH_YOUR_KEY',     // API Key
    'sk_test_REPLACE_WITH_YOUR_SECRET',  // API Secret
    'https://api.paymos.io',             // Base URL (omit for default)
    30                                   // Request timeout (seconds)
));
```

### 3. Erste Anfrage

```php
$balances = $client->balances()->get();
foreach ($balances as $b) {
    echo $b['currency'] . ': ' . $b['available'] . PHP_EOL;
}
```

Jeder Eintrag zeigt das Gesamtguthaben eines Coins summiert über alle Netzwerke — das Händlerguthaben ist netzwerkunabhängig; das Netzwerk wird erst bei der Auszahlung gewählt.

---

## Katalog, Wechselkurse und Projekt-Zahlungsmethoden

Rufen Sie vor dem Erstellen einer Rechnung den öffentlichen Asset-Katalog, aktuelle Kurse und die Checkout-Konfiguration eines Projekts ab:

```php
// Öffentlicher Asset- und Netzwerkkatalog — GET /v1/catalog (ohne API-Key und HMAC-Header)
$catalog = $client->catalog()->get();

// Aktuelle Krypto-zu-Fiat-Wechselkurse — GET /v1/rates (pk_- oder rk_-Schlüssel)
$rates = $client->rates()->get(array(
    'currency' => array('USDT', 'USDC'),
    'fiat'     => array('USD', 'EUR'),
));

// Zahlungsmethoden und payment_window_seconds eines Projekts — GET /v1/projects/{project_id}/payment-methods (pk_-Schlüssel)
$methods = $client->projects()->paymentMethods('prj_xxxxxxxxxxxx');
echo $methods['payment_window_seconds'] . PHP_EOL;
```

---

## Rechnungen

### Fiat-denominierte Rechnung erstellen

Der Kunde zahlt den angezeigten Kryptobetrag (falls das Netzwerk nicht vorab festgelegt wurde, wählt der Kunde es auf der gehosteten Rechnungsseite aus):

```php
use Paymos\IdempotencyKey;

// Mint the key once per logical order and persist it BEFORE the first
// call; every retry of this order must reuse the same value.
$key = IdempotencyKey::externalOrderId('order');
$this->saveOrderKey($key);

$invoice = $client->invoices()->create(array(
    'project_id'         => 'prj_xxxxxxxxxxxx',
    'amount'             => '49.95',
    'currency'           => 'USD',                // fiat -> network unlocked
    'external_order_id'  => $key,
    // optional:
    // 'customer_fee_percent'    => 0,            // 0..100
    // 'client_id'               => 'cust_42',
));

echo $invoice['payment_url'];   // hosted invoice page
echo $invoice['invoice_id'];    // "inv_..."
```

### Krypto- und netzwerkgebundene Rechnung erstellen

Währung und Netzwerk vorab festlegen:

```php
$invoice = $client->invoices()->create(array(
    'project_id'        => 'prj_xxxxxxxxxxxx',
    'amount'            => '10.00',
    'currency'          => 'USDT',
    'network'           => 'tron',                // network locked
    'external_order_id' => 'order-7f3c',
));
```

### Produktpositionen (`products[]`)

Übergeben Sie ein optionales `'products'`-Array (`1..50` Einträge) an `$client->invoices()->create(...)`, um Kaufdetails auf der gehosteten Checkout-Seite anzuzeigen, oder lassen Sie `'products'` weg (bzw. übergeben Sie `null`) für eine kompatible reine Betragsrechnung (`amount-only`). Jeder Eintrag benötigt `'title'` (<= 200 Unicode-Skalarwerte), eine positive 32-Bit-Ganzzahl `'quantity'` und eine Dezimalzeichenkette `'unit_amount'` (in der Rechnungswährung); `'description'` (Klartext, <= 2000 Skalarwerte) ist optional und sollte bei Abwesenheit oder `null` weggelassen werden.

```php
// 1-item invoice with optional description
$singleInvoice = $client->invoices()->create(array(
    'project_id'        => 'prj_xxxxxxxxxxxx',
    'amount'            => '47.00',
    'currency'          => 'USD',
    'external_order_id' => 'order-product-single',
    'products'          => array(
        array(
            'title'       => 'Studio Pro',
            'description' => 'One-month access',
            'quantity'    => 2,
            'unit_amount' => '24.50',
        ),
    ),
));

// Multi-item cart including a minimal 3-field item (no description)
$cartInvoice = $client->invoices()->create(array(
    'project_id'        => 'prj_xxxxxxxxxxxx',
    'amount'            => '59.00',
    'currency'          => 'USD',
    'external_order_id' => 'order-product-multi',
    'products'          => array(
        array(
            'title'       => 'Studio Pro',
            'description' => 'One-month access',
            'quantity'    => 2,
            'unit_amount' => '24.50',
        ),
        array(
            'title'       => 'Priority Support',
            'quantity'    => 1,
            'unit_amount' => '12.00',
        ),
    ),
));

$orderProducts = isset($cartInvoice['order']['products']) && is_array($cartInvoice['order']['products'])
    ? $cartInvoice['order']['products']
    : array();
foreach ($orderProducts as $item) {
    echo $item['title'] . ' x' . $item['quantity'] . ' @ ' . $item['unit_amount'] . PHP_EOL;
}
```

- **Maßgeblicher `amount`:** `amount` ist der exakte Gesamtbetrag der Bestellung und wird niemals aus `sum(quantity * unit_amount)` neu berechnet.
- **Replay des ersten Erfolgs:** Das erste erfolgreiche Erstellen friert `order['products']` auf der Rechnung ein. Eine Wiederholung derselben `external_order_id` mit unverändertem `(amount, currency, network)` liefert HTTP 200 mit der ursprünglichen Rechnung und `order['products']`, selbst wenn `products` geändert wurde; eine Änderung von `(amount, currency, network)` wirft `ConflictException` (`409 invoice_idempotency_conflict`). Ältere Rechnungen und `amount-only`-Rechnungen lassen `order['products']` weg.
- **Webhooks:** Signierte Rechnungs-Webhooks enthalten kein `products`-Feld.

### CMS-Warenkorbnormalisierung (`InvoicePresentation::normalizeProducts`)

Seit PHP SDK `1.11.0` implementiert `Paymos\Plugin\InvoicePresentation::normalizeProducts(iterable $candidates): ?array` eine gemeinsame Alles-oder-nichts-Warenkorbnormalisierung für PHP-CMS-Integrationen. Der Helfer für Einzelpositionen nimmt vier Argumente entgegen: `InvoicePresentation::normalizeProduct(?string $title, ?string $description, $quantity, ?string $unitAmount): ?array`, wobei `$quantity` ein `int` oder eine positive Ganzzahl als `string` akzeptiert:

```php
use Paymos\Plugin\InvoicePresentation;

$products = InvoicePresentation::normalizeProducts($orderCandidates);
if ($products !== null) {
    $payload['products'] = $products;
}
```

- Entfernt HTML und NUL-Bytes aus `title` und `description`, prüft `1..50` Einträge (`InvoicePresentation::MAX_ITEMS = 50`), positive 32-Bit-Ganzzahl `quantity` (akzeptiert `int` oder positive Ganzzahl als `string`) sowie exakte Dezimalzeichenkette `unit_amount`.
- Leere oder ungültige UTF-8-Werte in `description` werden beim einzelnen Eintrag weggelassen, statt den gesamten Eintrag abzulehnen.
- Wenn der Warenkorb `0` Einträge, `> 50` Einträge enthält oder bei irgendeinem Eintrag die Pflichtfeldprüfung (`title`, `quantity`, `unit_amount`) fehlschlägt, liefert `normalizeProducts()` `null`, sodass die Integration sauber auf eine `amount-only`-Rechnung zurückfällt, statt einen unvollständigen Warenkorb zu senden.

### Rechnung abrufen

```php
$invoice = $client->invoices()->get('inv_xxxxxxxxxxxx');
$status  = $invoice['status'];                    // "awaiting_client" | "confirming" | "paid" | ...
$paid    = $invoice['payment']['paid'] ?? null;   // string decimal, or null
```

### Rechnungen auflisten

Rufen Sie eine einzelne Seite ab oder folgen Sie dem opaken Cursor verzögert (lazy). Wiederholbare Filter wie `status` werden als Arrays übergeben; Query-Schlüssel werden deterministisch nach RFC3986 kodiert und die exakte Query-Zeichenkette ist durch die HMAC-Signatur abgedeckt.

```php
$page = $client->invoices()->listPage(array(
    'project_id' => 'prj_xxxxxxxxxxxx',
    'status'     => array('paid', 'paid_over'),
    'limit'      => 50,
));

foreach ($client->invoices()->iterate(array('status' => array('paid')), 10) as $invoice) {
    echo $invoice['invoice_id'] . PHP_EOL;
}
```

Das zweite Argument von `iterate()` legt eine clientseitige maximale Seitenanzahl fest.

### Rechnung stornieren

Ein nicht leerer Grund (max. 500 Zeichen) ist serverseitig **erforderlich**:

```php
$client->invoices()->cancel('inv_xxxxxxxxxxxx', 'customer abandoned checkout');
```

### Sandbox: Zahlung simulieren

In der Sandbox können Sie eine Rechnung ohne echte On-Chain-Aktivität in einen Endzustand überführen. Dieser Aufruf erfordert einen `pk_test_...`- / `rk_test_...`-Schlüssel. `simulatePayment` erwartet eine **Stadien-Zeichenkette** — der Server berechnet den Betrag automatisch:

| Stadium | Ergebnis |
| --- | --- |
| `'paid'` | Rechnung vollständig bezahlt (`invoice.paid`) |
| `'overpaid'` | Rechnung über den angeforderten Betrag hinaus bezahlt (`invoice.paid_over`) |
| `'underpay'` | Teilzahlung, danach endgültige Unterzahlung (`invoice.underpaid`) |
| `'cancel'` | Rechnung storniert (`invoice.cancelled`) |

```php
$client->invoices()->simulatePayment('inv_xxxxxxxxxxxx', 'paid');
```

---

## Auszahlungen

### Auszahlungsoptionen und Gebührenschätzung

Prüfen Sie mit einem Payout-Schlüssel (`rk_test_...` oder `rk_live_...`) verfügbare Netzwerke, Mindestbeträge, Gebühren, Kontolimits und eine zustandslose Warm/Cold-Schätzung, bevor Sie eine Auszahlung auslösen:

```php
$options = $client->withdrawals()->options();
// $options['items']: verfügbare/pausierte Netzwerke, min_amount, fee, cold_destination_fee
// $options['limits']['whitelist_required']: ob die Adress-Whitelist aktiv ist

$estimate = $client->withdrawals()->estimate(array(
    'currency'            => 'USDT',
    'network'             => 'TRC20',
    'destination_address' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7',
    'amount'              => '50.00',
));
// $estimate['fee'], $estimate['destination_state'] ("warm" | "cold" | "unknown"),
// $estimate['total_debit'], $estimate['blockers']
```

### Auszahlung erstellen

```php
use Paymos\Exception\ConflictException;

try {
    $wd = $client->withdrawals()->create(array(
        'destination_address' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7',
        'network'             => 'TRC20',
        'currency'            => 'USDT',
        'amount'              => '50.00',
        'external_order_id'   => 'payout_2026_05_01_001',
        'max_fee'             => '2.00', // optionale Gebührenobergrenze
    ));
    echo $wd['withdrawal_id'];  // "wdr_..."
} catch (ConflictException $e) {
    if ($e->errorCode() === 'withdrawal_fee_exceeded') {
        // $e->actualFee(), $e->maxFee()
    } elseif ($e->errorCode() === 'withdrawal_idempotency_conflict') {
        // $e->existingWithdrawalId(), $e->conflictingFields()
    }
    throw $e;
}
```

Auszahlungen erfordern einen Payout-Schlüssel (`rk_test_...` oder `rk_live_...`). Ist die optionale Adress-Whitelist unter **Balance** (`/balance`) deaktiviert und für den Payout-Schlüssel eine IP-Allowlist hinterlegt, sind Auszahlungen an jede gültige Zieladresse möglich; sobald die Whitelist aktiviert ist, muss die Zieladresse vorab freigegeben sein, sonst antwortet der Server mit `403 whitelist_required`.

Mit `max_fee` lehnt der Server die Auszahlung per `409 withdrawal_fee_exceeded` (`$e->actualFee()`, `$e->maxFee()`) ab, falls die aktuelle Gebühr darüber liegt. Ein erneuter Aufruf mit derselben `external_order_id` und identischen Parametern liefert HTTP `200` samt `Idempotent-Replayed: true`; abweichende Parameter werfen `ConflictException` (`409 withdrawal_idempotency_conflict`) mit `$e->existingWithdrawalId()` und `$e->conflictingFields()`.

### Abrufen / stornieren / simulieren

```php
$wd = $client->withdrawals()->get('wdr_xxxxxxxxxxxx');

$client->withdrawals()->cancel('wdr_xxxxxxxxxxxx', 'merchant requested');

// Sandbox only:
$client->withdrawals()->simulateCompletion('wdr_xxxxxxxxxxxx');
```

### Auszahlungen auflisten

Listeneinträge enthalten nach dem Broadcast zusätzlich die optionalen Felder `tx_hash` und `explorer_url`:

```php
$page = $client->withdrawals()->listPage(array(
    'status' => array('created', 'pending_review'),
    'limit'  => 20,
));

foreach ($client->withdrawals()->iterate(array('status' => array('completed')), 10) as $withdrawal) {
    echo $withdrawal['withdrawal_id'] . ' ' . ($withdrawal['tx_hash'] ?? '') . ' ' . ($withdrawal['explorer_url'] ?? '') . PHP_EOL;
}
```

---

## Zahlungskanäle

Ein Zahlungskanal ist ein wiederverwendbarer Satz von Einzahlungsadressen für genau einen Zahler — keine Rechnung pro Bestellung, kein Ablaufdatum. Der Zahler behält die Adresse; jede bestätigte Einzahlung erscheint im Feed.

### Kanal erstellen und Netzwerke auslesen

```php
$channel = $client->paymentChannels()->create(array(
    'project_id'  => 'prj_xxxxxxxxxxxx',
    'external_id' => 'customer_42',        // your own stable id for this payer
));

foreach ($channel['networks'] as $rail) {
    if (!isset($rail['address'])) {
        continue;                          // this rail has not provisioned yet
    }

    echo $rail['network'] . ' ' . $rail['address'] . PHP_EOL;

    foreach ($rail['tokens'] as $token) {
        $minimum = isset($token['minimum_deposit']) ? $token['minimum_deposit'] : null;
        echo '  ' . $token['symbol'] . ' min: ' . ($minimum === null ? 'unavailable' : $minimum) . PHP_EOL;
    }
}
```

### Einzahlungs-Feed abrufen

```php
$feed = $client->paymentChannelDeposits()->readPage(array(
    'cursor' => $savedCursor,              // omit (or null) on the very first poll
    'limit'  => 100,
));

foreach ($feed['items'] as $deposit) {
    $pdo->beginTransaction();
    creditDeposit($pdo, $deposit);         // one credit per $deposit['id'], see below
    $pdo->commit();
}

$this->saveCursor($feed['next_cursor']);   // always present, even on an empty page
```

Vier Punkte, über die man stolpert, wenn man annimmt statt nachliest:

- **Das Wiederholen derselben `external_id` liefert denselben Kanal zurück.** Das Paar (`project_id`, `external_id`) ist der Idempotenzschlüssel: Eine Wiederholung antwortet mit `200` und dem bereits bestehenden Kanal statt `201` mit einem Duplikat. Beide Antworten enthalten einen Kanal, daher müssen Sie den Statuscode nie prüfen — `create()` bei jedem Checkout aufzurufen ist sicher, weder ein Duplikat noch ein Fehler.
- **Das Feld `address` eines Netzwerks fehlt, bis die Bereitstellung abgeschlossen ist**, und ändert sich danach nie wieder. Ein fehlendes Feld bedeutet „noch nicht bereit“, nicht „keine Adresse“ — zeigen Sie dem Zahler nur Netzwerke an, die bereits eine Adresse haben.
- **Ein fehlendes `minimum_deposit` bedeutet „derzeit kann kein Mindestbetrag angegeben werden“**, nicht „kein Mindestbetrag“. Es als `0` zu behandeln führt dazu, dass ein Händler Einzahlungen unterhalb des aktuellen Minimums annimmt, die nie gutgeschrieben werden.
- **`next_cursor` ist niemals leer** — nicht einmal auf einer Seite ohne Einträge. Speichern Sie ihn und setzen Sie beim nächsten Abruf dort fort. Iterieren Sie **nicht** bis zu `null`, wie `invoices()->iterate()` eine Liste beendet: Der Feed hat keine letzte Seite, sodass diese Schleife entweder endlos weiterläuft oder schlimmer noch auf der ersten ruhigen Seite abbricht und den Abgleich des Händlers unbemerkt zurückfallen lässt. `confirmed_from` ist nur die Untergrenze für den ersten Abruf — danach übernimmt der gespeicherte Cursor die Fortsetzung.

Aus genau diesem Grund besitzt `readPage()` bewusst kein `iterate()`-Gegenstück. `$feed['blocked']` erscheint nur, wenn eine Position nicht gerendert werden konnte; es enthält `{deposit_id, reason}` und erklärt einen Stillstand, statt ihn zu verursachen — protokollieren Sie es unbedingt, denn ohne diesen Hinweis sieht ein feststeckender Feed genauso aus wie ein ruhiger Tag.

### Sperren, entsperren, simulieren

```php
$client->paymentChannels()->block('pc_xxxxxxxxxxxx');    // returns the updated channel
$client->paymentChannels()->unblock('pc_xxxxxxxxxxxx');

// Sandbox only ('network' is required; stage defaults to 'confirmed'):
$client->paymentChannels()->simulateDeposit('pc_xxxxxxxxxxxx', array(
    'amount'   => '25.00',
    'currency' => 'USDT',
    'network'  => 'TRC20',
));
```

---

## Idempotenz

`invoices.create` und `withdrawals.create` verwenden das `external_order_id`-Feld der Anfrage als Idempotenzschlüssel; `paymentChannels.create` nutzt (`project_id`, `external_id`) auf dieselbe Weise. Ein erneuter Aufruf von `withdrawals.create` mit derselben `external_order_id` und identischen Parametern liefert HTTP `200` mit `Idempotent-Replayed: true` und der vorhandenen Auszahlung; bei abweichenden Parametern wirft das SDK `ConflictException` (`409 withdrawal_idempotency_conflict`) mit `$e->existingWithdrawalId()` und `$e->conflictingFields()`. Nutzen Sie `IdempotencyKey::externalOrderId('prefix')`, um einen UUID-v4-basierten Schlüssel zu erzeugen:

```php
use Paymos\IdempotencyKey;

$key = IdempotencyKey::externalOrderId('wc');   // "wc_550e8400-e29b-41d4-a716-446655440000"
```

Das SDK wiederholt diese POST-Anfragen niemals automatisch; ein unbekanntes Ergebnis — Timeout, Verbindungsabbruch, Absturz nach dem Senden — wird daher durch erneutes Senden mit **derselben** `external_order_id` geklärt. Erzeugen Sie den Schlüssel einmal pro logischer Bestellung, speichern Sie ihn vor dem ersten Aufruf und verwenden Sie ihn über die gesamte Lebensdauer dieser Bestellung wieder. Das Erzeugen eines neuen Schlüssels für die Wiederholung derselben Bestellung umgeht die Idempotenz und löst eine zweite Operation aus — bei Auszahlungen also eine doppelte Auszahlung.

---

## Webhooks

Webhooks werden unter **Developers -> Webhooks** (`/developers/webhooks`) eingerichtet. Das Dashboard erzeugt ein `whsec_...`-Secret, unterstützt Rotation mit Kulanzfrist und bietet ein Zustellungsprotokoll sowie manuelles Replay für jedes Event.

### Übertragungsformat

Der Server stellt jedes Event wie folgt zu:

```
POST <your-url>
Content-Type: application/json
X-Webhook-Signature: t=<unix-seconds>,v1=<hex-hmac>[,v1=<hex-hmac-prev>]

{
  "event_id":   "evt_...",
  "event_type": "invoice.paid",
  "version":    1,
  "occurred_at": 1709000000,
  "data":       { ... InvoiceStatusContract ... }
}
```

Während der Kulanzfrist einer Secret-Rotation erscheinen mehrere `v1=`-Einträge (Stripe-Muster). Das SDK akzeptiert die Nachricht, sobald mindestens eine Signatur gültig ist.

### Verifizieren und verarbeiten

```php
use Paymos\Webhook\InMemoryEventStore;
use Paymos\Webhook\WebhookEventProcessor;
use Paymos\Webhook\WebhookVerifier;
use Paymos\Exception\DuplicateEventException;
use Paymos\Exception\EventInProgressException;
use Paymos\Exception\SignatureMismatchException;
use Paymos\Exception\TimestampSkewException;

$verifier  = new WebhookVerifier('whsec_xxxxxxxxxxxx', 300);
// InMemoryEventStore keeps nothing between requests; see the next section for a
// durable store and for where the order update and the marker commit.
$processor = new WebhookEventProcessor($verifier, new InMemoryEventStore());

$signature = $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '';
$rawBody   = file_get_contents('php://input');

try {
    $event = $processor->process($signature, $rawBody);
    // $event === ['event_id' => '...', 'event_type' => '...', 'data' => [...], ...]
} catch (DuplicateEventException $e) {
    http_response_code(200);  // already processed - ack
    exit;
} catch (EventInProgressException $e) {
    http_response_code(409);  // another delivery is still processing it - Paymos retries
    exit;
} catch (SignatureMismatchException $e) {
    http_response_code(401);
    exit;
} catch (TimestampSkewException $e) {
    http_response_code(401);
    exit;
}

// Map the event to a precise business action and update your order/payout state.
use Paymos\Plugin\StatusMapper;

if (strpos($event['event_type'], 'invoice.') === 0) {
    $action = StatusMapper::invoiceAction($event['event_type']);

    switch ($action) {
        case StatusMapper::ACTION_CONFIRMING:
            // On-chain transfer detected, waiting for confirmations.
            break;
        case StatusMapper::ACTION_AWAITING_PAYMENT:
            // Partial payment received, waiting for the rest.
            break;
        case StatusMapper::ACTION_PAYMENT_COMPLETE:
            // Terminal: invoice paid (or paid_over) - mark order paid, fulfil.
            break;
        case StatusMapper::ACTION_FAIL_ORDER:
            // Terminal: invoice underpaid past deadline.
            break;
        case StatusMapper::ACTION_CANCEL_ORDER:
            // Terminal: invoice expired or cancelled.
            break;
        case StatusMapper::ACTION_IGNORE:
            // Unrecognized / future invoice event - no state change.
            break;
    }
} else {
    $action = StatusMapper::withdrawalAction($event['event_type']);

    switch ($action) {
        case StatusMapper::ACTION_PROCESSING:
            // Withdrawal broadcast on-chain.
            break;
        case StatusMapper::ACTION_COMPLETED:
            // Terminal success.
            break;
        case StatusMapper::ACTION_FAILED:
            // Terminal failure - reversed back to balance.
            break;
        case StatusMapper::ACTION_CANCELLED:
            // Cancelled before broadcast.
            break;
        case StatusMapper::ACTION_IGNORE:
            // Informational event (withdrawal.created).
            break;
    }
}

http_response_code(200);
```

### `InMemoryEventStore` im Produktivbetrieb ersetzen

`InMemoryEventStore` wird bei jedem PHP-Request zurückgesetzt — er eignet sich nur innerhalb eines einzelnen CLI-Prozesses oder für Tests. Implementieren Sie in einem echten Plugin oder Backend (Laravel / WordPress / Symfony) `CommitAwareEventStoreInterface` gegen Ihre Datenbank, damit die `event_id`-Deduplizierung über Requests hinweg funktioniert.

`WebhookEventProcessor::process()` ruft `remember()` auf, **bevor** Ihr Code das Event anwendet; `remember()` ist daher eine Reservierung (Claim) und noch kein Erfolgsnachweis. Der Store muss beides sauber trennen:

- die Reservierung ist atomar — von zwei gleichzeitigen Zustellungen desselben Events erhält genau eine `true` (ein Unique Key leistet das; ein Lesezugriff gefolgt von einem Schreibzugriff nicht);
- das Event wird innerhalb derselben Datenbanktransaktion wie die Bestell- oder Saldenänderung als `committed` markiert, und nur wenn diese Änderung erfolgreich war;
- ein fehlgeschlagener Versuch gibt seine Reservierung wieder frei, damit der von Paymos gesendete Retry verarbeitet wird.

Über `isCommitted()` beantwortet der Prozessor ein bereits abgeschlossenes Event mit `DuplicateEventException` (mit 2xx antworten) und ein reserviertes, aber noch nicht abgeschlossenes Event mit `EventInProgressException` (mit Nicht-2xx antworten, z. B. 409). Paymos räumt jeder Zustellung 10 Sekunden ein und wiederholt bei Fehlern; würde man einen Retry mit 2xx quittieren, während der erste Versuch noch läuft, gälte das Event selbst dann als zugestellt, wenn der erste Versuch anschließend fehlschlägt.

Ein PDO-Store (PostgreSQL-Syntax):

```php
use Paymos\Webhook\CommitAwareEventStoreInterface;

// CREATE TABLE paymos_webhook_events (
//     event_id   text    PRIMARY KEY,
//     committed  boolean NOT NULL DEFAULT false,
//     claimed_at bigint  NOT NULL
// );
// Delete committed rows older than the deduplication TTL (7 days by default)
// from a periodic job.
final class PdoEventStore implements CommitAwareEventStoreInterface
{
    // Longer than one delivery attempt. A claim older than this was left by a
    // crashed attempt and may be taken over by the next delivery.
    const CLAIM_SECONDS = 60;

    private $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function remember($eventId, $ttlSeconds)
    {
        $now = time();
        $claim = $this->pdo->prepare(
            'INSERT INTO paymos_webhook_events (event_id, committed, claimed_at) VALUES (?, false, ?)
             ON CONFLICT (event_id) DO UPDATE SET claimed_at = EXCLUDED.claimed_at
             WHERE paymos_webhook_events.committed = false
               AND paymos_webhook_events.claimed_at < ?'
        );
        $claim->execute(array($eventId, $now, $now - self::CLAIM_SECONDS));

        return $claim->rowCount() === 1;
    }

    public function isCommitted($eventId)
    {
        $read = $this->pdo->prepare('SELECT committed FROM paymos_webhook_events WHERE event_id = ?');
        $read->execute(array($eventId));

        return (bool) $read->fetchColumn();
    }

    // Call inside the transaction that applies the event.
    public function commit($eventId)
    {
        $this->pdo->prepare('UPDATE paymos_webhook_events SET committed = true WHERE event_id = ?')
            ->execute(array($eventId));
    }

    // Call after that transaction was rolled back.
    public function release($eventId)
    {
        $this->pdo->prepare('DELETE FROM paymos_webhook_events WHERE event_id = ? AND committed = false')
            ->execute(array($eventId));
    }
}
```

Der Handler bestätigt die Markierung gemeinsam mit dem fachlichen Effekt:

```php
$store     = new PdoEventStore($pdo);
$processor = new WebhookEventProcessor(new WebhookVerifier('whsec_xxxxxxxxxxxx', 300), $store);

// ... process() and the catch blocks from "Verify and process" above ...

$pdo->beginTransaction();
try {
    applyEvent($pdo, $event);             // your order / balance change, see below
    $store->commit($event['event_id']);   // same connection, same transaction
    $pdo->commit();
} catch (\Throwable $e) {
    $pdo->rollBack();
    $store->release($event['event_id']);
    http_response_code(500);              // Paymos retries the delivery
    exit;
}

http_response_code(200);
```

`event_id` dedupliziert **Zustellungen**, nicht Zahlungen. Paymos erstellt für jeden abonnierten Webhook-Endpunkt ein eigenes Event mit eigener `event_id`, und jedes spätere Event zu derselben Rechnung oder Einzahlung hat ebenfalls eine eigene `event_id`. `applyEvent()` verknüpft die Geldbewegung daher an die fachliche Identität: einen abgesicherten Bestellübergang bei Rechnungs-Events (nur eine unbezahlte Bestellung zu `$event['data']['order']['external_id']` wechselt auf bezahlt) und die Einzahlungs-`id` bei Einzahlungs-Events (nächster Abschnitt).

### Einzahlungs-Events für Zahlungskanäle

Alle drei `payment_channel.deposit.*`-Events tragen jeweils die vollständige Einzahlungsstruktur (dasselbe `snake_case`-Array, das auch `paymentChannelDeposits()->get(...)` liefert) im Feld `data`:

```php
$event = $processor->process($signature, $rawBody);

if ($event['event_type'] === 'payment_channel.deposit.confirmed' && $event['data']['is_final']) {
    creditDeposit($pdo, $event['data']); // inside the handler's transaction above
}
```

Sowohl der Feed als auch der Einzahlungs-Webhook melden dieselben Einzahlungen; daher laufen beide über eine einzige Funktion `creditDeposit`, die über die eigene `id` der Einzahlung (`pcd_...`) und niemals über `event_id` dedupliziert wird (`credited_deposits.deposit_id` ist der Primärschlüssel; PostgreSQL-Syntax):

```php
// Call inside a transaction: the webhook handler's, or one the feed poller opens.
function creditDeposit(\PDO $pdo, array $deposit)
{
    if (!$deposit['is_final'] || $deposit['project_id'] !== MY_PROJECT_ID || $deposit['is_test'] !== MY_IS_TEST) {
        return;
    }

    // A second delivery, a second endpoint's copy, or a re-read feed page
    // inserts nothing, and the balance is not touched again.
    $insert = $pdo->prepare(
        'INSERT INTO credited_deposits (deposit_id, payer, amount) VALUES (?, ?, ?::numeric)
         ON CONFLICT (deposit_id) DO NOTHING'
    );
    $insert->execute(array($deposit['id'], $deposit['payment_channel_external_id'], $deposit['net']));

    if ($insert->rowCount() === 1) {
        $pdo->prepare('UPDATE balances SET amount = amount + ?::numeric WHERE payer = ?')
            ->execute(array($deposit['net'], $deposit['payment_channel_external_id']));
    }
}
```

**`confirming` und `reorged` sind rein hinweisend und können außerhalb der Reihenfolge eintreffen.** Ein `confirming` kann nach dem `confirmed` derselben Einzahlung ankommen, und ein `reorged` kann durch ein späteres `confirmed` abgelöst werden. Schreiben Sie Beträge ausschließlich bei `payment_channel.deposit.confirmed` mit `is_final` gleich `true` gut und lassen Sie niemals zu, dass ein hinweisendes Event eine bereits als bestätigt bekannte Einzahlung zurücksetzt. Eine Gutschrift schon bei `confirming` gibt Waren für Mittel frei, die ein Reorg noch zurückrollen kann.

---

## StatusMapper

`Paymos\Plugin\StatusMapper` übersetzt Webhook-Eventtypen in Aktionen auf Plugin-Seite. Es handelt sich um einen rein statischen Helfer ohne jegliche I/O.

| Methode | Rückgabewert |
| --- | --- |
| `invoiceAction($eventType, $status = null)` | `ACTION_CONFIRMING` / `ACTION_AWAITING_PAYMENT` / `ACTION_PAYMENT_COMPLETE` / `ACTION_FAIL_ORDER` / `ACTION_CANCEL_ORDER` / `ACTION_IGNORE` |
| `withdrawalAction($eventType, $status = null)` | `ACTION_PROCESSING` / `ACTION_COMPLETED` / `ACTION_FAILED` / `ACTION_CANCELLED` / `ACTION_IGNORE` |
| `paymentAction($eventType, $status = null)` | Älterer grober Mapper — fasst alle laufenden Rechnungs-Events zu `ACTION_PROCESSING` zusammen. Verwenden Sie für neuen Code `invoiceAction()`. |

Übergeben Sie `$eventType` aus dem Feld `event_type` der Webhook-Nutzlast. Der optionale Parameter `$status` dient als Fallback für ältere Aufrufer, denen nur die Statuszeichenkette der Rechnung/Auszahlung vorliegt.

---

## Fehlerbehandlung

Jede Nicht-2xx-Antwort wirft `Paymos\Exception\ApiException` (oder eine Unterklasse). Der Server verwendet RFC 9457 „Problem Details“ in zwei Formen.

Ein **einzelner** Fehler ist flach aufgebaut — `code`/`field`/`detail` liegen auf oberster Ebene und werden über `errorCode()`, `field()` und `detail()` ausgelesen:

```json
{
  "type":   "https://paymos.io/docs/errors/codes#insufficient_balance",
  "title":  "Conflict",
  "status": 409,
  "detail": "Insufficient balance.",
  "code":   "insufficient_balance",
  "field":  null
}
```

**Mehrere** Validierungsfehler ergänzen eine `errors[]`-Aufschlüsselung — iterieren Sie über `errors()` für die einzelnen Felder. `errorCode()` und `field()` lesen immer den Request-Fehler der obersten Ebene und ziehen niemals den ersten Feldeintrag nach oben:

```json
{
  "type":   "about:blank",
  "status": 400,
  "title":  "Bad Request",
  "detail": "Validation failed.",
  "code":   "validation_failed",
  "errors": [
    { "code": "field_required", "field": "currency", "message": "Field is required." }
  ]
}
```

```php
use Paymos\Exception\ApiException;
use Paymos\Exception\ConflictException;
use Paymos\Exception\GoneException;
use Paymos\Exception\NotFoundException;
use Paymos\Exception\RateLimitException;
use Paymos\Exception\UnavailableException;
use Paymos\Exception\ValidationException;

try {
    $client->invoices()->create($payload);
} catch (ValidationException $e) {
    foreach ($e->errors() as $err) {
        // $err = ['code' => '...', 'field' => '...|null', 'message' => '...']
    }
} catch (NotFoundException $e) {
    // 404
} catch (ConflictException $e) {
    // 409 - e.g. insufficient_balance. $e->errorCode() / $e->detail() (flat envelope).
} catch (GoneException $e) {
    // 410 - resource is in a terminal state (cancel after Paid, etc.)
} catch (RateLimitException $e) {
    // 429 - SDK retries automatically (any method); surfaces only after RetryPolicy
    // is exhausted. $e->retryAfterSeconds() gives the server's Retry-After hint.
} catch (UnavailableException $e) {
    // 503 - upstream / transient. Retried only on idempotent methods (GET/HEAD);
    // a 503 on a POST surfaces immediately (it may already have taken effect).
} catch (ApiException $e) {
    // any other API error
}
```

Zuordnung von HTTP-Statuscode zu Exception-Klasse (siehe `Paymos\Exception\ApiException::fromResponse`):

| Status | Klasse |
| --- | --- |
| 400 | `ValidationException` |
| 401 | `AuthException` |
| 403 | `PermissionException` |
| 404 | `NotFoundException` |
| 409 | `ConflictException` |
| 410 | `GoneException` |
| 429 | `RateLimitException` |
| 503 | `UnavailableException` |
| Sonstige 5xx | `ServerException` |
| Alles andere | `ApiException` |

### 401 und 403 sind unterschiedliche Probleme

Ein **401** bedeutet, dass die Zugangsdaten fehlen, fehlerhaft formatiert sind oder nicht verifiziert werden können — korrigieren Sie den Schlüssel oder die Systemuhr für die Signierung und brechen Sie weitere Wiederholungen ab.

Ein **403** bedeutet, dass der Schlüssel akzeptiert wurde, aber etwas anderes die Anfrage abgelehnt hat. Dahinter verbergen sich zwei völlig verschiedene Situationen:

- **falscher Schlüsseltyp für diesen Aufruf** — `payout_key_required`, `payment_key_required`, `forbidden`;
- **der Schlüssel stimmt, aber der Konto- oder Projektstatus lehnt ab** — `whitelist_required`, `merchant_suspended`, `widget_inactive`, `terminal_not_enabled`, `not_sandbox`.

Wenn ein Kunde eine Auszahlungsadresse eingibt, die noch nicht auf der Whitelist steht, liegt der zweite Fall vor: Mit Ihren Zugangsdaten ist alles in Ordnung, und deswegen den Bereitschaftsdienst zu alarmieren wäre der falsche Schritt. Werten Sie immer zuerst `errorCode()` aus, bevor Sie Maßnahmen einleiten.

`PermissionException` erbt von `AuthException`, sodass ein vor dieser Aufteilung geschriebener `catch`-Block weiterhin 403 abfängt.

### Wiederholungsversuche

`RetryingTransport` wiederholt Anfragen mit exponentiellem Backoff (Standard: 2 Wiederholungen, 150 ms Basisverzögerung) und respektiert den `Retry-After`-Header des Servers, wenn dieser länger ist als das berechnete Backoff. Die Wiederholungssicherheit berücksichtigt die HTTP-Methode:

- **429** wird für jede Methode wiederholt — das Rate-Limiting greift vor der Verarbeitung der Anfrage, sodass keine Nebenwirkung aufgetreten ist.
- **5xx** wird nur für idempotente Methoden (`GET`/`HEAD`/`OPTIONS`) wiederholt. Ein 5xx bei einem nicht idempotenten `POST` (Stornieren / Simulieren) wird **nicht** wiederholt — die Anfrage könnte serverseitig bereits wirksam geworden sein. Das Erstellen von Rechnungen und Auszahlungen ist zusätzlich über `external_order_id` idempotent abgesichert.

Überschreiben Sie das Verhalten, indem Sie den Client mit einem eigenen Transport instanziieren:

```php
use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Http\CurlTransport;
use Paymos\Http\RetryPolicy;
use Paymos\Http\RetryingTransport;

$client = new Client(
    new ClientConfig('pk_test_...', 'sk_test_...'),
    new RetryingTransport(new CurlTransport(), new RetryPolicy(/* maxRetries */ 4, /* baseMs */ 250))
);
```

---

## Funktionsweise der HMAC-Signierung

Jede authentifizierte Anfrage enthält zwei Header:

```
X-Request-Timestamp: <unix-seconds>
Authorization:       HMAC-SHA256 <apiKey>:<base64-signature>
```

Die signierte Zeichenkette lautet:

```
<timestamp>\n<METHOD>\n<path>\n<query>\n<bodyHash>
```

wobei `bodyHash` der kleingeschriebene Hex-Wert von `sha256(body)` ist (oder die leere Zeichenkette bei Anfragen ohne Body) und die Signatur `base64(HMAC-SHA256(secret, payload))` ergibt.

Replay-Schutz: Der Server lehnt Anfragen ab, deren Zeitstempel mehr als fünf Minuten von seiner eigenen Uhr abweicht — halten Sie die Systemuhr per NTP synchronisiert.

Das SDK erledigt dies automatisch in `Paymos\Http\RequestSigner` und `Paymos\Resources\BaseResource::requestJson`. Sie müssen Anfragen nicht manuell signieren, aber die Hilfsklassen sind öffentlich, sodass Sie eigene Werkzeuge nach demselben Schema bauen können.

---

## Tests

Das SDK enthält einen kompakten xUnit-ähnlichen Testrunner. So führen Sie die Testsuite in einem sauberen PHP-7.4-Image aus:

```bash
docker run --rm -v "$(pwd):/sdk" -w /sdk php:7.4-cli php tests/run.php
```

In Ihren eigenen Tests können Sie `Paymos\Http\MockTransport` in den Client einsetzen, um echte HTTP-Anfragen zu vermeiden:

```php
use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Http\MockTransport;
use Paymos\Http\HttpResponse;

$transport = new MockTransport(array(
    new HttpResponse(200, '{"invoice_id":"inv_123","status":"awaiting_client"}', array()),
));
$client = new Client(new ClientConfig('pk_test_a', 'sk_test_b'), $transport);
$client->invoices()->get('inv_123');

print_r($transport->requests());  // captured method/url/headers/body
```

---

## Kompatibilität

| Komponente | Version |
| --- | --- |
| PHP | 7.4 - 8.3+ |
| Erforderliche Erweiterungen | curl, hash, json, openssl |
| API-Oberfläche | `/v1/*` |

Das SDK verwendet keine Sprachfunktionen jenseits der PHP-7.4-Syntax, sodass es unverändert in ältere WooCommerce- / OpenCart-Installationen integriert werden kann.

---

## Support

- Dokumentation: [paymos.io/de/docs/quick-start](https://paymos.io/de/docs/quick-start)
- API-Zugangsdaten: [app.paymos.io/developers/api](https://app.paymos.io/developers/api)
- Webhook-Dashboard: [app.paymos.io/developers/webhooks](https://app.paymos.io/developers/webhooks)
- Details zur Authentifizierung: [paymos.io/de/docs/authentication](https://paymos.io/de/docs/authentication)
- Webhook-Verifizierung: [paymos.io/de/docs/webhooks/verify](https://paymos.io/de/docs/webhooks/verify)
- Webhook-Wiederholungsplan: [paymos.io/de/docs/webhooks/retry](https://paymos.io/de/docs/webhooks/retry)
- Fehlerkatalog: [paymos.io/de/docs/errors](https://paymos.io/de/docs/errors)
- Sandbox-Leitfaden: [paymos.io/de/docs/testing](https://paymos.io/de/docs/testing)
- Status: [paymos.io/de/status](https://paymos.io/de/status)
- Issues: [github.com/paymos-labs/php-sdk/issues](https://github.com/paymos-labs/php-sdk/issues)
- E-Mail: [support@paymos.io](mailto:support@paymos.io)

---

## Changelog

Siehe [CHANGELOG.md](CHANGELOG.md) — oder durchsuchen Sie den öffentlichen Release-Verlauf unter [paymos.io/de/changelog](https://paymos.io/de/changelog).

---

## Lizenz

MIT — siehe [LICENSE](LICENSE).
