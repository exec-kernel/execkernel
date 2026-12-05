<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation;

final class GraphValidationWarning
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly string $message,
        public readonly array $context = [],
        public readonly ?string $rule = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'message' => $this->message,
        ];

        if ($this->rule !== null) {
            $payload['rule'] = $this->rule;
        }

        if ($this->context !== []) {
            $payload['context'] = $this->context;
        }

        return $payload;
    }
}
