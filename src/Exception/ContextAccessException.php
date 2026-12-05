<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ContextAccessException extends ContextKeyMissingException
{
    public function __construct(string $key)
    {
        parent::__construct($key);
    }
}
