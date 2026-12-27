# Paymos PHP SDK — PHP 稳定币支付 API 客户端

[English](README.md) | **简体中文** | [Русский](README.ru.md) | [Español](README.es.md) | [Deutsch](README.de.md) | [Türkçe](README.tr.md)

Paymos 商户 API 的官方 PHP SDK（`1.11.0`，`Paymos\Version::VERSION`）。支持接收 USDT（11 条链：Tron、Ethereum、BSC、Polygon、Arbitrum、Optimism、TON、Avalanche、Solana、NEAR、Plasma）和 USDC（10 条链：Ethereum、BSC、Polygon、Arbitrum、Optimism、Base、Avalanche、Solana、NEAR、Sui）——原币种结算，无自动兑换。

为每位客户分配专属静态钱包——每条网络一个永不变更的固定充值地址——并通过可续传记录流读取每一笔已确认充值。

这正是官方 [WooCommerce](https://github.com/paymos-labs/woocommerce)、[WHMCS](https://github.com/paymos-labs/whmcs) 与 [OpenCart](https://github.com/paymos-labs/opencart) 插件底层使用的同一套 SDK。将其集成到自定义 PHP 后端中，即可直接获得与官方插件一致的 HMAC-SHA256 请求签名、Webhook 签名验证和重试逻辑。

- 文档：[paymos.io/zh-hans/docs/server-sdks](https://paymos.io/zh-hans/docs/server-sdks)
- API 凭证：[app.paymos.io/developers/api](https://app.paymos.io/developers/api)
- Webhook 控制台：[app.paymos.io/developers/webhooks](https://app.paymos.io/developers/webhooks)

[![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue)](LICENSE)

[![观看视频：10 分钟上手 Paymos API — 从沙盒到签名 Webhook](https://i.ytimg.com/vi/aHQfHszuRBo/maxresdefault.jpg)](https://www.youtube.com/watch?v=aHQfHszuRBo)

> **视频演示（1:22，含 6 种语言字幕）：** [在 YouTube 上观看](https://www.youtube.com/watch?v=aHQfHszuRBo)

---

## 简介

面向公开 Paymos 商户 API 的轻量级零依赖客户端（HMAC-SHA256 鉴权、snake_case JSON、Webhook 签名验证）。

- 兼容 PHP 7.4 / 8.x
- 无 Composer 运行时第三方依赖（仅使用 `ext-curl`、`ext-hash`、`ext-json`、`ext-openssl`）
- 可插拔传输层（默认使用 cURL，测试可替换为 Mock）
- 内置指数退避重试并遵循 `Retry-After`（任何方法遇到 429 均重试；5xx 仅对幂等方法重试）
- 支持密钥轮换的 Webhook 签名验证，采用类似 Stripe 的多签名宽限期机制

---

## 安装

```bash
composer require paymos/php-sdk
```

也可以将 `src/` 目录直接内置（vendor）到插件（如 WooCommerce、OpenCart）中，并在你的自动加载器里注册 `Paymos\` -> `src/`。

---

## 快速开始

### 1. 获取 API 凭证

在 Paymos 后台进入 **Developers -> API Keys**（`/developers/api`）创建一组 API 凭证。你会获得两个字符串：

| 字段 | 格式 | 说明 |
| --- | --- | --- |
| **API Key** | `pk_test_...` / `pk_live_...`（Payment） | 通过 `Authorization` 请求头发送 |
|  | `rk_test_...` / `rk_live_...`（Payout） |  |
| **API Secret** | `sk_test_...` / `sk_live_...` | 用于计算 HMAC 签名，绝不会通过网络明文传输 |

密钥中的 `_test_` / `_live_` 片段即用于区分环境，不存在单独的 `X-Environment` 请求头。`/v1/sandbox/...` 下的沙盒专用端点会以 HTTP 403 拒绝 `_live_` 密钥。

### 2. 初始化客户端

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

### 3. 发起第一次请求

```php
$balances = $client->balances()->get();
foreach ($balances as $b) {
    echo $b['currency'] . ': ' . $b['available'] . PHP_EOL;
}
```

每条记录代表某个币种跨所有网络汇总后的余额——商户余额不区分具体网络，仅在发起提现时选择出款网络。

---

## 目录查询、汇率与项目支付方式

创建账单前，可查询公开资产目录、实时汇率以及项目的收银台配置：

```php
// 公开资产与网络目录 — GET /v1/catalog（无需 API 密钥或 HMAC 请求头）
$catalog = $client->catalog()->get();

// 实时加密资产对法币汇率 — GET /v1/rates（支持 pk_ 或 rk_ 密钥）
$rates = $client->rates()->get(array(
    'currency' => array('USDT', 'USDC'),
    'fiat'     => array('USD', 'EUR'),
));

// 项目支付方式与 payment_window_seconds — GET /v1/projects/{project_id}/payment-methods（需要 pk_ 密钥）
$methods = $client->projects()->paymentMethods('prj_xxxxxxxxxxxx');
echo $methods['payment_window_seconds'] . PHP_EOL;
```

---

## 账单

### 创建法币计价账单

客户支付收银台展示的等值加密货币金额（若未预先锁定网络，客户可在托管账单页面自行选择网络）：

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

### 创建锁定币种与网络的加密账单

同时预先指定币种与网络：

```php
$invoice = $client->invoices()->create(array(
    'project_id'        => 'prj_xxxxxxxxxxxx',
    'amount'            => '10.00',
    'currency'          => 'USDT',
    'network'           => 'tron',                // network locked
    'external_order_id' => 'order-7f3c',
));
```

### 商品明细项（`products[]`）

可在 `$client->invoices()->create(...)` 中传入可选的 `'products'` 数组（`1..50` 项）以在托管收银台展示购买明细；若省略 `'products'`（或传入 `null`），则以兼容的纯金额（`amount-only`）账单模式创建。每个商品条目必须包含 `'title'`（不超过 200 个 Unicode 标量值）、正 32 位整数 `'quantity'` 以及十进制字符串 `'unit_amount'`（计价币种与账单币种一致）；`'description'`（纯文本，不超过 2000 个标量值）为可选字段，缺失或为 `null` 时应当省略。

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

- **以 `amount` 为准：** `amount` 是精确的订单总额，服务端绝不会根据 `sum(quantity * unit_amount)` 重新计算。
- **首次成功重放：** 首次成功创建会将 `order['products']` 固化在账单上。使用相同的 `external_order_id` 和未变更的 `(amount, currency, network)` 发起幂等重放时，即使 `products` 有变化，服务端也会返回 HTTP 200 以及原始账单和 `order['products']`；若修改了 `(amount, currency, network)`，则会抛出 `ConflictException`（`409 invoice_idempotency_conflict`）。历史账单及 `amount-only` 账单响应中不包含 `order['products']`。
- **Webhook：** 签名后的账单 Webhook 不包含 `products` 字段。

### CMS 购物车规范化（`InvoicePresentation::normalizeProducts`）

自 PHP SDK `1.11.0` 起，`Paymos\Plugin\InvoicePresentation::normalizeProducts(iterable $candidates): ?array` 为各类 PHP CMS 集成提供统一的“全有或全无”购物车规范化逻辑。单条商品辅助函数接收四个参数：`InvoicePresentation::normalizeProduct(?string $title, ?string $description, $quantity, ?string $unitAmount): ?array`，其中 `$quantity` 接受 `int` 或正整数 `string`：

```php
use Paymos\Plugin\InvoicePresentation;

$products = InvoicePresentation::normalizeProducts($orderCandidates);
if ($products !== null) {
    $payload['products'] = $products;
}
```

- 自动清除 `title` 和 `description` 中的 HTML 标签与 NUL 字节，校验条目数量在 `1..50` 之间（`InvoicePresentation::MAX_ITEMS = 50`）、`quantity` 为正 32 位整数（支持 `int` 或正整数 `string`），以及 `unit_amount` 为精确的十进制字符串。
- 空白或包含无效 UTF-8 的 `description` 只会从该商品项中省略，而不会拒收整个商品。
- 若购物车为 `0` 项、超过 `50` 项，或任意商品的必填字段（`title`、`quantity`、`unit_amount`）校验失败，`normalizeProducts()` 返回 `null`，使插件能够平滑降级为 `amount-only` 账单，而不是发送残缺的商品列表。

### 查询单个账单

```php
$invoice = $client->invoices()->get('inv_xxxxxxxxxxxx');
$status  = $invoice['status'];                    // "awaiting_client" | "confirming" | "paid" | ...
$paid    = $invoice['payment']['paid'] ?? null;   // string decimal, or null
```

### 查询账单列表

可拉取单页结果，或通过不透明游标惰性遍历。`status` 等可重复筛选条件以数组传入；查询参数键名会按 RFC3986 确定性编码，且完整查询字符串受 HMAC 签名保护。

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

`iterate()` 的第二个参数是客户端侧的最大翻页次数上限。

### 取消账单

服务端**强制要求**提供非空取消原因（最长 500 字符）：

```php
$client->invoices()->cancel('inv_xxxxxxxxxxxx', 'customer abandoned checkout');
```

### 沙盒环境：模拟支付

在沙盒环境中，无需真实链上转账即可将账单推进至终态。该调用需要 `pk_test_...` / `rk_test_...` 测试密钥。`simulatePayment` 接收一个**阶段字符串**——金额由服务端自动计算：

| 阶段 | 结果 |
| --- | --- |
| `'paid'` | 账单全额支付成功（`invoice.paid`） |
| `'overpaid'` | 账单超额支付（`invoice.paid_over`） |
| `'underpay'` | 先部分支付，随后以少付状态结束（`invoice.underpaid`） |
| `'cancel'` | 账单取消（`invoice.cancelled`） |

```php
$client->invoices()->simulatePayment('inv_xxxxxxxxxxxx', 'paid');
```

---

## 提现

### 提现选项与费用预估

发起提现前，使用出款密钥（`rk_test_...` 或 `rk_live_...`）查询可用网络、最低提现额、手续费、账户限额以及目标地址的 `warm`/`cold` 无状态预估：

```php
$options = $client->withdrawals()->options();
// $options['items']：可用/暂停的网络、min_amount、fee、cold_destination_fee
// $options['limits']['whitelist_required']：是否已开启提现地址白名单

$estimate = $client->withdrawals()->estimate(array(
    'currency'            => 'USDT',
    'network'             => 'TRC20',
    'destination_address' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7',
    'amount'              => '50.00',
));
// $estimate['fee']、$estimate['destination_state']（"warm" | "cold" | "unknown"）、
// $estimate['total_debit']、$estimate['blockers']
```

### 创建提现

```php
use Paymos\Exception\ConflictException;

try {
    $wd = $client->withdrawals()->create(array(
        'destination_address' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7',
        'network'             => 'TRC20',
        'currency'            => 'USDT',
        'amount'              => '50.00',
        'external_order_id'   => 'payout_2026_05_01_001',
        'max_fee'             => '2.00', // 可选手续费上限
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

提现必须使用出款密钥（`rk_test_...` 或 `rk_live_...`）。当 **余额**（`/balance`）页的可选提现白名单关闭且出款密钥已配置 IP 白名单时，可向任意有效地址出款；开启地址白名单后，目标地址须已在白名单中，否则服务端返回 `403 whitelist_required`。

传入可选的 `max_fee` 可防止网络手续费超出预期——若实时费用更高，接口返回 `409 withdrawal_fee_exceeded`（可通过 `$e->actualFee()` 与 `$e->maxFee()` 读取）。使用相同 `external_order_id` 且参数完全一致重试时返回 HTTP `200` 与 `Idempotent-Replayed: true`；若参数不一致则抛出 `ConflictException`（`409 withdrawal_idempotency_conflict`），可通过 `$e->existingWithdrawalId()` 与 `$e->conflictingFields()` 获取冲突详情。

### 查询 / 取消 / 模拟完成

```php
$wd = $client->withdrawals()->get('wdr_xxxxxxxxxxxx');

$client->withdrawals()->cancel('wdr_xxxxxxxxxxxx', 'merchant requested');

// Sandbox only:
$client->withdrawals()->simulateCompletion('wdr_xxxxxxxxxxxx');
```

### 查询提现列表

交易广播上链后，列表条目同样包含可选字段 `tx_hash` 与 `explorer_url`：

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

## 支付通道

支付通道（Payment Channel）是为单个付款方分配的一组可长期复用的充值地址——无需按单创建账单，也永不过期。付款方保留地址即可随时转账，每一笔已确认充值都会出现在充值记录流中。

### 创建通道并读取各网络地址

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

### 轮询充值记录流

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

接入时容易踩坑的四个细节：

- **重复传入相同的 `external_id` 会返回同一个通道。** 组合键（`project_id`, `external_id`）即幂等键：重复调用返回 `200` 及已存在的通道对象，而非返回 `201` 创建重复通道。两种响应都是通道对象，无需检查状态码——每次结账调用 `create()` 都是安全的，不会重复也不会报错。
- **在某条网络地址分配完成前，`address` 字段不会出现**，而一旦生成便永不变更。字段缺失意味着“尚未就绪”，而非“没有地址”——只向付款方展示已经包含地址的网络。
- **`minimum_deposit` 缺失意味着“当前无法给出最小充值额报价”**，而非“没有最低限额”。将缺失视作 `0` 会导致商户接受低于实时最小额度的充值，而这类充值不会被入账。
- **`next_cursor` 永远不为空**——即便该页没有任何记录也是如此。请持久化该游标并在下次轮询时从它续传。切勿像 `invoices()->iterate()` 遍历列表那样循环到它为 `null` 为止：充值记录流没有尾页，这样的循环要么无限空转，更糟的是在遇到第一个空闲页时提前退出，让商户对账在不知不觉中落后。`confirmed_from` 仅用于首次轮询的下界过滤——之后均以保存的游标作为续传机制。

正因如此，`readPage()` 刻意不提供配套的 `iterate()` 方法。仅当某条记录无法渲染时才会出现 `$feed['blocked']`，其结构为 `{deposit_id, reason}`，用于解释卡顿原因而非造成卡顿，请务必记录日志——否则流停滞时在表现上会和毫无交易的平静一天完全相同。

### 封禁、解封与沙盒模拟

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

## 幂等性

`invoices.create` 和 `withdrawals.create` 使用请求中的 `external_order_id` 作为幂等键；`paymentChannels.create` 以相同方式使用（`project_id`, `external_id`）。对 `withdrawals.create` 使用相同 `external_order_id` 且参数完全一致重试时，接口返回 HTTP `200`、`Idempotent-Replayed: true` 响应头以及原提现记录；若参数不一致，则抛出 `ConflictException`（`409 withdrawal_idempotency_conflict`，附带 `$e->existingWithdrawalId()` 与 `$e->conflictingFields()`）。可使用 `IdempotencyKey::externalOrderId('prefix')` 生成基于 UUID-v4 的幂等键：

```php
use Paymos\IdempotencyKey;

$key = IdempotencyKey::externalOrderId('wc');   // "wc_550e8400-e29b-41d4-a716-446655440000"
```

SDK 绝不会替你自动重试这类 POST 请求，因此遇到结果未知的情况——超时、连接中断、发送后进程崩溃——时，请使用**相同的** `external_order_id` 重新调用。每个逻辑订单只应生成一次幂等键，在首次调用前完成持久化，并在该订单的整个生命周期内复用。为同一订单的重试重新生成新键会绕过幂等保护并创建第二笔操作——对于提现而言，这会导致重复出款。

---

## Webhook

在 **Developers -> Webhooks**（`/developers/webhooks`）配置 Webhook。后台会生成 `whsec_...` 签名密钥，支持带宽限期的密钥轮换，并提供每条事件的投递日志与手动重放功能。

### 传输格式

服务端按以下格式投递每条事件：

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

在密钥轮换宽限期内，请求头中会同时出现多个 `v1=` 签名（Stripe 模式）。只要其中任意一个校验通过，SDK 即接受该消息。

### 验证与处理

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

### 生产环境请替换 `InMemoryEventStore`

`InMemoryEventStore` 会在每次 PHP 请求结束时清空——仅适用于单个 CLI 进程或自动化测试。在生产应用或插件（Laravel / WordPress / Symfony）中，应基于数据库实现 `CommitAwareEventStoreInterface`，以便跨请求对 `event_id` 去重。

`WebhookEventProcessor::process()` 会在你的业务代码真正处理事件**之前**调用 `remember()`，因此 `remember()` 代表的是“认领占位”，而非“处理成功”。存储实现必须区分这两个状态：

- 认领操作必须是原子的——当同一事件并发到达两次时，有且仅有一次得到 `true`（数据库唯一键可保证这一点；先读后写无法保证）；
- 仅当订单或余额变更成功时，才在同一个数据库事务中将事件标记为已提交（committed）；
- 若处理失败，则释放占位，让 Paymos 后续的重试投递得以正常执行。

`isCommitted()` 使处理器能够对已提交事件抛出 `DuplicateEventException`（返回 2xx），对已认领但尚未完成的事件抛出 `EventInProgressException`（返回非 2xx，例如 409）。Paymos 每次投递的超时时间为 10 秒并会在失败后重试；如果首次处理还在进行中就对重试返回 2xx，即便首次处理随后失败，该事件也会被标记为已送达。

基于 PDO 的存储示例（PostgreSQL 语法）：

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

处理程序在同一事务中提交业务变更与去重标记：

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

`event_id` 去重的是**投递请求**，而非资金入账本身。Paymos 会为每个订阅了该事件的 Webhook 端点生成各自独立的事件及其专属 `event_id`，同一账单或充值后续触发的每个事件也都有各自的 `event_id`。因此，`applyEvent()` 必须按业务实体做资金幂等控制：账单事件使用受保护的订单状态流转（仅允许将 `$event['data']['order']['external_id']` 对应的未支付订单置为已支付），充值事件则按充值自身的 `id` 去重（见下一节）。

### 支付通道充值事件

三个 `payment_channel.deposit.*` 事件的 `data` 均为完整的充值对象结构（与 `paymentChannelDeposits()->get(...)` 返回的 snake_case 数组完全一致）：

```php
$event = $processor->process($signature, $rawBody);

if ($event['event_type'] === 'payment_channel.deposit.confirmed' && $event['data']['is_final']) {
    creditDeposit($pdo, $event['data']); // inside the handler's transaction above
}
```

充值记录流与充值 Webhook 上报的是同一批充值，因此两条路径都应统一走同一个以充值自身 `id`（`pcd_...`）作为幂等键、绝不以 `event_id` 为键的 `creditDeposit`（`credited_deposits.deposit_id` 为主键；PostgreSQL 语法）：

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

**`confirming` 与 `reorged` 均为提示性事件，且可能乱序到达。** 同一笔充值的 `confirming` 可能晚于 `confirmed` 到达，`reorged` 也可能被后续的 `confirmed` 覆盖。仅在收到 `payment_channel.deposit.confirmed` 且 `is_final` 为 `true` 时执行入账，并禁止提示性事件回退已确认的充值状态。在 `confirming` 阶段提前入账发货，意味着遇到区块重组（reorg）时资金仍可能被回滚。

---

## StatusMapper

`Paymos\Plugin\StatusMapper` 将 Webhook 事件类型映射为插件侧的业务动作。它是一个纯静态工具类，不包含任何 I/O。

| 方法 | 返回值 |
| --- | --- |
| `invoiceAction($eventType, $status = null)` | `ACTION_CONFIRMING` / `ACTION_AWAITING_PAYMENT` / `ACTION_PAYMENT_COMPLETE` / `ACTION_FAIL_ORDER` / `ACTION_CANCEL_ORDER` / `ACTION_IGNORE` |
| `withdrawalAction($eventType, $status = null)` | `ACTION_PROCESSING` / `ACTION_COMPLETED` / `ACTION_FAILED` / `ACTION_CANCELLED` / `ACTION_IGNORE` |
| `paymentAction($eventType, $status = null)` | 历史粗粒度映射器——将所有进行中的账单事件合并为 `ACTION_PROCESSING`。新代码请优先使用 `invoiceAction()`。 |

将 Webhook 载荷中的 `event_type` 字段传入 `$eventType`。可选参数 `$status` 仅作为旧调用方的兜底参数，供仅有账单/提现状态字符串的场景使用。

---

## 错误处理

所有非 2xx 响应均会抛出 `Paymos\Exception\ApiException`（或其子类）。服务端采用两种形态的 RFC 9457 "Problem Details" 响应格式。

**单个**错误采用扁平结构——`code` / `field` / `detail` 位于顶层，通过 `errorCode()`、`field()` 和 `detail()` 读取：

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

**多个**参数校验错误会附加 `errors[]` 明细数组——遍历 `errors()` 获取各字段错误。`errorCode()` 与 `field()` 始终读取顶层请求错误，绝不会把第一条字段错误提升到顶层：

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

HTTP 状态码与异常类的映射关系（详见 `Paymos\Exception\ApiException::fromResponse`）：

| 状态码 | 异常类 |
| --- | --- |
| 400 | `ValidationException` |
| 401 | `AuthException` |
| 403 | `PermissionException` |
| 404 | `NotFoundException` |
| 409 | `ConflictException` |
| 410 | `GoneException` |
| 429 | `RateLimitException` |
| 503 | `UnavailableException` |
| 其他 5xx | `ServerException` |
| 其他状态码 | `ApiException` |

### 401 与 403 是两类截然不同的问题

**401** 表示凭证缺失、格式有误或无法验证——请检查密钥或签名时钟，并立即停止重试。

**403** 表示凭证本身已通过校验，但被其他规则拒绝。它涵盖两种完全不同的场景：

- **当前接口用错了密钥类型** — `payout_key_required`、`payment_key_required`、`forbidden`；
- **密钥本身没问题，但账户或项目状态不允许该操作** — `whitelist_required`、`merchant_suspended`、`widget_inactive`、`terminal_not_enabled`、`not_sandbox`。

客户填入一个尚未加入白名单的提现地址就属于第二种情况：你的 API 凭证没有任何问题，此时把值班工程师叫醒去排查密钥只会南辕北辙。决定如何处理前，务必先根据 `errorCode()` 分支判断。

`PermissionException` 继承自 `AuthException`，因此在此拆分之前编写的 `catch` 块依然可以捕获 403。

### 重试机制

`RetryingTransport` 使用指数退避进行重试（默认：最多重试 2 次，基础间隔 150 ms）；当服务端返回 `Retry-After` 且要求等待的时间长于计算出的退避间隔时，以 `Retry-After` 为准。重试策略按 HTTP 方法区分安全性：

- **429** 对任何 HTTP 方法都会重试——限流发生在请求进入业务处理之前，因此不会产生副作用。
- **5xx** 仅对幂等方法（`GET` / `HEAD` / `OPTIONS`）重试。非幂等 `POST`（取消 / 模拟）遇到 5xx **不会**重试——因为服务端可能已经执行生效。账单/提现创建还额外通过 `external_order_id` 实现幂等保护。

可在构造客户端时传入自定义传输层以覆盖默认重试策略：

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

## HMAC 签名原理

每个鉴权请求都会携带两个请求头：

```
X-Request-Timestamp: <unix-seconds>
Authorization:       HMAC-SHA256 <apiKey>:<base64-signature>
```

待签名字符串格式如下：

```
<timestamp>\n<METHOD>\n<path>\n<query>\n<bodyHash>
```

其中 `bodyHash` 为 `sha256(body)` 的小写十六进制字符串（无请求体时为空字符串），最终签名为 `base64(HMAC-SHA256(secret, payload))`。

防重放保护：若请求时间戳与服务端时钟偏差超过 5 分钟，服务端将拒绝该请求——请确保宿主机启用了 NTP 时钟同步。

SDK 已通过 `Paymos\Http\RequestSigner` 与 `Paymos\Resources\BaseResource::requestJson` 自动完成签名。日常使用无需手动签名，但这些辅助类均为公开 API，可用于编写遵循同一签名规范的自定义工具。

---

## 测试

本 SDK 内置了一个轻量级 xUnit 风格测试运行器。可使用纯净的 PHP 7.4 容器运行完整测试套件：

```bash
docker run --rm -v "$(pwd):/sdk" -w /sdk php:7.4-cli php tests/run.php
```

在编写你自己的单元测试时，可向客户端注入 `Paymos\Http\MockTransport` 以避免发起真实 HTTP 请求：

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

## 兼容性

| 组件 | 版本 |
| --- | --- |
| PHP | 7.4 - 8.3+ |
| 必需扩展 | curl, hash, json, openssl |
| API 接口 | `/v1/*` |

本 SDK 严格限定使用 PHP 7.4 语法特性，无需修改即可直接内置到较老版本的 WooCommerce / OpenCart 部署环境中。

---

## 支持与资源

- 文档：[paymos.io/zh-hans/docs/quick-start](https://paymos.io/zh-hans/docs/quick-start)
- API 凭证：[app.paymos.io/developers/api](https://app.paymos.io/developers/api)
- Webhook 控制台：[app.paymos.io/developers/webhooks](https://app.paymos.io/developers/webhooks)
- 鉴权详解：[paymos.io/zh-hans/docs/authentication](https://paymos.io/zh-hans/docs/authentication)
- Webhook 签名验证：[paymos.io/zh-hans/docs/webhooks/verify](https://paymos.io/zh-hans/docs/webhooks/verify)
- Webhook 重试计划：[paymos.io/zh-hans/docs/webhooks/retry](https://paymos.io/zh-hans/docs/webhooks/retry)
- 错误码目录：[paymos.io/zh-hans/docs/errors](https://paymos.io/zh-hans/docs/errors)
- 沙盒测试指南：[paymos.io/zh-hans/docs/testing](https://paymos.io/zh-hans/docs/testing)
- 服务状态：[paymos.io/zh-hans/status](https://paymos.io/zh-hans/status)
- 问题反馈：[github.com/paymos-labs/php-sdk/issues](https://github.com/paymos-labs/php-sdk/issues)
- 邮箱：[support@paymos.io](mailto:support@paymos.io)

---

## 更新日志

详见 [CHANGELOG.md](CHANGELOG.md)，或在 [paymos.io/zh-hans/changelog](https://paymos.io/zh-hans/changelog) 浏览公开版本发布记录。

---

## 许可证

MIT — 详见 [LICENSE](LICENSE)。
