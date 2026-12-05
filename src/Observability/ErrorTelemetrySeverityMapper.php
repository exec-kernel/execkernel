<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class ErrorTelemetrySeverityMapper
{
    private const SEVERITY_BY_CODE = [
        'EK-RULE-003' => 'BLOCKER',
        'EK-SESSION-002' => 'FATAL',
        'EK-TIME-001'=>'RULE_FAILURE',
        'EK-SEC-NAV-002'=>'RULE_FAILURE',
        'EK-TIME-002'=>'BLOCKER',
        'EK-SEC-NAV-001'=>'BLOCKER',
    ];

    private const EXPLICIT_SEVERITY_PREFIXES = [
        'EK-FATAL' => 'FATAL',
        'EK-BLOCKER' => 'BLOCKER',
        'EK-RULE' => 'RULE_FAILURE',
        'EK-WARN' => 'WARNING',
        'EK-INFO' => 'INFO',
    ];

    private const FATAL_PREFIXES = [
        'EK-FATAL',
        'EK-GRAPH',
        'EK-VALID',
        'EK-VALIDATION',
        'EK-LOADER',
        'EK-IMPORT',
        'EK-OUTPUT',
        'EK-SYS',
        'EK-INT',
    ];

    private const BLOCKER_PREFIXES = [
        'EK-BLOCKER',
        'EK-CYCLE',
        'EK-SELECT',
        'EK-SESSION',
        'EK-STATE',
        'EK-API',
        'EK-TIME',
    ];

    private const RULE_FAILURE_PREFIXES = [
        'EK-RULE',
        'EK-DSL',
    ];

    private const WARNING_PREFIXES = [
        'EK-WARN',
        'EK-META',
    ];

    private const INFO_PREFIXES = [
        'EK-INFO',
    ];

    public static function normalize(mixed $severity):?string
    {
        if (!is_string($severity)) { return null; }
        return match (str_replace('-','_',strtoupper(trim($severity)))) {
            'FATAL','BLOCKER','RULE_FAILURE','WARNING','INFO'=>str_replace('-','_',strtoupper(trim($severity))),
            'CRITICAL'=>'FATAL','ERROR'=>'BLOCKER','WARN'=>'WARNING','TRACE','DEBUG'=>'INFO',
            default=>null,
        };
    }

    public static function resolve(string $ekCode): string
    {
        $normalizedCode = strtoupper($ekCode);
        if (isset(self::SEVERITY_BY_CODE[$normalizedCode])) {
            return self::SEVERITY_BY_CODE[$normalizedCode];
        }

        $prefix = self::extractPrefix($normalizedCode);

        if (isset(self::EXPLICIT_SEVERITY_PREFIXES[$prefix])) {
            return self::EXPLICIT_SEVERITY_PREFIXES[$prefix];
        }

        if (in_array($prefix, self::FATAL_PREFIXES, true)) {
            return 'FATAL';
        }

        if (in_array($prefix, self::BLOCKER_PREFIXES, true)) {
            return 'BLOCKER';
        }

        if (in_array($prefix, self::RULE_FAILURE_PREFIXES, true)) {
            return 'RULE_FAILURE';
        }

        if (in_array($prefix, self::WARNING_PREFIXES, true)) {
            return 'WARNING';
        }

        if (in_array($prefix, self::INFO_PREFIXES, true)) {
            return 'INFO';
        }

        return 'BLOCKER';
    }

    private static function extractPrefix(string $ekCode): string
    {
        $parts = explode('-', strtoupper($ekCode));
        if (count($parts) >= 2) {
            return $parts[0] . '-' . $parts[1];
        }

        return strtoupper($ekCode);
    }
}
