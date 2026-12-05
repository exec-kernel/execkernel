<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning;

final class CompatibilityMatrix
{
    /**
     * @var array<int, array<int, CompatibilityLevel>>
     */
    private array $modelMatrix;

    /**
     * @var array<int, array<int, array{max_minor: int, level: CompatibilityLevel}>>
     */
    private array $modelMinorConstraints;

    public function __construct(CompatibilityMatrixLoaderInterface $loader)
    {
        $this->modelMatrix = $loader->loadEngineModelMatrix();
        $this->modelMinorConstraints = ModelMatrixDefinition::indexConstraints($this->modelMatrix,$loader->loadEngineModelMinorConstraints(),'engine_major');
    }

    public function modelCompatibility(int $engineMajor, int $modelMajor, int $modelMinor): CompatibilityLevel
    {
        if ($engineMajor<0||$modelMajor<0||$modelMinor<0) return CompatibilityLevel::INCOMPATIBLE;
        $level = $this->modelMatrix[$engineMajor][$modelMajor] ?? CompatibilityLevel::INCOMPATIBLE;
        $constraint = $this->modelMinorConstraints[$engineMajor][$modelMajor] ?? null;

        if ($constraint !== null && $modelMinor > $constraint['max_minor']) {
            return $constraint['level'];
        }

        return $level;
    }

}
