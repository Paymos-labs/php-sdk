<?php

declare(strict_types=1);

namespace Paymos;

/**
 * Configuration for the Paymos\Client.
 *
 * The credentials are issued at /developers/api in the Paymos
 * dashboard. Wire format:
 *
 *   API Key       — pk_test_<base62>   (Payment, Sandbox)
 *                   pk_live_<base62>   (Payment, Production)
 *                   rk_test_<base62>   (Payout,  Sandbox)
 *                   rk_live_<base62>   (Payout,  Production)
 *
 *   API Secret    — sk_test_<base62>   (Sandbox)
 *                   sk_live_<base62>   (Production)
 *
 * The environment (sandbox vs production) is encoded in the key itself —
 * there is no separate header. Sandbox-only endpoints under /v1/sandbox/…
 * still require a *_test_* key and reject *_live_* keys with HTTP 403.
 */
final class ClientConfig
{
    /** @var string */
    private $apiKey;

    /** @var string */
    private $apiSecret;

    /** @var string */
    private $baseUrl;

    /** @var int */
    private $timeoutSeconds;

    public function __construct($apiKey, $apiSecret, $baseUrl = 'https://api.paymos.io', $timeoutSeconds = 30)
    {
        $this->apiKey = $this->requireNonEmptyString($apiKey, 'apiKey');
        $this->apiSecret = $this->requireNonEmptyString($apiSecret, 'apiSecret');
        $this->baseUrl = $this->validateBaseUrl($this->requireNonEmptyString($baseUrl, 'baseUrl'));
        $this->timeoutSeconds = (int) $timeoutSeconds;

        if ($this->timeoutSeconds <= 0) {
            throw new \InvalidArgumentException('timeoutSeconds must be greater than zero.');
        }
    }

    /**
     * True when the configured API key targets the sandbox environment
     * (i.e. starts with `pk_test_` or `rk_test_`).
     */
    public function isSandbox()
    {
        return strncmp($this->apiKey, 'pk_test_', 8) === 0
            || strncmp($this->apiKey, 'rk_test_', 8) === 0;
    }

    public function apiKey()
    {
        return $this->apiKey;
    }

    public function apiSecret()
    {
        return $this->apiSecret;
    }

    public function baseUrl()
    {
        return $this->baseUrl;
    }

    public function timeoutSeconds()
    {
        return $this->timeoutSeconds;
    }

    private function requireNonEmptyString($value, $name)
    {
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException($name . ' must be a non-empty string.');
        }

        return $value;
    }

    /**
     * Validates that the base URL is an HTTPS origin (or loopback HTTP for local tests)
     * without userinfo, non-root path, query, fragment, or percent-encoded authority.
     * Mirrors the canonical Rust SDK's validate_base_url.
     *
     * @param string $value
     * @return string
     */
    private function validateBaseUrl($value)
    {
        if (preg_match('/[\x00-\x20\x7F%?#@\\\\]/', $value) === 1) {
            throw new \InvalidArgumentException(
                'baseUrl must contain only scheme and authority without userinfo, query, fragment, or percent-encoding.'
            );
        }

        if (preg_match('#\Ahttps?://#i', $value) !== 1) {
            throw new \InvalidArgumentException(
                'baseUrl must use HTTPS (HTTP is allowed only for loopback tests).'
            );
        }

        $schemeSeparator = strpos($value, '://');
        if ($schemeSeparator === false) {
            throw new \InvalidArgumentException('baseUrl must contain only scheme and authority.');
        }

        $rest = substr($value, $schemeSeparator + 3);
        $slashPos = strpos($rest, '/');
        $rawAuthority = $slashPos === false ? $rest : substr($rest, 0, $slashPos);
        $rawPath = $slashPos === false ? '' : substr($rest, $slashPos);

        if ($rawAuthority === '' || substr($rawAuthority, -1) === ':') {
            throw new \InvalidArgumentException('baseUrl must contain a non-empty host.');
        }
        if ($rawPath !== '' && $rawPath !== '/') {
            throw new \InvalidArgumentException('baseUrl must contain only scheme and authority without a path.');
        }

        $parts = parse_url($value);
        if (!is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || trim((string) $parts['host']) === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('baseUrl must contain only scheme and authority.');
        }

        $parsedPath = isset($parts['path']) ? (string) $parts['path'] : '';
        if ($parsedPath !== '' && $parsedPath !== '/') {
            throw new \InvalidArgumentException('baseUrl must contain only scheme and authority without a path.');
        }

        if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
            throw new \InvalidArgumentException('baseUrl port must be between 1 and 65535.');
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $bareHost = ($host[0] === '[' && substr($host, -1) === ']') ? substr($host, 1, -1) : $host;
        if ($bareHost === '') {
            throw new \InvalidArgumentException('baseUrl must contain a non-empty host.');
        }
        if ($host[0] === '[' && filter_var($bareHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            throw new \InvalidArgumentException('baseUrl IPv6 host is invalid.');
        }

        $loopback = $bareHost === 'localhost'
            || $bareHost === '127.0.0.1'
            || $bareHost === '::1';

        if ($scheme !== 'https' && !($scheme === 'http' && $loopback)) {
            throw new \InvalidArgumentException(
                'baseUrl must use HTTPS (HTTP is allowed only for loopback tests).'
            );
        }

        return substr($value, -1) === '/' ? substr($value, 0, -1) : $value;
    }
}

