<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning\Pipeline;

use ExecKernel\Domain\Versioning\CompatibilityMatrix;
use ExecKernel\Domain\Versioning\CompatibilityMatrixLoaderInterface;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Domain\Versioning\EditorModelCompatibilityMatrix;
use ExecKernel\Domain\Versioning\SdkApiCompatibilityMatrix;
use ExecKernel\Domain\Versioning\Pipeline\CompatibilityCheckStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\CompatibilityWarning;
use ExecKernel\Domain\Versioning\Pipeline\CompatibilityWarningProviderInterface;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;
use ExecKernel\Exception\VersionCompatibilityException;
use ExecKernel\Infrastructure\Versioning\CompatibilityMatrixLoader;

final class CompatibilityCheckStage implements CompatibilityCheckStageInterface, CompatibilityWarningProviderInterface
{
    private CompatibilityMatrix $matrix;
    private EditorModelCompatibilityMatrix $editorMatrix;
    private SdkApiCompatibilityMatrix $sdkApiMatrix;
    /**
     * @var CompatibilityWarning[]
     */
    private array $warnings = [];

    public function __construct(
        private readonly CompatibilityMode $mode,
        ?CompatibilityMatrixLoaderInterface $matrixLoader = null,
        ?CompatibilityMatrix $matrix = null,
        ?EditorModelCompatibilityMatrix $editorMatrix = null,
        ?SdkApiCompatibilityMatrix $sdkApiMatrix = null,
    ) {
        $loader = $matrixLoader ?? new CompatibilityMatrixLoader();
        $this->matrix = $matrix ?? new CompatibilityMatrix($loader);
        $this->editorMatrix = $editorMatrix ?? new EditorModelCompatibilityMatrix($loader);
        $this->sdkApiMatrix = $sdkApiMatrix ?? new SdkApiCompatibilityMatrix($loader);
    }

    public function checkCompatibility(UpgradeGraphExport $export): void
    {
        $this->warnings = [];
        $versions = $export->versions;

        $engineSemver = $this->parseSemver($versions->engineVersion);
        if ($engineSemver === null) {
            throw new VersionCompatibilityException('Versión del motor inválida.', [
                'engine_version' => $versions->engineVersion,
            ]);
        }

        $engineMajor = $engineSemver[0];

        if ($versions->graphVersion===null&&$this->mode->isStrict()) {
            throw new VersionCompatibilityException('Versión de grafo requerida en modo estricto.');
        }
        if ($versions->graphVersion !== null) {
            $graphSemver = $this->parseSemver($versions->graphVersion);
            if ($graphSemver === null) {
                throw new VersionCompatibilityException('Versión de grafo inválida.', [
                    'graph_version' => $versions->graphVersion,
                ]);
            }

            if ($graphSemver[0] !== $engineMajor) {
                throw new VersionCompatibilityException('Versión de grafo incompatible con el motor.', [
                    'graph_version' => $versions->graphVersion,
                    'engine_version' => $versions->engineVersion,
                ]);
            }
        }

        $this->validateModelVersion(
            $versions->schemaVersion,
            'schema',
            'schema_version',
            $engineMajor,
            $versions->engineVersion,
        );

        $this->validateEditorCompatibility(
            $versions->editorVersion,
            $versions->schemaVersion,
            'schema',
            'schema_version',
            $versions->engineVersion,
        );

        $this->validateModelVersion(
            $versions->dslVersion,
            'DSL',
            'dsl_version',
            $engineMajor,
            $versions->engineVersion,
        );

        $this->validateEditorCompatibility(
            $versions->editorVersion,
            $versions->dslVersion,
            'DSL',
            'dsl_version',
            $versions->engineVersion,
        );

        $this->validateSdkApiCompatibility(
            $versions->sdkVersion,
            $versions->apiVersion,
        );
    }

    /**
     * @return CompatibilityWarning[]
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

    private function validateModelVersion(
        ?string $version,
        string $label,
        string $contextKey,
        int $engineMajor,
        string $engineVersion,
    ): void {
        if ($version === null) {
            if ($this->mode->isStrict()) throw new VersionCompatibilityException(sprintf('Versión %s requerida en modo estricto.',$label));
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
                'engine_version' => $engineVersion,
            ]);
        }

        if ($compatibility->isWarning() && $this->mode->isStrict()) {
            throw new VersionCompatibilityException(sprintf('Versión %s incompatible con modo estricto.', $label), [
                $contextKey => $version,
                'engine_version' => $engineVersion,
                'compatibility_mode' => $this->mode->value,
            ]);
        }

        if ($compatibility->isWarning()) {
            $this->warnings[] = new CompatibilityWarning(
                sprintf('Versión %s compatible con advertencia.', $label),
                $compatibility,
                [
                    $contextKey => $version,
                    'engine_version' => $engineVersion,
                    'compatibility_mode' => $this->mode->value,
                    'compatibility_level' => $compatibility->value,
                ],
            );
        }
    }

    private function validateEditorCompatibility(
        ?string $editorVersion,
        ?string $modelVersion,
        string $label,
        string $contextKey,
        string $engineVersion,
    ): void {
        if ($editorVersion === null) {
            return;
        }

        $editorSemver = $this->parseSemver($editorVersion);
        if ($editorSemver === null) {
            throw new VersionCompatibilityException('Versión del editor inválida.', [
                'editor_version' => $editorVersion,
            ]);
        }

        if ($modelVersion === null) {
            return;
        }

        $modelSemver = $this->parseModelVersion($modelVersion);
        if ($modelSemver === null) {
            throw new VersionCompatibilityException(sprintf('Versión %s inválida.', $label), [
                $contextKey => $modelVersion,
            ]);
        }

        [$modelMajor, $modelMinor] = $modelSemver;
        $editorMajor = $editorSemver[0];

        $compatibility = $this->editorMatrix->modelCompatibility($editorMajor, $modelMajor, $modelMinor);

        if ($compatibility->isIncompatible()) {
            throw new VersionCompatibilityException(sprintf('Versión %s incompatible con el editor.', $label), [
                $contextKey => $modelVersion,
                'editor_version' => $editorVersion,
            ]);
        }

        if ($compatibility->isWarning() && $this->mode->isStrict()) {
            throw new VersionCompatibilityException(sprintf('Versión %s incompatible con modo estricto del editor.', $label), [
                $contextKey => $modelVersion,
                'editor_version' => $editorVersion,
                'compatibility_mode' => $this->mode->value,
            ]);
        }

        if ($compatibility->isWarning()) {
            $this->warnings[] = new CompatibilityWarning(
                sprintf('Versión %s compatible con advertencia.', $label),
                $compatibility,
                [
                    $contextKey => $modelVersion,
                    'engine_version' => $engineVersion,
                    'editor_version' => $editorVersion,
                    'compatibility_mode' => $this->mode->value,
                    'compatibility_level' => $compatibility->value,
                ],
            );
        }
    }

    private function validateSdkApiCompatibility(?string $sdkVersion, ?string $apiVersion): void
    {
        $normalizedApiVersion = $apiVersion===null?null:$this->sdkApiMatrix->normalizeApiVersion($apiVersion);
        if ($apiVersion!==null && $normalizedApiVersion===null) {
            throw new VersionCompatibilityException('Versión API inválida.', [
                'api_version' => $apiVersion,
            ]);
        }

        $sdkMajor = $sdkVersion===null?null:$this->sdkApiMatrix->parseSdkMajor($sdkVersion);
        if ($sdkVersion!==null && $sdkMajor===null) {
            throw new VersionCompatibilityException('Versión SDK inválida.', [
                'sdk_version' => $sdkVersion,
            ]);
        }

        // Each supplied declaration must be valid even when the other
        // side is absent. Only a complete pair can establish compatibility.
        if ($sdkMajor===null || $normalizedApiVersion===null) return;

        $supported = $this->sdkApiMatrix->supportedApiVersionsForSdkMajor($sdkMajor);
        if (!in_array($normalizedApiVersion, $supported, true)) {
            throw new VersionCompatibilityException('Versión SDK/API incompatible.', [
                'sdk_version' => $sdkVersion,
                'api_version' => $normalizedApiVersion,
                'supported_api_versions' => $supported,
            ]);
        }
    }
}
