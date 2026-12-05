<?php
declare(strict_types=1);

namespace ExecKernel\Domain\Migration;

final class MigrationPlan
{
    public readonly array $actions;

    /** Legacy manually authored plans may omit the source precondition. */
    public function __construct(
        public readonly string $version,
        public readonly ?string $author,
        public readonly ?string $description,
        array $actions,
        public readonly ?string $sourceSnapshotHash=null,
    ) {
        $types=[];$rows=[];
        foreach($actions as $index=>$action){
            if(is_array($action)&&($action['type']??null) instanceof MigrationAction){
                $types[$index]=$action['type'];
                // Build a fresh row before changing an enum-bearing entry.
                $row=[];
                foreach($action as $k=>$v)$row[$k]=$k==='type'?$v->value:$v;
                $rows[$index]=$row;
            } else {
                $rows[$index]=$action;
            }
        }
        $copy=MigrationSnapshot::detached($rows);
        foreach($types as $index=>$type)$copy[$index]['type']=$type;
        $this->actions=$copy;
        if($sourceSnapshotHash!==null&&preg_match('/^[a-f0-9]{64}$/D',$sourceSnapshotHash)!==1)
            throw new \InvalidArgumentException('Hash de origen de migración inválido.');
    }
}
