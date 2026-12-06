<?php

declare(strict_types=1);

use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Versioning\Pipeline\RuntimeDryRunInterface;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeExportRequest;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;
use ExecKernel\Exception\VersionCompatibilityException;
use ExecKernel\Infrastructure\Migration\MigrationApplier;
use ExecKernel\Infrastructure\Migration\MigrationPlanParser;
use ExecKernel\Infrastructure\Migration\MigrationValidator;
use ExecKernel\Infrastructure\Versioning\Pipeline\CompatibilityCheckStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\MigrationDryRunStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\MigrationPlanStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\MigrationValidationStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\PublishStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\RollbackPlanStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\SnapshotExportStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\UpgradePipelineRunner;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class UpgradePipelineFlowTest extends TestCase
{
    public function testUpgradePipelinePublishesReference(): void
    {
        $snapshot = $this->baseSnapshot(
            engineVersion: '1.0.0',
            graphVersion: '1.0.0',
            dslVersion: '1.0',
            schemaVersion: '1.0',
        );

        $runner = $this->buildRunner($snapshot);

        $result = $runner->run(new UpgradeExportRequest('flow-upgrade', '1.0.0','1.0.1'));

        self::assertSame('flow-upgrade', $result->published->graphCode);
        self::assertSame('1.0.1', $result->published->graphVersion);
    }

    public function testUpgradePipelineRejectsIncompatibleVersions(): void
    {
        $snapshot = $this->baseSnapshot(
            engineVersion: '1.0.0',
            graphVersion: '2.0.0',
            dslVersion: '1.0',
            schemaVersion: '1.0',
        );

        $runner = $this->buildRunner($snapshot);

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Graph version is incompatible with the engine.');

        $runner->run(new UpgradeExportRequest('flow-upgrade', '2.0.0'));
    }

    public function testUpgradePipelineRejectsIncompatibleSdkApiVersions(): void
    {
        $snapshot = $this->baseSnapshot(
            engineVersion: '1.0.0',
            graphVersion: '1.0.0',
            dslVersion: '1.0',
            schemaVersion: '1.0',
            sdkVersion: '1.0.0',
            apiVersion: 'v2',
        );

        $runner = $this->buildRunner($snapshot);

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Incompatible SDK/API version.');

        $runner->run(new UpgradeExportRequest('flow-upgrade', '1.0.0','1.0.1'));
    }

    public function testUpgradePipelineInvokesRuntimeDryRunWhenHookPresent(): void
    {
        $snapshot = $this->baseSnapshot(
            engineVersion: '1.0.0',
            graphVersion: '1.0.0',
            dslVersion: '1.0',
            schemaVersion: '1.0',
        );

        $runtimeDryRun = new class() implements RuntimeDryRunInterface {
            public ?UpgradeGraphExport $export = null;
            public ?MigrationPlan $plan = null;

            public function dryRun(UpgradeGraphExport $export, ?MigrationPlan $plan = null): void
            {
                $this->export = $export;
                $this->plan = $plan;
            }
        };

        $runner = $this->buildRunner($snapshot, $runtimeDryRun);

        $runner->run(new UpgradeExportRequest('flow-upgrade', '1.0.0','1.0.1'));

        self::assertInstanceOf(MigrationPlan::class, $runtimeDryRun->plan);
        self::assertNotNull($runtimeDryRun->export);
        self::assertContains('1.0.1-mig.001', $runtimeDryRun->export->graphSnapshot['applied_migrations']);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function buildRunner(array $snapshot, ?RuntimeDryRunInterface $runtimeDryRun = null): UpgradePipelineRunner
    {
        $exportStage = new SnapshotExportStage($snapshot);
        $compatibility = new CompatibilityCheckStage(CompatibilityMode::LOOSE);
        $migratorStage = new MigrationPlanStage(
            parser: new MigrationPlanParser(),
            migrationContents: $this->migrationPlanYaml(),
            migrationFormat: 'yaml',
        );
        $validationStage = new MigrationValidationStage(
            $compatibility,
            new MigrationValidator(),
            CompatibilityMode::LOOSE,
        );
        $rollbackStage = new RollbackPlanStage();
        $dryRunStage = new MigrationDryRunStage(
            new MigrationApplier(),
            new MigrationValidator(),
            CompatibilityMode::LOOSE,
            $runtimeDryRun,
        );
        $repository=new class implements \ExecKernel\Infrastructure\Versioning\Pipeline\ConfirmedPublishedGraphRepositoryInterface{
            private ?UpgradeGraphExport $stored=null;
            public function publish(UpgradeGraphExport $export,?MigrationPlan $plan=null):\ExecKernel\Domain\Versioning\Pipeline\PublishedGraphReference{
                $this->stored=$export;
                return new \ExecKernel\Domain\Versioning\Pipeline\PublishedGraphReference($export->graphCode,$export->versions->graphVersion,$export->snapshotHash());
            }
            public function readPublished(string $code,string $version):?UpgradeGraphExport{return $this->stored;}
        };
        $publishStage = new PublishStage($repository);

        return new UpgradePipelineRunner(
            $exportStage,
            $compatibility,
            $migratorStage,
            $validationStage,
            $rollbackStage,
            $dryRunStage,
            $publishStage,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function baseSnapshot(
        string $engineVersion,
        string $graphVersion,
        string $dslVersion,
        string $schemaVersion,
        ?string $sdkVersion = null,
        ?string $apiVersion = null,
    ): array {
        $snapshot = [
            'engine_version' => $engineVersion,
            'graph_code' => 'flow-upgrade',
            'graph_version' => $graphVersion,
            'dsl_version' => $dslVersion,
            'schema_version' => $schemaVersion,
            'default_lang' => 'es',
            'allowed_langs' => ['es'],
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'labels' => [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            'metadata' => [
                ['node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                [
                    'node_id' => 2,
                    'type' => 'redirect',
                    'label' => 'Ir',
                    'url' => 'https://example.test',
                ],
            ],
            'conditions' => [],
            'flow_versions' => [$graphVersion],
            'default_flow_version' => $graphVersion,
            'applied_migrations' => [],
        ];

        if ($sdkVersion !== null) {
            $snapshot['sdk_version'] = $sdkVersion;
        }

        if ($apiVersion !== null) {
            $snapshot['api_version'] = $apiVersion;
        }

        return $snapshot;
    }

    private function migrationPlanYaml(): string
    {
        return <<<YAML
version: "1.0.1-mig.001"
author: "pipeline"
description: "Add FAQ"
actions:
  - type: ADD_NODE
    nodeId: 3
    is_terminal: true
    metadata:
      title:
        es: "FAQ"
  - type: ADD_EDGE
    edgeId: 20
    from: 1
    to: 3
    labels:
      es: "Ir a FAQ"
YAML;
    }
}
