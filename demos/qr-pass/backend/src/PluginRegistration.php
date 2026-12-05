<?php
declare(strict_types=1);

namespace Showcase\QrPass;

use ExecKernel\Domain\Engine\{ExecKernel,PluginRegistry};
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use RuntimeException;

final class PluginRegistration
{
    public const TTL=3600;
    public const FILES=['qr-pass-plugin.json','QrPassType.php','QrPassPayloadHook.php','QrPassPlugin.php','PluginRegistration.php'];

    public static function sources():array
    {
        $files=[];
        foreach(self::FILES as $name){
            $raw=file_get_contents(__DIR__.'/'.$name);
            if($raw===false||$raw==='')throw new RuntimeException('Missing extension file');
            $files[$name]=$raw;
        }
        return $files;
    }
    public static function registry(QrPassType $type):PluginRegistry
    {
        $registry=new PluginRegistry(engineVersion:'1.0.0',compatibilityMode:CompatibilityMode::STRICT);
        $registry->registerPluginFromManifest(__DIR__.'/qr-pass-plugin.json',new QrPassPlugin($type));
        return $registry;
    }
    public static function loader(array $definition,?PluginRegistry $registry=null):ArrayGraphLoader
    {
        return new ArrayGraphLoader($definition,pluginRegistry:$registry,compatibilityMode:CompatibilityMode::STRICT);
    }
    public static function engine(QrPassType $type):ExecKernel
    {
        return (new ExecKernelFactory())->build(pluginRegistry:self::registry($type),sessionTtlSeconds:self::TTL);
    }
}
