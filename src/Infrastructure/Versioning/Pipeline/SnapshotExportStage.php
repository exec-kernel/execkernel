<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning\Pipeline;

use ExecKernel\Domain\Versioning\Pipeline\ExportStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeExportRequest;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;
use ExecKernel\Domain\Versioning\Pipeline\VersionSet;
use InvalidArgumentException;

final class SnapshotExportStage implements ExportStageInterface
{
    private readonly ?array $snapshot;
    /**
     * @param array<string, mixed>|null $snapshot
     */
    public function __construct(
        ?array $snapshot = null,
        private readonly ?GraphSnapshotProviderInterface $provider = null,
    ) {
        $this->snapshot=$snapshot===null?null:\ExecKernel\Domain\Migration\MigrationSnapshot::detached($snapshot);
    }

    public function export(UpgradeExportRequest $request): UpgradeGraphExport
    {
        $snapshot = $this->snapshot ?? $this->provider?->snapshot($request->graphCode, $request->graphVersion);

        if ($snapshot === null) {
            throw new InvalidArgumentException('No hay snapshot disponible para exportar el grafo.');
        }

        $graphCode = $this->requireString($snapshot, 'graph_code');
        if ($graphCode !== $request->graphCode) {
            throw new InvalidArgumentException(sprintf('El snapshot pertenece a otro grafo (%s).', $graphCode));
        }

        $graphVersion = $this->requireString($snapshot, 'graph_version');
        if ($request->graphVersion !== null && $request->graphVersion !== $graphVersion) {
            throw new InvalidArgumentException(sprintf(
                'La versión solicitada (%s) no coincide con el snapshot (%s).',
                $request->graphVersion,
                $graphVersion
            ));
        }

        $versions = new VersionSet(
            engineVersion: $this->requireString($snapshot, 'engine_version'),
            graphVersion: $graphVersion,
            dslVersion: $this->requireString($snapshot, 'dsl_version'),
            schemaVersion: $this->requireString($snapshot, 'schema_version'),
            editorVersion: $this->optionalString($snapshot, 'editor_version'),
            sdkVersion: $this->optionalString($snapshot, 'sdk_version'),
            apiVersion: $this->optionalString($snapshot, 'api_version'),
        );

        return new UpgradeGraphExport(
            graphCode: $graphCode,
            graphSnapshot: $snapshot,
            versions: $versions,
        );
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function requireString(array $snapshot, string $key): string
    {
        $value = $snapshot[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException(sprintf('El snapshot requiere %s válido.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function optionalString(array $snapshot, string $key): ?string
    {
        if (!array_key_exists($key, $snapshot)) {
            return null;
        }

        $value = $snapshot[$key];
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException(sprintf('El snapshot requiere %s válido cuando está presente.', $key));
        }

        return $value;
    }
}
