<?php

declare(strict_types=1);

use Paymos\ClientConfig;

function test_client_config_detects_sandbox_from_pk_test_key()
{
    $cfg = new ClientConfig('pk_test_aaa', 'sk_test_bbb');
    assertTrueValue($cfg->isSandbox(), 'pk_test_… key must be classified as sandbox.');
}

function test_client_config_detects_sandbox_from_rk_test_key()
{
    $cfg = new ClientConfig('rk_test_aaa', 'sk_test_bbb');
    assertTrueValue($cfg->isSandbox(), 'rk_test_… key must be classified as sandbox.');
}

function test_client_config_detects_production_from_live_key()
{
    $cfg = new ClientConfig('pk_live_aaa', 'sk_live_bbb');
    assertFalseValue($cfg->isSandbox(), 'pk_live_… key must be classified as production.');
}

function test_client_config_rejects_empty_credentials()
{
    $threw = false;
    try {
        new ClientConfig('', 'sk_test_bbb');
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    assertTrueValue($threw, 'Empty apiKey must be rejected.');

    $threw = false;
    try {
        new ClientConfig('pk_test_aaa', '');
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    assertTrueValue($threw, 'Empty apiSecret must be rejected.');
}

function test_client_config_rejects_non_positive_timeout()
{
    $threw = false;
    try {
        new ClientConfig('pk_test_aaa', 'sk_test_bbb', 'https://api.paymos.io', 0);
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    assertTrueValue($threw, 'Zero timeout must be rejected.');
}

function test_client_config_base_url_origin_validation_accepts_https_and_loopback_http()
{
    $validCases = array(
        'https://api.paymos.io' => 'https://api.paymos.io',
        'https://api.paymos.io/' => 'https://api.paymos.io',
        'https://sandbox.paymos.io:8443/' => 'https://sandbox.paymos.io:8443',
        'http://localhost:8080' => 'http://localhost:8080',
        'http://localhost:8080/' => 'http://localhost:8080',
        'http://127.0.0.1:8080' => 'http://127.0.0.1:8080',
        'http://127.0.0.1:8080/' => 'http://127.0.0.1:8080',
        'http://[::1]:8080' => 'http://[::1]:8080',
        'http://[::1]:8080/' => 'http://[::1]:8080',
    );

    foreach ($validCases as $input => $expected) {
        $cfg = new ClientConfig('pk_test_aaa', 'sk_test_bbb', $input);
        assertSameValue($expected, $cfg->baseUrl(), 'Valid baseUrl must normalize cleanly: ' . $input);
    }
}

function test_client_config_base_url_origin_validation_rejects_malformed_and_non_origin_urls()
{
    $invalidUrls = array(
        'http://api.paymos.io',
        'http://example.com:8080',
        'ftp://api.paymos.io',
        'https://',
        'https://:443',
        'https://api.paymos.io:',
        'https:api.paymos.io',
        'https://api.paymos.io/v1',
        'https://api.paymos.io/proxy',
        'https://api.paymos.io//',
        'https://api.paymos.io///',
        'http://127.0.0.1:8080/v1',
        'http://127.0.0.1:8080///',
        'https://api.paymos.io/.',
        'https://api.paymos.io/a/..',
        'https://api.paymos.io?foo=bar',
        'https://api.paymos.io/?foo=bar',
        'https://api.paymos.io?',
        'https://api.paymos.io#frag',
        'https://api.paymos.io/#frag',
        'https://api.paymos.io#',
        'https://user:pass@api.paymos.io',
        'https://user@api.paymos.io',
        'https://:pass@api.paymos.io',
        'https://@api.paymos.io',
        'http://user:pass@127.0.0.1:8080',
        'https://%6c%6f%63%61%6c%68%6f%73%74',
        'http://%6c%6f%63%61%6c%68%6f%73%74:8080',
        'https://api.paymos.io%2e',
        'http://[::1%25eth0]:8080',
        'https://api.paymos.io\\v1',
        "https://api.paymos.io\r\n",
    );

    foreach ($invalidUrls as $badUrl) {
        $threw = false;
        try {
            new ClientConfig('pk_test_aaa', 'sk_test_bbb', $badUrl);
        } catch (\InvalidArgumentException $e) {
            $threw = true;
        }
        assertTrueValue($threw, 'Invalid baseUrl must be rejected: ' . $badUrl);
    }
}
