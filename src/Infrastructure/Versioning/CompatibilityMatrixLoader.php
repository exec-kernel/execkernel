<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning;

use ExecKernel\Domain\Versioning\CompatibilityLevel;
use ExecKernel\Domain\Versioning\CompatibilityMatrixLoaderInterface;
use InvalidArgumentException;
use JsonException;
use ExecKernel\Domain\Versioning\VersionNumber;
use ExecKernel\Domain\Versioning\ModelMatrixDefinition;
use ExecKernel\Infrastructure\Loader\GraphJsonRootGuard;
use ExecKernel\Exception\ImporterParseException;

final class CompatibilityMatrixLoader implements CompatibilityMatrixLoaderInterface
{
    /**
     * @var array<string, mixed>
     */
    private array $payload;

    /**
     * @var array<int, array<int, CompatibilityLevel>>
     */
    private array $engineModelMatrix;

    /**
     * @var array<int, array{engine_major: int, model_major: int, max_minor: int, level: CompatibilityLevel}>
     */
    private array $engineModelMinorConstraints;

    /**
     * @var array<int, array<int, CompatibilityLevel>>
     */
    private array $editorModelMatrix;

    /**
     * @var array<int, array{editor_major: int, model_major: int, max_minor: int, level: CompatibilityLevel}>
     */
    private array $editorModelMinorConstraints;

    /**
     * @var array<int, string[]>
     */
    private array $sdkApiMatrix;

    public function __construct(?string $path = null)
    {
        $path = $path ?? $this->defaultMatrixPath();
        $this->payload = $this->loadPayload($path);
        $this->engineModelMatrix = $this->parseEngineModelMatrix($this->payload);
        $this->engineModelMinorConstraints = $this->parseEngineModelMinorConstraints($this->payload);
        $this->editorModelMatrix = $this->parseEditorModelMatrix($this->payload);
        $this->editorModelMinorConstraints = $this->parseEditorModelMinorConstraints($this->payload);
        $this->sdkApiMatrix = $this->parseSdkApiMatrix($this->payload);
        ModelMatrixDefinition::indexConstraints($this->engineModelMatrix,$this->engineModelMinorConstraints,'engine_major');
        ModelMatrixDefinition::indexConstraints($this->editorModelMatrix,$this->editorModelMinorConstraints,'editor_major');
    }

    /**
     * @return array<int, array<int, CompatibilityLevel>>
     */
    public function loadEngineModelMatrix(): array
    {
        return $this->engineModelMatrix;
    }

    /**
     * @return array<int, array{engine_major: int, model_major: int, max_minor: int, level: CompatibilityLevel}>
     */
    public function loadEngineModelMinorConstraints(): array
    {
        return $this->engineModelMinorConstraints;
    }

    /**
     * @return array<int, array<int, CompatibilityLevel>>
     */
    public function loadEditorModelMatrix(): array
    {
        return $this->editorModelMatrix;
    }

    /**
     * @return array<int, array{editor_major: int, model_major: int, max_minor: int, level: CompatibilityLevel}>
     */
    public function loadEditorModelMinorConstraints(): array
    {
        return $this->editorModelMinorConstraints;
    }

    /**
     * @return array<int, string[]>
     */
    public function loadSdkApiMatrix(): array
    {
        return $this->sdkApiMatrix;
    }

    private function defaultMatrixPath(): string
    {
        return dirname(__DIR__, 3) . '/resources/versioning/EXECKERNEL_VERSION_MATRIX.json';
    }

    /**
     * @return array<string, mixed>
     */
    private function loadPayload(string $path): array
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException(sprintf('Compatibility matrix file not found: %s', $path));
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new InvalidArgumentException(sprintf('Unable to read compatibility matrix file: %s', $path));
        }

        try {
            $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            GraphJsonRootGuard::assertUnique($raw);
            $shape=json_decode($raw,false,512,JSON_THROW_ON_ERROR);
            if (!$shape instanceof \stdClass) throw new InvalidArgumentException('Compatibility matrix must be an object.');
            foreach (['engine_model','editor_model','sdk_api'] as $section) {
                $entry=$shape->$section??null;
                if (!$entry instanceof \stdClass || !($entry->matrix??null) instanceof \stdClass) {
                    throw new InvalidArgumentException('Compatibility matrix section must be an object.');
                }
                foreach ($entry->matrix as $row) {
                    if ($section==='sdk_api' ? !is_array($row) : !$row instanceof \stdClass) {
                        throw new InvalidArgumentException('Invalid compatibility matrix row shape.');
                    }
                }
                if (property_exists($entry,'minor_constraints')&&!is_array($entry->minor_constraints)) {
                    throw new InvalidArgumentException('Minor constraints must be a list.');
                }
            }
        } catch (JsonException|ImporterParseException $exception) {
            throw new InvalidArgumentException('Invalid compatibility matrix JSON.', 0, $exception);
        }

        if (!is_array($payload)) {
            throw new InvalidArgumentException('Compatibility matrix JSON must decode to an object.');
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int, array<int, CompatibilityLevel>>
     */
    private function parseEngineModelMatrix(array $payload): array
    {
        $engineModel = $payload['engine_model'] ?? null;
        if (!is_array($engineModel)) {
            throw new InvalidArgumentException('Compatibility matrix must include engine_model data.');
        }

        $matrix = $engineModel['matrix'] ?? null;
        if (!is_array($matrix)) {
            throw new InvalidArgumentException('engine_model.matrix must be an object.');
        }

        $parsed = [];
        foreach ($matrix as $engineMajor => $modelMatrix) {
            $engineMajorInt = $this->parseMajorKey($engineMajor, 'engine_model.matrix');
            if (!is_array($modelMatrix)) {
                throw new InvalidArgumentException('engine_model.matrix entries must be objects.');
            }

            foreach ($modelMatrix as $modelMajor => $level) {
                $modelMajorInt = $this->parseMajorKey($modelMajor, 'engine_model.matrix');
                if (!is_string($level)) {
                    throw new InvalidArgumentException('Compatibility levels must be strings.');
                }

                try {
                    $parsed[$engineMajorInt][$modelMajorInt] = CompatibilityLevel::from($level);
                } catch (\ValueError $exception) {
                    throw new InvalidArgumentException('Invalid compatibility level value.', 0, $exception);
                }
            }
        }

        return $parsed;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int, array{engine_major: int, model_major: int, max_minor: int, level: CompatibilityLevel}>
     */
    private function parseEngineModelMinorConstraints(array $payload): array
    {
        $engineModel = $payload['engine_model'] ?? null;
        if (!is_array($engineModel)) {
            throw new InvalidArgumentException('Compatibility matrix must include engine_model data.');
        }

        $constraints = $engineModel['minor_constraints'] ?? [];
        if (!is_array($constraints) || !array_is_list($constraints)) {
            throw new InvalidArgumentException('engine_model.minor_constraints must be an array.');
        }

        $parsed = [];
        foreach ($constraints as $constraint) {
            if (!is_array($constraint)) {
                throw new InvalidArgumentException('engine_model.minor_constraints entries must be objects.');
            }

            $engineMajor = $constraint['engine_major'] ?? null;
            $modelMajor = $constraint['model_major'] ?? null;
            $maxMinor = $constraint['max_minor'] ?? null;
            $level = $constraint['level'] ?? null;

            if (!is_int($engineMajor) || !is_int($modelMajor) || !is_int($maxMinor) || !is_string($level)) {
                throw new InvalidArgumentException('engine_model.minor_constraints entries are invalid.');
            }

            try {
                $levelEnum = CompatibilityLevel::from($level);
            } catch (\ValueError $exception) {
                throw new InvalidArgumentException('Invalid compatibility level value.', 0, $exception);
            }

            $parsed[] = [
                'engine_major' => $engineMajor,
                'model_major' => $modelMajor,
                'max_minor' => $maxMinor,
                'level' => $levelEnum,
            ];
        }

        return $parsed;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int, array<int, CompatibilityLevel>>
     */
    private function parseEditorModelMatrix(array $payload): array
    {
        $editorModel = $payload['editor_model'] ?? null;
        if (!is_array($editorModel)) {
            throw new InvalidArgumentException('Compatibility matrix must include editor_model data.');
        }

        $matrix = $editorModel['matrix'] ?? null;
        if (!is_array($matrix)) {
            throw new InvalidArgumentException('editor_model.matrix must be an object.');
        }

        $parsed = [];
        foreach ($matrix as $editorMajor => $modelMatrix) {
            $editorMajorInt = $this->parseMajorKey($editorMajor, 'editor_model.matrix');
            if (!is_array($modelMatrix)) {
                throw new InvalidArgumentException('editor_model.matrix entries must be objects.');
            }

            foreach ($modelMatrix as $modelMajor => $level) {
                $modelMajorInt = $this->parseMajorKey($modelMajor, 'editor_model.matrix');
                if (!is_string($level)) {
                    throw new InvalidArgumentException('Compatibility levels must be strings.');
                }

                try {
                    $parsed[$editorMajorInt][$modelMajorInt] = CompatibilityLevel::from($level);
                } catch (\ValueError $exception) {
                    throw new InvalidArgumentException('Invalid compatibility level value.', 0, $exception);
                }
            }
        }

        return $parsed;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int, array{editor_major: int, model_major: int, max_minor: int, level: CompatibilityLevel}>
     */
    private function parseEditorModelMinorConstraints(array $payload): array
    {
        $editorModel = $payload['editor_model'] ?? null;
        if (!is_array($editorModel)) {
            throw new InvalidArgumentException('Compatibility matrix must include editor_model data.');
        }

        $constraints = $editorModel['minor_constraints'] ?? [];
        if (!is_array($constraints) || !array_is_list($constraints)) {
            throw new InvalidArgumentException('editor_model.minor_constraints must be an array.');
        }

        $parsed = [];
        foreach ($constraints as $constraint) {
            if (!is_array($constraint)) {
                throw new InvalidArgumentException('editor_model.minor_constraints entries must be objects.');
            }

            $editorMajor = $constraint['editor_major'] ?? null;
            $modelMajor = $constraint['model_major'] ?? null;
            $maxMinor = $constraint['max_minor'] ?? null;
            $level = $constraint['level'] ?? null;

            if (!is_int($editorMajor) || !is_int($modelMajor) || !is_int($maxMinor) || !is_string($level)) {
                throw new InvalidArgumentException('editor_model.minor_constraints entries are invalid.');
            }

            try {
                $levelEnum = CompatibilityLevel::from($level);
            } catch (\ValueError $exception) {
                throw new InvalidArgumentException('Invalid compatibility level value.', 0, $exception);
            }

            $parsed[] = [
                'editor_major' => $editorMajor,
                'model_major' => $modelMajor,
                'max_minor' => $maxMinor,
                'level' => $levelEnum,
            ];
        }

        return $parsed;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int, string[]>
     */
    private function parseSdkApiMatrix(array $payload): array
    {
        $sdkApi = $payload['sdk_api'] ?? null;
        if (!is_array($sdkApi)) {
            throw new InvalidArgumentException('Compatibility matrix must include sdk_api data.');
        }

        $matrix = $sdkApi['matrix'] ?? null;
        if (!is_array($matrix)) {
            throw new InvalidArgumentException('sdk_api.matrix must be an object.');
        }

        $parsed = [];
        foreach ($matrix as $sdkMajor => $apiVersions) {
            $sdkMajorInt = $this->parseMajorKey($sdkMajor, 'sdk_api.matrix');
            if (!is_array($apiVersions)) {
                throw new InvalidArgumentException('sdk_api.matrix entries must be arrays.');
            }

            $normalized = [];
            foreach ($apiVersions as $version) {
                if (!is_string($version)) {
                    throw new InvalidArgumentException('sdk_api.matrix versions must be strings.');
                }

                $version = VersionNumber::api($version);
                if ($version===null||in_array($version,$normalized,true)) {
                    throw new InvalidArgumentException('Invalid or duplicate SDK/API version.');
                }
                $normalized[]=$version;
            }

            $parsed[$sdkMajorInt] = $normalized;
        }

        return $parsed;
    }

    private function parseMajorKey(string|int $value, string $context): int
    {
        $major=VersionNumber::component($value);
        if ($major===null) throw new InvalidArgumentException(sprintf('Invalid major key in %s.', $context));
        return $major;
    }
}
