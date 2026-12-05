<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class TraceLevel
{
    public const BASIC = 'BASIC';
    public const DETAILED = 'DETAILED';
    public const DEBUG = 'DEBUG';

    /**
     * @return string[]
     */
    public static function eventsFor(string $level): array
    {
        $normalized = self::normalize($level);

        $operationalEvents = [
            'engine.start',
            'engine.choose',
            'navigator.transition',
            'condition.evaluate',
            'cyclebreaker.block',
            'payload.build',
            'engine.error',
        ];

        $basicEvents = [
            'NodeEnter',
            'EdgeSelected',
            'TerminalReached',
        ];
        $basicEvents = array_merge($basicEvents, $operationalEvents);
        $detailedEvents = array_merge($basicEvents, [
            'EdgeEvaluation',
            'ConditionCheck',
            'ConditionResult',
            'StateTransition',
        ]);

        return match ($normalized) {
            self::BASIC => $basicEvents,
            self::DETAILED => $detailedEvents,
            self::DEBUG => $detailedEvents,
            default => $basicEvents,
        };
    }

    public static function allows(string $level, string $event): bool
    {
        return in_array($event, self::eventsFor($level), true);
    }

    public static function isDebug(string $level): bool
    {
        return self::normalize($level) === self::DEBUG;
    }

    private static function normalize(string $level): string
    {
        $normalized = strtoupper($level);

        return match ($normalized) {
            self::BASIC, self::DETAILED, self::DEBUG => $normalized,
            default => self::BASIC,
        };
    }
}
