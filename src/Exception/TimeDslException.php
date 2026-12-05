<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

class TimeDslException extends ExecKernelException
{
    public const DEFAULT_EK_CODE = 'EK-DSL-001';

    private const REASON_CODE_MAP = [
        'invalid_block_header' => 'EK-DSL-002',
        'missing_closing_brace' => 'EK-DSL-003',
        'missing_block_closure' => 'EK-DSL-003',
        'unterminated_time_block' => 'EK-DSL-003',
        'invalid_date_range' => 'EK-DSL-006',
        'invalid_time_range' => 'EK-DSL-007',
        'invalid_weekday' => 'EK-DSL-008',
        'invalid_session_age_range' => 'EK-DSL-009',
        'invalid_expression' => 'EK-DSL-010',
        'invalid_date' => 'EK-DSL-011',
        'invalid_time' => 'EK-DSL-012',
        'unknown_edge' => 'EK-DSL-013',
        'duplicate_clause' => 'EK-DSL-014',
        'missing_reference_date' => 'EK-DSL-015',
        'unresolved_today_marker' => 'EK-DSL-015',
        'trailing_block_input' => 'EK-DSL-016',
        'empty_time_block' => 'EK-DSL-017',
        'invalid_cron_expression' => 'EK-DSL-018',
        'invalid_integer' => 'EK-DSL-019',
    ];

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        array $context = [],
        string $ekCode = self::DEFAULT_EK_CODE,
        string $message = 'Sintaxis Time DSL inválida.',
    )
    {
        parent::__construct(
            ekCode: $ekCode,
            message: $message,
            context: $context,
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function fromReason(string $reason, array $context = []): self
    {
        $context['reason'] = $reason;
        $ekCode = self::REASON_CODE_MAP[$reason] ?? self::DEFAULT_EK_CODE;

        return new self($context, $ekCode);
    }
}
