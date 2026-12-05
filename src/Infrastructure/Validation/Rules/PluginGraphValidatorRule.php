<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Domain\Engine\GraphValidatorInterface;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;

final class PluginGraphValidatorRule implements GraphValidationRuleInterface
{
    public function __construct(private readonly GraphValidatorInterface $validator)
    {
    }

    public function validate(RawGraphData $data): void
    {
        $this->validator->validate($data->toArray());
    }
}
