<?php
declare(strict_types=1);

namespace ExecKernel\Infrastructure\Sandbox;

use ExecKernel\Domain\Graph\DeclarativeArray;
use ExecKernel\Domain\Security\SandboxResult;
use ExecKernel\SessionStore\SessionStatePersistenceSerializer;

/** @internal Bounded declarative inputs; no arbitrary object serialization. */
final class SandboxWire
{
    public static function encode(array $payload):string
    {
        $copy=DeclarativeArray::snapshot($payload);
        $json=(new SessionStatePersistenceSerializer())->encode($copy);
        if(strlen($json)>BoundedSandboxProcess::MAX_INPUT_BYTES)throw new \InvalidArgumentException('Sandbox input too large.');
        return $json;
    }

    public static function failure(string $code):SandboxResult
    {
        return new SandboxResult(false,$code,'Sandbox execution failed.');
    }
}
