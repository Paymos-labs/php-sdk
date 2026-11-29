<?php

declare(strict_types=1);

use Paymos\Connect\DeviceConnectClient;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;

function test_device_connect_start_builds_official_verification_url()
{
    $transport = new MockTransport(array(new HttpResponse(200, json_encode(array(
        'device_code' => 'device-secret',
        'user_code' => 'ABCD-EFGH',
        'verification_uri' => 'https://app.paymos.io/connect/cms/verify',
        'verification_uri_complete' => 'https://app.paymos.io/connect/cms/verify?user_code=ABCD-EFGH',
        'expires_in' => 600,
        'interval' => 5,
    )), array())));
    $client = new DeviceConnectClient('https://app.paymos.io', $transport);

    $state = $client->start('woocommerce', 'https://shop.example/');

    assertSameValue('device-secret', $state['device_code'], 'Device code must be retained server-side.');
    assertTrueValue(strpos($state['verification_url'], 'cms=woocommerce') !== false, 'CMS slug must be added to approval URL.');
    assertTrueValue(strpos($state['verification_url'], 'source_url=https%3A%2F%2Fshop.example') !== false, 'Store URL must be added to approval URL.');
    $request = $transport->requests()[0];
    assertSameValue('https://app.paymos.io/connect/cms/device', $request['url'], 'Device endpoint must be fixed.');
    assertTrueValue(strpos($request['body'], 'client_id=paymos-cms') !== false, 'Public CMS client id must be sent.');
}

function test_device_connect_start_carries_return_url_and_drops_unusable_one()
{
    $payload = json_encode(array(
        'device_code' => 'device-secret',
        'user_code' => 'ABCD-EFGH',
        'verification_uri' => 'https://app.paymos.io/connect/cms/verify',
        'verification_uri_complete' => 'https://app.paymos.io/connect/cms/verify?user_code=ABCD-EFGH',
        'expires_in' => 600,
        'interval' => 5,
    ));

    // The admin page carries a query string, so it must survive encoding intact.
    $transport = new MockTransport(array(new HttpResponse(200, $payload, array())));
    $client = new DeviceConnectClient('https://app.paymos.io', $transport);
    $state = $client->start(
        'woocommerce',
        'https://shop.example/',
        'https://shop.example/wp-admin/admin.php?page=wc-settings&section=paymos'
    );
    assertTrueValue(
        strpos($state['verification_url'], 'return_url=https%3A%2F%2Fshop.example%2Fwp-admin%2Fadmin.php%3Fpage%3Dwc-settings%26section%3Dpaymos') !== false,
        'Admin return URL must be forwarded to the approval screen.'
    );

    // A non-HTTPS return URL is dropped rather than sent: the server would refuse it
    // anyway, and silently omitting it keeps the merchant on the working fallback.
    $transport = new MockTransport(array(new HttpResponse(200, $payload, array())));
    $client = new DeviceConnectClient('https://app.paymos.io', $transport);
    $state = $client->start('woocommerce', 'https://shop.example/', 'http://shop.example/wp-admin/');
    assertTrueValue(
        strpos($state['verification_url'], 'return_url=') === false,
        'A non-HTTPS return URL must not be forwarded.'
    );

    // Omitting it entirely stays valid — older plugin builds call start() with two arguments.
    $transport = new MockTransport(array(new HttpResponse(200, $payload, array())));
    $client = new DeviceConnectClient('https://app.paymos.io', $transport);
    $state = $client->start('woocommerce', 'https://shop.example/');
    assertTrueValue(
        strpos($state['verification_url'], 'return_url=') === false,
        'Callers that pass no return URL must keep the previous approval URL.'
    );
}

function test_device_connect_poll_returns_validated_hmac_credentials()
{
    $config = array(
        'schema' => 1,
        'plugin' => 'woocommerce',
        'source_url' => 'https://shop.example',
        'environments' => array(
            'sandbox' => array(
                'base_url' => 'https://api.paymos.io',
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_test',
            ),
            'live' => array(
                'base_url' => 'https://api.paymos.io',
                'api_key' => 'pk_live_123',
                'api_secret' => 'sk_live_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_live',
            ),
        ),
    );
    $transport = new MockTransport(array(new HttpResponse(200, json_encode(array(
        'access_token' => 'discard-me',
        'token_type' => 'Bearer',
        'paymos_config' => $config,
    )), array())));
    $client = new DeviceConnectClient('https://app.paymos.io', $transport);

    $result = $client->poll('device-secret');

    assertSameValue('connected', $result['status'], 'Successful poll must finish the connection.');
    assertSameValue('sk_test_123', $result['credentials']['sandbox']['api_secret'], 'Existing sandbox secret must be returned.');
    assertSameValue('whsec_live', $result['credentials']['live']['webhook_secret'], 'Live CMS webhook secret must be returned.');
    foreach (array('sandbox', 'live') as $environment) {
        assertSameValue(array(), $result['credentials'][$environment]['capabilities'], 'Old Connect responses must default to no capabilities.');
        assertSameValue(null, $result['credentials'][$environment]['refund_contract_version'], 'Old Connect responses must default to no refund contract version.');
        assertSameValue(false, $result['credentials'][$environment]['refunds_enabled'], 'Old Connect responses must default to a closed create gate.');
    }
}

function test_device_connect_poll_preserves_refund_capabilities_per_environment()
{
    $environments = array();
    foreach (array('sandbox' => 'test', 'live' => 'live') as $environment => $prefix) {
        $environments[$environment] = array(
            'base_url' => 'https://api.paymos.io',
            'api_key' => 'pk_' . $prefix . '_123',
            'api_secret' => 'sk_' . $prefix . '_123',
            'project_id' => 'prj_123',
            'webhook_secret' => 'whsec_' . $prefix,
            'capabilities' => array('invoice_refunds_v1'),
            'refund_contract_version' => 1,
            'refunds_enabled' => $environment === 'sandbox',
        );
    }
    $transport = new MockTransport(array(new HttpResponse(200, json_encode(array(
        'access_token' => 'discard-me',
        'token_type' => 'Bearer',
        'paymos_config' => array(
            'schema' => 1,
            'plugin' => 'woocommerce',
            'source_url' => 'https://shop.example',
            'environments' => $environments,
        ),
    )), array())));
    $client = new DeviceConnectClient('https://app.paymos.io', $transport);

    $result = $client->poll('device-secret');

    assertSameValue('connected', $result['status'], 'The refund handshake must keep Connect successful.');
    assertSameValue('woocommerce', $result['plugin'], 'The connected plugin must be retained.');
    assertSameValue('https://shop.example', $result['source_url'], 'The connected store URL must be retained.');
    assertSameValue($environments, $result['credentials'], 'Connect must preserve all credentials and the independent environment create gates.');
    assertFalseValue(isset($result['access_token']), 'The bootstrap access token must still be discarded.');
}

function test_device_connect_poll_preserves_pending_state()
{
    $transport = new MockTransport(array(new HttpResponse(400, '{"error":"authorization_pending"}', array())));
    $client = new DeviceConnectClient('https://app.paymos.io', $transport);

    $result = $client->poll('device-secret');

    assertSameValue('authorization_pending', $result['status'], 'Pending authorization must be pollable, not exceptional.');
}

function test_device_connect_poll_surfaces_the_server_reason()
{
    // A terminal error carries the only text that tells the merchant what to do.
    // Dropping it leaves them with a bare "connection failed" and no next step —
    // which is exactly what a real store hit on the webhook-endpoint cap.
    $transport = new MockTransport(array(new HttpResponse(400, json_encode(array(
        'error' => 'temporarily_unavailable',
        'error_description' => 'Maximum 10 webhook endpoints per environment reached.',
    )), array())));
    $client = new DeviceConnectClient('https://app.paymos.io', $transport);

    $message = '';
    try {
        $client->poll('device-secret');
    } catch (\RuntimeException $exception) {
        $message = $exception->getMessage();
    }

    assertSameValue(
        'Paymos connection failed: Maximum 10 webhook endpoints per environment reached.',
        $message,
        'A terminal connect error must carry the server description.'
    );
}

function test_device_connect_start_rejects_untrusted_verification_url_origins()
{
    $badUrls = array(
        'http://app.paymos.io/connect/cms/verify?user_code=ABCD',
        'https://evil.example/connect/cms/verify?user_code=ABCD',
        'https://user:pass@app.paymos.io/connect/cms/verify?user_code=ABCD',
        'https://app.paymos.io:8443/connect/cms/verify?user_code=ABCD',
        'https://app.paymos.io/connect/cms/verify#frag',
        'javascript:alert(1)',
    );
    foreach ($badUrls as $badUrl) {
        $transport = new MockTransport(array(new HttpResponse(200, json_encode(array(
            'device_code' => 'device-secret',
            'user_code' => 'ABCD-EFGH',
            'verification_uri_complete' => $badUrl,
            'expires_in' => 600,
        )), array())));
        $client = new DeviceConnectClient('https://app.paymos.io', $transport);
        $threw = false;
        try {
            $client->start('woocommerce', 'https://shop.example/');
        } catch (\RuntimeException $exception) {
            $threw = true;
        }
        assertTrueValue($threw, 'Untrusted verification_uri_complete must fail closed: ' . $badUrl);
    }
}
