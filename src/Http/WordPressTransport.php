<?php

declare(strict_types=1);

namespace Paymos\Http;

/**
 * Safe WordPress HTTP API adapter shared by all official WordPress plugins.
 * Redirects are disabled so signed requests and device codes never cross hosts.
 */
final class WordPressTransport implements TransportInterface
{
    /** @var bool */
    private $allowInsecureHttpForTests;

    public function __construct($allowInsecureHttpForTests = false)
    {
        $this->allowInsecureHttpForTests = (bool) $allowInsecureHttpForTests;
    }

    public function request($method, $url, array $headers, $body, $timeoutSeconds)
    {
        $scheme = strtolower((string) parse_url((string) $url, PHP_URL_SCHEME));
        if ($scheme !== 'https' && !($this->allowInsecureHttpForTests && $scheme === 'http')) {
            throw new \InvalidArgumentException('WordPressTransport requires an HTTPS URL.');
        }

        if (!function_exists('wp_safe_remote_request')) {
            throw new \RuntimeException('The WordPress HTTP API is unavailable.');
        }

        $timeout = (float) $timeoutSeconds;
        $response = wp_safe_remote_request($url, array(
            'method' => strtoupper((string) $method),
            'timeout' => $timeout > 0.0 ? max(0.1, $timeout) : 1.0,
            'redirection' => 0,
            'sslverify' => true,
            'blocking' => true,
            'headers' => $headers,
            'body' => $body,
            'data_format' => 'body',
            'reject_unsafe_urls' => true,
        ));

        if (is_wp_error($response)) {
            throw new \RuntimeException('Paymos API request failed.');
        }

        return new HttpResponse(
            (int) wp_remote_retrieve_response_code($response),
            (string) wp_remote_retrieve_body($response),
            self::headers($response)
        );
    }

    /** @return array<string, string> */
    private static function headers(array $response)
    {
        $source = wp_remote_retrieve_headers($response);
        if (is_object($source) && method_exists($source, 'getAll')) {
            $source = $source->getAll();
        }
        if (!is_array($source)) {
            return array();
        }

        $headers = array();
        foreach ($source as $name => $value) {
            if (is_array($value)) {
                $value = implode(', ', array_map('strval', $value));
            }
            if (is_scalar($value)) {
                $headers[strtolower((string) $name)] = (string) $value;
            }
        }
        return $headers;
    }
}
