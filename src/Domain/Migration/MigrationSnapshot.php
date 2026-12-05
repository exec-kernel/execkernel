<?php
declare(strict_types=1);

namespace ExecKernel\Domain\Migration;

use ExecKernel\Domain\Graph\DeclarativeArray;
use ExecKernel\Domain\Versioning\VersionNumber;
use InvalidArgumentException;

/** Exact detached snapshot and source preconditions; not a publisher. */
final class MigrationSnapshot
{
    public static function detached(array $snapshot):array
    {
        try {
            $copy=DeclarativeArray::snapshot($snapshot);
            $json=json_encode($copy,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
            if(json_decode($json,true,512,JSON_THROW_ON_ERROR)!==$copy)
                throw new InvalidArgumentException('Snapshot no representable exactamente.');
            return $copy;
        } catch(\ExecKernel\Exception\GraphValidationException|\JsonException) {
            throw new InvalidArgumentException('Snapshot no declarativo o no representable.');
        }
    }

    public static function hash(array $snapshot):string
    {
        return hash('sha256',"execkernel-migration-source-v1\0".json_encode(self::detached($snapshot),JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    }

    /** Validate the envelope before a migration can hide malformed rows. */
    public static function validateShape(array $snapshot):void
    {
        self::detached($snapshot);
        foreach(['nodes','edges','labels','metadata','outputs','conditions','active_nodes','active_edges','disabled_edges','flow_versions'] as $key){
            if(array_key_exists($key,$snapshot)&&(!is_array($snapshot[$key])||!array_is_list($snapshot[$key])))
                throw new InvalidArgumentException('Colección de snapshot inválida: '.$key);
        }
        $ids=[];
        foreach(['nodes','edges'] as $key){
            $ids[$key]=[];
            foreach($snapshot[$key]??[] as $row){
                if(!is_array($row)||!is_int($row['id']??null)||isset($ids[$key][$row['id']]))
                    throw new InvalidArgumentException('Identificador inválido o duplicado en '.$key);
                $ids[$key][$row['id']]=true;
            }
        }
        foreach(['labels','metadata','outputs','conditions'] as $key){
            foreach($snapshot[$key]??[] as $row){
                if(!is_array($row))throw new InvalidArgumentException('Fila inválida en '.$key);
            }
        }
        foreach(['active_nodes'=>'nodes','active_edges'=>'edges','disabled_edges'=>'edges'] as $key=>$collection){
            $seen=[];
            foreach($snapshot[$key]??[] as $id){
                if(!is_int($id)||!isset($ids[$collection][$id])||isset($seen[$id]))
                    throw new InvalidArgumentException('Identificador inválido en '.$key);
                $seen[$id]=true;
            }
        }
        $versions=[];
        foreach($snapshot['flow_versions']??[] as $version){
            if(!is_string($version)||VersionNumber::semver($version)===null||isset($versions[$version]))
                throw new InvalidArgumentException('Catálogo de versiones inválido.');
            $versions[$version]=true;
        }
        $default=$snapshot['default_flow_version']??null;
        if($default!==null&&(!is_string($default)||!isset($versions[$default])))
            throw new InvalidArgumentException('Versión por defecto inexistente.');
        MigrationVersion::assertLedger($snapshot);
    }

    /** Only explicitly nonsemantic envelope defaults are equivalent.
     * Preserve all list order, scalar types, and unknown fields. */
    public static function content(array $snapshot):array
    {
        unset($snapshot['applied_migrations']);
        foreach(['labels','metadata','outputs','conditions','disabled_edges','flow_versions'] as $key)
            $snapshot[$key]??=[];
        if(($snapshot['default_flow_version']??null)===null)unset($snapshot['default_flow_version']);
        // In the presentation contract, an absent optional field is null.
        foreach($snapshot['metadata'] as &$row){
            foreach(['title','subtitle','description'] as $key)$row[$key]??=null;
            ksort($row,SORT_STRING);
        }
        unset($row);
        // Outer envelope order is not runtime order. Nested rule/context
        // values and list order are deliberately not normalized.
        ksort($snapshot,SORT_STRING);
        return $snapshot;
    }
}
