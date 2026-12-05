<?php

declare(strict_types=1);

namespace ExecKernel\Bootstrap;

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;

final class ExecKernelLocalBootstrap
{
    /**
     * @param array<string|int, array<string, mixed>> $graphRepository
     */
    public static function fromFilesystem(
        string $graphDirectory,
        string $sessionDirectory,
        array $graphRepository = [],
        ?callable $sessionIdFactory = null,
        ?ExecKernelFactory $engineFactory = null,
    ): ExecKernelLocalAdapter {
        $engineFactory = $engineFactory ?? new ExecKernelFactory();
        $engine = $engineFactory->build();

        $loader = new LocalGraphLoader(
            graphRepository: $graphRepository,
            basePath: $graphDirectory,
        );

        $sessionStore = new FilesystemSessionStore($sessionDirectory);

        return new ExecKernelLocalAdapter($engine, $loader, $sessionStore, $sessionIdFactory);
    }
}
