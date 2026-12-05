<?php

declare(strict_types=1);

use ExecKernel\Observability\ErrorTelemetrySeverityMapper;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ErrorTelemetrySeverityMapperTest extends TestCase
{
    /**
     * @dataProvider severityPrefixesProvider
     */
    public function testSeverityPrefixMapping(string $ekCode, string $expected): void
    {
        self::assertSame($expected, ErrorTelemetrySeverityMapper::resolve($ekCode));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function severityPrefixesProvider(): array
    {
        return [
            'fatal' => ['EK-FATAL-001', 'FATAL'],
            'blocker' => ['EK-BLOCKER-010', 'BLOCKER'],
            'rule_failure' => ['EK-RULE-020', 'RULE_FAILURE'],
            'warning' => ['EK-WARN-030', 'WARNING'],
            'info' => ['EK-INFO-040', 'INFO'],
        ];
    }
}
