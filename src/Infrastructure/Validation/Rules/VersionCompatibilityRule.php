<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Domain\Versioning\CompatibilityLevel;
use ExecKernel\Domain\Versioning\CompatibilityMatrix;
use ExecKernel\Domain\Versioning\CompatibilityMatrixLoaderInterface;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Exception\VersionCompatibilityException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\GraphValidationWarning;
use ExecKernel\Infrastructure\Validation\GraphValidationWarningRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use ExecKernel\Infrastructure\Versioning\CompatibilityMatrixLoader;

final class VersionCompatibilityRule implements GraphValidationRuleInterface, GraphValidationWarningRuleInterface
{
    private CompatibilityMatrix $matrix;
    /**
     * @var GraphValidationWarning[]
     */
    private array $warnings = [];

    public function __construct(
        private readonly string $engineVersion,
        private readonly CompatibilityMode $mode,
        ?CompatibilityMatrixLoaderInterface $matrixLoader = null,
        ?CompatibilityMatrix $matrix = null,
    ) {
        $loader = $matrixLoader ?? new CompatibilityMatrixLoader();
        $this->matrix = $matrix ?? new CompatibilityMatrix($loader);
    }

    public function validate(RawGraphData $data): void
    {
        $this->warnings = [];
        $engineSemver = $this->parseSemver($this->engineVersion);
        if ($engineSemver === null) {
            throw new VersionCompatibilityException('Versión del motor inválida.', [
                'engine_version' => $this->engineVersion,
            ]);
        }

        $engineMajor = $engineSemver[0];

        $graphVersion = $data->graphVersion();
        if ($graphVersion === null && $this->mode->isStrict()) {
            throw new VersionCompatibilityException('Versión de grafo requerida en modo estricto.', [
                'graph_version' => $graphVersion,
                'engine_version' => $this->engineVersion,
                'compatibility_mode' => $this->mode->value,
            ]);
        }
        if ($graphVersion !== null) {
            $graphSemver = $this->parseSemver($graphVersion);
            if ($graphSemver === null) {
                if ($this->mode->isStrict()) {
                    throw new VersionCompatibilityException('Versión de grafo inválida.', [
                        'graph_version' => $graphVersion,
                    ]);
                }

                $this->warnings[] = new GraphValidationWarning(
                    'Versión de grafo con formato no semver. Compatibilidad no verificada.',
                    [
                        'graph_version' => $graphVersion,
                        'engine_version' => $this->engineVersion,
                        'compatibility_mode' => $this->mode->value,
                        'compatibility_level' => CompatibilityLevel::WARNING->value,
                    ],
                    self::class,
                );
            } elseif ($graphSemver[0] !== $engineMajor) {
                throw new VersionCompatibilityException('Versión de grafo incompatible con el motor.', [
                    'graph_version' => $graphVersion,
                    'engine_version' => $this->engineVersion,
                ]);
            }
        }

        $this->validateModelVersion(
            $data->schemaVersion(),
            'schema',
            'schema_version',
            $engineMajor,
        );

        $this->validateModelVersion(
            $data->dslVersion(),
            'DSL',
            'dsl_version',
            $engineMajor,
        );
    }

    /**
     * @return GraphValidationWarning[]
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * @return array{0: int, 1: int, 2: int}|null
     */
    private function parseSemver(string $version): ?array
    {
        return \ExecKernel\Domain\Versioning\VersionNumber::semver($version);
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function parseModelVersion(string $version): ?array
    {
        return \ExecKernel\Domain\Versioning\VersionNumber::model($version);
    }

    private function validateModelVersion(?string $version, string $label, string $contextKey, int $engineMajor): void
    {
        if ($version === null) {
            if ($this->mode->isStrict()) {
                throw new VersionCompatibilityException(sprintf('Versión %s requerida en modo estricto.', $label), [
                    $contextKey => $version,
                    'engine_version' => $this->engineVersion,
                    'compatibility_mode' => $this->mode->value,
                ]);
            }
            return;
        }

        $modelVersion = $this->parseModelVersion($version);
        if ($modelVersion === null) {
            throw new VersionCompatibilityException(sprintf('Versión %s inválida.', $label), [
                $contextKey => $version,
            ]);
        }

        [$modelMajor, $modelMinor] = $modelVersion;

        $compatibility = $this->matrix->modelCompatibility($engineMajor, $modelMajor, $modelMinor);

        if ($compatibility->isIncompatible()) {
            throw new VersionCompatibilityException(sprintf('Versión %s incompatible con el motor.', $label), [
                $contextKey => $version,
                'engine_version' => $this->engineVersion,
            ]);
        }

        if ($compatibility->isWarning() && $this->mode->isStrict()) {
            throw new InvalidGraphStructureException(sprintf('Versión %s incompatible con modo estricto.', $label), [
                $contextKey => $version,
                'engine_version' => $this->engineVersion,
                'compatibility_mode' => $this->mode->value,
            ]);
        }

        if ($compatibility->isWarning()) {
            $this->warnings[] = new GraphValidationWarning(
                sprintf('Versión %s compatible con advertencia.', $label),
                [
                    $contextKey => $version,
                    'engine_version' => $this->engineVersion,
                    'compatibility_mode' => $this->mode->value,
                    'compatibility_level' => CompatibilityLevel::WARNING->value,
                ],
                self::class,
            );
        }
    }
}
