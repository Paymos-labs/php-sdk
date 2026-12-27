<?php

declare(strict_types=1);

namespace Paymos\Resources;

final class Rates extends BaseResource
{
    private const PATH = '/v1/rates';

    private const FILTERS = array('currency', 'fiat');

    /**
     * Fetch current crypto-to-fiat exchange rates.
     *
     * Both `currency` and `fiat` may be passed as a single string or an array of strings.
     *
     * @param array $filters
     * @return array
     */
    public function get(array $filters = array()): array
    {
        return $this->requestJson(
            'GET',
            self::PATH,
            null,
            $this->buildQuery($filters, self::FILTERS, self::FILTERS)
        );
    }
}
