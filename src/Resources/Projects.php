<?php

declare(strict_types=1);

namespace Paymos\Resources;

final class Projects extends BaseResource
{
    private const PATH = '/v1/projects';

    /**
     * Fetch live payment methods and checkout configuration for a project.
     * Requires a Payment (pk_) key.
     *
     * @param string $projectId
     * @return array
     */
    public function paymentMethods(string $projectId): array
    {
        $trimmed = trim($projectId);
        if ($trimmed === '') {
            throw new \InvalidArgumentException('projectId must be a non-empty string.');
        }
        if ($trimmed === '.' || $trimmed === '..') {
            throw new \InvalidArgumentException('projectId must not be a dot path segment.');
        }

        return $this->requestJson(
            'GET',
            self::PATH . '/' . rawurlencode($projectId) . '/payment-methods',
            null
        );
    }
}
