<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SerializationException extends SystemException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-SYS-003',
            message: 'Error de serialización.',
            context: $context,
        );
    }
}
