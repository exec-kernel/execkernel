<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Loader;

use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Domain\Engine\PluginRegistry;

final class PluginLoaderFactory
{
    /**
     * @var array<string, class-string<GraphLoaderInterface>>
     */
    private array $aliases;

    /**
     * @param array<string, class-string<GraphLoaderInterface>> $aliases
     */
    public function __construct(
        private readonly PluginRegistry $registry,
        array $aliases = [],
    ) {
        $this->aliases = [];

        foreach ($aliases as $alias => $loaderClass) {
            $this->registerAlias((string) $alias, $loaderClass);
        }
    }

    public function create(string $identifier): GraphLoaderInterface
    {
        $loaderClass = $this->resolveLoaderClass($identifier);

        return $this->registry->instantiateLoader($loaderClass);
    }

    public function registerAlias(string $alias, string $loaderClass): void
    {
        if (trim($alias)==='' || trim($alias)!==$alias || in_array($alias,$this->registry->loaders(),true) || isset($this->aliases[$alias])) {
            throw new \InvalidArgumentException('Loader alias must be non-empty and unique.');
        }

        $this->assertLoaderRegistered($loaderClass);

        $this->aliases[$alias] = $loaderClass;
    }

    /**
     * @return list<class-string<GraphLoaderInterface>>
     */
    public function registeredLoaders(): array
    {
        return $this->registry->loaders();
    }

    private function resolveLoaderClass(string $identifier): string
    {
        $loaders = $this->registry->loaders();

        if (in_array($identifier, $loaders, true)) {
            return $identifier;
        }

        if (array_key_exists($identifier, $this->aliases)) {
            $loaderClass = $this->aliases[$identifier];
            $this->assertLoaderRegistered($loaderClass);

            return $loaderClass;
        }

        throw new \InvalidArgumentException(sprintf('Loader not registered: %s.', $identifier));
    }

    private function assertLoaderRegistered(string $loaderClass): void
    {
        if (!in_array($loaderClass, $this->registry->loaders(), true)) {
            throw new \InvalidArgumentException(sprintf('Loader not registered: %s.', $loaderClass));
        }
    }
}
