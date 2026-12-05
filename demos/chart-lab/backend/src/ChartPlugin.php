<?php
declare(strict_types=1);
namespace Showcase\ChartLab;

use ExecKernel\Domain\Engine\{PluginInterface,PluginRegistry};

final class ChartPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addOutputHook(ChartPayloadHook::class);
    }

    public function boot(): void
    {
        // Pure extension: no startup IO or external service.
    }
}
