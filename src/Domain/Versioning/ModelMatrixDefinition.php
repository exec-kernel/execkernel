<?php
declare(strict_types=1);

namespace ExecKernel\Domain\Versioning;

/** Validate both file-loaded and injected compatibility definitions. */
final class ModelMatrixDefinition
{
    /** @return array<int,array<int,array{max_minor:int,level:CompatibilityLevel}>> */
    public static function indexConstraints(array $matrix,array $constraints,string $consumerKey):array
    {
        foreach($matrix as $major=>$models) {
            if(!is_int($major)||$major<0||!is_array($models))throw new \InvalidArgumentException('Invalid compatibility matrix consumer major.');
            foreach($models as $model=>$level){
                if(!is_int($model)||$model<0||!$level instanceof CompatibilityLevel)throw new \InvalidArgumentException('Invalid compatibility matrix model level.');
            }
        }
        if(!array_is_list($constraints))throw new \InvalidArgumentException('Compatibility constraints must be a list.');
        $rank=static fn(CompatibilityLevel $level):int=>match($level){
            CompatibilityLevel::COMPATIBLE=>0,CompatibilityLevel::WARNING=>1,CompatibilityLevel::INCOMPATIBLE=>2,
        };
        $indexed=[];
        foreach($constraints as $constraint){
            if(!is_array($constraint))throw new \InvalidArgumentException('Invalid compatibility constraint.');
            $major=$constraint[$consumerKey]??null;
            $model=$constraint['model_major']??null;
            $minor=$constraint['max_minor']??null;
            $level=$constraint['level']??null;
            if(!is_int($major)||$major<0||!is_int($model)||$model<0||!is_int($minor)||$minor<0
                ||!$level instanceof CompatibilityLevel||!isset($matrix[$major][$model])||isset($indexed[$major][$model])
                ||$rank($level)<$rank($matrix[$major][$model])){
                throw new \InvalidArgumentException('Invalid, duplicate or relaxing compatibility constraint.');
            }
            $indexed[$major][$model]=['max_minor'=>$minor,'level'=>$level];
        }
        return $indexed;
    }
}
