<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Loader;

use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Repository\GraphRepositoryInterface;

/** Loads a complete SQL graph snapshot through the same hydration as JSON/DSL. */
final class SqlGraphLoader implements GraphLoaderInterface
{
    /** @param string[]|null $allowedCustomHandlers */
    public function __construct(
        private readonly GraphRepositoryInterface $repository,
        private readonly ?FlowEventsDispatcher $dispatcher = null,
        private readonly ?GraphLoadEventContext $eventContext = null,
        private readonly ?PluginRegistry $pluginRegistry = null,
        private readonly ?array $allowedCustomHandlers = null,
        private readonly string $engineVersion = '1.0.0',
        private readonly CompatibilityMode $compatibilityMode = CompatibilityMode::LOOSE,
    ) {
    }

    public function load(string|int $graphCode): Graph
    {
        $payload = $this->repository->fetch($graphCode);

        // Keep the existing numeric adapter lookup contract without treating a
        // numeric-looking canonical code as an ID when it matches exactly.
        if (is_string($graphCode) && ($payload['graph_code'] ?? null) !== $graphCode) {
            $id = filter_var($graphCode, FILTER_VALIDATE_INT);
            if ($id !== false && ($payload['graph_id'] ?? null) === $id) {
                $graphCode = $id;
            }
        }

        return (new ArrayGraphLoader(
            payload: $payload,
            dispatcher: $this->dispatcher,
            eventContext: $this->eventContext,
            pluginRegistry: $this->pluginRegistry,
            allowedCustomHandlers: $this->allowedCustomHandlers,
            engineVersion: $this->engineVersion,
            compatibilityMode: $this->compatibilityMode,
        ))->load($graphCode);
    }
}
