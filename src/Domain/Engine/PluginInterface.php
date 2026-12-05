<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

interface PluginInterface
{
    public function register(PluginRegistry $registry): void;

    public function boot(): void;
}
