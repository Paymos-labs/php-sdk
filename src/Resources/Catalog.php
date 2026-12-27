<?php

declare(strict_types=1);

namespace Paymos\Resources;

final class Catalog extends BaseResource
{
    private const PATH = '/v1/catalog';

    /**
     * Fetch the public asset catalog anonymously (no Authorization or X-Request-Timestamp headers).
     *
     * @return array
     */
    public function get(): array
    {
        return $this->requestJson('GET', self::PATH, null, '', false);
    }
}
