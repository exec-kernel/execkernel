<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation;

interface GraphValidationWarningRuleInterface
{
    /**
     * @return GraphValidationWarning[]
     */
    public function warnings(): array;
}
