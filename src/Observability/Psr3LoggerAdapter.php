<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

use Psr\Log\LoggerInterface;

final class Psr3LoggerAdapter implements LoggerAdapterInterface
{
    /**
     * Create the adapter with a PSR-3 logger.
     *
     * @param LoggerInterface $logger PSR-3 logger implementation.
     */
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
        $this->logger->log($level, $message, $context);
    }
}
