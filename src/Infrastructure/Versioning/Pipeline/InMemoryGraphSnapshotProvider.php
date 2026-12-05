<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning\Pipeline;

use ExecKernel\Domain\Versioning\CompatibilityMatrix;
use ExecKernel\Domain\Versioning\CompatibilityMatrixLoaderInterface;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use ExecKernel\Infrastructure\Versioning\CompatibilityMatrixLoader;
use InvalidArgumentException;

final class InMemoryGraphSnapshotProvider implements GraphSnapshotProviderInterface
{
    private const DEPRECATION_WARNING_CODE = 'EK-WARN-033';

    private readonly CompatibilityMatrix $compatibilityMatrix;

    /**
     * @param array<string, RawGraphData> $graphsByCode
     * @param array<string, string[]> $versionTagsByGraph
     */
    public function __construct(
        private readonly array $graphsByCode,
        private readonly string $engineVersion = '1.0.0',
        private readonly ?string $schemaVersion = null,
        private readonly ?string $sdkVersion = null,
        private readonly ?string $apiVersion = null,
        private readonly CompatibilityMode $compatibilityMode = CompatibilityMode::LOOSE,
        ?CompatibilityMatrixLoaderInterface $compatibilityMatrixLoader = null,
        ?CompatibilityMatrix $compatibilityMatrix = null,
        private readonly array $versionTagsByGraph = [],
    ) {
        $loader = $compatibilityMatrixLoader ?? new CompatibilityMatrixLoader();
        $this->compatibilityMatrix = $compatibilityMatrix ?? new CompatibilityMatrix($loader);
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(string $graphCode, ?string $graphVersion = null): array
    {
        $rawGraph = $this->graphsByCode[$graphCode] ?? null;
        if (!$rawGraph instanceof RawGraphData) {
            throw new InvalidArgumentException(sprintf('No hay datos disponibles para el grafo %s.', $graphCode));
        }

        if ($rawGraph->graphCode() !== $graphCode) {
            throw new InvalidArgumentException(sprintf('El snapshot pertenece a otro grafo (%s).', $rawGraph->graphCode()));
        }

        $resolvedGraphVersion = $this->requireString($rawGraph->graphVersion(), 'graph_version');
        if ($graphVersion !== null && $graphVersion !== $resolvedGraphVersion) {
            throw new InvalidArgumentException(sprintf(
                'La versión solicitada (%s) no coincide con el grafo (%s).',
                $graphVersion,
                $resolvedGraphVersion,
            ));
        }

        $resolvedDslVersion = $this->requireString($rawGraph->dslVersion(), 'dsl_version');
        $resolvedSchemaVersion = $rawGraph->schemaVersion() ?? $this->schemaVersion;
        $resolvedSchemaVersion = $this->requireString($resolvedSchemaVersion, 'schema_version');

        $versionTags = $this->normalizeVersionTags($this->versionTagsByGraph[$graphCode] ?? []);
        $warnings = $this->buildWarnings($versionTags, $resolvedGraphVersion, $resolvedDslVersion, $resolvedSchemaVersion, $graphCode);

        $snapshot = [
            'engine_version' => $this->engineVersion,
            'graph_code' => $graphCode,
            'root_node_id' => $rawGraph->rootNodeId(),
            'graph_version' => $resolvedGraphVersion,
            'dsl_version' => $resolvedDslVersion,
            'schema_version' => $resolvedSchemaVersion,
            'default_lang' => $rawGraph->defaultLang(),
            'allowed_langs' => $rawGraph->allowedLangs(),
            'nodes' => $rawGraph->nodes(),
            'edges' => $rawGraph->edges(),
            'labels' => $rawGraph->labels(),
            'metadata' => $rawGraph->metadata(),
            'outputs' => $rawGraph->outputs(),
            'conditions' => $rawGraph->conditions(),
            'flow_versions' => [$resolvedGraphVersion],
            'default_flow_version' => $resolvedGraphVersion,
            'applied_migrations' => [],
            'version_tags' => $versionTags,
            'warnings' => $warnings,
        ];

        if ($rawGraph->activeNodes() !== null) {
            $snapshot['active_nodes'] = $rawGraph->activeNodes();
        }

        if ($rawGraph->activeEdges() !== null) {
            $snapshot['active_edges'] = $rawGraph->activeEdges();
        }

        if ($this->sdkVersion !== null) {
            $snapshot['sdk_version'] = $this->sdkVersion;
        }

        if ($this->apiVersion !== null) {
            $snapshot['api_version'] = $this->apiVersion;
        }

        return \ExecKernel\Domain\Migration\MigrationSnapshot::detached($snapshot);
    }

    /**
     * @param array<string> $versionTags
     * @return array<int, array<string, mixed>>
     */
    private function buildWarnings(
        array $versionTags,
        string $graphVersion,
        string $dslVersion,
        string $schemaVersion,
        string $graphCode,
    ): array {
        $warnings = [];

        if (in_array('deprecated', $versionTags, true)) {
            $warnings[] = $this->recordDeprecationWarning(
                'Versión marcada como deprecated en el schema.',
                [
                    'source' => 'snapshot_export',
                    'graph_code' => $graphCode,
                    'graph_version' => $graphVersion,
                    'version_tags' => $versionTags,
                ],
                'Programa la migración del grafo a una versión activa.',
            );
        }

        $engineMajor = $this->parseSemverMajor($this->engineVersion);
        $modelVersion = $this->parseModelVersion($dslVersion);
        if ($engineMajor !== null && $modelVersion !== null) {
            [$modelMajor, $modelMinor] = $modelVersion;
            $compatibility = $this->compatibilityMatrix->modelCompatibility($engineMajor, $modelMajor, $modelMinor);
            if ($compatibility->isWarning() && !$this->compatibilityMode->isStrict()) {
                $warnings[] = $this->recordDeprecationWarning(
                    'Versión DSL con compatibilidad deprecated detectada.',
                    [
                        'source' => 'snapshot_export',
                        'graph_code' => $graphCode,
                        'engine_version' => $this->engineVersion,
                        'dsl_version' => $dslVersion,
                        'model_major' => $modelMajor,
                        'model_minor' => $modelMinor,
                        'compatibility' => $compatibility->value,
                    ],
                    'Actualiza el DSL para mantener compatibilidad completa.',
                );
            }
        }

        $schemaModel = $this->parseModelVersion($schemaVersion);
        if ($engineMajor !== null && $schemaModel !== null) {
            [$modelMajor, $modelMinor] = $schemaModel;
            $compatibility = $this->compatibilityMatrix->modelCompatibility($engineMajor, $modelMajor, $modelMinor);
            if ($compatibility->isWarning() && !$this->compatibilityMode->isStrict()) {
                $warnings[] = $this->recordDeprecationWarning(
                    'Versión schema con compatibilidad deprecated detectada.',
                    [
                        'source' => 'snapshot_export',
                        'graph_code' => $graphCode,
                        'engine_version' => $this->engineVersion,
                        'schema_version' => $schemaVersion,
                        'schema_major' => $modelMajor,
                        'schema_minor' => $modelMinor,
                        'compatibility' => $compatibility->value,
                    ],
                    'Actualiza el schema para mantener compatibilidad completa.',
                );
            }
        }

        return $warnings;
    }

    private function requireString(?string $value, string $key): string
    {
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException(sprintf('El snapshot requiere %s válido.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function recordDeprecationWarning(string $message, array $context, ?string $hint = null): array
    {
        $warning = [
            'ek_code' => self::DEPRECATION_WARNING_CODE,
            'severity' => 'WARNING',
            'message' => $message,
            'context' => $context,
        ];

        if ($hint !== null) {
            $warning['hint'] = $hint;
        }

        return $warning;
    }

    private function parseSemverMajor(string $version): ?int
    {
        return \ExecKernel\Domain\Versioning\VersionNumber::major($version);
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function parseModelVersion(string $version): ?array
    {
        return \ExecKernel\Domain\Versioning\VersionNumber::model($version);
    }

    /**
     * @param array<int, string> $tags
     * @return array<int, string>
     */
    private function normalizeVersionTags(array $tags): array
    {
        $normalized = [];
        foreach ($tags as $tag) {
            if (!is_string($tag)) {
                continue;
            }
            $tag = strtolower($tag);
            if (!in_array($tag, ['stable', 'draft', 'deprecated'], true)) {
                continue;
            }
            if (!in_array($tag, $normalized, true)) {
                $normalized[] = $tag;
            }
        }

        return $normalized;
    }
}
