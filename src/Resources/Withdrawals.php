<?php

declare(strict_types=1);

namespace Paymos\Resources;

final class Withdrawals extends BaseResource
{
    private const PATH = '/v1/withdrawals';
    private const SANDBOX_PATH = '/v1/sandbox/withdrawals';

    private const LIST_FILTERS = array(
        'cursor', 'created_from', 'created_to', 'external_order_id', 'limit', 'status',
    );

    /**
     * List effective withdrawal currency/network pairs, minimums, fees, and limits for this Payout key.
     *
     * @return array
     */
    public function options(): array
    {
        return $this->requestJson('GET', self::PATH . '/options', null);
    }

    /**
     * Statelessly estimate fee, destination state, total debit, and blockers for a withdrawal.
     *
     * @param array $payload
     * @return array
     */
    public function estimate(array $payload): array
    {
        return $this->requestJson('POST', self::PATH . '/estimate', self::sanitizeEstimatePayload($payload));
    }

    /**
     * @param array $payload
     * @return array
     */
    public function create(array $payload)
    {
        return $this->requestJson('POST', self::PATH, self::sanitizeCreatePayload($payload));
    }

    /**
     * Omit null optional max_fee and guard against float money values without mutating caller data.
     *
     * @param array $payload
     * @return array
     */
    private static function sanitizeCreatePayload(array $payload): array
    {
        if (array_key_exists('max_fee', $payload)) {
            if ($payload['max_fee'] === null) {
                unset($payload['max_fee']);
            } elseif (!is_string($payload['max_fee'])) {
                throw new \InvalidArgumentException('Withdrawal max_fee must be a decimal string.');
            }
        }

        return $payload;
    }

    /**
     * Omit null optional estimate fields and ensure amount is a decimal string when supplied.
     *
     * @param array $payload
     * @return array
     */
    private static function sanitizeEstimatePayload(array $payload): array
    {
        foreach (array('destination_address', 'amount') as $optionalKey) {
            if (array_key_exists($optionalKey, $payload) && $payload[$optionalKey] === null) {
                unset($payload[$optionalKey]);
            }
        }
        if (isset($payload['amount']) && !is_string($payload['amount'])) {
            throw new \InvalidArgumentException('Withdrawal estimate amount must be a decimal string.');
        }

        return $payload;
    }

    /**
     * @return array
     */
    public function get($withdrawalId)
    {
        return $this->requestJson('GET', self::PATH . '/' . self::encodeRequiredId($withdrawalId, 'withdrawalId'), null);
    }

    /**
     * @param array $filters
     * @return array{items: array, next_cursor: string|null}
     */
    public function listPage(array $filters = array())
    {
        return $this->requestJson(
            'GET',
            self::PATH,
            null,
            $this->buildQuery($filters, self::LIST_FILTERS, array('status'))
        );
    }

    /**
     * @param array $filters
     * @param int $maxPages
     * @return \Generator
     */
    public function iterate(array $filters = array(), $maxPages = 100)
    {
        if (!is_int($maxPages) || $maxPages < 1) {
            throw new \InvalidArgumentException('maxPages must be a positive integer.');
        }

        if (isset($filters['cursor']) && !is_string($filters['cursor'])) {
            throw new \InvalidArgumentException('cursor must be a string.');
        }
        $cursor = isset($filters['cursor']) ? $filters['cursor'] : null;
        $seen = array();
        if ($cursor !== null && $cursor !== '') {
            $seen[$cursor] = true;
        }
        for ($pageNumber = 0; $pageNumber < $maxPages; $pageNumber++) {
            if ($cursor === null) {
                unset($filters['cursor']);
            } else {
                $filters['cursor'] = $cursor;
            }

            $page = $this->listPage($filters);
            $items = isset($page['items']) && is_array($page['items']) ? $page['items'] : array();
            foreach ($items as $item) {
                yield $item;
            }

            $next = isset($page['next_cursor']) && is_string($page['next_cursor'])
                && $page['next_cursor'] !== '' ? $page['next_cursor'] : null;
            if ($next === null) {
                return;
            }
            if (isset($seen[$next])) {
                throw new \RuntimeException('Paymos API returned the same pagination cursor twice.');
            }
            $seen[$next] = true;
            $cursor = $next;
        }
    }

    /**
     * Cancel a withdrawal. The server requires a non-empty reason
     * (max length 500) — see Application.Withdrawals.CancelWithdrawalFormValidator.
     *
     * @param string $withdrawalId Prefixed id (e.g. "wdr_…").
     * @param string $reason       Free-form reason (1..500 chars).
     * @return array               WithdrawalStatusContract.
     */
    public function cancel($withdrawalId, $reason)
    {
        $encodedId = self::encodeRequiredId($withdrawalId, 'withdrawalId');
        if (!is_string($reason) || trim($reason) === '') {
            throw new \InvalidArgumentException('Withdrawal cancel requires a non-empty reason.');
        }

        return $this->requestJson(
            'POST',
            self::PATH . '/' . $encodedId . '/cancel',
            array('reason' => $reason)
        );
    }

    /**
     * @return array
     */
    public function simulateCompletion($withdrawalId)
    {
        return $this->requestJson(
            'POST',
            self::SANDBOX_PATH . '/' . self::encodeRequiredId($withdrawalId, 'withdrawalId') . '/simulate-completion',
            null
        );
    }

    /**
     * @param mixed $id
     * @param string $name
     * @return string
     */
    private static function encodeRequiredId($id, string $name): string
    {
        if (!is_string($id) || trim($id) === '') {
            throw new \InvalidArgumentException($name . ' must be a non-empty string.');
        }
        $trimmed = trim($id);
        if ($trimmed === '.' || $trimmed === '..') {
            throw new \InvalidArgumentException($name . ' must not be a dot path segment.');
        }

        return rawurlencode($id);
    }
}
