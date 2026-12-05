<?php
declare(strict_types=1);

namespace ExecKernel\Domain\Versioning;

/** Numeric version identifiers used by the model compatibility contracts. */
final class VersionNumber
{
    public static function component(string|int $value):?int
    {
        if (is_int($value)) return $value>=0?$value:null;
        if (preg_match('/^(0|[1-9][0-9]*)$/D',$value)!==1) return null;
        $number=filter_var($value,FILTER_VALIDATE_INT);
        return $number===false?null:$number;
    }

    /** @return array{int,int,int}|null */
    public static function semver(string $version):?array
    {
        $parts=explode('.',$version);
        if(count($parts)!==3)return null;
        $numbers=array_map(self::component(...),$parts);
        return in_array(null,$numbers,true)?null:$numbers;
    }

    /** @return array{int,int}|null */
    public static function model(string $version):?array
    {
        $parts=explode('.',$version);
        if(!in_array(count($parts),[2,3],true))return null;
        $numbers=array_map(self::component(...),$parts);
        return in_array(null,$numbers,true)?null:[$numbers[0],$numbers[1]];
    }

    public static function major(string $version):?int
    {
        return self::semver($version)[0]??null;
    }

    public static function api(string $version):?string
    {
        $version=strtolower(trim($version,' '));
        if(str_starts_with($version,'v'))$version=substr($version,1);
        $major=self::component($version);
        return $major===null?null:'v'.$major;
    }
}
