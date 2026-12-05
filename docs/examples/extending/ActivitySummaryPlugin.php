<?php
declare(strict_types=1);

namespace App\Extensions;

use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;

final class ActivitySummaryPlugin implements PluginInterface
{
    public function __construct(
        private readonly ActivitySummaryListener $activity,
    ) {}

    public function register(PluginRegistry $registry): void
    {
        $registry->addListener(
            ActivitySummaryListener::class,
            fn (): ActivitySummaryListener => $this->activity,
        );
    }

    public function boot(): void
    {
        // This plugin needs no additional initialization.
    }
}
