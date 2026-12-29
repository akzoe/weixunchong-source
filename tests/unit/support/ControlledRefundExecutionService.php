<?php

declare(strict_types=1);

final class ControlledRefundExecutionService extends RefundExecutionService
{
    private string $controlledProvider;

    /** @var callable */
    private $controlledTransport;

    /** @var array<string,mixed> */
    private array $controlledConfiguration;

    /** @param callable $transport @param array<string,mixed> $configuration */
    public function __construct(
        Database $db,
        string $provider,
        callable $transport,
        array $configuration = []
    ) {
        $this->controlledProvider = $provider;
        $this->controlledTransport = $transport;
        $this->controlledConfiguration = $configuration;
        parent::__construct($db);
    }

    protected function createProviderTransport(string $provider): ?callable
    {
        return $provider === $this->controlledProvider
            ? $this->controlledTransport
            : null;
    }

    protected function createProviderConfiguration(string $provider): ?array
    {
        return $provider === $this->controlledProvider
            ? $this->controlledConfiguration
            : null;
    }
}
