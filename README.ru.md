# Paymos PHP SDK — клиент для приёма стейблкоинов на PHP

[English](README.md) | [简体中文](README.zh-CN.md) | **Русский** | [Español](README.es.md) | [Deutsch](README.de.md) | [Türkçe](README.tr.md)

Официальный PHP SDK (`1.11.0`, `Paymos\Version::VERSION`) для Paymos Merchant API. Принимайте USDT в 11 сетях (Tron, Ethereum, BSC, Polygon, Arbitrum, Optimism, TON, Avalanche, Solana, NEAR, Plasma) и USDC в 10 сетях (Ethereum, BSC, Polygon, Arbitrum, Optimism, Base, Avalanche, Solana, NEAR, Sui) — расчёты в исходном токене без автоконвертации.

Выдайте каждому клиенту статический кошелёк — один постоянный адрес для пополнения в каждой сети, который не меняется — и читайте каждый подтверждённый депозит из возобновляемой ленты.

Этот же SDK лежит под капотом официальных плагинов [WooCommerce](https://github.com/paymos-labs/woocommerce), [WHMCS](https://github.com/paymos-labs/whmcs) и [OpenCart](https://github.com/paymos-labs/opencart). Подключите его к собственному PHP-бэкенду и получите те же HMAC-подпись запросов, проверку вебхуков и логику повторов, что работают в официальных плагинах.

- Документация: [paymos.io/ru/docs/server-sdks](https://paymos.io/ru/docs/server-sdks)
- Ключи API: [app.paymos.io/developers/api](https://app.paymos.io/developers/api)
- Настройка вебхуков: [app.paymos.io/developers/webhooks](https://app.paymos.io/developers/webhooks)

[![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue)](LICENSE)

[![Видео: быстрый старт с Paymos API за 10 минут — от песочницы до подписанных вебхуков](https://i.ytimg.com/vi/aHQfHszuRBo/maxresdefault.jpg)](https://www.youtube.com/watch?v=aHQfHszuRBo)

> **Видеообзор (1:22, субтитры на 6 языках):** [Смотреть на YouTube](https://www.youtube.com/watch?v=aHQfHszuRBo)

---

## Что это

Лёгкий клиент без сторонних зависимостей для публичного Paymos Merchant API (аутентификация HMAC-SHA256, JSON в `snake_case`, проверка подписи вебхуков).

- Совместим с PHP 7.4 / 8.x
- Без runtime-зависимостей Composer (нужны только `ext-curl`, `ext-hash`, `ext-json`, `ext-openssl`)
- Сменный транспорт (по умолчанию cURL, для тестов — mock)
- Встроенные повторы с экспоненциальной задержкой и поддержкой `Retry-After` (429 — для любых методов; 5xx — только для идемпотентных)
- Проверка подписи вебхуков с ротацией секрета и переходным периодом для нескольких подписей по схеме Stripe

---

## Установка

```bash
composer require paymos/php-sdk
```

Либо скопируйте каталог `src/` прямо в плагин (например, WooCommerce или OpenCart) и зарегистрируйте пространство имён `Paymos\` -> `src/` в автозагрузчике.

---

## Быстрый старт

### 1. Получите ключи доступа

В личном кабинете Paymos откройте **Developers -> API Keys** (`/developers/api`) и создайте пару ключей. Вы получите две строки:

| Поле | Формат | Примечания |
| --- | --- | --- |
| **API Key** | `pk_test_...` / `pk_live_...` (Payment) | Передаётся в заголовке `Authorization` |
|  | `rk_test_...` / `rk_live_...` (Payout) |  |
| **API Secret** | `sk_test_...` / `sk_live_...` | Используется для расчёта HMAC-подписи. По сети никогда не передаётся |

Сегмент `_test_` / `_live_` сам определяет среду — отдельного заголовка `X-Environment` нет. Эндпоинты песочницы под `/v1/sandbox/...` отклоняют ключи `_live_` с ответом HTTP 403.

### 2. Инициализируйте клиент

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

### 3. Первый запрос

```php
$balances = $client->balances()->get();
foreach ($balances as $b) {
    echo $b['currency'] . ': ' . $b['available'] . PHP_EOL;
}
```

Каждая запись отражает суммарный баланс одного токена по всем сетям — баланс мерчанта не привязан к сети, сеть выбирается только при выводе.

---

## Каталог, курсы и методы оплаты

Перед созданием счёта можно получить публичный каталог активов, актуальные курсы и настройки конкретного проекта:

```php
// Публичный каталог активов и сетей — GET /v1/catalog (без API-ключа и HMAC-заголовков)
$catalog = $client->catalog()->get();

// Курсы к фиатным валютам — GET /v1/rates (ключ pk_ или rk_)
$rates = $client->rates()->get(array(
    'currency' => array('USDT', 'USDC'),
    'fiat'     => array('USD', 'EUR'),
));

// Методы оплаты проекта и payment_window_seconds — GET /v1/projects/{project_id}/payment-methods (ключ pk_)
$methods = $client->projects()->paymentMethods('prj_xxxxxxxxxxxx');
echo $methods['payment_window_seconds'] . PHP_EOL;
```

---

## Счета

### Создать счёт в фиатной валюте

Покупатель оплачивает показанную сумму в стейблкоинах (если сеть не зафиксирована заранее, её можно выбрать на странице счёта):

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

### Создать счёт с фиксированным токеном и сетью

Зафиксируйте сразу и актив, и сеть:

```php
$invoice = $client->invoices()->create(array(
    'project_id'        => 'prj_xxxxxxxxxxxx',
    'amount'            => '10.00',
    'currency'          => 'USDT',
    'network'           => 'tron',                // network locked
    'external_order_id' => 'order-7f3c',
));
```

### Позиции товаров (`products[]`)

Передайте необязательный массив `'products'` (`1..50` позиций) в `$client->invoices()->create(...)`, чтобы показать состав заказа на странице оплаты, либо пропустите `'products'` (или передайте `null`) для совместимого счёта только с суммой (`amount-only`). Для каждой позиции обязательны `'title'` (не больше 200 скалярных значений Unicode), положительное `int32`-значение `'quantity'` и десятичная строка `'unit_amount'` (в валюте счёта). Необязательное поле `'description'` (обычный текст, не больше 2000 скаляров) нужно опустить, если значения нет или оно равно `null`.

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

- **Итоговая сумма берётся из `amount`:** `amount` задаёт точную сумму заказа и никогда не пересчитывается из `sum(quantity * unit_amount)`.
- **Повтор после первого успешного создания:** первый успешный вызов `create` фиксирует `order['products']` на счёте. Повторный запрос с тем же `external_order_id` и неизменными `(amount, currency, network)` вернёт HTTP 200 с исходным счётом и `order['products']`, даже если список `products` поменялся. Если изменить `(amount, currency, network)`, SDK выбросит `ConflictException` (`409 invoice_idempotency_conflict`). В старых счетах и счетах `amount-only` поле `order['products']` отсутствует.
- **Вебхуки:** подписанные вебхуки по счетам не содержат `products`.

### Нормализация корзины для CMS (`InvoicePresentation::normalizeProducts`)

Начиная с PHP SDK `1.11.0`, метод `Paymos\Plugin\InvoicePresentation::normalizeProducts(iterable $candidates): ?array` реализует общую нормализацию корзины по принципу «всё или ничего» для интеграций с PHP CMS. Хелпер для одной позиции принимает четыре аргумента: `InvoicePresentation::normalizeProduct(?string $title, ?string $description, $quantity, ?string $unitAmount): ?array`, где `$quantity` допускает `int` или строку с положительным целым числом:

```php
use Paymos\Plugin\InvoicePresentation;

$products = InvoicePresentation::normalizeProducts($orderCandidates);
if ($products !== null) {
    $payload['products'] = $products;
}
```

- Убирает HTML и NUL-байты из `title` и `description`, проверяет число позиций от `1` до `50` (`InvoicePresentation::MAX_ITEMS = 50`), положительное `int32`-значение `quantity` (принимается `int` или строка с положительным целым числом) и точную десятичную строку `unit_amount`.
- Пустое значение `description` или некорректная UTF-8 строка просто убираются из конкретной позиции, не бракуя саму позицию.
- Если в корзине `0` позиций, больше `50` позиций или хотя бы одна позиция не проходит проверку обязательных полей (`title`, `quantity`, `unit_amount`), `normalizeProducts()` вернёт `null`, чтобы интеграция корректно откатилась к счёту `amount-only`, а не отправляла обрезанную корзину.

### Получить счёт

```php
$invoice = $client->invoices()->get('inv_xxxxxxxxxxxx');
$status  = $invoice['status'];                    // "awaiting_client" | "confirming" | "paid" | ...
$paid    = $invoice['payment']['paid'] ?? null;   // string decimal, or null
```

### Список счетов

Загрузите одну страницу или лениво листайте непрозрачный курсор. Повторяемые фильтры вроде `status` передаются массивом; ключи строки запроса детерминированно кодируются по RFC3986, а точная строка запроса входит в HMAC-подпись.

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

Второй аргумент `iterate()` задаёт клиентский лимит числа страниц.

### Отменить счёт

Сервер **обязательно** требует непустую причину отмены (до 500 символов):

```php
$client->invoices()->cancel('inv_xxxxxxxxxxxx', 'customer abandoned checkout');
```

### Песочница: симуляция оплаты

В песочнице можно перевести счёт в финальный статус без реального перевода в блокчейн. Для этого нужен тестовый ключ `pk_test_...` / `rk_test_...`. Метод `simulatePayment` принимает **строку стадии** — нужную сумму сервер вычислит сам:

| Стадия | Результат |
| --- | --- |
| `'paid'` | счёт полностью оплачен (`invoice.paid`) |
| `'overpaid'` | оплата выше запрошенной суммы (`invoice.paid_over`) |
| `'underpay'` | частичная оплата, затем финальная недоплата (`invoice.underpaid`) |
| `'cancel'` | счёт отменён (`invoice.cancelled`) |

```php
$client->invoices()->simulatePayment('inv_xxxxxxxxxxxx', 'paid');
```

---

## Выводы

### Параметры вывода и предварительный расчёт

С ключом выплат (`rk_test_...` или `rk_live_...`) проверьте доступные сети, минимумы, комиссии, лимиты аккаунта и оценку адреса (`warm`/`cold`) до создания вывода:

```php
$options = $client->withdrawals()->options();
// $options['items'] — доступные и приостановленные сети, min_amount, fee, cold_destination_fee
// $options['limits']['whitelist_required'] — включён ли белый список адресов

$estimate = $client->withdrawals()->estimate(array(
    'currency'            => 'USDT',
    'network'             => 'TRC20',
    'destination_address' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7',
    'amount'              => '50.00',
));
// $estimate['fee'], $estimate['destination_state'] ("warm" | "cold" | "unknown"),
// $estimate['total_debit'], $estimate['blockers']
```

### Создать вывод

```php
use Paymos\Exception\ConflictException;

try {
    $wd = $client->withdrawals()->create(array(
        'destination_address' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7',
        'network'             => 'TRC20',
        'currency'            => 'USDT',
        'amount'              => '50.00',
        'external_order_id'   => 'payout_2026_05_01_001',
        'max_fee'             => '2.00', // необязательный потолок комиссии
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

Для выводов нужен ключ выплат (`rk_test_...` или `rk_live_...`). Если необязательный белый список адресов в разделе **Баланс** (`/balance`) выключен, а для ключа выплат настроен список разрешённых IP, средства можно отправлять на любой корректный адрес. Когда белый список включён, адрес должен быть добавлен в него заранее — иначе сервер вернёт `403 whitelist_required`.

Поле `max_fee` защищает от скачка комиссии: если текущая комиссия сети выше лимита, сервер вернёт `409 withdrawal_fee_exceeded` с полями `$e->actualFee()` и `$e->maxFee()`. Повтор с тем же `external_order_id` и совпадающими параметрами вернёт HTTP `200` с заголовком `Idempotent-Replayed: true`; если параметры разошлись, SDK выбросит `ConflictException` (`409 withdrawal_idempotency_conflict`) с `$e->existingWithdrawalId()` и `$e->conflictingFields()`.

### Получить / отменить / симулировать

```php
$wd = $client->withdrawals()->get('wdr_xxxxxxxxxxxx');

$client->withdrawals()->cancel('wdr_xxxxxxxxxxxx', 'merchant requested');

// Sandbox only:
$client->withdrawals()->simulateCompletion('wdr_xxxxxxxxxxxx');
```

### Список выводов

После отправки транзакции в сеть элементы списка содержат необязательные поля `tx_hash` и `explorer_url`:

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

## Платёжные каналы

Платёжный канал — набор постоянных адресов для пополнения, закреплённый за одним плательщиком: без отдельного счёта на каждый заказ и без срока действия. Плательщик сохраняет адрес, а каждый подтверждённый депозит попадает в ленту.

### Создать канал и прочитать его сети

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

### Опрос ленты депозитов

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

Четыре детали, на которых легко ошибиться, если гадать:

- **Повторный вызов с тем же `external_id` возвращает тот же канал.** Пара (`project_id`, `external_id`) служит ключом идемпотентности: повтор отвечает кодом `200` с уже существующим каналом вместо `201` с дублем. В обоих ответах приходит канал, поэтому проверять HTTP-код не нужно — вызывать `create()` при каждом чекауте безопасно, это не дубль и не ошибка.
- **Ключ `address` отсутствует у сети, пока её адрес не выделен**, и после появления уже не меняется. Отсутствие означает «ещё не готов», а не «адреса нет» — показывайте плательщику только те сети, у которых адрес уже есть.
- **Отсутствующий `minimum_deposit` означает «сейчас невозможно рассчитать минимальный депозит»**, а не «минимума нет». Если принять отсутствие за `0`, плательщик отправит сумму ниже актуального порога, и такой депозит не зачислится.
- **`next_cursor` никогда не бывает пустым** — даже на странице без записей. Сохраняйте его и продолжайте с него при следующем опросе. **Не** крутите цикл до `null`, как это делает `invoices()->iterate()` для списков: у ленты нет последней страницы, поэтому такой цикл либо повиснет навсегда, либо остановится на первой пустой странице и незаметно оставит сверку позади. `confirmed_from` задаёт нижнюю границу только для первого опроса — дальше продолжение всегда идёт по сохранённому курсору.

Именно поэтому у `readPage()` намеренно нет парного метода `iterate()`. Поле `$feed['blocked']` появляется только когда одну позицию не удалось отдать; оно содержит `{deposit_id, reason}` и объясняет остановку, а не вызывает её. Обязательно логируйте это поле — без него зависание выглядит ровно так же, как спокойный день без поступлений.

### Блокировка, разблокировка, симуляция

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

## Идемпотентность

Методы `invoices.create` и `withdrawals.create` используют поле `external_order_id` как ключ идемпотентности; `paymentChannels.create` так же использует пару (`project_id`, `external_id`). Повтор `withdrawals.create` с тем же `external_order_id` и совпадающими параметрами вернёт HTTP `200` с заголовком `Idempotent-Replayed: true` и существующий вывод; при расхождении параметров сервер ответит `409 withdrawal_idempotency_conflict` (`$e->existingWithdrawalId()`, `$e->conflictingFields()`). Для генерации ключа на базе UUID v4 используйте `IdempotencyKey::externalOrderId('prefix')`:

```php
use Paymos\IdempotencyKey;

$key = IdempotencyKey::externalOrderId('wc');   // "wc_550e8400-e29b-41d4-a716-446655440000"
```

SDK не повторяет эти POST-запросы автоматически, поэтому неопределённый исход — таймаут, обрыв соединения, падение после отправки — решается повторным вызовом с **тем же** `external_order_id`. Сгенерируйте ключ один раз на логический заказ, сохраните его до первого запроса и используйте на всём жизненном цикле заказа. Новый ключ при повторе того же заказа обходит идемпотентность и создаёт вторую операцию — для вывода это обернётся повторной отправкой средств.

---

## Вебхуки

Вебхуки настраиваются в разделе **Developers -> Webhooks** (`/developers/webhooks`). В личном кабинете создаётся секрет `whsec_...`, поддерживается ротация с переходным периодом, а также есть журнал доставок и ручной повтор любого события.

### Формат доставки

Сервер отправляет каждое событие в следующем виде:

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

Во время переходного периода ротации секрета в заголовке приходит несколько записей `v1=` (как в Stripe). SDK принимает запрос, если проходит проверка хотя бы одной из них.

### Проверка и обработка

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

### Замените `InMemoryEventStore` в рабочем режиме

`InMemoryEventStore` очищается на каждом PHP-запросе — он подходит только для одного CLI-процесса или тестов. В реальном приложении (Laravel / WordPress / Symfony) реализуйте `CommitAwareEventStoreInterface` поверх вашей БД, чтобы дедупликация по `event_id` работала между запросами.

Метод `WebhookEventProcessor::process()` вызывает `remember()` **до** того, как ваш код применит событие, поэтому `remember()` — это захват в работу, а не отметка об успехе. Хранилище обязано разделять эти состояния:

- захват должен быть атомарным — из двух параллельных доставок одного события ровно одна получает `true` (это даёт уникальный ключ в БД, а чтение с последующей записью — нет);
- событие помечается зафиксированным (`committed`) в той же транзакции БД, что и изменение заказа или баланса, и только при успехе этого изменения;
- при сбое обработчик освобождает захват, чтобы следующий повтор от Paymos прошёл обработку.

Метод `isCommitted()` позволяет процессору отвечать на уже зафиксированное событие исключением `DuplicateEventException` (верните 2xx), а на захваченное, но ещё не завершённое — исключением `EventInProgressException` (верните код не-2xx, например 409). Paymos ждёт ответ до 10 секунд и повторяет доставку; если подтвердить кодом 2xx повтор, пришедший пока первая попытка ещё работает, событие будет считаться доставленным, даже если первая попытка затем упадёт.

Пример хранилища на PDO (синтаксис PostgreSQL):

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

Обработчик фиксирует маркер вместе с бизнес-изменением:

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

Поле `event_id` дедуплицирует **доставки**, а не сами платежи. Paymos создаёт отдельное событие со своим `event_id` для каждого подписанного вебхук-эндпоинта, и каждое следующее событие по тому же счёту или депозиту тоже получает новый `event_id`. Поэтому `applyEvent()` должен привязывать зачисление средств к бизнес-идентификатору: защищённый переход статуса заказа для событий по счетам (в статус оплаченного переходит только неоплаченный заказ по `$event['data']['order']['external_id']`) и `id` депозита для событий по депозитам (следующий раздел).

### События по депозитам платёжных каналов

Все три события `payment_channel.deposit.*` передают в `data` полную структуру депозита (тот же ассоциативный массив в `snake_case`, который возвращает `paymentChannelDeposits()->get(...)`):

```php
$event = $processor->process($signature, $rawBody);

if ($event['event_type'] === 'payment_channel.deposit.confirmed' && $event['data']['is_final']) {
    creditDeposit($pdo, $event['data']); // inside the handler's transaction above
}
```

Лента депозитов и вебхуки по депозитам сообщают об одних и тех же поступлениях, поэтому оба потока идут через одну функцию `creditDeposit`, ключом в которой выступает собственный `id` депозита (`pcd_...`), но никогда не `event_id` (`credited_deposits.deposit_id` — первичный ключ; синтаксис PostgreSQL):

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

**`confirming` и `reorged` носят информационный характер и могут приходить не по порядку.** `confirming` способен дойти уже после `confirmed` по тому же депозиту, а за `reorged` может прийти более поздний `confirmed`. Зачисляйте средства только по `payment_channel.deposit.confirmed` с `is_final === true` и не позволяйте информационным событиям откатывать статус уже подтверждённого депозита. Если выдать товар по `confirming`, реорганизация цепи (reorg) ещё может отменить перевод.

---

## StatusMapper

`Paymos\Plugin\StatusMapper` переводит типы вебхук-событий в действия на стороне плагина. Это чистый статический хелпер без какого-либо ввода-вывода.

| Метод | Возвращает |
| --- | --- |
| `invoiceAction($eventType, $status = null)` | `ACTION_CONFIRMING` / `ACTION_AWAITING_PAYMENT` / `ACTION_PAYMENT_COMPLETE` / `ACTION_FAIL_ORDER` / `ACTION_CANCEL_ORDER` / `ACTION_IGNORE` |
| `withdrawalAction($eventType, $status = null)` | `ACTION_PROCESSING` / `ACTION_COMPLETED` / `ACTION_FAILED` / `ACTION_CANCELLED` / `ACTION_IGNORE` |
| `paymentAction($eventType, $status = null)` | Устаревший укрупнённый маппер — сводит все промежуточные события счёта к `ACTION_PROCESSING`. Для нового кода используйте `invoiceAction()`. |

Передавайте в `$eventType` поле `event_type` из тела вебхука. Необязательный параметр `$status` нужен как запасной вариант для старых вызовов, у которых есть только строка статуса счёта или вывода.

---

## Обработка ошибок

Любой ответ, отличный от 2xx, выбрасывает `Paymos\Exception\ApiException` (или его подкласс). Сервер возвращает RFC 9457 «Problem Details» в двух вариантах.

**Одиночная** ошибка имеет плоскую структуру — поля `code`/`field`/`detail` лежат на верхнем уровне, читайте их методами `errorCode()`, `field()` и `detail()`:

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

**Множественные** ошибки валидации добавляют массив `errors[]` — перебирайте `errors()`, чтобы разобрать поля. Методы `errorCode()` и `field()` всегда читают ошибку верхнего уровня и никогда не подменяют её первым элементом массива полей:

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

Соответствие HTTP-статусов и классов исключений (см. `Paymos\Exception\ApiException::fromResponse`):

| Статус | Класс |
| --- | --- |
| 400 | `ValidationException` |
| 401 | `AuthException` |
| 403 | `PermissionException` |
| 404 | `NotFoundException` |
| 409 | `ConflictException` |
| 410 | `GoneException` |
| 429 | `RateLimitException` |
| 503 | `UnavailableException` |
| Прочие 5xx | `ServerException` |
| Всё остальное | `ApiException` |

### 401 и 403 — разные проблемы

**401** означает, что учётные данные отсутствуют, повреждены или не проходят проверку подписи — проверьте ключ или синхронизацию часов и остановите повторы.

**403** означает, что ключ принят, но в операции отказано по другой причине. Сюда попадают две принципиально разные ситуации:

- **для этого вызова нужен другой тип ключа** — `payout_key_required`, `payment_key_required`, `forbidden`;
- **с ключом всё в порядке, но состояние аккаунта или проекта запрещает запрос** — `whitelist_required`, `merchant_suspended`, `widget_inactive`, `terminal_not_enabled`, `not_sandbox`.

Если клиент указал адрес вывода, которого ещё нет в белом списке, — это второй случай: с вашими ключами всё нормально, и будить дежурного инженера из-за учётных данных незачем. Перед тем как реагировать на ошибку, всегда проверяйте `errorCode()`.

`PermissionException` наследуется от `AuthException`, поэтому блок `catch`, написанный до этого разделения, по-прежнему перехватывает 403.

### Повторы

`RetryingTransport` повторяет запросы с экспоненциальной задержкой (по умолчанию: 2 повтора, базовая пауза 150 мс) и учитывает заголовок `Retry-After`, если сервер просит подождать дольше расчётной паузы. Правила повторов зависят от HTTP-метода:

- **429** повторяется для любого метода — ограничение частоты срабатывает до обработки запроса, поэтому побочного эффекта нет.
- **5xx** повторяется только для идемпотентных методов (`GET`/`HEAD`/`OPTIONS`). При 5xx на неидемпотентном `POST` (отмена / симуляция) повтор **не** выполняется — запрос мог уже сработать на сервере. Создание счетов и выводов дополнительно защищено ключом идемпотентности `external_order_id`.

Поведение можно переопределить, передав в клиент собственный транспорт:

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

## Как работает HMAC-подпись

Каждый аутентифицированный запрос несёт два заголовка:

```
X-Request-Timestamp: <unix-seconds>
Authorization:       HMAC-SHA256 <apiKey>:<base64-signature>
```

Подписываемая строка строится так:

```
<timestamp>\n<METHOD>\n<path>\n<query>\n<bodyHash>
```

где `bodyHash` — строчный hex от `sha256(body)` (или пустая строка для запросов без тела), а подпись — `base64(HMAC-SHA256(secret, payload))`.

Защита от повторов: сервер отклоняет запросы, метка времени которых расходится с часами сервера больше чем на 5 минут — держите системные часы синхронизированными по NTP.

Внутри SDK подписью занимаются `Paymos\Http\RequestSigner` и `Paymos\Resources\BaseResource::requestJson`. Подписывать запросы вручную не придётся, но хелперы публичны — на их основе можно собрать собственные утилиты по той же схеме.

---

## Тестирование

В SDK встроен компактный xUnit-подобный раннер. Запустить тесты в чистом образе PHP 7.4 можно одной командой:

```bash
docker run --rm -v "$(pwd):/sdk" -w /sdk php:7.4-cli php tests/run.php
```

В своих тестах передайте в клиент `Paymos\Http\MockTransport`, чтобы не ходить в сеть:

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

## Совместимость

| Компонент | Версия |
| --- | --- |
| PHP | 7.4 - 8.3+ |
| Обязательные расширения | curl, hash, json, openssl |
| API | `/v1/*` |

SDK не использует возможностей языка выше синтаксиса PHP 7.4, поэтому его можно без правок встраивать в старые установки WooCommerce и OpenCart.

---

## Поддержка

- Документация: [paymos.io/ru/docs/quick-start](https://paymos.io/ru/docs/quick-start)
- Ключи API: [app.paymos.io/developers/api](https://app.paymos.io/developers/api)
- Настройка вебхуков: [app.paymos.io/developers/webhooks](https://app.paymos.io/developers/webhooks)
- Разбор аутентификации: [paymos.io/ru/docs/authentication](https://paymos.io/ru/docs/authentication)
- Проверка вебхуков: [paymos.io/ru/docs/webhooks/verify](https://paymos.io/ru/docs/webhooks/verify)
- Расписание повторов вебхуков: [paymos.io/ru/docs/webhooks/retry](https://paymos.io/ru/docs/webhooks/retry)
- Каталог ошибок: [paymos.io/ru/docs/errors](https://paymos.io/ru/docs/errors)
- Руководство по песочнице: [paymos.io/ru/docs/testing](https://paymos.io/ru/docs/testing)
- Статус сервисов: [paymos.io/ru/status](https://paymos.io/ru/status)
- Задачи и баги: [github.com/paymos-labs/php-sdk/issues](https://github.com/paymos-labs/php-sdk/issues)
- Почта: [support@paymos.io](mailto:support@paymos.io)

---

## История изменений

Смотрите [CHANGELOG.md](CHANGELOG.md) или публичную историю релизов на [paymos.io/ru/changelog](https://paymos.io/ru/changelog).

---

## Лицензия

MIT — смотрите [LICENSE](LICENSE).
