<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\Navigator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ConstructorSignatureTest extends TestCase
{
    public function testNavigatorConstructorMatchesAdapterOrderAndOptionality(): void
    {
        $expected = [
            'conditionEvaluator',
            'cycleBreaker',
            'dispatcher',
            'stopwatch',
            'logger',
            'traceEmitter',
            'errorTelemetryEmitter',
            'auditLogger',
            'metricsCollector',
            'securityPolicy',
            'performanceBudget',
        ];

        $parameters = (new ReflectionClass(Navigator::class))
            ->getConstructor()
            ->getParameters();
        $names = array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $parameters);

        self::assertSame($expected, $names);

        foreach ($parameters as $index => $parameter) {
            $isOptional = $parameter->isOptional();
            if ($index < 3) {
                self::assertFalse($isOptional, sprintf('Parameter %s should be required.', $parameter->getName()));
                continue;
            }

            self::assertTrue($isOptional, sprintf('Parameter %s should be optional.', $parameter->getName()));
        }
    }

    public function testExecKernelConstructorMatchesAdapterOrderAndOptionality(): void
    {
        $expectedPrefix = [
            'navigator',
            'payloadBuilder',
            'dispatcher',
            'debugPayloadBuilder',
            'pluginRegistry',
            'logger',
            'traceEmitter',
            'errorTelemetryEmitter',
            'auditLogger',
            'metricsCollector',
            'sessionLock',
            'stateVersioning',
            'historyOverflowPolicy',
            'securityPolicy',
            'sessionIntegrity',
            'versionUpgradePolicy',
        ];

        $parameters = (new ReflectionClass(ExecKernel::class))
            ->getConstructor()
            ->getParameters();
        $names = array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $parameters);

        self::assertSame($expectedPrefix, array_slice($names, 0, count($expectedPrefix)));

        foreach (array_slice($parameters, 0, count($expectedPrefix)) as $index => $parameter) {
            $isOptional = $parameter->isOptional();
            if ($index < 3) {
                self::assertFalse($isOptional, sprintf('Parameter %s should be required.', $parameter->getName()));
                continue;
            }

            self::assertTrue($isOptional, sprintf('Parameter %s should be optional.', $parameter->getName()));
        }
    }
}
