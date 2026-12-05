<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class LoaderInvalidArrayException extends LoaderException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-LOADER-001',
            message: 'ArrayGraphLoader inválido.',
            context: $context,
        );
    }
}
