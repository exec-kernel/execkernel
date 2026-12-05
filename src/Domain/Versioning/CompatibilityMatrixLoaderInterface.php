<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning;

interface CompatibilityMatrixLoaderInterface
{
    /**
     * @return array<int, array<int, CompatibilityLevel>>
     */
    public function loadEngineModelMatrix(): array;

    /**
     * @return array<int, array{engine_major: int, model_major: int, max_minor: int, level: CompatibilityLevel}>
     */
    public function loadEngineModelMinorConstraints(): array;

    /**
     * @return array<int, array<int, CompatibilityLevel>>
     */
    public function loadEditorModelMatrix(): array;

    /**
     * @return array<int, array{editor_major: int, model_major: int, max_minor: int, level: CompatibilityLevel}>
     */
    public function loadEditorModelMinorConstraints(): array;

    /**
     * @return array<int, string[]>
     */
    public function loadSdkApiMatrix(): array;
}
