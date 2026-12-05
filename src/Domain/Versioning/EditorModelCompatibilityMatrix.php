<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning;

final class EditorModelCompatibilityMatrix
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
        $this->modelMatrix = $loader->loadEditorModelMatrix();
        $this->modelMinorConstraints = ModelMatrixDefinition::indexConstraints($this->modelMatrix,$loader->loadEditorModelMinorConstraints(),'editor_major');
    }

    public function modelCompatibility(int $editorMajor, int $modelMajor, int $modelMinor): CompatibilityLevel
    {
        if ($editorMajor<0||$modelMajor<0||$modelMinor<0) return CompatibilityLevel::INCOMPATIBLE;
        $level = $this->modelMatrix[$editorMajor][$modelMajor] ?? CompatibilityLevel::INCOMPATIBLE;
        $constraint = $this->modelMinorConstraints[$editorMajor][$modelMajor] ?? null;

        if ($constraint !== null && $modelMinor > $constraint['max_minor']) {
            return $constraint['level'];
        }

        return $level;
    }

}
