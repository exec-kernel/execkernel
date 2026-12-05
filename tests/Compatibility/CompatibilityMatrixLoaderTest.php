<?php

declare(strict_types=1);

use ExecKernel\Domain\Versioning\CompatibilityLevel;
use ExecKernel\Domain\Versioning\CompatibilityMatrix;
use ExecKernel\Domain\Versioning\EditorModelCompatibilityMatrix;
use ExecKernel\Domain\Versioning\SdkApiCompatibilityMatrix;
use ExecKernel\Infrastructure\Versioning\CompatibilityMatrixLoader;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class CompatibilityMatrixLoaderTest extends TestCase
{
    public function testValidMatrixProvidesCompatibilityLevels(): void
    {
        $loader = new CompatibilityMatrixLoader();
        $matrix = new CompatibilityMatrix($loader);

        self::assertSame(CompatibilityLevel::COMPATIBLE, $matrix->modelCompatibility(1, 1, 0));
        self::assertSame(CompatibilityLevel::WARNING, $matrix->modelCompatibility(1, 2, 1));
        self::assertSame(CompatibilityLevel::INCOMPATIBLE, $matrix->modelCompatibility(1, 3, 0));
        self::assertSame(CompatibilityLevel::INCOMPATIBLE, $matrix->modelCompatibility(1, 2, 4));
    }

    public function testSdkApiMatrixProvidesSupportedVersions(): void
    {
        $loader = new CompatibilityMatrixLoader();
        $matrix = new SdkApiCompatibilityMatrix($loader);

        self::assertSame(['v1'], $matrix->supportedApiVersionsForSdkMajor(1));
        self::assertSame(['v1', 'v2'], $matrix->supportedApiVersionsForSdkMajor(2));
    }

    public function testEditorModelMatrixProvidesCompatibilityLevels(): void
    {
        $loader = new CompatibilityMatrixLoader();
        $matrix = new EditorModelCompatibilityMatrix($loader);

        self::assertSame(CompatibilityLevel::COMPATIBLE, $matrix->modelCompatibility(1, 1, 0));
        self::assertSame(CompatibilityLevel::INCOMPATIBLE, $matrix->modelCompatibility(1, 2, 1));
        self::assertSame(CompatibilityLevel::COMPATIBLE, $matrix->modelCompatibility(2, 3, 2));
        self::assertSame(CompatibilityLevel::WARNING, $matrix->modelCompatibility(3, 1, 0));
    }

    public function testInvalidMatrixThrows(): void
    {
        $path = __DIR__ . '/fixtures/invalid_version_matrix.json';

        $this->expectException(InvalidArgumentException::class);

        new CompatibilityMatrixLoader($path);
    }
}
