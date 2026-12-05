<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation;

final class GraphValidationResult
{
    /**
     * @param GraphValidationWarning[] $warnings
     */
    public function __construct(private readonly array $warnings = [])
    {
    }

    /**
     * @return GraphValidationWarning[]
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function hasWarnings(): bool
    {
        return $this->warnings !== [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_map(
            static fn (GraphValidationWarning $warning): array => $warning->toArray(),
            $this->warnings,
        );
    }
}
