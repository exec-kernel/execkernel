<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\DateTimeEvaluator;
use PHPUnit\Framework\TestCase;

final class DateTimeEvaluatorTest extends TestCase
{
    public function testIsDateAndTimeAndWeekdayRange(): void
    {
        $evaluator = new DateTimeEvaluator('UTC');
        $now = new DateTimeImmutable('2025-02-10 09:00:00', new DateTimeZone('UTC'));

        self::assertTrue($evaluator->isDateInRange('2025-02-01', '2025-02-28', $now));
        self::assertTrue($evaluator->isTimeInRange('08:00', '10:00', $now));
        self::assertTrue($evaluator->isWeekdayAllowed(['monday', 'tuesday'], $now));
    }

    public function testValidateTimeWindowCombinesChecks(): void
    {
        $evaluator = new DateTimeEvaluator('UTC');
        $now = new DateTimeImmutable('2025-02-10 07:00:00', new DateTimeZone('UTC'));

        $rule = [
            'start_date' => '2025-02-01',
            'end_date' => '2025-02-28',
            'start_time' => '08:00',
            'end_time' => '12:00',
            'weekdays' => ['monday', 'tuesday'],
            'min_session_age' => 60,
            'max_session_age' => 120,
        ];

        $allowedNow = new DateTimeImmutable('2025-02-10 09:30:00', new DateTimeZone('UTC'));
        $sessionStart = $allowedNow->getTimestamp() - 90;

        self::assertFalse($evaluator->validateTimeWindow($rule, $sessionStart, $now));
        self::assertTrue($evaluator->validateTimeWindow($rule, $sessionStart, $allowedNow));
    }
}
