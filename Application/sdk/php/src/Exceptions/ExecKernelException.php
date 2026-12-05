<?php

declare(strict_types=1);

namespace ExecKernel\Exceptions;

use RuntimeException;

class ExecKernelException extends RuntimeException
{
    public function __construct(
        protected readonly string $ekCode,
        string $message,
        /** @var array<string, mixed> */
        protected readonly array $details = [],
        protected readonly string $severity = 'error',
        protected readonly ?string $hint = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * @return array<string, mixed>
     */
    public function details(): array
    {
        return $this->details;
    }

    public function severity(): string
    {
        return $this->severity;
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->details;
    }

    public function hint(): ?string
    {
        return $this->hint;
    }

    public function code(): string
    {
        return $this->ekCode;
    }

    public function isCode(string $prefix): bool
    {
        return str_starts_with($this->ekCode, $prefix);
    }

    /**
     * @return array{code:string,message:string,severity:string,details:array,context:array,hint:?string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->ekCode,
            'message' => $this->getMessage(),
            'severity' => $this->severity,
            'details' => $this->details,
            'context' => $this->details,
            'hint' => $this->hint,
        ];
    }
}
