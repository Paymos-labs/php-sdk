# SDK de Paymos para PHP — cliente de pagos con stablecoins para PHP

[English](README.md) | [简体中文](README.zh-CN.md) | [Русский](README.ru.md) | **Español** | [Deutsch](README.de.md) | [Türkçe](README.tr.md)

SDK oficial de PHP (`1.11.0`, `Paymos\Version::VERSION`) para la Paymos Merchant API. Acepta USDT (11 redes: Tron, Ethereum, BSC, Polygon, Arbitrum, Optimism, TON, Avalanche, Solana, NEAR, Plasma) y USDC (10 redes: Ethereum, BSC, Polygon, Arbitrum, Optimism, Base, Avalanche, Solana, NEAR, Sui) — liquidación nativa, sin conversión automática.

Asigna a cada cliente una cartera estática — una dirección de depósito permanente por red que nunca cambia — y lee cada depósito confirmado desde un flujo reanudable.

Es el mismo SDK que utilizan internamente los plugins oficiales de [WooCommerce](https://github.com/paymos-labs/woocommerce), [WHMCS](https://github.com/paymos-labs/whmcs) y [OpenCart](https://github.com/paymos-labs/opencart). Intégralo en tu propio backend PHP y obtendrás exactamente la misma firma HMAC, verificación de webhooks y lógica de reintentos que incorporan los plugins oficiales.

- Documentación: [paymos.io/es/docs/server-sdks](https://paymos.io/es/docs/server-sdks)
- Credenciales de API: [app.paymos.io/developers/api](https://app.paymos.io/developers/api)
- Panel de webhooks: [app.paymos.io/developers/webhooks](https://app.paymos.io/developers/webhooks)

[![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue)](LICENSE)

[![Ver vídeo: inicio rápido de la API de Paymos en 10 minutos — del entorno sandbox a webhooks firmados](https://i.ytimg.com/vi/aHQfHszuRBo/maxresdefault.jpg)](https://www.youtube.com/watch?v=aHQfHszuRBo)

> **Recorrido en vídeo (1:22, subtítulos en 6 idiomas):** [Ver en YouTube](https://www.youtube.com/watch?v=aHQfHszuRBo)

---

## Qué es

Un cliente ligero y sin dependencias para la Paymos Merchant API pública (autenticación HMAC-SHA256, JSON en `snake_case`, verificación de firmas de webhook).

- Compatible con PHP 7.4 / 8.x
- Sin dependencias de Composer en tiempo de ejecución (utiliza `ext-curl`, `ext-hash`, `ext-json`, `ext-openssl`)
- Transporte intercambiable (cURL por defecto, mock para pruebas)
- Reintentos integrados con backoff exponencial y soporte de `Retry-After` (429 en cualquier método; 5xx solo en métodos idempotentes)
- Verificación de firma de webhook con soporte para rotación de secretos y periodo de gracia con múltiples firmas al estilo de Stripe

---

## Instalación

```bash
composer require paymos/php-sdk
```

También puedes incluir el directorio `src/` directamente dentro de un plugin (por ejemplo, WooCommerce u OpenCart) y registrar `Paymos\` -> `src/` en tu autoloader.

---

## Inicio rápido

### 1. Obtén tus credenciales

En el panel de Paymos ve a **Developers -> API Keys** (`/developers/api`) y crea una credencial de API. Recibirás dos cadenas:

| Campo | Formato | Notas |
| --- | --- | --- |
| **API Key** | `pk_test_...` / `pk_live_...` (Payment) | Se envía en la cabecera `Authorization` |
|  | `rk_test_...` / `rk_live_...` (Payout) |  |
| **API Secret** | `sk_test_...` / `sk_live_...` | Se utiliza para calcular la firma HMAC. Nunca se envía por la red. |

El segmento `_test_` / `_live_` identifica el entorno — no existe una cabecera `X-Environment` separada. Los endpoints exclusivos de sandbox bajo `/v1/sandbox/...` rechazan claves `_live_` con HTTP 403.

### 2. Inicializa el cliente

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

### 3. Primera solicitud

```php
$balances = $client->balances()->get();
foreach ($balances as $b) {
    echo $b['currency'] . ': ' . $b['available'] . PHP_EOL;
}
```

Cada entrada representa el saldo total de una moneda sumado a través de todas las redes: el saldo del comercio es independiente de la red, y la red se elige únicamente al retirar fondos.

---

## Catálogo, tipos de cambio y métodos de pago

Consulta el catálogo público de activos, los tipos de cambio vigentes y la configuración de cobro de un proyecto antes de crear una factura:

```php
// Catálogo público de activos y redes — GET /v1/catalog (sin clave API ni cabeceras HMAC)
$catalog = $client->catalog()->get();

// Tipos de cambio cripto-fiat — GET /v1/rates (clave pk_ o rk_)
$rates = $client->rates()->get(array(
    'currency' => array('USDT', 'USDC'),
    'fiat'     => array('USD', 'EUR'),
));

// Métodos de pago del proyecto y payment_window_seconds — GET /v1/projects/{project_id}/payment-methods (clave pk_)
$methods = $client->projects()->paymentMethods('prj_xxxxxxxxxxxx');
echo $methods['payment_window_seconds'] . PHP_EOL;
```

---

## Facturas

### Crear una factura denominada en moneda fiat

El cliente paga el importe equivalente en criptomoneda mostrado en pantalla (la red se selecciona en la página de factura alojada si no se fijó previamente):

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

### Crear una factura bloqueada por activo y red

Preselecciona tanto la moneda como la red:

```php
$invoice = $client->invoices()->create(array(
    'project_id'        => 'prj_xxxxxxxxxxxx',
    'amount'            => '10.00',
    'currency'          => 'USDT',
    'network'           => 'tron',                // network locked
    'external_order_id' => 'order-7f3c',
));
```

### Líneas de producto (`products[]`)

Pasa un arreglo opcional `'products'` (`1..50` elementos) en `$client->invoices()->create(...)` para mostrar el contexto de la compra en el checkout alojado, u omite `'products'` (o pasa `null`) para una factura compatible solo con importe (`amount-only`). Cada elemento requiere `'title'` (<= 200 valores escalares Unicode), entero positivo de 32 bits `'quantity'` y cadena decimal `'unit_amount'` (en la divisa de la factura); `'description'` (texto plano, <= 2000 valores escalares) es opcional y debe omitirse cuando falta o es `null`.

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

- **`amount` autoritativo:** `amount` es el total exacto del pedido y nunca se recalcula a partir de `sum(quantity * unit_amount)`.
- **Repetición del primer éxito:** la primera creación exitosa congela `order['products']` en la factura. Repetir el mismo `external_order_id` con `(amount, currency, network)` sin cambios devuelve HTTP 200 con la factura y `order['products']` originales, incluso si `products` ha cambiado; modificar `(amount, currency, network)` lanza `ConflictException` (`409 invoice_idempotency_conflict`). Las facturas heredadas y `amount-only` omiten `order['products']`.
- **Webhooks:** los webhooks de factura firmados omiten `products`.

### Normalización de carrito para CMS (`InvoicePresentation::normalizeProducts`)

Desde el SDK de PHP `1.11.0`, `Paymos\Plugin\InvoicePresentation::normalizeProducts(iterable $candidates): ?array` implementa una normalización de carrito compartida de todo o nada para integraciones de CMS en PHP. El ayudante para un solo artículo acepta cuatro argumentos: `InvoicePresentation::normalizeProduct(?string $title, ?string $description, $quantity, ?string $unitAmount): ?array`, donde `$quantity` acepta `int` o una cadena `string` con entero positivo:

```php
use Paymos\Plugin\InvoicePresentation;

$products = InvoicePresentation::normalizeProducts($orderCandidates);
if ($products !== null) {
    $payload['products'] = $products;
}
```

- Elimina HTML y bytes NUL de `title` y `description`, valida entre `1` y `50` artículos (`InvoicePresentation::MAX_ITEMS = 50`), `quantity` como entero positivo de 32 bits (aceptando `int` o `string` entero positivo) y `unit_amount` como cadena decimal exacta.
- Los valores de `description` vacíos o con UTF-8 inválido se omiten de ese artículo individual en lugar de rechazar todo el artículo.
- Si el carrito tiene `0` artículos, más de `50` artículos o cualquier artículo falla la validación de campos obligatorios (`title`, `quantity`, `unit_amount`), `normalizeProducts()` devuelve `null` para que la integración recurra limpiamente a una factura `amount-only` en vez de enviar un carrito parcial.

### Obtener una factura

```php
$invoice = $client->invoices()->get('inv_xxxxxxxxxxxx');
$status  = $invoice['status'];                    // "awaiting_client" | "confirming" | "paid" | ...
$paid    = $invoice['payment']['paid'] ?? null;   // string decimal, or null
```

### Listar facturas

Obtén una sola página o recorre de forma diferida el cursor opaco. Los filtros repetibles como `status` se pasan como arreglos; las claves de consulta se codifican de forma determinista según RFC3986 y la cadena de consulta exacta queda cubierta por la firma HMAC.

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

El segundo argumento de `iterate()` es el límite máximo de páginas en el lado del cliente.

### Cancelar una factura

El servidor **exige** un motivo no vacío (máximo 500 caracteres):

```php
$client->invoices()->cancel('inv_xxxxxxxxxxxx', 'customer abandoned checkout');
```

### Sandbox: simular un pago

En sandbox puedes llevar una factura a un estado terminal sin actividad real en cadena. Esta llamada requiere una clave `pk_test_...` / `rk_test_...`. `simulatePayment` recibe una **cadena de etapa** — el servidor calcula el importe automáticamente:

| Etapa | Resultado |
| --- | --- |
| `'paid'` | factura pagada por completo (`invoice.paid`) |
| `'overpaid'` | factura pagada por encima del importe solicitado (`invoice.paid_over`) |
| `'underpay'` | pago parcial seguido de pago insuficiente final (`invoice.underpaid`) |
| `'cancel'` | factura cancelada (`invoice.cancelled`) |

```php
$client->invoices()->simulatePayment('inv_xxxxxxxxxxxx', 'paid');
```

---

## Retiros

### Opciones y estimación de comisión

Usa una clave Payout (`rk_test_...` o `rk_live_...`) para consultar redes disponibles, mínimos, comisiones, límites de la cuenta y una estimación sin estado (destino `warm`/`cold`) antes de enviar un retiro:

```php
$options = $client->withdrawals()->options();
// $options['items']: redes disponibles/pausadas, min_amount, fee, cold_destination_fee
// $options['limits']['whitelist_required']: indica si la lista blanca de direcciones está activa

$estimate = $client->withdrawals()->estimate(array(
    'currency'            => 'USDT',
    'network'             => 'TRC20',
    'destination_address' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7',
    'amount'              => '50.00',
));
// $estimate['fee'], $estimate['destination_state'] ("warm" | "cold" | "unknown"),
// $estimate['total_debit'], $estimate['blockers']
```

### Crear un retiro

```php
use Paymos\Exception\ConflictException;

try {
    $wd = $client->withdrawals()->create(array(
        'destination_address' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7',
        'network'             => 'TRC20',
        'currency'            => 'USDT',
        'amount'              => '50.00',
        'external_order_id'   => 'payout_2026_05_01_001',
        'max_fee'             => '2.00', // límite máximo de comisión opcional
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

Los retiros requieren una clave Payout (`rk_test_...` o `rk_live_...`). Mientras la lista blanca opcional de **Balance** (`/balance`) esté desactivada y la clave Payout tenga una lista de IP permitidas configurada, puedes retirar a cualquier dirección válida; una vez activada la lista blanca, la dirección de destino debe estar incluida previamente o el servidor devolverá `403 whitelist_required`.

El parámetro opcional `max_fee` rechaza el retiro con `409 withdrawal_fee_exceeded` (`$e->actualFee()`, `$e->maxFee()`) si la comisión real supera ese tope. Repetir `external_order_id` con los mismos parámetros devuelve HTTP `200` con `Idempotent-Replayed: true`; cambiar parámetros bajo el mismo `external_order_id` lanza `ConflictException` (`409 withdrawal_idempotency_conflict`) con `$e->existingWithdrawalId()` y `$e->conflictingFields()`.

### Obtener / cancelar / simular

```php
$wd = $client->withdrawals()->get('wdr_xxxxxxxxxxxx');

$client->withdrawals()->cancel('wdr_xxxxxxxxxxxx', 'merchant requested');

// Sandbox only:
$client->withdrawals()->simulateCompletion('wdr_xxxxxxxxxxxx');
```

### Listar retiros

Los elementos del listado incluyen los campos opcionales `tx_hash` y `explorer_url` una vez difundida la transacción:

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

## Canales de pago

Un canal de pago es el conjunto reutilizable de direcciones de depósito de un pagador: sin factura por pedido y sin caducidad. El pagador conserva la dirección y cada depósito confirmado aparece en el flujo.

### Crear un canal y leer sus redes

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

### Consultar periódicamente el flujo de depósitos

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

Cuatro detalles que suelen causar problemas si se hacen suposiciones:

- **Repetir el mismo `external_id` devuelve el mismo canal.** El par (`project_id`, `external_id`) es la clave de idempotencia: una repetición responde con `200` y el canal ya existente en lugar de `201` con un duplicado. Ambas respuestas son un canal, así que nunca necesitas inspeccionar el código de estado: llamar a `create()` en cada checkout es seguro, no crea duplicados ni produce errores.
- **El campo `address` de una red está ausente hasta que esa red termina su aprovisionamiento**, y nunca cambia una vez que aparece. Ausente significa «todavía no», no «sin dirección»: muestra al pagador únicamente las redes que ya tienen dirección.
- **Un `minimum_deposit` ausente significa «no podemos cotizar un mínimo en este momento»**, no «no hay mínimo». Tratar su ausencia como `0` hace que un comercio acepte un depósito por debajo del mínimo vigente que nunca se acreditará.
- **`next_cursor` nunca está vacío** — ni siquiera en una página sin elementos. Guárdalo y reanuda desde ahí en la siguiente consulta. **No** iteres hasta que sea `null` como termina `invoices()->iterate()` una lista: el flujo no tiene última página, así que ese bucle o gira infinitamente o, peor aún, se detiene en la primera página vacía dejando la conciliación del comercio retrasada en silencio. `confirmed_from` solo es el límite inferior de la primera consulta; a partir de entonces, el cursor almacenado es el mecanismo de reanudación.

Precisamente por ese motivo `readPage()` no tiene un método complementario `iterate()`. `$feed['blocked']` solo aparece cuando una posición no pudo renderizarse; contiene `{deposit_id, reason}` y explica un atasco en lugar de causarlo, así que regístralo en tus logs — sin él, quedar atascado se ve exactamente igual que un día tranquilo.

### Bloquear, desbloquear y simular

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

## Idempotencia

`invoices.create` y `withdrawals.create` utilizan `external_order_id` como clave de idempotencia; `paymentChannels.create` utiliza (`project_id`, `external_id`) del mismo modo. Repetir `withdrawals.create` con el mismo `external_order_id` y parámetros idénticos devuelve HTTP `200` con `Idempotent-Replayed: true` y el retiro existente; si los parámetros difieren, el servidor responde `409 withdrawal_idempotency_conflict` (`$e->existingWithdrawalId()`, `$e->conflictingFields()`). Usa `IdempotencyKey::externalOrderId('prefix')` para generar una clave basada en UUID v4:

```php
use Paymos\IdempotencyKey;

$key = IdempotencyKey::externalOrderId('wc');   // "wc_550e8400-e29b-41d4-a716-446655440000"
```

El SDK nunca reintenta estos POST por ti, de modo que un resultado desconocido — tiempo de espera agotado, conexión interrumpida, fallo tras el envío — se resuelve llamando de nuevo con el **mismo** `external_order_id`. Genera la clave una sola vez por pedido lógico, guárdala antes de la primera llamada y reutilízala durante toda la vida de ese pedido. Generar una clave nueva al reintentar el mismo pedido elude la idempotencia y crea una segunda operación — en el caso de los retiros, un segundo desembolso.

---

## Webhooks

Los webhooks se configuran en **Developers -> Webhooks** (`/developers/webhooks`). El panel genera un secreto `whsec_...`, admite rotación con periodo de gracia y muestra un registro de entregas junto con la opción de reenvío manual para cada evento.

### Formato de transmisión

El servidor entrega cada evento en este formato:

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

Durante el periodo de gracia de la rotación de secretos aparecen múltiples entradas `v1=` (patrón de Stripe). El SDK acepta el mensaje si cualquiera de ellas se valida correctamente.

### Verificar y procesar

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

### Reemplaza `InMemoryEventStore` en producción

`InMemoryEventStore` se reinicia en cada solicitud PHP — solo es útil dentro de un único proceso CLI o para pruebas. En un plugin o aplicación real (Laravel / WordPress / Symfony) implementa `CommitAwareEventStoreInterface` sobre tu base de datos para que la deduplicación por `event_id` funcione entre solicitudes.

`WebhookEventProcessor::process()` llama a `remember()` **antes** de que tu código aplique el evento, por lo que `remember()` es una reserva de procesamiento, no un registro de éxito. El almacén debe mantener ambos estados separados:

- la reserva debe ser atómica — de dos entregas simultáneas del mismo evento, exactamente una recibe `true` (una clave única lo garantiza; una lectura seguida de una escritura no);
- el evento se marca como confirmado (`committed`) en la misma transacción de base de datos que el cambio de pedido o saldo, y solo cuando ese cambio tuvo éxito;
- un intento fallido libera su reserva para que el reintento enviado por Paymos pueda procesarse.

`isCommitted()` permite al procesador responder a un evento ya confirmado con `DuplicateEventException` (responder 2xx) y a uno reservado pero sin terminar con `EventInProgressException` (responder un código distinto de 2xx, p. ej. 409). Paymos concede 10 segundos a cada entrega y reintenta si falla; confirmar con 2xx un reintento que llega mientras el primer intento sigue en curso marcaría el evento como entregado incluso si ese primer intento acaba fallando.

Ejemplo de almacén con PDO (sintaxis PostgreSQL):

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

El controlador confirma el marcador junto con el efecto de negocio:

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

`event_id` deduplica **entregas**, no pagos. Paymos crea un evento distinto, con su propio `event_id`, para cada endpoint de webhook suscrito al evento, y cada evento posterior sobre la misma factura o depósito también tiene su propio `event_id`. Por lo tanto, `applyEvent()` vincula los fondos a la identidad de negocio: una transición de pedido protegida para eventos de factura (solo un pedido sin pagar correspondiente a `$event['data']['order']['external_id']` pasa a pagado) y el `id` del depósito para eventos de depósito (sección siguiente).

### Eventos de depósito de canal de pago

Los tres eventos `payment_channel.deposit.*` incluyen la estructura completa del depósito (el mismo arreglo `snake_case` que ya devuelve `paymentChannelDeposits()->get(...)`) en `data`:

```php
$event = $processor->process($signature, $rawBody);

if ($event['event_type'] === 'payment_channel.deposit.confirmed' && $event['data']['is_final']) {
    creditDeposit($pdo, $event['data']); // inside the handler's transaction above
}
```

El flujo de depósitos y el webhook de depósitos informan sobre los mismos depósitos, por lo que ambos pasan por un único `creditDeposit` identificado por el `id` propio del depósito (`pcd_...`), nunca por `event_id` (`credited_deposits.deposit_id` es la clave primaria; sintaxis PostgreSQL):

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

**`confirming` y `reorged` son informativos y pueden llegar desordenados.** Un `confirming` puede aterrizar después de `confirmed` para el mismo depósito, y un `reorged` puede quedar sustituido por un `confirmed` posterior. Acredita únicamente al recibir `payment_channel.deposit.confirmed` con `is_final` en `true`, y nunca permitas que un evento informativo haga retroceder un depósito que ya sabes confirmado. Acreditar en `confirming` libera bienes frente a fondos que una reorganización de cadena (reorg) aún puede revertir.

---

## StatusMapper

`Paymos\Plugin\StatusMapper` traduce los tipos de eventos de webhook en acciones del lado del plugin. Es una clase auxiliar puramente estática sin ninguna operación de E/S.

| Método | Devuelve |
| --- | --- |
| `invoiceAction($eventType, $status = null)` | `ACTION_CONFIRMING` / `ACTION_AWAITING_PAYMENT` / `ACTION_PAYMENT_COMPLETE` / `ACTION_FAIL_ORDER` / `ACTION_CANCEL_ORDER` / `ACTION_IGNORE` |
| `withdrawalAction($eventType, $status = null)` | `ACTION_PROCESSING` / `ACTION_COMPLETED` / `ACTION_FAILED` / `ACTION_CANCELLED` / `ACTION_IGNORE` |
| `paymentAction($eventType, $status = null)` | Mapeador heredado de grano grueso: agrupa todos los eventos intermedios de factura bajo `ACTION_PROCESSING`. Usa `invoiceAction()` en código nuevo. |

Pasa `$eventType` desde el campo `event_type` de la carga útil del webhook. El parámetro opcional `$status` actúa como respaldo para integraciones heredadas que solo disponen de la cadena de estado de la factura o retiro.

---

## Manejo de errores

Toda respuesta distinta de 2xx lanza `Paymos\Exception\ApiException` (o una subclase). El servidor utiliza RFC 9457 «Problem Details» en dos formatos.

Un error **único** es plano: `code`/`field`/`detail` están en el nivel superior y se leen mediante `errorCode()`, `field()` y `detail()`:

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

Los errores de validación **múltiples** añaden el desglose `errors[]`: itera `errors()` para consultar cada campo. `errorCode()` y `field()` leen siempre el error de solicitud de nivel superior y nunca promueven la primera entrada de campo:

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

Correspondencia entre código HTTP y clase de excepción (véase `Paymos\Exception\ApiException::fromResponse`):

| Estado | Clase |
| --- | --- |
| 400 | `ValidationException` |
| 401 | `AuthException` |
| 403 | `PermissionException` |
| 404 | `NotFoundException` |
| 409 | `ConflictException` |
| 410 | `GoneException` |
| 429 | `RateLimitException` |
| 503 | `UnavailableException` |
| Otros 5xx | `ServerException` |
| Cualquier otro | `ApiException` |

### 401 y 403 son problemas distintos

Un **401** significa que la credencial falta, tiene formato incorrecto o no se puede verificar: corrige la clave o el reloj de firma y deja de reintentar.

Un **403** significa que la credencial fue aceptada y otra regla rechazó la solicitud. Cubre dos situaciones muy distintas:

- **la clave no corresponde a esta llamada** — `payout_key_required`, `payment_key_required`, `forbidden`;
- **la clave es correcta, pero el estado de la cuenta o del proyecto no lo permite** — `whitelist_required`, `merchant_suspended`, `widget_inactive`, `terminal_not_enabled`, `not_sandbox`.

Un cliente que introduce una dirección de retiro que aún no está en la lista blanca pertenece al segundo caso: tus credenciales no tienen ningún fallo, y avisar al ingeniero de guardia por ellas es un error. Evalúa siempre `errorCode()` antes de decidir qué hacer.

`PermissionException` hereda de `AuthException`, por lo que un bloque `catch` escrito antes de esta separación sigue capturando errores 403.

### Reintentos

`RetryingTransport` reintenta con backoff exponencial (por defecto: 2 reintentos, base de 150 ms) y respeta la cabecera `Retry-After` del servidor cuando solicita una espera mayor que el backoff calculado. La seguridad de los reintentos depende del método HTTP:

- **429** se reintenta en cualquier método: el límite de tasa actúa antes de procesar la solicitud, así que no se produjo ningún efecto secundario.
- **5xx** se reintenta solo en métodos idempotentes (`GET`/`HEAD`/`OPTIONS`). Un 5xx en un `POST` no idempotente (cancelar / simular) **no** se reintenta porque puede haber surtido efecto en el servidor. La creación de facturas y retiros además es idempotente mediante `external_order_id`.

Sobrescribe la política construyendo el cliente con un transporte personalizado:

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

## Cómo funciona la firma HMAC

Cada solicitud autenticada incluye dos cabeceras:

```
X-Request-Timestamp: <unix-seconds>
Authorization:       HMAC-SHA256 <apiKey>:<base64-signature>
```

La cadena firmada es:

```
<timestamp>\n<METHOD>\n<path>\n<query>\n<bodyHash>
```

donde `bodyHash` es el hexadecimal en minúsculas de `sha256(body)` (o la cadena vacía para solicitudes sin cuerpo), y la firma es `base64(HMAC-SHA256(secret, payload))`.

Protección antirepetición: el servidor rechaza solicitudes cuya marca de tiempo difiera más de cinco minutos de su propio reloj — mantén el reloj del servidor sincronizado por NTP.

El SDK realiza este proceso automáticamente en `Paymos\Http\RequestSigner` y `Paymos\Resources\BaseResource::requestJson`. No deberías necesitar firmar solicitudes manualmente, pero las utilidades son públicas para que puedas construir herramientas propias bajo el mismo esquema.

---

## Pruebas

El SDK incluye un ejecutor compacto estilo xUnit. Para ejecutar la suite de pruebas sobre una imagen limpia de PHP 7.4:

```bash
docker run --rm -v "$(pwd):/sdk" -w /sdk php:7.4-cli php tests/run.php
```

Puedes inyectar `Paymos\Http\MockTransport` en el cliente para evitar tráfico HTTP real en tus propias pruebas:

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

## Compatibilidad

| Componente | Versión |
| --- | --- |
| PHP | 7.4 - 8.3+ |
| Extensiones requeridas | curl, hash, json, openssl |
| Superficie de API | `/v1/*` |

El SDK no emplea características del lenguaje posteriores a la sintaxis de PHP 7.4 para que pueda incluirse sin modificaciones en instalaciones heredadas de WooCommerce u OpenCart.

---

## Soporte

- Documentación: [paymos.io/es/docs/quick-start](https://paymos.io/es/docs/quick-start)
- Credenciales de API: [app.paymos.io/developers/api](https://app.paymos.io/developers/api)
- Panel de webhooks: [app.paymos.io/developers/webhooks](https://app.paymos.io/developers/webhooks)
- Detalles de autenticación: [paymos.io/es/docs/authentication](https://paymos.io/es/docs/authentication)
- Verificación de webhooks: [paymos.io/es/docs/webhooks/verify](https://paymos.io/es/docs/webhooks/verify)
- Calendario de reintentos de webhooks: [paymos.io/es/docs/webhooks/retry](https://paymos.io/es/docs/webhooks/retry)
- Catálogo de errores: [paymos.io/es/docs/errors](https://paymos.io/es/docs/errors)
- Guía de sandbox: [paymos.io/es/docs/testing](https://paymos.io/es/docs/testing)
- Estado del servicio: [paymos.io/es/status](https://paymos.io/es/status)
- Incidencias: [github.com/paymos-labs/php-sdk/issues](https://github.com/paymos-labs/php-sdk/issues)
- Correo electrónico: [support@paymos.io](mailto:support@paymos.io)

---

## Registro de cambios

Consulta [CHANGELOG.md](CHANGELOG.md) o explora el historial público de versiones en [paymos.io/es/changelog](https://paymos.io/es/changelog).

---

## Licencia

MIT — consulta [LICENSE](LICENSE).
