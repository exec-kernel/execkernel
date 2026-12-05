<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

use ExecKernel\Domain\Versioning\CompatibilityLevel;

final class CompatibilityWarning
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly string $message,
        public readonly CompatibilityLevel $level,
        public readonly array $context = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'message' => $this->message,
            'compatibility_level' => $this->level->value,
        ];

        if ($this->context !== []) {
            $payload['context'] = $this->context;
        }

        return $payload;
    }
}
