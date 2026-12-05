<?php

declare(strict_types=1);

namespace ExecKernel\DTO;

final class ErrorDTO
{
    public readonly string $ekCode;
    public readonly string $code;
    public readonly string $message;
    public readonly string $severity;
    /**
     * @var array<string, mixed>
     */
    public readonly array $context;
    /**
     * @var array<string, mixed>
     */
    public readonly array $details;
    public readonly ?string $hint;

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $details
     */
    public function __construct(
        string $ekCode,
        string $message,
        string $severity = 'error',
        array $context = [],
        ?string $hint = null,
        array $details = [],
    ) {
        $this->ekCode = $ekCode;
        $this->code = $ekCode;
        $this->message = $message;
        $this->severity = $severity;
        $this->context = $context;
        $this->details = $details;
        $this->hint = $hint;
    }
}
