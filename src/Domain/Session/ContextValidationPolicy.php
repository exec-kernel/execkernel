<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Session;

use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Exception\InvalidContextKeyException;

final class ContextValidationPolicy
{
    /** @var string[] */
    public readonly array $keyWhitelist;

    /**
     * @var array<int, string>
     */
    private const DEFAULT_RESERVED_KEYS = [
        '_execkernel',
        '_history',
        '_integrity',
        '_session_age',
    ];

    /**
     * @param array<int, string> $keyWhitelist
     */
    public function __construct(
        public readonly int $maxDepth = PerformanceBudget::CONTEXT_MAX_DEPTH,
        public readonly bool $allowArrays = false,
        array $keyWhitelist = [],
        public readonly ?string $keyRegex = null,
    ) {
        if ($maxDepth < 0) {
            throw new \InvalidArgumentException('Context maxDepth must be non-negative.');
        }
        if ($keyRegex !== null && @preg_match($keyRegex, '') === false) {
            throw new \InvalidArgumentException('Context keyRegex is invalid.');
        }
        $validated = [];
        foreach ($keyWhitelist as $key => $value) {
            if (!is_string($value) || preg_match('//u', $value) !== 1) {
                throw new InvalidContextKeyException([$value]);
            }
            $validated[$key] = $value;
        }
        $this->keyWhitelist = $validated;
    }

    public static function default(): self
    {
        return new self();
    }

    public function isKeyAllowed(string $key): bool
    {
        if (preg_match('//u', $key) !== 1 || in_array($key, self::DEFAULT_RESERVED_KEYS, true)) {
            return false;
        }

        if ($this->keyWhitelist !== [] && !in_array($key, $this->keyWhitelist, true)) {
            return false;
        }

        if ($this->keyRegex !== null && @preg_match($this->keyRegex, $key) !== 1) {
            return false;
        }

        return true;
    }
}
