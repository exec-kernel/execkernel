<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Importer;

use Cron\CronExpression;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Exception\TimeDslException;

/** Compiles a temporal block into ordered, conjunctive canonical rule data. */
final class TimeDslParser
{
    public function __construct(private readonly ?string $referenceDate = null)
    {
        if ($referenceDate !== null && !DateTimeEvaluator::isValidCalendarDate($referenceDate)) {
            throw TimeDslException::fromReason('invalid_date', ['value' => $referenceDate]);
        }
    }

    /**
     * Compile a body or exactly one edge-prefixed block.
     * @param string[] $lines
     * @return list<array<string, mixed>>
     */
    public function compile(array $lines): array
    {
        $source = trim(implode("\n", $lines));
        if ($this->isBlockStart($source)) {
            if (preg_match('/^edge\s+(-?(?:0|[1-9][0-9]*))\s+time\s*\{/i', $source, $header) !== 1) {
                throw TimeDslException::fromReason('invalid_block_header');
            }
            $edgeId = $this->integer($header[1]);
            $body = substr($source, strlen($header[0]));
            return [[
                'edge_id' => $edgeId,
                'rules' => $this->compileBody($this->closedBody($body), $this->referenceDate),
            ]];
        }

        return $this->compileBody($source, $this->referenceDate);
    }

    public function isBlockStart(string $line): bool
    {
        // Recognize malformed edge IDs as an attempted block too, rather
        // than letting a caller silently ignore an invalid temporal annotation.
        return preg_match('/^edge\s+\S+\s+time\b/i', trim($line)) === 1;
    }

    /** @return list<array<string,mixed>>|null */
    public function compileInline(string $expression, ?string $referenceDate = null): ?array
    {
        $source = trim($expression);
        if (preg_match('/^time\b/i', $source) !== 1) {
            return null;
        }
        if (preg_match('/^time\s*\{/i', $source, $header) !== 1) {
            throw TimeDslException::fromReason('invalid_block_header');
        }
        return $this->compileBody(
            $this->closedBody(substr($source, strlen($header[0]))),
            $referenceDate ?? $this->referenceDate,
        );
    }

    private function closedBody(string $body): string
    {
        // A temporal body contains no unquoted braces in its grammar.
        // Strip comments and respect quoted cron expressions before finding
        // the closing brace, so trailing input cannot be silently discarded.
        $statements = $this->statements($body, true);
        return implode("\n", $statements);
    }

    /**
     * Split on newlines/semicolons outside quotes; comments are lexical
     * whitespace. If required, consume exactly one closing block delimiter.
     * @return list<string>
     */
    private function statements(string $source, bool $requireClose = false): array
    {
        $rows = [];
        $line = '';
        $quoted = false;
        $closed = false;
        $length = strlen($source);
        $flush = static function () use (&$rows, &$line): void {
            if (trim($line) !== '') {
                $rows[] = trim($line);
            }
            $line = '';
        };
        for ($i = 0; $i < $length; ++$i) {
            $char = $source[$i];
            if (!$quoted && substr($source, $i, 2) === '//') {
                $end = strpos($source, "\n", $i + 2);
                $i = $end === false ? $length : $end - 1;
                continue;
            }
            if (!$quoted && substr($source, $i, 2) === '/*') {
                $end = strpos($source, '*/', $i + 2);
                if ($end === false) {
                    throw TimeDslException::fromReason('invalid_expression', ['reason_detail' => 'unterminated_comment']);
                }
                $i = $end + 1;
                $line .= ' ';
                continue;
            }
            if ($closed) {
                if (!ctype_space($char)) {
                    throw TimeDslException::fromReason('trailing_block_input');
                }
                continue;
            }
            if ($char === '"') {
                $quoted = !$quoted;
                $line .= $char;
                continue;
            }
            if ($quoted) {
                $line .= $char;
                continue;
            }
            if ($char === '}') {
                if (!$requireClose) {
                    throw TimeDslException::fromReason('trailing_block_input');
                }
                $flush();
                $closed = true;
                continue;
            }
            if ($char === '{') {
                throw TimeDslException::fromReason('invalid_expression', ['reason_detail' => 'nested_block']);
            }
            if ($char === ';' || $char === "\n" || $char === "\r") {
                $flush();
                continue;
            }
            $line .= $char;
        }

        if ($quoted) {
            throw TimeDslException::fromReason('invalid_expression', ['reason_detail' => 'unterminated_quote']);
        }
        if ($requireClose && !$closed) {
            throw TimeDslException::fromReason('missing_closing_brace');
        }
        $flush();
        return $rows;
    }

    /** @return list<array<string,mixed>> */
    private function compileBody(string $source, ?string $referenceDate): array
    {
        $rules = [];
        $window = [];
        $seen = [];
        $flushWindow = static function () use (&$rules, &$window): void {
            if ($window !== []) {
                $rules[] = ['type' => 'time_window'] + $window;
                $window = [];
            }
        };

        foreach ($this->statements($source) as $expression) {
            if (preg_match('/^between\s+(\d{4}-\d{2}-\d{2})\s+and\s+(\d{4}-\d{2}-\d{2})$/iD', $expression, $m) === 1) {
                $this->unique($seen, 'calendar');
                $this->assertDate($m[1]);
                $this->assertDate($m[2]);
                if ($m[1] > $m[2]) {
                    throw TimeDslException::fromReason('invalid_date_range', ['start' => $m[1], 'end' => $m[2]]);
                }
                $window += ['start_date' => $m[1], 'end_date' => $m[2]];
            } elseif (preg_match('/^hours\s+(\d{2}:\d{2})-(\d{2}:\d{2})$/iD', $expression, $m) === 1) {
                $this->unique($seen, 'hours');
                $this->assertTime($m[1]);
                $this->assertTime($m[2]);
                // Start > end denotes an overnight recurring window.
                $window += ['start_time' => $m[1], 'end_time' => $m[2]];
            } elseif (preg_match('/^weekdays\s+(.+)$/iD', $expression, $m) === 1) {
                $this->unique($seen, 'weekdays');
                $names = [
                    'mon'=>'monday','tue'=>'tuesday','wed'=>'wednesday','thu'=>'thursday',
                    'fri'=>'friday','sat'=>'saturday','sun'=>'sunday',
                ];
                $days = [];
                foreach (explode(',', $m[1]) as $day) {
                    $day = strtolower(trim($day));
                    if (!isset($names[$day]) || in_array($names[$day], $days, true)) {
                        throw TimeDslException::fromReason('invalid_weekday', ['weekday' => $day]);
                    }
                    $days[] = $names[$day];
                }
                $window['weekdays'] = $days;
            } elseif (preg_match('/^session\.age\s+(\d+)-(\d+)$/iD', $expression, $m) === 1) {
                $this->unique($seen, 'session.age');
                $min = $this->integer($m[1]);
                $max = $this->integer($m[2]);
                if ($min > $max) {
                    throw TimeDslException::fromReason('invalid_session_age_range', ['min' => $min, 'max' => $max]);
                }
                $window += ['min_session_age' => $min, 'max_session_age' => $max];
            } elseif (preg_match('/^(after|before)\s+(.+)$/iD', $expression, $m) === 1) {
                $direction = strtolower($m[1]);
                $this->unique($seen, $direction);
                $this->assertDateTarget($m[2]);
                $flushWindow();
                $rules[] = ['type' => 'absolute', $direction => $m[2]];
            } elseif (strtolower($expression) === 'only.today') {
                $this->unique($seen, 'calendar');
                if ($referenceDate === null) {
                    throw TimeDslException::fromReason('missing_reference_date');
                }
                $this->assertDate($referenceDate);
                $window += ['start_date' => $referenceDate, 'end_date' => $referenceDate];
            } elseif (preg_match('/^cron\s+"([^"]+)"$/iD', $expression, $m) === 1) {
                $this->unique($seen, 'cron');
                if (!CronExpression::isValidExpression($m[1])) {
                    throw TimeDslException::fromReason('invalid_cron_expression');
                }
                $flushWindow();
                $rules[] = ['type' => 'cron', 'expression' => $m[1]];
            } else {
                throw TimeDslException::fromReason('invalid_expression', ['expression' => $expression]);
            }
        }

        $flushWindow();
        if ($rules === []) {
            throw TimeDslException::fromReason('empty_time_block');
        }
        return $rules;
    }

    private function unique(array &$seen, string $clause): void
    {
        if (isset($seen[$clause])) {
            throw TimeDslException::fromReason('duplicate_clause', ['clause' => $clause]);
        }
        $seen[$clause] = true;
    }

    private function integer(string $value): int
    {
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false || (string) $parsed !== $value) {
            throw TimeDslException::fromReason('invalid_integer', ['value' => $value]);
        }
        return $parsed;
    }

    private function assertDate(string $value): void
    {
        if (!DateTimeEvaluator::isValidCalendarDate($value)) {
            throw TimeDslException::fromReason('invalid_date', ['value' => $value]);
        }
    }

    private function assertTime(string $value): void
    {
        if (!DateTimeEvaluator::isValidClockTime($value)) {
            throw TimeDslException::fromReason('invalid_time', ['value' => $value]);
        }
    }

    private function assertDateTarget(string $value): void
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:[T ](\d{2}:\d{2})(?::(\d{2}))?(Z|[+-]\d{2}:\d{2})?)?$/D', $value, $parts) !== 1) {
            throw TimeDslException::fromReason('invalid_date', ['value' => $value]);
        }
        $this->assertDate($parts[1]);
        if (isset($parts[2]) && $parts[2] !== '') {
            $this->assertTime($parts[2]);
        }
        if (isset($parts[3]) && $parts[3] !== '' && (int) $parts[3] > 59) {
            throw TimeDslException::fromReason('invalid_time', ['value' => $value]);
        }
        if (isset($parts[4]) && $parts[4] !== '' && $parts[4] !== 'Z') {
            $this->assertTime(substr($parts[4], 1));
        }
        // An offset-free local datetime's DST ambiguity depends on the
        // evaluation zone; the compiler does not invent a timezone.
    }
}
