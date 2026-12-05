<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

interface PayloadSanitizerInterface
{
    public function title(string $title): string;

    public function subtitle(?string $subtitle): ?string;

    public function description(?string $description): ?string;

    /**
     * @param array<int, array<string, mixed>> $labels
     * @return array<int, array<string, mixed>>
     */
    public function labels(array $labels): array;
}
