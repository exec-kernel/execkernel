<?php
declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Migration\MigrationSnapshot;
use ExecKernel\Domain\Migration\MigrationAction;
use InvalidArgumentException;
use ExecKernel\Domain\Versioning\VersionNumber;

final class UpgradeGraphExport
{
    public readonly array $graphSnapshot;

    public function __construct(
        public readonly string $graphCode,
        array $graphSnapshot,
        public readonly VersionSet $versions,
        public readonly ?string $sourceSnapshotHash=null,
        public readonly ?string $appliedMigration=null,
    ) {
        $this->graphSnapshot=MigrationSnapshot::detached($graphSnapshot);
    }

    public function snapshotHash():string
    {
        return MigrationSnapshot::hash($this->graphSnapshot);
    }

    /** An independently supplied VersionSet must describe this exact snapshot. */
    public function assertEnvelope():void
    {
        $s=$this->graphSnapshot;
        if($this->graphCode===''||($s['graph_code']??null)!==$this->graphCode)
            throw new InvalidArgumentException('Identidad de snapshot incompatible.');
        foreach(['engine_version'=>'engineVersion','graph_version'=>'graphVersion','dsl_version'=>'dslVersion',
            'schema_version'=>'schemaVersion','editor_version'=>'editorVersion','sdk_version'=>'sdkVersion','api_version'=>'apiVersion'] as $key=>$property){
            if(($s[$key]??null)!==$this->versions->$property)
                throw new InvalidArgumentException('VersionSet no coincide con snapshot: '.$key);
        }
        foreach(['engineVersion','graphVersion','dslVersion','schemaVersion'] as $property){
            if($this->versions->$property===null||$this->versions->$property==='')
                throw new InvalidArgumentException('Snapshot de upgrade sin versión obligatoria.');
        }
        if(VersionNumber::semver($this->versions->engineVersion)===null
            ||VersionNumber::semver($this->versions->graphVersion)===null
            ||VersionNumber::model($this->versions->dslVersion)===null
            ||VersionNumber::model($this->versions->schemaVersion)===null)
            throw new InvalidArgumentException('Versiones de snapshot no representables.');
        MigrationSnapshot::validateShape($s);
    }

    public function assertRunnable(?MigrationPlan $plan=null):void
    {
        $this->assertEnvelope();
        if(($this->graphSnapshot['disabled_edges']??[])!==[])
            throw new InvalidArgumentException('disabled_edges no es una restricción runtime implementada.');
        if($plan===null)return;
        if($this->appliedMigration!==$plan->version||$this->sourceSnapshotHash===null||preg_match('/^[a-f0-9]{64}$/D',$this->sourceSnapshotHash)!==1
            ||($plan->sourceSnapshotHash!==null&&$plan->sourceSnapshotHash!==$this->sourceSnapshotHash)
            ||($this->graphSnapshot['applied_migrations'][array_key_last($this->graphSnapshot['applied_migrations']??[])]??null)!==$plan->version){
            throw new InvalidArgumentException('Se requiere el candidato de migración materializado.');
        }
        self::assertRuntimeActions($plan);
    }

    public static function assertRuntimeActions(MigrationPlan $plan):void
    {
        foreach($plan->actions as $action){
            $type=$action['type']??null;
            if($type instanceof MigrationAction)$type=$type->value;
            if(in_array($type,['DISABLE_EDGE','ENABLE_EDGE','CREATE_FLOW_VERSION','DEPRECATE_FLOW_VERSION','SET_DEFAULT_FLOW_VERSION'],true))
                throw new InvalidArgumentException('Acción operativa sin efecto runtime verificable en el pipeline.');
        }
    }
}
