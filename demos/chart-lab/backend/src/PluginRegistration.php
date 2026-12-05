<?php
declare(strict_types=1);
namespace Showcase\ChartLab;

use ExecKernel\Domain\Engine\{ExecKernel,PluginRegistry};
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use RuntimeException;

final class PluginRegistration
{
    public const TTL=3600;
    public const FILES=['chart-plugin.json','ChartPlugin.php','ChartPayloadHook.php','PluginRegistration.php'];

    public static function sources(): array
    {
        $files=[];
        foreach (self::FILES as $name) {
            $raw=file_get_contents(__DIR__.'/'.$name);
            if ($raw===false || $raw==='') throw new RuntimeException('Missing extension file');
            $files[$name]=$raw;
        }
        return $files;
    }

    public static function registry(): PluginRegistry
    {
        $registry=new PluginRegistry(engineVersion:'1.0.0',compatibilityMode:CompatibilityMode::STRICT);
        $registry->registerPluginFromManifest(__DIR__.'/chart-plugin.json',new ChartPlugin());
        return $registry;
    }

    public static function loader(array $definition): ArrayGraphLoader
    {
        return new ArrayGraphLoader($definition,compatibilityMode:CompatibilityMode::STRICT);
    }

    public static function engine(string $mode): ExecKernel
    {
        if (!in_array($mode,['base','plugin'],true)) throw new RuntimeException('Invalid engine mode');
        $registry=$mode==='plugin' ? self::registry() : null;
        return (new ExecKernelFactory())->build(pluginRegistry:$registry,sessionTtlSeconds:self::TTL);
    }
}
