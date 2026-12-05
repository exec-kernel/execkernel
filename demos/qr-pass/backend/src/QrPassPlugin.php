<?php
declare(strict_types=1);

namespace Showcase\QrPass;

use ExecKernel\Domain\Engine\{PluginInterface,PluginRegistry};

final class QrPassPlugin implements PluginInterface
{
    public function __construct(private readonly QrPassType $type) {}

    public function register(PluginRegistry $registry):void
    {
        $type=$this->type;
        $registry->addTerminalOutputType(QrPassType::TYPE,static fn(array $output):bool=>$type->validate($output));
        $registry->addOutputHook(QrPassPayloadHook::class,static fn()=>new QrPassPayloadHook($type));
    }
    public function boot():void {}
}
