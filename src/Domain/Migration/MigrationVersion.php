<?php
declare(strict_types=1);

namespace ExecKernel\Domain\Migration;

use ExecKernel\Domain\Versioning\VersionNumber;
use InvalidArgumentException;

/** Numeric migration identity; display padding is not a second identity. */
final class MigrationVersion
{
    /** @return array{int,int,int,int} */
    public static function parts(string $version): array
    {
        if (preg_match('/^([0-9]+\.[0-9]+\.[0-9]+)-mig\.([0-9]+)$/D',$version,$m)!==1
            || ($base=VersionNumber::semver($m[1]))===null) {
            throw new InvalidArgumentException('Migration version must follow the X.Y.Z-mig.N format.');
        }
        $counter=VersionNumber::component(ltrim($m[2],'0') ?: '0');
        if ($counter===null) throw new InvalidArgumentException('Migration counter is out of range.');
        return [...$base,$counter];
    }

    public static function assertLedger(array $snapshot): array
    {
        $ledger=array_key_exists('applied_migrations',$snapshot)?$snapshot['applied_migrations']:[];
        if (!is_array($ledger)||!array_is_list($ledger)) throw new InvalidArgumentException('Invalid migration registry.');
        $previous=null;
        foreach($ledger as $version){
            if (!is_string($version)) throw new InvalidArgumentException('Invalid migration registry.');
            $parts=self::parts($version);
            if ($previous!==null&&$parts<=$previous) throw new InvalidArgumentException('Duplicate or out-of-order migration registry entry.');
            $previous=$parts;
        }
        return $ledger;
    }

    public static function assertNext(string $version,array $snapshot):void
    {
        $parts=self::parts($version);
        $ledger=self::assertLedger($snapshot);
        foreach($ledger as $existing){
            if(self::parts($existing)===$parts)throw new InvalidArgumentException('Migration version has already been applied.');
        }
        if ($ledger!==[]&&$parts<=self::parts($ledger[array_key_last($ledger)]))
            throw new InvalidArgumentException('Migration must advance the version registry.');
    }
}
