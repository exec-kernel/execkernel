<?php

declare(strict_types=1);

use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Migration\MigrationAction;
use ExecKernel\Domain\Versioning\CompatibilityLevel;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Domain\Versioning\Pipeline\CompatibilityCheckStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\DryRunStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\ExportStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\MigratorStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\PublishStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\PublishedGraphReference;
use ExecKernel\Domain\Versioning\Pipeline\RollbackStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeExportRequest;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;
use ExecKernel\Domain\Versioning\Pipeline\ValidationStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\VersionSet;
use ExecKernel\Exception\VersionCompatibilityException;
use ExecKernel\Infrastructure\Versioning\Pipeline\CompatibilityCheckStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\RollbackPlanStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\UpgradePipelineRunner;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class UpgradePipelineRunnerTest extends TestCase
{
    public function testCompatibilityCheckStageBlocksIncompatibleVersions(): void
    {
        $export = $this->exportWithVersions(
            engineVersion: '1.0.0',
            graphVersion: '2.0.0',
            dslVersion: '1.0',
            schemaVersion: '1.0',
        );

        $runner = $this->buildRunner(
            $export,
            new CompatibilityCheckStage(CompatibilityMode::LOOSE),
            $this->noopValidationStage(),
        );

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Graph version is incompatible with the engine.');

        $runner->run(new UpgradeExportRequest($export->graphCode, $export->versions->graphVersion,"1.0.1"));
    }

    public function testValidationStageRunsCompatibilityInStrictMode(): void
    {
        $export = $this->exportWithVersions(
            engineVersion: '1.0.0',
            graphVersion: '1.0.0',
            dslVersion: '2.1',
            schemaVersion: '1.0',
        );

        $checkStage = new CompatibilityCheckStage(CompatibilityMode::LOOSE);
        $strictCompatibility = new CompatibilityCheckStage(CompatibilityMode::STRICT);
        $validationStage = $this->compatibilityValidationStage($strictCompatibility);

        $runner = $this->buildRunner($export, $checkStage, $validationStage);

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('DSL version is incompatible with strict mode.');

        $runner->run(new UpgradeExportRequest($export->graphCode, $export->versions->graphVersion,"1.0.1"));
    }

    public function testCompatibilityCheckStageBlocksIncompatibleSdkApiVersions(): void
    {
        $export = $this->exportWithVersions(
            engineVersion: '1.0.0',
            graphVersion: '1.0.0',
            dslVersion: '1.0',
            schemaVersion: '1.0',
            sdkVersion: '1.0.0',
            apiVersion: 'v2',
        );

        $runner = $this->buildRunner(
            $export,
            new CompatibilityCheckStage(CompatibilityMode::LOOSE),
            $this->noopValidationStage(),
        );

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Incompatible SDK/API version.');

        $runner->run(new UpgradeExportRequest($export->graphCode, $export->versions->graphVersion,"1.0.1"));
    }

    public function testCompatibilityCheckStageBlocksIncompatibleEditorVersions(): void
    {
        $export = $this->exportWithVersions(
            engineVersion: '1.0.0',
            graphVersion: '1.0.0',
            dslVersion: '2.1',
            schemaVersion: '2.0',
            editorVersion: '1.0.0',
        );

        $runner = $this->buildRunner(
            $export,
            new CompatibilityCheckStage(CompatibilityMode::LOOSE),
            $this->noopValidationStage(),
        );

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('DSL version is incompatible with the editor.');

        $runner->run(new UpgradeExportRequest($export->graphCode, $export->versions->graphVersion,"1.0.1"));
    }

    public function testCompatibilityWarningsAreReturnedInLooseMode(): void
    {
        $export = $this->exportWithVersions(
            engineVersion: '1.0.0',
            graphVersion: '1.0.0',
            dslVersion: '2.1',
            schemaVersion: '1.0',
            editorVersion: '3.0.0',
        );

        $runner = $this->buildRunner(
            $export,
            new CompatibilityCheckStage(CompatibilityMode::LOOSE),
            $this->noopValidationStage(),
        );

        $result = $runner->run(new UpgradeExportRequest($export->graphCode, $export->versions->graphVersion,"1.0.1"));

        self::assertCount(2, $result->warnings);
        self::assertSame('Schema version is compatible with a warning.', $result->warnings[0]->message);
        self::assertSame(
            [
                'schema_version' => '1.0',
                'engine_version' => '1.0.0',
                'editor_version' => '3.0.0',
                'compatibility_mode' => CompatibilityMode::LOOSE->value,
                'compatibility_level' => CompatibilityLevel::WARNING->value,
            ],
            $result->warnings[0]->context,
        );
        self::assertSame('DSL version is compatible with a warning.', $result->warnings[1]->message);
        self::assertSame(
            [
                'dsl_version' => '2.1',
                'engine_version' => '1.0.0',
                'compatibility_mode' => CompatibilityMode::LOOSE->value,
                'compatibility_level' => CompatibilityLevel::WARNING->value,
            ],
            $result->warnings[1]->context,
        );
    }

    public function testRollbackPlanIsBuiltWhenMigrationExists(): void
    {
        $export = $this->exportWithSnapshot();
        $snapshot=$export->graphSnapshot;
        $snapshot['nodes'][1]['is_terminal']=true;
        $snapshot['edges']=[['id'=>10,'from'=>1,'to'=>2]];
        $export=new UpgradeGraphExport($export->graphCode,$snapshot,$export->versions);

        $runner = $this->buildRunner(
            $export,
            new CompatibilityCheckStage(CompatibilityMode::LOOSE),
            $this->noopValidationStage(),
            new RollbackPlanStage(),
            new MigrationPlan(
                version: '1.0.1-mig.001',
                author: 'pipeline',
                description: 'Add node',
                actions: [
                    [
                        'type' => 'ADD_NODE',
                        'nodeId' => 3,
                        'metadata' => ['title' => ['es' => 'FAQ']],
                        'is_terminal'=>true,
                    ],
                    ['type'=>'ADD_EDGE','edgeId'=>11,'from'=>1,'to'=>3],
                ],
            ),
        );

        $result = $runner->run(new UpgradeExportRequest($export->graphCode, $export->versions->graphVersion,"1.0.1"));

        self::assertNotNull($result->rollbackPlan);
        self::assertSame('1.0.1-mig.002', $result->rollbackPlan->version);
        self::assertSame(MigrationAction::REMOVE_EDGE, $result->rollbackPlan->actions[0]['type']);
        self::assertSame(MigrationAction::REMOVE_NODE, $result->rollbackPlan->actions[1]['type']);
        self::assertSame(3, $result->rollbackPlan->actions[1]['nodeId']);
    }

    private function buildRunner(
        UpgradeGraphExport $export,
        CompatibilityCheckStageInterface $checkStage,
        ValidationStageInterface $validationStage,
        ?RollbackStageInterface $rollbackStage = null,
        ?MigrationPlan $migrationPlan = null,
    ): UpgradePipelineRunner {
        $exportStage = new class($export) implements ExportStageInterface {
            public function __construct(private readonly UpgradeGraphExport $export)
            {
            }

            public function export(UpgradeExportRequest $request): UpgradeGraphExport
            {
                return $this->export;
            }
        };

        $migratorStage = new class($migrationPlan) implements MigratorStageInterface {
            public function __construct(private readonly ?MigrationPlan $migrationPlan)
            {
            }

            public function plan(UpgradeGraphExport $export): MigrationPlan
            {
                return $this->migrationPlan ?? new MigrationPlan('1.0.1-mig.001',null,null,[['type'=>'RENAME_NODE','nodeId'=>1,'lang'=>'es','title'=>'Updated']]);
            }
        };

        $rollbackStage ??= new class() implements RollbackStageInterface {
            public function buildRollbackPlan(UpgradeGraphExport $export, ?MigrationPlan $plan = null): ?MigrationPlan
            {
                return null;
            }
        };

        $dryRunStage = new class() implements DryRunStageInterface {
            public function dryRun(UpgradeGraphExport $export, ?MigrationPlan $plan = null): void
            {
            }
        };

        $publishStage = new class() implements PublishStageInterface {
            public function publish(UpgradeGraphExport $export, ?MigrationPlan $plan = null): PublishedGraphReference
            {
                return new PublishedGraphReference(
                    $export->graphCode,
                    $export->versions->graphVersion ?? '1.0.0',
                    $export->snapshotHash(),
                );
            }
        };

        return new UpgradePipelineRunner(
            $exportStage,
            $checkStage,
            $migratorStage,
            $validationStage,
            $rollbackStage,
            $dryRunStage,
            $publishStage,
        );
    }

    private function exportWithVersions(
        string $engineVersion,
        ?string $graphVersion,
        ?string $dslVersion,
        ?string $schemaVersion,
        ?string $editorVersion = null,
        ?string $sdkVersion = null,
        ?string $apiVersion = null,
    ): UpgradeGraphExport {
        return new UpgradeGraphExport(
            graphCode: 'flow-compat',
            graphSnapshot: ['graph_code'=>'flow-compat','engine_version'=>$engineVersion,'graph_version'=>$graphVersion,
                'dsl_version'=>$dslVersion,'schema_version'=>$schemaVersion,'editor_version'=>$editorVersion,
                'sdk_version'=>$sdkVersion,'api_version'=>$apiVersion,'root_node_id'=>1,'default_lang'=>'es',
                'nodes'=>[['id'=>1,'is_terminal'=>false],['id'=>2,'is_terminal'=>true]],
                'edges'=>[['id'=>10,'from'=>1,'to'=>2]],'metadata'=>[['node_id'=>1,'lang'=>'es','title'=>'Original']],
                'labels'=>[],'conditions'=>[],'outputs'=>[],'active_nodes'=>[],'active_edges'=>[],'applied_migrations'=>[]],
            versions: new VersionSet(
                engineVersion: $engineVersion,
                graphVersion: $graphVersion,
                dslVersion: $dslVersion,
                schemaVersion: $schemaVersion,
                editorVersion: $editorVersion,
                sdkVersion: $sdkVersion,
                apiVersion: $apiVersion,
            ),
        );
    }

    private function exportWithSnapshot(): UpgradeGraphExport
    {
        return new UpgradeGraphExport(
            graphCode: 'flow-compat',
            graphSnapshot: [
                'graph_code' => 'flow-compat',
                'engine_version' => '1.0.0',
                'graph_version' => '1.0.0',
                'dsl_version' => '1.0',
                'schema_version' => '1.0',
                'default_lang' => 'es',
                'allowed_langs' => ['es'],
                'root_node_id' => 1,
                'nodes' => [
                    ['id' => 1, 'is_terminal' => false],
                    ['id' => 2, 'is_terminal' => false],
                ],
                'edges' => [],
                'labels' => [],
                'metadata' => [
                    ['node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ],
                'outputs' => [],
                'conditions' => [],
                'disabled_edges' => [],
            ],
            versions: new VersionSet(
                engineVersion: '1.0.0',
                graphVersion: '1.0.0',
                dslVersion: '1.0',
                schemaVersion: '1.0',
            ),
        );
    }

    private function noopValidationStage(): ValidationStageInterface
    {
        return new class() implements ValidationStageInterface {
            public function checkCompatibility(UpgradeGraphExport $export): void
            {
            }

            public function validate(UpgradeGraphExport $export, ?MigrationPlan $plan = null): void
            {
            }
        };
    }

    private function compatibilityValidationStage(CompatibilityCheckStageInterface $compatibility): ValidationStageInterface
    {
        return new class($compatibility) implements ValidationStageInterface {
            public function __construct(private readonly CompatibilityCheckStageInterface $compatibility)
            {
            }

            public function checkCompatibility(UpgradeGraphExport $export): void
            {
                $this->compatibility->checkCompatibility($export);
            }

            public function validate(UpgradeGraphExport $export, ?MigrationPlan $plan = null): void
            {
            }
        };
    }
}
