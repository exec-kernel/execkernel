<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Exception\VersionCompatibilityException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;

final class RuleVersionCompatibilityRule implements GraphValidationRuleInterface
{
    /**
     * @var array<string, int[]>
     */
    private const SUPPORTED_RULE_MAJORS = [
        'visited_node' => [1],
        'selected_edge' => [1],
        'context_value' => [1],
        'custom_rule' => [1],
        'time_window' => [1],
        'time' => [1],
        'date_range' => [1],
        'time_range' => [1],
        'weekday' => [1],
        'session_age' => [1],
        'absolute' => [1],
        'date_equals' => [1],
        'date_before' => [1],
        'date_after' => [1],
        'cron' => [1],
    ];

    public function validate(RawGraphData $data): void
    {
        foreach ($data->conditions() as $condition) {
            $rule = $condition['rule'] ?? null;
            if (!is_string($rule) || $rule === '') {
                continue;
            }

            if ($rule === 'custom') {
                $rule = 'custom_rule';
            }

            $version = $condition['version'] ?? null;
            if ($version === null) {
                continue;
            }

            if (!is_string($version)) {
                throw new VersionCompatibilityException('Versión de regla inválida.', [
                    'rule' => $rule,
                    'version' => $version,
                ]);
            }

            $major = $this->parseSemverMajor($version);
            if ($major === null) {
                throw new VersionCompatibilityException('Versión de regla inválida.', [
                    'rule' => $rule,
                    'version' => $version,
                ]);
            }

            $supportedMajors = self::SUPPORTED_RULE_MAJORS[$rule] ?? null;
            if ($supportedMajors === null || !in_array($major, $supportedMajors, true)) {
                throw new VersionCompatibilityException('Versión de regla incompatible.', [
                    'rule' => $rule,
                    'version' => $version,
                    'supported_majors' => $supportedMajors,
                ]);
            }
        }
    }

    private function parseSemverMajor(string $version): ?int
    {
        return \ExecKernel\Domain\Versioning\VersionNumber::major($version);
    }
}
