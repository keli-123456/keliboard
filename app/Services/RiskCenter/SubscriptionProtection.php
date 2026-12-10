<?php

namespace App\Services\RiskCenter;

use App\Services\Plugin\InterceptResponseException;
use Symfony\Component\HttpFoundation\Response;

final class SubscriptionProtection
{
    use SubscriptionChecks;

    public function __construct(private array $config) {}

    private function getConfig(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? $this->config : ($this->config[$key] ?? $default);
    }

    private function intercept(Response $response): never
    {
        throw new InterceptResponseException($response);
    }
}
