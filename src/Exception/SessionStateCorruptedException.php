<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SessionStateCorruptedException extends InvalidSessionStateException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct($context);
    }
}
