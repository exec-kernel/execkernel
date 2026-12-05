<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation;

interface GraphValidationRuleInterface
{
    public function validate(RawGraphData $data): void;
}
