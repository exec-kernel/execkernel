<?php
declare(strict_types=1);

namespace Showcase\CustomRules;

use ExecKernel\Domain\Engine\{DebugPayloadBuilder, ExecKernel};
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Sandbox\FiberTimeoutDriver;
use RuntimeException;

/** Fixed, trusted application extension. No visitor-supplied code or parameters
 * select a handler or alter the registration. The normal engine clock stays on. */
final class RuleRegistration
{
    public const HANDLER = 'full_boxes';
    public const BOX_SIZE = 6;
    public const TTL = 3600;

    public static function handlerSource(): string
    {
        $code = file_get_contents(__DIR__.'/full_boxes.rule');
        if ($code === false || trim($code) === '') throw new RuntimeException('Missing fixed handler');
        return $code;
    }

    public static function loader(array $definition): ArrayGraphLoader
    {
        return new ArrayGraphLoader($definition,
            allowedCustomHandlers: [self::HANDLER],
            compatibilityMode: CompatibilityMode::STRICT);
    }

    public static function engine(string $code): ExecKernel
    {
        // This driver is cooperative, not a security boundary for untrusted code.
        // The source is installed with the image and the fixture is fixed.
        // Initialise the fixed driver dependencies when configuring the runtime.
        // No handler execution, result caching or replacement of the stopwatch.
        foreach ([
            \ExecKernel\Infrastructure\Sandbox\SandboxWire::class,
            \ExecKernel\Infrastructure\Sandbox\BoundedSandboxProcess::class,
            \ExecKernel\Domain\Graph\DeclarativeArray::class,
            \ExecKernel\Domain\Security\SandboxResult::class,
            \ExecKernel\SessionStore\SessionStatePersistenceSerializer::class,
        ] as $dependency) {
            if (!class_exists($dependency)) throw new RuntimeException('Missing fixed driver dependency');
        }
        return (new ExecKernelFactory())->build(
            customRules: [self::HANDLER => $code],
            sandboxDriver: new FiberTimeoutDriver(),
            sessionTtlSeconds: self::TTL,
            debugPayloadBuilder: new DebugPayloadBuilder(includeContext: true),
        );
    }
}
