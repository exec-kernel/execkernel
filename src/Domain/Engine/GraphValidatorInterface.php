<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

interface GraphValidatorInterface
{
    /**
     * @param array<string, mixed> $graphDefinition
     */
    public function validate(array $graphDefinition): void;
}
