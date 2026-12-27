<?php

declare(strict_types=1);

use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Exception\ApiException;
use Paymos\Exception\ConflictException;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use Paymos\Http\RequestSigner;

function discovery_contract(): array
{
    $value = json_decode((string) file_get_contents(__DIR__ . '/../conformance/contract.json'), true);
    if (!is_array($value)) {
        throw new RuntimeException('Invalid SDK conformance contract.');
    }

    return $value;
}

function test_catalog_get_is_anonymous_and_preserves_forward_compatible_values()
{
    $contract = discovery_contract();
    $response = $contract['vectors']['catalog']['get']['response'];
    $response['items'][] = array(
        'currency' => 'EURC',
        'network' => 'FUTURE_L2_NET',
        'chain_id' => 999999,
        'token_decimals' => 6,
        'withdrawal_amount_precision' => 6,
        'contract_address' => null,
        'deposit_status' => 'degraded_future',
        'withdrawal_status' => 'maintenance_future',
        'min_deposit' => null,
        'min_withdrawal' => '0.000001',
    );

    $clockCalled = false;
    $transport = new MockTransport(array(
        new HttpResponse(200, (string) json_encode($response), array('Cache-Control' => 'public, max-age=60')),
    ));
    $client = new Client(
        new ClientConfig('pk_test_key', 'sk_test_secret'),
        $transport,
        static function () use (&$clockCalled) {
            $clockCalled = true;
            return 1700000000;
        }
    );

    $catalog = $client->catalog()->get();

    assertFalseValue($clockCalled, 'Anonymous /v1/catalog must not invoke clock for signing.');
    assertSameValue('1.00', $catalog['min_invoice_usd'], 'min_invoice_usd stays a decimal string.');
    assertSameValue('1000000.00', $catalog['max_invoice_usd'], 'max_invoice_usd stays a decimal string.');
    assertSameValue(array('USD', 'EUR'), $catalog['fiat_currencies'], 'fiat_currencies must decode.');
    assertSameValue('TRC20', $catalog['items'][0]['network'], 'Known network decodes.');
    assertSameValue('FUTURE_L2_NET', $catalog['items'][1]['network'], 'Unknown future network must not crash.');
    assertSameValue('degraded_future', $catalog['items'][1]['deposit_status'], 'Unknown future deposit_status must pass through.');
    assertSameValue('maintenance_future', $catalog['items'][1]['withdrawal_status'], 'Unknown future withdrawal_status must pass through.');

    $req = $transport->requests()[0];
    assertSameValue('GET', $req['method'], 'Catalog must use GET.');
    assertSameValue('https://api.paymos.io/v1/catalog', $req['url'], 'Catalog must hit /v1/catalog.');
    assertSameValue('', $req['body'], 'Catalog must send empty body.');
    assertFalseValue(isset($req['headers']['Authorization']), 'Anonymous /v1/catalog MUST NOT send Authorization header.');
    assertFalseValue(isset($req['headers']['X-Request-Timestamp']), 'Anonymous /v1/catalog MUST NOT send X-Request-Timestamp header.');
    assertSameValue('application/json', $req['headers']['Accept'], 'Catalog sends Accept header.');
}

function test_rates_get_sorts_repeatable_filters_and_signs_query()
{
    $contract = discovery_contract();
    $response = $contract['vectors']['rates']['get']['response'];
    $transport = new MockTransport(array(
        new HttpResponse(200, (string) json_encode($response), array()),
        new HttpResponse(200, (string) json_encode($response), array()),
    ));
    $client = new Client(
        new ClientConfig('pk_test_key', 'sk_test_secret'),
        $transport,
        static function () {
            return 1700000000;
        }
    );

    $rates = $client->rates()->get(array(
        'fiat' => array('USD', 'EUR'),
        'currency' => array('USDT', 'USDC'),
    ));
    $client->rates()->get();

    assertSameValue('1', $rates['items'][0]['rate'], 'Rate must stay a decimal string.');
    assertSameValue(1766700000, $rates['items'][0]['as_of'], 'as_of must decode as int.');

    $req = $transport->requests()[0];
    $expectedQuery = '?currency=USDC&currency=USDT&fiat=EUR&fiat=USD';
    assertSameValue('https://api.paymos.io/v1/rates' . $expectedQuery, $req['url'], 'Rates must RFC 3986 sort keys and repeated values.');
    assertSameValue(
        RequestSigner::authorizationHeader('pk_test_key', 'sk_test_secret', '1700000000', 'GET', '/v1/rates', $expectedQuery, ''),
        $req['headers']['Authorization'],
        'Rates request must sign the exact sorted query string.'
    );
    assertSameValue('1700000000', $req['headers']['X-Request-Timestamp'], 'Rates sends timestamp header.');
    assertSameValue('https://api.paymos.io/v1/rates', $transport->requests()[1]['url'], 'Unfiltered rates sends no query.');
}

function test_projects_payment_methods_encodes_project_id_and_decodes_fields()
{
    $contract = discovery_contract();
    $response = $contract['vectors']['projects']['payment_methods']['response'];
    $transport = new MockTransport(array(
        new HttpResponse(200, (string) json_encode($response), array()),
    ));
    $client = new Client(
        new ClientConfig('pk_test_key', 'sk_test_secret'),
        $transport,
        static function () {
            return 1700000000;
        }
    );

    $result = $client->projects()->paymentMethods('prj/1 ?');

    assertSameValue('prj_1', $result['project_id'], 'project_id decodes.');
    assertSameValue(false, $result['is_test'], 'is_test decodes.');
    assertSameValue('1.00', $result['min_invoice_usd'], 'min_invoice_usd stays string.');
    assertSameValue('1000000.00', $result['max_invoice_usd'], 'max_invoice_usd stays string.');
    assertSameValue('50000.00', $result['max_deposit_usd'], 'max_deposit_usd stays string.');
    assertSameValue(0, $result['customer_fee_percent'], 'customer_fee_percent decodes.');
    assertSameValue(1800, $result['payment_window_seconds'], 'payment_window_seconds decodes.');
    assertSameValue(array('USD', 'EUR'), $result['fiat_currencies'], 'fiat_currencies decodes.');
    assertSameValue(6, $result['items'][0]['token_decimals'], 'token_decimals decodes.');
    assertSameValue('1', $result['items'][0]['min_deposit'], 'min_deposit stays string.');

    $req = $transport->requests()[0];
    assertSameValue('GET', $req['method'], 'paymentMethods must use GET.');
    assertSameValue(
        'https://api.paymos.io/v1/projects/prj%2F1%20%3F/payment-methods',
        $req['url'],
        'paymentMethods must URL-encode project_id.'
    );
    assertTrueValue(isset($req['headers']['Authorization']), 'paymentMethods must be HMAC-signed.');

    $threw = false;
    try {
        $client->projects()->paymentMethods('   ');
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    assertTrueValue($threw, 'Blank project_id must be rejected locally.');
}

function test_withdrawals_options_estimate_max_fee_and_list_chain_fields()
{
    $contract = discovery_contract();
    $optionsResponse = $contract['vectors']['withdrawals']['options']['response'];
    $estimateVector = $contract['vectors']['withdrawals']['estimate'];
    $estimateResponse = $estimateVector['response'];
    $estimateResponse['destination_state'] = 'future_destination_state';
    $estimateResponse['blockers'] = array('whitelist_required', 'future_compliance_blocker');
    $createVector = $contract['vectors']['withdrawals']['create_controls'];

    $listPage = array(
        'items' => array(
            array(
                'withdrawal_id' => 'wdr_1',
                'external_order_id' => 'payout-order-1',
                'status' => 'completed',
                'is_final' => true,
                'is_test' => false,
                'amount' => '10',
                'fee' => '0.85',
                'currency' => 'USDT',
                'network' => 'TRC20',
                'destination_address' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7',
                'tx_hash' => '0xabc123',
                'explorer_url' => 'https://tronscan.org/#/transaction/0xabc123',
                'created_at' => 1766700000,
                'completed_at' => 1766700060,
            ),
        ),
        'next_cursor' => null,
    );

    $transport = new MockTransport(array(
        new HttpResponse(200, (string) json_encode($optionsResponse), array()),
        new HttpResponse(200, (string) json_encode($estimateResponse), array()),
        new HttpResponse(200, (string) json_encode($estimateResponse), array()),
        new HttpResponse(201, '{"withdrawal_id":"wdr_1"}', array()),
        new HttpResponse(201, '{"withdrawal_id":"wdr_2"}', array()),
        new HttpResponse(200, (string) json_encode($listPage), array()),
    ));
    $client = new Client(
        new ClientConfig('rk_test_key', 'sk_test_secret'),
        $transport,
        static function () {
            return 1700000000;
        }
    );

    $options = $client->withdrawals()->options();
    assertSameValue(false, $options['is_test'], 'options.is_test decodes.');
    assertSameValue('0.85', $options['items'][0]['fee'], 'options.items[].fee stays decimal string.');
    assertSameValue('1.7', $options['items'][0]['cold_destination_fee'], 'options.items[].cold_destination_fee stays string.');
    assertSameValue('50000.00', $options['limits']['max_amount_usd'], 'options.limits.max_amount_usd stays string.');
    assertSameValue(19, $options['limits']['free_slots'], 'options.limits.free_slots decodes.');

    $estimate = $client->withdrawals()->estimate($estimateVector['body']);
    assertSameValue('1.7', $estimate['fee'], 'estimate.fee stays decimal string.');
    assertSameValue('11.7', $estimate['total_debit'], 'estimate.total_debit stays decimal string.');
    assertSameValue('future_destination_state', $estimate['destination_state'], 'Unknown future destination_state passes through.');
    assertSameValue(
        array('whitelist_required', 'future_compliance_blocker'),
        $estimate['blockers'],
        'Unknown future blocker strings pass through.'
    );

    $estimateInputWithNulls = array(
        'currency' => 'USDT',
        'network' => 'TRC20',
        'destination_address' => null,
        'amount' => null,
    );
    $client->withdrawals()->estimate($estimateInputWithNulls);
    assertSameValue(null, $estimateInputWithNulls['amount'], 'Caller estimate array must not be mutated.');

    $client->withdrawals()->create($createVector['body']);

    $createWithNullMaxFee = $createVector['body'];
    $createWithNullMaxFee['max_fee'] = null;
    $client->withdrawals()->create($createWithNullMaxFee);
    assertSameValue(null, $createWithNullMaxFee['max_fee'], 'Caller create array must not be mutated.');

    $page = $client->withdrawals()->listPage();
    assertSameValue('0xabc123', $page['items'][0]['tx_hash'], 'listPage item exposes tx_hash.');
    assertSameValue('https://tronscan.org/#/transaction/0xabc123', $page['items'][0]['explorer_url'], 'listPage item exposes explorer_url.');

    $requests = $transport->requests();
    assertSameValue('https://api.paymos.io/v1/withdrawals/options', $requests[0]['url'], 'options path.');
    assertSameValue('https://api.paymos.io/v1/withdrawals/estimate', $requests[1]['url'], 'estimate path.');
    assertSameValue(
        $estimateVector['body'],
        json_decode($requests[1]['body'], true),
        'estimate serializes decimal amount as string.'
    );
    assertSameValue(
        array('currency' => 'USDT', 'network' => 'TRC20'),
        json_decode($requests[2]['body'], true),
        'estimate omits null optional fields.'
    );
    $createWireWithMaxFee = json_decode($requests[3]['body'], true);
    assertSameValue('1.00', $createWireWithMaxFee['max_fee'], 'create serializes max_fee as string.');
    $createWireWithoutMaxFee = json_decode($requests[4]['body'], true);
    assertFalseValue(array_key_exists('max_fee', $createWireWithoutMaxFee), 'create omits null max_fee.');

    $floatRejected = false;
    try {
        $badCreate = $createVector['body'];
        $badCreate['max_fee'] = 1.5;
        $client->withdrawals()->create($badCreate);
    } catch (\InvalidArgumentException $e) {
        $floatRejected = true;
    }
    assertTrueValue($floatRejected, 'Float max_fee must be rejected.');
}

function test_problem_details_409_conflict_extensions_and_contract_operation_count()
{
    $contract = discovery_contract();
    $operationCount = 0;
    foreach ($contract['resources'] as $operations) {
        $operationCount += count($operations);
    }
    assertSameValue(30, $operationCount, 'Synced contract.json must define all 30 Merchant API operations.');

    $feeExceeded = $contract['vectors']['problem_details']['withdrawal_fee_exceeded'];
    $exFee = ApiException::fromResponse(409, (string) json_encode($feeExceeded));
    assertTrueValue($exFee instanceof ConflictException, '409 withdrawal_fee_exceeded yields ConflictException.');
    assertSameValue('withdrawal_fee_exceeded', $exFee->errorCode(), 'errorCode() matches withdrawal_fee_exceeded.');
    assertSameValue('1.7', $exFee->actualFee(), 'actualFee() reads actual_fee.');
    assertSameValue('1.0', $exFee->maxFee(), 'maxFee() reads max_fee.');
    assertSameValue(null, $exFee->existingWithdrawalId(), 'existingWithdrawalId() is null when absent.');
    assertSameValue(array(), $exFee->conflictingFields(), 'conflictingFields() is empty when absent.');

    $idempotencyConflict = $contract['vectors']['problem_details']['withdrawal_idempotency_conflict'];
    $exConflict = ApiException::fromResponse(409, (string) json_encode($idempotencyConflict));
    assertTrueValue($exConflict instanceof ConflictException, '409 withdrawal_idempotency_conflict yields ConflictException.');
    assertSameValue('withdrawal_idempotency_conflict', $exConflict->errorCode(), 'errorCode() matches withdrawal_idempotency_conflict.');
    assertSameValue('wdr_74BPZFhr9qy9Uz2fbRkdJX', $exConflict->existingWithdrawalId(), 'existingWithdrawalId() reads existing_withdrawal_id.');
    assertSameValue(array('amount', 'network'), $exConflict->conflictingFields(), 'conflictingFields() reads conflicting_fields.');
    assertSameValue(null, $exConflict->actualFee(), 'actualFee() is null when absent.');
    assertSameValue(null, $exConflict->maxFee(), 'maxFee() is null when absent.');
}
