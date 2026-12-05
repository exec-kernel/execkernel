<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Infrastructure\Loader\PluginLoaderFactory;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class PluginLoaderFactoryTest extends TestCase
{
    public function testResolvesLoaderByClass(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-loader-class',
            'version' => '1.0.0',
            'requires' => ['execkernel' => '>=1.0.0'],
            'provides' => [
                'loaders' => [SamplePluginLoader::class],
            ],
        ]);

        $registry = new PluginRegistry();
        $registry->registerPluginFromManifest($manifestPath, new LoaderPlugin());

        $factory = new PluginLoaderFactory($registry);

        $loader = $factory->create(SamplePluginLoader::class);

        self::assertInstanceOf(SamplePluginLoader::class, $loader);
    }

    public function testResolvesLoaderByAlias(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-loader-alias',
            'version' => '1.0.0',
            'requires' => ['execkernel' => '>=1.0.0'],
            'provides' => [
                'loaders' => [SamplePluginLoader::class],
            ],
        ]);

        $registry = new PluginRegistry();
        $registry->registerPluginFromManifest($manifestPath, new LoaderPlugin());

        $factory = new PluginLoaderFactory($registry, [
            'sample' => SamplePluginLoader::class,
        ]);

        $loader = $factory->create('sample');

        self::assertInstanceOf(SamplePluginLoader::class, $loader);
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function writeManifest(array $manifest): string
    {
        $path = sys_get_temp_dir() . '/plugin_loader_' . uniqid('', true) . '.json';
        file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));

        return $path;
    }
}

final class LoaderPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addLoader(SamplePluginLoader::class);
    }

    public function boot(): void
    {
    }
}

final class SamplePluginLoader implements GraphLoaderInterface
{
    public function load(string|int $graphCode): Graph
    {
        throw new RuntimeException('Loader de prueba.');
    }
}
