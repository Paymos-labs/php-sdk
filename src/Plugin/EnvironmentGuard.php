<?php

declare(strict_types=1);

namespace Paymos\Plugin;

/**
 * Fail-closed environment isolation guard shared by Paymos CMS plugins.
 *
 * Enforces exact active-environment matching before order/invoice settlement
 * and strict boolean validation of Paymos `is_test` flags.
 */
final class EnvironmentGuard
{
    public const SANDBOX = 'sandbox';
    public const LIVE = 'live';

    /**
     * Normalize an environment identifier to 'sandbox' or 'live'.
     *
     * Every unknown, empty, null, or non-string value fails closed by returning ''.
     *
     * @param mixed $environment
     * @return string
     */
    public static function normalize($environment): string
    {
        if (!is_string($environment)) {
            return '';
        }

        $normalized = strtolower(trim($environment, " \t\n\r\x0B"));
        if ($normalized === self::SANDBOX || $normalized === self::LIVE) {
            return $normalized;
        }

        return '';
    }

    /**
     * Allow settlement only when both environments normalize to a valid mode
     * ('sandbox' or 'live') and match strictly.
     *
     * @param mixed $attemptEnvironment
     * @param mixed $activeEnvironment
     * @return bool
     */
    public static function isSettlementAllowed($attemptEnvironment, $activeEnvironment): bool
    {
        $attempt = self::normalize($attemptEnvironment);
        if ($attempt === '') {
            return false;
        }

        return $attempt === self::normalize($activeEnvironment);
    }

    /**
     * Enforce strict boolean `is_test` parity with the given environment:
     * 'sandbox' requires `true`, 'live' requires `false`.
     *
     * Omitted, null, numeric, string, or array values always fail closed.
     *
     * @param mixed $isTest
     * @param mixed $environment
     * @return bool
     */
    public static function matchesIsTest($isTest, $environment): bool
    {
        if (!is_bool($isTest)) {
            return false;
        }

        $normalized = self::normalize($environment);
        if ($normalized === '') {
            return false;
        }

        return $isTest === ($normalized === self::SANDBOX);
    }

    /**
     * Format a human-readable manual-review note identifying the invoice,
     * the normalized attempt environment (or 'unknown'), and the normalized
     * active gateway environment (or 'disconnected').
     *
     * @param mixed $invoiceId
     * @param mixed $attemptEnvironment
     * @param mixed $activeEnvironment
     * @return string
     */
    public static function mismatchNote($invoiceId, $attemptEnvironment, $activeEnvironment): string
    {
        $invoiceLabel = (is_string($invoiceId) || is_int($invoiceId)) && trim((string) $invoiceId) !== ''
            ? trim((string) $invoiceId)
            : 'n/a';

        $attempt = self::normalize($attemptEnvironment);
        $attemptLabel = $attempt !== '' ? $attempt : 'unknown';

        $active = self::normalize($activeEnvironment);
        $activeLabel = $active !== '' ? $active : 'disconnected';

        return sprintf(
            'Paymos payment %s was verified in %s environment, but the active gateway environment is %s. Automatic settlement blocked; manual review required.',
            $invoiceLabel,
            $attemptLabel,
            $activeLabel
        );
    }
}
