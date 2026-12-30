<?php

declare(strict_types=1);

namespace Paymos\Resources;

final class System extends BaseResource
{
    /**
     * Fetch server time anonymously (no Authorization or X-Request-Timestamp headers).
     *
     * @return array{server_time: int}
     */
    public function time()
    {
        return $this->requestJson('GET', '/v1/time', null, '', false);
    }
}
