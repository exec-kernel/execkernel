<?php

declare(strict_types=1);

namespace ExecKernel\Optimizer;

final class OptimizerReport
{
    public const SEVERITY_ERROR = 'ERROR';
    public const SEVERITY_WARNING = 'WARN';
    public const SEVERITY_INFO = 'INFO';
    public const SEVERITY_FATAL = 'FATAL';

    public const CODE_STR_NO_OUTGOING_EDGES = 'OPT-STR-001';
    public const CODE_STR_DANGLING_EDGE = 'OPT-STR-002';
    public const CODE_STR_ILLEGAL_CYCLE = 'OPT-STR-003';
    public const CODE_STR_INVALID_GRAPH = 'OPT-STR-004';
    public const CODE_STR_OPTIONAL_METADATA = 'OPT-STR-005';

    public const CODE_SEM_IMPOSSIBLE_CONDITION = 'OPT-SEM-001';
    public const CODE_SEM_INVALID_PARAMETERS = 'OPT-SEM-002';
    public const CODE_SEM_DUPLICATE_RULE = 'OPT-SEM-003';
    public const CODE_SEM_UNANALYZED_RULE = 'OPT-SEM-004';
    public const CODE_SEM_TIME_RULE_INVERTED = 'OPT-SEM-005';
    public const CODE_SEM_CONTRADICTORY_RULES = 'OPT-SEM-009';

    public const CODE_DYN_NODE_UNREACHED = 'OPT-DYN-001';
    public const CODE_DYN_INCOMPLETE = 'OPT-DYN-002';
    public const CODE_DYN_HIGH_ABANDONMENT = 'OPT-DYN-003';

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $structure = [];

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $semantic = [];

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $dynamic = [];

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $recommendations = [];

    private ?array $simulation = null;

    public function setSimulation(array $simulation): void
    {
        unset($simulation['findings']); // findings already appear in dynamic
        $this->simulation=$simulation;
    }

    /**
     * @param array<string, mixed> $finding
     */
    public function addStructureFinding(array $finding): void
    {
        $this->structure[] = self::normalizeFinding($finding);
    }

    /**
     * @param array<string, mixed> $finding
     */
    public function addSemanticFinding(array $finding): void
    {
        $this->semantic[] = self::normalizeFinding($finding);
    }

    /**
     * @param array<string, mixed> $finding
     */
    public function addDynamicFinding(array $finding): void
    {
        $this->dynamic[] = self::normalizeFinding($finding);
    }

    /**
     * @param array<string, mixed> $recommendation
     */
    public function addRecommendation(array $recommendation): void
    {
        $recommendation=self::normalizeFinding($recommendation);
        if (in_array($recommendation['severity'],[self::SEVERITY_ERROR,self::SEVERITY_FATAL],true)) {
            throw new \InvalidArgumentException('Blocking finding cannot be a recommendation.');
        }
        $this->recommendations[] = $recommendation;
    }

    private static function normalizeFinding(array $finding): array
    {
        if (!is_string($finding['code']??null) || trim($finding['code'])===''
            || !is_string($finding['message']??null) || trim($finding['message'])===''
            || !is_string($finding['severity']??null)
            || !in_array(strtoupper($finding['severity']),[self::SEVERITY_ERROR,self::SEVERITY_FATAL,self::SEVERITY_WARNING,self::SEVERITY_INFO],true)) {
            throw new \InvalidArgumentException('Invalid optimizer finding.');
        }
        $finding['severity']=strtoupper($finding['severity']);
        return $finding;
    }

    /**
     * @return array<string, int>
     */
    public function summary(): array
    {
        $counts = [
            'errors' => 0,
            'warnings' => 0,
            'infos' => 0,
        ];

        foreach ($this->allFindings() as $finding) {
            $severity = strtoupper((string) ($finding['severity'] ?? ''));
            if ($severity === self::SEVERITY_WARNING) {
                $counts['warnings']++;
                continue;
            }

            if ($severity === self::SEVERITY_INFO) {
                $counts['infos']++;
                continue;
            }

            if (in_array($severity, [self::SEVERITY_ERROR, self::SEVERITY_FATAL], true)) {
                $counts['errors']++;
            }
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'summary' => $this->summary(),
            'structure' => $this->structure,
            'semantic' => $this->semantic,
            'dynamic' => $this->dynamic,
            'recommendations' => $this->recommendations,
            'simulation' => $this->simulation,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function structure(): array
    {
        return $this->structure;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function semantic(): array
    {
        return $this->semantic;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function dynamic(): array
    {
        return $this->dynamic;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recommendations(): array
    {
        return $this->recommendations;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function allFindings(): array
    {
        return array_merge($this->structure, $this->semantic, $this->dynamic);
    }
}
