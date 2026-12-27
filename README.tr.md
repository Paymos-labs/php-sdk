# Paymos PHP SDK — PHP için stabilcoin ödeme istemcisi

[English](README.md) | [简体中文](README.zh-CN.md) | [Русский](README.ru.md) | [Español](README.es.md) | [Deutsch](README.de.md) | **Türkçe**

Paymos Merchant API için resmî PHP SDK (`1.11.0`, `Paymos\Version::VERSION`). USDT (11 ağ: Tron, Ethereum, BSC, Polygon, Arbitrum, Optimism, TON, Avalanche, Solana, NEAR, Plasma) ve USDC (10 ağ: Ethereum, BSC, Polygon, Arbitrum, Optimism, Base, Avalanche, Solana, NEAR, Sui) kabul edin — otomatik dönüşüm olmadan yerel mutabakat.

Her müşteriye statik bir cüzdan — her ağda asla değişmeyen kalıcı bir yatırma adresi — atayın ve onaylanan her yatırmayı kaldığı yerden devam ettirilebilir bir akıştan okuyun.

Bu, resmî [WooCommerce](https://github.com/paymos-labs/woocommerce), [WHMCS](https://github.com/paymos-labs/whmcs) ve [OpenCart](https://github.com/paymos-labs/opencart) eklentilerinin arka planda kullandığı aynı SDK'dir. Özel bir PHP arka ucuna eklediğinizde resmî eklentilerle gelen aynı HMAC imzalama, webhook doğrulama ve yeniden deneme mantığını elde edersiniz.

- Dokümantasyon: [paymos.io/tr/docs/server-sdks](https://paymos.io/tr/docs/server-sdks)
- API kimlik bilgileri: [app.paymos.io/developers/api](https://app.paymos.io/developers/api)
- Webhook paneli: [app.paymos.io/developers/webhooks](https://app.paymos.io/developers/webhooks)

[![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue)](LICENSE)

[![İzleyin: 10 Dakikada Paymos API Hızlı Başlangıç — Sandbox'tan İmzalı Webhook'lara](https://i.ytimg.com/vi/aHQfHszuRBo/maxresdefault.jpg)](https://www.youtube.com/watch?v=aHQfHszuRBo)

> **Video anlatım (1:22, 6 dilde altyazılı):** [YouTube'da izleyin](https://www.youtube.com/watch?v=aHQfHszuRBo)

---

## Bu nedir

Herkese açık Paymos Merchant API için ince ve bağımlılıksız bir istemci (HMAC-SHA256 kimlik doğrulama, `snake_case` JSON, webhook imza doğrulama).

- PHP 7.4 / 8.x uyumlu
- Composer çalışma zamanı bağımlılığı yok (`ext-curl`, `ext-hash`, `ext-json`, `ext-openssl` kullanır)
- Değiştirilebilir aktarım katmanı (varsayılan olarak cURL, testler için mock)
- Üstel geri çekilme (exponential backoff) ve `Retry-After` destekli yerleşik yeniden deneme (her metotta 429; yalnızca idempotent metotlarda 5xx)
- Gizli anahtar rotasyonu ve Stripe tarzı çoklu imza geçiş süresi destekli webhook imza doğrulama

---

## Kurulum

```bash
composer require paymos/php-sdk
```

Alternatif olarak `src/` dizinini doğrudan bir eklentiye (ör. WooCommerce, OpenCart) gömebilir ve autoloader yapılandırmanızda `Paymos\` -> `src/` eşlemesini tanımlayabilirsiniz.

---

## Hızlı başlangıç

### 1. Kimlik bilgilerinizi alın

Paymos panelinde **Developers -> API Keys** (`/developers/api`) bölümüne gidin ve bir API kimlik bilgisi oluşturun. İki dize alacaksınız:

| Alan | Biçim | Notlar |
| --- | --- | --- |
| **API Key** | `pk_test_...` / `pk_live_...` (Payment) | `Authorization` başlığında gönderilir |
|  | `rk_test_...` / `rk_live_...` (Payout) |  |
| **API Secret** | `sk_test_...` / `sk_live_...` | HMAC imzasını hesaplamak için kullanılır. Asla ağ üzerinden gönderilmez. |

`_test_` / `_live_` bölümü ortamı belirler — ayrı bir `X-Environment` başlığı yoktur. `/v1/sandbox/...` altındaki yalnızca sandbox uç noktaları `_live_` anahtarlarını HTTP 403 ile reddeder.

### 2. İstemciyi başlatın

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

### 3. İlk istek

```php
$balances = $client->balances()->get();
foreach ($balances as $b) {
    echo $b['currency'] . ': ' . $b['available'] . PHP_EOL;
}
```

Her kayıt, tek bir token'ın tüm ağlardaki toplam bakiyesini gösterir — üye iş yeri bakiyesi ağdan bağımsızdır; ağ yalnızca çekim sırasında seçilir.

---

## Katalog, kurlar ve proje ödeme yöntemleri

Fatura oluşturmadan önce herkese açık varlık kataloğunu, güncel kurları ve projenin ödeme yapılandırmasını sorgulayabilirsiniz:

```php
// Herkese açık varlık ve ağ kataloğu — GET /v1/catalog (API anahtarı ve HMAC başlığı olmadan)
$catalog = $client->catalog()->get();

// Güncel kripto-itibari para kurları — GET /v1/rates (pk_ veya rk_ anahtarı)
$rates = $client->rates()->get(array(
    'currency' => array('USDT', 'USDC'),
    'fiat'     => array('USD', 'EUR'),
));

// Proje ödeme yöntemleri ve payment_window_seconds — GET /v1/projects/{project_id}/payment-methods (pk_ anahtarı)
$methods = $client->projects()->paymentMethods('prj_xxxxxxxxxxxx');
echo $methods['payment_window_seconds'] . PHP_EOL;
```

---

## Faturalar

### İtibari para (fiat) cinsinden fatura oluşturma

Müşteri ekranda gösterilen kripto tutarını öder (önceden kilitlenmemişse ağ barındırılan fatura sayfasında seçilir):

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

### Kripto ve ağa kilitli fatura oluşturma

Hem varlığı hem de ağı önceden seçin:

```php
$invoice = $client->invoices()->create(array(
    'project_id'        => 'prj_xxxxxxxxxxxx',
    'amount'            => '10.00',
    'currency'          => 'USDT',
    'network'           => 'tron',                // network locked
    'external_order_id' => 'order-7f3c',
));
```

### Ürün kalemleri (`products[]`)

Barındırılan ödeme sayfasında satın alma ayrıntılarını göstermek için `$client->invoices()->create(...)` çağrısına isteğe bağlı `'products'` dizisi (`1..50` öğe) geçin veya uyumlu, yalnızca tutar içeren (`amount-only`) bir fatura için `'products'` alanını atlayın (ya da `null` geçin). Her öğe için `'title'` (<= 200 Unicode skaler değeri), pozitif 32 bit tam sayı `'quantity'` ve ondalık dize `'unit_amount'` (fatura para biriminde) zorunludur; `'description'` (düz metin, <= 2000 skaler) isteğe bağlıdır ve yoksa ya da `null` ise gönderilmemelidir.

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

- **Yetkili `amount`:** `amount`, siparişin kesin toplam tutarıdır ve asla `sum(quantity * unit_amount)` üzerinden yeniden hesaplanmaz.
- **İlk başarı tekrarı:** İlk başarılı oluşturma çağrısı, fatura üzerindeki `order['products']` alanını sabitler. Aynı `external_order_id` değerini değişmemiş `(amount, currency, network)` ile yeniden göndermek, `products` değişmiş olsa bile orijinal fatura ve `order['products']` ile HTTP 200 döndürür; `(amount, currency, network)` alanlarını değiştirmek ise `ConflictException` (`409 invoice_idempotency_conflict`) fırlatır. Eski ve `amount-only` faturalarda `order['products']` bulunmaz.
- **Webhook'lar:** İmzalı fatura webhook'ları `products` alanını içermez.

### CMS sepet normalleştirme (`InvoicePresentation::normalizeProducts`)

PHP SDK `1.11.0` sürümünden itibaren `Paymos\Plugin\InvoicePresentation::normalizeProducts(iterable $candidates): ?array`, PHP CMS entegrasyonları için ortak "ya hep ya hiç" sepet normalleştirmesini uygular. Tek öğeli yardımcı metot dört argüman alır: `InvoicePresentation::normalizeProduct(?string $title, ?string $description, $quantity, ?string $unitAmount): ?array`; burada `$quantity`, `int` veya pozitif tam sayı `string` kabul eder:

```php
use Paymos\Plugin\InvoicePresentation;

$products = InvoicePresentation::normalizeProducts($orderCandidates);
if ($products !== null) {
    $payload['products'] = $products;
}
```

- `title` ve `description` alanlarından HTML ve NUL baytlarını temizler; `1..50` öğe sınırını (`InvoicePresentation::MAX_ITEMS = 50`), pozitif 32 bit tam sayı `quantity` (`int` veya pozitif tam sayı `string` kabul eder) ve kesin ondalık dize `unit_amount` değerini doğrular.
- Boş veya geçersiz UTF-8 içeren `description` değerleri öğeyi reddetmek yerine yalnızca ilgili öğeden çıkarılır.
- Sepette `0` öğe varsa, `> 50` öğe varsa veya herhangi bir öğe zorunlu alan doğrulamasından (`title`, `quantity`, `unit_amount`) geçemezse `normalizeProducts()` `null` döndürür; böylece entegrasyon eksik bir sepet göndermek yerine sorunsuz biçimde `amount-only` faturaya geri döner.

### Fatura sorgulama

```php
$invoice = $client->invoices()->get('inv_xxxxxxxxxxxx');
$status  = $invoice['status'];                    // "awaiting_client" | "confirming" | "paid" | ...
$paid    = $invoice['payment']['paid'] ?? null;   // string decimal, or null
```

### Faturaları listeleme

Tek bir sayfa çekin veya opak imleci tembel (lazy) biçimde takip edin. `status` gibi tekrarlanabilir filtreler dizi olarak verilir; sorgu anahtarları RFC3986'ya göre deterministik biçimde kodlanır ve tam sorgu dizesi HMAC kapsamına alınır.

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

`iterate()` metodunun ikinci argümanı istemci tarafı maksimum sayfa sayısıdır.

### Fatura iptal etme

Sunucu boş olmayan bir iptal nedenini (en fazla 500 karakter) **zorunlu** kılar:

```php
$client->invoices()->cancel('inv_xxxxxxxxxxxx', 'customer abandoned checkout');
```

### Sandbox: ödeme simülasyonu

Sandbox ortamında herhangi bir gerçek zincir üstü işlem yapmadan bir faturayı son duruma getirebilirsiniz. Bu çağrı bir `pk_test_...` / `rk_test_...` anahtarı gerektirir. `simulatePayment` bir **aşama dizesi** alır — tutarı sunucu hesaplar:

| Aşama | Sonuç |
| --- | --- |
| `'paid'` | fatura tamamen ödendi (`invoice.paid`) |
| `'overpaid'` | fatura istenen tutarın üzerinde ödendi (`invoice.paid_over`) |
| `'underpay'` | kısmi ödeme, ardından nihai eksik ödeme (`invoice.underpaid`) |
| `'cancel'` | fatura iptal edildi (`invoice.cancelled`) |

```php
$client->invoices()->simulatePayment('inv_xxxxxxxxxxxx', 'paid');
```

---

## Çekimler

### Seçenekler ve komisyon tahmini

Çekim başlatmadan önce bir Ödeme Çıkışı (*Payout*) anahtarıyla (`rk_test_...` veya `rk_live_...`) uygun ağları, alt limitleri, komisyonları, hesap limitlerini ve durumsuz `warm`/`cold` adres tahminini sorgulayın:

```php
$options = $client->withdrawals()->options();
// $options['items']: kullanılabilir/duraklatılmış ağlar, min_amount, fee, cold_destination_fee
// $options['limits']['whitelist_required']: adres beyaz listesinin açık olup olmadığı

$estimate = $client->withdrawals()->estimate(array(
    'currency'            => 'USDT',
    'network'             => 'TRC20',
    'destination_address' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7',
    'amount'              => '50.00',
));
// $estimate['fee'], $estimate['destination_state'] ("warm" | "cold" | "unknown"),
// $estimate['total_debit'], $estimate['blockers']
```

### Çekim oluşturma

```php
use Paymos\Exception\ConflictException;

try {
    $wd = $client->withdrawals()->create(array(
        'destination_address' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7',
        'network'             => 'TRC20',
        'currency'            => 'USDT',
        'amount'              => '50.00',
        'external_order_id'   => 'payout_2026_05_01_001',
        'max_fee'             => '2.00', // isteğe bağlı komisyon tavanı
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

Çekimler için Payout anahtarı (`rk_test_...` veya `rk_live_...`) gerekir. **Bakiye** (`/balance`) altındaki isteğe bağlı çekim beyaz listesi kapalıyken ve Payout anahtarında IP izin listesi tanımlıysa geçerli herhangi bir adrese çekim yapabilirsiniz; beyaz liste açıldığında hedef adresin önceden eklenmiş olması gerekir, aksi hâlde sunucu `403 whitelist_required` döndürür.

İsteğe bağlı `max_fee`, canlı ağ komisyonu tavanınızı aşarsa işlemi `409 withdrawal_fee_exceeded` (`$e->actualFee()`, `$e->maxFee()`) ile reddeder. Aynı `external_order_id` ve birebir aynı parametrelerle yapılan tekrar çağrı HTTP `200` ile `Idempotent-Replayed: true` döndürür; farklı parametrelerle tekrarlandığında `ConflictException` (`409 withdrawal_idempotency_conflict`) fırlatılır ve `$e->existingWithdrawalId()` ile `$e->conflictingFields()` alanlarını verir.

### Sorgulama / iptal / simülasyon

```php
$wd = $client->withdrawals()->get('wdr_xxxxxxxxxxxx');

$client->withdrawals()->cancel('wdr_xxxxxxxxxxxx', 'merchant requested');

// Sandbox only:
$client->withdrawals()->simulateCompletion('wdr_xxxxxxxxxxxx');
```

### Çekimleri listeleme

İşlem ağa yayınlandıktan sonra liste öğeleri isteğe bağlı `tx_hash` ve `explorer_url` alanlarını da içerir:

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

## Ödeme kanalları

Ödeme kanalı, tek bir ödeyiciye ait yeniden kullanılabilir yatırma adresleri kümesidir — sipariş başına fatura yok, son kullanma tarihi yok. Ödeyici adresi saklar; onaylanan her yatırma akışta görünür.

### Kanal oluşturma ve ağlarını okuma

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

### Yatırma akışını sorgulama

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

Varsayımla hareket eden entegratörlerin takıldığı dört nokta:

- **Aynı `external_id` ile tekrar çağrı yapmak aynı kanalı döndürür.** (`project_id`, `external_id`) çifti idempotency anahtarıdır: tekrar istek, kopya oluşturup `201` döndürmek yerine mevcut kanalla `200` döndürür. Her iki yanıt da bir kanal olduğundan durum kodunu incelemeniz gerekmez — her ödeme adımında `create()` çağırmak güvenlidir, ne kopya oluşturur ne de hata verir.
- **Bir ağın `address` alanı, o ağın provizyonu tamamlanana kadar yanıtta yer almaz** ve göründükten sonra asla değişmez. Alanın olmaması "adres yok" değil "henüz hazır değil" anlamına gelir — ödeyiciye yalnızca adresi olan ağları gösterin.
- **Eksik bir `minimum_deposit`, "alt limit yok" değil "şu anda minimum tutar belirlenemiyor" anlamına gelir.** Eksikliği `0` gibi ele almak, üye iş yerinin canlı minimum tutarın altında kalan ve asla hesaba geçmeyecek bir yatırmayı kabul etmesine yol açar.
- **`next_cursor` asla boş değildir** — öğe içermeyen bir sayfada bile. Bunu saklayın ve sonraki sorguda buradan devam edin. `invoices()->iterate()` metodunun bir listeyi bitirdiği gibi `null` olana kadar döngü **kurmayın**: akışın son sayfası yoktur, dolayısıyla bu döngü ya sonsuza dek döner ya da daha kötüsü ilk boş sayfada durarak üye iş yerinin mutabakatını sessizce geride bırakır. `confirmed_from` yalnızca ilk sorgunun alt sınırıdır — sonrasında devam etme mekanizması saklanan imleçtir.

Tam da bu nedenle `readPage()` metodunun `iterate()` eşleniği kasıtlı olarak yoktur. `$feed['blocked']` yalnızca bir kayıt işlenemediğinde görünür; `{deposit_id, reason}` alanlarını taşır ve bir duraksamaya yol açmak yerine onu açıklar, bu yüzden mutlaka günlüğe (log) kaydedin — bu bilgi olmadan takılı kalmak sessiz bir günle birebir aynı görünür.

### Engelleme, engeli kaldırma, simülasyon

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

## Idempotency

`invoices.create` ve `withdrawals.create` istekteki `external_order_id` alanını idempotency anahtarı olarak kullanır; `paymentChannels.create` ise aynı şekilde (`project_id`, `external_id`) çiftini kullanır. `withdrawals.create` çağrısını aynı `external_order_id` ve birebir aynı parametrelerle yinelemek HTTP `200`, `Idempotent-Replayed: true` başlığı ve mevcut çekimi döndürür; parametreler uyuşmazsa `ConflictException` (`409 withdrawal_idempotency_conflict`, `$e->existingWithdrawalId()` ve `$e->conflictingFields()`) fırlatılır. UUID-v4 tabanlı bir anahtar üretmek için `IdempotencyKey::externalOrderId('prefix')` kullanın:

```php
use Paymos\IdempotencyKey;

$key = IdempotencyKey::externalOrderId('wc');   // "wc_550e8400-e29b-41d4-a716-446655440000"
```

SDK bu POST isteklerini sizin yerinize asla yeniden denemez; dolayısıyla sonucu belirsiz bir durum — zaman aşımı, kopan bağlantı, gönderim sonrası çökme — **aynı** `external_order_id` ile yeniden çağrı yapılarak çözülür. Anahtarı mantıksal sipariş başına bir kez üretin, ilk çağrıdan önce kalıcı olarak saklayın ve siparişin yaşam döngüsü boyunca yeniden kullanın. Aynı siparişin tekrarı için yeni bir anahtar üretmek idempotency korumasını atlar ve ikinci bir işlem oluşturur — çekimlerde bu, ikinci bir ödeme gönderilmesi anlamına gelir.

---

## Webhook'lar

Webhook'lar **Developers -> Webhooks** (`/developers/webhooks`) bölümünden yapılandırılır. Panel bir `whsec_...` gizli anahtarı üretir, geçiş süreli rotasyonu destekler ve her olay için teslimat günlüğü ile manuel yeniden oynatma (replay) sunar.

### İletim biçimi

Sunucu her olayı şu biçimde iletir:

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

Gizli anahtar rotasyonu geçiş süresi boyunca birden fazla `v1=` girdisi görünür (Stripe deseni). SDK, bunlardan herhangi biri doğrulandığında mesajı kabul eder.

### Doğrulama ve işleme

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

### Canlı ortamda `InMemoryEventStore` yerine kalıcı depo kullanın

`InMemoryEventStore` her PHP isteğinde sıfırlanır — yalnızca tek bir CLI süreci içinde veya testlerde yararlıdır. Gerçek bir eklenti veya uygulamada (Laravel / WordPress / Symfony) istekler arası `event_id` tekilleştirmesi için veritabanınız üzerinde `CommitAwareEventStoreInterface` arayüzünü uygulayın.

`WebhookEventProcessor::process()`, kodunuz olayı uygulamadan **önce** `remember()` metodunu çağırır; bu yüzden `remember()` başarı kaydı değil bir sahiplenme (claim) adımıdır. Depo bu iki durumu ayrı tutmalıdır:

- sahiplenme atomik olmalıdır — aynı olayın eşzamanlı iki teslimatından tam olarak biri `true` almalıdır (bunu benzersiz anahtar sağlar; okuma ardından yazma sağlamaz);
- olay, sipariş veya bakiye güncellemesiyle aynı veritabanı işlemi (transaction) içinde ve yalnızca bu güncelleme başarılı olduğunda `committed` olarak işaretlenir;
- başarısız olan bir deneme sahiplenmesini serbest bırakır, böylece Paymos'un gönderdiği yeniden deneme işlenebilir.

`isCommitted()`, işlemcinin tamamlanmış bir olaya `DuplicateEventException` (2xx yanıt verin) ve sahiplenilmiş ancak henüz bitmemiş bir olaya `EventInProgressException` (2xx dışı yanıt verin, ör. 409) ile yanıt vermesini sağlar. Paymos her teslimata 10 saniye tanır ve başarısız olursa yeniden dener; ilk deneme hâlâ sürerken gelen bir yeniden denemeye 2xx dönmek, ilk deneme sonradan başarısız olsa bile olayın teslim edildi olarak işaretlenmesine yol açar.

PDO tabanlı bir depo (PostgreSQL söz dizimi):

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

İşleyici, işareti iş değişikliğiyle birlikte onaylar (commit):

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

`event_id` ödemeleri değil **teslimatları** tekilleştirir. Paymos, olaya abone olan her webhook uç noktası için kendi `event_id` değerine sahip ayrı bir olay oluşturur ve aynı fatura ya da yatırmaya ilişkin sonraki her olayın da kendi `event_id` değeri olur. Bu nedenle `applyEvent()` fon hareketini iş kimliğine bağlar: fatura olayları için korumalı bir sipariş geçişi (yalnızca `$event['data']['order']['external_id']` için ödenmemiş bir sipariş ödendi durumuna geçer) ve yatırma olayları için yatırma `id` değeri (sonraki bölüm).

### Ödeme kanalı yatırma olayları

Üç `payment_channel.deposit.*` olayının her biri `data` alanında tam yatırma yapısını (`paymentChannelDeposits()->get(...)` metodunun döndürdüğü aynı `snake_case` dizisini) taşır:

```php
$event = $processor->process($signature, $rawBody);

if ($event['event_type'] === 'payment_channel.deposit.confirmed' && $event['data']['is_final']) {
    creditDeposit($pdo, $event['data']); // inside the handler's transaction above
}
```

Yatırma akışı ve yatırma webhook'u aynı yatırma işlemlerini bildirir; bu nedenle her ikisi de asla `event_id` ile değil, yatırma işleminin kendi `id` (`pcd_...`) değeriyle anahtarlanan tek bir `creditDeposit` fonksiyonundan geçer (`credited_deposits.deposit_id` birincil anahtardır; PostgreSQL söz dizimi):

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

**`confirming` ve `reorged` bilgilendirme amaçlıdır ve sırasız ulaşabilir.** Aynı yatırma için `confirming`, `confirmed` olayından sonra gelebilir ve bir `reorged` olayı daha sonraki bir `confirmed` ile geçersiz kılınabilir. Yalnızca `is_final` değeri `true` olan `payment_channel.deposit.confirmed` olayında bakiye ekleyin ve bilgilendirme amaçlı bir olayın zaten onaylandığını bildiğiniz bir yatırmayı geri almasına asla izin vermeyin. `confirming` aşamasında bakiye eklemek, bir zincir yeniden düzenlemesinin (reorg) hâlâ geri alabileceği fonlar karşılığında ürün teslim etmek anlamına gelir.

---

## StatusMapper

`Paymos\Plugin\StatusMapper`, webhook olay türlerini eklenti tarafındaki aksiyonlara eşler. Hiçbir G/Ç (I/O) içermeyen saf statik bir yardımcı sınıftır.

| Metot | Dönüş değeri |
| --- | --- |
| `invoiceAction($eventType, $status = null)` | `ACTION_CONFIRMING` / `ACTION_AWAITING_PAYMENT` / `ACTION_PAYMENT_COMPLETE` / `ACTION_FAIL_ORDER` / `ACTION_CANCEL_ORDER` / `ACTION_IGNORE` |
| `withdrawalAction($eventType, $status = null)` | `ACTION_PROCESSING` / `ACTION_COMPLETED` / `ACTION_FAILED` / `ACTION_CANCELLED` / `ACTION_IGNORE` |
| `paymentAction($eventType, $status = null)` | Eski kaba eşleyici — devam eden tüm fatura olaylarını `ACTION_PROCESSING` altında birleştirir. Yeni kodlarda `invoiceAction()` kullanın. |

`$eventType` parametresine webhook yükündeki `event_type` alanını geçin. İsteğe bağlı `$status` parametresi, yalnızca fatura/çekim durum dizesine sahip eski çağırıcılar için yedek olarak kullanılır.

---

## Hata yönetimi

2xx dışındaki her yanıt `Paymos\Exception\ApiException` (veya bir alt sınıfını) fırlatır. Sunucu iki biçimde RFC 9457 "Problem Details" kullanır.

**Tekil** bir hata düz yapıdadır — `code`/`field`/`detail` üst düzeyde bulunur ve `errorCode()`, `field()` ile `detail()` üzerinden okunur:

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

**Çoklu** doğrulama hataları bir `errors[]` dökümü ekler — alan bazlı hatalar için `errors()` üzerinde dönün. `errorCode()` ve `field()` her zaman üst düzey istek hatasını okur; ilk alan girdisini asla üst düzeye taşımaz:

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

HTTP durum kodu -> istisna sınıfı eşlemesi (bkz. `Paymos\Exception\ApiException::fromResponse`):

| Durum | Sınıf |
| --- | --- |
| 400 | `ValidationException` |
| 401 | `AuthException` |
| 403 | `PermissionException` |
| 404 | `NotFoundException` |
| 409 | `ConflictException` |
| 410 | `GoneException` |
| 429 | `RateLimitException` |
| 503 | `UnavailableException` |
| Diğer 5xx | `ServerException` |
| Diğer tüm durumlar | `ApiException` |

### 401 ve 403 farklı sorunlardır

**401**, kimlik bilgisinin eksik, bozuk veya doğrulanamaz olduğu anlamına gelir — anahtarı ya da imzalama saatini düzeltin ve yeniden denemeyi durdurun.

**403**, kimlik bilgisinin kabul edildiği ancak başka bir kuralın isteği reddettiği anlamına gelir. Çok farklı iki durumu kapsar:

- **bu çağrı için yanlış anahtar türü kullanılmıştır** — `payout_key_required`, `payment_key_required`, `forbidden`;
- **anahtar doğrudur ancak hesap veya proje durumu izin vermemektedir** — `whitelist_required`, `merchant_suspended`, `widget_inactive`, `terminal_not_enabled`, `not_sandbox`.

Bir müşterinin henüz beyaz listede (whitelist) olmayan bir çekim adresi girmesi ikinci duruma girer: kimlik bilgilerinizde hiçbir sorun yoktur ve bunun için nöbetçi mühendisi uyandırmak yanlış bir adımdır. Ne yapacağınıza karar vermeden önce her zaman `errorCode()` değerine göre dallanın.

`PermissionException`, `AuthException` sınıfından türediği için bu ayrım öncesinde yazılmış bir `catch` bloğu 403 hatalarını yakalamaya devam eder.

### Yeniden denemeler

`RetryingTransport`, üstel geri çekilme (varsayılan: 2 yeniden deneme, 150 ms taban) ile yeniden dener ve hesaplanan beklemeden daha uzun bir süre istiyorsa sunucunun `Retry-After` başlığına uyar. Yeniden deneme güvenliği HTTP metoduna duyarlıdır:

- **429** her metot için yeniden denenir — hız sınırlama istek işlenmeden önce gerçekleştiğinden hiçbir yan etki oluşmaz.
- **5xx** yalnızca idempotent metotlar (`GET`/`HEAD`/`OPTIONS`) için yeniden denenir. Idempotent olmayan bir `POST` (iptal / simülasyon) üzerindeki 5xx **yeniden denenmez** — sunucu tarafında çoktan işlenmiş olabilir. Fatura ve çekim oluşturma ayrıca `external_order_id` ile idempotency korumasına sahiptir.

İstemciyi özel bir aktarım katmanıyla oluşturarak varsayılan davranışı geçersiz kılabilirsiniz:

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

## HMAC imzalama nasıl çalışır

Kimliği doğrulanan her istek iki başlık taşır:

```
X-Request-Timestamp: <unix-seconds>
Authorization:       HMAC-SHA256 <apiKey>:<base64-signature>
```

İmzalanan yük şöyledir:

```
<timestamp>\n<METHOD>\n<path>\n<query>\n<bodyHash>
```

Burada `bodyHash`, `sha256(body)` değerinin küçük harfli onaltılık (hex) hâlidir (gövdesiz isteklerde boş dizedir) ve imza `base64(HMAC-SHA256(secret, payload))` biçiminde hesaplanır.

Tekrar saldırısı koruması: sunucu, zaman damgası kendi saatinden beş dakikadan fazla sapmış istekleri reddeder — sunucu saatini NTP ile senkronize tutun.

SDK bunu sizin yerinize `Paymos\Http\RequestSigner` ve `Paymos\Resources\BaseResource::requestJson` içinde otomatik yapar. İstekleri elle imzalamanız gerekmez; ancak yardımcılar herkese açıktır, böylece aynı şemayı kullanan özel araçlar geliştirebilirsiniz.

---

## Test

SDK, küçük bir xUnit tarzı test çalıştırıcısıyla gelir. Test paketini temiz bir PHP 7.4 imajı üzerinde çalıştırmak için:

```bash
docker run --rm -v "$(pwd):/sdk" -w /sdk php:7.4-cli php tests/run.php
```

Kendi testlerinizde gerçek HTTP çağrılarından kaçınmak için istemciye `Paymos\Http\MockTransport` takabilirsiniz:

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

## Uyumluluk

| Bileşen | Sürüm |
| --- | --- |
| PHP | 7.4 - 8.3+ |
| Gerekli eklentiler | curl, hash, json, openssl |
| API yüzeyi | `/v1/*` |

SDK, eski WooCommerce / OpenCart kurulumlarına değişiklik yapılmadan gömülebilmesi için PHP 7.4 söz diziminin ötesinde hiçbir dil özelliği kullanmaz.

---

## Destek

- Dokümantasyon: [paymos.io/tr/docs/quick-start](https://paymos.io/tr/docs/quick-start)
- API kimlik bilgileri: [app.paymos.io/developers/api](https://app.paymos.io/developers/api)
- Webhook paneli: [app.paymos.io/developers/webhooks](https://app.paymos.io/developers/webhooks)
- Kimlik doğrulama ayrıntıları: [paymos.io/tr/docs/authentication](https://paymos.io/tr/docs/authentication)
- Webhook doğrulama: [paymos.io/tr/docs/webhooks/verify](https://paymos.io/tr/docs/webhooks/verify)
- Webhook yeniden deneme takvimi: [paymos.io/tr/docs/webhooks/retry](https://paymos.io/tr/docs/webhooks/retry)
- Hata kataloğu: [paymos.io/tr/docs/errors](https://paymos.io/tr/docs/errors)
- Sandbox kılavuzu: [paymos.io/tr/docs/testing](https://paymos.io/tr/docs/testing)
- Sistem durumu: [paymos.io/tr/status](https://paymos.io/tr/status)
- Sorun bildirimi: [github.com/paymos-labs/php-sdk/issues](https://github.com/paymos-labs/php-sdk/issues)
- E-posta: [support@paymos.io](mailto:support@paymos.io)

---

## Değişiklik günlüğü

[CHANGELOG.md](CHANGELOG.md) dosyasına bakın veya herkese açık sürüm geçmişini [paymos.io/tr/changelog](https://paymos.io/tr/changelog) adresinden inceleyin.

---

## Lisans

MIT — bkz. [LICENSE](LICENSE).
