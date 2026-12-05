<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class NoopPayloadSanitizer implements PayloadSanitizerInterface
{
    public function title(string $title): string
    {
        return $title;
    }

    public function subtitle(?string $subtitle): ?string
    {
        return $subtitle;
    }

    public function description(?string $description): ?string
    {
        return $description;
    }

    public function labels(array $labels): array
    {
        return $labels;
    }
}
