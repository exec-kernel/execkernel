<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

abstract class ExecKernelException extends \Exception
{
    public readonly string $severity;

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly string $ekCode,
        string $message,
        public readonly array $context = [],
        ?string $severity = null,
        public readonly ?string $hint = null,
        int $httpStatus = 400,
    ) {
        $this->severity = $severity ?? self::resolveSeverity($ekCode);
        parent::__construct($message, $httpStatus);
    }

    public function httpStatus(): int
    {
        return $this->getCode();
    }

    private static function resolveSeverity(string $ekCode): string
    {
        $normalized = strtoupper($ekCode);
        $catalog = ErrorCatalog::get();

        if (isset($catalog[$normalized]['severity'])) {
            return $catalog[$normalized]['severity'];
        }

        if ($normalized === 'EK-RULE-003') {
            return 'BLOCKER';
        }

        if ($normalized === 'EK-SESSION-002') {
            return 'FATAL';
        }

        $prefix = self::extractPrefix($normalized);

        if (in_array($prefix, ['EK-GRAPH', 'EK-VALID', 'EK-VALIDATION', 'EK-LOADER', 'EK-IMPORT', 'EK-OUTPUT', 'EK-SYS', 'EK-INT'], true)) {
            return 'FATAL';
        }

        if (in_array($prefix, ['EK-CYCLE', 'EK-SELECT', 'EK-SESSION', 'EK-STATE', 'EK-API', 'EK-TIME'], true)) {
            return 'BLOCKER';
        }

        if (in_array($prefix, ['EK-RULE', 'EK-DSL'], true)) {
            return 'RULE_FAILURE';
        }

        if ($prefix === 'EK-META') {
            return 'WARNING';
        }

        if ($prefix === 'EK-INFO') {
            return 'INFO';
        }

        return 'BLOCKER';
    }

    private static function extractPrefix(string $ekCode): string
    {
        $parts = explode('-', $ekCode);
        if (count($parts) >= 2) {
            return $parts[0] . '-' . $parts[1];
        }

        return $ekCode;
    }
}
