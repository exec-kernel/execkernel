<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use DateTimeImmutable;
use DateTimeZone;
use ExecKernel\Domain\Session\SessionState;

final class DateTimeEvaluator
{
    private readonly DateTimeZone $timezone;

    public function __construct(string $timezone = 'UTC')
    {
        $this->timezone = new DateTimeZone($timezone);
    }

    /**
     * Deterministic absolute conversion. Local date-times must identify
     * exactly one instant; relative PHP date expressions are not accepted.
     */
    public function toDateTime(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value->setTimezone($this->timezone);
        }

        if (is_string($value) && preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value) === 1) {
            $value = filter_var($value, FILTER_VALIDATE_INT);
        }
        if (is_int($value)) {
            return (new DateTimeImmutable('@'.$value))->setTimezone($this->timezone);
        }
        if (!is_string($value)) {
            return null;
        }

        if (self::isValidCalendarDate($value)) {
            $value .= ' 00:00:00';
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ]((?:[01][0-9]|2[0-3]):[0-5][0-9])(?::([0-5][0-9]))?(Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])?$/D', $value, $parts) !== 1
            || !self::isValidCalendarDate($parts[1])) {
            return null;
        }

        $wall = $parts[1].' '.$parts[2].':'.(($parts[3] ?? '') !== '' ? $parts[3] : '00');
        $offset = $parts[4] ?? '';
        if ($offset !== '') {
            return (new DateTimeImmutable($wall.$offset))->setTimezone($this->timezone);
        }

        // Interpret the civil components in UTC only as an arithmetic reference.
        // Find all real instants that map back to that local wall time.
        $civil = new DateTimeImmutable($wall, new DateTimeZone('UTC'));
        $epoch = $civil->getTimestamp();
        $transitions = $this->timezone->getTransitions($epoch - 172800, $epoch + 172800);
        $offsets = [$this->timezone->getOffset($civil)];
        if (is_array($transitions)) {
            foreach ($transitions as $transition) {
                $offsets[] = $transition['offset'];
            }
        }

        $matches = [];
        foreach (array_unique($offsets) as $candidateOffset) {
            $instant = $this->toDateTime($epoch - $candidateOffset);
            if ($instant->format('Y-m-d H:i:s') === $wall) {
                $matches[$instant->getTimestamp()] = $instant;
            }
        }

        // DST gap or repeated local hour: require an explicit offset.
        return count($matches) === 1 ? reset($matches) : null;
    }

    public static function isValidCalendarDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) !== 1) {
            return false;
        }
        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    /**
     * Date family targets can be civil days or exact instants.
     * Compare the evaluation time to the target without consulting a clock.
     */
    public function compareDateTarget(DateTimeImmutable $now, string $target): ?int
    {
        if (self::isValidCalendarDate($target)) {
            $local = $now->setTimezone($this->timezone);
            // Expanded/negative years from signed Unix timestamps must not
            // be compared as fixed-width strings.
            return [(int)$local->format('Y'), (int)$local->format('m'), (int)$local->format('d')]
                <=> array_map('intval', explode('-', $target));
        }

        $instant = $this->toDateTime($target);
        return $instant === null ? null : ($now <=> $instant);
    }

    public function resolveSource(string $source, SessionState $state, DateTimeImmutable $now): ?DateTimeImmutable
    {
        if ($source === 'now') {
            return $now->setTimezone($this->timezone);
        }

        if ($source === 'session_start') {
            return $this->toDateTime($state->createdAt);
        }

        if ($source === 'last_transition') {
            return $this->toDateTime($state->lastTransitionAt);
        }

        if (preg_match('/^context\[(.+)]$/', $source, $matches) === 1) {
            $key = trim($matches[1]);
            if ($key === '') {
                return null;
            }

            $value = $state->context->get($key);

            return $this->toDateTime($value);
        }

        return null;
    }

    /**
     * @param mixed $target
     */
    public function evaluateTimeOperator(
        string $operator,
        DateTimeImmutable $source,
        mixed $target,
        DateTimeImmutable $now,
    ): ?bool {
        return match ($operator) {
            'before' => $this->compareBefore($source, $target),
            'after' => $this->compareAfter($source, $target),
            'between' => $this->compareBetween($source, $target),
            'older_than' => $this->compareOlderThan($source, $target, $now),
            'younger_than' => $this->compareYoungerThan($source, $target, $now),
            default => null,
        };
    }

    public function isDateInRange(?string $startDate, ?string $endDate, DateTimeImmutable $now): bool
    {
        if (($startDate !== null && !self::isValidCalendarDate($startDate))
            || ($endDate !== null && !self::isValidCalendarDate($endDate))) {
            return false;
        }
        return ($startDate === null || $this->compareDateTarget($now, $startDate) >= 0)
            && ($endDate === null || $this->compareDateTarget($now, $endDate) <= 0);
    }

    public function areDatesOrdered(?string $startDate, ?string $endDate): ?bool
    {
        if ($startDate === null || $endDate === null
            || !self::isValidCalendarDate($startDate) || !self::isValidCalendarDate($endDate)) {
            return null;
        }
        return $startDate <= $endDate;
    }

    public function isTimeInRange(?string $startTime, ?string $endTime, DateTimeImmutable $now): bool
    {
        $intervals = self::clockIntervals($startTime, $endTime);
        if ($intervals === null) {
            return false;
        }
        $minute = self::clockMinute($now->setTimezone($this->timezone)->format('H:i'));
        foreach ($intervals as [$start,$end]) {
            if ($minute >= $start && $minute <= $end) {
                return true;
            }
        }
        return false;
    }

    /**
     * Closed intervals of wall-clock minutes in a civil day. A reversed
     * pair crosses midnight; equal endpoints denote exactly one minute.
     * @return list<array{int,int}>|null
     */
    public static function clockIntervals(?string $startTime, ?string $endTime): ?array
    {
        $start = $startTime === null ? 0 : self::clockMinute($startTime);
        $end = $endTime === null ? 1439 : self::clockMinute($endTime);
        if ($start === null || $end === null) {
            return null;
        }
        return $start <= $end ? [[$start,$end]] : [[0,$end],[$start,1439]];
    }

    /** Order of clock labels, not validity of an overnight window. */
    public function areTimesOrdered(?string $startTime, ?string $endTime): ?bool
    {
        if ($startTime === null || $endTime === null) {
            return null;
        }
        $start = self::clockMinute($startTime);
        $end = self::clockMinute($endTime);
        return $start === null || $end === null ? null : $start <= $end;
    }

    private static function clockMinute(string $time): ?int
    {
        if (!self::isValidClockTime($time)) {
            return null;
        }
        [$hour,$minute] = array_map('intval',explode(':',$time));
        return $hour * 60 + $minute;
    }

    /**
     * @param string[]|null $weekdays
     */
    public function isWeekdayAllowed(?array $weekdays, DateTimeImmutable $now): bool
    {
        if ($weekdays === null || $weekdays === []) {
            return true;
        }

        $normalized = array_map(static fn (string $day): string => strtolower($day), $weekdays);
        $current = strtolower($now->setTimezone($this->timezone)->format('l'));

        return in_array($current, $normalized, true);
    }

    public function isSessionAgeAllowed(?int $createdAt, ?int $minAge, ?int $maxAge, DateTimeImmutable $now): bool
    {
        if ($minAge === null && $maxAge === null) {
            return true;
        }

        $timestamp = $now->getTimestamp();
        if ($createdAt === null || $timestamp < $createdAt
            || ($minAge !== null && $minAge < 0) || ($maxAge !== null && $maxAge < 0)
            || ($minAge !== null && $maxAge !== null && $minAge > $maxAge)) {
            return false;
        }

        if ($minAge !== null && self::compareElapsed($createdAt, $timestamp, $minAge) < 0) {
            return false;
        }

        if ($maxAge !== null && self::compareElapsed($createdAt, $timestamp, $maxAge) > 0) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $rule
     */
    public function validateTimeWindow(array $rule, ?int $createdAt, DateTimeImmutable $now): bool
    {
        $dateAllowed = $this->isDateInRange(
            $rule['start_date'] ?? null,
            $rule['end_date'] ?? null,
            $now,
        );

        if (!$dateAllowed) {
            return false;
        }

        $timeAllowed = $this->isTimeInRange(
            $rule['start_time'] ?? null,
            $rule['end_time'] ?? null,
            $now,
        );

        if (!$timeAllowed) {
            return false;
        }

        $weekdayAllowed = $this->isWeekdayAllowed($rule['weekdays'] ?? null, $now);
        if (!$weekdayAllowed) {
            return false;
        }

        return $this->isSessionAgeAllowed(
            $createdAt,
            $rule['min_session_age'] ?? null,
            $rule['max_session_age'] ?? null,
            $now,
        );
    }

    public static function isValidClockTime(string $time): bool
    {
        return preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time) === 1;
    }

    /**
     * @param mixed $target
     */
    private function compareBefore(DateTimeImmutable $source, mixed $target): ?bool
    {
        $targetDate = $this->toDateTime($target);
        if ($targetDate === null) {
            return null;
        }

        return $source < $targetDate;
    }

    /**
     * @param mixed $target
     */
    private function compareAfter(DateTimeImmutable $source, mixed $target): ?bool
    {
        $targetDate = $this->toDateTime($target);
        if ($targetDate === null) {
            return null;
        }

        return $source > $targetDate;
    }

    /**
     * @param mixed $target
     */
    private function compareBetween(DateTimeImmutable $source, mixed $target): ?bool
    {
        if (!is_array($target) || !array_is_list($target) || count($target) !== 2) {
            return null;
        }

        $values = array_values($target);
        $start = $this->toDateTime($values[0] ?? null);
        $end = $this->toDateTime($values[1] ?? null);

        if ($start === null || $end === null) {
            return null;
        }

        if ($start > $end) {
            return null;
        }

        return $source >= $start && $source <= $end;
    }

    /**
     * @param mixed $target
     */
    private function compareOlderThan(DateTimeImmutable $source, mixed $target, DateTimeImmutable $now): ?bool
    {
        $seconds = self::durationSeconds($target);
        if ($seconds === null) {
            return null;
        }

        return self::compareElapsed($source->getTimestamp(), $now->getTimestamp(), $seconds) > 0;
    }

    /**
     * @param mixed $target
     */
    private function compareYoungerThan(DateTimeImmutable $source, mixed $target, DateTimeImmutable $now): ?bool
    {
        $seconds = self::durationSeconds($target);
        if ($seconds === null) {
            return null;
        }

        return self::compareElapsed($source->getTimestamp(), $now->getTimestamp(), $seconds) < 0;
    }

    /**
     * @param mixed $target
     */
    public static function durationSeconds(mixed $target): ?int
    {
        if (is_string($target) && preg_match('/^(?:0|[1-9][0-9]*)$/D', $target) === 1) {
            $target = filter_var($target, FILTER_VALIDATE_INT);
        }

        return is_int($target) && $target >= 0 ? $target : null;
    }

    private static function compareElapsed(int $since, int $now, int $seconds): int
    {
        $elapsed = $now - $since;
        // PHP promotes an overflowing subtraction to float. Its rounded
        // value must not compare equal to an otherwise valid int boundary.
        if (!is_int($elapsed)) {
            return $now >= $since ? 1 : -1;
        }

        return $elapsed <=> $seconds;
    }
}
